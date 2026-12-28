<?php
/**
 * PressHub_AI_Generation_Inspector - read-only review of generation records.
 *
 * Lets editors review everything that went into a generation: settings, system and
 * user prompt, input articles (sent and dropped), memory, response, TTS configuration
 * and (Issue #140) the per-call TTS details. Records come from
 * PressHub_AI_Generation_Recorder (Issue #131, extended to every LLM, image and TTS
 * call in #140); this class never writes to them.
 *
 * Surfaces:
 *   - "Generation Inspector" metabox on Daily Briefing (text) and podcast posts.
 *   - "Generation records" submenu under Daily Briefing Hub (filterable list).
 *
 * Security: every endpoint checks the nonce and the `edit_others_posts`
 * capability. Exception (#140): copilot chat, co-author draft, scorecard and research
 * records can hold unpublished editorial work, so their own author (user ID stored in
 * config.user_id) may open them too (PressHub_AI_Generation_Recorder::user_can_open()).
 * Records contain scraped third-party text, so every value is
 * escaped on output, and the large text fields (prompts, response) are sent as
 * JSON data that the client inserts with textContent, never as HTML.
 *
 * Performance: the edit screen only carries the record selector; each tab is
 * fetched through AJAX when it is opened.
 *
 * @package PressHub_AI_Editor
 * @since 2.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Generation_Inspector {

    /** Capability required for every inspector surface and endpoint. */
    const CAPABILITY = 'edit_others_posts';

    /** Nonce action and request field shared by the AJAX endpoints. */
    const NONCE_ACTION = 'presshub_ai_nonce';

    const AJAX_TAB   = 'presshub_ai_inspector_tab';
    const AJAX_FIELD = 'presshub_ai_inspector_field';
    const AJAX_RAW   = 'presshub_ai_inspector_raw';

    const METABOX_ID  = 'presshub_ai_generation_inspector';
    const PAGE_SLUG   = 'presshub-ai-generation-records';
    const SCRIPT_HANDLE = 'presshub-ai-generation-inspector';
    const STYLE_HANDLE  = 'presshub-ai-generation-inspector-css';

    /** Large text columns served one at a time through the field loader. */
    const TEXT_FIELDS = [ 'system_prompt', 'user_prompt', 'response_text' ];

    /** Tabs rendered server-side as escaped HTML. */
    const HTML_TABS = [ 'overview', 'articles', 'memory', 'tts' ];

    /** Post meta `_presshub_briefing_type` values that get the metabox. */
    const POST_TYPES = [ 'text', 'podcast' ];

    /** Record kinds that have a TTS tab (#140: tts_test holds only per-call details). */
    const TTS_KINDS = [ 'podcast_script', 'tts_test', 'tiktok_narration', 'tiktok_short' ];

    /** Maximum rows in the admin list. */
    const LIST_LIMIT = 200;

    /** Light columns (no prompts/response) used by the selector and the list. */
    const LIGHT_COLUMNS = 'id, created_at, trace_id, kind, briefing_date, edition, post_id, status, error_message, duration_ms';

    /** JSON columns decoded for the structured tabs. */
    const JSON_COLUMNS = 'config_json, inputs_json, memory_json, tts_json, tts_calls_json, usage_json';

    public function __construct() {
        add_action( 'add_meta_boxes', [ $this, 'add_metabox' ], 10, 2 );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'wp_ajax_' . self::AJAX_TAB, [ $this, 'ajax_tab' ] );
        add_action( 'wp_ajax_' . self::AJAX_FIELD, [ $this, 'ajax_field' ] );
        add_action( 'wp_ajax_' . self::AJAX_RAW, [ $this, 'ajax_raw' ] );
    }

    // ---------------------------------------------------------------------
    // Access control
    // ---------------------------------------------------------------------

    /** Editors: may open every record and the "Generation records" page. */
    public static function can_view(): bool {
        return current_user_can( self::CAPABILITY );
    }

    /**
     * Whether the user may reach any inspector surface (metabox, endpoints). Authors
     * pass here so they can open their own interactive records; every record is still
     * checked with can_view_record().
     */
    public static function can_view_any(): bool {
        return self::can_view() || current_user_can( 'edit_posts' );
    }

    /**
     * User ID stored on a record (config.user_id), 0 when none.
     */
    public static function get_record_author_id( int $id ): int {
        global $wpdb;
        if ( $id <= 0 || ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return 0;
        }
        $table  = PressHub_AI_Generation_Recorder::get_table_name();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix / internal constant, not user input.
        $json   = $wpdb->get_var( $wpdb->prepare( "SELECT config_json FROM {$table} WHERE id = %d", $id ) );
        $config = ( null !== $json && '' !== (string) $json ) ? json_decode( (string) $json, true ) : [];
        return is_array( $config ) ? max( 0, (int) ( $config['user_id'] ?? 0 ) ) : 0;
    }

    /**
     * Whether the current user may open this record: edit_others_posts, or the
     * record's own author for the interactive kinds that can hold unpublished work.
     */
    public static function can_view_record( int $id ): bool {
        $row = self::get_light_row( $id );
        if ( null === $row ) {
            return false;
        }
        $kind = (string) ( $row['kind'] ?? '' );
        // #428/#430: team records require the Daily Briefing permission in
        // addition to the inspector rule; existing records keep their rule.
        if ( in_array( $kind, PressHub_AI_Generation_Recorder::TEAM_KINDS, true ) ) {
            if ( ! function_exists( 'current_user_can' ) || ! class_exists( 'PressHub_Capabilities' ) || ! current_user_can( PressHub_Capabilities::briefing() ) ) {
                return false;
            }
        }
        if ( self::can_view() ) {
            return true;
        }
        return PressHub_AI_Generation_Recorder::user_can_open( $kind, self::get_record_author_id( $id ), (int) get_current_user_id() );
    }

    /**
     * Verify nonce, then the capability, then the record for an AJAX request. A bad
     * nonce dies inside check_ajax_referer(); a missing capability, or a record the
     * user may not open (including a missing one, to avoid an existence oracle for
     * non-editors), returns a JSON 403.
     */
    private function guard_ajax( int $record_id = 0 ): void {
        check_ajax_referer( self::NONCE_ACTION, 'nonce' );
        if ( ! self::can_view_any() || ( $record_id > 0 && ! self::can_view_record( $record_id ) ) || ( $record_id <= 0 && ! self::can_view() ) ) {
            wp_send_json_error( [ 'message' => __( 'You do not have permission to view generation records.', 'presshub-ai-editor' ) ], 403 );
        }
    }

    // ---------------------------------------------------------------------
    // Metabox registration and assets
    // ---------------------------------------------------------------------

    /**
     * Posts with a generation inspector: briefing / podcast posts, and (#140) any post
     * a record was attached to (co-author draft, scorecard, copilot chat, image).
     */
    public static function is_inspectable_post( int $post_id ): bool {
        if ( $post_id <= 0 ) {
            return false;
        }
        if ( in_array( (string) get_post_meta( $post_id, '_presshub_briefing_type', true ), self::POST_TYPES, true ) ) {
            return true;
        }
        return ! empty( self::get_post_record_ids( $post_id ) );
    }

    /**
     * Whether the user may open at least one record attached to the post. Editors
     * always can; authors only for their own interactive records.
     */
    public static function user_can_see_post_records( int $post_id ): bool {
        if ( self::can_view() ) {
            return true;
        }
        if ( ! self::can_view_any() ) {
            return false;
        }
        foreach ( self::get_post_record_ids( $post_id ) as $record_id ) {
            if ( self::can_view_record( $record_id ) ) {
                return true;
            }
        }
        return false;
    }

    public function add_metabox( $post_type, $post = null ): void {
        if ( 'post' !== $post_type || ! is_object( $post ) || ! self::can_view_any() ) {
            return;
        }
        if ( ! self::is_inspectable_post( (int) $post->ID ) || ! self::user_can_see_post_records( (int) $post->ID ) ) {
            return;
        }
        add_meta_box(
            self::METABOX_ID,
            __( 'Generation Inspector', 'presshub-ai-editor' ),
            [ $this, 'render_metabox' ],
            'post',
            'normal',
            'default'
        );
    }

    public function enqueue_assets( $hook ): void {
        $hook = (string) $hook;
        $load = false;
        if ( 'post.php' === $hook ) {
            $post_id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
            $load    = self::is_inspectable_post( $post_id ) && self::user_can_see_post_records( $post_id );
        } elseif ( false !== strpos( $hook, self::PAGE_SLUG ) ) {
            $load = true;
        }
        if ( ! $load || ! self::can_view_any() ) {
            return;
        }
        // The records page stays editor-only; authors only reach the post-screen metabox.
        if ( ! self::can_view() && 'post.php' !== $hook ) {
            return;
        }

        wp_enqueue_style( self::STYLE_HANDLE, PRESSHUB_AI_URL . 'assets/generation-inspector.css', [], PRESSHUB_AI_VERSION );
        wp_enqueue_script( self::SCRIPT_HANDLE, PRESSHUB_AI_URL . 'assets/generation-inspector.js', [ 'jquery' ], PRESSHUB_AI_VERSION, true );
        wp_localize_script( self::SCRIPT_HANDLE, 'presshubInspector', [
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( self::NONCE_ACTION ),
            'actions'  => [
                'tab'   => self::AJAX_TAB,
                'field' => self::AJAX_FIELD,
            ],
            'i18n'     => [
                'loading'      => __( 'Loading...', 'presshub-ai-editor' ),
                'error'        => __( 'Could not load this section.', 'presshub-ai-editor' ),
                'copy'         => __( 'Copy', 'presshub-ai-editor' ),
                'copied'       => __( 'Copied', 'presshub-ai-editor' ),
                'copy_failed'  => __( 'Copy failed', 'presshub-ai-editor' ),
                'characters'   => /* translators: %s: number of characters. */ __( '%s characters', 'presshub-ai-editor' ),
                'empty'        => __( '(empty)', 'presshub-ai-editor' ),
                'raw_intro'    => __( 'Download the complete record (settings, inputs, memory, prompts, response, usage, TTS) as JSON.', 'presshub-ai-editor' ),
                'raw_download' => __( 'Download raw JSON', 'presshub-ai-editor' ),
            ],
        ] );
    }

    // ---------------------------------------------------------------------
    // Data access (read-only)
    // ---------------------------------------------------------------------

    /**
     * Light record row (no prompts/response/JSON blobs) or null.
     */
    public static function get_light_row( int $id ): ?array {
        global $wpdb;
        if ( $id <= 0 || ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return null;
        }
        $table = PressHub_AI_Generation_Recorder::get_table_name();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix / internal constant, not user input.
        $row   = $wpdb->get_row( $wpdb->prepare( 'SELECT ' . self::LIGHT_COLUMNS . " FROM {$table} WHERE id = %d", $id ), ARRAY_A );
        if ( ! is_array( $row ) || empty( $row ) ) {
            return null;
        }
        return self::normalize_light_row( $row );
    }

    private static function normalize_light_row( array $row ): array {
        $row['id']          = (int) ( $row['id'] ?? 0 );
        $row['post_id']     = (int) ( $row['post_id'] ?? 0 );
        $row['duration_ms'] = (int) ( $row['duration_ms'] ?? 0 );
        foreach ( [ 'created_at', 'trace_id', 'kind', 'briefing_date', 'edition', 'status' ] as $key ) {
            $row[ $key ] = (string) ( $row[ $key ] ?? '' );
        }
        $row['error_message'] = (string) ( $row['error_message'] ?? '' );
        return $row;
    }

    /**
     * Record with decoded JSON fields but WITHOUT the large text columns.
     */
    public static function get_structured_record( int $id ): ?array {
        global $wpdb;
        $light = self::get_light_row( $id );
        if ( null === $light ) {
            return null;
        }
        $table = PressHub_AI_Generation_Recorder::get_table_name();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix / internal constant, not user input.
        $row   = $wpdb->get_row( $wpdb->prepare( 'SELECT ' . self::JSON_COLUMNS . " FROM {$table} WHERE id = %d", $id ), ARRAY_A );
        $row   = is_array( $row ) ? $row : [];
        foreach ( PressHub_AI_Generation_Recorder::JSON_COLUMNS as $column => $key ) {
            $decoded = null;
            if ( isset( $row[ $column ] ) && '' !== (string) $row[ $column ] ) {
                $decoded = json_decode( (string) $row[ $column ], true );
            }
            $light[ $key ] = is_array( $decoded ) ? $decoded : ( 'tts' === $key ? null : [] );
        }
        return $light;
    }

    /**
     * One large text column. $field must be one of TEXT_FIELDS (callers validate).
     */
    public static function get_text_field( int $id, string $field ): ?string {
        global $wpdb;
        if ( $id <= 0 || ! in_array( $field, self::TEXT_FIELDS, true ) || ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return null;
        }
        $table = PressHub_AI_Generation_Recorder::get_table_name();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix / internal constant, not user input.
        $value = $wpdb->get_var( $wpdb->prepare( "SELECT {$field} FROM {$table} WHERE id = %d", $id ) );
        return null === $value ? '' : (string) $value;
    }

    /**
     * Ids attached to a post (clean int list, no duplicates).
     *
     * @return int[]
     */
    public static function get_post_record_ids( int $post_id ): array {
        $raw = get_post_meta( $post_id, PressHub_AI_Generation_Recorder::POST_META_KEY, true );
        if ( ! is_array( $raw ) ) {
            return [];
        }
        $ids = [];
        foreach ( $raw as $value ) {
            $id = (int) $value;
            if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Light rows for a post, newest first.
     */
    public static function get_post_records( int $post_id ): array {
        $rows = [];
        foreach ( self::get_post_record_ids( $post_id ) as $id ) {
            $row = self::get_light_row( $id );
            if ( null !== $row ) {
                $rows[] = $row;
            }
        }
        usort( $rows, static function ( $a, $b ) {
            $cmp = strcmp( $b['created_at'], $a['created_at'] );
            return 0 !== $cmp ? $cmp : $b['id'] <=> $a['id'];
        } );
        return $rows;
    }

    /**
     * Sanitize list filters: date_from/date_to (YYYY-MM-DD), kind, status.
     * Invalid values are dropped (never passed to SQL).
     */
    public static function sanitize_filters( array $input ): array {
        $filters = [];
        foreach ( [ 'date_from', 'date_to' ] as $key ) {
            $value = isset( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : '';
            if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
                $filters[ $key ] = $value;
            }
        }
        $kind = isset( $input['kind'] ) ? (string) $input['kind'] : '';
        if ( in_array( $kind, PressHub_AI_Generation_Recorder::KINDS, true ) ) {
            $filters['kind'] = $kind;
        }
        $status = isset( $input['status'] ) ? (string) $input['status'] : '';
        if ( in_array( $status, [ 'success', 'error' ], true ) ) {
            $filters['status'] = $status;
        }
        // 2.99.0: only the generations that used one prompt version.
        $prompt_version = isset( $input['prompt_version'] ) && is_scalar( $input['prompt_version'] ) ? (int) $input['prompt_version'] : 0;
        if ( $prompt_version > 0 ) {
            $filters['prompt_version'] = $prompt_version;
        }
        return $filters;
    }

    /**
     * Filtered list of light rows (plus provider/model from config_json), newest first.
     *
     * @param array $filters See sanitize_filters().
     */
    public static function query_records( array $filters = [], int $limit = self::LIST_LIMIT ): array {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return [];
        }
        $filters = self::sanitize_filters( $filters );
        $table   = PressHub_AI_Generation_Recorder::get_table_name();

        $where = [];
        if ( isset( $filters['date_from'] ) ) {
            $where[] = $wpdb->prepare( 'briefing_date >= %s', $filters['date_from'] );
        }
        if ( isset( $filters['date_to'] ) ) {
            $where[] = $wpdb->prepare( 'briefing_date <= %s', $filters['date_to'] );
        }
        if ( isset( $filters['kind'] ) ) {
            $where[] = $wpdb->prepare( 'kind = %s', $filters['kind'] );
        }
        // #428/#430: hide team records from users without the Daily Briefing permission.
        if ( function_exists( 'current_user_can' ) && class_exists( 'PressHub_Capabilities' ) && ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            $team_kinds = array_map( static function ( $k ) use ( $wpdb ) { return $wpdb->prepare( '%s', $k ); }, PressHub_AI_Generation_Recorder::TEAM_KINDS );
            if ( $team_kinds ) {
                $where[] = 'kind NOT IN (' . implode( ',', $team_kinds ) . ')';
            }
        }
        if ( isset( $filters['status'] ) ) {
            $where[] = $wpdb->prepare( 'status = %s', $filters['status'] );
        }
        if ( isset( $filters['prompt_version'] ) ) {
            $ids = class_exists( 'PressHub_AI_Prompt_Versions' )
                // Every record of the version: the other filters and the LIMIT
                // below pick from them (a cap here would hide older matches).
                ? PressHub_AI_Prompt_Versions::record_ids_for_version( (int) $filters['prompt_version'] )
                : [];
            if ( empty( $ids ) ) {
                return [];
            }
            $where[] = 'id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')';
        }

        $sql  = 'SELECT ' . self::LIGHT_COLUMNS . ', config_json, tts_json FROM ' . $table;
        $sql .= $where ? ' WHERE ' . implode( ' AND ', $where ) : '';
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT ' . max( 1, (int) $limit );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL is built from internal table names and prepared placeholders upstream.
        $results = $wpdb->get_results( $sql, ARRAY_A );
        $rows    = [];
        foreach ( is_array( $results ) ? $results : [] as $row ) {
            $config = ( isset( $row['config_json'] ) && '' !== (string) $row['config_json'] ) ? json_decode( (string) $row['config_json'], true ) : [];
            $config = is_array( $config ) ? $config : [];
            $tts    = ( isset( $row['tts_json'] ) && '' !== (string) $row['tts_json'] ) ? json_decode( (string) $row['tts_json'], true ) : [];
            $tts    = is_array( $tts ) ? $tts : [];
            unset( $row['config_json'], $row['tts_json'] );
            $row              = self::normalize_light_row( $row );
            $row['model']     = (string) ( $config['model'] ?? '' );
            $row['tts_model'] = self::list_tts_model( (string) $row['kind'], $config, $tts );
            // A TTS-only record has no text model: its Model column would repeat the TTS model.
            if ( in_array( $row['kind'], [ 'tts_test', 'tiktok_narration', 'tiktok_short' ], true ) ) {
                $row['model'] = '';
            }
            $row['prompt_versions'] = isset( $config['prompt_versions'] ) && is_array( $config['prompt_versions'] ) ? $config['prompt_versions'] : [];
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * TTS model shown in the records list, without loading the per-call log:
     * the models that spoke (tts.models_used), else the configured TTS model
     * (tts.model), else the first call's model of a TTS test record.
     */
    public static function list_tts_model( string $kind, array $config, array $tts ): string {
        if ( ! in_array( $kind, self::TTS_KINDS, true ) ) {
            return '';
        }
        if ( is_array( $tts['models_used'] ?? null ) && class_exists( 'PressHub_AI_TTS_Call_Recorder' ) ) {
            $label = PressHub_AI_TTS_Call_Recorder::models_label( $tts['models_used'] );
            if ( '' !== $label ) {
                return $label;
            }
        }
        // tts.model is the Gemini model setting; a Google Cloud run never used it.
        if ( '' !== (string) ( $tts['model'] ?? '' ) && 'google_cloud' !== (string) ( $tts['engine'] ?? '' ) ) {
            return (string) $tts['model'];
        }
        return 'tts_test' === $kind ? (string) ( $config['model'] ?? '' ) : '';
    }

    /**
     * TTS model and voice rows for a full record: from the logged calls when there
     * are any (the models that actually spoke), else from the stored TTS settings.
     *
     * @return array Label => value rows for kv_table(); empty for non-TTS kinds.
     */
    private static function tts_used_rows( array $record ): array {
        if ( ! in_array( $record['kind'] ?? '', self::TTS_KINDS, true ) ) {
            return [];
        }
        $tts     = is_array( $record['tts'] ?? null ) ? $record['tts'] : [];
        $summary = class_exists( 'PressHub_AI_TTS_Call_Recorder' ) ? PressHub_AI_TTS_Call_Recorder::summarize( $record['tts_calls'] ?? null ) : [];
        $model   = class_exists( 'PressHub_AI_TTS_Call_Recorder' ) ? PressHub_AI_TTS_Call_Recorder::models_label( $summary ) : '';
        if ( '' === $model ) {
            $model = self::list_tts_model( (string) $record['kind'], is_array( $record['config'] ?? null ) ? $record['config'] : [], $tts );
        }
        $voices = ! empty( $summary['voices'] ) ? implode( ', ', $summary['voices'] ) : '';
        if ( '' === $voices && is_array( $tts['voices'] ?? null ) ) {
            $voices = implode( ', ', array_filter( array_map( 'strval', array_values( $tts['voices'] ) ), 'strlen' ) );
        }
        $engine = ! empty( $summary['engines'] ) ? implode( ', ', $summary['engines'] ) : (string) ( $tts['engine'] ?? '' );
        $rows   = [ __( 'TTS model', 'presshub-ai-editor' ) => $model ];
        if ( '' !== $voices ) {
            $rows[ __( 'TTS voices', 'presshub-ai-editor' ) ] = $voices;
        }
        if ( '' !== $engine ) {
            $rows[ __( 'TTS engine', 'presshub-ai-editor' ) ] = $engine;
        }
        $configured = (string) ( $tts['model'] ?? '' );
        $gemini_ran = in_array( 'gemini', (array) ( $summary['engines'] ?? [] ), true );
        if ( '' !== $configured && $gemini_ran && ! empty( $summary['models'] ) && ! isset( $summary['models'][ $configured ] ) ) {
            $rows[ __( 'Configured TTS model', 'presshub-ai-editor' ) ] = $configured;
        }
        return $rows;
    }

    // ---------------------------------------------------------------------
    // AJAX endpoints
    // ---------------------------------------------------------------------

    /** Structured tab (escaped HTML fragment). */
    public function ajax_tab(): void {
        $this->guard_ajax( $this->requested_record_id() );
        $tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        if ( ! in_array( $tab, self::HTML_TABS, true ) ) {
            wp_send_json_error( [ 'message' => __( 'Unknown tab.', 'presshub-ai-editor' ) ], 400 );
        }
        $record = self::get_structured_record( $this->requested_record_id() );
        if ( null === $record ) {
            wp_send_json_error( [ 'message' => __( 'Generation record not found.', 'presshub-ai-editor' ) ], 404 );
        }
        wp_send_json_success( [ 'tab' => $tab, 'html' => self::render_tab( $record, $tab ) ] );
    }

    /** One large text field as JSON data (client inserts with textContent). */
    public function ajax_field(): void {
        $this->guard_ajax( $this->requested_record_id() );
        $field = isset( $_POST['field'] ) ? sanitize_key( wp_unslash( $_POST['field'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        if ( ! in_array( $field, self::TEXT_FIELDS, true ) ) {
            wp_send_json_error( [ 'message' => __( 'Unknown field.', 'presshub-ai-editor' ) ], 400 );
        }
        $id = $this->requested_record_id();
        if ( null === self::get_light_row( $id ) ) {
            wp_send_json_error( [ 'message' => __( 'Generation record not found.', 'presshub-ai-editor' ) ], 404 );
        }
        $value = (string) self::get_text_field( $id, $field );
        wp_send_json_success( [
            'field' => $field,
            'value' => $value,
            'chars' => function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value ),
        ] );
    }

    /** Raw JSON download of the complete record. */
    public function ajax_raw(): void {
        check_ajax_referer( self::NONCE_ACTION, 'nonce' );
        $requested_id = $this->requested_record_id( $_GET );
        if ( ! self::can_view_any() || ! self::can_view_record( $requested_id ) ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'presshub-ai-editor' ), 403 );
        }
        $json = self::build_raw_json( $requested_id );
        if ( null === $json ) {
            wp_die( esc_html__( 'Generation record not found.', 'presshub-ai-editor' ), 404 );
        }
        $id = $this->requested_record_id( $_GET );
        if ( function_exists( 'nocache_headers' ) ) {
            nocache_headers();
        }
        header( 'Content-Type: application/json; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="presshub-generation-record-' . $id . '.json"' );
        header( 'X-Content-Type-Options: nosniff' );
        echo $json; // phpcs:ignore WordPress.Security.EscapeOutput -- JSON download, served as attachment.
        exit;
    }

    /** Full record as pretty JSON, or null when missing. */
    public static function build_raw_json( int $id ): ?string {
        $record = PressHub_AI_Generation_Recorder::get( $id );
        if ( null === $record ) {
            return null;
        }
        $json = wp_json_encode( $record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
        return false === $json ? null : $json;
    }

    private function requested_record_id( ?array $source = null ): int {
        $source = $source ?? $_POST; // phpcs:ignore WordPress.Security.NonceVerification
        return isset( $source['record_id'] ) ? max( 0, (int) $source['record_id'] ) : 0;
    }

    // ---------------------------------------------------------------------
    // Rendering helpers (every value escaped)
    // ---------------------------------------------------------------------

    public static function kind_label( string $kind ): string {
        $labels = [
            'briefing_text'  => __( 'Briefing text', 'presshub-ai-editor' ),
            'podcast_script' => __( 'Podcast script', 'presshub-ai-editor' ),
            'memory_digest'  => __( 'Memory digest', 'presshub-ai-editor' ),
            'memory_rollup'  => __( 'Memory rollup', 'presshub-ai-editor' ),
            'memory_stakeholders' => __( 'Stakeholder fiches', 'presshub-ai-editor' ),
            'memory_policy'  => __( 'Policy fiches', 'presshub-ai-editor' ),
            'coauthor_draft' => __( 'Co-author draft', 'presshub-ai-editor' ),
            'scorecard'      => __( 'Editorial scorecard', 'presshub-ai-editor' ),
            'copilot_chat'   => __( 'Copilot chat', 'presshub-ai-editor' ),
            'research'       => __( 'Research', 'presshub-ai-editor' ),
            'image_generation' => __( 'Image generation', 'presshub-ai-editor' ),
            'generic'        => __( 'Other LLM call', 'presshub-ai-editor' ),
            'tts_test'       => __( 'TTS test', 'presshub-ai-editor' ),
            'tiktok_narration' => __( 'TikTok narration', 'presshub-ai-editor' ),
            'tiktok_short'     => __( 'Shorts voice (TikTok/YouTube)', 'presshub-ai-editor' ),
            'tiktok_short_script' => __( 'Shorts script (TikTok/YouTube)', 'presshub-ai-editor' ),
            'tiktok_short_translation' => __( 'Shorts translation (other languages)', 'presshub-ai-editor' ),
            'post_images_plan'    => __( 'Post image plan (social)', 'presshub-ai-editor' ),
            'seo'              => __( 'SEO & media metadata', 'presshub-ai-editor' ),
            'daily_dossier'    => __( 'Daily dossier', 'presshub-ai-editor' ),
            'light_story'      => __( 'Daily light story', 'presshub-ai-editor' ),
            'research_topic_selection' => __( 'Research topic selection', 'presshub-ai-editor' ),
            'research_orchestrator' => __( 'Research orchestrator', 'presshub-ai-editor' ),
            'research_web_search'      => __( 'Research web search', 'presshub-ai-editor' ),
            'research_pdf_extract'     => __( 'Research PDF extraction', 'presshub-ai-editor' ),
            'research_article'         => __( 'Research article', 'presshub-ai-editor' ),
            'journalist_editor'           => __( 'Journalist editor', 'presshub-ai-editor' ),
            'journalist_researcher'       => __( 'Journalist researcher', 'presshub-ai-editor' ),
            'journalist_investigator'     => __( 'Journalist investigator', 'presshub-ai-editor' ),
            'journalist_writer'           => __( 'Journalist writer', 'presshub-ai-editor' ),
            'journalist_fact_checker'     => __( 'Journalist fact-checker', 'presshub-ai-editor' ),
            'journalist_copy_editor'      => __( 'Journalist copy editor', 'presshub-ai-editor' ),
            'journalist_legal_reviewer'   => __( 'Journalist legal reviewer', 'presshub-ai-editor' ),
            'journalist_seo_editor'       => __( 'Journalist SEO editor', 'presshub-ai-editor' ),
        ];
        return $labels[ $kind ] ?? $kind;
    }

    private static function fmt( $value ): string {
        if ( null === $value || '' === $value ) {
            return "\u{2014}";
        }
        if ( is_bool( $value ) ) {
            return $value ? __( 'yes', 'presshub-ai-editor' ) : __( 'no', 'presshub-ai-editor' );
        }
        if ( is_scalar( $value ) ) {
            return (string) $value;
        }
        $json = wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        return false === $json ? '' : $json;
    }

    /** Escaped value for a table cell. */
    private static function cell( $value ): string {
        return esc_html( self::fmt( $value ) );
    }

    /** Key/value table; $rows = [ label => value ]; a value of [ 'html' => ... ] is pre-escaped. */
    private static function kv_table( array $rows ): string {
        $html = '<table class="widefat striped presshub-inspector-kv"><tbody>';
        foreach ( $rows as $label => $value ) {
            $cell  = ( is_array( $value ) && isset( $value['html'] ) ) ? (string) $value['html'] : self::cell( $value );
            $html .= '<tr><th scope="row">' . esc_html( (string) $label ) . '</th><td>' . $cell . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    private static function section_heading( string $text ): string {
        return '<h4>' . esc_html( $text ) . '</h4>';
    }

    private static function notice( string $text ): string {
        return '<p class="presshub-inspector-notice">' . esc_html( $text ) . '</p>';
    }

    /** Link to a post edit screen, or plain escaped text when there is no link. */
    private static function post_link_html( int $post_id ): string {
        if ( $post_id <= 0 ) {
            return esc_html( "\u{2014}" );
        }
        $label = '#' . $post_id;
        if ( function_exists( 'get_the_title' ) ) {
            $title = trim( (string) get_the_title( $post_id ) );
            if ( '' !== $title ) {
                $label = $title . ' (#' . $post_id . ')';
            }
        }
        $url = function_exists( 'get_edit_post_link' ) ? (string) get_edit_post_link( $post_id, 'raw' ) : '';
        if ( '' === $url ) {
            return esc_html( $label );
        }
        return '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
    }

    /** Plain-text label for a user ID: display name (#id) when the user exists. */
    private static function user_label( int $user_id ): string {
        $label = '#' . $user_id;
        if ( function_exists( 'get_userdata' ) ) {
            $user = get_userdata( $user_id );
            if ( is_object( $user ) && ! empty( $user->display_name ) ) {
                $label = (string) $user->display_name . ' (#' . $user_id . ')';
            }
        }
        return $label;
    }

    /** Link to an external article URL only when it is http(s); otherwise plain text. */
    private static function article_title_html( string $title, string $url ): string {
        $title = '' !== trim( $title ) ? $title : "\u{2014}";
        if ( preg_match( '#^https?://#i', $url ) ) {
            return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer nofollow">' . esc_html( $title ) . '</a>';
        }
        return esc_html( $title );
    }

    public static function render_tab( array $record, string $tab ): string {
        switch ( $tab ) {
            case 'overview':
                return self::render_overview( $record );
            case 'articles':
                return self::render_articles( $record );
            case 'memory':
                return self::render_memory( $record );
            case 'tts':
                return self::render_tts( $record );
        }
        return '';
    }

    private static function render_overview( array $record ): string {
        $config = is_array( $record['config'] ?? null ) ? $record['config'] : [];
        $inputs = is_array( $record['inputs'] ?? null ) ? $record['inputs'] : [];
        $usage  = is_array( $record['usage'] ?? null ) ? $record['usage'] : [];
        $totals = is_array( $inputs['totals'] ?? null ) ? $inputs['totals'] : [];

        $provider = trim( self::fmt( $config['provider_id'] ?? ( $config['provider_type'] ?? '' ) ) );
        if ( isset( $config['provider_type'], $config['provider_id'] ) && '' !== (string) $config['provider_type'] ) {
            $provider .= ' (' . $config['provider_type'] . ')';
        }
        $status = $record['status'];
        if ( '' !== $record['error_message'] ) {
            $status .= ': ' . $record['error_message'];
        }

        $general = [
            __( 'Kind', 'presshub-ai-editor' )       => self::kind_label( $record['kind'] ),
            __( 'Briefing date', 'presshub-ai-editor' ) => $record['briefing_date'],
            __( 'Edition', 'presshub-ai-editor' )    => $record['edition'],
            __( 'Generated at', 'presshub-ai-editor' ) => $record['created_at'],
            __( 'Status', 'presshub-ai-editor' )     => $status,
            __( 'Duration', 'presshub-ai-editor' )   => $record['duration_ms'] . ' ms',
            __( 'Trace ID', 'presshub-ai-editor' )   => $record['trace_id'],
            __( 'Post', 'presshub-ai-editor' )       => [ 'html' => self::post_link_html( (int) $record['post_id'] ) ],
        ];
        // #140: who ran it (copilot chat without a post is identified by the user).
        if ( (int) ( $config['user_id'] ?? 0 ) > 0 ) {
            $general[ __( 'User', 'presshub-ai-editor' ) ] = self::user_label( (int) $config['user_id'] );
        }
        // #140: image generation links to the attachment it created.
        if ( (int) ( $inputs['attachment_id'] ?? 0 ) > 0 ) {
            $general[ __( 'Attachment', 'presshub-ai-editor' ) ] = [ 'html' => self::post_link_html( (int) $inputs['attachment_id'] ) ];
        }

        $settings = [
            __( 'Provider', 'presshub-ai-editor' )        => $provider,
            __( 'Provider source', 'presshub-ai-editor' ) => $config['provider_source'] ?? '',
            __( 'Model', 'presshub-ai-editor' )           => $config['model'] ?? '',
            __( 'Model source', 'presshub-ai-editor' )    => $config['model_source'] ?? '',
            __( 'Temperature', 'presshub-ai-editor' )     => $config['temperature'] ?? '',
            __( 'Max tokens', 'presshub-ai-editor' )      => $config['max_tokens'] ?? '',
            __( 'Timeout (s)', 'presshub-ai-editor' )     => $config['timeout'] ?? '',
            __( 'Preset', 'presshub-ai-editor' )          => $config['preset_id'] ?? '',
        ];
        foreach ( [ 'module', 'action', 'context_mode', 'articles_placement', 'duration', 'style', 'aspect_ratio' ] as $extra ) {
            if ( isset( $config[ $extra ] ) && '' !== (string) self::fmt( $config[ $extra ] ) ) {
                $settings[ ucfirst( str_replace( '_', ' ', $extra ) ) ] = $config[ $extra ];
            }
        }
        // Audio records: which TTS model and voices spoke. The Model row is the text
        // model; TTS-only records have none (a TTS test's config.model is its TTS model).
        if ( in_array( $record['kind'], [ 'tts_test', 'tiktok_narration', 'tiktok_short' ], true ) ) {
            unset( $settings[ __( 'Model', 'presshub-ai-editor' ) ], $settings[ __( 'Model source', 'presshub-ai-editor' ) ] );
        }
        $settings = array_merge( $settings, self::tts_used_rows( $record ) );

        // What call_provider() added to the system prompt (agenda, people and
        // policy fiches), so an editor can see which fiches a generation used.
        $knowledge = [];
        if ( isset( $config['policy_fiches'] ) ) {
            $knowledge[ __( 'Policy fiches', 'presshub-ai-editor' ) ] = self::knowledge_line( $config['policy_fiches'], $config['policy_fiches_chars'] ?? 0 );
        }
        if ( isset( $config['fact_checks'] ) ) {
            $knowledge[ __( 'Fact checks', 'presshub-ai-editor' ) ] = self::knowledge_line( $config['fact_checks'], $config['fact_checks_chars'] ?? 0 );
        }
        if ( isset( $config['stakeholders'] ) ) {
            $knowledge[ __( 'People fiches', 'presshub-ai-editor' ) ] = self::knowledge_line( $config['stakeholders'], $config['stakeholders_chars'] ?? 0 );
        }
        if ( isset( $config['editorial_agenda_version'] ) ) {
            $knowledge[ __( 'Editorial agenda', 'presshub-ai-editor' ) ] = 'v' . (int) $config['editorial_agenda_version'] . ' (' . (int) ( $config['editorial_agenda_chars'] ?? 0 ) . ' chars)';
        }
        // 2.99.0: the prompt studio versions the generation was written with.
        $prompt_rows = self::prompt_version_rows( $config );

        // Design principle: every cut a context limit made is shown with the call.
        $cuts = [];
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            $labels = [
                'editorial_agenda' => __( 'Editorial agenda', 'presshub-ai-editor' ),
                'stakeholders'     => __( 'People fiches', 'presshub-ai-editor' ),
                'policy_fiches'    => __( 'Policy fiches', 'presshub-ai-editor' ),
                'fact_checks'      => __( 'Fact checks', 'presshub-ai-editor' ),
                'material'         => __( 'Material', 'presshub-ai-editor' ),
            ];
            foreach ( PressHub_AI_Knowledge_Cuts::CONFIG_KEYS as $kind => $key ) {
                if ( ! empty( $config[ $key ] ) && is_array( $config[ $key ] ) ) {
                    $cuts[ $labels[ $kind ] ] = [ 'html' => '<ul class="presshub-inspector-cuts">' . implode( '', array_map( static function ( $line ) {
                        return '<li>' . esc_html( $line ) . '</li>';
                    }, PressHub_AI_Knowledge_Cuts::describe( $config[ $key ] ) ) ) . '</ul>' ];
                }
            }
        }
        $article_cuts = null;
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            list( $sent_articles, $dropped_articles ) = self::split_articles( $inputs );
            $article_cuts = PressHub_AI_Knowledge_Cuts::article_cuts( $sent_articles, $dropped_articles, $totals );
            $cut_lists    = [
                __( 'Articles', 'presshub-ai-editor' ) => PressHub_AI_Knowledge_Cuts::describe_articles( $article_cuts ),
                __( 'Editorial memory', 'presshub-ai-editor' ) => PressHub_AI_Knowledge_Cuts::describe_memory( is_array( $record['memory'] ?? null ) ? $record['memory'] : [] ),
            ];
            foreach ( $cut_lists as $label => $lines ) {
                if ( ! empty( $lines ) ) {
                    $cuts[ $label ] = [ 'html' => '<ul class="presshub-inspector-cuts">' . implode( '', array_map( static function ( $line ) {
                        return '<li>' . esc_html( $line ) . '</li>';
                    }, $lines ) ) . '</ul>' ];
                }
            }
        }

        $token_estimate = $inputs['token_estimate'] ?? ( $totals['capped_tokens_estimate'] ?? '' );
        $usage_rows     = [
            __( 'Prompt tokens', 'presshub-ai-editor' )     => $usage['prompt_tokens'] ?? '',
            __( 'Completion tokens', 'presshub-ai-editor' ) => $usage['completion_tokens'] ?? '',
            __( 'Total tokens', 'presshub-ai-editor' )      => $usage['total_tokens'] ?? '',
            __( 'Input token estimate', 'presshub-ai-editor' ) => $token_estimate,
        ];
        // 2.114.0: how the call was sent. Records from before 2.114.0 do not have it.
        if ( ! empty( $usage ) ) {
            $usage_rows = array_merge(
                [ __( 'Method', 'presshub-ai-editor' ) => self::method_text( $usage ) ],
                $usage_rows
            );
        }
        if ( isset( $totals['pool_tokens_estimate'] ) ) {
            $usage_rows[ __( 'Pool token estimate (before caps)', 'presshub-ai-editor' ) ] = $totals['pool_tokens_estimate'];
        }
        foreach ( [ 'finish_reason', 'truncated', 'response_truncated' ] as $flag ) {
            if ( array_key_exists( $flag, $usage ) ) {
                $usage_rows[ ucfirst( str_replace( '_', ' ', $flag ) ) ] = $usage[ $flag ];
            }
        }
        $articles_truncated = $totals['articles_truncated'] ?? '';
        if ( null !== $article_cuts && ( $article_cuts['shortened'] > 0 || $article_cuts['left_out'] > 0 ) ) {
            /* translators: 1: articles shortened, 2: articles left out by the count cap */
            $articles_truncated = sprintf( __( 'yes: %1$d shortened, %2$d left out (see "Left out because of limits")', 'presshub-ai-editor' ), $article_cuts['shortened'], $article_cuts['left_out'] );
        }
        $usage_rows[ __( 'Articles truncated (count or per-article cap)', 'presshub-ai-editor' ) ] = $articles_truncated;

        return self::section_heading( __( 'Generation', 'presshub-ai-editor' ) ) . self::kv_table( $general )
            . ( empty( $prompt_rows ) ? '' : self::section_heading( __( 'Prompt versions used', 'presshub-ai-editor' ) ) . self::kv_table( $prompt_rows ) )
            . self::section_heading( __( 'Request settings (as resolved)', 'presshub-ai-editor' ) ) . self::kv_table( $settings )
            . ( empty( $knowledge ) ? '' : self::section_heading( __( 'Editorial knowledge sent', 'presshub-ai-editor' ) ) . self::kv_table( $knowledge ) )
            . ( empty( $cuts ) ? '' : self::section_heading( __( 'Left out because of limits', 'presshub-ai-editor' ) ) . self::kv_table( $cuts ) )
            . self::section_heading( __( 'Usage and truncation', 'presshub-ai-editor' ) ) . self::kv_table( $usage_rows );
    }

    /** Standard, Flex or Batch for a record's usage (2.114.0); "not recorded" before that. */
    private static function method_text( array $usage ): string {
        if ( ! isset( $usage['service_tier'] ) || '' === (string) $usage['service_tier'] ) {
            return __( 'Not recorded (record made before 2.114.0)', 'presshub-ai-editor' );
        }
        return class_exists( 'PressHub_AI_Token_Logger' )
            ? PressHub_AI_Token_Logger::method_label( [ 'service_tier' => (string) $usage['service_tier'] ] )
            : (string) $usage['service_tier'];
    }

    /** Method of one TTS call entry (2.114.0): Standard, Batch (from the turn cache), or Cache. */
    private static function tts_method_text( array $entry ): string {
        $tier = (string) ( $entry['service_tier'] ?? '' );
        if ( 'cache_hit' === (string) ( $entry['phase'] ?? '' ) ) {
            return 'batch' === $tier ? __( 'Batch (turn cache)', 'presshub-ai-editor' ) : __( 'Turn cache', 'presshub-ai-editor' );
        }
        if ( '' === $tier ) {
            return '';
        }
        return class_exists( 'PressHub_AI_Token_Logger' ) ? PressHub_AI_Token_Logger::method_label( [ 'service_tier' => $tier ] ) : $tier;
    }

    /**
     * "v3 · History and changes" rows for the prompt versions on a record's
     * config (2.99.0). The link opens the prompt's history in Settings for
     * users who may edit that prompt.
     */
    private static function prompt_version_rows( array $config ): array {
        if ( empty( $config['prompt_versions'] ) || ! class_exists( 'PressHub_AI_Prompt_Versions' ) ) {
            return [];
        }
        $rows = [];
        foreach ( PressHub_AI_Prompt_Versions::clean_refs( $config['prompt_versions'] ) as $ref ) {
            $key   = $ref['key'];
            $label = PressHub_AI_Prompt_Versions::is_tracked( $key ) ? PressHub_AI_Prompt_Versions::label( $key ) : ( '' !== $ref['label'] ? $ref['label'] : $key );
            /* translators: %d: prompt version number */
            $html  = esc_html( sprintf( __( 'v%d', 'presshub-ai-editor' ), $ref['version'] ) );
            if ( PressHub_AI_Prompt_Versions::is_tracked( $key ) && current_user_can( PressHub_AI_Prompt_Versions::capability_for( $key ) ) ) {
                $html .= ' · <a href="' . esc_url( PressHub_AI_Prompt_Versions::history_url( $key, $ref['version_id'] ) ) . '">'
                    . esc_html__( 'Text, history and changes', 'presshub-ai-editor' ) . '</a>';
            }
            $html .= ' · <a href="' . esc_url( PressHub_AI_Prompt_Versions::records_url( $ref['version_id'] ) ) . '">'
                . esc_html__( 'Other generations with this version', 'presshub-ai-editor' ) . '</a>';
            $rows[ $label ] = [ 'html' => $html ];
        }
        return $rows;
    }

    /** Short "Curator v3, System v1" line for the records list (2.99.0). */
    private static function prompt_versions_cell( array $config ): string {
        if ( empty( $config['prompt_versions'] ) || ! class_exists( 'PressHub_AI_Prompt_Versions' ) ) {
            return '—';
        }
        $parts = [];
        foreach ( PressHub_AI_Prompt_Versions::clean_refs( $config['prompt_versions'] ) as $ref ) {
            $label   = PressHub_AI_Prompt_Versions::is_tracked( $ref['key'] ) ? PressHub_AI_Prompt_Versions::label( $ref['key'] ) : $ref['label'];
            $parts[] = '<a href="' . esc_url( PressHub_AI_Prompt_Versions::records_url( $ref['version_id'] ) ) . '" title="' . esc_attr( $label ) . '">'
                . esc_html( $label . ' v' . $ref['version'] ) . '</a>';
        }
        return empty( $parts ) ? '—' : implode( '<br />', $parts );
    }

    /** "a, b (1234 chars)" for a list of injected fiches. */
    private static function knowledge_line( $items, $chars ): string {
        $items = array_values( array_filter( array_map( 'strval', is_array( $items ) ? $items : [] ), 'strlen' ) );
        return ( empty( $items ) ? '—' : implode( ', ', $items ) ) . ' (' . (int) $chars . ' chars)';
    }

    /**
     * Normalise the two stored article shapes:
     * briefing: inputs.articles = { sent: [], dropped: [] }
     * podcast:  inputs.articles = [ ... ] and inputs.not_selected = [ ... ]
     *
     * @return array{0:array,1:array}
     */
    public static function split_articles( array $inputs ): array {
        $articles = $inputs['articles'] ?? [];
        if ( ! is_array( $articles ) ) {
            return [ [], [] ];
        }
        if ( array_key_exists( 'sent', $articles ) || array_key_exists( 'dropped', $articles ) ) {
            $sent    = is_array( $articles['sent'] ?? null ) ? $articles['sent'] : [];
            $dropped = is_array( $articles['dropped'] ?? null ) ? $articles['dropped'] : [];
        } else {
            $sent    = $articles;
            $dropped = [];
            if ( is_array( $inputs['not_selected'] ?? null ) ) {
                foreach ( $inputs['not_selected'] as $entry ) {
                    if ( is_array( $entry ) ) {
                        $entry['reason'] = $entry['reason'] ?? 'not_selected';
                        $dropped[]       = $entry;
                    }
                }
            }
        }
        return [ array_values( array_filter( $sent, 'is_array' ) ), array_values( array_filter( $dropped, 'is_array' ) ) ];
    }

    private static function render_articles( array $record ): string {
        $inputs = is_array( $record['inputs'] ?? null ) ? $record['inputs'] : [];
        $totals = is_array( $inputs['totals'] ?? null ) ? $inputs['totals'] : [];
        list( $sent, $dropped ) = self::split_articles( $inputs );

        $html = '';
        if ( ! empty( $totals ) ) {
            $rows = [
                __( 'Max articles (cap)', 'presshub-ai-editor' )         => $totals['cap_articles'] ?? '',
                __( 'Max characters per article (cap)', 'presshub-ai-editor' ) => $totals['cap_chars_per_article'] ?? '',
                __( 'Articles in pool', 'presshub-ai-editor' )           => $totals['articles_count_original'] ?? '',
                __( 'Articles sent', 'presshub-ai-editor' )              => $totals['articles_count'] ?? count( $sent ),
            ];
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                $cut = PressHub_AI_Knowledge_Cuts::article_cuts( $sent, $dropped, $totals );
                $rows[ __( 'Articles shortened by the per-article cap', 'presshub-ai-editor' ) ] = $cut['shortened'];
                $rows[ __( 'Characters cut from them', 'presshub-ai-editor' ) ]                 = $cut['chars_cut'];
                $rows[ __( 'Articles left out by the article cap', 'presshub-ai-editor' ) ]     = $cut['left_out'];
            }
            $html .= self::section_heading( __( 'Caps and totals', 'presshub-ai-editor' ) ) . self::kv_table( $rows );
        }
        if ( isset( $inputs['context_mode'] ) || isset( $inputs['context_used'] ) ) {
            $html .= self::kv_table( [
                __( 'Context mode', 'presshub-ai-editor' ) => $inputs['context_mode'] ?? '',
                __( 'Context used', 'presshub-ai-editor' ) => $inputs['context_used'] ?? '',
                __( 'Articles in system prompt', 'presshub-ai-editor' ) => $inputs['articles_in_system_prompt'] ?? '',
            ] );
        }

        $html .= self::section_heading( sprintf( /* translators: %d: number of articles */ __( 'Articles sent (%d)', 'presshub-ai-editor' ), count( $sent ) ) );
        if ( empty( $sent ) ) {
            $html .= self::notice( __( 'No article inputs were recorded for this generation.', 'presshub-ai-editor' ) );
        } else {
            $html .= '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Title', 'presshub-ai-editor' ) . '</th><th>'
                . esc_html__( 'Source', 'presshub-ai-editor' ) . '</th><th>' . esc_html__( 'Characters sent', 'presshub-ai-editor' ) . '</th><th>'
                . esc_html__( 'Characters in full', 'presshub-ai-editor' ) . '</th><th>'
                . esc_html__( 'Truncated', 'presshub-ai-editor' ) . '</th></tr></thead><tbody>';
            foreach ( $sent as $article ) {
                $html .= '<tr><td>' . self::article_title_html( self::fmt_plain( $article['title'] ?? '' ), self::fmt_plain( $article['url'] ?? '' ) ) . '</td><td>'
                    . self::cell( $article['source'] ?? '' ) . '</td><td>' . self::cell( $article['chars_sent'] ?? '' ) . '</td><td>'
                    . self::cell( $article['chars_original'] ?? '' ) . '</td><td>'
                    . self::cell( $article['truncated'] ?? '' ) . '</td></tr>';
            }
            $html .= '</tbody></table>';
        }

        $html .= self::section_heading( sprintf( /* translators: %d: dropped. */ __( 'Articles dropped (%d)', 'presshub-ai-editor' ), count( $dropped ) ) );
        if ( empty( $dropped ) ) {
            $html .= self::notice( __( 'No articles were dropped.', 'presshub-ai-editor' ) );
        } else {
            $reasons = [
                'cap_articles' => __( 'Over the maximum article count (cap)', 'presshub-ai-editor' ),
                'not_selected' => __( 'Not selected by the editor', 'presshub-ai-editor' ),
                'duplicate'    => __( 'Duplicate', 'presshub-ai-editor' ),
            ];
            $html .= '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Title', 'presshub-ai-editor' ) . '</th><th>'
                . esc_html__( 'Source', 'presshub-ai-editor' ) . '</th><th>' . esc_html__( 'Reason', 'presshub-ai-editor' ) . '</th></tr></thead><tbody>';
            foreach ( $dropped as $article ) {
                $reason = self::fmt_plain( $article['reason'] ?? '' );
                $html  .= '<tr><td>' . self::article_title_html( self::fmt_plain( $article['title'] ?? '' ), self::fmt_plain( $article['url'] ?? '' ) ) . '</td><td>'
                    . self::cell( $article['source'] ?? '' ) . '</td><td>' . esc_html( $reasons[ $reason ] ?? $reason ) . '</td></tr>';
            }
            $html .= '</tbody></table>';
        }
        return $html;
    }

    /** Scalar-as-string for values that feed a helper expecting a string. */
    private static function fmt_plain( $value ): string {
        return is_scalar( $value ) ? (string) $value : '';
    }

    /** Memory editor URL for an entry; empty unless the memory editor (#137) supplies one via the filter. */
    private static function memory_editor_url( $entry_id ): string {
        $url = apply_filters( 'presshub_ai_memory_editor_url', '', $entry_id );
        return is_string( $url ) ? $url : '';
    }

    private static function render_memory_entries( array $entries ): string {
        $html = '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Entry', 'presshub-ai-editor' ) . '</th><th>'
            . esc_html__( 'Tier', 'presshub-ai-editor' ) . '</th><th>' . esc_html__( 'Period', 'presshub-ai-editor' ) . '</th><th>'
            . esc_html__( 'Edition', 'presshub-ai-editor' ) . '</th><th>' . esc_html__( 'Characters', 'presshub-ai-editor' ) . '</th><th>'
            . esc_html__( 'Origin', 'presshub-ai-editor' ) . '</th><th>' . esc_html__( 'Status', 'presshub-ai-editor' ) . '</th></tr></thead><tbody>';
        foreach ( $entries as $entry ) {
            if ( ! is_array( $entry ) ) {
                $entry = [ 'id' => $entry ];
            }
            $id    = $entry['id'] ?? ( $entry['entry_id'] ?? '' );
            $label = self::fmt( $id );
            $url   = '' !== self::fmt_plain( $id ) ? self::memory_editor_url( $id ) : '';
            $id_html = '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( '#' . $label ) . '</a>' : esc_html( '#' . $label );
            if ( isset( $entry['reason'] ) ) {
                $id_html .= ' <em>(' . esc_html( self::fmt( $entry['reason'] ) ) . ')</em>';
            }
            $period = $entry['period'] ?? '';
            if ( '' === $period && isset( $entry['period_start'] ) ) {
                $period = $entry['period_start'] . ( isset( $entry['period_end'] ) && $entry['period_end'] !== $entry['period_start'] ? ' / ' . $entry['period_end'] : '' );
            }
            $html .= '<tr><td>' . $id_html . '</td><td>' . self::cell( $entry['tier'] ?? ( $entry['scope'] ?? '' ) ) . '</td><td>'
                . self::cell( $period ) . '</td><td>' . self::cell( $entry['edition'] ?? '' ) . '</td><td>'
                . self::cell( $entry['chars'] ?? ( $entry['characters'] ?? '' ) ) . '</td><td>' . self::cell( $entry['origin'] ?? '' ) . '</td><td>'
                . self::cell( $entry['status'] ?? '' ) . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    private static function render_memory( array $record ): string {
        $memory = is_array( $record['memory'] ?? null ) ? $record['memory'] : [];
        if ( empty( $memory['enabled'] ) ) {
            return self::notice( __( 'Memory was disabled for this generation.', 'presshub-ai-editor' ) );
        }

        $entries = is_array( $memory['entries'] ?? null ) ? $memory['entries'] : [];
        $trimmed = is_array( $memory['trimmed'] ?? null ) ? $memory['trimmed'] : [];
        $html    = '';

        if ( empty( $entries ) ) {
            $html .= self::notice( __( 'Memory was enabled but no entries were included in this generation (memory was empty).', 'presshub-ai-editor' ) );
        } else {
            $html .= self::section_heading( sprintf( /* translators: %d: entries. */ __( 'Entries included (%d)', 'presshub-ai-editor' ), count( $entries ) ) )
                . self::render_memory_entries( $entries );
        }
        if ( ! empty( $trimmed ) ) {
            $html .= self::section_heading( sprintf( /* translators: %d: trimmed. */ __( 'Entries trimmed (%d)', 'presshub-ai-editor' ), count( $trimmed ) ) )
                . self::render_memory_entries( $trimmed );
        }

        $budget_rows = [];
        if ( is_array( $memory['budgets'] ?? null ) ) {
            foreach ( $memory['budgets'] as $key => $value ) {
                $budget_rows[ ucfirst( str_replace( '_', ' ', (string) $key ) ) ] = $value;
            }
        }
        foreach ( [ 'budget_chars', 'used_chars', 'total_chars' ] as $key ) {
            if ( isset( $memory[ $key ] ) && is_scalar( $memory[ $key ] ) ) {
                $budget_rows[ ucfirst( str_replace( '_', ' ', $key ) ) ] = $memory[ $key ];
            }
        }
        if ( ! empty( $budget_rows ) ) {
            $html .= self::section_heading( __( 'Budgets', 'presshub-ai-editor' ) ) . self::kv_table( $budget_rows );
        }
        return $html;
    }

    /**
     * Per-call TTS details (#140): one row per TTS API call, then the topic and
     * stitched summaries. Everything is escaped; the request body is shown as
     * escaped, pre-formatted JSON.
     */
    private static function render_tts_calls( array $record ): string {
        $calls   = is_array( $record['tts_calls'] ?? null ) ? $record['tts_calls'] : [];
        $entries = is_array( $calls['entries'] ?? null ) ? $calls['entries'] : [];
        if ( empty( $entries ) ) {
            return '';
        }

        $call_rows    = [];
        $summary_rows = [];
        foreach ( $entries as $entry ) {
            if ( ! is_array( $entry ) ) {
                continue;
            }
            if ( is_array( $entry['summary'] ?? null ) ) {
                $summary_rows[] = $entry;
            } else {
                $call_rows[] = $entry;
            }
        }

        $html = self::section_heading( sprintf( /* translators: %d: number of TTS calls */ __( 'TTS calls (%d)', 'presshub-ai-editor' ), count( $call_rows ) ) );
        if ( ! empty( $calls['truncated'] ) ) {
            $html .= self::notice( sprintf(
                /* translators: 1: stored entries, 2: dropped entries */
                __( 'This list was truncated: %1$d entries are stored and %2$d later entries were dropped.', 'presshub-ai-editor' ),
                count( $entries ),
                (int) ( $calls['dropped'] ?? 0 )
            ) );
        }

        $html .= '<table class="widefat striped presshub-inspector-tts-calls"><thead><tr>';
        foreach ( [
            __( '#', 'presshub-ai-editor' ),
            __( 'Phase', 'presshub-ai-editor' ),
            __( 'Model', 'presshub-ai-editor' ),
            __( 'Fallback model', 'presshub-ai-editor' ),
            __( 'Method', 'presshub-ai-editor' ),
            __( 'Voice / speakers', 'presshub-ai-editor' ),
            __( 'Text (chars, SHA-256)', 'presshub-ai-editor' ),
            __( 'HTTP', 'presshub-ai-editor' ),
            __( 'Error', 'presshub-ai-editor' ),
            __( 'Duration (ms)', 'presshub-ai-editor' ),
            __( 'Audio', 'presshub-ai-editor' ),
            __( 'Retry', 'presshub-ai-editor' ),
            __( 'Wait (ms)', 'presshub-ai-editor' ),
            __( 'Request', 'presshub-ai-editor' ),
        ] as $heading ) {
            $html .= '<th>' . esc_html( $heading ) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ( $call_rows as $entry ) {
            $voice = self::fmt_plain( $entry['voice'] ?? '' );
            if ( is_array( $entry['speakers'] ?? null ) ) {
                $parts = [];
                foreach ( $entry['speakers'] as $speaker ) {
                    if ( is_array( $speaker ) ) {
                        $parts[] = self::fmt_plain( $speaker['speaker'] ?? '' ) . ': ' . self::fmt_plain( $speaker['voice'] ?? '' );
                    }
                }
                $voice = implode( ', ', $parts );
            }
            $sha     = self::fmt_plain( $entry['text_sha256'] ?? '' );
            $text    = self::fmt_plain( $entry['text_chars'] ?? '' ) . ( '' !== $sha ? ' / ' . substr( $sha, 0, 12 ) : '' );
            $audio   = self::fmt_plain( $entry['audio_bytes'] ?? '' ) . ' B';
            if ( isset( $entry['audio_seconds'] ) && is_numeric( $entry['audio_seconds'] ) ) {
                $audio .= ' / ' . $entry['audio_seconds'] . ' s';
            }
            // Issue #153 — pacing/retry wait before the call, with the delay source.
            $wait = '';
            if ( ! empty( $entry['wait_ms'] ) ) {
                $wait = self::fmt_plain( $entry['wait_ms'] );
                if ( ! empty( $entry['wait_source'] ) ) {
                    $wait .= ' (' . self::fmt_plain( $entry['wait_source'] ) . ')';
                }
            }
            $request = '';
            if ( is_array( $entry['request'] ?? null ) ) {
                $json    = wp_json_encode( $entry['request'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
                $request = '<details><summary>' . esc_html__( 'Show', 'presshub-ai-editor' ) . '</summary><pre>' . esc_html( false === $json ? '' : $json ) . '</pre></details>';
            }
            $html .= '<tr><td>' . self::cell( $entry['seq'] ?? '' ) . '</td><td>' . self::cell( $entry['phase'] ?? '' ) . '</td><td>'
                . self::cell( $entry['model'] ?? '' ) . '</td><td>' . self::cell( $entry['fallback_model'] ?? '' ) . '</td><td>'
                . self::cell( self::tts_method_text( $entry ) ) . '</td><td>'
                . self::cell( $voice ) . '</td><td>' . self::cell( $text ) . '</td><td>' . self::cell( $entry['http_status'] ?? '' ) . '</td><td>'
                . self::cell( $entry['error'] ?? '' ) . '</td><td>' . self::cell( $entry['duration_ms'] ?? '' ) . '</td><td>'
                . self::cell( $audio ) . '</td><td>' . self::cell( $entry['retry_attempt'] ?? '' ) . '</td><td>' . self::cell( $wait ) . '</td><td>' . $request . '</td></tr>';
        }
        $html .= '</tbody></table>';

        if ( ! empty( $summary_rows ) ) {
            $html .= self::section_heading( __( 'Topic and stitched summaries', 'presshub-ai-editor' ) );
            $html .= '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Phase', 'presshub-ai-editor' ) . '</th><th>'
                . esc_html__( 'Metrics', 'presshub-ai-editor' ) . '</th></tr></thead><tbody>';
            foreach ( $summary_rows as $entry ) {
                $html .= '<tr><td>' . self::cell( $entry['phase'] ?? '' ) . '</td><td>' . self::cell( $entry['summary'] ) . '</td></tr>';
            }
            $html .= '</tbody></table>';
        }
        return $html;
    }

    private static function render_tts( array $record ): string {
        if ( ! in_array( $record['kind'], self::TTS_KINDS, true ) ) {
            return self::notice( __( 'TTS applies to podcast script, TikTok narration and TTS test records only.', 'presshub-ai-editor' ) );
        }
        $calls_html = self::render_tts_calls( $record );
        $used_rows  = self::tts_used_rows( $record );
        $used_html  = '' !== implode( '', array_map( 'strval', $used_rows ) ) ? self::kv_table( $used_rows ) : '';
        $tts        = $record['tts'] ?? null;
        // A failed synthesis stores only tts.models_used: no settings table to show.
        if ( ! is_array( $tts ) || empty( array_diff_key( $tts, [ 'models_used' => true ] ) ) ) {
            if ( '' !== $calls_html ) {
                return $used_html . $calls_html;
            }
            return self::notice( in_array( $record['kind'], [ 'tts_test', 'tiktok_narration', 'tiktok_short' ], true )
                ? __( 'No TTS calls were recorded.', 'presshub-ai-editor' )
                : __( 'No TTS configuration recorded: audio has not been synthesized from this script yet.', 'presshub-ai-editor' ) );
        }
        $voices = '';
        if ( is_array( $tts['voices'] ?? null ) ) {
            $parts = [];
            foreach ( $tts['voices'] as $role => $voice ) {
                if ( '' !== self::fmt_plain( $voice ) ) {
                    $parts[] = $role . ': ' . $voice;
                }
            }
            $voices = implode( ', ', $parts );
        }
        $settings_rows = [
            __( 'Engine', 'presshub-ai-editor' )        => $tts['engine'] ?? '',
            __( 'Configured model', 'presshub-ai-editor' ) => $tts['model'] ?? '',
            __( 'Payload mode', 'presshub-ai-editor' )  => $tts['payload_mode'] ?? '',
            __( 'Voices', 'presshub-ai-editor' )        => $voices,
            __( 'Hosts', 'presshub-ai-editor' )         => $tts['host_count'] ?? '',
            __( 'Style', 'presshub-ai-editor' )         => $tts['style'] ?? '',
            __( 'Speed', 'presshub-ai-editor' )         => $tts['speed'] ?? '',
            __( 'Pitch', 'presshub-ai-editor' )         => $tts['pitch'] ?? '',
            __( 'Turn pause (ms)', 'presshub-ai-editor' )  => $tts['turn_pause_ms'] ?? '',
            __( 'Topic pause (ms)', 'presshub-ai-editor' ) => $tts['topic_pause_ms'] ?? '',
            __( 'Split by topic', 'presshub-ai-editor' )   => $tts['split_by_topic'] ?? '',
            __( 'Topics', 'presshub-ai-editor' )        => $tts['topic_count'] ?? '',
            __( 'Turns', 'presshub-ai-editor' )         => $tts['turns_count'] ?? '',
            __( 'Script source', 'presshub-ai-editor' ) => $tts['script_source'] ?? '',
            __( 'Synthesized at', 'presshub-ai-editor' ) => $tts['synthesized_at'] ?? '',
        ];
        // The rows above already say which engine and voices spoke; the configured
        // model stays (it shows when a fallback took over).
        if ( '' !== $used_html ) {
            if ( isset( $used_rows[ __( 'TTS engine', 'presshub-ai-editor' ) ] ) ) {
                unset( $settings_rows[ __( 'Engine', 'presshub-ai-editor' ) ] );
            }
            if ( isset( $used_rows[ __( 'TTS voices', 'presshub-ai-editor' ) ] ) ) {
                unset( $settings_rows[ __( 'Voices', 'presshub-ai-editor' ) ] );
            }
            unset( $used_rows[ __( 'Configured TTS model', 'presshub-ai-editor' ) ] );
            $used_html = self::kv_table( $used_rows );
        }
        return $used_html . self::kv_table( $settings_rows ) . $calls_html;
    }

    // ---------------------------------------------------------------------
    // Inspector component (metabox + records page)
    // ---------------------------------------------------------------------

    private static function raw_url( int $record_id ): string {
        return add_query_arg(
            [
                'action'    => self::AJAX_RAW,
                'record_id' => $record_id,
                'nonce'     => wp_create_nonce( self::NONCE_ACTION ),
            ],
            admin_url( 'admin-ajax.php' )
        );
    }

    /**
     * Render the inspector shell for a list of light rows (newest first).
     * Tab content and large fields are loaded through AJAX.
     */
    public static function render_inspector( array $rows, int $selected_id = 0 ): string {
        if ( empty( $rows ) ) {
            return '<p class="presshub-inspector-empty">' . esc_html__( 'No generation record (generated before records were introduced)', 'presshub-ai-editor' ) . '</p>';
        }
        $selected = $rows[0];
        foreach ( $rows as $row ) {
            if ( (int) $row['id'] === $selected_id ) {
                $selected = $row;
                break;
            }
        }

        $html  = '<div class="presshub-inspector" data-record-id="' . esc_attr( (string) $selected['id'] ) . '">';
        $html .= '<p class="presshub-inspector-bar"><label>' . esc_html__( 'Record', 'presshub-ai-editor' ) . ' <select class="presshub-inspector-select">';
        foreach ( $rows as $row ) {
            $label = sprintf( '%s - %s - %s', $row['created_at'], self::kind_label( $row['kind'] ), $row['status'] );
            $html .= '<option value="' . esc_attr( (string) $row['id'] ) . '" data-kind="' . esc_attr( $row['kind'] ) . '" data-raw-url="'
                . esc_url( self::raw_url( (int) $row['id'] ) ) . '"' . ( (int) $row['id'] === (int) $selected['id'] ? ' selected="selected"' : '' )
                . '>' . esc_html( $label ) . '</option>';
        }
        $html .= '</select></label></p>';

        $tabs = [
            'overview'      => __( 'Overview', 'presshub-ai-editor' ),
            'system_prompt' => __( 'System prompt', 'presshub-ai-editor' ),
            'user_prompt'   => __( 'User prompt', 'presshub-ai-editor' ),
            'articles'      => __( 'Articles', 'presshub-ai-editor' ),
            'memory'        => __( 'Memory', 'presshub-ai-editor' ),
            'response_text' => __( 'Response', 'presshub-ai-editor' ),
            'tts'           => __( 'TTS', 'presshub-ai-editor' ),
            'raw'           => __( 'Raw JSON', 'presshub-ai-editor' ),
        ];
        $html .= '<div class="presshub-inspector-tabs" role="tablist">';
        foreach ( $tabs as $key => $label ) {
            $hidden = ( 'tts' === $key && ! in_array( $selected['kind'], self::TTS_KINDS, true ) ) ? ' hidden="hidden"' : '';
            $html  .= '<button type="button" class="button presshub-inspector-tab" role="tab" data-tab="' . esc_attr( $key ) . '"' . $hidden . '>' . esc_html( $label ) . '</button>';
        }
        $html .= '</div><div class="presshub-inspector-panel" role="tabpanel" aria-live="polite"></div></div>';
        return $html;
    }

    public function render_metabox( $post ): void {
        if ( ! self::can_view_any() ) {
            return;
        }
        // Authors only see the records they may open (their own interactive ones).
        $rows = array_values( array_filter(
            self::get_post_records( (int) $post->ID ),
            static function ( $row ) {
                return self::can_view_record( (int) $row['id'] );
            }
        ) );
        echo self::render_inspector( $rows ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in render_inspector().
    }

    // ---------------------------------------------------------------------
    // Briefing Admin: "Generation records" page
    // ---------------------------------------------------------------------

    public static function render_records_page(): void {
        if ( ! self::can_view() ) {
            wp_die( esc_html__( 'You do not have permission to view generation records.', 'presshub-ai-editor' ) );
        }
        echo self::build_records_page( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.EscapeOutput -- read-only filters, escaped in build_records_page().
    }

    public static function build_records_page( array $query ): string {
        $filters   = self::sanitize_filters( $query );
        $record_id = isset( $query['record_id'] ) ? max( 0, (int) $query['record_id'] ) : 0;
        $rows      = self::query_records( $filters );
        $base      = admin_url( 'admin.php' );

        $html  = '<div class="wrap presshub-generation-records"><h1>' . esc_html__( 'Generation records', 'presshub-ai-editor' ) . '</h1>';
        $html .= '<form method="get" action="' . esc_url( $base ) . '" class="presshub-records-filters">';
        $html .= '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '" />';
        $html .= '<label>' . esc_html__( 'From', 'presshub-ai-editor' ) . ' <input type="date" name="date_from" value="' . esc_attr( $filters['date_from'] ?? '' ) . '" /></label> ';
        $html .= '<label>' . esc_html__( 'To', 'presshub-ai-editor' ) . ' <input type="date" name="date_to" value="' . esc_attr( $filters['date_to'] ?? '' ) . '" /></label> ';
        $html .= '<label>' . esc_html__( 'Kind', 'presshub-ai-editor' ) . ' <select name="kind"><option value="">' . esc_html__( 'All', 'presshub-ai-editor' ) . '</option>';
        foreach ( PressHub_AI_Generation_Recorder::KINDS as $kind ) {
            $html .= '<option value="' . esc_attr( $kind ) . '"' . ( ( $filters['kind'] ?? '' ) === $kind ? ' selected="selected"' : '' ) . '>' . esc_html( self::kind_label( $kind ) ) . '</option>';
        }
        $html .= '</select></label> <label>' . esc_html__( 'Status', 'presshub-ai-editor' ) . ' <select name="status"><option value="">' . esc_html__( 'All', 'presshub-ai-editor' ) . '</option>';
        foreach ( [ 'success', 'error' ] as $status ) {
            $html .= '<option value="' . esc_attr( $status ) . '"' . ( ( $filters['status'] ?? '' ) === $status ? ' selected="selected"' : '' ) . '>' . esc_html( $status ) . '</option>';
        }
        $html .= '</select></label> ';
        if ( isset( $filters['prompt_version'] ) ) {
            $html .= '<input type="hidden" name="prompt_version" value="' . esc_attr( (string) $filters['prompt_version'] ) . '" />';
        }
        $html .= '<button type="submit" class="button">' . esc_html__( 'Filter', 'presshub-ai-editor' ) . '</button></form>';
        if ( isset( $filters['prompt_version'] ) && class_exists( 'PressHub_AI_Prompt_Versions' ) ) {
            $version = PressHub_AI_Prompt_Versions::get( (int) $filters['prompt_version'] );
            $clear   = add_query_arg( array_merge( array_diff_key( $filters, [ 'prompt_version' => 1 ] ), [ 'page' => self::PAGE_SLUG ] ), $base );
            $html   .= '<p class="presshub-records-prompt-filter">' . ( null === $version
                ? esc_html__( 'Showing generations that used a prompt version that no longer exists.', 'presshub-ai-editor' )
                /* translators: 1: prompt name, 2: version number */
                : esc_html( sprintf( __( 'Showing generations that used %1$s v%2$d.', 'presshub-ai-editor' ), PressHub_AI_Prompt_Versions::label( $version['prompt_key'] ), $version['version'] ) ) )
                . ' <a href="' . esc_url( $clear ) . '">' . esc_html__( 'Show all generations', 'presshub-ai-editor' ) . '</a></p>';
        }

        if ( $record_id > 0 ) {
            $selected = self::get_light_row( $record_id );
            $html    .= '<div class="presshub-records-detail"><h2>' . esc_html( sprintf( /* translators: %d: record ID */ __( 'Record #%d', 'presshub-ai-editor' ), $record_id ) ) . '</h2>';
            $html    .= null === $selected
                ? '<p>' . esc_html__( 'Generation record not found.', 'presshub-ai-editor' ) . '</p>'
                : ( self::can_view_record( $record_id ) ? self::render_inspector( [ $selected ], $record_id ) : '<p>' . esc_html__( 'You do not have permission to view this generation record.', 'presshub-ai-editor' ) . '</p>' );
            $html    .= '</div>';
        }

        if ( empty( $rows ) ) {
            $html .= '<p class="presshub-inspector-empty">' . esc_html__( 'No generation records match these filters.', 'presshub-ai-editor' ) . '</p>';
        } else {
            $html .= '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Date', 'presshub-ai-editor' ) . '</th><th>'
                . esc_html__( 'Kind', 'presshub-ai-editor' ) . '</th><th>' . esc_html__( 'Edition', 'presshub-ai-editor' ) . '</th><th>'
                . esc_html__( 'Status', 'presshub-ai-editor' ) . '</th><th>' . esc_html__( 'Post', 'presshub-ai-editor' ) . '</th><th>'
                . esc_html__( 'Model', 'presshub-ai-editor' ) . '</th><th>' . esc_html__( 'TTS model', 'presshub-ai-editor' ) . '</th><th>' . esc_html__( 'Prompt version', 'presshub-ai-editor' ) . '</th><th>'
                . esc_html__( 'Inspect', 'presshub-ai-editor' ) . '</th></tr></thead><tbody>';
            foreach ( $rows as $row ) {
                $open_url = add_query_arg( array_merge( $filters, [ 'page' => self::PAGE_SLUG, 'record_id' => $row['id'] ] ), $base );
                $html    .= '<tr><td>' . esc_html( '' !== $row['briefing_date'] ? $row['briefing_date'] : $row['created_at'] ) . '</td><td>'
                    . esc_html( self::kind_label( $row['kind'] ) ) . '</td><td>' . self::cell( $row['edition'] ) . '</td><td>'
                    . esc_html( $row['status'] ) . '</td><td>' . self::post_link_html( (int) $row['post_id'] ) . '</td><td>'
                    . self::cell( $row['model'] ) . '</td><td>' . self::cell( $row['tts_model'] ?? '' ) . '</td><td>' . self::prompt_versions_cell( [ 'prompt_versions' => $row['prompt_versions'] ?? [] ] ) . '</td><td><a href="' . esc_url( $open_url ) . '">'
                    . esc_html( sprintf( /* translators: %d: row. */ __( 'Open #%d', 'presshub-ai-editor' ), $row['id'] ) ) . '</a></td></tr>';
            }
            $html .= '</tbody></table>';
            if ( count( $rows ) >= self::LIST_LIMIT ) {
                $html .= '<p class="description">' . esc_html( sprintf( /* translators: %d: LIST LIMIT. */ __( 'Showing the newest %d records. Narrow the filters to see others.', 'presshub-ai-editor' ), self::LIST_LIMIT ) ) . '</p>';
            }
        }
        return $html . '</div>';
    }
}
