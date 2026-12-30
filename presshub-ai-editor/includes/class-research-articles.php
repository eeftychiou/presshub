<?php
/**
 * PressHub_AI_Research_Articles — the #411 daily research-article run state
 * machine and the #428 slice 2 integration with the AI journalist team.
 *
 * One working draft post per date + topic key; topic choice and the evidence
 * pack come from #411 slices 1-2 (#429, #433, #434). The team replaces only
 * the drafting stage when its master switch is on; when it is off, or after a
 * team failure with the fallback switch on, the single writer (#411 path)
 * drafts the same post. All articles stay Pending and pass the existing image,
 * automatic SEO, internal links and QA gate steps; nothing is published
 * automatically in this slice.
 *
 * State (not settings):
 *  - option `presshub_ai_research_articles_run_<date>`: daily run record;
 *  - option `presshub_ai_research_articles_lock`: the short daily lock;
 *  - option `presshub_ai_research_articles_runs`: dates with a run record;
 *  - option `presshub_ai_research_articles_posts`: date:topic => working post ID;
 *  - option `presshub_ai_journalist_team_lock_<md5(date:topic)>`: per-post lock.
 * Run/lock state is pruned after 7 days only when no active team marker
 * (draft/fallback/awaiting_approval/comments_open/corrected_pending_gate)
 * remains; post markers and history stay. Uninstall removes it all.
 *
 * @package PressHub_AI_Editor
 * @since 2.123.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Research_Articles {

    const RUN_PREFIX      = 'presshub_ai_research_articles_run_';
    const RUN_INDEX       = 'presshub_ai_research_articles_runs';
    const POSTS_OPTION    = 'presshub_ai_research_articles_posts';
    const LOCK_OPTION     = 'presshub_ai_research_articles_lock';
    const POST_LOCK_PREFIX = 'presshub_ai_journalist_team_lock_';

    const META_DATE        = '_presshub_research_article_date';
    const META_TOPIC_KEY   = '_presshub_research_article_topic_key';
    const META_STORY_KEY   = '_presshub_research_article_story_key';
    const META_SOURCES     = '_presshub_research_article_sources';
    const META_STATE       = '_presshub_journalist_team_state';
    const META_FALLBACK    = '_presshub_research_article_fallback';
    const META_FALLBACK_REASON = '_presshub_research_article_fallback_reason';
    const META_LAST_FAILURE = '_presshub_journalist_team_last_failure';
    const META_RECORDS     = '_presshub_generation_record_ids';
    const META_WARNING     = '_presshub_research_article_warning';
    const META_WARNINGS    = '_presshub_research_article_warnings';
    const META_SCHEDULED_SLOT = '_presshub_research_article_slot';
    const PIPELINE_FIRED_OPTION = 'presshub_ai_research_articles_pipeline_fired';

    const STATE_DRAFT       = 'draft';
    const STATE_FALLBACK    = 'fallback';
    const STATE_HELD        = 'held';
    const STATE_FINALISED   = 'finalised';
    const ACTIVE_MARKERS    = [ 'draft', 'fallback', 'awaiting_approval', 'comments_open', 'corrected_pending_gate' ];
    const TERMINAL_MARKERS  = [ 'finalised', 'held', 'scheduled', 'published' ];

    const RUN_ACTION       = 'presshub_ai_research_articles_run_now';
    const RETRY_ACTION     = 'presshub_ai_research_articles_retry_topic';
    const TICK_HOOK        = 'presshub_ai_research_articles_tick';
    const STEP_HOOK        = 'presshub_ai_research_articles_step';
    const COMPLETE_HOOK    = 'presshub_ai_morning_pipeline_complete';

    const LOCK_TTL         = 900;
    const POST_LOCK_TTL    = 900;
    const MAX_ATTEMPTS     = 3;
    const PRUNE_DAYS                 = 7;
    const ATTEMPT_PREFIX             = 'presshub_ai_research_article_attempt_';
    const SAVE_FAIL_TRANSIENT_PREFIX = 'presshub_ai_ra_sf_';

    public static function today(): string {
        return function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', time() ) : gmdate( 'Y-m-d' );
    }

    private static bool $hooks_registered = false;

    public static function register_hooks(): void {
        if ( self::$hooks_registered ) {
            return;
        }
        self::$hooks_registered = true;
        add_action( 'admin_post_' . self::RUN_ACTION, [ __CLASS__, 'handle_run_now' ] );
        add_action( 'admin_post_' . self::RETRY_ACTION, [ __CLASS__, 'handle_retry_topic' ] );
        add_action( self::TICK_HOOK, [ __CLASS__, 'handle_tick' ] );
        add_action( self::STEP_HOOK, [ __CLASS__, 'handle_step' ], 10, 2 );
        add_action( self::COMPLETE_HOOK, [ __CLASS__, 'on_morning_pipeline_complete' ] );
        add_action( 'presshub_ai_prune_memory_entries', [ __CLASS__, 'prune' ] );
        add_action( 'transition_post_status', [ __CLASS__, 'on_post_status_transition' ], 10, 3 );
        add_action( self::TICK_HOOK . '_schedule', [ __CLASS__, 'handle_tick' ] );
        self::ensure_cron_scheduled();
    }

    /** Schedule the hourly watchdog tick once (WP-Cron). */
    public static function ensure_cron_scheduled(): void {
        if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::TICK_HOOK ) && function_exists( 'wp_schedule_event' ) ) {
            wp_schedule_event( time() + 600, 'hourly', self::TICK_HOOK );
        }
    }

    /**
     * Semantic settings check: the research article category must be 0 (site
     * default) or an existing WordPress category, and the AI-use page must be
     * 0 or an existing published WordPress page.
     *
     * @param array $post_data Posted settings values.
     * @return array<string,string> option => error message.
     */
    public static function validate_settings( array $post_data ): array {
        $errors = [];
        $key    = 'presshub_ai_research_articles_category';
        if ( array_key_exists( $key, $post_data ) ) {
            $category = class_exists( 'PressHub_AI_Settings_Storage' )
                ? PressHub_AI_Settings_Storage::sanitize_category_id( $post_data[ $key ] )
                : max( 0, (int) $post_data[ $key ] );
            if ( $category > 0 && ! self::category_exists( $category ) ) {
                $errors[ $key ] = __( 'Choose an existing WordPress category, or 0 for the site default category.', 'presshub-ai-editor' );
            }
        }
        $page_key = 'presshub_ai_research_ai_note_page_id';
        if ( array_key_exists( $page_key, $post_data ) ) {
            $page_id = class_exists( 'PressHub_AI_Settings_Storage' )
                ? PressHub_AI_Settings_Storage::sanitize_research_ai_note_page_id( $post_data[ $page_key ] )
                : max( 0, (int) $post_data[ $page_key ] );
            if ( $page_id > 0 && ! self::ai_note_page_exists( $page_id ) ) {
                $errors[ $page_key ] = __( 'Choose a published WordPress page for the AI-use link, or 0 for none.', 'presshub-ai-editor' );
            }
        }
        return $errors;
    }

    /** #533: whether a page ID is a published WordPress page. */
    public static function ai_note_page_exists( int $page_id ): bool {
        if ( $page_id <= 0 || ! function_exists( 'get_post' ) ) {
            return false;
        }
        $page = get_post( $page_id );
        return $page && 'page' === (string) ( $page->post_type ?? '' ) && 'publish' === (string) ( $page->post_status ?? '' );
    }

    /** #533: published WordPress pages for the AI-use page picker (id => title). */
    public static function ai_note_page_options(): array {
        $pages = [];
        $raw   = [];
        if ( function_exists( 'get_pages' ) ) {
            $raw = get_pages( [ 'post_status' => 'publish', 'sort_column' => 'post_title', 'sort_order' => 'ASC' ] );
        } elseif ( function_exists( 'get_posts' ) ) {
            $raw = get_posts( [ 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 100, 'orderby' => 'title', 'order' => 'ASC' ] );
        }
        foreach ( (array) $raw as $item ) {
            $id = is_object( $item ) ? (int) ( $item->ID ?? 0 ) : ( is_array( $item ) ? (int) ( $item['ID'] ?? 0 ) : (int) $item );
            if ( $id <= 0 ) {
                continue;
            }
            $page = function_exists( 'get_post' ) ? get_post( $id ) : ( is_object( $item ) ? $item : null );
            if ( ! $page || 'page' !== (string) ( $page->post_type ?? '' ) || 'publish' !== (string) ( $page->post_status ?? '' ) ) {
                continue;
            }
            $title         = trim( (string) ( $page->post_title ?? '' ) );
            $pages[ $id ] = '' !== $title ? $title : '#' . $id;
        }
        return $pages;
    }

    /** Whether a WordPress category ID exists (no remote calls). */
    public static function category_exists( int $category_id ): bool {
        if ( $category_id <= 0 ) {
            return false;
        }
        if ( function_exists( 'term_exists' ) ) {
            return (bool) term_exists( $category_id, 'category' );
        }
        if ( function_exists( 'get_term' ) ) {
            $term = get_term( $category_id, 'category' );
            return is_object( $term ) || is_array( $term );
        }
        if ( function_exists( 'get_terms' ) ) {
            foreach ( (array) get_terms( [ 'taxonomy' => 'category', 'hide_empty' => false, 'include' => [ $category_id ] ] ) as $term ) {
                $id = (int) ( is_object( $term ) ? ( $term->term_id ?? 0 ) : ( $term['term_id'] ?? 0 ) );
                if ( $id === $category_id ) {
                    return true;
                }
            }
        }
        return false;
    }

    // ------------------------------------------------------------------
    // Run state, locks and working posts.
    // ------------------------------------------------------------------

    public static function get_run_state( string $date ): ?array {
        $state = get_option( self::RUN_PREFIX . $date, null );
        return is_array( $state ) ? $state : null;
    }

    /**
     * Remove oversized runtime blobs (evidence_pack) before persisting run state
     * to wp_options, preserving compact source_stats for the Hub card.
     */
    private static function strip_topic_runtime_blobs( array $state ): array {
        if ( empty( $state['topics'] ) || ! is_array( $state['topics'] ) ) {
            return $state;
        }
        foreach ( $state['topics'] as $i => $topic ) {
            if ( ! is_array( $topic ) ) {
                continue;
            }
            if ( isset( $topic['evidence_pack'] ) && is_array( $topic['evidence_pack'] ) ) {
                if ( empty( $topic['source_stats'] ) && ! empty( $topic['evidence_pack'] ) ) {
                    $topic['source_stats'] = self::pack_source_stats( $topic['evidence_pack'] );
                }
                unset( $topic['evidence_pack'] );
                $state['topics'][ $i ] = $topic;
            }
        }
        return $state;
    }

    /**
     * Scrub invalid UTF-8 bytes and losslessly encode all 4-byte UTF-8 sequences
     * (emojis, mathematical alphanumeric symbols, and other supplementary-plane
     * characters) as hex HTML entities when retrying wp_options writes.
     *
     * @param mixed $value Array or scalar value.
     * @return mixed
     */
    private static function encode_utf8_for_db( $value ) {
        if ( is_array( $value ) ) {
            $out = [];
            foreach ( $value as $k => $v ) {
                $out[ $k ] = self::encode_utf8_for_db( $v );
            }
            return $out;
        }
        if ( ! is_string( $value ) || '' === $value ) {
            return $value;
        }
        if ( function_exists( 'wp_check_invalid_utf8' ) ) {
            $value = wp_check_invalid_utf8( $value, true );
        } elseif ( function_exists( 'mb_convert_encoding' ) ) {
            $value = (string) mb_convert_encoding( $value, 'UTF-8', 'UTF-8' );
        }
        $encoded = preg_replace_callback(
            '/[\xF0-\xF7][\x80-\xBF]{3}/',
            static function ( array $m ): string {
                $b  = $m[0];
                $cp = ( ( ord( $b[0] ) & 0x07 ) << 18 )
                    | ( ( ord( $b[1] ) & 0x3F ) << 12 )
                    | ( ( ord( $b[2] ) & 0x3F ) << 6 )
                    | ( ord( $b[3] ) & 0x3F );
                return '&#x' . dechex( $cp ) . ';';
            },
            $value
        );
        return is_string( $encoded ) ? $encoded : $value;
    }

    private static function save_fail_transient_key( string $date, string $slug ): string {
        return self::SAVE_FAIL_TRANSIENT_PREFIX . md5( $date . ':' . sanitize_key( sanitize_title( $slug ) ) );
    }

    private static function mark_save_failed_halt( string $date, string $slug ): void {
        if ( '' !== sanitize_key( sanitize_title( $slug ) ) && function_exists( 'set_transient' ) ) {
            set_transient( self::save_fail_transient_key( $date, $slug ), 1, defined( 'DAY_IN_SECONDS' ) ? (int) DAY_IN_SECONDS : 86400 );
        }
    }

    private static function is_save_failed_halted( string $date, string $slug ): bool {
        return '' !== sanitize_key( sanitize_title( $slug ) )
            && function_exists( 'get_transient' )
            && (bool) get_transient( self::save_fail_transient_key( $date, $slug ) );
    }

    /** Public read-only check whether a topic is currently halted after a run-state save failure. */
    public static function is_topic_save_halted( string $date, string $slug ): bool {
        return self::is_save_failed_halted( $date, $slug );
    }

    private static function clear_save_failed_halt( string $date, string $slug ): void {
        if ( '' !== sanitize_key( sanitize_title( $slug ) ) && function_exists( 'delete_transient' ) ) {
            delete_transient( self::save_fail_transient_key( $date, $slug ) );
        }
    }

    public static function save_run_state( string $date, array $state ): bool {
        $state               = self::strip_topic_runtime_blobs( $state );
        $state['date']       = $date;
        $state['updated_at'] = time();
        $option              = self::RUN_PREFIX . $date;
        $before              = get_option( $option, null );
        $saved               = (bool) update_option( $option, $state, false );
        if ( ! $saved ) {
            if ( is_array( $before ) && $before === $state ) {
                $saved = true;
            } else {
                $encoded = self::encode_utf8_for_db( $state );
                $saved   = (bool) update_option( $option, $encoded, false );
                if ( ! $saved ) {
                    $after = get_option( $option, null );
                    if ( is_array( $after ) && $after === $encoded ) {
                        $saved = true;
                    }
                }
                if ( $saved ) {
                    $state = $encoded;
                    if ( class_exists( 'PressHub_AI_Logger' ) ) {
                        PressHub_AI_Logger::warning( 'Saved research articles run state after encoding 4-byte/invalid UTF-8 characters.', [
                            'date' => $date,
                        ] );
                    }
                } else {
                    if ( class_exists( 'PressHub_AI_Logger' ) ) {
                        PressHub_AI_Logger::error( 'Failed to save research articles run state.', [
                            'date'     => $date,
                            'db_error' => ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ) ? (string) ( $GLOBALS['wpdb']->last_error ?? '' ) : '',
                        ] );
                    }
                    return false;
                }
            }
        }
        $index = get_option( self::RUN_INDEX, [] );
        $index = is_array( $index ) ? $index : [];
        if ( ! in_array( $date, $index, true ) ) {
            $index[] = $date;
            update_option( self::RUN_INDEX, array_values( array_unique( $index ) ), false );
        }
        if ( 'failed' === (string) ( $state['status'] ?? '' ) && class_exists( 'PressHub_AI_Research_Notifications' ) ) {
            PressHub_AI_Research_Notifications::maybe_notify_failed_run( $date, $state );
        }
        foreach ( (array) ( $state['topics'] ?? [] ) as $t ) {
            if ( is_array( $t ) && 'pending' !== (string) ( $t['status'] ?? '' ) ) {
                self::clear_save_failed_halt( $date, (string) ( $t['slug'] ?? ( $t['topic_key'] ?? '' ) ) );
            }
        }
        return true;
    }

    private static function delete_run_state( string $date ): void {
        delete_option( self::RUN_PREFIX . $date );
        $index = get_option( self::RUN_INDEX, [] );
        if ( is_array( $index ) ) {
            $index = array_values( array_filter( $index, static function ( $d ) use ( $date ) { return (string) $d !== $date; } ) );
            update_option( self::RUN_INDEX, $index, false );
        }
    }

    public static function post_lock_option( string $date, string $topic_key ): string {
        return self::POST_LOCK_PREFIX . md5( $date . ':' . sanitize_key( $topic_key ) );
    }

    /** @var array<string,string> #578: locks this request holds, option => claim ("expires|token"). */
    private static array $held_locks = [];

    /** #578: whether the real options table can be used for atomic lock claims. */
    private static function has_db_options_table(): bool {
        global $wpdb;
        return isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_var' );
    }

    /**
     * #578: parse a stored lock value into [expires_at, token]. Accepts the
     * "expires|token" claim, an older array (`expires_at`/`token`), a
     * serialized array read straight from the table, or a bare timestamp.
     *
     * @param mixed $value Stored value.
     * @return array{0:int,1:string}
     */
    private static function parse_lock( $value ): array {
        if ( is_string( $value ) && function_exists( 'maybe_unserialize' ) ) {
            $value = maybe_unserialize( $value );
        } elseif ( is_string( $value ) && 0 === strpos( $value, 'a:' ) ) {
            $un    = @unserialize( $value, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- plain array lock rows only.
            $value = false !== $un ? $un : $value;
        }
        if ( is_array( $value ) ) {
            return [ (int) ( $value['expires_at'] ?? 0 ), (string) ( $value['token'] ?? '' ) ];
        }
        $value = (string) $value;
        if ( false !== strpos( $value, '|' ) ) {
            list( $exp, $tok ) = explode( '|', $value, 2 );
            return [ (int) $exp, (string) $tok ];
        }
        return [ (int) $value, '' ];
    }

    private static function forget_option_cache( string $option ): void {
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( $option, 'options' );
            wp_cache_delete( 'notoptions', 'options' );
        }
    }

    /**
     * #578: claim a lock option atomically (INSERT IGNORE on the options
     * table, compare-and-swap takeover of an expired claim). Returns the
     * claim string, or '' when another worker holds an unexpired lock.
     */
    private static function claim_lock( string $option, int $ttl, string $token ): string {
        $now   = time();
        $claim = ( $now + max( 1, $ttl ) ) . '|' . $token;
        if ( self::has_db_options_table() ) {
            global $wpdb;
            $inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no')", $option, $claim ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( 1 !== (int) $inserted ) {
                $held_raw = (string) $wpdb->get_var( $wpdb->prepare( "SELECT `option_value` FROM `{$wpdb->options}` WHERE `option_name` = %s", $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                list( $held_exp ) = self::parse_lock( $held_raw );
                if ( $held_exp > $now ) {
                    return '';
                }
                $taken = $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET `option_value` = %s WHERE `option_name` = %s AND `option_value` = %s", $claim, $option, $held_raw ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                if ( 1 !== (int) $taken ) {
                    return '';
                }
            }
            self::forget_option_cache( $option );
        } else {
            // Unit-test stubs without an options table: read-then-write.
            list( $held_exp ) = self::parse_lock( get_option( $option, '' ) );
            if ( $held_exp > $now ) {
                return '';
            }
            update_option( $option, $claim, false );
        }
        self::$held_locks[ $option ] = $claim;
        return $claim;
    }

    /** #578: release a lock only while it still holds this worker's claim. */
    private static function release_lock( string $option, string $claim ): void {
        unset( self::$held_locks[ $option ] );
        if ( '' === $claim ) {
            return;
        }
        if ( self::has_db_options_table() ) {
            global $wpdb;
            $wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE `option_name` = %s AND `option_value` = %s", $option, $claim ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            self::forget_option_cache( $option );
            return;
        }
        list( , $tok ) = self::parse_lock( get_option( $option, '' ) );
        list( , $mine ) = self::parse_lock( $claim );
        if ( '' !== $mine && hash_equals( $mine, $tok ) ) {
            delete_option( $option );
        }
    }

    /**
     * #578: extend every lock this request holds (called by the orchestrator
     * loop each turn), so a long topic does not lose its locks after the TTL.
     */
    public static function refresh_held_locks(): void {
        foreach ( self::$held_locks as $option => $claim ) {
            list( , $token ) = self::parse_lock( $claim );
            $ttl  = 0 === strpos( $option, self::POST_LOCK_PREFIX ) ? self::POST_LOCK_TTL : self::LOCK_TTL;
            $next = ( time() + $ttl ) . '|' . $token;
            if ( self::has_db_options_table() ) {
                global $wpdb;
                $ok = 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET `option_value` = %s WHERE `option_name` = %s AND `option_value` = %s", $next, $option, $claim ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                self::forget_option_cache( $option );
            } else {
                list( , $cur ) = self::parse_lock( get_option( $option, '' ) );
                $ok = '' !== $token && hash_equals( $token, $cur );
                if ( $ok ) {
                    update_option( $option, $next, false );
                }
            }
            if ( $ok ) {
                self::$held_locks[ $option ] = $next;
            } else {
                unset( self::$held_locks[ $option ] );
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning( 'Research articles lock was taken over by another worker while this one was still running.', [ 'option' => $option ] );
                }
            }
        }
    }

    private static function new_lock_token(): string {
        return function_exists( 'random_bytes' ) ? bin2hex( random_bytes( 8 ) ) : (string) wp_rand( 100000, 999999 ) . (string) wp_rand( 100000, 999999 );
    }

    /** Acquire the per-post lock; a stale lock (past its expiry) is taken over. */
    public static function acquire_post_lock( string $date, string $topic_key, int $ttl = self::POST_LOCK_TTL ) {
        $claim = self::claim_lock( self::post_lock_option( $date, $topic_key ), $ttl, self::new_lock_token() );
        if ( '' === $claim ) {
            return new WP_Error( 'research_post_locked', __( 'Another worker is already drafting this research article. Try again in a few minutes.', 'presshub-ai-editor' ) );
        }
        return true;
    }

    /** Release the per-post lock only when this request still owns it (#578). */
    public static function release_post_lock( string $date, string $topic_key ): void {
        $option = self::post_lock_option( $date, $topic_key );
        self::release_lock( $option, (string) ( self::$held_locks[ $option ] ?? '' ) );
    }

    /** Acquire the short daily run lock. Returns a token or WP_Error. */
    public static function acquire_date_lock( string $date, int $ttl = self::LOCK_TTL ) {
        $token = 'run_' . $date . '_' . self::new_lock_token();
        $claim = self::claim_lock( self::LOCK_OPTION, $ttl, $token );
        if ( '' === $claim ) {
            return new WP_Error( 'research_articles_busy', __( 'A research articles run is already running. Try again in a few minutes.', 'presshub-ai-editor' ) );
        }
        return $token;
    }

    public static function release_date_lock( string $token ): void {
        $claim = (string) ( self::$held_locks[ self::LOCK_OPTION ] ?? '' );
        list( , $held_token ) = self::parse_lock( $claim );
        if ( '' !== $claim && hash_equals( $held_token, $token ) ) {
            self::release_lock( self::LOCK_OPTION, $claim );
        }
    }

    /** Existing working post IDs for one date + topic key, found by post markers. */
    public static function find_working_posts( string $date, string $topic_key ): array {
        $slug = sanitize_title( $topic_key );
        if ( '' === $slug ) {
            return [];
        }
        $ids = [];
        if ( function_exists( 'get_posts' ) ) {
            $found = get_posts( [
                'post_type'        => 'post',
                'post_status'      => 'any',
                'posts_per_page'   => 20,
                'fields'           => 'ids',
                'no_found_rows'    => true,
                'suppress_filters' => false,
                'meta_query'       => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded lookup by research post markers.
                    'relation' => 'AND',
                    [ 'key' => self::META_DATE, 'value' => $date ],
                    [ 'key' => self::META_TOPIC_KEY, 'value' => $slug ],
                ],
            ] );
            foreach ( (array) $found as $item ) {
                $id = is_object( $item ) ? (int) ( $item->ID ?? 0 ) : (int) $item;
                if ( $id > 0 ) {
                    $ids[] = $id;
                }
            }
        }
        $index = get_option( self::POSTS_OPTION, [] );
        $key   = $date . ':' . $slug;
        if ( is_array( $index ) && ! empty( $index[ $key ] ) ) {
            $ids[] = (int) $index[ $key ];
        }
        $ids = array_values( array_unique( $ids ) );
        $out = [];
        foreach ( $ids as $id ) {
            $post = function_exists( 'get_post' ) ? get_post( $id ) : null;
            if ( ! $post || 'post' !== (string) ( $post->post_type ?? 'post' ) || 'trash' === (string) ( $post->post_status ?? '' ) ) {
                continue;
            }
            if ( $date !== (string) get_post_meta( $id, self::META_DATE, true ) ) {
                continue;
            }
            $post_slug = (string) get_post_meta( $id, self::META_TOPIC_KEY, true );
            if ( '' === $post_slug ) {
                $post_slug = (string) get_post_meta( $id, '_topic_key', true );
            }
            if ( $slug !== sanitize_title( $post_slug ) ) {
                continue;
            }
            $out[] = $id;
        }
        return array_values( array_unique( $out ) );
    }

    /**
     * Find or create the one working draft post for a date + topic key.
     *
     * @return int|WP_Error Post ID, or WP_Error when an existing post stops the run.
     */
    public static function ensure_working_post( string $date, array $topic ) {
        $slug = sanitize_title( (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) ) );
        if ( '' === $slug || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return new WP_Error( 'research_invalid_topic', __( 'The research topic key or date is invalid.', 'presshub-ai-editor' ) );
        }
        $existing = self::find_working_posts( $date, $slug );
        if ( count( $existing ) > 1 ) {
            return new WP_Error( 'research_duplicate_posts', __( 'More than one research post exists for this date and topic; the run stopped instead of overwriting them.', 'presshub-ai-editor' ) );
        }
        if ( 1 === count( $existing ) ) {
            $post_id = (int) $existing[0];
            $marker  = (string) get_post_meta( $post_id, self::META_STATE, true );
            if ( '' === $marker ) {
                return new WP_Error( 'research_unmarked_post', __( 'An existing post for this date and topic has no team marker; it belongs to another workflow and was not reused.', 'presshub-ai-editor' ) );
            }
            if ( ! in_array( $marker, self::ACTIVE_MARKERS, true ) ) {
                return new WP_Error( 'research_closed_post', sprintf( /* translators: %s: marker */ __( 'An existing post for this date and topic is already finished (%s) and is not reopened.', 'presshub-ai-editor' ), $marker ) );
            }
            self::remember_post( $date, $slug, $post_id );
            return $post_id;
        }
        $story_key = sanitize_title( (string) ( $topic['story_key'] ?? '' ) );
        $author    = 0;
        if ( function_exists( 'get_users' ) ) {
            $admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ID' ] );
            if ( ! empty( $admins ) ) {
                $author = (int) ( is_object( $admins[0] ) ? $admins[0]->ID : $admins[0] );
            }
        }
        $category = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_articles_category() : 0;
        $postarr  = [
            'post_type'    => 'post',
            'post_status'  => 'draft',
            'post_title'   => sanitize_text_field( (string) ( $topic['title'] ?? '' ) ),
            'post_content' => '',
            'post_excerpt' => '',
            'post_author'  => $author,
            'meta_input'   => [
                self::META_DATE              => $date,
                self::META_TOPIC_KEY         => $slug,
                self::META_STORY_KEY         => $story_key,
                '_topic_key'                 => $slug,
                '_story_key'                 => $story_key,
                self::META_STATE             => self::STATE_DRAFT,
                '_presshub_research_article_path' => 'draft',
            ],
        ];
        if ( $category > 0 ) {
            if ( self::category_exists( $category ) ) {
                $postarr['post_category'] = [ $category ];
            } elseif ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Research article category does not exist; the post uses the site default category.', [ 'category_id' => $category ] );
            }
        }
        $post_id = wp_insert_post( $postarr, true );
        if ( is_wp_error( $post_id ) || (int) $post_id <= 0 ) {
            return new WP_Error( 'research_post_create_failed', __( 'The working draft post could not be created.', 'presshub-ai-editor' ) );
        }
        $post_id = (int) $post_id;
        self::remember_post( $date, $slug, $post_id );
        return $post_id;
    }

    private static function remember_post( string $date, string $slug, int $post_id ): void {
        $index = get_option( self::POSTS_OPTION, [] );
        $index = is_array( $index ) ? $index : [];
        $index[ $date . ':' . $slug ] = $post_id;
        update_option( self::POSTS_OPTION, $index, false );
    }

    // ------------------------------------------------------------------
    // Daily run: start, step, retry, watchdog.
    // ------------------------------------------------------------------

    /** Start the day's run once (topics chosen from #411's topic chooser). */
    public static function start_run( string $date ) {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return new WP_Error( 'research_invalid_date', __( 'Invalid research date.', 'presshub-ai-editor' ) );
        }
        $existing = self::get_run_state( $date );
        $has_morning_topics = false;
        if ( is_array( $existing ) && ! empty( $existing['topics'] ) ) {
            if ( ! empty( $existing['morning_selected'] ) ) {
                $has_morning_topics = true;
            } else {
                foreach ( (array) $existing['topics'] as $et ) {
                    if ( is_array( $et ) && 'editor_email' !== (string) ( $et['source'] ?? '' ) ) {
                        $has_morning_topics = true;
                        break;
                    }
                }
            }
            if ( $has_morning_topics ) {
                return $existing;
            }
        }
        $existing_editor_topics = ( is_array( $existing ) && ! empty( $existing['topics'] ) )
            ? array_values( (array) $existing['topics'] )
            : [];
        if ( ! class_exists( 'PressHub_AI_Research_Topic_Selector' ) ) {
            return new WP_Error( 'research_topic_chooser_unavailable', __( 'The research topic chooser is unavailable.', 'presshub-ai-editor' ) );
        }
        $selected = PressHub_AI_Research_Topic_Selector::select( [ 'date' => $date ] );
        if ( is_wp_error( $selected ) ) {
            if ( ! empty( $existing_editor_topics ) ) {
                return $existing;
            }
            self::save_run_state( $date, [
                'date' => $date, 'status' => 'failed', 'step' => 'topics', 'topics' => [],
                'attempts' => 0, 'started_at' => time(), 'next_at' => 0,
                'error' => $selected->get_error_message(),
            ] );
            return $selected;
        }
        $topics = $existing_editor_topics;
        $existing_slugs = [];
        foreach ( $existing_editor_topics as $et ) {
            if ( is_array( $et ) && ! empty( $et['slug'] ) ) {
                $existing_slugs[ (string) $et['slug'] ] = true;
            }
        }
        foreach ( (array) ( $selected['topics'] ?? [] ) as $topic ) {
            if ( ! is_array( $topic ) ) {
                continue;
            }
            $slug = sanitize_title( (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) ) );
            if ( '' === $slug || isset( $existing_slugs[ $slug ] ) ) {
                continue;
            }
            $topic['slug']                  = $slug;
            $topic['topic_key']             = $slug;
            $topic['status']                = 'pending';
            $topic['post_id']               = 0;
            $topic['attempts']              = 0;
            $topic['next_at']               = 0;
            $topic['path']                  = 'orchestrator';
            $topic['fallback']              = false;
            $topic['error']                 = '';
            $topic['generation_record_ids'] = [];
            $topic['prompt_version_refs']   = [];
            $topics[] = $topic;
        }
        // #463: keep the recall queue warm for every chosen topic as soon as
        // the run starts (the selector already queues; this is idempotent).
        if ( class_exists( 'PressHub_AI_Memory_Bridge' ) && method_exists( 'PressHub_AI_Memory_Bridge', 'queue_research_topic' ) ) {
            foreach ( $topics as $chosen ) {
                PressHub_AI_Memory_Bridge::queue_research_topic(
                    $date,
                    (string) ( $chosen['slug'] ?? '' ),
                    (array) ( $chosen['hindsight_queries'] ?? [] )
                );
            }
        }
        // #565: keep the topic social search queue warm too (idempotent).
        if ( class_exists( 'PressHub_AI_Social_Monitor' ) && method_exists( 'PressHub_AI_Social_Monitor', 'queue_research_search' ) && method_exists( 'PressHub_AI_Social_Monitor', 'research_topic_search_args' ) ) {
            foreach ( $topics as $chosen ) {
                $chosen_slug = sanitize_title( (string) ( $chosen['slug'] ?? '' ) );
                if ( '' === $chosen_slug ) {
                    continue;
                }
                PressHub_AI_Social_Monitor::queue_research_search(
                    $date,
                    $chosen_slug,
                    PressHub_AI_Social_Monitor::research_topic_search_args( $chosen, $date )
                );
            }
        }
        $state = [
            'date'             => $date,
            'status'           => empty( $topics ) ? 'no_topics' : 'running',
            'step'             => 'draft',
            'topics'           => $topics,
            'attempts'         => 0,
            'started_at'       => is_array( $existing ) && ! empty( $existing['started_at'] ) ? (int) $existing['started_at'] : time(),
            'next_at'          => 0,
            'error'            => (string) ( $selected['reason'] ?? '' ),
            'mode'             => (string) ( $selected['status'] ?? '' ),
            'morning_selected' => true,
            'rejections'       => array_values( (array) ( $selected['rejected_slots'] ?? [] ) ),
        ];
        self::save_run_state( $date, $state );
        return $state;
    }

    /** Detect a script-matched supported search language for a seed query text. */
    public static function detect_query_language( string $text ): string {
        $text = trim( $text );
        if ( '' === $text ) {
            return '';
        }
        if ( 1 === preg_match( '/\p{Greek}/u', $text ) ) {
            return 'el';
        }
        if ( 1 === preg_match( '/\p{Cyrillic}/u', $text ) ) {
            return 'ru';
        }
        if ( 1 === preg_match( '/\p{Arabic}/u', $text ) ) {
            return 'ar';
        }
        if ( 1 === preg_match( '/\p{Hebrew}/u', $text ) ) {
            return 'he';
        }
        if ( 1 === preg_match( '/\p{Han}/u', $text ) ) {
            return 'zh';
        }
        if ( 1 === preg_match( '/[A-Za-z]/', $text ) ) {
            return 1 === preg_match( '/[çğıİöşüÇĞÖŞÜ]/u', $text ) ? 'tr' : 'en';
        }
        return '';
    }

    /**
     * Enqueue an ad-hoc research article commissioned by an active editor (e.g. via email).
     * Creates the working post immediately, stores editorial instructions as guidance (never
     * as a verified source), warms discovery queues, and schedules STEP_HOOK asynchronously.
     *
     * @return array|WP_Error
     */
    public static function enqueue_editor_topic( array $args ) {
        $date = isset( $args['date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $args['date'] )
            ? (string) $args['date']
            : self::today();
        $title        = mb_substr( trim( sanitize_text_field( (string) ( $args['title'] ?? '' ) ) ), 0, 160 );
        $instructions = mb_substr( trim( sanitize_textarea_field( (string) ( $args['instructions'] ?? '' ) ) ), 0, 4000 );
        $approver_id  = max( 0, (int) ( $args['approver_id'] ?? 0 ) );
        $message_id   = trim( (string) ( $args['message_id'] ?? '' ) );
        $via          = sanitize_key( (string) ( $args['via'] ?? 'email' ) );
        if ( '' === $via ) {
            $via = 'email';
        }
        if ( '' === $title && '' === $instructions ) {
            return new WP_Error( 'empty_new_article', __( 'A new article request needs a topic title or instructions.', 'presshub-ai-editor' ) );
        }
        if ( '' === $title ) {
            $first_line = '';
            foreach ( preg_split( '/\r\n|\r|\n/', $instructions ) ?: [] as $ln ) {
                $ln = trim( $ln );
                if ( '' !== $ln ) {
                    $first_line = $ln;
                    break;
                }
            }
            $title = mb_substr( '' !== $first_line ? $first_line : $instructions, 0, 120 );
        }
        if ( '' === $instructions ) {
            $instructions = $title;
        }
        $state = self::get_run_state( $date );
        if ( '' !== $message_id && is_array( $state ) ) {
            foreach ( (array) ( $state['topics'] ?? [] ) as $existing_topic ) {
                if ( is_array( $existing_topic ) && $message_id === (string) ( $existing_topic['message_id'] ?? '' ) ) {
                    return [
                        'duplicate' => true,
                        'post_id'   => (int) ( $existing_topic['post_id'] ?? 0 ),
                        'date'      => $date,
                        'slug'      => (string) ( $existing_topic['slug'] ?? '' ),
                        'title'     => (string) ( $existing_topic['title'] ?? $title ),
                        'topic'     => $existing_topic,
                    ];
                }
            }
        }
        $base_slug = sanitize_title( wp_html_excerpt( $title, 60, '' ) );
        $base_slug = preg_replace( '/[^a-z0-9\-]/', '', strtolower( $base_slug ) );
        $base_slug = trim( (string) $base_slug, '-' );
        if ( '' === $base_slug ) {
            $base_slug = 'editor-' . substr( md5( $title . '|' . microtime( true ) ), 0, 8 );
        }
        $used_slugs = [];
        if ( is_array( $state ) ) {
            foreach ( (array) ( $state['topics'] ?? [] ) as $existing_topic ) {
                if ( is_array( $existing_topic ) && ! empty( $existing_topic['slug'] ) ) {
                    $used_slugs[ (string) $existing_topic['slug'] ] = true;
                }
            }
        }
        $slug = $base_slug;
        $seq  = 2;
        while ( isset( $used_slugs[ $slug ] ) ) {
            $slug = $base_slug . '-' . $seq;
            $seq++;
        }

        $seed_query = trim( wp_html_excerpt( $title, 120, '' ) );
        $seed_lang  = self::detect_query_language( $seed_query );
        if ( '' === $seed_lang ) {
            foreach ( preg_split( '/\r\n|\r|\n/', $instructions ) ?: [] as $ln ) {
                $cand_lang = self::detect_query_language( $ln );
                if ( '' !== $cand_lang ) {
                    $seed_query = trim( wp_html_excerpt( $ln, 120, '' ) );
                    $seed_lang  = $cand_lang;
                    break;
                }
            }
        }
        if ( '' === $seed_lang ) {
            $seed_query = trim( $seed_query . ' Cyprus' );
            $seed_lang  = 'en';
        }
        $editor_urls = [];
        if ( preg_match_all( '#https://[^\s<>"\')]+#i', $instructions, $um ) ) {
            foreach ( $um[0] as $u ) {
                $clean_u = esc_url_raw( rtrim( (string) $u, '.,;:!?]' ) );
                if ( '' !== $clean_u ) {
                    $editor_urls[] = $clean_u;
                }
            }
            $editor_urls = array_values( array_unique( $editor_urls ) );
        }

        $topic = [
            'slug'                  => $slug,
            'topic_key'             => $slug,
            'story_key'             => $slug,
            'title'                 => $title,
            'angle'                 => wp_html_excerpt( $instructions, 280, '…' ),
            'story_summary'         => wp_html_excerpt( $instructions, 400, '…' ),
            'editor_instructions'   => $instructions,
            'editor_urls'           => $editor_urls,
            'commissioned_by'       => $approver_id,
            'commissioned_via'      => $via,
            'message_id'            => $message_id,
            'source'                => 'editor_email',
            'web_queries'           => [ [ 'query' => $seed_query, 'language' => $seed_lang ] ],
            'key_questions'         => [],
            'hindsight_queries'     => [ $seed_query ],
            'status'                => 'pending',
            'post_id'               => 0,
            'attempts'              => 0,
            'next_at'               => 0,
            'path'                  => 'orchestrator',
            'fallback'              => false,
            'error'                 => '',
            'generation_record_ids' => [],
            'prompt_version_refs'   => [],
        ];

        $post = self::ensure_working_post( $date, $topic );
        if ( is_wp_error( $post ) ) {
            return $post;
        }
        $post_id          = (int) $post;
        $topic['post_id'] = $post_id;
        update_post_meta( $post_id, '_presshub_research_editor_instructions', $instructions );
        update_post_meta( $post_id, '_presshub_research_commissioned_by', $approver_id );

        if ( ! is_array( $state ) ) {
            $state = [
                'date'             => $date,
                'status'           => 'running',
                'step'             => 'draft',
                'topics'           => [ $topic ],
                'attempts'         => 0,
                'started_at'       => time(),
                'next_at'          => 0,
                'error'            => '',
                'mode'             => 'editor_email',
                'morning_selected' => false,
                'rejections'       => [],
            ];
        } else {
            $state['topics']   = array_values( (array) ( $state['topics'] ?? [] ) );
            $state['topics'][] = $topic;
            $state['status']   = 'running';
            $state['step']     = 'draft';
            $state['error']    = '';
        }
        self::save_run_state( $date, $state );

        if ( class_exists( 'PressHub_AI_Memory_Bridge' ) && method_exists( 'PressHub_AI_Memory_Bridge', 'queue_research_topic' ) ) {
            PressHub_AI_Memory_Bridge::queue_research_topic( $date, $slug, [ $seed_query ] );
        }
        if ( class_exists( 'PressHub_AI_Social_Monitor' ) && method_exists( 'PressHub_AI_Social_Monitor', 'queue_research_search' ) && method_exists( 'PressHub_AI_Social_Monitor', 'research_topic_search_args' ) ) {
            PressHub_AI_Social_Monitor::queue_research_search(
                $date,
                $slug,
                PressHub_AI_Social_Monitor::research_topic_search_args( $topic, $date )
            );
        }
        if ( function_exists( 'wp_schedule_single_event' ) ) {
            wp_schedule_single_event( time() + 1, self::STEP_HOOK, [ $date ] );
        }
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'research_editor_topic_queued', 'research_article', (string) $post_id, [
                'post_id'     => $post_id,
                'date'        => $date,
                'slug'        => $slug,
                'approver_id' => $approver_id,
                'via'         => $via,
                'message_id'  => $message_id,
            ] );
        }
        return [
            'duplicate' => false,
            'post_id'   => $post_id,
            'date'      => $date,
            'slug'      => $slug,
            'title'     => $title,
            'topic'     => $topic,
        ];
    }

    /** Run now: start (if needed) and process the day's pending topics. */
    public static function run_now( string $date = '' ) {
        $date = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : self::today();
        $state = self::start_run( $date );
        if ( is_wp_error( $state ) ) {
            return $state;
        }
        for ( $i = 0; $i < 20; $i++ ) {
            $has_pending = false;
            foreach ( (array) ( $state['topics'] ?? [] ) as $topic ) {
                if ( 'pending' === (string) ( $topic['status'] ?? '' ) ) {
                    $has_pending = true;
                    break;
                }
            }
            if ( ! $has_pending ) {
                break;
            }
            $next = self::step( $date );
            if ( is_wp_error( $next ) ) {
                return $next;
            }
            $state = $next;
        }
        return $state;
    }

    /** #579: topics a watchdog tick may still step, counted back from today (filterable). */
    const WATCHDOG_DAYS = 2;

    /** #579: retry backoff after a failed hard stop, per attempt, in seconds (capped at an hour). */
    const RETRY_BACKOFF = 600;

    /**
     * #578: index of the topic with this slug in a run state, or -1.
     */
    private static function topic_index_by_slug( array $state, string $slug ): int {
        foreach ( (array) ( $state['topics'] ?? [] ) as $i => $t ) {
            if ( is_array( $t ) && sanitize_title( (string) ( $t['slug'] ?? '' ) ) === $slug ) {
                return (int) $i;
            }
        }
        return -1;
    }

    /**
     * #578: write one topic back into the freshest saved run state, so
     * changes other writers made while this topic ran (answers, new editor
     * topics, retries) are kept. Returns the saved state.
     */
    private static function save_topic( string $date, array $topic, array $fallback_state ): array {
        $slug  = sanitize_title( (string) ( $topic['slug'] ?? '' ) );
        $fresh = self::get_run_state( $date ) ?? $fallback_state;
        $idx   = self::topic_index_by_slug( $fresh, $slug );
        $fresh['topics'] = array_values( (array) ( $fresh['topics'] ?? [] ) );
        if ( $idx < 0 ) {
            $fresh['topics'][] = $topic;
        } else {
            $fresh['topics'][ $idx ] = $topic;
        }
        $fresh = self::finalise_run_state( $fresh );
        self::save_run_state( $date, $fresh );
        return $fresh;
    }

    /**
     * #582: automatic runs (WP-Cron step, watchdog, question timeouts) stop
     * while Daily research articles are switched off. The run state is kept,
     * so switching back on resumes. Logs once per request.
     */
    public static function automation_allowed( string $date = '' ): bool {
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) || PressHub_AI_Settings_Storage::get_research_articles_enabled() ) {
            return true;
        }
        static $logged = false;
        if ( ! $logged && class_exists( 'PressHub_AI_Logger' ) ) {
            $logged = true;
            PressHub_AI_Logger::info( 'Daily research articles are switched off; pending research work was not run.', [ 'date' => $date ] );
        }
        return false;
    }

    /** #579: whether a pending topic may run now (its retry backoff has passed). */
    private static function topic_runnable( array $topic, int $now ): bool {
        return 'pending' === (string) ( $topic['status'] ?? '' ) && (int) ( $topic['next_at'] ?? 0 ) <= $now;
    }

    /**
     * Process the next pending topic of a day (watchdog-safe; one short lock).
     *
     * @param string $date        Run date (Y-m-d).
     * @param string $prefer_slug #581: run this topic first when it is pending (Retry button).
     */
    public static function step( string $date = '', string $prefer_slug = '' ) {
        $date  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : self::today();
        $state = self::get_run_state( $date );
        if ( null === $state ) {
            return new WP_Error( 'research_no_run', __( 'No research articles run exists for that date.', 'presshub-ai-editor' ) );
        }
        $lock = self::acquire_date_lock( $date );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            $state          = self::get_run_state( $date ) ?? $state;
            $now            = time();
            $prefer_slug    = sanitize_title( $prefer_slug );
            $index          = -1;
            $skipped_halted = 0;
            if ( '' !== $prefer_slug ) {
                $pi = self::topic_index_by_slug( $state, $prefer_slug );
                if ( $pi >= 0
                    && is_array( $state['topics'][ $pi ] ?? null )
                    && self::topic_runnable( (array) $state['topics'][ $pi ], $now )
                    && ! self::is_save_failed_halted( $date, (string) ( $state['topics'][ $pi ]['slug'] ?? ( $state['topics'][ $pi ]['topic_key'] ?? '' ) ) )
                ) {
                    $index = $pi;
                }
            }
            if ( $index < 0 ) {
                foreach ( (array) ( $state['topics'] ?? [] ) as $i => $topic ) {
                    if ( ! is_array( $topic ) ) {
                        continue;
                    }
                    if ( 'pending' === (string) ( $topic['status'] ?? '' )
                        && self::is_save_failed_halted( $date, (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) ) )
                    ) {
                        $skipped_halted++;
                        continue;
                    }
                    if ( self::topic_runnable( $topic, $now ) ) {
                        $index = (int) $i;
                        break;
                    }
                }
            }
            if ( $index < 0 ) {
                if ( $skipped_halted > 0 ) {
                    if ( class_exists( 'PressHub_AI_Logger' ) ) {
                        PressHub_AI_Logger::warning( 'Research articles step skipped pending topic(s) halted after a prior run-state save failure.', [
                            'date'           => $date,
                            'skipped_halted' => $skipped_halted,
                        ] );
                    }
                    return new WP_Error( 'research_save_state_halted', __( 'Pending research topic(s) are halted after a run-state save failure; resolve the database error and retry from the Hub.', 'presshub-ai-editor' ) );
                }
                $state = self::finalise_run_state( $state );
                self::save_run_state( $date, $state );
                return $state;
            }
            $topic = (array) $state['topics'][ $index ];
            $slug  = sanitize_title( (string) ( $topic['slug'] ?? '' ) );
            $attempts_before = (int) ( $topic['attempts'] ?? 0 );
            // #579: the daily attempt limit applies to every automatic run; only the
            // Hub Retry button (manual_override) may run a topic past it.
            // A resume after a human editor's answer (resume_action set) is not an automatic retry.
            $human_resume = '' !== (string) ( $topic['resume_action'] ?? '' );
            if ( empty( $topic['manual_override'] ) && ! $human_resume && $attempts_before >= self::MAX_ATTEMPTS ) {
                $topic['status'] = 'failed';
                $topic['error']  = sprintf(
                    /* translators: %d: attempt limit */
                    __( 'This research topic used its %d automatic attempts for today and was stopped. Use Retry failed topic on the Daily Briefing Hub to try again.', 'presshub-ai-editor' ),
                    self::MAX_ATTEMPTS
                );
                $state = self::save_topic( $date, $topic, $state );
                if ( 'failed' !== (string) ( $state['status'] ?? '' ) ) {
                    self::notify_topic_failed( $date, $topic );
                }
                return $state;
            }
            $had_override             = ! empty( $topic['manual_override'] );
            $topic['attempts']        = $attempts_before + 1;
            $topic['manual_override'] = false;
            // #579: save the attempt before running, so a hard stop cannot lose it.
            $state = self::save_topic( $date, $topic, $state );
            $result = self::run_topic( $date, $topic );
            if ( is_wp_error( $result ) ) {
                if ( 'research_post_locked' === $result->get_error_code() ) {
                    // Another worker holds this topic: this was not an attempt,
                    // and a queued Hub Retry keeps its override for the next run.
                    $topic['attempts']        = $attempts_before;
                    $topic['manual_override'] = $had_override;
                } else {
                    // #579: back off before the watchdog runs it again.
                    $topic['next_at'] = time() + min( 3600, self::RETRY_BACKOFF * max( 1, (int) $topic['attempts'] ) );
                    $topic['error']   = $result->get_error_message();
                }
                self::save_topic( $date, $topic, $state );
                return $result;
            }
            // #578: merge only this topic into the freshest state.
            $state = self::save_topic( $date, $result, $state );
            // The whole-run alert (#520) already covers a run that failed outright.
            if ( 'failed' === (string) ( $result['status'] ?? '' ) && 'failed' !== (string) ( $state['status'] ?? '' ) ) {
                self::notify_topic_failed( $date, $result );
            }
            $pending_left = false;
            foreach ( (array) $state['topics'] as $t ) {
                if ( is_array( $t )
                    && 'pending' === (string) ( $t['status'] ?? '' )
                    && ! self::is_save_failed_halted( $date, (string) ( $t['slug'] ?? ( $t['topic_key'] ?? '' ) ) )
                ) {
                    $pending_left = true;
                    break;
                }
            }
            $state = self::finalise_run_state( $state );
            $saved = self::save_run_state( $date, $state );
            if ( ! $saved ) {
                self::mark_save_failed_halt( $date, (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) ) );
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::error( 'Research articles step halted: could not persist run state; not rescheduling STEP_HOOK.', [
                        'date'  => $date,
                        'index' => $index,
                        'slug'  => (string) ( $topic['slug'] ?? '' ),
                    ] );
                }
                return new WP_Error( 'research_save_state_failed', __( 'Could not save the daily research run state; step stopped to avoid looping.', 'presshub-ai-editor' ) );
            }
            if ( $pending_left && function_exists( 'wp_schedule_single_event' ) ) {
                wp_schedule_single_event( time() + 60, self::STEP_HOOK, [ $date ] );
            }
            return $state;
        } finally {
            self::release_date_lock( (string) $lock );
        }
    }

    /**
     * #583: email the Research approvers once when one topic ends failed,
     * whatever the status of the rest of the run (deduped per attempt).
     */
    private static function notify_topic_failed( string $date, array $topic ): void {
        if ( ! class_exists( 'PressHub_AI_Research_Notifications' ) || ! method_exists( 'PressHub_AI_Research_Notifications', 'notify_topic_failed' ) ) {
            return;
        }
        PressHub_AI_Research_Notifications::notify_topic_failed( [
            'date'    => $date,
            'slug'    => sanitize_title( (string) ( $topic['slug'] ?? '' ) ),
            'title'   => (string) ( $topic['title'] ?? '' ),
            'post_id' => (int) ( $topic['post_id'] ?? 0 ),
            'attempt' => (int) ( $topic['attempts'] ?? 0 ),
            'reason'  => (string) ( $topic['error'] ?? '' ),
        ] );
    }

    /** Derive the run status from its topics. */
    public static function finalise_run_state( array $state ): array {
        $topics = (array) ( $state['topics'] ?? [] );
        if ( empty( $topics ) ) {
            return $state;
        }
        $pending = 0;
        $waiting = 0;
        $failed  = 0;
        $held    = 0;
        $done    = 0;
        $dropped = 0;
        foreach ( $topics as $topic ) {
            $status = (string) ( $topic['status'] ?? 'pending' );
            if ( 'pending' === $status ) {
                $pending++;
            } elseif ( 'waiting_question' === $status ) {
                $waiting++;
            } elseif ( 'failed' === $status ) {
                $failed++;
            } elseif ( 'held' === $status ) {
                $held++;
            } elseif ( 'done' === $status ) {
                $done++;
            } elseif ( 'dropped' === $status ) {
                $dropped++;
            }
        }
        if ( $pending > 0 || $waiting > 0 ) {
            $state['status'] = 'running';
        } elseif ( 0 === $done && 0 === $held && 0 === $dropped && $failed > 0 ) {
            $state['status'] = 'failed';
        } elseif ( $failed > 0 ) {
            $state['status'] = 'partial';
        } else {
            $state['status'] = 'done';
        }
        return $state;
    }

    /** Watchdog/engine resume: step the date's run state when it exists. */
    public static function resume( string $date = '' ) {
        $date = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : self::today();
        if ( null === self::get_run_state( $date ) ) {
            return new WP_Error( 'research_no_run', __( 'No research articles run exists for that date.', 'presshub-ai-editor' ) );
        }
        return self::step( $date );
    }

    /**
     * Attempts a topic of the day's run has used so far, or 0 when it is missing.
     *
     * @param string $date Run date (Y-m-d).
     * @param string $slug Topic slug.
     * @return int Attempts before a retry.
     */
    private static function topic_attempts( string $date, string $slug ): int {
        $state = self::get_run_state( $date );
        foreach ( (array) ( $state['topics'] ?? [] ) as $topic ) {
            if ( sanitize_title( (string) ( $topic['slug'] ?? '' ) ) === $slug ) {
                return (int) ( $topic['attempts'] ?? 0 );
            }
        }
        return 0;
    }

    /**
     * Retry one failed/held topic by slug.
     *
     * #524: the Hub button passes $manual_override = true so an editor can
     * retry a failed topic after the daily attempt limit. Automatic retries
     * keep the MAX_ATTEMPTS limit. The attempt count never resets.
     *
     * @param string $date            Run date (Y-m-d).
     * @param string $slug            Topic slug.
     * @param bool   $manual_override True only for the "Retry failed topic" button.
     */
    public static function retry_topic( string $date, string $slug, bool $manual_override = false, bool $run_now = true ) {
        $date  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : self::today();
        $slug  = sanitize_title( $slug );
        $state = self::get_run_state( $date );
        if ( null === $state ) {
            return new WP_Error( 'research_no_run', __( 'No research articles run exists for that date.', 'presshub-ai-editor' ) );
        }
        $found = -1;
        foreach ( (array) ( $state['topics'] ?? [] ) as $i => $topic ) {
            if ( sanitize_title( (string) ( $topic['slug'] ?? '' ) ) === $slug ) {
                $found = (int) $i;
                break;
            }
        }
        if ( $found < 0 ) {
            return new WP_Error( 'research_topic_missing', __( 'That research topic is not part of the day\'s run.', 'presshub-ai-editor' ) );
        }
        $topic = (array) $state['topics'][ $found ];
        if ( in_array( (string) ( $topic['status'] ?? '' ), [ 'done', 'held', 'dropped' ], true ) ) {
            return new WP_Error( 'research_topic_not_retryable', __( 'That research topic is already finished and is not overwritten.', 'presshub-ai-editor' ) );
        }
        if ( ! $manual_override && (int) ( $topic['attempts'] ?? 0 ) >= self::MAX_ATTEMPTS ) {
            return new WP_Error( 'research_attempts_exhausted', __( 'This research topic already used its 3 attempts for today; the editor was alerted.', 'presshub-ai-editor' ) );
        }
        self::clear_save_failed_halt( $date, (string) ( $topic['slug'] ?? $slug ) );
        $topic['status'] = 'pending';
        $topic['error']  = '';
        $topic['next_at'] = 0;
        $topic['round'] = 1;
        $topic['resume_action'] = '';
        $topic['resume_question_id'] = 0;
        $topic['dropped_reason'] = '';
        // #579: let exactly the next run of this topic go past MAX_ATTEMPTS.
        $topic['manual_override'] = $manual_override;
        if ( (int) ( $topic['post_id'] ?? 0 ) > 0 && class_exists( 'PressHub_AI_Research_Orchestrator' ) && method_exists( 'PressHub_AI_Research_Orchestrator', 'reset_round_budget' ) ) {
            PressHub_AI_Research_Orchestrator::reset_round_budget( (int) $topic['post_id'], $date );
        }
        $state['topics'][ $found ] = $topic;
        $state['status'] = 'running';
        self::save_run_state( $date, $state );
        if ( ! $run_now ) {
            // #581: the Hub button only queues the topic; WP-Cron drafts it.
            self::schedule_step( $date, $slug );
            return self::get_run_state( $date ) ?? $state;
        }
        // #581: run the retried topic itself, not whichever topic is first.
        return self::step( $date, $slug );
    }

    // ------------------------------------------------------------------
    // Drafting one topic: evidence -> team (or single writer) -> post prep.
    // ------------------------------------------------------------------

    private static function build_evidence( string $date, array $topic, int $exclude_post_id = 0 ) {
        $override = apply_filters( 'presshub_ai_research_articles_evidence_pack', null, $date, $topic );
        if ( is_array( $override ) ) {
            return $override;
        }
        if ( ! class_exists( 'PressHub_AI_Research_Evidence' ) ) {
            return new WP_Error( 'research_evidence_unavailable', __( 'The research evidence layer is unavailable.', 'presshub-ai-editor' ) );
        }
        $post_id = $exclude_post_id > 0 ? $exclude_post_id : (int) ( $topic['post_id'] ?? 0 );
        // #580: every priced call of the evidence build (web, academic and
        // social searches, PDF reading) is charged once, here, so the build
        // itself leaves record_cost off.
        $mark = class_exists( 'PressHub_AI_Research_Orchestrator' ) && method_exists( 'PressHub_AI_Research_Orchestrator', 'cost_mark' ) ? PressHub_AI_Research_Orchestrator::cost_mark() : -1;
        self::refresh_held_locks();
        $pack = PressHub_AI_Research_Evidence::build( $topic, [
            'date'            => $date,
            'exclude_post_id' => $post_id,
            'post_id'         => $post_id,
            'record_cost'     => $mark < 0,
        ] );
        self::refresh_held_locks();
        self::charge_since( $post_id, $date, $mark );
        return $pack;
    }

    /** #580: charge the calls this request logged since $mark to the article and the day. */
    private static function charge_since( int $post_id, string $date, int $mark ): void {
        if ( $mark < 0 || $post_id <= 0 || ! class_exists( 'PressHub_AI_Token_Logger' ) || ! method_exists( 'PressHub_AI_Token_Logger', 'request_cost_since' ) ) {
            return;
        }
        $usd = PressHub_AI_Token_Logger::request_cost_since( $mark );
        if ( $usd > 0 && method_exists( 'PressHub_AI_Research_Orchestrator', 'record_cost' ) ) {
            PressHub_AI_Research_Orchestrator::record_cost( $post_id, $date, $usd );
        }
    }

    /** Process one topic into its working post. Returns the updated topic record or WP_Error on lock contention. */
    public static function run_topic( string $date, array $topic ) {
        $slug = sanitize_title( (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) ) );
        if ( '' === $slug ) {
            return self::failed_topic( $topic, __( 'The research topic has no key.', 'presshub-ai-editor' ) );
        }
        $lock = self::acquire_post_lock( $date, $slug );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            $resume_action = sanitize_key( (string) ( $topic['resume_action'] ?? '' ) );
            $is_resume     = ! empty( $topic['resume_question_id'] ) || '' !== $resume_action;
            $closed_error  = null;
            $post          = self::ensure_working_post( $date, $topic );
            if ( is_wp_error( $post ) ) {
                if ( ! $is_resume && 'research_closed_post' === $post->get_error_code() ) {
                    $existing_closed = self::find_working_posts( $date, $slug );
                    if ( 1 === count( $existing_closed ) ) {
                        $post_id      = (int) $existing_closed[0];
                        $closed_error = $post;
                    } else {
                        return self::failed_topic( $topic, $post->get_error_message() );
                    }
                } else {
                    return self::failed_topic( $topic, $post->get_error_message() );
                }
            } else {
                $post_id = (int) $post;
            }

            $post_marker = (string) get_post_meta( $post_id, self::META_STATE, true );
            if ( ! $is_resume && in_array( $post_marker, [ 'awaiting_approval', 'comments_open', 'corrected_pending_gate', self::STATE_FINALISED, 'scheduled', 'published' ], true ) ) {
                $topic['post_id'] = $post_id;
                $topic['status']  = 'done';
                $topic['error']   = '';
                $topic['next_at'] = 0;
                unset( $topic['evidence_pack'] );
                if ( class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
                    $approval_state = PressHub_AI_Journalist_Approval::get_state( $post_id );
                    $topic['approval_state'] = (string) ( $approval_state['approval_state'] ?? $post_marker );
                    $topic['approval_round'] = (int) ( $approval_state['round'] ?? 0 );
                }
                if ( in_array( $post_marker, [ 'awaiting_approval', self::STATE_FINALISED, 'scheduled', 'published' ], true )
                    && class_exists( 'PressHub_AI_Journalist_Questions' )
                    && method_exists( 'PressHub_AI_Journalist_Questions', 'get_for_post' )
                    && method_exists( 'PressHub_AI_Journalist_Questions', 'cancel_question' )
                ) {
                    foreach ( PressHub_AI_Journalist_Questions::get_for_post( $post_id ) as $qrow ) {
                        if ( 'pending' === (string) ( $qrow['status'] ?? '' ) && (int) ( $qrow['id'] ?? 0 ) > 0 ) {
                            PressHub_AI_Journalist_Questions::cancel_question( (int) $qrow['id'], __( 'The research article is already awaiting approval or finalised.', 'presshub-ai-editor' ) );
                        }
                    }
                }
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::info( 'Research topic already completed on working post; reconciled run state without re-running.', [
                        'date'    => $date,
                        'post_id' => $post_id,
                        'slug'    => $slug,
                        'marker'  => $post_marker,
                    ] );
                }
                return $topic;
            }
            if ( ! $is_resume && self::STATE_HELD === $post_marker ) {
                $topic['post_id'] = $post_id;
                $topic['status']  = 'held';
                $topic['next_at'] = 0;
                unset( $topic['evidence_pack'] );
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::info( 'Research topic already held on working post; reconciled run state without re-running.', [
                        'date'    => $date,
                        'post_id' => $post_id,
                        'slug'    => $slug,
                        'marker'  => $post_marker,
                    ] );
                }
                return $topic;
            }
            if ( null !== $closed_error ) {
                return self::failed_topic( $topic, $closed_error->get_error_message(), $post_id );
            }

            $pack            = ( isset( $topic['evidence_pack'] ) && is_array( $topic['evidence_pack'] ) && ! empty( $topic['evidence_pack'] ) ) ? $topic['evidence_pack'] : null;
            $rehydrated_pack = false;
            if ( ! is_array( $pack ) && $post_id > 0 && class_exists( 'PressHub_AI_Journalist_History' ) && method_exists( 'PressHub_AI_Journalist_History', 'latest_evidence_pack' ) ) {
                $stored_pack = PressHub_AI_Journalist_History::latest_evidence_pack( $post_id );
                if ( is_array( $stored_pack ) && ! empty( $stored_pack['sources'] ) && is_array( $stored_pack['sources'] ) ) {
                    $pack            = $stored_pack;
                    $rehydrated_pack = true;
                }
            }
            if ( ! is_array( $pack ) ) {
                $pack = self::build_evidence( $date, $topic, $post_id );
                if ( is_wp_error( $pack ) ) {
                    return self::failed_topic( $topic, $pack->get_error_message(), $post_id );
                }
            }
            unset( $topic['evidence_pack'] );
            $topic['source_stats'] = self::pack_source_stats( $pack );

            // #441: snapshot the work request/evidence pack before orchestrating.
            $base_req      = PressHub_AI_Journalist_Research_Profile::work_request_from_evidence( $date, $topic, $pack, $post_id, 'orchestrator' );
            $current_draft = null;
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                if ( ! $rehydrated_pack ) {
                    PressHub_AI_Journalist_History::record_work_request( $post_id, $base_req, $pack );
                }
                $current_draft = PressHub_AI_Journalist_History::draft_for_request( $post_id );
            }

            $all_records   = self::post_records( $post_id );
            $prompt_refs   = get_post_meta( $post_id, '_presshub_prompt_version_refs', true );
            $prompt_refs   = is_array( $prompt_refs ) ? array_values( $prompt_refs ) : [];
            $path          = 'orchestrator';
            $topic['path'] = $path;
            $round         = max( 1, (int) ( $topic['round'] ?? 1 ) );
            $resume_action = sanitize_key( (string) ( $topic['resume_action'] ?? '' ) );
            $topic['resume_action'] = '';
            $human_answers = [];
            if ( class_exists( 'PressHub_AI_Journalist_Questions' ) && method_exists( 'PressHub_AI_Journalist_Questions', 'get_for_post' ) ) {
                foreach ( PressHub_AI_Journalist_Questions::get_for_post( $post_id ) as $qrow ) {
                    $qstatus = (string) ( $qrow['status'] ?? '' );
                    // #579: expired questions are passed back too, so the orchestrator
                    // knows nobody answered and does not ask the same question again.
                    if ( ! in_array( $qstatus, [ 'answered', 'declined', 'expired' ], true ) && (int) ( $qrow['answered_at'] ?? 0 ) <= 0 ) {
                        continue;
                    }
                    $human_answers[] = [
                        'question_id'    => (int) ( $qrow['id'] ?? 0 ),
                        'question'       => (string) ( $qrow['question'] ?? '' ),
                        'answer'         => (string) ( $qrow['answer'] ?? '' ),
                        'decline_reason' => (string) ( $qrow['decline_reason'] ?? '' ),
                        'action'         => (string) ( $qrow['run_action'] ?? '' ),
                        'status'         => $qstatus,
                        'answered_by'    => (int) ( $qrow['answered_by'] ?? 0 ),
                        'answered_at'    => (int) ( $qrow['answered_at'] ?? 0 ),
                    ];
                }
            }

            if ( ! class_exists( 'PressHub_AI_Research_Orchestrator' ) ) {
                return self::failed_topic( $topic, __( 'The Research Orchestrator is unavailable; no fallback path exists.', 'presshub-ai-editor' ), $post_id, $all_records, '' );
            }

            $out = PressHub_AI_Research_Orchestrator::run( [
                'post_id'       => $post_id,
                'date'          => $date,
                'round'         => $round,
                'topic_key'     => $slug,
                'topic'         => $topic,
                'evidence_pack' => $pack,
                'request'       => $base_req,
                'draft'         => is_array( $current_draft ) ? $current_draft : null,
                'human_answers' => $human_answers,
                'force_draft'   => 'write_now' === $resume_action,
                'resume_action' => $resume_action,
                'goal'          => ! empty( $topic['editor_instructions'] )
                    ? sprintf( 'Research and draft one verified article commissioned by an editor: "%s". Follow the editor instructions in topic.editor_instructions using web_search, academic_search, fetch_source, archive_search, and social_monitor as needed.', (string) ( $topic['title'] ?? $slug ) )
                    : sprintf( 'Research and draft one verified article for topic "%s"', (string) ( $topic['title'] ?? $slug ) ),
            ] );
            if ( is_wp_error( $out ) ) {
                return self::failed_topic( $topic, $out->get_error_message(), $post_id, $all_records, $out->get_error_message() );
            }
            // #554 slice 1: keep the verified discovery sources merged into the
            // evidence pack and work request through the draft/Πηγές/history.
            if ( isset( $out['context'] ) && is_array( $out['context'] ) ) {
                $before_req_ids = array_values( array_map( 'strval', array_column( (array) ( $base_req['verified_sources'] ?? [] ), 'id' ) ) );
                if ( isset( $out['context']['evidence_pack'] ) && is_array( $out['context']['evidence_pack'] ) ) {
                    $pack                  = $out['context']['evidence_pack'];
                    $topic['source_stats'] = self::pack_source_stats( $pack );
                }
                if ( isset( $out['context']['request'] ) && is_array( $out['context']['request'] ) ) {
                    $base_req = $out['context']['request'];
                }
                $after_req_ids = array_values( array_map( 'strval', array_column( (array) ( $base_req['verified_sources'] ?? [] ), 'id' ) ) );
                if ( $after_req_ids !== $before_req_ids && class_exists( 'PressHub_AI_Journalist_History' ) && method_exists( 'PressHub_AI_Journalist_History', 'record_work_request' ) ) {
                    PressHub_AI_Journalist_History::record_work_request( $post_id, $base_req, $pack );
                }
            }
            $all_records = self::merge_records( $post_id, $all_records, (array) ( $out['generation_record_ids'] ?? [] ) );
            $prompt_refs = array_values( array_unique( array_merge( $prompt_refs, (array) ( $out['prompt_version_refs'] ?? [] ) ), SORT_REGULAR ) );

            if ( 'ready' !== (string) ( $out['status'] ?? '' ) ) {
                $question_id = (int) ( $out['question_id'] ?? 0 );
                if ( $question_id > 0 && 'needs_editors' === (string) ( $out['status'] ?? '' ) ) {
                    $topic['status']                = 'waiting_question';
                    $topic['question_id']           = $question_id;
                    $topic['resume_question_id']    = 0;
                    $topic['resume_action']         = '';
                    $topic['error']                 = '';
                    $topic['post_id']               = $post_id;
                    $topic['path']                  = $path;
                    $topic['generation_record_ids'] = $all_records;
                    $topic['prompt_version_refs']   = $prompt_refs;
                    $topic['source_stats']          = self::pack_source_stats( $pack );
                    $topic['next_at']               = 0;
                    unset( $topic['evidence_pack'] );
                    return $topic;
                }
                $reason = trim( (string) ( $out['reason'] ?? '' ) );
                if ( '' === $reason ) {
                    $reason = __( 'The Research Orchestrator stopped without a ready article.', 'presshub-ai-editor' );
                }
                update_post_meta( $post_id, self::META_LAST_FAILURE, [
                    'status'                => 'failed',
                    'code'                  => (string) ( $out['reason_code'] ?? ( $out['status'] ?? 'orchestrator_stopped' ) ),
                    'reason'                => $reason,
                    'generation_record_ids' => array_map( 'intval', $all_records ),
                    'at'                    => gmdate( 'c' ),
                ] );
                return self::failed_topic( $topic, $reason, $post_id, $all_records, $reason );
            }

            $draft = is_array( $out['draft'] ?? null ) ? $out['draft'] : null;
            if ( null === $draft ) {
                $draft_check = get_post( $post_id );
                if ( $draft_check && '' !== trim( (string) $draft_check->post_content ) ) {
                    $draft = [
                        'headline'   => (string) $draft_check->post_title,
                        'summary'    => (string) $draft_check->post_excerpt,
                        'body'       => (string) $draft_check->post_content,
                        'source_ids' => [],
                    ];
                }
            }
            if ( ! is_array( $draft ) ) {
                return self::failed_topic( $topic, __( 'The Research Orchestrator finished without a draft; no fallback path exists.', 'presshub-ai-editor' ), $post_id, $all_records, 'missing_draft' );
            }

            // #527: a missing per-language citation is a warning, not a stop.
            $out['warnings'] = is_array( $out['warnings'] ?? null ) ? array_values( array_filter( array_map( 'strval', $out['warnings'] ), 'strlen' ) ) : [];
            $out['checks']   = is_array( $out['checks'] ?? null ) ? $out['checks'] : [];
            if ( empty( $out['checks'] ) && class_exists( 'PressHub_AI_Journalist_Research_Profile' ) ) {
                $lang_check = PressHub_AI_Journalist_Research_Profile::build_piges( $draft, $base_req );
                if ( is_array( $lang_check[0] ?? null ) && ! empty( $lang_check[0]['warnings'] ) ) {
                    $out['warnings'] = array_values( (array) $lang_check[0]['warnings'] );
                }
            }

            // #536 slice 2: bounded principles review after the hard code checks
            // and before the QA gate / approval hand-off. It never stops the article.
            if ( class_exists( 'PressHub_AI_Research_Principles' ) ) {
                $review_version_hash = md5( wp_kses_post( (string) ( $draft['body'] ?? '' ) . (string) ( $draft['piges'] ?? '' ) ) );
                PressHub_AI_Research_Principles::review_draft(
                    $post_id,
                    $date,
                    $round,
                    $draft,
                    $topic,
                    isset( $out['checks'] ) && is_array( $out['checks'] ) ? $out['checks'] : [],
                    isset( $out['warnings'] ) && is_array( $out['warnings'] ) ? $out['warnings'] : [],
                    $review_version_hash
                );
            }
            $out_checks     = isset( $out['checks'] ) && is_array( $out['checks'] ) ? $out['checks'] : [];
            $code_checks_ok = ! empty( $out_checks ) && empty( array_filter( $out_checks, static function ( $c ) {
                return is_array( $c ) && empty( $c['passed'] );
            } ) );
            update_post_meta( $post_id, '_presshub_research_orchestrator_summary', [
                'what_it_did'    => array_column( (array) ( $out['summaries'] ?? [] ), 'summary' ),
                // #583: the orchestrator's open issues are what it could not find or settle.
                'could_not_find' => array_values( array_filter( array_map( 'strval', (array) ( $out['issues'] ?? [] ) ), 'strlen' ) ),
                'open_doubts'    => (array) ( $out['open_doubts'] ?? [] ),
                'usage'          => (array) ( $out['usage'] ?? [] ),
                'reviews'        => (array) ( $out['reviews'] ?? [] ),
                'code_checks_ok' => $code_checks_ok,
            ] );
            self::save_draft( $post_id, $date, $topic, $draft, $pack, $all_records, $prompt_refs, $path, false, '', $out );
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::record_decision( [
                    'post_id'     => $post_id,
                    'round'       => $round,
                    'role'        => 'orchestrator',
                    'author_type' => 'ai_role',
                    'title'       => __( 'Orchestrator decision', 'presshub-ai-editor' ),
                    'content'     => (string) ( $out['reason'] ?? '' ),
                    'data'        => [ 'status' => (string) ( $out['status'] ?? 'ready' ), 'events' => (array) ( $out['events'] ?? [] ) ],
                ] );
                PressHub_AI_Journalist_History::record_contribution( [
                    'post_id'     => $post_id,
                    'round'       => $round,
                    'role'        => 'writer',
                    'author_type' => 'ai_role',
                    'title'       => __( 'Writer draft', 'presshub-ai-editor' ),
                    'content'     => (string) ( $draft['headline'] ?? '' ),
                    'data'        => [ 'source_ids' => (array) ( $draft['source_ids'] ?? [] ) ],
                ] );
            }

            // 3. Same-post final steps: Pending, image, auto-SEO, internal links, QA gate.
            if ( ! empty( $topic['open_questions'] ) ) {
                update_post_meta( $post_id, PressHub_AI_Journalist_Questions::META_OPEN_QUESTIONS, array_values( (array) $topic['open_questions'] ) );
            }
            $prep = self::prepare_post( $post_id, $path, $date, $topic, $all_records, $prompt_refs, false, '' );
            if ( is_wp_error( $prep ) ) {
                return self::failed_topic( $topic, $prep->get_error_message(), $post_id, $all_records, '' );
            }
            $verdict = (string) ( $prep['verdict'] ?? 'pass' );
            if ( in_array( $verdict, [ 'hold', 'error' ], true ) ) {
                $hold_reason = trim( (string) ( $prep['feedback'] ?? '' ) ) ?: sprintf( /* translators: %s: verdict */ __( 'Held by QA (%s).', 'presshub-ai-editor' ), $verdict );
                update_post_meta( $post_id, self::META_STATE, self::STATE_HELD );
                update_post_meta( $post_id, '_presshub_research_article_path', $path );
                if ( class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
                    PressHub_AI_Journalist_Approval::on_qa_hold( $post_id, $hold_reason, $prep );
                }
                $topic['status'] = 'held';
                $topic['error']  = $hold_reason;
            } elseif ( PressHub_AI_Settings_Storage::get_qa_enabled() && class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
                update_post_meta( $post_id, '_presshub_research_article_path', $path );
                $approval = PressHub_AI_Journalist_Approval::start_approval( $post_id );
                if ( is_wp_error( $approval ) ) {
                    // #583: approval could not start, so the article cannot move on by
                    // itself: hold the topic (not "done") and tell the approvers.
                    $topic['status'] = 'held';
                    $topic['error']  = $approval->get_error_message();
                    $topic['approval_blocked'] = true;
                    if ( class_exists( 'PressHub_AI_Research_Notifications' ) && method_exists( 'PressHub_AI_Research_Notifications', 'notify_topic_failed' ) ) {
                        PressHub_AI_Research_Notifications::notify_topic_failed( [
                            'date'    => $date,
                            'slug'    => $slug,
                            'title'   => (string) ( $topic['title'] ?? '' ),
                            'post_id' => $post_id,
                            'attempt' => (int) ( $topic['attempts'] ?? 0 ),
                            'reason'  => $topic['error'],
                            'kind'    => 'approval_blocked',
                        ] );
                    }
                } else {
                    $topic['status'] = 'done';
                    $topic['error']  = '';
                    $topic['approval_state'] = (string) ( $approval['approval_state'] ?? 'awaiting_approval' );
                    $topic['approval_round'] = (int) ( $approval['round'] ?? 0 );
                }
            } else {
                update_post_meta( $post_id, self::META_STATE, self::STATE_FINALISED );
                update_post_meta( $post_id, '_presshub_research_article_path', $path );
                $topic['status'] = 'done';
                $topic['error']  = '';
            }
            $topic['post_id']               = $post_id;
            $topic['path']                  = $path;
            $topic['fallback']              = false;
            $topic['generation_record_ids'] = $all_records;
            $topic['prompt_version_refs']   = $prompt_refs;
            $topic['source_stats']          = self::pack_source_stats( $pack );
            $topic['next_at']               = 0;
            unset( $topic['evidence_pack'] );
            return $topic;
        } finally {
            self::release_post_lock( $date, $slug );
        }
    }

    /** Prompt versions as a compact value for the history row. */
    private static function history_prompt_ref( array $refs ): string {
        $ids = [];
        foreach ( $refs as $ref ) {
            if ( is_array( $ref ) && ! empty( $ref['version_id'] ) ) {
                $ids[] = (int) $ref['version_id'];
            }
        }
        return implode( ',', array_values( array_unique( $ids ) ) );
    }

    /** Provider and model of a generation record, for the history row. */
    private static function history_record_model( int $record_id ): array {
        if ( $record_id <= 0 || ! class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            return [ '', '' ];
        }
        $rec = PressHub_AI_Generation_Recorder::get( $record_id );
        if ( ! is_array( $rec ) ) {
            return [ '', '' ];
        }
        $cfg = is_array( $rec['config'] ?? null ) ? $rec['config'] : [];
        $provider = (string) ( $cfg['provider'] ?? ( $rec['provider'] ?? '' ) );
        $model    = (string) ( $cfg['model'] ?? ( $rec['model'] ?? '' ) );
        return [ $provider, $model ];
    }

    /** Record the team's role contributions and editor decisions in history (#441). */
    private static function record_team_history( int $post_id, array $out ): void {
        if ( $post_id <= 0 || ! class_exists( 'PressHub_AI_Journalist_History' ) ) {
            return;
        }
        $cuts = (array) ( $out['cuts'] ?? [] );
        foreach ( (array) ( $out['contributions'] ?? [] ) as $contribution ) {
            if ( ! is_array( $contribution ) ) {
                continue;
            }
            $role_slug = sanitize_key( (string) ( $contribution['role_slug'] ?? '' ) );
            if ( '' === $role_slug ) {
                continue;
            }
            $record_id = (int) ( $contribution['generation_record_id'] ?? 0 );
            list( $provider, $model ) = self::history_record_model( $record_id );
            $row = [
                'post_id'              => $post_id,
                'round'                => max( 0, (int) ( $contribution['round'] ?? 0 ) ),
                'role'                 => $role_slug,
                'provider'             => $provider,
                'model'                => $model,
                'prompt_version'       => self::history_prompt_ref( (array) ( $contribution['prompt_versions'] ?? [] ) ),
                'generation_record_id' => $record_id,
                'author_type'          => 'ai_role',
                'title'                => trim( PressHub_AI_Journalist_Team::role_label( $role_slug ) . ' ' . (string) ( $contribution['stage'] ?? '' ) ),
                'content'              => (string) ( $contribution['summary'] ?? '' ),
                'data'                 => [
                    'action'          => (string) ( $contribution['action'] ?? '' ),
                    'stage'           => (string) ( $contribution['stage'] ?? '' ),
                    'role_slug'       => $role_slug,
                    'summary'         => (string) ( $contribution['summary'] ?? '' ),
                    'findings'        => (array) ( $contribution['data']['findings'] ?? ( $contribution['data']['ledger'] ?? [] ) ),
                    'prompt_versions' => (array) ( $contribution['prompt_versions'] ?? [] ),
                    'cuts'            => (array) ( $cuts[ $role_slug ] ?? [] ),
                    'result'          => (array) ( $contribution['data'] ?? [] ),
                ],
            ];
            if ( 'editor' === $role_slug ) {
                PressHub_AI_Journalist_History::record_decision( $row );
            } else {
                PressHub_AI_Journalist_History::record_contribution( $row );
            }
        }
    }

    private static function failed_topic( array $topic, string $error, int $post_id = 0, array $records = [], string $team_error = '' ): array {
        $topic['status'] = 'failed';
        $topic['error']  = $error;
        unset( $topic['evidence_pack'] );
        if ( $post_id > 0 ) {
            $topic['post_id'] = $post_id;
            if ( ! empty( $records ) ) {
                self::merge_records( $post_id, self::post_records( $post_id ), $records );
            }
            update_post_meta( $post_id, self::META_LAST_FAILURE, [
                'status' => 'failed',
                'reason' => $error,
                'team_reason' => $team_error,
                'generation_record_ids' => array_map( 'intval', $records ),
                'at' => gmdate( 'c' ),
            ] );
        }
        if ( ! empty( $records ) ) {
            $topic['generation_record_ids'] = array_values( array_unique( array_merge( (array) ( $topic['generation_record_ids'] ?? [] ), $records ) ) );
        }
        return $topic;
    }

    private static function post_records( int $post_id ): array {
        $ids = get_post_meta( $post_id, self::META_RECORDS, true );
        $ids = is_array( $ids ) ? array_map( 'intval', $ids ) : [];
        $old = get_post_meta( $post_id, '_generation_record_ids', true );
        if ( is_array( $old ) ) {
            $ids = array_merge( $ids, array_map( 'intval', $old ) );
        }
        return array_values( array_unique( array_filter( $ids ) ) );
    }

    private static function merge_records( int $post_id, array $current, array $new ): array {
        $ids = array_values( array_unique( array_filter( array_merge( array_map( 'intval', $current ), array_map( 'intval', $new ) ) ) ) );
        update_post_meta( $post_id, self::META_RECORDS, $ids );
        update_post_meta( $post_id, '_generation_record_ids', $ids );
        return $ids;
    }

    /** Save the accepted draft onto the working post (still Draft until prepare_post). */
    private static function save_draft( int $post_id, string $date, array $topic, array $draft, array $pack, array $records, array $prompt_refs, string $path, bool $fallback, string $reason, array $team_out = [] ): void {
        $title   = sanitize_text_field( (string) ( $draft['headline'] ?? '' ) );
        $summary = sanitize_textarea_field( (string) ( $draft['summary'] ?? '' ) );
        $body    = (string) ( $draft['body'] ?? '' );
        $piges   = (string) ( $draft['piges'] ?? '' );
        $content = wp_kses_post( $body . $piges );
        $slug    = sanitize_title( (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) ) );
        $story   = sanitize_title( (string) ( $topic['story_key'] ?? '' ) );
        $sources = array_values( (array) ( $pack['verified_sources'] ?? [] ) );
        update_post_meta( $post_id, self::META_DATE, $date );
        update_post_meta( $post_id, self::META_TOPIC_KEY, $slug );
        update_post_meta( $post_id, self::META_STORY_KEY, $story );
        update_post_meta( $post_id, '_topic_key', $slug );
        update_post_meta( $post_id, '_story_key', $story );
        update_post_meta( $post_id, self::META_SOURCES, $sources );
        update_post_meta( $post_id, '_sources', $sources );
        update_post_meta( $post_id, self::META_RECORDS, array_values( array_map( 'intval', $records ) ) );
        update_post_meta( $post_id, '_generation_record_ids', array_values( array_map( 'intval', $records ) ) );
        if ( ! empty( $prompt_refs ) ) {
            update_post_meta( $post_id, '_presshub_prompt_version_refs', $prompt_refs );
        }
        update_post_meta( $post_id, self::META_STATE, $fallback ? self::STATE_FALLBACK : self::STATE_DRAFT );
        update_post_meta( $post_id, '_presshub_research_article_path', $path );
        if ( $fallback ) {
            update_post_meta( $post_id, self::META_FALLBACK, 1 );
            update_post_meta( $post_id, self::META_FALLBACK_REASON, $reason );
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Research article used single-writer fallback.', [
                    'action'    => 'research_article',
                    'post_id'   => $post_id,
                    'date'      => $date,
                    'topic_key' => $slug,
                    'reason'    => $reason,
                ] );
            }
        } else {
            delete_post_meta( $post_id, self::META_FALLBACK );
            delete_post_meta( $post_id, self::META_FALLBACK_REASON );
        }
        // D4: pre-fill the research-keyed social story tag from the topic's
        // Dossier story key. Concrete new-development text only; never the angle.
        if ( '' !== $story ) {
            $social_topic = '' !== $title ? $title : trim( (string) ( $topic['title'] ?? '' ) );
            update_post_meta( $post_id, '_presshub_social_story', [
                'story_key' => 'research-' . $story,
                'topic'     => $social_topic,
                'whats_new' => trim( (string) ( $topic['whats_new'] ?? '' ) ),
                'dev_hash'  => '',
            ] );
        }
        self::save_article_warnings( $post_id, (array) ( $team_out['warnings'] ?? [] ), [ 'date' => $date, 'topic_key' => $slug ] );
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            PressHub_AI_Journalist_History::begin_internal_write();
        }
        try {
            wp_update_post( [
                'ID'           => $post_id,
                'post_title'   => $title,
                'post_content' => $content,
                'post_excerpt' => $summary,
                'post_status'  => 'draft',
            ] );
        } finally {
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::end_internal_write();
            }
        }
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            if ( $fallback ) {
                $kind        = 'system_fallback';
                $author_type = 'system';
                $role        = 'single_writer';
            } elseif ( 'team' === $path || 'orchestrator' === $path ) {
                $kind        = 'version';
                $author_type = 'ai_role';
                $role        = 'orchestrator' === $path ? 'orchestrator' : 'writer';
            } else {
                $kind        = 'version';
                $author_type = 'system';
                $role        = 'single_writer';
            }
            $gen_record = 0;
            if ( 'team' === $path && ! empty( $team_out['contributions'] ) ) {
                foreach ( (array) $team_out['contributions'] as $contribution ) {
                    if ( is_array( $contribution ) && (int) ( $contribution['generation_record_id'] ?? 0 ) > 0 ) {
                        $gen_record = (int) $contribution['generation_record_id'];
                        if ( 'writer' === (string) ( $contribution['role_slug'] ?? '' ) ) {
                            $role = 'writer';
                        }
                    }
                }
            } elseif ( ! empty( $records ) ) {
                $gen_record = (int) end( $records );
            }
            list( $provider, $model ) = self::history_record_model( $gen_record );
            PressHub_AI_Journalist_History::record_version( [
                'post_id'              => $post_id,
                'kind'                 => $kind,
                'author_type'          => $author_type,
                'role'                 => $role,
                'provider'             => $provider,
                'model'                => $model,
                'prompt_version'       => self::history_prompt_ref( $prompt_refs ),
                'generation_record_id' => $gen_record,
                'title'                => $title,
                'content'              => $content,
                'data'                 => array_merge( [
                    'date'                  => $date,
                    'topic_key'             => $slug,
                    'story_key'             => $story,
                    'summary'               => $summary,
                    'source_ids'            => array_values( array_map( 'strval', (array) ( $draft['source_ids'] ?? [] ) ) ),
                    'path'                  => $path,
                    'fallback'              => (bool) $fallback,
                    'fallback_reason'       => $reason,
                    'cuts'                  => (array) ( $team_out['cuts'] ?? [] ),
                    'checks'                => (array) ( $team_out['checks'] ?? [] ),
                    'generation_record_ids' => array_values( array_map( 'intval', $records ) ),
                    'prompt_versions'       => (array) $prompt_refs,
                ], class_exists( 'PressHub_AI_Research_Principles' ) ? PressHub_AI_Research_Principles::version_data( $post_id ) : [] ),
            ] );
        }
    }

    /**
     * #527: record code-check warnings on the article and log them once. An
     * empty list clears stale warnings (for example after a corrected version).
     *
     * @param int      $post_id  Working post ID.
     * @param string[] $warnings Warning messages.
     * @param array    $context  Extra log context (date, topic_key, via).
     */
    public static function save_article_warnings( int $post_id, array $warnings, array $context = [] ): void {
        $warnings = array_values( array_unique( array_filter( array_map( 'strval', $warnings ), 'strlen' ) ) );
        if ( ! $warnings ) {
            if ( function_exists( 'delete_post_meta' ) ) {
                delete_post_meta( $post_id, self::META_WARNINGS );
            }
            return;
        }
        update_post_meta( $post_id, self::META_WARNINGS, $warnings );
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Research article check warnings: ' . implode( ' ', $warnings ), array_merge( [
                'action'   => 'research_article',
                'post_id'  => $post_id,
                'warnings' => $warnings,
            ], $context ) );
        }
    }

    /**
     * Finalise the same post, then image, auto-SEO, internal links and the
     * existing QA gate. While the team is on the target is always Pending
     * (approval or correction comes next); when the team is off the #411
     * target status (pending/draft/publish) applies.
     *
     * @return array|WP_Error QA gate result (verdict pass/alert/hold/error).
     */
    public static function prepare_post( int $post_id, string $path, string $date, array $topic, array $records = [], array $prompt_refs = [], bool $fallback = false, string $team_error = '' ) {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return new WP_Error( 'research_post_missing', __( 'The working draft post no longer exists.', 'presshub-ai-editor' ) );
        }
        $title   = (string) ( $post->post_title ?? '' );
        $content = (string) ( $post->post_content ?? '' );
        // #580: image, SEO and QA gate calls count toward the cost limits too.
        $cost_mark = class_exists( 'PressHub_AI_Research_Orchestrator' ) && method_exists( 'PressHub_AI_Research_Orchestrator', 'cost_mark' ) ? PressHub_AI_Research_Orchestrator::cost_mark() : -1;

        // #475 (D1): all research articles wait Pending until approvers approve.
        $target = 'pending';
        update_post_meta( $post_id, PressHub_AI_Publish_Gate::META_TARGET_STATUS, $target );
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            PressHub_AI_Journalist_History::begin_internal_write();
        }
        try {
            wp_update_post( [ 'ID' => $post_id, 'post_status' => 'pending' ] );
        } finally {
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::end_internal_write();
            }
        }

        self::refresh_held_locks(); // #578: keep the locks through long phases.
        // 1. Featured image (same automatic image flow; D17: an image failure
        //    keeps a would-be-published article Pending with a recorded warning).
        $image = self::maybe_set_image( $post_id, $title, $content );
        if ( $image['enabled'] && ! $image['ok'] ) {
            $warning = __( 'The featured image could not be made; the article stays Pending for the editor instead of publishing without one.', 'presshub-ai-editor' );
            update_post_meta( $post_id, self::META_WARNING, $warning );
            if ( in_array( $target, [ 'publish', 'future' ], true ) ) {
                $target = 'pending';
            }
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Research article featured image failed; keeping it Pending instead of publishing without one.', [ 'post_id' => $post_id ] );
            }
        } elseif ( $image['enabled'] && $image['ok'] && function_exists( 'delete_post_meta' ) ) {
            delete_post_meta( $post_id, self::META_WARNING );
        }

        self::refresh_held_locks(); // #578: keep the locks through long phases.
        // 2. Automatic SEO: the live journalist_writer row (mapped in PressHub_AI_SEO).
        if ( class_exists( 'PressHub_AI_SEO' ) ) {
            try {
                PressHub_AI_SEO::auto_optimize_post( $post_id, $title, $content, 'research_article' );
            } catch ( \Throwable $t ) {
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning( 'Research article automatic SEO failed: ' . $t->getMessage(), [ 'post_id' => $post_id ] );
                }
            }
        }

        self::refresh_held_locks(); // #578: keep the locks through long phases.
        // 3. Internal links (existing step), before Πηγές.
        if ( class_exists( 'PressHub_AI_Briefing_SEO' ) ) {
            try {
                $linked = PressHub_AI_Briefing_SEO::add_internal_links( $post_id, $content );
                if ( is_array( $linked ) && isset( $linked['html'] ) && (string) $linked['html'] !== $content ) {
                    $content = (string) $linked['html'];
                }
            } catch ( \Throwable $t ) {
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning( 'Research article internal links failed: ' . $t->getMessage(), [ 'post_id' => $post_id ] );
                }
            }
        }

        $schedule = [];

        // Force Pending again and update the linked content before the QA gate.
        $post = get_post( $post_id ) ?: $post;
        $excerpt = (string) ( $post->post_excerpt ?? '' );
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            PressHub_AI_Journalist_History::begin_internal_write();
        }
        try {
            wp_update_post( array_merge( [
                'ID'           => $post_id,
                'post_title'   => $title,
                'post_content' => $content,
                'post_excerpt' => $excerpt,
                'post_status'  => 'pending',
            ], $schedule ) );
        } finally {
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::end_internal_write();
            }
        }
        update_post_meta( $post_id, PressHub_AI_Publish_Gate::META_TARGET_STATUS, $target );

        self::refresh_held_locks(); // #578: keep the locks through long phases.
        // 4. Existing QA gate (post context as in #427); hold/error notification is the existing one.
        $gate = PressHub_AI_Publish_Gate::release( $post_id, 'post', 'research_article' );
        $result = is_array( $gate ) ? $gate : [ 'verdict' => 'pass', 'context' => 'post', 'checks' => [] ];
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            // Keep history in step with the final post (internal links / Πηγές)
            // and record the QA result against that current version.
            PressHub_AI_Journalist_History::sync_post_version( $post_id );
            PressHub_AI_Journalist_History::record_qa_result( $post_id, $result );
        }
        self::refresh_held_locks();
        self::charge_since( $post_id, $date, $cost_mark );
        return $result;
    }

    /**
     * Automatic featured image using the Research articles template row (#439).
     *
     * @return array{enabled:bool,ok:bool} Whether automatic images ran and whether a thumbnail was set.
     */
    private static function maybe_set_image( int $post_id, string $title, string $content ): array {
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) || ! PressHub_AI_Settings_Storage::get_image_feature_enabled() ) {
            return [ 'enabled' => false, 'ok' => false ];
        }
        $ok = false;
        try {
            require_once __DIR__ . '/class-image-prompt-templates.php';
            require_once __DIR__ . '/class-api-client.php';
            $tpl    = PressHub_AI_Image_Prompt_Templates::resolve( PressHub_AI_Settings_Storage::get_auto_image_template( 'research_article' ), 'research_article', PressHub_AI_Settings_Storage::default_research_article_image_template() );
            $client = new PressHub_AI_API_Client();
            $prompt = $client->analyze_article_for_image_prompt( $content, $title, $tpl['template'], $tpl['id'] );
            if ( is_wp_error( $prompt ) || '' === trim( (string) $prompt ) ) {
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning( 'Research article image prompt failed; the article stays Pending without a featured image.', [ 'post_id' => $post_id ] );
                }
                return [ 'enabled' => true, 'ok' => false ];
            }
            $img = $client->generate_featured_image( (string) $prompt, '', $post_id, [ 'template_id' => $tpl['id'] ] );
            $att = ( is_wp_error( $img ) || empty( $img['id'] ) ) ? 0 : (int) $img['id'];
            if ( $att > 0 ) {
                if ( function_exists( 'set_post_thumbnail' ) ) {
                    set_post_thumbnail( $post_id, $att );
                }
                $ok = true;
            }
        } catch ( \Throwable $t ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Research article featured image failed: ' . $t->getMessage(), [ 'post_id' => $post_id ] );
            }
        }
        return [ 'enabled' => true, 'ok' => $ok ];
    }

    // ------------------------------------------------------------------
    // Switch-off, watchdog, Hub and pruning.
    // ------------------------------------------------------------------

    // #582: the retired team-switch handler (never hooked) was removed; the
    // research articles switch is now checked in step() and the approval paths.

    /** Question deadline passed: blocking -> team failure/fallback; non-blocking -> open + continue. */
    public static function on_question_timeout( array $question, bool $blocking ): bool {
        $date = (string) ( $question['date'] ?? '' );
        $run  = self::get_run_state( $date );
        if ( null === $run ) {
            return false;
        }
        $qid           = (int) ( $question['id'] ?? 0 );
        $reason_code   = sanitize_key( (string) ( $question['reason'] ?? '' ) );
        $question_kind = class_exists( 'PressHub_AI_Journalist_Questions' ) && method_exists( 'PressHub_AI_Journalist_Questions', 'question_kind' )
            ? PressHub_AI_Journalist_Questions::question_kind( $question )
            : '';
        $is_limit_stop = in_array( $question_kind, [ 'turn_limit', 'cost_limit' ], true )
            || in_array( $reason_code, [ 'max_turns_per_round', 'max_turns_per_article', 'max_cost_per_article', 'max_cost_per_day' ], true );
        $idx     = self::find_topic_index( $run, $question );
        $drifted = false;
        if ( $idx < 0 && $is_limit_stop ) {
            $qpost = (int) ( $question['post_id'] ?? 0 );
            $qslug = sanitize_title( (string) ( $question['topic_key'] ?? '' ) );
            foreach ( (array) ( $run['topics'] ?? [] ) as $i => $candidate ) {
                if ( ! is_array( $candidate ) || 'pending' !== (string) ( $candidate['status'] ?? '' ) ) {
                    continue;
                }
                $cpid  = (int) ( $candidate['post_id'] ?? 0 );
                $cslug = sanitize_title( (string) ( $candidate['slug'] ?? '' ) );
                if ( ( $qpost > 0 && $cpid === $qpost ) || ( '' !== $qslug && $cslug === $qslug ) ) {
                    $idx     = (int) $i;
                    $drifted = true;
                    break;
                }
            }
        }
        if ( $idx < 0 ) {
            return false;
        }
        $topic = (array) $run['topics'][ $idx ];
        if ( ! $drifted && ( 'waiting_question' !== (string) ( $topic['status'] ?? '' ) || (int) ( $topic['question_id'] ?? 0 ) !== $qid ) ) {
            return false;
        }
        if ( $drifted ) {
            $post_id_check = (int) ( $question['post_id'] ?? ( $topic['post_id'] ?? 0 ) );
            $post_marker   = $post_id_check > 0 ? (string) get_post_meta( $post_id_check, self::META_STATE, true ) : '';
            if ( in_array( $post_marker, [ 'awaiting_approval', 'comments_open', 'corrected_pending_gate', self::STATE_FINALISED, 'scheduled', 'published' ], true ) ) {
                $topic['post_id']            = $post_id_check;
                $topic['status']             = 'done';
                $topic['error']              = '';
                $topic['question_id']        = 0;
                $topic['resume_question_id'] = 0;
                $topic['resume_action']      = '';
                unset( $topic['evidence_pack'] );
                $run['topics'][ $idx ] = $topic;
                $run                   = self::finalise_run_state( $run );
                self::save_run_state( $date, $run );
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::info( 'Research limit escalation timed out on a drifted topic whose working post is already awaiting approval or finalised; reconciled run state to done.', [
                        'date'        => $date,
                        'post_id'     => $post_id_check,
                        'question_id' => $qid,
                        'marker'      => $post_marker,
                        'reason'      => $reason_code,
                    ] );
                }
                return true;
            }
        }
        if ( $is_limit_stop ) {
            $summary = [
                'id'         => $qid,
                'question'   => (string) ( $question['question'] ?? '' ),
                'reason'     => (string) ( $question['reason'] ?? '' ),
                'blocking'   => false,
                'asked_at'   => (int) ( $question['created_at'] ?? 0 ),
                'expired_at' => (int) ( $question['expires_at'] ?? 0 ),
                'status'     => 'open',
            ];
            $topic['open_questions']     = array_values( (array) ( $topic['open_questions'] ?? [] ) );
            $topic['open_questions'][]   = $summary;
            $topic['status']             = 'failed';
            $topic['question_id']        = 0;
            $topic['resume_question_id'] = 0;
            $topic['resume_action']      = '';
            $topic['error']              = sprintf(
                /* translators: %s: escalation limit code */
                __( 'Stopped after waiting for an editor decision (%s). Use Retry on the Daily Briefing Hub to resume.', 'presshub-ai-editor' ),
                '' !== $reason_code ? $reason_code : $question_kind
            );
            if ( (int) ( $question['post_id'] ?? 0 ) > 0 && class_exists( 'PressHub_AI_Journalist_Questions' ) ) {
                $meta   = get_post_meta( (int) $question['post_id'], PressHub_AI_Journalist_Questions::META_OPEN_QUESTIONS, true );
                $meta   = is_array( $meta ) ? $meta : [];
                $meta[] = $summary;
                update_post_meta( (int) $question['post_id'], PressHub_AI_Journalist_Questions::META_OPEN_QUESTIONS, $meta );
            }
            $run['topics'][ $idx ] = $topic;
            $run = self::finalise_run_state( $run );
            self::save_run_state( $date, $run );
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::info( 'Research limit escalation timed out without an editor reply; topic stopped instead of looping.', [
                    'date'        => $date,
                    'post_id'     => (int) ( $question['post_id'] ?? 0 ),
                    'question_id' => $qid,
                    'reason'      => $reason_code,
                ] );
            }
            return true;
        }
        if ( $blocking ) {
            $topic['status']              = 'pending';
            $topic['resume_question_id']  = 0;
            $topic['team_failure_reason'] = sprintf( /* translators: %s: question */ __( 'The blocking question to human editors timed out without an answer: %s', 'presshub-ai-editor' ), (string) ( $question['question'] ?? '' ) );
            $topic['error']               = '';
        } else {
            $summary = [
                'id'          => $qid,
                'question'    => (string) ( $question['question'] ?? '' ),
                'reason'      => (string) ( $question['reason'] ?? '' ),
                'blocking'    => false,
                'asked_at'    => (int) ( $question['created_at'] ?? 0 ),
                'expired_at'  => (int) ( $question['expires_at'] ?? 0 ),
                'status'      => 'open',
            ];
            $topic['open_questions'] = array_values( (array) ( $topic['open_questions'] ?? [] ) );
            $topic['open_questions'][] = $summary;
            $topic['status']             = 'pending';
            $topic['resume_question_id'] = $qid;
            $topic['error']              = '';
            if ( (int) ( $question['post_id'] ?? 0 ) > 0 && class_exists( 'PressHub_AI_Journalist_Questions' ) ) {
                $meta = get_post_meta( (int) $question['post_id'], PressHub_AI_Journalist_Questions::META_OPEN_QUESTIONS, true );
                $meta = is_array( $meta ) ? $meta : [];
                $meta[] = $summary;
                update_post_meta( (int) $question['post_id'], PressHub_AI_Journalist_Questions::META_OPEN_QUESTIONS, $meta );
            }
        }
        $run['topics'][ $idx ] = $topic;
        $run['status'] = 'running';
        self::save_run_state( $date, $run );
        if ( ! self::automation_allowed( $date ) ) {
            return true;
        }
        $result = self::step( $date );
        if ( is_wp_error( $result ) && function_exists( 'wp_schedule_single_event' ) ) {
            wp_schedule_single_event( time() + 1, self::STEP_HOOK, [ $date ] );
        }
        return true;
    }

    /** Store a late answer in the run record without restarting a finished run. */
    public static function record_late_answer( array $question, array $contribution ): bool {
        $date = (string) ( $question['date'] ?? '' );
        $run  = self::get_run_state( $date );
        if ( null === $run ) {
            return false;
        }
        $idx = self::find_topic_index( $run, $question );
        if ( $idx < 0 ) {
            return false;
        }
        $topic = (array) $run['topics'][ $idx ];
        $topic['late_answers'] = array_values( (array) ( $topic['late_answers'] ?? [] ) );
        $topic['late_answers'][] = $contribution;
        $run['topics'][ $idx ] = $topic;
        self::save_run_state( $date, $run );
        return true;
    }

    private static function find_topic_index( array $run, array $question ): int {
        $qid   = (int) ( $question['id'] ?? 0 );
        $qpost = (int) ( $question['post_id'] ?? 0 );
        $qslug = sanitize_title( (string) ( $question['topic_key'] ?? '' ) );
        foreach ( (array) ( $run['topics'] ?? [] ) as $i => $topic ) {
            $pid  = (int) ( $topic['post_id'] ?? 0 );
            $slug = sanitize_title( (string) ( $topic['slug'] ?? '' ) );
            if ( ( $qpost > 0 && $pid === $qpost ) || ( '' !== $qslug && $slug === $qslug ) ) {
                if ( 'waiting_question' === (string) ( $topic['status'] ?? '' ) || (int) ( $topic['question_id'] ?? 0 ) === $qid ) {
                    return (int) $i;
                }
            }
        }
        return -1;
    }

    /** Watchdog: resume unfinished runs and expire due questions (never starts a new run). */
    public static function handle_tick(): void {
        if ( class_exists( 'PressHub_AI_Journalist_Questions' ) ) {
            PressHub_AI_Journalist_Questions::expire_due();
        }
        if ( class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
            PressHub_AI_Journalist_Approval::expire_due();
        }
        if ( class_exists( 'PressHub_AI_Approval_Mailbox' ) && method_exists( 'PressHub_AI_Approval_Mailbox', 'poll_if_enabled' ) ) {
            PressHub_AI_Approval_Mailbox::poll_if_enabled();
        }
        $index = get_option( self::RUN_INDEX, [] );
        $dates = is_array( $index ) ? $index : [];
        $today = self::today();
        if ( ! in_array( $today, $dates, true ) ) {
            $dates[] = $today;
        }
        // #579: only recent runs are stepped by the watchdog; an older pending
        // topic waits for a manual Retry instead of re-running for days.
        $days   = max( 0, (int) apply_filters( 'presshub_ai_research_watchdog_days', self::WATCHDOG_DAYS ) );
        $oldest = gmdate( 'Y-m-d', (int) strtotime( $today . ' -' . $days . ' days' ) );
        self::recover_stale_comment_rounds();
        foreach ( $dates as $date ) {
            $date  = (string) $date;
            if ( strcmp( $date, $oldest ) < 0 ) {
                continue;
            }
            $state = self::get_run_state( $date );
            if ( null === $state ) {
                continue;
            }
            $has_pending = false;
            foreach ( (array) ( $state['topics'] ?? [] ) as $topic ) {
                if ( 'pending' === (string) ( $topic['status'] ?? '' )
                    && ! self::is_save_failed_halted( $date, (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) ) )
                ) {
                    $has_pending = true;
                    break;
                }
            }
            if ( $has_pending && self::automation_allowed( $date ) ) {
                self::step( $date );
            }
        }
        // Fallback timer: start today's missed run when the feature is on and
        // the morning brief is ready (with the podcast, or after the grace period).
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_research_articles_enabled() && null === self::get_run_state( $today ) && self::morning_pipeline_due( $today ) ) {
            self::run_now( $today );
        }
    }

    /** #581: minutes after which a comment revision still "running" is treated as lost. */
    const STALE_COMMENTS_MIN = 45;

    /**
     * #581: a comment revision whose request died (timeout, fatal) leaves the
     * article in comments_open forever. Put such articles back to
     * awaiting_approval with an error so Run pending comments shows, and tell
     * the editors once.
     */
    public static function recover_stale_comment_rounds(): void {
        if ( ! class_exists( 'PressHub_AI_Journalist_Approval' ) || ! method_exists( 'PressHub_AI_Journalist_Approval', 'recover_stale_comments' ) || ! function_exists( 'get_posts' ) ) {
            return;
        }
        $ids = get_posts( [
            'post_type'        => 'post',
            'post_status'      => 'any',
            'posts_per_page'   => 50,
            'fields'           => 'ids',
            'no_found_rows'    => true,
            'suppress_filters' => false,
            'meta_query'       => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded lookup by research post marker.
                [ 'key' => self::META_STATE, 'value' => 'comments_open' ],
            ],
        ] );
        foreach ( (array) $ids as $item ) {
            $id = is_object( $item ) ? (int) ( $item->ID ?? 0 ) : (int) $item;
            if ( $id > 0 ) {
                PressHub_AI_Journalist_Approval::recover_stale_comments( $id, self::STALE_COMMENTS_MIN * 60 );
            }
        }
    }

    /** Find today's morning text briefing or morning podcast post ID, or 0. */
    private static function find_morning_post( string $date, string $type ): int {
        if ( ! function_exists( 'get_posts' ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! in_array( $type, [ 'text', 'podcast' ], true ) ) {
            return 0;
        }
        $found = get_posts( [
            'post_type'        => 'post',
            'post_status'      => [ 'publish', 'future', 'pending', 'draft' ],
            'posts_per_page'   => 20,
            'fields'           => 'ids',
            'no_found_rows'    => true,
            'suppress_filters' => false,
            'meta_query'       => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded lookup by briefing date/type.
                'relation' => 'AND',
                [ 'key' => '_presshub_briefing_date', 'value' => $date ],
                [ 'key' => '_presshub_briefing_type', 'value' => $type ],
                [ 'key' => '_presshub_briefing_edition', 'value' => 'morning' ],
            ],
        ] );
        foreach ( (array) $found as $item ) {
            $id = is_object( $item ) ? (int) ( $item->ID ?? 0 ) : (int) $item;
            if ( $id <= 0 ) {
                continue;
            }
            $post = function_exists( 'get_post' ) ? get_post( $id ) : null;
            if ( ! $post || 'post' !== (string) ( $post->post_type ?? 'post' ) || 'trash' === (string) ( $post->post_status ?? '' ) ) {
                continue;
            }
            if ( $date !== (string) get_post_meta( $id, '_presshub_briefing_date', true )
                || $type !== (string) get_post_meta( $id, '_presshub_briefing_type', true )
                || 'morning' !== (string) get_post_meta( $id, '_presshub_briefing_edition', true ) ) {
                continue;
            }
            return $id;
        }
        return 0;
    }

    /**
     * Fire presshub_ai_morning_pipeline_complete once when both today's morning
     * text briefing and morning podcast exist (called by the Curator and the
     * Audio Synthesizer after they save a morning post).
     */
    public static function notify_morning_post_saved( string $date ): void {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return;
        }
        $brief_id   = self::find_morning_post( $date, 'text' );
        $podcast_id = self::find_morning_post( $date, 'podcast' );
        if ( $brief_id <= 0 || $podcast_id <= 0 ) {
            return;
        }
        $fired = get_option( self::PIPELINE_FIRED_OPTION, [] );
        $fired = is_array( $fired ) ? $fired : [];
        if ( ! empty( $fired[ $date ] ) ) {
            return;
        }
        $fired[ $date ] = time();
        update_option( self::PIPELINE_FIRED_OPTION, $fired, false );
        if ( function_exists( 'do_action' ) ) {
            do_action( self::COMPLETE_HOOK, $date, $brief_id, $podcast_id );
        }
    }

    /** Whether the fallback timer / watchdog should start today's run now. */
    public static function morning_pipeline_due( string $date, ?int $now = null ): bool {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return false;
        }
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) || ! PressHub_AI_Settings_Storage::get_research_articles_enabled() ) {
            return false;
        }
        if ( null !== self::get_run_state( $date ) ) {
            return false;
        }
        $brief_id = self::find_morning_post( $date, 'text' );
        if ( $brief_id <= 0 ) {
            return false;
        }
        if ( self::find_morning_post( $date, 'podcast' ) > 0 ) {
            return true;
        }
        $fallback = PressHub_AI_Settings_Storage::get_research_trigger_fallback_min();
        if ( $fallback <= 0 ) {
            return false;
        }
        $post = function_exists( 'get_post' ) ? get_post( $brief_id ) : null;
        if ( ! $post ) {
            return false;
        }
        $ts = 0;
        $gmt = trim( (string) ( $post->post_date_gmt ?? '' ) );
        if ( '' !== $gmt && '0000-00-00 00:00:00' !== $gmt ) {
            $ts = (int) strtotime( $gmt . ' UTC' );
        }
        if ( $ts <= 0 ) {
            $local = trim( (string) ( $post->post_date ?? '' ) );
            if ( '' !== $local ) {
                $ts = (int) strtotime( $local );
            }
        }
        if ( $ts <= 0 ) {
            return false;
        }
        return ( $now ?? time() ) >= $ts + $fallback * 60;
    }

    public static function handle_step( $date = '', $slug = '' ): void {
        $date = is_string( $date ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : self::today();
        if ( null !== self::get_run_state( $date ) && self::automation_allowed( $date ) ) {
            self::step( $date, is_string( $slug ) ? $slug : '' );
        }
    }

    /**
     * #581: run the day's work in a background WP-Cron request instead of the
     * admin request that asked for it.
     */
    private static function schedule_step( string $date, string $slug = '' ): void {
        if ( ! function_exists( 'wp_schedule_single_event' ) ) {
            return;
        }
        $args = '' !== $slug ? [ $date, $slug ] : [ $date ];
        if ( ! function_exists( 'wp_next_scheduled' ) || ! wp_next_scheduled( self::STEP_HOOK, $args ) ) {
            wp_schedule_single_event( time() + 1, self::STEP_HOOK, $args );
        }
        if ( function_exists( 'spawn_cron' ) ) {
            spawn_cron();
        }
    }

    /** Morning briefing/podcast completion event: start or resume asynchronously so the podcast request never blocks on research. */
    public static function on_morning_pipeline_complete( $date = '' ): void {
        $date = is_string( $date ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : self::today();
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) || ! PressHub_AI_Settings_Storage::get_research_articles_enabled() ) {
            return;
        }
        $state = self::get_run_state( $date );
        if ( null === $state ) {
            $state = self::start_run( $date );
            if ( is_wp_error( $state ) ) {
                return;
            }
        }
        $pending_count = 0;
        foreach ( (array) ( $state['topics'] ?? [] ) as $topic ) {
            if ( 'pending' === (string) ( $topic['status'] ?? '' ) ) {
                $pending_count++;
            }
        }
        if ( $pending_count <= 0 ) {
            return;
        }
        if ( function_exists( 'wp_schedule_single_event' ) ) {
            $already = function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::STEP_HOOK, [ $date ] );
            if ( ! $already ) {
                wp_schedule_single_event( time() + 10, self::STEP_HOOK, [ $date ] );
            }
            if ( function_exists( 'spawn_cron' ) ) {
                spawn_cron();
            }
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::info( 'Research articles run scheduled asynchronously after morning pipeline completion.', [
                    'date'    => $date,
                    'pending' => $pending_count,
                ] );
            }
            return;
        }
        self::handle_step( $date );
    }

    /** Keep the post state marker in step with WordPress status changes (editor publish/schedule). */
    public static function on_post_status_transition( $new_status, $old_status, $post ): void {
        if ( ! is_object( $post ) || empty( $post->ID ) || 'post' !== (string) ( $post->post_type ?? '' ) ) {
            return;
        }
        $post_id = (int) $post->ID;
        if ( '' === (string) get_post_meta( $post_id, self::META_DATE, true ) || '' === (string) get_post_meta( $post_id, self::META_STATE, true ) ) {
            return;
        }
        if ( 'publish' === $new_status && 'publish' !== $old_status ) {
            update_post_meta( $post_id, self::META_STATE, 'published' );
        } elseif ( 'future' === $new_status && 'future' !== $old_status ) {
            update_post_meta( $post_id, self::META_STATE, 'scheduled' );
        }
    }

    /** Per-source-kind stats stored on a topic from its evidence pack. */
    private static function pack_source_stats( array $pack ): array {
        if ( class_exists( 'PressHub_AI_Research_Evidence' ) && method_exists( 'PressHub_AI_Research_Evidence', 'pack_source_stats' ) ) {
            return PressHub_AI_Research_Evidence::pack_source_stats( $pack );
        }
        return [];
    }

    /** Hub list: per source kind how many were kept and dropped, and why. */
    private static function render_hub_source_stats( array $stats ): string {
        if ( empty( $stats ) ) {
            return '';
        }
        $html = '<div class="presshub-research-source-stats"><p><strong>' . esc_html__( 'Sources kept and dropped for this topic:', 'presshub-ai-editor' ) . '</strong></p><ul>';
        foreach ( $stats as $kind => $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $label = trim( (string) ( $row['label'] ?? '' ) );
            if ( '' === $label && class_exists( 'PressHub_AI_Research_Evidence' ) ) {
                $label = PressHub_AI_Research_Evidence::source_kind_label( (string) $kind );
            }
            $kept    = (int) ( $row['kept'] ?? 0 );
            $dropped = (int) ( $row['dropped'] ?? 0 );
            $line    = sprintf(
                /* translators: 1: source kind, 2: kept count, 3: dropped count */
                __( '%1$s: %2$d kept, %3$d dropped', 'presshub-ai-editor' ),
                '' !== $label ? $label : (string) $kind,
                $kept,
                $dropped
            );
            $reasons = [];
            foreach ( (array) ( $row['reasons'] ?? [] ) as $reason => $count ) {
                if ( (int) $count <= 0 ) {
                    continue;
                }
                $rlabel = class_exists( 'PressHub_AI_Research_Evidence' ) ? PressHub_AI_Research_Evidence::source_reason_label( (string) $reason ) : (string) $reason;
                $reasons[] = sprintf( '%s (%s) ×%d', $rlabel, (string) $reason, (int) $count );
            }
            $notes = [];
            foreach ( (array) ( $row['notes'] ?? [] ) as $note => $count ) {
                if ( (int) $count <= 0 ) {
                    continue;
                }
                $nlabel = class_exists( 'PressHub_AI_Research_Evidence' ) ? PressHub_AI_Research_Evidence::source_reason_label( (string) $note ) : (string) $note;
                $notes[] = sprintf( '%s (%s) ×%d', $nlabel, (string) $note, (int) $count );
            }
            $html .= '<li data-kind="' . esc_attr( (string) $kind ) . '"><strong>' . esc_html( $line ) . '</strong>';
            if ( $reasons ) {
                $html .= ' — ' . esc_html( implode( '; ', $reasons ) );
            }
            if ( $notes ) {
                $html .= ' · ' . esc_html( implode( '; ', $notes ) );
            }
            $html .= '</li>';
        }
        $html .= '</ul></div>';
        return $html;
    }

    /**
     * #476 S3: read-only Hub view of the orchestrator rounds, usage vs limits,
     * approvers/comments and stored tool result summaries for one article.
     */
    public static function render_orchestrator_rounds( int $post_id, string $date ): string {
        if ( $post_id <= 0 || ! class_exists( 'PressHub_AI_Research_Orchestrator' ) ) {
            return '';
        }
        $O          = 'PressHub_AI_Research_Orchestrator';
        $usage_meta = get_post_meta( $post_id, $O::USAGE_META, true );
        $round      = is_array( $usage_meta ) ? max( 1, (int) ( $usage_meta['round'] ?? 1 ) ) : 1;
        $usage      = $O::usage( $post_id, $date, $round );
        $limits     = $O::limits();
        $eff_limits    = $O::effective_turn_limits( $usage, $limits );
        $article_limit = (int) $eff_limits['article_limit'];
        $round_limit   = (int) $eff_limits['round_limit'];
        $results    = $O::results_for_post( $post_id );
        $state   = class_exists( 'PressHub_AI_Journalist_Approval' ) ? PressHub_AI_Journalist_Approval::get_state( $post_id ) : [];
        $notice  = get_post_meta( $post_id, $O::NOTICE_META, true );

        $html  = '<div class="presshub-orchestrator-rounds" id="presshub-orchestrator-rounds-' . (int) $post_id . '">';
        $html .= '<p class="presshub-orchestrator-usage"><strong>' . esc_html__( 'Orchestrator usage:', 'presshub-ai-editor' ) . '</strong> ';
        $html .= esc_html( sprintf(
            /* translators: 1: article turns, 2: article turn limit, 3: round turns, 4: round turn limit, 5: round searches, 6: search guidance, 7: loop limit, 8: article cost, 9: article cost limit, 10: day cost, 11: day cost limit, 12: Round-1 discovery searches */
            __( 'turns %1$d/%2$d on this article, %3$d/%4$d in the round; %12$d Round-1 discovery searches; approval-round searches %5$d in the round (guidance %6$d); revision loops up to %7$d per round; estimated cost $%8$.2f/$%9$.2f on the article and $%10$.2f/$%11$.2f today.', 'presshub-ai-editor' ),
            (int) $usage['article_turns'],
            (int) $article_limit,
            (int) $usage['round_turns'],
            (int) $round_limit,
            (int) ( $usage['round_searches'] ?? 0 ),
            (int) ( $limits['round_max_searches'] ?? 2 ),
            (int) ( $limits['round_max_loops'] ?? 2 ),
            (float) $usage['cost_article_usd'],
            (float) $limits['max_cost_per_article'],
            (float) $usage['cost_day_usd'],
            (float) $limits['max_cost_per_day'],
            (int) ( $usage['round1_searches'] ?? 0 )
        ) );
        $html .= '</p>';

        if ( is_array( $notice ) && ( ! empty( $notice['reason'] ) || ! empty( $notice['message'] ) ) ) {
            $why = trim( (string) ( $notice['reason'] ?? ( $notice['message'] ?? '' ) ) );
            if ( '' !== $why ) {
                $html .= '<p class="presshub-orchestrator-stop"><strong>' . esc_html__( 'Stopped', 'presshub-ai-editor' ) . '</strong> ' . esc_html( $why ) . '</p>';
            }
        }

        if ( is_array( $state ) && ! empty( $state['approver_ids'] ) ) {
            $html .= '<div class="presshub-orchestrator-approval"><p><strong>' . esc_html__( 'Approval:', 'presshub-ai-editor' ) . '</strong> ';
            $html .= esc_html( sprintf(
                /* translators: 1: approval state, 2: approval round, 3: comment rounds used */
                __( '%1$s · approval round %2$d · revision loops used %3$d', 'presshub-ai-editor' ),
                (string) ( $state['approval_state'] ?? '' ),
                (int) ( $state['round'] ?? 0 ),
                (int) ( $state['comment_round'] ?? 0 )
            ) );
            $html .= '</p><ul class="presshub-orchestrator-approvers">';
            $approvals = is_array( $state['approvals'] ?? null ) ? $state['approvals'] : [];
            $vhash     = (string) ( $state['version_hash'] ?? '' );
            foreach ( (array) $state['approver_ids'] as $uid ) {
                $uid  = (int) $uid;
                $user = $uid > 0 && function_exists( 'get_userdata' ) ? get_userdata( $uid ) : null;
                $name = $user && ! empty( $user->display_name ) ? (string) $user->display_name : '#' . $uid;
                $done = isset( $approvals[ $uid ] ) && is_array( $approvals[ $uid ] ) && (string) ( $approvals[ $uid ]['version_hash'] ?? '' ) === $vhash && '' !== $vhash;
                $html .= '<li>' . esc_html( $name ) . ' — ' . esc_html( $done ? __( 'approved', 'presshub-ai-editor' ) : __( 'pending', 'presshub-ai-editor' ) ) . '</li>';
            }
            $html .= '</ul>';
            $report = is_array( $state['comment_report'] ?? null ) ? $state['comment_report'] : [];
            if ( $report ) {
                $html .= '<ul class="presshub-orchestrator-comment-report">';
                foreach ( $report as $rep ) {
                    if ( ! is_array( $rep ) ) {
                        continue;
                    }
                    $line = (string) ( $rep['comment_id'] ?? '' ) . ': ' . (string) ( $rep['text'] ?? '' );
                    $line .= ' · ' . (string) ( $rep['status'] ?? '' );
                    if ( '' !== (string) ( $rep['reason'] ?? '' ) ) {
                        $line .= ' — ' . (string) $rep['reason'];
                    }
                    if ( ! empty( $rep['searches_tried'] ) ) {
                        $line .= ' · ' . __( 'searches tried:', 'presshub-ai-editor' ) . ' ' . implode( ', ', array_map( 'strval', (array) $rep['searches_tried'] ) );
                    }
                    $html .= '<li>' . esc_html( $line ) . '</li>';
                }
                $html .= '</ul>';
            }
            if ( ! empty( $state['error'] ) ) {
                $html .= '<p class="presshub-research-error">' . esc_html( (string) $state['error'] ) . '</p>';
            }
            if ( ! empty( $state['conflicts'] ) ) {
                $html .= '<ul class="presshub-orchestrator-conflicts">';
                foreach ( (array) $state['conflicts'] as $conf ) {
                    $html .= '<li>' . esc_html( implode( ' vs ', array_map( 'strval', (array) ( $conf['positions'] ?? [] ) ) ) ) . '</li>';
                }
                $html .= '</ul>';
            }
            $html .= '</div>';
        }

        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            $hist_rows = method_exists( 'PressHub_AI_Journalist_History', 'rows_by_kinds' )
                ? PressHub_AI_Journalist_History::rows_by_kinds( $post_id, [ 'comment_report' ] )
                : PressHub_AI_Journalist_History::history( $post_id );
            $hist_html = '';
            foreach ( (array) $hist_rows as $hrow ) {
                if ( 'comment_report' !== (string) ( $hrow['kind'] ?? '' ) ) {
                    continue;
                }
                $hr = (int) ( $hrow['round'] ?? 0 );
                $ho = (string) ( $hrow['data']['outcome'] ?? '' );
                $hn = (string) ( $hrow['data']['note'] ?? '' );
                $hc = (array) ( $hrow['data']['comment_report'] ?? [] );
                if ( empty( $hc ) ) {
                    continue;
                }
                $hist_html .= '<li><strong>' . esc_html( sprintf( /* translators: %d: round */ __( 'Round %d report', 'presshub-ai-editor' ), $hr ) ) . '</strong>';
                if ( '' !== $ho || '' !== $hn ) {
                    $hist_html .= ' — ' . esc_html( trim( $ho . ( '' !== $hn ? ': ' . $hn : '' ), ' :' ) );
                }
                $hist_html .= '<ul>';
                foreach ( $hc as $rep ) {
                    if ( ! is_array( $rep ) ) {
                        continue;
                    }
                    $line = (string) ( $rep['comment_id'] ?? '' ) . ': ' . (string) ( $rep['text'] ?? '' ) . ' · ' . (string) ( $rep['status'] ?? '' );
                    if ( '' !== (string) ( $rep['reason'] ?? '' ) ) {
                        $line .= ' — ' . (string) $rep['reason'];
                    }
                    $hist_html .= '<li>' . esc_html( $line ) . '</li>';
                }
                $hist_html .= '</ul></li>';
            }
            if ( '' !== $hist_html ) {
                $html .= '<div class="presshub-orchestrator-report-history"><p><strong>' . esc_html__( 'Per-comment reports by round:', 'presshub-ai-editor' ) . '</strong></p><ul>' . $hist_html . '</ul></div>';
            }
        }

        if ( $results ) {
            $by_round = [];
            foreach ( $results as $row ) {
                $by_round[ (int) $row['round'] ][] = $row;
            }
            foreach ( $by_round as $round => $rows ) {
                $html .= '<div class="presshub-orchestrator-round"><p><strong>' . esc_html( sprintf( /* translators: %d: round */ __( 'Orchestrator round %d', 'presshub-ai-editor' ), (int) $round ) ) . '</strong></p><ul>';
                foreach ( $rows as $row ) {
                    $rid = (string) $row['result_id'];
                    $url = admin_url( 'admin.php?page=presshub-ai-briefing-hub&briefing_date=' . rawurlencode( $date ) . '&presshub_orchestrator_post=' . (int) $post_id . '&presshub_orchestrator_result=' . rawurlencode( $rid ) );
                    $url = wp_nonce_url( $url, 'presshub_orchestrator_result_' . $rid, '_wpnonce' );
                    $html .= '<li><strong>' . esc_html( (string) $row['tool'] ) . '</strong> (turn ' . (int) $row['turn'] . '): ' . esc_html( (string) $row['summary'] );
                    $html .= ' · <a href="' . esc_url( $url ) . '">' . esc_html__( 'Open payload', 'presshub-ai-editor' ) . '</a></li>';
                }
                $html .= '</ul></div>';
            }
        } else {
            $html .= '<p class="description">' . esc_html__( 'No tool results are stored for this article yet.', 'presshub-ai-editor' ) . '</p>';
        }
        $html .= '</div>';
        return $html;
    }

    /**
     * #476 S3: read-only, escaped full payload viewer for one stored tool
     * result. Opening it is audited. Secrets are masked before display.
     */
    public static function render_orchestrator_payload( int $post_id, string $result_id ): string {
        if ( ! class_exists( 'PressHub_AI_Research_Orchestrator' ) ) {
            return '';
        }
        $O   = 'PressHub_AI_Research_Orchestrator';
        $res = $O::get_result( $result_id, $post_id );
        if ( is_wp_error( $res ) ) {
            return '<div class="presshub-orchestrator-payload presshub-orchestrator-payload-error"><p>' . esc_html( $res->get_error_message() ) . '</p></div>';
        }
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'research_orchestrator_tool_result_opened', 'research_orchestrator', (string) $post_id, [
                'user_id'   => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
                'result_id' => $result_id,
                'tool'      => (string) ( $res['tool'] ?? '' ),
                'summary'   => (string) ( $res['summary'] ?? '' ),
                'source'    => 'hub',
            ] );
        }
        $json = wp_json_encode( (array) ( $res['payload'] ?? [] ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $json ) ) {
            $json = '{}';
        }
        if ( class_exists( 'PressHub_AI_Secret_Masker' ) ) {
            $json = PressHub_AI_Secret_Masker::mask_text( $json );
        }
        $html  = '<div class="presshub-orchestrator-payload" id="presshub-orchestrator-payload">';
        $html .= '<p><strong>' . esc_html__( 'Stored tool result (read-only):', 'presshub-ai-editor' ) . '</strong> ' . esc_html( (string) ( $res['tool'] ?? '' ) ) . ' · ' . esc_html( (string) $result_id );
        $html .= ' · ' . esc_html( (string) ( $res['summary'] ?? '' ) ) . ' · ' . esc_html( (string) ( $res['created_at'] ?? '' ) ) . '</p>';
        $html .= '<pre class="presshub-orchestrator-payload-json">' . esc_html( $json ) . '</pre></div>';
        return $html;
    }

    /**
     * #501/#524: one failed topic's retry form inside its own topic row,
     * naming the topic and the next attempt. It is a manual override, so it
     * stays available even after the daily attempt limit.
     */
    private static function render_topic_retry( string $date, array $topic ): string {
        $tstatus = (string) ( $topic['status'] ?? '' );
        $slug    = (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) );
        $halted  = ( 'pending' === $tstatus ) && self::is_save_failed_halted( $date, $slug );
        if ( 'failed' !== $tstatus && ! $halted ) {
            return '';
        }
        $attempts = (int) ( $topic['attempts'] ?? 0 );
        $title    = trim( (string) ( $topic['title'] ?? '' ) );
        if ( '' === $title ) {
            $title = '' !== $slug ? $slug : __( 'this topic', 'presshub-ai-editor' );
        }
        $next  = $attempts + 1;
        $label = sprintf(
            /* translators: 1: topic title, 2: next attempt number, 3: maximum automatic attempts. */
            __( 'Retry "%1$s" (attempt %2$d of %3$d)', 'presshub-ai-editor' ),
            $title,
            $next,
            (int) self::MAX_ATTEMPTS
        );
        $help = $halted
            ? __( 'Clears the save-failure halt and retries this topic once the database issue is resolved. Each retry is recorded in the audit log.', 'presshub-ai-editor' )
            : sprintf(
                /* translators: %d: maximum automatic attempts per day. */
                __( 'Manual override: retries even after the daily limit of %d attempts. The attempt count keeps going up and each retry is recorded in the audit log.', 'presshub-ai-editor' ),
                (int) self::MAX_ATTEMPTS
            );
        $html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-research-retry">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr( self::RETRY_ACTION ) . '" />';
        $html .= '<input type="hidden" name="date" value="' . esc_attr( $date ) . '" />';
        $html .= '<input type="hidden" name="slug" value="' . esc_attr( $slug ) . '" />';
        $html .= wp_nonce_field( self::RETRY_ACTION, '_wpnonce', false, false );
        $html .= '<button type="submit" class="button button-secondary">' . esc_html( $label ) . '</button>';
        $html .= ' <span class="description">' . esc_html( $help ) . '</span>';
        $html .= '</form>';
        return $html;
    }

    /** Hub card: today's research run, team status, Run now and per-topic retry. */
    public static function render_hub_card( string $date = '' ): string {
        if ( function_exists( 'current_user_can' ) && ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            return '';
        }
        $date  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : self::today();
        $state = self::get_run_state( $date );
        $html  = '<section class="presshub-section-container presshub-research-articles-card" id="presshub-research-articles-card">';
        $html .= '<div class="presshub-section-header"><div class="presshub-section-title-wrap"><h2>📰 ' . esc_html__( 'Research articles', 'presshub-ai-editor' ) . '</h2>';
        $html .= '<p class="description">' . esc_html__( 'The Research Orchestrator drafts research articles and sends them to the configured approvers. Articles stay Pending; nothing is published automatically.', 'presshub-ai-editor' );
        $html .= ' ' . esc_html__( 'Check warnings, such as a missing source language, are shown on the topic and do not stop the article.', 'presshub-ai-editor' ) . '</p>';
        $html .= '</div></div>';

        $status = $state ? (string) ( $state['status'] ?? 'running' ) : 'not_started';
        $labels = [
            'not_started' => __( 'Not started today', 'presshub-ai-editor' ),
            'running'     => __( 'Running', 'presshub-ai-editor' ),
            'done'        => __( 'Finished', 'presshub-ai-editor' ),
            'partial'     => __( 'Finished with failures', 'presshub-ai-editor' ),
            'failed'      => __( 'Failed', 'presshub-ai-editor' ),
            'no_topics'   => __( 'No suitable topics today', 'presshub-ai-editor' ),
        ];
        $html .= '<p class="presshub-research-status"><strong>' . esc_html__( 'Today\'s run:', 'presshub-ai-editor' ) . '</strong> ' . esc_html( $labels[ $status ] ?? $status );
        if ( $state && ! empty( $state['error'] ) ) {
            $html .= ' — ' . esc_html( (string) $state['error'] );
        }
        $html .= '</p>';
        if ( class_exists( 'PressHub_AI_Research_Lessons' ) ) {
            $lessons_url = class_exists( 'PressHub_Admin_Menu' ) ? PressHub_Admin_Menu::url( 'presshub-ai-research-lessons' ) : admin_url( 'admin.php?page=presshub-ai-research-lessons' );
            $html .= '<p class="presshub-research-lessons-link"><a href="' . esc_url( $lessons_url ) . '">' . esc_html__( 'Research lessons', 'presshub-ai-editor' ) . '</a> — ' . esc_html__( 'accept or retire lessons learned from approver feedback. Only accepted lessons reach the Orchestrator as editorial guidance.', 'presshub-ai-editor' ) . '</p>';
        }

        // #476 S3: open one stored tool result payload (read-only, audited).
        if ( isset( $_GET['presshub_orchestrator_result'], $_GET['presshub_orchestrator_post'] ) ) {
            $view_rid  = sanitize_text_field( wp_unslash( (string) $_GET['presshub_orchestrator_result'] ) );
            $view_post = absint( wp_unslash( (string) $_GET['presshub_orchestrator_post'] ) );
            $view_nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['_wpnonce'] ) ) : '';
            if ( '' !== $view_rid && $view_post > 0 ) {
                if ( ! current_user_can( PressHub_Capabilities::briefing() ) ) {
                    $html .= '<div class="presshub-orchestrator-payload presshub-orchestrator-payload-error"><p>' . esc_html__( 'You do not have permission to open stored tool results.', 'presshub-ai-editor' ) . '</p></div>';
                } elseif ( wp_verify_nonce( $view_nonce, 'presshub_orchestrator_result_' . $view_rid ) ) {
                    $html .= self::render_orchestrator_payload( $view_post, $view_rid );
                } else {
                    $html .= '<div class="presshub-orchestrator-payload presshub-orchestrator-payload-error"><p>' . esc_html__( 'The link to open this tool result is invalid or expired.', 'presshub-ai-editor' ) . '</p></div>';
                }
            }
        }

        $has_failed_topic = false;
        if ( $state && ! empty( $state['topics'] ) ) {
            $html .= '<ul class="presshub-research-topics">';
            foreach ( (array) $state['topics'] as $topic ) {
                $pid     = (int) ( $topic['post_id'] ?? 0 );
                $tstatus = (string) ( $topic['status'] ?? 'pending' );
                $tslug   = (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) );
                $halted  = ( 'pending' === $tstatus ) && self::is_save_failed_halted( $date, $tslug );
                $tlabels = [
                    'waiting_question'  => __( 'Waiting for a human answer', 'presshub-ai-editor' ),
                    'pending'           => __( 'Pending', 'presshub-ai-editor' ),
                    'save_state_halted' => __( 'Halted after a save failure', 'presshub-ai-editor' ),
                    'done'              => __( 'Finished', 'presshub-ai-editor' ),
                    'held'              => __( 'Held by QA', 'presshub-ai-editor' ),
                    'failed'            => __( 'Failed', 'presshub-ai-editor' ),
                    'dropped'           => __( 'Dropped by editor', 'presshub-ai-editor' ),
                ];
                $display_status = $halted ? 'save_state_halted' : $tstatus;
                $line           = (string) ( $topic['title'] ?? ( $topic['slug'] ?? '' ) );
                $html          .= '<li data-status="' . esc_attr( $display_status ) . '"><strong>' . esc_html( $line ) . '</strong> — ' . esc_html( $tlabels[ $display_status ] ?? $display_status );
                if ( $halted ) {
                    $html .= ' — <span class="presshub-research-error">' . esc_html__( 'Run state could not be saved to the database; automatic retries are paused until retried below.', 'presshub-ai-editor' ) . '</span>';
                }
                if ( ! empty( $topic['fallback'] ) ) {
                    $html .= ' · ' . esc_html__( 'single-writer fallback', 'presshub-ai-editor' );
                }
                if ( ! empty( $topic['error'] ) ) {
                    $html .= ' — <span class="presshub-research-error">' . esc_html( (string) $topic['error'] ) . '</span>';
                }
                if ( $pid > 0 ) {
                    $warning = (string) get_post_meta( $pid, self::META_WARNING, true );
                    if ( '' !== $warning ) {
                        $html .= ' — <span class="presshub-research-warning">' . esc_html( $warning ) . '</span>';
                    }
                    $check_warnings = get_post_meta( $pid, self::META_WARNINGS, true );
                    if ( is_array( $check_warnings ) ) {
                        foreach ( $check_warnings as $check_warning ) {
                            $check_warning = (string) $check_warning;
                            if ( '' !== $check_warning ) {
                                $html .= ' — <span class="presshub-research-warning">' . esc_html( $check_warning ) . '</span>';
                            }
                        }
                    }
                }
                $topic_stats = is_array( $topic['source_stats'] ?? null ) ? $topic['source_stats'] : (array) ( $topic['evidence_pack']['source_stats'] ?? [] );
                if ( $topic_stats ) {
                    $html .= self::render_hub_source_stats( $topic_stats );
                }
                if ( $pid > 0 ) {
                    $html .= ' · <a href="' . esc_url( admin_url( 'post.php?post=' . $pid . '&action=edit' ) ) . '">' . esc_html__( 'Open draft', 'presshub-ai-editor' ) . '</a>';
                    $html .= ' · <a href="' . esc_url( admin_url( 'post.php?post=' . $pid . '&action=edit#presshub-team-history' ) ) . '">' . esc_html__( 'Team history', 'presshub-ai-editor' ) . '</a>';
                    $html .= self::render_orchestrator_rounds( $pid, $date );
                    if ( class_exists( 'PressHub_AI_Research_Corrections' ) ) {
                        $html .= PressHub_AI_Research_Corrections::render_hub_box( $pid );
                    }
                }
                $retry_html = self::render_topic_retry( $date, $topic );
                if ( '' !== $retry_html ) {
                    $has_failed_topic = true;
                    $html .= $retry_html;
                }
                $html .= '</li>';
            }
            $html .= '</ul>';
        }
        if ( $state && ! empty( $state['rejections'] ) ) {
            $html .= '<div class="presshub-research-rejections"><p><strong>' . esc_html__( 'Topics left out (one story check):', 'presshub-ai-editor' ) . '</strong></p><ul>';
            foreach ( (array) $state['rejections'] as $rejection ) {
                if ( ! is_array( $rejection ) ) {
                    continue;
                }
                $rlabel = trim( (string) ( $rejection['title'] ?? '' ) );
                if ( '' === $rlabel ) {
                    $rlabel = (string) ( $rejection['slug'] ?? ( $rejection['story_key'] ?? '' ) );
                }
                $html .= '<li><strong>' . esc_html( $rlabel ) . '</strong> — <span class="presshub-research-error">' . esc_html( (string) ( $rejection['reason'] ?? '' ) ) . '</span></li>';
            }
            $html .= '</ul></div>';
        }

        // Run now: permission + single-use security code checked in handle_run_now().
        $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-research-run-now">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr( self::RUN_ACTION ) . '" />';
        $html .= '<input type="hidden" name="date" value="' . esc_attr( $date ) . '" />';
        $html .= wp_nonce_field( self::RUN_ACTION, '_wpnonce', false, false );
        $html .= '<button type="submit" class="button button-primary">' . esc_html__( 'Run now', 'presshub-ai-editor' ) . '</button>';
        $html .= '</form>';

        // #501: retry forms live inside their failed topic rows; the disabled
        // hint is shown only when no topic failed at all.
        if ( ! $has_failed_topic ) {
            $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-research-retry">';
            $html .= '<input type="hidden" name="action" value="' . esc_attr( self::RETRY_ACTION ) . '" />';
            $html .= wp_nonce_field( self::RETRY_ACTION, '_wpnonce', false, false );
            $html .= '<button type="button" class="button button-secondary" disabled="disabled">' . esc_html__( 'Retry failed topic', 'presshub-ai-editor' ) . '</button> <span class="description">' . esc_html__( 'No failed topic to retry.', 'presshub-ai-editor' ) . '</span>';
            $html .= '</form>';
        }
        if ( class_exists( 'PressHub_AI_Journalist_Questions' ) ) {
            $html .= PressHub_AI_Journalist_Questions::render_hub_section( $date );
        }
        if ( class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
            $html .= PressHub_AI_Journalist_Approval::render_hub_section( $date );
        }
        $html .= '</section>';
        return $html;
    }

    public static function handle_run_now(): void {
        if ( ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            wp_die( esc_html__( 'You are not allowed to do this.', 'presshub-ai-editor' ), 403 );
        }
        check_admin_referer( self::RUN_ACTION );
        $date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : self::today();
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = self::today();
        }
        // #581: start the run here (topic choice is one call) and draft the
        // topics in the background, so the admin request cannot time out.
        $result = self::start_run( $date );
        if ( ! is_wp_error( $result ) ) {
            self::schedule_step( $date );
        }
        $state  = self::get_run_state( $date );
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'research_articles_run_now', 'research_run', $date, [
                'status' => is_wp_error( $result ) ? 'error' : (string) ( $state['status'] ?? 'done' ),
                'error'  => is_wp_error( $result ) ? $result->get_error_code() : '',
            ] );
        }
        $back = function_exists( 'wp_get_referer' ) ? wp_get_referer() : '';
        wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=presshub-ai&section=daily-briefing' ) );
        exit;
    }

    public static function handle_retry_topic(): void {
        if ( ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            wp_die( esc_html__( 'You are not allowed to do this.', 'presshub-ai-editor' ), 403 );
        }
        check_admin_referer( self::RETRY_ACTION );
        $date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : self::today();
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = self::today();
        }
        $slug            = isset( $_POST['slug'] ) ? sanitize_text_field( wp_unslash( $_POST['slug'] ) ) : '';
        $attempts_before = self::topic_attempts( $date, sanitize_title( $slug ) );
        $result          = self::retry_topic( $date, $slug, true, false );
        $error_code      = is_wp_error( $result ) ? $result->get_error_code() : '';
        $refused         = in_array( $error_code, [ 'research_no_run', 'research_topic_missing', 'research_topic_not_retryable', 'research_attempts_exhausted' ], true );
        $manual_override = $attempts_before >= self::MAX_ATTEMPTS && ! $refused;
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'research_articles_retry_topic', 'research_topic', $slug, [
                'date'            => $date,
                'status'          => is_wp_error( $result ) ? 'error' : 'done',
                'error'           => is_wp_error( $result ) ? $result->get_error_message() : '',
                'attempts_before' => $attempts_before,
                'manual_override' => $manual_override,
            ] );
            if ( $manual_override ) {
                PressHub_AI_Audit_Logger::log( 'research_articles_manual_override', 'research_topic', $slug, [
                    'date'            => $date,
                    'topic'           => $slug,
                    'attempts_before' => $attempts_before,
                    'attempt'         => $attempts_before + 1,
                    'status'          => is_wp_error( $result ) ? 'error' : 'done',
                ] );
            }
        }
        $back = function_exists( 'wp_get_referer' ) ? wp_get_referer() : '';
        wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=presshub-ai&section=daily-briefing' ) );
        exit;
    }

    /**
     * Daily pruning: remove run/lock state older than 7 days only when no
     * active team marker remains; post markers and history stay.
     *
     * @return int Number of run records removed.
     */
    public static function prune( $today = null ): int {
        $today = is_string( $today ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $today ) ? $today : self::today();
        $cutoff = gmdate( 'Y-m-d', strtotime( $today . ' -' . self::PRUNE_DAYS . ' days' ) );
        $index  = get_option( self::RUN_INDEX, [] );
        $index  = is_array( $index ) ? $index : [];
        $removed = 0;
        foreach ( $index as $date ) {
            $date = (string) $date;
            if ( $date >= $cutoff ) {
                continue;
            }
            $state = self::get_run_state( $date );
            if ( null === $state ) {
                self::delete_run_state( $date );
                continue;
            }
            $all_terminal = true;
            foreach ( (array) ( $state['topics'] ?? [] ) as $topic ) {
                $pid = (int) ( $topic['post_id'] ?? 0 );
                if ( $pid <= 0 ) {
                    $all_terminal = false;
                    break;
                }
                $marker = (string) get_post_meta( $pid, self::META_STATE, true );
                if ( in_array( $marker, self::ACTIVE_MARKERS, true ) || '' === $marker ) {
                    $all_terminal = false;
                    break;
                }
                if ( ! in_array( $marker, self::TERMINAL_MARKERS, true ) && 'failed' !== (string) ( $topic['status'] ?? '' ) ) {
                    $all_terminal = false;
                    break;
                }
            }
            if ( $all_terminal ) {
                self::delete_run_state( $date );
                $removed++;
            }
        }
        // #578: locks are "expires|token" strings now; parse_lock() reads both formats.
        $lock = get_option( self::LOCK_OPTION, null );
        if ( null !== $lock && false !== $lock && '' !== $lock ) {
            list( $lock_exp ) = self::parse_lock( $lock );
            if ( $lock_exp <= time() ) {
                delete_option( self::LOCK_OPTION );
            }
        }
        $fired = get_option( self::PIPELINE_FIRED_OPTION, [] );
        if ( is_array( $fired ) ) {
            $kept = [];
            foreach ( $fired as $date => $at ) {
                if ( (string) $date >= $cutoff ) {
                    $kept[ (string) $date ] = (int) $at;
                }
            }
            if ( count( $kept ) !== count( $fired ) ) {
                update_option( self::PIPELINE_FIRED_OPTION, $kept, false );
            }
        }
        if ( class_exists( 'PressHub_AI_Research_Notifications' ) ) {
            PressHub_AI_Research_Notifications::prune( $cutoff );
        }
        return $removed;
    }
}
