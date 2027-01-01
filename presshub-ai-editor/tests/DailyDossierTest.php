<?php
/**
 * DailyDossierTest — the day's internal news dossier (2.93.0).
 *
 * Build after the harvest, updates with only the new items, verbatim quote
 * check, merge by story key, social posts read without being marked used,
 * triggers, and what the brief, podcast and shorts get from it.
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

$GLOBALS['UPLOAD_DIR'] = sys_get_temp_dir() . '/presshub-dossier-test-' . getmypid();

require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$failures = 0;
$checks   = 0;
function dd_check( $label, $condition ) {
    global $failures, $checks;
    $checks++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}

$D    = 'PressHub_AI_Daily_Dossier';
$now  = time();
$date = wp_date( 'Y-m-d', $now );
$D::set_now( $now );
$D::register_hooks();

$GLOBALS['OPTIONS_STORE'] = array_merge( $GLOBALS['OPTIONS_STORE'] ?? [], [
    'presshub_ai_social_monitor_enabled'          => 1,
    'presshub_ai_briefing_schedule_enabled'       => 0,
    'presshub_ai_briefing_noon_schedule_enabled'  => 0,
    'presshub_ai_memory_enabled'                  => 0,
    'presshub_ai_briefing_sources'                => [
        [ 'id' => 'src_pres', 'name' => 'Πρόεδρος', 'url' => 'https://x.com/Christodulides', 'type' => 'social_x', 'enabled' => true, 'category' => 'Politics', 'notes' => '', 'max_articles' => 5, 'alignment' => 'government' ],
        [ 'id' => 'src_web', 'name' => 'Philenews', 'url' => 'https://philenews.com', 'type' => 'text_news', 'enabled' => true, 'category' => 'General', 'notes' => '', 'max_articles' => 5 ],
    ],
] );

$harvester = new PressHub_AI_News_Harvester();
$GLOBALS['SCHEDULED_EVENTS'] = [];

// ---------------------------------------------------------------------
// 1. Off by default: nothing is queued, nothing is used.
// ---------------------------------------------------------------------
dd_check( 'off by default', false === $D::enabled() );
$harvester->save_snapshot( $date, [ 'articles' => [] ], 'morning' );
$queued = array_filter( $GLOBALS['SCHEDULED_EVENTS'], static fn( $e ) => $D::CRON_HOOK === $e['hook'] );
dd_check( 'off: a harvest queues no dossier update', empty( $queued ) );
dd_check( 'off: usable() is null', null === $D::usable( $date ) );

update_option( 'presshub_ai_dossier_enabled', 1 );
dd_check( 'switch on', true === $D::enabled() );

// ---------------------------------------------------------------------
// 2. Morning harvest queues the build.
// ---------------------------------------------------------------------
$morning = [
    'articles' => [
        [
            'id' => 'sm_x_111', 'url' => 'https://x.com/christodulides/status/111', 'title' => 'Νίκος Χριστοδουλίδης (X): Ο προϋπολογισμός',
            'content' => "Ανάρτηση του λογαριασμού Νίκος Χριστοδουλίδης (@christodulides) στο X.\n\nΟ προϋπολογισμός του 2027 στηρίζει τις οικογένειες με 200 εκατ. ευρώ.",
            'source' => 'X · Νίκος Χριστοδουλίδης (@christodulides)', 'source_type' => 'social_post', 'is_social_post' => true,
            'platform' => 'x', 'handle' => 'christodulides', 'source_alignment' => 'government', 'published_at' => gmdate( 'c', $now - 3600 ),
        ],
        [
            'id' => 'a2', 'url' => 'https://philenews.com/budget', 'title' => 'Η Βουλή συζητά τον προϋπολογισμό',
            'content' => 'Ο ΓΓ του ΑΚΕΛ δήλωσε: «Ο προϋπολογισμός αγνοεί τους μισθωτούς». Η ψηφοφορία ορίστηκε για τις 12 Δεκεμβρίου.',
            'source' => 'philenews.com', 'published_at' => gmdate( 'c', $now - 7200 ),
        ],
        [
            'id' => 'a3', 'url' => 'https://philenews.com/weather', 'title' => 'Καιρός', 'content' => 'Βροχές σήμερα στην Κύπρο.', 'source' => 'philenews.com',
        ],
    ],
];
$GLOBALS['SCHEDULED_EVENTS'] = [];
$harvester->save_snapshot( $date, $morning, 'morning' );
$queued = array_values( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static fn( $e ) => $D::CRON_HOOK === $e['hook'] ) );
dd_check( 'harvest queues one dossier update for its date', 1 === count( $queued ) && [ $date ] === $queued[0]['args'] );

// ---------------------------------------------------------------------
// 3. Build: verbatim quotes kept, paraphrases and unknown sources dropped.
// ---------------------------------------------------------------------
$calls = [];
$reply = '';
$D::set_ai_caller( static function ( $sys, $user ) use ( &$calls, &$reply ) {
    $calls[] = [ 'sys' => $sys, 'user' => $user ];
    return is_callable( $reply ) ? $reply( count( $calls ) ) : $reply;
} );
$reply = json_encode( [ 'stories' => [
    [
        'key' => 'Proypologismos 2027', 'title' => 'Προϋπολογισμός 2027', 'category' => 'Οικονομία', 'importance' => 5, 'status' => 'new',
        'summary' => 'Η Βουλή συζητά τον προϋπολογισμό.', 'whats_new' => 'Ψηφοφορία στις 12/12.',
        'facts' => [ 'Η ψηφοφορία ορίστηκε για τις 12 Δεκεμβρίου.' ],
        'quotes' => [
            [ 'text' => 'Ο προϋπολογισμός του 2027 στηρίζει τις οικογένειες με 200 εκατ. ευρώ.', 'speaker' => 'Νίκος Χριστοδουλίδης', 'role' => 'Πρόεδρος', 'ref' => 'I1' ],
            [ 'text' => '«Ο προϋπολογισμός  αγνοεί τους μισθωτούς»', 'speaker' => 'ΓΓ ΑΚΕΛ', 'role' => '', 'ref' => '[I2]' ],
            [ 'text' => 'Θα στηρίξουμε όλους τους πολίτες χωρίς εξαίρεση', 'speaker' => 'Νίκος Χριστοδουλίδης', 'ref' => 'I1' ],
            [ 'text' => 'Ο προϋπολογισμός του 2027', 'speaker' => 'Κάποιος', 'ref' => 'I99' ],
        ],
        'sources' => [ 'I1', 'I2' ],
    ],
    [ 'key' => 'kairos', 'title' => 'Καιρός', 'importance' => 1, 'summary' => 'Βροχές.', 'facts' => [], 'quotes' => [], 'sources' => [ 'I3' ] ],
    [ 'key' => 'invented', 'title' => 'Θέμα χωρίς πηγή', 'importance' => 4, 'summary' => 'x', 'sources' => [ 'I42' ] ],
] ], JSON_UNESCAPED_UNICODE );

$res = $D::refresh( $date, 'test' );
dd_check( 'build: status built', is_array( $res ) && 'built' === $res['status'] );
dd_check( 'build: one AI call', 1 === count( $calls ) );
dd_check( 'build: build prompt (not update)', false !== strpos( $calls[0]['sys'], 'συντάσσεις τον εσωτερικό ημερήσιο φάκελο' ) && false === strpos( $calls[0]['user'], 'Τρέχοντα θέματα' ) );
dd_check( 'build: every item labelled and fenced', false !== strpos( $calls[0]['user'], '[I1]' ) && false !== strpos( $calls[0]['user'], '[I3]' ) && false !== strpos( $calls[0]['user'], '<<<ΥΛΙΚΟ>>>' ) );
dd_check( 'build: social item marked as a post', false !== strpos( $calls[0]['user'], 'Ανάρτηση λογαριασμού που παρακολουθούμε' ) );
dd_check( 'build: date and memory placeholders filled', false === strpos( $calls[0]['sys'], '{date}' ) && false === strpos( $calls[0]['sys'], '{memory_stories}' ) );

$dos = $D::load( $date );
dd_check( 'build: saved with two stories', is_array( $dos ) && 2 === count( $dos['stories'] ) );
dd_check( 'build: key slugged', isset( $dos['stories']['proypologismos-2027'] ) );
dd_check( 'build: story without a known source dropped', ! isset( $dos['stories']['invented'] ) );
$budget = $dos['stories']['proypologismos-2027'];
dd_check( 'build: two verbatim quotes kept (spacing and quote marks ignored)', 2 === count( $budget['quotes'] ) );
dd_check( 'build: paraphrase dropped', ! in_array( 'Θα στηρίξουμε όλους τους πολίτες χωρίς εξαίρεση', array_column( $budget['quotes'], 'text' ), true ) );
dd_check( 'build: quote with unknown ref dropped', ! in_array( 'Κάποιος', array_column( $budget['quotes'], 'speaker' ), true ) );
dd_check( 'build: quotes_dropped counted', 2 === (int) end( $dos['history'] )['quotes_dropped'] && 1 === (int) end( $dos['history'] )['stories_dropped'] );
dd_check( 'build: three items read, next ref 4', 3 === count( $dos['items'] ) && 4 === (int) $dos['next_ref'] );
dd_check( 'build: revision 1', 1 === (int) $dos['revision'] );
dd_check( 'build: social item meta keeps author, handle, platform, alignment', 'Νίκος Χριστοδουλίδης' === $dos['items']['id:sm_x_111']['author'] && 'christodulides' === $dos['items']['id:sm_x_111']['handle'] && 'government' === $dos['items']['id:sm_x_111']['alignment'] );
dd_check( 'build: no body text stored', ! isset( $dos['items']['id:a2']['content'] ) );

// ---------------------------------------------------------------------
// 4. Nothing new: no AI call.
// ---------------------------------------------------------------------
$res = $D::refresh( $date, 'test' );
dd_check( 'unchanged: no new items, no call', is_array( $res ) && 'unchanged' === $res['status'] && 1 === count( $calls ) );

// ---------------------------------------------------------------------
// 5. Update with only the new items; merge by key.
// ---------------------------------------------------------------------
$noon = [ 'articles' => [
    $morning['articles'][1], // already read: skipped
    [ 'id' => 'n1', 'url' => 'https://politis.com.cy/budget-vote', 'title' => 'Το ΔΗΣΥ θα ψηφίσει', 'content' => 'Ο πρόεδρος του ΔΗΣΥ είπε: «Θα ψηφίσουμε τον προϋπολογισμό».', 'source' => 'politis.com.cy' ],
    [ 'id' => 'n2', 'url' => 'https://politis.com.cy/fire', 'title' => 'Φωτιά στη Λεμεσό', 'content' => 'Πυρκαγιά σε αποθήκη στη Λεμεσό.', 'source' => 'politis.com.cy' ],
] ];
$harvester->save_snapshot( $date, $noon, 'noon' );
$reply = json_encode( [ 'stories' => [
    [ 'key' => 'proypologismos-2027', 'title' => 'Προϋπολογισμός 2027: το ΔΗΣΥ θα ψηφίσει', 'importance' => 5, 'status' => 'developing',
      'summary' => 'Το ΔΗΣΥ θα ψηφίσει.', 'whats_new' => 'Το ΔΗΣΥ ανακοίνωσε θετική ψήφο.', 'facts' => [ 'Η ψηφοφορία ορίστηκε για τις 12 Δεκεμβρίου.', 'Το ΔΗΣΥ θα ψηφίσει υπέρ.' ],
      'quotes' => [ [ 'text' => 'Θα ψηφίσουμε τον προϋπολογισμό', 'speaker' => 'Πρόεδρος ΔΗΣΥ', 'ref' => 'I4' ] ], 'sources' => [ 'I4' ] ],
    [ 'key' => 'fotia-lemesos', 'title' => 'Φωτιά στη Λεμεσό', 'importance' => 2, 'summary' => 'Πυρκαγιά.', 'sources' => [ 'I5' ] ],
] ], JSON_UNESCAPED_UNICODE );
$res = $D::refresh( $date, 'test' );
dd_check( 'update: status updated', is_array( $res ) && 'updated' === $res['status'] && 1 === $res['stories_new'] && 1 === $res['stories_updated'] );
$u = $calls[1]['user'];
dd_check( 'update: update prompt with current stories', false !== strpos( $calls[1]['sys'], 'ενημερώνεις τον εσωτερικό ημερήσιο φάκελο' ) && false !== strpos( $u, 'Τρέχοντα θέματα του φακέλου (2)' ) && false !== strpos( $u, 'key: proypologismos-2027' ) );
dd_check( 'update: only the new items sent', false !== strpos( $u, '[I4]' ) && false !== strpos( $u, '[I5]' ) && false === strpos( $u, '[I2] ' ) && false === strpos( $u, 'αγνοεί τους μισθωτούς»' . "\n<<<ΤΕΛΟΣ" ) );
$dos    = $D::load( $date );
$budget = $dos['stories']['proypologismos-2027'];
dd_check( 'merge: old quotes kept, new added', 3 === count( $budget['quotes'] ) );
dd_check( 'merge: sources are the union', 3 === count( $budget['sources'] ) );
dd_check( 'merge: text replaced, story revision 2', 'Το ΔΗΣΥ θα ψηφίσει.' === $budget['summary'] && 2 === (int) $budget['revision'] && 'developing' === $budget['status'] );
dd_check( 'merge: new story added', isset( $dos['stories']['fotia-lemesos'] ) );
dd_check( 'update: dossier revision 2, five items', 2 === (int) $dos['revision'] && 5 === count( $dos['items'] ) );

// ---------------------------------------------------------------------
// 6. Unusable answers: asked again once, then the error is kept and the
//    items are read again next time.
// ---------------------------------------------------------------------
$harvester->save_snapshot( $date, [ 'articles' => array_merge( $noon['articles'], [ [ 'id' => 'n3', 'url' => 'https://politis.com.cy/x', 'title' => 'Τρίτο', 'content' => 'Κείμενο τρίτο.', 'source' => 'politis.com.cy' ] ] ) ], 'noon' );
$reply  = 'not json at all';
$before = count( $calls );
$res    = $D::refresh( $date, 'test' );
dd_check( 'invalid: WP_Error after two attempts', is_wp_error( $res ) && 2 === count( $calls ) - $before );
dd_check( 'invalid: retry prompt names the problem', false !== strpos( end( $calls )['user'], 'Η προηγούμενη απάντηση δεν ήταν χρήσιμη' ) );
$dos = $D::load( $date );
dd_check( 'invalid: last_error kept, history has the error, stories untouched', '' !== $dos['last_error'] && 'error' === end( $dos['history'] )['status'] && 3 === count( $dos['stories'] ) );
dd_check( 'invalid: the item was not marked read', 5 === count( $dos['items'] ) );
$reply = json_encode( [ 'stories' => [] ] );
$res   = $D::refresh( $date, 'test' );
dd_check( 'empty answer: nothing changes but the item is read', is_array( $res ) && 6 === count( $D::load( $date )['items'] ) && '' === $D::load( $date )['last_error'] );

// ---------------------------------------------------------------------
// 7. A refresh already running: busy, retried later by the cron.
// ---------------------------------------------------------------------
update_option( $D::LOCK_PREFIX . $date, ( $now - 60 ) . ':other', false );
$res = $D::refresh( $date, 'test' );
dd_check( 'lock: busy', is_wp_error( $res ) && 'dossier_busy' === $res->get_error_code() );
dd_check( 'lock: a busy refresh leaves the other request\'s lock alone', ( $now - 60 ) . ':other' === get_option( $D::LOCK_PREFIX . $date ) );
$GLOBALS['SCHEDULED_EVENTS'] = [];
$GLOBALS['NEXT_SCHEDULED']   = [];
$D::handle_cron( $date );
$queued = array_values( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static fn( $e ) => $D::CRON_HOOK === $e['hook'] ) );
dd_check( 'cron: a busy dossier is tried again later', 1 === count( $queued ) && abs( $queued[0]['time'] - ( $now + $D::BUSY_RETRY ) ) <= 1 && [ $date ] === $queued[0]['args'] );
update_option( $D::LOCK_PREFIX . $date, ( $now - $D::LOCK_TTL - 5 ) . ':stale', false );
$res = $D::refresh( $date, 'test' );
dd_check( 'lock: a stale lock is taken over', ! is_wp_error( $res ) );
dd_check( 'lock: released after the refresh', false === get_option( $D::LOCK_PREFIX . $date, false ) );

// ---------------------------------------------------------------------
// 8. What the brief, podcast and shorts get.
// ---------------------------------------------------------------------
$dos      = $D::load( $date );
$articles = $D::as_articles( $dos );
dd_check( 'as_articles: most important first', 'dossier:proypologismos-2027' === $articles[0]['id'] && ! empty( $articles[0]['is_dossier_story'] ) );
dd_check( 'as_articles: quote with the speaker and the account', false !== strpos( $articles[0]['content'], '«Ο προϋπολογισμός του 2027 στηρίζει τις οικογένειες με 200 εκατ. ευρώ.» — Νίκος Χριστοδουλίδης (Πρόεδρος, ανάρτηση στο X (@christodulides), τάση: φιλοκυβερνητική)' ) );
dd_check( 'as_articles: sources with their links', false !== strpos( $articles[0]['content'], 'https://philenews.com/budget' ) && false !== strpos( $articles[0]['content'], 'Πηγές:' ) );
dd_check( 'as_articles: url is the first source', 'https://x.com/christodulides/status/111' === $articles[0]['url'] );
$noon_articles = $D::as_articles( $dos, $now - 60 );
$by_id         = array_column( $noon_articles, 'content', 'id' );
dd_check( 'as_articles (noon): stories updated after the morning brief are marked', false !== strpos( $by_id['dossier:proypologismos-2027'], 'Νέο ή με νέα στοιχεία μετά την πρωινή έκδοση.' ) );
$noon_articles = $D::as_articles( $dos, $now + 60 );
dd_check( 'as_articles (noon): stories not updated since are marked too', false !== strpos( $noon_articles[0]['content'], 'Χωρίς νέα στοιχεία μετά την πρωινή έκδοση.' ) );
dd_check( 'as_articles (morning): no edition marks', false === strpos( $articles[0]['content'], 'πρωινή έκδοση' ) );

$curator = new PressHub_AI_News_Curator();
$prompts = $curator->build_prompt( $articles, '', $date );
dd_check( 'brief: dossier rules in the curation prompt', false !== strpos( $prompts['user_prompt'], 'ο ημερήσιος φάκελος' ) );
$plain = $curator->build_prompt( $morning['articles'], '', $date );
dd_check( 'brief: raw pool prompt has no dossier rules', false === strpos( $plain['user_prompt'], 'ο ημερήσιος φάκελος' ) );

$block = $D::prompt_block( $dos, 'podcast', 'podcast_script' );
dd_check( 'podcast block: header, use line and quotes', false !== strpos( $block, 'ΗΜΕΡΗΣΙΟΣ ΦΑΚΕΛΟΣ ΕΙΔΗΣΕΩΝ (' . $date ) && false !== strpos( $block, 'Ακολούθησε την επιλογή' ) && false !== strpos( $block, '«Θα ψηφίσουμε τον προϋπολογισμό»' ) );
dd_check( 'podcast block: no links (names only)', false === strpos( $block, 'https://philenews.com/budget' ) && false !== strpos( $block, 'Πηγές: ' ) );
dd_check( 'podcast block: placeholders filled', false === strpos( $block, '{stories}' ) && false === strpos( $block, '{use}' ) );
dd_check( 'podcast producer helper returns the block', false !== strpos( PressHub_AI_Podcast_Producer::dossier_block( $date ), 'ΗΜΕΡΗΣΙΟΣ ΦΑΚΕΛΟΣ' ) );
$shorts = $D::prompt_block( $dos, 'shorts', 'social_tiktok_shorts' );
dd_check( 'shorts block: shorts use line', false !== strpos( $shorts, 'θέμα του φακέλου που δεν έχει το σενάριο' ) );

update_option( 'presshub_ai_dossier_prompt_chars', 2000 );
$big = $dos;
for ( $i = 0; $i < 30; $i++ ) {
    $big['stories'][ 'filler-' . $i ] = [ 'key' => 'filler-' . $i, 'title' => 'Θέμα ' . $i, 'importance' => 1, 'status' => 'new', 'summary' => str_repeat( 'κείμενο ', 30 ), 'whats_new' => '', 'facts' => [], 'quotes' => [], 'sources' => [], 'updated_at' => '' ];
}
PressHub_AI_Knowledge_Cuts::clear_pending();
$cut = $D::prompt_block( $big, 'podcast', 'podcast_script' );
PressHub_AI_Knowledge_Cuts::start_call( 'podcast_script' );
$mat = PressHub_AI_Knowledge_Cuts::last_material();
dd_check( 'prompt chars: block clipped and the cut recorded on the podcast call', is_array( $mat ) && 'daily dossier' === ( $mat[0]['item'] ?? '' ) && 'clipped' === ( $mat[0]['reason'] ?? '' ) );
dd_check( 'prompt chars: most important story kept', false !== strpos( $cut, 'Προϋπολογισμός 2027' ) );
update_option( 'presshub_ai_dossier_prompt_chars', 40000 );

// Podcast, harvested mode: the dossier stories are the articles in both
// prompts (system placeholders too), not the raw pool.
add_filter( 'presshub_ai_podcast_producer_system_prompt', $dd_sys = static function ( $p ) { return $p . "\n\nΥΛΙΚΟ:\n{articles_context}"; } );
$producer = new PressHub_AI_Podcast_Producer();
$pp       = $producer->build_dialogue_prompt( $morning['articles'], '', '5_min', $date, 'harvested_articles', [], null, 'morning' );
remove_filter( 'presshub_ai_podcast_producer_system_prompt', $dd_sys );
dd_check( 'podcast (harvested): user prompt has the dossier stories', false !== strpos( $pp['user_prompt'], 'Προϋπολογισμός 2027' ) );
dd_check( 'podcast (harvested): system prompt has the dossier stories, not the raw pool', false !== strpos( $pp['system_prompt'], 'Προϋπολογισμός 2027' ) && false === strpos( $pp['system_prompt'], 'Βροχές σήμερα στην Κύπρο' ) );
$pp = $producer->build_dialogue_prompt( $morning['articles'], '', '5_min', $date, 'harvested_articles', [ 'a2' ], null, 'morning' );
dd_check( 'podcast (harvested): an article selection still wins over the dossier', false === strpos( $pp['user_prompt'], 'Προϋπολογισμός 2027' ) );

update_option( 'presshub_ai_dossier_enabled', 0 );
dd_check( 'off again: usable() null, podcast block empty', null === $D::usable( $date ) && '' === PressHub_AI_Podcast_Producer::dossier_block( $date ) );
update_option( 'presshub_ai_dossier_enabled', 1 );

// ---------------------------------------------------------------------
// 9. Social posts: read for the dossier without being marked used.
// ---------------------------------------------------------------------
$ingest = PressHub_AI_Social_Monitor::ingest_posts( [
    [ 'platform' => 'x', 'id' => '222', 'handle' => 'christodulides', 'author_name' => 'Νίκος Χριστοδουλίδης', 'text' => 'Συνάντηση με τον Γενικό Γραμματέα του ΟΗΕ αύριο.', 'created_at' => gmdate( 'c', $now - 600 ) ],
], $now );
dd_check( 'social: post stored', 1 === $ingest['accepted'] );
$peek = PressHub_AI_Social_Monitor::peek_for_dossier( $now );
dd_check( 'social: peek returns the post as an article with alignment', 1 === count( $peek ) && 'sm_x_222' === $peek[0]['id'] && 'government' === ( $peek[0]['source_alignment'] ?? '' ) );
$store = PressHub_AI_Social_Monitor::load();
dd_check( 'social: peek does not mark it used', '' === (string) $store['x_222']['used_in'] );
$batch = $D::collect_items( $date, $D::load( $date ) );
dd_check( 'social: the dossier picks up the new post', 1 === count( $batch['items'] ) && 'id:sm_x_222' === $batch['items'][0]['key'] );
$taken = PressHub_AI_Social_Monitor::take_for_harvest( $date, 'noon', $now );
dd_check( 'social: the next harvest still takes it', 1 === count( $taken ) && 'sm_x_222' === $taken[0]['id'] );

// The social trigger waits for the update interval.
update_option( 'presshub_ai_dossier_update_minutes', 30 );
$GLOBALS['SCHEDULED_EVENTS'] = [];
$GLOBALS['NEXT_SCHEDULED']   = [];
$dos = $D::load( $date );
$dos['updated_at'] = gmdate( 'c', $now - 600 );
$D::save( $date, $dos );
do_action( 'presshub_ai_social_monitor_posts_ready' );
$queued = array_values( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static fn( $e ) => $D::CRON_HOOK === $e['hook'] ) );
dd_check( 'social trigger: queued 20 minutes on (30 since the last update)', 1 === count( $queued ) && abs( $queued[0]['time'] - ( $now + 1200 ) ) <= 1 );
update_option( 'presshub_ai_dossier_update_minutes', 0 );
$GLOBALS['SCHEDULED_EVENTS'] = [];
do_action( 'presshub_ai_social_monitor_posts_ready' );
dd_check( 'social trigger: interval 0 queues nothing', empty( $GLOBALS['SCHEDULED_EVENTS'] ) );

// No dossier yet today (before the morning harvest): posts wait for the build.
update_option( 'presshub_ai_dossier_update_minutes', 30 );
delete_option( $D::option_name( $date ) );
$GLOBALS['SCHEDULED_EVENTS'] = [];
do_action( 'presshub_ai_social_monitor_posts_ready' );
dd_check( 'social trigger: no dossier yet, nothing queued', empty( $GLOBALS['SCHEDULED_EVENTS'] ) );

// ---------------------------------------------------------------------
// 10. Settings clamp.
// ---------------------------------------------------------------------
$S = 'PressHub_AI_Settings_Storage';
dd_check( 'clamp: update minutes', 0 === $S::sanitize_dossier_update_minutes( -5 ) && 240 === $S::sanitize_dossier_update_minutes( 999 ) && 30 === $S::sanitize_dossier_update_minutes( 'x' ) );
dd_check( 'clamp: items', 10 === $S::sanitize_dossier_max_items( 1 ) && 400 === $S::sanitize_dossier_max_items( 9999 ) );
dd_check( 'clamp: chars per item', 500 === $S::sanitize_dossier_max_chars_per_item( 5 ) && 20000 === $S::sanitize_dossier_max_chars_per_item( 99999 ) );
dd_check( 'clamp: prompt chars', 2000 === $S::sanitize_dossier_prompt_chars( 5 ) && 200000 === $S::sanitize_dossier_prompt_chars( 9999999 ) );
$parsed = $D::parse_response( json_encode( [ 'stories' => [ [ 'key' => 'Προϋπολογισμός', 'title' => 'Θέμα Ϋ', 'sources' => [ 'I1' ], 'quotes' => [ [ 'text' => '«τέλος με Ϋ»', 'speaker' => 'Α', 'ref' => 'I1' ] ] ] ] ], JSON_UNESCAPED_UNICODE ), [ [ 'ref' => 'I1', 'key' => 'id:z', 'full' => 'Κείμενο: «τέλος με Ϋ».', 'content' => '' ] ] );
dd_check( 'parse: Greek key gets a stable key from the title', ! is_wp_error( $parsed ) && 0 === strpos( $parsed['stories'][0]['key'], 'story-' ) );
dd_check( 'parse: quote marks trimmed without breaking Greek letters', ! is_wp_error( $parsed ) && 'τέλος με Ϋ' === $parsed['stories'][0]['quotes'][0]['text'] );
dd_check( 'verbatim: needs three characters', ! $D::is_verbatim( 'Ο', 'Ο προϋπολογισμός' ) );
dd_check( 'verbatim: case and quote marks ignored', $D::is_verbatim( '"ο προϋπολογισμός"', 'Είπε «Ο προϋπολογισμός» χθες' ) );
dd_check( 'verbatim: a changed word is not verbatim', ! $D::is_verbatim( 'ο νέος προϋπολογισμός', 'Είπε «Ο προϋπολογισμός» χθες' ) );
dd_check( 'verbatim: dash and quote kinds ignored', $D::is_verbatim( 'είναι — σωστό', 'Αυτό είναι – σωστό, είπε.' ) );
dd_check( 'verbatim: final sigma matches a capitals source', $D::is_verbatim( 'Τέλος της συζήτησης', 'ΤΕΛΟΣ ΤΗΣ ΣΥΖΗΤΗΣΗΣ' ) || $D::is_verbatim( 'Τελος της συζητησης', 'ΤΕΛΟΣ ΤΗΣ ΣΥΖΗΤΗΣΗΣ' ) );
dd_check( 'verbatim: final sigma, no accents', $D::is_verbatim( 'τελος', 'ΤΕΛΟΣ' ) );
dd_check( 'verbatim: a short word inside another word does not match', ! $D::is_verbatim( 'των', 'Αντώνης και ντωνάκης' ) && ! $D::is_verbatim( 'και', 'καινούργιο' ) );
dd_check( 'verbatim: a short whole word matches', $D::is_verbatim( 'και', 'αυτό και εκείνο' ) );

// Update prompt: the current stories stay inside the prompt size setting.
update_option( 'presshub_ai_dossier_prompt_chars', 2000 );
$many = $D::empty_dossier( $date );
for ( $i = 0; $i < 40; $i++ ) {
    $many['stories'][ 'th-' . $i ] = [ 'key' => 'th-' . $i, 'title' => 'Θέμα ' . $i, 'importance' => 0 === $i ? 5 : 1, 'status' => 'new', 'summary' => str_repeat( 'περίληψη ', 40 ), 'whats_new' => '', 'facts' => [ str_repeat( 'γεγονός ', 20 ) ], 'quotes' => [], 'sources' => [], 'updated_at' => '' ];
}
$ref    = new ReflectionMethod( $D, 'render_current' );
$ref->setAccessible( true );
PressHub_AI_Knowledge_Cuts::clear_pending();
$cur = $ref->invoke( null, $many );
dd_check( 'update prompt: current stories kept near the budget', mb_strlen( $cur, 'UTF-8' ) < 2000 + 40 * 80 );
dd_check( 'update prompt: every key is still listed', 40 === substr_count( $cur, '- key: th-' ) );
dd_check( 'update prompt: the most important story in full', false !== strpos( $cur, "- key: th-0 | Θέμα 0 | σημασία 5/5 | new\n  Σύνοψη:" ) );
PressHub_AI_Knowledge_Cuts::start_call( $D::ACTION );
$mat = (array) PressHub_AI_Knowledge_Cuts::last_material();
dd_check( 'update prompt: the cut is recorded', in_array( 'current stories sent in full', array_column( $mat, 'item' ), true ) );
$within = $D::articles_within( $many, 'podcast_script' );
dd_check( 'articles_within: most important first, cut to the budget', count( $within ) >= 1 && count( $within ) < 40 && 'dossier:th-0' === $within[0]['id'] );
update_option( 'presshub_ai_dossier_prompt_chars', 40000 );

// A transcript that arrives after the caption is a new item.
dd_check( 'item key: transcript variant is a new key', 'id:sm_x_9#transcript' === $D::item_key( [ 'id' => 'sm_x_9', 'dossier_variant' => 'transcript' ] ) && 'id:sm_x_9' === $D::item_key( [ 'id' => 'sm_x_9' ] ) );

// Gemini Flex: background updates may use it; the update the brief waits on does not.
$D::set_ai_caller( null );
$fake = new class {
    public $suppress_provider_prompt_log = false;
    public $allow_flex = true;
    public $seen = [];
    public function set_action( $a ) {}
    public function call_provider( $s, $u, $j = false, $a = [], $b = null, $c = [] ) {
        $this->seen[] = $this->allow_flex;
        return json_encode( [ 'stories' => [] ] );
    }
};
update_option( 'presshub_ai_dossier_prompt_chars', 40000 );
$ingest = PressHub_AI_Social_Monitor::ingest_posts( [
    [ 'platform' => 'x', 'id' => '333', 'handle' => 'christodulides', 'author_name' => 'Νίκος Χριστοδουλίδης', 'text' => 'Νέα ανάρτηση για την Flex δοκιμή.', 'created_at' => gmdate( 'c', $now - 300 ) ],
], $now );
$dos = $D::load( $date ) ?? $D::empty_dossier( $date );
if ( empty( $dos['stories'] ) ) {
    $dos['stories']['x'] = [ 'key' => 'x', 'title' => 'Θέμα', 'importance' => 1, 'status' => 'new', 'summary' => 's', 'whats_new' => '', 'facts' => [], 'quotes' => [], 'sources' => [], 'updated_at' => '' ];
    $D::save( $date, $dos );
}
$D::refresh( $date, 'scheduled', $fake );
dd_check( 'flex: a scheduled update allows Flex', [ true ] === $fake->seen );
$ingest = PressHub_AI_Social_Monitor::ingest_posts( [
    [ 'platform' => 'x', 'id' => '444', 'handle' => 'christodulides', 'author_name' => 'Νίκος Χριστοδουλίδης', 'text' => 'Δεύτερη ανάρτηση για την Flex δοκιμή.', 'created_at' => gmdate( 'c', $now - 200 ) ],
], $now );
$fake->seen = [];
$D::refresh( $date, 'generation', $fake );
dd_check( 'flex: the update before the brief stays on Standard', [ false ] === $fake->seen );

// 2.94.0: the dossier call gets people fiches, policy fiches (facts and
// claims only) and fact checks, but not the editorial agenda.
dd_check( 'knowledge: people fiches budget for the dossier', PressHub_AI_Stakeholders::budget_for( 'daily_dossier' ) > 0 );
dd_check( 'knowledge: policy fiches budget for the dossier', PressHub_AI_Policy_Fiches::budget_for( 'daily_dossier' ) > 0 );
dd_check( 'knowledge: policy fiches give the dossier facts and claims only', [ 'facts', 'claims' ] === PressHub_AI_Policy_Fiches::parts_for( 'daily_dossier' ) );
dd_check( 'knowledge: fact checks budget for the dossier', PressHub_AI_Fact_Checks::budget_for( 'daily_dossier' ) > 0 );
dd_check( 'knowledge: no editorial agenda in the dossier', 0 === PressHub_AI_Editorial_Agenda::budget_for( 'daily_dossier' ) );
dd_check( 'knowledge: prompts tell the AI the fiches are not material', false !== strpos( PressHub_AI_Prompt_Loader::load( 'dossier/build.txt' ), 'Καρτέλες προσώπων' ) && false !== strpos( PressHub_AI_Prompt_Loader::load( 'dossier/update.txt' ), 'Καρτέλες προσώπων' ) );

// ---------------------------------------------------------------------
// 11. #455 slice 1 (#460): one event per dossier story.
// ---------------------------------------------------------------------
$build_prompt  = PressHub_AI_Prompt_Loader::load( 'dossier/build.txt' );
$update_prompt = PressHub_AI_Prompt_Loader::load( 'dossier/update.txt' );
dd_check( 'one-event rule in dossier build prompt', false !== stripos( $build_prompt, 'δύο άσχετα γεγονότα' ) && false !== stripos( $build_prompt, 'Παράλληλα' ) );
dd_check( 'one-event rule in dossier update prompt', false !== stripos( $update_prompt, 'δύο άσχετα γεγονότα' ) && false !== stripos( $update_prompt, 'Παράλληλα' ) );
$items_3303 = [
    [ 'ref' => 'I1', 'key' => 'id:3303', 'full' => 'Ο Γενικός Γραμματέας δήλωσε: «Η διαδικασία συνεχίζεται κανονικά». Ο Κωνσταντίνος Κόμπος πραγματοποίησε επαφές στο Ισραήλ για τον ρόλο των ΗΠΑ.' ],
];
$merged_3303 = json_encode( [ 'stories' => [ [
    'key' => 'kyvernisi-kypriako-epafes', 'title' => 'Αδιέξοδο στη διαδοχή του ΓΓ του ΟΗΕ', 'category' => 'Κυπριακό', 'importance' => 4, 'status' => 'new',
    'summary' => 'Η διαδικασία επιλογής του επόμενου ΓΓ του ΟΗΕ βρίσκεται σε αδιέξοδο. Παράλληλα, ο Κωνσταντίνος Κόμπος πραγματοποίησε διευρυμένες επαφές στο Ισραήλ για τον περιφερειακό ρόλο των ΗΠΑ.',
    'facts' => [ 'Η διαδικασία συνεχίζεται κανονικά.' ],
    'quotes' => [ [ 'text' => 'Η διαδικασία συνεχίζεται κανονικά', 'speaker' => 'Γενικός Γραμματέας', 'ref' => 'I1' ] ],
    'sources' => [ 'I1' ],
] ] ], JSON_UNESCAPED_UNICODE );
$parsed_3303  = $D::parse_response( (string) $merged_3303, $items_3303 );
$flagged_3303 = is_array( $parsed_3303 ) ? (array) ( $parsed_3303['merged_flagged'] ?? [] ) : [];
dd_check( 'only flagged story is kept with warning', is_array( $parsed_3303 ) && 1 === count( $parsed_3303['stories'] ) && 'kyvernisi-kypriako-epafes' === $parsed_3303['stories'][0]['key'] && 1 === count( $flagged_3303 ) && 'kyvernisi-kypriako-epafes' === $flagged_3303[0]['key'] && 0 === (int) $parsed_3303['stories_dropped'] );
$same_event = json_encode( [ 'stories' => [ [
    'key' => 'un-succession', 'title' => 'Ο ΓΓ του ΟΗΕ μίλησε για τη διαδικασία επιλογής', 'category' => 'Διεθνή', 'importance' => 4, 'status' => 'new',
    'summary' => 'Ο ΓΓ του ΟΗΕ περιέγραψε τα επόμενα βήματα. Παράλληλα, ο ΓΓ του ΟΗΕ είπε ότι η διαδικασία συνεχίζεται κανονικά.',
    'facts' => [ 'Η διαδικασία συνεχίζεται κανονικά.' ],
    'quotes' => [ [ 'text' => 'Η διαδικασία συνεχίζεται κανονικά', 'speaker' => 'ΓΓ του ΟΗΕ', 'ref' => 'I1' ] ],
    'sources' => [ 'I1' ],
] ] ], JSON_UNESCAPED_UNICODE );
$parsed_same = $D::parse_response( (string) $same_event, $items_3303 );
dd_check( 'a consequence with the same actors is accepted, verbatim quote kept', is_array( $parsed_same ) && 1 === count( $parsed_same['stories'] ) && 1 === count( $parsed_same['stories'][0]['quotes'] ) && empty( $parsed_same['merged_flagged'] ) );
$split_3303 = json_encode( [ 'stories' => [
    [
        'key' => 'kyvernisi-kypriako-epafes', 'title' => 'Αδιέξοδο στη διαδοχή του ΓΓ του ΟΗΕ', 'category' => 'Κυπριακό', 'importance' => 4, 'status' => 'new',
        'summary' => 'Η διαδικασία επιλογής του επόμενου ΓΓ του ΟΗΕ βρίσκεται σε αδιέξοδο.',
        'facts' => [ 'Η διαδικασία συνεχίζεται κανονικά.' ],
        'quotes' => [ [ 'text' => 'Η διαδικασία συνεχίζεται κανονικά', 'speaker' => 'Γενικός Γραμματέας', 'ref' => 'I1' ] ],
        'sources' => [ 'I1' ],
    ],
    [
        'key' => 'kombos-israel', 'title' => 'Ο Κωνσταντίνος Κόμπος στο Ισραήλ', 'category' => 'Διεθνή', 'importance' => 3, 'status' => 'new',
        'summary' => 'Ο Κωνσταντίνος Κόμπος πραγματοποίησε επαφές στο Ισραήλ για τον ρόλο των ΗΠΑ.',
        'facts' => [ 'Επαφές στο Ισραήλ.' ],
        'quotes' => [], 'sources' => [ 'I1' ],
    ],
] ], JSON_UNESCAPED_UNICODE );
$parsed_split = $D::parse_response( (string) $split_3303, $items_3303 );
dd_check( 'post 3303 split into two single-event stories is accepted', is_array( $parsed_split ) && 2 === count( $parsed_split['stories'] ) && [ 'kyvernisi-kypriako-epafes', 'kombos-israel' ] === array_column( $parsed_split['stories'], 'key' ) );

// #598 option B: a flagged story in one answer is kept and never aborts the build.
$mixed_3303 = json_encode( [ 'stories' => [
    [
        'key' => 'kyvernisi-kypriako-epafes', 'title' => 'Αδιέξοδο στη διαδοχή του ΓΓ του ΟΗΕ', 'category' => 'Κυπριακό', 'importance' => 4, 'status' => 'new',
        'summary' => 'Η διαδικασία επιλογής του επόμενου ΓΓ του ΟΗΕ βρίσκεται σε αδιέξοδο. Παράλληλα, ο Κωνσταντίνος Κόμπος πραγματοποίησε διευρυμένες επαφές στο Ισραήλ για τον περιφερειακό ρόλο των ΗΠΑ.',
        'facts' => [ 'Η διαδικασία συνεχίζεται κανονικά.' ],
        'quotes' => [ [ 'text' => 'Η διαδικασία συνεχίζεται κανονικά', 'speaker' => 'Γενικός Γραμματέας', 'ref' => 'I1' ] ],
        'sources' => [ 'I1' ],
    ],
    [
        'key' => 'kombos-israel', 'title' => 'Ο Κωνσταντίνος Κόμπος στο Ισραήλ', 'category' => 'Διεθνή', 'importance' => 3, 'status' => 'new',
        'summary' => 'Ο Κωνσταντίνος Κόμπος πραγματοποίησε επαφές στο Ισραήλ για τον ρόλο των ΗΠΑ.',
        'facts' => [ 'Επαφές στο Ισραήλ.' ],
        'quotes' => [], 'sources' => [ 'I1' ],
    ],
] ], JSON_UNESCAPED_UNICODE );
$parsed_mixed  = $D::parse_response( (string) $mixed_3303, $items_3303 );
$flagged_mixed = is_array( $parsed_mixed ) ? (array) ( $parsed_mixed['merged_flagged'] ?? [] ) : [];
dd_check( 'flagged story is kept with the rest of the answer', is_array( $parsed_mixed ) && 2 === count( $parsed_mixed['stories'] ) && [ 'kyvernisi-kypriako-epafes', 'kombos-israel' ] === array_column( $parsed_mixed['stories'], 'key' ) && 0 === (int) $parsed_mixed['stories_dropped'] && 0 === (int) $parsed_mixed['quotes_dropped'] && 1 === count( $parsed_mixed['stories'][0]['quotes'] ) );
dd_check( 'flag records the story key and the sentence', 1 === count( $flagged_mixed ) && 'kyvernisi-kypriako-epafes' === $flagged_mixed[0]['key'] && false !== strpos( $flagged_mixed[0]['sentence'], 'Κωνσταντίνος Κόμπος' ) );

// #598 live evidence: Greek transition sentences (Παράλληλα / Στο μεταξύ) that
// introduce another actor are kept; the warning is recorded only.
$parallel_cases = [
    [ 'key' => 'diethni-gegonota-usa-cuba', 'title' => 'ΗΠΑ και Κούβα: νέα ένταση', 'summary' => 'Παράλληλα, στην Κύπρο συνδικαλιστικές οργανώσεις καταδίκασαν την επίθεση.' ],
    [ 'key' => 'kypros-trapeza-kybernoepithesi', 'title' => 'Κυβερνοεπίθεση σε κυπριακές τράπεζες', 'summary' => 'Στο μεταξύ, οι εποπτικές αρχές σε Ευρώπη, Ασία και Αμερική εντείνουν τα τεστ αντοχής.' ],
    [ 'key' => 'syntaxi-metarrythmisi-kypros', 'title' => 'Μεταρρύθμιση στη σύνταξη', 'summary' => 'Παράλληλα, τα συνδικάτα επαναφέρουν τις διεκδικήσεις τους για το πέναλτι του 12%, όπως δήλωσε ο γενικός γραμματέας της ΠΑΣΥΔΥ.' ],
    [ 'key' => 'diethni-gegonota-usa-cuba', 'title' => 'Κόντρα για την Κούβα', 'summary' => 'Παράλληλα, ο υπουργός Εξωτερικών Μάρκο Ρούμπιο διευκρίνισε ότι οι ΗΠΑ δεν επιδιώκουν να κυριαρχήσουν στην Κούβα.' ],
    [ 'key' => 'diethni-gegonota-usa-cuba', 'title' => 'Διεθνής αντίδραση', 'summary' => 'Παράλληλα υπεγράφη κοινή δήλωση της ομάδας «Ασπίδα της Αμερικής».' ],
    [ 'key' => 'ksypni-stathmefsi-lemesos', 'title' => 'Στάθμευση στη Λεμεσό', 'summary' => 'Παράλληλα, ο δήμαρχος Γιάννης Αρμεύτης συναντήθηκε με καταστηματάρχες της οδού Ανεξαρτησίας.' ],
    [ 'key' => 'diethni-gegonota-us-ukraine', 'title' => 'Συμφωνία για αιχμαλώτους', 'summary' => 'Παράλληλα, ο Ντόναλντ Τραμπ ανακοίνωσε νέα συμφωνία για ανταλλαγή 1.404 αιχμαλώτων.' ],
];
$companion = [
    'key' => 'companion-valid', 'title' => 'Ένα θέμα', 'summary' => 'Μια απλή εξέλιξη χωρίς άλλο γεγονός.', 'facts' => [], 'quotes' => [], 'sources' => [ 'I1' ],
];
foreach ( $parallel_cases as $case ) {
    $raw = json_encode( [ 'stories' => [
        [ 'key' => $case['key'], 'title' => $case['title'], 'summary' => $case['summary'], 'facts' => [], 'quotes' => [], 'sources' => [ 'I1' ] ],
        $companion,
    ] ], JSON_UNESCAPED_UNICODE );
    $p = $D::parse_response( (string) $raw, $items_3303 );
    $flag = is_array( $p ) ? (array) ( $p['merged_flagged'] ?? [] ) : [];
    $ok = is_array( $p ) && 2 === count( $p['stories'] ) && [ $case['key'], 'companion-valid' ] === array_column( $p['stories'], 'key' ) && $case['summary'] === $p['stories'][0]['summary'] && 0 === (int) $p['stories_dropped'] && 1 === count( $flag ) && $case['key'] === $flag[0]['key'] && 1 === preg_match( '/^(Παράλληλα|Στο μεταξύ)/u', $flag[0]['sentence'] );
    dd_check( 'Παράλληλα flag (' . $case['key'] . '): story kept, warning recorded', $ok );
}
// Refresh with a Greek flagged story next to a good one keeps both and logs one warning.
$harvester->save_snapshot( $date, [ 'articles' => array_merge( $morning['articles'], $noon['articles'], [
    [ 'id' => 'm598', 'url' => 'https://politis.com.cy/m598', 'title' => 'Ένα ακόμη θέμα', 'content' => 'Το τελευταίο υλικό της ημέρας.', 'source' => 'politis.com.cy' ],
] ) ], 'noon' );
$batch598 = $D::collect_items( $date, $D::load( $date ) );
$ref598   = $batch598['items'][0]['ref'] ?? 'I1';
$D::set_ai_caller( static function ( $sys, $user ) use ( $ref598 ) {
    return json_encode( [ 'stories' => [
        [
            'key' => 'diethni-gegonota-us-ukraine', 'title' => 'Συμφωνία για αιχμαλώτους', 'importance' => 4, 'status' => 'new',
            'summary' => 'Παράλληλα, ο Ντόναλντ Τραμπ ανακοίνωσε νέα συμφωνία για ανταλλαγή 1.404 αιχμαλώτων.',
            'facts' => [], 'quotes' => [], 'sources' => [ $ref598 ],
        ],
        [
            'key' => 'nea-egkrisi', 'title' => 'Νέα έγκριση', 'importance' => 3, 'status' => 'new',
            'summary' => 'Η Βουλή ενέκρινε τον νέο κανονισμό.', 'facts' => [], 'quotes' => [], 'sources' => [ $ref598 ],
        ],
    ] ], JSON_UNESCAPED_UNICODE );
} );
$log598 = sys_get_temp_dir() . '/presshub-dossier-log598-' . getmypid() . '.log';
@unlink( $log598 );
PressHub_AI_Logger::set_log_file_path( $log598 );
$res598 = $D::refresh( $date, 'test' );
PressHub_AI_Logger::set_log_file_path( null );
$log_text598 = (string) @file_get_contents( $log598 );
@unlink( $log598 );
$dos598 = $D::load( $date );
$last598    = end( $dos598['history'] );
$flagged598 = (array) ( $last598['merged_flagged'] ?? [] );
dd_check( 'refresh: Greek flagged story is kept and does not abort the build', is_array( $res598 ) && in_array( $res598['status'], [ 'built', 'updated' ], true ) && isset( $dos598['stories']['nea-egkrisi'] ) && isset( $dos598['stories']['diethni-gegonota-us-ukraine'] ) && false !== mb_strpos( $dos598['stories']['diethni-gegonota-us-ukraine']['summary'], 'Παράλληλα' ) );
dd_check( 'refresh: Greek merged flag recorded in history', 0 === (int) $last598['stories_dropped'] && 1 === count( $flagged598 ) && 'diethni-gegonota-us-ukraine' === $flagged598[0]['key'] && false !== mb_strpos( $flagged598[0]['sentence'], 'Παράλληλα' ) );
dd_check( 'refresh: one WARNING log line records the flag', 1 === preg_match_all( '/\[WARNING\][^\n]*Daily dossier: flagged/', $log_text598 ) && false !== mb_strpos( $log_text598, 'diethni-gegonota-us-ukraine' ) && false !== mb_strpos( $log_text598, 'Παράλληλα' ) );
$D::set_ai_caller( null );

$D::set_ai_caller( null );
$D::set_now( null );

// 2.115.4: the Hub ticks every harvested article; that is no selection.
$pool = [
    [ 'id' => 'a1', 'url' => 'https://x.test/1' ],
    [ 'url' => 'https://x.test/2' ],
    [ 'title' => 'no id or url' ],
];
$C = 'PressHub_AI_News_Curator';
dd_check( 'whole pool by index is no selection', $C::selection_is_whole_pool( [ 0, 1, 2 ], $pool ) );
dd_check( 'whole pool by index as strings', $C::selection_is_whole_pool( [ '0', '1', '2' ], $pool ) );
dd_check( 'whole pool by id, url and index', $C::selection_is_whole_pool( [ 'a1', 'https://x.test/2', 2 ], $pool ) );
dd_check( 'a narrowed selection is kept', ! $C::selection_is_whole_pool( [ 0, 2 ], $pool ) );
dd_check( 'an empty selection is not a whole-pool selection', ! $C::selection_is_whole_pool( [], $pool ) );
dd_check( 'an empty pool is not covered', ! $C::selection_is_whole_pool( [ 0 ], [] ) );

// Clean up the snapshot folder.
$dir = $harvester->get_snapshot_dir( $date );
foreach ( (array) glob( $dir . '/*' ) as $f ) {
    @unlink( $f );
}
@rmdir( $dir );
@rmdir( dirname( $dir ) );
@rmdir( $GLOBALS['UPLOAD_DIR'] );

if ( $failures > 0 ) {
    fwrite( STDERR, "{$failures} of {$checks} checks failed\n" );
    exit( 1 );
}
echo "OK ({$checks} checks)\n";
