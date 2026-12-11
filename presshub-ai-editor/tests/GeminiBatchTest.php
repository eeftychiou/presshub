<?php
/**
 * Gemini Batch tier (2.112.0): the AI models setting, a ticked text call and a
 * ticked image sent as one-request Batch jobs, the wait that cancels the job
 * and falls back to Standard, and the half price and counts on Usage & logs.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/../includes/class-provider-defaults.php';
require_once __DIR__ . '/../includes/class-provider-store.php';
require_once __DIR__ . '/../includes/class-token-logger.php';
require_once __DIR__ . '/../includes/class-cost-estimator.php';
require_once __DIR__ . '/../includes/class-settings-storage.php';
require_once __DIR__ . '/../includes/class-model-tasks.php';
require_once __DIR__ . '/../includes/class-api-client.php';
require_once __DIR__ . '/../includes/class-gemini-batch.php';

function gb_check( bool $ok, string $what ): void {
    if ( ! $ok ) {
        throw new RuntimeException( 'FAILED: ' . $what );
    }
}

/** Fake clock advanced by the fake sleeper. */
$GLOBALS['GB_T'] = 1000.0;
PressHub_AI_Gemini_Batch::set_clock( static function () { return $GLOBALS['GB_T']; } );
PressHub_AI_Gemini_Batch::set_sleeper( static function ( int $s ) { $GLOBALS['GB_T'] += $s; } );

function gb_answer_text(): array {
    return [
        'candidates'    => [ [ 'content' => [ 'parts' => [ [ 'text' => 'batched ok' ] ] ] ] ],
        'usageMetadata' => [ 'promptTokenCount' => 1000000, 'candidatesTokenCount' => 100000 ],
    ];
}

function gb_reset(): void {
    global $wpdb;
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURED_GETS']     = [];
    unset( $GLOBALS['CAPTURE_FILTER'], $GLOBALS['GET_RESPONSE_FILTER'] );
    $wpdb->tables = [];
    PressHub_AI_Token_Logger::create_table();
}

/**
 * Serve batch submits, gets (after $polls checks) and plain Standard posts.
 *
 * @param array|null $answer The inline answer; null keeps the job running forever.
 */
function gb_serve( ?array $answer, int $polls = 2 ): void {
    $GLOBALS['GB_GETS'] = 0;
    $GLOBALS['CAPTURE_FILTER'] = function ( $pre, $req ) {
        $url = (string) $req[0];
        if ( false !== strpos( $url, ':batchGenerateContent' ) ) {
            return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'name' => 'batches/j1', 'metadata' => [ 'state' => 'JOB_STATE_PENDING' ] ] ) ];
        }
        if ( false !== strpos( $url, ':cancel' ) ) {
            return [ 'response' => [ 'code' => 200 ], 'body' => '{}' ];
        }
        if ( false !== strpos( $url, ':generateContent' ) ) {
            return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [
                'candidates'    => [ [ 'content' => [ 'parts' => [ [ 'text' => 'standard ok' ], [ 'inlineData' => [ 'mimeType' => 'image/png', 'data' => base64_encode( 'png-standard' ) ] ] ] ] ] ],
                'usageMetadata' => [ 'promptTokenCount' => 10, 'candidatesTokenCount' => 10 ],
            ] ) ];
        }
        return null;
    };
    $GLOBALS['GET_RESPONSE_FILTER'] = function ( $url ) use ( $answer, $polls ) {
        $GLOBALS['GB_GETS']++;
        if ( null === $answer || $GLOBALS['GB_GETS'] < $polls ) {
            return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'metadata' => [ 'state' => 'JOB_STATE_RUNNING' ] ] ) ];
        }
        return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [
            'done'     => true,
            'metadata' => [ 'state' => 'JOB_STATE_SUCCEEDED' ],
            'response' => [ 'inlinedResponses' => [ 'inlinedResponses' => [ [ 'response' => $answer, 'metadata' => [ 'key' => 'r' ] ] ] ] ],
        ] ) ];
    };
}

function gb_posts( string $needle ): array {
    return array_values( array_filter( $GLOBALS['CAPTURED_REQUESTS'], static function ( $r ) use ( $needle ) {
        return false !== strpos( (string) $r[0], $needle );
    } ) );
}

function gb_client(): PressHub_AI_API_Client {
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

function gb_rows(): array {
    global $wpdb;
    return array_values( $wpdb->tables[ PressHub_AI_Token_Logger::get_table_name() ] ?? [] );
}

echo 'Running GeminiBatchTest...' . PHP_EOL;

// 1. Settings.
gb_check( [] === PressHub_AI_Settings_Storage::get_gemini_batch_tasks(), 'default: no task on Batch' );
gb_check( 900 === PressHub_AI_Settings_Storage::get_gemini_batch_wait(), 'default wait 900 s' );
gb_check( 60 === PressHub_AI_Settings_Storage::sanitize_gemini_batch_wait( 5 ) && 3600 === PressHub_AI_Settings_Storage::sanitize_gemini_batch_wait( 99999 ), 'wait clamped to 60..3600' );
$batch_tasks = PressHub_Model_Tasks::batch_tasks();
gb_check( isset( $batch_tasks['image_generation'] ) && isset( $batch_tasks['social_copy'] ) && isset( $batch_tasks['speech'] ), 'text tasks, images and speech (2.113.0)' );
$want = array_values( array_intersect( array_keys( $batch_tasks ), [ 'image_generation', 'social_copy', 'speech' ] ) );
gb_check( $want === PressHub_AI_Settings_Storage::sanitize_gemini_batch_tasks( [ 'social_copy', 'speech', 'nope', 'image_generation' ] ), 'known ids only, table order' );
echo '  [1] Settings: OK' . PHP_EOL;

// 2. Not ticked: a plain Standard call, no batch.
gb_reset();
gb_serve( gb_answer_text() );
$out = gb_client()->call_provider( 'sys', 'user', false, [] );
gb_check( 'standard ok' === $out, 'unticked call answered on Standard' );
gb_check( 0 === count( gb_posts( ':batchGenerateContent' ) ), 'no batch job when unticked' );
echo '  [2] Off: OK' . PHP_EOL;

// 3. Ticked: one-request batch job, answer parsed as Standard, half price.
update_option( 'presshub_ai_gemini_batch_tasks', [ 'social_copy' ] );
update_option( 'presshub_ai_gemini_flex_tasks', [ 'social_copy' ] );
gb_reset();
gb_serve( gb_answer_text(), 2 );
$out = gb_client()->call_provider( 'sys', 'user', false, [] );
gb_check( 'batched ok' === $out, 'ticked call answered by the batch job: ' . var_export( $out, true ) );
$sub = gb_posts( ':batchGenerateContent' );
gb_check( 1 === count( $sub ), 'one batch submit' );
$sb  = json_decode( (string) $sub[0][1]['body'], true );
$req = $sb['batch']['input_config']['requests']['requests'][0]['request'] ?? [];
gb_check( isset( $req['contents'] ) && isset( $req['systemInstruction'] ) && ! isset( $req['serviceTier'] ), 'the same request body, no Flex field' );
gb_check( 'test-key' === ( $sub[0][1]['headers']['x-goog-api-key'] ?? '' ), 'client key in the header' );
$plain = array_filter( gb_posts( ':generateContent' ), static function ( $r ) { return false === strpos( (string) $r[0], 'batchGenerateContent' ); } );
gb_check( 0 === count( $plain ), 'served by Batch: no Standard request and no Flex attempt' );
$rows = gb_rows();
$last = end( $rows );
gb_check( 'success' === $last['status'] && false !== strpos( (string) $last['metadata'], '"service_tier":"batch"' ), 'logged as batch' );
$cost = PressHub_AI_Cost_Estimator::estimate( $last );
$full = PressHub_AI_Cost_Estimator::estimate( array_merge( $last, [ 'metadata' => null ] ) );
gb_check( 'batch' === $cost['tier'] && abs( $cost['usd'] - $full['usd'] / 2 ) < 0.00001, 'half price' );
echo '  [3] Batch served: OK' . PHP_EOL;

// 4. No answer within the wait: job cancelled, Standard retry, fallback row.
update_option( 'presshub_ai_gemini_batch_wait', 60 );
gb_reset();
gb_serve( null );
$t0  = $GLOBALS['GB_T'];
$out = gb_client()->call_provider( 'sys', 'user', false, [] );
gb_check( 'standard ok' === $out, 'falls back to Standard' );
gb_check( $GLOBALS['GB_T'] - $t0 <= 61, 'waited no longer than the Batch wait' );
gb_check( 1 === count( gb_posts( ':cancel' ) ), 'job cancelled' );
$fallback = array_values( array_filter( gb_rows(), static function ( $r ) { return 0 === strpos( (string) $r['error_message'], 'Batch not available' ); } ) );
gb_check( 1 === count( $fallback ) && false !== strpos( (string) $fallback[0]['metadata'], '"batch_fallback":"timeout"' ), 'fallback row' );
$stats = PressHub_AI_Token_Logger::get_summary_stats( '30d' );
gb_check( 1 === (int) $stats['batch_fallbacks'] && 0 === (int) $stats['batch_calls'], 'summary counts the fallback' );
echo '  [4] Wait ran out: OK' . PHP_EOL;

// 5. Submit refused: straight to Standard, no waiting.
gb_reset();
$GLOBALS['CAPTURE_FILTER'] = function ( $pre, $req ) {
    if ( false !== strpos( (string) $req[0], ':batchGenerateContent' ) ) {
        return [ 'response' => [ 'code' => 400 ], 'body' => json_encode( [ 'error' => [ 'message' => 'Batch is not supported for this model' ] ] ) ];
    }
    return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'candidates' => [ [ 'content' => [ 'parts' => [ [ 'text' => 'standard ok' ] ] ] ] ] ] ) ];
};
$t0  = $GLOBALS['GB_T'];
$out = gb_client()->call_provider( 'sys', 'user', false, [] );
gb_check( 'standard ok' === $out && $GLOBALS['GB_T'] === $t0, 'refused submit goes to Standard at once' );
$fallback = array_values( array_filter( gb_rows(), static function ( $r ) { return 0 === strpos( (string) $r['error_message'], 'Batch not available (HTTP 400: Batch is not supported' ); } ) );
gb_check( 1 === count( $fallback ), 'refusal reason logged' );
echo '  [5] Submit refused: OK' . PHP_EOL;

// 6. Someone waits on screen: never Batch.
gb_reset();
gb_serve( gb_answer_text() );
$client = gb_client();
$client->allow_flex = false;
gb_check( 'standard ok' === $client->call_provider( 'sys', 'user', false, [] ) && 0 === count( gb_posts( ':batchGenerateContent' ) ), 'allow_flex off keeps Standard' );
echo '  [6] On-screen calls: OK' . PHP_EOL;

// 7. Image generation ticked: the image comes from the batch job.
update_option( 'presshub_ai_gemini_batch_wait', 900 );
update_option( 'presshub_ai_gemini_batch_tasks', [ 'image_generation' ] );
$GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'] = [];
PressHub_AI_Provider_Store::save_provider( [ 'type' => 'gemini', 'name' => 'Gemini', 'api_key' => 'img-key', 'default_model' => 'gemini-3.1-flash-image', 'enabled' => true ] );
gb_reset();
gb_serve( [ 'candidates' => [ [ 'content' => [ 'parts' => [ [ 'inlineData' => [ 'mimeType' => 'image/png', 'data' => base64_encode( 'png-batch' ) ] ] ] ] ] ] ] );
$img_client = new PressHub_AI_API_Client( 'image_generation' );
if ( 'gemini' === $img_client->get_provider() ) {
    $img = ( new PressHub_AI_API_Client( 'coauthor' ) )->generate_featured_image( 'a quiet harbour', '9:16', 0 );
    $sub = gb_posts( ':batchGenerateContent' );
    gb_check( 1 === count( $sub ), 'image sent as a batch job' );
    $sb = json_decode( (string) $sub[0][1]['body'], true );
    gb_check( [ 'IMAGE' ] === ( $sb['batch']['input_config']['requests']['requests'][0]['request']['generationConfig']['responseModalities'] ?? null ), 'image request body kept' );
    $img_rows = array_values( array_filter( gb_rows(), static function ( $r ) { return 'generate_featured_image' === $r['action_trigger'] && 'success' === $r['status']; } ) );
    gb_check( 1 === count( $img_rows ) && false !== strpos( (string) $img_rows[0]['metadata'], '"service_tier":"batch"' ), 'image logged as batch' );
    $c = PressHub_AI_Cost_Estimator::estimate( $img_rows[0] );
    gb_check( 'batch' === $c['tier'], 'image at batch price' );
    echo '  [7] Image on Batch: OK' . PHP_EOL;
} else {
    echo '  [7] Image on Batch: skipped (no Gemini image provider in the stub site)' . PHP_EOL;
}

update_option( 'presshub_ai_gemini_batch_tasks', [] );
update_option( 'presshub_ai_gemini_flex_tasks', [] );
PressHub_AI_Gemini_Batch::set_clock( null );
PressHub_AI_Gemini_Batch::set_sleeper( null );
gb_reset();
echo 'GeminiBatchTest passed.' . PHP_EOL;
