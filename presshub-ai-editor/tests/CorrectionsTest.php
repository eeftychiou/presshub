<?php
/**
 * CorrectionsTest — editor corrections in Hindsight (2.109.0).
 *
 *   1. Save: needs a fact and a usable term; a new correction queues its retain.
 *   2. Claim: editor jobs go first and only to a worker that names their kind;
 *      the correction document leaves out the wrong statement.
 *   3. Complete retain; edit while out re-queues; switching off / removing queues a forget.
 *   4. Search: queued, results stored (own document dropped, matching first).
 *   5. Invalidate: only found ids, dropped from the recall caches at once,
 *      recall leaves them out, worker result recorded; failure shown.
 *   6. Recall keeps a correction however recent, first, labelled in the block.
 *   7. Memory page section, REST passes kinds and the invalidate result, uninstall.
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
function co_check( string $label, $condition ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}

$B   = 'PressHub_AI_Memory_Bridge';
$C   = 'PressHub_AI_Corrections';
$now = strtotime( '2026-12-08 09:00:00 UTC' );
$B::set_now( $now );
$C::set_now( $now );
update_option( 'presshub_ai_dossier_enabled', 1 );
update_option( 'presshub_ai_memory_bridge_enabled', 1 );
$all_kinds = [ 'retain', 'recall', 'search', 'invalidate', 'forget' ];

// 1. Save
co_check( 'save: needs a fact', is_wp_error( $C::save( [ 'fact' => '  ', 'match' => 'Ατταλίδου' ] ) ) );
co_check( 'save: needs a usable term', is_wp_error( $C::save( [ 'fact' => 'Κάτι', 'match' => "ΕΕ\nΑΚ" ] ) ) );
co_check( 'phrase: short single word refused, stem matches inflections', '' === $C::phrase_pattern( 'ΕΕ' ) && 1 === preg_match( $C::phrase_pattern( 'Χριστοδουλίδ' ), $C::fold( 'του Χριστοδουλίδη' ) ) );
$id = $C::save( [
    'fact'  => 'Το Volt δεν έχει βουλευτές στη Βουλή που εκλέχθηκε τον Μάιο του 2026. Η Αλεξάνδρα Ατταλίδου ήταν βουλευτής του Volt το 2021–2026.',
    'wrong' => 'Η Ατταλίδου είναι βουλευτής του Volt',
    'match' => "Ατταλίδου\nAttalidou\nVolt\nVolt",
    'since' => '2026-05-24',
] );
co_check( 'save: returns an id', is_string( $id ) && '' !== $id );
$c = $C::get( $id );
co_check( 'save: terms deduplicated, active, since kept', [ 'Ατταλίδου', 'Attalidou', 'Volt' ] === $c['match'] && true === $c['active'] && '2026-05-24' === $c['since'] );
$queue = $B::get_queue();
co_check( 'save: retain of the correction queued', isset( $queue[ 'retain:correction:' . $id ] ) && 'correction' === $queue[ 'retain:correction:' . $id ]['source'] );
co_check( 'save: state pending', 'pending' === ( $c['hindsight']['retain'] ?? '' ) );

// 2. Claim
$B::queue_recall( '2026-12-08', 's1', 'Βουλή' );
$job = $B::claim_next( $all_kinds );
co_check( 'claim: correction retain goes before recalls', is_array( $job ) && 'retain:correction:' . $id === $job['id'] );
$doc = $job['documents'][0] ?? [];
co_check( 'claim: document id and source', 'correction:' . $id === ( $doc['document_id'] ?? '' ) && 'correction' === ( $doc['metadata']['source'] ?? '' ) && '2026-05-24' === ( $doc['metadata']['date'] ?? '' ) );
co_check( 'claim: document has the fact and the terms, not the wrong statement', false !== strpos( $doc['content'], 'Ατταλίδου ήταν βουλευτής' ) && false !== strpos( $doc['content'], 'Attalidou' ) && false === strpos( $doc['content'], 'είναι βουλευτής του Volt' ) );
co_check( 'claim: document has a context for Hindsight', false !== strpos( (string) ( $doc['context'] ?? '' ), 'correction' ) );

// 3. Edit while out, then complete
$C::save( [ 'fact' => $c['fact'] . ' Επεξεργασία.', 'wrong' => $c['wrong'], 'match' => $c['match'], 'since' => $c['since'] ], $id );
co_check( 'edit while out: marked to re-queue', ! empty( $B::get_queue()[ 'retain:correction:' . $id ]['requeue'] ) );
co_check( 'complete retain', true === $B::complete( 'retain:correction:' . $id, [], (int) $job['attempt'] ) );
co_check( 'complete: state done', 'done' === ( $C::get( $id )['hindsight']['retain'] ?? '' ) );
co_check( 'complete: edited correction queued again', isset( $B::get_queue()[ 'retain:correction:' . $id ] ) && empty( $B::get_queue()[ 'retain:correction:' . $id ]['claimed_at'] ) );

// Old worker (no kinds): never gets search/invalidate/forget.
$B::queue_forget( [ 'correction:zzz' ] );
$seen = [];
for ( $i = 0; $i < 5; $i++ ) {
    $j = $B::claim_next( null );
    if ( ! $j ) {
        break;
    }
    $seen[] = $j['kind'];
}
co_check( 'old worker: no forget job handed out', ! in_array( 'forget', $seen, true ) );
$forget = $B::claim_next( $all_kinds );
co_check( 'new worker: forget handed out with its documents', is_array( $forget ) && 'forget' === $forget['kind'] && [ 'correction:zzz' ] === $forget['document_ids'] );
$B::complete( $forget['id'], [], (int) $forget['attempt'] );

// 4. Search
co_check( 'find: queued', true === $C::find( $id ) );
$q = $B::get_queue()[ 'search:' . $id ] ?? null;
co_check( 'find: queries are the wrong statement, the fact and the terms', is_array( $q ) && 'Η Ατταλίδου είναι βουλευτής του Volt' === $q['queries'][0] && in_array( 'Attalidou', $q['queries'], true ) );
co_check( 'find: state pending', 'pending' === $C::get( $id )['hindsight']['search']['status'] );
delete_option( $B::QUEUE_OPTION );
$C::find( $id );
$sj = $B::claim_next( $all_kinds );
co_check( 'claim: search payload', 'search' === $sj['kind'] && ! empty( $sj['queries'] ) && $B::SEARCH_LIMIT === $sj['limit'] );
$B::complete( $sj['id'], [ 'memories' => [
    [ 'id' => 'm-other', 'text' => 'Η Βουλή ψήφισε τον προϋπολογισμό.', 'date' => '2026-11-01' ],
    [ 'id' => 'm-wrong', 'text' => 'Η βουλευτής του Volt Αλεξάνδρα Ατταλίδου δήλωσε…', 'date' => '2026-11-20T10:00:00Z', 'document_id' => 'dossier:2026-11-20:x' ],
    [ 'id' => 'm-own', 'text' => 'Διόρθωση', 'document_id' => 'correction:' . $id ],
    [ 'id' => 'bad id!', 'text' => 'refused' ],
] ], (int) $sj['attempt'] );
$found = $C::get( $id )['hindsight']['search'];
co_check( 'search done: status and ids, own document and bad ids dropped', 'done' === $found['status'] && [ 'm-wrong', 'm-other' ] === array_column( $found['memories'], 'id' ) );
co_check( 'search done: date cut to the day', '2026-11-20' === $found['memories'][0]['date'] );

// 5. Invalidate
update_option( $B::CACHE_PREFIX . '2026-12-08', [ 's1' => [ 'at' => $now, 'memories' => [
    [ 'text' => 'Η βουλευτής του Volt Αλεξάνδρα Ατταλίδου δήλωσε…', 'date' => '2026-11-20', 'id' => 'm-wrong' ],
    [ 'text' => 'Άλλο', 'date' => '2026-11-10', 'id' => 'm-keep' ],
] ] ], false );
co_check( 'invalidate: unknown ids refused', is_wp_error( $C::invalidate( $id, [ 'not-found' ] ) ) );
co_check( 'invalidate: one queued', 1 === $C::invalidate( $id, [ 'm-wrong', 'not-found' ] ) );
$cache = $B::get_cache( '2026-12-08' );
co_check( 'invalidate: dropped from the recall cache at once', [ 'm-keep' ] === array_column( $cache['s1']['memories'], 'id' ) );
co_check( 'invalidate: left the search list', [ 'm-other' ] === array_column( $C::get( $id )['hindsight']['search']['memories'], 'id' ) );
co_check( 'invalidate: recall leaves it out', [] === array_filter( $B::clean_memories( [ [ 'id' => 'm-wrong', 'text' => 'x', 'date' => '2026-10-01' ] ], '2026-12-08', 's1' ) ) );
$ij = null;
foreach ( $B::get_queue() as $j ) {
    if ( 'invalidate' === $j['kind'] ) {
        $ij = $j;
    }
}
co_check( 'invalidate: job carries ids and reason', is_array( $ij ) && [ 'm-wrong' ] === $ij['memory_ids'] && false !== strpos( $ij['reason'], $id ) );
$claimed = $B::claim_next( $all_kinds );
co_check( 'invalidate: claim payload', 'invalidate' === $claimed['kind'] && [ 'm-wrong' ] === $claimed['memory_ids'] );
$B::fail( $claimed['id'], 'This Hindsight cannot invalidate memories', (int) $claimed['attempt'] );
co_check( 'invalidate failure: error shown on the correction', false !== strpos( (string) $C::get( $id )['hindsight']['error'], 'cannot invalidate' ) );
$B::set_now( $now + 3600 );
$claimed = $B::claim_next( $all_kinds );
$B::complete( $claimed['id'], [ 'invalidated' => [ 'm-wrong' ], 'missing' => [] ], (int) $claimed['attempt'] );
co_check( 'invalidate done: recorded', 'done' === $C::get( $id )['hindsight']['invalidated']['m-wrong']['status'] );
$B::set_now( $now );

// 6. Recall keeps a correction, first and labelled
$mem = $B::clean_memories( [
    [ 'id' => 'o1', 'text' => 'Παλιό θέμα', 'date' => '2026-10-01' ],
    [ 'id' => 'f1', 'text' => 'Η Ατταλίδου δεν είναι πια βουλευτής.', 'date' => '2026-12-08', 'document_id' => 'correction:' . $id, 'metadata' => [ 'date' => '2026-05-24' ] ],
], '2026-12-08', 's1' );
co_check( 'recall: correction kept though recent, first, with its date', 'f1' === ( $mem[0]['id'] ?? '' ) && ! empty( $mem[0]['correction'] ) && '2026-05-24' === $mem[0]['date'] && 'o1' === ( $mem[1]['id'] ?? '' ) );
update_option( $B::CACHE_PREFIX . '2026-12-08', [ 's1' => [ 'at' => $now, 'memories' => $mem ] ], false );
$block = $B::recall_block( '2026-12-08', [ 's1' => [ 'title' => 'Βουλή' ] ] );
co_check( 'recall block: correction labelled as overriding', false !== strpos( $block, 'ΔΙΟΡΘΩΣΗ ΤΗΣ ΣΥΝΤΑΞΗΣ (2026-05-24, υπερισχύει)' ) );

// Review fixes: error cleared after success; switched-off correction left out of recall;
// a retain finishing after switch-off does not mark it stored; TTL expiry shows; error codes.
$C::job_failed( $id, 'search', 'temporary', false );
co_check( 'error: noted on a retryable failure', 'temporary' === $C::get( $id )['hindsight']['error'] );
$C::search_done( $id, [] );
co_check( 'error: cleared after a later success', '' === $C::get( $id )['hindsight']['error'] );
co_check( 'error codes: message from the code, no free text', 'Write the correct fact.' === $C::error_text( 'no_fact' ) && false === strpos( $C::error_text( '<script>' ), 'script' ) );
delete_option( $B::QUEUE_OPTION );
$C::find( $id );
$B::set_now( $now + $B::RETAIN_TTL + 10 );
$B::claim_next( $all_kinds );
co_check( 'ttl: expired search shows failed', 'failed' === $C::get( $id )['hindsight']['search']['status'] );
$B::set_now( $now );

// Switch off and remove
delete_option( $B::QUEUE_OPTION );
$C::save( [ 'fact' => $C::get( $id )['fact'], 'match' => $c['match'], 'active' => false ], $id );
$kinds = array_column( $B::get_queue(), 'kind' );
co_check( 'switch off: forget queued, no retain', in_array( 'forget', $kinds, true ) && ! in_array( 'retain', $kinds, true ) );
co_check( 'switch off: document is null', null === $C::document( $id ) );
co_check( 'switch off: recall leaves its memory out', [] === $B::clean_memories( [ [ 'id' => 'f1', 'text' => 'x', 'document_id' => 'correction:' . $id ] ], '2026-12-08', 's1' ) );
$C::retained( $id );
co_check( 'switch off: a late retain does not mark it stored', 'removed' === $C::get( $id )['hindsight']['retain'] );
co_check( 'remove', true === $C::delete( $id ) && null === $C::get( $id ) );
co_check( 'remove: invalidated ids still left out of recall', isset( $C::invalidated_ids()['m-wrong'] ) );

// 7. Page, REST, uninstall
$id2  = $C::save( [ 'fact' => 'Σωστό γεγονός για <b>κάποιον</b>', 'match' => 'Κάποιος Άνθρωπος' ] );
$html = $C::build_section( [] );
co_check( 'page: section with anchor, form and item', false !== strpos( $html, 'id="presshub-corrections"' ) && false !== strpos( $html, $C::POST_SAVE ) && false !== strpos( $html, 'Find wrong memories in Hindsight' ) );
co_check( 'page: content escaped', false === strpos( $html, '<b>κάποιον</b>' ) );
co_check( 'memory editor shows the section', false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-memory-editor.php' ), 'PressHub_AI_Corrections::build_section' ) );
delete_option( $B::QUEUE_OPTION );
$C::find( $id2 );
$r = $B::rest_claim( [ 'kinds' => [ 'search' ] ] );
co_check( 'rest: claim passes the worker kinds', 'search' === ( $r['job']['kind'] ?? '' ) );
co_check( 'rest: kinds() defaults and filters', [ 'retain', 'recall' ] === $B::kinds( null ) && [ 'search' ] === $B::kinds( [ 'search', 'evil' ] ) );
$uninstall = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
co_check( 'uninstall lists the stores', false !== strpos( $uninstall, "'presshub_ai_corrections'" ) && false !== strpos( $uninstall, "'presshub_ai_corrections_invalidated'" ) );

if ( $failures > 0 ) {
    fwrite( STDERR, "{$failures} of {$checks} checks failed\n" );
    exit( 1 );
}
echo "CorrectionsTest: OK ({$checks} checks)\n";
