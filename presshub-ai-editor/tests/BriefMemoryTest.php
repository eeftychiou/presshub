<?php
/**
 * BriefMemoryTest — long-term memory in Daily Briefing curation (2.107.1).
 *
 *   a. block present when the memory bridge is on and a recall cache exists;
 *   b. absent when the memory bridge is off;
 *   c. absent when there is no dossier (editor-picked articles);
 *   d. clipped to max(2000, dossier_prompt_chars / 4) and the cut recorded;
 *   e. the curator appends it to the user prompt and records long_term_memory.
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
if ( ! function_exists( 'register_rest_route' ) ) {
    function register_rest_route( $ns, $route, $args ) { return true; }
}
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$failures = 0;
$checks   = 0;
function bm_check( string $label, $condition ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}

$C    = 'PressHub_AI_News_Curator';
$date = '2026-12-06';
$now  = strtotime( '2026-12-06 08:00:00 UTC' );
PressHub_AI_Memory_Bridge::set_now( $now );

function bm_story( string $key, string $title ): array {
    return [ 'key' => $key, 'title' => $title, 'category' => '', 'importance' => 3, 'status' => 'developing', 'summary' => 'Σύνοψη', 'whats_new' => '', 'facts' => [], 'quotes' => [], 'sources' => [], 'revision' => 1, 'updated_at' => '2026-12-06T07:00:00+00:00' ];
}
$dossier = PressHub_AI_Daily_Dossier::empty_dossier( $date );
$dossier['stories']['vasiliko'] = bm_story( 'vasiliko', 'Τερματικό Βασιλικού' );

update_option( 'presshub_ai_dossier_enabled', 1 );
update_option( 'presshub_ai_memory_bridge_enabled', 1 );
update_option( 'presshub_ai_dossier_prompt_chars', 40000 );
update_option( PressHub_AI_Memory_Bridge::CACHE_PREFIX . $date, [
    'vasiliko' => [ 'at' => $now, 'memories' => [ [ 'date' => '2026-10-12', 'text' => 'Η ΕΕ εξετάζει το τερματικό στο Βασιλικό.' ] ] ],
], false );

PressHub_AI_Knowledge_Cuts::clear_pending();
$block = $C::memory_block_for( $date, $dossier );
bm_check( 'a: block present with the bridge on and a recall', false !== strpos( $block, 'ΤΙ ΕΧΟΥΜΕ ΓΡΑΨΕΙ ΠΡΙΝ' ) && false !== strpos( $block, 'Τερματικό Βασιλικού' ) && false !== strpos( $block, '2026-10-12: Η ΕΕ εξετάζει' ) );

update_option( 'presshub_ai_memory_bridge_enabled', 0 );
bm_check( 'b: absent with the bridge off', '' === $C::memory_block_for( $date, $dossier ) );
update_option( 'presshub_ai_memory_bridge_enabled', 1 );

bm_check( 'c: absent without a dossier', '' === $C::memory_block_for( $date, null ) );

update_option( 'presshub_ai_dossier_prompt_chars', 8000 ); // limit max(2000, 2000)
$long  = PressHub_AI_Daily_Dossier::empty_dossier( $date );
$cache = [];
for ( $i = 0; $i < 12; $i++ ) {
    $long['stories'][ 's' . $i ] = bm_story( 's' . $i, 'Θέμα ' . $i );
    $cache[ 's' . $i ]           = [ 'at' => $now, 'memories' => [ [ 'date' => '2026-10-01', 'text' => str_repeat( 'α', 450 ) ] ] ];
}
update_option( PressHub_AI_Memory_Bridge::CACHE_PREFIX . $date, $cache, false );
PressHub_AI_Knowledge_Cuts::clear_pending();
$clipped = $C::memory_block_for( $date, $long );
PressHub_AI_Knowledge_Cuts::start_call( 'briefing_curation' );
$cuts = (array) PressHub_AI_Knowledge_Cuts::last_material();
bm_check( 'd: clipped to 2000 characters plus the ellipsis, cut recorded', 2001 === mb_strlen( $clipped ) && '…' === mb_substr( $clipped, -1 ) && 'long-term memory' === ( $cuts[0]['item'] ?? '' ) );

$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-news-curator.php' );
bm_check( 'e: the curator appends the block and records its size', false !== strpos( $src, 'self::memory_block_for( $date, $dossier )' ) && false !== strpos( $src, "\$prompts['user_prompt'] .= \"\\n\\n\" . \$long_term_memory;" ) && false !== strpos( $src, "'long_term_memory'" ) );

PressHub_AI_Memory_Bridge::set_now( null );
delete_option( PressHub_AI_Memory_Bridge::CACHE_PREFIX . $date );
if ( $failures > 0 ) {
    echo "BriefMemoryTest: {$failures} of {$checks} checks failed\n";
    exit( 1 );
}
echo "BriefMemoryTest: OK ({$checks} checks)\n";
