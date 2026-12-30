<?php
/**
 * PressHub_AI_Journalist_History — AI journalist team draft history,
 * comparison, restore, human-save detection, Team history box and cleanup
 * (#428 revision 4, #441 slice 3).
 *
 * The history table is independent of WordPress revisions and append-only:
 * old versions and contributions are never changed or deleted until the post
 * is deleted or the plugin is uninstalled. Run state and the current-version
 * pointer live in non-autoloaded presshub_ options keyed by output/work key.
 *
 * @package PressHub_AI_Editor
 * @since 2.126.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Journalist_History {

    const OUTPUT_TYPE = 'research_article';

    const DB_VERSION        = '1.0.0';
    const DB_VERSION_OPTION = 'presshub_ai_journalist_team_history_db_version';

    const RUN_PREFIX = 'presshub_ai_journalist_team_run_';
    const RUN_INDEX  = 'presshub_ai_journalist_team_run_index';
    const LOCK_PREFIX = 'presshub_ai_journalist_team_lock_';

    const META_STATE        = '_presshub_journalist_team_state';
    const META_VERSION_HASH = '_presshub_drafting_version_hash';
    const META_DATE         = '_presshub_research_article_date';
    const META_TOPIC_KEY    = '_presshub_research_article_topic_key';
    const META_STORY_KEY    = '_presshub_research_article_story_key';
    const META_SOURCES      = '_presshub_research_article_sources';
    const META_PATH         = '_presshub_research_article_path';
    const META_RECORDS      = '_presshub_generation_record_ids';

    const KINDS = [
        'work_request',
        'version',
        'contribution',
        'decision',
        'human_contribution',
        'approval_email',
        'approval_answer',
        'comment_report',
        'corrected_version',
        'qa_result',
        'system_fallback',
        'preview',
    ];

    const VERSION_KINDS = [ 'version', 'human_contribution', 'corrected_version', 'system_fallback', 'preview' ];

    const APPROVAL_STATES = [ 'awaiting_approval', 'comments_open', 'corrected_pending_gate', 'approved', 'expired', 'held_qa', 'published' ];

    const ACTIVE_MARKERS   = [ 'draft', 'fallback', 'awaiting_approval', 'comments_open', 'corrected_pending_gate' ];
    const TERMINAL_MARKERS = [ 'scheduled', 'held', 'published', 'finalised' ];

    const RESTORE_MARKERS = [ 'draft', 'awaiting_approval' ];

    const RESTORE_ACTION = 'presshub_ai_journalist_team_restore';
    const METABOX_ID     = 'presshub-journalist-team-history';
    const RETENTION_DAYS = 7;

    /** Metadata columns without the large `data` JSON blob (used for lightweight history timelines). */
    const LIGHT_COLUMNS = 'id, output_type, work_key, post_id, date, edition, topic_key, story_key, round, kind, version_no, approval_state, author_type, user_id, role, provider, model, prompt_version, generation_record_id, title, content, created_at';

    /** Nested internal writes (team or restore) the human-save detector must ignore. */
    private static int $internal_writes = 0;

    /** Prefixes for post meta that belongs to the team history. */
    const POST_META_KEYS = [
        '_presshub_journalist_team_state',
        '_presshub_journalist_team_last_failure',
        '_presshub_drafting_version_hash',
        '_presshub_research_article_date',
        '_presshub_research_article_topic_key',
        '_presshub_research_article_story_key',
        '_presshub_research_article_sources',
        '_presshub_research_article_path',
        '_presshub_research_article_fallback',
        '_presshub_research_article_fallback_reason',
        '_presshub_journalist_team_approval',
        '_presshub_research_principle_notes',
        '_presshub_research_principle_review',
    ];

    public static function now(): int {
        return time();
    }

    public static function table(): string {
        global $wpdb;
        return ( $wpdb->prefix ?? 'wp_' ) . 'presshub_journalist_team_history';
    }

    public static function register_hooks(): void {
        if ( ! function_exists( 'add_action' ) ) {
            return;
        }
        add_action( 'admin_init', [ __CLASS__, 'maybe_upgrade' ] );
        add_action( 'add_meta_boxes', [ __CLASS__, 'add_meta_box' ], 10, 2 );
        add_action( 'post_updated', [ __CLASS__, 'on_post_updated' ], 10, 3 );
        add_action( 'save_post', [ __CLASS__, 'on_save_post' ], 10, 3 );
        add_action( 'before_delete_post', [ __CLASS__, 'on_delete_post' ] );
        add_action( 'admin_post_' . self::RESTORE_ACTION, [ __CLASS__, 'handle_restore' ] );
        add_action( 'presshub_ai_prune_memory_entries', [ __CLASS__, 'prune' ], 20 );
    }

    /** Create or update the history table (dbDelta on real WordPress). */
    public static function create_table(): void {
        global $wpdb;
        $table = self::table();
        $charset_collate = ( isset( $wpdb ) && method_exists( $wpdb, 'get_charset_collate' ) ) ? $wpdb->get_charset_collate() : '';
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            output_type varchar(32) NOT NULL DEFAULT 'research_article',
            work_key varchar(191) NOT NULL DEFAULT '',
            post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            date varchar(10) NOT NULL DEFAULT '',
            edition varchar(32) NOT NULL DEFAULT '',
            topic_key varchar(100) NOT NULL DEFAULT '',
            story_key varchar(100) NOT NULL DEFAULT '',
            round int(10) unsigned NOT NULL DEFAULT 0,
            kind varchar(32) NOT NULL DEFAULT '',
            version_no int(10) unsigned NOT NULL DEFAULT 0,
            approval_state varchar(32) NOT NULL DEFAULT '',
            author_type varchar(16) NOT NULL DEFAULT '',
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            role varchar(64) NOT NULL DEFAULT '',
            provider varchar(64) NOT NULL DEFAULT '',
            model varchar(191) NOT NULL DEFAULT '',
            prompt_version varchar(255) NOT NULL DEFAULT '',
            generation_record_id bigint(20) unsigned NOT NULL DEFAULT 0,
            title text NOT NULL,
            content longtext NOT NULL,
            data longtext NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY post_id (post_id),
            KEY work_key (work_key),
            KEY date (date),
            KEY kind (kind),
            KEY version_no (version_no)
        ) {$charset_collate};";
        if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        if ( function_exists( 'dbDelta' ) ) {
            dbDelta( $sql );
        } elseif ( isset( $wpdb ) && method_exists( $wpdb, 'query' ) ) {
            $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- static DDL for the plugin's own table.
        }
        update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
    }

    public static function maybe_upgrade(): void {
        if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
            self::create_table();
        }
    }

    // ------------------------------------------------------------------
    // Append-only rows and run state.
    // ------------------------------------------------------------------

    /** Sanitize nested data; raw tokens and secrets never reach history. */
    private static function clean_data( $value ) {
        if ( is_object( $value ) ) {
            $value = get_object_vars( $value );
        }
        if ( ! is_array( $value ) ) {
            return is_scalar( $value ) || null === $value ? $value : '';
        }
        $out = [];
        foreach ( $value as $key => $item ) {
            if ( is_string( $key ) && preg_match( '/^(raw_token|token|secret|password|api_key|access_token|refresh_token|authorization|cookie)$/i', $key ) ) {
                continue;
            }
            $out[ $key ] = self::clean_data( $item );
        }
        return $out;
    }

    /** Work key of a post from its #411 markers. */
    public static function work_key_for_post( int $post_id ): string {
        $date = (string) get_post_meta( $post_id, self::META_DATE, true );
        $topic = sanitize_key( (string) get_post_meta( $post_id, self::META_TOPIC_KEY, true ) );
        if ( '' !== $date && '' !== $topic ) {
            return $date . ':' . $topic;
        }
        foreach ( self::work_keys_for_post( $post_id ) as $work_key ) {
            if ( 0 !== strpos( $work_key, 'preview:' ) ) {
                return $work_key;
            }
        }
        return 'post:' . $post_id;
    }

    public static function run_option( string $work_key ): string {
        return self::RUN_PREFIX . self::OUTPUT_TYPE . '_' . md5( $work_key );
    }

    public static function run_lock_option( string $work_key ): string {
        return self::LOCK_PREFIX . md5( $work_key );
    }

    /** Internal team/restore writes must not be detected as human edits. */
    public static function begin_internal_write(): void {
        self::$internal_writes++;
    }

    public static function end_internal_write(): void {
        self::$internal_writes = max( 0, self::$internal_writes - 1 );
    }

    public static function is_internal_write(): bool {
        return self::$internal_writes > 0;
    }

    public static function get_run_state( string $work_key ): ?array {
        $state = get_option( self::run_option( $work_key ), null );
        return is_array( $state ) ? $state : null;
    }

    public static function get_post_run_state( int $post_id ): ?array {
        if ( $post_id <= 0 ) {
            return null;
        }
        return self::get_run_state( self::work_key_for_post( $post_id ) );
    }

    public static function save_run_state( string $work_key, array $state ): void {
        if ( '' === $work_key ) {
            return;
        }
        $state['output_type'] = (string) ( $state['output_type'] ?? self::OUTPUT_TYPE );
        $state['work_key']    = $work_key;
        $now                  = self::now();
        if ( empty( $state['created_at'] ) ) {
            $state['created_at'] = $now;
        }
        if ( empty( $state['updated_at'] ) ) {
            $state['updated_at'] = $state['created_at'];
        }
        update_option( self::run_option( $work_key ), $state, false );
        $index = get_option( self::RUN_INDEX, [] );
        $index = is_array( $index ) ? $index : [];
        if ( ! in_array( $work_key, $index, true ) ) {
            $index[] = $work_key;
            update_option( self::RUN_INDEX, array_values( array_unique( $index ) ), false );
        }
    }

    private static function delete_run_state( string $work_key ): void {
        if ( '' === $work_key ) {
            return;
        }
        delete_option( self::run_option( $work_key ) );
        delete_option( self::run_lock_option( $work_key ) );
        $index = get_option( self::RUN_INDEX, [] );
        if ( is_array( $index ) ) {
            $index = array_values( array_filter( $index, static function ( $key ) use ( $work_key ) {
                return (string) $key !== $work_key;
            } ) );
            if ( empty( $index ) ) {
                delete_option( self::RUN_INDEX );
            } else {
                update_option( self::RUN_INDEX, $index, false );
            }
        }
    }

    private static function hydrate( array $row ): array {
        $json = (string) ( $row['data'] ?? '' );
        $data = json_decode( $json, true );
        $row['data']      = is_array( $data ) ? $data : [];
        $row['data_json'] = $json;
        foreach ( [ 'id', 'post_id', 'round', 'version_no', 'user_id', 'generation_record_id' ] as $int_key ) {
            if ( isset( $row[ $int_key ] ) ) {
                $row[ $int_key ] = (int) $row[ $int_key ];
            }
        }
        return $row;
    }

    /**
     * Append one history row. Never updates an existing row.
     *
     * @return array|WP_Error Hydrated row.
     */
    public static function record( array $args ) {
        global $wpdb;
        $kind = sanitize_key( (string) ( $args['kind'] ?? '' ) );
        if ( ! in_array( $kind, self::KINDS, true ) ) {
            return new WP_Error( 'history_invalid_kind', __( 'Unknown history row kind.', 'presshub-ai-editor' ) );
        }
        $post_id    = max( 0, (int) ( $args['post_id'] ?? 0 ) );
        $date       = (string) ( $args['date'] ?? '' );
        $topic_key  = sanitize_key( (string) ( $args['topic_key'] ?? '' ) );
        $story_key  = sanitize_key( (string) ( $args['story_key'] ?? '' ) );
        if ( $post_id > 0 ) {
            if ( '' === $date ) {
                $date = (string) get_post_meta( $post_id, self::META_DATE, true );
            }
            if ( '' === $topic_key ) {
                $topic_key = sanitize_key( (string) get_post_meta( $post_id, self::META_TOPIC_KEY, true ) );
            }
            if ( '' === $story_key ) {
                $story_key = sanitize_key( (string) get_post_meta( $post_id, self::META_STORY_KEY, true ) );
            }
        }
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = '';
        }
        $work_key = sanitize_text_field( (string) ( $args['work_key'] ?? '' ) );
        if ( '' === $work_key ) {
            $work_key = ( '' !== $date && '' !== $topic_key ) ? $date . ':' . $topic_key : 'post:' . $post_id;
        }
        $version_no = (int) ( $args['version_no'] ?? 0 );
        if ( in_array( $kind, self::VERSION_KINDS, true ) && empty( $args['no_version'] ) && $version_no <= 0 ) {
            $version_no = $post_id > 0 ? self::next_version_no( $post_id ) : 1;
        }
        if ( ! empty( $args['no_version'] ) ) {
            $version_no = 0;
        }
        $approval_state = sanitize_key( (string) ( $args['approval_state'] ?? '' ) );
        if ( ! in_array( $approval_state, self::APPROVAL_STATES, true ) ) {
            $approval_state = '';
        }
        $author_type = sanitize_key( (string) ( $args['author_type'] ?? '' ) );
        if ( ! in_array( $author_type, [ 'ai_role', 'human', 'system' ], true ) ) {
            $author_type = '';
        }
        $created_at = (string) ( $args['created_at'] ?? '' );
        if ( '' === $created_at || false === strtotime( $created_at ) ) {
            $created_at = gmdate( 'Y-m-d H:i:s', self::now() );
        } else {
            $created_at = gmdate( 'Y-m-d H:i:s', strtotime( $created_at ) );
        }
        $data = self::clean_data( $args['data'] ?? [] );
        $row  = [
            'output_type'          => sanitize_key( (string) ( $args['output_type'] ?? self::OUTPUT_TYPE ) ) ?: self::OUTPUT_TYPE,
            'work_key'             => $work_key,
            'post_id'              => $post_id,
            'date'                 => $date,
            'edition'              => sanitize_key( (string) ( $args['edition'] ?? '' ) ),
            'topic_key'            => $topic_key,
            'story_key'            => $story_key,
            'round'                => max( 0, (int) ( $args['round'] ?? 0 ) ),
            'kind'                 => $kind,
            'version_no'           => max( 0, $version_no ),
            'approval_state'       => $approval_state,
            'author_type'          => $author_type,
            'user_id'              => max( 0, (int) ( $args['user_id'] ?? 0 ) ),
            'role'                 => sanitize_key( (string) ( $args['role'] ?? '' ) ),
            'provider'             => sanitize_key( (string) ( $args['provider'] ?? '' ) ),
            'model'                => sanitize_text_field( (string) ( $args['model'] ?? '' ) ),
            'prompt_version'       => sanitize_text_field( (string) ( $args['prompt_version'] ?? '' ) ),
            'generation_record_id' => max( 0, (int) ( $args['generation_record_id'] ?? 0 ) ),
            'title'                => sanitize_text_field( (string) ( $args['title'] ?? '' ) ),
            'content'              => wp_kses_post( (string) ( $args['content'] ?? '' ) ),
            'data'                 => (string) wp_json_encode( is_array( $data ) ? $data : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
            'created_at'           => $created_at,
        ];
        $formats = [ '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' ];
        $ok = $wpdb->insert( self::table(), $row, $formats );
        if ( false === $ok ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( 'Journalist team history insert failed', [ 'post_id' => $post_id, 'kind' => $kind ] );
            }
            return new WP_Error( 'history_insert_failed', __( 'The team history row could not be saved.', 'presshub-ai-editor' ) );
        }
        $id = (int) $wpdb->insert_id;
        $stored = self::get( $id );
        if ( null === $stored ) {
            $row['id'] = $id;
            return self::hydrate( $row );
        }
        return $stored;
    }

    public static function get( int $id ): ?array {
        global $wpdb;
        if ( $id <= 0 ) {
            return null;
        }
        $table = self::table();
        $sql   = $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the plugin prefix.
        $rows  = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL prepared above.
        return ! empty( $rows[0] ) && is_array( $rows[0] ) ? self::hydrate( $rows[0] ) : null;
    }

    /** All history rows for a post, oldest first. */
    public static function history( int $post_id ): array {
        global $wpdb;
        if ( $post_id <= 0 ) {
            return [];
        }
        $table = self::table();
        $sql   = $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d ORDER BY id ASC", $post_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the plugin prefix.
        $rows  = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL prepared above.
        $out   = [];
        foreach ( (array) $rows as $row ) {
            if ( is_array( $row ) ) {
                $out[] = self::hydrate( $row );
            }
        }
        return $out;
    }

    /** Newest single history row of one kind for a post, or null. */
    public static function latest_by_kind( int $post_id, string $kind ): ?array {
        global $wpdb;
        $kind = sanitize_key( $kind );
        if ( $post_id <= 0 || ! in_array( $kind, self::KINDS, true ) ) {
            return null;
        }
        $table = self::table();
        $sql   = $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d AND kind = %s ORDER BY id DESC LIMIT 1", $post_id, $kind ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the plugin prefix.
        $rows  = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL prepared above.
        return ! empty( $rows[0] ) && is_array( $rows[0] ) ? self::hydrate( $rows[0] ) : null;
    }

    /** History rows matching specific kinds for a post, oldest first. */
    public static function rows_by_kinds( int $post_id, array $kinds ): array {
        global $wpdb;
        if ( $post_id <= 0 ) {
            return [];
        }
        $clean = [];
        foreach ( $kinds as $k ) {
            $k = sanitize_key( (string) $k );
            if ( in_array( $k, self::KINDS, true ) ) {
                $clean[] = $k;
            }
        }
        $clean = array_values( array_unique( $clean ) );
        if ( empty( $clean ) ) {
            return [];
        }
        $table        = self::table();
        $placeholders = implode( ', ', array_fill( 0, count( $clean ), '%s' ) );
        $sql          = $wpdb->prepare(
            "SELECT * FROM {$table} WHERE post_id = %d AND kind IN ({$placeholders}) ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name and placeholders built from validated constants.
            ...array_merge( [ $post_id ], $clean )
        );
        $rows         = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL prepared above.
        $out          = [];
        foreach ( (array) $rows as $row ) {
            if ( is_array( $row ) ) {
                $out[] = self::hydrate( $row );
            }
        }
        return $out;
    }

    /**
     * All history rows for a post in chronological order without loading the
     * oversized `data` JSON blob of `work_request` rows (prevents OOM on posts
     * that accumulated many evidence snapshots).
     */
    public static function history_light( int $post_id ): array {
        global $wpdb;
        if ( $post_id <= 0 ) {
            return [];
        }
        $table  = self::table();
        $sql1   = $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d AND kind != %s ORDER BY id ASC", $post_id, 'work_request' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the plugin prefix.
        $sql2   = $wpdb->prepare( 'SELECT ' . self::LIGHT_COLUMNS . " FROM {$table} WHERE post_id = %d AND kind = %s ORDER BY id ASC", $post_id, 'work_request' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- static column list and table name.
        $other  = (array) $wpdb->get_results( $sql1, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL prepared above.
        $wreqs  = (array) $wpdb->get_results( $sql2, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL prepared above.
        $merged = [];
        foreach ( $other as $row ) {
            if ( is_array( $row ) ) {
                $merged[] = self::hydrate( $row );
            }
        }
        foreach ( $wreqs as $row ) {
            if ( is_array( $row ) ) {
                $row['data'] = '';
                $merged[]    = self::hydrate( $row );
            }
        }
        usort( $merged, static function ( $a, $b ) {
            return (int) ( $a['id'] ?? 0 ) <=> (int) ( $b['id'] ?? 0 );
        } );
        return $merged;
    }

    /**
     * Count non-work_request history rows for a post (optionally limited to kinds).
     */
    public static function count_history_light( int $post_id, array $kinds = [] ): int {
        global $wpdb;
        if ( $post_id <= 0 ) {
            return 0;
        }
        $table = self::table();
        $where = "post_id = %d AND kind != 'work_request'";
        $args  = [ $post_id ];
        $clean = self::clean_kinds( $kinds );
        if ( $clean ) {
            $where .= ' AND kind IN (' . implode( ', ', array_fill( 0, count( $clean ), '%s' ) ) . ')';
            $args   = array_merge( $args, $clean );
        }
        $sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", ...$args ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table name from plugin prefix, placeholders prepared.
        return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL prepared above.
    }

    /**
     * One bounded page of light history rows (no work_request blobs, no unbounded SELECT *).
     * Rows carry no `data` JSON; callers that need data for a visible row read it with get().
     *
     * @return array<int,array>
     */
    public static function history_light_page( int $post_id, int $limit = 50, int $offset = 0, array $kinds = [] ): array {
        global $wpdb;
        if ( $post_id <= 0 ) {
            return [];
        }
        $limit  = max( 1, min( 200, $limit ) );
        $offset = max( 0, $offset );
        $table  = self::table();
        $where  = "post_id = %d AND kind != 'work_request'";
        $args   = [ $post_id ];
        $clean  = self::clean_kinds( $kinds );
        if ( $clean ) {
            $where .= ' AND kind IN (' . implode( ', ', array_fill( 0, count( $clean ), '%s' ) ) . ')';
            $args   = array_merge( $args, $clean );
        }
        $sql = $wpdb->prepare(
            'SELECT ' . self::LIGHT_COLUMNS . " FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- static column list and table name; placeholders prepared.
            ...array_merge( $args, [ $limit, $offset ] )
        );
        $rows = (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL prepared above.
        $out  = [];
        foreach ( $rows as $row ) {
            if ( is_array( $row ) ) {
                $row['data'] = '';
                $out[]       = self::hydrate( $row );
            }
        }
        return $out;
    }

    /**
     * Version metadata for the revisions list (no content/data blobs); fetch the
     * full row only for the selected comparison/preview.
     *
     * @return array<int,array>
     */
    public static function version_meta_light( int $post_id ): array {
        global $wpdb;
        if ( $post_id <= 0 ) {
            return [];
        }
        $table = self::table();
        $kinds = self::VERSION_KINDS;
        $in    = implode( ', ', array_fill( 0, count( $kinds ), '%s' ) );
        $sql   = $wpdb->prepare(
            "SELECT id, post_id, round, version_no, kind, approval_state, author_type, user_id, role, title, created_at FROM {$table} WHERE post_id = %d AND kind IN ({$in}) ORDER BY version_no ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table name from plugin prefix, placeholders prepared.
            ...array_merge( [ $post_id ], $kinds )
        );
        $rows = (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL prepared above.
        $out  = [];
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            if ( 'preview' === (string) ( $row['kind'] ?? '' ) || (int) ( $row['version_no'] ?? 0 ) <= 0 ) {
                continue;
            }
            $row['data'] = '';
            $out[]       = self::hydrate( $row );
        }
        return $out;
    }

    /** Clean a list of history kinds against the declared KINDS list. */
    private static function clean_kinds( array $kinds ): array {
        $clean = [];
        foreach ( $kinds as $kind ) {
            $kind = sanitize_key( (string) $kind );
            if ( '' !== $kind && in_array( $kind, self::KINDS, true ) ) {
                $clean[] = $kind;
            }
        }
        return array_values( array_unique( $clean ) );
    }

    /** Distinct non-empty work keys recorded for a post (lightweight column query). */
    private static function work_keys_for_post( int $post_id ): array {
        global $wpdb;
        if ( $post_id <= 0 ) {
            return [];
        }
        $table = self::table();
        $sql   = $wpdb->prepare( "SELECT work_key FROM {$table} WHERE post_id = %d ORDER BY id ASC", $post_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the plugin prefix.
        $rows  = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL prepared above.
        $keys  = [];
        foreach ( (array) $rows as $row ) {
            $wk = is_array( $row ) ? (string) ( $row['work_key'] ?? '' ) : '';
            if ( '' !== $wk ) {
                $keys[] = $wk;
            }
        }
        return array_values( array_unique( $keys ) );
    }

    /** Saved draft versions of a post (AI, human, corrected, fallback), oldest first. */
    public static function versions( int $post_id ): array {
        $kinds = array_values( array_diff( self::VERSION_KINDS, [ 'preview' ] ) );
        $out   = [];
        foreach ( self::rows_by_kinds( $post_id, $kinds ) as $row ) {
            if ( (int) ( $row['version_no'] ?? 0 ) > 0 ) {
                $out[] = $row;
            }
        }
        usort( $out, static function ( $a, $b ) {
            return (int) $a['version_no'] <=> (int) $b['version_no'];
        } );
        return $out;
    }

    private static function next_version_no( int $post_id ): int {
        $max = 0;
        foreach ( self::versions( $post_id ) as $row ) {
            $max = max( $max, (int) ( $row['version_no'] ?? 0 ) );
        }
        return $max + 1;
    }

    public static function current_version_id( int $post_id ): int {
        $state = self::get_post_run_state( $post_id );
        return is_array( $state ) ? max( 0, (int) ( $state['current_version_id'] ?? 0 ) ) : 0;
    }

    public static function current_version( int $post_id ): ?array {
        $id = self::current_version_id( $post_id );
        if ( $id > 0 ) {
            $row = self::get( $id );
            if ( $row && (int) $row['post_id'] === $post_id && in_array( (string) $row['kind'], self::VERSION_KINDS, true ) && 'preview' !== $row['kind'] && (int) ( $row['version_no'] ?? 0 ) > 0 ) {
                return $row;
            }
        }
        $versions = self::versions( $post_id );
        return $versions ? end( $versions ) : null;
    }

    private static function move_pointer( int $post_id, array $version_row, array $extra = [] ): void {
        if ( $post_id <= 0 ) {
            return;
        }
        $work_key = (string) ( $version_row['work_key'] ?? '' );
        if ( '' === $work_key ) {
            $work_key = self::work_key_for_post( $post_id );
        }
        $state = self::get_run_state( $work_key );
        if ( ! is_array( $state ) ) {
            $state = [
                'output_type' => self::OUTPUT_TYPE,
                'work_key'    => $work_key,
                'date'        => (string) ( $version_row['date'] ?? '' ),
                'post_id'     => $post_id,
                'stage'       => 'draft',
                'round'       => 0,
                'drafting_round' => 0,
                'comment_round'  => 0,
                'call_count'     => 0,
                'active_seconds' => 0,
                'questions_made' => 0,
                'waiting_question_id' => 0,
                'approval_round' => 0,
                'approval_state' => '',
                'error'       => '',
                'created_at'  => self::now(),
            ];
        }
        $state['post_id']            = $post_id;
        $state['current_version_id'] = (int) $version_row['id'];
        $state['work_key']           = $work_key;
        $state['updated_at']         = self::now();
        foreach ( $extra as $k => $v ) {
            $state[ $k ] = $v;
        }
        self::save_run_state( $work_key, $state );
    }

    /** Record a new numbered version row and move the current-version pointer. */
    public static function record_version( array $args ) {
        $post_id = max( 0, (int) ( $args['post_id'] ?? 0 ) );
        $kind    = sanitize_key( (string) ( $args['kind'] ?? 'version' ) );
        if ( ! in_array( $kind, self::VERSION_KINDS, true ) ) {
            return new WP_Error( 'history_invalid_version_kind', __( 'Unknown history version kind.', 'presshub-ai-editor' ) );
        }
        if ( 'preview' === $kind || $post_id <= 0 ) {
            $kind = 'preview';
            $args['post_id'] = 0;
            $args['kind'] = 'preview';
            $row = self::record( $args );
            return $row;
        }
        $args['kind'] = $kind;
        $row = self::record( $args );
        if ( is_wp_error( $row ) ) {
            return $row;
        }
        update_post_meta( $post_id, self::META_VERSION_HASH, md5( (string) $row['content'] ) );
        $extra = [];
        if ( isset( $args['approval_state'] ) ) {
            $extra['approval_state'] = (string) $row['approval_state'];
        }
        if ( '' !== (string) $row['round'] ) {
            $extra['round'] = (int) $row['round'];
        }
        self::move_pointer( $post_id, $row, $extra );
        return $row;
    }

    public static function record_work_request( int $post_id, array $request, array $pack = [] ) {
        $data = [
            'date'                 => (string) ( $request['date'] ?? get_post_meta( $post_id, self::META_DATE, true ) ),
            'topic_key'            => (string) ( $request['topic_key'] ?? get_post_meta( $post_id, self::META_TOPIC_KEY, true ) ),
            'story_key'            => (string) ( $request['story_key'] ?? get_post_meta( $post_id, self::META_STORY_KEY, true ) ),
            'output_type'          => (string) ( $request['output_type'] ?? self::OUTPUT_TYPE ),
            'story_summary'        => (string) ( $request['story_summary'] ?? '' ),
            'key_names'            => is_array( $request['key_names'] ?? null ) ? $request['key_names'] : [],
            'matched_entities'     => is_array( $request['matched_entities'] ?? null ) ? $request['matched_entities'] : [],
            'brief'                => (array) ( $request['brief'] ?? [] ),
            'limits'               => (array) ( $request['limits'] ?? [] ),
            'settings'             => (array) ( $request['settings'] ?? [] ),
            'mode'                 => (string) ( $request['mode'] ?? 'team' ),
            'approver'             => max( 0, (int) ( $request['approver'] ?? 0 ) ),
            'evidence_pack'        => [
                'notes'            => (string) ( $pack['notes'] ?? ( $request['evidence_pack']['notes'] ?? '' ) ),
                'sources'          => (array) ( $pack['sources'] ?? ( $request['evidence_pack']['sources'] ?? [] ) ),
                'verified_sources' => (array) ( $pack['verified_sources'] ?? ( $request['verified_sources'] ?? [] ) ),
                'cuts'             => (array) ( $pack['cuts'] ?? [] ),
                'memory'           => (array) ( $pack['memory'] ?? [] ),
                'dropped'          => (array) ( $pack['dropped'] ?? [] ),
                'quotes_dropped'   => (int) ( $pack['quotes_dropped'] ?? 0 ),
                'source_stats'     => (array) ( $pack['source_stats'] ?? [] ),
                'cut_metric'       => (array) ( $pack['cut_metric'] ?? [] ),
            ],
        ];
        return self::record( [
            'post_id'     => $post_id,
            'kind'        => 'work_request',
            'title'       => 'Work request',
            'content'     => '',
            'data'        => $data,
            'author_type' => 'system',
            'role'        => 'team',
        ] );
    }

    /**
     * Latest stored evidence pack from the post's work_request history rows.
     * Used by QA and approval to render the full Source Mix (#554 slice 5).
     */
    public static function latest_evidence_pack( int $post_id ): array {
        $row = self::latest_by_kind( $post_id, 'work_request' );
        if ( ! is_array( $row ) ) {
            return [];
        }
        $data = is_array( $row['data'] ?? null ) ? $row['data'] : [];
        return ( ! empty( $data['evidence_pack'] ) && is_array( $data['evidence_pack'] ) ) ? $data['evidence_pack'] : [];
    }

    public static function record_contribution( array $args ) {
        $args['kind'] = 'contribution';
        return self::record( $args );
    }

    /**
     * Record a human question answer/decline/open timeout as a human
     * contribution without creating a content version or moving the pointer.
     */
    public static function record_question_contribution( int $post_id, array $contribution ) {
        $type = sanitize_key( (string) ( $contribution['type'] ?? 'question_answer' ) );
        $answer = (string) ( $contribution['answer'] ?? '' );
        $reason = (string) ( $contribution['decline_reason'] ?? '' );
        $title = 'question_declined' === $type || 'late_question_declined' === $type
            ? __( 'Question decline', 'presshub-ai-editor' )
            : ( ! empty( $contribution['late'] ) ? __( 'Late question answer', 'presshub-ai-editor' ) : __( 'Question answer', 'presshub-ai-editor' ) );
        return self::record( [
            'post_id'     => $post_id,
            'kind'        => 'human_contribution',
            'version_no'  => 0,
            'no_version'  => true,
            'author_type' => 'human',
            'user_id'     => max( 0, (int) ( $contribution['user_id'] ?? 0 ) ),
            'role'        => 'human_editor',
            'title'       => $title,
            'content'     => '' !== $answer ? $answer : $reason,
            'data'        => [ 'action' => 'question_' . $type, 'contribution' => $contribution ],
        ] );
    }

    public static function record_decision( array $args ) {
        $args['kind'] = 'decision';
        return self::record( $args );
    }

    /** Approval record placeholder; raw tokens are stripped by clean_data(). */
    public static function record_approval( int $post_id, string $kind, array $args = [] ) {
        $kind = sanitize_key( $kind );
        if ( ! in_array( $kind, [ 'approval_email', 'approval_answer' ], true ) ) {
            return new WP_Error( 'history_invalid_approval_kind', __( 'Unknown approval record kind.', 'presshub-ai-editor' ) );
        }
        $data = is_array( $args['data'] ?? null ) ? $args['data'] : [];
        foreach ( [ 'approval_editor', 'wait_deadline', 'comments', 'answer', 'token_hash', 'round', 'recipient' ] as $key ) {
            if ( isset( $args[ $key ] ) && ! isset( $data[ $key ] ) ) {
                $data[ $key ] = $args[ $key ];
            }
        }
        $row = [
            'post_id'        => $post_id,
            'kind'           => $kind,
            'round'          => max( 0, (int) ( $args['round'] ?? 0 ) ),
            'approval_state' => sanitize_key( (string) ( $args['approval_state'] ?? '' ) ),
            'author_type'    => 'approval_answer' === $kind ? 'human' : 'system',
            'user_id'        => max( 0, (int) ( $args['user_id'] ?? 0 ) ),
            'role'           => 'approval_editor',
            'title'          => sanitize_text_field( (string) ( $args['title'] ?? 'Approval' ) ),
            'content'        => (string) ( $args['content'] ?? ( $args['comments'] ?? '' ) ),
            'data'           => $data,
            'created_at'     => $args['created_at'] ?? '',
        ];
        return self::record( $row );
    }

    /** Store a QA result against the current version and content hash. */
    public static function record_qa_result( int $post_id, array $qa = [] ) {
        $current = self::current_version( $post_id );
        $hash    = $current ? md5( (string) $current['content'] ) : md5( (string) ( get_post( $post_id )->post_content ?? '' ) );
        $passed  = array_key_exists( 'passed', $qa ) ? (bool) $qa['passed'] : ( 'pass' === (string) ( $qa['verdict'] ?? '' ) );
        $data    = array_merge( $qa, [
            'passed'       => $passed,
            'verdict'      => (string) ( $qa['verdict'] ?? ( $passed ? 'pass' : 'hold' ) ),
            'feedback'     => (string) ( $qa['feedback'] ?? '' ),
            'findings'     => (array) ( $qa['findings'] ?? [] ),
            'version_id'   => $current ? (int) $current['id'] : 0,
            'version_no'   => $current ? (int) $current['version_no'] : 0,
            'version_hash' => $hash,
        ] );
        return self::record( [
            'post_id'        => $post_id,
            'kind'           => 'qa_result',
            'approval_state' => $passed ? '' : 'held_qa',
            'author_type'    => 'system',
            'role'           => 'qa',
            'title'          => 'QA result',
            'content'        => (string) ( $qa['feedback'] ?? '' ),
            'data'           => $data,
        ] );
    }

    /** Store a preview history row (post_id 0); pruned after 7 days. */
    public static function record_preview( array $output, int $user_id = 0, array $args = [] ) {
        $draft = is_array( $output['draft'] ?? null ) ? $output['draft'] : [];
        $title = sanitize_text_field( (string) ( $draft['headline'] ?? ( $output['title'] ?? 'Preview' ) ) );
        $content = (string) ( $draft['full_html'] ?? ( $draft['body'] ?? '' ) );
        $date = (string) ( $args['date'] ?? '' );
        $topic = sanitize_key( (string) ( $args['topic_key'] ?? '' ) );
        $work_key = sanitize_text_field( (string) ( $args['work_key'] ?? '' ) );
        if ( '' === $work_key ) {
            $work_key = 'preview:' . gmdate( 'YmdHis' ) . ':' . substr( md5( wp_json_encode( $output ) . '|' . microtime( true ) ), 0, 8 );
        }
        $row = self::record( [
            'post_id'     => 0,
            'work_key'    => $work_key,
            'date'        => $date,
            'topic_key'   => $topic,
            'kind'        => 'preview',
            'version_no'  => 1,
            'author_type' => 'ai_role',
            'user_id'     => max( 0, $user_id ),
            'role'        => 'team',
            'title'       => $title,
            'content'     => $content,
            'data'        => [
                'status'                => (string) ( $output['status'] ?? '' ),
                'reason'                => (string) ( $output['reason'] ?? '' ),
                'calls'                 => (int) ( $output['calls'] ?? 0 ),
                'generation_record_ids' => array_map( 'intval', (array) ( $output['generation_record_ids'] ?? [] ) ),
                'cuts'                  => (array) ( $output['cuts'] ?? [] ),
                'checks'                => (array) ( $output['checks'] ?? [] ),
            ],
        ] );
        if ( ! is_wp_error( $row ) ) {
            self::save_run_state( $work_key, [
                'output_type' => self::OUTPUT_TYPE,
                'work_key'    => $work_key,
                'date'        => $date,
                'post_id'     => 0,
                'current_version_id' => 0,
                'stage'       => 'preview',
                'created_at'  => self::now(),
                'updated_at'  => self::now(),
            ] );
        }
        return $row;
    }

    // ------------------------------------------------------------------
    // Compare and restore.
    // ------------------------------------------------------------------

    private static function find_version( int $post_id, $ref ): ?array {
        if ( 'current' === $ref ) {
            return self::current_version( $post_id );
        }
        if ( is_string( $ref ) && preg_match( '/^v(\d+)$/i', $ref, $m ) ) {
            $version_no = (int) $m[1];
            foreach ( self::versions( $post_id ) as $row ) {
                if ( (int) $row['version_no'] === $version_no ) {
                    return $row;
                }
            }
            return null;
        }
        if ( is_int( $ref ) || ( is_string( $ref ) && ctype_digit( $ref ) ) ) {
            $value = (int) $ref;
            $row   = self::get( $value );
            if ( $row && (int) $row['post_id'] === $post_id && in_array( (string) $row['kind'], self::VERSION_KINDS, true ) && 'preview' !== $row['kind'] && (int) ( $row['version_no'] ?? 0 ) > 0 ) {
                return $row;
            }
            foreach ( self::versions( $post_id ) as $candidate ) {
                if ( (int) $candidate['version_no'] === $value ) {
                    return $candidate;
                }
            }
        }
        return null;
    }

    private static function text_for_compare( array $row ): string {
        $content = (string) ( $row['content'] ?? '' );
        $text    = preg_replace( '/<\/(p|h[1-6]|li|blockquote|div|tr)>/i', "\n\n", $content );
        $text    = preg_replace( '/<br\s*\/?>/i', "\n", (string) $text );
        $text    = wp_strip_all_tags( (string) $text );
        $text    = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $title   = (string) ( $row['title'] ?? '' );
        return trim( $title . ( '' !== $title && '' !== trim( $text ) ? "\n\n" : '' ) . trim( $text ) );
    }

    private static function version_meta( array $row, $requested = null ): array {
        $meta = [
            'id'                   => (int) $row['id'],
            'version_no'           => (int) $row['version_no'],
            'kind'                 => (string) $row['kind'],
            'title'                => (string) $row['title'],
            'role'                 => (string) $row['role'],
            'provider'             => (string) $row['provider'],
            'model'                => (string) $row['model'],
            'prompt_version'       => (string) $row['prompt_version'],
            'generation_record_id' => (int) $row['generation_record_id'],
            'created_at'           => (string) $row['created_at'],
        ];
        if ( 'current' === $requested ) {
            $meta['which'] = 'current';
        }
        return $meta;
    }

    /** Word-by-word comparison of any two versions (or a version and current). */
    public static function compare( int $post_id, $from, $to = 'current' ) {
        $old = self::find_version( $post_id, $from );
        $new = self::find_version( $post_id, $to );
        if ( ! $old || ! $new ) {
            return new WP_Error( 'history_version_missing', __( 'One of the versions to compare could not be found.', 'presshub-ai-editor' ) );
        }
        $old_text = self::text_for_compare( $old );
        $new_text = self::text_for_compare( $new );
        $diff_ops = class_exists( 'PressHub_AI_Prompt_Versions' )
            ? PressHub_AI_Prompt_Versions::diff_ops( $old_text, $new_text )
            : [ [ '=', $old_text ] ];
        $html = '';
        foreach ( $diff_ops as $op ) {
            $escaped = esc_html( (string) $op[1] );
            if ( '-' === $op[0] ) {
                $html .= '<del class="presshub-pv-del">' . $escaped . '</del>';
            } elseif ( '+' === $op[0] ) {
                $html .= '<ins class="presshub-pv-ins">' . $escaped . '</ins>';
            } else {
                $html .= $escaped;
            }
        }
        $html = '<div class="presshub-pv-diff">' . $html . '</div>';
        $stats = [ 'added' => 0, 'removed' => 0 ];
        foreach ( $diff_ops as $op ) {
            if ( '=' === $op[0] ) {
                continue;
            }
            $words = preg_split( '/\s+/u', trim( (string) $op[1] ), -1, PREG_SPLIT_NO_EMPTY );
            $stats[ '+' === $op[0] ? 'added' : 'removed' ] += is_array( $words ) ? count( $words ) : 0;
        }
        return [
            'from'  => self::version_meta( $old, $from ),
            'to'    => self::version_meta( $new, $to ),
            'html'  => $html,
            'stats' => $stats,
            'ops'   => $diff_ops,
        ];
    }

    private static function latest_qa_result( int $post_id ): ?array {
        return self::latest_by_kind( $post_id, 'qa_result' );
    }

    private static function has_current_gate( int $post_id ): bool {
        $current = self::current_version( $post_id );
        if ( ! $current ) {
            return false;
        }
        $hash = md5( (string) $current['content'] );
        $meta_hash = (string) get_post_meta( $post_id, self::META_VERSION_HASH, true );
        if ( '' !== $meta_hash && $meta_hash !== $hash ) {
            return false;
        }
        $qa = self::latest_qa_result( $post_id );
        if ( ! $qa || empty( $qa['data']['passed'] ) ) {
            return false;
        }
        return (string) ( $qa['data']['version_hash'] ?? '' ) === $hash;
    }

    public static function can_restore( int $post_id ): bool {
        if ( $post_id <= 0 || ! get_post( $post_id ) ) {
            return false;
        }
        $marker = (string) get_post_meta( $post_id, self::META_STATE, true );
        if ( 'draft' === $marker ) {
            return true;
        }
        if ( 'awaiting_approval' === $marker ) {
            return self::has_current_gate( $post_id );
        }
        return false;
    }

    /**
     * Restore an older version as a new numbered human version while the team
     * still owns the article (draft, or awaiting approval with current gate).
     *
     * @return array|WP_Error New version row.
     */
    public static function restore_version( int $post_id, int $version_id, int $user_id = 0 ) {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return new WP_Error( 'history_post_missing', __( 'The article could not be found.', 'presshub-ai-editor' ) );
        }
        $version = self::get( $version_id );
        if ( ! $version || (int) $version['post_id'] !== $post_id || ! in_array( (string) $version['kind'], self::VERSION_KINDS, true ) || 'preview' === $version['kind'] || (int) ( $version['version_no'] ?? 0 ) <= 0 ) {
            return new WP_Error( 'history_version_missing', __( 'The version to restore could not be found.', 'presshub-ai-editor' ) );
        }
        $marker = (string) get_post_meta( $post_id, self::META_STATE, true );
        if ( ! in_array( $marker, self::RESTORE_MARKERS, true ) ) {
            return new WP_Error( 'history_restore_closed', __( 'History is view-only because the team no longer owns this article.', 'presshub-ai-editor' ) );
        }
        if ( 'awaiting_approval' === $marker && ! self::has_current_gate( $post_id ) ) {
            return new WP_Error( 'history_restore_gate', __( 'Restoring is not allowed until the current version has a passing QA gate.', 'presshub-ai-editor' ) );
        }
        $user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
        $new = self::record_version( [
            'post_id'      => $post_id,
            'kind'         => 'human_contribution',
            'author_type'  => 'human',
            'user_id'      => $user_id,
            'role'         => 'human_editor',
            'title'        => (string) $version['title'],
            'content'      => (string) $version['content'],
            'data'         => [
                'action'                    => 'restore',
                'restored_from'             => (int) $version['id'],
                'restored_from_version_no'  => (int) $version['version_no'],
                'summary'                   => (string) ( $version['data']['summary'] ?? '' ),
            ],
        ] );
        if ( is_wp_error( $new ) ) {
            return $new;
        }
        $status = 'awaiting_approval' === $marker ? 'draft' : (string) ( $post->post_status ?? 'draft' );
        self::begin_internal_write();
        try {
            wp_update_post( [
                'ID'           => $post_id,
                'post_title'   => (string) $new['title'],
                'post_content' => (string) $new['content'],
                'post_excerpt' => (string) ( $version['data']['summary'] ?? ( $post->post_excerpt ?? '' ) ),
                'post_status'  => '' !== $status ? $status : 'draft',
            ] );
        } finally {
            self::end_internal_write();
        }
        if ( 'awaiting_approval' === $marker ) {
            update_post_meta( $post_id, self::META_STATE, 'draft' );
            $state = self::get_post_run_state( $post_id );
            if ( is_array( $state ) ) {
                $state['approval_state'] = 'expired';
                $state['updated_at']     = self::now();
                self::save_run_state( self::work_key_for_post( $post_id ), $state );
            }
            if ( class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
                PressHub_AI_Journalist_Approval::on_content_change( $post_id, 'restore' );
            }
        }
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log(
                'journalist_team_version_restored',
                'journalist_team_version',
                (int) $new['id'],
                [
                    'post_id'         => $post_id,
                    'version_no'      => (int) $new['version_no'],
                    'restored_from'   => (int) $version['id'],
                    'restored_from_no'=> (int) $version['version_no'],
                    'user_id'         => $user_id,
                ]
            );
        }
        return $new;
    }

    /** Current article text shaped for the drafting pipeline's current draft. */
    public static function draft_for_request( int $post_id ): ?array {
        $current = self::current_version( $post_id );
        if ( ! $current ) {
            return null;
        }
        return [
            'version_id'   => (int) $current['id'],
            'version_no'   => (int) $current['version_no'],
            'kind'         => (string) $current['kind'],
            'headline'     => (string) $current['title'],
            'summary'      => (string) ( $current['data']['summary'] ?? '' ),
            'body'         => (string) $current['content'],
            'source_ids'   => array_values( array_map( 'strval', (array) ( $current['data']['source_ids'] ?? [] ) ) ),
            'content_hash' => md5( (string) $current['content'] ),
        ];
    }

    // ------------------------------------------------------------------
    // Human-save detection.
    // ------------------------------------------------------------------

    public static function on_post_updated( $post_id, $post_after = null, $post_before = null ): void {
        if ( self::is_internal_write() ) {
            return;
        }
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) {
            return;
        }
        $post = is_object( $post_after ) ? $post_after : get_post( $post_id );
        if ( ! is_object( $post ) || ( isset( $post->post_type ) && 'post' !== (string) $post->post_type ) ) {
            return;
        }
        self::handle_human_save( $post_id, $post );
    }

    public static function on_save_post( $post_id, $post = null, $update = false ): void {
        if ( self::is_internal_write() ) {
            return;
        }
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) {
            return;
        }
        $post = is_object( $post ) ? $post : get_post( $post_id );
        if ( ! is_object( $post ) || ( isset( $post->post_type ) && 'post' !== (string) $post->post_type ) ) {
            return;
        }
        self::handle_human_save( $post_id, $post );
    }

    private static function handle_human_save( int $post_id, $post ): void {
        $marker = (string) get_post_meta( $post_id, self::META_STATE, true );
        $date   = (string) get_post_meta( $post_id, self::META_DATE, true );
        if ( '' === $marker || '' === $date ) {
            return;
        }
        $title   = sanitize_text_field( (string) ( $post->post_title ?? '' ) );
        $content = wp_kses_post( (string) ( $post->post_content ?? '' ) );
        $excerpt = sanitize_textarea_field( (string) ( $post->post_excerpt ?? '' ) );
        if ( '' === trim( $content ) ) {
            return;
        }
        $current = self::current_version( $post_id );
        if ( $current && (string) $current['title'] === $title && (string) $current['content'] === $content ) {
            return;
        }
        $user_id = (int) get_current_user_id();
        $row = self::record_version( [
            'post_id'     => $post_id,
            'kind'        => 'human_contribution',
            'author_type' => 'human',
            'user_id'     => $user_id,
            'role'        => 'human_editor',
            'title'       => $title,
            'content'     => $content,
            'data'        => [
                'action'            => 'manual_save',
                'summary'           => $excerpt,
                'previous_version_id' => $current ? (int) $current['id'] : 0,
                'previous_version_no' => $current ? (int) $current['version_no'] : 0,
            ],
        ] );
        if ( is_wp_error( $row ) ) {
            return;
        }
        if ( in_array( $marker, self::ACTIVE_MARKERS, true ) ) {
            if ( 'awaiting_approval' === $marker ) {
                update_post_meta( $post_id, self::META_STATE, 'draft' );
                $state = self::get_post_run_state( $post_id );
                if ( is_array( $state ) ) {
                    $state['approval_state'] = 'expired';
                    $state['updated_at']     = self::now();
                    self::save_run_state( self::work_key_for_post( $post_id ), $state );
                }
                self::begin_internal_write();
                try {
                    wp_update_post( [ 'ID' => $post_id, 'post_status' => 'draft' ] );
                } finally {
                    self::end_internal_write();
                }
                if ( class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
                    PressHub_AI_Journalist_Approval::on_manual_edit( $post_id, 'manual_edit' );
                }
            } else {
                update_post_meta( $post_id, self::META_STATE, 'draft' );
            }
        }
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log(
                'journalist_team_human_edit',
                'journalist_team_version',
                (int) $row['id'],
                [
                    'post_id'    => $post_id,
                    'version_no' => (int) $row['version_no'],
                    'user_id'    => $user_id,
                ]
            );
        }
    }

    /** Record a version after internal post-processing changed the post text. */
    public static function sync_post_version( int $post_id ): void {
        if ( $post_id <= 0 ) {
            return;
        }
        $post = get_post( $post_id );
        if ( ! $post ) {
            return;
        }
        $title   = sanitize_text_field( (string) ( $post->post_title ?? '' ) );
        $content = wp_kses_post( (string) ( $post->post_content ?? '' ) );
        $current = self::current_version( $post_id );
        if ( $current && (string) $current['title'] === $title && (string) $current['content'] === $content ) {
            return;
        }
        self::record_version( [
            'post_id'     => $post_id,
            'kind'        => 'version',
            'author_type' => 'system',
            'role'        => 'preparation',
            'title'       => $title,
            'content'     => $content,
            'data'        => array_merge( [
                'action'   => 'preparation',
                'summary'  => (string) ( $post->post_excerpt ?? '' ),
                'previous_version_id' => $current ? (int) $current['id'] : 0,
            ], class_exists( 'PressHub_AI_Research_Principles' ) ? PressHub_AI_Research_Principles::version_data( $post_id ) : [] ),
        ] );
    }

    // ------------------------------------------------------------------
    // Team history box, compare UI, restore handler and Hub link.
    // ------------------------------------------------------------------

    private static function can_view(): bool {
        return function_exists( 'current_user_can' ) && class_exists( 'PressHub_Capabilities' ) && current_user_can( PressHub_Capabilities::briefing() );
    }

    public static function add_meta_box( $post_type, $post = null ): void {
        if ( 'post' !== $post_type || ! is_object( $post ) || ! self::can_view() ) {
            return;
        }
        $post_id = (int) ( $post->ID ?? 0 );
        if ( $post_id <= 0 || '' === (string) get_post_meta( $post_id, self::META_DATE, true ) || '' === (string) get_post_meta( $post_id, self::META_STATE, true ) ) {
            return;
        }
        if ( ! function_exists( 'add_meta_box' ) ) {
            return;
        }
        add_meta_box(
            self::METABOX_ID,
            __( 'Team history', 'presshub-ai-editor' ),
            [ __CLASS__, 'render_meta_box' ],
            'post',
            'normal',
            'high'
        );
    }

    public static function render_meta_box( $post ): void {
        echo self::render_history_box( $post ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render_history_box().
    }

    /** Render the research article's Team history box. Empty without permission. */
    public static function render_history_box( $post ): string {
        if ( ! self::can_view() || ! is_object( $post ) || empty( $post->ID ) ) {
            return '';
        }
        $post_id  = (int) $post->ID;
        $rows     = self::history_light( $post_id );
        $versions = [];
        foreach ( $rows as $hrow ) {
            if ( in_array( (string) ( $hrow['kind'] ?? '' ), self::VERSION_KINDS, true ) && 'preview' !== ( $hrow['kind'] ?? '' ) && (int) ( $hrow['version_no'] ?? 0 ) > 0 ) {
                $versions[] = $hrow;
            }
        }
        usort( $versions, static function ( $a, $b ) {
            return (int) $a['version_no'] <=> (int) $b['version_no'];
        } );
        $current  = self::current_version( $post_id );
        $qx       = isset( $_GET['presshub_team_from'] ) ? (int) $_GET['presshub_team_from'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only compare selection.
        $qy       = isset( $_GET['presshub_team_to'] ) ? (int) $_GET['presshub_team_to'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only compare selection.
        $can_restore = self::can_restore( $post_id );
        $view_only   = ! $can_restore;

        $html  = '<div id="presshub-team-history" class="presshub-team-history">';
        $html .= '<h3>' . esc_html__( 'Team history', 'presshub-ai-editor' ) . '</h3>';
        $html .= '<p class="description">' . esc_html__( 'Every saved version and contribution, in the order it happened. Old versions are never changed.', 'presshub-ai-editor' ) . '</p>';
        if ( empty( $rows ) ) {
            $html .= '<p>' . esc_html__( 'No saved versions yet.', 'presshub-ai-editor' ) . '</p>';
        } else {
            $html .= '<ul class="presshub-team-history-list">';
            foreach ( array_reverse( $rows ) as $row ) {
                $version_no = (int) ( $row['version_no'] ?? 0 );
                $kind       = (string) ( $row['kind'] ?? '' );
                $label      = $version_no > 0 ? 'v' . $version_no : $kind;
                $maker      = self::maker_label( $row );
                $when       = (string) ( $row['created_at'] ?? '' );
                $details    = [];
                if ( '' !== (string) $row['role'] ) {
                    $details[] = (string) $row['role'];
                }
                if ( '' !== (string) $row['provider'] || '' !== (string) $row['model'] ) {
                    $details[] = trim( (string) $row['provider'] . ' · ' . (string) $row['model'], ' ·' );
                }
                $html .= '<li class="presshub-team-history-entry presshub-team-history-kind-' . esc_attr( $kind ) . '" id="presshub-team-history-v' . esc_attr( (string) $version_no ) . '">';
                $html .= '<strong>' . esc_html( $label ) . '</strong> · <span class="presshub-team-history-kind">' . esc_html( $kind ) . '</span> · <span class="presshub-team-history-maker">' . esc_html( $maker ) . '</span> · <time>' . esc_html( $when ) . '</time>';
                if ( $details ) {
                    $html .= ' · ' . esc_html( implode( ' · ', $details ) );
                }
                if ( $version_no > 0 && $current && (int) $current['id'] === (int) $row['id'] ) {
                    $html .= ' · <span class="presshub-team-history-current">' . esc_html__( 'current', 'presshub-ai-editor' ) . '</span>';
                }
                if ( (int) $row['generation_record_id'] > 0 ) {
                    $url = admin_url( 'admin.php?page=presshub-ai-generation-records&record_id=' . (int) $row['generation_record_id'] );
                    $html .= ' · <a href="' . esc_url( $url ) . '">' . esc_html( sprintf( /* translators: %d: record ID */ __( 'generation record #%d', 'presshub-ai-editor' ), (int) $row['generation_record_id'] ) ) . '</a>';
                }
                if ( '' !== (string) $row['prompt_version'] ) {
                    $html .= ' · <span class="presshub-team-history-prompt">' . esc_html__( 'prompt', 'presshub-ai-editor' ) . ' ' . esc_html( (string) $row['prompt_version'] ) . '</span>';
                }
                if ( 'qa_result' === $kind ) {
                    $passed = ! empty( $row['data']['passed'] );
                    $html  .= ' · <span class="presshub-team-history-qa">' . esc_html( $passed ? __( 'QA passed', 'presshub-ai-editor' ) : __( 'QA held', 'presshub-ai-editor' ) ) . '</span>';
                }
                if ( in_array( $kind, [ 'approval_email', 'approval_answer' ], true ) ) {
                    $state = (string) ( $row['approval_state'] ?? '' );
                    $round = (int) ( $row['round'] ?? 0 );
                    $html .= ' · <span class="presshub-team-history-approval">' . esc_html( sprintf( /* translators: 1: approval state, 2: round */ __( 'approval %1$s (round %2$d)', 'presshub-ai-editor' ), '' !== $state ? $state : '—', $round ) ) . '</span>';
                }
                $findings = (array) ( $row['data']['findings'] ?? [] );
                if ( $findings ) {
                    $html .= ' · <span class="presshub-team-history-findings">' . esc_html( sprintf( /* translators: %d: findings */ __( '%d findings', 'presshub-ai-editor' ), count( $findings ) ) ) . '</span>';
                }
                if ( 'comment_report' === $kind ) {
                    $cr      = (array) ( $row['data']['comment_report'] ?? [] );
                    $outcome = (string) ( $row['data']['outcome'] ?? '' );
                    $note    = (string) ( $row['data']['note'] ?? '' );
                    if ( '' !== $outcome || '' !== $note ) {
                        $html .= ' · <span class="presshub-team-history-report-outcome">' . esc_html( trim( $outcome . ( '' !== $note ? ' — ' . $note : '' ), ' —' ) ) . '</span>';
                    }
                    if ( $cr ) {
                        $html .= '<ul class="presshub-team-history-report">';
                        foreach ( $cr as $rep ) {
                            if ( ! is_array( $rep ) ) {
                                continue;
                            }
                            $names = [];
                            foreach ( (array) ( $rep['approvers'] ?? [] ) as $uid ) {
                                $uid = (int) $uid;
                                $u   = $uid > 0 && function_exists( 'get_userdata' ) ? get_userdata( $uid ) : null;
                                $names[] = $u && ! empty( $u->display_name ) ? (string) $u->display_name : ( $uid > 0 ? '#' . $uid : '—' );
                            }
                            $parts = [ (string) ( $rep['comment_id'] ?? '' ) . ': ' . (string) ( $rep['text'] ?? '' ) ];
                            $parts[] = __( 'status', 'presshub-ai-editor' ) . ': ' . (string) ( $rep['status'] ?? '' );
                            if ( '' !== (string) ( $rep['reason'] ?? '' ) ) {
                                $parts[] = __( 'reason', 'presshub-ai-editor' ) . ': ' . (string) $rep['reason'];
                            }
                            if ( ! empty( $rep['approvers'] ) ) {
                                $parts[] = __( 'approvers', 'presshub-ai-editor' ) . ': ' . implode( ', ', $names );
                            }
                            if ( ! empty( $rep['searches_tried'] ) ) {
                                $parts[] = __( 'searches tried', 'presshub-ai-editor' ) . ': ' . implode( ', ', array_map( 'strval', (array) $rep['searches_tried'] ) );
                            }
                            if ( ! empty( $rep['sources_used'] ) ) {
                                $parts[] = __( 'sources used', 'presshub-ai-editor' ) . ': ' . implode( ', ', array_map( 'strval', (array) $rep['sources_used'] ) );
                            }
                            $html .= '<li>' . esc_html( implode( ' · ', $parts ) ) . '</li>';
                        }
                        $html .= '</ul>';
                    }
                }
                if ( $version_no > 0 && in_array( $kind, self::VERSION_KINDS, true ) ) {
                    $html .= '<details class="presshub-team-history-text"><summary>' . esc_html( (string) $row['title'] ) . '</summary>';
                    $html .= '<div class="presshub-team-history-content">' . wp_kses_post( (string) $row['content'] ) . '</div>';
                    $html .= '</details>';
                } elseif ( '' !== (string) $row['content'] ) {
                    $html .= '<div class="presshub-team-history-content">' . esc_html( (string) $row['content'] ) . '</div>';
                }
                if ( $can_restore && in_array( $kind, self::VERSION_KINDS, true ) && $version_no > 0 && ( ! $current || (int) $current['id'] !== (int) $row['id'] ) ) {
                    $html .= self::render_restore_form( $post_id, (int) $row['id'], $version_no );
                }
                $html .= '</li>';
            }
            $html .= '</ul>';
        }

        if ( count( $versions ) >= 2 ) {
            $html .= self::render_compare_form( $post_id, $versions );
            if ( $qx > 0 && $qy > 0 ) {
                $cmp = self::compare( $post_id, $qx, $qy );
                if ( ! is_wp_error( $cmp ) ) {
                    $html .= '<div class="presshub-team-history-compare-result">';
                    $html .= '<p class="description">' . esc_html( sprintf( /* translators: 1: from version, 2: to version, 3: added words, 4: removed words */ __( 'v%1$d → v%2$d: +%3$d added, -%4$d removed words', 'presshub-ai-editor' ), (int) $cmp['from']['version_no'], (int) $cmp['to']['version_no'], (int) $cmp['stats']['added'], (int) $cmp['stats']['removed'] ) ) . '</p>';
                    $html .= wp_kses_post( (string) $cmp['html'] );
                    $html .= '</div>';
                }
            }
        }
        if ( $view_only ) {
            $html .= '<p class="description presshub-team-history-view-only">' . esc_html__( 'History is view-only because the team no longer owns this article.', 'presshub-ai-editor' ) . '</p>';
        }
        $html .= '</div>';
        return $html;
    }

    private static function maker_label( array $row ): string {
        $type = (string) ( $row['author_type'] ?? '' );
        if ( 'human' === $type ) {
            $user_id = (int) ( $row['user_id'] ?? 0 );
            $user    = $user_id > 0 && function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : null;
            $name    = is_object( $user ) && ! empty( $user->display_name ) ? (string) $user->display_name : '';
            if ( '' === $name && is_object( $user ) && ! empty( $user->user_login ) ) {
                $name = (string) $user->user_login;
            }
            return '' !== $name ? sprintf( /* translators: %s: user */ __( 'human: %s', 'presshub-ai-editor' ), $name ) : sprintf( /* translators: %d: user ID */ __( 'human #%d', 'presshub-ai-editor' ), $user_id );
        }
        if ( 'system' === $type ) {
            return __( 'system', 'presshub-ai-editor' );
        }
        $role = (string) ( $row['role'] ?? '' );
        return '' !== $role ? sprintf( /* translators: %s: role */ __( 'AI: %s', 'presshub-ai-editor' ), $role ) : __( 'AI', 'presshub-ai-editor' );
    }

    private static function render_restore_form( int $post_id, int $version_id, int $version_no ): string {
        $html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-team-history-restore">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr( self::RESTORE_ACTION ) . '" />';
        $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
        $html .= '<input type="hidden" name="version_id" value="' . esc_attr( (string) $version_id ) . '" />';
        $html .= wp_nonce_field( self::RESTORE_ACTION, '_wpnonce', false, false );
        $html .= '<button type="submit" class="button button-secondary">' . esc_html( sprintf( /* translators: %d: version number */ __( 'Restore v%d as a new version', 'presshub-ai-editor' ), $version_no ) ) . '</button>';
        $html .= '</form>';
        return $html;
    }

    private static function render_compare_form( int $post_id, array $versions ): string {
        $latest = end( $versions );
        $prev   = count( $versions ) >= 2 ? $versions[ count( $versions ) - 2 ] : reset( $versions );
        $from   = isset( $_GET['presshub_team_from'] ) ? (int) $_GET['presshub_team_from'] : (int) ( $prev['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only compare selection.
        $to     = isset( $_GET['presshub_team_to'] ) ? (int) $_GET['presshub_team_to'] : (int) ( $latest['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only compare selection.
        $html   = '<form method="get" action="' . esc_url( admin_url( 'post.php' ) ) . '" class="presshub-team-history-compare">';
        $html  .= '<input type="hidden" name="post" value="' . esc_attr( (string) $post_id ) . '" />';
        $html  .= '<input type="hidden" name="action" value="edit" />';
        foreach ( [ 'presshub_team_from' => $from, 'presshub_team_to' => $to ] as $name => $selected ) {
            $html .= '<label>' . esc_html( 'presshub_team_from' === $name ? __( 'Compare from', 'presshub-ai-editor' ) : __( 'Compare to', 'presshub-ai-editor' ) ) . ' ';
            $html .= '<select name="' . esc_attr( $name ) . '">';
            foreach ( $versions as $version ) {
                $html .= '<option value="' . esc_attr( (string) $version['id'] ) . '"' . selected( (int) $version['id'], (int) $selected, false ) . '>' . esc_html( 'v' . (int) $version['version_no'] . ' — ' . (string) $version['title'] ) . '</option>';
            }
            $html .= '</select></label> ';
        }
        $html .= '<button type="submit" name="presshub_team_compare" value="1" class="button button-secondary">' . esc_html__( 'Compare versions', 'presshub-ai-editor' ) . '</button>';
        $html .= '</form>';
        return $html;
    }

    public static function handle_restore(): void {
        check_admin_referer( self::RESTORE_ACTION );
        if ( ! self::can_view() ) {
            wp_die( esc_html__( 'You do not have permission to restore a team version.', 'presshub-ai-editor' ) );
        }
        $post_id    = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.
        $version_id = isset( $_POST['version_id'] ) ? absint( wp_unslash( $_POST['version_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.
        $result = self::restore_version( $post_id, $version_id );
        if ( is_wp_error( $result ) ) {
            wp_die( esc_html( $result->get_error_message() ) );
        }
        $url = admin_url( 'post.php?post=' . $post_id . '&action=edit#presshub-team-history' );
        $redirect_to = isset( $_POST['redirect_to'] ) ? esc_url_raw( wp_unslash( (string) $_POST['redirect_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.
        if ( '' !== $redirect_to && false !== strpos( $redirect_to, 'page=presshub-ai-research-articles' ) && function_exists( 'wp_validate_redirect' ) ) {
            $valid = wp_validate_redirect( $redirect_to, '' );
            if ( '' !== $valid ) {
                $url = $valid;
            }
        }
        if ( function_exists( 'wp_safe_redirect' ) ) {
            wp_safe_redirect( $url );
            exit;
        }
    }

    // ------------------------------------------------------------------
    // Post deletion and scoped pruning.
    // ------------------------------------------------------------------

    public static function on_delete_post( $post_id ): void {
        global $wpdb;
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) {
            return;
        }
        $keys = array_merge( [ self::work_key_for_post( $post_id ) ], self::work_keys_for_post( $post_id ) );
        foreach ( array_unique( $keys ) as $work_key ) {
            if ( '' !== $work_key && 'post:' . $post_id !== $work_key ) {
                self::delete_run_state( $work_key );
            } else {
                delete_option( self::run_lock_option( $work_key ) );
            }
        }
        $table = self::table();
        $wpdb->delete( $table, [ 'post_id' => $post_id ], [ '%d' ] );
        if ( function_exists( 'delete_post_meta' ) ) {
            foreach ( self::POST_META_KEYS as $meta_key ) {
                delete_post_meta( $post_id, $meta_key );
            }
        }
    }

    /**
     * Daily prune: preview/no-post history and run state after 7 days; terminal
     * post run state/lock after 7 days while post history rows and markers stay;
     * active post run state, pointer and locks are kept until terminal/deleted.
     *
     * @return int Records removed.
     */
    public static function prune( $today = null ): int {
        global $wpdb;
        $today = is_string( $today ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $today ) ? $today : gmdate( 'Y-m-d' );
        $cutoff_ts = strtotime( $today . ' -' . self::RETENTION_DAYS . ' days' );
        $cutoff    = gmdate( 'Y-m-d H:i:s', $cutoff_ts );
        $removed   = 0;

        $table = self::table();
        $sql   = $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d ORDER BY id ASC", 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the plugin prefix.
        $rows  = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL prepared above.
        foreach ( (array) $rows as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            if ( (string) ( $row['created_at'] ?? '' ) < $cutoff ) {
                $wpdb->delete( $table, [ 'id' => (int) $row['id'] ], [ '%d' ] );
                $removed++;
            }
        }

        $index = get_option( self::RUN_INDEX, [] );
        $index = is_array( $index ) ? $index : [];
        foreach ( $index as $work_key ) {
            $work_key = (string) $work_key;
            $state = self::get_run_state( $work_key );
            if ( ! is_array( $state ) ) {
                self::delete_run_state( $work_key );
                continue;
            }
            $pid = (int) ( $state['post_id'] ?? 0 );
            $updated = (int) ( $state['updated_at'] ?? strtotime( (string) ( $state['created_at'] ?? '1970-01-01' ) ) );
            $old = $updated < $cutoff_ts;
            $remove = false;
            if ( $pid > 0 ) {
                $post = get_post( $pid );
                if ( ! $post ) {
                    $remove = true;
                } else {
                    $marker = (string) get_post_meta( $pid, self::META_STATE, true );
                    if ( in_array( $marker, self::ACTIVE_MARKERS, true ) ) {
                        $remove = false;
                    } elseif ( in_array( $marker, self::TERMINAL_MARKERS, true ) ) {
                        $remove = $old;
                    } else {
                        $remove = $old;
                    }
                }
            } else {
                $remove = $old;
            }
            if ( $remove ) {
                self::delete_run_state( $work_key );
                $removed++;
            }
        }
        return $removed;
    }
}
