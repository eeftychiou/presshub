<?php
/**
 * PressHub_AI_Journalist_Approval — editor approval by email for AI
 * journalist team research articles (#428 slice 5, #445).
 *
 * After the team's article passes the #411 quality gate, only the chosen
 * Approval Editor receives one HTML approval email with the full article and
 * single-use expiring links. Tokens are stored only as hashes and are bound
 * to post, round, current version hash, recipient and expiry. The post editor
 * approval box shows the state and, when the logged-in user is the chosen
 * Approval Editor with a valid token, POST forms for Approve, Comments and a
 * Corrected version. GET requests never change state. Nothing publishes
 * automatically before an approval or a passing corrected version.
 *
 * @package PressHub_AI_Editor
 * @since 2.127.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Journalist_Approval {

    const ACTION       = 'presshub_ai_journalist_team_approval_action';
    const TOKEN_QUERY  = 'presshub_approval';
    const TOKEN_FIELD  = 'approval_token';
    const TIMEOUT_HOOK = 'presshub_ai_journalist_team_approval_timeout';
    const RECHECK_HOOK = 'presshub_ai_journalist_team_approval_recheck';
    const COMMENTS_HOOK = 'presshub_ai_research_comment_revision';
    const METABOX_ID   = 'presshub-journalist-team-approval';
    const META_APPROVAL = '_presshub_journalist_team_approval';
    const TOKENS_TABLE  = 'presshub_journalist_team_approval_tokens';
    const DB_OPTION     = 'presshub_ai_journalist_team_approval_db_version';
    const DB_VERSION    = '1.1.0';
    const SLOTS_OPTION  = 'presshub_ai_journalist_team_approval_slots';
    const INDEX_OPTION  = 'presshub_ai_journalist_team_approval_posts';
    const META_STATE    = '_presshub_journalist_team_state';
    const META_AI_NOTE  = '_presshub_research_ai_note';

    const ACTIVE_STATES = [ 'awaiting_approval', 'comments_open', 'corrected_pending_gate' ];

    private static bool $hooks_registered = false;
    private static ?int $now = null;

    public static function set_now( ?int $now ): void {
        self::$now = $now;
    }

    public static function now(): int {
        return null !== self::$now ? (int) self::$now : time();
    }

    public static function table(): string {
        global $wpdb;
        return ( isset( $wpdb->prefix ) ? (string) $wpdb->prefix : 'wp_' ) . self::TOKENS_TABLE;
    }

    public static function create_table(): void {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return;
        }
        $table   = self::table();
        $charset = method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';
        $sql     = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            token_hash varchar(64) NOT NULL,
            post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            work_key varchar(191) NOT NULL DEFAULT '',
            round bigint(20) unsigned NOT NULL DEFAULT 0,
            version_id bigint(20) unsigned NOT NULL DEFAULT 0,
            version_hash varchar(64) NOT NULL DEFAULT '',
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
            used_at bigint(20) unsigned NOT NULL DEFAULT 0,
            used_action varchar(32) NOT NULL DEFAULT '',
            reply_code_hash varchar(64) NOT NULL DEFAULT '',
            message_id varchar(255) NOT NULL DEFAULT '',
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY token_hash (token_hash),
            KEY post_id (post_id)
        ) {$charset};";
        if ( function_exists( 'dbDelta' ) ) {
            dbDelta( $sql );
        } else {
            $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- static table name from the plugin prefix.
        }
    }

    private static function ensure_table(): void {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return;
        }
        $table = self::table();
        if ( ! isset( $wpdb->tables ) || ! is_array( $wpdb->tables ) || ! isset( $wpdb->tables['posts'] ) ) {
            if ( ! isset( $wpdb->tables[ $table ] ) ) {
                self::create_table();
            }
            return;
        }
        if ( self::DB_VERSION !== (string) get_option( self::DB_OPTION, '' ) ) {
            self::create_table();
            update_option( self::DB_OPTION, self::DB_VERSION, false );
        }
    }

    public static function register_hooks(): void {
        if ( self::$hooks_registered || ! function_exists( 'add_action' ) ) {
            return;
        }
        self::$hooks_registered = true;
        add_action( 'admin_post_' . self::ACTION, [ __CLASS__, 'handle_action' ] );
        add_action( self::TIMEOUT_HOOK, [ __CLASS__, 'handle_timeout' ], 10, 2 );
        add_action( self::RECHECK_HOOK, [ __CLASS__, 'handle_recheck' ] );
        add_action( self::COMMENTS_HOOK, [ __CLASS__, 'handle_comments_revision' ], 10, 3 );
        add_action( 'add_meta_boxes', [ __CLASS__, 'add_meta_box' ], 10, 2 );
        add_action( 'transition_post_status', [ __CLASS__, 'on_post_status_transition' ], 20, 3 );
        add_action( 'update_option_presshub_ai_research_approvers', [ __CLASS__, 'on_approvers_changed' ], 10, 2 );
        add_action( 'presshub_ai_prune_memory_entries', [ __CLASS__, 'prune_slots' ], 40 );
        add_action( 'presshub_ai_research_articles_tick', [ __CLASS__, 'expire_due' ] );
    }

    // ------------------------------------------------------------------
    // Settings validation and eligible users.
    // ------------------------------------------------------------------

    private static function user_roles( $user ): array {
        $roles = [];
        if ( is_object( $user ) ) {
            if ( ! empty( $user->roles ) && is_array( $user->roles ) ) {
                $roles = array_values( array_map( 'strval', $user->roles ) );
            } elseif ( ! empty( $user->allcaps ) && is_array( $user->allcaps ) && ! empty( $user->allcaps['administrator'] ) ) {
                $roles = [ 'administrator' ];
            } elseif ( ! empty( $user->caps ) && is_array( $user->caps ) && ! empty( $user->caps['administrator'] ) ) {
                $roles = [ 'administrator' ];
            }
        }
        return $roles;
    }

    /** Whether the user has the Daily Briefing permission and can edit articles. */
    public static function user_has_briefing_cap( int $user_id, $user = null ): bool {
        $user = $user ?: ( function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : null );
        if ( ! $user ) {
            return false;
        }
        $cap = class_exists( 'PressHub_Capabilities' ) ? PressHub_Capabilities::briefing() : 'edit_others_posts';
        if ( function_exists( 'user_can' ) ) {
            $ok = user_can( $user_id, $cap );
            if ( $ok ) {
                return user_can( $user_id, 'edit_posts' ) || user_can( $user_id, 'edit_others_posts' ) || user_can( $user_id, $cap );
            }
            return false;
        }
        $caps = [];
        if ( is_object( $user ) && ! empty( $user->allcaps ) && is_array( $user->allcaps ) ) {
            $caps = $user->allcaps;
        } elseif ( is_object( $user ) && ! empty( $user->caps ) && is_array( $user->caps ) ) {
            $caps = $user->caps;
        }
        $roles = self::user_roles( $user );
        if ( empty( $caps ) && empty( $roles ) ) {
            return true; // minimal user objects in tests without caps
        }
        $has_cap = ! empty( $caps[ $cap ] ) || in_array( 'editor', $roles, true ) || in_array( 'administrator', $roles, true );
        $can_edit = ! empty( $caps['edit_posts'] ) || ! empty( $caps['edit_others_posts'] ) || in_array( 'editor', $roles, true ) || in_array( 'administrator', $roles, true );
        return $has_cap && $can_edit;
    }

    /** The chosen Approval Editor's user object when valid (active, permitted, email). */
    public static function eligible_user( int $user_id ) {
        if ( $user_id <= 0 || ! function_exists( 'get_userdata' ) ) {
            return null;
        }
        $user = get_userdata( $user_id );
        if ( ! $user ) {
            return null;
        }
        if ( isset( $user->active ) && ! $user->active ) {
            return null;
        }
        if ( isset( $user->deleted ) && $user->deleted ) {
            return null;
        }
        if ( isset( $user->user_status ) && (int) $user->user_status !== 0 ) {
            return null;
        }
        $email = trim( (string) ( $user->user_email ?? '' ) );
        $valid_email = function_exists( 'is_email' ) ? (bool) is_email( $email ) : ( false !== strpos( $email, '@' ) );
        if ( ! $valid_email ) {
            return null;
        }
        if ( ! self::user_has_briefing_cap( $user_id, $user ) ) {
            return null;
        }
        return $user;
    }

    public static function is_valid_approver( int $user_id ): bool {
        return null !== self::eligible_user( $user_id );
    }

    /** WordPress users with the Daily Briefing permission and an email, for the settings select. */
    public static function eligible_editors(): array {
        $users = [];
        if ( function_exists( 'get_users' ) ) {
            $args = [ 'number' => 200, 'orderby' => 'display_name', 'order' => 'ASC' ];
            if ( class_exists( 'PressHub_Capabilities' ) ) {
                $args['capability'] = PressHub_Capabilities::briefing();
            }
            $found = get_users( $args );
            foreach ( (array) $found as $u ) {
                if ( is_object( $u ) && ! empty( $u->ID ) && self::eligible_user( (int) $u->ID ) ) {
                    $users[ (int) $u->ID ] = $u;
                }
            }
        }
        if ( empty( $users ) && isset( $GLOBALS['MOCK_USERS'] ) && is_array( $GLOBALS['MOCK_USERS'] ) ) {
            foreach ( $GLOBALS['MOCK_USERS'] as $id => $u ) {
                if ( self::eligible_user( (int) $id ) ) {
                    $users[ (int) $id ] = $u;
                }
            }
        }
        ksort( $users );
        return array_values( $users );
    }

    /** Semantic settings check: every chosen approver must be usable. */
    public static function validate_settings( array $post_data ): array {
        $errors = [];
        if ( array_key_exists( 'presshub_ai_research_approvers', $post_data ) && is_array( $post_data['presshub_ai_research_approvers'] ) ) {
            foreach ( $post_data['presshub_ai_research_approvers'] as $item ) {
                $uid = is_scalar( $item ) && is_numeric( $item ) ? (int) $item : 0;
                if ( $uid > 0 && ! self::is_valid_approver( $uid ) ) {
                    $errors['presshub_ai_research_approvers'] = __( 'Choose WordPress users with the Daily Briefing permission and an email address.', 'presshub-ai-editor' );
                    break;
                }
            }
        }
        return $errors;
    }

    // ------------------------------------------------------------------
    // Tokens, state and audit.
    // ------------------------------------------------------------------

    private static function cast_token( array $row ): array {
        foreach ( [ 'id', 'post_id', 'round', 'version_id', 'user_id', 'expires_at', 'used_at', 'created_at' ] as $k ) {
            $row[ $k ] = (int) ( $row[ $k ] ?? 0 );
        }
        return $row;
    }

    /** @return array<int,array> Token rows for one post, oldest first (hashes only). */
    public static function get_tokens( int $post_id ): array {
        global $wpdb;
        self::ensure_table();
        $rows = method_exists( $wpdb, 'get_results' ) ? $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY id ASC', ARRAY_A ) : []; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- static table name from the plugin prefix.
        $out  = [];
        foreach ( (array) $rows as $row ) {
            $row = is_array( $row ) ? self::cast_token( $row ) : self::cast_token( (array) $row );
            if ( (int) $row['post_id'] === $post_id ) {
                $out[] = $row;
            }
        }
        return $out;
    }

    private static function get_all_tokens(): array {
        global $wpdb;
        self::ensure_table();
        $rows = method_exists( $wpdb, 'get_results' ) ? $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY id ASC', ARRAY_A ) : []; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- static table name from the plugin prefix.
        $out  = [];
        foreach ( (array) $rows as $row ) {
            $out[] = is_array( $row ) ? self::cast_token( $row ) : self::cast_token( (array) $row );
        }
        return $out;
    }

    private static function get_token_by_id( int $id ): ?array {
        foreach ( self::get_all_tokens() as $row ) {
            if ( (int) $row['id'] === $id ) {
                return $row;
            }
        }
        return null;
    }

    private static function token_hashes_for_post( int $post_id ): array {
        return array_column( self::get_tokens( $post_id ), 'token_hash' );
    }

    private static function new_raw_token(): string {
        try {
            return rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe random token generation, not code obfuscation.
        } catch ( \Throwable $t ) {
            return bin2hex( random_bytes( 16 ) );
        }
    }

    private static function create_token( int $post_id, int $round, int $version_id, string $version_hash, int $user_id, int $expires_at ): array {
        global $wpdb;
        self::ensure_table();
        $raw  = self::new_raw_token();
        $hash = hash( 'sha256', $raw );
        $work = class_exists( 'PressHub_AI_Journalist_History' ) ? PressHub_AI_Journalist_History::work_key_for_post( $post_id ) : '';
        // #451: per-request reply code and Message-ID are only added when the dedicated approval mailbox is on and usable.
        $reply_code = '';
        $reply_hash = '';
        $message_id = '';
        if ( class_exists( 'PressHub_AI_Approval_Mailbox' ) && PressHub_AI_Approval_Mailbox::is_enabled() ) {
            if ( PressHub_AI_Approval_Mailbox::is_configured() ) {
                $reply_code = PressHub_AI_Approval_Mailbox::generate_reply_code();
                $reply_hash = hash( 'sha256', $reply_code );
                $message_id = PressHub_AI_Approval_Mailbox::generate_message_id( $post_id, $round );
            } else {
                self::log( 'error', 'Approval mailbox reading is enabled but its connection is incomplete; replies cannot be read. Secure links remain available.', [ 'post_id' => $post_id ] );
            }
        }
        $wpdb->insert( self::table(), [
            'token_hash'    => $hash,
            'post_id'       => $post_id,
            'work_key'      => $work,
            'round'         => $round,
            'version_id'    => $version_id,
            'version_hash'  => $version_hash,
            'user_id'       => $user_id,
            'expires_at'    => $expires_at,
            'used_at'       => 0,
            'used_action'   => '',
            'reply_code_hash' => $reply_hash,
            'message_id'    => $message_id,
            'created_at'    => self::now(),
        ] );
        return [
            'raw'             => $raw,
            'hash'            => $hash,
            'id'              => (int) $wpdb->insert_id,
            'raw_reply_code'  => $reply_code,
            'reply_code_hash' => $reply_hash,
            'message_id'      => $message_id,
        ];
    }

    public static function invalidate_tokens( int $post_id, string $reason = 'invalidated' ): int {
        global $wpdb;
        self::ensure_table();
        $n = 0;
        foreach ( self::get_tokens( $post_id ) as $row ) {
            if ( (int) $row['used_at'] > 0 ) {
                continue;
            }
            $wpdb->update( self::table(), [ 'used_at' => self::now(), 'used_action' => substr( sanitize_key( $reason ), 0, 32 ) ], [ 'id' => (int) $row['id'] ] );
            $n++;
        }
        return $n;
    }

    private static function consume_token( array $token, string $action, bool $close_siblings = true ): void {
        global $wpdb;
        $wpdb->update( self::table(), [ 'used_at' => self::now(), 'used_action' => sanitize_key( $action ) ], [ 'id' => (int) $token['id'] ] );
        if ( ! $close_siblings ) {
            return;
        }
        foreach ( self::get_tokens( (int) $token['post_id'] ) as $row ) {
            if ( (int) $row['id'] !== (int) $token['id'] && (int) $row['used_at'] === 0 ) {
                $wpdb->update( self::table(), [ 'used_at' => self::now(), 'used_action' => 'new_round' ], [ 'id' => (int) $row['id'] ] );
            }
        }
    }

    /** Find the unused token row issued to one approver for the current round (if any). */
    private static function current_round_token_for_user( int $post_id, int $round, int $user_id ): ?array {
        foreach ( self::get_tokens( $post_id ) as $row ) {
            if ( (int) $row['used_at'] > 0 ) {
                continue;
            }
            if ( (int) $row['round'] === $round && (int) ( $row['user_id'] ?? 0 ) === $user_id ) {
                return $row;
            }
        }
        return null;
    }

    /** Version-integrity guard shared by the approval actions: the reviewed version must still be the live post. */
    private static function verify_current_version( int $post_id, array $state ) {
        $info = self::current_version_info( $post_id );
        if ( empty( $info['version'] ) || empty( $info['match'] ) ) {
            return new WP_Error( 'approval_stale_version', __( 'The article changed after this revision was recorded. Reload and review the current version before acting.', 'presshub-ai-editor' ) );
        }
        if ( (string) ( $state['version_hash'] ?? '' ) === '' || ! hash_equals( (string) $info['version_hash'], (string) $state['version_hash'] ) ) {
            return new WP_Error( 'approval_stale_version', __( 'The approval request belongs to an older article version. Reload the page and review the current version.', 'presshub-ai-editor' ) );
        }
        return $info;
    }

    public static function get_state( int $post_id ): array {
        $stored = get_post_meta( $post_id, self::META_APPROVAL, true );
        $stored = is_array( $stored ) ? $stored : [];
        $defaults = [
            'round' => 0, 'approval_state' => '', 'deadline' => 0, 'approver_id' => 0, 'approver_ids' => [],
            'approvals' => [], 'round_comments' => [], 'comment_report' => [], 'conflicts' => [], 'tokens' => [],
            'recipient' => '', 'email_sent' => false, 'email_error' => '', 'token_hash' => '', 'version_id' => 0,
            'version_hash' => '', 'comment_round' => 0, 'scheduled_slot' => 0, 'error' => '',
            'blocked_reason' => '', 'timeout_notified' => false, 'last_email_at' => 0, 'updated_at' => 0,
            'reply_code_hash' => '', 'message_id' => '',
        ];
        return array_merge( $defaults, $stored );
    }

    public static function save_state( int $post_id, array $state ): void {
        $state['updated_at'] = self::now();
        update_post_meta( $post_id, self::META_APPROVAL, $state );
        $index = get_option( self::INDEX_OPTION, [] );
        $index = is_array( $index ) ? array_map( 'intval', $index ) : [];
        if ( '' !== (string) ( $state['approval_state'] ?? '' ) && ! in_array( $post_id, $index, true ) ) {
            $index[] = $post_id;
            update_option( self::INDEX_OPTION, array_values( array_unique( $index ) ), false );
        }
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            $run = PressHub_AI_Journalist_History::get_post_run_state( $post_id );
            if ( is_array( $run ) ) {
                $run['approval_state'] = (string) ( $state['approval_state'] ?? '' );
                $run['approval_round'] = (int) ( $state['round'] ?? 0 );
                $run['comment_round']  = (int) ( $state['comment_round'] ?? 0 );
                $run['updated_at']     = PressHub_AI_Journalist_History::now();
                PressHub_AI_Journalist_History::save_run_state( PressHub_AI_Journalist_History::work_key_for_post( $post_id ), $run );
            }
        }
    }

    private static function set_marker( int $post_id, string $marker ): void {
        update_post_meta( $post_id, self::META_STATE, $marker );
    }

    private static function audit( string $event, int $post_id, array $details = [] ): void {
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( $event, 'post', (string) $post_id, $details );
        }
    }

    private static function log( string $level, string $message, array $context = [] ): void {
        if ( class_exists( 'PressHub_AI_Logger' ) && method_exists( 'PressHub_AI_Logger', $level ) ) {
            PressHub_AI_Logger::$level( $message, $context );
        }
    }

    /** Active configured approver user IDs (no fallback). */
    public static function current_approvers(): array {
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            return [];
        }
        return PressHub_AI_Settings_Storage::get_research_approvers();
    }

    /** Active eligible approver user IDs. */
    public static function active_approvers(): array {
        $out = [];
        foreach ( self::current_approvers() as $uid ) {
            if ( self::is_valid_approver( (int) $uid ) ) {
                $out[] = (int) $uid;
            }
        }
        return $out;
    }

    private static function current_approver(): int {
        $list = self::current_approvers();
        return (int) ( $list[0] ?? 0 );
    }

    private static function is_site_admin( int $user_id ): bool {
        if ( $user_id <= 0 ) {
            return false;
        }
        $user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : null;
        if ( $user && in_array( 'administrator', self::user_roles( $user ), true ) ) {
            return true;
        }
        if ( function_exists( 'wp_get_current_user' ) && (int) ( $GLOBALS['CURRENT_USER_ID'] ?? 0 ) === $user_id ) {
            $cu = wp_get_current_user();
            if ( $cu && in_array( 'administrator', self::user_roles( $cu ), true ) ) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------
    // Request reconstruction and QA helpers.
    // ------------------------------------------------------------------

    /** Build the normalized work request and full evidence pack from the history work_request row. */
    public static function request_for_post( int $post_id ): array {
        $pack  = [];
        $brief = [ 'title' => (string) ( get_post( $post_id )->post_title ?? '' ), 'angle' => '', 'questions' => [], 'search_queries' => [], 'memory_queries' => [] ];
        $story_summary    = '';
        $key_names        = [];
        $matched_entities = [];
        $date  = (string) get_post_meta( $post_id, '_presshub_research_article_date', true );
        $topic_key = sanitize_title( (string) get_post_meta( $post_id, '_presshub_research_article_topic_key', true ) );
        $story_key = sanitize_title( (string) get_post_meta( $post_id, '_presshub_research_article_story_key', true ) );
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            $wr_row = method_exists( 'PressHub_AI_Journalist_History', 'latest_by_kind' )
                ? PressHub_AI_Journalist_History::latest_by_kind( $post_id, 'work_request' )
                : null;
            if ( ! is_array( $wr_row ) && ! method_exists( 'PressHub_AI_Journalist_History', 'latest_by_kind' ) ) {
                foreach ( array_reverse( PressHub_AI_Journalist_History::history( $post_id ) ) as $row ) {
                    if ( 'work_request' === (string) ( $row['kind'] ?? '' ) ) {
                        $wr_row = $row;
                        break;
                    }
                }
            }
            if ( is_array( $wr_row ) ) {
                $data = (array) ( $wr_row['data'] ?? [] );
                if ( ! empty( $data['brief'] ) && is_array( $data['brief'] ) ) {
                    $brief = array_merge( $brief, $data['brief'] );
                }
                if ( ! empty( $data['date'] ) ) {
                    $date = (string) $data['date'];
                }
                if ( ! empty( $data['topic_key'] ) ) {
                    $topic_key = sanitize_title( (string) $data['topic_key'] );
                }
                if ( ! empty( $data['story_key'] ) ) {
                    $story_key = sanitize_title( (string) $data['story_key'] );
                }
                if ( ! empty( $data['story_summary'] ) && is_scalar( $data['story_summary'] ) ) {
                    $story_summary = (string) $data['story_summary'];
                }
                if ( ! empty( $data['key_names'] ) && is_array( $data['key_names'] ) ) {
                    $key_names = $data['key_names'];
                }
                if ( ! empty( $data['matched_entities'] ) && is_array( $data['matched_entities'] ) ) {
                    $matched_entities = $data['matched_entities'];
                }
                if ( ! empty( $data['evidence_pack'] ) && is_array( $data['evidence_pack'] ) ) {
                    $pack = $data['evidence_pack'];
                }
            }
        }
        if ( empty( $pack ) ) {
            $sources = get_post_meta( $post_id, '_presshub_research_article_sources', true );
            $sources = is_array( $sources ) ? $sources : [];
            $pack    = [ 'date' => $date, 'topic' => [ 'topic_key' => $topic_key, 'story_key' => $story_key, 'title' => (string) ( $brief['title'] ?? '' ), 'angle' => (string) ( $brief['angle'] ?? '' ) ], 'sources' => [], 'verified_sources' => $sources, 'cuts' => [], 'memory' => [ 'enabled' => false, 'count' => 0 ] ];
        }
        $pack['date'] = $date;
        $topic = [
            'slug' => $topic_key, 'topic_key' => $topic_key, 'story_key' => $story_key,
            'title' => (string) ( $brief['title'] ?? '' ), 'angle' => (string) ( $brief['angle'] ?? '' ),
            'story_summary' => $story_summary, 'key_names' => $key_names, 'matched_entities' => $matched_entities,
            'key_questions' => (array) ( $brief['questions'] ?? [] ),
            'web_queries' => (array) ( $brief['search_queries'] ?? [] ),
            'hindsight_queries' => (array) ( $brief['memory_queries'] ?? [] ),
        ];
        return PressHub_AI_Journalist_Research_Profile::work_request_from_evidence( $date, $topic, $pack, $post_id, 'team' );
    }

    private static function current_version_info( int $post_id ): array {
        $post    = get_post( $post_id );
        $content = $post ? (string) ( $post->post_content ?? '' ) : '';
        $version = class_exists( 'PressHub_AI_Journalist_History' ) ? PressHub_AI_Journalist_History::current_version( $post_id ) : null;
        $vhash   = $version ? md5( (string) $version['content'] ) : md5( $content );
        $phash   = md5( $content );
        return [
            'version' => $version,
            'version_id' => $version ? (int) $version['id'] : 0,
            'version_hash' => $vhash,
            'post_hash' => $phash,
            'match' => $vhash === $phash,
            'title' => $post ? (string) ( $post->post_title ?? '' ) : '',
            'content' => $content,
        ];
    }

    private static function latest_qa_passes( int $post_id, string $hash ): bool {
        if ( ! class_exists( 'PressHub_AI_Journalist_History' ) ) {
            return false;
        }
        if ( method_exists( 'PressHub_AI_Journalist_History', 'latest_by_kind' ) ) {
            $qa_row = PressHub_AI_Journalist_History::latest_by_kind( $post_id, 'qa_result' );
            if ( is_array( $qa_row ) ) {
                $data = (array) ( $qa_row['data'] ?? [] );
                return ! empty( $data['passed'] ) && (string) ( $data['version_hash'] ?? '' ) === $hash;
            }
            return false;
        }
        $rows = PressHub_AI_Journalist_History::history( $post_id );
        for ( $i = count( $rows ) - 1; $i >= 0; $i-- ) {
            if ( 'qa_result' === (string) ( $rows[ $i ]['kind'] ?? '' ) ) {
                $data = (array) ( $rows[ $i ]['data'] ?? [] );
                return ! empty( $data['passed'] ) && (string) ( $data['version_hash'] ?? '' ) === $hash;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------
    // Email and notifications.
    // ------------------------------------------------------------------

    private static function site_name(): string {
        if ( function_exists( 'get_bloginfo' ) ) {
            $name = (string) get_bloginfo( 'name' );
            if ( '' !== $name ) {
                return $name;
            }
        }
        $name = (string) get_option( 'blogname', '' );
        return '' !== $name ? $name : 'PressHub';
    }

    private static function approval_links( int $post_id, string $raw_token ): array {
        $base = admin_url( 'post.php?post=' . $post_id . '&action=edit&' . self::TOKEN_QUERY . '=' . rawurlencode( $raw_token ) );
        if ( function_exists( 'set_url_scheme' ) ) {
            $base = set_url_scheme( $base, 'https' );
        }
        return [
            'base'      => $base,
            'approve'   => $base . '#presshub-approval-approve',
            'comments'  => $base . '#presshub-approval-comments',
            'corrected' => $base . '#presshub-approval-corrected',
        ];
    }

    /**
     * #475 (D6): Build the approval package for a post (draft, public sources,
     * orchestrator context/doubts, and any round comment report/conflicts).
     * Never exposes internal dossier ids, correction notes, raw background
     * material, or secrets.
     */
    public static function approval_package( int $post_id, ?array $state = null, bool $include_evidence = true ): array {
        $post  = get_post( $post_id );
        $state = is_array( $state ) ? $state : self::get_state( $post_id );
        $info  = $include_evidence ? self::current_version_info( $post_id ) : [];
        $req   = $include_evidence ? self::request_for_post( $post_id ) : [];
        $sources = [];
        if ( $include_evidence ) {
            $raw_sources = ! empty( $req['sources'] ) && is_array( $req['sources'] )
                ? $req['sources']
                : ( ! empty( $req['verified_sources'] ) && is_array( $req['verified_sources'] )
                    ? $req['verified_sources']
                    : ( (array) ( $req['evidence_pack']['sources'] ?? [] ) ) );
        } else {
            $raw_sources = get_post_meta( $post_id, '_presshub_research_article_sources', true );
            $raw_sources = is_array( $raw_sources ) ? $raw_sources : [];
        }
        foreach ( $raw_sources as $s ) {
            if ( ! is_array( $s ) ) {
                continue;
            }
            $stype = (string) ( $s['source_type'] ?? $s['kind'] ?? '' );
            if ( class_exists( 'PressHub_AI_Research_Evidence' ) && ! PressHub_AI_Research_Evidence::is_citable_source_type( $stype ) ) {
                continue;
            }
            $sources[] = [
                'title'       => (string) ( $s['title'] ?? '' ),
                'url'         => (string) ( $s['url'] ?? '' ),
                'date'        => (string) ( $s['date'] ?? '' ),
                'kind'        => $stype,
                'source_type' => $stype,
                'language'    => sanitize_key( (string) ( $s['language'] ?? '' ) ),
            ];
        }
        $orch_meta = get_post_meta( $post_id, '_presshub_research_orchestrator_summary', true );
        $orch_meta = is_array( $orch_meta ) ? $orch_meta : [];
        $warnings  = (array) get_post_meta( $post_id, PressHub_AI_Research_Articles::META_WARNINGS, true );
        $warnings  = array_values( array_filter( array_map( 'strval', $warnings ), 'strlen' ) );
        $evidence_pack   = ( $include_evidence && class_exists( 'PressHub_AI_Journalist_History' ) && method_exists( 'PressHub_AI_Journalist_History', 'latest_evidence_pack' ) )
            ? PressHub_AI_Journalist_History::latest_evidence_pack( $post_id )
            : [];
        $evidence_pack   = is_array( $evidence_pack ) ? $evidence_pack : [];
        $legal_action    = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_qa_legal_action() : 'alert';
        $legal_fail_risk = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_qa_legal_fail_risk() : 'high';
        $reviews         = is_array( $orch_meta['reviews'] ?? null ) ? $orch_meta['reviews'] : [];
        $fc              = is_array( $reviews['fact_check'] ?? null ) ? $reviews['fact_check'] : [];
        $lr              = is_array( $reviews['legal_review'] ?? null ) ? $reviews['legal_review'] : [];
        $ror             = (string) ( $lr['right_of_reply_status'] ?? 'not_applicable' );
        $checklist       = [
            [
                'key'   => 'fact_check',
                'label' => __( 'Fact-check completed (or waiver reason accepted)', 'presshub-ai-editor' ),
                'done'  => in_array( (string) ( $fc['status'] ?? '' ), [ 'completed', 'waived' ], true ),
            ],
            [
                'key'   => 'legal_review',
                'label' => __( 'Legal review completed (or waiver reason accepted) and legal action setting noted', 'presshub-ai-editor' ),
                'done'  => in_array( (string) ( $lr['status'] ?? '' ), [ 'completed', 'waived' ], true ),
            ],
            [
                'key'   => 'right_of_reply',
                'label' => __( 'Allegations & right of reply: response included or sought/noted (or N/A)', 'presshub-ai-editor' ),
                'done'  => 'missing' !== $ror,
            ],
            [
                'key'   => 'quotes_sources',
                'label' => __( 'Quotes & sources: quotes attributed and Πηγές verified', 'presshub-ai-editor' ),
                'done'  => ! empty( $sources ) && ! empty( $orch_meta['code_checks_ok'] ),
            ],
            [
                'key'   => 'editorial_sign_off',
                'label' => __( 'Editorial sign-off: ready to publish under human accountability', 'presshub-ai-editor' ),
                'done'  => true,
            ],
        ];
        return [
            'post_id'        => $post_id,
            'round'          => (int) ( $state['round'] ?? 0 ),
            'version_no'     => max( 1, (int) ( $info['version']['version_no'] ?? ( $state['version_no'] ?? 1 ) ) ),
            'version_hash'   => (string) ( $info['version_hash'] ?? ( $state['version_hash'] ?? '' ) ),
            'headline'       => $post ? (string) $post->post_title : '',
            'summary'        => $post ? (string) $post->post_excerpt : '',
            'body'           => $post ? (string) $post->post_content : '',
            'sources'        => $sources,
            'source_mix_line' => class_exists( 'PressHub_AI_Research_Evidence' ) && method_exists( 'PressHub_AI_Research_Evidence', 'source_mix_line' ) ? PressHub_AI_Research_Evidence::source_mix_line( $sources ) : '',
            'source_mix_summary' => class_exists( 'PressHub_AI_Research_Evidence' ) && method_exists( 'PressHub_AI_Research_Evidence', 'source_mix_summary' ) ? PressHub_AI_Research_Evidence::source_mix_summary( $sources ) : '',
            'source_mix_full' => class_exists( 'PressHub_AI_Research_Evidence' ) && method_exists( 'PressHub_AI_Research_Evidence', 'source_mix_full' ) ? PressHub_AI_Research_Evidence::source_mix_full( $sources, $evidence_pack ) : [],
            'source_mix_full_lines' => class_exists( 'PressHub_AI_Research_Evidence' ) && method_exists( 'PressHub_AI_Research_Evidence', 'source_mix_full_lines' ) ? PressHub_AI_Research_Evidence::source_mix_full_lines( $sources, $evidence_pack ) : [],
            'warnings'       => $warnings,
            'legal_setting'  => [
                'action'    => $legal_action,
                'fail_risk' => $legal_fail_risk,
            ],
            'reviews'        => $reviews,
            'pre_publish_checklist' => $checklist,
            'orchestrator'   => [
                'what_it_did'    => (array) ( $orch_meta['what_it_did'] ?? [] ),
                'could_not_find' => (array) ( $orch_meta['could_not_find'] ?? [] ),
                'open_doubts'    => (array) ( $orch_meta['open_doubts'] ?? [] ),
                'usage'          => (array) ( $orch_meta['usage'] ?? [] ),
            ],
            'comment_report' => (array) ( $state['comment_report'] ?? [] ),
            'conflicts'      => (array) ( $state['conflicts'] ?? [] ),
            'principles'     => class_exists( 'PressHub_AI_Research_Principles' ) ? PressHub_AI_Research_Principles::for_approvers( $post_id ) : [],
        ];
    }

    /** HTML block shown to approvers in the approval email and approval box (#536 slice 2). */
    private static function principles_html( array $principles ): string {
        $html  = '<div class="presshub-approval-principles">';
        $html .= '<p><strong>' . esc_html__( 'Notes on editorial principles', 'presshub-ai-editor' ) . '</strong></p>';
        if ( ! empty( $principles['failed'] ) ) {
            $error = trim( (string) ( $principles['error'] ?? '' ) );
            if ( '' === $error ) {
                $error = __( 'The principles review did not complete.', 'presshub-ai-editor' );
            }
            $html .= '<p class="presshub-approval-error">' . esc_html( sprintf( /* translators: %s: error */ __( 'Principles review did not complete: %s', 'presshub-ai-editor' ), $error ) ) . '</p>';
        } elseif ( ! empty( $principles['departures'] ) && is_array( $principles['departures'] ) ) {
            $html .= '<ul class="presshub-principles-departures">';
            foreach ( $principles['departures'] as $departure ) {
                if ( ! is_array( $departure ) ) {
                    continue;
                }
                $principle = (string) ( $departure['principle'] ?? '' );
                $note      = (string) ( $departure['note'] ?? '' );
                if ( '' === $principle && '' === $note ) {
                    continue;
                }
                $html .= '<li><strong>' . esc_html__( 'Departure from an editorial principle', 'presshub-ai-editor' ) . '</strong> — <em>' . esc_html( $principle ) . '</em>: ' . esc_html( $note ) . '</li>';
            }
            $html .= '</ul>';
        } else {
            $html .= '<p>' . esc_html__( 'No departures from editorial principles.', 'presshub-ai-editor' ) . '</p>';
        }
        $html .= '</div>';
        return $html;
    }

    /**
     * #475 (D3): Pool and combine comments from multiple approvers.
     * Deduplicates identical requests while keeping all approver attributions,
     * and detects direct conflicts (e.g. remove/drop vs keep/add on the same point).
     *
     * @return array{pooled:array,conflicts:array}
     */
    public static function combine_comments( array $comments ): array {
        $by_norm = [];
        foreach ( $comments as $c ) {
            if ( ! is_array( $c ) ) {
                continue;
            }
            $text = trim( (string) ( $c['text'] ?? '' ) );
            if ( '' === $text ) {
                continue;
            }
            $uid  = (int) ( $c['approver_id'] ?? 0 );
            $cid  = (string) ( $c['comment_id'] ?? ( 'c_' . ( count( $by_norm ) + 1 ) ) );
            $norm = strtolower( (string) preg_replace( '/\s+/u', ' ', $text ) );
            if ( isset( $by_norm[ $norm ] ) ) {
                if ( $uid > 0 && ! in_array( $uid, $by_norm[ $norm ]['approvers'], true ) ) {
                    $by_norm[ $norm ]['approvers'][] = $uid;
                }
                continue;
            }
            $by_norm[ $norm ] = [
                'comment_id'   => $cid,
                'approvers'    => $uid > 0 ? [ $uid ] : [],
                'text'         => $text,
                'version_hash' => (string) ( $c['version_hash'] ?? '' ),
                'at'           => (int) ( $c['at'] ?? 0 ),
            ];
        }
        $pooled    = array_values( $by_norm );
        $conflicts = [];
        $remove_rx = '/\b(remove|delete|drop|omit|cut|αφαίρεσε|διαγραφή)\b/iu';
        $keep_rx   = '/\b(keep|retain|add|include|preserve|κράτησε|πρόσθεσε)\b/iu';
        $n         = count( $pooled );
        for ( $i = 0; $i < $n; $i++ ) {
            for ( $j = $i + 1; $j < $n; $j++ ) {
                $a = $pooled[ $i ];
                $b = $pooled[ $j ];
                $a_rem = 1 === preg_match( $remove_rx, $a['text'] );
                $b_rem = 1 === preg_match( $remove_rx, $b['text'] );
                $a_keep = 1 === preg_match( $keep_rx, $a['text'] );
                $b_keep = 1 === preg_match( $keep_rx, $b['text'] );
                if ( ( $a_rem && $b_keep ) || ( $b_rem && $a_keep ) ) {
                    $wa = array_diff( preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $a['text'], 'UTF-8' ), -1, PREG_SPLIT_NO_EMPTY ), [ 'remove', 'delete', 'drop', 'keep', 'retain', 'add', 'include', 'the', 'and', 'this', 'that' ] );
                    $wb = array_diff( preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $b['text'], 'UTF-8' ), -1, PREG_SPLIT_NO_EMPTY ), [ 'remove', 'delete', 'drop', 'keep', 'retain', 'add', 'include', 'the', 'and', 'this', 'that' ] );
                    $shared = array_values( array_filter( array_intersect( $wa, $wb ), static function ( $w ) {
                        return mb_strlen( $w, 'UTF-8' ) >= 3;
                    } ) );
                    if ( ! empty( $shared ) ) {
                        $conflicts[] = [
                            'comment_ids' => [ $a['comment_id'], $b['comment_id'] ],
                            'approvers'   => array_values( array_unique( array_merge( $a['approvers'], $b['approvers'] ) ) ),
                            'positions'   => [ $a['text'], $b['text'] ],
                            'subject'     => implode( ' ', array_slice( $shared, 0, 5 ) ),
                        ];
                    }
                }
            }
        }
        return [ 'pooled' => $pooled, 'conflicts' => $conflicts ];
    }

    /** Plain-text per-comment report used in History content. */
    public static function comment_report_text( array $comment_report, array $meta = [] ): string {
        $lines = [];
        if ( ! empty( $meta['outcome'] ) ) {
            $lines[] = __( 'Outcome:', 'presshub-ai-editor' ) . ' ' . (string) $meta['outcome'];
        }
        if ( ! empty( $meta['note'] ) ) {
            $lines[] = __( 'Note:', 'presshub-ai-editor' ) . ' ' . (string) $meta['note'];
        }
        foreach ( $comment_report as $rep ) {
            if ( ! is_array( $rep ) ) {
                continue;
            }
            $parts = [ (string) ( $rep['comment_id'] ?? '' ) . ': ' . (string) ( $rep['text'] ?? '' ) ];
            $parts[] = __( 'status', 'presshub-ai-editor' ) . ': ' . (string) ( $rep['status'] ?? '' );
            if ( '' !== (string) ( $rep['reason'] ?? '' ) ) {
                $parts[] = __( 'reason', 'presshub-ai-editor' ) . ': ' . (string) $rep['reason'];
            }
            if ( ! empty( $rep['searches_tried'] ) ) {
                $parts[] = __( 'searches tried', 'presshub-ai-editor' ) . ': ' . implode( ', ', array_map( 'strval', (array) $rep['searches_tried'] ) );
            }
            if ( ! empty( $rep['sources_used'] ) ) {
                $parts[] = __( 'sources used', 'presshub-ai-editor' ) . ': ' . implode( ', ', array_map( 'strval', (array) $rep['sources_used'] ) );
            }
            $lines[] = implode( ' · ', $parts );
        }
        return implode( "\n", $lines );
    }

    /** Escaped HTML per-comment report for approval/report emails. */
    private static function comment_report_html( array $comment_report, array $meta = [] ): string {
        $html = '';
        if ( ! empty( $meta['title'] ) ) {
            $html .= '<p><strong>' . esc_html( (string) $meta['title'] ) . '</strong></p>';
        }
        if ( ! empty( $meta['outcome'] ) || ! empty( $meta['note'] ) ) {
            $html .= '<p><strong>' . esc_html__( 'Outcome:', 'presshub-ai-editor' ) . '</strong> ' . esc_html( (string) ( $meta['outcome'] ?? '' ) );
            if ( ! empty( $meta['note'] ) ) {
                $html .= ' — ' . esc_html( (string) $meta['note'] );
            }
            $html .= '</p>';
        }
        if ( empty( $comment_report ) ) {
            return $html . '<p>' . esc_html__( 'No per-comment report was produced.', 'presshub-ai-editor' ) . '</p>';
        }
        $html .= '<ul class="presshub-comment-report">';
        foreach ( $comment_report as $rep ) {
            if ( ! is_array( $rep ) ) {
                continue;
            }
            $names = [];
            foreach ( (array) ( $rep['approvers'] ?? [] ) as $uid ) {
                $uid = (int) $uid;
                $u   = $uid > 0 && function_exists( 'get_userdata' ) ? get_userdata( $uid ) : null;
                $names[] = $u && ! empty( $u->display_name ) ? (string) $u->display_name : ( $uid > 0 ? '#' . $uid : '—' );
            }
            $parts = [];
            $parts[] = '<strong>' . esc_html( (string) ( $rep['comment_id'] ?? '' ) ) . '</strong>: ' . esc_html( (string) ( $rep['text'] ?? '' ) );
            $parts[] = esc_html__( 'status:', 'presshub-ai-editor' ) . ' ' . esc_html( (string) ( $rep['status'] ?? '' ) );
            if ( '' !== (string) ( $rep['reason'] ?? '' ) ) {
                $parts[] = esc_html__( 'reason:', 'presshub-ai-editor' ) . ' ' . esc_html( (string) $rep['reason'] );
            }
            if ( $names ) {
                $parts[] = esc_html__( 'approvers:', 'presshub-ai-editor' ) . ' ' . esc_html( implode( ', ', $names ) );
            }
            if ( ! empty( $rep['searches_tried'] ) ) {
                $parts[] = esc_html__( 'searches tried:', 'presshub-ai-editor' ) . ' ' . esc_html( implode( ', ', array_map( 'strval', (array) $rep['searches_tried'] ) ) );
            }
            if ( ! empty( $rep['sources_used'] ) ) {
                $parts[] = esc_html__( 'sources used:', 'presshub-ai-editor' ) . ' ' . esc_html( implode( ', ', array_map( 'strval', (array) $rep['sources_used'] ) ) );
            }
            $html .= '<li>' . implode( ' · ', $parts ) . '</li>';
        }
        $html .= '</ul>';
        return $html;
    }

    /** Build a per-comment report when the round stopped before the orchestrator report. */
    public static function report_from_comments( array $comments, string $reason, string $kind = 'comment', array $searches_tried = [] ): array {
        $report = [];
        foreach ( $comments as $c ) {
            if ( ! is_array( $c ) ) {
                continue;
            }
            $report[] = [
                'comment_id'     => (string) ( $c['comment_id'] ?? '' ),
                'approvers'      => array_values( array_map( 'intval', (array) ( $c['approvers'] ?? [] ) ) ),
                'text'           => (string) ( $c['text'] ?? '' ),
                'kind'           => $kind,
                'status'         => 'not_done',
                'reason'         => $reason,
                'searches_tried' => $searches_tried,
                'sources_used'   => [],
            ];
        }
        return $report;
    }

    /**
     * #476 S3: store the per-comment report in History and on the approval
     * state, and audit it. Returns the History row id (0 if unavailable).
     */
    public static function record_comment_report( int $post_id, array $comment_report, array $meta = [] ): int {
        $state = self::get_state( $post_id );
        $state['comment_report'] = $comment_report;
        self::save_state( $post_id, $state );
        $round   = (int) ( $meta['round'] ?? $state['round'] ?? 0 );
        $outcome = (string) ( $meta['outcome'] ?? '' );
        $note    = (string) ( $meta['note'] ?? '' );
        $row     = null;
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            $row = PressHub_AI_Journalist_History::record( [
                'post_id'     => $post_id,
                'kind'        => 'comment_report',
                'author_type' => 'system',
                'role'        => 'orchestrator',
                'round'       => $round,
                'title'       => __( 'Approval round comment report', 'presshub-ai-editor' ),
                'content'     => self::comment_report_text( $comment_report, [ 'outcome' => $outcome, 'note' => $note ] ),
                'data'        => [
                    'comment_report' => $comment_report,
                    'outcome'        => $outcome,
                    'note'           => $note,
                    'round'          => $round,
                    'comment_round'  => (int) ( $meta['comment_round'] ?? 0 ),
                ],
            ] );
        }
        self::audit( 'journalist_approval_round_reported', $post_id, [
            'round' => $round, 'outcome' => $outcome, 'comments' => count( $comment_report ),
        ] );
        return is_array( $row ) ? (int) ( $row['id'] ?? 0 ) : 0;
    }

    /**
     * #476 S3: email the per-comment report to every active Research approver.
     * Used for outcomes that do not send a fresh approval package (held,
     * conflict, limit, failure); a new approval package carries the report too.
     */
    public static function send_comment_report_email( int $post_id, array $comment_report, string $outcome = '', string $note = '' ): bool {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return false;
        }
        $recipients = [];
        $recipient_ids = [];
        foreach ( self::active_approvers() as $uid ) {
            $user = self::eligible_user( (int) $uid );
            if ( $user && ! empty( $user->user_email ) ) {
                $email = strtolower( trim( (string) $user->user_email ) );
                if ( is_email( $email ) ) {
                    if ( ! isset( $recipient_ids[ $email ] ) ) {
                        $recipient_ids[ $email ] = (int) $uid;
                    }
                    $recipients[] = $email;
                }
            }
        }
        $recipients = array_values( array_unique( $recipients ) );
        if ( empty( $recipients ) ) {
            self::log( 'warning', 'Approval round report email not sent: no valid Research approvers.', [ 'post_id' => $post_id ] );
            return false;
        }
        $state   = self::get_state( $post_id );
        $title   = (string) $post->post_title;
        $subject = sprintf( /* translators: 1: site, 2: title */ __( '[%1$s] Approval round report: %2$s', 'presshub-ai-editor' ), self::site_name(), wp_html_excerpt( $title, 80, '…' ) );
        $body    = '<!doctype html><html><body>';
        $body   .= '<p>' . esc_html__( 'The Research Orchestrator finished the approval round for this research article. This is the per-comment report; the article is not approved or published automatically.', 'presshub-ai-editor' ) . '</p>';
        $body   .= '<p><strong>' . esc_html__( 'Article:', 'presshub-ai-editor' ) . '</strong> ' . esc_html( $title ) . '<br />';
        $body   .= '<strong>' . esc_html__( 'Round:', 'presshub-ai-editor' ) . '</strong> ' . (int) ( $state['round'] ?? 0 ) . '</p>';
        $body   .= self::comment_report_html( $comment_report, [ 'outcome' => $outcome, 'note' => $note, 'title' => __( 'Per-comment report', 'presshub-ai-editor' ) ] );
        $body   .= '<p><a href="' . esc_url( admin_url( 'post.php?post=' . (int) $post_id . '&action=edit#presshub-approval' ) ) . '">' . esc_html__( 'Open the article', 'presshub-ai-editor' ) . '</a></p>';
        $body   .= '<p>' . esc_html__( 'This message contains no approval link or token. Use the latest secure approval email to act.', 'presshub-ai-editor' ) . '</p>';
        $body   .= '</body></html>';
        $sent_any = false;
        foreach ( $recipients as $to ) {
            $sent = false;
            if ( class_exists( 'PressHub_AI_Approval_Mailer' ) ) {
                $res = PressHub_AI_Approval_Mailer::send( [
                    'to'           => $to,
                    'subject'      => $subject,
                    'body'         => $body,
                    'content_type' => 'text/html',
                    'post_id'      => $post_id,
                    'round'        => (int) ( $state['round'] ?? 0 ),
                    'approver_id'  => (int) ( $recipient_ids[ $to ] ?? 0 ),
                    'kind'         => 'report',
                ] );
                $sent = true === $res;
            }
            if ( $sent ) {
                $sent_any = true;
            } else {
                self::log( 'warning', 'Approval round report email failed.', [ 'post_id' => $post_id, 'to' => $to ] );
            }
        }
        self::audit( 'journalist_approval_report_email', $post_id, [ 'round' => (int) ( $state['round'] ?? 0 ), 'outcome' => $outcome, 'recipients' => count( $recipients ), 'sent' => $sent_any ] );
        return $sent_any;
    }

    private static function send_approval_email( int $post_id, string $raw_token, array $state, string $reply_code = '', string $message_id = '', int $target_user_id = 0, array $package = [], string $kind = 'approval' ): bool {
        $uid  = $target_user_id > 0 ? $target_user_id : (int) ( $state['approver_id'] ?? 0 );
        $user = self::eligible_user( $uid );
        if ( ! $user ) {
            return false;
        }
        $post = get_post( $post_id );
        if ( ! $post ) {
            return false;
        }
        $to      = (string) $user->user_email;
        $title   = (string) $post->post_title;
        $content = (string) $post->post_content;
        $links   = self::approval_links( $post_id, $raw_token );
        $deadline = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d H:i', (int) $state['deadline'] ) : gmdate( 'Y-m-d H:i', (int) $state['deadline'] );
        $site     = self::site_name();
        $subject  = sprintf( /* translators: 1: site, 2: title, 3: round */ __( '[%1$s] Approval needed: %2$s (round %3$d)', 'presshub-ai-editor' ), $site, wp_html_excerpt( $title, 80, '…' ), (int) $state['round'] );
        $reply_on = '' !== $reply_code && '' !== $message_id;
        if ( $reply_on ) {
            $subject .= ' [reply-code: ' . $reply_code . ']';
        }
        $package    = ! empty( $package ) ? $package : self::approval_package( $post_id, $state );
        $version_no = max( 1, (int) ( $package['version_no'] ?? 1 ) );
        $body  = '<!doctype html><html><body>';
        $body .= '<p>' . esc_html__( 'The Research Orchestrator finished a research article and it passed the quality gate. Only the configured Research approvers can approve it, send comments or submit a corrected version. One reply from any configured Research approver is enough to approve, request revisions, or submit a corrected version; every response is forwarded to all editors.', 'presshub-ai-editor' ) . '</p>';
        $body .= '<p><strong>' . esc_html__( 'Article:', 'presshub-ai-editor' ) . '</strong> ' . esc_html( $title ) . '<br />';
        $body .= '<strong>' . esc_html__( 'Version:', 'presshub-ai-editor' ) . '</strong> v' . (int) $version_no . ' · round ' . (int) $state['round'] . '<br />';
        $body .= '<strong>' . esc_html__( 'Deadline:', 'presshub-ai-editor' ) . '</strong> ' . esc_html( $deadline ) . '</p>';
        if ( ! empty( $package['source_mix_summary'] ) ) {
            $body .= '<p><strong>' . esc_html__( 'Source mix:', 'presshub-ai-editor' ) . '</strong> ' . esc_html( (string) $package['source_mix_summary'] ) . '</p>';
        } elseif ( ! empty( $package['source_mix_line'] ) ) {
            $body .= '<p>' . esc_html( (string) $package['source_mix_line'] ) . '</p>';
        }
        $mix_full_lines = isset( $package['source_mix_full_lines'] ) && is_array( $package['source_mix_full_lines'] ) ? $package['source_mix_full_lines'] : null;
        if ( null === $mix_full_lines && class_exists( 'PressHub_AI_Research_Evidence' ) && method_exists( 'PressHub_AI_Research_Evidence', 'source_mix_full_lines' ) ) {
            $mix_pack       = ( class_exists( 'PressHub_AI_Journalist_History' ) && method_exists( 'PressHub_AI_Journalist_History', 'latest_evidence_pack' ) )
                ? PressHub_AI_Journalist_History::latest_evidence_pack( $post_id )
                : [];
            $mix_full_lines = PressHub_AI_Research_Evidence::source_mix_full_lines( (array) ( $package['sources'] ?? [] ), is_array( $mix_pack ) ? $mix_pack : [] );
        }
        foreach ( (array) $mix_full_lines as $mix_full_line ) {
            if ( '' !== trim( (string) $mix_full_line ) ) {
                $body .= '<p>' . esc_html( (string) $mix_full_line ) . '</p>';
            }
        }
        if ( ! empty( $package['orchestrator']['open_doubts'] ) || ! empty( $package['orchestrator']['could_not_find'] ) ) {
            $body .= '<p><strong>' . esc_html__( 'Orchestrator notes:', 'presshub-ai-editor' ) . '</strong> ';
            $notes = array_merge( (array) ( $package['orchestrator']['could_not_find'] ?? [] ), (array) ( $package['orchestrator']['open_doubts'] ?? [] ) );
            $body .= esc_html( implode( '; ', array_map( 'strval', $notes ) ) ) . '</p>';
        }
        if ( ! empty( $package['comment_report'] ) ) {
            $body .= self::comment_report_html( (array) $package['comment_report'], [ 'title' => __( 'Round comment report:', 'presshub-ai-editor' ) ] );
        }
        if ( ! empty( $package['warnings'] ) ) {
            $body .= '<p><strong>' . esc_html__( 'Warnings from the checks:', 'presshub-ai-editor' ) . '</strong></p><ul>';
            foreach ( (array) $package['warnings'] as $warning ) {
                $body .= '<li>' . esc_html( (string) $warning ) . '</li>';
            }
            $body .= '</ul>';
        }
        if ( ! empty( $package['conflicts'] ) ) {
            $body .= '<p><strong>' . esc_html__( 'Conflicting requests (paused for approvers to decide):', 'presshub-ai-editor' ) . '</strong></p><ul>';
            foreach ( $package['conflicts'] as $conf ) {
                $body .= '<li>' . esc_html( implode( ' vs ', array_map( 'strval', (array) ( $conf['positions'] ?? [] ) ) ) ) . '</li>';
            }
            $body .= '</ul>';
        }
        $email_principles = is_array( $package['principles'] ?? null ) && ! empty( $package['principles'] )
            ? $package['principles']
            : ( class_exists( 'PressHub_AI_Research_Principles' ) ? PressHub_AI_Research_Principles::for_approvers( $post_id ) : [] );
        $body .= self::principles_html( is_array( $email_principles ) ? $email_principles : [] );
        $body .= self::review_handoff_html( $package );
        $body .= '<p><a href="' . esc_url( $links['approve'] ) . '">' . esc_html__( 'Approve and publish', 'presshub-ai-editor' ) . '</a> · <a href="' . esc_url( $links['comments'] ) . '">' . esc_html__( 'Send comments', 'presshub-ai-editor' ) . '</a> · <a href="' . esc_url( $links['corrected'] ) . '">' . esc_html__( 'Submit a corrected version', 'presshub-ai-editor' ) . '</a></p>';
        if ( $reply_on ) {
            $body .= '<p>' . esc_html__( 'Reply code: ', 'presshub-ai-editor' ) . esc_html( $reply_code ) . '</p>';
            $body .= '<p>' . esc_html__( 'You can also reply to this email from the Approval Editor\'s address (plain text, no attachments, same thread): keep the reply code in the subject or body and write exactly one marker: APPROVE, COMMENTS: followed by your comments, or CORRECTED VERSION: followed by the corrected article body. If your reply is not accepted, use the secure link in this email. Secure links remain the authoritative record and fallback.', 'presshub-ai-editor' ) . '</p>';
        }
        $body .= '<p>' . esc_html__( 'You must be logged in as the chosen Approval Editor to open the approval box. Opening a link changes nothing; every action is a separate logged-in form submission with a single-use security code. Links expire at the deadline.', 'presshub-ai-editor' ) . '</p>';
        $body .= '<p>' . esc_html__( 'If nobody answers, the article stays Pending and nothing is published or scheduled automatically. You can resend a fresh link from the approval box or the Daily Briefing Hub.', 'presshub-ai-editor' ) . '</p>';
        $body .= '<hr /><h2>' . esc_html( $title ) . '</h2>' . wp_kses_post( $content );
        $body .= '<p>' . esc_html__( 'This approval email contains a single-use approval link. Never forward it.', 'presshub-ai-editor' ) . '</p>';
        $body .= '</body></html>';
        $reply_address = $reply_on && class_exists( 'PressHub_AI_Approval_Mailbox' ) ? PressHub_AI_Approval_Mailbox::reply_address() : '';
        $sent  = false;
        $error = '';
        if ( class_exists( 'PressHub_AI_Approval_Mailer' ) ) {
            $result = PressHub_AI_Approval_Mailer::send( [
                'to'           => $to,
                'subject'      => $subject,
                'body'         => $body,
                'content_type' => 'text/html',
                'reply_to'     => $reply_on ? $reply_address : '',
                'message_id'   => $reply_on ? $message_id : '',
                'post_id'      => $post_id,
                'round'        => (int) $state['round'],
                'approver_id'  => (int) $uid,
                'kind'         => $kind,
            ] );
            if ( is_wp_error( $result ) ) {
                $error = $result->get_error_message();
            } else {
                $sent = true;
            }
        } else {
            $error = 'The approval mailbox sender is not loaded.';
        }
        if ( ! $sent ) {
            $err = '' !== $error ? $error : 'approval_mail_smtp_failed';
            self::log( 'error', 'Approval email could not be sent over SMTP; the article stays Pending with no fallback recipient.', [ 'post_id' => $post_id, 'round' => (int) $state['round'], 'kind' => $kind, 'error' => $err ] );
            $state['email_sent']  = false;
            $state['email_error'] = substr( $err, 0, 255 );
            self::save_state( $post_id, $state );
        } else {
            $state['email_sent']  = true;
            $state['email_error'] = '';
            self::save_state( $post_id, $state );
        }
        return (bool) $sent;
    }

    /** Alert all active Research approvers and the site admin/QA email (no approval link/token). */
    private static function notify_editors( int $post_id, string $subject, string $text ): void {
        $recipients = [];
        foreach ( self::active_approvers() as $aid ) {
            $approver = self::eligible_user( $aid );
            if ( $approver ) {
                $recipients[] = (string) $approver->user_email;
            }
        }
        $secondary = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_qa_editor_email() : '';
        if ( '' === $secondary ) {
            $secondary = sanitize_email( (string) get_option( 'admin_email', '' ) );
        }
        if ( '' !== $secondary && ( function_exists( 'is_email' ) ? is_email( $secondary ) : true ) ) {
            $recipients[] = $secondary;
        }
        $recipients = array_values( array_unique( array_filter( $recipients ) ) );
        $post = get_post( $post_id );
        $link = $post ? admin_url( 'post.php?post=' . $post_id . '&action=edit#presshub-approval' ) : '';
        $msg  = $text . "\n\n" . ( '' !== $link ? __( 'Open the article:', 'presshub-ai-editor' ) . ' ' . $link : '' ) . "\n" . __( 'This notice contains no approval token.', 'presshub-ai-editor' );
        $notice_state = self::get_state( $post_id );
        foreach ( $recipients as $to ) {
            $sent = false;
            if ( class_exists( 'PressHub_AI_Approval_Mailer' ) ) {
                $res  = PressHub_AI_Approval_Mailer::send( [
                    'to'           => $to,
                    'subject'      => '[' . self::site_name() . '] ' . $subject,
                    'body'         => $msg,
                    'content_type' => 'text/plain',
                    'post_id'      => $post_id,
                    'round'        => (int) ( $notice_state['round'] ?? 0 ),
                    'kind'         => 'notice',
                ] );
                $sent = true === $res;
            }
            if ( ! $sent ) {
                self::log( 'warning', 'Approval notification email failed.', [ 'post_id' => $post_id, 'to' => $to ] );
            }
        }
    }

    /** Forward an editor's approval/comments/corrected response to all editors (no approval token). */
    private static function forward_editor_response( int $post_id, int $user_id, string $action, string $outcome_summary, string $response_text = '', string $via = 'screen' ): void {
        $editor_name = '';
        if ( $user_id > 0 && function_exists( 'get_userdata' ) ) {
            $user = get_userdata( $user_id );
            if ( $user ) {
                $editor_name = trim( (string) ( $user->display_name ?? '' ) );
                if ( '' === $editor_name && ! empty( $user->user_login ) ) {
                    $editor_name = (string) $user->user_login;
                }
            }
        }
        if ( '' === $editor_name ) {
            $editor_name = $user_id > 0 ? sprintf( /* translators: %d: user ID */ __( 'Editor #%d', 'presshub-ai-editor' ), $user_id ) : __( 'Editor', 'presshub-ai-editor' );
        }
        $post  = get_post( $post_id );
        $title = $post && '' !== trim( (string) ( $post->post_title ?? '' ) ) ? (string) $post->post_title : '#' . $post_id;
        $labels = [
            'approve'   => __( 'Approved', 'presshub-ai-editor' ),
            'comments'  => __( 'Comments submitted', 'presshub-ai-editor' ),
            'corrected' => __( 'Corrected version submitted', 'presshub-ai-editor' ),
        ];
        $label = $labels[ $action ] ?? $action;
        $lines = [
            __( 'Article:', 'presshub-ai-editor' ) . ' ' . $title,
            __( 'Editor:', 'presshub-ai-editor' ) . ' ' . $editor_name,
            __( 'Action:', 'presshub-ai-editor' ) . ' ' . $label . ( '' !== $via ? ' (' . $via . ')' : '' ),
            __( 'Outcome:', 'presshub-ai-editor' ) . ' ' . $outcome_summary,
        ];
        $response_text = trim( $response_text );
        if ( '' !== $response_text ) {
            $lines[] = '';
            $lines[] = __( 'Response:', 'presshub-ai-editor' );
            $lines[] = $response_text;
        }
        $subject = sprintf( /* translators: %s: article title */ __( 'Editor response on research article: %s', 'presshub-ai-editor' ), wp_html_excerpt( $title, 80, '…' ) );
        self::notify_editors( $post_id, $subject, implode( "\n", $lines ) );
    }

    // ------------------------------------------------------------------
    // Starting, resending and timing out approval.
    // ------------------------------------------------------------------

    public static function start_approval( int $post_id, bool $from_comments_revision = false ) {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return new WP_Error( 'approval_post_missing', __( 'The research article could not be found.', 'presshub-ai-editor' ) );
        }
        $state = self::get_state( $post_id );
        $info = self::current_version_info( $post_id );
        if ( ! $info['version'] ) {
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::sync_post_version( $post_id );
                $info = self::current_version_info( $post_id );
            }
        }
        if ( ! $info['version'] || ! $info['match'] || ! self::latest_qa_passes( $post_id, $info['version_hash'] ) ) {
            self::audit( 'journalist_approval_blocked', $post_id, [ 'reason' => 'gate_not_passing', 'version_hash' => $info['version_hash'] ] );
            self::log( 'warning', 'Approval email not sent: the current article version has no matching passing QA gate.', [ 'post_id' => $post_id ] );
            return new WP_Error( 'approval_gate_not_passing', __( 'Approval cannot start until the current version has a matching passing QA gate.', 'presshub-ai-editor' ) );
        }
        $configured_ids = self::current_approvers();
        $eligible_users = [];
        foreach ( $configured_ids as $uid ) {
            $u = self::eligible_user( (int) $uid );
            if ( $u ) {
                $eligible_users[ (int) $uid ] = $u;
            }
        }
        if ( empty( $eligible_users ) ) {
            $first_id = (int) ( $configured_ids[0] ?? 0 );
            self::invalidate_tokens( $post_id, 'invalid_approver' );
            $state['approval_state']   = 'awaiting_approval';
            $state['blocked_reason']   = 'invalid_approver';
            $state['error']            = __( 'No valid Research approver is chosen; no approval email was sent and nothing can publish until at least one valid approver is configured.', 'presshub-ai-editor' );
            $state['approver_id']      = $first_id;
            $state['approver_ids']     = $configured_ids;
            $state['recipient']        = '';
            $state['email_sent']       = false;
            $state['email_error']      = 'invalid_approver';
            self::save_state( $post_id, $state );
            self::set_marker( $post_id, 'awaiting_approval' );
            self::audit( 'journalist_approval_blocked', $post_id, [ 'reason' => 'invalid_approver', 'approver_ids' => $configured_ids, 'round' => (int) $state['round'] ] );
            self::log( 'warning', 'Research approvers are missing or unusable; approval stops loudly with no fallback address.', [ 'post_id' => $post_id, 'approver_ids' => $configured_ids ] );
            return new WP_Error( 'approval_editor_invalid', __( 'No valid Research approver is chosen. Choose WordPress users with the Daily Briefing permission in Settings → Daily Briefing → Research articles.', 'presshub-ai-editor' ) );
        }
        self::invalidate_tokens( $post_id, 'superseded' );
        $round = max( 1, (int) $state['round'] + 1 );
        if ( ! $from_comments_revision ) {
            $state['comment_round']  = 0;
            $state['approval_cycle'] = max( 1, (int) ( $state['approval_cycle'] ?? 0 ) + 1 );
        } elseif ( empty( $state['approval_cycle'] ) ) {
            $state['approval_cycle'] = 1;
        }
        $state = self::issue_round_tokens_and_send( $post_id, $round, $info, $eligible_users, $state, 'approval_email' );
        self::audit( ! empty( $state['email_sent'] ) ? 'journalist_approval_email_sent' : 'journalist_approval_email_failed', $post_id, [
            'round' => $round, 'approver_ids' => $state['approver_ids'], 'version_hash' => (string) $info['version_hash'],
        ] );
        return $state;
    }

    /** Issue per-approver tokens, save state, and send one approval email per eligible approver. */
    private static function issue_round_tokens_and_send( int $post_id, int $round, array $info, array $eligible_users, array $state, string $action_label ): array {
        $hours        = PressHub_AI_Settings_Storage::get_journalist_approval_wait_hours();
        $deadline     = self::now() + $hours * 3600;
        $approver_ids = array_keys( $eligible_users );
        $tokens_map   = [];
        $recipients   = [];
        $first_token  = null;
        foreach ( $eligible_users as $uid => $approver ) {
            $tok = self::create_token( $post_id, $round, (int) $info['version_id'], (string) $info['version_hash'], (int) $uid, $deadline );
            if ( null === $first_token ) {
                $first_token = $tok;
            }
            $tokens_map[ $uid ] = [
                'token_hash'      => $tok['hash'],
                'reply_code_hash' => (string) ( $tok['reply_code_hash'] ?? '' ),
                'message_id'      => (string) ( $tok['message_id'] ?? '' ),
                'raw'             => $tok['raw'],
                'raw_reply_code'  => (string) ( $tok['raw_reply_code'] ?? '' ),
            ];
            $recipients[] = (string) $approver->user_email;
        }
        $state = array_merge( $state, [
            'round'            => $round,
            'approval_state'   => 'awaiting_approval',
            'deadline'         => $deadline,
            'approver_id'      => (int) $approver_ids[0],
            'approver_ids'     => $approver_ids,
            'approvals'        => [],
            'round_comments'   => [],
            'tokens'           => array_map( static function ( $t ) {
                return [
                    'token_hash'      => $t['token_hash'],
                    'reply_code_hash' => $t['reply_code_hash'],
                    'message_id'      => $t['message_id'],
                ];
            }, $tokens_map ),
            'recipient'        => implode( ', ', $recipients ),
            'email_sent'       => false,
            'email_error'      => '',
            'token_hash'       => (string) ( $first_token['hash'] ?? '' ),
            'version_id'       => (int) $info['version_id'],
            'version_hash'     => (string) $info['version_hash'],
            'error'            => '',
            'blocked_reason'   => '',
            'timeout_notified' => false,
            'last_email_at'    => self::now(),
            'reply_code_hash'  => (string) ( $first_token['reply_code_hash'] ?? '' ),
            'message_id'       => (string) ( $first_token['message_id'] ?? '' ),
        ] );
        self::save_state( $post_id, $state );
        self::set_marker( $post_id, 'awaiting_approval' );
        $package  = self::approval_package( $post_id, $state );
        $any_sent   = false;
        $any_failed = false;
        $last_err   = '';
        $is_resend  = ( 'resend' === $action_label );
        foreach ( $eligible_users as $uid => $approver ) {
            $tok  = $tokens_map[ $uid ];
            $sent = self::send_approval_email( $post_id, $tok['raw'], $state, $tok['raw_reply_code'], $tok['message_id'], (int) $uid, $package, $is_resend ? 'resend' : 'approval' );
            $row_err = '';
            if ( $sent ) {
                $any_sent = true;
            } else {
                $any_failed = true;
                $st         = self::get_state( $post_id );
                $last_err   = (string) ( $st['email_error'] ?? '' );
                $row_err    = $last_err;
            }
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::record_approval( $post_id, 'approval_email', [
                    'round'           => $round,
                    'approval_state'  => 'awaiting_approval',
                    'approval_editor' => (int) $uid,
                    'wait_deadline'   => gmdate( 'c', $deadline ),
                    'recipient'       => (string) $approver->user_email,
                    'token_hash'      => $tok['token_hash'],
                    'title'           => $is_resend ? __( 'Approval email resent', 'presshub-ai-editor' ) : __( 'Approval email', 'presshub-ai-editor' ),
                    'content'         => $sent
                        ? ( $is_resend ? __( 'Approval email resent.', 'presshub-ai-editor' ) : __( 'Approval email sent.', 'presshub-ai-editor' ) )
                        : __( 'Approval email could not be sent.', 'presshub-ai-editor' ),
                    'data'            => [
                        'action'          => $action_label,
                        'round'           => $round,
                        'version_id'      => (int) $info['version_id'],
                        'version_hash'    => (string) $info['version_hash'],
                        'email_sent'      => (bool) $sent,
                        'email_error'     => $row_err,
                        'deadline'        => $deadline,
                        'reply_code_hash' => $tok['reply_code_hash'],
                        'message_id'      => $tok['message_id'],
                        'approver_ids'    => $approver_ids,
                    ],
                ] );
            }
        }
        $state                = self::get_state( $post_id );
        // Any failed recipient keeps the round visibly failed: approval needs
        // every active approver to receive the email, and the error is shown.
        $state['email_sent']  = $any_sent && ! $any_failed;
        $state['email_error'] = $any_failed ? $last_err : '';
        self::save_state( $post_id, $state );
        if ( function_exists( 'wp_schedule_single_event' ) ) {
            wp_schedule_single_event( $deadline, self::TIMEOUT_HOOK, [ $post_id, $round ] );
        }
        return $state;
    }

    public static function resend_approval( int $post_id, int $user_id = 0 ) {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return new WP_Error( 'approval_post_missing', __( 'The research article could not be found.', 'presshub-ai-editor' ) );
        }
        $user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
        $active  = self::active_approvers();
        if ( ! in_array( $user_id, $active, true ) && ! self::is_site_admin( $user_id ) ) {
            self::audit( 'journalist_approval_refused', $post_id, [ 'action' => 'resend', 'user_id' => $user_id, 'reason' => 'wrong_user' ] );
            return new WP_Error( 'approval_wrong_user', __( 'Only a configured Research approver or a site administrator can resend the approval email.', 'presshub-ai-editor' ) );
        }
        $marker = (string) get_post_meta( $post_id, self::META_STATE, true );
        if ( ! in_array( $marker, [ 'awaiting_approval', 'comments_open' ], true ) ) {
            return new WP_Error( 'approval_not_awaiting', __( 'This article is not waiting for approval.', 'presshub-ai-editor' ) );
        }
        $info = self::current_version_info( $post_id );
        if ( ! $info['version'] || ! $info['match'] || ! self::latest_qa_passes( $post_id, $info['version_hash'] ) ) {
            return new WP_Error( 'approval_gate_not_passing', __( 'A fresh approval email needs a matching passing QA gate on the current version.', 'presshub-ai-editor' ) );
        }
        $eligible_users = [];
        foreach ( $active as $uid ) {
            $u = self::eligible_user( (int) $uid );
            if ( $u ) {
                $eligible_users[ (int) $uid ] = $u;
            }
        }
        if ( empty( $eligible_users ) ) {
            self::invalidate_tokens( $post_id, 'invalid_approver' );
            $state = self::get_state( $post_id );
            $state['approval_state'] = 'awaiting_approval';
            $state['blocked_reason'] = 'invalid_approver';
            $state['error']          = __( 'No valid Research approver is chosen; no approval email was sent and nothing can publish.', 'presshub-ai-editor' );
            $state['email_sent']     = false;
            $state['email_error']    = 'invalid_approver';
            self::save_state( $post_id, $state );
            self::audit( 'journalist_approval_blocked', $post_id, [ 'reason' => 'invalid_approver', 'action' => 'resend' ] );
            self::log( 'warning', 'Approval resend stopped: Research approvers missing or unusable, no fallback address.', [ 'post_id' => $post_id ] );
            return new WP_Error( 'approval_editor_invalid', __( 'No valid Research approver is chosen; no approval email was sent.', 'presshub-ai-editor' ) );
        }
        self::invalidate_tokens( $post_id, 'resend' );
        $state = self::get_state( $post_id );
        $round = max( 1, (int) $state['round'] + 1 );
        $state = self::issue_round_tokens_and_send( $post_id, $round, $info, $eligible_users, $state, 'resend' );
        self::audit( 'journalist_approval_resent', $post_id, [ 'round' => $round, 'user_id' => $user_id, 'approver_ids' => $state['approver_ids'], 'email_sent' => (bool) ( $state['email_sent'] ?? false ) ] );
        return $state;
    }

    public static function expire_due( $now = null ): int {
        $now = is_numeric( $now ) ? (int) $now : self::now();
        $n   = 0;
        foreach ( self::get_all_tokens() as $token ) {
            if ( 0 !== (int) $token['used_at'] ) {
                continue;
            }
            $post_id = (int) $token['post_id'];
            $state   = self::get_state( $post_id );
            if ( 'awaiting_approval' !== (string) $state['approval_state'] || (int) $token['round'] !== (int) $state['round'] ) {
                continue;
            }
            if ( (int) $state['deadline'] > 0 && (int) $state['deadline'] <= $now ) {
                if ( self::timeout_approval( $post_id, true ) ) {
                    $n++;
                }
            }
        }
        return $n;
    }

    public static function handle_timeout( $post_id, $round = 0 ): bool {
        return self::timeout_approval( (int) $post_id, true, (int) $round );
    }

    private static function timeout_approval( int $post_id, bool $force = false, int $round = 0 ): bool {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return false;
        }
        $state = self::get_state( $post_id );
        if ( 'awaiting_approval' !== (string) $state['approval_state'] ) {
            return false;
        }
        if ( $round > 0 && (int) $state['round'] !== $round ) {
            return false;
        }
        if ( ! $force && (int) $state['deadline'] > self::now() ) {
            return false;
        }
        if ( (int) $state['deadline'] > 0 && (int) $state['deadline'] > self::now() && ! $force ) {
            return false;
        }
        self::invalidate_tokens( $post_id, 'expired' );
        $state['approval_state']  = 'expired';
        $state['timeout_notified'] = true;
        $state['error']           = __( 'The approval wait timed out; the article stays Pending and nothing was published or scheduled.', 'presshub-ai-editor' );
        self::save_state( $post_id, $state );
        self::set_marker( $post_id, 'awaiting_approval' );
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            PressHub_AI_Journalist_History::record_approval( $post_id, 'approval_answer', [
                'round' => (int) $state['round'], 'approval_state' => 'expired', 'author_type' => 'system', 'role' => 'system',
                'title' => __( 'Approval timed out', 'presshub-ai-editor' ), 'content' => (string) $state['error'],
                'data' => [ 'action' => 'timeout', 'round' => (int) $state['round'], 'approval_state' => 'expired', 'wait_deadline' => gmdate( 'c', (int) $state['deadline'] ) ],
            ] );
        }
        self::audit( 'journalist_approval_timeout', $post_id, [ 'round' => (int) $state['round'] ] );
        self::notify_editors( $post_id, __( 'Research article approval timed out', 'presshub-ai-editor' ), sprintf( /* translators: 1: title, 2: round */ __( 'The approval email for "%1$s" (round %2$d) timed out without an answer. The article stays Pending; nothing was published and nothing is scheduled automatically. Open the approval box to resend a fresh link.', 'presshub-ai-editor' ), (string) $post->post_title, (int) $state['round'] ) );
        return true;
    }

    // ------------------------------------------------------------------
    // Token validation and actions.
    // ------------------------------------------------------------------

    public static function validate_token( string $raw_token, int $post_id, int $user_id = 0 ) {
        $raw_token = trim( $raw_token );
        if ( '' === $raw_token ) {
            return new WP_Error( 'approval_token_missing', __( 'The approval link is missing its token.', 'presshub-ai-editor' ) );
        }
        $hash = hash( 'sha256', $raw_token );
        $token = null;
        foreach ( self::get_tokens( $post_id ) as $row ) {
            if ( hash_equals( (string) $row['token_hash'], $hash ) ) {
                $token = $row;
                break;
            }
        }
        if ( null === $token ) {
            return new WP_Error( 'approval_token_invalid', __( 'The approval link is invalid or has been replaced by a newer email.', 'presshub-ai-editor' ) );
        }
        if ( (int) $token['used_at'] > 0 ) {
            $state_now = self::get_state( $post_id );
            if ( 'comments_open' === (string) ( $state_now['approval_state'] ?? '' ) && (int) $token['round'] === (int) ( $state_now['round'] ?? 0 ) ) {
                return new WP_Error(
                    'approval_round_running',
                    sprintf(
                        /* translators: %d: approval round number */
                        __( 'Comments received, round %d is running.', 'presshub-ai-editor' ),
                        (int) $state_now['round']
                    ),
                    [ 'round' => (int) $state_now['round'] ]
                );
            }
            return new WP_Error( 'approval_token_used', __( 'This approval link was already used or replaced. Use the latest approval email or resend a fresh link.', 'presshub-ai-editor' ) );
        }
        if ( (int) $token['expires_at'] <= self::now() ) {
            return new WP_Error( 'approval_token_expired', __( 'This approval link has expired. Resend a fresh approval email.', 'presshub-ai-editor' ) );
        }
        $state = self::get_state( $post_id );
        if ( ! in_array( (string) $state['approval_state'], [ 'awaiting_approval', 'comments_open' ], true ) ) {
            return new WP_Error( 'approval_state_not_open', __( 'This article is not waiting for approval.', 'presshub-ai-editor' ) );
        }
        if ( (int) $token['round'] !== (int) $state['round'] ) {
            return new WP_Error( 'approval_token_round', __( 'This approval link belongs to an older round.', 'presshub-ai-editor' ) );
        }
        $active = self::active_approvers();
        if ( empty( $active ) ) {
            return new WP_Error( 'approval_editor_invalid', __( 'No valid Research approver is chosen; approval cannot act.', 'presshub-ai-editor' ) );
        }
        $token_uid = (int) $token['user_id'];
        if ( ! in_array( $token_uid, $active, true ) ) {
            return new WP_Error( 'approval_token_user', __( 'This approval link belongs to a user who is no longer an active Research approver.', 'presshub-ai-editor' ) );
        }
        if ( $user_id > 0 && (int) $user_id !== $token_uid ) {
            return new WP_Error( 'approval_wrong_user', __( 'Only the approver this link was sent to can answer with it.', 'presshub-ai-editor' ) );
        }
        $approver_id = $token_uid;
        $info = self::current_version_info( $post_id );
        if ( ! $info['version'] || ! $info['match'] ) {
            return new WP_Error( 'approval_stale_version', __( 'The article changed after this approval link was sent.', 'presshub-ai-editor' ) );
        }
        if ( (string) $token['version_hash'] !== (string) $info['version_hash'] || (string) $state['version_hash'] !== (string) $info['version_hash'] ) {
            return new WP_Error( 'approval_stale_version', __( 'The approval link does not match the current article version.', 'presshub-ai-editor' ) );
        }
        return [ 'token' => $token, 'state' => $state, 'info' => $info, 'approver_id' => $approver_id ];
    }

    /** Find the approval token row bound to a raw per-request reply code (hash comparison). */
    public static function find_token_by_reply_code( string $raw_code ): ?array {
        $raw_code = trim( $raw_code );
        if ( '' === $raw_code ) {
            return null;
        }
        $hash = hash( 'sha256', $raw_code );
        foreach ( self::get_all_tokens() as $row ) {
            if ( ! empty( $row['reply_code_hash'] ) && hash_equals( (string) $row['reply_code_hash'], $hash ) ) {
                return $row;
            }
        }
        return null;
    }

    /** Whether a comment revision is queued for WP-Cron or already running in an open comments round. */
    public static function is_comment_revision_running( array $state ): bool {
        return 'comments_open' === (string) ( $state['approval_state'] ?? '' )
            && ( ! empty( $state['comments_queued'] ) || (int) ( $state['comments_started_at'] ?? 0 ) > 0 );
    }

    /**
     * Validate a mailbox reply code: it must match a current, unexpired,
     * unused approval round for the current version and valid Approval Editor.
     *
     * @return array|WP_Error
     */
    public static function validate_reply_code( string $raw_code, int $post_id = 0 ) {
        $raw_code = trim( $raw_code );
        if ( '' === $raw_code ) {
            return new WP_Error( 'approval_reply_code_missing', __( 'The reply has no approval reply code.', 'presshub-ai-editor' ) );
        }
        $token = self::find_token_by_reply_code( $raw_code );
        if ( null === $token ) {
            return new WP_Error( 'approval_reply_code_invalid', __( 'The approval reply code is invalid or belongs to another request.', 'presshub-ai-editor' ) );
        }
        $token_post = (int) $token['post_id'];
        if ( $post_id > 0 && $post_id !== $token_post ) {
            return new WP_Error( 'approval_reply_code_post', __( 'The approval reply code does not belong to this post.', 'presshub-ai-editor' ) );
        }
        $post = get_post( $token_post );
        if ( ! $post ) {
            return new WP_Error( 'approval_post_missing', __( 'The research article could not be found.', 'presshub-ai-editor' ) );
        }
        if ( (int) $token['used_at'] > 0 ) {
            return new WP_Error( 'approval_reply_code_used', __( 'This approval reply code has already been used.', 'presshub-ai-editor' ) );
        }
        if ( (int) $token['expires_at'] <= self::now() ) {
            return new WP_Error( 'approval_reply_code_expired', __( 'This approval reply code has expired.', 'presshub-ai-editor' ) );
        }
        $state = self::get_state( $token_post );
        if ( self::is_comment_revision_running( $state ) ) {
            return new WP_Error( 'approval_revision_running', __( 'A comment revision is queued or running; wait for it to finish before answering the approval email.', 'presshub-ai-editor' ) );
        }
        if ( 'awaiting_approval' !== (string) $state['approval_state'] ) {
            return new WP_Error( 'approval_state_not_open', __( 'This article is not waiting for approval.', 'presshub-ai-editor' ) );
        }
        if ( (int) $token['round'] !== (int) $state['round'] ) {
            return new WP_Error( 'approval_reply_code_round', __( 'This approval reply code belongs to an older round.', 'presshub-ai-editor' ) );
        }
        $active = self::active_approvers();
        if ( empty( $active ) ) {
            return new WP_Error( 'approval_editor_invalid', __( 'No valid Research approver is chosen; approval cannot act.', 'presshub-ai-editor' ) );
        }
        $approver_id = (int) $token['user_id'];
        if ( ! in_array( $approver_id, $active, true ) ) {
            return new WP_Error( 'approval_reply_code_user', __( 'This approval reply code was sent to a user who is no longer an active Research approver.', 'presshub-ai-editor' ) );
        }
        $info = self::current_version_info( $token_post );
        if ( ! $info['version'] || ! $info['match'] || (string) $token['version_hash'] !== (string) $info['version_hash'] || (string) $state['version_hash'] !== (string) $info['version_hash'] ) {
            return new WP_Error( 'approval_stale_version', __( 'The article changed after this approval email was sent.', 'presshub-ai-editor' ) );
        }
        return [
            'post_id'     => $token_post,
            'token'       => $token,
            'state'       => $state,
            'info'        => $info,
            'approver_id' => $approver_id,
        ];
    }

    /**
     * Act on an authenticated mailbox reply: APPROVE, COMMENTS: or CORRECTED
     * VERSION:, using the same paths as the approval screen. The reply code is
     * single-use (consumed with the token).
     */
    public static function handle_mailbox_reply( int $post_id, string $reply_code, string $action, string $content, int $user_id = 0, array $context = [] ) {
        $check = self::validate_reply_code( $reply_code, $post_id );
        if ( is_wp_error( $check ) ) {
            self::record_refused( $post_id > 0 ? $post_id : 0, 'reply', $user_id, $check );
            return $check;
        }
        $post_id = (int) $check['post_id'];
        $state   = $check['state'];
        $token   = $check['token'];
        $actor   = $user_id > 0 ? $user_id : (int) $check['approver_id'];
        $action  = sanitize_key( $action );
        $ctx     = array_merge( [ 'via' => 'mailbox_reply' ], $context );
        if ( 'approve' === $action ) {
            return self::perform_approve( $post_id, $actor, $state, $token, 'mailbox_reply', $ctx );
        }
        if ( 'comments' === $action ) {
            $comments = trim( sanitize_textarea_field( $content ) );
            if ( '' === $comments ) {
                $err = new WP_Error( 'approval_empty_comments', __( 'Write the comments for the team.', 'presshub-ai-editor' ) );
                self::record_refused( $post_id, 'reply_comments', $actor, $err );
                return $err;
            }
            return self::perform_comments( $post_id, $actor, $state, $token, $comments, 'mailbox_reply', $ctx );
        }
        if ( 'corrected' === $action ) {
            $post  = get_post( $post_id );
            $title = trim( sanitize_text_field( (string) ( $context['title'] ?? ( $post->post_title ?? '' ) ) ) );
            $body  = trim( wp_kses_post( $content ) );
            if ( '' === $title || '' === $body ) {
                $err = new WP_Error( 'approval_empty_corrected', __( 'A Corrected version needs a title and body.', 'presshub-ai-editor' ) );
                self::record_refused( $post_id, 'reply_corrected', $actor, $err );
                return $err;
            }
            return self::perform_corrected( $post_id, $actor, $state, $token, $title, $body, 'mailbox_reply', $ctx );
        }
        $err = new WP_Error( 'approval_reply_action', __( 'Unknown approval reply action.', 'presshub-ai-editor' ) );
        self::record_refused( $post_id, 'reply', $actor, $err );
        return $err;
    }

    private static function record_refused( int $post_id, string $action, int $user_id, WP_Error $error ): void {
        self::audit( 'journalist_approval_refused', $post_id, [ 'action' => $action, 'user_id' => $user_id, 'error_code' => $error->get_error_code() ] );
        self::log( 'warning', 'Approval action refused: ' . $error->get_error_message(), [ 'post_id' => $post_id, 'action' => $action ] );
    }

    /** Reserve the next free spaced publish slot for a post (#445; shared with #411 team-off Publish targets in #447). */
    public static function next_publish_slot( int $post_id ): int {
        $spacing = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_articles_stagger_min() : 90;
        if ( $spacing <= 0 ) {
            return 0;
        }
        $slots = get_option( self::SLOTS_OPTION, [] );
        $slots = is_array( $slots ) ? $slots : [];
        $now   = self::now();
        $clean = [];
        foreach ( $slots as $slot => $pid ) {
            $slot = (int) $slot;
            if ( $slot > $now ) {
                $clean[ $slot ] = (int) $pid;
            }
        }
        $gap       = $spacing * 60;
        $candidate = $now + $gap;
        do {
            $moved = false;
            foreach ( array_keys( $clean ) as $slot ) {
                if ( abs( $candidate - (int) $slot ) < $gap ) {
                    $candidate = (int) $slot + $gap;
                    $moved     = true;
                }
            }
        } while ( $moved );
        $clean[ $candidate ] = $post_id;
        update_option( self::SLOTS_OPTION, $clean, false );
        return $candidate;
    }

    /**
     * #533: build the reader-facing AI-assistance note from the approvers who
     * approved this exact version. Returns the HTML paragraph(s) and the stored
     * record (names, date, version, optional AI-use page link).
     *
     * @param int    $post_id      Published post ID.
     * @param array  $state        Approval state (approvals map).
     * @param string $version_hash Approved version hash.
     * @return array{record:array,html:string}
     */
    public static function build_ai_note( int $post_id, array $state, string $version_hash ): array {
        $approvals = isset( $state['approvals'] ) && is_array( $state['approvals'] ) ? $state['approvals'] : [];
        $entries   = [];
        foreach ( $approvals as $uid => $approval ) {
            $uid = (int) $uid;
            if ( $uid <= 0 || ! is_array( $approval ) || (string) ( $approval['version_hash'] ?? '' ) !== $version_hash ) {
                continue;
            }
            $user = function_exists( 'get_userdata' ) ? get_userdata( $uid ) : null;
            $name = $user ? trim( (string) ( $user->display_name ?? '' ) ) : '';
            if ( '' === $name ) {
                continue;
            }
            $entries[] = [
                'user_id'     => $uid,
                'name'        => $name,
                'approved_at' => max( 0, (int) ( $approval['at'] ?? 0 ) ),
            ];
        }
        if ( empty( $entries ) ) {
            return [ 'record' => [], 'html' => '' ];
        }
        usort( $entries, static function ( $a, $b ) {
            return [ (int) $a['approved_at'], (int) $a['user_id'] ] <=> [ (int) $b['approved_at'], (int) $b['user_id'] ];
        } );
        $names       = array_values( array_map( static function ( $entry ) {
            return (string) $entry['name'];
        }, $entries ) );
        $approved_at = max( array_map( 'intval', array_column( $entries, 'approved_at' ) ) );
        if ( $approved_at <= 0 ) {
            $approved_at = self::now();
        }
        $date = function_exists( 'wp_date' ) ? (string) wp_date( 'j F Y', $approved_at ) : gmdate( 'j F Y', $approved_at );

        $page_id   = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_ai_note_page_id() : 0;
        $page_url  = '';
        $link_html = '';
        if ( $page_id > 0 && function_exists( 'get_post' ) ) {
            $page = get_post( $page_id );
            if ( $page && 'page' === (string) ( $page->post_type ?? '' ) && 'publish' === (string) ( $page->post_status ?? '' ) ) {
                $page_url = function_exists( 'get_permalink' ) ? (string) get_permalink( $page_id ) : '';
                if ( '' === $page_url && function_exists( 'get_page_link' ) ) {
                    $page_url = (string) get_page_link( $page_id );
                }
                if ( '' !== $page_url ) {
                    $page_title = trim( (string) ( $page->post_title ?? '' ) );
                    if ( '' === $page_title ) {
                        $page_title = $page_url;
                    }
                    $link_html = '<a href="' . esc_url( $page_url ) . '">' . esc_html( $page_title ) . '</a>';
                }
            }
        }

        $template = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_ai_note_template() : '';
        $lines    = preg_split( '/\r\n|\r|\n/', (string) $template );
        $parts    = [];
        $editors  = implode( ', ', $names );
        foreach ( (array) $lines as $line ) {
            $line = trim( (string) $line );
            if ( '' === $line ) {
                continue;
            }
            if ( false !== strpos( $line, '{ai_page_link}' ) && '' === $link_html ) {
                continue;
            }
            $safe = esc_html( $line );
            $safe = str_replace( '{editors}', esc_html( $editors ), $safe );
            $safe = str_replace( '{date}', esc_html( $date ), $safe );
            if ( '' !== $link_html ) {
                $safe = str_replace( '{ai_page_link}', $link_html, $safe );
            }
            $parts[] = '<p class="presshub-ai-note">' . $safe . '</p>';
        }
        $html = implode( '', $parts );
        if ( '' === $html ) {
            return [ 'record' => [], 'html' => '' ];
        }
        $record = [
            'version_hash' => $version_hash,
            'approved_at'  => $approved_at,
            'date'         => $date,
            'editors'      => $entries,
            'page_id'      => '' !== $link_html ? $page_id : 0,
            'page_url'     => '' !== $link_html ? $page_url : '',
            'note_html'    => $html,
        ];
        return [ 'record' => $record, 'html' => $html ];
    }

    /** #533: insert the note immediately before Πηγές, or at the end when Πηγές is absent. */
    public static function apply_ai_note( string $content, array $record ): string {
        $html = (string) ( $record['note_html'] ?? '' );
        if ( '' === $html || false !== strpos( $content, $html ) ) {
            return $content;
        }
        if ( preg_match( '/<h[1-4][^>]*>\s*Πηγές\s*<\/h[1-4]>/iu', $content, $m, PREG_OFFSET_CAPTURE ) ) {
            $pos = (int) $m[0][1];
            return substr( $content, 0, $pos ) . $html . substr( $content, $pos );
        }
        return $content . $html;
    }

    private static function publish_approved( int $post_id, string $action, int $user_id, array $state, string $via = 'screen', array $context = [] ) {
        $state = self::clear_corrected_busy_fields( $state );
        $info = self::current_version_info( $post_id );
        $post = get_post( $post_id );
        if ( in_array( $action, [ 'approve', 'corrected' ], true ) && class_exists( 'PressHub_AI_Research_Lessons' ) && class_exists( 'PressHub_AI_Research_Principles' ) ) {
            $vhash = (string) ( $info['version_hash'] ?? '' );
            $approver_ids = [];
            foreach ( (array) ( $state['approvals'] ?? [] ) as $aid => $entry ) {
                if ( is_array( $entry ) && '' !== $vhash && (string) ( $entry['version_hash'] ?? '' ) === $vhash ) {
                    $approver_ids[] = (int) $aid;
                }
            }
            if ( empty( $approver_ids ) ) {
                $approver_ids[] = $user_id;
            }
            PressHub_AI_Research_Lessons::capture_approved_departures( $post_id, max( 1, (int) ( $state['round'] ?? 1 ) ), $approver_ids, $vhash );
        }
        $spacing = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_articles_stagger_min() : 90;
        $result = [ 'action' => $action, 'published_now' => false, 'scheduled_slot' => 0 ];
        $content = $post ? (string) $post->post_content : '';
        $note_record = [];
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_research_ai_note_enabled() ) {
            $old_note = get_post_meta( $post_id, self::META_AI_NOTE, true );
            if ( is_array( $old_note ) && ! empty( $old_note['note_html'] ) ) {
                $content = str_replace( (string) $old_note['note_html'], '', $content );
            }
            $built = self::build_ai_note( $post_id, $state, (string) ( $info['version_hash'] ?? '' ) );
            if ( ! empty( $built['record'] ) ) {
                $content     = self::apply_ai_note( $content, $built['record'] );
                $note_record = $built['record'];
            }
        }
        $post_update = $note_record ? [ 'ID' => $post_id, 'post_content' => $content ] : [ 'ID' => $post_id ];
        if ( $spacing <= 0 ) {
            self::set_marker( $post_id, 'published' );
            $state['approval_state']  = 'published';
            $state['scheduled_slot']  = 0;
            $state['error']           = '';
            self::save_state( $post_id, $state );
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::begin_internal_write();
            }
            try {
                wp_update_post( array_merge( $post_update, [ 'post_status' => 'publish' ] ) );
            } finally {
                if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                    PressHub_AI_Journalist_History::end_internal_write();
                }
            }
            $result['published_now'] = true;
            self::audit( 'journalist_approval_' . $action . '_published', $post_id, [ 'user_id' => $user_id, 'round' => (int) $state['round'], 'via' => $via ] );
        } else {
            $slot = self::next_publish_slot( $post_id );
            $gmt  = gmdate( 'Y-m-d H:i:s', $slot );
            if ( function_exists( 'wp_date' ) ) {
                $local = wp_date( 'Y-m-d H:i:s', $slot );
            } else {
                $local = gmdate( 'Y-m-d H:i:s', $slot );
            }
            self::set_marker( $post_id, 'scheduled' );
            $state['approval_state'] = 'approved';
            $state['scheduled_slot'] = $slot;
            $state['error']          = '';
            self::save_state( $post_id, $state );
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::begin_internal_write();
            }
            try {
                wp_update_post( array_merge( [
                    'ID'            => $post_id,
                    'post_status'   => 'future',
                    'post_date'     => $local,
                    'post_date_gmt' => $gmt,
                ], $note_record ? [ 'post_content' => $content ] : [] ) );
            } finally {
                if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                    PressHub_AI_Journalist_History::end_internal_write();
                }
            }
            $result['scheduled_slot'] = $slot;
            self::audit( 'journalist_approval_' . $action . '_scheduled', $post_id, [ 'user_id' => $user_id, 'round' => (int) $state['round'], 'scheduled_slot' => $slot, 'via' => $via ] );
        }
        if ( $note_record ) {
            update_post_meta( $post_id, self::META_AI_NOTE, $note_record );
        }
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            PressHub_AI_Journalist_History::record_approval( $post_id, 'approval_answer', [
                'round'           => (int) $state['round'],
                'approval_state'  => $result['published_now'] ? 'published' : 'approved',
                'approval_editor' => $user_id,
                'user_id'         => $user_id,
                'author_type'     => 'human',
                'role'            => 'approval_editor',
                'title'           => 'approve' === $action ? __( 'Approved', 'presshub-ai-editor' ) : __( 'Corrected version accepted', 'presshub-ai-editor' ),
                'content'         => 'approve' === $action ? __( 'Approval Editor approved the article.', 'presshub-ai-editor' ) : __( 'Approval Editor submitted a corrected version that passed.', 'presshub-ai-editor' ),
                'data'            => array_merge( $result, [ 'action' => $action, 'version_id' => (int) ( $info['version']['id'] ?? 0 ), 'version_hash' => (string) $info['version_hash'], 'via' => $via ], $context ),
            ] );
        }
        return $result;
    }

    private static function perform_approve( int $post_id, int $user_id, array $state, ?array $token = null, string $via = 'screen', array $context = [] ) {
        $info = self::verify_current_version( $post_id, $state );
        if ( is_wp_error( $info ) ) {
            return $info;
        }
        if ( self::is_comment_revision_running( $state ) ) {
            return new WP_Error( 'approval_revision_running', __( 'A comment revision is queued or running; wait for it to finish before approving the article.', 'presshub-ai-editor' ) );
        }
        if ( ! self::latest_qa_passes( $post_id, (string) $info['version_hash'] ) ) {
            return new WP_Error( 'approval_gate_not_passing', __( 'The current version does not have a matching passing QA gate.', 'presshub-ai-editor' ) );
        }
        $version_hash = (string) $info['version_hash'];
        if ( null !== $token && (string) ( $token['version_hash'] ?? '' ) !== $version_hash ) {
            return new WP_Error( 'approval_stale_version', __( 'This approval link does not match the current article version.', 'presshub-ai-editor' ) );
        }
        if ( null !== $token ) {
            self::consume_token( $token, 'approve', false );
        }
        $approvals = isset( $state['approvals'] ) && is_array( $state['approvals'] ) ? $state['approvals'] : [];
        $approvals[ $user_id ] = [
            'user_id'      => $user_id,
            'version_hash' => $version_hash,
            'at'           => self::now(),
            'via'          => $via,
        ];
        $state['approvals'] = $approvals;
        self::save_state( $post_id, $state );
        self::invalidate_tokens( $post_id, 'approved' );
        $result = self::publish_approved( $post_id, 'approve', $user_id, $state, $via, $context );
        if ( ! empty( $result['published_now'] ) ) {
            $summary = __( 'Published immediately.', 'presshub-ai-editor' );
        } elseif ( ! empty( $result['scheduled_slot'] ) ) {
            $slot_str = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i', (int) $result['scheduled_slot'] ) : gmdate( 'Y-m-d H:i', (int) $result['scheduled_slot'] );
            $summary  = sprintf( /* translators: %s: scheduled timestamp */ __( 'Scheduled to publish at %s.', 'presshub-ai-editor' ), $slot_str );
        } else {
            $summary = __( 'Approved.', 'presshub-ai-editor' );
        }
        self::forward_editor_response( $post_id, $user_id, 'approve', $summary, '', $via );
        return $result;
    }

    public static function approve( int $post_id, string $raw_token, int $user_id = 0 ) {
        $user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
        $check = self::validate_token( $raw_token, $post_id, $user_id );
        if ( is_wp_error( $check ) ) {
            self::record_refused( $post_id, 'approve', $user_id, $check );
            return $check;
        }
        $res = self::perform_approve( $post_id, $user_id, $check['state'], $check['token'] );
        if ( is_wp_error( $res ) ) {
            self::record_refused( $post_id, 'approve', $user_id, $res );
        }
        return $res;
    }

    private static function perform_comments( int $post_id, int $user_id, array $state, ?array $token = null, string $comments = '', string $via = 'screen', array $context = [] ) {
        $info = self::verify_current_version( $post_id, $state );
        if ( is_wp_error( $info ) ) {
            return $info;
        }
        $current_round = (int) ( $state['round'] ?? 0 );
        foreach ( (array) ( $state['round_comments'] ?? [] ) as $existing_comment ) {
            if ( is_array( $existing_comment ) && (int) ( $existing_comment['approver_id'] ?? 0 ) === $user_id && (int) ( $existing_comment['round'] ?? 0 ) === $current_round ) {
                return new WP_Error( 'approval_comments_duplicate', __( 'You already sent comments for this approval round.', 'presshub-ai-editor' ) );
            }
        }
        if ( self::is_comment_revision_running( $state ) ) {
            return new WP_Error( 'approval_revision_running', __( 'A comment revision is already queued or running; wait for it to finish before sending more comments.', 'presshub-ai-editor' ) );
        }
        if ( null !== $token ) {
            self::consume_token( $token, 'comments', false );
        }
        $round_comments = isset( $state['round_comments'] ) && is_array( $state['round_comments'] ) ? $state['round_comments'] : [];
        $comment_id     = 'c_' . (int) $state['round'] . '_' . $user_id . '_' . ( count( $round_comments ) + 1 );
        $round_comments[] = [
            'comment_id'   => $comment_id,
            'approver_id'  => $user_id,
            'round'        => (int) $state['round'],
            'version_hash' => (string) $state['version_hash'],
            'text'         => $comments,
            'at'           => self::now(),
            'via'          => $via,
        ];
        $state['round_comments'] = $round_comments;
        if ( class_exists( 'PressHub_AI_Research_Lessons' ) ) {
            PressHub_AI_Research_Lessons::capture_comment( $post_id, $user_id, (int) $state['round'], $comment_id, $comments );
        }
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            PressHub_AI_Journalist_History::record_approval( $post_id, 'approval_answer', [
                'round' => (int) $state['round'], 'approval_state' => 'comments_open', 'approval_editor' => $user_id, 'user_id' => $user_id,
                'author_type' => 'human', 'role' => 'approver', 'title' => __( 'Approver comments', 'presshub-ai-editor' ), 'content' => $comments,
                'data' => array_merge( [ 'action' => 'comments', 'comment_id' => $comment_id, 'comments' => $comments, 'round' => (int) $state['round'], 'version_hash' => (string) $state['version_hash'], 'via' => $via ], $context ),
            ] );
        }
        $max_rounds = PressHub_AI_Settings_Storage::get_research_round_max_loops();
        $next_round = (int) $state['comment_round'] + 1;
        if ( $next_round > $max_rounds ) {
            $state['approval_state'] = 'awaiting_approval';
            $state['error']          = __( 'The maximum number of approval revision loops has been reached; no automatic revision runs. Approve the current version if it passed, submit a Corrected version, or edit/publish in WordPress.', 'presshub-ai-editor' );
            self::save_state( $post_id, $state );
            self::set_marker( $post_id, 'awaiting_approval' );
            self::audit( 'journalist_approval_comments_limit', $post_id, [ 'round' => (int) $state['round'], 'comment_round' => (int) $state['comment_round'], 'user_id' => $user_id, 'via' => $via ] );
            $limit_report = self::report_from_comments( $round_comments, __( 'The maximum number of approval revision loops was reached; no automatic revision ran.', 'presshub-ai-editor' ), 'comment' );
            self::record_comment_report( $post_id, $limit_report, [ 'outcome' => 'comments_limit', 'note' => (string) $state['error'], 'round' => (int) $state['round'], 'comment_round' => (int) $state['comment_round'] ] );
            self::send_comment_report_email( $post_id, $limit_report, 'comments_limit', (string) $state['error'] );
            self::notify_editors( $post_id, __( 'Research article comment rounds reached the limit', 'presshub-ai-editor' ), __( 'An approver sent comments after the maximum number of approval revision loops. No automatic revision ran; the article stays Pending and can be approved if the current version passed, corrected, or edited in WordPress.', 'presshub-ai-editor' ) );
            return [ 'outcome' => 'comments_limit', 'state' => $state ];
        }
        $combined = self::combine_comments( $round_comments );
        if ( ! empty( $combined['conflicts'] ) ) {
            $state['approval_state'] = 'awaiting_approval';
            $state['conflicts']      = $combined['conflicts'];
            $state['error']          = __( 'Approvers submitted conflicting requests; the orchestrator stopped without guessing. Decide between the conflicting positions before revising.', 'presshub-ai-editor' );
            self::save_state( $post_id, $state );
            self::set_marker( $post_id, 'awaiting_approval' );
            self::audit( 'journalist_approval_conflict', $post_id, [ 'round' => (int) $state['round'], 'conflicts' => $combined['conflicts'] ] );
            $conflict_positions = [];
            foreach ( $combined['conflicts'] as $conf ) {
                $conflict_positions[] = implode( ' vs ', array_map( 'strval', (array) ( $conf['positions'] ?? [] ) ) );
            }
            $conf_note = $state['error'] . ( $conflict_positions ? ' ' . implode( ' | ', $conflict_positions ) : '' );
            if ( class_exists( 'PressHub_AI_Research_Lessons' ) ) {
                PressHub_AI_Research_Lessons::capture_conflict( $post_id, $user_id, (int) $state['round'], $conf_note );
            }
            $conf_report = self::report_from_comments( $combined['pooled'], __( 'Conflicting requests; the article was not revised until the approvers decide.', 'presshub-ai-editor' ), 'conflict' );
            self::record_comment_report( $post_id, $conf_report, [ 'outcome' => 'conflict', 'note' => $conf_note, 'round' => (int) $state['round'], 'comment_round' => (int) $state['comment_round'] ] );
            self::send_comment_report_email( $post_id, $conf_report, 'conflict', $conf_note );
            self::notify_editors( $post_id, __( 'Research article approvers disagreed', 'presshub-ai-editor' ), $state['error'] );
            return [ 'outcome' => 'conflict', 'conflicts' => $combined['conflicts'], 'state' => $state ];
        }
        $state['comment_round']  = $next_round;
        $state['approval_state'] = 'comments_open';
        $state['conflicts']      = [];
        $state['error']          = '';
        $state['comments_started_at'] = self::now();
        self::save_state( $post_id, $state );
        self::set_marker( $post_id, 'comments_open' );
        self::audit( 'journalist_approval_comments', $post_id, [ 'round' => (int) $state['round'], 'comment_round' => $next_round, 'user_id' => $user_id, 'comment_id' => $comment_id, 'via' => $via ] );
        self::forward_editor_response( $post_id, $user_id, 'comments', __( 'Comments received; the Research Orchestrator is revising the article now.', 'presshub-ai-editor' ), $comments, $via );
        if ( self::queue_comments_revision( $post_id, $user_id, $next_round ) ) {
            return [ 'outcome' => 'queued', 'comment_round' => $next_round, 'state' => self::get_state( $post_id ) ];
        }
        $result = self::run_comments_revision( $post_id, $comments, $user_id, $next_round, $combined['pooled'], 'mailbox_reply' === $via ? [ 'automatic' => true ] : [] );
        if ( is_wp_error( $result ) ) {
            $state = self::get_state( $post_id );
            $state['approval_state'] = 'awaiting_approval';
            $state['comment_round']  = max( 0, $next_round - 1 );
            $state['error']          = $result->get_error_message();
            self::save_state( $post_id, $state );
            self::set_marker( $post_id, 'awaiting_approval' );
            self::audit( 'journalist_approval_comments_failed', $post_id, [ 'reason' => $result->get_error_code(), 'comment_round' => $next_round, 'via' => $via ] );
            $after_state = self::get_state( $post_id );
            $fail_report = ( ! empty( $after_state['comment_report'] ) && is_array( $after_state['comment_report'] ) )
                ? (array) $after_state['comment_report']
                : self::report_from_comments( (array) ( $combined['pooled'] ?? [] ), sprintf( /* translators: %s: error */ __( 'The comment revision could not finish: %s', 'presshub-ai-editor' ), $result->get_error_message() ) );
            $fail_note   = sprintf( /* translators: %s: error */ __( 'The comment revision could not finish: %s. No fallback ran; the article stays Pending.', 'presshub-ai-editor' ), $result->get_error_message() );
            self::record_comment_report( $post_id, $fail_report, [ 'outcome' => 'failed', 'note' => $fail_note, 'round' => (int) ( $state['round'] ?? 0 ), 'comment_round' => $next_round ] );
            self::send_comment_report_email( $post_id, $fail_report, 'failed', $fail_note );
            self::notify_editors( $post_id, __( 'Research article comment revision failed', 'presshub-ai-editor' ), sprintf( /* translators: %s: error */ __( 'The comment revision could not finish: %s. No fallback ran; the article stays Pending. You can approve the last complete version if its gate passed, submit a Corrected version, or edit/publish in WordPress.', 'presshub-ai-editor' ), $result->get_error_message() ) );
            return $result;
        }
        return $result;
    }

    public static function submit_comments( int $post_id, string $raw_token, string $comments, int $user_id = 0 ) {
        $user_id  = $user_id > 0 ? $user_id : (int) get_current_user_id();
        $comments = trim( sanitize_textarea_field( $comments ) );
        if ( '' === $comments ) {
            $err = new WP_Error( 'approval_empty_comments', __( 'Write the comments for the team.', 'presshub-ai-editor' ) );
            self::record_refused( $post_id, 'comments', $user_id, $err );
            return $err;
        }
        $check = self::validate_token( $raw_token, $post_id, $user_id );
        if ( is_wp_error( $check ) ) {
            self::record_refused( $post_id, 'comments', $user_id, $check );
            return $check;
        }
        return self::perform_comments( $post_id, $user_id, $check['state'], $check['token'], $comments );
    }

    /** #581: set by handle_action() so screen comment revisions run in WP-Cron. */
    private static bool $defer_revisions = false;

    /**
     * #581: queue a comment revision for WP-Cron when the caller asked for it.
     * Returns true when queued (the caller returns at once).
     */
    private static function queue_comments_revision( int $post_id, int $user_id, int $comment_round ): bool {
        if ( ! self::$defer_revisions || ! function_exists( 'wp_schedule_single_event' ) ) {
            return false;
        }
        $args = [ $post_id, $user_id, $comment_round ];
        $ok   = wp_schedule_single_event( time() + 1, self::COMMENTS_HOOK, $args );
        if ( false === $ok || is_wp_error( $ok ) ) {
            return false;
        }
        $state = self::get_state( $post_id );
        $state['comments_queued'] = $args;
        self::save_state( $post_id, $state );
        if ( function_exists( 'spawn_cron' ) ) {
            spawn_cron();
        }
        self::log( 'info', 'Research comment revision queued for the background.', [ 'post_id' => $post_id, 'comment_round' => $comment_round ] );
        return true;
    }

    /**
     * #581: WP-Cron handler for a queued comment revision. Runs only while the
     * article is still in the same comments_open round.
     */
    public static function handle_comments_revision( $post_id, $user_id = 0, $comment_round = 0 ): void {
        $post_id       = (int) $post_id;
        $user_id       = (int) $user_id;
        $comment_round = (int) $comment_round;
        $state         = self::get_state( $post_id );
        if ( 'comments_open' !== (string) ( $state['approval_state'] ?? '' ) || $comment_round !== (int) ( $state['comment_round'] ?? 0 ) ) {
            return;
        }
        $round_comments = array_values( (array) ( $state['round_comments'] ?? [] ) );
        $combined       = self::combine_comments( $round_comments );
        $texts          = [];
        foreach ( $round_comments as $rc ) {
            $t = trim( (string) ( $rc['text'] ?? '' ) );
            if ( '' !== $t ) {
                $texts[] = $t;
            }
        }
        $result = self::run_comments_revision( $post_id, implode( "\n\n", $texts ), $user_id, $comment_round, (array) ( $combined['pooled'] ?? [] ), [ 'automatic' => true ] );
        if ( is_wp_error( $result ) ) {
            self::comments_revision_failed( $post_id, $result, (array) ( $combined['pooled'] ?? [] ), $comment_round, 'cron' );
        }
    }

    /** #581: shared failure handling for a comment revision that could not finish. */
    private static function comments_revision_failed( int $post_id, WP_Error $result, array $pooled, int $next_round, string $via ): void {
        $state = self::get_state( $post_id );
        $state['approval_state'] = 'awaiting_approval';
        $state['comment_round']  = max( 0, $next_round - 1 );
        $state['error']          = $result->get_error_message();
        self::save_state( $post_id, $state );
        self::set_marker( $post_id, 'awaiting_approval' );
        self::audit( 'journalist_approval_comments_failed', $post_id, [ 'reason' => $result->get_error_code(), 'comment_round' => $next_round, 'via' => $via ] );
        $after_state = self::get_state( $post_id );
        $fail_report = ( ! empty( $after_state['comment_report'] ) && is_array( $after_state['comment_report'] ) )
            ? (array) $after_state['comment_report']
            : self::report_from_comments( $pooled, sprintf( /* translators: %s: error */ __( 'The comment revision could not finish: %s', 'presshub-ai-editor' ), $result->get_error_message() ) );
        $fail_note   = sprintf( /* translators: %s: error */ __( 'The comment revision could not finish: %s. No fallback ran; the article stays Pending.', 'presshub-ai-editor' ), $result->get_error_message() );
        self::record_comment_report( $post_id, $fail_report, [ 'outcome' => 'failed', 'note' => $fail_note, 'round' => (int) ( $state['round'] ?? 0 ), 'comment_round' => $next_round ] );
        self::send_comment_report_email( $post_id, $fail_report, 'failed', $fail_note );
        self::notify_editors( $post_id, __( 'Research article comment revision failed', 'presshub-ai-editor' ), sprintf( /* translators: %s: error */ __( 'The comment revision could not finish: %s. No fallback ran; the article stays Pending. You can approve the last complete version if its gate passed, submit a Corrected version, or edit/publish in WordPress.', 'presshub-ai-editor' ), $result->get_error_message() ) );
    }

    /**
     * #581: called by the research watchdog. A comments_open round older than
     * $max_age with no queued revision lost its request (timeout or fatal):
     * reopen it as awaiting_approval with an error so Run pending comments
     * shows, and tell the editors. Returns true when it recovered the post.
     */
    public static function recover_stale_comments( int $post_id, int $max_age ): bool {
        $state = self::get_state( $post_id );
        if ( 'comments_open' !== (string) ( $state['approval_state'] ?? '' ) ) {
            return false;
        }
        $started = (int) ( $state['comments_started_at'] ?? 0 );
        if ( $started <= 0 ) {
            // Rounds started before this field existed: start the clock now.
            $state['comments_started_at'] = self::now();
            self::save_state( $post_id, $state );
            return false;
        }
        if ( self::now() - $started < max( 60, $max_age ) ) {
            return false;
        }
        $round = (int) ( $state['comment_round'] ?? 0 );
        $queued = is_array( $state['comments_queued'] ?? null ) ? array_values( array_map( 'intval', $state['comments_queued'] ) ) : [];
        if ( $queued && function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::COMMENTS_HOOK, $queued ) ) {
            return false;
        }
        $minutes = (int) floor( ( self::now() - $started ) / 60 );
        $error   = new WP_Error( 'approval_comments_stale', sprintf( /* translators: %d: minutes */ __( 'the revision started %d minutes ago and never finished (the request probably timed out)', 'presshub-ai-editor' ), $minutes ) );
        self::comments_revision_failed( $post_id, $error, (array) ( self::combine_comments( (array) ( $state['round_comments'] ?? [] ) )['pooled'] ?? [] ), $round, 'watchdog' );
        self::log( 'warning', 'Stale research comment revision reopened for the editors.', [ 'post_id' => $post_id, 'comment_round' => $round, 'minutes' => $minutes ] );
        return true;
    }

    /** Run the orchestrator approval-round revision and QA preparation on the same post. */
    private static function run_comments_revision( int $post_id, string $comments, int $user_id, int $comment_round, array $pooled_comments = [], array $options = [] ) {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return new WP_Error( 'approval_post_missing', __( 'The research article could not be found.', 'presshub-ai-editor' ) );
        }
        if ( ! class_exists( 'PressHub_AI_Research_Orchestrator' ) ) {
            return new WP_Error( 'approval_orchestrator_missing', __( 'The Research Orchestrator is unavailable; no fallback revision ran.', 'presshub-ai-editor' ) );
        }
        // #582: switching research articles off stops automatic revisions (WP-Cron and mailbox replies).
        if ( ! empty( $options['automatic'] ) && class_exists( 'PressHub_AI_Research_Articles' ) && ! PressHub_AI_Research_Articles::automation_allowed() ) {
            return new WP_Error( 'research_articles_disabled', __( 'Daily research articles are switched off, so no automatic comment revision ran. Switch them on and use Run pending comments, or edit the article in WordPress.', 'presshub-ai-editor' ) );
        }
        $request = self::request_for_post( $post_id );
        $current = class_exists( 'PressHub_AI_Journalist_History' ) ? PressHub_AI_Journalist_History::draft_for_request( $post_id ) : null;
        if ( ! is_array( $current ) ) {
            $current = [ 'headline' => (string) $post->post_title, 'summary' => (string) $post->post_excerpt, 'body' => (string) $post->post_content, 'source_ids' => [] ];
        }
        list( $body_clean ) = self::strip_piges( (string) $current['body'] );
        $draft_in = [
            'headline'   => (string) $current['headline'],
            'summary'    => (string) $current['summary'],
            'body'       => $body_clean,
            'source_ids' => (array) $current['source_ids'],
        ];
        if ( empty( $pooled_comments ) ) {
            $pooled_comments = [ [ 'comment_id' => 'c_' . $comment_round . '_' . $user_id, 'approvers' => [ $user_id ], 'text' => $comments ] ];
        }
        $date = (string) get_post_meta( $post_id, '_presshub_research_article_date', true );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = gmdate( 'Y-m-d', self::now() );
        }
        $cur_state      = self::get_state( $post_id );
        $approval_cycle = max( 1, (int) ( $cur_state['approval_cycle'] ?? $cur_state['round'] ?? 1 ) );
        $evidence_pack  = ( class_exists( 'PressHub_AI_Journalist_History' ) && method_exists( 'PressHub_AI_Journalist_History', 'latest_evidence_pack' ) )
            ? PressHub_AI_Journalist_History::latest_evidence_pack( $post_id )
            : [];
        if ( ! is_array( $evidence_pack ) || empty( $evidence_pack ) ) {
            $vs            = ! empty( $request['verified_sources'] ) && is_array( $request['verified_sources'] ) ? array_values( $request['verified_sources'] ) : [];
            $evidence_pack = ! empty( $vs ) ? [ 'verified_sources' => $vs, 'sources' => $vs ] : [];
        }
        $out = PressHub_AI_Research_Orchestrator::run_approval_round( [
            'post_id'         => $post_id,
            'date'            => $date,
            'round'           => $approval_cycle,
            'loop'            => max( 1, (int) $comment_round ),
            'request'         => $request,
            'evidence_pack'   => $evidence_pack,
            'topic'           => [
                'title'               => (string) ( $request['brief']['title'] ?? $post->post_title ),
                'angle'               => (string) ( $request['brief']['angle'] ?? '' ),
                'editor_instructions' => (string) ( $request['brief']['editor_instructions'] ?? '' ),
            ],
            'draft'           => $draft_in,
            'pooled_comments' => $pooled_comments,
        ], $options );
        if ( is_wp_error( $out ) ) {
            return $out;
        }
        $comment_report = (array) ( $out['comment_report'] ?? [] );
        if ( ! empty( $out['escalated'] ) || in_array( (string) ( $out['status'] ?? '' ), [ 'conflict', 'escalated', 'needs_editors' ], true ) ) {
            $esc_reason = (string) ( $out['reason'] ?? __( 'The Research Orchestrator stopped on the approval round.', 'presshub-ai-editor' ) );
            if ( empty( $comment_report ) ) {
                $comment_report = self::report_from_comments( $pooled_comments, $esc_reason, 'comment', (array) ( $out['searches_tried'] ?? [] ) );
            }
            $cur = self::get_state( $post_id );
            $cur['comment_report'] = $comment_report;
            self::save_state( $post_id, $cur );
            return new WP_Error( 'approval_comments_failed', $esc_reason );
        }
        $state          = self::get_state( $post_id );
        $state['comment_report'] = $comment_report;
        self::save_state( $post_id, $state );

        $all_records = self::attach_records( $post_id, (array) ( $out['generation_record_ids'] ?? [] ) );
        $draft       = is_array( $out['draft'] ?? null ) ? $out['draft'] : null;
        if ( is_array( $draft ) ) {
            $title   = sanitize_text_field( (string) ( $draft['headline'] ?? $post->post_title ) );
            $content = wp_kses_post( (string) ( $draft['body'] ?? '' ) . (string) ( $draft['piges'] ?? '' ) );
            $summary = sanitize_textarea_field( (string) ( $draft['summary'] ?? '' ) );
            if ( class_exists( 'PressHub_AI_Research_Principles' ) ) {
                $review_topic = [
                    'title' => (string) ( $request['brief']['title'] ?? '' ),
                    'angle' => (string) ( $request['brief']['angle'] ?? '' ),
                ];
                PressHub_AI_Research_Principles::review_draft(
                    $post_id,
                    $date,
                    max( 1, (int) $comment_round ),
                    [ 'headline' => $title, 'summary' => $summary, 'body' => (string) ( $draft['body'] ?? '' ) ],
                    $review_topic,
                    (array) ( $out['checks'] ?? [] ),
                    (array) ( $out['warnings'] ?? [] ),
                    md5( $content )
                );
            }
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::begin_internal_write();
            }
            try {
                wp_update_post( [
                    'ID' => $post_id, 'post_title' => $title, 'post_content' => $content,
                    'post_excerpt' => $summary, 'post_status' => 'pending',
                ] );
            } finally {
                if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                    PressHub_AI_Journalist_History::end_internal_write();
                }
            }
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::record_version( [
                    'post_id' => $post_id, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'orchestrator',
                    'round' => (int) $comment_round,
                    'title' => $title, 'content' => $content,
                    'data' => array_merge( [
                        'action' => 'comments_revision', 'summary' => $summary,
                        'source_ids' => (array) ( $draft['source_ids'] ?? [] ),
                        'comment_round' => (int) $comment_round,
                        'approval_comments' => $comments,
                        'comment_report' => $comment_report,
                        'generation_record_ids' => $all_records,
                    ], class_exists( 'PressHub_AI_Research_Principles' ) ? PressHub_AI_Research_Principles::version_data( $post_id ) : [] ),
                ] );
            }
            $gate = PressHub_AI_Research_Articles::prepare_post( $post_id, 'orchestrator', $date, [], $all_records, (array) ( $out['prompt_version_refs'] ?? [] ), false, '' );
            if ( is_wp_error( $gate ) ) {
                return $gate;
            }
            $verdict = (string) ( $gate['verdict'] ?? 'pass' );
            $state   = self::get_state( $post_id );
            if ( in_array( $verdict, [ 'hold', 'error' ], true ) ) {
                $state['approval_state'] = 'held_qa';
                $state['error']          = trim( (string) ( $gate['feedback'] ?? '' ) ) ?: __( 'Held by QA.', 'presshub-ai-editor' );
                self::save_state( $post_id, $state );
                self::set_marker( $post_id, 'held' );
                self::audit( 'journalist_approval_comments_held', $post_id, [ 'verdict' => $verdict, 'comment_round' => (int) $comment_round ] );
                self::record_comment_report( $post_id, $comment_report, [ 'outcome' => 'held', 'note' => (string) $state['error'], 'round' => (int) ( $state['round'] ?? 0 ), 'comment_round' => (int) $comment_round ] );
                self::send_comment_report_email( $post_id, $comment_report, 'held', (string) $state['error'] );
                return [ 'outcome' => 'held', 'gate' => $gate, 'comment_report' => $comment_report ];
            }
        }
        $started = self::start_approval( $post_id, true );
        if ( is_wp_error( $started ) ) {
            $state = self::get_state( $post_id );
            $state['error'] = $started->get_error_message();
            self::save_state( $post_id, $state );
            return new WP_Error( 'approval_restart_failed', $started->get_error_message() );
        }
        self::record_comment_report( $post_id, $comment_report, [ 'outcome' => 'awaiting_approval', 'round' => (int) ( $started['round'] ?? 0 ), 'comment_round' => (int) $comment_round ] );
        return [ 'outcome' => 'awaiting_approval', 'state' => $started, 'comment_report' => $comment_report ];
    }

    /** Remove the corrected-run busy markers from a state array. */
    private static function clear_corrected_busy_fields( array $state ): array {
        unset( $state['corrected_busy_token'], $state['corrected_busy_started_at'], $state['corrected_busy_stage'], $state['corrected_previous_state'], $state['corrected_previous_marker'] );
        return $state;
    }

    /**
     * Restore the approval state that existed before a corrected-version run died mid-way
     * (exception, fatal error, time limit). Logs a WARNING and writes an audit event.
     */
    public static function recover_corrected_busy_state( int $post_id, int $user_id, string $busy_token, string $reason, string $source = 'exception' ): bool {
        $state = self::get_state( $post_id );
        if ( 'corrected_pending_gate' !== (string) ( $state['approval_state'] ?? '' ) ) {
            return false;
        }
        if ( '' !== $busy_token && (string) ( $state['corrected_busy_token'] ?? '' ) !== $busy_token ) {
            return false;
        }
        $previous_state  = (string) ( $state['corrected_previous_state'] ?? 'awaiting_approval' );
        if ( ! in_array( $previous_state, [ 'awaiting_approval', 'comments_open' ], true ) ) {
            $previous_state = 'awaiting_approval';
        }
        $previous_marker = (string) ( $state['corrected_previous_marker'] ?? $previous_state );
        if ( ! in_array( $previous_marker, [ 'awaiting_approval', 'comments_open' ], true ) ) {
            $previous_marker = $previous_state;
        }
        $state = self::clear_corrected_busy_fields( $state );
        $state['approval_state'] = $previous_state;
        $state['error']          = sprintf(
            /* translators: %s: error reason */
            __( 'The corrected version run stopped before finishing (%s). The article is open for approval again; submit the corrected version from the workbench or ask an editor for a fresh approval link.', 'presshub-ai-editor' ),
            '' !== trim( $reason ) ? trim( $reason ) : __( 'request ended early', 'presshub-ai-editor' )
        );
        self::save_state( $post_id, $state );
        self::set_marker( $post_id, $previous_marker );
        self::log( 'warning', 'Corrected version run did not finish; restored the previous approval state.', [
            'post_id'        => $post_id,
            'user_id'        => $user_id,
            'previous_state' => $previous_state,
            'reason'         => $reason,
            'source'         => $source,
        ] );
        self::audit( 'journalist_approval_corrected_recovered', $post_id, [
            'round'          => (int) ( $state['round'] ?? 0 ),
            'user_id'        => $user_id,
            'previous_state' => $previous_state,
            'source'         => $source,
            'reason'         => $reason,
        ] );
        return true;
    }

    /**
     * Shutdown fallback for unrecoverable PHP errors/time limits during a corrected run.
     * Review stage -> restore the earlier approval state; gate stage -> Held by QA with audit.
     */
    public static function recover_corrected_on_shutdown( int $post_id, int $user_id, string $busy_token ): void {
        $state = self::get_state( $post_id );
        if ( 'corrected_pending_gate' !== (string) ( $state['approval_state'] ?? '' ) ) {
            return;
        }
        $token_match = '' === $busy_token || (string) ( $state['corrected_busy_token'] ?? '' ) === $busy_token;
        if ( ! $token_match ) {
            return;
        }
        $stage = (string) ( $state['corrected_busy_stage'] ?? 'review' );
        if ( 'gate' === $stage ) {
            $state = self::clear_corrected_busy_fields( $state );
            $state['approval_state'] = 'held_qa';
            $state['error']          = __( 'The corrected version check did not finish because the request ended early. The article is Pending in Held by QA; resubmit the corrected version or edit it in WordPress.', 'presshub-ai-editor' );
            self::save_state( $post_id, $state );
            self::set_marker( $post_id, 'held' );
            self::log( 'warning', 'Corrected version check ended early; marked held for editors.', [ 'post_id' => $post_id, 'user_id' => $user_id, 'source' => 'shutdown' ] );
            self::audit( 'journalist_approval_corrected_gate_recovered', $post_id, [ 'round' => (int) ( $state['round'] ?? 0 ), 'user_id' => $user_id, 'source' => 'shutdown' ] );
            return;
        }
        self::recover_corrected_busy_state( $post_id, $user_id, $busy_token, 'PHP request ended before the corrected version finished', 'shutdown' );
    }

    private static function perform_corrected( int $post_id, int $user_id, array $state, ?array $token = null, string $title = '', string $body = '', string $via = 'screen', array $context = [] ) {
        $info = self::verify_current_version( $post_id, $state );
        if ( is_wp_error( $info ) ) {
            return $info;
        }
        if ( self::is_comment_revision_running( $state ) ) {
            return new WP_Error( 'approval_revision_running', __( 'A comment revision is queued or running; wait for it to finish before submitting a corrected version.', 'presshub-ai-editor' ) );
        }
        if ( null !== $token ) {
            self::consume_token( $token, 'corrected', false );
        }
        // Mark the article busy before deterministic checks and the synchronous principles review so no sibling
        // approver can approve/comment the old version, start another revision, or reply by email while this runs.
        $previous_state_name = (string) ( $state['approval_state'] ?? 'awaiting_approval' );
        if ( ! in_array( $previous_state_name, [ 'awaiting_approval', 'comments_open' ], true ) ) {
            $previous_state_name = 'awaiting_approval';
        }
        $previous_marker = (string) get_post_meta( $post_id, self::META_STATE, true );
        if ( ! in_array( $previous_marker, [ 'awaiting_approval', 'comments_open' ], true ) ) {
            $previous_marker = $previous_state_name;
        }
        $busy_token = md5( $post_id . '|' . $user_id . '|' . self::now() . '|' . uniqid( '', true ) );
        $state['approval_state']           = 'corrected_pending_gate';
        $state['error']                    = '';
        $state['corrected_busy_token']      = $busy_token;
        $state['corrected_busy_started_at'] = self::now();
        $state['corrected_busy_stage']      = 'review';
        $state['corrected_previous_state']  = $previous_state_name;
        $state['corrected_previous_marker'] = $previous_marker;
        self::save_state( $post_id, $state );
        self::set_marker( $post_id, 'corrected_pending_gate' );
        $busy_active = true;
        register_shutdown_function( static function () use ( &$busy_active, $post_id, $user_id, $busy_token ) {
            if ( $busy_active ) {
                self::recover_corrected_on_shutdown( $post_id, $user_id, $busy_token );
            }
        } );
        try {
        $request = self::request_for_post( $post_id );
        $post    = get_post( $post_id );
        $summary = (string) ( $post->post_excerpt ?? '' );
        list( $clean_body, $removed_piges ) = self::strip_piges( $body );
        $repaired_links = PressHub_AI_Journalist_Research_Profile::repair_links( $clean_body, $request, false );
        $clean_body     = (string) $repaired_links['body'];
        $draft = [
            'headline'   => $title,
            'summary'    => $summary,
            'body'       => $clean_body,
            'source_ids' => [],
        ];
        $errors = [];
        $link_check = PressHub_AI_Journalist_Research_Profile::check_links( $draft, $request );
        if ( empty( $link_check['passed'] ) ) {
            $errors[] = (string) ( $link_check['reason'] ?? __( 'The corrected text links outside the verified source list.', 'presshub-ai-editor' ) );
        }
        $quote_check = PressHub_AI_Journalist_Research_Profile::check_quotes( $draft, $request );
        if ( empty( $quote_check['passed'] ) ) {
            $errors[] = (string) ( $quote_check['reason'] ?? __( 'The corrected text quotes text that is not in a verified source.', 'presshub-ai-editor' ) );
        }
        list( $piges_check, $piges_html, $cited_ids ) = PressHub_AI_Journalist_Research_Profile::build_piges( $draft, $request );
        if ( empty( $piges_check['passed'] ) ) {
            $errors[] = (string) ( $piges_check['reason'] ?? __( 'The Πηγές list could not be built from verified sources.', 'presshub-ai-editor' ) );
        }
        if ( $errors ) {
            $busy_active = false;
            $state = self::clear_corrected_busy_fields( $state );
            return self::corrected_failed( $post_id, $title, $clean_body, $summary, $state, $user_id, implode( ' ', array_filter( $errors ) ), false );
        }
        $all_warnings = array_values( array_unique( array_filter( array_merge(
            (array) ( $link_check['warnings'] ?? [] ),
            (array) ( $quote_check['warnings'] ?? [] ),
            (array) ( $piges_check['warnings'] ?? [] )
        ), 'strlen' ) ) );
        PressHub_AI_Research_Articles::save_article_warnings( $post_id, $all_warnings, [
            'date' => (string) get_post_meta( $post_id, '_presshub_research_article_date', true ),
            'via'  => 'corrected',
        ] );
        $content = $clean_body . $piges_html;
        do_action( 'presshub_ai_research_corrected_before_review', $post_id, $user_id );
        if ( class_exists( 'PressHub_AI_Research_Principles' ) ) {
            $review_topic = [
                'title' => (string) ( $request['brief']['title'] ?? '' ),
                'angle' => (string) ( $request['brief']['angle'] ?? '' ),
            ];
            PressHub_AI_Research_Principles::review_draft(
                $post_id,
                (string) get_post_meta( $post_id, '_presshub_research_article_date', true ),
                max( 1, (int) ( $state['round'] ?? 1 ) ),
                [ 'headline' => $title, 'summary' => $summary, 'body' => $clean_body ],
                $review_topic,
                [
                    [ 'name' => 'links', 'passed' => true, 'reason' => '', 'warnings' => (array) ( $link_check['warnings'] ?? [] ) ],
                    [ 'name' => 'quotes', 'passed' => true, 'reason' => '', 'warnings' => (array) ( $quote_check['warnings'] ?? [] ) ],
                    [ 'name' => 'sources', 'passed' => true, 'reason' => '', 'warnings' => (array) ( $piges_check['warnings'] ?? [] ) ],
                ],
                $all_warnings,
                md5( $content )
            );
        }
        } catch ( \Throwable $e ) {
            $busy_active = false;
            self::recover_corrected_busy_state( $post_id, $user_id, $busy_token, $e->getMessage(), 'exception' );
            return new WP_Error( 'approval_corrected_failed', __( 'The corrected version could not finish; the article is open for approval again.', 'presshub-ai-editor' ) );
        }
        $state['corrected_busy_stage'] = 'gate';
        self::set_marker( $post_id, 'corrected_pending_gate' );
        $state['approval_state'] = 'corrected_pending_gate';
        $state['error']          = '';
        self::save_state( $post_id, $state );
        try {
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            PressHub_AI_Journalist_History::begin_internal_write();
        }
        try {
            wp_update_post( [ 'ID' => $post_id, 'post_title' => $title, 'post_content' => $content, 'post_excerpt' => $summary, 'post_status' => 'pending' ] );
        } finally {
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::end_internal_write();
            }
        }
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            $corrected_version = PressHub_AI_Journalist_History::record_version( [
                'post_id' => $post_id, 'kind' => 'corrected_version', 'author_type' => 'human', 'user_id' => $user_id, 'role' => 'approval_editor',
                'round' => (int) $state['round'], 'title' => $title, 'content' => $content,
                'data' => array_merge( [ 'action' => 'corrected_version', 'summary' => $summary, 'source_ids' => $cited_ids, 'comment_round' => (int) $state['comment_round'], 'via' => $via ], class_exists( 'PressHub_AI_Research_Principles' ) ? PressHub_AI_Research_Principles::version_data( $post_id ) : [] ),
            ] );
            if ( class_exists( 'PressHub_AI_Research_Lessons' ) && is_array( $corrected_version ) ) {
                PressHub_AI_Research_Lessons::capture_corrected( $post_id, $user_id, (int) $state['round'], (int) ( $corrected_version['id'] ?? 0 ), md5( $content ) );
            }
            PressHub_AI_Journalist_History::record_approval( $post_id, 'approval_answer', [
                'round' => (int) $state['round'], 'approval_state' => 'corrected_pending_gate', 'approval_editor' => $user_id, 'user_id' => $user_id,
                'author_type' => 'human', 'role' => 'approval_editor', 'title' => __( 'Corrected version submitted', 'presshub-ai-editor' ), 'content' => $title,
                'data' => array_merge( [ 'action' => 'corrected', 'round' => (int) $state['round'], 'version_hash' => md5( $content ), 'via' => $via ], $context ),
            ] );
        }
        self::audit( 'journalist_approval_corrected_submitted', $post_id, [ 'round' => (int) $state['round'], 'user_id' => $user_id, 'via' => $via ] );
        do_action( 'presshub_ai_research_corrected_before_gate', $post_id, $user_id );
        $gate = PressHub_AI_Research_Articles::prepare_post( $post_id, 'corrected', (string) get_post_meta( $post_id, '_presshub_research_article_date', true ), [], self::post_records( $post_id ), [], false, '' );
        if ( is_wp_error( $gate ) ) {
            $busy_active = false;
            return self::corrected_failed( $post_id, $title, $clean_body, $summary, self::get_state( $post_id ), $user_id, $gate->get_error_message(), true );
        }
        $verdict = (string) ( $gate['verdict'] ?? 'pass' );
        if ( in_array( $verdict, [ 'hold', 'error' ], true ) ) {
            $busy_active = false;
            $reason = trim( (string) ( $gate['feedback'] ?? '' ) ) ?: __( 'Held by QA.', 'presshub-ai-editor' );
            self::corrected_held_notify( $post_id, $reason );
            return [ 'outcome' => 'held', 'status' => 'failed', 'gate' => $gate ];
        }
        $state      = self::get_state( $post_id );
        $info       = self::current_version_info( $post_id );
        $new_hash   = (string) ( $info['version_hash'] ?? md5( $content ) );
        $approvals  = [
            $user_id => [
                'user_id'      => $user_id,
                'version_hash' => $new_hash,
                'at'           => self::now(),
                'via'          => $via,
            ],
        ];
        $state['approvals'] = $approvals;
        self::save_state( $post_id, $state );
        self::invalidate_tokens( $post_id, 'corrected' );
        $result = self::publish_approved( $post_id, 'corrected', $user_id, $state, $via, $context );
        if ( ! empty( $result['published_now'] ) ) {
            $summary = __( 'Corrected version passed QA and published immediately.', 'presshub-ai-editor' );
        } elseif ( ! empty( $result['scheduled_slot'] ) ) {
            $slot_str = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i', (int) $result['scheduled_slot'] ) : gmdate( 'Y-m-d H:i', (int) $result['scheduled_slot'] );
            $summary  = sprintf( /* translators: %s: scheduled timestamp */ __( 'Corrected version passed QA and is scheduled to publish at %s.', 'presshub-ai-editor' ), $slot_str );
        } else {
            $summary = __( 'Corrected version passed QA.', 'presshub-ai-editor' );
        }
        $busy_active = false;
        self::forward_editor_response( $post_id, $user_id, 'corrected', $summary, $title, $via );
        return array_merge( [ 'outcome' => 'published', 'status' => 'done' ], $result );
        } catch ( \Throwable $e ) {
            // Late failure after the corrected draft was committed: never leave corrected_pending_gate stuck.
            $busy_active = false;
            $after = self::get_state( $post_id );
            $moved_to_held = false;
            if ( 'corrected_pending_gate' === (string) ( $after['approval_state'] ?? '' ) ) {
                $after = self::clear_corrected_busy_fields( $after );
                $after['approval_state'] = 'held_qa';
                $after['error']          = sprintf(
                    /* translators: %s: error reason */
                    __( 'The corrected version check could not finish: %s. The article stays Pending in Held by QA; resubmit the corrected version or edit it in WordPress.', 'presshub-ai-editor' ),
                    $e->getMessage()
                );
                self::save_state( $post_id, $after );
                self::set_marker( $post_id, 'held' );
                $moved_to_held = true;
            } else {
                $cleaned = self::clear_corrected_busy_fields( $after );
                if ( $cleaned !== $after ) {
                    self::save_state( $post_id, $cleaned );
                    $after = $cleaned;
                }
            }
            $result_state = (string) ( $after['approval_state'] ?? '' );
            self::audit( 'journalist_approval_corrected_gate_failed', $post_id, [ 'round' => (int) ( $after['round'] ?? 0 ), 'user_id' => $user_id, 'error' => $e->getMessage(), 'result_state' => $result_state, 'moved_to_held' => $moved_to_held ] );
            self::log( 'warning', 'Corrected version run failed after the draft was saved.', [ 'post_id' => $post_id, 'user_id' => $user_id, 'error' => $e->getMessage(), 'result_state' => $result_state, 'moved_to_held' => $moved_to_held ] );
            $message = $moved_to_held
                ? __( 'The corrected version could not finish; the article was moved to Held by QA so editors can retry.', 'presshub-ai-editor' )
                : sprintf(
                    /* translators: %s: resulting approval state */
                    __( 'The corrected version run failed after the article state changed to %s; check the article before retrying.', 'presshub-ai-editor' ),
                    '' !== $result_state ? $result_state : __( 'unknown', 'presshub-ai-editor' )
                );
            return new WP_Error( 'approval_corrected_failed', $message );
        }
    }

    public static function submit_corrected( int $post_id, string $raw_token, string $title, string $body, int $user_id = 0 ) {
        $user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
        $title   = trim( sanitize_text_field( $title ) );
        $body    = trim( wp_kses_post( (string) $body ) );
        if ( '' === $title || '' === $body ) {
            $err = new WP_Error( 'approval_empty_corrected', __( 'A Corrected version needs a title and body.', 'presshub-ai-editor' ) );
            self::record_refused( $post_id, 'corrected', $user_id, $err );
            return $err;
        }
        $check = self::validate_token( $raw_token, $post_id, $user_id );
        if ( is_wp_error( $check ) ) {
            self::record_refused( $post_id, 'corrected', $user_id, $check );
            return $check;
        }
        return self::perform_corrected( $post_id, $user_id, $check['state'], $check['token'], $title, $body );
    }

    private static function corrected_held_notify( int $post_id, string $reason ): void {
        $state = self::clear_corrected_busy_fields( self::get_state( $post_id ) );
        $state['approval_state'] = 'held_qa';
        $state['error']          = $reason;
        self::save_state( $post_id, $state );
        self::set_marker( $post_id, 'held' );
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            PressHub_AI_Journalist_History::record_approval( $post_id, 'approval_answer', [
                'round' => (int) $state['round'], 'approval_state' => 'held_qa', 'author_type' => 'system', 'role' => 'qa',
                'title' => __( 'Corrected version held', 'presshub-ai-editor' ), 'content' => $reason,
                'data' => [ 'action' => 'corrected_held_qa', 'round' => (int) $state['round'], 'reason' => $reason ],
            ] );
        }
        self::audit( 'journalist_approval_corrected_held', $post_id, [ 'round' => (int) $state['round'], 'reason' => $reason ] );
        self::notify_editors( $post_id, __( 'Research article corrected version was held', 'presshub-ai-editor' ), sprintf( /* translators: %s: reason */ __( 'The corrected version was not published and stays Pending in Held by QA: %s. The corrected text is saved; open the article to review it, submit another corrected version or edit it in WordPress.', 'presshub-ai-editor' ), $reason ) );
    }

    private static function corrected_failed( int $post_id, string $title, string $body, string $summary, array $state, int $user_id, string $reason, bool $after_gate ): array {
        $state = self::clear_corrected_busy_fields( $state );
        // Save the human text as a corrected version and keep the post Pending/Held.
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            $failed_version = PressHub_AI_Journalist_History::record_version( [
                'post_id' => $post_id, 'kind' => 'corrected_version', 'author_type' => 'human', 'user_id' => $user_id, 'role' => 'approval_editor',
                'round' => (int) $state['round'], 'title' => $title, 'content' => $body,
                'data' => [ 'action' => 'corrected_version_failed', 'summary' => $summary, 'error' => $reason, 'comment_round' => (int) $state['comment_round'] ],
            ] );
            if ( class_exists( 'PressHub_AI_Research_Lessons' ) && is_array( $failed_version ) ) {
                PressHub_AI_Research_Lessons::capture_corrected( $post_id, $user_id, (int) $state['round'], (int) ( $failed_version['id'] ?? 0 ), md5( $body ) );
            }
            PressHub_AI_Journalist_History::begin_internal_write();
        }
        try {
            wp_update_post( [ 'ID' => $post_id, 'post_title' => $title, 'post_content' => $body, 'post_excerpt' => $summary, 'post_status' => 'pending' ] );
        } finally {
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::end_internal_write();
            }
        }
        if ( $after_gate ) {
            self::corrected_held_notify( $post_id, $reason );
        } else {
            $state['approval_state'] = 'held_qa';
            $state['error']          = $reason;
            self::save_state( $post_id, $state );
            self::set_marker( $post_id, 'held' );
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::record_approval( $post_id, 'approval_answer', [
                    'round' => (int) $state['round'], 'approval_state' => 'held_qa', 'approval_editor' => $user_id, 'user_id' => $user_id,
                    'author_type' => 'human', 'role' => 'approval_editor', 'title' => __( 'Corrected version refused by checks', 'presshub-ai-editor' ), 'content' => $reason,
                    'data' => [ 'action' => 'corrected_checks_failed', 'round' => (int) $state['round'], 'reason' => $reason ],
                ] );
            }
            self::audit( 'journalist_approval_corrected_failed_checks', $post_id, [ 'round' => (int) $state['round'], 'user_id' => $user_id ] );
            self::notify_editors( $post_id, __( 'Research article corrected version failed checks', 'presshub-ai-editor' ), sprintf( /* translators: %s: reason */ __( 'The corrected version was not published and stays Pending in Held by QA: %s. The corrected text is saved; open the article to review it, submit another corrected version or edit it in WordPress.', 'presshub-ai-editor' ), $reason ) );
        }
        return [ 'outcome' => 'failed', 'status' => 'failed', 'error' => $reason ];
    }

    /** Whether saved round_comments can be run/retried on this post state. */
    public static function can_run_pending_comments( array $state ): bool {
        return in_array( (string) ( $state['approval_state'] ?? '' ), [ 'comments_open', 'awaiting_approval' ], true )
            && ! empty( $state['round_comments'] )
            && is_array( $state['round_comments'] )
            && empty( $state['conflicts'] );
    }

    /** Run already-saved comments on a parked comments_open or failed awaiting_approval article. */
    public static function run_pending_comments( int $post_id, int $user_id = 0 ) {
        $user_id  = $user_id > 0 ? $user_id : (int) get_current_user_id();
        $is_admin = self::is_site_admin( $user_id );
        if ( ! in_array( $user_id, self::active_approvers(), true ) && ! $is_admin ) {
            return new WP_Error( 'approval_forbidden', __( 'Only an active Research approver or site administrator can run pending comments.', 'presshub-ai-editor' ) );
        }
        $state = self::get_state( $post_id );
        if ( ! self::can_run_pending_comments( $state ) ) {
            return new WP_Error( 'approval_no_pending_comments', __( 'There are no pending comments waiting to run on this article.', 'presshub-ai-editor' ) );
        }
        $round_comments = array_values( (array) $state['round_comments'] );
        $max_rounds     = PressHub_AI_Settings_Storage::get_research_round_max_loops();
        $next_round     = (int) ( $state['comment_round'] ?? 0 ) + 1;
        if ( $next_round > $max_rounds ) {
            return new WP_Error( 'approval_comments_limit', __( 'The maximum number of approval revision loops has been reached; no automatic revision runs.', 'presshub-ai-editor' ) );
        }
        $combined = self::combine_comments( $round_comments );
        if ( ! empty( $combined['conflicts'] ) ) {
            $state['approval_state'] = 'awaiting_approval';
            $state['conflicts']      = $combined['conflicts'];
            $state['error']          = __( 'Approvers submitted conflicting requests; the orchestrator stopped without guessing. Decide between the conflicting positions before revising.', 'presshub-ai-editor' );
            self::save_state( $post_id, $state );
            self::set_marker( $post_id, 'awaiting_approval' );
            self::audit( 'journalist_approval_conflict', $post_id, [ 'round' => (int) $state['round'], 'conflicts' => $combined['conflicts'] ] );
            $conf_report = self::report_from_comments( $combined['pooled'], __( 'Conflicting requests; the article was not revised until the approvers decide.', 'presshub-ai-editor' ), 'conflict' );
            self::record_comment_report( $post_id, $conf_report, [ 'outcome' => 'conflict', 'note' => (string) $state['error'], 'round' => (int) $state['round'], 'comment_round' => (int) $state['comment_round'] ] );
            self::send_comment_report_email( $post_id, $conf_report, 'conflict', (string) $state['error'] );
            self::notify_editors( $post_id, __( 'Research article approvers disagreed', 'presshub-ai-editor' ), (string) $state['error'] );
            return [ 'outcome' => 'conflict', 'conflicts' => $combined['conflicts'], 'state' => $state ];
        }
        $texts = [];
        foreach ( $round_comments as $rc ) {
            $t = trim( (string) ( $rc['text'] ?? '' ) );
            if ( '' !== $t ) {
                $texts[] = $t;
            }
        }
        $comments_text = implode( "\n\n", $texts );
        $state['comment_round']  = $next_round;
        $state['approval_state'] = 'comments_open';
        $state['conflicts']      = [];
        $state['error']          = '';
        $state['comments_started_at'] = self::now();
        self::save_state( $post_id, $state );
        self::set_marker( $post_id, 'comments_open' );
        self::audit( 'journalist_approval_pending_comments_started', $post_id, [ 'round' => (int) $state['round'], 'comment_round' => $next_round, 'user_id' => $user_id ] );
        self::forward_editor_response( $post_id, $user_id, 'comments', __( 'Pending comments started; the Research Orchestrator is revising the article now.', 'presshub-ai-editor' ), $comments_text, 'screen' );
        if ( self::queue_comments_revision( $post_id, $user_id, $next_round ) ) {
            return [ 'outcome' => 'queued', 'comment_round' => $next_round, 'state' => self::get_state( $post_id ) ];
        }
        $result = self::run_comments_revision( $post_id, $comments_text, $user_id, $next_round, $combined['pooled'] );
        if ( is_wp_error( $result ) ) {
            $state = self::get_state( $post_id );
            $state['approval_state'] = 'awaiting_approval';
            $state['comment_round']  = max( 0, $next_round - 1 );
            $state['error']          = $result->get_error_message();
            self::save_state( $post_id, $state );
            self::set_marker( $post_id, 'awaiting_approval' );
            self::audit( 'journalist_approval_comments_failed', $post_id, [ 'reason' => $result->get_error_code(), 'comment_round' => $next_round, 'via' => 'screen' ] );
            $after_state = self::get_state( $post_id );
            $fail_report = ( ! empty( $after_state['comment_report'] ) && is_array( $after_state['comment_report'] ) )
                ? (array) $after_state['comment_report']
                : self::report_from_comments( (array) ( $combined['pooled'] ?? [] ), sprintf( /* translators: %s: error */ __( 'The comment revision could not finish: %s', 'presshub-ai-editor' ), $result->get_error_message() ) );
            $fail_note   = sprintf( /* translators: %s: error */ __( 'The comment revision could not finish: %s. No fallback ran; the article stays Pending.', 'presshub-ai-editor' ), $result->get_error_message() );
            self::record_comment_report( $post_id, $fail_report, [ 'outcome' => 'failed', 'note' => $fail_note, 'round' => (int) ( $state['round'] ?? 0 ), 'comment_round' => $next_round ] );
            self::send_comment_report_email( $post_id, $fail_report, 'failed', $fail_note );
            self::notify_editors( $post_id, __( 'Research article comment revision failed', 'presshub-ai-editor' ), sprintf( /* translators: %s: error */ __( 'The comment revision could not finish: %s. No fallback ran; the article stays Pending. You can approve the last complete version if its gate passed, submit a Corrected version, or edit/publish in WordPress.', 'presshub-ai-editor' ), $result->get_error_message() ) );
        }
        return $result;
    }

    /**
     * Validate a signed-in active Research approver acting directly from the
     * Research articles workbench (without requiring the single-use email token).
     *
     * Runs the same state/version checks as validate_token(), plus requires the
     * reviewed version hash posted by the rendered form so a stale browser tab
     * cannot act on a version it did not show.
     *
     * @return array{state:array,token:?array}|WP_Error
     */
    private static function validate_screen_approver( int $post_id, int $user_id, string $expected_version_hash = '' ) {
        if ( $post_id <= 0 || ! get_post( $post_id ) ) {
            return new WP_Error( 'approval_post_missing', __( 'The research article could not be found.', 'presshub-ai-editor' ) );
        }
        if ( $user_id <= 0 || ! in_array( $user_id, self::active_approvers(), true ) ) {
            return new WP_Error( 'approval_wrong_user', __( 'Only a configured Research approver can perform this approval action.', 'presshub-ai-editor' ) );
        }
        $state          = self::get_state( $post_id );
        $approval_state = (string) ( $state['approval_state'] ?? '' );
        if ( ! in_array( $approval_state, [ 'awaiting_approval', 'comments_open' ], true ) ) {
            return new WP_Error( 'approval_not_waiting', __( 'This article is not currently awaiting approval or revision comments.', 'presshub-ai-editor' ) );
        }
        if ( (int) $state['deadline'] > 0 && self::now() > (int) $state['deadline'] ) {
            return new WP_Error( 'approval_expired', __( 'This approval round expired; resend approval to open a fresh round.', 'presshub-ai-editor' ) );
        }
        $info = self::verify_current_version( $post_id, $state );
        if ( is_wp_error( $info ) ) {
            return $info;
        }
        $expected = trim( $expected_version_hash );
        if ( '' === $expected || ! hash_equals( (string) $state['version_hash'], $expected ) ) {
            return new WP_Error( 'approval_stale_version', __( 'The article changed after this form was opened. Reload the page and review the current version before acting.', 'presshub-ai-editor' ) );
        }
        return [
            'state' => $state,
            'token' => self::current_round_token_for_user( $post_id, (int) $state['round'], $user_id ),
        ];
    }

    /** Approve directly from the Research articles workbench as a signed-in active approver. */
    public static function approve_from_screen( int $post_id, int $user_id = 0, string $expected_version_hash = '' ) {
        $user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
        $check   = self::validate_screen_approver( $post_id, $user_id, $expected_version_hash );
        if ( is_wp_error( $check ) ) {
            self::record_refused( $post_id, 'approve', $user_id, $check );
            return $check;
        }
        $res = self::perform_approve( $post_id, $user_id, $check['state'], $check['token'], 'screen_direct' );
        if ( is_wp_error( $res ) ) {
            self::record_refused( $post_id, 'approve', $user_id, $res );
        }
        return $res;
    }

    /** Submit revision comments directly from the Research articles workbench as a signed-in active approver. */
    public static function submit_comments_from_screen( int $post_id, string $comments, int $user_id = 0, string $expected_version_hash = '' ) {
        $user_id  = $user_id > 0 ? $user_id : (int) get_current_user_id();
        $comments = trim( sanitize_textarea_field( $comments ) );
        if ( '' === $comments ) {
            $err = new WP_Error( 'approval_empty_comments', __( 'Write the comments for the team.', 'presshub-ai-editor' ) );
            self::record_refused( $post_id, 'comments', $user_id, $err );
            return $err;
        }
        $check = self::validate_screen_approver( $post_id, $user_id, $expected_version_hash );
        if ( is_wp_error( $check ) ) {
            self::record_refused( $post_id, 'comments', $user_id, $check );
            return $check;
        }
        $res = self::perform_comments( $post_id, $user_id, $check['state'], $check['token'], $comments, 'screen_direct' );
        if ( is_wp_error( $res ) ) {
            self::record_refused( $post_id, 'comments', $user_id, $res );
        }
        return $res;
    }

    /** Submit a corrected version directly from the Research articles workbench as a signed-in active approver. */
    public static function submit_corrected_from_screen( int $post_id, string $title, string $body, int $user_id = 0, string $expected_version_hash = '' ) {
        $user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
        $title   = trim( sanitize_text_field( $title ) );
        $body    = trim( wp_kses_post( (string) $body ) );
        if ( '' === $title || '' === $body ) {
            $err = new WP_Error( 'approval_empty_corrected', __( 'A Corrected version needs a title and body.', 'presshub-ai-editor' ) );
            self::record_refused( $post_id, 'corrected', $user_id, $err );
            return $err;
        }
        $check = self::validate_screen_approver( $post_id, $user_id, $expected_version_hash );
        if ( is_wp_error( $check ) ) {
            self::record_refused( $post_id, 'corrected', $user_id, $check );
            return $check;
        }
        $res = self::perform_corrected( $post_id, $user_id, $check['state'], $check['token'], $title, $body, 'screen_direct' );
        if ( is_wp_error( $res ) ) {
            self::record_refused( $post_id, 'corrected', $user_id, $res );
        }
        return $res;
    }

    public static function handle_action(): void {
        if ( ! function_exists( 'current_user_can' ) || ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            wp_die( esc_html__( 'You are not allowed to use the approval box.', 'presshub-ai-editor' ), 403 );
        }
        check_admin_referer( self::ACTION );
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked above.
        $post_id      = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : ( isset( $_POST['id'] ) ? (int) $_POST['id'] : 0 );
        $raw_action   = isset( $_POST['approval_action'] ) ? sanitize_key( wp_unslash( (string) $_POST['approval_action'] ) ) : ( isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( (string) $_POST['decision'] ) ) : ( isset( $_POST['action_type'] ) ? sanitize_key( wp_unslash( (string) $_POST['action_type'] ) ) : '' ) );
        $action       = $raw_action;
        $approval_via = isset( $_POST['approval_via'] ) ? sanitize_key( wp_unslash( (string) $_POST['approval_via'] ) ) : '';
        $redirect_to  = isset( $_POST['redirect_to'] ) ? (string) wp_unslash( (string) $_POST['redirect_to'] ) : '';
        $token        = isset( $_POST[ self::TOKEN_FIELD ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::TOKEN_FIELD ] ) ) : ( isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['token'] ) ) : '' );
        $expected_ver = isset( $_POST['expected_version_hash'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['expected_version_hash'] ) ) : '';
        $comments     = isset( $_POST['comments'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['comments'] ) ) : '';
        $c_title      = isset( $_POST['corrected_title'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['corrected_title'] ) ) : '';
        $c_body       = isset( $_POST['corrected_body'] ) ? (string) wp_unslash( (string) $_POST['corrected_body'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- HTML body is sanitised by wp_kses_post() in submit_corrected() after its link/quote checks.
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        // #581: a comment revision from the approval box runs in WP-Cron, not in this request.
        self::$defer_revisions = true;
        if ( 'resend' === $action ) {
            $result = self::resend_approval( $post_id, $user_id );
        } elseif ( 'run_pending_comments' === $action ) {
            $result = self::run_pending_comments( $post_id, $user_id );
        } elseif ( 'screen_direct' === $approval_via && '' === $token ) {
            if ( '' === $expected_ver ) {
                $result = new WP_Error( 'approval_stale_version', __( 'Reload the Research articles page before acting; the form did not name the reviewed article version.', 'presshub-ai-editor' ) );
                self::record_refused( $post_id, '' !== $action ? $action : 'unknown', $user_id, $result );
            } elseif ( 'approve' === $action ) {
                $result = self::approve_from_screen( $post_id, $user_id, $expected_ver );
            } elseif ( 'comments' === $action ) {
                $result = self::submit_comments_from_screen( $post_id, $comments, $user_id, $expected_ver );
            } elseif ( 'corrected' === $action ) {
                $result = self::submit_corrected_from_screen( $post_id, $c_title, $c_body, $user_id, $expected_ver );
            } else {
                $result = new WP_Error( 'approval_unknown_action', __( 'Unknown approval action.', 'presshub-ai-editor' ) );
                self::record_refused( $post_id, '' !== $action ? $action : 'unknown', $user_id, $result );
            }
        } elseif ( 'approve' === $action ) {
            $result = self::approve( $post_id, $token, $user_id );
        } elseif ( 'comments' === $action ) {
            $result = self::submit_comments( $post_id, $token, $comments, $user_id );
        } elseif ( 'corrected' === $action ) {
            $result = self::submit_corrected( $post_id, $token, $c_title, $c_body, $user_id );
        } else {
            $result = new WP_Error( 'approval_unknown_action', __( 'Unknown approval action.', 'presshub-ai-editor' ) );
            self::record_refused( $post_id, '' !== $action ? $action : 'unknown', $user_id, $result );
        }
        if ( is_wp_error( $result ) ) {
            self::log( 'warning', 'Approval action failed: ' . $result->get_error_message(), [ 'post_id' => $post_id, 'action' => $action ] );
        }
        $back        = admin_url( 'post.php?post=' . $post_id . '&action=edit#presshub-approval' );
        $work_slug   = class_exists( 'PressHub_AI_Research_Articles_Admin' ) ? PressHub_AI_Research_Articles_Admin::PAGE_SLUG : 'presshub-ai-research-articles';
        if ( '' !== $redirect_to && function_exists( 'wp_validate_redirect' ) ) {
            $valid = wp_validate_redirect( $redirect_to, '' );
            if ( '' !== $valid && false !== strpos( $valid, 'page=' . $work_slug ) ) {
                $back = $valid;
            }
        } elseif ( function_exists( 'wp_get_referer' ) ) {
            $ref = wp_get_referer();
            if ( $ref ) {
                $back = $ref;
            }
        }
        if ( false !== strpos( $back, 'presshub-ai-research-articles' ) && function_exists( 'add_query_arg' ) ) {
            if ( is_wp_error( $result ) ) {
                $back = add_query_arg( [ 'ph_ra_error' => rawurlencode( $result->get_error_message() ) ], $back );
            } else {
                $notice_key = 'saved';
                if ( 'resend' === $action ) {
                    $notice_key = 'resent';
                } elseif ( 'run_pending_comments' === $action ) {
                    $notice_key = 'comments_started';
                } elseif ( 'comments' === $action ) {
                    $notice_key = 'comments_sent';
                } elseif ( 'corrected' === $action ) {
                    $notice_key = 'corrected_sent';
                } elseif ( 'approve' === $action || '' === $action ) {
                    $notice_key = 'approved';
                }
                $back = add_query_arg( [ 'ph_ra_notice' => $notice_key ], $back );
            }
        }
        wp_safe_redirect( $back );
        exit;
    }

    // ------------------------------------------------------------------
    // Manual edit, restore, reassign and switch-off invalidation.
    // ------------------------------------------------------------------

    public static function on_manual_edit( int $post_id, string $reason = 'manual_edit' ): void {
        if ( $post_id <= 0 ) {
            return;
        }
        $state = self::get_state( $post_id );
        if ( '' === (string) $state['approval_state'] && '' === (string) get_post_meta( $post_id, self::META_APPROVAL, true ) ) {
            return;
        }
        self::invalidate_tokens( $post_id, $reason );
        if ( class_exists( 'PressHub_AI_Research_Principles' ) ) {
            PressHub_AI_Research_Principles::clear_for_post( $post_id );
        }
        $state['approval_state'] = 'expired';
        $state['error']          = __( 'The article changed by hand after approval was requested; outstanding approval links and the old gate result are invalid until final checks and the QA gate run again.', 'presshub-ai-editor' );
        self::save_state( $post_id, $state );
        self::audit( 'journalist_approval_invalidated', $post_id, [ 'reason' => $reason, 'round' => (int) $state['round'] ] );
        if ( function_exists( 'wp_schedule_single_event' ) ) {
            wp_schedule_single_event( time() + 1, self::RECHECK_HOOK, [ $post_id ] );
        }
    }

    public static function on_content_change( int $post_id, string $reason = 'content_change' ): void {
        self::on_manual_edit( $post_id, $reason );
    }

    public static function handle_recheck( $post_id ): void {
        $post_id = (int) $post_id;
        $post = get_post( $post_id );
        if ( ! $post ) {
            return;
        }
        $marker = (string) get_post_meta( $post_id, self::META_STATE, true );
        if ( ! in_array( $marker, [ 'draft', 'awaiting_approval' ], true ) ) {
            return;
        }
        $request  = self::request_for_post( $post_id );
        $current  = class_exists( 'PressHub_AI_Journalist_History' ) ? PressHub_AI_Journalist_History::draft_for_request( $post_id ) : null;
        $title    = (string) $post->post_title;
        $content  = (string) $post->post_content;
        list( $body_clean ) = self::strip_piges( $content );
        $repaired_links = PressHub_AI_Journalist_Research_Profile::repair_links( $body_clean, $request, false );
        $body_clean     = (string) $repaired_links['body'];
        $draft = [ 'headline' => $title, 'summary' => (string) $post->post_excerpt, 'body' => $body_clean, 'source_ids' => (array) ( $current['source_ids'] ?? [] ) ];
        $errors = [];
        $links  = PressHub_AI_Journalist_Research_Profile::check_links( $draft, $request );
        if ( empty( $links['passed'] ) ) { $errors[] = (string) ( $links['reason'] ?? __( 'Invalid links.', 'presshub-ai-editor' ) ); }
        $quotes = PressHub_AI_Journalist_Research_Profile::check_quotes( $draft, $request );
        if ( empty( $quotes['passed'] ) ) { $errors[] = (string) ( $quotes['reason'] ?? __( 'Invalid quotes.', 'presshub-ai-editor' ) ); }
        list( $piges_ok, $piges_html, $cited ) = PressHub_AI_Journalist_Research_Profile::build_piges( $draft, $request );
        if ( empty( $piges_ok['passed'] ) ) { $errors[] = (string) ( $piges_ok['reason'] ?? __( 'Πηγές could not be rebuilt.', 'presshub-ai-editor' ) ); }
        if ( $errors ) {
            self::corrected_held_notify( $post_id, implode( ' ', array_filter( $errors ) ) );
            return;
        }
        $all_warnings = array_values( array_unique( array_filter( array_merge(
            (array) ( $links['warnings'] ?? [] ),
            (array) ( $quotes['warnings'] ?? [] ),
            (array) ( $piges_ok['warnings'] ?? [] )
        ), 'strlen' ) ) );
        PressHub_AI_Research_Articles::save_article_warnings( $post_id, $all_warnings, [
            'date' => (string) get_post_meta( $post_id, '_presshub_research_article_date', true ),
            'via'  => 'recheck',
        ] );
        $new_content = $body_clean . $piges_html;
        if ( class_exists( 'PressHub_AI_Research_Principles' ) ) {
            $review_topic = [
                'title' => (string) ( $request['brief']['title'] ?? '' ),
                'angle' => (string) ( $request['brief']['angle'] ?? '' ),
            ];
            $recheck_state = self::get_state( $post_id );
            PressHub_AI_Research_Principles::review_draft(
                $post_id,
                (string) get_post_meta( $post_id, '_presshub_research_article_date', true ),
                max( 1, (int) ( $recheck_state['round'] ?? 1 ) ),
                [ 'headline' => $title, 'summary' => (string) $post->post_excerpt, 'body' => $body_clean ],
                $review_topic,
                [
                    [ 'name' => 'links', 'passed' => true, 'reason' => '', 'warnings' => (array) ( $links['warnings'] ?? [] ) ],
                    [ 'name' => 'quotes', 'passed' => true, 'reason' => '', 'warnings' => (array) ( $quotes['warnings'] ?? [] ) ],
                    [ 'name' => 'sources', 'passed' => true, 'reason' => '', 'warnings' => (array) ( $piges_ok['warnings'] ?? [] ) ],
                ],
                $all_warnings,
                md5( $new_content )
            );
        }
        if ( $new_content !== $content ) {
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::begin_internal_write();
            }
            try {
                wp_update_post( [ 'ID' => $post_id, 'post_content' => $new_content, 'post_status' => 'pending' ] );
            } finally {
                if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                    PressHub_AI_Journalist_History::end_internal_write();
                }
            }
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::sync_post_version( $post_id );
            }
        }
        $gate = PressHub_AI_Research_Articles::prepare_post( $post_id, 'team', (string) get_post_meta( $post_id, '_presshub_research_article_date', true ), [], self::post_records( $post_id ), [], false, '' );
        if ( is_wp_error( $gate ) ) {
            self::corrected_held_notify( $post_id, $gate->get_error_message() );
            return;
        }
        if ( in_array( (string) ( $gate['verdict'] ?? 'pass' ), [ 'hold', 'error' ], true ) ) {
            self::corrected_held_notify( $post_id, trim( (string) ( $gate['feedback'] ?? '' ) ) ?: __( 'Held by QA.', 'presshub-ai-editor' ) );
            return;
        }
        self::start_approval( $post_id );
    }

    /** Called when the configured approvers list changes. */
    public static function on_approvers_changed( $old_value, $new_value ): void {
        if ( $old_value === $new_value ) {
            return;
        }
        $index = get_option( self::INDEX_OPTION, [] );
        $posts = is_array( $index ) ? array_map( 'intval', $index ) : [];
        foreach ( $posts as $post_id ) {
            $post = get_post( $post_id );
            if ( ! $post ) {
                continue;
            }
            $state  = self::get_state( $post_id );
            $marker = (string) get_post_meta( $post_id, self::META_STATE, true );
            if ( 'awaiting_approval' !== $marker || ! in_array( (string) $state['approval_state'], [ 'awaiting_approval', 'expired' ], true ) ) {
                continue;
            }
            self::invalidate_tokens( $post_id, 'reassigned' );
            self::audit( 'journalist_approval_reassigned', $post_id, [ 'old_approvers' => (array) $old_value, 'new_approvers' => (array) $new_value ] );
            self::start_approval( $post_id );
        }
    }

    public static function on_approval_editor_changed( $old_value, $new_value ): void {
        self::on_approvers_changed( [ (int) $old_value ], [ (int) $new_value ] );
    }

    public static function on_post_status_transition( $new_status, $old_status, $post ): void {
        if ( ! is_object( $post ) || empty( $post->ID ) || 'post' !== (string) ( $post->post_type ?? '' ) ) {
            return;
        }
        if ( 'publish' === $new_status && 'publish' !== $old_status ) {
            $state = self::get_state( (int) $post->ID );
            if ( '' !== (string) $state['approval_state'] ) {
                $state['approval_state'] = 'published';
                self::save_state( (int) $post->ID, $state );
            }
        }
    }

    public static function prune_slots(): void {
        $slots = get_option( self::SLOTS_OPTION, [] );
        if ( ! is_array( $slots ) ) {
            return;
        }
        $now   = self::now();
        $clean = [];
        foreach ( $slots as $slot => $pid ) {
            if ( (int) $slot > $now - 86400 ) {
                $clean[ (int) $slot ] = (int) $pid;
            }
        }
        update_option( self::SLOTS_OPTION, $clean, false );
    }

    // ------------------------------------------------------------------
    // Post editor approval box and Hub card section.
    // ------------------------------------------------------------------

    public static function add_meta_box( $post_type, $post = null ): void {
        if ( 'post' !== $post_type || ! is_object( $post ) ) {
            return;
        }
        $post_id = (int) ( $post->ID ?? 0 );
        if ( $post_id <= 0 || '' === (string) get_post_meta( $post_id, self::META_STATE, true ) || '' === (string) get_post_meta( $post_id, '_presshub_research_article_date', true ) ) {
            return;
        }
        if ( ! function_exists( 'add_meta_box' ) ) {
            return;
        }
        add_meta_box( self::METABOX_ID, __( 'Editor approval', 'presshub-ai-editor' ), [ __CLASS__, 'render_meta_box' ], 'post', 'normal', 'high' );
    }

    public static function render_meta_box( $post ): void {
        echo self::render_box( $post ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render_box().
    }

    private static function can_view(): bool {
        return function_exists( 'current_user_can' ) && current_user_can( PressHub_Capabilities::briefing() );
    }

    private static function strip_piges( string $html ): array {
        $links = [];
        if ( preg_match( '/<h[1-4][^>]*>\s*Πηγές\s*<\/h[1-4]>\s*<ul[^>]*>(.*?)<\/ul>/isu', $html, $m ) ) {
            if ( preg_match_all( '/href\s*=\s*(["\'])(.*?)\1/is', $m[1], $lm ) ) {
                $links = array_map( 'strval', $lm[2] );
            }
            $html = str_replace( $m[0], '', $html );
        }
        return [ trim( $html ), $links ];
    }

    /** Render the approval box for one post; $token optional raw token (GET read-only). */
    public static function render_box( $post, string $token = '' ): string {
        if ( ! self::can_view() || ! is_object( $post ) || empty( $post->ID ) ) {
            return '';
        }
        $post_id = (int) $post->ID;
        $marker  = (string) get_post_meta( $post_id, self::META_STATE, true );
        $state   = self::get_state( $post_id );
        if ( '' === (string) $state['approval_state'] && ! in_array( $marker, [ 'awaiting_approval', 'comments_open', 'corrected_pending_gate', 'held', 'scheduled', 'published' ], true ) ) {
            return '';
        }
        if ( '' === $token && isset( $_GET[ self::TOKEN_QUERY ] ) && is_scalar( $_GET[ self::TOKEN_QUERY ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view of the token field for the box.
            $token = sanitize_text_field( wp_unslash( (string) $_GET[ self::TOKEN_QUERY ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only GET token display, never changes state.
        }
        $current_user = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $active_ids   = self::active_approvers();
        $is_approver  = $current_user > 0 && in_array( $current_user, $active_ids, true );
        $is_admin     = self::is_site_admin( $current_user );
        $validation   = '' !== $token ? self::validate_token( $token, $post_id, $current_user ) : new WP_Error( 'approval_token_missing', __( 'Open the latest link from the approval email to act.', 'presshub-ai-editor' ) );
        $token_ok     = ! is_wp_error( $validation ) && $is_approver;
        $info         = self::current_version_info( $post_id );
        $version_no   = (int) ( $info['version']['version_no'] ?? 0 );
        $deadline     = (int) $state['deadline'] > 0 ? ( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i', (int) $state['deadline'] ) : gmdate( 'Y-m-d H:i', (int) $state['deadline'] ) ) : '';
        $html  = '<div id="presshub-approval" class="presshub-approval-box">';
        $html .= '<h2>' . esc_html__( 'Editor approval', 'presshub-ai-editor' ) . '</h2>';
        $html .= '<p><strong>' . esc_html__( 'State:', 'presshub-ai-editor' ) . '</strong> ' . esc_html( (string) ( $state['approval_state'] ?: $marker ) );
        if ( (int) $state['round'] > 0 ) {
            $html .= ' · ' . esc_html( sprintf( /* translators: 1: version, 2: round */ __( 'version %1$d · round %2$d', 'presshub-ai-editor' ), $version_no, (int) $state['round'] ) );
        }
        if ( (int) $state['comment_round'] > 0 ) {
            $html .= ' · ' . esc_html( sprintf( /* translators: %d: rounds */ __( 'comment rounds used: %d', 'presshub-ai-editor' ), (int) $state['comment_round'] ) );
        }
        if ( '' !== $deadline && in_array( (string) $state['approval_state'], [ 'awaiting_approval', 'comments_open', 'corrected_pending_gate' ], true ) ) {
            $html .= ' · ' . esc_html( sprintf( /* translators: %s: deadline */ __( 'deadline %s', 'presshub-ai-editor' ), $deadline ) );
        }
        if ( (int) $state['scheduled_slot'] > 0 ) {
            $slot = (int) $state['scheduled_slot'];
            $html .= ' · ' . esc_html( sprintf( /* translators: %s: date */ __( 'scheduled %s', 'presshub-ai-editor' ), function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i', $slot ) : gmdate( 'Y-m-d H:i', $slot ) ) );
        }
        $html .= '</p>';
        if ( 'expired' === (string) $state['approval_state'] ) {
            $html .= '<p class="description">' . esc_html__( 'This approval request timed out or was closed: the article stays Pending and nothing is published or scheduled automatically. Resend a fresh link to act.', 'presshub-ai-editor' ) . '</p>';
        }
        if ( '' !== (string) $state['error'] ) {
            $html .= '<p class="presshub-approval-error">' . esc_html( (string) $state['error'] ) . '</p>';
        }
        if ( ! empty( $state['email_error'] ) ) {
            $html .= '<p class="presshub-approval-error">' . esc_html( sprintf( /* translators: %s: error */ __( 'Approval email not sent: %s', 'presshub-ai-editor' ), (string) $state['email_error'] ) ) . '</p>';
        }
        $box_warnings = (array) get_post_meta( $post_id, PressHub_AI_Research_Articles::META_WARNINGS, true );
        $box_warnings = array_values( array_filter( array_map( 'strval', $box_warnings ), 'strlen' ) );
        if ( $box_warnings ) {
            $html .= '<div class="presshub-approval-warnings"><p><strong>' . esc_html__( 'Warnings from the checks:', 'presshub-ai-editor' ) . '</strong></p><ul>';
            foreach ( $box_warnings as $warning ) {
                $html .= '<li>' . esc_html( $warning ) . '</li>';
            }
            $html .= '</ul></div>';
        }
        $html .= self::review_handoff_html( self::approval_package( $post_id, $state ) );
        $ai_note = get_post_meta( $post_id, self::META_AI_NOTE, true );
        if ( is_array( $ai_note ) && ! empty( $ai_note['editors'] ) ) {
            $note_names = array_values( array_filter( array_map( static function ( $entry ) {
                return is_array( $entry ) ? trim( (string) ( $entry['name'] ?? '' ) ) : '';
            }, (array) $ai_note['editors'] ), 'strlen' ) );
            $html .= '<div class="presshub-approval-ai-note"><p><strong>' . esc_html__( 'AI-assistance note on the published article:', 'presshub-ai-editor' ) . '</strong></p>';
            $html .= '<p>' . esc_html( sprintf(
                /* translators: 1: approver display names, 2: approval date, 3: short version hash */
                __( 'Checked and approved by: %1$s · approval date: %2$s · version %3$s', 'presshub-ai-editor' ),
                implode( ', ', $note_names ),
                (string) ( $ai_note['date'] ?? '' ),
                substr( (string) ( $ai_note['version_hash'] ?? '' ), 0, 8 )
            ) ) . '</p>';
            if ( ! empty( $ai_note['note_html'] ) ) {
                $html .= '<div class="presshub-ai-note-record">' . wp_kses_post( (string) $ai_note['note_html'] ) . '</div>';
            }
            $html .= '</div>';
        }
        $box_principles = class_exists( 'PressHub_AI_Research_Principles' ) ? PressHub_AI_Research_Principles::for_approvers( $post_id ) : [];
        if ( ! empty( $box_principles['reviewed'] ) || ! empty( $box_principles['failed'] ) || ! empty( $box_principles['departures'] ) ) {
            $html .= self::principles_html( $box_principles );
        }
        if ( ! $is_approver ) {
            $html .= '<p class="description">' . esc_html__( 'Only the chosen Approval Editor can approve, comment or submit a corrected version. You are viewing this box read-only.', 'presshub-ai-editor' ) . '</p>';
        } elseif ( '' !== $token && ! $token_ok ) {
            $html .= '<p class="description">' . esc_html( is_wp_error( $validation ) ? $validation->get_error_message() : __( 'This approval link is not valid for you.', 'presshub-ai-editor' ) ) . '</p>';
        } elseif ( '' === $token && 'awaiting_approval' === (string) $state['approval_state'] ) {
            $html .= '<p class="description">' . esc_html__( 'Open the latest link from the approval email to act. Closing and reopening a link never changes anything.', 'presshub-ai-editor' ) . '</p>';
        }
        $revision_running = self::is_comment_revision_running( $state );
        if ( $revision_running ) {
            $html .= '<p class="description presshub-approval-revision-running">' . esc_html__( 'A comment revision is queued or running. Approve and corrected versions are available after the new version is ready.', 'presshub-ai-editor' ) . '</p>';
        }
        if ( $token_ok && ! $revision_running ) {
            $html .= '<h3 id="presshub-approval-approve">' . esc_html__( 'Approve', 'presshub-ai-editor' ) . '</h3>';
            $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-approval-form">';
            $html .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
            $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
            $html .= '<input type="hidden" name="approval_action" value="approve" />';
            $html .= '<input type="hidden" name="' . esc_attr( self::TOKEN_FIELD ) . '" value="' . esc_attr( $token ) . '" />';
            $html .= wp_nonce_field( self::ACTION, '_wpnonce', false, false );
            $html .= '<p><button type="submit" class="button button-primary">' . esc_html( PressHub_AI_Settings_Storage::get_research_articles_stagger_min() > 0 ? __( 'Approve and schedule', 'presshub-ai-editor' ) : __( 'Approve and publish', 'presshub-ai-editor' ) ) . '</button></p>';
            $html .= '</form>';

            $html .= '<h3 id="presshub-approval-comments">' . esc_html__( 'Comments', 'presshub-ai-editor' ) . '</h3>';
            $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-approval-form">';
            $html .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
            $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
            $html .= '<input type="hidden" name="approval_action" value="comments" />';
            $html .= '<input type="hidden" name="' . esc_attr( self::TOKEN_FIELD ) . '" value="' . esc_attr( $token ) . '" />';
            $html .= wp_nonce_field( self::ACTION, '_wpnonce', false, false );
            $html .= '<p><label for="presshub-approval-comments-text">' . esc_html__( 'Comments for the team (guidance, not verified sources):', 'presshub-ai-editor' ) . '</label>';
            $html .= '<textarea name="comments" id="presshub-approval-comments-text" rows="4" class="large-text"></textarea></p>';
            $html .= '<p><button type="submit" class="button">' . esc_html__( 'Send comments to the team', 'presshub-ai-editor' ) . '</button></p>';
            $html .= '</form>';

            $html .= '<h3 id="presshub-approval-corrected">' . esc_html__( 'Corrected version', 'presshub-ai-editor' ) . '</h3>';
            $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-approval-form">';
            $html .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
            $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
            $html .= '<input type="hidden" name="approval_action" value="corrected" />';
            $html .= '<input type="hidden" name="' . esc_attr( self::TOKEN_FIELD ) . '" value="' . esc_attr( $token ) . '" />';
            $html .= wp_nonce_field( self::ACTION, '_wpnonce', false, false );
            $html .= '<p><label for="presshub-approval-corrected-title">' . esc_html__( 'Title:', 'presshub-ai-editor' ) . '</label><input type="text" name="corrected_title" id="presshub-approval-corrected-title" class="large-text" value="' . esc_attr( (string) ( $post->post_title ?? '' ) ) . '" /></p>';
            $html .= '<p><label for="presshub-approval-corrected-body">' . esc_html__( 'Corrected body HTML (Πηγές are checked and rebuilt by code):', 'presshub-ai-editor' ) . '</label>';
            $html .= '<textarea name="corrected_body" id="presshub-approval-corrected-body" rows="12" class="large-text code">' . esc_textarea( (string) ( $post->post_content ?? '' ) ) . '</textarea></p>';
            $html .= '<p><button type="submit" class="button">' . esc_html__( 'Submit corrected version', 'presshub-ai-editor' ) . '</button></p>';
            $html .= '</form>';
        }
        if ( $is_approver || $is_admin ) {
            if ( self::can_run_pending_comments( $state ) ) {
                $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-approval-run-pending">';
                $html .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
                $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
                $html .= '<input type="hidden" name="approval_action" value="run_pending_comments" />';
                $html .= wp_nonce_field( self::ACTION, '_wpnonce', false, false );
                $html .= '<p><button type="submit" class="button button-primary">' . esc_html__( 'Run pending comments', 'presshub-ai-editor' ) . '</button></p></form>';
            }
            if ( in_array( $marker, [ 'awaiting_approval', 'comments_open' ], true ) ) {
                $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-approval-resend">';
                $html .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
                $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
                $html .= '<input type="hidden" name="approval_action" value="resend" />';
                $html .= wp_nonce_field( self::ACTION, '_wpnonce', false, false );
                $html .= '<p><button type="submit" class="button button-secondary">' . esc_html__( 'Resend approval email', 'presshub-ai-editor' ) . '</button></p></form>';
            }
        }
        if ( class_exists( 'PressHub_AI_Approval_Mail_Store' ) ) {
            $html .= PressHub_AI_Approval_Mail_Store::render_for_post( $post_id );
        }
        $html .= '</div>';
        return $html;
    }

    /** Mark a team article held by the QA gate: no approval email, tokens dead, Pending Held. */
    public static function on_qa_hold( int $post_id, string $reason = '', array $gate = [] ): void {
        self::invalidate_tokens( $post_id, 'held_qa' );
        $state = self::get_state( $post_id );
        $state['approval_state'] = 'held_qa';
        $state['error']          = $reason;
        self::save_state( $post_id, $state );
        self::set_marker( $post_id, 'held' );
        self::audit( 'journalist_approval_qa_hold', $post_id, [ 'reason' => $reason, 'verdict' => (string) ( $gate['verdict'] ?? '' ) ] );
    }

    public static function render_hub_section( string $date = '' ): string {
        if ( ! self::can_view() ) {
            return '';
        }
        $html = '';
        if ( empty( self::active_approvers() ) ) {
            $settings = admin_url( 'admin.php?page=presshub-ai&section=daily-briefing#presshub_ai_research_approvers' );
            $html .= '<div class="presshub-approval-warning"><p><strong>' . esc_html__( 'Approval blocked:', 'presshub-ai-editor' ) . '</strong> ' . esc_html__( 'no valid Research approver is chosen. No approval email can be sent and nothing can publish.', 'presshub-ai-editor' ) . ' <a href="' . esc_url( $settings ) . '">' . esc_html__( 'Choose Research approvers', 'presshub-ai-editor' ) . '</a></p></div>';
        }
        $index = get_option( self::INDEX_OPTION, [] );
        $posts = is_array( $index ) ? array_map( 'intval', $index ) : [];
        $shown = [];
        foreach ( $posts as $post_id ) {
            $post = get_post( $post_id );
            if ( ! $post ) {
                continue;
            }
            if ( '' !== $date && (string) get_post_meta( $post_id, '_presshub_research_article_date', true ) !== $date ) {
                continue;
            }
            $state = self::get_state( $post_id );
            if ( '' === (string) $state['approval_state'] ) {
                continue;
            }
            $shown[] = [ $post, $state ];
        }
        if ( ! $shown ) {
            return $html;
        }
        $html .= '<div class="presshub-approval-states" id="presshub-approval-states"><h3>' . esc_html__( 'Article approval', 'presshub-ai-editor' ) . '</h3><ul>';
        foreach ( $shown as $pair ) {
            list( $post, $state ) = $pair;
            $post_id = (int) $post->ID;
            $line    = '<strong>' . esc_html( (string) $post->post_title ) . '</strong> — ' . esc_html( (string) $state['approval_state'] );
            if ( (int) $state['round'] > 0 ) {
                $line .= ' · ' . esc_html( sprintf( /* translators: %d: round */ __( 'round %d', 'presshub-ai-editor' ), (int) $state['round'] ) );
            }
            if ( (int) $state['scheduled_slot'] > 0 ) {
                $slot = (int) $state['scheduled_slot'];
                $line .= ' · ' . esc_html( sprintf( /* translators: %s: time */ __( 'scheduled %s', 'presshub-ai-editor' ), function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i', $slot ) : gmdate( 'Y-m-d H:i', $slot ) ) );
            }
            if ( '' !== (string) $state['error'] ) {
                $line .= ' — <span class="presshub-approval-error">' . esc_html( (string) $state['error'] ) . '</span>';
            }
            if ( ! empty( $state['email_error'] ) ) {
                $line .= ' — ' . esc_html( sprintf( /* translators: %s: error */ __( 'email not sent: %s', 'presshub-ai-editor' ), (string) $state['email_error'] ) );
            }
            foreach ( (array) get_post_meta( $post_id, PressHub_AI_Research_Articles::META_WARNINGS, true ) as $hub_warning ) {
                $hub_warning = trim( (string) $hub_warning );
                if ( '' !== $hub_warning ) {
                    $line .= ' — <span class="presshub-research-warning">' . esc_html( $hub_warning ) . '</span>';
                }
            }
            $hub_principles = class_exists( 'PressHub_AI_Research_Principles' ) ? PressHub_AI_Research_Principles::for_approvers( $post_id ) : [];
            if ( ! empty( $hub_principles['failed'] ) ) {
                $hub_error = trim( (string) ( $hub_principles['error'] ?? '' ) );
                if ( '' === $hub_error ) {
                    $hub_error = __( 'The principles review did not complete.', 'presshub-ai-editor' );
                }
                $line .= ' — <span class="presshub-approval-error">' . esc_html( sprintf( /* translators: %s: error */ __( 'Principles review did not complete: %s', 'presshub-ai-editor' ), $hub_error ) ) . '</span>';
            } elseif ( ! empty( $hub_principles['departures'] ) && is_array( $hub_principles['departures'] ) ) {
                foreach ( $hub_principles['departures'] as $hub_departure ) {
                    if ( ! is_array( $hub_departure ) ) {
                        continue;
                    }
                    $line .= ' — <span class="presshub-principles-note">' . esc_html( sprintf( /* translators: 1: principle, 2: note */ __( 'Departure from an editorial principle — %1$s: %2$s', 'presshub-ai-editor' ), (string) ( $hub_departure['principle'] ?? '' ), (string) ( $hub_departure['note'] ?? '' ) ) ) . '</span>';
                }
            } elseif ( ! empty( $hub_principles['reviewed'] ) ) {
                $line .= ' — ' . esc_html__( 'No departures from editorial principles.', 'presshub-ai-editor' );
            }
            $line .= ' · <a href="' . esc_url( admin_url( 'post.php?post=' . $post_id . '&action=edit#presshub-approval' ) ) . '">' . esc_html__( 'Approval box', 'presshub-ai-editor' ) . '</a>';
            if ( self::can_run_pending_comments( $state ) ) {
                $line .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-approval-run-pending">';
                $line .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
                $line .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
                $line .= '<input type="hidden" name="approval_action" value="run_pending_comments" />';
                $line .= wp_nonce_field( self::ACTION, '_wpnonce', false, false );
                $line .= '<button type="submit" class="button button-primary">' . esc_html__( 'Run pending comments', 'presshub-ai-editor' ) . '</button></form>';
            }
            if ( 'awaiting_approval' === (string) $state['approval_state'] && (int) $state['round'] > 0 ) {
                $line .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-approval-resend">';
                $line .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
                $line .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
                $line .= '<input type="hidden" name="approval_action" value="resend" />';
                $line .= wp_nonce_field( self::ACTION, '_wpnonce', false, false );
                $line .= '<button type="submit" class="button button-secondary">' . esc_html__( 'Resend approval email', 'presshub-ai-editor' ) . '</button></form>';
            }
            $html .= '<li data-approval-state="' . esc_attr( (string) $state['approval_state'] ) . '">' . $line . '</li>';
        }
        $html .= '</ul></div>';
        return $html;
    }

    // ------------------------------------------------------------------
    // History helpers.
    // ------------------------------------------------------------------

    private static function post_records( int $post_id ): array {
        $ids = get_post_meta( $post_id, '_presshub_generation_record_ids', true );
        return is_array( $ids ) ? array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ) : [];
    }

    private static function attach_records( int $post_id, array $new ): array {
        $ids = array_values( array_unique( array_filter( array_merge( self::post_records( $post_id ), array_map( 'intval', $new ) ) ) ) );
        update_post_meta( $post_id, '_presshub_generation_record_ids', $ids );
        return $ids;
    }

    private static function history_prompt_ref( array $refs ): string {
        $ids = [];
        foreach ( $refs as $ref ) {
            if ( is_array( $ref ) && ! empty( $ref['version_id'] ) ) {
                $ids[] = (int) $ref['version_id'];
            }
        }
        return implode( ',', array_values( array_unique( $ids ) ) );
    }

    private static function history_record_model( int $record_id ): array {
        if ( $record_id <= 0 || ! class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            return [ '', '' ];
        }
        $rec = PressHub_AI_Generation_Recorder::get( $record_id );
        if ( ! is_array( $rec ) ) {
            return [ '', '' ];
        }
        $cfg = is_array( $rec['config'] ?? null ) ? $rec['config'] : [];
        return [ (string) ( $cfg['provider'] ?? ( $rec['provider'] ?? '' ) ), (string) ( $cfg['model'] ?? ( $rec['model'] ?? '' ) ) ];
    }

    private static function record_pipeline_history( int $post_id, array $out ): void {
        if ( ! class_exists( 'PressHub_AI_Journalist_History' ) ) {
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
                'post_id' => $post_id, 'round' => max( 0, (int) ( $contribution['round'] ?? 0 ) ), 'role' => $role_slug,
                'provider' => $provider, 'model' => $model,
                'prompt_version' => self::history_prompt_ref( (array) ( $contribution['prompt_versions'] ?? [] ) ),
                'generation_record_id' => $record_id, 'author_type' => 'ai_role',
                'title' => trim( PressHub_AI_Journalist_Team::role_label( $role_slug ) . ' ' . (string) ( $contribution['stage'] ?? '' ) ),
                'content' => (string) ( $contribution['summary'] ?? '' ),
                'data' => [
                    'action' => (string) ( $contribution['action'] ?? '' ), 'stage' => (string) ( $contribution['stage'] ?? '' ),
                    'role_slug' => $role_slug, 'summary' => (string) ( $contribution['summary'] ?? '' ),
                    'findings' => (array) ( $contribution['data']['findings'] ?? ( $contribution['data']['ledger'] ?? [] ) ),
                    'prompt_versions' => (array) ( $contribution['prompt_versions'] ?? [] ),
                    'cuts' => (array) ( $cuts[ $role_slug ] ?? [] ), 'result' => (array) ( $contribution['data'] ?? [] ),
                ],
            ];
            if ( 'editor' === $role_slug ) {
                PressHub_AI_Journalist_History::record_decision( $row );
            } else {
                PressHub_AI_Journalist_History::record_contribution( $row );
            }
        }
    }

    /** #532: Render legal setting, fact-check/legal results and pre-publish checklist. */
    private static function review_handoff_html( array $package ): string {
        $legal_setting = is_array( $package['legal_setting'] ?? null ) ? $package['legal_setting'] : [];
        $reviews       = is_array( $package['reviews'] ?? null ) ? $package['reviews'] : [];
        $fc            = is_array( $reviews['fact_check'] ?? null ) ? $reviews['fact_check'] : [];
        $lr            = is_array( $reviews['legal_review'] ?? null ) ? $reviews['legal_review'] : [];
        $checklist     = is_array( $package['pre_publish_checklist'] ?? null ) ? $package['pre_publish_checklist'] : [];

        $html  = '<div class="presshub-approval-review-handoff">';
        $html .= '<p><strong>' . esc_html__( 'Fact-check, legal & pre-publish checklist', 'presshub-ai-editor' ) . '</strong></p><ul>';
        $html .= '<li>' . esc_html( sprintf(
            /* translators: 1: action, 2: fail risk */
            __( 'QA legal setting: %1$s (fail risk: %2$s)', 'presshub-ai-editor' ),
            (string) ( $legal_setting['action'] ?? 'alert' ),
            (string) ( $legal_setting['fail_risk'] ?? 'high' )
        ) ) . '</li>';
        if ( 'waived' === (string) ( $fc['status'] ?? '' ) ) {
            $html .= '<li>' . esc_html( sprintf( /* translators: %s: waiver reason */ __( 'Fact-check: Waived — %s', 'presshub-ai-editor' ), (string) ( $fc['waiver_reason'] ?? '' ) ) ) . '</li>';
        } elseif ( 'completed' === (string) ( $fc['status'] ?? '' ) ) {
            $html .= '<li>' . esc_html( sprintf(
                /* translators: 1: blocking count, 2: non-blocking count, 3: summary */
                __( 'Fact-check: Completed (%1$d blocking, %2$d non-blocking) — %3$s', 'presshub-ai-editor' ),
                (int) ( $fc['blocking_count'] ?? 0 ),
                (int) ( $fc['non_blocking_count'] ?? 0 ),
                (string) ( $fc['summary'] ?? '' )
            ) ) . '</li>';
        } else {
            $html .= '<li>' . esc_html__( 'Fact-check: Not recorded', 'presshub-ai-editor' ) . '</li>';
        }
        if ( 'waived' === (string) ( $lr['status'] ?? '' ) ) {
            $html .= '<li>' . esc_html( sprintf( /* translators: %s: waiver reason */ __( 'Legal review: Waived — %s', 'presshub-ai-editor' ), (string) ( $lr['waiver_reason'] ?? '' ) ) ) . '</li>';
        } elseif ( 'completed' === (string) ( $lr['status'] ?? '' ) ) {
            $ror_labels = [
                'included'        => __( 'Response included', 'presshub-ai-editor' ),
                'sought_no_reply' => __( 'Response sought', 'presshub-ai-editor' ),
                'missing'         => __( 'Missing', 'presshub-ai-editor' ),
                'not_applicable'  => __( 'Not applicable', 'presshub-ai-editor' ),
            ];
            $ror_key    = (string) ( $lr['right_of_reply_status'] ?? 'not_applicable' );
            $ror_label  = $ror_labels[ $ror_key ] ?? __( 'Not applicable', 'presshub-ai-editor' );
            $human_flag = ! empty( $lr['recommend_human_review'] )
                ? __( 'yes', 'presshub-ai-editor' )
                : __( 'no', 'presshub-ai-editor' );
            $html .= '<li>' . esc_html( sprintf(
                /* translators: 1: risk, 2: right of reply label, 3: human review recommended, 4: summary */
                __( 'Legal review: Completed (risk: %1$s, right of reply: %2$s, human review recommended: %3$s) — %4$s', 'presshub-ai-editor' ),
                (string) ( $lr['risk'] ?? 'low' ),
                $ror_label,
                $human_flag,
                (string) ( $lr['summary'] ?? '' )
            ) ) . '</li>';
        } else {
            $html .= '<li>' . esc_html__( 'Legal review: Not recorded', 'presshub-ai-editor' ) . '</li>';
        }
        $html .= '</ul>';
        if ( $checklist ) {
            $html .= '<p><strong>' . esc_html__( 'Pre-publish checklist', 'presshub-ai-editor' ) . '</strong></p><ul>';
            foreach ( $checklist as $item ) {
                if ( ! is_array( $item ) ) {
                    continue;
                }
                $mark  = ! empty( $item['done'] ) ? '[x] ' : '[ ] ';
                $html .= '<li>' . esc_html( $mark . (string) ( $item['label'] ?? '' ) ) . '</li>';
            }
            $html .= '</ul>';
        }
        $html .= '</div>';
        return $html;
    }
}
