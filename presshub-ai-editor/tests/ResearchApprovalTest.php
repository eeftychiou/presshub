<?php
/**
 * #428 slice 5 (#445): editor approval by email and post editor approval box.
 * Acceptance tests written before the implementation (red first).
 */

if ( ! function_exists( 'wp_safe_redirect' ) ) {
    function wp_safe_redirect( $location, $status = 302 ) {
        throw new RuntimeException( 'wp_safe_redirect: ' . (string) $location );
    }
}
if ( ! function_exists( 'delete_post_meta' ) ) {
    function delete_post_meta( $post_id, $key, $value = '' ) {
        unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] );
        return true;
    }
}
if ( ! function_exists( 'add_meta_box' ) ) {
    function add_meta_box( $id, $title, $callback, $screen = null, $context = 'advanced', $priority = 'default' ) {
        $GLOBALS['META_BOXES'][ $id ] = [ 'title' => $title, 'callback' => $callback, 'screen' => $screen ];
    }
}
if ( ! function_exists( 'wp_set_post_tags' ) ) {
    function wp_set_post_tags( $post_id, $tags = '', $append = false ) { return []; }
}
if ( ! function_exists( 'get_users' ) ) {
    function get_users( $args = [] ) {
        $out = [];
        foreach ( (array) ( $GLOBALS['MOCK_USERS'] ?? [] ) as $u ) {
            if ( ! empty( $u->ID ) ) { $out[] = $u; }
        }
        return $out;
    }
}
if ( ! function_exists( 'user_can' ) ) {
    function user_can( $user_id, $cap ) {
        $u = $GLOBALS['MOCK_USERS'][ (int) $user_id ] ?? null;
        if ( ! $u ) { return false; }
        return ! empty( $u->allcaps[ $cap ] ) || in_array( $cap, (array) ( $u->caps ?? [] ), true );
    }
}
require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
if ( ! function_exists( 'set_url_scheme' ) ) {
    function set_url_scheme( $url, $scheme = null ) {
        if ( 'https' === $scheme ) { return preg_replace( '#^http://#i', 'https://', (string) $url ); }
        return (string) $url;
    }
}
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
function rap_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

rap_check( 'approval class exists', class_exists( 'PressHub_AI_Journalist_Approval' ) );
rap_check( 'pipeline comments revision method exists', method_exists( 'PressHub_AI_Journalist_Pipeline', 'revise_comments' ) );
if ( ! class_exists( 'PressHub_AI_Journalist_Approval' ) || ! method_exists( 'PressHub_AI_Journalist_Pipeline', 'revise_comments' ) ) {
    echo "ResearchApprovalTest: {$checks} checks, {$failures} failed (approval class/comments revision missing).\n";
    exit( 1 );
}

$A  = 'PressHub_AI_Journalist_Approval';
$H  = 'PressHub_AI_Journalist_History';
$RA = 'PressHub_AI_Research_Articles';
$P  = 'PressHub_AI_Journalist_Pipeline';
$R  = 'PressHub_AI_Journalist_Research_Profile';
$S  = 'PressHub_AI_Settings_Storage';
$A::register_hooks();
$H::register_hooks();
$RA::register_hooks();

$providers = [ [ 'id' => 'openai-main', 'type' => 'openai', 'name' => 'OpenAI', 'enabled' => true, 'api_key' => 'sk-test', 'base_url' => 'https://api.openai.com/v1', 'default_model' => 'gpt-4o', 'available_models' => [ 'gpt-4o' ] ] ];
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 9;
$GLOBALS['CURRENT_USER_ROLES'] = [ 'editor' ];
$GLOBALS['MOCK_USERS'] = [
    9  => (object) [ 'ID' => 9, 'user_email' => 'approver@example.test', 'display_name' => 'Approval Editor', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'publish_posts' => true ] ],
    10 => (object) [ 'ID' => 10, 'user_email' => 'other@example.test', 'display_name' => 'Other Editor', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true ] ],
    11 => (object) [ 'ID' => 11, 'user_email' => 'admin@example.test', 'display_name' => 'Site Admin', 'roles' => [ 'administrator' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'manage_options' => true ] ],
    12 => (object) [ 'ID' => 12, 'user_email' => 'sub@example.test', 'display_name' => 'Subscriber', 'roles' => [ 'subscriber' ], 'allcaps' => [ 'read' => true ] ],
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
// 1. Settings: approval editor, wait, comment rounds, target and spacing.
// ---------------------------------------------------------------------
$all = PressHub_Settings_Registry::all();
$keys = [
    'presshub_ai_research_approvers'                  => [ 'default' => [], 'depends_on' => null ],
    'presshub_ai_research_round_max_searches'         => [ 'default' => 2, 'depends_on' => null ],
    'presshub_ai_research_round_max_loops'            => [ 'default' => 2, 'depends_on' => null ],
    'presshub_ai_journalist_team_approval_wait_hours' => [ 'default' => 24, 'depends_on' => null ],
    'presshub_ai_research_articles_stagger_min'       => [ 'default' => 90, 'depends_on' => null ],
];
foreach ( $keys as $key => $expect ) {
    $e = $all[ $key ] ?? null;
    rap_check( "setting {$key} registered/rendered/default", is_array( $e ) && 'active' === ( $e['status'] ?? '' ) && ! empty( $e['rendered'] ) && $expect['default'] === ( $e['default'] ?? null ) );
}
rap_check( 'retired single-approver/comment-rounds/status options are removed from the registry after cleanup 6', null === ( $all['presshub_ai_journalist_team_approval_editor'] ?? null ) && null === ( $all['presshub_ai_journalist_team_max_comment_rounds'] ?? null ) && null === ( $all['presshub_ai_research_articles_status'] ?? null ) );
rap_check( 'approval wait clamps 1..168', 1 === $S::sanitize_journalist_approval_wait_hours( 0 ) && 168 === $S::sanitize_journalist_approval_wait_hours( 999 ) && 24 === $S::sanitize_journalist_approval_wait_hours( 'x' ) );
rap_check( 'round max searches clamps 0..6', 0 === $S::sanitize_research_round_max_searches( -1 ) && 6 === $S::sanitize_research_round_max_searches( 99 ) && 2 === $S::sanitize_research_round_max_searches( 'x' ) );
rap_check( 'round max loops clamps 1..5', 1 === $S::sanitize_research_round_max_loops( 0 ) && 5 === $S::sanitize_research_round_max_loops( 99 ) && 2 === $S::sanitize_research_round_max_loops( 'x' ) );
rap_check( 'spacing clamps 0..360', 0 === $S::sanitize_research_articles_stagger_min( -5 ) && 360 === $S::sanitize_research_articles_stagger_min( 999 ) && 90 === $S::sanitize_research_articles_stagger_min( 'x' ) );
rap_check( 'getters return defaults', [] === $S::get_research_approvers() && 24 === $S::get_journalist_approval_wait_hours() && 2 === $S::get_research_round_max_searches() && 2 === $S::get_research_round_max_loops() && 90 === $S::get_research_articles_stagger_min() );
$daily = presshub_test_render_section( 'daily-briefing' );
rap_check( 'daily-briefing renders approvers, round limits, wait and spacing', false !== strpos( $daily, 'id="presshub_ai_research_approvers"' ) && false !== strpos( $daily, 'name="presshub_ai_research_round_max_searches"' ) && false !== strpos( $daily, 'name="presshub_ai_research_round_max_loops"' ) && false !== strpos( $daily, 'name="presshub_ai_journalist_team_approval_wait_hours"' ) && false !== strpos( $daily, 'name="presshub_ai_research_articles_stagger_min"' ) );
rap_check( 'approvers checklist lists eligible editors only', false !== strpos( $daily, 'value="9"' ) && false === strpos( $daily, 'value="12"' ) && false !== strpos( $daily, 'Research approvers' ) );
// Semantic validation of an invalid choice.
$bad = $A::validate_settings( [ 'presshub_ai_research_approvers' => [ 12 ] ] );
rap_check( 'invalid research approver choice refused with field error', isset( $bad['presshub_ai_research_approvers'] ) );
$bad2 = $A::validate_settings( [ 'presshub_ai_research_approvers' => [ 999 ] ] );
rap_check( 'missing research approver user refused with field error', isset( $bad2['presshub_ai_research_approvers'] ) );
rap_check( 'eligible research approver choice accepted', [] === $A::validate_settings( [ 'presshub_ai_research_approvers' => [ 9 ] ] ) );

// Setup check: missing approver fails loudly while research articles are on.
$GLOBALS['OPTIONS_STORE'] = [
    'presshub_ai_configured_providers' => $providers,
    'presshub_ai_research_articles_enabled' => 1,
    'presshub_ai_research_approvers' => [],
    'admin_email' => 'site-admin@example.test',
    'presshub_ai_qa_editor_email' => 'qa-editor@example.test',
];
$ptexts = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
rap_check( 'Setup Check reports missing Research approvers when research articles on', false !== stripos( $ptexts, 'approver' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9 ];
$ptexts = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
rap_check( 'Setup Check accepts valid Research approvers', false === stripos( $ptexts, 'Research approver' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 12 ];
$ptexts = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
rap_check( 'Setup Check reports unusable Research approvers', false !== stripos( $ptexts, 'approver' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_enabled'] = 0;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [];
$ptexts = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
rap_check( 'Setup Check ignores Research approvers while research articles are off', false === stripos( $ptexts, 'approver' ) );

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
    'web_queries' => [ 'αλλαγές δρόμοι' ], 'hindsight_queries' => [ 'παλιά κίνηση' ],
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
$GLOBALS['RAP_PACK'] = $pack;
$GLOBALS['RAP_PACK_CALLS'] = 0;
add_filter( 'presshub_ai_research_articles_evidence_pack', static function ( $pre, $d, $t ) {
    $GLOBALS['RAP_PACK_CALLS']++;
    return $GLOBALS['RAP_PACK'];
}, 10, 3 );

$article_body = static function ( string $quote = 'Η αλλαγή ισχύει από τη Δευτέρα στην κεντρική λεωφόρο.' ): string {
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
    $body .= '<p>Ο εκπρόσωπος δήλωσε: «' . $quote . '» και παρέπεμψε στις ανακοινώσεις.</p>';
    return $body;
};
$article_json = static function ( string $headline = 'Αλλαγές στους δρόμους της πόλης' ) use ( $article_body ): string {
    return wp_json_encode( [ 'headline' => $headline, 'summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο με φάσεις έργων.', 'body' => $article_body(), 'source_ids' => [ 'web1', 'web2' ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
};
$plan_ans = wp_json_encode( [ 'decision' => 'write', 'plan' => 'Πλάνο.', 'angle' => 'Αλλαγές', 'sections' => [ 'Τι αλλάζει', 'Αντιδράσεις' ], 'roles' => [ 'researcher', 'investigator', 'writer' ], 'ready_when' => 'Έτοιμο.' ], JSON_UNESCAPED_UNICODE );
$research_ans = wp_json_encode( [ 'notes' => 'Δύο πηγές.', 'gaps' => [], 'searches' => [], 'sources' => [] ], JSON_UNESCAPED_UNICODE );
$invest_ans = wp_json_encode( [ 'summary' => 'Επιβεβαιώνεται.', 'findings' => [ [ 'claim' => 'Αλλαγές', 'source_id' => 'web1', 'status' => 'verified', 'blocking' => false, 'note' => 'ok' ] ] ], JSON_UNESCAPED_UNICODE );
$write_ans = wp_json_encode( [ 'decision' => 'write', 'reason' => 'Αρκετά στοιχεία.', 'instructions' => 'Γράψε.' ], JSON_UNESCAPED_UNICODE );
$review_done = wp_json_encode( [ 'decision' => 'done', 'reason' => 'Έτοιμο.', 'instructions' => '', 'question' => '' ], JSON_UNESCAPED_UNICODE );
$good_qa = wp_json_encode( [ 'score' => 92, 'feedback' => 'Έτοιμο.', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'legal_issues' => [], 'seo' => [ 'seo_score' => 90, 'focus_keyphrase' => 'κυκλοφορία', 'summary' => 'Καλό.', 'suggestions' => [], 'suggested_tags' => [], 'suggested_meta_description' => '' ] ], JSON_UNESCAPED_UNICODE );
$review_none = wp_json_encode( [ 'departures' => [] ], JSON_UNESCAPED_UNICODE );
$low_qa = wp_json_encode( [ 'score' => 20, 'feedback' => 'Δεν είναι έτοιμο.', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'legal_issues' => [], 'seo' => [ 'seo_score' => 50, 'focus_keyphrase' => 'κυκλοφορία', 'summary' => '', 'suggestions' => [], 'suggested_tags' => [], 'suggested_meta_description' => '' ] ], JSON_UNESCAPED_UNICODE );

$GLOBALS['RAP_REQUESTS'] = [];
$GLOBALS['RAP_QUEUE'] = [];
$queue_openai = static function ( array $answers ): void {
    $GLOBALS['RAP_QUEUE'] = $answers;
    $GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $req ) {
        $GLOBALS['RAP_REQUESTS'][] = [ 'url' => (string) ( $req[0] ?? '' ), 'args' => (array) ( $req[1] ?? [] ) ];
        $next = array_shift( $GLOBALS['RAP_QUEUE'] );
        if ( $next instanceof WP_Error ) { return $next; }
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => (string) $next ] ] ] ] ) ];
    };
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
    ], presshub_test_mail_options(), $extra );
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['GET_POSTS_RESULT'] = [];
    $GLOBALS['SCHEDULED_EVENTS'] = [];
    $GLOBALS['SENT_EMAILS'] = [];
    $GLOBALS['RAP_REQUESTS'] = [];
    $GLOBALS['RAP_QUEUE'] = [];
    $GLOBALS['RAP_PACK_CALLS'] = 0;
    $GLOBALS['WP_INSERTED_POSTS'] = [];
    $GLOBALS['WP_INSERT_POST_COUNTER'] = 100;
    $GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
    $GLOBALS['CURRENT_USER_ID'] = 9;
    $GLOBALS['CURRENT_USER_ROLES'] = [ 'editor' ];
    $GLOBALS['NONCE_VALID'] = true;
    global $wpdb;
    $wpdb->tables = [];
    $wpdb->auto_increments = [];
    PressHub_AI_Generation_Recorder::create_table();
    PressHub_AI_Token_Logger::create_table();
    PressHub_AI_QA_Review_Store::create_table();
    PressHub_AI_Audit_Logger::create_table();
    $H::create_table();
    $A::create_table();
    $A::set_now( null );
};
$audit_count = static function (): int {
    global $wpdb;
    $n = 0;
    foreach ( (array) ( $wpdb->tables ?? [] ) as $name => $rows ) {
        if ( false !== strpos( (string) $name, 'audit' ) ) { $n += count( (array) $rows ); }
    }
    return $n;
};
$audit_text = static function (): string {
    global $wpdb;
    $out = '';
    foreach ( (array) ( $wpdb->tables ?? [] ) as $name => $rows ) {
        if ( false !== strpos( (string) $name, 'audit' ) ) { $out .= wp_json_encode( $rows, JSON_UNESCAPED_UNICODE ); }
    }
    return $out;
};
$make_ready_post = static function ( array $overrides = [] ) use ( $date, $topic, $pack, $article_body, $H ): int {
    $id = $GLOBALS['WP_INSERT_POST_COUNTER'] = ( $GLOBALS['WP_INSERT_POST_COUNTER'] ?? 100 ) + 1;
    $title = $overrides['title'] ?? 'Αλλαγές στους δρόμους της πόλης';
    $content = $overrides['content'] ?? ( $article_body() . '<h2>Πηγές</h2><ul><li><a href="https://news.example/a">Πρώτη πηγή</a></li><li><a href="https://news.example/b">Δεύτερη πηγή</a></li></ul>' );
    $GLOBALS['POSTS_STORE'][ $id ] = [
        'ID' => $id, 'post_type' => 'post', 'post_status' => $overrides['status'] ?? 'pending', 'post_title' => $title,
        'post_content' => $content, 'post_excerpt' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο.',
    ];
    $GLOBALS['POST_META_STORE'][ $id ] = array_merge( [
        '_presshub_research_article_date' => $date,
        '_presshub_research_article_topic_key' => 'roads',
        '_presshub_research_article_story_key' => 'roads',
        '_presshub_journalist_team_state' => 'draft',
        '_presshub_research_article_path' => 'team',
    ], (array) ( $overrides['meta'] ?? [] ) );
    $GLOBALS['GET_POSTS_RESULT'][] = $id;
    $req = PressHub_AI_Journalist_Research_Profile::work_request_from_evidence( $date, $topic, $pack, $id, 'team' );
    $H::record_work_request( $id, $req, $pack );
    $ver = $H::record_version( [
        'post_id' => $id, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer',
        'title' => $title, 'content' => $content,
        'data' => [ 'summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο.', 'source_ids' => [ 'web1', 'web2' ], 'date' => $date, 'topic_key' => 'roads' ],
    ] );
    if ( ! empty( $overrides['qa'] ) && is_array( $overrides['qa'] ) ) {
        $H::record_qa_result( $id, $overrides['qa'] );
    } else {
        $H::record_qa_result( $id, [ 'verdict' => 'pass', 'passed' => true, 'checks' => [ 'editorial' => [ 'result' => 'pass', 'score' => 90 ] ], 'feedback' => 'Καλό.' ] );
    }
    return $id;
};
$raw_token_from_emails = static function (): string {
    foreach ( array_reverse( $GLOBALS['SENT_EMAILS'] ) as $mail ) {
        if ( preg_match( '/presshub_approval=([A-Za-z0-9_\-%]+)/', (string) $mail['message'], $m ) ) {
            return rawurldecode( $m[1] );
        }
    }
    return '';
};
$valid_corrected_body = static function () use ( $article_body ): string {
    return '<p>Διορθωμένο κείμενο από τον εκδότη.</p>' . $article_body();
    // contains verified links and a verified quote, plus two headings.
};

// ---------------------------------------------------------------------
// 2. Start approval: valid approver, email, hashed token, no raw secret.
// ---------------------------------------------------------------------
$reset_world();
$post_id = $make_ready_post();
$state = $A::start_approval( $post_id );
rap_check( 'start_approval sets awaiting approval and sends one email to the chosen approver only', is_array( $state ) && 'awaiting_approval' === ( $state['approval_state'] ?? '' ) && 'awaiting_approval' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 1 === count( $GLOBALS['SENT_EMAILS'] ) && 'approver@example.test' === ( $GLOBALS['SENT_EMAILS'][0]['to'] ?? '' ) && false === strpos( (string) ( $GLOBALS['SENT_EMAILS'][0]['to'] ?? '' ), 'qa-editor' ) );
$email_message = (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' );
$raw_token = $raw_token_from_emails();
rap_check( 'approval email has full article, Πηγές, version, round, deadline and approval links', '' !== $raw_token && false !== strpos( $email_message, 'Αλλαγές στους δρόμους της πόλης' ) && false !== strpos( $email_message, 'Πηγές' ) && false !== strpos( $email_message, 'news.example/a' ) && false !== strpos( $email_message, 'v1' ) && false !== strpos( $email_message, 'round 1' ) && false !== strpos( $email_message, 'Deadline' ) && false !== strpos( $email_message, 'presshub_approval=' . rawurlencode( $raw_token ) ) && false !== strpos( $email_message, 'presshub-approval-approve' ) && false !== strpos( $email_message, 'presshub-approval-comments' ) && false !== strpos( $email_message, 'presshub-approval-corrected' ) );
$tokens = $A::get_tokens( $post_id );
rap_check( 'token row stores hash only and is bound to post/round/version/user/expiry', 1 === count( $tokens ) && hash( 'sha256', $raw_token ) === ( $tokens[0]['token_hash'] ?? '' ) && 9 === (int) $tokens[0]['user_id'] && 1 === (int) $tokens[0]['round'] && (int) $tokens[0]['expires_at'] > time() + 23 * 3600 );
rap_check( 'raw token never in history, audit or post meta', false === strpos( wp_json_encode( $H::history( $post_id ), JSON_UNESCAPED_UNICODE ), $raw_token ) && false === strpos( $audit_text(), $raw_token ) && false === strpos( wp_json_encode( get_post_meta( $post_id, '_presshub_journalist_team_approval', true ), JSON_UNESCAPED_UNICODE ), $raw_token ) );
rap_check( 'approval email history row recorded without raw token', count( array_filter( $H::history( $post_id ), static function ( $r ) { return 'approval_email' === ( $r['kind'] ?? '' ); } ) ) >= 1 );
rap_check( 'approval timeout event scheduled once', count( array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) use ( $post_id ) { return 'presshub_ai_journalist_team_approval_timeout' === ( $e['hook'] ?? '' ) && $post_id === (int) ( $e['args'][0] ?? 0 ); } ) ) === 1 );

// Missing/unusable approver: loud failure, no email, no token, post stays Pending.
foreach ( [ 0 => 'none', 12 => 'unpermitted', 999 => 'deleted' ] as $uid => $label ) {
    $reset_world( [ 'presshub_ai_research_approvers' => $uid > 0 ? [ $uid ] : [] ] );
    $pid = $make_ready_post();
    $res = $A::start_approval( $pid );
    rap_check( "invalid approver ({$label}) fails loudly with no email/token/publish", is_wp_error( $res ) && empty( $GLOBALS['SENT_EMAILS'] ) && 0 === count( $A::get_tokens( $pid ) ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $pid ]['post_status'] ?? '' ) && 'awaiting_approval' === get_post_meta( $pid, '_presshub_journalist_team_state', true ) && 0 < $audit_count() );
}

// ---------------------------------------------------------------------
// 3. Approval box and GET never changes state; wrong users refused.
// ---------------------------------------------------------------------
$reset_world();
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$raw_token = $raw_token_from_emails();
$GLOBALS['GET_POSTS_RESULT'][] = $post_id;
$_GET = [ 'presshub_approval' => $raw_token ];
$box = $A::render_box( get_post( $post_id ) );
$box2 = $A::render_box( get_post( $post_id ) );
$_GET = [];
$tok_after_get = $A::get_tokens( $post_id );
rap_check( 'approval box renders actions with token and nonce; GET does not consume or change state', false !== strpos( $box, 'Editor approval' ) && false !== strpos( $box, 'Approve' ) && false !== strpos( $box, 'Comments' ) && false !== strpos( $box, 'Corrected version' ) && false !== strpos( $box, $A::ACTION ) && false !== strpos( $box, 'name="comments"' ) && false !== strpos( $box, 'name="corrected_body"' ) && false !== strpos( $box, $raw_token ) && 0 === (int) $tok_after_get[0]['used_at'] && 'awaiting_approval' === ( $A::get_state( $post_id )['approval_state'] ?? '' ) && $box === $box2 );
// Wrong editor (has briefing permission) cannot act.
$GLOBALS['CURRENT_USER_ID'] = 10;
$GLOBALS['CURRENT_USER_ROLES'] = [ 'editor' ];
$wrong = $A::approve( $post_id, $raw_token, 10 );
rap_check( 'wrong logged-in editor cannot approve even with briefing permission', is_wp_error( $wrong ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 0 === (int) $A::get_tokens( $post_id )[0]['used_at'] );
// Non-briefing user cannot act through the handler.
$GLOBALS['CURRENT_USER_ID'] = 9;
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts' ];
$_POST = [ '_wpnonce' => 'valid', 'post_id' => $post_id, 'approval_action' => 'approve', 'approval_token' => $raw_token ];
$threw = false;
try { $A::handle_action(); } catch ( Throwable $t ) { $threw = true; }
rap_check( 'approval action requires Daily Briefing permission', $threw && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['NONCE_VALID'] = false;
$threw = false;
try { $A::handle_action(); } catch ( Throwable $t ) { $threw = true; }
rap_check( 'approval action requires the security code', $threw && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) );
$_POST = [];
$GLOBALS['NONCE_VALID'] = true;

// ---------------------------------------------------------------------
// 4. Approve publishes now (spacing 0) with valid token, gate and user.
// ---------------------------------------------------------------------
$audit_before = $audit_count();
$app = $A::approve( $post_id, $raw_token, 9 );
$tok_used = $A::get_tokens( $post_id );
rap_check( 'Approve publishes immediately at spacing 0 and consumes the token once', ! is_wp_error( $app ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'published' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'published' === ( $A::get_state( $post_id )['approval_state'] ?? '' ) && 0 < (int) $tok_used[0]['used_at'] && 'approve' === ( $tok_used[0]['used_action'] ?? '' ) && $audit_count() > $audit_before );
$hist = $H::history( $post_id );
rap_check( 'Approve records an approval_answer history row without raw token', count( array_filter( $hist, static function ( $r ) use ( $raw_token ) { return 'approval_answer' === ( $r['kind'] ?? '' ) && 'approve' === ( $r['data']['action'] ?? '' ) && false === strpos( wp_json_encode( $r, JSON_UNESCAPED_UNICODE ), $raw_token ); } ) ) >= 1 );
$replay = $A::approve( $post_id, $raw_token, 9 );
rap_check( 'replaying a consumed token is refused with no state change', is_wp_error( $replay ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) );
rap_check( 'approval action audits refusals', 0 < $audit_count() );

// Stale/change version refused without consuming the token.
$reset_world();
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$raw_token = $raw_token_from_emails();
$GLOBALS['POSTS_STORE'][ $post_id ]['post_content'] = '<p>Άλλο κείμενο μετά το email.</p>';
$stale = $A::approve( $post_id, $raw_token, 9 );
rap_check( 'changed/stale version is refused and not published', is_wp_error( $stale ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 0 === (int) $A::get_tokens( $post_id )[0]['used_at'] );
// QA gate not passing refuses start / approve.
$reset_world();
$post_id = $make_ready_post( [ 'qa' => [ 'verdict' => 'hold', 'passed' => false, 'feedback' => 'Χαμηλή βαθμολογία.' ] ] );
$held_start = $A::start_approval( $post_id );
rap_check( 'approval start refuses without a current passing QA gate', is_wp_error( $held_start ) && empty( $GLOBALS['SENT_EMAILS'] ) && 0 === count( $A::get_tokens( $post_id ) ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) );

// ---------------------------------------------------------------------
// 5. Spacing: two approvals close together get separate future slots;
//    approval after original slot takes next free future slot (never backdated).
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_research_articles_stagger_min' => 90 ] );
$A::set_now( 1800000000 );
$p1 = $make_ready_post();
$p2 = $make_ready_post();
$A::start_approval( $p1 );
$t1 = $raw_token_from_emails();
$A::start_approval( $p2 );
$t2 = $raw_token_from_emails();
$r1 = $A::approve( $p1, $t1, 9 );
$r2 = $A::approve( $p2, $t2, 9 );
$g1 = strtotime( (string) ( $GLOBALS['POSTS_STORE'][ $p1 ]['post_date_gmt'] ?? '' ) . ' UTC' );
$g2 = strtotime( (string) ( $GLOBALS['POSTS_STORE'][ $p2 ]['post_date_gmt'] ?? '' ) . ' UTC' );
rap_check( 'spacing > 0 schedules future slots, never backdated and never colliding', ! is_wp_error( $r1 ) && ! is_wp_error( $r2 ) && 'future' === ( $GLOBALS['POSTS_STORE'][ $p1 ]['post_status'] ?? '' ) && 'future' === ( $GLOBALS['POSTS_STORE'][ $p2 ]['post_status'] ?? '' ) && 'scheduled' === get_post_meta( $p1, '_presshub_journalist_team_state', true ) && 'scheduled' === get_post_meta( $p2, '_presshub_journalist_team_state', true ) && 'approved' === ( $A::get_state( $p1 )['approval_state'] ?? '' ) && $g1 > 1800000000 && $g2 >= $g1 + 90 * 60 && false !== strpos( $A::render_hub_section( $date ), 'scheduled' ) );
// Third approval later than the first planned slot takes a new future slot, not the old one.
$A::set_now( $g1 + 60 );
$p3 = $make_ready_post();
$A::start_approval( $p3 );
$t3 = $raw_token_from_emails();
$r3 = $A::approve( $p3, $t3, 9 );
$g3 = strtotime( (string) ( $GLOBALS['POSTS_STORE'][ $p3 ]['post_date_gmt'] ?? '' ) . ' UTC' );
rap_check( 'approval arriving after a planned slot takes the next free future slot', ! is_wp_error( $r3 ) && 'future' === ( $GLOBALS['POSTS_STORE'][ $p3 ]['post_status'] ?? '' ) && $g3 > $g1 + 60 && $g3 >= $g2 + 90 * 60 );
$A::set_now( null );

// ---------------------------------------------------------------------
// 6. Timeout: expiry, notices, read-only box, old token dead, Resend fresh round.
// ---------------------------------------------------------------------
$reset_world();
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$raw_token = $raw_token_from_emails();
$deadline = (int) $A::get_state( $post_id )['deadline'];
$GLOBALS['SENT_EMAILS'] = [];
$A::set_now( $deadline + 1 );
$timeout_n = $A::expire_due();
$st = $A::get_state( $post_id );
$emails_after_timeout = $GLOBALS['SENT_EMAILS'];
rap_check( 'approval timeout marks expired, stays Pending, notifies approver and editor/admin email, no publish', $timeout_n >= 1 && 'expired' === ( $st['approval_state'] ?? '' ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'awaiting_approval' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && count( $emails_after_timeout ) >= 2 && false !== strpos( wp_json_encode( array_column( $emails_after_timeout, 'to' ) ), 'approver@example.test' ) && ( false !== strpos( wp_json_encode( array_column( $emails_after_timeout, 'to' ) ), 'site-admin@example.test' ) || false !== strpos( wp_json_encode( array_column( $emails_after_timeout, 'to' ) ), 'qa-editor@example.test' ) ) );
$_GET = [ 'presshub_approval' => $raw_token ];
$expired_box = $A::render_box( get_post( $post_id ) );
$_GET = [];
rap_check( 'timed-out approval box is read-only with the expired notice and no approve form', false !== stripos( $expired_box, 'timed out' ) || false !== stripos( $expired_box, 'expired' ) ? false === strpos( $expired_box, 'name="comments"' ) : false );
$old_approve = $A::approve( $post_id, $raw_token, 9 );
rap_check( 'expired token cannot approve before resend', is_wp_error( $old_approve ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'expired' === ( $A::get_state( $post_id )['approval_state'] ?? '' ) );
$GLOBALS['SENT_EMAILS'] = [];
$resend = $A::resend_approval( $post_id, 9 );
$new_token = $raw_token_from_emails();
$st_after = $A::get_state( $post_id );
rap_check( 'Resend creates a fresh round/token/email and restores awaiting approval', ! is_wp_error( $resend ) && '' !== $new_token && $new_token !== $raw_token && 'awaiting_approval' === ( $st_after['approval_state'] ?? '' ) && (int) $st_after['round'] === 2 && (int) $st_after['deadline'] > $deadline && 1 === count( $GLOBALS['SENT_EMAILS'] ) && 'approver@example.test' === ( $GLOBALS['SENT_EMAILS'][0]['to'] ?? '' ) );
$old_again = $A::approve( $post_id, $raw_token, 9 );
$new_ok = $A::approve( $post_id, $new_token, 9 );
rap_check( 'after Resend the old token is still dead and the late answer uses the new token', is_wp_error( $old_again ) && ! is_wp_error( $new_ok ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'published' === ( $A::get_state( $post_id )['approval_state'] ?? '' ) );
$A::set_now( null );

// Email send failure is surfaced and Resend exists; no recipient fallback.
$reset_world();
$GLOBALS['MOCK_WP_MAIL_CB'] = static function () { return false; };
$post_id = $make_ready_post();
$failed_send = $A::start_approval( $post_id );
$st = $A::get_state( $post_id );
$GLOBALS['SENT_EMAILS'] = [];
unset( $GLOBALS['MOCK_WP_MAIL_CB'] );
rap_check( 'approval email send failure leaves Pending/Hub warning and offers Resend without fallback recipient', is_array( $failed_send ) && empty( $st['email_sent'] ) && '' !== (string) ( $st['email_error'] ?? '' ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 1 === count( $A::get_tokens( $post_id ) ) && false !== stripos( $A::render_hub_section( $date ), 'Resend approval email' ) );

// ---------------------------------------------------------------------
// 7. Comments loop: revision, new version, gate, new email until max rounds.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_research_round_max_loops' => 2 ] );
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok1 = $raw_token_from_emails();
$orch_ready = wp_json_encode( [ 'decision' => 'ready', 'reason' => 'revise with writer', 'issues' => [], 'open_doubts' => [], 'waivers' => [ 'fact_check' => [ 'waived' => true, 'reason' => 'Test fixture' ], 'legal_review' => [ 'waived' => true, 'reason' => 'Test fixture' ] ] ], JSON_UNESCAPED_UNICODE );
$article_v2 = $article_json( 'Διορθωμένος τίτλος v2' );
$queue_openai( [ $orch_ready, $article_v2, $review_none, $good_qa ] );
$GLOBALS['SENT_EMAILS'] = [];
$c1 = $A::submit_comments( $post_id, $tok1, 'Διόρθωσε την πρώτη παράγραφο.', 9 );
$st = $A::get_state( $post_id );
$versions = $H::versions( $post_id );
$c1_pkg_mails = array_values( array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) ( $m['message'] ?? '' ), 'presshub_approval=' ); } ) );
$c1_fwd_mails = array_values( array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) ( $m['subject'] ?? '' ), 'Editor response' ); } ) );
rap_check( 'Comments runs the orchestrator revision, creates a new version, runs QA and emails a fresh round', ! is_wp_error( $c1 ) && 1 === (int) $st['comment_round'] && 'awaiting_approval' === ( $st['approval_state'] ?? '' ) && 'awaiting_approval' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && count( $versions ) >= 2 && 1 === count( $c1_pkg_mails ) && 'approver@example.test' === ( $c1_pkg_mails[0]['to'] ?? '' ) && ! empty( $c1_fwd_mails ) && count( array_filter( $H::history( $post_id ), static function ( $r ) { return 'approval_answer' === ( $r['kind'] ?? '' ) && 'comments' === ( $r['data']['action'] ?? '' ); } ) ) >= 1 );
$report_rows = array_values( array_filter( $H::history( $post_id ), static function ( $r ) { return 'comment_report' === ( $r['kind'] ?? '' ); } ) );
rap_check( 'successful Comments round includes the per-comment report in the approval email and History', false !== strpos( (string) ( $c1_pkg_mails[0]['message'] ?? '' ), 'Διόρθωσε την πρώτη παράγραφο.' ) && false !== strpos( (string) ( $c1_pkg_mails[0]['message'] ?? '' ), 'done' ) && ! empty( $report_rows ) && 'Διόρθωσε την πρώτη παράγραφο.' === (string) ( $report_rows[0]['data']['comment_report'][0]['text'] ?? '' ) && 'awaiting_approval' === ( $report_rows[0]['data']['outcome'] ?? '' ) );
$tok2 = $raw_token_from_emails();
$comment_tokens = $A::get_tokens( $post_id );
rap_check( 'Comments token old round consumed and new round token issued', $tok2 !== $tok1 && 2 === count( $comment_tokens ) && 0 < (int) $comment_tokens[0]['used_at'] && 0 === (int) $comment_tokens[1]['used_at'] );
// Second comment round.
$queue_openai( [ $orch_ready, $article_json( 'Διορθωμένος τίτλος v3' ), $review_none, $good_qa ] );
$GLOBALS['SENT_EMAILS'] = [];
$c2 = $A::submit_comments( $post_id, $tok2, 'Δεύτερος γύρος σχολίων.', 9 );
$st = $A::get_state( $post_id );
$c2_pkg_mails = array_values( array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) ( $m['message'] ?? '' ), 'presshub_approval=' ); } ) );
rap_check( 'second Comments round works and sends another fresh email', ! is_wp_error( $c2 ) && 2 === (int) $st['comment_round'] && 1 === count( $c2_pkg_mails ) && 'awaiting_approval' === ( $st['approval_state'] ?? '' ) );
$tok3 = $raw_token_from_emails();
// Third comment round hits the max; no AI calls and no new version.
$versions_before = count( $H::versions( $post_id ) );
$calls_before = count( $GLOBALS['RAP_REQUESTS'] );
$queue_openai( [] );
$GLOBALS['SENT_EMAILS'] = [];
$c3 = $A::submit_comments( $post_id, $tok3, 'Τρίτος γύρος πάνω από το όριο.', 9 );
rap_check( 'after max comment rounds no automatic revision runs and the post stays Pending', is_array( $c3 ) && 'comments_limit' === ( $c3['outcome'] ?? '' ) && count( $GLOBALS['RAP_REQUESTS'] ) === $calls_before && count( $H::versions( $post_id ) ) === $versions_before && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'awaiting_approval' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && ! empty( $GLOBALS['SENT_EMAILS'] ) );
$limit_reports = array_values( array_filter( $H::history( $post_id ), static function ( $r ) { return 'comment_report' === ( $r['kind'] ?? '' ) && 'comments_limit' === ( $r['data']['outcome'] ?? '' ); } ) );
$limit_mail = array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) $m['message'], 'Τρίτος γύρος πάνω από το όριο.' ); } );
rap_check( 'loop-limit outcome emails the per-comment report and stores it in History', ! empty( $limit_reports ) && ! empty( $limit_mail ) && false !== strpos( (string) array_values( $limit_mail )[0]['message'], 'not_done' ) );
// Comment revision failure: no fallback writer, post stays Pending, approver/admin told.
$reset_world( [ 'presshub_ai_research_round_max_loops' => 2 ] );
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok = $raw_token_from_emails();
$queue_openai( [ 'bad one', 'bad two' ] );
$GLOBALS['SENT_EMAILS'] = [];
$cf = $A::submit_comments( $post_id, $tok, 'Σχόλια που αποτυγχάνουν.', 9 );
$hist = $H::history( $post_id );
rap_check( 'comment revision failure does not run a fallback and tells the editor', is_wp_error( $cf ) && 0 === count( array_filter( $hist, static function ( $r ) { return 'system_fallback' === ( $r['kind'] ?? '' ); } ) ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'awaiting_approval' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && ! empty( $GLOBALS['SENT_EMAILS'] ) );
$fail_reports = array_values( array_filter( $hist, static function ( $r ) { return 'comment_report' === ( $r['kind'] ?? '' ) && 'failed' === ( $r['data']['outcome'] ?? '' ); } ) );
$fail_mail = array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) $m['message'], 'Σχόλια που αποτυγχάνουν.' ) && false !== strpos( (string) $m['message'], 'not_done' ); } );
rap_check( 'failed comment revision emails the per-comment report once and stores it in History', ! empty( $fail_reports ) && ! empty( $fail_mail ) && false !== strpos( (string) array_values( $fail_mail )[0]['message'], 'not_done' ) );
// Comment revision QA hold: held_qa, no new approval email.
$reset_world( [ 'presshub_ai_research_round_max_loops' => 2 ] );
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok = $raw_token_from_emails();
$queue_openai( [ $orch_ready, $article_json( 'Έκδοση που θα κρατηθεί' ), $review_none, $low_qa ] );
$GLOBALS['SENT_EMAILS'] = [];
$ch = $A::submit_comments( $post_id, $tok, 'Σχόλια που θα κρατηθούν.', 9 );
$st = $A::get_state( $post_id );
$approval_mails = array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) $m['message'], 'presshub_approval=' ); } );
rap_check( 'Comments revision held by QA stays Pending in Held by QA and sends no new approval email', ! is_wp_error( $ch ) && 'held_qa' === ( $st['approval_state'] ?? '' ) && 'held' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && empty( $approval_mails ) );
$held_reports = array_values( array_filter( $H::history( $post_id ), static function ( $r ) { return 'comment_report' === ( $r['kind'] ?? '' ) && 'held' === ( $r['data']['outcome'] ?? '' ); } ) );
$held_mail = array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) $m['message'], 'Σχόλια που θα κρατηθούν.' ) && false !== strpos( (string) $m['message'], 'done' ); } );
rap_check( 'QA-held comment revision emails the per-comment report to approvers without approval tokens', ! empty( $held_reports ) && ! empty( $held_mail ) && false !== strpos( (string) array_values( $held_mail )[0]['message'], 'Σχόλια που θα κρατηθούν.' ) && false !== strpos( (string) array_values( $held_mail )[0]['message'], 'done' ) && false === strpos( (string) array_values( $held_mail )[0]['message'], 'presshub_approval=' ) );

// ---------------------------------------------------------------------
// 8. Corrected version: pass publishes; bad checks or QA hold stay Pending Held.
// ---------------------------------------------------------------------
$reset_world();
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok = $raw_token_from_emails();
$corrected_body = $valid_corrected_body();
$GLOBALS['SENT_EMAILS'] = [];
$queue_openai( [ $review_none, $good_qa ] );
$cc = $A::submit_corrected( $post_id, $tok, 'Διορθωμένος τίτλος', $corrected_body, 9 );
$st = $A::get_state( $post_id );
$hist = $H::history( $post_id );
rap_check( 'valid Corrected version refreshes Πηγές and publishes on a passing gate', ! is_wp_error( $cc ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'Διορθωμένος τίτλος' === $GLOBALS['POSTS_STORE'][ $post_id ]['post_title'] && false !== strpos( (string) $GLOBALS['POSTS_STORE'][ $post_id ]['post_content'], '<h2>Πηγές</h2>' ) && 'published' === ( $st['approval_state'] ?? '' ) && 'published' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && count( array_filter( $hist, static function ( $r ) { return 'corrected_version' === ( $r['kind'] ?? '' ); } ) ) >= 1 );
// Corrected version with an unverified link fails checks: not published, Held, text saved, editor + admin told.
$reset_world();
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok = $raw_token_from_emails();
$bad_body = '<p>Διορθωμένο κείμενο με <a href="https://evil.example/bad">μη επαληθευμένο σύνδεσμο</a>.</p><p><a href="https://news.example/a">Πρώτη πηγή</a> <a href="https://news.example/b">Δεύτερη πηγή</a></p>' . $article_body( 'διορθωμένο κείμενο' );
$GLOBALS['SENT_EMAILS'] = [];
$bad_c = $A::submit_corrected( $post_id, $tok, 'Κακός διορθωμένος τίτλος', $bad_body, 9 );
$st = $A::get_state( $post_id );
$hist = $H::history( $post_id );
rap_check( 'Corrected version failing code checks is not published, stays Pending Held, saves text and notifies editor/admin', ! is_wp_error( $bad_c ) && 'failed' === ( $bad_c['status'] ?? '' ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'held' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'held_qa' === ( $st['approval_state'] ?? '' ) && count( array_filter( $hist, static function ( $r ) { return 'corrected_version' === ( $r['kind'] ?? '' ); } ) ) >= 1 && false !== strpos( wp_json_encode( array_column( $GLOBALS['SENT_EMAILS'], 'to' ) ), 'approver@example.test' ) && ( false !== strpos( wp_json_encode( array_column( $GLOBALS['SENT_EMAILS'], 'to' ) ), 'site-admin@example.test' ) || false !== strpos( wp_json_encode( array_column( $GLOBALS['SENT_EMAILS'], 'to' ) ), 'qa-editor@example.test' ) ) );
// v2.143.49: Corrected version with an unverified quote passes code checks and saves the quote warning.
$reset_world();
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok = $raw_token_from_emails();
$quote_warn_body = '<p>Ο υπουργός δήλωσε: «ψεύτικο απόσπασμα που δεν υπάρχει».</p><p><a href="https://news.example/a">Πρώτη πηγή</a> <a href="https://news.example/b">Δεύτερη πηγή</a></p>' . $article_body( 'απόσπασμα για προειδοποίηση' );
$queue_openai( [ $review_none, $good_qa ] );
$qw_c = $A::submit_corrected( $post_id, $tok, 'Διορθωμένος τίτλος με προειδοποίηση', $quote_warn_body, 9 );
$qw_meta = (array) get_post_meta( $post_id, PressHub_AI_Research_Articles::META_WARNINGS, true );
rap_check( 'v2.143.49 corrected version with unverified quote proceeds and saves quote warning', ! is_wp_error( $qw_c ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && false !== stripos( implode( ' ', $qw_meta ), 'does not match any verified source' ) );
// Corrected version with valid checks but held QA: not published, Held, notified.
$reset_world();
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok = $raw_token_from_emails();
$GLOBALS['SENT_EMAILS'] = [];
$queue_openai( [ $review_none, $low_qa ] );
$hc = $A::submit_corrected( $post_id, $tok, 'Διορθωμένος τίτλος που θα κρατηθεί', $valid_corrected_body(), 9 );
$st = $A::get_state( $post_id );
rap_check( 'Corrected version passing checks but held by QA stays Pending Held with notification', ! is_wp_error( $hc ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'held' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'held_qa' === ( $st['approval_state'] ?? '' ) && false !== strpos( wp_json_encode( array_column( $GLOBALS['SENT_EMAILS'], 'to' ) ), 'approver@example.test' ) );

// ---------------------------------------------------------------------
// 9. Token invalidation: manual edit, restore, reassign, switch off.
// ---------------------------------------------------------------------
$reset_world();
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok = $raw_token_from_emails();
$post = get_post( $post_id );
$post->post_content = $post->post_content . '<p>Χειροκίνητη αλλαγή.</p>';
$H::begin_internal_write();
$GLOBALS['POSTS_STORE'][ $post_id ]['post_content'] = $post->post_content;
$H::end_internal_write();
$H::on_post_updated( $post_id, $post, get_post( $post_id ) );
$st = $A::get_state( $post_id );
$recheck_events = array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) use ( $post_id ) { return 'presshub_ai_journalist_team_approval_recheck' === ( $e['hook'] ?? '' ) && $post_id === (int) ( $e['args'][0] ?? 0 ); } );
$manual_ok = 'draft' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 0 < (int) $A::get_tokens( $post_id )[0]['used_at'] && 'expired' === ( $st['approval_state'] ?? '' ) && count( $recheck_events ) >= 1;
$old = $A::approve( $post_id, $tok, 9 );
rap_check( 'manual edit while awaiting approval invalidates tokens/gate, sets draft and schedules recheck', $manual_ok && is_wp_error( $old ) );
$GLOBALS['SENT_EMAILS'] = [];
$queue_openai( [ $review_none, $good_qa ] );
$A::handle_recheck( $post_id );
$st_recheck = $A::get_state( $post_id );
$tok_recheck = $raw_token_from_emails();
rap_check( 'manual edit recheck runs final checks/QA and sends a fresh approval round with a new token', 'awaiting_approval' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'awaiting_approval' === ( $st_recheck['approval_state'] ?? '' ) && '' !== $tok_recheck && (int) $st_recheck['round'] >= 2 && 1 === count( $GLOBALS['SENT_EMAILS'] ) );
// Reassign Approver: old token invalid, new email/new round to new editor.
$reset_world();
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok_old = $raw_token_from_emails();
$GLOBALS['SENT_EMAILS'] = [];
update_option( 'presshub_ai_research_approvers', [ 10 ] );
$tok_new = $raw_token_from_emails();
$st = $A::get_state( $post_id );
$old_try = $A::approve( $post_id, $tok_old, 9 );
$new_try = $A::approve( $post_id, $tok_new, 10 );
$reassign_approval_mails = array_values( array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) ( $m['message'] ?? '' ), 'presshub_approval=' ); } ) );
rap_check( 'reassigning Research approvers invalidates old tokens and sends a fresh link to the new editor', '' !== $tok_new && $tok_new !== $tok_old && 10 === (int) $st['approver_id'] && (int) $st['round'] === 2 && 1 === count( $reassign_approval_mails ) && 'other@example.test' === ( $reassign_approval_mails[0]['to'] ?? '' ) && is_wp_error( $old_try ) && ! is_wp_error( $new_try ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) );

// Multi-approver: one reply is enough and forwards the response to all editors.
$reset_world( [ 'presshub_ai_research_approvers' => [ 9, 10 ] ] );
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$m_toks = [];
foreach ( $GLOBALS['SENT_EMAILS'] as $mail ) {
    if ( preg_match( '/presshub_approval=([A-Za-z0-9_\-%]+)/', (string) $mail['message'], $mm ) ) {
        $m_toks[ $mail['to'] ] = rawurldecode( $mm[1] );
    }
}
$GLOBALS['SENT_EMAILS'] = [];
$p_one = $A::approve( $post_id, $m_toks['approver@example.test'] ?? '', 9 );
$fwd_tos = array_column( $GLOBALS['SENT_EMAILS'], 'to' );
$fwd_all_text = implode( "\n", array_column( $GLOBALS['SENT_EMAILS'], 'message' ) );
$p_two = $A::approve( $post_id, $m_toks['other@example.test'] ?? '', 10 );
rap_check( 'single-editor approval publishes immediately, invalidates other tokens, and forwards to all editors', is_array( $p_one ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && is_wp_error( $p_two ) && in_array( 'approver@example.test', $fwd_tos, true ) && in_array( 'other@example.test', $fwd_tos, true ) && false !== strpos( $fwd_all_text, 'Approval Editor' ) && false === strpos( $fwd_all_text, 'presshub_approval=' ) );

// Multi-approver: single editor comments immediately forward to all editors and trigger revision.
$reset_world( [ 'presshub_ai_research_approvers' => [ 9, 10 ] ] );
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$m_toks2 = [];
foreach ( $GLOBALS['SENT_EMAILS'] as $mail ) {
    if ( preg_match( '/presshub_approval=([A-Za-z0-9_\-%]+)/', (string) $mail['message'], $mm ) ) {
        $m_toks2[ $mail['to'] ] = rawurldecode( $mm[1] );
    }
}
$queue_openai( [ $orch_ready, $article_json( 'Single editor revision v2' ), $review_none, $good_qa ] );
$GLOBALS['SENT_EMAILS'] = [];
$c_a = $A::submit_comments( $post_id, $m_toks2['approver@example.test'] ?? '', 'Tighten intro.', 9 );
$c_fwd_mails = array_values( array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) ( $m['subject'] ?? '' ), 'Editor response' ); } ) );
$c_fwd_tos = array_column( $c_fwd_mails, 'to' );
$c_fwd_text = implode( "\n", array_column( $c_fwd_mails, 'message' ) );
$c_pkg_mails = array_values( array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) ( $m['message'] ?? '' ), 'presshub_approval=' ); } ) );
rap_check( 'single-editor comments immediately forward to all editors and trigger orchestrator revision', is_array( $c_a ) && ! is_wp_error( $c_a ) && 'awaiting_approval' === ( $c_a['outcome'] ?? '' ) && in_array( 'approver@example.test', $c_fwd_tos, true ) && in_array( 'other@example.test', $c_fwd_tos, true ) && false !== strpos( $c_fwd_text, 'Tighten intro.' ) && false === strpos( $c_fwd_text, 'presshub_approval=' ) && 2 === count( $c_pkg_mails ) );

// Multi-approver: single editor corrected version passing QA publishes immediately and forwards to all editors.
$reset_world( [ 'presshub_ai_research_approvers' => [ 9, 10 ] ] );
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$m_toks3 = [];
foreach ( $GLOBALS['SENT_EMAILS'] as $mail ) {
    if ( preg_match( '/presshub_approval=([A-Za-z0-9_\-%]+)/', (string) $mail['message'], $mm ) ) {
        $m_toks3[ $mail['to'] ] = rawurldecode( $mm[1] );
    }
}
$queue_openai( [ $review_none, $good_qa ] );
$GLOBALS['SENT_EMAILS'] = [];
$corr_one = $A::submit_corrected( $post_id, $m_toks3['approver@example.test'] ?? '', 'Διορθωμένο άρθρο', $valid_corrected_body(), 9 );
$corr_fwd_tos = array_column( $GLOBALS['SENT_EMAILS'], 'to' );
rap_check( 'single-editor corrected version passing QA publishes immediately and forwards to all editors', is_array( $corr_one ) && 'published' === ( $corr_one['outcome'] ?? '' ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && in_array( 'approver@example.test', $corr_fwd_tos, true ) && in_array( 'other@example.test', $corr_fwd_tos, true ) );

// ---------------------------------------------------------------------
// 10. D1: Retired team_enabled = 0 and research_articles_status = publish
//     still use orchestrator + Pending approval (never auto-publish).
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0, 'presshub_ai_research_articles_status' => 'publish' ] );
$GLOBALS['RAP_PACK'] = $pack;
$topic_state = array_merge( $topic, [ 'status' => 'pending', 'post_id' => 0, 'error' => '', 'attempts' => 0, 'next_at' => 0, 'path' => 'orchestrator', 'fallback' => false, 'generation_record_ids' => [] ] );
$RA::save_run_state( $date, [ 'date' => $date, 'status' => 'running', 'step' => 'draft', 'topics' => [ $topic_state ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
$queue_openai( [ $orch_ready, $article_json(), $review_none, $good_qa ] );
$RA::step( $date );
$run_state = $RA::get_run_state( $date );
$post_id = (int) ( $run_state['topics'][0]['post_id'] ?? 0 );
rap_check( 'retired team-off/publish options still enter orchestrator + approval loop on Pending post', 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'awaiting_approval' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'awaiting_approval' === ( $A::get_state( $post_id )['approval_state'] ?? '' ) && 1 === count( $GLOBALS['SENT_EMAILS'] ) && 'approver@example.test' === ( $GLOBALS['SENT_EMAILS'][0]['to'] ?? '' ) && 1 === count( $A::get_tokens( $post_id ) ) && 1 === $GLOBALS['RAP_PACK_CALLS'] );

// #472 G4: second submit while comments round is running returns approval_round_running without starting a second round.
global $wpdb;
$g4_raw = $raw_token_from_emails();
$g4_tbl = $A::table();
if ( isset( $wpdb->tables[ $g4_tbl ] ) && is_array( $wpdb->tables[ $g4_tbl ] ) ) {
    foreach ( $wpdb->tables[ $g4_tbl ] as $idx => $trow ) {
        if ( (int) ( $trow['post_id'] ?? 0 ) === $post_id ) {
            $wpdb->tables[ $g4_tbl ][ $idx ]['used_at'] = time();
        }
    }
}
$g4_state = $A::get_state( $post_id );
$g4_state['approval_state'] = 'comments_open';
update_post_meta( $post_id, '_presshub_journalist_team_approval', $g4_state );
$GLOBALS['RAP_REQUESTS'] = [];
$g4_res = $A::submit_comments( $post_id, $g4_raw, 'Second submit', 9 );
rap_check( 'G4 duplicate submit while round runs shows round running instead of approval_token_used', is_wp_error( $g4_res ) && 'approval_round_running' === $g4_res->get_error_code() && false !== stripos( $g4_res->get_error_message(), 'Comments received, round 1 is running' ) && 0 === count( $GLOBALS['RAP_REQUESTS'] ) );

// ---------------------------------------------------------------------
// 10b. Resend with 2 approvers & shared search/loop budgets per round.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_research_approvers' => [ 9, 10 ], 'presshub_ai_research_round_max_loops' => 2, 'presshub_ai_research_round_max_searches' => 2 ] );
$GLOBALS['MOCK_USERS'][10] = (object) [
    'ID' => 10, 'user_email' => 'other@example.test', 'display_name' => 'Other Editor',
    'roles' => [ 'editor' ],
    'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, PressHub_Capabilities::briefing() => true ],
];
$p_res = $make_ready_post();
$A::start_approval( $p_res );
$GLOBALS['SENT_EMAILS'] = [];
$resent = $A::resend_approval( $p_res, 9 );
$resent_tos = array_column( $GLOBALS['SENT_EMAILS'], 'to' );
rap_check( 'resend_approval with 2 approvers issues 2 tokens and emails both', ! is_wp_error( $resent ) && 2 === count( $GLOBALS['SENT_EMAILS'] ) && in_array( 'approver@example.test', $resent_tos, true ) && in_array( 'other@example.test', $resent_tos, true ) && 2 === count( (array) ( $resent['tokens'] ?? [] ) ) );

// Two-loop approval round shares round_searches across loops and resets loops on a new approval round.
$reset_world( [ 'presshub_ai_research_approvers' => [ 9 ], 'presshub_ai_research_round_max_loops' => 2, 'presshub_ai_research_round_max_searches' => 2 ] );
$p_loop = $make_ready_post();
$A::start_approval( $p_loop );
$tok_l1 = $raw_token_from_emails( 'approver@example.test' );
$GLOBALS['SENT_EMAILS'] = [];
$GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'][] = [ 'callback' => static function ( $tools ) {
    $tools['web_search'] = [
        'label' => 'Web search stub', 'description' => 'Stubbed successful search', 'cost_class' => 'search', 'required' => [],
        'call'  => static function () {
            return [ 'sources' => [ [ 'title' => 'Νέα πηγή', 'url' => 'https://news.example/c', 'date' => '2026-12-20', 'snippet' => 'Νέα στοιχεία.', 'source_type' => 'web_search', 'language' => 'el' ] ] ];
        },
    ];
    return $tools;
}, 'priority' => 10, 'accepted_args' => 1 ];
$orch_search_l1 = wp_json_encode( [ 'decision' => 'continue', 'reason' => 'search', 'assignment' => [ 'tool' => 'web_search', 'args' => [ 'queries' => [ 'έργα κέντρο' ] ] ] ], JSON_UNESCAPED_UNICODE );
$orch_search_l2 = wp_json_encode( [ 'decision' => 'continue', 'reason' => 'search 2', 'assignment' => [ 'tool' => 'web_search', 'args' => [ 'queries' => [ 'κίνηση δρόμοι' ] ] ] ], JSON_UNESCAPED_UNICODE );
$queue_openai( [ $orch_search_l1, $orch_ready, $article_json( 'Loop 1 draft' ), $review_none, $good_qa ] );
$res_l1 = $A::submit_comments( $p_loop, $tok_l1, 'Πρόσθεσε στοιχεία.', 9 );
$usage_l1 = PressHub_AI_Research_Orchestrator::usage( $p_loop, $date, 1 );
$tok_l2 = $raw_token_from_emails( 'approver@example.test' );
$GLOBALS['SENT_EMAILS'] = [];
$queue_openai( [ $orch_search_l2, $orch_ready, $article_json( 'Loop 2 draft' ), $review_none, $good_qa ] );
$res_l2 = $A::submit_comments( $p_loop, $tok_l2, 'Πρόσθεσε κι άλλα.', 9 );
unset( $GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'] );
$usage_l2 = PressHub_AI_Research_Orchestrator::usage( $p_loop, $date, 1 );
// Starting a fresh approval round resets comment_round to 0.
$fresh_round = $A::start_approval( $p_loop );
rap_check( 'two loops share round_searches across the approval round and fresh start_approval resets comment_round', ! is_wp_error( $res_l1 ) && ! is_wp_error( $res_l2 ) && 1 === (int) ( $usage_l1['round_searches'] ?? 0 ) && 2 === (int) ( $usage_l2['round_searches'] ?? 0 ) && ! is_wp_error( $fresh_round ) && 0 === (int) ( $fresh_round['comment_round'] ?? -1 ) );

// ---------------------------------------------------------------------
// 11. Uninstall drops the approval token table and options/markers.
// ---------------------------------------------------------------------
$child = sys_get_temp_dir() . '/presshub-rap-uninstall-' . uniqid() . '.php';
$code = '<?php define("WP_UNINSTALL_PLUGIN", "presshub-ai-editor/presshub-ai-editor.php");'
    . 'if (!function_exists("get_users")) { function get_users($a=[]) { return []; } }'
    . 'require ' . var_export( __DIR__ . '/wordpress-stubs.php', true ) . ';'
    . '$GLOBALS["OPTIONS_STORE"] = ["presshub_ai_journalist_team_approval_db_version" => "1.0.0", "presshub_ai_journalist_team_approval_slots" => [1 => 2], "unrelated" => "keep"];'
    . '$GLOBALS["POST_META_STORE"] = [5 => ["_presshub_journalist_team_approval" => ["round" => 1], "keep_meta" => "yes"]];'
    . 'global $wpdb; $wpdb->prefix = "wp_"; $wpdb->tables["wp_presshub_journalist_team_approval_tokens"] = [["id" => 1]];'
    . 'require ' . var_export( dirname( __DIR__ ) . '/uninstall.php', true ) . ';'
    . 'echo (isset($wpdb->tables["wp_presshub_journalist_team_approval_tokens"]) || isset($GLOBALS["OPTIONS_STORE"]["presshub_ai_journalist_team_approval_db_version"]) || isset($GLOBALS["OPTIONS_STORE"]["presshub_ai_journalist_team_approval_slots"]) || isset($GLOBALS["POST_META_STORE"][5]["_presshub_journalist_team_approval"]) ? "STILL_THERE" : "GONE") . "|" . ($GLOBALS["OPTIONS_STORE"]["unrelated"] ?? "") . "|" . ($GLOBALS["POST_META_STORE"][5]["keep_meta"] ?? "");';
file_put_contents( $child, $code );
$child_out = [];
$child_rc  = 0;
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $child ) . ' 2>&1', $child_out, $child_rc );
@unlink( $child );
rap_check( 'uninstall removes approval tokens table/options/marker and keeps unrelated data', 0 === $child_rc && false !== strpos( implode( "\n", $child_out ), 'GONE|keep|yes' ) );

// ---------------------------------------------------------------------
// #475 (S2c): Multi-approver pool, unanimous same-version approval, conflicts, migration.
// ---------------------------------------------------------------------
$GLOBALS['OPTIONS_STORE'] = [ PressHub_Settings_Cleanup::VERSION_OPTION => 5, 'presshub_ai_journalist_team_approval_editor' => 9 ];
PressHub_Settings_Cleanup::run();
$migrated = $S::get_research_approvers();
rap_check( 'legacy single Approval Editor migrates once to presshub_ai_research_approvers through cleanup 6', [ 9 ] === $migrated && 1 === (int) get_option( 'presshub_ai_research_approvers_migrated', 0 ) && ! array_key_exists( 'presshub_ai_journalist_team_approval_editor', $GLOBALS['OPTIONS_STORE'] ) );

$combined = $A::combine_comments( [
    [ 'comment_id' => 'c1', 'approver_id' => 9, 'text' => 'Remove the Cyprus tax figure from paragraph 2.' ],
    [ 'comment_id' => 'c2', 'approver_id' => 10, 'text' => 'Remove the Cyprus tax figure from paragraph 2.' ],
    [ 'comment_id' => 'c3', 'approver_id' => 11, 'text' => 'Keep the Cyprus tax figure in paragraph 2.' ],
] );
rap_check( 'combine_comments deduplicates identical requests and leaves conflict detection to the orchestrator', 2 === count( $combined['pooled'] ) && [ 9, 10 ] === $combined['pooled'][0]['approvers'] && [] === $combined['conflicts'] );

$non_conflict = $A::combine_comments( [
    [ 'comment_id' => 'c4', 'approver_id' => 9, 'text' => 'Remove the repetitive intro about the minister.' ],
    [ 'comment_id' => 'c5', 'approver_id' => 10, 'text' => 'Add the minister quote from Parliament.' ],
] );
rap_check( 'combine_comments does not flag bag-of-words false conflicts sharing a noun', 2 === count( $non_conflict['pooled'] ) && [] === $non_conflict['conflicts'] );

// Setup Check errors when research articles on and approvers empty.
$GLOBALS['OPTIONS_STORE'] = [ 'presshub_ai_research_articles_enabled' => 1, 'presshub_ai_research_approvers' => [] ];
$setup_msgs = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
rap_check( 'Setup Check flags missing research approvers when research articles enabled', false !== stripos( $setup_msgs, 'approver' ) );

// ---------------------------------------------------------------------
// #527: code-check warnings (a missing source language) show in the
// approval hand-off: package, email, approval box and Hub approval section.
// ---------------------------------------------------------------------
$reset_world();
$warn_post = $make_ready_post();
$warn_text = 'The draft cites no verified source in each language it was given: missing el. The article continues with this warning.';
update_post_meta( $warn_post, '_presshub_research_article_warnings', [ $warn_text ] );
$warn_pkg = $A::approval_package( $warn_post );
rap_check( '#527 approval package carries the check warning naming el', isset( $warn_pkg['warnings'] ) && is_array( $warn_pkg['warnings'] ) && false !== strpos( implode( ' ', $warn_pkg['warnings'] ), 'missing el' ) );
$GLOBALS['SENT_EMAILS'] = [];
$A::start_approval( $warn_post );
$warn_mail = (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' );
rap_check( '#527 approval email shows the check warning naming el', false !== strpos( $warn_mail, 'Warnings from the checks' ) && false !== strpos( $warn_mail, 'missing el' ) );
$warn_box = $A::render_box( get_post( $warn_post ) );
rap_check( '#527 approval box shows the check warning naming el', false !== strpos( $warn_box, 'Warnings from the checks' ) && false !== strpos( $warn_box, 'missing el' ) );
$warn_hub = $A::render_hub_section( $date );
rap_check( '#527 Hub approval section shows the check warning naming el', false !== strpos( $warn_hub, 'missing el' ) );
$warn_tok = $raw_token_from_emails();
$GLOBALS['SENT_EMAILS'] = [];
$queue_openai( [ $review_none, $good_qa ] );
$warn_cc = $A::submit_corrected( $warn_post, $warn_tok, 'Διορθωμένος τίτλος', $valid_corrected_body(), 9 );
rap_check( '#527 a corrected version that needs no language warning clears the warning meta', ! is_wp_error( $warn_cc ) && '' === (string) get_post_meta( $warn_post, '_presshub_research_article_warnings', true ) );

// ---------------------------------------------------------------------
// #533: reader-facing AI-assistance note and named journalist sign-off.
// ---------------------------------------------------------------------
$GLOBALS['MOCK_USERS'][10]->allcaps[ PressHub_Capabilities::briefing() ] = true;
$has_note_methods = method_exists( $S, 'get_research_ai_note_enabled' ) && method_exists( $S, 'get_research_ai_note_template' ) && method_exists( $S, 'get_research_ai_note_page_id' ) && method_exists( $S, 'sanitize_research_ai_note_template' ) && method_exists( $S, 'sanitize_research_ai_note_page_id' );
$note_opts = [ 'presshub_ai_research_ai_note_enabled', 'presshub_ai_research_ai_note_template', 'presshub_ai_research_ai_note_page_id' ];
$reset_world();
$all533 = PressHub_Settings_Registry::all();
$note_entries_ok = true;
foreach ( $note_opts as $opt ) {
    $e = $all533[ $opt ] ?? null;
    if ( ! is_array( $e ) || 'active' !== ( $e['status'] ?? '' ) || empty( $e['rendered'] ) || 'daily-briefing' !== PressHub_Settings_Sections::section_of( $opt ) ) {
        $note_entries_ok = false;
    }
}
rap_check( '#533 three AI note settings are registered active and rendered in daily-briefing', $has_note_methods && $note_entries_ok && 0 === (int) ( $all533['presshub_ai_research_ai_note_enabled']['default'] ?? -1 ) && 0 === (int) ( $all533['presshub_ai_research_ai_note_page_id']['default'] ?? -1 ) );
rap_check( '#533 AI note switch defaults off and page defaults to none', $has_note_methods && false === $S::get_research_ai_note_enabled() && 0 === $S::get_research_ai_note_page_id() );
$note_asset = method_exists( 'PressHub_AI_Prompt_Loader', 'get_research_ai_note_template' ) ? PressHub_AI_Prompt_Loader::get_research_ai_note_template() : '';
rap_check( '#533 default note template comes from the asset with editors, date and page placeholders', $has_note_methods && '' !== trim( $note_asset ) && false !== strpos( $note_asset, '{editors}' ) && false !== strpos( $note_asset, '{date}' ) && false !== strpos( $note_asset, '{ai_page_link}' ) && trim( $note_asset ) === $S::get_research_ai_note_template() );
rap_check( '#533 note template sanitizer trims, bounds length and getter uses a saved template', $has_note_methods && 'Δικό μας {editors}' === $S::sanitize_research_ai_note_template( '  Δικό μας {editors}  ' ) && 2000 === strlen( $S::sanitize_research_ai_note_template( str_repeat( 'a', 2500 ) ) ) );
update_option( 'presshub_ai_research_ai_note_template', 'Δικό μας {editors} {date}' );
$saved_note_template = $has_note_methods ? $S::get_research_ai_note_template() : '';
update_option( 'presshub_ai_research_ai_note_template', '' );
$empty_note_template = $has_note_methods ? $S::get_research_ai_note_template() : '';
rap_check( '#533 saved template is used and an empty template falls back to the asset default', 'Δικό μας {editors} {date}' === $saved_note_template && '' !== trim( $note_asset ) && trim( $note_asset ) === trim( $empty_note_template ) );
rap_check( '#533 page id sanitizer clamps missing and negative values to 0 and keeps a page id', $has_note_methods && 0 === $S::sanitize_research_ai_note_page_id( 'abc' ) && 0 === $S::sanitize_research_ai_note_page_id( -5 ) && 77 === $S::sanitize_research_ai_note_page_id( '77' ) );

$reset_world();
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Πώς χρησιμοποιούμε την τεχνητή νοημοσύνη' ];
$GLOBALS['POSTS_STORE'][78] = [ 'ID' => 78, 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Πρόχειρη σελίδα' ];
$GLOBALS['GET_POSTS_RESULT'] = [ 77, 78 ];
$page_missing_err = PressHub_AI_Research_Articles::validate_settings( [ 'presshub_ai_research_ai_note_page_id' => 999 ] );
$page_draft_err   = PressHub_AI_Research_Articles::validate_settings( [ 'presshub_ai_research_ai_note_page_id' => 78 ] );
rap_check( '#533 AI-use page validation refuses missing and unpublished pages and accepts 0 or a published page', ! empty( $page_missing_err['presshub_ai_research_ai_note_page_id'] ?? '' ) && ! empty( $page_draft_err['presshub_ai_research_ai_note_page_id'] ?? '' ) && [] === PressHub_AI_Research_Articles::validate_settings( [ 'presshub_ai_research_ai_note_page_id' => 0 ] ) && [] === PressHub_AI_Research_Articles::validate_settings( [ 'presshub_ai_research_ai_note_page_id' => 77 ] ) );
$note_settings_html = presshub_test_render_section( 'daily-briefing' );
rap_check( '#533 switch, template and page fields render in Daily Briefing with Load default template and the published page', false !== strpos( $note_settings_html, 'name="presshub_ai_research_ai_note_enabled"' ) && false !== strpos( $note_settings_html, 'name="presshub_ai_research_ai_note_template"' ) && false !== strpos( $note_settings_html, 'Load default template' ) && false !== strpos( $note_settings_html, 'name="presshub_ai_research_ai_note_page_id"' ) && false !== strpos( $note_settings_html, 'Πώς χρησιμοποιούμε την τεχνητή νοημοσύνη' ) );

// Switch off: publishing is unchanged and no note is added.
$reset_world();
$off_post = $make_ready_post();
$A::start_approval( $off_post );
$off_tok = $raw_token_from_emails();
$off_res = $A::approve( $off_post, $off_tok, 9 );
$off_content = (string) ( $GLOBALS['POSTS_STORE'][ $off_post ]['post_content'] ?? '' );
rap_check( '#533 switch off leaves publishing unchanged and adds no AI note', is_array( $off_res ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $off_post ]['post_status'] ?? '' ) && false === strpos( $off_content, 'presshub-ai-note' ) && empty( get_post_meta( $off_post, '_presshub_research_ai_note', true ) ) );

// Switch on with two approvers and an AI-use page.
$reset_world( [ 'presshub_ai_research_approvers' => [ 9, 10 ], 'presshub_ai_research_ai_note_enabled' => 1, 'presshub_ai_research_ai_note_page_id' => 77, 'presshub_ai_research_articles_stagger_min' => 0 ] );
$GLOBALS['POSTS_STORE'][77] = [ 'ID' => 77, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Πώς χρησιμοποιούμε την τεχνητή νοημοσύνη' ];
$on_post = $make_ready_post();
$GLOBALS['SENT_EMAILS'] = [];
$A::start_approval( $on_post );
$tokens_by_email = [];
foreach ( (array) $GLOBALS['SENT_EMAILS'] as $note_mail ) {
    if ( preg_match( '/presshub_approval=([A-Za-z0-9_\-%]+)/', (string) ( $note_mail['message'] ?? '' ), $nm ) ) {
        $tokens_by_email[ (string) ( $note_mail['to'] ?? '' ) ] = rawurldecode( $nm[1] );
    }
}
$fin_on = $A::approve( $on_post, $tokens_by_email['approver@example.test'] ?? '', 9 );
$on_content = (string) ( $GLOBALS['POSTS_STORE'][ $on_post ]['post_content'] ?? '' );
$on_meta = get_post_meta( $on_post, '_presshub_research_ai_note', true );
$on_names = is_array( $on_meta ) ? array_column( (array) ( $on_meta['editors'] ?? [] ), 'name' ) : [];
$note_pos = strpos( $on_content, 'presshub-ai-note' );
$piges_pos = strpos( $on_content, '<h2>Πηγές</h2>' );
rap_check( '#533 publishing with the switch on after one editor approves adds the note before Πηγές with that editor name and approval date', is_array( $fin_on ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $on_post ]['post_status'] ?? '' ) && false !== $note_pos && false !== $piges_pos && $note_pos < $piges_pos && false !== strpos( $on_content, 'τεχνητής νοημοσύνης του PressHub' ) && false !== strpos( $on_content, 'Approval Editor' ) && is_array( $on_meta ) && false !== strpos( $on_content, (string) ( $on_meta['date'] ?? 'MISSING-DATE' ) ) );
rap_check( '#533 note record stores names, date, version, page and escaped link', is_array( $on_meta ) && [ 'Approval Editor' ] === $on_names && 77 === (int) ( $on_meta['page_id'] ?? 0 ) && 'http://example.test/?p=77' === (string) ( $on_meta['page_url'] ?? '' ) && false !== strpos( (string) ( $on_meta['note_html'] ?? '' ), '<a href="http://example.test/?p=77">Πώς χρησιμοποιούμε την τεχνητή νοημοσύνη</a>' ) && 32 === strlen( (string) ( $on_meta['version_hash'] ?? '' ) ) );
$on_box = $A::render_box( get_post( $on_post ) );
rap_check( '#533 approval box shows the stored AI note record for editors', false !== strpos( $on_box, 'AI-assistance note on the published article' ) && false !== strpos( $on_box, 'Approval Editor' ) && false !== strpos( $on_box, substr( (string) ( $on_meta['version_hash'] ?? '' ), 0, 8 ) ) );

// No AI-use page: the page line is left out cleanly.
$reset_world( [ 'presshub_ai_research_ai_note_enabled' => 1, 'presshub_ai_research_ai_note_page_id' => 0 ] );
$nopage_post = $make_ready_post();
$A::start_approval( $nopage_post );
$nopage_tok = $raw_token_from_emails();
$GLOBALS['SENT_EMAILS'] = [];
$A::approve( $nopage_post, $nopage_tok, 9 );
$nopage_content = (string) ( $GLOBALS['POSTS_STORE'][ $nopage_post ]['post_content'] ?? '' );
rap_check( '#533 no AI-use page keeps the note and drops the page line and placeholders cleanly', false !== strpos( $nopage_content, 'presshub-ai-note' ) && false !== strpos( $nopage_content, 'Approval Editor' ) && false === strpos( $nopage_content, 'Περισσότερα για τη χρήση' ) && false === strpos( $nopage_content, '{ai_page_link}' ) && false === strpos( $nopage_content, '{editors}' ) && false === strpos( $nopage_content, '{date}' ) );

// Custom template text is escaped, not run as HTML.
$reset_world( [ 'presshub_ai_research_ai_note_enabled' => 1, 'presshub_ai_research_ai_note_template' => 'Έλεγχος: {editors} <b>{date}</b>' ] );
$custom_post = $make_ready_post();
$A::start_approval( $custom_post );
$custom_tok = $raw_token_from_emails();
$GLOBALS['SENT_EMAILS'] = [];
$A::approve( $custom_post, $custom_tok, 9 );
$custom_content = (string) ( $GLOBALS['POSTS_STORE'][ $custom_post ]['post_content'] ?? '' );
rap_check( '#533 custom note template is HTML-escaped when inserted', false !== strpos( $custom_content, 'Έλεγχος: Approval Editor &lt;b&gt;' ) && false === strpos( $custom_content, '<b>' ) );

// Scheduled approval gets the note when scheduled.
$reset_world( [ 'presshub_ai_research_ai_note_enabled' => 1, 'presshub_ai_research_ai_note_page_id' => 0, 'presshub_ai_research_articles_stagger_min' => 90 ] );
$sched_post = $make_ready_post();
$A::start_approval( $sched_post );
$sched_tok = $raw_token_from_emails();
$GLOBALS['SENT_EMAILS'] = [];
$sched_res = $A::approve( $sched_post, $sched_tok, 9 );
$sched_content = (string) ( $GLOBALS['POSTS_STORE'][ $sched_post ]['post_content'] ?? '' );
rap_check( '#533 scheduled approved article gets the note when it is scheduled', is_array( $sched_res ) && 'future' === ( $GLOBALS['POSTS_STORE'][ $sched_post ]['post_status'] ?? '' ) && false !== strpos( $sched_content, 'presshub-ai-note' ) && (int) ( $sched_res['scheduled_slot'] ?? 0 ) > 0 && ! empty( get_post_meta( $sched_post, '_presshub_research_ai_note', true ) ) );

// ---------------------------------------------------------------------
// #532: approval hand-off shows legal setting, fact-check/legal results and pre-publish checklist.
// ---------------------------------------------------------------------
$reset_world();
$handoff_post = $make_ready_post();
update_post_meta( $handoff_post, '_presshub_research_orchestrator_summary', [
    'what_it_did'    => [ 'Searched and drafted.' ],
    'code_checks_ok' => true,
    'reviews'        => [
        'fact_check'   => [ 'status' => 'completed', 'blocking_count' => 0, 'non_blocking_count' => 1, 'summary' => 'All 4 claims verified.' ],
        'legal_review' => [ 'status' => 'completed', 'risk' => 'low', 'recommend_human_review' => false, 'right_of_reply_status' => 'included', 'summary' => 'Reply included.' ],
    ],
] );
$handoff_pkg = $A::approval_package( $handoff_post );
$qs_item = null;
foreach ( (array) ( $handoff_pkg['pre_publish_checklist'] ?? [] ) as $chk_item ) {
    if ( 'quotes_sources' === ( $chk_item['key'] ?? '' ) ) { $qs_item = $chk_item; }
}
rap_check( '#532 approval package includes legal_setting, reviews and 5-item pre_publish_checklist', 'alert' === ( $handoff_pkg['legal_setting']['action'] ?? '' ) && 'completed' === ( $handoff_pkg['reviews']['fact_check']['status'] ?? '' ) && 5 === count( (array) ( $handoff_pkg['pre_publish_checklist'] ?? [] ) ) && is_array( $qs_item ) && true === ( $qs_item['done'] ?? false ) );
$GLOBALS['SENT_EMAILS'] = [];
$A::start_approval( $handoff_post );
$handoff_mail = (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' );
$handoff_box  = $A::render_box( get_post( $handoff_post ) );
rap_check( '#532 approval email and box show legal setting, fact-check/legal summaries, plain RoR label and pre-publish checklist', false !== strpos( $handoff_mail, 'QA legal setting: alert' ) && false !== strpos( $handoff_mail, 'Fact-check: Completed (0 blocking, 1 non-blocking) — All 4 claims verified.' ) && false !== strpos( $handoff_mail, 'right of reply: Response included' ) && false !== strpos( $handoff_mail, 'human review recommended: no' ) && false !== strpos( $handoff_mail, 'Pre-publish checklist' ) && false !== strpos( $handoff_box, 'QA legal setting: alert' ) && false !== strpos( $handoff_box, 'Pre-publish checklist' ) );

// Without code_checks_ok, quotes_sources checklist item stays unchecked even when sources exist.
update_post_meta( $handoff_post, '_presshub_research_orchestrator_summary', [
    'what_it_did'    => [ 'Searched and drafted.' ],
    'code_checks_ok' => false,
    'reviews'        => [
        'fact_check'   => [ 'status' => 'completed', 'blocking_count' => 0, 'non_blocking_count' => 0, 'summary' => 'Verified.' ],
        'legal_review' => [ 'status' => 'completed', 'risk' => 'low', 'recommend_human_review' => false, 'right_of_reply_status' => 'sought_no_reply', 'summary' => 'Sought.' ],
    ],
] );
$handoff_pkg2 = $A::approval_package( $handoff_post );
$qs_item2 = null;
foreach ( (array) ( $handoff_pkg2['pre_publish_checklist'] ?? [] ) as $chk_item ) {
    if ( 'quotes_sources' === ( $chk_item['key'] ?? '' ) ) { $qs_item2 = $chk_item; }
}
$handoff_box2 = $A::render_box( get_post( $handoff_post ) );
rap_check( '#532 quotes_sources requires verified code checks and sought_no_reply renders plain label', is_array( $qs_item2 ) && false === ( $qs_item2['done'] ?? true ) && false !== strpos( $handoff_box2, 'right of reply: Response sought' ) );

// Regression: submit_comments() runs web_search tool even when initial round-1 drafting already consumed 8/8 round_turns.
$reset_world( [ 'presshub_ai_research_round_max_loops' => 2, 'presshub_ai_research_orchestrator_max_turns_per_round' => 8, 'presshub_ai_research_orchestrator_max_turns_per_article' => 20 ] );
$rt_post = $make_ready_post();
update_post_meta( $rt_post, PressHub_AI_Research_Orchestrator::USAGE_META, [ 'article_turns' => 8, 'round' => 1, 'round_turns' => 8, 'round_searches' => 0, 'round1_searches' => 2, 'extra_turns' => 0, 'extra_round_turns' => 0, 'cost_article_usd' => 0.1 ] );
$A::start_approval( $rt_post );
$rt_tok = $raw_token_from_emails( 'approver@example.test' );
$GLOBALS['SENT_EMAILS'] = [];
$GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'][] = [ 'callback' => static function ( $tools ) {
    $tools['web_search'] = [
        'label' => 'Web search stub', 'description' => 'Stubbed successful search', 'cost_class' => 'search', 'required' => [],
        'call'  => static function () {
            return [ 'sources' => [ [ 'title' => 'Επιπλέον πηγή', 'url' => 'https://news.example/extra', 'date' => '2026-12-20', 'snippet' => 'Επιπλέον στοιχεία.', 'source_type' => 'web_search', 'language' => 'el' ] ] ];
        },
    ];
    return $tools;
}, 'priority' => 10, 'accepted_args' => 1 ];
$orch_search_rt = wp_json_encode( [ 'decision' => 'continue', 'reason' => 'additional search requested', 'assignment' => [ 'tool' => 'web_search', 'args' => [ 'queries' => [ 'έργα κέντρο' ] ] ] ], JSON_UNESCAPED_UNICODE );
$queue_openai( [ $orch_search_rt, $orch_ready, $article_json( 'Revised with extra search' ), $review_none, $good_qa ] );
$rt_res = $A::submit_comments( $rt_post, $rt_tok, 'Please run additional research and searches.', 9 );
unset( $GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'] );
$rt_usage = PressHub_AI_Research_Orchestrator::usage( $rt_post, $date, 1 );
rap_check( 'submit_comments runs web_search tool even when round 1 finished at 8/8 round_turns', is_array( $rt_res ) && ! is_wp_error( $rt_res ) && 'awaiting_approval' === ( $rt_res['outcome'] ?? '' ) && 1 === (int) ( $rt_usage['round_searches'] ?? 0 ) && (int) ( $rt_usage['article_turns'] ?? 0 ) >= 9 && 2 === (int) ( $rt_usage['round_turns'] ?? 0 ) );

// v2.143.48: One-click Run pending comments recovery on a parked comments_open post.
$reset_world( [ 'presshub_ai_research_approvers' => [ 9, 10 ], 'presshub_ai_research_round_max_loops' => 2 ] );
$pc_post = $make_ready_post();
$A::start_approval( $pc_post );
$pc_state = $A::get_state( $pc_post );
$pc_state['approval_state'] = 'comments_open';
$pc_state['comment_round']  = 0;
$pc_state['round_comments'] = [
    [
        'comment_id'   => 'c_1_9_1',
        'approver_id'  => 9,
        'round'        => 1,
        'version_hash' => (string) ( $pc_state['version_hash'] ?? '' ),
        'text'         => 'Add more background and clarify title.',
        'at'           => time(),
        'via'          => 'mailbox_reply',
    ],
];
update_post_meta( $pc_post, '_presshub_journalist_team_approval', $pc_state );
update_post_meta( $pc_post, '_presshub_journalist_team_state', 'comments_open' );
$pc_box_html = $A::render_box( get_post( $pc_post ) );
$pc_hub_html = $A::render_hub_section( $date );
rap_check( 'parked comments_open post renders Run pending comments and Resend buttons', false !== strpos( $pc_box_html, 'value="run_pending_comments"' ) && false !== strpos( $pc_box_html, 'value="resend"' ) && false !== strpos( $pc_hub_html, 'value="run_pending_comments"' ) );
$queue_openai( [ $orch_ready, $article_json( 'Revised from pending comments' ), $review_none, $good_qa ] );
$GLOBALS['SENT_EMAILS'] = [];
$pc_res = $A::run_pending_comments( $pc_post, 9 );
$pc_after = $A::get_state( $pc_post );
$pc_fwd_tos = array_column( array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) ( $m['subject'] ?? '' ), 'Editor response' ); } ), 'to' );
rap_check( 'run_pending_comments executes revision, advances comment_round, forwards notice, and sends fresh round', is_array( $pc_res ) && ! is_wp_error( $pc_res ) && 'awaiting_approval' === ( $pc_res['outcome'] ?? '' ) && 1 === (int) ( $pc_after['comment_round'] ?? 0 ) && in_array( 'approver@example.test', $pc_fwd_tos, true ) && in_array( 'other@example.test', $pc_fwd_tos, true ) );

// v2.143.50: Failed revision reverts to awaiting_approval with saved round_comments, rolls back comment_round, and keeps Run pending comments available.
$reset_world();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9, 10 ];
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_round_max_loops'] = 1;
$pf_post = $make_ready_post();
$A::start_approval( $pf_post );
$pf_state = $A::get_state( $pf_post );
$pf_state['approval_state'] = 'comments_open';
$pf_state['comment_round']  = 0;
$pf_state['round_comments'] = [
    [
        'comment_id'   => 'c_1_9_1',
        'approver_id'  => 9,
        'round'        => 1,
        'version_hash' => (string) ( $pf_state['version_hash'] ?? '' ),
        'text'         => 'Clarify headline and add background.',
        'at'           => time(),
        'via'          => 'mailbox_reply',
    ],
];
update_post_meta( $pf_post, '_presshub_journalist_team_approval', $pf_state );
update_post_meta( $pf_post, '_presshub_journalist_team_state', 'comments_open' );
$queue_openai( [ json_encode( [ 'decision' => 'ask_editors', 'reason' => 'Stopped for test' ] ) ] );
$pf_fail = $A::run_pending_comments( $pf_post, 9 );
$pf_after_fail = $A::get_state( $pf_post );
$pf_box = $A::render_box( get_post( $pf_post ) );
$pf_hub = $A::render_hub_section( $date );
rap_check(
    'v2.143.50 failed revision reverts to awaiting_approval, rolls back comment_round, and keeps Run pending comments button',
    is_wp_error( $pf_fail )
    && 'awaiting_approval' === ( $pf_after_fail['approval_state'] ?? '' )
    && 0 === (int) ( $pf_after_fail['comment_round'] ?? -1 )
    && $A::can_run_pending_comments( $pf_after_fail )
    && false !== strpos( $pf_box, 'value="run_pending_comments"' )
    && false !== strpos( $pf_hub, 'value="run_pending_comments"' )
);
$pf_conflict_state = $pf_after_fail;
$pf_conflict_state['conflicts'] = [ [ 'a' => 'add', 'b' => 'remove' ] ];
rap_check( 'v2.143.50 can_run_pending_comments is false when conflicts exist', false === $A::can_run_pending_comments( $pf_conflict_state ) );
$queue_openai( [ $orch_ready, $article_json( 'Retried after failed revision' ), $review_none, $good_qa ] );
$pf_retry = $A::run_pending_comments( $pf_post, 9 );
$pf_after_retry = $A::get_state( $pf_post );
rap_check(
    'v2.143.50 run_pending_comments retries from awaiting_approval and sends fresh round',
    is_array( $pf_retry )
    && ! is_wp_error( $pf_retry )
    && 'awaiting_approval' === ( $pf_retry['outcome'] ?? '' )
    && 1 === (int) ( $pf_after_retry['comment_round'] ?? 0 )
);

// ---------------------------------------------------------------------
// #626: approval comment revision draft reserve and clean limit/timeout stops.
// ---------------------------------------------------------------------
$fc_ok_626 = wp_json_encode( [ 'summary' => 'Verified.', 'ledger' => [] ] );
$lr_ok_626 = wp_json_encode( [ 'risk' => 'low', 'has_allegation' => false, 'right_of_reply_status' => 'not_applicable', 'summary' => 'OK.', 'recommend_human_review' => false, 'findings' => [] ] );
$cont_626  = wp_json_encode( [ 'decision' => 'continue', 'reason' => 'More research', 'assignment' => [ 'tool' => 'knowledge_read', 'reason' => 'check guidance', 'args' => [] ] ], JSON_UNESCAPED_UNICODE );
$reset_world( [ 'presshub_ai_research_round_max_loops' => 2, 'presshub_ai_research_orchestrator_max_turns_per_round' => 4, 'presshub_ai_research_orchestrator_max_turns_per_article' => 20 ] );
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok = $raw_token_from_emails();
$queue_openai( [ $cont_626, $cont_626, $article_json( 'Διορθωμένος τίτλος #626' ), $fc_ok_626, $lr_ok_626, $good_qa ] );
$GLOBALS['SENT_EMAILS'] = [];
$c626 = $A::submit_comments( $post_id, $tok, 'Διόρθωσε την πρώτη παράγραφο #626.', 9 );
$st626 = $A::get_state( $post_id );
$u626  = PressHub_AI_Research_Orchestrator::usage( $post_id, $date, 1 );
$v626  = $H::versions( $post_id );
$latest626 = ! empty( $v626 ) ? (array) end( $v626 ) : [];
$cr626 = (array) ( $latest626['data']['comment_report'][0] ?? [] );
rap_check( '#626 approval comment revision reserves turns, forces the revised draft and reports the comment done', ! is_wp_error( $c626 ) && 'awaiting_approval' === ( $c626['outcome'] ?? '' ) && 1 === (int) ( $st626['comment_round'] ?? 0 ) && 'Διορθωμένος τίτλος #626' === (string) ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_title'] ?? '' ) && 'done' === ( $cr626['status'] ?? '' ) && 'Διόρθωσε την πρώτη παράγραφο #626.' === (string) ( $cr626['text'] ?? '' ) && 4 === (int) ( $u626['round_turns'] ?? 0 ) );

// Cost ceiling reached during a comment revision stops cleanly with the comments kept for Run pending comments.
$reset_world( [ 'presshub_ai_research_round_max_loops' => 2, 'presshub_ai_research_max_cost_per_article' => 5.0 ] );
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok = $raw_token_from_emails();
update_post_meta( $post_id, PressHub_AI_Research_Orchestrator::USAGE_META, [ 'article_turns' => 3, 'round' => 1, 'round_turns' => 2, 'round_searches' => 0, 'extra_turns' => 0, 'extra_round_turns' => 0, 'cost_article_usd' => 5.0 ] );
$queue_openai( [] );
$GLOBALS['SENT_EMAILS'] = [];
$c626_cost = $A::submit_comments( $post_id, $tok, 'Add background after the cost stop #626.', 9 );
$st626_cost = $A::get_state( $post_id );
$box626_cost = $A::render_box( get_post( $post_id ) );
$cr626_cost = (array) ( $st626_cost['comment_report'][0] ?? [] );
rap_check( '#626 comment revision stopped on cost limit keeps the comments and Run pending comments', is_wp_error( $c626_cost ) && false !== stripos( $c626_cost->get_error_message(), 'cost limit' ) && 'awaiting_approval' === ( $st626_cost['approval_state'] ?? '' ) && 0 === (int) ( $st626_cost['comment_round'] ?? -1 ) && 1 === count( (array) ( $st626_cost['round_comments'] ?? [] ) ) && 'Add background after the cost stop #626.' === (string) ( $st626_cost['round_comments'][0]['text'] ?? '' ) && $A::can_run_pending_comments( $st626_cost ) && false !== strpos( $box626_cost, 'value="run_pending_comments"' ) && 'not_done' === ( $cr626_cost['status'] ?? '' ) );

// A comment revision that timed out keeps the saved comments and offers Run pending comments.
$reset_world( [ 'presshub_ai_research_round_max_loops' => 2 ] );
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$st626_to = $A::get_state( $post_id );
$st626_to['approval_state']      = 'comments_open';
$st626_to['comment_round']       = 1;
$st626_to['round_comments']      = [ [
    'comment_id'   => 'c_1_9_1',
    'approver_id'  => 9,
    'round'        => 1,
    'version_hash' => (string) ( $st626_to['version_hash'] ?? '' ),
    'text'         => 'Keep this comment after timeout #626.',
    'at'           => time(),
    'via'          => 'mailbox_reply',
] ];
$st626_to['comments_started_at'] = time() - 3 * 3600;
$st626_to['comments_queued']     = [];
$A::save_state( $post_id, $st626_to );
update_post_meta( $post_id, '_presshub_journalist_team_state', 'comments_open' );
$GLOBALS['SENT_EMAILS'] = [];
$rec626 = $A::recover_stale_comments( $post_id, 45 * 60 );
$st626_after = $A::get_state( $post_id );
$box626_to = $A::render_box( get_post( $post_id ) );
rap_check( '#626 timed-out comment revision keeps comments and Run pending comments', true === $rec626 && 'awaiting_approval' === ( $st626_after['approval_state'] ?? '' ) && 0 === (int) ( $st626_after['comment_round'] ?? -1 ) && 1 === count( (array) ( $st626_after['round_comments'] ?? [] ) ) && 'Keep this comment after timeout #626.' === (string) ( $st626_after['round_comments'][0]['text'] ?? '' ) && $A::can_run_pending_comments( $st626_after ) && false !== strpos( $box626_to, 'value="run_pending_comments"' ) && '' !== (string) ( $st626_after['error'] ?? '' ) );

// ---------------------------------------------------------------------
// #581: approval-box comments are queued for WP-Cron; a lost revision is reopened by the watchdog.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_research_round_max_loops' => 2 ] );
$q_post = $make_ready_post();
$A::start_approval( $q_post );
$q_tok = $raw_token_from_emails();
$GLOBALS['SCHEDULED_EVENTS'] = [];
$GLOBALS['RAP_REQUESTS']      = [];
$GLOBALS['CURRENT_USER_ID']   = 9;
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['NONCE_VALID']       = true;
$_POST = [ '_wpnonce' => 'valid', 'post_id' => $q_post, 'approval_action' => 'comments', 'approval_token' => $q_tok, 'comments' => 'Πρόσθεσε μια πηγή.' ];
try { $A::handle_action(); } catch ( Throwable $t ) { /* redirect */ }
$_POST = [];
$q_state  = $A::get_state( $q_post );
$q_events = array_values( array_filter( (array) $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) use ( $A ) { return $A::COMMENTS_HOOK === ( $e['hook'] ?? '' ); } ) );
rap_check( '#581 approval-box Comments are queued for WP-Cron (no AI call in the request)', 'comments_open' === ( $q_state['approval_state'] ?? '' ) && 1 === count( $q_events ) && [ $q_post, 9, 1 ] === array_map( 'intval', (array) ( $q_events[0]['args'] ?? [] ) ) && 0 === count( $GLOBALS['RAP_REQUESTS'] ) && (int) ( $q_state['comments_started_at'] ?? 0 ) > 0 );
// The queued revision runs from the cron handler (only while research articles are on, #582).
update_option( 'presshub_ai_research_articles_enabled', 1 );
$queue_openai( [ $orch_ready, $article_json( 'Μετά από ουρά' ), $review_none, $good_qa ] );
$A::handle_comments_revision( $q_post, 9, 1 );
update_option( 'presshub_ai_research_articles_enabled', 0 );
$q_after = $A::get_state( $q_post );

rap_check( '#581 the cron handler runs the queued revision and opens a fresh round', 'awaiting_approval' === ( $q_after['approval_state'] ?? '' ) && 1 === (int) ( $q_after['comment_round'] ?? 0 ) && count( $GLOBALS['RAP_REQUESTS'] ) > 0 );
// A revision that never finished is reopened after the stale window.
$s_state = $A::get_state( $q_post );
$s_state['approval_state']      = 'comments_open';
$s_state['comment_round']       = 2;
$s_state['comments_started_at'] = time() - 3 * 3600;
$s_state['comments_queued']     = [];
$A::save_state( $q_post, $s_state );
update_post_meta( $q_post, '_presshub_journalist_team_state', 'comments_open' );
$recovered = $A::recover_stale_comments( $q_post, 45 * 60 );
$s_after   = $A::get_state( $q_post );
rap_check( '#581 a comments_open round older than the window is reopened with an error', true === $recovered && 'awaiting_approval' === ( $s_after['approval_state'] ?? '' ) && 1 === (int) ( $s_after['comment_round'] ?? 0 ) && '' !== (string) ( $s_after['error'] ?? '' ) && 'awaiting_approval' === get_post_meta( $q_post, '_presshub_journalist_team_state', true ) );
rap_check( '#581 a fresh comments_open round is left alone', false === $A::recover_stale_comments( $q_post, 45 * 60 ) );

// ---------------------------------------------------------------------
// #636: multi-tick checkpointed approval comment revision does not reset round_turns.
// ---------------------------------------------------------------------
$reset_world( [
    'presshub_ai_research_articles_enabled'               => 1,
    'presshub_ai_research_round_max_loops'                => 2,
    'presshub_ai_research_orchestrator_max_turns_per_round' => 8,
    'presshub_ai_research_orchestrator_max_turns_per_article' => 20,
] );
$cp_post = $make_ready_post();
$A::start_approval( $cp_post );
$cp_tok = $raw_token_from_emails();
$GLOBALS['SCHEDULED_EVENTS'] = [];
$GLOBALS['CURRENT_USER_ID']   = 9;
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['NONCE_VALID']       = true;
$_POST = [ '_wpnonce' => 'valid', 'post_id' => $cp_post, 'approval_action' => 'comments', 'approval_token' => $cp_tok, 'comments' => 'Check airport connectivity data.' ];
try { $A::handle_action(); } catch ( Throwable $t ) { /* redirect */ }
$_POST = [];
$GLOBALS['SCHEDULED_EVENTS'] = [];
$GLOBALS['FILTERS']['presshub_ai_research_orchestrator_time_budget_seconds'][] = [ 'callback' => static function () {
    return 0.000001;
}, 'priority' => 10, 'accepted_args' => 2 ];
$GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'][] = [ 'callback' => static function ( $tools ) {
    $tools['web_search'] = [
        'label'       => 'Web search stub',
        'description' => 'Sleeps briefly then returns source',
        'cost_class'  => 'search',
        'required'    => [],
        'call'        => static function () {
            usleep( 2000 );
            return [ 'sources' => [ [ 'url' => 'https://example.org/cp-source', 'title' => 'CP Source', 'content' => 'Air connectivity data.', 'language' => 'en', 'source_type' => 'web_search' ] ] ];
        },
    ];
    return $tools;
}, 'priority' => 10, 'accepted_args' => 1 ];
$orch_search = wp_json_encode( [ 'decision' => 'continue', 'reason' => 'search first', 'assignment' => [ 'tool' => 'web_search', 'reason' => 'research', 'comment_id' => 'c_1_9_1', 'args' => [ 'queries' => [ [ 'query' => 'cyprus connectivity', 'language' => 'en' ] ] ] ] ] );
$queue_openai( [ $orch_search ] );
$A::handle_comments_revision( $cp_post, 9, 1, 0 );
$cp_state1  = $A::get_state( $cp_post );
$cp_events1 = array_values( array_filter( (array) $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) use ( $A ) { return $A::COMMENTS_HOOK === ( $e['hook'] ?? '' ); } ) );
$cp_usage1  = PressHub_AI_Research_Orchestrator::usage( $cp_post, $date, 1 );
rap_check(
    '#636 tick 1 checkpoints comment revision, keeps comments_open, and schedules tick 1',
    'comments_open' === ( $cp_state1['approval_state'] ?? '' )
    && is_array( PressHub_AI_Research_Orchestrator::load_checkpoint( $cp_post, 'approval:1:1' ) )
    && 1 === count( $cp_events1 )
    && [ $cp_post, 9, 1, 1 ] === array_map( 'intval', (array) ( $cp_events1[0]['args'] ?? [] ) )
    && 1 === (int) ( $cp_usage1['round_turns'] ?? 0 )
);
// Tick 2 resumes without resetting round_turns and finishes revising.
unset( $GLOBALS['FILTERS']['presshub_ai_research_orchestrator_time_budget_seconds'] );
$queue_openai( [ $orch_ready, $article_json( 'Μετά από checkpoint' ), $review_none, $good_qa ] );
$A::handle_comments_revision( $cp_post, 9, 1, 1 );
unset( $GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'] );
$cp_state2 = $A::get_state( $cp_post );
$cp_usage2 = PressHub_AI_Research_Orchestrator::usage( $cp_post, $date, 1 );
rap_check(
    '#636 tick 2 resumes without resetting round_turns, clears checkpoint, and completes approval round',
    'awaiting_approval' === ( $cp_state2['approval_state'] ?? '' )
    && null === PressHub_AI_Research_Orchestrator::load_checkpoint( $cp_post )
    && (int) ( $cp_usage2['round_turns'] ?? 0 ) >= 2
    && ! empty( $cp_state2['comment_report'] )
);

if ( $failures > 0 ) {
    echo "ResearchApprovalTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ResearchApprovalTest: ALL {$checks} CHECKS PASSED\nOK\n";
