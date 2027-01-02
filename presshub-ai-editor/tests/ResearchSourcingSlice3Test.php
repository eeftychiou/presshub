<?php
/**
 * #564 (#554 slice 3): academic pre-loop, DeepSeek tier/language router,
 * PDF extraction by an AI models row, and consent/paywall stub detection.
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
$O = 'PressHub_AI_Research_Orchestrator';
$S = 'PressHub_AI_Settings_Storage';
$F = 'PressHub_AI_Research_Web_Fetch';
$T = 'PressHub_AI_Research_Topic_Selector';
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
        'presshub_ai_research_search_routing' => 'single',
        'presshub_ai_research_search_deepseek_provider' => '',
        'presshub_ai_research_search_deepseek_model' => '',
        'presshub_ai_research_search_deepseek_timeout' => '',
        'presshub_ai_research_search_languages' => [ 'el', 'en' ],
        'presshub_ai_research_extra_search_languages' => 0,
        'presshub_ai_research_max_queries_per_topic' => 3,
        'presshub_ai_research_max_sources_per_topic' => 6,
        'presshub_ai_research_max_sources_per_website' => 2,
        'presshub_ai_research_deepseek_fetch_top' => 0,
        'presshub_ai_research_min_source_languages' => 1,
        'presshub_ai_research_pdf_provider' => 'gemini-main',
        'presshub_ai_research_pdf_model' => 'gemini-3.6-flash',
        'presshub_ai_research_pdf_temperature' => '',
        'presshub_ai_research_pdf_max_tokens' => '',
        'presshub_ai_research_pdf_timeout' => '',
        'presshub_ai_research_pdf_max_bytes' => 1048576,
        'presshub_ai_research_pdf_max_pages' => 20,
        'presshub_ai_research_articles_enabled' => 1,
        'presshub_ai_research_academic_search_enabled' => 1,
        'presshub_ai_research_academic_contact_email' => 'newsroom@example.test',
        'presshub_ai_research_academic_openalex_api_key' => 'oa-test-secret-slice3',
        'presshub_ai_research_orchestrator_provider' => 'gemini-main',
        'presshub_ai_research_orchestrator_model' => 'gemini-3.6-flash',
        'presshub_ai_memory_bridge_enabled' => 0,
        'presshub_ai_dossier_enabled' => 0,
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
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><p>Page text for ' . (string) $url . ' about the story and its policy background.</p></body></html>' ];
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

if ( class_exists( $F ) ) {
    $F::set_resolver( static function ( $host ) {
        $host = trim( (string) $host );
        return '' !== $host ? [ '93.184.216.34' ] : [];
    } );
}

function s3_deepseek_filter( array $by_query ): callable {
    return static function ( $existing, $req ) use ( $by_query ) {
        [ $url, $args ] = $req;
        $body = json_decode( (string) ( $args['body'] ?? '' ), true );
        if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
            $q = (string) ( $body['query'] ?? '' );
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => $by_query[ $q ] ?? [] ] ) ];
        }
        return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
    };
}

function s3_gemini_answer( string $answer, array $chunks = [] ): array {
    return [
        'response' => [ 'code' => 200 ],
        'headers'  => [ 'content-type' => 'application/json' ],
        'body'     => wp_json_encode( [
            'candidates' => [
                [
                    'content' => [ 'parts' => [ [ 'text' => $answer ] ] ],
                    'groundingMetadata' => [
                        'webSearchQueries'  => [],
                        'groundingChunks'   => array_map( static function ( $c ) { return [ 'web' => $c ]; }, $chunks ),
                        'groundingSupports' => [],
                    ],
                ],
            ],
            'usageMetadata' => [ 'promptTokenCount' => 100, 'candidatesTokenCount' => 50, 'totalTokenCount' => 150 ],
        ] ),
    ];
}

function s3_pdf( int $pages = 1, string $padding = '' ): string {
    $s = "%PDF-1.4\n";
    for ( $i = 1; $i <= $pages; $i++ ) {
        $s .= $i . " 0 obj\n<< /Type /Page /Parent 1 0 R >>\nendobj\n";
    }
    if ( '' !== $padding ) {
        $s .= "% " . $padding . "\n";
    }
    return $s . "%%EOF\n";
}

function s3_pdf_gemini_filter( string $extracted, array &$captured ): callable {
    return static function ( $existing, $req ) use ( $extracted, &$captured ) {
        [ $url, $args ] = $req;
        if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
            $captured[] = json_decode( (string) ( $args['body'] ?? '' ), true );
            return s3_gemini_answer( $extracted );
        }
        return [ 'response' => [ 'code' => 500 ], 'body' => 'unexpected' ];
    };
}

function s3_topic( array $extra = [] ): array {
    return array_merge( [
        'slug' => 'slice3', 'story_key' => 'slice3', 'title' => 'Ενεργειακή πολιτική', 'angle' => 'Επίσημα δεδομένα και μελέτες',
        'key_names' => [ 'el' => [ 'Ενεργειακή πολιτική' ], 'en' => [ 'Energy policy' ], 'tr' => [ 'Enerji politikası' ] ],
        'key_questions' => [ 'Τι αλλάζει;' ],
        'web_queries' => [ [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '' ] ],
        'hindsight_queries' => [], 'matched_dossier_keys' => [], 'matched_entities' => [], 'whats_new' => '',
    ], $extra );
}

function s3_topic_json( array $extra = [] ): array {
    return array_merge( [
        'slug' => 'slice3', 'story_key' => 'slice3', 'title' => 'Ενεργειακή πολιτική', 'angle' => 'Επίσημα δεδομένα',
        'story_summary' => 'Η κυβέρνηση ανακοίνωσε νέα ενεργειακή πολιτική.',
        'key_names' => [ 'el' => [ 'Ενεργειακή πολιτική' ], 'en' => [ 'Energy policy' ], 'tr' => [ 'Enerji politikası' ] ],
        'key_questions' => [ 'Τι αλλάζει;', 'Ποιοι ωφελούνται;', 'Πότε ισχύει;' ],
        'web_queries' => [ [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '' ] ],
        'hindsight_queries' => [ 'Προηγούμενη κάλυψη;' ],
        'matched_dossier_keys' => [], 'matched_entities' => [], 'whats_new' => '', 'suggested_category' => '',
    ], $extra );
}

function s3_token_rows(): array {
    return (array) ( $GLOBALS['wpdb']->tables['wp_presshub_ai_token_logs'] ?? [] );
}
function s3_record_rows(): array {
    return (array) ( $GLOBALS['wpdb']->tables['wp_presshub_ai_generation_records'] ?? [] );
}
function s3_logs_cost( array $logs ): float {
    $sum = 0.0;
    foreach ( (array) ( $logs['items'] ?? [] ) as $row ) {
        $sum += (float) ( $row['cost_usd'] ?? 0.0 );
    }
    return $sum;
}

// =========================================================================
// A. Academic pre-loop, topic-selector academic/primary query fields.
// =========================================================================

// A1. Settings / model rows exist for the new knobs and PDF/DeepSeek rows.
$settings_expect = [
    'presshub_ai_research_search_routing'          => [ 'section' => 'daily-briefing', 'default' => 'single' ],
    'presshub_ai_research_pdf_max_bytes'           => [ 'section' => 'daily-briefing', 'default' => 5242880 ],
    'presshub_ai_research_pdf_max_pages'           => [ 'section' => 'daily-briefing', 'default' => 20 ],
    'presshub_ai_research_pdf_provider'            => [ 'section' => 'ai-models', 'default' => '' ],
    'presshub_ai_research_pdf_model'               => [ 'section' => 'ai-models', 'default' => '' ],
    'presshub_ai_research_search_deepseek_provider'=> [ 'section' => 'ai-models', 'default' => '' ],
    'presshub_ai_research_search_deepseek_model'   => [ 'section' => 'ai-models', 'default' => '' ],
];
$missing_settings = [];
foreach ( $settings_expect as $key => $want ) {
    $entry = PressHub_Settings_Registry::get( $key );
    if ( ! is_array( $entry ) || 'active' !== ( $entry['status'] ?? '' ) || empty( $entry['rendered'] ) || $want['section'] !== PressHub_Settings_Sections::section_of( $key ) ) {
        $missing_settings[] = $key;
    }
}
s3_check( 'new slice 3 settings are registered active/rendered in their sections (Daily Briefing / AI models)', empty( $missing_settings ) );
$has_sanitizers = method_exists( $S, 'sanitize_research_search_routing' ) && method_exists( $S, 'get_research_search_routing' ) && method_exists( $S, 'sanitize_research_pdf_max_bytes' ) && method_exists( $S, 'get_research_pdf_max_bytes' ) && method_exists( $S, 'sanitize_research_pdf_max_pages' ) && method_exists( $S, 'get_research_pdf_max_pages' );
s3_check( 'new settings have clamping sanitizers and getters with documented defaults', $has_sanitizers && 'single' === $S::sanitize_research_search_routing( 'nope' ) && 'tier_language' === $S::sanitize_research_search_routing( 'tier_language' ) && 5242880 === $S::sanitize_research_pdf_max_bytes( 'abc' ) && 65536 === $S::sanitize_research_pdf_max_bytes( 1 ) && 20971520 === $S::sanitize_research_pdf_max_bytes( 999999999 ) && 20 === $S::sanitize_research_pdf_max_pages( 'abc' ) && 1 === $S::sanitize_research_pdf_max_pages( 0 ) && 100 === $S::sanitize_research_pdf_max_pages( 999 ) );
$rows = class_exists( 'PressHub_Model_Tasks' ) ? PressHub_Model_Tasks::rows() : [];
s3_check( 'PDF extraction is an AI models row and the DeepSeek router backend has a row too', isset( $rows['research_pdf']['module'] ) && 'research_pdf' === $rows['research_pdf']['module'] && 'presshub_ai_research_pdf_provider' === ( $rows['research_pdf']['provider'] ?? '' ) && 'presshub_ai_research_pdf_model' === ( $rows['research_pdf']['model'] ?? '' ) && isset( $rows['research_search_deepseek'] ) && 'research_search_deepseek' === ( $rows['research_search_deepseek']['module'] ?? '' ) && 'presshub_ai_research_search_deepseek_provider' === ( $rows['research_search_deepseek']['provider'] ?? '' ) && array_key_exists( 'presshub_ai_research_pdf_model', PressHub_Model_Tasks::MODEL_OPTIONS ) && array_key_exists( 'presshub_ai_research_search_deepseek_model', PressHub_Model_Tasks::MODEL_OPTIONS ) );
$pdf_prompt_asset = dirname( __DIR__ ) . '/assets/prompts/research/pdf_extract_system.txt';
s3_check( 'PDF extraction prompt is an asset file (never inline fallback)', is_readable( $pdf_prompt_asset ) && strlen( trim( (string) file_get_contents( $pdf_prompt_asset ) ) ) > 40 );

// A2. Topic selector prompt and parser carry academic_queries and primary_queries.
$topic_prompt = (string) file_get_contents( dirname( __DIR__ ) . '/assets/prompts/research/topic_selector.txt' );
s3_check( 'topic_selector prompt asks for academic_queries and primary_queries', false !== strpos( $topic_prompt, 'academic_queries' ) && false !== strpos( $topic_prompt, 'primary_queries' ) );
$parsed = $T::parse_topics( [ 'topics' => [ s3_topic_json( [
    'academic_queries' => [ 'climate policy islands', 'energy transition Cyprus' ],
    'primary_queries'  => [ [ 'query' => 'site:europa.eu energy policy Cyprus', 'language' => 'en', 'reason' => 'official EU documents', 'localization' => 'en-GB' ] ],
] ) ] ] );
$pt = is_array( $parsed ) && isset( $parsed['topics'][0] ) ? $parsed['topics'][0] : [];
s3_check( 'topic selector parser keeps academic_queries and primary_queries', [ 'climate policy islands', 'energy transition Cyprus' ] === ( $pt['academic_queries'] ?? null ) && 1 === count( (array) ( $pt['primary_queries'] ?? [] ) ) && 'site:europa.eu energy policy Cyprus' === ( $pt['primary_queries'][0]['query'] ?? '' ) && 'en' === ( $pt['primary_queries'][0]['language'] ?? '' ) && 'en-GB' === ( $pt['primary_queries'][0]['localization'] ?? '' ) );

// A3. Academic pre-loop on: configured connection + academic queries -> academic sources via the Slice 1 pipeline.
s3_reset();
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
    $url = (string) $url;
    if ( false !== strpos( $url, 'api.openalex.org/works' ) ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => wp_json_encode( [ 'meta' => [ 'count' => 1 ], 'results' => [
            [
                'id' => 'https://openalex.org/W1',
                'doi' => 'https://doi.org/10.1234/alpha',
                'title' => 'Climate policy in small islands',
                'publication_year' => 2024,
                'publication_date' => '2024-05-01',
                'language' => 'en',
                'authorships' => [ [ 'author' => [ 'display_name' => 'Ada Lovelace' ] ] ],
                'primary_location' => [ 'landing_page_url' => 'https://example.test/alpha', 'source' => [ 'display_name' => 'Journal of Tests' ] ],
                'abstract_inverted_index' => [ 'Climate' => [ 0 ], 'policy' => [ 1 ], 'matters' => [ 2 ], 'for' => [ 3 ], 'islands' => [ 4 ] ],
            ],
        ] ] ) ];
    }
    if ( false !== strpos( $url, 'api.crossref.org/works' ) ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => wp_json_encode( [ 'status' => 'ok', 'message' => [ 'total-results' => 1, 'items' => [
            [
                'DOI' => '10.5555/gamma', 'title' => [ 'Testing academic search' ],
                'author' => [ [ 'given' => 'Maria', 'family' => 'Curie' ] ],
                'issued' => [ 'date-parts' => [ [ 2022, 3, 4 ] ] ],
                'container-title' => [ 'Journal of Tests' ], 'publisher' => 'Test Press',
                'abstract' => '<jats:p>A short abstract about testing energy policy.</jats:p>',
                'URL' => 'https://example.test/gamma', 'language' => 'en',
            ],
        ] ] ] ) ];
    }
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><p>Web article body about the energy policy story and official documents.</p></body></html>' ];
};
$GLOBALS['CAPTURE_FILTER'] = s3_deepseek_filter( [
    'ελληνική έρευνα' => [ [ 'title' => 'Web report', 'url' => 'https://www.worldwire.org/story', 'snippet' => 'Web', 'score' => 3.0 ] ],
] );
$topic_acad = s3_topic( [ 'academic_queries' => [ 'climate policy islands' ] ] );
$pack_acad = $E::build( $topic_acad, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
s3_check( 'academic pre-loop evidence build succeeds', is_array( $pack_acad ) );
$acad_sources = [];
if ( is_array( $pack_acad ) ) {
    foreach ( (array) $pack_acad['sources'] as $s ) {
        if ( 'academic' === ( $s['source_type'] ?? '' ) ) { $acad_sources[] = $s; }
    }
    $acad_urls = array_column( (array) ( $pack_acad['verified_sources'] ?? [] ), 'url' );
    $acad_get_urls = array_map( static function ( $g ) { return (string) ( $g[0] ?? '' ); }, (array) ( $GLOBALS['CAPTURED_GETS'] ?? [] ) );
    $openalex_urls = array_values( array_filter( $acad_get_urls, static function ( $u ) { return false !== strpos( $u, 'api.openalex.org/works' ); } ) );
    $crossref_urls = array_values( array_filter( $acad_get_urls, static function ( $u ) { return false !== strpos( $u, 'api.crossref.org/works' ); } ) );
    s3_check( 'academic pre-loop runs OpenAlex and Crossref with the academic query and adds academic sources with tier academic', 1 === count( $openalex_urls ) && 1 === count( $crossref_urls ) && false !== strpos( rawurldecode( $openalex_urls[0] ), 'climate policy islands' ) && count( $acad_sources ) >= 1 && 0 === strpos( (string) ( $acad_sources[0]['ref'] ?? '' ), 'academic:' ) && 'academic' === $E::source_tier( $acad_sources[0] ) );
    $acad_verified = array_values( array_filter( (array) $pack_acad['verified_sources'], static function ( $v ) { return 'academic' === ( $v['source_type'] ?? '' ); } ) );
    s3_check( 'academic pre-loop results go through safe-URL verify into verified_sources with DOI metadata', count( $acad_verified ) >= 1 && in_array( 'https://doi.org/10.1234/alpha', $acad_urls, true ) && 'academic' === ( $acad_verified[0]['kind'] ?? '' ) && (int) ( $pack_acad['source_stats']['academic']['kept'] ?? 0 ) >= 1 );
    s3_check( 'academic pre-loop result text comes from the abstract (clipped through the Slice 1 pipeline)', count( $acad_sources ) >= 1 && false !== strpos( (string) ( $acad_sources[0]['content'] ?? '' ), 'Climate policy matters' ) );
}

// A4. Academic pre-loop off: no connection -> skipped and logged, never an error.
s3_reset( [ 'presshub_ai_research_academic_contact_email' => '' ] );
$GLOBALS['CAPTURE_FILTER'] = s3_deepseek_filter( [
    'ελληνική έρευνα' => [ [ 'title' => 'Web report', 'url' => 'https://www.worldwire.org/story', 'snippet' => 'Web', 'score' => 3.0 ] ],
] );
$s3_log_file = sys_get_temp_dir() . '/presshub-s3-' . uniqid() . '.log';
@unlink( $s3_log_file );
PressHub_AI_Logger::set_log_file_path( $s3_log_file );
$pack_noacad = $E::build( $topic_acad, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
$s3_log_text = (string) @file_get_contents( $s3_log_file );
@unlink( $s3_log_file );
PressHub_AI_Logger::set_log_file_path( null );
$acad_get_urls_off = array_map( static function ( $g ) { return (string) ( $g[0] ?? '' ); }, (array) ( $GLOBALS['CAPTURED_GETS'] ?? [] ) );
s3_check( 'academic pre-loop without a connection is skipped and logged, never an error', is_array( $pack_noacad ) && ! is_wp_error( $pack_noacad ) && empty( array_filter( $acad_get_urls_off, static function ( $u ) { return false !== strpos( $u, 'api.openalex.org' ) || false !== strpos( $u, 'api.crossref.org' ); } ) ) && false !== stripos( $s3_log_text, 'academic pre-loop skipped' ) && true === ( $pack_noacad['search']['academic']['skipped'] ?? false ) && 0 === (int) ( $pack_noacad['source_stats']['academic']['kept'] ?? -1 ) );

// A5. academic_search tool is hidden from the catalog while unconfigured.
s3_reset( [ 'presshub_ai_research_academic_contact_email' => '' ] );
$catalog_off = array_column( $O::tool_catalog(), 'id' );
s3_check( 'academic_search is omitted from the tool catalog without a valid connection', ! in_array( 'academic_search', $catalog_off, true ) );
s3_reset();
$catalog_on = array_column( $O::tool_catalog(), 'id' );
s3_check( 'academic_search stays in the tool catalog when configured and switched on', in_array( 'academic_search', $catalog_on, true ) );

// =========================================================================
// B. DeepSeek tier/language router, operators and fetch quota.
// =========================================================================
$has_router = method_exists( $W, 'route_query_entries' );
$router_entries = method_exists( $W, 'normalize_queries' ) ? $W::normalize_queries( [
    [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '', 'localization' => 'el-CY' ],
    [ 'query' => 'site:europa.eu energy policy', 'language' => 'en', 'reason' => '', 'primary' => true, 'localization' => 'en-GB' ],
    [ 'query' => 'enerji politikası', 'language' => 'tr', 'reason' => '', 'localization' => 'tr-TR' ],
    [ 'query' => 'site:gov.cy ελληνική έρευνα', 'language' => 'el', 'reason' => '', 'primary' => true, 'localization' => 'el-CY' ],
] ) : [];
s3_check( 'normalize_queries keeps the primary flag on query entries', 4 === count( $router_entries ) && true === ( $router_entries[1]['primary'] ?? false ) && true === ( $router_entries[3]['primary'] ?? false ) && false === ( $router_entries[0]['primary'] ?? false ) && false === ( $router_entries[2]['primary'] ?? false ) );
$route_both = $has_router ? $W::route_query_entries( $router_entries, true, true ) : [];
$route_ds   = $has_router ? $W::route_query_entries( $router_entries, false, true ) : [];
$route_gem  = $has_router ? $W::route_query_entries( $router_entries, true, false ) : [];
$g_queries  = array_column( (array) ( $route_both['gemini'] ?? [] ), 'query' );
$d_queries  = array_column( (array) ( $route_both['deepseek'] ?? [] ), 'query' );
s3_check( 'router sends primary (even Greek) and non-Greek queries to DeepSeek and the rest to Gemini', [ 'ελληνική έρευνα' ] === $g_queries && [ 'site:europa.eu energy policy', 'enerji politikası', 'site:gov.cy ελληνική έρευνα' ] === $d_queries );
s3_check( 'router routes everything to the sole configured backend when only one is configured', 4 === count( (array) ( $route_ds['deepseek'] ?? [] ) ) && empty( (array) ( $route_ds['gemini'] ?? [] ) ) && 4 === count( (array) ( $route_gem['gemini'] ?? [] ) ) && empty( (array) ( $route_gem['deepseek'] ?? [] ) ) );

// B1. End-to-end router search with both backends and operators + localization forwarding.
s3_reset( [
    'presshub_ai_research_search_mode' => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_model' => 'gemini-3.6-flash',
    'presshub_ai_research_search_deepseek_provider' => 'deepseek-main',
    'presshub_ai_research_search_deepseek_model' => 'deepseek-chat',
    'presshub_ai_research_search_routing' => 'tier_language',
    'presshub_ai_research_search_languages' => [ 'el', 'en', 'tr' ],
] );
$router_calls = [ 'gemini' => [], 'deepseek' => [] ];
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( &$router_calls ) {
    [ $url, $args ] = $req;
    $body = json_decode( (string) ( $args['body'] ?? '' ), true );
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
        $router_calls['gemini'][] = $body;
        $user = (string) ( $body['contents'][0]['parts'][0]['text'] ?? '' );
        if ( false !== strpos( $user, 'ελληνική έρευνα' ) ) {
            return s3_gemini_answer( 'Απάντηση', [ [ 'uri' => 'https://93.184.216.50/el', 'title' => 'Ελληνική πηγή' ] ] );
        }
        return [ 'response' => [ 'code' => 500 ], 'body' => 'gemini called for non-Greek query' ];
    }
    if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
        $router_calls['deepseek'][] = $body;
        $q = (string) ( $body['query'] ?? '' );
        if ( false !== strpos( $q, 'europa.eu' ) ) {
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [ [ 'title' => 'EU report', 'url' => 'https://data.europa.eu/report', 'snippet' => 'EU', 'score' => 3.2 ] ] ] ) ];
        }
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [ [ 'title' => 'TR report', 'url' => 'https://93.184.216.54/tr', 'snippet' => 'TR', 'score' => 3.1 ] ] ] ) ];
    }
    return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
};
$router_queries = [
    [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '', 'localization' => 'el-CY' ],
    [ 'query' => 'site:europa.eu -site:philenews.com energy policy', 'language' => 'en', 'reason' => '', 'primary' => true, 'localization' => 'en-GB' ],
    [ 'query' => 'enerji politikası lang:tr', 'language' => 'tr', 'reason' => '', 'localization' => 'tr-TR' ],
];
$router_res = $W::search( $router_queries );
s3_check( 'router runs Gemini for the Greek query and DeepSeek for primary/non-Greek queries', is_array( $router_res ) && 1 === count( $router_calls['gemini'] ) && 2 === count( $router_calls['deepseek'] ) );
if ( is_array( $router_res ) ) {
    $g_user = (string) ( $router_calls['gemini'][0]['contents'][0]['parts'][0]['text'] ?? '' );
    $ds_by_q = [];
    foreach ( $router_calls['deepseek'] as $b ) { $ds_by_q[ (string) ( $b['query'] ?? '' ) ] = $b; }
    $eu_body = $ds_by_q['site:europa.eu -site:philenews.com energy policy'] ?? [];
    $tr_body = $ds_by_q['enerji politikası lang:tr'] ?? [];
    s3_check( 'router forwards localization and keeps site:/-site:/lang: operators on DeepSeek requests', false !== strpos( $g_user, 'ελληνική έρευνα' ) && false === strpos( $g_user, 'energy policy' ) && 'en-GB' === ( $eu_body['localization'] ?? '' ) && 'tr-TR' === ( $tr_body['localization'] ?? '' ) && false !== strpos( (string) ( $eu_body['query'] ?? '' ), 'site:europa.eu' ) && false !== strpos( (string) ( $eu_body['query'] ?? '' ), '-site:philenews.com' ) && false !== strpos( (string) ( $tr_body['query'] ?? '' ), 'lang:tr' ) );
    $router_urls = array_column( (array) ( $router_res['sources'] ?? [] ), 'url' );
    s3_check( 'router merges Gemini and DeepSeek sources into one result', in_array( 'https://93.184.216.50/el', $router_urls, true ) && in_array( 'https://data.europa.eu/report', $router_urls, true ) && in_array( 'https://93.184.216.54/tr', $router_urls, true ) );
    $router_token_logs = PressHub_AI_Token_Logger::get_logs( [ 'action' => 'research_web_search', 'per_page' => 20 ] );
    $providers = array_values( array_unique( array_map( static function ( $r ) { return (string) ( $r['provider'] ?? '' ); }, (array) ( $router_token_logs['items'] ?? [] ) ) ) );
    sort( $providers );
    s3_check( 'routed searches cost both providers and log both token rows', in_array( 'deepseek', $providers, true ) && in_array( 'gemini', $providers, true ) && s3_logs_cost( $router_token_logs ) > 0.0 );
}

// B2. Only one backend configured: routing falls back cleanly to that backend.
s3_reset( [
    'presshub_ai_research_search_mode' => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_model' => 'gemini-3.6-flash',
    'presshub_ai_research_search_deepseek_provider' => '',
    'presshub_ai_research_search_routing' => 'tier_language',
] );
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    if ( false !== strpos( (string) ( $req[0] ?? '' ), 'generativelanguage.googleapis.com' ) ) {
        return s3_gemini_answer( 'Answer', [ [ 'uri' => 'https://93.184.216.51/en', 'title' => 'English source' ] ] );
    }
    return [ 'response' => [ 'code' => 400 ], 'body' => 'deepseek should not be called' ];
};
$one_backend = $W::search( [
    [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '' ],
    [ 'query' => 'english research', 'language' => 'en', 'reason' => '' ],
] );
$ds_requests = array_filter( (array) ( $GLOBALS['CAPTURED_REQUESTS'] ?? [] ), static function ( $r ) { return false !== strpos( (string) ( $r[0] ?? '' ), 'api.deepseek.com' ); } );
s3_check( 'router with only Gemini configured uses Gemini for every query and never calls DeepSeek', is_array( $one_backend ) && empty( $ds_requests ) && 2 === count( array_filter( (array) ( $GLOBALS['CAPTURED_REQUESTS'] ?? [] ), static function ( $r ) { return false !== strpos( (string) ( $r[0] ?? '' ), 'generativelanguage' ); } ) ) );

// B3. A configured backend that fails returns a loud WP_Error, never a silent switch.
s3_reset( [
    'presshub_ai_research_search_mode' => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_model' => 'gemini-3.6-flash',
    'presshub_ai_research_search_deepseek_provider' => 'deepseek-main',
    'presshub_ai_research_search_deepseek_model' => 'deepseek-chat',
    'presshub_ai_research_search_routing' => 'tier_language',
] );
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    if ( false !== strpos( (string) ( $req[0] ?? '' ), 'generativelanguage.googleapis.com' ) ) {
        return s3_gemini_answer( 'Answer', [ [ 'uri' => 'https://93.184.216.50/el', 'title' => 'Ελληνική πηγή' ] ] );
    }
    return [ 'response' => [ 'code' => 503 ], 'body' => '{"error":{"message":"overloaded"}}' ];
};
$failed_router = $W::search( [
    [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '' ],
    [ 'query' => 'english research', 'language' => 'en', 'reason' => '' ],
] );
s3_check( 'configured DeepSeek backend failure returns a loud WP_Error without a silent Gemini-only result', is_wp_error( $failed_router ) );

// B3b. A configured but invalid secondary backend fails loudly before any search call.
$bad_providers = s3_providers();
$bad_providers[1]['api_key'] = '';
s3_reset( [
    'presshub_ai_configured_providers' => $bad_providers,
    'presshub_ai_research_search_mode' => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_model' => 'gemini-3.6-flash',
    'presshub_ai_research_search_deepseek_provider' => 'deepseek-main',
    'presshub_ai_research_search_deepseek_model' => 'deepseek-chat',
    'presshub_ai_research_search_routing' => 'tier_language',
] );
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    return s3_gemini_answer( 'Answer', [ [ 'uri' => 'https://93.184.216.50/el', 'title' => 'Ελληνική πηγή' ] ] );
};
$bad_secondary = $W::search( [ [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '' ] ] );
s3_check( 'a configured but invalid DeepSeek router backend fails loudly without calling any provider', is_wp_error( $bad_secondary ) && 'missing_search_api_key' === $bad_secondary->get_error_code() && empty( $GLOBALS['CAPTURED_REQUESTS'] ) );

// B3c. Router outlet dedup across both search services (#572): one source per
// registrable outlet family; every dropped duplicate is recorded as outlet_duplicate.
s3_reset( [
    'presshub_ai_research_search_mode' => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_model' => 'gemini-3.6-flash',
    'presshub_ai_research_search_deepseek_provider' => 'deepseek-main',
    'presshub_ai_research_search_deepseek_model' => 'deepseek-chat',
    'presshub_ai_research_search_routing' => 'tier_language',
    'presshub_ai_research_search_languages' => [ 'el', 'en' ],
    'presshub_ai_research_deepseek_fetch_top' => '0',
] );
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    [ $url, $args ] = $req;
    $body = json_decode( (string) ( $args['body'] ?? '' ), true );
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
        return s3_gemini_answer( 'Απάντηση', [
            [ 'uri' => 'https://en.news.com.cy/gemini-story', 'title' => 'Daily EN' ],
            [ 'uri' => 'https://www.worldwire.org/unique-gemini', 'title' => 'World unique' ],
        ] );
    }
    if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
            [ 'title' => 'Daily Greek', 'url' => 'https://www.news.com.cy/deepseek-story', 'snippet' => 'S', 'score' => 3.4 ],
            [ 'title' => 'Other outlet', 'url' => 'https://other.example/deepseek-unique', 'snippet' => 'S', 'score' => 3.0 ],
        ] ] ) ];
    }
    if ( 'https://api.deepseek.com/v1/tools/fetch' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'content' => 'Fetched text' ] ) ];
    }
    return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
};
$outlet_res = $W::search( [
    [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '', 'localization' => 'el-CY' ],
    [ 'query' => 'english research', 'language' => 'en', 'reason' => '', 'localization' => 'en-GB' ],
] );
$outlet_urls = is_array( $outlet_res ) ? array_column( (array) ( $outlet_res['sources'] ?? [] ), 'url' ) : [];
$outlet_family_urls = array_values( array_filter( $outlet_urls, static function ( $u ) { return false !== strpos( (string) $u, 'news.com.cy' ); } ) );
$outlet_drops = is_array( $outlet_res ) ? array_values( array_filter( (array) ( $outlet_res['dropped'] ?? [] ), static function ( $d ) { return 'outlet_duplicate' === ( $d['reason'] ?? '' ); } ) ) : [];
s3_check( 'router deduplicates results from both services by registrable outlet family', is_array( $outlet_res ) && 1 === count( $outlet_family_urls ) && in_array( 'https://www.worldwire.org/unique-gemini', $outlet_urls, true ) && in_array( 'https://other.example/deepseek-unique', $outlet_urls, true ) );
s3_check( 'each dropped router outlet duplicate is recorded with reason outlet_duplicate and its address', 1 === count( $outlet_drops ) && in_array( (string) ( $outlet_drops[0]['url'] ?? '' ), [ 'https://en.news.com.cy/gemini-story', 'https://www.news.com.cy/deepseek-story' ], true ) && ! in_array( (string) ( $outlet_drops[0]['url'] ?? '' ), $outlet_urls, true ) );

// B4. Operator retry: a query with site:/-site:/lang: operators that returns 0 results is retried once without them.
s3_reset();
$operator_bodies = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( &$operator_bodies ) {
    [ $url, $args ] = $req;
    if ( 'https://api.deepseek.com/v1/tools/search' !== $url ) {
        return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
    }
    $body = json_decode( (string) ( $args['body'] ?? '' ), true );
    $operator_bodies[] = $body;
    $q = (string) ( $body['query'] ?? '' );
    if ( false !== strpos( $q, 'site:' ) || false !== strpos( $q, 'lang:' ) ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [] ] ) ];
    }
    return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [ [ 'title' => 'Official report', 'url' => 'https://data.gov.cy/report', 'snippet' => 'Official', 'score' => 3.0 ] ] ] ) ];
};
$op_retry = $W::search( [ [ 'query' => 'site:gov.cy lang:en energy report', 'language' => 'en', 'reason' => '' ] ] );
$op_urls = is_array( $op_retry ) ? array_column( (array) ( $op_retry['sources'] ?? [] ), 'url' ) : [];
s3_check( 'operator query with 0 results is retried once without site:/lang: operators and returns the retry sources', 2 === count( $operator_bodies ) && 'site:gov.cy lang:en energy report' === ( $operator_bodies[0]['query'] ?? '' ) && 'energy report' === ( $operator_bodies[1]['query'] ?? '' ) && 'en-GB' === ( $operator_bodies[0]['localization'] ?? '' ) && 'en-GB' === ( $operator_bodies[1]['localization'] ?? '' ) && in_array( 'https://data.gov.cy/report', $op_urls, true ) );
$operator_bodies = [];
$op_ok = $W::search( [ [ 'query' => 'energy report', 'language' => 'en', 'reason' => '' ] ] );
s3_check( '0 results without operators is not retried', is_array( $op_ok ) && 1 === count( $operator_bodies ) );

// B5. Per-language fetch_top quota and outlet-family dedup for DeepSeek Fetch.
s3_reset( [ 'presshub_ai_research_deepseek_fetch_top' => '1' ] );
$ds_fetches = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( &$ds_fetches ) {
    [ $url, $args ] = $req;
    $body = json_decode( (string) ( $args['body'] ?? '' ), true );
    if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
        $q = (string) ( $body['query'] ?? '' );
        if ( false !== strpos( $q, 'ελληνική' ) ) {
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
                [ 'title' => 'News A', 'url' => 'https://www.news.com.cy/a', 'snippet' => 'A', 'score' => 3.5 ],
                [ 'title' => 'Other B', 'url' => 'https://www.other.com.cy/b', 'snippet' => 'B', 'score' => 3.4 ],
            ] ] ) ];
        }
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
            [ 'title' => 'News EN', 'url' => 'https://en.news.com.cy/c', 'snippet' => 'C', 'score' => 3.3 ],
            [ 'title' => 'World D', 'url' => 'https://www.worldwire.org/d', 'snippet' => 'D', 'score' => 3.2 ],
        ] ] ) ];
    }
    if ( 'https://api.deepseek.com/v1/tools/fetch' === $url ) {
        $ds_fetches[] = (string) ( $body['url'] ?? '' );
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'url' => (string) ( $body['url'] ?? '' ), 'content' => 'Fetched page text' ] ) ];
    }
    return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
};
$ds_quota = $W::search( [
    [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '', 'localization' => 'el-CY' ],
    [ 'query' => 'english research', 'language' => 'en', 'reason' => '', 'localization' => 'en-GB' ],
] );
s3_check( 'DeepSeek Fetch keeps a per-language fetch_top quota and deduplicates outlet families', is_array( $ds_quota ) && [ 'https://www.news.com.cy/a', 'https://www.worldwire.org/d' ] === $ds_fetches && 4 === count( (array) ( $ds_quota['sources'] ?? [] ) ) );

// =========================================================================
// C. PDF extraction by the AI models row.
// =========================================================================
// C1. PDF is accepted and sent to the configured PDF model; call is recorded and priced.
s3_reset();
$pdf_bytes = s3_pdf( 1, 'Report body bytes' );
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) use ( $pdf_bytes ) {
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $pdf_bytes ];
};
$pdf_captured = [];
$GLOBALS['CAPTURE_FILTER'] = s3_pdf_gemini_filter( 'Extracted official report text about the energy budget.', $pdf_captured );
$pdf_page = $F::fetch( 'https://data.gov.cy/report.pdf' );
s3_check( 'safe fetch accepts a PDF and returns the model-extracted text', is_array( $pdf_page ) && 'application/pdf' === ( $pdf_page['content_type'] ?? '' ) && false !== strpos( (string) ( $pdf_page['text'] ?? '' ), 'Extracted official report text' ) );
s3_check( 'PDF extraction sends the PDF inline to the PDF model with a prompt asset', 1 === count( $pdf_captured ) && 'application/pdf' === ( $pdf_captured[0]['contents'][0]['parts'][0]['inlineData']['mimeType'] ?? '' ) && base64_encode( $pdf_bytes ) === ( $pdf_captured[0]['contents'][0]['parts'][0]['inlineData']['data'] ?? '' ) && false !== stripos( (string) ( $pdf_captured[0]['systemInstruction']['parts'][0]['text'] ?? '' ), 'extract' ) );
$pdf_records = array_values( array_filter( s3_record_rows(), static function ( $r ) { return 'research_pdf_extract' === ( $r['kind'] ?? '' ); } ) );
$pdf_tokens  = PressHub_AI_Token_Logger::get_logs( [ 'action' => 'research_pdf_extract', 'per_page' => 10 ] );
s3_check( 'PDF extraction call writes one generation record and one priced token row', 1 === count( $pdf_records ) && 1 === count( (array) ( $pdf_tokens['items'] ?? [] ) ) && s3_logs_cost( $pdf_tokens ) > 0.0 && 'gemini-3.6-flash' === (string) ( $pdf_tokens['items'][0]['model'] ?? '' ) );
$known_pdf_labels = PressHub_AI_Token_Logger::known_actions();
s3_check( 'PDF extraction generation kind and action have readable labels in generation records and usage logs', in_array( 'research_pdf_extract', PressHub_AI_Generation_Recorder::KINDS, true ) && 'Research PDF extraction' === PressHub_AI_Generation_Inspector::kind_label( 'research_pdf_extract' ) && isset( $known_pdf_labels['research_pdf_extract'] ) && 'Research PDF extraction' === $known_pdf_labels['research_pdf_extract'] && 'Research PDF extraction' === PressHub_AI_Token_Logger::action_label( 'research_pdf_extract' ) );

// C2. PDF over the byte and page limits is dropped and recorded (never silent).
s3_reset( [ 'presshub_ai_research_pdf_max_bytes' => 65536 ] );
$big_pdf = s3_pdf( 1, str_repeat( 'x', 70000 ) );
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) use ( $big_pdf ) {
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $big_pdf ];
};
$GLOBALS['CAPTURE_FILTER'] = s3_pdf_gemini_filter( 'should not run', $pdf_captured );
$pdf_captured = [];
$too_big = $F::fetch( 'https://data.gov.cy/big.pdf' );
s3_check( 'a PDF over the max byte setting fails before any model call', is_wp_error( $too_big ) && 'pdf_too_large' === $too_big->get_error_code() && empty( $pdf_captured ) );

s3_reset( [ 'presshub_ai_research_pdf_max_pages' => 2 ] );
$long_pdf = s3_pdf( 3, 'three pages' );
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) use ( $long_pdf ) {
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $long_pdf ];
};
$pdf_captured = [];
$too_many = $F::fetch( 'https://data.gov.cy/pages.pdf' );
s3_check( 'a PDF over the max page setting fails before any model call', is_wp_error( $too_many ) && 'pdf_too_many_pages' === $too_many->get_error_code() && empty( $pdf_captured ) );

// C3. Evidence pre-loop: PDF over limit is dropped with reason recorded; a good PDF is extracted and clipped through Knowledge_Cuts.
s3_reset( [ 'presshub_ai_research_pdf_max_bytes' => 65536 ] );
$GLOBALS['CAPTURE_FILTER'] = s3_deepseek_filter( [
    'ελληνική έρευνα' => [ [ 'title' => 'Big PDF', 'url' => 'https://data.gov.cy/big.pdf', 'snippet' => 'PDF', 'score' => 3.0 ] ],
] );
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) use ( $big_pdf ) {
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $big_pdf ];
};
$pack_big = $E::build( s3_topic(), [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
$big_drops = is_array( $pack_big ) ? array_values( array_filter( (array) ( $pack_big['dropped'] ?? [] ), static function ( $d ) { return 'https://data.gov.cy/big.pdf' === ( $d['url'] ?? '' ); } ) ) : [];
s3_check( 'evidence drops a PDF over the limit as no_page_text with the specific reason and logs it', is_array( $pack_big ) && 1 === count( $big_drops ) && 'no_page_text' === ( $big_drops[0]['reason'] ?? '' ) && 'pdf_too_large' === ( $big_drops[0]['detail'] ?? '' ) && (int) ( $pack_big['source_stats']['web']['reasons']['no_page_text'] ?? 0 ) >= 1 );

s3_reset();
$long_pdf_text = str_repeat( 'Official PDF sentence about energy policy and public finances. ', 160 );
$good_pdf = s3_pdf( 1, 'good report' );
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) use ( $good_pdf ) {
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $good_pdf ];
};
$pdf_captured = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( $long_pdf_text, &$pdf_captured ) {
    [ $url, $args ] = $req;
    $body = json_decode( (string) ( $args['body'] ?? '' ), true );
    if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [ [ 'title' => 'Official PDF', 'url' => 'https://data.gov.cy/report.pdf', 'snippet' => 'PDF', 'score' => 3.0 ] ] ] ) ];
    }
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
        $pdf_captured[] = $body;
        return s3_gemini_answer( $long_pdf_text );
    }
    return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
};
$pack_pdf = $E::build( s3_topic(), [ 'date' => '2026-12-20', 'wait_seconds' => 0, 'post_id' => 952, 'record_cost' => true ] );
$pdf_web_sources = is_array( $pack_pdf ) ? array_values( array_filter( (array) $pack_pdf['sources'], static function ( $s ) { return 'https://data.gov.cy/report.pdf' === ( $s['url'] ?? '' ); } ) ) : [];
$pdf_clipped_cuts = is_array( $pack_pdf ) ? array_values( array_filter( (array) ( $pack_pdf['cuts'] ?? [] ), static function ( $c ) { return 'clipped' === ( $c['reason'] ?? '' ) && false !== strpos( (string) ( $c['item'] ?? '' ), 'web source' ); } ) ) : [];
PressHub_AI_Knowledge_Cuts::start_call( 'research_article' );
$kc_material = PressHub_AI_Knowledge_Cuts::last_material();
$kc_pdf_clip = false;
foreach ( (array) $kc_material as $mat ) {
    if ( 'clipped' === ( $mat['reason'] ?? '' ) && false !== strpos( (string) ( $mat['item'] ?? '' ), 'web source' ) ) { $kc_pdf_clip = true; }
}
s3_check( 'evidence extracts a good PDF into a citable primary source and clips its text through Knowledge_Cuts', is_array( $pack_pdf ) && 1 === count( $pdf_web_sources ) && 'primary_official' === ( $pdf_web_sources[0]['source_tier'] ?? '' ) && 1 === count( $pdf_clipped_cuts ) && $kc_pdf_clip && 1 === count( $pdf_captured ) );
$pre_pdf_cost = is_array( $pack_pdf ) ? (float) ( $pack_pdf['search']['pdf_cost_usd'] ?? 0.0 ) : 0.0;
$pre_pdf_usage = $O::usage( 952, '2026-12-20', 1 );
s3_check( 'pre-loop PDF extraction cost is recorded toward the per-article and per-day ceilings', $pre_pdf_cost > 0.0 && (float) ( $pre_pdf_usage['cost_article_usd'] ?? 0.0 ) >= $pre_pdf_cost - 0.00001 && (float) ( $pre_pdf_usage['cost_day_usd'] ?? 0.0 ) >= $pre_pdf_cost - 0.00001 );

// =========================================================================
// D. Consent wall / paywall stub detector.
// =========================================================================
s3_reset();
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
    if ( false !== strpos( (string) $url, 'consent.example' ) ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><div>We value your privacy</div><p>We use cookies and similar technologies. Accept all cookies to continue.</p><button>Accept all cookies</button><a href="/privacy">Cookie policy</a></body></html>' ];
    }
    if ( false !== strpos( (string) $url, 'paywall.example' ) ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><h1>Article title</h1><p>Subscribe to continue reading. Already a subscriber? Log in to continue.</p></body></html>' ];
    }
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><h1>Normal article</h1><p>' . str_repeat( 'The government announced a new budget and the parliament debated it today. ', 60 ) . '</p><footer>Subscribe to our newsletter for updates.</footer></body></html>' ];
};
$consent_res = $F::fetch( 'https://consent.example/page' );
$paywall_res = $F::fetch( 'https://paywall.example/story' );
$normal_res  = $F::fetch( 'https://www.news.com.cy/article' );
s3_check( 'a consent wall page is refused with its own error and subtype', is_wp_error( $consent_res ) && 'consent_wall_or_paywall' === $consent_res->get_error_code() && 'consent_wall' === (string) ( $consent_res->get_error_data()['subtype'] ?? '' ) );
s3_check( 'a paywall stub is refused with its own error and subtype', is_wp_error( $paywall_res ) && 'consent_wall_or_paywall' === $paywall_res->get_error_code() && 'paywall_stub' === (string) ( $paywall_res->get_error_data()['subtype'] ?? '' ) );
s3_check( 'a real long article with a newsletter prompt is not treated as a paywall stub', is_array( $normal_res ) && false !== strpos( (string) ( $normal_res['text'] ?? '' ), 'parliament debated' ) );

s3_reset();
$GLOBALS['CAPTURE_FILTER'] = s3_deepseek_filter( [
    'ελληνική έρευνα' => [ [ 'title' => 'Consent page', 'url' => 'https://consent.example/page', 'snippet' => 'Page', 'score' => 3.0 ] ],
] );
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
    if ( false !== strpos( (string) $url, 'consent.example' ) ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><p>We use cookies. Accept all cookies to continue. Cookie policy.</p></body></html>' ];
    }
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/plain' ], 'body' => 'Other page text.' ];
};
$pack_consent = $E::build( s3_topic(), [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
$consent_drops = is_array( $pack_consent ) ? array_values( array_filter( (array) ( $pack_consent['dropped'] ?? [] ), static function ( $d ) { return 'https://consent.example/page' === ( $d['url'] ?? '' ); } ) ) : [];
$consent_kept = is_array( $pack_consent ) ? array_filter( (array) $pack_consent['sources'], static function ( $s ) { return 'https://consent.example/page' === ( $s['url'] ?? '' ); } ) : [ 1 ];
s3_check( 'a consent page source is dropped and recorded with the consent_or_paywall reason', is_array( $pack_consent ) && 1 === count( $consent_drops ) && 'consent_or_paywall' === ( $consent_drops[0]['reason'] ?? '' ) && empty( $consent_kept ) && (int) ( $pack_consent['source_stats']['web']['reasons']['consent_or_paywall'] ?? 0 ) >= 1 );

// =========================================================================
// E. Cost ceilings count routed searches and PDF extraction.
// =========================================================================
s3_reset( [
    'presshub_ai_research_search_mode' => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_model' => 'gemini-3.6-flash',
    'presshub_ai_research_search_deepseek_provider' => 'deepseek-main',
    'presshub_ai_research_search_deepseek_model' => 'deepseek-chat',
    'presshub_ai_research_search_routing' => 'tier_language',
    'presshub_ai_research_max_cost_per_article' => '0.01',
    'presshub_ai_research_max_cost_per_day' => '10.00',
] );
$GLOBALS['POSTS_STORE'][950] = [ 'ID' => 950, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$GLOBALS['POST_META_STORE'][950] = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    [ $url, $args ] = $req;
    $body = json_decode( (string) ( $args['body'] ?? '' ), true );
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
        return s3_gemini_answer( 'Απάντηση', [ [ 'uri' => 'https://93.184.216.50/el', 'title' => 'Ελληνική πηγή' ] ] );
    }
    if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [ [ 'title' => 'World report', 'url' => 'https://93.184.216.52/en', 'snippet' => 'World', 'score' => 3.0 ] ] ] ) ];
    }
    return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
};
$cost_step = 0;
$cost_run = $O::run( [
    'post_id' => 950, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Routed cost check', 'topic_key' => 'routed-cost',
], [ 'decide' => static function () use ( &$cost_step ) {
    $cost_step++;
    if ( 1 === $cost_step ) {
        return [ 'decision' => 'continue', 'reason' => 'search routed languages', 'assignment' => [ 'tool' => 'web_search', 'reason' => 'find sources', 'args' => [ 'queries' => [
            [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '', 'localization' => 'el-CY' ],
            [ 'query' => 'english research', 'language' => 'en', 'reason' => '', 'localization' => 'en-GB' ],
        ] ] ] ];
    }
    return [ 'decision' => 'ready', 'reason' => 'should stop at the cost ceiling' ];
} ] );
$routed_cost_requests = [];
foreach ( (array) ( $GLOBALS['CAPTURED_REQUESTS'] ?? [] ) as $r ) { $routed_cost_requests[] = (string) ( $r[0] ?? '' ); }
s3_check( 'orchestrator cost ceiling counts both the routed Gemini and DeepSeek search calls', is_array( $cost_run ) && 'needs_editors' === ( $cost_run['status'] ?? '' ) && 'max_cost_per_article' === ( $cost_run['reason_code'] ?? '' ) && 1 === $cost_step && (float) ( $cost_run['usage']['cost_article_usd'] ?? 0 ) > 0.01 && ! empty( array_filter( $routed_cost_requests, static function ( $u ) { return false !== strpos( $u, 'generativelanguage' ); } ) ) && ! empty( array_filter( $routed_cost_requests, static function ( $u ) { return false !== strpos( $u, 'api.deepseek.com' ); } ) ) );

s3_reset( [ 'presshub_ai_research_max_cost_per_article' => '0', 'presshub_ai_research_max_cost_per_day' => '0' ] );
$GLOBALS['POSTS_STORE'][951] = [ 'ID' => 951, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$GLOBALS['POST_META_STORE'][951] = [];
$pdf_tool_bytes = s3_pdf( 1, 'tool pdf' );
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) use ( $pdf_tool_bytes ) {
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $pdf_tool_bytes ];
};
$pdf_captured = [];
$GLOBALS['CAPTURE_FILTER'] = s3_pdf_gemini_filter( 'Extracted PDF tool text about the budget.', $pdf_captured );
$pdf_step = 0;
$pdf_run = $O::run( [
    'post_id' => 951, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'PDF cost check', 'topic_key' => 'pdf-cost',
], [ 'decide' => static function () use ( &$pdf_step ) {
    $pdf_step++;
    if ( 1 === $pdf_step ) {
        return [ 'decision' => 'continue', 'reason' => 'fetch the official PDF', 'assignment' => [ 'tool' => 'fetch_source', 'reason' => 'read official PDF', 'args' => [ 'url' => 'https://data.gov.cy/report.pdf' ] ] ];
    }
    return [ 'decision' => 'ready', 'reason' => 'enough' ];
} ] );
s3_check( 'orchestrator counts the PDF extraction call toward the per-article and per-day cost ceilings', is_array( $pdf_run ) && (float) ( $pdf_run['usage']['cost_article_usd'] ?? 0 ) > 0.0 && (float) ( $pdf_run['usage']['cost_day_usd'] ?? 0 ) > 0.0 && 1 === count( $pdf_captured ) );

// C4. Default PDF extraction caps maxOutputTokens and timeout when unset/0, and honors explicit overrides.
s3_reset( [ 'presshub_ai_research_pdf_max_tokens' => 0, 'presshub_ai_research_pdf_timeout' => '' ] );
$cap_pdf_bytes = s3_pdf( 1, 'cap check' );
$GLOBALS['GET_RESPONSE_FILTER'] = static function () use ( $cap_pdf_bytes ) {
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $cap_pdf_bytes ];
};
$cap_captured = [];
$cap_timeouts = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( &$cap_captured, &$cap_timeouts ) {
    [ $url, $args ] = $req;
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
        $cap_captured[] = json_decode( (string) ( $args['body'] ?? '' ), true );
        $cap_timeouts[] = (int) ( $args['timeout'] ?? 0 );
        return s3_gemini_answer( 'Extracted within cap.' );
    }
    return [ 'response' => [ 'code' => 500 ], 'body' => 'unexpected' ];
};
$cap_res = $F::fetch( 'https://data.gov.cy/cap.pdf' );
s3_check(
    'PDF extraction caps maxOutputTokens and timeout to defaults when module overrides are unset/0',
    is_array( $cap_res )
    && $F::PDF_DEFAULT_MAX_TOKENS === (int) ( $cap_captured[0]['generationConfig']['maxOutputTokens'] ?? 0 )
    && 8192 === $F::PDF_DEFAULT_MAX_TOKENS
    && $F::PDF_DEFAULT_TIMEOUT === (int) ( $cap_timeouts[0] ?? 0 )
    && 45 === $F::PDF_DEFAULT_TIMEOUT
);

s3_reset( [ 'presshub_ai_research_pdf_max_tokens' => 9000, 'presshub_ai_research_pdf_timeout' => 75 ] );
$GLOBALS['GET_RESPONSE_FILTER'] = static function () use ( $cap_pdf_bytes ) {
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $cap_pdf_bytes ];
};
$cap_captured = [];
$cap_timeouts = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) use ( &$cap_captured, &$cap_timeouts ) {
    [ $url, $args ] = $req;
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
        $cap_captured[] = json_decode( (string) ( $args['body'] ?? '' ), true );
        $cap_timeouts[] = (int) ( $args['timeout'] ?? 0 );
        return s3_gemini_answer( 'Extracted within cap.' );
    }
    return [ 'response' => [ 'code' => 500 ], 'body' => 'unexpected' ];
};
$override_res = $F::fetch( 'https://data.gov.cy/override.pdf' );
s3_check(
    'PDF extraction honors explicit non-zero max_tokens and timeout options',
    is_array( $override_res )
    && 9000 === (int) ( $cap_captured[0]['generationConfig']['maxOutputTokens'] ?? 0 )
    && 75 === (int) ( $cap_timeouts[0] ?? 0 )
);

// C5. Truncated PDF extraction keeps non-empty verbatim prefix; non-PDF calls still return output_truncated.
s3_reset( [ 'presshub_ai_research_pdf_max_tokens' => 0 ] );
$GLOBALS['GET_RESPONSE_FILTER'] = static function () use ( $cap_pdf_bytes ) {
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $cap_pdf_bytes ];
};
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    [ $url ] = $req;
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
        return [
            'response' => [ 'code' => 200 ],
            'body'     => wp_json_encode( [
                'candidates'    => [ [
                    'finishReason' => 'MAX_TOKENS',
                    'content'      => [ 'parts' => [
                        [ 'thought' => true, 'text' => 'internal thought' ],
                        [ 'text' => 'Verbatim extracted PDF prefix before cap.' ],
                    ] ],
                ] ],
                'usageMetadata' => [ 'promptTokenCount' => 300, 'candidatesTokenCount' => 4096 ],
            ] ),
        ];
    }
    return [ 'response' => [ 'code' => 500 ], 'body' => 'unexpected' ];
};
$trunc_pdf = $F::fetch( 'https://data.gov.cy/long.pdf' );
$trunc_tok = PressHub_AI_Token_Logger::get_logs( [ 'action' => 'research_pdf_extract', 'per_page' => 5 ] );
s3_check(
    'PDF extraction keeps non-empty non-thought prefix when finishReason is MAX_TOKENS',
    is_array( $trunc_pdf )
    && 'Verbatim extracted PDF prefix before cap.' === (string) ( $trunc_pdf['text'] ?? '' )
    && ! empty( $trunc_pdf['truncated'] )
    && 'success' === (string) ( $trunc_tok['items'][0]['status'] ?? '' )
);
$normal_client = new PressHub_AI_API_Client( 'research_pdf' );
$normal_trunc  = $normal_client->call_provider( 'System', 'User', false, [], 0.0, [ 'action' => 'custom_test' ] );
s3_check(
    'non-PDF call without allow_truncated_text still fails with output_truncated on MAX_TOKENS',
    is_wp_error( $normal_trunc ) && 'output_truncated' === $normal_trunc->get_error_code()
);

// C6. Thinking-only MAX_TOKENS response never returns internal thought text as PDF content.
s3_reset( [ 'presshub_ai_research_pdf_max_tokens' => 0 ] );
$GLOBALS['GET_RESPONSE_FILTER'] = static function () use ( $cap_pdf_bytes ) {
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'application/pdf' ], 'body' => $cap_pdf_bytes ];
};
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    [ $url ] = $req;
    if ( false !== strpos( (string) $url, 'generativelanguage.googleapis.com' ) ) {
        return [
            'response' => [ 'code' => 200 ],
            'body'     => wp_json_encode( [
                'candidates'    => [ [
                    'finishReason' => 'MAX_TOKENS',
                    'content'      => [ 'parts' => [
                        [ 'thought' => true, 'text' => 'internal reasoning only' ],
                    ] ],
                ] ],
                'usageMetadata' => [ 'promptTokenCount' => 300, 'candidatesTokenCount' => 8192 ],
            ] ),
        ];
    }
    return [ 'response' => [ 'code' => 500 ], 'body' => 'unexpected' ];
};
$thought_only = $F::fetch( 'https://data.gov.cy/thoughts.pdf' );
s3_check(
    'thinking-only MAX_TOKENS PDF response fails with pdf_extraction_failed and never leaks thought text',
    is_wp_error( $thought_only ) && 'pdf_extraction_failed' === $thought_only->get_error_code()
);

// C7. Setup Check warns when PDF reader uses a provider that cannot read inline PDFs.
s3_reset( [ 'presshub_ai_research_articles_enabled' => 1, 'presshub_ai_research_pdf_provider' => 'deepseek-main' ] );
$pdf_bad_prob  = $F::pdf_setup_problem();
$setup_probs   = class_exists( 'PressHub_Setup_Check' ) ? PressHub_Setup_Check::problems() : [];
$setup_texts   = array_column( $setup_probs, 'text' );
s3_check(
    'Setup Check warns when PDF reader provider cannot read inline PDFs',
    '' !== $pdf_bad_prob && false !== stripos( $pdf_bad_prob, 'deepseek' ) && in_array( $pdf_bad_prob, $setup_texts, true )
);
s3_reset( [ 'presshub_ai_research_articles_enabled' => 1, 'presshub_ai_research_pdf_provider' => 'gemini-main' ] );
s3_check(
    'pdf_setup_problem is empty when PDF reader uses a Gemini provider',
    '' === $F::pdf_setup_problem()
);

// =========================================================================
// F. Docs / Help updates.
// =========================================================================
$help = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-help-admin.php' );
s3_check( 'Help explains the academic pre-loop, DeepSeek routing, PDF reading and consent/paywall detection', false !== stripos( $help, 'academic pre-loop' ) && false !== stripos( $help, 'router' ) && false !== stripos( $help, 'PDF' ) && false !== stripos( $help, 'consent' ) && false !== stripos( $help, 'paywall' ) );
$docs = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/research-orchestrator.md' );
s3_check( 'research orchestrator docs record slice 3 behaviour and the new settings', false !== stripos( $docs, 'slice 3' ) && false !== stripos( $docs, 'academic pre-loop' ) && false !== stripos( $docs, 'tier_language' ) && false !== stripos( $docs, 'pdf_max_bytes' ) && false !== stripos( $docs, 'consent' ) );

if ( class_exists( $F ) ) {
    $F::set_resolver( null );
}
echo "ResearchSourcingSlice3Test: {$checks} checks, {$failures} failed.\n";
if ( 0 === $failures ) {
    echo "OK\n";
}
exit( $failures > 0 ? 1 : 0 );
