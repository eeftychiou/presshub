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
    public $prefix = '';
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
    public function create_folder( $name ) {
        $this->calls[] = 'create:' . $name;
        if ( isset( $this->folders[ $name ] ) ) {
            return new WP_Error( 'imap_already_exists', '[ALREADYEXISTS] Mailbox already exists' );
        }
        $this->folders[ $name ] = [];
        return true;
    }
    public function get_delimiter() { return '.'; }
    public function get_personal_namespace_prefix() { return $this->prefix; }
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
foreach ( [ 'presshub_ai_approval_mailbox_enabled', 'presshub_ai_approval_mailbox_folder', 'presshub_ai_approval_mailbox_processed_folder', 'presshub_ai_approval_mailbox_max_messages', 'presshub_ai_approval_mailbox_poll_minutes' ] as $key ) {
    $e = $all[ $key ] ?? null;
    am_check( "setting {$key} registered in Research articles", is_array( $e ) && 'active' === ( $e['status'] ?? '' ) && ! empty( $e['rendered'] ) && 'daily-briefing' === PressHub_Settings_Sections::section_of( $key ) );
    am_check( "setting {$key} has no retired team dependency", empty( $e['depends_on'] ) );
}
am_check( 'mailbox reading is off by default', 0 === (int) ( $all['presshub_ai_approval_mailbox_enabled']['default'] ?? -1 ) && false === $M::is_enabled() && false === $M::is_configured() );
am_check( 'approval mailbox getters/sanitizers', 993 === $S::sanitize_approval_mailbox_port( 'abc' ) && 65535 === $S::sanitize_approval_mailbox_port( 99999 ) && 'ssl' === $S::sanitize_approval_mailbox_encryption( 'bad' ) && 30 === $S::sanitize_approval_mailbox_timeout( 'abc' ) && 20 === $S::sanitize_approval_mailbox_max_messages( 'abc' ) && 5 === $S::sanitize_approval_mailbox_poll_minutes( 'abc' ) && 1 === $S::sanitize_approval_mailbox_poll_minutes( 0 ) && 60 === $S::sanitize_approval_mailbox_poll_minutes( 999 ) && 5 === $S::get_approval_mailbox_poll_minutes() && 'INBOX' === $S::sanitize_approval_mailbox_folder( '' ) && 'Processed' === $S::sanitize_approval_mailbox_processed_folder( '' ) );
$conn_html = presshub_test_render_section( 'connections' );
am_check( 'Connections renders the approval mailbox login with test connection and never the password', false !== strpos( $conn_html, 'name="presshub_ai_approval_mailbox_host"' ) && false !== strpos( $conn_html, 'name="presshub_ai_approval_mailbox_password"' ) && false !== strpos( $conn_html, 'presshub-ai-test-approval-mailbox' ) && false !== strpos( $conn_html, 'Approval mailbox' ) );
$research_html = presshub_test_render_section( 'daily-briefing' );
am_check( 'Research articles renders the approval mailbox reading rows', false !== strpos( $research_html, 'name="presshub_ai_approval_mailbox_enabled"' ) && false !== strpos( $research_html, 'name="presshub_ai_approval_mailbox_folder"' ) && false !== strpos( $research_html, 'name="presshub_ai_approval_mailbox_max_messages"' ) && false !== strpos( $research_html, 'name="presshub_ai_approval_mailbox_poll_minutes"' ) );

// Poll interval cron schedule & rescheduling (default 5 min, configurable 1..60 min).
delete_option( 'presshub_ai_approval_mailbox_poll_minutes' );
$sched_default = $M::register_cron_schedule( [] );
am_check( 'register_cron_schedule defaults to 300 seconds (5 min)', isset( $sched_default[ $M::POLL_SCHEDULE ] ) && 300 === (int) $sched_default[ $M::POLL_SCHEDULE ]['interval'] );
update_option( 'presshub_ai_approval_mailbox_poll_minutes', 15 );
$sched_15 = $M::register_cron_schedule( [] );
am_check( 'register_cron_schedule reflects updated interval (15 min = 900s)', isset( $sched_15[ $M::POLL_SCHEDULE ] ) && 900 === (int) $sched_15[ $M::POLL_SCHEDULE ]['interval'] );
update_option( 'presshub_ai_approval_mailbox_poll_minutes', 5 );
$saved_opts = $GLOBALS['OPTIONS_STORE'];
$GLOBALS['OPTIONS_STORE']['presshub_ai_approval_mailbox_enabled'] = 1;
$GLOBALS['OPTIONS_STORE']['presshub_ai_approval_mailbox_host'] = 'imap.example.test';
$GLOBALS['OPTIONS_STORE']['presshub_ai_approval_mailbox_username'] = 'approvals@example.test';
$GLOBALS['OPTIONS_STORE']['presshub_ai_approval_mailbox_password'] = 'secret';
$GLOBALS['NEXT_SCHEDULED'] = [];
$GLOBALS['RECURRING_EVENTS'] = [];
$GLOBALS['CLEARED_HOOKS'] = [];
$M::sync_schedule();
$ev_poll = array_values( array_filter( $GLOBALS['RECURRING_EVENTS'], static function ( $e ) use ( $M ) { return ( $e['hook'] ?? '' ) === $M::POLL_HOOK; } ) );
am_check( 'sync_schedule uses the custom approval mailbox interval instead of hourly', 1 === count( $ev_poll ) && $M::POLL_SCHEDULE === ( $ev_poll[0]['recurrence'] ?? '' ) );
$GLOBALS['NEXT_SCHEDULED'][ $M::POLL_HOOK ] = time() + 300;
$M::reschedule();
$cleared_poll = array_values( array_filter( $GLOBALS['CLEARED_HOOKS'], static function ( $c ) use ( $M ) { return ( $c['hook'] ?? '' ) === $M::POLL_HOOK; } ) );
am_check( 'reschedule clears the existing poll hook before re-scheduling', count( $cleared_poll ) >= 1 );
$GLOBALS['OPTIONS_STORE'] = $saved_opts;
$GLOBALS['NEXT_SCHEDULED'] = [];
$GLOBALS['RECURRING_EVENTS'] = [];
$GLOBALS['CLEARED_HOOKS'] = [];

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
$GLOBALS['AM_PACK'] = $pack;
add_filter( 'presshub_ai_research_articles_evidence_pack', static function ( $pre, $d, $t ) { return $GLOBALS['AM_PACK']; }, 10, 3 );
$para = 'Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με στόχο την ασφάλεια πεζών και ποδηλάτων. Σύνοψη της ανακοίνωσης: τα έργα θα εκτελεστούν σε φάσεις και οι αρμόδιες υπηρεσίες θα ενημερώνουν καθημερινά το κοινό. Τοπικοί φορείς ζητούν διαφάνεια και έγκαιρη πληροφόρηση ενώ οι έμποροι εκφράζουν ανησυχία για την κίνηση πελατών στο κέντρο. ';
$body_full = '<h2>Οι αλλαγές στους δρόμους</h2><p>' . str_repeat( $para, 5 ) . ' <a href="https://news.example/a">Πρώτη πηγή</a></p><h2>Αντιδράσεις κατοίκων</h2><p>' . str_repeat( $para, 5 ) . ' <a href="https://news.example/b">Δεύτερη πηγή</a></p><h2>Τι αλλάζει από τη Δευτέρα</h2><p>' . str_repeat( $para, 5 ) . ' <a href="https://news.example/a">Πρώτη πηγή</a></p><p>Ο εκπρόσωπος δήλωσε: «Η αλλαγή ισχύει από τη Δευτέρα στην κεντρική λεωφόρο.» και παρέπεμψε στις ανακοινώσεις.</p>';
$article_json = wp_json_encode( [ 'headline' => 'Αλλαγές στους δρόμους της πόλης', 'summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο.', 'body' => $body_full, 'source_ids' => [ 'web1', 'web2' ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$comments_ans = wp_json_encode( [ 'decision' => 'revise', 'reason' => 'Σχόλια έκδοσης.', 'instructions' => 'Διόρθωσε την παράγραφο.' ], JSON_UNESCAPED_UNICODE );
$review_done = wp_json_encode( [ 'decision' => 'done', 'reason' => 'Έτοιμο.', 'instructions' => '', 'question' => '' ], JSON_UNESCAPED_UNICODE );
$good_qa = wp_json_encode( [ 'score' => 92, 'feedback' => 'Έτοιμο.', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'legal_issues' => [], 'seo' => [ 'seo_score' => 90, 'focus_keyphrase' => 'κυκλοφορία', 'summary' => 'Καλό.', 'suggestions' => [], 'suggested_tags' => [], 'suggested_meta_description' => '' ] ], JSON_UNESCAPED_UNICODE );
$review_none = wp_json_encode( [ 'departures' => [] ], JSON_UNESCAPED_UNICODE );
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
        // #582: mailbox comment revisions run only while research articles are on.
        'presshub_ai_research_articles_enabled' => 1,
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
        'presshub_ai_approval_mailbox_username' => 'approvals@example.test',
        'presshub_ai_approval_mailbox_password' => 's3cret<pw',
        'presshub_ai_approval_mailbox_smtp_host' => 'smtp.approval.test',
        'presshub_ai_approval_mailbox_smtp_port' => 587,
        'presshub_ai_approval_mailbox_smtp_encryption' => 'tls',
        'presshub_ai_approval_mailbox_sent_folder' => 'Sent',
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
    if ( empty( $o['no_reply_to'] ) ) {
        $reply_to = array_key_exists( 'reply_to', $o ) ? (string) $o['reply_to'] : $from;
        $headers[] = 'Reply-To: ' . $reply_to;
    }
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
am_check( 'mailbox off: approval email has no reply code/instructions, no Reply-To but still has a Message-ID for the sent record; state stores no reply code', false === strpos( (string) $off_mail['message'], 'Reply code:' ) && false === stripos( $off_headers, 'Reply-To:' ) && false !== stripos( $off_headers, 'Message-ID:' ) && '' === (string) ( $A::get_state( $p0 )['reply_code_hash'] ?? '' ) && 1 === count( $A::get_tokens( $p0 ) ) );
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
// Gmail-style reply with NO Reply-To header: accept when From matches the approver.
$enable_mailbox();
$p_nort = $make_post();
$start( $p_nort );
$info_nort = $extract_code();
$GLOBALS['SENT_EMAILS'] = [];
$client_nort = new AM_Fake_Imap_Client();
$client_nort->add( $reply_raw( [ 'no_reply_to' => true, 'subject' => 'Re: ' . $info_nort['subject'], 'text' => 'APPROVE', 'in_reply_to' => $info_nort['message_id'] ] ) );
$r_nort = ( new $M( $client_nort, $mailbox_cfg ) )->poll();
am_check( 'approval reply with no Reply-To header is accepted when From exactly matches the approver', 1 === (int) ( $r_nort['accepted'] ?? 0 ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $p_nort ]['post_status'] ?? '' ) && 'published' === get_post_meta( $p_nort, '_presshub_journalist_team_state', true ) && ! empty( $client_nort->moved ) );

// ---------------------------------------------------------------------
// 6. Rejection cases: all rejected, logged, notice, no state change.
// ---------------------------------------------------------------------
$reject_cases = [
    'other sender' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'from' => 'stranger@example.test', 'reply_to' => 'stranger@example.test', 'subject' => 'Re: ' . $info['subject'], 'text' => 'APPROVE', 'in_reply_to' => $info['message_id'] ] ); },
    'reply-to mismatch' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'from' => 'approver@example.test', 'reply_to' => 'other@example.test', 'subject' => 'Re: ' . $info['subject'], 'text' => 'APPROVE', 'in_reply_to' => $info['message_id'] ] ); },
    'spoofed From' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'from' => 'stranger@example.test', 'reply_to' => 'approver@example.test', 'subject' => 'Re: ' . $info['subject'], 'text' => 'APPROVE', 'in_reply_to' => $info['message_id'] ] ); },
    'empty reply-to header' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'from' => 'approver@example.test', 'reply_to' => '', 'subject' => 'Re: ' . $info['subject'], 'text' => 'APPROVE', 'in_reply_to' => $info['message_id'] ] ); },
    'malformed reply-to header' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'from' => 'approver@example.test', 'reply_to' => 'not-an-email', 'subject' => 'Re: ' . $info['subject'], 'text' => 'APPROVE', 'in_reply_to' => $info['message_id'] ] ); },
    'multi-address reply-to header' => static function ( array $info, $reply_raw ) { return $reply_raw( [ 'from' => 'approver@example.test', 'reply_to' => 'approver@example.test, other@example.test', 'subject' => 'Re: ' . $info['subject'], 'text' => 'APPROVE', 'in_reply_to' => $info['message_id'] ] ); },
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
$orch_ready = wp_json_encode( [ 'decision' => 'ready', 'reason' => 'revise with writer', 'issues' => [], 'open_doubts' => [], 'waivers' => [ 'fact_check' => [ 'waived' => true, 'reason' => 'Test fixture' ], 'legal_review' => [ 'waived' => true, 'reason' => 'Test fixture' ] ] ], JSON_UNESCAPED_UNICODE );
$queue_openai( [ $orch_ready, $article_json, $review_none, $good_qa ] );
$client_c = new AM_Fake_Imap_Client();
$client_c->add( $reply_raw( [ 'subject' => 'Re: ' . $infc['subject'], 'text' => "COMMENTS:\r\nΔιόρθωσε την πρώτη παράγραφο.", 'in_reply_to' => $infc['message_id'] ] ) );
$mc = new $M( $client_c, $mailbox_cfg );
$rc = $mc->poll();
$stc = $A::get_state( $pc );
$newmailc = $extract_code();
$c_pkg_mails = array_values( array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) ( $m['message'] ?? '' ), 'presshub_approval=' ); } ) );
$c_fwd_mails = array_values( array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) ( $m['subject'] ?? '' ), 'Editor response' ); } ) );
am_check( 'COMMENTS reply runs the orchestrator revision, forwards response, and sends a fresh round; token consumed once', 1 === (int) ( $rc['accepted'] ?? 0 ) && 1 === (int) ( $stc['comment_round'] ?? 0 ) && 'awaiting_approval' === ( $stc['approval_state'] ?? '' ) && 4 === count( $GLOBALS['AM_REQUESTS'] ) && '' !== $newmailc['code'] && $newmailc['code'] !== $infc['code'] && 1 === count( $c_pkg_mails ) && ! empty( $c_fwd_mails ) );
// #502 B: approval replies ignore question-style marker lines inside approval content.
$enable_mailbox();
$pmark = $make_post();
$start( $pmark );
$infmark = $extract_code();
$GLOBALS['SENT_EMAILS'] = [];
$queue_openai( [ $orch_ready, $article_json, $review_none, $good_qa ] );
$client_mark = new AM_Fake_Imap_Client();
$client_mark->add( $reply_raw( [ 'subject' => 'Re: ' . $infmark['subject'], 'text' => "COMMENTS:\r\nKeep the lead.\r\nSTOP\r\nCONTINUE\r\nWRITE NOW\r\nANSWER: not approval", 'in_reply_to' => $infmark['message_id'] ] ) );
$mmark = new $M( $client_mark, $mailbox_cfg );
$rmark = $mmark->poll();
$stmark = $A::get_state( $pmark );
am_check( '#502 B approval reply ignores question-style marker lines in COMMENTS content', 1 === (int) ( $rmark['accepted'] ?? 0 ) && 0 === (int) ( $rmark['rejected'] ?? 0 ) && 'comments' === ( $rmark['messages'][0]['action'] ?? '' ) && 1 === (int) ( $stmark['comment_round'] ?? 0 ) && 'awaiting_approval' === ( $stmark['approval_state'] ?? '' ) );
$enable_mailbox();
$pcor = $make_post();
$start( $pcor );
$infcor = $extract_code();
$GLOBALS['SENT_EMAILS'] = [];
$queue_openai( [ $review_none, $good_qa ] );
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
$queue_openai( [ $review_none, $low_qa ] );
$client_qa = new AM_Fake_Imap_Client();
$client_qa->add( $reply_raw( [ 'subject' => 'Re: ' . $infqa['subject'], 'text' => "CORRECTED VERSION:\r\n" . $cor_body, 'in_reply_to' => $infqa['message_id'] ] ) );
$mqa = new $M( $client_qa, $mailbox_cfg );
$rqa = $mqa->poll();
am_check( 'CORRECTED VERSION reply held by QA stays Pending/Held and notifies', 'pending' === ( $GLOBALS['POSTS_STORE'][ $pqa ]['post_status'] ?? '' ) && 'held' === get_post_meta( $pqa, '_presshub_journalist_team_state', true ) && 'held_qa' === ( $A::get_state( $pqa )['approval_state'] ?? '' ) && ! empty( $GLOBALS['SENT_EMAILS'] ) );

// ---------------------------------------------------------------------
// 7b. #502 slice B: question/escalation replies through the same mailbox.
// ---------------------------------------------------------------------
$Q  = 'PressHub_AI_Journalist_Questions';
$RA = 'PressHub_AI_Research_Articles';
$extract_qmail = static function (): array {
    foreach ( array_reverse( $GLOBALS['SENT_EMAILS'] ) as $mail ) {
        if ( preg_match( '/^Reply code:\s*([A-F0-9]{12})$/m', (string) ( $mail['message'] ?? '' ), $m ) ) {
            $headers = [];
            foreach ( (array) ( $mail['headers'] ?? [] ) as $h ) {
                if ( 0 === stripos( (string) $h, 'Message-ID:' ) ) { $headers['message-id'] = trim( preg_replace( '/^Message-ID:\s*/i', '', (string) $h ), " \t<>" ); }
                if ( 0 === stripos( (string) $h, 'Reply-To:' ) ) { $headers['reply-to'] = trim( preg_replace( '/^Reply-To:\s*/i', '', (string) $h ) ); }
            }
            return [ 'code' => $m[1], 'message_id' => (string) ( $headers['message-id'] ?? '' ), 'reply_to' => (string) ( $headers['reply-to'] ?? '' ), 'subject' => (string) ( $mail['subject'] ?? '' ), 'message' => (string) ( $mail['message'] ?? '' ), 'headers' => (array) ( $mail['headers'] ?? [] ) ];
        }
    }
    return [ 'code' => '', 'message_id' => '', 'reply_to' => '', 'subject' => '', 'message' => '', 'headers' => [] ];
};
$seed_q_run = static function ( string $date, int $post_id, array $question, string $status = 'waiting_question' ) use ( $RA, $topic ): void {
    $t = array_merge( $topic, [
        'slug' => (string) ( $question['topic_key'] ?? 'roads' ),
        'topic_key' => (string) ( $question['topic_key'] ?? 'roads' ),
        'status' => $status,
        'post_id' => $post_id,
        'question_id' => (int) ( $question['id'] ?? 0 ),
        'path' => 'orchestrator',
        'round' => 1,
        'attempts' => 0,
        'error' => '',
        'next_at' => 0,
    ] );
    $RA::save_run_state( $date, [ 'date' => $date, 'status' => 'running', 'step' => 'draft', 'topics' => [ $t ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
};
$audit_events = static function (): string {
    global $wpdb;
    $out = '';
    foreach ( (array) ( $wpdb->tables ?? [] ) as $tname => $trows ) {
        if ( false !== strpos( (string) $tname, 'audit' ) ) {
            $out .= wp_json_encode( $trows, JSON_UNESCAPED_UNICODE );
        }
    }
    return $out;
};
$q_answer_ok = $static = null;

// Valid answer reply: accepted, confirmation to recipient only, audit without raw code.
$enable_mailbox();
$Q::set_now( null );
$qdate = '2026-12-21';
$q_post = 810;
$GLOBALS['POSTS_STORE'][ $q_post ] = [ 'ID' => $q_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα ερώτησης email', 'post_content' => '' ];
$qrow = $Q::ask( [ 'post_id' => $q_post, 'work_key' => $qdate . ':q1', 'date' => $qdate, 'topic_key' => 'q1', 'question' => 'Ισχύει η αλλαγή;', 'reason' => 'Χρειάζεται επιβεβαίωση.', 'blocking' => true ] );
$seed_q_run( $qdate, $q_post, $qrow );
$qmail = $extract_qmail();
$GLOBALS['SENT_EMAILS'] = [];
$c_ok = new AM_Fake_Imap_Client();
$c_ok->add( $reply_raw( [ 'from' => 'approver@example.test', 'reply_to' => 'approver@example.test', 'subject' => 'Re: ' . $qmail['subject'], 'text' => 'ANSWER: Ισχύει από τη Δευτέρα.', 'in_reply_to' => $qmail['message_id'] ] ) );
$m_ok = new $M( $c_ok, $mailbox_cfg );
$r_ok = $m_ok->poll();
$q_after = $Q::get_question( (int) $qrow['id'] );
$q_run = $RA::get_run_state( $qdate );
$q_audit = $audit_events();
$conf_mails = array_values( array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== stripos( (string) ( $m['subject'] ?? '' ), 'Question reply accepted' ); } ) );
$conf = $conf_mails[0] ?? [];
am_check( '#502 B valid question reply records the answer once, resumes the topic, confirms the recipient and moves the mail', 1 === (int) ( $r_ok['accepted'] ?? 0 ) && 'answered' === ( $q_after['status'] ?? '' ) && false !== strpos( (string) ( $q_after['answer'] ?? '' ), 'Δευτέρα' ) && 'email' === ( $q_after['answered_via'] ?? '' ) && 'answer' === ( $q_after['run_action'] ?? '' ) && 0 < (int) ( $q_after['reply_used_at'] ?? 0 ) && 'pending' === ( $q_run['topics'][0]['status'] ?? '' ) && 'answer' === ( $q_run['topics'][0]['resume_action'] ?? '' ) && 'approver@example.test' === ( $conf['to'] ?? '' ) && false !== stripos( (string) ( $conf['subject'] ?? '' ), 'Question reply accepted' ) && false !== strpos( (string) ( $conf['message'] ?? '' ), 'answer recorded' ) && false === strpos( (string) ( $conf['message'] ?? '' ), 'Δευτέρα' ) && ! empty( $c_ok->moved ) && false !== strpos( $q_audit, 'journalist_question_reply_accepted' ) && false === strpos( $q_audit, $qmail['code'] ) );
// Gmail-style question reply with NO Reply-To header: accepted when From exactly matches.
$enable_mailbox();
$Q::set_now( null );
$qdate_n = '2026-12-23';
$q_post_n = 811;
$GLOBALS['POSTS_STORE'][ $q_post_n ] = [ 'ID' => $q_post_n, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα χωρίς Reply-To', 'post_content' => '' ];
$qrow_n = $Q::ask( [ 'post_id' => $q_post_n, 'work_key' => $qdate_n . ':qn', 'date' => $qdate_n, 'topic_key' => 'qn', 'question' => 'Ισχύει;', 'reason' => 'Χρειάζεται επιβεβαίωση.', 'blocking' => true ] );
$seed_q_run( $qdate_n, $q_post_n, $qrow_n );
$qmail_n = $extract_qmail();
$GLOBALS['SENT_EMAILS'] = [];
$client_nort_q = new AM_Fake_Imap_Client();
$client_nort_q->add( $reply_raw( [ 'no_reply_to' => true, 'from' => 'approver@example.test', 'subject' => 'Re: ' . $qmail_n['subject'], 'text' => 'ANSWER: Ισχύει χωρίς Reply-To.', 'in_reply_to' => $qmail_n['message_id'] ] ) );
$r_nort_q = ( new $M( $client_nort_q, $mailbox_cfg ) )->poll();
$q_after_n = $Q::get_question( (int) $qrow_n['id'] );
am_check( 'question reply with no Reply-To header is accepted when From exactly matches the approver', 1 === (int) ( $r_nort_q['accepted'] ?? 0 ) && 'answered' === ( $q_after_n['status'] ?? '' ) && false !== strpos( (string) ( $q_after_n['answer'] ?? '' ), 'χωρίς Reply-To' ) && ! empty( $client_nort_q->moved ) );
// Replay after acceptance is rejected as used and does not change the answer.
$GLOBALS['SENT_EMAILS'] = [];
$c_rep2 = new AM_Fake_Imap_Client();
$c_rep2->add( $reply_raw( [ 'subject' => 'Re: ' . $qmail['subject'], 'text' => 'ANSWER: Άλλη απάντηση.', 'in_reply_to' => $qmail['message_id'] ] ) );
$m_rep2 = new $M( $c_rep2, $mailbox_cfg );
$r_rep2 = $m_rep2->poll();
$q_after2 = $Q::get_question( (int) $qrow['id'] );
$rep_notice = $GLOBALS['SENT_EMAILS'][0] ?? [];
am_check( '#502 B replayed question reply is rejected as used, keeps the first answer, notices the recipient only', 1 === (int) ( $r_rep2['rejected'] ?? 0 ) && 'question_reply_used' === ( $r_rep2['messages'][0]['reason'] ?? '' ) && false !== strpos( (string) ( $q_after2['answer'] ?? '' ), 'Δευτέρα' ) && 'approver@example.test' === ( $rep_notice['to'] ?? '' ) && false !== stripos( (string) ( $rep_notice['subject'] ?? '' ), 'Question reply not accepted' ) && false !== strpos( (string) ( $rep_notice['message'] ?? '' ), 'WordPress link' ) );

// Rejection cases for resolved question replies: no state change, question audit/notice, never From.
$q_rejects = [
    'other sender'       => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'from' => 'other@example.test', 'reply_to' => 'other@example.test', 'subject' => 'Re: ' . $q['subject'], 'text' => 'ANSWER: x', 'in_reply_to' => $q['message_id'] ] ); },
    'reply-to mismatch'  => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'from' => 'approver@example.test', 'reply_to' => 'other@example.test', 'subject' => 'Re: ' . $q['subject'], 'text' => 'ANSWER: x', 'in_reply_to' => $q['message_id'] ] ); },
    'spoofed From'       => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'from' => 'other@example.test', 'reply_to' => 'approver@example.test', 'subject' => 'Re: ' . $q['subject'], 'text' => 'ANSWER: x', 'in_reply_to' => $q['message_id'] ] ); },
    'empty reply-to header' => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'from' => 'approver@example.test', 'reply_to' => '', 'subject' => 'Re: ' . $q['subject'], 'text' => 'ANSWER: x', 'in_reply_to' => $q['message_id'] ] ); },
    'malformed reply-to header' => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'from' => 'approver@example.test', 'reply_to' => 'not-an-email', 'subject' => 'Re: ' . $q['subject'], 'text' => 'ANSWER: x', 'in_reply_to' => $q['message_id'] ] ); },
    'multi-address reply-to header' => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'from' => 'approver@example.test', 'reply_to' => 'approver@example.test, other@example.test', 'subject' => 'Re: ' . $q['subject'], 'text' => 'ANSWER: x', 'in_reply_to' => $q['message_id'] ] ); },
    'wrong thread'       => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $q['subject'], 'text' => 'ANSWER: x', 'in_reply_to' => 'other-message@example.test' ] ); },
    'auth fail'          => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $q['subject'], 'text' => 'ANSWER: x', 'in_reply_to' => $q['message_id'], 'auth' => 'mx.example; spf=fail; dkim=pass; dmarc=pass' ] ); },
    'html only'          => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $q['subject'], 'text' => '<p>ANSWER: x</p>', 'ctype' => 'text/html; charset=UTF-8', 'in_reply_to' => $q['message_id'] ] ); },
    'attachment'         => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $q['subject'], 'ctype' => 'multipart/mixed; boundary="b1"', 'in_reply_to' => $q['message_id'], 'text' => "--b1\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nANSWER: x\r\n--b1\r\nContent-Type: application/octet-stream; name=\"x.bin\"\r\nContent-Disposition: attachment; filename=\"x.bin\"\r\nContent-Transfer-Encoding: base64\r\n\r\nAAAA\r\n--b1--" ] ); },
    'forwarded'          => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'subject' => 'Fwd: ' . $q['subject'], 'text' => 'ANSWER: x', 'in_reply_to' => $q['message_id'] ] ); },
    'missing marker'     => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $q['subject'], 'text' => 'just a note', 'in_reply_to' => $q['message_id'] ] ); },
    'several markers'    => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $q['subject'], 'text' => "ANSWER: x\r\nSTOP", 'in_reply_to' => $q['message_id'] ] ); },
    'approval marker'    => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $q['subject'], 'text' => 'APPROVE', 'in_reply_to' => $q['message_id'] ] ); },
    'wrong marker kind'  => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $q['subject'], 'text' => 'CONTINUE', 'in_reply_to' => $q['message_id'] ] ); },
    'empty answer'       => static function ( array $q, $reply_raw ) { return $reply_raw( [ 'subject' => 'Re: ' . $q['subject'], 'text' => 'ANSWER:', 'in_reply_to' => $q['message_id'] ] ); },
];
$qp = 820;
foreach ( $q_rejects as $label => $builder ) {
    $enable_mailbox();
    $Q::set_now( null );
    $qdate2 = '2026-12-22';
    $GLOBALS['POSTS_STORE'][ $qp ] = [ 'ID' => $qp, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα ' . $label, 'post_content' => '' ];
    $qr = $Q::ask( [ 'post_id' => $qp, 'work_key' => $qdate2 . ':r' . $qp, 'date' => $qdate2, 'topic_key' => 'r' . $qp, 'question' => 'Ερώτηση;', 'reason' => 'Λόγος.', 'blocking' => true ] );
    $seed_q_run( $qdate2, $qp, $qr );
    $qm = $extract_qmail();
    $GLOBALS['SENT_EMAILS'] = [];
    $client_bad_q = new AM_Fake_Imap_Client();
    $client_bad_q->add( $builder( $qm, $reply_raw ) );
    $mbad_q = new $M( $client_bad_q, $mailbox_cfg );
    $rbad_q = $mbad_q->poll();
    $qa = $Q::get_question( (int) $qr['id'] );
    $notice_q = $GLOBALS['SENT_EMAILS'][0] ?? [];
    $events_q = $audit_events();
    am_check( "#502 B reject ({$label}): no state, pending/unused, question audit+notice to recipient, moved", 1 === (int) ( $rbad_q['rejected'] ?? 0 ) && empty( $rbad_q['accepted'] ) && 'pending' === ( $qa['status'] ?? '' ) && 0 === (int) ( $qa['reply_used_at'] ?? 0 ) && 'approver@example.test' === ( $notice_q['to'] ?? '' ) && false !== stripos( (string) ( $notice_q['subject'] ?? '' ), 'Question reply not accepted' ) && false !== strpos( $events_q, 'journalist_question_reply_rejected' ) && false === strpos( $events_q, $qm['code'] ) && ! empty( $client_bad_q->moved ) );
    $qp++;
}
// Unresolved question-like mail (question subject, no code) routes to question audit/notice, not approval.
$enable_mailbox();
$GLOBALS['SENT_EMAILS'] = [];
$client_unres = new AM_Fake_Imap_Client();
$client_unres->add( $reply_raw( [ 'subject' => 'Re: [PressHub] Question on research article: Κάτι', 'text' => 'ANSWER: χωρίς κωδικό' ] ) );
$m_unres = new $M( $client_unres, $mailbox_cfg );
$r_unres = $m_unres->poll();
$unres_notice = $GLOBALS['SENT_EMAILS'][0] ?? [];
$unres_audit = $audit_events();
am_check( '#502 B unresolved question-like mail is audited as question rejection and noticed via internal fallback, never From', 1 === (int) ( $r_unres['rejected'] ?? 0 ) && 'reply_code_missing' === ( $r_unres['messages'][0]['reason'] ?? '' ) && 'approver@example.test' === ( $unres_notice['to'] ?? '' ) && false !== stripos( (string) ( $unres_notice['subject'] ?? '' ), 'Question reply not accepted' ) && false !== strpos( $unres_audit, 'journalist_question_reply_rejected' ) );
// Both-type code: unresolved question-like notice goes to internal fallback, never stored recipient or From.
$enable_mailbox();
$Q::set_now( null );
$bt_date = '2026-12-26';
$bt_post = 853;
$GLOBALS['POSTS_STORE'][ $bt_post ] = [ 'ID' => $bt_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα διπλού τύπου', 'post_content' => '' ];
$bt_q = $Q::ask( [ 'post_id' => $bt_post, 'work_key' => $bt_date . ':bt', 'date' => $bt_date, 'topic_key' => 'bt', 'question' => 'Διπλός τύπος;', 'reason' => 'Λόγος.', 'blocking' => true ] );
$seed_q_run( $bt_date, $bt_post, $bt_q );
$bt_mail = $extract_qmail();
$Q::update_question( (int) $bt_q['id'], [ 'reply_user_id' => 10, 'reply_user_is_approver' => 0 ] );
$bt_app_post = $make_post();
$start( $bt_app_post );
$bt_tokens = $A::get_tokens( $bt_app_post );
global $wpdb;
if ( ! empty( $bt_tokens[0]['id'] ) ) {
    $wpdb->update( $A::table(), [ 'reply_code_hash' => hash( 'sha256', $bt_mail['code'] ) ], [ 'id' => (int) $bt_tokens[0]['id'] ] );
}
$GLOBALS['SENT_EMAILS'] = [];
$cbt = new AM_Fake_Imap_Client();
$cbt->add( $reply_raw( [ 'from' => 'other@example.test', 'reply_to' => 'other@example.test', 'subject' => 'Re: ' . $bt_mail['subject'], 'text' => 'ANSWER: x', 'in_reply_to' => $bt_mail['message_id'] ] ) );
$rbt = ( new $M( $cbt, $mailbox_cfg ) )->poll();
$bt_notice = $GLOBALS['SENT_EMAILS'][0] ?? [];
$bt_audit = $audit_events();
$bt_after = $Q::get_question( (int) $bt_q['id'] );
am_check( '#502 B both-type code rejects ambiguous type and notices internal fallback, never stored recipient or From', 1 === (int) ( $rbt['rejected'] ?? 0 ) && 'reply_code_ambiguous_type' === ( $rbt['messages'][0]['reason'] ?? '' ) && 'approver@example.test' === ( $bt_notice['to'] ?? '' ) && 'other@example.test' !== ( $bt_notice['to'] ?? '' ) && 'pending' === ( $bt_after['status'] ?? '' ) && 0 === (int) ( $bt_after['reply_used_at'] ?? 0 ) && 0 === (int) ( $rbt['messages'][0]['question_id'] ?? -1 ) && false !== strpos( $bt_audit, 'journalist_question_reply_rejected' ) && false === strpos( $bt_audit, $bt_mail['code'] ) );
$GLOBALS['SENT_EMAILS'] = [];
$cbt2 = new AM_Fake_Imap_Client();
$cbt2->add( $reply_raw( [ 'from' => 'other@example.test', 'reply_to' => 'other@example.test', 'subject' => 'Re: ' . $bt_mail['subject'], 'text' => '<p>ANSWER: x</p>', 'ctype' => 'text/html; charset=UTF-8', 'in_reply_to' => $bt_mail['message_id'] ] ) );
$rbt2 = ( new $M( $cbt2, $mailbox_cfg ) )->poll();
$bt_notice2 = $GLOBALS['SENT_EMAILS'][0] ?? [];
$bt_audit2 = $audit_events();
am_check( '#502 B structural-error reply matching both types notices internal fallback, not stored recipient', 1 === (int) ( $rbt2['rejected'] ?? 0 ) && 'html_only' === ( $rbt2['messages'][0]['reason'] ?? '' ) && 'approver@example.test' === ( $bt_notice2['to'] ?? '' ) && 'other@example.test' !== ( $bt_notice2['to'] ?? '' ) && 0 === (int) ( $rbt2['messages'][0]['question_id'] ?? -1 ) && false !== strpos( $bt_audit2, 'journalist_question_reply_rejected' ) );
// Expired and stale questions reject without claiming.
$enable_mailbox();
$Q::set_now( null );
$qdate3 = '2026-12-23';
$exp_post = 850;
$GLOBALS['POSTS_STORE'][ $exp_post ] = [ 'ID' => $exp_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα λήξης email', 'post_content' => '' ];
$exp_q = $Q::ask( [ 'post_id' => $exp_post, 'work_key' => $qdate3 . ':exp', 'date' => $qdate3, 'topic_key' => 'exp', 'question' => 'Λήξη;', 'reason' => 'Λόγος.', 'blocking' => true ] );
$seed_q_run( $qdate3, $exp_post, $exp_q );
$exp_mail = $extract_qmail();
$Q::set_now( (int) $exp_q['expires_at'] + 10 );
$GLOBALS['SENT_EMAILS'] = [];
$cexp = new AM_Fake_Imap_Client();
$cexp->add( $reply_raw( [ 'subject' => 'Re: ' . $exp_mail['subject'], 'text' => 'ANSWER: x', 'in_reply_to' => $exp_mail['message_id'] ] ) );
$mexpq = new $M( $cexp, $mailbox_cfg );
$rexpq = $mexpq->poll();
$Q::set_now( null );
$exp_after_q = $Q::get_question( (int) $exp_q['id'] );
am_check( '#502 B expired question reply is rejected with no late answer/state change', 1 === (int) ( $rexpq['rejected'] ?? 0 ) && 'question_reply_expired' === ( $rexpq['messages'][0]['reason'] ?? '' ) && 'pending' === ( $exp_after_q['status'] ?? '' ) && 0 === (int) ( $exp_after_q['reply_used_at'] ?? 0 ) && '' === (string) ( $exp_after_q['late_answer'] ?? '' ) );
$stale_post = 851;
$GLOBALS['POSTS_STORE'][ $stale_post ] = [ 'ID' => $stale_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα stale email', 'post_content' => '' ];
$stale_q = $Q::ask( [ 'post_id' => $stale_post, 'work_key' => $qdate3 . ':stale', 'date' => $qdate3, 'topic_key' => 'stale', 'question' => 'Stale;', 'reason' => 'Λόγος.', 'blocking' => true ] );
$seed_q_run( $qdate3, $stale_post, $stale_q, 'failed' );
$stale_mail = $extract_qmail();
$GLOBALS['SENT_EMAILS'] = [];
$cstale = new AM_Fake_Imap_Client();
$cstale->add( $reply_raw( [ 'subject' => 'Re: ' . $stale_mail['subject'], 'text' => 'ANSWER: x', 'in_reply_to' => $stale_mail['message_id'] ] ) );
$mstale = new $M( $cstale, $mailbox_cfg );
$rstale = $mstale->poll();
$stale_after_q = $Q::get_question( (int) $stale_q['id'] );
am_check( '#502 B stale topic rejects before claiming and leaves reply_used_at at 0', 1 === (int) ( $rstale['rejected'] ?? 0 ) && 'question_stale' === ( $rstale['messages'][0]['reason'] ?? '' ) && 'pending' === ( $stale_after_q['status'] ?? '' ) && 0 === (int) ( $stale_after_q['reply_used_at'] ?? 0 ) );
// Inactive recipient (removed from approvers) is rejected.
$enable_mailbox( [ 'presshub_ai_research_approvers' => [ 10 ] ] );
// Recipient for ask is approver 10, but stored recipient will be 10; to test removal, seed with 9 then change approvers after ask.
$inact_post = 852;
$GLOBALS['POSTS_STORE'][ $inact_post ] = [ 'ID' => $inact_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα ανενεργού', 'post_content' => '' ];
$Q::set_now( null );
$inact_q = $Q::ask( [ 'post_id' => $inact_post, 'work_key' => $qdate3 . ':inact', 'date' => $qdate3, 'topic_key' => 'inact', 'question' => 'Inactive;', 'reason' => 'Λόγος.', 'blocking' => true ] );
$seed_q_run( $qdate3, $inact_post, $inact_q );
$inact_mail = $extract_qmail();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9 ];
$GLOBALS['SENT_EMAILS'] = [];
$cinact = new AM_Fake_Imap_Client();
$cinact->add( $reply_raw( [ 'from' => 'other@example.test', 'reply_to' => 'other@example.test', 'subject' => 'Re: ' . $inact_mail['subject'], 'text' => 'ANSWER: x', 'in_reply_to' => $inact_mail['message_id'] ] ) );
$minact = new $M( $cinact, $mailbox_cfg );
$rinact = $minact->poll();
$inact_after = $Q::get_question( (int) $inact_q['id'] );
am_check( '#502 B removed approver is rejected as recipient_inactive with no claim', 1 === (int) ( $rinact['rejected'] ?? 0 ) && 'recipient_inactive' === ( $rinact['messages'][0]['reason'] ?? '' ) && 'pending' === ( $inact_after['status'] ?? '' ) && 0 === (int) ( $inact_after['reply_used_at'] ?? 0 ) );
// Email markers drive run actions: CONTINUE, WRITE NOW, STOP.
$act_date = '2026-12-24';
$action_mail = static function ( string $date, int $post_id, string $reason, string $code_state, string $text, string $action ) use ( $enable_mailbox, $Q, $RA, $seed_q_run, $extract_qmail, $reply_raw, $M, $mailbox_cfg, $topic ): array {
    $enable_mailbox();
    $Q::set_now( null );
    $GLOBALS['POSTS_STORE'][ $post_id ] = [ 'ID' => $post_id, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα ' . $action, 'post_content' => '' ];
    $notice = [ 'code' => $code_state, 'message' => 'Stopped.', 'details' => [], 'post_id' => $post_id, 'date' => $date, 'round' => 1, 'article_turns' => 2, 'round_turns' => 2, 'cost_article_usd' => 0.1, 'cost_day_usd' => 0.1, 'limits' => [ 'max_turns_per_article' => 20, 'max_turns_per_round' => 8, 'round_max_searches' => 2 ], 'created_at' => gmdate( 'Y-m-d H:i:s' ) ];
    $q = $Q::ask( [ 'post_id' => $post_id, 'work_key' => $date . ':' . $action . $post_id, 'date' => $date, 'topic_key' => $action . $post_id, 'question' => 'Action?', 'reason' => $reason, 'blocking' => false, 'state' => [ 'orchestrator_notice' => $notice ] ] );
    $seed_q_run( $date, $post_id, $q );
    $qm = $extract_qmail();
    $GLOBALS['SENT_EMAILS'] = [];
    $client = new AM_Fake_Imap_Client();
    $client->add( $reply_raw( [ 'subject' => 'Re: ' . $qm['subject'], 'text' => $text, 'in_reply_to' => $qm['message_id'] ] ) );
    $mailbox = new $M( $client, $mailbox_cfg );
    $res = $mailbox->poll();
    return [ 'res' => $res, 'q' => $Q::get_question( (int) $q['id'] ), 'run' => $RA::get_run_state( $date ), 'mails' => $GLOBALS['SENT_EMAILS'] ];
};
$c_cont = $action_mail( $act_date, 860, 'max_turns_per_round', 'max_turns_per_round', 'CONTINUE', 'continue' );
am_check( '#502 B CONTINUE reply records answer and sets topic next-round action', 1 === (int) ( $c_cont['res']['accepted'] ?? 0 ) && 'CONTINUE' === ( $c_cont['q']['answer'] ?? '' ) && 'continue' === ( $c_cont['q']['run_action'] ?? '' ) && 'pending' === ( $c_cont['run']['topics'][0]['status'] ?? '' ) && 'continue' === ( $c_cont['run']['topics'][0]['resume_action'] ?? '' ) && 2 === (int) ( $c_cont['run']['topics'][0]['round'] ?? 0 ) && false !== stripos( (string) ( $c_cont['mails'][0]['message'] ?? '' ), 'CONTINUE' ) );
$c_write = $action_mail( $act_date, 861, 'stuck_or_unsure', 'stuck_or_unsure', 'WRITE NOW', 'write_now' );
am_check( '#502 B WRITE NOW reply records answer and sets topic resume write_now', 1 === (int) ( $c_write['res']['accepted'] ?? 0 ) && 'WRITE NOW' === ( $c_write['q']['answer'] ?? '' ) && 'write_now' === ( $c_write['q']['run_action'] ?? '' ) && 'pending' === ( $c_write['run']['topics'][0]['status'] ?? '' ) && 'write_now' === ( $c_write['run']['topics'][0]['resume_action'] ?? '' ) );
$c_stop = $action_mail( $act_date, 862, 'stuck_or_unsure', 'stuck_or_unsure', 'STOP', 'stop' );
am_check( '#502 B STOP reply drops the topic/run with no step event', 1 === (int) ( $c_stop['res']['accepted'] ?? 0 ) && 'declined' === ( $c_stop['q']['status'] ?? '' ) && 'stop' === ( $c_stop['q']['run_action'] ?? '' ) && 'dropped' === ( $c_stop['run']['topics'][0]['status'] ?? '' ) && 'done' === ( $c_stop['run']['status'] ?? '' ) && false !== stripos( (string) ( $c_stop['mails'][0]['message'] ?? '' ), 'STOP' ) );
$c_cost_stop = $action_mail( '2026-12-25', 863, 'max_cost_per_article', 'max_cost_per_article', 'STOP', 'stop' );
am_check( '#502 B cost-limit STOP reply is accepted and drops the topic', 1 === (int) ( $c_cost_stop['res']['accepted'] ?? 0 ) && 'dropped' === ( $c_cost_stop['run']['topics'][0]['status'] ?? '' ) );
// Cost-limit CONTINUE is rejected with no claim.
$enable_mailbox();
$Q::set_now( null );
$ccq_date = '2026-12-25';
$ccq_post = 864;
$GLOBALS['POSTS_STORE'][ $ccq_post ] = [ 'ID' => $ccq_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα κόστους', 'post_content' => '' ];
$ccq_notice = [ 'code' => 'max_cost_per_day', 'message' => 'Cost.', 'details' => [], 'post_id' => $ccq_post, 'date' => $ccq_date, 'round' => 1, 'article_turns' => 2, 'round_turns' => 2, 'cost_article_usd' => 9, 'cost_day_usd' => 9, 'limits' => [ 'max_turns_per_article' => 20, 'max_turns_per_round' => 8, 'max_cost_per_article' => 10, 'max_cost_per_day' => 10 ], 'created_at' => gmdate( 'Y-m-d H:i:s' ) ];
$ccq = $Q::ask( [ 'post_id' => $ccq_post, 'work_key' => $ccq_date . ':ccq', 'date' => $ccq_date, 'topic_key' => 'ccq', 'question' => 'Cost?', 'reason' => 'max_cost_per_day', 'blocking' => false, 'state' => [ 'orchestrator_notice' => $ccq_notice ] ] );
$seed_q_run( $ccq_date, $ccq_post, $ccq );
$ccq_mail = $extract_qmail();
$GLOBALS['SENT_EMAILS'] = [];
$ccq_c = new AM_Fake_Imap_Client();
$ccq_c->add( $reply_raw( [ 'subject' => 'Re: ' . $ccq_mail['subject'], 'text' => 'CONTINUE', 'in_reply_to' => $ccq_mail['message_id'] ] ) );
$ccq_m = new $M( $ccq_c, $mailbox_cfg );
$ccq_r = $ccq_m->poll();
$ccq_after = $Q::get_question( (int) $ccq['id'] );
$ccq_notice = $GLOBALS['SENT_EMAILS'][0] ?? [];
am_check( '#502 B cost-limit CONTINUE reply rejects with cost-cap reason, no claim', 1 === (int) ( $ccq_r['rejected'] ?? 0 ) && 'question_marker_cost_limit' === ( $ccq_r['messages'][0]['reason'] ?? '' ) && 'pending' === ( $ccq_after['status'] ?? '' ) && 0 === (int) ( $ccq_after['reply_used_at'] ?? 0 ) && false !== stripos( (string) ( $ccq_notice['message'] ?? '' ), 'cost caps are not raised by email' ) && false !== stripos( (string) ( $ccq_notice['message'] ?? '' ), 'Settings' ) && false !== stripos( (string) ( $ccq_notice['message'] ?? '' ), 'STOP' ) );
$GLOBALS['SENT_EMAILS'] = [];
$ccw_c = new AM_Fake_Imap_Client();
$ccw_c->add( $reply_raw( [ 'subject' => 'Re: ' . $ccq_mail['subject'], 'text' => 'WRITE NOW', 'in_reply_to' => $ccq_mail['message_id'] ] ) );
$ccw_r = ( new $M( $ccw_c, $mailbox_cfg ) )->poll();
$ccw_after = $Q::get_question( (int) $ccq['id'] );
$ccw_notice = $GLOBALS['SENT_EMAILS'][0] ?? [];
am_check( '#502 B cost-limit WRITE NOW reply rejects with cost-cap reason, no claim', 1 === (int) ( $ccw_r['rejected'] ?? 0 ) && 'question_marker_cost_limit' === ( $ccw_r['messages'][0]['reason'] ?? '' ) && 'pending' === ( $ccw_after['status'] ?? '' ) && 0 === (int) ( $ccw_after['reply_used_at'] ?? 0 ) && false !== stripos( (string) ( $ccw_notice['message'] ?? '' ), 'cost caps are not raised by email' ) );

// Single-editor email COMMENTS reply with 2 approvers triggers revision immediately & forwards comment to all editors.
$enable_mailbox();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9, 10 ];
$pmulti = $make_post();
$start( $pmulti );
$infmulti = '';
$midmulti = '';
$submulti = '';
foreach ( $GLOBALS['SENT_EMAILS'] as $mm_mail ) {
    if ( 'approver@example.test' === ( $mm_mail['to'] ?? '' ) && preg_match( '/\[reply-code:\s*([A-F0-9]{12})\]/i', (string) ( $mm_mail['subject'] ?? '' ), $mc_m ) ) {
        $infmulti = strtoupper( $mc_m[1] );
        $submulti = (string) ( $mm_mail['subject'] ?? '' );
        foreach ( (array) ( $mm_mail['headers'] ?? [] ) as $hh ) {
            if ( preg_match( '/^Message-ID:\s*(.+)$/i', (string) $hh, $mhh ) ) {
                $midmulti = trim( $mhh[1] );
            }
        }
    }
}
$GLOBALS['SENT_EMAILS'] = [];
$queue_openai( [ $orch_ready, $article_json, $review_none, $good_qa ] );
$cmulti = new AM_Fake_Imap_Client();
$cmulti->add( $reply_raw( [ 'subject' => 'Re: ' . $submulti, 'text' => "COMMENTS:\r\nΠροσθέστε περισσότερα στοιχεία.", 'in_reply_to' => $midmulti ] ) );
$rmulti = ( new $M( $cmulti, $mailbox_cfg ) )->poll();
$multi_fwd = array_values( array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) ( $m['subject'] ?? '' ), 'Editor response' ); } ) );
$multi_fwd_tos = array_column( $multi_fwd, 'to' );
am_check( 'multi-approver email COMMENTS reply immediately revises and forwards to other editors', 1 === (int) ( $rmulti['accepted'] ?? 0 ) && in_array( 'other@example.test', $multi_fwd_tos, true ) && false !== strpos( implode( "\n", array_column( $multi_fwd, 'message' ) ), 'Προσθέστε περισσότερα στοιχεία.' ) );

// Turn-limit email CONTINUE at 2× max turns is rejected with question_turn_limit_maxed (no claim).
$enable_mailbox();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9 ];
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_article'] = 8;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_max_turns_per_round']   = 8;
$Q::set_now( null );
$max_date = '2026-12-26';
$max_post = 865;
$GLOBALS['POSTS_STORE'][ $max_post ] = [ 'ID' => $max_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα 2x ορίου', 'post_content' => '' ];
update_post_meta( $max_post, '_presshub_research_orchestrator_usage', [ 'article_turns' => 16, 'round' => 2, 'round_turns' => 8, 'round_searches' => 0, 'extra_turns' => 8, 'extra_round_turns' => 0, 'cost_article_usd' => 0.1 ] );
$max_notice = [ 'code' => 'max_turns_per_round', 'message' => 'Limit.', 'details' => [], 'post_id' => $max_post, 'date' => $max_date, 'round' => 2, 'article_turns' => 16, 'round_turns' => 8, 'cost_article_usd' => 0.1, 'cost_day_usd' => 0.1, 'limits' => [ 'max_turns_per_article' => 8, 'max_turns_per_round' => 8, 'round_max_searches' => 2 ], 'created_at' => gmdate( 'Y-m-d H:i:s' ) ];
$max_q = $Q::ask( [ 'post_id' => $max_post, 'work_key' => $max_date . ':maxq', 'date' => $max_date, 'topic_key' => 'maxq', 'question' => 'Maxed?', 'reason' => 'max_turns_per_round', 'blocking' => false, 'state' => [ 'orchestrator_notice' => $max_notice ] ] );
$seed_q_run( $max_date, $max_post, $max_q );
$max_mail = $extract_qmail();
$GLOBALS['SENT_EMAILS'] = [];
$max_c = new AM_Fake_Imap_Client();
$max_c->add( $reply_raw( [ 'subject' => 'Re: ' . $max_mail['subject'], 'text' => 'CONTINUE', 'in_reply_to' => $max_mail['message_id'] ] ) );
$max_r = ( new $M( $max_c, $mailbox_cfg ) )->poll();
$max_after = $Q::get_question( (int) $max_q['id'] );
$max_rej = $GLOBALS['SENT_EMAILS'][0] ?? [];
am_check( 'turn-limit CONTINUE reply at 2x max turns is rejected with question_turn_limit_maxed and no claim', 1 === (int) ( $max_r['rejected'] ?? 0 ) && 'question_turn_limit_maxed' === ( $max_r['messages'][0]['reason'] ?? '' ) && 'pending' === ( $max_after['status'] ?? '' ) && 0 === (int) ( $max_after['reply_used_at'] ?? 0 ) && false !== stripos( (string) ( $max_rej['message'] ?? '' ), 'twice the maximum turn limit' ) );

// Multi-approver question email reply forwards the response to the other editor(s) while confirming to the sender.
$enable_mailbox();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9, 10 ];
$Q::set_now( null );
$qf_date = '2026-12-27';
$qf_post = 866;
$GLOBALS['POSTS_STORE'][ $qf_post ] = [ 'ID' => $qf_post, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα προώθησης', 'post_content' => '' ];
$qf_notice = [ 'code' => 'max_turns_per_round', 'message' => 'Limit.', 'details' => [], 'post_id' => $qf_post, 'date' => $qf_date, 'round' => 1, 'article_turns' => 8, 'round_turns' => 8, 'cost_article_usd' => 0.1, 'cost_day_usd' => 0.1, 'limits' => [ 'max_turns_per_article' => 20, 'max_turns_per_round' => 8, 'round_max_searches' => 2 ], 'created_at' => gmdate( 'Y-m-d H:i:s' ) ];
$qf = $Q::ask( [ 'post_id' => $qf_post, 'work_key' => $qf_date . ':qf', 'date' => $qf_date, 'topic_key' => 'qf', 'question' => 'Continue?', 'reason' => 'max_turns_per_round', 'blocking' => false, 'state' => [ 'orchestrator_notice' => $qf_notice ] ] );
$seed_q_run( $qf_date, $qf_post, $qf );
$qf_mail = $extract_qmail();
$GLOBALS['SENT_EMAILS'] = [];
$qf_c = new AM_Fake_Imap_Client();
$qf_c->add( $reply_raw( [ 'subject' => 'Re: ' . $qf_mail['subject'], 'text' => 'CONTINUE', 'in_reply_to' => $qf_mail['message_id'] ] ) );
$qf_r = ( new $M( $qf_c, $mailbox_cfg ) )->poll();
$qf_fwd = array_values( array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) ( $m['subject'] ?? '' ), 'Editor response on research question' ); } ) );
$qf_fwd_tos = array_column( $qf_fwd, 'to' );
am_check( 'multi-approver question email reply forwards to other editors', 1 === (int) ( $qf_r['accepted'] ?? 0 ) && in_array( 'other@example.test', $qf_fwd_tos, true ) && ! in_array( 'approver@example.test', $qf_fwd_tos, true ) && false !== strpos( implode( "\n", array_column( $qf_fwd, 'message' ) ), 'CONTINUE' ) );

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

// #555: prefixed processed folder exists -> no repeated CREATE / ALREADYEXISTS warning.
$ns_client = new AM_Fake_Imap_Client();
$ns_client->prefix = 'INBOX.';
$ns_client->folders = [ 'INBOX' => [], 'INBOX.Processed' => [] ];
$ns_log_file = sys_get_temp_dir() . '/presshub-am-ns-' . uniqid() . '.log';
@file_put_contents( $ns_log_file, '' );
PressHub_AI_Logger::set_log_file_path( $ns_log_file );
$r_ns = ( new $M( $ns_client, $mailbox_cfg ) )->poll();
$ns_logs = (string) @file_get_contents( $ns_log_file );
@unlink( $ns_log_file );
PressHub_AI_Logger::set_log_file_path( null );
$ns_created = array_values( array_filter( $ns_client->calls, static function ( $c ) { return 0 === strpos( (string) $c, 'create:' ); } ) );
am_check( 'namespaced processed folder is matched before CREATE (no ALREADYEXISTS warning)', 0 === (int) ( $r_ns['error'] ?? 0 ) && empty( $ns_created ) && false === strpos( $ns_logs, 'ALREADYEXISTS' ) && false === strpos( $ns_logs, 'could not create folder' ) );
// Suffix match when the server lists INBOX.Processed but does not report a personal namespace prefix.
$ns_client2 = new AM_Fake_Imap_Client();
$ns_client2->folders = [ 'INBOX' => [], 'INBOX.Processed' => [] ];
$r_ns2 = ( new $M( $ns_client2, $mailbox_cfg ) )->poll();
$ns_created2 = array_values( array_filter( $ns_client2->calls, static function ( $c ) { return 0 === strpos( (string) $c, 'create:' ); } ) );
am_check( 'prefixed processed folder suffix is matched without CREATE even when NAMESPACE prefix is empty', 0 === (int) ( $r_ns2['error'] ?? 0 ) && empty( $ns_created2 ) && 0 === count( array_filter( $ns_client2->calls, static function ( $c ) { return 0 === strpos( (string) $c, 'create:' ); } ) ) );

// Help and uninstall mention the approval mailbox.
$help = PressHub_AI_Help_Admin::build_page();
am_check( 'Help explains replying to the approval email and the approval mailbox', false !== stripos( $help, 'Approval mailbox' ) && false !== stripos( $help, 'reply' ) && false !== stripos( $help, 'use the secure link' ) );
$uninstall = file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
am_check( 'uninstall removes approval mailbox settings and poll hook', false !== strpos( $uninstall, "'presshub_ai_approval_mailbox_host'" ) && false !== strpos( $uninstall, "'presshub_ai_approval_mailbox_enabled'" ) && false !== strpos( $uninstall, "presshub_ai_approval_mailbox_poll" ) );

// ---------------------------------------------------------------------
// New research article requests by email (NEW ARTICLE: / RESEARCH:).
// ---------------------------------------------------------------------
$today_na = PressHub_AI_Research_Articles::today();
$make_new_mail = static function ( array $opts = [] ): string {
    $from    = $opts['from'] ?? 'approver@example.test';
    $subject = $opts['subject'] ?? 'Weekly policy brief';
    $text    = $opts['text'] ?? "NEW ARTICLE:\nInvestigate Cyprus energy interconnection costs and EU funding timelines.";
    $mid     = $opts['message_id'] ?? '<na-' . uniqid() . '@example.test>';
    $auth    = $opts['auth'] ?? 'Authentication-Results: mx.test; spf=pass; dkim=pass; dmarc=pass';
    $rt      = ! empty( $opts['no_reply_to'] ) ? '' : "Reply-To: {$from}\r\n";
    return "From: {$from}\r\n" . $rt . "To: approvals@example.test\r\nSubject: {$subject}\r\nMessage-ID: {$mid}\r\n{$auth}\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n{$text}\r\n";
};

// 1. Body marker NEW ARTICLE: from active approver queues working post, schedules step, records kind=new_article, notifies all editors.
$enable_mailbox();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9, 10 ];
$GLOBALS['SCHEDULED_EVENTS'] = [];
$GLOBALS['SENT_EMAILS'] = [];
$na_mid1 = '<na-body-1@example.test>';
$na_c1 = new AM_Fake_Imap_Client();
$na_c1->add( $make_new_mail( [ 'subject' => 'Energy interconnection', 'message_id' => $na_mid1 ] ) );
$na_r1 = ( new $M( $na_c1, $mailbox_cfg ) )->poll();
$na_pid1 = (int) ( $na_r1['messages'][0]['post_id'] ?? 0 );
$na_run1 = $RA::get_run_state( $today_na );
$na_fwd_tos = array_column( $GLOBALS['SENT_EMAILS'], 'to' );
$na_step_events = array_values( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) { return PressHub_AI_Research_Articles::STEP_HOOK === ( $e['hook'] ?? '' ); } ) );
$na_store_rows = PressHub_AI_Approval_Mail_Store::for_post( $na_pid1 );
am_check( 'NEW ARTICLE body marker from active approver queues topic, schedules step, stores kind=new_article, and notifies all editors', 1 === (int) ( $na_r1['accepted'] ?? 0 ) && 'new_article' === ( $na_r1['messages'][0]['action'] ?? '' ) && $na_pid1 > 0 && is_array( $na_run1 ) && ! empty( $na_run1['topics'] ) && false !== strpos( (string) get_post_meta( $na_pid1, '_presshub_research_editor_instructions', true ), 'interconnection' ) && ! empty( $na_step_events ) && in_array( 'approver@example.test', $na_fwd_tos, true ) && in_array( 'other@example.test', $na_fwd_tos, true ) && ! empty( array_filter( $na_store_rows, static function ( $r ) { return 'new_article' === ( $r['kind'] ?? '' ); } ) ) );

// 2. Duplicate Message-ID does not create a second post or duplicate topic.
$na_count_before = count( (array) ( $RA::get_run_state( $today_na )['topics'] ?? [] ) );
$na_cdup = new AM_Fake_Imap_Client();
$na_cdup->add( $make_new_mail( [ 'subject' => 'Energy interconnection', 'message_id' => $na_mid1 ] ) );
$na_rdup = ( new $M( $na_cdup, $mailbox_cfg ) )->poll();
$na_count_after = count( (array) ( $RA::get_run_state( $today_na )['topics'] ?? [] ) );
am_check( 'duplicate Message-ID on NEW ARTICLE email is idempotent (no second topic)', 1 === (int) ( $na_rdup['accepted'] ?? 0 ) && 'duplicate' === ( $na_rdup['messages'][0]['outcome'] ?? '' ) && $na_count_before === $na_count_after );

// 3. Subject prefix RESEARCH: with plain body instructions (no reply code, no Reply-To header).
$GLOBALS['SENT_EMAILS'] = [];
$na_c2 = new AM_Fake_Imap_Client();
$na_c2->add( $make_new_mail( [
    'subject'     => 'RESEARCH: Water desalination capacity in Cyprus',
    'text'        => 'Compare 2025 vs 2026 desalination output and official ministry statements.',
    'no_reply_to' => true,
    'message_id'  => '<na-subj-2@example.test>',
] ) );
$na_r2 = ( new $M( $na_c2, $mailbox_cfg ) )->poll();
$na_pid2 = (int) ( $na_r2['messages'][0]['post_id'] ?? 0 );
am_check( 'RESEARCH subject prefix with plain body is accepted and stores instructions', 1 === (int) ( $na_r2['accepted'] ?? 0 ) && $na_pid2 > 0 && 'Water desalination capacity in Cyprus' === (string) ( $GLOBALS['POSTS_STORE'][ $na_pid2 ]['post_title'] ?? '' ) && false !== strpos( (string) get_post_meta( $na_pid2, '_presshub_research_editor_instructions', true ), 'desalination output' ) );

// 4. Non-approver sender is rejected with sender_mismatch (no new topic queued).
$na_topics_pre = count( (array) ( $RA::get_run_state( $today_na )['topics'] ?? [] ) );
$na_c3 = new AM_Fake_Imap_Client();
$na_c3->add( $make_new_mail( [ 'from' => 'stranger@outside.test', 'message_id' => '<na-bad-sender@example.test>' ] ) );
$na_r3 = ( new $M( $na_c3, $mailbox_cfg ) )->poll();
am_check( 'NEW ARTICLE email from non-approver is rejected with sender_mismatch', 1 === (int) ( $na_r3['rejected'] ?? 0 ) && 'sender_mismatch' === ( $na_r3['messages'][0]['reason'] ?? '' ) && $na_topics_pre === count( (array) ( $RA::get_run_state( $today_na )['topics'] ?? [] ) ) );

// 5. Auth fail on NEW ARTICLE email is rejected with auth_fail.
$na_c4 = new AM_Fake_Imap_Client();
$na_c4->add( $make_new_mail( [ 'auth' => 'Authentication-Results: mx.test; spf=fail', 'message_id' => '<na-bad-auth@example.test>' ] ) );
$na_r4 = ( new $M( $na_c4, $mailbox_cfg ) )->poll();
am_check( 'NEW ARTICLE email failing SPF/DKIM/DMARC is rejected with auth_fail', 1 === (int) ( $na_r4['rejected'] ?? 0 ) && 'auth_fail' === ( $na_r4['messages'][0]['reason'] ?? '' ) && $na_topics_pre === count( (array) ( $RA::get_run_state( $today_na )['topics'] ?? [] ) ) );

// #584: NEW ARTICLE needs positive, From-aligned authentication from the provider.
$na584 = [
    'missing results'                 => [ "X-Note: none", false ],
    'dmarc=none with unaligned dkim'  => [ 'Authentication-Results: mx.test; spf=pass smtp.mailfrom=evil.test; dkim=pass header.d=evil.test; dmarc=none header.from=example.test', false ],
    'aligned dkim pass, no dmarc'     => [ 'Authentication-Results: mx.test; spf=neutral; dkim=pass header.d=example.test; dmarc=none', true ],
];
$na584_i = 0;
foreach ( $na584 as $label => $case ) {
    $na584_i++;
    $pre = count( (array) ( $RA::get_run_state( $today_na )['topics'] ?? [] ) );
    $c   = new AM_Fake_Imap_Client();
    $c->add( $make_new_mail( [ 'auth' => $case[0], 'subject' => 'Grid storage tender ' . $na584_i, 'message_id' => '<na-584-' . $na584_i . '@example.test>' ] ) );
    $r   = ( new $M( $c, $mailbox_cfg ) )->poll();
    $post = count( (array) ( $RA::get_run_state( $today_na )['topics'] ?? [] ) );
    am_check(
        "#584 NEW ARTICLE with {$label} is " . ( $case[1] ? 'accepted' : 'rejected as auth_unverified' ),
        $case[1]
            ? ( 1 === (int) ( $r['accepted'] ?? 0 ) && $post === $pre + 1 )
            : ( 1 === (int) ( $r['rejected'] ?? 0 ) && 'auth_unverified' === ( $r['messages'][0]['reason'] ?? '' ) && $post === $pre )
    );
}
am_check( '#584 the topmost Authentication-Results decides (a forged lower dmarc=pass does not count)', false === $M::new_article_auth_verified( [ 'from' => 'approver@example.test', 'auth_top' => 'mx.test; spf=pass; dkim=pass header.d=evil.test; dmarc=none', 'auth' => 'mx.test; dmarc=none evil.test; dmarc=pass' ] ) );

// 6. Stray email without marker and without reply code is still rejected with reply_code_missing.
$na_c5 = new AM_Fake_Imap_Client();
$na_c5->add( $make_new_mail( [ 'subject' => 'Random note', 'text' => 'Just checking in.', 'message_id' => '<na-stray@example.test>' ] ) );
$na_r5 = ( new $M( $na_c5, $mailbox_cfg ) )->poll();
am_check( 'stray email without NEW ARTICLE/RESEARCH marker or reply code is rejected with reply_code_missing', 1 === (int) ( $na_r5['rejected'] ?? 0 ) && 'reply_code_missing' === ( $na_r5['messages'][0]['reason'] ?? '' ) );

// ---------------------------------------------------------------------
// v2.143.48: Any active Research approver can reply to a round reply-code;
// rejections route to the token's actual approver with mismatch_detail.
// ---------------------------------------------------------------------
$enable_mailbox();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9, 10 ];
$p_shared = $make_post();
$start( $p_shared );
$code_9 = '';
$mid_9  = '';
$sub_9  = '';
$code_10 = '';
$mid_10  = '';
$sub_10  = '';
foreach ( $GLOBALS['SENT_EMAILS'] as $sm ) {
    $sm_to = (string) ( $sm['to'] ?? '' );
    if ( preg_match( '/\[reply-code:\s*([A-F0-9]{12})\]/i', (string) ( $sm['subject'] ?? '' ), $smm ) ) {
        $found_mid = '';
        foreach ( (array) ( $sm['headers'] ?? [] ) as $hh ) {
            if ( preg_match( '/^Message-ID:\s*(.+)$/i', (string) $hh, $mhh ) ) {
                $found_mid = trim( $mhh[1] );
            }
        }
        if ( 'approver@example.test' === $sm_to ) {
            $code_9 = strtoupper( $smm[1] ); $sub_9 = (string) $sm['subject']; $mid_9 = $found_mid;
        } elseif ( 'other@example.test' === $sm_to ) {
            $code_10 = strtoupper( $smm[1] ); $sub_10 = (string) $sm['subject']; $mid_10 = $found_mid;
        }
    }
}
$GLOBALS['SENT_EMAILS'] = [];
$c_shared = new AM_Fake_Imap_Client();
$c_shared->add( $reply_raw( [ 'from' => 'other@example.test', 'reply_to' => 'other@example.test', 'subject' => 'Re: ' . $sub_9, 'text' => 'APPROVE', 'in_reply_to' => $mid_9 ] ) );
$r_shared = ( new $M( $c_shared, $mailbox_cfg ) )->poll();
$shared_state = $A::get_state( $p_shared );
am_check( 'active approver 10 can approve using round reply-code from approver 9 email', 1 === (int) ( $r_shared['accepted'] ?? 0 ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $p_shared ]['post_status'] ?? '' ) && isset( $shared_state['approvals'][10] ) );

// Rejection routes to token approver 10 (not approver 9) and records mismatch_detail + token_user_id.
$enable_mailbox();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9, 10 ];
$p_rej10 = $make_post();
$start( $p_rej10 );
$sub_r10 = '';
$mid_r10 = '';
foreach ( $GLOBALS['SENT_EMAILS'] as $sm ) {
    if ( 'other@example.test' === (string) ( $sm['to'] ?? '' ) ) {
        $sub_r10 = (string) $sm['subject'];
        foreach ( (array) ( $sm['headers'] ?? [] ) as $hh ) {
            if ( preg_match( '/^Message-ID:\s*(.+)$/i', (string) $hh, $mhh ) ) {
                $mid_r10 = trim( $mhh[1] );
            }
        }
    }
}
$GLOBALS['SENT_EMAILS'] = [];
$c_rej10 = new AM_Fake_Imap_Client();
$c_rej10->add( $reply_raw( [ 'from' => 'stranger@example.test', 'reply_to' => 'stranger@example.test', 'subject' => 'Re: ' . $sub_r10, 'text' => 'APPROVE', 'in_reply_to' => $mid_r10 ] ) );
$r_rej10 = ( new $M( $c_rej10, $mailbox_cfg ) )->poll();
$rej10_tos = array_column( $GLOBALS['SENT_EMAILS'], 'to' );
am_check( 'sender_mismatch rejection notice routes to token approver 10 and includes mismatch_detail', 1 === (int) ( $r_rej10['rejected'] ?? 0 ) && 'sender_mismatch' === ( $r_rej10['messages'][0]['reason'] ?? '' ) && 'from_not_approver' === ( $r_rej10['messages'][0]['mismatch_detail'] ?? '' ) && 10 === (int) ( $r_rej10['messages'][0]['token_user_id'] ?? 0 ) && [ 'other@example.test' ] === $rej10_tos );

// ---------------------------------------------------------------------
// v2.143.51: Case-insensitive and natural English/Greek reply marker variations.
// ---------------------------------------------------------------------
$flex_approve_variants = [ 'Approved', 'approved.', '**Approved!**', 'I approve', 'OK, approved', 'Εγκρίνεται' ];
foreach ( $flex_approve_variants as $v_text ) {
    $enable_mailbox();
    $vp = $make_post();
    $start( $vp );
    $vinfo = $extract_code();
    $vc = new AM_Fake_Imap_Client();
    $vc->add( $reply_raw( [ 'subject' => 'Re: ' . $vinfo['subject'], 'text' => $v_text, 'in_reply_to' => $vinfo['message_id'] ] ) );
    $vr = ( new $M( $vc, $mailbox_cfg ) )->poll();
    am_check(
        "v2.143.51 approve variation accepted: {$v_text}",
        1 === (int) ( $vr['accepted'] ?? 0 ) && 'approve' === ( $vr['messages'][0]['action'] ?? '' ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $vp ]['post_status'] ?? '' )
    );
}

$flex_comment_variants = [
    "Comment: Tighten the intro.",
    "Comments\r\nTighten the intro.",
    "Feedback: Clarify the legal point.",
    "Σχόλια: Πρόσθεσε διευκρίνιση στον τίτλο.",
    "COMMENTS:\r\nApproved by parliament yesterday — please clarify the date.",
];
foreach ( $flex_comment_variants as $idx => $c_text ) {
    $enable_mailbox();
    $cp = $make_post();
    $start( $cp );
    $cinfo = $extract_code();
    $queue_openai( [ $orch_ready, $article_json, $review_none, $good_qa ] );
    $cc = new AM_Fake_Imap_Client();
    $cc->add( $reply_raw( [ 'subject' => 'Re: ' . $cinfo['subject'], 'text' => $c_text, 'in_reply_to' => $cinfo['message_id'] ] ) );
    $cr = ( new $M( $cc, $mailbox_cfg ) )->poll();
    am_check(
        "v2.143.51 comments variation #{$idx} accepted without false marker_multiple",
        1 === (int) ( $cr['accepted'] ?? 0 ) && 'comments' === ( $cr['messages'][0]['action'] ?? '' )
    );
}

$flex_corrected_variants = [
    "Corrected:\r\n" . $cor_body,
    "Corrected version\r\n" . $cor_body,
    "Διορθωμένη έκδοση:\r\n" . $cor_body,
];
foreach ( $flex_corrected_variants as $idx => $cor_text ) {
    $enable_mailbox();
    $xp = $make_post();
    $start( $xp );
    $xinfo = $extract_code();
    $queue_openai( [ $review_none, $good_qa ] );
    $xc = new AM_Fake_Imap_Client();
    $xc->add( $reply_raw( [ 'subject' => 'Re: ' . $xinfo['subject'], 'text' => $cor_text, 'in_reply_to' => $xinfo['message_id'] ] ) );
    $xr = ( new $M( $xc, $mailbox_cfg ) )->poll();
    am_check(
        "v2.143.51 corrected variation #{$idx} accepted",
        1 === (int) ( $xr['accepted'] ?? 0 ) && 'corrected' === ( $xr['messages'][0]['action'] ?? '' )
    );
}

$flex_new_article_subjects = [
    'New article - Energy prices in Cyprus',
    'Research article: EU sanctions review',
    'Νέο άρθρο: Εξελίξεις στην Ανατολική Μεσόγειο',
];
foreach ( $flex_new_article_subjects as $na_sub ) {
    $enable_mailbox();
    $nac = new AM_Fake_Imap_Client();
    // #584: a NEW ARTICLE email needs the provider's DMARC pass.
    $nac->add( $reply_raw( [ 'subject' => $na_sub, 'text' => 'Please prepare a balanced research brief.', 'auth' => 'mx.test; spf=pass; dkim=pass; dmarc=pass' ] ) );
    $nar = ( new $M( $nac, $mailbox_cfg ) )->poll();
    am_check(
        "v2.143.51 new article subject variation accepted: {$na_sub}",
        1 === (int) ( $nar['accepted'] ?? 0 ) && 'new_article' === ( $nar['messages'][0]['action'] ?? '' )
    );
}

// Conflicting markers still reject with marker_multiple; plain non-marker notes still reject with marker_missing.
$enable_mailbox();
$mp = $make_post();
$start( $mp );
$minfo = $extract_code();
$mc = new AM_Fake_Imap_Client();
$mc->add( $reply_raw( [ 'subject' => 'Re: ' . $minfo['subject'], 'text' => "Approved\r\nComments: fix title", 'in_reply_to' => $minfo['message_id'] ] ) );
$mr = ( new $M( $mc, $mailbox_cfg ) )->poll();
am_check( 'v2.143.51 conflicting Approved + Comments markers still reject with marker_multiple', 1 === (int) ( $mr['rejected'] ?? 0 ) && 'marker_multiple' === ( $mr['messages'][0]['reason'] ?? '' ) );

$enable_mailbox();
$np = $make_post();
$start( $np );
$ninfo = $extract_code();
$nc = new AM_Fake_Imap_Client();
$nc->add( $reply_raw( [ 'subject' => 'Re: ' . $ninfo['subject'], 'text' => 'just a note', 'in_reply_to' => $ninfo['message_id'] ] ) );
$nr = ( new $M( $nc, $mailbox_cfg ) )->poll();
am_check( 'v2.143.51 plain non-marker note still rejects with marker_missing', 1 === (int) ( $nr['rejected'] ?? 0 ) && 'marker_missing' === ( $nr['messages'][0]['reason'] ?? '' ) );

// #595: an APPROVE reply during a queued/running comment revision gets a plain reason, not the raw error code.
$enable_mailbox();
$pv = $make_post();
$start( $pv );
$vinfo = $extract_code();
$vstate = $A::get_state( $pv );
$vstate['approval_state']      = 'comments_open';
$vstate['comment_round']       = 1;
$vstate['comments_queued']     = [ $pv, 9, 1 ];
$vstate['comments_started_at'] = time();
$A::save_state( $pv, $vstate );
update_post_meta( $pv, '_presshub_journalist_team_state', 'comments_open' );
$GLOBALS['SENT_EMAILS'] = [];
$vc = new AM_Fake_Imap_Client();
$vc->add( $reply_raw( [ 'subject' => 'Re: ' . $vinfo['subject'], 'text' => 'APPROVE', 'in_reply_to' => $vinfo['message_id'] ] ) );
$vr = ( new $M( $vc, $mailbox_cfg ) )->poll();
$vnotice = '';
foreach ( $GLOBALS['SENT_EMAILS'] as $vm ) {
    if ( false !== strpos( (string) ( $vm['subject'] ?? '' ), 'Approval reply not accepted' ) ) {
        $vnotice = (string) ( $vm['message'] ?? '' );
    }
}
am_check(
    '#595 APPROVE reply during a queued comment revision rejects with a plain reason and no raw code',
    1 === (int) ( $vr['rejected'] ?? 0 )
        && '' !== $vnotice
        && false === strpos( $vnotice, 'approval_revision_running' )
        && false !== stripos( $vnotice, 'comment revision is queued or running' )
        && false !== stripos( $vnotice, 'wait for the new version' )
        && 'pending' === ( $GLOBALS['POSTS_STORE'][ $pv ]['post_status'] ?? '' )
        && 0 === (int) ( $A::get_tokens( $pv )[0]['used_at'] ?? 1 )
);

// #581 (second review): the poll lock's atomic SQL path.
$pl_db = new class() {
    public $options = 'wp_options';
    public $rows    = [];
    public $sql     = [];
    public function prepare( $query, ...$args ) {
        $i = 0;
        return preg_replace_callback( '/%s/', function () use ( $args, &$i ) { return "'" . (string) ( $args[ $i++ ] ?? '' ) . "'"; }, $query );
    }
    private static function vals( string $sql ): array { preg_match_all( "/'([^']*)'/", $sql, $m ); return $m[1]; }
    public function query( $sql ) {
        $this->sql[] = $sql;
        $v = self::vals( $sql );
        if ( 0 === stripos( $sql, 'INSERT IGNORE' ) ) { if ( isset( $this->rows[ $v[0] ] ) ) { return 0; } $this->rows[ $v[0] ] = $v[1]; return 1; }
        if ( 0 === stripos( $sql, 'UPDATE' ) ) { if ( ( $this->rows[ $v[1] ] ?? null ) === $v[2] ) { $this->rows[ $v[1] ] = $v[0]; return 1; } return 0; }
        if ( 0 === stripos( $sql, 'DELETE' ) ) { if ( ( $this->rows[ $v[0] ] ?? null ) === $v[1] ) { unset( $this->rows[ $v[0] ] ); return 1; } return 0; }
        return 0;
    }
    public function get_var( $sql ) { $v = self::vals( $sql ); return $this->rows[ $v[0] ] ?? null; }
};
$pl_saved = $GLOBALS['wpdb'] ?? null;
$GLOBALS['wpdb'] = $pl_db;
$pl_claim   = new ReflectionMethod( $M, 'claim_poll_lock' );
$pl_release = new ReflectionMethod( $M, 'release_poll_lock' );
$pl_claim->setAccessible( true );
$pl_release->setAccessible( true );
$pl_opt = 'presshub_ai_approval_mailbox_poll_lock';
$pl_a = (string) $pl_claim->invoke( null );
$pl_b = (string) $pl_claim->invoke( null );
am_check( '#581 DB path: the poll lock is claimed by INSERT IGNORE and a second poll is refused', '' !== $pl_a && '' === $pl_b && $pl_a === ( $pl_db->rows[ $pl_opt ] ?? '' ) );
$pl_release->invoke( null, 'not-mine' );
$pl_kept = isset( $pl_db->rows[ $pl_opt ] );
$pl_release->invoke( null, $pl_a );
am_check( '#581 DB path: only the owner\'s claim releases the poll lock', $pl_kept && ! isset( $pl_db->rows[ $pl_opt ] ) );
$pl_db->rows[ $pl_opt ] = ( time() - 5 ) . '|crashed-poll';
$pl_c = (string) $pl_claim->invoke( null );
am_check( '#581 DB path: an expired poll lock is taken over by compare-and-swap', '' !== $pl_c && $pl_c === $pl_db->rows[ $pl_opt ] && false !== stripos( implode( "\n", $pl_db->sql ), 'UPDATE `wp_options`' ) );
$GLOBALS['wpdb'] = $pl_saved;

if ( $failures > 0 ) {
    echo "ApprovalMailboxTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ApprovalMailboxTest: ALL {$checks} CHECKS PASSED\nOK\n";
