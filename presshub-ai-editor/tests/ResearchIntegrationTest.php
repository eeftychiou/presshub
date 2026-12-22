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
ri_check( 'single-writer class exists', class_exists( 'PressHub_AI_Research_Writer' ) );
if ( ! class_exists( 'PressHub_AI_Research_Articles' ) || ! class_exists( 'PressHub_AI_Research_Writer' ) ) {
    echo "ResearchIntegrationTest: {$checks} checks, {$failures} failed (new classes missing).\n";
    exit( 1 );
}

$RA = 'PressHub_AI_Research_Articles';
$RA::register_hooks();
$RW = 'PressHub_AI_Research_Writer';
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
$master = PressHub_Settings_Registry::all()['presshub_ai_journalist_team_enabled'] ?? null;
$fallback = PressHub_Settings_Registry::all()['presshub_ai_journalist_team_fallback_enabled'] ?? null;
ri_check( 'team master switch registered checkbox default off', is_array( $master ) && ! empty( $master['checkbox'] ) && 0 === $master['default'] && ! empty( $master['rendered'] ) );
ri_check( 'team fallback switch registered checkbox default on depends on master', is_array( $fallback ) && ! empty( $fallback['checkbox'] ) && 1 === $fallback['default'] && 'presshub_ai_journalist_team_enabled' === ( $fallback['depends_on'] ?? '' ) );
ri_check( 'settings getters default off/on', false === $S::get_journalist_team_enabled() && true === $S::get_journalist_team_fallback_enabled() );
$html = presshub_test_render_section( 'daily-briefing' );
ri_check( 'both switches rendered in Research articles', false !== strpos( $html, 'name="presshub_ai_journalist_team_enabled"' ) && false !== strpos( $html, 'name="presshub_ai_journalist_team_fallback_enabled"' ) );
ri_check( 'team master switch sits in Daily Briefing', 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_journalist_team_enabled' ) );

$writer_asset_file = dirname( __DIR__ ) . '/assets/prompts/research/article_writer.txt';
ri_check( 'single-writer prompt asset exists', is_readable( $writer_asset_file ) && strlen( trim( (string) file_get_contents( $writer_asset_file ) ) ) > 300 );
$writer_key = 'presshub_ai_research_writer_prompt';
$writer_entry = PressHub_Settings_Registry::all()[ $writer_key ] ?? null;
ri_check( 'single-writer prompt option registered/rendered', is_array( $writer_entry ) && ( $writer_entry['type'] ?? '' ) === 'string' && ! empty( $writer_entry['rendered'] ) );
ri_check( 'single-writer prompt loader returns asset', method_exists( 'PressHub_AI_Prompt_Loader', 'get_research_article_writer_prompt' ) && trim( (string) PressHub_AI_Prompt_Loader::get_research_article_writer_prompt() ) === trim( (string) file_get_contents( $writer_asset_file ) ) );
ri_check( 'single-writer prompt tracked in Prompt Versions', PressHub_AI_Prompt_Versions::is_tracked( $writer_key ) && PressHub_AI_Prompt_Versions::label( $writer_key ) !== $writer_key && isset( PressHub_AI_Prompt_Versions::tracked()[ $writer_key ] ) );
ri_check( 'single-writer prompt getter falls back to asset', trim( (string) $S::get_research_writer_prompt() ) === trim( (string) file_get_contents( $writer_asset_file ) ) );
ri_check( 'single-writer prompt field rendered with load default', false !== strpos( $html, 'name="' . $writer_key . '"' ) && false !== strpos( $html, 'data-target="' . $writer_key . '"' ) );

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
        [ 'ref' => 'web:1', 'kind' => 'web', 'source_type' => 'web_search', 'title' => 'Πρώτη πηγή', 'url' => 'https://news.example/a', 'date' => '2026-12-19', 'content' => 'Η αλλαγή ισχύει από τη Δευτέρα στην κεντρική λεωφόρο.', 'citable' => true ],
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
        'presshub_ai_research_search_provider' => 'openai-main',
        'presshub_ai_research_search_model' => 'gpt-4o',
        'presshub_ai_journalist_team_enabled' => 0,
        'presshub_ai_journalist_team_fallback_enabled' => 1,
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
// 4. Team path: #411 evidence pack used once, same post pending, Πηγές,
//    generation records, marker finalised, nothing auto-published.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 1, 'presshub_ai_research_articles_status' => 'publish' ] );
$seed_state( $date );
$queue_openai( $team_answers() );
$step = $RA::step( $date );
ri_check( 'team step completes the topic', ! is_wp_error( $step ) && 'done' === ( $step['topics'][0]['status'] ?? '' ) && 'team' === ( $step['topics'][0]['path'] ?? '' ) );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
ri_check( 'team run created exactly one post', $post_id > 0 && 1 === count( $GLOBALS['POSTS_STORE'] ) );
$hub_stats_card = $RA::render_hub_card( $date );
ri_check( 'Briefing Hub card shows per source kind how many were kept and dropped', false !== strpos( $hub_stats_card, 'Sources kept and dropped for this topic:' ) && false !== strpos( $hub_stats_card, 'Web sources: 2 kept' ) );
ri_check( 'team post is Pending never published even with publish target option', 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && in_array( 'pending', array_column( $GLOBALS['POSTS_STORE'], 'post_status' ), true ) && false === in_array( 'publish', array_column( $GLOBALS['POSTS_STORE'], 'post_status' ), true ) && false === in_array( 'future', array_column( $GLOBALS['POSTS_STORE'], 'post_status' ), true ) );
ri_check( 'team post has title/body/Πηγές/excerpt', 'Αλλαγές στους δρόμους της πόλης' === get_post( $post_id )->post_title && false !== strpos( (string) get_post( $post_id )->post_content, '<h2>Πηγές</h2>' ) && false !== strpos( (string) get_post( $post_id )->post_content, 'https://news.example/a' ) && '' !== (string) ( get_post( $post_id )->post_excerpt ?? '' ) );
ri_check( 'team post marker finalised after pending hand-off', 'finalised' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) );
ri_check( 'evidence pack built exactly once for the topic (no second search layer)', 1 === $GLOBALS['RT_PACK_CALLS'] && $date === $GLOBALS['RT_PACK_DATE'] && 'roads' === $GLOBALS['RT_PACK_TOPIC'] );
$post_records = $records_for_post( $post_id );
$team_kinds = array_column( $post_records, 'kind' );
ri_check( 'all ten team generation records attached to the post', 10 === count( $post_records ) && 8 === count( array_unique( $team_kinds ) ) );
ri_check( 'sources meta saved on post', ! empty( get_post_meta( $post_id, '_presshub_research_article_sources', true ) ) && ! empty( get_post_meta( $post_id, '_sources', true ) ) );
// Step again after done: no duplicate post, no extra calls.
$calls_before = count( $GLOBALS['RT_REQUESTS'] );
$again = $RA::step( $date );
ri_check( 'finished run is not duplicated on the next step', ! is_wp_error( $again ) && 1 === count( $GLOBALS['POSTS_STORE'] ) && $calls_before === count( $GLOBALS['RT_REQUESTS'] ) );

// ---------------------------------------------------------------------
// 5. Team failure -> visible fallback single writer on the same post.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 1, 'presshub_ai_journalist_team_fallback_enabled' => 1 ] );
$seed_state( $date );
$queue_openai( [ 'not json one', 'not json two', $article_json( 'Άρθρο από fallback' ) ] );
$step = $RA::step( $date );
ri_check( 'fallback runs and completes the topic', ! is_wp_error( $step ) && 'done' === ( $step['topics'][0]['status'] ?? '' ) && 'fallback' === ( $step['topics'][0]['path'] ?? '' ) && ! empty( $step['topics'][0]['fallback'] ) );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
ri_check( 'fallback used the same working post and made one post', 1 === count( $GLOBALS['POSTS_STORE'] ) && $post_id > 0 );
ri_check( 'fallback is visible on the post marker and meta', 'fallback' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && '' !== (string) get_post_meta( $post_id, '_presshub_research_article_fallback_reason', true ) );
ri_check( 'fallback article is Pending with some Πηγές', 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && false !== strpos( (string) get_post( $post_id )->post_content, '<h2>Πηγές</h2>' ) );
ri_check( 'fallback article content is the single-writer article', false !== strpos( (string) get_post( $post_id )->post_title, 'fallback' ) );
$post_records = $records_for_post( $post_id );
$rec_kinds = array_column( $post_records, 'kind' );
ri_check( 'team failure history saved on post (team records + fallback record)', 3 === count( $post_records ) && 2 === count( array_filter( $rec_kinds, static function ( $k ) { return 0 === strpos( (string) $k, 'journalist_' ); } ) ) && in_array( 'research_article', $rec_kinds, true ) );
$failure_meta = get_post_meta( $post_id, '_presshub_journalist_team_last_failure', true );
ri_check( 'team failure details saved on the post', is_array( $failure_meta ) && ! empty( $failure_meta['reason'] ) && ! empty( $failure_meta['generation_record_ids'] ) );
ri_check( 'single evidence pack shared by team and fallback', 1 === $GLOBALS['RT_PACK_CALLS'] );
$fail_meta = get_post_meta( $post_id, '_presshub_journalist_team_last_failure', true );
ri_check( 'fallback topic records the team failure reason', false !== stripos( (string) ( $step['topics'][0]['error'] ?? '' ), 'team' ) && false !== stripos( (string) ( is_array( $fail_meta ) ? ( $fail_meta['reason'] ?? '' ) : '' ), 'editor' ) );
$hub_fallback = $RA::render_hub_card( $date );
ri_check( 'Briefing Hub card labels single-writer fallback and reason', false !== strpos( $hub_fallback, 'single-writer fallback' ) && false !== stripos( $hub_fallback, 'editor' ) );
if ( class_exists( 'PressHub_AI_Log_Paths' ) ) {
    $app_log = PressHub_AI_Log_Paths::get_file( 'app' );
    $log_txt = ( is_string( $app_log ) && file_exists( $app_log ) ) ? (string) file_get_contents( $app_log ) : '';
    ri_check( 'log line records single-writer fallback and reason', false !== strpos( $log_txt, 'single-writer fallback' ) && false !== stripos( $log_txt, 'editor' ) );
}

// #461: source-only objection at max_drafting_rounds is fixed by team without fallback.
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 1, 'presshub_ai_journalist_team_fallback_enabled' => 1, 'presshub_ai_journalist_team_max_drafting_rounds' => 1 ] );
foreach ( [ 'fact_checker', 'copy_editor', 'legal_reviewer', 'seo_editor' ] as $slug ) {
    $GLOBALS['OPTIONS_STORE'][ 'presshub_ai_journalist_team_' . $slug . '_enabled' ] = 0;
}
$seed_state( $date );
$bad_src_article = wp_json_encode( [
    'headline'   => 'Ομάδα με διόρθωση πηγών',
    'summary'    => 'Σύνοψη.',
    'body'       => json_decode( $article_json( 'Ομάδα' ), true )['body'],
    'source_ids' => [ 'dossierinternal' ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$queue_openai( [
    wp_json_encode( [ 'decision' => 'write', 'plan' => 'Πλάνο.', 'angle' => 'Γωνία.', 'sections' => [ 'Α', 'Β' ], 'roles' => [ 'researcher', 'investigator', 'writer' ], 'ready_when' => 'Δύο πηγές.' ], JSON_UNESCAPED_UNICODE ),
    wp_json_encode( [ 'notes' => 'Σημειώσεις.', 'gaps' => [], 'searches' => [], 'sources' => [] ], JSON_UNESCAPED_UNICODE ),
    wp_json_encode( [ 'summary' => 'ΟΚ.', 'findings' => [] ], JSON_UNESCAPED_UNICODE ),
    wp_json_encode( [ 'decision' => 'write', 'reason' => 'ΟΚ.', 'instructions' => 'Γράψε.' ], JSON_UNESCAPED_UNICODE ),
    $bad_src_article,
    wp_json_encode( [ 'decision' => 'done', 'reason' => 'Έτοιμο.', 'instructions' => '', 'question' => '' ], JSON_UNESCAPED_UNICODE ),
    wp_json_encode( [ 'decision' => 'revise', 'reason' => 'Διόρθωσε πηγές.', 'instructions' => 'Χρησιμοποίησε μόνο verified_sources.' ], JSON_UNESCAPED_UNICODE ),
    $article_json( 'Ομάδα μετά από διόρθωση πηγών' ),
] );
$step_repaired = $RA::step( $date );
ri_check( 'source-only objection fixed by team without falling back', ! is_wp_error( $step_repaired ) && 'done' === ( $step_repaired['topics'][0]['status'] ?? '' ) && 'team' === ( $step_repaired['topics'][0]['path'] ?? '' ) && empty( $step_repaired['topics'][0]['fallback'] ) );
foreach ( [ 'fact_checker', 'copy_editor', 'legal_reviewer', 'seo_editor' ] as $slug ) {
    unset( $GLOBALS['OPTIONS_STORE'][ 'presshub_ai_journalist_team_' . $slug . '_enabled' ] );
}

// Fallback disabled: topic fails loudly, no single-writer call, no publication.
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 1, 'presshub_ai_journalist_team_fallback_enabled' => 0 ] );
$seed_state( $date );
$queue_openai( [ 'bad one', 'bad two' ] );
$step = $RA::step( $date );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
ri_check( 'fallback off fails the topic loudly', 'failed' === ( $step['topics'][0]['status'] ?? '' ) && false !== stripos( (string) ( $step['topics'][0]['error'] ?? '' ), 'editor' ) );
ri_check( 'fallback off makes no single-writer call', 2 === count( $GLOBALS['RT_REQUESTS'] ) );
ri_check( 'failed topic post stays draft and unpublished', $post_id > 0 && 'draft' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) );

// Fallback failure is reported.
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 1, 'presshub_ai_journalist_team_fallback_enabled' => 1 ] );
$seed_state( $date );
$queue_openai( [ 'bad one', 'bad two', 'bad writer one', 'bad writer two' ] );
$step = $RA::step( $date );
ri_check( 'fallback failure fails the topic and reports both failures', 'failed' === ( $step['topics'][0]['status'] ?? '' ) && false !== stripos( (string) ( $step['topics'][0]['error'] ?? '' ), 'fallback' ) && false !== stripos( (string) ( $step['topics'][0]['error'] ?? '' ), 'editor' ) );
ri_check( 'fallback failure leaves no pending/published post', 0 === count( array_filter( $GLOBALS['POSTS_STORE'], static function ( $p ) { return in_array( $p['post_status'] ?? '', [ 'pending', 'publish', 'future' ], true ); } ) ) );

// ---------------------------------------------------------------------
// 6. Team off: #411 single-writer baseline path; switch off mid-run.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0 ] );
$seed_state( $date );
$queue_openai( [ $article_json( 'Άρθρο single writer' ) ] );
$step = $RA::step( $date );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
ri_check( 'team off runs the single-writer path once', 'done' === ( $step['topics'][0]['status'] ?? '' ) && 'single' === ( $step['topics'][0]['path'] ?? '' ) && 1 === count( $GLOBALS['RT_REQUESTS'] ) );
ri_check( 'team off article is Pending and finalised with Πηγές', 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'finalised' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && false !== strpos( (string) get_post( $post_id )->post_content, '<h2>Πηγές</h2>' ) );
$recs = $records_for_post( $post_id );
ri_check( 'single-writer call recorded as research_article with prompt version', 1 === count( $recs ) && 'research_article' === ( $recs[0]['kind'] ?? '' ) && ! empty( $recs[0]['config']['prompt_versions'][0]['version_id'] ) );

// Switch off mid-run (topic started as team): single-writer runs if fallback on; no team calls.
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0, 'presshub_ai_journalist_team_fallback_enabled' => 1 ] );
$seed_state( $date, [ 'path' => 'team' ] );
$queue_openai( [ $article_json( 'Άρθρο μετά από switch off' ) ] );
$step = $RA::step( $date );
ri_check( 'switch off mid-run runs fallback once without team calls', 'done' === ( $step['topics'][0]['status'] ?? '' ) && 1 === count( $GLOBALS['RT_REQUESTS'] ) && 'fallback' === ( $step['topics'][0]['path'] ?? '' ) );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
ri_check( 'switch off finished post closes to team automation (finalised, Pending)', 'finalised' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) );
// Switch off mid-run with fallback off fails the topic with no AI calls.
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0, 'presshub_ai_journalist_team_fallback_enabled' => 0 ] );
$seed_state( $date, [ 'path' => 'team' ] );
$queue_openai( [] );
$step = $RA::step( $date );
ri_check( 'switch off mid-run with fallback off fails loudly without calls', 'failed' === ( $step['topics'][0]['status'] ?? '' ) && 0 === count( $GLOBALS['RT_REQUESTS'] ) );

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
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0 ] );
$seed_state( $date, $un_topic_over );
$GLOBALS['RT_QUEUE'] = [ $un_3303_bad, $un_3303_good ];
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) {
    $GLOBALS['RT_REQUESTS'][] = [ 'url' => (string) ( $args[0] ?? '' ), 'args' => (array) ( $args[1] ?? [] ) ];
    $next = array_shift( $GLOBALS['RT_QUEUE'] );
    return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => (string) $next ] ] ] ] ) ];
};
$step = $RA::step( $date );
ri_check( 'single-writer section check lets a revised draft through', ! is_wp_error( $step ) && 'done' === ( $step['topics'][0]['status'] ?? '' ) && 2 === count( $GLOBALS['RT_REQUESTS'] ) );
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0 ] );
$seed_state( $date, $un_topic_over );
$GLOBALS['RT_QUEUE'] = [ $un_3303_bad, $un_3303_bad ];
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) {
    $GLOBALS['RT_REQUESTS'][] = [ 'url' => (string) ( $args[0] ?? '' ), 'args' => (array) ( $args[1] ?? [] ) ];
    $next = array_shift( $GLOBALS['RT_QUEUE'] );
    return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => (string) $next ] ] ] ] ) ];
};
$step = $RA::step( $date );
ri_check( 'post 3303 bad section: one revision then the topic fails visibly', ! is_wp_error( $step ) && 'failed' === ( $step['topics'][0]['status'] ?? '' ) && 2 === count( $GLOBALS['RT_REQUESTS'] ) && false !== stripos( (string) ( $step['topics'][0]['error'] ?? '' ), 'does not belong to the story' ) );
$card = $RA::render_hub_card( $date );
ri_check( 'failed section reason is shown on the Briefing Hub', false !== stripos( $card, 'does not belong to the story' ) );

// ---------------------------------------------------------------------
// 7. QA hand-off on the same post: hold stays Held by QA with notification.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0, 'presshub_ai_qa_enabled' => 1, 'presshub_ai_seo_review_enabled' => 0 ] );
$GLOBALS['MOCK_WP_MAIL_CB'] = static function ( $to, $subject, $message, $headers ) { $GLOBALS['SENT_EMAILS'][] = [ 'to' => $to, 'subject' => $subject, 'message' => $message ]; return true; };
$seed_state( $date );
$low_qa = wp_json_encode( [ 'score' => 20, 'feedback' => 'Δεν είναι έτοιμο.', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'legal_issues' => [], 'seo' => [ 'seo_score' => 50, 'focus_keyphrase' => 'κυκλοφορία', 'summary' => '', 'suggestions' => [], 'suggested_tags' => [], 'suggested_meta_description' => '' ] ], JSON_UNESCAPED_UNICODE );
$queue_openai( [ $article_json( 'Άρθρο για QA hold' ), $low_qa ] );
$step = $RA::step( $date );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
ri_check( 'QA hold marks the topic held and post marker held', 'held' === ( $step['topics'][0]['status'] ?? '' ) && 'held' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) );
ri_check( 'QA hold keeps the same post Pending with target meta for Held by QA', 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'pending' === get_post_meta( $post_id, PressHub_AI_Publish_Gate::META_TARGET_STATUS, true ) && is_array( get_post_meta( $post_id, PressHub_AI_Publish_Gate::META_REVIEW, true ) ) );
ri_check( 'QA hold sends the existing Held by QA notification', ! empty( $GLOBALS['SENT_EMAILS'] ) );

// QA pass also keeps the same post Pending and clears the target for normal WP approval.
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0, 'presshub_ai_qa_enabled' => 1, 'presshub_ai_seo_review_enabled' => 0 ] );
$GLOBALS['SENT_EMAILS'] = [];
$seed_state( $date );
$good_qa = wp_json_encode( [ 'score' => 92, 'feedback' => 'Έτοιμο.', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'legal_issues' => [], 'seo' => [ 'seo_score' => 90, 'focus_keyphrase' => 'κυκλοφορία', 'summary' => 'Καλό.', 'suggestions' => [], 'suggested_tags' => [], 'suggested_meta_description' => '' ] ], JSON_UNESCAPED_UNICODE );
$queue_openai( [ $article_json( 'Άρθρο για QA pass' ), $good_qa ] );
$step = $RA::step( $date );
$post_id = (int) ( $step['topics'][0]['post_id'] ?? 0 );
ri_check( 'QA pass finishes the same post Pending with target cleared', 'done' === ( $step['topics'][0]['status'] ?? '' ) && 'finalised' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && '' === (string) get_post_meta( $post_id, PressHub_AI_Publish_Gate::META_TARGET_STATUS, true ) );
ri_check( 'QA pass sends no Held by QA email', empty( $GLOBALS['SENT_EMAILS'] ) );

// Other topics carry on after one topic fails (single-writer path).
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0 ] );
$topic_b = array_merge( $topic, [ 'slug' => 'water', 'topic_key' => 'water', 'story_key' => 'water', 'title' => 'Νερό στην πόλη' ] );
$seed_state( $date );
$state_two = $RA::get_run_state( $date );
$tb = array_merge( $topic_b, [ 'status' => 'pending', 'post_id' => 0, 'error' => '', 'attempts' => 0, 'next_at' => 0, 'path' => '', 'fallback' => false, 'generation_record_ids' => [] ] );
$state_two['topics'][] = $tb;
$RA::save_run_state( $date, $state_two );
$queue_openai( [ 'bad one', 'bad two', $article_json( 'Δεύτερο θέμα' ) ] );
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
$GLOBALS['RT_QUEUE'] = [ $article_json( 'After stale lock' ) ];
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
$GLOBALS['RT_QUEUE'] = [ $article_json( 'Watchdog resumed' ) ];
$RA::handle_tick();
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
$queue_openai( [ $topic_answer, $article_json( 'Run now article' ) ] );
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
$queue_openai( [ $article_json( 'Άρθρο μετά από retry' ) ] );
$audit_before = 0;
foreach ( (array) ( $wpdb->tables ?? [] ) as $name => $rows ) { if ( false !== strpos( (string) $name, 'audit' ) ) { $audit_before += count( (array) $rows ); } }
$redirect = '';
try { $RA::handle_retry_topic(); } catch ( Throwable $t ) { $redirect = $t->getMessage(); }
$audit_after = 0;
foreach ( (array) ( $wpdb->tables ?? [] ) as $name => $rows ) { if ( false !== strpos( (string) $name, 'audit' ) ) { $audit_after += count( (array) $rows ); } }
$_POST = [];
$state_retry = $RA::get_run_state( $date );
ri_check( 'Hub Retry failed topic retries the same post and audits/redirects', 0 === strpos( $redirect, 'wp_safe_redirect:' ) && $audit_after > $audit_before && 'done' === ( $state_retry['topics'][0]['status'] ?? '' ) && $failed_post === (int) ( $state_retry['topics'][0]['post_id'] ?? 0 ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $failed_post ]['post_status'] ?? '' ) && 1 === count( $GLOBALS['POSTS_STORE'] ) );

// #460: a topic slot rejected by the one-story check gets no article and its reason shows on the Hub.
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 0, 'presshub_ai_research_topic_prompt' => '' ] );
$mixed_topic = [
    'slug' => 'mixed', 'title' => 'Ανάμεικτο θέμα', 'angle' => 'Δύο ιστορίες μαζί', 'story_key' => 'mixed-story',
    'story_summary' => $topic['story_summary'], 'key_names' => $topic['key_names'],
    'key_questions' => $topic['key_questions'], 'web_queries' => $topic['web_queries'], 'hindsight_queries' => $topic['hindsight_queries'],
    'matched_dossier_keys' => [ 'roads', 'israel-visit' ], 'matched_entities' => [ 'Δήμος' ], 'whats_new' => '', 'suggested_category' => 'Τοπικά',
];
$mixed_answer = wp_json_encode( [ 'topics' => [ json_decode( $topic_answer, true )['topics'][0], $mixed_topic ], 'reason' => '' ], JSON_UNESCAPED_UNICODE );
$queue_openai( [ $mixed_answer, $mixed_answer, $article_json( 'Run now article' ) ] );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_count'] = 2;
$GLOBALS['NONCE_VALID'] = true;
$_POST = [ '_wpnonce' => 'valid', 'date' => $date ];
$_REQUEST = $_POST;
$r = $RA::run_now( $date );
$_POST = [];
$state_mixed = $RA::get_run_state( $date );
$card_mixed  = $RA::render_hub_card( $date );
ri_check( 'rejected slot gets no article and the Hub shows the reason', is_array( $r ) && 'done' === ( $r['status'] ?? '' ) && 1 === count( $r['topics'] ?? [] ) && 'roads' === ( $r['topics'][0]['slug'] ?? '' ) && ! empty( $state_mixed['rejections'] ) && false !== stripos( (string) ( $state_mixed['rejections'][0]['reason'] ?? '' ), 'more than one dossier story' ) && false !== stripos( $card_mixed, 'more than one dossier story' ) && false !== stripos( $card_mixed, 'Ανάμεικτο θέμα' ) );

// Hub card renders controls and statuses.
$card = $RA::render_hub_card( $date );
ri_check( 'Hub research card shows Run now, Retry failed topic and nonce action', false !== strpos( $card, 'Research articles' ) && false !== strpos( $card, 'Run now' ) && false !== strpos( $card, 'Retry failed topic' ) && false !== strpos( $card, $RA::RUN_ACTION ) && false !== strpos( $card, $RA::RETRY_ACTION ) );
$hub = presshub_test_render_hub_page( $date );
ri_check( 'Hub research card is rendered on the Daily Briefing Hub page', false !== strpos( $hub, 'presshub-research-articles-card' ) && false !== strpos( $hub, 'Research articles' ) );

// ---------------------------------------------------------------------
// 10. Pruning: fallback is active so its run state is kept; terminal state pruned,
//     post marker kept.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 1, 'presshub_ai_journalist_team_fallback_enabled' => 1 ] );
$old_date = '2026-12-01';
$seed_state( $old_date );
$queue_openai( [ 'bad one', 'bad two', $article_json( 'Παλιό fallback' ) ] );
$RA::step( $old_date );
$old_post = (int) ( $RA::get_run_state( $old_date )['topics'][0]['post_id'] ?? 0 );
ri_check( 'old fallback post marker is fallback', 'fallback' === get_post_meta( $old_post, '_presshub_journalist_team_state', true ) );
$removed = $RA::prune( '2026-12-20' );
ri_check( 'fallback (active marker) run state is not pruned and marker stays', null !== $RA::get_run_state( $old_date ) && 'fallback' === get_post_meta( $old_post, '_presshub_journalist_team_state', true ) );
// Switch off with a finished Pending fallback post closes it to team automation.
update_option( 'presshub_ai_journalist_team_fallback_enabled', 1 );
update_option( 'presshub_ai_journalist_team_enabled', 1 );
update_option( 'presshub_ai_journalist_team_enabled', 0 );
ri_check( 'team switch off closes a finished Pending fallback post to team automation', 'finalised' === get_post_meta( $old_post, '_presshub_journalist_team_state', true ) );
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

if ( $failures > 0 ) {
    echo "ResearchIntegrationTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ResearchIntegrationTest: ALL {$checks} CHECKS PASSED\nOK\n";
