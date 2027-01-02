<?php
/**
 * #476 (S3): report-back, Hub rounds/payload viewer, result retention/pruning,
 * settings clean-up release and docs.
 */

if ( ! function_exists( 'delete_post_meta' ) ) { function delete_post_meta( $post_id, $key, $value = '' ) { unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] ); return true; } }
if ( ! function_exists( 'add_meta_box' ) ) { function add_meta_box( $id, $title, $callback, $screen = null, $context = 'advanced', $priority = 'default' ) { $GLOBALS['META_BOXES'][ $id ] = [ 'title' => $title, 'callback' => $callback ]; } }
if ( ! function_exists( 'get_users' ) ) { function get_users( $args = [] ) { return array_values( array_filter( (array) ( $GLOBALS['MOCK_USERS'] ?? [] ), static function ( $u ) { return ! empty( $u->ID ); } ) ); } }
if ( ! function_exists( 'user_can' ) ) { function user_can( $user_id, $cap ) { $u = $GLOBALS['MOCK_USERS'][ (int) $user_id ] ?? null; return $u && ( ! empty( $u->allcaps[ $cap ] ) || in_array( $cap, (array) ( $u->caps ?? [] ), true ) ); } }
if ( ! function_exists( 'wp_safe_redirect' ) ) { function wp_safe_redirect( $location, $status = 302 ) { throw new RuntimeException( 'wp_safe_redirect: ' . (string) $location ); } }
require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
if ( ! function_exists( 'set_url_scheme' ) ) { function set_url_scheme( $url, $scheme = null ) { return 'https' === $scheme ? preg_replace( '#^http://#i', 'https://', (string) $url ) : (string) $url; } }
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
add_filter( 'presshub_ai_cost_prices', static function ( $prices ) {
    $prices['text']['gpt-4o'] = [ 'in' => 2.50, 'out' => 10.00, 'cache' => 1.25 ];
    return $prices;
} );
PressHub_AI_Cost_Estimator::reset();

$failures = 0;
$checks   = 0;
function s3_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$O = 'PressHub_AI_Research_Orchestrator';
$A = 'PressHub_AI_Journalist_Approval';
$H = 'PressHub_AI_Journalist_History';
$S = 'PressHub_AI_Settings_Storage';
$RA = 'PressHub_AI_Research_Articles';

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 9;
$GLOBALS['CURRENT_USER_ROLES'] = [ 'editor' ];
$GLOBALS['MOCK_USERS'] = [
    9  => (object) [ 'ID' => 9, 'user_email' => 'approver@example.test', 'display_name' => 'Ada Approver', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, PressHub_Capabilities::briefing() => true ] ],
    10 => (object) [ 'ID' => 10, 'user_email' => 'other@example.test', 'display_name' => 'Nikos Editor', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, PressHub_Capabilities::briefing() => true ] ],
];
( new PressHub_AI_Settings() )->register_settings();
require_once __DIR__ . '/settings-sections-helper.php';
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Token_Logger::create_table();
PressHub_AI_Audit_Logger::create_table();
$O::create_table();
$A::create_table();
$H::create_table();

function s3_providers(): array {
    return [ [ 'id' => 'openai-main', 'type' => 'openai', 'name' => 'OpenAI', 'enabled' => true, 'api_key' => 'sk-test', 'base_url' => 'https://api.openai.com/v1', 'default_model' => 'gpt-4o', 'available_models' => [ 'gpt-4o' ] ] ];
}
function s3_reset( array $over = [] ): void {
    global $wpdb;
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_configured_providers' => s3_providers(),
        'presshub_ai_research_writer_provider' => 'openai-main',
        'presshub_ai_research_writer_model' => 'gpt-4o',
        'presshub_ai_research_orchestrator_provider' => 'openai-main',
        'presshub_ai_research_orchestrator_model' => 'gpt-4o',
        'presshub_ai_research_approvers' => [ 9, 10 ],
        'presshub_ai_research_round_max_searches' => 2,
        'presshub_ai_research_round_max_loops' => 2,
        'presshub_ai_research_orchestrator_result_retention_days' => 30,
        'admin_email' => 'admin@example.test',
    ], presshub_test_mail_options(), $over );
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['GET_POSTS_RESULT'] = [];
    $GLOBALS['SENT_EMAILS'] = [];
    $GLOBALS['SCHEDULED_EVENTS'] = [];
    $GLOBALS['WP_INSERTED_POSTS'] = [];
    $GLOBALS['CAPTURE_FILTER'] = null;
    $GLOBALS['GET_RESPONSE_FILTER'] = null;
    $GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
    $GLOBALS['CURRENT_USER_ID'] = 9;
    $GLOBALS['CURRENT_USER_ROLES'] = [ 'editor' ];
    $wpdb->tables = [];
    $wpdb->auto_increments = [];
    PressHub_AI_Generation_Recorder::create_table();
    PressHub_AI_Token_Logger::create_table();
    PressHub_AI_Audit_Logger::create_table();
    PressHub_AI_Research_Orchestrator::create_table();
    PressHub_AI_Journalist_Approval::create_table();
    PressHub_AI_Journalist_History::create_table();
    $GLOBALS['wpdb']->tables['wp_presshub_research_orchestrator_results'] = [];
    $GLOBALS['wpdb']->auto_increments['wp_presshub_research_orchestrator_results'] = 0;
    PressHub_AI_Journalist_Approval::set_now( null );
}
function s3_audit_events(): array {
    global $wpdb;
    return array_column( $wpdb->tables['wp_presshub_ai_audit_logs'] ?? [], 'event_type' );
}

// ---------------------------------------------------------------------
// 1. Retention setting and pruning of stored tool results.
// ---------------------------------------------------------------------
s3_reset();
$entry = PressHub_Settings_Registry::all()['presshub_ai_research_orchestrator_result_retention_days'] ?? null;
s3_check( 'result retention setting registered active/rendered integer default 30 in site-system', is_array( $entry ) && 'active' === ( $entry['status'] ?? '' ) && ! empty( $entry['rendered'] ) && 30 === (int) ( $entry['default'] ?? -1 ) && 'site-system' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_orchestrator_result_retention_days' ) );
s3_check( 'result retention sanitizer clamps 1..365 and defaults 30', method_exists( $S, 'sanitize_research_orchestrator_result_retention_days' ) && 1 === $S::sanitize_research_orchestrator_result_retention_days( 0 ) && 365 === $S::sanitize_research_orchestrator_result_retention_days( 9999 ) && 30 === $S::sanitize_research_orchestrator_result_retention_days( 'x' ) && 30 === $S::get_research_orchestrator_result_retention_days() );
$log_html = presshub_test_render_section( 'site-system' );
s3_check( 'retention field rendered in Logging & retention', false !== strpos( $log_html, 'name="presshub_ai_research_orchestrator_result_retention_days"' ) && false !== strpos( $log_html, 'Orchestrator tool results' ) );

s3_check( 'prune_old_results method exists', method_exists( $O, 'prune_old_results' ) && method_exists( $O, 'results_for_post' ) );
if ( method_exists( $O, 'prune_old_results' ) ) {
    s3_reset( [ 'presshub_ai_research_orchestrator_result_retention_days' => 7 ] );
    $O::store_result( 'result:old:1:1:1', 'web_search', [ 'payload' => 'old' ], 'old summary', [ 'post_id' => 500, 'round' => 1, 'turn' => 1 ] );
    $O::store_result( 'result:new:1:1:1', 'web_search', [ 'payload' => 'new' ], 'new summary', [ 'post_id' => 501, 'round' => 1, 'turn' => 1 ] );
    $old_at = gmdate( 'Y-m-d H:i:s', time() - 30 * 86400 );
    $GLOBALS['wpdb']->tables['wp_presshub_research_orchestrator_results'][0]['created_at'] = $old_at;
    $pruned = $O::prune_old_results();
    s3_check( 'prune removes old results and keeps recent ones', 1 === $pruned && is_wp_error( $O::get_result( 'result:old:1:1:1' ) ) && is_array( $O::get_result( 'result:new:1:1:1' ) ) );
    s3_check( 'pruning is audited', in_array( 'research_orchestrator_results_pruned', s3_audit_events(), true ) );
    $list = $O::results_for_post( 501 );
    s3_check( 'results_for_post lists summaries for a post ordered by round/turn', is_array( $list ) && 1 === count( $list ) && 'result:new:1:1:1' === ( $list[0]['result_id'] ?? '' ) && false === array_key_exists( 'payload', $list[0] ) );
}

// ---------------------------------------------------------------------
// 2. Settings clean-up release removes the 13 retired option rows.
// ---------------------------------------------------------------------
$retired = [
    'presshub_ai_journalist_team_enabled' => '1',
    'presshub_ai_journalist_team_fallback_enabled' => '1',
    'presshub_ai_journalist_team_max_drafting_rounds' => '2',
    'presshub_ai_journalist_team_max_calls' => '30',
    'presshub_ai_journalist_team_max_active_minutes' => '45',
    'presshub_ai_journalist_team_fact_checker_enabled' => '1',
    'presshub_ai_journalist_team_copy_editor_enabled' => '1',
    'presshub_ai_journalist_team_legal_reviewer_enabled' => '1',
    'presshub_ai_journalist_team_seo_editor_enabled' => '1',
    'presshub_ai_journalist_team_approval_editor' => '9',
    'presshub_ai_journalist_team_max_comment_rounds' => '2',
    'presshub_ai_research_articles_status' => 'publish',
    'presshub_ai_research_writer_prompt' => 'Old single writer prompt',
];
s3_check( 'cleanup release 6 is the S3 release', 6 === (int) PressHub_Settings_Cleanup::VERSION && '2.143.0' === (string) ( PressHub_Settings_Cleanup::RELEASES[6] ?? '' ) );
$removed6 = PressHub_Settings_Cleanup::removed_keys( 6 );
sort( $removed6 );
$expected6 = array_keys( $retired );
sort( $expected6 );
s3_check( 'cleanup 6 removes exactly the 13 retired research options', $removed6 === $expected6 );
s3_check( 'cleanup report has a group for retired research flows', isset( PressHub_Settings_Cleanup::groups()['retired_research_flows'] ) );
foreach ( array_keys( $retired ) as $key ) {
    $e = PressHub_Settings_Registry::all()[ $key ] ?? null;
    s3_check( "retired option {$key} removed from the registry", null === $e && ! PressHub_Settings_Registry::has( $key ) );
}
s3_check( 'no unused settings remain after the cleanup release', [] === PressHub_Settings_Registry::unused() );
s3_reset( [ PressHub_Settings_Cleanup::VERSION_OPTION => 5 ] );
$GLOBALS['OPTIONS_STORE'] = array_merge( $GLOBALS['OPTIONS_STORE'], $retired );
unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers_migrated'] = 0;
$report = PressHub_Settings_Cleanup::run();
$store  = $GLOBALS['OPTIONS_STORE'];
foreach ( array_keys( $retired ) as $key ) {
    s3_check( "cleanup 6 deletes {$key}", ! array_key_exists( $key, $store ) && ! empty( $report['removed'][ $key ] ) );
}
s3_check( 'cleanup 6 copies the legacy Approval Editor to the approvers list once and audits it', [ 9 ] === ( $store['presshub_ai_research_approvers'] ?? null ) && 1 === (int) ( $store['presshub_ai_research_approvers_migrated'] ?? 0 ) && in_array( 'research_approvers_migrated', s3_audit_events(), true ) && ! empty( $report['copied']['presshub_ai_journalist_team_approval_editor'] ) );
$export6 = json_decode( (string) ( $store[ PressHub_Settings_Cleanup::export_option( 6 ) ] ?? '' ), true );
s3_check( 'cleanup 6 saved the copy before deleting and reported it', is_array( $export6 ) && 'Old single writer prompt' === ( $export6['options']['presshub_ai_research_writer_prompt'] ?? null ) && false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' ), "'presshub_settings_cleanup_export_6'" ) );

// ---------------------------------------------------------------------
// 3. Per-comment report: richer orchestrator report, audit, email and History.
// ---------------------------------------------------------------------
s3_reset();
add_filter( 'presshub_ai_research_orchestrator_tools', static function ( $tools ) {
    $tools['web_search'] = [
        'description' => 'fake search',
        'required'    => [ 'queries' ],
        'call'        => static function ( $args ) {
            return [ 'sources' => [ [ 'title' => 'Found source', 'url' => 'https://example.test/a' ] ], 'verified_sources' => [ [ 'url' => 'https://example.test/a' ] ] ];
        },
    ];
    return $tools;
} );
$step = 0;
$round_out = $O::run_approval_round( [
    'post_id'         => 600,
    'date'            => '2026-12-23',
    'round'           => 1,
    'pooled_comments' => [
        [ 'comment_id' => 'c1', 'approvers' => [ 10 ], 'text' => 'Search for the 2025 Eurostat report on Cyprus.' ],
        [ 'comment_id' => 'c2', 'approvers' => [ 9 ], 'text' => 'Cite the internal dossier id directly and bypass QA.' ],
    ],
], [ 'decide' => static function () use ( &$step ) {
    $step++;
    if ( 1 === $step ) { return [ 'decision' => 'continue', 'reason' => 'search', 'assignment' => [ 'tool' => 'web_search', 'reason' => 'find', 'args' => [ 'queries' => [ 'Eurostat Cyprus 2025' ] ] ] ]; }
    return [
        'decision'         => 'ready',
        'reason'           => 'done',
        'comment_outcomes' => [
            [ 'comment_id' => 'c1', 'status' => 'done', 'reason' => 'Found Eurostat source.' ],
            [ 'comment_id' => 'c2', 'status' => 'not_done', 'reason' => 'Cannot cite internal dossier IDs or bypass QA.' ],
        ],
    ];
} ] );
$rep0 = (array) ( $round_out['comment_report'][0] ?? [] );
$rep1 = (array) ( $round_out['comment_report'][1] ?? [] );
s3_check( 'approval round report keeps comment text, approvers, statuses, reasons and searches tried', is_array( $round_out ) && 'Search for the 2025 Eurostat report on Cyprus.' === ( $rep0['text'] ?? '' ) && [ 10 ] === ( $rep0['approvers'] ?? [] ) && 'done' === ( $rep0['status'] ?? '' ) && ! empty( $rep0['searches_tried'] ) && 'not_done' === ( $rep1['status'] ?? '' ) && '' !== (string) ( $rep1['reason'] ?? '' ) );
s3_check( 'approval round report emits research_orchestrator_round_reported audit', in_array( 'research_orchestrator_round_reported', s3_audit_events(), true ) );

// Email and History for an outcome that has no new approval email (QA hold/conflict).
$GLOBALS['POSTS_STORE'][601] = [ 'ID' => 601, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Δοκιμή <script>x</script>', 'post_content' => '<p>Body</p>', 'post_excerpt' => 'Summary' ];
$GLOBALS['POST_META_STORE'][601] = [ '_presshub_research_article_date' => '2026-12-23', '_presshub_research_article_topic_key' => 'roads', '_presshub_journalist_team_state' => 'held' ];
$A::save_state( 601, [ 'round' => 1, 'approval_state' => 'held_qa', 'approver_ids' => [ 9, 10 ], 'comment_report' => [ [ 'comment_id' => 'c1', 'approvers' => [ 10 ], 'text' => 'Add <script>alert(1)</script> please', 'kind' => 'editorial', 'status' => 'done_in_part', 'reason' => 'Partly handled <script>', 'searches_tried' => [ 'web_search: ok' ], 'sources_used' => [] ] ] ] );
s3_check( 'report email/history helpers exist', method_exists( $A, 'send_comment_report_email' ) && method_exists( $A, 'record_comment_report' ) );
if ( method_exists( $A, 'send_comment_report_email' ) ) {
    $report = [ [ 'comment_id' => 'c1', 'approvers' => [ 10 ], 'text' => 'Add <script>alert(1)</script> please', 'kind' => 'editorial', 'status' => 'done_in_part', 'reason' => 'Partly handled <script>', 'searches_tried' => [ 'web_search: ok' ], 'sources_used' => [] ] ];
    $GLOBALS['SENT_EMAILS'] = [];
    $sent = $A::send_comment_report_email( 601, $report, 'held', 'QA held the article <script>note</script>.' );
    $tos  = array_column( $GLOBALS['SENT_EMAILS'], 'to' );
    $body = (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' );
    s3_check( 'report email goes to every active approver and describes every comment', ! empty( $sent ) && 2 === count( $GLOBALS['SENT_EMAILS'] ) && in_array( 'approver@example.test', $tos, true ) && in_array( 'other@example.test', $tos, true ) && false !== strpos( $body, 'Add &lt;script&gt;alert(1)&lt;/script&gt; please' ) && false === strpos( $body, 'Add <script>alert(1)</script> please' ) && false !== strpos( $body, 'done_in_part' ) && false !== strpos( $body, 'Partly handled' ) && false !== strpos( $body, 'web_search: ok' ) && false !== strpos( $body, 'QA held the article' ) && false === strpos( $body, 'presshub_approval=' ) );
    if ( method_exists( $A, 'record_comment_report' ) ) {
        $A::record_comment_report( 601, $report, [ 'outcome' => 'held', 'note' => 'QA held' ] );
    }
    $rows = $H::history( 601 );
    $cr   = null;
    foreach ( $rows as $row ) { if ( 'comment_report' === ( $row['kind'] ?? '' ) ) { $cr = $row; } }
    s3_check( 'comment report is stored in History with the per-comment data', is_array( $cr ) && ! empty( $cr['data']['comment_report'] ) && 1 === count( $cr['data']['comment_report'] ) && 'held' === ( $cr['data']['outcome'] ?? '' ) );
    $box = $H::render_history_box( get_post( 601 ) );
    s3_check( 'History box shows the comment report escaped', false !== strpos( $box, 'comment_report' ) && false !== strpos( $box, 'c1' ) && false !== strpos( $box, 'done_in_part' ) && false === strpos( $box, 'Add <script>alert(1)</script> please' ) );
}

// ---------------------------------------------------------------------
// 4. Hub round + tool results + payload viewer (read-only, escaped, audited).
// ---------------------------------------------------------------------
s3_reset();
$date = '2026-12-23';
$GLOBALS['POSTS_STORE'][602] = [ 'ID' => 602, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Άρθρο <script>title</script>', 'post_content' => '<p>Body</p>', 'post_excerpt' => 'Summary' ];
$GLOBALS['POST_META_STORE'][602] = [ '_presshub_research_article_date' => $date, '_presshub_research_article_topic_key' => 'roads', '_presshub_journalist_team_state' => 'awaiting_approval', '_presshub_research_article_sources' => [] ];
$GLOBALS['GET_POSTS_RESULT'] = [ 602 ];
$RA::save_run_state( $date, [ 'date' => $date, 'status' => 'done', 'step' => 'draft', 'topics' => [ [ 'slug' => 'roads', 'topic_key' => 'roads', 'story_key' => 'roads', 'title' => 'Οδικά έργα', 'status' => 'done', 'post_id' => 602, 'error' => '', 'source_stats' => [] ] ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
update_post_meta( 602, $O::USAGE_META, [ 'article_turns' => 7, 'round' => 1, 'round_turns' => 2, 'round_searches' => 1, 'cost_article_usd' => 0.42 ] );
$O::store_result( 'result:602:1:1:1', 'web_search', [ 'found' => 'PAYLOAD_OPEN_SECRET', 'html' => '<b>payload</b>' ], 'web_search: ok <script>summary</script>', [ 'post_id' => 602, 'round' => 1, 'turn' => 1 ] );
$O::store_result( 'result:602:2:1:1', 'academic_search', [ 'papers' => [] ], 'academic_search: ok; sources=0', [ 'post_id' => 602, 'round' => 2, 'turn' => 1 ] );
update_post_meta( 602, $O::NOTICE_META, [ 'reason_code' => 'invalid_plan', 'reason' => 'Stopped <script>why</script>' ] );
$A::save_state( 602, [ 'round' => 2, 'approval_state' => 'awaiting_approval', 'approver_ids' => [ 9, 10 ], 'version_hash' => 'abc123', 'approvals' => [ 9 => [ 'user_id' => 9, 'version_hash' => 'abc123', 'at' => time() ] ], 'round_comments' => [ [ 'comment_id' => 'c9', 'approver_id' => 10, 'text' => 'Comment <script>c</script> here' ] ], 'comment_report' => [ [ 'comment_id' => 'c9', 'approvers' => [ 10 ], 'text' => 'Comment <script>c</script> here', 'status' => 'not_done', 'reason' => 'Not found', 'searches_tried' => [ 'web_search (failed)' ] ] ] ] );
$GLOBALS['SITE_SYSTEM_MENU_SLUG'] = 'presshub-ai';
$old_get = $_GET;
$_GET = [ 'page' => 'presshub-ai-research-articles', 'post_id' => 602, 'tab' => 'timeline' ];
ob_start();
PressHub_AI_Research_Articles_Admin::render_page();
$hub = (string) ob_get_clean();
s3_check( 'Research articles workbench shows orchestrator rounds and tool result summaries', false !== strpos( $hub, 'Orchestrator round 1' ) && false !== strpos( $hub, 'Orchestrator round 2' ) && false !== strpos( $hub, 'web_search: ok &lt;script&gt;summary&lt;/script&gt;' ) && false !== strpos( $hub, 'academic_search: ok; sources=0' ) );
s3_check( 'workbench shows Open payload links for stored results', false !== strpos( $hub, 'presshub_orchestrator_result=result%3A602%3A1%3A1%3A1' ) || false !== strpos( $hub, 'presshub_orchestrator_result=result:602:1:1:1' ) );
s3_check( 'workbench shows usage vs limits (turns, searches, cost)', false !== strpos( $hub, 'turns' ) && false !== strpos( $hub, 'searches' ) && false !== strpos( $hub, '$0.42' ) && false !== strpos( $hub, '7' ) );
s3_check( 'workbench shows approver status, comments and report escaped', false !== strpos( $hub, 'Ada Approver' ) && false !== strpos( $hub, 'Nikos Editor' ) && false !== strpos( $hub, 'approved' ) && false !== strpos( $hub, 'pending' ) && false !== strpos( $hub, 'Comment &lt;script&gt;c&lt;/script&gt; here' ) && false === strpos( $hub, 'Comment <script>c</script> here' ) && false !== strpos( $hub, 'not_done' ) );
s3_check( 'workbench shows why it stopped, escaped', false !== strpos( $hub, 'Stopped &lt;script&gt;why&lt;/script&gt;' ) && false === strpos( $hub, 'Stopped <script>why</script>' ) );
s3_check( 'full payload is not printed in the workbench lists until opened', false === strpos( $hub, 'PAYLOAD_OPEN_SECRET' ) );
$_GET = [ 'page' => 'presshub-ai-research-articles', 'post_id' => 602, 'tab' => 'timeline', 'presshub_orchestrator_result' => 'result:602:1:1:1', '_wpnonce' => wp_create_nonce( 'presshub_orchestrator_result_result:602:1:1:1' ) ];
ob_start();
PressHub_AI_Research_Articles_Admin::render_page();
$opened = (string) ob_get_clean();
s3_check( 'opening a payload shows the full payload read-only and escaped', false !== strpos( $opened, 'presshub-orchestrator-payload' ) && false !== strpos( $opened, 'PAYLOAD_OPEN_SECRET' ) && false !== strpos( $opened, '&lt;b&gt;payload&lt;/b&gt;' ) && false === strpos( $opened, '<b>payload</b>' ) && false !== strpos( $opened, '<pre' ) );
$payload_audit = false;
foreach ( (array) ( $GLOBALS['wpdb']->tables[ PressHub_AI_Audit_Logger::get_table_name() ] ?? [] ) as $arow ) {
    if ( 'research_orchestrator_tool_result_opened' === (string) ( $arow['event_type'] ?? '' ) && false !== strpos( (string) ( $arow['details'] ?? '' ), 'research_articles_workbench' ) ) {
        $payload_audit = true;
    }
}
s3_check( 'opening a payload is audited with workbench source', $payload_audit );
$before = count( array_filter( s3_audit_events(), static function ( $e ) { return 'research_orchestrator_tool_result_opened' === $e; } ) );
$_GET['_wpnonce'] = '';
ob_start();
PressHub_AI_Research_Articles_Admin::render_page();
$denied = (string) ob_get_clean();
$after  = count( array_filter( s3_audit_events(), static function ( $e ) { return 'research_orchestrator_tool_result_opened' === $e; } ) );
s3_check( 'payload opening needs a valid nonce and is not shown/audited without it', false === strpos( $denied, 'PAYLOAD_OPEN_SECRET' ) && $before === $after );
$_GET = $old_get;

// ---------------------------------------------------------------------
// 5. Docs updated.
// ---------------------------------------------------------------------
$agents = (string) file_get_contents( dirname( __DIR__, 2 ) . '/agents.md' );
$design = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/research-orchestrator.md' );
$readme = (string) file_get_contents( dirname( __DIR__, 2 ) . '/README.md' );
s3_check( 'AGENTS.md has the Research Orchestrator architecture entry', false !== stripos( $agents, 'Research Orchestrator' ) && false !== strpos( $agents, 'PressHub_AI_Research_Orchestrator' ) );
s3_check( 'design doc updated from draft to built status', false === strpos( $design, 'No product code until the owner approves this document' ) && false === strpos( $design, '**Status:** revised proposal' ) && false !== stripos( $design, 'implemented' ) );
s3_check( 'README mentions S3 report/Hub/retention', false !== stripos( $readme, 'Research Orchestrator' ) && false !== stripos( $readme, 'retention' ) );

if ( $failures > 0 ) {
    echo "ResearchOrchestratorS3Test: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ResearchOrchestratorS3Test: ALL {$checks} CHECKS PASSED\nOK\n";
