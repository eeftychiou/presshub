<?php
/**
 * #565 (#554 slice 4): topic-scoped social search — filtered social_monitor,
 * capability-gated worker topic social search job, shared wait with long-term
 * memory recall, offline worker fallback and settings/help/doc updates.
 *
 * Acceptance tests written before implementation (red first).
 */

if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) {
    function register_rest_route( $ns, $route, $args ) { $GLOBALS['REST_ROUTES'][ $ns . $route ] = $args; return true; }
}
if ( ! function_exists( 'delete_post_meta' ) ) { function delete_post_meta( $post_id, $key, $value = '' ) { unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] ); return true; } }
if ( ! function_exists( 'add_meta_box' ) ) { function add_meta_box( ...$a ) { return true; } }
if ( ! function_exists( 'get_users' ) ) {
    function get_users( $args = [] ) {
        $out = [];
        foreach ( (array) ( $GLOBALS['MOCK_USERS'] ?? [] ) as $u ) { if ( ! empty( $u->ID ) ) { $out[] = $u; } }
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
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
require_once __DIR__ . '/settings-sections-helper.php';

$failures = 0;
$checks   = 0;
function ss_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$SM = 'PressHub_AI_Social_Monitor';
$SS = 'PressHub_AI_Research_Social_Search';
$B  = 'PressHub_AI_Memory_Bridge';
$E  = 'PressHub_AI_Research_Evidence';
$O  = 'PressHub_AI_Research_Orchestrator';
$S  = 'PressHub_AI_Settings_Storage';

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();

$now  = strtotime( '2026-12-20 10:00:00 UTC' );
$date = '2026-12-20';

// =========================================================================
// 1. Filtered social_monitor (pure PHP, never marks posts used).
// =========================================================================
ss_check( 'social monitor exposes a filtered search method', class_exists( $SM ) && method_exists( $SM, 'search' ) );
if ( class_exists( $SM ) && method_exists( $SM, 'search' ) ) {
    $GLOBALS['OPTIONS_STORE'] = [
        'presshub_ai_social_monitor_posts' => [
            'x_1' => [ 'id' => 'x_1', 'platform' => 'x', 'handle' => 'roads_office', 'author_name' => 'Roads Office', 'url' => 'https://x.com/roads_office/status/1', 'text' => 'Νέες κυκλοφοριακές ρυθμίσεις στους δρόμους της Λευκωσίας από τη Δευτέρα.', 'created_ts' => strtotime( '2026-12-20 09:00:00 UTC' ), 'used_in' => '' ],
            'x_2' => [ 'id' => 'x_2', 'platform' => 'x', 'handle' => 'roads_en', 'author_name' => 'Roads EN', 'url' => 'https://x.com/roads_en/status/2', 'text' => 'New roads work start on Monday in Nicosia.', 'created_ts' => strtotime( '2026-12-19 09:00:00 UTC' ), 'used_in' => '' ],
            'x_3' => [ 'id' => 'x_3', 'platform' => 'x', 'handle' => 'weather', 'author_name' => 'Weather', 'url' => 'https://x.com/weather/status/3', 'text' => 'Ηλιοφάνεια αύριο σε όλη τη χώρα.', 'created_ts' => strtotime( '2026-12-20 08:00:00 UTC' ), 'used_in' => '' ],
            'tiktok_4' => [ 'id' => 'tiktok_4', 'platform' => 'tiktok', 'handle' => 'roads_tr', 'author_name' => 'Roads TR', 'url' => 'https://www.tiktok.com/@roads_tr/video/7400000000000000001', 'text' => 'Lefkoşa yollar trafik düzenlemesi', 'created_ts' => strtotime( '2026-12-18 09:00:00 UTC' ), 'used_in' => '2026-12-19|morning' ],
            'x_5' => [ 'id' => 'x_5', 'platform' => 'x', 'handle' => 'roads_old', 'author_name' => 'Roads Old', 'url' => 'https://x.com/roads_old/status/5', 'text' => 'Roads Nicosia old update.', 'created_ts' => strtotime( '2026-12-15 09:00:00 UTC' ), 'used_in' => '' ],
        ],
        'presshub_ai_social_monitor_max_posts_per_harvest' => 50,
    ];
    $before_store = get_option( 'presshub_ai_social_monitor_posts' );

    $greek = $SM::search( [ 'query' => 'δρόμους' ] );
    $greek_ids = array_column( $greek, 'id' );
    ss_check( 'keyword filter keeps matching Greek post and drops unrelated weather post', [ 'x_1' ] === $greek_ids );

    $english = $SM::search( [ 'query' => 'roads', 'language' => 'en' ] );
    ss_check( 'keyword + language filter returns only English matches', [ 'x_2', 'x_5' ] === array_column( $english, 'id' ) );

    $since = $SM::search( [ 'query' => 'roads' ] );
    ss_check( 'keyword search orders newest first', [ 'x_2', 'x_5' ] === array_column( $since, 'id' ) );

    $dated = $SM::search( [ 'date' => '2026-12-18' ] );
    ss_check( 'date filter keeps posts on or after the date (including used posts)', [ 'x_1', 'x_3', 'x_2', 'tiktok_4' ] === array_column( $dated, 'id' ) && in_array( 'tiktok_4', array_column( $dated, 'id' ), true ) && ! in_array( 'x_5', array_column( $dated, 'id' ), true ) );

    $until = $SM::search( [ 'until' => '2026-12-18' ] );
    ss_check( 'until filter keeps only posts up to that date', [ 'tiktok_4', 'x_5' ] === array_column( $until, 'id' ) );

    $lang_only = $SM::search( [ 'language' => 'tr' ] );
    ss_check( 'language-only filter detects Turkish text', [ 'tiktok_4' ] === array_column( $lang_only, 'id' ) );

    $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_max_posts_per_harvest'] = 1;
    $limited = $SM::search( [ 'query' => 'roads' ] );
    ss_check( 'result count is capped by the existing social monitor per-harvest setting', 1 === count( $limited ) && 'x_2' === ( $limited[0]['id'] ?? '' ) );
    $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_max_posts_per_harvest'] = 50;

    $SM::search( [ 'query' => 'roads', 'date' => '2026-12-18' ] );
    ss_check( 'filtered search never marks posts used or changes the stored option', $before_store === get_option( 'presshub_ai_social_monitor_posts' ) && '' === ( get_option( 'presshub_ai_social_monitor_posts' )['x_1']['used_in'] ?? 'x' ) && '2026-12-19|morning' === ( get_option( 'presshub_ai_social_monitor_posts' )['tiktok_4']['used_in'] ?? '' ) );

    $tools = class_exists( $O ) ? $O::tools() : [];
    $tool_result = isset( $tools['social_monitor']['call'] ) && is_callable( $tools['social_monitor']['call'] )
        ? call_user_func( $tools['social_monitor']['call'], [ 'query' => 'roads', 'language' => 'en', 'date' => '2026-12-19' ] )
        : null;
    ss_check( 'orchestrator social_monitor tool passes keyword, language and date args to the filter', is_array( $tool_result ) && [ 'x_2' ] === array_column( $tool_result, 'id' ) && false !== stripos( (string) ( $tools['social_monitor']['description'] ?? '' ), 'query' ) && false !== stripos( (string) ( $tools['social_monitor']['description'] ?? '' ), 'language' ) && false !== stripos( (string) ( $tools['social_monitor']['description'] ?? '' ), 'date' ) );
    ss_check( 'tool call leaves the stored posts untouched', $before_store === get_option( 'presshub_ai_social_monitor_posts' ) );
}

// =========================================================================
// 2. Topic social search job: queue, targets, capability claim, complete/fail.
// =========================================================================
ss_check( 'topic social search class exposes capability, queue, claim and complete API', class_exists( $SS ) && defined( $SS . '::CAPABILITY' ) && method_exists( $SS, 'queue_topic' ) && method_exists( $SS, 'claim_next' ) && method_exists( $SS, 'complete' ) && method_exists( $SS, 'fail' ) && method_exists( $SS, 'get_results' ) );
if ( class_exists( $SS ) ) {
    $SS::register_routes();
    $ns = PressHub_Social_REST_Controller::REST_NAMESPACE;
    ss_check( 'worker social search routes are registered with worker-secret auth', isset( $GLOBALS['REST_ROUTES'][ $ns . '/worker/social-search/claim' ], $GLOBALS['REST_ROUTES'][ $ns . '/worker/social-search/complete' ], $GLOBALS['REST_ROUTES'][ $ns . '/worker/social-search/fail' ] ) && [ 'PressHub_Social_REST_Controller', 'verify_worker_secret' ] === $GLOBALS['REST_ROUTES'][ $ns . '/worker/social-search/claim' ]['permission_callback'] );

    if ( method_exists( $SS, 'set_now' ) ) { $SS::set_now( $now ); }
    if ( $SS::CAPABILITY !== 'topic_social_search' ) {
        ss_check( 'worker capability name is topic_social_search', false );
    }
    $GLOBALS['OPTIONS_STORE'][ $SS::QUEUE_OPTION ] = [];
    $GLOBALS['OPTIONS_STORE'][ $SS::CACHE_PREFIX . $date ] = [];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_research_social_max_results'] = 6;
    $GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_max_age_hours'] = 24;

    $topic = [
        'slug' => 'roads', 'story_key' => 'roads', 'title' => 'Roads in Nicosia',
        'web_queries' => [
            [ 'query' => 'Nicosia road works', 'language' => 'en', 'localization' => 'en-GB' ],
            [ 'query' => 'Lefkoşa yollar trafik', 'language' => 'tr', 'reason' => '' ],
        ],
    ];
    $queued = $SS::queue_topic( $date, 'roads', $topic );
    $q = $SS::get_queue();
    $job_id = 'social:' . $date . ':roads';
    ss_check( 'queue_topic queues one topic social search job idempotently', true === $queued && isset( $q[ $job_id ] ) && true === $SS::queue_topic( $date, 'roads', $topic ) && 1 === count( $SS::get_queue() ) );

    $targets = $SS::build_targets( $topic['web_queries'], $date );
    $x_en = null; $x_tr = null; $tt_en = null;
    foreach ( $targets as $t ) {
        if ( 'x' === ( $t['platform'] ?? '' ) && 'en' === ( $t['language'] ?? '' ) ) { $x_en = $t; }
        if ( 'x' === ( $t['platform'] ?? '' ) && 'tr' === ( $t['language'] ?? '' ) ) { $x_tr = $t; }
        if ( 'tiktok' === ( $t['platform'] ?? '' ) && 'en' === ( $t['language'] ?? '' ) ) { $tt_en = $t; }
    }
    $decoded_en = is_array( $x_en ) ? rawurldecode( (string) $x_en['url'] ) : '';
    $decoded_tr = is_array( $x_tr ) ? rawurldecode( (string) $x_tr['url'] ) : '';
    $decoded_tt = is_array( $tt_en ) ? rawurldecode( (string) $tt_en['url'] ) : '';
    ss_check( 'X targets use the query language and locale from the topic (never a hardcoded lang:el/el-CY)', false !== strpos( $decoded_en, 'Nicosia road works' ) && false !== strpos( $decoded_en, 'lang:en' ) && false === strpos( $decoded_en, 'lang:el' ) && 'en-GB' === ( $x_en['locale'] ?? '' ) && false !== strpos( $decoded_tr, 'Lefkoşa yollar trafik' ) && false !== strpos( $decoded_tr, 'lang:tr' ) && 'tr-TR' === ( $x_tr['locale'] ?? '' ) );
    ss_check( 'TikTok target carries the topic query and language', false !== strpos( $decoded_tt, 'Nicosia road works' ) && false !== strpos( (string) $tt_en['url'], 'lang=en' ) && false === strpos( (string) $tt_en['url'], 'lang=el' ) );
    $job = $q[ $job_id ];
    ss_check( 'queued job carries chosen language, locale, queries and targets', 'en' === ( $job['language'] ?? '' ) && 'en-GB' === ( $job['locale'] ?? '' ) && 2 === count( (array) ( $job['queries'] ?? [] ) ) && count( $targets ) === count( (array) ( $job['targets'] ?? [] ) ) && $SS::JOB_KIND === ( $job['kind'] ?? '' ) );

    // Capability gating: a worker without the new capability never gets the job.
    $no_cap = $SS::rest_claim( [ 'capabilities' => [] ] );
    $wrong_cap = $SS::rest_claim( [ 'capabilities' => [ 'short_languages' ] ] );
    $still = $SS::get_queue();
    ss_check( 'claim without the topic_social_search capability returns no job and leaves it queued', null === ( $no_cap['job'] ?? null ) && null === ( $wrong_cap['job'] ?? null ) && isset( $still[ $job_id ] ) && 0 === (int) ( $still[ $job_id ]['attempts'] ?? 0 ) );

    $claimed = $SS::rest_claim( [ 'capabilities' => [ $SS::CAPABILITY ] ] );
    $cj = $claimed['job'] ?? null;
    ss_check( 'claim with the capability returns the job payload with attempt, targets and limits', is_array( $cj ) && $job_id === ( $cj['id'] ?? '' ) && $SS::JOB_KIND === ( $cj['kind'] ?? '' ) && 1 === (int) ( $cj['attempt'] ?? 0 ) && count( $targets ) === count( (array) ( $cj['targets'] ?? [] ) ) && 24 === (int) ( $cj['max_age_hours'] ?? 0 ) && 6 === (int) ( $cj['max_results'] ?? 0 ) );
    ss_check( 'a claimed job is not handed out twice while in hand', null === ( $SS::rest_claim( [ 'capabilities' => [ $SS::CAPABILITY ] ] )['job'] ?? null ) );

    // Complete: worker results are normalized/capped and stored in the topic cache.
    $GLOBALS['OPTIONS_STORE']['presshub_ai_research_social_max_results'] = 2;
    $done = $SS::rest_complete( [
        'id' => $job_id, 'attempt' => 1,
        'posts' => [
            [ 'platform' => 'x', 'id' => '777', 'handle' => 'roads_office', 'author_name' => 'Roads Office', 'url' => 'https://x.com/roads_office/status/777', 'text' => 'Nicosia road works update from the ministry.', 'created_at' => '2026-12-20T09:10:00Z', 'media' => [ 'type' => 'none' ] ],
            [ 'platform' => 'tiktok', 'id' => '7400000000000000777', 'handle' => 'roads_tr', 'author_name' => 'Roads TR', 'url' => 'https://www.tiktok.com/@roads_tr/video/7400000000000000777', 'text' => 'Lefkoşa yollar trafik açıklaması.', 'created_at' => '2026-12-20T09:05:00Z', 'media' => [ 'type' => 'video' ] ],
            [ 'platform' => 'x', 'id' => '778', 'handle' => 'roads_extra', 'author_name' => 'Extra', 'url' => 'https://x.com/roads_extra/status/778', 'text' => 'Nicosia road works third post over the cap.', 'created_at' => '2026-12-20T09:01:00Z' ],
            [ 'platform' => 'x', 'id' => '779', 'handle' => 'unsafe', 'author_name' => 'Unsafe', 'url' => 'http://127.0.0.1/bad', 'text' => 'Nicosia road works unsafe.', 'created_at' => '2026-12-20T09:00:00Z' ],
            [ 'platform' => 'x', 'id' => '780', 'handle' => 'empty', 'author_name' => 'Empty', 'url' => 'https://x.com/empty/status/780', 'text' => '   ', 'created_at' => '2026-12-20T09:00:00Z' ],
        ],
        'errors' => [],
    ] );
    $cached = $SS::get_results( $date, 'roads' );
    ss_check( 'complete stores a successful result, removes the job and reports ok', true === ( $done['ok'] ?? false ) && ! isset( $SS::get_queue()[ $job_id ] ) && true === $SS::has_result( $date, 'roads' ) );
    ss_check( 'stored worker results are normalized with public links and capped by the result setting', 2 === count( $cached ) && 'https://x.com/roads_office/status/777' === ( $cached[0]['url'] ?? '' ) && 'x' === ( $cached[0]['platform'] ?? '' ) && 'roads_office' === ( $cached[0]['handle'] ?? '' ) && strtotime( '2026-12-20T09:10:00Z' ) === (int) ( $cached[0]['created_ts'] ?? 0 ) && 'https://www.tiktok.com/@roads_tr/video/7400000000000000777' === ( $cached[1]['url'] ?? '' ) && ! in_array( 'unsafe', array_column( $cached, 'handle' ), true ) && ! in_array( 'empty', array_column( $cached, 'handle' ), true ) && ! in_array( 'roads_extra', array_column( $cached, 'handle' ), true ) );
    ss_check( 'complete cannot be called twice for the same claim', false === ( $SS::rest_complete( [ 'id' => $job_id, 'attempt' => 1, 'posts' => [] ] )['ok'] ?? true ) );

    // Fail: retried after the delay, dropped after MAX_ATTEMPTS and logged.
    $SS::queue_topic( $date, 'retry', [ 'slug' => 'retry', 'title' => 'Retry topic', 'web_queries' => [ [ 'query' => 'Retry roads', 'language' => 'en' ] ] ] );
    $SS::set_now( $now );
    $c1 = $SS::rest_claim( [ 'capabilities' => [ $SS::CAPABILITY ] ] );
    $f1 = $SS::rest_fail( [ 'id' => ( $c1['job']['id'] ?? '' ), 'attempt' => 1, 'error' => 'chrome unavailable' ] );
    ss_check( 'fail reports ok and waits before the next attempt', true === ( $f1['ok'] ?? false ) && null === ( $SS::rest_claim( [ 'capabilities' => [ $SS::CAPABILITY ] ] )['job'] ?? null ) );
    $SS::set_now( $now + $SS::RETRY_DELAY + 1 );
    $c2 = $SS::rest_claim( [ 'capabilities' => [ $SS::CAPABILITY ] ] );
    ss_check( 'failed job is handed out again after RETRY_DELAY with attempt 2', is_array( $c2['job'] ?? null ) && 2 === (int) $c2['job']['attempt'] );
    $SS::rest_fail( [ 'id' => ( $c2['job']['id'] ?? '' ), 'attempt' => 2, 'error' => 'chrome still unavailable' ] );
    $SS::set_now( $now );
    ss_check( 'job is dropped after MAX_ATTEMPTS and the failure is cached', ! isset( $SS::get_queue()[ 'social:' . $date . ':retry' ] ) && true === $SS::has_result( $date, 'retry' ) && [] === $SS::get_results( $date, 'retry' ) );

    // Never marks monitor posts as used.
    $monitor_before = get_option( 'presshub_ai_social_monitor_posts', null );
    $SS::queue_topic( $date, 'neutral', [ 'slug' => 'neutral', 'title' => 'Neutral', 'web_queries' => [ [ 'query' => 'Neutral topic', 'language' => 'en' ] ] ] );
    $SS::set_now( $now );
    $cn = $SS::rest_claim( [ 'capabilities' => [ $SS::CAPABILITY ] ] );
    $SS::rest_complete( [ 'id' => $cn['job']['id'] ?? '', 'attempt' => 1, 'posts' => [ [ 'platform' => 'x', 'id' => '888', 'handle' => 'neutral', 'url' => 'https://x.com/neutral/status/888', 'text' => 'Neutral topic statement.', 'created_at' => '2026-12-20T09:00:00Z' ] ] ] );
    ss_check( 'worker social search results never touch the social monitor store or mark posts used', $monitor_before === get_option( 'presshub_ai_social_monitor_posts', null ) );
    $SS::set_now( null );
    $GLOBALS['OPTIONS_STORE'][ $SS::CACHE_PREFIX . $date ] = [];
    $GLOBALS['OPTIONS_STORE'][ $SS::QUEUE_OPTION ] = [];
}

// =========================================================================
// 3. Shared wait with long-term memory recall, bounded once, offline fallback.
// =========================================================================
ss_check( 'memory bridge exposes a combined wait for memory recall and topic social search', class_exists( $B ) && method_exists( $B, 'wait_for_research_inputs' ) );
if ( class_exists( $SS ) && class_exists( $B ) && method_exists( $B, 'wait_for_research_inputs' ) ) {
    $SS::set_now( $now );
    $B::set_now( $now );
    update_option( 'presshub_ai_dossier_enabled', 1 );
    update_option( 'presshub_ai_memory_bridge_enabled', 1 );
    $GLOBALS['OPTIONS_STORE'][ $B::QUEUE_OPTION ] = [];
    $GLOBALS['OPTIONS_STORE'][ $B::RESEARCH_CACHE_PREFIX . $date ] = [];
    $GLOBALS['OPTIONS_STORE'][ $SS::QUEUE_OPTION ] = [];
    $GLOBALS['OPTIONS_STORE'][ $SS::CACHE_PREFIX . $date ] = [];

    $B::queue_research_recall( $date, 'roads', 'Παλιά κάλυψη δρόμων' );
    $SS::queue_topic( $date, 'roads', [ 'slug' => 'roads', 'title' => 'Roads', 'web_queries' => [ [ 'query' => 'Roads Nicosia', 'language' => 'en' ] ] ] );

    $tick = 0;
    $B::set_sleeper( static function ( $seconds ) use ( &$tick, $now, $B, $SS, $date ) {
        $tick++;
        $B::set_now( $now + $tick );
        $SS::set_now( $now + $tick );
        if ( 1 === $tick ) {
            // Worker fills both the memory recall and the topic social search in one tick.
            $mq = $B::get_queue();
            foreach ( $mq as $job ) {
                if ( 'recall' === ( $job['kind'] ?? '' ) && 'research' === ( $job['source'] ?? '' ) ) {
                    $B::claim_next();
                    $B::complete( (string) $job['id'], [ 'memories' => [ [ 'id' => 'm1', 'text' => 'Παλιά κάλυψη δρόμων', 'date' => '2026-12-01' ] ] ] );
                }
            }
            $claimed = $SS::rest_claim( [ 'capabilities' => [ $SS::CAPABILITY ] ] );
            if ( is_array( $claimed['job'] ?? null ) ) {
                $SS::rest_complete( [ 'id' => $claimed['job']['id'], 'attempt' => 1, 'posts' => [ [ 'platform' => 'x', 'id' => '999', 'handle' => 'roads', 'url' => 'https://x.com/roads/status/999', 'text' => 'Roads Nicosia statement.', 'created_at' => gmdate( 'c', $now ) ] ] ] );
            }
        }
    } );
    $mem_missing = [ 'x' ];
    $soc_missing = [ 'x' ];
    $ready = $B::wait_for_research_inputs( $date, [ 'roads' ], 'roads', 5, $mem_missing, $soc_missing );
    ss_check( 'shared wait returns once both memory recall and social search are ready', true === $ready && [] === $mem_missing && [] === $soc_missing && 1 === $tick && ! empty( $B::research_memories( $date, [ 'roads' ] ) ) && ! empty( $SS::get_results( $date, 'roads' ) ) );

    // Offline worker: one shared bound, both missing reported, both logged.
    $GLOBALS['OPTIONS_STORE'][ $B::QUEUE_OPTION ] = [];
    $GLOBALS['OPTIONS_STORE'][ $B::RESEARCH_CACHE_PREFIX . $date ] = [];
    $GLOBALS['OPTIONS_STORE'][ $SS::QUEUE_OPTION ] = [];
    $GLOBALS['OPTIONS_STORE'][ $SS::CACHE_PREFIX . $date ] = [];
    $B::set_now( $now );
    $SS::set_now( $now );
    $B::queue_research_recall( $date, 'slow', 'Αργό ερώτημα' );
    $SS::queue_topic( $date, 'slow', [ 'slug' => 'slow', 'title' => 'Slow', 'web_queries' => [ [ 'query' => 'Slow topic', 'language' => 'en' ] ] ] );
    $ticks = 0;
    $B::set_sleeper( static function ( $seconds ) use ( &$ticks, $now, $B, $SS ) {
        $ticks++;
        $B::set_now( $now + $ticks );
        $SS::set_now( $now + $ticks );
    } );
    $log_file = sys_get_temp_dir() . '/presshub-s4-' . uniqid() . '.log';
    @unlink( $log_file );
    PressHub_AI_Logger::set_log_file_path( $log_file );
    $mem_missing = [];
    $soc_missing = [];
    $ready = $B::wait_for_research_inputs( $date, [ 'slow' ], 'slow', 2, $mem_missing, $soc_missing );
    $log = (string) @file_get_contents( $log_file );
    @unlink( $log_file );
    PressHub_AI_Logger::set_log_file_path( null );
    ss_check( 'offline worker waits only the shared bound (2 ticks, not 4) and reports both missing inputs', false === $ready && 2 === $ticks && [ 'slow' ] === $mem_missing && [ 'slow' ] === $soc_missing );
    ss_check( 'offline/slow social search timeout is logged as a warning', false !== strpos( $log, 'social search' ) && false !== stripos( $log, 'not ready' ) );
    ss_check( 'offline worker leaves the social search job queued for a later claim', isset( $SS::get_queue()[ 'social:' . $date . ':slow' ] ) );
    $B::set_sleeper( null );
    $B::set_now( null );
    $SS::set_now( null );
}

// =========================================================================
// 4. Evidence build: worker results verified/tagged through Slice 1 pipeline.
// =========================================================================
if ( class_exists( $SS ) && class_exists( $E ) && class_exists( 'PressHub_AI_Web_Search' ) ) {
    $fetch = 'PressHub_AI_Research_Web_Fetch';
    $fetch::set_resolver( static function ( $host ) { return [ '93.184.216.34' ]; } );
    global $wpdb;
    $wpdb->tables['wp_presshub_ai_token_logs'] = [];
    $wpdb->tables['wp_presshub_ai_generation_records'] = [];
    $wpdb->auto_increments['wp_presshub_ai_token_logs'] = 0;
    $wpdb->auto_increments['wp_presshub_ai_generation_records'] = 0;
    $base_opts = [
        'presshub_ai_configured_providers' => [ [ 'id' => 'deepseek-main', 'type' => 'deepseek', 'name' => 'DeepSeek', 'enabled' => true, 'api_key' => 'test-deepseek-key-slice4', 'default_model' => 'deepseek-chat', 'available_models' => [ 'deepseek-chat' ] ] ],
        'presshub_ai_research_search_mode' => 'deepseek_search_api',
        'presshub_ai_research_search_provider' => 'deepseek-main',
        'presshub_ai_research_search_model' => 'deepseek-chat',
        'presshub_ai_research_search_languages' => [ 'el' ],
        'presshub_ai_research_extra_search_languages' => 0,
        'presshub_ai_research_max_queries_per_topic' => 1,
        'presshub_ai_research_max_sources_per_topic' => 6,
        'presshub_ai_research_max_sources_per_website' => 2,
        'presshub_ai_research_deepseek_fetch_top' => 0,
        'presshub_ai_research_min_source_languages' => 1,
        'presshub_ai_research_articles_enabled' => 1,
        'presshub_ai_research_memory_wait_min' => 10,
        'presshub_ai_research_social_max_results' => 6,
        'presshub_ai_social_monitor_max_age_hours' => 24,
        'presshub_ai_social_monitor_posts' => [],
        'presshub_ai_memory_bridge_enabled' => 0,
        'presshub_ai_dossier_enabled' => 0,
    ];
    $GLOBALS['OPTIONS_STORE'] = $base_opts;
    $GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><p>Page text for ' . (string) $url . ' about the story.</p></body></html>' ];
    };
    $GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
        [ $url, $args ] = $req;
        $body = json_decode( (string) ( $args['body'] ?? '' ), true );
        if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => [ [ 'title' => 'Web one', 'url' => 'https://93.184.216.40/web', 'snippet' => 'Web', 'score' => 3.0 ] ] ] ) ];
        }
        return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
    };
    $topic = [
        'slug' => 'roads', 'story_key' => 'roads', 'title' => 'Δοκιμή θέμα', 'angle' => 'Γωνία',
        'key_names' => [ 'el' => [ 'Δοκιμή θέμα' ], 'en' => [ 'Test topic' ] ],
        'key_questions' => [ 'Τι αλλάζει;' ],
        'web_queries' => [ [ 'query' => 'Δοκιμή θέμα', 'language' => 'el', 'reason' => '' ] ],
        'hindsight_queries' => [], 'matched_dossier_keys' => [], 'matched_entities' => [], 'whats_new' => '',
    ];
    $GLOBALS['OPTIONS_STORE'][ $SS::QUEUE_OPTION ] = [];
    $GLOBALS['OPTIONS_STORE'][ $SS::CACHE_PREFIX . $date ] = [];

    // 4a. Offline worker: build still finishes, no worker social items, warning logged.
    $B::set_now( $now );
    $SS::set_now( $now );
    $ticks = 0;
    $B::set_sleeper( static function ( $seconds ) use ( &$ticks, $now, $B, $SS ) {
        $ticks++;
        $B::set_now( $now + $ticks );
        $SS::set_now( $now + $ticks );
    } );
    $log_file = sys_get_temp_dir() . '/presshub-s4-build-' . uniqid() . '.log';
    @unlink( $log_file );
    PressHub_AI_Logger::set_log_file_path( $log_file );
    $offline_pack = $E::build( $topic, [ 'date' => $date, 'wait_seconds' => 2 ] );
    $log = (string) @file_get_contents( $log_file );
    @unlink( $log_file );
    PressHub_AI_Logger::set_log_file_path( null );
    $worker_social = [];
    if ( is_array( $offline_pack ) ) {
        foreach ( (array) ( $offline_pack['sources'] ?? [] ) as $src ) {
            if ( 'social_post' === ( $src['source_type'] ?? '' ) ) { $worker_social[] = $src; }
        }
    }
    ss_check( 'offline worker: evidence build finishes with the web source and no social items', is_array( $offline_pack ) && 1 === count( array_filter( (array) ( $offline_pack['sources'] ?? [] ), static function ( $s ) { return 'web' === ( $s['kind'] ?? '' ); } ) ) && [] === $worker_social );
    ss_check( 'offline worker: the social search wait and timeout are logged', 2 === $ticks && false !== strpos( $log, 'social search' ) && false !== stripos( $log, 'not ready' ) );
    $B::set_sleeper( null );

    // 4b. Worker completes during the wait; results become verified social_primary sources.
    $GLOBALS['OPTIONS_STORE'] = array_merge( $base_opts, [ $SS::QUEUE_OPTION => [], $SS::CACHE_PREFIX . $date => [] ] );
    $B::set_now( $now );
    $SS::set_now( $now );
    $ticks = 0;
    $B::set_sleeper( static function ( $seconds ) use ( &$ticks, $now, $B, $SS ) {
        $ticks++;
        $B::set_now( $now + $ticks );
        $SS::set_now( $now + $ticks );
        if ( 1 === $ticks ) {
            $claimed = $SS::rest_claim( [ 'capabilities' => [ $SS::CAPABILITY ] ] );
            if ( is_array( $claimed['job'] ?? null ) ) {
                $SS::rest_complete( [ 'id' => $claimed['job']['id'], 'attempt' => 1, 'posts' => [
                    [ 'platform' => 'x', 'id' => '555', 'handle' => 'official', 'author_name' => 'Official', 'url' => 'https://x.com/official/status/555', 'text' => 'Δοκιμή θέμα ανακοίνωση για το έργο από το υπουργείο.', 'created_at' => '2026-12-20T09:00:00Z' ],
                    [ 'platform' => 'x', 'id' => '556', 'handle' => 'weather', 'author_name' => 'Weather', 'url' => 'https://x.com/weather/status/556', 'text' => 'Unrelated weather chat about sunshine.', 'created_at' => '2026-12-20T09:00:00Z' ],
                ] ] );
            }
        }
    } );
    $worker_pack = $E::build( $topic, [ 'date' => $date, 'wait_seconds' => 2 ] );
    $B::set_sleeper( null );
    $B::set_now( null );
    $SS::set_now( null );
    $worker_src = null;
    if ( is_array( $worker_pack ) ) {
        foreach ( (array) ( $worker_pack['sources'] ?? [] ) as $src ) {
            if ( 'https://x.com/official/status/555' === ( $src['url'] ?? '' ) ) { $worker_src = $src; }
        }
    }
    $vurls = is_array( $worker_pack ) ? array_column( (array) ( $worker_pack['verified_sources'] ?? [] ), 'url' ) : [];
    $vrow = null;
    foreach ( (array) ( $worker_pack['verified_sources'] ?? [] ) as $vr ) {
        if ( 'https://x.com/official/status/555' === ( $vr['url'] ?? '' ) ) { $vrow = $vr; }
    }
    ss_check( 'worker results checked in during the shared wait reach the evidence pack verified as social_post', is_array( $worker_src ) && 'social_post' === ( $worker_src['source_type'] ?? '' ) && ! empty( $worker_src['citable'] ) && in_array( 'https://x.com/official/status/555', $vurls, true ) && is_array( $vrow ) && 'social_post' === ( $vrow['source_type'] ?? '' ) );
    ss_check( 'worker social sources are tagged social_primary through the source tier pipeline and counted in the source mix', is_array( $vrow ) && 'social_primary' === $E::source_tier( $vrow ) && 1 === (int) ( $worker_pack['source_mix']['tiers']['social_primary'] ?? 0 ) );
    ss_check( 'irrelevant worker results are dropped by the discovery verification pipeline', ! in_array( 'https://x.com/weather/status/556', $vurls, true ) && false === strpos( wp_json_encode( $worker_pack['sources'] ?? [] ), 'https://x.com/weather/status/556' ) );
    $fetch::set_resolver( null );
}

// =========================================================================
// 5. Settings gate: widened wait label/help, new result-count knob, Help, docs.
// =========================================================================
$reg = include dirname( __DIR__ ) . '/includes/settings-registry-data.php';
$wait_entry = $reg['presshub_ai_research_memory_wait_min'] ?? [];
$has_res_methods = method_exists( PressHub_AI_Settings_Storage::class, 'sanitize_research_social_max_results' ) && method_exists( PressHub_AI_Settings_Storage::class, 'get_research_social_max_results' );
ss_check( 'memory wait label/help widened to cover topic social search, same default and range', false !== stripos( (string) ( $wait_entry['label'] ?? '' ), 'memory and social' ) && false !== stripos( (string) ( $wait_entry['help'] ?? '' ), 'social search' ) && 10 === ( $wait_entry['default'] ?? null ) && 30 === PressHub_AI_Settings_Storage::sanitize_research_memory_wait_min( 99 ) && 0 === PressHub_AI_Settings_Storage::sanitize_research_memory_wait_min( -1 ) );
$res_entry = $reg['presshub_ai_research_social_max_results'] ?? [];
ss_check( 'new social result count setting registered with default/range and getter/sanitizer', is_array( $res_entry ) && 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_social_max_results', $res_entry ) && 6 === ( $res_entry['default'] ?? null ) && $has_res_methods && 6 === PressHub_AI_Settings_Storage::sanitize_research_social_max_results( 'abc' ) && 1 === PressHub_AI_Settings_Storage::sanitize_research_social_max_results( 0 ) && 20 === PressHub_AI_Settings_Storage::sanitize_research_social_max_results( 99 ) && 6 === PressHub_AI_Settings_Storage::get_research_social_max_results() );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_social_max_results'] = 15;
ss_check( 'new social result count getter returns stored value', $has_res_methods && 15 === PressHub_AI_Settings_Storage::get_research_social_max_results() );
$daily = presshub_test_render_section( 'daily-briefing' );
ss_check( 'settings render shows the widened wait field and the new result count field', false !== strpos( $daily, 'name="presshub_ai_research_memory_wait_min"' ) && false !== strpos( $daily, 'name="presshub_ai_research_social_max_results"' ) && false !== stripos( $daily, 'social search' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_social_max_results'] = 9;
$help_html = wp_strip_all_tags( PressHub_AI_Help_Admin::build_page() );
ss_check( 'Help explains topic social search, the shared wait bound and the result count from live settings', false !== stripos( $help_html, 'social search' ) && false !== stripos( $help_html, 'topic' ) && false !== strpos( $help_html, '9' ) && false !== stripos( $help_html, 'memory recall wait' ) );
$doc = (string) @file_get_contents( dirname( __DIR__, 2 ) . '/docs/research-orchestrator.md' );
ss_check( 'docs/research-orchestrator.md records slice 4 implementation', false !== stripos( $doc, 'slice 4' ) && false !== stripos( $doc, 'social search' ) && false !== stripos( $doc, 'topic_social_search' ) );
$worker_readme = (string) @file_get_contents( dirname( __DIR__, 2 ) . '/presshub-social-worker/README.md' );
$pkg = json_decode( (string) @file_get_contents( dirname( __DIR__, 2 ) . '/presshub-social-worker/package.json' ), true );
ss_check( 'worker README documents the topic social search job and worker version bumped', false !== stripos( $worker_readme, 'social-search' ) && false !== stripos( $worker_readme, 'topic_social_search' ) && ! empty( $pkg['version'] ) && version_compare( (string) $pkg['version'], '1.21.0', '>=' ) );

echo "\n" . ( $failures ? "FAILED: {$failures} of {$checks} checks\n" : "OK ({$checks} checks)\n" );
exit( $failures ? 1 : 0 );
