<?php
/**
 * #447: #411 slices 3 and 4 adapted to the AI journalist team and the #445
 * approval loop — settings, enable switch, automatic triggers and fallback
 * timer, category, publish spacing for the team-off path, D17 image failure,
 * research social tag (D4), Setup Check search key and settings validation.
 *
 * Acceptance tests written before the implementation (red first).
 */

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
function rp_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$RA = 'PressHub_AI_Research_Articles';
$S  = 'PressHub_AI_Settings_Storage';
$A  = 'PressHub_AI_Journalist_Approval';
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Token_Logger::create_table();
PressHub_AI_QA_Review_Store::create_table();
PressHub_AI_Audit_Logger::create_table();
PressHub_AI_Journalist_Questions::create_table();
$A::create_table();
if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
    PressHub_AI_Journalist_History::create_table();
}

// ---------------------------------------------------------------------
// 1. Settings: enable switch, run-after fallback grace, category.
// ---------------------------------------------------------------------
$all = PressHub_Settings_Registry::all();
$enabled_entry = $all['presshub_ai_research_articles_enabled'] ?? null;
rp_check( 'enable switch registered as off checkbox in Daily Briefing', is_array( $enabled_entry ) && ! empty( $enabled_entry['checkbox'] ) && 0 === (int) ( $enabled_entry['default'] ?? -1 ) && ! empty( $enabled_entry['rendered'] ) && 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_articles_enabled' ) );
rp_check( 'enable getter defaults to false', method_exists( $S, 'get_research_articles_enabled' ) && false === $S::get_research_articles_enabled() );
rp_check( 'enable sanitizer is checkbox 0/1', method_exists( $S, 'sanitize_checkbox' ) && 1 === $S::sanitize_checkbox( '1' ) && 0 === $S::sanitize_checkbox( '' ) );
$fb_entry = $all['presshub_ai_research_trigger_fallback_min'] ?? null;
rp_check( 'fallback grace setting defaults to 45 minutes', is_array( $fb_entry ) && 45 === (int) ( $fb_entry['default'] ?? -1 ) && ! empty( $fb_entry['rendered'] ) && 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_trigger_fallback_min' ) );
rp_check( 'fallback grace sanitizer clamps 0..240', method_exists( $S, 'sanitize_research_trigger_fallback_min' ) && 0 === $S::sanitize_research_trigger_fallback_min( -5 ) && 240 === $S::sanitize_research_trigger_fallback_min( 999 ) && 45 === $S::sanitize_research_trigger_fallback_min( 'x' ) );
rp_check( 'fallback grace getter default 45', method_exists( $S, 'get_research_trigger_fallback_min' ) && 45 === $S::get_research_trigger_fallback_min() );
$cat_entry = $all['presshub_ai_research_articles_category'] ?? null;
rp_check( 'research category setting defaults to 0', is_array( $cat_entry ) && 0 === (int) ( $cat_entry['default'] ?? -1 ) && ! empty( $cat_entry['rendered'] ) && 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_articles_category' ) );
rp_check( 'category getter default 0', method_exists( $S, 'get_research_articles_category' ) && 0 === $S::get_research_articles_category() );
$GLOBALS['OPTIONS_STORE'] = [
    'presshub_ai_research_articles_enabled' => 1,
    'presshub_ai_research_trigger_fallback_min' => 30,
    'presshub_ai_research_articles_category' => 7,
];
rp_check( 'new getters return stored values', method_exists( $S, 'get_research_articles_enabled' ) && true === $S::get_research_articles_enabled() && 30 === $S::get_research_trigger_fallback_min() && 7 === $S::get_research_articles_category() );
$daily = presshub_test_render_section( 'daily-briefing' );
rp_check( 'new fields render in Daily Briefing -> Research articles', false !== strpos( $daily, 'name="presshub_ai_research_articles_enabled"' ) && false !== strpos( $daily, 'name="presshub_ai_research_trigger_fallback_min"' ) && false !== strpos( $daily, 'name="presshub_ai_research_articles_category"' ) );
rp_check( 'research settings description no longer says it never runs on a schedule', false === strpos( $daily, 'They do not run on a schedule yet' ) );

// Semantic category validation: existing category accepted, nonexistent refused.
$GLOBALS['TERMS_STORE'] = [ (object) [ 'term_id' => 7, 'name' => 'Τοπικά', 'slug' => 'topika' ] ];
$has_validate = method_exists( $RA, 'validate_settings' );
rp_check( 'category validation refuses a nonexistent category', $has_validate && isset( $RA::validate_settings( [ 'presshub_ai_research_articles_category' => 99 ] )['presshub_ai_research_articles_category'] ) );
rp_check( 'category validation accepts 0 (site default)', $has_validate && [] === $RA::validate_settings( [ 'presshub_ai_research_articles_category' => 0 ] ) );
rp_check( 'category validation accepts an existing category', $has_validate && [] === $RA::validate_settings( [ 'presshub_ai_research_articles_category' => 7 ] ) );
$GLOBALS['OPTIONS_STORE'] = [ 'presshub_ai_research_articles_category' => 0 ];
$ajax = new PressHub_AI_Ajax_Handlers();
$res  = $ajax->perform_section_save( 'daily-briefing', [ 'presshub_ai_research_articles_category' => 99 ], 'unit' );
rp_check( 'settings save refuses a nonexistent research category', $has_validate && false === $res['ok'] && ! empty( $res['field_errors'] ) );
$GLOBALS['TERMS_STORE'] = [];

// ---------------------------------------------------------------------
// Fixtures.
// ---------------------------------------------------------------------
$providers = [
    [ 'id' => 'openai-main', 'type' => 'openai', 'name' => 'OpenAI', 'enabled' => true, 'api_key' => 'sk-test', 'base_url' => 'https://api.openai.com/v1', 'default_model' => 'gpt-4o', 'available_models' => [ 'gpt-4o', 'gpt-4o-mini' ] ],
];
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
$GLOBALS['RP_PACK'] = $pack;
add_filter( 'presshub_ai_research_articles_evidence_pack', static function ( $pre, $d, $t ) {
    return $GLOBALS['RP_PACK'];
}, 10, 3 );

$article_body = static function (): string {
    $p = 'Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με στόχο την ασφάλεια πεζών και ποδηλάτων. ';
    $p .= 'Σύμφωνα με την επίσημη ενημέρωση τα έργα θα εκτελεστούν σε φάσεις και οι αρμόδιες υπηρεσίες θα ενημερώνουν καθημερινά το κοινό για τις αλλαγές στη διαδρομή των λεωφορείων. ';
    $p .= 'Τοπικοί φορείς ζητούν διαφάνεια και έγκαιρη πληροφόρηση ενώ οι έμποροι εκφράζουν ανησυχία για την κίνηση πελατών στην περιοχή. ';
    $body = '<p>' . str_repeat( $p, 3 ) . '</p>';
    $headings = [ 'Νέες κυκλοφοριακές ρυθμίσεις', 'Αντιδράσεις κατοίκων' ];
    $links    = [ 'https://news.example/a' => 'Πρώτη πηγή', 'https://news.example/b' => 'Δεύτερη πηγή' ];
    foreach ( $headings as $i => $heading ) {
        $url = array_keys( $links )[ $i ];
        $body .= '<h2>' . $heading . '</h2><p>' . str_repeat( $p, 2 ) . ' <a href="' . esc_url( $url ) . '">' . esc_html( $links[ $url ] ) . '</a>.</p>';
    }
    $body .= '<p>Ο εκπρόσωπος δήλωσε: «Η αλλαγή ισχύει από τη Δευτέρα στην κεντρική λεωφόρο.» και παρέπεμψε στις ανακοινώσεις.</p>';
    return $body;
};
$article_json = static function ( string $headline = 'Αλλαγές στους δρόμους της πόλης' ) use ( $article_body ): string {
    return wp_json_encode( [ 'headline' => $headline, 'summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο με φάσεις έργων.', 'body' => $article_body(), 'source_ids' => [ 'web1', 'web2' ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
};
$queue_openai = static function ( array $answers ): void {
    $GLOBALS['RP_QUEUE'] = $answers;
    $GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) {
        $GLOBALS['RP_REQUESTS'][] = [ 'url' => (string) ( $args[0] ?? '' ), 'args' => (array) ( $args[1] ?? [] ) ];
        $next = array_shift( $GLOBALS['RP_QUEUE'] );
        if ( $next instanceof WP_Error ) {
            return $next;
        }
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => (string) $next ] ] ] ] ) ];
    };
};
$reset_world = static function ( array $extra = [] ) use ( $providers, $A ): void {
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
    $GLOBALS['RP_REQUESTS'] = [];
    $GLOBALS['RP_QUEUE'] = [];
    $GLOBALS['WP_INSERTED_POSTS'] = [];
    $GLOBALS['WP_INSERT_POST_COUNTER'] = 100;
    $GLOBALS['TERMS_STORE'] = [];
    $GLOBALS['DO_ACTION_LOG'] = $GLOBALS['DO_ACTION_LOG'] ?? [];
    global $wpdb;
    $wpdb->tables = [];
    $wpdb->auto_increments = [];
    PressHub_AI_Generation_Recorder::create_table();
    PressHub_AI_Token_Logger::create_table();
    PressHub_AI_QA_Review_Store::create_table();
    PressHub_AI_Audit_Logger::create_table();
    PressHub_AI_Journalist_Questions::create_table();
    $A::create_table();
    if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
        PressHub_AI_Journalist_History::create_table();
    }
};
$seed_state = static function ( string $date, array $topic_over = [], array $state_over = [] ) use ( $RA, $topic ): void {
    $t = array_merge( $topic, [ 'status' => 'pending', 'post_id' => 0, 'error' => '', 'attempts' => 0, 'next_at' => 0, 'path' => '', 'fallback' => false, 'generation_record_ids' => [] ], $topic_over );
    $RA::save_run_state( $date, array_merge( [ 'date' => $date, 'status' => 'running', 'step' => 'draft', 'topics' => [ $t ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ], $state_over ) );
};

// ---------------------------------------------------------------------
// 2. Automatic triggers stay off until the enable switch is on; morning
//    completion action fires once both morning posts exist.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_journalist_team_enabled' => 1 ] );
$queue_openai( [ wp_json_encode( [ 'topics' => [], 'reason' => 'Ήσυχη μέρα.' ], JSON_UNESCAPED_UNICODE ) ] );
$RA::on_morning_pipeline_complete( $date );
rp_check( 'automatic trigger does nothing while enable switch is off (even team on)', null === $RA::get_run_state( $date ) );

$brief_id = 501;
$pod_id   = 502;
$GLOBALS['POSTS_STORE'][ $brief_id ] = [ 'ID' => $brief_id, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Πρωινή ενημέρωση', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ];
$GLOBALS['POST_META_STORE'][ $brief_id ] = [ '_presshub_briefing_date' => $date, '_presshub_briefing_type' => 'text', '_presshub_briefing_edition' => 'morning' ];
$GLOBALS['GET_POSTS_RESULT'] = [ $brief_id ];
$has_notify = method_exists( $RA, 'notify_morning_post_saved' );
$count_complete = static function () {
    return count( array_filter( (array) ( $GLOBALS['DO_ACTION_LOG'] ?? [] ), static function ( $e ) { return 'presshub_ai_morning_pipeline_complete' === ( $e['hook'] ?? '' ); } ) );
};
$before = $count_complete();
if ( $has_notify ) {
    $RA::notify_morning_post_saved( $date );
}
rp_check( 'morning completion does not fire from the brief alone', $has_notify && $count_complete() === $before );
$GLOBALS['POSTS_STORE'][ $pod_id ] = [ 'ID' => $pod_id, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Πρωινό podcast', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 1800 ) ];
$GLOBALS['POST_META_STORE'][ $pod_id ] = [ '_presshub_briefing_date' => $date, '_presshub_briefing_type' => 'podcast', '_presshub_briefing_edition' => 'morning' ];
$GLOBALS['GET_POSTS_RESULT'] = [ $brief_id, $pod_id ];
if ( $has_notify ) {
    $RA::notify_morning_post_saved( $date );
}
rp_check( 'morning completion action fires once both morning brief and podcast exist', $has_notify && $count_complete() === $before + 1 );
if ( $has_notify ) {
    $RA::notify_morning_post_saved( $date );
}
rp_check( 'morning completion action is not fired again for the same date', $has_notify && $count_complete() === $before + 1 );
$last_complete = [];
foreach ( (array) ( $GLOBALS['DO_ACTION_LOG'] ?? [] ) as $entry ) {
    if ( ( $entry['hook'] ?? '' ) === 'presshub_ai_morning_pipeline_complete' ) {
        $last_complete = (array) ( $entry['args'] ?? [] );
    }
}
rp_check( 'morning completion action carries date, brief id and podcast id', count( $last_complete ) >= 3 && $last_complete[0] === $date && (int) $last_complete[1] === $brief_id && (int) $last_complete[2] === $pod_id );
// With the enable switch on, the fired action starts the run.
$reset_world( [ 'presshub_ai_research_articles_enabled' => 1 ] );
$GLOBALS['POSTS_STORE'][ $brief_id ] = [ 'ID' => $brief_id, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Πρωινή ενημέρωση', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ];
$GLOBALS['POST_META_STORE'][ $brief_id ] = [ '_presshub_briefing_date' => $date, '_presshub_briefing_type' => 'text', '_presshub_briefing_edition' => 'morning' ];
$GLOBALS['POSTS_STORE'][ $pod_id ] = [ 'ID' => $pod_id, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Πρωινό podcast', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 1800 ) ];
$GLOBALS['POST_META_STORE'][ $pod_id ] = [ '_presshub_briefing_date' => $date, '_presshub_briefing_type' => 'podcast', '_presshub_briefing_edition' => 'morning' ];
$GLOBALS['GET_POSTS_RESULT'] = [ $brief_id, $pod_id ];
$queue_openai( [ wp_json_encode( [ 'topics' => [], 'reason' => 'Ήσυχη μέρα.' ], JSON_UNESCAPED_UNICODE ) ] );
$RA::on_morning_pipeline_complete( $date );
$state_auto = $RA::get_run_state( $date );
rp_check( 'enable switch on lets the morning completion trigger start the day run', is_array( $state_auto ) && 'no_topics' === ( $state_auto['status'] ?? '' ) );

// Pending topics after morning completion schedule STEP_HOOK asynchronously instead of running synchronously.
$reset_world( [ 'presshub_ai_research_articles_enabled' => 1 ] );
$RA::save_run_state( $date, [
    'date'       => $date,
    'status'     => 'running',
    'step'       => 'draft',
    'topics'     => [ [ 'slug' => 'async-topic', 'topic_key' => 'async-topic', 'title' => 'Async Topic', 'status' => 'pending', 'attempts' => 0 ] ],
    'attempts'   => 0,
    'started_at' => time(),
    'next_at'    => 0,
    'error'      => '',
    'mode'       => 'selected',
    'rejections' => [],
] );
$GLOBALS['SCHEDULED_EVENTS'] = [];
$GLOBALS['NEXT_SCHEDULED'] = [];
$RA::on_morning_pipeline_complete( $date );
$state_async = $RA::get_run_state( $date );
$step_scheduled = false;
foreach ( (array) ( $GLOBALS['SCHEDULED_EVENTS'] ?? [] ) as $ev ) {
    if ( $RA::STEP_HOOK === ( $ev['hook'] ?? '' ) && [ $date ] === ( $ev['args'] ?? [] ) ) {
        $step_scheduled = true;
    }
}
rp_check( 'morning completion schedules STEP_HOOK asynchronously for pending topics without running them inline', is_array( $state_async ) && 'running' === ( $state_async['status'] ?? '' ) && 'pending' === ( $state_async['topics'][0]['status'] ?? '' ) && 0 === (int) ( $state_async['topics'][0]['attempts'] ?? -1 ) && $step_scheduled );

// Curator and synthesizer call the shared helper; cron is scheduled and cleared.
$curator_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-news-curator.php' );
$synth_src   = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-audio-synthesizer.php' );
$plugin_src  = (string) file_get_contents( dirname( __DIR__ ) . '/presshub-ai-editor.php' );
rp_check( 'News Curator notifies morning pipeline completion', false !== strpos( $curator_src, 'notify_morning_post_saved' ) );
rp_check( 'Audio Synthesizer notifies morning pipeline completion', false !== strpos( $synth_src, 'notify_morning_post_saved' ) );
rp_check( 'deactivation clears the research articles tick', false !== strpos( $plugin_src, 'Research_Articles::TICK_HOOK' ) || false !== strpos( $plugin_src, 'presshub_ai_research_articles_tick' ) );
$has_cron = method_exists( $RA, 'ensure_cron_scheduled' );
if ( $has_cron ) {
    $GLOBALS['NEXT_SCHEDULED']     = [];
    $GLOBALS['RECURRING_EVENTS']   = [];
    $RA::ensure_cron_scheduled();
}
$tick_events = array_values( array_filter( (array) ( $GLOBALS['RECURRING_EVENTS'] ?? [] ), static function ( $e ) { return 'presshub_ai_research_articles_tick' === ( $e['hook'] ?? '' ); } ) );
rp_check( 'hourly research articles tick is scheduled', $has_cron && 1 === count( $tick_events ) && 'hourly' === ( $tick_events[0]['recurrence'] ?? '' ) );

// ---------------------------------------------------------------------
// 3. Watchdog fallback timer: starts a missed day after the grace period
//    when the podcast is absent; 0 waits for the podcast; noon ignored.
// ---------------------------------------------------------------------
$today = $RA::today();
$reset_world( [ 'presshub_ai_research_articles_enabled' => 1, 'presshub_ai_research_trigger_fallback_min' => 45 ] );
$GLOBALS['POSTS_STORE'][601] = [ 'ID' => 601, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Brief', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ];
$GLOBALS['POST_META_STORE'][601] = [ '_presshub_briefing_date' => $today, '_presshub_briefing_type' => 'text', '_presshub_briefing_edition' => 'morning' ];
$GLOBALS['GET_POSTS_RESULT'] = [ 601 ];
$queue_openai( [ wp_json_encode( [ 'topics' => [], 'reason' => 'Ήσυχη μέρα.' ], JSON_UNESCAPED_UNICODE ) ] );
$RA::handle_tick();
$tick_state = $RA::get_run_state( $today );
rp_check( 'watchdog fallback starts the day once the grace period passed without a podcast', is_array( $tick_state ) && 'no_topics' === ( $tick_state['status'] ?? '' ) );
// fallback 0 waits for the podcast.
$reset_world( [ 'presshub_ai_research_articles_enabled' => 1, 'presshub_ai_research_trigger_fallback_min' => 0 ] );
$GLOBALS['POSTS_STORE'][602] = [ 'ID' => 602, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Brief', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 86400 ) ];
$GLOBALS['POST_META_STORE'][602] = [ '_presshub_briefing_date' => $today, '_presshub_briefing_type' => 'text', '_presshub_briefing_edition' => 'morning' ];
$GLOBALS['GET_POSTS_RESULT'] = [ 602 ];
$queue_openai( [ wp_json_encode( [ 'topics' => [], 'reason' => 'Ήσυχη μέρα.' ], JSON_UNESCAPED_UNICODE ) ] );
$RA::handle_tick();
rp_check( 'fallback grace 0 waits for the morning podcast and starts nothing', null === $RA::get_run_state( $today ) );
// Inside the grace period the fallback waits too.
$reset_world( [ 'presshub_ai_research_articles_enabled' => 1, 'presshub_ai_research_trigger_fallback_min' => 45 ] );
$GLOBALS['POSTS_STORE'][606] = [ 'ID' => 606, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Fresh brief', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 600 ) ];
$GLOBALS['POST_META_STORE'][606] = [ '_presshub_briefing_date' => $today, '_presshub_briefing_type' => 'text', '_presshub_briefing_edition' => 'morning' ];
$GLOBALS['GET_POSTS_RESULT'] = [ 606 ];
$queue_openai( [ wp_json_encode( [ 'topics' => [], 'reason' => 'Ήσυχη μέρα.' ], JSON_UNESCAPED_UNICODE ) ] );
$RA::handle_tick();
rp_check( 'fallback timer waits while the grace period has not elapsed', null === $RA::get_run_state( $today ) );
// Noon brief does not start the research run.
$reset_world( [ 'presshub_ai_research_articles_enabled' => 1, 'presshub_ai_research_trigger_fallback_min' => 45 ] );
$GLOBALS['POSTS_STORE'][603] = [ 'ID' => 603, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Noon', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 86400 ) ];
$GLOBALS['POST_META_STORE'][603] = [ '_presshub_briefing_date' => $today, '_presshub_briefing_type' => 'text', '_presshub_briefing_edition' => 'noon' ];
$GLOBALS['GET_POSTS_RESULT'] = [ 603 ];
$queue_openai( [ wp_json_encode( [ 'topics' => [], 'reason' => 'Ήσυχη μέρα.' ], JSON_UNESCAPED_UNICODE ) ] );
$RA::handle_tick();
rp_check( 'noon briefing does not trigger a research run', null === $RA::get_run_state( $today ) );
// Feature off: even a ready morning pipeline starts nothing automatically.
$reset_world( [ 'presshub_ai_research_articles_enabled' => 0 ] );
$GLOBALS['POSTS_STORE'][604] = [ 'ID' => 604, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Brief', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 86400 ) ];
$GLOBALS['POST_META_STORE'][604] = [ '_presshub_briefing_date' => $today, '_presshub_briefing_type' => 'text', '_presshub_briefing_edition' => 'morning' ];
$GLOBALS['POSTS_STORE'][605] = [ 'ID' => 605, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Pod', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ];
$GLOBALS['POST_META_STORE'][605] = [ '_presshub_briefing_date' => $today, '_presshub_briefing_type' => 'podcast', '_presshub_briefing_edition' => 'morning' ];
$GLOBALS['GET_POSTS_RESULT'] = [ 604, 605 ];
$RA::handle_tick();
rp_check( 'watchdog starts nothing automatically while the enable switch is off', null === $RA::get_run_state( $today ) );

// ---------------------------------------------------------------------
// 4. Category assigned to the working post.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_research_articles_category' => 7 ] );
$GLOBALS['TERMS_STORE'] = [ (object) [ 'term_id' => 7, 'name' => 'Τοπικά', 'slug' => 'topika' ] ];
$cat_id = $RA::ensure_working_post( $date, $topic );
rp_check( 'working post gets the configured research category', is_int( $cat_id ) && in_array( 7, array_map( 'intval', (array) ( $GLOBALS['POSTS_STORE'][ $cat_id ]['post_category'] ?? [] ) ), true ) );
$reset_world( [] );
$cat_id0 = $RA::ensure_working_post( $date, $topic );
rp_check( 'category 0 leaves the post on the site default (no post_category)', is_int( $cat_id0 ) && empty( $GLOBALS['POSTS_STORE'][ $cat_id0 ]['post_category'] ) );

// ---------------------------------------------------------------------
// 5. #475 (D1): Orchestrator articles always stay Pending until unanimous
//    approval; shared publish slot helper skips taken slots; D17 image
//    failure keeps Pending with a recorded warning.
// ---------------------------------------------------------------------
$orch_ready = wp_json_encode( [ 'decision' => 'ready', 'reason' => 'ready', 'issues' => [], 'open_doubts' => [], 'waivers' => [ 'fact_check' => [ 'waived' => true, 'reason' => 'Test fixture' ], 'legal_review' => [ 'waived' => true, 'reason' => 'Test fixture' ] ] ], JSON_UNESCAPED_UNICODE );
$reset_world( [ 'presshub_ai_research_articles_stagger_min' => 90 ] );
$seed_state( $date );
$queue_openai( [ $orch_ready, $article_json( 'Άρθρο με αναμονή έγκρισης' ) ] );
$RA::step( $date );
$st = $RA::get_run_state( $date );
$pid_sched = (int) ( $st['topics'][0]['post_id'] ?? 0 );
$sched_row = $GLOBALS['POSTS_STORE'][ $pid_sched ] ?? [];
rp_check( 'orchestrator article stays Pending until unanimous approver approval', $pid_sched > 0 && 'pending' === ( $sched_row['post_status'] ?? '' ) && 'orchestrator' === ( $st['topics'][0]['path'] ?? '' ) );
$slot_public = false;
if ( method_exists( $A, 'next_publish_slot' ) ) {
    $rm = new ReflectionMethod( $A, 'next_publish_slot' );
    $slot_public = $rm->isPublic();
}
$slot1 = $slot_public ? $A::next_publish_slot( 776 ) : 0;
$slot2 = $slot_public ? $A::next_publish_slot( 777 ) : 0;
rp_check( 'shared publish slot helper skips taken future slot without colliding or backdating', $slot_public && $slot1 >= time() + 90 * 60 - 5 && $slot2 >= $slot1 + 90 * 60 - 5 );
// D17: images on and the image fails -> stay Pending + warning.
$reset_world( [ 'presshub_ai_research_articles_stagger_min' => 0, 'presshub_ai_image_feature_enabled' => 1 ] );
$seed_state( $date );
$queue_openai( [ $orch_ready, $article_json( 'Άρθρο χωρίς εικόνα' ), new WP_Error( 'image_down', 'Η υπηρεσία εικόνας δεν απάντησε.' ) ] );
$RA::step( $date );
$st_img = $RA::get_run_state( $date );
$pid_img = (int) ( $st_img['topics'][0]['post_id'] ?? 0 );
$warn = $pid_img > 0 ? (string) get_post_meta( $pid_img, '_presshub_research_article_warning', true ) : '';
rp_check( 'D17 image failure keeps the article Pending with a recorded warning', $pid_img > 0 && 'pending' === ( $GLOBALS['POSTS_STORE'][ $pid_img ]['post_status'] ?? '' ) && '' !== $warn );

// ---------------------------------------------------------------------
// 6. Research social tag (D4): prefilled research-<story_key> tag, no AI
//    tag call, and the three repeat cases against the story ledger.
// ---------------------------------------------------------------------
$reset_world( [] );
$GLOBALS['OPTIONS_STORE']['presshub_social_story_repeat_hours'] = 36;
$seed_state( $date );
$queue_openai( [ $orch_ready, $article_json( 'Άρθρο για κοινωνικά' ) ] );
$RA::step( $date );
$st_soc = $RA::get_run_state( $date );
$pid_soc = (int) ( $st_soc['topics'][0]['post_id'] ?? 0 );
$tag = $pid_soc > 0 ? get_post_meta( $pid_soc, '_presshub_social_story', true ) : null;
rp_check( 'draft pre-fills the research-keyed social story tag', is_array( $tag ) && 'research-roads' === ( $tag['story_key'] ?? '' ) && 'Άρθρο για κοινωνικά' === ( $tag['topic'] ?? '' ) && '' === ( $tag['whats_new'] ?? 'x' ) && '' === ( $tag['dev_hash'] ?? 'x' ) );
$ai_calls = 0;
PressHub_Social_Post_Gate::set_ai_caller( function () use ( &$ai_calls ) {
    $ai_calls++;
    return new WP_Error( 'should_not_ask', 'not asked' );
} );
$from_gate = $pid_soc > 0 ? PressHub_Social_Post_Gate::tag_post( $pid_soc ) : null;
rp_check( 'tag_post returns the prefilled tag without calling the AI', 0 === $ai_calls && is_array( $from_gate ) && 'research-roads' === ( $from_gate['story_key'] ?? '' ) );
PressHub_Social_Post_Gate::set_ai_caller( null );
$told_entry = static function ( string $key, string $topic, string $whats_new = '' ): array {
    return [ 'key' => $key, 'topic' => $topic, 'hook' => '', 'whats_new' => $whats_new, 'dev_hash' => '', 'platform' => 'twitter', 'post_id' => 900, 'job_id' => 1, 'when' => time() - 600, 'format' => 'post', 'status' => 'published' ];
};
$short = static function ( string $key, string $whats_new = '' ): array {
    return [ 'story_key' => $key, 'topic' => 'Θέμα', 'whats_new' => $whats_new ];
};
$memory = [];
rp_check( 'briefing key and research key coexist (deep dive allowed)', [] === PressHub_Social_Story_Check::find_repeats( [ $short( 'research-roads' ) ], [ $told_entry( 'roads', 'Δρόμοι' ) ], $memory ) );
rp_check( 'same research key without a new development is a repeat', count( PressHub_Social_Story_Check::find_repeats( [ $short( 'research-roads' ) ], [ $told_entry( 'research-roads', 'Δρόμοι' ) ], $memory ) ) === 1 );
rp_check( 'same research key with a concrete new development is allowed', [] === PressHub_Social_Story_Check::find_repeats( [ $short( 'research-roads', 'Νέα απόφαση δήμου' ) ], [ $told_entry( 'research-roads', 'Δρόμοι' ) ], $memory ) );

// ---------------------------------------------------------------------
// 6b. Prune drops old morning-completion markers, keeps recent ones.
// ---------------------------------------------------------------------
$reset_world( [] );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_pipeline_fired'] = [ '2026-12-01' => 100, '2026-12-29' => 200 ];
$RA::prune( '2026-12-30' );
$fired_after = $GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_pipeline_fired'] ?? [];
rp_check( 'prune removes old morning-completion markers and keeps recent ones', ! isset( $fired_after['2026-12-01'] ) && isset( $fired_after['2026-12-29'] ) );

// ---------------------------------------------------------------------
// 7. Setup Check reports a missing Web research key while the feature is on.
// ---------------------------------------------------------------------
$reset_world( [ 'presshub_ai_research_articles_enabled' => 0 ] );
$GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'] = [
    [ 'id' => 'openai-main', 'type' => 'openai', 'name' => 'OpenAI', 'enabled' => true, 'api_key' => 'sk-test', 'default_model' => 'gpt-4o', 'available_models' => [ 'gpt-4o' ] ],
    [ 'id' => 'gemini-main', 'type' => 'gemini', 'name' => 'Gemini', 'enabled' => true, 'api_key' => '', 'default_model' => 'gemini-3.1-flash', 'available_models' => [ 'gemini-3.1-flash' ] ],
];
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_search_provider'] = 'gemini-main';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_search_mode']    = 'gemini_search';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_search_model']   = 'gemini-3.1-flash';
$ptexts = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
rp_check( 'Setup Check ignores web search readiness while research articles are off', false === stripos( $ptexts, 'research articles' ) && false === stripos( $ptexts, 'web search' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_enabled'] = 1;
$problems = PressHub_Setup_Check::problems();
$hit = null;
foreach ( $problems as $problem ) {
    if ( false !== stripos( (string) ( $problem['text'] ?? '' ), 'research articles' ) && false !== stripos( (string) ( $problem['text'] ?? '' ), 'web search' ) ) {
        $hit = $problem;
        break;
    }
}
rp_check( 'Setup Check reports the missing Web research key while the feature is on', is_array( $hit ) && false !== stripos( (string) ( $hit['url'] ?? '' ), 'section=' ) && '' !== (string) ( $hit['link'] ?? '' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'][1]['api_key'] = 'AIzaSyTESTKEY0000000000000000000000001';
$ptexts = implode( ' | ', array_column( PressHub_Setup_Check::problems(), 'text' ) );
rp_check( 'Setup Check clears the Web research problem once the key is present', false === stripos( $ptexts, 'web search cannot run' ) );

if ( $failures > 0 ) {
    echo "ResearchPublishingTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ResearchPublishingTest: ALL {$checks} CHECKS PASSED\nOK\n";
