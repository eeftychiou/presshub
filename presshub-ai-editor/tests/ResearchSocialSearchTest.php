<?php
/**
 * #565 (#554 slice 4): topic-scoped social search.
 *
 * Acceptance tests written before implementation (red first):
 *  - filtered social_monitor tool (keyword/topic, language, date) never marks posts used;
 *  - topic-chosen language/locale (no hard-coded Cyprus or lang:el) queue;
 *  - capability-gated worker queue claim/complete/fail + REST endpoints;
 *  - shared wait bound with Memory_Bridge::wait_for_research_recall();
 *  - offline worker continues cleanly and logs; cached results verified/tagged social_primary
 *    through the slice 1 discovery merge pipeline;
 *  - Help/settings wording documents the shared wait and topic social search.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) {
    function register_rest_route( $ns, $route, $args ) {
        $GLOBALS['REST_ROUTES'][ $ns . $route ] = $args;
        return true;
    }
}
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );

require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
require_once __DIR__ . '/settings-sections-helper.php';

$rs_failures = 0;
$rs_checks   = 0;
function rs_check( string $label, bool $ok ): void {
    global $rs_failures, $rs_checks;
    $rs_checks++;
    if ( ! $ok ) {
        $rs_failures++;
        echo "FAIL: {$label}\n";
    }
}

$SM  = 'PressHub_AI_Social_Monitor';
$MB  = 'PressHub_AI_Memory_Bridge';
$EV  = 'PressHub_AI_Research_Evidence';
$OR  = 'PressHub_AI_Research_Orchestrator';
if ( ! class_exists( $SM ) ) {
    echo "ResearchSocialSearchTest: Social_Monitor class missing.\n";
    exit( 1 );
}

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'upload_files', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();
PressHub_Social_Settings::get_instance()->register_settings();
PressHub_Settings_Registry::reset();
PressHub_Settings_Registry::ensure_registered();

$rs_t = strtotime( '2026-12-20 12:00:00 UTC' );
$rs_date = '2026-12-20';

function rs_post( string $id, string $platform, string $handle, string $url, string $text, int $created_ts, string $used_in = '' ): array {
    static $seq = 0;
    $seq++;
    return [
        'id' => $id, 'platform' => $platform, 'post_id' => (string) ( 1000 + $seq ), 'handle' => $handle,
        'author_name' => ucfirst( $handle ), 'source_name' => ucfirst( $handle ), 'url' => $url, 'text' => $text,
        'created_ts' => $created_ts, 'received_ts' => $created_ts, 'media_type' => 'none', 'duration_sec' => 0,
        'transcript' => '', 'media_failed' => '', 'used_in' => $used_in, 'local_requested' => 0,
    ];
}

function rs_evidence_filter() {
    return static function ( $existing, $req ) {
        [ $url, $args ] = $req;
        if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [
                [ 'title' => 'Road works web source', 'url' => 'https://93.184.216.34/web-road', 'snippet' => 'Road works snippet', 'score' => 2.8, 'date' => '2026-12-19', 'authority' => 3 ],
            ] ] ) ];
        }
        if ( 'https://api.deepseek.com/v1/tools/fetch' === $url ) {
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'url' => 'https://93.184.216.34/web-road', 'content' => 'Road works official page text for the story.' ] ) ];
        }
        return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
    };
}

$rs_log = sys_get_temp_dir() . '/presshub-research-social-search-test.log';
file_put_contents( $rs_log, '' );
PressHub_AI_Logger::set_log_file_path( $rs_log );

// =========================================================================
// A. Filtered social_monitor (keyword/topic, language, date), never used.
// =========================================================================
$has_search = method_exists( $SM, 'search' );
rs_check( 'Social_Monitor::search exists', $has_search );
$GLOBALS['OPTIONS_STORE'] = [
    'presshub_ai_briefing_sources' => [
        [ 'id' => 's1', 'name' => 'Official', 'url' => 'https://x.com/official', 'type' => 'social_x', 'enabled' => true ],
    ],
    'presshub_ai_social_monitor_enabled' => 1,
    'presshub_ai_social_monitor_posts' => [
        'x_1' => rs_post( 'x_1', 'x', 'official', 'https://x.com/official/status/1', 'Road works start on Monday, the ministry said.', strtotime( '2026-12-20 09:00:00 UTC' ) ),
        'x_2' => rs_post( 'x_2', 'x', 'old', 'https://x.com/old/status/2', 'Road works old post from earlier this week', strtotime( '2026-12-15 09:00:00 UTC' ) ),
        'x_3' => rs_post( 'x_3', 'x', 'greek', 'https://x.com/greek/status/3', 'Οδικά έργα ξεκινούν τη Δευτέρα, δήλωσε το υπουργείο.', strtotime( '2026-12-20 10:00:00 UTC' ) ),
        'x_4' => rs_post( 'x_4', 'x', 'turkish', 'https://x.com/turkish/status/4', 'Kıbrıs yol çalışması için hükümet açıkladı ve yeni önlemleri duyurdu.', strtotime( '2026-12-19 10:00:00 UTC' ) ),
        'x_5' => rs_post( 'x_5', 'x', 'other', 'https://x.com/other/status/5', 'Weather is sunny and warm today.', strtotime( '2026-12-20 11:00:00 UTC' ), '2026-12-20|morning' ),
    ],
];
$store_before = $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_posts'];
$has_args = method_exists( $OR, 'tools' ) && is_array( $OR::tools()['social_monitor'] ?? null );
$tool_posts = [];
if ( $has_args ) {
    try {
        $tool_posts = ( $OR::tools()['social_monitor']['call'] )( [ 'query' => 'road works', 'language' => 'en', 'since' => '2026-12-16' ], [ 'date' => $rs_date, 'topic_key' => 'roads' ] );
    } catch ( \Throwable $e ) {
        $tool_posts = [];
    }
}
$tool_ids = is_array( $tool_posts ) ? array_column( $tool_posts, 'id' ) : [];
rs_check( 'social_monitor tool passes args and filters by keyword+language+date', [ 'x_1' ] === array_values( array_intersect( $tool_ids, [ 'x_1', 'x_2', 'x_3', 'x_4' ] ) ) && ! in_array( 'x_2', $tool_ids, true ) && ! in_array( 'x_3', $tool_ids, true ) && ! in_array( 'x_5', $tool_ids, true ) );
rs_check( 'social_monitor tool never marks posts as used and leaves the store unchanged', $store_before === $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_posts'] && '' === ( $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_posts']['x_1']['used_in'] ?? 'x' ) && '2026-12-20|morning' === ( $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_posts']['x_5']['used_in'] ?? '' ) );
if ( $has_search ) {
    $by_query = $SM::search( [ 'keywords' => [ 'roadworks', 'road works' ] ] );
    $q_ids    = array_column( $by_query, 'id' );
    rs_check( 'search keywords (any term) matches road works posts only', in_array( 'x_1', $q_ids, true ) && in_array( 'x_2', $q_ids, true ) && ! in_array( 'x_5', $q_ids, true ) && ! in_array( 'x_3', $q_ids, true ) );
    $by_lang = $SM::search( [ 'language' => 'tr' ] );
    rs_check( 'search language filter detects Turkish post', [ 'x_4' ] === array_values( array_column( $by_lang, 'id' ) ) );
    $by_el = $SM::search( [ 'language' => 'el', 'query' => 'Οδικά έργα' ] );
    rs_check( 'search language+query filter finds Greek post', [ 'x_3' ] === array_values( array_column( $by_el, 'id' ) ) );
    $by_date = $SM::search( [ 'date' => '2026-12-20' ] );
    $d_ids   = array_column( $by_date, 'id' );
    rs_check( 'search date arg keeps only that UTC day', in_array( 'x_1', $d_ids, true ) && in_array( 'x_3', $d_ids, true ) && in_array( 'x_5', $d_ids, true ) && ! in_array( 'x_2', $d_ids, true ) && ! in_array( 'x_4', $d_ids, true ) );
    $by_range = $SM::search( [ 'since' => '2026-12-19', 'until' => '2026-12-19' ] );
    rs_check( 'search since/until range is inclusive UTC day bounds', [ 'x_4' ] === array_values( array_column( $by_range, 'id' ) ) );
    $limited = $SM::search( [ 'limit' => 2 ] );
    rs_check( 'search limit caps rows', 2 === count( $limited ) );
    rs_check( 'search leaves stored used_in and store byte-identical', $store_before === $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_posts'] );
    $search_desc = (string) ( $OR::tools()['social_monitor']['description'] ?? '' );
    rs_check( 'social_monitor tool description documents query/language/date args and no-used marking', false !== stripos( $search_desc, 'query' ) && false !== stripos( $search_desc, 'language' ) && false !== stripos( $search_desc, 'date' ) && false !== stripos( $search_desc, 'never mark' ) );
}

// =========================================================================
// B. Topic-chosen language/locale; queue, capability gating, claim/complete/fail.
// =========================================================================
$has_queue = method_exists( $SM, 'research_topic_search_args' ) && method_exists( $SM, 'queue_research_search' ) && method_exists( $SM, 'claim_research_search' ) && method_exists( $SM, 'complete_research_search' ) && method_exists( $SM, 'fail_research_search' ) && method_exists( $SM, 'research_search_results' );
rs_check( 'Social_Monitor research search queue methods exist', $has_queue && defined( $SM . '::RESEARCH_CAPABILITY' ) );
if ( $has_queue && defined( $SM . '::RESEARCH_CAPABILITY' ) ) {
    $cap = $SM::RESEARCH_CAPABILITY;
    rs_check( 'capability is the documented research_social_search name', 'research_social_search' === $cap );
    $tr_topic = [
        'slug' => 'roads', 'title' => 'Οδικά έργα', 'matched_entities' => [ 'Υπουργείο' ],
        'web_queries' => [ [ 'query' => 'Kıbrıs yol çalışması', 'language' => 'tr', 'localization' => 'tr-TR' ] ],
    ];
    $targs = $SM::research_topic_search_args( $tr_topic, $rs_date );
    rs_check( 'topic search args take the topic-chosen query/language/locale (no hard-coded lang:el or Cyprus)', 'Kıbrıs yol çalışması' === ( $targs['query'] ?? '' ) && 'tr' === ( $targs['language'] ?? '' ) && 'tr-TR' === ( $targs['locale'] ?? '' ) && false === stripos( (string) ( $targs['query'] ?? '' ), 'lang:el' ) && false === stripos( (string) ( $targs['query'] ?? '' ), 'cyprus' ) );
    rs_check( 'topic search args carry the 7-day date window ending on the run date', '2026-12-13' === ( $targs['since'] ?? '' ) && '2026-12-20' === ( $targs['until'] ?? '' ) );
    $override_topic = [
        'slug' => 'roads', 'title' => 'Roads', 'language' => 'en', 'locale' => 'en-GB',
        'web_queries' => [ [ 'query' => 'roads works', 'language' => 'el', 'localization' => 'el-CY' ] ],
    ];
    $oargs = $SM::research_topic_search_args( $override_topic, $rs_date );
    rs_check( 'explicit Orchestrator/topic language and locale win over query entry', 'en' === ( $oargs['language'] ?? '' ) && 'en-GB' === ( $oargs['locale'] ?? '' ) );

    $GLOBALS['OPTIONS_STORE'] = [ 'presshub_ai_social_monitor_research_queue' => [] ];
    $SM::set_now( $rs_t );
    rs_check( 'queue_research_search queues one job', true === $SM::queue_research_search( $rs_date, 'roads', $targs ) );
    $q = $SM::get_research_queue();
    $job = reset( $q );
    rs_check( 'queued job stores kind/date/slug/query/language/locale/window', is_array( $job ) && 'social_search' === ( $job['kind'] ?? '' ) && $rs_date === ( $job['date'] ?? '' ) && 'roads' === ( $job['slug'] ?? '' ) && 'tr' === ( $job['language'] ?? '' ) && 'tr-TR' === ( $job['locale'] ?? '' ) && '2026-12-13' === ( $job['since'] ?? '' ) && '2026-12-20' === ( $job['until'] ?? '' ) && 0 === (int) ( $job['attempts'] ?? -1 ) );
    $SM::queue_research_search( $rs_date, 'roads', $targs );
    rs_check( 're-queueing keeps a single job (idempotent)', 1 === count( $SM::get_research_queue() ) );

    rs_check( 'claim without the new capability returns no job', null === $SM::claim_research_search( [] ) );
    rs_check( 'claim with an older/unknown capability returns no job', null === $SM::claim_research_search( [ 'facebook_reels_api', 'tiktok_photo_slides', 'twitter_video', 'short_languages' ] ) );
    $q = $SM::get_research_queue();
    $job = reset( $q );
    rs_check( 'capability-less claims leave the job untouched', 0 === (int) ( $job['attempts'] ?? -1 ) && empty( $job['claimed_at'] ) );

    $claimed = $SM::claim_research_search( [ $cap ] );
    rs_check( 'claim with capability returns the job with its payload', is_array( $claimed ) && 'social_search' === ( $claimed['kind'] ?? '' ) && 1 === (int) ( $claimed['attempt'] ?? 0 ) && 'Kıbrıs yol çalışması' === ( $claimed['query'] ?? '' ) && 'tr' === ( $claimed['language'] ?? '' ) && 'tr-TR' === ( $claimed['locale'] ?? '' ) && isset( $claimed['id'] ) );
    rs_check( 'a claimed job is not handed out twice while in hand', null === $SM::claim_research_search( [ $cap ] ) );
    $job_id = is_array( $claimed ) ? (string) $claimed['id'] : '';

    $worker_posts = [
        [ 'platform' => 'x', 'id' => '1234500000000000001', 'handle' => 'official', 'author_name' => 'Official', 'url' => 'https://x.com/official/status/1234500000000000001', 'text' => 'Road works start on Monday, the ministry said.', 'created_at' => '2026-12-20T09:00:00.000Z' ],
        [ 'platform' => 'tiktok', 'id' => '7400000000000000001', 'handle' => 'police', 'author_name' => 'Police', 'url' => 'https://www.tiktok.com/@police/video/7400000000000000001', 'text' => 'Road works advisory for drivers.', 'created_at' => '2026-12-19T08:00:00Z' ],
    ];
    if ( '' !== $job_id ) {
        rs_check( 'complete rejects a stale attempt', false === $SM::complete_research_search( $job_id, $worker_posts, 9 ) );
        rs_check( 'complete with the right claim stores the results', true === $SM::complete_research_search( $job_id, $worker_posts, 1 ) );
        $stored = $SM::research_search_results( $rs_date, 'roads' );
        $by_ids = array_column( $stored, null, 'id' );
        rs_check( 'stored results are normalised worker posts with public links and no used marker', isset( $by_ids['x_1234500000000000001'], $by_ids['tiktok_7400000000000000001'] ) && 'x' === ( $by_ids['x_1234500000000000001']['platform'] ?? '' ) && strtotime( '2026-12-20 09:00:00 UTC' ) === (int) ( $by_ids['x_1234500000000000001']['created_ts'] ?? 0 ) && '' === (string) ( $by_ids['x_1234500000000000001']['used_in'] ?? 'x' ) && '' === (string) ( $by_ids['tiktok_7400000000000000001']['used_in'] ?? 'x' ) );
        rs_check( 'completed job is removed and re-queue after cached result adds no job', [] === $SM::get_research_queue() && true === $SM::queue_research_search( $rs_date, 'roads', $targs ) && [] === $SM::get_research_queue() );
        rs_check( 'async results do not touch the social monitor store', ! isset( $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_posts']['x_1234500000000000001'] ) );
        rs_check( 'research_search_results date/slug isolation', [] === $SM::research_search_results( $rs_date, 'other-topic' ) && [] === $SM::research_search_results( '2026-12-19', 'roads' ) );
    }

    // Fail path: requeue after retry delay; next claim increments attempt.
    $SM::queue_research_search( $rs_date, 'roads2', $targs );
    $cl2 = $SM::claim_research_search( [ $cap ] );
    $id2 = is_array( $cl2 ) ? (string) $cl2['id'] : '';
    rs_check( 'second job claimed for fail-path test', '' !== $id2 && 'roads2' === ( $cl2['slug'] ?? '' ) );
    if ( '' !== $id2 ) {
        rs_check( 'fail rejects a stale attempt', false === $SM::fail_research_search( $id2, 'boom', 7 ) );
        rs_check( 'fail with the right claim returns true and records the error', true === $SM::fail_research_search( $id2, 'browser offline', 1 ) );
        rs_check( 'a failed job is not handed out immediately (retry delay)', null === $SM::claim_research_search( [ $cap ] ) );
        $SM::set_now( $rs_t + 3600 );
        $cl3 = $SM::claim_research_search( [ $cap ] );
        rs_check( 'failed job is handed out again after the delay with attempt 2', is_array( $cl3 ) && 2 === (int) ( $cl3['attempt'] ?? 0 ) && 'roads2' === ( $cl3['slug'] ?? '' ) );
        $SM::set_now( $rs_t );
    }

    // REST endpoints + capability gating.
    $SM::queue_research_search( $rs_date, 'roads3', $targs );
    rs_check( 'rest claim without capability hands out nothing', method_exists( $SM, 'rest_research_search_claim' ) && [ 'enabled' => true, 'job' => null ] === $SM::rest_research_search_claim( [] ) );
    $rest_job = method_exists( $SM, 'rest_research_search_claim' ) ? $SM::rest_research_search_claim( [ 'capabilities' => [ $cap ] ] ) : null;
    rs_check( 'rest claim with capability hands out the job', is_array( $rest_job ) && is_array( $rest_job['job'] ?? null ) && 'social_search' === ( $rest_job['job']['kind'] ?? '' ) );
    if ( is_array( $rest_job ) && is_array( $rest_job['job'] ?? null ) ) {
        $rest_id = (string) $rest_job['job']['id'];
        $rest_ok = method_exists( $SM, 'rest_research_search_complete' ) ? $SM::rest_research_search_complete( [ 'id' => $rest_id, 'attempt' => 1, 'posts' => [ [ 'platform' => 'x', 'id' => '99', 'handle' => 'official', 'text' => 'Road works rest post', 'created_at' => '2026-12-20T09:00:00Z' ] ] ] ) : null;
        rs_check( 'rest complete stores posts and returns ok', is_array( $rest_ok ) && true === ( $rest_ok['ok'] ?? false ) && 1 === count( $SM::research_search_results( $rs_date, 'roads3' ) ) );
    }
    $SM::queue_research_search( $rs_date, 'roads4', $targs );
    $rest_job2 = method_exists( $SM, 'rest_research_search_claim' ) ? $SM::rest_research_search_claim( [ 'capabilities' => [ $cap ] ] ) : null;
    if ( is_array( $rest_job2 ) && is_array( $rest_job2['job'] ?? null ) ) {
        $rest_fail = method_exists( $SM, 'rest_research_search_fail' ) ? $SM::rest_research_search_fail( [ 'id' => (string) $rest_job2['job']['id'], 'attempt' => 1, 'error' => 'search failed' ] ) : null;
        rs_check( 'rest fail reports the error', is_array( $rest_fail ) && true === ( $rest_fail['ok'] ?? false ) );
    }
    $SM::register_routes();
    $ns = PressHub_Social_REST_Controller::REST_NAMESPACE;
    rs_check( 'worker REST routes are registered with the worker secret guard', isset( $GLOBALS['REST_ROUTES'][ $ns . '/worker/social-search/claim' ], $GLOBALS['REST_ROUTES'][ $ns . '/worker/social-search/complete' ], $GLOBALS['REST_ROUTES'][ $ns . '/worker/social-search/fail' ] ) && [ 'PressHub_Social_REST_Controller', 'verify_worker_secret' ] === $GLOBALS['REST_ROUTES'][ $ns . '/worker/social-search/claim' ]['permission_callback'] );
}

// =========================================================================
// C. Shared wait bound with memory recall (no extra wait on top), offline log.
// =========================================================================
$has_bg_wait = method_exists( $MB, 'wait_for_research_background' );
rs_check( 'Memory_Bridge::wait_for_research_background exists for the shared bound', $has_bg_wait );
if ( $has_bg_wait && $has_queue && defined( $SM . '::RESEARCH_CAPABILITY' ) ) {
    $cap = $SM::RESEARCH_CAPABILITY;
    $GLOBALS['OPTIONS_STORE'] = [
        'presshub_ai_memory_bridge_enabled' => 1,
        'presshub_ai_dossier_enabled' => 1,
        'presshub_ai_memory_bridge_queue' => [],
        'presshub_ai_memory_recall_research_' . $rs_date => [],
        'presshub_ai_social_monitor_research_queue' => [],
        'presshub_ai_social_search_' . $rs_date => [],
    ];
    file_put_contents( $rs_log, '' );
    $MB::set_now( $rs_t );
    $SM::set_now( $rs_t );
    $MB::queue_research_recall( $rs_date, 'roads', 'Road works memory question' );
    $SM::queue_research_search( $rs_date, 'roads', [ 'query' => 'Road works', 'language' => 'en', 'locale' => 'en-GB', 'since' => '2026-12-13', 'until' => $rs_date ] );
    $ticks = 0;
    $MB::set_sleeper( static function ( $seconds ) use ( $MB, $SM, $rs_t, &$ticks ): void {
        $ticks++;
        $MB::set_now( $rs_t + $ticks );
        $SM::set_now( $rs_t + $ticks );
    } );
    $m_missing = [];
    $s_missing = [];
    $ready = $MB::wait_for_research_background( $rs_date, [ 'roads' ], [ 'roads' ], 5, $m_missing, $s_missing );
    rs_check( 'shared wait uses one bound: both pending jobs wait 5 ticks total, not 10', false === $ready && 5 === $ticks && [ 'roads' ] === $m_missing && [ 'roads' ] === $s_missing );
    $log_text = (string) PressHub_AI_Logger::get_recent_logs();
    rs_check( 'shared wait timeout logs both the memory recall and the topic social search', false !== stripos( $log_text, 'memory recall was not ready' ) && false !== stripos( $log_text, 'social search was not ready' ) );

    // Both finish inside the shared bound: wait returns as soon as both are ready.
    $GLOBALS['OPTIONS_STORE']['presshub_ai_memory_bridge_queue'] = [];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_memory_recall_research_' . $rs_date] = [];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_research_queue'] = [];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_social_search_' . $rs_date] = [];
    $MB::set_now( $rs_t );
    $SM::set_now( $rs_t );
    $MB::queue_research_recall( $rs_date, 'roads', 'Road works memory question' );
    $SM::queue_research_search( $rs_date, 'roads', [ 'query' => 'Road works', 'language' => 'en', 'locale' => 'en-GB', 'since' => '2026-12-13', 'until' => $rs_date ] );
    $ticks = 0;
    $MB::set_sleeper( static function ( $seconds ) use ( $MB, $SM, $rs_t, $cap, &$ticks ): void {
        $ticks++;
        $now = $rs_t + $ticks;
        $MB::set_now( $now );
        $SM::set_now( $now );
        if ( 1 === $ticks ) {
            $sj = $SM::claim_research_search( [ $cap ] );
            if ( is_array( $sj ) ) {
                $SM::complete_research_search( (string) $sj['id'], [ [ 'platform' => 'x', 'id' => '777', 'handle' => 'official', 'text' => 'Road works done', 'created_at' => '2026-12-20T09:00:00Z' ] ], 1 );
            }
        }
        if ( 3 === $ticks ) {
            $mj = $MB::claim_next();
            if ( is_array( $mj ) ) {
                $MB::complete( (string) $mj['id'], [ 'memories' => [ [ 'id' => 'm1', 'text' => 'Road works memory', 'date' => '2026-12-19' ] ] ] );
            }
        }
    } );
    $m_missing = [];
    $s_missing = [];
    $ready2 = $MB::wait_for_research_background( $rs_date, [ 'roads' ], [ 'roads' ], 5, $m_missing, $s_missing );
    rs_check( 'shared wait returns when both ready (memory tick 3, social tick 1), not the full bound', true === $ready2 && 3 === $ticks && [] === $m_missing && [] === $s_missing );
    $MB::set_sleeper( null );
    $MB::set_now( null );
    $SM::set_now( null );

    // Incompatible online worker (heartbeat fresh, capability never advertised):
    // wait returns immediately in 0 ticks instead of sleeping the full bound.
    $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_research_queue'] = [];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_social_search_' . $rs_date] = [];
    $GLOBALS['OPTIONS_STORE']['presshub_social_worker_last_seen'] = $rs_t;
    delete_option( $SM::OPTION_RESEARCH_WORKER_SEEN );
    $MB::set_now( $rs_t );
    $SM::set_now( $rs_t );
    $SM::queue_research_search( $rs_date, 'roads', [ 'query' => 'Road works', 'language' => 'en', 'locale' => 'en-GB', 'since' => '2026-12-13', 'until' => $rs_date ] );
    $incompat_ticks = 0;
    $MB::set_sleeper( static function () use ( &$incompat_ticks ): void {
        $incompat_ticks++;
    } );
    $m_missing = [];
    $s_missing = [];
    $incompat_ready = $MB::wait_for_research_background( $rs_date, [], [ 'roads' ], 5, $m_missing, $s_missing );
    rs_check( 'incompatible online worker skips waiting (0 ticks) instead of sleeping full bound', true === $SM::research_search_worker_incompatible( $rs_t ) && false === $SM::research_search_pending( $rs_date, [ 'roads' ], $rs_t ) && false === $incompat_ready && 0 === $incompat_ticks && [ 'roads' ] === $s_missing );
    $SM::claim_research_search( [ $cap ] );
    rs_check( 'worker advertising research_social_search clears incompatible flag', false === $SM::research_search_worker_incompatible( $rs_t ) );
    $MB::set_sleeper( null );
    $MB::set_now( null );
    $SM::set_now( null );
    delete_option( 'presshub_social_worker_last_seen' );
    delete_option( $SM::OPTION_RESEARCH_WORKER_SEEN );
}

// =========================================================================
// D. Offline worker build completes cleanly + logged; cached worker results
//    verified/tagged social_primary through the slice 1 merge pipeline.
// =========================================================================
PressHub_AI_Research_Web_Fetch::set_resolver( static function ( $host ) { return [ '93.184.216.34' ]; } );
function rs_evidence_options(): array {
    return [
        'presshub_ai_configured_providers' => [
            [ 'id' => 'deepseek-main', 'type' => 'deepseek', 'name' => 'DeepSeek', 'enabled' => true, 'api_key' => 'sk-dsTESTKEY0000000000000000000000001', 'default_model' => 'deepseek-chat', 'available_models' => [ 'deepseek-chat' ] ],
        ],
        'presshub_ai_research_search_mode' => 'deepseek_search_api',
        'presshub_ai_research_search_provider' => 'deepseek-main',
        'presshub_ai_research_search_model' => '',
        'presshub_ai_research_max_queries_per_topic' => '3',
        'presshub_ai_research_max_sources_per_topic' => '3',
        'presshub_ai_research_deepseek_fetch_top' => '3',
        'presshub_ai_research_search_languages' => [ 'en' ],
        'presshub_ai_research_extra_search_languages' => 0,
        'presshub_ai_research_max_sources_per_website' => 6,
        'presshub_ai_research_min_source_languages' => 1,
        'presshub_ai_memory_bridge_enabled' => 0,
        'presshub_ai_social_monitor_research_queue' => [],
        'presshub_ai_social_search_2026-12-20' => [],
    ];
}
$GLOBALS['OPTIONS_STORE'] = rs_evidence_options();
$GLOBALS['CAPTURE_FILTER'] = rs_evidence_filter();
$GLOBALS['CAPTURED_REQUESTS'] = [];
$GLOBALS['GET_POSTS_RESULT'] = [];
$ev_topic = [
    'slug' => 'roads', 'title' => 'Road works', 'angle' => 'Road works start Monday', 'story_key' => 'road-works',
    'key_questions' => [ 'When do the road works start?' ],
    'web_queries' => [ [ 'query' => 'Road works start Monday', 'language' => 'en', 'localization' => 'en-GB' ] ],
    'hindsight_queries' => [], 'matched_dossier_keys' => [], 'matched_entities' => [ 'Road works' ], 'whats_new' => '',
];
if ( class_exists( $EV ) && method_exists( $EV, 'build' ) ) {
    file_put_contents( $rs_log, '' );
    $pack_off = $EV::build( $ev_topic, [ 'date' => $rs_date, 'wait_seconds' => 0 ] );
    rs_check( 'offline worker: evidence build still finishes with a pack', is_array( $pack_off ) && ! is_wp_error( $pack_off ) );
    if ( is_array( $pack_off ) ) {
        $social_refs = array_values( array_filter( array_column( (array) ( $pack_off['sources'] ?? [] ), 'ref' ), static function ( $r ) { return 0 === strpos( (string) $r, 'social:' ); } ) );
        rs_check( 'offline worker: pack has no social items and records the missing search', [] === $social_refs && in_array( 'roads', (array) ( $pack_off['social_search']['missing'] ?? [] ), true ) );
        $mq = $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_research_queue'] ?? [];
        rs_check( 'offline worker: the topic social search job is queued before Round 1', 1 === count( (array) $mq ) && is_array( reset( $mq ) ) && 'roads' === ( reset( $mq )['slug'] ?? '' ) );
    }
    $off_log = (string) PressHub_AI_Logger::get_recent_logs();
    rs_check( 'offline worker: the missing social search is logged', false !== stripos( $off_log, 'social search was not ready' ) );

    // Cached worker results go through the slice 1 discovery merge pipeline.
    if ( $has_queue && defined( $SM . '::RESEARCH_CAPABILITY' ) ) {
        $GLOBALS['OPTIONS_STORE'] = rs_evidence_options();
        $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_posts'] = [
            'x_1' => rs_post( 'x_1', 'x', 'official', 'https://x.com/official/status/1', 'Road works start on Monday.', strtotime( '2026-12-20 09:00:00 UTC' ) ),
        ];
        $SM::set_now( $rs_t );
        $SM::queue_research_search( $rs_date, 'roads', [ 'query' => 'Road works', 'language' => 'en', 'locale' => 'en-GB', 'since' => '2026-12-13', 'until' => $rs_date ] );
        $cj = $SM::claim_research_search( [ $SM::RESEARCH_CAPABILITY ] );
        if ( is_array( $cj ) ) {
            $SM::complete_research_search( (string) $cj['id'], [
                [ 'platform' => 'x', 'id' => '555', 'handle' => 'ministry', 'author_name' => 'Ministry', 'url' => 'https://x.com/ministry/status/555', 'text' => 'Road works start Monday on the main road, the ministry announced.', 'created_at' => '2026-12-20T09:30:00Z' ],
                [ 'platform' => 'x', 'id' => '556', 'handle' => 'weather', 'author_name' => 'Weather', 'url' => 'https://x.com/weather/status/556', 'text' => 'Sunny weather all weekend.', 'created_at' => '2026-12-20T09:40:00Z' ],
            ], 1 );
        }
        $SM::set_now( null );
        $store_snapshot = $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_posts'];
        $pack_on = $EV::build( $ev_topic, [ 'date' => $rs_date, 'wait_seconds' => 0 ] );
        rs_check( 'cached worker results: evidence build succeeds', is_array( $pack_on ) && ! is_wp_error( $pack_on ) );
        if ( is_array( $pack_on ) ) {
            $by_ref = array_column( (array) ( $pack_on['sources'] ?? [] ), null, 'ref' );
            $async_src = $by_ref['social:x_555'] ?? null;
            rs_check( 'cached worker result is merged as a citable social_post source', is_array( $async_src ) && 'social_post' === ( $async_src['source_type'] ?? '' ) && true === ( $async_src['citable'] ?? false ) && false !== strpos( (string) ( $async_src['content'] ?? '' ), 'Road works start Monday' ) );
            $verified_src = null;
            foreach ( (array) ( $pack_on['verified_sources'] ?? [] ) as $vs ) {
                if ( 'social:x_555' === ( $vs['ref'] ?? '' ) ) {
                    $verified_src = $vs;
                }
            }
            rs_check( 'slice 1 pipeline tags the verified result social_post / social_primary', is_array( $verified_src ) && 'social_post' === ( $verified_src['source_type'] ?? '' ) && 'social_primary' === $EV::source_tier( $verified_src ) && 'en' === ( $verified_src['language'] ?? '' ) );
            $cut_details = array_column( (array) ( $pack_on['cuts'] ?? [] ), 'detail' );
            rs_check( 'irrelevant worker result is dropped with a recorded cut', ! isset( $by_ref['social:x_556'] ) && in_array( 'not_relevant', $cut_details, true ) );
            rs_check( 'cached worker results never mark local monitor posts used', $store_snapshot === $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_posts'] && '' === ( $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_posts']['x_1']['used_in'] ?? 'x' ) );
        }
    }
}
PressHub_AI_Research_Web_Fetch::set_resolver( null );
$GLOBALS['CAPTURE_FILTER'] = null;

// =========================================================================
// E. Settings wording, Help and docs updated.
// =========================================================================
$entry = PressHub_Settings_Registry::get( 'presshub_ai_research_memory_wait_min' );
rs_check( 'shared wait setting label/help mentions memory recall and topic social search', is_array( $entry ) && false !== stripos( (string) ( $entry['label'] ?? '' ) . ' ' . (string) ( $entry['help'] ?? '' ), 'social search' ) && false !== stripos( (string) ( $entry['help'] ?? '' ), 'memory' ) );
$help_html = class_exists( 'PressHub_AI_Help_Admin' ) ? wp_strip_all_tags( PressHub_AI_Help_Admin::build_page() ) : '';
rs_check( 'Help explains topic social search, filtered social_monitor args and the shared wait', false !== stripos( $help_html, 'social search' ) && false !== stripos( $help_html, 'social_monitor' ) );
$docs = (string) @file_get_contents( dirname( __DIR__, 2 ) . '/docs/research-orchestrator.md' );
rs_check( 'research docs record slice 4 topic social search', false !== stripos( $docs, 'slice 4' ) && false !== stripos( $docs, 'social_search' ) && false !== stripos( $docs, 'research_social_search' ) );

PressHub_AI_Logger::set_log_file_path( null );
@unlink( $rs_log );

echo "ResearchSocialSearchTest: {$rs_checks} checks, {$rs_failures} failed.\n";
if ( 0 === $rs_failures ) {
    echo "OK\n";
}
exit( $rs_failures > 0 ? 1 : 0 );
