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
        [ 'ref' => 'web:1', 'kind' => 'web', 'source_type' => 'web_search', 'title' => 'Πρώτη πηγή', 'url' => 'https://news.example/a', 'date' => '2026-12-19', 'content' => 'Ο εκπρόσωπος δήλωσε: Η αλλαγή ισχύει από τη Δευτέρα στην κεντρική λεωφόρο.', 'citable' => true ],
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
    ], presshub_test_mail_options(), $extra );
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['GET_POSTS_RESULT'] = [];
    $GLOBALS['SCHEDULED_EVENTS'] = [];
    $GLOBALS['SENT_EMAILS'] = [];
    $GLOBALS['MOCK_USERS'] = [
        9 => (object) [ 'ID' => 9, 'user_email' => 'qa-editor@example.test', 'display_name' => 'QA Editor', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'publish_posts' => true ] ],
    ];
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
$mail_headers = static function ( array $mail ): array {
    $out = [];
    foreach ( (array) ( $mail['headers'] ?? [] ) as $h ) {
        $h = (string) $h;
        $pos = strpos( $h, ':' );
        if ( false !== $pos ) {
            $out[ strtolower( trim( substr( $h, 0, $pos ) ) ) ] = trim( substr( $h, $pos + 1 ) );
        }
    }
    return $out;
};

// ---------------------------------------------------------------------
// 2. Question requests: table prefix, max 0, max 1, one waiting, email.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 0 ] );
$Q::create_table();
rq_check( 'question table uses presshub_ prefix', false !== strpos( $Q::table(), 'presshub_journalist_team_questions' ) );
$r = $Q::ask( [ 'post_id' => 10, 'work_key' => $date . ':roads', 'date' => $date, 'topic_key' => 'roads', 'question' => 'Ερώτηση;', 'reason' => 'Λόγος', 'blocking' => true ] );
global $wpdb;
rq_check( 'max 0 is guidance: a question is still created with email and timeout', is_array( $r ) && ! empty( $r['id'] ) && 1 === count( $wpdb->tables[ $Q::table() ] ?? [] ) && 1 === count( $GLOBALS['SENT_EMAILS'] ) && 1 === count( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) { return PressHub_AI_Journalist_Questions::TIMEOUT_HOOK === ( $e['hook'] ?? '' ); } ) ) );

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
rq_check( 'ask sends one question-alert email to the editor email (no approval token/form)', 1 === count( $GLOBALS['SENT_EMAILS'] ) && 'qa-editor@example.test' === $GLOBALS['SENT_EMAILS'][0]['to'] && false !== strpos( $GLOBALS['SENT_EMAILS'][0]['subject'], 'Question on research article' ) && false !== strpos( $GLOBALS['SENT_EMAILS'][0]['message'], 'Ποιο είναι το νέο στοιχείο;' ) && false !== strpos( $GLOBALS['SENT_EMAILS'][0]['message'], 'Χρειάζεται επιβεβαίωση.' ) && false !== strpos( $GLOBALS['SENT_EMAILS'][0]['message'], 'post.php?post=10' ) && false === stripos( $GLOBALS['SENT_EMAILS'][0]['message'], '<form' ) && false === stripos( $GLOBALS['SENT_EMAILS'][0]['message'], 'approval_token' ) );
rq_check( 'ask schedules the question timeout event', count( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) use ( $q1 ) { return PressHub_AI_Journalist_Questions::TIMEOUT_HOOK === ( $e['hook'] ?? '' ) && [ (int) $q1['id'] ] === ( $e['args'] ?? [] ); } ) ) === 1 );
$q2 = $Q::ask( array_merge( $ask_args, [ 'question' => 'Δεύτερη ερώτηση;' ] ) );
rq_check( 'one waiting question enforced', is_wp_error( $q2 ) && 'question_waiting' === $q2->get_error_code() && 1 === count( $wpdb->tables[ $Q::table() ] ?? [] ) && 1 === count( $GLOBALS['SENT_EMAILS'] ) );
// Resolve first and allow a second only when max allows it; max 1 rejects a second even after answering.
$wpdb->update( $Q::table(), [ 'status' => 'answered' ], [ 'id' => $q1['id'] ] );
$q3 = $Q::ask( array_merge( $ask_args, [ 'question' => 'Τρίτη ερώτηση;' ] ) );
rq_check( 'max questions per article is guidance: a second question is allowed after the first is answered', is_array( $q3 ) && ! empty( $q3['id'] ) && 2 === count( $wpdb->tables[ $Q::table() ] ?? [] ) && 2 === $Q::count_questions( $date . ':roads', 10 ) );
// Email falls back to admin_email when the editor notification email is empty.
$reset_world( [ 'presshub_ai_qa_editor_email' => '', 'admin_email' => 'site-admin@example.test' ] );
$q = $Q::ask( $ask_args );
rq_check( 'question email falls back to the site administrator email', is_array( $q ) && 1 === count( $GLOBALS['SENT_EMAILS'] ) && 'site-admin@example.test' === $GLOBALS['SENT_EMAILS'][0]['to'] );

// ---------------------------------------------------------------------
// 2b. #502 slice A: question/escalation email headers, context, reason and choices.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 3, 'presshub_ai_qa_editor_email' => 'qa-editor@example.test' ] );
PressHub_AI_Journalist_History::create_table();
$ctx_post = 201;
$GLOBALS['POSTS_STORE'][ $ctx_post ] = [
    'ID' => $ctx_post, 'post_type' => 'post', 'post_status' => 'draft',
    'post_title' => 'Αλλαγές στους δρόμους της πόλης',
    'post_content' => '',
];
$ctx_state = [
    'state' => [
        'req' => [
            'date' => $date, 'topic_key' => 'roads',
            'brief' => [ 'title' => 'Αλλαγές στους δρόμους της πόλης', 'angle' => 'Τι αλλάζει από τη Δευτέρα και πώς αντιδρούν οι κάτοικοι' ],
            'story_summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης από τη Δευτέρα.',
        ],
        'calls' => 4, 'rounds' => 1,
        'draft' => [ 'body' => '<p>Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης από τη Δευτέρα.</p><p>Δεύτερη παράγραφος για τη σύνοψη.</p>' ],
    ],
    'resume' => [ 'point' => 'decision', 'round' => 0, 'instructions' => '', 'refusal_text' => '' ],
    'paused_elapsed' => 0,
];
$q_ctx = $Q::ask( [
    'post_id' => $ctx_post, 'work_key' => $date . ':roads', 'date' => $date, 'topic_key' => 'roads',
    'question' => 'Ποιο είναι το νέο στοιχείο για τις διαδρομές;', 'reason' => 'Χρειάζεται επιβεβαίωση από επίσημη πηγή.',
    'blocking' => true, 'choices' => [ 'Ναι', 'Όχι' ], 'evidence_summary' => 'Δύο πηγές καλύπτουν το θέμα.',
    'source_links' => [ [ 'title' => 'Πρώτη πηγή', 'url' => 'https://news.example/a' ], [ 'title' => 'Δεύτερη πηγή', 'url' => 'https://news.example/b' ] ],
    'draft_version' => 1, 'state' => $ctx_state,
] );
$ctx_mail    = $GLOBALS['SENT_EMAILS'][0] ?? [];
$ctx_headers = $mail_headers( $ctx_mail );
$ctx_msg     = (string) ( $ctx_mail['message'] ?? '' );
rq_check( '#502 A question subject names the article', false !== strpos( (string) ( $ctx_mail['subject'] ?? '' ), 'Question on research article: Αλλαγές στους δρόμους της πόλης' ) );
rq_check( '#502 A question body carries article context, draft link, reason, choices and team progress', false !== strpos( $ctx_msg, 'Article: Αλλαγές στους δρόμους της πόλης' ) && false !== strpos( $ctx_msg, 'Date: ' . $date ) && false !== strpos( $ctx_msg, 'Angle: Τι αλλάζει από τη Δευτέρα' ) && false !== strpos( $ctx_msg, 'Story: Νέες κυκλοφοριακές ρυθμίσεις' ) && false !== strpos( $ctx_msg, 'Draft link:' ) && false !== strpos( $ctx_msg, 'post.php?post=201&action=edit' ) && false !== strpos( $ctx_msg, 'Why it matters: Χρειάζεται επιβεβαίωση από επίσημη πηγή.' ) && false !== strpos( $ctx_msg, 'Choices: Ναι, Όχι' ) && false !== strpos( $ctx_msg, 'What we need from you:' ) && false !== strpos( $ctx_msg, 'What the team has done so far:' ) && false !== strpos( $ctx_msg, 'Sources: 2 kept, 0 dropped.' ) && false !== strpos( $ctx_msg, 'Team work: 4 team AI calls, 1 drafting rounds.' ) && false !== strpos( $ctx_msg, 'Draft: version 1 saved.' ) && false !== strpos( $ctx_msg, 'Draft excerpt:' ) && false !== strpos( $ctx_msg, 'δημοτική αρχή ανακοίνωσε' ) );
rq_check( '#502 A mailbox off: question email has no Reply-To and no Message-ID', ! isset( $ctx_headers['reply-to'] ) && ! isset( $ctx_headers['message-id'] ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_approval_mailbox_enabled'] = 1;
$Q::notify_email( (int) $q_ctx['id'] );
$inc_headers = $mail_headers( $GLOBALS['SENT_EMAILS'][1] ?? [] );
rq_check( '#502 A mailbox enabled but incomplete: no Reply-To/Message-ID', ! isset( $inc_headers['reply-to'] ) && ! isset( $inc_headers['message-id'] ) );
$GLOBALS['OPTIONS_STORE'] = array_merge( $GLOBALS['OPTIONS_STORE'], [
    'presshub_ai_approval_mailbox_host' => 'imap.approval.test',
    'presshub_ai_approval_mailbox_port' => 993,
    'presshub_ai_approval_mailbox_encryption' => 'ssl',
    'presshub_ai_approval_mailbox_verify_ssl' => 1,
    'presshub_ai_approval_mailbox_username' => 'approvals@example.test',
    'presshub_ai_approval_mailbox_password' => 'secret',
] );
$Q::notify_email( (int) $q_ctx['id'] );
$on_headers = $mail_headers( $GLOBALS['SENT_EMAILS'][2] ?? [] );
rq_check( '#502 A mailbox on: question email has Reply-To approval mailbox and a Message-ID', 'approvals@example.test' === ( $on_headers['reply-to'] ?? '' ) && 1 === preg_match( '/^<question-201-' . (int) ( $q_ctx['id'] ?? 0 ) . '-[a-f0-9]+@/', (string) ( $on_headers['message-id'] ?? '' ) ) );

// The real pause path writes the engine state under $row['state']['state'].
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 1, 'presshub_ai_qa_editor_email' => 'qa-editor@example.test' ] );
$pause_post = 220;
$GLOBALS['POSTS_STORE'][ $pause_post ] = [ 'ID' => $pause_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα δρόμων', 'post_content' => '' ];
$queue_openai( [ $plan_ans, $research_ans, $invest_ans, $ask_ans( 'Ποια είναι η πηγή;', true ) ] );
$pause_req = $R::sample_work_request();
$pause_req['mode'] = 'team';
$pause_req['post_id'] = $pause_post;
$pause_out = $P::run( $pause_req );
$pause_q = $Q::get_question( (int) ( $pause_out['requests'][0]['question_id'] ?? 0 ) );
$pause_msg = (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' );
rq_check( '#502 A real pipeline pause email unwraps state.state context and team counters', 'handback' === ( $pause_out['status'] ?? '' ) && is_array( $pause_q ) && ! empty( $pause_q['id'] ) && false !== strpos( $pause_msg, 'Article: Θέμα δρόμων' ) && false !== strpos( $pause_msg, 'Angle: ' . (string) ( $pause_req['brief']['angle'] ?? '' ) ) && false !== strpos( $pause_msg, 'Story: ' . (string) ( $pause_req['story_summary'] ?? '' ) ) && false !== strpos( $pause_msg, 'Team work: ' ) && false !== strpos( $pause_msg, 'team AI calls' ) && false !== strpos( $pause_msg, 'Why it matters: Μόνο ο εκδότης γνωρίζει. — Χρειάζεται ανθρώπινη επιβεβαίωση.' ) );

// Nested latest.writer fallback: a draft captured only in the paused pipeline state.
$latest_post = 221;
$GLOBALS['POSTS_STORE'][ $latest_post ] = [ 'ID' => $latest_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα δρόμων 2', 'post_content' => '' ];
$Q::ask( [
    'post_id' => $latest_post, 'work_key' => $date . ':roads2', 'date' => $date, 'topic_key' => 'roads2',
    'question' => 'Ποια είναι η πηγή;', 'reason' => 'Χρειάζεται επιβεβαίωση.', 'blocking' => true, 'choices' => [ 'Ναι', 'Όχι' ],
    'state' => [
        'state' => [
            'req' => [
                'date' => $date, 'topic_key' => 'roads2',
                'brief' => [ 'title' => 'Θέμα δρόμων 2', 'angle' => 'Γωνία από το latest' ],
                'story_summary' => 'Σύνοψη από το latest.',
            ],
            'calls' => 2, 'rounds' => 1,
            'latest' => [ 'writer' => [ 'body' => '<p>Κείμενο από το latest writer snapshot.</p>' ] ],
        ],
        'resume' => [ 'point' => 'review', 'round' => 1, 'instructions' => '', 'refusal_text' => '' ],
        'paused_elapsed' => 0,
    ],
] );
$latest_msg = (string) ( $GLOBALS['SENT_EMAILS'][ count( $GLOBALS['SENT_EMAILS'] ) - 1 ]['message'] ?? '' );
rq_check( '#502 A nested latest.writer draft and req angle/story reach the email', false !== strpos( $latest_msg, 'Angle: Γωνία από το latest' ) && false !== strpos( $latest_msg, 'Story: Σύνοψη από το latest.' ) && false !== strpos( $latest_msg, 'Team work: 2 team AI calls, 1 drafting rounds.' ) && false !== strpos( $latest_msg, 'Draft: a draft exists.' ) && false !== strpos( $latest_msg, 'Κείμενο από το latest writer snapshot.' ) );

$mbx_on = [
    'presshub_ai_approval_mailbox_enabled' => 1,
    'presshub_ai_approval_mailbox_host' => 'imap.approval.test',
    'presshub_ai_approval_mailbox_port' => 993,
    'presshub_ai_approval_mailbox_encryption' => 'ssl',
    'presshub_ai_approval_mailbox_verify_ssl' => 1,
    'presshub_ai_approval_mailbox_username' => 'approvals@example.test',
    'presshub_ai_approval_mailbox_password' => 'secret',
];
$reset_world( array_merge( [ 'presshub_ai_journalist_team_max_human_questions' => 3, 'presshub_ai_qa_editor_email' => 'qa-editor@example.test' ], $mbx_on ) );
PressHub_AI_Journalist_History::create_table();
$esc_post = 202;
$GLOBALS['POSTS_STORE'][ $esc_post ] = [
    'ID' => $esc_post, 'post_type' => 'post', 'post_status' => 'draft',
    'post_title' => 'Η μεταβίβαση των S-400',
    'post_content' => '<p>Πρόχειρο κείμενο για το άρθρο των S-400.</p>',
];
PressHub_AI_Journalist_History::record_work_request( $esc_post, [
    'date' => $date, 'topic_key' => 's400', 'story_key' => 's400',
    'story_summary' => 'Συζητήσεις για την πώληση των S-400 στην Ινδονησία.',
    'brief' => [ 'title' => 'Η μεταβίβαση των S-400', 'angle' => 'Τι σημαίνει για την Τουρκία και το ΝΑΤΟ' ],
], [
    'verified_sources' => [
        [ 'ref' => 'web:1', 'url' => 'https://news.example/s1', 'title' => 'Πηγή 1' ],
        [ 'ref' => 'web:2', 'url' => 'https://news.example/s2', 'title' => 'Πηγή 2' ],
        [ 'ref' => 'web:3', 'url' => 'https://news.example/s3', 'title' => 'Πηγή 3' ],
    ],
    'sources' => [
        [ 'ref' => 'web:1', 'source_type' => 'web_search' ],
        [ 'ref' => 'web:2', 'source_type' => 'web_search' ],
        [ 'ref' => 'web:3', 'source_type' => 'web_search' ],
    ],
    'dropped' => [ [ 'url' => 'https://x.example/1' ], [ 'url' => 'https://x.example/2' ] ],
] );
update_post_meta( $esc_post, '_presshub_research_orchestrator_usage', [ 'article_turns' => 8, 'round' => 1, 'round_turns' => 8, 'round_searches' => 2, 'cost_article_usd' => 0.12 ] );
$esc_notice = [
    'code' => 'max_turns_per_round',
    'message' => 'The Research Orchestrator reached its per-round turn limit (8/8) and stopped for the human editors.',
    'details' => [ 'turn_limit' => 'round', 'used' => 8, 'limit' => 8 ],
    'post_id' => $esc_post, 'date' => $date, 'round' => 1,
    'article_turns' => 8, 'round_turns' => 8, 'cost_article_usd' => 0.12, 'cost_day_usd' => 0.12,
    'limits' => [ 'max_turns_per_article' => 20, 'max_turns_per_round' => 8, 'round_max_searches' => 2 ],
    'created_at' => gmdate( 'Y-m-d H:i:s' ),
];
$q_esc = $Q::ask( [
    'post_id' => $esc_post, 'work_key' => $date . ':s400', 'date' => $date, 'topic_key' => 's400',
    'question' => $esc_notice['message'], 'reason' => 'max_turns_per_round', 'blocking' => false,
    'state' => [ 'orchestrator_notice' => $esc_notice ],
] );
$esc_mail    = $GLOBALS['SENT_EMAILS'][0] ?? [];
$esc_headers = $mail_headers( $esc_mail );
$esc_msg     = (string) ( $esc_mail['message'] ?? '' );
rq_check( '#502 A escalation subject says Decision needed and names the article', false !== strpos( (string) ( $esc_mail['subject'] ?? '' ), 'Decision needed: Η μεταβίβαση των S-400' ) );
rq_check( '#502 A escalation email has Reply-To/Message-ID and plain-language reason, not the raw code', 'approvals@example.test' === ( $esc_headers['reply-to'] ?? '' ) && 1 === preg_match( '/^<question-202-\d+-/', (string) ( $esc_headers['message-id'] ?? '' ) ) && false !== strpos( $esc_msg, 'Why it matters: The team reached the turn limit for this round before it could finish.' ) && false === strpos( $esc_msg, 'Why it matters: max_turns_per_round' ) && false !== strpos( $esc_msg, 'Article: Η μεταβίβαση των S-400' ) );
rq_check( '#502 A escalation email lists article context, work done and choices with outcomes', false !== strpos( $esc_msg, 'Angle: Τι σημαίνει για την Τουρκία και το ΝΑΤΟ' ) && false !== strpos( $esc_msg, 'Story: Συζητήσεις για την πώληση των S-400' ) && false !== strpos( $esc_msg, 'Sources: 3 kept, 2 dropped.' ) && false !== strpos( $esc_msg, 'Turns: 8 of 20 article turns used; 8 of 8 in this round.' ) && false !== strpos( $esc_msg, 'Searches: 2 used in this round.' ) && false !== strpos( $esc_msg, 'Draft: a draft exists.' ) && false !== strpos( $esc_msg, 'Draft excerpt:' ) && false !== strpos( $esc_msg, 'CONTINUE' ) && false !== strpos( $esc_msg, 'WRITE NOW' ) && false !== strpos( $esc_msg, 'STOP' ) && false !== strpos( $esc_msg, 'drop this topic for today' ) );
$esc2_post = 203;
$GLOBALS['POSTS_STORE'][ $esc2_post ] = [ 'ID' => $esc2_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα S-400', 'post_content' => '' ];
$esc2_notice = array_merge( $esc_notice, [
    'code' => 'stuck_or_unsure',
    'message' => 'I cannot verify the pension figure from a public source.',
    'details' => [ 'issues' => [ 'Pension figure unsupported' ], 'open_doubts' => [ 'Which official table?' ] ],
    'post_id' => $esc2_post, 'article_turns' => 2, 'round_turns' => 2,
] );
$q_esc2 = $Q::ask( [
    'post_id' => $esc2_post, 'work_key' => $date . ':s400-2', 'date' => $date, 'topic_key' => 's400-2',
    'question' => $esc2_notice['message'], 'reason' => 'stuck_or_unsure', 'blocking' => false,
    'state' => [ 'orchestrator_notice' => $esc2_notice ],
] );
$esc2_msg = (string) ( $GLOBALS['SENT_EMAILS'][1]['message'] ?? '' );
rq_check( '#502 A stuck_or_unsure maps to plain text, lists ANSWER/WRITE NOW/STOP and no-draft fallback', false !== strpos( $esc2_msg, 'Why it matters: The research team is stuck or unsure how to continue and needs your decision.' ) && false === strpos( $esc2_msg, 'Why it matters: stuck_or_unsure' ) && false !== strpos( $esc2_msg, 'ANSWER:' ) && false !== strpos( $esc2_msg, 'WRITE NOW' ) && false !== strpos( $esc2_msg, 'STOP' ) && false !== strpos( $esc2_msg, 'Draft: no draft saved yet.' ) && false === strpos( $esc2_msg, 'Draft excerpt:' ) );
$esc3_post = 204;
$GLOBALS['POSTS_STORE'][ $esc3_post ] = [ 'ID' => $esc3_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα άγνωστης αιτίας', 'post_content' => '' ];
$esc3_notice = array_merge( $esc2_notice, [ 'code' => 'writer_failed', 'message' => 'The writer role could not produce a valid draft.', 'post_id' => $esc3_post ] );
$Q::ask( [
    'post_id' => $esc3_post, 'work_key' => $date . ':unknown', 'date' => $date, 'topic_key' => 'unknown',
    'question' => $esc3_notice['message'], 'reason' => 'writer_failed', 'blocking' => false,
    'state' => [ 'orchestrator_notice' => $esc3_notice ],
] );
$esc3_msg = (string) ( $GLOBALS['SENT_EMAILS'][2]['message'] ?? '' );
rq_check( '#502 A unknown escalation code becomes a readable sentence', false !== strpos( $esc3_msg, 'Why it matters: The research team stopped: writer failed.' ) && false === strpos( $esc3_msg, 'Why it matters: writer_failed' ) );
$reason_cases = [
    'max_turns_per_article' => 'The team reached the turn limit for this article before it could finish.',
    'max_cost_per_article'  => 'The team reached the estimated cost limit for this article.',
    'max_cost_per_day'      => 'The team reached the estimated cost limit for today.',
    'invalid_plan'          => 'The team returned an invalid plan and needs your decision.',
    'code_checks_failed'    => 'The draft did not pass the team code checks and needs your decision.',
];
$esc4_post = 210;
$GLOBALS['POSTS_STORE'][ $esc4_post ] = [ 'ID' => $esc4_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα χωρίς κωδικό', 'post_content' => '' ];
$Q::ask( [
    'post_id' => $esc4_post, 'work_key' => $date . ':nocode', 'date' => $date, 'topic_key' => 'nocode',
    'question' => 'Stopped for the human editors.', 'reason' => '', 'blocking' => false,
    'state' => [ 'orchestrator_notice' => array_merge( $esc_notice, [ 'code' => 'max_turns_per_round', 'post_id' => $esc4_post ] ) ],
] );
$esc4_msg = (string) ( $GLOBALS['SENT_EMAILS'][ count( $GLOBALS['SENT_EMAILS'] ) - 1 ]['message'] ?? '' );
rq_check( '#502 A missing reason uses the notice code for the plain reason and limit choices', false !== strpos( $esc4_msg, 'Why it matters: The team reached the turn limit for this round before it could finish.' ) && false !== strpos( $esc4_msg, 'CONTINUE' ) && false !== strpos( $esc4_msg, 'STOP' ) );
$reason_pid = 205;
foreach ( $reason_cases as $code => $sentence ) {
    $GLOBALS['POSTS_STORE'][ $reason_pid ] = [ 'ID' => $reason_pid, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα ' . $code, 'post_content' => '' ];
    $reason_notice = array_merge( $esc2_notice, [ 'code' => $code, 'post_id' => $reason_pid ] );
    $Q::ask( [
        'post_id' => $reason_pid, 'work_key' => $date . ':' . $code, 'date' => $date, 'topic_key' => $code,
        'question' => 'Stopped: ' . $code, 'reason' => $code, 'blocking' => false,
        'state' => [ 'orchestrator_notice' => $reason_notice ],
    ] );
    $reason_msg = (string) ( $GLOBALS['SENT_EMAILS'][ count( $GLOBALS['SENT_EMAILS'] ) - 1 ]['message'] ?? '' );
    rq_check( "#502 A escalation code {$code} maps to plain text", false !== strpos( $reason_msg, 'Why it matters: ' . $sentence ) && false === strpos( $reason_msg, 'Why it matters: ' . $code ) );
    $reason_pid++;
}

// Preview suppression and 0 questions in the live pipeline.
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 0 ] );
$queue_openai( [ $plan_ans, $research_ans, $invest_ans, $ask_ans() ] );
$req = $R::sample_work_request();
$req['mode'] = 'team';
$req['post_id'] = 10;
$out = $P::run( $req );
rq_check( 'questions 0 is guidance: Editor ask_human handback creates one request, email and timeout', 'handback' === ( $out['status'] ?? '' ) && 'question' === ( $out['code'] ?? '' ) && 1 === count( $wpdb->tables[ $Q::table() ] ?? [] ) && 1 === count( $GLOBALS['SENT_EMAILS'] ) && 1 === count( $GLOBALS['SCHEDULED_EVENTS'] ) );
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
// 7b. #502 slice B: reply code/Message-ID, strict claim, actions and races.
// ---------------------------------------------------------------------
$O = 'PressHub_AI_Research_Orchestrator';
$rq_audit_text = static function (): string {
    global $wpdb;
    $out = '';
    foreach ( (array) ( $wpdb->tables ?? [] ) as $tname => $trows ) {
        if ( false !== strpos( (string) $tname, 'audit' ) ) { $out .= wp_json_encode( $trows, JSON_UNESCAPED_UNICODE ); }
    }
    return $out;
};
$reset_world( array_merge( [ 'presshub_ai_journalist_team_max_human_questions' => 3 ], $mbx_on ) );
$Q::create_table();
$schema_sql = '';
foreach ( (array) $wpdb->queries as $qq ) { if ( is_string( $qq ) && false !== strpos( $qq, 'CREATE TABLE' ) ) { $schema_sql .= $qq; } }
rq_check( '#502 B DB_VERSION is 1.1.0 and schema carries all seven reply columns plus the hash index', '1.1.0' === $Q::DB_VERSION && false !== strpos( $schema_sql, 'reply_code_hash varchar(64)' ) && false !== strpos( $schema_sql, 'message_id varchar(191)' ) && false !== strpos( $schema_sql, 'reply_user_id bigint(20)' ) && false !== strpos( $schema_sql, 'reply_user_is_approver tinyint(1)' ) && false !== strpos( $schema_sql, 'reply_used_at bigint(20)' ) && false !== strpos( $schema_sql, 'answered_via varchar(20)' ) && false !== strpos( $schema_sql, 'run_action varchar(20)' ) && false !== strpos( $schema_sql, 'KEY reply_code_hash (reply_code_hash)' ) );
$b_post = 230;
$GLOBALS['POSTS_STORE'][ $b_post ] = [ 'ID' => $b_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα απάντησης', 'post_content' => '' ];
$b_q = $Q::ask( [ 'post_id' => $b_post, 'work_key' => $date . ':b', 'date' => $date, 'topic_key' => 'b', 'question' => 'Ποιο είναι το στοιχείο;', 'reason' => 'Λόγος.', 'blocking' => true ] );
$b_id = (int) ( $b_q['id'] ?? 0 );
$b_mail = $GLOBALS['SENT_EMAILS'][0] ?? [];
$b_headers = $mail_headers( $b_mail );
$b_msg = (string) ( $b_mail['message'] ?? '' );
$b_row = $Q::get_question( $b_id );
$b_code = '';
preg_match( '/Reply code:\s*([A-F0-9]{12})\b/', $b_msg, $bm );
$b_code = (string) ( $bm[1] ?? '' );
rq_check( '#502 B ordinary question email names ANSWER/COMMENTS and a real 12-hex code in subject suffix and reply headers', '' !== $b_code && false !== strpos( (string) ( $b_mail['subject'] ?? '' ), '[reply-code: ' . $b_code . ']' ) && false !== strpos( $b_msg, 'ANSWER: <your answer>' ) && false !== strpos( $b_msg, 'COMMENTS: <your guidance>' ) && false !== strpos( $b_msg, 'Reply to this email (plain text; keep the reply code)' ) && 'approvals@example.test' === ( $b_headers['reply-to'] ?? '' ) && '<' . (string) ( $b_row['message_id'] ?? '' ) . '>' === ( $b_headers['message-id'] ?? '' ) );
rq_check( '#502 B reply code/message id/recipient persisted hashed only; raw code not in the row', '' !== $b_row['message_id'] && 1 === preg_match( '/^question-230-' . $b_id . '-[a-f0-9]+@/', $b_row['message_id'] ) && hash( 'sha256', $b_code ) === ( $b_row['reply_code_hash'] ?? '' ) && 9 === (int) $b_row['reply_user_id'] && 0 === (int) $b_row['reply_user_is_approver'] && 0 === (int) $b_row['reply_used_at'] && false === strpos( (string) ( $b_row['state'] ?? '' ), $b_code ) && false === strpos( wp_json_encode( $b_row, JSON_UNESCAPED_UNICODE ), $b_code ) );
rq_check( '#502 B find_by_reply_code resolves the hashed code uniquely', 1 === count( $Q::find_by_reply_code( $b_code ) ) && 0 === count( $Q::find_by_reply_code( '000000000000' ) ) );
// Resend invalidates the old code and Message-ID.
$b_old_mid = (string) $b_row['message_id'];
$Q::notify_email( $b_id );
$b_mail2 = $GLOBALS['SENT_EMAILS'][1] ?? [];
preg_match( '/Reply code:\s*([A-F0-9]{12})\b/', (string) ( $b_mail2['message'] ?? '' ), $bm2 );
$b_code2 = (string) ( $bm2[1] ?? '' );
$b_row2 = $Q::get_question( $b_id );
rq_check( '#502 B resend generates a fresh code/Message-ID and invalidates the old ones', '' !== $b_code2 && $b_code2 !== $b_code && $b_row2['message_id'] !== $b_old_mid && hash( 'sha256', $b_code2 ) === $b_row2['reply_code_hash'] && 0 === count( $Q::find_by_reply_code( $b_code ) ) && 1 === count( $Q::find_by_reply_code( $b_code2 ) ) && 0 === (int) $b_row2['reply_used_at'] );
// wp_mail failure clears stored reply credentials; a later resend starts fresh.
$reset_world( array_merge( [ 'presshub_ai_journalist_team_max_human_questions' => 3 ], $mbx_on ) );
$mf_post = 234;
$GLOBALS['POSTS_STORE'][ $mf_post ] = [ 'ID' => $mf_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Αποτυχία αποστολής', 'post_content' => '' ];
$mf_q = $Q::ask( [ 'post_id' => $mf_post, 'work_key' => $date . ':mf', 'date' => $date, 'topic_key' => 'mf', 'question' => 'Αποστολή;', 'reason' => 'Λόγος.', 'blocking' => true ] );
$mf_id = (int) ( $mf_q['id'] ?? 0 );
$mf_first_row = $Q::get_question( $mf_id );
preg_match( '/Reply code:\s*([A-F0-9]{12})\b/', (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' ), $mfm );
$mf_first_code = (string) ( $mfm[1] ?? '' );
$GLOBALS['MOCK_WP_MAIL_CB'] = static function () { return false; };
$mf_resend = $Q::notify_email( $mf_id );
$GLOBALS['MOCK_WP_MAIL_CB'] = null;
$mf_fail_row = $Q::get_question( $mf_id );
$mf_fail_ok = '' !== $mf_first_code && false === $mf_resend && '' === $mf_fail_row['reply_code_hash'] && '' === $mf_fail_row['message_id'] && 0 === count( $Q::find_by_reply_code( $mf_first_code ) );
$mf_old_mid = (string) $mf_first_row['message_id'];
$mf_ok = $Q::notify_email( $mf_id );
$mf_mails = (array) $GLOBALS['SENT_EMAILS'];
$mf_last_mail = end( $mf_mails );
preg_match( '/Reply code:\s*([A-F0-9]{12})\b/', (string) ( $mf_last_mail['message'] ?? '' ), $mfm2 );
$mf_new_code = (string) ( $mfm2[1] ?? '' );
$mf_new_row = $Q::get_question( $mf_id );
rq_check( '#502 B wp_mail failure clears stored code/message id; a later resend starts fresh', $mf_fail_ok && $mf_ok && '' !== $mf_new_code && $mf_new_code !== $mf_first_code && hash( 'sha256', $mf_new_code ) === $mf_new_row['reply_code_hash'] && '' !== $mf_new_row['message_id'] && $mf_new_row['message_id'] !== $mf_old_mid && 1 === count( $Q::find_by_reply_code( $mf_new_code ) ) && 0 === count( $Q::find_by_reply_code( $mf_first_code ) ) );
// Resend on a closed question has no code/headers and clears stored credentials.
$reset_world( array_merge( [ 'presshub_ai_journalist_team_max_human_questions' => 3 ], $mbx_on ) );
$cl_post = 235;
$GLOBALS['POSTS_STORE'][ $cl_post ] = [ 'ID' => $cl_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Κλειστή ερώτηση', 'post_content' => '' ];
$cl_q = $Q::ask( [ 'post_id' => $cl_post, 'work_key' => $date . ':cl', 'date' => $date, 'topic_key' => 'cl', 'question' => 'Κλειστή;', 'reason' => 'Λόγος.', 'blocking' => true ] );
$cl_id = (int) ( $cl_q['id'] ?? 0 );
preg_match( '/Reply code:\s*([A-F0-9]{12})\b/', (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' ), $clm );
$cl_code = (string) ( $clm[1] ?? '' );
$cl_close = $Q::respond( $cl_id, 'Κλείνει.', false, '', 9 );
$cl_closed = $Q::get_question( $cl_id );
$GLOBALS['SENT_EMAILS'] = [];
$cl_resend = $Q::notify_email( $cl_id );
$cl_mail = $GLOBALS['SENT_EMAILS'][0] ?? [];
$cl_headers = $mail_headers( $cl_mail );
$cl_after = $Q::get_question( $cl_id );
rq_check( '#502 B resend on a closed question sends no code, Reply-To or Message-ID and clears stored credentials', ! is_wp_error( $cl_close ) && 'answered' === ( $cl_closed['status'] ?? '' ) && $cl_resend && ! isset( $cl_headers['reply-to'] ) && ! isset( $cl_headers['message-id'] ) && false === strpos( (string) ( $cl_mail['message'] ?? '' ), 'Reply code:' ) && '' === $cl_after['reply_code_hash'] && '' === $cl_after['message_id'] && 0 === count( $Q::find_by_reply_code( $cl_code ) ) );
// Non-user fallback gets no code/headers; WordPress link only.
$reset_world( array_merge( [ 'presshub_ai_journalist_team_max_human_questions' => 3, 'presshub_ai_qa_editor_email' => 'qa-editor@example.test' ], $mbx_on ) );
$GLOBALS['MOCK_USERS'] = [];
$nb_post = 231;
$GLOBALS['POSTS_STORE'][ $nb_post ] = [ 'ID' => $nb_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Χωρίς χρήστη', 'post_content' => '' ];
$nb_q = $Q::ask( [ 'post_id' => $nb_post, 'work_key' => $date . ':nb', 'date' => $date, 'topic_key' => 'nb', 'question' => 'Ερώτηση;', 'reason' => 'Λόγος.', 'blocking' => true ] );
$nb_row = $Q::get_question( (int) ( $nb_q['id'] ?? 0 ) );
$nb_headers = $mail_headers( $GLOBALS['SENT_EMAILS'][0] ?? [] );
rq_check( '#502 B non-user fallback gets no reply code, Reply-To or Message-ID; WordPress link remains', ! isset( $nb_headers['reply-to'] ) && ! isset( $nb_headers['message-id'] ) && '' === (string) $nb_row['reply_code_hash'] && '' === (string) $nb_row['message_id'] && false === strpos( (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' ), 'Reply code:' ) && false !== strpos( (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' ), 'post.php?post=231' ) );
// Cost-limit escalation: STOP only + cost-cap reason.
$reset_world( array_merge( [ 'presshub_ai_journalist_team_max_human_questions' => 3 ], $mbx_on ) );
$cost_post = 232;
$GLOBALS['POSTS_STORE'][ $cost_post ] = [ 'ID' => $cost_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα κόστους', 'post_content' => '' ];
$cost_notice = [ 'code' => 'max_cost_per_day', 'message' => 'Cost limit.', 'details' => [], 'post_id' => $cost_post, 'date' => $date, 'round' => 1, 'article_turns' => 2, 'round_turns' => 2, 'cost_article_usd' => 9, 'cost_day_usd' => 9, 'limits' => [ 'max_turns_per_article' => 20, 'max_turns_per_round' => 8, 'max_cost_per_article' => 10, 'max_cost_per_day' => 10 ], 'created_at' => gmdate( 'Y-m-d H:i:s' ) ];
$Q::ask( [ 'post_id' => $cost_post, 'work_key' => $date . ':cost', 'date' => $date, 'topic_key' => 'cost', 'question' => 'Cost stop.', 'reason' => 'max_cost_per_day', 'blocking' => false, 'state' => [ 'orchestrator_notice' => $cost_notice ] ] );
$cost_msg = (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' );
rq_check( '#502 B cost-limit escalation offers STOP only and says email cannot raise cost caps', false !== strpos( $cost_msg, '- STOP — drop this topic for today; cost limits are not raised by email' ) && false === strpos( $cost_msg, 'CONTINUE' ) && false === strpos( $cost_msg, 'WRITE NOW' ) && false !== strpos( $cost_msg, 'Why it matters: The team reached the estimated cost limit for today. Cost limits are not raised by email; raise the limit in Settings to continue later.' ) );
$stuck_post = 233;
$GLOBALS['POSTS_STORE'][ $stuck_post ] = [ 'ID' => $stuck_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα κόλλησης', 'post_content' => '' ];
$Q::ask( [ 'post_id' => $stuck_post, 'work_key' => $date . ':stuck', 'date' => $date, 'topic_key' => 'stuck', 'question' => 'Stuck.', 'reason' => 'stuck_or_unsure', 'blocking' => false, 'state' => [ 'orchestrator_notice' => array_merge( $cost_notice, [ 'code' => 'stuck_or_unsure', 'post_id' => $stuck_post ] ) ] ] );
$stuck_msg = (string) ( $GLOBALS['SENT_EMAILS'][1]['message'] ?? '' );
rq_check( '#502 B non-limit escalation lists ANSWER/COMMENTS/WRITE NOW/STOP', false !== strpos( $stuck_msg, 'ANSWER: <your guidance>' ) && false !== strpos( $stuck_msg, 'COMMENTS: <your guidance>' ) && false !== strpos( $stuck_msg, 'WRITE NOW' ) && false !== strpos( $stuck_msg, 'STOP' ) );

// Strict claim/expiry/stale/replay and topic action wiring.
$reset_world( array_merge( [ 'presshub_ai_journalist_team_max_human_questions' => 3 ], $mbx_on ) );
$email_post = 240;
$GLOBALS['POSTS_STORE'][ $email_post ] = [ 'ID' => $email_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα email', 'post_content' => '' ];
$email_q = $Q::ask( [ 'post_id' => $email_post, 'work_key' => $date . ':email', 'date' => $date, 'topic_key' => 'email', 'question' => 'Απάντηση;', 'reason' => 'Λόγος.', 'blocking' => true ] );
$email_id = (int) ( $email_q['id'] ?? 0 );
$seed_state( $date, [ 'post_id' => $email_post, 'status' => 'waiting_question', 'question_id' => $email_id, 'path' => 'orchestrator' ] );
$exp_row = $Q::get_question( $email_id );
$Q::set_now( (int) $exp_row['expires_at'] + 10 );
$exp_res = $Q::respond( $email_id, 'Απάντηση', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'answer' ] );
$exp_after = $Q::get_question( $email_id );
rq_check( '#502 B strict reply after deadline is rejected with no late answer or code consumption', is_wp_error( $exp_res ) && 'question_reply_expired' === $exp_res->get_error_code() && 'pending' === $exp_after['status'] && 0 === (int) $exp_after['reply_used_at'] && '' === (string) $exp_after['late_answer'] );
$Q::set_now( null );
$seed_state( $date, [ 'post_id' => $email_post, 'status' => 'failed', 'question_id' => $email_id, 'path' => 'orchestrator' ] );
$stale_res = $Q::respond( $email_id, 'Απάντηση', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'answer' ] );
$stale_after = $Q::get_question( $email_id );
rq_check( '#502 B stale topic rejects before claiming and leaves reply_used_at at 0', is_wp_error( $stale_res ) && 'question_stale' === $stale_res->get_error_code() && 'pending' === $stale_after['status'] && 0 === (int) $stale_after['reply_used_at'] );
$seed_state( $date, [ 'post_id' => $email_post, 'status' => 'waiting_question', 'question_id' => $email_id, 'resume_question_id' => $email_id + 50, 'path' => 'orchestrator' ] );
$resume_res = $Q::respond( $email_id, 'Απάντηση', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'answer' ] );
$resume_after = $Q::get_question( $email_id );
rq_check( '#502 B waiting topic with another resume_question_id rejects as stale before claim', is_wp_error( $resume_res ) && 'question_stale' === $resume_res->get_error_code() && 'pending' === $resume_after['status'] && 0 === (int) $resume_after['reply_used_at'] );
$seed_state( $date, [ 'post_id' => $email_post, 'status' => 'waiting_question', 'question_id' => $email_id, 'path' => 'orchestrator' ] );
$GLOBALS['SCHEDULED_EVENTS'] = [];
$ok_res = $Q::respond( $email_id, 'Ισχύει.', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'answer' ] );
$ok_row = $Q::get_question( $email_id );
$ok_run = $RA::get_run_state( $date );
rq_check( '#502 B strict answer claims once, records via/action and resumes the waiting topic', ! is_wp_error( $ok_res ) && 'answered' === $ok_row['status'] && 0 < (int) $ok_row['reply_used_at'] && 'email' === $ok_row['answered_via'] && 'answer' === $ok_row['run_action'] && 'pending' === ( $ok_run['topics'][0]['status'] ?? '' ) && 'answer' === ( $ok_run['topics'][0]['resume_action'] ?? '' ) && $email_id === (int) ( $ok_run['topics'][0]['resume_question_id'] ?? 0 ) && 1 === count( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) { return PressHub_AI_Research_Articles::STEP_HOOK === ( $e['hook'] ?? '' ); } ) ) );
$rep_res = $Q::respond( $email_id, 'Δεύτερη απάντηση', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'answer' ] );
rq_check( '#502 B replay is rejected as used and does not overwrite the answer', is_wp_error( $rep_res ) && 'question_reply_used' === $rep_res->get_error_code() && 'Ισχύει.' === ( $Q::get_question( $email_id )['answer'] ?? '' ) );
rq_check( '#502 B timeout after an email claim is a no-op', false === $Q::handle_timeout( $email_id ) && 'answered' === ( $Q::get_question( $email_id )['status'] ?? '' ) );
// Timeout wins the race: strict reply is rejected expired and stores no late answer.
$race_post = 241;
$GLOBALS['POSTS_STORE'][ $race_post ] = [ 'ID' => $race_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα κούρσας', 'post_content' => '' ];
$race_q = $Q::ask( [ 'post_id' => $race_post, 'work_key' => $date . ':race', 'date' => $date, 'topic_key' => 'race', 'question' => 'Κούρσα;', 'reason' => 'Λόγος.', 'blocking' => true ] );
$race_id = (int) ( $race_q['id'] ?? 0 );
$seed_state( $date, [ 'post_id' => $race_post, 'status' => 'waiting_question', 'question_id' => $race_id, 'path' => 'orchestrator' ] );
$race_row = $Q::get_question( $race_id );
$Q::set_now( (int) $race_row['expires_at'] + 5 );
$Q::handle_timeout( $race_id );
$race_res = $Q::respond( $race_id, 'Άργησε', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'answer', 'now' => (int) $race_row['expires_at'] + 6 ] );
$Q::set_now( null );
$race_after = $Q::get_question( $race_id );
rq_check( '#502 B timeout-wins race rejects the reply as expired with no late answer', is_wp_error( $race_res ) && 'question_reply_expired' === $race_res->get_error_code() && 'expired' === $race_after['status'] && '' === (string) $race_after['late_answer'] && 0 === (int) $race_after['reply_used_at'] );
// Save failure after strict claim: log/audit ERROR, keep the code consumed (no replay).
$reset_world( array_merge( [ 'presshub_ai_journalist_team_max_human_questions' => 3 ], $mbx_on ) );
$sf_post = 242;
$GLOBALS['POSTS_STORE'][ $sf_post ] = [ 'ID' => $sf_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα αποτυχίας αποθήκευσης', 'post_content' => '' ];
$sf_q = $Q::ask( [ 'post_id' => $sf_post, 'work_key' => $date . ':sf', 'date' => $date, 'topic_key' => 'sf', 'question' => 'Αποθήκευση;', 'reason' => 'Λόγος.', 'blocking' => true ] );
$sf_id = (int) ( $sf_q['id'] ?? 0 );
$seed_state( $date, [ 'post_id' => $sf_post, 'status' => 'waiting_question', 'question_id' => $sf_id, 'path' => 'orchestrator' ] );
$sf_log = sys_get_temp_dir() . '/presshub-rq-save-' . uniqid() . '.log';
PressHub_AI_Logger::set_log_file_path( $sf_log );
$GLOBALS['UPDATE_OPTION_FAIL_KEYS'] = [ $RA::RUN_PREFIX . $date ];
$sf_res = $Q::respond( $sf_id, 'Απάντηση με αποτυχία αποθήκευσης', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'answer' ] );
unset( $GLOBALS['UPDATE_OPTION_FAIL_KEYS'] );
PressHub_AI_Logger::set_log_file_path( null );
$sf_row = $Q::get_question( $sf_id );
$sf_run = $RA::get_run_state( $date );
$sf_audit = $rq_audit_text();
$sf_log_text = is_readable( $sf_log ) ? (string) file_get_contents( $sf_log ) : '';
@unlink( $sf_log );
$sf_replay = $Q::respond( $sf_id, 'Δεύτερη απάντηση', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'answer' ] );
rq_check( '#502 B run-save failure after strict claim logs/audits ERROR and leaves the code consumed (no replay)', ! is_wp_error( $sf_res ) && 'answered' === $sf_row['status'] && 0 < (int) $sf_row['reply_used_at'] && 'waiting_question' === ( $sf_run['topics'][0]['status'] ?? '' ) && false !== strpos( $sf_audit, 'journalist_question_run_save_failed' ) && false !== strpos( $sf_log_text, '[ERROR]' ) && is_wp_error( $sf_replay ) && 'question_reply_used' === $sf_replay->get_error_code() );
// CONTINUE grants one bounded extra round and persists extra_turns.
$cont_post = 250;
$GLOBALS['POSTS_STORE'][ $cont_post ] = [ 'ID' => $cont_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα CONTINUE', 'post_content' => '' ];
update_post_meta( $cont_post, '_presshub_research_orchestrator_usage', [ 'article_turns' => 8, 'round' => 1, 'round_turns' => 8, 'round_searches' => 2, 'extra_turns' => 0, 'cost_article_usd' => 0.12 ] );
$cont_notice = array_merge( $cost_notice, [ 'code' => 'max_turns_per_round', 'post_id' => $cont_post, 'round' => 1, 'article_turns' => 8, 'round_turns' => 8 ] );
$cont_q = $Q::ask( [ 'post_id' => $cont_post, 'work_key' => $date . ':cont', 'date' => $date, 'topic_key' => 'cont', 'question' => 'Contin?', 'reason' => 'max_turns_per_round', 'blocking' => false, 'state' => [ 'orchestrator_notice' => $cont_notice ] ] );
$cont_id = (int) ( $cont_q['id'] ?? 0 );
$seed_state( $date, [ 'post_id' => $cont_post, 'status' => 'waiting_question', 'question_id' => $cont_id, 'path' => 'orchestrator', 'round' => 1 ] );
$GLOBALS['SCHEDULED_EVENTS'] = [];
$cont_res = $Q::respond( $cont_id, 'CONTINUE', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'continue' ] );
$cont_row = $Q::get_question( $cont_id );
$cont_run = $RA::get_run_state( $date );
$cont_limits = $O::limits();
$cont_usage = $O::usage( $cont_post, $date, 2 );
rq_check( '#502 B CONTINUE authorizes one extra round and stores extra_turns/round reset', ! is_wp_error( $cont_res ) && 'answered' === $cont_row['status'] && 'CONTINUE' === $cont_row['answer'] && 'continue' === $cont_row['run_action'] && 'pending' === ( $cont_run['topics'][0]['status'] ?? '' ) && 'continue' === ( $cont_run['topics'][0]['resume_action'] ?? '' ) && 2 === (int) ( $cont_run['topics'][0]['round'] ?? 0 ) && (int) $cont_usage['extra_turns'] === max( 0, (int) $cont_limits['max_turns_per_round'] ) && 0 === (int) $cont_usage['round_turns'] && 0 === (int) $cont_usage['round_searches'] && 8 === (int) $cont_usage['article_turns'] && 1 === count( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) { return PressHub_AI_Research_Articles::STEP_HOOK === ( $e['hook'] ?? '' ); } ) ) );
// WRITE NOW.
$write_post = 251;
$GLOBALS['POSTS_STORE'][ $write_post ] = [ 'ID' => $write_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα WRITE NOW', 'post_content' => '' ];
$write_notice = array_merge( $cost_notice, [ 'code' => 'stuck_or_unsure', 'post_id' => $write_post ] );
$write_q = $Q::ask( [ 'post_id' => $write_post, 'work_key' => $date . ':write', 'date' => $date, 'topic_key' => 'write', 'question' => 'Write?', 'reason' => 'stuck_or_unsure', 'blocking' => false, 'state' => [ 'orchestrator_notice' => $write_notice ] ] );
$write_id = (int) ( $write_q['id'] ?? 0 );
$seed_state( $date, [ 'post_id' => $write_post, 'status' => 'waiting_question', 'question_id' => $write_id, 'path' => 'orchestrator' ] );
$write_res = $Q::respond( $write_id, 'WRITE NOW', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'write_now' ] );
$write_row = $Q::get_question( $write_id );
$write_run = $RA::get_run_state( $date );
rq_check( '#502 B WRITE NOW marks topic pending with resume_action write_now', ! is_wp_error( $write_res ) && 'answered' === $write_row['status'] && 'WRITE NOW' === $write_row['answer'] && 'write_now' === $write_row['run_action'] && 'pending' === ( $write_run['topics'][0]['status'] ?? '' ) && 'write_now' === ( $write_run['topics'][0]['resume_action'] ?? '' ) );
// STOP drops the topic with no step.
$stop_post = 252;
$GLOBALS['POSTS_STORE'][ $stop_post ] = [ 'ID' => $stop_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα STOP', 'post_content' => '' ];
$stop_notice = array_merge( $cost_notice, [ 'code' => 'stuck_or_unsure', 'post_id' => $stop_post ] );
$stop_q = $Q::ask( [ 'post_id' => $stop_post, 'work_key' => $date . ':stop', 'date' => $date, 'topic_key' => 'stop', 'question' => 'Stop?', 'reason' => 'stuck_or_unsure', 'blocking' => false, 'state' => [ 'orchestrator_notice' => $stop_notice ] ] );
$stop_id = (int) ( $stop_q['id'] ?? 0 );
$seed_state( $date, [ 'post_id' => $stop_post, 'status' => 'waiting_question', 'question_id' => $stop_id, 'path' => 'orchestrator' ] );
$GLOBALS['SCHEDULED_EVENTS'] = [];
$stop_res = $Q::respond( $stop_id, '', true, 'STOP: drop this topic', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'stop' ] );
$stop_row = $Q::get_question( $stop_id );
$stop_run = $RA::get_run_state( $date );
rq_check( '#502 B STOP drops the topic/run with no step event and records the decline', ! is_wp_error( $stop_res ) && 'declined' === $stop_row['status'] && false !== strpos( (string) $stop_row['decline_reason'], 'STOP' ) && 'stop' === $stop_row['run_action'] && 'dropped' === ( $stop_run['topics'][0]['status'] ?? '' ) && false !== strpos( (string) ( $stop_run['topics'][0]['dropped_reason'] ?? '' ), 'STOP' ) && 'done' === ( $stop_run['status'] ?? '' ) && 0 === count( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) { return PressHub_AI_Research_Articles::STEP_HOOK === ( $e['hook'] ?? '' ); } ) ) );
// Cost-limit CONTINUE rejected before claim.
$cc_post = 253;
$GLOBALS['POSTS_STORE'][ $cc_post ] = [ 'ID' => $cc_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα ορίου κόστους', 'post_content' => '' ];
$cc_notice = array_merge( $cost_notice, [ 'post_id' => $cc_post ] );
$cc_q = $Q::ask( [ 'post_id' => $cc_post, 'work_key' => $date . ':cc', 'date' => $date, 'topic_key' => 'cc', 'question' => 'Cost?', 'reason' => 'max_cost_per_day', 'blocking' => false, 'state' => [ 'orchestrator_notice' => $cc_notice ] ] );
$cc_id = (int) ( $cc_q['id'] ?? 0 );
$seed_state( $date, [ 'post_id' => $cc_post, 'status' => 'waiting_question', 'question_id' => $cc_id, 'path' => 'orchestrator' ] );
$cc_res = $Q::respond( $cc_id, 'CONTINUE', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'continue' ] );
$cc_row = $Q::get_question( $cc_id );
rq_check( '#502 B cost-limit CONTINUE is rejected with no claim', is_wp_error( $cc_res ) && 'question_marker_invalid' === $cc_res->get_error_code() && 'pending' === $cc_row['status'] && 0 === (int) $cc_row['reply_used_at'] );
// reset_round_budget clears stale extra_turns while keeping article/cost totals.
update_post_meta( $cont_post, '_presshub_research_orchestrator_usage', [ 'article_turns' => 9, 'round' => 2, 'round_turns' => 3, 'round_searches' => 2, 'extra_turns' => 8, 'extra_round_turns' => 4, 'cost_article_usd' => 0.5 ] );
$O::reset_round_budget( $cont_post, $date );
$reset_u = $O::usage( $cont_post, $date, 1 );
rq_check( '#502 B reset_round_budget clears extra_turns/round counters and keeps article/cost totals', 9 === (int) $reset_u['article_turns'] && 1 === (int) $reset_u['round'] && 0 === (int) $reset_u['round_turns'] && 0 === (int) $reset_u['round_searches'] && 0 === (int) $reset_u['extra_turns'] && 0 === (int) $reset_u['extra_round_turns'] && 0.5 === (float) $reset_u['cost_article_usd'] );

// Screen UI + forwarding + 2× cap on turn-limit escalations (regression for post #3976).
$reset_world( [
    'presshub_ai_research_approvers'                          => [ 9, 10 ],
    'presshub_ai_research_orchestrator_max_turns_per_article' => 8,
    'presshub_ai_research_orchestrator_max_turns_per_round'   => 8,
] );
$GLOBALS['MOCK_USERS'][10] = (object) [
    'ID' => 10, 'user_email' => 'other@example.test', 'display_name' => 'Other Editor',
    'roles' => [ 'editor' ],
    'allcaps' => [ 'read' => true, 'edit_posts' => true, PressHub_Capabilities::briefing() => true ],
];
$scr_post = 260;
$GLOBALS['POSTS_STORE'][ $scr_post ] = [ 'ID' => $scr_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα οθόνης 2x', 'post_content' => '' ];
update_post_meta( $scr_post, '_presshub_research_orchestrator_usage', [ 'article_turns' => 8, 'round' => 1, 'round_turns' => 8, 'round_searches' => 2, 'extra_turns' => 0, 'extra_round_turns' => 0, 'cost_article_usd' => 0.1 ] );
$scr_notice = array_merge( $cost_notice, [ 'code' => 'max_turns_per_round', 'post_id' => $scr_post, 'round' => 1, 'article_turns' => 8, 'round_turns' => 8, 'limits' => [ 'max_turns_per_article' => 8, 'max_turns_per_round' => 8, 'round_max_searches' => 2 ] ] );
$scr_q = $Q::ask( [ 'post_id' => $scr_post, 'work_key' => $date . ':scr', 'date' => $date, 'topic_key' => 'scr', 'question' => 'Turn limit reached.', 'reason' => 'max_turns_per_round', 'blocking' => false, 'state' => [ 'orchestrator_notice' => $scr_notice ] ] );
$scr_id = (int) ( $scr_q['id'] ?? 0 );
$seed_state( $date, [ 'post_id' => $scr_post, 'status' => 'waiting_question', 'question_id' => $scr_id, 'path' => 'orchestrator', 'round' => 1 ] );
$scr_html = $Q::render_hub_section( $date );
rq_check( 'turn-limit screen form renders continue, write_now, and stop buttons when under 2x', false !== strpos( $scr_html, 'name="run_action" value="continue"' ) && false !== strpos( $scr_html, 'name="run_action" value="write_now"' ) && false !== strpos( $scr_html, 'name="run_action" value="stop"' ) );
$GLOBALS['SENT_EMAILS'] = [];
$scr_res = $Q::respond( $scr_id, 'CONTINUE', false, '', 9, [ 'via' => 'screen', 'action' => 'continue' ] );
$scr_fwd_tos = array_column( $GLOBALS['SENT_EMAILS'], 'to' );
$scr_usage = $O::usage( $scr_post, $date, 2 );
rq_check( 'screen continue grants extra turns up to 2x and forwards answer to all editors', ! is_wp_error( $scr_res ) && 8 === (int) $scr_usage['extra_turns'] && in_array( 'qa-editor@example.test', $scr_fwd_tos, true ) && in_array( 'other@example.test', $scr_fwd_tos, true ) );
// Once 2× article turns are reached, continue is removed from allowed actions/HTML and refused cleanly.
update_post_meta( $scr_post, '_presshub_research_orchestrator_usage', [ 'article_turns' => 16, 'round' => 2, 'round_turns' => 8, 'round_searches' => 2, 'extra_turns' => 8, 'extra_round_turns' => 0, 'cost_article_usd' => 0.2 ] );
$scr_q2 = $Q::ask( [ 'post_id' => $scr_post, 'work_key' => $date . ':scr2', 'date' => $date, 'topic_key' => 'scr', 'question' => 'Maxed out.', 'reason' => 'max_turns_per_round', 'blocking' => false, 'state' => [ 'orchestrator_notice' => array_merge( $scr_notice, [ 'round' => 2, 'article_turns' => 16, 'round_turns' => 8 ] ) ] ] );
$scr_id2 = (int) ( $scr_q2['id'] ?? 0 );
$seed_state( $date, [ 'post_id' => $scr_post, 'status' => 'waiting_question', 'question_id' => $scr_id2, 'path' => 'orchestrator', 'round' => 2 ] );
$scr_html2 = $Q::render_hub_section( $date );
$scr_max_res = $Q::respond( $scr_id2, 'CONTINUE', false, '', 9, [ 'via' => 'screen', 'action' => 'continue' ] );
rq_check( 'at 2x max turns continue is omitted from allowed actions/screen form and refused', [ 'write_now', 'stop' ] === $Q::allowed_reply_actions( $scr_q2 ) && false === strpos( $scr_html2, 'name="run_action" value="continue"' ) && false !== strpos( $scr_html2, 'name="run_action" value="write_now"' ) && is_wp_error( $scr_max_res ) && 'question_turn_limit_maxed' === $scr_max_res->get_error_code() );

// #502 B migration: a 1.0 row survives the 1.1 upgrade with defaults for the new columns.
$reset_world( array_merge( [ 'presshub_ai_journalist_team_max_human_questions' => 3 ], $mbx_on ) );
$legacy_table = $Q::table();
$legacy_row = [
    'id' => 1, 'post_id' => 5, 'work_key' => $date . ':legacy', 'date' => $date, 'topic_key' => 'legacy',
    'question' => 'Legacy question', 'reason' => 'Legacy reason', 'blocking' => 1, 'choices' => '[]',
    'evidence_summary' => '', 'source_links' => '[]', 'draft_version' => 0, 'status' => 'pending',
    'answer' => '', 'decline_reason' => '', 'answered_by' => 0, 'answered_at' => 0, 'expires_at' => time() + 3600,
    'state' => '', 'contributions' => '[]', 'late_answer' => '', 'late_by' => 0, 'late_at' => 0,
    'email_sent' => 0, 'email_error' => '', 'created_at' => 1, 'updated_at' => 1,
];
$wpdb->tables[ $legacy_table ] = [ $legacy_row ];
$wpdb->tables['posts'] = [];
update_option( $Q::DB_OPTION, '1.0.0', false );
$legacy_after = $Q::get_question( 1 );
rq_check( '#502 B 1.0 row survives the 1.1 schema upgrade with empty/zero new reply fields', '1.1.0' === (string) get_option( $Q::DB_OPTION, '' ) && is_array( $legacy_after ) && 'Legacy question' === ( $legacy_after['question'] ?? '' ) && '' === (string) ( $legacy_after['reply_code_hash'] ?? 'x' ) && '' === (string) ( $legacy_after['message_id'] ?? 'x' ) && 0 === (int) ( $legacy_after['reply_user_id'] ?? -1 ) && 0 === (int) ( $legacy_after['reply_user_is_approver'] ?? -1 ) && 0 === (int) ( $legacy_after['reply_used_at'] ?? -1 ) && '' === (string) ( $legacy_after['answered_via'] ?? 'x' ) && '' === (string) ( $legacy_after['run_action'] ?? 'x' ) );
// The migrated 1.0 row supports reply-code lookup and a strict claim.
$GLOBALS['POSTS_STORE'][5] = [ 'ID' => 5, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Legacy article', 'post_content' => '' ];
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9 ];
$seed_state( $date, [ 'post_id' => 5, 'status' => 'waiting_question', 'question_id' => 1, 'topic_key' => 'legacy', 'slug' => 'legacy', 'path' => 'orchestrator' ] );
$GLOBALS['SENT_EMAILS'] = [];
$legacy_mail_sent = $Q::notify_email( 1 );
$legacy_mail = $GLOBALS['SENT_EMAILS'][0] ?? [];
preg_match( '/Reply code:\s*([A-F0-9]{12})\b/', (string) ( $legacy_mail['message'] ?? '' ), $lm );
$legacy_code = (string) ( $lm[1] ?? '' );
$legacy_lookup = $Q::find_by_reply_code( $legacy_code );
$legacy_claim = $Q::respond( 1, 'Legacy answered', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'answer' ] );
$legacy_claimed = $Q::get_question( 1 );
rq_check( '#502 B migrated 1.0 row supports reply-code lookup and strict claim after upgrade', $legacy_mail_sent && '' !== $legacy_code && 1 === count( $legacy_lookup ) && 1 === (int) ( $legacy_lookup[0]['id'] ?? 0 ) && ! is_wp_error( $legacy_claim ) && 'answered' === ( $legacy_claimed['status'] ?? '' ) && 'Legacy answered' === ( $legacy_claimed['answer'] ?? '' ) && 0 < (int) ( $legacy_claimed['reply_used_at'] ?? 0 ) && 'email' === ( $legacy_claimed['answered_via'] ?? '' ) );
unset( $wpdb->tables['posts'] );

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
