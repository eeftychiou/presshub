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
rq_check( 'max questions registered default 1 depends on master', is_array( $all[ $max_key ] ?? null ) && 1 === ( $all[ $max_key ]['default'] ?? null ) && 'presshub_ai_journalist_team_enabled' === ( $all[ $max_key ]['depends_on'] ?? '' ) && ! empty( $all[ $max_key ]['rendered'] ) && 'active' === ( $all[ $max_key ]['status'] ?? '' ) );
rq_check( 'answer wait registered default 30 depends on master', is_array( $all[ $wait_key ] ?? null ) && 30 === ( $all[ $wait_key ]['default'] ?? null ) && 'presshub_ai_journalist_team_enabled' === ( $all[ $wait_key ]['depends_on'] ?? '' ) && ! empty( $all[ $wait_key ]['rendered'] ) && 'active' === ( $all[ $wait_key ]['status'] ?? '' ) );
rq_check( 'question settings use the one single parent dependency', 'presshub_ai_journalist_team_enabled' === ( $all[ $max_key ]['depends_on'] ?? '' ) && 'presshub_ai_journalist_team_enabled' === ( $all[ $wait_key ]['depends_on'] ?? '' ) );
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
// 3. Live team asks at review; UI/card/notice/post box; answer schedules
//    the next step; resume is one Editor call; human answer never a source.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 1 ] );
$seed_state( $date );
$queue_openai( [ $plan_ans, $research_ans, $invest_ans, $write_ans, $article_json(), $ask_ans( 'Ποιο είναι το νέο στοιχείο για το ρεπορτάζ;', true ) ] );
$step = $RA::step( $date );
$q_id = (int) ( $step['topics'][0]['question_id'] ?? 0 );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
rq_check( 'live team pauses the topic with a waiting question, same draft post, no publication', 'waiting_question' === ( $step['topics'][0]['status'] ?? '' ) && $q_id > 0 && $post_id > 0 && 1 === count( $GLOBALS['POSTS_STORE'] ) && 'draft' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'draft' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) );
$question = $Q::get_question( $q_id );
rq_check( 'question row saved with reason, blocking, choices, evidence and sources', is_array( $question ) && 'pending' === $question['status'] && 1 === (int) $question['blocking'] && false !== strpos( (string) $question['question'], 'Ποιο είναι το νέο στοιχείο' ) && false !== strpos( (string) $question['reason'], 'Χρειάζεται' ) && false !== strpos( (string) $question['choices'], 'Ναι' ) && false !== strpos( (string) $question['source_links'], 'https://news.example/a' ) );
rq_check( 'question asked email sent once and timeout scheduled', 1 === count( $GLOBALS['SENT_EMAILS'] ) && count( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) { return PressHub_AI_Journalist_Questions::TIMEOUT_HOOK === ( $e['hook'] ?? '' ); } ) ) === 1 );
rq_check( 'evidence pack built once and six team records attached before waiting', 1 === $GLOBALS['RQ_PACK_CALLS'] && 6 === count( $records_for_post( $post_id ) ) && 6 === count( $GLOBALS['RQ_REQUESTS'] ) );

// UI surfaces: only briefing users see them.
$hub = $RA::render_hub_card( $date );
$box = $Q::render_post_box( get_post( $post_id ) );
$notice = $Q::render_admin_notice();
rq_check( 'Hub card shows the team question with answer form', false !== strpos( $hub, 'Ποιο είναι το νέο στοιχείο' ) && false !== strpos( $hub, 'Team question' ) && false !== strpos( $hub, $Q::ANSWER_ACTION ) && false !== strpos( $hub, 'name="answer"' ) );
rq_check( 'post editor box shows the team question with answer and decline forms', false !== strpos( $box, 'Ποιο είναι το νέο στοιχείο' ) && false !== strpos( $box, $Q::ANSWER_ACTION ) && false !== strpos( $box, 'name="answer"' ) && false !== strpos( $box, 'Continue without an answer' ) );
rq_check( 'admin notice shows the team question and links to the post', false !== strpos( $notice, 'Ποιο είναι το νέο στοιχείο' ) && false !== strpos( $notice, 'post.php?post=' . $post_id ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts' ];
rq_check( 'only briefing users see question UI', '' === $Q::render_post_box( get_post( $post_id ) ) && '' === $Q::render_admin_notice() && '' === $Q::render_hub_section( $date ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'manage_options' ];

// Answer handler: permission and security code.
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts' ];
$GLOBALS['NONCE_VALID'] = true;
$requests_before = count( $GLOBALS['RQ_REQUESTS'] );
$_POST = [ '_wpnonce' => 'valid', 'question_id' => $q_id, 'answer' => 'Η απάντηση του εκδότη.' ];
$threw = false;
try { $Q::handle_answer(); } catch ( Throwable $t ) { $threw = true; }
rq_check( 'answering requires Daily Briefing permission', $threw && $requests_before === count( $GLOBALS['RQ_REQUESTS'] ) && 'pending' === ( $Q::get_question( $q_id )['status'] ?? '' ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'manage_options' ];
$GLOBALS['NONCE_VALID'] = false;
$threw = false;
try { $Q::handle_answer(); } catch ( Throwable $t ) { $threw = true; }
rq_check( 'answering requires the security code', $threw && $requests_before === count( $GLOBALS['RQ_REQUESTS'] ) && 'pending' === ( $Q::get_question( $q_id )['status'] ?? '' ) );
$GLOBALS['NONCE_VALID'] = true;
$audit_before = $audit_count();
$redirect = '';
try { $Q::handle_answer(); } catch ( Throwable $t ) { $redirect = $t->getMessage(); }
$_POST = [];
$question = $Q::get_question( $q_id );
$state = $RA::get_run_state( $date );
rq_check( 'answer saves an answered contribution and audit, and schedules the next step', 0 === strpos( $redirect, 'wp_safe_redirect:' ) && 'answered' === $question['status'] && false !== strpos( (string) $question['answer'], 'Η απάντηση του εκδότη' ) && 1 === (int) $question['answered_by'] && $audit_count() > $audit_before && 'pending' === ( $state['topics'][0]['status'] ?? '' ) && $q_id === (int) ( $state['topics'][0]['resume_question_id'] ?? 0 ) );
rq_check( 'answer does not call AI yet and schedules the step hook once', $requests_before === count( $GLOBALS['RQ_REQUESTS'] ) && count( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) use ( $date ) { return PressHub_AI_Research_Articles::STEP_HOOK === ( $e['hook'] ?? '' ) && [ $date ] === ( $e['args'] ?? [] ); } ) ) >= 1 );
$contrib_meta = get_post_meta( $post_id, '_presshub_journalist_team_human_contributions', true );
$contribs = $Q::get_contributions( $post_id );
rq_check( 'human answer saved as contribution on the post and in the store', is_array( $contrib_meta ) && false !== strpos( wp_json_encode( $contrib_meta, JSON_UNESCAPED_UNICODE ), 'Η απάντηση του εκδότη' ) && is_array( $contribs ) && false !== strpos( wp_json_encode( $contribs, JSON_UNESCAPED_UNICODE ), 'Η απάντηση του εκδότη' ) );
$sources_meta_after = wp_json_encode( get_post_meta( $post_id, '_presshub_research_article_sources', true ) );
rq_check( 'human answer is not added to the verified sources', false === strpos( $sources_meta_after, 'Η απάντηση του εκδότη' ) );

// Resume: one Editor review call only (specialists off) and continue on the same post.
$queue_openai( [ $review_done ] );
$RA::handle_step( $date );
$state = $RA::get_run_state( $date );
$post_id = (int) ( $state['topics'][0]['post_id'] ?? 0 );
$recs = $records_for_post( $post_id );
$new_rec = end( $recs );
rq_check( 'answer resume runs exactly one Editor resume call', 'done' === ( $state['topics'][0]['status'] ?? '' ) && 7 === count( $GLOBALS['RQ_REQUESTS'] ) && 7 === count( $recs ) && 'journalist_editor' === ( $new_rec['kind'] ?? '' ) && 'review' === ( $new_rec['config']['stage'] ?? '' ) && $q_id === (int) ( $new_rec['config']['human_question_id'] ?? 0 ) );
rq_check( 'resume keeps the same post Pending and finalised with Πηγές', 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'finalised' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && false !== strpos( (string) get_post( $post_id )->post_content, '<h2>Πηγές</h2>' ) && 1 === count( $GLOBALS['POSTS_STORE'] ) );
rq_check( 'resume reuses the same evidence pack (no second search/evidence layer)', 1 === $GLOBALS['RQ_PACK_CALLS'] );
rq_check( 'resume prompt includes the human answer as guidance, not a verified source', false !== strpos( (string) ( $new_rec['user_prompt'] ?? '' ), 'Η απάντηση του εκδότη' ) && false === strpos( (string) $sources_meta_after, 'Η απάντηση του εκδότη' ) );

// Final quote check rejects a quote taken from the human answer (not a verified source).
$pack_req = $R::work_request_from_evidence( $date, $topic, $pack, $post_id, 'team' );
$answer_quote_draft = json_decode( $article_json( 'Έλεγχος', 'Η απάντηση του εκδότη.' ), true );
$quote_checks = $P::run_final_checks( $answer_quote_draft, $pack_req );
$by_name = [];
foreach ( $quote_checks as $c ) { $by_name[ $c['name'] ] = $c; }
rq_check( 'unsourced quote from a human answer is rejected by final checks', false === $by_name['quotes']['passed'] );

// Late answer on a finished run is stored and does not restart anything.
$queue_openai( [] );
$requests_before = count( $GLOBALS['RQ_REQUESTS'] );
$step_events_before = count( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) { return PressHub_AI_Research_Articles::STEP_HOOK === ( $e['hook'] ?? '' ); } ) );
$GLOBALS['NONCE_VALID'] = true;
$_POST = [ '_wpnonce' => 'valid', 'question_id' => $q_id, 'answer' => 'Καθυστερημένη απάντηση.' ];
try { $Q::handle_answer(); } catch ( Throwable $t ) {}
$_POST = [];
$question_late = $Q::get_question( $q_id );
rq_check( 'late answer is stored as a late contribution and does not restart the finished run', false !== strpos( (string) $question_late['late_answer'], 'Καθυστερημένη απάντηση' ) && 'done' === ( $RA::get_run_state( $date )['topics'][0]['status'] ?? '' ) && $requests_before === count( $GLOBALS['RQ_REQUESTS'] ) && $step_events_before === count( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) { return PressHub_AI_Research_Articles::STEP_HOOK === ( $e['hook'] ?? '' ); } ) ) );

// ---------------------------------------------------------------------
// 4. Non-blocking timeout: open question recorded and Editor continues.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 1 ] );
$seed_state( $date );
$queue_openai( [ $plan_ans, $research_ans, $invest_ans, $ask_ans( 'Προαιρετική ερώτηση;', false ) ] );
$step = $RA::step( $date );
$q_id = (int) ( $step['topics'][0]['question_id'] ?? 0 );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
rq_check( 'non-blocking question is stored with blocking 0', is_array( $Q::get_question( $q_id ) ) && 0 === (int) $Q::get_question( $q_id )['blocking'] );
$GLOBALS['OPTIONS_STORE'][ 'presshub_ai_journalist_team_human_answer_wait_min' ] = 5;
$Q::set_now( (int) $Q::get_question( $q_id )['expires_at'] + 1 );
$queue_openai( [ $write_ans, $article_json( 'Άρθρο μετά από ανοιχτή ερώτηση' ), $review_done ] );
$Q::expire_due();
$q_open = $Q::get_question( $q_id );
$state = $RA::get_run_state( $date );
$post_id = (int) ( $state['topics'][0]['post_id'] ?? 0 );
rq_check( 'non-blocking timeout records an open question and continues the same topic', 'open' === ( $q_open['status'] ?? '' ) && 'done' === ( $state['topics'][0]['status'] ?? '' ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'finalised' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) );
rq_check( 'open question saved on the run/post and shown on Hub and post box', false !== strpos( wp_json_encode( $state['topics'][0]['open_questions'] ?? [], JSON_UNESCAPED_UNICODE ), 'Προαιρετική ερώτηση' ) && false !== strpos( wp_json_encode( get_post_meta( $post_id, '_presshub_journalist_team_open_questions', true ), JSON_UNESCAPED_UNICODE ), 'Προαιρετική ερώτηση' ) && false !== strpos( $RA::render_hub_card( $date ), 'Προαιρετική ερώτηση' ) && false !== strpos( $Q::render_post_box( get_post( $post_id ) ), 'Προαιρετική ερώτηση' ) );
rq_check( 'non-blocking timeout resumed with one Editor decision call and kept one evidence pack', 1 === $GLOBALS['RQ_PACK_CALLS'] && 7 === count( $GLOBALS['RQ_REQUESTS'] ) && 7 === count( $records_for_post( $post_id ) ) && 1 === count( $GLOBALS['SENT_EMAILS'] ) );
// Late answer on the open, finished question is stored and does not restart.
$queue_openai( [] );
$requests_before = count( $GLOBALS['RQ_REQUESTS'] );
$_POST = [ '_wpnonce' => 'valid', 'question_id' => $q_id, 'answer' => 'Πολύ αργά.' ];
try { $Q::handle_answer(); } catch ( Throwable $t ) {}
$_POST = [];
rq_check( 'late answer on an open question is stored without restarting', false !== strpos( (string) ( $Q::get_question( $q_id )['late_answer'] ?? '' ), 'Πολύ αργά' ) && 'done' === ( $RA::get_run_state( $date )['topics'][0]['status'] ?? '' ) && $requests_before === count( $GLOBALS['RQ_REQUESTS'] ) );

// ---------------------------------------------------------------------
// 5. Blocking timeout: team fails and fallback writes the same post.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 1, 'presshub_ai_journalist_team_fallback_enabled' => 1 ] );
$seed_state( $date );
$queue_openai( [ $plan_ans, $research_ans, $invest_ans, $ask_ans( 'Απαραίτητη διευκρίνιση;', true ) ] );
$step = $RA::step( $date );
$q_id = (int) ( $step['topics'][0]['question_id'] ?? 0 );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
$Q::set_now( (int) $Q::get_question( $q_id )['expires_at'] + 1 );
$queue_openai( [ $article_json( 'Άρθρο fallback μετά από ερώτηση' ) ] );
$Q::expire_due();
$state = $RA::get_run_state( $date );
$q_exp = $Q::get_question( $q_id );
rq_check( 'blocking timeout expires the question and fails the team into the same-post fallback', 'expired' === ( $q_exp['status'] ?? '' ) && 'done' === ( $state['topics'][0]['status'] ?? '' ) && 'fallback' === ( $state['topics'][0]['path'] ?? '' ) && $post_id === (int) ( $state['topics'][0]['post_id'] ?? 0 ) && 1 === count( $GLOBALS['POSTS_STORE'] ) );
rq_check( 'blocking timeout fallback post is Pending, visible fallback and has Πηγές', 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'fallback' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && false !== strpos( (string) get_post( $post_id )->post_content, '<h2>Πηγές</h2>' ) );
$block_recs = $records_for_post( $post_id );
$block_last = end( $block_recs );
rq_check( 'blocking timeout made one fallback call (no Editor resume call) and reused the evidence pack', 5 === count( $GLOBALS['RQ_REQUESTS'] ) && 1 === $GLOBALS['RQ_PACK_CALLS'] && 5 === count( $block_recs ) && 'research_article' === ( $block_last['kind'] ?? '' ) );
// Late answer after blocking timeout is stored and does not restart.
$requests_before = count( $GLOBALS['RQ_REQUESTS'] );
$_POST = [ '_wpnonce' => 'valid', 'question_id' => $q_id, 'answer' => 'Καθυστερημένη απάντηση μετά το timeout.' ];
try { $Q::handle_answer(); } catch ( Throwable $t ) {}
$_POST = [];
rq_check( 'late answer after blocking timeout is stored and does not restart', false !== strpos( (string) ( $Q::get_question( $q_id )['late_answer'] ?? '' ), 'Καθυστερημένη' ) && 'done' === ( $RA::get_run_state( $date )['topics'][0]['status'] ?? '' ) && $requests_before === count( $GLOBALS['RQ_REQUESTS'] ) );

// Blocking timeout with fallback off fails the topic loudly.
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 1, 'presshub_ai_journalist_team_fallback_enabled' => 0 ] );
$seed_state( $date );
$queue_openai( [ $plan_ans, $research_ans, $invest_ans, $ask_ans( 'Απαραίτητη διευκρίνιση;', true ) ] );
$step = $RA::step( $date );
$q_id = (int) ( $step['topics'][0]['question_id'] ?? 0 );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
$Q::set_now( (int) $Q::get_question( $q_id )['expires_at'] + 1 );
$Q::expire_due();
$state = $RA::get_run_state( $date );
rq_check( 'blocking timeout with fallback off fails the topic without publication', 'failed' === ( $state['topics'][0]['status'] ?? '' ) && 'expired' === ( $Q::get_question( $q_id )['status'] ?? '' ) && 4 === count( $GLOBALS['RQ_REQUESTS'] ) && 'draft' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && false !== stripos( (string) ( $state['topics'][0]['error'] ?? '' ), 'question' ) );

// ---------------------------------------------------------------------
// 6. Decline ("Continue without an answer") stores a contribution and resumes.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 1 ] );
$seed_state( $date );
$queue_openai( [ $plan_ans, $research_ans, $invest_ans, $ask_ans( 'Επιβεβαίωση;', true ) ] );
$step = $RA::step( $date );
$q_id = (int) ( $step['topics'][0]['question_id'] ?? 0 );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
$_POST = [ '_wpnonce' => 'valid', 'question_id' => $q_id, 'decision' => 'decline', 'reason' => 'Συνέχισε χωρίς απάντηση.' ];
$GLOBALS['NONCE_VALID'] = true;
try { $Q::handle_answer(); } catch ( Throwable $t ) {}
$_POST = [];
$q_decl = $Q::get_question( $q_id );
rq_check( 'decline stores Continue without an answer contribution and schedules the next step', 'declined' === ( $q_decl['status'] ?? '' ) && false !== strpos( (string) $q_decl['decline_reason'], 'Συνέχισε' ) && 'pending' === ( $RA::get_run_state( $date )['topics'][0]['status'] ?? '' ) && count( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) { return PressHub_AI_Research_Articles::STEP_HOOK === ( $e['hook'] ?? '' ); } ) ) >= 1 );
$queue_openai( [ $write_ans, $article_json( 'Άρθρο μετά από άρνηση απάντησης' ), $review_done ] );
$RA::handle_step( $date );
rq_check( 'declined question resumes with one Editor call and keeps Pending', 'done' === ( $RA::get_run_state( $date )['topics'][0]['status'] ?? '' ) && 7 === count( $GLOBALS['RQ_REQUESTS'] ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) );

// ---------------------------------------------------------------------
// 7. Master switch off while a question waits cancels it and falls back.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 1, 'presshub_ai_journalist_team_fallback_enabled' => 1 ] );
$seed_state( $date );
$queue_openai( [ $plan_ans, $research_ans, $invest_ans, $ask_ans( 'Ερώτηση πριν το switch off;', true ) ] );
$step = $RA::step( $date );
$q_id = (int) ( $step['topics'][0]['question_id'] ?? 0 );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
update_option( 'presshub_ai_journalist_team_enabled', 0 );
$state = $RA::get_run_state( $date );
rq_check( 'switch off while waiting cancels the question and schedules the fallback step', 'cancelled' === ( $Q::get_question( $q_id )['status'] ?? '' ) && 'pending' === ( $state['topics'][0]['status'] ?? '' ) && false !== stripos( (string) ( $state['topics'][0]['team_failure_reason'] ?? '' ), 'switch' ) && count( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) { return PressHub_AI_Research_Articles::STEP_HOOK === ( $e['hook'] ?? '' ); } ) ) >= 1 );
$queue_openai( [ $article_json( 'Άρθρο fallback μετά από switch off' ) ] );
$RA::handle_step( $date );
$state = $RA::get_run_state( $date );
rq_check( 'switch off fallback writes the same post and closes it finalised', 'done' === ( $state['topics'][0]['status'] ?? '' ) && 'fallback' === ( $state['topics'][0]['path'] ?? '' ) && $post_id === (int) ( $state['topics'][0]['post_id'] ?? 0 ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'finalised' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) );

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
