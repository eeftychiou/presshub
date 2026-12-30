<?php
/**
 * #449 (#411 slice 5B): PressHub → Help explains daily research articles, the
 * AI journalist team and its roles, questions during drafting, email approval
 * and research limits/cuts, with task budgets read from the real functions.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'untrailingslashit' ) ) { function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); } }
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$failures = 0;
$checks   = 0;
function rh_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];

$GLOBALS['OPTIONS_STORE'] = [
    'presshub_ai_research_approvers' => [ 9 ],
    'presshub_ai_journalist_team_approval_wait_hours' => 24,
    'presshub_ai_research_round_max_loops' => 2,
    'presshub_ai_research_round_max_searches' => 2,
    'presshub_ai_journalist_team_max_drafting_rounds' => 2,
    'presshub_ai_journalist_team_max_calls' => 30,
    'presshub_ai_journalist_team_max_active_minutes' => 45,
    'presshub_ai_journalist_team_max_human_questions' => 1,
    'presshub_ai_journalist_team_human_answer_wait_min' => 30,
    'presshub_ai_research_articles_count' => 2,
    'presshub_ai_research_articles_dedup_days' => 14,
    'presshub_ai_research_articles_min_words' => 450,
    'presshub_ai_research_articles_max_words' => 900,
    'presshub_ai_research_max_queries_per_topic' => 3,
    'presshub_ai_research_max_sources_per_topic' => 6,
    'presshub_ai_research_deepseek_fetch_top' => 3,
    'presshub_ai_research_memory_wait_min' => 10,
    'presshub_ai_research_articles_stagger_min' => 90,
    'presshub_ai_memory_bridge_enabled' => 1,
    'presshub_ai_dossier_enabled' => 1,
    'presshub_ai_memory_enabled' => 1,
];
update_option( 'presshub_ai_research_articles_min_words', 333 );
update_option( 'presshub_ai_research_articles_max_words', 777 );
update_option( 'presshub_ai_research_articles_count', 3 );
update_option( 'presshub_ai_research_articles_dedup_days', 9 );

$sections = PressHub_AI_Help_Admin::sections();
$html = PressHub_AI_Help_Admin::build_page();
foreach ( [ 'research' => 'research', 'team' => 'team', 'questions' => 'questions', 'approval' => 'approval', 'research-limits' => 'research limits' ] as $key => $needle ) {
    rh_check( "research Help section {$key} exists and is linked", isset( $sections[ $key ] ) && false !== strpos( $html, 'id="presshub-help-' . $key . '"' ) && false !== strpos( $html, 'href="#presshub-help-' . $key . '"' ) );
    rh_check( "research Help section {$key} is named", false !== stripos( (string) ( $sections[ $key ] ?? '' ), $needle ) || 'approval' === $key );
}
$plain = wp_strip_all_tags( $html );
foreach ( [
    'daily research articles' => 'daily research articles',
    'AI journalist team' => 'AI journalist team',
    'roles Editor/Researcher/Investigator/Writer' => 'Editor',
    'role Fact-Checker' => 'Fact-Checker',
    'role Copy Editor' => 'Copy Editor',
    'role Legal Reviewer' => 'Legal Reviewer',
    'role SEO Editor' => 'SEO Editor',
    'questions during drafting' => 'questions',
    'email approval' => 'approval email',
    'limits and cuts' => 'cuts',
] as $label => $needle ) {
    rh_check( "Help explains {$label}", false !== stripos( $plain, $needle ) );
}
rh_check( 'research Help names the working draft/post states and approval box', false !== stripos( $plain, 'Pending' ) && false !== stripos( $plain, 'Editor approval' ) && false !== stripos( $plain, 'Πηγές' ) );
rh_check( 'research Help explains Retry failed topic is a manual override after the daily attempt limit', false !== stripos( $plain, 'Retry failed topic' ) && false !== stripos( $plain, 'manual override' ) && false !== stripos( $plain, 'daily limit of 3 attempts' ) && false !== stripos( $plain, 'audit log' ) );
rh_check( 'research Help explains missing source languages and few sources are guidance warnings, not stops', false !== stripos( $plain, 'non-blocking warning naming the missing languages' ) && false !== stripos( $plain, 'principles/guidance, not floors' ) && false !== stripos( $plain, 'never a topic stop' ) );
rh_check( 'research Help explains the AI-assistance note, named sign-off and AI-use page', false !== stripos( $plain, 'AI-assistance note' ) && false !== stripos( $plain, 'named sign-off' ) && false !== stripos( $plain, 'AI-use page' ) && false !== stripos( $plain, 'display names' ) );
rh_check( 'research Help does not use inline styles', false === strpos( $html, 'style=' ) );

rh_check( 'research Help names the PressHub → Research articles submenu and workbench', false !== strpos( $plain, 'PressHub → Research articles' ) && false !== stripos( $plain, 'workbench' ) && false !== stripos( $plain, 'directly while signed in' ) );
rh_check( 'research Help task table links to the Research articles submenu', false !== strpos( $html, 'page=presshub-ai-research-articles' ) );

// Real budgets live: changing research settings changes the Help page.
$page444 = PressHub_AI_Help_Admin::build_page();
rh_check( 'Help reads the live research length, count and repeat-window settings', false !== strpos( $page444, '333' ) && false !== strpos( $page444, '777' ) && false !== strpos( $page444, '3 ' ) && false !== strpos( $page444, '9 ' ) );
update_option( 'presshub_ai_research_articles_min_words', 456 );
update_option( 'presshub_ai_research_articles_max_words', 888 );
update_option( 'presshub_ai_research_articles_count', 4 );
update_option( 'presshub_ai_research_articles_dedup_days', 11 );
update_option( 'presshub_ai_journalist_team_max_human_questions', 2 );
update_option( 'presshub_ai_journalist_team_human_answer_wait_min', 35 );
update_option( 'presshub_ai_journalist_team_approval_wait_hours', 12 );
update_option( 'presshub_ai_research_round_max_loops', 4 );
update_option( 'presshub_ai_research_round_max_searches', 5 );
update_option( 'presshub_ai_research_max_queries_per_topic', 5 );
update_option( 'presshub_ai_research_max_sources_per_topic', 8 );
update_option( 'presshub_ai_research_deepseek_fetch_top', 4 );
update_option( 'presshub_ai_research_memory_wait_min', 15 );
update_option( 'presshub_ai_research_articles_stagger_min', 45 );
update_option( 'presshub_ai_research_trigger_fallback_min', 25 );
update_option( 'presshub_ai_research_articles_category', 77 );
update_option( 'presshub_ai_research_orchestrator_max_turns_per_article', 21 );
update_option( 'presshub_ai_research_orchestrator_max_turns_per_round', 9 );
update_option( 'presshub_ai_research_max_cost_per_article', '6.50' );
update_option( 'presshub_ai_research_max_cost_per_day', '60.00' );
update_option( 'presshub_ai_research_orchestrator_result_retention_days', 75 );
$page2 = PressHub_AI_Help_Admin::build_page();
foreach ( [ 456, 888, 35, 12, 15, 45, 25, 77, 21, 9, '6.50', '60.00', 75 ] as $value ) {
    rh_check( "Help text follows live setting {$value}", false !== strpos( $page2, (string) $value ) );
}
rh_check( 'Help shows live research count, repeat window, orchestrator limits, fallback grace and category', false !== strpos( $page2, '4 ' ) && false !== strpos( $page2, '11 ' ) && false !== strpos( $page2, '21 turns' ) && false !== strpos( $page2, '9 turns' ) && false !== strpos( $page2, '4 revision loops' ) && false !== strpos( $page2, '5 searches' ) && false !== strpos( $page2, '25 minutes' ) && false !== strpos( $page2, 'category ID 77' ) && false !== strpos( $page2, '75 days' ) );
rh_check( 'Help section status/info changed when settings changed', $page2 !== $page444 );

// Task table includes research and team tasks from real action names.
$tasks = PressHub_AI_Help_Admin::tasks();
foreach ( [ 'research_topic_selection', 'research_article', 'journalist_editor', 'journalist_researcher', 'journalist_investigator', 'journalist_writer', 'journalist_fact_checker', 'journalist_copy_editor', 'journalist_legal_reviewer', 'journalist_seo_editor' ] as $action ) {
    rh_check( "task table includes {$action}", isset( $tasks[ $action ] ) );
}
$matrix = PressHub_AI_Help_Admin::matrix_rows();
$by = [];
foreach ( $matrix as $row ) { $by[ $row[0] ] = $row; }
$writer_label = $tasks['journalist_writer'];
$writer_row = $by[ $writer_label ] ?? [];
rh_check( 'matrix has a team writer row with live agenda/policy budgets from budget_for()/parts_for()', count( $writer_row ) === 6 && false !== strpos( (string) ( $writer_row[2] ?? '' ), number_format( PressHub_AI_Editorial_Agenda::budget_for( 'journalist_writer' ) ) ) && false !== strpos( (string) ( $writer_row[4] ?? '' ), number_format( PressHub_AI_Policy_Fiches::budget_for( 'journalist_writer' ) ) ) );
// Change a role's shared-guidance budget and confirm Help follows it.
update_option( 'presshub_ai_editorial_agenda_budgets', array_merge( PressHub_AI_Editorial_Agenda::BUDGETS, [ 'journalist_writer' => 432 ] ) );
update_option( 'presshub_ai_policy_fiches_budgets', array_merge( PressHub_AI_Policy_Fiches::BUDGETS, [ 'journalist_writer' => 345 ] ) );
$m2 = [];
foreach ( PressHub_AI_Help_Admin::matrix_rows() as $row ) { $m2[ $row[0] ] = $row; }
$w2 = $m2[ $writer_label ] ?? [];
rh_check( 'changed role budgets change the Help task table', false !== strpos( (string) ( $w2[2] ?? '' ), '432' ) && false !== strpos( (string) ( $w2[4] ?? '' ), '345' ) );
delete_option( 'presshub_ai_editorial_agenda_budgets' );
delete_option( 'presshub_ai_policy_fiches_budgets' );
// Corrections budgets are read from PressHub_AI_Corrections::budget_for_action().
update_option( 'presshub_ai_corrections_budgets', array_merge( PressHub_AI_Corrections::BUDGETS, [ 'journalist_editor' => 321 ] ) );
$page_corr = PressHub_AI_Help_Admin::build_page();
rh_check( 'Help shows Corrections budgets from the real budget_for_action()', false !== strpos( $page_corr, '321' ) && false !== strpos( $page_corr, 'journalist_editor' ) );
delete_option( 'presshub_ai_corrections_budgets' );

// Switching research approvers / approval settings changes the Help status/wording without hard-coded values.
update_option( 'presshub_ai_research_approvers', [] );
update_option( 'presshub_ai_research_articles_count', 1 );
$page_off = PressHub_AI_Help_Admin::build_page();
rh_check( 'Help follows research approvers count live', false !== stripos( $page_off, '0 valid user(s)' ) );
update_option( 'presshub_ai_research_approvers', [ 9 ] );

// No writes while rendering.
$before = $GLOBALS['OPTIONS_STORE'];
PressHub_AI_Help_Admin::build_page();
rh_check( 'rendering research Help writes nothing', $before === $GLOBALS['OPTIONS_STORE'] );

if ( $failures > 0 ) {
    echo "ResearchHelpTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ResearchHelpTest: ALL {$checks} CHECKS PASSED\nOK\n";
