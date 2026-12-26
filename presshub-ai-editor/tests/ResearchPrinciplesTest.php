<?php
/**
 * #536 slice 1: editorial principles document for the Research Orchestrator.
 *
 * Acceptance test written before the implementation (red first).
 *  1. The principles prompt asset exists and the prompt loader exposes it.
 *  2. Settings "Editorial principles" and "Principles characters sent to the
 *     Orchestrator" are registered, rendered in Daily Briefing, seeded from the
 *     asset, clamped, sanitized without HTML, and readable through one getter.
 *  3. The Orchestrator view carries the principles on every call; text over the
 *     character budget is clipped and the cut is recorded for research_orchestrator.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
if ( ! function_exists( 'delete_post_meta' ) ) {
    function delete_post_meta( $post_id, $key, $value = '' ) {
        unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] );
        return true;
    }
}
if ( ! function_exists( 'add_meta_box' ) ) { function add_meta_box( $id, $title, $callback, $screen = null, $context = 'advanced', $priority = 'default' ) { return true; } }
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );

require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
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

$S = 'PressHub_AI_Settings_Storage';
$O = 'PressHub_AI_Research_Orchestrator';
$L = 'PressHub_AI_Prompt_Loader';

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Token_Logger::create_table();
PressHub_AI_Audit_Logger::create_table();
$O::create_table();

// ---------------------------------------------------------------------
// 1. Asset and prompt loader.
// ---------------------------------------------------------------------
$asset_path = dirname( __DIR__ ) . '/assets/prompts/research/editorial_principles.txt';
$asset_text = is_readable( $asset_path ) ? (string) file_get_contents( $asset_path ) : '';
rp_check( 'editorial principles asset exists and is not empty', is_readable( $asset_path ) && '' !== trim( $asset_text ) );
rp_check( 'asset is the approved editorial principles text', false !== strpos( $asset_text, 'EDITORIAL PRINCIPLES FOR RESEARCH ARTICLES' ) && false !== stripos( $asset_text, 'hard limits' ) && false !== stripos( $asset_text, 'one story' ) && false !== stripos( $asset_text, 'Languages' ) && false !== stripos( $asset_text, 'Repeats and follow-ups' ) );
rp_check( 'asset says language mix is encouraged, not required', false !== stripos( $asset_text, 'encouraged, not required' ) );
rp_check( 'asset says the repeat window is shown with the prompt', false !== stripos( $asset_text, 'repeat window shown with this prompt' ) );
rp_check( 'prompt loader exposes the editorial principles default', method_exists( $L, 'get_research_editorial_principles' ) );
if ( method_exists( $L, 'get_research_editorial_principles' ) ) {
    rp_check( 'loader returns the asset text', trim( $L::get_research_editorial_principles() ) === trim( $asset_text ) );
} else {
    rp_check( 'loader returns the asset text', false );
}

// ---------------------------------------------------------------------
// 2. Settings: registry, render, sanitizer, getter, seeding.
// ---------------------------------------------------------------------
$entry = PressHub_Settings_Registry::all()['presshub_ai_research_principles'] ?? null;
rp_check( 'principles setting registered active/rendered', is_array( $entry ) && 'active' === ( $entry['status'] ?? '' ) && ! empty( $entry['rendered'] ) && 'research' === ( $entry['group'] ?? '' ) && 'Editorial principles' === ( $entry['label'] ?? '' ) && '' !== trim( (string) ( $entry['help'] ?? '' ) ) );
rp_check( 'principles setting belongs to Daily Briefing', 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_principles' ) );

$max_entry = PressHub_Settings_Registry::all()['presshub_ai_research_principles_max_chars'] ?? null;
rp_check( 'principles budget setting registered active/rendered/default 4000', is_array( $max_entry ) && 'active' === ( $max_entry['status'] ?? '' ) && ! empty( $max_entry['rendered'] ) && 'research' === ( $max_entry['group'] ?? '' ) && 'integer' === ( $max_entry['type'] ?? '' ) && 4000 === ( $max_entry['default'] ?? null ) && 'characters' === ( $max_entry['unit'] ?? '' ) );
rp_check( 'principles budget setting belongs to Daily Briefing', 'daily-briefing' === PressHub_Settings_Sections::section_of( 'presshub_ai_research_principles_max_chars' ) );

$daily = presshub_test_render_section( 'daily-briefing' );
rp_check( 'Daily Briefing renders the principles field', false !== strpos( $daily, 'name="presshub_ai_research_principles"' ) );
rp_check( 'Daily Briefing renders the principles budget field', false !== strpos( $daily, 'name="presshub_ai_research_principles_max_chars"' ) );

$has_max_san = method_exists( $S, 'sanitize_research_principles_max_chars' );
$has_max_get = method_exists( $S, 'get_research_principles_max_chars' );
rp_check( 'principles budget sanitizer exists', $has_max_san );
rp_check( 'principles budget getter exists', $has_max_get );
if ( $has_max_san ) {
    rp_check( 'principles budget clamps 500-10000 and defaults 4000', 500 === $S::sanitize_research_principles_max_chars( 10 ) && 10000 === $S::sanitize_research_principles_max_chars( 99999 ) && 4000 === $S::sanitize_research_principles_max_chars( 'abc' ) && 4000 === $S::sanitize_research_principles_max_chars( '' ) );
} else {
    rp_check( 'principles budget clamps 500-10000 and defaults 4000', false );
}
if ( $has_max_get ) {
    $GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles_max_chars'] = 2500;
    rp_check( 'principles budget getter reads the stored value', 2500 === $S::get_research_principles_max_chars() );
    unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles_max_chars'] );
    rp_check( 'principles budget getter falls back to 4000', 4000 === $S::get_research_principles_max_chars() );
} else {
    rp_check( 'principles budget getter reads the stored value', false );
    rp_check( 'principles budget getter falls back to 4000', false );
}

$has_san = method_exists( $S, 'sanitize_research_principles' );
$has_get = method_exists( $S, 'get_research_principles' );
$has_seed = method_exists( $S, 'seed_default_research_principles' );
rp_check( 'principles sanitizer exists', $has_san );
rp_check( 'principles getter exists', $has_get );
rp_check( 'principles seeder exists', $has_seed );
if ( $has_san ) {
    $clean = $S::sanitize_research_principles( "  <script>alert(1)</script>Keep <b>this</b>\nline 2  " );
    rp_check( 'principles sanitizer keeps plain text lines and strips HTML', false !== strpos( $clean, 'Keep' ) && false !== strpos( $clean, 'line 2' ) && false === strpos( $clean, '<' ) && false === strpos( $clean, '>' ) );
    rp_check( 'principles sanitizer trims and handles non-scalars', 'Keep' === $S::sanitize_research_principles( '  Keep  ' ) && '' === $S::sanitize_research_principles( [ 'x' ] ) );
} else {
    rp_check( 'principles sanitizer keeps plain text lines and strips HTML', false );
    rp_check( 'principles sanitizer trims and handles non-scalars', false );
}
if ( $has_get && $has_seed ) {
    $GLOBALS['OPTIONS_STORE'] = [];
    $S::seed_default_research_principles();
    rp_check( 'seeding stores the asset text in the option', trim( (string) ( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles'] ?? '' ) ) === trim( $asset_text ) );
    rp_check( 'getter returns the seeded asset text', trim( $S::get_research_principles() ) === trim( $asset_text ) );
    $GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles'] = 'CUSTOM PRINCIPLES';
    $S::seed_default_research_principles();
    rp_check( 'seeding keeps an edited stored text', 'CUSTOM PRINCIPLES' === ( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles'] ?? '' ) && 'CUSTOM PRINCIPLES' === $S::get_research_principles() );
    unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles'] );
    rp_check( 'empty option falls back to the asset text', trim( $S::get_research_principles() ) === trim( $asset_text ) );
} else {
    rp_check( 'seeding stores the asset text in the option', false );
    rp_check( 'getter returns the seeded asset text', false );
    rp_check( 'seeding keeps an edited stored text', false );
    rp_check( 'empty option falls back to the asset text', false );
}

// ---------------------------------------------------------------------
// 3. Orchestrator view, budget clipping and recorded cut.
// ---------------------------------------------------------------------
function rp_provider(): array {
    return [
        [ 'id' => 'gemini-main', 'type' => 'gemini', 'name' => 'Gemini', 'enabled' => true, 'api_key' => 'AIzaSyTESTKEY0000000000000000000000001', 'default_model' => 'gemini-2.5-pro', 'available_models' => [ 'gemini-2.5-pro' ] ],
    ];
}
$GLOBALS['OPTIONS_STORE'] = [
    'presshub_ai_configured_providers' => rp_provider(),
    'presshub_ai_research_articles_enabled' => 1,
    'presshub_ai_research_orchestrator_provider' => 'gemini-main',
    'presshub_ai_research_orchestrator_model' => 'gemini-2.5-pro',
    'presshub_ai_research_principles' => 'PRINCIPLE_MARKER: weigh sources and structure, hard limits still win.',
];
$GLOBALS['POST_META_STORE'] = [];
$GLOBALS['POSTS_STORE'] = [];
$captured = null;
$out = $O::run(
    [ 'post_id' => 77, 'date' => '2026-12-26', 'round' => 1, 'goal' => 'Test principles' ],
    [ 'decide' => static function ( array $view ) use ( &$captured ) {
        $captured = $view;
        return [ 'decision' => 'ready', 'reason' => 'test done' ];
    } ]
);
rp_check( 'orchestrator run reaches ready', is_array( $out ) && 'ready' === ( $out['status'] ?? '' ) );
rp_check( 'orchestrator view carries editorial_principles', is_array( $captured ) && array_key_exists( 'editorial_principles', $captured ) && false !== strpos( (string) $captured['editorial_principles'], 'PRINCIPLE_MARKER' ) );

PressHub_AI_Knowledge_Cuts::clear_pending();
PressHub_AI_Knowledge_Cuts::clear_last_material();
$long_text = str_repeat( 'α', 620 );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles'] = $long_text;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles_max_chars'] = 500;
$captured = null;
$O::run(
    [ 'post_id' => 77, 'date' => '2026-12-26', 'round' => 1, 'goal' => 'Test principles budget' ],
    [ 'decide' => static function ( array $view ) use ( &$captured ) {
        $captured = $view;
        return [ 'decision' => 'ready', 'reason' => 'test done' ];
    } ]
);
$view_principles = is_array( $captured ) ? (string) ( $captured['editorial_principles'] ?? '' ) : '';
rp_check( 'over-budget principles are clipped to 500 characters plus the ellipsis', 500 === mb_substr_count( $view_principles, 'α' ) && '…' === mb_substr( $view_principles, -1 ) && 501 === mb_strlen( $view_principles ) );
PressHub_AI_Knowledge_Cuts::start_call( 'research_orchestrator' );
$cuts = PressHub_AI_Knowledge_Cuts::last_material();
rp_check( 'clipped principles are recorded as a material cut for research_orchestrator', is_array( $cuts ) && 1 === count( $cuts ) && 'editorial principles' === ( $cuts[0]['item'] ?? '' ) && 'clipped' === ( $cuts[0]['reason'] ?? '' ) && 500 === (int) ( $cuts[0]['limit'] ?? 0 ) && 620 === (int) ( $cuts[0]['needed'] ?? 0 ) && 500 === (int) ( $cuts[0]['kept'] ?? 0 ) );

PressHub_AI_Knowledge_Cuts::clear_pending();
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles'] = 'Short principle text.';
$captured = null;
$O::run(
    [ 'post_id' => 77, 'date' => '2026-12-26', 'round' => 1, 'goal' => 'Test principles short' ],
    [ 'decide' => static function ( array $view ) use ( &$captured ) {
        $captured = $view;
        return [ 'decision' => 'ready', 'reason' => 'test done' ];
    } ]
);
PressHub_AI_Knowledge_Cuts::start_call( 'research_orchestrator' );
rp_check( 'a short principles text leaves no cut behind', 'Short principle text.' === (string) ( $captured['editorial_principles'] ?? '' ) && null === PressHub_AI_Knowledge_Cuts::last_material() );

echo "ResearchPrinciplesTest: {$checks} checks\n";
if ( $failures > 0 ) {
    echo "FAIL ({$failures})\n";
    exit( 1 );
}
echo "OK\n";
