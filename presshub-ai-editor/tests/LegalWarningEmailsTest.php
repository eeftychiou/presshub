<?php
/**
 * #546: warning email to all editors on a failed legal check or held research article.
 *
 * Acceptance tests written before the implementation (red first at ba5e4f8).
 *  1. Legal warning settings help explains all editors and the shared address.
 *  2. A legal failure in the publish gate (Alert or Hold, including Option A
 *     missing-reply hold) emails every active Editor/Administrator account plus
 *     the optional shared Editor Notification Email, always on (even with
 *     "Notify Editor on Failures" off), one separate plain-text email each.
 *  3. No addresses leak: each email has one recipient, no other addresses in
 *     headers/body/logs/audit; invalid/inactive/subscriber users get nothing.
 *  4. Dedup per post + content version + legal event; fallback to admin email;
 *     no recipient logs a warning and audits no_recipient.
 *  5. Other QA failure emails (editorial/SEO/error) keep their single-address
 *     behaviour and the "Notify Editor on Failures" switch.
 *  6. A required Legal Reviewer stop during research drafting warns all editors
 *     (and still sends the existing Research approver alert); a fact-check stop
 *     does not.
 */

if ( ! function_exists( 'delete_post_meta' ) ) {
    function delete_post_meta( $post_id, $key, $value = '' ) {
        unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] );
        return true;
    }
}
if ( ! function_exists( 'wp_set_post_tags' ) ) {
    function wp_set_post_tags( $post_id, $tags = '', $append = false ) { return []; }
}
if ( ! function_exists( 'get_users' ) ) {
    function get_users( $args = [] ) {
        $out = [];
        foreach ( (array) ( $GLOBALS['MOCK_USERS'] ?? [] ) as $u ) {
            if ( ! empty( $u->ID ) ) { $out[] = $u; }
        }
        return $out;
    }
}
if ( ! function_exists( 'user_can' ) ) {
    function user_can( $user_id, $cap ) {
        $u = $GLOBALS['MOCK_USERS'][ (int) $user_id ] ?? null;
        if ( ! $u ) { return false; }
        return ! empty( $u->allcaps[ $cap ] ) || in_array( $cap, (array) ( $u->caps ?? [] ), true );
    }
}
if ( ! function_exists( 'add_meta_box' ) ) { function add_meta_box( $id, $title, $callback, $screen = null, $context = 'advanced', $priority = 'default' ) { return true; } }
if ( ! function_exists( 'set_url_scheme' ) ) {
    function set_url_scheme( $url, $scheme = null ) {
        if ( 'https' === $scheme ) { return preg_replace( '#^http://#i', 'https://', (string) $url ); }
        return (string) $url;
    }
}
require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );

$log_file = sys_get_temp_dir() . '/presshub-lwe-test-' . uniqid() . '.log';
$GLOBALS['log_file'] = $log_file;
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
PressHub_AI_Logger::set_log_file_path( $log_file );
require_once __DIR__ . '/settings-sections-helper.php';

$checks   = 0;
$failures = 0;
function lwe_check( string $label, bool $ok ): void {
    global $checks, $failures;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();

function lwe_gemini_ok( string $text ): array {
    return [
        'response' => [ 'code' => 200 ],
        'body'     => wp_json_encode( [
            'candidates'    => [ [ 'content' => [ 'parts' => [ [ 'text' => $text ] ] ], 'finishReason' => 'STOP' ] ],
            'usageMetadata' => [ 'promptTokenCount' => 200, 'candidatesTokenCount' => 80 ],
        ] ),
    ];
}

function lwe_users(): array {
    return [
        1 => (object) [ 'ID' => 1, 'user_email' => 'editor1@example.test', 'display_name' => 'Editor One', 'roles' => [ 'editor' ], 'allcaps' => [ 'edit_posts' => true, 'edit_others_posts' => true, 'PressHub_briefing' => true ] ],
        2 => (object) [ 'ID' => 2, 'user_email' => 'admin@example.test', 'display_name' => 'Site Admin', 'roles' => [ 'administrator' ], 'allcaps' => [ 'manage_options' => true, 'edit_others_posts' => true ] ],
        3 => (object) [ 'ID' => 3, 'user_email' => 'subscriber@example.test', 'display_name' => 'Subscriber', 'roles' => [ 'subscriber' ], 'allcaps' => [] ],
        4 => (object) [ 'ID' => 4, 'user_email' => 'inactive@example.test', 'display_name' => 'Inactive Editor', 'roles' => [ 'editor' ], 'user_status' => 1, 'allcaps' => [ 'edit_others_posts' => true ] ],
        5 => (object) [ 'ID' => 5, 'user_email' => '', 'display_name' => 'No Email Editor', 'roles' => [ 'editor' ], 'allcaps' => [ 'edit_others_posts' => true ] ],
        6 => (object) [ 'ID' => 6, 'user_email' => 'Editor1@Example.test', 'display_name' => 'Dup Editor', 'roles' => [ 'editor' ], 'allcaps' => [ 'edit_others_posts' => true ] ],
    ];
}

function lwe_options(): array {
    return [
        'blogname'                             => 'PressHub Test',
        'admin_email'                          => 'site-admin@example.test',
        'presshub_ai_qa_legal_action'          => 'alert',
        'presshub_ai_qa_legal_fail_risk'       => 'high',
        'presshub_ai_seo_review_enabled'       => 0,
        'presshub_ai_configured_providers'     => [ [ 'id' => 'gemini-main', 'type' => 'gemini', 'name' => 'Gemini', 'enabled' => true, 'api_key' => 'AIzaSyTESTKEY0000000000000000000000001', 'default_model' => 'gemini-2.5-pro', 'available_models' => [ 'gemini-2.5-pro' ] ] ],
        'presshub_ai_research_orchestrator_provider' => 'gemini-main',
        'presshub_ai_research_orchestrator_model'    => 'gemini-2.5-pro',
        'presshub_ai_research_writer_provider'       => 'gemini-main',
        'presshub_ai_research_writer_model'          => 'gemini-2.5-pro',
        'presshub_ai_research_approvers'             => [],
    ];
}

$GLOBALS['LWE_MAILS'] = [];
function lwe_reset( array $over = [] ): void {
    global $wpdb;
    $GLOBALS['OPTIONS_STORE'] = array_merge( lwe_options(), $over );
    $GLOBALS['MOCK_USERS'] = lwe_users();
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['SENT_EMAILS'] = [];
    $GLOBALS['LWE_MAILS'] = [];
    $GLOBALS['MOCK_WP_MAIL_CB'] = function ( $to, $subject, $message, $headers ) {
        $GLOBALS['LWE_MAILS'][] = [ 'to' => $to, 'subject' => (string) $subject, 'message' => (string) $message, 'headers' => $headers ];
        return true;
    };
    $GLOBALS['CAPTURE_FILTER'] = null;
    $wpdb->tables = [];
    $wpdb->auto_increments = [];
    PressHub_AI_Audit_Logger::create_table();
    PressHub_AI_QA_Review_Store::create_table();
    PressHub_AI_Token_Logger::create_table();
    PressHub_AI_Generation_Recorder::create_table();
    PressHub_AI_Journalist_Questions::create_table();
    $GLOBALS['wpdb']->tables['wp_presshub_research_orchestrator_results'] = [];
    delete_option( PressHub_AI_Research_Orchestrator::DAY_COST_OPTION );
    delete_option( PressHub_AI_Research_Orchestrator::NOTICES_OPTION );
    if ( ! empty( $GLOBALS['log_file'] ) && file_exists( $GLOBALS['log_file'] ) ) { @unlink( $GLOBALS['log_file'] ); }
}

function lwe_make_post( int $id, string $title, string $status = 'publish', array $meta = [] ): void {
    $GLOBALS['POSTS_STORE'][ $id ] = [
        'ID'           => $id,
        'post_title'   => $title,
        'post_content' => '<p>Article body marker SOURCE_BODY_LEAK_GUARD for post ' . $id . '.</p>',
        'post_excerpt' => '',
        'post_type'    => 'post',
        'post_status'  => $status,
        'post_author'  => 0,
    ];
    $GLOBALS['POST_META_STORE'][ $id ] = $meta;
}

function lwe_gate( string $verdict, array $legal_over = [], array $gate_over = [] ): array {
    return array_merge( [
        'verdict'      => $verdict,
        'context'      => 'post',
        'content_hash' => 'hash-' . md5( json_encode( $legal_over ) . $verdict . json_encode( $gate_over ) ),
        'score'        => 90,
        'feedback'     => 'ok',
        'libel_risk'   => 'High',
        'legal_concerns' => 'A named person is accused without attribution.',
        'error'        => null,
        'checks'       => [
            'editorial' => [ 'result' => 'pass', 'score' => 90, 'threshold' => 80, 'feedback' => 'ok' ],
            'legal'     => array_merge( [
                'result'                => 'fail',
                'action'                => 'alert',
                'risk'                  => 'High',
                'fail_risk'             => 'high',
                'concerns'              => 'A named person is accused without attribution.',
                'issues'                => [
                    [ 'type' => 'defamation', 'quote' => 'Accused sentence QUOTE_MARKER.', 'severity' => 'High', 'fix' => 'Remove the accusation FIX_MARKER.' ],
                ],
                'has_allegation'        => false,
                'right_of_reply_status' => 'not_applicable',
                'right_of_reply_hold'   => false,
            ], $legal_over ),
            'seo' => [ 'result' => 'skip' ],
        ],
        'has_allegation'        => false,
        'right_of_reply_status' => 'not_applicable',
    ], $gate_over );
}

function lwe_audit_events(): array {
    global $wpdb;
    $rows = $wpdb->tables[ PressHub_AI_Audit_Logger::get_table_name() ] ?? [];
    return array_map( static function ( $r ) { return (string) ( $r['event_type'] ?? '' ); }, (array) $rows );
}

function lwe_single( $to ): bool {
    return is_string( $to ) && '' !== trim( $to ) && false === strpos( $to, ',' );
}

// ---------------------------------------------------------------------
// 1. Settings help text says all editors (and the shared address).
// ---------------------------------------------------------------------
lwe_reset();
$all = PressHub_Settings_Registry::all();
$legal_help = (string) ( $all['presshub_ai_qa_legal_action']['help'] ?? '' );
$notify_help = (string) ( $all['presshub_ai_qa_notify_editor']['help'] ?? '' );
$email_help = (string) ( $all['presshub_ai_qa_editor_email']['help'] ?? '' );
lwe_check( 'legal action help says Alert and Hold warn all editors', false !== stripos( $legal_help, 'all editors' ) && false !== stripos( $legal_help, 'Alert' ) && false !== stripos( $legal_help, 'Hold' ) );
lwe_check( 'notify editor help says legal warnings always go to all editors', false !== stripos( $notify_help, 'all editors' ) && false !== stripos( $notify_help, 'legal' ) );
lwe_check( 'editor email help says it is an extra shared address also receiving the legal warning', false !== stripos( $email_help, 'shared' ) && false !== stripos( $email_help, 'legal' ) );

// ---------------------------------------------------------------------
// 2. Gate legal Alert emails all active editors + admin, always on.
// ---------------------------------------------------------------------
lwe_reset( [ 'presshub_ai_qa_notify_editor' => 0 ] );
lwe_make_post( 5461, 'Legal Alert Article' );
PressHub_AI_Publish_Gate::notify( 5461, lwe_gate( 'alert' ) );
$to_list = array_map( static function ( $m ) { return $m['to']; }, $GLOBALS['LWE_MAILS'] );
sort( $to_list );
lwe_check( 'legal alert ignores Notify Editor off and emails every active editor and admin once', [ 'admin@example.test', 'editor1@example.test' ] === $to_list );
lwe_check( 'each editor gets a separate single-recipient email', count( $GLOBALS['LWE_MAILS'] ) === 2 && lwe_single( $GLOBALS['LWE_MAILS'][0]['to'] ) && lwe_single( $GLOBALS['LWE_MAILS'][1]['to'] ) );
$m0 = $GLOBALS['LWE_MAILS'][0] ?? [ 'to' => '', 'subject' => '', 'message' => '', 'headers' => [] ];
lwe_check( 'legal alert subject names it as a legal warning and the article title', false !== stripos( (string) $m0['subject'], 'Legal warning' ) && false !== strpos( (string) $m0['subject'], 'Legal Alert Article' ) );
$body0 = $m0['message'];
lwe_check( 'legal warning body carries the findings: risk, concerns, quote and fix', false !== strpos( $body0, 'High' ) && false !== strpos( $body0, 'A named person is accused without attribution.' ) && false !== strpos( $body0, 'QUOTE_MARKER' ) && false !== strpos( $body0, 'FIX_MARKER' ) );
lwe_check( 'legal warning body says review/correct or unpublish, links edit and QA reviews', false !== stripos( $body0, 'unpublish' ) && false !== strpos( $body0, 'post.php?post=5461&action=edit' ) && false !== strpos( $body0, 'presshub-ai-qa-reviews' ) );
lwe_check( 'legal warning body does not leak other addresses or source text/secrets/tokens', false === strpos( $body0, 'admin@example.test' ) && false === strpos( $body0, 'SOURCE_BODY_LEAK_GUARD' ) && false === stripos( $body0, 'approval' ) );
$headers0 = is_array( $m0['headers'] ?? [] ) ? implode( ' ', $m0['headers'] ) : (string) ( $m0['headers'] ?? '' );
lwe_check( 'no CC/BCC headers on the warning email', false === stripos( $headers0, 'bcc' ) && false === stripos( $headers0, 'cc:' ) );
$log_txt = file_exists( $log_file ) ? (string) file_get_contents( $log_file ) : '';
lwe_check( 'logs and audit never record an email address', false === strpos( $log_txt, '@example.test' ) && false === strpos( implode( ' ', lwe_audit_events() ), '@' ) );
lwe_check( 'audit records the legal warning sent event', in_array( 'legal_warning_emailed', lwe_audit_events(), true ) );

// Optional shared Editor Notification Email joins the list, deduped.
lwe_reset( [ 'presshub_ai_qa_editor_email' => 'newsroom@example.test' ] );
lwe_make_post( 5462, 'Shared Address Article' );
PressHub_AI_Publish_Gate::notify( 5462, lwe_gate( 'alert' ) );
$to_shared = array_map( static function ( $m ) { return $m['to']; }, $GLOBALS['LWE_MAILS'] );
sort( $to_shared );
lwe_check( 'shared Editor Notification Email also receives the legal warning', [ 'admin@example.test', 'editor1@example.test', 'newsroom@example.test' ] === $to_shared );
lwe_reset( [ 'presshub_ai_qa_editor_email' => 'editor1@example.test' ] );
lwe_make_post( 5463, 'Duplicate Shared Article' );
PressHub_AI_Publish_Gate::notify( 5463, lwe_gate( 'alert' ) );
$to_dup = array_map( static function ( $m ) { return $m['to']; }, $GLOBALS['LWE_MAILS'] );
$dup_sorted = $to_dup;
sort( $dup_sorted );
lwe_check( 'shared address duplicate is exactly editor1 and admin', [ 'admin@example.test', 'editor1@example.test' ] === $dup_sorted );

// ---------------------------------------------------------------------
// 3. Legal Hold and Option A missing-reply hold also warn all editors.
// ---------------------------------------------------------------------
lwe_reset();
lwe_make_post( 5464, 'Legal Hold Article' );
$hold_gate = lwe_gate( 'hold', [ 'action' => 'hold' ], [ 'legal_concerns' => 'Custom legal concern.' ] );
$hold_gate['checks']['legal']['action'] = 'hold';
PressHub_AI_Publish_Gate::notify( 5464, $hold_gate );
lwe_check( 'legal Hold emails all editors (two separate messages)', 2 === count( $GLOBALS['LWE_MAILS'] ) && [ 'admin@example.test', 'editor1@example.test' ] === ( static function ( $m ) { $a = array_map( static function ( $x ) { return $x['to']; }, $m ); sort( $a ); return $a; } )( $GLOBALS['LWE_MAILS'] ) );
$hold_mail = $GLOBALS['LWE_MAILS'][0] ?? [ 'subject' => '', 'message' => '' ];
lwe_check( 'legal hold subject says Legal hold and names the title', false !== stripos( (string) $hold_mail['subject'], 'Legal hold' ) && false !== strpos( (string) $hold_mail['subject'], 'Legal Hold Article' ) );
lwe_check( 'legal hold body says Pending Review and links Held by QA', false !== stripos( $hold_mail['message'], 'Pending Review' ) && false !== strpos( $hold_mail['message'], 'presshub-ai-qa-held' ) );

lwe_reset();
lwe_make_post( 5465, 'Missing Reply Article', 'pending', [ '_presshub_research_article_date' => '2026-12-26' ] );
$ror_gate = lwe_gate( 'hold', [
    'action'                => 'hold',
    'has_allegation'        => true,
    'right_of_reply_status' => 'missing',
    'right_of_reply_hold'   => true,
], [ 'has_allegation' => true, 'right_of_reply_status' => 'missing' ] );
PressHub_AI_Publish_Gate::notify( 5465, $ror_gate );
lwe_check( 'Option A missing-reply hold emails all editors', 2 === count( $GLOBALS['LWE_MAILS'] ) && [ 'admin@example.test', 'editor1@example.test' ] === ( static function ( $m ) { $a = array_map( static function ( $x ) { return $x['to']; }, $m ); sort( $a ); return $a; } )( $GLOBALS['LWE_MAILS'] ) );
$ror_mail = $GLOBALS['LWE_MAILS'][0] ?? [ 'subject' => '', 'message' => '' ];
lwe_check( 'missing-reply body says it accuses a named person', false !== stripos( (string) $ror_mail['message'], 'names' ) || false !== stripos( (string) $ror_mail['message'], 'accus' ) );
lwe_check( 'missing-reply body says no reply and no note one was sought', false !== stripos( (string) $ror_mail['message'], 'no reply' ) && false !== stripos( (string) $ror_mail['message'], 'sought' ) );
lwe_check( 'missing-reply body states right of reply is missing', false !== stripos( (string) $ror_mail['message'], 'Right of reply' ) && false !== stripos( (string) $ror_mail['message'], 'Missing' ) );

// ---------------------------------------------------------------------
// 4. Dedup per post + version + event; new version/event sends again.
// ---------------------------------------------------------------------
lwe_reset();
lwe_make_post( 5466, 'Dedup Article' );
$dedup_gate = lwe_gate( 'alert' );
PressHub_AI_Publish_Gate::notify( 5466, $dedup_gate );
PressHub_AI_Publish_Gate::notify( 5466, $dedup_gate );
lwe_check( 'same version and legal event warns once per editor', 2 === count( $GLOBALS['LWE_MAILS'] ) );
$new_version = $dedup_gate;
$new_version['content_hash'] = 'new-version-hash';
PressHub_AI_Publish_Gate::notify( 5466, $new_version );
lwe_check( 'a new content version warns again', 4 === count( $GLOBALS['LWE_MAILS'] ) );
$new_event = $new_version;
$new_event['verdict'] = 'hold';
$new_event['checks']['legal']['action'] = 'hold';
PressHub_AI_Publish_Gate::notify( 5466, $new_event );
lwe_check( 'a different legal event on the same version warns again', 6 === count( $GLOBALS['LWE_MAILS'] ) );

// ---------------------------------------------------------------------
// 5. No editor accounts: fallback admin email, then no_recipient warning/audit.
// ---------------------------------------------------------------------
lwe_reset( [ 'admin_email' => 'fallback-admin@example.test' ] );
$GLOBALS['MOCK_USERS'] = [ 3 => lwe_users()[3] ];
lwe_make_post( 5467, 'Fallback Article' );
PressHub_AI_Publish_Gate::notify( 5467, lwe_gate( 'alert' ) );
lwe_check( 'with no editor accounts the site admin email still receives the warning', 1 === count( $GLOBALS['LWE_MAILS'] ) && 'fallback-admin@example.test' === $GLOBALS['LWE_MAILS'][0]['to'] );

lwe_reset( [ 'admin_email' => '' ] );
$GLOBALS['MOCK_USERS'] = [ 3 => lwe_users()[3] ];
lwe_make_post( 5468, 'No Recipient Article' );
$no_rec = PressHub_AI_Publish_Gate::notify( 5468, lwe_gate( 'alert' ) );
$no_log = file_exists( $log_file ) ? (string) file_get_contents( $log_file ) : '';
lwe_check( 'no valid address sends nothing and returns false', 0 === count( $GLOBALS['LWE_MAILS'] ) && false === $no_rec );
lwe_check( 'no valid address logs a warning and audits no_recipient', false !== stripos( $no_log, 'no' ) && in_array( 'legal_warning_no_recipient', lwe_audit_events(), true ) );

// ---------------------------------------------------------------------
// 6. Other QA failures unchanged (single address; Notify Editor switch).
// ---------------------------------------------------------------------
lwe_reset( [ 'presshub_ai_qa_editor_email' => 'qa-only@example.test' ] );
lwe_make_post( 5469, 'Editorial Fail Article', 'pending' );
$ed_gate = lwe_gate( 'hold', [ 'result' => 'pass', 'action' => 'alert', 'issues' => [] ], [ 'legal_concerns' => 'None identified' ] );
$ed_gate['checks']['editorial'] = [ 'result' => 'fail', 'score' => 40, 'threshold' => 80, 'feedback' => 'Weak draft.' ];
PressHub_AI_Publish_Gate::notify( 5469, $ed_gate );
lwe_check( 'non-legal QA failure still goes to the single Editor Notification Email', 1 === count( $GLOBALS['LWE_MAILS'] ) && 'qa-only@example.test' === $GLOBALS['LWE_MAILS'][0]['to'] && false !== stripos( $GLOBALS['LWE_MAILS'][0]['subject'], 'held by the QA gate' ) );

lwe_reset( [ 'presshub_ai_qa_editor_email' => 'qa-only@example.test', 'presshub_ai_qa_notify_editor' => 0 ] );
lwe_make_post( 5470, 'Editorial Fail Notify Off', 'pending' );
PressHub_AI_Publish_Gate::notify( 5470, $ed_gate );
lwe_check( 'Notify Editor off still silences other QA failure emails', 0 === count( $GLOBALS['LWE_MAILS'] ) );

// ---------------------------------------------------------------------
// 7. Research drafting legal stop warns all editors; approver alert unchanged;
//    fact-check stop does not trigger a legal warning.
// ---------------------------------------------------------------------
$req = PressHub_AI_Journalist_Research_Profile::sample_work_request();
$p = 'Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με φάσεις έργων και καθημερινή ενημέρωση. ';
$draft_body = '<p>' . str_repeat( $p, 12 ) . '</p>'
    . '<h2>Νέες κυκλοφοριακές ρυθμίσεις</h2><p>' . str_repeat( $p, 12 ) . ' <a href="https://news.example.cy/road-changes">Πρώτη</a></p>'
    . '<h2>Αντιδράσεις κατοίκων</h2><p>' . str_repeat( $p, 12 ) . ' <a href="https://news.example.cy/city-response">Δεύτερη</a></p>';
$draft_json = wp_json_encode( [
    'headline'   => 'Αλλαγές στους δρόμους της Λευκωσίας',
    'summary'    => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης από τη Δευτέρα.',
    'body'       => $draft_body,
    'source_ids' => [ 's1', 's2' ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$fc_ok = wp_json_encode( [ 'summary' => 'Verified.', 'ledger' => [ [ 'claim' => 'Roads', 'source_id' => 's1', 'status' => 'passed', 'blocking' => false, 'note' => 'ok' ] ] ] );
$lr_missing = wp_json_encode( [ 'risk' => 'medium', 'has_allegation' => true, 'right_of_reply_status' => 'missing', 'summary' => 'Missing reply summary marker.', 'recommend_human_review' => false, 'findings' => [ [ 'passage' => 'PASSAGE_MARKER', 'reason' => 'No reply from accused.', 'blocking' => true, 'recommendation' => 'Seek reply.' ] ] ] );

lwe_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 1 ];
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider'] = 'gemini-main';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model'] = 'gemini-2.5-pro';
$GLOBALS['POSTS_STORE'][5471] = [ 'ID' => 5471, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Research Stop Article', 'post_content' => '' ];
$GLOBALS['POST_META_STORE'][5471] = [];
$GLOBALS['LWE_QUEUE'] = [ $draft_json, $fc_ok, $lr_missing ];
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) {
    $next = array_shift( $GLOBALS['LWE_QUEUE'] );
    return lwe_gemini_ok( (string) $next );
};
$GLOBALS['LWE_MAILS'] = [];
$run = PressHub_AI_Research_Orchestrator::run(
    [ 'post_id' => 5471, 'date' => '2026-12-27', 'round' => 1, 'topic_key' => 'lwe-ror', 'goal' => 'Test missing reply legal stop', 'request' => $req ],
    [ 'decide' => static function () { return [ 'decision' => 'ready', 'reason' => 'Draft ready' ]; } ]
);
lwe_check( 'orchestrator still stops with needs_editors for missing reply', is_array( $run ) && 'needs_editors' === ( $run['status'] ?? '' ) && 'review_blocking_findings' === ( $run['reason_code'] ?? '' ) );
$lw_mails = [];
$ap_mails = [];
foreach ( $GLOBALS['LWE_MAILS'] as $m ) {
    if ( is_array( $m['to'] ) || false !== stripos( $m['subject'], 'stopped' ) ) { $ap_mails[] = $m; }
    elseif ( false !== stripos( $m['subject'], 'Legal' ) ) { $lw_mails[] = $m; }
}
$lw_to = array_map( static function ( $m ) { return $m['to']; }, $lw_mails );
sort( $lw_to );
lwe_check( 'research legal stop emails every active editor and admin a legal hold', [ 'admin@example.test', 'editor1@example.test' ] === $lw_to );
lwe_check( 'research legal stop email is legal hold and names the title', count( $lw_mails ) > 0 && false !== stripos( (string) $lw_mails[0]['subject'], 'Legal hold' ) && false !== strpos( (string) $lw_mails[0]['subject'], 'Research Stop Article' ) );
lwe_check( 'research legal stop email says what legal found: risk, summary, allegation, missing reply, passage/reason', count( $lw_mails ) > 0 && false !== stripos( (string) $lw_mails[0]['message'], 'Missing reply summary marker.' ) && false !== stripos( (string) $lw_mails[0]['message'], 'allegation' ) && false !== stripos( (string) $lw_mails[0]['message'], 'missing' ) && false !== strpos( (string) $lw_mails[0]['message'], 'No reply from accused.' ) );
lwe_check( 'research legal stop email says stopped for editors and never includes source text', count( $lw_mails ) > 0 && false !== stripos( (string) $lw_mails[0]['message'], 'stopp' ) && false === strpos( (string) $lw_mails[0]['message'], 'SOURCE_BODY_LEAK_GUARD' ) );
lwe_check( 'existing Research approver stop email still goes out', 1 === count( $ap_mails ) );

// Repeated escalation on the same post/version does not resend the legal warning.
$GLOBALS['LWE_MAILS'] = [];
$GLOBALS['LWE_QUEUE'] = [ $draft_json, $fc_ok, $lr_missing ];
$run2 = PressHub_AI_Research_Orchestrator::run(
    [ 'post_id' => 5471, 'date' => '2026-12-27', 'round' => 1, 'topic_key' => 'lwe-ror', 'goal' => 'Test missing reply legal stop', 'request' => $req ],
    [ 'decide' => static function () { return [ 'decision' => 'ready', 'reason' => 'Draft ready' ]; } ]
);
$lw_again = array_values( array_filter( $GLOBALS['LWE_MAILS'], static function ( $m ) { return false !== stripos( $m['subject'], 'Legal hold' ); } ) );
lwe_check( 'same post and draft version does not resend the legal warning on a retry', 0 === count( $lw_again ) );

// Fact-checker blocking does not trigger the legal warning.
lwe_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 1 ];
$fc_block = wp_json_encode( [ 'summary' => 'Blocked.', 'ledger' => [ [ 'claim' => 'X', 'source_id' => 's1', 'status' => 'unsupported', 'blocking' => true, 'note' => 'Not in source.' ] ] ] );
$GLOBALS['POSTS_STORE'][5472] = [ 'ID' => 5472, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Fact Block Article', 'post_content' => '' ];
$GLOBALS['POST_META_STORE'][5472] = [];
$GLOBALS['LWE_QUEUE'] = [ $draft_json, $fc_block, $lr_missing ];
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) {
    $next = array_shift( $GLOBALS['LWE_QUEUE'] );
    return lwe_gemini_ok( (string) $next );
};
$GLOBALS['LWE_MAILS'] = [];
$run_fc = PressHub_AI_Research_Orchestrator::run(
    [ 'post_id' => 5472, 'date' => '2026-12-27', 'round' => 1, 'topic_key' => 'lwe-fc', 'goal' => 'Test fact block no legal warning', 'request' => $req ],
    [ 'decide' => static function () { return [ 'decision' => 'ready', 'reason' => 'Draft ready' ]; } ]
);
$fc_lw = array_values( array_filter( $GLOBALS['LWE_MAILS'], static function ( $m ) { return false !== stripos( $m['subject'], 'Legal' ); } ) );
lwe_check( 'fact-check stop does not send a legal warning to editors', 'needs_editors' === ( $run_fc['status'] ?? '' ) && 0 === count( $fc_lw ) );

// A legal stop from blocking findings (no allegation/missing reply) still warns all editors.
lwe_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider'] = 'gemini-main';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model'] = 'gemini-2.5-pro';
$lr_blocking = wp_json_encode( [ 'risk' => 'high', 'has_allegation' => false, 'right_of_reply_status' => 'not_applicable', 'summary' => 'Blocking legal issue summary.', 'recommend_human_review' => false, 'findings' => [ [ 'passage' => 'BLOCK_PASSAGE', 'reason' => 'Blocked legal reason.', 'blocking' => true, 'recommendation' => 'Remove the passage.' ] ] ] );
$GLOBALS['POSTS_STORE'][5473] = [ 'ID' => 5473, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Legal Blocking Article', 'post_content' => '' ];
$GLOBALS['POST_META_STORE'][5473] = [];
$GLOBALS['LWE_QUEUE'] = [ $draft_json, $fc_ok, $lr_blocking ];
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) {
    $next = array_shift( $GLOBALS['LWE_QUEUE'] );
    return lwe_gemini_ok( (string) $next );
};
$GLOBALS['LWE_MAILS'] = [];
$run_lb = PressHub_AI_Research_Orchestrator::run(
    [ 'post_id' => 5473, 'date' => '2026-12-27', 'round' => 1, 'topic_key' => 'lwe-lb', 'goal' => 'Test blocking legal stop warning', 'request' => $req ],
    [ 'decide' => static function () { return [ 'decision' => 'ready', 'reason' => 'Draft ready' ]; } ]
);
$lb_mails = array_values( array_filter( $GLOBALS['LWE_MAILS'], static function ( $m ) { return false !== stripos( $m['subject'], 'Legal' ); } ) );
$lb_to = array_map( static function ( $m ) { return $m['to']; }, $lb_mails );
sort( $lb_to );
lwe_check( 'blocking legal findings during drafting warn every editor', 'needs_editors' === ( $run_lb['status'] ?? '' ) && [ 'admin@example.test', 'editor1@example.test' ] === $lb_to );
lwe_check( 'blocking legal stop body carries the passage, reason and recommendation', count( $lb_mails ) > 0 && false !== strpos( (string) $lb_mails[0]['message'], 'BLOCK_PASSAGE' ) && false !== strpos( (string) $lb_mails[0]['message'], 'Blocked legal reason.' ) && false !== strpos( (string) $lb_mails[0]['message'], 'Remove the passage.' ) );

// All sends failing: no dedup mark, audit failure, retry sends.
lwe_reset();
lwe_make_post( 5474, 'Failed Send Article' );
$GLOBALS['LWE_FAIL_SENDS'] = true;
$GLOBALS['LWE_ATTEMPTS'] = 0;
$GLOBALS['MOCK_WP_MAIL_CB'] = static function () {
    $GLOBALS['LWE_ATTEMPTS']++;
    return empty( $GLOBALS['LWE_FAIL_SENDS'] );
};
$fail_res = PressHub_AI_Publish_Gate::notify( 5474, lwe_gate( 'alert' ) );
lwe_check( 'when every send fails the warning returns false and tries each recipient', false === $fail_res && 2 === $GLOBALS['LWE_ATTEMPTS'] );
lwe_check( 'failed sends are audited and not marked as sent', in_array( 'legal_warning_emailed_failed', lwe_audit_events(), true ) && empty( get_post_meta( 5474, '_presshub_ai_legal_warning_sent', true ) ) );
$GLOBALS['LWE_FAIL_SENDS'] = false;
$GLOBALS['MOCK_WP_MAIL_CB'] = static function ( $to, $subject, $message, $headers ) {
    $GLOBALS['LWE_MAILS'][] = [ 'to' => $to, 'subject' => (string) $subject, 'message' => (string) $message, 'headers' => $headers ];
    return true;
};
$retry_res = PressHub_AI_Publish_Gate::notify( 5474, lwe_gate( 'alert' ) );
lwe_check( 'a retry after failed sends warns every editor', true === $retry_res && 2 === count( $GLOBALS['LWE_MAILS'] ) );

echo "LegalWarningEmailsTest: " . ( $failures > 0 ? "FAIL ({$failures} of {$checks} checks failed)" : "OK ({$checks} checks)" ) . "\n";
exit( $failures > 0 ? 1 : 0 );
