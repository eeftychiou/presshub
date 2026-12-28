<?php
/**
 * #558 (#554 slice 1): verified discovery results merged into writer evidence,
 * ready.reason forwarded to the writer, source provenance/tier view and the
 * separate Round-1 discovery search counter.
 *
 * Acceptance tests written before implementation (red first).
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
function rd_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$O = 'PressHub_AI_Research_Orchestrator';
$E = 'PressHub_AI_Research_Evidence';
$R = 'PressHub_AI_Journalist_Research_Profile';
if ( ! class_exists( $O ) ) {
    echo "ResearchOrchestratorDiscoveryTest: orchestrator class missing.\n";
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

function rd_providers(): array {
    return [
        [ 'id' => 'gemini-main', 'type' => 'gemini', 'name' => 'Gemini', 'enabled' => true, 'api_key' => 'AIzaSyTESTKEY0000000000000000000000001', 'default_model' => 'gemini-2.5-pro', 'available_models' => [ 'gemini-2.5-pro', 'gemini-3.1-flash' ] ],
    ];
}

function rd_gemini_ok( string $text ): array {
    return [
        'response' => [ 'code' => 200 ],
        'body'     => wp_json_encode( [
            'candidates'    => [ [ 'content' => [ 'parts' => [ [ 'text' => $text ] ] ], 'finishReason' => 'STOP' ] ],
            'usageMetadata' => [ 'promptTokenCount' => 200, 'candidatesTokenCount' => 80 ],
        ] ),
    ];
}

function rd_reset( array $over = [] ): void {
    global $wpdb, $O;
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_configured_providers' => rd_providers(),
        'presshub_ai_research_articles_enabled' => 1,
        'presshub_ai_research_orchestrator_provider' => 'gemini-main',
        'presshub_ai_research_orchestrator_model' => 'gemini-2.5-pro',
        'presshub_ai_research_writer_provider' => 'gemini-main',
        'presshub_ai_research_writer_model' => 'gemini-2.5-pro',
        'presshub_ai_research_round_max_searches' => 2,
        'presshub_ai_research_orchestrator_max_turns_per_article' => 20,
        'presshub_ai_research_orchestrator_max_turns_per_round' => 8,
        'presshub_ai_memory_bridge_enabled' => 0,
        'presshub_ai_dossier_enabled' => 0,
    ], $over );
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['GET_POSTS_RESULT'] = [];
    $GLOBALS['CAPTURE_FILTER'] = null;
    $GLOBALS['GET_RESPONSE_FILTER'] = null;
    $GLOBALS['CAPTURED_GETS'] = [];
    $GLOBALS['RD_WEB_SEARCH_PAYLOAD'] = [];
    $wpdb->tables['wp_presshub_research_orchestrator_results'] = [];
    $wpdb->tables['wp_presshub_ai_generation_records'] = [];
    $wpdb->tables['wp_presshub_ai_token_logs'] = [];
    $wpdb->tables['wp_presshub_ai_audit_logs'] = [];
    $wpdb->auto_increments['wp_presshub_research_orchestrator_results'] = 0;
    $wpdb->auto_increments['wp_presshub_ai_generation_records'] = 0;
    delete_option( $O::DAY_COST_OPTION );
    delete_option( $O::NOTICES_OPTION );
    update_option( $O::DB_VERSION_OPTION, $O::DB_VERSION );
    if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
        PressHub_AI_Knowledge_Cuts::clear_pending();
        PressHub_AI_Knowledge_Cuts::clear_last_material();
    }
}

function rd_writer_draft_json( array $sources, array $extra_ids = [] ): string {
    $p = 'Η δημοτική αρχή ανακοίνωσε την Τρίτη νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πρωτεύουσας, με στόχο την αποσυμφόρηση των κεντρικών οδικών αξόνων και τη βελτίωση της ασφάλειας πεζών και ποδηλάτων. ';
    $p .= 'Σύμφωνα με την επίσημη ενημέρωση, τα έργα θα εκτελεστούν σε φάσεις και θα διαρκέσουν αρκετές εβδομάδες, ενώ οι αρμόδιες υπηρεσίες θα ενημερώνουν καθημερινά το κοινό για τις αλλαγές στη διαδρομή των λεωφορείων. ';
    $p .= 'Τοπικοί φορείς ζητούν διαφάνεια και έγκαιρη ενημέρωση των πολιτών, ενώ οι έμποροι της περιοχής εκφράζουν ανησυχία για τον αντίκτυπο στην κίνηση πελατών. ';
    $links = '';
    foreach ( $sources as $src ) {
        $links .= ' <a href="' . esc_url( (string) ( $src['url'] ?? '' ) ) . '">' . esc_html( (string) ( $src['title'] ?? '' ) ) . '</a>';
    }
    $body = '<p>' . str_repeat( $p, 3 ) . '</p>';
    foreach ( [ 'Νέες κυκλοφοριακές ρυθμίσεις', 'Αντιδράσεις κατοίκων' ] as $heading ) {
        $body .= '<h2>' . $heading . '</h2><p>' . str_repeat( $p, 2 ) . $links . '.</p>';
    }
    $ids = [];
    foreach ( $sources as $src ) {
        if ( ! empty( $src['id'] ) ) {
            $ids[] = (string) $src['id'];
        }
    }
    $ids = array_values( array_unique( array_merge( $ids, $extra_ids ) ) );
    return wp_json_encode( [
        'headline'   => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο',
        'summary'    => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με φάσεις έργων και αλλαγές στα λεωφορεία.',
        'body'       => $body,
        'source_ids' => $ids,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
}

function rd_prompt_text( array $captured ): string {
    $args = isset( $captured[1] ) && is_array( $captured[1] ) ? $captured[1] : $captured;
    $body = json_decode( (string) ( $args['body'] ?? '{}' ), true );
    $parts = [];
    $parts[] = (string) ( $body['systemInstruction']['parts'][0]['text'] ?? '' );
    foreach ( (array) ( $body['contents'] ?? [] ) as $c ) {
        foreach ( (array) ( $c['parts'] ?? [] ) as $part ) {
            $parts[] = (string) ( $part['text'] ?? '' );
        }
    }
    return implode( "\n", $parts );
}

// Fake web_search tool so the test focuses on the verification/merge pipeline
// without a live search backend; its payload shape matches Web_Search::search().
add_filter( 'presshub_ai_research_orchestrator_tools', static function ( $tools ) {
    $tools['web_search'] = [
        'label'       => 'Web search',
        'description' => 'fake web search payload',
        'cost_class'  => 'search',
        'required'    => [ 'queries' ],
        'call'        => static function () {
            return (array) ( $GLOBALS['RD_WEB_SEARCH_PAYLOAD'] ?? [] );
        },
    ];
    return $tools;
} );

// ---------------------------------------------------------------------
// 1. Discovery results merge through fetch/safe-URL verification, get
//    source_ids, reach the writer, and dropped hits are recorded as cuts.
// ---------------------------------------------------------------------
$basePack = [
    'date'  => '2026-12-20',
    'topic' => [ 'topic_key' => 'roads', 'story_key' => 'roads', 'title' => 'Οδικά έργα', 'angle' => 'Αλλαγές' ],
    'sources' => [
        [ 'ref' => 'web:1', 'kind' => 'web', 'source_type' => 'web_search', 'title' => 'Existing page', 'url' => 'https://93.184.216.40/existing', 'publisher' => '', 'date' => '2026-12-19', 'snippet' => '', 'content' => 'Existing page content text for the story.', 'language' => 'el', 'quotes' => [], 'citable' => true ],
    ],
    'verified_sources' => [
        [ 'ref' => 'web:1', 'url' => 'https://93.184.216.40/existing', 'title' => 'Existing page', 'publisher' => '', 'date' => '2026-12-19', 'source_type' => 'web_search', 'kind' => 'web', 'language' => 'el' ],
    ],
    'cuts' => [], 'dropped' => [], 'source_stats' => [], 'memory' => [ 'enabled' => false, 'count' => 0 ],
];
$topic = [
    'slug' => 'roads', 'story_key' => 'roads', 'title' => 'Οδικά έργα', 'angle' => 'Αλλαγές στο κέντρο',
    'key_names' => [ 'el' => [ 'Οδικά έργα' ], 'en' => [ 'Road works' ], 'tr' => [ 'Yol çalışmaları' ] ],
    'key_questions' => [], 'web_queries' => [ [ 'query' => 'road works', 'language' => 'en', 'reason' => '' ] ],
    'hindsight_queries' => [], 'matched_dossier_keys' => [], 'matched_entities' => [],
];
$baseReq = $R::work_request_from_evidence( '2026-12-20', $topic, $basePack, 77, 'orchestrator' );

rd_reset();
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$GLOBALS['POST_META_STORE'][77] = [];
$rd_log_file = sys_get_temp_dir() . '/presshub-rd-' . uniqid() . '.log';
@unlink( $rd_log_file );
PressHub_AI_Logger::set_log_file_path( $rd_log_file );
$GLOBALS['RD_WEB_SEARCH_PAYLOAD'] = [
    'provider' => 'gemini_search',
    'model'    => 'gemini-2.5-pro',
    'sources'  => [
        [ 'title' => 'Verified web page', 'url' => 'https://93.184.216.40/web-ok', 'snippet' => 'Snippet', 'language' => 'el' ],
        [ 'title' => 'Duplicate page', 'url' => 'https://93.184.216.40/existing', 'snippet' => 'Duplicate', 'language' => 'el' ],
        [ 'title' => 'Unsafe private page', 'url' => 'http://127.0.0.1/local-secret', 'snippet' => 'Local only', 'language' => 'el' ],
        [ 'title' => 'Empty page', 'url' => 'https://93.184.216.40/empty-page', 'snippet' => 'No text', 'language' => 'el' ],
    ],
    'dropped' => [],
];
$GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
    if ( 'https://93.184.216.40/web-ok' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><p>Verified fetched page text about the road works and local reactions.</p><script>bad()</script></body></html>' ];
    }
    if ( 'https://93.184.216.40/fetched-direct' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><p>Directly fetched official statement text about the road works.</p></body></html>' ];
    }
    if ( 'https://93.184.216.40/empty-page' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '   ' ];
    }
    return [ 'response' => [ 'code' => 404 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => 'missing' ];
};

$ready_reason = 'READY_REASON_MARKER: cite the newly verified discovery sources in the Πηγές.';
$comment_marker = 'COMMENT_MARKER: keep the lead short.';
$writer_prompts = [];
$draft_sources = [
    [ 'id' => 'web1', 'url' => 'https://93.184.216.40/existing', 'title' => 'Existing page' ],
    [ 'id' => 'web2', 'url' => 'https://93.184.216.40/web-ok', 'title' => 'Verified web page' ],
    [ 'id' => 'web3', 'url' => 'https://93.184.216.40/fetched-direct', 'title' => 'Direct fetched page' ],
];
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) use ( &$writer_prompts, $draft_sources ) {
    $writer_prompts[] = $args;
    // On the red parent commit the unverified ids are stripped and the link
    // check fails, so the writer revision may ask twice; return the same draft.
    return rd_gemini_ok( rd_writer_draft_json( $draft_sources ) );
};
$views = [];
$step  = 0;
$run = $O::run( [
    'post_id'       => 77,
    'date'          => '2026-12-20',
    'round'         => 1,
    'goal'          => 'Write one article',
    'topic_key'     => 'roads',
    'topic'         => $topic,
    'evidence_pack' => $basePack,
    'request'       => $baseReq,
    'draft'         => null,
    'sorted_comments' => [ [ 'kind' => 'editorial', 'text' => $comment_marker ] ],
], [ 'decide' => static function ( array $view ) use ( &$step, &$views, $ready_reason ) {
    $views[] = $view;
    $step++;
    if ( 1 === $step ) {
        return [ 'decision' => 'continue', 'reason' => 'discover web source', 'assignment' => [ 'tool' => 'web_search', 'reason' => 'find primary', 'args' => [ 'queries' => [ [ 'query' => 'road works', 'language' => 'en', 'reason' => '' ] ] ] ] ];
    }
    if ( 2 === $step ) {
        return [ 'decision' => 'continue', 'reason' => 'fetch direct source', 'assignment' => [ 'tool' => 'fetch_source', 'reason' => 'verify page', 'args' => [ 'url' => 'https://93.184.216.40/fetched-direct' ] ] ];
    }
    return [
        'decision' => 'ready',
        'reason'   => $ready_reason,
        'issues'   => [],
        'open_doubts' => [],
        'waivers'  => [
            'fact_check'   => [ 'waived' => true, 'reason' => 'Test fact-check waiver.' ],
            'legal_review' => [ 'waived' => true, 'reason' => 'Test legal review waiver.' ],
        ],
    ];
} ] );

rd_check( 'Round 1 finishes ready and the draft cites the merged verified web_search and fetch_source sources', is_array( $run ) && 'ready' === ( $run['status'] ?? '' ) && is_array( $run['draft'] ?? null ) && in_array( 'web2', (array) ( $run['draft']['source_ids'] ?? [] ), true ) && in_array( 'web3', (array) ( $run['draft']['source_ids'] ?? [] ), true ) && false !== strpos( (string) ( $run['draft']['full_html'] ?? '' ), 'https://93.184.216.40/web-ok' ) && false !== strpos( (string) ( $run['draft']['full_html'] ?? '' ), 'https://93.184.216.40/fetched-direct' ) );
$run_pack = (array) ( $run['context']['evidence_pack'] ?? [] );
$run_req  = (array) ( $run['context']['request'] ?? [] );
$ver_urls = array_column( (array) ( $run_req['verified_sources'] ?? [] ), 'url' );
$ver_ids  = array_column( (array) ( $run_req['verified_sources'] ?? [] ), 'id' );
rd_check( 'merged web_search and fetch_source results reach context request verified_sources with unique ids', in_array( 'https://93.184.216.40/web-ok', $ver_urls, true ) && in_array( 'https://93.184.216.40/fetched-direct', $ver_urls, true ) && in_array( 'web2', $ver_ids, true ) && in_array( 'web3', $ver_ids, true ) && 3 === count( $ver_urls ) );
rd_check( 'merged verified sources are in context evidence_pack sources and verified_sources with fetched plain text', is_array( $run_pack ) && in_array( 'web:2', array_column( (array) ( $run_pack['verified_sources'] ?? [] ), 'ref' ), true ) && in_array( 'web:3', array_column( (array) ( $run_pack['verified_sources'] ?? [] ), 'ref' ), true ) && false !== strpos( wp_json_encode( $run_pack['sources'] ?? [] ), 'Verified fetched page text' ) && false === strpos( wp_json_encode( $run_pack['sources'] ?? [] ), 'bad()' ) );
rd_check( 'duplicate, unsafe and unfetchable discovery hits stay uncitable and are recorded as cuts', ! in_array( 'http://127.0.0.1/local-secret', $ver_urls, true ) && ! in_array( 'https://93.184.216.40/empty-page', $ver_urls, true ) && 1 === count( array_filter( $ver_urls, static function ( $u ) { return 'https://93.184.216.40/existing' === $u; } ) ) && in_array( 'unsafe_url', array_column( (array) ( $run_pack['cuts'] ?? [] ), 'detail' ), true ) && in_array( 'duplicate', array_column( (array) ( $run_pack['cuts'] ?? [] ), 'detail' ), true ) && in_array( 'no_page_text', array_column( (array) ( $run_pack['cuts'] ?? [] ), 'detail' ), true ) );
$writer_prompt = isset( $writer_prompts[0] ) ? rd_prompt_text( $writer_prompts[0] ) : '';
rd_check( 'writer prompt receives the merged verified sources and never the dropped hits', '' !== $writer_prompt && false !== strpos( $writer_prompt, 'https://93.184.216.40/web-ok' ) && false !== strpos( $writer_prompt, 'https://93.184.216.40/fetched-direct' ) && false === strpos( $writer_prompt, 'http://127.0.0.1/local-secret' ) && false === strpos( $writer_prompt, 'https://93.184.216.40/empty-page' ) );
rd_check( 'ready.reason and sorted_comments both reach the writer instructions', '' !== $writer_prompt && false !== strpos( $writer_prompt, $ready_reason ) && false !== strpos( $writer_prompt, $comment_marker ) );
rd_check( 'Round 1 discovery searches are counted in round1_searches, not approval-round round_searches', 2 === (int) ( $run['usage']['round1_searches'] ?? -1 ) && 0 === (int) ( $run['usage']['round_searches'] ?? -1 ) );
rd_check( 'later views expose round1_searches_used so the Orchestrator sees its discovery activity', isset( $views[1]['limits']['round1_searches_used'] ) && 1 === (int) $views[1]['limits']['round1_searches_used'] );
$rd_log = (string) @file_get_contents( $rd_log_file );
@unlink( $rd_log_file );
PressHub_AI_Logger::set_log_file_path( null );
rd_check( 'verified discovery merge is logged with counts for diagnostics', '' !== $rd_log && false !== strpos( $rd_log, 'merged verified discovery sources into the writer evidence' ) && false !== strpos( $rd_log, '"tool":"web_search"' ) && false !== strpos( $rd_log, '"added":1' ) && false !== strpos( $rd_log, '"dropped":3' ) );

// Direct merge: drops are noted through PressHub_AI_Knowledge_Cuts too (AGENTS.md §13).
$has_merge = method_exists( $E, 'merge_discovery_result' );
rd_check( 'Research Evidence exposes merge_discovery_result for verified discovery merging', $has_merge );
if ( $has_merge ) {
    rd_reset();
    $direct_pack = [ 'sources' => [], 'verified_sources' => [], 'cuts' => [], 'dropped' => [], 'source_stats' => [] ];
    $direct_req  = $R::normalize( [ 'post_id' => 77, 'date' => '2026-12-20', 'topic_key' => 'roads', 'verified_sources' => [] ] );
    $merged = $E::merge_discovery_result( 'web_search', [ 'sources' => [ [ 'title' => 'Unsafe', 'url' => 'http://127.0.0.1/secret' ] ] ], $direct_pack, $direct_req, [ 'date' => '2026-12-20', 'post_id' => 77 ] );
    PressHub_AI_Knowledge_Cuts::start_call( 'research_article' );
    $material = PressHub_AI_Knowledge_Cuts::last_material();
    $mat_json = wp_json_encode( $material ?? [] );
    rd_check( 'dropped discovery hits are noted as material cuts for the writer call', is_array( $merged ) && ! empty( $merged['pack']['cuts'] ) && is_array( $material ) && false !== strpos( (string) $mat_json, 'unsafe_url' ) && false !== strpos( (string) $mat_json, 'no_room' ) );

    // Filtered social_monitor / document_portal and archive_search go through the same path.
    $empty_pack = static function (): array {
        return [ 'sources' => [], 'verified_sources' => [], 'cuts' => [], 'dropped' => [], 'source_stats' => [] ];
    };
    $empty_req = static function () use ( $R ): array {
        return $R::normalize( [ 'post_id' => 77, 'date' => '2026-12-20', 'topic_key' => 'roads', 'verified_sources' => [] ] );
    };
    $merge_topic = [ 'title' => 'Road works', 'angle' => 'Road works in the city', 'key_names' => [ 'en' => [ 'Road works' ], 'el' => [ 'Οδικά έργα' ] ], 'matched_entities' => [] ];
    $social = $E::merge_discovery_result( 'social_monitor', [
        [ 'id' => 's1', 'platform' => 'X', 'handle' => 'official', 'url' => 'https://x.com/official/status/1', 'text' => 'Road works start on Monday, the ministry said.', 'created_ts' => strtotime( '2026-12-20 09:00:00 UTC' ) ],
        [ 'id' => 's2', 'platform' => 'X', 'handle' => 'other', 'url' => 'https://x.com/other/status/2', 'text' => 'Totally unrelated weather chat.' ],
        [ 'id' => 's3', 'platform' => 'X', 'handle' => 'nolink', 'url' => '', 'text' => 'Road works with no link.' ],
        [ 'id' => 's4', 'platform' => 'X', 'handle' => 'unsafe', 'url' => 'http://127.0.0.1/post', 'text' => 'Road works unsafe link.' ],
    ], $empty_pack(), $empty_req(), [ 'date' => '2026-12-20', 'post_id' => 77, 'topic' => $merge_topic ] );
    $social_urls = array_column( (array) ( $social['request']['verified_sources'] ?? [] ), 'url' );
    $social_cut_details = array_column( (array) ( $social['pack']['cuts'] ?? [] ), 'detail' );
    rd_check( 'social_monitor merge keeps only relevant safe public posts and drops irrelevant/no-link/unsafe ones with cuts', is_array( $social ) && in_array( 'https://x.com/official/status/1', $social_urls, true ) && 1 === count( $social_urls ) && in_array( 'not_relevant', $social_cut_details, true ) && in_array( 'no_public_link', $social_cut_details, true ) && in_array( 'unsafe_url', $social_cut_details, true ) && 'social_primary' === ( method_exists( $E, 'source_tier' ) ? $E::source_tier( $social['request']['verified_sources'][0] ?? [] ) : '' ) );

    $GLOBALS['OPTIONS_STORE']['presshub_ai_document_portal_body_doc1'] = 'Road works filing full text with details.';
    $docs = $E::merge_discovery_result( 'document_portal', [
        [ 'id' => 'doc1', 'title' => 'Road works filing', 'url' => 'https://93.184.216.40/filing.pdf', 'source_name' => 'Parliament', 'ingested_ts' => strtotime( '2026-12-20 08:00:00 UTC' ) ],
        [ 'id' => 'doc2', 'title' => 'Unrelated agenda', 'url' => 'https://93.184.216.40/agenda.pdf', 'source_name' => 'Parliament' ],
        [ 'id' => 'doc3', 'title' => 'Road works empty filing', 'url' => 'https://93.184.216.40/empty.pdf', 'source_name' => 'Parliament' ],
    ], $empty_pack(), $empty_req(), [ 'date' => '2026-12-20', 'post_id' => 77, 'topic' => $merge_topic ] );
    $doc_urls = array_column( (array) ( $docs['request']['verified_sources'] ?? [] ), 'url' );
    $doc_cut_details = array_column( (array) ( $docs['pack']['cuts'] ?? [] ), 'detail' );
    rd_check( 'document_portal merge keeps relevant filings with text and drops irrelevant/empty ones with cuts', is_array( $docs ) && [ 'https://93.184.216.40/filing.pdf' ] === $doc_urls && in_array( 'not_relevant', $doc_cut_details, true ) && in_array( 'empty', $doc_cut_details, true ) && 'primary_official' === ( method_exists( $E, 'source_tier' ) ? $E::source_tier( $docs['request']['verified_sources'][0] ?? [] ) : '' ) );

    PressHub_AI_Research_Web_Fetch::set_resolver( static function ( $host ) { return [ '93.184.216.34' ]; } );
    $GLOBALS['POSTS_STORE'][901] = [ 'ID' => 901, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Road works archive', 'post_content' => '<p>Earlier road works coverage.</p>' ];
    $GLOBALS['POSTS_STORE'][902] = [ 'ID' => 902, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Road works draft', 'post_content' => '<p>Unpublished.</p>' ];
    $arch = $E::merge_discovery_result( 'archive_search', [
        [ 'id' => 901, 'title' => 'Road works archive', 'date' => '2026-12-19' ],
        [ 'id' => 902, 'title' => 'Road works draft', 'date' => '2026-12-19' ],
        [ 'id' => 77, 'title' => 'Current article', 'date' => '2026-12-20' ],
    ], $empty_pack(), $empty_req(), [ 'date' => '2026-12-20', 'post_id' => 77, 'exclude_post_id' => 77 ] );
    PressHub_AI_Research_Web_Fetch::set_resolver( null );
    $arch_refs = array_column( (array) ( $arch['request']['verified_sources'] ?? [] ), 'id' );
    $arch_cut_details = array_column( (array) ( $arch['pack']['cuts'] ?? [] ), 'detail' );
    rd_check( 'archive_search merge keeps only published non-current posts and drops others with cuts', is_array( $arch ) && [ 'archive901' ] === $arch_refs && in_array( 'not_published', $arch_cut_details, true ) && in_array( 'current_article', $arch_cut_details, true ) && 'archive' === ( method_exists( $E, 'source_tier' ) ? $E::source_tier( $arch['request']['verified_sources'][0] ?? [] ) : '' ) );

    $acad = $E::merge_discovery_result( 'academic_search', [ 'sources' => [
        [ 'title' => 'Road works study', 'url' => 'https://93.184.216.40/paper', 'doi' => '10.1234/abc', 'abstract' => 'A study of road works.', 'authors' => [ 'A. Author' ], 'year' => 2025, 'venue' => 'Journal' ],
        [ 'title' => 'Duplicate DOI', 'url' => 'https://93.184.216.40/paper2', 'doi' => '10.1234/abc', 'abstract' => 'Duplicate study.' ],
        [ 'title' => 'Unsafe paper', 'url' => 'http://127.0.0.1/paper', 'doi' => '10.1234/unsafe', 'abstract' => 'Unsafe.' ],
    ] ], $empty_pack(), $empty_req(), [ 'date' => '2026-12-20', 'post_id' => 77 ] );
    $acad_ids = array_column( (array) ( $acad['request']['verified_sources'] ?? [] ), 'id' );
    $acad_cut_details = array_column( (array) ( $acad['pack']['cuts'] ?? [] ), 'detail' );
    rd_check( 'academic_search merge deduplicates by DOI, verifies URLs and records drops with cuts', is_array( $acad ) && 1 === count( $acad_ids ) && 0 === strpos( (string) ( $acad_ids[0] ?? '' ), 'academic' ) && in_array( 'duplicate', $acad_cut_details, true ) && in_array( 'unsafe_url', $acad_cut_details, true ) && 'academic' === ( method_exists( $E, 'source_tier' ) ? $E::source_tier( $acad['request']['verified_sources'][0] ?? [] ) : '' ) );
}

// ---------------------------------------------------------------------
// 2. Source provenance in build_view(): fields, tiers and source mix.
// ---------------------------------------------------------------------
rd_reset( [
    'presshub_ai_briefing_sources' => [
        [ 'id' => 'src_phil', 'name' => 'Philenews', 'url' => 'https://www.philenews.com', 'type' => 'text_news', 'enabled' => true ],
    ],
] );
$tiers_expected = [ 'primary_official', 'academic', 'international_media', 'social_primary', 'daily_news_outlet', 'archive' ];
$tiers_defined  = method_exists( $E, 'source_tiers' ) ? $E::source_tiers() : [];
rd_check( 'the six source tiers are defined once in the Evidence class', $tiers_defined === $tiers_expected );
$prov_pack = [
    'sources' => [],
    'verified_sources' => [
        [ 'ref' => 'archive:9', 'url' => 'https://presshub.example/archive/9', 'title' => 'Archive', 'source_type' => 'archive', 'kind' => 'internal', 'language' => 'el' ],
        [ 'ref' => 'academic:1', 'url' => 'https://doi.org/10.1234/x', 'title' => 'Paper', 'source_type' => 'academic', 'kind' => 'academic', 'language' => 'en' ],
        [ 'ref' => 'social:1', 'url' => 'https://x.com/foo/status/1', 'title' => '@foo (X)', 'source_type' => 'social_post', 'kind' => 'internal', 'language' => 'el' ],
        [ 'ref' => 'document:1', 'url' => 'https://www.parliament.cy/doc.pdf', 'title' => 'Filing', 'source_type' => 'document', 'kind' => 'internal', 'language' => 'el' ],
        [ 'ref' => 'web:1', 'url' => 'https://data.gov.cy/report', 'title' => 'Official data', 'source_type' => 'web_search', 'kind' => 'web', 'language' => 'el' ],
        [ 'ref' => 'web:2', 'url' => 'https://www.philenews.com/story', 'title' => 'Daily news', 'source_type' => 'web_search', 'kind' => 'web', 'language' => 'el' ],
        [ 'ref' => 'web:3', 'url' => 'https://example.org/world', 'title' => 'World report', 'source_type' => 'web_search', 'kind' => 'web', 'language' => 'en' ],
    ],
];
$prov_views = [];
$prov_run = $O::run( [
    'post_id' => 78, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'provenance', 'topic_key' => 'roads',
    'evidence_pack' => $prov_pack,
], [ 'decide' => static function ( array $view ) use ( &$prov_views ) {
    $prov_views[] = $view;
    return [ 'decision' => 'report', 'reason' => 'view captured' ];
} ] );
$view = $prov_views[0] ?? [];
$find_es = static function ( string $title ) use ( $view ) {
    foreach ( (array) ( $view['evidence_sources'] ?? [] ) as $es ) {
        if ( (string) ( $es['title'] ?? '' ) === $title ) {
            return $es;
        }
    }
    return null;
};
$needed_keys = [ 'id', 'title', 'kind', 'domain', 'language', 'source_tier' ];
$all_have_keys = true;
foreach ( (array) ( $view['evidence_sources'] ?? [] ) as $es ) {
    foreach ( $needed_keys as $k ) {
        if ( ! array_key_exists( $k, $es ) ) {
            $all_have_keys = false;
        }
    }
}
rd_check( 'evidence_sources entries carry id, title, kind, domain, language and source_tier', is_array( $prov_run ) && 7 === count( (array) ( $view['evidence_sources'] ?? [] ) ) && $all_have_keys && 'example.org' === (string) ( $find_es( 'World report' )['domain'] ?? '' ) && 'web3' === (string) ( $find_es( 'World report' )['id'] ?? '' ) );
$tier_of = static function ( string $title ) use ( $find_es ) {
    $row = $find_es( $title );
    return is_array( $row ) ? (string) ( $row['source_tier'] ?? '' ) : '';
};
rd_check( 'source_tier classifies archive, academic, social, primary official, daily news feed and international media', 'archive' === $tier_of( 'Archive' ) && 'academic' === $tier_of( 'Paper' ) && 'social_primary' === $tier_of( '@foo (X)' ) && 'primary_official' === $tier_of( 'Filing' ) && 'primary_official' === $tier_of( 'Official data' ) && 'daily_news_outlet' === $tier_of( 'Daily news' ) && 'international_media' === $tier_of( 'World report' ) );
$mix = (array) ( $view['source_mix'] ?? [] );
rd_check( 'source_mix counts verified sources by language and by tier', isset( $mix['languages']['el'], $mix['languages']['en'] ) && 5 === (int) $mix['languages']['el'] && 2 === (int) $mix['languages']['en'] && 2 === (int) ( $mix['tiers']['primary_official'] ?? -1 ) && 1 === (int) ( $mix['tiers']['academic'] ?? -1 ) && 1 === (int) ( $mix['tiers']['international_media'] ?? -1 ) && 1 === (int) ( $mix['tiers']['social_primary'] ?? -1 ) && 1 === (int) ( $mix['tiers']['daily_news_outlet'] ?? -1 ) && 1 === (int) ( $mix['tiers']['archive'] ?? -1 ) && [] === array_diff( array_keys( (array) $mix['tiers'] ), $tiers_expected ) );

// ---------------------------------------------------------------------
// 3. Separate Round-1 search counter and approval-round accounting + export.
// ---------------------------------------------------------------------
rd_reset( [ 'presshub_ai_research_round_max_searches' => 0 ] );
$GLOBALS['POSTS_STORE'][79] = [ 'ID' => 79, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$GLOBALS['POST_META_STORE'][79] = [ '_presshub_research_article_date' => '2026-12-20' ];
$r1_step = 0;
$r1_run = $O::run( [
    'post_id' => 79, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Round 1 searches', 'topic_key' => 'roads',
], [ 'decide' => static function () use ( &$r1_step ) {
    $r1_step++;
    if ( $r1_step <= 2 ) {
        return [ 'decision' => 'continue', 'reason' => 'search archive', 'assignment' => [ 'tool' => 'archive_search', 'reason' => 'find', 'args' => [ 'query' => 'roads' ] ] ];
    }
    return [ 'decision' => 'ready', 'reason' => 'done' ];
} ] );
rd_check( 'Round 1 searches increment round1_searches and never consume/alter approval round_searches', is_array( $r1_run ) && 2 === (int) ( $r1_run['usage']['round1_searches'] ?? -1 ) && 0 === (int) ( $r1_run['usage']['round_searches'] ?? -1 ) && 2 === (int) ( $O::usage( 79, '2026-12-20', 1 )['round1_searches'] ?? -1 ) );

rd_reset();
$GLOBALS['POSTS_STORE'][80] = [ 'ID' => 80, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_content' => '' ];
$GLOBALS['POST_META_STORE'][80] = [];
$app_step = 0;
$app_run = $O::run( [
    'post_id' => 80, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Approval searches', 'topic_key' => 'roads', 'is_approval_round' => true,
], [ 'decide' => static function () use ( &$app_step ) {
    $app_step++;
    if ( $app_step <= 1 ) {
        return [ 'decision' => 'continue', 'reason' => 'search archive', 'assignment' => [ 'tool' => 'archive_search', 'reason' => 'find', 'args' => [ 'query' => 'roads' ] ] ];
    }
    return [ 'decision' => 'ready', 'reason' => 'done' ];
} ] );
rd_check( 'approval-round searches still increment round_searches and not round1_searches', is_array( $app_run ) && 1 === (int) ( $app_run['usage']['round_searches'] ?? -1 ) && 0 === (int) ( $app_run['usage']['round1_searches'] ?? -1 ) );

$export_has_field = false;
$export_item = null;
$GLOBALS['POST_META_STORE'][79] = [
    '_presshub_research_article_date' => '2026-12-20',
    $O::USAGE_META => [ 'article_turns' => 2, 'round' => 1, 'round_turns' => 2, 'round_searches' => 0, 'round1_searches' => 2, 'extra_turns' => 0, 'cost_article_usd' => 0.0 ],
];
if ( class_exists( 'PressHub_AI_Diagnostics_Export' ) && method_exists( 'PressHub_AI_Diagnostics_Export', 'collect_research_costs' ) ) {
    $ref = new ReflectionMethod( 'PressHub_AI_Diagnostics_Export', 'collect_research_costs' );
    $ref->setAccessible( true );
    $collected = $ref->invoke( null, [
        'from_local_sql' => '2026-12-20 00:00:00', 'to_local_sql' => '2026-12-20 23:59:59',
        'post_id' => 79, 'research_date' => '', 'post_ids' => [],
    ], [ 'post_ids' => [ 79 ] ] );
    $items = is_array( $collected ) ? ( (array) ( $collected['items'] ?? $collected ) ) : [];
    foreach ( $items as $item ) {
        if ( is_array( $item ) && 'article_usage' === ( $item['kind'] ?? '' ) && 79 === (int) ( $item['post_id'] ?? 0 ) ) {
            $export_item = $item;
        }
    }
    $export_has_field = is_array( $export_item ) && array_key_exists( 'round1_searches', $export_item ) && 2 === (int) ( $export_item['round1_searches'] ?? -1 ) && 0 === (int) ( $export_item['round_searches'] ?? -1 );
}
rd_check( 'research_costs export includes round1_searches beside approval round_searches', $export_has_field );

// ---------------------------------------------------------------------
// 4. Minimal orchestrator prompt, docs and Help updates.
// ---------------------------------------------------------------------
$prompt = $O::system_prompt();
rd_check( 'orchestrator prompt allows targeted gap-closing with source_tier/source_mix provenance', false !== strpos( $prompt, 'source_tier' ) && false !== strpos( $prompt, 'source_mix' ) && false !== stripos( $prompt, 'gap' ) && false !== stripos( $prompt, 'two tool turns' ) && false !== stripos( $prompt, 'cost' ) );
$docs = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/research-orchestrator.md' );
rd_check( 'research orchestrator docs record slice 1 behaviour (verified discovery merge, tiers, round1_searches)', false !== strpos( $docs, 'round1_searches' ) && false !== strpos( $docs, 'source_tier' ) && false !== strpos( $docs, 'merge_discovery_result' ) );
$help = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-help-admin.php' );
rd_check( 'Help text explains verified discovery merging and the separate Round-1 search counter', false !== strpos( $help, 'Round-1 discovery' ) && false !== stripos( $help, 'verified discovery' ) );

echo "ResearchOrchestratorDiscoveryTest: {$checks} checks, {$failures} failed.\n";
if ( 0 === $failures ) {
    echo "OK\n";
}
exit( $failures > 0 ? 1 : 0 );
