<?php
/**
 * MemoryBridgeTest — long-term memory through Hindsight (2.101.0).
 *
 * Test cases:
 *   1. Switch: off by default, needs the daily dossier.
 *   2. Dossier refresh queues one retain per day and one recall per story; nothing with the switch off.
 *   3. claim_next(): recalls first, retain built at claim time (changed stories only, document ids,
 *      dates), claimed job not handed out twice, handed out again after CLAIM_TIMEOUT,
 *      dropped after MAX_ATTEMPTS and after its TTL.
 *   4. complete(): retained revisions recorded, an updated story is queued again; recall memories
 *      cleaned (recent days, own document, duplicates, cap) and cached.
 *   5. fail(): handed out again, error noted.
 *   6. recall_block(): only with the switch on and a cache; podcast/shorts prompt_block and the
 *      dossier update prompt carry it.
 *   7. REST: routes registered; claim says disabled when off. Prune drops old caches.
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
    function register_rest_route( $ns, $route, $args ) {
        $GLOBALS['REST_ROUTES'][ $ns . $route ] = $args;
        return true;
    }
}
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$failures = 0;
$checks   = 0;
function mb_check( string $label, $condition ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}

$B    = 'PressHub_AI_Memory_Bridge';
$now  = strtotime( '2026-12-04 10:00:00 UTC' );
$date = '2026-12-04';
$B::set_now( $now );
$B::register_hooks();

function mb_reset(): void {
    foreach ( [ PressHub_AI_Memory_Bridge::QUEUE_OPTION, PressHub_AI_Memory_Bridge::RETAINED_OPTION, PressHub_AI_Memory_Bridge::DIGESTS_OPTION, PressHub_AI_Memory_Bridge::STATUS_OPTION, PressHub_AI_Memory_Bridge::CACHE_PREFIX . '2026-12-04' ] as $o ) {
        delete_option( $o );
    }
}

function mb_dossier( array $revisions ): array {
    $d = PressHub_AI_Daily_Dossier::empty_dossier( '2026-12-04' );
    foreach ( $revisions as $key => $rev ) {
        $d['stories'][ $key ] = [
            'key' => $key, 'title' => 'Τίτλος ' . $key, 'category' => '', 'importance' => 3, 'status' => 'developing',
            'summary' => 'Σύνοψη του θέματος ' . $key, 'whats_new' => '', 'facts' => [ 'Στοιχείο για ' . $key ],
            'quotes' => [], 'sources' => [], 'revision' => $rev, 'updated_at' => '2026-12-04T09:00:00+00:00',
        ];
    }
    $d['revision'] = 1;
    return $d;
}

// 1. Switch
update_option( 'presshub_ai_dossier_enabled', 1 );
mb_check( 'switch off by default', false === $B::enabled() );
update_option( 'presshub_ai_memory_bridge_enabled', 1 );
mb_check( 'switch on with the dossier on', true === $B::enabled() );
update_option( 'presshub_ai_dossier_enabled', 0 );
mb_check( 'switch needs the daily dossier', false === $B::enabled() );
update_option( 'presshub_ai_dossier_enabled', 1 );

// 2. Refresh queues
mb_reset();
$dos = mb_dossier( [ 'vasiliko' => 1, 'schengen' => 2 ] );
PressHub_AI_Daily_Dossier::save( $date, $dos );
update_option( 'presshub_ai_memory_bridge_enabled', 0 );
$B::on_dossier_refreshed( $date, $dos );
mb_check( 'switch off: nothing queued', [] === $B::get_queue() );
update_option( 'presshub_ai_memory_bridge_enabled', 1 );
do_action( 'presshub_ai_dossier_refreshed', $date, $dos );
$q = $B::get_queue();
mb_check( 'hook wired: one retain for the day', isset( $q[ 'retain:dossier:' . $date ] ) );
mb_check( 'one recall per story', isset( $q[ 'recall:' . $date . ':vasiliko' ], $q[ 'recall:' . $date . ':schengen' ] ) && 3 === count( $q ) );
mb_check( 'recall query is the title and summary', 'Τίτλος vasiliko. Σύνοψη του θέματος vasiliko' === $q[ 'recall:' . $date . ':vasiliko' ]['query'] );
$B::on_dossier_refreshed( $date, $dos );
mb_check( 'a second refresh adds no duplicates', 3 === count( $B::get_queue() ) );

// 3. Claim order and retain payload
$j1 = $B::claim_next();
$j2 = $B::claim_next();
$j3 = $B::claim_next();
mb_check( 'recalls first', 'recall' === $j1['kind'] && 'recall' === $j2['kind'] && 'retain' === $j3['kind'] );
mb_check( 'job carries bank and attempt', 'presshub' === $j1['bank'] && 1 === $j1['attempt'] && 10 === $j1['limit'] );
mb_check( 'retain has one document per story', 2 === count( $j3['documents'] ) );
$doc = $j3['documents'][0];
mb_check( 'document id, date and metadata', 0 === strpos( $doc['document_id'], 'dossier:2026-12-04:' ) && '2026-12-04T12:00:00Z' === $doc['timestamp'] && '2026-12-04' === $doc['metadata']['date'] );
mb_check( 'document text is the rendered story with its date', false !== strpos( $doc['content'], 'Ημερομηνία: 2026-12-04' ) && false !== strpos( $doc['content'], 'Στοιχείο για' ) );
mb_check( 'worker does not see the sent revisions', ! isset( $j3['sent'] ) );
mb_check( 'nothing else to hand out while all are in hand', null === $B::claim_next() );
$B::set_now( $now + $B::CLAIM_TIMEOUT + 1 );
$again = $B::claim_next();
mb_check( 'handed out again after the claim timeout', is_array( $again ) && 2 === $again['attempt'] );
$B::set_now( $now );

// 4. Complete
mb_reset();
PressHub_AI_Daily_Dossier::save( $date, $dos );
$B::on_dossier_refreshed( $date, $dos );
$q = $B::get_queue();
foreach ( $q as $id => $job ) {
    if ( 'recall' === $job['kind'] ) {
        unset( $q[ $id ] );
    }
}
update_option( $B::QUEUE_OPTION, $q );
mb_check( 'unclaimed job cannot be completed', false === $B::complete( 'retain:dossier:' . $date, [] ) );
$r = $B::claim_next();
$dos2 = mb_dossier( [ 'vasiliko' => 2, 'schengen' => 2 ] );
PressHub_AI_Daily_Dossier::save( $date, $dos2 ); // vasiliko updated while the job was out
mb_check( 'retain completes', true === $B::complete( $r['id'], [] ) );
$ret = $B::get_retained();
mb_check( 'retained revisions recorded', 1 === $ret[ $date ]['vasiliko'] && 2 === $ret[ $date ]['schengen'] );
$q = $B::get_queue();
mb_check( 'story updated meanwhile is queued again', isset( $q[ 'retain:dossier:' . $date ] ) );
$r2 = $B::claim_next();
mb_check( 'next retain sends only the changed story', 1 === count( $r2['documents'] ) && 'dossier:2026-12-04:vasiliko' === $r2['documents'][0]['document_id'] );
$B::complete( $r2['id'], [] );
mb_check( 'no retain left when nothing changed', [] === $B::pending_stories( $date, $dos2 ) );

$B::queue_recall( $date, 'vasiliko', 'Βασιλικό' );
$rc = $B::claim_next();
$raw = [
    [ 'text' => 'Η ΕΕ εξετάζει το τερματικό', 'date' => '2026-10-12T09:00:00Z' ],
    [ 'text' => 'Πρόσφατο στοιχείο', 'date' => '2026-12-01T09:00:00Z' ],
    [ 'text' => 'Σημερινό', 'document_id' => 'dossier:2026-12-04:vasiliko' ],
    [ 'text' => 'Η ΕΕ  εξετάζει το τερματικό', 'date' => '2026-10-12' ],
    [ 'text' => 'Από το έγγραφο', 'document_id' => 'dossier:2026-11-02:vasiliko' ],
    [ 'text' => '', 'date' => '2026-09-01' ],
    [ 'text' => 'Χωρίς ημερομηνία' ],
];
for ( $i = 1; $i <= 6; $i++ ) {
    $raw[] = [ 'text' => 'Παλιό ' . $i, 'date' => sprintf( '2026-08-%02d', $i ) ];
}
$B::complete( $rc['id'], [ 'memories' => $raw ] );
$cache = $B::get_cache( $date );
$mem   = $cache['vasiliko']['memories'] ?? [];
mb_check( 'recall cached for the story', is_array( $mem ) && 5 === count( $mem ) );
mb_check( 'newest first, date from document id when missing', '2026-11-02' === $mem[0]['date'] && '2026-10-12' === $mem[1]['date'] );
$texts = array_column( $mem, 'text' );
mb_check( 'recent, own, empty, undated and duplicate memories left out', ! in_array( 'Πρόσφατο στοιχείο', $texts, true ) && ! in_array( 'Σημερινό', $texts, true ) && ! in_array( 'Χωρίς ημερομηνία', $texts, true ) && 1 === count( array_filter( $texts, fn( $t ) => false !== strpos( $t, 'τερματικό' ) ) ) );
mb_check( 'status records the recall', $now === $B::get_status()['last_recall'] );

// A cached story gets no new recall on the next refresh.
delete_option( $B::QUEUE_OPTION );
$B::on_dossier_refreshed( $date, $dos2 );
$q = $B::get_queue();
mb_check( 'cached story not recalled again', ! isset( $q[ 'recall:' . $date . ':vasiliko' ] ) && isset( $q[ 'recall:' . $date . ':schengen' ] ) );

// 5. Fail and limits
$f = $B::claim_next();
mb_check( 'fail hands the job out again', true === $B::fail( $f['id'], 'Hindsight down' ) );
mb_check( 'error noted in status', false !== strpos( (string) $B::get_status()['last_error'], 'Hindsight down' ) );
mb_check( 'failed job waits before the next try', null === $B::claim_next() );
$B::set_now( $now + $B::RETRY_DELAY + 1 );
$f2 = $B::claim_next();
mb_check( 'failed job handed out again after the delay', $f2['id'] === $f['id'] && 2 === $f2['attempt'] );
$B::fail( $f2['id'], 'x' );
$B::set_now( $now + $B::RETRY_DELAY * 3 - 10 );
mb_check( 'second failure waits twice as long', null === $B::claim_next() );
$B::set_now( $now + $B::RETRY_DELAY * 5 );
$f3 = $B::claim_next();
$B::fail( $f3['id'], 'x' );
$B::set_now( $now + $B::RETRY_DELAY * 9 );
mb_check( 'dropped after the maximum attempts', null === $B::claim_next() && ! isset( $B::get_queue()[ $f['id'] ] ) );
$B::set_now( $now );
$B::queue_recall( $date, 'old', 'Παλιό θέμα' );
$B::set_now( $now + $B::RECALL_TTL + 1 );
mb_check( 'recall dropped after its time to live', null === $B::claim_next() && [] === $B::get_queue() );
$B::set_now( $now );

// 6. Prompt blocks
$block = $B::recall_block( $date, $dos2['stories'] );
mb_check( 'recall block lists the story and dated memories', false !== strpos( $block, '### Τίτλος vasiliko' ) && false !== strpos( $block, '- 2026-10-12: Η ΕΕ εξετάζει το τερματικό' ) );
mb_check( 'recall block says background, never news', false !== strpos( $block, 'ποτέ ως είδηση' ) );
mb_check( 'recall block says titles are dated', false !== strpos( $block, 'πρώην βουλευτής' ) );
mb_check( 'story without memories left out of the block', false === strpos( $block, 'Τίτλος schengen' ) );
$podcast = PressHub_AI_Daily_Dossier::prompt_block( $dos2, 'podcast', 'podcast_script' );
mb_check( 'podcast prompt block carries the memory', false !== strpos( $podcast, 'ΤΙ ΕΧΟΥΜΕ ΓΡΑΨΕΙ ΠΡΙΝ' ) );
$prompts = PressHub_AI_Daily_Dossier::build_prompts( $date, 'update', $dos2, [] );
mb_check( 'dossier update prompt carries the memory', false !== strpos( $prompts['user'], 'ΤΙ ΕΧΟΥΜΕ ΓΡΑΨΕΙ ΠΡΙΝ' ) );
update_option( 'presshub_ai_memory_bridge_enabled', 0 );
mb_check( 'switch off: no block', '' === $B::recall_block( $date, $dos2['stories'] ) && false === strpos( PressHub_AI_Daily_Dossier::prompt_block( $dos2, 'podcast', 'podcast_script' ), 'ΤΙ ΕΧΟΥΜΕ ΓΡΑΨΕΙ ΠΡΙΝ' ) );

// 7. REST and housekeeping
mb_check( 'claim says disabled when off', [ 'enabled' => false, 'job' => null ] === $B::rest_claim( [] ) );
update_option( 'presshub_ai_memory_bridge_enabled', 1 );
$rc = $B::rest_claim( [] );
mb_check( 'claim carries the default mission', true === $rc['enabled'] && $B::DEFAULT_MISSION === $rc['mission'] );
update_option( 'presshub_ai_memory_bridge_mission', 'Μόνο Κύπρος.' );
mb_check( 'claim carries the mission from Settings', 'Μόνο Κύπρος.' === $B::rest_claim( [] )['mission'] );
delete_option( 'presshub_ai_memory_bridge_mission' );
mb_check( 'mission: spaces folded, capped', $B::DEFAULT_MISSION === PressHub_AI_Settings_Storage::sanitize_memory_bridge_mission( '  ' . $B::DEFAULT_MISSION . ' ' ) && 'a b' === PressHub_AI_Settings_Storage::sanitize_memory_bridge_mission( "a\n\n b" ) && 1000 === mb_strlen( PressHub_AI_Settings_Storage::sanitize_memory_bridge_mission( str_repeat( 'x', 1200 ) ) ) );
update_option( 'presshub_ai_memory_bridge_mission', "  Κύπρος\n\nκαι Ελλάδα " . str_repeat( 'y', 1200 ) );
mb_check( 'mission: a value written another way is cleaned on read', 0 === strpos( $B::mission(), 'Κύπρος και Ελλάδα y' ) && 1000 === mb_strlen( $B::mission() ) );
update_option( 'presshub_ai_memory_bridge_mission', '   ' );
mb_check( 'mission: empty falls back to the default', $B::DEFAULT_MISSION === $B::mission() );
update_option( 'presshub_ai_memory_bridge_mission', PressHub_AI_Settings_Storage::MEMORY_BRIDGE_MISSION_OLD_DEFAULTS[0] );
mb_check( 'mission: an earlier default saved unchanged follows the new one', $B::DEFAULT_MISSION === $B::mission() && false !== strpos( $B::mission(), 'Greek, English and Turkish' ) );
delete_option( 'presshub_ai_memory_bridge_mission' );
$reg = include dirname( __DIR__ ) . '/includes/settings-registry-data.php';
mb_check( 'mission: registry default is the real default', $B::DEFAULT_MISSION === ( $reg['presshub_ai_memory_bridge_mission']['default'] ?? null ) );
$worker_src = (string) @file_get_contents( dirname( __DIR__, 2 ) . '/presshub-social-worker/src/memory/memory-bridge.ts' );
mb_check( 'mission: the worker fallback is the same text', '' === $worker_src || false !== strpos( $worker_src, str_replace( "'", "\\'", $B::DEFAULT_MISSION ) ) );
update_option( 'presshub_ai_memory_bridge_enabled', 0 );
mb_reset();
update_option( 'presshub_ai_memory_bridge_enabled', 1 );
$B::register_routes();
$ns = PressHub_Social_REST_Controller::REST_NAMESPACE;
mb_check( 'routes registered', isset( $GLOBALS['REST_ROUTES'][ $ns . '/worker/memory/claim' ], $GLOBALS['REST_ROUTES'][ $ns . '/worker/memory/complete' ], $GLOBALS['REST_ROUTES'][ $ns . '/worker/memory/fail' ] ) );
mb_check( 'routes use the worker secret', [ 'PressHub_Social_REST_Controller', 'verify_worker_secret' ] === $GLOBALS['REST_ROUTES'][ $ns . '/worker/memory/claim' ]['permission_callback'] );
mb_check( 'status line shown with the switch on', 0 === strpos( $B::status_line(), 'Long-term memory:' ) );
update_option( $B::RETAINED_OPTION, [ '2025-10-01' => [ 'a' => 1 ], '2026-11-20' => [ 'a' => 1 ], $date => [ 'b' => 1 ] ] );
$B::prune();
mb_check( 'prune keeps retained days for LEDGER_DAYS, drops older', [ '2026-11-20', $date ] === array_keys( $B::get_retained() ) );
$src = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
mb_check( 'uninstall removes the options and caches', false !== strpos( $src, "'presshub_ai_memory_bridge_queue'" ) && false !== strpos( $src, "'presshub_ai_memory_recall_'" ) );

// 11. Review fixes: claimed retain kept, stale answers refused, block capped, UTC cutoff
mb_reset();
PressHub_AI_Daily_Dossier::save( $date, $dos );
$B::queue_retain( $date );
$held = $B::claim_next();
$B::queue_retain( $date );
$q = $B::get_queue();
mb_check( 'refresh leaves a claimed retain alone', ! empty( $q[ 'retain:dossier:' . $date ]['claimed_at'] ) && isset( $q[ 'retain:dossier:' . $date ]['sent'] ) );
mb_check( 'claimed retain still completes', true === $B::complete( $held['id'], [], (int) $held['attempt'] ) );

mb_reset();
$B::queue_recall( $date, 'vasiliko', 'Βασιλικό' );
$first = $B::claim_next();
$B::set_now( $now + $B::CLAIM_TIMEOUT + 1 );
$second = $B::claim_next();
mb_check( 'late fail from a timed-out claim refused', false === $B::fail( $first['id'], 'late', (int) $first['attempt'] ) );
mb_check( 'late complete from a timed-out claim refused', false === $B::complete( $first['id'], [ 'memories' => [] ], (int) $first['attempt'] ) );
mb_check( 'current claim completes', true === $B::complete( $second['id'], [ 'memories' => [] ], (int) $second['attempt'] ) );
$B::set_now( $now );

mb_reset();
$many = [];
$cache = [];
for ( $i = 0; $i < 20; $i++ ) {
    $many[ 's' . $i ] = [ 'title' => 'Θέμα ' . $i ];
    $cache[ 's' . $i ] = [ 'at' => $now, 'memories' => array_fill( 0, 5, [ 'date' => '2026-10-01', 'text' => str_repeat( 'α', 600 ) ] ) ];
}
update_option( $B::CACHE_PREFIX . $date, $cache, false );
$block = $B::recall_block( $date, $many );
mb_check( 'recall block is capped', '' !== $block && mb_strlen( $block ) < $B::BLOCK_CHARS + 2000 && false !== strpos( $block, 'Θέμα 0' ) && false === strpos( $block, 'Θέμα 19' ) );

$prev_tz = date_default_timezone_get();
date_default_timezone_set( 'Asia/Nicosia' );
$edge = $B::clean_memories( [ [ 'text' => 'Ακριβώς επτά μέρες', 'date' => '2026-11-27' ], [ 'text' => 'Οκτώ μέρες', 'date' => '2026-11-26' ] ], $date, 'x' );
date_default_timezone_set( $prev_tz );
mb_check( 'cutoff does not depend on the PHP time zone', 1 === count( $edge ) && 'Οκτώ μέρες' === $edge[0]['text'] );

// 12. Backfill: older dossiers first (newest first), then daily digests; one day at a time after live jobs
class MB_Fake_Wpdb {
    public $options = 'wp_options';
    public $prefix  = 'wp_';
    public $digests = [];
    public function esc_like( $t ) { return addcslashes( (string) $t, '_%\\' ); }
    public function prepare( $q, ...$a ) { return [ $q, $a ]; }
    public function get_col( $p ) {
        $like = str_replace( [ '\\_', '%' ], [ '_', '' ], (string) $p[1][0] );
        return array_values( array_filter( array_keys( $GLOBALS['OPTIONS_STORE'] ?? [] ), static function ( $n ) use ( $like ) { return 0 === strpos( (string) $n, $like ); } ) );
    }
    public function get_results( $p, $o = null ) { return array_values( $this->digests ); }
    public function get_row( $p, $o = null ) { return $this->digests[ (int) $p[1][0] ] ?? null; }
}
$saved_wpdb = $GLOBALS['wpdb'] ?? null;
$fake = new MB_Fake_Wpdb();
$GLOBALS['wpdb'] = $fake;
mb_reset();
delete_option( $B::BACKFILL_OPTION );
foreach ( [ '2026-12-01', '2026-12-02', $date ] as $d ) {
    PressHub_AI_Daily_Dossier::save( $d, mb_dossier( [ 'vasiliko' => 1 ] ) );
}
$digest = [ 'stories' => [
    [ 'key' => 'ntora', 'title' => 'Τα δημόσια έργα', 'development' => 'Η Βουλή ενέκρινε τον προϋπολογισμό.', 'status' => 'developing', 'entities' => [ 'Βουλή' ], 'source_urls' => [ 'https://example.cy/a' ], 'include' => true ],
] ];
$fake->digests = [
    7 => [ 'id' => 7, 'scope' => 'daily', 'period_start' => '2026-10-01', 'period_end' => '2026-10-01', 'edition' => 'morning', 'status' => 'active', 'content_json' => json_encode( $digest ) ],
    9 => [ 'id' => 9, 'scope' => 'daily', 'period_start' => '2026-10-02', 'period_end' => '2026-10-02', 'edition' => 'noon', 'status' => 'active', 'content_json' => json_encode( $digest ) ],
];
update_option( $B::CACHE_PREFIX . $date, [ 'vasiliko' => [ 'at' => $now, 'memories' => [] ] ], false );
mb_check( 'backfill counts older dossiers and digests, not today', 4 === $B::start_backfill() );
$bf = $B::get_backfill();
mb_check( 'dossiers first, newest first, then digests newest first', [ '2026-12-02', '2026-12-01', '2026-10-02', '2026-10-01' ] === array_column( $bf['items'], 'date' ) && 'digest' === $bf['items'][2]['source'] );
$B::queue_recall( $date, 'schengen', 'Σένγκεν' );
$live = $B::claim_next();
mb_check( 'live jobs go before the backfill', 'recall' === $live['kind'] );
$d1 = $B::claim_next();
mb_check( 'backfill hands out the newest dossier day', 'retain:dossier:2026-12-02' === $d1['id'] && 1 === count( $d1['documents'] ) );
mb_check( 'status line shows backfill progress', false !== strpos( $B::status_line(), 'Storing older coverage: 0 of 4 days done.' ) );
mb_check( 'backfill dossier day completes', true === $B::complete( $d1['id'], [], (int) $d1['attempt'] ) );
update_option( $B::RETAINED_OPTION, $B::get_retained() + [ '2026-12-01' => [ 'vasiliko' => 1 ] ], false ); // already stored live
$g = $B::claim_next();
mb_check( 'a day already stored is skipped, next is the newest digest', 'retain:digest:9' === $g['id'] );
$gd = $g['documents'][0];
mb_check( 'digest document id, time and metadata', 'digest:2026-10-02:noon:ntora' === $gd['document_id'] && '2026-10-02T12:00:00Z' === $gd['timestamp'] && 'digest' === $gd['metadata']['source'] && '2026-10-02' === $gd['metadata']['date'] );
mb_check( 'digest document text', false !== strpos( $gd['content'], 'Ημερομηνία: 2026-10-02 (μεσημεριανό δελτίο PressHub)' ) && false !== strpos( $gd['content'], 'Τι γράψαμε: Η Βουλή' ) && false !== strpos( $gd['content'], 'Πρόσωπα και φορείς: Βουλή' ) );
$B::complete( $g['id'], [], (int) $g['attempt'] );
$g2 = $B::claim_next();
mb_check( 'morning digest uses 07:00', '2026-10-01T07:00:00Z' === $g2['documents'][0]['timestamp'] );
$B::complete( $g2['id'], [], (int) $g2['attempt'] );
$bf = $B::get_backfill();
mb_check( 'backfill finishes with every day counted', ! empty( $bf['finished_at'] ) && 4 === (int) $bf['done'] && 0 === (int) $bf['failed'] );
mb_check( 'finishing clears today\'s recalls so they run again', [] === $B::get_cache( $date ) );
mb_check( 'nothing left to hand out', null === $B::claim_next() );
mb_check( 'status line says older coverage stored', false !== strpos( $B::status_line(), 'Older coverage stored on' ) );
mb_check( 'uninstall removes the backfill state', false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' ), "'presshub_ai_memory_bridge_backfill'" ) );

// 12b. Incremental backfill (2.104.0): a new run sends only what Hindsight lacks.
mb_check( 'stored digests recorded with a fingerprint', 2 === count( $B::get_stored_digests() ) && 16 === strlen( (string) ( $B::get_stored_digests()[9] ?? '' ) ) );
delete_option( $B::BACKFILL_OPTION );
mb_check( 'a second press finds nothing to send', 0 === $B::start_backfill() && ! empty( $B::get_backfill()['finished_at'] ) );
$changed = $digest;
$changed['stories'][0]['development'] = 'Η Βουλή απέρριψε τον προϋπολογισμό.';
$fake->digests[9]['content_json'] = json_encode( $changed );
PressHub_AI_Daily_Dossier::save( '2026-12-01', mb_dossier( [ 'vasiliko' => 2 ] ) );
mb_check( 'a changed digest and a changed dossier day are sent again', 2 === $B::start_backfill() && [ '2026-12-01', '2026-10-02' ] === array_column( $B::get_backfill()['items'], 'date' ) );
$fake->digests[9]['content_json'] = json_encode( $digest );
$B::queue_retain( '2026-12-01' );
$B::complete( $B::claim_next()['id'], [], 1 );
$B::queue_retain( '2026-10-01' );
$q = $B::get_queue();
$q['retain:digest:7'] = [ 'id' => 'retain:digest:7', 'kind' => 'retain', 'source' => 'digest', 'entry_id' => 7, 'date' => '2026-10-01', 'queued_at' => $B::get_queue()['retain:dossier:2026-10-01']['queued_at'] ?? 0, 'attempts' => 0 ];
unset( $q['retain:dossier:2026-10-01'] );
update_option( $B::QUEUE_OPTION, $q, false );
mb_check( 'a digest Hindsight has as it stands is not sent again', null === $B::claim_next() && ! isset( $B::get_queue()['retain:digest:7'] ) );
mb_check( 'uninstall removes the digest record', false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' ), "'presshub_ai_memory_bridge_digests'" ) );

// 13. Backfill review fixes
mb_reset();
delete_option( $B::BACKFILL_OPTION );
$fake->digests = [];
delete_option( PressHub_AI_Daily_Dossier::OPTION_PREFIX . '2026-12-02' );
$B::queue_retain( '2026-12-01' );
$liveheld = $B::claim_next(); // a live retain of 2026-12-01 is out with the worker
mb_check( 'live retain of an older day in hand', 'retain:dossier:2026-12-01' === $liveheld['id'] );
mb_check( 'backfill of one day', 1 === $B::start_backfill() );
mb_check( 'a day already queued live is counted, not stuck', null === $B::claim_next() && ! empty( $B::get_backfill()['finished_at'] ) && 1 === (int) $B::get_backfill()['done'] );

mb_reset();
delete_option( $B::RETAINED_OPTION );
$B::start_backfill();
$old = $B::claim_next();
$B::start_backfill(); // pressed again while the first run's job is out
$B::complete( $old['id'], [], (int) $old['attempt'] );
mb_check( 'a job of an earlier run is not counted in the new run', 0 === (int) $B::get_backfill()['done'] );
mb_check( 'the new run still finishes', null === $B::claim_next() && ! empty( $B::get_backfill()['finished_at'] ) );

mb_reset();
delete_option( $B::RETAINED_OPTION );
$B::start_backfill();
$bjob = $B::claim_next();
$B::fail( $bjob['id'], 'x', (int) $bjob['attempt'] );
$B::set_now( $now + 60 );
PressHub_AI_Daily_Dossier::save( $date, mb_dossier( [ 'vasiliko' => 1 ] ) );
$B::queue_retain( $date );
$next = $B::claim_next();
mb_check( 'a failed backfill job waits behind a newer live retain', 'retain:dossier:' . $date === $next['id'] );
$B::set_now( $now + $B::RETAIN_TTL + 120 );
mb_check( 'expired backfill job is counted as failed and the run finishes', null === $B::claim_next() && 1 === (int) $B::get_backfill()['failed'] && ! empty( $B::get_backfill()['finished_at'] ) );
$B::set_now( $now );

// 14. A backfill day dropped after its attempts goes back to the end once; failed jobs don't block the backfill
mb_reset();
delete_option( $B::RETAINED_OPTION );
$fake->digests = [];
foreach ( array_keys( $GLOBALS['OPTIONS_STORE'] ) as $o ) {
    if ( 0 === strpos( (string) $o, PressHub_AI_Daily_Dossier::OPTION_PREFIX ) ) {
        delete_option( $o );
    }
}
PressHub_AI_Daily_Dossier::save( '2026-12-01', mb_dossier( [ 'vasiliko' => 1 ] ) );
PressHub_AI_Daily_Dossier::save( '2026-12-02', mb_dossier( [ 'vasiliko' => 1 ] ) );
mb_check( 'two days to backfill', 2 === $B::start_backfill() );
$t = $now;
$first = $B::claim_next();
mb_check( 'newest day first', 'retain:dossier:2026-12-02' === $first['id'] );
$B::fail( $first['id'], 'down', (int) $first['attempt'] );
$other = $B::claim_next();
mb_check( 'a failed backfill job waiting out its delay lets the next day go', 'retain:dossier:2026-12-01' === $other['id'] );
$B::complete( $other['id'], [], (int) $other['attempt'] );
for ( $k = 0; $k < 2; $k++ ) {
    $t += $B::RETRY_DELAY * 4;
    $B::set_now( $t );
    $j = $B::claim_next();
    $B::fail( $j['id'], 'down', (int) $j['attempt'] );
}
$t += $B::RETRY_DELAY * 4;
$B::set_now( $t );
$again = $B::claim_next();
mb_check( 'dropped backfill day comes back once', is_array( $again ) && 'retain:dossier:2026-12-02' === $again['id'] && 1 === $again['attempt'] );
$B::complete( $again['id'], [], (int) $again['attempt'] );
$bf = $B::get_backfill();
mb_check( 'run finishes with both days stored', ! empty( $bf['finished_at'] ) && 2 === (int) $bf['done'] && 0 === (int) $bf['failed'] );
$B::set_now( $now );
$GLOBALS['wpdb'] = $saved_wpdb;

// 13. Research recalls jump ahead of earlier person/fiche recalls (behind corrections, ahead of retains).
mb_reset();
$B::set_now( $now );
$B::queue_recall( $date, 'person:one', 'Earlier person recall' );
$B::set_now( $now + 5 );
$B::queue_research_recall( $date, 'topic-a', 'Live research recall' );
$p1 = $B::claim_next();
$p2 = $B::claim_next();
mb_check( 'research recall is claimed ahead of earlier person/fiche recall', is_array( $p1 ) && 0 === strpos( (string) ( $p1['id'] ?? '' ), 'recall:research:' ) && is_array( $p2 ) && 'recall:' . $date . ':person:one' === (string) ( $p2['id'] ?? '' ) );

$B::set_now( null );
if ( $failures > 0 ) {
    fwrite( STDERR, "{$failures} of {$checks} checks failed\n" );
    exit( 1 );
}
echo "OK ({$checks} checks)\n";
