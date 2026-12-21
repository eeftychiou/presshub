<?php
/**
 * #452: DeepSeek Web Tools as a third web-research mode for #411 research
 * articles (reverses decision D6): mode setting, model catalogue, Chat
 * Completions adapter with citations/safe links/drops/cuts, token pricing as
 * text (searches not billed per request), generation records, errors,
 * Setup Check and Help/docs.
 *
 * Acceptance tests written before the implementation (red first).
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
require_once __DIR__ . '/settings-sections-helper.php';

$failures = 0;
$checks   = 0;
function wt_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'upload_files', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();
PressHub_Social_Settings::get_instance()->register_settings();
PressHub_Settings_Registry::reset();
PressHub_Settings_Registry::ensure_registered();

function wt_providers(): array {
    return [
        [ 'id' => 'gemini-main', 'type' => 'gemini', 'name' => 'Gemini', 'enabled' => true, 'api_key' => 'AIzaSyTESTKEY0000000000000000000000001', 'default_model' => 'gemini-3.1-flash', 'available_models' => [ 'gemini-3.1-flash' ] ],
        [ 'id' => 'deepseek-main', 'type' => 'deepseek', 'name' => 'DeepSeek', 'enabled' => true, 'api_key' => 'sk-dsTESTKEY0000000000000000000000001', 'default_model' => 'deepseek-chat', 'available_models' => [ 'deepseek-chat', 'deepseek-flash', 'deepseek-reasoner' ] ],
    ];
}

function wt_reset_tables(): void {
    global $wpdb;
    $wpdb->tables['wp_presshub_ai_token_logs'] = [];
    $wpdb->tables['wp_presshub_ai_generation_records'] = [];
    $wpdb->auto_increments['wp_presshub_ai_token_logs'] = 0;
    $wpdb->auto_increments['wp_presshub_ai_generation_records'] = 0;
}

function wt_token_rows(): array {
    global $wpdb;
    return $wpdb->tables['wp_presshub_ai_token_logs'] ?? [];
}

function wt_record_rows(): array {
    global $wpdb;
    return $wpdb->tables['wp_presshub_ai_generation_records'] ?? [];
}

function wt_ajax_save( string $section, array $payload ): ?array {
    $ajax = new PressHub_AI_Ajax_Handlers();
    $_POST = array_merge( [ 'nonce' => 'valid_nonce' ], [ 'tab' => $section, 'payload_b64' => base64_encode( (string) json_encode( $payload ) ) ] );
    $_REQUEST = $_POST;
    $GLOBALS['NONCE_VALID'] = true;
    $GLOBALS['JSON_RESPONSES'] = [];
    try {
        $ajax->save_settings_section();
    } catch ( Throwable $t ) {
        // wp_send_json_* throws to end the request.
    }
    $_POST = [];
    $r = end( $GLOBALS['JSON_RESPONSES'] );
    return is_array( $r ) ? $r : null;
}

function wt_chat_response(): array {
    $message = [
        'role'    => 'assistant',
        'content' => 'Answer text based on sources.',
        'reasoning_content' => 'I searched and opened pages.',
        'annotations' => [
            [ 'type' => 'url_citation', 'url_citation' => [ 'url' => 'https://93.184.216.40/a', 'title' => 'A', 'start_index' => 0, 'end_index' => 6 ] ],
            [ 'type' => 'url_citation', 'url_citation' => [ 'url' => 'https://93.184.216.40/page', 'title' => 'Opened Page', 'start_index' => 7, 'end_index' => 11 ] ],
            [ 'type' => 'url_citation', 'url_citation' => [ 'url' => 'https://93.184.216.40/unmatched', 'title' => 'Unmatched Cite', 'start_index' => 12, 'end_index' => 16 ] ],
            [ 'type' => 'url_citation', 'url_citation' => [ 'url' => 'http://127.0.0.1/secret', 'title' => 'Unsafe Cite', 'start_index' => 17, 'end_index' => 20 ] ],
        ],
        'server_tool_calls' => [
            [
                'index' => 0,
                'reasoning_content' => '',
                'calls' => [
                    [
                        'index' => 0, 'id' => 'srvtoolu_s_1', 'type' => 'deepseek_web_search', 'kind' => 'search', 'status' => 'completed',
                        'action' => [ 'type' => 'search', 'queries' => [ 'q one' ] ],
                        'sources' => [
                            [ 'type' => 'url', 'url' => 'https://93.184.216.40/a#frag', 'title' => 'News A', 'snippet' => 'Snippet A', 'site_name' => 'Site A', 'published_at' => '2026-12-20T10:00:00+00:00' ],
                            [ 'type' => 'url', 'url' => 'https://93.184.216.40/b', 'title' => 'News B', 'snippet' => 'Snippet B', 'published_at' => '2026-12-19' ],
                            [ 'type' => 'url', 'url' => 'http://127.0.0.1/internal', 'title' => 'Internal', 'snippet' => 'bad' ],
                        ],
                    ],
                    [
                        'index' => 1, 'id' => 'srvtoolu_s_2', 'type' => 'deepseek_web_search', 'kind' => 'deep_search', 'status' => 'completed',
                        'action' => [ 'type' => 'search', 'queries' => [ 'q two' ] ],
                        'sources' => [
                            [ 'type' => 'url', 'url' => 'https://93.184.216.40/c', 'title' => 'News C', 'snippet' => 'Snippet C' ],
                            [ 'type' => 'url', 'url' => 'https://93.184.216.40/d', 'title' => 'News D', 'snippet' => 'Snippet D' ],
                        ],
                    ],
                    [
                        'index' => 2, 'id' => 'srvtoolu_f_1', 'type' => 'deepseek_web_search', 'kind' => 'deep_search', 'status' => 'completed',
                        'action' => [ 'type' => 'open_page', 'url' => 'https://93.184.216.40/page' ],
                        'page' => [ 'url' => 'https://93.184.216.40/page', 'title' => 'Opened Page', 'published_at' => '2026-12-18' ],
                    ],
                ],
            ],
        ],
    ];
    $body = [
        'id'      => 'chatcmpl-deepseek-tools-1',
        'model'   => 'deepseek-flash',
        'choices' => [ [ 'index' => 0, 'finish_reason' => 'stop', 'message' => $message ] ],
        'usage'   => [
            'prompt_tokens'                => 1200,
            'completion_tokens'            => 300,
            'total_tokens'                 => 1500,
            'prompt_cache_hit_tokens'      => 200,
            'server_tool_use'              => [ 'tool_search' => 2, 'tool_fetch' => 1, 'tool_image_search' => 0 ],
        ],
    ];
    $raw = wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    return [ 'raw' => $raw, 'response' => [ 'response' => [ 'code' => 200 ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => $raw ] ];
}

// ---------------------------------------------------------------------
// A. Mode setting, select, model catalogue, Help and docs.
// ---------------------------------------------------------------------
$mode_entry = PressHub_Settings_Registry::all()['presshub_ai_research_search_mode'] ?? null;
wt_check( 'search mode setting stays gemini_search by default in Daily Briefing', is_array( $mode_entry ) && 'gemini_search' === ( $mode_entry['default'] ?? '' ) && 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_search_mode' ) );
$has_mode = method_exists( 'PressHub_AI_Settings_Storage', 'research_search_modes' )
    && in_array( 'deepseek_web_tools', (array) PressHub_AI_Settings_Storage::research_search_modes(), true )
    && 'deepseek_web_tools' === PressHub_AI_Settings_Storage::sanitize_research_search_mode( 'deepseek_web_tools' )
    && 'gemini_search' === PressHub_AI_Settings_Storage::sanitize_research_search_mode( 'nonsense' );
wt_check( 'search mode storage allows deepseek_web_tools and still defaults to gemini_search', $has_mode );
$GLOBALS['OPTIONS_STORE'] = [ 'presshub_ai_research_search_mode' => 'deepseek_web_tools' ];
wt_check( 'search mode getter returns deepseek_web_tools', $has_mode && 'deepseek_web_tools' === PressHub_AI_Settings_Storage::get_research_search_mode() );
$GLOBALS['OPTIONS_STORE'] = [];
$daily = presshub_test_render_section( 'daily-briefing' );
$mode_html = preg_match( '/<select[^>]+name="presshub_ai_research_search_mode".*?<\/select>/s', $daily, $mm ) ? $mm[0] : '';
wt_check( 'search mode select offers all three modes', '' !== $mode_html && false !== strpos( $mode_html, 'value="gemini_search"' ) && false !== strpos( $mode_html, 'value="deepseek_search_api"' ) && false !== strpos( $mode_html, 'value="deepseek_web_tools"' ) );
wt_check( 'search mode select labels DeepSeek Web Tools', false !== strpos( $mode_html, 'DeepSeek Web Tools' ) );
wt_check( 'search mode help offers DeepSeek Web Tools and no longer says it is not offered', is_array( $mode_entry ) && false !== stripos( (string) ( $mode_entry['help'] ?? '' ), 'Web Tools' ) && false === stripos( (string) ( $mode_entry['help'] ?? '' ), 'not offered' ) && 'deepseek_web_tools' === ( PressHub_AI_Settings_Storage::research_search_modes()[2] ?? '' ) );
wt_check( 'model catalogue lists deepseek-flash as a text model', isset( PressHub_Model_Catalog::MODELS['deepseek']['deepseek-flash'] ) && PressHub_Model_Catalog::TEXT === PressHub_Model_Catalog::MODELS['deepseek']['deepseek-flash'] && PressHub_Model_Catalog::TEXT === PressHub_Model_Catalog::kind_of( 'deepseek-flash' ) );
$help_html = PressHub_AI_Help_Admin::build_page();
$help_plain = wp_strip_all_tags( $help_html );
wt_check( 'Help page explains DeepSeek Web Tools, deepseek-flash and token-only billing', false !== stripos( $help_plain, 'DeepSeek Web Tools' ) && false !== stripos( $help_plain, 'deepseek-flash' ) && false !== stripos( $help_plain, 'not billed' ) && false !== stripos( $help_plain, 'tokens' ) );
$GLOBALS['OPTIONS_STORE'] = [ 'presshub_ai_research_search_mode' => 'deepseek_web_tools' ];
$help_tools = wp_strip_all_tags( PressHub_AI_Help_Admin::build_page() );
wt_check( 'Help page shows the current web research provider live', false !== stripos( $help_tools, 'Web research provider' ) && false !== stripos( $help_tools, 'DeepSeek Web Tools' ) );
$GLOBALS['OPTIONS_STORE'] = [];

// ---------------------------------------------------------------------
// B. Save validation: provider type and deepseek-flash model rule.
// ---------------------------------------------------------------------
$GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => wt_providers() ], [
    'presshub_ai_research_search_mode'     => 'gemini_search',
    'presshub_ai_research_search_provider' => 'deepseek-main',
] );
$r = wt_ajax_save( 'daily-briefing', [ 'presshub_ai_research_search_mode' => 'deepseek_web_tools' ] );
wt_check( 'saving deepseek_web_tools with a non-Flash model is refused with a field error', $has_mode && is_array( $r ) && false === $r['success'] && ! empty( $r['data']['field_errors']['presshub_ai_research_search_mode'] ) );
wt_check( 'refused deepseek_web_tools save writes nothing', $has_mode && 'gemini_search' === get_option( 'presshub_ai_research_search_mode' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_search_model'] = 'deepseek-flash';
$r = wt_ajax_save( 'daily-briefing', [ 'presshub_ai_research_search_mode' => 'deepseek_web_tools' ] );
wt_check( 'after choosing deepseek-flash the mode saves', $has_mode && is_array( $r ) && true === $r['success'] && 'deepseek_web_tools' === get_option( 'presshub_ai_research_search_mode' ) );
$GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => wt_providers() ], [
    'presshub_ai_research_search_mode'     => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_model'    => 'deepseek-flash',
] );
$r = wt_ajax_save( 'daily-briefing', [ 'presshub_ai_research_search_mode' => 'deepseek_web_tools' ] );
wt_check( 'deepseek_web_tools with a Gemini provider is refused with a field error', $has_mode && is_array( $r ) && false === $r['success'] && ! empty( $r['data']['field_errors']['presshub_ai_research_search_mode'] ) );
// Staging the provider is allowed with a warning; switching to DeepSeek never deadlocks.
$GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => wt_providers() ], [
    'presshub_ai_research_search_mode'     => 'deepseek_web_tools',
    'presshub_ai_research_search_provider' => 'deepseek-main',
    'presshub_ai_research_search_model'    => 'deepseek-flash',
] );
$r = wt_ajax_save( 'ai-models', [ 'presshub_ai_research_search_provider' => 'gemini-main' ] );
$warn_fields = (array) ( $r['data']['model_warning_fields'] ?? [] );
wt_check( 'staging a non-DeepSeek Web research provider warns while deepseek_web_tools is selected', $has_mode && is_array( $r ) && true === $r['success'] && ! empty( $warn_fields['presshub_ai_research_search_provider'] ) );

$GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => wt_providers() ], [
    'presshub_ai_research_search_mode'     => 'deepseek_web_tools',
    'presshub_ai_research_search_provider' => 'deepseek-main',
    'presshub_ai_research_search_model'    => 'deepseek-chat',
    'presshub_ai_research_articles_enabled' => 1,
] );
$v = PressHub_AI_Web_Search::resolve_provider_config( 'deepseek_web_tools' );
wt_check( 'deepseek_web_tools refuses a non-deepseek-flash model loudly', $has_mode && is_wp_error( $v ) && in_array( $v->get_error_code(), [ 'search_model_not_web_tools', 'search_wrong_model' ], true ) );
$problem_texts = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
wt_check( 'Setup Check reports the wrong Web Tools model with deepseek-flash guidance', false !== stripos( $problem_texts, 'web search' ) && false !== stripos( $problem_texts, 'deepseek-flash' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_search_model'] = 'deepseek-flash';
$v = PressHub_AI_Web_Search::resolve_provider_config( 'deepseek_web_tools' );
wt_check( 'deepseek_web_tools resolves deepseek-flash with a DeepSeek key', ! is_wp_error( $v ) && 'deepseek-flash' === ( $v['model'] ?? '' ) && 'deepseek_web_tools' === ( $v['mode'] ?? '' ) && 'deepseek' === ( $v['provider_type'] ?? '' ) );

$providers_no_ds_key = wt_providers();
$providers_no_ds_key[1]['api_key'] = '';
$GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => $providers_no_ds_key ], [
    'presshub_ai_research_search_mode'     => 'deepseek_web_tools',
    'presshub_ai_research_search_provider' => 'deepseek-main',
    'presshub_ai_research_search_model'    => 'deepseek-flash',
    'presshub_ai_research_articles_enabled' => 1,
] );
$ptexts = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
wt_check( 'Setup Check reports the missing DeepSeek Web Tools key while the feature is on', false !== stripos( $ptexts, 'web search' ) && false !== stripos( $ptexts, 'API key' ) );

// ---------------------------------------------------------------------
// C. Adapter success: request shape, parsing, citations, drops, records,
//    token log and text-only cost.
// ---------------------------------------------------------------------
$has_adapter = class_exists( 'PressHub_AI_Search_DeepSeek_Tools' )
    && defined( 'PressHub_AI_Web_Search::MODE_DEEPSEEK_TOOLS' )
    && 'deepseek_web_tools' === constant( 'PressHub_AI_Web_Search::MODE_DEEPSEEK_TOOLS' )
    && $has_mode;
wt_check( 'DeepSeek Web Tools adapter class and mode constant exist', $has_adapter );
if ( ! $has_adapter ) {
    if ( $failures > 0 ) {
        echo "ResearchWebToolsTest: FAIL ({$failures} of {$checks} checks failed)\n";
        exit( 1 );
    }
    echo "ResearchWebToolsTest: ALL {$checks} CHECKS PASSED\nOK\n";
    exit( 0 );
}

$log_file = tempnam( sys_get_temp_dir(), 'wttools' );
$php_log  = tempnam( sys_get_temp_dir(), 'wttoolsphp' );
ini_set( 'error_log', $php_log );
PressHub_AI_Logger::set_log_file_path( $log_file );

$wt_store = static function ( array $extra = [] ) {
    $GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => wt_providers() ], [
        'presshub_ai_research_search_mode'     => 'deepseek_web_tools',
        'presshub_ai_research_search_provider' => 'deepseek-main',
        'presshub_ai_research_search_model'    => 'deepseek-flash',
        'presshub_ai_research_max_queries_per_topic' => '2',
        'presshub_ai_research_max_sources_per_topic' => '4',
        'presshub_ai_research_search_timeout' => '30',
        'presshub_ai_log_level'               => 'DEBUG',
    ], $extra );
};

$wt_store();
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Token_Logger::create_table();
wt_reset_tables();
file_put_contents( $log_file, '' );
$GLOBALS['CAPTURED_REQUESTS'] = [];
$fixture = wt_chat_response();
$captured_req = null;
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( &$captured_req, $fixture ) {
    $captured_req = $req;
    return $fixture['response'];
};
$res = PressHub_AI_Web_Search::search( [ 'q one', 'q two' ], [ 'max_queries' => 2, 'max_sources' => 4 ] );
wt_check( 'Web Tools returns a normalised result with provider and model', is_array( $res ) && 'deepseek_web_tools' === ( $res['provider'] ?? '' ) && 'deepseek-flash' === ( $res['model'] ?? '' ) );
if ( is_array( $res ) ) {
    wt_check( 'Web Tools keeps the answer as synthesis', 'Answer text based on sources.' === trim( (string) ( $res['synthesis'] ?? '' ) ) );
    wt_check( 'Web Tools reports the queries the model ran', [ 'q one', 'q two' ] === ( $res['queries_run'] ?? [] ) );
    wt_check( 'Web Tools usage keeps token and tool-use counts', 1200 === ( $res['usage']['prompt_tokens'] ?? -1 ) && 300 === ( $res['usage']['completion_tokens'] ?? -1 ) && 1500 === ( $res['usage']['total_tokens'] ?? -1 ) && 200 === ( $res['usage']['cached_tokens'] ?? -1 ) && [ 'tool_search' => 2, 'tool_fetch' => 1, 'tool_image_search' => 0 ] === ( $res['usage']['server_tool_use'] ?? [] ) );
    $urls = array_column( (array) ( $res['sources'] ?? [] ), 'url' );
    wt_check( 'Web Tools keeps search sources and opened pages, deduped and capped to the configured source limit', 4 === count( $urls ) && in_array( 'https://93.184.216.40/a#frag', $urls, true ) && in_array( 'https://93.184.216.40/b', $urls, true ) && in_array( 'https://93.184.216.40/c', $urls, true ) && in_array( 'https://93.184.216.40/page', $urls, true ) && ! in_array( 'https://93.184.216.40/d', $urls, true ) );
    $by_url = [];
    foreach ( (array) ( $res['sources'] ?? [] ) as $s ) { $by_url[ (string) ( $s['url'] ?? '' ) ] = $s; }
    wt_check( 'Web Tools keeps title, snippet and date display fields', 'News A' === ( $by_url['https://93.184.216.40/a#frag']['title'] ?? '' ) && 'Snippet A' === ( $by_url['https://93.184.216.40/a#frag']['snippet'] ?? '' ) && '2026-12-20' === ( $by_url['https://93.184.216.40/a#frag']['date'] ?? '' ) && 'Opened Page' === ( $by_url['https://93.184.216.40/page']['title'] ?? '' ) );
    $dropped = [];
    foreach ( (array) ( $res['dropped'] ?? [] ) as $d ) { $dropped[ (string) ( $d['url'] ?? '' ) ] = (string) ( $d['reason'] ?? '' ); }
    wt_check( 'Web Tools records the unsafe source, the capped source and both unmatched/unsafe citations as drops', 'unsafe_url' === ( $dropped['http://127.0.0.1/internal'] ?? '' ) && 'max_sources' === ( $dropped['https://93.184.216.40/d'] ?? '' ) && 'citation_not_in_sources' === ( $dropped['https://93.184.216.40/unmatched'] ?? '' ) && 'unsafe_url' === ( $dropped['http://127.0.0.1/secret'] ?? '' ) );
}
wt_check( 'Web Tools made one Chat Completions request', 1 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );
if ( is_array( $captured_req ) ) {
    [ $req_url, $req_args ] = $captured_req;
    wt_check( 'Web Tools calls the documented Chat Completions endpoint with the key only in Authorization', 'https://api.deepseek.com/chat/completions' === $req_url && false === strpos( $req_url, 'sk-ds' ) && 'Bearer sk-dsTESTKEY0000000000000000000000001' === ( $req_args['headers']['Authorization'] ?? '' ) && 'application/json' === ( $req_args['headers']['Content-Type'] ?? '' ) );
    $body_raw = (string) ( $req_args['body'] ?? '' );
    $body     = json_decode( $body_raw, true );
    $tools    = $body['tools'] ?? [];
    wt_check( 'Web Tools declares deepseek_web_search and deepseek_read_url on deepseek-flash', 'deepseek-flash' === ( $body['model'] ?? '' ) && [ [ 'type' => 'deepseek_web_search' ], [ 'type' => 'deepseek_read_url' ] ] === $tools );
    wt_check( 'Web Tools enables thinking and sends no response_format or tool_choice', [ 'type' => 'enabled' ] === ( $body['thinking'] ?? null ) && ! isset( $body['response_format'] ) && ! isset( $body['tool_choice'] ) && false === strpos( $body_raw, 'web_search_options' ) );
    $messages = (array) ( $body['messages'] ?? [] );
    $system   = (string) ( $messages[0]['content'] ?? '' );
    $user     = (string) ( $messages[1]['content'] ?? '' );
    wt_check( 'Web Tools sends the search system asset and the numbered queries', false !== stripos( $system, 'untrusted' ) && false !== strpos( $user, 'q one' ) && false !== strpos( $user, 'q two' ) && false === strpos( $body_raw, 'sk-dsTESTKEY' ) );
    wt_check( 'Web Tools does not call the Search/Fetch API endpoints', false === strpos( $body_raw, '/v1/tools/search' ) && false === strpos( $body_raw, '/v1/tools/fetch' ) );
}
$trows = array_values( array_filter( wt_token_rows(), static function ( $r ) { return 'research_web_search' === ( $r['action_trigger'] ?? '' ); } ) );
wt_check( 'Web Tools logs the model call in the token log with deepseek-flash token counts', count( $trows ) >= 1 && 'deepseek' === ( $trows[0]['provider'] ?? '' ) && 'deepseek-flash' === ( $trows[0]['model'] ?? '' ) && 1200 === (int) ( $trows[0]['prompt_tokens'] ?? 0 ) && 300 === (int) ( $trows[0]['completion_tokens'] ?? 0 ) );
if ( $trows ) {
    $meta = json_decode( (string) ( $trows[0]['metadata'] ?? '' ), true );
    wt_check( 'Web Tools token metadata marks operation web_tools and records queries, sources and cached tokens without the key', is_array( $meta ) && 'web_tools' === ( $meta['operation'] ?? '' ) && 'deepseek_web_tools' === ( $meta['mode'] ?? '' ) && 200 === (int) ( $meta['cached_tokens'] ?? 0 ) && [ 'q one', 'q two' ] === ( $meta['queries_run'] ?? [] ) && false !== strpos( (string) ( $trows[0]['metadata'] ?? '' ), '93.184.216.40' ) && false === strpos( (string) ( $trows[0]['metadata'] ?? '' ), 'sk-dsTESTKEY' ) );
    $cost = PressHub_AI_Cost_Estimator::estimate( $trows[0] );
    $expected = ( ( 1200 - 200 ) * 0.30 + 200 * 0.006 + 300 * 1.20 ) / 1000000;
    wt_check( 'Web Tools tokens are priced as deepseek-flash text, never as a per-search request', 'text' === ( $cost['basis'] ?? '' ) && true === ( $cost['priced'] ?? false ) && abs( (float) ( $cost['usd'] ?? 0 ) - $expected ) < 0.0000005 );
}
$recs = array_values( array_filter( wt_record_rows(), static function ( $r ) { return 'research_web_search' === ( $r['kind'] ?? '' ); } ) );
wt_check( 'Web Tools leaves one successful generation record', 1 === count( $recs ) && 'success' === ( $recs[0]['status'] ?? '' ) );
if ( $recs ) {
    $rec = $recs[0];
    wt_check( 'Web Tools generation record stores the verbatim prompt and response', false !== stripos( (string) $rec['system_prompt'], 'untrusted' ) && false !== strpos( (string) $rec['user_prompt'], 'q one' ) && $fixture['raw'] === (string) $rec['response_text'] );
    wt_check( 'Web Tools generation record stores mode, provider and model without the key', false !== strpos( (string) $rec['config_json'], 'deepseek_web_tools' ) && false !== strpos( (string) $rec['config_json'], 'deepseek-main' ) && false !== strpos( (string) $rec['config_json'], 'deepseek-flash' ) && false === strpos( implode( ' ', array_map( 'strval', $rec ) ), 'sk-dsTESTKEY' ) );
}
wt_check( 'successful Web Tools call logs no ERROR', false === strpos( (string) file_get_contents( $log_file ), '[ERROR]' ) );

// A query cut made by the queries-per-topic limit is sent capped and recorded.
$wt_store( [ 'presshub_ai_research_max_queries_per_topic' => '1' ] );
wt_reset_tables();
file_put_contents( $log_file, '' );
$GLOBALS['CAPTURED_REQUESTS'] = [];
$cap_body = '';
$fixture_cap = wt_chat_response();
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( &$cap_body, $fixture_cap ) {
    $cap_body = (string) ( $req[1]['body'] ?? '' );
    return $fixture_cap['response'];
};
PressHub_AI_Web_Search::search( [ 'first query', 'second query' ], [ 'max_queries' => 1 ] );
$cap_json = json_decode( $cap_body, true );
$cap_user = (string) ( $cap_json['messages'][1]['content'] ?? '' );
wt_check( 'queries cut by the per-topic limit are recorded and only the kept query reaches Web Tools', false !== strpos( $cap_user, 'first query' ) && false === strpos( $cap_user, 'second query' ) && false !== strpos( (string) file_get_contents( $log_file ), 'Web search queries clipped' ) && false !== strpos( (string) file_get_contents( $log_file ), 'query_cap' ) );

// ---------------------------------------------------------------------
// D. Errors: missing key/wrong model fail before HTTP; no retry on
//    400/401/402/403/404/413; retry only 408/429/5xx; bad JSON/error body.
// ---------------------------------------------------------------------
$wt_store();
wt_reset_tables();
$GLOBALS['CAPTURED_REQUESTS'] = [];
$GLOBALS['CAPTURE_FILTER'] = static function () {
    return new WP_Error( 'http_request_failed', 'connection down' );
};
$v = PressHub_AI_Web_Search::search( [ 'q' ] );
wt_check( 'Web Tools transport error is not retried and fails with deepseek_tools_transport_error', is_wp_error( $v ) && 'deepseek_tools_transport_error' === $v->get_error_code() && 1 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );

$wt_store( [ 'presshub_ai_research_search_model' => 'deepseek-chat' ] );
wt_reset_tables();
file_put_contents( $log_file, '' );
$GLOBALS['CAPTURED_REQUESTS'] = [];
$v = PressHub_AI_Web_Search::search( [ 'q' ] );
wt_check( 'wrong Web Tools model fails loudly before any HTTP call', is_wp_error( $v ) && in_array( $v->get_error_code(), [ 'search_model_not_web_tools', 'search_wrong_model' ], true ) && empty( $GLOBALS['CAPTURED_REQUESTS'] ) );
$log_text = (string) file_get_contents( $log_file );
$err_recs = array_values( array_filter( wt_record_rows(), static function ( $r ) { return 'research_web_search' === ( $r['kind'] ?? '' ) && 'error' === ( $r['status'] ?? '' ); } ) );
wt_check( 'wrong model logs ERROR and leaves an error generation record without a key', false !== strpos( $log_text, '[ERROR]' ) && false !== stripos( $log_text, 'web search' ) && 1 === count( $err_recs ) && false === strpos( $log_text . json_encode( $err_recs ), 'sk-dsTESTKEY' ) );

$no_key = wt_providers();
$no_key[1]['api_key'] = '';
$GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => $no_key ], [
    'presshub_ai_research_search_mode'     => 'deepseek_web_tools',
    'presshub_ai_research_search_provider' => 'deepseek-main',
    'presshub_ai_research_search_model'    => 'deepseek-flash',
    'presshub_ai_log_level'               => 'DEBUG',
] );
wt_reset_tables();
file_put_contents( $log_file, '' );
$GLOBALS['CAPTURED_REQUESTS'] = [];
$v = PressHub_AI_Web_Search::search( [ 'q' ] );
wt_check( 'missing DeepSeek key fails loudly without switching provider or calling HTTP', is_wp_error( $v ) && 'missing_search_api_key' === $v->get_error_code() && empty( $GLOBALS['CAPTURED_REQUESTS'] ) );
wt_check( 'missing key logs ERROR and leaves an error generation record', false !== strpos( (string) file_get_contents( $log_file ), '[ERROR]' ) && 1 === count( array_filter( wt_record_rows(), static function ( $r ) { return 'research_web_search' === ( $r['kind'] ?? '' ) && 'error' === ( $r['status'] ?? '' ); } ) ) );

foreach ( [ 400 => 'deepseek_tools_bad_request', 401 => 'deepseek_tools_unauthorized', 402 => 'deepseek_tools_insufficient_balance', 403 => 'deepseek_tools_forbidden', 404 => 'deepseek_tools_not_found', 413 => 'deepseek_tools_payload_too_large' ] as $http => $code ) {
    $wt_store();
    wt_reset_tables();
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURE_FILTER'] = static function () use ( $http ) {
        return [ 'response' => [ 'code' => $http ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => '{"error":{"message":"failure with sk-dsTESTKEY0000000000000000000000001"}}' ];
    };
    $v = PressHub_AI_Web_Search::search( [ 'q' ] );
    wt_check( "Web Tools HTTP {$http} is not retried and fails with {$code}", is_wp_error( $v ) && $code === $v->get_error_code() && 1 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );
    wt_check( "Web Tools HTTP {$http} logs and records no API key and keeps an error record", false === strpos( json_encode( wt_token_rows() ) . json_encode( wt_record_rows() ), 'sk-dsTESTKEY' ) && 1 === count( array_filter( wt_record_rows(), static function ( $r ) { return 'research_web_search' === ( $r['kind'] ?? '' ) && 'error' === ( $r['status'] ?? '' ); } ) ) );
}

$wt_store();
wt_reset_tables();
$GLOBALS['CAPTURED_REQUESTS'] = [];
$call = 0;
$fixture_retry = wt_chat_response();
$GLOBALS['CAPTURE_FILTER'] = static function () use ( &$call, $fixture_retry ) {
    $call++;
    if ( 1 === $call ) {
        return [ 'response' => [ 'code' => 429 ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => '{"error":{"message":"slow down"}}' ];
    }
    return $fixture_retry['response'];
};
$res = PressHub_AI_Web_Search::search( [ 'q one', 'q two' ] );
wt_check( 'Web Tools retries a 429 once and succeeds', is_array( $res ) && 2 === count( $GLOBALS['CAPTURED_REQUESTS'] ) && 'deepseek_web_tools' === ( $res['provider'] ?? '' ) );
$statuses = array_column( wt_token_rows(), 'status' );
wt_check( 'Web Tools logs both the failed attempt and the successful retry', in_array( 'error', $statuses, true ) && in_array( 'success', $statuses, true ) );

foreach ( [ 408, 500, 503 ] as $http ) {
    $wt_store();
    wt_reset_tables();
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURE_FILTER'] = static function () use ( $http ) {
        return [ 'response' => [ 'code' => $http ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => '{"error":{"message":"temporary"}}' ];
    };
    $v = PressHub_AI_Web_Search::search( [ 'q' ] );
    $expected_code = 408 === $http ? 'deepseek_tools_timeout' : 'deepseek_tools_server_error';
    wt_check( "Web Tools retries HTTP {$http} once then fails with {$expected_code}", is_wp_error( $v ) && $expected_code === $v->get_error_code() && 2 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );
}

$wt_store();
wt_reset_tables();
$GLOBALS['CAPTURED_REQUESTS'] = [];
$GLOBALS['CAPTURE_FILTER'] = static function () {
    return [ 'response' => [ 'code' => 200 ], 'body' => 'not json at all' ];
};
$v = PressHub_AI_Web_Search::search( [ 'q' ] );
wt_check( 'Web Tools malformed JSON fails loudly with deepseek_tools_bad_response', is_wp_error( $v ) && 'deepseek_tools_bad_response' === $v->get_error_code() && 1 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );

$wt_store();
wt_reset_tables();
$GLOBALS['CAPTURED_REQUESTS'] = [];
$GLOBALS['CAPTURE_FILTER'] = static function () {
    return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'error' => [ 'message' => 'The model failed to generate a complete response.' ], 'usage' => [ 'prompt_tokens' => 50 ] ] ) ];
};
$v = PressHub_AI_Web_Search::search( [ 'q' ] );
wt_check( 'Web Tools 200 body carrying an error fails loudly without success', is_wp_error( $v ) && 'deepseek_tools_generation_error' === $v->get_error_code() && 1 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );

$wt_store();
wt_reset_tables();
$GLOBALS['CAPTURED_REQUESTS'] = [];
$GLOBALS['CAPTURE_FILTER'] = static function () {
    return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'finish_reason' => 'content_filter', 'message' => [ 'content' => '', 'server_tool_calls' => [] ] ] ], 'usage' => [ 'prompt_tokens' => 50 ] ] ) ];
};
$v = PressHub_AI_Web_Search::search( [ 'q' ] );
wt_check( 'Web Tools content_filter refusal fails loudly and publishes no sources', is_wp_error( $v ) && 'deepseek_tools_content_filtered' === $v->get_error_code() );

// E. Other two modes unchanged: DeepSeek Search API still accepts plain models
//    and Gemini mode still resolves Gemini.
$GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => wt_providers() ], [
    'presshub_ai_research_search_mode'     => 'deepseek_search_api',
    'presshub_ai_research_search_provider' => 'deepseek-main',
] );
$v = PressHub_AI_Web_Search::resolve_provider_config( 'deepseek_search_api' );
wt_check( 'DeepSeek Search API mode is unchanged and needs no deepseek-flash model', ! is_wp_error( $v ) && 'deepseek_search_api' === ( $v['mode'] ?? '' ) && 'deepseek-chat' === ( $v['model'] ?? '' ) );
$GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => wt_providers() ], [
    'presshub_ai_research_search_mode'     => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
] );
$v = PressHub_AI_Web_Search::resolve_provider_config( 'gemini_search' );
wt_check( 'Gemini Search Grounding mode is unchanged', ! is_wp_error( $v ) && 'gemini_search' === ( $v['mode'] ?? '' ) && 'gemini' === ( $v['provider_type'] ?? '' ) );

@unlink( $log_file );
@unlink( $php_log );
PressHub_AI_Logger::set_log_file_path( null );

if ( $failures > 0 ) {
    echo "ResearchWebToolsTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ResearchWebToolsTest: ALL {$checks} CHECKS PASSED\nOK\n";
