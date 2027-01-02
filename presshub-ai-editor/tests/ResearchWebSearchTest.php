<?php
/**
 * Slice 1 of the Daily News Research Articles design (#411, issue #429):
 * web search providers, safe fetch guard, search settings and Web research
 * model row, server-console search test command.
 *
 * Acceptance tests written before the implementation (red first).
 */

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
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );

if ( ! class_exists( 'WP_CLI' ) ) {
    class WP_CLI {
        public static $commands = [];
        public static $logs = [];
        public static $successes = [];
        public static $errors = [];
        public static function add_command( $name, $callable ) { self::$commands[ $name ] = $callable; }
        public static function log( $message ) { self::$logs[] = (string) $message; }
        public static function success( $message ) { self::$successes[] = (string) $message; }
        public static function warning( $message ) { self::$logs[] = (string) $message; }
        public static function error( $message ) { self::$errors[] = (string) $message; throw new RuntimeException( 'wp-cli-error' ); }
    }
}

require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
require_once __DIR__ . '/settings-sections-helper.php';

$failures = [];
function rws_check( $label, $ok ) {
    global $failures;
    if ( ! $ok ) {
        $failures[] = $label;
    }
}

function rws_providers(): array {
    return [
        [ 'id' => 'gemini-main', 'type' => 'gemini', 'name' => 'Gemini', 'enabled' => true, 'api_key' => 'AIzaSyTESTKEY0000000000000000000000001', 'default_model' => 'gemini-3.1-flash', 'available_models' => [ 'gemini-3.1-flash' ] ],
        [ 'id' => 'deepseek-main', 'type' => 'deepseek', 'name' => 'DeepSeek', 'enabled' => true, 'api_key' => 'sk-dsTESTKEY0000000000000000000000001', 'default_model' => 'deepseek-chat', 'available_models' => [ 'deepseek-chat', 'deepseek-reasoner' ] ],
        [ 'id' => 'openai-main', 'type' => 'openai', 'name' => 'OpenAI', 'enabled' => true, 'api_key' => 'sk-openaiTESTKEY000000000000000000000001', 'default_model' => 'gpt-4o', 'available_models' => [ 'gpt-4o' ] ],
    ];
}

function rws_reset_tables(): void {
    global $wpdb;
    $wpdb->tables['wp_presshub_ai_token_logs'] = [];
    $wpdb->tables['wp_presshub_ai_generation_records'] = [];
    $wpdb->auto_increments['wp_presshub_ai_token_logs'] = 0;
    $wpdb->auto_increments['wp_presshub_ai_generation_records'] = 0;
}

function rws_token_rows(): array {
    global $wpdb;
    return $wpdb->tables['wp_presshub_ai_token_logs'] ?? [];
}

function rws_record_rows(): array {
    global $wpdb;
    return $wpdb->tables['wp_presshub_ai_generation_records'] ?? [];
}

function rws_gemini_response( array $chunks, string $answer = 'Grounded answer text', array $queries = [ 'q one', 'q two' ], array $usage = [ 'promptTokenCount' => 100, 'candidatesTokenCount' => 50, 'totalTokenCount' => 150 ], array $supports = [] ): array {
    $body = [
        'candidates' => [
            [
                'content' => [ 'parts' => [ [ 'text' => $answer ] ] ],
                'groundingMetadata' => [
                    'webSearchQueries' => $queries,
                    'groundingChunks'  => array_map( static function ( $c ) { return [ 'web' => $c ]; }, $chunks ),
                    'groundingSupports' => $supports,
                ],
            ],
        ],
        'usageMetadata' => $usage,
    ];
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => wp_json_encode( $body ) ];
}

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'upload_files', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();
PressHub_Social_Settings::get_instance()->register_settings();
PressHub_Settings_Registry::reset();
PressHub_Settings_Registry::ensure_registered();

// =========================================================================
// A. Settings, model row and Settings page (no outside calls on load).
// =========================================================================
$search_options = [
    'presshub_ai_research_search_mode',
    'presshub_ai_research_max_queries_per_topic',
    'presshub_ai_research_max_sources_per_topic',
    'presshub_ai_research_deepseek_fetch_top',
    'presshub_ai_research_search_provider',
    'presshub_ai_research_search_model',
    'presshub_ai_research_search_timeout',
];
foreach ( $search_options as $opt ) {
    $entry = PressHub_Settings_Registry::get( $opt );
    rws_check( "setting {$opt} is registered and rendered", is_array( $entry ) && 'active' === ( $entry['status'] ?? '' ) && ! empty( $entry['rendered'] ) );
}
rws_check( 'search mode default is gemini_search', 'gemini_search' === PressHub_Settings_Registry::default_value( 'presshub_ai_research_search_mode' ) );
rws_check( 'queries per topic default is 3', 3 === PressHub_Settings_Registry::default_value( 'presshub_ai_research_max_queries_per_topic' ) );
rws_check( 'sources per topic default is 6', 6 === PressHub_Settings_Registry::default_value( 'presshub_ai_research_max_sources_per_topic' ) );
rws_check( 'fetch top default is 3', 3 === PressHub_Settings_Registry::default_value( 'presshub_ai_research_deepseek_fetch_top' ) );
rws_check( 'search settings belong to Daily Briefing', 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_search_mode' ) && 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_max_queries_per_topic' ) && 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_max_sources_per_topic' ) && 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_deepseek_fetch_top' ) );
rws_check( 'model row options belong to AI models', 'ai-models' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_search_provider' ) && 'ai-models' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_search_model' ) && 'ai-models' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_search_timeout' ) );

$defs = PressHub_Settings_Sections::definitions();
rws_check( 'Daily Briefing has the Research articles group', isset( $defs['daily-briefing']['groups']['briefing-research'] ) && false !== strpos( $defs['daily-briefing']['groups']['briefing-research'], 'Research' ) );
rws_check( 'briefing_groups includes briefing-research', isset( PressHub_AI_Settings_Render::briefing_groups()['briefing-research'] ) );

// Sanitizers / getters.
$has_sanitizers = method_exists( 'PressHub_AI_Settings_Storage', 'sanitize_research_search_mode' )
    && method_exists( 'PressHub_AI_Settings_Storage', 'sanitize_research_max_queries_per_topic' )
    && method_exists( 'PressHub_AI_Settings_Storage', 'sanitize_research_max_sources_per_topic' )
    && method_exists( 'PressHub_AI_Settings_Storage', 'sanitize_research_deepseek_fetch_top' );
rws_check( 'search setting sanitizers exist', $has_sanitizers );
rws_check( 'sanitize mode allows the three search modes', $has_sanitizers && 'gemini_search' === PressHub_AI_Settings_Storage::sanitize_research_search_mode( 'gemini_search' ) && 'deepseek_search_api' === PressHub_AI_Settings_Storage::sanitize_research_search_mode( 'deepseek_search_api' ) && 'deepseek_web_tools' === PressHub_AI_Settings_Storage::sanitize_research_search_mode( 'deepseek_web_tools' ) );
rws_check( 'sanitize mode refuses an unknown mode', $has_sanitizers && 'gemini_search' === PressHub_AI_Settings_Storage::sanitize_research_search_mode( 'nonsense' ) );
rws_check( 'sanitize max queries clamps 1-6', $has_sanitizers && 1 === PressHub_AI_Settings_Storage::sanitize_research_max_queries_per_topic( 0 ) && 6 === PressHub_AI_Settings_Storage::sanitize_research_max_queries_per_topic( 99 ) && 3 === PressHub_AI_Settings_Storage::sanitize_research_max_queries_per_topic( 'abc' ) );
rws_check( 'sanitize max sources clamps 2-12', $has_sanitizers && 2 === PressHub_AI_Settings_Storage::sanitize_research_max_sources_per_topic( 1 ) && 12 === PressHub_AI_Settings_Storage::sanitize_research_max_sources_per_topic( 99 ) && 6 === PressHub_AI_Settings_Storage::sanitize_research_max_sources_per_topic( 'abc' ) );
rws_check( 'sanitize fetch top clamps 0-5', $has_sanitizers && 0 === PressHub_AI_Settings_Storage::sanitize_research_deepseek_fetch_top( -2 ) && 5 === PressHub_AI_Settings_Storage::sanitize_research_deepseek_fetch_top( 99 ) && 3 === PressHub_AI_Settings_Storage::sanitize_research_deepseek_fetch_top( 'abc' ) );
$GLOBALS['OPTIONS_STORE'] = [];
$has_getters = method_exists( 'PressHub_AI_Settings_Storage', 'get_research_search_mode' )
    && method_exists( 'PressHub_AI_Settings_Storage', 'get_research_max_queries_per_topic' )
    && method_exists( 'PressHub_AI_Settings_Storage', 'get_research_max_sources_per_topic' )
    && method_exists( 'PressHub_AI_Settings_Storage', 'get_research_deepseek_fetch_top' );
rws_check( 'search setting getters exist', $has_getters );
rws_check( 'getters return defaults when unset', $has_getters && 'gemini_search' === PressHub_AI_Settings_Storage::get_research_search_mode() && 3 === PressHub_AI_Settings_Storage::get_research_max_queries_per_topic() && 6 === PressHub_AI_Settings_Storage::get_research_max_sources_per_topic() && 3 === PressHub_AI_Settings_Storage::get_research_deepseek_fetch_top() );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_search_mode'] = 'deepseek_search_api';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_sources_per_topic'] = '9';
rws_check( 'getters return stored sanitized values', $has_getters && 'deepseek_search_api' === PressHub_AI_Settings_Storage::get_research_search_mode() && 9 === PressHub_AI_Settings_Storage::get_research_max_sources_per_topic() );

// Model row.
$rows = PressHub_Model_Tasks::rows();
rws_check( 'Web research model row exists', isset( $rows['research_search'] ) );
if ( isset( $rows['research_search'] ) ) {
    $row = $rows['research_search'];
    rws_check( 'row label is Web research', 'Web research' === $row['label'] );
    rws_check( 'row kind text and module research_search', 'text' === $row['kind'] && 'research_search' === $row['module'] );
    rws_check( 'row options match the design', 'presshub_ai_research_search_provider' === $row['provider'] && 'presshub_ai_research_search_model' === $row['model'] && isset( $row['params']['presshub_ai_research_search_timeout'] ) );
    rws_check( 'row feature points at Daily Briefing research group', [ 'daily-briefing', 'briefing-research' ] === $row['feature'] );
}
rws_check( 'MODEL_OPTIONS includes the Web research model', ( PressHub_Model_Tasks::MODEL_OPTIONS['presshub_ai_research_search_model'] ?? '' ) === 'text' );
rws_check( 'Web research is not a Flex or Batch task', ! isset( PressHub_Model_Tasks::flex_tasks()['research_search'] ) && ! isset( PressHub_Model_Tasks::batch_tasks()['research_search'] ) );

$GLOBALS['OPTIONS_STORE'] = [
    'presshub_ai_configured_providers' => rws_providers(),
    'presshub_ai_research_search_provider' => 'gemini-main',
];
$resolved = PressHub_Model_Tasks::resolve( 'research_search' );
rws_check( 'Web research resolves its provider and model', 'Gemini' === ( $resolved['provider'] ?? '' ) && 'gemini-3.1-flash' === ( $resolved['model'] ?? '' ) );

$GLOBALS['CAPTURED_REQUESTS'] = [];
$GLOBALS['CAPTURED_GETS']     = [];
$daily = presshub_test_render_section( 'daily-briefing' );
rws_check( 'Daily Briefing renders the Research articles group', false !== strpos( $daily, 'id="briefing-research"' ) );
rws_check( 'Research group explains the daily switch, approval and target status', false !== strpos( $daily, 'Research articles' ) && false !== strpos( $daily, 'When switched on, a daily run starts after the morning briefing and podcast' ) && false !== strpos( $daily, 'Team articles wait for the Approval Editor' ) && false !== strpos( $daily, 'single-writer articles follow the target status when the team is off' ) );
$mode_html = preg_match( '/<select[^>]+name="presshub_ai_research_search_mode".*?<\/select>/s', $daily, $mm ) ? $mm[0] : '';
rws_check( 'search mode select offers all three modes', '' !== $mode_html && false !== strpos( $mode_html, 'value="gemini_search"' ) && false !== strpos( $mode_html, 'value="deepseek_search_api"' ) && false !== strpos( $mode_html, 'value="deepseek_web_tools"' ) );
foreach ( [ 'presshub_ai_research_max_queries_per_topic', 'presshub_ai_research_max_sources_per_topic', 'presshub_ai_research_deepseek_fetch_top' ] as $opt ) {
    rws_check( "Daily Briefing renders field {$opt}", false !== strpos( $daily, 'name="' . $opt . '"' ) );
}
rws_check( 'Daily Briefing shows the read-only Web research model line', false !== strpos( $daily, 'data-model-task="research_search"' ) && false !== strpos( $daily, 'section=ai-models#model-research-search' ) );
rws_check( 'Daily Briefing does not render the Web research model fields', false === strpos( $daily, 'name="presshub_ai_research_search_provider"' ) && false === strpos( $daily, 'name="presshub_ai_research_search_model"' ) && false === strpos( $daily, 'name="presshub_ai_research_search_timeout"' ) );
$ai_models = presshub_test_render_section( 'ai-models' );
rws_check( 'AI models table has the Web research row', false !== strpos( $ai_models, 'id="model-research-search"' ) && false !== strpos( $ai_models, 'name="presshub_ai_research_search_provider"' ) && false !== strpos( $ai_models, 'name="presshub_ai_research_search_model"' ) && false !== strpos( $ai_models, 'name="presshub_ai_research_search_timeout"' ) );
// Rendering Settings and Connections must never call a search provider.
presshub_test_render_section( 'connections' );
PressHub_Model_Tasks::render_table();
rws_check( 'loading Settings and Connections makes no search provider call', empty( $GLOBALS['CAPTURED_REQUESTS'] ) && empty( $GLOBALS['CAPTURED_GETS'] ) );

// =========================================================================
// B. Save validation: search mode provider-type mismatch, warnings, no deadlock.
// =========================================================================
function rws_ajax_save( string $section, array $payload ): ?array {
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

rws_check( 'Web search settings validator exists', class_exists( 'PressHub_AI_Web_Search' ) && method_exists( 'PressHub_AI_Web_Search', 'validate_settings' ) );
if ( class_exists( 'PressHub_AI_Web_Search' ) ) {
    $GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => rws_providers() ], [
        'presshub_ai_research_search_mode'     => 'gemini_search',
        'presshub_ai_research_search_provider' => 'gemini-main',
    ] );
    $r = rws_ajax_save( 'daily-briefing', [ 'presshub_ai_research_search_mode' => 'deepseek_search_api' ] );
    rws_check( 'saving a mismatched search mode is refused with a field error', is_array( $r ) && false === $r['success'] && ! empty( $r['data']['field_errors']['presshub_ai_research_search_mode'] ) );
    rws_check( 'refused search mode save writes nothing', 'gemini_search' === get_option( 'presshub_ai_research_search_mode' ) );

    // Staging the provider first is allowed (with a warning) so the two
    // settings in different sections can be switched without a deadlock.
    $r = rws_ajax_save( 'ai-models', [ 'presshub_ai_research_search_provider' => 'deepseek-main' ] );
    rws_check( 'changing the Web research provider to DeepSeek saves with a warning', is_array( $r ) && true === $r['success'] && 'deepseek-main' === get_option( 'presshub_ai_research_search_provider' ) );
    $warn_fields = (array) ( $r['data']['model_warning_fields'] ?? [] );
    rws_check( 'the provider warning is on its field', ! empty( $warn_fields['presshub_ai_research_search_provider'] ) );

    $r = rws_ajax_save( 'daily-briefing', [ 'presshub_ai_research_search_mode' => 'deepseek_search_api' ] );
    rws_check( 'after staging the DeepSeek provider the DeepSeek search mode saves', is_array( $r ) && true === $r['success'] && 'deepseek_search_api' === get_option( 'presshub_ai_research_search_mode' ) );

    // Default provider mismatch: an OpenAI default cannot serve Gemini search.
    $GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => [ rws_providers()[2] ] ], [
        'presshub_ai_research_search_mode'     => 'gemini_search',
        'presshub_ai_research_search_provider' => '',
    ] );
    $r = rws_ajax_save( 'daily-briefing', [ 'presshub_ai_research_search_mode' => 'deepseek_search_api' ] );
    rws_check( 'changing search mode away from the default provider type is refused', is_array( $r ) && false === $r['success'] && ! empty( $r['data']['field_errors']['presshub_ai_research_search_mode'] ) );

    // No provider configured at all: saving the unchanged mode is not blocked.
    $GLOBALS['OPTIONS_STORE'] = [ 'presshub_ai_configured_providers' => [] ];
    $r = rws_ajax_save( 'daily-briefing', [ 'presshub_ai_research_search_mode' => 'gemini_search', 'presshub_ai_research_max_queries_per_topic' => '4' ] );
    rws_check( 'no provider configured does not block saving the Daily Briefing section', is_array( $r ) && true === $r['success'] && 4 === PressHub_AI_Settings_Storage::get_research_max_queries_per_topic() );
}

// =========================================================================
// C. Safe fetch guard (SSRF) and HTML stripping.
// =========================================================================
rws_check( 'safe fetch class exists', class_exists( 'PressHub_AI_Research_Web_Fetch' ) );
if ( class_exists( 'PressHub_AI_Research_Web_Fetch' ) ) {
    $fetch = 'PressHub_AI_Research_Web_Fetch';
    // Public IP literals accepted.
    rws_check( 'safe fetch accepts a public IPv4 https URL', true === $fetch::validate_url( 'https://93.184.216.34/article' ) );
    rws_check( 'safe fetch accepts a public IPv4 http URL', true === $fetch::validate_url( 'http://93.184.216.34/article' ) );
    rws_check( 'safe fetch accepts a public IPv6 URL', true === $fetch::validate_url( 'https://[2606:4700:4700::1111]/article' ) );

    $bad_urls = [
        'ftp://93.184.216.34/a' => 'unsupported_scheme',
        'javascript:alert(1)' => 'unsupported_scheme',
        'file:///etc/passwd' => 'unsupported_scheme',
        'https://user:pass@93.184.216.34/a' => 'userinfo_not_allowed',
        'http://93.184.216.34:8080/a' => 'invalid_port',
        'https://93.184.216.34:8443/a' => 'invalid_port',
        'http://127.0.0.1/' => 'private_address',
        'http://10.0.0.5/' => 'private_address',
        'http://172.16.0.1/' => 'private_address',
        'http://192.168.1.1/' => 'private_address',
        'http://169.254.169.254/latest' => 'private_address',
        'http://0.0.0.0/' => 'private_address',
        'http://100.64.0.1/' => 'private_address',
        'http://224.0.0.1/' => 'private_address',
        'http://[::1]/' => 'private_address',
        'http://[fe80::1]/' => 'private_address',
        'http://[fc00::1]/' => 'private_address',
        'http://[::ffff:127.0.0.1]/' => 'private_address',
        'http://[::ffff:10.0.0.1]/' => 'private_address',
        'http://localhost/' => 'private_address',
    ];
    foreach ( $bad_urls as $url => $code ) {
        $v = $fetch::validate_url( $url );
        rws_check( "safe fetch refuses {$url}", is_wp_error( $v ) && $code === $v->get_error_code() );
    }

    $fetch::set_resolver( static function ( $host ) {
        if ( 'internal.example.test' === $host ) { return [ '10.0.0.7' ]; }
        if ( 'mixed.example.test' === $host ) { return [ '93.184.216.34', '192.168.1.5' ]; }
        if ( 'public.example.test' === $host ) { return [ '93.184.216.34' ]; }
        if ( 'vertexaisearch.cloud.google.com' === $host ) { return [ '142.250.72.14' ]; }
        if ( 'fail.example.test' === $host ) { return new WP_Error( 'resolve_failed', 'DNS failed' ); }
        return [];
    } );
    rws_check( 'safe fetch rejects a host resolving to a private IP', is_wp_error( $fetch::validate_url( 'https://internal.example.test/a' ) ) && 'private_address' === $fetch::validate_url( 'https://internal.example.test/a' )->get_error_code() );
    rws_check( 'safe fetch rejects a host with any private resolved IP', is_wp_error( $fetch::validate_url( 'https://mixed.example.test/a' ) ) && 'private_address' === $fetch::validate_url( 'https://mixed.example.test/a' )->get_error_code() );
    rws_check( 'safe fetch accepts a host resolving to a public IP', true === $fetch::validate_url( 'https://public.example.test/a' ) );
    rws_check( 'safe fetch rejects a DNS failure', is_wp_error( $fetch::validate_url( 'https://fail.example.test/a' ) ) && 'resolve_failed' === $fetch::validate_url( 'https://fail.example.test/a' )->get_error_code() );

    // Fetch a public page, args and HTML stripping.
    $GLOBALS['CAPTURED_GETS'] = [];
    $GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
        if ( 'http://93.184.216.34/page' === $url ) {
            return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html; charset=UTF-8' ], 'body' => '<html><body><!--comment--><script>alert(1)</script><style>.x{display:none}</style><p>Hello <b>world</b> &amp; friends</p></body></html>' ];
        }
        return new WP_Error( 'unexpected', 'unexpected URL ' . $url );
    };
    $page = $fetch::fetch( 'http://93.184.216.34/page' );
    rws_check( 'safe fetch fetches and strips HTML to plain text', is_array( $page ) && false !== strpos( $page['text'], 'Hello world & friends' ) && false === strpos( $page['text'], 'alert(1)' ) && false === strpos( $page['text'], '<p>' ) && false === strpos( $page['text'], 'comment' ) );
    $args = $GLOBALS['CAPTURED_GETS'][0][1] ?? [];
    rws_check( 'safe fetch sends redirection 0 and timeout 10 and no cookies/auth', 0 === ( $args['redirection'] ?? -1 ) && 10 === ( $args['timeout'] ?? 0 ) && empty( $args['cookies'] ) && empty( $args['headers']['Authorization'] ?? null ) );

    // Redirects are followed manually and re-validated.
    $GLOBALS['CAPTURED_GETS'] = [];
    $GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
        if ( 'http://93.184.216.34/start' === $url ) {
            return [ 'response' => [ 'code' => 302 ], 'headers' => [ 'Location' => 'https://93.184.216.35/target' ], 'body' => '' ];
        }
        if ( 'https://93.184.216.35/target' === $url ) {
            return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/plain' ], 'body' => 'Final target text' ];
        }
        return new WP_Error( 'unexpected', 'unexpected URL ' . $url );
    };
    $page = $fetch::fetch( 'http://93.184.216.34/start' );
    rws_check( 'safe fetch follows a public redirect and returns the final URL', is_array( $page ) && 'https://93.184.216.35/target' === $page['url'] && false !== strpos( $page['text'], 'Final target text' ) && 2 === count( $GLOBALS['CAPTURED_GETS'] ) );

    $GLOBALS['CAPTURED_GETS'] = [];
    $GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
        return [ 'response' => [ 'code' => 302 ], 'headers' => [ 'Location' => 'http://127.0.0.1/secret' ], 'body' => '' ];
    };
    $v = $fetch::fetch( 'http://93.184.216.34/start' );
    rws_check( 'safe fetch refuses a redirect to a private address before requesting it', is_wp_error( $v ) && 'private_address' === $v->get_error_code() && 1 === count( $GLOBALS['CAPTURED_GETS'] ) );

    $GLOBALS['CAPTURED_GETS'] = [];
    $GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
        return [ 'response' => [ 'code' => 302 ], 'headers' => [ 'Location' => 'http://93.184.216.34/loop' ], 'body' => '' ];
    };
    $v = $fetch::fetch( 'http://93.184.216.34/start' );
    rws_check( 'safe fetch stops after 3 redirects', is_wp_error( $v ) && 'too_many_redirects' === $v->get_error_code() && count( $GLOBALS['CAPTURED_GETS'] ) === 4 );

    $GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) use ( $fetch ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => str_repeat( 'a', 2097152 ) ];
    };
    $v2 = $fetch::fetch( 'http://93.184.216.34/two-mb' );
    rws_check( 'safe fetch accepts a 2 MB HTML page under the 3 MB cap', is_array( $v2 ) && strlen( (string) ( $v2['text'] ?? '' ) ) === 2097152 );

    $GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) use ( $fetch ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => str_repeat( 'a', $fetch::MAX_BYTES + 1 ) ];
    };
    $v = $fetch::fetch( 'http://93.184.216.34/big' );
    rws_check( 'safe fetch refuses a response over the size cap', is_wp_error( $v ) && 'response_too_large' === $v->get_error_code() );

    $GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'image/png' ], 'body' => 'PNGDATA' ];
    };
    $v = $fetch::fetch( 'http://93.184.216.34/image.png' );
    rws_check( 'safe fetch accepts text and PDF content types only; other types are refused (#564 adds PDF)', is_wp_error( $v ) && 'unsupported_content_type' === $v->get_error_code() );

    $GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
        return [ 'response' => [ 'code' => 404 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => 'missing' ];
    };
    $v = $fetch::fetch( 'http://93.184.216.34/missing' );
    rws_check( 'safe fetch refuses a non-2xx response', is_wp_error( $v ) && 'http_error' === $v->get_error_code() );

    rws_check( 'safe fetch strip_html handles entities, comments and scripts', 'A & B' === trim( $fetch::strip_html( '<div><!--x--><script>bad()</script>A &amp; B</div>' ) ) );
    rws_check( 'safe fetch class documents the 3 MB / 10 s / 3 redirect limits', $fetch::MAX_BYTES === 3145728 && $fetch::TIMEOUT === 10 && $fetch::MAX_REDIRECTS === 3 );

    // Resolve redirect returns the final URL.
    $GLOBALS['CAPTURED_GETS'] = [];
    $GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
        if ( 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/abc' === $url ) {
            return [ 'response' => [ 'code' => 302 ], 'headers' => [ 'Location' => 'http://93.184.216.35/final' ], 'body' => '' ];
        }
        if ( 'http://93.184.216.35/final' === $url ) {
            return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => 'ok' ];
        }
        return new WP_Error( 'unexpected', 'unexpected URL ' . $url );
    };
    $final = $fetch::resolve_redirect( 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/abc' );
    rws_check( 'safe fetch resolves a public redirect URL', 'http://93.184.216.35/final' === $final );

    $GLOBALS['CAPTURED_GETS'] = [];
    $GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
        return [ 'response' => [ 'code' => 302 ], 'headers' => [ 'Location' => 'http://127.0.0.1/private' ], 'body' => '' ];
    };
    $v = $fetch::resolve_redirect( 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/abc' );
    rws_check( 'safe fetch resolve_redirect refuses a private target before requesting it', is_wp_error( $v ) && 'private_address' === $v->get_error_code() && 1 === count( $GLOBALS['CAPTURED_GETS'] ) );
    $fetch::set_resolver( null );
}

// =========================================================================
// D. Gemini Search Grounding adapter and facade.
// =========================================================================
rws_check( 'web search facade class exists', class_exists( 'PressHub_AI_Web_Search' ) );
if ( class_exists( 'PressHub_AI_Web_Search' ) && class_exists( 'PressHub_AI_Research_Web_Fetch' ) ) {
    $fetch = 'PressHub_AI_Research_Web_Fetch';
    $fetch::set_resolver( static function ( $host ) {
        if ( 'vertexaisearch.cloud.google.com' === $host ) { return [ '142.250.72.14' ]; }
        return [];
    } );

    // D1. Gemini success, grounding metadata, redirect resolution, unsafe chunk dropped, logs and record.
    rws_reset_tables();
    $GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => rws_providers() ], [
        'presshub_ai_research_search_mode'     => 'gemini_search',
        'presshub_ai_research_search_provider' => 'gemini-main',
        'presshub_ai_research_max_queries_per_topic' => '3',
        'presshub_ai_research_max_sources_per_topic' => '6',
        'presshub_ai_research_deepseek_fetch_top' => '3',
    ] );
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURED_GETS']     = [];
    $captured_post = null;
    $GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( &$captured_post ) {
        $captured_post = $req;
        return rws_gemini_response(
            [
                [ 'uri' => 'https://93.184.216.34/news-a', 'title' => 'News A' ],
                [ 'uri' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/abc', 'title' => 'News B' ],
                [ 'uri' => 'http://127.0.0.1/secret', 'title' => 'Bad' ],
            ],
            'Grounded answer text',
            [ 'q one', 'q two' ],
            [ 'promptTokenCount' => 100, 'candidatesTokenCount' => 50, 'totalTokenCount' => 150 ],
            [
                [ 'segment' => [ 'text' => 'Grounded answer' ], 'groundingChunkIndices' => [ 0 ] ],
                [ 'segment' => [ 'text' => 'with two sources' ], 'groundingChunkIndices' => [ 0, 1 ] ],
            ]
        );
    };
    $GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
        if ( 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/abc' === $url ) {
            return [ 'response' => [ 'code' => 302 ], 'headers' => [ 'Location' => 'http://93.184.216.35/final-b' ], 'body' => '' ];
        }
        if ( 'http://93.184.216.35/final-b' === $url ) {
            return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html>ok</html>' ];
        }
        return new WP_Error( 'unexpected', 'unexpected GET ' . $url );
    };
    $res = PressHub_AI_Web_Search::search( [ 'q one', 'q two' ] );
    rws_check( 'Gemini search returns a normalized result', is_array( $res ) && 'gemini_search' === ( $res['provider'] ?? '' ) );
    if ( is_array( $res ) ) {
        rws_check( 'Gemini result has synthesis, model, queries_run and usage', 'Grounded answer text' === ( $res['synthesis'] ?? '' ) && 'gemini-3.1-flash' === ( $res['model'] ?? '' ) && [ 'q one', 'q two' ] === ( $res['queries_run'] ?? [] ) && 100 === ( $res['usage']['prompt_tokens'] ?? -1 ) && 50 === ( $res['usage']['completion_tokens'] ?? -1 ) && 150 === ( $res['usage']['total_tokens'] ?? -1 ) );
        rws_check( 'Gemini keeps the two safe sources and resolves the redirect', 2 === count( $res['sources'] ?? [] ) );
        $by_url = [];
        foreach ( (array) ( $res['sources'] ?? [] ) as $s ) { $by_url[ $s['url'] ?? '' ] = $s; }
        rws_check( 'Gemini direct source is kept with title and snippet', isset( $by_url['https://93.184.216.34/news-a'] ) && 'News A' === $by_url['https://93.184.216.34/news-a']['title'] && false !== strpos( (string) ( $by_url['https://93.184.216.34/news-a']['snippet'] ?? '' ), 'Grounded answer' ) );
        rws_check( 'Gemini redirect source is resolved to its final URL', isset( $by_url['http://93.184.216.35/final-b'] ) && 'News B' === $by_url['http://93.184.216.35/final-b']['title'] && false === strpos( (string) ( $by_url['http://93.184.216.35/final-b']['snippet'] ?? '' ), 'Grounded' ) );
        rws_check( 'Gemini drops the unsafe chunk and records why', false === isset( $by_url['http://127.0.0.1/secret'] ) && in_array( 'unsafe_url', array_column( (array) ( $res['dropped'] ?? [] ), 'reason' ), true ) );
    }
    rws_check( 'Gemini made one grounding POST', 1 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );
    if ( is_array( $captured_post ) ) {
        [ $post_url, $post_args ] = $captured_post;
        rws_check( 'Gemini endpoint is generateContent without the key in the URL', 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash:generateContent' === $post_url && false === strpos( $post_url, 'AIza' ) );
        rws_check( 'Gemini sends the key in x-goog-api-key header', ( $post_args['headers']['x-goog-api-key'] ?? '' ) === 'AIzaSyTESTKEY0000000000000000000000001' );
        $body_str = (string) ( $post_args['body'] ?? '' );
        $body = json_decode( $body_str, true );
        rws_check( 'Gemini request pins google_search grounding and no JSON responseMimeType', false !== strpos( $body_str, '"google_search":{}' ) && false === strpos( $body_str, 'responseMimeType' ) );
        rws_check( 'Gemini request carries both queries and an untrusted-data instruction', false !== strpos( $body_str, 'q one' ) && false !== strpos( $body_str, 'q two' ) && isset( $body['systemInstruction']['parts'][0]['text'] ) && false !== stripos( $body['systemInstruction']['parts'][0]['text'], 'untrusted' ) );
    }
    $tlogs = rws_token_rows();
    $gem_logs = array_values( array_filter( $tlogs, static function ( $r ) { return 'research_web_search' === ( $r['action_trigger'] ?? '' ); } ) );
    rws_check( 'Gemini call is logged in the token log', count( $gem_logs ) >= 1 && 'gemini' === ( $gem_logs[0]['provider'] ?? '' ) && 'gemini-3.1-flash' === ( $gem_logs[0]['model'] ?? '' ) && 100 === (int) ( $gem_logs[0]['prompt_tokens'] ?? 0 ) && 50 === (int) ( $gem_logs[0]['completion_tokens'] ?? 0 ) );
    $meta_json = (string) ( $gem_logs[0]['metadata'] ?? '' );
    rws_check( 'Gemini token log metadata records queries and source URLs without the key', false !== strpos( $meta_json, 'q one' ) && false !== strpos( $meta_json, '93.184.216.34' ) && false === strpos( $meta_json, 'AIzaSyTESTKEY' ) );
    $recs = rws_record_rows();
    $gem_recs = array_values( array_filter( $recs, static function ( $r ) { return 'research_web_search' === ( $r['kind'] ?? '' ); } ) );
    rws_check( 'Gemini call has one research_web_search generation record', 1 === count( $gem_recs ) && 'success' === ( $gem_recs[0]['status'] ?? '' ) );
    if ( $gem_recs ) {
        $rec_all = implode( ' ', array_map( 'strval', $gem_recs[0] ) );
        rws_check( 'Gemini generation record keeps prompts, response and config', false !== strpos( (string) $gem_recs[0]['user_prompt'], 'q one' ) && false !== strpos( (string) $gem_recs[0]['response_text'], 'Grounded answer text' ) && false !== strpos( (string) $gem_recs[0]['config_json'], 'gemini_search' ) && false !== strpos( (string) $gem_recs[0]['config_json'], 'gemini-main' ) );
        rws_check( 'Gemini generation record never stores the API key', false === strpos( $rec_all, 'AIzaSyTESTKEY' ) );
    }

    // D2. Missing / mismatched provider fails loudly and makes no request.
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => rws_providers() ], [
        'presshub_ai_research_search_mode'     => 'gemini_search',
        'presshub_ai_research_search_provider' => 'deepseek-main',
    ] );
    $v = PressHub_AI_Web_Search::search( [ 'q' ] );
    rws_check( 'mode vs provider type mismatch fails loudly without calling a provider', is_wp_error( $v ) && 'search_provider_type_mismatch' === $v->get_error_code() && empty( $GLOBALS['CAPTURED_REQUESTS'] ) );

    $GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => rws_providers() ], [
        'presshub_ai_research_search_mode'     => 'deepseek_search_api',
        'presshub_ai_research_search_provider' => 'gemini-main',
    ] );
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $v = PressHub_AI_Web_Search::search( [ 'q' ] );
    rws_check( 'DeepSeek search mode with a Gemini provider fails loudly', is_wp_error( $v ) && 'search_provider_type_mismatch' === $v->get_error_code() && empty( $GLOBALS['CAPTURED_REQUESTS'] ) );

    $GLOBALS['OPTIONS_STORE'] = [ 'presshub_ai_configured_providers' => [] ];
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $v = PressHub_AI_Web_Search::search( [ 'q' ] );
    rws_check( 'no provider configured fails loudly without calling a fallback', is_wp_error( $v ) && 'missing_search_provider' === $v->get_error_code() && empty( $GLOBALS['CAPTURED_REQUESTS'] ) );

    $providers_no_gemini_key = rws_providers();
    $providers_no_gemini_key[0]['api_key'] = '';
    $GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => $providers_no_gemini_key ], [
        'presshub_ai_research_search_mode'     => 'gemini_search',
        'presshub_ai_research_search_provider' => 'gemini-main',
    ] );
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $v = PressHub_AI_Web_Search::search( [ 'q' ] );
    rws_check( 'a missing search API key fails loudly without falling back', is_wp_error( $v ) && 'missing_search_api_key' === $v->get_error_code() && empty( $GLOBALS['CAPTURED_REQUESTS'] ) );

    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $v = PressHub_AI_Web_Search::search( [ '   ', '' ] );
    rws_check( 'empty queries fail loudly without a provider call', is_wp_error( $v ) && 'no_search_queries' === $v->get_error_code() && empty( $GLOBALS['CAPTURED_REQUESTS'] ) );

    // D3. Gemini retries 429/5xx once, never 400/401/403; errors logged and masked.
    $gemini_ok_single = rws_gemini_response( [ [ 'uri' => 'https://93.184.216.34/only', 'title' => 'Only' ] ], 'Answer' );
    $set_gemini_store = static function () {
        $GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => rws_providers() ], [
            'presshub_ai_research_search_mode'     => 'gemini_search',
            'presshub_ai_research_search_provider' => 'gemini-main',
        ] );
    };

    $set_gemini_store();
    rws_reset_tables();
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $call = 0;
    $GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( &$call, $gemini_ok_single ) {
        $call++;
        if ( 1 === $call ) {
            return [ 'response' => [ 'code' => 429 ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => '{"error":{"message":"rate limited"}}' ];
        }
        return $gemini_ok_single;
    };
    $res = PressHub_AI_Web_Search::search( [ 'retry me' ], [ 'max_queries' => 1 ] );
    rws_check( 'Gemini retries a 429 once and succeeds', is_array( $res ) && 2 === count( $GLOBALS['CAPTURED_REQUESTS'] ) && 'gemini_search' === ( $res['provider'] ?? '' ) );
    $statuses = array_column( rws_token_rows(), 'status' );
    rws_check( 'Gemini logs both the failed attempt and the successful retry', in_array( 'error', $statuses, true ) && in_array( 'success', $statuses, true ) );
    rws_check( 'Gemini success after retry has one success generation record', 1 === count( array_filter( rws_record_rows(), static function ( $r ) { return 'research_web_search' === ( $r['kind'] ?? '' ) && 'success' === ( $r['status'] ?? '' ); } ) ) );

    $set_gemini_store();
    rws_reset_tables();
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURE_FILTER'] = static function () {
        return [ 'response' => [ 'code' => 500 ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => '{"error":{"message":"boom"}}' ];
    };
    $v = PressHub_AI_Web_Search::search( [ 'q' ] );
    rws_check( 'Gemini retries a 500 once then fails with a clear code', is_wp_error( $v ) && 'gemini_search_server_error' === $v->get_error_code() && 2 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );
    $err_recs = array_filter( rws_record_rows(), static function ( $r ) { return 'research_web_search' === ( $r['kind'] ?? '' ) && 'error' === ( $r['status'] ?? '' ); } );
    rws_check( 'Gemini failure leaves an error generation record', 1 === count( $err_recs ) );
    rws_check( 'Gemini failure logs token-log error rows', in_array( 'error', array_column( rws_token_rows(), 'status' ), true ) );

    foreach ( [ 400 => 'gemini_search_bad_request', 401 => 'gemini_search_unauthorized', 403 => 'gemini_search_unauthorized' ] as $http => $code ) {
        $set_gemini_store();
        rws_reset_tables();
        $GLOBALS['CAPTURED_REQUESTS'] = [];
        $GLOBALS['CAPTURE_FILTER'] = static function () use ( $http ) {
            return [ 'response' => [ 'code' => $http ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => '{"error":{"message":"bad request with key AIzaSyTESTKEY0000000000000000000000001"}}' ];
        };
        $v = PressHub_AI_Web_Search::search( [ 'q' ] );
        rws_check( "Gemini HTTP {$http} is not retried and fails with {$code}", is_wp_error( $v ) && $code === $v->get_error_code() && 1 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );
        $rows = rws_token_rows();
        $blob = json_encode( $rows );
        rws_check( "Gemini HTTP {$http} error logs never expose the API key", false !== strpos( $blob, $code ) && false === strpos( $blob, 'AIzaSyTESTKEY' ) );
        $rec_blob = json_encode( rws_record_rows() );
        rws_check( "Gemini HTTP {$http} record never exposes the API key", false === strpos( $rec_blob, 'AIzaSyTESTKEY' ) );
    }

    // D4. Max sources cap and query cap on Gemini.
    $set_gemini_store();
    $GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_sources_per_topic'] = '2';
    $GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_queries_per_topic'] = '2';
    rws_reset_tables();
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURE_FILTER'] = static function () {
        return rws_gemini_response(
            [
                [ 'uri' => 'https://93.184.216.34/1', 'title' => 'One' ],
                [ 'uri' => 'https://93.184.216.34/2', 'title' => 'Two' ],
                [ 'uri' => 'https://93.184.216.34/3', 'title' => 'Three' ],
                [ 'uri' => 'https://93.184.216.34/4', 'title' => 'Four' ],
            ],
            'Answer', [ 'q one', 'q two', 'q three' ]
        );
    };
    $res = PressHub_AI_Web_Search::search( [ 'q one', 'q two', 'q three' ] );
    rws_check( 'Gemini keeps all sources above the guidance cap (no editorial source drop)', is_array( $res ) && 4 === count( $res['sources'] ?? [] ) && empty( array_filter( (array) ( $res['dropped'] ?? [] ), static function ( $d ) { return 'max_sources' === ( $d['reason'] ?? '' ); } ) ) );
    rws_check( 'Gemini runs one grounding request for the topic', 1 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );
    rws_check( 'queries_run keeps all queries above the guidance query cap', is_array( $res ) && 3 === count( $res['queries_run'] ?? [] ) );

    $fetch::set_resolver( null );
    unset( $GLOBALS['CAPTURE_FILTER'], $GLOBALS['GET_RESPONSE_FILTER'] );
}

// =========================================================================
// E. DeepSeek Search API adapter, merge/rank/drop/cap, errors and fetches.
// =========================================================================
if ( class_exists( 'PressHub_AI_Web_Search' ) && class_exists( 'PressHub_AI_Research_Web_Fetch' ) ) {
    $ds_store = static function ( array $extra = [] ) {
        $GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => rws_providers() ], [
            'presshub_ai_research_search_mode'     => 'deepseek_search_api',
            'presshub_ai_research_search_provider' => 'deepseek-main',
            'presshub_ai_research_max_queries_per_topic' => '2',
            'presshub_ai_research_max_sources_per_topic' => '4',
            'presshub_ai_research_deepseek_fetch_top' => '2',
        ], $extra );
    };

    // E1. Success: 2 queries (one long, not cut at 128), dedupe, low-score drop, cap, fetch top 2.
    $ds_store();
    rws_reset_tables();
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
        [ $url, $args ] = $req;
        $body = json_decode( (string) ( $args['body'] ?? '' ), true );
        if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
            $q = (string) ( $body['query'] ?? '' );
            if ( 'q one' === $q ) {
                return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
                    [ 'title' => 'A', 'url' => 'https://93.184.216.40/a', 'snippet' => 'Snip A', 'summary' => 'Summary A', 'score' => 2.8, 'date' => '2026-12-18', 'authority' => 3, 'site_name' => 'Site A' ],
                    [ 'title' => 'B', 'url' => 'https://93.184.216.40/b', 'snippet' => 'Snip B', 'score' => 1.2, 'authority' => -1 ],
                    [ 'title' => 'C', 'url' => 'https://93.184.216.40/c', 'snippet' => 'Snip C', 'score' => 1.8 ],
                    [ 'title' => 'Bad', 'url' => 'http://127.0.0.1/internal', 'snippet' => 'Snip bad', 'score' => 3.0 ],
                ] ] ) ];
            }
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
                [ 'title' => 'A', 'url' => 'https://93.184.216.40/a#frag', 'snippet' => 'Snip A2', 'score' => 2.2 ],
                [ 'title' => 'D', 'url' => 'https://93.184.216.40/d', 'snippet' => 'Snip D', 'score' => 2.5 ],
                [ 'title' => 'E', 'url' => 'https://93.184.216.40/e', 'summary' => 'Summary E only', 'score' => 1.9 ],
            ] ] ) ];
        }
        if ( 'https://api.deepseek.com/v1/tools/fetch' === $url ) {
            $u = (string) ( $body['url'] ?? '' );
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'url' => $u, 'title' => 'Fetched', 'content' => 'Fetched page text for ' . $u ] ) ];
        }
        return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
    };
    $long200 = str_repeat( 'b', 200 );
    $res = PressHub_AI_Web_Search::search( [ 'q one', $long200 ] );
    rws_check( 'DeepSeek search returns a normalized result', is_array( $res ) && 'deepseek_search_api' === ( $res['provider'] ?? '' ) && '' === ( $res['model'] ?? 'x' ) );
    if ( is_array( $res ) ) {
        rws_check( 'DeepSeek result lists queries run and reports no synthesis', [ 'q one', $long200 ] === ( $res['queries_run'] ?? [] ) && ! isset( $res['synthesis'] ) );
        $urls = array_column( $res['sources'], 'url' );
        rws_check( 'DeepSeek merges, dedupes, ranks, drops low scores and caps to 4 sources', [ 'https://93.184.216.40/a', 'https://93.184.216.40/d', 'https://93.184.216.40/e', 'https://93.184.216.40/c' ] === $urls );
        $by_url = [];
        foreach ( $res['sources'] as $s ) { $by_url[ $s['url'] ] = $s; }
        rws_check( 'DeepSeek top two sources get fetched content (Fetch API)', false !== strpos( (string) ( $by_url['https://93.184.216.40/a']['content'] ?? '' ), 'Fetched page text for https://93.184.216.40/a' ) && false !== strpos( (string) ( $by_url['https://93.184.216.40/d']['content'] ?? '' ), 'Fetched page text for https://93.184.216.40/d' ) );
        rws_check( 'DeepSeek unfetched sources have no content', ! array_key_exists( 'content', $by_url['https://93.184.216.40/e'] ) && ! array_key_exists( 'content', $by_url['https://93.184.216.40/c'] ) );
        rws_check( 'DeepSeek keeps fields (snippet fallback, score, date, authority)', 'Snip A' === $by_url['https://93.184.216.40/a']['snippet'] && 'Summary E only' === $by_url['https://93.184.216.40/e']['snippet'] && 2.8 === (float) $by_url['https://93.184.216.40/a']['score'] && '2026-12-18' === ( $by_url['https://93.184.216.40/a']['date'] ?? '' ) && 3 === (int) ( $by_url['https://93.184.216.40/a']['authority'] ?? 0 ) );
        $reasons = [];
        foreach ( $res['dropped'] as $d ) { $reasons[ $d['url'] ] = $d['reason']; }
        rws_check( 'DeepSeek records the dropped low-score source and the unsafe source', 'low_score' === ( $reasons['https://93.184.216.40/b'] ?? '' ) && 'unsafe_url' === ( $reasons['http://127.0.0.1/internal'] ?? '' ) );
        rws_check( 'DeepSeek usage counts search and fetch requests', 2 === ( $res['usage']['search_requests'] ?? -1 ) && 2 === ( $res['usage']['fetch_requests'] ?? -1 ) );
    }
    rws_check( 'DeepSeek made 2 search and 2 fetch requests', 4 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );
    $searches = [];
    $fetches  = [];
    foreach ( $GLOBALS['CAPTURED_REQUESTS'] as $req ) {
        [ $url, $args ] = $req;
        rws_check( 'DeepSeek sends its key in the Authorization header only', 'Bearer sk-dsTESTKEY0000000000000000000000001' === ( $args['headers']['Authorization'] ?? '' ) && false === strpos( $url, 'sk-ds' ) );
        $body = json_decode( (string) ( $args['body'] ?? '' ), true );
        if ( 'https://api.deepseek.com/v1/tools/search' === $url ) { $searches[] = $body; }
        elseif ( 'https://api.deepseek.com/v1/tools/fetch' === $url ) { $fetches[] = $body; }
        else { rws_check( 'DeepSeek called only its two documented endpoints', false ); }
    }
    rws_check( 'DeepSeek search sends the long query in full (no 128-character cut)', isset( $searches[1]['query'] ) && 200 === strlen( (string) $searches[1]['query'] ) && $long200 === $searches[1]['query'] );
    rws_check( 'DeepSeek search sends query and a bounded technical count', 'q one' === ( $searches[0]['query'] ?? '' ) && 12 === (int) ( $searches[0]['count'] ?? 0 ) );
    rws_check( 'DeepSeek fetches only the top kept URLs in rank order', [ 'https://93.184.216.40/a', 'https://93.184.216.40/d' ] === array_column( $fetches, 'url' ) );
    $trows = rws_token_rows();
    rws_check( 'DeepSeek logs every Search and Fetch request in the token log', 4 === count( $trows ) && 4 === count( array_filter( $trows, static function ( $r ) { return 'research_web_search' === ( $r['action_trigger'] ?? '' ) && 'deepseek' === ( $r['provider'] ?? '' ); } ) ) );
    rws_check( 'DeepSeek token logs record no API key', false === strpos( json_encode( $trows ), 'sk-dsTESTKEY' ) );
    $drecs = array_filter( rws_record_rows(), static function ( $r ) { return 'research_web_search' === ( $r['kind'] ?? '' ); } );
    rws_check( 'DeepSeek call has one generation record with config and result, no key', 1 === count( $drecs ) && false === strpos( json_encode( $drecs ), 'sk-dsTESTKEY' ) );
    $drec = array_values( $drecs )[0] ?? [];
    rws_check( 'DeepSeek generation record records mode, provider and source URLs', false !== strpos( (string) ( $drec['config_json'] ?? '' ), 'deepseek_search_api' ) && false !== strpos( (string) ( $drec['config_json'] ?? '' ), 'deepseek-main' ) && false !== strpos( (string) ( $drec['response_text'] ?? '' ), 'https://93.184.216.40/a' ) );

    // E2. Query length clamps at 10,000; fetch_top 0 makes no fetch; max queries caps.
    $ds_store( [ 'presshub_ai_research_deepseek_fetch_top' => '0' ] );
    rws_reset_tables();
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURE_FILTER'] = static function () {
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
            [ 'title' => 'X', 'url' => 'https://93.184.216.40/x', 'snippet' => 'x', 'score' => 2.0 ],
            [ 'title' => 'Y', 'url' => 'https://93.184.216.40/y', 'snippet' => 'y', 'score' => 2.0 ],
        ] ] ) ];
    };
    $res = PressHub_AI_Web_Search::search( [ str_repeat( 'c', 10050 ) ] );
    rws_check( 'DeepSeek clamps a query at 10,000 characters', is_array( $res ) && 1 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );
    $sent = json_decode( (string) ( $GLOBALS['CAPTURED_REQUESTS'][0][1]['body'] ?? '' ), true );
    rws_check( 'the clamped query is 10,000 characters long', 10000 === strlen( (string) ( $sent['query'] ?? '' ) ) );
    rws_check( 'fetch_top 0 makes no Fetch request and adds no content', is_array( $res ) && empty( array_filter( $res['sources'], static function ( $s ) { return isset( $s['content'] ); } ) ) );

    // Max queries cap: 3 supplied, setting 2 -> only first 2 run.
    $ds_store( [ 'presshub_ai_research_deepseek_fetch_top' => '0' ] );
    rws_reset_tables();
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $res = PressHub_AI_Web_Search::search( [ 'one', 'two', 'three' ] );
    rws_check( 'DeepSeek runs all supplied queries above the guidance query cap', is_array( $res ) && 3 === count( $GLOBALS['CAPTURED_REQUESTS'] ) && 3 === count( $res['queries_run'] ?? [] ) && [ 'one', 'two', 'three' ] === ( $res['queries_run'] ?? [] ) );

    // E3. Errors: 402/400 not retried; 429 retried; fetch refusal is non-fatal.
    foreach ( [ 400 => 'deepseek_search_bad_request', 401 => 'deepseek_search_unauthorized', 402 => 'deepseek_search_insufficient_balance', 403 => 'deepseek_search_forbidden', 413 => 'deepseek_search_payload_too_large' ] as $http => $code ) {
        $ds_store( [ 'presshub_ai_research_deepseek_fetch_top' => '0' ] );
        rws_reset_tables();
        $GLOBALS['CAPTURED_REQUESTS'] = [];
        $GLOBALS['CAPTURE_FILTER'] = static function () use ( $http ) {
            return [ 'response' => [ 'code' => $http ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => '{"error":{"message":"failure with sk-dsTESTKEY0000000000000000000000001"}}' ];
        };
        $v = PressHub_AI_Web_Search::search( [ 'q' ] );
        rws_check( "DeepSeek HTTP {$http} is not retried and fails with {$code}", is_wp_error( $v ) && $code === $v->get_error_code() && 1 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );
        rws_check( "DeepSeek HTTP {$http} logs and records no API key", false === strpos( json_encode( rws_token_rows() ) . json_encode( rws_record_rows() ), 'sk-dsTESTKEY' ) );
        $err = array_filter( rws_record_rows(), static function ( $r ) { return 'research_web_search' === ( $r['kind'] ?? '' ) && 'error' === ( $r['status'] ?? '' ); } );
        rws_check( "DeepSeek HTTP {$http} leaves an error generation record", 1 === count( $err ) );
    }

    $ds_store( [ 'presshub_ai_research_deepseek_fetch_top' => '0' ] );
    rws_reset_tables();
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $call = 0;
    $GLOBALS['CAPTURE_FILTER'] = static function () use ( &$call ) {
        $call++;
        if ( 1 === $call ) {
            return [ 'response' => [ 'code' => 429 ], 'body' => '{"error":{"message":"slow down"}}' ];
        }
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
            [ 'title' => 'R1', 'url' => 'https://93.184.216.40/r1', 'snippet' => 'r1', 'score' => 2.0 ],
            [ 'title' => 'R2', 'url' => 'https://93.184.216.40/r2', 'snippet' => 'r2', 'score' => 2.0 ],
        ] ] ) ];
    };
    $res = PressHub_AI_Web_Search::search( [ 'retry' ] );
    rws_check( 'DeepSeek retries a 429 once and succeeds', is_array( $res ) && 2 === count( $GLOBALS['CAPTURED_REQUESTS'] ) && 2 === count( $res['sources'] ?? [] ) );

    // Fetch refusal (403) is recorded but does not fail the search.
    $ds_store();
    rws_reset_tables();
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
        [ $url, $args ] = $req;
        $body = json_decode( (string) ( $args['body'] ?? '' ), true );
        if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
                [ 'title' => 'S1', 'url' => 'https://93.184.216.40/s1', 'snippet' => 's1', 'score' => 2.0 ],
                [ 'title' => 'S2', 'url' => 'https://93.184.216.40/s2', 'snippet' => 's2', 'score' => 2.0 ],
            ] ] ) ];
        }
        if ( 'https://api.deepseek.com/v1/tools/fetch' === $url ) {
            return [ 'response' => [ 'code' => 403 ], 'body' => '{"error":{"message":"fetch refused"}}' ];
        }
        return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
    };
    $res = PressHub_AI_Web_Search::search( [ 'q' ] );
    rws_check( 'a DeepSeek Fetch refusal does not fail the search', is_array( $res ) && 2 === count( $res['sources'] ?? [] ) && empty( array_filter( $res['sources'], static function ( $s ) { return isset( $s['content'] ); } ) ) );
    rws_check( 'the Fetch refusal is logged as an error row', in_array( 'error', array_column( rws_token_rows(), 'status' ), true ) );
    $rec_statuses = array_column( rws_record_rows(), 'status' );
    rws_check( 'the search generation record stays successful after a Fetch refusal', in_array( 'success', $rec_statuses, true ) );

    // DeepSeek server errors retry once and then fail plainly; missing key fails before HTTP.
    $ds_store( [ 'presshub_ai_research_deepseek_fetch_top' => '0' ] );
    rws_reset_tables();
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURE_FILTER'] = static function () {
        return [ 'response' => [ 'code' => 500 ], 'body' => '{"error":{"message":"boom"}}' ];
    };
    $v = PressHub_AI_Web_Search::search( [ 'q' ] );
    rws_check( 'DeepSeek retries a 5xx once then fails with deepseek_search_server_error', is_wp_error( $v ) && 'deepseek_search_server_error' === $v->get_error_code() && 2 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );
    rws_check( 'DeepSeek 5xx failure leaves an error generation record', 1 === count( array_filter( rws_record_rows(), static function ( $r ) { return 'research_web_search' === ( $r['kind'] ?? '' ) && 'error' === ( $r['status'] ?? '' ); } ) ) );

    $providers_no_ds_key = rws_providers();
    $providers_no_ds_key[1]['api_key'] = '';
    $GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => $providers_no_ds_key ], [
        'presshub_ai_research_search_mode'     => 'deepseek_search_api',
        'presshub_ai_research_search_provider' => 'deepseek-main',
    ] );
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $v = PressHub_AI_Web_Search::search( [ 'q' ] );
    rws_check( 'a missing DeepSeek search key fails loudly without falling back to another provider', is_wp_error( $v ) && 'missing_search_api_key' === $v->get_error_code() && empty( $GLOBALS['CAPTURED_REQUESTS'] ) );

    // Malformed JSON response fails loudly.
    $ds_store( [ 'presshub_ai_research_deepseek_fetch_top' => '0' ] );
    rws_reset_tables();
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURE_FILTER'] = static function () {
        return [ 'response' => [ 'code' => 200 ], 'body' => 'not json' ];
    };
    $v = PressHub_AI_Web_Search::search( [ 'q' ] );
    rws_check( 'DeepSeek malformed response fails loudly', is_wp_error( $v ) && 'deepseek_search_bad_response' === $v->get_error_code() && 1 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );

    // E4. Pure merge/rank/drop/cap rules.
    $mk = static function ( $url, $score = null, $title = '' ) {
        $s = [ 'title' => $title ?: $url, 'url' => $url, 'snippet' => 'snip' ];
        if ( null !== $score ) { $s['score'] = (float) $score; }
        return $s;
    };
    $m = PressHub_AI_Web_Search::merge_sources( [ $mk( 'https://Example.com:443/a#frag', 2.0 ), $mk( 'https://example.com/a', 1.9 ), $mk( 'https://example.com/b', 1.5 ) ], 10, false );
    rws_check( 'merge_sources dedupes by normalized address and keeps the first', 2 === count( $m['sources'] ) && 'https://Example.com:443/a#frag' === $m['sources'][0]['url'] );
    $m = PressHub_AI_Web_Search::merge_sources( [ $mk( 'https://example.com/a', 1.8 ), $mk( 'https://example.com/b', 2.5 ), $mk( 'https://example.com/c' ) ], 10, false );
    rws_check( 'merge_sources ranks scored sources descending, unscored last', [ 'https://example.com/b', 'https://example.com/a', 'https://example.com/c' ] === array_column( $m['sources'], 'url' ) );
    $m = PressHub_AI_Web_Search::merge_sources( [ $mk( 'https://example.com/a', 1.2 ), $mk( 'https://example.com/b', 1.4 ), $mk( 'https://example.com/c', 2.0 ) ], 10, true );
    rws_check( 'low scores are kept when dropping would leave fewer than two sources', 3 === count( $m['sources'] ) && empty( $m['dropped'] ) );
    $m = PressHub_AI_Web_Search::merge_sources( [ $mk( 'https://example.com/a', 1.2 ), $mk( 'https://example.com/b', 1.4 ), $mk( 'https://example.com/c', 2.0 ), $mk( 'https://example.com/d', 2.1 ) ], 10, true );
    rws_check( 'low scores under 1.5 are dropped when at least two sources remain', [ 'https://example.com/d', 'https://example.com/c' ] === array_column( $m['sources'], 'url' ) && 2 === count( $m['dropped'] ) && [ 'low_score', 'low_score' ] === array_column( $m['dropped'], 'reason' ) );
    $m = PressHub_AI_Web_Search::merge_sources( [ $mk( 'https://example.com/a', 3.0 ), $mk( 'https://example.com/b', 2.0 ), $mk( 'https://example.com/c', 1.9 ) ], 2, false );
    rws_check( 'merge_sources caps at max sources and records the cut', 2 === count( $m['sources'] ) && 1 === count( $m['dropped'] ) && 'max_sources' === $m['dropped'][0]['reason'] );
    $m = PressHub_AI_Web_Search::merge_sources( [ $mk( 'https://example.com/a', 1.0 ), $mk( 'https://example.com/b', 1.1 ) ], 10, false );
    rws_check( 'Gemini-style unscored/low-score results are only capped, not dropped by score', 2 === count( $m['sources'] ) && empty( $m['dropped'] ) );
}

// =========================================================================
// F. Server-console test command and generation kind labels.
// =========================================================================
if ( class_exists( 'PressHub_AI_Web_Search' ) ) {
    $GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => rws_providers() ], [
        'presshub_ai_research_search_mode'     => 'gemini_search',
        'presshub_ai_research_search_provider' => 'gemini-main',
    ] );
    $GLOBALS['CAPTURE_FILTER'] = static function () {
        return rws_gemini_response( [ [ 'uri' => 'https://93.184.216.34/cli', 'title' => 'CLI Story' ] ], 'CLI grounded answer', [ 'cli query' ] );
    };
    rws_reset_tables();
    if ( ! defined( 'WP_CLI' ) ) {
        define( 'WP_CLI', true );
    }
    WP_CLI::$commands = [];
    WP_CLI::$logs = [];
    WP_CLI::$successes = [];
    WP_CLI::$errors = [];
    PressHub_AI_Web_Search::register_cli();
    rws_check( 'the console search command is registered as presshub research search', isset( WP_CLI::$commands['presshub research search'] ) && is_callable( WP_CLI::$commands['presshub research search'] ) );
    PressHub_AI_Web_Search::cli_search( [ 'cli query' ], [] );
    $cli_out = implode( "\n", array_merge( WP_CLI::$logs, WP_CLI::$successes ) );
    rws_check( 'the console command prints provider, sources and grounded answer without the key', false !== strpos( $cli_out, 'gemini_search' ) && false !== strpos( $cli_out, 'CLI Story' ) && false !== strpos( $cli_out, 'https://93.184.216.34/cli' ) && false !== strpos( $cli_out, 'CLI grounded answer' ) && false === strpos( $cli_out, 'AIzaSyTESTKEY' ) );
    WP_CLI::$errors = [];
    try {
        PressHub_AI_Web_Search::cli_search( [], [] );
    } catch ( Throwable $t ) {
        // WP_CLI::error ends the command.
    }
    rws_check( 'the console command requires a query', 1 === count( WP_CLI::$errors ) && false !== strpos( WP_CLI::$errors[0], 'query' ) );
    unset( $GLOBALS['CAPTURE_FILTER'] );
}

// =========================================================================
// G. #462 (#455 slice 3): search language settings and source language tags.
// =========================================================================
$S462 = 'PressHub_AI_Settings_Storage';
$new_search_options = [
    'presshub_ai_research_search_languages',
    'presshub_ai_research_extra_search_languages',
    'presshub_ai_research_max_sources_per_website',
    'presshub_ai_research_min_source_languages',
];
foreach ( $new_search_options as $opt ) {
    $entry = PressHub_Settings_Registry::get( $opt );
    rws_check( "setting {$opt} is registered, active and rendered", is_array( $entry ) && 'active' === ( $entry['status'] ?? '' ) && ! empty( $entry['rendered'] ) && 'daily-briefing' === PressHub_Settings_Sections::section_of( $opt ) );
}
rws_check( 'search languages default is el,en,tr', [ 'el', 'en', 'tr' ] === PressHub_Settings_Registry::default_value( 'presshub_ai_research_search_languages' ) );
rws_check( 'extra languages default is on', 1 === (int) PressHub_Settings_Registry::default_value( 'presshub_ai_research_extra_search_languages' ) );
rws_check( 'max sources per website default is 2', 2 === (int) PressHub_Settings_Registry::default_value( 'presshub_ai_research_max_sources_per_website' ) );
rws_check( 'min source languages default is 1', 1 === (int) PressHub_Settings_Registry::default_value( 'presshub_ai_research_min_source_languages' ) );
$has_462_methods = method_exists( $S462, 'research_search_languages' ) && method_exists( $S462, 'research_extra_search_languages' ) && method_exists( $S462, 'sanitize_research_search_languages' ) && method_exists( $S462, 'get_research_search_languages' ) && method_exists( $S462, 'sanitize_research_extra_search_languages' ) && method_exists( $S462, 'get_research_extra_search_languages' ) && method_exists( $S462, 'sanitize_research_max_sources_per_website' ) && method_exists( $S462, 'get_research_max_sources_per_website' ) && method_exists( $S462, 'sanitize_research_min_source_languages' ) && method_exists( $S462, 'get_research_min_source_languages' );
rws_check( 'new search settings have fixed language lists, sanitizers and getters', $has_462_methods );
if ( $has_462_methods ) {
    rws_check( 'fixed search languages are el,en,tr and extra languages ar,he,fr,de,ru,es,it,zh', [ 'el', 'en', 'tr' ] === $S462::research_search_languages() && [ 'ar', 'he', 'fr', 'de', 'ru', 'es', 'it', 'zh' ] === $S462::research_extra_search_languages() );
    rws_check( 'search languages sanitizer keeps known codes in order and defaults when empty', [ 'el', 'en', 'tr' ] === $S462::sanitize_research_search_languages( [ 'tr', 'xx', 'el', 'en' ] ) && [ 'en', 'tr' ] === $S462::sanitize_research_search_languages( [ 'tr', 'en' ] ) && [ 'el', 'en', 'tr' ] === $S462::sanitize_research_search_languages( [] ) && [ 'el', 'en', 'tr' ] === $S462::get_research_search_languages() );
    rws_check( 'extra languages sanitizer is a checkbox and getter defaults on', 1 === $S462::sanitize_research_extra_search_languages( '1' ) && 0 === $S462::sanitize_research_extra_search_languages( '0' ) && true === $S462::get_research_extra_search_languages() );
    rws_check( 'max sources per website clamps 1-6 and defaults to 2', 1 === $S462::sanitize_research_max_sources_per_website( 0 ) && 6 === $S462::sanitize_research_max_sources_per_website( 99 ) && 2 === $S462::sanitize_research_max_sources_per_website( 'abc' ) && 2 === $S462::get_research_max_sources_per_website() );
    rws_check( 'min source languages clamps 1-3 and defaults to 1', 1 === $S462::sanitize_research_min_source_languages( 0 ) && 3 === $S462::sanitize_research_min_source_languages( 99 ) && 1 === $S462::sanitize_research_min_source_languages( 'abc' ) && 1 === $S462::get_research_min_source_languages() );
    $GLOBALS['OPTIONS_STORE']['presshub_ai_research_min_source_languages'] = '2';
    rws_check( 'a saved min source languages value of 2 is kept', 2 === $S462::get_research_min_source_languages() );
    unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_min_source_languages'] );
}
$daily462 = presshub_test_render_section( 'daily-briefing' );
foreach ( [ 'presshub_ai_research_search_languages', 'presshub_ai_research_max_sources_per_website', 'presshub_ai_research_min_source_languages' ] as $opt ) {
    rws_check( "field rendered for {$opt}", false !== strpos( $daily462, 'name="' . $opt ) );
}
rws_check( 'extra languages checkbox rendered', false !== strpos( $daily462, 'name="presshub_ai_research_extra_search_languages"' ) );
// Settings refuse queries below languages and min languages above languages.
$GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => rws_providers() ], [
    'presshub_ai_research_search_mode' => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_languages' => [ 'el', 'en', 'tr' ],
    'presshub_ai_research_max_queries_per_topic' => '3',
    'presshub_ai_research_min_source_languages' => '2',
] );
$val_queries = PressHub_AI_Web_Search::validate_settings( [ 'presshub_ai_research_max_queries_per_topic' => '1' ] );
rws_check( 'settings accept queries per topic below languages as guidance', [] === $val_queries );
$val_min = PressHub_AI_Web_Search::validate_settings( [ 'presshub_ai_research_search_languages' => [ 'el', 'en' ], 'presshub_ai_research_min_source_languages' => '3' ] );
rws_check( 'settings accept min source languages above languages as guidance', [] === $val_min );
rws_check( 'valid search language/query/min language values have no error', [] === PressHub_AI_Web_Search::validate_settings( [ 'presshub_ai_research_search_languages' => [ 'el', 'en' ], 'presshub_ai_research_max_queries_per_topic' => '2', 'presshub_ai_research_min_source_languages' => '2' ] ) );
$r = rws_ajax_save( 'daily-briefing', [ 'presshub_ai_research_max_queries_per_topic' => '1', 'presshub_ai_research_search_languages' => [ 'el', 'en', 'tr' ] ] );
rws_check( 'save accepts queries per topic below languages as guidance', is_array( $r ) && true === $r['success'] && '1' === (string) get_option( 'presshub_ai_research_max_queries_per_topic' ) );
$r = rws_ajax_save( 'daily-briefing', [ 'presshub_ai_research_search_languages' => [ 'el', 'en' ], 'presshub_ai_research_max_queries_per_topic' => '2', 'presshub_ai_research_min_source_languages' => '2', 'presshub_ai_research_max_sources_per_website' => '3', 'presshub_ai_research_extra_search_languages' => '0' ] );
rws_check( 'save accepts valid multilingual search settings', is_array( $r ) && true === $r['success'] && [ 'el', 'en' ] === get_option( 'presshub_ai_research_search_languages' ) && '3' === (string) get_option( 'presshub_ai_research_max_sources_per_website' ) && '0' === (string) get_option( 'presshub_ai_research_extra_search_languages' ) );

// DeepSeek Search tags each result with the language of the query that found it.
if ( class_exists( 'PressHub_AI_Web_Search' ) && class_exists( 'PressHub_AI_Research_Web_Fetch' ) ) {
    $GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => rws_providers() ], [
        'presshub_ai_research_search_mode' => 'deepseek_search_api',
        'presshub_ai_research_search_provider' => 'deepseek-main',
        'presshub_ai_research_max_queries_per_topic' => '3',
        'presshub_ai_research_max_sources_per_topic' => '4',
        'presshub_ai_research_deepseek_fetch_top' => '0',
    ] );
    rws_reset_tables();
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
        [ $url, $args ] = $req;
        $body = json_decode( (string) ( $args['body'] ?? '' ), true );
        if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
            $q = (string) ( $body['query'] ?? '' );
            $results = false !== strpos( $q, 'ελληνική' )
                ? [ [ 'title' => 'Ελληνική πηγή', 'url' => 'https://93.184.216.40/el1', 'snippet' => 'Ελληνικό κείμενο', 'score' => 3.0 ] ]
                : [ [ 'title' => 'English source', 'url' => 'https://93.184.216.40/en1', 'snippet' => 'English text', 'score' => 2.9 ] ];
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => $results ] ) ];
        }
        return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
    };
    $res = PressHub_AI_Web_Search::search( [
        [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '' ],
        [ 'query' => 'english research', 'language' => 'en', 'reason' => '' ],
    ], [ 'max_queries' => 2, 'max_sources' => 4, 'fetch_top' => 0 ] );
    $by_url = [];
    if ( is_array( $res ) ) {
        foreach ( (array) ( $res['sources'] ?? [] ) as $src ) { $by_url[ $src['url'] ?? '' ] = $src; }
    }
    rws_check( 'DeepSeek Search tags each source with its query language', is_array( $res ) && 'el' === ( $by_url['https://93.184.216.40/el1']['language'] ?? '' ) && 'en' === ( $by_url['https://93.184.216.40/en1']['language'] ?? '' ) );
    rws_check( 'search result keeps query entries with language and reason', is_array( $res ) && 'el' === ( $res['queries'][0]['language'] ?? '' ) && 'en' === ( $res['queries'][1]['language'] ?? '' ) );
    // Gemini mixed list: language is told from the text itself; unknown is never assumed Greek.
    $GLOBALS['OPTIONS_STORE'] = array_merge( [ 'presshub_ai_configured_providers' => rws_providers() ], [
        'presshub_ai_research_search_mode' => 'gemini_search',
        'presshub_ai_research_search_provider' => 'gemini-main',
        'presshub_ai_research_max_queries_per_topic' => '1',
        'presshub_ai_research_max_sources_per_topic' => '6',
    ] );
    rws_reset_tables();
    $GLOBALS['CAPTURE_FILTER'] = static function () {
        return rws_gemini_response( [
            [ 'uri' => 'https://93.184.216.34/gr', 'title' => 'Νέα για την Κύπρο και την κυβέρνηση' ],
            [ 'uri' => 'https://93.184.216.34/en', 'title' => 'Cyprus news update from the government' ],
            [ 'uri' => 'https://93.184.216.34/unknown', 'title' => '12345' ],
        ], 'Mixed answer', [ 'query' ] );
    };
    $gres = PressHub_AI_Web_Search::search( [ [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '' ] ], [ 'max_queries' => 1 ] );
    $glangs = [];
    if ( is_array( $gres ) ) {
        foreach ( (array) ( $gres['sources'] ?? [] ) as $src ) { $glangs[ $src['url'] ?? '' ] = $src['language'] ?? ''; }
    }
    rws_check( 'Gemini mixed results are tagged from their text (el, en) and unknown is not Greek', is_array( $gres ) && 'el' === ( $glangs['https://93.184.216.34/gr'] ?? '' ) && 'en' === ( $glangs['https://93.184.216.34/en'] ?? '' ) && 'unknown' === ( $glangs['https://93.184.216.34/unknown'] ?? '' ) );
}

rws_check( 'generation kinds include the three research kinds', in_array( 'research_topic_selection', PressHub_AI_Generation_Recorder::KINDS, true ) && in_array( 'research_web_search', PressHub_AI_Generation_Recorder::KINDS, true ) && in_array( 'research_article', PressHub_AI_Generation_Recorder::KINDS, true ) );
rws_check( 'generation kind labels exist for the research kinds', 'Research topic selection' === PressHub_AI_Generation_Inspector::kind_label( 'research_topic_selection' ) && 'Research web search' === PressHub_AI_Generation_Inspector::kind_label( 'research_web_search' ) && 'Research article' === PressHub_AI_Generation_Inspector::kind_label( 'research_article' ) );

// BCP-47 / POSIX locale tags normalize to primary language subtag while keeping unsupported languages rejected.
$bcp_norm = PressHub_AI_Web_Search::normalize_queries( [
    [ 'query' => 'Cyprus air connectivity', 'language' => 'en-gb', 'reason' => '' ],
    [ 'query' => 'Cyprus airport fares', 'language' => 'en_US', 'reason' => '', 'localization' => 'en-GB' ],
    [ 'query' => 'αεροδρόμια Κύπρου', 'language' => 'el-CY', 'reason' => '' ],
    [ 'query' => 'Kıbrıs havaalanı', 'language' => 'tr-TR', 'reason' => '' ],
] );
rws_check(
    'normalize_queries normalizes BCP-47/POSIX language tags and fills blank localization without overwriting explicit values',
    'en' === ( $bcp_norm[0]['language'] ?? '' ) && 'en-GB' === ( $bcp_norm[0]['localization'] ?? '' )
    && 'en' === ( $bcp_norm[1]['language'] ?? '' ) && 'en-GB' === ( $bcp_norm[1]['localization'] ?? '' )
    && 'el' === ( $bcp_norm[2]['language'] ?? '' ) && 'el-CY' === ( $bcp_norm[2]['localization'] ?? '' )
    && 'tr' === ( $bcp_norm[3]['language'] ?? '' ) && 'tr-TR' === ( $bcp_norm[3]['localization'] ?? '' )
);
rws_check( 'validate_query_entries accepts normalized BCP-47 tags for supported languages', true === PressHub_AI_Web_Search::validate_query_entries( $bcp_norm ) );
$bcp_bad_pt = PressHub_AI_Web_Search::validate_query_entries( [ [ 'query' => 'aeroporto Chipre', 'language' => 'pt-BR', 'reason' => '' ] ] );
$bcp_bad_xx = PressHub_AI_Web_Search::validate_query_entries( [ [ 'query' => 'cyprus test query', 'language' => 'xx-YY', 'reason' => '' ] ] );
$bcp_bad_jp = PressHub_AI_Web_Search::validate_query_entries( [ [ 'query' => 'cyprus test query', 'language' => 'jp', 'reason' => '' ] ] );
rws_check(
    'validate_query_entries still rejects unsupported primary languages (pt-BR, xx-YY, jp)',
    is_wp_error( $bcp_bad_pt ) && 'research_invalid_query_language' === $bcp_bad_pt->get_error_code()
    && is_wp_error( $bcp_bad_xx ) && 'research_invalid_query_language' === $bcp_bad_xx->get_error_code()
    && is_wp_error( $bcp_bad_jp ) && 'research_invalid_query_language' === $bcp_bad_jp->get_error_code()
);

if ( $failures ) {
    echo "FAIL\n";
    foreach ( $failures as $f ) {
        echo "  - {$f}\n";
    }
    exit( 1 );
}
echo "ResearchWebSearchTest: OK\n";
