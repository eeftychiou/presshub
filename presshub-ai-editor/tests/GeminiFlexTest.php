<?php
/**
 * Gemini Flex tier (2.92.0): the AI models setting, the Flex request with its
 * fall back to Standard, the logged tier, and the half price on Usage & logs.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/../includes/class-provider-defaults.php';
require_once __DIR__ . '/../includes/class-provider-store.php';
require_once __DIR__ . '/../includes/class-token-logger.php';
require_once __DIR__ . '/../includes/class-settings-storage.php';
require_once __DIR__ . '/../includes/class-model-tasks.php';
require_once __DIR__ . '/../includes/class-api-client.php';

// Issue #621: pin the log clock to the 2026 promo price period so these fixed
// cost expectations stay deterministic whatever the date is when the test runs
// (#498: Gemini 3.5/3.6 Flash prices rise on 2027-01-01, and rows are priced
// by their created_at date).
$GLOBALS['CURRENT_TEST_TIME'] = '2026-12-31 23:59:59';

function flex_check( bool $ok, string $what ): void {
    if ( ! $ok ) {
        throw new RuntimeException( 'FAILED: ' . $what );
    }
}

function flex_answer( array $usage = [] ): array {
    return [
        'response' => [ 'code' => 200 ],
        'body'     => json_encode( [
            'candidates'    => [ [ 'content' => [ 'parts' => [ [ 'text' => 'ok' ] ] ] ] ],
            'usageMetadata' => array_merge( [ 'promptTokenCount' => 1000000, 'candidatesTokenCount' => 100000 ], $usage ),
        ] ),
    ];
}

function flex_client(): PressHub_AI_API_Client {
    $client = new PressHub_AI_API_Client( [
        'type'          => 'gemini',
        'name'          => 'Gemini',
        'api_key'       => 'test-key',
        'model'         => 'gemini-3.5-flash',
        'default_model' => 'gemini-3.5-flash',
        'timeout'       => 60,
    ] );
    $client->set_action( 'social_story_tag' );
    return $client;
}

function flex_reset(): void {
    global $wpdb;
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    unset( $GLOBALS['CAPTURE_FILTER'] );
    delete_transient( PressHub_AI_API_Client::GEMINI_FLEX_UNSUPPORTED );
    $wpdb->tables = [];
    PressHub_AI_Token_Logger::create_table();
}

function flex_bodies(): array {
    $out = [];
    foreach ( $GLOBALS['CAPTURED_REQUESTS'] as $req ) {
        if ( false !== strpos( (string) $req[0], 'generativelanguage.googleapis.com' ) ) {
            $out[] = [ json_decode( (string) ( $req[1]['body'] ?? '{}' ), true ), (int) ( $req[1]['timeout'] ?? 0 ) ];
        }
    }
    return $out;
}

echo 'Running GeminiFlexTest...' . PHP_EOL;

// 1. Settings: known text tasks only, wait clamped, defaults.
flex_check( [] === PressHub_AI_Settings_Storage::get_gemini_flex_tasks(), 'default: no task on Flex' );
flex_check( 960 === PressHub_AI_Settings_Storage::get_gemini_flex_wait(), 'default wait 960 s' );
flex_check( [ 'briefing_text', 'social_copy' ] === PressHub_AI_Settings_Storage::sanitize_gemini_flex_tasks( [ 'social_copy', 'speech', 'nope', '', 'briefing_text' ] ), 'text tasks only, in table order' );
flex_check( 30 === PressHub_AI_Settings_Storage::sanitize_gemini_flex_wait( 5 ) && 1800 === PressHub_AI_Settings_Storage::sanitize_gemini_flex_wait( 5000 ), 'wait clamped to 30..1800' );
flex_check( ! isset( PressHub_Model_Tasks::flex_tasks()['speech'] ) && ! isset( PressHub_Model_Tasks::flex_tasks()['image_generation'] ), 'no Flex for speech or image' );
flex_check( 'briefing_podcast' === PressHub_Model_Tasks::task_of_call( 'briefing_podcast', 'podcast_script' ), 'module maps to its row' );
flex_check( 'social_copy' === PressHub_Model_Tasks::task_of_call( null, 'social_copy_facebook' ), 'Social calls map to Social copy' );
flex_check( '' === PressHub_Model_Tasks::task_of_call( null, 'url_extract' ) && '' === PressHub_Model_Tasks::task_of_call( 'tts', 'podcast_audio' ), 'other calls map to no row' );
flex_check( 'daily_dossier' === PressHub_Model_Tasks::task_of_call( 'briefing_text', 'daily_dossier' ) && 'briefing_text' === PressHub_Model_Tasks::task_of_call( 'briefing_text', 'briefing_generate' ), 'daily dossier has its own Flex choice; the brief keeps Briefing curator' );
flex_check( [ 'briefing_text', 'daily_dossier' ] === PressHub_AI_Settings_Storage::sanitize_gemini_flex_tasks( [ 'daily_dossier', 'briefing_text' ] ), 'daily dossier listed after Briefing curator' );
echo '  [1] Setting and task mapping: OK' . PHP_EOL;

// 2. Off: no tier field, normal timeout.
flex_reset();
$GLOBALS['CAPTURE_FILTER'] = function () { return flex_answer(); };
flex_check( 'ok' === flex_client()->call_provider( 'S', 'U', false, [] ), 'answer when off' );
$b = flex_bodies();
flex_check( 1 === count( $b ) && ! isset( $b[0][0]['serviceTier'] ) && 60 === $b[0][1], 'off: one Standard request with the task timeout' );
echo '  [2] Off by default: OK' . PHP_EOL;

// 2b. A client marked allow_flex = false stays on Standard even when ticked.
flex_reset();
update_option( 'presshub_ai_gemini_flex_tasks', [ 'social_copy' ] );
$GLOBALS['CAPTURE_FILTER'] = function () { return flex_answer(); };
$c             = flex_client();
$c->allow_flex = false;
flex_check( 'ok' === $c->call_provider( 'S', 'U', false, [] ), 'answer with Flex not allowed' );
$b = flex_bodies();
flex_check( 1 === count( $b ) && ! isset( $b[0][0]['serviceTier'] ), 'allow_flex false: Standard request only' );
update_option( 'presshub_ai_gemini_flex_tasks', [] );
echo '  [2b] Flex not allowed for the caller: OK' . PHP_EOL;

// 3. On: asks for Flex with the Flex wait; logs the served tier; half price.
flex_reset();
update_option( 'presshub_ai_gemini_flex_tasks', [ 'social_copy' ] );
update_option( 'presshub_ai_gemini_flex_wait', 240 );
$GLOBALS['CAPTURE_FILTER'] = function () { return flex_answer( [ 'serviceTier' => 'flex' ] ); };
flex_check( 'ok' === flex_client()->call_provider( 'S', 'U', false, [] ), 'answer on Flex' );
$b = flex_bodies();
flex_check( 1 === count( $b ) && 'flex' === ( $b[0][0]['serviceTier'] ?? '' ) && 240 === $b[0][1], 'Flex request with the Flex wait' );
$stats = PressHub_AI_Token_Logger::get_summary_stats( 'all' );
flex_check( 1 === $stats['flex_calls'] && 0 === $stats['flex_fallbacks'], 'one Flex call counted' );
// 3.5 Flash routes to 3.6 Flash: 1M in at $0.75 + 100k out at $3.75 = $1.125 Standard, $0.5625 on Flex (2026 rates pinned above).
flex_check( abs( $stats['cost_total'] - 0.5625 ) < 0.0001, 'Flex call at half price (got ' . $stats['cost_total'] . ')' );
flex_check( abs( $stats['flex_saved_usd'] - 0.5625 ) < 0.0001, 'saving shown' );
// A task that is not ticked stays on Standard.
$GLOBALS['CAPTURED_REQUESTS'] = [];
$other = flex_client();
$other->set_action( 'url_extract' );
$other->call_provider( 'S', 'U', false, [] );
$b = flex_bodies();
flex_check( ! isset( $b[0][0]['serviceTier'] ), 'unticked call on Standard' );
echo '  [3] Flex request, tier logged, half price: OK' . PHP_EOL;

// 4. Turned away (503 / timeout): sent again on Standard, both rows logged.
foreach ( [ 'busy' => [ 'response' => [ 'code' => 503 ], 'body' => '{"error":{"code":503,"message":"The system is currently at capacity"}}' ], 'timeout' => new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ] as $label => $first ) {
    flex_reset();
    $n = 0;
    $GLOBALS['CAPTURE_FILTER'] = function () use ( &$n, $first ) {
        return 0 === $n++ ? $first : flex_answer();
    };
    flex_check( 'ok' === flex_client()->call_provider( 'S', 'U', false, [] ), "$label: answer after the Standard retry" );
    $b = flex_bodies();
    flex_check( 2 === count( $b ) && 'flex' === $b[0][0]['serviceTier'] && ! isset( $b[1][0]['serviceTier'] ) && 60 === $b[1][1], "$label: Flex, then Standard with the task timeout" );
    $stats = PressHub_AI_Token_Logger::get_summary_stats( 'all' );
    flex_check( 0 === $stats['flex_calls'] && 1 === $stats['flex_fallbacks'], "$label: fallback counted" );
    flex_check( ( 'timeout' === $label ? 1 : 0 ) === $stats['flex_timeouts'], "$label: timeouts counted apart (possible double charge)" );
    flex_check( abs( $stats['cost_total'] - 1.125 ) < 0.0001, "$label: retry at the Standard price" );
    flex_check( false === get_transient( PressHub_AI_API_Client::GEMINI_FLEX_UNSUPPORTED ), "$label: Flex still tried next time" );
}
echo '  [4] Busy or slow Flex falls back to Standard: OK' . PHP_EOL;

// 5. Field refused (400 naming the tier): Standard now, and no Flex for a day.
flex_reset();
$n = 0;
$GLOBALS['CAPTURE_FILTER'] = function () use ( &$n ) {
    return 0 === $n++
        ? [ 'response' => [ 'code' => 400 ], 'body' => '{"error":{"code":400,"message":"Invalid JSON payload received. Unknown name \"serviceTier\": Cannot find field."}}' ]
        : flex_answer();
};
flex_check( 'ok' === flex_client()->call_provider( 'S', 'U', false, [] ), 'refused: answer on Standard' );
flex_check( false !== get_transient( PressHub_AI_API_Client::GEMINI_FLEX_UNSUPPORTED ), 'refused: Flex paused for a day' );
$GLOBALS['CAPTURED_REQUESTS'] = [];
flex_client()->call_provider( 'S', 'U', false, [] );
$b = flex_bodies();
flex_check( 1 === count( $b ) && ! isset( $b[0][0]['serviceTier'] ), 'refused: next call goes straight to Standard' );
// Another 400 is the caller's error, not a Flex refusal.
flex_check( null === PressHub_AI_API_Client::gemini_flex_turned_away( [ 'response' => [ 'code' => 400 ], 'body' => '{"error":{"message":"Request contains an invalid argument."}}' ] ), 'other 400 not a Flex refusal' );
echo '  [5] Refused field pauses Flex: OK' . PHP_EOL;

// 6. Tier metadata.
flex_check( [] === PressHub_AI_API_Client::gemini_tier_meta( [ 'usageMetadata' => [ 'serviceTier' => 'standard' ] ], 'flex' ), 'served on Standard: no tier, full price' );
flex_check( [ 'service_tier' => 'flex' ] === PressHub_AI_API_Client::gemini_tier_meta( [], 'flex' ), 'asked for Flex, response silent: flex' );
flex_check( [] === PressHub_AI_API_Client::gemini_tier_meta( [], '' ), 'Standard: nothing' );
$busy = PressHub_AI_API_Client::gemini_flex_turned_away( [ 'response' => [ 'code' => 503 ], 'body' => '{"error":{"code":503,"message":"The system is currently at capacity"}}' ] );
flex_check( 'busy' === $busy['kind'] && 'HTTP 503: The system is currently at capacity' === $busy['reason'], 'busy reason carries Google\'s message' );
echo '  [6] Tier metadata: OK' . PHP_EOL;

update_option( 'presshub_ai_gemini_flex_tasks', [] );
echo 'GeminiFlexTest: ALL TESTS PASSED! OK' . PHP_EOL;
