<?php
/**
 * #473 (S2a): Research Orchestrator core — own frontier model row, tool loop
 * with short summary + stored full payload/open_tool_result, turn and cost
 * limits, escalation, generation records, cuts and Setup Check.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
if ( ! function_exists( 'delete_post_meta' ) ) {
    function delete_post_meta( $post_id, $key, $value = '' ) {
        unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] );
        return true;
    }
}
if ( ! function_exists( 'add_meta_box' ) ) { function add_meta_box( $id, $title, $callback, $screen = null, $context = 'advanced', $priority = 'default' ) { return true; } }
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );

require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
require_once __DIR__ . '/settings-sections-helper.php';

$failures = 0;
$checks   = 0;
function ro_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$O = 'PressHub_AI_Research_Orchestrator';
$S = 'PressHub_AI_Settings_Storage';
ro_check( 'orchestrator class exists', class_exists( $O ) );
if ( ! class_exists( $O ) ) {
    echo "ResearchOrchestratorTest: {$checks} checks, {$failures} failed.\n";
    exit( 1 );
}

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Token_Logger::create_table();
PressHub_AI_Audit_Logger::create_table();
PressHub_AI_Journalist_Questions::create_table();
$O::create_table();

function ro_gemini_ok( string $text ): array {
    return [
        'response' => [ 'code' => 200 ],
        'body'     => wp_json_encode( [
            'candidates'    => [ [ 'content' => [ 'parts' => [ [ 'text' => $text ] ] ], 'finishReason' => 'STOP' ] ],
            'usageMetadata' => [ 'promptTokenCount' => 200, 'candidatesTokenCount' => 80 ],
        ] ),
    ];
}

function ro_providers(): array {
    return [
        [ 'id' => 'gemini-main', 'type' => 'gemini', 'name' => 'Gemini', 'enabled' => true, 'api_key' => 'AIzaSyTESTKEY0000000000000000000000001', 'default_model' => 'gemini-2.5-pro', 'available_models' => [ 'gemini-2.5-pro', 'gemini-3.1-flash' ] ],
        [ 'id' => 'gemini-other', 'type' => 'gemini', 'name' => 'Other', 'enabled' => true, 'api_key' => 'AIzaSyOTHERKEY00000000000000000000001', 'default_model' => 'gemini-3.1-flash', 'available_models' => [ 'gemini-3.1-flash' ] ],
    ];
}

function ro_reset( array $over = [] ): void {
    global $wpdb, $O;
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_configured_providers' => ro_providers(),
        'presshub_ai_research_articles_enabled' => 1,
        'presshub_ai_research_orchestrator_provider' => 'gemini-main',
        'presshub_ai_research_orchestrator_model' => 'gemini-2.5-pro',
    ], $over );
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['CAPTURE_FILTER'] = null;
    $wpdb->tables['wp_presshub_research_orchestrator_results'] = [];
    $wpdb->tables['wp_presshub_ai_generation_records'] = [];
    $wpdb->tables['wp_presshub_ai_token_logs'] = [];
    $wpdb->tables['wp_presshub_ai_audit_logs'] = [];
    $wpdb->auto_increments['wp_presshub_research_orchestrator_results'] = 0;
    $wpdb->auto_increments['wp_presshub_ai_generation_records'] = 0;
    delete_option( $O::DAY_COST_OPTION );
    delete_option( $O::NOTICES_OPTION );
    update_option( $O::DB_VERSION_OPTION, $O::DB_VERSION );
}

// ---------------------------------------------------------------------
// 1. Settings, model row, prompt asset.
// ---------------------------------------------------------------------
ro_reset();
$settings = [
    'presshub_ai_research_orchestrator_max_turns_per_article' => [ 20, 1, 60, 'sanitize_research_orchestrator_max_turns_per_article', 'get_research_orchestrator_max_turns_per_article' ],
    'presshub_ai_research_orchestrator_max_turns_per_round'   => [ 8, 1, 30, 'sanitize_research_orchestrator_max_turns_per_round', 'get_research_orchestrator_max_turns_per_round' ],
    'presshub_ai_research_max_cost_per_article'               => [ 5.0, 0.0, 100.0, 'sanitize_research_max_cost_per_article', 'get_research_max_cost_per_article' ],
    'presshub_ai_research_max_cost_per_day'                   => [ 50.0, 0.0, 1000.0, 'sanitize_research_max_cost_per_day', 'get_research_max_cost_per_day' ],
];
foreach ( $settings as $key => [ $default, $min, $max, $san, $get ] ) {
    $entry = PressHub_Settings_Registry::all()[ $key ] ?? null;
    ro_check( "setting {$key} registered/active/rendered/default", is_array( $entry ) && 'active' === $entry['status'] && ! empty( $entry['rendered'] ) && $entry['default'] === $default );
    ro_check( "setting {$key} belongs to Daily Briefing", 'daily-briefing' === PressHub_Settings_Sections::section_of( $key ) );
    ro_check( "setting {$key} clamp min/max/default", $min == $S::$san( -5 ) && $max == $S::$san( 99999 ) && $default == $S::$san( 'abc' ) && $default == $S::$get() );
}
$daily = presshub_test_render_section( 'daily-briefing' );
foreach ( array_keys( $settings ) as $key ) {
    ro_check( "section renders {$key}", false !== strpos( $daily, 'name="' . $key . '"' ) );
}
ro_check( 'cost sanitizers clamp and round to 2 decimals', 5.01 === $S::sanitize_research_max_cost_per_article( '5.006' ) && 50.0 === $S::sanitize_research_max_cost_per_day( '50' ) && 0.0 === $S::sanitize_research_max_cost_per_article( -3 ) );

$rows = PressHub_Model_Tasks::rows();
$row  = $rows['research_orchestrator'] ?? null;
ro_check( 'orchestrator model row exists with own provider/model and no same_as', is_array( $row ) && 'presshub_ai_research_orchestrator_provider' === $row['provider'] && 'presshub_ai_research_orchestrator_model' === $row['model'] && 'research_orchestrator' === $row['module'] && empty( $row['same_as'] ) );
ro_check( 'orchestrator model option registered', isset( PressHub_Model_Tasks::MODEL_OPTIONS['presshub_ai_research_orchestrator_model'] ) && 'text' === PressHub_Model_Tasks::MODEL_OPTIONS['presshub_ai_research_orchestrator_model'] );
ro_check( 'orchestrator is not a same_as child in the API client', ! isset( PressHub_AI_API_Client::MODULE_SAME_AS['research_orchestrator'] ) );
ro_check( 'orchestrator prompt asset exists and demands summary/open_tool_result/ask_editors', is_readable( dirname( __DIR__ ) . '/assets/prompts/research/orchestrator.txt' ) && false !== strpos( $O::system_prompt(), 'open_tool_result' ) && false !== strpos( $O::system_prompt(), 'ask_editors' ) );
ro_check( '#502 B orchestrator prompt says human_answers guidance is not a citable source', false !== strpos( $O::system_prompt(), 'human_answers' ) && false !== stripos( $O::system_prompt(), 'never a citable source' ) );
ro_check( 'orchestrator generation kind registered/labelled', in_array( 'research_orchestrator', PressHub_AI_Generation_Recorder::KINDS, true ) && 'Research orchestrator' === PressHub_AI_Generation_Inspector::kind_label( 'research_orchestrator' ) );

// ---------------------------------------------------------------------
// 2. Setup Check blocks missing/invalid/unpriced model; clears when valid.
// ---------------------------------------------------------------------
ro_reset();
unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_provider'] );
$texts = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
ro_check( 'Setup Check reports missing orchestrator provider when research articles are on', false !== stripos( $texts, 'Research Orchestrator cannot run' ) && false !== stripos( $texts, 'no provider' ) );
$p = PressHub_Setup_Check::problems();
$hit = null;
foreach ( $p as $item ) { if ( false !== stripos( (string) ( $item['text'] ?? '' ), 'Research Orchestrator' ) ) { $hit = $item; break; } }
ro_check( 'Setup Check orchestrator problem links to its model row', is_array( $hit ) && false !== strpos( (string) ( $hit['url'] ?? '' ), 'model-research-orchestrator' ) && '' !== (string) ( $hit['link'] ?? '' ) );
// #493: no model override -> the validated provider's default_model is used,
// the same model the AI models row shows and the API client resolves.
ro_reset( [ 'presshub_ai_research_orchestrator_model' => '' ] );
$cfg          = $O::configuration();
$resolved_row = PressHub_Model_Tasks::resolve( 'research_orchestrator' );
$resolved_api = PressHub_AI_API_Client::resolve_module_config( 'research_orchestrator', true );
ro_check( 'provider default model resolves for the orchestrator and clears Setup Check', is_array( $cfg ) && 'gemini-2.5-pro' === ( $cfg['model'] ?? '' ) && 'gemini-main' === ( $cfg['provider'] ?? '' ) && '' === $O::setup_problem() );
ro_check( 'orchestrator row, configuration and API client agree on the provider default model', is_array( $cfg ) && 'gemini-2.5-pro' === ( $resolved_row['model'] ?? '' ) && ( $resolved_api['model'] ?? '' ) === ( $cfg['model'] ?? '' ) );

// A "models/" prefix on the provider default is normalized like the row/API client.
ro_reset( [ 'presshub_ai_research_orchestrator_model' => '' ] );
$GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'][0]['default_model'] = 'models/gemini-2.5-pro';
$cfg = $O::configuration();
ro_check( 'provider default model with a models/ prefix resolves normalized', is_array( $cfg ) && 'gemini-2.5-pro' === ( $cfg['model'] ?? '' ) && '' === $O::setup_problem() );

// An explicit orchestrator model still wins over the provider default.
ro_reset( [ 'presshub_ai_research_orchestrator_model' => 'gemini-3.1-flash-lite' ] );
$cfg = $O::configuration();
ro_check( 'explicit orchestrator model override wins over the provider default', is_array( $cfg ) && 'gemini-3.1-flash-lite' === ( $cfg['model'] ?? '' ) && PressHub_Model_Tasks::resolve( 'research_orchestrator' )['model'] === ( $cfg['model'] ?? '' ) && '' === $O::setup_problem() );

// A provider-specific model override (presshub_ai_model_<provider id>) matches the row/API client too.
ro_reset( [ 'presshub_ai_research_orchestrator_model' => '' ] );
$GLOBALS['OPTIONS_STORE']['presshub_ai_model_gemini-main'] = 'gemini-3.1-flash-lite';
$cfg = $O::configuration();
ro_check( 'provider-id model override matches the row and API client', is_array( $cfg ) && 'gemini-3.1-flash-lite' === ( $cfg['model'] ?? '' ) && PressHub_Model_Tasks::resolve( 'research_orchestrator' )['model'] === ( $cfg['model'] ?? '' ) );

// An unpriced resolved provider-default model still fails loudly.
ro_reset( [ 'presshub_ai_research_orchestrator_model' => '' ] );
$GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'][0]['default_model'] = 'gemini-unpriced-test';
$cfg = $O::configuration();
ro_check( 'unpriced orchestrator model fails loudly', is_wp_error( $cfg ) && 'research_orchestrator_model_unpriced' === $cfg->get_error_code() && false !== strpos( $cfg->get_error_message(), 'gemini-unpriced-test' ) );

// Neither an override nor an effective provider default: still missing, and
// no borrow from another task's model or the other enabled provider.
ro_reset( [ 'presshub_ai_research_orchestrator_model' => '' ] );
$GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'][0]['default_model'] = 'models/';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model'] = 'gemini-3.1-flash';
$cfg   = $O::configuration();
$setup = $O::setup_problem();
ro_check( 'resolve_model returns empty with no override and an empty provider default', method_exists( $O, 'resolve_model' ) && '' === $O::resolve_model( [ 'id' => 'gemini-main', 'type' => 'gemini', 'default_model' => '' ] ) );
ro_check( 'empty provider default still reports missing orchestrator model (no borrow)', is_wp_error( $cfg ) && 'research_orchestrator_model_missing' === $cfg->get_error_code() && false !== stripos( $setup, 'no model chosen' ) && false === strpos( $setup, 'gemini-3.1-flash' ) );
ro_check( 'empty effective model keeps row and configuration in agreement', '' === (string) ( PressHub_Model_Tasks::resolve( 'research_orchestrator' )['model'] ?? '' ) );

// Explicit override valid / unpriced / disabled provider guards remain.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_model'] = 'gemini-2.5-pro';
ro_check( 'valid own frontier model clears orchestrator Setup Check', '' === $O::setup_problem() && is_array( $O::configuration() ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_model'] = 'gemini-unpriced-test';
ro_check( 'unpriced explicit orchestrator model fails loudly', is_wp_error( $O::configuration() ) && 'research_orchestrator_model_unpriced' === $O::configuration()->get_error_code() );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_model'] = 'gemini-2.5-pro';
$GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'][0]['enabled'] = false;
ro_check( 'disabled orchestrator provider fails loudly (no fallback to other provider)', is_wp_error( $O::configuration() ) && 'research_orchestrator_provider_disabled' === $O::configuration()->get_error_code() );

// #496: a provider default of gemini-4-helium carries Google's published list price,
// so Setup Check clears for the administrator's provider-default setup.
ro_reset( [ 'presshub_ai_research_orchestrator_model' => '' ] );
$GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'][0]['default_model'] = 'gemini-4-helium';
$cfg = $O::configuration();
ro_check( 'gemini-4-helium is priced and clears orchestrator Setup Check', is_array( $cfg ) && 'gemini-4-helium' === ( $cfg['model'] ?? '' ) && '' === $O::setup_problem() );

// A Gemini model with no published price fails Setup Check instead of borrowing a family guess.
ro_reset( [ 'presshub_ai_research_orchestrator_model' => '' ] );
$GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'][0]['default_model'] = 'gemini-3.1-flash';
$cfg   = $O::configuration();
$setup = $O::setup_problem();
ro_check( 'known no-price Gemini model fails Setup Check instead of a family guess', is_wp_error( $cfg ) && 'research_orchestrator_model_unpriced' === $cfg->get_error_code() && false !== strpos( $setup, 'has no price' ) );

// ---------------------------------------------------------------------
// 3. Result store and loop: summary without payload, open_tool_result.
// ---------------------------------------------------------------------
ro_reset();
$O::store_result( 'result:77:1:1:1', 'test_tool', [ 'full' => 'BIG_PAYLOAD_SECRET', 'n' => 2 ], 'test_tool: ok' );
$r = $O::get_result( 'result:77:1:1:1', 0 );
ro_check( 'stored full payload can be opened by result id', is_array( $r ) && 'BIG_PAYLOAD_SECRET' === ( $r['payload']['full'] ?? '' ) && 'test_tool: ok' === ( $r['summary'] ?? '' ) );
ro_check( 'missing result id returns a visible error', is_wp_error( $O::get_result( 'result:nope' ) ) );
$GLOBALS['GET_POSTS_RESULT'] = [];
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$GLOBALS['POST_META_STORE'][77] = [];
add_filter( 'presshub_ai_research_orchestrator_tools', static function ( $tools ) {
    $tools['test_echo'] = [
        'label' => 'Echo', 'description' => 'Echo test tool', 'cost_class' => 'deterministic', 'required' => [ 'value' ],
        'call' => static function ( array $args ) {
            return [ 'echo' => (string) ( $args['value'] ?? '' ), 'secret_payload' => 'BIG_PAYLOAD_ONLY_IN_STORE' ];
        },
    ];
    return $tools;
} );
$O::clear_all_results();
$captured_views = [];
$decisions = 0;
$run = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Write one article', 'topic_key' => 'roads', 'state' => [ 'headline' => 'Test' ] ],
    [ 'decide' => static function ( array $view ) use ( &$captured_views, &$decisions ) {
        $captured_views[] = $view;
        $decisions++;
        if ( 1 === $decisions ) {
            return [ 'decision' => 'continue', 'reason' => 'echo first', 'assignment' => [ 'tool' => 'test_echo', 'reason' => 'test', 'args' => [ 'value' => 'alpha' ] ] ];
        }
        if ( 2 === $decisions ) {
            return [ 'decision' => 'continue', 'reason' => 'need full payload', 'assignment' => [ 'tool' => 'open_tool_result', 'reason' => 'read full', 'args' => [ 'result_id' => $view['summaries'][0]['result_id'] ?? '' ] ] ];
        }
        return [ 'decision' => 'ready', 'reason' => 'draft ready', 'issues' => [], 'open_doubts' => [] ];
    } ]
);
ro_check( 'loop stops at ready after tool + open_tool_result + ready', is_array( $run ) && 'ready' === ( $run['status'] ?? '' ) && 3 === (int) ( $run['usage']['article_turns'] ?? 0 ) && 3 === (int) ( $run['usage']['round_turns'] ?? 0 ) );
ro_check( 'first decision view has no summaries', isset( $captured_views[0] ) && empty( $captured_views[0]['summaries'] ) && empty( $captured_views[0]['opened_payloads'] ) );
ro_check( 'second view has only the short summary, never the full payload', isset( $captured_views[1] ) && 1 === count( $captured_views[1]['summaries'] ) && false !== strpos( (string) $captured_views[1]['summaries'][0]['summary'], 'test_echo: ok' ) && false === strpos( (string) wp_json_encode( $captured_views[1] ), 'BIG_PAYLOAD_ONLY_IN_STORE' ) );
ro_check( 'third view has the opened full payload after open_tool_result', isset( $captured_views[2]['opened_payloads'] ) && 1 === count( $captured_views[2]['opened_payloads'] ) && in_array( 'BIG_PAYLOAD_ONLY_IN_STORE', array_column( $captured_views[2]['opened_payloads'], 'secret_payload' ), true ) );
$stored = $O::get_result( (string) ( $run['summaries'][0]['result_id'] ?? '' ), 77 );
ro_check( 'loop stored full payload separately from the summary and opened it by result id', is_array( $stored ) && 'BIG_PAYLOAD_ONLY_IN_STORE' === ( $stored['payload']['secret_payload'] ?? '' ) && ! empty( $run['opened'] ) );
ro_check( 'open_tool_result is audited', ! empty( $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] ?? [] ) && false !== strpos( (string) wp_json_encode( $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] ), 'research_orchestrator_tool_result_opened' ) );
ro_check( 'tool calls are audited', false !== strpos( (string) wp_json_encode( $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] ), 'research_orchestrator' ) );

// ---------------------------------------------------------------------
// 4. Turn limits per article and per round, escalation notice + question.
// ---------------------------------------------------------------------
ro_reset();
add_filter( 'presshub_ai_research_orchestrator_tools', static function ( $tools ) { return $tools; } );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 2;
$GLOBALS['POST_META_STORE'][77] = [];
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$run = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Loop forever', 'topic_key' => 'roads' ],
    [ 'decide' => static function ( array $view ) {
        return [ 'decision' => 'continue', 'reason' => 'keep looping', 'assignment' => [ 'tool' => 'test_echo', 'reason' => 'again', 'args' => [ 'value' => 'x' ] ] ];
    } ]
);
ro_check( 'per-article turn limit stops and escalates to editors', 'needs_editors' === ( $run['status'] ?? '' ) && 'max_turns_per_article' === ( $run['reason_code'] ?? '' ) && 2 === (int) ( $run['usage']['article_turns'] ?? 0 ) && 2 === (int) ( $run['usage']['round_turns'] ?? 0 ) );
$notice = get_post_meta( 77, $O::NOTICE_META, true );
ro_check( 'turn limit stores an editor notice with limits and message', is_array( $notice ) && 'max_turns_per_article' === ( $notice['code'] ?? '' ) && false !== strpos( (string) ( $notice['message'] ?? '' ), 'turn limit' ) && ! empty( $O::notices() ) );
ro_check( 'turn limit audit event recorded', false !== strpos( (string) wp_json_encode( $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] ?? [] ), 'research_orchestrator_escalated' ) );

ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 10;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round'] = 2;
$GLOBALS['POST_META_STORE'][77] = [];
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$run = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 2, 'goal' => 'Round loop', 'topic_key' => 'roads' ],
    [ 'decide' => static function () {
        return [ 'decision' => 'continue', 'reason' => 'again', 'assignment' => [ 'tool' => 'test_echo', 'reason' => 'again', 'args' => [ 'value' => 'x' ] ] ];
    } ]
);
ro_check( 'per-round turn limit stops separately from per-article', 'needs_editors' === ( $run['status'] ?? '' ) && 'max_turns_per_round' === ( $run['reason_code'] ?? '' ) && 2 === (int) ( $run['usage']['round_turns'] ?? 0 ) && 2 === (int) ( $run['usage']['article_turns'] ?? 0 ) );
// #502 B: extra_turns from CONTINUE raises the article limit by exactly max_turns_per_round; without it the run stops.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 2;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round'] = 2;
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
update_post_meta( 77, $O::USAGE_META, [ 'article_turns' => 2, 'round' => 2, 'round_turns' => 0, 'round_searches' => 0, 'extra_turns' => 2, 'cost_article_usd' => 0.1 ] );
$extra_calls = 0;
$run = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 2, 'goal' => 'Extra turns', 'topic_key' => 'roads' ],
    [ 'decide' => static function () use ( &$extra_calls ) {
        $extra_calls++;
        return [ 'decision' => 'continue', 'reason' => 'extra turn', 'assignment' => [ 'tool' => 'test_echo', 'reason' => 'again', 'args' => [ 'value' => 'x' ] ] ];
    } ]
);
ro_check( '#502 B extra_turns allows exactly max_turns_per_round more productive turns before stopping', 'needs_editors' === ( $run['status'] ?? '' ) && 'max_turns_per_article' === ( $run['reason_code'] ?? '' ) && 2 === $extra_calls && 4 === (int) ( $run['usage']['article_turns'] ?? 0 ) && 2 === (int) ( $run['usage']['round_turns'] ?? 0 ) );
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 2;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round'] = 2;
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
update_post_meta( 77, $O::USAGE_META, [ 'article_turns' => 2, 'round' => 2, 'round_turns' => 0, 'round_searches' => 0, 'extra_turns' => 0, 'cost_article_usd' => 0.1 ] );
$no_extra_calls = 0;
$run = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 2, 'goal' => 'No extra turns', 'topic_key' => 'roads' ],
    [ 'decide' => static function () use ( &$no_extra_calls ) {
        $no_extra_calls++;
        return [ 'decision' => 'continue', 'reason' => 'should not run', 'assignment' => [ 'tool' => 'test_echo', 'reason' => 'again', 'args' => [ 'value' => 'x' ] ] ];
    } ]
);
ro_check( '#502 B without CONTINUE extra_turns the run stops at the article limit with no more turns', 'needs_editors' === ( $run['status'] ?? '' ) && 'max_turns_per_article' === ( $run['reason_code'] ?? '' ) && 0 === $no_extra_calls && 2 === (int) ( $run['usage']['article_turns'] ?? 0 ) );

// 2× max-turns cap: grant_extra_turns clamps both article and same-round extensions at 2× base limits.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 4;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 3;
$GLOBALS['POSTS_STORE'][78] = [ 'ID' => 78, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Cap test', 'post_content' => '' ];
update_post_meta( 78, $O::USAGE_META, [ 'article_turns' => 3, 'round' => 1, 'round_turns' => 3, 'round_searches' => 0, 'extra_turns' => 0, 'extra_round_turns' => 0, 'cost_article_usd' => 0.0 ] );
$can_before = $O::can_authorize_extra_turns( 78, '2026-12-20', 'max_turns_per_round' );
$granted_1  = $O::grant_extra_turns( 78, '2026-12-20', 3, 1 );
$granted_2  = $O::grant_extra_turns( 78, '2026-12-20', 10, 1 );
$eff_cap    = $O::effective_turn_limits( $granted_2 );
ro_check( 'grant_extra_turns clamps article and same-round extensions at 2x base limits', true === $can_before && 3 === (int) $granted_1['extra_turns'] && 3 === (int) $granted_1['extra_round_turns'] && 4 === (int) $granted_2['extra_turns'] && 3 === (int) $granted_2['extra_round_turns'] && 8 === (int) $eff_cap['article_limit'] && 6 === (int) $eff_cap['round_limit'] );
// Even if meta stores extra_turns above base, effective limits and loop stop strictly at 2×.
update_post_meta( 78, $O::USAGE_META, [ 'article_turns' => 0, 'round' => 1, 'round_turns' => 3, 'round_searches' => 0, 'extra_turns' => 99, 'extra_round_turns' => 99, 'cost_article_usd' => 0.0 ] );
$cap_calls = 0;
$cap_run = $O::run(
    [ 'post_id' => 78, 'date' => '2026-12-20', 'round' => 1, 'goal' => '2x round cap', 'topic_key' => 'roads' ],
    [ 'decide' => static function () use ( &$cap_calls ) {
        $cap_calls++;
        return [ 'decision' => 'continue', 'reason' => 'push', 'assignment' => [ 'tool' => 'test_echo', 'reason' => 'push', 'args' => [ 'value' => 'x' ] ] ];
    } ]
);
$can_at_2x = $O::can_authorize_extra_turns( 78, '2026-12-20', 'max_turns_per_round' );
ro_check( 'orchestrator strictly caps authorized round turns at 2x base limit', 'needs_editors' === ( $cap_run['status'] ?? '' ) && 'max_turns_per_round' === ( $cap_run['reason_code'] ?? '' ) && 3 === $cap_calls && 6 === (int) ( $cap_run['usage']['round_turns'] ?? 0 ) && false === $can_at_2x );

// ---------------------------------------------------------------------
// 4b. #503: refused tool calls don't exhaust the round; round 1 drafts.
// ---------------------------------------------------------------------
ro_reset();
add_filter( 'presshub_ai_research_orchestrator_tools', static function ( $tools ) {
    $tools['test_refuse'] = [
        'label'       => 'Refused tool',
        'description' => 'A tool that always refuses (test).',
        'cost_class'  => 'deterministic',
        'required'    => [],
        'call'        => static function () {
            return new WP_Error( 'tool_refused', 'Refused by policy.' );
        },
    ];
    return $tools;
} );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round'] = 2;
$GLOBALS['POST_META_STORE'][77] = [];
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$refusing  = 0;
$decisions = 0;
$run = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Refused tool loop', 'topic_key' => 'roads' ],
    [ 'decide' => static function ( array $view ) use ( &$refusing, &$decisions ) {
        $decisions++;
        if ( $decisions <= 5 ) {
            $refusing++;
            return [ 'decision' => 'continue', 'reason' => 'try refused tool', 'assignment' => [ 'tool' => 'test_refuse', 'reason' => 'refused', 'args' => [] ] ];
        }
        return [ 'decision' => 'ready', 'reason' => 'draft ready', 'issues' => [], 'open_doubts' => [] ];
    } ]
);
ro_check( 'refused tool calls do not exhaust the round turn budget', is_array( $run ) && 'ready' === ( $run['status'] ?? '' ) && 5 === $refusing && 6 === $decisions && 1 === (int) ( $run['usage']['round_turns'] ?? 0 ) && 1 === (int) ( $run['usage']['article_turns'] ?? 0 ) );
$refused_summaries = array_values( array_filter( (array) ( $run['summaries'] ?? [] ), static function ( $s ) {
    return empty( $s['ok'] ) && false !== strpos( (string) ( $s['error'] ?? '' ), 'Refused by policy.' );
} ) );
ro_check( 'refused tool results stay visible in summaries and events', 5 === count( $refused_summaries ) && 5 === count( array_filter( (array) ( $run['events'] ?? [] ), static function ( $e ) {
    return ! empty( $e['blocked'] );
} ) ) );

// Approval-round search guidance setting does not refuse searches.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round'] = 4;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_round_max_searches'] = 1;
$GLOBALS['GET_POSTS_RESULT'] = [];
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$search_decisions = 0;
$run = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Approval search limit', 'topic_key' => 'roads', 'is_approval_round' => true ],
    [ 'decide' => static function () use ( &$search_decisions ) {
        $search_decisions++;
        if ( $search_decisions <= 2 ) {
            return [ 'decision' => 'continue', 'reason' => 'search', 'assignment' => [ 'tool' => 'archive_search', 'reason' => 'need sources', 'args' => [ 'query' => 'roads' ] ] ];
        }
        return [ 'decision' => 'ready', 'reason' => 'done', 'issues' => [], 'open_doubts' => [] ];
    } ]
);
ro_check( 'approval-round search guidance does not refuse the second search', is_array( $run ) && 'ready' === ( $run['status'] ?? '' ) && 3 === $search_decisions && 3 === (int) ( $run['usage']['round_turns'] ?? 0 ) && 2 === (int) ( $run['usage']['round_searches'] ?? 0 ) && false === stripos( wp_json_encode( $run['summaries'] ?? [] ), 'search limit' ) );

// Round 1 with a real request/evidence pack drafts before the turn limit.
$draft_req = PressHub_AI_Journalist_Research_Profile::sample_work_request();
$draft_article = static function ( array $req ): string {
    $sources = (array) ( $req['verified_sources'] ?? [] );
    $p = 'Η δημοτική αρχή ανακοίνωσε την Τρίτη νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πρωτεύουσας, με στόχο την αποσυμφόρηση των κεντρικών οδικών αξόνων και τη βελτίωση της ασφάλειας πεζών και ποδηλάτων. ';
    $p .= 'Σύμφωνα με την επίσημη ενημέρωση, τα έργα θα εκτελεστούν σε φάσεις και θα διαρκέσουν αρκετές εβδομάδες, ενώ οι αρμόδιες υπηρεσίες θα ενημερώνουν καθημερινά το κοινό για τις αλλαγές στη διαδρομή των λεωφορείων. ';
    $p .= 'Τοπικοί φορείς ζητούν διαφάνεια και έγκαιρη ενημέρωση των πολιτών, ενώ οι έμποροι της περιοχής εκφράζουν ανησυχία για τον αντίκτυπο στην κίνηση πελατών. ';
    $body = '';
    foreach ( [ 'Νέες κυκλοφοριακές ρυθμίσεις', 'Αντιδράσεις κατοίκων' ] as $i => $heading ) {
        $src  = $sources[ $i ] ?? $sources[0];
        $body .= '<h2>' . $heading . '</h2><p>' . str_repeat( $p, 2 ) . ' <a href="' . esc_url( (string) ( $src['url'] ?? '' ) ) . '">' . esc_html( (string) ( $src['title'] ?? '' ) ) . '</a>.</p>';
    }
    return wp_json_encode( [
        'headline'   => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο',
        'summary'    => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με φάσεις έργων και αλλαγές στα λεωφορεία.',
        'body'       => '<p>' . str_repeat( $p, 3 ) . '</p>' . $body,
        'source_ids' => array_column( $sources, 'id' ),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
};
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round'] = 8;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider'] = 'gemini-main';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model'] = 'gemini-2.5-pro';
$GLOBALS['POST_META_STORE'][77] = [];
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$writer_requests = [];
$ro_fc_ok = wp_json_encode( [ 'summary' => 'Verified.', 'ledger' => [] ] );
$ro_lr_ok = wp_json_encode( [ 'risk' => 'low', 'has_allegation' => false, 'right_of_reply_status' => 'not_applicable', 'summary' => 'OK.', 'recommend_human_review' => false, 'findings' => [] ] );
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) use ( &$writer_requests, $draft_req, $draft_article, $ro_fc_ok, $ro_lr_ok ) {
    $idx = count( $writer_requests );
    $writer_requests[] = $args;
    if ( 1 === $idx ) { return ro_gemini_ok( $ro_fc_ok ); }
    if ( 2 === $idx ) { return ro_gemini_ok( $ro_lr_ok ); }
    return ro_gemini_ok( $draft_article( $draft_req ) );
};
$round_calls = 0;
$run = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Draft in round 1', 'topic_key' => 'sample-road-changes', 'request' => $draft_req, 'draft' => null ],
    [ 'decide' => static function () use ( &$round_calls ) {
        $round_calls++;
        return [ 'decision' => 'continue', 'reason' => 'keep investigating', 'assignment' => [ 'tool' => 'test_echo', 'reason' => 'more', 'args' => [ 'value' => 'x' ] ] ];
    } ]
);
$forced_draft = $run['draft'] ?? null;
ro_check( 'round 1 drafts with the evidence before the turn limit is reached', is_array( $run ) && 'ready' === ( $run['status'] ?? '' ) && 6 === $round_calls && 8 === (int) ( $run['usage']['round_turns'] ?? 0 ) && 8 === (int) ( $run['usage']['article_turns'] ?? 0 ) && is_array( $forced_draft ) && '' !== (string) ( $forced_draft['headline'] ?? '' ) && false !== strpos( (string) ( $forced_draft['full_html'] ?? '' ), '<h2>Πηγές</h2>' ) );
ro_check( 'the round-1 forced draft runs the writer role and logs a forced_draft event', 3 === count( $writer_requests ) && 1 === count( array_filter( (array) ( $run['events'] ?? [] ), static function ( $e ) {
    return 'forced_draft' === (string) ( $e['decision'] ?? '' );
} ) ) && ! is_array( get_post_meta( 77, $O::NOTICE_META, true ) ) );
$orchestrator_writer_args = isset( $writer_requests[0][1] ) && is_array( $writer_requests[0][1] ) ? $writer_requests[0][1] : $writer_requests[0];
$orchestrator_writer_body = json_decode( (string) ( $orchestrator_writer_args['body'] ?? '{}' ), true );
$orchestrator_writer_system = (string) ( $orchestrator_writer_body['systemInstruction']['parts'][0]['text'] ?? '' );
ro_check( 'the writer prompt sent to the model names the heading tags (h2 and h3)', false !== strpos( $orchestrator_writer_system, '<h2>' ) && false !== strpos( $orchestrator_writer_system, '<h3>' ) && false !== strpos( $orchestrator_writer_system, '<p>' ) );

// A model that only calls a refused tool is capped by code and still reaches a draft.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round'] = 8;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider'] = 'gemini-main';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model'] = 'gemini-2.5-pro';
$GLOBALS['POST_META_STORE'][77] = [];
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$blocked_writer_requests = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) use ( &$blocked_writer_requests, $draft_req, $draft_article, $ro_fc_ok, $ro_lr_ok ) {
    $idx = count( $blocked_writer_requests );
    $blocked_writer_requests[] = $args;
    if ( 1 === $idx ) { return ro_gemini_ok( $ro_fc_ok ); }
    if ( 2 === $idx ) { return ro_gemini_ok( $ro_lr_ok ); }
    return ro_gemini_ok( $draft_article( $draft_req ) );
};
$refused_attempts = 0;
$run = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Always refused', 'topic_key' => 'sample-road-changes', 'request' => $draft_req, 'draft' => null ],
    [ 'decide' => static function () use ( &$refused_attempts ) {
        $refused_attempts++;
        if ( $refused_attempts > 25 ) {
            return [ 'decision' => 'ready', 'reason' => 'late ready', 'issues' => [], 'open_doubts' => [] ];
        }
        return [ 'decision' => 'continue', 'reason' => 'keep calling refused tool', 'assignment' => [ 'tool' => 'test_refuse', 'reason' => 'refused', 'args' => [] ] ];
    } ]
);
ro_check( 'a model that keeps calling a refused tool is capped and round 1 still drafts with the evidence', is_array( $run ) && 'ready' === ( $run['status'] ?? '' ) && $O::MAX_BLOCKED_TOOL_CALLS === $refused_attempts && 2 === (int) ( $run['usage']['round_turns'] ?? 0 ) && 3 === count( $blocked_writer_requests ) && is_array( $run['draft'] ?? null ) && ! is_array( get_post_meta( 77, $O::NOTICE_META, true ) ) );

// The per-round limit itself (max 1 turn) still drafts in round 1 instead of escalating.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round'] = 1;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider'] = 'gemini-main';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model'] = 'gemini-2.5-pro';
$GLOBALS['POST_META_STORE'][77] = [];
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$limit_writer_requests = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) use ( &$limit_writer_requests, $draft_req, $draft_article, $ro_fc_ok, $ro_lr_ok ) {
    $idx = count( $limit_writer_requests );
    $limit_writer_requests[] = $args;
    if ( 1 === $idx ) { return ro_gemini_ok( $ro_fc_ok ); }
    if ( 2 === $idx ) { return ro_gemini_ok( $ro_lr_ok ); }
    return ro_gemini_ok( $draft_article( $draft_req ) );
};
$limit_calls = 0;
$run = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'One turn limit', 'topic_key' => 'sample-road-changes', 'request' => $draft_req, 'draft' => null ],
    [ 'decide' => static function () use ( &$limit_calls ) {
        $limit_calls++;
        return [ 'decision' => 'continue', 'reason' => 'one tool turn', 'assignment' => [ 'tool' => 'test_echo', 'reason' => 'more', 'args' => [ 'value' => 'x' ] ] ];
    } ]
);
ro_check( 'the round-1 per-round limit still drafts with the writer instead of escalating', is_array( $run ) && 'ready' === ( $run['status'] ?? '' ) && 1 === $limit_calls && 3 === (int) ( $run['usage']['round_turns'] ?? 0 ) && 3 === count( $limit_writer_requests ) && is_array( $run['draft'] ?? null ) && ! is_array( get_post_meta( 77, $O::NOTICE_META, true ) ) );

// ---------------------------------------------------------------------
// 5. Cost limits per article and per day.
// ---------------------------------------------------------------------
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_cost_per_article'] = 1.5;
$GLOBALS['POST_META_STORE'][77] = [];
$O::record_cost( 77, '2026-12-20', 1.5, 1 );
$called = 0;
$run = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Costly', 'topic_key' => 'roads' ],
    [ 'decide' => static function () use ( &$called ) { $called++; return [ 'decision' => 'ready', 'reason' => 'no' ]; } ]
);
ro_check( 'per-article cost limit stops before another turn and escalates', 'needs_editors' === ( $run['status'] ?? '' ) && 'max_cost_per_article' === ( $run['reason_code'] ?? '' ) && 0 === $called && 1.5 === (float) ( $run['usage']['cost_article_usd'] ?? 0 ) );
ro_check( 'cost limit notice records USD usage', false !== stripos( (string) ( $run['notice']['message'] ?? '' ), '$1.50' ) );

ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_cost_per_article'] = 100.0;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_cost_per_day'] = 10.0;
$GLOBALS['POST_META_STORE'][77] = [];
$O::record_cost( 78, '2026-12-20', 10.0, 1 );
$called = 0;
$run = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Daily costly', 'topic_key' => 'roads' ],
    [ 'decide' => static function () use ( &$called ) { $called++; return [ 'decision' => 'ready', 'reason' => 'no' ]; } ]
);
ro_check( 'per-day cost limit stops before another turn and escalates', 'needs_editors' === ( $run['status'] ?? '' ) && 'max_cost_per_day' === ( $run['reason_code'] ?? '' ) && 0 === $called && 10.0 === (float) ( $run['usage']['cost_day_usd'] ?? 0 ) );
ro_check( 'cost ledger is per day', 10.0 === (float) ( $O::usage( 77, '2026-12-20', 1 )['cost_day_usd'] ?? 0 ) && 0.0 === (float) ( $O::usage( 77, '2026-12-21', 1 )['cost_day_usd'] ?? 0 ) );

// ---------------------------------------------------------------------
// 6. Stuck/unsure escalation, invalid plan, config failure, purge.
// ---------------------------------------------------------------------
ro_reset();
$GLOBALS['POST_META_STORE'][77] = [];
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$run = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Unsure', 'topic_key' => 'roads' ],
    [ 'decide' => static function ( array $view ) {
        return [ 'decision' => 'ask_editors', 'reason' => 'I cannot verify the pension figure from a public source.', 'issues' => [ 'Pension figure unsupported' ], 'open_doubts' => [ 'Which official table?' ] ];
    } ]
);
ro_check( 'ask_editors stops with issues, doubts and editor notice', 'needs_editors' === ( $run['status'] ?? '' ) && 'stuck_or_unsure' === ( $run['reason_code'] ?? '' ) && in_array( 'Pension figure unsupported', (array) ( $run['notice']['details']['issues'] ?? [] ), true ) && in_array( 'Which official table?', (array) ( $run['notice']['details']['open_doubts'] ?? [] ), true ) );
$n = get_post_meta( 77, $O::NOTICE_META, true );
ro_check( 'stuck notice stored with human-readable message', is_array( $n ) && false !== strpos( (string) ( $n['message'] ?? '' ), 'cannot verify the pension figure' ) );

ro_reset();
$GLOBALS['POST_META_STORE'][77] = [];
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$n_calls = 0;
$run = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Bad JSON', 'topic_key' => 'roads' ],
    [ 'decide' => static function () use ( &$n_calls ) { $n_calls++; return [ 'decision' => 'not_allowed', 'reason' => 'bad' ]; } ]
);
ro_check( 'invalid plan gets one repair retry then stops loudly', 2 === $n_calls && 'needs_editors' === ( $run['status'] ?? '' ) && 'invalid_plan' === ( $run['reason_code'] ?? '' ) && 0 === (int) ( $run['usage']['article_turns'] ?? -1 ) && 0 === (int) ( $run['usage']['round_turns'] ?? -1 ) );

ro_reset();
delete_option( 'presshub_ai_research_orchestrator_provider' );
$res = $O::run( [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'No model' ], [ 'decide' => static function () { return [ 'decision' => 'ready', 'reason' => 'should not run' ]; } ] );
ro_check( 'missing orchestrator config returns WP_Error without fallback or write', is_wp_error( $res ) && 'research_orchestrator_provider_missing' === $res->get_error_code() );
$GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'] = ro_providers();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_provider'] = 'gemini-main';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_model'] = 'gemini-2.5-pro';
$O::store_result( 'result:purge:1', 'test_echo', [ 'x' => 1 ], 'summary', [ 'post_id' => 77 ] );
$O::purge_post_results( 77 );
ro_check( 'deleting/purging an article removes its stored tool results', is_wp_error( $O::get_result( 'result:purge:1', 77 ) ) );

// ---------------------------------------------------------------------
// 7. Real orchestrator model call records generation record (no silent fallback).
// ---------------------------------------------------------------------
ro_reset();
$GLOBALS['POST_META_STORE'][77] = [];
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) {
    $captured = is_array( $args ) && isset( $args[1] ) ? $args[1] : $args;
    $captured['url'] = is_array( $args ) ? (string) ( $args[0] ?? '' ) : '';
    $GLOBALS['RO_REQUESTS'][] = $captured;
    $next = array_shift( $GLOBALS['RO_QUEUE'] );
    if ( $next instanceof WP_Error ) { return $next; }
    return ro_gemini_ok( (string) $next );
};
$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']   = [ wp_json_encode( [ 'decision' => 'ready', 'reason' => 'checks passed', 'issues' => [], 'open_doubts' => [] ], JSON_UNESCAPED_UNICODE ), wp_json_encode( [ 'decision' => 'ready', 'reason' => 'checks passed', 'issues' => [], 'open_doubts' => [] ], JSON_UNESCAPED_UNICODE ) ];
$run = $O::run( [ 'post_id' => 77, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Model call', 'topic_key' => 'roads' ] );
ro_check( 'default loop calls the frontier orchestrator model and stops ready', is_array( $run ) && 'ready' === ( $run['status'] ?? '' ) && 1 === count( $GLOBALS['RO_REQUESTS'] ) );
$recs = $GLOBALS['wpdb']->tables['wp_presshub_ai_generation_records'] ?? [];
$found = null;
foreach ( $recs as $rec ) { if ( 'research_orchestrator' === ( $rec['kind'] ?? '' ) ) { $found = $rec; break; } }
$found_cfg = is_array( $found ) ? json_decode( (string) ( $found['config_json'] ?? '{}' ), true ) : [];
ro_check( 'orchestrator call stored as research_orchestrator generation record with own module/source', is_array( $found ) && 'research_orchestrator' === ( $found_cfg['module'] ?? '' ) && false !== strpos( (string) ( $found_cfg['provider_source'] ?? '' ), 'module_option' ) && 'success' === ( $found['status'] ?? '' ) && '' !== (string) ( $found['user_prompt'] ?? '' ) );
$req_url = (string) ( $GLOBALS['RO_REQUESTS'][0]['url'] ?? '' );
ro_check( 'model call sent the orchestrator system/user prompt to the configured frontier provider', false !== strpos( $req_url, 'gemini' ) && false !== strpos( (string) wp_json_encode( $GLOBALS['RO_REQUESTS'][0] ), 'open_tool_result' ) );
$tlogs = $GLOBALS['wpdb']->tables['wp_presshub_ai_token_logs'] ?? [];
$found_log = null;
foreach ( $tlogs as $row ) { if ( 'research_orchestrator' === ( $row['action_trigger'] ?? '' ) ) { $found_log = $row; break; } }
ro_check( 'orchestrator token log uses the research_orchestrator action and priced model', is_array( $found_log ) && 'gemini-2.5-pro' === ( $found_log['model'] ?? '' ) );

// ---------------------------------------------------------------------
// #475 (S2c) & #633: Approval-round comment handling in prompt space,
// search guidance, loop caps, and report-back.
// ---------------------------------------------------------------------
ro_reset();
$sorted = $O::sort_approval_comments( [
    [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Tighten the intro paragraph and fix tone.' ],
    [ 'comment_id' => 'c2', 'approvers' => [ 10 ], 'text' => 'Search for the 2025 Eurostat report on Cyprus.' ],
    [ 'comment_id' => 'c3', 'approvers' => [ 9 ], 'text' => 'The article makes a claim without a source — please check the dossier and do not invent motives.' ],
] );
ro_check(
    'sort_approval_comments passes all non-empty comments through without regex cannot_do blocking',
    3 === count( $sorted )
        && 'comment' === ( $sorted[0]['kind'] ?? '' )
        && 'comment' === ( $sorted[1]['kind'] ?? '' )
        && 'comment' === ( $sorted[2]['kind'] ?? '' )
        && '' === ( $sorted[2]['reason'] ?? 'nonempty' )
);

$GLOBALS['OPTIONS_STORE']['presshub_ai_research_round_max_searches'] = 1;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_round_max_loops']    = 2;
$step = 0;
$seen_comments = [];
$round_out = $O::run_approval_round( [
    'post_id'         => 88,
    'date'            => '2026-12-23',
    'round'           => 1,
    'pooled_comments' => [
        [ 'comment_id' => 'c2', 'approvers' => [ 10 ], 'text' => 'Search for the 2025 Eurostat report on Cyprus.' ],
        [ 'comment_id' => 'c3', 'approvers' => [ 9 ], 'text' => 'Cite the internal dossier id directly.' ],
    ],
], [
    'decide' => static function ( $view ) use ( &$step, &$seen_comments ) {
        $step++;
        if ( 1 === $step ) {
            $seen_comments = (array) ( $view['sorted_comments'] ?? [] );
            return [ 'decision' => 'continue', 'reason' => 'first search', 'assignment' => [ 'tool' => 'web_search', 'reason' => 's1', 'args' => [ 'queries' => [ 'Eurostat Cyprus 2025' ] ] ] ];
        }
        if ( 2 === $step ) {
            return [ 'decision' => 'continue', 'reason' => 'second search', 'assignment' => [ 'tool' => 'web_search', 'reason' => 's2', 'args' => [ 'queries' => [ 'extra search' ] ] ] ];
        }
        return [
            'decision'         => 'ready',
            'reason'           => 'done',
            'comment_outcomes' => [
                [ 'comment_id' => 'c2', 'status' => 'not_done', 'reason' => 'No Eurostat report found in search results.' ],
                [ 'comment_id' => 'c3', 'status' => 'not_done', 'reason' => 'Internal dossier IDs cannot be cited publicly.' ],
            ],
        ];
    },
] );
ro_check(
    'approval round passes all comments to orchestrator, treats search guidance as non-blocking, and records orchestrator comment_outcomes',
    is_array( $round_out )
        && 2 === count( $seen_comments )
        && 3 === $step
        && false === stripos( wp_json_encode( $round_out['summaries'] ?? [] ), 'Approval-round search limit' )
        && 'not_done' === ( $round_out['comment_report'][0]['status'] ?? '' )
        && false !== stripos( (string) ( $round_out['comment_report'][0]['reason'] ?? '' ), 'Eurostat' )
        && 'not_done' === ( $round_out['comment_report'][1]['status'] ?? '' )
        && false !== stripos( (string) ( $round_out['comment_report'][1]['reason'] ?? '' ), 'dossier' )
);

// Orchestrator ask_editors escalation on conflicting/rule-violating comments marks report not_done with reason.
$esc_round = $O::run_approval_round( [
    'post_id'         => 89,
    'date'            => '2026-12-23',
    'round'           => 1,
    'pooled_comments' => [
        [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Remove the tax figure.' ],
        [ 'comment_id' => 'c2', 'approvers' => [ 10 ], 'text' => 'Keep the tax figure.' ],
    ],
], [
    'decide' => static function () {
        return [
            'decision' => 'ask_editors',
            'reason'   => 'Editors disagreed on whether to keep or remove the tax figure.',
            'issues'   => [ 'Conflicting requests on tax figure' ],
        ];
    },
] );
ro_check(
    'approval round ask_editors escalation surfaces escalated=true and marks comments not_done with orchestrator reason',
    is_array( $esc_round )
        && ! empty( $esc_round['escalated'] )
        && 'needs_editors' === ( $esc_round['status'] ?? '' )
        && 'not_done' === ( $esc_round['comment_report'][0]['status'] ?? '' )
        && 'not_done' === ( $esc_round['comment_report'][1]['status'] ?? '' )
        && false !== stripos( (string) ( $esc_round['comment_report'][0]['reason'] ?? '' ), 'disagreed' )
);

// PR #634 review regressions: unchanged draft fingerprint, fallback reporting,
// invalid/unknown comment_outcomes, and scoped searches_tried.
$pr634_draft = [
    'headline'   => 'Initial headline',
    'summary'    => 'Initial summary.',
    'body'       => '<p>Initial body text.</p>',
    'source_ids' => [ 's1' ],
];
$pr634_mode = '';
add_filter( 'presshub_ai_research_orchestrator_tools', static function ( $tools ) use ( &$pr634_mode ) {
    if ( '' === $pr634_mode ) {
        return $tools;
    }
    if ( 'empty_search' === $pr634_mode ) {
        $tools['web_search'] = [
            'label'       => 'Fake empty search',
            'description' => 'Returns zero sources.',
            'required'    => [ 'queries' ],
            'cost_class'  => 'paid_search',
            'call'        => static function () {
                return [ 'sources' => [], 'verified_sources' => [], 'dropped' => [] ];
            },
        ];
    } elseif ( 'revise_draft' === $pr634_mode ) {
        $tools['worker_role'] = [
            'label'       => 'Fake writer revision',
            'description' => 'Returns a revised draft.',
            'required'    => [ 'role' ],
            'cost_class'  => 'cheap_model',
            'call'        => static function () {
                return [
                    'ok'     => true,
                    'role'   => 'writer',
                    'parsed' => [
                        'headline'   => 'Revised headline',
                        'summary'    => 'Tightened summary.',
                        'body'       => '<p>Tightened body text.</p>',
                        'source_ids' => [ 's1' ],
                    ],
                ];
            },
        ];
    } elseif ( 'found_search_and_revise' === $pr634_mode ) {
        $tools['web_search'] = [
            'label'       => 'Fake found search',
            'description' => 'Returns one source.',
            'required'    => [ 'queries' ],
            'cost_class'  => 'paid_search',
            'call'        => static function () {
                return [
                    'sources'          => [ [ 'title' => 'Eurostat 2025', 'url' => 'https://ec.europa.eu/eurostat/2025' ] ],
                    'verified_sources' => [ [ 'url' => 'https://ec.europa.eu/eurostat/2025' ] ],
                ];
            },
        ];
    }
    return $tools;
}, 99 );

// (1) Unchanged draft + empty search + no comment_outcomes -> not_done (NOT done!).
ro_reset();
$pr634_mode = 'empty_search';
$pr634_step = 0;
$unchanged_search_round = $O::run_approval_round( [
    'post_id'         => 90,
    'date'            => '2026-12-23',
    'round'           => 1,
    'draft'           => $pr634_draft,
    'pooled_comments' => [
        [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Find the 2025 Eurostat report on Cyprus.' ],
    ],
], [
    'decide' => static function () use ( &$pr634_step ) {
        $pr634_step++;
        if ( 1 === $pr634_step ) {
            return [ 'decision' => 'continue', 'reason' => 'search', 'assignment' => [ 'tool' => 'web_search', 'reason' => 'look up', 'args' => [ 'queries' => [ 'Eurostat Cyprus 2025' ] ] ] ];
        }
        return [ 'decision' => 'ready', 'reason' => 'nothing found' ];
    },
] );
$pr634_rep0 = (array) ( $unchanged_search_round['comment_report'][0] ?? [] );
ro_check(
    'approval round fallback marks comment not_done when draft is unchanged and search found nothing without comment_outcomes',
    is_array( $unchanged_search_round )
        && 'not_done' === ( $pr634_rep0['status'] ?? '' )
        && false !== stripos( (string) ( $pr634_rep0['reason'] ?? '' ), 'No citable public sources' )
        && ! empty( $pr634_rep0['searches_tried'] )
);

// (2) Unchanged draft + no search + no comment_outcomes -> not_done and empty searches_tried.
ro_reset();
$pr634_mode = 'none';
$unchanged_plain_round = $O::run_approval_round( [
    'post_id'         => 91,
    'date'            => '2026-12-23',
    'round'           => 1,
    'draft'           => $pr634_draft,
    'pooled_comments' => [
        [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Tighten the opening sentence.' ],
    ],
], [
    'decide' => static function () {
        return [ 'decision' => 'ready', 'reason' => 'done without editing' ];
    },
] );
$pr634_plain0 = (array) ( $unchanged_plain_round['comment_report'][0] ?? [] );
ro_check(
    'approval round fallback marks comment not_done when draft is unchanged and no searches ran',
    is_array( $unchanged_plain_round )
        && 'not_done' === ( $pr634_plain0['status'] ?? '' )
        && [] === ( $pr634_plain0['searches_tried'] ?? null )
);

// (3) Invalid status / unknown comment_id in comment_outcomes are ignored and fallback runs.
ro_reset();
$bad_outcomes_round = $O::run_approval_round( [
    'post_id'         => 92,
    'date'            => '2026-12-23',
    'round'           => 1,
    'draft'           => $pr634_draft,
    'pooled_comments' => [
        [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Tighten intro.' ],
    ],
], [
    'decide' => static function () {
        return [
            'decision'         => 'ready',
            'reason'           => 'done',
            'comment_outcomes' => [
                [ 'comment_id' => 'unknown-id', 'status' => 'done', 'reason' => 'wrong id' ],
                [ 'comment_id' => 'c1', 'status' => 'bogus', 'reason' => 'bad status' ],
            ],
        ];
    },
] );
ro_check(
    'invalid or unknown comment_outcomes are ignored and fall back to unchanged-draft not_done',
    is_array( $bad_outcomes_round )
        && 'not_done' === ( $bad_outcomes_round['comment_report'][0]['status'] ?? '' )
);

// (4) Revised draft with no searches -> done with searches_tried === [].
ro_reset();
$pr634_mode = 'revise_draft';
$pr634_step = 0;
$revised_editorial_round = $O::run_approval_round( [
    'post_id'         => 93,
    'date'            => '2026-12-23',
    'round'           => 1,
    'draft'           => $pr634_draft,
    'pooled_comments' => [
        [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Tighten the tone.' ],
    ],
], [
    'decide' => static function () use ( &$pr634_step ) {
        $pr634_step++;
        if ( 1 === $pr634_step ) {
            return [ 'decision' => 'continue', 'reason' => 'revise', 'assignment' => [ 'tool' => 'worker_role', 'reason' => 'tighten', 'args' => [ 'role' => 'writer' ] ] ];
        }
        return [ 'decision' => 'ready', 'reason' => 'revised' ];
    },
] );
$pr634_rev0 = (array) ( $revised_editorial_round['comment_report'][0] ?? [] );
ro_check(
    'approval round fallback marks comment done when draft changed and attaches no searches_tried when none ran',
    is_array( $revised_editorial_round )
        && 'done' === ( $pr634_rev0['status'] ?? '' )
        && [] === ( $pr634_rev0['searches_tried'] ?? null )
);

// (5) Mixed search + refusal with explicit comment_outcomes: searches_tried not attached to refused comment.
ro_reset();
$pr634_mode = 'found_search_and_revise';
$pr634_step = 0;
$mixed_round = $O::run_approval_round( [
    'post_id'         => 94,
    'date'            => '2026-12-23',
    'round'           => 1,
    'draft'           => $pr634_draft,
    'pooled_comments' => [
        [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Find the 2025 Eurostat report.' ],
        [ 'comment_id' => 'c2', 'approvers' => [ 10 ], 'text' => 'Cite the internal dossier id directly.' ],
    ],
], [
    'decide' => static function () use ( &$pr634_step ) {
        $pr634_step++;
        if ( 1 === $pr634_step ) {
            return [ 'decision' => 'continue', 'reason' => 'search', 'assignment' => [ 'tool' => 'web_search', 'reason' => 'eurostat', 'comment_id' => 'c1', 'args' => [ 'queries' => [ 'Eurostat 2025' ] ] ] ];
        }
        return [
            'decision'         => 'ready',
            'reason'           => 'done',
            'comment_outcomes' => [
                [ 'comment_id' => 'c1', 'status' => 'done', 'reason' => 'Found Eurostat source.' ],
                [ 'comment_id' => 'c2', 'status' => 'not_done', 'reason' => 'Internal dossier IDs cannot be cited.' ],
            ],
        ];
    },
] );
$pr634_mode = '';
ro_check(
    'mixed search and refusal round attaches searches_tried to searched comment only, not refused comment',
    is_array( $mixed_round )
        && ! empty( $mixed_round['comment_report'][0]['searches_tried'] )
        && [] === ( $mixed_round['comment_report'][1]['searches_tried'] ?? null )
);

// Outcome-less escalated round with comment_id-tagged search: only the tagged comment gets searches_tried (nit #2).
ro_reset();
$pr634_mode = 'found_search_and_revise';
$pr634_step = 0;
$esc_tagged_round = $O::run_approval_round( [
    'post_id'         => 95,
    'date'            => '2026-12-23',
    'round'           => 1,
    'draft'           => $pr634_draft,
    'pooled_comments' => [
        [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Verify the Eurostat number.' ],
        [ 'comment_id' => 'c2', 'approvers' => [ 10 ], 'text' => 'Shorten the final paragraph.' ],
    ],
], [
    'decide' => static function () use ( &$pr634_step ) {
        $pr634_step++;
        if ( 1 === $pr634_step ) {
            return [ 'decision' => 'continue', 'reason' => 'search', 'assignment' => [ 'tool' => 'web_search', 'reason' => 'eurostat', 'comment_id' => 'c1', 'args' => [ 'queries' => [ 'Eurostat 2025' ] ] ] ];
        }
        return [ 'decision' => 'ask_editors', 'reason' => 'Need editor decision before revising.' ];
    },
] );
$pr634_mode = '';
ro_check(
    'outcome-less escalated round attributes tagged searches_tried only to the matching comment',
    is_array( $esc_tagged_round )
        && ! empty( $esc_tagged_round['escalated'] )
        && ! empty( $esc_tagged_round['comment_report'][0]['searches_tried'] )
        && [] === ( $esc_tagged_round['comment_report'][1]['searches_tried'] ?? null )
);

$over_loop = $O::run_approval_round( [ 'post_id' => 88, 'date' => '2026-12-23', 'round' => 3, 'pooled_comments' => [ [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Tighten intro.' ] ] ] );
ro_check( 'approval round stops loudly when round exceeds round_max_loops', is_wp_error( $over_loop ) && 'approval_round_limit' === $over_loop->get_error_code() );

// #502 B: ask_human tool pauses the orchestrator call with a waiting question.
ro_reset( [ 'presshub_ai_journalist_team_max_human_questions' => 1, 'presshub_ai_qa_editor_email' => '', 'admin_email' => '' ] );
$GLOBALS['POSTS_STORE'][88] = [ 'ID' => 88, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα ask_human', 'post_content' => '' ];
$ask_calls = 0;
$ask_run = $O::run( [ 'post_id' => 88, 'date' => '2026-12-21', 'round' => 1, 'topic_key' => 'ask-tool', 'goal' => 'Ask human' ], [ 'decide' => static function () use ( &$ask_calls ) {
    $ask_calls++;
    return [ 'decision' => 'continue', 'reason' => 'Need editor fact', 'assignment' => [ 'tool' => 'ask_human', 'reason' => 'Need editor fact', 'args' => [ 'question' => 'Need the official figure?', 'reason' => 'stuck_or_unsure', 'blocking' => true ] ] ];
} ] );
$ask_qid = (int) ( $ask_run['question_id'] ?? 0 );
$ask_row = $ask_qid > 0 ? PressHub_AI_Journalist_Questions::get_question( $ask_qid ) : null;
ro_check( '#502 B ask_human tool pauses the orchestrator as a waiting question with context post/date/topic', is_array( $ask_run ) && 'needs_editors' === ( $ask_run['status'] ?? '' ) && $ask_qid > 0 && 1 === $ask_calls && is_array( $ask_row ) && 88 === (int) ( $ask_row['post_id'] ?? 0 ) && '2026-12-21' === ( $ask_row['date'] ?? '' ) && 'ask-tool' === ( $ask_row['topic_key'] ?? '' ) && 'pending' === ( $ask_row['status'] ?? '' ) );

// #532: required fact-check and legal review run automatically before ready (unless explicitly waived).
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider'] = 'gemini-main';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model']    = 'gemini-2.5-pro';
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) {
    $captured = is_array( $args ) && isset( $args[1] ) ? $args[1] : $args;
    $captured['url'] = is_array( $args ) ? (string) ( $args[0] ?? '' ) : '';
    $GLOBALS['RO_REQUESTS'][] = $captured;
    $next = array_shift( $GLOBALS['RO_QUEUE'] );
    if ( $next instanceof WP_Error ) { return $next; }
    return ro_gemini_ok( (string) $next );
};
$req532 = PressHub_AI_Journalist_Research_Profile::sample_work_request();
$p532   = 'Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με φάσεις έργων και καθημερινή ενημέρωση. ';
$body532 = '<p>' . str_repeat( $p532, 12 ) . '</p>'
    . '<h2>Νέες κυκλοφοριακές ρυθμίσεις</h2><p>' . str_repeat( $p532, 12 ) . ' <a href="https://news.example.cy/road-changes">Πρώτη</a></p>'
    . '<h2>Αντιδράσεις κατοίκων</h2><p>' . str_repeat( $p532, 12 ) . ' <a href="https://news.example.cy/city-response">Δεύτερη</a></p>';
$draft532 = wp_json_encode( [
    'headline'   => 'Αλλαγές στους δρόμους της Λευκωσίας',
    'summary'    => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης από τη Δευτέρα.',
    'body'       => $body532,
    'source_ids' => [ 's1', 's2' ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$fc_ok_532 = wp_json_encode( [ 'summary' => 'All claims verified.', 'ledger' => [ [ 'claim' => 'Traffic changes', 'source_id' => 's1', 'status' => 'passed', 'blocking' => false, 'note' => 'Verified' ] ] ] );
$lr_ok_532 = wp_json_encode( [ 'risk' => 'low', 'has_allegation' => false, 'right_of_reply_status' => 'not_applicable', 'summary' => 'No legal risk.', 'recommend_human_review' => false, 'findings' => [] ] );
$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']    = [ $draft532, $fc_ok_532, $lr_ok_532 ];
$run532 = $O::run(
    [ 'post_id' => 91, 'date' => '2026-12-26', 'round' => 1, 'topic_key' => 'req-reviews', 'goal' => 'Test required reviews', 'request' => $req532 ],
    [ 'decide' => static function () {
        return [ 'decision' => 'ready', 'reason' => 'Draft ready' ];
    } ]
);
ro_check( '#532 orchestrator auto-runs fact_checker and legal_reviewer before ready and preserves RoR fields', is_array( $run532 ) && 'ready' === ( $run532['status'] ?? '' ) && 3 === count( $GLOBALS['RO_REQUESTS'] ) && 'completed' === ( $run532['reviews']['fact_check']['status'] ?? '' ) && 'completed' === ( $run532['reviews']['legal_review']['status'] ?? '' ) && false === ( $run532['reviews']['legal_review']['has_allegation'] ?? true ) && 'not_applicable' === ( $run532['reviews']['legal_review']['right_of_reply_status'] ?? '' ) && (int) ( $run532['usage']['article_turns'] ?? 0 ) >= 3 );

$lr_missing_ror = wp_json_encode( [ 'risk' => 'medium', 'has_allegation' => true, 'right_of_reply_status' => 'missing', 'summary' => 'Missing reply.', 'recommend_human_review' => false, 'findings' => [] ] );
$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']    = [ $draft532, $fc_ok_532, $lr_missing_ror ];
$run532_block = $O::run(
    [ 'post_id' => 92, 'date' => '2026-12-26', 'round' => 1, 'topic_key' => 'req-reviews-ror', 'goal' => 'Test missing RoR block', 'request' => $req532 ],
    [ 'decide' => static function () {
        return [ 'decision' => 'ready', 'reason' => 'Draft ready' ];
    } ]
);
ro_check( '#532 orchestrator stops when legal_reviewer flags allegation with missing right of reply', is_array( $run532_block ) && 'needs_editors' === ( $run532_block['status'] ?? '' ) && 'review_blocking_findings' === ( $run532_block['reason_code'] ?? '' ) );

$lr_human_rev = wp_json_encode( [ 'risk' => 'medium', 'has_allegation' => false, 'right_of_reply_status' => 'not_applicable', 'summary' => 'Needs editor eye.', 'recommend_human_review' => true, 'findings' => [] ] );
$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']    = [ $draft532, $fc_ok_532, $lr_human_rev ];
$run532_human = $O::run(
    [ 'post_id' => 920, 'date' => '2026-12-26', 'round' => 1, 'topic_key' => 'req-reviews-human', 'goal' => 'Test recommend_human_review block', 'request' => $req532 ],
    [ 'decide' => static function () {
        return [ 'decision' => 'ready', 'reason' => 'Draft ready' ];
    } ]
);
ro_check( '#532 orchestrator stops when legal_reviewer sets recommend_human_review=true', is_array( $run532_human ) && 'needs_editors' === ( $run532_human['status'] ?? '' ) && 'review_blocking_findings' === ( $run532_human['reason_code'] ?? '' ) );

$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']    = [ $draft532 ];
$run532_waived = $O::run(
    [ 'post_id' => 93, 'date' => '2026-12-26', 'round' => 1, 'topic_key' => 'req-reviews-waive', 'goal' => 'Test waivers', 'request' => $req532 ],
    [ 'decide' => static function () {
        return [
            'decision' => 'ready',
            'reason'   => 'Draft ready',
            'waivers'  => [
                'fact_check'   => [ 'waived' => true, 'reason' => 'Purely factual municipal schedule.' ],
                'legal_review' => [ 'waived' => true, 'reason' => 'No allegations or private data.' ],
            ],
        ];
    } ]
);
ro_check( '#532 explicit reasoned waivers are recorded without extra calls', is_array( $run532_waived ) && 'ready' === ( $run532_waived['status'] ?? '' ) && 1 === count( $GLOBALS['RO_REQUESTS'] ) && 'waived' === ( $run532_waived['reviews']['fact_check']['status'] ?? '' ) && 'Purely factual municipal schedule.' === ( $run532_waived['reviews']['fact_check']['waiver_reason'] ?? '' ) && 'waived' === ( $run532_waived['reviews']['legal_review']['status'] ?? '' ) );

// Legal review cannot be waived when stored QA gate flags an allegation.
update_post_meta( 930, PressHub_AI_Publish_Gate::META_REVIEW, [ 'has_allegation' => true ] );
$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']    = [ $draft532, $lr_ok_532 ];
$run532_nowaive = $O::run(
    [ 'post_id' => 930, 'date' => '2026-12-26', 'round' => 1, 'topic_key' => 'req-reviews-nowaive', 'goal' => 'Test allegation blocks legal waiver', 'request' => $req532 ],
    [ 'decide' => static function () {
        return [
            'decision' => 'ready',
            'reason'   => 'Draft ready',
            'waivers'  => [
                'fact_check'   => [ 'waived' => true, 'reason' => 'Purely factual.' ],
                'legal_review' => [ 'waived' => true, 'reason' => 'Try to waive.' ],
            ],
        ];
    } ]
);
ro_check( '#532 legal waiver is rejected when QA gate flags allegation', is_array( $run532_nowaive ) && 'ready' === ( $run532_nowaive['status'] ?? '' ) && 2 === count( $GLOBALS['RO_REQUESTS'] ) && 'waived' === ( $run532_nowaive['reviews']['fact_check']['status'] ?? '' ) && 'completed' === ( $run532_nowaive['reviews']['legal_review']['status'] ?? '' ) );

// force_draft (WRITE NOW) and round_one_draft_result also enforce required reviews.
$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']    = [ $draft532, $fc_ok_532, $lr_ok_532 ];
$run532_force = $O::run(
    [ 'post_id' => 931, 'date' => '2026-12-26', 'round' => 1, 'topic_key' => 'req-reviews-force', 'goal' => 'Test force_draft reviews', 'force_draft' => true, 'request' => $req532 ]
);
ro_check( '#532 force_draft runs required reviews before returning ready', is_array( $run532_force ) && 'ready' === ( $run532_force['status'] ?? '' ) && 3 === count( $GLOBALS['RO_REQUESTS'] ) && 'completed' === ( $run532_force['reviews']['fact_check']['status'] ?? '' ) && 'completed' === ( $run532_force['reviews']['legal_review']['status'] ?? '' ) );

$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']    = [ $draft532, $fc_ok_532, $lr_ok_532 ];
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round'] = 3;
$run532_reserve = $O::run(
    [ 'post_id' => 932, 'date' => '2026-12-26', 'round' => 1, 'topic_key' => 'req-reviews-reserve', 'goal' => 'Test round 1 reserve reviews', 'request' => $req532 ],
    [ 'decide' => static function () {
        return [ 'decision' => 'continue', 'reason' => 'echo', 'assignment' => [ 'tool' => 'test_echo', 'reason' => 'x', 'args' => [ 'value' => 'x' ] ] ];
    } ]
);
ro_check( '#532 round_one_draft_result runs required reviews before returning ready', is_array( $run532_reserve ) && 'ready' === ( $run532_reserve['status'] ?? '' ) && 3 === count( $GLOBALS['RO_REQUESTS'] ) && 'completed' === ( $run532_reserve['reviews']['fact_check']['status'] ?? '' ) && 'completed' === ( $run532_reserve['reviews']['legal_review']['status'] ?? '' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round'] = 8;

// Turn limit stops ensure_required_reviews when no turns remain for unwaived reviews.
$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']    = [ $draft532 ];
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 1;
$run532_turncap = $O::run(
    [ 'post_id' => 933, 'date' => '2026-12-26', 'round' => 1, 'topic_key' => 'req-reviews-turncap', 'goal' => 'Test turn cap on reviews', 'request' => $req532 ],
    [ 'decide' => static function () {
        return [ 'decision' => 'ready', 'reason' => 'Draft ready' ];
    } ]
);
ro_check( '#532 turn limit stops missing reviews instead of bypassing turn budget', is_array( $run532_turncap ) && 'needs_editors' === ( $run532_turncap['status'] ?? '' ) && 'max_turns_per_article' === ( $run532_turncap['reason_code'] ?? '' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 16;

// Orchestrator prompt documents waivers and legal-allegation restriction.
$orch_prompt_text = $O::system_prompt();
ro_check( '#532 orchestrator prompt exposes waivers contract and allegation restriction', false !== strpos( $orch_prompt_text, '"waivers"' ) && false !== strpos( $orch_prompt_text, 'legal_review' ) );

// Approval round preserves/carries reviews in _presshub_research_orchestrator_summary.
$GLOBALS['POSTS_STORE'][934] = [ 'ID' => 934, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'T', 'post_content' => $body532 ];
$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']    = [ $draft532, $fc_ok_532, $lr_ok_532 ];
$app_round = $O::run_approval_round(
    [
        'post_id'         => 934,
        'date'            => '2026-12-26',
        'round'           => 2,
        'topic_key'       => 'req-reviews-round',
        'goal'            => 'Revise draft',
        'request'         => $req532,
        'pooled_comments' => [ [ 'comment_id' => 'c1', 'kind' => 'editorial', 'text' => 'Tighten intro', 'approvers' => [ 9 ] ] ],
    ],
    [
        'decide' => static function () { return [ 'decision' => 'ready', 'reason' => 'Revised' ]; },
    ]
);
$saved_sum_934 = get_post_meta( 934, '_presshub_research_orchestrator_summary', true );
ro_check( '#532 run_approval_round keeps reviews and code_checks_ok in orchestrator summary', is_array( $app_round ) && 'completed' === ( $saved_sum_934['reviews']['fact_check']['status'] ?? '' ) && 'completed' === ( $saved_sum_934['reviews']['legal_review']['status'] ?? '' ) && true === ( $saved_sum_934['code_checks_ok'] ?? false ) );

// #531: writer_round_draft() gives the Writer one bounded revision when code checks fail (e.g. quote speaker).
$req531 = PressHub_AI_Journalist_Research_Profile::sample_work_request();
$p531   = 'Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με φάσεις έργων και καθημερινή ενημέρωση των πολιτών και των εμπόρων. ';
$body_base531 = '<p>' . str_repeat( $p531, 8 ) . '</p>'
    . '<h2>Νέες κυκλοφοριακές ρυθμίσεις</h2><p>' . str_repeat( $p531, 7 ) . ' <a href="https://news.example.cy/road-changes">Πρώτη</a></p>'
    . '<h2>Αντιδράσεις κατοίκων</h2><p>' . str_repeat( $p531, 7 ) . ' <a href="https://news.example.cy/city-response">Δεύτερη</a></p>';
$bad_quote_draft_json = wp_json_encode( [
    'headline'   => 'Αλλαγές στους δρόμους της Λευκωσίας',
    'summary'    => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης από τη Δευτέρα.',
    'body'       => $body_base531 . '<p>Ο υπουργός δήλωσε: «Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης.»</p>',
    'source_ids' => [ 's1', 's2' ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$good_quote_draft_json = wp_json_encode( [
    'headline'   => 'Αλλαγές στους δρόμους της Λευκωσίας',
    'summary'    => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης από τη Δευτέρα.',
    'body'       => $body_base531 . '<p>Η δημοτική αρχή ανέφερε: «Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης.»</p>',
    'source_ids' => [ 's1', 's2' ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']    = [ $bad_quote_draft_json, $good_quote_draft_json ];
$rev_run = $O::run(
    [ 'post_id' => 89, 'date' => '2026-12-26', 'round' => 1, 'topic_key' => 'revise-quotes', 'goal' => 'Test writer revise', 'request' => $req531 ],
    [ 'decide' => static function () {
        return [ 'decision' => 'ready', 'reason' => 'Draft ready', 'waivers' => [ 'fact_check' => [ 'waived' => true, 'reason' => 'Test fixture' ], 'legal_review' => [ 'waived' => true, 'reason' => 'Test fixture' ] ] ];
    } ]
);
$rev_prompt_2 = (string) wp_json_encode( $GLOBALS['RO_REQUESTS'][1] ?? [] );
ro_check( '#531 writer_round_draft revises once on quote failure and succeeds when fixed', is_array( $rev_run ) && 'ready' === ( $rev_run['status'] ?? '' ) && 2 === count( $GLOBALS['RO_REQUESTS'] ) && false !== stripos( $rev_prompt_2, 'quotes:' ) );

$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']    = [ $bad_quote_draft_json, $bad_quote_draft_json, $fc_ok_532, $lr_ok_532 ];
$fail_rev_run = $O::run(
    [ 'post_id' => 90, 'date' => '2026-12-26', 'round' => 1, 'topic_key' => 'revise-quotes-fail', 'goal' => 'Test writer revise fail', 'request' => $req531 ],
    [ 'decide' => static function () {
        return [ 'decision' => 'ready', 'reason' => 'Draft ready' ];
    } ]
);
ro_check( '#531 writer_round_draft retries once on quote warning and proceeds with non-blocking warning', is_array( $fail_rev_run ) && 'ready' === ( $fail_rev_run['status'] ?? '' ) && 4 === count( $GLOBALS['RO_REQUESTS'] ) && false !== stripos( implode( ' ', (array) ( $fail_rev_run['warnings'] ?? [] ) ), 'does not appear in the matching source' ) );

// v2.143.49: Unverified inline link left after 1 Writer retry is unwrapped to plain text with warning instead of stopping.
$bad_link_draft_json = wp_json_encode( [
    'headline'   => 'Αλλαγές στους δρόμους της Λευκωσίας',
    'summary'    => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης από τη Δευτέρα.',
    'body'       => $body_base531 . '<p>Περισσότερα στο <a href="https://unverified.example/story">σχετικό δημοσίευμα</a>.</p>',
    'source_ids' => [ 's1', 's2' ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']    = [ $bad_link_draft_json, $bad_link_draft_json, $fc_ok_532, $lr_ok_532 ];
$unlink_run = $O::run(
    [ 'post_id' => 91, 'date' => '2026-12-26', 'round' => 1, 'topic_key' => 'unlink-after-retry', 'goal' => 'Test link auto-unlink', 'request' => $req531 ],
    [ 'decide' => static function () {
        return [ 'decision' => 'ready', 'reason' => 'Draft ready' ];
    } ]
);
ro_check(
    'v2.143.49 writer_round_draft unwraps unverified inline links after 1 retry instead of escalating',
    is_array( $unlink_run )
    && 'ready' === ( $unlink_run['status'] ?? '' )
    && 4 === count( $GLOBALS['RO_REQUESTS'] )
    && false === strpos( (string) ( $unlink_run['draft']['body'] ?? '' ), 'unverified.example' )
    && false !== strpos( (string) ( $unlink_run['draft']['body'] ?? '' ), 'σχετικό δημοσίευμα' )
    && false !== strpos( (string) ( $unlink_run['draft']['body'] ?? '' ), 'https://news.example.cy/road-changes' )
    && false !== stripos( implode( ' ', (array) ( $unlink_run['warnings'] ?? [] ) ), 'unverified.example' )
);

// Regression: approval revision round 1 resets round_turns, skips can_draft_round_one, and executes discovery tools.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 8;
$GLOBALS['POSTS_STORE'][935] = [ 'ID' => 935, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Rev tool test', 'post_content' => '' ];
update_post_meta( 935, $O::USAGE_META, [ 'article_turns' => 8, 'round' => 1, 'round_turns' => 8, 'round_searches' => 0, 'round1_searches' => 2, 'extra_turns' => 0, 'extra_round_turns' => 0, 'cost_article_usd' => 0.1 ] );
$rev_tool_calls = 0;
$rev_view_seen  = null;
$GLOBALS['RO_QUEUE'] = [ $good_quote_draft_json ];
$rev_round_out  = $O::run_approval_round(
    [
        'post_id'         => 935,
        'date'            => '2026-12-27',
        'round'           => 1,
        'loop'            => 1,
        'request'         => $req531,
        'draft'           => [ 'headline' => 'Αρχικός τίτλος', 'summary' => 'Σύνοψη', 'body' => $body_base531, 'source_ids' => [ 's1', 's2' ] ],
        'pooled_comments' => [ [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Search more data on this topic.' ] ],
    ],
    [ 'decide' => static function ( array $view ) use ( &$rev_tool_calls, &$rev_view_seen ) {
        if ( null === $rev_view_seen ) {
            $rev_view_seen = $view;
        }
        $rev_tool_calls++;
        if ( 1 === $rev_tool_calls ) {
            return [ 'decision' => 'continue', 'reason' => 'Run requested search', 'assignment' => [ 'tool' => 'test_echo', 'reason' => 'Extra research', 'args' => [ 'value' => 'new data' ] ] ];
        }
        return [ 'decision' => 'ready', 'reason' => 'Done researching', 'waivers' => [ 'fact_check' => [ 'waived' => true, 'reason' => 'Test fixture' ], 'legal_review' => [ 'waived' => true, 'reason' => 'Test fixture' ] ] ];
    } ]
);
$rev_u_after = $O::usage( 935, '2026-12-27', 1 );
ro_check( 'approval revision resets round_turns, skips round-1 draft reserve, hydrates evidence_sources, and runs tools', is_array( $rev_round_out ) && $rev_tool_calls >= 2 && is_array( $rev_view_seen ) && 1 === (int) ( $rev_view_seen['limits']['turns_round_used'] ?? -1 ) && ! empty( $rev_view_seen['evidence_sources'] ) && 1 === count( array_filter( (array) ( $rev_round_out['summaries'] ?? [] ), static function ( $s ) { return 'test_echo' === ( $s['tool'] ?? '' ) && ! empty( $s['ok'] ); } ) ) && 10 === (int) $rev_u_after['article_turns'] && 2 === (int) $rev_u_after['round_turns'] );

// ---------------------------------------------------------------------
// #623: resuming from an answered non-limit question at the per-round limit
// grants bounded headroom inside the 2x cap instead of stopping immediately.
// ---------------------------------------------------------------------
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 8;
$GLOBALS['POSTS_STORE'][940] = [ 'ID' => 940, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Headroom', 'post_content' => '' ];
update_post_meta( 940, $O::USAGE_META, [ 'article_turns' => 8, 'round' => 1, 'round_turns' => 8, 'round_searches' => 0, 'extra_turns' => 0, 'extra_round_turns' => 0, 'cost_article_usd' => 0.1 ] );
$hr_view  = null;
$hr_calls = 0;
$hr_ctx   = [
    'post_id'            => 940,
    'date'               => '2026-12-28',
    'round'              => 1,
    'goal'               => 'Headroom after answer',
    'topic_key'          => 'roads',
    'resume_question_id' => 6231,
    'human_answers'      => [ [
        'question_id'    => 6231,
        'question'       => 'Fact-check blocked the draft.',
        'answer'         => 'Use the official table value 42.',
        'decline_reason' => '',
        'action'         => 'answer',
        'status'         => 'answered',
        'answered_by'    => 9,
        'answered_at'    => time(),
        'reason'         => 'review_blocking_findings',
    ] ],
];
$hr_run = $O::run(
    $hr_ctx,
    [ 'decide' => static function ( array $view ) use ( &$hr_view, &$hr_calls ) {
        $hr_view = $view;
        $hr_calls++;
        if ( 1 === $hr_calls ) {
            return [ 'decision' => 'continue', 'reason' => 'Apply the editor instruction', 'assignment' => [ 'tool' => 'test_echo', 'reason' => 'Apply editor answer', 'args' => [ 'value' => 'editor-answer' ] ] ];
        }
        return [ 'decision' => 'report', 'reason' => 'Applied the editor instruction.' ];
    } ]
);
$hr_usage = $O::usage( 940, '2026-12-28', 1 );
$hr_eff   = $O::effective_turn_limits( $hr_usage, $O::limits() );
$hr_audit = wp_json_encode( $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] ?? [] );
$hr_audit_row = null;
foreach ( (array) ( $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] ?? [] ) as $audit_row ) {
    if ( is_array( $audit_row ) && 'research_orchestrator_answered_question_headroom' === (string) ( $audit_row['event_type'] ?? '' ) ) {
        $hr_audit_row = $audit_row;
        break;
    }
}
$hr_details = is_array( $hr_audit_row ) ? json_decode( (string) ( $hr_audit_row['details'] ?? '' ), true ) : [];
ro_check( '#623 answered non-limit question at 8/8 round turns grants bounded headroom and resumes the loop with the answer', is_array( $hr_run ) && 'report' === ( $hr_run['status'] ?? '' ) && 2 === $hr_calls && is_array( $hr_view ) && 1 === count( (array) ( $hr_view['human_answers'] ?? [] ) ) && false !== strpos( (string) wp_json_encode( $hr_view['human_answers'] ?? [] ), 'Use the official table value 42.' ) && 0 === (int) ( $hr_usage['extra_turns'] ?? 0 ) && 8 === (int) ( $hr_usage['extra_round_turns'] ?? 0 ) && 16 === (int) $hr_eff['round_limit'] && 20 === (int) $hr_eff['article_limit'] );
ro_check( '#623 answer headroom grant is logged and audited with the real grant', false !== strpos( $hr_audit, 'answered_question_headroom' ) && false !== strpos( $hr_audit, 'review_blocking_findings' ) && is_array( $hr_details ) && 8 === (int) ( $hr_details['granted_turns'] ?? -1 ) && 0 === (int) ( $hr_details['granted_article_turns'] ?? -1 ) );
// Re-entering with the same answered question id must not stack extra turns.
$hr_repeat_run   = $O::run( $hr_ctx, [ 'decide' => static function () { return [ 'decision' => 'report', 'reason' => 'Already applied.' ]; } ] );
$hr_repeat_usage = $O::usage( 940, '2026-12-28', 1 );
ro_check( '#623 repeated resume for the same answered question keeps the same bounded headroom', is_array( $hr_repeat_run ) && 'report' === ( $hr_repeat_run['status'] ?? '' ) && 0 === (int) ( $hr_repeat_usage['extra_turns'] ?? 0 ) && 8 === (int) ( $hr_repeat_usage['extra_round_turns'] ?? 0 ) );

// The 2x cap still wins: at 2x per-round turns no further headroom is granted.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 8;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 2;
$GLOBALS['POSTS_STORE'][941] = [ 'ID' => 941, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Capped headroom', 'post_content' => '' ];
update_post_meta( 941, $O::USAGE_META, [ 'article_turns' => 7, 'round' => 1, 'round_turns' => 4, 'round_searches' => 0, 'extra_turns' => 0, 'extra_round_turns' => 2, 'cost_article_usd' => 0.1 ] );
$cap_hr_calls = 0;
$cap_hr_run   = $O::run(
    [
        'post_id'            => 941,
        'date'               => '2026-12-28',
        'round'              => 1,
        'goal'               => 'Capped headroom',
        'topic_key'          => 'roads',
        'resume_question_id' => 6232,
        'human_answers'      => [ [
            'question_id'    => 6232,
            'question'       => 'Draft failed code checks.',
            'answer'         => 'Fix the Πηγές list.',
            'decline_reason' => '',
            'action'         => 'answer',
            'status'         => 'answered',
            'answered_by'    => 9,
            'answered_at'    => time(),
            'reason'         => 'code_checks_failed',
        ] ],
    ],
    [ 'decide' => static function () use ( &$cap_hr_calls ) { $cap_hr_calls++; return [ 'decision' => 'report', 'reason' => 'Should not run.' ]; } ]
);
$cap_hr_usage = $O::usage( 941, '2026-12-28', 1 );
ro_check( '#623 answered non-limit question headroom stays inside the 2x cap', 'needs_editors' === ( $cap_hr_run['status'] ?? '' ) && 'max_turns_per_round' === ( $cap_hr_run['reason_code'] ?? '' ) && 0 === $cap_hr_calls && 0 === (int) ( $cap_hr_usage['extra_turns'] ?? -1 ) && 2 === (int) ( $cap_hr_usage['extra_round_turns'] ?? 0 ) );

// Answered limit questions never receive answer headroom.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 8;
$GLOBALS['POSTS_STORE'][942] = [ 'ID' => 942, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Limit question', 'post_content' => '' ];
update_post_meta( 942, $O::USAGE_META, [ 'article_turns' => 8, 'round' => 1, 'round_turns' => 8, 'round_searches' => 0, 'extra_turns' => 0, 'extra_round_turns' => 0, 'cost_article_usd' => 0.1 ] );
$limq_calls = 0;
$limq_run   = $O::run(
    [
        'post_id'            => 942,
        'date'               => '2026-12-28',
        'round'              => 1,
        'goal'               => 'Limit question',
        'topic_key'          => 'roads',
        'resume_question_id' => 6233,
        'human_answers'      => [ [
            'question_id'    => 6233,
            'question'       => 'Reached the per-round limit.',
            'answer'         => 'CONTINUE',
            'decline_reason' => '',
            'action'         => 'continue',
            'status'         => 'answered',
            'answered_by'    => 9,
            'answered_at'    => time(),
            'reason'         => 'max_turns_per_round',
        ] ],
    ],
    [ 'decide' => static function () use ( &$limq_calls ) { $limq_calls++; return [ 'decision' => 'report', 'reason' => 'Should not run.' ]; } ]
);
$limq_usage = $O::usage( 942, '2026-12-28', 1 );
ro_check( '#623 answered turn-limit question gets no answer headroom and still stops at the limit', 'needs_editors' === ( $limq_run['status'] ?? '' ) && 'max_turns_per_round' === ( $limq_run['reason_code'] ?? '' ) && 0 === $limq_calls && 0 === (int) ( $limq_usage['extra_turns'] ?? 0 ) && 0 === (int) ( $limq_usage['extra_round_turns'] ?? 0 ) );

// Expired non-limit questions are not human answers and get no headroom.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 8;
$GLOBALS['POSTS_STORE'][943] = [ 'ID' => 943, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Expired question', 'post_content' => '' ];
update_post_meta( 943, $O::USAGE_META, [ 'article_turns' => 8, 'round' => 1, 'round_turns' => 8, 'round_searches' => 0, 'extra_turns' => 0, 'extra_round_turns' => 0, 'cost_article_usd' => 0.1 ] );
$expq_calls = 0;
$expq_run   = $O::run(
    [
        'post_id'            => 943,
        'date'               => '2026-12-28',
        'round'              => 1,
        'goal'               => 'Expired question',
        'topic_key'          => 'roads',
        'resume_question_id' => 6234,
        'human_answers'      => [ [
            'question_id'    => 6234,
            'question'       => 'Draft blocked.',
            'answer'         => '',
            'decline_reason' => '',
            'action'         => '',
            'status'         => 'expired',
            'answered_by'    => 0,
            'answered_at'    => 0,
            'reason'         => 'review_blocking_findings',
        ] ],
    ],
    [ 'decide' => static function () use ( &$expq_calls ) { $expq_calls++; return [ 'decision' => 'report', 'reason' => 'Should not run.' ]; } ]
);
$expq_usage = $O::usage( 943, '2026-12-28', 1 );
ro_check( '#623 expired non-limit question gets no answer headroom and stops at the limit', 'needs_editors' === ( $expq_run['status'] ?? '' ) && 'max_turns_per_round' === ( $expq_run['reason_code'] ?? '' ) && 0 === $expq_calls && 0 === (int) ( $expq_usage['extra_turns'] ?? 0 ) && 0 === (int) ( $expq_usage['extra_round_turns'] ?? 0 ) );

// #623 review: at low round turns only the missing headroom is granted.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 8;
$GLOBALS['POSTS_STORE'][944] = [ 'ID' => 944, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Low turns headroom', 'post_content' => '' ];
update_post_meta( 944, $O::USAGE_META, [ 'article_turns' => 2, 'round' => 1, 'round_turns' => 2, 'round_searches' => 0, 'extra_turns' => 0, 'extra_round_turns' => 0, 'cost_article_usd' => 0.1 ] );
$low_hr_calls = 0;
$low_hr_run   = $O::run(
    [
        'post_id'            => 944,
        'date'               => '2026-12-28',
        'round'              => 1,
        'goal'               => 'Low turns headroom',
        'topic_key'          => 'roads',
        'resume_question_id' => 6235,
        'human_answers'      => [ [
            'question_id'    => 6235,
            'question'       => 'Draft blocked.',
            'answer'         => 'Use the official table value 42.',
            'decline_reason' => '',
            'action'         => 'answer',
            'status'         => 'answered',
            'answered_by'    => 9,
            'answered_at'    => time(),
            'reason'         => 'review_blocking_findings',
        ] ],
    ],
    [ 'decide' => static function () use ( &$low_hr_calls ) { $low_hr_calls++; return [ 'decision' => 'report', 'reason' => 'Applied at low turns.' ]; } ]
);
$low_hr_usage = $O::usage( 944, '2026-12-28', 1 );
$low_hr_eff   = $O::effective_turn_limits( $low_hr_usage, $O::limits() );
ro_check( '#623 answered non-limit question at low round turns grants only the missing headroom', 'report' === ( $low_hr_run['status'] ?? '' ) && 1 === $low_hr_calls && 2 === (int) ( $low_hr_usage['extra_round_turns'] ?? 0 ) && 0 === (int) ( $low_hr_usage['extra_turns'] ?? 0 ) && 10 === (int) $low_hr_eff['round_limit'] && 20 === (int) $low_hr_eff['article_limit'] );
// Replaying the same question id after later turns does not stack more headroom.
$low_hr_meta = $O::usage( 944, '2026-12-28', 1 );
$low_hr_meta['round_turns']   = 5;
$low_hr_meta['article_turns'] = 5;
update_post_meta( 944, $O::USAGE_META, $low_hr_meta );
$low_hr_replay = $O::run( [
    'post_id'            => 944,
    'date'               => '2026-12-28',
    'round'              => 1,
    'goal'               => 'Low turns headroom replay',
    'topic_key'          => 'roads',
    'resume_question_id' => 6235,
    'human_answers'      => [ [
        'question_id'    => 6235,
        'question'       => 'Draft blocked.',
        'answer'         => 'Use the official table value 42.',
        'decline_reason' => '',
        'action'         => 'answer',
        'status'         => 'answered',
        'answered_by'    => 9,
        'answered_at'    => time(),
        'reason'         => 'review_blocking_findings',
    ] ],
], [ 'decide' => static function () { return [ 'decision' => 'report', 'reason' => 'Replay.' ]; } ] );
$low_hr_replay_usage = $O::usage( 944, '2026-12-28', 1 );
ro_check( '#623 replaying the same answered question id after progress does not stack headroom', 'report' === ( $low_hr_replay['status'] ?? '' ) && 2 === (int) ( $low_hr_replay_usage['extra_round_turns'] ?? 0 ) && 0 === (int) ( $low_hr_replay_usage['extra_turns'] ?? 0 ) );

// #623 review: no answer headroom at a cost-ceiling stop.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 8;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_cost_per_article']               = 1.0;
$GLOBALS['POSTS_STORE'][945] = [ 'ID' => 945, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Cost stop headroom', 'post_content' => '' ];
update_post_meta( 945, $O::USAGE_META, [ 'article_turns' => 2, 'round' => 1, 'round_turns' => 2, 'round_searches' => 0, 'extra_turns' => 0, 'extra_round_turns' => 0, 'cost_article_usd' => 1.0 ] );
$cost_hr_calls = 0;
$cost_hr_run   = $O::run(
    [
        'post_id'            => 945,
        'date'               => '2026-12-28',
        'round'              => 1,
        'goal'               => 'Cost stop headroom',
        'topic_key'          => 'roads',
        'resume_question_id' => 6236,
        'human_answers'      => [ [
            'question_id'    => 6236,
            'question'       => 'Draft failed code checks.',
            'answer'         => 'Fix the Πηγές list.',
            'decline_reason' => '',
            'action'         => 'answer',
            'status'         => 'answered',
            'answered_by'    => 9,
            'answered_at'    => time(),
            'reason'         => 'code_checks_failed',
        ] ],
    ],
    [ 'decide' => static function () use ( &$cost_hr_calls ) { $cost_hr_calls++; return [ 'decision' => 'report', 'reason' => 'Should not run.' ]; } ]
);
$cost_hr_usage = $O::usage( 945, '2026-12-28', 1 );
$cost_hr_audits = array_values( array_filter( (array) ( $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] ?? [] ), static function ( $r ) { return is_array( $r ) && 'research_orchestrator_answered_question_headroom' === (string) ( $r['event_type'] ?? '' ); } ) );
ro_check( '#623 answered non-limit question grants no headroom when a cost ceiling already stops the run', 'needs_editors' === ( $cost_hr_run['status'] ?? '' ) && 'max_cost_per_article' === ( $cost_hr_run['reason_code'] ?? '' ) && 0 === $cost_hr_calls && 0 === (int) ( $cost_hr_usage['extra_turns'] ?? 0 ) && 0 === (int) ( $cost_hr_usage['extra_round_turns'] ?? 0 ) && [] === $cost_hr_audits );

// #623 review: declined non-limit questions also get the missing headroom.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 8;
$GLOBALS['POSTS_STORE'][946] = [ 'ID' => 946, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Declined question', 'post_content' => '' ];
update_post_meta( 946, $O::USAGE_META, [ 'article_turns' => 8, 'round' => 1, 'round_turns' => 8, 'round_searches' => 0, 'extra_turns' => 0, 'extra_round_turns' => 0, 'cost_article_usd' => 0.1 ] );
$dec_hr_calls = 0;
$dec_hr_run   = $O::run(
    [
        'post_id'            => 946,
        'date'               => '2026-12-28',
        'round'              => 1,
        'goal'               => 'Declined question',
        'topic_key'          => 'roads',
        'resume_question_id' => 6237,
        'human_answers'      => [ [
            'question_id'    => 6237,
            'question'       => 'Need a decision.',
            'answer'         => '',
            'decline_reason' => 'Continue without an answer.',
            'action'         => '',
            'status'         => 'declined',
            'answered_by'    => 9,
            'answered_at'    => time(),
            'reason'         => 'stuck_or_unsure',
        ] ],
    ],
    [ 'decide' => static function () use ( &$dec_hr_calls ) { $dec_hr_calls++; return [ 'decision' => 'report', 'reason' => 'Applied after decline.' ]; } ]
);
$dec_hr_usage = $O::usage( 946, '2026-12-28', 1 );
$dec_hr_eff   = $O::effective_turn_limits( $dec_hr_usage, $O::limits() );
$dec_hr_audit_details = [];
foreach ( (array) ( $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] ?? [] ) as $audit_row ) {
    if ( is_array( $audit_row ) && 'research_orchestrator_answered_question_headroom' === (string) ( $audit_row['event_type'] ?? '' ) ) {
        $dec_hr_audit_details = json_decode( (string) ( $audit_row['details'] ?? '' ), true );
        break;
    }
}
ro_check( '#623 declined non-limit question gets the missing headroom', 'report' === ( $dec_hr_run['status'] ?? '' ) && 1 === $dec_hr_calls && 0 === (int) ( $dec_hr_usage['extra_turns'] ?? 0 ) && 8 === (int) ( $dec_hr_usage['extra_round_turns'] ?? 0 ) && 16 === (int) $dec_hr_eff['round_limit'] && is_array( $dec_hr_audit_details ) && 8 === (int) ( $dec_hr_audit_details['granted_turns'] ?? -1 ) );

// #623 review: a second answered non-limit question in the same round adds only missing article headroom.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 8;
$GLOBALS['POSTS_STORE'][947] = [ 'ID' => 947, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Second question', 'post_content' => '' ];
update_post_meta( 947, $O::USAGE_META, [ 'article_turns' => 20, 'round' => 1, 'round_turns' => 10, 'round_searches' => 0, 'extra_turns' => 0, 'extra_round_turns' => 8, 'headroom_qid' => 6231, 'cost_article_usd' => 0.1 ] );
$sec_hr_calls = 0;
$sec_hr_run   = $O::run(
    [
        'post_id'            => 947,
        'date'               => '2026-12-28',
        'round'              => 1,
        'goal'               => 'Second question',
        'topic_key'          => 'roads',
        'resume_question_id' => 6238,
        'human_answers'      => [ [
            'question_id'    => 6238,
            'question'       => 'Second block.',
            'answer'         => 'Apply this fix too.',
            'decline_reason' => '',
            'action'         => 'answer',
            'status'         => 'answered',
            'answered_by'    => 9,
            'answered_at'    => time(),
            'reason'         => 'code_checks_failed',
        ] ],
    ],
    [ 'decide' => static function () use ( &$sec_hr_calls ) { $sec_hr_calls++; return [ 'decision' => 'report', 'reason' => 'Applied second answer.' ]; } ]
);
$sec_hr_usage = $O::usage( 947, '2026-12-28', 1 );
$sec_hr_eff   = $O::effective_turn_limits( $sec_hr_usage, $O::limits() );
$sec_hr_audit_details = [];
foreach ( (array) ( $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] ?? [] ) as $audit_row ) {
    if ( is_array( $audit_row ) && 'research_orchestrator_answered_question_headroom' === (string) ( $audit_row['event_type'] ?? '' ) ) {
        $sec_hr_audit_details = json_decode( (string) ( $audit_row['details'] ?? '' ), true );
        break;
    }
}
ro_check( '#623 second answered non-limit question in the same round adds only missing article headroom', 'report' === ( $sec_hr_run['status'] ?? '' ) && 1 === $sec_hr_calls && 8 === (int) ( $sec_hr_usage['extra_turns'] ?? -1 ) && 8 === (int) ( $sec_hr_usage['extra_round_turns'] ?? -1 ) && 28 === (int) $sec_hr_eff['article_limit'] && 16 === (int) $sec_hr_eff['round_limit'] && is_array( $sec_hr_audit_details ) && 0 === (int) ( $sec_hr_audit_details['granted_turns'] ?? -1 ) && 8 === (int) ( $sec_hr_audit_details['granted_article_turns'] ?? -1 ) );

// ---------------------------------------------------------------------
// #626: approval-round comment revisions reserve turns for a revised draft.
// ---------------------------------------------------------------------
$ap_req       = PressHub_AI_Journalist_Research_Profile::sample_work_request();
$ap_writer_json = $draft_article( $ap_req );
$ap_fc_json   = wp_json_encode( [ 'summary' => 'Verified.', 'ledger' => [] ] );
$ap_lr_json   = wp_json_encode( [ 'risk' => 'low', 'has_allegation' => false, 'right_of_reply_status' => 'not_applicable', 'summary' => 'OK.', 'recommend_human_review' => false, 'findings' => [] ] );
$ap_capture = static function ( $pre, $args ) {
    $GLOBALS['RO_REQUESTS'][] = [ 'url' => (string) ( $args[0] ?? '' ), 'args' => (array) ( $args[1] ?? [] ) ];
    $next = array_shift( $GLOBALS['RO_QUEUE'] );
    if ( $next instanceof WP_Error ) { return $next; }
    return ro_gemini_ok( (string) $next );
};
$ap_input_draft = [ 'headline' => 'Old title', 'summary' => 'Old summary', 'body' => '<p>Old body.</p>', 'source_ids' => [ 's1', 's2' ] ];

// At 4 round turns the approval revision forces the writer at 2 turns instead of exhausting the limit without a draft.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 4;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider']                    = 'gemini-main';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model']                       = 'gemini-2.5-pro';
$GLOBALS['POSTS_STORE'][950] = [ 'ID' => 950, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Approval reserve', 'post_content' => '' ];
$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']    = [ $ap_writer_json, $ap_fc_json, $ap_lr_json ];
$GLOBALS['CAPTURE_FILTER'] = $ap_capture;
$ap_reserve_calls = 0;
$ap_reserve_out   = $O::run_approval_round(
    [
        'post_id'         => 950,
        'date'            => '2026-12-28',
        'round'           => 1,
        'loop'            => 1,
        'request'         => $ap_req,
        'draft'           => $ap_input_draft,
        'pooled_comments' => [ [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Διόρθωσε την πρώτη παράγραφο.' ] ],
    ],
    [ 'decide' => static function () use ( &$ap_reserve_calls ) {
        $ap_reserve_calls++;
        return [ 'decision' => 'continue', 'reason' => 'More research', 'assignment' => [ 'tool' => 'test_echo', 'reason' => 'more', 'args' => [ 'value' => 'x' ] ] ];
    } ]
);
$ap_reserve_usage = $O::usage( 950, '2026-12-28', 1 );
ro_check( '#626 approval comment revision reserves turns and forces the revised draft before max_turns_per_round', is_array( $ap_reserve_out ) && 'ready' === ( $ap_reserve_out['status'] ?? '' ) && is_array( $ap_reserve_out['draft'] ?? null ) && 2 === $ap_reserve_calls && 3 === count( $GLOBALS['RO_REQUESTS'] ) && 'done' === ( $ap_reserve_out['comment_report'][0]['status'] ?? '' ) && 4 === (int) ( $ap_reserve_usage['round_turns'] ?? 0 ) );
$ap_reserve_writer_args = is_array( $GLOBALS['RO_REQUESTS'][0]['args'] ?? null ) ? $GLOBALS['RO_REQUESTS'][0]['args'] : [];
$ap_reserve_writer_body = isset( $ap_reserve_writer_args['body'] ) && is_string( $ap_reserve_writer_args['body'] ) ? (array) json_decode( $ap_reserve_writer_args['body'], true ) : $ap_reserve_writer_args;
$ap_reserve_writer_req = (string) wp_json_encode( $ap_reserve_writer_body, JSON_UNESCAPED_UNICODE );
ro_check( '#626 forced writer call includes the editor comments and the current draft', false !== strpos( $ap_reserve_writer_req, 'Διόρθωσε την πρώτη παράγραφο.' ) && false !== strpos( $ap_reserve_writer_req, 'Old title' ) );

// With max_turns_per_round = 1 the post-turn limit check still drafts instead of escalating.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 1;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider']                    = 'gemini-main';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model']                       = 'gemini-2.5-pro';
$GLOBALS['POSTS_STORE'][951] = [ 'ID' => 951, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Approval reserve one turn', 'post_content' => '' ];
$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']    = [ $ap_writer_json, $ap_fc_json, $ap_lr_json ];
$GLOBALS['CAPTURE_FILTER'] = $ap_capture;
$ap_one_calls = 0;
$ap_one_out   = $O::run_approval_round(
    [
        'post_id'         => 951,
        'date'            => '2026-12-28',
        'round'           => 1,
        'loop'            => 1,
        'request'         => $ap_req,
        'draft'           => $ap_input_draft,
        'pooled_comments' => [ [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Διόρθωσε την πρώτη παράγραφο.' ] ],
    ],
    [ 'decide' => static function () use ( &$ap_one_calls ) {
        $ap_one_calls++;
        return [ 'decision' => 'continue', 'reason' => 'One turn', 'assignment' => [ 'tool' => 'test_echo', 'reason' => 'more', 'args' => [ 'value' => 'x' ] ] ];
    } ]
);
ro_check( '#626 approval comment revision still drafts when max_turns_per_round is one', is_array( $ap_one_out ) && 'ready' === ( $ap_one_out['status'] ?? '' ) && is_array( $ap_one_out['draft'] ?? null ) && 1 === $ap_one_calls && 3 === count( $GLOBALS['RO_REQUESTS'] ) && 'done' === ( $ap_one_out['comment_report'][0]['status'] ?? '' ) );

// A model stuck on refused tools still reaches the revised draft at the blocked-call cap.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 8;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider']                    = 'gemini-main';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model']                       = 'gemini-2.5-pro';
$GLOBALS['POSTS_STORE'][952] = [ 'ID' => 952, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Approval blocked reserve', 'post_content' => '' ];
$GLOBALS['RO_REQUESTS'] = [];
$GLOBALS['RO_QUEUE']    = [ $ap_writer_json, $ap_fc_json, $ap_lr_json ];
$GLOBALS['CAPTURE_FILTER'] = $ap_capture;
$ap_block_calls = 0;
$ap_block_out   = $O::run_approval_round(
    [
        'post_id'         => 952,
        'date'            => '2026-12-28',
        'round'           => 1,
        'loop'            => 1,
        'request'         => $ap_req,
        'draft'           => $ap_input_draft,
        'pooled_comments' => [ [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Διόρθωσε την πρώτη παράγραφο.' ] ],
    ],
    [ 'decide' => static function () use ( &$ap_block_calls ) {
        $ap_block_calls++;
        return [ 'decision' => 'continue', 'reason' => 'Refused again', 'assignment' => [ 'tool' => 'test_refuse', 'reason' => 'refused', 'args' => [] ] ];
    } ]
);
ro_check( '#626 approval comment revision reaches the revised draft when the model is stuck on refused calls', is_array( $ap_block_out ) && 'ready' === ( $ap_block_out['status'] ?? '' ) && is_array( $ap_block_out['draft'] ?? null ) && $O::MAX_BLOCKED_TOOL_CALLS === $ap_block_calls && 3 === count( $GLOBALS['RO_REQUESTS'] ) && 'done' === ( $ap_block_out['comment_report'][0]['status'] ?? '' ) );

// An approval revision does not force a draft when a cost ceiling is reached on the same turn.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 1;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_cost_per_article']               = 0.01;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider']                    = 'gemini-main';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model']                       = 'gemini-2.5-pro';
$GLOBALS['POSTS_STORE'][953] = [ 'ID' => 953, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Approval cost guard', 'post_content' => '' ];
$GLOBALS['RO_REQUESTS'] = [];
$ap_cost_calls = 0;
$ap_cost_payload = wp_json_encode( [ 'decision' => 'continue', 'reason' => 'One costly decision', 'assignment' => [ 'tool' => 'knowledge_read', 'reason' => 'check guidance', 'args' => [] ] ], JSON_UNESCAPED_UNICODE );
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) use ( &$ap_cost_calls, $ap_cost_payload ) {
    $ap_cost_calls++;
    $GLOBALS['RO_REQUESTS'][] = [ 'url' => (string) ( $args[0] ?? '' ), 'args' => (array) ( $args[1] ?? [] ) ];
    return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [
        'candidates'    => [ [ 'content' => [ 'parts' => [ [ 'text' => $ap_cost_payload ] ] ], 'finishReason' => 'STOP' ] ],
        'usageMetadata' => [ 'promptTokenCount' => 2000000, 'candidatesTokenCount' => 1000000 ],
    ] ) ];
};
$ap_cost_out = $O::run_approval_round(
    [
        'post_id'         => 953,
        'date'            => '2026-12-28',
        'round'           => 1,
        'loop'            => 1,
        'request'         => $ap_req,
        'draft'           => $ap_input_draft,
        'pooled_comments' => [ [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Διόρθωσε την πρώτη παράγραφο.' ] ],
    ]
);
$ap_cost_notice = get_post_meta( 953, $O::NOTICE_META, true );
ro_check( '#626 approval comment revision does not force a draft and reports the cost stop reason when the cost ceiling is reached', is_array( $ap_cost_out ) && 'needs_editors' === ( $ap_cost_out['status'] ?? '' ) && 'max_cost_per_article' === ( $ap_cost_out['reason_code'] ?? '' ) && is_array( $ap_cost_notice ) && 'max_cost_per_article' === ( $ap_cost_notice['code'] ?? '' ) && null === ( $ap_cost_out['draft'] ?? null ) && 1 === $ap_cost_calls && 'not_done' === ( $ap_cost_out['comment_report'][0]['status'] ?? '' ) );

// An approval round without saved comments never forces a draft at the turn limit.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 1;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider']                    = 'gemini-main';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model']                       = 'gemini-2.5-pro';
$GLOBALS['POSTS_STORE'][954] = [ 'ID' => 954, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Approval no comments', 'post_content' => '' ];
$GLOBALS['RO_REQUESTS'] = [];
$ap_nocomments_calls = 0;
$ap_nocomments_run = $O::run(
    [
        'post_id'           => 954,
        'date'              => '2026-12-28',
        'round'             => 1,
        'goal'              => 'Approval without comments',
        'topic_key'         => 'roads',
        'is_approval_round' => true,
        'request'           => $ap_req,
        'draft'             => $ap_input_draft,
    ],
    [ 'decide' => static function () use ( &$ap_nocomments_calls ) {
        $ap_nocomments_calls++;
        return [ 'decision' => 'continue', 'reason' => 'One turn', 'assignment' => [ 'tool' => 'test_echo', 'reason' => 'more', 'args' => [ 'value' => 'x' ] ] ];
    } ]
);
ro_check( '#626 approval run without comments does not force a draft', is_array( $ap_nocomments_run ) && 'needs_editors' === ( $ap_nocomments_run['status'] ?? '' ) && 'max_turns_per_round' === ( $ap_nocomments_run['reason_code'] ?? '' ) && 1 === $ap_nocomments_calls && 0 === count( $GLOBALS['RO_REQUESTS'] ) );

// Sorted comments without a work request also cannot force a draft.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 1;
$GLOBALS['POSTS_STORE'][955] = [ 'ID' => 955, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Approval no request', 'post_content' => '' ];
$GLOBALS['RO_REQUESTS'] = [];
$ap_noreq_calls = 0;
$ap_noreq_run = $O::run(
    [
        'post_id'           => 955,
        'date'              => '2026-12-28',
        'round'             => 1,
        'goal'              => 'Approval without request',
        'topic_key'         => 'roads',
        'is_approval_round' => true,
        'sorted_comments'   => [ [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Tighten intro.', 'kind' => 'editorial', 'reason' => '' ] ],
    ],
    [ 'decide' => static function () use ( &$ap_noreq_calls ) {
        $ap_noreq_calls++;
        return [ 'decision' => 'continue', 'reason' => 'One turn', 'assignment' => [ 'tool' => 'test_echo', 'reason' => 'more', 'args' => [ 'value' => 'x' ] ] ];
    } ]
);
ro_check( '#626 approval run without a request does not force a draft', is_array( $ap_noreq_run ) && 'needs_editors' === ( $ap_noreq_run['status'] ?? '' ) && 'max_turns_per_round' === ( $ap_noreq_run['reason_code'] ?? '' ) && 1 === $ap_noreq_calls && 0 === count( $GLOBALS['RO_REQUESTS'] ) );

// A no-op answer records the question marker so a later stale replay cannot grant headroom.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 8;
$GLOBALS['POSTS_STORE'][956] = [ 'ID' => 956, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'No-op answer marker', 'post_content' => '' ];
update_post_meta( 956, $O::USAGE_META, [ 'article_turns' => 0, 'round' => 1, 'round_turns' => 0, 'round_searches' => 0, 'extra_turns' => 0, 'extra_round_turns' => 0, 'cost_article_usd' => 0.1 ] );
$noop_ctx = [
    'post_id'            => 956,
    'date'               => '2026-12-28',
    'round'              => 1,
    'goal'               => 'No-op answered question',
    'topic_key'          => 'roads',
    'resume_question_id' => 6239,
    'human_answers'      => [ [
        'question_id'    => 6239,
        'question'       => 'Draft blocked.',
        'answer'         => 'Use the official table value 42.',
        'decline_reason' => '',
        'action'         => 'answer',
        'status'         => 'answered',
        'answered_by'    => 9,
        'answered_at'    => time(),
        'reason'         => 'review_blocking_findings',
    ] ],
];
$noop_run  = $O::run( $noop_ctx, [ 'decide' => static function () { return [ 'decision' => 'report', 'reason' => 'No headroom needed.' ]; } ] );
$noop_meta = get_post_meta( 956, $O::USAGE_META, true );
update_post_meta( 956, $O::USAGE_META, array_merge( (array) $noop_meta, [ 'article_turns' => 8, 'round_turns' => 8 ] ) );
$noop_replay = $O::run( $noop_ctx, [ 'decide' => static function () { return [ 'decision' => 'report', 'reason' => 'Stale replay.' ]; } ] );
$noop_replay_usage = $O::usage( 956, '2026-12-28', 1 );
ro_check( '#623 no-op answered question records the marker so a stale replay does not grant headroom', 'report' === ( $noop_run['status'] ?? '' ) && 0 === (int) ( $noop_meta['extra_round_turns'] ?? -1 ) && 0 === (int) ( $noop_meta['extra_turns'] ?? -1 ) && 6239 === (int) ( $noop_meta['headroom_qid'] ?? 0 ) && 'needs_editors' === ( $noop_replay['status'] ?? '' ) && 'max_turns_per_round' === ( $noop_replay['reason_code'] ?? '' ) && 0 === (int) ( $noop_replay_usage['extra_round_turns'] ?? -1 ) && 0 === (int) ( $noop_replay_usage['extra_turns'] ?? -1 ) );

ro_check( '#623 no-op answered question records the marker so a stale replay does not grant headroom', 'report' === ( $noop_run['status'] ?? '' ) && 0 === (int) ( $noop_meta['extra_round_turns'] ?? -1 ) && 0 === (int) ( $noop_meta['extra_turns'] ?? -1 ) && 6239 === (int) ( $noop_meta['headroom_qid'] ?? 0 ) && 'needs_editors' === ( $noop_replay['status'] ?? '' ) && 'max_turns_per_round' === ( $noop_replay['reason_code'] ?? '' ) && 0 === (int) ( $noop_replay_usage['extra_round_turns'] ?? -1 ) && 0 === (int) ( $noop_replay_usage['extra_turns'] ?? -1 ) );

// ---------------------------------------------------------------------
// #636: blocked search rolls back round_searches / round1_searches.
// ---------------------------------------------------------------------
ro_reset();
$GLOBALS['POSTS_STORE'][960] = [ 'ID' => 960, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Blocked search rollback', 'post_content' => '' ];
$GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'][] = [ 'callback' => static function ( $tools ) {
    $tools['web_search'] = [
        'label'       => 'Web search stub',
        'description' => 'Fails once',
        'cost_class'  => 'search',
        'required'    => [],
        'call'        => static function () {
            return new WP_Error( 'research_invalid_query_language', 'bad language' );
        },
    ];
    return $tools;
}, 'priority' => 10, 'accepted_args' => 1 ];
$rb_step = 0;
$rb_r1 = $O::run( [ 'post_id' => 960, 'date' => '2026-12-28', 'round' => 1, 'goal' => 'r1 rollback' ], [
    'decide' => static function () use ( &$rb_step ) {
        $rb_step++;
        if ( 1 === $rb_step ) {
            return [ 'decision' => 'continue', 'reason' => 'try search', 'assignment' => [ 'tool' => 'web_search', 'reason' => 'search', 'args' => [] ] ];
        }
        return [ 'decision' => 'report', 'reason' => 'done' ];
    },
] );
$rb_u1 = $O::usage( 960, '2026-12-28', 1 );
$rb_step = 0;
$rb_ap = $O::run( [ 'post_id' => 960, 'date' => '2026-12-28', 'round' => 1, 'is_approval_round' => true, 'goal' => 'ap rollback' ], [
    'decide' => static function () use ( &$rb_step ) {
        $rb_step++;
        if ( 1 === $rb_step ) {
            return [ 'decision' => 'continue', 'reason' => 'try search', 'assignment' => [ 'tool' => 'web_search', 'reason' => 'search', 'args' => [] ] ];
        }
        return [ 'decision' => 'report', 'reason' => 'done' ];
    },
] );
$rb_u2 = $O::usage( 960, '2026-12-28', 1 );
unset( $GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'] );
ro_check(
    '#636 refused/failed web_search rolls back both round1_searches and round_searches',
    'report' === ( $rb_r1['status'] ?? '' ) && 0 === (int) ( $rb_u1['round1_searches'] ?? -1 )
    && 'report' === ( $rb_ap['status'] ?? '' ) && 0 === (int) ( $rb_u2['round_searches'] ?? -1 )
);

// ---------------------------------------------------------------------
// #636: wall-clock checkpointing & resume across requests, plus scope mismatch and terminal clear.
// ---------------------------------------------------------------------
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 8;
$GLOBALS['POSTS_STORE'][961] = [ 'ID' => 961, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Checkpoint test', 'post_content' => '' ];
$GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'][] = [ 'callback' => static function ( $tools ) {
    $tools['cp_echo'] = [
        'label'       => 'Checkpoint echo',
        'description' => 'Echo value',
        'cost_class'  => 'deterministic',
        'required'    => [],
        'call'        => static function ( $args ) { return [ 'echo' => (string) ( $args['value'] ?? '' ) ]; },
    ];
    return $tools;
}, 'priority' => 10, 'accepted_args' => 1 ];
$cp_clock = 1000.0;
$cp_step  = 0;
$cp_ctx   = [
    'post_id'          => 961,
    'date'             => '2026-12-28',
    'round'            => 1,
    'checkpoint_scope' => 'topic:1',
    'goal'             => 'Multi-tick checkpoint',
    'evidence_pack'    => [ 'sources' => [ [ 'id' => 's1' ] ], 'verified_sources' => [ [ 'id' => 's1' ] ] ],
];
$cp_tick1 = $O::run( $cp_ctx, [
    'allow_checkpoint'    => true,
    'time_budget_seconds' => 60,
    'clock'               => static function () use ( &$cp_clock ) { return $cp_clock; },
    'decide'              => static function () use ( &$cp_step, &$cp_clock ) {
        $cp_step++;
        if ( 1 === $cp_step ) {
            $cp_clock += 75.0;
            return [ 'decision' => 'continue', 'reason' => 'echo step 1', 'assignment' => [ 'tool' => 'cp_echo', 'reason' => 'gather', 'args' => [ 'value' => 'first' ] ] ];
        }
        return [ 'decision' => 'ready', 'reason' => 'should not reach in tick 1' ];
    },
] );
$cp_saved = $O::load_checkpoint( 961, 'topic:1' );
$cp_wrong = $O::load_checkpoint( 961, 'approval:1:1' );
$cp_audit = array_values( array_filter( (array) ( $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] ?? [] ), static function ( $a ) { return is_array( $a ) && 'research_orchestrator_checkpointed' === ( $a['event_type'] ?? '' ); } ) );
ro_check(
    '#636 wall-clock budget saves lightweight checkpoint without evidence blobs, logs audit, and ignores mismatched scope',
    'checkpointed' === ( $cp_tick1['status'] ?? '' )
    && 'time_budget' === ( $cp_tick1['reason_code'] ?? '' )
    && 1 === $cp_step
    && is_array( $cp_saved )
    && ! array_key_exists( 'evidence_pack', $cp_saved )
    && ! array_key_exists( 'request', $cp_saved )
    && 1 === count( (array) ( $cp_saved['summaries'] ?? [] ) )
    && null === $cp_wrong
    && count( $cp_audit ) >= 1
);
$cp_seen_summaries = 0;
$cp_tick2 = $O::run( $cp_ctx, [
    'allow_checkpoint'    => true,
    'time_budget_seconds' => 60,
    'clock'               => static function () use ( &$cp_clock ) { return $cp_clock; },
    'decide'              => static function ( $view ) use ( &$cp_seen_summaries ) {
        $cp_seen_summaries = count( (array) ( $view['summaries'] ?? [] ) );
        return [ 'decision' => 'ready', 'reason' => 'finished on tick 2' ];
    },
] );
ro_check(
    '#636 resumed run restores saved summaries, finishes ready, and clears checkpoint',
    'ready' === ( $cp_tick2['status'] ?? '' )
    && 1 === $cp_seen_summaries
    && 1 === count( (array) ( $cp_tick2['summaries'] ?? [] ) )
    && null === $O::load_checkpoint( 961 )
);

// End-of-round reserve yields checkpoint when time budget is already exhausted, then runs draft on next tick.
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 20;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 4;
$GLOBALS['POSTS_STORE'][962] = [ 'ID' => 962, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Reserve checkpoint', 'post_content' => '' ];
$GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'][] = [ 'callback' => static function ( $tools ) {
    $tools['cp_echo'] = [
        'label'       => 'Checkpoint echo',
        'description' => 'Echo value',
        'cost_class'  => 'deterministic',
        'required'    => [],
        'call'        => static function ( $args ) { return [ 'echo' => (string) ( $args['value'] ?? '' ) ]; },
    ];
    return $tools;
}, 'priority' => 10, 'accepted_args' => 1 ];
update_post_meta( 962, $O::USAGE_META, [ 'article_turns' => 1, 'round' => 1, 'round_turns' => 1, 'round_searches' => 0, 'extra_turns' => 0, 'extra_round_turns' => 0, 'cost_article_usd' => 0.1 ] );
$res_clock = 2000.0;
$res_ctx   = [
    'post_id'          => 962,
    'date'             => '2026-12-28',
    'round'            => 1,
    'checkpoint_scope' => 'topic:1',
    'goal'             => 'Reserve draft checkpoint',
    'request'          => $ap_req,
];
$res_tick1 = $O::run( $res_ctx, [
    'allow_checkpoint'    => true,
    'time_budget_seconds' => 60,
    'clock'               => static function () use ( &$res_clock ) { return $res_clock; },
    'decide'              => static function () use ( &$res_clock ) {
        $res_clock += 90.0;
        return [ 'decision' => 'continue', 'reason' => 'one more tool', 'assignment' => [ 'tool' => 'cp_echo', 'reason' => 'gather', 'args' => [ 'value' => 'v' ] ] ];
    },
] );
unset( $GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'] );
ro_check(
    '#636 end-of-round reserve yields checkpoint when time budget is spent',
    'checkpointed' === ( $res_tick1['status'] ?? '' ) && is_array( $O::load_checkpoint( 962, 'topic:1' ) )
);

// Immediate persistence of merged discovery sources inside run() before subsequent turns.
ro_reset();
$GLOBALS['POSTS_STORE'][963] = [ 'ID' => 963, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Persist discovery', 'post_content' => '' ];
$GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'][] = [ 'callback' => static function ( $tools ) {
    $tools['web_search'] = [
        'label'       => 'Web search stub',
        'description' => 'Returns one public source',
        'cost_class'  => 'search',
        'required'    => [],
        'call'        => static function () {
            return [
                'sources' => [ [
                    'url'      => 'https://example.org/new-source',
                    'title'    => 'New verified source',
                    'content'  => 'Cyprus airport connectivity data and passenger figures.',
                    'language' => 'en',
                    'source_type' => 'web_search',
                ] ],
            ];
        },
    ];
    return $tools;
}, 'priority' => 10, 'accepted_args' => 1 ];
$pd_mid_count = 0;
$pd_step = 0;
$pd_ctx = [
    'post_id'       => 963,
    'date'          => '2026-12-28',
    'round'         => 1,
    'goal'          => 'Persist merged sources immediately',
    'evidence_pack' => [ 'sources' => [], 'verified_sources' => [] ],
    'request'       => [ 'date' => '2026-12-28', 'topic_key' => 'persist', 'story_key' => 'persist', 'verified_sources' => [], 'evidence_pack' => [ 'sources' => [], 'verified_sources' => [] ] ],
];
$pd_run = $O::run( $pd_ctx, [
    'decide' => static function () use ( &$pd_step, &$pd_mid_count ) {
        $pd_step++;
        if ( 1 === $pd_step ) {
            return [ 'decision' => 'continue', 'reason' => 'search once', 'assignment' => [ 'tool' => 'web_search', 'reason' => 'find source', 'args' => [ 'queries' => [ [ 'query' => 'cyprus airports', 'language' => 'en' ] ] ] ] ];
        }
        $meta_now = get_post_meta( 963, '_sources', true );
        $pd_mid_count = is_array( $meta_now ) ? count( $meta_now ) : 0;
        return [ 'decision' => 'report', 'reason' => 'done after checking mid-run persistence' ];
    },
] );
unset( $GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'] );
ro_check(
    '#636 newly merged discovery sources persist to post meta during run() before the next turn',
    'report' === ( $pd_run['status'] ?? '' ) && $pd_mid_count >= 1
);

// Setting time_budget_sec = 0 disables checkpointing even past 900s; default 300s checkpoints via set_clock().
ro_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_time_budget_sec'] = 0;
$GLOBALS['POSTS_STORE'][964] = [ 'ID' => 964, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Budget 0', 'post_content' => '' ];
$GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'][] = [ 'callback' => static function ( $tools ) {
    $tools['cp_tick'] = [
        'label' => 'Tick', 'description' => 'Tick', 'cost_class' => 'deterministic', 'required' => [],
        'call'  => static function () { return [ 'ok' => true ]; },
    ];
    return $tools;
}, 'priority' => 10, 'accepted_args' => 1 ];
$b0_clock = 5000.0;
$O::set_clock( static function () use ( &$b0_clock ) { return $b0_clock; } );
$b0_step = 0;
$b0_run = $O::run( [ 'post_id' => 964, 'date' => '2026-12-28', 'round' => 1, 'goal' => 'No checkpoint when budget 0' ], [
    'allow_checkpoint' => true,
    'decide'           => static function () use ( &$b0_step, &$b0_clock ) {
        $b0_step++;
        if ( 1 === $b0_step ) {
            $b0_clock += 1200.0;
            return [ 'decision' => 'continue', 'reason' => 'tick', 'assignment' => [ 'tool' => 'cp_tick', 'reason' => 'tick', 'args' => [] ] ];
        }
        return [ 'decision' => 'report', 'reason' => 'finished without checkpointing' ];
    },
] );
$b0_disabled_ok = ( 'report' === ( $b0_run['status'] ?? '' ) && 2 === $b0_step && null === $O::load_checkpoint( 964 ) );
unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_time_budget_sec'] );
$bdef_clock = 6000.0;
$O::set_clock( static function () use ( &$bdef_clock ) { return $bdef_clock; } );
$bdef_step = 0;
$bdef_run = $O::run( [ 'post_id' => 964, 'date' => '2026-12-28', 'round' => 1, 'goal' => 'Default 300s checkpoint' ], [
    'allow_checkpoint' => true,
    'decide'           => static function () use ( &$bdef_step, &$bdef_clock ) {
        $bdef_step++;
        if ( 1 === $bdef_step ) {
            $bdef_clock += 350.0;
            return [ 'decision' => 'continue', 'reason' => 'tick', 'assignment' => [ 'tool' => 'cp_tick', 'reason' => 'tick', 'args' => [] ] ];
        }
        return [ 'decision' => 'report', 'reason' => 'should checkpoint before turn 2' ];
    },
] );
$O::set_clock( null );
unset( $GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'] );
ro_check(
    '#636 time_budget_sec=0 disables checkpointing and default 300s checkpoints via registered setting',
    $b0_disabled_ok && 'checkpointed' === ( $bdef_run['status'] ?? '' ) && 1 === $bdef_step && is_array( $O::load_checkpoint( 964, 'topic:1' ) )
);

if ( $failures > 0 ) {
    echo "ResearchOrchestratorTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ResearchOrchestratorTest: ALL {$checks} CHECKS PASSED\nOK\n";
