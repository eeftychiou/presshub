<?php
/**
 * #309 (E9): every active, rendered, scalar setting declares its default in
 * the registry (rule 2.5), so the field can show "Default: …" and Reset.
 *
 * Not covered on purpose:
 *  - secrets and remove flags (no default to show);
 *  - prompts and templates (their default is an asset file, rule 7.3);
 *  - list (array) settings.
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
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$failures = [];
$checked  = 0;
foreach ( PressHub_Settings_Registry::all() as $key => $e ) {
    if ( 'active' !== ( $e['status'] ?? '' ) || empty( $e['rendered'] ) || ! empty( $e['secret'] ) || ! empty( $e['removes'] ) ) {
        continue;
    }
    // A prompt or template text (default from an asset file), not settings that
    // merely mention prompts: the prompt debug switch, the image prompt model and
    // provider, or the template choosers.
    // #536 slice 1: the editorial principles document is seeded from a prompt
    // asset (rule 7.3), even though its key does not contain "prompt".
    $is_text_asset = ( false !== strpos( $key, 'prompt' ) || false !== strpos( $key, 'template' ) || 'presshub_ai_research_principles' === $key )
        && ! preg_match( '/(_model|_provider|_image_template|^presshub_ai_debug_prompts)$/', $key );
    if ( 'array' === ( $e['type'] ?? '' ) || $is_text_asset ) {
        continue;
    }
    ++$checked;
    if ( ! array_key_exists( 'default', $e ) && empty( $e['default_callback'] ) ) {
        $failures[] = "{$key} has no registry default (add 'default' or 'default_callback' in settings-registry-data.php).";
        continue;
    }
    $default = PressHub_Settings_Registry::default_value( (string) $key );
    if ( ! is_scalar( $default ) ) {
        $failures[] = "{$key} has a non-scalar default.";
    }
}

if ( $checked < 150 ) {
    $failures[] = "Expected the scalar settings to be checked; only {$checked} were.";
}
if ( $failures ) {
    echo "FAIL\n";
    foreach ( $failures as $f ) {
        echo '  - ' . $f . "\n";
    }
    exit( 1 );
}
echo "SettingsRegistryDefaultsCoverageTest: {$checked} scalar settings declare their default.\nOK\n";
