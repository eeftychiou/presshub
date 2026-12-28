<?php
/**
 * #549 slice 2: received approval mailbox replies are kept on record, linked
 * to post/round/approver, and the full exchange is shown to editors.
 * Red-first acceptance test.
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

$failures = 0;
$checks   = 0;
function amr_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) { $failures++; echo "  FAIL: {$label}\n"; }
}

class AMR_Fake_Imap_Client {
    public $messages = [];
    public $folders = [ 'INBOX' => [] ];
    public $moved = [];
    public $calls = [];
    public $next_uid = 500;
    public function connect( $host, $port, $enc, $timeout, $verify ) { $this->calls[] = 'connect'; return true; }
    public function login( $user, $pass ) { $this->calls[] = 'login'; return true; }
    public function select( $folder ) { $this->calls[] = 'select:' . $folder; return [ 'exists' => count( $this->folders[ $folder ] ?? [] ) ]; }
    public function search_uids( $criteria ) { $this->calls[] = 'search'; return array_keys( $this->folders['INBOX'] ); }
    public function fetch_meta( $uids ) { return []; }
    public function fetch_raw( $uid ) { return $this->folders['INBOX'][ $uid ] ?? new WP_Error( 'imap_fetch_empty', 'missing' ); }
    public function move( $uid, $folder ) { $this->moved[] = [ $uid, $folder ]; if ( isset( $this->folders['INBOX'][ $uid ] ) ) { $this->folders[ $folder ][ $uid ] = $this->folders['INBOX'][ $uid ]; unset( $this->folders['INBOX'][ $uid ] ); } return true; }
    public function add_flags( $uid, $flags ) { return true; }
    public function list_folders() { return array_keys( $this->folders ); }
    public function create_folder( $name ) { $this->folders[ $name ] = []; return true; }
    public function get_delimiter() { return '.'; }
    public function get_personal_namespace_prefix() { return ''; }
    public function append( $folder, $raw, $flags = [] ) { return true; }
    public function disconnect() { $this->calls[] = 'disconnect'; }
    public function add( string $raw ): int { $uid = $this->next_uid++; $this->folders['INBOX'][ $uid ] = $raw; return $uid; }
}

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID'] = 9;
$GLOBALS['CURRENT_USER_ROLES'] = [ 'editor' ];
$GLOBALS['MOCK_USERS'] = [
    9 => (object) [ 'ID' => 9, 'user_email' => 'approver@example.test', 'display_name' => 'Approval Editor', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'publish_posts' => true ] ],
];
( new PressHub_AI_Settings() )->register_settings();
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Prompt_Versions::create_tables();
PressHub_AI_Token_Logger::create_table();
PressHub_AI_QA_Review_Store::create_table();
PressHub_AI_Audit_Logger::create_table();
PressHub_AI_Journalist_History::create_table();
PressHub_AI_Journalist_Approval::create_table();
PressHub_AI_Approval_Mail_Store::create_table();

$GLOBALS['OPTIONS_STORE'] = array_merge( presshub_test_mail_options(), [
    'presshub_ai_configured_providers' => [],
    'presshub_ai_research_approvers' => [ 9 ],
    'presshub_ai_journalist_team_approval_wait_hours' => 24,
    'presshub_ai_research_round_max_loops' => 2,
    'presshub_ai_research_round_max_searches' => 2,
    'presshub_ai_research_articles_stagger_min' => 0,
    'presshub_ai_research_articles_enabled' => 1,
    'presshub_ai_qa_editor_email' => 'qa-editor@example.test',
    'admin_email' => 'site-admin@example.test',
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
] );
$GLOBALS['POSTS_STORE'] = [];
$GLOBALS['POST_META_STORE'] = [];
$GLOBALS['GET_POSTS_RESULT'] = [];
$GLOBALS['SENT_EMAILS'] = [];
$GLOBALS['SCHEDULED_EVENTS'] = [];

$mailbox_cfg = [
    'enabled' => true, 'host' => 'imap.approval.test', 'port' => 993, 'encryption' => 'ssl', 'verify_ssl' => true,
    'username' => 'approvals@example.test', 'password' => 's3cret', 'timeout' => 20,
    'folder' => 'INBOX', 'processed_folder' => 'Processed', 'max_messages' => 20,
];

$make_post = static function ( int $id ): int {
    $body = '<h2>Οι αλλαγές στους δρόμους</h2><p>' . str_repeat( 'Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης. ', 20 ) . '</p><h2>Αντιδράσεις κατοίκων</h2><p>' . str_repeat( 'Τοπικοί φορείς ζητούν διαφάνεια και έγκαιρη πληροφόρηση. ', 20 ) . '</p><h2>Τι αλλάζει</h2><p>' . str_repeat( 'Τα έργα θα εκτελεστούν σε φάσεις και οι υπηρεσίες θα ενημερώνουν καθημερινά το κοινό. ', 20 ) . '</p>';
    $GLOBALS['POSTS_STORE'][ $id ] = [ 'ID' => $id, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Αλλαγές στους δρόμους της πόλης', 'post_content' => $body, 'post_excerpt' => 'Σύνοψη.' ];
    $GLOBALS['POST_META_STORE'][ $id ] = [
        '_presshub_research_article_date' => '2026-12-20',
        '_presshub_research_article_topic_key' => 'roads',
        '_presshub_research_article_story_key' => 'roads',
        '_presshub_journalist_team_state' => 'draft',
        '_presshub_research_article_path' => 'team',
    ];
    PressHub_AI_Journalist_History::record_version( [ 'post_id' => $id, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'title' => 'Αλλαγές στους δρόμους της πόλης', 'content' => $body, 'data' => [ 'summary' => 'Σύνοψη.' ] ] );
    PressHub_AI_Journalist_History::record_qa_result( $id, [ 'verdict' => 'pass', 'passed' => true, 'checks' => [ 'editorial' => [ 'result' => 'pass', 'score' => 90 ] ], 'feedback' => 'Καλό.' ] );
    return $id;
};
$latest_mail = static function (): array {
    foreach ( array_reverse( $GLOBALS['SENT_EMAILS'] ) as $mail ) {
        if ( preg_match( '/Reply code:\s*([A-Z0-9]{12})\b/', (string) ( $mail['message'] ?? '' ), $m ) ) {
            $mid = '';
            foreach ( (array) ( $mail['headers'] ?? [] ) as $h ) {
                if ( 0 === stripos( (string) $h, 'Message-ID:' ) ) { $mid = trim( preg_replace( '/^Message-ID:\s*/i', '', (string) $h ), " \t<>" ); }
            }
            return [ 'code' => $m[1], 'message_id' => $mid, 'subject' => (string) ( $mail['subject'] ?? '' ) ];
        }
    }
    return [ 'code' => '', 'message_id' => '', 'subject' => '' ];
};
$reply_raw = static function ( array $o ): string {
    $from = $o['from'] ?? 'approver@example.test';
    $to   = $o['to'] ?? 'approvals@example.test';
    $headers = [
        'From: ' . $from,
        'To: ' . $to,
        'Subject: ' . ( $o['subject'] ?? 'Re: approval' ),
        'Date: ' . gmdate( 'D, d M Y H:i:s +0000' ),
        'Message-ID: <reply-' . uniqid() . '@example.test>',
        'In-Reply-To: <' . ( $o['in_reply_to'] ?? 'none@example.test' ) . '>',
        'Authentication-Results: mx.example; spf=pass; dkim=pass; dmarc=pass',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
    ];
    if ( empty( $o['no_reply_to'] ) ) {
        $headers[] = 'Reply-To: ' . ( $o['reply_to'] ?? $from );
    }
    return implode( "\r\n", $headers ) . "\r\n\r\n" . ( $o['body'] ?? 'APPROVE' );
};

// ---------------------------------------------------------------------
// 1. Accepted approval reply is stored linked to post/round/approver and
//    the sent+received exchange is shown to editors in the approval box.
// ---------------------------------------------------------------------
$p1 = $make_post( 5491 );
PressHub_AI_Journalist_Approval::start_approval( $p1 );
$mail1 = $latest_mail();
$right_raw = $reply_raw( [ 'no_reply_to' => true, 'body' => "APPROVE\n\nReply code: " . $mail1['code'] . "\nApproved from email.", 'in_reply_to' => $mail1['message_id'], 'subject' => 'Re: Approval needed [reply-code: ' . $mail1['code'] . ']' ] );
$client1 = new AMR_Fake_Imap_Client();
$uid1 = $client1->add( $right_raw );
$poll1 = ( new PressHub_AI_Approval_Mailbox( $client1, $mailbox_cfg ) )->poll();
$rows1 = PressHub_AI_Approval_Mail_Store::for_post( $p1 );
$received1 = array_values( array_filter( $rows1, static function ( $r ) { return 'received' === ( $r['direction'] ?? '' ); } ) );
$rec1 = $received1[0] ?? [];
amr_check( 'accepted reply: poll accepted it and stored a received record', '' !== $mail1['code'] && 1 === (int) ( $poll1['accepted'] ?? 0 ) && 1 === count( $received1 ) && 'received' === ( $rec1['status'] ?? '' ) && 'reply' === ( $rec1['kind'] ?? '' ) );
amr_check( 'received record is linked to post, round, approver and the reply Message-ID/from/to/subject', 5491 === (int) ( $rec1['post_id'] ?? 0 ) && 1 === (int) ( $rec1['round'] ?? 0 ) && 9 === (int) ( $rec1['approver_id'] ?? 0 ) && false !== strpos( (string) ( $rec1['message_id'] ?? '' ), 'reply-' ) && 'approver@example.test' === ( $rec1['from_email'] ?? '' ) && 'approvals@example.test' === ( $rec1['to_email'] ?? '' ) && false !== strpos( (string) ( $rec1['subject'] ?? '' ), '[reply-code:' ) );
amr_check( 'received record keeps the full reply body and action/thread headers', false !== strpos( (string) ( $rec1['body'] ?? '' ), 'APPROVE' ) && false !== strpos( (string) ( $rec1['body'] ?? '' ), 'Approved from email.' ) && false !== strpos( (string) ( $rec1['body'] ?? '' ), 'Reply code: ' . $mail1['code'] ) && 'approve' === ( $rec1['headers']['action'] ?? '' ) && 'accepted' === ( $rec1['headers']['result'] ?? '' ) && $mail1['message_id'] === ( $rec1['headers']['in_reply_to'] ?? '' ) );
amr_check( 'received reply is still moved to Processed and the article published', 'publish' === ( $GLOBALS['POSTS_STORE'][ $p1 ]['post_status'] ?? '' ) && ! empty( $client1->moved ) && 0 === strcasecmp( 'Processed', (string) $client1->moved[0][1] ) );
$box1 = PressHub_AI_Journalist_Approval::render_box( (object) $GLOBALS['POSTS_STORE'][ $p1 ] );
amr_check( 'approval box shows the sent approval email and the received reply as one exchange', false !== strpos( $box1, 'Approval emails on record' ) && false !== strpos( $box1, 'Sent · Approval email' ) && false !== strpos( $box1, 'Received · Approval reply' ) && false !== strpos( $box1, 'approver@example.test' ) && false !== strpos( $box1, 'Approved from email.' ) && false !== strpos( $box1, (string) $rec1['message_id'] ) );

// ---------------------------------------------------------------------
// 2. Rejected approval reply is also kept on record with its reason and link.
// ---------------------------------------------------------------------
$p2 = $make_post( 5492 );
PressHub_AI_Journalist_Approval::start_approval( $p2 );
$mail2 = $latest_mail();
$bad_raw = $reply_raw( [ 'from' => 'stranger@example.test', 'reply_to' => 'stranger@example.test', 'body' => "APPROVE\n\nReply code: " . $mail2['code'] . "\nWrong sender reply.", 'in_reply_to' => $mail2['message_id'], 'subject' => 'Re: Approval needed' ] );
$client2 = new AMR_Fake_Imap_Client();
$client2->add( $bad_raw );
$poll2 = ( new PressHub_AI_Approval_Mailbox( $client2, $mailbox_cfg ) )->poll();
$rows2 = PressHub_AI_Approval_Mail_Store::for_post( $p2 );
$received2 = array_values( array_filter( $rows2, static function ( $r ) { return 'received' === ( $r['direction'] ?? '' ); } ) );
$rec2 = $received2[0] ?? [];
amr_check( 'rejected reply is stored with sender mismatch reason linked to post/round/approver and body', 1 === (int) ( $poll2['rejected'] ?? 0 ) && 1 === count( $received2 ) && 'received' === ( $rec2['status'] ?? '' ) && 'sender_mismatch' === ( $rec2['error'] ?? '' ) && 5492 === (int) ( $rec2['post_id'] ?? 0 ) && 1 === (int) ( $rec2['round'] ?? 0 ) && 9 === (int) ( $rec2['approver_id'] ?? 0 ) && 'stranger@example.test' === ( $rec2['from_email'] ?? '' ) && false !== strpos( (string) ( $rec2['body'] ?? '' ), 'Wrong sender reply.' ) && 'publish' !== ( $GLOBALS['POSTS_STORE'][ $p2 ]['post_status'] ?? '' ) );
$box2 = PressHub_AI_Journalist_Approval::render_box( (object) $GLOBALS['POSTS_STORE'][ $p2 ] );
amr_check( 'approval box shows the rejected received reply with its reason', false !== strpos( $box2, 'Received · Approval reply' ) && false !== strpos( $box2, 'sender_mismatch' ) && false !== strpos( $box2, 'Wrong sender reply.' ) );

// ---------------------------------------------------------------------
// 3. Unmatched / malformed mailbox mail is also stored, not only moved.
// ---------------------------------------------------------------------
$client3 = new AMR_Fake_Imap_Client();
$client3->add( $reply_raw( [ 'from' => 'stranger@example.test', 'reply_to' => 'stranger@example.test', 'subject' => 'Just a note', 'body' => 'hello without any code', 'in_reply_to' => 'other@example.test' ] ) );
$poll3 = ( new PressHub_AI_Approval_Mailbox( $client3, $mailbox_cfg ) )->poll();
global $wpdb;
$all_received = [];
foreach ( (array) ( $wpdb->tables[ PressHub_AI_Approval_Mail_Store::table() ] ?? [] ) as $row ) {
    if ( 'received' === ( $row['direction'] ?? '' ) ) { $all_received[] = $row; }
}
$unmatched = [];
foreach ( $all_received as $row ) {
    if ( 0 === (int) ( $row['post_id'] ?? -1 ) && false !== strpos( (string) ( $row['body'] ?? '' ), 'hello without any code' ) ) { $unmatched[] = $row; }
}
$un = $unmatched[0] ?? [];
amr_check( 'unmatched received mail is stored with reason, body and moved to Processed', 1 === (int) ( $poll3['rejected'] ?? 0 ) && 1 === count( $unmatched ) && 'received' === ( $un['status'] ?? '' ) && 'reply_code_missing' === ( $un['error'] ?? '' ) && 'stranger@example.test' === ( $un['from_email'] ?? '' ) && false !== strpos( (string) ( $un['body'] ?? '' ), 'hello without any code' ) && ! empty( $client3->moved ) );

// Question-like mail without a valid code is still stored (as a question reply, rejected).
$client3b = new AMR_Fake_Imap_Client();
$client3b->add( $reply_raw( [ 'from' => 'stranger@example.test', 'reply_to' => 'stranger@example.test', 'subject' => 'Question on research article: Roads', 'body' => 'ANSWER: yes but no code', 'in_reply_to' => 'other@example.test' ] ) );
$poll3b = ( new PressHub_AI_Approval_Mailbox( $client3b, $mailbox_cfg ) )->poll();
global $wpdb;
$question_rows = [];
foreach ( (array) ( $wpdb->tables[ PressHub_AI_Approval_Mail_Store::table() ] ?? [] ) as $row ) {
    if ( 'received' === ( $row['direction'] ?? '' ) && 'question_reply' === ( $row['kind'] ?? '' ) ) { $question_rows[] = $row; }
}
$qrec = $question_rows[0] ?? [];
amr_check( 'question-like received mail is stored as question_reply with reason and body', 1 === (int) ( $poll3b['rejected'] ?? 0 ) && 1 === count( $question_rows ) && 'received' === ( $qrec['status'] ?? '' ) && 'reply_code_missing' === ( $qrec['error'] ?? '' ) && false !== strpos( (string) ( $qrec['body'] ?? '' ), 'ANSWER: yes but no code' ) );
$kind_label = new ReflectionMethod( 'PressHub_AI_Approval_Mail_Store', 'kind_label' );
$kind_label->setAccessible( true );
amr_check( 'viewer labels question replies and unmatched received mail', 'Question reply' === $kind_label->invoke( null, 'question_reply' ) && 'Unmatched mail' === $kind_label->invoke( null, 'unmatched' ) && 'Approval reply' === $kind_label->invoke( null, 'reply' ) );

// ---------------------------------------------------------------------
// 4. The existing sent-record protection still holds in the same table.
// ---------------------------------------------------------------------
$sent1 = array_values( array_filter( $rows1, static function ( $r ) { return 'sent' === ( $r['direction'] ?? '' ) && 'approval' === ( $r['kind'] ?? '' ); } ) );
amr_check( 'sent records remain in the same store beside received records', 1 === count( $sent1 ) && 'sent' === ( $sent1[0]['status'] ?? '' ) && (int) $sent1[0]['post_id'] === 5491 );

// ---------------------------------------------------------------------
// 5. Editor capability: the viewer is only rendered for the approval viewer.
// ---------------------------------------------------------------------
$GLOBALS['CURRENT_USER_CAPS'] = [];
$GLOBALS['CURRENT_USER_ROLES'] = [];
$box_hidden = PressHub_AI_Journalist_Approval::render_box( (object) $GLOBALS['POSTS_STORE'][ $p1 ] );
amr_check( 'viewer is not rendered without the Daily Briefing permission', '' === $box_hidden );

if ( $failures > 0 ) {
    echo "ApprovalMailReceivedTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ApprovalMailReceivedTest: ALL {$checks} CHECKS PASSED\nOK\n";
