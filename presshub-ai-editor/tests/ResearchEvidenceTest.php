<?php
/**
 * Slice 2A of the Daily News Research Articles design (#411, issue #433):
 * evidence pack, recorded cuts, verified source list, research memory recall,
 * shared guidance budgets for the writer action and the evidence preview CLI.
 *
 * Acceptance tests written before the implementation (red first).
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

if ( ! class_exists( 'WP_CLI' ) ) {
    class WP_CLI {
        public static $commands = [];
        public static $logs = [];
        public static $successes = [];
        public static $errors = [];
        public static function add_command( $name, $callable ) { self::$commands[ $name ] = $callable; }
        public static function log( $message ) { self::$logs[] = (string) $message; }
        public static function success( $message ) { self::$successes[] = (string) $message; }
        public static function warning( $message ) { self::$logs[] = (string) $message; }
        public static function error( $message ) { self::$errors[] = (string) $message; throw new RuntimeException( 'wp-cli-error' ); }
    }
}

require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
require_once __DIR__ . '/settings-sections-helper.php';

$failures = [];
function rev_check( $label, $ok ) {
    global $failures;
    if ( ! $ok ) {
        $failures[] = $label;
    }
}

function rev_providers(): array {
    return [
        [ 'id' => 'gemini-main', 'type' => 'gemini', 'name' => 'Gemini', 'enabled' => true, 'api_key' => 'AIzaSyTESTKEY0000000000000000000000001', 'default_model' => 'gemini-3.1-flash', 'available_models' => [ 'gemini-3.1-flash' ] ],
        [ 'id' => 'deepseek-main', 'type' => 'deepseek', 'name' => 'DeepSeek', 'enabled' => true, 'api_key' => 'sk-dsTESTKEY0000000000000000000000001', 'default_model' => 'deepseek-chat', 'available_models' => [ 'deepseek-chat' ] ],
    ];
}

function rev_reset_tables(): void {
    global $wpdb;
    $wpdb->tables['wp_presshub_ai_token_logs'] = [];
    $wpdb->tables['wp_presshub_ai_generation_records'] = [];
    $wpdb->auto_increments['wp_presshub_ai_token_logs'] = 0;
    $wpdb->auto_increments['wp_presshub_ai_generation_records'] = 0;
}

function rev_deepseek_filter( array $results, int $fetch_count = 0, string $long_content_url = '' ): callable {
    return static function ( $existing, $req ) use ( $results, $long_content_url ) {
        [ $url, $args ] = $req;
        $body = json_decode( (string) ( $args['body'] ?? '' ), true );
        if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => $results ] ) ];
        }
        if ( 'https://api.deepseek.com/v1/tools/fetch' === $url ) {
            $u = (string) ( $body['url'] ?? '' );
            $content = $u === $long_content_url ? str_repeat( 'Ν', 6100 ) : 'Fetched page text for ' . $u;
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'url' => $u, 'content' => $content ] ) ];
        }
        return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
    };
}

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'upload_files', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();
PressHub_Social_Settings::get_instance()->register_settings();
PressHub_Settings_Registry::reset();
PressHub_Settings_Registry::ensure_registered();

// =========================================================================
// A. Setting, guidance budgets and shared keys.
// =========================================================================
$entry = PressHub_Settings_Registry::get( 'presshub_ai_research_memory_wait_min' );
rev_check( 'memory wait setting is registered, active and rendered', is_array( $entry ) && 'active' === ( $entry['status'] ?? '' ) && ! empty( $entry['rendered'] ) );
rev_check( 'memory wait default is 10 minutes', 10 === PressHub_Settings_Registry::default_value( 'presshub_ai_research_memory_wait_min' ) );
rev_check( 'memory wait setting belongs to Daily Briefing', 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_memory_wait_min' ) );
$has_mem_methods = method_exists( 'PressHub_AI_Settings_Storage', 'sanitize_research_memory_wait_min' ) && method_exists( 'PressHub_AI_Settings_Storage', 'get_research_memory_wait_min' );
rev_check( 'memory wait sanitizer and getter exist', $has_mem_methods );
rev_check( 'memory wait sanitizer clamps 0-30 and non-numeric to 10', $has_mem_methods && 0 === PressHub_AI_Settings_Storage::sanitize_research_memory_wait_min( -2 ) && 30 === PressHub_AI_Settings_Storage::sanitize_research_memory_wait_min( 99 ) && 10 === PressHub_AI_Settings_Storage::sanitize_research_memory_wait_min( 'abc' ) );
$GLOBALS['OPTIONS_STORE'] = [];
rev_check( 'memory wait getter defaults to 10', $has_mem_methods && 10 === PressHub_AI_Settings_Storage::get_research_memory_wait_min() );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_memory_wait_min'] = '15';
rev_check( 'memory wait getter returns stored value', $has_mem_methods && 15 === PressHub_AI_Settings_Storage::get_research_memory_wait_min() );

$GLOBALS['OPTIONS_STORE'] = [
    'presshub_ai_configured_providers' => rev_providers(),
    'presshub_ai_research_search_provider' => 'gemini-main',
];
$daily = presshub_test_render_section( 'daily-briefing' );
rev_check( 'Research articles group renders the memory wait field', false !== strpos( $daily, 'name="presshub_ai_research_memory_wait_min"' ) );

// Shared guidance budgets carry the writer action (not copied into the custom evidence block).
$budget_classes = [
    'PressHub_AI_Editorial_Agenda',
    'PressHub_AI_Stakeholders',
    'PressHub_AI_Policy_Fiches',
    'PressHub_AI_Fact_Checks',
];
foreach ( $budget_classes as $class ) {
    $has = class_exists( $class ) && defined( $class . '::BUDGETS' );
    $budget = $has ? $class::BUDGETS['research_article'] ?? null : null;
    rev_check( "{$class} has a research_article guidance budget", is_int( $budget ) && $budget > 0 );
    rev_check( "{$class} budget_for('research_article') is positive", class_exists( $class ) && method_exists( $class, 'budget_for' ) && $class::budget_for( 'research_article' ) > 0 );
}
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_others_posts', 'publish_posts', 'upload_files', 'manage_options' ];
$knowledge = presshub_test_render_section( 'editorial-knowledge' );
rev_check( 'Editorial knowledge budget table names the research writer action', false !== strpos( $knowledge, 'Research article' ) );

// =========================================================================
// B. Research memory recall (separate cache, no 7-day skip, cached reads only).
// =========================================================================
$has_bridge = class_exists( 'PressHub_AI_Memory_Bridge' ) && method_exists( 'PressHub_AI_Memory_Bridge', 'queue_research_recall' ) && method_exists( 'PressHub_AI_Memory_Bridge', 'research_memories' ) && method_exists( 'PressHub_AI_Memory_Bridge', 'wait_for_research_recall' );
rev_check( 'research memory recall methods exist', $has_bridge );
if ( $has_bridge ) {
    $B = 'PressHub_AI_Memory_Bridge';
    $GLOBALS['OPTIONS_STORE'] = [ 'presshub_ai_memory_bridge_enabled' => 1, 'presshub_ai_dossier_enabled' => 1 ];
    PressHub_AI_Knowledge_Cuts::clear_pending();
    PressHub_AI_Knowledge_Cuts::clear_last_material();
    $t = strtotime( '2026-12-20 08:00:00 UTC' );
    $B::set_now( $t );
    $B::set_sleeper( null );
    $B::queue_research_recall( '2026-12-20', 'budget', 'Προϋπολογισμός 2027 νέα' );
    $queue = $B::get_queue();
    $job   = null;
    foreach ( $queue as $q ) {
        if ( 'research' === ( $q['source'] ?? '' ) ) {
            $job = $q;
        }
    }
    rev_check( 'queue_research_recall queues a recall job in the research namespace', is_array( $job ) && 'recall' === ( $job['kind'] ?? '' ) && 'research' === ( $job['source'] ?? '' ) && 'research:2026-12-20:budget' === ( $job['key'] ?? '' ) && '2026-12-20' === ( $job['date'] ?? '' ) && false !== strpos( (string) ( $job['id'] ?? '' ), 'research:2026-12-20:budget' ) );
    $claimed = $B::claim_next();
    rev_check( 'the worker claim payload stays a normal recall job', is_array( $claimed ) && 'recall' === ( $claimed['kind'] ?? '' ) && 'Προϋπολογισμός 2027 νέα' === ( $claimed['query'] ?? '' ) && '2026-12-20' === ( $claimed['date'] ?? '' ) && 10 === (int) ( $claimed['limit'] ?? 0 ) );
    $job_id = (string) ( $claimed['id'] ?? '' );
    $GLOBALS['OPTIONS_STORE']['presshub_ai_memory_recall_research_2026-12-20'] = []; // no stale cache
    $raw_memories = [
        [ 'id' => 'm1', 'text' => 'Πρόσφατη μνήμη 19 Δεκ', 'date' => '2026-12-19' ],
        [ 'id' => 'm2', 'text' => 'Σημερινή μνήμη 20 Δεκ', 'date' => '2026-12-20' ],
        [ 'id' => 'm3', 'text' => 'Παλιά μνήμη', 'date' => '2026-10-01' ],
        [ 'id' => 'm4', 'text' => 'Future memory after the day', 'date' => '2026-12-21' ],
        [ 'id' => 'm5', 'text' => 'Own retained article', 'date' => '2026-12-19', 'document_id' => 'research:2026-12-20:budget' ],
        [ 'id' => 'm6', 'text' => 'Πρόσφατη μνήμη 19 Δεκ', 'date' => '2026-12-19' ],
        [ 'id' => 'm7', 'text' => str_repeat( 'λ', 700 ), 'date' => '2026-12-18' ],
        [ 'id' => 'm8', 'text' => 'Memory eight', 'date' => '2026-12-17' ],
        [ 'id' => 'm9', 'text' => 'Memory nine', 'date' => '2026-12-16' ],
        [ 'id' => 'm10', 'text' => 'Memory ten', 'date' => '2026-12-15' ],
    ];
    $B::complete( $job_id, [ 'memories' => $raw_memories ] );
    $r_cache = $B::get_research_cache( '2026-12-20' );
    $entry_r = $r_cache['research:2026-12-20:budget'] ?? null;
    rev_check( 'complete writes the separate research recall cache', is_array( $entry_r ) && isset( $GLOBALS['OPTIONS_STORE']['presshub_ai_memory_recall_research_2026-12-20'] ) && empty( $GLOBALS['OPTIONS_STORE']['presshub_ai_memory_recall_2026-12-20'] ) );
    $mem_rows = is_array( $entry_r ) ? (array) ( $entry_r['memories'] ?? [] ) : [];
    $texts    = array_column( $mem_rows, 'text' );
    rev_check( 'research recall keeps memories newer than 7 days (same day and 1 day old)', in_array( 'Σημερινή μνήμη 20 Δεκ', $texts, true ) && in_array( 'Πρόσφατη μνήμη 19 Δεκ', $texts, true ) );
    rev_check( 'research recall drops future, own-document and duplicate memories', ! in_array( 'Future memory after the day', $texts, true ) && ! in_array( 'Own retained article', $texts, true ) && 1 === count( array_keys( $texts, 'Πρόσφατη μνήμη 19 Δεκ', true ) ) );
    rev_check( 'research recall clips long memories to 600 characters', in_array( 600, array_map( 'mb_strlen', $texts ), true ) );
    rev_check( 'research recall caps to its documented item count and stores cuts', 6 === count( $mem_rows ) && ! empty( $entry_r['cuts'] ) && in_array( 'clipped', array_column( $entry_r['cuts'], 'reason' ), true ) && in_array( 'max_items', array_column( $entry_r['cuts'], 'reason' ), true ) );

    // Reading the cache notes its cuts for the writer action and returns recent memories.
    $GLOBALS['CAPTURED_GETS']     = [];
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $read_cuts = [];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_editorial_agenda_budgets'] = [];
    $mems = $B::research_memories( '2026-12-20', [ 'budget' ], 'research_article', $read_cuts );
    rev_check( 'research_memories returns cached memories for the research namespace', count( $mems ) === 6 && in_array( 'Σημερινή μνήμη 20 Δεκ', array_column( $mems, 'text' ), true ) && false === stripos( json_encode( $mems ), 'Future memory' ) );
    rev_check( 'research_memories returns cuts recorded for the writer action', ! empty( $read_cuts ) && in_array( 'clipped', array_column( $read_cuts, 'reason' ), true ) && in_array( 'max_items', array_column( $read_cuts, 'reason' ), true ) );
    PressHub_AI_Knowledge_Cuts::start_call( 'research_article' );
    $last = PressHub_AI_Knowledge_Cuts::last_material();
    rev_check( 'memory cuts reach Knowledge_Cuts for research_article', is_array( $last ) && ! empty( $last ) );
    rev_check( 'reading cached recall makes no HTTP call to Hindsight or a provider', empty( $GLOBALS['CAPTURED_GETS'] ) && empty( $GLOBALS['CAPTURED_REQUESTS'] ) );

    // forget_cached also drops invalidated memories from the research cache.
    $B::forget_cached( [ 'm1' ] );
    $after_forget = $B::get_research_cache( '2026-12-20' );
    $texts_after  = array_column( (array) ( $after_forget['research:2026-12-20:budget']['memories'] ?? [] ), 'text' );
    rev_check( 'forget_cached removes an invalidated memory from the research cache too', ! in_array( 'Πρόσφατη μνήμη 19 Δεκ', $texts_after, true ) );

    // Waiting on the worker's cache (no Hindsight request) and timeout.
    $GLOBALS['OPTIONS_STORE']['presshub_ai_memory_bridge_queue'] = [];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_memory_recall_research_2026-12-20'] = [];
    $B::set_now( $t );
    $B::queue_research_recall( '2026-12-20', 'waited', 'Ερώτημα μνήμης' );
    $tick = 0;
    $B::set_sleeper( static function ( $seconds ) use ( $B, &$tick, $t ) {
        $tick++;
        if ( 1 === $tick ) {
            $q = $B::get_queue();
            $id = '';
            foreach ( $q as $job ) {
                if ( 'research' === ( $job['source'] ?? '' ) && 'research:2026-12-20:waited' === ( $job['key'] ?? '' ) ) {
                    $id = (string) $job['id'];
                }
            }
            if ( '' !== $id ) {
                $B::claim_next();
                $B::complete( $id, [ 'memories' => [ [ 'id' => 'w1', 'text' => 'Waited memory', 'date' => '2026-12-19' ] ] ] );
            }
        }
        $B::set_now( $t + $tick );
    } );
    $missing = [ 'x' ];
    $waited  = $B::wait_for_research_recall( '2026-12-20', [ 'waited' ], 3, $missing );
    rev_check( 'wait_for_research_recall returns when the worker fills the research cache', true === $waited && [] === $missing && isset( $B::get_research_cache( '2026-12-20' )['research:2026-12-20:waited'] ) );
    rev_check( 'waiting on the cache makes no HTTP call', empty( $GLOBALS['CAPTURED_GETS'] ) && empty( $GLOBALS['CAPTURED_REQUESTS'] ) );

    $GLOBALS['OPTIONS_STORE']['presshub_ai_memory_bridge_queue'] = [];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_memory_recall_research_2026-12-20'] = [];
    $B::set_now( $t );
    $B::queue_research_recall( '2026-12-20', 'slow', 'Αργό ερώτημα' );
    $tick = 0;
    $B::set_sleeper( static function ( $seconds ) use ( $B, &$tick, $t ) {
        $tick++;
        $B::set_now( $t + $tick );
    } );
    $missing = [];
    $waited  = $B::wait_for_research_recall( '2026-12-20', [ 'slow' ], 2, $missing );
    rev_check( 'wait_for_research_recall times out and reports the missing key', false === $waited && [ 'slow' ] === $missing );
    rev_check( 'a timeout does not drop the queued recall job', isset( $B::get_queue()['recall:research:2026-12-20:slow'] ) );

    $B::set_sleeper( null );
    $B::set_now( null );
    $GLOBALS['OPTIONS_STORE'] = [];
}

// =========================================================================
// C. Evidence pack, verified sources, cuts, quotes and memory integration.
// =========================================================================
rev_check( 'research evidence class exists', class_exists( 'PressHub_AI_Research_Evidence' ) && method_exists( 'PressHub_AI_Research_Evidence', 'build' ) );
if ( class_exists( 'PressHub_AI_Research_Evidence' ) && class_exists( 'PressHub_AI_Research_Web_Fetch' ) ) {
    $E = 'PressHub_AI_Research_Evidence';
    $fetch = 'PressHub_AI_Research_Web_Fetch';
    $fetch::set_resolver( static function ( $host ) {
        if ( 'example.test' === $host ) { return [ '93.184.216.34' ]; }
        return [];
    } );

    rev_reset_tables();
    rev_reset_globals();
    $GLOBALS['OPTIONS_STORE'] = [
        'presshub_ai_configured_providers' => rev_providers(),
        'presshub_ai_research_search_mode' => 'deepseek_search_api',
        'presshub_ai_research_search_provider' => 'deepseek-main',
        'presshub_ai_research_max_queries_per_topic' => '3',
        'presshub_ai_research_max_sources_per_topic' => '3',
        'presshub_ai_research_deepseek_fetch_top' => '3',
        'presshub_ai_research_search_languages' => [ 'el' ],
        'presshub_ai_research_extra_search_languages' => 0,
        'presshub_ai_research_max_sources_per_website' => 6,
        'presshub_ai_research_min_source_languages' => 1,
        'presshub_ai_memory_bridge_enabled' => 1,
        'presshub_ai_dossier_enabled' => 1,
        'presshub_ai_memory_recall_research_2026-12-20' => [
            'research:2026-12-20:budget' => [
                'at' => 100,
                'memories' => [
                    [ 'id' => 'mem1', 'text' => 'Παλαιότερη μνήμη για τον προϋπολογισμό 2026', 'date' => '2026-12-19' ],
                    [ 'id' => 'mem2', 'text' => 'Σημερινό στοιχείο μνήμης', 'date' => '2026-12-20' ],
                ],
            ],
        ],
        'presshub_ai_document_portal_docs' => [
            'doc1'   => [ 'id' => 'doc1', 'url' => 'https://93.184.216.50/doc.pdf', 'title' => 'Προϋπολογισμός 2027 επίσημο έγγραφο', 'source_name' => 'Βουλή', 'ingested_ts' => 100 ],
            'doc2'   => [ 'id' => 'doc2', 'url' => 'https://93.184.216.50/other.pdf', 'title' => 'Άσχετο έγγραφο για αθλητικά', 'source_name' => 'Βουλή', 'ingested_ts' => 101 ],
        ],
        'presshub_ai_document_portal_body_doc1' => str_repeat( 'Έγγραφο ', 700 ),
        'presshub_ai_social_monitor_posts' => [
            'post1' => [ 'id' => 'post1', 'platform' => 'x', 'handle' => 'ypoik', 'url' => 'https://93.184.216.51/post', 'text' => 'Post for προϋπολογισμός 2027', 'created_ts' => 100 ],
            'post2' => [ 'id' => 'post2', 'platform' => 'x', 'handle' => 'other', 'url' => 'https://93.184.216.51/other', 'text' => 'Άσχετη ανάρτηση', 'created_ts' => 101 ],
        ],
        'presshub_ai_social_trending_candidates' => [
            't1' => [ 'key' => 't1', 'platform' => 'tiktok', 'text' => 'Trending προϋπολογισμός 2027', 'url' => 'https://93.184.216.53/trend', 'created_ts' => 100 ],
            't2' => [ 'key' => 't2', 'platform' => 'tiktok', 'text' => ' Άσχετο trending', 'url' => 'https://93.184.216.53/other', 'created_ts' => 101 ],
        ],
        'presshub_ai_corrections' => [
            'c1' => [ 'id' => 'c1', 'fact' => 'Ο προϋπολογισμός 2027 ψηφίστηκε στις 20 Δεκεμβρίου', 'wrong' => '', 'match' => [ 'προϋπολογισμός' ], 'since' => '2026-12-20', 'active' => true, 'created_at' => 100, 'updated_at' => 100 ],
        ],
        'presshub_ai_research_articles_recent' => [
            [ 'date' => '2026-12-05', 'topic_key' => 'budget', 'story_key' => 'proypologismos-2027', 'post_id' => 0, 'title' => 'Προϋπολογισμός 2027 περσινή ανάλυση', 'angle' => 'γωνία', 'whats_new' => '' ],
        ],
    ];
    $dossier = [
        'schema' => 1,
        'date' => '2026-12-20',
        'created_at' => '2026-12-20T07:00:00Z',
        'updated_at' => '2026-12-20T08:00:00Z',
        'revision' => 1,
        'next_ref' => 3,
        'items' => [
            'id:a1' => [
                'key' => 'id:a1', 'ref' => 'I1',
                'full' => 'Η κυβέρνηση ανακοίνωσε τον προϋπολογισμό του 2027. «Θα στηρίξουμε τα νοικοκυριά» είπε ο υπουργός.',
                'content' => 'Η κυβέρνηση ανακοίνωσε τον προϋπολογισμό του 2027.',
                'meta' => [ 'title' => 'Κυβέρνηση: προϋπολογισμός 2027', 'url' => 'https://93.184.216.40/a', 'source' => 'Πηγή Α', 'kind' => 'article' ],
            ],
            'id:pr1' => [
                'key' => 'id:pr1', 'ref' => 'I2',
                'full' => 'Δελτίο τύπου: νέες ρυθμίσεις για τον προϋπολογισμό 2027.',
                'content' => 'Δελτίο τύπου για τον προϋπολογισμό 2027.',
                'meta' => [ 'title' => 'Δελτίο τύπου ΥΠΟΙΚ για προϋπολογισμό 2027', 'url' => 'https://93.184.216.52/press', 'source' => 'ΥΠΟΙΚ', 'kind' => 'press_release' ],
            ],
        ],
        'stories' => [
            'proypologismos-2027' => [
                'key' => 'proypologismos-2027', 'title' => 'Προϋπολογισμός 2027', 'category' => 'Οικονομία', 'importance' => 5, 'status' => 'new',
                'summary' => 'Σύνοψη προϋπολογισμού', 'whats_new' => '', 'facts' => [ 'Γεγονός 1' ],
                'quotes' => [
                    [ 'text' => 'Θα στηρίξουμε τα νοικοκυριά', 'speaker' => 'Υπουργός', 'role' => 'Οικονομικών', 'item' => 'id:a1' ],
                    [ 'text' => 'Αυτή η δήλωση δεν υπάρχει στην πηγή', 'speaker' => 'Ψευδής', 'role' => '', 'item' => 'id:a1' ],
                ],
                'sources' => [ 'id:a1' ], 'updated_at' => '2026-12-20T08:00:00Z',
            ],
            'unrelated-story' => [
                'key' => 'unrelated-story', 'title' => 'Αθλητικά νέα', 'category' => 'Αθλητικά', 'importance' => 4, 'status' => 'new',
                'summary' => 'Άσχετη σύνοψη', 'whats_new' => '', 'facts' => [], 'quotes' => [], 'sources' => [ 'id:a1' ], 'updated_at' => '2026-12-20T08:00:00Z',
            ],
            'proypologismos-2027-other' => [
                'key' => 'proypologismos-2027-other', 'title' => 'Προϋπολογισμός 2027: άλλη είδηση', 'category' => 'Οικονομία', 'importance' => 5, 'status' => 'new',
                'summary' => 'Άλλη ξεχωριστή είδηση για τον προϋπολογισμό του 2027', 'whats_new' => '', 'facts' => [], 'quotes' => [], 'sources' => [ 'id:a1' ], 'updated_at' => '2026-12-20T08:00:00Z',
            ],
        ],
    ];
    for ( $i = 2; $i <= 5; $i++ ) {
        $dossier['stories'][ 'proypologismos-2027-' . $i ] = [
            'key' => 'proypologismos-2027-' . $i, 'title' => 'Προϋπολογισμός 2027 μέρος ' . $i, 'category' => 'Οικονομία', 'importance' => 2, 'status' => 'new',
            'summary' => 'Ακόμη σύνοψη προϋπολογισμού', 'whats_new' => '', 'facts' => [], 'quotes' => [], 'sources' => [ 'id:a1' ], 'updated_at' => '2026-12-20T08:00:00Z',
        ];
    }
    $GLOBALS['OPTIONS_STORE'][ PressHub_AI_Daily_Dossier::option_name( '2026-12-20' ) ] = $dossier;
    $GLOBALS['GET_POSTS_RESULT'] = [
        (object) [ 'ID' => 901, 'post_title' => 'Προϋπολογισμός 2027: παλαιότερη ανάλυση', 'post_date' => '2026-12-10 10:00:00', 'post_content' => 'Παλαιότερο κείμενο για τον προϋπολογισμό' ],
        (object) [ 'ID' => 902, 'post_title' => 'Άσχετο post', 'post_date' => '2026-12-11 10:00:00', 'post_content' => 'Άσχετο περιεχόμενο' ],
    ];
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURED_GETS']     = [];
    $GLOBALS['CAPTURE_FILTER'] = rev_deepseek_filter( [
        [ 'title' => 'Web A', 'url' => 'https://93.184.216.40/a', 'snippet' => 'Snippet A', 'score' => 2.8, 'date' => '2026-12-19', 'authority' => 3 ],
        [ 'title' => 'Web B', 'url' => 'https://93.184.216.40/b', 'snippet' => 'Snippet B', 'score' => 2.5, 'date' => '2026-12-18', 'authority' => 2 ],
        [ 'title' => 'Web C', 'url' => 'https://93.184.216.40/c', 'snippet' => 'Snippet C', 'score' => 2.0 ],
    ], 3, 'https://93.184.216.40/a' );
    $topic = [
        'slug' => 'budget', 'title' => 'Προϋπολογισμός 2027', 'angle' => 'Τι αλλάζει για τα νοικοκυριά',
        'story_key' => 'proypologismos-2027', 'key_questions' => [ 'Ποια μέτρα περιλαμβάνει;' ],
        'web_queries' => [ 'Προϋπολογισμός 2027' ], 'hindsight_queries' => [ 'Προϋπολογισμός 2027 ιστορικό' ],
        'matched_dossier_keys' => [ 'proypologismos-2027' ], 'matched_entities' => [ 'Υπουργείο Οικονομικών' ], 'whats_new' => '',
    ];
    PressHub_AI_Knowledge_Cuts::clear_pending();
    PressHub_AI_Knowledge_Cuts::clear_last_material();
    $pack = $E::build( $topic, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
    rev_check( 'evidence build returns a pack', is_array( $pack ) && '2026-12-20' === ( $pack['date'] ?? '' ) && 'budget' === ( $pack['topic']['topic_key'] ?? '' ) );
    if ( is_array( $pack ) ) {
        $by_ref = [];
        foreach ( (array) ( $pack['sources'] ?? [] ) as $s ) { $by_ref[ $s['ref'] ?? '' ] = $s; }
        rev_check( 'pack has the three web sources', isset( $by_ref['web:1'], $by_ref['web:2'], $by_ref['web:3'] ) );
        rev_check( 'web source content is clipped to WEB_SOURCE_CHARS and marked verified/citable', isset( $by_ref['web:1'] ) && mb_strlen( (string) $by_ref['web:1']['content'] ) <= $E::WEB_SOURCE_CHARS + 1 && true === $by_ref['web:1']['citable'] && 'web_search' === $by_ref['web:1']['source_type'] );
        rev_check( 'matching Dossier story is included, unrelated story excluded', isset( $by_ref['dossier:proypologismos-2027'] ) && ! isset( $by_ref['dossier:unrelated-story'] ) && 'dossier_story' === $by_ref['dossier:proypologismos-2027']['source_type'] );
        rev_check( 'a topic that names one dossier story gets only that story (no loose-text dossier expansion)', ! isset( $by_ref['dossier:proypologismos-2027-other'] ) && ! isset( $by_ref['dossier:proypologismos-2027-2'] ) && 1 === count( array_filter( array_keys( $by_ref ), static function ( $r ) { return 0 === strpos( (string) $r, 'dossier:' ); } ) ) );
        rev_check( 'Dossier quotes stay verbatim and a fabricated quote is dropped', isset( $by_ref['dossier:proypologismos-2027'] ) && 1 === count( $by_ref['dossier:proypologismos-2027']['quotes'] ) && 'Θα στηρίξουμε τα νοικοκυριά' === $by_ref['dossier:proypologismos-2027']['quotes'][0]['text'] && 1 === (int) ( $pack['quotes_dropped'] ?? 0 ) && false === strpos( (string) $by_ref['dossier:proypologismos-2027']['content'], 'Αυτή η δήλωση δεν υπάρχει' ) );
        rev_check( 'press release item is included as a source', isset( $by_ref['press:id:pr1'] ) && 'press_release' === $by_ref['press:id:pr1']['source_type'] );
        rev_check( 'matching Document Portal filing is included and clipped, unrelated excluded', isset( $by_ref['document:doc1'] ) && ! isset( $by_ref['document:doc2'] ) && mb_strlen( (string) $by_ref['document:doc1']['content'] ) <= $E::INTERNAL_SOURCE_CHARS + 1 && 'document' === $by_ref['document:doc1']['source_type'] );
        rev_check( 'matching social post and trending signal are included, unrelated excluded', isset( $by_ref['social:post1'], $by_ref['trending:t1'] ) && ! isset( $by_ref['social:post2'] ) && ! isset( $by_ref['trending:t2'] ) );
        rev_check( 'matching archive post, correction and ledger entry are included', isset( $by_ref['archive:901'], $by_ref['correction:c1'], $by_ref['ledger:2026-12-05:budget'] ) && ! isset( $by_ref['archive:902'] ) );
        $mem_refs = array_values( array_filter( array_keys( $by_ref ), static function ( $r ) { return 0 === strpos( $r, 'memory:research:2026-12-20:budget:' ); } ) );
        rev_check( 'cached research memory becomes internal sources', 2 === count( $mem_refs ) && 'memory' === $by_ref[ $mem_refs[0] ]['source_type'] && false === $by_ref[ $mem_refs[0] ]['citable'] && false !== strpos( (string) $by_ref[ $mem_refs[0] ]['content'], 'Παλαιότερη μνήμη' ) );
        $ver_refs = array_column( (array) ( $pack['verified_sources'] ?? [] ), 'ref' );
        rev_check( 'verified_sources lists web and public internal addresses, never dossier, memory or corrections', in_array( 'web:1', $ver_refs, true ) && in_array( 'web:2', $ver_refs, true ) && in_array( 'document:doc1', $ver_refs, true ) && in_array( 'archive:901', $ver_refs, true ) && ! in_array( 'dossier:proypologismos-2027', $ver_refs, true ) && ! in_array( 'correction:c1', $ver_refs, true ) && ! in_array( 'ledger:2026-12-05:budget', $ver_refs, true ) && ! in_array( $mem_refs[0], $ver_refs, true ) );
        rev_check( 'dossier story with item URL stays non-citable and has no URL in pack', isset( $by_ref['dossier:proypologismos-2027'] ) && false === $by_ref['dossier:proypologismos-2027']['citable'] && '' === (string) ( $by_ref['dossier:proypologismos-2027']['url'] ?? '' ) );
        $ver_urls = array_column( (array) ( $pack['verified_sources'] ?? [] ), 'url' );
        rev_check( 'every verified source has a validated URL', count( $ver_urls ) >= 2 && count( array_filter( $ver_urls, 'strlen' ) ) === count( $ver_urls ) && in_array( get_permalink( 901 ), $ver_urls, true ) );
        rev_check( 'memory metadata records keys and no missing key when cached', true === ( $pack['memory']['enabled'] ?? null ) && [ 'budget' ] === ( $pack['memory']['keys'] ?? [] ) && [] === ( $pack['memory']['missing'] ?? null ) && 2 === (int) ( $pack['memory']['count'] ?? 0 ) );
        rev_check( 'search metadata keeps provider, queries and dropped sources', 'deepseek_search_api' === ( $pack['search']['provider'] ?? '' ) && [ 'Προϋπολογισμός 2027' ] === ( $pack['search']['queries_run'] ?? [] ) && is_array( $pack['search']['dropped'] ?? null ) );
        $cut_items = array_column( (array) ( $pack['cuts'] ?? [] ), 'item' );
        $cut_reasons = array_column( (array) ( $pack['cuts'] ?? [] ), 'reason' );
        $has_web_clip = false;
        $has_doc_clip = false;
        $has_dossier_cap = false;
        foreach ( (array) ( $pack['cuts'] ?? [] ) as $c ) {
            if ( 'clipped' === ( $c['reason'] ?? '' ) && $E::WEB_SOURCE_CHARS === (int) ( $c['limit'] ?? 0 ) && false !== strpos( (string) ( $c['item'] ?? '' ), 'web' ) ) { $has_web_clip = true; }
            if ( 'clipped' === ( $c['reason'] ?? '' ) && $E::INTERNAL_SOURCE_CHARS === (int) ( $c['limit'] ?? 0 ) && false !== strpos( (string) ( $c['item'] ?? '' ), 'document' ) ) { $has_doc_clip = true; }
            if ( 'max_items' === ( $c['reason'] ?? '' ) && $E::DOSSIER_MAX === (int) ( $c['limit'] ?? 0 ) && false !== strpos( (string) ( $c['item'] ?? '' ), 'dossier' ) ) { $has_dossier_cap = true; }
        }
        rev_check( 'cuts record web content clip and document clip', $has_web_clip && $has_doc_clip );
        rev_check( 'no dossier cap cut when the topic names its one dossier story', false === $has_dossier_cap );
        rev_check( 'the pack does not copy shared guidance (fiches/fact checks) into its custom block', empty( array_filter( (array) $pack['sources'], static function ( $s ) { return in_array( $s['source_type'] ?? '', [ 'policy_fiche', 'stakeholder', 'fact_check' ], true ); } ) ) );
        rev_check( 'evidence build made no Hindsight HTTP call', empty( array_filter( $GLOBALS['CAPTURED_REQUESTS'], static function ( $r ) { return false !== strpos( (string) $r[0], '9178' ) || false !== strpos( (string) $r[0], 'hindsight' ); } ) ) );
        PressHub_AI_Knowledge_Cuts::start_call( 'research_article' );
        $last_cuts = PressHub_AI_Knowledge_Cuts::last_material();
        rev_check( 'the pack cuts are pending for the research_article call record', is_array( $last_cuts ) && ! empty( $last_cuts ) && in_array( 'clipped', array_column( $last_cuts, 'reason' ), true ) );
        PressHub_AI_Knowledge_Cuts::clear_pending();
    }
    // A topic that names no dossier story may still match dossier stories by text; its cap is recorded.
    $cap_topic = $topic;
    $cap_topic['story_key'] = '';
    $cap_topic['matched_dossier_keys'] = [];
    $cap_pack = $E::build( $cap_topic, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
    $cap_cut = false;
    if ( is_array( $cap_pack ) ) {
        foreach ( (array) ( $cap_pack['cuts'] ?? [] ) as $c ) {
            if ( 'max_items' === ( $c['reason'] ?? '' ) && $E::DOSSIER_MAX === (int) ( $c['limit'] ?? 0 ) && false !== strpos( (string) ( $c['item'] ?? '' ), 'dossier' ) ) {
                $cap_cut = true;
            }
        }
    }
    rev_check( 'no dossier max_items cut or drop when no dossier story is named (per-kind cap guidance)', false === $cap_cut && is_array( $cap_pack ) && 6 === count( array_filter( (array) ( $cap_pack['sources'] ?? [] ), static function ( $s ) { return 'dossier_story' === ( $s['source_type'] ?? '' ); } ) ) );
    PressHub_AI_Knowledge_Cuts::clear_pending();

    // C2. Safe-fetch enrichment for web sources without content, and D11 two-source minimum.
    rev_reset_tables();
    rev_reset_globals();
    $GLOBALS['OPTIONS_STORE'] = [
        'presshub_ai_configured_providers' => rev_providers(),
        'presshub_ai_research_search_mode' => 'deepseek_search_api',
        'presshub_ai_research_search_provider' => 'deepseek-main',
        'presshub_ai_research_max_queries_per_topic' => '1',
        'presshub_ai_research_max_sources_per_topic' => '3',
        'presshub_ai_research_deepseek_fetch_top' => '0',
        'presshub_ai_research_search_languages' => [ 'en' ],
        'presshub_ai_research_extra_search_languages' => 0,
        'presshub_ai_research_max_sources_per_website' => 6,
        'presshub_ai_research_min_source_languages' => 1,
        'presshub_ai_memory_bridge_enabled' => 0,
    ];
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURED_GETS']     = [];
    $GLOBALS['CAPTURE_FILTER'] = rev_deepseek_filter( [
        [ 'title' => 'One', 'url' => 'https://93.184.216.60/1', 'snippet' => 'S1', 'score' => 2.5 ],
        [ 'title' => 'Two', 'url' => 'https://93.184.216.60/2', 'snippet' => 'S2', 'score' => 2.4 ],
        [ 'title' => 'Three', 'url' => 'https://93.184.216.60/3', 'snippet' => 'S3', 'score' => 2.3 ],
    ] );
    $GLOBALS['GET_RESPONSE_FILTER'] = static function ( $url, $args ) {
        if ( 'https://93.184.216.60/1' === $url ) {
            return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<html><body><p>Fetched page one text</p><script>bad()</script></body></html>' ];
        }
        if ( 'https://93.184.216.60/2' === $url ) {
            return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => '<article><p>Fetched page two text</p></article>' ];
        }
        return [ 'response' => [ 'code' => 404 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => 'missing' ];
    };
    $topic2 = [
        'slug' => 'pages', 'title' => 'Pages', 'angle' => '', 'story_key' => 'pages', 'key_questions' => [],
        'web_queries' => [ 'pages query' ], 'hindsight_queries' => [], 'matched_dossier_keys' => [], 'matched_entities' => [], 'whats_new' => '',
    ];
    $pack2 = $E::build( $topic2, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
    rev_check( 'evidence fetches missing page text through the safe fetcher', is_array( $pack2 ) && 3 === count( $GLOBALS['CAPTURED_GETS'] ) );
    if ( is_array( $pack2 ) ) {
        $refs2 = [];
        foreach ( $pack2['sources'] as $s ) { $refs2[ $s['ref'] ] = $s; }
        rev_check( 'sources with fetched page text are kept with plain text only', isset( $refs2['web:1'], $refs2['web:2'] ) && false !== strpos( (string) $refs2['web:1']['content'], 'Fetched page one text' ) && false === strpos( (string) $refs2['web:1']['content'], 'bad()' ) && false !== strpos( (string) $refs2['web:2']['content'], 'Fetched page two text' ) );
        rev_check( 'a source whose page fetch fails is dropped and recorded', ! isset( $refs2['web:3'] ) && 1 === count( array_filter( (array) $pack2['dropped'], static function ( $d ) { return 'no_page_text' === ( $d['reason'] ?? '' ); } ) ) && 2 === count( $pack2['verified_sources'] ) );
        rev_check( 'memory disabled means no memory sources or queue and no error', false === ( $pack2['memory']['enabled'] ?? null ) && [] === ( $pack2['memory']['keys'] ?? [ 'x' ] ) );
    }

    // Only one usable page -> loud failure, no internal-only fallback.
    $GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_sources_per_topic'] = '2';
    $GLOBALS['CAPTURE_FILTER'] = rev_deepseek_filter( [
        [ 'title' => 'Only', 'url' => 'https://93.184.216.60/1', 'snippet' => 'S1', 'score' => 2.5 ],
    ] );
    $GLOBALS['CAPTURED_GETS'] = [];
    $bad = $E::build( $topic2, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
    rev_check( 'one usable external source is allowed (no hard floor) with a guidance warning', is_array( $bad ) && 1 === count( array_filter( (array) ( $bad['verified_sources'] ?? [] ), static function ( $s ) { return 'web_search' === ( $s['source_type'] ?? '' ); } ) ) && false !== stripos( wp_json_encode( $bad['warnings'] ?? [] ), 'Orchestrator decides' ) );
    unset( $GLOBALS['GET_RESPONSE_FILTER'] );

    // C3. Missing provider/key fails loudly and is not silently replaced by internal evidence.
    rev_reset_globals();
    $no_key = rev_providers();
    $no_key[1]['api_key'] = '';
    $GLOBALS['OPTIONS_STORE'] = [
        'presshub_ai_configured_providers' => $no_key,
        'presshub_ai_research_search_mode' => 'deepseek_search_api',
        'presshub_ai_research_search_provider' => 'deepseek-main',
        'presshub_ai_research_search_languages' => [ 'en' ],
        'presshub_ai_research_extra_search_languages' => 0,
        'presshub_ai_research_max_sources_per_website' => 6,
        'presshub_ai_research_min_source_languages' => 1,
        'presshub_ai_memory_bridge_enabled' => 0,
    ];
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $missing_provider = $E::build( $topic2, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
    rev_check( 'missing search key fails the evidence pack loudly without HTTP', is_wp_error( $missing_provider ) && 'missing_search_api_key' === $missing_provider->get_error_code() && empty( $GLOBALS['CAPTURED_REQUESTS'] ) );

    // C4. Memory enabled, cache empty, no wait: pack builds from local/web evidence and reports the missing keys.
    $GLOBALS['OPTIONS_STORE'] = [
        'presshub_ai_configured_providers' => rev_providers(),
        'presshub_ai_research_search_mode' => 'deepseek_search_api',
        'presshub_ai_research_search_provider' => 'deepseek-main',
        'presshub_ai_research_max_queries_per_topic' => '1',
        'presshub_ai_research_max_sources_per_topic' => '2',
        'presshub_ai_research_deepseek_fetch_top' => '2',
        'presshub_ai_research_search_languages' => [ 'en' ],
        'presshub_ai_research_extra_search_languages' => 0,
        'presshub_ai_research_max_sources_per_website' => 6,
        'presshub_ai_research_min_source_languages' => 1,
        'presshub_ai_memory_bridge_enabled' => 1,
        'presshub_ai_dossier_enabled' => 1,
    ];
    $GLOBALS['CAPTURE_FILTER'] = rev_deepseek_filter( [
        [ 'title' => 'MOne', 'url' => 'https://93.184.216.61/1', 'snippet' => 'S1', 'score' => 2.5 ],
        [ 'title' => 'MTwo', 'url' => 'https://93.184.216.61/2', 'snippet' => 'S2', 'score' => 2.2 ],
    ], 2 );
    $topic_mem = $topic2;
    $topic_mem['hindsight_queries'] = [ 'Ερώτημα μνήμης' ];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_memory_bridge_queue'] = [];
    $pack_mem = $E::build( $topic_mem, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
    rev_check( 'missing cached recall does not fail the pack; it records the missing key and queues the recall', is_array( $pack_mem ) && [ 'pages' ] === ( $pack_mem['memory']['missing'] ?? [] ) && 0 === (int) ( $pack_mem['memory']['count'] ?? -1 ) && isset( $GLOBALS['OPTIONS_STORE']['presshub_ai_memory_bridge_queue']['recall:research:2026-12-20:pages'] ) );
    $fetch::set_resolver( null );
}

// =========================================================================
// D. Evidence preview CLI.
// =========================================================================
if ( class_exists( 'PressHub_AI_Research_Evidence' ) ) {
    rev_reset_globals();
    $GLOBALS['OPTIONS_STORE'] = [
        'presshub_ai_configured_providers' => rev_providers(),
        'presshub_ai_research_search_mode' => 'deepseek_search_api',
        'presshub_ai_research_search_provider' => 'deepseek-main',
        'presshub_ai_research_max_queries_per_topic' => '1',
        'presshub_ai_research_max_sources_per_topic' => '2',
        'presshub_ai_research_deepseek_fetch_top' => '2',
        'presshub_ai_research_search_languages' => [ 'en' ],
        'presshub_ai_research_extra_search_languages' => 0,
        'presshub_ai_research_max_sources_per_website' => 6,
        'presshub_ai_research_min_source_languages' => 1,
        'presshub_ai_memory_bridge_enabled' => 0,
    ];
    $GLOBALS['CAPTURE_FILTER'] = rev_deepseek_filter( [
        [ 'title' => 'CLI Web One', 'url' => 'https://93.184.216.62/1', 'snippet' => 'S1', 'score' => 2.5 ],
        [ 'title' => 'CLI Web Two', 'url' => 'https://93.184.216.62/2', 'snippet' => 'S2', 'score' => 2.2 ],
    ], 2 );
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURED_GETS'] = [];
    PressHub_AI_Knowledge_Cuts::clear_pending();
    if ( ! defined( 'WP_CLI' ) ) {
        define( 'WP_CLI', true );
    }
    WP_CLI::$commands = [];
    WP_CLI::$logs = [];
    WP_CLI::$successes = [];
    WP_CLI::$errors = [];
    $E = 'PressHub_AI_Research_Evidence';
    $E::register_cli();
    rev_check( 'the console evidence command is registered as presshub research evidence', isset( WP_CLI::$commands['presshub research evidence'] ) && is_callable( WP_CLI::$commands['presshub research evidence'] ) );
    $E::cli_evidence( [ 'CLI query' ], [] );
    $out = implode( "\n", array_merge( WP_CLI::$logs, WP_CLI::$successes ) );
    rev_check( 'the console evidence command prints sources, verified count, memory and cuts without keys', false !== strpos( $out, 'deepseek_search_api' ) && false !== strpos( $out, 'CLI Web One' ) && false !== strpos( $out, 'https://93.184.216.62/1' ) && false !== strpos( $out, 'Verified sources' ) && false !== strpos( $out, 'Cuts' ) && false === strpos( $out, 'sk-dsTESTKEY' ) );
    rev_check( 'the console evidence command reports sources in the formatted pack', false !== strpos( $out, 'Web sources: 2' ) && false !== strpos( $out, 'Internal sources:' ) );
    WP_CLI::$errors = [];
    try {
        $E::cli_evidence( [], [] );
    } catch ( Throwable $t ) {
        // WP_CLI::error ends the command.
    }
    rev_check( 'the console evidence command requires a query', 1 === count( WP_CLI::$errors ) && false !== strpos( WP_CLI::$errors[0], 'query' ) );
    unset( $GLOBALS['CAPTURE_FILTER'] );
}

// ---------------------------------------------------------------------
// 6. #459: Approved citable source_type allowlist across evidence,
//    team code checks and single-writer path (dossier never in Πηγές).
// ---------------------------------------------------------------------
rev_check( 'is_citable_source_type allows only approved public types', $E::is_citable_source_type( 'web_search' ) && $E::is_citable_source_type( 'press_release' ) && $E::is_citable_source_type( 'document' ) && $E::is_citable_source_type( 'social_post' ) && $E::is_citable_source_type( 'trending' ) && $E::is_citable_source_type( 'archive' ) && ! $E::is_citable_source_type( 'dossier_story' ) && ! $E::is_citable_source_type( 'correction' ) && ! $E::is_citable_source_type( 'memory' ) && ! $E::is_citable_source_type( 'ledger' ) && ! $E::is_citable_source_type( '' ) );

$tampered_pack = [
    'topic' => [ 'topic_key' => 'budget', 'story_key' => 'proypologismos-2027', 'title' => 'Προϋπολογισμός', 'angle' => 'Μέτρα' ],
    'sources' => [
        [ 'ref' => 'web:1', 'kind' => 'web', 'source_type' => 'web_search', 'title' => 'Web 1', 'url' => 'https://93.184.216.40/w1', 'date' => '2026-12-20', 'content' => 'Περιεχόμενο πρώτης πηγής για τον προϋπολογισμό.' ],
        [ 'ref' => 'web:2', 'kind' => 'web', 'source_type' => 'web_search', 'title' => 'Web 2', 'url' => 'https://93.184.216.40/w2', 'date' => '2026-12-20', 'content' => 'Περιεχόμενο δεύτερης πηγής για τον προϋπολογισμό.' ],
        [ 'ref' => 'dossier:proypologismos-2027', 'kind' => 'internal', 'source_type' => 'dossier_story', 'title' => 'Internal Dossier', 'url' => 'https://93.184.216.40/dossier-leak', 'date' => '2026-12-20', 'content' => 'Εσωτερική σύνοψη φακέλου.' ],
    ],
    'verified_sources' => [
        [ 'ref' => 'web:1', 'kind' => 'web', 'source_type' => 'web_search', 'title' => 'Web 1', 'url' => 'https://93.184.216.40/w1', 'date' => '2026-12-20' ],
        [ 'ref' => 'web:2', 'kind' => 'web', 'source_type' => 'web_search', 'title' => 'Web 2', 'url' => 'https://93.184.216.40/w2', 'date' => '2026-12-20' ],
        [ 'ref' => 'dossier:proypologismos-2027', 'kind' => 'internal', 'source_type' => 'dossier_story', 'title' => 'Internal Dossier', 'url' => 'https://93.184.216.40/dossier-leak', 'date' => '2026-12-20' ],
        [ 'ref' => 'unknown:1', 'kind' => 'internal', 'source_type' => '', 'title' => 'Missing Type', 'url' => 'https://93.184.216.40/missing-type', 'date' => '2026-12-20' ],
        [ 'ref' => 'unknown:2', 'kind' => 'internal', 'source_type' => 'internal_mystery', 'title' => 'Unknown Type', 'url' => 'https://93.184.216.40/unknown-type', 'date' => '2026-12-20' ],
    ],
];
$work_req = PressHub_AI_Journalist_Research_Profile::work_request_from_evidence( '2026-12-20', [ 'slug' => 'budget', 'story_key' => 'proypologismos-2027', 'title' => 'Προϋπολογισμός' ], $tampered_pack );
$req_ver_ids = array_column( (array) ( $work_req['verified_sources'] ?? [] ), 'id' );
$req_int_by_id = [];
foreach ( (array) ( $work_req['evidence_pack']['sources'] ?? [] ) as $is ) {
    $req_int_by_id[ $is['id'] ?? '' ] = $is;
}
rev_check( 'work_request_from_evidence strips dossier_story and empty/unknown source_type from verified_sources', ! in_array( 'dossierproypologismos-2027', $req_ver_ids, true ) && ! in_array( 'unknown1', $req_ver_ids, true ) && ! in_array( 'unknown2', $req_ver_ids, true ) && isset( $req_int_by_id['dossierproypologismos-2027'] ) && '' === (string) ( $req_int_by_id['dossierproypologismos-2027']['url'] ?? '' ) );

// Even if a normalized request carries a dossier_story or missing/unknown source_type in verified_sources, team/single-writer checks reject it.
$direct_req = PressHub_AI_Journalist_Research_Profile::normalize( [
    'verified_sources' => [
        [ 'id' => 'web1', 'title' => 'Web 1', 'url' => 'https://93.184.216.40/w1', 'source_type' => 'web_search', 'type' => 'web', 'text' => 'Κείμενο 1' ],
        [ 'id' => 'web2', 'title' => 'Web 2', 'url' => 'https://93.184.216.40/w2', 'source_type' => 'web_search', 'type' => 'web', 'text' => 'Κείμενο 2' ],
        [ 'id' => 'dossier1', 'title' => 'Dossier', 'url' => 'https://93.184.216.40/dossier-leak', 'source_type' => 'dossier_story', 'type' => 'internal', 'text' => 'Φάκελος' ],
        [ 'id' => 'notype1', 'title' => 'NoType', 'url' => 'https://93.184.216.40/no-type', 'source_type' => '', 'type' => 'fetched_page', 'text' => 'Άγνωστο' ],
        [ 'id' => 'unk1', 'title' => 'Unknown', 'url' => 'https://93.184.216.40/unknown', 'source_type' => 'custom_internal', 'type' => 'fetched_page', 'text' => 'Άγνωστο' ],
    ],
] );
$draft_citing_dossier = [
    'headline'   => 'Τίτλος',
    'summary'    => 'Σύνοψη',
    'body'       => '<h2>Α</h2><p>Κείμενο</p><h2>Β</h2><p>Κείμενο</p>',
    'source_ids' => [ 'web1', 'web2', 'dossier1' ],
];
list( $piges_chk, $piges_html ) = PressHub_AI_Journalist_Research_Profile::build_piges( $draft_citing_dossier, $direct_req );
rev_check( 'build_piges rejects citing a dossier_story even if present with a URL', empty( $piges_chk['passed'] ) && '' === $piges_html );

$draft_citing_missing_type = $draft_citing_dossier;
$draft_citing_missing_type['source_ids'] = [ 'web1', 'web2', 'notype1' ];
list( $piges_notype_chk ) = PressHub_AI_Journalist_Research_Profile::build_piges( $draft_citing_missing_type, $direct_req );
rev_check( 'build_piges fails closed on missing source_type', empty( $piges_notype_chk['passed'] ) );

$draft_citing_unknown_type = $draft_citing_dossier;
$draft_citing_unknown_type['source_ids'] = [ 'web1', 'web2', 'unk1' ];
list( $piges_unk_chk ) = PressHub_AI_Journalist_Research_Profile::build_piges( $draft_citing_unknown_type, $direct_req );
rev_check( 'build_piges fails closed on unknown source_type', empty( $piges_unk_chk['passed'] ) );

$draft_linking_dossier = [
    'headline'   => 'Τίτλος',
    'summary'    => 'Σύνοψη',
    'body'       => '<h2>Α</h2><p>Δείτε <a href="https://93.184.216.40/dossier-leak">εδώ</a>.</p><h2>Β</h2><p>Κείμενο</p>',
    'source_ids' => [ 'web1', 'web2' ],
];
$link_chk = PressHub_AI_Journalist_Research_Profile::check_links( $draft_linking_dossier, $direct_req );
rev_check( 'check_links rejects linking to a dossier_story URL', empty( $link_chk['passed'] ) );

$draft_linking_missing = $draft_linking_dossier;
$draft_linking_missing['body'] = '<h2>Α</h2><p>Δείτε <a href="https://93.184.216.40/no-type">εδώ</a>.</p><h2>Β</h2><p>Κείμενο</p>';
$link_notype_chk = PressHub_AI_Journalist_Research_Profile::check_links( $draft_linking_missing, $direct_req );
rev_check( 'check_links fails closed on missing source_type', empty( $link_notype_chk['passed'] ) );

// ---------------------------------------------------------------------
// 7. #462 (#455 slice 3): multilingual queries, balanced sources, website cap,
//    min source languages, empty-language warning and per-language citations.
// ---------------------------------------------------------------------
$fetch = 'PressHub_AI_Research_Web_Fetch';
$fetch::set_resolver( static function ( $host ) {
    $allowed = [ 'www.gr-site.test', 'gr-site.test', 'other.gr.test', 'en-site.test', 'tr-site.test', 'ar-site.test' ];
    return in_array( $host, $allowed, true ) ? [ '93.184.216.34' ] : [];
} );
$ev462_options = static function ( array $extra = [] ): array {
    return array_merge( [
        'presshub_ai_configured_providers' => rev_providers(),
        'presshub_ai_research_search_mode' => 'deepseek_search_api',
        'presshub_ai_research_search_provider' => 'deepseek-main',
        'presshub_ai_research_max_queries_per_topic' => '3',
        'presshub_ai_research_max_sources_per_topic' => '4',
        'presshub_ai_research_deepseek_fetch_top' => '0',
        'presshub_ai_research_search_languages' => [ 'el', 'en', 'tr' ],
        'presshub_ai_research_extra_search_languages' => 1,
        'presshub_ai_research_max_sources_per_website' => 2,
        'presshub_ai_research_min_source_languages' => 2,
        'presshub_ai_memory_bridge_enabled' => 0,
        'presshub_ai_dossier_enabled' => 0,
    ], $extra );
};
$ev462_search = static function ( array $by_query ): callable {
    return static function ( $existing, $req ) use ( $by_query ) {
        [ $url, $args ] = $req;
        $body = json_decode( (string) ( $args['body'] ?? '' ), true );
        if ( 'https://api.deepseek.com/v1/tools/search' === $url ) {
            $q = (string) ( $body['query'] ?? '' );
            return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'results' => $by_query[ $q ] ?? [] ] ) ];
        }
        return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected' ];
    };
};
$ev462_get = static function (): callable {
    return static function ( $url, $args ) {
        $html = false !== strpos( (string) $url, 'en-site.test' )
            ? '<html><body><p>The government announced new measures for the citizens and the local community.</p></body></html>'
            : ( false !== strpos( (string) $url, 'tr-site.test' )
                ? '<html><body><p>Hükümet yeni önlemleri ve düzenlemeleri açıkladı.</p></body></html>'
                : ( false !== strpos( (string) $url, 'ar-site.test' )
                    ? '<html><body><p>أعلنت الحكومة عن إجراءات جديدة للمواطنين.</p></body></html>'
                    : '<html><body><p>Η ελληνική κυβέρνηση ανακοίνωσε νέα μέτρα για τους πολίτες.</p></body></html>' ) );
        return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'Content-Type' => 'text/html' ], 'body' => $html ];
    };
};
$ev462_topic = static function ( array $queries ): array {
    return [
        'slug' => 'budget-462', 'story_key' => 'budget', 'title' => 'Προϋπολογισμός 2027',
        'angle' => 'Τι αλλάζει για τα νοικοκυριά', 'story_summary' => 'Νέες ρυθμίσεις για τα νοικοκυριά.',
        'key_names' => [ 'el' => [ 'Κύπρος' ], 'en' => [ 'Cyprus' ], 'tr' => [ 'Kıbrıs' ] ],
        'key_questions' => [ 'Τι αλλάζει;' ], 'web_queries' => $queries,
        'hindsight_queries' => [], 'matched_dossier_keys' => [], 'matched_entities' => [], 'whats_new' => '',
    ];
};
$ev462_default_queries = [
    [ 'query' => 'ελληνική έρευνα', 'language' => 'el', 'reason' => '' ],
    [ 'query' => 'english research', 'language' => 'en', 'reason' => '' ],
    [ 'query' => 'türkçe araştırma', 'language' => 'tr', 'reason' => '' ],
];

// 7a. Turns by language, website cap (www and bare host count as one), empty language warning, safety drop.
rev_reset_tables();
rev_reset_globals();
$GLOBALS['OPTIONS_STORE'] = $ev462_options();
$GLOBALS['CAPTURE_FILTER'] = $ev462_search( [
    'ελληνική έρευνα' => [
        [ 'title' => 'Unsafe', 'url' => 'http://127.0.0.1/unsafe', 'snippet' => 'Unsafe', 'score' => 9.0 ],
        [ 'title' => 'Ελληνική είδηση Α', 'url' => 'https://www.gr-site.test/a', 'snippet' => 'Ελληνικό κείμενο', 'score' => 3.0 ],
        [ 'title' => 'Ελληνική είδηση Β', 'url' => 'https://gr-site.test/b', 'snippet' => 'Ελληνικό κείμενο', 'score' => 2.9 ],
        [ 'title' => 'Ελληνική είδηση Γ', 'url' => 'https://www.gr-site.test/c', 'snippet' => 'Ελληνικό κείμενο', 'score' => 2.8 ],
        [ 'title' => 'Ελληνική είδηση Δ', 'url' => 'https://other.gr.test/d', 'snippet' => 'Ελληνικό κείμενο', 'score' => 2.7 ],
    ],
    'english research' => [
        [ 'title' => 'English news E', 'url' => 'https://en-site.test/e', 'snippet' => 'English text', 'score' => 2.6 ],
    ],
    'türkçe araştırma' => [],
] );
$GLOBALS['GET_RESPONSE_FILTER'] = $ev462_get();
$pack462 = $E::build( $ev462_topic( $ev462_default_queries ), [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
rev_check( 'multilingual evidence build succeeds with sources in two languages', is_array( $pack462 ) );
if ( is_array( $pack462 ) ) {
    $web462 = [];
    foreach ( (array) $pack462['sources'] as $s ) {
        if ( 'web' === ( $s['kind'] ?? '' ) ) { $web462[ $s['ref'] ] = $s; }
    }
    $web_urls = array_column( array_values( $web462 ), 'url' );
    rev_check( 'all safe web sources are kept above the guidance source cap', 5 === count( $web462 ) && count( array_intersect( [ 'https://www.gr-site.test/a', 'https://gr-site.test/b', 'https://www.gr-site.test/c', 'https://other.gr.test/d', 'https://en-site.test/e' ], $web_urls ) ) === 5 );
    rev_check( 'sources over the per-website guidance cap are not dropped', in_array( 'https://www.gr-site.test/c', $web_urls, true ) && ! in_array( 'website_cap', array_column( (array) ( $pack462['search']['dropped'] ?? [] ), 'reason' ), true ) );
    rev_check( 'www host and bare host still share one website key and all three are kept', 3 === count( array_filter( $web_urls, static function ( $u ) { return false !== strpos( (string) $u, 'gr-site.test' ); } ) ) && PressHub_AI_Web_Search::site_key( 'https://www.gr-site.test/a' ) === PressHub_AI_Web_Search::site_key( 'https://gr-site.test/b' ) );
    rev_check( 'web sources carry their language', in_array( 'el', array_column( array_values( $web462 ), 'language' ), true ) && in_array( 'en', array_column( array_values( $web462 ), 'language' ), true ) );
    $warn_langs = array_column( (array) ( $pack462['search']['warnings'] ?? [] ), 'language' );
    rev_check( 'an empty required language gives a visible warning', in_array( 'tr', $warn_langs, true ) );
    rev_check( 'unsafe URL is dropped and never takes a slot', ! in_array( 'http://127.0.0.1/unsafe', $web_urls, true ) && in_array( 'unsafe_url', array_column( (array) ( $pack462['search']['dropped'] ?? [] ), 'reason' ), true ) );
    rev_check( 'search metadata records the query languages', [ 'el', 'en', 'tr' ] === array_column( (array) ( $pack462['search']['queries'] ?? [] ), 'language' ) );
    $ver_langs = array_column( (array) $pack462['verified_sources'], 'language' );
    rev_check( 'verified sources keep language for the writer', in_array( 'el', $ver_langs, true ) && in_array( 'en', $ver_langs, true ) );
}

// 7b. Extra language query reason is recorded and the source can be selected.
rev_reset_tables();
rev_reset_globals();
$GLOBALS['OPTIONS_STORE'] = $ev462_options( [ 'presshub_ai_research_max_queries_per_topic' => '4', 'presshub_ai_research_max_sources_per_topic' => '6', 'presshub_ai_research_min_source_languages' => 2 ] );
$GLOBALS['CAPTURE_FILTER'] = $ev462_search( [
    'ελληνική έρευνα' => [ [ 'title' => 'Ελληνική Α', 'url' => 'https://gr-site.test/a', 'snippet' => 'Ελληνικά', 'score' => 3.0 ], [ 'title' => 'Ελληνική Β', 'url' => 'https://other.gr.test/b', 'snippet' => 'Ελληνικά', 'score' => 2.8 ] ],
    'english research' => [ [ 'title' => 'English A', 'url' => 'https://en-site.test/a', 'snippet' => 'English', 'score' => 2.9 ], [ 'title' => 'English B', 'url' => 'https://en-site.test/b', 'snippet' => 'English', 'score' => 2.7 ] ],
    'türkçe araştırma' => [],
    'Λευκωσία δρόμοι أخبار' => [ [ 'title' => 'خبر عربي', 'url' => 'https://ar-site.test/a', 'snippet' => 'خبر', 'score' => 2.6 ], [ 'title' => 'خبر ثان', 'url' => 'https://ar-site.test/b', 'snippet' => 'خبر', 'score' => 2.5 ] ],
] );
$GLOBALS['GET_RESPONSE_FILTER'] = $ev462_get();
$queries462 = $ev462_default_queries;
$queries462[] = [ 'query' => 'Λευκωσία δρόμοι أخبار', 'language' => 'ar', 'reason' => 'Η ιστορία αφορά τη Μέση Ανατολή' ];
$pack462b = $E::build( $ev462_topic( $queries462 ), [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
rev_check( 'extra-language query and its reason are recorded in the evidence metadata', is_array( $pack462b ) && false !== strpos( wp_json_encode( $pack462b['search']['queries'] ?? [], JSON_UNESCAPED_UNICODE ), 'Μέση Ανατολή' ) && in_array( 'ar', array_column( (array) ( $pack462b['search']['queries'] ?? [] ), 'language' ), true ) );
if ( is_array( $pack462b ) ) {
    rev_check( 'a spare extra-language source can be selected in turns', in_array( 'ar', array_column( array_values( array_filter( (array) $pack462b['sources'], static function ( $s ) { return 'web' === ( $s['kind'] ?? '' ); } ) ), 'language' ), true ) );
}

// 7c. Fewer languages than the minimum fails the topic with a visible reason.
rev_reset_tables();
rev_reset_globals();
$GLOBALS['OPTIONS_STORE'] = $ev462_options( [ 'presshub_ai_research_max_sources_per_topic' => '6' ] );
$GLOBALS['CAPTURE_FILTER'] = $ev462_search( [
    'ελληνική έρευνα' => [ [ 'title' => 'Ελληνική Α', 'url' => 'https://gr-site.test/a', 'snippet' => 'Ελληνικά', 'score' => 3.0 ], [ 'title' => 'Ελληνική Β', 'url' => 'https://other.gr.test/b', 'snippet' => 'Ελληνικά', 'score' => 2.8 ] ],
    'english research' => [],
    'türkçe araştırma' => [],
] );
$GLOBALS['GET_RESPONSE_FILTER'] = $ev462_get();
$fail462 = $E::build( $ev462_topic( $ev462_default_queries ), [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
rev_check( 'fewer source languages than the guidance target continues with a visible note', is_array( $fail462 ) && false !== stripos( wp_json_encode( $fail462['search']['warnings'] ?? [] ), 'language mix' ) );

// 7d. #527: the writer is asked to cite each language it was given, but a
// missing citation language is a warning now, not a stop; Πηγές is still built.
$req_lang = PressHub_AI_Journalist_Research_Profile::normalize( [
    'verified_sources' => [
        [ 'id' => 'el1', 'title' => 'Ελληνική 1', 'url' => 'https://news.example/a', 'source_type' => 'web_search', 'type' => 'web', 'language' => 'el', 'text' => 'Ελληνικό κείμενο.' ],
        [ 'id' => 'en1', 'title' => 'English 1', 'url' => 'https://news.example/c', 'source_type' => 'web_search', 'type' => 'web', 'language' => 'en', 'text' => 'English text.' ],
        [ 'id' => 'tr1', 'title' => 'Türkçe 1', 'url' => 'https://news.example/d', 'source_type' => 'web_search', 'type' => 'web', 'language' => 'tr', 'text' => 'Türkçe metin.' ],
    ],
] );
$draft_en_tr = [
    'headline' => 'Τίτλος', 'summary' => 'Σύνοψη',
    'body' => '<h2>English</h2><p><a href="https://news.example/c">3</a></p><h2>Türkçe</h2><p><a href="https://news.example/d">4</a></p>',
    'source_ids' => [ 'en1', 'tr1' ],
];
list( $piges_lang_chk, $piges_lang_html ) = PressHub_AI_Journalist_Research_Profile::build_piges( $draft_en_tr, $req_lang );
$lang_warnings = implode( ' ', (array) ( $piges_lang_chk['warnings'] ?? [] ) );
rev_check( 'writer draft citing only English and Turkish passes the sources check with a warning naming el', ! empty( $piges_lang_chk['passed'] ) && false !== strpos( $piges_lang_html, 'https://news.example/c' ) && false !== strpos( $piges_lang_html, 'https://news.example/d' ) && false === strpos( $piges_lang_html, 'https://news.example/a' ) && false !== strpos( $lang_warnings, 'missing el' ) && false === strpos( $lang_warnings, 'missing en' ) && false === strpos( $lang_warnings, 'missing tr' ) );
$draft_all_langs = $draft_en_tr;
$draft_all_langs['body'] = '<h2>Ελληνικά</h2><p><a href="https://news.example/a">1</a></p><h2>English</h2><p><a href="https://news.example/c">3</a></p><h2>Türkçe</h2><p><a href="https://news.example/d">4</a></p>';
$draft_all_langs['source_ids'] = [ 'el1', 'en1', 'tr1' ];
list( $piges_all_langs_chk ) = PressHub_AI_Journalist_Research_Profile::build_piges( $draft_all_langs, $req_lang );
rev_check( 'writer draft citing every given language passes with no warning', ! empty( $piges_all_langs_chk['passed'] ) && empty( $piges_all_langs_chk['warnings'] ) );
$fetch::set_resolver( null );

// ---------------------------------------------------------------------
// 8. #463 (#455 slice 4): memory, social and own articles citable.
// ---------------------------------------------------------------------
$ev463_options = static function ( array $extra = [] ): array {
    return array_merge( [
        'presshub_ai_configured_providers' => rev_providers(),
        'presshub_ai_research_search_mode' => 'deepseek_search_api',
        'presshub_ai_research_search_provider' => 'deepseek-main',
        'presshub_ai_research_max_queries_per_topic' => '1',
        'presshub_ai_research_max_sources_per_topic' => '2',
        'presshub_ai_research_deepseek_fetch_top' => '2',
        'presshub_ai_research_search_languages' => [ 'el' ],
        'presshub_ai_research_extra_search_languages' => 0,
        'presshub_ai_research_max_sources_per_website' => 6,
        'presshub_ai_research_min_source_languages' => 1,
        'presshub_ai_memory_bridge_enabled' => 0,
        'presshub_ai_dossier_enabled' => 0,
    ], $extra );
};
$ev463_web = [
    [ 'title' => 'Web One', 'url' => 'https://93.184.216.44/a', 'snippet' => 'S1', 'score' => 2.5 ],
    [ 'title' => 'Web Two', 'url' => 'https://93.184.216.44/b', 'snippet' => 'S2', 'score' => 2.2 ],
];
$ev463_topic = static function ( array $over = [] ): array {
    return array_merge( [
        'slug' => 'budget-463', 'story_key' => 'budget', 'title' => 'Προϋπολογισμός 2027',
        'angle' => 'Τι αλλάζει για τα νοικοκυριά', 'story_summary' => 'Νέες ρυθμίσεις για τα νοικοκυριά.',
        'key_names' => [ 'el' => [ 'Προϋπολογισμός' ], 'en' => [ 'UN', 'Cyprus' ], 'tr' => [ 'BM', 'Kıbrıs' ] ],
        'key_questions' => [ 'Τι αλλάζει;' ],
        'web_queries' => [ [ 'query' => 'Προϋπολογισμός 2027', 'language' => 'el', 'reason' => '' ] ],
        'hindsight_queries' => [], 'matched_dossier_keys' => [], 'matched_entities' => [], 'whats_new' => '',
    ], $over );
};
$fetch::set_resolver( static function ( $host ) {
    return in_array( $host, [ 'example.test', 'www.gr-site.test', 'gr-site.test', 'other.gr.test', 'en-site.test', 'tr-site.test', 'ar-site.test' ], true ) ? [ '93.184.216.34' ] : [];
} );

// 8a. Own articles found by relevance (el/en/tr key names), not newest-first;
//     current article excluded; citable as PressHub, <date>.
rev_reset_tables();
rev_reset_globals();
$GLOBALS['OPTIONS_STORE'] = $ev463_options();
$GLOBALS['CAPTURE_FILTER'] = rev_deepseek_filter( $ev463_web, 2 );
$GLOBALS['GET_POSTS_RESULT'] = [
    (object) [ 'ID' => 903, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'UN Cyprus current article', 'post_content' => 'Current article text', 'post_date' => '2026-12-20 09:00:00' ],
    (object) [ 'ID' => 902, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Cyprus tourism news', 'post_content' => 'Tourism updates', 'post_date' => '2026-12-19 09:00:00' ],
    (object) [ 'ID' => 901, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'UN Cyprus talks', 'post_content' => 'The UN Cyprus talks continued with a quote: «Η συμφωνία ψηφίστηκε».', 'post_date' => '2024-01-10 09:00:00' ],
    (object) [ 'ID' => 904, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'BM Kıbrıs görüşmeleri', 'post_content' => 'Türkçe içerik', 'post_date' => '2023-05-01 09:00:00' ],
];
$pack463a = $E::build( $ev463_topic(), [ 'date' => '2026-12-20', 'wait_seconds' => 0, 'exclude_post_id' => 903 ] );
rev_check( 'own articles: relevance build succeeds', is_array( $pack463a ) );
if ( is_array( $pack463a ) ) {
    $archive463 = [];
    foreach ( (array) $pack463a['sources'] as $s ) {
        if ( 'archive' === ( $s['source_type'] ?? '' ) ) { $archive463[] = $s; }
    }
    $archive_ids = array_column( $archive463, 'ref' );
    rev_check( 'own articles: ranked by relevance across el/en/tr key names, not newest-first', [ 'archive:901', 'archive:904', 'archive:902' ] === $archive_ids );
    rev_check( 'own articles: article being written is excluded and recorded', ! in_array( 'archive:903', $archive_ids, true ) && 1 === (int) ( $pack463a['source_stats']['archive']['reasons']['current_article'] ?? 0 ) );
    $ver463 = [];
    foreach ( (array) $pack463a['verified_sources'] as $v ) { $ver463[ $v['ref'] ?? '' ] = $v; }
    rev_check( 'own articles: citable as PressHub, <date>', isset( $ver463['archive:901'] ) && 'archive' === ( $ver463['archive:901']['source_type'] ?? '' ) && 'PressHub' === ( $ver463['archive:901']['publisher'] ?? '' ) && '2024-01-10' === ( $ver463['archive:901']['date'] ?? '' ) );
    $stats463 = (array) ( $pack463a['source_stats'] ?? [] );
    rev_check( 'per-kind kept and dropped stats are recorded in the pack', 2 === (int) ( $stats463['web']['kept'] ?? 0 ) && 3 === (int) ( $stats463['archive']['kept'] ?? 0 ) && isset( $stats463['archive']['reasons']['current_article'] ) );
}

// 8b. Public social posts matched in all three languages, with public link;
//     citable as "@account (platform), <date>"; text cleaned; no-link dropped.
rev_reset_tables();
rev_reset_globals();
$GLOBALS['OPTIONS_STORE'] = $ev463_options( [ 'presshub_ai_social_monitor_posts' => [] ] );
$GLOBALS['CAPTURE_FILTER'] = rev_deepseek_filter( $ev463_web, 2 );
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_monitor_posts'] = [
    's_tr'   => [ 'id' => 's_tr', 'platform' => 'x', 'handle' => 'bakan', 'url' => 'https://93.184.216.51/tr', 'text' => '<p>BM Kıbrıs <b>görüşmeleri</b> başladı</p>', 'created_ts' => strtotime( '2026-12-20 10:00:00 UTC' ) ],
    's_none' => [ 'id' => 's_none', 'platform' => 'x', 'handle' => 'nouser', 'url' => '', 'text' => 'BM Kıbrıs görüşmeleri', 'created_ts' => strtotime( '2026-12-19 10:00:00 UTC' ) ],
    's_off'  => [ 'id' => 's_off', 'platform' => 'x', 'handle' => 'other', 'url' => 'https://93.184.216.51/other', 'text' => 'Άσχετη ανάρτηση', 'created_ts' => strtotime( '2026-12-20 11:00:00 UTC' ) ],
];
$GLOBALS['GET_POSTS_RESULT'] = [];
$pack463b = $E::build( $ev463_topic(), [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
rev_check( 'social: build succeeds with a matching public post', is_array( $pack463b ) );
if ( is_array( $pack463b ) ) {
    $social463 = [];
    foreach ( (array) $pack463b['sources'] as $s ) { if ( 'social_post' === ( $s['source_type'] ?? '' ) ) { $social463[] = $s; } }
    rev_check( 'social: matched in English/Turkish key names and text is cleaned', 1 === count( $social463 ) && '@bakan (x)' === ( $social463[0]['title'] ?? '' ) && false === strpos( (string) ( $social463[0]['content'] ?? '' ), '<' ) && false !== strpos( (string) ( $social463[0]['content'] ?? '' ), 'görüşmeleri' ) );
    $sver = [];
    foreach ( (array) $pack463b['verified_sources'] as $v ) { $sver[ $v['ref'] ?? '' ] = $v; }
rev_check( 'social: public post is citable with its date', isset( $sver['social:s_tr'] ) && 'social_post' === ( $sver['social:s_tr']['source_type'] ?? '' ) && '' !== (string) ( $sver['social:s_tr']['url'] ?? '' ) && '2026-12-20' === ( $sver['social:s_tr']['date'] ?? '' ) );
    $stats_social = (array) ( $pack463b['source_stats']['social'] ?? [] );
    rev_check( 'social: no public link and off-topic posts dropped with reasons', 1 === (int) ( $stats_social['kept'] ?? 0 ) && 2 === (int) ( $stats_social['dropped'] ?? 0 ) && 1 === (int) ( $stats_social['reasons']['no_public_link'] ?? 0 ) && 1 === (int) ( $stats_social['reasons']['not_relevant'] ?? 0 ) );
}

// 8c. Memory is citable only through a still-published PressHub article in our
//     own database; the article is cited/quoted, never the memory text or URL.
rev_reset_tables();
rev_reset_globals();
$GLOBALS['OPTIONS_STORE'] = $ev463_options( [
    'presshub_ai_memory_bridge_enabled' => 1,
    'presshub_ai_dossier_enabled' => 1,
    'presshub_ai_memory_recall_research_2026-12-20' => [
        'research:2026-12-20:budget' => [
            'at' => 100,
            'memories' => [
                [ 'id' => 'm_linked', 'text' => 'Παλαιότερη μνήμη για τον προϋπολογισμό', 'date' => '2026-12-19', 'document_id' => 'research:2026-12-19:budget', 'post_id' => 910 ],
                [ 'id' => 'm_free', 'text' => 'Ελεύθερη μνήμη χωρίς άρθρο', 'date' => '2026-12-18' ],
                [ 'id' => 'm_draft', 'text' => 'Μνήμη για πρόχειρο άρθρο', 'date' => '2026-12-17', 'document_id' => 'research:2026-12-17:old', 'post_id' => 911 ],
            ],
        ],
    ],
] );
$GLOBALS['POSTS_STORE'] = [
    910 => [ 'ID' => 910, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Προϋπολογισμός 2027 περσινή ανάλυση', 'post_content' => 'Αναλυτικό κείμενο. «Η συμφωνία ψηφίστηκε» είπε ο υπουργός.', 'post_date' => '2026-12-19 09:00:00', 'post_password' => '' ],
    911 => [ 'ID' => 911, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Πρόχειρο άρθρο', 'post_content' => 'Πρόχειρο κείμενο.', 'post_date' => '2026-12-17 09:00:00', 'post_password' => '' ],
];
$GLOBALS['POST_META_STORE'] = [
    910 => [ '_presshub_research_article_date' => '2026-12-19', '_presshub_research_article_topic_key' => 'budget', '_presshub_research_article_story_key' => 'budget' ],
    911 => [ '_presshub_research_article_date' => '2026-12-17', '_presshub_research_article_topic_key' => 'old', '_presshub_research_article_story_key' => 'old' ],
];
$GLOBALS['GET_POSTS_RESULT'] = [];
$GLOBALS['CAPTURE_FILTER'] = rev_deepseek_filter( $ev463_web, 2 );
$topic463c = $ev463_topic( [ 'slug' => 'budget', 'hindsight_queries' => [ 'Προϋπολογισμός 2027 παλαιότερα' ] ] );
$pack463c = $E::build( $topic463c, [ 'date' => '2026-12-20', 'wait_seconds' => 0 ] );
rev_check( 'memory: build succeeds with cached memories', is_array( $pack463c ) );
if ( is_array( $pack463c ) ) {
    $mem_sources = [];
    $archive_sources = [];
    foreach ( (array) $pack463c['sources'] as $s ) {
        if ( 'memory' === ( $s['source_type'] ?? '' ) ) { $mem_sources[] = $s; }
        if ( 'archive' === ( $s['source_type'] ?? '' ) ) { $archive_sources[ (int) ( $s['ref'] ?? 0 ) ] = $s; }
    }
    rev_check( 'memory: untied memory and draft-linked memory stay internal, never citable', 3 === count( $mem_sources ) && array_reduce( $mem_sources, static function ( $ok, $s ) { return $ok && false === ( $s['citable'] ?? true ); }, true ) );
    $march = null;
    foreach ( $archive_sources as $s ) { if ( 'archive:910' === ( $s['ref'] ?? '' ) ) { $march = $s; } }
    rev_check( 'memory: linked published article is cited and quoted, not the memory text', is_array( $march ) && 'PressHub' === ( $march['publisher'] ?? '' ) && false !== strpos( (string) ( $march['content'] ?? '' ), 'Η συμφωνία ψηφίστηκε' ) && false === strpos( (string) ( $march['content'] ?? '' ), 'Παλαιότερη μνήμη' ) );
    $mver = [];
    foreach ( (array) $pack463c['verified_sources'] as $v ) { $mver[ $v['ref'] ?? '' ] = $v; }
    rev_check( 'memory: only the linked article enters verified sources, never memory or the draft', isset( $mver['archive:910'] ) && ! isset( $mver['archive:911'] ) && ! in_array( 'memory', array_column( (array) $pack463c['verified_sources'], 'source_type' ), true ) );
    $stats_mem = (array) ( $pack463c['source_stats']['memory'] ?? [] );
    rev_check( 'memory: keep/drop reasons record linked and unlinked memory', 3 === (int) ( $stats_mem['kept'] ?? 0 ) && 1 === (int) ( $stats_mem['notes']['citable_via_article'] ?? 0 ) && 1 === (int) ( $stats_mem['notes']['linked_article_not_published'] ?? 0 ) && 1 === (int) ( $stats_mem['notes']['not_linked'] ?? 0 ) );
}

// 8d. Writer: at least two outside web sources required; archive/social do not count;
//     Πηγές labels PressHub articles and public social posts as required.
$req463 = PressHub_AI_Journalist_Research_Profile::normalize( [
    'verified_sources' => [
        [ 'id' => 'web1', 'title' => 'Web 1', 'url' => 'https://news.example/w1', 'source_type' => 'web_search', 'type' => 'web', 'language' => 'el', 'text' => 'Κείμενο 1' ],
        [ 'id' => 'web2', 'title' => 'Web 2', 'url' => 'https://news.example/w2', 'source_type' => 'web_search', 'type' => 'web', 'language' => 'en', 'text' => 'English 2' ],
        [ 'id' => 'arch1', 'title' => 'Περσινή ανάλυση', 'url' => 'https://news.example/arch1', 'source_type' => 'archive', 'type' => 'internal', 'language' => '', 'text' => 'Παλαιότερο κείμενο' ],
        [ 'id' => 'soc1', 'title' => '@account (x)', 'url' => 'https://x.example/post/1', 'source_type' => 'social_post', 'type' => 'internal', 'language' => '', 'text' => 'Post text' ],
    ],
] );
$draft463 = [
    'headline' => 'Τίτλος', 'summary' => 'Σύνοψη',
    'body' => '<h2>Α</h2><p><a href="https://news.example/w1">1</a> <a href="https://news.example/w2">2</a></p><h2>Β</h2><p><a href="https://news.example/arch1">3</a> <a href="https://x.example/post/1">4</a></p>',
    'source_ids' => [ 'web1', 'web2', 'arch1', 'soc1' ],
];
list( $piges463_chk, $piges463_html ) = PressHub_AI_Journalist_Research_Profile::build_piges( $draft463, $req463 );
rev_check( 'writer: two outside web sources are required and Πηγές labels PressHub and @account (platform)', ! empty( $piges463_chk['passed'] ) && false !== strpos( $piges463_html, 'PressHub' ) && false !== strpos( $piges463_html, '@account (x)' ) && false === strpos( $piges463_html, 'social_post' ) );
$draft463_bad = $draft463;
$draft463_bad['body'] = '<h2>Α</h2><p><a href="https://news.example/w1">1</a></p><h2>Β</h2><p><a href="https://news.example/arch1">3</a> <a href="https://x.example/post/1">4</a></p>';
$draft463_bad['source_ids'] = [ 'web1', 'arch1', 'soc1' ];
list( $piges463_bad_chk ) = PressHub_AI_Journalist_Research_Profile::build_piges( $draft463_bad, $req463 );
rev_check( 'writer: own articles and social posts are supplementary and one outside source is allowed without a hard floor', ! empty( $piges463_bad_chk['passed'] ) );

$fetch::set_resolver( null );

if ( $failures ) {
    echo "FAIL\n";
    foreach ( $failures as $f ) {
        echo "  - {$f}\n";
    }
    exit( 1 );
}
echo "ResearchEvidenceTest: OK\n";

/** Reset globals used by the evidence fixtures. */
function rev_reset_globals(): void {
    foreach ( [ 'presshub_ai_document_portal_docs', 'presshub_ai_document_portal_body_doc1', 'presshub_ai_social_monitor_posts', 'presshub_ai_social_trending_candidates', 'presshub_ai_social_trending_briefing_pool', 'presshub_ai_corrections', 'presshub_ai_research_articles_recent', 'presshub_ai_memory_bridge_queue' ] as $o ) {
        unset( $GLOBALS['OPTIONS_STORE'][ $o ] );
    }
    foreach ( array_keys( $GLOBALS['OPTIONS_STORE'] ?? [] ) as $o ) {
        if ( 0 === strpos( (string) $o, 'presshub_ai_dossier_day_' ) || 0 === strpos( (string) $o, 'presshub_ai_memory_recall' ) ) {
            unset( $GLOBALS['OPTIONS_STORE'][ $o ] );
        }
    }
    $GLOBALS['GET_POSTS_RESULT'] = [];
    $GLOBALS['CAPTURE_FILTER'] = null;
    $GLOBALS['GET_RESPONSE_FILTER'] = null;
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURED_GETS'] = [];
    PressHub_AI_Knowledge_Cuts::clear_pending();
    PressHub_AI_Knowledge_Cuts::clear_last_material();
}
