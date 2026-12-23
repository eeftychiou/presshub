<?php
/**
 * #428 slice 4 (#442): questions to editors during drafting.
 * Acceptance tests written before the implementation (red first).
 */

if ( ! function_exists( 'wp_safe_redirect' ) ) {
    function wp_safe_redirect( $location, $status = 302 ) {
        throw new RuntimeException( 'wp_safe_redirect: ' . (string) $location );
    }
}
if ( ! function_exists( 'wp_set_post_tags' ) ) {
    function wp_set_post_tags( $post_id, $tags = '', $append = false ) {
        $GLOBALS['RQ_SET_TAGS'][ $post_id ] = (array) $tags;
        return [];
    }
}
if ( ! function_exists( 'delete_post_meta' ) ) {
    function delete_post_meta( $post_id, $key, $value = '' ) {
        unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] );
        return true;
    }
}
require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
require_once __DIR__ . '/settings-sections-helper.php';

$failures = 0;
$checks   = 0;
function rq_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

rq_check( 'questions class exists', class_exists( 'PressHub_AI_Journalist_Questions' ) );
rq_check( 'pipeline resume method exists', method_exists( 'PressHub_AI_Journalist_Pipeline', 'resume' ) );
if ( ! class_exists( 'PressHub_AI_Journalist_Questions' ) || ! method_exists( 'PressHub_AI_Journalist_Pipeline', 'resume' ) ) {
    echo "ResearchQuestionsTest: {$checks} checks, {$failures} failed (questions class/resume missing).\n";
    exit( 1 );
}

$Q  = 'PressHub_AI_Journalist_Questions';
$RA = 'PressHub_AI_Research_Articles';
$P  = 'PressHub_AI_Journalist_Pipeline';
$R  = 'PressHub_AI_Journalist_Research_Profile';
$S  = 'PressHub_AI_Settings_Storage';
$RA::register_hooks();
$Q::register_hooks();

$providers = [ [ 'id' => 'openai-main', 'type' => 'openai', 'name' => 'OpenAI', 'enabled' => true, 'api_key' => 'sk-test', 'base_url' => 'https://api.openai.com/v1', 'default_model' => 'gpt-4o', 'available_models' => [ 'gpt-4o' ] ] ];
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Prompt_Versions::create_tables();
PressHub_AI_Token_Logger::create_table();
PressHub_AI_QA_Review_Store::create_table();
PressHub_AI_Audit_Logger::create_table();

// ---------------------------------------------------------------------
// 1. Settings: max questions 0-3, wait 5-120, single master dependency.
// ---------------------------------------------------------------------
$max_key  = 'presshub_ai_journalist_team_max_human_questions';
$wait_key = 'presshub_ai_journalist_team_human_answer_wait_min';
$all      = PressHub_Settings_Registry::all();
ri_env_exists:
rq_check( 'max questions registered default 1 active', is_array( $all[ $max_key ] ?? null ) && 1 === ( $all[ $max_key ]['default'] ?? null ) && empty( $all[ $max_key ]['depends_on'] ) && ! empty( $all[ $max_key ]['rendered'] ) && 'active' === ( $all[ $max_key ]['status'] ?? '' ) );
rq_check( 'answer wait registered default 30 active', is_array( $all[ $wait_key ] ?? null ) && 30 === ( $all[ $wait_key ]['default'] ?? null ) && empty( $all[ $wait_key ]['depends_on'] ) && ! empty( $all[ $wait_key ]['rendered'] ) && 'active' === ( $all[ $wait_key ]['status'] ?? '' ) );
rq_check( 'question settings have no retired team dependency', empty( $all[ $max_key ]['depends_on'] ) && empty( $all[ $wait_key ]['depends_on'] ) );
rq_check( 'max questions clamps 0..3', 0 === $S::sanitize_journalist_max_human_questions( -5 ) && 3 === $S::sanitize_journalist_max_human_questions( 99 ) && 1 === $S::sanitize_journalist_max_human_questions( 'abc' ) );
rq_check( 'answer wait clamps 5..120', 5 === $S::sanitize_journalist_human_answer_wait_min( 1 ) && 120 === $S::sanitize_journalist_human_answer_wait_min( 999 ) && 30 === $S::sanitize_journalist_human_answer_wait_min( 'abc' ) );
rq_check( 'getters return defaults 1 and 30 in minutes', 1 === $S::get_journalist_max_human_questions() && 30 === $S::get_journalist_human_answer_wait_min() );
$daily = presshub_test_render_section( 'daily-briefing' );
rq_check( 'both question settings rendered in Research articles', false !== strpos( $daily, 'name="' . $max_key . '"' ) && false !== strpos( $daily, 'name="' . $wait_key . '"' ) );

// ---------------------------------------------------------------------
// Helpers and fixtures.
// ---------------------------------------------------------------------
$date  = '2026-12-20';
$topic = [
    'slug' => 'roads', 'topic_key' => 'roads', 'story_key' => 'roads',
    'title' => 'Αλλαγές στους δρόμους της πόλης', 'angle' => 'Τι αλλάζει από τη Δευτέρα',
    'story_summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης από τη Δευτέρα και αντιδράσεις κατοίκων.',
    'key_names' => [ 'el' => [ 'Λευκωσία', 'δρόμοι' ], 'en' => [ 'Nicosia', 'roads' ], 'tr' => [ 'Lefkoşa', 'yollar' ] ],
    'key_questions' => [ 'Ποιες αλλαγές;', 'Από πότε;', 'Πώς αντιδρούν;' ],
    'web_queries' => [ 'αλλαγές δρόμοι', 'κυκλοφορία' ], 'hindsight_queries' => [ 'παλιά κίνηση' ],
    'matched_dossier_keys' => [ 'roads' ], 'matched_entities' => [ 'Δήμος' ], 'whats_new' => '', 'suggested_category' => 'Τοπικά',
];
$pack = [
    'date' => $date,
    'topic' => [ 'topic_key' => 'roads', 'story_key' => 'roads', 'title' => $topic['title'], 'angle' => $topic['angle'] ],
    'sources' => [
        [ 'ref' => 'web:1', 'kind' => 'web', 'source_type' => 'web_search', 'title' => 'Πρώτη πηγή', 'url' => 'https://news.example/a', 'date' => '2026-12-19', 'content' => 'Η αλλαγή ισχύει από τη Δευτέρα στην κεντρική λεωφόρο.', 'citable' => true ],
        [ 'ref' => 'web:2', 'kind' => 'web', 'source_type' => 'web_search', 'title' => 'Δεύτερη πηγή', 'url' => 'https://news.example/b', 'date' => '2026-12-19', 'content' => 'Οι κάτοικοι ζητούν καθημερινή ενημέρωση για τα έργα.', 'citable' => true ],
    ],
    'verified_sources' => [
        [ 'ref' => 'web:1', 'url' => 'https://news.example/a', 'title' => 'Πρώτη πηγή', 'date' => '2026-12-19', 'source_type' => 'web_search', 'kind' => 'web' ],
        [ 'ref' => 'web:2', 'url' => 'https://news.example/b', 'title' => 'Δεύτερη πηγή', 'date' => '2026-12-19', 'source_type' => 'web_search', 'kind' => 'web' ],
    ],
    'dropped' => [], 'cuts' => [], 'quotes_dropped' => 0,
    'memory' => [ 'enabled' => false, 'keys' => [], 'missing' => [], 'count' => 0 ],
    'search' => [ 'provider' => 'gemini_search', 'model' => 'gemini-3.1-flash', 'queries_run' => [], 'dropped' => [], 'usage' => [] ],
];
$GLOBALS['RQ_PACK'] = $pack;
$GLOBALS['RQ_PACK_CALLS'] = 0;
add_filter( 'presshub_ai_research_articles_evidence_pack', static function ( $pre, $d, $t ) {
    $GLOBALS['RQ_PACK_CALLS']++;
    return $GLOBALS['RQ_PACK'];
}, 10, 3 );

$article_body = static function (): string {
    $p = 'Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με στόχο την ασφάλεια πεζών και ποδηλάτων. ';
    $p .= 'Σύμφωνα με την επίσημη ενημέρωση τα έργα θα εκτελεστούν σε φάσεις και οι αρμόδιες υπηρεσίες θα ενημερώνουν καθημερινά το κοινό. ';
    $p .= 'Τοπικοί φορείς ζητούν διαφάνεια και έγκαιρη πληροφόρηση ενώ οι έμποροι εκφράζουν ανησυχία για την κίνηση πελατών. ';
    $body = '<p>' . str_repeat( $p, 4 ) . '</p>';
    $headings = [ 'Νέες κυκλοφοριακές ρυθμίσεις', 'Αντιδράσεις κατοίκων' ];
    $links    = [ 'https://news.example/a' => 'Πρώτη πηγή', 'https://news.example/b' => 'Δεύτερη πηγή' ];
    foreach ( $headings as $i => $heading ) {
        $url = array_keys( $links )[ $i ];
        $body .= '<h2>' . $heading . '</h2><p>' . str_repeat( $p, 3 ) . ' <a href="' . esc_url( $url ) . '">' . esc_html( $links[ $url ] ) . '</a>.</p>';
    }
    $body .= '<p>Ο εκπρόσωπος δήλωσε: «Η αλλαγή ισχύει από τη Δευτέρα στην κεντρική λεωφόρο.» και παρέπεμψε στις ανακοινώσεις.</p>';
    return $body;
};
$article_json = static function ( string $headline = 'Αλλαγές στους δρόμους της πόλης', string $quote = 'Η αλλαγή ισχύει από τη Δευτέρα στην κεντρική λεωφόρο.' ) use ( $article_body ): string {
    $body = str_replace( 'Η αλλαγή ισχύει από τη Δευτέρα στην κεντρική λεωφόρο.', $quote, $article_body() );
    return wp_json_encode( [ 'headline' => $headline, 'summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο με φάσεις έργων.', 'body' => $body, 'source_ids' => [ 'web1', 'web2' ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
};
$plan_ans = wp_json_encode( [ 'decision' => 'write', 'plan' => 'Πλάνο.', 'angle' => 'Αλλαγές', 'sections' => [ 'Τι αλλάζει', 'Αντιδράσεις' ], 'roles' => [ 'researcher', 'investigator', 'writer' ], 'ready_when' => 'Έτοιμο.' ], JSON_UNESCAPED_UNICODE );
$research_ans = wp_json_encode( [ 'notes' => 'Δύο πηγές.', 'gaps' => [], 'searches' => [], 'sources' => [] ], JSON_UNESCAPED_UNICODE );
$invest_ans = wp_json_encode( [ 'summary' => 'Επιβεβαιώνεται.', 'findings' => [ [ 'claim' => 'Αλλαγές', 'source_id' => 'web1', 'status' => 'verified', 'blocking' => false, 'note' => 'ok' ] ] ], JSON_UNESCAPED_UNICODE );
$write_ans = wp_json_encode( [ 'decision' => 'write', 'reason' => 'Αρκετά στοιχεία.', 'instructions' => 'Γράψε.' ], JSON_UNESCAPED_UNICODE );
$review_done = wp_json_encode( [ 'decision' => 'done', 'reason' => 'Έτοιμο.', 'instructions' => '', 'question' => '' ], JSON_UNESCAPED_UNICODE );
$copy_ans = static function () use ( $article_json ): string {
    $art = json_decode( $article_json(), true );
    return wp_json_encode( [ 'headline' => $art['headline'], 'summary' => $art['summary'], 'body' => $art['body'], 'changes' => [], 'unclear' => [] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
};
$fact_ans = wp_json_encode( [ 'summary' => 'Περνούν.', 'ledger' => [ [ 'claim' => 'Αλλαγές', 'source_id' => 'web1', 'status' => 'passed', 'blocking' => false, 'note' => 'ok' ] ] ], JSON_UNESCAPED_UNICODE );
$legal_ans = wp_json_encode( [ 'risk' => 'low', 'summary' => 'Καθαρό.', 'recommend_human_review' => false, 'findings' => [] ], JSON_UNESCAPED_UNICODE );
$seo_ans = wp_json_encode( [ 'title' => 'Αλλαγές στους δρόμους της πόλης', 'summary' => 'Σύνοψη.', 'key_phrase' => 'κυκλοφορία', 'tags' => [ 'Λευκωσία' ], 'slug' => 'allages', 'internal_links' => [], 'notes' => 'ok' ], JSON_UNESCAPED_UNICODE );
$ask_ans = static function ( string $question = 'Ποιο είναι το νέο στοιχείο;', bool $blocking = true ): string {
    return wp_json_encode( [ 'decision' => 'ask_human', 'reason' => 'Χρειάζεται ανθρώπινη επιβεβαίωση.', 'instructions' => '', 'question' => $question, 'blocking' => $blocking, 'choices' => [ 'Ναι', 'Όχι' ], 'why' => 'Μόνο ο εκδότης γνωρίζει.', 'plan' => '', 'angle' => '', 'sections' => [], 'roles' => [], 'ready_when' => '' ], JSON_UNESCAPED_UNICODE );
};

$reset_world = static function ( array $extra = [] ) use ( $providers, $Q ): void {
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_configured_providers' => $providers,
        'presshub_ai_research_writer_provider' => 'openai-main',
        'presshub_ai_research_writer_model' => 'gpt-4o',
        'presshub_ai_research_search_provider' => 'openai-main',
        'presshub_ai_research_search_model' => 'gpt-4o',
        'presshub_ai_journalist_team_enabled' => 1,
        'presshub_ai_journalist_team_fallback_enabled' => 1,
        'presshub_ai_journalist_team_fact_checker_enabled' => 0,
        'presshub_ai_journalist_team_copy_editor_enabled' => 0,
        'presshub_ai_journalist_team_legal_reviewer_enabled' => 0,
        'presshub_ai_journalist_team_seo_editor_enabled' => 0,
        'presshub_ai_journalist_team_max_drafting_rounds' => 2,
        'presshub_ai_journalist_team_max_calls' => 30,
        'presshub_ai_journalist_team_max_active_minutes' => 45,
        'presshub_ai_journalist_team_max_human_questions' => 1,
        'presshub_ai_journalist_team_human_answer_wait_min' => 30,
        'presshub_ai_research_articles_min_words' => 450,
        'presshub_ai_research_articles_max_words' => 900,
        'presshub_ai_seo_auto_enabled' => 0,
        'presshub_ai_seo_review_enabled' => 0,
        'presshub_ai_image_feature_enabled' => 0,
        'presshub_ai_qa_enabled' => 0,
        'presshub_ai_qa_editor_email' => 'qa-editor@example.test',
        'admin_email' => 'admin@example.test',
    ], $extra );
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['GET_POSTS_RESULT'] = [];
    $GLOBALS['SCHEDULED_EVENTS'] = [];
    $GLOBALS['SENT_EMAILS'] = [];
    $GLOBALS['RQ_REQUESTS'] = [];
    $GLOBALS['RQ_QUEUE'] = [];
    $GLOBALS['RQ_PACK_CALLS'] = 0;
    $GLOBALS['WP_INSERTED_POSTS'] = [];
    $GLOBALS['WP_INSERT_POST_COUNTER'] = 100;
    global $wpdb;
    $wpdb->tables = [];
    $wpdb->auto_increments = [];
    PressHub_AI_Generation_Recorder::create_table();
    PressHub_AI_Token_Logger::create_table();
    PressHub_AI_QA_Review_Store::create_table();
    PressHub_AI_Audit_Logger::create_table();
    $Q::set_now( null );
};
$queue_openai = static function ( array $answers ): void {
    $GLOBALS['RQ_QUEUE'] = $answers;
    $GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $req ) {
        $GLOBALS['RQ_REQUESTS'][] = [ 'url' => (string) ( $req[0] ?? '' ), 'args' => (array) ( $req[1] ?? [] ) ];
        $next = array_shift( $GLOBALS['RQ_QUEUE'] );
        if ( $next instanceof WP_Error ) { return $next; }
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => (string) $next ] ] ] ] ) ];
    };
};
$sync_posts = static function (): void { $GLOBALS['GET_POSTS_RESULT'] = array_keys( $GLOBALS['POSTS_STORE'] ); };
$seed_state = static function ( string $date, array $topic_over = [] ) use ( $RA, $topic ): void {
    $t = array_merge( $topic, [ 'status' => 'pending', 'post_id' => 0, 'error' => '', 'attempts' => 0, 'next_at' => 0, 'path' => 'team', 'fallback' => false, 'generation_record_ids' => [] ], $topic_over );
    $RA::save_run_state( $date, [ 'date' => $date, 'status' => 'running', 'step' => 'draft', 'topics' => [ $t ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
};
$records_for_post = static function ( int $post_id ): array {
    $ids = array_map( 'intval', (array) get_post_meta( $post_id, '_presshub_generation_record_ids', true ) );
    $out = [];
    foreach ( $ids as $id ) {
        $r = PressHub_AI_Generation_Recorder::get( $id );
        if ( is_array( $r ) ) { $out[] = $r; }
    }
    return $out;
};
$audit_count = static function (): int {
    global $wpdb;
    $n = 0;
    foreach ( (array) ( $wpdb->tables ?? [] ) as $name => $rows ) {
        if ( false !== strpos( (string) $name, 'audit' ) ) { $n += count( (array) $rows ); }
    }
    return $n;
};

// ---------------------------------------------------------------------
// 2. Question requests: table prefix, max 0, max 1, one waiting, email.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 0 ] );
$Q::create_table();
rq_check( 'question table uses presshub_ prefix', false !== strpos( $Q::table(), 'presshub_journalist_team_questions' ) );
$r = $Q::ask( [ 'post_id' => 10, 'work_key' => $date . ':roads', 'date' => $date, 'topic_key' => 'roads', 'question' => 'Ερώτηση;', 'reason' => 'Λόγος', 'blocking' => true ] );
global $wpdb;
rq_check( 'max 0 refuses a question with no request rows and no email', is_wp_error( $r ) && 'questions_disabled' === $r->get_error_code() && 0 === count( $wpdb->tables[ $Q::table() ] ?? [] ) && 0 === count( $GLOBALS['SENT_EMAILS'] ) && 0 === count( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) { return PressHub_AI_Journalist_Questions::TIMEOUT_HOOK === ( $e['hook'] ?? '' ); } ) ) );

$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 1 ] );
$ask_args = [
    'post_id' => 10, 'work_key' => $date . ':roads', 'date' => $date, 'topic_key' => 'roads',
    'question' => 'Ποιο είναι το νέο στοιχείο;', 'reason' => 'Χρειάζεται επιβεβαίωση.', 'blocking' => true,
    'choices' => [ 'Ναι', 'Όχι' ], 'evidence_summary' => 'Δύο πηγές καλύπτουν το θέμα.', 'source_links' => [ [ 'title' => 'Πρώτη πηγή', 'url' => 'https://news.example/a' ] ],
    'state' => [ 'state' => [ 'demo' => true ], 'resume' => [ 'point' => 'decision', 'round' => 0, 'instructions' => '', 'refusal_text' => '' ], 'paused_elapsed' => 0 ],
    'draft_version' => 1,
];
$q1 = $Q::ask( $ask_args );
rq_check( 'max 1 creates one pending request row', is_array( $q1 ) && ! empty( $q1['id'] ) && 'pending' === $q1['status'] && 1 === (int) $q1['blocking'] && 1 === count( $wpdb->tables[ $Q::table() ] ?? [] ) );
rq_check( 'ask stores deadline from the answer wait setting', (int) $q1['expires_at'] >= time() + 29 * 60 && (int) $q1['expires_at'] <= time() + 31 * 60 );
rq_check( 'ask sends one question-alert email to the editor email (no approval token/form)', 1 === count( $GLOBALS['SENT_EMAILS'] ) && 'qa-editor@example.test' === $GLOBALS['SENT_EMAILS'][0]['to'] && false !== strpos( $GLOBALS['SENT_EMAILS'][0]['subject'], 'question' ) && false !== strpos( $GLOBALS['SENT_EMAILS'][0]['message'], 'Ποιο είναι το νέο στοιχείο;' ) && false !== strpos( $GLOBALS['SENT_EMAILS'][0]['message'], 'Χρειάζεται επιβεβαίωση.' ) && false !== strpos( $GLOBALS['SENT_EMAILS'][0]['message'], 'post.php?post=10' ) && false === stripos( $GLOBALS['SENT_EMAILS'][0]['message'], '<form' ) && false === stripos( $GLOBALS['SENT_EMAILS'][0]['message'], 'approval_token' ) );
rq_check( 'ask schedules the question timeout event', count( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) use ( $q1 ) { return PressHub_AI_Journalist_Questions::TIMEOUT_HOOK === ( $e['hook'] ?? '' ) && [ (int) $q1['id'] ] === ( $e['args'] ?? [] ); } ) ) === 1 );
$q2 = $Q::ask( array_merge( $ask_args, [ 'question' => 'Δεύτερη ερώτηση;' ] ) );
rq_check( 'one waiting question enforced', is_wp_error( $q2 ) && 'question_waiting' === $q2->get_error_code() && 1 === count( $wpdb->tables[ $Q::table() ] ?? [] ) && 1 === count( $GLOBALS['SENT_EMAILS'] ) );
// Resolve first and allow a second only when max allows it; max 1 rejects a second even after answering.
$wpdb->update( $Q::table(), [ 'status' => 'answered' ], [ 'id' => $q1['id'] ] );
$q3 = $Q::ask( array_merge( $ask_args, [ 'question' => 'Τρίτη ερώτηση;' ] ) );
rq_check( 'max questions per article enforced after the first is answered', is_wp_error( $q3 ) && 'question_limit' === $q3->get_error_code() && 1 === count( $wpdb->tables[ $Q::table() ] ?? [] ) );
// Email falls back to admin_email when the editor notification email is empty.
$reset_world( [ 'presshub_ai_qa_editor_email' => '', 'admin_email' => 'site-admin@example.test' ] );
$q = $Q::ask( $ask_args );
rq_check( 'question email falls back to the site administrator email', is_array( $q ) && 1 === count( $GLOBALS['SENT_EMAILS'] ) && 'site-admin@example.test' === $GLOBALS['SENT_EMAILS'][0]['to'] );

// Preview suppression and 0 questions in the live pipeline.
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 0 ] );
$queue_openai( [ $plan_ans, $research_ans, $invest_ans, $ask_ans() ] );
$req = $R::sample_work_request();
$req['mode'] = 'team';
$req['post_id'] = 10;
$out = $P::run( $req );
rq_check( 'questions 0 turns Editor ask_human into a failure with no request rows or emails', 'failed' === ( $out['status'] ?? '' ) && 0 === count( $wpdb->tables[ $Q::table() ] ?? [] ) && 0 === count( $GLOBALS['SENT_EMAILS'] ) && 0 === count( $GLOBALS['SCHEDULED_EVENTS'] ) );
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 1 ] );
$queue_openai( [ $plan_ans, $research_ans, $invest_ans, $ask_ans() ] );
$out = $P::run( $R::sample_work_request() ); // preview mode
rq_check( 'preview makes no question request row, email or timeout event', 'failed' === ( $out['status'] ?? '' ) && 0 === count( $wpdb->tables[ $Q::table() ] ?? [] ) && 0 === count( $GLOBALS['SENT_EMAILS'] ) && 0 === count( $GLOBALS['SCHEDULED_EVENTS'] ) );

// ---------------------------------------------------------------------
// 3. Question UI, respond(), decline, timeout, and D1 no-fallback.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 1 ] );
$post_id = 105;
$GLOBALS['POSTS_STORE'][ $post_id ] = [ 'ID' => $post_id, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα δρόμων', 'post_content' => '' ];
$GLOBALS['POST_META_STORE'][ $post_id ] = [ '_presshub_research_article_date' => $date, '_presshub_journalist_team_state' => 'draft' ];
$seed_state( $date, [ 'post_id' => $post_id, 'status' => 'waiting_question', 'path' => 'orchestrator' ] );
$q_asked = $Q::ask( [
    'post_id'          => $post_id,
    'work_key'         => $date . ':roads',
    'date'             => $date,
    'topic_key'        => 'roads',
    'question'         => 'Ποιο είναι το νέο στοιχείο για το ρεπορτάζ;',
    'reason'           => 'Χρειάζεται επιβεβαίωση.',
    'blocking'         => true,
    'choices'          => [ 'Ναι', 'Όχι' ],
    'evidence_summary' => 'Δύο πηγές.',
    'source_links'     => [ [ 'title' => 'Πρώτη πηγή', 'url' => 'https://news.example/a' ] ],
    'state'            => [ 'state' => [ 'demo' => true ], 'resume' => [ 'point' => 'decision', 'round' => 0 ], 'paused_elapsed' => 0 ],
    'draft_version'    => 1,
] );
$q_id = (int) ( $q_asked['id'] ?? 0 );
$seed_state( $date, [ 'post_id' => $post_id, 'status' => 'waiting_question', 'path' => 'orchestrator', 'question_id' => $q_id ] );
rq_check( 'question row saved with reason, blocking, choices and sources', is_array( $q_asked ) && $q_id > 0 && 'pending' === $q_asked['status'] && 1 === (int) $q_asked['blocking'] && false !== strpos( (string) $q_asked['question'], 'Ποιο είναι το νέο στοιχείο' ) && false !== strpos( (string) $q_asked['source_links'], 'https://news.example/a' ) );

$box    = $Q::render_post_box( get_post( $post_id ) );
$notice = $Q::render_admin_notice();
$hub_s  = $Q::render_hub_section( $date );
rq_check( 'post editor box shows the team question with answer and decline forms', false !== strpos( $box, 'Ποιο είναι το νέο στοιχείο' ) && false !== strpos( $box, $Q::ANSWER_ACTION ) && false !== strpos( $box, 'name="answer"' ) && false !== strpos( $box, 'Continue without an answer' ) );
rq_check( 'admin notice and hub section show the team question', false !== strpos( $notice, 'Ποιο είναι το νέο στοιχείο' ) && false !== strpos( $notice, 'post.php?post=' . $post_id ) && false !== strpos( $hub_s, 'Ποιο είναι το νέο στοιχείο' ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts' ];
rq_check( 'only briefing users see question UI', '' === $Q::render_post_box( get_post( $post_id ) ) && '' === $Q::render_admin_notice() && '' === $Q::render_hub_section( $date ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'manage_options' ];

$ans = $Q::respond( $q_id, 'Ισχύει από τη Δευτέρα.', false, '', 1 );
$q_after = $Q::get_question( $q_id );
rq_check( 'respond stores human answer and marks question answered', ! is_wp_error( $ans ) && 'answered' === ( $q_after['status'] ?? '' ) && false !== strpos( (string) ( $q_after['answer'] ?? '' ), 'Δευτέρα' ) );

$q_d = $Q::ask( [ 'post_id' => $post_id + 1, 'work_key' => '2026-12-21:water', 'date' => '2026-12-21', 'topic_key' => 'water', 'question' => 'Ερώτηση άρνησης;', 'reason' => 'Λόγος', 'blocking' => false ] );
$qd_id = (int) ( $q_d['id'] ?? 0 );
$decl = $Q::respond( $qd_id, '', true, 'Συνέχισε χωρίς απάντηση.', 1 );
$q_decl = $Q::get_question( $qd_id );
rq_check( 'decline stores Continue without an answer', ! is_wp_error( $decl ) && 'declined' === ( $q_decl['status'] ?? '' ) && false !== strpos( (string) ( $q_decl['decline_reason'] ?? '' ), 'Συνέχισε' ) );

$q_t = $Q::ask( [ 'post_id' => $post_id + 2, 'work_key' => $date . ':exp', 'date' => $date, 'topic_key' => 'exp', 'question' => 'Ερώτηση λήξης;', 'reason' => 'Λόγος', 'blocking' => true ] );
$qt_id = (int) ( $q_t['id'] ?? 0 );
$Q::set_now( (int) ( $q_t['expires_at'] ?? time() ) + 60 );
$Q::handle_timeout( $qt_id );
$q_exp = $Q::get_question( $qt_id );
rq_check( 'timeout marks pending question expired', 'expired' === ( $q_exp['status'] ?? '' ) );
$Q::set_now( null );

// ---------------------------------------------------------------------
// 8. Uninstall drops the questions table and its post markers.
// ---------------------------------------------------------------------
$child = sys_get_temp_dir() . '/presshub-rq-uninstall-' . uniqid() . '.php';
$stubs = __DIR__ . '/wordpress-stubs.php';
$uninstall = dirname( __DIR__ ) . '/uninstall.php';
$code = '<?php define("WP_UNINSTALL_PLUGIN", "presshub-ai-editor/presshub-ai-editor.php");'
    . 'if (!function_exists("get_users")) { function get_users($a=[]) { return []; } }'
    . 'require ' . var_export( $stubs, true ) . ';'
    . '$GLOBALS["OPTIONS_STORE"] = ["presshub_ai_journalist_team_questions_db_version" => "1.0.0", "presshub_ai_journalist_team_human_contributions" => [], "unrelated" => "keep"];'
    . '$GLOBALS["POST_META_STORE"] = [5 => ["_presshub_journalist_team_human_contributions" => ["a"], "_presshub_journalist_team_open_questions" => ["q"], "keep_meta" => "yes"]];'
    . 'global $wpdb; $wpdb->tables["wp_presshub_journalist_team_questions"] = [["id" => 1]];'
    . 'require ' . var_export( $uninstall, true ) . ';'
    . 'echo (isset($wpdb->tables["wp_presshub_journalist_team_questions"]) || isset($GLOBALS["OPTIONS_STORE"]["presshub_ai_journalist_team_questions_db_version"]) || isset($GLOBALS["POST_META_STORE"][5]["_presshub_journalist_team_human_contributions"]) || isset($GLOBALS["POST_META_STORE"][5]["_presshub_journalist_team_open_questions"]) ? "STILL_THERE" : "GONE") . "|" . ($GLOBALS["OPTIONS_STORE"]["unrelated"] ?? "") . "|" . ($GLOBALS["POST_META_STORE"][5]["keep_meta"] ?? "");';
file_put_contents( $child, $code );
$child_out = [];
$child_rc  = 0;
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $child ) . ' 2>&1', $child_out, $child_rc );
@unlink( $child );
rq_check( 'uninstall drops the questions table, option and markers, keeping unrelated data', 0 === $child_rc && false !== strpos( implode( "\n", $child_out ), 'GONE|keep|yes' ) );

if ( $failures > 0 ) {
    echo "ResearchQuestionsTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ResearchQuestionsTest: ALL {$checks} CHECKS PASSED\nOK\n";
