<?php
/**
 * FicheMemoryTest — policy fiches and long-term memory (2.103.0).
 *
 *  1. A dossier refresh queues a recall per unlocked policy fiche the stories
 *     mention (title and aliases), none when one is cached, none with fiches off.
 *  2. Fiche recalls keep MAX_PER_FICHE memories and ask for twice the limit.
 *  3. The updater gets older coverage only for fiches with a cached recall
 *     (unseen memories, capped), queues a recall for the others, and adds the
 *     history rules to the prompt; nothing extra with the bridge off.
 *  4. "history" items become suggestions (dated, from a date sent, earlier
 *     than the brief, no duplicates); the core and record stay unchanged;
 *     sent memories are not sent again.
 *  5. Accepting one adds it to the timeline or the claims register and leaves
 *     the core and its version alone; dismissing drops it.
 *  6. The edit page labels these suggestions.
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
function fm_check( string $label, $condition ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}

$P    = 'PressHub_AI_Policy_Fiches';
$B    = 'PressHub_AI_Memory_Bridge';
$date = '2026-12-04';
$B::set_now( strtotime( '2026-12-04 10:00:00 UTC' ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'edit_others_posts' ];

function fm_reset(): void {
    foreach ( [ PressHub_AI_Memory_Bridge::QUEUE_OPTION, PressHub_AI_Memory_Bridge::RETAINED_OPTION, PressHub_AI_Memory_Bridge::STATUS_OPTION, PressHub_AI_Memory_Bridge::CACHE_PREFIX . '2026-12-04' ] as $o ) {
        delete_option( $o );
    }
}
fm_reset();
delete_option( $P::OPTION );
update_option( 'presshub_ai_dossier_enabled', 1 );
update_option( 'presshub_ai_memory_bridge_enabled', 1 );
add_filter( 'presshub_ai_policy_fiches_enabled', '__return_true' );

$pensions = $P::create( 'Συνταξιοδοτική μεταρρύθμιση', [ 'aliases' => [ 'συντάξεις', 'συνταξιούχοι' ], 'status' => 'published', 'principles' => 'Ποιος πληρώνει.' ] );
$housing  = $P::create( 'Στεγαστική πολιτική', [ 'aliases' => [ 'στέγαση' ] ] );
$water    = $P::create( 'Λειψυδρία', [ 'aliases' => [ 'αφαλάτωση' ], 'locked' => true ] );
$tax      = $P::create( 'Φορολογική μεταρρύθμιση', [ 'aliases' => [ 'φορολογία' ] ] );

$dossier = PressHub_AI_Daily_Dossier::empty_dossier( $date );
$dossier['stories']['s1'] = [ 'key' => 's1', 'title' => 'Οι συνταξιούχοι περιμένουν', 'summary' => 'Η αύξηση των συντάξεων καθυστερεί.', 'revision' => 1 ];
$dossier['stories']['s2'] = [ 'key' => 's2', 'title' => 'Στέγαση και ενοίκια', 'summary' => 'Και η αφαλάτωση στη Λεμεσό.', 'revision' => 1 ];

// 1. Recalls queued on a dossier refresh.
$B::on_dossier_refreshed( $date, $dossier );
$queue = $B::get_queue();
fm_check( 'refresh: recall for a mentioned published fiche', isset( $queue[ 'recall:' . $date . ':fiche:' . $pensions ] ) );
fm_check( 'refresh: drafts are recalled too', isset( $queue[ 'recall:' . $date . ':fiche:' . $housing ] ) );
fm_check( 'refresh: locked fiche skipped', ! isset( $queue[ 'recall:' . $date . ':fiche:' . $water ] ) );
fm_check( 'refresh: fiche not mentioned skipped', ! isset( $queue[ 'recall:' . $date . ':fiche:' . $tax ] ) );
$q = (string) ( $queue[ 'recall:' . $date . ':fiche:' . $pensions ]['query'] ?? '' );
fm_check( 'refresh: query is the title and aliases', 'Συνταξιοδοτική μεταρρύθμιση, συντάξεις, συνταξιούχοι' === $q );
fm_check( 'refresh: story recalls still queued', isset( $queue[ 'recall:' . $date . ':s1' ] ) && isset( $queue[ 'recall:' . $date . ':s2' ] ) );

fm_reset();
update_option( $B::CACHE_PREFIX . $date, [ 'fiche:' . $pensions => [ 'at' => 1, 'memories' => [] ] ], false );
$B::on_dossier_refreshed( $date, $dossier );
$queue = $B::get_queue();
fm_check( 'refresh: cached fiche not recalled again', ! isset( $queue[ 'recall:' . $date . ':fiche:' . $pensions ] ) && isset( $queue[ 'recall:' . $date . ':fiche:' . $housing ] ) );

fm_reset();
$GLOBALS['FILTERS']['presshub_ai_policy_fiches_enabled'] = [];
add_filter( 'presshub_ai_policy_fiches_enabled', '__return_false' );
$B::on_dossier_refreshed( $date, $dossier );
fm_check( 'refresh: no fiche recalls with fiches off', 0 === count( array_filter( array_keys( $B::get_queue() ), static function ( $id ) { return false !== strpos( $id, ':fiche:' ); } ) ) );
$GLOBALS['FILTERS']['presshub_ai_policy_fiches_enabled'] = [];
add_filter( 'presshub_ai_policy_fiches_enabled', '__return_true' );

// 2. Claim and complete a fiche recall.
fm_reset();
$B::queue_fiche_recall( $date, $P::get( $pensions ) );
$job = $B::claim_next();
fm_check( 'claim: fiche recall asks for twice the limit', is_array( $job ) && 2 * $B::RECALL_LIMIT === (int) ( $job['limit'] ?? 0 ) );
$raw = [];
for ( $i = 1; $i <= 12; $i++ ) {
    $raw[] = [ 'text' => 'Παλιό στοιχείο ' . $i . ' για τις συντάξεις.', 'date' => sprintf( '2026-10-%02d', $i ) ];
}
$raw[] = [ 'text' => 'Πρόσφατο στοιχείο.', 'date' => '2026-12-01' ];
$B::complete( (string) $job['id'], [ 'memories' => $raw ], (int) ( $job['attempt'] ?? 1 ) );
$mem = $B::fiche_memories( $date, $pensions );
fm_check( 'complete: fiche keeps MAX_PER_FICHE, newest first, recent left out', is_array( $mem ) && $B::MAX_PER_FICHE === count( $mem ) && '2026-10-12' === $mem[0]['date'] );
fm_check( 'fiche_memories: null when nothing recalled', null === $B::fiche_memories( $date, $housing ) );

// 3. The updater's input.
$memory = $P::memory_for_update( $date, [ $pensions => [], $housing => [] ] );
fm_check( 'update input: only the fiche with a recall', [ $pensions ] === array_keys( $memory ) );
fm_check( 'update input: at most MEMORY_PER_FICHE', $P::MEMORY_PER_FICHE === count( $memory[ $pensions ] ) );
fm_check( 'update input: recall queued for the fiche without one', isset( $B::get_queue()[ 'recall:' . $date . ':fiche:' . $housing ] ) );
$block = $P::memory_block( $memory, $P::all() );
fm_check( 'update input: block names the fiche and dates each item', false !== strpos( $block, '### ' . $pensions ) && false !== strpos( $block, '- 2026-10-12: Παλιό στοιχείο 12' ) );

class FM_Mock_Client extends PressHub_AI_API_Client {
    public $sys = '';
    public $user = '';
    public $reply = '';
    public function __construct() {}
    public function set_action( string $action ): PressHub_AI_API_Client { return $this; }
    public function call_provider( $sys_prompt, $user_prompt, $json_mode = false, $files = [], $temperature = null, array $metadata = [] ) {
        $this->sys  = $sys_prompt;
        $this->user = $user_prompt;
        return $this->reply;
    }
}
$mock = new FM_Mock_Client();
$GLOBALS['POSTS_STORE'][88] = [ 'ID' => 88, 'post_content' => '<p>Οι συνταξιούχοι περιμένουν την αύξηση των συντάξεων.</p>', 'post_date' => '2026-12-04 07:00:00', 'post_status' => 'publish' ];
update_post_meta( 88, '_presshub_briefing_date', $date );
update_post_meta( 88, '_presshub_briefing_edition', 'morning' );

$before = $P::get( $pensions );
$mock->reply = json_encode( [ 'fiches' => [ [
    'slug'    => $pensions,
    'history' => [
        [ 'kind' => 'timeline', 'date' => '2026-10-12', 'text' => 'Ανακοινώθηκε η αύξηση έως 100 ευρώ.' ],
        [ 'kind' => 'claim', 'date' => '2026-10-11', 'text' => 'Η Βουλή μπλοκάρει την αύξηση.', 'by' => 'Κυβέρνηση' ],
        [ 'kind' => 'timeline', 'date' => '2026-12-04', 'text' => 'Σημερινό, δεν μπαίνει.' ],
        [ 'kind' => 'timeline', 'date' => '2026-09-01', 'text' => 'Ημερομηνία που δεν στάλθηκε.' ],
        [ 'kind' => 'timeline', 'date' => '2026-10-10', 'text' => 'ανακοινώθηκε η ΑΥΞΗΣΗ έως 100 ευρώ.' ],
    ],
] ], 'new_topics' => [] ], JSON_UNESCAPED_UNICODE );
$res = $P::update_from_post( 88, $mock );
$f   = $P::get( $pensions );
fm_check( 'update: history rules in the system prompt', false !== strpos( $mock->sys, '"history"' ) && false === strpos( $mock->sys, '{date}' ) );
fm_check( 'update: older coverage after the brief', false !== strpos( $mock->user, 'Παλαιότερη κάλυψη' ) && strpos( $mock->user, 'Κείμενο Ενημέρωσης' ) < strpos( $mock->user, 'Παλαιότερη κάλυψη' ) );
fm_check( 'update: two history suggestions', is_array( $res ) && 2 === $res['history'] && 2 === count( $f['suggestions'] ) );
$by_field = array_column( $f['suggestions'], null, 'field' );
fm_check( 'update: timeline suggestion dated from memory', 'memory' === ( $by_field['timeline']['source'] ?? '' ) && '2026-10-12' === $by_field['timeline']['on'] && $date === $by_field['timeline']['date'] );
fm_check( 'update: claim suggestion keeps who said it', 'Κυβέρνηση' === ( $by_field['claims']['by'] ?? '' ) && '2026-10-11' === $by_field['claims']['on'] );
fm_check( 'update: core, timeline and claims unchanged', $before['principles'] === $f['principles'] && $before['version'] === $f['version'] && $before['timeline'] === $f['timeline'] && $before['claims'] === $f['claims'] );
fm_check( 'update: sent memories marked seen', $P::MEMORY_PER_FICHE === count( $f['memory_seen'] ) );
$again = $P::memory_for_update( $date, [ $pensions => [] ] );
fm_check( 'update: seen memories not sent again', $B::MAX_PER_FICHE - $P::MEMORY_PER_FICHE === count( $again[ $pensions ] ?? [] ) );

// A history item for a fiche that got no older coverage is ignored.
$stats = $P::merge_update( [ 'fiches' => [ [ 'slug' => $housing, 'history' => [ [ 'kind' => 'timeline', 'date' => '2026-10-01', 'text' => 'Χωρίς μνήμη.' ] ] ] ] ], $date, $date . '-noon', '', [ $housing ] );
fm_check( 'merge: history ignored without memory', 0 === $stats['history'] && empty( $P::get( $housing )['suggestions'] ) );
// A core suggestion cannot pose as a record one.
$P::merge_update( [ 'fiches' => [ [ 'slug' => $housing, 'suggestions' => [ [ 'field' => 'timeline', 'text' => 'Κάτι.' ] ] ] ] ], $date, $date . '-noon', '', [ $housing ] );
fm_check( 'merge: updater suggestion stays a core field', 'facts' === ( $P::get( $housing )['suggestions'][0]['field'] ?? '' ) );

// 4. Accept and dismiss.
$tl = $by_field['timeline'];
$cl = $by_field['claims'];
$after = $P::resolve_suggestion( $pensions, $tl['id'], true, 3 );
fm_check( 'accept: timeline item with the older date', is_array( $after ) && '2026-10-12' === ( $after['timeline'][0]['date'] ?? '' ) && 'Ανακοινώθηκε η αύξηση έως 100 ευρώ.' === $after['timeline'][0]['text'] );
fm_check( 'accept: core version unchanged', $before['version'] === $after['version'] && $before['principles'] === $after['principles'] );
$after = $P::resolve_suggestion( $pensions, $cl['id'], true, 3 );
$claim = $after['claims'][0] ?? [];
fm_check( 'accept: claim unchecked, dated, attributed', 'Η Βουλή μπλοκάρει την αύξηση.' === ( $claim['claim'] ?? '' ) && 'unchecked' === $claim['status'] && '2026-10-11' === $claim['date'] && 'Κυβέρνηση' === $claim['by'] );
fm_check( 'accept: suggestions cleared', empty( $after['suggestions'] ) );

$P::merge_update( [ 'fiches' => [ [ 'slug' => $pensions, 'history' => [ [ 'kind' => 'timeline', 'date' => '2026-10-05', 'text' => 'Άλλο στοιχείο.' ] ] ] ] ], $date, $date . '-noon', '', [ $pensions ], [ $pensions => [ [ 'text' => 'x', 'date' => '2026-10-05' ] ] ] );
$f = $P::get( $pensions );
fm_check( 'merge: history accepted already is not suggested again', 1 === count( $f['suggestions'] ) );
$P::resolve_suggestion( $pensions, $f['suggestions'][0]['id'], false, 3 );
$f = $P::get( $pensions );
fm_check( 'dismiss: dropped, record unchanged', empty( $f['suggestions'] ) && 1 === count( $f['timeline'] ) );

// 5. Edit page label.
$P::merge_update( [ 'fiches' => [ [ 'slug' => $pensions, 'history' => [ [ 'kind' => 'claim', 'date' => '2026-10-06', 'text' => 'Ισχυρισμός.', 'by' => 'ΑΚΕΛ' ] ] ] ] ], $date, $date . '-noon', '', [ $pensions ], [ $pensions => [ [ 'text' => 'y', 'date' => '2026-10-06' ] ] ] );
$edit = new ReflectionMethod( $P, 'edit_page' );
$edit->setAccessible( true );
$html = (string) $edit->invoke( null, $P::get( $pensions ) );
fm_check( 'page: older coverage label with its date and speaker', false !== strpos( $html, 'Claim from older coverage (2026-10-06), for the claims register' ) && false !== strpos( $html, '(ΑΚΕΛ)' ) );
fm_check( 'page: note that accepting leaves the core alone', false !== strpos( $html, 'not the core' ) );
fm_check( 'page: heading for older coverage only', false !== strpos( $html, 'Suggestions from older coverage' ) && false === strpos( $html, 'Suggested changes to the core' ) );

// 6. Bridge off: no extra input.
update_option( 'presshub_ai_memory_bridge_enabled', 0 );
fm_check( 'bridge off: no older coverage', [] === $P::memory_for_update( $date, [ $pensions => [] ] ) && null === $B::fiche_memories( $date, $pensions ) );
fm_check( 'bridge off: nothing queued', false === $B::queue_fiche_recall( $date, $P::get( $tax ) ) );
fm_check( 'asset: history rules prompt exists', is_readable( dirname( __DIR__ ) . '/assets/prompts/memory/policy_history.txt' ) );

fm_reset();
delete_option( $P::OPTION );

if ( $failures > 0 ) {
    echo "FicheMemoryTest: {$failures} of {$checks} checks failed\n";
    exit( 1 );
}
echo "FicheMemoryTest: OK ({$checks} checks)\n";
