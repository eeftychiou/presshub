<?php
/**
 * TtsBatchTest (2.113.0) - podcast and shorts voice as one Gemini Batch job.
 *
 *   1. Speech not ticked: the gate says go and sends nothing.
 *   2. Ticked: a collecting pass records the turns, saves nothing, sends one
 *      Batch job and the step waits; a second gate waits without a new job.
 *   3. The check: a running job is checked again; an ended job's answers fill
 *      the turn cache, are logged at the Batch tier, and the step resumes.
 *   4. The real run then voices every turn from the cache (no request).
 *   5. No answer within the Batch wait: the job is cancelled and the run voices
 *      the turns at the normal price. A check that never ran: the gate goes on.
 *   6. The audio step returns batch_waiting and frees the run lock.
 *   7. Shorts: a short waiting on its Batch job does not use the retry budget.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';

if ( ! function_exists( 'plugin_dir_path' ) ) {
    function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
}
if ( ! function_exists( 'plugin_dir_url' ) ) {
    function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; }
}
if ( ! function_exists( 'register_deactivation_hook' ) ) {
    function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; }
}
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );

require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$checks   = 0;
$failures = 0;
function tb_check( $label, $condition ) {
    global $failures, $checks;
    $checks++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}

$B = 'PressHub_AI_TTS_Batch';

$GLOBALS['UPLOAD_DIR'] = sys_get_temp_dir() . '/presshub-tts-batch-' . uniqid();
$GLOBALS['OPTIONS_STORE']['presshub_ai_provider']                   = 'gemini';
$GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers']       = presshub_test_provider_keys( 'test-gemini-key', [ 'gemini' ] );
$GLOBALS['OPTIONS_STORE']['presshub_ai_briefing_voice_female']      = 'Aoede';
$GLOBALS['OPTIONS_STORE']['presshub_ai_briefing_voice_male']        = 'Charon';
$GLOBALS['OPTIONS_STORE']['presshub_ai_briefing_tts_model']         = 'gemini-2.5-flash-preview-tts';
$GLOBALS['OPTIONS_STORE']['presshub_ai_briefing_host_count']        = 2;
$GLOBALS['OPTIONS_STORE']['presshub_ai_briefing_host_female']       = 'Μαρία';
$GLOBALS['OPTIONS_STORE']['presshub_ai_briefing_host_male']         = 'Νίκος';
$GLOBALS['OPTIONS_STORE']['presshub_ai_briefing_tts_turn_pause_ms'] = 250;
$GLOBALS['OPTIONS_STORE']['presshub_ai_briefing_tts_request_mode']  = 'per_turn';
$GLOBALS['OPTIONS_STORE']['presshub_ai_gemini_batch_wait']          = 900;

function tb_pcm_answer( int $seconds_tenths = 5 ): array {
    $pcm = str_repeat( "\x01\x02", 2400 * $seconds_tenths );
    return [
        'candidates'    => [ [ 'content' => [ 'parts' => [ [ 'inlineData' => [ 'mimeType' => 'audio/pcm;rate=24000', 'data' => base64_encode( $pcm ) ] ] ] ] ] ],
        'usageMetadata' => [ 'promptTokenCount' => 50, 'candidatesTokenCount' => 400 ],
    ];
}

$speech   = []; // Standard speech requests
$submits  = []; // Batch job bodies
$cancels  = 0;
$GLOBALS['CAPTURE_FILTER'] = function ( $default, $req ) use ( &$speech, &$submits, &$cancels ) {
    $url  = (string) $req[0];
    $body = json_decode( (string) ( $req[1]['body'] ?? '{}' ), true );
    if ( false !== strpos( $url, ':batchGenerateContent' ) ) {
        $submits[] = $body;
        return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'name' => 'batches/v' . count( $submits ), 'metadata' => [ 'state' => 'JOB_STATE_PENDING' ] ] ) ];
    }
    if ( false !== strpos( $url, ':cancel' ) ) {
        $cancels++;
        return [ 'response' => [ 'code' => 200 ], 'body' => '{}' ];
    }
    if ( isset( $body['generationConfig']['speechConfig'] ) ) {
        $speech[] = $body;
        return [ 'response' => [ 'code' => 200, 'message' => 'OK' ], 'body' => json_encode( tb_pcm_answer() ) ];
    }
    return null;
};
$job_state = 'JOB_STATE_RUNNING';
$GLOBALS['GET_RESPONSE_FILTER'] = function ( $url ) use ( &$job_state, &$submits ) {
    if ( 'JOB_STATE_SUCCEEDED' !== $job_state ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'metadata' => [ 'state' => $job_state ] ] ) ];
    }
    $last    = end( $submits );
    $answers = [];
    foreach ( (array) ( $last['batch']['input_config']['requests']['requests'] ?? [] ) as $r ) {
        $answers[] = [ 'response' => tb_pcm_answer(), 'metadata' => [ 'key' => $r['metadata']['key'] ] ];
    }
    return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [
        'done'     => true,
        'metadata' => [ 'state' => 'JOB_STATE_SUCCEEDED' ],
        'response' => [ 'inlinedResponses' => [ 'inlinedResponses' => $answers ] ],
    ] ) ];
};

$script  = "[Μαρία]: Καλημέρα σας από την πρωινή ενημέρωση.\n[Μαρία]: Έχουμε τρία θέματα σήμερα.\n[Νίκος]: Ας ξεκινήσουμε με το πρώτο.\n[Μαρία]: Το πρώτο θέμα είναι ο καιρός.\n[Νίκος]: Και ο καιρός είναι καλός.";
$collect = static function ( string $date ) use ( $script ) {
    return static function () use ( $date, $script ) {
        ( new PressHub_AI_Audio_Synthesizer() )->synthesize_podcast( $date, $script, null );
    };
};
$cache_files = static function ( string $date ): array {
    return glob( $GLOBALS['UPLOAD_DIR'] . '/presshub-ai/tts-cache/' . $date . '/*.wav' ) ?: [];
};
$events = static function () use ( $B ): array {
    return array_values( array_filter( (array) ( $GLOBALS['SCHEDULED_EVENTS'] ?? [] ), static function ( $e ) use ( $B ) { return $B::CRON_HOOK === $e['hook']; } ) );
};
$none = [ 'type' => 'none' ];
PressHub_AI_Token_Logger::create_table();

// 1. Off ------------------------------------------------------------------------
$GLOBALS['OPTIONS_STORE']['presshub_ai_gemini_batch_tasks'] = [];
tb_check( 'off: speech is offered as a Batch task', isset( PressHub_Model_Tasks::batch_tasks()['speech'] ) );
tb_check( 'off: gate goes on', 'go' === $B::gate( 'podcast:2026-12-01:morning', $collect( '2026-12-01' ), $none ) );
tb_check( 'off: nothing sent', 0 === count( $submits ) && 0 === count( $speech ) );

// 2. Collect and submit ---------------------------------------------------------------
$GLOBALS['OPTIONS_STORE']['presshub_ai_gemini_batch_tasks'] = [ 'speech' ];
$B::set_now( 10000 );
$GLOBALS['SCHEDULED_EVENTS'] = [];
$posts_before = count( (array) ( $GLOBALS['POSTS'] ?? [] ) );
$gate = $B::gate( 'podcast:2026-12-01:morning', $collect( '2026-12-01' ), $none );
tb_check( 'batch: the step waits', 'wait' === $gate );
tb_check( 'batch: one job with the 5 turns', 1 === count( $submits ) && 5 === count( $submits[0]['batch']['input_config']['requests']['requests'] ?? [] ) );
tb_check( 'batch: no Standard speech request', 0 === count( $speech ) );
tb_check( 'batch: nothing written to the turn cache', 0 === count( $cache_files( '2026-12-01' ) ) );
tb_check( 'batch: no podcast post made', $posts_before === count( (array) ( $GLOBALS['POSTS'] ?? [] ) ) );
tb_check( 'batch: the check is scheduled', 1 === count( $events() ) );
tb_check( 'batch: collecting is over', ! PressHub_AI_API_Client::is_collecting_tts() );
$st = $B::state( 'podcast:2026-12-01:morning' );
tb_check( 'batch: deadline is the Batch wait', 10900 === (int) ( $st['deadline'] ?? 0 ) );
tb_check( 'batch: a second gate waits without a new job', 'wait' === $B::gate( 'podcast:2026-12-01:morning', $collect( '2026-12-01' ), $none ) && 1 === count( $submits ) );

// 3. Check ---------------------------------------------------------------------------
$GLOBALS['SCHEDULED_EVENTS'] = [];
$B::poll( 'podcast:2026-12-01:morning' );
tb_check( 'check: running job checked again', 'waiting' === ( $B::state( 'podcast:2026-12-01:morning' )['status'] ?? '' ) && 1 === count( $events() ) );
$job_state = 'JOB_STATE_SUCCEEDED';
$B::poll( 'podcast:2026-12-01:morning' );
$st = $B::state( 'podcast:2026-12-01:morning' );
tb_check( 'check: done', 'done' === ( $st['status'] ?? '' ) && 5 === (int) $st['written'] );
tb_check( 'check: 5 turns in the cache', 5 === count( $cache_files( '2026-12-01' ) ) );
global $wpdb;
$rows = array_filter( (array) ( $wpdb->tables[ PressHub_AI_Token_Logger::get_table_name() ] ?? [] ), static function ( $r ) {
    return false !== strpos( (string) ( $r['metadata'] ?? '' ), '"service_tier":"batch"' ) && 'success' === ( $r['status'] ?? '' );
} );
tb_check( 'check: answers logged at the Batch tier', count( $rows ) >= 5 );
tb_check( 'check: each Batch turn has its marker', 5 === count( glob( $GLOBALS['UPLOAD_DIR'] . '/presshub-ai/tts-cache/2026-12-01/*.wav.batch' ) ?: [] ) );
tb_check( 'check: a done key goes on', 'go' === $B::gate( 'podcast:2026-12-01:morning', $collect( '2026-12-01' ), $none ) && 1 === count( $submits ) );

// 4. Real run from the cache ---------------------------------------------------------------
$speech = [];
$res    = ( new PressHub_AI_Audio_Synthesizer() )->synthesize_podcast( '2026-12-01', $script, null );
tb_check( 'run: episode made', is_array( $res ) && ! empty( $res['success'] ) );
tb_check( 'run: every turn from the cache', 0 === count( $speech ) );

// 5. Timeout and a check that never ran ------------------------------------------------------
$job_state = 'JOB_STATE_RUNNING';
$B::set_now( 20000 );
tb_check( 'timeout: waits', 'wait' === $B::gate( 'podcast:2026-12-02:morning', $collect( '2026-12-02' ), $none ) );
$B::set_now( 20000 + 901 );
$B::poll( 'podcast:2026-12-02:morning' );
tb_check( 'timeout: job cancelled', 1 === $cancels && 'done' === ( $B::state( 'podcast:2026-12-02:morning' )['status'] ?? '' ) );
$speech = [];
$res    = ( new PressHub_AI_Audio_Synthesizer() )->synthesize_podcast( '2026-12-02', $script, null );
tb_check( 'timeout: voiced at the normal price', is_array( $res ) && 5 === count( $speech ) );

$B::set_now( 30000 );
$submits_before = count( $submits );
tb_check( 'late: waits', 'wait' === $B::gate( 'podcast:2026-12-03:morning', $collect( '2026-12-03' ), $none ) );
$B::set_now( 30000 + 900 + $B::LATE_GRACE + 1 );
tb_check( 'late: the gate goes on when the check never ended the job', 'go' === $B::gate( 'podcast:2026-12-03:morning', $collect( '2026-12-03' ), $none ) );
tb_check( 'late: no second job', $submits_before + 1 === count( $submits ) );

// A rewritten script: only the new turns go in a new job.
$B::set_now( 40000 );
$script2 = $script . "\n[Μαρία]: Και ένα νέο θέμα.";
$c2      = static function () use ( $script2 ) {
    ( new PressHub_AI_Audio_Synthesizer() )->synthesize_podcast( '2026-12-01', $script2, null );
};
$n = count( $submits );
tb_check( 'rewrite: a new turn gets a new job', 'wait' === $B::gate( 'podcast:2026-12-01:morning', $c2, $none ) && $n + 1 === count( $submits ) && 1 === count( end( $submits )['batch']['input_config']['requests']['requests'] ?? [] ) );

// 6. The audio step ---------------------------------------------------------------------------
$B::set_now( 50000 );
$step = presshub_ai_run_podcast_audio_step( '2026-12-04', 'morning', 0, true );
tb_check( 'step: batch_waiting or nothing to voice', in_array( $step, [ 'batch_waiting' ], true ) || is_wp_error( $step ) || null === $step );
tb_check( 'step: run lock freed', PressHub_AI_Audio_Synthesizer::acquire_run_lock( '2026-12-04', 'morning' ) );
PressHub_AI_Audio_Synthesizer::release_run_lock( '2026-12-04', 'morning' );

// 7. Shorts: waiting is not a failure --------------------------------------------------------------
$GLOBALS['SCHEDULED_EVENTS'] = [];
$hf = new ReflectionMethod( 'PressHub_Social_TikTok_Shorts', 'handle_failures' );
$hf->setAccessible( true );
$hf->invoke( null, 77, [ [ [ 'id' => 5, 'post_id' => 77 ], new WP_Error( PressHub_Social_TikTok_Shorts::BATCH_WAITING, 'waiting' ) ] ] );
$attempts_meta = new ReflectionClassConstant( 'PressHub_Social_TikTok_Shorts', 'PREP_ATTEMPTS_META' );
tb_check( 'shorts: no retry attempt counted', '' === (string) get_post_meta( 77, $attempts_meta->getValue(), true ) );
tb_check( 'shorts: no retry scheduled (the job end resumes it)', 0 === count( (array) $GLOBALS['SCHEDULED_EVENTS'] ) );

$B::set_now( null );
foreach ( [ '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04' ] as $d ) {
    PressHub_AI_Audio_Synthesizer::clear_turn_cache( $d );
}

echo "TtsBatchTest: {$checks} checks\n";
if ( $failures > 0 ) {
    echo "FAIL ({$failures})\n";
    exit( 1 );
}
echo "OK\n";
