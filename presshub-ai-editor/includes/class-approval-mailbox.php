<?php
/**
 * PressHub_AI_Approval_Mailbox — approval by email reply (#428 slice 6, #451).
 *
 * Reads replies from a dedicated approval mailbox login (Connections →
 * Approval mailbox), separate from the Press release inbox and from the
 * send-only QA alert email setting. A reply acts only when the sender (From)
 * exactly equals the chosen Approval Editor's WordPress email, and Reply-To,
 * when present, also equals it (RFC 5322 makes Reply-To optional), the
 * per-request reply code matches a current unexpired unused approval round,
 * the reply is in the request's thread when thread headers are present,
 * provider SPF/DKIM/DMARC results do not fail, the body is plain text with no
 * attachments or forward markers, and exactly one action marker is present
 * (APPROVE, COMMENTS: or CORRECTED VERSION:). Rejections are logged, change
 * nothing and send the editor a short "use the secure link" notice. Secure
 * links remain the authoritative record and fallback; a read failure logs a
 * WARNING and never blocks them.
 *
 * @package PressHub_AI_Editor
 * @since 2.130.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Approval_Mailbox {

    const POLL_HOOK = 'presshub_ai_approval_mailbox_poll';
    const POLL_SCHEDULE = 'presshub_ai_approval_mailbox_interval';

    private static bool $hooks_registered = false;

    /** @var object */
    private $client;

    /** @var array */
    private $config;

    /**
     * @param object|null $client IMAP client (tests inject a fake one).
     * @param array|null  $config Config override (defaults to stored settings).
     */
    public function __construct( $client = null, ?array $config = null ) {
        if ( ! $client ) {
            $client = apply_filters( 'presshub_ai_approval_mailbox_client', null );
        }
        $this->client = $client ?: new PressHub_AI_Imap_Client();
        $this->config = $config ?? self::load_config();
        $defaults = [
            'enabled' => false, 'host' => '', 'port' => 993, 'encryption' => 'ssl', 'verify_ssl' => true,
            'username' => '', 'password' => '', 'timeout' => 30, 'folder' => 'INBOX',
            'processed_folder' => 'Processed', 'max_messages' => 20,
        ];
        $this->config = array_merge( $defaults, $this->config );
    }

    public static function load_config(): array {
        $s = 'PressHub_AI_Settings_Storage';
        return [
            'enabled'          => $s::get_approval_mailbox_enabled(),
            'host'             => $s::get_approval_mailbox_host(),
            'port'             => $s::get_approval_mailbox_port(),
            'encryption'       => $s::get_approval_mailbox_encryption(),
            'verify_ssl'       => $s::get_approval_mailbox_verify_ssl(),
            'username'         => $s::get_approval_mailbox_username(),
            'password'         => $s::get_approval_mailbox_password(),
            'timeout'          => $s::get_approval_mailbox_timeout(),
            'folder'           => $s::get_approval_mailbox_folder(),
            'processed_folder' => $s::get_approval_mailbox_processed_folder(),
            'max_messages'     => $s::get_approval_mailbox_max_messages(),
            'poll_minutes'     => $s::get_approval_mailbox_poll_minutes(),
        ];
    }

    public static function is_enabled(): bool {
        return class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_approval_mailbox_enabled();
    }

    public static function is_configured(): bool {
        $s = 'PressHub_AI_Settings_Storage';
        if ( ! class_exists( $s ) || ! $s::get_approval_mailbox_enabled() ) {
            return false;
        }
        return '' !== $s::get_approval_mailbox_host() && '' !== $s::get_approval_mailbox_username() && '' !== $s::get_approval_mailbox_password();
    }

    private function config_complete(): bool {
        return '' !== (string) $this->config['host'] && '' !== (string) $this->config['username'] && '' !== (string) $this->config['password'];
    }

    /** The approval mailbox email address (Reply-To), when the username is an email. */
    public static function reply_address(): string {
        $username = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_approval_mailbox_username() : '';
        $username = trim( $username );
        if ( '' === $username ) {
            return '';
        }
        $valid = function_exists( 'is_email' ) ? (bool) is_email( $username ) : ( false !== strpos( $username, '@' ) );
        return $valid ? ( function_exists( 'sanitize_email' ) ? sanitize_email( $username ) : $username ) : '';
    }

    /** A fresh per-request reply code (12 uppercase hex characters). */
    public static function generate_reply_code(): string {
        try {
            return strtoupper( bin2hex( random_bytes( 6 ) ) );
        } catch ( \Throwable $t ) {
            return strtoupper( substr( md5( uniqid( '', true ) ), 0, 12 ) );
        }
    }

    private static function message_host(): string {
        $host = 'localhost';
        if ( function_exists( 'home_url' ) ) {
            $h = (string) home_url();
            if ( function_exists( 'wp_parse_url' ) ) {
                $host = (string) wp_parse_url( $h, PHP_URL_HOST );
            } else {
                $host = (string) parse_url( $h, PHP_URL_HOST );
            }
        }
        return '' !== $host ? $host : 'localhost';
    }

    public static function generate_message_id( int $post_id, int $round ): string {
        try {
            $rand = bin2hex( random_bytes( 8 ) );
        } catch ( \Throwable $t ) {
            $rand = substr( md5( uniqid( '', true ) ), 0, 16 );
        }
        return 'approval-' . $post_id . '-' . $round . '-' . $rand . '@' . self::message_host();
    }

    /** Thread id for a team-question / escalation email (#502). */
    public static function generate_question_message_id( int $question_id, int $post_id = 0 ): string {
        try {
            $rand = bin2hex( random_bytes( 8 ) );
        } catch ( \Throwable $t ) {
            $rand = substr( md5( uniqid( '', true ) ), 0, 16 );
        }
        return 'question-' . max( 0, $post_id ) . '-' . max( 0, $question_id ) . '-' . $rand . '@' . self::message_host();
    }

    /** Configured poll interval in seconds (clamped 1..60 minutes, default 5 minutes). */
    public static function poll_interval_seconds(): int {
        $minutes = class_exists( 'PressHub_AI_Settings_Storage' )
            ? PressHub_AI_Settings_Storage::get_approval_mailbox_poll_minutes()
            : 5;
        return max( 1, (int) $minutes ) * 60;
    }

    /** Register the configurable WP-Cron interval for approval mailbox checks. */
    public static function register_cron_schedule( array $schedules ): array { // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- configurable approval mailbox polling (default 5 min).
        $seconds = self::poll_interval_seconds();
        $minutes = max( 1, (int) round( $seconds / 60 ) );
        $label   = sprintf( 'Every %d minute(s) (PressHub Approval Mailbox)', $minutes );
        if ( function_exists( 'did_action' ) && did_action( 'init' ) && function_exists( '__' ) ) {
            /* translators: %d: number of minutes between approval mailbox checks */
            $label = sprintf( __( 'Every %d minute(s) (PressHub Approval Mailbox)', 'presshub-ai-editor' ), $minutes );
        }
        $schedules[ self::POLL_SCHEDULE ] = [
            'interval' => $seconds,
            'display'  => $label,
        ];
        return $schedules;
    }

    public static function register_hooks(): void {
        if ( self::$hooks_registered || ! function_exists( 'add_action' ) ) {
            return;
        }
        self::$hooks_registered = true;
        if ( function_exists( 'add_filter' ) ) {
            add_filter( 'cron_schedules', [ __CLASS__, 'register_cron_schedule' ] );
        }
        add_action( self::POLL_HOOK, [ __CLASS__, 'handle_poll' ] );
        add_action( 'update_option_presshub_ai_approval_mailbox_enabled', [ __CLASS__, 'sync_schedule' ], 10, 2 );
        add_action( 'update_option_presshub_ai_approval_mailbox_poll_minutes', [ __CLASS__, 'reschedule' ], 10, 2 );
        add_action( 'add_option_presshub_ai_approval_mailbox_poll_minutes', [ __CLASS__, 'reschedule' ], 10, 2 );
        add_action( 'init', [ __CLASS__, 'sync_schedule' ] );
    }

    /** Clear any existing poll event and re-schedule with the current interval. */
    public static function reschedule(): void {
        if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
            wp_clear_scheduled_hook( self::POLL_HOOK );
        }
        self::sync_schedule();
    }

    public static function sync_schedule(): void {
        if ( ! function_exists( 'wp_schedule_event' ) || ! function_exists( 'wp_next_scheduled' ) ) {
            return;
        }
        if ( self::is_enabled() && self::is_configured() ) {
            $interval         = self::poll_interval_seconds();
            $next             = wp_next_scheduled( self::POLL_HOOK );
            $needs_reschedule = ! $next;
            if ( $next && function_exists( 'wp_get_scheduled_event' ) ) {
                $ev = wp_get_scheduled_event( self::POLL_HOOK );
                if ( is_object( $ev ) && ( self::POLL_SCHEDULE !== (string) ( $ev->schedule ?? '' ) || $interval !== (int) ( $ev->interval ?? 0 ) ) ) {
                    $needs_reschedule = true;
                }
            } elseif ( $next && function_exists( 'wp_get_schedule' ) ) {
                if ( self::POLL_SCHEDULE !== (string) wp_get_schedule( self::POLL_HOOK ) ) {
                    $needs_reschedule = true;
                }
            }
            if ( $needs_reschedule ) {
                if ( $next && function_exists( 'wp_clear_scheduled_hook' ) ) {
                    wp_clear_scheduled_hook( self::POLL_HOOK );
                }
                wp_schedule_event( time() + min( 60, $interval ), self::POLL_SCHEDULE, self::POLL_HOOK );
            }
        } elseif ( function_exists( 'wp_clear_scheduled_hook' ) ) {
            wp_clear_scheduled_hook( self::POLL_HOOK );
        }
    }

    public static function handle_poll(): void {
        ( new self() )->poll();
    }

    /** One poll with the stored settings (convenience for callers/tests). */
    public static function poll_now(): array {
        return ( new self() )->poll();
    }

    public static function poll_if_enabled(): void {
        if ( ! self::is_enabled() ) {
            return;
        }
        if ( ! self::is_configured() ) {
            self::log( 'error', 'Approval mailbox is switched on, but its server, user name or password is missing; approval replies cannot be read.' );
            return;
        }
        ( new self() )->poll();
    }

    private static function log( string $level, string $message, array $context = [] ): void {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            if ( 'error' === $level ) {
                PressHub_AI_Logger::error( $message, $context );
            } elseif ( 'warning' === $level ) {
                PressHub_AI_Logger::warning( $message, $context );
            } else {
                PressHub_AI_Logger::info( $message, $context );
            }
        }
    }

    private static function audit( string $event, int $post_id, array $details = [] ): void {
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( $event, 'journalist_approval_mailbox', (string) $post_id, $details );
        }
    }

    private static function site_name(): string {
        $name = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '';
        if ( '' === $name ) {
            $name = (string) get_option( 'blogname', '' );
        }
        return '' !== $name ? $name : 'PressHub';
    }

    private function open() {
        $c   = $this->config;
        $res = $this->client->connect( (string) $c['host'], (int) $c['port'], (string) $c['encryption'], (int) $c['timeout'], (bool) $c['verify_ssl'] );
        if ( is_wp_error( $res ) ) {
            return $res;
        }
        $res = $this->client->login( (string) $c['username'], (string) $c['password'] );
        if ( is_wp_error( $res ) ) {
            $this->client->disconnect();
            return $res;
        }
        $sel = $this->client->select( (string) $c['folder'] );
        if ( is_wp_error( $sel ) ) {
            $this->client->disconnect();
            return new WP_Error( 'approval_mailbox_folder', sprintf( 'Could not open folder "%s": %s', $c['folder'], $sel->get_error_message() ) );
        }
        return $sel;
    }

    /** Connections "Test connection" (read-only). */
    public function test_connection(): array {
        $c = $this->config;
        if ( '' === (string) $c['host'] || '' === (string) $c['username'] || '' === (string) $c['password'] ) {
            return [ 'success' => false, 'message' => __( 'Fill in the approval mailbox server, username and password first (and save).', 'presshub-ai-editor' ) ];
        }
        $sel = $this->open();
        if ( is_wp_error( $sel ) ) {
            return [ 'success' => false, 'message' => $sel->get_error_message() ];
        }
        try {
            $pending = $this->client->search_uids( 'UNDELETED' );
            $pending = is_wp_error( $pending ) ? 0 : count( $pending );
        } finally {
            $this->client->disconnect();
        }
        return [
            'success' => true,
            'total'   => (int) ( $sel['exists'] ?? 0 ),
            'pending' => $pending,
            'message' => sprintf(
                /* translators: 1: folder, 2: total messages, 3: messages waiting */
                __( 'Connected. Folder "%1$s" has %2$d message(s), %3$d waiting to be read.', 'presshub-ai-editor' ),
                (string) $c['folder'],
                (int) ( $sel['exists'] ?? 0 ),
                $pending
            ),
        ];
    }

    /**
     * Read pending approval replies once.
     *
     * @return array{enabled:bool,processed:int,accepted:int,rejected:int,error:string,messages:array}
     */
    public function poll(): array {
        $out = [ 'enabled' => false, 'processed' => 0, 'accepted' => 0, 'rejected' => 0, 'error' => '', 'messages' => [] ];
        if ( empty( $this->config['enabled'] ) ) {
            return $out;
        }
        $out['enabled'] = true;
        if ( ! $this->config_complete() ) {
            $msg = __( 'Approval mailbox is switched on, but its server, user name or password is missing; approval replies cannot be read. Secure links still work.', 'presshub-ai-editor' );
            self::log( 'error', $msg );
            $out['error'] = $msg;
            return $out;
        }
        // #581: one poll at a time, so a long reply (a comment revision) is not
        // fetched and rejected again by an overlapping poll.
        $claim = self::claim_poll_lock();
        if ( '' === $claim ) {
            self::log( 'info', 'Approval mailbox check skipped: another check is still running.' );
            $out['error'] = __( 'Another approval mailbox check is still running.', 'presshub-ai-editor' );
            return $out;
        }
        try {
            return $this->poll_locked( $out );
        } finally {
            self::release_poll_lock( $claim );
        }
    }

    /** #581: lock option and lifetime for one mailbox check. */
    const POLL_LOCK_OPTION = 'presshub_ai_approval_mailbox_poll_lock';
    const POLL_LOCK_TTL    = 1800;

    private static function claim_poll_lock(): string {
        $now   = time();
        $claim = ( $now + self::POLL_LOCK_TTL ) . '|' . ( function_exists( 'random_bytes' ) ? bin2hex( random_bytes( 8 ) ) : (string) wp_rand() );
        global $wpdb;
        if ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_var' ) ) {
            if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no')", self::POLL_LOCK_OPTION, $claim ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                return $claim;
            }
            $held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT `option_value` FROM `{$wpdb->options}` WHERE `option_name` = %s", self::POLL_LOCK_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( (int) $held > $now ) {
                return '';
            }
            return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET `option_value` = %s WHERE `option_name` = %s AND `option_value` = %s", $claim, self::POLL_LOCK_OPTION, $held ) ) ? $claim : ''; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        }
        if ( (int) get_option( self::POLL_LOCK_OPTION, 0 ) > $now ) {
            return '';
        }
        update_option( self::POLL_LOCK_OPTION, $claim, false );
        return $claim;
    }

    private static function release_poll_lock( string $claim ): void {
        global $wpdb;
        if ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
            $wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE `option_name` = %s AND `option_value` = %s", self::POLL_LOCK_OPTION, $claim ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( function_exists( 'wp_cache_delete' ) ) {
                wp_cache_delete( self::POLL_LOCK_OPTION, 'options' );
                wp_cache_delete( 'notoptions', 'options' );
            }
            return;
        }
        if ( (string) get_option( self::POLL_LOCK_OPTION, '' ) === $claim ) {
            delete_option( self::POLL_LOCK_OPTION );
        }
    }

    /** The body of poll(), run while this request holds the poll lock. */
    private function poll_locked( array $out ): array {
        $sel = $this->open();
        if ( is_wp_error( $sel ) ) {
            $msg = __( 'Approval mailbox read failed: ', 'presshub-ai-editor' ) . $sel->get_error_message();
            self::log( 'warning', $msg );
            $out['error'] = $msg;
            return $out;
        }
        try {
            $processed_folder = $this->resolve_processed_folder();
            $uids = $this->client->search_uids( 'UNDELETED' );
            if ( is_wp_error( $uids ) ) {
                $msg = __( 'Approval mailbox search failed: ', 'presshub-ai-editor' ) . $uids->get_error_message();
                self::log( 'warning', $msg );
                $out['error'] = $msg;
                return $out;
            }
            $uids = array_values( array_map( 'intval', (array) $uids ) );
            if ( count( $uids ) > (int) $this->config['max_messages'] ) {
                self::log( 'info', 'Approval mailbox: the per-check message limit left replies for the next check.', [
                    'messages' => count( $uids ),
                    'limit'    => (int) $this->config['max_messages'],
                ] );
            }
            $uids = array_slice( $uids, 0, max( 1, (int) $this->config['max_messages'] ) );
            foreach ( $uids as $uid ) {
                $raw = $this->client->fetch_raw( $uid );
                if ( is_wp_error( $raw ) ) {
                    self::log( 'warning', sprintf( 'Approval mailbox: could not fetch UID %d: %s', $uid, $raw->get_error_message() ) );
                    continue;
                }
                $result = $this->process_reply( (string) $raw, [ 'uid' => $uid ] );
                $this->record_received( (string) $raw, $result, [ 'uid' => $uid ] );
                $out['processed']++;
                if ( 'accepted' === ( $result['status'] ?? '' ) ) {
                    $out['accepted']++;
                } else {
                    $out['rejected']++;
                }
                $out['messages'][] = $result;
                $moved = method_exists( $this->client, 'move' ) ? $this->client->move( $uid, $processed_folder ) : true;
                if ( is_wp_error( $moved ) ) {
                    self::log( 'error', sprintf( 'Approval mailbox: could not move UID %d to "%s": %s. The message stays in the inbox.', $uid, $processed_folder, $moved->get_error_message() ) );
                    if ( method_exists( $this->client, 'add_flags' ) ) {
                        $this->client->add_flags( $uid, '\\Seen' );
                    }
                }
            }
        } finally {
            $this->client->disconnect();
        }
        return $out;
    }

    /**
     * Decide how a received mailbox message links to a post/round/approver.
     *
     * @return array{post_id:int,round:int,approver_id:int,kind:string}
     */
    private function received_link( array $parsed, array $result ): array {
        $kind        = 'unmatched';
        $post_id     = (int) ( $result['post_id'] ?? 0 );
        $round       = 0;
        $approver_id = 0;
        $code        = (string) ( $parsed['code'] ?? '' );
        if ( '' !== $code && class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
            $token = PressHub_AI_Journalist_Approval::find_token_by_reply_code( $code );
            if ( is_array( $token ) ) {
                $kind        = 'reply';
                $post_id     = (int) ( $token['post_id'] ?? $post_id );
                $round       = (int) ( $token['round'] ?? 0 );
                $approver_id = (int) ( $token['user_id'] ?? 0 );
            }
        }
        if ( 'unmatched' === $kind && '' !== $code && class_exists( 'PressHub_AI_Journalist_Questions' ) ) {
            $questions = PressHub_AI_Journalist_Questions::find_by_reply_code( $code );
            if ( 1 === count( $questions ) ) {
                $kind        = 'question_reply';
                $post_id     = (int) ( $questions[0]['post_id'] ?? $post_id );
                $approver_id = (int) ( $questions[0]['reply_user_id'] ?? 0 );
            }
        }
        if ( 'unmatched' === $kind && $this->looks_like_question_mail( $parsed ) ) {
            $kind = 'question_reply';
        }
        if ( 'unmatched' === $kind && ( 'new_article' === (string) ( $result['action'] ?? '' ) || self::is_new_article_candidate( $parsed ) ) ) {
            $kind        = 'new_article';
            $post_id     = (int) ( $result['post_id'] ?? $post_id );
            $approver_id = (int) ( $result['approver_id'] ?? 0 );
        }
        return [ 'post_id' => max( 0, $post_id ), 'round' => max( 0, $round ), 'approver_id' => max( 0, $approver_id ), 'kind' => $kind ];
    }

    /**
     * Store every received approval-mailbox message (accepted, rejected or
     * unmatched) so the full exchange can be read later (#549 slice 2).
     */
    private function record_received( string $raw, array $result, array $meta = [] ): void {
        if ( ! class_exists( 'PressHub_AI_Approval_Mail_Store' ) ) {
            return;
        }
        $parsed = $this->parse_reply( $raw );
        $link   = $this->received_link( $parsed, $result );
        $status = (string) ( $result['status'] ?? '' );
        $reason = 'accepted' === $status ? '' : (string) ( $result['reason'] ?? 'rejected' );
        $headers = [
            'from'         => (string) ( $parsed['from'] ?? '' ),
            'to'           => (string) ( $parsed['to'] ?? '' ),
            'reply_to'     => (string) ( $parsed['reply_to'] ?? '' ),
            'in_reply_to'  => implode( ' ', self::normalized_msg_ids( (string) ( $parsed['in_reply_to'] ?? '' ) ) ),
            'references'   => implode( ' ', self::normalized_msg_ids( (string) ( $parsed['references'] ?? '' ) ) ),
            'auth'         => (string) ( $parsed['auth'] ?? '' ),
            'attachments'  => (int) ( $parsed['attachments'] ?? 0 ),
            'uid'          => (int) ( $meta['uid'] ?? 0 ),
            'action'       => (string) ( $result['action'] ?? ( $parsed['action'] ?? '' ) ),
            'outcome'      => (string) ( $result['outcome'] ?? '' ),
            'result'       => $status,
            'reason'       => $reason,
            'has_code'     => '' !== (string) ( $parsed['code'] ?? '' ),
            'marker_count' => count( (array) ( $parsed['markers'] ?? [] ) ),
        ];
        PressHub_AI_Approval_Mail_Store::record( [
            'direction'   => 'received',
            'kind'        => $link['kind'],
            'post_id'     => $link['post_id'],
            'round'       => $link['round'],
            'approver_id' => $link['approver_id'],
            'message_id'  => (string) ( $parsed['message_id'] ?? '' ),
            'from_email'  => (string) ( $parsed['from'] ?? '' ),
            'to_email'    => '' !== (string) ( $parsed['to'] ?? '' ) ? (string) $parsed['to'] : (string) ( $this->config['username'] ?? '' ),
            'subject'     => (string) ( $parsed['subject'] ?? '' ),
            'body'        => (string) ( $parsed['body'] ?? '' ),
            'headers'     => $headers,
            'status'      => 'received',
            'error'       => $reason,
        ] );
    }

    private function resolve_processed_folder(): string {
        $wanted = (string) $this->config['processed_folder'];
        if ( '' === $wanted ) {
            $wanted = 'Processed';
        }
        $folders = method_exists( $this->client, 'list_folders' ) ? $this->client->list_folders() : [];
        $folders = is_wp_error( $folders ) || ! is_array( $folders ) ? [] : $folders;
        $prefix  = method_exists( $this->client, 'get_personal_namespace_prefix' ) ? (string) $this->client->get_personal_namespace_prefix() : '';
        $delim   = method_exists( $this->client, 'get_delimiter' ) ? (string) $this->client->get_delimiter() : '';
        $full    = '' !== $prefix && 0 !== strpos( $wanted, $prefix ) ? $prefix . $wanted : $wanted;
        $candidates = array_values( array_unique( array_filter( [ $wanted, $full ] ) ) );
        foreach ( $folders as $folder ) {
            $folder = (string) $folder;
            foreach ( $candidates as $candidate ) {
                if ( 0 === strcasecmp( $folder, $candidate ) ) {
                    return $folder;
                }
                $suffix = $delim . $candidate;
                if ( '' !== $delim && 0 !== strpos( $candidate, $delim ) && strlen( $folder ) > strlen( $suffix ) && 0 === strcasecmp( substr( $folder, -strlen( $suffix ) ), $suffix ) ) {
                    return $folder;
                }
            }
        }
        if ( method_exists( $this->client, 'create_folder' ) ) {
            $created = $this->client->create_folder( $full );
            if ( is_wp_error( $created ) && false === stripos( $created->get_error_message(), 'ALREADYEXISTS' ) && false === stripos( $created->get_error_message(), 'already exists' ) ) {
                self::log( 'warning', sprintf( 'Approval mailbox: could not create folder "%s": %s', $full, $created->get_error_message() ) );
            }
        }
        return $full;
    }

    private function raw_headers_all( string $raw ): array {
        $raw = ltrim( $raw, "\r\n" );
        $pos = strpos( $raw, "\r\n\r\n" );
        $sep = 4;
        $lf  = strpos( $raw, "\n\n" );
        if ( false === $pos || ( false !== $lf && $lf < $pos ) ) {
            $pos = $lf;
            $sep = 2;
        }
        $block = false === $pos ? $raw : substr( $raw, 0, $pos );
        $block = preg_replace( "/\r?\n[ \t]+/", ' ', $block );
        $out   = [];
        foreach ( preg_split( "/\r?\n/", (string) $block ) as $line ) {
            $colon = strpos( $line, ':' );
            if ( false === $colon ) {
                continue;
            }
            $name = strtolower( trim( substr( $line, 0, $colon ) ) );
            $out[ $name ][] = trim( substr( $line, $colon + 1 ) );
        }
        return $out;
    }

    private static function strip_quoted_history( string $text ): string {
        $text  = str_replace( [ "\r\n", "\r" ], "\n", $text );
        $lines = explode( "\n", $text );
        $out   = [];
        foreach ( $lines as $line ) {
            if ( preg_match( '/^\s*-{2,}\s*Original Message\s*-{2,}\s*$/i', $line ) || preg_match( '/^\s*On .+ wrote:\s*$/i', $line ) ) {
                break;
            }
            if ( preg_match( '/^\s*>/', $line ) ) {
                continue;
            }
            $out[] = $line;
        }
        return trim( implode( "\n", $out ) );
    }

    /** Convert an email reply's plain-text corrected body to safe article HTML. */
    public static function corrected_text_to_html( string $text ): string {
        $text = str_replace( [ "\r\n", "\r" ], "\n", $text );
        if ( preg_match( '/<(?:p|h[1-6]|a|ul|ol|li|blockquote|div|br|strong|em)\b/i', $text ) ) {
            return trim( wp_kses_post( $text ) );
        }
        $lines   = explode( "\n", $text );
        $blocks  = [];
        $buffer  = [];
        $flush = static function () use ( &$buffer, &$blocks ): void {
            if ( empty( $buffer ) ) {
                return;
            }
            $chunk = trim( implode( "\n", $buffer ) );
            $buffer = [];
            if ( '' === $chunk ) {
                return;
            }
            $html = htmlspecialchars( $chunk, ENT_QUOTES, 'UTF-8' );
            $html = preg_replace_callback( '#https?://[^\s<>"\']+#i', static function ( $m ) {
                $url = rtrim( $m[0], '.,;:!?)]}' );
                $tail = substr( $m[0], strlen( $url ) );
                $href = function_exists( 'esc_url' ) ? esc_url( $url ) : htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
                return '<a href="' . $href . '">' . htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ) . '</a>' . $tail;
            }, $html );
            $blocks[] = '<p>' . str_replace( "\n", "<br />\n", $html ) . '</p>';
        };
        foreach ( $lines as $line ) {
            $trimmed = trim( $line );
            if ( '' === $trimmed ) {
                $flush();
                continue;
            }
            if ( preg_match( '/^#{2,4}\s+(.+)$/u', $trimmed, $m ) ) {
                $flush();
                $blocks[] = '<h2>' . htmlspecialchars( trim( $m[1] ), ENT_QUOTES, 'UTF-8' ) . '</h2>';
                continue;
            }
            $buffer[] = $line;
        }
        $flush();
        return trim( implode( '', $blocks ) );
    }

    /**
     * Parse one raw message into structural/code/marker facts. Marker
     * validation is deferred to process_reply because question and approval
     * replies share the mailbox but not the marker sets.
     */
    public function parse_reply( string $raw ): array {
        $out = [
            'error' => '', 'subject' => '', 'from' => '', 'to' => '', 'reply_to' => '', 'reply_to_present' => false, 'message_id' => '',
            'in_reply_to' => '', 'references' => '', 'code' => '', 'action' => '', 'content' => '',
            'auth' => '', 'attachments' => 0, 'markers' => [], 'body' => '', 'clean_body' => '',
        ];
        $headers_all = $this->raw_headers_all( $raw );
        $msg = PressHub_AI_Mime_Parser::parse( $raw );
        $out['subject']    = (string) ( $msg['subject'] ?? '' );
        $from_raw          = (string) ( $headers_all['from'][0] ?? '' );
        $from_emails       = preg_match_all( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $from_raw, $fm ) ? $fm[0] : [];
        $out['from']       = 1 === count( $from_emails ) ? strtolower( trim( (string) $from_emails[0] ) ) : strtolower( trim( (string) ( $msg['from_email'] ?? '' ) ) );
        $reply_to_headers  = array_values( (array) ( $headers_all['reply-to'] ?? [] ) );
        $out['reply_to_present'] = ! empty( $reply_to_headers );
        if ( $out['reply_to_present'] ) {
            $reply_to_raw = implode( ', ', array_map( 'strval', $reply_to_headers ) );
            $rt_emails    = preg_match_all( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $reply_to_raw, $rm ) ? $rm[0] : [];
            if ( 1 === count( $rt_emails ) ) {
                $parsed_rt      = PressHub_AI_Mime_Parser::parse_address( $reply_to_raw );
                $out['reply_to'] = '' !== (string) $parsed_rt[1] ? strtolower( trim( (string) $parsed_rt[1] ) ) : 'invalid';
            } elseif ( count( $rt_emails ) > 1 ) {
                $out['reply_to'] = 'ambiguous';
            } else {
                $out['reply_to'] = 'invalid';
            }
        }
        if ( count( $from_emails ) > 1 ) {
            $out['from'] = 'ambiguous';
        }
        $to_raw            = (string) ( $headers_all['to'][0] ?? '' );
        $to_emails         = preg_match_all( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $to_raw, $tm ) ? $tm[0] : [];
        $out['to']         = 1 === count( $to_emails ) ? strtolower( trim( (string) $to_emails[0] ) ) : strtolower( trim( $to_raw ) );
        $out['message_id'] = (string) ( $msg['message_id'] ?? '' );
        $out['in_reply_to'] = implode( ' ', (array) ( $headers_all['in-reply-to'] ?? [] ) );
        $out['references']  = implode( ' ', (array) ( $headers_all['references'] ?? [] ) );
        $out['attachments'] = count( (array) ( $msg['attachments'] ?? [] ) );
        // #584: the topmost Authentication-Results is the receiving provider's own verdict.
        $out['auth_top']    = (string) ( array_values( (array) ( $headers_all['authentication-results'] ?? [] ) )[0] ?? '' );
        $out['auth']        = implode( ' ', array_merge( (array) ( $headers_all['authentication-results'] ?? [] ), (array) ( $headers_all['arc-authentication-results'] ?? [] ), (array) ( $headers_all['received-spf'] ?? [] ) ) );

        $body_text = trim( (string) ( $msg['text'] ?? '' ) );
        $out['body'] = '' !== $body_text ? $body_text : trim( (string) ( $msg['html'] ?? '' ) );
        $clean     = '' !== $body_text ? self::strip_quoted_history( $body_text ) : '';
        $out['clean_body'] = $clean;
        // Best-effort code/marker extraction even for structural failures so
        // rejected question replies can be routed to the question audit/notice.
        $extract_codes = static function ( string $search ): array {
            $codes = [];
            if ( preg_match_all( '/\breply[ -]?code\s*[:=]?\s*([A-Za-z0-9][A-Za-z0-9-]{5,63})/i', $search, $cm ) ) {
                foreach ( $cm[1] as $code ) {
                    $codes[ strtoupper( trim( $code, "- \t\r\n" ) ) ] = true;
                }
            }
            if ( empty( $codes ) && preg_match_all( '/\b([A-Fa-f0-9]{12})\b/', $search, $hm ) ) {
                foreach ( $hm[1] as $code ) {
                    $codes[ strtoupper( $code ) ] = true;
                }
            }
            return $codes;
        };
        $codes = $extract_codes( $out['subject'] . "\n" . $clean );
        if ( empty( $codes ) && '' !== $body_text ) {
            $codes = $extract_codes( $out['subject'] . "\n" . $body_text );
        }
        $code_error = '';
        if ( empty( $codes ) ) {
            $code_error = 'reply_code_missing';
        } elseif ( count( $codes ) > 1 ) {
            $code_error = 'reply_code_ambiguous';
        } else {
            $out['code'] = (string) array_key_first( $codes );
        }
        $out['markers'] = self::extract_markers( $clean );
        if ( 1 === count( $out['markers'] ) && in_array( (string) $out['markers'][0]['action'], [ 'approve', 'comments', 'corrected' ], true ) ) {
            $out['action']  = (string) $out['markers'][0]['action'];
            $out['content'] = (string) $out['markers'][0]['content'];
        }

        if ( ! empty( $msg['attachments'] ) ) {
            $out['error'] = 'attachments';
            return $out;
        }
        if ( empty( $msg['has_text_plain'] ) ) {
            $out['error'] = ! empty( $msg['has_html'] ) ? 'html_only' : 'empty_body';
            return $out;
        }
        if ( '' === $body_text ) {
            $out['error'] = 'empty_body';
            return $out;
        }
        if ( preg_match( '/^\s*(?:fwd?|fw)\s*:/i', $out['subject'] ) || preg_match( '/forwarded\s+message/i', $out['subject'] ) ) {
            $out['error'] = 'forwarded';
            return $out;
        }
        if ( preg_match( '/^\s*-{2,}\s*Forwarded message\s*-{2,}/im', $body_text ) || preg_match( '/^\s*Begin forwarded message\s*:/im', $body_text ) || preg_match( '/^\s*Forwarded message\s*:/im', $body_text ) ) {
            $out['error'] = 'forwarded';
            return $out;
        }
        $auth_text = strtolower( $out['auth'] );
        if ( '' !== $auth_text ) {
            if ( preg_match( '/\b(?:spf|dkim|dmarc)\s*=\s*(?:fail|softfail|permerror|reject)\b/i', $auth_text ) || preg_match( '/^\s*(?:fail|softfail|permerror|reject)\b/i', trim( (string) ( $headers_all['received-spf'][0] ?? '' ) ) ) ) {
                $out['error'] = 'auth_fail';
                return $out;
            }
        }
        if ( '' !== $code_error ) {
            if ( 'reply_code_missing' === $code_error && self::is_new_article_candidate( $out ) ) {
                $out['action'] = 'new_article';
            } else {
                $out['error'] = $code_error;
            }
        }
        return $out;
    }

    /**
     * Sender check: From must exactly equal the expected approver address;
     * Reply-To is optional per RFC 5322, but when the header is present it
     * must parse to that same single address (absent is accepted).
     */
    private static function sender_matches( array $parsed, string $email ): bool {
        if ( '' === $email ) {
            return false;
        }
        $from = (string) ( $parsed['from'] ?? '' );
        if ( '' === $from || $from !== $email ) {
            return false;
        }
        if ( ! empty( $parsed['reply_to_present'] ) ) {
            $reply_to = (string) ( $parsed['reply_to'] ?? '' );
            return '' !== $reply_to && $reply_to === $email;
        }
        return true;
    }

    /** Extract all recognized action markers from the unquoted plain-text body. */
    private static function extract_markers( string $clean ): array {
        if ( '' === trim( $clean ) ) {
            return [];
        }
        $lines   = explode( "\n", $clean );
        $markers = [];
        foreach ( $lines as $i => $line ) {
            $trimmed = preg_replace( '/^[\s\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+|[\s\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+$/u', '', $line );
            $trimmed = is_string( $trimmed ) ? $trimmed : trim( $line );
            $trimmed = preg_replace( '/^•\s*/u', '', $trimmed );
            $trimmed = is_string( $trimmed ) ? $trimmed : trim( $line );
            $trimmed = preg_replace( '/^[*_`]+|[*_`]+$/u', '', $trimmed );
            $trimmed = is_string( $trimmed ) ? trim( $trimmed ) : trim( $line );
            if ( '' === $trimmed ) {
                continue;
            }
            $m = null;
            if ( preg_match( '/^APPROVE\b(.*)$/iu', $trimmed, $mm ) ) {
                $m = [ 'action' => 'approve', 'rest' => trim( (string) $mm[1] ) ];
            } elseif ( preg_match( '/^APPROVED(?:\s*[:.!,-]+(.*)|\s*$)/iu', $trimmed, $mm ) ) {
                $m = [ 'action' => 'approve', 'rest' => trim( (string) ( $mm[1] ?? '' ) ) ];
            } elseif ( preg_match( '/^(?:I\s+|OK[\s,!.:-]+|YES[\s,!.:-]+|LGTM[\s,!.:-]+)APPROVE(?:D)?\b(.*)$/iu', $trimmed, $mm ) ) {
                $m = [ 'action' => 'approve', 'rest' => trim( (string) $mm[1] ) ];
            } elseif ( preg_match( '/^(?:APPROVAL|OK\s+TO\s+PUBLISH|GOOD\s+TO\s+GO|LGTM)(?:\s*[:.!,-]*\s*$)/iu', $trimmed ) ) {
                $m = [ 'action' => 'approve', 'rest' => '' ];
            } elseif ( preg_match( '/^(?:ΕΓΚΡ[ΙΊ]ΝΕΤΑΙ|ΕΓΚΡ[ΙΊ]ΝΩ|[ΕΈ]ΓΚΡΙΣΗ)(?:\s*[:.!,-]+(.*)|\s*$)/iu', $trimmed, $mm ) ) {
                $m = [ 'action' => 'approve', 'rest' => trim( (string) ( $mm[1] ?? '' ) ) ];
            } elseif ( preg_match( '/^(?:COMMENTS?|FEEDBACK|REVISIONS?|CHANGES|ΣΧ[ΟΌ]ΛΙ[ΑΟ]|ΠΑΡΑΤΗΡ[ΗΉ]ΣΕΙΣ)(?:\s*[:\-–—]\s*(.*)|\s*$)/iu', $trimmed, $mm ) ) {
                $m = [ 'action' => 'comments', 'rest' => trim( (string) ( $mm[1] ?? '' ) ) ];
            } elseif ( preg_match( '/^(?:CORRECTED(?:\s+(?:VERSION|TEXT|ARTICLE|DRAFT))?|CORRECTION|ΔΙΟΡΘΩΜ[ΕΈ]Ν[ΗΉ]\s+[ΕΈ]ΚΔΟΣΗ|ΔΙΟΡΘΩΜ[ΕΈ]ΝΟ\s+ΚΕ[ΙΊ]ΜΕΝΟ)(?:\s*[:\-–—]\s*(.*)|\s*$)/iu', $trimmed, $mm ) ) {
                $m = [ 'action' => 'corrected', 'rest' => trim( (string) ( $mm[1] ?? '' ) ) ];
            } elseif ( preg_match( '/^(?:ANSWER|REPLY|ΑΠ[ΑΆ]ΝΤΗΣΗ)(?:\s*[:\-–—]\s*(.*)|\s*$)/iu', $trimmed, $mm ) ) {
                $m = [ 'action' => 'answer', 'rest' => trim( (string) ( $mm[1] ?? '' ) ) ];
            } elseif ( preg_match( '/^CONTINUE\b(.*)$/iu', $trimmed, $mm ) ) {
                $m = [ 'action' => 'continue', 'rest' => trim( (string) $mm[1] ) ];
            } elseif ( preg_match( '/^(?:PROCEED|EXTEND|ΣΥΝ[ΕΈ]ΧΙΣΕ)(?:\s*[:.!,-]+(.*)|\s*$)/iu', $trimmed, $mm ) ) {
                $m = [ 'action' => 'continue', 'rest' => trim( (string) ( $mm[1] ?? '' ) ) ];
            } elseif ( preg_match( '/^(?:WRITE\s+NOW|DRAFT\s+NOW|ΓΡ[ΑΆ]ΨΕ\s+Τ[ΩΏ]ΡΑ)\b(.*)$/iu', $trimmed, $mm ) ) {
                $m = [ 'action' => 'write_now', 'rest' => trim( (string) $mm[1] ) ];
            } elseif ( preg_match( '/^STOP\b(.*)$/iu', $trimmed, $mm ) ) {
                $m = [ 'action' => 'stop', 'rest' => trim( (string) $mm[1] ) ];
            } elseif ( preg_match( '/^(?:CANCEL|ΑΚ[ΥΎ]ΡΩΣΕ|ΣΤΑΜ[ΑΆ]ΤΑ)(?:\s*[:.!,-]*\s*$)/iu', $trimmed ) ) {
                $m = [ 'action' => 'stop', 'rest' => '' ];
            } elseif ( preg_match( '/^(?:NEW\s+ARTICLE|RESEARCH(?:\s+ARTICLE)?|Ν[ΕΈ]Ο\s+[ΑΆ]ΡΘΡΟ)\s*[:\-–—]\s*(.*)$/iu', $trimmed, $mm ) ) {
                $m = [ 'action' => 'new_article', 'rest' => trim( (string) $mm[1] ) ];
            }
            if ( null !== $m ) {
                $after = array_slice( $lines, $i + 1 );
                $m['line']    = $i;
                $m['content'] = trim( $m['rest'] . ( ! empty( $after ) ? "\n" . implode( "\n", $after ) : '' ) );
                $markers[] = $m;
            }
        }
        return $markers;
    }

    /** Normalize Message-ID headers into a lowercase id list. */
    private static function normalized_msg_ids( string $joined ): array {
        $ids = [];
        if ( preg_match_all( '/<([^>]+)>/', $joined, $mm ) ) {
            foreach ( $mm[1] as $id ) {
                $ids[] = strtolower( trim( $id ) );
            }
        }
        foreach ( preg_split( '/\s+/', trim( $joined ) ) as $part ) {
            $part = strtolower( trim( $part, " \t<>" ) );
            if ( '' !== $part ) {
                $ids[] = $part;
            }
        }
        return array_values( array_unique( $ids ) );
    }

    /** Process one raw reply: authenticate, act, log and send notices. */
    public function process_reply( string $raw, array $meta = [] ): array {
        $parsed   = $this->parse_reply( $raw );
        $code     = (string) ( $parsed['code'] ?? '' );
        $token    = ( '' !== $code && class_exists( 'PressHub_AI_Journalist_Approval' ) ) ? PressHub_AI_Journalist_Approval::find_token_by_reply_code( $code ) : null;
        $questions = ( '' !== $code && class_exists( 'PressHub_AI_Journalist_Questions' ) ) ? PressHub_AI_Journalist_Questions::find_by_reply_code( $code ) : [];
        $question_like = $this->looks_like_question_mail( $parsed );
        $parsed_error = (string) ( $parsed['error'] ?? '' );

        if ( '' !== $parsed_error ) {
            if ( 1 === count( $questions ) && null === $token ) {
                return $this->reject_question( $parsed_error, $parsed, $questions[0] );
            }
            if ( ! empty( $questions ) || ( null === $token && $question_like ) ) {
                // Both-type or multiple/unresolved question-like mail has no single
                // stored recipient to trust: notice goes to the internal fallback.
                return $this->reject_question( $parsed_error, $parsed, null );
            }
            if ( null === $token && self::is_new_article_candidate( $parsed ) ) {
                return $this->reject_new_article( $parsed_error, $parsed );
            }
            return $this->reject( $parsed_error, $parsed, 0 );
        }
        if ( null !== $token && ! empty( $questions ) ) {
            return $this->reject_question( 'reply_code_ambiguous_type', $parsed, null );
        }
        if ( null === $token && empty( $questions ) ) {
            if ( self::is_new_article_candidate( $parsed ) ) {
                return $this->process_new_article_email( $parsed, $meta );
            }
            if ( $question_like ) {
                return $this->reject_question( 'invalid_reply_code', $parsed, null );
            }
            return $this->reject( 'invalid_reply_code', $parsed, 0 );
        }
        if ( count( $questions ) > 1 ) {
            return $this->reject_question( 'reply_code_ambiguous_type', $parsed, null );
        }
        if ( null !== $token ) {
            return $this->process_approval_reply( $parsed, $token, $meta );
        }
        return $this->process_question_reply( $parsed, $questions[0], $meta );
    }

    private static function parse_new_article_subject( string $subject ): ?string {
        if ( 1 === preg_match( '/^\s*(?:NEW\s+ARTICLE|RESEARCH(?:\s+ARTICLE)?|Ν[ΕΈ]Ο\s+[ΑΆ]ΡΘΡΟ)\s*[:\-–—]\s*(.*)$/iu', trim( $subject ), $m ) ) {
            return trim( (string) $m[1] );
        }
        return null;
    }

    private static function is_new_article_candidate( array $parsed ): bool {
        if ( '' !== (string) ( $parsed['code'] ?? '' ) ) {
            return false;
        }
        if ( null !== self::parse_new_article_subject( (string) ( $parsed['subject'] ?? '' ) ) ) {
            return true;
        }
        foreach ( (array) ( $parsed['markers'] ?? [] ) as $m ) {
            if ( 'new_article' === (string) ( $m['action'] ?? '' ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * #584: whether the provider's own (topmost) Authentication-Results proves
     * the From domain: dmarc=pass, or dkim=pass with header.d (or header.i)
     * equal to the From domain or a parent domain of it (relaxed alignment).
     * Missing results, "none", "neutral" and unaligned passes do not count.
     */
    public static function new_article_auth_verified( array $parsed ): bool {
        $from = strtolower( (string) ( $parsed['from'] ?? '' ) );
        $at   = strrpos( $from, '@' );
        if ( false === $at ) {
            return false;
        }
        $from_domain = rtrim( substr( $from, $at + 1 ), '.' );
        $auth        = strtolower( (string) ( $parsed['auth_top'] ?? '' ) );
        if ( '' === $from_domain || '' === trim( $auth ) ) {
            return false;
        }
        $aligned = static function ( string $d ) use ( $from_domain ): bool {
            $d = rtrim( strtolower( trim( $d, " \t\"'<>;" ) ), '.' );
            if ( false !== strpos( $d, '@' ) ) {
                $d = substr( $d, strrpos( $d, '@' ) + 1 );
            }
            return '' !== $d && ( $d === $from_domain || ( strlen( $from_domain ) > strlen( $d ) && substr( $from_domain, -strlen( '.' . $d ) ) === '.' . $d && false !== strpos( $d, '.' ) ) );
        };
        foreach ( preg_split( '/;/', $auth ) as $clause ) {
            $clause = trim( (string) $clause );
            if ( preg_match( '/^dmarc\s*=\s*pass\b/', $clause ) ) {
                // DMARC pass is about the From domain by definition; check header.from when given.
                if ( ! preg_match( '/header\.from\s*=\s*([^\s;]+)/', $clause, $hm ) || $aligned( $hm[1] ) ) {
                    return true;
                }
            }
            if ( preg_match( '/^dkim\s*=\s*pass\b/', $clause ) && preg_match( '/header\.(?:d|i)\s*=\s*([^\s;]+)/', $clause, $dm ) && $aligned( $dm[1] ) ) {
                return true;
            }
        }
        return false;
    }

    /** Authenticate and queue an editor-commissioned new research article email. */
    private function process_new_article_email( array $parsed, array $meta ): array {
        $new_markers = array_values( array_filter( (array) ( $parsed['markers'] ?? [] ), static function ( $m ) {
            return 'new_article' === (string) ( $m['action'] ?? '' );
        } ) );
        if ( count( $new_markers ) > 1 ) {
            return $this->reject_new_article( 'marker_multiple', $parsed );
        }
        $matched_aid = 0;
        if ( class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
            foreach ( PressHub_AI_Journalist_Approval::active_approvers() as $aid ) {
                $user  = function_exists( 'get_userdata' ) ? get_userdata( (int) $aid ) : null;
                $email = $user && isset( $user->user_email ) ? strtolower( trim( (string) $user->user_email ) ) : '';
                if ( '' !== $email && self::sender_matches( $parsed, $email ) ) {
                    $matched_aid = (int) $aid;
                    break;
                }
            }
        }
        if ( $matched_aid <= 0 ) {
            return $this->reject_new_article( 'sender_mismatch', $parsed );
        }
        // #584: a NEW ARTICLE email has no reply code, so it must carry positive,
        // From-aligned authentication from the mailbox provider.
        if ( ! self::new_article_auth_verified( $parsed ) ) {
            return $this->reject_new_article( 'auth_unverified', $parsed );
        }
        $subject_title = self::parse_new_article_subject( (string) ( $parsed['subject'] ?? '' ) );
        if ( ! empty( $new_markers ) ) {
            $instructions = trim( (string) ( $new_markers[0]['content'] ?? '' ) );
            $title        = ( null !== $subject_title && '' !== $subject_title ) ? $subject_title : trim( (string) ( $parsed['subject'] ?? '' ) );
            if ( '' === $title || null !== self::parse_new_article_subject( $title ) ) {
                $first_line = strtok( $instructions, "\r\n" );
                $title      = false !== $first_line ? trim( $first_line ) : '';
            }
        } else {
            $title        = (string) $subject_title;
            $instructions = trim( (string) ( $parsed['clean_body'] ?? $parsed['body'] ?? '' ) );
        }
        $title        = mb_substr( trim( $title ), 0, 160 );
        $instructions = mb_substr( trim( $instructions ), 0, 4000 );
        if ( '' === $title && '' === $instructions ) {
            return $this->reject_new_article( 'empty_new_article', $parsed );
        }
        if ( '' === $instructions ) {
            $instructions = $title;
        }
        if ( '' === $title ) {
            $first_line = strtok( $instructions, "\r\n" );
            $title      = mb_substr( false !== $first_line ? trim( $first_line ) : $instructions, 0, 120 );
        }
        if ( ! class_exists( 'PressHub_AI_Research_Articles' ) || ! method_exists( 'PressHub_AI_Research_Articles', 'enqueue_editor_topic' ) ) {
            return $this->reject_new_article( 'new_article_queue_failed', $parsed );
        }
        $queued = PressHub_AI_Research_Articles::enqueue_editor_topic( [
            'title'        => $title,
            'instructions' => $instructions,
            'approver_id'  => $matched_aid,
            'message_id'   => (string) ( $parsed['message_id'] ?? '' ),
            'via'          => 'email',
        ] );
        if ( is_wp_error( $queued ) ) {
            return $this->reject_new_article( 'new_article_queue_failed', $parsed );
        }
        $post_id   = (int) ( $queued['post_id'] ?? 0 );
        $duplicate = ! empty( $queued['duplicate'] );
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'journalist_new_article_email_accepted', 'research_article', (string) $post_id, [
                'post_id'     => $post_id,
                'approver_id' => $matched_aid,
                'slug'        => (string) ( $queued['slug'] ?? '' ),
                'date'        => (string) ( $queued['date'] ?? '' ),
                'duplicate'   => $duplicate,
                'message_id'  => (string) ( $parsed['message_id'] ?? '' ),
            ] );
        }
        self::log( 'info', sprintf( 'New research article commissioned by email (post #%d, approver #%d%s).', $post_id, $matched_aid, $duplicate ? ', duplicate' : '' ), [
            'post_id'     => $post_id,
            'approver_id' => $matched_aid,
            'slug'        => (string) ( $queued['slug'] ?? '' ),
        ] );
        if ( ! $duplicate ) {
            $this->send_new_article_confirmation( $queued, $matched_aid, $instructions );
        }
        return [
            'status'      => 'accepted',
            'action'      => 'new_article',
            'post_id'     => $post_id,
            'approver_id' => $matched_aid,
            'slug'        => (string) ( $queued['slug'] ?? '' ),
            'outcome'     => $duplicate ? 'duplicate' : 'queued',
        ];
    }

    private function reject_new_article( string $reason, array $parsed ): array {
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'journalist_new_article_email_rejected', 'research_article', '0', [
                'reason'     => $reason,
                'message_id' => (string) ( $parsed['message_id'] ?? '' ),
                'from'       => (string) ( $parsed['from'] ?? '' ),
            ] );
        }
        self::log( 'warning', 'New research article email rejected (' . $reason . '): no topic queued.', [ 'reason' => $reason ] );
        $to = $this->question_fallback_recipient();
        if ( '' !== $to && class_exists( 'PressHub_AI_Approval_Mailer' ) ) {
            $reasons = [
                'sender_mismatch'          => __( 'the sender address does not exactly match an active Research approver email (and Reply-To, when present, must match it too)', 'presshub-ai-editor' ),
                'auth_fail'                => __( 'the email authentication results (SPF/DKIM/DMARC) failed', 'presshub-ai-editor' ),
                'auth_unverified'          => __( 'the mail provider did not confirm that the email really came from the approver\'s address (a NEW ARTICLE email needs DMARC pass, or DKIM pass for the sender\'s own domain)', 'presshub-ai-editor' ),
                'html_only'                => __( 'only a plain-text email is accepted (not HTML-only)', 'presshub-ai-editor' ),
                'attachments'              => __( 'emails with attachments are not accepted', 'presshub-ai-editor' ),
                'forwarded'                => __( 'forwarded messages are not accepted', 'presshub-ai-editor' ),
                'empty_body'               => __( 'the email body is empty', 'presshub-ai-editor' ),
                'empty_new_article'        => __( 'no topic title or instructions were found after NEW ARTICLE: / RESEARCH:', 'presshub-ai-editor' ),
                'marker_multiple'          => __( 'the email has more than one NEW ARTICLE: / RESEARCH: marker', 'presshub-ai-editor' ),
                'new_article_queue_failed' => __( 'the topic could not be queued in WordPress', 'presshub-ai-editor' ),
            ];
            $why  = $reasons[ $reason ] ?? $reason;
            $body = sprintf(
                /* translators: %s: plain rejection reason */
                __( "Your new research article email could not be accepted: %s.\n\nNo topic was queued. Send a plain-text email from an active Research approver address with NEW ARTICLE: or RESEARCH: in the subject or body.", 'presshub-ai-editor' ),
                $why
            );
            PressHub_AI_Approval_Mailer::send( [
                'to'           => $to,
                'subject'      => '[' . self::site_name() . '] ' . __( 'New research article request not accepted', 'presshub-ai-editor' ),
                'body'         => $body,
                'content_type' => 'text/plain',
                'post_id'      => 0,
                'kind'         => 'notice',
            ] );
        }
        return [ 'status' => 'rejected', 'action' => 'new_article', 'reason' => $reason, 'post_id' => 0 ];
    }

    private function send_new_article_confirmation( array $queued, int $approver_id, string $instructions ): void {
        if ( ! class_exists( 'PressHub_AI_Approval_Mailer' ) ) {
            return;
        }
        $recipients = [];
        if ( class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
            foreach ( PressHub_AI_Journalist_Approval::active_approvers() as $aid ) {
                $user = function_exists( 'get_userdata' ) ? get_userdata( (int) $aid ) : null;
                if ( $user && ! empty( $user->user_email ) ) {
                    $em = sanitize_email( (string) $user->user_email );
                    if ( '' !== $em ) {
                        $recipients[] = $em;
                    }
                }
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
        if ( empty( $recipients ) ) {
            return;
        }
        $actor = $approver_id > 0 && function_exists( 'get_userdata' ) ? get_userdata( $approver_id ) : null;
        $actor_name = $actor && ! empty( $actor->display_name ) ? (string) $actor->display_name : ( $actor && ! empty( $actor->user_login ) ? (string) $actor->user_login : ( 'Editor #' . $approver_id ) );
        $post_id = (int) ( $queued['post_id'] ?? 0 );
        $title   = (string) ( $queued['title'] ?? '' );
        $link    = $post_id > 0 ? admin_url( 'post.php?post=' . $post_id . '&action=edit#presshub-approval' ) : '';
        $subject = '[' . self::site_name() . '] ' . sprintf( /* translators: %s: topic title */ __( 'New research article queued: %s', 'presshub-ai-editor' ), wp_html_excerpt( $title, 80, '…' ) );
        $lines   = [
            __( 'The Research Orchestrator received a new article request by email and queued it to run asynchronously.', 'presshub-ai-editor' ),
            '',
            __( 'Requested by:', 'presshub-ai-editor' ) . ' ' . $actor_name,
            __( 'Topic:', 'presshub-ai-editor' ) . ' ' . $title,
            '',
            __( 'Instructions:', 'presshub-ai-editor' ),
            $instructions,
            '',
            __( 'Next steps: the Orchestrator will research, draft, run QA, and submit the approval package to all active Research approvers.', 'presshub-ai-editor' ),
        ];
        if ( '' !== $link ) {
            $lines[] = __( 'Draft link:', 'presshub-ai-editor' ) . ' ' . $link;
        }
        $lines[] = __( 'This notice contains no approval token or reply code.', 'presshub-ai-editor' );
        $body    = implode( "\n", $lines );
        foreach ( $recipients as $to ) {
            PressHub_AI_Approval_Mailer::send( [
                'to'           => $to,
                'subject'      => $subject,
                'body'         => $body,
                'content_type' => 'text/plain',
                'post_id'      => $post_id,
                'round'        => 0,
                'kind'         => 'notice',
            ] );
        }
    }

    private function looks_like_question_mail( array $parsed ): bool {
        foreach ( (array) ( $parsed['markers'] ?? [] ) as $m ) {
            if ( in_array( (string) ( $m['action'] ?? '' ), [ 'answer', 'continue', 'write_now', 'stop' ], true ) ) {
                return true;
            }
        }
        $subject = (string) ( $parsed['subject'] ?? '' );
        return 1 === preg_match( '/Question on research article|Decision needed/i', $subject );
    }

    /** Existing approval reply path, with markers limited to approval actions. */
    private function process_approval_reply( array $parsed, array $token, array $meta ): array {
        $all_markers = (array) ( $parsed['markers'] ?? [] );
        $approval    = array_values( array_filter( $all_markers, static function ( $m ) {
            return in_array( (string) ( $m['action'] ?? '' ), [ 'approve', 'comments', 'corrected' ], true );
        } ) );
        $post_id = (int) $token['post_id'];
        $token_uid = (int) ( $token['user_id'] ?? 0 );
        if ( empty( $approval ) ) {
            return $this->reject( 'marker_missing', $parsed, $post_id, $token_uid );
        }
        if ( count( $approval ) > 1 ) {
            return $this->reject( 'marker_multiple', $parsed, $post_id, $token_uid );
        }
        $marker = $approval[0];
        $action = (string) $marker['action'];
        $content = 'approve' === $action ? '' : trim( (string) ( $marker['content'] ?? '' ) );
        if ( 'approve' !== $action && '' === $content ) {
            return $this->reject( 'comments' === $action ? 'empty_comments' : 'empty_corrected', $parsed, $post_id, $token_uid );
        }
        $parsed['action']  = $action;
        $parsed['content'] = $content;
        $approver_id = $token_uid;
        $user = function_exists( 'get_userdata' ) ? get_userdata( $approver_id ) : null;
        $email = $user && isset( $user->user_email ) ? strtolower( trim( (string) $user->user_email ) ) : '';
        if ( ! self::sender_matches( $parsed, $email ) ) {
            $matched_active = 0;
            if ( class_exists( 'PressHub_AI_Journalist_Approval' ) && method_exists( 'PressHub_AI_Journalist_Approval', 'active_approvers' ) ) {
                foreach ( PressHub_AI_Journalist_Approval::active_approvers() as $cand_aid ) {
                    $cand_aid = (int) $cand_aid;
                    if ( $cand_aid === $token_uid || $cand_aid <= 0 ) {
                        continue;
                    }
                    $cand_user  = function_exists( 'get_userdata' ) ? get_userdata( $cand_aid ) : null;
                    $cand_email = $cand_user && isset( $cand_user->user_email ) ? strtolower( trim( (string) $cand_user->user_email ) ) : '';
                    if ( '' !== $cand_email && self::sender_matches( $parsed, $cand_email ) ) {
                        $matched_active = $cand_aid;
                        break;
                    }
                }
            }
            if ( $matched_active > 0 ) {
                $approver_id = $matched_active;
            } else {
                if ( 'ambiguous' === (string) ( $parsed['from'] ?? '' ) ) {
                    $mismatch_detail = 'from_ambiguous';
                } elseif ( ! empty( $parsed['reply_to_present'] ) && ( (string) ( $parsed['reply_to'] ?? '' ) !== (string) ( $parsed['from'] ?? '' ) ) ) {
                    $mismatch_detail = 'reply_to_mismatch';
                } else {
                    $mismatch_detail = 'from_not_approver';
                }
                return $this->reject( 'sender_mismatch', $parsed, $post_id, $token_uid, [
                    'mismatch_detail' => $mismatch_detail,
                    'token_user_id'   => $token_uid,
                ] );
            }
        }
        $thread_present = '' !== trim( (string) $parsed['in_reply_to'] ) || '' !== trim( (string) $parsed['references'] );
        if ( $thread_present ) {
            $stored_mid = strtolower( trim( (string) ( $token['message_id'] ?? '' ) ) );
            $ids = self::normalized_msg_ids( (string) $parsed['in_reply_to'] . ' ' . (string) $parsed['references'] );
            if ( '' === $stored_mid || ! in_array( $stored_mid, $ids, true ) ) {
                return $this->reject( 'thread_mismatch', $parsed, $post_id, $token_uid );
            }
        }
        $title = '';
        if ( 'corrected' === $action ) {
            $post = get_post( $post_id );
            $title = $post ? (string) $post->post_title : '';
            $html = self::corrected_text_to_html( (string) $content );
        } else {
            $html = (string) $content;
        }
        $result = PressHub_AI_Journalist_Approval::handle_mailbox_reply(
            $post_id,
            (string) $parsed['code'],
            $action,
            $html,
            $approver_id,
            [
                'message_id'      => (string) ( $token['message_id'] ?? '' ),
                'reply_code_hash' => (string) ( $token['reply_code_hash'] ?? '' ),
                'title'           => $title,
                'mailbox_uid'     => (int) ( $meta['uid'] ?? 0 ),
            ]
        );
        if ( is_wp_error( $result ) ) {
            return $this->reject( (string) $result->get_error_code(), $parsed, $post_id, $token_uid );
        }
        self::audit( 'journalist_approval_reply_accepted', $post_id, [
            'action'          => $action,
            'message_id'      => (string) ( $token['message_id'] ?? '' ),
            'reply_code_hash' => (string) ( $token['reply_code_hash'] ?? '' ),
        ] );
        self::log( 'info', sprintf( 'Approval reply accepted for post #%d (%s).', $post_id, $action ), [ 'post_id' => $post_id, 'action' => $action ] );
        return [ 'status' => 'accepted', 'action' => $action, 'post_id' => $post_id, 'outcome' => is_array( $result ) ? (string) ( $result['outcome'] ?? ( $result['status'] ?? 'done' ) ) : 'done' ];
    }

    /** Question / escalation reply path. */
    private function process_question_reply( array $parsed, array $row, array $meta ): array {
        $markers = (array) ( $parsed['markers'] ?? [] );
        if ( empty( $markers ) ) {
            return $this->reject_question( 'question_marker_missing', $parsed, $row );
        }
        if ( count( $markers ) > 1 ) {
            return $this->reject_question( 'question_marker_multiple', $parsed, $row );
        }
        $marker = $markers[0];
        $action = (string) ( $marker['action'] ?? '' );
        if ( in_array( $action, [ 'approve', 'corrected' ], true ) ) {
            return $this->reject_question( 'question_marker_invalid', $parsed, $row );
        }
        $allowed = class_exists( 'PressHub_AI_Journalist_Questions' ) ? PressHub_AI_Journalist_Questions::allowed_reply_actions( $row ) : [];
        if ( ! in_array( $action, $allowed, true ) ) {
            $kind = class_exists( 'PressHub_AI_Journalist_Questions' ) ? PressHub_AI_Journalist_Questions::question_kind( $row ) : '';
            if ( 'cost_limit' === $kind && in_array( $action, [ 'continue', 'write_now' ], true ) ) {
                $reason = 'question_marker_cost_limit';
            } elseif ( 'turn_limit' === $kind && 'continue' === $action ) {
                $reason = 'question_turn_limit_maxed';
            } else {
                $reason = 'question_marker_invalid';
            }
            return $this->reject_question( $reason, $parsed, $row );
        }
        $content = trim( (string) ( $marker['content'] ?? '' ) );
        if ( in_array( $action, [ 'answer', 'comments' ], true ) ) {
            if ( '' === $content ) {
                return $this->reject_question( 'question_answer_empty', $parsed, $row );
            }
            $answer   = $content;
            $decline  = false;
            $reason   = '';
        } elseif ( 'stop' === $action ) {
            $answer  = '';
            $decline = true;
            $reason  = 'STOP: drop this topic';
        } else {
            $answer  = in_array( $action, [ 'continue', 'write_now' ], true ) ? strtoupper( str_replace( '_', ' ', $action ) ) : '';
            $decline = false;
            $reason  = '';
        }
        $uid   = (int) ( $row['reply_user_id'] ?? 0 );
        $user  = $uid > 0 && function_exists( 'get_userdata' ) ? get_userdata( $uid ) : null;
        $email = $user && isset( $user->user_email ) ? strtolower( trim( (string) $user->user_email ) ) : '';
        if ( ! self::sender_matches( $parsed, $email ) ) {
            return $this->reject_question( 'sender_mismatch', $parsed, $row );
        }
        if ( ! $user || ( function_exists( 'user_can' ) && ! user_can( $uid, PressHub_Capabilities::briefing() ) ) ) {
            return $this->reject_question( 'recipient_inactive', $parsed, $row );
        }
        if ( (int) ( $row['reply_user_is_approver'] ?? 0 ) === 1 ) {
            $approvers = class_exists( 'PressHub_AI_Settings_Storage' ) ? array_map( 'intval', (array) PressHub_AI_Settings_Storage::get_research_approvers() ) : [];
            if ( ! in_array( $uid, $approvers, true ) ) {
                return $this->reject_question( 'recipient_inactive', $parsed, $row );
            }
        }
        $thread_present = '' !== trim( (string) $parsed['in_reply_to'] ) || '' !== trim( (string) $parsed['references'] );
        if ( $thread_present ) {
            $stored_mid = strtolower( trim( (string) ( $row['message_id'] ?? '' ) ) );
            $ids = self::normalized_msg_ids( (string) $parsed['in_reply_to'] . ' ' . (string) $parsed['references'] );
            if ( '' === $stored_mid || ! in_array( $stored_mid, $ids, true ) ) {
                return $this->reject_question( 'thread_mismatch', $parsed, $row );
            }
        }
        $now   = class_exists( 'PressHub_AI_Journalist_Questions' ) ? PressHub_AI_Journalist_Questions::now() : time();
        $active_error = class_exists( 'PressHub_AI_Journalist_Questions' ) ? PressHub_AI_Journalist_Questions::reply_active_error( $row, $now ) : 'question_stale';
        if ( null !== $active_error ) {
            return $this->reject_question( (string) $active_error, $parsed, $row );
        }
        $result = PressHub_AI_Journalist_Questions::respond( (int) $row['id'], $answer, $decline, $reason, $uid, [
            'strict' => true,
            'via'    => 'email',
            'action' => $action,
            'now'    => $now,
        ] );
        if ( is_wp_error( $result ) ) {
            $code = (string) $result->get_error_code();
            $map  = [
                'question_reply_used'    => 'question_reply_used',
                'question_reply_expired' => 'question_reply_expired',
                'question_closed'        => 'question_closed',
                'question_stale'         => 'question_stale',
                'question_marker_invalid'   => 'question_marker_invalid',
                'question_turn_limit_maxed' => 'question_turn_limit_maxed',
                'empty_answer'              => 'question_answer_empty',
                'question_missing'          => 'question_closed',
            ];
            return $this->reject_question( $map[ $code ] ?? 'question_closed', $parsed, $row );
        }
        $post_id = (int) ( $row['post_id'] ?? 0 );
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'journalist_question_reply_accepted', 'journalist_team_question', (string) (int) $row['id'], [
                'question_id'     => (int) $row['id'],
                'post_id'         => $post_id,
                'action'          => $action,
                'user_id'         => $uid,
                'message_id'      => (string) ( $row['message_id'] ?? '' ),
                'reply_code_hash' => (string) ( $row['reply_code_hash'] ?? '' ),
            ] );
        }
        self::log( 'info', sprintf( 'Question reply accepted for question #%d (%s).', (int) $row['id'], $action ), [
            'question_id' => (int) $row['id'],
            'post_id'     => $post_id,
            'action'      => $action,
        ] );
        $this->send_question_confirmation( $row, $action, $answer, $email );
        return [
            'status'      => 'accepted',
            'action'      => $action,
            'post_id'     => $post_id,
            'question_id' => (int) $row['id'],
            'outcome'     => is_array( $result ) ? (string) ( $result['outcome'] ?? 'active' ) : 'active',
        ];
    }

    private function reject_question( string $reason, array $parsed, ?array $question ): array {
        $post_id = $question ? (int) ( $question['post_id'] ?? 0 ) : 0;
        $qid     = $question ? (int) ( $question['id'] ?? 0 ) : 0;
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'journalist_question_reply_rejected', 'journalist_team_question', (string) $qid, [
                'reason'      => $reason,
                'question_id' => $qid,
                'post_id'     => $post_id,
                'message_id'  => (string) ( $parsed['message_id'] ?? '' ),
                'has_code'    => '' !== (string) ( $parsed['code'] ?? '' ),
            ] );
        }
        self::log( 'warning', 'Question reply rejected (' . $reason . '): no state changed; use the WordPress link.', [
            'reason'      => $reason,
            'question_id' => $qid,
            'post_id'     => $post_id,
        ] );
        $this->send_question_rejection_notice( $reason, $question );
        return [ 'status' => 'rejected', 'reason' => $reason, 'post_id' => $post_id, 'question_id' => $qid ];
    }

    private function question_fallback_recipient(): string {
        if ( class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
            $active = PressHub_AI_Journalist_Approval::active_approvers();
            $approver_id = (int) ( $active[0] ?? 0 );
            $user = $approver_id > 0 && function_exists( 'get_userdata' ) ? get_userdata( $approver_id ) : null;
            if ( $user && ! empty( $user->user_email ) ) {
                return (string) $user->user_email;
            }
        }
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            $to = (string) PressHub_AI_Settings_Storage::get_qa_editor_email();
            if ( '' !== $to ) {
                return $to;
            }
        }
        return sanitize_email( (string) get_option( 'admin_email', '' ) );
    }

    private function send_question_rejection_notice( string $reason, ?array $question ): void {
        $to = '';
        if ( $question ) {
            $uid  = (int) ( $question['reply_user_id'] ?? 0 );
            $user = $uid > 0 && function_exists( 'get_userdata' ) ? get_userdata( $uid ) : null;
            if ( $user && ! empty( $user->user_email ) ) {
                $to = (string) $user->user_email;
            }
            if ( '' === $to ) {
                return;
            }
        } else {
            $to = $this->question_fallback_recipient();
        }
        if ( '' === $to ) {
            return;
        }
        $subject = '[' . self::site_name() . '] ' . __( 'Question reply not accepted', 'presshub-ai-editor' );
        $reasons = [
            'sender_mismatch'          => __( 'the sender address does not exactly match the editor this question was sent to (and Reply-To, when present, must match it too)', 'presshub-ai-editor' ),
            'recipient_inactive'       => __( 'the editor this question was sent to is no longer an active editor or approver', 'presshub-ai-editor' ),
            'thread_mismatch'          => __( 'the reply is not in the question email thread', 'presshub-ai-editor' ),
            'reply_code_missing'       => __( 'the reply code is missing', 'presshub-ai-editor' ),
            'reply_code_ambiguous'     => __( 'the reply has more than one reply code', 'presshub-ai-editor' ),
            'invalid_reply_code'       => __( 'the reply code is not valid for a current question', 'presshub-ai-editor' ),
            'reply_code_ambiguous_type' => __( 'the reply code matches more than one request type', 'presshub-ai-editor' ),
            'question_reply_used'      => __( 'the reply code has already been used', 'presshub-ai-editor' ),
            'question_reply_expired'   => __( 'the question deadline has passed', 'presshub-ai-editor' ),
            'question_closed'          => __( 'the question is already closed', 'presshub-ai-editor' ),
            'question_stale'           => __( 'the research run is no longer waiting for this question', 'presshub-ai-editor' ),
            'question_marker_missing'  => __( 'the reply needs exactly one marker for this question kind', 'presshub-ai-editor' ),
            'question_marker_multiple' => __( 'the reply has more than one reply marker', 'presshub-ai-editor' ),
            'question_marker_invalid'  => __( 'that marker is not valid for this question kind', 'presshub-ai-editor' ),
            'question_marker_cost_limit' => __( 'cost caps are not raised by email — raise the limit in Settings or reply STOP', 'presshub-ai-editor' ),
            'question_turn_limit_maxed'  => __( 'this article has already reached twice the maximum turn limit — reply WRITE NOW or STOP instead', 'presshub-ai-editor' ),
            'question_answer_empty'      => __( 'the ANSWER:/COMMENTS: marker has no text', 'presshub-ai-editor' ),
            'auth_fail'                => __( 'the email authentication results (SPF/DKIM/DMARC) failed', 'presshub-ai-editor' ),
            'html_only'                => __( 'only a plain-text reply is accepted (not HTML-only)', 'presshub-ai-editor' ),
            'attachments'              => __( 'replies with attachments are not accepted', 'presshub-ai-editor' ),
            'forwarded'                => __( 'forwarded messages are not accepted', 'presshub-ai-editor' ),
            'empty_body'               => __( 'the reply body is empty', 'presshub-ai-editor' ),
        ];
        $why  = $reasons[ $reason ] ?? $reason;
        $body = sprintf(
            /* translators: %s: plain rejection reason */
            __( "Your reply to the research question email could not be accepted: %s.\n\nNo state was changed. Please use the WordPress link in the question email (or the Team question box in WordPress) to answer.", 'presshub-ai-editor' ),
            $why
        );
        if ( $question && (int) ( $question['post_id'] ?? 0 ) > 0 ) {
            $post = get_post( (int) $question['post_id'] );
            if ( $post ) {
                $body .= "\n\n" . __( 'Article:', 'presshub-ai-editor' ) . ' ' . (string) $post->post_title;
                $body .= "\n" . __( 'Draft link:', 'presshub-ai-editor' ) . ' ' . admin_url( 'post.php?post=' . (int) $question['post_id'] . '&action=edit#presshub-team-question' );
            }
        }
        $ra_url = PressHub_AI_Research_Articles_Admin::url();
        $body .= "\n\n" . __( 'Research articles:', 'presshub-ai-editor' ) . ' ' . $ra_url;
        $sent = false;
        if ( class_exists( 'PressHub_AI_Approval_Mailer' ) ) {
            $sent = true === PressHub_AI_Approval_Mailer::send( [
                'to'           => $to,
                'subject'      => $subject,
                'body'         => $body,
                'content_type' => 'text/plain',
                'post_id'      => (int) ( $question['post_id'] ?? 0 ),
                'approver_id'  => (int) ( $question['reply_user_id'] ?? 0 ),
                'kind'         => 'notice',
            ] );
        }
        if ( ! $sent ) {
            self::log( 'warning', 'Question reply rejection notice could not be sent.', [ 'question_id' => (int) ( $question['id'] ?? 0 ) ] );
        }
    }

    private function send_question_confirmation( array $row, string $action, string $answer, string $to ): void {
        if ( '' === $to ) {
            return;
        }
        $label = [
            'answer'    => __( 'answer recorded; the team will resume with it', 'presshub-ai-editor' ),
            'comments'  => __( 'guidance recorded; the team will resume with it', 'presshub-ai-editor' ),
            'continue'  => __( 'CONTINUE recorded; the team will run one more round', 'presshub-ai-editor' ),
            'write_now' => __( 'WRITE NOW recorded; the writer will draft with the current evidence', 'presshub-ai-editor' ),
            'stop'      => __( 'STOP recorded; this topic is dropped for today', 'presshub-ai-editor' ),
        ][ $action ] ?? __( 'reply recorded', 'presshub-ai-editor' );
        $body = __( 'Your reply to the research question email was accepted.', 'presshub-ai-editor' ) . "\n\n" . __( 'Recorded:', 'presshub-ai-editor' ) . ' ' . $label;
        $body .= "\n" . __( 'Question:', 'presshub-ai-editor' ) . ' #' . (int) ( $row['id'] ?? 0 );
        $post_id = (int) ( $row['post_id'] ?? 0 );
        if ( $post_id > 0 ) {
            $post = get_post( $post_id );
            if ( $post ) {
                $body .= "\n\n" . __( 'Article:', 'presshub-ai-editor' ) . ' ' . (string) $post->post_title;
                $body .= "\n" . __( 'Draft link:', 'presshub-ai-editor' ) . ' ' . admin_url( 'post.php?post=' . $post_id . '&action=edit#presshub-team-question' );
            }
        }
        $ra_url = PressHub_AI_Research_Articles_Admin::url();
        $body .= "\n" . __( 'Research articles:', 'presshub-ai-editor' ) . ' ' . $ra_url;
        $subject = '[' . self::site_name() . '] ' . __( 'Question reply accepted', 'presshub-ai-editor' );
        $sent    = false;
        if ( class_exists( 'PressHub_AI_Approval_Mailer' ) ) {
            $sent = true === PressHub_AI_Approval_Mailer::send( [
                'to'           => $to,
                'subject'      => $subject,
                'body'         => $body,
                'content_type' => 'text/plain',
                'post_id'      => (int) ( $row['post_id'] ?? 0 ),
                'approver_id'  => (int) ( $row['reply_user_id'] ?? 0 ),
                'kind'         => 'notice',
            ] );
        }
        if ( ! $sent ) {
            self::log( 'warning', 'Question reply confirmation could not be sent.', [ 'question_id' => (int) ( $row['id'] ?? 0 ) ] );
        }
    }

    /** Public alias used by callers/tests for a single raw message. */
    public function process_raw( string $raw, array $meta = [] ): array {
        return $this->process_reply( $raw, $meta );
    }

    private function reject( string $reason, array $parsed, int $post_id, int $target_approver_id = 0, array $extra = [] ): array {
        $details = array_merge( [
            'reason'     => $reason,
            'message_id' => (string) ( $parsed['message_id'] ?? '' ),
            'has_code'   => '' !== (string) ( $parsed['code'] ?? '' ),
        ], $extra );
        self::audit( 'journalist_approval_reply_rejected', $post_id, $details );
        self::log( 'warning', 'Approval reply rejected (' . $reason . '): no state changed; use the secure link.', array_merge( [ 'reason' => $reason, 'post_id' => $post_id ], $extra ) );
        $this->send_rejection_notice( $reason, $post_id, $target_approver_id );
        return array_merge( [ 'status' => 'rejected', 'reason' => $reason, 'post_id' => $post_id ], $extra );
    }

    private function send_rejection_notice( string $reason, int $post_id = 0, int $target_approver_id = 0 ): void {
        $to = '';
        if ( $target_approver_id > 0 && function_exists( 'get_userdata' ) ) {
            $target_user = get_userdata( $target_approver_id );
            if ( $target_user && ! empty( $target_user->user_email ) ) {
                $to = (string) $target_user->user_email;
            }
        }
        if ( '' === $to && class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
            $active = PressHub_AI_Journalist_Approval::active_approvers();
            $approver_id = (int) ( $active[0] ?? 0 );
            $user = $approver_id > 0 && function_exists( 'get_userdata' ) ? get_userdata( $approver_id ) : null;
            if ( $user && ! empty( $user->user_email ) ) {
                $to = (string) $user->user_email;
            }
        }
        if ( '' === $to && class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            $to = PressHub_AI_Settings_Storage::get_qa_editor_email();
        }
        if ( '' === $to ) {
            $to = sanitize_email( (string) get_option( 'admin_email', '' ) );
        }
        if ( '' === $to ) {
            return;
        }
        $subject = '[' . self::site_name() . '] ' . __( 'Approval reply not accepted', 'presshub-ai-editor' );
        $reasons = [
            'sender_mismatch' => __( 'the sender address does not exactly match the chosen Approval Editor email (and Reply-To, when present, must match it too)', 'presshub-ai-editor' ),
            'reply_code_missing' => __( 'the reply code is missing', 'presshub-ai-editor' ),
            'reply_code_ambiguous' => __( 'the reply has more than one reply code', 'presshub-ai-editor' ),
            'invalid_reply_code' => __( 'the reply code is not valid for a current approval round', 'presshub-ai-editor' ),
            'approval_reply_code_used' => __( 'the reply code has already been used', 'presshub-ai-editor' ),
            'approval_reply_code_expired' => __( 'the reply code has expired', 'presshub-ai-editor' ),
            'thread_mismatch' => __( 'the reply is not in the approval email thread', 'presshub-ai-editor' ),
            'auth_fail' => __( 'the email authentication results (SPF/DKIM/DMARC) failed', 'presshub-ai-editor' ),
            'html_only' => __( 'only a plain-text reply is accepted (not HTML-only)', 'presshub-ai-editor' ),
            'attachments' => __( 'replies with attachments are not accepted', 'presshub-ai-editor' ),
            'forwarded' => __( 'forwarded messages are not accepted', 'presshub-ai-editor' ),
            'marker_missing' => __( 'the reply needs exactly one marker: APPROVE, COMMENTS: or CORRECTED VERSION:', 'presshub-ai-editor' ),
            'marker_multiple' => __( 'the reply has more than one action marker', 'presshub-ai-editor' ),
            'empty_comments' => __( 'the COMMENTS: marker has no comments', 'presshub-ai-editor' ),
            'empty_corrected' => __( 'the CORRECTED VERSION: marker has no corrected text', 'presshub-ai-editor' ),
            'empty_body' => __( 'the reply body is empty', 'presshub-ai-editor' ),
            'approval_revision_running' => __( 'a comment revision is queued or running; wait for the new version\'s approval email before approving, sending comments or submitting a corrected version', 'presshub-ai-editor' ),
        ];
        $why = $reasons[ $reason ] ?? $reason;
        if ( 'approval_revision_running' === $reason ) {
            $body = sprintf(
                /* translators: %s: plain rejection reason */
                __( "Your reply to the approval email could not be accepted: %s.\n\nNo state was changed. Wait for the new version's approval email before approving or sending a corrected version.", 'presshub-ai-editor' ),
                $why
            );
        } else {
            $body = sprintf(
                /* translators: %s: plain rejection reason */
                __( "Your reply to the approval email could not be accepted: %s.\n\nNo state was changed. Please use the secure link in the approval email (or the Approval box in WordPress) to approve, send comments or submit a corrected version.", 'presshub-ai-editor' ),
                $why
            );
        }
        if ( $post_id > 0 ) {
            $body .= "\n\n" . __( 'Article:', 'presshub-ai-editor' ) . ' ' . (string) ( get_post( $post_id )->post_title ?? '' );
        }
        $sent = false;
        if ( class_exists( 'PressHub_AI_Approval_Mailer' ) ) {
            $sent = true === PressHub_AI_Approval_Mailer::send( [
                'to'           => $to,
                'subject'      => $subject,
                'body'         => $body,
                'content_type' => 'text/plain',
                'post_id'      => $post_id,
                'kind'         => 'notice',
            ] );
        }
        if ( ! $sent ) {
            self::log( 'warning', 'Approval reply rejection notice could not be sent.', [ 'post_id' => $post_id ] );
        }
    }
}
