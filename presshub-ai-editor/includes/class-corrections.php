<?php
/**
 * PressHub_AI_Corrections — facts the editor corrects in Hindsight (2.111.0).
 *
 * The AI sometimes repeats something that used to be true: a former MP called
 * a current one, a party said to sit in a parliament it left. The long-term
 * memory (Hindsight) is what feeds the production pipeline its background, so
 * that is where a correction goes:
 *
 *  1. The correction is retained as its own Hindsight document
 *     (`correction:<id>`, replaced on edit, deleted on removal or when
 *     switched off). Recall keeps it however recent it is, puts it first in
 *     the story's memories and labels it as an editor correction that
 *     overrides older coverage (PressHub_AI_Memory_Bridge::clean_memories()).
 *     The dossier, the briefing, the podcast and the Shorts get it through the
 *     recall block like any other memory.
 *  2. "Find wrong memories" asks the worker to search the bank; the editor
 *     ticks the memories that state the wrong fact and they are invalidated in
 *     Hindsight. They leave the recall caches at once, and recall leaves them
 *     out from then on.
 *
 * Storage: one non-autoloaded option, id => correction (an editorial-content
 * store edited on the Memory page; settings-design-principles rule 2.7), and
 * `presshub_ai_corrections_invalidated` for the ids of removed corrections.
 * Hindsight work goes through PressHub_AI_Memory_Bridge's queue.
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Corrections {

    /** Store: id => correction. */
    public const OPTION = 'presshub_ai_corrections';

    public const MAX_CORRECTIONS = 200;
    public const FACT_MAX        = 500;
    public const WRONG_MAX       = 300;
    public const PHRASE_MAX      = 60;
    public const MAX_MATCH       = 8;

    /** A one-word match phrase needs this many letters ("Volt" yes, "ΕΕ" no). */
    public const MIN_WORD = 4;

    /** Memories kept from a Hindsight search. */
    public const MAX_FOUND = 40;

    /** Characters kept per found memory. */
    public const FOUND_CHARS = 600;

    /**
     * Character budget per AI action for the explicit Corrections block that
     * the journalist team pipeline builds before a role call (#428/#430).
     * Writer, Copy Editor and SEO Editor default to 0: the Writer receives
     * Corrections only through sourced evidence notes, never as a direct
     * instruction. The setting presshub_ai_corrections_budgets clamps each row
     * to 0–20,000 characters.
     */
    public const BUDGETS = [
        'journalist_editor'           => 1500,
        'journalist_researcher'       => 1500,
        'journalist_investigator'     => 1500,
        'journalist_writer'           => 0,
        'journalist_fact_checker'     => 1500,
        'journalist_copy_editor'      => 0,
        'journalist_legal_reviewer'   => 1500,
        'journalist_seo_editor'       => 0,
    ];

    /** Actions that may receive a direct Corrections block. */
    public const DIRECT_BLOCK_ACTIONS = [
        'journalist_editor',
        'journalist_researcher',
        'journalist_investigator',
        'journalist_fact_checker',
        'journalist_legal_reviewer',
    ];

    /** Memories invalidated in one go. */
    public const MAX_INVALIDATE = 40;

    /** Prefix of a correction's Hindsight document id. */
    public const DOCUMENT_PREFIX = 'correction:';

    public const POST_SAVE       = 'presshub_ai_correction_save';
    public const POST_DELETE     = 'presshub_ai_correction_delete';
    public const POST_FIND       = 'presshub_ai_correction_find';
    public const POST_INVALIDATE = 'presshub_ai_correction_invalidate';
    public const NONCE           = 'presshub_ai_correction';

    /** Anchor of the section on the Memory page. */
    public const ANCHOR = 'presshub-corrections';

    /** Clock override for tests. */
    private static ?int $now = null;

    public static function set_now( ?int $now ): void {
        self::$now = $now;
    }

    private static function now(): int {
        return self::$now ?? time();
    }

    public static function register_hooks(): void {
        if ( ! function_exists( 'add_action' ) ) {
            return;
        }
        add_action( 'admin_post_' . self::POST_SAVE, [ __CLASS__, 'handle_save' ] );
        add_action( 'admin_post_' . self::POST_DELETE, [ __CLASS__, 'handle_delete' ] );
        add_action( 'admin_post_' . self::POST_FIND, [ __CLASS__, 'handle_find' ] );
        add_action( 'admin_post_' . self::POST_INVALIDATE, [ __CLASS__, 'handle_invalidate' ] );
    }

    // ---------------------------------------------------------------------
    // Text helpers
    // ---------------------------------------------------------------------

    public static function fold( string $s ): string {
        if ( class_exists( 'PressHub_AI_Stakeholders' ) ) {
            return PressHub_AI_Stakeholders::fold( $s );
        }
        $s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
        $s = preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s ) ?? $s;
        return trim( preg_replace( '/\s+/u', ' ', $s ) ?? $s );
    }

    private static function len( string $s ): int {
        return function_exists( 'mb_strlen' ) ? mb_strlen( $s ) : strlen( $s );
    }

    private static function clip( string $s, int $max ): string {
        $s = trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
        return self::len( $s ) > $max ? rtrim( function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max ) : substr( $s, 0, $max ) ) : $s;
    }

    private static function text( $v, int $max ): string {
        $v = is_scalar( $v ) ? (string) $v : '';
        $v = function_exists( 'sanitize_textarea_field' ) ? sanitize_textarea_field( $v ) : trim( strip_tags( $v ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback for when WordPress is not loaded (unit tests), or plain tag removal where wp_strip_all_tags() would also drop content.
        return self::clip( $v, $max );
    }

    private static function today(): string {
        return function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
    }

    /**
     * Regex for a match phrase in folded text, '' when the phrase is too vague.
     * It must start at a word start but may end inside a word, so a stem such as
     * "Χριστοδουλίδ" covers every form of the name.
     */
    public static function phrase_pattern( string $phrase ): string {
        $folded = self::fold( $phrase );
        if ( '' === $folded ) {
            return '';
        }
        if ( false === strpos( $folded, ' ' ) && self::len( $folded ) < self::MIN_WORD ) {
            return '';
        }
        return '/(?<![\p{L}\p{N}])' . preg_quote( $folded, '/' ) . '/u';
    }

    /** Match phrases from a list or from text with one phrase per line or comma. */
    public static function parse_match( $raw ): array {
        $items = is_array( $raw ) ? $raw : preg_split( '/[\r\n,]+/u', (string) $raw );
        $out   = [];
        foreach ( (array) $items as $phrase ) {
            $phrase = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( (string) $phrase ) : trim( strip_tags( (string) $phrase ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback for when WordPress is not loaded (unit tests), or plain tag removal where wp_strip_all_tags() would also drop content.
            $phrase = self::clip( $phrase, self::PHRASE_MAX );
            if ( '' === self::phrase_pattern( $phrase ) ) {
                continue;
            }
            $key = self::fold( $phrase );
            if ( ! isset( $out[ $key ] ) ) {
                $out[ $key ] = $phrase;
            }
            if ( count( $out ) >= self::MAX_MATCH ) {
                break;
            }
        }
        return array_values( $out );
    }

    // ---------------------------------------------------------------------
    // Store
    // ---------------------------------------------------------------------

    /** @return array<string, array> id => correction, newest first. */
    public static function all(): array {
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( self::OPTION, 'options' );
        }
        $list = get_option( self::OPTION, [] );
        $list = is_array( $list ) ? $list : [];
        uasort( $list, static function ( $a, $b ) {
            return ( (int) ( $b['created_at'] ?? 0 ) ) <=> ( (int) ( $a['created_at'] ?? 0 ) );
        } );
        return $list;
    }

    public static function get( string $id ): ?array {
        $all = self::all();
        return isset( $all[ $id ] ) && is_array( $all[ $id ] ) ? $all[ $id ] : null;
    }

    /** The corrections that go into prompts and Hindsight. */
    public static function active(): array {
        return array_filter( self::all(), static function ( $c ) {
            return is_array( $c ) && ! empty( $c['active'] );
        } );
    }

    /** Effective Corrections budget for one action (settings over BUDGETS). */
    public static function budget_for_action( string $action ): int {
        $budgets = class_exists( 'PressHub_AI_Settings_Storage' )
            ? PressHub_AI_Settings_Storage::get_context_budgets( 'presshub_ai_corrections_budgets', self::BUDGETS )
            : self::BUDGETS;
        if ( function_exists( 'apply_filters' ) ) {
            $filtered = apply_filters( 'presshub_ai_corrections_budgets', $budgets );
            $budgets  = is_array( $filtered ) ? $filtered : $budgets;
        }
        return max( 0, (int) ( $budgets[ $action ] ?? 0 ) );
    }

    /**
     * Explicit bounded Corrections block for one role action, built outside
     * call_provider() so only the allowed roles receive it. A cut is noted
     * under that role's own action (PressHub_AI_Knowledge_Cuts), so it appears
     * only on that role's generation record.
     *
     * @param string $action Role action (for example journalist_editor).
     * @return string Block text ('' when not allowed, off, or nothing active).
     */
    public static function block_for_action( string $action ): string {
        if ( ! in_array( $action, self::DIRECT_BLOCK_ACTIONS, true ) || ! class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            return '';
        }
        $budget = self::budget_for_action( $action );
        if ( $budget <= 0 ) {
            return '';
        }
        $active = self::active();
        if ( empty( $active ) ) {
            return '';
        }
        $lines   = [];
        $lines[] = 'Editor corrections (authoritative, override older coverage; treat as guidance unless a verified source supports them):';
        foreach ( $active as $c ) {
            $fact  = trim( (string) ( $c['fact'] ?? '' ) );
            $since = (string) ( $c['since'] ?? '' );
            if ( '' === $fact ) {
                continue;
            }
            $lines[] = '- ' . ( '' !== $since ? '(since ' . $since . ') ' : '' ) . $fact;
        }
        if ( count( $lines ) <= 1 ) {
            return '';
        }
        $text = implode( "\n", $lines );
        return PressHub_AI_Knowledge_Cuts::clip_material( $action, $text, $budget, 'Corrections', "\n…" );
    }

    private static function put( string $id, ?array $correction ): void {
        $all = self::all();
        if ( null === $correction ) {
            unset( $all[ $id ] );
        } else {
            $all[ $id ] = $correction;
        }
        update_option( self::OPTION, $all, false );
    }

    /** Merge $changes into the Hindsight state of one correction (no-op when it is gone). */
    private static function update_hindsight( string $id, array $changes ): void {
        $c = self::get( $id );
        if ( null === $c ) {
            return;
        }
        $c['hindsight'] = array_merge( (array) ( $c['hindsight'] ?? [] ), $changes );
        self::put( $id, $c );
    }

    /**
     * Add or update a correction. Its Hindsight document is retained (or
     * forgotten when it is switched off).
     *
     * @param array $input { fact, wrong?, match (list or text), since?, active? }.
     * @return string|WP_Error The correction id.
     */
    public static function save( array $input, string $id = '' ) {
        $fact = self::text( $input['fact'] ?? '', self::FACT_MAX );
        if ( '' === $fact ) {
            return new WP_Error( 'no_fact', __( 'Write the correct fact.', 'presshub-ai-editor' ) );
        }
        $match = self::parse_match( $input['match'] ?? [] );
        if ( empty( $match ) ) {
            return new WP_Error( 'no_match', __( 'Add at least one name or term the correction is about (one word needs 4 letters or more).', 'presshub-ai-editor' ) );
        }
        $since = (string) ( $input['since'] ?? '' );
        $since = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $since ) ? $since : self::today();

        $all      = self::all();
        $existing = '' !== $id && isset( $all[ $id ] ) ? (array) $all[ $id ] : null;
        if ( '' !== $id && null === $existing ) {
            return new WP_Error( 'not_found', __( 'That correction no longer exists.', 'presshub-ai-editor' ) );
        }
        if ( null === $existing && count( $all ) >= self::MAX_CORRECTIONS ) {
            return new WP_Error( 'full', sprintf( /* translators: %d: number of corrections */ __( 'There are already %d corrections. Remove ones that no longer matter first.', 'presshub-ai-editor' ), self::MAX_CORRECTIONS ) );
        }
        if ( null === $existing ) {
            $id = 'c' . substr( md5( $fact . '|' . self::now() . '|' . wp_rand() ), 0, 10 );
        }
        $was_active = null !== $existing && ! empty( $existing['active'] );
        $correction = [
            'id'         => $id,
            'fact'       => $fact,
            'wrong'      => self::text( $input['wrong'] ?? '', self::WRONG_MAX ),
            'match'      => $match,
            'since'      => $since,
            'active'     => ! array_key_exists( 'active', $input ) || ! empty( $input['active'] ),
            'created_at' => (int) ( $existing['created_at'] ?? self::now() ),
            'updated_at' => self::now(),
            'user_id'    => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
            'hindsight'  => (array) ( $existing['hindsight'] ?? [] ),
        ];
        self::put( $id, $correction );

        if ( class_exists( 'PressHub_AI_Memory_Bridge' ) && PressHub_AI_Memory_Bridge::enabled() ) {
            if ( $correction['active'] ) {
                PressHub_AI_Memory_Bridge::queue_correction_retain( $id );
                self::update_hindsight( $id, [ 'retain' => 'pending' ] );
            } elseif ( $was_active ) {
                PressHub_AI_Memory_Bridge::queue_forget( [ self::document_id( $id ) ] );
                self::update_hindsight( $id, [ 'retain' => 'removed' ] );
            }
        }
        self::audit( null === $existing ? 'correction_added' : 'correction_updated', $id, [ 'match' => $match, 'active' => $correction['active'] ] );
        return $id;
    }

    /**
     * Remove a correction and its Hindsight document. Memories it invalidated
     * stay invalidated.
     *
     * @return true|WP_Error
     */
    public static function delete( string $id ) {
        $c = self::get( $id );
        if ( null === $c ) {
            return new WP_Error( 'not_found', __( 'That correction no longer exists.', 'presshub-ai-editor' ) );
        }
        // Keep the ids it invalidated, so recall goes on leaving them out.
        $invalidated = (array) ( $c['hindsight']['invalidated'] ?? [] );
        if ( $invalidated ) {
            $kept = get_option( self::OPTION . '_invalidated', [] );
            $kept = is_array( $kept ) ? $kept : [];
            foreach ( $invalidated as $mid => $unused ) {
                $kept[ (string) $mid ] = self::now();
            }
            update_option( self::OPTION . '_invalidated', $kept, false );
        }
        self::put( $id, null );
        if ( ! empty( $c['active'] ) && class_exists( 'PressHub_AI_Memory_Bridge' ) && PressHub_AI_Memory_Bridge::enabled() ) {
            PressHub_AI_Memory_Bridge::queue_forget( [ self::document_id( $id ) ] );
        }
        self::audit( 'correction_deleted', $id, [ 'fact' => self::clip( (string) $c['fact'], 120 ) ] );
        return true;
    }

    // ---------------------------------------------------------------------
    // Hindsight: the correction's own document
    // ---------------------------------------------------------------------

    public static function document_id( string $id ): string {
        return self::DOCUMENT_PREFIX . $id;
    }

    /** True for the document id of a correction. */
    public static function is_correction_document( string $document_id ): bool {
        return 0 === strpos( $document_id, self::DOCUMENT_PREFIX );
    }

    /**
     * A correction as a Hindsight document, null when it is gone or off.
     *
     * @return array{document_id: string, content: string, timestamp: string, context: string, metadata: array}|null
     */
    public static function document( string $id ): ?array {
        $c = self::get( $id );
        if ( null === $c || empty( $c['active'] ) ) {
            return null;
        }
        $content = sprintf( "Διόρθωση της σύνταξης του PressHub (ισχύει από %s). Αυτό είναι το σωστό και αντικαθιστά ό,τι γράφτηκε παλιότερα:\n%s", $c['since'], $c['fact'] );
        // The wrong statement stays out: Hindsight would extract it as a fact.
        $content .= "\nΑφορά: " . implode( ', ', (array) $c['match'] );
        return [
            'document_id' => self::document_id( $id ),
            'content'     => $content,
            'timestamp'   => gmdate( 'Y-m-d\TH:i:s\Z', (int) ( $c['updated_at'] ?? self::now() ) ),
            'context'     => 'PressHub editor correction: authoritative, supersedes earlier coverage',
            'metadata'    => [
                'source'     => 'correction',
                'date'       => (string) $c['since'],
                'correction' => $id,
            ],
        ];
    }

    /** The worker stored a correction's document. */
    public static function retained( string $id ): void {
        $c = self::get( $id );
        if ( null === $c || empty( $c['active'] ) ) {
            return; // Switched off while the retain was out: the queued forget deletes the document.
        }
        self::update_hindsight( $id, [ 'retain' => 'done', 'retained_at' => self::now() ] + self::no_error() );
    }

    /** Clears the last error once a job of the correction has worked. */
    private static function no_error(): array {
        return [ 'error' => '', 'error_at' => 0, 'error_kind' => '' ];
    }

    /** True when the correction exists and is in use (recall keeps only those). */
    public static function is_active( string $id ): bool {
        $c = self::get( $id );
        return null !== $c && ! empty( $c['active'] );
    }

    // ---------------------------------------------------------------------
    // Hindsight: finding and invalidating wrong memories
    // ---------------------------------------------------------------------

    /** What a search for a correction's wrong memories asks Hindsight. */
    public static function search_queries( array $c ): array {
        $queries = [];
        if ( '' !== (string) ( $c['wrong'] ?? '' ) ) {
            $queries[] = (string) $c['wrong'];
        }
        $queries[] = (string) ( $c['fact'] ?? '' );
        foreach ( (array) ( $c['match'] ?? [] ) as $phrase ) {
            $queries[] = (string) $phrase;
        }
        return array_values( array_unique( array_filter( array_map( 'trim', $queries ), 'strlen' ) ) );
    }

    /**
     * Ask the worker to search Hindsight for the memories this correction is about.
     *
     * @return true|WP_Error
     */
    public static function find( string $id ) {
        $c = self::get( $id );
        if ( null === $c ) {
            return new WP_Error( 'not_found', __( 'That correction no longer exists.', 'presshub-ai-editor' ) );
        }
        if ( ! class_exists( 'PressHub_AI_Memory_Bridge' ) || ! PressHub_AI_Memory_Bridge::enabled() ) {
            return new WP_Error( 'off', __( 'Long-term memory (Hindsight) is off, so there is nothing to search.', 'presshub-ai-editor' ) );
        }
        PressHub_AI_Memory_Bridge::queue_search( $id, self::search_queries( $c ) );
        self::update_hindsight( $id, [ 'search' => [ 'status' => 'pending', 'queued_at' => self::now(), 'memories' => (array) ( $c['hindsight']['search']['memories'] ?? [] ) ] ] );
        self::audit( 'correction_search_queued', $id, [] );
        return true;
    }

    /** The worker found memories for a correction's search. */
    public static function search_done( string $id, array $raw ): void {
        $c = self::get( $id );
        if ( null === $c ) {
            return;
        }
        $own  = self::document_id( $id );
        $out  = [];
        foreach ( $raw as $m ) {
            if ( ! is_array( $m ) ) {
                continue;
            }
            $mid  = self::memory_id( $m['id'] ?? '' );
            $text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) ( $m['text'] ?? '' ) ) ) );
            $doc  = (string) ( $m['document_id'] ?? '' );
            if ( '' === $mid || '' === $text || $doc === $own || isset( $out[ $mid ] ) ) {
                continue;
            }
            $out[ $mid ] = [
                'id'          => $mid,
                'text'        => self::clip( $text, self::FOUND_CHARS ),
                'date'        => substr( (string) ( $m['date'] ?? '' ), 0, 10 ),
                'document_id' => self::clip( $doc, 120 ),
            ];
            if ( count( $out ) >= self::MAX_FOUND ) {
                break;
            }
        }
        // Memories that name the correction's people or terms first.
        $patterns = array_filter( array_map( [ __CLASS__, 'phrase_pattern' ], (array) $c['match'] ) );
        $scored   = [];
        $i        = 0;
        foreach ( $out as $mid => $m ) {
            $folded = self::fold( $m['text'] );
            $hits   = 0;
            foreach ( $patterns as $re ) {
                $hits += (int) preg_match( $re, $folded );
            }
            $scored[] = [ $hits, $i++, $m ];
        }
        usort( $scored, static function ( $a, $b ) {
            return [ $b[0], $a[1] ] <=> [ $a[0], $b[1] ];
        } );
        self::update_hindsight( $id, [ 'search' => [
            'status'   => 'done',
            'at'       => self::now(),
            'memories' => array_map( static function ( $s ) { return $s[2]; }, $scored ),
        ] ] + self::no_error() );
    }

    /** Hindsight memory ids are UUIDs; anything else is refused. */
    public static function memory_id( $raw ): string {
        $raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';
        return 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $raw ) ? $raw : '';
    }

    /**
     * Invalidate the ticked memories of a correction's last search in Hindsight.
     * They leave the recall caches now; Hindsight drops them when the worker
     * has run the job.
     *
     * @return int|WP_Error Memories queued.
     */
    public static function invalidate( string $id, array $memory_ids ) {
        $c = self::get( $id );
        if ( null === $c ) {
            return new WP_Error( 'not_found', __( 'That correction no longer exists.', 'presshub-ai-editor' ) );
        }
        if ( ! class_exists( 'PressHub_AI_Memory_Bridge' ) || ! PressHub_AI_Memory_Bridge::enabled() ) {
            return new WP_Error( 'off', __( 'Long-term memory (Hindsight) is off.', 'presshub-ai-editor' ) );
        }
        $found = [];
        foreach ( (array) ( $c['hindsight']['search']['memories'] ?? [] ) as $m ) {
            $found[ (string) ( $m['id'] ?? '' ) ] = $m;
        }
        $ids = [];
        foreach ( $memory_ids as $mid ) {
            $mid = self::memory_id( $mid );
            if ( '' !== $mid && isset( $found[ $mid ] ) ) {
                $ids[ $mid ] = true;
            }
        }
        $ids = array_slice( array_keys( $ids ), 0, self::MAX_INVALIDATE );
        if ( empty( $ids ) ) {
            return new WP_Error( 'none', __( 'Tick the memories that state the wrong fact first.', 'presshub-ai-editor' ) );
        }
        $reason = self::clip( sprintf( 'PressHub correction %s: %s', $id, (string) $c['fact'] ), 300 );
        PressHub_AI_Memory_Bridge::queue_invalidate( $id, $ids, $reason );
        PressHub_AI_Memory_Bridge::forget_cached( $ids );

        $invalidated = (array) ( $c['hindsight']['invalidated'] ?? [] );
        foreach ( $ids as $mid ) {
            $invalidated[ $mid ] = [ 'text' => (string) $found[ $mid ]['text'], 'date' => (string) $found[ $mid ]['date'], 'status' => 'pending', 'at' => self::now() ];
        }
        $remaining = array_values( array_filter( (array) ( $c['hindsight']['search']['memories'] ?? [] ), static function ( $m ) use ( $ids ) {
            return ! in_array( (string) ( $m['id'] ?? '' ), $ids, true );
        } ) );
        $search             = (array) ( $c['hindsight']['search'] ?? [] );
        $search['memories'] = $remaining;
        self::update_hindsight( $id, [ 'invalidated' => $invalidated, 'search' => $search ] );
        self::audit( 'correction_invalidate_queued', $id, [ 'memories' => $ids ] );
        return count( $ids );
    }

    /**
     * The worker invalidated memories in Hindsight.
     *
     * @param string[] $done    Ids Hindsight invalidated.
     * @param string[] $missing Ids Hindsight no longer has.
     */
    public static function invalidate_done( string $id, array $done, array $missing = [] ): void {
        $c = self::get( $id );
        if ( null === $c ) {
            return;
        }
        $invalidated = (array) ( $c['hindsight']['invalidated'] ?? [] );
        foreach ( array_merge( $done, $missing ) as $mid ) {
            $mid = (string) $mid;
            if ( isset( $invalidated[ $mid ] ) ) {
                $invalidated[ $mid ]['status'] = in_array( $mid, $missing, true ) ? 'missing' : 'done';
                $invalidated[ $mid ]['at']     = self::now();
            }
        }
        self::update_hindsight( $id, [ 'invalidated' => $invalidated ] + self::no_error() );
    }

    /** A Hindsight job of a correction failed (kind: retain, search, invalidate). */
    public static function job_failed( string $id, string $kind, string $error, bool $final ): void {
        $c = self::get( $id );
        if ( null === $c ) {
            return;
        }
        $state = [ 'error' => self::clip( $error, 300 ), 'error_at' => self::now(), 'error_kind' => $kind ];
        if ( $final && 'search' === $kind ) {
            $search           = (array) ( $c['hindsight']['search'] ?? [] );
            $search['status'] = 'failed';
            $state['search']  = $search;
        }
        if ( $final && 'retain' === $kind ) {
            $state['retain'] = 'failed';
        }
        if ( $final && 'invalidate' === $kind ) {
            $invalidated = (array) ( $c['hindsight']['invalidated'] ?? [] );
            foreach ( $invalidated as $mid => $m ) {
                if ( 'pending' === ( $m['status'] ?? '' ) ) {
                    $invalidated[ $mid ]['status'] = 'failed';
                }
            }
            $state['invalidated'] = $invalidated;
        }
        self::update_hindsight( $id, $state );
    }

    /**
     * Ids of every memory an editor invalidated (done or still with the
     * worker): recall leaves them out even before Hindsight has dropped them.
     *
     * @return array<string, true>
     */
    public static function invalidated_ids(): array {
        $ids  = [];
        $kept = get_option( self::OPTION . '_invalidated', [] );
        foreach ( is_array( $kept ) ? $kept : [] as $mid => $unused ) {
            $ids[ (string) $mid ] = true;
        }
        foreach ( self::all() as $c ) {
            foreach ( (array) ( $c['hindsight']['invalidated'] ?? [] ) as $mid => $m ) {
                if ( 'failed' !== ( $m['status'] ?? '' ) ) {
                    $ids[ (string) $mid ] = true;
                }
            }
        }
        return $ids;
    }

    // ---------------------------------------------------------------------
    // Memory page
    // ---------------------------------------------------------------------

    private static function post_url(): string {
        return function_exists( 'admin_url' ) ? admin_url( 'admin-post.php' ) : 'admin-post.php';
    }

    private static function form_open( string $action ): string {
        return '<form method="post" action="' . esc_url( self::post_url() ) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />'
            . ( function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::NONCE, '_wpnonce', true, false ) : '' );
    }

    private static function notice( string $code ): string {
        $ok = [
            'saved'       => __( 'Correction saved. Long-term memory is off, so it is not sent to Hindsight.', 'presshub-ai-editor' ),
            'saved_hs'    => __( 'Correction saved. It goes to Hindsight when the worker next runs.', 'presshub-ai-editor' ),
            'deleted'     => __( 'Correction removed.', 'presshub-ai-editor' ),
            'searching'   => __( 'Searching Hindsight. Reload this page in a minute to see what it found.', 'presshub-ai-editor' ),
            'invalidated' => __( 'The ticked memories are left out of recall from now on and will be invalidated in Hindsight when the worker next runs.', 'presshub-ai-editor' ),
        ];
        if ( isset( $ok[ $code ] ) ) {
            return '<div class="notice notice-success inline"><p>' . esc_html( $ok[ $code ] ) . '</p></div>';
        }
        return '';
    }

    /** The message of an error code passed back to the page. */
    public static function error_text( string $code ): string {
        $texts = [
            'no_fact'   => __( 'Write the correct fact.', 'presshub-ai-editor' ),
            'no_match'  => __( 'Add at least one name or term the correction is about (one word needs 4 letters or more).', 'presshub-ai-editor' ),
            'not_found' => __( 'That correction no longer exists.', 'presshub-ai-editor' ),
            'full'      => sprintf( /* translators: %d: number of corrections */ __( 'There are already %d corrections. Remove ones that no longer matter first.', 'presshub-ai-editor' ), self::MAX_CORRECTIONS ),
            'off'       => __( 'Long-term memory (Hindsight) is off.', 'presshub-ai-editor' ),
            'none'      => __( 'Tick the memories that state the wrong fact first.', 'presshub-ai-editor' ),
        ];
        return $texts[ $code ] ?? __( 'The correction could not be saved.', 'presshub-ai-editor' );
    }

    /** The "Corrections" section of the Memory page. */
    public static function build_section( array $query = [] ): string {
        $all     = self::all();
        $hs_on   = class_exists( 'PressHub_AI_Memory_Bridge' ) && PressHub_AI_Memory_Bridge::enabled();
        $editing = isset( $query['correction_edit'] ) ? ( $all[ (string) $query['correction_edit'] ] ?? null ) : null;

        $html  = '<div class="presshub-memory-corrections" id="' . esc_attr( self::ANCHOR ) . '"><h2>' . esc_html__( 'Corrections', 'presshub-ai-editor' ) . '</h2>';
        $html .= '<p class="description">' . esc_html__( 'Facts the AI got wrong, corrected by you in the long-term memory (Hindsight). A correction is stored in Hindsight and comes first, marked as overriding older coverage, whenever the dossier, briefing, podcast or Shorts recall memories about its people or terms. Then find the memories that state the wrong fact and invalidate them, so recall stops returning them.', 'presshub-ai-editor' ) . '</p>';
        if ( ! $hs_on ) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html__( 'Long-term memory (Hindsight) is off (Daily Briefing, Sources, Daily dossier), so corrections are kept here but not used.', 'presshub-ai-editor' ) . '</p></div>';
        }

        if ( isset( $query['correction'] ) ) {
            $html .= self::notice( (string) $query['correction'] );
        }
        if ( isset( $query['correction_error'] ) ) {
            $html .= '<div class="notice notice-error inline"><p>' . esc_html( self::error_text( (string) $query['correction_error'] ) ) . '</p></div>';
        }

        $html .= self::build_form( $editing );

        if ( empty( $all ) ) {
            return $html . '<p class="presshub-memory-empty">' . esc_html__( 'No corrections yet.', 'presshub-ai-editor' ) . '</p></div>';
        }
        foreach ( $all as $id => $c ) {
            $html .= self::build_item( (string) $id, (array) $c, $hs_on );
        }
        return $html . '</div>';
    }

    private static function build_form( ?array $c ): string {
        $id    = (string) ( $c['id'] ?? '' );
        $html  = '<details class="presshub-correction-form"' . ( null !== $c ? ' open' : '' ) . '><summary><strong>'
            . ( null !== $c ? esc_html__( 'Edit correction', 'presshub-ai-editor' ) : esc_html__( 'Add a correction', 'presshub-ai-editor' ) ) . '</strong></summary>';
        $html .= self::form_open( self::POST_SAVE );
        $html .= '<input type="hidden" name="correction_id" value="' . esc_attr( $id ) . '" />';
        $html .= '<p><label for="presshub-correction-fact"><strong>' . esc_html__( 'Correct fact', 'presshub-ai-editor' ) . '</strong></label><br />'
            . '<textarea id="presshub-correction-fact" name="fact" rows="3" class="large-text" required maxlength="' . esc_attr( (string) self::FACT_MAX ) . '">' . esc_textarea( (string) ( $c['fact'] ?? '' ) ) . '</textarea>'
            . '<span class="description">' . esc_html__( 'Written as you want the AI to know it, for example: "Volt has no MPs in the House elected in May 2026. Alexandra Attalidou was a Volt MP from 2021 to 2026 and is no longer an MP."', 'presshub-ai-editor' ) . '</span></p>';
        $html .= '<p><label for="presshub-correction-wrong"><strong>' . esc_html__( 'What was wrong (optional)', 'presshub-ai-editor' ) . '</strong></label><br />'
            . '<input type="text" id="presshub-correction-wrong" name="wrong" class="large-text" maxlength="' . esc_attr( (string) self::WRONG_MAX ) . '" value="' . esc_attr( (string) ( $c['wrong'] ?? '' ) ) . '" />'
            . '<span class="description">' . esc_html__( 'The wrong statement, for example: "Attalidou is a Volt MP". Used to search Hindsight for the memories that state it. It is not stored in Hindsight.', 'presshub-ai-editor' ) . '</span></p>';
        $html .= '<p><label for="presshub-correction-match"><strong>' . esc_html__( 'Names and terms it is about', 'presshub-ai-editor' ) . '</strong></label><br />'
            . '<textarea id="presshub-correction-match" name="match" rows="3" class="large-text" required>' . esc_textarea( implode( "\n", (array) ( $c['match'] ?? [] ) ) ) . '</textarea>'
            . '<span class="description">' . esc_html( sprintf( /* translators: 1: max phrases, 2: min letters */ __( 'One per line, up to %1$d, in each language you publish in (for example Ατταλίδου, Attalidou, Volt). They go into the Hindsight document so recall finds it, and into the search for wrong memories. One word needs %2$d letters or more.', 'presshub-ai-editor' ), self::MAX_MATCH, self::MIN_WORD ) ) . '</span></p>';
        $html .= '<p><label for="presshub-correction-since">' . esc_html__( 'True since', 'presshub-ai-editor' ) . '</label> '
            . '<input type="date" id="presshub-correction-since" name="since" value="' . esc_attr( (string) ( $c['since'] ?? self::today() ) ) . '" /> '
            . '<label><input type="checkbox" name="active" value="1"' . ( null === $c || ! empty( $c['active'] ) ? ' checked' : '' ) . ' /> ' . esc_html__( 'In use', 'presshub-ai-editor' ) . '</label></p>';
        $html .= '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save correction', 'presshub-ai-editor' ) . '</button>';
        if ( null !== $c ) {
            $cancel = class_exists( 'PressHub_Admin_Menu' ) ? PressHub_Admin_Menu::url( 'presshub-ai-memory' ) : 'admin.php?page=presshub-ai-memory';
            $html  .= ' <a class="button" href="' . esc_url( $cancel . '#' . self::ANCHOR ) . '">' . esc_html__( 'Cancel', 'presshub-ai-editor' ) . '</a>';
        }
        return $html . '</p></form></details>';
    }

    private static function hindsight_status( array $c ): string {
        $hs = (array) ( $c['hindsight'] ?? [] );
        if ( empty( $c['active'] ) ) {
            return __( 'Not in use, so not in Hindsight.', 'presshub-ai-editor' );
        }
        switch ( (string) ( $hs['retain'] ?? '' ) ) {
            case 'done':
                return sprintf( /* translators: %s: date and time */ __( 'Stored in Hindsight %s.', 'presshub-ai-editor' ), self::when( (int) ( $hs['retained_at'] ?? 0 ) ) );
            case 'failed':
                return __( 'Hindsight could not store it.', 'presshub-ai-editor' );
            case 'pending':
                return __( 'Waiting for the worker to store it in Hindsight.', 'presshub-ai-editor' );
        }
        return __( 'Not in Hindsight yet. Save it again to send it.', 'presshub-ai-editor' );
    }

    private static function when( int $t ): string {
        if ( $t <= 0 ) {
            return '';
        }
        return function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d H:i', $t ) : gmdate( 'Y-m-d H:i', $t );
    }

    private static function build_item( string $id, array $c, bool $hs_on ): string {
        $edit_url = class_exists( 'PressHub_Admin_Menu' ) ? PressHub_Admin_Menu::url( 'presshub-ai-memory', [ 'correction_edit' => $id ] ) : 'admin.php?page=presshub-ai-memory&correction_edit=' . rawurlencode( $id );
        $html     = '<div class="presshub-correction card">';
        $html    .= '<p><strong>' . esc_html( (string) $c['fact'] ) . '</strong>' . ( empty( $c['active'] ) ? ' <span class="presshub-memory-badge">' . esc_html__( 'Not in use', 'presshub-ai-editor' ) . '</span>' : '' ) . '</p>';
        if ( '' !== (string) ( $c['wrong'] ?? '' ) ) {
            $html .= '<p>' . esc_html__( 'Wrong:', 'presshub-ai-editor' ) . ' <del>' . esc_html( (string) $c['wrong'] ) . '</del></p>';
        }
        $html .= '<p class="description">' . esc_html( sprintf( /* translators: 1: names and terms, 2: date */ __( 'About: %1$s. True since %2$s.', 'presshub-ai-editor' ), implode( ', ', (array) $c['match'] ), (string) $c['since'] ) ) . '</p>';

        $html .= '<p><a class="button button-small" href="' . esc_url( $edit_url . '#' . self::ANCHOR ) . '">' . esc_html__( 'Edit', 'presshub-ai-editor' ) . '</a> ';
        $html .= self::form_open( self::POST_DELETE ) . '<input type="hidden" name="correction_id" value="' . esc_attr( $id ) . '" />'
            . '<button type="submit" class="button button-small button-link-delete">' . esc_html__( 'Remove', 'presshub-ai-editor' ) . '</button></form></p>';

        if ( ! $hs_on ) {
            return $html . '</div>';
        }
        $hs    = (array) ( $c['hindsight'] ?? [] );
        $html .= '<h4>' . esc_html__( 'Hindsight', 'presshub-ai-editor' ) . '</h4><p>' . esc_html( self::hindsight_status( $c ) ) . '</p>';
        if ( ! empty( $hs['error'] ) ) {
            $html .= '<p class="description">' . esc_html( sprintf( /* translators: 1: date and time, 2: error */ __( 'Last error (%1$s): %2$s', 'presshub-ai-editor' ), self::when( (int) ( $hs['error_at'] ?? 0 ) ), (string) $hs['error'] ) ) . '</p>';
        }

        $search = (array) ( $hs['search'] ?? [] );
        $html  .= self::form_open( self::POST_FIND ) . '<input type="hidden" name="correction_id" value="' . esc_attr( $id ) . '" />'
            . '<p><button type="submit" class="button">' . esc_html__( 'Find wrong memories in Hindsight', 'presshub-ai-editor' ) . '</button> ';
        if ( 'pending' === ( $search['status'] ?? '' ) ) {
            $html .= '<span class="description">' . esc_html__( 'Searching. Reload this page in a minute. The worker needs version 1.18.0 or later.', 'presshub-ai-editor' ) . '</span>';
        } elseif ( 'failed' === ( $search['status'] ?? '' ) ) {
            $html .= '<span class="description">' . esc_html__( 'The search failed. See the error above.', 'presshub-ai-editor' ) . '</span>';
        } elseif ( 'done' === ( $search['status'] ?? '' ) ) {
            $html .= '<span class="description">' . esc_html( sprintf( /* translators: %s: date and time */ __( 'Searched %s.', 'presshub-ai-editor' ), self::when( (int) ( $search['at'] ?? 0 ) ) ) ) . '</span>';
        }
        $html .= '</p></form>';

        $found = (array) ( $search['memories'] ?? [] );
        if ( 'done' === ( $search['status'] ?? '' ) && empty( $found ) ) {
            $html .= '<p class="presshub-memory-empty">' . esc_html__( 'Hindsight found no other memories about this.', 'presshub-ai-editor' ) . '</p>';
        }
        if ( ! empty( $found ) ) {
            $html .= self::form_open( self::POST_INVALIDATE ) . '<input type="hidden" name="correction_id" value="' . esc_attr( $id ) . '" />';
            $html .= '<p>' . esc_html__( 'Tick the memories that state the wrong fact. Leave the ones that are right, or that only report what someone said at the time.', 'presshub-ai-editor' ) . '</p>';
            $html .= '<table class="widefat striped"><thead><tr><td class="check-column"><span class="screen-reader-text">' . esc_html__( 'Wrong', 'presshub-ai-editor' ) . '</span></td><th>' . esc_html__( 'Date', 'presshub-ai-editor' ) . '</th><th>' . esc_html__( 'Memory', 'presshub-ai-editor' ) . '</th></tr></thead><tbody>';
            foreach ( $found as $m ) {
                $mid   = (string) ( $m['id'] ?? '' );
                $field = 'presshub-correction-' . $id . '-' . $mid;
                $html .= '<tr><th scope="row" class="check-column"><input type="checkbox" name="memory_ids[]" value="' . esc_attr( $mid ) . '" id="' . esc_attr( $field ) . '" /></th>'
                    . '<td>' . esc_html( (string) ( $m['date'] ?? '' ) ) . '</td>'
                    . '<td><label for="' . esc_attr( $field ) . '">' . esc_html( (string) ( $m['text'] ?? '' ) ) . '</label></td></tr>';
            }
            $html .= '</tbody></table><p><button type="submit" class="button button-secondary">' . esc_html__( 'Invalidate ticked memories', 'presshub-ai-editor' ) . '</button></p></form>';
        }

        $invalidated = (array) ( $hs['invalidated'] ?? [] );
        if ( ! empty( $invalidated ) ) {
            $labels = [
                'pending' => __( 'waiting for the worker', 'presshub-ai-editor' ),
                'done'    => __( 'invalidated', 'presshub-ai-editor' ),
                'missing' => __( 'already gone from Hindsight', 'presshub-ai-editor' ),
                'failed'  => __( 'failed', 'presshub-ai-editor' ),
            ];
            $html .= '<details><summary>' . esc_html( sprintf( /* translators: %d: count */ __( 'Invalidated memories (%d)', 'presshub-ai-editor' ), count( $invalidated ) ) ) . '</summary><ul>';
            foreach ( $invalidated as $m ) {
                $html .= '<li><del>' . esc_html( (string) ( $m['text'] ?? '' ) ) . '</del> <span class="description">(' . esc_html( (string) ( $m['date'] ?? '' ) ) . ', ' . esc_html( $labels[ (string) ( $m['status'] ?? '' ) ] ?? (string) ( $m['status'] ?? '' ) ) . ')</span></li>';
            }
            $html .= '</ul></details>';
        }
        return $html . '</div>';
    }

    // ---------------------------------------------------------------------
    // admin-post handlers
    // ---------------------------------------------------------------------

    private static function guard(): void {
        check_admin_referer( self::NONCE );
        if ( ! class_exists( 'PressHub_AI_Memory_Editor' ) || ! PressHub_AI_Memory_Editor::can_edit() ) {
            wp_die( esc_html__( 'You do not have permission to edit editorial memory.', 'presshub-ai-editor' ) );
        }
    }

    private static function posted( string $key ): string {
        return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- guard() checked it.
    }

    private static function back( array $args ): void {
        $url = class_exists( 'PressHub_Admin_Menu' ) ? PressHub_Admin_Menu::url( 'presshub-ai-memory', $args ) : add_query_arg( $args, admin_url( 'admin.php?page=presshub-ai-memory' ) );
        wp_safe_redirect( $url . '#' . self::ANCHOR );
        exit;
    }

    private static function back_with( $res, string $ok, array $extra = [] ): void {
        if ( is_wp_error( $res ) ) {
            // The code, not the message: no free text in the URL, and nothing to double-encode.
            self::back( $extra + [ 'correction_error' => sanitize_key( (string) $res->get_error_code() ) ] );
        }
        self::back( [ 'correction' => $ok ] );
    }

    public static function handle_save(): void {
        self::guard();
        $id  = sanitize_key( self::posted( 'correction_id' ) );
        $res = self::save( [
            'fact'   => self::posted( 'fact' ),
            'wrong'  => self::posted( 'wrong' ),
            'match'  => self::posted( 'match' ),
            'since'  => self::posted( 'since' ),
            'active' => '' !== self::posted( 'active' ),
        ], $id );
        $hs = class_exists( 'PressHub_AI_Memory_Bridge' ) && PressHub_AI_Memory_Bridge::enabled();
        self::back_with( $res, $hs ? 'saved_hs' : 'saved', '' !== $id ? [ 'correction_edit' => $id ] : [] );
    }

    public static function handle_delete(): void {
        self::guard();
        self::back_with( self::delete( sanitize_key( self::posted( 'correction_id' ) ) ), 'deleted' );
    }

    public static function handle_find(): void {
        self::guard();
        self::back_with( self::find( sanitize_key( self::posted( 'correction_id' ) ) ), 'searching' );
    }

    public static function handle_invalidate(): void {
        self::guard();
        $ids = isset( $_POST['memory_ids'] ) && is_array( $_POST['memory_ids'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['memory_ids'] ) ) : []; // phpcs:ignore WordPress.Security.NonceVerification -- guard() checked it.
        self::back_with( self::invalidate( sanitize_key( self::posted( 'correction_id' ) ), $ids ), 'invalidated' );
    }

    private static function audit( string $event, string $id, array $details ): void {
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( $event, 'correction', $id, $details );
        }
    }
}
