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
rap_check( 'retired single-approver/comment-rounds/status options are marked unused', 'unused' === ( $all['presshub_ai_journalist_team_approval_editor']['status'] ?? '' ) && 'unused' === ( $all['presshub_ai_journalist_team_max_comment_rounds']['status'] ?? '' ) && 'unused' === ( $all['presshub_ai_research_articles_status']['status'] ?? '' ) );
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

// Setup check: missing approver fails loudly while the team is on.
$GLOBALS['OPTIONS_STORE'] = [
    'presshub_ai_configured_providers' => $providers,
    'presshub_ai_journalist_team_enabled' => 1,
    'presshub_ai_journalist_team_approval_editor' => 0,
    'admin_email' => 'site-admin@example.test',
    'presshub_ai_qa_editor_email' => 'qa-editor@example.test',
];
$ptexts = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
rap_check( 'Setup Check reports missing Approval Editor when team is on', false !== stripos( $ptexts, 'Approval Editor' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_journalist_team_approval_editor'] = 9;
$ptexts = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
rap_check( 'Setup Check accepts a valid Approval Editor', false === stripos( $ptexts, 'Approval Editor' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_journalist_team_approval_editor'] = 12;
$ptexts = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
rap_check( 'Setup Check reports an unusable Approval Editor', false !== stripos( $ptexts, 'Approval Editor' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_journalist_team_enabled'] = 0;
$GLOBALS['OPTIONS_STORE']['presshub_ai_journalist_team_approval_editor'] = 0;
$ptexts = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
rap_check( 'Setup Check ignores Approval Editor while the team is off', false === stripos( $ptexts, 'Approval Editor' ) );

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
        'presshub_ai_journalist_team_approval_editor' => 9,
        'presshub_ai_journalist_team_approval_wait_hours' => 24,
        'presshub_ai_journalist_team_max_comment_rounds' => 2,
        'presshub_ai_research_articles_status' => 'pending',
        'presshub_ai_research_articles_stagger_min' => 0,
        'presshub_ai_research_articles_min_words' => 450,
        'presshub_ai_research_articles_max_words' => 900,
        'presshub_ai_seo_auto_enabled' => 0,
        'presshub_ai_seo_review_enabled' => 0,
        'presshub_ai_image_feature_enabled' => 0,
        'presshub_ai_qa_enabled' => 1,
        'presshub_ai_qa_editor_email' => 'qa-editor@example.test',
        'admin_email' => 'site-admin@example.test',
    ], $extra );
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
    $reset_world( [ 'presshub_ai_journalist_team_approval_editor' => $uid ] );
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
$reset_world( [ 'presshub_ai_journalist_team_max_comment_rounds' => 2 ] );
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok1 = $raw_token_from_emails();
$comments_ans = wp_json_encode( [ 'decision' => 'revise', 'reason' => 'Σχόλια έκδοσης.', 'instructions' => 'Διόρθωσε την παράγραφο.' ], JSON_UNESCAPED_UNICODE );
$article_v2 = $article_json( 'Διορθωμένος τίτλος v2' );
$queue_openai( [ $comments_ans, $article_v2, $review_done, $good_qa ] );
$GLOBALS['SENT_EMAILS'] = [];
$c1 = $A::submit_comments( $post_id, $tok1, 'Διόρθωσε την πρώτη παράγραφο.', 9 );
$st = $A::get_state( $post_id );
$versions = $H::versions( $post_id );
rap_check( 'Comments runs the team revision, creates a new version, runs QA and emails a fresh round', ! is_wp_error( $c1 ) && 1 === (int) $st['comment_round'] && 'awaiting_approval' === ( $st['approval_state'] ?? '' ) && 'awaiting_approval' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && count( $versions ) >= 2 && 1 === count( $GLOBALS['SENT_EMAILS'] ) && 'approver@example.test' === ( $GLOBALS['SENT_EMAILS'][0]['to'] ?? '' ) && count( array_filter( $H::history( $post_id ), static function ( $r ) { return 'approval_answer' === ( $r['kind'] ?? '' ) && 'comments' === ( $r['data']['action'] ?? '' ); } ) ) >= 1 );
$tok2 = $raw_token_from_emails();
$comment_tokens = $A::get_tokens( $post_id );
rap_check( 'Comments token old round consumed and new round token issued', $tok2 !== $tok1 && 2 === count( $comment_tokens ) && 0 < (int) $comment_tokens[0]['used_at'] && 0 === (int) $comment_tokens[1]['used_at'] );
// Second comment round.
$queue_openai( [ $comments_ans, $article_json( 'Διορθωμένος τίτλος v3' ), $review_done, $good_qa ] );
$GLOBALS['SENT_EMAILS'] = [];
$c2 = $A::submit_comments( $post_id, $tok2, 'Δεύτερος γύρος σχολίων.', 9 );
$st = $A::get_state( $post_id );
rap_check( 'second Comments round works and sends another fresh email', ! is_wp_error( $c2 ) && 2 === (int) $st['comment_round'] && 1 === count( $GLOBALS['SENT_EMAILS'] ) && 'awaiting_approval' === ( $st['approval_state'] ?? '' ) );
$tok3 = $raw_token_from_emails();
// Third comment round hits the max; no team AI calls and no new version.
$versions_before = count( $H::versions( $post_id ) );
$calls_before = count( $GLOBALS['RAP_REQUESTS'] );
$queue_openai( [] );
$GLOBALS['SENT_EMAILS'] = [];
$c3 = $A::submit_comments( $post_id, $tok3, 'Τρίτος γύρος πάνω από το όριο.', 9 );
rap_check( 'after max comment rounds no automatic team revision runs and the post stays Pending', is_array( $c3 ) && 'comments_limit' === ( $c3['outcome'] ?? '' ) && count( $GLOBALS['RAP_REQUESTS'] ) === $calls_before && count( $H::versions( $post_id ) ) === $versions_before && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'awaiting_approval' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && ! empty( $GLOBALS['SENT_EMAILS'] ) );
// Comment revision team failure: no fallback writer, post stays Pending, approver/admin told.
$reset_world( [ 'presshub_ai_journalist_team_max_comment_rounds' => 2 ] );
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok = $raw_token_from_emails();
$queue_openai( [ 'bad one', 'bad two' ] );
$GLOBALS['SENT_EMAILS'] = [];
$cf = $A::submit_comments( $post_id, $tok, 'Σχόλια που αποτυγχάνουν.', 9 );
$hist = $H::history( $post_id );
rap_check( 'comment revision failure does not run a second fallback and tells the editor', is_wp_error( $cf ) && 0 === count( array_filter( $hist, static function ( $r ) { return 'system_fallback' === ( $r['kind'] ?? '' ); } ) ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'awaiting_approval' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && ! empty( $GLOBALS['SENT_EMAILS'] ) );
// Comment revision QA hold: held_qa, no new approval email.
$reset_world( [ 'presshub_ai_journalist_team_max_comment_rounds' => 2 ] );
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok = $raw_token_from_emails();
$queue_openai( [ $comments_ans, $article_json( 'Έκδοση που θα κρατηθεί' ), $review_done, $low_qa ] );
$GLOBALS['SENT_EMAILS'] = [];
$ch = $A::submit_comments( $post_id, $tok, 'Σχόλια που θα κρατηθούν.', 9 );
$st = $A::get_state( $post_id );
$approval_mails = array_filter( $GLOBALS['SENT_EMAILS'], static function ( $m ) { return false !== strpos( (string) $m['message'], 'presshub_approval=' ); } );
rap_check( 'Comments revision held by QA stays Pending in Held by QA and sends no new approval email', ! is_wp_error( $ch ) && 'held_qa' === ( $st['approval_state'] ?? '' ) && 'held' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && empty( $approval_mails ) );

// ---------------------------------------------------------------------
// 8. Corrected version: pass publishes; bad checks or QA hold stay Pending Held.
// ---------------------------------------------------------------------
$reset_world();
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok = $raw_token_from_emails();
$corrected_body = $valid_corrected_body();
$GLOBALS['SENT_EMAILS'] = [];
$queue_openai( [ $good_qa ] );
$cc = $A::submit_corrected( $post_id, $tok, 'Διορθωμένος τίτλος', $corrected_body, 9 );
$st = $A::get_state( $post_id );
$hist = $H::history( $post_id );
rap_check( 'valid Corrected version refreshes Πηγές and publishes on a passing gate', ! is_wp_error( $cc ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'Διορθωμένος τίτλος' === $GLOBALS['POSTS_STORE'][ $post_id ]['post_title'] && false !== strpos( (string) $GLOBALS['POSTS_STORE'][ $post_id ]['post_content'], '<h2>Πηγές</h2>' ) && 'published' === ( $st['approval_state'] ?? '' ) && 'published' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && count( array_filter( $hist, static function ( $r ) { return 'corrected_version' === ( $r['kind'] ?? '' ); } ) ) >= 1 );
// Corrected version with an unsourced quote fails checks: not published, Held, text saved, editor + admin told.
$reset_world();
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok = $raw_token_from_emails();
$bad_body = '<p>Διορθωμένο κείμενο με «ψεύτικο απόσπασμα που δεν υπάρχει».</p><p><a href="https://news.example/a">Πρώτη πηγή</a> <a href="https://news.example/b">Δεύτερη πηγή</a></p>' . $article_body( 'ψεύτικο απόσπασμα που δεν υπάρχει' );
$GLOBALS['SENT_EMAILS'] = [];
$bad_c = $A::submit_corrected( $post_id, $tok, 'Κακός διορθωμένος τίτλος', $bad_body, 9 );
$st = $A::get_state( $post_id );
$hist = $H::history( $post_id );
rap_check( 'Corrected version failing code checks is not published, stays Pending Held, saves text and notifies editor/admin', ! is_wp_error( $bad_c ) && 'failed' === ( $bad_c['status'] ?? '' ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'held' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'held_qa' === ( $st['approval_state'] ?? '' ) && count( array_filter( $hist, static function ( $r ) { return 'corrected_version' === ( $r['kind'] ?? '' ); } ) ) >= 1 && false !== strpos( wp_json_encode( array_column( $GLOBALS['SENT_EMAILS'], 'to' ) ), 'approver@example.test' ) && ( false !== strpos( wp_json_encode( array_column( $GLOBALS['SENT_EMAILS'], 'to' ) ), 'site-admin@example.test' ) || false !== strpos( wp_json_encode( array_column( $GLOBALS['SENT_EMAILS'], 'to' ) ), 'qa-editor@example.test' ) ) );
// Corrected version with valid checks but held QA: not published, Held, notified.
$reset_world();
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok = $raw_token_from_emails();
$GLOBALS['SENT_EMAILS'] = [];
$queue_openai( [ $low_qa ] );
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
$queue_openai( [ $good_qa ] );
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
update_option( 'presshub_ai_journalist_team_approval_editor', 10 );
$tok_new = $raw_token_from_emails();
$st = $A::get_state( $post_id );
$old_try = $A::approve( $post_id, $tok_old, 9 );
$new_try = $A::approve( $post_id, $tok_new, 10 );
rap_check( 'reassigning the Approval Editor invalidates old tokens and sends a fresh link to the new editor', '' !== $tok_new && $tok_new !== $tok_old && 10 === (int) $st['approver_id'] && (int) $st['round'] === 2 && 1 === count( $GLOBALS['SENT_EMAILS'] ) && 'other@example.test' === ( $GLOBALS['SENT_EMAILS'][0]['to'] ?? '' ) && is_wp_error( $old_try ) && ! is_wp_error( $new_try ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) );
// Switch off while awaiting approval: finalised, tokens dead, Pending, notified, never published.
$reset_world();
$post_id = $make_ready_post();
$A::start_approval( $post_id );
$tok_off = $raw_token_from_emails();
$GLOBALS['SENT_EMAILS'] = [];
update_option( 'presshub_ai_journalist_team_enabled', 0 );
$st = $A::get_state( $post_id );
$off_try = $A::approve( $post_id, $tok_off, 9 );
rap_check( 'switch off while awaiting approval closes to team automation, kills tokens, notifies and does not publish', 'finalised' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 0 < (int) $A::get_tokens( $post_id )[0]['used_at'] && is_wp_error( $off_try ) && ! empty( $GLOBALS['SENT_EMAILS'] ) );

// ---------------------------------------------------------------------
// 10. Team-off baseline target status applies only when the team is off.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0, 'presshub_ai_research_articles_status' => 'publish' ] );
$GLOBALS['RAP_PACK'] = $pack;
$topic_state = array_merge( $topic, [ 'status' => 'pending', 'post_id' => 0, 'error' => '', 'attempts' => 0, 'next_at' => 0, 'path' => '', 'fallback' => false, 'generation_record_ids' => [] ] );
$RA::save_run_state( $date, [ 'date' => $date, 'status' => 'running', 'step' => 'draft', 'topics' => [ $topic_state ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
$queue_openai( [ $article_json( 'Άρθρο single writer προς δημοσίευση' ), $good_qa ] );
$RA::step( $date );
$post_id = (int) ( $RA::get_run_state( $date )['topics'][0]['post_id'] ?? 0 );
rap_check( 'team off baseline applies the #411 target status (publish) with no approval email or token', 'publish' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && empty( $GLOBALS['SENT_EMAILS'] ) && 0 === count( $A::get_tokens( $post_id ) ) );
// Team on with publish target still waits for approval and stays Pending.
$reset_world( [ 'presshub_ai_research_articles_status' => 'publish' ] );
$GLOBALS['RAP_PACK'] = $pack;
$topic_state = array_merge( $topic, [ 'status' => 'pending', 'post_id' => 0, 'error' => '', 'attempts' => 0, 'next_at' => 0, 'path' => 'team', 'fallback' => false, 'generation_record_ids' => [] ] );
$RA::save_run_state( $date, [ 'date' => $date, 'status' => 'running', 'step' => 'draft', 'topics' => [ $topic_state ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
$queue_openai( [ $plan_ans, $research_ans, $invest_ans, $write_ans, $article_json(), $review_done, $good_qa ] );
$RA::step( $date );
$run_state = $RA::get_run_state( $date );
$post_id = (int) ( $run_state['topics'][0]['post_id'] ?? 0 );
rap_check( 'team on enters the approval loop on the same Pending post even with a publish target', 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'awaiting_approval' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'awaiting_approval' === ( $A::get_state( $post_id )['approval_state'] ?? '' ) && 1 === count( $GLOBALS['SENT_EMAILS'] ) && 'approver@example.test' === ( $GLOBALS['SENT_EMAILS'][0]['to'] ?? '' ) && 1 === count( $A::get_tokens( $post_id ) ) && 1 === $GLOBALS['RAP_PACK_CALLS'] );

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
$GLOBALS['OPTIONS_STORE'] = [ 'presshub_ai_journalist_team_approval_editor' => 9 ];
$migrated = $S::get_research_approvers();
rap_check( 'legacy single Approval Editor migrates once to presshub_ai_research_approvers', [ 9 ] === $migrated && 1 === (int) get_option( 'presshub_ai_research_approvers_migrated', 0 ) );

$combined = $A::combine_comments( [
    [ 'comment_id' => 'c1', 'approver_id' => 9, 'text' => 'Remove the Cyprus tax figure from paragraph 2.' ],
    [ 'comment_id' => 'c2', 'approver_id' => 10, 'text' => 'Remove the Cyprus tax figure from paragraph 2.' ],
    [ 'comment_id' => 'c3', 'approver_id' => 11, 'text' => 'Keep the Cyprus tax figure in paragraph 2.' ],
] );
rap_check( 'combine_comments deduplicates identical requests and detects direct conflicts', 2 === count( $combined['pooled'] ) && [ 9, 10 ] === $combined['pooled'][0]['approvers'] && 1 === count( $combined['conflicts'] ) );

// Setup Check errors when research articles on and approvers empty.
$GLOBALS['OPTIONS_STORE'] = [ 'presshub_ai_research_articles_enabled' => 1, 'presshub_ai_research_approvers' => [] ];
$setup_msgs = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
rap_check( 'Setup Check flags missing research approvers when research articles enabled', false !== stripos( $setup_msgs, 'approver' ) );

if ( $failures > 0 ) {
    echo "ResearchApprovalTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ResearchApprovalTest: ALL {$checks} CHECKS PASSED\nOK\n";
