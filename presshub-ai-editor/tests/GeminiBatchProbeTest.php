<?php
/**
 * Batch speed test (2.107.0): three batch jobs are sent, checked by WP-Cron
 * with Google's own times, logged at half price, and shown in a table.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/../includes/class-provider-defaults.php';
require_once __DIR__ . '/../includes/class-provider-store.php';
require_once __DIR__ . '/../includes/class-token-logger.php';
require_once __DIR__ . '/../includes/class-cost-estimator.php';
require_once __DIR__ . '/../includes/class-settings-storage.php';
require_once __DIR__ . '/../includes/class-model-tasks.php';
require_once __DIR__ . '/../includes/class-api-client.php';
require_once __DIR__ . '/../includes/class-gemini-batch-probe.php';

function bp_check( bool $ok, string $what ): void {
    if ( ! $ok ) {
        throw new RuntimeException( 'FAILED: ' . $what );
    }
}

echo 'Running GeminiBatchProbeTest...' . PHP_EOL;

// 1. Parsing the shapes the docs show.
bp_check( 'JOB_STATE_RUNNING' === PressHub_AI_Gemini_Batch_Probe::state_of( [ 'metadata' => [ 'state' => 'JOB_STATE_RUNNING' ] ] ), 'state in operation metadata' );
bp_check( 'JOB_STATE_SUCCEEDED' === PressHub_AI_Gemini_Batch_Probe::state_of( [ 'state' => 'BATCH_STATE_SUCCEEDED' ] ), 'BATCH_STATE_ mapped to JOB_STATE_' );
bp_check( '' === PressHub_AI_Gemini_Batch_Probe::state_of( [] ), 'no state' );
$answer = [ 'response' => [ 'candidates' => [ [ 'content' => [ 'parts' => [ [ 'text' => 'Γεια' ] ] ] ] ] ] ];
bp_check( null !== PressHub_AI_Gemini_Batch_Probe::first_response( [ 'response' => [ 'inlinedResponses' => [ 'inlinedResponses' => [ $answer ] ] ] ] ), 'nested inlinedResponses' );
bp_check( null !== PressHub_AI_Gemini_Batch_Probe::first_response( [ 'dest' => [ 'inlinedResponses' => [ $answer ] ] ] ), 'dest.inlinedResponses' );
bp_check( 'text, 4 chars' === PressHub_AI_Gemini_Batch_Probe::describe_output( $answer['response'] ), 'text output described' );
bp_check( 0 === strpos( PressHub_AI_Gemini_Batch_Probe::describe_output( [ 'candidates' => [ [ 'content' => [ 'parts' => [ [ 'inlineData' => [ 'mimeType' => 'image/png', 'data' => base64_encode( str_repeat( 'x', 3000 ) ) ] ] ] ] ] ] ] ), 'image/png, ' ), 'image output described' );
bp_check( 60 === PressHub_AI_Gemini_Batch_Probe::next_delay( 120 ) && 300 === PressHub_AI_Gemini_Batch_Probe::next_delay( 7200 ) && 900 === PressHub_AI_Gemini_Batch_Probe::next_delay( 8 * 3600 ), 'checks back off' );
bp_check( '4 min 10 s' === PressHub_AI_Gemini_Batch_Probe::format_seconds( 250 ), 'duration format' );
echo '  [1] Parsing: OK' . PHP_EOL;

// 2. Cost: batch halves images and speech too; Standard rows unchanged.
$img      = [ 'action_trigger' => 'batch_probe', 'provider' => 'gemini', 'model' => 'gemini-3.1-flash-image', 'status' => 'success' ];
$full     = PressHub_AI_Cost_Estimator::estimate( $img );
$half     = PressHub_AI_Cost_Estimator::estimate( $img + [ 'metadata' => json_encode( [ 'service_tier' => 'batch' ] ) ] );
bp_check( $full['usd'] > 0 && abs( $half['usd'] - $full['usd'] / 2 ) < 0.000002 && 'batch' === $half['tier'] && $half['saved_usd'] > 0, 'batch image at half price' );
$tts      = [ 'action_trigger' => 'batch_probe', 'provider' => 'gemini', 'model' => 'gemini-2.5-flash-preview-tts', 'status' => 'success', 'metadata' => [ 'usage' => [ 'prompt_tokens' => 1000, 'output_tokens' => 100000 ] ] ];
$tts_full = PressHub_AI_Cost_Estimator::estimate( $tts );
$tts['metadata']['service_tier'] = 'batch';
$tts_half = PressHub_AI_Cost_Estimator::estimate( $tts );
bp_check( $tts_full['usd'] > 0 && abs( $tts_half['usd'] - $tts_full['usd'] / 2 ) < 0.000002 && 'batch' === $tts_half['tier'], 'batch speech at half price' );
$flex_img = PressHub_AI_Cost_Estimator::estimate( $img + [ 'metadata' => json_encode( [ 'service_tier' => 'flex' ] ) ] );
bp_check( 'flex' === $flex_img['tier'] || abs( $flex_img['usd'] - $full['usd'] / 2 ) < 0.000002, 'tier factor table applies' );
bp_check( 'Batch speed test' === PressHub_AI_Token_Logger::action_label( 'batch_probe' ), 'action label' );
echo '  [2] Cost: OK' . PHP_EOL;

// 3. A run: submit, poll, finish with Google's times.
$GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'] = [];
PressHub_AI_Provider_Store::save_provider( [ 'type' => 'gemini', 'name' => 'Gemini', 'api_key' => 'test-key', 'default_model' => 'gemini-3.8-flash', 'enabled' => true ] );
update_option( 'presshub_ai_briefing_tts_model', 'gemini-3.8-flash-tts' );
$reqs = PressHub_AI_Gemini_Batch_Probe::build_requests();
bp_check( is_array( $reqs['text'] ) && 'gemini-3.8-flash' === $reqs['text']['model'], 'text uses the curator model: ' . json_encode( $reqs['text'] ) );
bp_check( is_array( $reqs['speech'] ) && 'gemini-3.8-flash-tts' === $reqs['speech']['model'] && isset( $reqs['speech']['request']['generationConfig'] ), 'speech request built like a podcast turn: ' . json_encode( $reqs['speech'] ) );
bp_check( ! is_array( $reqs['image'] ) || '9:16' === $reqs['image']['request']['generationConfig']['imageConfig']['aspectRatio'], 'image is 9:16' );
update_option( 'presshub_ai_briefing_tts_model', 'tts-1' );
$other = PressHub_AI_Gemini_Batch_Probe::build_requests();
bp_check( 'The Speech model is not a Gemini model.' === $other['speech'], 'a non-Gemini speech model is skipped' );
// 2.107.1: an empty Speech model setting uses the Speech provider's default model and key.
$speech_id = PressHub_AI_Provider_Store::save_provider( [ 'type' => 'gemini', 'name' => 'Gemini Speech', 'api_key' => 'speech-key', 'default_model' => 'gemini-3.1-flash-tts-preview', 'enabled' => true ] );
$speech_id = is_array( $speech_id ) ? (string) ( $speech_id['id'] ?? '' ) : (string) $speech_id;
update_option( 'presshub_ai_briefing_podcast_tts_provider', $speech_id );
update_option( 'presshub_ai_briefing_tts_model', '' );
$prov = PressHub_AI_Gemini_Batch_Probe::build_requests();
bp_check( is_array( $prov['speech'] ) && 'gemini-3.1-flash-tts-preview' === $prov['speech']['model'] && 'speech-key' === $prov['speech']['key'], 'empty Speech setting uses the Speech provider default: ' . json_encode( $prov['speech'] ) );
bp_check( is_array( $prov['text'] ) && 'test-key' === $prov['text']['key'], 'text uses its own provider key' );
delete_option( 'presshub_ai_briefing_podcast_tts_provider' );
update_option( 'presshub_ai_briefing_tts_model', 'gemini-3.8-flash-tts' );
global $wpdb;
$wpdb->tables = [];
PressHub_AI_Token_Logger::create_table();
$GLOBALS['CAPTURED_REQUESTS'] = [];
$GLOBALS['SCHEDULED_EVENTS']  = [];
delete_option( PressHub_AI_Gemini_Batch_Probe::OPTION );
PressHub_AI_Gemini_Batch_Probe::set_now( 1700000000 );

$n = 0;
$GLOBALS['CAPTURE_FILTER'] = function ( $pre, $req ) use ( &$n ) {
    if ( false === strpos( (string) $req[0], ':batchGenerateContent' ) ) {
        return null;
    }
    $n++;
    return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'name' => 'batches/job' . $n, 'metadata' => [ 'state' => 'JOB_STATE_PENDING' ] ] ) ];
};
$run = PressHub_AI_Gemini_Batch_Probe::start();
$sent = array_filter( $GLOBALS['CAPTURED_REQUESTS'], static function ( $r ) { return false !== strpos( (string) $r[0], ':batchGenerateContent' ); } );
foreach ( $sent as $r ) {
    $b = json_decode( (string) $r[1]['body'], true );
    bp_check( isset( $b['batch']['input_config']['requests']['requests'][0]['request']['contents'] ), 'batch body shape' );
}
$submitted = array_filter( $run['jobs'], static function ( $j ) { return ! empty( $j['name'] ); } );
bp_check( count( $sent ) === count( $submitted ) && count( $submitted ) >= 2, 'each sent request became a job' );
foreach ( $run['jobs'] as $kind => $job ) {
    bp_check( in_array( $kind, PressHub_AI_Gemini_Batch_Probe::KINDS, true ), 'known kind' );
    bp_check( ! empty( $job['name'] ) || in_array( $job['state'], [ 'SKIPPED', 'SUBMIT_FAILED' ], true ), 'job sent or says why not' );
}
if ( count( $submitted ) > 0 ) {
    $sched = array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) { return PressHub_AI_Gemini_Batch_Probe::CRON_HOOK === $e['hook']; } );
    bp_check( 1 === count( $sched ), 'one check scheduled' );

    // Still running: stays open, rescheduled.
    $GLOBALS['GET_RESPONSE_FILTER'] = function () {
        return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'metadata' => [ 'state' => 'JOB_STATE_RUNNING' ] ] ) ];
    };
    PressHub_AI_Gemini_Batch_Probe::set_now( 1700000060 );
    unset( $GLOBALS['NEXT_SCHEDULED'] );
    PressHub_AI_Gemini_Batch_Probe::poll( $run['id'] );
    $stored = PressHub_AI_Gemini_Batch_Probe::runs()[0];
    foreach ( $submitted as $kind => $j ) {
        bp_check( 'JOB_STATE_RUNNING' === $stored['jobs'][ $kind ]['state'], 'running kept open' );
        bp_check( 0 === strpos( PressHub_AI_Gemini_Batch_Probe::cell( $stored['jobs'][ $kind ] ), 'Waiting, 1 min 0 s' ), 'waiting cell' );
    }

    // Done: Google's create and end times give the turnaround.
    $GLOBALS['GET_RESPONSE_FILTER'] = function () use ( $answer ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [
            'done'     => true,
            'metadata' => [ 'state' => 'JOB_STATE_SUCCEEDED', 'createTime' => gmdate( 'c', 1700000000 ), 'endTime' => gmdate( 'c', 1700000250 ) ],
            'response' => [ 'inlinedResponses' => [ 'inlinedResponses' => [ $answer + [ 'metadata' => [ 'key' => 'x' ] ] ] ] ],
        ] ) ];
    };
    PressHub_AI_Gemini_Batch_Probe::set_now( 1700000900 );
    $before = count( $wpdb->tables[ PressHub_AI_Token_Logger::get_table_name() ] ?? [] );
    PressHub_AI_Gemini_Batch_Probe::poll( $run['id'] );
    $stored = PressHub_AI_Gemini_Batch_Probe::runs()[0];
    foreach ( $submitted as $kind => $j ) {
        bp_check( 250 === $stored['jobs'][ $kind ]['seconds'] && ! empty( $stored['jobs'][ $kind ]['exact'] ), 'turnaround from Google times' );
        bp_check( 'Done in 4 min 10 s: text, 4 chars' === PressHub_AI_Gemini_Batch_Probe::cell( $stored['jobs'][ $kind ] ), 'done cell' );
    }
    $rows = $wpdb->tables[ PressHub_AI_Token_Logger::get_table_name() ] ?? [];
    bp_check( count( $rows ) - $before === count( $submitted ), 'one usage row per finished job' );
    $last = end( $rows );
    bp_check( 'batch_probe' === $last['action_trigger'] && false !== strpos( (string) $last['metadata'], '"service_tier":"batch"' ), 'logged as batch' );

    // Nothing open: no further check, and a second poll changes nothing.
    $GLOBALS['SCHEDULED_EVENTS'] = [];
    unset( $GLOBALS['NEXT_SCHEDULED'] );
    PressHub_AI_Gemini_Batch_Probe::poll( $run['id'] );
    bp_check( [] === $GLOBALS['SCHEDULED_EVENTS'], 'no check after the end' );
}
bp_check( false !== strpos( PressHub_AI_Gemini_Batch_Probe::render_panel(), 'Run a Batch speed test' ), 'panel renders' );
echo '  [3] Run: OK (' . count( $submitted ) . ' jobs in the stub site)' . PHP_EOL;

// 4. A failed submit says why and schedules nothing.
delete_option( PressHub_AI_Gemini_Batch_Probe::OPTION );
$GLOBALS['SCHEDULED_EVENTS'] = [];
unset( $GLOBALS['NEXT_SCHEDULED'] );
$GLOBALS['CAPTURE_FILTER'] = function ( $pre, $req ) {
    return false !== strpos( (string) $req[0], ':batchGenerateContent' ) ? [ 'response' => [ 'code' => 400 ], 'body' => json_encode( [ 'error' => [ 'message' => 'Batch not supported for this model' ] ] ) ] : null;
};
$run = PressHub_AI_Gemini_Batch_Probe::start();
foreach ( $run['jobs'] as $job ) {
    bp_check( in_array( $job['state'], [ 'SKIPPED', 'SUBMIT_FAILED' ], true ), 'failed submit recorded' );
    if ( 'SUBMIT_FAILED' === $job['state'] ) {
        bp_check( 'Not sent: Batch not supported for this model' === PressHub_AI_Gemini_Batch_Probe::cell( $job ), 'failed cell shows Google reason' );
    }
}
bp_check( [] === array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) { return PressHub_AI_Gemini_Batch_Probe::CRON_HOOK === $e['hook']; } ), 'nothing to check' );
echo '  [4] Failed submit: OK' . PHP_EOL;

PressHub_AI_Gemini_Batch_Probe::set_now( null );
unset( $GLOBALS['CAPTURE_FILTER'], $GLOBALS['GET_RESPONSE_FILTER'] );
echo 'GeminiBatchProbeTest passed.' . PHP_EOL;
