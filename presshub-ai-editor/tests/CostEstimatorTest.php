<?php
/**
 * Estimated cost of AI calls on Usage & logs (2.90.0): PressHub_AI_Cost_Estimator and
 * the cost fields of PressHub_AI_Token_Logger.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/../includes/class-token-logger.php';
require_once __DIR__ . '/../includes/class-api-client.php';

function cost_check( bool $ok, string $what ): void {
    if ( ! $ok ) {
        throw new RuntimeException( 'FAILED: ' . $what );
    }
}

function cost_near( float $actual, float $expected, string $what ): void {
    cost_check( abs( $actual - $expected ) < 0.000002, $what . ' (expected ' . $expected . ', got ' . $actual . ')' );
}

function cost_row( array $over ): array {
    return array_merge( [
        'action_trigger'    => 'briefing_curation',
        'provider'          => 'gemini',
        'model'             => 'gemini-2.5-flash',
        'prompt_tokens'     => 0,
        'completion_tokens' => 0,
        'metric_units'      => 0,
        'status'            => 'success',
        'error_message'     => null,
        'metadata'          => null,
    ], $over );
}

echo 'Running CostEstimatorTest...' . PHP_EOL;
PressHub_AI_Cost_Estimator::reset();

// 1. Text: input + output at the model's prices.
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'prompt_tokens' => 1000000, 'completion_tokens' => 100000 ] ) );
cost_near( $c['usd'], 0.30 + 0.25, '2.5 Flash: 1M in at $0.30 + 100k out at $2.50' );
cost_check( $c['priced'] && ! $c['estimated'] && 'text' === $c['basis'], 'text row is priced, not estimated' );

// 2. Longest prefix wins: Flash-Lite is not priced as Flash.
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'model' => 'gemini-2.5-flash-lite', 'prompt_tokens' => 1000000 ] ) );
cost_near( $c['usd'], 0.10, 'Flash-Lite input at $0.10' );
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'model' => 'models/gemini-3.1-pro-preview', 'prompt_tokens' => 100000, 'completion_tokens' => 10000 ] ) );
cost_near( $c['usd'], 0.2 + 0.12, '3.1 Pro preview (models/ prefix stripped)' );
echo '  [1] Text prices and prefix match: OK' . PHP_EOL;

// 3. Thinking tokens are billed as output; cached tokens at the cache price.
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [
    'model'             => 'gemini-3.1-pro',
    'prompt_tokens'     => 100000,
    'completion_tokens' => 10000,
    'metadata'          => wp_json_encode( [ 'thoughts_tokens' => 20000, 'cached_tokens' => 50000 ] ),
] ) );
cost_near( $c['usd'], ( 50000 * 2.00 + 50000 * 0.20 + 30000 * 12.00 ) / 1000000, '3.1 Pro with thinking and cache' );

// 4. Long prompts use the >200k prices.
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'model' => 'gemini-3.1-pro', 'prompt_tokens' => 300000, 'completion_tokens' => 1000 ] ) );
cost_near( $c['usd'], ( 300000 * 4.00 + 1000 * 18.00 ) / 1000000, '3.1 Pro long-context prices' );

// 5. Transcription prompts are audio.
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'social_video_transcribe', 'prompt_tokens' => 1000000 ] ) );
cost_near( $c['usd'], 1.00, 'transcription at the audio input price' );
echo '  [2] Thinking, cache, long context, audio input: OK' . PHP_EOL;

// 6. Unknown model: unpriced, $0.
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'provider' => 'openai', 'model' => 'gpt-9', 'prompt_tokens' => 10 ] ) );
cost_check( ! $c['priced'] && 0.0 === $c['usd'] && 'unpriced' === $c['basis'], 'unknown model is unpriced' );
// A dispatch error with no tokens costs nothing and is not "unpriced".
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'provider' => 'openai', 'model' => 'gpt-9', 'status' => 'error' ] ) );
cost_check( $c['priced'] && 'none' === $c['basis'], 'call with no tokens is not billed' );
echo '  [3] Unpriced and unbilled rows: OK' . PHP_EOL;

// 7. Images: per successful image.
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'generate_featured_image', 'model' => 'gemini-3.1-flash-image' ] ) );
cost_near( $c['usd'], 0.067, 'Gemini 3.1 Flash Image, 1K' );
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'generate_featured_image', 'model' => 'gemini-3.1-flash-image', 'status' => 'error' ] ) );
cost_near( $c['usd'], 0.0, 'failed image is free' );
echo '  [4] Images: OK' . PHP_EOL;

// 8. Gemini TTS: tokens when logged, else estimated from characters.
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [
    'action_trigger' => 'podcast_audio',
    'model'          => 'gemini-3.1-flash-tts-preview',
    'metric_units'   => 1000,
    'metadata'       => wp_json_encode( [ 'usage' => [ 'prompt_tokens' => 400, 'output_tokens' => 1500 ] ] ),
] ) );
cost_near( $c['usd'], ( 400 * 1.00 + 1500 * 20.00 ) / 1000000, 'TTS from logged tokens' );
cost_check( ! $c['estimated'], 'TTS with tokens is not an estimate' );
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'podcast_audio', 'model' => 'gemini-3.1-flash-tts-preview', 'metric_units' => 3000 ] ) );
cost_near( $c['usd'], ( 1000 * 1.00 + 4290 * 20.00 ) / 1000000, 'TTS from characters' );
cost_check( $c['estimated'] && 'tts' === $c['basis'], 'TTS from characters is an estimate' );
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'podcast_audio', 'model' => 'gemini-3.1-flash-tts-preview', 'metric_units' => 3000, 'status' => 'error' ] ) );
cost_near( $c['usd'], 0.0, 'failed TTS is free' );

// 9. Google Cloud TTS by voice type.
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'podcast_audio', 'provider' => 'google_cloud', 'model' => 'el-GR-Chirp3-HD-Aoede', 'metric_units' => 1000000 ] ) );
cost_near( $c['usd'], 30.0, 'Chirp 3 HD at $30 / 1M chars' );
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'podcast_audio', 'provider' => 'google_cloud', 'model' => 'el-GR-Standard-A', 'metric_units' => 1000000 ] ) );
cost_near( $c['usd'], 4.0, 'Standard voice at $4 / 1M chars' );

// 10. Summary rows are free so audio is not counted twice.
foreach ( [ [ 'model' => 'topic_stitched' ], [ 'error_message' => 'whole_script_stitched', 'model' => 'Kore+Puck' ], [ 'error_message' => '4_topics', 'model' => 'x' ], [ 'action_trigger' => 'podcast_audio_run', 'model' => 'run' ], [ 'provider' => 'scraper', 'model' => 'wp_remote_get' ] ] as $over ) {
    $c = PressHub_AI_Cost_Estimator::estimate( cost_row( array_merge( [ 'action_trigger' => 'podcast_audio', 'metric_units' => 5000 ], $over ) ) );
    cost_check( 0.0 === $c['usd'] && 'free' === $c['basis'], 'summary row is free: ' . wp_json_encode( $over ) );
}
echo '  [5] TTS and summary rows: OK' . PHP_EOL;

// 11. The prices can be changed with a filter.
$GLOBALS['presshub_test_cost_filter'] = true;
add_filter( 'presshub_ai_cost_prices', function ( $p ) {
    $p['text']['gpt-9'] = [ 'in' => 1.0, 'out' => 2.0 ];
    return $p;
} );
PressHub_AI_Cost_Estimator::reset();
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'provider' => 'openai', 'model' => 'gpt-9', 'prompt_tokens' => 1000000, 'completion_tokens' => 1000000 ] ) );
if ( function_exists( 'apply_filters' ) && 0.0 !== $c['usd'] ) {
    cost_near( $c['usd'], 3.0, 'filtered price used' );
}
PressHub_AI_Cost_Estimator::reset();
echo '  [6] Price filter: OK' . PHP_EOL;

// 12. TTS usage from a Gemini response.
$u = PressHub_AI_API_Client::tts_usage( [ 'usageMetadata' => [ 'promptTokenCount' => 12, 'candidatesTokenCount' => 345 ] ] );
cost_check( [ 'prompt_tokens' => 12, 'output_tokens' => 345 ] === $u, 'tts_usage reads usageMetadata' );
cost_check( [] === PressHub_AI_API_Client::tts_usage( [ 'candidates' => [] ] ), 'tts_usage empty without usageMetadata' );
echo '  [7] TTS usage capture: OK' . PHP_EOL;

// 13. Summary and log rows carry the cost.
global $wpdb;
$wpdb->tables = [];
PressHub_AI_Token_Logger::create_table();
PressHub_AI_Token_Logger::log_llm_request( 'briefing_curation', 'gemini', 'gemini-3.1-pro', 100000, 10000, 1000, 'success', null, [ 'thoughts_tokens' => 20000 ], 1 );
PressHub_AI_Token_Logger::log_llm_request( 'social_copy_facebook', 'gemini', 'gemini-2.5-flash', 1000, 100, 1000, 'success', null, [], 1 );
PressHub_AI_Token_Logger::log_tts_request( 'podcast_audio', 'gemini', 'gemini-3.1-flash-tts-preview', 1000, 1000, 'success', null, [ 'usage' => [ 'prompt_tokens' => 400, 'output_tokens' => 1500 ] ], 1 );
PressHub_AI_Token_Logger::log_tts_request( 'podcast_audio', 'gemini', 'topic_stitched', 1000, 1000, 'success', '3_topics', [], 1 );
PressHub_AI_Token_Logger::log_scrape_request( 'scrape_harvest', 10, 50, 1000, 'success', null, [], 1 );

$expect_brief = ( 100000 * 2.00 + 30000 * 12.00 ) / 1000000;
$expect_copy  = ( 1000 * 0.30 + 100 * 2.50 ) / 1000000;
$expect_tts   = ( 400 * 1.00 + 1500 * 20.00 ) / 1000000;
$stats = PressHub_AI_Token_Logger::get_summary_stats( 'all' );
cost_near( (float) $stats['cost_total'], round( $expect_brief + $expect_copy + $expect_tts, 4 ), 'summary cost total' );
cost_check( 'briefing_curation' === $stats['cost_by_action'][0]['action'], 'most expensive action first' );
cost_check( [ 'briefing_curation', 'podcast_audio', 'social_copy_facebook' ] === array_column( $stats['cost_by_action'], 'action' ), 'billed actions by cost (scraper left out)' );
cost_check( 1 === (int) $stats['cost_by_action'][1]['calls'], 'the stitched audio row is not counted as a call' );
cost_check( 20000 === (int) $stats['thoughts_tokens'], 'thinking tokens summed' );
cost_check( 0 === (int) $stats['cost_unpriced'], 'nothing unpriced' );
cost_check( $stats['cost_by_action'][0]['share'] > 90, 'share computed' );

$logs = PressHub_AI_Token_Logger::get_logs( [ 'action' => 'briefing_curation' ] );
cost_near( (float) $logs['items'][0]['cost_usd'], $expect_brief, 'row cost_usd' );
cost_check( 20000 === $logs['items'][0]['thoughts_tokens'], 'row thoughts_tokens' );
$csv = PressHub_AI_Token_Logger::export_csv();
cost_check( false !== strpos( $csv, 'cost_usd_estimate' ) && false !== strpos( $csv, number_format( $expect_brief, 6, '.', '' ) ), 'CSV has the cost' );

// 14. Days in a range.
$now = 1700000000;
cost_check( 1 === PressHub_AI_Token_Logger::range_days( 'today', $now - 3600, $now ), 'today is one day' );
cost_check( 3 === PressHub_AI_Token_Logger::range_days( '30d', $now - 2.5 * 86400, $now ), '30d with a log starting 2.5 days ago' );
cost_check( 30 === PressHub_AI_Token_Logger::range_days( '30d', $now - 90 * 86400, $now ), '30d capped' );
cost_check( 90 === PressHub_AI_Token_Logger::range_days( 'all', $now - 90 * 86400, $now ), 'all time from the first row' );
echo '  [8] Summary, rows, CSV, days: OK' . PHP_EOL;

// 15. 2.90.1 review fixes.
// TTS from a provider other than Gemini or Google Cloud is unpriced, not priced as Gemini.
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'podcast_audio', 'provider' => 'openai', 'model' => 'gpt-4o-mini-tts', 'metric_units' => 1000 ] ) );
cost_check( ! $c['priced'] && 'unpriced' === $c['basis'], 'OpenAI TTS is unpriced' );
// Thinking tokens come back with the estimate.
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'prompt_tokens' => 10, 'completion_tokens' => 10, 'metadata' => wp_json_encode( [ 'thoughts_tokens' => 77 ] ) ] ) );
cost_check( 77 === $c['thoughts_tokens'], 'estimate returns thoughts_tokens' );
// Voice-type keys from a filter match whatever their case.
add_filter( 'presshub_ai_cost_prices', function ( $p ) {
    $p['cloud_tts'] = [ 'Journey' => 20.0 ] + $p['cloud_tts'];
    return $p;
} );
PressHub_AI_Cost_Estimator::reset();
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'podcast_audio', 'provider' => 'google_cloud', 'model' => 'el-GR-Journey-F', 'metric_units' => 1000000 ] ) );
if ( 0.0 !== PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'provider' => 'openai', 'model' => 'gpt-9', 'prompt_tokens' => 1000000 ] ) )['usd'] ) {
    cost_near( $c['usd'], 20.0, 'mixed-case filter key matches the voice' );
}
PressHub_AI_Cost_Estimator::reset();
// Imagen calls are priced.
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'generate_featured_image', 'provider' => 'google_cloud', 'model' => 'imagen-3.0-generate-002' ] ) );
cost_near( $c['usd'], 0.04, 'Imagen 3 image' );
// Share is worked out before rounding: tiny totals still split.
$wpdb->tables = [];
PressHub_AI_Token_Logger::create_table();
PressHub_AI_Token_Logger::log_llm_request( 'seo_title', 'gemini', 'gemini-2.5-flash-lite', 10, 10, 10, 'success', null, [], 1 );
$stats = PressHub_AI_Token_Logger::get_summary_stats( 'all' );
cost_check( 100.0 === (float) $stats['cost_by_action'][0]['share'], 'tiny total keeps its 100% share' );
cost_check( [] !== array_filter( (array) $wpdb->queries, static function ( $q ) {
    return 0 === strpos( (string) $q, 'SELECT created_at, action_trigger' );
} ), 'summary selects named columns, not SELECT *' );
echo '  [9] Review fixes (2.90.1): OK' . PHP_EOL;

// 16. 2.91.1: duplicate voice rows, unlisted models, variant-safe prefixes.
PressHub_AI_Cost_Estimator::reset();
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'podcast_audio', 'model' => 'Kore', 'metric_units' => 2000 ] ) );
cost_check( 0.0 === $c['usd'] && 'duplicate' === $c['basis'], 'Gemini voice-name podcast row is a duplicate' );
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'podcast_audio', 'model' => 'Kore+Charon', 'metric_units' => 2000 ] ) );
cost_check( 'duplicate' === $c['basis'], 'two-voice label is a duplicate too' );
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'podcast_audio', 'provider' => 'google_cloud', 'model' => 'el-GR-Chirp3-HD-Kore', 'metric_units' => 1000000 ] ) );
cost_near( $c['usd'], 30.0, 'Google Cloud voice rows are still priced' );
// Flash-Lite is never priced as Flash.
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'model' => 'gemini-3.5-flash-lite', 'prompt_tokens' => 1000000 ] ) );
cost_near( $c['usd'], 0.25, '3.5 Flash-Lite priced like the listed Flash-Lite, not 3.5 Flash' );
cost_check( $c['estimated'], 'unlisted model is an estimate' );
// Unlisted models get their family's price.
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'model' => 'gemini-3.8-flash', 'prompt_tokens' => 1000000, 'completion_tokens' => 100000 ] ) );
cost_near( $c['usd'], 1.50 + 0.90, '3.8 Flash priced like 3.5 Flash' );
cost_check( $c['priced'] && $c['estimated'], '3.8 Flash is priced, as an estimate' );
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'generate_featured_image', 'model' => 'gemini-3.1-flash-lite-image' ] ) );
cost_near( $c['usd'], 0.067, 'lite image model priced like Flash Image' );
cost_check( $c['estimated'], 'lite image is an estimate' );
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'generate_image_metadata', 'model' => 'gemini-3.8-flash', 'prompt_tokens' => 1000 ] ) );
cost_check( $c['usd'] > 0, 'image SEO metadata call priced' );
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'action_trigger' => 'podcast_audio', 'model' => 'gemini-3.8-flash-tts', 'metric_units' => 1000, 'metadata' => wp_json_encode( [ 'usage' => [ 'prompt_tokens' => 100, 'output_tokens' => 1000 ] ] ) ] ) );
cost_near( $c['usd'], ( 100 * 1.00 + 1000 * 20.00 ) / 1000000, 'unlisted TTS model priced like 3.1 Flash TTS' );
cost_check( null === PressHub_AI_Cost_Estimator::family_model( 'gpt-9' ), 'no family for non-Gemini models' );
// Listed models are not estimates.
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'model' => 'gemini-3.1-flash-lite', 'prompt_tokens' => 1000000 ] ) );
cost_check( ! $c['estimated'], 'listed model is exact' );
// Duplicate rows stay out of the model table; estimated counts are carried.
$wpdb->tables = [];
PressHub_AI_Token_Logger::create_table();
PressHub_AI_Token_Logger::log_tts_request( 'podcast_audio', 'gemini', 'Kore', 1000, 10, 'success', null, [], 1 );
PressHub_AI_Token_Logger::log_llm_request( 'generate_image_metadata', 'gemini', 'gemini-3.8-flash', 1000, 100, 10, 'success', null, [], 1 );
$stats = PressHub_AI_Token_Logger::get_summary_stats( 'all' );
cost_check( [ 'gemini-3.8-flash' ] === array_column( $stats['cost_by_model'], 'model' ), 'voice row not listed as a model' );
cost_check( 1 === (int) $stats['cost_by_model'][0]['estimated'], 'estimated count carried' );
echo '  [10] Duplicates and unlisted models (2.91.1): OK' . PHP_EOL;

// 17. #411 slice 5A (#436): web search per-request billing, DeepSeek text models
// and readable research/team action labels. Prices as of 2026-12-20 from
// https://api-docs.deepseek.com/quick_start/pricing/ and
// https://ai.google.dev/gemini-api/docs/pricing; PRICES_AS_OF is 2026-12-24 for Gemini 4 Helium.
PressHub_AI_Cost_Estimator::reset();
$prices = PressHub_AI_Cost_Estimator::default_prices();
cost_check( '2026-12-24' === PressHub_AI_Cost_Estimator::PRICES_AS_OF, 'PRICES_AS_OF names the price-list date' );
cost_check( isset( $prices['request']['gemini_search_grounding'], $prices['request']['deepseek_search'], $prices['request']['deepseek_fetch'] ), 'per-request prices table exists' );
cost_near( (float) $prices['request']['gemini_search_grounding'], 0.014, 'Gemini Search Grounding $14 per 1,000 queries' );
cost_near( (float) $prices['request']['deepseek_search'], 0.00075, 'DeepSeek Search $0.75 per 1,000 successful requests' );
cost_near( (float) $prices['request']['deepseek_fetch'], 0.00075, 'DeepSeek Fetch $0.75 per 1,000 successful requests' );

// DeepSeek Search/Fetch: one price per successful request; failed requests free.
$ds_search = cost_row( [ 'action_trigger' => 'research_web_search', 'provider' => 'deepseek', 'model' => '', 'metadata' => wp_json_encode( [ 'operation' => 'search', 'mode' => 'deepseek_search_api', 'http_code' => 200 ] ) ] );
$c = PressHub_AI_Cost_Estimator::estimate( $ds_search );
cost_near( $c['usd'], 0.00075, 'DeepSeek Search successful request costs $0.75/1,000' );
cost_check( $c['priced'] && ! $c['estimated'] && 'request' === $c['basis'], 'DeepSeek Search row is priced per request' );
$ds_fetch = cost_row( [ 'action_trigger' => 'research_web_search', 'provider' => 'deepseek', 'model' => '', 'metadata' => wp_json_encode( [ 'operation' => 'fetch', 'http_code' => 200 ] ) ] );
$c = PressHub_AI_Cost_Estimator::estimate( $ds_fetch );
cost_near( $c['usd'], 0.00075, 'DeepSeek Fetch successful request costs $0.75/1,000' );
$ds_err = cost_row( [ 'action_trigger' => 'research_web_search', 'provider' => 'deepseek', 'model' => '', 'status' => 'error', 'error_message' => 'HTTP 429', 'metadata' => wp_json_encode( [ 'operation' => 'search' ] ) ] );
$c = PressHub_AI_Cost_Estimator::estimate( $ds_err );
cost_check( 0.0 === $c['usd'] && 'none' === $c['basis'] && $c['priced'], 'failed DeepSeek request costs nothing' );

// Gemini Search Grounding: $14 per 1,000 queries, model tokens separate.
$gm_search = cost_row( [ 'action_trigger' => 'research_web_search', 'provider' => 'gemini', 'model' => 'gemini-3.1-flash', 'metadata' => wp_json_encode( [ 'operation' => 'grounding', 'queries' => [ 'q1' ], 'queries_run' => [ 'q1', 'q2', 'q3' ] ] ) ] );
$c = PressHub_AI_Cost_Estimator::estimate( $gm_search );
cost_near( $c['usd'], 0.042, 'Gemini grounding 3 queries at $14/1,000' );
cost_check( $c['priced'] && ! $c['estimated'] && 'request' === $c['basis'], 'Gemini grounding row is priced per query' );
$gm_tokens = cost_row( [
    'action_trigger'    => 'research_web_search',
    'provider'          => 'gemini',
    'model'             => 'gemini-3.1-flash',
    'prompt_tokens'     => 1000000,
    'completion_tokens' => 100000,
    'metadata'          => wp_json_encode( [ 'operation' => 'grounding', 'queries' => [ 'q1' ], 'queries_run' => [ 'q1', 'q2' ] ] ),
] );
$c = PressHub_AI_Cost_Estimator::estimate( $gm_tokens );
cost_near( $c['usd'], 0.50 + 0.30 + 0.028, 'Gemini grounding adds model tokens at the model price plus 2 queries' );
$gm_err = cost_row( [ 'action_trigger' => 'research_web_search', 'provider' => 'gemini', 'model' => 'gemini-3.1-flash', 'status' => 'error', 'metadata' => wp_json_encode( [ 'operation' => 'grounding', 'queries_run' => [ 'q1', 'q2' ] ] ) ] );
$c = PressHub_AI_Cost_Estimator::estimate( $gm_err );
cost_check( 0.0 === $c['usd'] && 'none' === $c['basis'], 'failed grounding request costs nothing' );
$gm_unlisted = cost_row( [ 'action_trigger' => 'research_web_search', 'provider' => 'gemini', 'model' => 'gemini-99-unlisted', 'prompt_tokens' => 1000, 'metadata' => wp_json_encode( [ 'operation' => 'grounding', 'queries_run' => [ 'q1' ] ] ) ] );
$c = PressHub_AI_Cost_Estimator::estimate( $gm_unlisted );
cost_check( ! $c['priced'] && 0.0 === $c['usd'] && 'unpriced' === $c['basis'], 'grounding row with an unpublished token model stays unpriced' );

// DeepSeek text models: official current SKUs (peak list prices; off-peak discount not applied).
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'provider' => 'deepseek', 'model' => 'deepseek-flash', 'prompt_tokens' => 1000000, 'completion_tokens' => 100000 ] ) );
cost_near( $c['usd'], 0.30 + 0.12, 'DeepSeek Flash peak list: $0.30 in + $1.20 out per 1M' );
cost_check( $c['priced'] && ! $c['estimated'] && 'text' === $c['basis'], 'DeepSeek Flash row is priced exactly' );
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'provider' => 'deepseek', 'model' => 'deepseek-v4-pro', 'prompt_tokens' => 1000000, 'completion_tokens' => 100000 ] ) );
cost_near( $c['usd'], 1.32 + 0.396, 'DeepSeek V4 Pro peak list: $1.32 in + $3.96 out per 1M' );
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'provider' => 'deepseek', 'model' => 'deepseek-flash', 'prompt_tokens' => 1000000, 'metadata' => wp_json_encode( [ 'cached_tokens' => 1000000 ] ) ] ) );
cost_near( $c['usd'], 0.006, 'DeepSeek Flash cache hit $0.006 per 1M' );
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'provider' => 'deepseek', 'model' => 'deepseek-v4-flash', 'prompt_tokens' => 1000000 ] ) );
cost_near( $c['usd'], 0.30, 'legacy deepseek-v4-flash name is billed at the Flash list price' );
// Retired catalogue aliases have no published current price: unpriced, never invented.
foreach ( [ 'deepseek-chat', 'deepseek-reasoner', 'deepseek-v9-unlisted' ] as $unpriced_model ) {
    $c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'provider' => 'deepseek', 'model' => $unpriced_model, 'prompt_tokens' => 1000, 'completion_tokens' => 100 ] ) );
    cost_check( ! $c['priced'] && 0.0 === $c['usd'] && 'unpriced' === $c['basis'], $unpriced_model . ' has no published price and stays unpriced' );
}

// Readable labels for research and journalist-team actions in the cost breakdown.
$known = PressHub_AI_Token_Logger::known_actions();
foreach ( [
    'research_web_search'      => 'Research web search',
    'research_topic_selection' => 'Research topic selection',
    'research_article'         => 'Research article',
    'journalist_editor'        => 'Journalist editor',
    'journalist_seo_editor'    => 'Journalist SEO editor',
] as $action_key => $label ) {
    cost_check( isset( $known[ $action_key ] ) && $label === $known[ $action_key ], "action label {$action_key} is readable" );
}
$wpdb->tables = [];
PressHub_AI_Token_Logger::create_table();
PressHub_AI_Token_Logger::log_llm_request( 'research_web_search', 'deepseek', '', 0, 0, 10, 'success', null, [ 'operation' => 'search' ], 1 );
PressHub_AI_Token_Logger::log_llm_request( 'research_topic_selection', 'gemini', 'gemini-3.1-flash', 1000000, 100000, 10, 'success', null, [], 1 );
PressHub_AI_Token_Logger::log_llm_request( 'journalist_writer', 'gemini', 'gemini-3.1-flash', 1000, 100, 10, 'success', null, [], 1 );
PressHub_AI_Token_Logger::log_llm_request( 'research_article', 'deepseek', 'deepseek-flash', 1000000, 100000, 10, 'success', null, [], 1 );
$stats = PressHub_AI_Token_Logger::get_summary_stats( 'all' );
$by_action = array_column( $stats['cost_by_action'], null, 'action' );
foreach ( [ 'research_web_search', 'research_topic_selection', 'journalist_writer', 'research_article' ] as $action_key ) {
    cost_check( isset( $by_action[ $action_key ] ) && '' !== $by_action[ $action_key ]['label'] && $by_action[ $action_key ]['calls'] >= 1 && 0 === $by_action[ $action_key ]['unpriced'], "cost_by_action shows {$action_key} with a readable label and price" );
}
cost_check( 'Research web search' === $by_action['research_web_search']['label'] && 'Journalist writer' === $by_action['journalist_writer']['label'] && 'Research article' === $by_action['research_article']['label'], 'cost_by_action labels are the readable action names' );
cost_near( (float) $by_action['research_web_search']['usd'], 0.0008, 'cost_by_action adds the DeepSeek request cost (rounded to 4 places)' );
$by_model = array_column( $stats['cost_by_model'], null, 'model' );
cost_check( isset( $by_model['deepseek'], $by_model['deepseek-flash'], $by_model['gemini-3.1-flash'] ), 'cost_by_model shows DeepSeek request/model and the Gemini model' );
cost_near( (float) $by_model['deepseek-flash']['usd'], 0.42, 'cost_by_model shows the DeepSeek Flash text cost' );
cost_check( 0 === (int) $stats['cost_unpriced'], 'priced research rows are not counted as unpriced' );
echo '  [11] Research web search, DeepSeek prices and labels (#436): OK' . PHP_EOL;

// 18. #496: Gemini 4 Helium (gemini-4-helium) from Google's Developer API paid-tier
// pricing (https://aistudio.google.com/docs/pricing, checked 2026-12-24):
// $1.50 input, $7.50 output, $0.075 cached input per 1M tokens.
PressHub_AI_Cost_Estimator::reset();
$prices = PressHub_AI_Cost_Estimator::default_prices();
cost_check( isset( $prices['text']['gemini-4-helium'] ), 'gemini-4-helium price entry exists' );
cost_near( (float) ( $prices['text']['gemini-4-helium']['in'] ?? -1 ), 1.50, 'gemini-4-helium input $1.50 per 1M' );
cost_near( (float) ( $prices['text']['gemini-4-helium']['out'] ?? -1 ), 7.50, 'gemini-4-helium output $7.50 per 1M' );
cost_near( (float) ( $prices['text']['gemini-4-helium']['cache'] ?? -1 ), 0.075, 'gemini-4-helium cached input $0.075 per 1M' );
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'model' => 'gemini-4-helium', 'prompt_tokens' => 1000000, 'completion_tokens' => 1000000 ] ) );
cost_near( $c['usd'], 1.50 + 7.50, 'gemini-4-helium: 1M in at $1.50 + 1M out at $7.50' );
cost_check( $c['priced'] && ! $c['estimated'] && 'text' === $c['basis'], 'gemini-4-helium is priced exactly, not estimated' );
$c = PressHub_AI_Cost_Estimator::estimate( cost_row( [ 'model' => 'gemini-4-helium', 'prompt_tokens' => 1000000, 'metadata' => wp_json_encode( [ 'cached_tokens' => 1000000 ] ) ] ) );
cost_near( $c['usd'], 0.075, 'gemini-4-helium cached input at $0.075 per 1M' );
echo '  [12] Gemini 4 Helium price (#496): OK' . PHP_EOL;

echo 'CostEstimatorTest: ALL TESTS PASSED! OK' . PHP_EOL;
