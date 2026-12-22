<?php
/**
 * #449 (#411 slice 5B) end-to-end tests.
 *
 * 1. A topic runs the whole path: chosen, drafted by the team (and by the
 *    visible fallback), prepared, approved and published at its spaced slot,
 *    then retained in long-term memory.
 * 2. With the team switch off, #411 behaves exactly as before: one topic
 *    chooser call, the single writer, Πηγές, the QA gate, target status
 *    Publish, no team call, question, approval email or token.
 */

if ( ! function_exists( 'wp_safe_redirect' ) ) {
    function wp_safe_redirect( $location, $status = 302 ) { throw new RuntimeException( 'wp_safe_redirect: ' . (string) $location ); }
}
if ( ! function_exists( 'delete_post_meta' ) ) {
    function delete_post_meta( $post_id, $key, $value = '' ) { unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] ); return true; }
}
if ( ! function_exists( 'add_meta_box' ) ) {
    function add_meta_box( $id, $title, $callback, $screen = null, $context = 'advanced', $priority = 'default' ) { $GLOBALS['META_BOXES'][ $id ] = [ 'title' => $title, 'callback' => $callback ]; }
}
if ( ! function_exists( 'get_post_status' ) ) {
    function get_post_status( $post ) { $id = is_object( $post ) ? (int) $post->ID : (int) $post; return (string) ( $GLOBALS['POSTS_STORE'][ $id ]['post_status'] ?? '' ); }
}
if ( ! function_exists( 'get_users' ) ) {
    function get_users( $args = [] ) { return array_values( array_filter( (array) ( $GLOBALS['MOCK_USERS'] ?? [] ), static function ( $u ) { return ! empty( $u->ID ); } ) ); }
}
if ( ! function_exists( 'user_can' ) ) {
    function user_can( $user_id, $cap ) {
        $u = $GLOBALS['MOCK_USERS'][ (int) $user_id ] ?? null;
        return $u && ( ! empty( $u->allcaps[ $cap ] ) || in_array( $cap, (array) ( $u->caps ?? [] ), true ) );
    }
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

$failures = 0;
$checks   = 0;
function e2e_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$A  = 'PressHub_AI_Journalist_Approval';
$H  = 'PressHub_AI_Journalist_History';
$RA = 'PressHub_AI_Research_Articles';
$B  = 'PressHub_AI_Memory_Bridge';
$S  = 'PressHub_AI_Settings_Storage';
$R  = 'PressHub_AI_Journalist_Research_Profile';
$A::register_hooks();
$H::register_hooks();
$RA::register_hooks();
$B::register_hooks();

$providers = [ [ 'id' => 'openai-main', 'type' => 'openai', 'name' => 'OpenAI', 'enabled' => true, 'api_key' => 'sk-test', 'base_url' => 'https://api.openai.com/v1', 'default_model' => 'gpt-4o', 'available_models' => [ 'gpt-4o' ] ] ];
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID'] = 9;
$GLOBALS['CURRENT_USER_ROLES'] = [ 'editor' ];
$GLOBALS['MOCK_USERS'] = [
    9  => (object) [ 'ID' => 9, 'user_email' => 'approver@example.test', 'display_name' => 'Approval Editor', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'publish_posts' => true ] ],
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

$date = '2026-12-20';
$topic = [
    'slug' => 'roads', 'topic_key' => 'roads', 'story_key' => 'roads',
    'title' => 'Αλλαγές στους δρόμους της πόλης', 'angle' => 'Τι αλλάζει από τη Δευτέρα',
    'story_summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης από τη Δευτέρα και αντιδράσεις κατοίκων.',
    'key_names' => [ 'el' => [ 'Λευκωσία', 'δρόμοι' ], 'en' => [ 'Nicosia', 'roads' ], 'tr' => [ 'Lefkoşa', 'yollar' ] ],
    'key_questions' => [ 'Ποιες αλλαγές;', 'Από πότε;', 'Πώς αντιδρούν;' ],
    'web_queries' => [
        [ 'query' => 'αλλαγές δρόμοι Λευκωσία', 'language' => 'el', 'reason' => '' ],
        [ 'query' => 'Nicosia roads traffic changes', 'language' => 'en', 'reason' => '' ],
        [ 'query' => 'Lefkoşa yollar trafik düzenlemesi', 'language' => 'tr', 'reason' => '' ],
    ], 'hindsight_queries' => [ 'παλιά κίνηση' ],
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
$GLOBALS['E2E_PACK'] = $pack;
$GLOBALS['E2E_PACK_CALLS'] = 0;
add_filter( 'presshub_ai_research_articles_evidence_pack', static function ( $pre, $d, $t ) {
    $GLOBALS['E2E_PACK_CALLS']++;
    return $GLOBALS['E2E_PACK'];
}, 10, 3 );

$para = 'Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με στόχο την ασφάλεια πεζών και ποδηλάτων. Σύνοψη της ανακοίνωσης: τα έργα θα εκτελεστούν σε φάσεις και οι αρμόδιες υπηρεσίες θα ενημερώνουν καθημερινά το κοινό. Τοπικοί φορείς ζητούν διαφάνεια και έγκαιρη πληροφόρηση ενώ οι έμποροι εκφράζουν ανησυχία για την κίνηση πελατών στο κέντρο. ';
$article_body = '<h2>Οι αλλαγές στους δρόμους</h2><p>' . str_repeat( $para, 5 ) . ' <a href="https://news.example/a">Πρώτη πηγή</a></p><h2>Αντιδράσεις κατοίκων</h2><p>' . str_repeat( $para, 5 ) . ' <a href="https://news.example/b">Δεύτερη πηγή</a></p><h2>Τι αλλάζει από τη Δευτέρα</h2><p>' . str_repeat( $para, 5 ) . ' <a href="https://news.example/a">Πρώτη πηγή</a></p><p>Ο εκπρόσωπος δήλωσε: «Η αλλαγή ισχύει από τη Δευτέρα στην κεντρική λεωφόρο.» και παρέπεμψε στις ανακοινώσεις.</p>';
$article_json = wp_json_encode( [ 'headline' => 'Αλλαγές στους δρόμους της πόλης', 'summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο με φάσεις έργων.', 'body' => $article_body, 'source_ids' => [ 'web1', 'web2' ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$plan_ans = wp_json_encode( [ 'decision' => 'write', 'plan' => 'Πλάνο.', 'angle' => 'Αλλαγές', 'sections' => [ 'Τι αλλάζει', 'Αντιδράσεις' ], 'roles' => [ 'researcher', 'investigator', 'writer' ], 'ready_when' => 'Έτοιμο.' ], JSON_UNESCAPED_UNICODE );
$research_ans = wp_json_encode( [ 'notes' => 'Δύο πηγές.', 'gaps' => [], 'searches' => [], 'sources' => [] ], JSON_UNESCAPED_UNICODE );
$invest_ans = wp_json_encode( [ 'summary' => 'Επιβεβαιώνεται.', 'findings' => [ [ 'claim' => 'Αλλαγές', 'source_id' => 'web1', 'status' => 'verified', 'blocking' => false, 'note' => 'ok' ] ] ], JSON_UNESCAPED_UNICODE );
$write_ans = wp_json_encode( [ 'decision' => 'write', 'reason' => 'Αρκετά στοιχεία.', 'instructions' => 'Γράψε.' ], JSON_UNESCAPED_UNICODE );
$review_done = wp_json_encode( [ 'decision' => 'done', 'reason' => 'Έτοιμο.', 'instructions' => '', 'question' => '' ], JSON_UNESCAPED_UNICODE );
$good_qa = wp_json_encode( [ 'score' => 92, 'feedback' => 'Έτοιμο.', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'legal_issues' => [], 'seo' => [ 'seo_score' => 90, 'focus_keyphrase' => 'κυκλοφορία', 'summary' => 'Καλό.', 'suggestions' => [], 'suggested_tags' => [], 'suggested_meta_description' => '' ] ], JSON_UNESCAPED_UNICODE );
$topic_ans = wp_json_encode( [ 'topics' => [ $topic ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

$GLOBALS['E2E_REQUESTS'] = [];
$GLOBALS['E2E_QUEUE'] = [];
$queue_openai = static function ( array $answers ): void {
    $GLOBALS['E2E_QUEUE'] = $answers;
    $GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $req ) {
        $GLOBALS['E2E_REQUESTS'][] = [ 'url' => (string) ( $req[0] ?? '' ), 'args' => (array) ( $req[1] ?? [] ) ];
        $next = array_shift( $GLOBALS['E2E_QUEUE'] );
        if ( $next instanceof WP_Error ) { return $next; }
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => (string) $next ] ] ] ] ) ];
    };
};
$reset_world = static function ( array $extra = [] ) use ( $providers, $H, $A, $B ): void {
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_configured_providers' => $providers,
        'presshub_ai_research_writer_provider' => 'openai-main',
        'presshub_ai_research_writer_model' => 'gpt-4o',
        'presshub_ai_research_search_provider' => 'openai-main',
        'presshub_ai_research_search_model' => 'gpt-4o',
        'presshub_ai_dossier_enabled' => 1,
        'presshub_ai_memory_enabled' => 1,
        'presshub_ai_memory_bridge_enabled' => 1,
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
        'presshub_ai_research_articles_enabled' => 1,
        'presshub_ai_research_articles_status' => 'pending',
        'presshub_ai_research_articles_stagger_min' => 90,
        'presshub_ai_research_articles_count' => 1,
        'presshub_ai_research_articles_dedup_days' => 14,
        'presshub_ai_research_articles_min_words' => 450,
        'presshub_ai_research_articles_max_words' => 900,
        'presshub_ai_research_max_queries_per_topic' => 3,
        'presshub_ai_research_max_sources_per_topic' => 6,
        'presshub_ai_research_deepseek_fetch_top' => 3,
        'presshub_ai_research_memory_wait_min' => 10,
        'presshub_ai_seo_auto_enabled' => 0,
        'presshub_ai_seo_review_enabled' => 0,
        'presshub_ai_image_feature_enabled' => 0,
        'presshub_ai_qa_enabled' => 1,
        'presshub_ai_qa_editor_email' => 'qa-editor@example.test',
        'admin_email' => 'site-admin@example.test',
    ], $extra );
    foreach ( array_keys( $GLOBALS['OPTIONS_STORE'] ) as $k ) {
        if ( 0 === strpos( $k, 'presshub_ai_research_articles_run_' ) ) { unset( $GLOBALS['OPTIONS_STORE'][ $k ] ); }
    }
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['GET_POSTS_RESULT'] = [];
    $GLOBALS['POST_STATUSES'] = [];
    $GLOBALS['SCHEDULED_EVENTS'] = [];
    $GLOBALS['SENT_EMAILS'] = [];
    $GLOBALS['E2E_REQUESTS'] = [];
    $GLOBALS['E2E_QUEUE'] = [];
    $GLOBALS['E2E_PACK_CALLS'] = 0;
    $GLOBALS['WP_INSERTED_POSTS'] = [];
    $GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
    $GLOBALS['CURRENT_USER_ID'] = 9;
    $GLOBALS['CURRENT_USER_ROLES'] = [ 'editor' ];
    $GLOBALS['NONCE_VALID'] = true;
    $A::set_now( null );
    $B::set_now( strtotime( '2026-12-20 16:00:00 UTC' ) );
    $d = PressHub_AI_Daily_Dossier::empty_dossier( '2026-12-20' );
    $d['updated_at'] = '2026-12-20T06:00:00Z';
    $d['stories'] = [
        'roads' => [
            'key' => 'roads', 'title' => 'Αλλαγές στους δρόμους', 'summary' => 'Νέες ρυθμίσεις.', 'whats_new' => '', 'importance' => 4,
            'category' => 'Τοπικά', 'status' => 'new', 'facts' => [ 'Η αλλαγή ισχύει από τη Δευτέρα.' ], 'quotes' => [], 'sources' => [], 'updated_at' => '2026-12-20T06:00:00Z',
        ],
    ];
    PressHub_AI_Daily_Dossier::save( '2026-12-20', $d );
    foreach ( [ 'presshub_ai_memory_bridge_queue' => 'presshub_ai_memory_bridge_queue', 'presshub_ai_memory_bridge_research_retained' => 'presshub_ai_memory_bridge_research_retained', 'presshub_ai_memory_bridge_status' => 'presshub_ai_memory_bridge_status', 'presshub_ai_memory_bridge_retained' => 'presshub_ai_memory_bridge_retained' ] as $opt => $_ ) {
        delete_option( $opt );
    }
    $GLOBALS['OPTIONS_STORE']['presshub_ai_memory_bridge_queue'] = [];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_memory_bridge_status'] = [];
};
$GLOBALS['WP_INSERT_POST_COUNTER'] = 100;
$raw_token_from_emails = static function (): string {
    foreach ( array_reverse( $GLOBALS['SENT_EMAILS'] ) as $mail ) {
        if ( preg_match( '/presshub_approval=([A-Za-z0-9_\-%]+)/', (string) $mail['message'], $m ) ) {
            return rawurldecode( $m[1] );
        }
    }
    return '';
};

// ---------------------------------------------------------------------
// 1. Team path: chosen -> team -> prepared -> approved -> published at slot -> memory.
// ---------------------------------------------------------------------
$reset_world();
$t0 = 1800000000;
$A::set_now( $t0 );
$queue_openai( [ $topic_ans, $plan_ans, $research_ans, $invest_ans, $write_ans, $article_json, $review_done, $good_qa ] );
$result = $RA::run_now( $date );
$state = $RA::get_run_state( $date );
$post_id = (int) ( $state['topics'][0]['post_id'] ?? 0 );
$social_tag = get_post_meta( $post_id, '_presshub_social_story', true );
e2e_check( 'team path: topic chosen, drafted by the team, prepared and waiting for approval on one working post', is_array( $result ) && 1 === count( $GLOBALS['WP_INSERTED_POSTS'] ) && 1 === (int) ( $state['topics'][0]['attempts'] ?? 0 ) && 'done' === ( $state['topics'][0]['status'] ?? '' ) && 'team' === ( $state['topics'][0]['path'] ?? '' ) && $post_id > 0 && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'awaiting_approval' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'awaiting_approval' === ( $A::get_state( $post_id )['approval_state'] ?? '' ) && 1 === count( $A::get_tokens( $post_id ) ) && 1 === count( $GLOBALS['SENT_EMAILS'] ) && 'approver@example.test' === ( $GLOBALS['SENT_EMAILS'][0]['to'] ?? '' ) && false !== strpos( (string) get_post( $post_id )->post_content, '<h2>Πηγές</h2>' ) && 8 === count( $GLOBALS['E2E_REQUESTS'] ) && 1 === $GLOBALS['E2E_PACK_CALLS'] && is_array( $social_tag ) && 'research-roads' === ( $social_tag['story_key'] ?? '' ) );
$raw = $raw_token_from_emails();
$GLOBALS['SENT_EMAILS'] = [];
$approve = $A::approve( $post_id, $raw, 9 );
$st = $A::get_state( $post_id );
$slot = (int) ( $st['scheduled_slot'] ?? 0 );
$gmt_slot = strtotime( (string) ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_date_gmt'] ?? '' ) . ' UTC' );
e2e_check( 'team path: approval at spacing 90 reserves a future slot and schedules the same post', ! is_wp_error( $approve ) && 'future' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'scheduled' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'approved' === ( $st['approval_state'] ?? '' ) && $slot > $t0 && $slot === $gmt_slot && $slot >= $t0 + 90 * 60 );
// At the slot WordPress publishes it.
$B::set_now( $slot );
$A::set_now( $slot );
$GLOBALS['POST_STATUSES'][ $post_id ] = 'future';
wp_update_post( [ 'ID' => $post_id, 'post_status' => 'publish' ] );
$retain_job = null;
$claimed = $B::claim_next();
for ( $i = 0; $i < 5 && null !== $claimed; $i++ ) {
    if ( 'retain' === ( $claimed['kind'] ?? '' ) && 0 === strpos( (string) ( $claimed['id'] ?? '' ), 'retain:research:' ) ) { $retain_job = $claimed; break; }
    $claimed = $B::claim_next();
}
$retained_ok = false;
if ( is_array( $retain_job ) ) {
    $retained_ok = $B::complete( (string) $retain_job['id'], [], (int) $retain_job['attempt'] );
}
e2e_check( 'team path: at its slot the post is published, both markers update, and the research retain job queues and completes', 'publish' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'published' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'published' === ( $A::get_state( $post_id )['approval_state'] ?? '' ) && is_array( $retain_job ) && 'research:2026-12-20:roads' === ( $retain_job['documents'][0]['document_id'] ?? '' ) && $retained_ok && ! empty( get_option( 'presshub_ai_memory_bridge_research_retained', [] )[ $post_id ] ) );
$B::set_now( strtotime( '2026-12-20 16:00:00 UTC' ) );

// ---------------------------------------------------------------------
// 2. Fallback path: team fails visibly -> single writer -> prepared -> approved -> published.
// ---------------------------------------------------------------------
$reset_world();
$A::set_now( $t0 );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_stagger_min'] = 0;
$queue_openai( [ $topic_ans, 'bad one', 'bad two', $article_json, $good_qa ] );
$result = $RA::run_now( $date );
$state = $RA::get_run_state( $date );
$fb_post = (int) ( $state['topics'][0]['post_id'] ?? 0 );
$history = $H::history( $fb_post );
$has_fallback = count( array_filter( $history, static function ( $r ) { return 'system_fallback' === ( $r['kind'] ?? '' ); } ) ) >= 1;
e2e_check( 'fallback path: a failed team falls back visibly on the same post and enters the approval loop', is_array( $result ) && 1 === count( $GLOBALS['WP_INSERTED_POSTS'] ) && 'done' === ( $state['topics'][0]['status'] ?? '' ) && 'fallback' === ( $state['topics'][0]['path'] ?? '' ) && 1 === (int) get_post_meta( $fb_post, '_presshub_research_article_fallback', true ) && $has_fallback && 'pending' === ( $GLOBALS['POSTS_STORE'][ $fb_post ]['post_status'] ?? '' ) && 'awaiting_approval' === get_post_meta( $fb_post, '_presshub_journalist_team_state', true ) && 1 === count( $GLOBALS['SENT_EMAILS'] ) && 1 === count( $A::get_tokens( $fb_post ) ) );
$raw = $raw_token_from_emails();
$fb_approve = $A::approve( $fb_post, $raw, 9 );
e2e_check( 'fallback path: approving the fallback article publishes it at spacing 0, one post only', ! is_wp_error( $fb_approve ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $fb_post ]['post_status'] ?? '' ) && 'published' === get_post_meta( $fb_post, '_presshub_journalist_team_state', true ) && 1 === count( $GLOBALS['POSTS_STORE'] ) && 1 === count( $GLOBALS['WP_INSERTED_POSTS'] ) );

// ---------------------------------------------------------------------
// 3. Switch off: #411 behaves exactly as before.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0, 'presshub_ai_research_articles_enabled' => 0, 'presshub_ai_research_articles_status' => 'publish', 'presshub_ai_research_articles_stagger_min' => 0 ] );
$queue_openai( [ $topic_ans, $article_json, $good_qa ] );
$result = $RA::run_now( $date );
$state = $RA::get_run_state( $date );
$off_post = (int) ( $state['topics'][0]['post_id'] ?? 0 );
$off_history = $H::history( $off_post );
$team_rows = count( array_filter( $off_history, static function ( $r ) { return in_array( (string) ( $r['role'] ?? '' ), [ 'journalist_editor', 'journalist_researcher', 'journalist_investigator', 'journalist_writer' ], true ) && 'single' !== (string) ( $r['role'] ?? '' ); } ) );
e2e_check( 'switch off: chosen once, single writer once, Πηγές/QA gate, target Publish publishes immediately with no approval loop', is_array( $result ) && 1 === count( $GLOBALS['WP_INSERTED_POSTS'] ) && 'done' === ( $state['topics'][0]['status'] ?? '' ) && 'single' === ( $state['topics'][0]['path'] ?? '' ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $off_post ]['post_status'] ?? '' ) && 'published' === get_post_meta( $off_post, '_presshub_journalist_team_state', true ) && false !== strpos( (string) get_post( $off_post )->post_content, '<h2>Πηγές</h2>' ) && empty( $GLOBALS['SENT_EMAILS'] ) && 0 === count( $A::get_tokens( $off_post ) ) && 3 === count( $GLOBALS['E2E_REQUESTS'] ) && 0 === $team_rows );
// The published team-off article still reaches long-term memory through the same path.
$off_doc = $B::research_document( $off_post );
e2e_check( 'switch off: published #411 article is retained like any other published research article', is_array( $off_doc ) && 'research' === ( $off_doc['metadata']['source'] ?? '' ) && false !== strpos( $off_doc['content'], 'https://news.example/a' ) );

if ( $failures > 0 ) {
    echo "ResearchEndToEndTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ResearchEndToEndTest: ALL {$checks} CHECKS PASSED\nOK\n";
