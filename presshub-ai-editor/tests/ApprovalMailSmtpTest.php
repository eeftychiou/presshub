<?php
/**
 * #549 slice 1: approval emails go out over SMTP as the approval mailbox and
 * sent mail is kept on record. Red-first acceptance test.
 */

if ( ! function_exists( 'wp_safe_redirect' ) ) { function wp_safe_redirect( $location, $status = 302 ) { throw new RuntimeException( 'wp_safe_redirect: ' . (string) $location ); } }
if ( ! function_exists( 'delete_post_meta' ) ) { function delete_post_meta( $post_id, $key, $value = '' ) { unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] ); return true; } }
if ( ! function_exists( 'add_meta_box' ) ) { function add_meta_box( $id, $title, $callback, $screen = null, $context = 'advanced', $priority = 'default' ) { $GLOBALS['META_BOXES'][ $id ] = [ 'title' => $title, 'callback' => $callback ]; } }
if ( ! function_exists( 'get_users' ) ) { function get_users( $args = [] ) { return array_values( array_filter( (array) ( $GLOBALS['MOCK_USERS'] ?? [] ), static function ( $u ) { return ! empty( $u->ID ); } ) ); } }
if ( ! function_exists( 'user_can' ) ) {
    function user_can( $user_id, $cap ) { $u = $GLOBALS['MOCK_USERS'][ (int) $user_id ] ?? null; return $u && ( ! empty( $u->allcaps[ $cap ] ) || in_array( $cap, (array) ( $u->caps ?? [] ), true ) ); }
}
require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
if ( ! function_exists( 'set_url_scheme' ) ) { function set_url_scheme( $url, $scheme = null ) { return 'https' === $scheme ? preg_replace( '#^http://#i', 'https://', (string) $url ) : (string) $url; } }
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
require_once __DIR__ . '/settings-sections-helper.php';

$failures = 0;
$checks   = 0;
function asmtp_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) { $failures++; echo "  FAIL: {$label}\n"; }
}

asmtp_check( 'SMTP client class exists', class_exists( 'PressHub_AI_Smtp_Client' ) );
asmtp_check( 'approval mailer class exists', class_exists( 'PressHub_AI_Approval_Mailer' ) );
asmtp_check( 'approval mail record store exists', class_exists( 'PressHub_AI_Approval_Mail_Store' ) );

/**
 * Scripted SMTP server transport. Records every command and message.
 */
class ASMTP_Fake_Transport {
    public static ?object $last = null;
    public static array $instances = [];
    public static string $fail = '';
    public static string $fail_rcpt = '';
    public static string $fail_message = '554 5.7.1 Message rejected by test server';
    public $lines = [];
    public $writes = [];
    public $sent = [];
    public $tls = false;
    private $data_mode = false;
    private $data_buf = '';
    private $auth_step = '';
    private $auth_user = '';
    private $auth_pass = '';

    public function __construct() { self::$last = $this; self::$instances[] = $this; }

    public function open( string $host, int $port, string $encryption, int $timeout, bool $verify_ssl ) {
        $this->writes[] = "OPEN {$host}:{$port}:{$encryption}";
        if ( 'ssl' === $encryption ) { $this->tls = true; }
        if ( 'connect' === self::$fail ) { return new WP_Error( 'smtp_connect_failed', 'Connection refused by test server' ); }
        $this->lines[] = '220 smtp.test ESMTP';
        return true;
    }
    public function enable_crypto(): bool { $this->writes[] = 'STARTTLS'; $this->tls = true; return true; }
    public function read_line(): ?string {
        if ( empty( $this->lines ) ) { return null; }
        return array_shift( $this->lines ) . "\r\n";
    }
    public function write( string $data ): bool {
        $this->writes[] = $data;
        if ( $this->data_mode ) {
            $this->data_buf .= $data;
            $pos = strpos( $this->data_buf, "\r\n.\r\n" );
            if ( false === $pos ) { return true; }
            $raw = substr( $this->data_buf, 0, $pos );
            $this->data_buf = '';
            $this->data_mode = false;
            $raw = str_replace( "\r\n..", "\r\n.", $raw );
            if ( 'data' === self::$fail ) { $this->lines[] = self::$fail_message; return true; }
            $this->sent[] = $raw;
            $this->lines[] = '250 2.0.0 OK queued as TEST123';
            return true;
        }
        foreach ( preg_split( "/\r\n/", trim( $data ) ) as $line ) {
            if ( '' === $line ) { continue; }
            $upper = strtoupper( $line );
            if ( '' !== $this->auth_step ) {
                if ( 'user' === $this->auth_step ) {
                    $this->auth_user = base64_decode( $line );
                    $this->auth_step = 'pass';
                    $this->lines[] = '334 UGFzc3dvcmQ6';
                } else {
                    $this->auth_pass = base64_decode( $line );
                    $this->auth_step = '';
                    if ( 'approvals@example.test' === $this->auth_user && 's3cret' === $this->auth_pass ) {
                        $this->lines[] = '235 2.7.0 Authentication successful';
                    } else {
                        $this->lines[] = '535 5.7.8 Authentication credentials invalid';
                    }
                }
                continue;
            }
            if ( 0 === strpos( $upper, 'EHLO' ) || 0 === strpos( $upper, 'HELO' ) ) {
                $this->lines[] = '250-smtp.test';
                $this->lines[] = '250-AUTH PLAIN LOGIN';
                $this->lines[] = '250 STARTTLS';
            } elseif ( 0 === strpos( $upper, 'STARTTLS' ) ) {
                $this->lines[] = '220 2.0.0 Ready to start TLS';
            } elseif ( 0 === strpos( $upper, 'AUTH PLAIN' ) ) {
                $payload = trim( substr( $line, 11 ) );
                $decoded = explode( "\0", (string) base64_decode( $payload ) );
                $user = (string) ( $decoded[1] ?? '' );
                $pass = (string) ( $decoded[2] ?? '' );
                if ( 'approvals@example.test' === $user && 's3cret' === $pass ) { $this->lines[] = '235 2.7.0 Authentication successful'; }
                else { $this->lines[] = '535 5.7.8 Authentication credentials invalid'; }
            } elseif ( 0 === strpos( $upper, 'AUTH LOGIN' ) ) {
                $this->auth_step = 'user';
                $this->lines[] = '334 VXNlcm5hbWU6';
            } elseif ( 0 === strpos( $upper, 'MAIL FROM:' ) ) {
                $this->lines[] = '250 2.1.0 Sender OK';
            } elseif ( 0 === strpos( $upper, 'RCPT TO:' ) ) {
                $to = strtolower( trim( substr( $line, 8 ), " <>\t" ) );
                if ( 'rcpt' === self::$fail || ( '' !== self::$fail_rcpt && strtolower( self::$fail_rcpt ) === $to ) ) { $this->lines[] = self::$fail_message; }
                else { $this->lines[] = '250 2.1.5 Recipient OK'; }
            } elseif ( 'DATA' === $upper ) {
                $this->data_mode = true;
                $this->data_buf = '';
                $this->lines[] = '354 End data with <CR><LF>.<CR><LF>';
            } elseif ( 0 === strpos( $upper, 'QUIT' ) ) {
                $this->lines[] = '221 2.0.0 Bye';
            } elseif ( 0 === strpos( $upper, 'RSET' ) ) {
                $this->lines[] = '250 2.0.0 Flushed';
            } else {
                $this->lines[] = '500 5.5.1 Unknown command';
            }
        }
        return true;
    }
    public function close(): void {}
}

class ASMTP_Fake_Imap {
    public $calls = [];
    public $appends = [];
    public $connect_error = null;
    public $messages = [];
    public $folders = [ 'INBOX', 'Sent', 'Processed' ];
    public $prefix = '';
    public function connect( $host, $port, $enc = 'ssl', $timeout = 30, $verify = true ) {
        $this->calls[] = "connect:{$host}:{$enc}";
        if ( $this->connect_error ) { return new WP_Error( 'imap_connect_failed', $this->connect_error ); }
        return true;
    }
    public function login( $u, $p ) { $this->calls[] = 'login:' . $u; return true; }
    public function select( $folder ) { $this->calls[] = 'select:' . $folder; return [ 'exists' => count( $this->messages ) ]; }
    public function search_uids( $criteria ) { $this->calls[] = 'search'; return array_keys( $this->messages ); }
    public function fetch_meta( $uids ) { return []; }
    public function fetch_raw( $uid ) { return $this->messages[ $uid ] ?? new WP_Error( 'imap_fetch_empty', 'missing' ); }
    public function list_folders() { return $this->folders; }
    public function create_folder( $name ) {
        $this->calls[] = 'create:' . $name;
        if ( in_array( $name, $this->folders, true ) ) {
            return new WP_Error( 'imap_already_exists', '[ALREADYEXISTS] Mailbox already exists' );
        }
        $this->folders[] = $name;
        return true;
    }
    public function get_delimiter() { return '.'; }
    public function get_personal_namespace_prefix() { return $this->prefix; }
    public function add_flags( $uid, $flags ) { return true; }
    public function move( $uid, $folder ) { $this->calls[] = 'move:' . $folder; return true; }
    public function append( string $folder, string $raw, array $flags = [] ) {
        $this->calls[] = 'append:' . $folder;
        $this->appends[] = [ 'folder' => $folder, 'raw' => $raw, 'flags' => $flags ];
        return true;
    }
    public function disconnect(): void { $this->calls[] = 'disconnect'; }
}

class ASMTP_Fake_Imap_Transport {
    public $lines = [];
    public $writes = [];
    public $last_raw = '';
    public function open( $host, $port, $enc, $timeout, $verify ) { $this->lines[] = '* OK IMAP ready'; return true; }
    public function enable_crypto(): bool { return true; }
    public function read_line(): ?string {
        if ( empty( $this->lines ) ) { return null; }
        return array_shift( $this->lines ) . "\r\n";
    }
    public function write( string $data ): bool {
        $this->writes[] = $data;
        if ( preg_match( '/\{(\d+)\}\r\n$/', $data, $m ) ) {
            $this->lines[] = '+ continue';
        } elseif ( 0 === strpos( $data, 'P1 OK' ) ) {
            // never used
        } else {
            $this->last_raw = $data;
            $this->lines[] = 'P1 OK APPEND completed';
        }
        return true;
    }
    public function close(): void {}
}

function asmtp_fake_imap(): ASMTP_Fake_Imap {
    $GLOBALS['ASMTP_IMAP'] = new ASMTP_Fake_Imap();
    return $GLOBALS['ASMTP_IMAP'];
}

add_filter( 'presshub_ai_smtp_transport', static function ( $t, $config = [] ) { return new ASMTP_Fake_Transport(); }, 10, 2 );
add_filter( 'presshub_ai_approval_imap_client', static function () { return $GLOBALS['ASMTP_IMAP'] ?? asmtp_fake_imap(); } );
add_filter( 'presshub_ai_approval_mailbox_client', static function () { return $GLOBALS['ASMTP_IMAP'] ?? asmtp_fake_imap(); } );

$ALL_CAPS = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_CAPS'] = $ALL_CAPS;
$GLOBALS['CURRENT_USER_ID'] = 9;
$GLOBALS['CURRENT_USER_ROLES'] = [ 'editor' ];
$GLOBALS['MOCK_USERS'] = [
    9  => (object) [ 'ID' => 9, 'user_email' => 'approver@example.test', 'display_name' => 'Approval Editor', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'publish_posts' => true ] ],
    11 => (object) [ 'ID' => 11, 'user_email' => 'other@example.test', 'display_name' => 'Second Editor', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'publish_posts' => true ] ],
];
( new PressHub_AI_Settings() )->register_settings();
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Prompt_Versions::create_tables();
PressHub_AI_Token_Logger::create_table();
PressHub_AI_QA_Review_Store::create_table();
PressHub_AI_Audit_Logger::create_table();
PressHub_AI_Journalist_History::create_table();
PressHub_AI_Journalist_Approval::create_table();
if ( class_exists( 'PressHub_AI_Approval_Mail_Store' ) ) { PressHub_AI_Approval_Mail_Store::create_table(); }

$SMTP_KEYS = [
    'presshub_ai_approval_mailbox_smtp_host'       => [ 'default' => '' ],
    'presshub_ai_approval_mailbox_smtp_port'       => [ 'default' => 587 ],
    'presshub_ai_approval_mailbox_smtp_encryption' => [ 'default' => 'tls' ],
    'presshub_ai_approval_mailbox_sent_folder'     => [ 'default' => 'Sent' ],
];

// ---------------------------------------------------------------------
// 1. Settings, registry, Connections render and defaults.
// ---------------------------------------------------------------------
$all = PressHub_Settings_Registry::all();
foreach ( $SMTP_KEYS as $key => $meta ) {
    $e = $all[ $key ] ?? null;
    asmtp_check( "setting {$key} registered active/rendered in Connections", is_array( $e ) && 'active' === ( $e['status'] ?? '' ) && ! empty( $e['rendered'] ) && 'connections' === PressHub_Settings_Sections::section_of( $key ) && ( $e['default'] ?? null ) === $meta['default'] );
}
$conn_html = presshub_test_render_section( 'connections' );
asmtp_check( 'Connections renders the outgoing SMTP host/port/encryption and Sent folder fields', false !== strpos( $conn_html, 'name="presshub_ai_approval_mailbox_smtp_host"' ) && false !== strpos( $conn_html, 'name="presshub_ai_approval_mailbox_smtp_port"' ) && false !== strpos( $conn_html, 'name="presshub_ai_approval_mailbox_smtp_encryption"' ) && false !== strpos( $conn_html, 'name="presshub_ai_approval_mailbox_sent_folder"' ) );
asmtp_check( 'SMTP password is not stored separately; mailbox password secret field reused', ! isset( $all['presshub_ai_approval_mailbox_smtp_password'] ) && ! empty( $all['presshub_ai_approval_mailbox_password']['secret'] ) && false !== strpos( $conn_html, 'presshub_ai_approval_mailbox_password' ) );
asmtp_check( 'SMTP sanitizers clamp bad values', method_exists( 'PressHub_AI_Settings_Storage', 'sanitize_approval_mailbox_smtp_port' ) && 587 === PressHub_AI_Settings_Storage::sanitize_approval_mailbox_smtp_port( 'abc' ) && 65535 === PressHub_AI_Settings_Storage::sanitize_approval_mailbox_smtp_port( 99999 ) && 'tls' === PressHub_AI_Settings_Storage::sanitize_approval_mailbox_smtp_encryption( 'bad' ) && 'Sent' === PressHub_AI_Settings_Storage::sanitize_approval_mailbox_sent_folder( '' ) );

// ---------------------------------------------------------------------
// 2. SMTP client protocol (STARTTLS, AUTH, envelope, dot-stuffing).
// ---------------------------------------------------------------------
if ( class_exists( 'PressHub_AI_Smtp_Client' ) ) {
    $transport = new ASMTP_Fake_Transport();
    $client = new PressHub_AI_Smtp_Client( $transport );
    $res = $client->connect( 'smtp.example.test', 587, 'tls', 30, true );
    asmtp_check( 'SMTP client connects over STARTTLS', true === $res && $transport->tls );
    $res = $client->login( 'approvals@example.test', 's3cret' );
    asmtp_check( 'SMTP client authenticates as the approval mailbox', true === $res );
    $raw = "From: Site <approvals@example.test>\r\nTo: approver@example.test\r\nSubject: Test\r\n\r\nline one\r\n.dotted line\r\nend";
    $res = $client->send_message( 'approvals@example.test', [ 'approver@example.test' ], $raw );
    $client->disconnect();
    $all_writes = implode( "\n", $transport->writes );
    asmtp_check( 'SMTP client sends envelope from the mailbox address', true === $res && false !== strpos( $all_writes, 'MAIL FROM:<approvals@example.test>' ) && false !== strpos( $all_writes, 'RCPT TO:<approver@example.test>' ) );
    $all_writes = implode( '', $transport->writes );
    asmtp_check( 'SMTP DATA uses dot-stuffing and delivers the message', 1 === count( $transport->sent ) && false !== strpos( $all_writes, "\r\n..dotted line" ) && false !== strpos( $transport->sent[0], 'Subject: Test' ) );
    // Server rejection returns a WP_Error with the server message.
    ASMTP_Fake_Transport::$fail = 'rcpt';
    $t2 = new ASMTP_Fake_Transport();
    $c2 = new PressHub_AI_Smtp_Client( $t2 );
    $c2->connect( 'smtp.example.test', 587, 'tls', 30, true );
    $c2->login( 'approvals@example.test', 's3cret' );
    $bad = $c2->send_message( 'approvals@example.test', [ 'approver@example.test' ], $raw );
    $c2->disconnect();
    asmtp_check( 'SMTP recipient rejection returns WP_Error with server error text', is_wp_error( $bad ) && false !== strpos( $bad->get_error_message(), '554' ) );
    // Wrong credentials fail.
    ASMTP_Fake_Transport::$fail = '';
    $t3 = new ASMTP_Fake_Transport();
    $c3 = new PressHub_AI_Smtp_Client( $t3 );
    $c3->connect( 'smtp.example.test', 587, 'tls', 30, true );
    $bad_login = $c3->login( 'approvals@example.test', 'wrong' );
    $c3->disconnect();
    asmtp_check( 'SMTP bad credentials return WP_Error', is_wp_error( $bad_login ) );
    ASMTP_Fake_Transport::$instances = [];
    ASMTP_Fake_Transport::$last = null;
}

// ---------------------------------------------------------------------
// 2b. Real IMAP client APPEND protocol (Sent folder archival).
// ---------------------------------------------------------------------
if ( method_exists( 'PressHub_AI_Imap_Client', 'append' ) ) {
    $imap_transport = new ASMTP_Fake_Imap_Transport();
    $imap_client = new PressHub_AI_Imap_Client( $imap_transport );
    $imap_client->connect( 'imap.example.test', 993, 'ssl', 30, true );
    $append_raw = "From: approvals@example.test\r\nSubject: Test\r\n\r\nBody line\r\n";
    $append_res = $imap_client->append( 'Sent', $append_raw, [ '\\Seen' ] );
    $imap_client->disconnect();
    $append_writes = implode( '|', $imap_transport->writes );
    asmtp_check( 'IMAP client APPEND sends folder, \\Seen flag and the literal message', true === $append_res && false !== strpos( $append_writes, 'APPEND "Sent" (\\Seen) {' . strlen( $append_raw ) . '}' ) && ( $imap_transport->writes[1] ?? '' ) === $append_raw . "\r\n" );
}

// ---------------------------------------------------------------------
// 3. Approval send path, sent records, IMAP APPEND, no wp_mail fallback.
// ---------------------------------------------------------------------
$mailbox_options = [
    'presshub_ai_configured_providers' => [],
    'presshub_ai_research_approvers' => [ 9, 11 ],
    'presshub_ai_journalist_team_approval_wait_hours' => 24,
    'presshub_ai_research_round_max_loops' => 2,
    'presshub_ai_research_round_max_searches' => 2,
    'presshub_ai_approval_mailbox_enabled' => 1,
    'presshub_ai_approval_mailbox_host' => 'imap.approval.test',
    'presshub_ai_approval_mailbox_port' => 993,
    'presshub_ai_approval_mailbox_encryption' => 'ssl',
    'presshub_ai_approval_mailbox_verify_ssl' => 1,
    'presshub_ai_approval_mailbox_username' => 'approvals@example.test',
    'presshub_ai_approval_mailbox_password' => 's3cret',
    'presshub_ai_approval_mailbox_timeout' => 20,
    'presshub_ai_approval_mailbox_folder' => 'INBOX',
    'presshub_ai_approval_mailbox_processed_folder' => 'Processed',
    'presshub_ai_approval_mailbox_max_messages' => 20,
    'presshub_ai_approval_mailbox_smtp_host' => 'smtp.approval.test',
    'presshub_ai_approval_mailbox_smtp_port' => 587,
    'presshub_ai_approval_mailbox_smtp_encryption' => 'tls',
    'presshub_ai_approval_mailbox_sent_folder' => 'Sent',
    'presshub_ai_research_articles_enabled' => 1,
];
$GLOBALS['OPTIONS_STORE'] = $mailbox_options;
$GLOBALS['POSTS_STORE'] = [];
$GLOBALS['POST_META_STORE'] = [];
$GLOBALS['GET_POSTS_RESULT'] = [];
$GLOBALS['SENT_EMAILS'] = [];
$GLOBALS['ASMTP_WP_MAIL_CALLS'] = 0;
$GLOBALS['MOCK_WP_MAIL_CB'] = static function () { $GLOBALS['ASMTP_WP_MAIL_CALLS']++; return true; };
ASMTP_Fake_Transport::$fail = '';
asmtp_fake_imap();

$post_id = 5491;
$body = '<h2>Οι αλλαγές στους δρόμους</h2><p>' . str_repeat( 'Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με στόχο την ασφάλεια πεζών και ποδηλάτων. ', 20 ) . '</p><h2>Αντιδράσεις κατοίκων</h2><p>' . str_repeat( 'Τοπικοί φορείς ζητούν διαφάνεια και έγκαιρη πληροφόρηση ενώ οι έμποροι εκφράζουν ανησυχία για την κίνηση πελατών στο κέντρο. ', 20 ) . '</p><h2>Τι αλλάζει από τη Δευτέρα</h2><p>' . str_repeat( 'Τα έργα θα εκτελεστούν σε φάσεις και οι αρμόδιες υπηρεσίες θα ενημερώνουν καθημερινά το κοινό. ', 20 ) . '</p>';
$GLOBALS['POSTS_STORE'][ $post_id ] = [ 'ID' => $post_id, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Αλλαγές στους δρόμους της πόλης', 'post_content' => $body, 'post_excerpt' => 'Σύνοψη.' ];
$GLOBALS['POST_META_STORE'][ $post_id ] = [
    '_presshub_research_article_date' => '2026-12-20',
    '_presshub_research_article_topic_key' => 'roads',
    '_presshub_research_article_story_key' => 'roads',
    '_presshub_journalist_team_state' => 'draft',
    '_presshub_research_article_path' => 'team',
];
PressHub_AI_Journalist_History::record_version( [ 'post_id' => $post_id, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'title' => 'Αλλαγές στους δρόμους της πόλης', 'content' => $body, 'data' => [ 'summary' => 'Σύνοψη.' ] ] );
PressHub_AI_Journalist_History::record_qa_result( $post_id, [ 'verdict' => 'pass', 'passed' => true, 'checks' => [ 'editorial' => [ 'result' => 'pass', 'score' => 90 ] ], 'feedback' => 'Καλό.' ] );

$state = PressHub_AI_Journalist_Approval::start_approval( $post_id );
$fake_smtp = ASMTP_Fake_Transport::$last;
$all_sent = [];
foreach ( ASMTP_Fake_Transport::$instances as $inst ) { $all_sent = array_merge( $all_sent, $inst->sent ); }
asmtp_check( 'start_approval sends through SMTP and never wp_mail', is_array( $state ) && ! empty( $state['email_sent'] ) && 0 === $GLOBALS['ASMTP_WP_MAIL_CALLS'] && empty( $GLOBALS['SENT_EMAILS'] ) && $fake_smtp instanceof ASMTP_Fake_Transport && 2 === count( $all_sent ) );
$first_raw = $all_sent[0] ?? '';
$smtp_writes = '';
foreach ( ASMTP_Fake_Transport::$instances as $inst ) { $smtp_writes .= implode( '', $inst->writes ); }
asmtp_check( 'approval SMTP message has From and envelope = approval mailbox address', false !== strpos( $first_raw, 'From: ' ) && 1 === preg_match( '/^From: .*<approvals@example\.test>/m', $first_raw ) && false !== strpos( str_replace( [ "\r\n", "\n" ], '', $smtp_writes ), 'MAIL FROM:<approvals@example.test>' ) );
asmtp_check( 'approval SMTP message has valid To, Subject, Message-ID and Reply-To', 1 === preg_match( '/^To: approver@example\.test\r?$/m', $first_raw ) && false !== stripos( $first_raw, 'Subject: ' ) && 1 === preg_match( '/^Message-ID: <approval-5491-1-[a-f0-9]+@/mi', $first_raw ) && 1 === preg_match( '/^Reply-To: approvals@example\.test\r?$/mi', $first_raw ) );

$rows = class_exists( 'PressHub_AI_Approval_Mail_Store' ) ? PressHub_AI_Approval_Mail_Store::for_post( $post_id ) : [];
$approval_rows = array_values( array_filter( $rows, static function ( $r ) { return 'approval' === ( $r['kind'] ?? '' ) && 'sent' === ( $r['status'] ?? '' ); } ) );
$row = $approval_rows[0] ?? [];
asmtp_check( 'sent approval emails are stored linked to post/round/approver/Message-ID', 2 === count( $rows ) && count( $approval_rows ) === 2 && 'sent' === ( $row['direction'] ?? '' ) && 5491 === (int) ( $row['post_id'] ?? 0 ) && 1 === (int) ( $row['round'] ?? 0 ) && in_array( (int) ( $row['approver_id'] ?? 0 ), [ 9, 11 ], true ) && false !== strpos( (string) ( $row['message_id'] ?? '' ), '@' ) && 'approvals@example.test' === ( $row['from_email'] ?? '' ) );
asmtp_check( 'sent record keeps the full subject/body for later reading', false !== strpos( (string) ( $row['subject'] ?? '' ), 'Approval needed' ) && false !== strpos( (string) ( $row['body'] ?? '' ), 'presshub_approval=' ) );

$imap_fake = $GLOBALS['ASMTP_IMAP'];
asmtp_check( 'sent message is appended to the mailbox Sent folder over IMAP', 2 === count( $imap_fake->appends ) && 'Sent' === $imap_fake->appends[0]['folder'] && false !== strpos( $imap_fake->appends[0]['raw'], 'Message-ID:' ) && false !== strpos( implode( ',', $imap_fake->calls ), 'append:Sent' ) );
// #555: namespaced Sent folder (INBOX.Sent) is resolved before CREATE; APPEND uses it.
$ns_imap = new ASMTP_Fake_Imap();
$ns_imap->prefix = 'INBOX.';
$ns_imap->folders = [ 'INBOX', 'INBOX.Sent', 'INBOX.Processed' ];
$saved_imap = $GLOBALS['ASMTP_IMAP'];
$GLOBALS['ASMTP_IMAP'] = $ns_imap;
$ns_send = PressHub_AI_Approval_Mailer::send( [ 'to' => 'approver@example.test', 'subject' => 'Namespace test', 'body' => '<p>Test</p>', 'post_id' => 5499, 'round' => 1, 'approver_id' => 9, 'kind' => 'approval' ] );
$GLOBALS['ASMTP_IMAP'] = $saved_imap;
$ns_rows = PressHub_AI_Approval_Mail_Store::for_post( 5499 );
$ns_created = array_values( array_filter( $ns_imap->calls, static function ( $c ) { return 0 === strpos( (string) $c, 'create:' ); } ) );
asmtp_check( 'namespaced Sent folder (INBOX.Sent) is matched without CREATE and used for APPEND', true === $ns_send && 1 === count( $ns_imap->appends ) && 'INBOX.Sent' === $ns_imap->appends[0]['folder'] && empty( $ns_created ) && 'archived:INBOX.Sent' === ( $ns_rows[0]['imap_status'] ?? '' ) );
// Suffix match for Sent when the configured prefix is empty but INBOX.Sent exists.
$ns_imap2 = new ASMTP_Fake_Imap();
$ns_imap2->folders = [ 'INBOX', 'INBOX.Sent', 'INBOX.Processed' ];
$GLOBALS['ASMTP_IMAP'] = $ns_imap2;
$ns_send2 = PressHub_AI_Approval_Mailer::send( [ 'to' => 'approver@example.test', 'subject' => 'Namespace suffix test', 'body' => '<p>Test</p>', 'post_id' => 5498, 'round' => 1, 'approver_id' => 9, 'kind' => 'approval' ] );
$GLOBALS['ASMTP_IMAP'] = $saved_imap;
$ns_created2 = array_values( array_filter( $ns_imap2->calls, static function ( $c ) { return 0 === strpos( (string) $c, 'create:' ); } ) );
asmtp_check( 'prefixed Sent folder suffix (INBOX.Sent) is matched without CREATE when NAMESPACE prefix is empty', true === $ns_send2 && 1 === count( $ns_imap2->appends ) && 'INBOX.Sent' === $ns_imap2->appends[0]['folder'] && empty( $ns_created2 ) );

// Resend goes over SMTP and is recorded with kind resend.
$GLOBALS['ASMTP_WP_MAIL_CALLS'] = 0;
$resend = PressHub_AI_Journalist_Approval::resend_approval( $post_id, 9 );
$rows_after_resend = class_exists( 'PressHub_AI_Approval_Mail_Store' ) ? PressHub_AI_Approval_Mail_Store::for_post( $post_id ) : [];
$resend_rows = array_values( array_filter( $rows_after_resend, static function ( $r ) { return 'resend' === ( $r['kind'] ?? '' ); } ) );
asmtp_check( 'resend approval goes out over SMTP and is stored as a resend record', ! is_wp_error( $resend ) && 0 === $GLOBALS['ASMTP_WP_MAIL_CALLS'] && count( $resend_rows ) === 2 && 2 === (int) ( $resend_rows[0]['round'] ?? 0 ) );

// Approval round report goes over SMTP and is recorded.
$GLOBALS['ASMTP_WP_MAIL_CALLS'] = 0;
$report_sent = PressHub_AI_Journalist_Approval::send_comment_report_email( $post_id, [ [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Fix <b>this</b>', 'kind' => 'comment', 'status' => 'not_done', 'reason' => 'held', 'searches_tried' => [], 'sources_used' => [] ] ], 'held', 'note' );
$report_rows = array_values( array_filter( class_exists( 'PressHub_AI_Approval_Mail_Store' ) ? PressHub_AI_Approval_Mail_Store::for_post( $post_id ) : [], static function ( $r ) { return 'report' === ( $r['kind'] ?? '' ); } ) );
asmtp_check( 'report email goes over SMTP and stores records for every approver', ! empty( $report_sent ) && 0 === $GLOBALS['ASMTP_WP_MAIL_CALLS'] && 2 === count( $report_rows ) && false !== strpos( (string) ( $report_rows[0]['body'] ?? '' ), 'Fix' ) );

// Approval box shows the stored sent mail to editors.
$box = PressHub_AI_Journalist_Approval::render_box( (object) $GLOBALS['POSTS_STORE'][ $post_id ] );
asmtp_check( 'approval box lists the recorded approval emails for editors', false !== strpos( $box, 'Approval emails on record' ) && false !== strpos( $box, 'Message-ID' ) && false !== strpos( $box, 'approvals@example.test' ) && false !== strpos( $box, 'Approval needed' ) );

// Partial failure: one approver fails, one succeeds -> not silently green.
$partial_post = 5493;
$GLOBALS['POSTS_STORE'][ $partial_post ] = $GLOBALS['POSTS_STORE'][ $post_id ];
$GLOBALS['POSTS_STORE'][ $partial_post ]['ID'] = $partial_post;
$GLOBALS['POST_META_STORE'][ $partial_post ] = $GLOBALS['POST_META_STORE'][ $post_id ];
$GLOBALS['POST_META_STORE'][ $partial_post ]['_presshub_journalist_team_state'] = 'draft';
PressHub_AI_Journalist_History::record_version( [ 'post_id' => $partial_post, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'title' => 'Αλλαγές στους δρόμους της πόλης', 'content' => $body, 'data' => [ 'summary' => 'Σύνοψη.' ] ] );
PressHub_AI_Journalist_History::record_qa_result( $partial_post, [ 'verdict' => 'pass', 'passed' => true, 'checks' => [ 'editorial' => [ 'result' => 'pass', 'score' => 90 ] ], 'feedback' => 'Καλό.' ] );
ASMTP_Fake_Transport::$fail_rcpt = 'other@example.test';
$partial_state = PressHub_AI_Journalist_Approval::start_approval( $partial_post );
ASMTP_Fake_Transport::$fail_rcpt = '';
$partial_rows = class_exists( 'PressHub_AI_Approval_Mail_Store' ) ? PressHub_AI_Approval_Mail_Store::for_post( $partial_post ) : [];
$partial_sent = count( array_filter( $partial_rows, static function ( $r ) { return 'sent' === ( $r['status'] ?? '' ); } ) );
$partial_failed = count( array_filter( $partial_rows, static function ( $r ) { return 'failed' === ( $r['status'] ?? '' ); } ) );
asmtp_check( 'partial SMTP failure keeps the round failed with the error and records sent + failed rows', is_array( $partial_state ) && empty( $partial_state['email_sent'] ) && false !== strpos( (string) ( $partial_state['email_error'] ?? '' ), '554' ) && 1 === $partial_sent && 1 === $partial_failed && false !== strpos( PressHub_AI_Journalist_Approval::render_box( (object) $GLOBALS['POSTS_STORE'][ $partial_post ] ), 'Approval email not sent' ) );

// ---------------------------------------------------------------------
// 4. Failure path: SMTP error -> email_sent=false, error, ERROR log, box, no wp_mail.
// ---------------------------------------------------------------------
$fail_post = 5492;
$GLOBALS['POSTS_STORE'][ $fail_post ] = $GLOBALS['POSTS_STORE'][ $post_id ];
$GLOBALS['POSTS_STORE'][ $fail_post ]['ID'] = $fail_post;
$GLOBALS['POST_META_STORE'][ $fail_post ] = $GLOBALS['POST_META_STORE'][ $post_id ];
$GLOBALS['POST_META_STORE'][ $fail_post ]['_presshub_journalist_team_state'] = 'draft';
PressHub_AI_Journalist_History::record_version( [ 'post_id' => $fail_post, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'title' => 'Αλλαγές στους δρόμους της πόλης', 'content' => $body, 'data' => [ 'summary' => 'Σύνοψη.' ] ] );
PressHub_AI_Journalist_History::record_qa_result( $fail_post, [ 'verdict' => 'pass', 'passed' => true, 'checks' => [ 'editorial' => [ 'result' => 'pass', 'score' => 90 ] ], 'feedback' => 'Καλό.' ] );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9 ];
$GLOBALS['ASMTP_WP_MAIL_CALLS'] = 0;
$GLOBALS['SENT_EMAILS'] = [];
ASMTP_Fake_Transport::$fail = 'data';
$GLOBALS['OPTIONS_STORE']['presshub_ai_log_level'] = 'DEBUG';
$GLOBALS['PRESSHUB_LOG_ENTRIES'] = [];
$failed_state = PressHub_AI_Journalist_Approval::start_approval( $fail_post );
$failed_rows = array_values( array_filter( class_exists( 'PressHub_AI_Approval_Mail_Store' ) ? PressHub_AI_Approval_Mail_Store::for_post( $fail_post ) : [], static function ( $r ) { return 'failed' === ( $r['status'] ?? '' ); } ) );
$logs = (string) PressHub_AI_Logger::get_recent_logs();
$fail_box = PressHub_AI_Journalist_Approval::render_box( (object) $GLOBALS['POSTS_STORE'][ $fail_post ] );
asmtp_check( 'SMTP failure sets email_sent=false with the server error, no wp_mail fallback', is_array( $failed_state ) && empty( $failed_state['email_sent'] ) && false !== strpos( (string) ( $failed_state['email_error'] ?? '' ), '554' ) && 0 === $GLOBALS['ASMTP_WP_MAIL_CALLS'] && empty( $GLOBALS['SENT_EMAILS'] ) );
asmtp_check( 'SMTP failure is logged as ERROR and shown on the approval box', false !== strpos( $logs, '[ERROR]' ) && false !== strpos( $logs, '554' ) && false !== strpos( $fail_box, 'Approval email not sent' ) && false !== strpos( $fail_box, '554' ) );
asmtp_check( 'failed SMTP send is recorded with error and no Sent-folder archive', 1 === count( $failed_rows ) && false !== strpos( (string) ( $failed_rows[0]['error'] ?? '' ), '554' ) && '' === (string) ( $failed_rows[0]['imap_status'] ?? '' ) );

// ---------------------------------------------------------------------
// 5. Setup Check flags missing/failing outgoing config; test records status.
// ---------------------------------------------------------------------
ASMTP_Fake_Transport::$fail = '';
$GLOBALS['OPTIONS_STORE']['presshub_ai_approval_mailbox_smtp_host'] = '';
$problem_texts = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
asmtp_check( 'Setup Check flags missing outgoing SMTP config when research is enabled', false !== stripos( $problem_texts, 'Approval emails' ) && false !== stripos( $problem_texts, 'SMTP' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_approval_mailbox_smtp_host'] = 'smtp.approval.test';
$GLOBALS['OPTIONS_STORE']['presshub_ai_approval_mailbox_smtp_port'] = 587;
$GLOBALS['OPTIONS_STORE']['presshub_ai_approval_mailbox_smtp_encryption'] = 'tls';
$out_test = class_exists( 'PressHub_AI_Approval_Mailer' ) ? PressHub_AI_Approval_Mailer::test_connection() : [ 'success' => false, 'message' => '' ];
asmtp_check( 'outgoing mailer test connection succeeds with the scripted server', ! empty( $out_test['success'] ) && false !== strpos( (string) ( $out_test['message'] ?? '' ), 'SMTP' ) );
ASMTP_Fake_Transport::$fail = 'connect';
$out_fail = class_exists( 'PressHub_AI_Approval_Mailer' ) ? PressHub_AI_Approval_Mailer::test_connection() : [ 'success' => false, 'message' => '' ];
asmtp_check( 'outgoing mailer test connection reports connection failure', empty( $out_fail['success'] ) && false !== strpos( (string) ( $out_fail['message'] ?? '' ), 'Connection refused' ) );
ASMTP_Fake_Transport::$fail = '';
// Connections Test button runs both checks and records the combined result.
$_POST = [ 'nonce' => 'valid_nonce' ];
$_REQUEST = $_POST;
$GLOBALS['NONCE_VALID'] = true;
$GLOBALS['JSON_RESPONSES'] = [];
asmtp_fake_imap();
try { ( new PressHub_AI_Ajax_Handlers() )->test_approval_mailbox(); } catch ( Throwable $t ) {}
$ajax_resp = end( $GLOBALS['JSON_RESPONSES'] );
$status_rec = PressHub_Connection_Status::get( 'approval_mailbox' );
asmtp_check( 'Connections Test button tests incoming + outgoing and records approval_mailbox status', is_array( $status_rec ) && true === ( $status_rec['ok'] ?? null ) && is_array( $ajax_resp ) && ! empty( $ajax_resp['success'] ) );
ASMTP_Fake_Transport::$fail = 'connect';
$GLOBALS['JSON_RESPONSES'] = [];
try { ( new PressHub_AI_Ajax_Handlers() )->test_approval_mailbox(); } catch ( Throwable $t ) {}
$status_rec2 = PressHub_Connection_Status::get( 'approval_mailbox' );
asmtp_check( 'Connections Test button records a failed outgoing check', is_array( $status_rec2 ) && false === ( $status_rec2['ok'] ?? null ) && false !== strpos( (string) ( $status_rec2['text'] ?? '' ), 'Connection refused' ) );
$failed_problems = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
asmtp_check( 'Setup Check flags the failed cached connection test', false !== stripos( $failed_problems, 'Approval mailbox' ) && false !== stripos( $failed_problems, 'Not working' ) );

// ---------------------------------------------------------------------
// 6. Uninstall drops the new store and settings.
// ---------------------------------------------------------------------
$uninstall = file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
asmtp_check( 'uninstall drops presshub_approval_mail table and SMTP settings', false !== strpos( $uninstall, 'presshub_approval_mail' ) && false !== strpos( $uninstall, 'presshub_ai_approval_mailbox_smtp_host' ) && false !== strpos( $uninstall, 'presshub_ai_approval_mailbox_sent_folder' ) );

if ( $failures > 0 ) {
    echo "ApprovalMailSmtpTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ApprovalMailSmtpTest: ALL {$checks} CHECKS PASSED\nOK\n";
