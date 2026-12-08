<?php
/**
 * PeopleMemoryTest — person profiles kept in Hindsight, recalled on demand (2.110.0).
 *
 * Test cases:
 *   1. A fiche change queues the people retain; the job sends one document per
 *      profile (not excluded), an edited fiche is marked as checked, and a
 *      sighting alone does not send the profile again.
 *   2. complete() records what Hindsight has; a changed fiche goes in the next job.
 *   3. A merged fiche's old profile is replaced by a "same person as" note.
 *   4. A dossier refresh queues a recall per person the stories name.
 *   5. Person memories: the day itself left out, the profile kept, capped.
 *   6. Stakeholders::apply(): with the bridge on, the block is what Hindsight
 *      recalled (no generated role); a person not recalled yet gets a recall
 *      queued; with the bridge off, the stored fiche as before.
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
function pm_check( string $label, $condition ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}

$B    = 'PressHub_AI_Memory_Bridge';
$S    = 'PressHub_AI_Stakeholders';
$date = '2026-12-04';
$B::set_now( strtotime( '2026-12-04 10:00:00 UTC' ) );
$B::register_hooks();
update_option( 'presshub_ai_dossier_enabled', 1 );
update_option( 'presshub_ai_memory_bridge_enabled', 1 );
add_filter( 'presshub_ai_stakeholders_enabled', '__return_true' );

function pm_reset(): void {
    foreach ( [ PressHub_AI_Memory_Bridge::QUEUE_OPTION, PressHub_AI_Memory_Bridge::PEOPLE_OPTION, PressHub_AI_Memory_Bridge::STATUS_OPTION, PressHub_AI_Memory_Bridge::CACHE_PREFIX . '2026-12-04', PressHub_AI_Stakeholders::OPTION ] as $o ) {
        delete_option( $o );
    }
}

function pm_claim_people(): ?array {
    $q = PressHub_AI_Memory_Bridge::get_queue();
    foreach ( $q as $id => $job ) {
        if ( 'retain:people' !== $id ) {
            unset( $q[ $id ] );
        }
    }
    update_option( PressHub_AI_Memory_Bridge::QUEUE_OPTION, $q );
    return PressHub_AI_Memory_Bridge::claim_next();
}

// 1. Retain
pm_reset();
$S::merge_people( [
    [ 'name' => 'Αλεξάνδρα Ατταλίδου', 'role' => 'Βουλευτής Volt', 'party' => 'Volt', 'positions' => [ [ 'topic' => 'Μεταναστευτικό', 'position' => 'Ζητά ενιαία πολιτική.' ] ] ],
    [ 'name' => 'Νίκος Χριστοδουλίδης', 'role' => 'Πρόεδρος της Δημοκρατίας' ],
    [ 'name' => 'Ψεύτικο Πρόσωπο', 'role' => 'Κανένας' ],
], '2026-12-01', '2026-12-01-morning' );
$S::save_edit( 'ψευτικο-προσωπο', [ 'excluded' => true ] );
$q = $B::get_queue();
pm_check( 'a fiche change queues the people retain', isset( $q['retain:people'] ) && 'people' === $q['retain:people']['source'] );
$S::save_edit( 'νικοσ-χριστοδουλιδησ', [ 'role' => 'Πρόεδρος της Κυπριακής Δημοκρατίας', 'locked' => false ] );
pm_check( 'still one people job', 1 === count( array_filter( array_keys( $B::get_queue() ), static function ( $k ) { return 'retain:people' === $k; } ) ) );
$job = pm_claim_people();
pm_check( 'people job claimed', is_array( $job ) && 'retain' === $job['kind'] );
$docs = [];
foreach ( (array) ( $job['documents'] ?? [] ) as $d ) {
    $docs[ $d['document_id'] ] = $d;
}
pm_check( 'one document per profile, excluded left out', 2 === count( $docs ) && isset( $docs['person:αλεξανδρα-ατταλιδου'], $docs['person:νικοσ-χριστοδουλιδησ'] ) );
$att = $docs['person:αλεξανδρα-ατταλιδου'];
pm_check( 'generated role is phrased as reported', false !== strpos( $att['content'], 'Ιδιότητα όπως αναφέρθηκε στην κάλυψη: Βουλευτής Volt' ) && '0' === $att['metadata']['verified'] );
pm_check( 'positions in the profile', false !== strpos( $att['content'], '2026-12-01, Μεταναστευτικό: Ζητά ενιαία πολιτική.' ) );
pm_check( 'profile dated by its last sighting', '2026-12-01T12:00:00Z' === $att['timestamp'] && 'PressHub person profile' === $att['context'] );
$nc = $docs['person:νικοσ-χριστοδουλιδησ'];
pm_check( 'edited fiche marked as checked', false !== strpos( $nc['content'], 'Ιδιότητα (επιβεβαιωμένη): Πρόεδρος της Κυπριακής Δημοκρατίας' ) && '1' === $nc['metadata']['verified'] && false !== strpos( $nc['context'], 'checked by the editors' ) );
pm_check( 'worker does not see the sent list', ! isset( $job['sent'] ) );

// 2. Complete
pm_check( 'people retain completes', true === $B::complete( $job['id'], [] ) );
$stored = $B::get_stored_people();
pm_check( 'stored profiles recorded', 2 === count( $stored ) && 'Αλεξάνδρα Ατταλίδου' === $stored['αλεξανδρα-ατταλιδου']['name'] );
pm_check( 'nothing pending after complete', [] === $B::pending_people()['documents'] && ! isset( $B::get_queue()['retain:people'] ) );
$S::merge_people( [ [ 'name' => 'Αλεξάνδρα Ατταλίδου' ] ], '2026-12-03', '2026-12-03-morning' );
pm_check( 'a sighting alone sends nothing', [] === $B::pending_people()['documents'] );
$S::merge_people( [ [ 'name' => 'Αλεξάνδρα Ατταλίδου', 'positions' => [ [ 'topic' => 'Κλίμα', 'position' => 'Στηρίζει τον στόχο του 2040.' ] ] ] ], '2026-12-03', '2026-12-03-noon' );
$p = $B::pending_people();
pm_check( 'a new position sends the profile again', 1 === count( $p['documents'] ) && 'person:αλεξανδρα-ατταλιδου' === $p['documents'][0]['document_id'] );
$job = pm_claim_people();
$B::complete( $job['id'], [] );

// 3. Merge
$S::merge_people( [ [ 'name' => 'Α. Ατταλίδου Volt' ] ], '2026-12-03', '2026-12-03-noon' );
$job = pm_claim_people();
$B::complete( $job['id'], [] );
pm_check( 'duplicate stored', isset( $B::get_stored_people()['α-ατταλιδου-volt'] ) );
$S::merge_fiches( 'αλεξανδρα-ατταλιδου', 'α-ατταλιδου-volt' );
$p = $B::pending_people();
$ids = array_column( $p['documents'], 'document_id' );
pm_check( 'merged profile replaced by a note', in_array( 'person:α-ατταλιδου-volt', $ids, true ) );
foreach ( $p['documents'] as $d ) {
    if ( 'person:α-ατταλιδου-volt' === $d['document_id'] ) {
        pm_check( 'note names the other person', false !== strpos( $d['content'], 'είναι το ίδιο με «Αλεξάνδρα Ατταλίδου»' ) );
    }
}
$job = pm_claim_people();
$B::complete( $job['id'], [] );
pm_check( 'merge note sent once', ! empty( $B::get_stored_people()['α-ατταλιδου-volt']['merged'] ) && [] === $B::pending_people()['documents'] );
$st = $B::get_stored_people();
$st['gone-person'] = [ 'fp' => 'x', 'name' => 'Κάποιος Άλλος' ];
update_option( $B::PEOPLE_OPTION, $st );
$B::queue_people_retain();
pm_check( 'a dropped fiche is only forgotten', null === pm_claim_people() && ! isset( $B::get_stored_people()['gone-person'] ) );

// 4. Recall queued on dossier refresh
$dos = PressHub_AI_Daily_Dossier::empty_dossier( $date );
$dos['stories']['volt'] = [ 'key' => 'volt', 'title' => 'Η Ατταλίδου για το Volt', 'summary' => 'Η Αλεξάνδρα Ατταλίδου μίλησε για τη Volt.', 'revision' => 1, 'facts' => [], 'quotes' => [], 'sources' => [] ];
delete_option( $B::QUEUE_OPTION );
$B::on_dossier_refreshed( $date, $dos );
$q   = $B::get_queue();
$rid = 'recall:' . $date . ':person:αλεξανδρα-ατταλιδου';
pm_check( 'person named in the dossier gets a recall', isset( $q[ $rid ] ) && false !== strpos( $q[ $rid ]['query'], 'Αλεξάνδρα Ατταλίδου' ) );
pm_check( 'person not named gets none', ! isset( $q[ 'recall:' . $date . ':person:νικοσ-χριστοδουλιδησ' ] ) );

// 5. Recall result
foreach ( $q as $id => $j ) {
    if ( $id !== $rid ) {
        unset( $q[ $id ] );
    }
}
update_option( $B::QUEUE_OPTION, $q );
$r = $B::claim_next();
pm_check( 'person recall asks for more', $rid === $r['id'] && 2 * $B::RECALL_LIMIT === $r['limit'] );
$B::complete( $rid, [ 'memories' => [
    [ 'text' => 'Η Ατταλίδου εξελέγη βουλευτής της Volt το 2021.', 'date' => '2021-05-30T00:00:00Z', 'document_id' => 'dossier:2021-05-30:x' ],
    [ 'text' => 'Η Volt δεν εξέλεξε βουλευτή στις εκλογές του Μαΐου 2026.', 'date' => '2026-05-25', 'document_id' => 'dossier:2026-05-25:y' ],
    [ 'text' => 'Δήλωση της Ατταλίδου σήμερα.', 'date' => '2026-12-04', 'document_id' => 'dossier:2026-12-04:volt' ],
    [ 'text' => 'Χθεσινή δήλωση για το κλίμα.', 'date' => '2026-12-03', 'document_id' => 'digest:2026-12-03:noon:k' ],
    [ 'text' => 'Ιδιότητα: πρώην βουλευτής.', 'date' => '', 'document_id' => 'person:αλεξανδρα-ατταλιδου' ],
] ] );
$mem   = $B::person_memories( $date, 'αλεξανδρα-ατταλιδου' );
$texts = array_column( (array) $mem, 'text' );
pm_check( 'the day itself is left out, yesterday kept', ! in_array( 'Δήλωση της Ατταλίδου σήμερα.', $texts, true ) && in_array( 'Χθεσινή δήλωση για το κλίμα.', $texts, true ) );
pm_check( 'the profile is kept without a date', in_array( 'Ιδιότητα: πρώην βουλευτής.', $texts, true ) );
$other = $B::clean_memories( [ [ 'text' => 'Άλλο πρόσωπο σήμερα.', 'date' => '2026-12-04', 'document_id' => 'person:νικοσ-χριστοδουλιδησ' ] ], $date, 'person:αλεξανδρα-ατταλιδου' );
pm_check( "another person's profile gets no date pass", [] === $other );
pm_check( 'older coverage kept', 4 === count( $mem ) );
pm_check( 'not recalled yet: null', null === $B::person_memories( $date, 'νικοσ-χριστοδουλιδησ' ) );

// 6. apply() (the merge marked her fiche edited; make it generated again)
$all = get_option( $S::OPTION );
$all['αλεξανδρα-ατταλιδου']['origin'] = 'generated';
update_option( $S::OPTION, $all );
delete_option( $B::QUEUE_OPTION );
$user = 'Σήμερα η Αλεξάνδρα Ατταλίδου και ο Νίκος Χριστοδουλίδης μίλησαν.';
$out  = $S::apply( 'SYS', $user, 'podcast_script' );
pm_check( 'memory block in the prompt', false !== strpos( $out, 'ΤΙ ΞΕΡΟΥΜΕ ΓΙΑ ΤΑ ΠΡΟΣΩΠΑ' ) && false !== strpos( $out, '[2026-05-25] Η Volt δεν εξέλεξε βουλευτή' ) );
pm_check( 'generated role not used', false === strpos( $out, 'Βουλευτής Volt' ) );
pm_check( 'checked role shown for the edited fiche', false !== strpos( $out, 'Νίκος Χριστοδουλίδης — Πρόεδρος της Κυπριακής Δημοκρατίας (επιβεβαιωμένο από τη σύνταξη)' ) );
pm_check( 'stored positions not used', false === strpos( $out, 'Στηρίζει τον στόχο του 2040' ) );
pm_check( 'person not recalled yet gets a recall queued', isset( $B::get_queue()[ 'recall:' . $date . ':person:νικοσ-χριστοδουλιδησ' ] ) );
$la = $S::last_applied();
pm_check( 'recorded for the generation record', is_array( $la ) && in_array( 'αλεξανδρα-ατταλιδου', $la['people'], true ) );
update_option( 'presshub_ai_memory_bridge_enabled', 0 );
$out = $S::apply( 'SYS', $user, 'podcast_script' );
pm_check( 'bridge off: stored fiche as before', false !== strpos( $out, 'ΦΑΚΕΛΟΙ ΠΡΟΣΩΠΩΝ' ) && false !== strpos( $out, 'Βουλευτής Volt' ) );
pm_check( 'bridge off: no people retain queued', ( function () use ( $S, $B ) {
    delete_option( $B::QUEUE_OPTION );
    $S::merge_people( [ [ 'name' => 'Νέο Πρόσωπο Δοκιμής' ] ], '2026-12-04', '2026-12-04-morning' );
    return [] === $B::get_queue();
} )() );

echo "PeopleMemoryTest: {$checks} checks, {$failures} failures" . ( 0 === $failures ? " OK" : "" ) . "\n";
exit( $failures > 0 ? 1 : 0 );
