<?php
/**
 * #474 (S2b): Academic search tool (OpenAlex + Crossref).
 *
 * Acceptance:
 *  - the academic_search tool is in the orchestrator registry, switched on by
 *    presshub_ai_research_academic_search_enabled;
 *  - the OpenAlex key (masked secret) and contact email live in Connections,
 *    no remote call happens on page load, the test records to
 *    PressHub_Connection_Status, Setup Check blocks an invalid connection;
 *  - results from both sources are merged, deduped by DOI, cleaned, have
 *    public https URLs validated by the safe-link check, drop unsafe records
 *    with recorded reasons and apply the source/website/query caps with
 *    recorded Knowledge Cuts; results, no results, errors and switch off are
 *    covered with mocked HTTP.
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
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
require_once __DIR__ . '/settings-sections-helper.php';

$failures = 0;
$checks   = 0;
function ac_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$A = 'PressHub_AI_Academic_Search';
$O = 'PressHub_AI_Research_Orchestrator';
$S = 'PressHub_AI_Settings_Storage';
$E = 'PressHub_AI_Research_Evidence';
ac_check( 'academic search class exists', class_exists( $A ) );

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Token_Logger::create_table();
PressHub_AI_Audit_Logger::create_table();
PressHub_AI_Journalist_Questions::create_table();
if ( class_exists( $O ) ) {
    $O::create_table();
}

function ac_ajax( callable $fn, array $post ): ?array {
    $_POST                     = array_merge( [ 'nonce' => 'valid_nonce' ], $post );
    $_REQUEST                  = $_POST;
    $GLOBALS['NONCE_VALID']    = ( 'valid_nonce' === (string) ( $post['nonce'] ?? 'valid_nonce' ) );
    $GLOBALS['JSON_RESPONSES'] = [];
    try {
        $fn();
    } catch ( Throwable $t ) {
        // wp_send_json_* stubs throw to finish the request.
    }
    $_POST = [];
    $r     = end( $GLOBALS['JSON_RESPONSES'] );
    return is_array( $r ) ? $r : null;
}

function ac_reset_http(): void {
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURED_GETS']     = [];
    $GLOBALS['CAPTURED_OTHER']    = [];
}

function ac_http_calls(): int {
    return count( $GLOBALS['CAPTURED_REQUESTS'] ?? [] ) + count( $GLOBALS['CAPTURED_GETS'] ?? [] ) + count( $GLOBALS['CAPTURED_OTHER'] ?? [] );
}

function ac_providers(): array {
    return [
        [ 'id' => 'gemini-main', 'type' => 'gemini', 'name' => 'Gemini', 'enabled' => true, 'api_key' => 'AIzaSyTESTKEY0000000000000000000000001', 'default_model' => 'gemini-2.5-pro', 'available_models' => [ 'gemini-2.5-pro' ] ],
    ];
}

function ac_reset( array $over = [] ): void {
    global $wpdb;
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_configured_providers' => ac_providers(),
        'presshub_ai_research_articles_enabled' => 1,
        'presshub_ai_research_orchestrator_provider' => 'gemini-main',
        'presshub_ai_research_orchestrator_model' => 'gemini-2.5-pro',
        'presshub_ai_research_academic_search_enabled' => 1,
        'presshub_ai_research_academic_contact_email' => 'newsroom@example.test',
        'presshub_ai_research_academic_openalex_api_key' => 'oa-test-secret-key-0001',
    ], $over );
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['POSTS_STORE']     = [];
    $GLOBALS['CAPTURE_FILTER']  = null;
    $GLOBALS['GET_RESPONSE_FILTER'] = null;
    $GLOBALS['TRANSIENT_STORE'] = [];
    $wpdb->tables['wp_presshub_research_orchestrator_results'] = [];
    $wpdb->tables['wp_presshub_ai_generation_records'] = [];
    $wpdb->tables['wp_presshub_ai_token_logs'] = [];
    $wpdb->tables['wp_presshub_ai_audit_logs'] = [];
    $wpdb->auto_increments['wp_presshub_research_orchestrator_results'] = 0;
    $wpdb->auto_increments['wp_presshub_ai_generation_records'] = 0;
    $wpdb->auto_increments['wp_presshub_ai_token_logs'] = 0;
    if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
        PressHub_AI_Knowledge_Cuts::clear_pending();
        PressHub_AI_Knowledge_Cuts::clear_last_material();
    }
    ac_reset_http();
    PressHub_AI_Research_Web_Fetch::set_resolver( static function ( $host ) { return [ '93.184.216.34' ]; } );
}

function ac_openalex_ok( array $results ): array {
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => wp_json_encode( [ 'meta' => [ 'count' => count( $results ) ], 'results' => $results ] ) ];
}
function ac_crossref_ok( array $items ): array {
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => wp_json_encode( [ 'status' => 'ok', 'message' => [ 'total-results' => count( $items ), 'items' => $items ] ] ) ];
}
function ac_works_a(): array {
    return [
        [
            'id' => 'https://openalex.org/W1',
            'doi' => 'https://doi.org/10.1234/alpha',
            'title' => 'Climate policy in small islands',
            'publication_year' => 2024,
            'publication_date' => '2024-05-01',
            'language' => 'en',
            'authorships' => [
                [ 'author' => [ 'display_name' => 'Ada Lovelace' ] ],
                [ 'author' => [ 'display_name' => 'Nikos Test' ] ],
            ],
            'primary_location' => [ 'landing_page_url' => 'https://example.test/alpha', 'source' => [ 'display_name' => 'Journal of Tests' ] ],
            'abstract_inverted_index' => [ 'Climate' => [ 0 ], 'policy' => [ 1 ], 'matters' => [ 2 ] ],
        ],
        [
            'id' => 'https://openalex.org/W2',
            'doi' => null,
            'title' => 'Private report',
            'publication_year' => 2023,
            'language' => 'en',
            'authorships' => [],
            'primary_location' => [ 'landing_page_url' => 'https://10.0.0.5/private', 'source' => [ 'display_name' => 'Hidden Press' ] ],
            'abstract_inverted_index' => [ 'Secret' => [ 0 ] ],
        ],
    ];
}
function ac_crossref_items(): array {
    return [
        [
            'DOI' => '10.1234/alpha',
            'title' => [ 'Climate policy in small islands (Crossref)' ],
            'author' => [ [ 'given' => 'Ada', 'family' => 'Lovelace' ] ],
            'issued' => [ 'date-parts' => [ [ 2024, 5, 1 ] ] ],
            'container-title' => [ 'Journal of Tests' ],
            'publisher' => 'Test Press',
            'abstract' => '<jats:p>Duplicate record.</jats:p>',
            'URL' => 'https://example.test/alpha',
            'language' => 'en',
        ],
        [
            'DOI' => '10.5555/gamma',
            'title' => [ 'Testing academic search' ],
            'author' => [ [ 'given' => 'Maria', 'family' => 'Curie' ] ],
            'issued' => [ 'date-parts' => [ [ 2022, 3, 4 ] ] ],
            'container-title' => [ 'Journal of Tests' ],
            'publisher' => 'Test Press',
            'abstract' => '<jats:p>A short abstract about testing.</jats:p>',
            'URL' => 'https://example.test/gamma',
            'language' => 'en',
        ],
    ];
}
function ac_filter( array $openalex, array $crossref ): callable {
    return static function ( $url ) use ( $openalex, $crossref ) {
        if ( false !== strpos( (string) $url, 'api.openalex.org/works' ) ) {
            return $openalex;
        }
        if ( false !== strpos( (string) $url, 'api.crossref.org/works' ) ) {
            return $crossref;
        }
        return null;
    };
}
function ac_request_url( int $index = 0 ): string {
    $gets = $GLOBALS['CAPTURED_GETS'] ?? [];
    return (string) ( $gets[ $index ][0] ?? '' );
}
function ac_request_query( int $index = 0 ): array {
    $url = ac_request_url( $index );
    $q   = [];
    $parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url );
    if ( is_array( $parts ) && isset( $parts['query'] ) ) {
        parse_str( (string) $parts['query'], $q );
    }
    return $q;
}

// ---------------------------------------------------------------------
// 1. Settings, Connections, rendering and Setup Check.
// ---------------------------------------------------------------------
ac_reset();
$all = PressHub_Settings_Registry::all();
$en = $all['presshub_ai_research_academic_search_enabled'] ?? null;
ac_check( 'academic search switch registered active/rendered/checkbox/default on in Daily Briefing', is_array( $en ) && 'active' === ( $en['status'] ?? '' ) && ! empty( $en['rendered'] ) && ! empty( $en['checkbox'] ) && 1 === (int) ( $en['default'] ?? -1 ) && 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_academic_search_enabled' ) );
$conn = [
    'presshub_ai_research_academic_contact_email' => false,
    'presshub_ai_research_academic_openalex_api_key' => true,
    'presshub_ai_remove_research_academic_openalex_api_key' => false,
];
foreach ( $conn as $key => $is_secret ) {
    $e = $all[ $key ] ?? null;
    $rendered_ok = 'presshub_ai_remove_research_academic_openalex_api_key' === $key || ! empty( $e['rendered'] );
    ac_check( "connection setting {$key} registered active in Connections", is_array( $e ) && 'active' === ( $e['status'] ?? '' ) && $rendered_ok && 'connections' === PressHub_Settings_Sections::section_of( $key ) && $is_secret === ! empty( $e['secret'] ) );
}
ac_check( 'OpenAlex key removal option removes the key', 'presshub_ai_research_academic_openalex_api_key' === (string) ( $all['presshub_ai_remove_research_academic_openalex_api_key']['removes'] ?? '' ) );
ac_check( 'Connections has the academic-search group', isset( PressHub_Settings_Sections::definitions()['connections']['groups']['academic-search'] ) );

$GLOBALS['OPTIONS_STORE'] = [];
ac_check( 'academic switch sanitizer/getter default on', method_exists( $S, 'sanitize_research_academic_search_enabled' ) && method_exists( $S, 'get_research_academic_search_enabled' ) && true === $S::get_research_academic_search_enabled() && 0 === $S::sanitize_research_academic_search_enabled( '0' ) && 1 === $S::sanitize_research_academic_search_enabled( 'on' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_search_enabled'] = 0;
ac_check( 'academic switch getter reads off', method_exists( $S, 'get_research_academic_search_enabled' ) && false === $S::get_research_academic_search_enabled() );
$GLOBALS['OPTIONS_STORE'] = [];
ac_check( 'contact email sanitizer trims and rejects invalid', method_exists( $S, 'sanitize_research_academic_contact_email' ) && 'newsroom@example.test' === $S::sanitize_research_academic_contact_email( '  newsroom@example.test ' ) && '' === $S::sanitize_research_academic_contact_email( 'not-an-email' ) && '' === $S::sanitize_research_academic_contact_email( '' ) );
ac_check( 'OpenAlex key sanitizer keeps stored value on empty/masked and remove clears it', method_exists( $S, 'sanitize_research_academic_openalex_api_key' ) && method_exists( $S, 'get_research_academic_openalex_api_key' ) );
if ( method_exists( $S, 'sanitize_research_academic_openalex_api_key' ) ) {
    $GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_openalex_api_key'] = 'stored-key-123';
    $S::sanitize_research_academic_openalex_api_key( '' );
    ac_check( 'empty post keeps the OpenAlex key', 'stored-key-123' === $S::get_research_academic_openalex_api_key() );
    $S::sanitize_research_academic_openalex_api_key( '••••••••' );
    ac_check( 'masked post keeps the OpenAlex key', 'stored-key-123' === $S::get_research_academic_openalex_api_key() );
    $S::sanitize_research_academic_openalex_api_key( 'new-key-456' );
    ac_check( 'new OpenAlex key replaces the stored one', 'new-key-456' === $S::get_research_academic_openalex_api_key() );
    if ( method_exists( $S, 'sanitize_remove_research_academic_openalex_api_key' ) ) {
        $S::sanitize_remove_research_academic_openalex_api_key( '1' );
        ac_check( 'remove clears the OpenAlex key', '' === $S::get_research_academic_openalex_api_key() );
    } else {
        ac_check( 'remove clears the OpenAlex key', false );
    }
}

ac_reset();
$daily_html = presshub_test_render_section( 'daily-briefing' );
ac_check( 'Daily Briefing Research articles renders the academic search switch', false !== strpos( $daily_html, 'name="presshub_ai_research_academic_search_enabled"' ) && false !== strpos( $daily_html, 'Academic search' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_openalex_api_key'] = 'oa-very-secret-value-999';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_contact_email'] = 'newsroom@example.test';
$GLOBALS['CAPTURE_FILTER'] = static function () { return new WP_Error( 'blocked', 'HTTP blocked' ); };
$GLOBALS['GET_RESPONSE_FILTER'] = static function () { return new WP_Error( 'blocked', 'HTTP blocked' ); };
ac_reset_http();
$conn_html = presshub_test_render_section( 'connections' );
ac_check( 'Connections renders Academic search fields, test button and never the saved key', false !== strpos( $conn_html, 'id="academic-search"' ) && false !== strpos( $conn_html, 'name="presshub_ai_research_academic_contact_email"' ) && false !== strpos( $conn_html, 'name="presshub_ai_research_academic_openalex_api_key"' ) && false !== strpos( $conn_html, 'id="presshub-ai-test-academic-search"' ) && false === strpos( $conn_html, 'oa-very-secret-value-999' ) );
ac_check( 'loading Connections makes no remote request for academic search', 0 === ac_http_calls() );

if ( class_exists( $A ) ) {
// Setup Check blocks an invalid academic connection only while on and research articles on.
ac_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_contact_email'] = '';
unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_openalex_api_key'] );
$problems = PressHub_Setup_Check::problems();
$hit = null;
foreach ( $problems as $item ) {
    if ( false !== stripos( (string) ( $item['text'] ?? '' ), 'academic search' ) ) { $hit = $item; break; }
}
ac_check( 'Setup Check reports missing academic connection', is_array( $hit ) && false !== strpos( (string) ( $hit['url'] ?? '' ), 'academic-search' ) && '' !== (string) ( $hit['link'] ?? '' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_search_enabled'] = 0;
$texts_off = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
ac_check( 'Setup Check stays quiet when academic search is off', false === stripos( $texts_off, 'academic search' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_search_enabled'] = 1;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_contact_email'] = 'newsroom@example.test';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_openalex_api_key'] = 'oa-test-secret-key-0001';
ac_check( 'valid academic connection clears the Setup Check problem', '' === $A::setup_problem() && is_array( $A::configuration() ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_contact_email'] = 'bad-email';
ac_check( 'invalid contact email fails configuration loudly', is_wp_error( $A::configuration() ) && 'academic_contact_email_invalid' === $A::configuration()->get_error_code() );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_contact_email'] = 'newsroom@example.test';
unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_openalex_api_key'] );
ac_check( 'missing OpenAlex key fails configuration loudly', is_wp_error( $A::configuration() ) && 'academic_openalex_key_missing' === $A::configuration()->get_error_code() );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_openalex_api_key'] = 'oa-test-secret-key-0001';
$bad_save = $A::validate_settings( [ 'presshub_ai_research_academic_contact_email' => 'bad-email' ] );
ac_check( 'invalid contact email is refused before saving', is_array( $bad_save ) && isset( $bad_save['presshub_ai_research_academic_contact_email'] ) );
$good_save = $A::validate_settings( [ 'presshub_ai_research_academic_contact_email' => 'newsroom@example.test' ] );
ac_check( 'valid contact email passes save validation', [] === $good_save );

// Connection test records to PressHub_Connection_Status and never leaks the key.
ac_reset();
$GLOBALS['GET_RESPONSE_FILTER'] = ac_filter( ac_openalex_ok( [] ), ac_crossref_ok( [] ) );
$GLOBALS['TRANSIENT_STORE'] = [];
$res = $A::test_connection();
$entry = PressHub_Connection_Status::get( 'academic_search' );
ac_check( 'academic connection test succeeds and records the status', ! empty( $res['success'] ) && is_array( $entry ) && true === $entry['ok'] && false !== strpos( (string) ( $res['status'] ?? '' ), 'data-check="academic_search"' ) );
ac_check( 'connection test calls OpenAlex with key+mailto and Crossref with mailto', 2 === count( $GLOBALS['CAPTURED_GETS'] ?? [] ) && 'oa-test-secret-key-0001' === ( ac_request_query( 0 )['api_key'] ?? '' ) && 'newsroom@example.test' === ( ac_request_query( 0 )['mailto'] ?? '' ) && 'newsroom@example.test' === ( ac_request_query( 1 )['mailto'] ?? '' ) );
ac_check( 'connection test message never exposes the OpenAlex key', false === strpos( (string) ( $res['message'] ?? '' ), 'oa-test-secret-key-0001' ) );
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url ) {
    if ( false !== strpos( (string) $url, 'api.openalex.org' ) ) {
        return [ 'response' => [ 'code' => 500 ], 'body' => '{"error":"boom"}' ];
    }
    return ac_crossref_ok( [] );
};
$GLOBALS['TRANSIENT_STORE'] = [];
$res = $A::test_connection();
$entry = PressHub_Connection_Status::get( 'academic_search' );
ac_check( 'academic connection test failure is recorded as not working', empty( $res['success'] ) && is_array( $entry ) && false === $entry['ok'] && false !== stripos( (string) ( $res['message'] ?? '' ), 'openalex' ) && false !== strpos( (string) ( $res['status'] ?? '' ), 'is-error' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_contact_email'] = '';
$GLOBALS['TRANSIENT_STORE'] = [];
ac_reset_http();
$res = $A::test_connection();
ac_check( 'invalid academic config fails the connection test without a request', empty( $res['success'] ) && 0 === ac_http_calls() && is_array( PressHub_Connection_Status::get( 'academic_search' ) ) );

// AJAX test endpoint checks nonce and capability and returns the new pill.
$ajax = new PressHub_AI_Ajax_Handlers();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_contact_email'] = 'newsroom@example.test';
$GLOBALS['TRANSIENT_STORE'] = [];
$GLOBALS['GET_RESPONSE_FILTER'] = ac_filter( ac_openalex_ok( [] ), ac_crossref_ok( [] ) );
ac_reset_http();
$no_nonce = ac_ajax( [ $ajax, 'test_academic_search' ], [ 'nonce' => '' ] );
$GLOBALS['NONCE_VALID'] = false;
$_POST['nonce'] = 'bad';
$no_nonce = ac_ajax( [ $ajax, 'test_academic_search' ], [] );
ac_check( 'academic test AJAX refuses a bad nonce and makes no HTTP call', 0 === ac_http_calls() );
$GLOBALS['NONCE_VALID'] = true;
$ajax_ok = ac_ajax( [ $ajax, 'test_academic_search' ], [] );
ac_check( 'academic test AJAX returns success with the new pill', is_array( $ajax_ok ) && ! empty( $ajax_ok['success'] ) && false !== strpos( (string) ( $ajax_ok['data']['status'] ?? '' ), 'data-check="academic_search"' ) );

// ---------------------------------------------------------------------
// 2. Tool registry and plan validation.
// ---------------------------------------------------------------------
ac_reset();
$tools = $O::tools();
ac_check( 'orchestrator registry has academic_search with required queries', isset( $tools['academic_search'] ) && is_callable( $tools['academic_search']['call'] ?? null ) && in_array( 'queries', (array) ( $tools['academic_search']['required'] ?? [] ), true ) );
$catalog_ids = array_column( $O::tool_catalog(), 'id' );
ac_check( 'tool catalog lists academic_search', in_array( 'academic_search', $catalog_ids, true ) );
$plan = $O::validate_plan( [ 'decision' => 'continue', 'reason' => 'find papers', 'assignment' => [ 'tool' => 'academic_search', 'reason' => 'papers', 'args' => [ 'queries' => [ [ 'query' => 'climate policy', 'language' => 'en' ] ] ] ] ] );
ac_check( 'plan validation accepts academic_search', ! empty( $plan['ok'] ) && 'academic_search' === ( $plan['assignment']['tool'] ?? '' ) );
ac_check( 'source type academic is citable under the shared allowlist', $E::is_citable_source_type( 'academic' ) && in_array( 'academic', $E::CITABLE_SOURCE_TYPES, true ) );

// ---------------------------------------------------------------------
// 3. Results: OpenAlex + Crossref, DOI dedupe, metadata and verification.
// ---------------------------------------------------------------------
ac_reset();
$GLOBALS['GET_RESPONSE_FILTER'] = ac_filter( ac_openalex_ok( ac_works_a() ), ac_crossref_ok( ac_crossref_items() ) );
$out = $A::search( [ [ 'query' => 'climate policy', 'language' => 'en' ] ] );
ac_check( 'academic search returns a merged result array', is_array( $out ) && isset( $out['sources'], $out['verified_sources'], $out['dropped'], $out['source_stats'], $out['cuts'], $out['warnings'] ) );
if ( is_array( $out ) ) {
    $urls = array_column( $out['sources'], 'url' );
    $dois = array_column( $out['sources'], 'doi' );
    ac_check( 'makes one request per configured source per call', 2 === count( $GLOBALS['CAPTURED_GETS'] ?? [] ) && false !== strpos( ac_request_url( 0 ), 'api.openalex.org/works' ) && false !== strpos( ac_request_url( 1 ), 'api.crossref.org/works' ) );
    ac_check( 'OpenAlex request carries search, key, mailto and bounded per-page', 'climate policy' === ( ac_request_query( 0 )['search'] ?? '' ) && 'oa-test-secret-key-0001' === ( ac_request_query( 0 )['api_key'] ?? '' ) && 'newsroom@example.test' === ( ac_request_query( 0 )['mailto'] ?? '' ) && (string) $S::get_research_max_sources_per_topic() === (string) ( ac_request_query( 0 )['per-page'] ?? '' ) );
    ac_check( 'Crossref request carries query, mailto and bounded rows', 'climate policy' === ( ac_request_query( 1 )['query'] ?? '' ) && 'newsroom@example.test' === ( ac_request_query( 1 )['mailto'] ?? '' ) && (string) $S::get_research_max_sources_per_topic() === (string) ( ac_request_query( 1 )['rows'] ?? '' ) );
    ac_check( 'DOI duplicate is dropped and kept once (OpenAlex origin)', 2 === count( $out['sources'] ) && 1 === count( array_filter( $dois, static function ( $d ) { return '10.1234/alpha' === $d; } ) ) && in_array( '10.5555/gamma', $dois, true ) );
    $first = $out['sources'][0] ?? [];
    ac_check( 'academic source keeps title, authors, year, venue, DOI, language and academic type', 'Climate policy in small islands' === ( $first['title'] ?? '' ) && [ 'Ada Lovelace', 'Nikos Test' ] === ( $first['authors'] ?? [] ) && 2024 === (int) ( $first['year'] ?? 0 ) && 'Journal of Tests' === ( $first['venue'] ?? '' ) && '10.1234/alpha' === ( $first['doi'] ?? '' ) && 'en' === ( $first['language'] ?? '' ) && 'academic' === ( $first['source_type'] ?? '' ) && 'academic' === ( $first['kind'] ?? '' ) );
    ac_check( 'OpenAlex inverted abstract is rebuilt and cleaned', false !== strpos( (string) ( $first['content'] ?? '' ), 'Climate policy matters' ) );
    ac_check( 'academic sources use public https links only', 2 === count( $out['verified_sources'] ) && 'https://doi.org/10.1234/alpha' === ( $out['verified_sources'][0]['url'] ?? '' ) && 'https://doi.org/10.5555/gamma' === ( $out['verified_sources'][1]['url'] ?? '' ) && 'academic' === ( $out['verified_sources'][0]['source_type'] ?? '' ) );
    $gamma = $out['sources'][1] ?? [];
    ac_check( 'Crossref abstract strips JATS markup and detects/keeps language', false !== strpos( (string) ( $gamma['content'] ?? '' ), 'A short abstract about testing.' ) && false === strpos( (string) ( $gamma['content'] ?? '' ), '<jats' ) && [ 'Maria Curie' ] === ( $gamma['authors'] ?? [] ) && 2022 === (int) ( $gamma['year'] ?? 0 ) && 'Test Press' === ( $gamma['publisher'] ?? '' ) );
    $dropped_reasons = array_column( $out['dropped'], 'reason' );
    ac_check( 'private-address result is dropped with unsafe_url and counted in source_stats', in_array( 'unsafe_url', $dropped_reasons, true ) && 1 === (int) ( $out['source_stats']['academic']['reasons']['unsafe_url'] ?? 0 ) && in_array( 'duplicate', $dropped_reasons, true ) && 2 === (int) ( $out['source_stats']['academic']['kept'] ?? 0 ) );
    ac_check( 'all returned source URLs pass the safe-link validator and use https', ( static function ( array $sources ) {
        foreach ( $sources as $s ) {
            $url = (string) ( $s['url'] ?? '' );
            if ( 0 !== strpos( $url, 'https://' ) || is_wp_error( PressHub_AI_Research_Web_Fetch::validate_url( $url ) ) ) { return false; }
        }
        return true;
    } )( $out['sources'] ) );
}

// ---------------------------------------------------------------------
// 4. No results, errors and switch off.
// ---------------------------------------------------------------------
ac_reset();
$GLOBALS['GET_RESPONSE_FILTER'] = ac_filter( ac_openalex_ok( [] ), ac_crossref_ok( [] ) );
$empty = $A::search( [ [ 'query' => 'nothing at all', 'language' => 'en' ] ] );
ac_check( 'no results returns a clean empty result with a visible warning (no error)', is_array( $empty ) && [] === $empty['sources'] && [] === $empty['verified_sources'] && ! empty( $empty['warnings'] ) && 0 === (int) ( $empty['source_stats']['academic']['kept'] ?? -1 ) );

ac_reset();
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url ) {
    if ( false !== strpos( (string) $url, 'api.openalex.org' ) ) {
        return new WP_Error( 'http_request_failed', 'OpenAlex down' );
    }
    return [ 'response' => [ 'code' => 503 ], 'body' => 'Service unavailable' ];
};
$failed = $A::search( [ [ 'query' => 'climate policy', 'language' => 'en' ] ] );
ac_check( 'both sources failing returns a loud WP_Error naming both sources', is_wp_error( $failed ) && 'academic_search_failed' === $failed->get_error_code() && false !== stripos( $failed->get_error_message(), 'openalex' ) && false !== stripos( $failed->get_error_message(), 'crossref' ) );

ac_reset();
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url ) {
    if ( false !== strpos( (string) $url, 'api.openalex.org' ) ) {
        return [ 'response' => [ 'code' => 500 ], 'body' => '{"error":"boom"}' ];
    }
    return ac_crossref_ok( [ ac_crossref_items()[1] ] );
};
$partial = $A::search( [ [ 'query' => 'testing', 'language' => 'en' ] ] );
$warnings_text = is_array( $partial ) ? implode( ' | ', array_column( (array) $partial['warnings'], 'message' ) ) : '';
ac_check( 'one failing source surfaces a warning and keeps the other source (no silent fallback)', is_array( $partial ) && 1 === count( $partial['sources'] ) && false !== stripos( $warnings_text, 'openalex' ) && 2 === count( $GLOBALS['CAPTURED_GETS'] ?? [] ) );

ac_reset();
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url ) {
    if ( false !== strpos( (string) $url, 'api.openalex.org' ) ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => 'not json at all' ];
    }
    return ac_crossref_ok( ac_crossref_items() );
};
$bad_json = $A::search( [ [ 'query' => 'climate policy', 'language' => 'en' ] ] );
$bad_warn = is_array( $bad_json ) ? implode( ' | ', array_column( (array) $bad_json['warnings'], 'message' ) ) : '';
ac_check( 'malformed JSON from a source is surfaced as a warning', is_array( $bad_json ) && 1 === count( $bad_json['sources'] ) && false !== stripos( $bad_warn, 'openalex' ) );

ac_reset( [ 'presshub_ai_research_academic_search_enabled' => 0 ] );
$off = $A::search( [ [ 'query' => 'climate policy', 'language' => 'en' ] ] );
ac_check( 'switch off fails loudly with academic_search_disabled and makes no request', is_wp_error( $off ) && 'academic_search_disabled' === $off->get_error_code() && 0 === count( $GLOBALS['CAPTURED_GETS'] ?? [] ) );
$off_tool = $tools['academic_search']['call']( [ 'queries' => [ 'x' ] ], [] );
ac_check( 'academic_search tool refuses when switched off', is_wp_error( $off_tool ) && 'academic_search_disabled' === $off_tool->get_error_code() );

// ---------------------------------------------------------------------
// 5. Limits: query cap, source cap, per-venue cap, abstract clip and cuts.
// ---------------------------------------------------------------------
ac_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_queries_per_topic'] = 1;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_sources_per_topic'] = 2;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_sources_per_website'] = 6;
$works = [];
for ( $i = 1; $i <= 3; $i++ ) {
    $works[] = [
        'id' => 'https://openalex.org/W' . $i,
        'doi' => 'https://doi.org/10.1234/work' . $i,
        'title' => 'Work ' . $i,
        'publication_year' => 2020 + $i,
        'language' => 'en',
        'authorships' => [],
        'primary_location' => [ 'landing_page_url' => 'https://example.test/work' . $i, 'source' => [ 'display_name' => 'Venue ' . $i ] ],
        'abstract_inverted_index' => [ 'Text' => [ 0 ] ],
    ];
}
$GLOBALS['GET_RESPONSE_FILTER'] = ac_filter( ac_openalex_ok( $works ), ac_crossref_ok( [] ) );
$capped = $A::search( [
    [ 'query' => 'climate policy', 'language' => 'en' ],
    [ 'query' => 'second query', 'language' => 'en' ],
] );
ac_check( 'query cap cuts extra queries and records the cut', is_array( $capped ) && 2 === count( $GLOBALS['CAPTURED_GETS'] ?? [] ) && 'climate policy' === ( ac_request_query( 0 )['search'] ?? '' ) && 1 === count( array_filter( (array) $capped['cuts'], static function ( $c ) { return 'max_items' === ( $c['reason'] ?? '' ) && false !== strpos( (string) ( $c['item'] ?? '' ), 'queries' ); } ) ) );
ac_check( 'source cap keeps only the configured count and records the dropped reason/cut', is_array( $capped ) && 2 === count( $capped['sources'] ) && 1 === (int) ( $capped['source_stats']['academic']['reasons']['max_sources'] ?? 0 ) && 1 === count( array_filter( (array) $capped['cuts'], static function ( $c ) { return 'max_items' === ( $c['reason'] ?? '' ) && 2 === (int) ( $c['limit'] ?? 0 ); } ) ) );
if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
    PressHub_AI_Knowledge_Cuts::start_call( 'research_orchestrator' );
    $lm = PressHub_AI_Knowledge_Cuts::last_material();
    ac_check( 'limit cuts are noted for the orchestrator call in Knowledge_Cuts with valid reasons', is_array( $lm ) && count( $lm ) >= 2 && ( static function ( array $rows ) {
        foreach ( $rows as $r ) {
            if ( ! in_array( $r['reason'] ?? '', PressHub_AI_Knowledge_Cuts::REASONS, true ) ) { return false; }
        }
        return true;
    } )( $lm ) );
}
ac_check( 'result cuts use only valid Knowledge_Cuts reasons', is_array( $capped ) && ( static function ( array $cuts ) {
    foreach ( $cuts as $c ) {
        if ( ! in_array( $c['reason'] ?? '', PressHub_AI_Knowledge_Cuts::REASONS, true ) ) { return false; }
    }
    return true;
} )( $capped['cuts'] ) );

// Per-website (venue) cap.
ac_reset();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_sources_per_topic'] = 6;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_sources_per_website'] = 1;
$same_venue = [];
for ( $i = 1; $i <= 3; $i++ ) {
    $same_venue[] = [
        'id' => 'https://openalex.org/V' . $i,
        'doi' => 'https://doi.org/10.1234/venue' . $i,
        'title' => 'Venue work ' . $i,
        'publication_year' => 2023,
        'language' => 'en',
        'authorships' => [],
        'primary_location' => [ 'landing_page_url' => 'https://example.test/v' . $i, 'source' => [ 'display_name' => 'Same Venue' ] ],
        'abstract_inverted_index' => [ 'Body' => [ 0 ] ],
    ];
}
$GLOBALS['GET_RESPONSE_FILTER'] = ac_filter( ac_openalex_ok( $same_venue ), ac_crossref_ok( [] ) );
$per_site = $A::search( [ [ 'query' => 'venue cap', 'language' => 'en' ] ] );
ac_check( 'per-venue cap keeps one per venue and records website_cap drops/cut', is_array( $per_site ) && 1 === count( $per_site['sources'] ) && 2 === (int) ( $per_site['source_stats']['academic']['reasons']['website_cap'] ?? 0 ) && ! empty( array_filter( (array) $per_site['cuts'], static function ( $c ) { return 'max_items' === ( $c['reason'] ?? '' ) && 1 === (int) ( $c['limit'] ?? 0 ); } ) ) );

// Abstract clipping and filters.
ac_reset();
$long_abs = str_repeat( 'a', 6500 );
$GLOBALS['GET_RESPONSE_FILTER'] = ac_filter( ac_openalex_ok( [
    [
        'id' => 'https://openalex.org/L1',
        'doi' => 'https://doi.org/10.1234/long',
        'title' => 'Long abstract paper',
        'publication_year' => 2021,
        'language' => 'en',
        'authorships' => [],
        'primary_location' => [ 'landing_page_url' => 'https://example.test/long', 'source' => [ 'display_name' => 'Long Journal' ] ],
        'abstract_inverted_index' => [ $long_abs => [ 0 ] ],
    ],
] ), ac_crossref_ok( [] ) );
$clipped = $A::search( [ [ 'query' => 'long abstract', 'language' => 'en' ] ], [ 'filters' => [ 'from_year' => 2020, 'to_year' => 2024 ] ] );
$limit_chars = (int) $E::WEB_SOURCE_CHARS;
$content_len = is_array( $clipped ) && isset( $clipped['sources'][0]['content'] ) ? ( function_exists( 'mb_strlen' ) ? mb_strlen( $clipped['sources'][0]['content'] ) : strlen( $clipped['sources'][0]['content'] ) ) : 0;
ac_check( 'long abstract is clipped to the shared source size with a recorded clipped cut', is_array( $clipped ) && $content_len > 0 && $content_len <= $limit_chars + 1 && ! empty( array_filter( (array) $clipped['cuts'], static function ( $c ) { return 'clipped' === ( $c['reason'] ?? '' ); } ) ) );
ac_check( 'year filters are sent to OpenAlex and Crossref', is_array( $clipped ) && false !== strpos( (string) ( ac_request_query( 0 )['filter'] ?? '' ), 'from_publication_date:2020-01-01' ) && false !== strpos( (string) ( ac_request_query( 0 )['filter'] ?? '' ), 'to_publication_date:2024-12-31' ) && false !== strpos( (string) ( ac_request_query( 1 )['filter'] ?? '' ), 'from-pub-date:2020-01-01' ) && false !== strpos( (string) ( ac_request_query( 1 )['filter'] ?? '' ), 'until-pub-date:2024-12-31' ) );
if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
    PressHub_AI_Knowledge_Cuts::start_call( 'research_orchestrator' );
    $lm2 = PressHub_AI_Knowledge_Cuts::last_material();
    ac_check( 'clipped abstract is noted in Knowledge_Cuts as clipped', is_array( $lm2 ) && ! empty( array_filter( $lm2, static function ( $r ) { return 'clipped' === ( $r['reason'] ?? '' ); } ) ) );
}
$bad_lang = $A::search( [ [ 'query' => 'x', 'language' => 'en' ] ], [ 'language' => 'zz' ] );
ac_check( 'unsupported language option fails loudly', is_wp_error( $bad_lang ) && 'academic_invalid_language' === $bad_lang->get_error_code() );
$bad_filter = $A::search( [ [ 'query' => 'x', 'language' => 'en' ] ], [ 'filters' => [ 'from_year' => 2030, 'to_year' => 2020 ] ] );
ac_check( 'inverted year filter fails loudly', is_wp_error( $bad_filter ) && 'academic_invalid_filter' === $bad_filter->get_error_code() );

// Language detection when the source returns none.
ac_reset();
$GLOBALS['GET_RESPONSE_FILTER'] = ac_filter( ac_openalex_ok( [
    [
        'id' => 'https://openalex.org/G1',
        'doi' => 'https://doi.org/10.1234/greek',
        'title' => 'Η ελληνική οικονομία και οι προκλήσεις της',
        'publication_year' => 2022,
        'authorships' => [],
        'primary_location' => [ 'landing_page_url' => 'https://example.test/greek', 'source' => [ 'display_name' => 'Ελληνικά Χρονικά' ] ],
        'abstract_inverted_index' => [ 'Η' => [ 0 ], 'οικονομία' => [ 1 ], 'αναπτύσσεται' => [ 2 ] ],
    ],
] ), ac_crossref_ok( [] ) );
$greek = $A::search( [ [ 'query' => 'ελληνική οικονομία', 'language' => 'el' ] ] );
ac_check( 'missing source language is detected from title/abstract text', is_array( $greek ) && 'el' === ( $greek['sources'][0]['language'] ?? '' ) );

// ---------------------------------------------------------------------
// 6. Orchestrator loop integration: tool payload stored, summary short.
// ---------------------------------------------------------------------
ac_reset();
$GLOBALS['GET_RESPONSE_FILTER'] = ac_filter( ac_openalex_ok( ac_works_a() ), ac_crossref_ok( ac_crossref_items() ) );
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$GLOBALS['POST_META_STORE'][77] = [];
$step = 0;
$run = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-23', 'round' => 1, 'goal' => 'Research one story', 'topic_key' => 'climate' ],
    [ 'decide' => static function ( array $view ) use ( &$step ) {
        $step++;
        if ( 1 === $step ) {
            return [ 'decision' => 'continue', 'reason' => 'search papers', 'assignment' => [ 'tool' => 'academic_search', 'reason' => 'find studies', 'args' => [ 'queries' => [ [ 'query' => 'climate policy', 'language' => 'en' ] ] ] ] ];
        }
        return [ 'decision' => 'ready', 'reason' => 'done', 'issues' => [], 'open_doubts' => [] ];
    } ]
);
$summary = (string) ( $run['summaries'][0]['summary'] ?? '' );
ac_check( 'orchestrator loop runs academic_search and returns a short summary', is_array( $run ) && 'ready' === ( $run['status'] ?? '' ) && 'academic_search' === ( $run['summaries'][0]['tool'] ?? '' ) && ! empty( $run['summaries'][0]['ok'] ) && false !== strpos( $summary, 'academic_search: ok' ) && false !== strpos( $summary, 'sources=2' ) && false === strpos( $summary, 'Climate policy matters' ) );
$stored = $O::get_result( (string) ( $run['summaries'][0]['result_id'] ?? '' ), 77 );
ac_check( 'orchestrator stores the full academic payload separately', is_array( $stored ) && 'academic_search' === ( $stored['tool'] ?? '' ) && 2 === count( (array) ( $stored['payload']['sources'] ?? [] ) ) && isset( $stored['payload']['verified_sources'] ) );

// Disabled switch: orchestrator sees a loud tool error, zero HTTP calls.
ac_reset( [ 'presshub_ai_research_academic_search_enabled' => 0 ] );
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$GLOBALS['POST_META_STORE'][77] = [];
$step = 0;
$run_off = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-23', 'round' => 1, 'goal' => 'Research one story', 'topic_key' => 'climate' ],
    [ 'decide' => static function () use ( &$step ) {
        $step++;
        if ( 1 === $step ) {
            return [ 'decision' => 'continue', 'reason' => 'search papers', 'assignment' => [ 'tool' => 'academic_search', 'reason' => 'find studies', 'args' => [ 'queries' => [ 'climate policy' ] ] ] ];
        }
        return [ 'decision' => 'ready', 'reason' => 'done' ];
    } ]
);
ac_check( 'switch off tool call returns an explicit error summary and makes no HTTP call', is_array( $run_off ) && 'ready' === ( $run_off['status'] ?? '' ) && empty( $run_off['summaries'][0]['ok'] ) && false !== stripos( (string) ( $run_off['summaries'][0]['error'] ?? '' ), 'switched off' ) && 0 === count( $GLOBALS['CAPTURED_GETS'] ?? [] ) );

}

PressHub_AI_Research_Web_Fetch::set_resolver( null );

if ( $failures > 0 ) {
    echo "AcademicSearchTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "AcademicSearchTest: ALL {$checks} CHECKS PASSED\nOK\n";
