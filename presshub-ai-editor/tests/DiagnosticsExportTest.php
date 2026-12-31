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

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_post', 'edit_others_posts', 'publish_posts', 'upload_files', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
if ( ! function_exists( 'wp_using_ext_object_cache' ) ) {
    function wp_using_ext_object_cache() {
        return ! empty( $GLOBALS['USING_EXT_OBJECT_CACHE'] );
    }
}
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
dx_check( 'Settings storage has collapse repeats getter/sanitizer with default on', $settings && method_exists( 'PressHub_AI_Settings_Storage', 'get_log_export_collapse_repeats' ) && method_exists( 'PressHub_AI_Settings_Storage', 'sanitize_log_export_collapse_repeats' ) && true === PressHub_AI_Settings_Storage::get_log_export_collapse_repeats() );
$reg_col = PressHub_Settings_Registry::get( 'presshub_ai_log_export_collapse_repeats' );
dx_check( 'Collapse repeated rows setting is registered in Logging & retention', is_array( $reg_col ) && 'ai' === ( $reg_col['page'] ?? '' ) && 'advanced' === ( $reg_col['tab'] ?? '' ) && 'presshub_ai_logging' === ( $reg_col['section'] ?? '' ) && ! empty( $reg_col['checkbox'] ) && 1 === (int) ( $reg_col['default'] ?? 0 ) );
dx_check( 'Settings render exposes collapse repeats field', method_exists( 'PressHub_AI_Settings_Render', 'render_log_export_collapse_repeats_field' ) );

$export_class = 'PressHub_AI_Diagnostics_Export';
dx_check( 'Diagnostics export class exists', class_exists( $export_class ) );
dx_check( 'Export hooks register the admin-post action', class_exists( $export_class ) && method_exists( $export_class, 'register_hooks' ) && has_action( 'admin_post_presshub_ai_export_diagnostics' ) );
dx_check( 'Export class exposes parse_request/preflight/stream_export/render_card', class_exists( $export_class ) && method_exists( $export_class, 'parse_request' ) && method_exists( $export_class, 'preflight' ) && method_exists( $export_class, 'stream_export' ) && method_exists( $export_class, 'render_card' ) );

$uninstall = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
dx_check( 'Uninstall lists the export options', false !== strpos( $uninstall, 'presshub_ai_log_export_max_span_days' ) && false !== strpos( $uninstall, 'presshub_ai_log_export_max_size_mb' ) && false !== strpos( $uninstall, 'presshub_ai_log_export_collapse_repeats' ) );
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
    dx_check( 'Research date returns plugin version', defined( 'PRESSHUB_AI_VERSION' ) && '' !== PRESSHUB_AI_VERSION );
}


// ---------------------------------------------------------------------
// Full export tests (all parts, filters, limits, failures, redaction).
// ---------------------------------------------------------------------

if ( ! function_exists( '_get_cron_array' ) ) {
    function _get_cron_array() {
        return $GLOBALS['DX_CRON'] ?? [];
    }
}

function dx_reset(): void {
    global $wpdb;
    PressHub_AI_Diagnostics_Export::reset_test_seams();
    $GLOBALS['OPTIONS_STORE'] = [
        'timezone_string' => 'Europe/Nicosia',
        'presshub_ai_log_export_max_span_days' => 31,
        'presshub_ai_log_export_max_size_mb' => 25,
    ];
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['GET_POSTS_RESULT'] = [];
    $GLOBALS['DX_CRON'] = [];
    $GLOBALS['DX_TABLES'] = [];
    $GLOBALS['DX_OPTION_ROWS'] = [];
    $GLOBALS['USING_EXT_OBJECT_CACHE'] = false;
    $GLOBALS['OPTIONS_STORE']['presshub_ai_log_export_collapse_repeats'] = 1;
    $GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_post', 'edit_others_posts', 'publish_posts', 'upload_files', 'manage_options' ];
    $GLOBALS['CURRENT_USER_ID'] = 1;
    $GLOBALS['NONCE_VALID'] = true;
    $GLOBALS['JSON_RESPONSES'] = [];
    $_POST = [];
    $_REQUEST = [];
    $wpdb->tables = [
        'wp_presshub_ai_token_logs' => [],
        'wp_presshub_ai_audit_logs' => [],
        'wp_presshub_ai_generation_records' => [],
        'wp_presshub_ai_qa_reviews' => [],
        'wp_presshub_ai_prompt_versions' => [],
        'wp_presshub_ai_prompt_version_uses' => [],
        'wp_presshub_journalist_team_history' => [],
        'wp_presshub_social_queue' => [],
    ];
    $wpdb->auto_increments = [];
    foreach ( array_keys( $wpdb->tables ) as $t ) {
        $GLOBALS['DX_TABLES'][] = $t;
    }
    PressHub_AI_Diagnostics_Export::set_table_exists_override( static function ( $table ) {
        return in_array( $table, $GLOBALS['DX_TABLES'] ?? [], true );
    } );
    if ( method_exists( 'PressHub_AI_Diagnostics_Export', 'set_pipeline_options_override' ) ) {
        PressHub_AI_Diagnostics_Export::set_pipeline_options_override( static function ( array $prefixes ): array {
            return $GLOBALS['DX_OPTION_ROWS'] ?? [];
        } );
    }
}

function dx_seed(): string {
    dx_reset();
    global $wpdb;
    $upload = sys_get_temp_dir() . '/presshub-dx-' . uniqid();
    mkdir( $upload . '/presshub-ai', 0777, true );
    $GLOBALS['UPLOAD_DIR'] = $upload;
    PressHub_AI_Log_Paths::set_base_dir_override( null );
    $app = PressHub_AI_Log_Paths::get_file( 'app' );
    $rot = $app . '.20261222_160000.old';
    file_put_contents( $app, implode( "\n", [
        '[2026-12-22 16:30:00 UTC] [INFO] [tr_455] Research note {"post_id":3303,"action":"research_web_search"}',
        '[2026-12-22 16:31:00 UTC] [ERROR] [tr_other] Other note {"post_id":9999}',
        'Filtered other continuation should stay out',
        '[2026-12-22 16:32:00 UTC] [ERROR] [tr_455] Multiline failure {"post_id":3303}',
        'PHP Warning: Division by zero in /srv/file.php on line 12 sk-CONTLEAK123456789',
        '',
        '#0 /srv/app.php(44): handler()',
        '',
        '[2026-12-22 18:00:00 UTC] [INFO] [tr_late] Out of range later',
    ] ) . "\n" );
    $rot_orphans = "Orphan rotated line before any timestamp password=ORPHANSECRET123\n";
    for ( $i = 1; $i <= 59; $i++ ) {
        $rot_orphans .= "Orphan rotated extra line {$i}\n";
    }
    file_put_contents( $rot, $rot_orphans . "[2026-12-22 16:45:00 UTC] [WARNING] [tr_455] Rotated note\nRotated continuation line\n[2026-12-22 10:00:00 UTC] [INFO] [tr_old] Old rotated note\n" );
    $GLOBALS['DX_APP_FILE'] = $app;
    $GLOBALS['DX_ROT_FILE'] = $rot;

    $GLOBALS['POSTS_STORE'][3303] = [
        'ID' => 3303, 'post_type' => 'post', 'post_status' => 'publish',
        'post_title' => 'Κυπριακό: τελικός τίτλος', 'post_name' => 'kypriako-final',
        'post_content' => '<p>Τελικό κείμενο άρθρου.</p>', 'post_excerpt' => 'Τελική σύνοψη.',
        'post_date' => '2026-12-22 18:40:00', 'post_date_gmt' => '2026-12-22 16:40:00',
        'post_modified' => '2026-12-22 18:50:00', 'post_modified_gmt' => '2026-12-22 16:50:00',
        'post_author' => 1, 'post_password' => '',
    ];
    update_post_meta( 3303, '_presshub_research_article_date', '2026-12-22' );
    update_post_meta( 3303, '_presshub_research_article_topic_key', 'topic-one' );
    update_post_meta( 3303, '_presshub_generation_record_ids', [ 101, 102 ] );
    update_post_meta( 3303, '_presshub_ai_gate_review', [ 'verdict' => 'pass' ] );
    update_post_meta( 3303, '_presshub_research_article_sources', [ [ 'url' => 'https://example.org/a' ] ] );
    update_post_meta( 3303, '_presshub_journalist_team_approval', [ 'approval_state' => 'awaiting_approval', 'round' => 2, 'deadline' => 123, 'scheduled_slot' => 456, 'token_hash' => 'HASHLEAK', 'reply_code_hash' => 'REPLYHASHLEAK' ] );
    update_post_meta( 3303, '_secret_not_presshub', 'SHOULDNOTEXPORT' );

    $gen = [
        [ 'id' => 101, 'created_at' => '2026-12-22 18:30:00', 'trace_id' => 'tr_455', 'kind' => 'research_topic_selection', 'briefing_date' => '2026-12-22', 'edition' => 'morning', 'post_id' => 3303, 'status' => 'success', 'error_message' => '', 'config_json' => json_encode( [ 'action' => 'research_topic_selection', 'date' => '2026-12-22', 'password' => 'supersecret', 'token_hash' => 'TOKHASHLEAK' ] ), 'inputs_json' => json_encode( [ 'date' => '2026-12-22', 'max_queries' => 3 ] ), 'memory_json' => '{}', 'tts_json' => null, 'tts_calls_json' => '[]', 'system_prompt' => 'SYSTEM PROMPT sk-LEAK123456789', 'user_prompt' => 'USER PROMPT password=supersecret Bearer abcdef123456', 'response_text' => 'RAW RESPONSE', 'usage_json' => json_encode( [ 'total_tokens' => 100 ] ), 'duration_ms' => 50 ],
        [ 'id' => 102, 'created_at' => '2026-12-22 18:31:00', 'trace_id' => 'tr_455', 'kind' => 'research_article', 'briefing_date' => '2026-12-22', 'edition' => 'morning', 'post_id' => 3303, 'status' => 'success', 'error_message' => '', 'config_json' => json_encode( [ 'action' => 'research_article', 'date' => '2026-12-22', 'prompt_versions' => [ [ 'key' => 'presshub_ai_research_topic_prompt', 'version_id' => 12 ] ] ] ), 'inputs_json' => json_encode( [ 'date' => '2026-12-22' ] ), 'memory_json' => '{}', 'tts_json' => null, 'tts_calls_json' => '[]', 'system_prompt' => 'ARTICLE SYSTEM PROMPT', 'user_prompt' => 'ARTICLE USER PROMPT', 'response_text' => 'ARTICLE RAW RESPONSE', 'usage_json' => '{}', 'duration_ms' => 60 ],
        [ 'id' => 103, 'created_at' => '2026-12-22 18:32:00', 'trace_id' => 'tr_455', 'kind' => 'journalist_writer', 'briefing_date' => '', 'edition' => '', 'post_id' => 0, 'status' => 'success', 'error_message' => '', 'config_json' => json_encode( [ 'action' => 'journalist_writer', 'date' => '2026-12-22' ] ), 'inputs_json' => json_encode( [ 'date' => '2026-12-22' ] ), 'memory_json' => '{}', 'tts_json' => null, 'tts_calls_json' => '[]', 'system_prompt' => 'WRITER SYSTEM PROMPT', 'user_prompt' => 'WRITER USER PROMPT', 'response_text' => 'WRITER RAW RESPONSE', 'usage_json' => '{}', 'duration_ms' => 70 ],
        [ 'id' => 104, 'created_at' => '2026-12-22 18:33:00', 'trace_id' => 'tr_other', 'kind' => 'briefing_text', 'briefing_date' => '2026-12-22', 'edition' => 'morning', 'post_id' => 9999, 'status' => 'error', 'error_message' => 'briefing failed', 'config_json' => '{}', 'inputs_json' => '{}', 'memory_json' => '{}', 'tts_json' => null, 'tts_calls_json' => '[]', 'system_prompt' => 'OTHER KIND PROMPT', 'user_prompt' => 'OTHER KIND USER', 'response_text' => '', 'usage_json' => '{}', 'duration_ms' => 10 ],
        [ 'id' => 105, 'created_at' => '2026-12-22 10:00:00', 'trace_id' => 'tr_old', 'kind' => 'generic', 'briefing_date' => '', 'edition' => '', 'post_id' => 0, 'status' => 'success', 'error_message' => '', 'config_json' => '{}', 'inputs_json' => '{}', 'memory_json' => '{}', 'tts_json' => null, 'tts_calls_json' => '[]', 'system_prompt' => 'OLD PROMPT', 'user_prompt' => 'OLD USER', 'response_text' => 'OLD RESPONSE', 'usage_json' => '{}', 'duration_ms' => 10 ],
    ];
    $wpdb->tables['wp_presshub_ai_generation_records'] = $gen;
    $wpdb->tables['wp_presshub_ai_token_logs'] = [
        [ 'id' => 1, 'created_at' => '2026-12-22 18:30:00', 'action_trigger' => 'research_web_search', 'provider' => 'deepseek', 'model' => 'deepseek-flash', 'prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15, 'metric_units' => 0, 'duration_ms' => 100, 'status' => 'success', 'user_id' => 1, 'error_message' => '', 'metadata' => json_encode( [ 'trace_id' => 'tr_455', 'post_id' => 3303, 'api_key' => 'sk-TOKENLEAK', 'queries_run' => [ 'q1' ] ] ) ],
        [ 'id' => 2, 'created_at' => '2026-12-22 18:31:00', 'action_trigger' => 'briefing_text', 'provider' => 'gemini', 'model' => 'gemini-3.1-flash', 'prompt_tokens' => 20, 'completion_tokens' => 10, 'total_tokens' => 30, 'metric_units' => 0, 'duration_ms' => 200, 'status' => 'success', 'user_id' => 1, 'error_message' => '', 'metadata' => json_encode( [ 'trace_id' => 'tr_other', 'post_id' => 9999 ] ) ],
        [ 'id' => 3, 'created_at' => '2026-12-22 18:32:00', 'action_trigger' => '', 'provider' => 'scraper', 'model' => '', 'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0, 'metric_units' => 2, 'duration_ms' => 20, 'status' => 'success', 'user_id' => 1, 'error_message' => '', 'metadata' => json_encode( [ 'action' => 'harvest', 'user_id' => 1 ] ) ],
    ];
    $wpdb->tables['wp_presshub_ai_audit_logs'] = [
        [ 'id' => 1, 'created_at' => '2026-12-22 18:30:00', 'user_id' => 1, 'user_login' => 'admin', 'event_type' => 'settings_saved', 'entity_type' => 'post', 'entity_id' => '3303', 'details' => json_encode( [ 'post_id' => 3303, 'note' => 'x' ] ), 'ip_address' => '127.0.0.1' ],
        [ 'id' => 2, 'created_at' => '2026-12-22 18:31:00', 'user_id' => 1, 'user_login' => 'admin', 'event_type' => 'provider_updated', 'entity_type' => 'provider', 'entity_id' => 'p1', 'details' => json_encode( [ 'api_key' => 'sk-AUDITLEAK' ] ), 'ip_address' => '127.0.0.1' ],
        [ 'id' => 3, 'created_at' => '2026-12-22 10:00:00', 'user_id' => 1, 'user_login' => 'admin', 'event_type' => 'old', 'entity_type' => 'post', 'entity_id' => '3303', 'details' => '{}', 'ip_address' => '127.0.0.1' ],
    ];
    $wpdb->tables['wp_presshub_ai_qa_reviews'] = [
        [ 'id' => 1, 'created_at' => '2026-12-22 18:30:00', 'post_id' => 3303, 'trigger_type' => 'research_article', 'context' => 'post', 'verdict' => 'pass', 'content_hash' => 'hash1', 'user_id' => 1, 'trace_id' => 'tr_455', 'editorial_result' => 'pass', 'editorial_score' => 90, 'editorial_threshold' => 80, 'legal_result' => 'pass', 'legal_risk' => 'Low', 'seo_result' => 'pass', 'seo_score' => 85, 'seo_threshold' => 75, 'details_json' => json_encode( [ 'feedback' => 'good', 'token_hash' => 'QAHASHLEAK', 'password' => 'qa-secret' ] ), 'override_user_id' => null, 'override_reason' => null, 'override_at' => null ],
        [ 'id' => 2, 'created_at' => '2026-12-22 18:31:00', 'post_id' => 9999, 'trigger_type' => '', 'context' => 'post', 'verdict' => 'fail', 'content_hash' => 'hash2', 'user_id' => 1, 'trace_id' => 'tr_other', 'editorial_result' => 'skip', 'editorial_score' => null, 'editorial_threshold' => null, 'legal_result' => 'skip', 'legal_risk' => '', 'seo_result' => 'skip', 'seo_score' => null, 'seo_threshold' => null, 'details_json' => json_encode( [ 'trigger' => 'manual', 'checks' => [ 'editorial' => [ 'result' => 'fail', 'score' => 40, 'threshold' => 80 ], 'legal' => [ 'result' => 'pass', 'risk' => 'Low' ], 'seo' => [ 'result' => 'pass', 'score' => 85, 'threshold' => 75 ] ] ] ), 'override_user_id' => null, 'override_reason' => null, 'override_at' => null ],
    ];
    $wpdb->tables['wp_presshub_ai_prompt_versions'] = [
        [ 'id' => 12, 'prompt_key' => 'presshub_ai_research_topic_prompt', 'version' => 2, 'content_hash' => md5( 'writer v2' ), 'content' => 'writer v2', 'source' => 'saved', 'restored_from' => 0, 'user_id' => 1, 'created_at' => '2026-12-20 10:00:00' ],
        [ 'id' => 11, 'prompt_key' => 'presshub_ai_research_topic_prompt', 'version' => 1, 'content_hash' => md5( 'writer v1' ), 'content' => 'writer v1', 'source' => 'baseline', 'restored_from' => 0, 'user_id' => 0, 'created_at' => '2026-12-01 10:00:00' ],
    ];
    $wpdb->tables['wp_presshub_ai_prompt_version_uses'] = [
        [ 'id' => 1, 'version_id' => 12, 'record_id' => 102, 'created_at' => '2026-12-22 18:31:00' ],
    ];
    $wpdb->tables['wp_presshub_journalist_team_history'] = [
        [ 'id' => 1, 'output_type' => 'research_article', 'work_key' => '2026-12-22:topic-one', 'post_id' => 3303, 'date' => '2026-12-22', 'edition' => 'morning', 'topic_key' => 'topic-one', 'story_key' => 'un-story', 'round' => 1, 'kind' => 'version', 'version_no' => 1, 'approval_state' => 'draft', 'author_type' => 'team', 'user_id' => 1, 'role' => 'writer', 'provider' => 'gemini', 'model' => 'gemini-3.1-flash', 'prompt_version' => 'v1', 'generation_record_id' => 102, 'title' => 'Draft title', 'content' => 'Draft content', 'data_json' => '{"note":"h","token_hash":"HISTHASHLEAK","reply_code_hash":"HISTREPLYHASHLEAK"}', 'created_at' => '2026-12-22 18:32:00' ],
    ];
    $wpdb->tables['wp_presshub_social_queue'] = [
        [ 'id' => 1, 'post_id' => 3303, 'platform' => 'x', 'engine' => 'browser', 'status' => 'failed', 'post_copy' => 'SHOULDCATCH', 'media_url' => 'https://example.org/media.mp4', 'media_type' => 'video', 'attempts' => 2, 'max_attempts' => 3, 'scheduled_at' => '2026-12-22 18:30:00', 'dispatched_at' => null, 'external_post_id' => null, 'external_post_url' => null, 'last_error' => 'failed with sk-SOCIALLEAK', 'metadata' => '{"cookie":"SHOULDNOTCOOKIE"}', 'created_at' => '2026-12-22 18:30:00', 'updated_at' => '2026-12-22 18:30:00' ],
        [ 'id' => 2, 'post_id' => 9999, 'platform' => 'facebook', 'engine' => 'api', 'status' => 'pending', 'post_copy' => 'other', 'media_url' => null, 'media_type' => null, 'attempts' => 0, 'max_attempts' => 3, 'scheduled_at' => '2026-12-22 18:35:00', 'dispatched_at' => null, 'external_post_id' => null, 'external_post_url' => null, 'last_error' => '', 'metadata' => null, 'created_at' => '2026-12-22 18:35:00', 'updated_at' => '2026-12-22 18:35:00' ],
    ];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_briefing_text_prompt'] = 'CURRENT BRIEFING PROMPT';
    $GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_run_2026-12-22'] = [
        'date' => '2026-12-22', 'status' => 'done', 'step' => 'draft', 'error' => '',
        'topics' => [ [ 'slug' => 'topic-one', 'title' => 'Topic one', 'story_key' => 'un-story', 'status' => 'done', 'post_id' => 3303, 'generation_record_ids' => [ 101, 102, 103 ], 'prompt_version_refs' => [] ] ],
    ];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_recent'] = [
        [ 'date' => '2026-12-22', 'slug' => 'topic-one', 'story_key' => 'un-story', 'title' => 'Topic one', 'angle' => 'angle', 'post_id' => 3303 ],
        [ 'date' => '2026-12-21', 'slug' => 'older', 'story_key' => 'old', 'title' => 'Older', 'angle' => 'old', 'post_id' => 0 ],
    ];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_posts'] = [ '2026-12-22:topic-one' => 3303 ];
    $GLOBALS['GET_POSTS_RESULT'] = [ 3303 ];
    $GLOBALS['DX_CRON'] = [
        2000000000 => [
            'presshub_ai_research_articles_tick' => [ [ 'schedule' => 'hourly', 'args' => [ 'password' => 'CRONSECRET' ], 'interval' => 3600 ] ],
            'other_plugin_hook' => [ [ 'schedule' => 'daily', 'args' => [] ] ],
        ],
        1900000000 => [
            'presshub_ai_prune_memory_entries' => [ [ 'schedule' => 'daily', 'args' => [] ] ],
        ],
    ];
    $GLOBALS['DX_COMMON'] = [
        'from_local' => '2026-12-22T18:00',
        'to_local' => '2026-12-22T19:00',
        'post_id' => '',
        'research_date' => '',
        'parts' => array_fill_keys( [ 'app_log', 'token_log', 'audit_log', 'generation_records', 'qa_reviews', 'prompt_templates', 'settings', 'environment', 'cron', 'social_state', 'post_details' ], '1' ),
    ];
    return $upload;
}

function dx_run( array $raw, int $max_bytes = 0 ): array {
    if ( $max_bytes > 0 ) {
        PressHub_AI_Diagnostics_Export::set_max_bytes_override( $max_bytes );
    }
    $req = PressHub_AI_Diagnostics_Export::parse_request( $raw );
    if ( is_wp_error( $req ) ) {
        return [ 'error' => $req->get_error_code() ];
    }
    $plan = PressHub_AI_Diagnostics_Export::preflight( $req );
    $out  = '';
    $summary = PressHub_AI_Diagnostics_Export::stream_export( $req, $plan, static function ( $chunk ) use ( &$out ) {
        $out .= $chunk;
    } );
    $data = json_decode( $out, true );
    PressHub_AI_Diagnostics_Export::set_max_bytes_override( null );
    return [ 'req' => $req, 'plan' => $plan, 'summary' => $summary, 'out' => $out, 'data' => $data ];
}

$upload = dx_seed();
$run = dx_run( $GLOBALS['DX_COMMON'] );
dx_check( 'Full export output is valid JSON', is_array( $run['data'] ) );
$data = $run['data'] ?? [];
dx_check( 'Full export is complete', ( $data['status'] ?? '' ) === 'complete' );
dx_check( 'Manifest has format and UTC window', ( $data['manifest']['format'] ?? '' ) === 'presshub-export' && ( $data['from_utc'] ?? '' ) === '2026-12-22 16:00:00' && ( $data['to_utc'] ?? '' ) === '2026-12-22 17:00:00' );
$parts = $data['parts'] ?? [];
dx_check( 'All selected parts present', isset( $parts['app_log'], $parts['token_log'], $parts['audit_log'], $parts['generation_records'], $parts['qa_reviews'], $parts['prompt_templates'], $parts['settings'], $parts['environment'], $parts['cron'], $parts['social_state'], $parts['post_details'] ) );
dx_check( 'post_details skipped without post/research date', ( $parts['post_details']['status'] ?? '' ) === 'skipped' );
$app_lines = array_column( $parts['app_log']['entries'] ?? [], 'line' );
dx_check( 'App log includes active line in range', count( array_filter( $app_lines, static function ( $l ) { return false !== strpos( $l, 'Research note' ); } ) ) === 1 );
dx_check( 'App log includes rotated file line in range', count( array_filter( $app_lines, static function ( $l ) { return false !== strpos( $l, 'Rotated note' ); } ) ) === 1 );
dx_check( 'App log excludes out-of-range and old-rotated lines', 0 === count( array_filter( $app_lines, static function ( $l ) { return false !== strpos( $l, 'Out of range later' ) || false !== strpos( $l, 'Old rotated note' ); } ) ) );
dx_check( 'Token log includes metadata and masked key', count( $parts['token_log']['rows'] ?? [] ) === 3 && false !== strpos( $run['out'], 'queries_run' ) && false === strpos( $run['out'], 'sk-TOKENLEAK' ) );
dx_check( 'Audit log includes rows in range and masks key', count( $parts['audit_log']['rows'] ?? [] ) === 2 && false === strpos( $run['out'], 'sk-AUDITLEAK' ) );
$gen = $parts['generation_records']['records'] ?? [];
dx_check( 'Generation records include all kinds in range with exact prompts', count( $gen ) === 4 && false !== strpos( $run['out'], 'SYSTEM PROMPT' ) && false !== strpos( $run['out'], 'RAW RESPONSE' ) && count( array_filter( $gen, static function ( $r ) { return ( $r['kind'] ?? '' ) === 'briefing_text'; } ) ) === 1 );
dx_check( 'Generation record has decoded config/inputs/usage and prompt versions', isset( $gen[0]['config'], $gen[0]['inputs'], $gen[0]['usage'], $gen[0]['prompt_versions'] ) );
dx_check( 'QA reviews in range decoded', count( $parts['qa_reviews']['rows'] ?? [] ) === 2 && ( $parts['qa_reviews']['rows'][0]['details']['feedback'] ?? '' ) === 'good' );
$app_entries = $parts['app_log']['entries'] ?? [];
$multi_app = array_values( array_filter( $app_entries, static function ( $e ) { return false !== strpos( (string) ( $e['line'] ?? '' ), 'Multiline failure' ); } ) );
$rot_app = array_values( array_filter( $app_entries, static function ( $e ) { return false !== strpos( (string) ( $e['line'] ?? '' ), 'Rotated note' ); } ) );
$research_app = array_values( array_filter( $app_entries, static function ( $e ) { return false !== strpos( (string) ( $e['line'] ?? '' ), 'Research note' ); } ) );
dx_check( 'App log attaches multiline continuation lines (including blank lines) to their parent entry', 1 === count( $multi_app ) && is_array( $multi_app[0]['continuation_lines'] ?? null ) && 3 === count( $multi_app[0]['continuation_lines'] ) && false !== strpos( (string) ( $multi_app[0]['continuation_lines'][0] ?? '' ), 'PHP Warning: Division by zero' ) && ( $multi_app[0]['continuation_lines'][1] ?? 'x' ) === '' && ( $multi_app[0]['continuation_lines'][2] ?? '' ) === '#0 /srv/app.php(44): handler()' );
dx_check( 'App log masks secrets inside continuation lines', false === strpos( (string) json_encode( $multi_app[0]['continuation_lines'] ?? [] ), 'sk-CONTLEAK' ) );
dx_check( 'App log attaches rotated continuation and keeps leading timestamp-less lines in unparsed_samples', 1 === count( $rot_app ) && ( $rot_app[0]['continuation_lines'] ?? [] ) === [ 'Rotated continuation line' ] && count( array_filter( (array) ( $parts['app_log']['unparsed_samples'] ?? [] ), static function ( $s ) { return is_array( $s ) && false !== strpos( (string) ( $s['line'] ?? '' ), 'Orphan rotated line before any timestamp' ); } ) ) === 1 );
dx_check( 'App log caps unparsed_samples and reports the full orphan count and time-window caveat in notes', 50 === count( (array) ( $parts['app_log']['unparsed_samples'] ?? [] ) ) && ! empty( array_filter( (array) ( $parts['app_log']['notes'] ?? [] ), static function ( $n ) { return false !== strpos( (string) $n, '60' ) && false !== stripos( (string) $n, 'time window' ); } ) ) );
dx_check( 'App log masks secrets in unparsed_samples', false === strpos( (string) json_encode( $parts['app_log']['unparsed_samples'] ?? [] ), 'ORPHANSECRET123' ) );
dx_check( 'App log has no unparsed_lines cut or partial status when continuations attach', ( $parts['app_log']['status'] ?? '' ) === 'ok' && empty( array_filter( (array) ( $parts['app_log']['cuts'] ?? [] ), static function ( $c ) { return ( $c['reason'] ?? '' ) === 'unparsed_lines'; } ) ) );
dx_check( 'App log timestamp_utc is ISO-8601 UTC', 1 === count( $research_app ) && ( $research_app[0]['timestamp_utc'] ?? '' ) === '2026-12-22T16:30:00Z' );
$tok_rows = $parts['token_log']['rows'] ?? [];
dx_check( 'Token log rows include populated action and action_trigger with metadata fallback', 3 === count( $tok_rows ) && ( $tok_rows[0]['action'] ?? '' ) === 'research_web_search' && ( $tok_rows[0]['action_trigger'] ?? '' ) === 'research_web_search' && ( $tok_rows[2]['action_trigger'] ?? '' ) === 'harvest' && ( $tok_rows[2]['action'] ?? '' ) === 'harvest' );
dx_check( 'Token/audit/generation/QA rows carry ISO-8601 UTC timestamp_utc converted from site-local created_at', ( $tok_rows[0]['timestamp_utc'] ?? '' ) === '2026-12-22T16:30:00Z' && ( $parts['audit_log']['rows'][0]['timestamp_utc'] ?? '' ) === '2026-12-22T16:30:00Z' && ( $gen[0]['timestamp_utc'] ?? '' ) === '2026-12-22T16:30:00Z' && ( $parts['qa_reviews']['rows'][0]['timestamp_utc'] ?? '' ) === '2026-12-22T16:30:00Z' );
$qa0 = $parts['qa_reviews']['rows'][0] ?? [];
$qa1 = $parts['qa_reviews']['rows'][1] ?? [];
dx_check( 'QA review rows include trigger and nested editorial/legal/seo verdicts', ( $qa0['trigger'] ?? '' ) === 'research_article' && ( $qa0['editorial']['result'] ?? '' ) === 'pass' && ( $qa0['editorial']['score'] ?? null ) === 90 && ( $qa0['editorial']['threshold'] ?? null ) === 80 && ( $qa0['legal']['result'] ?? '' ) === 'pass' && ( $qa0['legal']['risk'] ?? '' ) === 'Low' && ( $qa0['seo']['result'] ?? '' ) === 'pass' && ( $qa0['seo']['score'] ?? null ) === 85 && ( $qa0['seo']['threshold'] ?? null ) === 75 );
dx_check( 'QA review nested verdicts fall back to decoded details when columns are empty', ( $qa1['trigger'] ?? '' ) === 'manual' && ( $qa1['editorial']['result'] ?? '' ) === 'fail' && ( $qa1['editorial']['score'] ?? null ) === 40 && ( $qa1['editorial']['threshold'] ?? null ) === 80 && ( $qa1['legal']['result'] ?? '' ) === 'pass' && ( $qa1['legal']['risk'] ?? '' ) === 'Low' && ( $qa1['seo']['result'] ?? '' ) === 'pass' && ( $qa1['seo']['score'] ?? null ) === 85 && ( $qa1['seo']['threshold'] ?? null ) === 75 );
dx_check( 'QA review flat columns stay as stored while trigger/nested blocks use the merged values', ( $qa1['trigger_type'] ?? 'MISSING' ) === '' && ( $qa1['editorial_result'] ?? '' ) === 'skip' && null === ( $qa1['editorial_score'] ?? null ) && ( $qa1['seo_result'] ?? '' ) === 'skip' && ( $qa1['trigger'] ?? '' ) === 'manual' );
dx_check( 'Prompt templates include full version history and shipped assets', count( array_filter( $parts['prompt_templates']['prompts'] ?? [], static function ( $p ) { return ( $p['key'] ?? '' ) === 'presshub_ai_research_topic_prompt' && count( $p['versions'] ?? [] ) === 2 && in_array( 102, $p['versions'][0]['used_by_records'] ?? [], true ); } ) ) === 1 && count( array_filter( $parts['prompt_templates']['prompts'] ?? [], static function ( $p ) { return ( $p['kind'] ?? '' ) === 'shipped_asset' && ( $p['path'] ?? '' ) === 'research/topic_selector.txt'; } ) ) === 1 );
$prompt_versions_item = array_values( array_filter( $parts['prompt_templates']['prompts'] ?? [], static function ( $p ) { return ( $p['key'] ?? '' ) === 'presshub_ai_research_topic_prompt'; } ) );
dx_check( 'Prompt template version rows carry ISO-8601 UTC timestamp_utc converted from site-local created_at', 1 === count( $prompt_versions_item ) && ( $prompt_versions_item[0]['versions'][0]['timestamp_utc'] ?? '' ) === '2026-12-20T08:00:00Z' );
dx_check( 'Settings snapshot has options and no provider keys', count( $parts['settings']['options'] ?? [] ) >= 1 && isset( $parts['settings']['secrets_left_out'] ) && isset( $parts['settings']['connections'] ) );
dx_check( 'Environment includes versions, extensions and debug status', count( array_filter( $parts['environment']['items'] ?? [], static function ( $i ) { return ( $i['key'] ?? '' ) === 'presshub_version' && ( $i['value'] ?? '' ) === PRESSHUB_AI_VERSION; } ) ) === 1 && count( array_filter( $parts['environment']['items'] ?? [], static function ( $i ) { return ( $i['key'] ?? '' ) === 'php_extensions'; } ) ) === 1 && ( $parts['environment']['debug_log']['status'] ?? '' ) === 'disabled_by_site' );
$cron_events = $parts['cron']['events'] ?? [];
dx_check( 'Cron includes only presshub_* hooks', count( $cron_events ) === 2 && count( array_filter( $cron_events, static function ( $e ) { return 0 === strpos( (string) ( $e['hook'] ?? '' ), 'presshub_' ); } ) ) === 2 );
$social_items = $parts['social_state']['items'] ?? [];
$social_jobs = array_values( array_filter( $social_items, static function ( $i ) { return ! isset( $i['kind'] ); } ) );
dx_check( 'Social state includes jobs in range without payload/copy/metadata', count( $social_jobs ) === 2 && ! isset( $social_jobs[0]['post_copy'] ) && ! isset( $social_jobs[0]['metadata'] ) && ! isset( $social_jobs[0]['media_url'] ) );
dx_check( 'Social state job rows carry ISO-8601 UTC timestamp_utc', count( $social_jobs ) === 2 && ( $social_jobs[0]['timestamp_utc'] ?? '' ) === '2026-12-22T18:30:00Z' );
dx_check( 'Social worker item present', count( array_filter( $social_items, static function ( $i ) { return ( $i['kind'] ?? '' ) === 'worker'; } ) ) === 1 );
dx_check( 'Secrets and forbidden fields absent from file', ! preg_match( '/sk-LEAK|supersecret|abcdef123456|sk-TOKENLEAK|sk-AUDITLEAK|QAHASHLEAK|qa-secret|HASHLEAK|REPLYHASHLEAK|HISTHASHLEAK|HISTREPLYHASHLEAK|CRONSECRET|ORPHANSECRET123|sk-CONTLEAK123456789|sk-SOCIALLEAK|SHOULDCATCH|SHOULDNOTCOOKIE|TOKHASHLEAK|SHOULDNOTEXPORT/', $run['out'] ) );
dx_check( 'Export audited as logs_exported without secrets', count( array_filter( $wpdb->tables['wp_presshub_ai_audit_logs'], static function ( $r ) { return ( $r['event_type'] ?? '' ) === 'logs_exported'; } ) ) >= 1 && false === strpos( json_encode( $wpdb->tables['wp_presshub_ai_audit_logs'] ), 'sk-LEAK' ) && false === strpos( json_encode( $wpdb->tables['wp_presshub_ai_audit_logs'] ), 'supersecret' ) );
dx_check( 'Last export transient recorded', is_array( get_transient( 'presshub_ai_export_last_1' ) ) && ( get_transient( 'presshub_ai_export_last_1' )['status'] ?? '' ) === 'complete' );

// A trailing timestamp-less line belongs to the out-of-range entry before it and is not exported.
$app_before = file_get_contents( $GLOBALS['DX_APP_FILE'] );
file_put_contents( $GLOBALS['DX_APP_FILE'], $app_before . "trailing continuation of out-of-range note\n" );
$run_trail = dx_run( $GLOBALS['DX_COMMON'] );
file_put_contents( $GLOBALS['DX_APP_FILE'], $app_before );
dx_check( 'Continuations of excluded entries stay excluded without an unparsed cut', false === strpos( (string) $run_trail['out'], 'trailing continuation of out-of-range note' ) && empty( array_filter( $run_trail['data']['parts']['app_log']['cuts'] ?? [], static function ( $c ) { return ( $c['reason'] ?? '' ) === 'unparsed_lines'; } ) ) );

// Post ID filter + final article text + post details.
$raw = $GLOBALS['DX_COMMON'];
$raw['post_id'] = '3303';
$run2 = dx_run( $raw );
$d2 = $run2['data'] ?? [];
dx_check( 'Post ID export valid', is_array( $d2 ) );
dx_check( 'Post filter narrows generation records to linked/trace (3 of 4)', count( $d2['parts']['generation_records']['records'] ?? [] ) === 3 && ! in_array( 104, array_column( $d2['parts']['generation_records']['records'] ?? [], 'id' ), true ) );
dx_check( 'Post filter narrows token, audit, QA, app, social', count( $d2['parts']['token_log']['rows'] ?? [] ) === 1 && count( $d2['parts']['audit_log']['rows'] ?? [] ) === 1 && count( $d2['parts']['qa_reviews']['rows'] ?? [] ) === 1 && count( $d2['parts']['app_log']['entries'] ?? [] ) === 3 && count( array_filter( $d2['parts']['social_state']['items'] ?? [], static function ( $i ) { return ! isset( $i['kind'] ); } ) ) === 1 );
dx_check( 'Post filter excludes continuations of filtered entries and omits unparsed_samples', false === strpos( (string) ( $run2['out'] ?? '' ), 'Filtered other continuation should stay out' ) && empty( $d2['parts']['app_log']['unparsed_samples'] ?? [] ) && ! empty( array_filter( (array) ( $d2['parts']['app_log']['notes'] ?? [] ), static function ( $n ) { return false !== stripos( (string) $n, 'filter' ) && false !== stripos( (string) $n, 'timestamp' ); } ) ) );
$pd = $d2['parts']['post_details']['posts'][0] ?? [];
dx_check( 'Post details include final saved article text', ( $pd['final_article']['post_content'] ?? '' ) === '<p>Τελικό κείμενο άρθρου.</p>' && ( $pd['final_article']['post_excerpt'] ?? '' ) === 'Τελική σύνοψη.' );
dx_check( 'Post details include allowlisted meta, approval summary and history only', isset( $pd['presshub_meta']['_presshub_research_article_date'], $pd['presshub_meta']['_approval_state_summary'] ) && ! isset( $pd['presshub_meta']['_presshub_journalist_team_approval'] ) && ! isset( $pd['presshub_meta']['_secret_not_presshub'] ) && count( $pd['history'] ?? [] ) === 1 );
dx_check( 'Post details history rows are normalized with status, summary and ISO-8601 UTC timestamp_utc', ( $pd['history'][0]['status'] ?? '' ) === 'draft' && ( $pd['history'][0]['summary'] ?? '' ) === 'Draft title' && ( $pd['history'][0]['timestamp_utc'] ?? '' ) === '2026-12-22T18:32:00Z' && ! isset( $pd['history'][0]['data_json'] ) );
dx_check( 'Post details do not leak approval/history hashes or meta secrets', false === strpos( json_encode( $pd ), 'HASHLEAK' ) && false === strpos( json_encode( $pd ), 'REPLYHASHLEAK' ) && false === strpos( json_encode( $pd ), 'SHOULDNOTEXPORT' ) && false === strpos( json_encode( $pd ), 'HISTHASHLEAK' ) );

// Research date whole-day run.
$raw = $GLOBALS['DX_COMMON'];
$raw['research_date'] = '2026-12-22';
$run3 = dx_run( $raw );
$d3 = $run3['data'] ?? [];
dx_check( 'Research date parser expands whole day', ( $run3['req']['from_local'] ?? '' ) === '2026-12-22 00:00' && ( $run3['req']['to_local'] ?? '' ) === '2026-12-22 23:59:59' );
dx_check( 'Research date forces generation, post details, QA and research_day', ! empty( $run3['req']['parts']['generation_records'] ) && ! empty( $run3['req']['parts']['post_details'] ) && ! empty( $run3['req']['parts']['qa_reviews'] ) && ! empty( $run3['req']['parts']['research_day'] ) );
$rd = $d3['parts']['research_day']['items'][0] ?? [];
dx_check( 'Research day contains run state, ledger, topics, post and record ids', ( $rd['date'] ?? '' ) === '2026-12-22' && ( $rd['run_state']['date'] ?? '' ) === '2026-12-22' && count( $rd['ledger'] ?? [] ) === 1 && count( $rd['topics'] ?? [] ) === 1 && in_array( 3303, $rd['post_ids'] ?? [], true ) && in_array( 101, $rd['record_ids'] ?? [], true ) );
dx_check( 'Research day includes final article text and QA reviews', ( $d3['parts']['post_details']['posts'][0]['final_article']['post_content'] ?? '' ) === '<p>Τελικό κείμενο άρθρου.</p>' && count( $d3['parts']['qa_reviews']['rows'] ?? [] ) === 1 && count( $d3['parts']['generation_records']['records'] ?? [] ) === 3 );
$days = $d3['parts']['research_day']['items'][0] ?? [];
dx_check( 'Research day generation records scoped to research kinds', ! in_array( 104, array_column( $d3['parts']['generation_records']['records'] ?? [], 'id' ), true ) );

// Research day no_run.
$raw = $GLOBALS['DX_COMMON'];
$raw['research_date'] = '2020-01-02';
$GLOBALS['GET_POSTS_RESULT'] = [];
$run4 = dx_run( $raw );
dx_check( 'Missing research day is no_run, not silent empty', ( $run4['data']['parts']['research_day']['status'] ?? '' ) === 'no_run' && ! empty( $run4['plan']['warnings'] ) );

// Mismatched Post ID and Research date is refused.
$raw = $GLOBALS['DX_COMMON'];
$raw['post_id'] = '9999';
$raw['research_date'] = '2026-12-22';
$GLOBALS['GET_POSTS_RESULT'] = [ 3303 ];
$GLOBALS['POSTS_STORE'][9999] = [ 'ID' => 9999, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Other' ];
$bad = PressHub_AI_Diagnostics_Export::parse_request( $raw );
dx_check( 'Mismatched Post ID and Research date refused', is_wp_error( $bad ) && 'export_post_not_found' !== $bad->get_error_code() );

// Debug log disabled then enabled (opt-in) and masked.
$data_dbg = dx_run( $GLOBALS['DX_COMMON'] );
$dbgfile = $upload . '/debug.log';
file_put_contents( $dbgfile, "[22-Dec-2026 16:30:00 UTC] PHP Warning: password=DEBUGPASS key sk-DEBUGLEAK\n#0 stack frame debug\n\n#1 next frame\n\n[22-Dec-2026 18:00:00 UTC] PHP Warning: later\n" );
PressHub_AI_Diagnostics_Export::set_debug_log_path_override( $dbgfile );
$raw = $GLOBALS['DX_COMMON'];
$raw['parts']['wp_debug_log'] = '1';
$run_dbg = dx_run( $raw );
$dbgl = $run_dbg['data']['parts']['wp_debug_log']['lines'] ?? [];
dx_check( 'Debug log enabled includes masked line in range only with multiline continuations kept', count( $dbgl ) === 1 && false !== strpos( $dbgl[0]['line'] ?? '', 'PHP Warning' ) && false === strpos( $run_dbg['out'], 'DEBUGPASS' ) && false === strpos( $run_dbg['out'], 'sk-DEBUGLEAK' ) && ( $dbgl[0]['continuation_lines'] ?? [] ) === [ '#0 stack frame debug', '', '#1 next frame' ] && ( $run_dbg['data']['parts']['wp_debug_log']['status'] ?? '' ) === 'ok' );
// debug.log edge cases: under a post filter leading orphans, malformed timestamps, impossible dates (31-Feb) and impossible times (25:00:00, minute overflow 16:60:00, second overflow 16:00:60) are left out with an exact note (like app_log); without a filter they stay an unparsed_lines cut. Valid dates such as 29-Feb-2024 are accepted (out of range here) and excluded continuations are dropped and not counted either way.
$dbg_edges = $upload . '/debug-edges.log';
file_put_contents( $dbg_edges, "orphan leading debug line\n[22-Dec-2026 16:30:00 UTC] PHP Warning: in range {\"post_id\":3303}\nstack frame in range\n[22-Foo-2026 16:30:00 UTC] PHP Warning: bad timestamp {\"post_id\":3303}\nbad timestamp stack frame\n[31-Feb-2026 16:30:00 UTC] PHP Warning: impossible date {\"post_id\":3303}\nimpossible date stack frame\n[22-Dec-2026 25:00:00 UTC] PHP Warning: impossible time {\"post_id\":3303}\nimpossible time stack frame\n[22-Dec-2026 16:60:00 UTC] PHP Warning: minute overflow {\"post_id\":3303}\nminute overflow stack frame\n[22-Dec-2026 16:00:60 UTC] PHP Warning: second overflow {\"post_id\":3303}\nsecond overflow stack frame\n[29-Feb-2024 16:30:00 UTC] PHP Warning: valid leap day {\"post_id\":3303}\nvalid leap stack frame\n[22-Dec-2026 16:31:00 UTC] PHP Warning: other {\"post_id\":9999}\nfiltered stack frame\n[22-Dec-2026 18:00:00 UTC] PHP Warning: later\nlate stack frame\n" );
PressHub_AI_Diagnostics_Export::set_debug_log_path_override( $dbg_edges );
$raw_dbg_edges = $GLOBALS['DX_COMMON'];
$raw_dbg_edges['parts'] = [ 'wp_debug_log' => '1' ];
$raw_dbg_edges['post_id'] = '3303';
$run_dbg_edges = dx_run( $raw_dbg_edges );
$dbg_edge_lines = $run_dbg_edges['data']['parts']['wp_debug_log']['lines'] ?? [];
$dbg_edge_cuts = array_values( array_filter( (array) ( $run_dbg_edges['data']['cuts'] ?? [] ), static function ( $c ) { return ( $c['part'] ?? '' ) === 'wp_debug_log' && ( $c['reason'] ?? '' ) === 'unparsed_lines'; } ) );
$dbg_edge_notes = (array) ( $run_dbg_edges['data']['parts']['wp_debug_log']['notes'] ?? [] );
dx_check( 'Debug log under a post filter leaves leading orphan, bad timestamp, impossible date and impossible times (25:00, 16:60, 16:00:60) out with an exact note and no unparsed_lines cut (matches app_log)', 1 === count( $dbg_edge_lines ) && ( $dbg_edge_lines[0]['continuation_lines'] ?? [] ) === [ 'stack frame in range' ] && empty( $dbg_edge_cuts ) && ( $run_dbg_edges['data']['parts']['wp_debug_log']['status'] ?? '' ) === 'ok' && false !== strpos( (string) $run_dbg_edges['out'], 'stack frame in range' ) && false === strpos( (string) $run_dbg_edges['out'], 'filtered stack frame' ) && false === strpos( (string) $run_dbg_edges['out'], 'late stack frame' ) && false === strpos( (string) $run_dbg_edges['out'], 'orphan leading debug line' ) && false === strpos( (string) $run_dbg_edges['out'], 'bad timestamp' ) && false === strpos( (string) $run_dbg_edges['out'], 'impossible date' ) && false === strpos( (string) $run_dbg_edges['out'], 'impossible time' ) && false === strpos( (string) $run_dbg_edges['out'], 'minute overflow' ) && false === strpos( (string) $run_dbg_edges['out'], 'second overflow' ) && false === strpos( (string) $run_dbg_edges['out'], 'valid leap day' ) && in_array( '6 debug.log lines had no parseable timestamp and were left out because a post or research filter is active.', $dbg_edge_notes, true ) );
$raw_dbg_edges_all = $raw_dbg_edges;
$raw_dbg_edges_all['post_id'] = '';
$run_dbg_edges_all = dx_run( $raw_dbg_edges_all );
$dbg_edge_all_lines = $run_dbg_edges_all['data']['parts']['wp_debug_log']['lines'] ?? [];
$dbg_edge_all_cuts = array_values( array_filter( (array) ( $run_dbg_edges_all['data']['cuts'] ?? [] ), static function ( $c ) { return ( $c['part'] ?? '' ) === 'wp_debug_log' && ( $c['reason'] ?? '' ) === 'unparsed_lines'; } ) );
$dbg_edge_all_notes = (array) ( $run_dbg_edges_all['data']['parts']['wp_debug_log']['notes'] ?? [] );
dx_check( 'Debug log without filters still records leading orphans, bad timestamp, impossible date and impossible times (25:00, 16:60, 16:00:60) as an unparsed_lines cut with exact note', 2 === count( $dbg_edge_all_lines ) && 1 === count( $dbg_edge_all_cuts ) && (int) ( $dbg_edge_all_cuts[0]['count'] ?? 0 ) === 6 && 'debug.log lines without a parseable timestamp were left out.' === (string) ( $dbg_edge_all_cuts[0]['note'] ?? '' ) && in_array( '6 debug.log lines had no parseable timestamp and were not included.', $dbg_edge_all_notes, true ) && ( $run_dbg_edges_all['data']['parts']['wp_debug_log']['status'] ?? '' ) === 'partial' && false === strpos( (string) $run_dbg_edges_all['out'], 'orphan leading debug line' ) && false === strpos( (string) $run_dbg_edges_all['out'], 'bad timestamp' ) && false === strpos( (string) $run_dbg_edges_all['out'], 'impossible date' ) && false === strpos( (string) $run_dbg_edges_all['out'], 'impossible time' ) && false === strpos( (string) $run_dbg_edges_all['out'], 'minute overflow' ) && false === strpos( (string) $run_dbg_edges_all['out'], 'second overflow' ) && false === strpos( (string) $run_dbg_edges_all['out'], 'valid leap day' ) );
PressHub_AI_Diagnostics_Export::set_debug_log_path_override( null );
@unlink( $dbg_edges );
PressHub_AI_Diagnostics_Export::set_debug_log_path_override( null );

// Missing optional table: unreadable part, not a fatal/SQL error.
$GLOBALS['DX_TABLES'] = array_values( array_diff( $GLOBALS['DX_TABLES'], [ 'wp_presshub_ai_qa_reviews' ] ) );
$run5 = dx_run( $GLOBALS['DX_COMMON'] );
dx_check( 'Missing QA table marks part unreadable and status partial', ( $run5['data']['parts']['qa_reviews']['status'] ?? '' ) === 'unreadable' && ( $run5['data']['status'] ?? '' ) === 'partial' && ! empty( $run5['plan']['problems'] ) );
$GLOBALS['DX_TABLES'][] = 'wp_presshub_ai_qa_reviews';

// pipeline_state snapshot part (read-only research runs, locks, breakers, next cron).
$options_saved_ps = $GLOBALS['OPTIONS_STORE'];
$cron_saved_ps    = $GLOBALS['DX_CRON'];
$today_ps     = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', time() ) : gmdate( 'Y-m-d', time() );
$yesterday_ps = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', time() - ( defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 ) ) : gmdate( 'Y-m-d', time() - 86400 );
$GLOBALS['OPTIONS_STORE'][ 'presshub_ai_research_articles_run_' . $today_ps ] = [
    'date' => $today_ps, 'status' => 'running', 'step' => 'draft', 'mode' => 'topics', 'attempts' => 1,
    'started_at' => 1700000000, 'next_at' => 1700000060,
    'error' => 'Run failed with key sk-RUNLEAK123456789',
    'topics' => [
        [ 'slug' => 'topic-a', 'topic_key' => 'topic-a', 'story_key' => 'story-a', 'title' => 'Topic A', 'status' => 'done', 'post_id' => 3303, 'attempts' => 2, 'next_at' => 0, 'error' => '', 'path' => 'orchestrator', 'fallback' => false, 'evidence_pack' => [ 'blob' => 'SHOULDNOTEXPORT' ] ],
        [ 'slug' => 'topic-b', 'topic_key' => 'topic-b', 'story_key' => 'story-b', 'title' => 'Topic B', 'status' => 'pending', 'post_id' => 0, 'attempts' => 0, 'next_at' => 1700000060, 'error' => '', 'path' => 'orchestrator', 'fallback' => false ],
    ],
    'evidence_pack' => [ 'blob' => 'SHOULDNOTEXPORT' ],
];
$GLOBALS['OPTIONS_STORE'][ 'presshub_ai_research_articles_run_' . $yesterday_ps ] = [
    'date' => $yesterday_ps, 'status' => 'done', 'step' => 'published', 'mode' => 'topics', 'attempts' => 1,
    'started_at' => 1699900000, 'next_at' => 0, 'error' => '',
    'topics' => [
        [ 'slug' => 'topic-one', 'topic_key' => 'topic-one', 'story_key' => 'un-story', 'title' => 'Topic One', 'status' => 'done', 'post_id' => 3303, 'attempts' => 1, 'next_at' => 0, 'error' => '', 'path' => 'orchestrator', 'fallback' => false ],
    ],
];
$dossier_start_ps = time() - 100;
$dossier_bare_ps  = time() - 50;
$post_lock_ps     = PressHub_AI_Research_Articles::post_lock_option( $today_ps, 'topic-a' );
$breaker_key_ps   = 'presshub_ai_ra_sf_' . md5( $today_ps . ':topic-a' );
$history_collision_ps = PressHub_AI_Journalist_History::run_lock_option( $today_ps . ':topic-a' );
$GLOBALS['OPTIONS_STORE'][ PressHub_AI_Journalist_History::RUN_INDEX ] = [ $today_ps . ':topic-a' ];
$GLOBALS['DX_OPTION_ROWS'] = [
    [ 'option_name' => 'presshub_ai_research_articles_lock', 'option_value' => '2000000000|run_' . $today_ps . '_LOCKTOKENLEAK1234567890' ],
    [ 'option_name' => $post_lock_ps, 'option_value' => '2000000000|POSTLOCKTOKENLEAK123456' ],
    [ 'option_name' => 'presshub_ai_dossier_lock_' . $today_ps, 'option_value' => $dossier_start_ps . ':DOSSECRETTOKEN123456' ],
    [ 'option_name' => 'presshub_ai_dossier_lock_' . $yesterday_ps, 'option_value' => (string) $dossier_bare_ps ],
    [ 'option_name' => 'presshub_ai_approval_mailbox_poll_lock', 'option_value' => '1000000000|EXPIREDLOCKTOKEN1234567' ],
    [ 'option_name' => '_transient_' . $breaker_key_ps, 'option_value' => '1' ],
    [ 'option_name' => '_transient_timeout_' . $breaker_key_ps, 'option_value' => '2000000000' ],
    [ 'option_name' => '_transient_presshub_ai_ra_sf_old', 'option_value' => '1' ],
    [ 'option_name' => '_transient_timeout_presshub_ai_ra_sf_old', 'option_value' => '1000000000' ],
    [ 'option_name' => 'unrelated_option', 'option_value' => 'UNRELATED' ],
];
$GLOBALS['DX_CRON'] = [
    2000000000 => [
        'presshub_ai_research_articles_tick' => [ [ 'schedule' => 'hourly', 'args' => [], 'interval' => 3600 ] ],
        'presshub_ai_research_articles_step' => [ [ 'schedule' => 'single', 'args' => [ $today_ps ], 'interval' => 0 ] ],
        'presshub_ai_approval_mailbox_poll' => [ [ 'schedule' => 'presshub_ai_approval_mailbox_interval', 'args' => [ 'password' => 'CRONSECRET' ], 'interval' => 300 ] ],
    ],
    1900000000 => [
        'presshub_ai_dossier_refresh' => [ [ 'schedule' => 'single', 'args' => [ $today_ps ], 'interval' => 0 ] ],
        'presshub_daily_news_generate' => [ [ 'schedule' => 'daily', 'args' => [], 'interval' => 86400 ] ],
        'other_plugin_hook' => [ [ 'schedule' => 'daily', 'args' => [], 'interval' => 86400 ] ],
    ],
];
$raw_ps = $GLOBALS['DX_COMMON'];
$raw_ps['parts'] = [ 'pipeline_state' => '1' ];
$ps_options_before = $GLOBALS['OPTIONS_STORE'];
$run_ps = dx_run( $raw_ps );
$ps_items = $run_ps['data']['parts']['pipeline_state']['items'] ?? [];
dx_check( 'pipeline_state part is produced and marks the snapshot read-only', is_array( $run_ps['data'] ?? null ) && ( $run_ps['data']['parts']['pipeline_state']['status'] ?? '' ) === 'ok' && $GLOBALS['OPTIONS_STORE'] === $ps_options_before );
$ps_runs = array_values( array_filter( $ps_items, static function ( $i ) { return ( $i['kind'] ?? '' ) === 'research_run'; } ) );
$ps_today = $ps_runs[0] ?? [];
$ps_yest  = $ps_runs[1] ?? [];
dx_check( 'pipeline_state includes today and yesterday research runs without evidence blobs', 2 === count( $ps_runs ) && ( $ps_today['date'] ?? '' ) === $today_ps && true === ( $ps_today['present'] ?? null ) && ( $ps_today['status'] ?? '' ) === 'running' && ( $ps_today['step'] ?? '' ) === 'draft' && 2 === count( $ps_today['topics'] ?? [] ) && ( $ps_today['topics'][0]['topic_key'] ?? '' ) === 'topic-a' && ! isset( $ps_today['topics'][0]['evidence_pack'] ) && ( $ps_today['topics'][1]['topic_key'] ?? '' ) === 'topic-b' && ( $ps_yest['date'] ?? '' ) === $yesterday_ps && ( $ps_yest['status'] ?? '' ) === 'done' && ( $ps_yest['post_id'] ?? 0 ) === 3303 && ( $ps_yest['topic_key'] ?? '' ) === 'topic-one' && ( $ps_yest['last_error'] ?? '' ) === '' && false === strpos( (string) $run_ps['out'], 'SHOULDNOTEXPORT' ) );
dx_check( 'pipeline_state top-level run post_id/topic_key point at the first non-terminal topic', ( $ps_today['topic_key'] ?? '' ) === 'topic-b' && ( $ps_today['post_id'] ?? -1 ) === 0 && ( $ps_today['topics'][0]['post_id'] ?? 0 ) === 3303 );
dx_check( 'pipeline_state masks secrets in run errors', false === strpos( (string) $run_ps['out'], 'sk-RUNLEAK123456789' ) && false !== strpos( (string) ( $ps_today['last_error'] ?? '' ), 'Run failed' ) );
// Missing yesterday run is reported as not present.
unset( $GLOBALS['OPTIONS_STORE'][ 'presshub_ai_research_articles_run_' . $yesterday_ps ] );
$run_ps_missing = dx_run( $raw_ps );
$ps_runs_missing = array_values( array_filter( $run_ps_missing['data']['parts']['pipeline_state']['items'] ?? [], static function ( $i ) { return ( $i['kind'] ?? '' ) === 'research_run'; } ) );
dx_check( 'pipeline_state reports a missing yesterday research run', 2 === count( $ps_runs_missing ) && true === ( $ps_runs_missing[0]['present'] ?? null ) && false === ( $ps_runs_missing[1]['present'] ?? null ) );
$ps_locks = array_values( array_filter( $ps_items, static function ( $i ) { return ( $i['kind'] ?? '' ) === 'lock'; } ) );
$ps_locks_by_opt = [];
foreach ( $ps_locks as $l ) { $ps_locks_by_opt[ (string) ( $l['option'] ?? '' ) ] = $l; }
$rl  = $ps_locks_by_opt['presshub_ai_research_articles_lock'] ?? [];
$jl  = $ps_locks_by_opt[ $post_lock_ps ] ?? [];
$dl  = $ps_locks_by_opt[ 'presshub_ai_dossier_lock_' . $today_ps ] ?? [];
$dlb = $ps_locks_by_opt[ 'presshub_ai_dossier_lock_' . $yesterday_ps ] ?? [];
$ml  = $ps_locks_by_opt['presshub_ai_approval_mailbox_poll_lock'] ?? [];
dx_check( 'pipeline_state includes active locks with masked owner, type, expiry/TTL and hashed post lock mapped to date/topic', 5 === count( $ps_locks ) && $history_collision_ps === $post_lock_ps && ( $rl['type'] ?? '' ) === 'research_date' && ( $rl['date'] ?? '' ) === $today_ps && true === ( $rl['active'] ?? null ) && ( $rl['expires_at'] ?? 0 ) === 2000000000 && ( $rl['expires_at_utc'] ?? '' ) === gmdate( 'Y-m-d\TH:i:s\Z', 2000000000 ) && is_string( $rl['owner'] ?? null ) && false !== strpos( (string) $rl['owner'], '••••' ) && false === strpos( (string) $rl['owner'], 'LOCKTOKENLEAK1234567890' ) && ( $jl['type'] ?? '' ) === 'research_post' && true === ( $jl['active'] ?? null ) && ( $jl['date'] ?? '' ) === $today_ps && ( $jl['topic_key'] ?? '' ) === 'topic-a' && empty( array_filter( $ps_locks, static function ( $l ) { return ( $l['type'] ?? '' ) === 'journalist_team'; } ) ) && ( $dl['type'] ?? '' ) === 'dossier' && ( $dl['expires_at'] ?? 0 ) === $dossier_start_ps + 5400 && true === ( $dl['active'] ?? null ) && ( $dlb['type'] ?? '' ) === 'dossier' && ( $dlb['expires_at'] ?? 0 ) === $dossier_bare_ps + 5400 && ( $ml['type'] ?? '' ) === 'approval_mailbox' && false === ( $ml['active'] ?? null ) );
dx_check( 'pipeline_state masks raw lock tokens and ignores unrelated options', false === strpos( (string) $run_ps['out'], 'LOCKTOKENLEAK1234567890' ) && false === strpos( (string) $run_ps['out'], 'POSTLOCKTOKENLEAK123456' ) && false === strpos( (string) $run_ps['out'], 'DOSSECRETTOKEN123456' ) && false === strpos( (string) $run_ps['out'], 'EXPIREDLOCKTOKEN1234567' ) && false === strpos( (string) $run_ps['out'], 'UNRELATED' ) );
$ps_breakers = array_values( array_filter( $ps_items, static function ( $i ) { return ( $i['kind'] ?? '' ) === 'circuit_breaker'; } ) );
dx_check( 'pipeline_state includes active hashed presshub_ai_ra_sf breakers with date/topic and expiry/TTL', 1 === count( $ps_breakers ) && ( $ps_breakers[0]['key'] ?? '' ) === $breaker_key_ps && true === ( $ps_breakers[0]['active'] ?? null ) && ( $ps_breakers[0]['expires_at'] ?? 0 ) === 2000000000 && ( $ps_breakers[0]['expires_at_utc'] ?? '' ) === gmdate( 'Y-m-d\TH:i:s\Z', 2000000000 ) && ( $ps_breakers[0]['date'] ?? '' ) === $today_ps && ( $ps_breakers[0]['topic_key'] ?? '' ) === 'topic-a' && ( $ps_breakers[0]['source'] ?? '' ) === 'wp_options' );
// Without an external object cache, expired transients in wp_options are never touched via get_transient().
$rows_saved_nocache = $GLOBALS['DX_OPTION_ROWS'];
$transients_saved_nocache = $GLOBALS['TRANSIENT_STORE'] ?? [];
$GLOBALS['DX_OPTION_ROWS'] = [];
$GLOBALS['TRANSIENT_STORE'][ $breaker_key_ps ] = [ 'value' => '1', 'expires_at' => time() - 10 ];
$run_ps_nocache = dx_run( $raw_ps );
dx_check( 'pipeline_state skips get_transient without an external object cache (read-only snapshot)', array_key_exists( $breaker_key_ps, $GLOBALS['TRANSIENT_STORE'] ) && empty( array_filter( $run_ps_nocache['data']['parts']['pipeline_state']['items'] ?? [], static function ( $i ) { return ( $i['kind'] ?? '' ) === 'circuit_breaker'; } ) ) );
$GLOBALS['DX_OPTION_ROWS'] = $rows_saved_nocache;
$GLOBALS['TRANSIENT_STORE'] = $transients_saved_nocache;
// External object cache: breaker is read through get_transient() for known run topic keys.
$rows_saved_obj = $GLOBALS['DX_OPTION_ROWS'];
$transients_saved_obj = $GLOBALS['TRANSIENT_STORE'] ?? [];
$GLOBALS['DX_OPTION_ROWS'] = [];
$GLOBALS['TRANSIENT_STORE'][ $breaker_key_ps ] = [ 'value' => '1', 'expires_at' => time() + 1000 ];
$GLOBALS['USING_EXT_OBJECT_CACHE'] = true;
$run_ps_obj = dx_run( $raw_ps );
$ps_obj_items = $run_ps_obj['data']['parts']['pipeline_state']['items'] ?? [];
$ps_obj_breakers = array_values( array_filter( $ps_obj_items, static function ( $i ) { return ( $i['kind'] ?? '' ) === 'circuit_breaker'; } ) );
dx_check( 'pipeline_state reads breakers through get_transient under an external object cache', 1 === count( $ps_obj_breakers ) && ( $ps_obj_breakers[0]['key'] ?? '' ) === $breaker_key_ps && ( $ps_obj_breakers[0]['source'] ?? '' ) === 'object_cache' && ( $ps_obj_breakers[0]['date'] ?? '' ) === $today_ps && ( $ps_obj_breakers[0]['topic_key'] ?? '' ) === 'topic-a' && ! empty( array_filter( (array) ( $run_ps_obj['data']['parts']['pipeline_state']['notes'] ?? [] ), static function ( $n ) { return false !== stripos( (string) $n, 'object cache' ); } ) ) );
$GLOBALS['USING_EXT_OBJECT_CACHE'] = false;
$GLOBALS['DX_OPTION_ROWS'] = $rows_saved_obj;
$GLOBALS['TRANSIENT_STORE'] = $transients_saved_obj;
$ps_cron = array_values( array_filter( $ps_items, static function ( $i ) { return ( $i['kind'] ?? '' ) === 'next_cron'; } ) );
$ps_cron_hooks = array_column( $ps_cron, 'next_run_utc', 'hook' );
dx_check( 'pipeline_state lists next PressHub cron times and skips other hooks', count( $ps_cron ) === 5 && isset( $ps_cron_hooks['presshub_ai_research_articles_tick'], $ps_cron_hooks['presshub_ai_research_articles_step'], $ps_cron_hooks['presshub_ai_approval_mailbox_poll'], $ps_cron_hooks['presshub_ai_dossier_refresh'], $ps_cron_hooks['presshub_daily_news_generate'] ) && ( $ps_cron_hooks['presshub_ai_research_articles_tick'] ?? '' ) === gmdate( 'Y-m-d\TH:i:s\Z', 2000000000 ) && ( $ps_cron_hooks['presshub_ai_dossier_refresh'] ?? '' ) === gmdate( 'Y-m-d\TH:i:s\Z', 1900000000 ) && false === strpos( (string) $run_ps['out'], 'CRONSECRET' ) && false === strpos( (string) $run_ps['out'], 'other_plugin_hook' ) );
$GLOBALS['OPTIONS_STORE'] = $options_saved_ps;
$GLOBALS['DX_CRON'] = $cron_saved_ps;
$GLOBALS['DX_OPTION_ROWS'] = [];

// Repeat collapse: identical audit rows become one row with count and first/last times.
$audit_saved = $wpdb->tables['wp_presshub_ai_audit_logs'];
$dup_details = json_encode( [ 'reason' => 'max_turns', 'turns' => 8 ] );
$wpdb->tables['wp_presshub_ai_audit_logs'] = [
    [ 'id' => 10, 'created_at' => '2026-12-22 18:10:00', 'user_id' => 0, 'user_login' => '', 'event_type' => 'research_orchestrator_escalated', 'entity_type' => 'post', 'entity_id' => '4063', 'details' => $dup_details, 'ip_address' => '' ],
    [ 'id' => 11, 'created_at' => '2026-12-22 18:20:00', 'user_id' => 0, 'user_login' => '', 'event_type' => 'research_orchestrator_escalated', 'entity_type' => 'post', 'entity_id' => '4063', 'details' => $dup_details, 'ip_address' => '' ],
    [ 'id' => 12, 'created_at' => '2026-12-22 18:30:00', 'user_id' => 0, 'user_login' => '', 'event_type' => 'research_orchestrator_escalated', 'entity_type' => 'post', 'entity_id' => '4063', 'details' => $dup_details, 'ip_address' => '' ],
    [ 'id' => 13, 'created_at' => '2026-12-22 18:35:00', 'user_id' => 0, 'user_login' => '', 'event_type' => 'settings_saved', 'entity_type' => 'post', 'entity_id' => '4063', 'details' => '{}', 'ip_address' => '' ],
];
$raw_col = $GLOBALS['DX_COMMON'];
$raw_col['parts'] = [ 'audit_log' => '1' ];
$run_col = dx_run( $raw_col );
$col_rows = $run_col['data']['parts']['audit_log']['rows'] ?? [];
$col_group = array_values( array_filter( $col_rows, static function ( $r ) { return ( $r['event_type'] ?? '' ) === 'research_orchestrator_escalated'; } ) );
$col_single = array_values( array_filter( $col_rows, static function ( $r ) { return ( $r['event_type'] ?? '' ) === 'settings_saved'; } ) );
dx_check( 'Identical audit rows collapse into one row with count and first/last UTC times', 2 === count( $col_rows ) && 1 === count( $col_group ) && ( $col_group[0]['repeat_count'] ?? 0 ) === 3 && ( $col_group[0]['first_timestamp_utc'] ?? '' ) === '2026-12-22T16:10:00Z' && ( $col_group[0]['last_timestamp_utc'] ?? '' ) === '2026-12-22T16:30:00Z' && 1 === count( $col_single ) && ! isset( $col_single[0]['repeat_count'] ) && ! empty( array_filter( (array) ( $run_col['data']['parts']['audit_log']['notes'] ?? [] ), static function ( $n ) { return false !== stripos( (string) $n, 'collapsed' ); } ) ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_log_export_collapse_repeats'] = 0;
$run_col_off = dx_run( $raw_col );
$GLOBALS['OPTIONS_STORE']['presshub_ai_log_export_collapse_repeats'] = 1;
dx_check( 'Turning collapse off exports every repeated audit row', 4 === count( $run_col_off['data']['parts']['audit_log']['rows'] ?? [] ) && ! isset( $run_col_off['data']['parts']['audit_log']['rows'][0]['repeat_count'] ) );
$wpdb->tables['wp_presshub_ai_audit_logs'] = $audit_saved;

// Repeat collapse for app_log and wp_debug_log (timestamp prefix excluded from identity).
$app_saved_col = file_get_contents( $GLOBALS['DX_APP_FILE'] );
$rot_saved_col = file_get_contents( $GLOBALS['DX_ROT_FILE'] );
file_put_contents( $GLOBALS['DX_APP_FILE'], "[2026-12-22 16:10:00 UTC] [INFO] [tr_455] Memory recall cache {\"post_id\":3303}\n[2026-12-22 16:20:00 UTC] [INFO] [tr_455] Memory recall cache {\"post_id\":3303}\n[2026-12-22 16:30:00 UTC] [INFO] [tr_455] Context limit cut {\"post_id\":3303}\n" );
file_put_contents( $GLOBALS['DX_ROT_FILE'], '' );
$raw_app_col = $GLOBALS['DX_COMMON'];
$raw_app_col['parts'] = [ 'app_log' => '1' ];
$run_app_col = dx_run( $raw_app_col );
$app_col_entries = $run_app_col['data']['parts']['app_log']['entries'] ?? [];
$app_col_group = array_values( array_filter( $app_col_entries, static function ( $e ) { return false !== strpos( (string) ( $e['line'] ?? '' ), 'Memory recall cache' ); } ) );
dx_check( 'Identical app_log lines collapse with count and first/last times', 2 === count( $app_col_entries ) && 1 === count( $app_col_group ) && ( $app_col_group[0]['repeat_count'] ?? 0 ) === 2 && ( $app_col_group[0]['first_timestamp_utc'] ?? '' ) === '2026-12-22T16:10:00Z' && ( $app_col_group[0]['last_timestamp_utc'] ?? '' ) === '2026-12-22T16:20:00Z' && ( $app_col_group[0]['continuation_lines'] ?? null ) === [] );
file_put_contents( $GLOBALS['DX_APP_FILE'], $app_saved_col );
file_put_contents( $GLOBALS['DX_ROT_FILE'], $rot_saved_col );
$dbg_saved_col = $upload . '/debug-collapse.log';
file_put_contents( $dbg_saved_col, "[22-Dec-2026 16:10:00 UTC] PHP Warning: repeated notice\n[22-Dec-2026 16:20:00 UTC] PHP Warning: repeated notice\n[22-Dec-2026 16:30:00 UTC] PHP Warning: other notice\n" );
PressHub_AI_Diagnostics_Export::set_debug_log_path_override( $dbg_saved_col );
$raw_dbg_col = $GLOBALS['DX_COMMON'];
$raw_dbg_col['parts'] = [ 'wp_debug_log' => '1' ];
$run_dbg_col = dx_run( $raw_dbg_col );
PressHub_AI_Diagnostics_Export::set_debug_log_path_override( null );
$dbg_col_rows = $run_dbg_col['data']['parts']['wp_debug_log']['lines'] ?? [];
$dbg_col_group = array_values( array_filter( $dbg_col_rows, static function ( $l ) { return false !== strpos( (string) ( $l['line'] ?? '' ), 'repeated notice' ); } ) );
dx_check( 'Identical debug.log lines collapse with count and first/last times', 2 === count( $dbg_col_rows ) && 1 === count( $dbg_col_group ) && ( $dbg_col_group[0]['repeat_count'] ?? 0 ) === 2 && ( $dbg_col_group[0]['first_timestamp_utc'] ?? '' ) === '2026-12-22T16:10:00Z' && ( $dbg_col_group[0]['last_timestamp_utc'] ?? '' ) === '2026-12-22T16:20:00Z' );
@unlink( $dbg_saved_col );

// Collapse on: the size cap stops reading audit batches instead of buffering the whole window.
$audit_saved_many = $wpdb->tables['wp_presshub_ai_audit_logs'];
$many_rows = [];
for ( $mi = 1; $mi <= 250; $mi++ ) {
    $many_rows[] = [
        'id' => $mi,
        'created_at' => sprintf( '2026-12-22 18:%02d:%02d', intdiv( $mi, 60 ), $mi % 60 ),
        'user_id' => 0, 'user_login' => '', 'event_type' => 'many_event', 'entity_type' => 'post', 'entity_id' => '4063',
        'details' => json_encode( [ 'seq' => $mi, 'pad' => str_repeat( 'x', 180 ) ] ), 'ip_address' => '',
    ];
}
$wpdb->tables['wp_presshub_ai_audit_logs'] = $many_rows;
$wpdb->queries = [];
$raw_many = $GLOBALS['DX_COMMON'];
$raw_many['parts'] = [ 'audit_log' => '1' ];
$run_many = dx_run( $raw_many, 3000 );
$many_data = $run_many['data'] ?? [];
$many_rows_out = $many_data['parts']['audit_log']['rows'] ?? [];
$many_audit_queries = array_values( array_filter( $wpdb->queries, static function ( $q ) { return is_string( $q ) && false !== strpos( $q, 'wp_presshub_ai_audit_logs' ) && false !== strpos( $q, 'LIMIT 200' ); } ) );
$many_offset200 = array_values( array_filter( $many_audit_queries, static function ( $q ) { return false !== strpos( $q, 'OFFSET 200' ); } ) );
$many_cuts = array_values( array_filter( (array) ( $many_data['cuts'] ?? [] ), static function ( $c ) { return ( $c['part'] ?? '' ) === 'audit_log' && ( $c['reason'] ?? '' ) === 'max_size'; } ) );
dx_check( 'Collapse stops reading at the size cap and records a max_size cut', is_array( $many_data ) && ( $many_data['status'] ?? '' ) === 'partial' && 1 === count( $many_cuts ) && (int) ( $many_cuts[0]['total_count'] ?? 0 ) === 250 && count( $many_rows_out ) > 0 && count( $many_rows_out ) < 250 && empty( $many_offset200 ) && count( $many_audit_queries ) >= 1 );
$many_part_marker = '"audit_log":{"rows":[';
$many_marker_pos  = strpos( (string) ( $run_many['out'] ?? '' ), $many_part_marker );
$many_meta_pos    = false !== $many_marker_pos ? strpos( (string) ( $run_many['out'] ?? '' ), '],"status":"partial"', $many_marker_pos + strlen( $many_part_marker ) ) : false;
dx_check( 'bytes_at_cut records the bytes actually written before the cut', false !== $many_meta_pos && (int) ( $many_cuts[0]['bytes_at_cut'] ?? -1 ) === $many_meta_pos );
$wpdb->tables['wp_presshub_ai_audit_logs'] = $audit_saved_many;

// Repeat growth over the soft limit must stop reading early (uses real collapsed output for the estimate).
$audit_saved_grow = $wpdb->tables['wp_presshub_ai_audit_logs'];
$grow_rows = [];
for ( $gi = 1; $gi <= 250; $gi++ ) {
    $grow_rows[] = [
        'id' => $gi, 'created_at' => sprintf( '2026-12-22 18:%02d:%02d', intdiv( $gi, 60 ), $gi % 60 ),
        'user_id' => 0, 'user_login' => '', 'event_type' => 'grow_event', 'entity_type' => 'post', 'entity_id' => '4063',
        'details' => '{"same":true}', 'ip_address' => '',
    ];
}
$wpdb->tables['wp_presshub_ai_audit_logs'] = $grow_rows;
$raw_grow = $GLOBALS['DX_COMMON'];
$raw_grow['parts'] = [ 'audit_log' => '1' ];
$run_grow_full = dx_run( $raw_grow, 200000 );
$grow_full_row = $run_grow_full['data']['parts']['audit_log']['rows'][0] ?? [];
$ro_rm = new ReflectionMethod( 'PressHub_AI_Diagnostics_Export', 'collapse_repeat_overhead' );
$ro_rm->setAccessible( true );
$grow_row_base = $grow_full_row;
unset( $grow_row_base['repeat_count'], $grow_row_base['first_timestamp_utc'], $grow_row_base['last_timestamp_utc'] );
$grow_encoded_base = (string) wp_json_encode( $grow_row_base, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
$grow_encoded_full = (string) wp_json_encode( $grow_full_row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
$grow_overhead = (int) $ro_rm->invoke( null, (int) ( $grow_full_row['repeat_count'] ?? 0 ), (string) ( $grow_full_row['first_timestamp_utc'] ?? '' ), (string) ( $grow_full_row['last_timestamp_utc'] ?? '' ) );
$grow_marker = '"audit_log":{"rows":[';
$grow_prefix_len = strpos( (string) ( $run_grow_full['out'] ?? '' ), $grow_marker ) + strlen( $grow_marker );
$grow_base_bytes = $grow_prefix_len + strlen( $grow_encoded_base );
$grow_first_ts = (string) ( $grow_full_row['first_timestamp_utc'] ?? '' );
$grow_overhead_two = (int) $ro_rm->invoke( null, 2, $grow_first_ts, $grow_first_ts );
$grow_overhead_nine = (int) $ro_rm->invoke( null, 9, $grow_first_ts, '2026-12-22T16:00:09Z' );
$grow_overhead_ten = (int) $ro_rm->invoke( null, 10, $grow_first_ts, '2026-12-22T16:00:10Z' );
$grow_encoded_base_len = strlen( $grow_encoded_base );
$find_grow_limit = static function ( int $overhead ) use ( $grow_prefix_len, $grow_encoded_base_len ): ?int {
    for ( $gl = 1024; $gl <= 50000; $gl++ ) {
        $gl_tail = min( 8192, max( 1024, (int) ( $gl / 3 ) ) );
        $gl_soft = max( 1, $gl - $gl_tail );
        $gl_base = ( $grow_prefix_len - ( 6 - strlen( (string) $gl ) ) ) + $grow_encoded_base_len;
        if ( $gl_soft === $gl_base + $overhead ) {
            return $gl;
        }
    }
    return null;
};
$run_grow_case = static function ( int $overhead ) use ( $raw_grow, $find_grow_limit ): array {
    global $wpdb;
    $limit = $find_grow_limit( $overhead );
    $wpdb->queries = [];
    $run = null !== $limit ? dx_run( $raw_grow, $limit ) : [ 'data' => [], 'out' => '' ];
    $queries = array_values( array_filter( $wpdb->queries, static function ( $q ) { return is_string( $q ) && false !== strpos( $q, 'wp_presshub_ai_audit_logs' ) && false !== strpos( $q, 'LIMIT 200' ); } ) );
    $offset200 = array_values( array_filter( $queries, static function ( $q ) { return false !== strpos( $q, 'OFFSET 200' ); } ) );
    $cuts = array_values( array_filter( (array) ( $run['data']['cuts'] ?? [] ), static function ( $c ) { return ( $c['part'] ?? '' ) === 'audit_log' && ( $c['reason'] ?? '' ) === 'max_size'; } ) );
    return [ 'limit' => $limit, 'run' => $run, 'queries' => $queries, 'offset200' => $offset200, 'cuts' => $cuts ];
};
$grow_case_one = $run_grow_case( $grow_overhead_two - 1 );
$grow_one_rows = $grow_case_one['run']['data']['parts']['audit_log']['rows'] ?? [];
dx_check( 'Repeat fields estimate matches real collapsed row JSON size', (int) ( $grow_full_row['repeat_count'] ?? 0 ) === 250 && strlen( $grow_encoded_full ) - strlen( $grow_encoded_base ) === $grow_overhead && $grow_overhead_two > 0 );
dx_check( 'Repeat growth past the estimate limit backs off to count 1 and records a max_size cut', null !== $grow_case_one['limit'] && is_array( $grow_case_one['run']['data'] ?? null ) && ( $grow_case_one['run']['data']['status'] ?? '' ) === 'partial' && 1 === count( $grow_one_rows ) && ! isset( $grow_one_rows[0]['repeat_count'] ) && 1 === count( $grow_case_one['cuts'] ) && (int) ( $grow_case_one['cuts'][0]['exported_count'] ?? -1 ) === 1 && (int) ( $grow_case_one['cuts'][0]['total_count'] ?? 0 ) === 250 && empty( $grow_case_one['offset200'] ) && count( $grow_case_one['queries'] ) >= 1 );
$grow_case_nine = $run_grow_case( $grow_overhead_ten - 1 );
$grow_nine_rows = $grow_case_nine['run']['data']['parts']['audit_log']['rows'] ?? [];
dx_check( 'Repeat growth backs off to the last fitting count (9) with first/last times and a max_size cut', 1 === $grow_overhead_ten - $grow_overhead_nine && null !== $grow_case_nine['limit'] && is_array( $grow_case_nine['run']['data'] ?? null ) && ( $grow_case_nine['run']['data']['status'] ?? '' ) === 'partial' && 1 === count( $grow_nine_rows ) && 9 === (int) ( $grow_nine_rows[0]['repeat_count'] ?? 0 ) && $grow_first_ts === (string) ( $grow_nine_rows[0]['first_timestamp_utc'] ?? '' ) && '2026-12-22T16:00:09Z' === (string) ( $grow_nine_rows[0]['last_timestamp_utc'] ?? '' ) && 1 === count( $grow_case_nine['cuts'] ) && (int) ( $grow_case_nine['cuts'][0]['exported_count'] ?? -1 ) === 1 && (int) ( $grow_case_nine['cuts'][0]['total_count'] ?? 0 ) === 250 && empty( $grow_case_nine['offset200'] ) && count( $grow_case_nine['queries'] ) >= 1 );
$wpdb->tables['wp_presshub_ai_audit_logs'] = $audit_saved_grow;

// Max size cut produces valid JSON with status partial and cuts.
$run6 = dx_run( $GLOBALS['DX_COMMON'], 3000 );
dx_check( 'Max size cut yields valid partial JSON with cuts', is_array( $run6['data'] ?? null ) && ( $run6['data']['status'] ?? '' ) === 'partial' && ! empty( $run6['data']['cuts'] ?? [] ) && ! empty( array_filter( $run6['data']['cuts'] ?? [], static function ( $c ) { return ( $c['reason'] ?? '' ) === 'max_size'; } ) ) );
// Max-size cut on a multiline entry: mid-file flush (break 2) and EOF flush (break).
$app_saved_cut = file_get_contents( $GLOBALS['DX_APP_FILE'] );
$rot_saved_cut = file_get_contents( $GLOBALS['DX_ROT_FILE'] );
$app_only = $GLOBALS['DX_COMMON'];
$app_only['parts'] = [ 'app_log' => '1' ];
file_put_contents( $GLOBALS['DX_APP_FILE'], "[2026-12-22 16:30:00 UTC] [ERROR] [tr_455] First multiline\ncontinuation A\n[2026-12-22 16:31:00 UTC] [INFO] [tr_455] Second entry\n" );
file_put_contents( $GLOBALS['DX_ROT_FILE'], '' );
$run_cut_mid = dx_run( $app_only, 1200 );
file_put_contents( $GLOBALS['DX_APP_FILE'], "[2026-12-22 16:30:00 UTC] [ERROR] [tr_455] Lone multiline\ncontinuation B\n" );
$run_cut_eof = dx_run( $app_only, 1200 );
file_put_contents( $GLOBALS['DX_APP_FILE'], $app_saved_cut );
file_put_contents( $GLOBALS['DX_ROT_FILE'], $rot_saved_cut );
dx_check( 'Max-size cut on multiline entry mid-file and at EOF yields valid partial JSON without leaking continuations', is_array( $run_cut_mid['data'] ?? null ) && ( $run_cut_mid['data']['status'] ?? '' ) === 'partial' && ( $run_cut_mid['data']['parts']['app_log']['count'] ?? -1 ) === 0 && is_array( $run_cut_eof['data'] ?? null ) && ( $run_cut_eof['data']['status'] ?? '' ) === 'partial' && ( $run_cut_eof['data']['parts']['app_log']['count'] ?? -1 ) === 0 && false === strpos( (string) $run_cut_mid['out'], 'continuation A' ) && false === strpos( (string) $run_cut_eof['out'], 'continuation B' ) );

// Post password excluded.
$GLOBALS['POSTS_STORE'][3303]['post_password'] = 'POSTPASSLEAK';
$GLOBALS['POSTS_STORE'][3303]['post_content'] = 'PROTECTED CONTENT LEAK';
$run_pw = dx_run( array_merge( $GLOBALS['DX_COMMON'], [ 'post_id' => '3303' ] ) );
dx_check( 'Password-protected post omits content and password', false === strpos( $run_pw['out'], 'POSTPASSLEAK' ) && false === strpos( $run_pw['out'], 'PROTECTED CONTENT LEAK' ) && ( $run_pw['data']['parts']['post_details']['posts'][0]['final_article']['omitted'] ?? '' ) === 'post_password' );
$GLOBALS['POSTS_STORE'][3303]['post_password'] = '';
$GLOBALS['POSTS_STORE'][3303]['post_content'] = '<p>Τελικό κείμενο άρθρου.</p>';

// Symlink in log dir rejected.
$outside = $upload . '/outside.log';
file_put_contents( $outside, "[2026-12-22 16:30:00 UTC] [INFO] [tr_455] OUTSIDE SYMLINK LEAK\n" );
$link = $GLOBALS['DX_APP_FILE'] . '.20990101_000000.old';
@symlink( $outside, $link );
$pre = PressHub_AI_Diagnostics_Export::preflight( PressHub_AI_Diagnostics_Export::parse_request( $GLOBALS['DX_COMMON'] ) );
dx_check( 'Symlinked rotated log rejected with recorded problem', count( array_filter( $pre['problems'], static function ( $p ) { return ( $p['code'] ?? '' ) === 'unsafe_log_path'; } ) ) === 1 && false === strpos( dx_run( $GLOBALS['DX_COMMON'] )['out'], 'OUTSIDE SYMLINK LEAK' ) );
@unlink( $link );

// Over-span refused and audited as logs_export_refused by handler.
$_POST = array_merge( $GLOBALS['DX_COMMON'], [ 'from_local' => '2026-11-01T00:00', 'to_local' => '2026-12-22T19:00', 'action' => 'presshub_ai_export_diagnostics', '_wpnonce' => 'valid' ] );
$_REQUEST = $_POST;
$wpdb->tables['wp_presshub_ai_audit_logs'] = [];
try {
    PressHub_AI_Diagnostics_Export::handle_export();
    dx_check( 'Over-span handler refused', false );
} catch ( RuntimeException $e ) {
    dx_check( 'Over-span handler refused on screen', false !== strpos( $e->getMessage(), 'export limit' ) || false !== strpos( $e->getMessage(), 'wider' ) );
}
dx_check( 'Over-span refusal audited', count( array_filter( $wpdb->tables['wp_presshub_ai_audit_logs'], static function ( $r ) { return ( $r['event_type'] ?? '' ) === 'logs_export_refused'; } ) ) === 1 );

// Rendered card has all fields, debug off by default, limits link, and no inline styles.
ob_start();
PressHub_AI_Diagnostics_Export::render_card();
$card = (string) ob_get_clean();
dx_check( 'Card renders fields and part checkboxes', false !== strpos( $card, 'name="from_local"' ) && false !== strpos( $card, 'name="to_local"' ) && false !== strpos( $card, 'name="post_id"' ) && false !== strpos( $card, 'name="research_date"' ) && false !== strpos( $card, 'parts[app_log]' ) && false !== strpos( $card, 'parts[generation_records]' ) && false !== strpos( $card, 'parts[prompt_templates]' ) && false !== strpos( $card, 'parts[pipeline_state]' ) && false !== strpos( $card, 'parts[wp_debug_log]' ) );
dx_check( 'Card debug.log checkbox is off by default', (bool) preg_match( '#id="presshub-export-part-wp_debug_log"[^>]*value="1"\s*/>#', $card ) && false === strpos( $card, 'id="presshub-export-part-wp_debug_log" name="parts[wp_debug_log]" value="1" checked' ) );
dx_check( 'Card has limits/help link and no inline style', false !== strpos( $card, 'maximum 31 days' ) && false !== strpos( $card, 'logging-retention' ) && false === strpos( $card, 'style=' ) );
dx_check( 'Card mentions WP_DEBUG_LOG behavior', false !== strpos( $card, 'WP_DEBUG_LOG' ) );

// Handler nonce/capability checks.
$GLOBALS['NONCE_VALID'] = false;
$_POST = [ '_wpnonce' => 'bad' ];
try {
    PressHub_AI_Diagnostics_Export::handle_export();
    dx_check( 'Invalid nonce rejected', false );
} catch ( RuntimeException $e ) {
    dx_check( 'Invalid nonce rejected', false !== strpos( $e->getMessage(), 'check_admin_referer failed' ) );
}
$GLOBALS['NONCE_VALID'] = true;
$GLOBALS['CURRENT_USER_CAPS'] = [];
try {
    PressHub_AI_Diagnostics_Export::handle_export();
    dx_check( 'Missing capability rejected', false );
} catch ( RuntimeException $e ) {
    dx_check( 'Missing capability rejected', 0 === strpos( $e->getMessage(), 'wp_die:' ) );
}
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_post', 'edit_others_posts', 'publish_posts', 'upload_files', 'manage_options' ];

// Sanitizers clamp the export limits.
dx_check( 'Export limit sanitizers clamp/fallback', 1 === PressHub_AI_Settings_Storage::sanitize_log_export_max_span_days( 0 ) && 366 === PressHub_AI_Settings_Storage::sanitize_log_export_max_span_days( 9999 ) && 31 === PressHub_AI_Settings_Storage::sanitize_log_export_max_span_days( 'abc' ) && 1 === PressHub_AI_Settings_Storage::sanitize_log_export_max_size_mb( -5 ) && 200 === PressHub_AI_Settings_Storage::sanitize_log_export_max_size_mb( 500 ) && 25 === PressHub_AI_Settings_Storage::sanitize_log_export_max_size_mb( 'x' ) );
dx_check( 'Collapse repeats sanitizer accepts on/off only', method_exists( 'PressHub_AI_Settings_Storage', 'sanitize_log_export_collapse_repeats' ) && 1 === PressHub_AI_Settings_Storage::sanitize_log_export_collapse_repeats( '1' ) && 0 === PressHub_AI_Settings_Storage::sanitize_log_export_collapse_repeats( '0' ) && 1 === PressHub_AI_Settings_Storage::sanitize_log_export_collapse_repeats( true ) && 0 === PressHub_AI_Settings_Storage::sanitize_log_export_collapse_repeats( '' ) && 0 === PressHub_AI_Settings_Storage::sanitize_log_export_collapse_repeats( 'bogus' ) );


// Preflight warning and on-screen confirmation for disabled WP debug.log.
$raw = $GLOBALS['DX_COMMON'];
$raw['parts']['wp_debug_log'] = '1';
$req_dbg_off = PressHub_AI_Diagnostics_Export::parse_request( $raw );
$plan_dbg_off = PressHub_AI_Diagnostics_Export::preflight( $req_dbg_off );
dx_check( 'Disabled debug.log warns in preflight and needs confirmation', ! empty( $plan_dbg_off['needs_confirmation'] ) && count( array_filter( $plan_dbg_off['warnings'], static function ( $w ) { return ( $w['code'] ?? '' ) === 'debug_log_disabled'; } ) ) === 1 );
$run_dbg_off = dx_run( $raw );
dx_check( 'Disabled debug.log part is marked disabled_by_site', ( $run_dbg_off['data']['parts']['wp_debug_log']['status'] ?? '' ) === 'disabled_by_site' );
$_POST = array_merge( $raw, [ 'action' => 'presshub_ai_export_diagnostics', '_wpnonce' => 'valid' ] );
$_REQUEST = $_POST;
try {
    PressHub_AI_Diagnostics_Export::handle_export();
    dx_check( 'Handler shows confirmation page for debug.log warning', false );
} catch ( RuntimeException $e ) {
    dx_check( 'Handler shows confirmation page for debug.log warning', false !== strpos( $e->getMessage(), 'WP_DEBUG_LOG' ) && false !== strpos( $e->getMessage(), 'Download the available parts' ) );
}
$_POST = [];
$_REQUEST = [];

// Post ID requires edit_post.
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts' ];
$forbidden = PressHub_AI_Diagnostics_Export::parse_request( array_merge( $GLOBALS['DX_COMMON'], [ 'post_id' => '3303' ] ) );
dx_check( 'Post ID without edit_post capability is refused', is_wp_error( $forbidden ) && 'export_post_forbidden' === $forbidden->get_error_code() );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_post', 'edit_others_posts', 'publish_posts', 'upload_files', 'manage_options' ];

// Bounded DB reads: batch queries use LIMIT/OFFSET.
$wpdb->queries = [];
$bounded = dx_run( $GLOBALS['DX_COMMON'] );
$batch_queries = array_filter( $wpdb->queries, static function ( $q ) { return is_string( $q ) && false !== strpos( $q, 'LIMIT 200 OFFSET' ); } );
dx_check( 'DB export reads use bounded LIMIT/OFFSET batches', count( $batch_queries ) >= 1 );

// Timestamp helper edge cases (empty/invalid input -> empty string).
$iso_local_rm = new ReflectionMethod( 'PressHub_AI_Diagnostics_Export', 'iso_utc_from_local' );
$iso_local_rm->setAccessible( true );
$iso_utc_rm = new ReflectionMethod( 'PressHub_AI_Diagnostics_Export', 'iso_utc_from_utc' );
$iso_utc_rm->setAccessible( true );
$repeat_overhead_rm = method_exists( 'PressHub_AI_Diagnostics_Export', 'collapse_repeat_overhead' ) ? new ReflectionMethod( 'PressHub_AI_Diagnostics_Export', 'collapse_repeat_overhead' ) : null;
if ( $repeat_overhead_rm ) {
    $repeat_overhead_rm->setAccessible( true );
}
$ro_ts = '2026-12-22T16:10:00Z';
$ro_expected = strlen( ',"repeat_count":2,"first_timestamp_utc":"' . $ro_ts . '","last_timestamp_utc":"' . $ro_ts . '"' );
dx_check( 'Collapse buffer byte estimate includes repeat count/first/last fields', $repeat_overhead_rm && 0 === $repeat_overhead_rm->invoke( null, 1, $ro_ts, $ro_ts ) && $ro_expected === $repeat_overhead_rm->invoke( null, 2, $ro_ts, $ro_ts ) && $ro_expected + 1 === $repeat_overhead_rm->invoke( null, 10, $ro_ts, $ro_ts ) );
dx_check( 'Timestamp helpers return empty string for empty or invalid input', '' === $iso_local_rm->invoke( null, '' ) && '' === $iso_local_rm->invoke( null, '   ' ) && '' === $iso_local_rm->invoke( null, 'not-a-date' ) && '' === $iso_utc_rm->invoke( null, '' ) && '' === $iso_utc_rm->invoke( null, 'not-a-date' ) && '2026-12-22T16:30:00Z' === $iso_utc_rm->invoke( null, '2026-12-22 16:30:00' ) );

// Clean temp dir.
@unlink( $GLOBALS['DX_APP_FILE'] );
@unlink( $GLOBALS['DX_ROT_FILE'] );
@unlink( $upload . '/debug.log' );
@unlink( $upload . '/outside.log' );
@rmdir( $upload . '/presshub-ai' );
@rmdir( $upload );

echo "\nDiagnosticsExportTest: " . ( 0 === $dx_failures ? "OK ({$dx_checks} checks)" : "FAIL ({$dx_failures} of {$dx_checks} checks failed)" ) . "\n";
exit( 0 === $dx_failures ? 0 : 1 );
