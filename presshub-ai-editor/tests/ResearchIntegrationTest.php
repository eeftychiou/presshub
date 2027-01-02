<?php
/**
 * #428 slice 2 (#439): connect the AI journalist team to the Daily News
 * Research Articles (#411) workflow: switches, profile adapter, working post,
 * team/fallback paths, QA hand-off, Hub card, locks, watchdog and pruning.
 */

if ( ! function_exists( 'wp_safe_redirect' ) ) {
    function wp_safe_redirect( $location, $status = 302 ) {
        throw new RuntimeException( 'wp_safe_redirect: ' . (string) $location );
    }
}
if ( ! function_exists( 'wp_set_post_tags' ) ) {
    function wp_set_post_tags( $post_id, $tags = '', $append = false ) {
        $GLOBALS['RT_SET_TAGS'][ $post_id ] = (array) $tags;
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
add_filter( 'presshub_ai_cost_prices', static function ( $prices ) {
    $prices['text']['gpt-4o'] = [ 'in' => 2.50, 'out' => 10.00, 'cache' => 1.25 ];
    return $prices;
} );
PressHub_AI_Cost_Estimator::reset();

require_once __DIR__ . '/settings-sections-helper.php';

if ( ! function_exists( 'presshub_test_render_hub_page' ) ) {
    function presshub_test_render_hub_page( string $date = '' ): string {
        ob_start();
        try {
            ( new PressHub_AI_Briefing_Admin() )->render_hub_page( $date );
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }
}

if ( ! function_exists( 'ri_render_ra_page' ) ) {
    function ri_render_ra_page( array $get = [] ): string {
        $old_get  = $_GET;
        $old_caps = $GLOBALS['CURRENT_USER_CAPS'] ?? [];
        $GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
        $_GET = array_merge( [ 'page' => 'presshub-ai-research-articles' ], $get );
        ob_start();
        try {
            PressHub_AI_Research_Articles_Admin::render_page();
        } finally {
            $html = (string) ob_get_clean();
            $_GET = $old_get;
            $GLOBALS['CURRENT_USER_CAPS'] = $old_caps;
        }
        return $html;
    }
}

$failures = 0;
$checks   = 0;
function ri_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

// Red-first guard: new classes/settings do not exist on the parent commit.
ri_check( 'research articles runner class exists', class_exists( 'PressHub_AI_Research_Articles' ) );
ri_check( 'single-writer class is retired and gone', ! class_exists( 'PressHub_AI_Research_Writer' ) );
if ( ! class_exists( 'PressHub_AI_Research_Articles' ) ) {
    echo "ResearchIntegrationTest: {$checks} checks, {$failures} failed (new classes missing).\n";
    exit( 1 );
}

$RA = 'PressHub_AI_Research_Articles';
$RA::register_hooks();
$TS = 'PressHub_AI_Research_Topic_Selector';
$S  = 'PressHub_AI_Settings_Storage';
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Prompt_Versions::create_tables();
PressHub_AI_Token_Logger::create_table();
PressHub_AI_QA_Review_Store::create_table();

// ---------------------------------------------------------------------
// 1. Settings: switches, single-writer prompt, image template, SEO mapping.
// ---------------------------------------------------------------------
$html = presshub_test_render_section( 'daily-briefing' );
$retired = [ 'presshub_ai_journalist_team_enabled', 'presshub_ai_journalist_team_fallback_enabled', 'presshub_ai_research_writer_prompt' ];
foreach ( $retired as $retired_key ) {
    ri_check( "retired setting {$retired_key} removed after cleanup 6", null === ( PressHub_Settings_Registry::all()[ $retired_key ] ?? null ) && ! PressHub_Settings_Registry::has( $retired_key ) && false === strpos( $html, 'name="' . $retired_key . '"' ) );
}
$writer_asset_file = dirname( __DIR__ ) . '/assets/prompts/research/article_writer.txt';
ri_check( 'single-writer prompt asset retired and gone', ! file_exists( $writer_asset_file ) );
$writer_key = 'presshub_ai_research_writer_prompt';
ri_check( 'single-writer prompt loader removed', ! method_exists( 'PressHub_AI_Prompt_Loader', 'get_research_article_writer_prompt' ) );
ri_check( 'single-writer prompt no longer tracked in Prompt Versions', ! PressHub_AI_Prompt_Versions::is_tracked( $writer_key ) );
ri_check( 'single-writer prompt getter removed', ! method_exists( $S, 'get_research_writer_prompt' ) );

$img_key = 'presshub_ai_research_article_image_template';
ri_check( 'research image template setting registered default editorial_photo in writing-qa', isset( PressHub_Settings_Registry::all()[ $img_key ] ) && 'writing-qa' === PressHub_Settings_Sections::section_of( $img_key ) && 'editorial_photo' === $S::default_research_article_image_template() );
ri_check( 'research image template in auto-image options and usage labels', isset( $S::auto_image_template_options()['research_article'] ) && 'Research articles' === ( PressHub_AI_Image_Prompt_Templates::usage_options()[ $img_key ] ?? '' ) && 'editorial_photo' === $S::get_auto_image_template( 'research_article' ) );
$images = presshub_test_render_section( 'writing-qa' );
ri_check( 'research image row rendered in automatic images table', false !== strpos( $images, 'name="' . $img_key . '"' ) && false !== strpos( $images, 'Research articles' ) );

// Auto-SEO research_article mapping uses the live journalist_writer row (not research_writer).
$providers = [ [ 'id' => 'openai-main', 'type' => 'openai', 'name' => 'OpenAI', 'enabled' => true, 'api_key' => 'sk-test', 'base_url' => 'https://api.openai.com/v1', 'default_model' => 'gpt-4o', 'available_models' => [ 'gpt-4o', 'gpt-4o-mini' ] ] ];
$GLOBALS['OPTIONS_STORE'] = [
    'presshub_ai_configured_providers' => $providers,
    'presshub_ai_research_writer_provider' => 'openai-main',
    'presshub_ai_research_writer_model' => 'gpt-4o',
    'presshub_ai_journalist_writer_model' => 'gpt-4o-mini',
    'presshub_ai_seo_auto_enabled' => 1,
    'presshub_ai_seo_review_enabled' => 0,
];
$GLOBALS['POSTS_STORE'][10] = [ 'ID' => 10, 'post_title' => 'T', 'post_content' => '<p>Body</p>', 'post_status' => 'pending', 'post_type' => 'post' ];
$GLOBALS['RT_REQUESTS'] = [];
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) {
    $GLOBALS['RT_REQUESTS'][] = [ 'url' => (string) ( $args[0] ?? '' ), 'args' => (array) ( $args[1] ?? [] ) ];
    return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => wp_json_encode( [ 'tags' => [ 'Δοκιμή' ], 'meta_description' => 'Περιγραφή', 'focus_keyphrase' => 'δοκιμή' ], JSON_UNESCAPED_UNICODE ) ] ] ] ] ) ];
};
PressHub_AI_SEO::auto_optimize_post( 10, 'Τίτλος', '<p>Body text for SEO</p>', 'research_article' );
$seo_url = (string) ( $GLOBALS['RT_REQUESTS'][0]['url'] ?? '' );
$seo_body = (string) ( $GLOBALS['RT_REQUESTS'][0]['args']['body'] ?? '' );
ri_check( 'auto-SEO research_article maps to live journalist_writer model (gpt-4o-mini)', false !== strpos( $seo_url . $seo_body, 'gpt-4o-mini' ) && false !== strpos( $seo_body, '"model":"gpt-4o-mini"' ) );
ri_check( 'auto-SEO metadata saved on the post', ! empty( get_post_meta( 10, PressHub_AI_SEO::META_SEO, true ) ) );
unset( $GLOBALS['CAPTURE_FILTER'] );

// ---------------------------------------------------------------------
// 2. Fixtures and helpers.
// ---------------------------------------------------------------------
$date = '2026-12-20';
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
$GLOBALS['RT_PACK'] = $pack;
$GLOBALS['RT_PACK_CALLS'] = 0;
add_filter( 'presshub_ai_research_articles_evidence_pack', static function ( $pre, $d, $t ) {
    $GLOBALS['RT_PACK_CALLS']++;
    $GLOBALS['RT_PACK_DATE'] = $d;
    $GLOBALS['RT_PACK_TOPIC'] = $t['slug'] ?? '';
    return $GLOBALS['RT_PACK'];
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
$article_json = static function ( string $headline = 'Αλλαγές στους δρόμους της πόλης' ) use ( $article_body ): string {
    return wp_json_encode( [ 'headline' => $headline, 'summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο με φάσεις έργων και αλλαγές στα λεωφορεία.', 'body' => $article_body(), 'source_ids' => [ 'web1', 'web2' ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
};
$team_answers = static function () use ( $article_json ): array {
    $art = json_decode( $article_json(), true );
    return [
        wp_json_encode( [ 'decision' => 'write', 'plan' => 'Πλάνο άρθρου.', 'angle' => 'Αλλαγές στην κίνηση', 'sections' => [ 'Τι αλλάζει', 'Αντιδράσεις' ], 'roles' => [ 'researcher', 'investigator', 'writer' ], 'ready_when' => 'Έτοιμο.' ], JSON_UNESCAPED_UNICODE ),
        wp_json_encode( [ 'notes' => 'Δύο πηγές.', 'gaps' => [], 'searches' => [], 'sources' => [] ], JSON_UNESCAPED_UNICODE ),
        wp_json_encode( [ 'summary' => 'Επιβεβαιώνεται.', 'findings' => [ [ 'claim' => 'Αλλαγές', 'source_id' => 'web1', 'status' => 'verified', 'blocking' => false, 'note' => 'ok' ] ] ], JSON_UNESCAPED_UNICODE ),
        wp_json_encode( [ 'decision' => 'write', 'reason' => 'Αρκετά στοιχεία.', 'instructions' => 'Γράψε.' ], JSON_UNESCAPED_UNICODE ),
        $article_json(),
        wp_json_encode( [ 'headline' => $art['headline'], 'summary' => $art['summary'], 'body' => $art['body'], 'changes' => [ 'Γλώσσα' ], 'unclear' => [] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
        wp_json_encode( [ 'summary' => 'Περνούν.', 'ledger' => [ [ 'claim' => 'Αλλαγές', 'source_id' => 'web1', 'status' => 'passed', 'blocking' => false, 'note' => 'ok' ] ] ], JSON_UNESCAPED_UNICODE ),
        wp_json_encode( [ 'risk' => 'low', 'summary' => 'Καθαρό.', 'recommend_human_review' => false, 'findings' => [] ], JSON_UNESCAPED_UNICODE ),
        wp_json_encode( [ 'title' => $art['headline'], 'summary' => 'Σύνοψη.', 'key_phrase' => 'κυκλοφορία', 'tags' => [ 'Λευκωσία' ], 'slug' => 'allages-dromous', 'internal_links' => [], 'notes' => 'ok' ], JSON_UNESCAPED_UNICODE ),
        wp_json_encode( [ 'decision' => 'done', 'reason' => 'Έτοιμο.', 'instructions' => '', 'question' => '' ], JSON_UNESCAPED_UNICODE ),
    ];
};
$reset_world = static function ( array $extra = [] ) use ( $providers ): void {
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
        'presshub_ai_seo_auto_enabled' => 0,
        'presshub_ai_image_feature_enabled' => 0,
        'presshub_ai_qa_enabled' => 0,
        'presshub_ai_seo_review_enabled' => 0,
        'presshub_ai_journalist_team_max_calls' => 30,
        'presshub_ai_journalist_team_max_drafting_rounds' => 2,
        'presshub_ai_journalist_team_max_active_minutes' => 45,
        'presshub_ai_research_articles_min_words' => 450,
        'presshub_ai_research_articles_max_words' => 900,
    ], $extra );
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['GET_POSTS_RESULT'] = [];
    $GLOBALS['SCHEDULED_EVENTS'] = [];
    $GLOBALS['SENT_EMAILS'] = [];
    $GLOBALS['RT_REQUESTS'] = [];
    $GLOBALS['RT_QUEUE'] = [];
    $GLOBALS['RT_PACK_CALLS'] = 0;
    $GLOBALS['TRANSIENT_STORE'] = [];
    $GLOBALS['WP_INSERTED_POSTS'] = [];
    $GLOBALS['WP_INSERT_POST_COUNTER'] = 100;
    global $wpdb;
    $wpdb->tables = [];
    $wpdb->auto_increments = [];
    PressHub_AI_Generation_Recorder::create_table();
    PressHub_AI_Token_Logger::create_table();
    PressHub_AI_QA_Review_Store::create_table();
    PressHub_AI_Audit_Logger::create_table();
};
$queue_openai = static function ( array $answers ): void {
    $GLOBALS['RT_QUEUE'] = $answers;
    $GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) {
        $GLOBALS['RT_REQUESTS'][] = [ 'url' => (string) ( $args[0] ?? '' ), 'args' => (array) ( $args[1] ?? [] ) ];
        $next = array_shift( $GLOBALS['RT_QUEUE'] );
        if ( $next instanceof WP_Error ) {
            return $next;
        }
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => (string) $next ] ] ] ] ) ];
    };
};
$sync_posts = static function (): void {
    $GLOBALS['GET_POSTS_RESULT'] = array_keys( $GLOBALS['POSTS_STORE'] );
};
$records_for_post = static function ( int $post_id ): array {
    $ids = array_map( 'intval', (array) get_post_meta( $post_id, '_presshub_generation_record_ids', true ) );
    $out = [];
    foreach ( $ids as $id ) {
        $r = PressHub_AI_Generation_Recorder::get( $id );
        if ( is_array( $r ) ) {
            $out[] = $r;
        }
    }
    return $out;
};
$seed_state = static function ( string $date, array $topic_over = [] ) use ( $RA, $topic ): void {
    $t = array_merge( $topic, [ 'status' => 'pending', 'post_id' => 0, 'error' => '', 'attempts' => 0, 'next_at' => 0, 'path' => '', 'fallback' => false, 'generation_record_ids' => [] ], $topic_over );
    $RA::save_run_state( $date, [ 'date' => $date, 'status' => 'running', 'step' => 'draft', 'topics' => [ $t ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
};

// ---------------------------------------------------------------------
// 3. Working post: one per date/topic, marker rules, no duplicates.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 1 ] );
$id = $RA::ensure_working_post( $date, $topic );
ri_check( 'ensure_working_post creates one draft post', is_int( $id ) && $id > 0 && 'draft' === $GLOBALS['POSTS_STORE'][ $id ]['post_status'] );
ri_check( 'working post carries #411 and team markers', $date === get_post_meta( $id, '_presshub_research_article_date', true ) && 'roads' === get_post_meta( $id, '_presshub_research_article_topic_key', true ) && 'roads' === get_post_meta( $id, '_topic_key', true ) && 'roads' === get_post_meta( $id, '_presshub_research_article_story_key', true ) && 'draft' === get_post_meta( $id, '_presshub_journalist_team_state', true ) );
$sync_posts();
$id2 = $RA::ensure_working_post( $date, $topic );
ri_check( 'active team post is reopened, no duplicate created', $id === $id2 && 1 === count( $GLOBALS['WP_INSERTED_POSTS'] ) );
// Terminal/finished markers stop the run and never overwrite or duplicate.
foreach ( [ 'finalised', 'held', 'published', 'scheduled' ] as $terminal ) {
    update_post_meta( $id, '_presshub_journalist_team_state', $terminal );
    $r = $RA::ensure_working_post( $date, $topic );
    ri_check( "{$terminal} post stops the run without a duplicate", is_wp_error( $r ) && 1 === count( $GLOBALS['WP_INSERTED_POSTS'] ) );
}
// A post without a team marker is someone else's: stop.
$GLOBALS['POSTS_STORE'][900] = [ 'ID' => 900, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Ξένο' ];
$GLOBALS['POST_META_STORE'][900] = [ '_presshub_research_article_date' => $date, '_presshub_research_article_topic_key' => 'foreign', '_presshub_research_article_story_key' => 'foreign' ];
$sync_posts();
$r = $RA::ensure_working_post( $date, array_merge( $topic, [ 'slug' => 'foreign', 'topic_key' => 'foreign', 'story_key' => 'foreign' ] ) );
ri_check( 'existing post with no team marker stops the run', is_wp_error( $r ) );

// ---------------------------------------------------------------------
// 4. Orchestrator path (#475 D1): #411 evidence pack used once, same post
//    pending, Πηγές, generation records, marker finalised, nothing auto-published.
// ---------------------------------------------------------------------
$orch_ready = wp_json_encode( [ 'decision' => 'ready', 'reason' => 'Έτοιμο.', 'issues' => [], 'open_doubts' => [], 'waivers' => [ 'fact_check' => [ 'waived' => true, 'reason' => 'Test fixture' ], 'legal_review' => [ 'waived' => true, 'reason' => 'Test fixture' ] ] ], JSON_UNESCAPED_UNICODE );
$reset_world();
$seed_state( $date );
$queue_openai( [ $orch_ready, $article_json() ] );
$step = $RA::step( $date );
ri_check( 'orchestrator step completes the topic', ! is_wp_error( $step ) && 'done' === ( $step['topics'][0]['status'] ?? '' ) && 'orchestrator' === ( $step['topics'][0]['path'] ?? '' ) );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
ri_check( 'orchestrator run created exactly one post', $post_id > 0 && 1 === count( $GLOBALS['POSTS_STORE'] ) );
$hub_stats_card = ri_render_ra_page( [ 'post_id' => $post_id, 'tab' => 'sources' ] );
ri_check( 'Research articles workbench sources tab shows the verified sources', false !== strpos( $hub_stats_card, 'https://news.example/a' ) );
ri_check( 'orchestrator post is Pending never auto-published', 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && in_array( 'pending', array_column( $GLOBALS['POSTS_STORE'], 'post_status' ), true ) && false === in_array( 'publish', array_column( $GLOBALS['POSTS_STORE'], 'post_status' ), true ) && false === in_array( 'future', array_column( $GLOBALS['POSTS_STORE'], 'post_status' ), true ) );
ri_check( 'orchestrator post has title/body/Πηγές/excerpt', 'Αλλαγές στους δρόμους της πόλης' === get_post( $post_id )->post_title && false !== strpos( (string) get_post( $post_id )->post_content, '<h2>Πηγές</h2>' ) && false !== strpos( (string) get_post( $post_id )->post_content, 'https://news.example/a' ) && '' !== (string) ( get_post( $post_id )->post_excerpt ?? '' ) );
ri_check( 'orchestrator post marker finalised after pending hand-off', 'finalised' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) );
ri_check( 'evidence pack built exactly once for the topic (no second search layer)', 1 === $GLOBALS['RT_PACK_CALLS'] && $date === $GLOBALS['RT_PACK_DATE'] && 'roads' === $GLOBALS['RT_PACK_TOPIC'] );
$post_records = $records_for_post( $post_id );
$rec_kinds = array_column( $post_records, 'kind' );
ri_check( 'orchestrator and writer generation records attached to the post', count( $post_records ) >= 2 && in_array( 'research_orchestrator', $rec_kinds, true ) && in_array( 'journalist_writer', $rec_kinds, true ) );
ri_check( 'sources meta saved on post', ! empty( get_post_meta( $post_id, '_presshub_research_article_sources', true ) ) && ! empty( get_post_meta( $post_id, '_sources', true ) ) );
// Step again after done: no duplicate post, no extra calls.
$calls_before = count( $GLOBALS['RT_REQUESTS'] );
$again = $RA::step( $date );
ri_check( 'finished run is not duplicated on the next step', ! is_wp_error( $again ) && 1 === count( $GLOBALS['POSTS_STORE'] ) && $calls_before === count( $GLOBALS['RT_REQUESTS'] ) );

// ---------------------------------------------------------------------
// 5. #475 (D1): Orchestrator failure fails loudly with zero fallback.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 0 ] );
$seed_state( $date );
$queue_openai( [ 'not json one', 'not json two' ] );
$step = $RA::step( $date );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
ri_check( 'orchestrator failure stops loudly for editors (question) with no fallback to single-writer or team', in_array( 'waiting_question', [ (string) ( $step['topics'][0]['status'] ?? '' ), 'failed' ], true ) && empty( $step['topics'][0]['fallback'] ) && '' === (string) get_post_meta( $post_id, '_presshub_research_article_fallback', true ) );
ri_check( 'failed topic post stays draft and unpublished', $post_id > 0 && 'draft' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) );
ri_check( 'failed orchestrator leaves no pending/published post', 0 === count( array_filter( $GLOBALS['POSTS_STORE'], static function ( $p ) { return in_array( $p['post_status'] ?? '', [ 'pending', 'publish', 'future' ], true ); } ) ) );

// ---------------------------------------------------------------------
// 6. Retired team switch = 0 still uses orchestrator (never single-writer).
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0 ] );
$seed_state( $date );
$queue_openai( [ $orch_ready, $article_json( 'Άρθρο orchestrator' ) ] );
$step = $RA::step( $date );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
ri_check( 'retired team-off flag still runs orchestrator path', 'done' === ( $step['topics'][0]['status'] ?? '' ) && 'orchestrator' === ( $step['topics'][0]['path'] ?? '' ) );
ri_check( 'orchestrator article is Pending and finalised with Πηγές', 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'finalised' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && false !== strpos( (string) get_post( $post_id )->post_content, '<h2>Πηγές</h2>' ) );

// #460: one story per article — the single-writer path runs the section check,
// gets one revision (post 3303 case) and then fails visibly with the reason on the Hub.
$un_topic_over = [
    'slug' => 'un-succession', 'topic_key' => 'un-succession', 'story_key' => 'kyvernisi-kypriako-epafes',
    'title' => 'Αδιέξοδο στη διαδοχή του ΓΓ του ΟΗΕ',
    'angle' => 'Τι σημαίνει το αδιέξοδο στη διαδικασία επιλογής για την Κύπρο',
    'story_summary' => 'Αδιέξοδο στη διαδικασία επιλογής του επόμενου ΓΓ του ΟΗΕ και οι επιπτώσεις για την Κύπρο.',
    'key_names' => [
        'el' => [ 'ΟΗΕ', 'ΓΓ ΟΗΕ', 'Κύπρος' ],
        'en' => [ 'UN', 'UN Secretary-General', 'Cyprus' ],
        'tr' => [ 'BM', 'BM Genel Sekreteri', 'Kıbrıs' ],
    ],
    'key_questions' => [ 'Ποιος είναι ο επόμενος ΓΓ του ΟΗΕ;', 'Τι σημαίνει για την Κύπρο;', 'Ποια είναι τα επόμενα βήματα;' ],
    'web_queries' => [
        [ 'query' => 'διαδοχή ΓΓ ΟΗΕ Κύπρος', 'language' => 'el', 'reason' => '' ],
        [ 'query' => 'UN Secretary-General succession Cyprus', 'language' => 'en', 'reason' => '' ],
        [ 'query' => 'BM Genel Sekreteri seçimi Kıbrıs', 'language' => 'tr', 'reason' => '' ],
    ],
    'matched_dossier_keys' => [ 'kyvernisi-kypriako-epafes' ], 'matched_entities' => [ 'ΟΗΕ' ],
];
$un_para = str_repeat( 'Η διαδικασία επιλογής του επόμενου Γενικού Γραμματέα του ΟΗΕ συνεχίζεται με διπλωματικές επαφές και δηλώσεις αξιωματούχων για το μέλλον της διαδικασίας. ', 14 );
$un_3303_bad = wp_json_encode( [
    'headline' => 'Αδιέξοδο στη διαδοχή του ΓΓ του ΟΗΕ',
    'summary' => 'Η διαδικασία επιλογής του επόμενου ΓΓ του ΟΗΕ βρίσκεται σε αδιέξοδο.',
    'body' => '<h2>Διαδοχή ΓΓ ΟΗΕ</h2><p>' . $un_para . ' <a href="https://news.example/a">Πρώτη πηγή</a></p>'
        . '<h2>Περιφερειακές κινήσεις στο Ισραήλ και ο ρόλος των ΗΠΑ</h2><p>' . $un_para . ' Κείμενο χωρίς πηγή για την επίσκεψη στο Ισραήλ.</p>',
    'source_ids' => [ 'web1', 'web2' ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$un_3303_good = wp_json_encode( [
    'headline' => 'Αδιέξοδο στη διαδοχή του ΓΓ του ΟΗΕ',
    'summary' => 'Η διαδικασία επιλογής του επόμενου ΓΓ του ΟΗΕ βρίσκεται σε αδιέξοδο.',
    'body' => '<h2>Διαδοχή ΓΓ ΟΗΕ</h2><p>' . $un_para . ' <a href="https://news.example/a">Πρώτη πηγή</a></p>'
        . '<h2>Επιπτώσεις στην Κύπρο</h2><p>' . $un_para . ' <a href="https://news.example/b">Δεύτερη πηγή</a></p>',
    'source_ids' => [ 'web1', 'web2' ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
// ---------------------------------------------------------------------
// 7. QA hand-off on the same post: hold stays Held by QA with notification.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0, 'presshub_ai_qa_enabled' => 1, 'presshub_ai_seo_review_enabled' => 0 ] );
$GLOBALS['MOCK_WP_MAIL_CB'] = static function ( $to, $subject, $message, $headers ) { $GLOBALS['SENT_EMAILS'][] = [ 'to' => $to, 'subject' => $subject, 'message' => $message ]; return true; };
$seed_state( $date );
$low_qa = wp_json_encode( [ 'score' => 20, 'feedback' => 'Δεν είναι έτοιμο.', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'legal_issues' => [], 'seo' => [ 'seo_score' => 50, 'focus_keyphrase' => 'κυκλοφορία', 'summary' => '', 'suggestions' => [], 'suggested_tags' => [], 'suggested_meta_description' => '' ] ], JSON_UNESCAPED_UNICODE );
$review_none = wp_json_encode( [ 'departures' => [] ], JSON_UNESCAPED_UNICODE );
$queue_openai( [ $orch_ready, $article_json( 'Άρθρο για QA hold' ), $review_none, $low_qa ] );
$step = $RA::step( $date );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
ri_check( 'QA hold marks the topic held and post marker held', 'held' === ( $step['topics'][0]['status'] ?? '' ) && 'held' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) );
ri_check( 'QA hold keeps the same post Pending with target meta for Held by QA', 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'pending' === get_post_meta( $post_id, PressHub_AI_Publish_Gate::META_TARGET_STATUS, true ) && is_array( get_post_meta( $post_id, PressHub_AI_Publish_Gate::META_REVIEW, true ) ) );
ri_check( 'QA hold sends the existing Held by QA notification', ! empty( $GLOBALS['SENT_EMAILS'] ) );

// QA pass also keeps the same post Pending and clears the target for normal WP approval.
$reset_world( [ 'presshub_ai_qa_enabled' => 1, 'presshub_ai_seo_review_enabled' => 0, 'presshub_ai_research_approvers' => [] ] );
$GLOBALS['SENT_EMAILS'] = [];
$seed_state( $date );
$good_qa = wp_json_encode( [ 'score' => 92, 'feedback' => 'Έτοιμο.', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'legal_issues' => [], 'seo' => [ 'seo_score' => 90, 'focus_keyphrase' => 'κυκλοφορία', 'summary' => 'Καλό.', 'suggestions' => [], 'suggested_tags' => [], 'suggested_meta_description' => '' ] ], JSON_UNESCAPED_UNICODE );
$queue_openai( [ $orch_ready, $article_json( 'Άρθρο για QA pass' ), $review_none, $good_qa ] );
$step = $RA::step( $date );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
// #583: with no valid approver the approval round cannot start, so the topic is held (not "done") and flagged.
ri_check( 'QA pass finishes the same post Pending with target cleared', 'held' === ( $step['topics'][0]['status'] ?? '' ) && ! empty( $step['topics'][0]['approval_blocked'] ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && '' === (string) get_post_meta( $post_id, PressHub_AI_Publish_Gate::META_TARGET_STATUS, true ) );
ri_check( 'QA pass sends no Held by QA email', empty( $GLOBALS['SENT_EMAILS'] ) );

// Other topics carry on after one topic fails (single-writer path).
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0, 'presshub_ai_journalist_team_max_human_questions' => 0 ] );
PressHub_AI_Journalist_Questions::create_table();
PressHub_AI_Journalist_Questions::ask( [ 'post_id' => 0, 'work_key' => $date . ':roads', 'date' => $date, 'topic_key' => 'roads', 'question' => 'Pending question;', 'reason' => 'Pending', 'blocking' => false, 'skip_email' => true ] );
$topic_b = array_merge( $topic, [ 'slug' => 'water', 'topic_key' => 'water', 'story_key' => 'water', 'title' => 'Νερό στην πόλη' ] );
$seed_state( $date );
$state_two = $RA::get_run_state( $date );
$tb = array_merge( $topic_b, [ 'status' => 'pending', 'post_id' => 0, 'error' => '', 'attempts' => 0, 'next_at' => 0, 'path' => '', 'fallback' => false, 'generation_record_ids' => [] ] );
$state_two['topics'][] = $tb;
$RA::save_run_state( $date, $state_two );
$queue_openai( [ 'bad one', 'bad two', $orch_ready, $article_json( 'Δεύτερο θέμα' ) ] );
$all = $RA::run_now( $date );
ri_check( 'one failed topic does not stop the other topic', is_array( $all ) && 'partial' === ( $all['status'] ?? '' ) && 'failed' === ( $all['topics'][0]['status'] ?? '' ) && 'done' === ( $all['topics'][1]['status'] ?? '' ) && 2 === count( $GLOBALS['POSTS_STORE'] ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ (int) $all['topics'][1]['post_id'] ]['post_status'] ?? '' ) );

// ---------------------------------------------------------------------
// 8. Per-post lock, date lock, watchdog resume/step.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0 ] );
$seed_state( $date );
update_option( $RA::post_lock_option( $date, 'roads' ), time() + 600, false );
$queue_openai( [ $article_json( 'Should not run while locked' ) ] );
$step = $RA::step( $date );
ri_check( 'fresh per-post lock stops the step without AI calls', is_wp_error( $step ) && 0 === count( $GLOBALS['RT_REQUESTS'] ) );
// Stale lock is taken over.
update_option( $RA::post_lock_option( $date, 'roads' ), time() - 10, false );
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) {
    $GLOBALS['RT_REQUESTS'][] = [ 'url' => (string) ( $args[0] ?? '' ), 'args' => (array) ( $args[1] ?? [] ) ];
    $next = array_shift( $GLOBALS['RT_QUEUE'] );
    return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => (string) $next ] ] ] ] ) ];
};
$GLOBALS['RT_QUEUE'] = [ $orch_ready, $article_json( 'After stale lock' ) ];
$step = $RA::step( $date );
ri_check( 'stale lock is taken over and topic completes', ! is_wp_error( $step ) && 'done' === ( $step['topics'][0]['status'] ?? '' ) && '' === (string) get_option( $RA::post_lock_option( $date, 'roads' ), '' ) );
// Date lock refuses a second concurrent step.
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0 ] );
$seed_state( $date );
update_option( $RA::LOCK_OPTION, [ 'date' => $date, 'expires_at' => time() + 600, 'token' => 'x' ], false );
$step = $RA::step( $date );
ri_check( 'fresh date lock refuses a concurrent step', is_wp_error( $step ) && false !== strpos( $step->get_error_message(), 'running' ) || ( is_wp_error( $step ) && 'research_articles_busy' === $step->get_error_code() ) );
update_option( $RA::LOCK_OPTION, [ 'date' => $date, 'expires_at' => time() - 10, 'token' => 'x' ], false );
// Watchdog tick resumes an unfinished run and processes its pending topic.
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) {
    $GLOBALS['RT_REQUESTS'][] = [ 'url' => (string) ( $args[0] ?? '' ), 'args' => (array) ( $args[1] ?? [] ) ];
    $next = array_shift( $GLOBALS['RT_QUEUE'] );
    return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => (string) $next ] ] ] ] ) ];
};
$GLOBALS['RT_QUEUE'] = [ $orch_ready, $article_json( 'Watchdog resumed' ) ];
// #582: the watchdog only steps runs while the feature is on; #579: and only recent dates.
update_option( 'presshub_ai_research_articles_enabled', 1 );
$ri_wd_days = static function () { return 3650; };
add_filter( 'presshub_ai_research_watchdog_days', $ri_wd_days );
$RA::handle_tick();
remove_filter( 'presshub_ai_research_watchdog_days', $ri_wd_days );
update_option( 'presshub_ai_research_articles_enabled', 0 );
$state = $RA::get_run_state( $date );
ri_check( 'watchdog tick resumes and completes the unfinished run', 'done' === ( $state['topics'][0]['status'] ?? '' ) && 1 === count( $GLOBALS['POSTS_STORE'] ) );

// ---------------------------------------------------------------------
// 9. Hub actions: permission, nonce, audit; Run now full path; retry failed.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0, 'presshub_ai_research_topic_prompt' => '' ] );
$topic_answer = wp_json_encode( [ 'topics' => [ [
    'slug' => 'roads', 'title' => $topic['title'], 'angle' => $topic['angle'], 'story_key' => 'roads',
    'story_summary' => $topic['story_summary'], 'key_names' => $topic['key_names'],
    'key_questions' => $topic['key_questions'], 'web_queries' => $topic['web_queries'], 'hindsight_queries' => $topic['hindsight_queries'],
    'matched_dossier_keys' => [ 'roads' ], 'matched_entities' => [ 'Δήμος' ], 'whats_new' => '', 'suggested_category' => 'Τοπικά',
] ], 'reason' => '' ], JSON_UNESCAPED_UNICODE );
$queue_openai( [ $topic_answer, $orch_ready, $article_json( 'Run now article' ) ] );
$GLOBALS['NONCE_VALID'] = true;
$_POST = [ '_wpnonce' => 'valid', 'date' => $date ];
$_REQUEST = $_POST;
$r = $RA::run_now( $date );
$_POST = [];
ri_check( 'run now selects topics and writes one pending post', is_array( $r ) && 'done' === ( $r['status'] ?? '' ) && 1 === count( $GLOBALS['POSTS_STORE'] ) && 'pending' === ( reset( $GLOBALS['POSTS_STORE'] )['post_status'] ?? '' ) );
// Permission and security code on the admin-post handler.
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts' ];
$GLOBALS['NONCE_VALID'] = true;
$threw = false;
try { $RA::handle_run_now(); } catch ( Throwable $t ) { $threw = true; }
ri_check( 'Hub Run now requires Daily Briefing permission', $threw );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'manage_options' ];
$GLOBALS['NONCE_VALID'] = false;
$threw = false;
try { $RA::handle_run_now(); } catch ( Throwable $t ) { $threw = true; }
ri_check( 'Hub Run now requires the security code', $threw );
$GLOBALS['NONCE_VALID'] = true;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_run_' . $date] = [ 'date' => $date, 'status' => 'done', 'topics' => [], 'started_at' => time(), 'updated_at' => time() ];
$audit_before = 0;
global $wpdb;
foreach ( (array) ( $wpdb->tables ?? [] ) as $name => $rows ) {
    if ( false !== strpos( (string) $name, 'audit' ) ) { $audit_before += count( (array) $rows ); }
}
$redirect = '';
try { $RA::handle_run_now(); } catch ( Throwable $t ) { $redirect = $t->getMessage(); }
$audit_after = 0;
foreach ( (array) ( $wpdb->tables ?? [] ) as $name => $rows ) {
    if ( false !== strpos( (string) $name, 'audit' ) ) { $audit_after += count( (array) $rows ); }
}
ri_check( 'Hub Run now audits and redirects', 0 === strpos( $redirect, 'wp_safe_redirect:' ) && $audit_after > $audit_before );

// Retry failed topic: permission, security code, audit, and the topic retried on its post.
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0 ] );
$seed_state( $date, [ 'status' => 'failed', 'attempts' => 1, 'error' => 'Προσωρινό σφάλμα.' ] );
$failed_post = $RA::ensure_working_post( $date, $topic );
$sync_posts();
$state_retry = $RA::get_run_state( $date );
$state_retry['topics'][0]['post_id'] = $failed_post;
$state_retry['topics'][0]['status'] = 'failed';
$RA::save_run_state( $date, $state_retry );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts' ];
$GLOBALS['NONCE_VALID'] = true;
$_POST = [ '_wpnonce' => 'valid', 'date' => $date, 'slug' => 'roads' ];
$threw = false;
try { $RA::handle_retry_topic(); } catch ( Throwable $t ) { $threw = true; }
ri_check( 'Hub Retry failed topic requires Daily Briefing permission', $threw );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'manage_options' ];
$GLOBALS['NONCE_VALID'] = false;
$threw = false;
try { $RA::handle_retry_topic(); } catch ( Throwable $t ) { $threw = true; }
ri_check( 'Hub Retry failed topic requires the security code', $threw );
$GLOBALS['NONCE_VALID'] = true;
$queue_openai( [ $orch_ready, $article_json( 'Άρθρο μετά από retry' ) ] );
$audit_before = 0;
foreach ( (array) ( $wpdb->tables ?? [] ) as $name => $rows ) { if ( false !== strpos( (string) $name, 'audit' ) ) { $audit_before += count( (array) $rows ); } }
$redirect = '';
try { $RA::handle_retry_topic(); } catch ( Throwable $t ) { $redirect = $t->getMessage(); }
// #581: the Hub button only queues the topic; WP-Cron runs the queued step.
$ri_queued_retry = $RA::get_run_state( $date );
ri_check( '#581 Hub Retry queues the topic instead of drafting in the request', 'pending' === ( $ri_queued_retry['topics'][0]['status'] ?? '' ) && ! empty( array_filter( (array) ( $GLOBALS['SCHEDULED_EVENTS'] ?? [] ), static function ( $e ) use ( $RA, $date ) { return $RA::STEP_HOOK === ( $e['hook'] ?? '' ) && [ $date, 'roads' ] === ( $e['args'] ?? [] ); } ) ) );
$RA::step( $date, 'roads' );
$audit_after = 0;
foreach ( (array) ( $wpdb->tables ?? [] ) as $name => $rows ) { if ( false !== strpos( (string) $name, 'audit' ) ) { $audit_after += count( (array) $rows ); } }
$_POST = [];
$state_retry = $RA::get_run_state( $date );
ri_check( 'Hub Retry failed topic retries the same post and audits/redirects', 0 === strpos( $redirect, 'wp_safe_redirect:' ) && $audit_after > $audit_before && 'done' === ( $state_retry['topics'][0]['status'] ?? '' ) && $failed_post === (int) ( $state_retry['topics'][0]['post_id'] ?? 0 ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $failed_post ]['post_status'] ?? '' ) && 1 === count( $GLOBALS['POSTS_STORE'] ) );

// #536 slice 3: the one-story heuristic no longer drops a topic slot; both topics reach the Orchestrator and the Hub shows both.
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0, 'presshub_ai_research_topic_prompt' => '' ] );
$mixed_topic = [
    'slug' => 'mixed', 'title' => 'Ανάμεικτο θέμα', 'angle' => 'Δύο ιστορίες μαζί', 'story_key' => 'mixed-story',
    'story_summary' => $topic['story_summary'], 'key_names' => $topic['key_names'],
    'key_questions' => $topic['key_questions'], 'web_queries' => $topic['web_queries'], 'hindsight_queries' => $topic['hindsight_queries'],
    'matched_dossier_keys' => [ 'roads', 'israel-visit' ], 'matched_entities' => [ 'Δήμος' ], 'whats_new' => '', 'suggested_category' => 'Τοπικά',
];
$mixed_answer = wp_json_encode( [ 'topics' => [ json_decode( $topic_answer, true )['topics'][0], $mixed_topic ], 'reason' => '' ], JSON_UNESCAPED_UNICODE );
$queue_openai( [ $mixed_answer, $orch_ready, $article_json( 'Run now article' ), $orch_ready, $article_json( 'Run now mixed article' ) ] );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_count'] = 2;
$GLOBALS['NONCE_VALID'] = true;
$_POST = [ '_wpnonce' => 'valid', 'date' => $date ];
$_REQUEST = $_POST;
$r = $RA::run_now( $date );
$_POST = [];
$state_mixed = $RA::get_run_state( $date );
$card_mixed  = ri_render_ra_page( [ 'date' => $date ] );
ri_check( 'multi-story heuristic topic is not rejected: both slots run and the Research articles list shows them', is_array( $r ) && 2 === count( $r['topics'] ?? [] ) && 'mixed' === ( $r['topics'][1]['slug'] ?? '' ) && empty( $state_mixed['rejections'] ) && false !== stripos( $card_mixed, 'Ανάμεικτο θέμα' ) && false === stripos( $card_mixed, 'more than one dossier story' ) );

// Research articles list renders controls and statuses.
$card = ri_render_ra_page( [ 'date' => $date ] );
ri_check( 'Research articles page shows Run today\'s topics, Retry failed topic and nonce action when a topic failed', false !== strpos( $card, 'Research articles' ) && false !== strpos( $card, 'Run today' ) && false !== strpos( $card, $RA::RUN_ACTION ) && ( false === strpos( $card, $RA::RETRY_ACTION ) || false !== strpos( $card, 'Retry' ) ) );
$hub = presshub_test_render_hub_page( $date );
ri_check( 'Daily Briefing Hub no longer renders the removed Research articles card', false === strpos( $hub, 'presshub-research-articles-card' ) );
ob_start();
PressHub_AI_Research_Articles_Admin::render_page();
$ra_page = (string) ob_get_clean();
ri_check( 'Research articles submenu renders the dedicated Research articles page', false !== strpos( $ra_page, 'presshub-research-articles-page' ) && false !== strpos( $ra_page, 'Research articles' ) );

// #501/#524: each failed topic's retry form lives inside its own topic row,
// named with the topic and the next attempt; a topic at MAX_ATTEMPTS keeps its
// retry button as a manual override.
$reset_world();
$retry_date = '2026-12-21';
$retry_topics = [
    array_merge( $topic, [ 'slug' => 'fail-one', 'topic_key' => 'fail-one', 'title' => 'Πρώτο αποτυχημένο θέμα', 'status' => 'failed', 'attempts' => 1, 'error' => 'Σφάλμα πρώτου θέματος' ] ),
    array_merge( $topic, [ 'slug' => 'fail-two', 'topic_key' => 'fail-two', 'title' => 'Δεύτερο αποτυχημένο θέμα', 'status' => 'failed', 'attempts' => 2, 'error' => 'Σφάλμα δεύτερου θέματος' ] ),
    array_merge( $topic, [ 'slug' => 'fail-cap', 'topic_key' => 'fail-cap', 'title' => 'Τρίτο θέμα στο όριο', 'status' => 'failed', 'attempts' => $RA::MAX_ATTEMPTS, 'error' => 'Σφάλμα τρίτου θέματος' ] ),
];
$RA::save_run_state( $retry_date, [ 'date' => $retry_date, 'status' => 'partial', 'step' => 'draft', 'topics' => $retry_topics, 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
$retry_card = ri_render_ra_page( [ 'date' => $retry_date ] );
preg_match_all( '#<article[^>]*data-status="failed"[^>]*>(.*?)</article>#s', $retry_card, $retry_rows );
$retry_rows = $retry_rows[1] ?? [];
$rows_by_slug = [];
foreach ( $retry_rows as $row_html ) {
    foreach ( [ 'fail-one', 'fail-two', 'fail-cap' ] as $slug_c ) {
        if ( false !== strpos( $row_html, 'name="slug" value="' . $slug_c . '"' ) ) {
            $rows_by_slug[ $slug_c ] = $row_html;
        }
    }
}
ri_check( 'workbench list: three failed topics render three list rows', 3 === count( $retry_rows ) );
$first_row  = $rows_by_slug['fail-one'] ?? '';
$second_row = $rows_by_slug['fail-two'] ?? '';
$cap_row    = $rows_by_slug['fail-cap'] ?? '';
ri_check( 'workbench list: first failed topic has its own retry form under its error', false !== strpos( $first_row, 'Σφάλμα πρώτου θέματος' ) && false !== strpos( $first_row, 'name="slug" value="fail-one"' ) && false !== strpos( $first_row, 'presshub-research-retry' ) && false !== strpos( $first_row, $RA::RETRY_ACTION ) && false !== strpos( $first_row, '_wpnonce' ) && strpos( $first_row, 'presshub-research-retry' ) > strpos( $first_row, 'Σφάλμα πρώτου θέματος' ) );
ri_check( 'workbench list: first failed topic button names the topic and next attempt', false !== strpos( $first_row, 'Πρώτο αποτυχημένο θέμα' ) && false !== strpos( $first_row, 'attempt 2 of 3' ) );
ri_check( 'workbench list: second failed topic button names its own topic and next attempt', false !== strpos( $second_row, 'Σφάλμα δεύτερου θέματος' ) && false !== strpos( $second_row, 'name="slug" value="fail-two"' ) && false !== strpos( $second_row, 'Δεύτερο αποτυχημένο θέμα' ) && false !== strpos( $second_row, 'attempt 3 of 3' ) );
ri_check( 'workbench list: topic at MAX_ATTEMPTS still shows its retry button as a manual override', false !== strpos( $cap_row, 'Σφάλμα τρίτου θέματος' ) && false !== strpos( $cap_row, 'name="slug" value="fail-cap"' ) && false !== strpos( $cap_row, $RA::RETRY_ACTION ) && false !== strpos( $cap_row, '<button' ) && false !== strpos( $cap_row, 'attempt 4 of 3' ) );
ri_check( 'workbench list: every failed topic has its own retry form and no disabled retry hint', 3 === preg_match_all( '/name="action" value="' . preg_quote( $RA::RETRY_ACTION, '/' ) . '"/', $retry_card ) && false === strpos( $retry_card, 'No failed topic to retry.' ) );
ri_check( 'workbench list: the retry form keeps its date and action fields', false !== strpos( $first_row, 'name="action" value="' . $RA::RETRY_ACTION . '"' ) && false !== strpos( $first_row, 'name="date" value="' . $retry_date . '"' ) );

// #524: Retry failed topic is a manual override. The Hub button retries a
// failed topic even at MAX_ATTEMPTS (count keeps going up, override audited);
// automatic retry_topic() calls and finished topics stay refused.
$reset_world();
$ov_date = '2026-12-22';
$ov_post = $RA::ensure_working_post( $ov_date, $topic );
$sync_posts();
$RA::save_run_state( $ov_date, [ 'date' => $ov_date, 'status' => 'failed', 'step' => 'draft', 'topics' => [ array_merge( $topic, [ 'status' => 'failed', 'post_id' => (int) $ov_post, 'attempts' => $RA::MAX_ATTEMPTS, 'error' => 'Εξαντλήθηκαν οι προσπάθειες' ] ) ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
$ov_requests_before = count( $GLOBALS['RT_REQUESTS'] );
$auto_retry = $RA::retry_topic( $ov_date, 'roads' );
$ov_auto    = $RA::get_run_state( $ov_date );
ri_check( '#524 automatic retry of a topic at MAX_ATTEMPTS is still refused', is_wp_error( $auto_retry ) && 'research_attempts_exhausted' === $auto_retry->get_error_code() && 'failed' === ( $ov_auto['topics'][0]['status'] ?? '' ) && $RA::MAX_ATTEMPTS === (int) ( $ov_auto['topics'][0]['attempts'] ?? 0 ) && $ov_requests_before === count( $GLOBALS['RT_REQUESTS'] ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts' ];
$GLOBALS['NONCE_VALID'] = true;
$_POST = [ '_wpnonce' => 'valid', 'date' => $ov_date, 'slug' => 'roads' ];
$ov_denied = false;
try { $RA::handle_retry_topic(); } catch ( Throwable $t ) { $ov_denied = true; }
$ov_after_denied = $RA::get_run_state( $ov_date );
ri_check( '#524 manual override still requires the Daily Briefing capability', $ov_denied && 'failed' === ( $ov_after_denied['topics'][0]['status'] ?? '' ) && $RA::MAX_ATTEMPTS === (int) ( $ov_after_denied['topics'][0]['attempts'] ?? 0 ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['NONCE_VALID'] = false;
$ov_bad_nonce = false;
try { $RA::handle_retry_topic(); } catch ( Throwable $t ) { $ov_bad_nonce = true; }
$ov_after_nonce = $RA::get_run_state( $ov_date );
ri_check( '#524 manual override still requires the security code', $ov_bad_nonce && 'failed' === ( $ov_after_nonce['topics'][0]['status'] ?? '' ) && $RA::MAX_ATTEMPTS === (int) ( $ov_after_nonce['topics'][0]['attempts'] ?? 0 ) );
$GLOBALS['NONCE_VALID'] = true;
$queue_openai( [ $orch_ready, $article_json( 'Άρθρο μετά από manual override' ) ] );
$ov_redirect = '';
try { $RA::handle_retry_topic(); } catch ( Throwable $t ) { $ov_redirect = $t->getMessage(); }
$_POST = [];
$RA::step( $ov_date, 'roads' ); // #581: the queued step runs the override.
$ov_state = $RA::get_run_state( $ov_date );
$ov_rows  = $wpdb->tables[ PressHub_AI_Audit_Logger::get_table_name() ] ?? [];
$ov_audit = null;
foreach ( $ov_rows as $row ) {
    if ( 'research_articles_manual_override' === ( $row['event_type'] ?? '' ) ) {
        $ov_audit = $row;
    }
}
$ov_details = is_array( $ov_audit ) ? json_decode( (string) ( $ov_audit['details'] ?? '' ), true ) : [];
ri_check( '#524 Hub Retry failed topic retries a failed topic at MAX_ATTEMPTS and the count becomes 4', 0 === strpos( $ov_redirect, 'wp_safe_redirect:' ) && 'done' === ( $ov_state['topics'][0]['status'] ?? '' ) && ( $RA::MAX_ATTEMPTS + 1 ) === (int) ( $ov_state['topics'][0]['attempts'] ?? 0 ) && (int) $ov_post === (int) ( $ov_state['topics'][0]['post_id'] ?? 0 ) && 1 === count( $GLOBALS['POSTS_STORE'] ) );
ri_check( '#524 each manual override is audited with date, topic and attempts before', is_array( $ov_audit ) && 'roads' === (string) ( $ov_audit['entity_id'] ?? '' ) && $ov_date === (string) ( $ov_details['date'] ?? '' ) && 'roads' === (string) ( $ov_details['topic'] ?? '' ) && $RA::MAX_ATTEMPTS === (int) ( $ov_details['attempts_before'] ?? -1 ) );
foreach ( [ 'done', 'held', 'dropped' ] as $terminal_status ) {
    $reset_world();
    $term_date = '2026-12-23';
    $RA::save_run_state( $term_date, [ 'date' => $term_date, 'status' => 'done', 'step' => 'draft', 'topics' => [ array_merge( $topic, [ 'status' => $terminal_status, 'post_id' => 0, 'attempts' => $RA::MAX_ATTEMPTS, 'error' => '' ] ) ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
    $GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
    $GLOBALS['NONCE_VALID'] = true;
    $_POST = [ '_wpnonce' => 'valid', 'date' => $term_date, 'slug' => 'roads' ];
    $term_redirect = '';
    try { $RA::handle_retry_topic(); } catch ( Throwable $t ) { $term_redirect = $t->getMessage(); }
    $_POST = [];
    $term_state = $RA::get_run_state( $term_date );
    $term_rows  = $wpdb->tables[ PressHub_AI_Audit_Logger::get_table_name() ] ?? [];
    $term_overrides = 0;
    foreach ( $term_rows as $row ) {
        if ( 'research_articles_manual_override' === ( $row['event_type'] ?? '' ) ) {
            $term_overrides++;
        }
    }
    ri_check( "#524 finished topic ({$terminal_status}) is still refused by manual retry", 0 === strpos( $term_redirect, 'wp_safe_redirect:' ) && $terminal_status === ( $term_state['topics'][0]['status'] ?? '' ) && $RA::MAX_ATTEMPTS === (int) ( $term_state['topics'][0]['attempts'] ?? 0 ) && 0 === count( $GLOBALS['RT_REQUESTS'] ) && 0 === $term_overrides );
}

// #527: a draft missing a source language still finishes; the warning is
// recorded on the article, shown with check results/approval hand-off and logged.
$reset_world();
PressHub_AI_Journalist_History::create_table();
$warn_date = '2026-12-22';
$warn_pack = $pack;
$warn_pack['sources'][0]['language'] = 'en';
$warn_pack['sources'][1]['language'] = 'tr';
$warn_pack['sources'][2] = [ 'ref' => 'web:3', 'kind' => 'web', 'source_type' => 'web_search', 'title' => 'Ελληνική πηγή', 'url' => 'https://news.example/el', 'date' => '2026-12-19', 'content' => 'Ελληνικό κείμενο τρίτης πηγής.', 'citable' => true, 'language' => 'el' ];
$warn_pack['verified_sources'][0]['language'] = 'en';
$warn_pack['verified_sources'][1]['language'] = 'tr';
$warn_pack['verified_sources'][2] = [ 'ref' => 'web:3', 'url' => 'https://news.example/el', 'title' => 'Ελληνική πηγή', 'date' => '2026-12-19', 'source_type' => 'web_search', 'kind' => 'web', 'language' => 'el' ];
$GLOBALS['RT_PACK'] = $warn_pack;
$warn_log_file = sys_get_temp_dir() . '/presshub-ri-warn-' . uniqid() . '.log';
file_put_contents( $warn_log_file, '' );
PressHub_AI_Logger::set_log_file_path( $warn_log_file );
$seed_state( $warn_date );
$queue_openai( [ $orch_ready, $article_json( 'Άρθρο χωρίς ελληνική πηγή' ) ] );
$warn_step = $RA::step( $warn_date );
$warn_post = (int) ( $warn_step['topics'][0]['post_id'] ?? 0 );
$warn_meta = (array) get_post_meta( $warn_post, '_presshub_research_article_warnings', true );
$warn_log  = (string) @file_get_contents( $warn_log_file );
PressHub_AI_Logger::set_log_file_path( null );
@unlink( $warn_log_file );
ri_check( '#527 a draft citing no Greek source still finishes with a warning on the article naming el', is_array( $warn_step ) && 'done' === ( $warn_step['topics'][0]['status'] ?? '' ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $warn_post ]['post_status'] ?? '' ) && false !== strpos( implode( ' ', $warn_meta ), 'missing el' ) );
$warn_hist = PressHub_AI_Journalist_History::versions( $warn_post );
$warn_checks = [];
foreach ( $warn_hist as $hv ) {
    $hd = is_array( $hv['data'] ?? null ) ? $hv['data'] : [];
    if ( ! empty( $hd['checks'] ) ) {
        $warn_checks = $hd['checks'];
    }
}
$warn_sources_check = [];
foreach ( $warn_checks as $wc ) {
    if ( 'sources' === ( $wc['name'] ?? '' ) ) {
        $warn_sources_check = $wc;
    }
}
ri_check( '#527 check results carry the warning and the log records it', ! empty( $warn_sources_check['passed'] ) && false !== strpos( implode( ' ', (array) ( $warn_sources_check['warnings'] ?? [] ) ), 'missing el' ) && false !== strpos( $warn_log, '[WARNING]' ) && false !== strpos( $warn_log, 'missing el' ) );
$warn_pkg = PressHub_AI_Journalist_Approval::approval_package( $warn_post );
ri_check( '#527 approval hand-off carries the warning naming el', isset( $warn_pkg['warnings'] ) && false !== strpos( implode( ' ', (array) $warn_pkg['warnings'] ), 'missing el' ) );
$warn_card = ri_render_ra_page( [ 'post_id' => (int) $warn_post, 'tab' => 'review' ] );
ri_check( '#527 workbench review tab shows the warning naming el', false !== strpos( $warn_card, 'The draft cites no verified source in each language it was given: missing el.' ) );
$GLOBALS['RT_PACK'] = $pack;

// ---------------------------------------------------------------------
// 9b. #502 slice B: run-side wiring for ANSWER/CONTINUE/WRITE NOW/STOP.
// ---------------------------------------------------------------------
$Q  = 'PressHub_AI_Journalist_Questions';
$QO = 'PressHub_AI_Research_Orchestrator';
$H2 = 'PressHub_AI_Journalist_History';
$Q::register_hooks();
$H2::create_table();
$seed_waiting_question = static function ( string $d, int $post_id, string $reason, string $code, array $over = [] ) use ( $Q, $RA, $topic, $date ): array {
    $notice = [ 'code' => $code, 'message' => 'Stopped.', 'details' => [], 'post_id' => $post_id, 'date' => $d, 'round' => 1, 'article_turns' => 8, 'round_turns' => 8, 'cost_article_usd' => 0.1, 'cost_day_usd' => 0.1, 'limits' => [ 'max_turns_per_article' => 8, 'max_turns_per_round' => 8, 'round_max_searches' => 2 ], 'created_at' => gmdate( 'Y-m-d H:i:s' ) ];
    $q = $Q::ask( [ 'post_id' => $post_id, 'work_key' => $d . ':' . $over['topic_key'] . $post_id, 'date' => $d, 'topic_key' => $over['topic_key'], 'question' => 'Q ' . $reason, 'reason' => $reason, 'blocking' => false, 'state' => [ 'orchestrator_notice' => $notice ] ] );
    $t = array_merge( $topic, [ 'slug' => $over['topic_key'], 'topic_key' => $over['topic_key'], 'status' => 'waiting_question', 'post_id' => $post_id, 'question_id' => (int) $q['id'], 'path' => 'orchestrator', 'round' => 1, 'attempts' => 1, 'error' => '', 'next_at' => 0 ] );
    $RA::save_run_state( $d, [ 'date' => $d, 'status' => 'running', 'step' => 'draft', 'topics' => [ $t ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
    return $q;
};
// Free-text answer reaches the resumed orchestrator view.
$reset_world();
$ans_date = '2026-12-21';
$seed_state( $ans_date );
$ans_post = $RA::ensure_working_post( $ans_date, $topic );
$sync_posts();
$ans_q = $seed_waiting_question( $ans_date, (int) $ans_post, 'stuck_or_unsure', 'stuck_or_unsure', [ 'topic_key' => 'roads' ] );
$ans_mark = $Q::respond( (int) $ans_q['id'], 'Use the official table value 42.', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'answer' ] );
$queue_openai( [ $orch_ready, $article_json( 'Free text guidance article' ) ] );
$ans_step = $RA::step( $ans_date );
$ans_bodies = '';
foreach ( $GLOBALS['RT_REQUESTS'] as $rq ) { $ans_bodies .= wp_json_encode( $rq['args'], JSON_UNESCAPED_UNICODE ); }
ri_check( '#502 B answered free-text guidance is passed into the resumed orchestrator view and the run finishes', ! is_wp_error( $ans_mark ) && ! is_wp_error( $ans_step ) && 'done' === ( $ans_step['topics'][0]['status'] ?? '' ) && false !== strpos( $ans_bodies, 'Use the official table value 42.' ) && false !== strpos( $ans_bodies, 'human_answers' ) );
// #623: answering a non-limit question at 8/8 round turns grants bounded headroom and resumes with the answer.
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 2, 'presshub_ai_research_orchestrator_max_turns_per_article' => 20, 'presshub_ai_research_orchestrator_max_turns_per_round' => 8 ] );
$hq_date = '2026-12-21';
$seed_state( $hq_date );
$hq_post = $RA::ensure_working_post( $hq_date, $topic );
$sync_posts();
update_post_meta( (int) $hq_post, $QO::USAGE_META, [ 'article_turns' => 8, 'round' => 1, 'round_turns' => 8, 'round_searches' => 0, 'extra_turns' => 0, 'extra_round_turns' => 0, 'cost_article_usd' => 0.1 ] );
$hq_q = $seed_waiting_question( $hq_date, (int) $hq_post, 'review_blocking_findings', 'review_blocking_findings', [ 'topic_key' => 'roads' ] );
$hq_mark = $Q::respond( (int) $hq_q['id'], 'Use the official table value 42.', false, '', 9 );
$queue_openai( [ $orch_ready, $article_json( 'Headroom article' ) ] );
$hq_step = $RA::step( $hq_date );
$hq_usage = $QO::usage( (int) $hq_post, $hq_date, 1 );
$hq_bodies = '';
foreach ( $GLOBALS['RT_REQUESTS'] as $rq ) { $hq_bodies .= wp_json_encode( $rq['args'], JSON_UNESCAPED_UNICODE ); }
$hq_audit = wp_json_encode( $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] ?? [] );
ri_check( '#623 answering a non-limit question at 8/8 grants headroom, applies the answer and finishes', ! is_wp_error( $hq_mark ) && ! is_wp_error( $hq_step ) && 'done' === ( $hq_step['topics'][0]['status'] ?? '' ) && false !== strpos( $hq_bodies, 'Use the official table value 42.' ) && 0 === (int) ( $hq_usage['extra_turns'] ?? -1 ) && 8 === (int) ( $hq_usage['extra_round_turns'] ?? 0 ) && 9 === (int) ( $hq_usage['round_turns'] ?? 0 ) && 9 === (int) ( $hq_usage['article_turns'] ?? 0 ) );
ri_check( '#623 answer headroom grant is logged in the audit trail', false !== strpos( $hq_audit, 'answered_question_headroom' ) && false !== strpos( $hq_audit, 'review_blocking_findings' ) );
// WRITE NOW forces exactly one writer call and no orchestrator decision call, even at/above the turn limit.
$reset_world( [ 'presshub_ai_research_orchestrator_max_turns_per_article' => 8, 'presshub_ai_research_orchestrator_max_turns_per_round' => 8 ] );
$wn_date = '2026-12-22';
$wn_post = $RA::ensure_working_post( $wn_date, $topic );
$sync_posts();
update_post_meta( (int) $wn_post, $QO::USAGE_META, [ 'article_turns' => 8, 'round' => 1, 'round_turns' => 8, 'round_searches' => 2, 'extra_turns' => 0, 'cost_article_usd' => 0.1 ] );
$wn_q = $seed_waiting_question( $wn_date, (int) $wn_post, 'stuck_or_unsure', 'stuck_or_unsure', [ 'topic_key' => 'roads' ] );
$wn_mark = $Q::respond( (int) $wn_q['id'], 'WRITE NOW', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'write_now' ] );
$fc_wn = wp_json_encode( [ 'summary' => 'Verified.', 'ledger' => [] ] );
$lr_wn = wp_json_encode( [ 'risk' => 'low', 'has_allegation' => false, 'right_of_reply_status' => 'not_applicable', 'summary' => 'OK.', 'recommend_human_review' => false, 'findings' => [] ] );
$queue_openai( [ $article_json( 'Write now article' ), $fc_wn, $lr_wn ] );
$wn_step = $RA::step( $wn_date );
$wn_usage = $QO::usage( (int) $wn_post, $wn_date, 1 );
ri_check( '#502 B WRITE NOW at/above the turn limit runs writer and required reviews with no orchestrator decision and finishes', ! is_wp_error( $wn_mark ) && ! is_wp_error( $wn_step ) && 'done' === ( $wn_step['topics'][0]['status'] ?? '' ) && 3 === count( $GLOBALS['RT_REQUESTS'] ) && 'Write now article' === ( $GLOBALS['POSTS_STORE'][ (int) $wn_post ]['post_title'] ?? '' ) && 10 === (int) ( $wn_usage['article_turns'] ?? -1 ) && 10 === (int) ( $wn_usage['round_turns'] ?? -1 ) );
// WRITE NOW still respects cost ceilings and makes no writer call.
$reset_world( [ 'presshub_ai_research_max_cost_per_article' => 0.1, 'presshub_ai_journalist_team_max_human_questions' => 1 ] );
$wcost_date = '2026-12-23';
$wcost_post = $RA::ensure_working_post( $wcost_date, $topic );
$sync_posts();
update_post_meta( (int) $wcost_post, $QO::USAGE_META, [ 'article_turns' => 2, 'round' => 1, 'round_turns' => 1, 'round_searches' => 0, 'extra_turns' => 0, 'cost_article_usd' => 5.0 ] );
$wcost_q = $Q::ask( [ 'post_id' => (int) $wcost_post, 'work_key' => $wcost_date . ':roads', 'date' => $wcost_date, 'topic_key' => 'roads', 'question' => 'Cost?', 'reason' => 'max_cost_per_article', 'blocking' => false, 'state' => [ 'orchestrator_notice' => [ 'code' => 'max_cost_per_article', 'message' => 'Cost', 'details' => [], 'post_id' => (int) $wcost_post, 'date' => $wcost_date, 'round' => 1, 'article_turns' => 2, 'round_turns' => 1, 'cost_article_usd' => 5, 'cost_day_usd' => 5, 'limits' => [], 'created_at' => gmdate( 'Y-m-d H:i:s' ) ] ] ] );
$RA::save_run_state( $wcost_date, [ 'date' => $wcost_date, 'status' => 'running', 'step' => 'draft', 'topics' => [ array_merge( $topic, [ 'status' => 'pending', 'post_id' => (int) $wcost_post, 'resume_action' => 'write_now', 'round' => 1, 'question_id' => (int) $wcost_q['id'] ] ) ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
$wcost_step = $RA::step( $wcost_date );
ri_check( '#502 B WRITE NOW respects cost ceilings (no writer call, topic stops/disables question)', is_array( $wcost_step ) && 0 === count( $GLOBALS['RT_REQUESTS'] ) && 'done' !== ( $wcost_step['topics'][0]['status'] ?? '' ) );
// CONTINUE runs the next round at the raised article allowance with round counters reset.
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 2, 'presshub_ai_research_orchestrator_max_turns_per_article' => 8, 'presshub_ai_research_orchestrator_max_turns_per_round' => 8 ] );
$cont_date = '2026-12-24';
$cont_post = $RA::ensure_working_post( $cont_date, $topic );
$sync_posts();
update_post_meta( (int) $cont_post, $QO::USAGE_META, [ 'article_turns' => 8, 'round' => 1, 'round_turns' => 8, 'round_searches' => 2, 'extra_turns' => 0, 'cost_article_usd' => 0.1 ] );
$cont_q = $Q::ask( [ 'post_id' => (int) $cont_post, 'work_key' => $cont_date . ':roads', 'date' => $cont_date, 'topic_key' => 'roads', 'question' => 'Continue?', 'reason' => 'max_turns_per_round', 'blocking' => false, 'state' => [ 'orchestrator_notice' => [ 'code' => 'max_turns_per_round', 'message' => 'Limit', 'details' => [], 'post_id' => (int) $cont_post, 'date' => $cont_date, 'round' => 1, 'article_turns' => 8, 'round_turns' => 8, 'cost_article_usd' => 0.1, 'cost_day_usd' => 0.1, 'limits' => [ 'max_turns_per_article' => 8, 'max_turns_per_round' => 8, 'round_max_searches' => 2 ], 'created_at' => gmdate( 'Y-m-d H:i:s' ) ] ] ] );
$RA::save_run_state( $cont_date, [ 'date' => $cont_date, 'status' => 'running', 'step' => 'draft', 'topics' => [ array_merge( $topic, [ 'status' => 'waiting_question', 'post_id' => (int) $cont_post, 'question_id' => (int) $cont_q['id'], 'path' => 'orchestrator', 'round' => 1, 'attempts' => 1 ] ) ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
$cont_mark = $Q::respond( (int) $cont_q['id'], 'CONTINUE', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'continue' ] );
$cont_before = $QO::usage( (int) $cont_post, $cont_date, 2 );
$queue_openai( [ $orch_ready, $article_json( 'Continue article' ) ] );
$cont_step = $RA::step( $cont_date );
$cont_after = $QO::usage( (int) $cont_post, $cont_date, 2 );
$cont_hist = $H2::history( (int) $cont_post );
$rounds_seen = array_column( array_filter( $cont_hist, static function ( $h ) { return 'decision' === ( $h['kind'] ?? '' ); } ), 'round' );
ri_check( '#502 B CONTINUE raises the article allowance, resets round counters, uses topic round and finishes', ! is_wp_error( $cont_mark ) && ! is_wp_error( $cont_step ) && 'done' === ( $cont_step['topics'][0]['status'] ?? '' ) && 8 === (int) $cont_before['extra_turns'] && 8 === (int) $cont_after['extra_turns'] && 2 === (int) $cont_after['round'] && 9 === (int) $cont_after['article_turns'] && 1 === (int) $cont_after['round_turns'] && in_array( 2, array_map( 'intval', $rounds_seen ), true ) );
$cont_hub = $RA::render_orchestrator_rounds( (int) $cont_post, $cont_date );
ri_check( '#502 B Hub usage lines after CONTINUE show the persisted round and effective article limit', false !== strpos( $cont_hub, 'turns 9/16 on this article, 1/8 in the round' ) );
// STOP drops the run with no further orchestrator/writer calls.
$reset_world();
$stop_date = '2026-12-25';
$stop_post = $RA::ensure_working_post( $stop_date, $topic );
$sync_posts();
$stop_q = $seed_waiting_question( $stop_date, (int) $stop_post, 'stuck_or_unsure', 'stuck_or_unsure', [ 'topic_key' => 'roads' ] );
$stop_mark = $Q::respond( (int) $stop_q['id'], '', true, 'STOP: drop this topic', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'stop' ] );
$stop_step = $RA::step( $stop_date );
ri_check( '#502 B STOP leaves a terminal dropped topic and triggers no further model call', ! is_wp_error( $stop_mark ) && ! is_wp_error( $stop_step ) && 'dropped' === ( $stop_step['topics'][0]['status'] ?? '' ) && 'done' === ( $stop_step['status'] ?? '' ) && 0 === count( $GLOBALS['RT_REQUESTS'] ) );
// Manual retry clears stale extra_turns and a later turn-limit escalation asks again.
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 2 ] );
$retry2_date = '2026-12-26';
$retry2_post = $RA::ensure_working_post( $retry2_date, $topic );
$sync_posts();
update_post_meta( (int) $retry2_post, $QO::USAGE_META, [ 'article_turns' => 9, 'round' => 2, 'round_turns' => 3, 'round_searches' => 2, 'extra_turns' => 8, 'cost_article_usd' => 0.2 ] );
$RA::save_run_state( $retry2_date, [ 'date' => $retry2_date, 'status' => 'partial', 'step' => 'draft', 'topics' => [ array_merge( $topic, [ 'status' => 'failed', 'post_id' => (int) $retry2_post, 'attempts' => 0, 'round' => 2, 'error' => 'failed' ] ) ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
$queue_openai( [ $orch_ready, $article_json( 'Retry clears budget' ) ] );
$retry2 = $RA::retry_topic( $retry2_date, 'roads' );
$retry2_usage = $QO::usage( (int) $retry2_post, $retry2_date, 1 );
ri_check( '#502 B manual retry starts without stale extra_turns and finishes', is_array( $retry2 ) && 'done' === ( $retry2['topics'][0]['status'] ?? '' ) && 0 === (int) $retry2_usage['extra_turns'] && 1 === (int) $retry2_usage['round'] && 1 === (int) $retry2_usage['round_turns'] && 0 === (int) $retry2_usage['round_searches'] && 10 === (int) $retry2_usage['article_turns'] );

// A later turn-limit escalation after CONTINUE asks again while under max questions, and stops without a new question at the cap.
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 2 ] );
$late_date = '2026-12-27';
$seed_state( $late_date );
$late_post = $RA::ensure_working_post( $late_date, $topic );
$sync_posts();
update_post_meta( (int) $late_post, $QO::USAGE_META, [ 'article_turns' => 8, 'round' => 1, 'round_turns' => 8, 'round_searches' => 2, 'extra_turns' => 0, 'cost_article_usd' => 0.1 ] );
$GLOBALS['RT_REQUESTS'] = [];
$late_step1 = $RA::step( $late_date );
$late_q1_pending = $Q::get_pending( (int) $late_post );
$late_q1 = (int) ( $late_q1_pending[0]['id'] ?? 0 );
ri_check( '#502 B turn-limit escalation waits with a question and no model call', is_array( $late_step1 ) && 'waiting_question' === ( $late_step1['topics'][0]['status'] ?? '' ) && $late_q1 > 0 && 0 === count( $GLOBALS['RT_REQUESTS'] ) );
$late_cont = $Q::respond( $late_q1, 'CONTINUE', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'continue' ] );
update_post_meta( (int) $late_post, $QO::USAGE_META, [ 'article_turns' => 16, 'round' => 2, 'round_turns' => 8, 'round_searches' => 2, 'extra_turns' => 8, 'cost_article_usd' => 0.1 ] );
$late_step2 = $RA::step( $late_date );
$late_q2_pending = $Q::get_pending( (int) $late_post );
$late_q2 = (int) ( $late_q2_pending[0]['id'] ?? 0 );
ri_check( '#502 B later turn-limit escalation asks again (new question) while under max_human_questions', ! is_wp_error( $late_cont ) && is_array( $late_step2 ) && 'waiting_question' === ( $late_step2['topics'][0]['status'] ?? '' ) && $late_q2 > 0 && $late_q2 !== $late_q1 && 0 === count( $GLOBALS['RT_REQUESTS'] ) );
$late_stop = $Q::respond( $late_q2, '', true, 'STOP: drop this topic', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'stop' ] );
// At max_human_questions the next turn-limit escalation stops/fails loudly without a new question.
$reset_world( [
    'presshub_ai_journalist_team_max_human_questions' => 1,
    'presshub_ai_research_orchestrator_max_turns_per_article' => 8,
    'presshub_ai_research_orchestrator_max_turns_per_round' => 8,
] );
$cap_date = '2026-12-28';
$seed_state( $cap_date );
$cap_post = $RA::ensure_working_post( $cap_date, $topic );
$sync_posts();
update_post_meta( (int) $cap_post, $QO::USAGE_META, [ 'article_turns' => 8, 'round' => 1, 'round_turns' => 8, 'round_searches' => 2, 'extra_turns' => 0, 'cost_article_usd' => 0.1 ] );
$GLOBALS['RT_REQUESTS'] = [];
$cap_step1 = $RA::step( $cap_date );
$cap_pending = $Q::get_pending( (int) $cap_post );
$cap_q1 = (int) ( $cap_pending[0]['id'] ?? 0 );
ri_check( '#502 B at max_human_questions=1 the first turn-limit escalation asks one question', is_array( $cap_step1 ) && 'waiting_question' === ( $cap_step1['topics'][0]['status'] ?? '' ) && $cap_q1 > 0 && 0 === count( $GLOBALS['RT_REQUESTS'] ) );
$cap_cont = $Q::respond( $cap_q1, 'CONTINUE', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'continue' ] );
update_post_meta( (int) $cap_post, $QO::USAGE_META, [ 'article_turns' => 16, 'round' => 2, 'round_turns' => 8, 'round_searches' => 2, 'extra_turns' => 8, 'cost_article_usd' => 0.1 ] );
$GLOBALS['RT_REQUESTS'] = [];
$cap_step2 = $RA::step( $cap_date );
$cap_pending2 = $Q::get_pending( (int) $cap_post );
$cap_rows = $Q::get_for_post( (int) $cap_post );
ri_check( '#502 B max-questions guidance allows another escalation question after the first is answered', ! is_wp_error( $cap_cont ) && is_array( $cap_step2 ) && 'waiting_question' === ( $cap_step2['topics'][0]['status'] ?? '' ) && 1 === count( $cap_pending2 ) && 2 === count( $cap_rows ) && 0 === count( $GLOBALS['RT_REQUESTS'] ) );

// ---------------------------------------------------------------------
// 10. Pruning: active approval marker keeps run state; terminal state pruned.
// ---------------------------------------------------------------------
$reset_world();
$old_date = '2026-12-01';
$seed_state( $old_date );
$queue_openai( [ $orch_ready, $article_json( 'Παλιό άρθρο' ) ] );
$RA::step( $old_date );
$old_post = (int) ( $RA::get_run_state( $old_date )['topics'][0]['post_id'] ?? 0 );
update_post_meta( $old_post, '_presshub_journalist_team_state', 'awaiting_approval' );
$removed = $RA::prune( '2026-12-20' );
ri_check( 'active approval marker run state is not pruned and marker stays', null !== $RA::get_run_state( $old_date ) && 'awaiting_approval' === get_post_meta( $old_post, '_presshub_journalist_team_state', true ) );
update_option( 'presshub_ai_journalist_team_enabled', 0 );
ri_check( 'retired team switch no longer closes an active approval marker', 'awaiting_approval' === get_post_meta( $old_post, '_presshub_journalist_team_state', true ) );
// An editor publishing the Pending post updates its marker to published.
update_post_meta( $old_post, '_presshub_journalist_team_state', 'fallback' );
do_action( 'transition_post_status', 'publish', 'pending', (object) [ 'ID' => $old_post, 'post_type' => 'post' ] );
ri_check( 'manual publish moves the post marker to published', 'published' === get_post_meta( $old_post, '_presshub_journalist_team_state', true ) );
// Terminal marker run state older than 7 days is pruned, post marker kept.
update_post_meta( $old_post, '_presshub_journalist_team_state', 'finalised' );
$removed = $RA::prune( '2026-12-20' );
ri_check( 'terminal run state pruned after 7 days while post marker stays', null === $RA::get_run_state( $old_date ) && 'finalised' === get_post_meta( $old_post, '_presshub_journalist_team_state', true ) && $removed >= 1 );

// ---------------------------------------------------------------------
// 11. Uninstall removes research run state/locks/team markers, keeps posts.
// ---------------------------------------------------------------------
$child = sys_get_temp_dir() . '/presshub-ri-uninstall-' . uniqid() . '.php';
$stubs = __DIR__ . '/wordpress-stubs.php';
$uninstall = dirname( __DIR__ ) . '/uninstall.php';
$code = '<?php define("WP_UNINSTALL_PLUGIN", "presshub-ai-editor/presshub-ai-editor.php");'
    . 'if (!function_exists("get_users")) { function get_users($a=[]) { return []; } }'
    . 'require ' . var_export( $stubs, true ) . ';'
    . '$GLOBALS["OPTIONS_STORE"] = ["presshub_ai_research_articles_runs" => ["2026-12-20"], "presshub_ai_research_articles_run_2026-12-20" => ["x" => 1], "presshub_ai_research_articles_lock" => ["x" => 1], "presshub_ai_research_articles_posts" => ["x" => 1], "unrelated" => "keep"];'
    . 'require ' . var_export( $uninstall, true ) . ';'
    . 'echo (isset($GLOBALS["OPTIONS_STORE"]["presshub_ai_research_articles_runs"]) || isset($GLOBALS["OPTIONS_STORE"]["presshub_ai_research_articles_run_2026-12-20"]) || isset($GLOBALS["OPTIONS_STORE"]["presshub_ai_research_articles_lock"]) || isset($GLOBALS["OPTIONS_STORE"]["presshub_ai_research_articles_posts"]) ? "STILL_THERE" : "GONE") . "|" . (isset($GLOBALS["OPTIONS_STORE"]["unrelated"]) ? "KEEP" : "LOST");';
file_put_contents( $child, $code );
$child_out = [];
$child_rc  = 0;
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $child ) . ' 2>&1', $child_out, $child_rc );
@unlink( $child );
ri_check( 'uninstall removes research run/lock/index options and keeps unrelated', 0 === $child_rc && false !== strpos( implode( "\n", $child_out ), 'GONE|KEEP' ) );

// ---------------------------------------------------------------------
// 12. Email-commissioned editor topic: propagates instructions & preserves morning start_run().
// ---------------------------------------------------------------------
$reset_world();
$ed_date = '2026-12-29';
$ed_q = $RA::enqueue_editor_topic( [
    'title'        => 'Renewable grid upgrades in Cyprus',
    'instructions' => 'Focus on storage costs and regulator decisions in 2026.',
    'approver_id'  => 9,
    'date'         => $ed_date,
    'message_id'   => '<ed-topic-1@example.test>',
    'via'          => 'email',
] );
$sync_posts();
$ed_post = (int) ( $ed_q['post_id'] ?? 0 );
$ed_state_before = $RA::get_run_state( $ed_date );
$queue_openai( [ $orch_ready, $article_json( 'Renewable grid upgrades' ) ] );
$ed_step = $RA::step( $ed_date );
$ed_orch_req_json = wp_json_encode( $GLOBALS['RT_REQUESTS'][0] ?? [] );
$ed_writer_req_json = wp_json_encode( $GLOBALS['RT_REQUESTS'][1] ?? [] );
ri_check( 'enqueue_editor_topic runs orchestrator and writer with editor_instructions as guidance', is_array( $ed_q ) && $ed_post > 0 && false === ( $ed_state_before['morning_selected'] ?? true ) && is_array( $ed_step ) && 'done' === ( $ed_step['topics'][0]['status'] ?? '' ) && false !== strpos( $ed_orch_req_json, 'storage costs' ) && false !== strpos( $ed_writer_req_json, 'storage costs' ) );

// Pre-morning editor topic does not suppress start_run() from appending daily morning topics.
$reset_world();
$pm_date = '2026-12-30';
$pm_q = $RA::enqueue_editor_topic( [
    'title'        => 'Early editor commission',
    'instructions' => 'Cover early morning policy news.',
    'approver_id'  => 9,
    'date'         => $pm_date,
    'message_id'   => '<pm-ed-1@example.test>',
    'via'          => 'email',
] );
$pm_selector_json = wp_json_encode( [
    'topics' => [
        array_merge( $topic, [ 'slug' => 'morning-topic-1', 'topic_key' => 'morning-topic-1', 'title' => 'Morning Topic One' ] ),
    ],
    'reason' => 'Selected',
], JSON_UNESCAPED_UNICODE );
$queue_openai( [ $pm_selector_json ] );
$pm_started = $RA::start_run( $pm_date );
$pm_slugs = is_array( $pm_started ) ? array_column( (array) ( $pm_started['topics'] ?? [] ), 'slug' ) : [];
ri_check( 'pre-morning editor topic does not prevent start_run from selecting morning topics', is_array( $pm_q ) && is_array( $pm_started ) && true === ( $pm_started['morning_selected'] ?? false ) && in_array( 'early-editor-commission', $pm_slugs, true ) && in_array( 'morning-topic-1', $pm_slugs, true ) );

// 13. v2.143.48: Unanswered turn-limit and cost-limit timeouts stop the topic cleanly instead of looping hourly.
foreach ( [ 'max_turns_per_round', 'max_cost_per_article' ] as $lim_code ) {
    $reset_world();
    $lim_date = '2026-12-31';
    $lim_post = $RA::ensure_working_post( $lim_date, $topic );
    $sync_posts();
    $lim_q = $seed_waiting_question( $lim_date, (int) $lim_post, $lim_code, $lim_code, [ 'topic_key' => 'roads' ] );
    $lim_qid = (int) ( $lim_q['id'] ?? 0 );
    $GLOBALS['RT_REQUESTS'] = [];
    $GLOBALS['SENT_EMAILS'] = [];
    $handled = $Q::handle_timeout( $lim_qid );
    $lim_after_run = $RA::get_run_state( $lim_date );
    $lim_pending_after = $Q::get_pending( (int) $lim_post );
    ri_check(
        "limit timeout ({$lim_code}) marks topic failed with no re-run, no new question, and no alert email",
        true === $handled
            && 'failed' === ( $lim_after_run['topics'][0]['status'] ?? '' )
            && false !== strpos( (string) ( $lim_after_run['topics'][0]['error'] ?? '' ), $lim_code )
            && 'failed' === ( $lim_after_run['status'] ?? '' )
            && 0 === count( $lim_pending_after )
            && 0 === count( $GLOBALS['RT_REQUESTS'] )
            && 0 === count( $GLOBALS['SENT_EMAILS'] )
    );
}

// ---------------------------------------------------------------------
// 14. v2.143.52: Run-state save safety, idempotent run_topic(), drifted limit timeouts.
// ---------------------------------------------------------------------
$ri_log_file = sys_get_temp_dir() . '/presshub-ri-log-' . uniqid() . '.log';
PressHub_AI_Logger::set_log_file_path( $ri_log_file );

// 14a. save_run_state() strips evidence_pack while preserving source_stats.
$reset_world();
$sv_date = '2026-12-15';
$sv_ok = $RA::save_run_state( $sv_date, [
    'date'       => $sv_date,
    'status'     => 'running',
    'step'       => 'draft',
    'topics'     => [ array_merge( $topic, [ 'status' => 'pending', 'evidence_pack' => $pack ] ) ],
    'attempts'   => 0,
    'started_at' => time(),
    'next_at'    => 0,
    'error'      => '',
] );
$sv_loaded = $RA::get_run_state( $sv_date );
ri_check(
    'v2.143.52 save_run_state strips evidence_pack while preserving source_stats',
    true === $sv_ok
        && is_array( $sv_loaded )
        && ! isset( $sv_loaded['topics'][0]['evidence_pack'] )
        && ! empty( $sv_loaded['topics'][0]['source_stats'] )
);

// 14b. save_run_state() retries once with lossless 4-byte UTF-8 encoding (including non-emoji chars when wp_encode_emoji() exists).
$em_child = sys_get_temp_dir() . '/presshub-ri-emoji-' . uniqid() . '.php';
$em_log   = sys_get_temp_dir() . '/presshub-ri-emoji-' . uniqid() . '.log';
$em_code  = '<?php
$GLOBALS["OPTIONS_STORE"] = [];
$GLOBALS["EMOJI_ATTEMPTS"] = 0;
function wp_encode_emoji( $content ) {
    return str_replace( "\xF0\x9F\x92\xA1", "&#x1f4a1;", (string) $content );
}
function update_option( $key, $value, $autoload = null ) {
    if ( 0 === strpos( (string) $key, "presshub_ai_research_articles_run_" ) ) {
        $GLOBALS["EMOJI_ATTEMPTS"]++;
        if ( 1 === preg_match( "/[\\xF0-\\xF7][\\x80-\\xBF]{3}/", serialize( $value ) ) ) {
            $GLOBALS["wpdb"]->last_error = "WordPress database error: Processing the value for the following field failed: option_value.";
            return false;
        }
    }
    $GLOBALS["OPTIONS_STORE"][ $key ] = $value;
    return true;
}
require ' . var_export( __DIR__ . '/wordpress-stubs.php', true ) . ';
require ' . var_export( dirname( __DIR__ ) . '/includes/class-logger.php', true ) . ';
require ' . var_export( dirname( __DIR__ ) . '/includes/class-research-articles.php', true ) . ';
PressHub_AI_Logger::set_log_file_path( ' . var_export( $em_log, true ) . ' );
$ok = PressHub_AI_Research_Articles::save_run_state( "2026-12-16", [
    "date" => "2026-12-16",
    "status" => "running",
    "topics" => [ [ "slug" => "emoji-topic", "title" => "News \xF0\x9F\x92\xA1 \xF0\x9D\x97\x95 update", "status" => "pending" ] ],
] );
$saved = PressHub_AI_Research_Articles::get_run_state( "2026-12-16" );
$title = (string) ( $saved["topics"][0]["title"] ?? "" );
$log   = file_exists( ' . var_export( $em_log, true ) . ' ) ? (string) file_get_contents( ' . var_export( $em_log, true ) . ' ) : "";
echo ( $ok ? "OK" : "FAIL" ) . "|" . $GLOBALS["EMOJI_ATTEMPTS"] . "|" . ( false !== stripos( $title, "&#x1f4a1;" ) ? "ENC" : "NOENC" ) . "|" . ( false !== stripos( $title, "&#x1d5d5;" ) ? "MATH" : "NOMATH" ) . "|" . ( 0 === preg_match( "/[\\xF0-\\xF7][\\x80-\\xBF]{3}/", $title ) ? "CLEAN" : "RAW" ) . "|" . ( false !== strpos( $log, "WARNING" ) ? "WARN" : "NOWARN" );
';
file_put_contents( $em_child, $em_code );
$em_out = [];
$em_rc  = 0;
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $em_child ) . ' 2>&1', $em_out, $em_rc );
@unlink( $em_child );
@unlink( $em_log );
ri_check(
    'v2.143.52 save_run_state retries with lossless 4-byte UTF-8 encoding (emojis and non-emoji chars even with wp_encode_emoji)',
    0 === $em_rc && false !== strpos( implode( "\n", $em_out ), 'OK|2|ENC|MATH|CLEAN|WARN' )
);

// 14c. Persistent save_run_state() failure returns false, logs ERROR, and step() does not reschedule STEP_HOOK.
$reset_world();
$fl_date = '2026-12-17';
$topic2  = array_merge( $topic, [ 'slug' => 'energy', 'topic_key' => 'energy', 'story_key' => 'energy', 'title' => 'Ενέργεια' ] );
$RA::save_run_state( $fl_date, [
    'date'       => $fl_date,
    'status'     => 'running',
    'step'       => 'draft',
    'topics'     => [ array_merge( $topic, [ 'status' => 'pending' ] ), array_merge( $topic2, [ 'status' => 'pending' ] ) ],
    'attempts'   => 0,
    'started_at' => time(),
    'next_at'    => 0,
    'error'      => '',
] );
$queue_openai( [ $orch_ready, $article_json( 'Save fail test' ) ] );
$GLOBALS['UPDATE_OPTION_FAIL_KEYS'] = [ $RA::RUN_PREFIX . $fl_date ];
$GLOBALS['SCHEDULED_EVENTS'] = [];
$fl_step = $RA::step( $fl_date );
$GLOBALS['UPDATE_OPTION_FAIL_KEYS'] = [];
$fl_step_hooks = array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) use ( $RA ) { return $RA::STEP_HOOK === ( $e['hook'] ?? '' ); } );
$fl_log = file_exists( $ri_log_file ) ? (string) file_get_contents( $ri_log_file ) : '';
ri_check(
    'v2.143.52 step halts without rescheduling STEP_HOOK when save_run_state fails',
    is_wp_error( $fl_step )
        && 'research_save_state_failed' === $fl_step->get_error_code()
        && 0 === count( $fl_step_hooks )
        && false !== strpos( $fl_log, 'Failed to save research articles run state.' )
        && false !== strpos( $fl_log, 'not rescheduling STEP_HOOK' )
);

// 14d. run_topic() reconciles already-awaiting_approval post without re-running or resending emails, and cancels stale pending question.
$reset_world();
$rc_date = '2026-12-18';
$rc_post = (int) $RA::ensure_working_post( $rc_date, $topic );
$sync_posts();
update_post_meta( $rc_post, $RA::META_STATE, 'awaiting_approval' );
update_post_meta( $rc_post, PressHub_AI_Journalist_Approval::META_APPROVAL, [ 'approval_state' => 'awaiting_approval', 'round' => 2 ] );
$rc_q = $Q::ask( [ 'post_id' => $rc_post, 'work_key' => $rc_date . ':roads', 'date' => $rc_date, 'topic_key' => 'roads', 'question' => 'Stale?', 'reason' => 'max_turns_per_round', 'blocking' => false ] );
$rc_qid = (int) ( $rc_q['id'] ?? 0 );
$GLOBALS['RT_PACK_CALLS'] = 0;
$GLOBALS['RT_REQUESTS']   = [];
$GLOBALS['SENT_EMAILS']   = [];
$rc_res = $RA::run_topic( $rc_date, array_merge( $topic, [ 'status' => 'pending', 'post_id' => $rc_post, 'evidence_pack' => $pack ] ) );
$rc_q_after = $Q::get_question( $rc_qid );
ri_check(
    'v2.143.52 run_topic reconciles awaiting_approval post without rebuilding evidence, calling models, or emailing, and cancels stale question',
    is_array( $rc_res )
        && 'done' === ( $rc_res['status'] ?? '' )
        && 'awaiting_approval' === ( $rc_res['approval_state'] ?? '' )
        && 2 === (int) ( $rc_res['approval_round'] ?? 0 )
        && ! isset( $rc_res['evidence_pack'] )
        && 0 === $GLOBALS['RT_PACK_CALLS']
        && 0 === count( $GLOBALS['RT_REQUESTS'] )
        && 0 === count( $GLOBALS['SENT_EMAILS'] )
        && 'cancelled' === (string) ( $rc_q_after['status'] ?? '' )
);

// 14e. run_topic() reconciles already-held post without re-running.
$reset_world();
$rh_date = '2026-12-19';
$rh_post = (int) $RA::ensure_working_post( $rh_date, $topic );
$sync_posts();
update_post_meta( $rh_post, $RA::META_STATE, $RA::STATE_HELD );
$GLOBALS['RT_PACK_CALLS'] = 0;
$GLOBALS['RT_REQUESTS']   = [];
$rh_res = $RA::run_topic( $rh_date, array_merge( $topic, [ 'status' => 'pending', 'post_id' => $rh_post, 'evidence_pack' => $pack ] ) );
ri_check(
    'v2.143.52 run_topic reconciles held post without rebuilding evidence or calling models',
    is_array( $rh_res )
        && 'held' === ( $rh_res['status'] ?? '' )
        && ! isset( $rh_res['evidence_pack'] )
        && 0 === $GLOBALS['RT_PACK_CALLS']
        && 0 === count( $GLOBALS['RT_REQUESTS'] )
);

// 14f. on_question_timeout() stops a drifted pending topic on max_turns_per_round (and reconciles to done if already awaiting_approval).
$reset_world();
$dp_date = '2026-12-20';
$dp_post = (int) $RA::ensure_working_post( $dp_date, $topic );
$sync_posts();
$dp_q = $Q::ask( [ 'post_id' => $dp_post, 'work_key' => $dp_date . ':roads', 'date' => $dp_date, 'topic_key' => 'roads', 'question' => 'Drifted limit?', 'reason' => 'max_turns_per_round', 'blocking' => false ] );
$RA::save_run_state( $dp_date, [
    'date'       => $dp_date,
    'status'     => 'running',
    'step'       => 'draft',
    'topics'     => [ array_merge( $topic, [ 'status' => 'pending', 'post_id' => $dp_post, 'question_id' => 0 ] ) ],
    'attempts'   => 0,
    'started_at' => time(),
    'next_at'    => 0,
    'error'      => '',
] );
$GLOBALS['RT_REQUESTS'] = [];
$GLOBALS['SENT_EMAILS'] = [];
$dp_handled = $Q::handle_timeout( (int) ( $dp_q['id'] ?? 0 ) );
$dp_after   = $RA::get_run_state( $dp_date );
ri_check(
    'v2.143.52 on_question_timeout stops drifted pending topic on max_turns_per_round timeout',
    true === $dp_handled
        && 'failed' === ( $dp_after['topics'][0]['status'] ?? '' )
        && 'failed' === ( $dp_after['status'] ?? '' )
        && 0 === count( $GLOBALS['RT_REQUESTS'] )
        && 0 === count( $GLOBALS['SENT_EMAILS'] )
);

$reset_world();
$da_date = '2026-12-21';
$da_post = (int) $RA::ensure_working_post( $da_date, $topic );
$sync_posts();
update_post_meta( $da_post, $RA::META_STATE, 'awaiting_approval' );
$da_q = $Q::ask( [ 'post_id' => $da_post, 'work_key' => $da_date . ':roads', 'date' => $da_date, 'topic_key' => 'roads', 'question' => 'Drifted awaiting?', 'reason' => 'max_turns_per_round', 'blocking' => false ] );
$RA::save_run_state( $da_date, [
    'date'       => $da_date,
    'status'     => 'running',
    'step'       => 'draft',
    'topics'     => [ array_merge( $topic, [ 'status' => 'pending', 'post_id' => $da_post, 'question_id' => 0 ] ) ],
    'attempts'   => 0,
    'started_at' => time(),
    'next_at'    => 0,
    'error'      => '',
] );
$GLOBALS['RT_REQUESTS'] = [];
$GLOBALS['SENT_EMAILS'] = [];
$da_handled = $Q::handle_timeout( (int) ( $da_q['id'] ?? 0 ) );
$da_after   = $RA::get_run_state( $da_date );
ri_check(
    'v2.143.52 on_question_timeout reconciles drifted pending topic to done when working post is already awaiting_approval',
    true === $da_handled
        && 'done' === ( $da_after['topics'][0]['status'] ?? '' )
        && 'done' === ( $da_after['status'] ?? '' )
        && 0 === count( $GLOBALS['RT_REQUESTS'] )
        && 0 === count( $GLOBALS['SENT_EMAILS'] )
);

// 14g. run_topic() rehydrates evidence_pack from PressHub_AI_Journalist_History::latest_evidence_pack() on resume and retry.
$count_work_requests = static function ( int $post_id ): int {
    $n = 0;
    foreach ( PressHub_AI_Journalist_History::history( $post_id ) as $row ) {
        if ( 'work_request' === (string) ( $row['kind'] ?? '' ) ) {
            $n++;
        }
    }
    return $n;
};

// 14g-1: Resume after question answer rehydrates evidence pack without calling build_evidence() or duplicating work_request.
$reset_world( [
    'presshub_ai_research_orchestrator_max_turns_per_article' => 8,
    'presshub_ai_research_orchestrator_max_turns_per_round'   => 8,
    'presshub_ai_journalist_team_max_human_questions'         => 2,
] );
PressHub_AI_Journalist_History::create_table();
PressHub_AI_Journalist_Questions::create_table();
$rhg1_date = '2026-12-23';
$seed_state( $rhg1_date );
$rhg1_post = (int) $RA::ensure_working_post( $rhg1_date, $topic );
$sync_posts();
update_post_meta( $rhg1_post, $QO::USAGE_META, [ 'article_turns' => 8, 'round' => 1, 'round_turns' => 8, 'round_searches' => 2, 'extra_turns' => 0, 'cost_article_usd' => 0.1 ] );
$rhg1_step1 = $RA::step( $rhg1_date );
$rhg1_pending = $Q::get_pending( $rhg1_post );
$rhg1_qid = (int) ( $rhg1_pending[0]['id'] ?? 0 );
$rhg1_wr1 = $count_work_requests( $rhg1_post );
ri_check(
    'v2.143.52 resume setup builds evidence once and persists work_request without embedding evidence_pack in run state',
    is_array( $rhg1_step1 )
        && 'waiting_question' === ( $rhg1_step1['topics'][0]['status'] ?? '' )
        && ! isset( $rhg1_step1['topics'][0]['evidence_pack'] )
        && 1 === $GLOBALS['RT_PACK_CALLS']
        && 1 === $rhg1_wr1
        && $rhg1_qid > 0
);
$Q::respond( $rhg1_qid, 'CONTINUE', false, '', 9, [ 'strict' => true, 'via' => 'email', 'action' => 'continue' ] );
$GLOBALS['RT_PACK_CALLS'] = 0;
$queue_openai( [ $orch_ready, $article_json( 'Resumed rehydrated' ) ] );
$rhg1_step2 = $RA::step( $rhg1_date );
$rhg1_wr2 = $count_work_requests( $rhg1_post );
ri_check(
    'v2.143.52 resuming after CONTINUE rehydrates latest_evidence_pack without rebuilding evidence or duplicating work_request',
    is_array( $rhg1_step2 )
        && 'done' === ( $rhg1_step2['topics'][0]['status'] ?? '' )
        && 0 === $GLOBALS['RT_PACK_CALLS']
        && 1 === $rhg1_wr2
        && false !== strpos( (string) get_post( $rhg1_post )->post_content, 'https://news.example/a' )
);

// 14g-2: retry_topic() rehydrates evidence pack without calling build_evidence() or duplicating work_request.
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 0 ] );
PressHub_AI_Journalist_History::create_table();
PressHub_AI_Journalist_Questions::create_table();
$rhg2_date = '2026-12-24';
$seed_state( $rhg2_date );
$rhg2_post = (int) $RA::ensure_working_post( $rhg2_date, $topic );
$sync_posts();
PressHub_AI_Journalist_Questions::ask( [ 'post_id' => $rhg2_post, 'work_key' => $rhg2_date . ':roads', 'date' => $rhg2_date, 'topic_key' => 'roads', 'question' => 'Pending question;', 'reason' => 'Pending', 'blocking' => false, 'skip_email' => true ] );
$queue_openai( [ 'bad json 1', 'bad json 2' ] );
$rhg2_step1 = $RA::step( $rhg2_date );
$rhg2_wr1 = $count_work_requests( $rhg2_post );
ri_check(
    'v2.143.52 retry setup fails cleanly with one evidence build and one work_request row',
    is_array( $rhg2_step1 )
        && 'failed' === ( $rhg2_step1['topics'][0]['status'] ?? '' )
        && 1 === $GLOBALS['RT_PACK_CALLS']
        && 1 === $rhg2_wr1
);
$GLOBALS['RT_PACK_CALLS'] = 0;
$sync_posts();
$queue_openai( [ $orch_ready, $article_json( 'Retried rehydrated' ) ] );
$rhg2_retry = $RA::retry_topic( $rhg2_date, 'roads' );
$rhg2_wr2 = $count_work_requests( $rhg2_post );
ri_check(
    'v2.143.52 retry_topic rehydrates latest_evidence_pack without rebuilding evidence or duplicating work_request',
    is_array( $rhg2_retry )
        && 'done' === ( $rhg2_retry['topics'][0]['status'] ?? '' )
        && 0 === $GLOBALS['RT_PACK_CALLS']
        && 1 === $rhg2_wr2
);

// 14h. Save-failure circuit-breaker transient stops hourly handle_tick() loops on draft posts without starving other topics.
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 0, 'presshub_ai_research_articles_enabled' => 1 ] );
$cb_date = $RA::today();
$seed_state( $cb_date );
$queue_openai( [ 'not json one', 'not json two' ] );
$GLOBALS['UPDATE_OPTION_FAIL_KEYS'] = [ $RA::RUN_PREFIX . $cb_date ];
$cb_step1 = $RA::step( $cb_date );
$GLOBALS['UPDATE_OPTION_FAIL_KEYS'] = [];
$cb_posts = $RA::find_working_posts( $cb_date, 'roads' );
$cb_post  = (int) ( $cb_posts[0] ?? 0 );
ri_check(
    'v2.143.52 persistent save failure on draft topic returns research_save_state_failed and leaves post in draft',
    is_wp_error( $cb_step1 )
        && 'research_save_state_failed' === $cb_step1->get_error_code()
        && $cb_post > 0
        && 'draft' === (string) get_post_meta( $cb_post, $RA::META_STATE, true )
);
$GLOBALS['RT_REQUESTS']   = [];
$GLOBALS['RT_PACK_CALLS'] = 0;
$RA::handle_tick();
ri_check(
    'v2.143.52 hourly handle_tick skips topic halted by save-failure circuit-breaker transient',
    0 === count( $GLOBALS['RT_REQUESTS'] ) && 0 === $GLOBALS['RT_PACK_CALLS']
);
$cb_step2 = $RA::step( $cb_date );
ri_check(
    'v2.143.52 step returns research_save_state_halted when only halted pending topic remains',
    is_wp_error( $cb_step2 )
        && 'research_save_state_halted' === $cb_step2->get_error_code()
        && 0 === count( $GLOBALS['RT_REQUESTS'] )
);
$cb_card = ri_render_ra_page( [ 'date' => $cb_date ] );
ri_check(
    'v2.143.52 Research articles list shows Halted after a save failure status and inline Retry button for halted pending topic',
    false !== strpos( $cb_card, 'data-status="save_state_halted"' )
        && false !== strpos( $cb_card, 'Halted after a save failure' )
        && false !== strpos( $cb_card, 'presshub-research-retry' )
        && false !== strpos( $cb_card, 'name="action" value="' . $RA::RETRY_ACTION . '"' )
        && false !== strpos( $cb_card, 'name="slug" value="roads"' )
);
$cb_topic2 = array_merge( $topic, [ 'slug' => 'energy', 'topic_key' => 'energy', 'story_key' => 'energy', 'title' => 'Ενέργεια' ] );
$cb_state  = $RA::get_run_state( $cb_date );
$cb_state['topics'][] = array_merge( $cb_topic2, [ 'status' => 'pending', 'post_id' => 0, 'error' => '', 'attempts' => 0, 'next_at' => 0, 'path' => '', 'fallback' => false, 'generation_record_ids' => [] ] );
$RA::save_run_state( $cb_date, $cb_state );
$GLOBALS['SCHEDULED_EVENTS'] = [];
$queue_openai( [ $orch_ready, $article_json( 'Energy unstarved' ) ] );
$RA::handle_tick();
$cb_after_tick = $RA::get_run_state( $cb_date );
$cb_hooks = array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) use ( $RA ) { return $RA::STEP_HOOK === ( $e['hook'] ?? '' ); } );
ri_check(
    'v2.143.52 halted topic does not starve another pending topic and does not reschedule STEP_HOOK',
    'pending' === ( $cb_after_tick['topics'][0]['status'] ?? '' )
        && 'done' === ( $cb_after_tick['topics'][1]['status'] ?? '' )
        && 0 === count( $cb_hooks )
);
$queue_openai( [ $orch_ready, $article_json( 'Roads manually retried' ) ] );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['NONCE_VALID']       = true;
$_POST                        = [ '_wpnonce' => 'valid', 'date' => $cb_date, 'slug' => 'roads' ];
$cb_redirect                  = '';
$GLOBALS['SCHEDULED_EVENTS']  = [];
try { $RA::handle_retry_topic(); } catch ( Throwable $t ) { $cb_redirect = $t->getMessage(); }
$_POST = [];
$cb_queued = $RA::get_run_state( $cb_date );
$cb_queued_hooks = array_filter( $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) use ( $RA, $cb_date ) { return $RA::STEP_HOOK === ( $e['hook'] ?? '' ) && [ $cb_date, 'roads' ] === ( $e['args'] ?? [] ); } );
$RA::handle_step( $cb_date, 'roads' );
$cb_retried = $RA::get_run_state( $cb_date );
ri_check(
    'v2.143.52 Hub handle_retry_topic clears the save-failure breaker, queues the halted topic, and the queued step completes it',
    0 === strpos( $cb_redirect, 'wp_safe_redirect:' )
        && 'pending' === ( $cb_queued['topics'][0]['status'] ?? '' )
        && ! empty( $cb_queued_hooks )
        && 'done' === ( $cb_retried['topics'][0]['status'] ?? '' )
);

@unlink( $ri_log_file );
// ---------------------------------------------------------------------
// 15. Research review fixes (#578–#583).
// ---------------------------------------------------------------------
$ri_audit_events = static function ( string $event ) use ( &$wpdb ): array {
    $out = [];
    foreach ( (array) ( $wpdb->tables[ PressHub_AI_Audit_Logger::get_table_name() ] ?? [] ) as $row ) {
        if ( $event === ( $row['event_type'] ?? '' ) ) {
            $out[] = json_decode( (string) ( $row['details'] ?? '' ), true ) ?: [];
        }
    }
    return $out;
};

// #578: changes saved while a topic runs (an answer, a new editor topic) survive the end of step().
$reset_world();
$lu_date = '2026-12-29';
$lu_b    = array_merge( $topic, [ 'slug' => 'water', 'topic_key' => 'water', 'story_key' => 'water', 'title' => 'Νερό', 'status' => 'waiting_question', 'post_id' => 0, 'attempts' => 1, 'next_at' => 0, 'question_id' => 77 ] );
$seed_state( $lu_date );
$lu_state = $RA::get_run_state( $lu_date );
$lu_state['topics'][] = $lu_b;
$RA::save_run_state( $lu_date, $lu_state );
$lu_mutate = static function ( $override, $d, $t ) use ( $RA, $lu_date ) {
    if ( $lu_date === $d && 'roads' === ( $t['slug'] ?? '' ) ) {
        $st = $RA::get_run_state( $lu_date );
        $st['topics'][1]['status']             = 'pending';
        $st['topics'][1]['resume_question_id'] = 77;
        $st['topics'][1]['next_at']            = time() + 3600; // keep it from running in this test
        $st['topics'][] = [ 'slug' => 'editor-new', 'topic_key' => 'editor-new', 'title' => 'Νέο από email', 'status' => 'pending', 'post_id' => 0, 'attempts' => 0, 'next_at' => time() + 3600, 'source' => 'editor_email', 'message_id' => '<m1@x>' ];
        $RA::save_run_state( $lu_date, $st );
    }
    return $override;
};
add_filter( 'presshub_ai_research_articles_evidence_pack', $lu_mutate, 1, 3 );
$queue_openai( [ $orch_ready, $article_json( 'Δρόμοι' ) ] );
$lu_step = $RA::step( $lu_date, 'roads' );
remove_filter( 'presshub_ai_research_articles_evidence_pack', $lu_mutate, 1 );
$lu_after = $RA::get_run_state( $lu_date );
$lu_slugs = array_column( (array) ( $lu_after['topics'] ?? [] ), 'status', 'slug' );
ri_check( '#578 an answer and a new editor topic saved during run_topic() survive the save at the end of step()', ! is_wp_error( $lu_step ) && 'done' === ( $lu_slugs['roads'] ?? '' ) && 'pending' === ( $lu_slugs['water'] ?? '' ) && 'pending' === ( $lu_slugs['editor-new'] ?? '' ) && 77 === (int) ( $lu_after['topics'][1]['resume_question_id'] ?? 0 ) );
ri_check( '#578 the post lock is released by its owner after the step', '' === (string) get_option( $RA::post_lock_option( $lu_date, 'roads' ), '' ) );
// A lock taken over by another worker is not released by the first one.
$RA::acquire_post_lock( $lu_date, 'water', 1 );
$GLOBALS['OPTIONS_STORE'][ $RA::post_lock_option( $lu_date, 'water' ) ] = ( time() + 600 ) . '|someone-else';
$RA::release_post_lock( $lu_date, 'water' );
ri_check( '#578 release_post_lock() leaves another worker\'s lock in place', ( time() + 600 ) . '|someone-else' === (string) get_option( $RA::post_lock_option( $lu_date, 'water' ), '' ) );

// #579: automatic runs stop at MAX_ATTEMPTS; a lock clash is not counted as an attempt.
$reset_world();
$ma_date = '2026-12-29';
$seed_state( $ma_date, [ 'attempts' => $RA::MAX_ATTEMPTS ] );
$ma_step = $RA::step( $ma_date );
ri_check( '#579 a pending topic at MAX_ATTEMPTS is failed without any AI call', is_array( $ma_step ) && 'failed' === ( $ma_step['topics'][0]['status'] ?? '' ) && 0 === count( $GLOBALS['RT_REQUESTS'] ) );
$reset_world();
$seed_state( $ma_date, [ 'attempts' => $RA::MAX_ATTEMPTS, 'resume_action' => 'answer' ] );
$ma_human = $RA::step( $ma_date );
ri_check( '#579 a resume after an editor answer is not blocked by the automatic attempt limit', is_array( $ma_human ) && ( $RA::MAX_ATTEMPTS + 1 ) === (int) ( $ma_human['topics'][0]['attempts'] ?? 0 ) && false === strpos( (string) ( $ma_human['topics'][0]['error'] ?? '' ), 'automatic attempts' ) );
$reset_world();
$seed_state( $ma_date, [ 'attempts' => 1 ] );
update_option( $RA::post_lock_option( $ma_date, 'roads' ), time() + 600, false );
$RA::step( $ma_date );
ri_check( '#579 a lock clash keeps the attempt count and the topic pending', 1 === (int) ( $RA::get_run_state( $ma_date )['topics'][0]['attempts'] ?? 0 ) && 'pending' === ( $RA::get_run_state( $ma_date )['topics'][0]['status'] ?? '' ) );
// A deferred topic (next_at in the future) is not run.
$reset_world();
$seed_state( $ma_date, [ 'next_at' => time() + 600 ] );
$RA::step( $ma_date );
ri_check( '#579 a topic in its retry backoff is not run', 0 === count( $GLOBALS['RT_REQUESTS'] ) && 'pending' === ( $RA::get_run_state( $ma_date )['topics'][0]['status'] ?? '' ) );
// The watchdog skips old dates and does nothing while the feature is off.
$reset_world( [ 'presshub_ai_research_articles_enabled' => 1 ] );
$seed_state( '2026-01-02' );
$RA::handle_tick();
ri_check( '#579 the watchdog does not step a run older than its window', 0 === count( $GLOBALS['RT_REQUESTS'] ) && 'pending' === ( $RA::get_run_state( '2026-01-02' )['topics'][0]['status'] ?? '' ) );
$reset_world( [ 'presshub_ai_research_articles_enabled' => 0 ] );
$seed_state( $RA::today() );
$RA::handle_tick();
$RA::handle_step( $RA::today() );
ri_check( '#582 with research articles off the watchdog and the queued step run nothing', 0 === count( $GLOBALS['RT_REQUESTS'] ) && 'pending' === ( $RA::get_run_state( $RA::today() )['topics'][0]['status'] ?? '' ) );

// #580: the per-request cost ledger and an additive day total.
$cl_mark = PressHub_AI_Token_Logger::request_cost_mark();
PressHub_AI_Token_Logger::log_llm_request( 'research_orchestrator', 'openai', 'gpt-4o', 100000, 20000, 10 );
ri_check( '#580 calls logged by this request are priced in its own ledger', PressHub_AI_Token_Logger::request_cost_since( $cl_mark ) > 0 && 0.0 === PressHub_AI_Token_Logger::request_cost_since( PressHub_AI_Token_Logger::request_cost_mark() ) );
$reset_world();
PressHub_AI_Research_Orchestrator::record_cost( 501, '2026-12-29', 1.0 );
PressHub_AI_Research_Orchestrator::record_cost( 502, '2026-12-29', 2.0 );
PressHub_AI_Research_Orchestrator::grant_extra_turns( 501, '2026-12-29', 1 ); // saves 501's usage again
ri_check( '#580 two articles add to the same day total and a later save does not overwrite it', 3.0 === (float) ( PressHub_AI_Research_Orchestrator::usage( 501, '2026-12-29', 1 )['cost_day_usd'] ?? 0 ) && 1.0 === (float) ( PressHub_AI_Research_Orchestrator::usage( 501, '2026-12-29', 1 )['cost_article_usd'] ?? 0 ) );

// #583: a failed topic in a partial run alerts the approvers (or records why it could not).
$reset_world( [ 'presshub_ai_journalist_team_max_human_questions' => 0 ] );
$pr_date = '2026-12-29';
$seed_state( $pr_date );
$pr_state = $RA::get_run_state( $pr_date );
$pr_state['topics'][] = array_merge( $topic, [ 'slug' => 'water', 'topic_key' => 'water', 'story_key' => 'water', 'title' => 'Νερό', 'status' => 'done', 'post_id' => 0, 'attempts' => 1 ] );
$RA::save_run_state( $pr_date, $pr_state );
$queue_openai( [ 'bad one', 'bad two' ] );
$pr_step = $RA::step( $pr_date );
$pr_alerts = array_merge( $ri_audit_events( 'research_topic_failed_emailed' ), $ri_audit_events( 'research_approver_alert_no_recipient' ) );
ri_check( '#583 a failed topic in a partial run sends a per-topic approver alert', is_array( $pr_step ) && 'partial' === ( $pr_step['status'] ?? '' ) && ! empty( array_filter( $pr_alerts, static function ( $d ) { return 'roads' === ( $d['slug'] ?? '' ); } ) ) );

// ---------------------------------------------------------------------
// 16. Second review of #586: lock clash keeps a Hub Retry override, prune
// reads the new lock format, the atomic SQL lock path and the atomic day cost.
// ---------------------------------------------------------------------
$reset_world();
$lc_date = '2026-12-29';
$seed_state( $lc_date, [ 'attempts' => $RA::MAX_ATTEMPTS, 'manual_override' => true ] );
update_option( $RA::post_lock_option( $lc_date, 'roads' ), ( time() + 600 ) . '|someone-else', false );
$lc_res   = $RA::step( $lc_date, 'roads' );
$lc_topic = $RA::get_run_state( $lc_date )['topics'][0] ?? [];
ri_check( '#579 a post-lock clash keeps the Hub Retry override and the attempt count', is_wp_error( $lc_res ) && 'research_post_locked' === $lc_res->get_error_code() && ! empty( $lc_topic['manual_override'] ) && $RA::MAX_ATTEMPTS === (int) ( $lc_topic['attempts'] ?? 0 ) && 'pending' === ( $lc_topic['status'] ?? '' ) );

$reset_world();
update_option( 'presshub_ai_research_articles_lock', ( time() - 5 ) . '|old-run', false );
$RA::prune( $RA::today() );
$pr_gone = false === get_option( 'presshub_ai_research_articles_lock', false );
update_option( 'presshub_ai_research_articles_lock', ( time() + 600 ) . '|live-run', false );
$RA::prune( $RA::today() );
ri_check( '#578 prune() removes an expired "expires|token" run lock and keeps a live one', $pr_gone && false !== get_option( 'presshub_ai_research_articles_lock', false ) );

// A small options table that understands the lock and day-cost SQL.
$make_options_wpdb = static function () {
    return new class() {
        public $options = 'wp_options';
        public $prefix  = 'wp_';
        public $rows    = [];
        public $sql     = [];
        /** @var callable|null runs once before the next UPDATE (a concurrent writer) */
        public $before_update = null;
        public function prepare( $query, ...$args ) {
            $i = 0;
            return preg_replace_callback( '/%[sd]/', function ( $m ) use ( $args, &$i ) {
                $v = $args[ $i++ ] ?? '';
                return '%d' === $m[0] ? (string) (int) $v : "'" . str_replace( "'", "\\'", (string) $v ) . "'";
            }, $query );
        }
        private static function vals( string $sql ): array {
            preg_match_all( "/'((?:[^'\\\\]|\\\\.)*)'/", $sql, $m );
            return array_map( static function ( $v ) { return str_replace( "\\'", "'", $v ); }, $m[1] );
        }
        public function query( $sql ) {
            $this->sql[] = $sql;
            $v = self::vals( $sql );
            if ( 0 === stripos( $sql, 'INSERT IGNORE' ) ) {
                if ( isset( $this->rows[ $v[0] ] ) ) { return 0; }
                $this->rows[ $v[0] ] = $v[1];
                return 1;
            }
            if ( 0 === stripos( $sql, 'UPDATE' ) ) {
                if ( is_callable( $this->before_update ) ) { $cb = $this->before_update; $this->before_update = null; $cb( $this ); }
                if ( isset( $this->rows[ $v[1] ] ) && $this->rows[ $v[1] ] === $v[2] ) { $this->rows[ $v[1] ] = $v[0]; return 1; }
                return 0;
            }
            if ( 0 === stripos( $sql, 'DELETE' ) ) {
                if ( isset( $this->rows[ $v[0] ] ) && $this->rows[ $v[0] ] === $v[1] ) { unset( $this->rows[ $v[0] ] ); return 1; }
                return 0;
            }
            return 0;
        }
        public function get_var( $sql ) {
            $this->sql[] = $sql;
            $v = self::vals( $sql );
            return $this->rows[ $v[0] ] ?? null;
        }
    };
};
$saved_wpdb = $GLOBALS['wpdb'];
$fw = $make_options_wpdb();
$GLOBALS['wpdb'] = $fw;
$lk_opt  = $RA::post_lock_option( $lc_date, 'db-lock' );
$lk_a    = $RA::acquire_post_lock( $lc_date, 'db-lock' );
$lk_b    = $RA::acquire_post_lock( $lc_date, 'db-lock' );
$lk_sql  = implode( "\n", $fw->sql );
ri_check( '#578 DB path: the first claim is an INSERT IGNORE and a second claim of a live lock is refused', true === $lk_a && is_wp_error( $lk_b ) && 'research_post_locked' === $lk_b->get_error_code() && false !== stripos( $lk_sql, 'INSERT IGNORE INTO `wp_options`' ) && isset( $fw->rows[ $lk_opt ] ) );
$lk_before = $fw->rows[ $lk_opt ];
list( , $lk_tok ) = explode( '|', $lk_before, 2 );
$RA::refresh_held_locks();
list( $lk_exp_after ) = explode( '|', $fw->rows[ $lk_opt ], 2 );
ri_check( '#578 DB path: refresh_held_locks() extends a lock this request still owns', $lk_exp_after >= time() + $RA::POST_LOCK_TTL - 2 && false !== strpos( $fw->rows[ $lk_opt ], '|' . $lk_tok ) );
$fw->rows[ $lk_opt ] = ( time() + 900 ) . '|thief';
$RA::refresh_held_locks();
$RA::release_post_lock( $lc_date, 'db-lock' );
ri_check( '#578 DB path: a lock taken over by another worker is not refreshed or released by the first', ( time() + 900 ) . '|thief' === $fw->rows[ $lk_opt ] );
$fw->rows[ $lk_opt ] = ( time() - 10 ) . '|expired-owner';
$fw->sql = [];
$lk_take = $RA::acquire_post_lock( $lc_date, 'db-lock' );
$lk_take_sql = implode( "\n", $fw->sql );
$lk_mine = $fw->rows[ $lk_opt ];
$RA::release_post_lock( $lc_date, 'db-lock' );
ri_check( '#578 DB path: an expired lock is taken over by compare-and-swap UPDATE and released by an owner-checked DELETE', true === $lk_take && false !== stripos( $lk_take_sql, 'UPDATE `wp_options`' ) && false === strpos( $lk_mine, 'expired-owner' ) && ! isset( $fw->rows[ $lk_opt ] ) );

$fw->sql = [];
PressHub_AI_Research_Orchestrator::record_cost( 0, $lc_date, 1.5 );
$fw->before_update = static function ( $db ) use ( $lc_date ) {
    // Another request adds 2.0 between this request's read and its write.
    $d = unserialize( $db->rows['presshub_ai_research_orchestrator_day_costs'] );
    $d[ $lc_date ] = (float) $d[ $lc_date ] + 2.0;
    $db->rows['presshub_ai_research_orchestrator_day_costs'] = serialize( $d );
};
$dc_usage = PressHub_AI_Research_Orchestrator::record_cost( 0, $lc_date, 0.5 );
$dc_days  = unserialize( (string) ( $fw->rows['presshub_ai_research_orchestrator_day_costs'] ?? '' ) );
ri_check( '#580 DB path: the day cost is a compare-and-swap that keeps a concurrent request\'s spend', is_array( $dc_days ) && abs( 4.0 - (float) ( $dc_days[ $lc_date ] ?? 0 ) ) < 0.0001 && abs( 4.0 - (float) ( $dc_usage['cost_day_usd'] ?? 0 ) ) < 0.0001 );
$GLOBALS['wpdb'] = $saved_wpdb;

// ---------------------------------------------------------------------
// #636: multi-tick checkpointed initial topic via step() does not burn attempts.
// ---------------------------------------------------------------------
$reset_world( [
    'presshub_ai_research_articles_enabled'                 => 1,
    'presshub_ai_research_orchestrator_max_turns_per_round' => 8,
    'presshub_ai_research_orchestrator_max_turns_per_article' => 20,
] );
$cp_date = '2026-12-30';
$cp_topic = array_merge( $topic, [ 'slug' => 'cp-topic', 'topic_key' => 'cp-topic', 'status' => 'pending', 'attempts' => 0, 'evidence_pack' => $pack ] );
$RA::save_run_state( $cp_date, [ 'date' => $cp_date, 'status' => 'running', 'step' => 'draft', 'topics' => [ $cp_topic ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
$cp_pre_post = $RA::ensure_working_post( $cp_date, $cp_topic );
$sync_posts();
PressHub_AI_Journalist_History::record_work_request( (int) $cp_pre_post, PressHub_AI_Journalist_Research_Profile::work_request_from_evidence( $cp_date, $cp_topic, $pack, (int) $cp_pre_post, 'orchestrator' ), $pack );
$GLOBALS['SCHEDULED_EVENTS'] = [];
$cp_clock = 20000.0;
PressHub_AI_Research_Orchestrator::set_clock( static function () use ( &$cp_clock ) {
    return $cp_clock;
} );
$GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'][] = [ 'callback' => static function ( $tools ) use ( &$cp_clock ) {
    $tools['cp_wait'] = [
        'label'       => 'Checkpoint wait',
        'description' => 'Advances fake clock past 300s budget',
        'cost_class'  => 'deterministic',
        'required'    => [],
        'call'        => static function () use ( &$cp_clock ) {
            $cp_clock += 350.0;
            return [ 'ok' => true ];
        },
    ];
    return $tools;
}, 'priority' => 10, 'accepted_args' => 1 ];
$queue_openai( [ wp_json_encode( [ 'decision' => 'continue', 'reason' => 'wait once', 'assignment' => [ 'tool' => 'cp_wait', 'reason' => 'step', 'args' => [] ] ] ) ] );
$step_cp1 = $RA::step( $cp_date );
$cp_ev1   = array_values( array_filter( (array) $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) use ( $RA ) { return $RA::STEP_HOOK === ( $e['hook'] ?? '' ); } ) );
$cp_pid   = (int) ( $step_cp1['topics'][0]['post_id'] ?? 0 );
ri_check(
    '#636 step() tick 1 keeps topic pending, restores attempts=0, saves checkpoint, and schedules prefer_slug retry',
    is_array( $step_cp1 )
    && 'pending' === ( $step_cp1['topics'][0]['status'] ?? '' )
    && 0 === (int) ( $step_cp1['topics'][0]['attempts'] ?? -1 )
    && $cp_pid > 0
    && is_array( PressHub_AI_Research_Orchestrator::load_checkpoint( $cp_pid, 'topic:1' ) )
    && ! empty( array_filter( $cp_ev1, static function ( $e ) use ( $cp_date ) { return [ $cp_date, 'cp-topic' ] === ( $e['args'] ?? [] ); } ) )
);
PressHub_AI_Research_Orchestrator::set_clock( null );
$queue_openai( [ $orch_ready, $article_json( 'Μετά από checkpoint topic' ) ] );
$step_cp2 = $RA::step( $cp_date, 'cp-topic' );
unset( $GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'] );
ri_check(
    '#636 step() tick 2 resumes checkpointed topic, completes done, and clears checkpoint',
    is_array( $step_cp2 )
    && 'done' === ( $step_cp2['topics'][0]['status'] ?? '' )
    && null === PressHub_AI_Research_Orchestrator::load_checkpoint( $cp_pid )
);

// ---------------------------------------------------------------------
// #638: checkpoint resume past MAX_ATTEMPTS keeps the Hub Retry manual_override.
// ---------------------------------------------------------------------
$reset_world( [
    'presshub_ai_research_articles_enabled'                 => 1,
    'presshub_ai_research_orchestrator_max_turns_per_round' => 8,
    'presshub_ai_research_orchestrator_max_turns_per_article' => 20,
] );
$mo_date  = '2026-12-31';
$mo_topic = array_merge( $topic, [ 'slug' => 'mo-topic', 'topic_key' => 'mo-topic', 'story_key' => 'mo-topic', 'status' => 'pending', 'attempts' => $RA::MAX_ATTEMPTS, 'manual_override' => true, 'evidence_pack' => $pack ] );
$RA::save_run_state( $mo_date, [ 'date' => $mo_date, 'status' => 'running', 'step' => 'draft', 'topics' => [ $mo_topic ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
$mo_pid = $RA::ensure_working_post( $mo_date, $mo_topic );
$sync_posts();
PressHub_AI_Journalist_History::record_work_request( (int) $mo_pid, PressHub_AI_Journalist_Research_Profile::work_request_from_evidence( $mo_date, $mo_topic, $pack, (int) $mo_pid, 'orchestrator' ), $pack );
$GLOBALS['SCHEDULED_EVENTS'] = [];
$mo_clock = 30000.0;
PressHub_AI_Research_Orchestrator::set_clock( static function () use ( &$mo_clock ) {
    return $mo_clock;
} );
$GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'][] = [ 'callback' => static function ( $tools ) use ( &$mo_clock ) {
    $tools['mo_wait'] = [
        'label'       => 'Manual override checkpoint wait',
        'description' => 'Advances fake clock past 300s budget',
        'cost_class'  => 'deterministic',
        'required'    => [],
        'call'        => static function () use ( &$mo_clock ) {
            $mo_clock += 350.0;
            return [ 'ok' => true ];
        },
    ];
    return $tools;
}, 'priority' => 10, 'accepted_args' => 1 ];
$queue_openai( [ wp_json_encode( [ 'decision' => 'continue', 'reason' => 'wait once', 'assignment' => [ 'tool' => 'mo_wait', 'reason' => 'step', 'args' => [] ] ] ) ] );
$mo_tick1 = $RA::step( $mo_date, 'mo-topic' );
$mo_t1    = $mo_tick1['topics'][0] ?? [];
ri_check(
    '#638 Hub Retry override survives a checkpoint tick (attempts restored, manual_override kept)',
    is_array( $mo_tick1 )
    && 'pending' === ( $mo_t1['status'] ?? '' )
    && $RA::MAX_ATTEMPTS === (int) ( $mo_t1['attempts'] ?? -1 )
    && ! empty( $mo_t1['manual_override'] )
    && is_array( PressHub_AI_Research_Orchestrator::load_checkpoint( $mo_pid, 'topic:1' ) )
);
PressHub_AI_Research_Orchestrator::set_clock( null );
$queue_openai( [ $orch_ready, $article_json( 'Μετά από checkpoint override' ) ] );
$mo_tick2 = $RA::step( $mo_date, 'mo-topic' );
unset( $GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'] );
$mo_t2 = $mo_tick2['topics'][0] ?? [];
ri_check(
    '#638 checkpoint resume past MAX_ATTEMPTS completes the manual override topic',
    is_array( $mo_tick2 )
    && 'done' === ( $mo_t2['status'] ?? '' )
    && $RA::MAX_ATTEMPTS + 1 === (int) ( $mo_t2['attempts'] ?? -1 )
    && null === PressHub_AI_Research_Orchestrator::load_checkpoint( $mo_pid )
);

// ---------------------------------------------------------------------
// #638: a failed checkpoint reschedule is logged at WARNING with structured context.
// ---------------------------------------------------------------------
$reset_world( [
    'presshub_ai_research_articles_enabled'                 => 1,
    'presshub_ai_research_orchestrator_max_turns_per_round' => 8,
    'presshub_ai_research_orchestrator_max_turns_per_article' => 20,
] );
$rs_date    = '2027-01-02';
$rs_topic   = array_merge( $topic, [ 'slug' => 'cp-sched', 'topic_key' => 'cp-sched', 'story_key' => 'cp-sched', 'status' => 'pending', 'attempts' => 0, 'evidence_pack' => $pack ] );
$RA::save_run_state( $rs_date, [ 'date' => $rs_date, 'status' => 'running', 'step' => 'draft', 'topics' => [ $rs_topic ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
$rs_pid = $RA::ensure_working_post( $rs_date, $rs_topic );
$sync_posts();
PressHub_AI_Journalist_History::record_work_request( (int) $rs_pid, PressHub_AI_Journalist_Research_Profile::work_request_from_evidence( $rs_date, $rs_topic, $pack, (int) $rs_pid, 'orchestrator' ), $pack );
$rs_log_file = sys_get_temp_dir() . '/presshub-ri-sched-' . uniqid() . '.log';
file_put_contents( $rs_log_file, '' );
PressHub_AI_Logger::set_log_file_path( $rs_log_file );
$GLOBALS['SCHEDULED_EVENTS'] = [];
$rs_clock = 40000.0;
PressHub_AI_Research_Orchestrator::set_clock( static function () use ( &$rs_clock ) {
    return $rs_clock;
} );
$GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'][] = [ 'callback' => static function ( $tools ) use ( &$rs_clock ) {
    $tools['rs_wait'] = [
        'label'       => 'Reschedule checkpoint wait',
        'description' => 'Advances fake clock past 300s budget',
        'cost_class'  => 'deterministic',
        'required'    => [],
        'call'        => static function () use ( &$rs_clock ) {
            $rs_clock += 350.0;
            return [ 'ok' => true ];
        },
    ];
    return $tools;
}, 'priority' => 10, 'accepted_args' => 1 ];
$queue_openai( [ wp_json_encode( [ 'decision' => 'continue', 'reason' => 'wait once', 'assignment' => [ 'tool' => 'rs_wait', 'reason' => 'step', 'args' => [] ] ] ) ] );
$GLOBALS['SCHEDULE_SINGLE_EVENT_FAIL'] = true;
$rs_step = $RA::step( $rs_date, 'cp-sched' );
$GLOBALS['SCHEDULE_SINGLE_EVENT_FAIL'] = false;
PressHub_AI_Research_Orchestrator::set_clock( null );
unset( $GLOBALS['FILTERS']['presshub_ai_research_orchestrator_tools'] );
$rs_log      = (string) @file_get_contents( $rs_log_file );
PressHub_AI_Logger::set_log_file_path( null );
@unlink( $rs_log_file );
$rs_events = array_values( array_filter( (array) $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) use ( $RA, $rs_date ) { return $RA::STEP_HOOK === ( $e['hook'] ?? '' ) && [ $rs_date, 'cp-sched' ] === ( $e['args'] ?? [] ); } ) );
ri_check(
    '#638 failed checkpoint reschedule is checked and logged at WARNING with structured context',
    is_array( $rs_step )
    && 'pending' === ( $rs_step['topics'][0]['status'] ?? '' )
    && 0 === (int) ( $rs_step['topics'][0]['attempts'] ?? -1 )
    && is_array( PressHub_AI_Research_Orchestrator::load_checkpoint( $rs_pid, 'topic:1' ) )
    && [] === $rs_events
    && false !== strpos( $rs_log, '[WARNING]' )
    && false !== strpos( $rs_log, 'could not reschedule the checkpointed topic' )
    && false !== strpos( $rs_log, '"date":"' . $rs_date . '"' )
    && false !== strpos( $rs_log, '"slug":"cp-sched"' )
    && false !== strpos( $rs_log, '"hook":"' . $RA::STEP_HOOK . '"' )
);

if ( $failures > 0 ) {
    echo "ResearchIntegrationTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ResearchIntegrationTest: ALL {$checks} CHECKS PASSED\nOK\n";
