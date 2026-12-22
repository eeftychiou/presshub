<?php
/**
 * #456: Export logs & diagnostics for a chosen time period.
 *
 * Red acceptance tests written before implementation. Guards missing classes /
 * methods so the parent commit fails cleanly with assertions (no fatals).
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'upload_files', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();
PressHub_Settings_Registry::reset();
PressHub_Settings_Registry::ensure_registered();

$dx_failures = 0;
$dx_checks   = 0;
function dx_check( string $label, bool $ok ): void {
    global $dx_failures, $dx_checks;
    $dx_checks++;
    if ( ! $ok ) {
        $dx_failures++;
        echo "  FAIL: {$label}\n";
    }
}

$settings = class_exists( 'PressHub_AI_Settings_Storage' );
dx_check( 'Settings storage has log export max span getter', $settings && method_exists( 'PressHub_AI_Settings_Storage', 'get_log_export_max_span_days' ) );
dx_check( 'Settings storage has log export max size getter', $settings && method_exists( 'PressHub_AI_Settings_Storage', 'get_log_export_max_size_mb' ) );
dx_check( 'Log export max span default is 31 days', $settings && method_exists( 'PressHub_AI_Settings_Storage', 'get_log_export_max_span_days' ) && 31 === PressHub_AI_Settings_Storage::get_log_export_max_span_days() );
dx_check( 'Log export max size default is 25 MB', $settings && method_exists( 'PressHub_AI_Settings_Storage', 'get_log_export_max_size_mb' ) && 25 === PressHub_AI_Settings_Storage::get_log_export_max_size_mb() );
$reg = PressHub_Settings_Registry::get( 'presshub_ai_log_export_max_span_days' );
dx_check( 'Max span setting is registered in Logging & retention', is_array( $reg ) && 'ai' === ( $reg['page'] ?? '' ) && 'advanced' === ( $reg['tab'] ?? '' ) && 'presshub_ai_logging' === ( $reg['section'] ?? '' ) && 'days' === ( $reg['unit'] ?? '' ) );
$reg2 = PressHub_Settings_Registry::get( 'presshub_ai_log_export_max_size_mb' );
dx_check( 'Max size setting is registered in Logging & retention', is_array( $reg2 ) && 'ai' === ( $reg2['page'] ?? '' ) && 'advanced' === ( $reg2['tab'] ?? '' ) && 'presshub_ai_logging' === ( $reg2['section'] ?? '' ) && 'MB' === ( $reg2['unit'] ?? '' ) );
dx_check( 'Settings render exposes both export limit fields', method_exists( 'PressHub_AI_Settings_Render', 'render_log_export_max_span_days_field' ) && method_exists( 'PressHub_AI_Settings_Render', 'render_log_export_max_size_mb_field' ) );

$export_class = 'PressHub_AI_Diagnostics_Export';
dx_check( 'Diagnostics export class exists', class_exists( $export_class ) );
dx_check( 'Export hooks register the admin-post action', class_exists( $export_class ) && method_exists( $export_class, 'register_hooks' ) && has_action( 'admin_post_presshub_ai_export_diagnostics' ) );
dx_check( 'Export class exposes parse_request/preflight/stream_export/render_card', class_exists( $export_class ) && method_exists( $export_class, 'parse_request' ) && method_exists( $export_class, 'preflight' ) && method_exists( $export_class, 'stream_export' ) && method_exists( $export_class, 'render_card' ) );

$uninstall = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
dx_check( 'Uninstall lists the two export limit options', false !== strpos( $uninstall, 'presshub_ai_log_export_max_span_days' ) && false !== strpos( $uninstall, 'presshub_ai_log_export_max_size_mb' ) );
$help = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-help-admin.php' );
dx_check( 'Help page mentions the diagnostics export card', false !== strpos( $help, 'Export logs & diagnostics' ) );
$render = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-settings-render.php' );
dx_check( 'Audit event filter exposes logs_exported/logs_export_refused', false !== strpos( $render, 'logs_exported' ) && false !== strpos( $render, 'logs_export_refused' ) );

if ( class_exists( $export_class ) ) {
    $GLOBALS['OPTIONS_STORE']['timezone_string'] = 'Europe/Nicosia';
    $GLOBALS['OPTIONS_STORE']['presshub_ai_log_export_max_span_days'] = 31;
    $GLOBALS['OPTIONS_STORE']['presshub_ai_log_export_max_size_mb'] = 25;
    $raw = [
        'from_local' => '2026-12-22T18:00',
        'to_local'   => '2026-12-22T19:00',
        'parts'      => [ 'app_log' => '1', 'generation_records' => '1' ],
        'post_id'    => '',
        'research_date' => '',
    ];
    try {
        $req = PressHub_AI_Diagnostics_Export::parse_request( $raw );
    } catch ( Throwable $t ) {
        $req = $t;
    }
    dx_check( 'parse_request accepts a one-hour site-time range', is_array( $req ) && ( $req['from_utc'] ?? '' ) === '2026-12-22 16:00:00' && ( $req['to_utc'] ?? '' ) === '2026-12-22 17:00:00' );
    try {
        $bad = PressHub_AI_Diagnostics_Export::parse_request( array_merge( $raw, [ 'from_local' => '2026-11-01T00:00', 'to_local' => '2026-12-22T19:00' ] ) );
    } catch ( Throwable $t ) {
        $bad = $t;
    }
    dx_check( 'parse_request refuses a range wider than max span', is_wp_error( $bad ) && 'export_span_too_wide' === $bad->get_error_code() );
    try {
        $req2 = PressHub_AI_Diagnostics_Export::parse_request( array_merge( $raw, [ 'research_date' => '2026-12-22' ] ) );
    } catch ( Throwable $t ) {
        $req2 = $t;
    }
    dx_check( 'Research date expands the window to the whole day', is_array( $req2 ) && ( $req2['from_local'] ?? '' ) === '2026-12-22 00:00' && ( $req2['to_local'] ?? '' ) === '2026-12-22 23:59:59' && ! empty( $req2['parts']['research_day'] ) );
    dx_check( 'Research date returns 2.133.0 plugin version', defined( 'PRESSHUB_AI_VERSION' ) && '2.133.0' === PRESSHUB_AI_VERSION );
}

echo "\nDiagnosticsExportTest: " . ( 0 === $dx_failures ? "OK ({$dx_checks} checks)" : "FAIL ({$dx_failures} of {$dx_checks} checks failed)" ) . "\n";
exit( 0 === $dx_failures ? 0 : 1 );
