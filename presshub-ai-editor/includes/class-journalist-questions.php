<?php
/**
 * PressHub_AI_Journalist_Questions — questions to human editors during
 * drafting (#428 slice 4, #442).
 *
 * Stores each question request in its own {prefix}presshub_ table, sends one
 * question-alert email to the Approval Editor when a valid editor is set
 * (else the Editor Notification Email/site administrator email), schedules
 * the answer deadline, shows the question in a WordPress admin notice, the
 * Daily Briefing Hub research card and the working post editor's Team
 * question box, and handles answer/decline actions with the Daily Briefing
 * permission, a single-use security code and audit logging.
 *
 * Human answers are guidance only: they are saved as contributions, never
 * added to the verified source list, and can never be quoted as sources.
 *
 * @package PressHub_AI_Editor
 * @since 2.125.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Journalist_Questions {

    const DB_VERSION    = '1.0.0';
    const DB_OPTION     = 'presshub_ai_journalist_team_questions_db_version';
    const TABLE_SUFFIX  = 'presshub_journalist_team_questions';
    const ANSWER_ACTION = 'presshub_ai_journalist_team_question_answer';
    const TIMEOUT_HOOK  = 'presshub_ai_journalist_team_question_timeout';
    const META_CONTRIBUTIONS = '_presshub_journalist_team_human_contributions';
    const META_OPEN_QUESTIONS = '_presshub_journalist_team_open_questions';

    /** Clock override for timeout tests. */
    private static ?int $now = null;

    public static function set_now( ?int $now ): void {
        self::$now = $now;
    }

    public static function now(): int {
        return null !== self::$now ? (int) self::$now : time();
    }

    public static function table(): string {
        global $wpdb;
        return ( isset( $wpdb->prefix ) ? (string) $wpdb->prefix : 'wp_' ) . self::TABLE_SUFFIX;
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
            post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            work_key varchar(191) NOT NULL DEFAULT '',
            date varchar(10) NOT NULL DEFAULT '',
            topic_key varchar(191) NOT NULL DEFAULT '',
            question longtext NOT NULL,
            reason longtext NOT NULL,
            blocking tinyint(1) NOT NULL DEFAULT 1,
            choices longtext NOT NULL,
            evidence_summary longtext NOT NULL,
            source_links longtext NOT NULL,
            draft_version bigint(20) unsigned NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'pending',
            answer longtext NOT NULL,
            decline_reason longtext NOT NULL,
            answered_by bigint(20) unsigned NOT NULL DEFAULT 0,
            answered_at bigint(20) unsigned NOT NULL DEFAULT 0,
            expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
            state longtext NOT NULL,
            contributions longtext NOT NULL,
            late_answer longtext NOT NULL,
            late_by bigint(20) unsigned NOT NULL DEFAULT 0,
            late_at bigint(20) unsigned NOT NULL DEFAULT 0,
            email_sent tinyint(1) NOT NULL DEFAULT 0,
            email_error varchar(255) NOT NULL DEFAULT '',
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY post_id (post_id),
            KEY work_key (work_key),
            KEY status (status)
        ) {$charset};";
        if ( function_exists( 'dbDelta' ) ) {
            dbDelta( $sql );
        } else {
            $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- static DDL for the plugin's own table.
        }
    }

    private static function ensure_table(): void {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return;
        }
        $table = self::table();
        // The unit-test wpdb stores custom tables in $wpdb->tables without the
        // core 'posts' key; real WordPress has 'posts' in $wpdb->tables.
        if ( isset( $wpdb->tables ) && is_array( $wpdb->tables ) && isset( $wpdb->tables['posts'] ) ) {
            if ( self::DB_VERSION !== (string) get_option( self::DB_OPTION, '' ) ) {
                self::create_table();
                update_option( self::DB_OPTION, self::DB_VERSION, false );
            }
            return;
        }
        if ( ! isset( $wpdb->tables[ $table ] ) ) {
            self::create_table();
        }
    }

    private static bool $hooks_registered = false;

    public static function register_hooks(): void {
        if ( self::$hooks_registered || ! function_exists( 'add_action' ) ) {
            return;
        }
        self::$hooks_registered = true;
        add_action( 'admin_post_' . self::ANSWER_ACTION, [ __CLASS__, 'handle_answer' ] );
        add_action( self::TIMEOUT_HOOK, [ __CLASS__, 'handle_timeout' ] );
        add_action( 'admin_notices', [ __CLASS__, 'print_admin_notice' ] );
        add_action( 'add_meta_boxes', [ __CLASS__, 'register_meta_box' ], 10, 2 );
        add_action( 'before_delete_post', [ __CLASS__, 'on_delete_post' ] );
    }

    // ------------------------------------------------------------------
    // Storage.
    // ------------------------------------------------------------------

    /** @return array<int,array> All question rows, oldest first. */
    private static function all_rows(): array {
        global $wpdb;
        self::ensure_table();
        $table = self::table();
        $rows  = method_exists( $wpdb, 'get_results' ) ? $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id ASC", ARRAY_A ) : []; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the plugin prefix.
        $out   = [];
        foreach ( (array) $rows as $row ) {
            $out[] = is_array( $row ) ? self::cast_row( $row ) : self::cast_row( (array) $row );
        }
        usort( $out, static function ( $a, $b ) { return (int) $a['id'] <=> (int) $b['id']; } );
        return $out;
    }

    private static function cast_row( array $row ): array {
        $row['id']            = (int) ( $row['id'] ?? 0 );
        $row['post_id']       = (int) ( $row['post_id'] ?? 0 );
        $row['blocking']      = (int) ( $row['blocking'] ?? 1 );
        $row['draft_version'] = (int) ( $row['draft_version'] ?? 0 );
        $row['answered_by']   = (int) ( $row['answered_by'] ?? 0 );
        $row['answered_at']   = (int) ( $row['answered_at'] ?? 0 );
        $row['expires_at']    = (int) ( $row['expires_at'] ?? 0 );
        $row['late_by']       = (int) ( $row['late_by'] ?? 0 );
        $row['late_at']       = (int) ( $row['late_at'] ?? 0 );
        $row['email_sent']    = (int) ( $row['email_sent'] ?? 0 );
        $row['created_at']    = (int) ( $row['created_at'] ?? 0 );
        $row['updated_at']    = (int) ( $row['updated_at'] ?? 0 );
        return $row;
    }

    public static function get_question( int $id ): ?array {
        if ( $id <= 0 ) {
            return null;
        }
        foreach ( self::all_rows() as $row ) {
            if ( (int) $row['id'] === $id ) {
                return $row;
            }
        }
        return null;
    }

    public static function get_for_post( int $post_id ): array {
        if ( $post_id <= 0 ) {
            return [];
        }
        return array_values( array_filter( self::all_rows(), static function ( $r ) use ( $post_id ) {
            return (int) $r['post_id'] === $post_id;
        } ) );
    }

    public static function get_for_work( string $work_key ): array {
        $work_key = (string) $work_key;
        if ( '' === $work_key ) {
            return [];
        }
        return array_values( array_filter( self::all_rows(), static function ( $r ) use ( $work_key ) {
            return (string) $r['work_key'] === $work_key;
        } ) );
    }

    public static function get_pending( int $post_id = 0, string $date = '' ): array {
        return array_values( array_filter( self::all_rows(), static function ( $r ) use ( $post_id, $date ) {
            if ( 'pending' !== (string) $r['status'] ) {
                return false;
            }
            if ( $post_id > 0 && (int) $r['post_id'] !== $post_id ) {
                return false;
            }
            if ( '' !== $date && (string) $r['date'] !== $date ) {
                return false;
            }
            return true;
        } ) );
    }

    public static function get_open( int $post_id = 0, string $date = '' ): array {
        return array_values( array_filter( self::all_rows(), static function ( $r ) use ( $post_id, $date ) {
            if ( 'open' !== (string) $r['status'] ) {
                return false;
            }
            if ( $post_id > 0 && (int) $r['post_id'] !== $post_id ) {
                return false;
            }
            if ( '' !== $date && (string) $r['date'] !== $date ) {
                return false;
            }
            return true;
        } ) );
    }

    /** Count every question request made for one article (all statuses). */
    public static function count_questions( string $work_key, int $post_id = 0 ): int {
        $n = 0;
        foreach ( self::all_rows() as $row ) {
            if ( $post_id > 0 && (int) $row['post_id'] === $post_id ) {
                $n++;
                continue;
            }
            if ( '' !== $work_key && (string) $row['work_key'] === $work_key ) {
                $n++;
            }
        }
        return $n;
    }

    /** Human contributions recorded on questions for one post. */
    public static function get_contributions( int $post_id ): array {
        $out = [];
        foreach ( self::get_for_post( $post_id ) as $row ) {
            $list = json_decode( (string) $row['contributions'], true );
            if ( is_array( $list ) ) {
                foreach ( $list as $c ) {
                    if ( is_array( $c ) ) {
                        $out[] = $c;
                    }
                }
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Asking a question.
    // ------------------------------------------------------------------

    /**
     * Create one question request, enforce the per-article max and one waiting
     * question, send the alert email and schedule the timeout.
     *
     * @return array|WP_Error Question row or WP_Error.
     */
    public static function ask( array $args ) {
        global $wpdb;
        self::ensure_table();
        $max = PressHub_AI_Settings_Storage::get_journalist_max_human_questions();
        if ( $max <= 0 ) {
            return new WP_Error( 'questions_disabled', __( 'Questions to human editors are turned off (maximum 0 per article).', 'presshub-ai-editor' ) );
        }
        $date      = isset( $args['date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $args['date'] ) ? (string) $args['date'] : ( function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', self::now() ) : gmdate( 'Y-m-d', self::now() ) );
        $topic_key = sanitize_title( (string) ( $args['topic_key'] ?? '' ) );
        $work_key  = (string) ( $args['work_key'] ?? ( $date . ':' . $topic_key ) );
        $post_id   = max( 0, (int) ( $args['post_id'] ?? 0 ) );
        $question  = trim( sanitize_textarea_field( (string) ( $args['question'] ?? '' ) ) );
        $reason    = trim( sanitize_textarea_field( (string) ( $args['reason'] ?? '' ) ) );
        if ( '' === $question ) {
            $question = '' !== $reason ? $reason : __( 'The Editor asked for human input.', 'presshub-ai-editor' );
        }
        foreach ( self::all_rows() as $row ) {
            if ( 'pending' !== (string) $row['status'] ) {
                continue;
            }
            if ( ( $post_id > 0 && (int) $row['post_id'] === $post_id ) || ( '' !== $work_key && (string) $row['work_key'] === $work_key ) ) {
                return new WP_Error( 'question_waiting', __( 'One question may wait for a human editor at a time; the team question is still open.', 'presshub-ai-editor' ) );
            }
        }
        if ( self::count_questions( $work_key, $post_id ) >= $max ) {
            return new WP_Error( 'question_limit', sprintf( /* translators: %d: max questions */ __( 'The maximum number of questions to human editors for this article has been reached (%d).', 'presshub-ai-editor' ), $max ) );
        }
        $blocking = array_key_exists( 'blocking', $args ) ? ( ! empty( $args['blocking'] ) && 'false' !== $args['blocking'] && '0' !== $args['blocking'] ) : true;
        $choices  = [];
        foreach ( (array) ( $args['choices'] ?? [] ) as $choice ) {
            if ( is_scalar( $choice ) && '' !== trim( (string) $choice ) ) {
                $choices[] = sanitize_text_field( (string) $choice );
            }
        }
        $links = [];
        foreach ( (array) ( $args['source_links'] ?? [] ) as $link ) {
            if ( ! is_array( $link ) ) {
                continue;
            }
            $url = esc_url_raw( (string) ( $link['url'] ?? '' ) );
            if ( '' === $url ) {
                continue;
            }
            $links[] = [ 'title' => sanitize_text_field( (string) ( $link['title'] ?? '' ) ), 'url' => $url ];
        }
        $wait_min   = PressHub_AI_Settings_Storage::get_journalist_human_answer_wait_min();
        $expires_at = isset( $args['expires_at'] ) && is_numeric( $args['expires_at'] ) ? (int) $args['expires_at'] : self::now() + $wait_min * 60;
        $state      = $args['state'] ?? [];
        if ( is_array( $state ) ) {
            $state = wp_json_encode( $state );
        }
        $now = self::now();
        $row = [
            'post_id'          => $post_id,
            'work_key'         => substr( $work_key, 0, 191 ),
            'date'             => $date,
            'topic_key'        => substr( $topic_key, 0, 191 ),
            'question'         => $question,
            'reason'           => $reason,
            'blocking'         => $blocking ? 1 : 0,
            'choices'          => wp_json_encode( $choices, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
            'evidence_summary' => sanitize_textarea_field( (string) ( $args['evidence_summary'] ?? '' ) ),
            'source_links'     => wp_json_encode( $links, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
            'draft_version'    => max( 0, (int) ( $args['draft_version'] ?? 0 ) ),
            'status'           => 'pending',
            'answer'           => '',
            'decline_reason'   => '',
            'answered_by'      => 0,
            'answered_at'      => 0,
            'expires_at'       => $expires_at,
            'state'            => (string) $state,
            'contributions'    => '[]',
            'late_answer'      => '',
            'late_by'          => 0,
            'late_at'          => 0,
            'email_sent'       => 0,
            'email_error'      => '',
            'created_at'       => $now,
            'updated_at'       => $now,
        ];
        $ok = $wpdb->insert( self::table(), $row );
        if ( false === $ok ) {
            return new WP_Error( 'question_save_failed', __( 'The team question could not be saved.', 'presshub-ai-editor' ) );
        }
        $id  = (int) $wpdb->insert_id;
        $saved = self::get_question( $id );
        if ( null === $saved ) {
            return new WP_Error( 'question_save_failed', __( 'The team question could not be loaded after saving.', 'presshub-ai-editor' ) );
        }
        if ( function_exists( 'wp_schedule_single_event' ) ) {
            wp_schedule_single_event( $expires_at, self::TIMEOUT_HOOK, [ $id ] );
        }
        self::notify_email( $id );
        self::audit( 'journalist_question_asked', $saved, [ 'blocking' => $blocking ] );
        return self::get_question( $id ) ?? $saved;
    }

    public static function update_question( int $id, array $data ): ?array {
        global $wpdb;
        self::ensure_table();
        $data['updated_at'] = self::now();
        $wpdb->update( self::table(), $data, [ 'id' => $id ] );
        return self::get_question( $id );
    }

    // ------------------------------------------------------------------
    // Email alert.
    // ------------------------------------------------------------------

    /** Recipient: first valid Research approver, else Editor Notification Email, else site admin email. */
    public static function alert_recipient(): string {
        $approvers = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_approvers() : [];
        foreach ( $approvers as $approver ) {
            $approver = (int) $approver;
            if ( $approver > 0 && function_exists( 'get_userdata' ) ) {
                $user = get_userdata( $approver );
                if ( $user && ! empty( $user->user_email ) ) {
                    $email = sanitize_email( (string) $user->user_email );
                    $valid = function_exists( 'is_email' ) ? (bool) is_email( $email ) : ( false !== strpos( $email, '@' ) );
                    $can   = function_exists( 'user_can' ) ? user_can( $approver, PressHub_Capabilities::briefing() ) : true;
                    if ( $valid && $can ) {
                        return $email;
                    }
                }
            }
        }
        $email = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_qa_editor_email() : '';
        if ( '' !== $email ) {
            return $email;
        }
        $admin = sanitize_email( (string) get_option( 'admin_email', '' ) );
        return ( function_exists( 'is_email' ) ? is_email( $admin ) : ( false !== strpos( $admin, '@' ) ) ) ? $admin : '';
    }

    /** @return array{0:bool,1:string} Whether reply-by-email is usable and the approval mailbox address. */
    private static function reply_email_config(): array {
        if ( ! class_exists( 'PressHub_AI_Approval_Mailbox' ) ) {
            return [ false, '' ];
        }
        if ( ! PressHub_AI_Approval_Mailbox::is_enabled() || ! PressHub_AI_Approval_Mailbox::is_configured() ) {
            return [ false, '' ];
        }
        $address = PressHub_AI_Approval_Mailbox::reply_address();
        return '' !== $address ? [ true, $address ] : [ false, '' ];
    }

    private static function decoded_row_state( array $row ): array {
        $state = json_decode( (string) ( $row['state'] ?? '' ), true );
        if ( ! is_array( $state ) ) {
            return [];
        }
        // Pipeline questions wrap the engine state under "state" (pause_for_question);
        // escalation questions store orchestrator_notice at the top level.
        $inner = is_array( $state['state'] ?? null ) ? $state['state'] : [];
        if ( $inner ) {
            if ( ! array_key_exists( 'orchestrator_notice', $inner ) && array_key_exists( 'orchestrator_notice', $state ) ) {
                $inner['orchestrator_notice'] = $state['orchestrator_notice'];
            }
            return $inner;
        }
        return $state;
    }

    private static function is_escalation( array $row, array $state ): bool {
        if ( is_array( $state['orchestrator_notice'] ?? null ) ) {
            return true;
        }
        return in_array( (string) ( $row['reason'] ?? '' ), [ 'stuck_or_unsure', 'max_turns_per_article', 'max_turns_per_round', 'max_cost_per_article', 'max_cost_per_day', 'invalid_plan', 'code_checks_failed' ], true );
    }

    private static function is_limit_escalation( string $code ): bool {
        return in_array( $code, [ 'max_turns_per_article', 'max_turns_per_round', 'max_cost_per_article', 'max_cost_per_day' ], true );
    }

    /** Plain-language reason for the email (never the raw escalation code). */
    private static function reason_text( array $row, array $state, bool $is_escalation ): string {
        $reason = trim( (string) ( $row['reason'] ?? '' ) );
        if ( ! $is_escalation ) {
            return '' !== $reason ? $reason : __( 'The team needs an answer from you to continue.', 'presshub-ai-editor' );
        }
        $code = sanitize_key( $reason );
        if ( '' === $code && is_array( $state['orchestrator_notice'] ?? null ) ) {
            $code = sanitize_key( (string) ( $state['orchestrator_notice']['code'] ?? '' ) );
        }
        $map = [
            'stuck_or_unsure'       => __( 'The research team is stuck or unsure how to continue and needs your decision.', 'presshub-ai-editor' ),
            'max_turns_per_article' => __( 'The team reached the turn limit for this article before it could finish.', 'presshub-ai-editor' ),
            'max_turns_per_round'   => __( 'The team reached the turn limit for this round before it could finish.', 'presshub-ai-editor' ),
            'max_cost_per_article'  => __( 'The team reached the estimated cost limit for this article.', 'presshub-ai-editor' ),
            'max_cost_per_day'      => __( 'The team reached the estimated cost limit for today.', 'presshub-ai-editor' ),
            'invalid_plan'          => __( 'The team returned an invalid plan and needs your decision.', 'presshub-ai-editor' ),
            'code_checks_failed'    => __( 'The draft did not pass the team code checks and needs your decision.', 'presshub-ai-editor' ),
        ];
        if ( isset( $map[ $code ] ) ) {
            return $map[ $code ];
        }
        $human = trim( str_replace( '_', ' ', $code ) );
        if ( '' === $human ) {
            return __( 'The research team needs your decision to continue.', 'presshub-ai-editor' );
        }
        return sprintf( /* translators: %s: escalation reason */ __( 'The research team stopped: %s.', 'presshub-ai-editor' ), $human );
    }

    /** @return array<string,string> Marker/choice => what happens on it. */
    private static function escalation_actions( string $code, bool $is_escalation ): array {
        if ( ! $is_escalation ) {
            return [];
        }
        if ( self::is_limit_escalation( $code ) ) {
            return [
                'CONTINUE'  => __( 'authorize another round so the team keeps researching', 'presshub-ai-editor' ),
                'WRITE NOW' => __( 'have the writer draft with the evidence gathered so far', 'presshub-ai-editor' ),
                'STOP'      => __( 'drop this topic for today', 'presshub-ai-editor' ),
            ];
        }
        return [
            'ANSWER: <your guidance>' => __( 'tell the team the fact or decision it needs so it can continue', 'presshub-ai-editor' ),
            'WRITE NOW'               => __( 'have the writer draft with the evidence gathered so far', 'presshub-ai-editor' ),
            'STOP'                    => __( 'drop this topic for today', 'presshub-ai-editor' ),
        ];
    }

    private static function latest_work_request( int $post_id ): array {
        if ( $post_id <= 0 || ! class_exists( 'PressHub_AI_Journalist_History' ) || ! method_exists( 'PressHub_AI_Journalist_History', 'history' ) ) {
            return [];
        }
        $data = [];
        foreach ( (array) PressHub_AI_Journalist_History::history( $post_id ) as $history_row ) {
            if ( 'work_request' === (string) ( $history_row['kind'] ?? '' ) && is_array( $history_row['data'] ?? null ) ) {
                $data = $history_row['data'];
            }
        }
        return $data;
    }

    private static function run_topic_for( string $date, string $topic_key ): array {
        if ( '' === $date || '' === $topic_key || ! class_exists( 'PressHub_AI_Research_Articles' ) ) {
            return [];
        }
        $state = PressHub_AI_Research_Articles::get_run_state( $date );
        if ( ! is_array( $state ) ) {
            return [];
        }
        $slug = sanitize_title( $topic_key );
        foreach ( (array) ( $state['topics'] ?? [] ) as $topic ) {
            if ( is_array( $topic ) && sanitize_title( (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) ) ) === $slug ) {
                return $topic;
            }
        }
        return [];
    }

    /** Article context, plain-language reason, choices and progress for the question email. */
    private static function email_context( array $row ): array {
        $post_id = (int) ( $row['post_id'] ?? 0 );
        $state   = self::decoded_row_state( $row );
        $req     = is_array( $state['req'] ?? null ) ? $state['req'] : [];
        $notice  = is_array( $state['orchestrator_notice'] ?? null ) ? $state['orchestrator_notice'] : [];
        $work    = self::latest_work_request( $post_id );
        $topic   = self::run_topic_for( (string) ( $row['date'] ?? '' ), (string) ( $row['topic_key'] ?? '' ) );
        $post    = ( $post_id > 0 && function_exists( 'get_post' ) ) ? get_post( $post_id ) : null;
        $first   = static function ( array $candidates ): string {
            foreach ( $candidates as $candidate ) {
                if ( is_scalar( $candidate ) && '' !== trim( (string) $candidate ) ) {
                    return trim( (string) $candidate );
                }
            }
            return '';
        };
        $title = $first( [
            is_object( $post ) ? (string) ( $post->post_title ?? '' ) : '',
            (string) ( $req['brief']['title'] ?? '' ),
            (string) ( $work['brief']['title'] ?? '' ),
            (string) ( $topic['title'] ?? '' ),
            (string) ( $row['topic_key'] ?? '' ),
        ] );
        if ( '' === $title ) {
            $title = wp_html_excerpt( (string) ( $row['question'] ?? '' ), 80, '…' );
        }
        if ( '' === $title ) {
            $title = __( 'Research article', 'presshub-ai-editor' );
        }
        $angle = $first( [
            (string) ( $req['brief']['angle'] ?? '' ),
            (string) ( $work['brief']['angle'] ?? '' ),
            (string) ( $topic['angle'] ?? '' ),
        ] );
        $summary = $first( [
            (string) ( $req['story_summary'] ?? '' ),
            (string) ( $work['story_summary'] ?? '' ),
            (string) ( $topic['story_summary'] ?? '' ),
        ] );
        $links = json_decode( (string) ( $row['source_links'] ?? '' ), true );
        $links = is_array( $links ) ? $links : [];
        $kept  = count( $links );
        if ( 0 === $kept && is_array( $req['verified_sources'] ?? null ) ) {
            $kept = count( $req['verified_sources'] );
        }
        if ( 0 === $kept && is_array( $work['evidence_pack']['verified_sources'] ?? null ) ) {
            $kept = count( $work['evidence_pack']['verified_sources'] );
        }
        if ( 0 === $kept && is_array( $topic['evidence_pack']['verified_sources'] ?? null ) ) {
            $kept = count( $topic['evidence_pack']['verified_sources'] );
        }
        $dropped = 0;
        foreach ( [ $work['evidence_pack']['dropped'] ?? null, $req['evidence_pack']['dropped'] ?? null, $topic['evidence_pack']['dropped'] ?? null ] as $cand ) {
            if ( is_array( $cand ) && count( $cand ) > 0 ) {
                $dropped = count( $cand );
                break;
            }
        }
        if ( 0 === $dropped && is_array( $topic['source_stats'] ?? null ) ) {
            foreach ( $topic['source_stats'] as $stat ) {
                if ( is_array( $stat ) ) {
                    $dropped += max( 0, (int) ( $stat['dropped'] ?? 0 ) );
                }
            }
        }
        $post_content  = is_object( $post ) ? (string) ( $post->post_content ?? '' ) : '';
        $state_draft   = is_array( $state['draft'] ?? null ) ? (string) ( $state['draft']['body'] ?? '' ) : '';
        $latest_writer = ( is_array( $state['latest'] ?? null ) && is_array( $state['latest']['writer'] ?? null ) ) ? (string) ( $state['latest']['writer']['body'] ?? '' ) : '';
        $draft_body    = '';
        foreach ( [ $post_content, $state_draft, $latest_writer ] as $cand ) {
            if ( '' !== trim( wp_strip_all_tags( (string) $cand ) ) ) {
                $draft_body = (string) $cand;
                break;
            }
        }
        $excerpt = '';
        if ( '' !== $draft_body ) {
            $plain = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $draft_body ) ) );
            if ( '' !== $plain ) {
                $excerpt = function_exists( 'wp_trim_words' ) ? wp_trim_words( $plain, 30, '…' ) : wp_html_excerpt( $plain, 200, '…' );
            }
        }
        $progress   = [];
        $progress[] = sprintf( /* translators: 1: kept count, 2: dropped count */ __( 'Sources: %1$d kept, %2$d dropped.', 'presshub-ai-editor' ), $kept, $dropped );
        if ( $notice ) {
            $at  = max( 0, (int) ( $notice['article_turns'] ?? 0 ) );
            $rt  = max( 0, (int) ( $notice['round_turns'] ?? 0 ) );
            $lim = is_array( $notice['limits'] ?? null ) ? $notice['limits'] : [];
            $mat = max( 0, (int) ( $lim['max_turns_per_article'] ?? 0 ) );
            $mrt = max( 0, (int) ( $lim['max_turns_per_round'] ?? 0 ) );
            if ( $mat > 0 && $mrt > 0 ) {
                $progress[] = sprintf( /* translators: 1: article turns used, 2: article turn limit, 3: round turns used, 4: round turn limit */ __( 'Turns: %1$d of %2$d article turns used; %3$d of %4$d in this round.', 'presshub-ai-editor' ), $at, $mat, $rt, $mrt );
            } else {
                $progress[] = sprintf( /* translators: 1: article turns used, 2: round turns used */ __( 'Turns: %1$d article turns used; %2$d in this round.', 'presshub-ai-editor' ), $at, $rt );
            }
            $searches = 0;
            if ( class_exists( 'PressHub_AI_Research_Orchestrator' ) && method_exists( 'PressHub_AI_Research_Orchestrator', 'usage' ) ) {
                $usage    = PressHub_AI_Research_Orchestrator::usage( $post_id, (string) ( $row['date'] ?? '' ), max( 1, (int) ( $notice['round'] ?? 1 ) ) );
                $searches = max( 0, (int) ( $usage['round_searches'] ?? 0 ) );
            }
            $progress[] = sprintf( /* translators: %d: searches used */ __( 'Searches: %d used in this round.', 'presshub-ai-editor' ), $searches );
        } elseif ( isset( $state['calls'] ) || isset( $state['rounds'] ) ) {
            $calls  = max( 0, (int) ( $state['calls'] ?? 0 ) );
            $rounds = max( 0, (int) ( $state['rounds'] ?? 0 ) );
            if ( $calls > 0 || $rounds > 0 ) {
                $progress[] = sprintf( /* translators: 1: team AI calls, 2: drafting rounds */ __( 'Team work: %1$d team AI calls, %2$d drafting rounds.', 'presshub-ai-editor' ), $calls, $rounds );
            }
        }
        $draft_version = max( 0, (int) ( $row['draft_version'] ?? 0 ) );
        if ( $draft_version > 0 ) {
            $progress[] = sprintf( /* translators: %d: draft version */ __( 'Draft: version %d saved.', 'presshub-ai-editor' ), $draft_version );
        } elseif ( '' !== $excerpt ) {
            $progress[] = __( 'Draft: a draft exists.', 'presshub-ai-editor' );
        } else {
            $progress[] = __( 'Draft: no draft saved yet.', 'presshub-ai-editor' );
        }
        if ( '' !== $excerpt ) {
            $progress[] = __( 'Draft excerpt:', 'presshub-ai-editor' ) . ' ' . $excerpt;
        }
        $is_escalation = self::is_escalation( $row, $state );
        $reason_code   = trim( (string) ( $row['reason'] ?? '' ) );
        if ( '' === $reason_code && $notice ) {
            $reason_code = trim( (string) ( $notice['code'] ?? '' ) );
        }
        return [
            'title'         => $title,
            'date'          => (string) ( $row['date'] ?? '' ),
            'topic_key'     => (string) ( $row['topic_key'] ?? '' ),
            'angle'         => $angle,
            'summary'       => $summary,
            'is_escalation' => $is_escalation,
            'reason_text'   => self::reason_text( $row, $state, $is_escalation ),
            'actions'       => self::escalation_actions( $reason_code, $is_escalation ),
            'progress'      => $progress,
        ];
    }

    /** Send the one question-alert / escalation email; no approval token and no working answer form. */
    public static function notify_email( int $id ): bool {
        $row = self::get_question( $id );
        if ( null === $row ) {
            return false;
        }
        $to = self::alert_recipient();
        if ( '' === $to ) {
            self::update_question( $id, [ 'email_sent' => 0, 'email_error' => 'no_recipient' ] );
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Team question email has no recipient; the question is shown in WordPress.', [ 'question_id' => $id, 'post_id' => (int) $row['post_id'] ] );
            }
            return false;
        }
        $context   = self::email_context( $row );
        $site      = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : (string) get_option( 'blogname', '' );
        $site      = '' !== $site ? $site : 'PressHub';
        $title_bit = wp_html_excerpt( $context['title'], 80, '…' );
        if ( $context['is_escalation'] ) {
            $subject = sprintf( /* translators: 1: site, 2: article title */ __( '[%1$s] Decision needed: %2$s', 'presshub-ai-editor' ), $site, $title_bit );
        } else {
            $subject = sprintf( /* translators: 1: site, 2: article title */ __( '[%1$s] Question on research article: %2$s', 'presshub-ai-editor' ), $site, $title_bit );
        }
        $deadline  = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d H:i', (int) $row['expires_at'] ) : gmdate( 'Y-m-d H:i', (int) $row['expires_at'] );
        $edit_link = $row['post_id'] > 0 ? admin_url( 'post.php?post=' . (int) $row['post_id'] . '&action=edit#presshub-team-question' ) : '';
        $hub_link  = admin_url( 'admin.php?page=presshub-ai&section=daily-briefing#presshub-research-articles-card' );
        $outcome   = ! empty( $row['blocking'] )
            ? __( 'If nobody answers before the deadline, the team run stops and the single-writer fallback runs into the same post when fallback is on.', 'presshub-ai-editor' )
            : __( 'If nobody answers before the deadline, the question becomes an open question and the team continues without inventing an answer.', 'presshub-ai-editor' );
        $lines   = [];
        $lines[] = $context['is_escalation']
            ? __( 'The AI journalist team stopped for a human decision while drafting a research article.', 'presshub-ai-editor' )
            : __( 'The AI journalist team needs a human answer while drafting a research article.', 'presshub-ai-editor' );
        $lines[] = '';
        $lines[] = __( 'Article:', 'presshub-ai-editor' ) . ' ' . $context['title'];
        $lines[] = __( 'Date:', 'presshub-ai-editor' ) . ' ' . $context['date'];
        if ( '' !== $context['topic_key'] ) {
            $lines[] = __( 'Topic:', 'presshub-ai-editor' ) . ' ' . $context['topic_key'];
        }
        if ( '' !== $context['angle'] ) {
            $lines[] = __( 'Angle:', 'presshub-ai-editor' ) . ' ' . $context['angle'];
        }
        if ( '' !== $context['summary'] ) {
            $lines[] = __( 'Story:', 'presshub-ai-editor' ) . ' ' . $context['summary'];
        }
        if ( '' !== $edit_link ) {
            $lines[] = __( 'Draft link:', 'presshub-ai-editor' ) . ' ' . $edit_link;
        }
        $lines[] = '';
        $lines[] = __( 'Question:', 'presshub-ai-editor' ) . ' ' . (string) $row['question'];
        $lines[] = __( 'Why it matters:', 'presshub-ai-editor' ) . ' ' . $context['reason_text'];
        $lines[] = $context['is_escalation']
            ? __( 'What we need from you: one of the choices below (or your own guidance).', 'presshub-ai-editor' )
            : __( 'What we need from you: an answer or decision the team can use as guidance (never treated as a source).', 'presshub-ai-editor' );
        $choices = json_decode( (string) $row['choices'], true );
        if ( is_array( $choices ) && $choices ) {
            $lines[] = __( 'Choices:', 'presshub-ai-editor' ) . ' ' . implode( ', ', array_map( 'strval', $choices ) );
        }
        if ( $context['actions'] ) {
            $lines[] = __( 'What you can do:', 'presshub-ai-editor' );
            foreach ( $context['actions'] as $marker => $meaning ) {
                $lines[] = '- ' . $marker . ' — ' . $meaning;
            }
        }
        $lines[] = '';
        $lines[] = __( 'What the team has done so far:', 'presshub-ai-editor' );
        foreach ( $context['progress'] as $progress_line ) {
            $lines[] = '- ' . $progress_line;
        }
        if ( '' !== (string) $row['evidence_summary'] ) {
            $lines[] = '';
            $lines[] = __( 'Evidence:', 'presshub-ai-editor' ) . ' ' . (string) $row['evidence_summary'];
        }
        $links = json_decode( (string) $row['source_links'], true );
        if ( is_array( $links ) && $links ) {
            $lines[] = __( 'Sources:', 'presshub-ai-editor' );
            foreach ( $links as $link ) {
                if ( is_array( $link ) && ! empty( $link['url'] ) ) {
                    $lines[] = '- ' . (string) ( $link['title'] ?? '' ) . ': ' . (string) $link['url'];
                }
            }
        }
        $lines[] = sprintf( /* translators: %s: deadline */ __( 'Deadline: %s', 'presshub-ai-editor' ), $deadline );
        $lines[] = $outcome;
        $lines[] = '';
        if ( '' !== $edit_link ) {
            $lines[] = __( 'Read and answer after logging in (WordPress password required):', 'presshub-ai-editor' ) . ' ' . $edit_link;
        }
        $lines[] = __( 'Daily Briefing Hub:', 'presshub-ai-editor' ) . ' ' . $hub_link;
        $lines[] = __( 'This is a question-alert email, not an approval email; it contains no approval token.', 'presshub-ai-editor' );
        $message = implode( "\n", $lines );
        $headers = [ 'Content-Type: text/plain; charset=UTF-8' ];
        list( $reply_on, $reply_address ) = self::reply_email_config();
        if ( $reply_on ) {
            $headers[] = 'Reply-To: ' . $reply_address;
            if ( class_exists( 'PressHub_AI_Approval_Mailbox' ) && method_exists( 'PressHub_AI_Approval_Mailbox', 'generate_question_message_id' ) ) {
                $headers[] = 'Message-ID: <' . PressHub_AI_Approval_Mailbox::generate_question_message_id( (int) $row['id'], (int) $row['post_id'] ) . '>';
            }
        }
        try {
            $sent = wp_mail( $to, $subject, $message, $headers );
        } catch ( \Throwable $t ) {
            $sent = false;
            $error = $t->getMessage();
        }
        if ( ! $sent ) {
            $err = isset( $error ) ? (string) $error : 'wp_mail_failed';
            self::update_question( $id, [ 'email_sent' => 0, 'email_error' => substr( $err, 0, 255 ) ] );
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Team question email could not be sent; the question is shown in WordPress.', [ 'question_id' => $id, 'post_id' => (int) $row['post_id'], 'error' => $err ] );
            }
            return false;
        }
        self::update_question( $id, [ 'email_sent' => 1, 'email_error' => '' ] );
        return true;
    }

    // ------------------------------------------------------------------
    // Answering, declining, late answers and timeouts.
    // ------------------------------------------------------------------

    private static function audit( string $event, array $row, array $details = [] ): void {
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( $event, 'post', (string) (int) ( $row['post_id'] ?? 0 ), array_merge( [
                'question_id' => (int) ( $row['id'] ?? 0 ),
                'date'        => (string) ( $row['date'] ?? '' ),
                'topic_key'   => (string) ( $row['topic_key'] ?? '' ),
                'blocking'    => ! empty( $row['blocking'] ),
            ], $details ) );
        }
    }

    private static function user_display_name( int $user_id ): string {
        if ( $user_id > 0 && function_exists( 'get_userdata' ) ) {
            $user = get_userdata( $user_id );
            if ( $user ) {
                $name = trim( (string) ( $user->display_name ?? '' ) );
                if ( '' !== $name ) {
                    return $name;
                }
                if ( ! empty( $user->user_login ) ) {
                    return (string) $user->user_login;
                }
            }
        }
        return $user_id > 0 ? 'user_' . $user_id : 'system';
    }

    /** Contribution saved with every answer/decline/late answer. */
    private static function contribution( array $row, int $user_id, string $type, string $answer, string $decline_reason, bool $late = false ): array {
        return [
            'kind'           => 'human_contribution',
            'type'           => $type,
            'question_id'    => (int) $row['id'],
            'post_id'        => (int) $row['post_id'],
            'date'           => (string) $row['date'],
            'topic_key'      => (string) $row['topic_key'],
            'question'       => (string) $row['question'],
            'blocking'       => ! empty( $row['blocking'] ),
            'answer'         => $answer,
            'decline_reason' => $decline_reason,
            'user_id'        => $user_id,
            'user_name'      => self::user_display_name( $user_id ),
            'late'           => $late,
            'at'             => gmdate( 'c', self::now() ),
        ];
    }

    private static function append_contribution( array $row, array $contribution, bool $update_post_meta = true ): array {
        $list = json_decode( (string) $row['contributions'], true );
        $list = is_array( $list ) ? $list : [];
        $list[] = $contribution;
        if ( (int) $row['post_id'] > 0 && class_exists( 'PressHub_AI_Journalist_History' ) ) {
            PressHub_AI_Journalist_History::record_question_contribution( (int) $row['post_id'], $contribution );
        }
        if ( $update_post_meta && (int) $row['post_id'] > 0 && function_exists( 'update_post_meta' ) ) {
            $meta = get_post_meta( (int) $row['post_id'], self::META_CONTRIBUTIONS, true );
            $meta = is_array( $meta ) ? $meta : [];
            $meta[] = $contribution;
            update_post_meta( (int) $row['post_id'], self::META_CONTRIBUTIONS, $meta );
        }
        return $list;
    }

    /**
     * Save an answer or decline for one question. Active pending questions
     * schedule the next step; expired/finished questions store a late answer
     * without restarting the run.
     *
     * @return array|WP_Error Result with outcome active|late and row.
     */
    public static function respond( int $id, string $answer, bool $decline = false, string $reason = '', int $user_id = 0 ) {
        $row = self::get_question( $id );
        if ( null === $row ) {
            return new WP_Error( 'question_missing', __( 'That team question does not exist.', 'presshub-ai-editor' ) );
        }
        $answer = trim( sanitize_textarea_field( $answer ) );
        $reason = trim( sanitize_textarea_field( $reason ) );
        if ( ! $decline && '' === $answer ) {
            return new WP_Error( 'empty_answer', __( 'Write an answer or choose Continue without an answer.', 'presshub-ai-editor' ) );
        }
        $now      = self::now();
        $expired  = (int) $row['expires_at'] > 0 && (int) $row['expires_at'] <= $now;
        $team_on  = true;
        $run      = class_exists( 'PressHub_AI_Research_Articles' ) ? PressHub_AI_Research_Articles::get_run_state( (string) $row['date'] ) : null;
        $topic    = null;
        $topic_i  = -1;
        if ( is_array( $run ) ) {
            foreach ( (array) ( $run['topics'] ?? [] ) as $i => $t ) {
                if ( ( (int) ( $t['post_id'] ?? 0 ) > 0 && (int) $t['post_id'] === (int) $row['post_id'] ) || sanitize_title( (string) ( $t['slug'] ?? '' ) ) === (string) $row['topic_key'] ) {
                    $topic   = (array) $t;
                    $topic_i = (int) $i;
                    break;
                }
            }
        }
        $post_marker = (int) $row['post_id'] > 0 ? (string) get_post_meta( (int) $row['post_id'], '_presshub_journalist_team_state', true ) : '';
        $terminal    = in_array( $post_marker, [ 'finalised', 'held', 'scheduled', 'published' ], true );
        $run_active  = false;
        if ( 'pending' === (string) $row['status'] && ! $expired && $team_on && ! $terminal ) {
            if ( is_array( $run ) ) {
                $run_active = is_array( $topic ) && 'waiting_question' === (string) ( $topic['status'] ?? '' ) && (int) ( $topic['question_id'] ?? 0 ) === $id;
            } else {
                $run_active = true; // direct store use without an outer run record (tests/other profiles)
            }
        }
        if ( ! $run_active ) {
            $type    = $decline ? 'question_declined' : 'question_answer';
            $contrib = self::contribution( $row, $user_id, 'late_' . $type, $answer, $reason, true );
            $list    = self::append_contribution( $row, $contrib );
            $data    = [
                'contributions' => wp_json_encode( $list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
                'late_answer'   => $answer,
                'late_by'       => $user_id,
                'late_at'       => $now,
            ];
            if ( '' === trim( (string) $row['answer'] ) ) {
                $data['answer'] = $answer;
            }
            $should_timeout = ( 'pending' === (string) $row['status'] && $expired && is_array( $run ) && is_array( $topic ) && 'waiting_question' === (string) ( $topic['status'] ?? '' ) && (int) ( $topic['question_id'] ?? 0 ) === $id );
            if ( 'pending' === (string) $row['status'] && ! $should_timeout ) {
                $data['status'] = 'late';
            }
            self::update_question( $id, $data );
            $own = class_exists( 'PressHub_AI_Research_Articles' ) ? PressHub_AI_Research_Articles::record_late_answer( $row, $contrib ) : null;
            self::audit( $decline ? 'journalist_question_late_decline' : 'journalist_question_late_answer', $row, [ 'user_id' => $user_id, 'reason' => $decline ? $reason : '' ] );
            if ( $should_timeout ) {
                self::handle_timeout( $id );
            }
            return [ 'outcome' => 'late', 'row' => self::get_question( $id ) ?? $row, 'contribution' => $contrib ];
        }

        $type    = $decline ? 'question_declined' : 'question_answer';
        $contrib = self::contribution( $row, $user_id, $type, $decline ? '' : $answer, $decline ? $reason : '', false );
        $list    = self::append_contribution( $row, $contrib );
        $data    = [
            'status'        => $decline ? 'declined' : 'answered',
            'answer'        => $decline ? '' : $answer,
            'decline_reason'=> $decline ? $reason : '',
            'answered_by'   => $user_id,
            'answered_at'   => $now,
            'contributions' => wp_json_encode( $list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
        ];
        self::update_question( $id, $data );
        $saved = self::get_question( $id ) ?? $row;

        if ( is_array( $run ) && $topic_i >= 0 ) {
            $topic['status']             = 'pending';
            $topic['resume_question_id'] = $id;
            $topic['error']              = '';
            $topic['human_contributions'] = (array) ( $topic['human_contributions'] ?? [] );
            $topic['human_contributions'][] = $contrib;
            $run['topics'][ $topic_i ] = $topic;
            PressHub_AI_Research_Articles::save_run_state( (string) $row['date'], $run );
        }
        self::audit( $decline ? 'journalist_question_declined' : 'journalist_question_answered', $saved, [ 'user_id' => $user_id, 'reason' => $decline ? $reason : '' ] );
        if ( function_exists( 'wp_schedule_single_event' ) && class_exists( 'PressHub_AI_Research_Articles' ) ) {
            wp_schedule_single_event( time() + 1, PressHub_AI_Research_Articles::STEP_HOOK, [ (string) $row['date'] ] );
        }
        return [ 'outcome' => 'active', 'row' => $saved, 'contribution' => $contrib ];
    }

    public static function handle_answer(): void {
        if ( ! function_exists( 'current_user_can' ) || ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            wp_die( esc_html__( 'You are not allowed to answer this team question.', 'presshub-ai-editor' ), 403 );
        }
        check_admin_referer( self::ANSWER_ACTION );
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked above.
        $id      = isset( $_POST['question_id'] ) ? (int) $_POST['question_id'] : ( isset( $_POST['id'] ) ? (int) $_POST['id'] : 0 );
        $answer  = isset( $_POST['answer'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['answer'] ) ) : '';
        $reason  = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['reason'] ) ) : '';
        $decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( (string) $_POST['decision'] ) ) : '';
        $decline = ! empty( $_POST['decline'] ) || ! empty( $_POST['continue_without_answer'] ) || ! empty( $_POST['skip'] ) || in_array( $decision, [ 'decline', 'continue', 'skip' ], true );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $row     = self::get_question( $id );
        $result  = self::respond( $id, $answer, $decline, $reason, $user_id );
        $back    = $row && (int) $row['post_id'] > 0
            ? admin_url( 'post.php?post=' . (int) $row['post_id'] . '&action=edit#presshub-team-question' )
            : admin_url( 'admin.php?page=presshub-ai&section=daily-briefing#presshub-research-articles-card' );
        if ( function_exists( 'wp_get_referer' ) ) {
            $ref = wp_get_referer();
            if ( $ref ) {
                $back = $ref;
            }
        }
        if ( is_wp_error( $result ) && class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Team question answer refused: ' . $result->get_error_message(), [ 'question_id' => $id ] );
        }
        wp_safe_redirect( $back );
        exit;
    }

    /** Process one timed-out question: blocking -> fail team/fallback; non-blocking -> open and continue. */
    public static function handle_timeout( $id ): bool {
        $id  = (int) $id;
        $row = self::get_question( $id );
        if ( null === $row || 'pending' !== (string) $row['status'] ) {
            return false;
        }
        $blocking = ! empty( $row['blocking'] );
        self::update_question( $id, [ 'status' => $blocking ? 'expired' : 'open' ] );
        $row = self::get_question( $id ) ?? $row;
        self::audit( $blocking ? 'journalist_question_timeout_blocking' : 'journalist_question_timeout_open', $row );
        if ( class_exists( 'PressHub_AI_Research_Articles' ) ) {
            PressHub_AI_Research_Articles::on_question_timeout( $row, $blocking );
        }
        return true;
    }

    /** Expire all pending questions whose deadline has passed. */
    public static function expire_due( $now = null ): int {
        $now = is_numeric( $now ) ? (int) $now : self::now();
        $n   = 0;
        foreach ( self::get_pending() as $row ) {
            if ( (int) $row['expires_at'] > 0 && (int) $row['expires_at'] <= $now ) {
                if ( self::handle_timeout( (int) $row['id'] ) ) {
                    $n++;
                }
            }
        }
        return $n;
    }

    /** Cancel a waiting question (for example when the team switch is turned off mid-run). */
    public static function cancel_question( int $id, string $reason = '' ): ?array {
        $row = self::get_question( $id );
        if ( null === $row || 'pending' !== (string) $row['status'] ) {
            return $row;
        }
        $updated = self::update_question( $id, [ 'status' => 'cancelled', 'decline_reason' => $reason ] );
        self::audit( 'journalist_question_cancelled', $row, [ 'reason' => $reason ] );
        return $updated;
    }

    // ------------------------------------------------------------------
    // WordPress admin notice, Hub card and post editor box.
    // ------------------------------------------------------------------

    private static function can_see(): bool {
        return function_exists( 'current_user_can' ) && current_user_can( PressHub_Capabilities::briefing() );
    }

    private static function question_details_html( array $row, bool $with_form ): string {
        $html  = '<div class="presshub-team-question" id="presshub-team-question-' . (int) $row['id'] . '">';
        $html .= '<h4>' . esc_html__( 'Team question', 'presshub-ai-editor' ) . ' <span class="presshub-team-question-id">#' . (int) $row['id'] . '</span></h4>';
        $html .= '<p class="presshub-team-question-text"><strong>' . esc_html( (string) $row['question'] ) . '</strong></p>';
        if ( '' !== (string) $row['reason'] ) {
            $html .= '<p><em>' . esc_html__( 'Why it matters:', 'presshub-ai-editor' ) . '</em> ' . esc_html( (string) $row['reason'] ) . '</p>';
        }
        if ( ! empty( $row['evidence_summary'] ) ) {
            $html .= '<p><em>' . esc_html__( 'Evidence:', 'presshub-ai-editor' ) . '</em> ' . esc_html( (string) $row['evidence_summary'] ) . '</p>';
        }
        $choices = json_decode( (string) $row['choices'], true );
        if ( is_array( $choices ) && $choices ) {
            $html .= '<p><em>' . esc_html__( 'Choices:', 'presshub-ai-editor' ) . '</em> ' . esc_html( implode( ', ', array_map( 'strval', $choices ) ) ) . '</p>';
        }
        $links = json_decode( (string) $row['source_links'], true );
        if ( is_array( $links ) && $links ) {
            $html .= '<p><em>' . esc_html__( 'Sources:', 'presshub-ai-editor' ) . '</em> ';
            $parts = [];
            foreach ( $links as $link ) {
                if ( is_array( $link ) && ! empty( $link['url'] ) ) {
                    $parts[] = '<a href="' . esc_url( (string) $link['url'] ) . '" target="_blank" rel="noopener">' . esc_html( (string) ( $link['title'] ?? $link['url'] ) ) . '</a>';
                }
            }
            $html .= implode( ' · ', $parts ) . '</p>';
        }
        if ( (int) $row['draft_version'] > 0 ) {
            $html .= '<p class="description">' . esc_html( sprintf( /* translators: %d: version */ __( 'Current draft version: %d', 'presshub-ai-editor' ), (int) $row['draft_version'] ) ) . '</p>';
        }
        $deadline = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d H:i', (int) $row['expires_at'] ) : gmdate( 'Y-m-d H:i', (int) $row['expires_at'] );
        $html    .= '<p class="description">' . esc_html( sprintf( /* translators: %s: deadline */ __( 'Deadline: %s', 'presshub-ai-editor' ), $deadline ) ) . ' — ';
        $html    .= ! empty( $row['blocking'] )
            ? esc_html__( 'blocking: if nobody answers, the team stops and the fallback runs if enabled.', 'presshub-ai-editor' )
            : esc_html__( 'not blocking: if nobody answers, an open question is recorded and the team continues.', 'presshub-ai-editor' );
        $html .= '</p>';
        if ( $with_form && 'pending' === (string) $row['status'] ) {
            $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-team-question-answer">';
            $html .= '<input type="hidden" name="action" value="' . esc_attr( self::ANSWER_ACTION ) . '" />';
            $html .= '<input type="hidden" name="question_id" value="' . esc_attr( (string) (int) $row['id'] ) . '" />';
            $html .= wp_nonce_field( self::ANSWER_ACTION, '_wpnonce', false, false );
            $html .= '<p><label for="presshub-team-question-answer-' . (int) $row['id'] . '">' . esc_html__( 'Your answer (guidance, not a verified source):', 'presshub-ai-editor' ) . '</label>';
            $html .= '<textarea name="answer" id="presshub-team-question-answer-' . (int) $row['id'] . '" rows="4" class="large-text"></textarea></p>';
            $html .= '<p><label for="presshub-team-question-reason-' . (int) $row['id'] . '">' . esc_html__( 'Optional note (or reason for continuing without an answer):', 'presshub-ai-editor' ) . '</label>';
            $html .= '<input type="text" name="reason" id="presshub-team-question-reason-' . (int) $row['id'] . '" class="regular-text" /></p>';
            $html .= '<p><button type="submit" class="button button-primary">' . esc_html__( 'Answer question', 'presshub-ai-editor' ) . '</button> ';
            $html .= '<button type="submit" name="decision" value="decline" class="button button-secondary">' . esc_html__( 'Continue without an answer', 'presshub-ai-editor' ) . '</button></p>';
            $html .= '</form>';
        } elseif ( 'open' === (string) $row['status'] ) {
            $html .= '<p class="description">' . esc_html__( 'Open question: the deadline passed. A late answer is saved in the record and does not restart the run.', 'presshub-ai-editor' ) . '</p>';
        } elseif ( in_array( (string) $row['status'], [ 'answered', 'declined' ], true ) ) {
            $html .= '<p><strong>' . esc_html__( 'Answer:', 'presshub-ai-editor' ) . '</strong> ' . esc_html( 'declined' === (string) $row['status'] ? __( 'Continued without an answer', 'presshub-ai-editor' ) : (string) $row['answer'] ) . '</p>';
        }
        $html .= '</div>';
        return $html;
    }

    public static function render_hub_section( string $date = '' ): string {
        if ( ! self::can_see() ) {
            return '';
        }
        $pending = self::get_pending( 0, $date );
        $open    = self::get_open( 0, $date );
        if ( empty( $pending ) && empty( $open ) ) {
            return '';
        }
        $html = '<div class="presshub-team-questions" id="presshub-team-questions">';
        foreach ( $pending as $row ) {
            $html .= self::question_details_html( $row, true );
        }
        foreach ( $open as $row ) {
            $html .= self::question_details_html( $row, false );
        }
        $html .= '</div>';
        return $html;
    }

    public static function render_admin_notice(): string {
        if ( ! self::can_see() ) {
            return '';
        }
        $pending = self::get_pending();
        if ( empty( $pending ) ) {
            return '';
        }
        $html = '<div class="notice notice-warning presshub-team-question-notice" id="presshub-team-question-notice">';
        foreach ( $pending as $row ) {
            $post_title = (int) $row['post_id'] > 0 && function_exists( 'get_post' ) ? (string) ( get_post( (int) $row['post_id'] )->post_title ?? '' ) : '';
            $link       = (int) $row['post_id'] > 0 ? admin_url( 'post.php?post=' . (int) $row['post_id'] . '&action=edit#presshub-team-question' ) : '';
            $deadline   = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d H:i', (int) $row['expires_at'] ) : gmdate( 'Y-m-d H:i', (int) $row['expires_at'] );
            $html      .= '<p><strong>' . esc_html__( 'Team question', 'presshub-ai-editor' ) . ':</strong> ' . esc_html( (string) $row['question'] );
            if ( '' !== $post_title ) {
                $html .= ' — ' . esc_html( $post_title );
            }
            if ( '' !== $link ) {
                $html .= ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'Open the draft and answer', 'presshub-ai-editor' ) . '</a>';
            }
            $html .= ' (' . esc_html( sprintf( /* translators: %s: deadline */ __( 'deadline %s', 'presshub-ai-editor' ), $deadline ) ) . ')</p>';
        }
        $html .= '</div>';
        return $html;
    }

    public static function print_admin_notice(): void {
        if ( ! self::can_see() ) {
            return;
        }
        echo self::render_admin_notice(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render_admin_notice().
    }

    public static function register_meta_box( $post_type = 'post', $post = null ): void {
        if ( ! self::can_see() || ! function_exists( 'add_meta_box' ) ) {
            return;
        }
        $post_id = is_object( $post ) ? (int) ( $post->ID ?? 0 ) : ( is_numeric( $post ) ? (int) $post : 0 );
        if ( $post_id > 0 ) {
            $is_research = '' !== (string) get_post_meta( $post_id, '_presshub_research_article_date', true ) || '' !== (string) get_post_meta( $post_id, '_topic_key', true );
            if ( ! $is_research && empty( self::get_for_post( $post_id ) ) ) {
                return;
            }
        }
        add_meta_box( 'presshub-journalist-team-question', __( 'Team question', 'presshub-ai-editor' ), [ __CLASS__, 'render_post_box_meta' ], (string) $post_type, 'normal', 'high' );
    }

    /** Callback wrapper for add_meta_box. */
    public static function render_post_box_meta( $post ): void {
        echo self::render_post_box( $post ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render_post_box().
    }

    public static function render_post_box( $post ): string {
        if ( ! self::can_see() ) {
            return '';
        }
        $post_id = is_object( $post ) ? (int) ( $post->ID ?? 0 ) : (int) $post;
        if ( $post_id <= 0 ) {
            return '';
        }
        $rows = self::get_for_post( $post_id );
        $show = array_values( array_filter( $rows, static function ( $r ) {
            return in_array( (string) $r['status'], [ 'pending', 'open' ], true );
        } ) );
        if ( empty( $show ) ) {
            return '';
        }
        $html = '<div id="presshub-team-question" class="presshub-team-question-box">';
        $html .= '<h2>' . esc_html__( 'Team question', 'presshub-ai-editor' ) . '</h2>';
        foreach ( $show as $row ) {
            $html .= self::question_details_html( $row, 'pending' === (string) $row['status'] );
        }
        $html .= '</div>';
        return $html;
    }

    public static function on_delete_post( $post_id ): void {
        global $wpdb;
        self::ensure_table();
        $wpdb->delete( self::table(), [ 'post_id' => (int) $post_id ] );
    }
}
