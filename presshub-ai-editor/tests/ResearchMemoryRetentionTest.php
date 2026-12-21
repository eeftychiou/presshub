<?php
/**
 * #449 (#411 slice 5B): published research articles are retained in long-term
 * memory through the existing bridge; drafts, previews, held or unpublished
 * articles never are; memory off leaves every prompt unchanged.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { $GLOBALS['REST_ROUTES'][ $ns . $route ] = $args; return true; } }
if ( ! function_exists( 'get_post_status' ) ) {
    function get_post_status( $post ) {
        $id = is_object( $post ) ? (int) $post->ID : (int) $post;
        return (string) ( $GLOBALS['POSTS_STORE'][ $id ]['post_status'] ?? '' );
    }
}
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$failures = 0;
$checks   = 0;
function mr_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$B = 'PressHub_AI_Memory_Bridge';
$H = 'PressHub_AI_Journalist_History';
mr_check( 'retention helpers exist', method_exists( $B, 'queue_research_retain' ) && method_exists( $B, 'research_document' ) );
if ( ! method_exists( $B, 'queue_research_retain' ) || ! method_exists( $B, 'research_document' ) ) {
    echo "ResearchMemoryRetentionTest: {$checks} checks, {$failures} failed (retention helpers missing).\n";
    exit( 1 );
}
$B::register_hooks();
$H::register_hooks();
$H::create_table();
$now = strtotime( '2026-12-20 16:00:00 UTC' );
$B::set_now( $now );

$reset = static function (): void {
    $GLOBALS['OPTIONS_STORE'] = [
        'presshub_ai_dossier_enabled' => 1,
        'presshub_ai_memory_bridge_enabled' => 1,
        'presshub_ai_memory_enabled' => 0,
    ];
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['GET_POSTS_RESULT'] = [];
    $GLOBALS['WP_INSERT_POST_COUNTER'] = 500;
    delete_option( 'presshub_ai_memory_bridge_queue' );
    delete_option( 'presshub_ai_memory_bridge_retained' );
    delete_option( 'presshub_ai_memory_bridge_digests' );
    delete_option( 'presshub_ai_memory_bridge_people' );
    delete_option( 'presshub_ai_memory_bridge_status' );
    delete_option( 'presshub_ai_memory_bridge_research_retained' );
};
$reset();

$long_body = static function ( int $repeat = 3 ): string {
    $p = '<p>Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με στόχο την ασφάλεια πεζών και ποδηλάτων. ';
    $p .= 'Σύμφωνα με την επίσημη ενημέρωση τα έργα θα εκτελεστούν σε φάσεις και οι αρμόδιες υπηρεσίες θα ενημερώνουν καθημερινά το κοινό.</p>';
    return '<h2>Οι αλλαγές</h2>' . str_repeat( $p, $repeat ) . '<h2>Πηγές</h2><ul><li><a href="https://news.example/a">Πρώτη πηγή</a></li><li><a href="https://news.example/b">Δεύτερη πηγή</a></li></ul>';
};
$sources = [
    [ 'id' => 'web1', 'ref' => 'web:1', 'url' => 'https://news.example/a', 'title' => 'Πρώτη πηγή', 'date' => '2026-12-19', 'publisher' => 'News A' ],
    [ 'id' => 'web2', 'ref' => 'web:2', 'url' => 'https://news.example/b', 'title' => 'Δεύτερη πηγή', 'date' => '2026-12-19', 'publisher' => 'News B' ],
];
$make_post = static function ( string $status = 'publish', string $marker = 'published', array $meta = [], ?string $body = null, string $date = '2026-12-20', string $slug = 'roads' ) use ( $long_body, $sources ): int {
    $id = $GLOBALS['WP_INSERT_POST_COUNTER'] = ( $GLOBALS['WP_INSERT_POST_COUNTER'] ?? 500 ) + 1;
    $GLOBALS['POSTS_STORE'][ $id ] = [
        'ID' => $id, 'post_type' => 'post', 'post_status' => $status,
        'post_title' => 'Αλλαγές στους δρόμους της πόλης ' . $id,
        'post_excerpt' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο.',
        'post_content' => $body ?? $long_body( 45 ),
        'post_date_gmt' => '2026-12-20 17:30:00',
    ];
    $GLOBALS['POST_META_STORE'][ $id ] = array_merge( [
        '_presshub_research_article_date' => $date,
        '_presshub_research_article_topic_key' => $slug,
        '_presshub_research_article_story_key' => 'roads',
        '_presshub_research_article_sources' => $sources,
        '_presshub_journalist_team_state' => $marker,
    ], $meta );
    return $id;
};
$fire_publish = static function ( int $post_id, string $old = 'pending' ): void {
    $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] = 'publish';
    do_action( 'transition_post_status', 'publish', $old, (object) [ 'ID' => $post_id, 'post_type' => 'post' ] );
};

// 1. Memory off: nothing queued, prompts unchanged.
update_option( 'presshub_ai_memory_bridge_enabled', 0 );
$p_off = $make_post();
$fire_publish( $p_off );
mr_check( 'memory bridge off queues no research retain and leaves recall prompt empty', [] === $B::get_queue() && '' === $B::recall_block( '2026-12-20', [] ) );
update_option( 'presshub_ai_memory_bridge_enabled', 1 );

// 2. Draft / preview / held / pending never queue, even if called directly.
$reset();
$draft = $make_post( 'draft', 'draft' );
$preview = $make_post( 'draft', 'draft', [ '_presshub_research_article_date' => 'preview' ] );
$held = $make_post( 'pending', 'held' );
$pending = $make_post( 'pending', 'awaiting_approval' );
mr_check( 'draft, preview, held and pending posts are refused by queue_research_retain', false === $B::queue_research_retain( $draft ) && false === $B::queue_research_retain( $preview ) && false === $B::queue_research_retain( $held ) && false === $B::queue_research_retain( $pending ) && [] === $B::get_queue() );
// No publish transition means no job even after an unrelated status change.
do_action( 'transition_post_status', 'pending', 'draft', (object) [ 'ID' => $held, 'post_type' => 'post' ] );
do_action( 'transition_post_status', 'future', 'pending', (object) [ 'ID' => $pending, 'post_type' => 'post' ] );
mr_check( 'non-publish transitions queue nothing for draft/preview/held/pending articles', [] === $B::get_queue() && null === $B::research_document( $held ) );

// 3. Publish transition queues one retain job; document carries title/deck/text/cuts/sources/date.
$reset();
$post_id = $make_post();
// Record a work request with evidence cuts so they travel with the retained document.
$H::record_work_request( $post_id, [ 'date' => '2026-12-20', 'topic_key' => 'roads', 'story_key' => 'roads', 'mode' => 'team', 'brief' => [ 'title' => 'Αλλαγές στους δρόμους της πόλης' ] ], [ 'verified_sources' => $sources, 'cuts' => [ [ 'what' => 'dossier story snippets', 'reason' => 'clipped', 'limit' => 4000, 'needed' => 5200, 'kept' => 4000 ] ] ] );
$fire_publish( $post_id );
$q = $B::get_queue();
$job_id = 'retain:research:' . $post_id;
mr_check( 'publish queues one source=research retain job keyed by post id', isset( $q[ $job_id ] ) && 'retain' === $q[ $job_id ]['kind'] && 'research' === $q[ $job_id ]['source'] && $post_id === (int) $q[ $job_id ]['post_id'] && '2026-12-20' === (string) $q[ $job_id ]['date'] );
// Publishing again / repeated publish transition does not duplicate the job.
$fire_publish( $post_id, 'publish' );
mr_check( 're-publishing does not queue a duplicate job', 1 === count( $B::get_queue() ) );
$document = $B::research_document( $post_id );
mr_check( 'retained document has research doc id, date timestamp and metadata', is_array( $document ) && 'research:2026-12-20:roads' === ( $document['document_id'] ?? '' ) && '2026-12-20T17:30:00Z' === ( $document['timestamp'] ?? '' ) && 'research' === ( $document['metadata']['source'] ?? '' ) && '2026-12-20' === ( $document['metadata']['date'] ?? '' ) && $post_id === (int) ( $document['metadata']['post_id'] ?? 0 ) && 'roads' === ( $document['metadata']['story_key'] ?? '' ) );
mr_check( 'retained document content has title, deck, article text, sources and date', false !== strpos( $document['content'], 'Ημερομηνία: 2026-12-20' ) && false !== strpos( $document['content'], 'Αλλαγές στους δρόμους της πόλης' ) && false !== strpos( $document['content'], 'Νέες κυκλοφοριακές ρυθμίσεις' ) && false !== strpos( $document['content'], 'Η δημοτική αρχή ανακοίνωσε' ) && false !== strpos( $document['content'], 'https://news.example/a' ) && false !== strpos( $document['content'], 'Πρώτη πηγή' ) );
mr_check( 'retained metadata carries title/deck/sources/date/cuts and records long-text trim cut', ( $document['metadata']['title'] ?? '' ) === 'Αλλαγές στους δρόμους της πόλης ' . $post_id && false !== strpos( (string) ( $document['metadata']['deck'] ?? '' ), 'Νέες κυκλοφοριακές' ) && count( (array) ( $document['metadata']['sources'] ?? [] ) ) === 2 && (bool) ( $document['metadata']['trimmed'] ?? false ) && ! empty( $document['metadata']['cuts'] ) && false !== strpos( wp_json_encode( $document['metadata']['cuts'], JSON_UNESCAPED_UNICODE ), 'dossier story snippets' ) );
// Short body is not trimmed and still keeps sources and cuts (evidence cuts).
$short_id = $make_post( 'publish', 'published', [], '<p>Σύντομο κείμενο για τη δοκιμή.</p><p>Πηγές: <a href="https://news.example/a">A</a> <a href="https://news.example/b">B</a></p>' );
$short_doc = $B::research_document( $short_id );
mr_check( 'short article is retained untrimmed with its text and sources', is_array( $short_doc ) && empty( $short_doc['metadata']['trimmed'] ) && false !== strpos( $short_doc['content'], 'Σύντομο κείμενο για τη δοκιμή.' ) && false !== strpos( $short_doc['content'], 'news.example/a' ) && false !== strpos( $short_doc['content'], 'news.example/b' ) );
// Research-document text caps at DOCUMENT_CHARS and notes the cut.
$huge = $make_post( 'publish', 'published', [], '<p>' . str_repeat( 'Λέξη ', 4000 ) . '</p>' );
$huge_doc = $B::research_document( $huge );
mr_check( 'very long article text is clipped to DOCUMENT_CHARS with a cut recorded', is_array( $huge_doc ) && ! empty( $huge_doc['metadata']['trimmed'] ) && mb_strlen( (string) $huge_doc['metadata']['trimmed_text'] ) <= $B::DOCUMENT_CHARS + 1 && count( array_filter( (array) $huge_doc['metadata']['cuts'], static function ( $c ) { return 'text' === ( $c['what'] ?? $c['item'] ?? '' ); } ) ) >= 1 );

// 4. Claim + complete: worker payload unchanged shape; complete records status and retained doc.
$reset();
$post_id = $make_post();
$fire_publish( $post_id );
$B::queue_recall( '2026-12-20', 'roads', 'Δρόμοι' ); // recall jobs still come first
$first = $B::claim_next();
$recall_job = 'recall' === ( $first['kind'] ?? '' );
$job = null;
for ( $i = 0; $i < 4 && null !== $first; $i++ ) {
    if ( 'retain' === ( $first['kind'] ?? '' ) && 0 === strpos( (string) ( $first['id'] ?? '' ), 'retain:research:' ) ) { $job = $first; break; }
    $first = $B::claim_next();
}
mr_check( 'recall jobs still sort before research retains and research retain claims with documents', $recall_job && is_array( $job ) && 'retain:research:' . $post_id === $job['id'] && 1 === count( (array) ( $job['documents'] ?? [] ) ) && 'research:2026-12-20:roads' === ( $job['documents'][0]['document_id'] ?? '' ) );
$claim_ok = is_array( $job ) ? $B::complete( (string) $job['id'], [], (int) $job['attempt'] ) : false;
$status = $B::get_status();
$stored = get_option( 'presshub_ai_memory_bridge_research_retained', [] );
$meta = get_post_meta( $post_id, '_presshub_research_article_memory_retained', true );
mr_check( 'complete() records retain status and the retained research document without duplicating it', true === $claim_ok && ! isset( $B::get_queue()[ 'retain:research:' . $post_id ] ) && (int) ( $status['last_retain'] ?? 0 ) === $now && (int) ( $status['retained'] ?? 0 ) >= 1 && is_array( $stored ) && 'research:2026-12-20:roads' === ( $stored[ $post_id ]['doc'] ?? '' ) && is_array( $meta ) && 'research:2026-12-20:roads' === ( $meta['doc_id'] ?? '' ) );
// Publishing the same unchanged article again produces no second claim.
$fire_publish( $post_id, 'publish' );
$again = $B::claim_next();
mr_check( 'an unchanged research article already retained is not sent twice', null === $again || 'retain:research:' . $post_id !== ( $again['id'] ?? '' ) );
// Unpublished before claim: job drops cleanly and sends nothing.
$reset();
$later = $make_post( 'publish', 'published' );
$fire_publish( $later );
$GLOBALS['POSTS_STORE'][ $later ]['post_status'] = 'draft';
$dropped = $B::claim_next();
mr_check( 'an article unpublished before claim produces no documents and no job', null === $dropped && [] === $B::get_queue() && null === $B::research_document( $later ) );

// 5. Uninstall removes the retention ledger option and post meta key.
$uninstall = file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
mr_check( 'uninstall removes the research retention option and meta key', false !== strpos( $uninstall, "'presshub_ai_memory_bridge_research_retained'" ) && false !== strpos( $uninstall, "'_presshub_research_article_memory_retained'" ) );

if ( $failures > 0 ) {
    echo "ResearchMemoryRetentionTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ResearchMemoryRetentionTest: ALL {$checks} CHECKS PASSED\nOK\n";
