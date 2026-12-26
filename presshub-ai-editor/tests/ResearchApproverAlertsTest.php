<?php
/**
 * #520: Email research approvers when code checks stop an article or a day's
 * research run ends as failed.
 */

if ( ! function_exists( 'get_users' ) ) {
    function get_users( $args = [] ) {
        $out = [];
        foreach ( (array) ( $GLOBALS['MOCK_USERS'] ?? [] ) as $u ) {
            if ( ! empty( $u->ID ) ) {
                $out[] = $u;
            }
        }
        return $out;
    }
}
if ( ! function_exists( 'user_can' ) ) {
    function user_can( $user_id, $cap ) {
        $u = $GLOBALS['MOCK_USERS'][ (int) $user_id ] ?? null;
        if ( ! $u ) {
            return false;
        }
        return ! empty( $u->allcaps[ $cap ] ) || in_array( $cap, (array) ( $u->caps ?? [] ), true );
    }
}

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';

if ( ! function_exists( 'plugin_dir_path' ) ) {
    function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
}
if ( ! function_exists( 'plugin_dir_url' ) ) {
    function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; }
}
if ( ! function_exists( 'register_deactivation_hook' ) ) {
    function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; }
}
if ( ! function_exists( 'register_rest_route' ) ) {
    function register_rest_route( $ns, $route, $args ) { return true; }
}

defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$checks   = 0;
$failures = 0;
function raa_check( string $label, bool $ok ): void {
    global $checks, $failures;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$tmp_dir = sys_get_temp_dir() . '/presshub-raa-test-' . uniqid();
if ( ! is_dir( $tmp_dir ) ) {
    mkdir( $tmp_dir, 0777, true );
}
$log_file = $tmp_dir . '/app.log';
PressHub_AI_Logger::set_log_file_path( $log_file );
update_option( 'presshub_ai_log_level', 'INFO' );

$reset = static function ( array $approvers = [ 1, 3 ] ) use ( $log_file ): void {
    $GLOBALS['OPTIONS_STORE']         = [
        'blogname'                       => 'PressHub Cy',
        'admin_email'                    => 'admin@example.test',
        'presshub_ai_log_level'          => 'INFO',
        'presshub_ai_research_approvers' => $approvers,
        'presshub_ai_research_articles_enabled' => 1,
    ];
    $GLOBALS['SENT_EMAILS']           = [];
    $GLOBALS['MOCK_WP_MAIL_CB']       = null;
    $GLOBALS['POSTS_STORE']           = [];
    $GLOBALS['POST_META_STORE']       = [];
    $GLOBALS['MOCK_USERS']            = [
        1 => (object) [
            'ID'         => 1,
            'user_email' => 'approver1@example.test',
            'allcaps'    => [ PressHub_Capabilities::briefing() => true, 'edit_posts' => true, 'edit_others_posts' => true ],
        ],
        2 => (object) [
            'ID'         => 2,
            'user_email' => '',
            'allcaps'    => [ PressHub_Capabilities::briefing() => true ],
        ],
        3 => (object) [
            'ID'         => 3,
            'user_email' => 'approver3@example.test',
            'allcaps'    => [ PressHub_Capabilities::briefing() => true, 'edit_posts' => true, 'edit_others_posts' => true ],
        ],
    ];
    global $wpdb;
    $wpdb->tables          = [];
    $wpdb->auto_increments = [];
    PressHub_AI_Audit_Logger::create_table();
    PressHub_AI_Journalist_Questions::create_table();
    if ( file_exists( $log_file ) ) {
        unlink( $log_file );
    }
};

// ---------------------------------------------------------------------
// 1. Class existence & approver recipient resolution.
// ---------------------------------------------------------------------
raa_check( 'notifications class exists', class_exists( 'PressHub_AI_Research_Notifications' ) );
if ( ! class_exists( 'PressHub_AI_Research_Notifications' ) ) {
    echo "ResearchApproverAlertsTest: {$checks} checks, {$failures} failed (notifications class missing).\n";
    exit( 1 );
}

$reset( [ 1, 3 ] );
$recips = PressHub_AI_Research_Notifications::approver_recipients();
raa_check( 'resolves both configured approvers', [ 1 => 'approver1@example.test', 3 => 'approver3@example.test' ] === $recips );

// ---------------------------------------------------------------------
// 2. Article stopped by code checks (question opened): 1 email to all
//    approvers with title, failed checks/reasons, admin draft link, INFO log
//    and audit; no secrets/prompts/source text; retries do not duplicate.
// ---------------------------------------------------------------------
$reset( [ 1, 3 ] );
$post_id = 3310;
$GLOBALS['POSTS_STORE'][ $post_id ] = [
    'ID'           => $post_id,
    'post_type'    => 'post',
    'post_status'  => 'pending',
    'post_title'   => 'Κυπριακό: Ενέργεια και διαπραγματεύσεις',
    'post_content' => 'SOURCE_BODY_LEAK_GUARD',
];
$q = PressHub_AI_Journalist_Questions::ask( [
    'post_id'    => $post_id,
    'date'       => '2026-12-26',
    'topic_key'  => 'kypriako-energeia',
    'work_key'   => '2026-12-26:kypriako-energeia',
    'question'   => 'Draft stopped by code checks.',
    'reason'     => 'code_checks_failed',
    'blocking'   => false,
    'skip_email' => true,
] );
$qid = is_array( $q ) ? (int) ( $q['id'] ?? 0 ) : 0;
raa_check( 'question opened with skip_email did not send yet', 0 === count( $GLOBALS['SENT_EMAILS'] ) && $qid > 0 );

$sent1 = PressHub_AI_Research_Notifications::notify_article_stopped( [
    'post_id'     => $post_id,
    'date'        => '2026-12-26',
    'title'       => 'Κυπριακό: Ενέργεια και διαπραγματεύσεις',
    'question_id' => $qid,
    'round'       => 2,
    'attempt'     => 1,
    'code'        => 'code_checks_failed',
    'reason'      => 'subheadings: Need at least 2 subheadings; quotes: Quote not found',
    'checks'      => [
        [ 'name' => 'subheadings', 'passed' => false, 'reason' => 'Need at least 2 subheadings.' ],
        [ 'name' => 'quotes', 'passed' => false, 'reason' => 'Quote not found in verified sources.' ],
        [ 'name' => 'links', 'passed' => true, 'reason' => '' ],
    ],
    'secret_prompt' => 'PROMPT_LEAK_GUARD_sk-1234567890',
] );
raa_check( 'article stopped email sent once', true === $sent1 && 1 === count( $GLOBALS['SENT_EMAILS'] ) );
$mail1 = $GLOBALS['SENT_EMAILS'][0] ?? [];
raa_check( 'article stopped sent to both approvers', [ 'approver1@example.test', 'approver3@example.test' ] === ( $mail1['to'] ?? [] ) );
$body1 = (string) ( $mail1['message'] ?? '' );
raa_check( 'article stopped includes title', false !== strpos( $body1, 'Κυπριακό: Ενέργεια και διαπραγματεύσεις' ) );
raa_check( 'article stopped includes failed checks and reasons', false !== strpos( $body1, 'subheadings' ) && false !== strpos( $body1, 'Need at least 2 subheadings' ) && false !== strpos( $body1, 'quotes' ) );
raa_check( 'article stopped includes admin draft link', false !== strpos( $body1, 'post.php?post=3310&action=edit' ) );
raa_check( 'article stopped excludes secrets, prompts and source body', false === strpos( $body1, 'PROMPT_LEAK_GUARD' ) && false === strpos( $body1, 'sk-1234567890' ) && false === strpos( $body1, 'SOURCE_BODY_LEAK_GUARD' ) );

// Retry on the same state must not send a duplicate email.
$sent_dup = PressHub_AI_Research_Notifications::notify_article_stopped( [
    'post_id'     => $post_id,
    'date'        => '2026-12-26',
    'title'       => 'Κυπριακό: Ενέργεια και διαπραγματεύσεις',
    'question_id' => $qid,
    'round'       => 2,
    'attempt'     => 1,
    'code'        => 'code_checks_failed',
    'reason'      => 'subheadings: Need at least 2 subheadings',
    'checks'      => [ [ 'name' => 'subheadings', 'passed' => false, 'reason' => 'Need at least 2 subheadings.' ] ],
] );
raa_check( 'same article stop state does not resend email', false === $sent_dup && 1 === count( $GLOBALS['SENT_EMAILS'] ) );

$log_text = (string) PressHub_AI_Logger::get_recent_logs();
raa_check( 'INFO log line recorded when stop email sent', false !== strpos( $log_text, '[INFO]' ) && false !== strpos( $log_text, 'approver' ) );

global $wpdb;
$audit_rows = $wpdb->tables['wp_presshub_ai_audit_logs'] ?? [];
$audit_events = array_column( $audit_rows, 'event_type' );
raa_check( 'audit event recorded for article stop alert', in_array( 'research_article_stopped_emailed', $audit_events, true ) );

// ---------------------------------------------------------------------
// 2b. Real Orchestrator::escalate() stop path: sends exactly 1 alert
//     email to all approvers (skip_email prevents duplicate question mail).
// ---------------------------------------------------------------------
$reset( [ 1, 3 ] );
$esc_post_id = 3315;
$GLOBALS['POSTS_STORE'][ $esc_post_id ] = [
    'ID'           => $esc_post_id,
    'post_type'    => 'post',
    'post_status'  => 'pending',
    'post_title'   => 'Orchestrator Stop Title',
    'post_content' => 'SOURCE_BODY_LEAK_GUARD',
];
$esc_method = new ReflectionMethod( 'PressHub_AI_Research_Orchestrator', 'escalate' );
$esc_method->setAccessible( true );
$esc_out = $esc_method->invoke(
    null,
    [
        'post_id'   => $esc_post_id,
        'date'      => '2026-12-26',
        'topic_key' => 'kypriako-stop',
        'title'     => 'Orchestrator Stop Title',
        'round'     => 1,
        'attempt'   => 1,
    ],
    [
        'article_turns'    => 3,
        'round_turns'      => 3,
        'cost_article_usd' => 0.012,
        'cost_day_usd'     => 0.012,
    ],
    [ 'max_turns_per_article' => 12 ],
    'code_checks_failed',
    'Draft failed subheadings check.',
    [
        'checks' => [
            [ 'name' => 'subheadings', 'passed' => false, 'reason' => 'Expected at least 2 headings.' ],
            [ 'name' => 'links', 'passed' => true, 'reason' => '' ],
        ],
    ],
    [],
    [],
    []
);
raa_check( 'escalate() opens question and returns needs_editors', 'needs_editors' === ( $esc_out['status'] ?? '' ) && (int) ( $esc_out['question_id'] ?? 0 ) > 0 );
raa_check( 'escalate() sends exactly one email (skip_email active)', 1 === count( $GLOBALS['SENT_EMAILS'] ) );
$esc_mail = $GLOBALS['SENT_EMAILS'][0] ?? [];
raa_check( 'escalate() email goes to both approvers with failed check and draft link', [ 'approver1@example.test', 'approver3@example.test' ] === ( $esc_mail['to'] ?? [] ) && false !== strpos( (string) ( $esc_mail['message'] ?? '' ), 'Expected at least 2 headings.' ) && false !== strpos( (string) ( $esc_mail['message'] ?? '' ), 'post.php?post=3315&action=edit' ) );

// ---------------------------------------------------------------------
// 3. Failed day run: save_run_state with status=failed emails all
//    approvers once with date, step, reason, and draft links; no repeat
//    on retry; no email on running/done runs.
// ---------------------------------------------------------------------
$reset( [ 1, 3 ] );
$GLOBALS['POSTS_STORE'][3311] = [ 'ID' => 3311, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Draft A' ];
$GLOBALS['POSTS_STORE'][3312] = [ 'ID' => 3312, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Draft B' ];

PressHub_AI_Research_Articles::save_run_state( '2026-12-26', [
    'date'       => '2026-12-26',
    'status'     => 'running',
    'step'       => 'draft',
    'started_at' => 1766736000,
    'topics'     => [ [ 'slug' => 'a', 'status' => 'pending', 'post_id' => 3311 ] ],
] );
raa_check( 'running state sends no failed-run email', 0 === count( $GLOBALS['SENT_EMAILS'] ) );

PressHub_AI_Research_Articles::save_run_state( '2026-12-26', [
    'date'       => '2026-12-26',
    'status'     => 'done',
    'step'       => 'draft',
    'started_at' => 1766736001,
    'topics'     => [ [ 'slug' => 'a', 'status' => 'done', 'post_id' => 3311 ] ],
] );
raa_check( 'done state sends no failed-run email', 0 === count( $GLOBALS['SENT_EMAILS'] ) );

PressHub_AI_Research_Articles::save_run_state( '2026-12-26', [
    'date'       => '2026-12-26',
    'status'     => 'failed',
    'step'       => 'draft',
    'started_at' => 1766736002,
    'error'      => 'All topics failed code checks.',
    'topics'     => [
        [ 'slug' => 'a', 'status' => 'failed', 'post_id' => 3311, 'error' => 'code_checks_failed' ],
        [ 'slug' => 'b', 'status' => 'failed', 'post_id' => 3312, 'error' => 'code_checks_failed' ],
    ],
] );
raa_check( 'failed run sends exactly one email', 1 === count( $GLOBALS['SENT_EMAILS'] ) );
$mail2 = $GLOBALS['SENT_EMAILS'][0] ?? [];
raa_check( 'failed run sent to both approvers', [ 'approver1@example.test', 'approver3@example.test' ] === ( $mail2['to'] ?? [] ) );
$body2 = (string) ( $mail2['message'] ?? '' );
raa_check( 'failed run includes date, step, reason and draft links', false !== strpos( $body2, '2026-12-26' ) && false !== strpos( $body2, 'draft' ) && false !== strpos( $body2, 'All topics failed code checks' ) && false !== strpos( $body2, 'post.php?post=3311&action=edit' ) && false !== strpos( $body2, 'post.php?post=3312&action=edit' ) );

// Re-saving same failed run state does not repeat email.
PressHub_AI_Research_Articles::save_run_state( '2026-12-26', [
    'date'       => '2026-12-26',
    'status'     => 'failed',
    'step'       => 'draft',
    'started_at' => 1766736002,
    'error'      => 'All topics failed code checks.',
    'topics'     => [
        [ 'slug' => 'a', 'status' => 'failed', 'post_id' => 3311, 'error' => 'code_checks_failed' ],
    ],
] );
raa_check( 're-saving same failed run does not repeat email', 1 === count( $GLOBALS['SENT_EMAILS'] ) );

// ---------------------------------------------------------------------
// 4. wp_mail failure logs WARNING; no usable approver logs WARNING and
//    shows in Setup Check.
// ---------------------------------------------------------------------
$reset( [ 1 ] );
$GLOBALS['MOCK_WP_MAIL_CB'] = static function () { return false; };
PressHub_AI_Research_Articles::save_run_state( '2026-12-27', [
    'date'       => '2026-12-27',
    'status'     => 'failed',
    'step'       => 'topics',
    'started_at' => 1766822400,
    'error'      => 'Topic selector failed.',
    'topics'     => [],
] );
$log_fail = (string) PressHub_AI_Logger::get_recent_logs();
raa_check( 'WARNING logged when wp_mail fails', false !== strpos( $log_fail, '[WARNING]' ) );

$reset( [ 2 ] ); // user 2 has no email
PressHub_AI_Research_Articles::save_run_state( '2026-12-28', [
    'date'       => '2026-12-28',
    'status'     => 'failed',
    'step'       => 'topics',
    'started_at' => 1766908800,
    'error'      => 'No usable approver.',
    'topics'     => [],
] );
$log_no_recip = (string) PressHub_AI_Logger::get_recent_logs();
raa_check( 'no email sent when no approver has usable email', 0 === count( $GLOBALS['SENT_EMAILS'] ) );
raa_check( 'WARNING logged when no approver has usable email', false !== strpos( $log_no_recip, '[WARNING]' ) );

$problems = PressHub_Setup_Check::problems();
$has_approver_problem = false;
foreach ( $problems as $p ) {
    if ( false !== strpos( (string) ( $p['text'] ?? '' ), 'Research approver' ) ) {
        $has_approver_problem = true;
        break;
    }
}
raa_check( 'Setup Check flags missing usable Research approver', $has_approver_problem );

echo "ResearchApproverAlertsTest: {$checks} checks\n";
if ( $failures > 0 ) {
    echo "FAIL ({$failures})\n";
    exit( 1 );
}
echo "OK\n";
