<?php
/**
 * AI journalist team slice 1 (#430): reusable pipeline core, eight roles and
 * the permission-protected Preview action.
 *
 *   1. Eight roles, prompt assets, prompt versions, model rows and kinds/actions.
 *   2. Work-limit switches and Corrections budget settings (clamps, defaults,
 *      rendered fields, registry/inventory).
 *   3. Pipeline on a sample work request: full path, specialists off, malformed
 *      answer retry once, error classification, fail-loud provider/model
 *      preflight, work limits and drafting rounds.
 *   4. One generation record per AI call with its own role kind/action; cuts
 *      stay with the role that made them (guidance budgets and Corrections).
 *   5. Final checks: order, Πηγές built by code, unsafe code filtered, done
 *      refused for blocking findings/missing draft/failed link-quote check.
 *   6. Preview action: permission (Daily Briefing), security code, audit,
 *      no post/email/token; preview records prune after 7 days and uninstall
 *      removes them.
 */

if ( ! function_exists( 'wp_safe_redirect' ) ) {
    function wp_safe_redirect( $location, $status = 302 ) {
        throw new RuntimeException( 'wp_safe_redirect: ' . (string) $location );
    }
}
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
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
require_once __DIR__ . '/settings-sections-helper.php';

$failures = 0;
$checks   = 0;
function jt_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

// Red-first guard: on the parent commit the new classes do not exist yet.
jt_check( 'journalist team class exists', class_exists( 'PressHub_AI_Journalist_Team' ) );
jt_check( 'journalist pipeline class exists', class_exists( 'PressHub_AI_Journalist_Pipeline' ) );
jt_check( 'research profile class exists', class_exists( 'PressHub_AI_Journalist_Research_Profile' ) );
if ( ! class_exists( 'PressHub_AI_Journalist_Team' ) || ! class_exists( 'PressHub_AI_Journalist_Pipeline' ) || ! class_exists( 'PressHub_AI_Journalist_Research_Profile' ) ) {
    echo "JournalistTeamTest: {$checks} checks, {$failures} failed (new classes missing).\n";
    exit( 1 );
}

$T = 'PressHub_AI_Journalist_Team';
$P = 'PressHub_AI_Journalist_Pipeline';
$R = 'PressHub_AI_Journalist_Research_Profile';
$S = 'PressHub_AI_Settings_Storage';

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 5;
( new PressHub_AI_Settings() )->register_settings();
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Prompt_Versions::create_tables();
PressHub_AI_Token_Logger::create_table();

// ---------------------------------------------------------------------
// 1. Roles, prompt assets, action labels, kinds, model rows and budgets.
// ---------------------------------------------------------------------
$roles = $T::roles();
jt_check( 'eight roles defined', count( $roles ) === 8 );
foreach ( [ 'journalist_editor', 'journalist_researcher', 'journalist_investigator', 'journalist_writer', 'journalist_fact_checker', 'journalist_copy_editor', 'journalist_legal_reviewer', 'journalist_seo_editor' ] as $action ) {
    jt_check( "action/kind {$action} in recorder KINDS", in_array( $action, PressHub_AI_Generation_Recorder::KINDS, true ) );
    jt_check( "{$action} is not an AUTHOR_KIND", ! in_array( $action, PressHub_AI_Generation_Recorder::AUTHOR_KINDS, true ) );
    $known = PressHub_AI_Token_Logger::known_actions();
    jt_check( "known action label {$action}", isset( $known[ $action ] ) && '' !== $known[ $action ] );
    $label = PressHub_AI_Generation_Inspector::kind_label( $action );
    jt_check( "inspector label for {$action}", $label !== $action );
    jt_check( "prompt tracked {$action}", PressHub_AI_Prompt_Versions::is_tracked( 'presshub_ai_journalist_team_prompt_' .substr( $action, strlen( 'journalist_' ) ) ) );
    $row = PressHub_Model_Tasks::rows()[ $action ] ?? null;
    jt_check( "model row {$action}", is_array( $row ) && $row['module'] === $action && $row['kind'] === 'text' && ( $row['same_as'] ?? '' ) === 'research_writer' );
    jt_check( "model row {$action} has no independent parameters", isset( $row['params'] ) && [] === $row['params'] );
    jt_check( "model options {$action} registered", isset( PressHub_Settings_Registry::all()[ $row['provider'] ] ) && isset( PressHub_Settings_Registry::all()[ $row['model'] ] ) );
}
foreach ( [ 'editor', 'researcher', 'investigator', 'writer', 'fact_checker', 'copy_editor', 'legal_reviewer', 'seo_editor' ] as $slug ) {
    $file = dirname( __DIR__ ) . '/assets/prompts/journalist_team/' . $slug . '.txt';
    jt_check( "prompt asset {$slug}.txt exists", is_readable( $file ) && strlen( trim( (string) file_get_contents( $file ) ) ) > 200 );
    $text = is_readable( $file ) ? (string) file_get_contents( $file ) : '';
    jt_check( "prompt {$slug} has role rules and JSON output", false !== stripos( $text, 'JSON' ) && false !== stripos( $text, 'never' ) );
    $key = 'presshub_ai_journalist_team_prompt_' . $slug;
    jt_check( "prompt option {$key} is a registered string", ( PressHub_Settings_Registry::all()[ $key ]['type'] ?? '' ) === 'string' );
    jt_check( "prompt getter returns asset for {$slug}", trim( $T::role_prompt( $slug ) ) === trim( (string) file_get_contents( $file ) ) );
}

// #518: prompt defaults keep HTML tag names (stored prompts must not lose <h2>/<h3>), and
// the writer prompt names both accepted heading tags in the text sent to the model.
$writer_asset_text = (string) file_get_contents( dirname( __DIR__ ) . '/assets/prompts/journalist_team/writer.txt' );
jt_check( 'writer prompt asset names h2 and h3 heading tags and keeps HTML examples', false !== strpos( $writer_asset_text, '<h2>' ) && false !== strpos( $writer_asset_text, '<h3>' ) && false !== strpos( $writer_asset_text, '<p>' ) && false !== strpos( $writer_asset_text, '<date>' ) );
$SS = 'PressHub_AI_Settings_Storage';
jt_check( 'journalist prompt sanitizer keeps HTML tag names', false !== strpos( $SS::sanitize_journalist_prompt( 'Use <h2> and <h3> heading elements with <p> paragraphs.' ), '<h2>' ) && false !== strpos( $SS::sanitize_journalist_prompt( 'Use <h2> and <h3> heading elements with <p> paragraphs.' ), '<h3>' ) );
jt_check( 'research topic prompt sanitizer keeps HTML tag names', false !== strpos( $SS::sanitize_research_topic_prompt( 'Use <h2> and <h3> headings.' ), '<h2>' ) );
$legacy_writer_text = (string) file_get_contents( __DIR__ . '/fixtures/journalist-writer-prompt-2.143.txt' );
jt_check( 'legacy degraded writer prompt is recognised', method_exists( $T, 'is_legacy_journalist_prompt' ) && $T::is_legacy_journalist_prompt( 'presshub_ai_journalist_team_prompt_writer', $legacy_writer_text ) );
update_option( 'presshub_ai_journalist_team_prompt_writer', $legacy_writer_text );
$upgraded_writer = $T::role_prompt( 'writer' );
jt_check( 'unedited legacy writer prompt upgrades to the asset with heading tags', false !== strpos( $upgraded_writer, '<h3>' ) && false !== strpos( (string) get_option( 'presshub_ai_journalist_team_prompt_writer' ), '<h3>' ) );
update_option( 'presshub_ai_journalist_team_prompt_writer', $legacy_writer_text . "\nEdited by the editor." );
$edited_writer = $T::role_prompt( 'writer' );
jt_check( 'edited writer prompt is kept and not overwritten', false !== strpos( $edited_writer, 'Edited by the editor.' ) && false === strpos( $edited_writer, '<h3>' ) );
delete_option( 'presshub_ai_journalist_team_prompt_writer' );

// Shared guidance budgets gained the eight role entries.
$expected_budgets = [
    'journalist_editor'           => [ 2000, 2000, 2000, 2000 ],
    'journalist_researcher'       => [ 1500, 2000, 2000, 1500 ],
    'journalist_investigator'     => [ 1500, 1500, 1500, 2000 ],
    'journalist_writer'           => [ 2000, 2000, 2000, 2000 ],
    'journalist_fact_checker'     => [ 1000, 1000, 1000, 2000 ],
    'journalist_copy_editor'      => [ 800, 500, 500, 500 ],
    'journalist_legal_reviewer'   => [ 1500, 1500, 1500, 1500 ],
    'journalist_seo_editor'       => [ 800, 500, 500, 500 ],
];
foreach ( $expected_budgets as $action => $row ) {
    jt_check(
        "guidance budgets for {$action}",
        PressHub_AI_Editorial_Agenda::BUDGETS[ $action ] === $row[0]
        && PressHub_AI_Stakeholders::BUDGETS[ $action ] === $row[1]
        && PressHub_AI_Policy_Fiches::BUDGETS[ $action ] === $row[2]
        && PressHub_AI_Fact_Checks::BUDGETS[ $action ] === $row[3]
    );
}
foreach ( [ 'journalist_editor' => 1500, 'journalist_researcher' => 1500, 'journalist_investigator' => 1500, 'journalist_writer' => 0, 'journalist_fact_checker' => 1500, 'journalist_copy_editor' => 0, 'journalist_legal_reviewer' => 1500, 'journalist_seo_editor' => 0 ] as $action => $default ) {
    jt_check( "corrections budget default {$action}", ( PressHub_AI_Corrections::BUDGETS[ $action ] ?? -1 ) === $default );
}
jt_check( 'corrections budget registered', ( PressHub_Settings_Registry::all()['presshub_ai_corrections_budgets']['type'] ?? '' ) === 'array' );
jt_check( 'corrections budget clamps 0..20000', 0 === PressHub_AI_Settings_Storage::sanitize_corrections_budgets( [ 'journalist_editor' => -5 ] )['journalist_editor'] && 20000 === PressHub_AI_Settings_Storage::sanitize_corrections_budgets( [ 'journalist_editor' => 99999 ] )['journalist_editor'] );

// Settings: switches and limits have defaults, sanitizers and rendered fields.
$settings_defaults = [
    'presshub_ai_journalist_team_fact_checker_enabled',
    'presshub_ai_journalist_team_copy_editor_enabled',
    'presshub_ai_journalist_team_legal_reviewer_enabled',
    'presshub_ai_journalist_team_seo_editor_enabled',
    'presshub_ai_journalist_team_max_drafting_rounds',
    'presshub_ai_journalist_team_max_calls',
    'presshub_ai_journalist_team_max_active_minutes',
];
foreach ( $settings_defaults as $key ) {
    jt_check( "retired team setting {$key} removed from registry after cleanup 6", null === ( PressHub_Settings_Registry::all()[ $key ] ?? null ) && ! PressHub_Settings_Registry::has( $key ) );
}
jt_check( 'drafting rounds clamp 1..4', 1 === PressHub_AI_Settings_Storage::sanitize_journalist_max_drafting_rounds( 0 ) && 4 === PressHub_AI_Settings_Storage::sanitize_journalist_max_drafting_rounds( 99 ) );
jt_check( 'team calls clamp 12..60', 12 === PressHub_AI_Settings_Storage::sanitize_journalist_max_calls( 1 ) && 60 === PressHub_AI_Settings_Storage::sanitize_journalist_max_calls( 999 ) );
jt_check( 'active minutes clamp 5..120', 5 === PressHub_AI_Settings_Storage::sanitize_journalist_max_active_minutes( 0 ) && 120 === PressHub_AI_Settings_Storage::sanitize_journalist_max_active_minutes( 999 ) );

$html = presshub_test_render_section( 'daily-briefing' );
foreach ( $settings_defaults as $key ) {
    jt_check( "retired field {$key} not rendered", false === strpos( $html, 'name="' . $key . '"' ) );
}
foreach ( array( 'editor', 'researcher', 'investigator', 'writer', 'fact_checker', 'copy_editor', 'legal_reviewer', 'seo_editor' ) as $slug ) {
    $key = 'presshub_ai_journalist_team_prompt_' . $slug;
    jt_check( "prompt field rendered for {$key}", false !== strpos( $html, 'name="' . $key . '"' ) );
    jt_check( "prompt load-default button for {$key}", false !== strpos( $html, 'data-target="' . $key . '"' ) );
}
$knowledge = presshub_test_render_section( 'editorial-knowledge' );
jt_check( 'corrections budget rendered in Editorial knowledge advanced', false !== strpos( $knowledge, 'name="presshub_ai_corrections_budgets[journalist_editor]"' ) && false !== strpos( $knowledge, 'Journalist editor' ) );
$models = presshub_test_render_section( 'ai-models' );
foreach ( array_keys( PressHub_Model_Tasks::rows() ) as $id ) {
    if ( 0 !== strpos( $id, 'journalist_' ) ) {
        continue;
    }
    jt_check( "AI models table row {$id}", false !== strpos( $models, 'id="' . PressHub_Model_Tasks::anchor( $id ) . '"' ) );
}
// Inventory and translator strings list the new options.
$inventory = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/settings-inventory.md' );
jt_check( 'inventory lists retention setting and retired team switch only in removal history', false !== strpos( $inventory, 'presshub_ai_research_orchestrator_result_retention_days' ) && ! preg_match( '/^\| `presshub_ai_journalist_team_fact_checker_enabled` \| [^|]+ \| [^|]+ \| [^|]+ \|/m', $inventory ) );
jt_check( 'inventory lists corrections budget', false !== strpos( $inventory, 'presshub_ai_corrections_budgets' ) );

// ---------------------------------------------------------------------
// 2. Pipeline test fixtures: one Gemini provider, parent row options.
// ---------------------------------------------------------------------
$providers = [
    [ 'id' => 'gemini-main', 'type' => 'gemini', 'name' => 'Gemini', 'enabled' => true, 'api_key' => 'AIzaTESTKEY0000000000000000000000001', 'default_model' => 'gemini-3.1-flash', 'available_models' => [ 'gemini-3.1-flash' ] ],
];
$fixture_body = static function ( array $req ): string {
    $sources = $req['verified_sources'];
    $q       = '';
    if ( ! empty( $sources[0]['text'] ) && preg_match( '/[^.!;\n]{25,90}[.!;]?/u', $sources[0]['text'], $m ) ) {
        $q = trim( $m[0] );
    }
    $p = 'Η δημοτική αρχή ανακοίνωσε την Τρίτη νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πρωτεύουσας, με στόχο την αποσυμφόρηση των κεντρικών οδικών αξόνων και τη βελτίωση της ασφάλειας πεζών και ποδηλάτων. ';
    $p .= 'Σύμφωνα με την επίσημη ενημέρωση, τα έργα θα εκτελεστούν σε φάσεις και θα διαρκέσουν αρκετές εβδομάδες, ενώ οι αρμόδιες υπηρεσίες θα ενημερώνουν καθημερινά το κοινό για τις αλλαγές στη διαδρομή των λεωφορείων. ';
    $p .= 'Τοπικοί φορείς ζητούν διαφάνεια και έγκαιρη ενημέρωση των πολιτών, ενώ οι έμποροι της περιοχής εκφράζουν ανησυχία για τον αντίκτυπο στην κίνηση πελατών. ';
    $body = '';
    $headings = [ 'Νέες κυκλοφοριακές ρυθμίσεις', 'Αντιδράσεις κατοίκων' ];
    foreach ( $headings as $i => $heading ) {
        $src = $sources[ $i ] ?? $sources[0];
        $body .= '<h2>' . $heading . '</h2><p>' . str_repeat( $p, 2 ) . ' <a href="' . esc_url( $src['url'] ) . '">' . esc_html( $src['title'] ) . '</a>.</p>';
    }
    $body .= '<p>Η δημοτική αρχή ανέφερε: «' . $q . '» και παρέπεμψε στις σχετικές ανακοινώσεις.</p>';
    return '<p>' . str_repeat( $p, 3 ) . '</p>' . $body;
};
$valid_article = static function ( array $req, string $headline = 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο' ) use ( $fixture_body ): string {
    return wp_json_encode( [
        'headline'   => $headline,
        'summary'    => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με φάσεις έργων και αλλαγές στα λεωφορεία.',
        'body'       => $fixture_body( $req ),
        'source_ids' => array_column( array_slice( $req['verified_sources'], 0, 2 ), 'id' ),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
};
$answers_for = static function ( array $req ) use ( $valid_article ): array {
    return [
        wp_json_encode( [ 'decision' => 'write', 'plan' => 'Πλάνο: έλεγχος πηγών και σύνταξη άρθρου.', 'angle' => 'Αλλαγές στην κίνηση', 'sections' => [ 'Τι αλλάζει', 'Αντιδράσεις' ], 'roles' => [ 'researcher', 'investigator', 'writer' ], 'ready_when' => 'Δύο πηγές και έλεγχος αποσπασμάτων.' ], JSON_UNESCAPED_UNICODE ),
        wp_json_encode( [ 'notes' => 'Δύο αξιόπιστες πηγές καλύπτουν το θέμα.', 'gaps' => [], 'searches' => [], 'sources' => [] ], JSON_UNESCAPED_UNICODE ),
        wp_json_encode( [ 'summary' => 'Οι πηγές επιβεβαιώνονται.', 'findings' => [ [ 'claim' => 'Νέες ρυθμίσεις', 'source_id' => $req['verified_sources'][0]['id'], 'status' => 'verified', 'blocking' => false, 'note' => 'Επιβεβαιώνεται.' ] ] ], JSON_UNESCAPED_UNICODE ),
        wp_json_encode( [ 'decision' => 'write', 'reason' => 'Αρκετά στοιχεία.', 'instructions' => 'Γράψε το άρθρο με τις δύο πηγές.' ], JSON_UNESCAPED_UNICODE ),
        $valid_article( $req ),
        wp_json_encode( [ 'headline' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο', 'summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με φάσεις έργων και αλλαγές στα λεωφορεία.', 'body' => $valid_article_data = json_decode( $valid_article( $req ), true )['body'], 'changes' => [ 'Γλωσσικές βελτιώσεις.' ], 'unclear' => [] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
        wp_json_encode( [ 'summary' => 'Όλοι οι ισχυρισμοί περνούν.', 'ledger' => [ [ 'claim' => 'Νέες ρυθμίσεις', 'source_id' => $req['verified_sources'][0]['id'], 'status' => 'passed', 'blocking' => false, 'note' => 'Περνά.' ] ] ], JSON_UNESCAPED_UNICODE ),
        wp_json_encode( [ 'risk' => 'low', 'summary' => 'Δεν εντοπίστηκε σοβαρός νομικός κίνδυνος.', 'recommend_human_review' => false, 'findings' => [] ], JSON_UNESCAPED_UNICODE ),
        wp_json_encode( [ 'title' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο', 'summary' => 'Σύντομη περιγραφή.', 'key_phrase' => 'κυκλοφοριακές ρυθμίσεις', 'tags' => [ 'Λευκωσία', 'Κυκλοφορία' ], 'slug' => 'kykloforiakes-rythmiseis', 'internal_links' => [], 'notes' => 'Καλή δομή.' ], JSON_UNESCAPED_UNICODE ),
        wp_json_encode( [ 'decision' => 'done', 'reason' => 'Έτοιμο.', 'instructions' => '', 'question' => '' ], JSON_UNESCAPED_UNICODE ),
    ];
};
$base_request = static function () use ( $R ): array {
    $req = $R::sample_work_request();
    $req['mode'] = 'preview';
    if ( ! empty( $GLOBALS['JT_LIMITS'] ) && is_array( $GLOBALS['JT_LIMITS'] ) ) {
        $req['limits'] = $GLOBALS['JT_LIMITS'];
    }
    return $req;
};
$queue_answers = static function ( array $answers ): void {
    $GLOBALS['JT_ANSWERS'] = $answers;
    $GLOBALS['JT_REQUESTS'] = [];
};
$gemini_ok = static function ( string $text ): array {
    return [
        'response' => [ 'code' => 200 ],
        'body'     => wp_json_encode( [
            'candidates'    => [ [ 'content' => [ 'parts' => [ [ 'text' => $text ] ] ], 'finishReason' => 'STOP' ] ],
            'usageMetadata' => [ 'promptTokenCount' => 120, 'candidatesTokenCount' => 60 ],
        ], JSON_UNESCAPED_UNICODE ),
    ];
};
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) use ( $gemini_ok ) {
    $GLOBALS['JT_REQUESTS'][] = $args;
    $next = array_shift( $GLOBALS['JT_ANSWERS'] );
    if ( $next instanceof WP_Error ) {
        return $next;
    }
    if ( is_callable( $next ) ) {
        return $next();
    }
    if ( is_array( $next ) ) {
        return $next;
    }
    return $gemini_ok( (string) $next );
};
$reset_provider = static function () use ( &$providers ): void {
    $GLOBALS['JT_LIMITS'] = [];
    $GLOBALS['OPTIONS_STORE'] = [
        'presshub_ai_configured_providers'   => $providers,
        'presshub_ai_research_writer_provider' => 'gemini-main',
        'presshub_ai_research_writer_model'    => 'gemini-3.1-flash',
    ];
};
$base_request = $base_request;

// 3a. Full simple path: 10 calls, 10 records, done, Πηγές built by code.
$reset_provider();
$req = $base_request();
$queue_answers( $answers_for( $req ) );
$out = $P::run( $req );
jt_check( 'simple path done', 'done' === ( $out['status'] ?? '' ) );
jt_check( 'simple path reason empty or note', is_string( $out['reason'] ?? null ) );
jt_check( 'simple path 10 contributions', 10 === count( $out['contributions'] ?? [] ) );
jt_check( 'simple path 10 calls', 10 === ( $out['calls'] ?? 0 ) );
jt_check( 'simple path 10 generation record ids', 10 === count( $out['generation_record_ids'] ?? [] ) );
jt_check( 'simple path 10 records stored and one per call', count( $GLOBALS['JT_REQUESTS'] ) === 10 );
$seen_kinds = [];
foreach ( $out['generation_record_ids'] as $rid ) {
    $rec = PressHub_AI_Generation_Recorder::get( (int) $rid );
    jt_check( "record {$rid} exists success", is_array( $rec ) && 'success' === ( $rec['status'] ?? '' ) );
    $kind = $rec['kind'] ?? '';
    jt_check( "record {$rid} kind is team kind", in_array( $kind, PressHub_AI_Journalist_Team::ACTIONS, true ) );
    jt_check( "record {$rid} action matches kind", ( $rec['config']['action'] ?? '' ) === $kind );
    jt_check( "record {$rid} prompt version ref stored", ! empty( $rec['config']['prompt_versions'][0]['version_id'] ) );
    $seen_kinds[] = $kind;
}
jt_check( 'all eight role kinds used on the all-on path', 8 === count( array_unique( $seen_kinds ) ) );
$draft = $out['draft'] ?? null;
jt_check( 'draft has headline/summary/full_html', is_array( $draft ) && '' !== $draft['headline'] && '' !== $draft['summary'] && false !== strpos( $draft['full_html'], '<h2>Πηγές</h2>' ) );
jt_check( 'Πηγές built by code lists source 1 and 2', false !== strpos( $draft['piges'], $req['verified_sources'][0]['url'] ) && false !== strpos( $draft['piges'], $req['verified_sources'][1]['url'] ) );
jt_check( 'final check order recorded', array_column( $out['checks'], 'name' ) === [ 'draft', 'blocking_findings', 'links', 'quotes', 'sources', 'unsafe_code', 'length', 'structure', 'sections' ] );
jt_check( 'all final checks passed', ! in_array( false, array_column( $out['checks'], 'passed' ), true ) );
jt_check( 'preview result has seo suggestions', is_array( $out['seo'] ?? null ) && 'kykloforiakes-rythmiseis' === ( $out['seo']['slug'] ?? '' ) );
jt_check( 'preview result has no requests/approval token', [] === ( $out['requests'] ?? null ) && ! isset( $out['approval_token'] ) );
$writer_system_sent = '';
foreach ( $GLOBALS['JT_REQUESTS'] as $jreq ) {
    $jargs = isset( $jreq[1] ) && is_array( $jreq[1] ) ? $jreq[1] : $jreq;
    $jbody = json_decode( (string) ( $jargs['body'] ?? '{}' ), true );
    $jsys  = (string) ( $jbody['systemInstruction']['parts'][0]['text'] ?? '' );
    if ( false !== strpos( $jsys, 'You are the Writer on PressHub' ) ) {
        $writer_system_sent = $jsys;
        break;
    }
}
jt_check( 'writer system prompt sent to the model names h2 and h3 heading tags', false !== strpos( $writer_system_sent, '<h2>' ) && false !== strpos( $writer_system_sent, '<h3>' ) && false !== strpos( $writer_system_sent, '<p>' ) );

// 3b. Specialists off: 6 calls, no specialist kinds.
$reset_provider();
foreach ( [ 'fact_checker', 'copy_editor', 'legal_reviewer', 'seo_editor' ] as $slug ) {
    $GLOBALS['OPTIONS_STORE'][ 'presshub_ai_journalist_team_' . $slug . '_enabled' ] = 0;
}
$req = $base_request();
$answers = $answers_for( $req );
$queue_answers( [ $answers[0], $answers[1], $answers[2], $answers[3], $answers[4], $answers[9] ] );
$out = $P::run( $req );
jt_check( 'specialists off done', 'done' === ( $out['status'] ?? '' ) );
jt_check( 'specialists off 6 calls/contributions', 6 === ( $out['calls'] ?? 0 ) && 6 === count( $out['contributions'] ?? [] ) );
$kinds = [];
foreach ( $out['generation_record_ids'] as $rid ) {
    $rec = PressHub_AI_Generation_Recorder::get( (int) $rid );
    $kinds[] = $rec['kind'] ?? '';
}
foreach ( [ 'journalist_fact_checker', 'journalist_copy_editor', 'journalist_legal_reviewer', 'journalist_seo_editor' ] as $off ) {
    jt_check( "specialist off kind {$off} not called", ! in_array( $off, $kinds, true ) );
}

// 3c. Fails loudly when no usable provider/model is set (no site-default fallback).
$reset_provider();
unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_provider'], $GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model'] );
$queue_answers( [] );
$out = $P::run( $base_request() );
jt_check( 'no provider fails loudly before any call', 'failed' === ( $out['status'] ?? '' ) && 'no_provider' === ( $out['code'] ?? '' ) );
jt_check( 'no provider makes zero HTTP calls', 0 === count( $GLOBALS['JT_REQUESTS'] ) );
jt_check( 'no provider reason names the role/provider', false !== strpos( $out['reason'] ?? '', 'Editor' ) || false !== stripos( $out['reason'] ?? '', 'provider' ) );
// Provider exists but the resolved model is not a text model: fails too.
$reset_provider();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_writer_model'] = 'gemini-2.5-flash-preview-tts';
$queue_answers( [] );
$out = $P::run( $base_request() );
jt_check( 'no usable text model fails loudly', 'failed' === ( $out['status'] ?? '' ) && 'no_model' === ( $out['code'] ?? '' ) && 0 === count( $GLOBALS['JT_REQUESTS'] ) );

// 3d. Malformed answer gets one retry; second malformed fails plainly.
$reset_provider();
$req = $base_request();
$answers = $answers_for( $req );
$queue_answers( [ $answers[0], $answers[1], $answers[2], $answers[3], 'not json at all', $answers[4], $answers[5], $answers[6], $answers[7], $answers[8], $answers[9] ] );
$out = $P::run( $req );
jt_check( 'malformed answer retried once and run done', 'done' === ( $out['status'] ?? '' ) && 11 === ( $out['calls'] ?? 0 ) );
$failed_records = 0;
foreach ( $out['generation_record_ids'] as $rid ) {
    $rec = PressHub_AI_Generation_Recorder::get( (int) $rid );
    if ( 'error' === ( $rec['status'] ?? '' ) ) {
        $failed_records++;
    }
}
jt_check( 'malformed answer record marked error', 1 === $failed_records );
$reset_provider();
$req = $base_request();
$answers = $answers_for( $req );
$queue_answers( [ $answers[0], $answers[1], $answers[2], $answers[3], 'bad-1', 'bad-2' ] );
$out = $P::run( $req );
jt_check( 'two malformed answers fails plainly', 'failed' === ( $out['status'] ?? '' ) && 'invalid_answer' === ( $out['code'] ?? '' ) && false !== stripos( $out['reason'] ?? '', 'Writer' ) );
jt_check( 'two malformed answers made exactly 2 writer attempts (6 calls)', 6 === ( $out['calls'] ?? 0 ) && 6 === count( $GLOBALS['JT_REQUESTS'] ) );

// Non-retryable provider error: no retry. Transient error: one retry.
$reset_provider();
$req = $base_request();
$answers = $answers_for( $req );
$queue_answers( [ $answers[0], $answers[1], new WP_Error( 'no_api_key', 'API key is missing.' ) ] );
$out = $P::run( $req );
jt_check( 'no_api_key error is not retried', 'failed' === ( $out['status'] ?? '' ) && 3 === count( $GLOBALS['JT_REQUESTS'] ) );
$reset_provider();
$req = $base_request();
$answers = $answers_for( $req );
$queue_answers( [ $answers[0], new WP_Error( 'http_request_failed', 'cURL error 28: timeout' ), $answers[1], $answers[2], $answers[3], $answers[4], $answers[5], $answers[6], $answers[7], $answers[8], $answers[9] ] );
$out = $P::run( $req );
jt_check( 'temporary transport error retried once and continues', 'done' === ( $out['status'] ?? '' ) && 11 === ( $out['calls'] ?? 0 ) );

// 3e. Drafting rounds and work limits.
// Editor asks for a revision but max drafting rounds is 1 -> fails after one round.
$reset_provider();
$GLOBALS['JT_LIMITS']['max_drafting_rounds'] = 1;
$req = $base_request();
$answers = $answers_for( $req );
$revise = wp_json_encode( [ 'decision' => 'revise', 'reason' => 'Χρειάζεται αλλαγή.', 'instructions' => 'Ξαναγράψε.' ], JSON_UNESCAPED_UNICODE );
$queue_answers( [ $answers[0], $answers[1], $answers[2], $answers[3], $answers[4], $answers[5], $answers[6], $answers[7], $answers[8], $revise ] );
$out = $P::run( $req );
jt_check( 'drafting round limit enforced', 'failed' === ( $out['status'] ?? '' ) && 'max_drafting_rounds' === ( $out['code'] ?? '' ) && 10 === ( $out['calls'] ?? 0 ) );

// Call cap (12) enforced across extra rounds (would need 16 calls).
$reset_provider();
$GLOBALS['JT_LIMITS']['max_drafting_rounds'] = 4;
$GLOBALS['JT_LIMITS']['max_calls'] = 12;
$req = $base_request();
$answers = $answers_for( $req );
$queue_answers( array_merge( [ $answers[0], $answers[1], $answers[2], $answers[3], $answers[4], $answers[5], $answers[6], $answers[7], $answers[8], $revise ], [ $answers[4], $answers[5], $answers[6], $answers[7], $answers[8], $answers[9] ] ) );
$out = $P::run( $req );
jt_check( 'team call cap enforced at 12', 'failed' === ( $out['status'] ?? '' ) && 'max_calls' === ( $out['code'] ?? '' ) && 12 === ( $out['calls'] ?? 0 ) && 12 === count( $GLOBALS['JT_REQUESTS'] ) );

// Active-time limit: clock jumps 6 minutes on first call -> fails before second.
$reset_provider();
$GLOBALS['JT_LIMITS']['max_calls'] = 30;
$GLOBALS['JT_LIMITS']['max_active_minutes'] = 5;
$req = $base_request();
$answers = $answers_for( $req );
$now = 1700000000.0;
$P::set_clock( static function () use ( &$now ) { return $now; } );
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) use ( $gemini_ok, &$now ) {
    $n = array_shift( $GLOBALS['JT_ANSWERS'] );
    $now += 360;
    return $gemini_ok( (string) $n );
};
$queue_answers( [ $answers[0], $answers[1] ] );
$out = $P::run( $req );
jt_check( 'active time limit enforced', 'failed' === ( $out['status'] ?? '' ) && 'max_active_minutes' === ( $out['code'] ?? '' ) && 1 === ( $out['calls'] ?? 0 ) );
$P::set_clock( null );
// restore capture filter
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) use ( $gemini_ok ) {
    $GLOBALS['JT_REQUESTS'][] = $args;
    $next = array_shift( $GLOBALS['JT_ANSWERS'] );
    if ( is_callable( $next ) ) { return $next(); }
    if ( is_array( $next ) ) { return $next; }
    return $gemini_ok( (string) $next );
};
$GLOBALS['JT_LIMITS']['max_active_minutes'] = 45;
$GLOBALS['JT_LIMITS']['max_drafting_rounds'] = 2;

// 3f. Done refused while a blocking finding remains (rounds exhausted) and missing draft.
$reset_provider();
$GLOBALS['JT_LIMITS']['max_drafting_rounds'] = 1;
$req = $base_request();
$answers = $answers_for( $req );
$blocking_fact = wp_json_encode( [ 'summary' => 'Ένα πρόβλημα.', 'ledger' => [ [ 'claim' => 'Λάθος', 'source_id' => $req['verified_sources'][0]['id'], 'status' => 'unsupported', 'blocking' => true, 'note' => 'Δεν υποστηρίζεται.' ] ] ], JSON_UNESCAPED_UNICODE );
$decision_revise = wp_json_encode( [ 'decision' => 'revise', 'reason' => 'Αποτυχία ελέγχων.', 'instructions' => 'Διόρθωσε.' ], JSON_UNESCAPED_UNICODE );
$queue_answers( [ $answers[0], $answers[1], $answers[2], $answers[3], $answers[4], $answers[5], $blocking_fact, $answers[7], $answers[8], $answers[9], $decision_revise ] );
$out = $P::run( $req );
jt_check( 'done refused with blocking finding', 'failed' === ( $out['status'] ?? '' ) && false !== stripos( $out['reason'] ?? '', 'blocking' ) );
jt_check( 'blocking finding refusal recorded in checks', in_array( 'blocking_findings', array_column( $out['checks'], 'name' ), true ) && false === ( $out['checks'][1]['passed'] ?? null ) );
// Missing draft: Writer returns empty body -> invalid answer? Empty body passes schema? Validator requires non-empty body, so malformed; test explicit final check directly instead.
$P::set_clock( null );
$GLOBALS['JT_LIMITS']['max_drafting_rounds'] = 2;

// 4a. Cuts stay with the role that made them (guidance + Corrections).
$reset_provider();
// Policy fiche exists; writer budget tiny, editor budget normal.
update_option( 'presshub_ai_policy_fiches', [
    'pol1' => [
        'slug' => 'pol1', 'title' => 'Κυκλοφοριακές ρυθμίσεις', 'aliases' => [ 'κυκλοφοριακές ρυθμίσεις' ],
        'status' => 'published',
        'principles' => str_repeat( 'Αρχή ', 20 ), 'framing' => 'Πλαίσιο δοκιμής', 'facts' => [ [ 'text' => str_repeat( 'Γεγονός ', 15 ) ] ], 'claims' => [], 'timeline' => [],
        'version' => 1,
    ],
], false );
update_option( 'presshub_ai_memory_enabled', 1, false );
update_option( 'presshub_ai_policy_fiches_enabled', 1, false );
update_option( 'presshub_ai_policy_fiches_budgets', array_merge( PressHub_AI_Policy_Fiches::BUDGETS, [ 'journalist_writer' => 20, 'journalist_editor' => 4000 ] ), false );
$corr_id = PressHub_AI_Corrections::save( [
    'fact'  => str_repeat( 'Η σωστή πληροφορία είναι αυτή. ', 30 ),
    'match' => 'Λευκωσία',
] );
jt_check( 'correction saved for cuts test', is_string( $corr_id ) && '' !== $corr_id );
update_option( 'presshub_ai_corrections_budgets', array_merge( PressHub_AI_Corrections::BUDGETS, [ 'journalist_editor' => 30 ] ), false );
$req = $base_request();
$answers = $answers_for( $req );
$queue_answers( [ $answers[0], $answers[1], $answers[2], $answers[3], $answers[4], $answers[5], $answers[6], $answers[7], $answers[8], $answers[9] ] );
$out = $P::run( $req );
jt_check( 'cuts run done', 'done' === ( $out['status'] ?? '' ) );
$cuts_by_role = [];
foreach ( $out['generation_record_ids'] as $rid ) {
    $rec = PressHub_AI_Generation_Recorder::get( (int) $rid );
    $cfg = $rec['config'] ?? [];
    $cuts = array_merge(
        (array) ( $cfg['editorial_agenda_left_out'] ?? [] ),
        (array) ( $cfg['policy_fiches_left_out'] ?? [] ),
        (array) ( $cfg['material_left_out'] ?? [] )
    );
    if ( $cuts ) {
        $cuts_by_role[ $rec['config']['role'] ?? '' ] = $cuts;
    }
    if ( 'journalist_writer' === ( $rec['kind'] ?? '' ) ) {
        $f = (array) ( $cfg['policy_fiches_left_out'] ?? [] );
        jt_check( 'writer record carries its own policy-fiche cut', ! empty( $f ) && ! empty( $f[0]['reason'] ) );
    }
    if ( 'journalist_editor' === ( $rec['kind'] ?? '' ) ) {
        $m = (array) ( $cfg['material_left_out'] ?? [] );
        jt_check( 'editor record carries its own Corrections cut', ! empty( $m ) && false !== stripos( (string) ( $m[0]['item'] ?? '' ), 'Correction' ) );
    }
    if ( in_array( $rec['kind'] ?? '', [ 'journalist_researcher', 'journalist_investigator', 'journalist_fact_checker', 'journalist_legal_reviewer' ], true ) ) {
        jt_check( "no writer-only fiche cut leaks to {$rec['kind']}", empty( $cfg['policy_fiches_left_out'] ) );
    }
    if ( in_array( $rec['kind'] ?? '', [ 'journalist_copy_editor', 'journalist_seo_editor', 'journalist_writer' ], true ) ) {
        jt_check( "no direct Corrections block on {$rec['kind']}", empty( $cfg['material_left_out'] ) );
    }
}
jt_check( 'cuts recorded for editor and writer roles only where expected', isset( $cuts_by_role['editor'], $cuts_by_role['writer'] ) );
// Corrections block appears in Editor system prompt but not Writer's.
$editor_rec = null;
$writer_rec = null;
foreach ( $out['generation_record_ids'] as $rid ) {
    $rec = PressHub_AI_Generation_Recorder::get( (int) $rid );
    if ( 'journalist_editor' === $rec['kind'] && null === $editor_rec ) { $editor_rec = $rec; }
    if ( 'journalist_writer' === $rec['kind'] ) { $writer_rec = $rec; }
}
jt_check( 'editor prompt has a Corrections block', false !== stripos( (string) ( $editor_rec['system_prompt'] ?? '' ), 'Corrections' ) || false !== stripos( (string) ( $editor_rec['system_prompt'] ?? '' ), 'Διόρθωση' ) || false !== stripos( (string) ( $editor_rec['system_prompt'] ?? '' ), 'Η σωστή πληροφορία' ) );
jt_check( 'writer prompt has no direct Corrections block', false === stripos( (string) ( $writer_rec['system_prompt'] ?? '' ), 'Η σωστή πληροφορία' ) );
delete_option( 'presshub_ai_policy_fiches' );
delete_option( 'presshub_ai_policy_fiches_budgets' );
delete_option( 'presshub_ai_corrections_budgets' );

// 4b. Final checks: bad link, bad quote, missing Πηγές, unsafe code, length, structure.
$bad_draft = [
    'headline'   => 'Τίτλος',
    'summary'    => 'Σύνοψη',
    'body'       => '<script>alert(1)</script><p>Ο εκπρόσωπος δήλωσε: «Ψεύτικο απόσπασμα που δεν υπάρχει» <a href="https://evil.example/x">x</a></p>',
    'source_ids' => [ 's1', 's2' ],
];
$bad_checks = $P::run_final_checks( $bad_draft, $base_request() );
jt_check( 'final checks keep order for bad draft', array_column( $bad_checks, 'name' ) === [ 'draft', 'blocking_findings', 'links', 'quotes', 'sources', 'unsafe_code', 'length', 'structure', 'sections' ] );
$missing_checks = $P::run_final_checks( null, $base_request() );
jt_check( 'missing draft fails the draft check', false === $missing_checks[0]['passed'] );
$valid_for_checks = json_decode( $valid_article( $base_request() ), true );
$link_quote_bad = $valid_for_checks;
$link_quote_bad['body'] = str_replace( 'https://news.example.cy/', 'https://evil.example/', $link_quote_bad['body'] ) . '<p>Ο εκπρόσωπος δήλωσε: «Απόσπασμα που δεν υπάρχει».</p>';
$lq_checks = $P::run_final_checks( $link_quote_bad, $base_request() );
$lq_by = [];
foreach ( $lq_checks as $c ) { $lq_by[ $c['name'] ] = $c; }
jt_check( 'bad link fails and fake quote warns on an otherwise valid draft', false === $lq_by['links']['passed'] && true === $lq_by['quotes']['passed'] && ! empty( $lq_by['quotes']['warnings'] ) && true === $lq_by['draft']['passed'] && true === $lq_by['length']['passed'] && true === $lq_by['structure']['passed'] );
$by_name = [];
foreach ( $bad_checks as $c ) { $by_name[ $c['name'] ] = $c; }
jt_check( 'bad link fails links check', false === $by_name['links']['passed'] );
jt_check( 'bad draft gets one-story section guidance warnings, not a hard stop', isset( $by_name['sections'] ) && true === $by_name['sections']['passed'] && false !== stripos( implode( ' ', (array) ( $by_name['sections']['warnings'] ?? [] ) ), 'section' ) );
// #460: every section heading belongs to the story, every section cites a source, at least two sections.
$req_sections = $base_request();
$valid_map = json_decode( $valid_article( $req_sections ), true );
$no_cite = $valid_map;
$no_cite['body'] = '<h2>Νέες κυκλοφοριακές ρυθμίσεις</h2><p>Κείμενο με πηγή. <a href="https://news.example.cy/road-changes">Πρώτη πηγή</a></p><h2>Αντιδράσεις κατοίκων</h2><p>Κείμενο χωρίς πηγή.</p>';
$nc = [];
foreach ( $P::run_final_checks( $no_cite, $req_sections ) as $c ) { $nc[ $c['name'] ] = $c; }
jt_check( 'a section without a source gets a section guidance warning, not a hard stop', isset( $nc['sections'] ) && true === $nc['sections']['passed'] && false !== stripos( implode( ' ', (array) ( $nc['sections']['warnings'] ?? [] ) ), 'cites no verified source' ) );
$other_story = $valid_map;
$other_story['body'] = '<h2>Νέες κυκλοφοριακές ρυθμίσεις</h2><p>Κείμενο με πηγή. <a href="https://news.example.cy/road-changes">Πρώτη πηγή</a></p><h2>Περιφερειακές κινήσεις στο Ισραήλ και ο ρόλος των ΗΠΑ</h2><p>Κείμενο. <a href="https://news.example.cy/city-response">Δεύτερη πηγή</a></p>';
$os = [];
foreach ( $P::run_final_checks( $other_story, $req_sections ) as $c ) { $os[ $c['name'] ] = $c; }
jt_check( 'a section heading from another story gets a one-story guidance warning, not a hard stop', isset( $os['sections'] ) && true === $os['sections']['passed'] && false !== stripos( implode( ' ', (array) ( $os['sections']['warnings'] ?? [] ) ), 'does not mention the story' ) );
$one_section = $valid_map;
$one_section['body'] = '<h2>Νέες κυκλοφοριακές ρυθμίσεις</h2><p>Κείμενο. <a href="https://news.example.cy/road-changes">Πρώτη πηγή</a> <a href="https://news.example.cy/city-response">Δεύτερη πηγή</a></p>';
$one = [];
foreach ( $P::run_final_checks( $one_section, $req_sections ) as $c ) { $one[ $c['name'] ] = $c; }
jt_check( 'a draft with fewer than two sections gets a structure guidance warning, not a hard stop', isset( $one['sections'] ) && true === $one['sections']['passed'] && false !== stripos( implode( ' ', (array) ( $one['sections']['warnings'] ?? [] ) ), 'at least two sections' ) );
$vs = [];
foreach ( $P::run_final_checks( $valid_for_checks, $req_sections ) as $c ) { $vs[ $c['name'] ] = $c; }
jt_check( 'the valid fixture passes the sections check', isset( $vs['sections'] ) && true === $vs['sections']['passed'] );
$h3_valid = $valid_for_checks;
$h3_valid['body'] = str_replace( [ '<h2>', '</h2>' ], [ '<h3>', '</h3>' ], $h3_valid['body'] );
$h3_checks = [];
foreach ( $P::run_final_checks( $h3_valid, $req_sections ) as $c ) { $h3_checks[ $c['name'] ] = $c; }
jt_check( 'a draft with two h3 subheadings passes structure and sections checks', isset( $h3_checks['structure'], $h3_checks['sections'] ) && true === $h3_checks['structure']['passed'] && true === $h3_checks['sections']['passed'] );
$mixed_heads = $valid_for_checks;
$mixed_heads['body'] = preg_replace( '/<h2>(Αντιδράσεις κατοίκων)<\/h2>/', '<h3>$1</h3>', $mixed_heads['body'] );
$mixed_checks = [];
foreach ( $P::run_final_checks( $mixed_heads, $req_sections ) as $c ) { $mixed_checks[ $c['name'] ] = $c; }
jt_check( 'a draft mixing h2 and h3 subheadings passes structure and sections checks', isset( $mixed_checks['structure'], $mixed_checks['sections'] ) && true === $mixed_checks['structure']['passed'] && true === $mixed_checks['sections']['passed'] );
$no_heads = $valid_for_checks;
$no_heads['body'] = '<p>Κείμενο χωρίς υποεπικεφαλίδες. <a href="https://news.example.cy/road-changes">Πρώτη πηγή</a> <a href="https://news.example.cy/city-response">Δεύτερη πηγή</a></p>';
$no_heads_checks = [];
foreach ( $P::run_final_checks( $no_heads, $req_sections ) as $c ) { $no_heads_checks[ $c['name'] ] = $c; }
jt_check( 'a draft with no subheadings gets structure and section guidance warnings, not hard stops', isset( $no_heads_checks['structure'], $no_heads_checks['sections'] ) && true === $no_heads_checks['structure']['passed'] && true === $no_heads_checks['sections']['passed'] && false !== stripos( implode( ' ', (array) ( $no_heads_checks['structure']['warnings'] ?? [] ) ), 'subheading' ) && false !== stripos( implode( ' ', (array) ( $no_heads_checks['sections']['warnings'] ?? [] ) ), 'section' ) );
jt_check( 'bad quote emits non-blocking warning in quotes check', true === $by_name['quotes']['passed'] && ! empty( $by_name['quotes']['warnings'] ) );
// #519: «…» used for Greek house-style terms is not a quotation; attributed invented words still fail.
$house_terms_draft = [ 'body' => '<p>Η «κυβέρνηση» στα κατεχόμενα ανακοίνωσε μέτρα. Η «εκλογική» διαδικασία και η «αντιπροεδρία της κυβέρνησης» αναφέρθηκαν, ενώ η «Βουλή» και τα «υπουργεία» συζητήθηκαν.</p>' ];
$house_terms_check = $R::check_quotes( $house_terms_draft, $req_sections );
jt_check( 'house-style «» terms are not treated as quotations', isset( $house_terms_check['passed'] ) && true === $house_terms_check['passed'] );
$valid_terms = $valid_for_checks;
$valid_terms['body'] .= '<p>Η «κυβέρνηση» και η «αντιπροεδρία της κυβέρνησης» αναφέρθηκαν χωρίς πηγή.</p>';
$vt_checks = [];
foreach ( $P::run_final_checks( $valid_terms, $req_sections ) as $c ) { $vt_checks[ $c['name'] ] = $c; }
jt_check( 'the shared final checks accept house-style «» terms in a valid draft', isset( $vt_checks['quotes'] ) && true === $vt_checks['quotes']['passed'] && true === $vt_checks['sections']['passed'] );
$fake_colon_draft = [ 'body' => '<p>Ο υπουργός δήλωσε: «λέξεις που δεν υπάρχουν στην πηγή».</p>' ];
$fake_colon_check = $R::check_quotes( $fake_colon_draft, $req_sections );
jt_check( 'invented quote after a colon emits non-blocking warning', isset( $fake_colon_check['passed'] ) && true === $fake_colon_check['passed'] && false !== stripos( implode( ' ', (array) ( $fake_colon_check['warnings'] ?? [] ) ), 'does not match' ) );
$fake_verb_draft = [ 'body' => '<p>Ο υπουργός είπε «λέξεις που δεν υπάρχουν στην πηγή».</p>' ];
$fake_verb_check = $R::check_quotes( $fake_verb_draft, $req_sections );
jt_check( 'invented quote after a reporting verb emits non-blocking warning', isset( $fake_verb_check['passed'] ) && true === $fake_verb_check['passed'] && ! empty( $fake_verb_check['warnings'] ) );
$fake_after_draft = [ 'body' => '<p>«λέξεις που δεν υπάρχουν στην πηγή», δήλωσε ο υπουργός.</p>' ];
$fake_after_check = $R::check_quotes( $fake_after_draft, $req_sections );
jt_check( 'invented quote before a reporting verb emits non-blocking warning', isset( $fake_after_check['passed'] ) && true === $fake_after_check['passed'] && ! empty( $fake_after_check['warnings'] ) );
$real_quote_draft = [ 'body' => '<p>Η δημοτική αρχή ανέφερε: «Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης.»</p>' ];
$real_quote_check = $R::check_quotes( $real_quote_draft, $req_sections );
jt_check( 'real quoted passage that matches a verified source and speaker passes quotes check cleanly', isset( $real_quote_check['passed'] ) && true === $real_quote_check['passed'] && empty( $real_quote_check['warnings'] ) );
$trailing_quote_draft = [ 'body' => '<p>«Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης.», ανέφερε η δημοτική αρχή.</p>' ];
$trailing_quote_check = $R::check_quotes( $trailing_quote_draft, $req_sections );
jt_check( 'trailing named speaker matching source passes quotes check cleanly', isset( $trailing_quote_check['passed'] ) && true === $trailing_quote_check['passed'] && empty( $trailing_quote_check['warnings'] ) );
$wrong_place_quote_draft = [ 'body' => '<p>Ο υπουργός δήλωσε από τη Λευκωσία: «Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης.»</p>' ];
$wrong_place_quote_check = $R::check_quotes( $wrong_place_quote_draft, $req_sections );
jt_check( '#531 wrong speaker with matching place name warns in quotes check', isset( $wrong_place_quote_check['passed'] ) && true === $wrong_place_quote_check['passed'] && false !== stripos( implode( ' ', (array) ( $wrong_place_quote_check['warnings'] ?? [] ) ), 'does not appear in the matching source' ) );
$trailing_wrong_place_draft = [ 'body' => '<p>«Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης.», δήλωσε ο υπουργός στη Λευκωσία.</p>' ];
$trailing_wrong_place_check = $R::check_quotes( $trailing_wrong_place_draft, $req_sections );
jt_check( '#531 trailing wrong speaker with matching place name warns in quotes check', isset( $trailing_wrong_place_check['passed'] ) && true === $trailing_wrong_place_check['passed'] && false !== stripos( implode( ' ', (array) ( $trailing_wrong_place_check['warnings'] ?? [] ) ), 'does not appear in the matching source' ) );
$vague_group_draft = [ 'body' => '<p>Οι κάτοικοι δήλωσαν: «Έμποροι και κάτοικοι ζητούν διαφάνεια και έγκαιρη ενημέρωση για τις αλλαγές.»</p>' ];
$vague_group_check = $R::check_quotes( $vague_group_draft, $req_sections );
jt_check( '#531 vague group noun without named speaker warns in quotes check', isset( $vague_group_check['passed'] ) && true === $vague_group_check['passed'] && false !== stripos( implode( ' ', (array) ( $vague_group_check['warnings'] ?? [] ) ), 'no named speaker or document' ) );
$location_only_draft = [ 'body' => '<p>Στη Λευκωσία δήλωσε: «Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης.»</p>' ];
$location_only_check = $R::check_quotes( $location_only_draft, $req_sections );
jt_check( '#531 location-only attribution without named speaker warns in quotes check', isset( $location_only_check['passed'] ) && true === $location_only_check['passed'] && false !== stripos( implode( ' ', (array) ( $location_only_check['warnings'] ?? [] ) ), 'no named speaker or document' ) );
$generic_doc_draft = [ 'body' => '<p>Η ανακοίνωση ανέφερε: «Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης.»</p>' ];
$generic_doc_check = $R::check_quotes( $generic_doc_draft, $req_sections );
jt_check( '#531 generic document noun without issuing body warns in quotes check', isset( $generic_doc_check['passed'] ) && true === $generic_doc_check['passed'] && false !== stripos( implode( ' ', (array) ( $generic_doc_check['warnings'] ?? [] ) ), 'no named speaker or document' ) );
$named_doc_draft = [ 'body' => '<p>Η ανακοίνωση της δημοτικής αρχής ανέφερε: «Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης.»</p>' ];
$named_doc_check = $R::check_quotes( $named_doc_draft, $req_sections );
jt_check( '#531 named document with issuing body matching source passes quotes check cleanly', isset( $named_doc_check['passed'] ) && true === $named_doc_check['passed'] && empty( $named_doc_check['warnings'] ) );
$plural_generic_doc_draft = [ 'body' => '<p>Οι ανακοινώσεις ανέφεραν: «Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης.»</p>' ];
$plural_generic_doc_check = $R::check_quotes( $plural_generic_doc_draft, $req_sections );
jt_check( '#531 plural generic document noun without issuing body warns in quotes check', isset( $plural_generic_doc_check['passed'] ) && true === $plural_generic_doc_check['passed'] && false !== stripos( implode( ' ', (array) ( $plural_generic_doc_check['warnings'] ?? [] ) ), 'no named speaker or document' ) );
$media_generic_draft = [ 'body' => '<p>Τα μέσα ενημέρωσης ανέφεραν: «Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης.»</p>' ];
$media_generic_check = $R::check_quotes( $media_generic_draft, $req_sections );
jt_check( '#531 generic media attribution without named outlet warns in quotes check', isset( $media_generic_check['passed'] ) && true === $media_generic_check['passed'] && false !== stripos( implode( ' ', (array) ( $media_generic_check['warnings'] ?? [] ) ), 'no named speaker or document' ) );
$bare_verb_quote_draft = [ 'body' => '<p>Δήλωσε: «Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης.»</p>' ];
$bare_verb_quote_check = $R::check_quotes( $bare_verb_quote_draft, $req_sections );
jt_check( '#531 bare reporting verb without named speaker warns in quotes check', isset( $bare_verb_quote_check['passed'] ) && true === $bare_verb_quote_check['passed'] && false !== stripos( implode( ' ', (array) ( $bare_verb_quote_check['warnings'] ?? [] ) ), 'no named speaker or document' ) );
$vague_quote_draft = [ 'body' => '<p>Πηγές ανέφεραν: «Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης.»</p>' ];
$vague_quote_check = $R::check_quotes( $vague_quote_draft, $req_sections );
jt_check( '#531 vague attribution without named speaker warns in quotes check', isset( $vague_quote_check['passed'] ) && true === $vague_quote_check['passed'] && false !== stripos( implode( ' ', (array) ( $vague_quote_check['warnings'] ?? [] ) ), 'no named speaker or document' ) );
$mismatch_speaker_draft = [ 'body' => '<p>Ο υπουργός δήλωσε: «Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης.»</p>' ];
$mismatch_speaker_check = $R::check_quotes( $mismatch_speaker_draft, $req_sections );
jt_check( '#531 speaker absent from matching source warns in quotes check', isset( $mismatch_speaker_check['passed'] ) && true === $mismatch_speaker_check['passed'] && false !== stripos( implode( ' ', (array) ( $mismatch_speaker_check['warnings'] ?? [] ) ), 'does not appear in the matching source' ) );

// v2.143.49: canonical URL normalization, link repair, and Writer Πηγές stripping.
$aa_req = [
    'verified_sources' => [
        [
            'id'          => 'aa1',
            'source_type' => 'web_search',
            'url'         => 'https://www.aa.com.tr/en/europe/european-lawmakers-condemn-us-strikes-on-cuba-urge-eu-to-act/4173395',
            'title'       => 'AA Story',
            'publisher'   => 'Anadolu Agency',
            'language'    => 'en',
        ],
        [
            'id'          => 'rik1',
            'source_type' => 'web_search',
            'url'         => 'https://news.rik.cy/article/2026/12/29/example',
            'title'       => 'RIK Story',
            'publisher'   => 'RIK',
            'language'    => 'el',
        ],
        [
            'id'          => 'q1',
            'source_type' => 'web_search',
            'url'         => 'https://www.theguardian.com/world/live/2026/dec/29/story?page=with:block-123&utm_source=x',
            'title'       => 'Guardian Live',
            'publisher'   => 'Guardian',
            'language'    => 'en',
        ],
        [
            'id'          => 'dos1',
            'source_type' => 'dossier_story',
            'url'         => 'https://dossier.example/leak',
            'title'       => 'Dossier',
        ],
        [
            'id'  => 'notype1',
            'url' => 'https://notype.example/leak',
        ],
    ],
];
jt_check(
    'v2.143.49 norm_url treats http/https, leading www., default port, trailing slash, fragment and tracking params as equivalent',
    $R::norm_url( 'https://aa.com.tr/en/europe/european-lawmakers-condemn-us-strikes-on-cuba-urge-eu-to-act/4173395' )
        === $R::norm_url( 'https://www.aa.com.tr/en/europe/european-lawmakers-condemn-us-strikes-on-cuba-urge-eu-to-act/4173395' )
    && $R::norm_url( 'http://aa.com.tr:80/en/europe/european-lawmakers-condemn-us-strikes-on-cuba-urge-eu-to-act/4173395/?utm_source=rss&fbclid=abc123#top' )
        === $R::norm_url( 'https://www.aa.com.tr/en/europe/european-lawmakers-condemn-us-strikes-on-cuba-urge-eu-to-act/4173395' )
    && $R::norm_url( 'https://www.aa.com.tr:443/path/' ) === $R::norm_url( 'https://aa.com.tr/path' )
    && $R::norm_url( 'https://aa.com.tr:8080/path' ) !== $R::norm_url( 'https://aa.com.tr/path' )
);
jt_check(
    'v2.143.49 norm_url preserves meaningful query params and non-www subdomains',
    $R::norm_url( 'https://news.rik.cy/article/2026/12/29/example' ) !== $R::norm_url( 'https://rik.cy/article/2026/12/29/example' )
    && $R::norm_url( 'https://theguardian.com/world/live/2026/dec/29/story?page=with:block-123' )
        === $R::norm_url( 'https://www.theguardian.com/world/live/2026/dec/29/story?page=with:block-123&utm_source=x' )
    && $R::norm_url( 'https://theguardian.com/world/live/2026/dec/29/story?page=with:block-999' )
        !== $R::norm_url( 'https://www.theguardian.com/world/live/2026/dec/29/story?page=with:block-123&utm_source=x' )
);
$rep_html = '<p><a href="https://aa.com.tr/en/europe/european-lawmakers-condemn-us-strikes-on-cuba-urge-eu-to-act/4173395" class="ext">AA</a> '
    . '<a href="http://theguardian.com:80/world/live/2026/dec/29/story?fbclid=xyz&page=with:block-123#sec">G</a> '
    . '<a href="https://dossier.example/leak">Dossier</a> '
    . '<a href="https://notype.example/leak">NoType</a> '
    . '<a href="https://evil.example/bad">Evil</a></p>';
$rep_keep = $R::repair_links( $rep_html, $aa_req, false );
jt_check(
    'v2.143.49 repair_links rewrites canonical variants while leaving dossier/no-type/unverified flagged when unlink=false',
    false !== strpos( $rep_keep['body'], 'href="https://www.aa.com.tr/en/europe/european-lawmakers-condemn-us-strikes-on-cuba-urge-eu-to-act/4173395" class="ext"' )
    && false !== strpos( $rep_keep['body'], 'href="https://evil.example/bad"' )
    && 2 === count( $rep_keep['rewritten'] )
    && 3 === count( $rep_keep['unverified'] )
    && empty( $rep_keep['unlinked'] )
);
$rep_unwrap = $R::repair_links( $rep_html, $aa_req, true );
jt_check(
    'v2.143.49 repair_links unwraps unverified, dossier and no-type links to plain text when unlink=true',
    false !== strpos( $rep_unwrap['body'], 'href="https://www.aa.com.tr/en/europe/european-lawmakers-condemn-us-strikes-on-cuba-urge-eu-to-act/4173395"' )
    && false === strpos( $rep_unwrap['body'], 'evil.example' )
    && false !== strpos( $rep_unwrap['body'], 'Evil' )
    && false === strpos( $rep_unwrap['body'], 'dossier.example' )
    && false === strpos( $rep_unwrap['body'], 'notype.example' )
    && 3 === count( $rep_unwrap['unlinked'] )
);
list( $stripped_html, $did_strip_html ) = $R::strip_writer_piges( '<p>Κείμενο.</p><h2>Πηγές</h2><ul><li><a href="https://evil.example">Fake</a></li></ul>' );
list( $stripped_md, $did_strip_md )     = $R::strip_writer_piges( "Κείμενο.\n\n## Πηγές\n- https://evil.example\n- https://other.example\n" );
jt_check(
    'v2.143.49 strip_writer_piges removes HTML and Markdown Πηγές sections cleanly',
    $did_strip_html && false === strpos( $stripped_html, 'Πηγές' ) && false === strpos( $stripped_html, 'evil.example' )
    && $did_strip_md && false === strpos( $stripped_md, 'Πηγές' ) && false === strpos( $stripped_md, 'evil.example' )
);
$piges_draft = [
    'headline'   => 'Τίτλος',
    'summary'    => 'Σύνοψη',
    'body'       => '<p>Δείτε <a href="https://aa.com.tr/en/europe/european-lawmakers-condemn-us-strikes-on-cuba-urge-eu-to-act/4173395">AA</a>.</p><h2>Πηγές</h2><ul><li>dup</li></ul>',
    'source_ids' => [ 'aa1' ],
];
$pf_checks = $P::run_final_checks( $piges_draft, $aa_req );
$pf_by     = [];
foreach ( $pf_checks as $c ) { $pf_by[ $c['name'] ] = $c; }
$pf_final = $P::finalize_draft( $piges_draft );
jt_check(
    'v2.143.49 run_final_checks rewrites www. variant, strips Writer Πηγές with warning, and finalize_draft outputs single Πηγές',
    true === ( $pf_by['links']['passed'] ?? false )
    && true === ( $pf_by['sources']['passed'] ?? false )
    && false !== stripos( implode( ' ', (array) ( $pf_by['sources']['warnings'] ?? [] ) ), 'stripped' )
    && false !== strpos( $pf_final['body'], 'https://www.aa.com.tr/en/europe/european-lawmakers-condemn-us-strikes-on-cuba-urge-eu-to-act/4173395' )
    && 1 === substr_count( $pf_final['full_html'], '<h2>Πηγές</h2>' )
);
$qa_article_prompt = (string) file_get_contents( dirname( __DIR__ ) . '/assets/prompts/scorecard/article_qa_user_prompt.txt' );
$legal_role_prompt = (string) file_get_contents( dirname( __DIR__ ) . '/assets/prompts/journalist_team/legal_reviewer.txt' );
$fact_role_prompt  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/prompts/journalist_team/fact_checker.txt' );
jt_check( '#531 QA and role prompts cover quote context and translation fidelity', false !== stripos( $qa_article_prompt, 'context' ) && false !== stripos( $qa_article_prompt, 'translat' ) && false !== stripos( $legal_role_prompt, 'translation' ) && false !== stripos( $fact_role_prompt, 'translation' ) );
foreach ( [
    'fact_checker'   => [ ', check named speaker/document attribution, and verify quote context and faithful translation when a quote is translated or paraphrased from another language.', ' and check attribution.' ],
    'legal_reviewer' => [ '; check quote context and cross-language translation fidelity so quotations are not distorted or detached from their named speaker or document;', ';' ],
] as $upgrade_role => $swap ) {
    $opt_key  = 'presshub_ai_journalist_team_prompt_' . $upgrade_role;
    $cur_body = (string) file_get_contents( dirname( __DIR__ ) . '/assets/prompts/journalist_team/' . $upgrade_role . '.txt' );
    $old_body = str_replace( $swap[0], $swap[1], $cur_body );
    update_option( $opt_key, $old_body );
    $upgraded_prompt = $T::role_prompt( $upgrade_role );
    jt_check( "#531 unedited {$upgrade_role} legacy prompt upgrades automatically", $T::is_legacy_journalist_prompt( $opt_key, $old_body ) && false !== stripos( $upgraded_prompt, 'translation' ) );
    update_option( $opt_key, 'Edited custom ' . $upgrade_role . ' prompt.' );
    jt_check( "#531 edited {$upgrade_role} prompt is kept", 'Edited custom ' . $upgrade_role . ' prompt.' === $T::role_prompt( $upgrade_role ) );
    delete_option( $opt_key );
}
jt_check( 'unsafe code removed by filtering check', true === $by_name['unsafe_code']['passed'] && false === stripos( $P::last_filtered_body(), '<script' ) );
jt_check( 'short draft gets a length guidance warning, not a hard stop', true === $by_name['length']['passed'] && false !== stripos( implode( ' ', (array) ( $by_name['length']['warnings'] ?? [] ) ), 'words' ) );
jt_check( 'missing subheadings gets structure guidance warning', true === $by_name['structure']['passed'] && false !== stripos( implode( ' ', (array) ( $by_name['structure']['warnings'] ?? [] ) ), 'subheading' ) );
// Done cannot be accepted when final check fails: Editor review says done twice with bad draft -> fails.
$reset_provider();
$GLOBALS['JT_LIMITS']['max_drafting_rounds'] = 1;
foreach ( [ 'fact_checker', 'copy_editor', 'legal_reviewer', 'seo_editor' ] as $slug ) {
    $GLOBALS['OPTIONS_STORE'][ 'presshub_ai_journalist_team_' . $slug . '_enabled' ] = 0;
}
$req = $base_request();
$answers = $answers_for( $req );
$bad_article = wp_json_encode( [ 'headline' => 'Τίτλος', 'summary' => 'Σύνοψη', 'body' => '<p>Δείτε <a href="https://evil.example/bad">κακή πηγή</a>.</p>', 'source_ids' => [ $req['verified_sources'][0]['id'], $req['verified_sources'][1]['id'] ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$done = wp_json_encode( [ 'decision' => 'done', 'reason' => 'Έτοιμο.', 'instructions' => '', 'question' => '' ], JSON_UNESCAPED_UNICODE );
$decision_revise = wp_json_encode( [ 'decision' => 'revise', 'reason' => 'Αποτυχία ελέγχων.', 'instructions' => 'Διόρθωσε.' ], JSON_UNESCAPED_UNICODE );
$queue_answers( [ $answers[0], $answers[1], $answers[2], $answers[3], $bad_article, $done, $decision_revise, $bad_article ] );
$out = $P::run( $req );
jt_check( 'done refused when a hard final check fails (unverified link)', 'failed' === ( $out['status'] ?? '' ) && ( false !== stripos( $out['reason'] ?? '', 'refused' ) || false !== stripos( $out['reason'] ?? '', 'Maximum drafting' ) ) && false !== stripos( $out['reason'] ?? '', 'links' ) );
// #460: the team gets one revision for a failed hard check; then the topic fails visibly.
$GLOBALS['JT_LIMITS']['max_drafting_rounds'] = 2;
$bad_sections_data = json_decode( $valid_article( $req ), true );
$bad_sections_data['body'] = str_replace( 'Αντιδράσεις κατοίκων', 'Περιφερειακές κινήσεις στο Ισραήλ και ο ρόλος των ΗΠΑ', $bad_sections_data['body'] ) . '<p>Δείτε <a href="https://evil.example/bad">κακή πηγή</a>.</p>';
$bad_sections_json = wp_json_encode( $bad_sections_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$queue_answers( [ $answers[0], $answers[1], $answers[2], $answers[3], $bad_sections_json, $done, $decision_revise, $bad_sections_json, $done, $decision_revise ] );
$out2 = $P::run( $req );
jt_check( 'team path revises a hard-failed draft once then fails visibly', 'failed' === ( $out2['status'] ?? '' ) && false !== stripos( $out2['reason'] ?? '', 'links' ) && false !== stripos( $out2['reason'] ?? '', 'Maximum drafting' ) );
// #461: source-only objection at max_drafting_rounds gets one source-only writer repair step.
$GLOBALS['JT_LIMITS']['max_drafting_rounds'] = 1;
$bad_sources_data = json_decode( $valid_article( $req ), true );
$bad_sources_data['source_ids'] = [ 'dossierinternal' ];
$bad_sources_json = wp_json_encode( $bad_sources_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$queue_answers( [ $answers[0], $answers[1], $answers[2], $answers[3], $bad_sources_json, $done, $decision_revise, $valid_article( $req ) ] );
$out_repaired = $P::run( $req );
jt_check( 'source-only objection at max_drafting_rounds is fixed by source-only repair', 'done' === ( $out_repaired['status'] ?? '' ) && false !== strpos( (string) ( $out_repaired['draft']['piges'] ?? '' ), $req['verified_sources'][0]['url'] ) );
// #461: non-source objection (blocking fact-check finding) at max_drafting_rounds does not trigger source-only repair.
$GLOBALS['OPTIONS_STORE']['presshub_ai_journalist_team_fact_checker_enabled'] = 1;
$blocking_fact_461 = wp_json_encode( [ 'summary' => 'Ένα πρόβλημα.', 'ledger' => [ [ 'claim' => 'Λάθος', 'source_id' => $req['verified_sources'][0]['id'], 'status' => 'unsupported', 'blocking' => true, 'note' => 'Δεν υποστηρίζεται.' ] ] ], JSON_UNESCAPED_UNICODE );
$queue_answers( [ $answers[0], $answers[1], $answers[2], $answers[3], $valid_article( $req ), $blocking_fact_461, $done, $decision_revise ] );
$out_non_source = $P::run( $req );
$GLOBALS['OPTIONS_STORE']['presshub_ai_journalist_team_fact_checker_enabled'] = 0;
jt_check( 'non-source objection at max_drafting_rounds still fails without repair', 'failed' === ( $out_non_source['status'] ?? '' ) && 'max_drafting_rounds' === ( $out_non_source['code'] ?? '' ) );
$GLOBALS['JT_LIMITS']['max_drafting_rounds'] = 1;
foreach ( [ 'fact_checker', 'copy_editor', 'legal_reviewer', 'seo_editor' ] as $slug ) {
    unset( $GLOBALS['OPTIONS_STORE'][ 'presshub_ai_journalist_team_' . $slug . '_enabled' ] );
}
$GLOBALS['JT_LIMITS']['max_drafting_rounds'] = 2;

// #472 G1: internal ids are never shown in [id] form in prompts, and unverified source_ids are dropped + recorded as cuts in the pipeline.
$req_g1 = $req;
$req_g1['evidence_pack']['sources'] = [
    [ 'id' => 'dossiersyntaxi-metarrythmisi-kypros', 'title' => 'Dossier story', 'kind' => 'internal', 'url' => '', 'content' => 'Εσωτερική σύνοψη.' ],
];
$req_g1['evidence_pack']['notes'] = 'Internal note';
PressHub_AI_Knowledge_Cuts::clear_pending();
$g1_answers = $answers;
$g1_writer_data = json_decode( $answers[4], true );
$g1_writer_data['source_ids'][] = 'dossiersyntaxi-metarrythmisi-kypros';
$g1_answers[4] = wp_json_encode( $g1_writer_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$queue_answers( $g1_answers );
$GLOBALS['JT_REQUESTS'] = [];
$out_g1 = $P::run( $req_g1 );
PressHub_AI_Knowledge_Cuts::start_call( PressHub_AI_Journalist_Team::role( 'writer' )['action'] );
$g1_cuts = PressHub_AI_Knowledge_Cuts::last_material();
$writer_prompt_body = '';
foreach ( $GLOBALS['JT_REQUESTS'] as $jr ) {
    $raw_req = (string) ( $jr[1]['body'] ?? ( $jr['body'] ?? '' ) );
    if ( false !== strpos( $raw_req, 'BACKGROUND (internal, not citable' ) ) {
        $writer_prompt_body .= $raw_req;
    }
}
jt_check( 'G1 pipeline drops unverified dossier source_id and records cut', 'done' === ( $out_g1['status'] ?? '' ) && ! in_array( 'dossiersyntaxi-metarrythmisi-kypros', (array) ( $out_g1['draft']['source_ids'] ?? [] ), true ) && ! empty( $g1_cuts ) );
jt_check( 'G1 internal id not exposed as [id] in role prompt', '' !== $writer_prompt_body && false === strpos( $writer_prompt_body, '[dossiersyntaxi-metarrythmisi-kypros]' ) );
// #472 G2: Editor instructions inventing unverified figure "€150–€250" or ungrounded non-numeric claim are blocked and retried.
$bad_editor_plan = wp_json_encode( [ 'decision' => 'write', 'plan' => 'Πλάνο.', 'angle' => 'Γωνία', 'sections' => [ 'Α', 'Β' ], 'roles' => [ 'researcher', 'investigator', 'writer' ], 'ready_when' => 'Δύο πηγές.', 'instructions' => 'Πρόσθεσε αυξήσεις €150–€250 στις συντάξεις.' ], JSON_UNESCAPED_UNICODE );
$chk_g2 = $R::check_editor_instructions( json_decode( $bad_editor_plan, true ), $req, [] );
jt_check( 'G2 check_editor_instructions blocks invented €150–€250 figure', empty( $chk_g2['passed'] ) && false !== strpos( (string) ( $chk_g2['reason'] ?? '' ), '150' ) );
$bad_editor_claim = [ 'decision' => 'write', 'plan' => 'Πλάνο.', 'instructions' => 'Πρόσθεσε δήλωση του Κώστα Παπαδόπουλου για το Ταμείο.' ];
$chk_g2_claim = $R::check_editor_instructions( $bad_editor_claim, $req, [] );
jt_check( 'G2 check_editor_instructions blocks unsourced non-numeric claim/entity', empty( $chk_g2_claim['passed'] ) );
$benign_editor = [ 'decision' => 'write', 'plan' => 'Πλάνο.', 'reason' => 'ΟΚ.', 'instructions' => 'Γράψε το άρθρο με τις δύο πηγές.' ];
$chk_g2_ok = $R::check_editor_instructions( $benign_editor, $req, [] );
jt_check( 'G2 check_editor_instructions allows benign Greek plan/reason', ! empty( $chk_g2_ok['passed'] ) );
$queue_answers( array_merge( [ $bad_editor_plan ], $answers ) );
$out_g2 = $P::run( $req );
jt_check( 'G2 pipeline rejects invented-figure Editor plan and retries', 'done' === ( $out_g2['status'] ?? '' ) );

// 5. Preview action: permission, nonce, audit, no post/email/token.
$reset_provider();
$GLOBALS['JT_LIMITS']['max_drafting_rounds'] = 2;
$sample = $R::sample_work_request();
$sample_answers = $answers_for( $sample );
$queue_answers( $sample_answers );
$GLOBALS['SENT_EMAILS'] = [];
$posts_before = $GLOBALS['POSTS_STORE'] ?? [];
$options_before = array_keys( $GLOBALS['OPTIONS_STORE'] );
$GLOBALS['NONCE_VALID'] = false;
$threw = false;
try { $T::handle_preview(); } catch ( Throwable $e ) { $threw = true; }
jt_check( 'preview handler refuses bad security code', $threw );
jt_check( 'preview bad nonce made no call', 0 === count( $GLOBALS['JT_REQUESTS'] ) );
$GLOBALS['NONCE_VALID'] = true;
// Briefing permission narrowed to manage_options: a user with only edit_others_posts is refused.
add_filter( 'presshub_ai_briefing_cap', static function () { return 'manage_options'; } );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts' ];
$GLOBALS['JT_ANSWERS'] = $sample_answers;
$GLOBALS['JT_REQUESTS'] = [];
$threw = false;
try { $T::handle_preview(); } catch ( Throwable $e ) { $threw = true; }
jt_check( 'preview requires Daily Briefing permission', $threw && 0 === count( $GLOBALS['JT_REQUESTS'] ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'manage_options' ];
$GLOBALS['JT_ANSWERS'] = $sample_answers;
$GLOBALS['JT_REQUESTS'] = [];
$redirect = '';
try { $T::handle_preview(); } catch ( Throwable $e ) { $redirect = $e->getMessage(); }
remove_all_filters( 'presshub_ai_briefing_cap' );
jt_check( 'preview handler runs and redirects back', 0 === strpos( $redirect, 'wp_safe_redirect:' ) );
jt_check( 'preview made sample calls', count( $GLOBALS['JT_REQUESTS'] ) > 0 && 10 === count( $sample_answers ) );
$previews = $T::previews();
jt_check( 'preview record stored', 1 === count( $previews ) );
$preview = reset( $previews );
jt_check( 'preview record has draft/contributions/records/cuts', is_array( $preview ) && ! empty( $preview['output']['draft'] ) && 10 === count( $preview['output']['contributions'] ?? [] ) && 10 === count( $preview['output']['generation_record_ids'] ?? [] ) && array_key_exists( 'cuts', $preview['output'] ?? [] ) );
jt_check( 'preview sent no email', [] === $GLOBALS['SENT_EMAILS'] );
jt_check( 'preview changed no post', ( $GLOBALS['POSTS_STORE'] ?? [] ) === $posts_before );
$new_options = array_diff( array_keys( $GLOBALS['OPTIONS_STORE'] ), $options_before );
jt_check( 'preview made no approval token/scheduled option', ! array_filter( $new_options, static function ( $k ) { return false !== strpos( (string) $k, 'token' ) || false !== strpos( (string) $k, 'approval' ); } ) );
// Audit entry.
$audit_found = false;
global $wpdb;
foreach ( (array) ( $wpdb->tables ?? [] ) as $name => $rows ) {
    if ( false === strpos( (string) $name, 'audit' ) ) { continue; }
    foreach ( (array) $rows as $r ) {
        if ( 'journalist_team_preview_run' === ( $r['event_type'] ?? '' ) ) { $audit_found = true; }
    }
}
jt_check( 'preview writes audit entry', $audit_found );
// Preview box renders for briefing users and shows the latest result.
$box = $T::render_preview_box();
jt_check( 'preview box renders form with security code and result draft', false !== strpos( $box, 'presshub_ai_journalist_team_preview' ) && false !== strpos( $box, 'Run preview' ) && false !== strpos( $box, 'Νέες κυκλοφοριακές ρυθμίσεις' ) && false !== strpos( $box, 'Editor' ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts' ];
jt_check( 'preview box hidden without briefing permission', '' === $T::render_preview_box() );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'manage_options' ];

// Preview record prune after 7 days.
$T::set_now( 1700000000 );
$previews = $T::previews();
$preview = reset( $previews );
$preview['created_at'] = 1700000000 - 6 * 86400;
$stored = $T::previews();
$key = array_key_first( $stored );
$stored[ $key ]['created_at'] = 1700000000 - 6 * 86400;
update_option( $T::PREVIEW_OPTION, $stored, false );
$T::set_now( 1700000000 + 2 * 86400 );
$T::prune_previews();
jt_check( 'preview record older than 7 days pruned', [] === $T::previews() );
$T::set_now( null );

// 6. Uninstall removes the preview store option (child process, minimal stubs).
$child = sys_get_temp_dir() . '/presshub-jt-uninstall-' . uniqid() . '.php';
$stubs = __DIR__ . '/wordpress-stubs.php';
$uninstall = dirname( __DIR__ ) . '/uninstall.php';
$code = '<?php define("WP_UNINSTALL_PLUGIN", "presshub-ai-editor/presshub-ai-editor.php");'
    . 'if (!function_exists("get_users")) { function get_users($a=[]) { return []; } }'
    . 'require ' . var_export( $stubs, true ) . ';'
    . '$GLOBALS["OPTIONS_STORE"] = ["presshub_ai_journalist_team_previews" => [["id" => "p1"]], "unrelated" => "keep"];'
    . 'require ' . var_export( $uninstall, true ) . ';'
    . 'echo (isset($GLOBALS["OPTIONS_STORE"]["presshub_ai_journalist_team_previews"]) ? "STILL_THERE" : "GONE") . "|" . (isset($GLOBALS["OPTIONS_STORE"]["unrelated"]) ? "KEEP" : "LOST");';
file_put_contents( $child, $code );
$child_out = [];
$child_rc  = 0;
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $child ) . ' 2>&1', $child_out, $child_rc );
@unlink( $child );
$child_text = implode( "\n", $child_out );
jt_check( 'uninstall removes preview records option', 0 === $child_rc && false !== strpos( $child_text, 'GONE|KEEP' ) );
jt_check( 'uninstall removal checked cleanly', '' !== $child_text );

if ( $failures > 0 ) {
    echo "JournalistTeamTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "JournalistTeamTest: ALL {$checks} CHECKS PASSED\nOK\n";
