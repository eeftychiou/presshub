<?php
/**
 * RequestMethodTest (2.114.0) - Usage & logs and the generation records show
 * how each call was sent: Standard, Flex or Batch.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/../includes/class-provider-defaults.php';
require_once __DIR__ . '/../includes/class-provider-store.php';
require_once __DIR__ . '/../includes/class-token-logger.php';
require_once __DIR__ . '/../includes/class-cost-estimator.php';
require_once __DIR__ . '/../includes/class-tts-call-recorder.php';

$checks   = 0;
$failures = 0;
function rm_check( $label, $condition ) {
    global $failures, $checks;
    $checks++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}

$L = 'PressHub_AI_Token_Logger';

// 1. Method of a row's metadata.
rm_check( 'no metadata is Standard', 'standard' === $L::method_of( null ) && 'Standard' === $L::method_label( null ) );
rm_check( 'JSON batch', 'batch' === $L::method_of( '{"service_tier":"batch"}' ) && 'Batch' === $L::method_label( '{"service_tier":"batch"}' ) );
rm_check( 'flex', 'Flex' === $L::method_label( [ 'service_tier' => 'flex' ] ) );
rm_check( 'unknown tier is Standard', 'standard' === $L::method_of( [ 'service_tier' => 'priority' ] ) );
rm_check( 'fallback row', $L::method_fell_back( [ 'service_tier' => 'batch', 'batch_fallback' => 'timeout' ] )
    && false !== strpos( $L::method_label( [ 'service_tier' => 'batch', 'batch_fallback' => 'timeout' ] ), 'not served' ) );

// 2. The record's usage gets the method.
$L::log_llm_request( 'podcast_script', 'gemini', 'gemini-x', 10, 5, 100, 'success', null, [ 'service_tier' => 'flex' ] );
rm_check( 'last request: flex', 'flex' === ( $L::get_last_llm_request()['service_tier'] ?? '' ) );
$L::log_llm_request( 'podcast_script', 'openai', 'gpt-x', 10, 5, 100, 'success', null, [] );
rm_check( 'last request: standard', 'standard' === ( $L::get_last_llm_request()['service_tier'] ?? '' ) );

// 3. Usage & logs rows, the Method filter and the CSV.
global $wpdb;
$wpdb->tables = [];
$L::create_table();
$L::log_llm_request( 'a', 'gemini', 'm', 1, 1, 1, 'success', null, [ 'service_tier' => 'batch' ] );
$L::log_llm_request( 'a', 'gemini', 'm', 1, 1, 1, 'success', null, [ 'service_tier' => 'flex' ] );
$L::log_llm_request( 'a', 'gemini', 'm', 1, 1, 1, 'success', null, [] );
$L::log_llm_request( 'a', 'gemini', 'm', 0, 0, 1, 'error', 'Batch not available', [ 'service_tier' => 'batch', 'batch_fallback' => 'submit' ] );
$all = $L::get_logs( [ 'per_page' => 50 ] );
$methods = array_map( static function ( $i ) { return $i['method']; }, $all['items'] );
sort( $methods );
rm_check( 'rows carry the method', [ 'batch', 'batch', 'flex', 'standard' ] === $methods );
rm_check( 'rows carry a label', 1 === count( array_filter( $all['items'], static function ( $i ) { return ! empty( $i['method_fell_back'] ) && false !== strpos( $i['method_label'], 'not served' ); } ) ) );
$b = $L::get_logs( [ 'per_page' => 50, 'method' => 'batch' ] );
$s = $L::get_logs( [ 'per_page' => 50, 'method' => 'standard' ] );
rm_check( 'Method filter: Batch rows', 2 === count( $b['items'] ) );
rm_check( 'Method filter: Standard rows', 1 === count( $s['items'] ) && 'standard' === $s['items'][0]['method'] );
$csv = $L::export_csv( [] );
rm_check( 'CSV has a method column', false !== strpos( $csv, ',method' ) && false !== strpos( $csv, 'batch (not served)' ) );

// 4. TTS call entries.
$e = PressHub_AI_TTS_Call_Recorder::build_entry( [ 'phase' => 'request', 'text' => 'x' ] );
rm_check( 'TTS request is Standard', 'standard' === ( $e['service_tier'] ?? '' ) );
$e = PressHub_AI_TTS_Call_Recorder::build_entry( [ 'phase' => 'cache_hit', 'text' => 'x', 'service_tier' => 'batch' ] );
rm_check( 'TTS cache hit from Batch', 'batch' === ( $e['service_tier'] ?? '' ) );
$e = PressHub_AI_TTS_Call_Recorder::build_entry( [ 'phase' => 'cache_hit', 'text' => 'x', 'service_tier' => '' ] );
rm_check( 'TTS cache hit, earlier run', ! isset( $e['service_tier'] ) );

echo "RequestMethodTest: {$checks} checks\n";
if ( $failures > 0 ) {
    echo "FAIL ({$failures})\n";
    exit( 1 );
}
echo "OK\n";
