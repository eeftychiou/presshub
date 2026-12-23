<?php
/**
 * #451 (#428 slice 6): approval by email reply through a separate approval
 * mailbox login. Red-first acceptance test.
 */

if ( ! function_exists( 'wp_safe_redirect' ) ) { function wp_safe_redirect( $location, $status = 302 ) { throw new RuntimeException( 'wp_safe_redirect: ' . (string) $location ); } }
if ( ! function_exists( 'delete_post_meta' ) ) { function delete_post_meta( $post_id, $key, $value = '' ) { unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] ); return true; } }
if ( ! function_exists( 'add_meta_box' ) ) { function add_meta_box( $id, $title, $callback, $screen = null, $context = 'advanced', $priority = 'default' ) { $GLOBALS['META_BOXES'][ $id ] = [ 'title' => $title, 'callback' => $callback ]; } }
if ( ! function_exists( 'get_users' ) ) { function get_users( $args = [] ) { return array_values( array_filter( (array) ( $GLOBALS['MOCK_USERS'] ?? [] ), static function ( $u ) { return ! empty( $u->ID ); } ) ); } }
if ( ! function_exists( 'user_can' ) ) {
    function user_can( $user_id, $cap ) { $u = $GLOBALS['MOCK_USERS'][ (int) $user_id ] ?? null; return $u && ( ! empty( $u->allcaps[ $cap ] ) || in_array( $cap, (array) ( $u->caps ?? [] ), true ) ); }
}
require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
if ( ! function_exists( 'set_url_scheme' ) ) { function set_url_scheme( $url, $scheme = null ) { return 'https' === $scheme ? preg_replace( '#^http://#i', 'https://', (string) $url ) : (string) $url; } }
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
add_filter( 'presshub_ai_cost_prices', static function ( $prices ) {
    $prices['text']['gpt-4o'] = [ 'in' => 2.50, 'out' => 10.00, 'cache' => 1.25 ];
    return $prices;
} );
PressHub_AI_Cost_Estimator::reset();

require_once __DIR__ . '/settings-sections-helper.php';

$failures = 0;
$checks   = 0;
function am_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) { $failures++; echo "  FAIL: {$label}\n"; }
}

am_check( 'approval mailbox class exists', class_exists( 'PressHub_AI_Approval_Mailbox' ) );
if ( ! class_exists( 'PressHub_AI_Approval_Mailbox' ) ) {
    echo "ApprovalMailboxTest: {$checks} checks, {$failures} failed (approval mailbox class missing).\n";
    exit( 1 );
}

class AM_Fake_Imap_Client {
    public $messages = [];
    public $folders = [ 'INBOX' => [] ];
    public $processed = [];
    public $moved = [];
    public $calls = [];
    public $connect_error = null;
    public $next_uid = 200;
    public function connect( $host, $port, $enc, $timeout, $verify ) { $this->calls[] = 'connect'; if ( $this->connect_error ) { return new WP_Error( 'imap_connect_failed', $this->connect_error ); } return true; }
    public function login( $user, $pass ) { $this->calls[] = 'login'; return true; }
    public function select( $folder ) { $this->calls[] = 'select:' . $folder; return isset( $this->folders[ $folder ] ) ? [ 'exists' => count( $this->folders[ $folder ] ) ] : new WP_Error( 'imap_folder', 'No folder' ); }
    public function search_uids( $criteria ) { $this->calls[] = 'search'; return array_keys( $this->folders[ 'INBOX' ] ?? [] ); }
    public function fetch_meta( $uids ) { $out = []; foreach ( $uids as $uid ) { $out[ $uid ] = [ 'size' => strlen( $this->folders['INBOX'][$uid] ?? '' ), 'internal_date' => gmdate( 'd-M-Y H:i:s O' ) ]; } return $out; }
    public function fetch_raw( $uid ) { return $this->folders['INBOX'][ $uid ] ?? new WP_Error( 'imap_fetch_empty', 'missing' ); }
    public function move( $uid, $folder ) { $this->moved[] = [ $uid, $folder ]; if ( isset( $this->folders['INBOX'][ $uid ] ) ) { $this->folders[ $folder ][ $uid ] = $this->folders['INBOX'][ $uid ]; unset( $this->folders['INBOX'][ $uid ] ); } return true; }
    public function add_flags( $uid, $flags ) { $this->calls[] = 'flags:' . $flags; return true; }
    public function list_folders() { return array_keys( $this->folders ); }
    public function create_folder( $name ) { $this->folders[ $name ] = []; return true; }
    public function get_delimiter() { return '.'; }
    public function get_personal_namespace_prefix() { return ''; }
    public function disconnect() { $this->calls[] = 'disconnect'; }
    public function add( string $raw ): int { $uid = $this->next_uid++; $this->folders['INBOX'][ $uid ] = $raw; return $uid; }
}

$A  = 'PressHub_AI_Journalist_Approval';
$M  = 'PressHub_AI_Approval_Mailbox';
$H  = 'PressHub_AI_Journalist_History';
$S  = 'PressHub_AI_Settings_Storage';
$A::register_hooks();
$M::register_hooks();
$H::register_hooks();

$providers = [ [ 'id' => 'openai-main', 'type' => 'openai', 'name' => 'OpenAI', 'enabled' => true, 'api_key' => 'sk-test', 'base_url' => 'https://api.openai.com/v1', 'default_model' => 'gpt-4o', 'available_models' => [ 'gpt-4o' ] ] ];
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID'] = 9;
$GLOBALS['CURRENT_USER_ROLES'] = [ 'editor' ];
$GLOBALS['MOCK_USERS'] = [
    9  => (object) [ 'ID' => 9, 'user_email' => 'approver@example.test', 'display_name' => 'Approval Editor', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'publish_posts' => true ] ],
    10 => (object) [ 'ID' => 10, 'user_email' => 'other@example.test', 'display_name' => 'Other Editor', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true ] ],
    11 => (object) [ 'ID' => 11, 'user_email' => 'admin@example.test', 'display_name' => 'Site Admin', 'roles' => [ 'administrator' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'manage_options' => true ] ],
];
( new PressHub_AI_Settings() )->register_settings();
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Prompt_Versions::create_tables();
PressHub_AI_Token_Logger::create_table();
PressHub_AI_QA_Review_Store::create_table();
PressHub_AI_Audit_Logger::create_table();
$H::create_table();
$A::create_table();

// ---------------------------------------------------------------------
// 1. Settings: separate Connections login and off-by-default reading.
// ---------------------------------------------------------------------
$all  = PressHub_Settings_Registry::all();
$conn = [
    'presshub_ai_approval_mailbox_host', 'presshub_ai_approval_mailbox_port', 'presshub_ai_approval_mailbox_encryption',
    'presshub_ai_approval_mailbox_verify_ssl', 'presshub_ai_approval_mailbox_username', 'presshub_ai_approval_mailbox_password',
    'presshub_ai_remove_approval_mailbox_password', 'presshub_ai_approval_mailbox_timeout',
];
foreach ( $conn as $key ) {
    $rendered_ok = 'presshub_ai_remove_approval_mailbox_password' === $key || ! empty( $all[ $key ]['rendered'] );
    am_check( "setting {$key} registered active/rendered in Connections", is_array( $all[ $key ] ?? null ) && 'active' === ( $all[ $key ]['status'] ?? '' ) && $rendered_ok && 'connections' === PressHub_Settings_Sections::section_of( $key ) );
}
am_check( 'approval mailbox password is secret and separate from press inbox', ! empty( $all['presshub_ai_approval_mailbox_password']['secret'] ) && 'presshub_ai_press_inbox_password' !== 'presshub_ai_approval_mailbox_password' && false === strpos( (string) ( $all['presshub_ai_approval_mailbox_password']['help'] ?? '' ), 'press' ) );
foreach ( [ 'presshub_ai_approval_mailbox_enabled', 'presshub_ai_approval_mailbox_folder', 'presshub_ai_approval_mailbox_processed_folder', 'presshub_ai_approval_mailbox_max_messages' ] as $key ) {
    $e = $all[ $key ] ?? null;
    am_check( "setting {$key} registered in Research articles", is_array( $e ) && 'active' === ( $e['status'] ?? '' ) && ! empty( $e['rendered'] ) && 'daily-briefing' === PressHub_Settings_Sections::section_of( $key ) );
    am_check( "setting {$key} has no retired team dependency", empty( $e['depends_on'] ) );
}
am_check( 'mailbox reading is off by default', 0 === (int) ( $all['presshub_ai_approval_mailbox_enabled']['default'] ?? -1 ) && false === $M::is_enabled() && false === $M::is_configured() );
am_check( 'approval mailbox getters/sanitizers', 993 === $S::sanitize_approval_mailbox_port( 'abc' ) && 65535 === $S::sanitize_approval_mailbox_port( 99999 ) && 'ssl' === $S::sanitize_approval_mailbox_encryption( 'bad' ) && 30 === $S::sanitize_approval_mailbox_timeout( 'abc' ) && 20 === $S::sanitize_approval_mailbox_max_messages( 'abc' ) && 'INBOX' === $S::sanitize_approval_mailbox_folder( '' ) && 'Processed' === $S::sanitize_approval_mailbox_processed_folder( '' ) );
$conn_html = presshub_test_render_section( 'connections' );
am_check( 'Connections renders the approval mailbox login with test connection and never the password', false !== strpos( $conn_html, 'name="presshub_ai_approval_mailbox_host"' ) && false !== strpos( $conn_html, 'name="presshub_ai_approval_mailbox_password"' ) && false !== strpos( $conn_html, 'presshub-ai-test-approval-mailbox' ) && false !== strpos( $conn_html, 'Approval mailbox' ) );
$research_html = presshub_test_render_section( 'daily-briefing' );
am_check( 'Research articles renders the approval mailbox reading rows', false !== strpos( $research_html, 'name="presshub_ai_approval_mailbox_enabled"' ) && false !== strpos( $research_html, 'name="presshub_ai_approval_mailbox_folder"' ) && false !== strpos( $research_html, 'name="presshub_ai_approval_mailbox_max_messages"' ) );

// ---------------------------------------------------------------------
// 2. World helper.
// ---------------------------------------------------------------------
$date  = '2026-12-20';
$topic = [
    'slug' => 'roads', 'topic_key' => 'roads', 'story_key' => 'roads',
    'title' => 'Αλλαγές στους δρόμους της πόλης', 'angle' => 'Τι αλλάζει από τη Δευτέρα',
    'story_summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης από τη Δευτέρα και αντιδράσεις κατοίκων.',
    'key_names' => [ 'el' => [ 'Λευκωσία', 'δρόμοι' ], 'en' => [ 'Nicosia', 'roads' ], 'tr' => [ 'Lefkoşa', 'yollar' ] ],
    'key_questions' => [ 'Ποιες αλλαγές;', 'Από πότε;', 'Πώς αντιδρούν;' ],
    'web_queries' => [ 'αλλαγές δρόμοι', 'κυκλοφορία κέντρο' ], 'hindsight_queries' => [ 'παλιά κίνηση' ],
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
$GLOBALS['AM_PACK'] = $pack;
add_filter( 'presshub_ai_research_articles_evidence_pack', static function ( $pre, $d, $t ) { return $GLOBALS['AM_PACK']; }, 10, 3 );
$para = 'Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με στόχο την ασφάλεια πεζών και ποδηλάτων. Σύνοψη της ανακοίνωσης: τα έργα θα εκτελεστούν σε φάσεις και οι αρμόδιες υπηρεσίες θα ενημερώνουν καθημερινά το κοινό. Τοπικοί φορείς ζητούν διαφάνεια και έγκαιρη πληροφόρηση ενώ οι έμποροι εκφράζουν ανησυχία για την κίνηση πελατών στο κέντρο. ';
$body_full = '<h2>Οι αλλαγές στους δρόμους</h2><p>' . str_repeat( $para, 5 ) . ' <a href="https://news.example/a">Πρώτη πηγή</a></p><h2>Αντιδράσεις κατοίκων</h2><p>' . str_repeat( $para, 5 ) . ' <a href="https://news.example/b">Δεύτερη πηγή</a></p><h2>Τι αλλάζει από τη Δευτέρα</h2><p>' . str_repeat( $para, 5 ) . ' <a href="https://news.example/a">Πρώτη πηγή</a></p><p>Ο εκπρόσωπος δήλωσε: «Η αλλαγή ισχύει από τη Δευτέρα στην κεντρική λεωφόρο.» και παρέπεμψε στις ανακοινώσεις.</p>';
$article_json = wp_json_encode( [ 'headline' => 'Αλλαγές στους δρόμους της πόλης', 'summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο.', 'body' => $body_full, 'source_ids' => [ 'web1', 'web2' ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$comments_ans = wp_json_encode( [ 'decision' => 'revise', 'reason' => 'Σχόλια έκδοσης.', 'instructions' => 'Διόρθωσε την παράγραφο.' ], JSON_UNESCAPED_UNICODE );
$review_done = wp_json_encode( [ 'decision' => 'done', 'reason' => 'Έτοιμο.', 'instructions' => '', 'question' => '' ], JSON_UNESCAPED_UNICODE );
$good_qa = wp_json_encode( [ 'score' => 92, 'feedback' => 'Έτοιμο.', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'legal_issues' => [], 'seo' => [ 'seo_score' => 90, 'focus_keyphrase' => 'κυκλοφορία', 'summary' => 'Καλό.', 'suggestions' => [], 'suggested_tags' => [], 'suggested_meta_description' => '' ] ], JSON_UNESCAPED_UNICODE );
$low_qa = wp_json_encode( [ 'score' => 20, 'feedback' => 'Δεν είναι έτοιμο.', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'legal_issues' => [], 'seo' => [ 'seo_score' => 50, 'focus_keyphrase' => 'κυκλοφορία', 'summary' => '', 'suggestions' => [], 'suggested_tags' => [], 'suggested_meta_description' => '' ] ], JSON_UNESCAPED_UNICODE );
$GLOBALS['AM_REQUESTS'] = [];
$GLOBALS['AM_QUEUE'] = [];
$queue_openai = static function ( array $answers ): void {
    $GLOBALS['AM_QUEUE'] = $answers;
    $GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $req ) {
        $GLOBALS['AM_REQUESTS'][] = [ 'url' => (string) ( $req[0] ?? '' ), 'args' => (array) ( $req[1] ?? [] ) ];
        $next = array_shift( $GLOBALS['AM_QUEUE'] );
        if ( $next instanceof WP_Error ) { return $next; }
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => (string) $next ] ] ] ] ) ];
    };
};
$GLOBALS['AM_POST_SEQ'] = 700;
$make_post = static function ( array $overrides = [] ) use ( $date, $topic, $pack, $H, $body_full ): int {
    $id = $GLOBALS['AM_POST_SEQ'] = ( $GLOBALS['AM_POST_SEQ'] ?? 700 ) + 1;
    $content = $overrides['content'] ?? ( $body_full . '<h2>Πηγές</h2><ul><li><a href="https://news.example/a">Πρώτη πηγή</a></li><li><a href="https://news.example/b">Δεύτερη πηγή</a></li></ul>' );
    $GLOBALS['POSTS_STORE'][ $id ] = [ 'ID' => $id, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Αλλαγές στους δρόμους της πόλης', 'post_content' => $content, 'post_excerpt' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο.' ];
    $GLOBALS['POST_META_STORE'][ $id ] = [ '_presshub_research_article_date' => $date, '_presshub_research_article_topic_key' => 'roads', '_presshub_research_article_story_key' => 'roads', '_presshub_journalist_team_state' => 'draft', '_presshub_research_article_path' => 'team' ];
    $GLOBALS['GET_POSTS_RESULT'][] = $id;
    $req = PressHub_AI_Journalist_Research_Profile::work_request_from_evidence( $date, $topic, $pack, $id, 'team' );
    $H::record_work_request( $id, $req, $pack );
    $H::record_version( [ 'post_id' => $id, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'title' => 'Αλλαγές στους δρόμους της πόλης', 'content' => $content, 'data' => [ 'summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο.', 'source_ids' => [ 'web1', 'web2' ] ] ] );
    if ( ! empty( $overrides['qa'] ) ) { $H::record_qa_result( $id, $overrides['qa'] ); } else { $H::record_qa_result( $id, [ 'verdict' => 'pass', 'passed' => true, 'checks' => [ 'editorial' => [ 'result' => 'pass', 'score' => 90 ] ], 'feedback' => 'Καλό.' ] ); }
    return $id;
};
$reset_world = static function ( array $extra = [] ) use ( $providers, $H, $A ): void {
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_configured_providers' => $providers,
        'presshub_ai_research_writer_provider' => 'openai-main',
        'presshub_ai_research_writer_model' => 'gpt-4o',
        'presshub_ai_research_orchestrator_provider' => 'openai-main',
        'presshub_ai_research_orchestrator_model' => 'gpt-4o',
        'presshub_ai_research_search_provider' => 'openai-main',
        'presshub_ai_research_search_model' => 'gpt-4o',
        'presshub_ai_dossier_enabled' => 1,
        'presshub_ai_memory_enabled' => 0,
        'presshub_ai_memory_bridge_enabled' => 0,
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
        'presshub_ai_research_approvers' => [ 9 ],
        'presshub_ai_journalist_team_approval_wait_hours' => 24,
        'presshub_ai_research_round_max_loops' => 2,
        'presshub_ai_research_round_max_searches' => 2,
        'presshub_ai_research_articles_stagger_min' => 0,
        'presshub_ai_research_articles_min_words' => 450,
        'presshub_ai_research_articles_max_words' => 900,
        'presshub_ai_seo_auto_enabled' => 0,
        'presshub_ai_seo_review_enabled' => 0,
        'presshub_ai_image_feature_enabled' => 0,
        'presshub_ai_qa_enabled' => 1,
        'presshub_ai_qa_editor_email' => 'qa-editor@example.test',
        'admin_email' => 'site-admin@example.test',
        'presshub_ai_approval_mailbox_enabled' => 0,
        'presshub_ai_approval_mailbox_host' => '',
        'presshub_ai_approval_mailbox_port' => 993,
        'presshub_ai_approval_mailbox_encryption' => 'ssl',
        'presshub_ai_approval_mailbox_verify_ssl' => 1,
        'presshub_ai_approval_mailbox_username' => '',
        'presshub_ai_approval_mailbox_password' => '',
        'presshub_ai_approval_mailbox_timeout' => 30,
        'presshub_ai_approval_mailbox_folder' => 'INBOX',
        'presshub_ai_approval_mailbox_processed_folder' => 'Processed',
        'presshub_ai_approval_mailbox_max_messages' => 20,
    ], $extra );
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['GET_POSTS_RESULT'] = [];
    $GLOBALS['POST_STATUSES'] = [];
    $GLOBALS['SENT_EMAILS'] = [];
    $GLOBALS['SCHEDULED_EVENTS'] = [];
    $GLOBALS['AM_REQUESTS'] = [];
    $GLOBALS['AM_QUEUE'] = [];
    $GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
    $GLOBALS['CURRENT_USER_ID'] = 9;
    $GLOBALS['CURRENT_USER_ROLES'] = [ 'editor' ];
    $GLOBALS['NONCE_VALID'] = true;
    $GLOBALS['MOCK_WP_MAIL_CB'] = null;
    $A::set_now( null );
};
$reset_world();
$mailbox_cfg = [
    'enabled' => true, 'host' => 'imap.approval.test', 'port' => 993, 'encryption' => 'ssl', 'verify_ssl' => true,
    'username' => 'approvals@example.test', 'password' => 's3cret<pw', 'timeout' => 20,
    'folder' => 'INBOX', 'processed_folder' => 'Processed', 'max_messages' => 20,
];
$enable_mailbox = static function ( array $over = [] ) use ( $reset_world, $mailbox_cfg ): void {
    $reset_world( array_merge( [
        'presshub_ai_approval_mailbox_enabled' => 1,
        'presshub_ai_approval_mailbox_host' => $mailbox_cfg['host'],
        'presshub_ai_approval_mailbox_port' => $mailbox_cfg['port'],
        'presshub_ai_approval_mailbox_encryption' => $mailbox_cfg['encryption'],
        'presshub_ai_approval_mailbox_verify_ssl' => 1,
        'presshub_ai_approval_mailbox_username' => $mailbox_cfg['username'],
        'presshub_ai_approval_mailbox_password' => $mailbox_cfg['password'],
        'presshub_ai_approval_mailbox_timeout' => $mailbox_cfg['timeout'],
        'presshub_ai_approval_mailbox_folder' => $mailbox_cfg['folder'],
        'presshub_ai_approval_mailbox_processed_folder' => $mailbox_cfg['processed_folder'],
        'presshub_ai_approval_mailbox_max_messages' => $mailbox_cfg['max_messages'],
    ], $over ) );
};
$extract_code = static function (): array {
    foreach ( array_reverse( $GLOBALS['SENT_EMAILS'] ) as $mail ) {
        if ( preg_match( '/Reply code:\s*([A-Za-z0-9-]{8,64})/', (string) $mail['message'], $m ) ) {
            $headers = (array) $mail['headers'];
            $msgid = '';
            $reply_to = '';
            foreach ( $headers as $h ) {
                if ( 0 === stripos( (string) $h, 'Message-ID:' ) ) { $msgid = trim( preg_replace( '/^Message-ID:\s*/i', '', (string) $h ), " \t<>" ); }
                if ( 0 === stripos( (string) $h, 'Reply-To:' ) ) { $reply_to = trim( preg_replace( '/^Reply-To:\s*/i', '', (string) $h ) ); }
            }
            return [ 'code' => $m[1], 'message_id' => $msgid, 'reply_to' => $reply_to, 'subject' => (string) $mail['subject'], 'message' => (string) $mail['message'], 'headers' => $headers ];
        }
    }
    return [ 'code' => '', 'message_id' => '', 'reply_to' => '', 'subject' => '', 'message' => '', 'headers' => [] ];
};
$reply_raw = static function ( array $o ) use ( $mailbox_cfg ): string {
    $from = $o['from'] ?? 'approver@example.test';
    $reply_to = array_key_exists( 'reply_to', $o ) ? $o['reply_to'] : $from;
    $subject = $o['subject'] ?? 'Re: approval';
    $body = $o['text'] ?? 'APPROVE';
    $headers = [
        'From: ' . $from,
        'To: ' . $mailbox_cfg['username'],
        'Subject: ' . $subject,
        'Date: ' . gmdate( 'D, d M Y H:i:s +0000' ),
        'Message-ID: <reply-' . uniqid() . '@example.test>',
        'MIME-Version: 1.0',
    ];
    if ( '' !== (string) $reply_to ) { $headers[] = 'Reply-To: ' . $reply_to; }
    if ( ! empty( $o['in_reply_to'] ) ) { $headers[] = 'In-Reply-To: <' . trim( (string) $o['in_reply_to'], '<>' ) . '>'; }
    if ( ! empty( $o['references'] ) ) { $headers[] = 'References: <' . trim( (string) $o['references'], '<>' ) . '>'; }
    if ( ! empty( $o['auth'] ) ) { $headers[] = 'Authentication-Results: ' . $o['auth']; }
    if ( ! empty( $o['extra'] ) ) { $headers[] = $o['extra']; }
    $ctype = $o['ctype'] ?? 'text/plain; charset=UTF-8';
    $headers[] = 'Content-Type: ' . $ctype;
    return implode( "\r\n", $headers ) . "\r\n\r\n" . $body;
};
$start = static function ( $post_id ) use ( $A ) { return $A::start_approval( $post_id ); };
$run_poll = static function ( array $messages, array $over = [] ) use ( $M, $mailbox_cfg ): array {
    $client = new AM_Fake_Imap_Client();
    foreach ( $messages as $raw ) { $client->add( $raw ); }
    if ( ! empty( $over['connect_error'] ) ) { $client->connect_error = $over['connect_error']; }
    $cfg = array_merge( $mailbox_cfg, $over );
    $mailbox = new $M( $client, $cfg );
    $result  = $mailbox->poll();
    return [ $result, $client ];
};

// ---------------------------------------------------------------------
// 3. Off by default: email unchanged, no reply code, poll does nothing.
// ---------------------------------------------------------------------
$reset_world();
$p0 = $make_post();
$start( $p0 );
$off_mail = $GLOBALS['SENT_EMAILS'][0];
$off_headers = implode( "\n", (array) $off_mail['headers'] );
am_check( 'mailbox off: approval email has no reply code/instructions, no Reply-To and no Message-ID; state stores no reply code', false === strpos( (string) $off_mail['message'], 'Reply code:' ) && false === stripos( $off_headers, 'Reply-To:' ) && false === stripos( $off_headers, 'Message-ID:' ) && '' === (string) ( $A::get_state( $p0 )['reply_code_hash'] ?? '' ) && 1 === count( $A::get_tokens( $p0 ) ) );
$client0 = new AM_Fake_Imap_Client();
$m0 = new $M( $client0, array_merge( $mailbox_cfg, [ 'enabled' => false ] ) );
$r0 = $m0->poll();
am_check( 'mailbox off: poll connects nothing and returns disabled', [] === $client0->calls && false === ( $r0['enabled'] ?? true ) && 0 === (int) ( $r0['processed'] ?? -1 ) );

// ---------------------------------------------------------------------
// 4. Setup Check / invalid config fails loudly; links still work.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_approval_mailbox_enabled' => 1 ] );
$ptexts = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
am_check( 'Setup Check reports enabled approval mailbox with missing login', false !== stripos( $ptexts, 'Approval mailbox' ) );
$client_bad = new AM_Fake_Imap_Client();
$bad_cfg = [ 'enabled' => true, 'host' => '', 'username' => '', 'password' => '', 'port' => 993, 'encryption' => 'ssl', 'verify_ssl' => true, 'timeout' => 20, 'folder' => 'INBOX', 'processed_folder' => 'Processed', 'max_messages' => 20 ];
$m_bad = new $M( $client_bad, $bad_cfg );
$r_bad = $m_bad->poll();
am_check( 'invalid approval mailbox config fails loudly without connecting', [] === $client_bad->calls && ! empty( $r_bad['error'] ?? '' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_approval_mailbox_enabled'] = 1; // still invalid config
$p_invalid = $make_post();
$start( $p_invalid );
$tok_inv = $GLOBALS['SENT_EMAILS'][0] ?? [];
am_check( 'invalid approval mailbox config does not block secure links or send reply codes', ! empty( $tok_inv ) && false === strpos( (string) $tok_inv['message'], 'Reply code:' ) );
// Secure link still approves.
$link_tok = '';
if ( preg_match( '/presshub_approval=([A-Za-z0-9_\-%]+)/', (string) $tok_inv['message'], $mm ) ) { $link_tok = rawurldecode( $mm[1] ); }
$link_ok = '' !== $link_tok ? $A::approve( $p_invalid, $link_tok, 9 ) : new WP_Error( 'no_token', 'none' );
am_check( 'secure link fallback works while mailbox config is invalid', ! is_wp_error( $link_ok ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $p_invalid ]['post_status'] ?? '' ) );

// ---------------------------------------------------------------------
// 5. Enabled mailbox: email carries reply code/Reply-To/Message-ID; valid reply approves.
// ---------------------------------------------------------------------
$enable_mailbox();
$p1 = $make_post();
$start( $p1 );
$info = $extract_code();
$st1 = $A::get_state( $p1 );
$tokens1 = $A::get_tokens( $p1 );
$hash1 = hash( 'sha256', $info['code'] );
am_check( 'mailbox on: approval email carries Reply code, Message-ID and Reply-To to the approval mailbox', '' !== $info['code'] && '' !== $info['message_id'] && 'approvals@example.test' === $info['reply_to'] && false !== strpos( $info['subject'], $info['code'] ) && false !== strpos( $info['message'], 'Reply code: ' . $info['code'] ) && false !== strpos( $info['message'], 'APPROVE' ) && false !== strpos( $info['message'], 'COMMENTS:' ) && false !== strpos( $info['message'], 'CORRECTED VERSION:' ) );
am_check( 'mailbox on: code/message id stored hashed/bound; raw code not in state/history/audit/meta', $hash1 === ( $tokens1[0]['reply_code_hash'] ?? '' ) && $info['message_id'] === ( $tokens1[0]['message_id'] ?? '' ) && $info['message_id'] === ( $st1['message_id'] ?? '' ) && false === strpos( wp_json_encode( $H::history( $p1 ), JSON_UNESCAPED_UNICODE ), $info['code'] ) && false === strpos( wp_json_encode( $st1, JSON_UNESCAPED_UNICODE ), $info['code'] ) );
$raw_ok = $reply_raw( [ 'subject' => 'Re: ' . $info['subject'], 'text' => 'APPROVE', 'in_reply_to' => $info['message_id'], 'references' => $info['message_id'], 'auth' => 'mx.example; spf=pass; dkim=pass; dmarc=pass' ] );
[ $poll_res, $client1 ] = $run_poll( [ $raw_ok ] );
am_check( 'valid authenticated reply approves and publishes once, keeps record, moves message to processed folder', ! empty( $poll_res['accepted'] ) && 1 === (int) $poll_res['accepted'] && 'publish' === ( $GLOBALS['POSTS_STORE'][ $p1 ]['post_status'] ?? '' ) && 'published' === get_post_meta( $p1, '_presshub_journalist_team_state', true ) && 0 < (int) $A::get_tokens( $p1 )[0]['used_at'] && 'approve' === ( $A::get_tokens( $p1 )[0]['used_action'] ?? '' ) && count( array_filter( $H::history( $p1 ), static function ( $r ) { return 'approval_answer' === ( $r['kind'] ?? '' ) && 'approve' === ( $r['data']['action'] ?? '' ) && 'mailbox_reply' === ( $r['data']['via'] ?? '' ); } ) ) >= 1 && ! empty( $client1->moved ) && 'Processed' === $client1->moved[0][1] );
global $wpdb;
$am_audit = '';
foreach ( (array) ( $wpdb->tables ?? [] ) as $tname => $trows ) { if ( false !== strpos( (string) $tname, 'audit' ) ) { $am_audit .= wp_json_encode( $trows, JSON_UNESCAPED_UNICODE ); } }
am_check( 'accepted reply is audited without the raw reply code', false !== strpos( $am_audit, 'journalist_approval_reply_accepted' ) && false === strpos( $am_audit, $info['code'] ) );

// ---------------------------------------------------------------------
// 6. Rejection cases: all rejected, logged, notice, no state change.
// ---------------------------------------------------------------------
$reject_cases = [
    'other sender' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'from' => 'stranger@example.test', 'reply_to' => 'stranger@example.test', 'subject' => 'Re: ' . $info['subject'], 'text' => 'APPROVE', 'in_reply_to' => $info['message_id'] ] ); },
    'reply-to mismatch' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'from' => 'approver@example.test', 'reply_to' => 'other@example.test', 'subject' => 'Re: ' . $info['subject'], 'text' => 'APPROVE', 'in_reply_to' => $info['message_id'] ] ); },
    'missing reply-to' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'from' => 'approver@example.test', 'reply_to' => '', 'subject' => 'Re: ' . $info['subject'], 'text' => 'APPROVE', 'in_reply_to' => $info['message_id'] ] ); },
    'wrong code' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: approval reply-code: WRONGCODE123', 'text' => 'APPROVE', 'in_reply_to' => $info['message_id'] ] ); },
    'wrong thread' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $info['subject'], 'text' => 'APPROVE', 'in_reply_to' => 'other-message@example.test' ] ); },
    'auth fail' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $info['subject'], 'text' => 'APPROVE', 'in_reply_to' => $info['message_id'], 'auth' => 'mx.example; spf=fail; dkim=pass; dmarc=pass' ] ); },
    'dkim fail' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $info['subject'], 'text' => 'APPROVE', 'in_reply_to' => $info['message_id'], 'auth' => 'mx.example; spf=pass; dkim=fail; dmarc=pass' ] ); },
    'html only' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $info['subject'], 'text' => '<p>APPROVE</p>', 'ctype' => 'text/html; charset=UTF-8', 'in_reply_to' => $info['message_id'] ] ); },
    'attachment' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $info['subject'], 'ctype' => 'multipart/mixed; boundary="b1"', 'in_reply_to' => $info['message_id'], 'text' => "--b1\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nAPPROVE\r\n--b1\r\nContent-Type: application/octet-stream; name=\"x.bin\"\r\nContent-Disposition: attachment; filename=\"x.bin\"\r\nContent-Transfer-Encoding: base64\r\n\r\nAAAA\r\n--b1--" ] ); },
    'forwarded subject' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'subject' => 'Fwd: ' . $info['subject'], 'text' => 'APPROVE', 'in_reply_to' => $info['message_id'] ] ); },
    'forwarded body' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $info['subject'], 'text' => "---------- Forwarded message ---------\r\nAPPROVE", 'in_reply_to' => $info['message_id'] ] ); },
    'several markers' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $info['subject'], 'text' => "APPROVE\r\nCOMMENTS: αλλαγή", 'in_reply_to' => $info['message_id'] ] ); },
    'missing marker' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $info['subject'], 'text' => 'just a note', 'in_reply_to' => $info['message_id'] ] ); },
    'empty body' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $info['subject'], 'text' => '', 'in_reply_to' => $info['message_id'] ] ); },
];
foreach ( $reject_cases as $label => $builder ) {
    $enable_mailbox();
    $pr = $make_post();
    $start( $pr );
    $inf = $extract_code();
    $GLOBALS['SENT_EMAILS'] = [];
    $raw_bad = $builder( $inf, $reply_raw );
    [ $res, $client_bad ] = $run_poll( [ $raw_bad ], [ 'username' => 'approvals@example.test', 'password' => 's3cret<pw' ] );
    $notice = $GLOBALS['SENT_EMAILS'];
    $notified = false;
    foreach ( $notice as $mail ) { if ( false !== stripos( (string) $mail['message'], 'secure link' ) ) { $notified = true; } }
    am_check( "reject ({$label}): no state change, notice with secure link, message moved", empty( $res['accepted'] ) && 1 === (int) $res['rejected'] && 'pending' === ( $GLOBALS['POSTS_STORE'][ $pr ]['post_status'] ?? '' ) && 'awaiting_approval' === get_post_meta( $pr, '_presshub_journalist_team_state', true ) && 0 === (int) $A::get_tokens( $pr )[0]['used_at'] && $notified && ! empty( $client_bad->moved ) );
}

// Replayed/used code and expired code.
$enable_mailbox();
$prep = $make_post();
$start( $prep );
$inf = $extract_code();
$client_rep = new AM_Fake_Imap_Client();
$client_rep->add( $reply_raw( [ 'subject' => 'Re: ' . $inf['subject'], 'text' => 'APPROVE', 'in_reply_to' => $inf['message_id'] ] ) );
$mrep = new $M( $client_rep, $mailbox_cfg );
$first_rep = $mrep->poll();
$client_rep->add( $reply_raw( [ 'subject' => 'Re: ' . $inf['subject'], 'text' => 'APPROVE', 'in_reply_to' => $inf['message_id'] ] ) );
$GLOBALS['SENT_EMAILS'] = [];
$second_rep = $mrep->poll();
am_check( 'replayed/used reply code is rejected with notice and no second change', 1 === (int) ( $first_rep['accepted'] ?? 0 ) && 1 === (int) ( $second_rep['rejected'] ?? 0 ) && 0 === (int) ( $second_rep['accepted'] ?? 0 ) && ! empty( $GLOBALS['SENT_EMAILS'] ) && false !== stripos( (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' ), 'secure link' ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $prep ]['post_status'] ?? '' ) );
$enable_mailbox();
$pexp = $make_post();
$start( $pexp );
$inf_exp = $extract_code();
$expires = (int) $A::get_tokens( $pexp )[0]['expires_at'];
$A::set_now( $expires + 5 );
$mexp = new $M( new AM_Fake_Imap_Client(), $mailbox_cfg );
$client_exp = new AM_Fake_Imap_Client();
$client_exp->add( $reply_raw( [ 'subject' => 'Re: ' . $inf_exp['subject'], 'text' => 'APPROVE', 'in_reply_to' => $inf_exp['message_id'] ] ) );
$mexp2 = new $M( $client_exp, $mailbox_cfg );
$rexp = $mexp2->poll();
am_check( 'expired reply code is rejected and changes nothing', 1 === (int) ( $rexp['rejected'] ?? 0 ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $pexp ]['post_status'] ?? '' ) );
$A::set_now( null );

// ---------------------------------------------------------------------
// 7. Replies: comments and corrected version use the same screen paths.
// ---------------------------------------------------------------------
$enable_mailbox();
$pc = $make_post();
$start( $pc );
$infc = $extract_code();
$GLOBALS['SENT_EMAILS'] = [];
$orch_ready = wp_json_encode( [ 'decision' => 'ready', 'reason' => 'revise with writer', 'issues' => [], 'open_doubts' => [] ], JSON_UNESCAPED_UNICODE );
$queue_openai( [ $orch_ready, $article_json, $good_qa ] );
$client_c = new AM_Fake_Imap_Client();
$client_c->add( $reply_raw( [ 'subject' => 'Re: ' . $infc['subject'], 'text' => "COMMENTS:\r\nΔιόρθωσε την πρώτη παράγραφο.", 'in_reply_to' => $infc['message_id'] ] ) );
$mc = new $M( $client_c, $mailbox_cfg );
$rc = $mc->poll();
$stc = $A::get_state( $pc );
$newmailc = $extract_code();
am_check( 'COMMENTS reply runs the orchestrator revision and sends a fresh round; token consumed once', 1 === (int) ( $rc['accepted'] ?? 0 ) && 1 === (int) ( $stc['comment_round'] ?? 0 ) && 'awaiting_approval' === ( $stc['approval_state'] ?? '' ) && 3 === count( $GLOBALS['AM_REQUESTS'] ) && '' !== $newmailc['code'] && $newmailc['code'] !== $infc['code'] && 1 === count( $GLOBALS['SENT_EMAILS'] ) );
$enable_mailbox();
$pcor = $make_post();
$start( $pcor );
$infcor = $extract_code();
$GLOBALS['SENT_EMAILS'] = [];
$queue_openai( [ $good_qa ] );
$cor_body = "Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης.\r\n\r\n## Οι αλλαγές\r\n\r\n" . str_repeat( $para, 5 ) . "\r\n\r\n## Αντιδράσεις\r\n\r\n" . str_repeat( $para, 5 ) . "\r\n\r\n## Συνέχεια\r\n\r\n" . str_repeat( $para, 5 ) . "\r\n\r\nΟ εκπρόσωπος δήλωσε: «Η αλλαγή ισχύει από τη Δευτέρα στην κεντρική λεωφόρο.»\r\n\r\nΠηγές: https://news.example/a https://news.example/b";
$client_cor = new AM_Fake_Imap_Client();
$client_cor->add( $reply_raw( [ 'subject' => 'Re: ' . $infcor['subject'], 'text' => "CORRECTED VERSION:\r\n" . $cor_body, 'in_reply_to' => $infcor['message_id'] ] ) );
$mcor = new $M( $client_cor, $mailbox_cfg );
$rcor = $mcor->poll();
$stcor = $A::get_state( $pcor );
am_check( 'CORRECTED VERSION reply runs Πηγές/checks/QA gate and publishes', 1 === (int) ( $rcor['accepted'] ?? 0 ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $pcor ]['post_status'] ?? '' ) && 'published' === ( $stcor['approval_state'] ?? '' ) && false !== strpos( (string) $GLOBALS['POSTS_STORE'][ $pcor ]['post_content'], '<h2>Πηγές</h2>' ) && false !== strpos( (string) $GLOBALS['POSTS_STORE'][ $pcor ]['post_content'], 'news.example/a' ) );
// Corrected reply failing checks: not published, held, saved, notified.
$enable_mailbox();
$pbad = $make_post();
$start( $pbad );
$infb = $extract_code();
$GLOBALS['SENT_EMAILS'] = [];
$client_badc = new AM_Fake_Imap_Client();
$client_badc->add( $reply_raw( [ 'subject' => 'Re: ' . $infb['subject'], 'text' => "CORRECTED VERSION:\r\nΚείμενο με «ψεύτικο απόσπασμα».\r\nhttps://news.example/a https://news.example/b", 'in_reply_to' => $infb['message_id'] ] ) );
$mbadc = new $M( $client_badc, $mailbox_cfg );
$rbadc = $mbadc->poll();
am_check( 'CORRECTED VERSION reply failing link/quote checks is not published and stays Pending Held with notification', 'pending' === ( $GLOBALS['POSTS_STORE'][ $pbad ]['post_status'] ?? '' ) && 'held' === get_post_meta( $pbad, '_presshub_journalist_team_state', true ) && 'held_qa' === ( $A::get_state( $pbad )['approval_state'] ?? '' ) && ! empty( $GLOBALS['SENT_EMAILS'] ) );
// Corrected reply held by QA.
$enable_mailbox();
$pqa = $make_post();
$start( $pqa );
$infqa = $extract_code();
$GLOBALS['SENT_EMAILS'] = [];
$queue_openai( [ $low_qa ] );
$client_qa = new AM_Fake_Imap_Client();
$client_qa->add( $reply_raw( [ 'subject' => 'Re: ' . $infqa['subject'], 'text' => "CORRECTED VERSION:\r\n" . $cor_body, 'in_reply_to' => $infqa['message_id'] ] ) );
$mqa = new $M( $client_qa, $mailbox_cfg );
$rqa = $mqa->poll();
am_check( 'CORRECTED VERSION reply held by QA stays Pending/Held and notifies', 'pending' === ( $GLOBALS['POSTS_STORE'][ $pqa ]['post_status'] ?? '' ) && 'held' === get_post_meta( $pqa, '_presshub_journalist_team_state', true ) && 'held_qa' === ( $A::get_state( $pqa )['approval_state'] ?? '' ) && ! empty( $GLOBALS['SENT_EMAILS'] ) );

// ---------------------------------------------------------------------
// 8. Mailbox read failure logs warning and never blocks links.
// ---------------------------------------------------------------------
$enable_mailbox();
$pfail = $make_post();
$start( $pfail );
$inf_fail = $extract_code();
$client_fail = new AM_Fake_Imap_Client();
$client_fail->connect_error = 'IMAP offline';
$mfail = new $M( $client_fail, $mailbox_cfg );
$rfail = $mfail->poll();
$tok_fail = '';
if ( preg_match( '/presshub_approval=([A-Za-z0-9_\-%]+)/', (string) $GLOBALS['SENT_EMAILS'][0]['message'], $mm ) ) { $tok_fail = rawurldecode( $mm[1] ); }
$link_fail = '' !== $tok_fail ? $A::approve( $pfail, $tok_fail, 9 ) : new WP_Error( 'no_token', 'none' );
am_check( 'mailbox read failure returns error and secure link still approves', ! empty( $rfail['error'] ?? '' ) && ! is_wp_error( $link_fail ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $pfail ]['post_status'] ?? '' ) );

// Press release inbox login is not used for approvals.
am_check( 'approval mailbox settings are separate from the press inbox login', 'imap.approval.test' === $S::get_approval_mailbox_host() && '' === $S::get_press_inbox_host() && '' === $S::get_press_inbox_username() );

// Help and uninstall mention the approval mailbox.
$help = PressHub_AI_Help_Admin::build_page();
am_check( 'Help explains replying to the approval email and the approval mailbox', false !== stripos( $help, 'Approval mailbox' ) && false !== stripos( $help, 'reply' ) && false !== stripos( $help, 'use the secure link' ) );
$uninstall = file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
am_check( 'uninstall removes approval mailbox settings and poll hook', false !== strpos( $uninstall, "'presshub_ai_approval_mailbox_host'" ) && false !== strpos( $uninstall, "'presshub_ai_approval_mailbox_enabled'" ) && false !== strpos( $uninstall, "presshub_ai_approval_mailbox_poll" ) );

if ( $failures > 0 ) {
    echo "ApprovalMailboxTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ApprovalMailboxTest: ALL {$checks} CHECKS PASSED\nOK\n";
