<?php
/**
 * #564 (#554 slice 3): academic pre-loop search, DeepSeek tier/language router,
 * PDF text extraction by a model, and consent/paywall stub detection.
 *
 * Acceptance tests written before implementation (red first).
 */

if ( ! function_exists( 'delete_post_meta' ) ) { function delete_post_meta( $post_id, $key, $value = '' ) { unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] ); return true; } }
if ( ! function_exists( 'add_meta_box' ) ) { function add_meta_box( ...$a ) { return true; } }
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
        return $u && ( ! empty( $u->allcaps[ $cap ] ) || in_array( $cap, (array) ( $u->caps ?? [] ), true ) );
    }
}
if ( ! function_exists( 'set_url_scheme' ) ) { function set_url_scheme( $url, $scheme = null ) { return 'https' === $scheme ? preg_replace( '#^http://#i', 'https://', (string) $url ) : (string) $url; } }
require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
require_once __DIR__ . '/settings-sections-helper.php';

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

$W = 'PressHub_AI_Web_Search';
$E = 'PressHub_AI_Research_Evidence';
$A = 'PressHub_AI_Academic_Search';
$F = 'PressHub_AI_Research_Web_Fetch';
$O = 'PressHub_AI_Research_Orchestrator';
$S = 'PressHub_AI_Settings_Storage';
$TS = 'PressHub_AI_Research_Topic_Selector';

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Token_Logger::create_table();
PressHub_AI_Audit_Logger::create_table();
PressHub_AI_QA_Review_Store::create_table();
PressHub_AI_Journalist_History::create_table();
PressHub_AI_Journalist_Approval::create_table();
$O::create_table();

function s3_providers(): array {
    return [
        [ 'id' => 'gemini-main', 'type' => 'gemini', 'name' => 'Gemini', 'enabled' => true, 'api_key' => 'test-gemini-key-slice3', 'default_model' => 'gemini-3.6-flash', 'available_models' => [ 'gemini-3.6-flash', 'gemini-2.5-pro' ] ],
        [ 'id' => 'deepseek-main', 'type' => 'deepseek', 'name' => 'DeepSeek', 'enabled' => true, 'api_key' => 'test-ds-key-slice3', 'default_model' => 'deepseek-chat', 'available_models' => [ 'deepseek-chat', 'deepseek-flash' ] ],
    ];
}

function s3_reset( array $over = [] ): void {
    global $wpdb, $O;
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_configured_providers' => s3_providers(),
        'presshub_ai_research_search_mode' => 'deepseek_search_api',
        'presshub_ai_research_search_provider' => 'deepseek-main',
        'presshub_ai_research_search_model' => 'deepseek-chat',
        'presshub_ai_research_search_languages' => [ 'el', 'en' ],
        'presshub_ai_research_extra_search_languages' => 1,
        'presshub_ai_research_max_queries_per_topic' => 3,
        'presshub_ai_research_max_sources_per_topic' => 6,
        'presshub_ai_research_max_sources_per_website' => 2,
        'presshub_ai_research_deepseek_fetch_top' => 0,
        'presshub_ai_research_deepseek_routing' => 'off',
        'presshub_ai_research_deepseek_provider' => '',
        'presshub_ai_research_min_source_languages' => 1,
        'presshub_ai_research_pdf_max_bytes' => 1048576,
        'presshub_ai_research_pdf_max_pages' => 30,
        'presshub_ai_research_pdf_provider' => 'gemini-main',
        'presshub_ai_research_pdf_model' => 'gemini-3.6-flash',
        'presshub_ai_research_articles_enabled' => 1,
        'presshub_ai_research_orchestrator_provider' => 'gemini-main',
        'presshub_ai_research_orchestrator_model' => 'gemini-3.6-flash',
        'presshub_ai_research_academic_search_enabled' => 0,
        'presshub_ai_research_academic_contact_email' => '',
        'presshub_ai_research_academic_openalex_api_key' => '',
        'presshub_ai_memory_bridge_enabled' => 0,
        'presshub_ai_dossier_enabled' => 0,
        'presshub_ai_qa_notify_editor' => 1,
        'presshub_ai_qa_editor_email' => 'qa-editor@example.test',
        'admin_email' => 'site-admin@example.test',
        'blogname' => 'PressHub',
    ], $over );
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['GET_POSTS_RESULT'] = [];
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURED_GETS'] = [];
    $GLOBALS['SENT_EMAILS'] = [];
    $GLOBALS['CAPTURE_FILTER'] = null;
    $GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><article><p>Full page text for ' . (string) $url . ' about the story with enough words to be a real article page.</p></article></body></html>' ];
    };
    $wpdb->tables = [];
    $wpdb->auto_increments = [];
    PressHub_AI_Generation_Recorder::create_table();
    PressHub_AI_Token_Logger::create_table();
    PressHub_AI_Audit_Logger::create_table();
    PressHub_AI_QA_Review_Store::create_table();
    PressHub_AI_Journalist_History::create_table();
    PressHub_AI_Journalist_Approval::create_table();
    $wpdb->tables['wp_presshub_research_orchestrator_results'] = [];
    delete_option( $O::DAY_COST_OPTION );
    delete_option( $O::NOTICES_OPTION );
    update_option( $O::DB_VERSION_OPTION, $O::DB_VERSION );
    if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
        PressHub_AI_Knowledge_Cuts::clear_pending();
        PressHub_AI_Knowledge_Cuts::clear_last_material();
    }
}

$GLOBALS['FAKE_RESOLVE'] = [
    'api.deepseek.com' => [ '93.184.216.34' ],
    'www.news.com.cy' => [ '93.184.216.34' ],
    'en.news.com.cy' => [ '93.184.216.34' ],
    'news.com.cy' => [ '93.184.216.34' ],
    'example.test' => [ '93.184.216.34' ],
    'www.example.test' => [ '93.184.216.34' ],
    'data.gov.cy' => [ '93.184.216.34' ],
    'worldwire.org' => [ '93.184.216.34' ],
    'www.worldwire.org' => [ '93.184.216.34' ],
];
$F::set_resolver( static function ( $host ) {
    return $GLOBALS['FAKE_RESOLVE'][ $host ] ?? [ '93.184.216.34' ];
} );

function s3_deepseek_filter( array $by_query, array &$bodies = [] ): callable {
    return static function ( $existing, $req ) use ( $by_query, &$bodies ) {
        [ $url, $args ] = $req;
        $body = json_decode( (string) ( $args['body'] ?? '' ), true );
        if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
            $bodies[] = $body;
            $q = (string) ( $body['query'] ?? '' );
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => $by_query[ $q ] ?? [] ] ) ];
        }
        if ( 'https://api.deepseek.com/v1/tools/fetch' === $url ) {
            $u = (string) ( $body['url'] ?? '' );
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'content' => 'Fetched full text for ' . $u ] ) ];
        }
        return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
    };
}

function s3_gemini_search_response( array $chunks, string $answer, array $queries ): array {
    $body = [
        'candidates' => [
            [
                'content' => [ 'parts' => [ [ 'text' => $answer ] ] ],
                'groundingMetadata' => [
                    'webSearchQueries' => $queries,
                    'groundingChunks'  => array_map( static function ( $c ) { return [ 'web' => $c ]; }, $chunks ),
                    'groundingSupports' => [],
                ],
            ],
        ],
        'usageMetadata' => [ 'promptTokenCount' => 100, 'candidatesTokenCount' => 50, 'totalTokenCount' => 150 ],
    ];
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => wp_json_encode( $body ) ];
}

function s3_gemini_text_response( string $text, int $prompt = 200, int $output = 80 ): array {
    $body = [
        'candidates' => [ [ 'content' => [ 'parts' => [ [ 'text' => $text ] ] ], 'finishReason' => 'STOP' ] ],
        'usageMetadata' => [ 'promptTokenCount' => $prompt, 'candidatesTokenCount' => $output, 'totalTokenCount' => $prompt + $output ],
    ];
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => wp_json_encode( $body ) ];
}

// =========================================================================
// A. Settings, model rows, prompt fields and the selector academic field.
// =========================================================================
s3_check( 'PDF limits, DeepSeek routing and model rows are registered settings', class_exists( 'PressHub_Settings_Registry' )
    && PressHub_Settings_Registry::has( 'presshub_ai_research_pdf_max_bytes' )
    && PressHub_Settings_Registry::has( 'presshub_ai_research_pdf_max_pages' )
    && PressHub_Settings_Registry::has( 'presshub_ai_research_deepseek_routing' )
    && PressHub_Settings_Registry::has( 'presshub_ai_research_pdf_provider' )
    && PressHub_Settings_Registry::has( 'presshub_ai_research_pdf_model' )
    && PressHub_Settings_Registry::has( 'presshub_ai_research_deepseek_provider' ) );
$pdf_bytes_entry = PressHub_Settings_Registry::get( 'presshub_ai_research_pdf_max_bytes' );
$pdf_pages_entry = PressHub_Settings_Registry::get( 'presshub_ai_research_pdf_max_pages' );
$routing_entry   = PressHub_Settings_Registry::get( 'presshub_ai_research_deepseek_routing' );
s3_check( 'new research settings are active, rendered and in Daily Briefing research', is_array( $pdf_bytes_entry ) && 'active' === ( $pdf_bytes_entry['status'] ?? '' ) && ! empty( $pdf_bytes_entry['rendered'] ) && 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_pdf_max_bytes' )
    && is_array( $pdf_pages_entry ) && 'active' === ( $pdf_pages_entry['status'] ?? '' ) && ! empty( $pdf_pages_entry['rendered'] ) && 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_pdf_max_pages' )
    && is_array( $routing_entry ) && 'active' === ( $routing_entry['status'] ?? '' ) && ! empty( $routing_entry['rendered'] ) && 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_deepseek_routing' ) );
s3_check( 'PDF max byte/page getters clamp through one sanitizer with safe defaults', method_exists( $S, 'get_research_pdf_max_bytes' ) && method_exists( $S, 'sanitize_research_pdf_max_bytes' ) && method_exists( $S, 'get_research_pdf_max_pages' ) && method_exists( $S, 'sanitize_research_pdf_max_pages' )
    && 10485760 === $S::get_research_pdf_max_bytes() && 30 === $S::get_research_pdf_max_pages()
    && 1024 === $S::sanitize_research_pdf_max_bytes( 1 ) && 52428800 === $S::sanitize_research_pdf_max_bytes( 999999999 )
    && 1 === $S::sanitize_research_pdf_max_pages( 0 ) && 300 === $S::sanitize_research_pdf_max_pages( 9999 ) );
s3_check( 'DeepSeek routing getter defaults off and accepts only off/tier_language', method_exists( $S, 'get_research_deepseek_routing' ) && 'off' === $S::get_research_deepseek_routing() && 'tier_language' === $S::sanitize_research_deepseek_routing( 'tier_language' ) && 'off' === $S::sanitize_research_deepseek_routing( 'nonsense' ) );
s3_check( 'AI models table has a PDF model row and a DeepSeek router provider row', isset( PressHub_Model_Tasks::rows()['research_pdf'] ) && isset( PressHub_Model_Tasks::rows()['research_search_deepseek'] ) && 'research_pdf' === ( PressHub_Model_Tasks::rows()['research_pdf']['module'] ?? '' ) && in_array( 'presshub_ai_research_pdf_model', array_keys( PressHub_Model_Tasks::MODEL_OPTIONS ), true ) );
$daily_pane = presshub_test_section_pane( presshub_test_render_section( 'daily-briefing' ), 'daily-briefing' );
s3_check( 'Daily Briefing Research articles renders the PDF byte/page and DeepSeek routing fields', false !== strpos( $daily_pane, 'name="presshub_ai_research_pdf_max_bytes"' ) && false !== strpos( $daily_pane, 'name="presshub_ai_research_pdf_max_pages"' ) && false !== strpos( $daily_pane, 'name="presshub_ai_research_deepseek_routing"' ) );
$topic_prompt = (string) file_get_contents( dirname( __DIR__ ) . '/assets/prompts/research/topic_selector.txt' );
s3_check( 'topic_selector prompt asks for academic and primary query fields', false !== strpos( $topic_prompt, 'academic_queries' ) && false !== strpos( $topic_prompt, 'primary_queries' ) );
// Selector parse accepts academic_queries and primary_queries and keeps them on the topic.
if ( method_exists( $TS, 'parse_topics' ) ) {
    try {
        $m = new ReflectionMethod( $TS, 'parse_topics' );
        $m->setAccessible( true );
        $parsed = $m->invoke( null, [ 'topics' => [ [
            'slug' => 'solar', 'title' => 'Ηλιακή ενέργεια', 'angle' => 'Οι επιπτώσεις', 'story_summary' => 'Νέο πρόγραμμα για την ηλιακή ενέργεια.',
            'key_names' => [ 'el' => [ 'Ηλιακή ενέργεια' ], 'en' => [ 'Solar energy' ], 'tr' => [ 'Güneş enerjisi' ] ],
            'story_key' => 'solar', 'key_questions' => [ 'Τι αλλάζει;', 'Ποιος ωφελείται;', 'Πότε ξεκινά;' ],
            'web_queries' => [ [ 'query' => 'ηλιακή ενέργεια πρόγραμμα', 'language' => 'el', 'reason' => '' ] ],
            'primary_queries' => [ [ 'query' => 'site:.gov.cy solar energy programme', 'language' => 'en', 'reason' => 'official data', 'localization' => 'en-GB' ] ],
            'academic_queries' => [ 'solar energy feed-in tariff studies' ],
            'hindsight_queries' => [ 'Ιστορικό ηλιακής ενέργειας' ],
            'matched_dossier_keys' => [], 'matched_entities' => [ 'Υπουργείο Ενέργειας' ], 'whats_new' => '', 'suggested_category' => '',
        ] ], 'reason' => '' ], 3 );
        $topic0 = $parsed['topics'][0] ?? [];
        s3_check( 'topic selector keeps academic_queries and primary_queries', is_array( $parsed ) && [ 'solar energy feed-in tariff studies' ] === ( $topic0['academic_queries'] ?? null ) && 1 === count( (array) ( $topic0['primary_queries'] ?? [] ) ) && 'site:.gov.cy solar energy programme' === ( $topic0['primary_queries'][0]['query'] ?? '' ) );
    } catch ( Throwable $t ) {
        s3_check( 'topic selector keeps academic_queries and primary_queries: ' . $t->getMessage(), false );
    }
} else {
    s3_check( 'topic selector parses academic_queries and primary_queries', false );
}

// =========================================================================
// B. Academic pre-loop: on when configured, skipped and logged when not.
// =========================================================================
s3_reset( [
    'presshub_ai_research_academic_search_enabled' => 1,
    'presshub_ai_research_academic_contact_email' => 'newsroom@example.test',
    'presshub_ai_research_academic_openalex_api_key' => 'test-openalex-key-slice3',
    'presshub_ai_research_deepseek_fetch_top' => 0,
] );
$s3_calls = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( &$s3_calls ) {
    [ $url, $args ] = $req;
    $body = json_decode( (string) ( $args['body'] ?? '' ), true );
    if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
        $s3_calls[] = [ 'deepseek', $body ];
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
            [ 'title' => 'Web story', 'url' => 'https://93.184.216.80/web', 'snippet' => 'Web snippet', 'score' => 3.0 ],
        ] ] ) ];
    }
    return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
};
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
    if ( false !== strpos( (string) $url, 'api.openalex.org' ) ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/json' ], 'body' => wp_json_encode( [ 'results' => [ [
            'id' => 'https://openalex.org/W1', 'doi' => 'https://doi.org/10.1234/solar3',
            'title' => 'Solar policy evaluation', 'publication_year' => 2024, 'language' => 'en',
            'authorships' => [ [ 'author' => [ 'display_name' => 'A. Researcher' ] ] ],
            'primary_location' => [ 'landing_page_url' => 'https://93.184.216.81/paper', 'source' => [ 'display_name' => 'Energy Journal' ] ],
            'abstract_inverted_index' => [ 'Solar' => [ 0 ], 'policy' => [ 1 ], 'evaluation' => [ 2 ], 'results' => [ 3 ] ],
        ] ] ] ) ];
    }
    if ( false !== strpos( (string) $url, 'api.crossref.org' ) ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/json' ], 'body' => wp_json_encode( [ 'message' => [ 'items' => [] ] ] ) ];
    }
    if ( 'https://93.184.216.81/paper' === $url || 'https://doi.org/10.1234/solar3' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><article><p>Scholarly paper page text with findings about solar policy evaluation.</p></article></body></html>' ];
    }
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><article><p>Full page text for ' . (string) $url . ' about the story.</p></article></body></html>' ];
};
$topic_ac = [
    'slug' => 'solar', 'story_key' => 'solar', 'title' => 'Ηλιακή ενέργεια', 'angle' => 'Οι επιπτώσεις',
    'key_names' => [ 'el' => [ 'Ηλιακή ενέργεια' ], 'en' => [ 'Solar energy' ], 'tr' => [ 'Güneş enerjisi' ] ],
    'key_questions' => [ 'Τι αλλάζει;' ],
    'web_queries' => [ [ 'query' => 'ηλιακή ενέργεια πρόγραμμα', 'language' => 'el', 'reason' => '' ] ],
    'academic_queries' => [ 'solar policy evaluation' ],
    'hindsight_queries' => [], 'matched_dossier_keys' => [], 'matched_entities' => [], 'whats_new' => '',
];
$pack_ac = $E::build( $topic_ac, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
$ac_req_urls = array_map( static function ( $r ) { return (string) $r[0]; }, (array) ( $GLOBALS['CAPTURED_GETS'] ?? [] ) );
$ac_sources = [];
$ac_verified = [];
if ( is_array( $pack_ac ) ) {
    foreach ( (array) ( $pack_ac['sources'] ?? [] ) as $s ) { if ( 'academic' === ( $s['source_type'] ?? '' ) ) { $ac_sources[] = $s; } }
    foreach ( (array) ( $pack_ac['verified_sources'] ?? [] ) as $v ) { if ( 'academic' === ( $v['source_type'] ?? '' ) ) { $ac_verified[] = $v; } }
}
s3_check( 'academic pre-loop queries OpenAlex and Crossref when the connection is configured', is_array( $pack_ac ) && ! empty( array_filter( $ac_req_urls, static function ( $u ) { return false !== strpos( $u, 'api.openalex.org' ); } ) ) && ! empty( array_filter( $ac_req_urls, static function ( $u ) { return false !== strpos( $u, 'api.crossref.org' ); } ) ) );
s3_check( 'academic result goes through safe fetch, gets an academic source_id and tier academic', 1 === count( $ac_sources ) && 'academic:1' === ( $ac_sources[0]['ref'] ?? '' ) && 'academic' === ( $ac_sources[0]['source_tier'] ?? '' ) && false !== strpos( (string) ( $ac_sources[0]['content'] ?? '' ), 'Scholarly paper page text' ) && 1 === count( $ac_verified ) && 'academic:1' === ( $ac_verified[0]['ref'] ?? '' ) && 'academic' === $E::source_tier( $ac_verified[0] ) && ! empty( array_filter( $ac_req_urls, static function ( $u ) { return 'https://doi.org/10.1234/solar3' === $u || 'https://93.184.216.81/paper' === $u; } ) ) );
$ref_ac = method_exists( $E, 'work_request_from_evidence' ) ? null : PressHub_AI_Journalist_Research_Profile::work_request_from_evidence( '2026-12-20', $topic_ac, $pack_ac, 0, 'orchestrator' );
$wr_ids = array_column( (array) ( $ref_ac['verified_sources'] ?? [] ), 'id' );
s3_check( 'academic source reaches the writer verified_sources with source_id academic1', in_array( 'academic1', $wr_ids, true ) );
s3_check( 'academic pre-loop metadata is recorded in the pack', is_array( $pack_ac ) && ! empty( $pack_ac['academic']['configured'] ?? false ) && [ 'solar policy evaluation' ] === ( $pack_ac['academic']['queries'] ?? null ) && 1 === (int) ( $pack_ac['source_stats']['academic']['kept'] ?? -1 ) );

// Off: switch off or no connection skips the step, logs it and never errors.
s3_reset( [
    'presshub_ai_research_academic_search_enabled' => 1,
    'presshub_ai_research_academic_contact_email' => '',
    'presshub_ai_research_academic_openalex_api_key' => '',
] );
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    [ $url, $args ] = $req;
    $body = json_decode( (string) ( $args['body'] ?? '' ), true );
    if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
            [ 'title' => 'Web story', 'url' => 'https://93.184.216.80/web', 'snippet' => 'Web snippet', 'score' => 3.0 ],
        ] ] ) ];
    }
    return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
};
$s3_log_file = sys_get_temp_dir() . '/presshub-s3-' . uniqid() . '.log';
@unlink( $s3_log_file );
PressHub_AI_Logger::set_log_file_path( $s3_log_file );
$pack_ac_off = $E::build( $topic_ac, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
$s3_log_text = (string) @file_get_contents( $s3_log_file );
@unlink( $s3_log_file );
PressHub_AI_Logger::set_log_file_path( null );
$ac_req_urls_off = array_map( static function ( $r ) { return (string) $r[0]; }, (array) ( $GLOBALS['CAPTURED_GETS'] ?? [] ) );
s3_check( 'academic pre-loop without a connection is skipped, logged and never errors', is_array( $pack_ac_off ) && empty( array_filter( $ac_req_urls_off, static function ( $u ) { return false !== strpos( $u, 'api.openalex.org' ) || false !== strpos( $u, 'api.crossref.org' ); } ) ) && false === ( $pack_ac_off['academic']['configured'] ?? null ) && false !== stripos( $s3_log_text, 'academic' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_academic_search_enabled'] = 0;
$GLOBALS['CAPTURED_GETS'] = [];
$pack_ac_disabled = $E::build( $topic_ac, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
s3_check( 'academic pre-loop with the switch off makes no academic request and does not error', is_array( $pack_ac_disabled ) && empty( array_filter( $GLOBALS['CAPTURED_GETS'] ?? [], static function ( $r ) { return false !== strpos( (string) $r[0], 'api.openalex.org' ); } ) ) );

// =========================================================================
// C. DeepSeek router: tier/language choice, localization, retry, one backend.
// =========================================================================
s3_reset( [
    'presshub_ai_research_search_mode' => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_model' => 'gemini-3.6-flash',
    'presshub_ai_research_deepseek_routing' => 'tier_language',
    'presshub_ai_research_deepseek_provider' => 'deepseek-main',
    'presshub_ai_research_deepseek_fetch_top' => 1,
] );
$router_bodies = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( &$router_bodies ) {
    [ $url, $args ] = $req;
    $body = json_decode( (string) ( $args['body'] ?? '' ), true );
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
        $router_bodies[] = [ 'gemini', $url, $body ];
        return s3_gemini_search_response( [ [ 'uri' => 'https://93.184.216.90/greek', 'title' => 'Ελληνική πηγή' ] ], 'Απάντηση', [ 'ελληνική έρευνα' ] );
    }
    if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
        $router_bodies[] = [ 'deepseek', $url, $body ];
        $q = (string) ( $body['query'] ?? '' );
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
            [ 'title' => 'International source', 'url' => 'https://93.184.216.91/en', 'snippet' => 'English', 'score' => 3.2 ],
            [ 'title' => 'Official source', 'url' => 'https://data.gov.cy/data', 'snippet' => 'Official', 'score' => 3.1 ],
        ] ] ) ];
    }
    if ( 'https://api.deepseek.com/v1/tools/fetch' === $url ) {
        $router_bodies[] = [ 'deepseek-fetch', $url, $body ];
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'content' => 'Fetched DeepSeek page text.' ] ) ];
    }
    return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
};
$router_res = $W::search( [
    [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '', 'localization' => 'el-CY' ],
    [ 'query' => 'english research', 'language' => 'en', 'reason' => '', 'localization' => 'en-GB' ],
    [ 'query' => 'site:.gov.cy ενέργεια δεδομένα', 'language' => 'el', 'reason' => 'primary official data', 'primary' => true, 'localization' => 'el-CY' ],
] );
$gem_bodies = array_values( array_filter( $router_bodies, static function ( $b ) { return 'gemini' === $b[0]; } ) );
$ds_search_bodies = array_values( array_filter( $router_bodies, static function ( $b ) { return 'deepseek' === $b[0]; } ) );
$gem_texts = implode( "\n", array_map( static function ( $b ) { return (string) wp_json_encode( $b[2], JSON_UNESCAPED_UNICODE ); }, $gem_bodies ) );
$ds_texts  = implode( "\n", array_map( static function ( $b ) { return (string) wp_json_encode( $b[2], JSON_UNESCAPED_UNICODE ); }, $ds_search_bodies ) );
s3_check( 'router sends only the plain Greek query to the primary backend', is_array( $router_res ) && 1 === count( $gem_bodies ) && false !== strpos( $gem_texts, 'ελληνική έρευνα' ) && false === strpos( $gem_texts, 'english research' ) && false === strpos( $gem_texts, 'site:.gov.cy' ) );
s3_check( 'router sends non-Greek and primary queries to deepseek_search_api and forwards localization', 2 === count( $ds_search_bodies ) && false !== strpos( $ds_texts, 'english research' ) && false !== strpos( $ds_texts, 'site:.gov.cy' ) && false !== strpos( $ds_texts, 'en-GB' ) );
$router_urls = is_array( $router_res ) ? array_column( (array) ( $router_res['sources'] ?? [] ), 'url' ) : [];
s3_check( 'router merges sources from both backends and records which backend ran each query', is_array( $router_res ) && in_array( 'https://93.184.216.90/greek', $router_urls, true ) && in_array( 'https://93.184.216.91/en', $router_urls, true ) && ! empty( $router_res['routing']['deepseek_queries'] ?? null ) && ! empty( $router_res['routing']['primary_queries'] ?? null ) );
// Per-language fetch_top quota: each language routed to DeepSeek gets its own quota.
$router_fetch_bodies = array_values( array_filter( $router_bodies, static function ( $b ) { return 'deepseek-fetch' === $b[0]; } ) );
s3_check( 'router applies the fetch_top quota per DeepSeek language group', is_array( $router_res ) && 2 === count( $router_fetch_bodies ) );

// Single backend configured: use that one without failing.
s3_reset( [
    'presshub_ai_research_search_mode' => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_model' => 'gemini-3.6-flash',
    'presshub_ai_research_deepseek_routing' => 'tier_language',
    'presshub_ai_configured_providers' => [ s3_providers()[0] ],
] );
$single_bodies = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( &$single_bodies ) {
    [ $url, $args ] = $req;
    $body = json_decode( (string) ( $args['body'] ?? '' ), true );
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
        $single_bodies[] = [ 'gemini', $body ];
        return s3_gemini_search_response( [ [ 'uri' => 'https://93.184.216.90/greek', 'title' => 'Ελληνική πηγή' ] ], 'Απάντηση', [ 'ελληνική έρευνα' ] );
    }
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) { return [ 'response' => [ 'code' => 200 ], 'body' => '{}' ]; }
    return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
};
$pc = $W::resolve_provider_config( 'gemini_search' ); $rc = method_exists( $W, 'resolve_router_config' ) ? $W::resolve_router_config() : null;
$single_res = $W::search( [ [ 'query' => 'english research', 'language' => 'en', 'reason' => '' ] ] );
s3_check( 'with only the primary backend configured the router uses it for every query', is_array( $single_res ) && 1 === count( $single_bodies ) && false !== strpos( (string) wp_json_encode( $single_bodies[0][1] ), 'english research' ) );

s3_reset( [
    'presshub_ai_research_search_mode' => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_model' => 'gemini-3.6-flash',
    'presshub_ai_research_deepseek_routing' => 'tier_language',
    'presshub_ai_research_deepseek_provider' => 'deepseek-main',
    'presshub_ai_configured_providers' => [ s3_providers()[1] ],
] );
$ds_only_bodies = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( &$ds_only_bodies ) {
    [ $url, $args ] = $req;
    $body = json_decode( (string) ( $args['body'] ?? '' ), true );
    if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
        $ds_only_bodies[] = $body;
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
            [ 'title' => 'DS only', 'url' => 'https://93.184.216.92/ds', 'snippet' => 'S', 'score' => 3.0 ],
        ] ] ) ];
    }
    if ( 'https://api.deepseek.com/v1/tools/fetch' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'content' => 'Fetched DS only text.' ] ) ];
    }
    return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
};
$ds_only_res = $W::search( [
    [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '', 'localization' => 'el-CY' ],
    [ 'query' => 'english research', 'language' => 'en', 'reason' => '', 'localization' => 'en-GB' ],
] );
s3_check( 'with only the DeepSeek backend configured the router uses it for every query', is_array( $ds_only_res ) && 2 === count( $ds_only_bodies ) && in_array( 'https://93.184.216.92/ds', array_column( $ds_only_res['sources'] ?? [], 'url' ), true ) );

// A configured backend that fails returns a loud WP_Error and never switches.
s3_reset( [
    'presshub_ai_research_search_mode' => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_model' => 'gemini-3.6-flash',
    'presshub_ai_research_deepseek_routing' => 'tier_language',
    'presshub_ai_research_deepseek_provider' => 'deepseek-main',
] );
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    [ $url, $args ] = $req;
    if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
        return [ 'response' => [ 'code' => 500 ], 'body' => 'boom' ];
    }
    return s3_gemini_search_response( [ [ 'uri' => 'https://93.184.216.90/greek', 'title' => 'Ελληνική πηγή' ] ], 'Απάντηση', [ 'ελληνική έρευνα' ] );
};
$fail_res = $W::search( [ [ 'query' => 'english research', 'language' => 'en', 'reason' => '' ] ] );
$gem_after_fail = count( array_filter( $GLOBALS['CAPTURED_REQUESTS'] ?? [], static function ( $r ) { return false !== strpos( (string) $r[0], 'generativelanguage' ); } ) );
s3_check( 'a configured backend failure returns a loud WP_Error without a silent switch', is_wp_error( $fail_res ) && 0 === $gem_after_fail );

// Operator retry and localization on DeepSeek Search API.
s3_reset( [
    'presshub_ai_research_search_mode' => 'deepseek_search_api',
    'presshub_ai_research_search_provider' => 'deepseek-main',
    'presshub_ai_research_deepseek_fetch_top' => 0,
] );
$op_bodies = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( &$op_bodies ) {
    [ $url, $args ] = $req;
    $body = json_decode( (string) ( $args['body'] ?? '' ), true );
    if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
        $op_bodies[] = $body;
        $q = (string) ( $body['query'] ?? '' );
        if ( false !== strpos( $q, 'site:' ) || false !== strpos( $q, 'lang:' ) ) {
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [] ] ) ];
        }
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
            [ 'title' => 'Retried source', 'url' => 'https://93.184.216.93/retry', 'snippet' => 'S', 'score' => 3.0 ],
        ] ] ) ];
    }
    return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
};
$op_res = $W::search( [ [ 'query' => 'site:.gov.cy lang:el ενέργεια πρόγραμμα', 'language' => 'el', 'reason' => '', 'localization' => 'el-CY' ] ] );
s3_check( 'operator query returning zero results retries once without operators', is_array( $op_res ) && 2 === count( $op_bodies ) && false !== strpos( (string) ( $op_bodies[0]['query'] ?? '' ), 'site:.gov.cy' ) && false === strpos( (string) ( $op_bodies[1]['query'] ?? '' ), 'site:' ) && false === strpos( (string) ( $op_bodies[1]['query'] ?? '' ), 'lang:' ) && false !== strpos( (string) ( $op_bodies[1]['query'] ?? '' ), 'ενέργεια' ) && ! empty( $op_bodies[0]['localization'] ?? '' ) && 'el-CY' === ( $op_bodies[0]['localization'] ?? '' ) && in_array( 'https://93.184.216.93/retry', array_column( $op_res['sources'] ?? [], 'url' ), true ) );
s3_check( 'operator retry is recorded with matching request cost rows', 2 === count( array_filter( (array) ( $GLOBALS['wpdb']->tables['wp_presshub_ai_token_logs'] ?? [] ), static function ( $r ) { return 'research_web_search' === ( $r['action_trigger'] ?? '' ) && 'deepseek' === ( $r['provider'] ?? '' ); } ) ) );

// =========================================================================
// D. PDF extraction by the model, limits, drops and cost.
// =========================================================================
s3_reset( [
    'presshub_ai_research_search_mode' => 'deepseek_search_api',
    'presshub_ai_research_search_provider' => 'deepseek-main',
    'presshub_ai_research_pdf_max_bytes' => 5000,
    'presshub_ai_research_pdf_max_pages' => 2,
    'presshub_ai_research_pdf_provider' => 'gemini-main',
    'presshub_ai_research_pdf_model' => 'gemini-3.6-flash',
] );
$pdf_bytes = "%PDF-1.4\n1 0 obj << /Type /Page >> endobj\n2 0 obj << /Type /Page >> endobj\n%%EOF";
$pdf_model_bodies = [];
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) use ( $pdf_bytes ) {
    if ( 'https://93.184.216.70/doc.pdf' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $pdf_bytes ];
    }
    return [ 'response' => [ 'code' => 404 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => 'missing' ];
};
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( &$pdf_model_bodies ) {
    [ $url, $args ] = $req;
    $body = json_decode( (string) ( $args['body'] ?? '' ), true );
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
        $pdf_model_bodies[] = $body;
        return s3_gemini_text_response( 'Extracted PDF text about solar policy findings.' );
    }
    return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
};
$pdf_fetch = $F::fetch( 'https://93.184.216.70/doc.pdf' );
s3_check( 'web fetch accepts application/pdf and returns model-extracted text', is_array( $pdf_fetch ) && 'application/pdf' === ( $pdf_fetch['content_type'] ?? '' ) && false !== strpos( (string) ( $pdf_fetch['text'] ?? '' ), 'Extracted PDF text' ) && ! empty( $pdf_fetch['pdf']['pages'] ?? null ) && 2 === (int) $pdf_fetch['pdf']['pages'] );
$pdf_part = $pdf_model_bodies[0]['contents'][0]['parts'][0]['inlineData'] ?? [];
s3_check( 'the PDF is sent to the configured PDF model as an inline file attachment', ! empty( $pdf_model_bodies ) && 'application/pdf' === ( $pdf_part['mimeType'] ?? '' ) && base64_decode( (string) ( $pdf_part['data'] ?? '' ) ) === $pdf_bytes );
$pdf_recs = array_values( array_filter( (array) ( $GLOBALS['wpdb']->tables['wp_presshub_ai_generation_records'] ?? [] ), static function ( $r ) { return 'research_pdf_extraction' === ( $r['kind'] ?? '' ); } ) );
$pdf_tokens = array_values( array_filter( (array) ( $GLOBALS['wpdb']->tables['wp_presshub_ai_token_logs'] ?? [] ), static function ( $r ) { return 'research_pdf_extraction' === ( $r['action_trigger'] ?? '' ); } ) );
s3_check( 'PDF extraction call is a generation record and a priced token-log call', 1 === count( $pdf_recs ) && 'success' === ( $pdf_recs[0]['status'] ?? '' ) && 1 === count( $pdf_tokens ) && 'gemini' === ( $pdf_tokens[0]['provider'] ?? '' ) && 'gemini-3.6-flash' === ( $pdf_tokens[0]['model'] ?? '' ) );
$pdf_cost = ! empty( $pdf_tokens ) ? PressHub_AI_Cost_Estimator::estimate( $pdf_tokens[0] ) : [ 'priced' => false, 'usd' => 0.0 ];
s3_check( 'PDF extraction is priced by the cost estimator', ! empty( $pdf_cost['priced'] ) && (float) $pdf_cost['usd'] > 0.0 );
s3_check( 'PDF extraction is a known generation kind and token action', in_array( 'research_pdf_extraction', PressHub_AI_Generation_Recorder::KINDS, true ) && isset( PressHub_AI_Token_Logger::known_actions()['research_pdf_extraction'] ) );

// PDF over byte limit: dropped with a reason, no model call.
$GLOBALS['CAPTURED_REQUESTS'] = [];
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_pdf_max_bytes'] = 1024;
$big_pdf = str_repeat( 'A', 1200 ) . $pdf_bytes;
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) use ( $big_pdf ) {
    if ( 'https://93.184.216.70/big.pdf' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $big_pdf ];
    }
    return [ 'response' => [ 'code' => 404 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => 'missing' ];
};
$big_fetch = $F::fetch( 'https://93.184.216.70/big.pdf' );
s3_check( 'a PDF over the byte limit is dropped with a reason and no model call', is_wp_error( $big_fetch ) && 'pdf_too_large' === $big_fetch->get_error_code() && 'pdf_too_large' === ( $big_fetch->get_error_data()['reason'] ?? '' ) && empty( $GLOBALS['CAPTURED_REQUESTS'] ) );

// PDF over page limit.
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_pdf_max_bytes'] = 5000;
$many_pdf = "%PDF-1.4\n1 0 obj << /Type /Page >> endobj\n2 0 obj << /Type /Page >> endobj\n3 0 obj << /Type /Page >> endobj\n%%EOF";
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) use ( $many_pdf ) {
    if ( 'https://93.184.216.70/many.pdf' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $many_pdf ];
    }
    return [ 'response' => [ 'code' => 404 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => 'missing' ];
};
$many_fetch = $F::fetch( 'https://93.184.216.70/many.pdf' );
s3_check( 'a PDF over the page limit is dropped with a reason and no model call', is_wp_error( $many_fetch ) && 'pdf_too_many_pages' === $many_fetch->get_error_code() && 'pdf_too_many_pages' === ( $many_fetch->get_error_data()['reason'] ?? '' ) && empty( $GLOBALS['CAPTURED_REQUESTS'] ) );

$GLOBALS['OPTIONS_STORE']['presshub_ai_research_pdf_max_bytes'] = 1024;
$direct_big = $F::extract_pdf_text( str_repeat( 'A', 1200 ) . $pdf_bytes, 'https://93.184.216.70/big.pdf' );
s3_check( 'extract_pdf_text enforces the byte limit directly', is_wp_error( $direct_big ) && 'pdf_too_large' === $direct_big->get_error_code() && 'pdf_too_large' === ( $direct_big->get_error_data()['reason'] ?? '' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_pdf_max_bytes'] = 5000;
$direct_many = $F::extract_pdf_text( $many_pdf, 'https://93.184.216.70/many.pdf' );
s3_check( 'extract_pdf_text enforces the page limit directly', is_wp_error( $direct_many ) && 'pdf_too_many_pages' === $direct_many->get_error_code() && 'pdf_too_many_pages' === ( $direct_many->get_error_data()['reason'] ?? '' ) );

// PDF model failure and oversized PDF in evidence: dropped as no_page_text with a reason.
s3_reset( [
    'presshub_ai_research_search_mode' => 'deepseek_search_api',
    'presshub_ai_research_search_provider' => 'deepseek-main',
    'presshub_ai_research_pdf_max_bytes' => 1024,
    'presshub_ai_research_pdf_max_pages' => 2,
    'presshub_ai_research_pdf_provider' => 'gemini-main',
    'presshub_ai_research_pdf_model' => 'gemini-3.6-flash',
    'presshub_ai_research_deepseek_fetch_top' => 0,
] );
$GLOBALS['CAPTURE_FILTER'] = s3_deepseek_filter( [
    'ηλιακή έρευνα' => [ [ 'title' => 'Official PDF', 'url' => 'https://93.184.216.70/big.pdf', 'snippet' => 'PDF', 'score' => 3.2 ] ],
] );
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) use ( $big_pdf ) {
    if ( 'https://93.184.216.70/big.pdf' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $big_pdf ];
    }
    return [ 'response' => [ 'code' => 404 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => 'missing' ];
};
$topic_pdf = [
    'slug' => 'pdf', 'story_key' => 'pdf', 'title' => 'Ηλιακή έρευνα', 'angle' => '',
    'key_names' => [ 'el' => [ 'Ηλιακή έρευνα' ], 'en' => [ 'Solar research' ], 'tr' => [ 'Güneş araştırması' ] ],
    'key_questions' => [ 'Τι αλλάζει;' ],
    'web_queries' => [ [ 'query' => 'ηλιακή έρευνα', 'language' => 'el', 'reason' => '' ] ],
    'hindsight_queries' => [], 'matched_dossier_keys' => [], 'matched_entities' => [], 'whats_new' => '',
];
$pack_pdf_big = $E::build( $topic_pdf, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
$big_drop = null;
if ( is_array( $pack_pdf_big ) ) {
    foreach ( (array) ( $pack_pdf_big['dropped'] ?? [] ) as $d ) {
        if ( ( $d['url'] ?? '' ) === 'https://93.184.216.70/big.pdf' ) { $big_drop = $d; }
    }
}
s3_check( 'an oversized PDF in evidence is dropped as no_page_text with a reason recorded', is_array( $pack_pdf_big ) && is_array( $big_drop ) && 'no_page_text' === ( $big_drop['reason'] ?? '' ) && 'pdf_too_large' === ( $big_drop['detail'] ?? '' ) && 1 === (int) ( $pack_pdf_big['source_stats']['web']['reasons']['no_page_text'] ?? 0 ) );

// PDF call counts toward the orchestrator per-article ceiling.
s3_reset( [
    'presshub_ai_research_search_mode' => 'deepseek_search_api',
    'presshub_ai_research_search_provider' => 'deepseek-main',
    'presshub_ai_research_pdf_max_bytes' => 5000,
    'presshub_ai_research_pdf_max_pages' => 2,
    'presshub_ai_research_pdf_provider' => 'gemini-main',
    'presshub_ai_research_pdf_model' => 'gemini-3.6-flash',
    'presshub_ai_research_max_cost_per_article' => '0.01',
    'presshub_ai_research_max_cost_per_day' => '10.00',
] );
$GLOBALS['POSTS_STORE'][940] = [ 'ID' => 940, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$GLOBALS['POST_META_STORE'][940] = [];
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) use ( $pdf_bytes ) {
    if ( 'https://93.184.216.70/doc.pdf' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $pdf_bytes ];
    }
    return [ 'response' => [ 'code' => 404 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => 'missing' ];
};
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    return s3_gemini_text_response( 'Extracted PDF text for cost.', 100000, 20000 );
};
$cost_step = 0;
$pdf_cost_run = $O::run( [
    'post_id' => 940, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'PDF cost', 'topic_key' => 'pdf-cost',
], [ 'decide' => static function () use ( &$cost_step ) {
    $cost_step++;
    if ( 1 === $cost_step ) {
        return [ 'decision' => 'continue', 'reason' => 'read pdf', 'assignment' => [ 'tool' => 'fetch_source', 'reason' => 'read official pdf', 'args' => [ 'url' => 'https://93.184.216.70/doc.pdf' ] ] ];
    }
    return [ 'decision' => 'ready', 'reason' => 'should stop at cost ceiling' ];
} ] );
s3_check( 'the PDF call counts toward the orchestrator per-article cost ceiling', is_array( $pdf_cost_run ) && 'needs_editors' === ( $pdf_cost_run['status'] ?? '' ) && 'max_cost_per_article' === ( $pdf_cost_run['reason_code'] ?? '' ) && 1 === $cost_step && (float) ( $pdf_cost_run['usage']['cost_article_usd'] ?? 0 ) > 0.0 );

// A PDF whose extracted text is clipped goes through Knowledge Cuts, and a failed PDF is recorded.
s3_reset( [
    'presshub_ai_research_search_mode' => 'deepseek_search_api',
    'presshub_ai_research_search_provider' => 'deepseek-main',
    'presshub_ai_research_pdf_max_bytes' => 5000,
    'presshub_ai_research_pdf_max_pages' => 2,
    'presshub_ai_research_pdf_provider' => 'gemini-main',
    'presshub_ai_research_pdf_model' => 'gemini-3.6-flash',
    'presshub_ai_research_deepseek_fetch_top' => 0,
] );
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) use ( $pdf_bytes ) {
    if ( 'https://93.184.216.72/long.pdf' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $pdf_bytes ];
    }
    return [ 'response' => [ 'code' => 404 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => 'missing' ];
};
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    [ $url, $args ] = $req;
    $body = json_decode( (string) ( $args['body'] ?? '' ), true );
    if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
            [ 'title' => 'Long PDF text', 'url' => 'https://93.184.216.72/long.pdf', 'snippet' => 'PDF', 'score' => 3.2 ],
        ] ] ) ];
    }
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
        return s3_gemini_text_response( str_repeat( 'Long extracted PDF paragraph text. ', 400 ), 500, 200 );
    }
    return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
};
PressHub_AI_Knowledge_Cuts::clear_pending();
$pack_pdf_clip = $E::build( $topic_pdf, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
PressHub_AI_Knowledge_Cuts::start_call( 'research_article' );
$pdf_material = PressHub_AI_Knowledge_Cuts::last_material();
$pdf_clip_cuts = is_array( $pack_pdf_clip ) ? array_filter( (array) ( $pack_pdf_clip['cuts'] ?? [] ), static function ( $c ) { return 'clipped' === ( $c['reason'] ?? '' ) && false !== strpos( (string) ( $c['item'] ?? '' ), 'web source' ); } ) : [];
$pdf_kept = is_array( $pack_pdf_clip ) ? array_values( array_filter( (array) ( $pack_pdf_clip['sources'] ?? [] ), static function ( $s ) { return false !== strpos( (string) ( $s['url'] ?? '' ), 'long.pdf' ); } ) ) : [];
s3_check( 'text clipped from a PDF goes through Knowledge Cuts and is recorded', ! empty( $pdf_clip_cuts ) && is_array( $pdf_material ) && ! empty( array_filter( $pdf_material, static function ( $c ) { return 'clipped' === ( $c['reason'] ?? '' ) && false !== strpos( (string) ( $c['item'] ?? '' ), 'web source' ); } ) ) && ! empty( $pdf_kept ) && ( function_exists( 'mb_strlen' ) ? mb_strlen( (string) $pdf_kept[0]['content'] ) : strlen( (string) $pdf_kept[0]['content'] ) ) <= $E::WEB_SOURCE_CHARS + 1 );

// A PDF whose model call fails is dropped as no_page_text with a reason.
s3_reset( [
    'presshub_ai_research_search_mode' => 'deepseek_search_api',
    'presshub_ai_research_search_provider' => 'deepseek-main',
    'presshub_ai_research_pdf_max_bytes' => 5000,
    'presshub_ai_research_pdf_max_pages' => 2,
    'presshub_ai_research_pdf_provider' => 'gemini-main',
    'presshub_ai_research_pdf_model' => 'gemini-3.6-flash',
    'presshub_ai_research_deepseek_fetch_top' => 0,
] );
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) use ( $pdf_bytes ) {
    if ( 'https://93.184.216.72/long.pdf' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $pdf_bytes ];
    }
    return [ 'response' => [ 'code' => 404 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => 'missing' ];
};
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    [ $url, $args ] = $req;
    if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
            [ 'title' => 'Failed PDF', 'url' => 'https://93.184.216.72/long.pdf', 'snippet' => 'PDF', 'score' => 3.2 ],
        ] ] ) ];
    }
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
        return [ 'response' => [ 'code' => 500 ], 'body' => 'model down' ];
    }
    return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
};
$pack_pdf_fail = $E::build( $topic_pdf, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
$fail_drop = null;
if ( is_array( $pack_pdf_fail ) ) {
    foreach ( (array) ( $pack_pdf_fail['dropped'] ?? [] ) as $d ) {
        if ( ( $d['url'] ?? '' ) === 'https://93.184.216.72/long.pdf' ) { $fail_drop = $d; }
    }
}
s3_check( 'a failed PDF model call is dropped as no_page_text with a reason', is_array( $pack_pdf_fail ) && is_array( $fail_drop ) && 'no_page_text' === ( $fail_drop['reason'] ?? '' ) && '' !== (string) ( $fail_drop['detail'] ?? '' ) );

// =========================================================================
// E. Consent wall and paywall stub detector.
// =========================================================================
s3_reset();
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
    if ( 'https://93.184.216.71/consent' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><h1>Before you continue</h1><p>We use cookies and data to deliver our services. Accept all cookies or manage preferences.</p></body></html>' ];
    }
    if ( 'https://93.184.216.71/paywall' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><article><h1>Big story</h1><p>Subscribe to continue reading. Already a subscriber? Sign in to continue reading this article.</p></article></body></html>' ];
    }
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><article><p>A normal news article about the story that mentions cookies and subscriptions in passing while giving real reporting and quotes from several people over many paragraphs.</p></article></body></html>' ];
};
$consent_fetch = $F::fetch( 'https://93.184.216.71/consent' );
$paywall_fetch = $F::fetch( 'https://93.184.216.71/paywall' );
$normal_fetch  = $F::fetch( 'https://93.184.216.71/article' );
s3_check( 'an HTTP-200 consent wall is rejected with its own reason', is_wp_error( $consent_fetch ) && 'consent_wall' === $consent_fetch->get_error_code() );
s3_check( 'an HTTP-200 paywall stub is rejected with its own reason', is_wp_error( $paywall_fetch ) && 'paywall_stub' === $paywall_fetch->get_error_code() );
s3_check( 'a normal article is still fetched as page text', is_array( $normal_fetch ) && false !== strpos( (string) ( $normal_fetch['text'] ?? '' ), 'normal news article' ) );

s3_reset( [
    'presshub_ai_research_search_mode' => 'deepseek_search_api',
    'presshub_ai_research_search_provider' => 'deepseek-main',
    'presshub_ai_research_deepseek_fetch_top' => 0,
] );
$GLOBALS['CAPTURE_FILTER'] = s3_deepseek_filter( [
    'ηλιακή έρευνα' => [
        [ 'title' => 'Consent stub', 'url' => 'https://93.184.216.71/consent', 'snippet' => 'S', 'score' => 3.2 ],
        [ 'title' => 'Paywall stub', 'url' => 'https://93.184.216.71/paywall', 'snippet' => 'S', 'score' => 3.1 ],
    ],
] );
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
    if ( 'https://93.184.216.71/consent' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><h1>Before you continue</h1><p>We use cookies and data to deliver our services. Accept all cookies or manage preferences.</p></body></html>' ];
    }
    if ( 'https://93.184.216.71/paywall' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><article><h1>Big story</h1><p>Subscribe to continue reading. Already a subscriber? Sign in to continue reading this article.</p></article></body></html>' ];
    }
    return [ 'response' => [ 'code' => 404 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => 'missing' ];
};
$pack_stub = $E::build( $topic_pdf, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
$stub_reasons = is_array( $pack_stub ) ? array_column( (array) ( $pack_stub['dropped'] ?? [] ), 'reason', 'url' ) : [];
s3_check( 'consent and paywall pages are dropped in evidence with their own reasons', is_array( $pack_stub ) && 'consent_wall' === ( $stub_reasons['https://93.184.216.71/consent'] ?? '' ) && 'paywall_stub' === ( $stub_reasons['https://93.184.216.71/paywall'] ?? '' ) && 0 === count( array_filter( (array) ( $pack_stub['sources'] ?? [] ), static function ( $s ) { return 'web' === ( $s['kind'] ?? '' ); } ) ) );

// Router outlet-family dedup: one outlet family across both backends keeps one source.
s3_reset( [
    'presshub_ai_research_search_mode' => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_model' => 'gemini-3.6-flash',
    'presshub_ai_research_deepseek_routing' => 'tier_language',
    'presshub_ai_research_deepseek_provider' => 'deepseek-main',
    'presshub_ai_research_deepseek_fetch_top' => 0,
] );
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    [ $url, $args ] = $req;
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
        return s3_gemini_search_response( [ [ 'uri' => 'https://en.news.com.cy/from-gemini', 'title' => 'Greek edition' ] ], 'Απάντηση', [ 'ελληνική έρευνα' ] );
    }
    return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
        [ 'title' => 'Same family from DeepSeek', 'url' => 'https://www.news.com.cy/from-deepseek', 'snippet' => 'S', 'score' => 3.0 ],
    ] ] ) ];
};
$dedup_res = $W::search( [
    [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '', 'localization' => 'el-CY' ],
    [ 'query' => 'english research', 'language' => 'en', 'reason' => '', 'localization' => 'en-GB' ],
] );
$dedup_family = is_array( $dedup_res ) ? array_filter( array_column( $dedup_res['sources'] ?? [], 'url' ), static function ( $u ) { return false !== strpos( (string) $u, 'news.com.cy' ); } ) : [];
$dedup_drops = is_array( $dedup_res ) ? array_column( $dedup_res['dropped'] ?? [], 'reason' ) : [];
s3_check( 'router deduplicates sources from the same outlet family across backends', 1 === count( $dedup_family ) && in_array( 'outlet_duplicate', $dedup_drops, true ) );

// =========================================================================
// =========================================================================
// F. Cost test for routed searches (both backends priced).
// =========================================================================
s3_reset( [
    'presshub_ai_research_search_mode' => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_model' => 'gemini-3.6-flash',
    'presshub_ai_research_deepseek_routing' => 'tier_language',
    'presshub_ai_research_deepseek_provider' => 'deepseek-main',
    'presshub_ai_research_deepseek_fetch_top' => 0,
] );
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    [ $url, $args ] = $req;
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
        return s3_gemini_search_response( [ [ 'uri' => 'https://93.184.216.90/greek', 'title' => 'Ελληνική πηγή' ] ], 'Απάντηση', [ 'ελληνική έρευνα' ] );
    }
    return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
        [ 'title' => 'English source', 'url' => 'https://93.184.216.91/en', 'snippet' => 'S', 'score' => 3.0 ],
    ] ] ) ];
};
$routed_cost_res = $W::search( [
    [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '', 'localization' => 'el-CY' ],
    [ 'query' => 'english research', 'language' => 'en', 'reason' => '', 'localization' => 'en-GB' ],
] );
$cost_rows = array_values( array_filter( (array) ( $GLOBALS['wpdb']->tables['wp_presshub_ai_token_logs'] ?? [] ), static function ( $r ) { return 'research_web_search' === ( $r['action_trigger'] ?? '' ); } ) );
$routed_total = 0.0;
foreach ( $cost_rows as $row ) {
    $est = PressHub_AI_Cost_Estimator::estimate( $row );
    if ( ! empty( $est['priced'] ) ) { $routed_total += (float) $est['usd']; }
}
$providers_logged = array_values( array_unique( array_column( $cost_rows, 'provider' ) ) );
s3_check( 'routed searches price both the Gemini grounding call and the DeepSeek API call', is_array( $routed_cost_res ) && 2 <= count( $cost_rows ) && in_array( 'gemini', $providers_logged, true ) && in_array( 'deepseek', $providers_logged, true ) && $routed_total > 0.014 );

// =========================================================================
// G. Help, docs and settings regeneration guards.
// =========================================================================
$help = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-help-admin.php' );
s3_check( 'Help explains academic pre-loop, the DeepSeek router, PDF extraction by model and stub detection', false !== stripos( $help, 'academic' ) && false !== stripos( $help, 'DeepSeek router' ) && false !== stripos( $help, 'PDF' ) && false !== stripos( $help, 'consent' ) && false !== stripos( $help, 'paywall' ) );
$docs = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/research-orchestrator.md' );
s3_check( 'research-orchestrator docs record slice 3 behaviour', false !== stripos( $docs, 'academic pre-loop' ) && false !== stripos( $docs, 'DeepSeek router' ) && false !== stripos( $docs, 'PDF' ) && false !== stripos( $docs, 'paywall' ) );
$plugin_src = (string) file_get_contents( dirname( __DIR__ ) . '/presshub-ai-editor.php' );
s3_check( 'plugin version is bumped past 2.143.39', (bool) preg_match( "/Version:\s*(\d+\.\d+\.\d+)/", $plugin_src, $vm ) && version_compare( $vm[1], '2.143.39', '>' ) );

echo "ResearchSourcingSlice3Test: {$checks} checks, {$failures} failed.\n";
if ( 0 === $failures ) {
    echo "OK\n";
}
exit( $failures > 0 ? 1 : 0 );
