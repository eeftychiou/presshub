<?php
/**
 * #559 (#554 slice 2): registrable-domain normalisation, daily_news_outlet
 * tier deprioritisation, per-language/localized search calls with cost ceilings,
 * tighter internal relevance filtering and per-type caps with a cut metric,
 * and the one-line Source Mix in QA review and approval emails.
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
function s2_check( string $label, bool $ok ): void {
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

function s2_providers(): array {
    return [
        [ 'id' => 'gemini-main', 'type' => 'gemini', 'name' => 'Gemini', 'enabled' => true, 'api_key' => 'test-gemini-key-slice2', 'default_model' => 'gemini-3.6-flash', 'available_models' => [ 'gemini-3.6-flash', 'gemini-2.5-pro' ] ],
        [ 'id' => 'deepseek-main', 'type' => 'deepseek', 'name' => 'DeepSeek', 'enabled' => true, 'api_key' => 'test-ds-key-slice2', 'default_model' => 'deepseek-chat', 'available_models' => [ 'deepseek-chat', 'deepseek-flash' ] ],
    ];
}

function s2_reset( array $over = [] ): void {
    global $wpdb, $O;
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_configured_providers' => s2_providers(),
        'presshub_ai_research_search_mode' => 'deepseek_search_api',
        'presshub_ai_research_search_provider' => 'deepseek-main',
        'presshub_ai_research_search_model' => 'deepseek-chat',
        'presshub_ai_research_search_languages' => [ 'el', 'en' ],
        'presshub_ai_research_extra_search_languages' => 0,
        'presshub_ai_research_max_queries_per_topic' => 3,
        'presshub_ai_research_max_sources_per_topic' => 6,
        'presshub_ai_research_max_sources_per_website' => 2,
        'presshub_ai_research_deepseek_fetch_top' => 0,
        'presshub_ai_research_min_source_languages' => 1,
        'presshub_ai_research_articles_enabled' => 1,
        'presshub_ai_research_orchestrator_provider' => 'gemini-main',
        'presshub_ai_research_orchestrator_model' => 'gemini-3.6-flash',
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
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><p>Page text for ' . (string) $url . ' about the story.</p></body></html>' ];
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

function s2_deepseek_filter( array $by_query ): callable {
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

function s2_gemini_response( array $chunks, string $answer, array $queries ): array {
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

// =========================================================================
// A. Registrable domains, daily_news_outlet tier ranking and website guidance.
// =========================================================================
s2_check( 'site_key normalises sibling subdomains to one registrable domain', method_exists( $W, 'site_key' ) && 'news.com.cy' === $W::site_key( 'https://www.news.com.cy/a' ) && 'news.com.cy' === $W::site_key( 'https://en.news.com.cy/b' ) && 'kathimerini.com.cy' === $W::site_key( 'https://knews.kathimerini.com.cy/x' ) && $W::site_key( 'https://knews.kathimerini.com.cy/x' ) === $W::site_key( 'https://www.kathimerini.com.cy/y' ) );
s2_check( 'site_key handles .com.tr and .co.uk two-level suffixes', 'hurriyet.com.tr' === $W::site_key( 'https://www.hurriyet.com.tr/a' ) && 'hurriyet.com.tr' === $W::site_key( 'https://sub.hurriyet.com.tr/b' ) && 'example.co.uk' === $W::site_key( 'https://news.example.co.uk/a' ) && 'example.co.uk' === $W::site_key( 'https://www.example.co.uk/b' ) );
s2_check( 'site_key keeps the bare host for www/bare and plain .com domains', 'gr-site.test' === $W::site_key( 'https://www.gr-site.test/a' ) && 'gr-site.test' === $W::site_key( 'https://gr-site.test/b' ) && 'example.org' === $W::site_key( 'https://example.org/x' ) );

$fetch = 'PressHub_AI_Research_Web_Fetch';
$fetch::set_resolver( static function ( $host ) {
    return in_array( $host, [ 'data.gov.cy', 'www.worldwire.org', 'worldwire.org', 'www.news.com.cy', 'en.news.com.cy', 'www.other.com.cy', 'example.test', 'www.example.test' ], true ) ? [ '93.184.216.34' ] : [];
} );

s2_reset( [
    'presshub_ai_briefing_sources' => [
        [ 'id' => 'src_news', 'name' => 'News', 'url' => 'https://www.news.com.cy', 'type' => 'text_news', 'enabled' => true ],
        [ 'id' => 'src_other', 'name' => 'Other', 'url' => 'https://www.other.com.cy', 'type' => 'rss_feed', 'enabled' => true ],
    ],
] );
s2_check( 'configured harvester feed domains tag sibling subdomains as daily_news_outlet', method_exists( $E, 'source_tier' ) && 'daily_news_outlet' === $E::source_tier( [ 'source_type' => 'web_search', 'url' => 'https://en.news.com.cy/b', 'language' => 'en' ] ) && 'daily_news_outlet' === $E::source_tier( [ 'source_type' => 'web_search', 'url' => 'https://www.other.com.cy/x' ] ) && 'primary_official' === $E::source_tier( [ 'source_type' => 'web_search', 'url' => 'https://data.gov.cy/report' ] ) && 'international_media' === $E::source_tier( [ 'source_type' => 'web_search', 'url' => 'https://www.worldwire.org/story' ] ) );

$GLOBALS['CAPTURE_FILTER'] = s2_deepseek_filter( [
    'ελληνική έρευνα' => [
        [ 'title' => 'Ημερήσια εφημερίδα Α', 'url' => 'https://www.news.com.cy/a', 'snippet' => 'Ελληνικό', 'score' => 3.5 ],
        [ 'title' => 'English edition B', 'url' => 'https://en.news.com.cy/b', 'snippet' => 'English', 'score' => 3.4 ],
        [ 'title' => 'Official data', 'url' => 'https://data.gov.cy/report', 'snippet' => 'Official', 'score' => 3.2 ],
    ],
    'english research' => [
        [ 'title' => 'World report', 'url' => 'https://www.worldwire.org/story', 'snippet' => 'World', 'score' => 3.3 ],
        [ 'title' => 'English edition C', 'url' => 'https://www.news.com.cy/en-item', 'snippet' => 'English', 'score' => 3.1 ],
        [ 'title' => 'Other local', 'url' => 'https://www.other.com.cy/x', 'snippet' => 'Local', 'score' => 3.0 ],
    ],
] );
$topic_rank = [
    'slug' => 'rank', 'story_key' => 'rank', 'title' => 'Οδικά έργα', 'angle' => 'Ασφαλτόστρωση',
    'key_names' => [ 'el' => [ 'Οδικά έργα' ], 'en' => [ 'Road works' ], 'tr' => [ 'Yol çalışmaları' ] ],
    'key_questions' => [ 'Τι αλλάζει;' ],
    'web_queries' => [
        [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '', 'localization' => 'el-CY' ],
        [ 'query' => 'english research', 'language' => 'en', 'reason' => '' ],
    ],
    'hindsight_queries' => [], 'matched_dossier_keys' => [], 'matched_entities' => [], 'whats_new' => '',
];
$pack_rank = $E::build( $topic_rank, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
s2_check( 'ranking evidence build succeeds', is_array( $pack_rank ) );
if ( is_array( $pack_rank ) ) {
    $web_rank = array_values( array_filter( (array) $pack_rank['sources'], static function ( $s ) { return 'web' === ( $s['kind'] ?? '' ); } ) );
    $urls = array_column( $web_rank, 'url' );
    $pos = array_flip( $urls );
    $official_pos = $pos['https://data.gov.cy/report'] ?? -1;
    $world_pos = $pos['https://www.worldwire.org/story'] ?? -1;
    $daily_pos = [];
    foreach ( [ 'https://www.news.com.cy/a', 'https://en.news.com.cy/b', 'https://www.news.com.cy/en-item', 'https://www.other.com.cy/x' ] as $u ) {
        $daily_pos[] = $pos[ $u ] ?? -1;
    }
    s2_check( 'non-daily tiers rank ahead of daily_news_outlet candidates and all safe candidates stay (no hard drop)', -1 !== $official_pos && -1 !== $world_pos && 6 === count( $web_rank ) && $official_pos < min( $daily_pos ) && $world_pos < min( $daily_pos ) );
    $tiers_in_pack = [];
    foreach ( $web_rank as $s ) {
        $tiers_in_pack[ $s['url'] ] = $s['source_tier'] ?? ( method_exists( $E, 'source_tier' ) ? $E::source_tier( $s ) : '' );
    }
    s2_check( 'daily feeds and sibling subdomains carry the daily_news_outlet tier in the pack', 'daily_news_outlet' === ( $tiers_in_pack['https://www.news.com.cy/a'] ?? '' ) && 'daily_news_outlet' === ( $tiers_in_pack['https://en.news.com.cy/b'] ?? '' ) && 'daily_news_outlet' === ( $tiers_in_pack['https://www.other.com.cy/x'] ?? '' ) && 'primary_official' === ( $tiers_in_pack['https://data.gov.cy/report'] ?? '' ) && 'international_media' === ( $tiers_in_pack['https://www.worldwire.org/story'] ?? '' ) );
    $sites = (array) ( $pack_rank['search']['website_counts'] ?? [] );
    $lang_sites = (array) ( $pack_rank['search']['language_websites'] ?? [] );
    s2_check( 'website accounting counts sibling subdomains as one registrable website', 3 === (int) ( $sites['news.com.cy'] ?? -1 ) && 1 === (int) ( $sites['other.com.cy'] ?? -1 ) && 1 === (int) ( $sites['data.gov.cy'] ?? -1 ) && 1 === (int) ( $sites['worldwire.org'] ?? -1 ) );
    $lang_counts = (array) ( $pack_rank['search']['language_counts'] ?? [] );
    s2_check( 'language diversity counts distinct websites per language (two news.com.cy pages in en count once)', 2 === (int) ( $lang_sites['el'] ?? -1 ) && 3 === (int) ( $lang_sites['en'] ?? -1 ) && 2 === (int) ( $lang_counts['el'] ?? -1 ) && 3 === (int) ( $lang_counts['en'] ?? -1 ) );
    s2_check( 'website cap stays guidance: over-cap pages stay and the overage is recorded, not dropped', empty( array_filter( (array) ( $pack_rank['search']['dropped'] ?? [] ), static function ( $d ) { return 'website_cap' === ( $d['reason'] ?? '' ); } ) ) && isset( $pack_rank['search']['website_guidance']['news.com.cy'] ) && 3 === (int) ( $pack_rank['search']['website_guidance']['news.com.cy']['count'] ?? 0 ) && 2 === (int) ( $pack_rank['search']['website_guidance']['news.com.cy']['limit'] ?? 0 ) );
}

// =========================================================================
// B. Tighter relevance filtering, per-type caps and the cut metric.
// =========================================================================
s2_reset( [ 'presshub_ai_research_max_queries_per_topic' => 1 ] );
$GLOBALS['CAPTURE_FILTER'] = s2_deepseek_filter( [
    'ελληνική έρευνα' => [ [ 'title' => 'Web one', 'url' => 'https://93.184.216.60/web', 'snippet' => 'Web', 'score' => 3.0 ] ],
] );
$long_text = str_repeat( 'Εθνική Οδός και κυκλοφοριακές ρυθμίσεις στο κέντρο. ', 120 );
$docs = [];
for ( $i = 1; $i <= 6; $i++ ) {
    $docs[ 'doc' . $i ] = [ 'id' => 'doc' . $i, 'title' => 'Εθνική Οδός έγγραφο ' . $i, 'url' => 'https://93.184.216.60/doc' . $i . '.pdf', 'source_name' => 'Βουλή', 'ingested_ts' => 1000 - $i ];
}
$docs['docweak'] = [ 'id' => 'docweak', 'title' => 'Γενικά έγγραφα', 'url' => 'https://93.184.216.60/weak.pdf', 'source_name' => 'Βουλή', 'ingested_ts' => 2000 ];
$GLOBALS['OPTIONS_STORE']['presshub_ai_document_portal_docs'] = $docs;
$GLOBALS['OPTIONS_STORE']['presshub_ai_document_portal_body_doc1'] = $long_text;
$GLOBALS['OPTIONS_STORE']['presshub_ai_document_portal_body_doc2'] = 'Εθνική Οδός έργα και κυκλοφορία.';
$GLOBALS['OPTIONS_STORE']['presshub_ai_document_portal_body_doc3'] = 'Εθνική Οδός έργα και κυκλοφορία.';
$GLOBALS['OPTIONS_STORE']['presshub_ai_document_portal_body_doc4'] = 'Εθνική Οδός έργα και κυκλοφορία.';
$GLOBALS['OPTIONS_STORE']['presshub_ai_document_portal_body_doc5'] = 'Εθνική Οδός έργα και κυκλοφορία.';
$GLOBALS['OPTIONS_STORE']['presshub_ai_document_portal_body_doc6'] = 'Εθνική Οδός έργα και κυκλοφορία.';
$GLOBALS['OPTIONS_STORE']['presshub_ai_document_portal_body_docweak'] = 'Νέα έργα παντού.';

$social = [];
for ( $i = 1; $i <= 6; $i++ ) {
    $text = 1 === $i ? $long_text : 'Εθνική Οδός ανακοίνωση ' . $i . ' για τα έργα.';
    $social[ 'soc' . $i ] = [ 'id' => 'soc' . $i, 'platform' => 'x', 'handle' => 'user' . $i, 'url' => 'https://93.184.216.61/s' . $i, 'text' => $text, 'created_ts' => strtotime( '2026-12-20 10:00:00 UTC' ) + $i ];
}
$social['socweak'] = [ 'id' => 'socweak', 'platform' => 'x', 'handle' => 'weak', 'url' => 'https://93.184.216.61/weak', 'text' => 'Νέα έργα παντού.', 'created_ts' => strtotime( '2026-12-20 11:00:00 UTC' ) ];
$social['socnolink'] = [ 'id' => 'socnolink', 'platform' => 'x', 'handle' => 'nolink', 'url' => '', 'text' => 'Εθνική Οδός χωρίς σύνδεσμο.', 'created_ts' => strtotime( '2026-12-20 11:00:00 UTC' ) ];
$social['socunsafe'] = [ 'id' => 'socunsafe', 'platform' => 'x', 'handle' => 'unsafe', 'url' => 'http://127.0.0.1/post', 'text' => 'Εθνική Οδός μη ασφαλής σύνδεσμος.', 'created_ts' => strtotime( '2026-12-20 11:00:00 UTC' ) ];
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_posts'] = $social;

$trend = [];
for ( $i = 1; $i <= 6; $i++ ) {
    $trend[ 't' . $i ] = [ 'key' => 't' . $i, 'platform' => 'x', 'text' => 'Εθνική Οδός τάση ' . $i . ' στα έργα', 'url' => 'https://93.184.216.62/t' . $i, 'created_ts' => 3000 + $i ];
}
$trend['tweak'] = [ 'key' => 'tweak', 'platform' => 'x', 'text' => 'Νέα έργα παντού', 'url' => 'https://93.184.216.62/weak', 'created_ts' => 4000 ];
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_candidates'] = $trend;

$posts = [];
for ( $i = 1; $i <= 12; $i++ ) {
    $posts[] = (object) [ 'ID' => 940 + $i, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Εθνική Οδός ανάλυση ' . $i, 'post_content' => 'Παλαιότερη κάλυψη για την Εθνική Οδό.', 'post_date' => '2026-12-' . str_pad( (string) ( 10 + ( $i % 10 ) ), 2, '0', STR_PAD_LEFT ) . ' 09:00:00' ];
}
$posts[] = (object) [ 'ID' => 990, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Άσχετο θέμα', 'post_content' => 'Νέα έργα παντού.', 'post_date' => '2026-12-19 09:00:00' ];
$GLOBALS['GET_POSTS_RESULT'] = $posts;
$topic_caps = [
    'slug' => 'caps', 'story_key' => 'caps', 'title' => 'Οδικά έργα', 'angle' => 'Ασφαλτόστρωση στο κέντρο',
    'key_names' => [ 'el' => [ 'Εθνική Οδός' ], 'en' => [ 'National Road' ], 'tr' => [ 'Devlet Yolu' ] ],
    'key_questions' => [ 'Τι αλλάζει;' ],
    'web_queries' => [ [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '' ] ],
    'hindsight_queries' => [], 'matched_dossier_keys' => [], 'matched_entities' => [], 'whats_new' => '',
];
$s2_log_file = sys_get_temp_dir() . '/presshub-s2-' . uniqid() . '.log';
@unlink( $s2_log_file );
PressHub_AI_Logger::set_log_file_path( $s2_log_file );
$pack_caps = $E::build( $topic_caps, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
$s2_log_text = (string) @file_get_contents( $s2_log_file );
@unlink( $s2_log_file );
PressHub_AI_Logger::set_log_file_path( null );
s2_check( 'caps evidence build succeeds', is_array( $pack_caps ) );
s2_check( 'evidence build logs cut_metric, type guidance and source mix for diagnostics', false !== strpos( $s2_log_text, 'Research evidence pack built' ) && false !== strpos( $s2_log_text, '"cut_metric"' ) && false !== strpos( $s2_log_text, '"type_guidance"' ) && false !== strpos( $s2_log_text, '"source_mix_line"' ) );
if ( is_array( $pack_caps ) ) {
    $stats = (array) ( $pack_caps['source_stats'] ?? [] );
    s2_check( 'tighter relevance filtering drops one-term weak internal matches', (int) ( $stats['social']['reasons']['not_relevant'] ?? 0 ) >= 1 && (int) ( $stats['document']['reasons']['not_relevant'] ?? 0 ) >= 1 && (int) ( $stats['trending']['reasons']['not_relevant'] ?? 0 ) >= 1 );
    s2_check( 'per-type caps stay guidance: all relevant items stay visible (no hard max_items drops, #536 slice 3 intact)', 6 === (int) ( $stats['social']['kept'] ?? -1 ) && 6 === (int) ( $stats['document']['kept'] ?? -1 ) && 6 === (int) ( $stats['trending']['kept'] ?? -1 ) && 12 === (int) ( $stats['archive']['kept'] ?? -1 ) && ! isset( $stats['social']['reasons']['max_items'] ) && ! isset( $stats['document']['reasons']['max_items'] ) && ! isset( $stats['trending']['reasons']['max_items'] ) && ! isset( $stats['archive']['reasons']['max_items'] ) && empty( array_filter( (array) ( $pack_caps['dropped'] ?? [] ), static function ( $d ) { return 'max_items' === ( $d['reason'] ?? '' ); } ) ) );
    $soc_kept = [];
    foreach ( (array) $pack_caps['sources'] as $s ) {
        if ( 'social_post' === ( $s['source_type'] ?? '' ) ) { $soc_kept[] = $s['ref'] ?? ''; }
    }
    s2_check( 'most relevant strong social item stays visible after the cap', in_array( 'social:soc1', $soc_kept, true ) && ! in_array( 'social:socweak', $soc_kept, true ) );
    $cut_reasons = array_column( (array) ( $pack_caps['cuts'] ?? [] ), 'reason' );
    $type_guidance = (array) ( $pack_caps['search']['type_guidance'] ?? [] );
    s2_check( 'per-type cap overages are recorded as guidance and clipping is recorded as cuts (no hard cap drop)', in_array( 'clipped', $cut_reasons, true ) && ! empty( $type_guidance ) && 6 === (int) ( $type_guidance['social_post']['count'] ?? -1 ) && 5 === (int) ( $type_guidance['social_post']['limit'] ?? -1 ) && 6 === (int) ( $type_guidance['document']['count'] ?? -1 ) && 6 === (int) ( $type_guidance['trending']['count'] ?? -1 ) && 12 === (int) ( $type_guidance['archive']['count'] ?? -1 ) );
    $metric = (array) ( $pack_caps['cut_metric'] ?? [] );
    $by_type = (array) ( $metric['by_source_type'] ?? [] );
    s2_check( 'cut metric reports kept and dropped pre-loop sources by source_type and excludes clips', true === ( $metric['clips_excluded'] ?? false ) && 6 === (int) ( $by_type['social_post']['kept'] ?? -1 ) && 3 === (int) ( $by_type['social_post']['dropped'] ?? -1 ) && 6 === (int) ( $by_type['document']['kept'] ?? -1 ) && 1 === (int) ( $by_type['document']['dropped'] ?? -1 ) && 6 === (int) ( $by_type['trending']['kept'] ?? -1 ) && 1 === (int) ( $by_type['trending']['dropped'] ?? -1 ) && 12 === (int) ( $by_type['archive']['kept'] ?? -1 ) && 1 === (int) ( $by_type['archive']['dropped'] ?? -1 ) && (int) ( $metric['clip_count'] ?? 0 ) >= 2 );
}

// =========================================================================
// C. Per-language search calls, localization and cost ceilings.
// =========================================================================
$loc_q = $W::normalize_queries( [
    [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '', 'localization' => 'el-CY' ],
    [ 'query' => 'english research', 'language' => 'en', 'reason' => '' ],
    [ 'query' => 'русское исследование', 'language' => 'ru', 'reason' => '', 'localization' => 'ru-RU' ],
] );
s2_check( 'normalize_queries keeps a per-query localization field', 'el-CY' === ( $loc_q[0]['localization'] ?? '' ) && 'ru-RU' === ( $loc_q[2]['localization'] ?? '' ) );
$has_loc_helpers = method_exists( $W, 'default_localization_for_language' ) && method_exists( $W, 'sanitize_localization' );
s2_check( 'localization has sensible defaults per language and BCP-47 validation helper', $has_loc_helpers && 'el-CY' === $W::default_localization_for_language( 'el' ) && 'en-GB' === $W::default_localization_for_language( 'en' ) && 'tr-TR' === $W::default_localization_for_language( 'tr' ) && 'ru-RU' === $W::default_localization_for_language( 'ru' ) && 'ru-RU' === $W::sanitize_localization( 'ru-ru' ) && '' === $W::sanitize_localization( 'not a locale' ) );
$invalid_loc = $W::validate_query_entries( [ [ 'query' => 'english research', 'language' => 'en', 'reason' => '', 'localization' => 'not a locale' ] ] );
s2_check( 'validate_query_entries rejects an invalid localization', is_wp_error( $invalid_loc ) && 'research_invalid_localization' === $invalid_loc->get_error_code() );
$mismatch_loc = $W::validate_query_entries( [ [ 'query' => 'english research', 'language' => 'en', 'reason' => '', 'localization' => 'el-CY' ] ] );
s2_check( 'validate_query_entries rejects a localization whose language does not match the query', is_wp_error( $mismatch_loc ) && 'research_invalid_localization' === $mismatch_loc->get_error_code() );

$prompt_sys = (string) file_get_contents( dirname( __DIR__ ) . '/assets/prompts/research/search_system.txt' );
s2_check( 'search_system.txt asks for primary documents, official data, international and specialist reporting', false !== stripos( $prompt_sys, 'primary' ) && false !== stripos( $prompt_sys, 'official' ) && false !== stripos( $prompt_sys, 'international' ) && false !== stripos( $prompt_sys, 'specialist' ) && false !== stripos( $prompt_sys, 'localization' ) );
$orch_prompt = $O::system_prompt();
s2_check( 'orchestrator prompt explains dynamic language + localization selection and per-language search calls', false !== stripos( $orch_prompt, 'localization' ) && false !== strpos( $orch_prompt, 'ru-RU' ) && false !== strpos( $orch_prompt, 'el-CY' ) && false !== stripos( $orch_prompt, 'per-language' ) );
$topic_prompt = (string) file_get_contents( dirname( __DIR__ ) . '/assets/prompts/research/topic_selector.txt' );
s2_check( 'topic_selector prompt supports optional per-query localization', false !== strpos( $topic_prompt, 'localization' ) && false !== strpos( $topic_prompt, 'BCP-47' ) );

// C1. Gemini: one grounding call per language with its own language/localization context.
s2_reset( [
    'presshub_ai_research_search_mode' => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_model' => 'gemini-3.6-flash',
    'presshub_ai_research_search_languages' => [ 'el', 'en', 'ru' ],
    'presshub_ai_research_extra_search_languages' => 1,
] );
$gem_bodies = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $req ) use ( &$gem_bodies ) {
    [ $url, $args ] = $req;
    $gem_bodies[] = json_decode( (string) ( $args['body'] ?? '' ), true );
    $user = (string) ( $gem_bodies[ count( $gem_bodies ) - 1 ]['contents'][0]['parts'][0]['text'] ?? '' );
    if ( false !== strpos( $user, 'ελληνική έρευνα' ) ) {
        return s2_gemini_response( [ [ 'uri' => 'https://93.184.216.50/el', 'title' => 'Ελληνική πηγή' ] ], 'Απάντηση', [ 'ελληνική έρευνα' ] );
    }
    if ( false !== strpos( $user, 'english research' ) ) {
        return s2_gemini_response( [ [ 'uri' => 'https://93.184.216.51/en', 'title' => 'English source' ] ], 'Answer', [ 'english research' ] );
    }
    return s2_gemini_response( [ [ 'uri' => 'https://93.184.216.52/ru', 'title' => 'Русский источник' ] ], 'Ответ', [ 'русское исследование' ] );
};
$gem_queries = [
    [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '', 'localization' => 'el-CY' ],
    [ 'query' => 'english research', 'language' => 'en', 'reason' => '' ],
    [ 'query' => 'русское исследование', 'language' => 'ru', 'reason' => '', 'localization' => 'ru-RU' ],
];
$gem_res = $W::search( $gem_queries );
s2_check( 'Gemini search runs one grounding call per language', is_array( $gem_res ) && 3 === count( $gem_bodies ) && 3 === count( array_filter( $GLOBALS['CAPTURED_REQUESTS'] ?? [], static function ( $r ) { return false !== strpos( (string) ( $r[0] ?? '' ), 'generativelanguage' ); } ) ) );
$gem_users = array_map( static function ( $b ) { return (string) ( $b['contents'][0]['parts'][0]['text'] ?? '' ); }, $gem_bodies );
$el_body = implode( "\n", array_filter( $gem_users, static function ( $u ) { return false !== strpos( $u, 'ελληνική έρευνα' ); } ) );
$en_body = implode( "\n", array_filter( $gem_users, static function ( $u ) { return false !== strpos( $u, 'english research' ); } ) );
$ru_body = implode( "\n", array_filter( $gem_users, static function ( $u ) { return false !== strpos( $u, 'русское исследование' ); } ) );
s2_check( 'each Gemini call carries only its language queries plus the language/localization context', '' !== $el_body && false === strpos( $el_body, 'english research' ) && false === strpos( $el_body, 'русское исследование' ) && false !== stripos( $el_body, 'el-CY' ) && false !== stripos( $el_body, 'language el' ) && '' !== $en_body && false === strpos( $en_body, 'ελληνική έρευνα' ) && false !== stripos( $en_body, 'en-GB' ) && '' !== $ru_body && false !== stripos( $ru_body, 'ru-RU' ) );
if ( is_array( $gem_res ) ) {
    $src_urls = array_column( (array) ( $gem_res['sources'] ?? [] ), 'url' );
    s2_check( 'Gemini per-language results merge into one result with all sources and queries', in_array( 'https://93.184.216.50/el', $src_urls, true ) && in_array( 'https://93.184.216.51/en', $src_urls, true ) && in_array( 'https://93.184.216.52/ru', $src_urls, true ) && [ 'el-CY', 'en-GB', 'ru-RU' ] === array_column( (array) ( $gem_res['queries'] ?? [] ), 'localization' ) && 300 === (int) ( $gem_res['usage']['prompt_tokens'] ?? -1 ) && 150 === (int) ( $gem_res['usage']['completion_tokens'] ?? -1 ) );
}
$gem_tokens = array_values( array_filter( (array) ( $GLOBALS['wpdb']->tables['wp_presshub_ai_token_logs'] ?? [] ), static function ( $r ) { return 'research_web_search' === ( $r['action_trigger'] ?? '' ); } ) );
$gem_records = array_values( array_filter( (array) ( $GLOBALS['wpdb']->tables['wp_presshub_ai_generation_records'] ?? [] ), static function ( $r ) { return 'research_web_search' === ( $r['kind'] ?? '' ); } ) );
s2_check( 'each per-language Gemini call has its own token log and generation record', 3 === count( $gem_tokens ) && 3 === count( $gem_records ) );
$logs = PressHub_AI_Token_Logger::get_logs( [ 'action' => 'research_web_search', 'per_page' => 20 ] );
$gem_cost = 0.0;
foreach ( (array) ( $logs['items'] ?? [] ) as $row ) { $gem_cost += (float) ( $row['cost_usd'] ?? 0.0 ); }
s2_check( 'per-language Gemini grounding cost is counted per call (each query charged)', $gem_cost > 0.0427 );

// C2. DeepSeek Web Tools: one call per language with its own context.
s2_reset( [
    'presshub_ai_research_search_mode' => 'deepseek_web_tools',
    'presshub_ai_research_search_provider' => 'deepseek-main',
    'presshub_ai_research_search_model' => 'deepseek-flash',
    'presshub_ai_research_search_languages' => [ 'el', 'en' ],
] );
$wt_bodies = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $req ) use ( &$wt_bodies ) {
    $body = json_decode( (string) ( $req[1]['body'] ?? '' ), true );
    $wt_bodies[] = $body;
    $user = (string) ( $body['messages'][1]['content'] ?? '' );
    $is_el = false !== strpos( $user, 'ελληνική έρευνα' );
    $q     = $is_el ? 'ελληνική έρευνα' : 'english research';
    $url   = $is_el ? 'https://93.184.216.70/el' : 'https://93.184.216.71/en';
    $msg = [
        'role' => 'assistant', 'content' => 'Answer', 'reasoning_content' => '',
        'annotations' => [],
        'server_tool_calls' => [
            [ 'index' => 0, 'calls' => [
                [ 'index' => 0, 'type' => 'deepseek_web_search', 'kind' => 'search', 'status' => 'completed', 'action' => [ 'type' => 'search', 'queries' => [ $q ] ], 'sources' => [ [ 'type' => 'url', 'url' => $url, 'title' => $is_el ? 'Ελληνική' : 'English', 'snippet' => 's' ] ] ],
            ] ],
        ],
    ];
    $raw = wp_json_encode( [ 'model' => 'deepseek-flash', 'choices' => [ [ 'index' => 0, 'finish_reason' => 'stop', 'message' => $msg ] ], 'usage' => [ 'prompt_tokens' => 1200, 'completion_tokens' => 300, 'total_tokens' => 1500, 'prompt_cache_hit_tokens' => 200, 'server_tool_use' => [ 'tool_search' => 1, 'tool_fetch' => 0 ] ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'content-type' => 'application/json' ], 'body' => $raw ];
};
$wt_res = $W::search( [
    [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '', 'localization' => 'el-CY' ],
    [ 'query' => 'english research', 'language' => 'en', 'reason' => '' ],
] );
s2_check( 'DeepSeek Web Tools runs one call per language and forwards the localization context', is_array( $wt_res ) && 2 === count( $wt_bodies ) && false !== stripos( (string) ( $wt_bodies[0]['messages'][1]['content'] ?? '' ), 'el-CY' ) && false === strpos( (string) ( $wt_bodies[0]['messages'][1]['content'] ?? '' ), 'english research' ) && false !== stripos( (string) ( $wt_bodies[1]['messages'][1]['content'] ?? '' ), 'en-GB' ) && false === strpos( (string) ( $wt_bodies[1]['messages'][1]['content'] ?? '' ), 'ελληνική έρευνα' ) && 2 === count( array_filter( (array) ( $GLOBALS['wpdb']->tables['wp_presshub_ai_generation_records'] ?? [] ), static function ( $r ) { return 'research_web_search' === ( $r['kind'] ?? '' ); } ) ) );

// C3. Orchestrator cost ceilings count every per-language search call; one tool call is one turn.
s2_reset( [
    'presshub_ai_research_search_mode' => 'gemini_search',
    'presshub_ai_research_search_provider' => 'gemini-main',
    'presshub_ai_research_search_model' => 'gemini-3.6-flash',
    'presshub_ai_research_search_languages' => [ 'el', 'en', 'ru' ],
    'presshub_ai_research_extra_search_languages' => 1,
    'presshub_ai_research_max_cost_per_article' => '0.01',
    'presshub_ai_research_max_cost_per_day' => '10.00',
] );
$GLOBALS['POSTS_STORE'][920] = [ 'ID' => 920, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$GLOBALS['POST_META_STORE'][920] = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $req ) {
    $body = json_decode( (string) ( $req[1]['body'] ?? '' ), true );
    $user = (string) ( $body['contents'][0]['parts'][0]['text'] ?? '' );
    if ( false !== strpos( $user, 'ελληνική έρευνα' ) ) { return s2_gemini_response( [ [ 'uri' => 'https://93.184.216.50/el', 'title' => 'Ελληνική πηγή' ] ], 'Απάντηση', [ 'ελληνική έρευνα' ] ); }
    if ( false !== strpos( $user, 'english research' ) ) { return s2_gemini_response( [ [ 'uri' => 'https://93.184.216.51/en', 'title' => 'English source' ] ], 'Answer', [ 'english research' ] ); }
    return s2_gemini_response( [ [ 'uri' => 'https://93.184.216.52/ru', 'title' => 'Русский источник' ] ], 'Ответ', [ 'русское исследование' ] );
};
$cost_step = 0;
$cost_run = $O::run( [
    'post_id' => 920, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Cost check', 'topic_key' => 'cost-check',
], [ 'decide' => static function () use ( &$cost_step ) {
    $cost_step++;
    if ( 1 === $cost_step ) {
        return [ 'decision' => 'continue', 'reason' => 'search three languages', 'assignment' => [ 'tool' => 'web_search', 'reason' => 'find sources', 'args' => [ 'queries' => [
            [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '', 'localization' => 'el-CY' ],
            [ 'query' => 'english research', 'language' => 'en', 'reason' => '' ],
            [ 'query' => 'русское исследование', 'language' => 'ru', 'reason' => '', 'localization' => 'ru-RU' ],
        ] ] ] ];
    }
    return [ 'decision' => 'ready', 'reason' => 'should not reach another decision after the cost ceiling' ];
} ] );
s2_check( 'orchestrator counts every per-language search call against the per-article and per-day ceilings', is_array( $cost_run ) && 'needs_editors' === ( $cost_run['status'] ?? '' ) && 'max_cost_per_article' === ( $cost_run['reason_code'] ?? '' ) && 1 === $cost_step && 3 === count( (array) ( $GLOBALS['CAPTURED_REQUESTS'] ?? [] ) ) && 1 === (int) ( $cost_run['usage']['round_turns'] ?? -1 ) && (float) ( $cost_run['usage']['cost_article_usd'] ?? 0 ) > 0.0427 && (float) ( $cost_run['usage']['cost_day_usd'] ?? 0 ) > 0.0427 );

// =========================================================================
// D. One-line Source Mix in the QA review email and the approval email.
// =========================================================================
$mix_sources = [
    [ 'ref' => 'web:1', 'url' => 'https://data.gov.cy/report', 'title' => 'Official data', 'source_type' => 'web_search', 'kind' => 'web', 'language' => 'el' ],
    [ 'ref' => 'web:2', 'url' => 'https://www.worldwire.org/story', 'title' => 'World report', 'source_type' => 'web_search', 'kind' => 'web', 'language' => 'en' ],
    [ 'ref' => 'web:3', 'url' => 'https://en.news.com.cy/b', 'title' => 'English edition', 'source_type' => 'web_search', 'kind' => 'web', 'language' => 'en' ],
    [ 'ref' => 'web:4', 'url' => 'https://www.news.com.cy/a', 'title' => 'Greek edition', 'source_type' => 'web_search', 'kind' => 'web', 'language' => 'el' ],
    [ 'ref' => 'archive:1', 'url' => 'https://example.test/archive/1', 'title' => 'Archive', 'source_type' => 'archive', 'kind' => 'internal', 'language' => 'el' ],
];
s2_reset( [
    'presshub_ai_briefing_sources' => [
        [ 'id' => 'src_news', 'name' => 'News', 'url' => 'https://www.news.com.cy', 'type' => 'text_news', 'enabled' => true ],
    ],
] );
s2_check( 'Source Mix summary helper reports tiers and languages on one line', method_exists( $E, 'source_mix_line' ) && false !== strpos( $E::source_mix_line( $mix_sources ), 'Source mix:' ) && false !== strpos( $E::source_mix_line( $mix_sources ), 'Primary/official 1' ) && false !== strpos( $E::source_mix_line( $mix_sources ), 'International media 1' ) && false !== strpos( $E::source_mix_line( $mix_sources ), 'Daily news 2' ) && false !== strpos( $E::source_mix_line( $mix_sources ), 'Archive 1' ) && false !== strpos( $E::source_mix_line( $mix_sources ), 'el 3' ) && false !== strpos( $E::source_mix_line( $mix_sources ), 'en 2' ) );
$mix_req = PressHub_AI_Journalist_Research_Profile::normalize( [ 'post_id' => 0, 'date' => '2026-12-20', 'topic_key' => 'mix', 'verified_sources' => [
    [ 'id' => 'daily1', 'title' => 'English edition', 'url' => 'https://en.news.com.cy/b', 'publisher' => 'News', 'date' => '2026-12-20', 'language' => 'el', 'type' => 'web', 'source_type' => 'web_search', 'text' => 'Daily copy.' ],
    [ 'id' => 'official1', 'title' => 'Official data', 'url' => 'https://data.gov.cy/report', 'publisher' => 'Gov', 'date' => '2026-12-20', 'language' => 'el', 'type' => 'web', 'source_type' => 'web_search', 'text' => 'Official figures.' ],
] ] );
list( $daily_chk ) = PressHub_AI_Journalist_Research_Profile::build_piges( [
    'headline' => 'Τίτλος', 'summary' => 'Σύνοψη',
    'body' => '<h2>Ενότητα</h2><p>Κείμενο <a href="https://en.news.com.cy/b">English edition</a>.</p>',
    'source_ids' => [ 'daily1' ],
], $mix_req );
list( $official_chk ) = PressHub_AI_Journalist_Research_Profile::build_piges( [
    'headline' => 'Τίτλος', 'summary' => 'Σύνοψη',
    'body' => '<h2>Ενότητα</h2><p>Κείμενο <a href="https://data.gov.cy/report">Official data</a>.</p>',
    'source_ids' => [ 'official1' ],
], $mix_req );
s2_check( 'draft citing only daily-news/archive sources gets a non-blocking tier-diversity warning when a higher-tier source exists', ! empty( $daily_chk['passed'] ) && false !== strpos( implode( ' ', (array) ( $daily_chk['warnings'] ?? [] ) ), 'cites only daily-news or archive sources' ) && ! empty( $official_chk['passed'] ) && false === strpos( implode( ' ', (array) ( $official_chk['warnings'] ?? [] ) ), 'cites only daily-news or archive sources' ) );

// D1. QA review email.
$GLOBALS['POSTS_STORE'][930] = [ 'ID' => 930, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Research draft', 'post_content' => '<p>Body</p>', 'post_author' => 0 ];
$GLOBALS['POST_META_STORE'][930] = [ '_presshub_research_article_sources' => $mix_sources ];
$GLOBALS['SENT_EMAILS'] = [];
$qa_sent = PressHub_AI_QA_Reviewer::notify_editor_failure( 930, [
    'score' => 20, 'feedback' => 'Low score.', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'verdict' => 'fail', 'content_hash' => 'h1',
    'checks' => [
        'editorial' => [ 'result' => 'fail', 'score' => 20, 'threshold' => 80, 'feedback' => 'Low score.' ],
        'legal' => [ 'result' => 'pass' ],
        'seo' => [ 'result' => 'pass' ],
    ],
], 'post' );
$qa_mail = (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' );
s2_check( 'QA review email shows the one-line Source Mix with tiers and languages', $qa_sent && '' !== $qa_mail && false !== strpos( $qa_mail, 'Source mix:' ) && false !== strpos( $qa_mail, 'Primary/official 1' ) && false !== strpos( $qa_mail, 'Daily news 2' ) && false !== strpos( $qa_mail, 'el 3' ) && false !== strpos( $qa_mail, 'en 2' ) );

// D2. Approval email.
s2_reset( [
    'presshub_ai_briefing_sources' => [
        [ 'id' => 'src_news', 'name' => 'News', 'url' => 'https://www.news.com.cy', 'type' => 'text_news', 'enabled' => true ],
    ],
    'presshub_ai_research_approvers' => [ 9 ],
    'presshub_ai_journalist_team_approval_wait_hours' => 24,
] + presshub_test_mail_options() );
$GLOBALS['CURRENT_USER_ID'] = 9;
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['MOCK_USERS'] = [
    9 => (object) [ 'ID' => 9, 'user_email' => 'approver@example.test', 'display_name' => 'Approver', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, PressHub_Capabilities::briefing() => true ] ],
];
$GLOBALS['POSTS_STORE'][931] = [ 'ID' => 931, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Research draft', 'post_content' => '<p>Body</p><h2>Πηγές</h2>', 'post_excerpt' => 'Summary', 'post_author' => 9 ];
$GLOBALS['POST_META_STORE'][931] = [
    '_presshub_research_article_date' => '2026-12-20',
    '_presshub_research_article_topic_key' => 'roads',
    '_presshub_research_article_story_key' => 'roads',
    '_presshub_research_article_sources' => $mix_sources,
];
$pkg = PressHub_AI_Journalist_Approval::approval_package( 931, [ 'round' => 1 ] );
$GLOBALS['SENT_EMAILS'] = [];
$approval_mail_sent = false;
$approval_body = '';
if ( method_exists( 'PressHub_AI_Journalist_Approval', 'send_approval_email' ) ) {
    $m = new ReflectionMethod( 'PressHub_AI_Journalist_Approval', 'send_approval_email' );
    $m->setAccessible( true );
    $approval_mail_sent = (bool) $m->invoke( null, 931, 'RAWTOKEN', [ 'round' => 1, 'deadline' => time() + 3600, 'approver_id' => 9 ], '', '', 9, $pkg, 'approval' );
    $approval_body = (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' );
}
$pkg_line = (string) ( $pkg['source_mix_line'] ?? '' );
s2_check( 'approval package builds the Source Mix line', false !== strpos( $pkg_line, 'Source mix:' ) && false !== strpos( $pkg_line, 'Daily news 2' ) && false !== strpos( $pkg_line, 'el 3' ) && false !== strpos( $pkg_line, 'en 2' ) );
s2_check( 'approval email shows the one-line Source Mix with tiers and languages', $approval_mail_sent && '' !== $approval_body && false !== strpos( $approval_body, 'Source mix' ) && false !== strpos( $approval_body, 'Primary/official 1' ) && false !== strpos( $approval_body, 'Daily news 2' ) && false !== strpos( $approval_body, 'el 3' ) && false !== strpos( $approval_body, 'en 2' ) );

// =========================================================================
// E. Docs / Help / prompt updates.
// =========================================================================
$help = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-help-admin.php' );
s2_check( 'Help explains registrable-domain website accounting, daily-news tier ranking, per-language localized calls and Source Mix emails', false !== stripos( $help, 'registrable' ) && false !== stripos( $help, 'daily news' ) && false !== stripos( $help, 'localization' ) && false !== stripos( $help, 'Source Mix' ) );
$docs = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/research-orchestrator.md' );
s2_check( 'research orchestrator docs record slice 2 behaviour and cut metric definition', false !== strpos( $docs, 'registrable domain' ) && false !== strpos( $docs, 'localization' ) && false !== strpos( $docs, 'cut_metric' ) && false !== strpos( $docs, 'Source Mix' ) );

$fetch::set_resolver( null );
echo "ResearchSourcingSlice2Test: {$checks} checks, {$failures} failed.\n";
if ( 0 === $failures ) {
    echo "OK\n";
}
exit( $failures > 0 ? 1 : 0 );
