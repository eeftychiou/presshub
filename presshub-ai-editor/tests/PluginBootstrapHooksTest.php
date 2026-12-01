<?php
/**
 * PluginBootstrapHooksTest — the plugin file registers every subsystem's hooks.
 *
 * A merge that took one side of presshub-ai-editor.php once dropped
 * PressHub_Model_Catalog::register_hooks() (2.94.1), which silently stopped the daily
 * model-list refresh and its admin-post handler. Each call below must stay in the file.
 */

$plugin   = (string) file_get_contents( dirname( __DIR__ ) . '/presshub-ai-editor.php' );
$failures = 0;
foreach ( [
    'PressHub_Model_Tasks::register_hooks();',
    'PressHub_Model_Catalog::register_hooks();',
    'PressHub_Connection_Status::register_hooks();',
] as $call ) {
    if ( 1 !== substr_count( $plugin, $call ) ) {
        fwrite( STDERR, "FAIL: presshub-ai-editor.php must call {$call} once\n" );
        $failures++;
    }
}
if ( ! preg_match( "/\\* Version: (\\S+)/", $plugin, $h ) || ! preg_match( "/define\\( 'PRESSHUB_AI_VERSION', '([^']+)' \\);/", $plugin, $c ) || $h[1] !== $c[1] ) {
    fwrite( STDERR, "FAIL: the plugin header Version and PRESSHUB_AI_VERSION must match\n" );
    $failures++;
}
if ( $failures > 0 ) {
    exit( 1 );
}
echo "OK\n";
