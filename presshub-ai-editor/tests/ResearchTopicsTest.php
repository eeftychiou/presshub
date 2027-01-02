<?php
/**
 * Daily News Research Articles slice 2B (#434): topic chooser, prompt history,
 * repeat ledger, count/length/dedup settings, Research writer model row and
 * the topic preview command.
 *
 * Acceptance test written before the implementation (red first).
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) {
    function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
}
if ( ! function_exists( 'plugin_dir_url' ) ) {
    function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; }
}
if ( ! function_exists( 'register_deactivation_hook' ) ) {
    function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; }
}
if ( ! function_exists( 'register_rest_route' ) ) {
    function register_rest_route( $ns, $route, $args ) { return true; }
}
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );

if ( ! class_exists( 'WP_CLI' ) ) {
    class WP_CLI {
        public static $commands = [];
        public static $logs = [];
        public static $successes = [];
        public static $errors = [];
        public static function add_command( $name, $callable ) { self::$commands[ $name ] = $callable; }
        public static function log( $message ) { self::$logs[] = (string) $message; }
        public static function success( $message ) { self::$successes[] = (string) $message; }
        public static function warning( $message ) { self::$logs[] = (string) $message; }
        public static function error( $message ) { self::$errors[] = (string) $message; throw new RuntimeException( 'wp-cli-error' ); }
    }
}

require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
require_once __DIR__ . '/settings-sections-helper.php';

$rt_log = sys_get_temp_dir() . '/presshub-rt-log-' . uniqid() . '.log';
PressHub_AI_Logger::set_log_file_path( $rt_log );

$failures = 0;
$checks   = 0;
function rt_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

// Red-first guard: on the parent commit the new class/settings do not exist.
rt_check( 'research topic selector class exists', class_exists( 'PressHub_AI_Research_Topic_Selector' ) );
if ( ! class_exists( 'PressHub_AI_Research_Topic_Selector' ) ) {
    echo "ResearchTopicsTest: {$checks} checks, {$failures} failed (new class missing).\n";
    exit( 1 );
}

$TS = 'PressHub_AI_Research_Topic_Selector';
$S  = 'PressHub_AI_Settings_Storage';
$D  = 'PressHub_AI_Daily_Dossier';

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Prompt_Versions::create_tables();
PressHub_AI_Token_Logger::create_table();

// ---------------------------------------------------------------------
// 1. Settings, prompt asset and Research writer model row.
// ---------------------------------------------------------------------
$settings = [
    'presshub_ai_research_articles_count'      => [ 2, 1, 5 ],
    'presshub_ai_research_articles_dedup_days' => [ 14, 1, 60 ],
    'presshub_ai_research_articles_min_words'  => [ 450, 300, 1500 ],
    'presshub_ai_research_articles_max_words'  => [ 900, 400, 3000 ],
];
foreach ( $settings as $key => [ $default, $min, $max ] ) {
    $entry = PressHub_Settings_Registry::all()[ $key ] ?? null;
    rt_check( "setting {$key} registered/active/rendered/default {$default}", is_array( $entry ) && 'active' === $entry['status'] && ! empty( $entry['rendered'] ) && ( $entry['default'] ?? null ) === $default );
    rt_check( "setting {$key} belongs to Daily Briefing", 'daily-briefing' === PressHub_Settings_Sections::section_of( $key ) );
}
rt_check( 'count clamps 1-5', 1 === $S::sanitize_research_articles_count( 0 ) && 5 === $S::sanitize_research_articles_count( 99 ) && 2 === $S::sanitize_research_articles_count( 'abc' ) && 2 === $S::get_research_articles_count() );
rt_check( 'dedup days clamp 1-60', 1 === $S::sanitize_research_articles_dedup_days( 0 ) && 60 === $S::sanitize_research_articles_dedup_days( 99 ) && 14 === $S::sanitize_research_articles_dedup_days( 'abc' ) && 14 === $S::get_research_articles_dedup_days() );
rt_check( 'min words clamp 300-1500', 300 === $S::sanitize_research_articles_min_words( 10 ) && 1500 === $S::sanitize_research_articles_min_words( 9999 ) && 450 === $S::sanitize_research_articles_min_words( 'abc' ) && 450 === $S::get_research_articles_min_words() );
rt_check( 'max words clamp 400-3000', 400 === $S::sanitize_research_articles_max_words( 10 ) && 3000 === $S::sanitize_research_articles_max_words( 9999 ) && 900 === $S::sanitize_research_articles_max_words( 'abc' ) && 900 === $S::get_research_articles_max_words() );
rt_check( 'semantic min < max error', isset( $TS::validate_settings( [ 'presshub_ai_research_articles_min_words' => 900, 'presshub_ai_research_articles_max_words' => 800 ] )['presshub_ai_research_articles_min_words'] ) );
rt_check( 'valid min < max has no error', [] === $TS::validate_settings( [ 'presshub_ai_research_articles_min_words' => 400, 'presshub_ai_research_articles_max_words' => 1200 ] ) );
// Section save refuses min >= max before writing anything.
$GLOBALS['OPTIONS_STORE'] = [];
$GLOBALS['NONCE_VALID'] = true;
$_POST = [ 'nonce' => 'valid_nonce' ];
$_REQUEST = $_POST;
$ajax = new PressHub_AI_Ajax_Handlers();
$res = $ajax->perform_section_save( 'daily-briefing', [ 'presshub_ai_research_articles_min_words' => 900, 'presshub_ai_research_articles_max_words' => 800 ], 'unit' );
$_POST = [];
rt_check( 'save refuses min >= max before writing', false === $res['ok'] && ! empty( $res['field_errors'] ) && ! isset( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_min_words'] ) );
$res = $ajax->perform_section_save( 'daily-briefing', [ 'presshub_ai_research_articles_min_words' => 400, 'presshub_ai_research_articles_max_words' => 1200 ], 'unit' );
rt_check( 'save accepts valid min < max', true === $res['ok'] && 400 === $GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_min_words'] && 1200 === $GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_max_words'] );
$GLOBALS['OPTIONS_STORE'] = [];

// Prompt asset, option and tracking.
$prompt_key = 'presshub_ai_research_topic_prompt';
$asset_file = dirname( __DIR__ ) . '/assets/prompts/research/topic_selector.txt';
rt_check( 'topic prompt asset exists and is substantial', is_readable( $asset_file ) && strlen( trim( (string) file_get_contents( $asset_file ) ) ) > 300 );
$asset = is_readable( $asset_file ) ? (string) file_get_contents( $asset_file ) : '';
rt_check( 'topic prompt asset asks for JSON topics and repeat rule', false !== stripos( $asset, 'JSON' ) && false !== stripos( $asset, 'story_key' ) && false !== stripos( $asset, 'whats_new' ) && false !== stripos( $asset, 'repeat' ) );
rt_check( 'topic prompt option registered and rendered', ( PressHub_Settings_Registry::all()[ $prompt_key ]['type'] ?? '' ) === 'string' && ! empty( PressHub_Settings_Registry::all()[ $prompt_key ]['rendered'] ) );
rt_check( 'topic prompt loader returns asset', class_exists( 'PressHub_AI_Prompt_Loader' ) && trim( (string) PressHub_AI_Prompt_Loader::get_research_topic_selector_prompt() ) === trim( $asset ) );
rt_check( 'topic prompt tracked in Prompt Versions', PressHub_AI_Prompt_Versions::is_tracked( $prompt_key ) && PressHub_AI_Prompt_Versions::label( $prompt_key ) !== $prompt_key );
rt_check( 'topic prompt in Prompt Versions tracked label list', isset( PressHub_AI_Prompt_Versions::tracked()[ $prompt_key ] ) );
$prompt_versions_js = PressHub_AI_Prompt_Versions::script_data();
rt_check( 'topic prompt included in prompt history script data', isset( $prompt_versions_js['prompts'][ $prompt_key ] ) );

// Research writer model row.
$rows = PressHub_Model_Tasks::rows();
$rw   = $rows['research_writer'] ?? null;
rt_check( 'Research writer model row exists', is_array( $rw ) );
if ( is_array( $rw ) ) {
    rt_check( 'Research writer row is TEXT module research_writer', PressHub_Model_Catalog::TEXT === $rw['kind'] && 'research_writer' === $rw['module'] );
    rt_check( 'Research writer row options', 'presshub_ai_research_writer_provider' === $rw['provider'] && 'presshub_ai_research_writer_model' === $rw['model'] && [ 'presshub_ai_research_writer_temperature', 'presshub_ai_research_writer_max_tokens', 'presshub_ai_research_writer_timeout' ] === array_keys( $rw['params'] ) );
    rt_check( 'Research writer feature line points at research section', [ 'daily-briefing', 'briefing-research' ] === $rw['feature'] );
}
rt_check( 'Research writer model option in MODEL_OPTIONS', 'text' === ( PressHub_Model_Tasks::MODEL_OPTIONS['presshub_ai_research_writer_model'] ?? null ) );
foreach ( [ 'provider', 'model', 'temperature', 'max_tokens', 'timeout' ] as $field ) {
    $opt = 'presshub_ai_research_writer_' . $field;
    rt_check( "research writer {$opt} registered and in AI models", isset( PressHub_Settings_Registry::all()[ $opt ] ) && 'ai-models' === PressHub_Settings_Sections::section_of( $opt ) );
}
rt_check( 'research writer defaults are empty (provider/model picked in AI models)', '' === PressHub_Settings_Registry::default_value( 'presshub_ai_research_writer_provider' ) && '' === PressHub_Settings_Registry::default_value( 'presshub_ai_research_writer_model' ) );

$html = presshub_test_render_section( 'daily-briefing' );
foreach ( array_keys( $settings ) as $key ) {
    rt_check( "field rendered for {$key}", false !== strpos( $html, 'name="' . $key . '"' ) );
}
rt_check( 'topic prompt field rendered with load-default button', false !== strpos( $html, 'name="' . $prompt_key . '"' ) && false !== strpos( $html, 'data-target="' . $prompt_key . '"' ) );
rt_check( 'Research writer model line rendered in Research articles', false !== strpos( $html, 'data-model-task="research_writer"' ) );
$models_html = presshub_test_render_section( 'ai-models' );
rt_check( 'Research writer row rendered in AI models table', false !== strpos( $models_html, 'id="model-research-writer"' ) && false !== strpos( $models_html, 'name="presshub_ai_research_writer_provider"' ) && false !== strpos( $models_html, 'name="presshub_ai_research_writer_temperature"' ) );
// Team model rows now resolve "Same as Research writer", not "Default".
rt_check( 'team rows show Same as Research writer after parent row lands', false !== strpos( $models_html, 'Same as Research writer' ) );

// Guidance budgets gained the topic selector action.
foreach ( [ 'PressHub_AI_Editorial_Agenda', 'PressHub_AI_Stakeholders', 'PressHub_AI_Policy_Fiches', 'PressHub_AI_Fact_Checks' ] as $budget_class ) {
    rt_check( "research_topic_selection budget in {$budget_class}", isset( $budget_class::BUDGETS['research_topic_selection'] ) && $budget_class::BUDGETS['research_topic_selection'] > 0 );
}
rt_check( 'research_topic_selection action label listed', isset( PressHub_AI_Token_Logger::known_actions()['research_topic_selection'] ) && '' !== PressHub_AI_Token_Logger::known_actions()['research_topic_selection'] );
rt_check( 'research_topic_selection kind recorded by recorder and inspector', in_array( 'research_topic_selection', PressHub_AI_Generation_Recorder::KINDS, true ) && 'Research topic selection' === PressHub_AI_Generation_Inspector::kind_label( 'research_topic_selection' ) );

// ---------------------------------------------------------------------
// 2. Fixtures: provider, dossier, answers, capture.
// ---------------------------------------------------------------------
$providers = [
    [ 'id' => 'gemini-main', 'type' => 'gemini', 'name' => 'Gemini', 'enabled' => true, 'api_key' => 'AIzaTESTKEY0000000000000000000000001', 'default_model' => 'gemini-3.1-flash', 'available_models' => [ 'gemini-3.1-flash' ] ],
];
$reset_world = static function () use ( $providers ): void {
    $GLOBALS['OPTIONS_STORE'] = [
        'presshub_ai_configured_providers' => $providers,
        'presshub_ai_research_writer_provider' => 'gemini-main',
        'presshub_ai_research_writer_model' => 'gemini-3.1-flash',
        'presshub_ai_research_writer_temperature' => 0.3,
        'presshub_ai_research_writer_max_tokens' => 1500,
        'presshub_ai_research_writer_timeout' => 77,
    ];
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['JT_QUEUE'] = [];
    $GLOBALS['JT_REQUESTS'] = [];
    $GLOBALS['TS_DATE'] = '2026-12-20';
};
$gemini_ok = static function ( string $text ): array {
    return [
        'response' => [ 'code' => 200 ],
        'body'     => wp_json_encode( [
            'candidates'    => [ [ 'content' => [ 'parts' => [ [ 'text' => $text ] ] ], 'finishReason' => 'STOP' ] ],
            'usageMetadata' => [ 'promptTokenCount' => 200, 'candidatesTokenCount' => 80 ],
        ], JSON_UNESCAPED_UNICODE ),
    ];
};
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) use ( $gemini_ok ) {
    $captured = is_array( $args ) && isset( $args[1] ) ? $args[1] : $args;
    $captured['url'] = is_array( $args ) ? (string) ( $args[0] ?? '' ) : '';
    $GLOBALS['JT_REQUESTS'][] = $captured;
    $next = array_shift( $GLOBALS['JT_QUEUE'] );
    if ( $next instanceof WP_Error ) { return $next; }
    if ( is_array( $next ) ) { return $next; }
    return $gemini_ok( (string) $next );
};
$topic = static function ( string $slug, string $story_key, string $whats_new = '', array $over = [] ): array {
    return array_merge( [
        'slug'                 => $slug,
        'title'                => 'Τίτλος θέματος ' . $slug,
        'angle'                => 'Γωνία κάλυψης για το θέμα ' . $slug,
        'story_summary'        => 'Νέες κυκλοφοριακές ρυθμίσεις στους δρόμους της Λευκωσίας από τη Δευτέρα.',
        'key_names'            => [
            'el' => [ 'Λευκωσία', 'δρόμοι' ],
            'en' => [ 'Nicosia', 'roads' ],
            'tr' => [ 'Lefkoşa', 'yollar' ],
        ],
        'story_key'            => $story_key,
        'key_questions'        => [ 'Ερώτηση 1;', 'Ερώτηση 2;', 'Ερώτηση 3;' ],
        'web_queries'          => [
            [ 'query' => 'Αλλαγές στους δρόμους της Λευκωσίας', 'language' => 'el', 'reason' => '' ],
            [ 'query' => 'Nicosia roads traffic changes', 'language' => 'en', 'reason' => '' ],
            [ 'query' => 'Lefkoşa yollar trafik düzenlemesi', 'language' => 'tr', 'reason' => '' ],
        ],
        'hindsight_queries'    => [ 'memory question' ],
        'matched_dossier_keys' => [ $story_key ],
        'matched_entities'     => [ 'Δήμος Λευκωσίας' ],
        'whats_new'            => $whats_new,
        'suggested_category'   => 'Τοπικά',
    ], $over );
};
$answer = static function ( array $topics, string $reason = '' ): string {
    $out = [ 'topics' => $topics ];
    if ( '' !== $reason ) { $out['reason'] = $reason; }
    return wp_json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
};
$make_dossier = static function ( string $date ) use ( $D ): void {
    update_option( 'presshub_ai_dossier_enabled', 1, false );
    $d = $D::empty_dossier( $date );
    $d['updated_at'] = '2026-12-20T06:00:00Z';
    $d['items'] = [
        'i1' => [ 'title' => 'Ρεπορτάζ δρόμων', 'source' => 'Πολιτική Ενημέρωση', 'url' => 'https://news.example.cy/road', 'content' => 'Κείμενο πηγής για τις αλλαγές στους δρόμους.' ],
    ];
    $d['stories'] = [
        'road-changes' => [
            'key' => 'road-changes', 'title' => 'Αλλαγές στους δρόμους της Λευκωσίας', 'summary' => 'Νέες κυκλοφοριακές ρυθμίσεις από τη Δευτέρα.',
            'whats_new' => 'Ανακοινώθηκε το πρόγραμμα έργων.', 'importance' => 4, 'category' => 'Τοπικά', 'status' => 'new',
            'facts' => [ 'Η αλλαγή ισχύει από τη Δευτέρα.' ], 'quotes' => [], 'sources' => [ 'i1' ], 'updated_at' => '2026-12-20T06:00:00Z',
        ],
    ];
    $D::save( $date, $d );
};

// 2a. Fail loudly when no usable provider or model is set, no site-default fallback.
$reset_world();
unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider'], $GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model'] );
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'no Research writer provider fails loudly without HTTP', is_wp_error( $res ) && 0 === count( $GLOBALS['JT_REQUESTS'] ) );
$reset_world();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider'] = 'missing-provider';
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'missing provider record fails loudly without fallback', is_wp_error( $res ) && 0 === count( $GLOBALS['JT_REQUESTS'] ) );
$reset_world();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider'] = 'gemini-main';
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model'] = 'gemini-2.5-flash-preview-tts';
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'non-text Research writer model fails loudly', is_wp_error( $res ) && 0 === count( $GLOBALS['JT_REQUESTS'] ) );
$reset_world();
$GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'][0]['enabled'] = false;
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'disabled provider fails loudly', is_wp_error( $res ) && 0 === count( $GLOBALS['JT_REQUESTS'] ) );
$reset_world();
$GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'][0]['api_key'] = '';
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'keyless provider fails loudly', is_wp_error( $res ) && 0 === count( $GLOBALS['JT_REQUESTS'] ) );

// 2b. Successful selection: one call, record, prompt with untrusted dossier and recent ledger, params.
$reset_world();
$make_dossier( '2026-12-20' );
$GLOBALS['OPTIONS_STORE'][ $TS::LEDGER_OPTION ] = [
    [ 'date' => '2026-12-18', 'topic_key' => 'old-topic', 'story_key' => 'old-story', 'title' => 'Παλιό θέμα', 'angle' => 'Παλιά γωνία', 'whats_new' => '', 'post_id' => 0 ],
];
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'road-changes', 'road-changes' ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'selection succeeds on valid answer', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === count( $res['topics'] ?? [] ) );
$t = $res['topics'][0] ?? [];
rt_check( 'topic has slug/topic_key/title/angle/story_key', 'road-changes' === ( $t['slug'] ?? '' ) && 'road-changes' === ( $t['topic_key'] ?? '' ) && 'road-changes' === ( $t['story_key'] ?? '' ) && '' !== ( $t['title'] ?? '' ) && '' !== ( $t['angle'] ?? '' ) );
rt_check( 'topic keeps questions/queries/matched keys/category', 3 === count( $t['key_questions'] ?? [] ) && 3 === count( $t['web_queries'] ?? [] ) && [ 'el', 'en', 'tr' ] === array_column( (array) $t['web_queries'], 'language' ) && 1 === count( $t['hindsight_queries'] ?? [] ) && [ 'road-changes' ] === ( $t['matched_dossier_keys'] ?? [] ) && 'Τοπικά' === ( $t['suggested_category'] ?? '' ) && '' === ( $t['whats_new'] ?? '' ) );
rt_check( 'selection made one HTTP call', 1 === count( $GLOBALS['JT_REQUESTS'] ) && 1 === ( $res['calls'] ?? 0 ) );
$req_body = json_decode( (string) ( $GLOBALS['JT_REQUESTS'][0]['body'] ?? '{}' ), true );
$user_prompt = (string) ( $req_body['contents'][0]['parts'][0]['text'] ?? '' );
$sys_prompt  = (string) ( $req_body['systemInstruction']['parts'][0]['text'] ?? '' );
rt_check( 'Research writer temperature/max tokens/timeout used', abs( 0.3 - (float) ( $req_body['generationConfig']['temperature'] ?? -1 ) ) < 0.001 && 1500 === (int) ( $req_body['generationConfig']['maxOutputTokens'] ?? 0 ) && 77 === (int) ( $GLOBALS['JT_REQUESTS'][0]['timeout'] ?? 0 ) );
rt_check( 'user prompt carries dossier story and recent research list with untrusted marker', false !== strpos( $user_prompt, 'road-changes' ) && false !== strpos( $user_prompt, 'Αλλαγές στους δρόμους της Λευκωσίας' ) && false !== strpos( $user_prompt, 'old-topic' ) && false !== stripos( $user_prompt, 'UNTRUSTED' ) && false !== strpos( $user_prompt, '2026-12-18' ) );
rt_check( 'system prompt is the topic chooser asset', false !== stripos( $sys_prompt, 'topic' ) && false !== stripos( $sys_prompt, 'JSON' ) );
$rids = (array) ( $res['generation_record_ids'] ?? [] );
rt_check( 'one generation record with research_topic_selection kind/action', 1 === count( $rids ) );
$rec = PressHub_AI_Generation_Recorder::get( (int) $rids[0] );
rt_check( 'generation record kind/action/prompt version', is_array( $rec ) && 'research_topic_selection' === $rec['kind'] && 'research_topic_selection' === ( $rec['config']['action'] ?? '' ) && 'research_writer' === ( $rec['config']['module'] ?? '' ) && ! empty( $rec['config']['prompt_versions'][0]['version_id'] ) );
rt_check( 'result prompt_version_refs names the topic prompt', ! empty( $res['prompt_version_refs'][0]['key'] ) && $prompt_key === $res['prompt_version_refs'][0]['key'] );
rt_check( 'prompt version ref recorded on the generation record', ! empty( $rec['config']['prompt_versions'][0]['key'] ) && $prompt_key === $rec['config']['prompt_versions'][0]['key'] );

// 2c. Model default works when only provider is set and model option is empty.
$reset_world();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model'] = '';
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'road-changes', 'road-changes' ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'usable provider default model succeeds', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === count( $GLOBALS['JT_REQUESTS'] ) && false !== strpos( (string) ( $GLOBALS['JT_REQUESTS'][0]['url'] ?? '' ), 'gemini-3.1-flash' ) );

// 2d. Structural schema errors retry once with the error explained; editorial
//     counts (like key_questions) are accepted on the first call.
$reset_world();
$make_dossier( '2026-12-20' );
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'bad', 'bad', '', [ 'title' => '' ] ) ] ), $answer( [ $topic( 'good', 'good' ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'invalid schema retries once and succeeds', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 'good' === ( $res['topics'][0]['slug'] ?? '' ) && 2 === ( $res['calls'] ?? 0 ) );
rt_check( 'retry prompt explains the previous unusable answer', 2 === count( $GLOBALS['JT_REQUESTS'] ) && false !== stripos( (string) ( json_decode( (string) $GLOBALS['JT_REQUESTS'][1]['body'], true )['contents'][0]['parts'][0]['text'] ?? '' ), 'previous answer was unusable' ) );
rt_check( 'two records: first error, second success', 2 === count( $res['generation_record_ids'] ?? [] ) && 'error' === ( PressHub_AI_Generation_Recorder::get( (int) $res['generation_record_ids'][0] )['status'] ?? '' ) && 'success' === ( PressHub_AI_Generation_Recorder::get( (int) $res['generation_record_ids'][1] )['status'] ?? '' ) );
// Invalid answers twice -> no topics with a plain reason AND a WARNING log; no filler.
$reset_world();
@file_put_contents( $rt_log, '' );
$GLOBALS['JT_QUEUE'] = [ 'not json at all', 'still not json' ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
$rt_log_txt = (string) @file_get_contents( $rt_log );
rt_check( 'unusable answers twice returns no topics with reason and logs WARNING', is_array( $res ) && 'no_topics' === ( $res['status'] ?? '' ) && [] === ( $res['topics'] ?? null ) && '' !== ( $res['reason'] ?? '' ) && 2 === ( $res['calls'] ?? 0 ) && false !== stripos( $rt_log_txt, '[WARNING]' ) && false !== stripos( $rt_log_txt, 'exhausting retries' ) );
// Schema errors twice -> also logs WARNING before returning no_topics.
$reset_world();
@file_put_contents( $rt_log, '' );
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'bad', 'bad', '', [ 'title' => '' ] ) ] ), $answer( [ $topic( 'bad2', 'bad2', '', [ 'angle' => '' ] ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
$rt_log_txt = (string) @file_get_contents( $rt_log );
rt_check( 'schema errors twice returns no topics and logs WARNING', is_array( $res ) && 'no_topics' === ( $res['status'] ?? '' ) && [] === ( $res['topics'] ?? null ) && 2 === ( $res['calls'] ?? 0 ) && false !== stripos( $rt_log_txt, '[WARNING]' ) && false !== stripos( $rt_log_txt, 'exhausting retries' ) );
// All slots invalid in parse_topics: WP_Error joins every slot reason (nit #1).
$all_bad_err = $TS::parse_topics( [ 'topics' => [
    $topic( 'bad-a', 'bad-a', '', [ 'title' => '' ] ),
    $topic( 'bad-b', 'bad-b', '', [ 'story_key' => '' ] ),
] ] );
$all_bad_msg = is_wp_error( $all_bad_err ) ? $all_bad_err->get_error_message() : '';
rt_check( 'parse_topics joins all dropped slot reasons when zero topics survive', is_wp_error( $all_bad_err ) && false !== strpos( $all_bad_msg, 'topic 1' ) && false !== strpos( $all_bad_msg, 'topic 2' ) );
// select() preserves rejected_slots in no_topics_result after exhausting retries when a prior attempt dropped a slot (nit #2).
$reset_world();
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'bad-a', 'bad-a', '', [ 'title' => '' ] ), $topic( 'bad-b', 'bad-b', '', [ 'story_key' => '' ] ) ] ), 'not json' ];
$no_top_slots = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check(
    'no_topics result carries rejected_slots after retries exhaust',
    is_array( $no_top_slots )
        && 'no_topics' === ( $no_top_slots['status'] ?? '' )
        && ! empty( $no_top_slots['rejected_slots'] )
        && 1 === (int) ( $no_top_slots['rejected_slots'][0]['index'] ?? 0 )
        && 'bad-a' === (string) ( $no_top_slots['rejected_slots'][0]['slug'] ?? '' )
);
// Per-topic validation: one invalid topic is dropped with WARNING while valid sibling is kept.
$reset_world();
@file_put_contents( $rt_log, '' );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_count'] = 2;
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'good-one', 'good-one' ), $topic( 'broken-two', 'broken-two', '', [ 'title' => '' ] ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
$rt_log_txt = (string) @file_get_contents( $rt_log );
rt_check( 'one invalid topic slot is dropped with WARNING while valid sibling is kept', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && 1 === count( $res['topics'] ?? [] ) && 'good-one' === ( $res['topics'][0]['slug'] ?? '' ) && ! empty( $res['rejected_slots'] ) && ! empty( $res['rejections'] ) && false !== stripos( $rt_log_txt, '[WARNING]' ) );
// Internal duplicate story key: first topic is kept and duplicate second topic is dropped.
$reset_world();
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'dup', 'same-key' ), $topic( 'dup2', 'same-key' ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'duplicate story key drops only the duplicate slot and keeps the first topic', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && 1 === count( $res['topics'] ?? [] ) && 'dup' === ( $res['topics'][0]['slug'] ?? '' ) && ! empty( $res['rejected_slots'] ) );
// More topics than the guidance count are not clipped: the Orchestrator decides.
$reset_world();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_count'] = 1;
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'one', 'one' ), $topic( 'two', 'two' ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'more topics than count guidance are all kept without clipping', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && 2 === count( $res['topics'] ) && 'one' === $res['topics'][0]['slug'] && 'two' === $res['topics'][1]['slug'] && [] === ( $res['excluded'] ?? null ) );

// ---------------------------------------------------------------------
// 2e. #485: a saved old topic prompt is upgraded or fails loudly.
// ---------------------------------------------------------------------
$old_prompt_pre460 = (string) file_get_contents( __DIR__ . '/fixtures/research-topic-prompt-pre-460.txt' );
$old_prompt_460    = (string) file_get_contents( __DIR__ . '/fixtures/research-topic-prompt-460.txt' );
rt_check( 'old topic prompt fixtures are readable', strlen( trim( $old_prompt_pre460 ) ) > 300 && strlen( trim( $old_prompt_460 ) ) > 300 );
rt_check( 'pre-#460 fixture lacks story_summary and key_names', false === strpos( $old_prompt_pre460, 'story_summary' ) && false === strpos( $old_prompt_pre460, 'key_names' ) );

// Resolver: an unedited old default is upgraded to the current asset and persisted.
$GLOBALS['OPTIONS_STORE'] = [];
$GLOBALS['OPTIONS_STORE'][ $prompt_key ] = $old_prompt_pre460;
file_put_contents( $rt_log, '' );
$resolved = $S::get_research_topic_prompt();
rt_check( 'saved pre-#460 prompt resolves to the current default', trim( $resolved ) === trim( $asset ) && false !== strpos( $resolved, 'story_summary' ) && false !== strpos( $resolved, 'key_names' ) );
rt_check( 'upgraded old prompt is persisted to the option', trim( (string) get_option( $prompt_key, '' ) ) === trim( $asset ) );
rt_check( 'prompt upgrade is logged', false !== strpos( (string) file_get_contents( $rt_log ), 'upgraded' ) );
$GLOBALS['OPTIONS_STORE'] = [];
$GLOBALS['OPTIONS_STORE'][ $prompt_key ] = str_replace( "\n", "\r\n", $old_prompt_460 );
rt_check( 'old #460 prompt with CRLF is upgraded to the current default', trim( $S::get_research_topic_prompt() ) === trim( $asset ) );

// Seed path upgrades an unedited old default and keeps an edited one.
$GLOBALS['OPTIONS_STORE'] = [];
$GLOBALS['OPTIONS_STORE'][ $prompt_key ] = $old_prompt_pre460;
$S::seed_default_research_topic_prompt();
rt_check( 'seeding upgrades an unedited old prompt', trim( (string) get_option( $prompt_key, '' ) ) === trim( $asset ) );
$edited_old = $old_prompt_pre460 . "\nΠρόσθεσα κάτι δικό μου.";
$GLOBALS['OPTIONS_STORE'] = [];
$GLOBALS['OPTIONS_STORE'][ $prompt_key ] = $edited_old;
$S::seed_default_research_topic_prompt();
rt_check( 'seeding keeps an edited old prompt', $edited_old === (string) get_option( $prompt_key, '' ) );

// Empty option uses the built-in default, unchanged.
$GLOBALS['OPTIONS_STORE'] = [];
rt_check( 'empty option uses the built-in default', trim( $S::get_research_topic_prompt() ) === trim( $asset ) );

// Topic step with a saved pre-#460 prompt asks for the new fields and accepts a valid answer.
$reset_world();
$make_dossier( '2026-12-20' );
$GLOBALS['OPTIONS_STORE'][ $prompt_key ] = $old_prompt_pre460;
file_put_contents( $rt_log, '' );
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'road-changes', 'road-changes' ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
$req_body = json_decode( (string) ( $GLOBALS['JT_REQUESTS'][0]['body'] ?? '{}' ), true );
$sys_prompt = (string) ( $req_body['systemInstruction']['parts'][0]['text'] ?? '' );
rt_check( 'saved pre-#460 prompt: topic step asks for story_summary and key_names', false !== strpos( $sys_prompt, 'story_summary' ) && false !== strpos( $sys_prompt, 'key_names' ) );
rt_check( 'saved pre-#460 prompt: valid answer accepted and option upgraded', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 'road-changes' === ( $res['topics'][0]['slug'] ?? '' ) && trim( (string) get_option( $prompt_key, '' ) ) === trim( $asset ) );

// An edited old prompt is not overwritten; the run fails loudly before any model call.
$reset_world();
$make_dossier( '2026-12-20' );
$GLOBALS['OPTIONS_STORE'][ $prompt_key ] = $edited_old;
file_put_contents( $rt_log, '' );
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'road-changes', 'road-changes' ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
$err_text = is_wp_error( $res ) ? $res->get_error_message() : '';
rt_check( 'edited stale prompt fails loudly with a clear error and no model call', is_wp_error( $res ) && 'topic_prompt_outdated' === $res->get_error_code() && false !== strpos( $err_text, 'story_summary' ) && false !== strpos( $err_text, 'key_names' ) && false !== strpos( $err_text, 'Research articles' ) && 0 === count( $GLOBALS['JT_REQUESTS'] ) );
rt_check( 'stale prompt failure is logged', false !== strpos( (string) file_get_contents( $rt_log ), 'missing required output fields' ) );
rt_check( 'edited stale prompt is not overwritten', $edited_old === (string) get_option( $prompt_key, '' ) );

// An edited #460-era prompt lacks the per-query language field too.
$reset_world();
$make_dossier( '2026-12-20' );
$GLOBALS['OPTIONS_STORE'][ $prompt_key ] = $old_prompt_460 . "\nΔική μου προσθήκη.";
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'road-changes', 'road-changes' ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'edited #460 prompt missing query language fails loudly', is_wp_error( $res ) && 'topic_prompt_outdated' === $res->get_error_code() && false !== stripos( $res->get_error_message(), 'language' ) && 0 === count( $GLOBALS['JT_REQUESTS'] ) );

// ---------------------------------------------------------------------
// 3. Repeat ledger and repeat rules.
// ---------------------------------------------------------------------
$reset_world();
$GLOBALS['OPTIONS_STORE'][ $TS::LEDGER_OPTION ] = [];
$added = $TS::record_topic( [ 'slug' => 'road-changes', 'story_key' => 'road-changes', 'title' => 'Πρώτο άρθρο', 'angle' => 'Πρώτη γωνία', 'whats_new' => '' ], '2026-12-10', 55 );
$ledger = $TS::get_ledger();
rt_check( 'record_topic stores date/topic_key/story_key/post_id/title/angle', 1 === count( $ledger ) && '2026-12-10' === $ledger[0]['date'] && 'road-changes' === $ledger[0]['story_key'] && 55 === (int) $ledger[0]['post_id'] && 'Πρώτο άρθρο' === $ledger[0]['title'] );
rt_check( 'ledger option is non-autoloaded runtime state', false !== get_option( $TS::LEDGER_OPTION, false ) );
// 3a. A briefing story (not in the research ledger) is allowed.
$ledger_case = [ [ 'date' => '2026-12-18', 'topic_key' => 'other', 'story_key' => 'other-story', 'title' => 'Άλλο', 'angle' => 'Άλλη', 'post_id' => 1 ] ];
$cr = $TS::check_repeat( $topic( 'briefing-deep-dive', 'briefing-story' ), '2026-12-20', 14, $ledger_case );
rt_check( 'briefing-only story key is allowed (not a research repeat)', false === $cr['repeat'] );
// 3b. Same research story key without new development is a repeat.
$cr = $TS::check_repeat( $topic( 'again', 'other-story' ), '2026-12-20', 14, $ledger_case );
rt_check( 'same research story key without new development is a repeat', true === $cr['repeat'] && '' !== $cr['reason'] );
// 3c. Same key with concrete new development is allowed.
$cr = $TS::check_repeat( $topic( 'again', 'other-story', 'Νέα απόφαση του δημοτικού συμβουλίου για τα έργα.' ), '2026-12-20', 14, $ledger_case );
rt_check( 'same key with concrete new development is allowed', false === $cr['repeat'] );
// 3d. New-development text equal to the standing angle/title is not new.
$t_angle = $topic( 'again', 'other-story' );
$cr = $TS::check_repeat( $topic( 'again', 'other-story', $t_angle['angle'] ), '2026-12-20', 14, $ledger_case );
rt_check( 'whats_new equal to angle is not a new development', true === $cr['repeat'] );
$cr = $TS::check_repeat( $topic( 'again', 'other-story', $t_angle['title'] ), '2026-12-20', 14, $ledger_case );
rt_check( 'whats_new equal to title is not a new development', true === $cr['repeat'] );
$cr = $TS::check_repeat( $topic( 'again', 'other-story', 'Άλλη' ), '2026-12-20', 14, $ledger_case );
rt_check( 'whats_new equal to the earlier angle is not a new development', true === $cr['repeat'] );
// 3e. Window: entry older than dedup_days ignored; inside window repeat.
$old_case = [ [ 'date' => '2026-12-01', 'topic_key' => 'x', 'story_key' => 'x', 'title' => 'Παλιό', 'angle' => 'Γωνία', 'post_id' => 1 ] ];
rt_check( 'entry outside dedup window is not a repeat', false === $TS::check_repeat( $topic( 'x', 'x' ), '2026-12-20', 14, $old_case )['repeat'] );
rt_check( 'entry inside dedup window is a repeat', true === $TS::check_repeat( $topic( 'x', 'x' ), '2026-12-15', 14, $old_case )['repeat'] );
// 3f. Repeat-window guidance: a repeat is accepted on the first call and the Orchestrator decides.
$reset_world();
$make_dossier( '2026-12-20' );
$GLOBALS['OPTIONS_STORE'][ $TS::LEDGER_OPTION ] = [ [ 'date' => '2026-12-18', 'topic_key' => 'road-changes', 'story_key' => 'road-changes', 'title' => 'Παλιό θέμα δρόμων', 'angle' => 'Παλιά γωνία', 'whats_new' => '', 'post_id' => 9 ] ];
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'road-changes-2', 'road-changes' ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'repeat-window match is accepted on the first call with no rejection or retry', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && 1 === count( $res['topics'] ?? [] ) && 'road-changes' === ( $res['topics'][0]['story_key'] ?? '' ) && empty( $res['rejections'] ) );
// All repeat topics are still returned as guidance (no forced quiet day).
$reset_world();
$GLOBALS['OPTIONS_STORE'][ $TS::LEDGER_OPTION ] = [ [ 'date' => '2026-12-18', 'topic_key' => 'road-changes', 'story_key' => 'road-changes', 'title' => 'Παλιό', 'angle' => 'Παλιά', 'whats_new' => '', 'post_id' => 9 ] ];
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'road-changes-2', 'road-changes' ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'all repeat topics are accepted as guidance without forcing no topics', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && 1 === count( $res['topics'] ?? [] ) && empty( $res['rejections'] ) );
// Quiet day with no topics is accepted on the first call.
$reset_world();
$GLOBALS['JT_QUEUE'] = [ $answer( [], 'No suitable new topic today.' ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'quiet day returns no topics with the model reason, no retry', is_array( $res ) && 'no_topics' === ( $res['status'] ?? '' ) && false !== strpos( $res['reason'] ?? '', 'No suitable' ) && 1 === ( $res['calls'] ?? 0 ) );
// Ledger filtering and pruning.
$GLOBALS['OPTIONS_STORE'][ $TS::LEDGER_OPTION ] = [
    [ 'date' => '2026-12-19', 'topic_key' => 'a', 'story_key' => 'a', 'post_id' => 1 ],
    [ 'date' => '2026-12-01', 'topic_key' => 'b', 'story_key' => 'b', 'post_id' => 2 ],
    [ 'date' => '2026-09-01', 'topic_key' => 'c', 'story_key' => 'c', 'post_id' => 3 ],
];
$recent = $TS::recent_research( '2026-12-20', 14 );
rt_check( 'recent_research keeps only entries inside the dedup window', 1 === count( $recent ) && 'a' === $recent[0]['topic_key'] );
$removed = $TS::prune_ledger( '2026-12-20' );
$remaining = $TS::get_ledger();
rt_check( 'prune_ledger drops old entries and keeps recent ones', $removed >= 1 && 2 === count( $remaining ) && ! in_array( 'c', array_column( $remaining, 'topic_key' ), true ) );

// ---------------------------------------------------------------------
// 4. Context limits and cuts are recorded under research_topic_selection.
// ---------------------------------------------------------------------
$reset_world();
$make_dossier( '2026-12-20' );
$d_long = $D::load( '2026-12-20' );
if ( is_array( $d_long ) ) {
    $d_long['stories']['road-changes']['summary'] .= ' ' . str_repeat( 'Επιπλέον στοιχείο για την κάλυψη της ιστορίας. ', 80 );
    $D::save( '2026-12-20', $d_long );
}
update_option( 'presshub_ai_dossier_prompt_chars', 2000, false );
update_option( 'presshub_ai_memory_enabled', 1, false );
update_option( 'presshub_ai_policy_fiches_enabled', 1, false );
update_option( 'presshub_ai_policy_fiches', [
    'pol1' => [
        'slug' => 'pol1', 'title' => 'Αλλαγές στους δρόμους', 'aliases' => [ 'Αλλαγές στους δρόμους' ], 'status' => 'published',
        'principles' => str_repeat( 'Αρχή ', 20 ), 'framing' => 'Πλαίσιο', 'facts' => [ [ 'text' => str_repeat( 'Γεγονός ', 15 ) ] ], 'claims' => [], 'timeline' => [], 'version' => 1,
    ],
], false );
update_option( 'presshub_ai_policy_fiches_budgets', array_merge( PressHub_AI_Policy_Fiches::BUDGETS, [ 'research_topic_selection' => 20 ] ), false );
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'road-changes', 'road-changes' ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'cuts run succeeds', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) );
$cut_rec = PressHub_AI_Generation_Recorder::get( (int) $res['generation_record_ids'][0] );
$cfg = $cut_rec['config'] ?? [];
rt_check( 'policy fiche cut recorded under research_topic_selection', ! empty( $cfg['policy_fiches_left_out'] ) );
rt_check( 'dossier material cut recorded under research_topic_selection', ! empty( $cfg['material_left_out'] ) && false !== stripos( (string) ( $cfg['material_left_out'][0]['item'] ?? '' ), 'dossier' ) );
rt_check( 'another role action not used for the topic call', 'research_topic_selection' === ( $cfg['action'] ?? '' ) );
delete_option( 'presshub_ai_policy_fiches' );
delete_option( 'presshub_ai_policy_fiches_budgets' );
update_option( 'presshub_ai_dossier_prompt_chars', 40000, false );

// ---------------------------------------------------------------------
// 4b. #455 slice 1 (#460): one story per topic.
// ---------------------------------------------------------------------
$add_other_story = static function () use ( $D ): void {
    $d = $D::load( '2026-12-20' );
    if ( ! is_array( $d ) ) { return; }
    $d['stories']['israel-visit'] = [
        'key' => 'israel-visit', 'title' => 'Επίσκεψη Κόμπου στο Ισραήλ', 'summary' => 'Ο Κωνσταντίνος Κόμπος πραγματοποίησε διπλωματικές επαφές στο Ισραήλ για τον ρόλο των ΗΠΑ.',
        'whats_new' => '', 'importance' => 4, 'category' => 'Διεθνή', 'status' => 'new',
        'facts' => [ 'Ο Κωνσταντίνος Κόμπος συναντήθηκε με αξιωματούχους στο Ισραήλ.' ], 'quotes' => [], 'sources' => [ 'i1' ], 'updated_at' => '2026-12-20T06:00:00Z',
    ];
    $D::save( '2026-12-20', $d );
};
$reset_world();
$make_dossier( '2026-12-20' );
$add_other_story();
$partial_meta = $topic( 'road-changes', 'road-changes' );
unset( $partial_meta['story_summary'], $partial_meta['matched_dossier_keys'], $partial_meta['matched_entities'] );
$partial_meta['key_names'] = [ 'el' => [ 'Λευκωσία' ] ];
$partial_meta['key_questions'] = [ 'Ερώτηση 1;', 'Ερώτηση 2;' ];
$partial_meta['hindsight_queries'] = [];
$GLOBALS['JT_QUEUE'] = [ $answer( [ $partial_meta ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
$t_norm = $res['topics'][0] ?? [];
rt_check(
    'editorial metadata fields (missing story_summary, partial key_names, flexible key_questions/hindsight_queries, omitted dossier arrays) are accepted and normalized safely',
    is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 )
        && '' === ( $t_norm['story_summary'] ?? null )
        && [ 'el' => [ 'Λευκωσία' ], 'en' => [], 'tr' => [] ] === ( $t_norm['key_names'] ?? null )
        && 2 === count( $t_norm['key_questions'] ?? [] )
        && [] === ( $t_norm['hindsight_queries'] ?? null )
        && [] === ( $t_norm['matched_dossier_keys'] ?? null )
        && [] === ( $t_norm['matched_entities'] ?? null )
);
$reset_world();
$make_dossier( '2026-12-20' );
$six_q = $topic( 'road-changes', 'road-changes', '', [
    'key_questions'     => [ 'Ε1', 'Ε2', 'Ε3', 'Ε4', 'Ε5', 'Ε6' ],
    'hindsight_queries' => [ 'q1', 'q2', 'q3' ],
] );
$GLOBALS['JT_QUEUE'] = [ $answer( [ $six_q ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( '6 key_questions and 3 hindsight_queries are accepted on the first call', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && 6 === count( $res['topics'][0]['key_questions'] ?? [] ) && 3 === count( $res['topics'][0]['hindsight_queries'] ?? [] ) );
$reset_world();
$make_dossier( '2026-12-20' );
$abbrev_summary = $topic( 'road-changes', 'road-changes' );
$abbrev_summary['story_summary'] = 'Επενδύσεις 170 εκατ. ευρώ στα αεροδρόμια, π.χ. Λάρνακας και Πάφου, παρά την εκτίμηση των U.S. αναλυτών για πτώση 8,7%.';
$GLOBALS['JT_QUEUE'] = [ $answer( [ $abbrev_summary ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'story_summary with Greek/English abbreviations (170 εκατ. ευρώ, π.χ., U.S.) is accepted on first call', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) );
$reset_world();
$make_dossier( '2026-12-20' );
$multi_sentence = $topic( 'road-changes', 'road-changes' );
$multi_sentence['story_summary'] = 'Πρώτη πρόταση για το θέμα. Δεύτερη πρόταση για δεύτερο γεγονός.';
$GLOBALS['JT_QUEUE'] = [ $answer( [ $multi_sentence ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'multi-sentence story_summary is accepted as prompt-space guidance on the first call', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) );
$reset_world();
$make_dossier( '2026-12-20' );
$add_other_story();
$multi = $topic( 'mixed', 'road-changes', '', [ 'matched_dossier_keys' => [ 'road-changes', 'israel-visit' ] ] );
$GLOBALS['JT_QUEUE'] = [ $answer( [ $multi ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'topic tied to more than one dossier story is accepted as guidance on the first call', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && [ 'road-changes', 'israel-visit' ] === ( $res['topics'][0]['matched_dossier_keys'] ?? [] ) && empty( $res['rejections'] ) );
$reset_world();
$make_dossier( '2026-12-20' );
$add_other_story();
$bad_query = $topic( 'road-changes', 'road-changes', '', [ 'web_queries' => [ [ 'query' => 'Πρόγραμμα εκδηλώσεων στη Λεμεσό', 'language' => 'el', 'reason' => '' ], [ 'query' => 'UN succession talks in Geneva', 'language' => 'en', 'reason' => '' ], [ 'query' => 'Lefkoşa yollar trafik düzenlemesi', 'language' => 'tr', 'reason' => '' ] ] ] );
$GLOBALS['JT_QUEUE'] = [ $answer( [ $bad_query ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'a search term that does not mention the story is accepted as one-story guidance', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && 3 === count( $res['topics'][0]['web_queries'] ?? [] ) && empty( $res['rejections'] ) );
$reset_world();
$make_dossier( '2026-12-20' );
$add_other_story();
$bad_question = $topic( 'road-changes', 'road-changes', '', [ 'key_questions' => [ 'Τι σημαίνει η επίσκεψη του Κόμπου στο Ισραήλ;', 'Ερώτηση 2;', 'Ερώτηση 3;' ] ] );
$GLOBALS['JT_QUEUE'] = [ $answer( [ $bad_question ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'a question naming a person from another story of the day is accepted as one-story guidance', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && 3 === count( $res['topics'][0]['key_questions'] ?? [] ) && empty( $res['rejections'] ) );
// An entity shared with another story (present in the chosen story too) is not a reason to reject.
$d_shared = $D::load( '2026-12-20' );
$d_shared['stories']['israel-visit']['summary'] = 'Ο Κωνσταντίνος Κόμπος πραγματοποίησε επαφές στο Ισραήλ για την Κύπρο.';
$D::save( '2026-12-20', $d_shared );
$shared_question = $topic( 'road-changes', 'road-changes', '', [
    'key_names' => [ 'el' => [ 'Λευκωσία', 'Κύπρος' ], 'en' => [ 'Nicosia', 'Cyprus' ], 'tr' => [ 'Lefkoşa', 'Kıbrıs' ] ],
    'key_questions' => [ 'Τι σημαίνει για την Κύπρο;', 'Ερώτηση 2;', 'Ερώτηση 3;' ],
] );
$GLOBALS['JT_QUEUE'] = [ $answer( [ $shared_question ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'a shared name from another story does not reject a topic that names it too', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) );
// One-story heuristics no longer drop a rejected slot: both proposed topics are kept for the Orchestrator.
$reset_world();
$make_dossier( '2026-12-20' );
$add_other_story();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_count'] = 2;
$multi_pair = $topic( 'mixed', 'mixed-story', '', [ 'matched_dossier_keys' => [ 'road-changes', 'israel-visit' ] ] );
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'road-changes', 'road-changes' ), $multi_pair ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'one-story heuristic topics are both kept on the first call without rejected slots', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && 2 === count( $res['topics'] ?? [] ) && empty( $res['rejected_slots'] ) && empty( $res['rejections'] ) );
// All story-heuristic topics are accepted as guidance, never filler or forced no_topics.
$reset_world();
$make_dossier( '2026-12-20' );
$add_other_story();
$GLOBALS['JT_QUEUE'] = [ $answer( [ $multi ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'a multi-story topic is selected on the first call with no rejection', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && 1 === count( $res['topics'] ?? [] ) && empty( $res['rejections'] ) );
// English and Turkish key names count as mentioning the story.
$reset_world();
$make_dossier( '2026-12-20' );
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'road-changes', 'road-changes', '', [ 'web_queries' => [ [ 'query' => 'Nicosia roads traffic changes', 'language' => 'en', 'reason' => '' ], [ 'query' => 'Lefkoşa yollar trafik düzenlemesi', 'language' => 'tr', 'reason' => '' ], [ 'query' => 'Αλλαγές στους δρόμους της Λευκωσίας', 'language' => 'el', 'reason' => '' ] ] ] ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'English and Turkish key names let queries in those languages pass', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) );

// ---------------------------------------------------------------------
// 4c. #455 slice 3 (#462): Greek/English/Turkish queries and extra languages.
// ---------------------------------------------------------------------
$asset_462 = (string) file_get_contents( $asset_file );
rt_check( 'topic prompt asks for query language, extra-language reason and native terms up to 6', false !== stripos( $asset_462, '"language"' ) && false !== stripos( $asset_462, '"reason"' ) && false !== stripos( $asset_462, 'native' ) && false === stripos( $asset_462, 'never more than 4' ) );
$reset_world();
$make_dossier( '2026-12-20' );
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'road-changes', 'road-changes' ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
$req_body = json_decode( (string) $GLOBALS['JT_REQUESTS'][0]['body'], true );
$user_prompt = (string) ( $req_body['contents'][0]['parts'][0]['text'] ?? '' );
rt_check( 'topic user prompt states preferred search languages and allowed extra languages as guidance', false !== stripos( $user_prompt, 'Preferred (encouraged) search languages: el, en, tr' ) && false !== stripos( $user_prompt, 'guidance' ) && false !== stripos( $user_prompt, 'ar' ) && false !== stripos( $user_prompt, 'he' ) );
// Language mix is guidance: missing Turkish query is accepted on the first call.
$reset_world();
$make_dossier( '2026-12-20' );
$missing_tr = $topic( 'road-changes', 'road-changes' );
$missing_tr['web_queries'] = array_slice( $missing_tr['web_queries'], 0, 2 );
$GLOBALS['JT_QUEUE'] = [ $answer( [ $missing_tr ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'missing preferred search language is accepted on the first call as language-mix guidance', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && 2 === count( $res['topics'][0]['web_queries'] ?? [] ) && empty( $res['rejections'] ) );
// The hidden cap of 4 queries is removed: 5 queries work when the setting is 6.
$reset_world();
$make_dossier( '2026-12-20' );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_queries_per_topic'] = 6;
$five = $topic( 'road-changes', 'road-changes' );
$five['web_queries'][] = [ 'query' => 'Αλλαγές στους δρόμους της Λευκωσίας νέες ρυθμίσεις', 'language' => 'el', 'reason' => '' ];
$five['web_queries'][] = [ 'query' => 'Nicosia roads new traffic rules', 'language' => 'en', 'reason' => '' ];
$GLOBALS['JT_QUEUE'] = [ $answer( [ $five ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'five or six queries are accepted when queries per topic is 6 (no hidden 4 cap)', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && 5 === count( $res['topics'][0]['web_queries'] ?? [] ) );
// A spare search in an extra language is allowed when enabled, with its reason recorded.
$reset_world();
$make_dossier( '2026-12-20' );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_queries_per_topic'] = 4;
$extra_q = $topic( 'road-changes', 'road-changes' );
$extra_q['web_queries'][] = [ 'query' => 'Λευκωσία δρόμοι أخبار', 'language' => 'ar', 'reason' => 'Η ιστορία αφορά τη Μέση Ανατολή' ];
$GLOBALS['JT_QUEUE'] = [ $answer( [ $extra_q ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
$last_q = $res['topics'][0]['web_queries'][3] ?? [];
rt_check( 'extra-language query is allowed with its language and reason recorded', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && 'ar' === ( $last_q['language'] ?? '' ) && 'Η ιστορία αφορά τη Μέση Ανατολή' === ( $last_q['reason'] ?? '' ) );
// Extra language without a reason is accepted as guidance.
$reset_world();
$make_dossier( '2026-12-20' );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_queries_per_topic'] = 4;
$no_reason = $topic( 'road-changes', 'road-changes' );
$no_reason['web_queries'][] = [ 'query' => 'Λευκωσία δρόμοι أخبار', 'language' => 'ar', 'reason' => '' ];
$GLOBALS['JT_QUEUE'] = [ $answer( [ $no_reason ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'extra-language query without a reason is accepted on the first call', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && 4 === count( $res['topics'][0]['web_queries'] ?? [] ) && empty( $res['rejections'] ) );
// Extra language remains accepted as guidance even when the prompt preference is off.
$reset_world();
$make_dossier( '2026-12-20' );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_max_queries_per_topic'] = 4;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_extra_search_languages'] = 0;
$off_extra = $topic( 'road-changes', 'road-changes' );
$off_extra['web_queries'][] = [ 'query' => 'Λευκωσία δρόμοι أخبار', 'language' => 'ar', 'reason' => 'Η ιστορία αφορά τη Μέση Ανατολή' ];
$GLOBALS['JT_QUEUE'] = [ $answer( [ $off_extra ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
rt_check( 'extra-language query is accepted even when other relevant languages are discouraged in the prompt', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 1 === ( $res['calls'] ?? 0 ) && 4 === count( $res['topics'][0]['web_queries'] ?? [] ) && empty( $res['rejections'] ) );
// Unknown language code is rejected.
$reset_world();
$make_dossier( '2026-12-20' );
$bad_lang = $topic( 'road-changes', 'road-changes' );
$bad_lang['web_queries'][2]['language'] = 'xx';
$GLOBALS['JT_QUEUE'] = [ $answer( [ $bad_lang ] ), $answer( [ $topic( 'road-changes', 'road-changes' ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
$retry_text = (string) ( json_decode( (string) $GLOBALS['JT_REQUESTS'][1]['body'], true )['contents'][0]['parts'][0]['text'] ?? '' );
rt_check( 'unknown query language code is rejected, retried with the reason', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && 2 === ( $res['calls'] ?? 0 ) && false !== stripos( $retry_text, 'not a supported search language' ) );

// #463: memory recall for the chosen topic is queued at selection time.
$reset_world();
$make_dossier( '2026-12-20' );
$GLOBALS['OPTIONS_STORE']['presshub_ai_memory_bridge_enabled'] = 1;
$GLOBALS['OPTIONS_STORE']['presshub_ai_dossier_enabled'] = 1;
$GLOBALS['OPTIONS_STORE']['presshub_ai_memory_bridge_queue'] = [];
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'road-changes', 'road-changes' ) ] ) ];
$res = $TS::select( [ 'date' => '2026-12-20' ] );
$queued_recall = (array) ( $GLOBALS['OPTIONS_STORE']['presshub_ai_memory_bridge_queue'] ?? [] );
$recall_ids = array_keys( $queued_recall );
rt_check( 'chosen topic queues its memory recall before evidence build', is_array( $res ) && 'selected' === ( $res['status'] ?? '' ) && in_array( 'recall:research:2026-12-20:road-changes', $recall_ids, true ) && 'memory question' === ( $queued_recall['recall:research:2026-12-20:road-changes']['query'] ?? '' ) );
// #472 G3: Greek-only query tagged as "en" is rejected by parse_topics and recorded with prompt version.
$reset_world();
$make_dossier( '2026-12-20' );
$mismatched = $topic( 'road-changes', 'road-changes' );
$mismatched['web_queries'][1] = [ 'query' => 'Ταμείο Κοινωνικών Ασφαλίσεων Κύπρος', 'language' => 'en', 'reason' => '' ];
$GLOBALS['JT_QUEUE'] = [ $answer( [ $mismatched ] ), $answer( [ $topic( 'road-changes', 'road-changes' ) ] ) ];
PressHub_AI_Knowledge_Cuts::clear_pending();
$res_g3 = $TS::select( [ 'date' => '2026-12-20' ] );
$g3_rec = PressHub_AI_Generation_Recorder::get( (int) ( $res_g3['generation_record_ids'][1] ?? 0 ) );
$g3_cuts = (array) ( $g3_rec['config']['material_left_out'] ?? [] );
rt_check( 'G3 Greek query tagged as en is rejected, recorded as cut, and retried', is_array( $res_g3 ) && 'selected' === ( $res_g3['status'] ?? '' ) && 2 === ( $res_g3['calls'] ?? 0 ) && ! empty( $g3_cuts ) && ! empty( $g3_rec['config']['prompt_versions'] ) );

// ---------------------------------------------------------------------
// 5. Topic preview command (WP-CLI) and hooks.
// ---------------------------------------------------------------------
$reset_world();
$make_dossier( '2026-12-20' );
$GLOBALS['JT_QUEUE'] = [ $answer( [ $topic( 'road-changes', 'road-changes' ) ] ) ];
if ( ! defined( 'WP_CLI' ) ) { define( 'WP_CLI', true ); }
WP_CLI::$commands = [];
WP_CLI::$logs = [];
WP_CLI::$successes = [];
WP_CLI::$errors = [];
$TS::register_cli();
rt_check( 'topic preview command registered', isset( WP_CLI::$commands['presshub research topics'] ) && is_callable( WP_CLI::$commands['presshub research topics'] ) );
$TS::cli_topics( [], [ 'date' => '2026-12-20' ] );
$cli_out = implode( "\n", array_merge( WP_CLI::$logs, WP_CLI::$successes ) );
rt_check( 'topic preview command prints topic title, slug and story key without the key', false !== strpos( $cli_out, 'road-changes' ) && false !== strpos( $cli_out, 'Τίτλος θέματος road-changes' ) && false === strpos( $cli_out, 'AIzaTESTKEY' ) );
// Error path on missing provider.
$reset_world();
unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider'], $GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model'] );
WP_CLI::$errors = [];
$threw = false;
try { $TS::cli_topics( [], [ 'date' => '2026-12-20' ] ); } catch ( Throwable $e ) { $threw = true; }
rt_check( 'topic preview command fails loudly with plain error', $threw && 1 === count( WP_CLI::$errors ) && '' !== WP_CLI::$errors[0] );
$TS::register_hooks();
rt_check( 'ledger prune hooked on the existing daily prune action', false !== has_action( 'presshub_ai_prune_memory_entries', [ $TS, 'prune_ledger' ] ) );

// ---------------------------------------------------------------------
// 6. Uninstall removes the repeat ledger option.
// ---------------------------------------------------------------------
$child = sys_get_temp_dir() . '/presshub-rt-uninstall-' . uniqid() . '.php';
$stubs = __DIR__ . '/wordpress-stubs.php';
$uninstall = dirname( __DIR__ ) . '/uninstall.php';
$code = '<?php define("WP_UNINSTALL_PLUGIN", "presshub-ai-editor/presshub-ai-editor.php");'
    . 'if (!function_exists("get_users")) { function get_users($a=[]) { return []; } }'
    . 'require ' . var_export( $stubs, true ) . ';'
    . '$GLOBALS["OPTIONS_STORE"] = ["presshub_ai_research_articles_recent" => [["date" => "2026-12-20"]], "unrelated" => "keep"];'
    . 'require ' . var_export( $uninstall, true ) . ';'
    . 'echo (isset($GLOBALS["OPTIONS_STORE"]["presshub_ai_research_articles_recent"]) ? "STILL_THERE" : "GONE") . "|" . (isset($GLOBALS["OPTIONS_STORE"]["unrelated"]) ? "KEEP" : "LOST");';
file_put_contents( $child, $code );
$child_out = [];
$child_rc  = 0;
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $child ) . ' 2>&1', $child_out, $child_rc );
@unlink( $child );
@unlink( $rt_log );
$child_text = implode( "\n", $child_out );
rt_check( 'uninstall removes the repeat ledger option', 0 === $child_rc && false !== strpos( $child_text, 'GONE|KEEP' ) );
rt_check( 'uninstall test ran cleanly', '' !== $child_text );

// Prompt PHPCS fix is in place (exception message annotation).
$loader_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-prompt-loader.php' );
rt_check( 'class-prompt-loader requires no PHPCS exception', false !== strpos( $loader_src, "Unknown journalist team role: %s', \$role ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped" ) );

if ( $failures > 0 ) {
    echo "ResearchTopicsTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ResearchTopicsTest: ALL {$checks} CHECKS PASSED\nOK\n";
