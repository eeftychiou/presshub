<?php
/**
 * #536 slice 2: departure review and note to approvers.
 *
 * Acceptance tests written before the implementation (red first).
 *  1. Setting "Article characters reviewed against the principles" (2,000-30,000,
 *     default 12,000) is registered in Daily Briefing → Research articles.
 *  2. A bounded principles review call runs on the Orchestrator model/action
 *     with principles, topic, draft (body clipped with a recorded cut), hard
 *     checks and warnings; it parses at most 6 departures, strips HTML/newlines,
 *     bounds labels/notes, drops malformed entries with warnings, logs and
 *     audits without note text, and counts cost/turns.
 *  3. Review runs after hard checks and before the QA/approval hand-off; notes
 *     are stored in `_presshub_research_principle_notes` and the version history,
 *     and approvers see them in the approval email, approval box and Hub.
 *  4. A failed/malformed review never stops the article and leaves a visible
 *     "Principles review did not complete: …" warning for approvers.
 *  5. A corrected version / comment revision runs a fresh review and replaces
 *     the current notes; each version keeps its own notes.
 *  6. The review respects the hard cost and turn caps (no call when reached).
 */

if ( ! function_exists( 'wp_safe_redirect' ) ) {
    function wp_safe_redirect( $location, $status = 302 ) {
        throw new RuntimeException( 'wp_safe_redirect: ' . (string) $location );
    }
}
if ( ! function_exists( 'wp_set_post_tags' ) ) {
    function wp_set_post_tags( $post_id, $tags = '', $append = false ) { return []; }
}
if ( ! function_exists( 'delete_post_meta' ) ) {
    function delete_post_meta( $post_id, $key, $value = '' ) {
        unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] );
        return true;
    }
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
if ( ! function_exists( 'add_meta_box' ) ) { function add_meta_box( $id, $title, $callback, $screen = null, $context = 'advanced', $priority = 'default' ) { return true; } }
if ( ! function_exists( 'set_url_scheme' ) ) {
    function set_url_scheme( $url, $scheme = null ) {
        if ( 'https' === $scheme ) { return preg_replace( '#^http://#i', 'https://', (string) $url ); }
        return (string) $url;
    }
}
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );

$log_file = sys_get_temp_dir() . '/presshub-rpr-test-' . uniqid() . '.log';
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
PressHub_AI_Logger::set_log_file_path( $log_file );
add_filter( 'presshub_ai_cost_prices', static function ( $prices ) {
    $prices['text']['gpt-4o'] = [ 'in' => 2.50, 'out' => 10.00, 'cache' => 1.25 ];
    return $prices;
} );
PressHub_AI_Cost_Estimator::reset();
require_once __DIR__ . '/settings-sections-helper.php';

$failures = 0;
$checks   = 0;
function rpr_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$S  = 'PressHub_AI_Settings_Storage';
$O  = 'PressHub_AI_Research_Orchestrator';
$P  = 'PressHub_AI_Research_Principles';
$RA = 'PressHub_AI_Research_Articles';
$A  = 'PressHub_AI_Journalist_Approval';
$H  = 'PressHub_AI_Journalist_History';
$L  = 'PressHub_AI_Prompt_Loader';

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 9;
$GLOBALS['CURRENT_USER_ROLES'] = [ 'editor' ];
$GLOBALS['MOCK_USERS'] = [
    9  => (object) [ 'ID' => 9, 'user_email' => 'approver@example.test', 'display_name' => 'Approval Editor', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'publish_posts' => true ] ],
    10 => (object) [ 'ID' => 10, 'user_email' => 'other@example.test', 'display_name' => 'Other Editor', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'publish_posts' => true ] ],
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
$O::create_table();
$RA::register_hooks();
$A::register_hooks();
$H::register_hooks();

$review_supported = class_exists( $P ) && method_exists( $P, 'review_draft' ) && method_exists( $P, 'for_approvers' );

// ---------------------------------------------------------------------
// 1. Setting, render and review prompt asset.
// ---------------------------------------------------------------------
$entry = PressHub_Settings_Registry::all()['presshub_ai_research_principles_review_chars'] ?? null;
rpr_check( 'review_chars setting registered active/rendered in research group, integer characters default 12000', is_array( $entry ) && 'active' === ( $entry['status'] ?? '' ) && ! empty( $entry['rendered'] ) && 'research' === ( $entry['group'] ?? '' ) && 'integer' === ( $entry['type'] ?? '' ) && 12000 === ( $entry['default'] ?? null ) && 'characters' === ( $entry['unit'] ?? '' ) && 'Article characters reviewed against the principles' === ( $entry['label'] ?? '' ) && '' !== trim( (string) ( $entry['help'] ?? '' ) ) );
rpr_check( 'review_chars setting belongs to Daily Briefing', 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_principles_review_chars' ) );
$daily = presshub_test_render_section( 'daily-briefing' );
rpr_check( 'Daily Briefing renders the review_chars field', false !== strpos( $daily, 'name="presshub_ai_research_principles_review_chars"' ) );
$has_san = method_exists( $S, 'sanitize_research_principles_review_chars' );
$has_get = method_exists( $S, 'get_research_principles_review_chars' );
rpr_check( 'review_chars sanitizer exists', $has_san );
rpr_check( 'review_chars getter exists', $has_get );
if ( $has_san ) {
    rpr_check( 'review_chars clamps 2000-30000 and defaults 12000', 2000 === $S::sanitize_research_principles_review_chars( 10 ) && 30000 === $S::sanitize_research_principles_review_chars( 999999 ) && 12000 === $S::sanitize_research_principles_review_chars( 'abc' ) && 12000 === $S::sanitize_research_principles_review_chars( '' ) );
} else {
    rpr_check( 'review_chars clamps 2000-30000 and defaults 12000', false );
}
if ( $has_get ) {
    $GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles_review_chars'] = 9000;
    rpr_check( 'review_chars getter reads the stored value', 9000 === $S::get_research_principles_review_chars() );
    unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles_review_chars'] );
    rpr_check( 'review_chars getter falls back to 12000', 12000 === $S::get_research_principles_review_chars() );
} else {
    rpr_check( 'review_chars getter reads the stored value', false );
    rpr_check( 'review_chars getter falls back to 12000', false );
}
$review_asset = dirname( __DIR__ ) . '/assets/prompts/research/principles_review.txt';
$review_prompt = is_readable( $review_asset ) ? (string) file_get_contents( $review_asset ) : '';
rpr_check( 'principles review prompt asset exists', is_readable( $review_asset ) && '' !== trim( $review_prompt ) );
rpr_check( 'review prompt asks for departures JSON and hard-limit safety', false !== stripos( $review_prompt, '"departures"' ) && false !== stripos( $review_prompt, 'hard limit' ) && false !== stripos( $review_prompt, 'could not justify' ) );
rpr_check( 'review class and orchestrator review method exist', class_exists( $P ) && method_exists( $P, 'review_draft' ) && method_exists( $P, 'for_approvers' ) && method_exists( $O, 'review_principles' ) );
rpr_check( 'prompt loader exposes the review prompt', method_exists( $L, 'get_research_principles_review_prompt' ) && trim( (string) $L::get_research_principles_review_prompt() ) === trim( $review_prompt ) );

// ---------------------------------------------------------------------
// Fixtures.
// ---------------------------------------------------------------------
$providers = [
    [ 'id' => 'openai-main', 'type' => 'openai', 'name' => 'OpenAI', 'enabled' => true, 'api_key' => 'sk-test', 'base_url' => 'https://api.openai.com/v1', 'default_model' => 'gpt-4o', 'available_models' => [ 'gpt-4o', 'gpt-4o-mini' ] ],
];
$date  = '2026-12-26';
$topic = [
    'slug' => 'roads', 'topic_key' => 'roads', 'story_key' => 'roads',
    'title' => 'Αλλαγές στους δρόμους της πόλης',
    'angle' => 'Τι αλλάζει από τη Δευτέρα και πώς αντιδρούν οι κάτοικοι',
    'story_summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στους δρόμους της πόλης από τη Δευτέρα και αντιδράσεις κατοίκων.',
    'key_names' => [ 'el' => [ 'Λευκωσία', 'δρόμοι' ], 'en' => [ 'Nicosia', 'roads' ], 'tr' => [ 'Lefkoşa', 'yollar' ] ],
    'key_questions' => [ 'Ποιες αλλαγές ισχύουν;', 'Από πότε;', 'Πώς αντιδρούν;' ],
    'web_queries' => [
        [ 'query' => 'αλλαγές δρόμοι Λευκωσία', 'language' => 'el', 'reason' => '' ],
        [ 'query' => 'Nicosia roads traffic changes', 'language' => 'en', 'reason' => '' ],
        [ 'query' => 'Lefkoşa yollar trafik düzenlemesi', 'language' => 'tr', 'reason' => '' ],
    ],
    'hindsight_queries' => [ 'παλιά κίνηση' ],
    'matched_dossier_keys' => [ 'roads' ], 'matched_entities' => [ 'Δήμος' ],
    'whats_new' => '', 'suggested_category' => 'Τοπικά',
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
    'search' => [ 'provider' => 'gemini_search', 'model' => 'gemini-3.1-flash', 'queries_run' => [ 'q1' ], 'dropped' => [], 'usage' => [] ],
];
$GLOBALS['RPR_PACK'] = $pack;
add_filter( 'presshub_ai_research_articles_evidence_pack', static function ( $pre, $d, $t ) {
    return $GLOBALS['RPR_PACK'];
}, 10, 3 );

$article_body = static function (): string {
    $p = 'Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με στόχο την ασφάλεια πεζών και ποδηλάτων. ';
    $p .= 'Σύμφωνα με την επίσημη ενημέρωση τα έργα θα εκτελεστούν σε φάσεις και οι αρμόδιες υπηρεσίες θα ενημερώνουν καθημερινά το κοινό για τις αλλαγές στη διαδρομή των λεωφορείων. ';
    $p .= 'Τοπικοί φορείς ζητούν διαφάνεια και έγκαιρη πληροφόρηση ενώ οι έμποροι εκφράζουν ανησυχία για την κίνηση πελατών στην περιοχή. ';
    $body = '';
    $headings = [ 'Νέες κυκλοφοριακές ρυθμίσεις', 'Αντιδράσεις κατοίκων' ];
    $links    = [ 'https://news.example/a' => 'Πρώτη πηγή', 'https://news.example/b' => 'Δεύτερη πηγή' ];
    foreach ( $headings as $i => $heading ) {
        $url = array_keys( $links )[ $i ];
        $body .= '<h2>' . $heading . '</h2><p>' . str_repeat( $p, 2 ) . ' Περισσότερα: <a href="' . esc_url( $url ) . '">' . esc_html( $links[ $url ] ) . '</a>.</p>';
    }
    $body .= '<p>Ο εκπρόσωπος δήλωσε: «Η αλλαγή ισχύει από τη Δευτέρα στην κεντρική λεωφόρο.» και παρέπεμψε στις ανακοινώσεις.</p>';
    return '<p>' . str_repeat( $p, 3 ) . '</p>' . $body;
};
$article_json = static function ( string $headline = 'Αλλαγές στους δρόμους της πόλης', string $lead = '' ) use ( $article_body ): string {
    return wp_json_encode( [ 'headline' => $headline, 'summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο με φάσεις έργων και αλλαγές στα λεωφορεία.', 'body' => $lead . $article_body(), 'source_ids' => [ 'web1', 'web2' ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
};
$orch_ready = wp_json_encode( [ 'decision' => 'ready', 'reason' => 'Έτοιμο.', 'issues' => [], 'open_doubts' => [], 'waivers' => [ 'fact_check' => [ 'waived' => true, 'reason' => 'Test fixture' ], 'legal_review' => [ 'waived' => true, 'reason' => 'Test fixture' ] ] ], JSON_UNESCAPED_UNICODE );
$good_qa = wp_json_encode( [ 'score' => 92, 'feedback' => 'Έτοιμο.', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'legal_issues' => [], 'seo' => [ 'seo_score' => 90, 'focus_keyphrase' => 'κυκλοφορία', 'summary' => 'Καλό.', 'suggestions' => [], 'suggested_tags' => [], 'suggested_meta_description' => '' ] ], JSON_UNESCAPED_UNICODE );
$review1 = wp_json_encode( [ 'departures' => [
    [ 'principle' => 'Sources and corroboration', 'note' => 'Only one official filing & figures were available.' ],
    [ 'principle' => 'Length', 'note' => 'A little over the usual target because the filing is long.' ],
] ], JSON_UNESCAPED_UNICODE );
$review2 = wp_json_encode( [ 'departures' => [
    [ 'principle' => 'Structure and headings', 'note' => 'Two sections suited this short update.' ],
] ], JSON_UNESCAPED_UNICODE );
$review3 = wp_json_encode( [ 'departures' => [
    [ 'principle' => 'Languages', 'note' => 'Only Greek and English sources were available.' ],
] ], JSON_UNESCAPED_UNICODE );

$GLOBALS['RPR_REQUESTS'] = [];
$GLOBALS['RPR_QUEUE'] = [];
$queue_openai = static function ( array $answers ): void {
    $GLOBALS['RPR_QUEUE'] = $answers;
    $GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $req ) {
        $GLOBALS['RPR_REQUESTS'][] = [ 'url' => (string) ( $req[0] ?? '' ), 'args' => (array) ( $req[1] ?? '' ) ];
        $next = array_shift( $GLOBALS['RPR_QUEUE'] );
        if ( $next instanceof WP_Error ) { return $next; }
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => (string) $next ] ] ], 'usage' => [ 'prompt_tokens' => 200, 'completion_tokens' => 80, 'total_tokens' => 280 ] ] ) ];
    };
};
$reset_world = static function ( array $extra = [] ) use ( $providers, $H, $A, $O ): void {
    global $log_file;
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_configured_providers' => $providers,
        'presshub_ai_research_articles_enabled' => 1,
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
        'presshub_ai_seo_auto_enabled' => 0,
        'presshub_ai_seo_review_enabled' => 0,
        'presshub_ai_image_feature_enabled' => 0,
        'presshub_ai_qa_enabled' => 1,
        'presshub_ai_qa_editor_email' => 'qa-editor@example.test',
        'admin_email' => 'site-admin@example.test',
        'presshub_ai_research_articles_min_words' => 450,
        'presshub_ai_research_articles_max_words' => 900,
        'presshub_ai_research_principles' => 'PRINCIPLE_MARKER: weigh sources, languages and structure; hard limits still win.',
    ], presshub_test_mail_options(), $extra );
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['GET_POSTS_RESULT'] = [];
    $GLOBALS['SCHEDULED_EVENTS'] = [];
    $GLOBALS['SENT_EMAILS'] = [];
    $GLOBALS['RPR_REQUESTS'] = [];
    $GLOBALS['RPR_QUEUE'] = [];
    $GLOBALS['WP_INSERTED_POSTS'] = [];
    $GLOBALS['WP_INSERT_POST_COUNTER'] = 100;
    $GLOBALS['CAPTURE_FILTER'] = null;
    $GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
    $GLOBALS['CURRENT_USER_ID'] = 9;
    $GLOBALS['CURRENT_USER_ROLES'] = [ 'editor' ];
    $GLOBALS['NONCE_VALID'] = true;
    global $wpdb;
    $wpdb->tables = [];
    $wpdb->auto_increments = [];
    PressHub_AI_Generation_Recorder::create_table();
    PressHub_AI_Prompt_Versions::create_tables();
    PressHub_AI_Token_Logger::create_table();
    PressHub_AI_QA_Review_Store::create_table();
    PressHub_AI_Audit_Logger::create_table();
    $H::create_table();
    $A::create_table();
    $O::create_table();
    $A::set_now( null );
    PressHub_AI_Knowledge_Cuts::clear_pending();
    PressHub_AI_Knowledge_Cuts::clear_last_material();
    delete_option( $O::DAY_COST_OPTION );
    delete_option( $O::NOTICES_OPTION );
    update_option( $O::DB_VERSION_OPTION, $O::DB_VERSION );
    if ( ! empty( $log_file ) ) { @file_put_contents( $log_file, '' ); }
};
$audit_rows = static function (): array {
    global $wpdb;
    foreach ( (array) ( $wpdb->tables ?? [] ) as $name => $rows ) {
        if ( false !== strpos( (string) $name, 'audit' ) ) { return array_values( (array) $rows ); }
    }
    return [];
};
$review_audits = static function () use ( $audit_rows ): array {
    return array_values( array_filter( $audit_rows(), static function ( $r ) {
        return 'research_principles_reviewed' === ( $r['event_type'] ?? '' );
    } ) );
};
$log_text = static function () use ( $log_file ): string {
    return file_exists( $log_file ) ? (string) file_get_contents( $log_file ) : '';
};
$decode_request_view = static function ( array $request ): ?array {
    $body = json_decode( (string) ( $request['args']['body'] ?? '' ), true );
    if ( ! is_array( $body ) ) { return null; }
    foreach ( (array) ( $body['messages'] ?? [] ) as $msg ) {
        $content = (string) ( $msg['content'] ?? '' );
        $decoded = json_decode( $content, true );
        if ( is_array( $decoded ) && 'principles_review' === ( $decoded['task'] ?? '' ) ) {
            return $decoded;
        }
    }
    return null;
};
$review_requests = static function () use ( $decode_request_view ): array {
    $out = [];
    foreach ( (array) $GLOBALS['RPR_REQUESTS'] as $req ) {
        $view = $decode_request_view( $req );
        if ( null !== $view ) { $out[] = [ 'request' => $req, 'view' => $view ]; }
    }
    return $out;
};
$seed_state = static function ( string $date, array $topic_over = [] ) use ( $RA, $topic ): void {
    $t = array_merge( $topic, [ 'status' => 'pending', 'post_id' => 0, 'error' => '', 'attempts' => 0, 'next_at' => 0, 'path' => '', 'fallback' => false, 'generation_record_ids' => [] ], $topic_over );
    $RA::save_run_state( $date, [ 'date' => $date, 'status' => 'running', 'step' => 'draft', 'topics' => [ $t ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
};
$raw_token_from_emails = static function (): string {
    foreach ( array_reverse( $GLOBALS['SENT_EMAILS'] ) as $mail ) {
        if ( preg_match( '/presshub_approval=([A-Za-z0-9_\-%]+)/', (string) $mail['message'], $m ) ) {
            return rawurldecode( $m[1] );
        }
    }
    return '';
};

// ---------------------------------------------------------------------
// 2. Direct review call: schema, clipping/cut, logging, audit, cost/turn.
// ---------------------------------------------------------------------
if ( $review_supported ) {
    $reset_world( [ 'presshub_ai_research_principles_review_chars' => 2000 ] );
    $long_body = str_repeat( 'α', 2500 ) . 'TAIL_MARKER';
    $draft = [
        'headline' => 'HEADLINE_MARKER',
        'summary'  => 'SUMMARY_MARKER',
        'body'     => $long_body,
    ];
    $hard_checks = [
        [ 'name' => 'links', 'passed' => true, 'reason' => '' ],
        [ 'name' => 'quotes', 'passed' => true, 'reason' => '' ],
    ];
    $warnings = [ 'Missing citation for el' ];
    $topic_direct = [ 'title' => 'TOPIC_TITLE_MARKER', 'angle' => 'TOPIC_ANGLE_MARKER' ];
    $mixed = [
        [ 'principle' => "  <b>Sources</b>\nand corroboration  ", 'note' => "  <i>Only</i> one filing.\nSecond line.  " ],
        [ 'principle' => 'Missing note' ],
        [ 'principle' => str_repeat( 'P', 100 ), 'note' => str_repeat( 'N', 350 ) ],
        [ 'note' => 'Missing principle' ],
        'not an object',
        [ 'principle' => 'Principle 3', 'note' => 'Note 3' ],
        [ 'principle' => 'Principle 4', 'note' => 'Note 4' ],
        [ 'principle' => 'Principle 5', 'note' => 'Note 5' ],
        [ 'principle' => 'Principle 6', 'note' => 'Note 6' ],
        [ 'principle' => 'Principle 7', 'note' => 'Note 7' ],
        [ 'principle' => 'Principle 8', 'note' => 'Note 8' ],
        [ 'principle' => '', 'note' => 'Empty principle' ],
        [ 'principle' => 'Empty note', 'note' => "  \n  " ],
    ];
    $queue_openai( [ wp_json_encode( [ 'departures' => $mixed ], JSON_UNESCAPED_UNICODE ) ] );
    $draft_hash = md5( $long_body );
    $result = $P::review_draft( 77, $date, 1, $draft, $topic_direct, $hard_checks, $warnings, $draft_hash );
    $rr = $review_requests();
    rpr_check( 'review makes one model call on the orchestrator model/action', 1 === count( $rr ) && count( $GLOBALS['RPR_REQUESTS'] ) === 1 && false !== strpos( (string) ( $rr[0]['request']['args']['body'] ?? '' ), '"model":"gpt-4o"' ) );
    $view = $rr[0]['view'] ?? [];
    rpr_check( 'review view carries task, principles, topic, draft, checks and warnings', is_array( $view ) && 'principles_review' === ( $view['task'] ?? '' ) && false !== strpos( (string) ( $view['principles'] ?? '' ), 'PRINCIPLE_MARKER' ) && 'TOPIC_TITLE_MARKER' === ( $view['topic']['title'] ?? '' ) && 'TOPIC_ANGLE_MARKER' === ( $view['topic']['angle'] ?? '' ) && 'HEADLINE_MARKER' === ( $view['draft']['headline'] ?? '' ) && 'SUMMARY_MARKER' === ( $view['draft']['summary'] ?? '' ) && 'Missing citation for el' === ( $view['warnings'][0] ?? '' ) && 'links' === ( $view['checks'][0]['name'] ?? '' ) );
    $sent_body = (string) ( $view['draft']['body'] ?? '' );
    rpr_check( 'review body is clipped to review_chars with ellipsis and no tail', str_repeat( 'α', 2000 ) . '…' === $sent_body && false === strpos( $sent_body, 'TAIL_MARKER' ) );
    rpr_check( 'review returns ok with at most 6 sanitized departures', 'ok' === ( $result['status'] ?? '' ) && 6 === count( $result['departures'] ?? [] ) );
    $dep = $result['departures'][0] ?? [];
    rpr_check( 'departure strips tags/newlines, trims and collapses whitespace', 'Sources and corroboration' === ( $dep['principle'] ?? '' ) && 'Only one filing. Second line.' === ( $dep['note'] ?? '' ) );
    $dep2 = $result['departures'][1] ?? [];
    rpr_check( 'departure principle max 80 and note max 300', 80 === mb_strlen( (string) ( $dep2['principle'] ?? '' ) ) && 300 === mb_strlen( (string) ( $dep2['note'] ?? '' ) ) && str_repeat( 'P', 80 ) === ( $dep2['principle'] ?? '' ) && str_repeat( 'N', 300 ) === ( $dep2['note'] ?? '' ) );
    $meta_notes = get_post_meta( 77, '_presshub_research_principle_notes', true );
    rpr_check( 'notes stored in post meta as {principle,note,round,at}', is_array( $meta_notes ) && 6 === count( $meta_notes ) && 'Sources and corroboration' === ( $meta_notes[0]['principle'] ?? '' ) && 1 === ( $meta_notes[0]['round'] ?? 0 ) && is_int( $meta_notes[0]['at'] ?? null ) && ( $meta_notes[0]['at'] ?? 0 ) > 0 );
    $meta_review = get_post_meta( 77, '_presshub_research_principle_review', true );
    rpr_check( 'review meta records status, count, round, hash and record id', is_array( $meta_review ) && 'ok' === ( $meta_review['status'] ?? '' ) && 6 === ( $meta_review['departure_count'] ?? -1 ) && 1 === ( $meta_review['round'] ?? 0 ) && $draft_hash === ( $meta_review['reviewed_hash'] ?? '' ) && (int) ( $meta_review['record_id'] ?? 0 ) > 0 );
    $rec = PressHub_AI_Generation_Recorder::get( (int) ( $meta_review['record_id'] ?? 0 ) );
    $cfg = is_array( $rec['config'] ?? null ) ? $rec['config'] : [];
    rpr_check( 'review generation record uses orchestrator action, principles_review role and stored material cut', 'research_orchestrator' === ( $cfg['action'] ?? '' ) && 'principles_review' === ( $cfg['role'] ?? '' ) && ! empty( $cfg['material_left_out'] ) && 'reviewed draft' === ( $cfg['material_left_out'][0]['item'] ?? '' ) && 'clipped' === ( $cfg['material_left_out'][0]['reason'] ?? '' ) && 2000 === (int) ( $cfg['material_left_out'][0]['limit'] ?? 0 ) && mb_strlen( $long_body ) === (int) ( $cfg['material_left_out'][0]['needed'] ?? 0 ) && 2000 === (int) ( $cfg['material_left_out'][0]['kept'] ?? 0 ) );
    $usage = $O::usage( 77, $date, 1 );
    rpr_check( 'review records its cost in article/day usage without spending a loop turn', 0 === (int) ( $usage['article_turns'] ?? 0 ) && 0 === (int) ( $usage['round_turns'] ?? 0 ) && (float) ( $usage['cost_article_usd'] ?? 0 ) > 0.0 && (float) ( $usage['cost_day_usd'] ?? 0 ) > 0.0 );
    $log = $log_text();
    rpr_check( 'log has one review line with departures and labels, plus malformed/extra warnings naming fields', false !== strpos( $log, 'Research principles review: 6 departures (post 77, round 1): Sources and corroboration, ' . str_repeat( 'P', 80 ) ) && false !== stripos( $log, 'field: note' ) && false !== stripos( $log, 'field: principle' ) && false !== stripos( $log, 'field: departure' ) && false !== stripos( $log, 'field: departures' ) );
    $audits = $review_audits();
    $ad = 1 === count( $audits ) ? json_decode( (string) ( $audits[0]['details'] ?? '' ), true ) : [];
    rpr_check( 'audit has research_principles_reviewed with ids/count/labels and no note text', 1 === count( $audits ) && is_array( $ad ) && 77 === (int) ( $ad['post_id'] ?? 0 ) && 1 === (int) ( $ad['round'] ?? 0 ) && $draft_hash === ( $ad['version_hash'] ?? '' ) && 6 === (int) ( $ad['departure_count'] ?? -1 ) && 6 === count( (array) ( $ad['principles'] ?? [] ) ) && false === strpos( (string) ( $audits[0]['details'] ?? '' ), 'Only' ) );

    // Replacement, singular and zero wording.
    $queue_openai( [ wp_json_encode( [ 'departures' => [ [ 'principle' => 'One', 'note' => 'Single.' ] ] ] ) ] );
    $r2 = $P::review_draft( 77, $date, 2, $draft, $topic_direct, $hard_checks, [], $draft_hash );
    rpr_check( 'new review replaces earlier notes and logs singular departure', 'ok' === ( $r2['status'] ?? '' ) && 1 === count( get_post_meta( 77, '_presshub_research_principle_notes', true ) ) && 2 === (int) ( get_post_meta( 77, '_presshub_research_principle_review', true )['round'] ?? 0 ) && false !== strpos( $log_text(), 'Research principles review: 1 departure (post 77, round 2): One' ) );
    $queue_openai( [ wp_json_encode( [ 'departures' => [] ] ) ] );
    $r3 = $P::review_draft( 77, $date, 3, $draft, $topic_direct, $hard_checks, [], $draft_hash );
    rpr_check( 'empty departures list stores no notes and logs 0 departures', 'ok' === ( $r3['status'] ?? '' ) && [] === get_post_meta( 77, '_presshub_research_principle_notes', true ) && false !== strpos( $log_text(), 'Research principles review: 0 departures (post 77, round 3)' ) );

    // Provider failure: does not stop, visible error, warning log, zero audit count.
    $reset_world();
    $queue_openai( [ new WP_Error( 'provider_down', 'Upstream timeout' ) ] );
    $fail = $P::review_draft( 79, $date, 1, $draft, $topic_direct, $hard_checks, [], $draft_hash );
    $fail_meta = get_post_meta( 79, '_presshub_research_principle_review', true );
    $fail_audits = $review_audits();
    rpr_check( 'provider failure returns failed with error, empty notes, visible review meta and warning log', 'failed' === ( $fail['status'] ?? '' ) && '' !== (string) ( $fail['error'] ?? '' ) && false !== stripos( (string) ( $fail['error'] ?? '' ), 'timeout' ) && [] === get_post_meta( 79, '_presshub_research_principle_notes', true ) && 'failed' === ( $fail_meta['status'] ?? '' ) && false !== stripos( (string) ( $fail_meta['error'] ?? '' ), 'timeout' ) && false !== stripos( $log_text(), 'Research principles review did not complete' ) );
    $fa = 1 === count( $fail_audits ) ? json_decode( (string) ( $fail_audits[0]['details'] ?? '' ), true ) : [];
    rpr_check( 'failed review is audited with zero count and no labels/note text', 1 === count( $fail_audits ) && 0 === (int) ( $fa['departure_count'] ?? -1 ) && [] === (array) ( $fa['principles'] ?? [] ) );

    // Malformed JSON: failure, not a crash, warning log.
    $reset_world();
    $queue_openai( [ 'not valid json at all' ] );
    $mal = $P::review_draft( 80, $date, 1, $draft, $topic_direct, $hard_checks, [], $draft_hash );
    rpr_check( 'malformed review JSON returns failed and logs a warning', 'failed' === ( $mal['status'] ?? '' ) && false !== stripos( (string) ( $mal['error'] ?? '' ), 'valid json' ) && false !== stripos( $log_text(), 'Research principles review did not complete' ) && [] === get_post_meta( 80, '_presshub_research_principle_notes', true ) );

    // Cost cap reached: no HTTP call, visible warning.
    $reset_world( [ 'presshub_ai_research_max_cost_per_article' => 1.0 ] );
    update_post_meta( 81, $O::USAGE_META, [ 'article_turns' => 0, 'round' => 1, 'round_turns' => 0, 'round_searches' => 0, 'extra_turns' => 0, 'cost_article_usd' => 2.0 ] );
    $queue_openai( [ wp_json_encode( [ 'departures' => [] ] ) ] );
    $cap = $P::review_draft( 81, $date, 1, $draft, $topic_direct, $hard_checks, [], $draft_hash );
    rpr_check( 'review stops before HTTP when the cost cap is reached', 'failed' === ( $cap['status'] ?? '' ) && false !== stripos( (string) ( $cap['error'] ?? '' ), 'cost limit' ) && 0 === count( $GLOBALS['RPR_REQUESTS'] ) && 'failed' === ( get_post_meta( 81, '_presshub_research_principle_review', true )['status'] ?? '' ) );
    // Turn cap reached: no HTTP call, visible warning.
    $reset_world( [ 'presshub_ai_research_orchestrator_max_turns_per_article' => 1 ] );
    update_post_meta( 82, $O::USAGE_META, [ 'article_turns' => 1, 'round' => 1, 'round_turns' => 1, 'round_searches' => 0, 'extra_turns' => 0, 'cost_article_usd' => 0.0 ] );
    $queue_openai( [ wp_json_encode( [ 'departures' => [] ] ) ] );
    $turn = $P::review_draft( 82, $date, 1, $draft, $topic_direct, $hard_checks, [], $draft_hash );
    rpr_check( 'review stops before HTTP when the turn cap is reached', 'failed' === ( $turn['status'] ?? '' ) && false !== stripos( (string) ( $turn['error'] ?? '' ), 'turn limit' ) && 0 === count( $GLOBALS['RPR_REQUESTS'] ) && 'failed' === ( get_post_meta( 82, '_presshub_research_principle_review', true )['status'] ?? '' ) );
} else {
    rpr_check( 'review class exposes review_draft/for_approvers and orchestrator review_principles', false );
    rpr_check( 'review view carries task, principles, topic, draft, checks and warnings', false );
    rpr_check( 'review body is clipped to review_chars with ellipsis and no tail', false );
    rpr_check( 'review returns ok with at most 6 sanitized departures', false );
    rpr_check( 'departure strips tags/newlines, trims and collapses whitespace', false );
    rpr_check( 'departure principle max 80 and note max 300', false );
    rpr_check( 'notes stored in post meta as {principle,note,round,at}', false );
    rpr_check( 'review meta records status, count, round, hash and record id', false );
    rpr_check( 'review generation record uses orchestrator action, principles_review role and stored material cut', false );
    rpr_check( 'review records its cost in article/day usage without spending a loop turn', false );
    rpr_check( 'log has one review line with departures and labels, plus malformed/extra warnings naming fields', false );
    rpr_check( 'audit has research_principles_reviewed with ids/count/labels and no note text', false );
    rpr_check( 'new review replaces earlier notes and logs singular departure', false );
    rpr_check( 'empty departures list stores no notes and logs 0 departures', false );
    rpr_check( 'provider failure returns failed with error, empty notes, visible review meta and warning log', false );
    rpr_check( 'failed review is audited with zero count and no labels/note text', false );
    rpr_check( 'malformed review JSON returns failed and logs a warning', false );
    rpr_check( 'review stops before HTTP when the cost cap is reached', false );
    rpr_check( 'review stops before HTTP when the turn cap is reached', false );
}

// ---------------------------------------------------------------------
// 3. Full initial flow: review runs before QA/approval hand-off and
//    approvers see the notes in email, approval box, package and Hub.
// ---------------------------------------------------------------------
$reset_world();
$seed_state( $date );
$queue_openai( $review_supported ? [ $orch_ready, $article_json(), $review1, $good_qa ] : [ $orch_ready, $article_json(), $good_qa ] );
$step = $RA::step( $date );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
$rr = $review_requests();
rpr_check( 'initial flow completes and hands the Pending article to approval', ! is_wp_error( $step ) && 'done' === ( $step['topics'][0]['status'] ?? '' ) && $post_id > 0 && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'awaiting_approval' === ( $A::get_state( $post_id )['approval_state'] ?? '' ) && 1 === count( $GLOBALS['SENT_EMAILS'] ) );
rpr_check( 'review runs once after the writer draft and before QA hand-off', 1 === count( $rr ) && is_array( $rr[0]['view'] ?? null ) && false !== strpos( (string) ( $rr[0]['view']['principles'] ?? '' ), 'PRINCIPLE_MARKER' ) && 'Αλλαγές στους δρόμους της πόλης' === ( $rr[0]['view']['draft']['headline'] ?? '' ) );
$rpr_notes = get_post_meta( $post_id, '_presshub_research_principle_notes', true );
rpr_check( 'initial version stores the two departure notes on the post', is_array( $rpr_notes ) && 2 === count( $rpr_notes ) && 'Sources and corroboration' === ( $rpr_notes[0]['principle'] ?? '' ) && 1 === ( $rpr_notes[0]['round'] ?? 0 ) && 'Only one official filing & figures were available.' === ( $rpr_notes[0]['note'] ?? '' ) );
$versions = $H::versions( $post_id );
$current_version = end( $versions );
rpr_check( 'current draft history entry carries the principle notes and review status', is_array( $current_version ) && 2 === count( (array) ( $current_version['data']['principle_notes'] ?? [] ) ) && 'ok' === ( $current_version['data']['principle_review']['status'] ?? '' ) );
$email_msg = (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' );
rpr_check( 'approval email shows Notes on editorial principles with both departures before the links', false !== strpos( $email_msg, 'Notes on editorial principles' ) && false !== strpos( $email_msg, 'Sources and corroboration' ) && false !== strpos( $email_msg, 'Only one official filing &amp; figures were available.' ) && false !== strpos( $email_msg, 'Length' ) && strpos( $email_msg, 'Notes on editorial principles' ) < strpos( $email_msg, 'Approve and publish' ) );
$package = $A::approval_package( $post_id );
rpr_check( 'approval package carries the principle review for approvers', is_array( $package['principles'] ?? null ) && 2 === count( (array) ( $package['principles']['departures'] ?? [] ) ) );
$raw_token = $raw_token_from_emails();
$box = $A::render_box( get_post( $post_id ), $raw_token );
rpr_check( 'approval box shows the notes escaped', false !== strpos( $box, 'Notes on editorial principles' ) && false !== strpos( $box, 'Sources and corroboration' ) && false !== strpos( $box, 'Only one official filing &amp; figures were available.' ) );
$hub = $A::render_hub_section( $date );
rpr_check( 'Daily Briefing Hub research row shows the notes', false !== strpos( $hub, 'Sources and corroboration' ) && false !== strpos( $hub, 'Only one official filing &amp; figures were available.' ) );
$audits = $review_audits();
$ad = 1 === count( $audits ) ? json_decode( (string) ( $audits[0]['details'] ?? '' ), true ) : [];
rpr_check( 'initial flow audits research_principles_reviewed and logs the departure line without note text', 1 === count( $audits ) && is_array( $ad ) && $post_id === (int) ( $ad['post_id'] ?? 0 ) && 2 === (int) ( $ad['departure_count'] ?? -1 ) && [ 'Sources and corroboration', 'Length' ] === (array) ( $ad['principles'] ?? [] ) && false !== strpos( $log_text(), 'Research principles review: 2 departures (post ' . $post_id . ', round 1): Sources and corroboration, Length' ) && false === strpos( (string) ( $audits[0]['details'] ?? '' ), 'Only one official filing' ) );

// ---------------------------------------------------------------------
// 4. Failed review: article continues, warning visible to approvers.
// ---------------------------------------------------------------------
$reset_world();
$seed_state( $date );
$queue_openai( $review_supported ? [ $orch_ready, $article_json(), new WP_Error( 'provider_timeout', 'Upstream timeout & down' ), $good_qa ] : [ $orch_ready, $article_json(), $good_qa ] );
$fstep = $RA::step( $date );
$fpost  = (int) ( $fstep['topics'][0]['post_id'] ?? 0 );
$fmeta  = get_post_meta( $fpost, '_presshub_research_principle_review', true );
rpr_check( 'failed review never stops the article; it reaches approval with failed status and no notes', ! is_wp_error( $fstep ) && 'done' === ( $fstep['topics'][0]['status'] ?? '' ) && 'awaiting_approval' === ( $A::get_state( $fpost )['approval_state'] ?? '' ) && 'failed' === ( $fmeta['status'] ?? '' ) && [] === get_post_meta( $fpost, '_presshub_research_principle_notes', true ) );
$femail = (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' );
rpr_check( 'approval email shows Principles review did not complete with the escaped error', false !== strpos( $femail, 'Principles review did not complete:' ) && false !== strpos( $femail, 'Upstream timeout &amp; down' ) && false === stripos( $femail, 'No departures from editorial principles' ) );
$fbox = $A::render_box( get_post( $fpost ), $raw_token_from_emails() );
$fhub = $A::render_hub_section( $date );
rpr_check( 'approval box and Hub warn visibly that the principles review did not complete', false !== strpos( $fbox, 'Principles review did not complete:' ) && false !== strpos( $fbox, 'Upstream timeout &amp; down' ) && false !== strpos( $fbox, 'presshub-approval-error' ) && false !== strpos( $fhub, 'Principles review did not complete:' ) && false !== strpos( $fhub, 'Upstream timeout &amp; down' ) );
rpr_check( 'failed review logs a warning with post and round', false !== stripos( $log_text(), 'Research principles review did not complete' ) && false !== strpos( $log_text(), 'post_id' ) );
$faudits = $review_audits();
$fad = 1 === count( $faudits ) ? json_decode( (string) ( $faudits[0]['details'] ?? '' ), true ) : [];
rpr_check( 'failed review audit carries zero departures and no error/note text', 1 === count( $faudits ) && 0 === (int) ( $fad['departure_count'] ?? -1 ) && [] === (array) ( $fad['principles'] ?? [] ) && false === strpos( (string) ( $faudits[0]['details'] ?? '' ), 'Upstream' ) );

// ---------------------------------------------------------------------
// 5. Corrected version runs a fresh review and replaces current notes;
//    earlier versions keep their own notes.
// ---------------------------------------------------------------------
$reset_world();
$seed_state( $date );
$queue_openai( $review_supported ? [ $orch_ready, $article_json(), $review1, $good_qa ] : [ $orch_ready, $article_json(), $good_qa ] );
$cstep = $RA::step( $date );
$cpost = (int) ( $cstep['topics'][0]['post_id'] ?? 0 );
$ctoken = $raw_token_from_emails();
$GLOBALS['RPR_REQUESTS'] = [];
$queue_openai( $review_supported ? [ $review2, $good_qa ] : [ $good_qa ] );
$corrected_body = '<p>Διορθωμένο κείμενο από τον εκδότη.</p>' . $article_body();
$corr = $A::submit_corrected( $cpost, $ctoken, 'Διορθωμένος τίτλος', $corrected_body, 9 );
$crr = $review_requests();
rpr_check( 'corrected version runs a fresh review on the corrected draft', ! is_wp_error( $corr ) && 1 === count( $crr ) && false !== strpos( (string) ( $crr[0]['view']['draft']['body'] ?? '' ), 'Διορθωμένο κείμενο από τον εκδότη.' ) );
$cnotes = get_post_meta( $cpost, '_presshub_research_principle_notes', true );
rpr_check( 'corrected version replaces the current notes with the fresh review', is_array( $cnotes ) && 1 === count( $cnotes ) && 'Structure and headings' === ( $cnotes[0]['principle'] ?? '' ) && 'Two sections suited this short update.' === ( $cnotes[0]['note'] ?? '' ) && false === strpos( wp_json_encode( $cnotes, JSON_UNESCAPED_UNICODE ), 'Sources and corroboration' ) );
$cversions = $H::versions( $cpost );
$clast = end( $cversions );
$cfirst = reset( $cversions );
rpr_check( 'new corrected version history entry has new notes while the first version keeps its own', is_array( $clast ) && 1 === count( (array) ( $clast['data']['principle_notes'] ?? [] ) ) && 'Structure and headings' === ( $clast['data']['principle_notes'][0]['principle'] ?? '' ) && 2 === count( (array) ( $cfirst['data']['principle_notes'] ?? [] ) ) && 'Sources and corroboration' === ( $cfirst['data']['principle_notes'][0]['principle'] ?? '' ) );
rpr_check( 'two distinct principles audits and two info log lines were recorded', 2 === count( $review_audits() ) && 2 === substr_count( $log_text(), 'Research principles review: ' ) );

// ---------------------------------------------------------------------
// 6. Comment revision also runs a fresh review for its new version.
// ---------------------------------------------------------------------
$reset_world();
$seed_state( $date );
$queue_openai( $review_supported ? [ $orch_ready, $article_json(), $review1, $good_qa ] : [ $orch_ready, $article_json(), $good_qa ] );
$mstep = $RA::step( $date );
$mpost = (int) ( $mstep['topics'][0]['post_id'] ?? 0 );
$GLOBALS['RPR_REQUESTS'] = [];
$rev_body = $article_json( 'Αναθεωρημένος τίτλος', '<p>REVISION_MARKER Νέα εισαγωγή.</p>' );
$queue_openai( $review_supported ? [ $rev_body, $review3, $good_qa ] : [ $rev_body, $good_qa ] );
$method = new ReflectionMethod( $A, 'run_comments_revision' );
$method->setAccessible( true );
$rev_res = $method->invoke( null, $mpost, 'Άλλαξε την εισαγωγή', 9, 1, [ [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Άλλαξε την εισαγωγή' ] ], [ 'decide' => static function () { return [ 'decision' => 'ready', 'reason' => 'revised', 'issues' => [], 'open_doubts' => [], 'waivers' => [ 'fact_check' => [ 'waived' => true, 'reason' => 'Test fixture' ], 'legal_review' => [ 'waived' => true, 'reason' => 'Test fixture' ] ] ]; } ] );
$mrr = $review_requests();
$mnotes = get_post_meta( $mpost, '_presshub_research_principle_notes', true );
rpr_check( 'comment revision runs a fresh review on the revised draft and replaces current notes', ! is_wp_error( $rev_res ) && 1 === count( $mrr ) && false !== strpos( (string) ( $mrr[0]['view']['draft']['body'] ?? '' ), 'REVISION_MARKER' ) && is_array( $mnotes ) && 1 === count( $mnotes ) && 'Languages' === ( $mnotes[0]['principle'] ?? '' ) );
$mversions = $H::versions( $mpost );
$mlast = end( $mversions );
rpr_check( 'comment revision version history carries the new notes', is_array( $mlast ) && 1 === count( (array) ( $mlast['data']['principle_notes'] ?? [] ) ) && 'Languages' === ( $mlast['data']['principle_notes'][0]['principle'] ?? '' ) );

// ---------------------------------------------------------------------
// 7. Preparation sync (internal links / Πηγές) keeps the current notes
//    in the new history version's data.
// ---------------------------------------------------------------------
$reset_world();
$sync_id = 505;
$GLOBALS['POSTS_STORE'][ $sync_id ] = [ 'ID' => $sync_id, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Sync title', 'post_content' => '<p>OLD</p>', 'post_excerpt' => '' ];
$GLOBALS['POST_META_STORE'][ $sync_id ] = [];
update_post_meta( $sync_id, '_presshub_research_principle_notes', [ [ 'principle' => 'Length', 'note' => 'Kept note.', 'round' => 1, 'at' => time() ] ] );
update_post_meta( $sync_id, '_presshub_research_principle_review', [ 'status' => 'ok', 'error' => '', 'round' => 1, 'at' => time(), 'reviewed_hash' => 'h', 'departure_count' => 1, 'principle_labels' => [ 'Length' ], 'record_id' => 0 ] );
$H::record_version( [ 'post_id' => $sync_id, 'kind' => 'version', 'author_type' => 'system', 'role' => 'preparation', 'title' => 'Sync title', 'content' => '<p>OLD</p>', 'data' => [ 'action' => 'initial' ] ] );
$GLOBALS['POSTS_STORE'][ $sync_id ]['post_content'] = '<p>NEW WITH INTERNAL LINK</p>';
$H::sync_post_version( $sync_id );
$sync_versions = $H::versions( $sync_id );
$sync_last = end( $sync_versions );
rpr_check( 'preparation sync version carries the current principle notes and review status', is_array( $sync_last ) && 1 === count( (array) ( $sync_last['data']['principle_notes'] ?? [] ) ) && 'Kept note.' === ( $sync_last['data']['principle_notes'][0]['note'] ?? '' ) && 'ok' === ( $sync_last['data']['principle_review']['status'] ?? '' ) );

@unlink( $log_file );
echo "ResearchPrinciplesReviewTest: {$checks} checks\n";
if ( $failures > 0 ) {
    echo "FAIL ({$failures})\n";
    exit( 1 );
}
echo "OK\n";
