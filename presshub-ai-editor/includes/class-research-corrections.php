<?php
/**
 * PressHub_AI_Research_Corrections — corrections and updates for published
 * research articles with a reader-facing notice (#534).
 *
 * Published research articles get a "Corrections and updates" box in the
 * article editor (and the full list on the Daily Briefing Hub card). Editors
 * with the Daily Briefing permission correct the article text in the normal
 * WordPress editor first, then record a Correction or an Update here:
 *
 *  - the oldest and newest notices are kept in post meta and rendered as a
 *    dated Greek block at the very top of the article body (append-only; a
 *    normal article save can never edit or drop the block);
 *  - every record keeps type, notice text, internal reason, date, editor
 *    display name and the article version fingerprint (md5 of the body
 *    without the rendered notice block);
 *  - every save writes an audit entry with editor, date and type;
 *  - a Correction with the (default-on) checkbox adds a correction record to
 *    PressHub_AI_Corrections guidance for later research runs, tied to the
 *    story key and article. Updates never feed it and it is never a verified
 *    source.
 *
 * @package PressHub_AI_Editor
 * @since 2.143.26
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Research_Corrections {

    const META_CORRECTIONS = '_presshub_research_corrections';
    const META_NOTICE_HTML = '_presshub_research_corrections_html';

    const ACTION       = 'presshub_ai_research_record_correction';
    const NONCE        = 'presshub_ai_research_correction';
    const METABOX_ID   = 'presshub-research-corrections';
    const MESSAGE_QUERY = 'presshub_corrections_message';
    const ERROR_QUERY   = 'presshub_corrections_error';

    const TYPE_CORRECTION = 'correction';
    const TYPE_UPDATE     = 'update';
    const TYPES           = [ self::TYPE_CORRECTION, self::TYPE_UPDATE ];

    /** Maximum characters of one public notice and internal reason. */
    const MAX_NOTICE = 400;
    const MAX_REASON = 300;

    /** Clock override for tests. */
    private static ?int $now = null;

    /** Whether our own canonical notice write is running (skip the save filter). */
    private static bool $internal_write = false;

    private static bool $hooks_registered = false;

    public static function set_now( ?int $now ): void {
        self::$now = $now;
    }

    private static function now(): int {
        return self::$now ?? time();
    }

    public static function register_hooks(): void {
        if ( self::$hooks_registered || ! function_exists( 'add_action' ) ) {
            return;
        }
        self::$hooks_registered = true;
        add_action( 'admin_post_' . self::ACTION, [ __CLASS__, 'handle_record' ] );
        add_action( 'add_meta_boxes', [ __CLASS__, 'add_meta_box' ], 10, 2 );
        if ( function_exists( 'add_filter' ) ) {
            add_filter( 'wp_insert_post_data', [ __CLASS__, 'preserve_notices_on_save' ], 10, 2 );
        }
    }

    // ---------------------------------------------------------------------
    // Visibility and storage.
    // ---------------------------------------------------------------------

    /** Editors with the Daily Briefing permission see the box and may record notices. */
    public static function can_view(): bool {
        return function_exists( 'current_user_can' ) && current_user_can( PressHub_Capabilities::briefing() );
    }

    /** Whether this post is a published research article (not a draft, pending, held, future or other post). */
    public static function is_published_research_article( int $post_id ): bool {
        if ( $post_id <= 0 || ! function_exists( 'get_post' ) ) {
            return false;
        }
        $post = get_post( $post_id );
        if ( ! is_object( $post ) || empty( $post->ID ) ) {
            return false;
        }
        if ( 'post' !== (string) ( $post->post_type ?? '' ) || 'publish' !== (string) ( $post->post_status ?? '' ) ) {
            return false;
        }
        return '' !== (string) get_post_meta( $post_id, PressHub_AI_Research_Articles::META_DATE, true );
    }

    /**
     * Stored correction records, newest first.
     *
     * @return array<int,array>
     */
    public static function get_records( int $post_id ): array {
        $raw = get_post_meta( $post_id, self::META_CORRECTIONS, true );
        if ( ! is_array( $raw ) ) {
            return [];
        }
        return array_values( array_filter( $raw, 'is_array' ) );
    }

    public static function get_notice_html( int $post_id ): string {
        return trim( (string) get_post_meta( $post_id, self::META_NOTICE_HTML, true ) );
    }

    // ---------------------------------------------------------------------
    // Templates and text helpers.
    // ---------------------------------------------------------------------

    private static function clip( string $text, int $max ): string {
        $text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
        if ( function_exists( 'mb_strlen' ) ) {
            if ( mb_strlen( $text, 'UTF-8' ) > $max ) {
                return rtrim( mb_substr( $text, 0, $max, 'UTF-8' ) );
            }
            return $text;
        }
        return strlen( $text ) > $max ? rtrim( substr( $text, 0, $max ) ) : $text;
    }

    private static function sanitize_notice( $value ): string {
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        $text = function_exists( 'sanitize_textarea_field' ) ? sanitize_textarea_field( wp_unslash( (string) $value ) ) : trim( strip_tags( (string) $value ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback when WordPress is not loaded (unit tests).
        return self::clip( (string) $text, self::MAX_NOTICE );
    }

    private static function sanitize_reason( $value ): string {
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        $text = function_exists( 'sanitize_textarea_field' ) ? sanitize_textarea_field( wp_unslash( (string) $value ) ) : trim( strip_tags( (string) $value ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback when WordPress is not loaded (unit tests).
        return self::clip( (string) $text, self::MAX_REASON );
    }

    private static function format_date( int $timestamp ): string {
        return function_exists( 'wp_date' ) ? (string) wp_date( 'j F Y', $timestamp ) : gmdate( 'j F Y', $timestamp );
    }

    private static function format_record_date( int $timestamp ): string {
        return function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d H:i', $timestamp ) : gmdate( 'Y-m-d H:i', $timestamp );
    }

    private static function template_for( string $type ): string {
        try {
            if ( class_exists( 'PressHub_AI_Settings_Storage' ) ) {
                return self::TYPE_UPDATE === $type
                    ? PressHub_AI_Settings_Storage::get_research_update_notice_template()
                    : PressHub_AI_Settings_Storage::get_research_correction_notice_template();
            }
            if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
                require_once __DIR__ . '/class-prompt-loader.php';
            }
            return self::TYPE_UPDATE === $type
                ? PressHub_AI_Prompt_Loader::get_research_update_notice_template()
                : PressHub_AI_Prompt_Loader::get_research_correction_notice_template();
        } catch ( \Throwable $e ) {
            return '';
        }
    }

    /** The editable Greek notice prefilled in the box: template with today's site date and an empty {text}. */
    public static function prefill_notice( string $type, int $timestamp ): string {
        $template = self::template_for( $type );
        if ( '' === $template ) {
            return '';
        }
        return str_replace( [ '{date}', '{text}' ], [ self::format_date( $timestamp ), '' ], $template );
    }

    private static function type_label( string $type ): string {
        return self::TYPE_UPDATE === $type ? __( 'Update', 'presshub-ai-editor' ) : __( 'Correction', 'presshub-ai-editor' );
    }

    private static function public_text( string $text ): string {
        $text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
        return esc_html( $text );
    }

    /** Render the canonical reader notice block from stored records (newest first). */
    public static function build_notice_block( array $records ): string {
        $items = '';
        foreach ( $records as $record ) {
            if ( ! is_array( $record ) ) {
                continue;
            }
            $notice = trim( (string) ( $record['notice'] ?? '' ) );
            if ( '' === $notice ) {
                continue;
            }
            $type   = self::TYPE_UPDATE === (string) ( $record['type'] ?? '' ) ? self::TYPE_UPDATE : self::TYPE_CORRECTION;
            $items .= '<p class="presshub-research-notice-' . esc_attr( $type ) . '">' . self::public_text( $notice ) . '</p>';
        }
        if ( '' === $items ) {
            return '';
        }
        return '<div class="presshub-research-notices" role="note">' . $items . '</div>';
    }

    /** Strip any rendered notice block from article content before rebuilding or saving. */
    public static function strip_notices( string $content, string $old_html = '' ): string {
        if ( '' !== $old_html ) {
            $content = str_replace( $old_html, '', $content );
        }
        $stripped = preg_replace( '#<div class="presshub-research-notices"[^>]*>.*?</div>\s*#s', '', $content );
        $content  = is_string( $stripped ) ? $stripped : $content;
        return ltrim( $content, "\r\n" );
    }

    /**
     * Keep the canonical notices at the top of a published research article on
     * any normal WordPress save: notices are append-only and cannot be edited
     * away from the public article.
     */
    public static function preserve_notices_on_save( $data, $postarr = [] ) {
        if ( self::$internal_write || ! is_array( $data ) ) {
            return $data;
        }
        $arr     = is_array( $postarr ) ? $postarr : (array) $postarr;
        $post_id = (int) ( $arr['ID'] ?? 0 );
        if ( $post_id <= 0 ) {
            return $data;
        }
        if ( 'post' !== (string) ( $data['post_type'] ?? '' ) || 'publish' !== (string) ( $data['post_status'] ?? '' ) ) {
            return $data;
        }
        if ( '' === (string) get_post_meta( $post_id, PressHub_AI_Research_Articles::META_DATE, true ) ) {
            return $data;
        }
        $records = self::get_records( $post_id );
        if ( empty( $records ) ) {
            return $data;
        }
        $old     = self::get_notice_html( $post_id );
        $content = isset( $data['post_content'] ) ? (string) $data['post_content'] : '';
        $clean   = self::strip_notices( $content, $old );
        $block   = self::build_notice_block( $records );
        if ( '' !== $block ) {
            $data['post_content'] = $block . $clean;
        }
        return $data;
    }

    // ---------------------------------------------------------------------
    // Recording and memory feedback.
    // ---------------------------------------------------------------------

    private static function editor_name( int $user_id ): string {
        if ( $user_id > 0 && function_exists( 'get_userdata' ) ) {
            $user = get_userdata( $user_id );
            if ( $user ) {
                $name = trim( (string) ( $user->display_name ?? '' ) );
                if ( '' !== $name ) {
                    return $name;
                }
            }
        }
        return $user_id > 0 ? '#' . $user_id : __( 'Unknown editor', 'presshub-ai-editor' );
    }

    /** Flatten key_names/matched_entities structures to strings for Corrections match terms. */
    private static function collect_terms( $value, int $depth = 0 ): array {
        if ( $depth > 4 ) {
            return [];
        }
        $out = [];
        if ( is_string( $value ) || is_numeric( $value ) ) {
            $s = trim( (string) $value );
            if ( '' !== $s ) {
                $out[] = $s;
            }
        } elseif ( is_array( $value ) ) {
            foreach ( $value as $item ) {
                foreach ( self::collect_terms( $item, $depth + 1 ) as $term ) {
                    $out[] = $term;
                }
            }
        }
        return $out;
    }

    /** Title words (original casing) that can match in folded text. */
    private static function title_terms( string $title ): array {
        $words = preg_split( '/[^\p{L}\p{N}]+/u', $title );
        $words = is_array( $words ) ? $words : [];
        $stop  = class_exists( 'PressHub_AI_Research_Story_Scope' ) ? PressHub_AI_Research_Story_Scope::STOPWORDS : [];
        $out   = [];
        foreach ( $words as $word ) {
            $word = trim( (string) $word );
            if ( '' === $word ) {
                continue;
            }
            $folded = class_exists( 'PressHub_AI_Research_Story_Scope' ) ? PressHub_AI_Research_Story_Scope::fold( $word ) : strtolower( $word );
            $len    = function_exists( 'mb_strlen' ) ? mb_strlen( $folded, 'UTF-8' ) : strlen( $folded );
            if ( $len < 4 || in_array( $folded, (array) $stop, true ) ) {
                continue;
            }
            if ( ! in_array( $word, $out, true ) ) {
                $out[] = $word;
            }
        }
        return $out;
    }

    /**
     * Add a correction to PressHub_AI_Corrections guidance tied to the story
     * key and article. Never a verified source; updates never call this.
     *
     * @return string|WP_Error Correction id.
     */
    private static function feed_correction( $post, array $record ) {
        if ( ! class_exists( 'PressHub_AI_Corrections' ) ) {
            return new WP_Error( 'corrections_unavailable', __( 'Editorial corrections guidance is not available.', 'presshub-ai-editor' ) );
        }
        $post_id   = (int) ( $post->ID ?? 0 );
        $title     = trim( (string) ( $post->post_title ?? '' ) );
        $story_key = sanitize_title( (string) get_post_meta( $post_id, PressHub_AI_Research_Articles::META_STORY_KEY, true ) );
        $topic_key = sanitize_title( (string) get_post_meta( $post_id, PressHub_AI_Research_Articles::META_TOPIC_KEY, true ) );
        $notice    = (string) ( $record['notice'] ?? '' );
        if ( '' === $notice ) {
            return new WP_Error( 'empty_notice', __( 'The correction notice is empty.', 'presshub-ai-editor' ) );
        }
        $fact = $notice . ' (story: ' . ( '' !== $story_key ? self::clip( $story_key, 30 ) : '-' )
            . '; article: ' . ( '' !== $title ? self::clip( $title, 40 ) : '#' . $post_id ) . ')';

        $match = [];
        if ( '' !== $story_key ) {
            $match[] = $story_key;
        }
        if ( '' !== $topic_key && $topic_key !== $story_key ) {
            $match[] = $topic_key;
        }
        if ( class_exists( 'PressHub_AI_Journalist_Approval' ) && method_exists( 'PressHub_AI_Journalist_Approval', 'request_for_post' ) ) {
            try {
                $request = PressHub_AI_Journalist_Approval::request_for_post( $post_id );
                $topic   = is_array( $request['topic'] ?? null ) ? $request['topic'] : [];
                foreach ( [ 'key_names', 'matched_entities' ] as $key ) {
                    foreach ( self::collect_terms( $topic[ $key ] ?? [] ) as $term ) {
                        $match[] = $term;
                    }
                }
            } catch ( \Throwable $e ) {
                // History/request context is optional; the story key and title still tie the guidance.
            }
        }
        foreach ( self::title_terms( $title ) as $term ) {
            $match[] = $term;
        }
        if ( empty( $match ) && '' !== $title ) {
            $match[] = $title;
        }

        $since = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', (int) ( $record['date'] ?? self::now() ) ) : gmdate( 'Y-m-d', (int) ( $record['date'] ?? self::now() ) );
        $saved = PressHub_AI_Corrections::save( [
            'fact'   => $fact,
            'wrong'  => (string) ( $record['reason'] ?? '' ),
            'match'  => $match,
            'since'  => $since,
            'active' => true,
        ] );
        return is_wp_error( $saved ) ? $saved : (string) $saved;
    }

    /**
     * Record one Correction or Update on a published research article.
     *
     * @param array $input { type, notice, reason?, feed_memory? }.
     * @return array|WP_Error The stored record.
     */
    public static function record( int $post_id, array $input ) {
        if ( ! self::can_view() ) {
            return new WP_Error( 'forbidden', __( 'You are not allowed to record corrections or updates.', 'presshub-ai-editor' ) );
        }
        if ( ! self::is_published_research_article( $post_id ) ) {
            return new WP_Error( 'not_published_research_article', __( 'Corrections and updates can only be recorded on published research articles.', 'presshub-ai-editor' ) );
        }
        $type = isset( $input['type'] ) ? sanitize_key( (string) $input['type'] ) : '';
        if ( ! in_array( $type, self::TYPES, true ) ) {
            return new WP_Error( 'invalid_type', __( 'Choose Correction or Update.', 'presshub-ai-editor' ) );
        }
        $timestamp = self::now();
        $date_text = self::format_date( $timestamp );
        $notice    = self::sanitize_notice( $input['notice'] ?? '' );
        $notice    = str_replace( '{date}', $date_text, $notice );
        if ( '' === trim( $notice ) ) {
            return new WP_Error( 'missing_notice', __( 'Write the Greek notice shown to readers.', 'presshub-ai-editor' ) );
        }
        $reason = self::sanitize_reason( $input['reason'] ?? '' );

        $post    = get_post( $post_id );
        $content = $post ? (string) ( $post->post_content ?? '' ) : '';
        $old     = self::get_notice_html( $post_id );
        $body    = self::strip_notices( $content, $old );
        $version = md5( $body );
        $user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $feed    = self::TYPE_CORRECTION === $type && ( array_key_exists( 'feed_memory', $input ) ? ! empty( $input['feed_memory'] ) : true );

        $records = self::get_records( $post_id );
        $record  = [
            'id'           => 'rc' . substr( md5( $post_id . '|' . $timestamp . '|' . $notice . '|' . count( $records ) ), 0, 10 ),
            'type'         => $type,
            'notice'       => $notice,
            'reason'       => $reason,
            'date'         => $timestamp,
            'editor_id'    => $user_id,
            'editor_name'  => self::editor_name( $user_id ),
            'version_hash' => $version,
            'feed_memory'  => $feed,
            'memory_id'    => '',
        ];
        array_unshift( $records, $record );
        $block = self::build_notice_block( $records );
        if ( '' === $block ) {
            return new WP_Error( 'missing_notice', __( 'Write the Greek notice shown to readers.', 'presshub-ai-editor' ) );
        }

        $history_guard = class_exists( 'PressHub_AI_Journalist_History' ) && method_exists( 'PressHub_AI_Journalist_History', 'begin_internal_write' );
        if ( $history_guard ) {
            PressHub_AI_Journalist_History::begin_internal_write();
        }
        self::$internal_write = true;
        try {
            $updated = wp_update_post( [ 'ID' => $post_id, 'post_content' => $block . $body ], true );
        } finally {
            self::$internal_write = false;
            if ( $history_guard ) {
                PressHub_AI_Journalist_History::end_internal_write();
            }
        }
        if ( is_wp_error( $updated ) || 0 === (int) $updated ) {
            return new WP_Error( 'update_failed', __( 'The article could not be updated with the notice.', 'presshub-ai-editor' ) );
        }

        if ( $feed ) {
            $fed = self::feed_correction( $post, $record );
            if ( is_wp_error( $fed ) ) {
                $record['memory_error'] = $fed->get_error_code();
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning( 'Research correction could not be added to editorial corrections guidance', [
                        'post_id' => $post_id,
                        'error'   => $fed->get_error_code(),
                    ] );
                }
            } else {
                $record['memory_id'] = (string) $fed;
            }
            $records[0] = $record;
        }

        update_post_meta( $post_id, self::META_CORRECTIONS, $records );
        update_post_meta( $post_id, self::META_NOTICE_HTML, $block );
        self::audit( $post_id, $record );

        return $record;
    }

    private static function audit( int $post_id, array $record ): void {
        if ( ! class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            return;
        }
        $event   = self::TYPE_UPDATE === (string) ( $record['type'] ?? '' ) ? 'research_update_recorded' : 'research_correction_recorded';
        $details = [
            'type'         => (string) ( $record['type'] ?? '' ),
            'date'         => function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', (int) ( $record['date'] ?? self::now() ) ) : gmdate( 'Y-m-d', (int) ( $record['date'] ?? self::now() ) ),
            'editor_id'    => (int) ( $record['editor_id'] ?? 0 ),
            'editor_name'  => (string) ( $record['editor_name'] ?? '' ),
            'version_hash' => (string) ( $record['version_hash'] ?? '' ),
            'memory_id'    => (string) ( $record['memory_id'] ?? '' ),
            'feed_memory'  => ! empty( $record['feed_memory'] ),
            'has_reason'   => '' !== (string) ( $record['reason'] ?? '' ),
        ];
        PressHub_AI_Audit_Logger::log( $event, 'post', (string) $post_id, $details );
    }

    // ---------------------------------------------------------------------
    // Admin-post handler.
    // ---------------------------------------------------------------------

    public static function handle_record(): void {
        if ( ! function_exists( 'current_user_can' ) || ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            wp_die( esc_html__( 'You are not allowed to record corrections or updates.', 'presshub-ai-editor' ), 403 );
        }
        check_admin_referer( self::ACTION );
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked above.
        $post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( (string) $_POST['post_id'] ) ) : 0;
        $type    = isset( $_POST['correction_type'] ) ? sanitize_key( wp_unslash( (string) $_POST['correction_type'] ) ) : '';
        $notice  = isset( $_POST['notice'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['notice'] ) ) : '';
        $reason  = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['reason'] ) ) : '';
        $feed    = ! empty( $_POST['feed_memory'] );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $result = self::record( $post_id, [
            'type'        => $type,
            'notice'      => $notice,
            'reason'      => $reason,
            'feed_memory' => $feed,
        ] );
        $back = admin_url( 'post.php?post=' . max( 0, $post_id ) . '&action=edit#presshub-research-corrections' );
        if ( is_wp_error( $result ) ) {
            $back = add_query_arg( self::ERROR_QUERY, sanitize_key( $result->get_error_code() ), $back );
        } else {
            $back = add_query_arg( self::MESSAGE_QUERY, 'recorded', $back );
        }
        wp_safe_redirect( $back );
        exit;
    }

    // ---------------------------------------------------------------------
    // Article meta box and Hub card list.
    // ---------------------------------------------------------------------

    public static function add_meta_box( $post_type, $post = null ): void {
        if ( 'post' !== $post_type || ! is_object( $post ) || empty( $post->ID ) || ! self::can_view() ) {
            return;
        }
        if ( ! self::is_published_research_article( (int) $post->ID ) || ! function_exists( 'add_meta_box' ) ) {
            return;
        }
        add_meta_box( self::METABOX_ID, __( 'Corrections and updates', 'presshub-ai-editor' ), [ __CLASS__, 'render_meta_box' ], 'post', 'normal', 'high' );
    }

    public static function render_meta_box( $post ): void {
        echo self::render_box( $post ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside render_box().
    }

    private static function error_message( string $code ): string {
        switch ( $code ) {
            case 'forbidden':
                return __( 'You are not allowed to record corrections or updates.', 'presshub-ai-editor' );
            case 'not_published_research_article':
                return __( 'Corrections and updates can only be recorded on published research articles.', 'presshub-ai-editor' );
            case 'invalid_type':
                return __( 'Choose Correction or Update.', 'presshub-ai-editor' );
            case 'missing_notice':
                return __( 'Write the Greek notice shown to readers.', 'presshub-ai-editor' );
            case 'update_failed':
                return __( 'The article could not be updated with the notice. Try again.', 'presshub-ai-editor' );
            default:
                return __( 'The correction or update could not be recorded.', 'presshub-ai-editor' );
        }
    }

    private static function render_record( array $record ): string {
        $type    = self::TYPE_UPDATE === (string) ( $record['type'] ?? '' ) ? self::TYPE_UPDATE : self::TYPE_CORRECTION;
        $notice  = (string) ( $record['notice'] ?? '' );
        $reason  = trim( (string) ( $record['reason'] ?? '' ) );
        $date    = (int) ( $record['date'] ?? 0 );
        $editor  = trim( (string) ( $record['editor_name'] ?? '' ) );
        $version = substr( (string) ( $record['version_hash'] ?? '' ), 0, 8 );
        $memory  = ! empty( $record['memory_id'] ) || ! empty( $record['memory_error'] );
        $html    = '<li class="presshub-correction-record presshub-correction-type-' . esc_attr( $type ) . '">';
        $html   .= '<p><strong>' . esc_html( self::type_label( $type ) ) . '</strong> · ' . esc_html( self::format_record_date( $date ) );
        if ( '' !== $editor ) {
            $html .= ' · ' . esc_html( $editor );
        }
        $html .= '</p>';
        $html .= '<p class="presshub-correction-notice">' . self::public_text( $notice ) . '</p>';
        if ( '' !== $reason ) {
            $html .= '<p class="description">' . esc_html__( 'Internal reason:', 'presshub-ai-editor' ) . ' ' . esc_html( $reason ) . '</p>';
        }
        $html .= '<p class="description">' . esc_html( sprintf( /* translators: %s: short version fingerprint */ __( 'Article version: %s', 'presshub-ai-editor' ), '' !== $version ? $version : '—' ) );
        if ( $memory ) {
            $html .= ' · ' . esc_html( ! empty( $record['memory_id'] )
                ? __( 'Added to editorial corrections guidance', 'presshub-ai-editor' )
                : __( 'Could not be added to editorial corrections guidance', 'presshub-ai-editor' ) );
        }
        $html .= '</p></li>';
        return $html;
    }

    /** Public box: full history plus the two prefilled record forms. */
    public static function render_box( $post ): string {
        if ( ! self::can_view() || ! is_object( $post ) || empty( $post->ID ) ) {
            return '';
        }
        $post_id = (int) $post->ID;
        if ( ! self::is_published_research_article( $post_id ) ) {
            return '';
        }
        $records     = self::get_records( $post_id );
        $correction  = self::prefill_notice( self::TYPE_CORRECTION, self::now() );
        $update      = self::prefill_notice( self::TYPE_UPDATE, self::now() );
        $error_code  = '';
        $notice_code = '';
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only result flags set by our own redirect.
        if ( isset( $_GET[ self::ERROR_QUERY ] ) && is_scalar( $_GET[ self::ERROR_QUERY ] ) ) {
            $error_code = sanitize_key( wp_unslash( (string) $_GET[ self::ERROR_QUERY ] ) );
        }
        if ( isset( $_GET[ self::MESSAGE_QUERY ] ) && is_scalar( $_GET[ self::MESSAGE_QUERY ] ) ) {
            $notice_code = sanitize_key( wp_unslash( (string) $_GET[ self::MESSAGE_QUERY ] ) );
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $html  = '<div id="' . esc_attr( self::METABOX_ID ) . '" class="presshub-research-corrections-box">';
        $html .= '<h2>' . esc_html__( 'Corrections and updates', 'presshub-ai-editor' ) . '</h2>';
        $html .= '<p class="description">' . esc_html__( 'Fix the article text in the normal WordPress editor first, then record the Correction or Update here. The public notice appears at the top of the article; records are append-only and older notices stay visible.', 'presshub-ai-editor' ) . '</p>';
        if ( '' !== $error_code ) {
            $html .= '<p class="presshub-corrections-error">' . esc_html( self::error_message( $error_code ) ) . '</p>';
        }
        if ( 'recorded' === $notice_code ) {
            $html .= '<p class="presshub-corrections-message">' . esc_html__( 'The notice was saved and placed at the top of the article.', 'presshub-ai-editor' ) . '</p>';
        }
        if ( empty( $records ) ) {
            $html .= '<p>' . esc_html__( 'No corrections or updates recorded yet.', 'presshub-ai-editor' ) . '</p>';
        } else {
            $html .= '<ul class="presshub-research-corrections-list">';
            foreach ( $records as $record ) {
                $html .= self::render_record( $record );
            }
            $html .= '</ul>';
        }

        // Correction form.
        $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-research-correction-form">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
        $html .= '<input type="hidden" name="correction_type" value="' . esc_attr( self::TYPE_CORRECTION ) . '" />';
        $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
        $html .= wp_nonce_field( self::ACTION, '_wpnonce', false, false );
        $html .= '<h3>' . esc_html__( 'Record a correction', 'presshub-ai-editor' ) . '</h3>';
        $html .= '<p><label for="presshub-correction-notice-correction"><strong>' . esc_html__( 'Correction notice (Greek)', 'presshub-ai-editor' ) . '</strong></label><br />';
        $html .= '<textarea id="presshub-correction-notice-correction" name="notice" rows="3" class="large-text" maxlength="' . esc_attr( (string) self::MAX_NOTICE ) . '" required="required">' . esc_textarea( $correction ) . '</textarea></p>';
        $html .= '<p class="description">' . esc_html__( 'Editable Greek correction notice prefilled from the Correction notice template. Replace the empty explanation after the colon; the date is today on the site and is stored with the record.', 'presshub-ai-editor' ) . '</p>';
        $html .= '<p><label for="presshub-correction-reason-correction">' . esc_html__( 'Internal reason (not shown to readers)', 'presshub-ai-editor' ) . '</label><br />';
        $html .= '<textarea id="presshub-correction-reason-correction" name="reason" rows="2" class="large-text" maxlength="' . esc_attr( (string) self::MAX_REASON ) . '"></textarea></p>';
        $html .= '<p><label><input type="checkbox" name="feed_memory" value="1" checked="checked" /> ' . esc_html__( 'Add this correction to the internal corrections guidance so later research articles do not repeat the error', 'presshub-ai-editor' ) . '</label></p>';
        $html .= '<p><button type="submit" class="button button-primary">' . esc_html__( 'Record correction', 'presshub-ai-editor' ) . '</button></p>';
        $html .= '</form>';

        // Update form.
        $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-research-update-form">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
        $html .= '<input type="hidden" name="correction_type" value="' . esc_attr( self::TYPE_UPDATE ) . '" />';
        $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
        $html .= wp_nonce_field( self::ACTION, '_wpnonce', false, false );
        $html .= '<h3>' . esc_html__( 'Record an update', 'presshub-ai-editor' ) . '</h3>';
        $html .= '<p><label for="presshub-correction-notice-update"><strong>' . esc_html__( 'Update notice (Greek)', 'presshub-ai-editor' ) . '</strong></label><br />';
        $html .= '<textarea id="presshub-correction-notice-update" name="notice" rows="3" class="large-text" maxlength="' . esc_attr( (string) self::MAX_NOTICE ) . '" required="required">' . esc_textarea( $update ) . '</textarea></p>';
        $html .= '<p class="description">' . esc_html__( 'Editable Greek update notice prefilled from the Update notice template. Use it when new verified facts or a new development were added; the earlier article was not wrong.', 'presshub-ai-editor' ) . '</p>';
        $html .= '<p><label for="presshub-correction-reason-update">' . esc_html__( 'Internal reason (not shown to readers)', 'presshub-ai-editor' ) . '</label><br />';
        $html .= '<textarea id="presshub-correction-reason-update" name="reason" rows="2" class="large-text" maxlength="' . esc_attr( (string) self::MAX_REASON ) . '"></textarea></p>';
        $html .= '<p><button type="submit" class="button button-primary">' . esc_html__( 'Record update', 'presshub-ai-editor' ) . '</button></p>';
        $html .= '</form>';
        $html .= '</div>';
        return $html;
    }

    /** Hub card box: full list of records for a published research article plus a link to its box. */
    public static function render_hub_box( int $post_id ): string {
        if ( ! self::can_view() || ! self::is_published_research_article( $post_id ) ) {
            return '';
        }
        $post    = get_post( $post_id );
        $title   = trim( (string) ( $post->post_title ?? '' ) );
        $story   = sanitize_title( (string) get_post_meta( $post_id, PressHub_AI_Research_Articles::META_STORY_KEY, true ) );
        $records = self::get_records( $post_id );
        $link    = admin_url( 'post.php?post=' . $post_id . '&action=edit#presshub-research-corrections' );
        $html    = '<div id="presshub-research-corrections-hub-' . esc_attr( (string) $post_id ) . '" class="presshub-research-corrections-hub">';
        $html   .= '<p><strong>' . esc_html__( 'Corrections and updates:', 'presshub-ai-editor' ) . '</strong> ';
        if ( '' !== $title ) {
            $html .= esc_html( $title );
        }
        if ( '' !== $story ) {
            $html .= ' · ' . esc_html( sprintf( /* translators: %s: research story key */ __( 'story key %s', 'presshub-ai-editor' ), $story ) );
        }
        $html .= '</p>';
        if ( empty( $records ) ) {
            $html .= '<p class="description">' . esc_html__( 'No corrections or updates recorded yet.', 'presshub-ai-editor' ) . '</p>';
        } else {
            $html .= '<ul class="presshub-research-corrections-list">';
            foreach ( $records as $record ) {
                $html .= self::render_record( $record );
            }
            $html .= '</ul>';
        }
        $html .= '<p><a href="' . esc_url( $link ) . '">' . esc_html__( 'Manage corrections and updates', 'presshub-ai-editor' ) . '</a></p>';
        $html .= '</div>';
        return $html;
    }
}
