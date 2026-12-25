<?php
/**
 * #513 Slice 1 — on-demand export pull endpoint and settings.
 *
 * Acceptance tests written before implementation. Guarded so the parent
 * commit fails on assertions rather than fatals.
 */

// Shared test stubs the REST controller needs (guarded; other suites define
// their own copies).
if ( ! function_exists( 'register_rest_route' ) ) {
    function register_rest_route( $namespace, $route, $args = [] ) {
        $GLOBALS['WP_REST_ROUTES'][ $namespace ][ $route ] = $args;
        return true;
    }
}
if ( ! class_exists( 'WP_REST_Request' ) ) {
    class WP_REST_Request {
        private string $method;
        private string $route;
        private array $headers = [];
        private array $params = [];
        private string $body = '';
        public function __construct( string $method = 'GET', string $route = '' ) {
            $this->method = strtoupper( $method );
            $this->route  = $route;
        }
        public function set_header( string $key, string $value ): void { $this->headers[ strtolower( $key ) ] = $value; }
        public function get_header( string $key ): ?string { return $this->headers[ strtolower( $key ) ] ?? null; }
        public function set_body( string $body ): void { $this->body = $body; }
        public function get_body(): string { return $this->body; }
        public function set_param( string $key, $value ): void { $this->params[ $key ] = $value; }
        public function get_param( string $key ) { return $this->params[ $key ] ?? null; }
        public function get_params(): array { return $this->params; }
        public function get_json_params(): array { $decoded = json_decode( $this->body, true ); return is_array( $decoded ) ? $decoded : []; }
        public function get_method(): string { return $this->method; }
    }
}
if ( ! function_exists( 'is_ssl' ) ) {
    function is_ssl() { return ! empty( $GLOBALS['IS_SSL'] ); }
}
if ( ! function_exists( 'wp_get_environment_type' ) ) {
    function wp_get_environment_type() { return (string) ( $GLOBALS['WP_ENVIRONMENT_TYPE'] ?? 'production' ); }
}
if ( ! function_exists( 'get_post_types' ) ) {
    function get_post_types( $args = [], $output = 'names' ) {
        $registered = $GLOBALS['POST_TYPES_REGISTERED'] ?? [
            'post'       => [ 'public' => true ],
            'page'       => [ 'public' => true ],
            'attachment' => [ 'public' => true ],
            'revision'   => [ 'public' => false ],
            'internal'   => [ 'public' => false ],
        ];
        $names = [];
        foreach ( $registered as $name => $info ) {
            $public = is_array( $info ) ? ! empty( $info['public'] ) : (bool) $info;
            if ( ! empty( $args['public'] ) && ! $public ) {
                continue;
            }
            $names[] = (string) $name;
        }
        return $names;
    }
}
if ( ! function_exists( '_get_cron_array' ) ) {
    function _get_cron_array() { return $GLOBALS['EP_CRON'] ?? []; }
}

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_post', 'edit_others_posts', 'publish_posts', 'upload_files', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 0;
( new PressHub_AI_Settings() )->register_settings();
PressHub_Settings_Registry::reset();
PressHub_Settings_Registry::ensure_registered();

$ep_failures = 0;
$ep_checks   = 0;
function ep_check( string $label, bool $ok ): void {
    global $ep_failures, $ep_checks;
    $ep_checks++;
    if ( ! $ok ) {
        $ep_failures++;
        echo "  FAIL: {$label}\n";
    }
}

function ep_req( string $route, array $body = [], array $headers = [], ?string $raw_body = null ): WP_REST_Request {
    $req = new WP_REST_Request( 'POST', $route );
    $req->set_body( null !== $raw_body ? $raw_body : (string) json_encode( $body ) );
    foreach ( $headers as $k => $v ) {
        $req->set_header( $k, $v );
    }
    return $req;
}

function ep_controller_ready(): bool {
    return class_exists( 'PressHub_AI_Export_Pull_Controller' )
        && method_exists( 'PressHub_AI_Export_Pull_Controller', 'handle_export' )
        && method_exists( 'PressHub_AI_Export_Pull_Controller', 'handle_preflight' );
}

function ep_post( string $route, $req, callable $emit = null ) {
    if ( ! ep_controller_ready() ) {
        return new WP_Error( 'controller_missing', 'PressHub_AI_Export_Pull_Controller is not available.' );
    }
    if ( null !== $emit && method_exists( 'PressHub_AI_Export_Pull_Controller', 'set_emit_override' ) ) {
        PressHub_AI_Export_Pull_Controller::set_emit_override( $emit );
    }
    try {
        return '/worker/export/preflight' === $route
            ? PressHub_AI_Export_Pull_Controller::handle_preflight( $req )
            : PressHub_AI_Export_Pull_Controller::handle_export( $req );
    } catch ( Throwable $t ) {
        return $t;
    } finally {
        if ( method_exists( 'PressHub_AI_Export_Pull_Controller', 'set_emit_override' ) ) {
            PressHub_AI_Export_Pull_Controller::set_emit_override( null );
        }
    }
}

function ep_err( $result, string $code, ?int $status = null ): bool {
    if ( ! is_wp_error( $result ) || $result->get_error_code() !== $code ) {
        return false;
    }
    if ( null !== $status ) {
        $data = $result->get_error_data();
        return is_array( $data ) && (int) ( $data['status'] ?? 0 ) === $status;
    }
    return true;
}

function ep_headers(): array {
    return (array) ( $GLOBALS['EP_HEADERS'] ?? [] );
}

function ep_header( string $prefix ): string {
    foreach ( ep_headers() as $line ) {
        if ( 0 === stripos( $line, $prefix ) ) {
            return trim( substr( $line, strlen( $prefix ) ) );
        }
    }
    return '';
}

function ep_reset(): void {
    global $wpdb;
    PressHub_AI_Diagnostics_Export::reset_test_seams();
    $GLOBALS['OPTIONS_STORE'] = [
        'timezone_string' => 'Europe/Nicosia',
        'presshub_ai_log_export_max_span_days' => 31,
        'presshub_ai_log_export_max_size_mb' => 25,
        'presshub_ai_export_pull_rate_limit_per_hour' => 20,
        'presshub_social_worker_secret' => 'ep-worker-fake-secret-123456',
    ];
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['GET_POSTS_RESULT'] = [];
    $GLOBALS['EP_CRON'] = [];
    $GLOBALS['EP_TABLES'] = [];
    $GLOBALS['EP_HEADERS'] = [];
    $GLOBALS['TRANSIENT_STORE'] = [];
    $GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_post', 'edit_others_posts', 'publish_posts', 'upload_files', 'manage_options' ];
    $GLOBALS['CURRENT_USER_ID'] = 0;
    $GLOBALS['NONCE_VALID'] = true;
    $GLOBALS['JSON_RESPONSES'] = [];
    $GLOBALS['IS_SSL'] = true;
    $GLOBALS['WP_ENVIRONMENT_TYPE'] = 'production';
    $_POST = [];
    $_REQUEST = [];
    $_GET = [];
    $wpdb->tables = [];
    $wpdb->auto_increments = [];
    $wpdb->queries = [];
    PressHub_AI_Diagnostics_Export::set_max_bytes_override( null );
    PressHub_AI_Diagnostics_Export::set_debug_log_path_override( null );
    PressHub_AI_Diagnostics_Export::set_table_exists_override( static function ( $table ) {
        return in_array( $table, $GLOBALS['EP_TABLES'] ?? [], true );
    } );
    if ( class_exists( 'PressHub_AI_Export_Pull_Controller' ) ) {
        if ( method_exists( 'PressHub_AI_Export_Pull_Controller', 'set_header_sink' ) ) {
            PressHub_AI_Export_Pull_Controller::set_header_sink( static function ( $line ) {
                $GLOBALS['EP_HEADERS'][] = (string) $line;
            } );
        }
        if ( method_exists( 'PressHub_AI_Export_Pull_Controller', 'set_emit_override' ) ) {
            PressHub_AI_Export_Pull_Controller::set_emit_override( null );
        }
    }
}

function ep_set_token( string $token ): void {
    $GLOBALS['OPTIONS_STORE']['presshub_social_export_pull_token'] = hash( 'sha256', $token );
}

function ep_audit_rows( string $event = '' ): array {
    global $wpdb;
    $rows = [];
    foreach ( (array) ( $wpdb->tables ?? [] ) as $name => $table_rows ) {
        if ( false === strpos( (string) $name, 'audit' ) ) {
            continue;
        }
        foreach ( (array) $table_rows as $row ) {
            if ( '' === $event || ( $row['event_type'] ?? '' ) === $event ) {
                $rows[] = $row;
            }
        }
    }
    return $rows;
}

function ep_table_names(): array {
    return [
        'wp_presshub_ai_token_logs',
        'wp_presshub_ai_audit_logs',
        'wp_presshub_ai_generation_records',
        'wp_presshub_ai_qa_reviews',
        'wp_presshub_ai_prompt_versions',
        'wp_presshub_ai_prompt_version_uses',
        'wp_presshub_journalist_team_history',
        'wp_presshub_social_queue',
    ];
}

function ep_seed_full(): string {
    ep_reset();
    global $wpdb;
    $tables = ep_table_names();
    $GLOBALS['EP_TABLES'] = $tables;
    foreach ( $tables as $t ) {
        $wpdb->tables[ $t ] = [];
    }
    $upload = sys_get_temp_dir() . '/presshub-ep-' . uniqid();
    mkdir( $upload . '/presshub-ai', 0777, true );
    $GLOBALS['UPLOAD_DIR'] = $upload;
    PressHub_AI_Log_Paths::set_base_dir_override( null );
    $app = PressHub_AI_Log_Paths::get_file( 'app' );
    file_put_contents( $app, "[2026-12-22 16:30:00 UTC] [INFO] [tr_ep] Note sk-EPAPPLEAK {\"post_id\":3303}\n" );
    $GLOBALS['EP_APP_FILE'] = $app;

    $GLOBALS['POSTS_STORE'][3303] = [
        'ID' => 3303, 'post_type' => 'post', 'post_status' => 'publish',
        'post_title' => 'EP article', 'post_name' => 'ep-article',
        'post_content' => '<p>Body sk-EPPOSTLEAK</p>', 'post_excerpt' => 'Excerpt',
        'post_date' => '2026-12-22 18:40:00', 'post_date_gmt' => '2026-12-22 16:40:00',
        'post_modified' => '2026-12-22 18:50:00', 'post_modified_gmt' => '2026-12-22 16:50:00',
        'post_author' => 1, 'post_password' => '',
    ];
    update_post_meta( 3303, '_presshub_research_article_date', '2026-12-22' );
    update_post_meta( 3303, '_presshub_generation_record_ids', [ 101 ] );
    update_post_meta( 3303, '_ep_extra', 'Extra sk-EPMETALEAK' );
    update_post_meta( 3303, '_secret_not_presshub', 'SHOULDNOTEXPORTEP' );
    $GLOBALS['GET_POSTS_RESULT'] = [ 3303 ];

    $wpdb->tables['wp_presshub_ai_generation_records'] = [
        [
            'id' => 101, 'created_at' => '2026-12-22 18:30:00', 'trace_id' => 'tr_ep',
            'kind' => 'research_article', 'briefing_date' => '2026-12-22', 'edition' => 'morning',
            'post_id' => 3303, 'status' => 'success', 'error_message' => '',
            'config_json' => json_encode( [ 'action' => 'research_article', 'password' => 'EPCONFIGPASS' ] ),
            'inputs_json' => json_encode( [ 'date' => '2026-12-22' ] ), 'memory_json' => '{}',
            'tts_json' => null, 'tts_calls_json' => '[]',
            'system_prompt' => 'SYSTEM sk-EPGENLEAK', 'user_prompt' => 'USER Bearer EPBearerLeak12345',
            'response_text' => 'RESPONSE sk-EPGENLEAK2', 'usage_json' => '{}', 'duration_ms' => 50,
        ],
    ];
    $wpdb->tables['wp_presshub_ai_token_logs'] = [
        [
            'id' => 1, 'created_at' => '2026-12-22 18:31:00', 'action_trigger' => 'research_article',
            'provider' => 'deepseek', 'model' => 'deepseek-flash', 'prompt_tokens' => 10, 'completion_tokens' => 5,
            'total_tokens' => 15, 'metric_units' => 0, 'duration_ms' => 100, 'status' => 'success', 'user_id' => 1,
            'error_message' => '', 'metadata' => json_encode( [ 'trace_id' => 'tr_ep', 'post_id' => 3303, 'api_key' => 'sk-EPTOKENLEAK' ] ),
        ],
    ];
    $wpdb->tables['wp_presshub_ai_audit_logs'] = [
        [
            'id' => 1, 'created_at' => '2026-12-22 18:32:00', 'user_id' => 1, 'user_login' => 'admin',
            'event_type' => 'settings_saved', 'entity_type' => 'post', 'entity_id' => '3303',
            'details' => json_encode( [ 'post_id' => 3303, 'api_key' => 'sk-EPAUDITLEAK' ] ), 'ip_address' => '127.0.0.1',
        ],
    ];
    $wpdb->tables['wp_presshub_ai_qa_reviews'] = [
        [
            'id' => 1, 'created_at' => '2026-12-22 18:33:00', 'post_id' => 3303, 'trigger_type' => 'manual',
            'context' => 'post', 'verdict' => 'pass', 'content_hash' => 'hash1', 'user_id' => 1,
            'trace_id' => 'tr_ep', 'editorial_result' => 'pass', 'editorial_score' => 90, 'editorial_threshold' => 80,
            'legal_result' => 'pass', 'legal_risk' => 'Low', 'seo_result' => 'pass', 'seo_score' => 85,
            'seo_threshold' => 75, 'details_json' => json_encode( [ 'feedback' => 'great sk-EPQALEAK', 'password' => 'EPQAPASS' ] ),
            'override_user_id' => null, 'override_reason' => null, 'override_at' => null,
        ],
    ];
    $wpdb->tables['wp_presshub_social_queue'] = [
        [
            'id' => 1, 'post_id' => 3303, 'platform' => 'x', 'engine' => 'browser', 'status' => 'failed',
            'post_copy' => 'copy sk-EPSOCIALCOPY', 'media_url' => null, 'media_type' => null,
            'attempts' => 1, 'max_attempts' => 3, 'scheduled_at' => '2026-12-22 18:30:00', 'dispatched_at' => null,
            'external_post_id' => null, 'external_post_url' => null, 'last_error' => 'failed sk-EPSOCIALLEAK',
            'metadata' => json_encode( [ 'cookie' => 'EPCOOKIE' ] ),
            'created_at' => '2026-12-22 18:30:00', 'updated_at' => '2026-12-22 18:30:00',
        ],
    ];
    $wpdb->tables['wp_presshub_ai_prompt_versions'] = [];
    $wpdb->tables['wp_presshub_ai_prompt_version_uses'] = [];
    $wpdb->tables['wp_presshub_journalist_team_history'] = [];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_briefing_text_prompt'] = 'CURRENT PROMPT sk-EPPROMPTLEAK';
    $GLOBALS['EP_CRON'] = [
        2000000000 => [
            'presshub_ai_research_articles_tick' => [ [ 'schedule' => 'hourly', 'args' => [ 'password' => 'EPCRONSECRET' ], 'interval' => 3600 ] ],
        ],
    ];
    $dbg = $upload . '/debug.log';
    file_put_contents( $dbg, "[22-Dec-2026 16:35:00 UTC] PHP Warning: password=EPDEBUGBPASS sk-EPDEBUGLEAK\n" );
    PressHub_AI_Diagnostics_Export::set_debug_log_path_override( $dbg );
    $GLOBALS['EP_UPLOAD'] = $upload;
    $GLOBALS['EP_DEBUG_FILE'] = $dbg;
    return $upload;
}

function ep_cleanup( string $upload ): void {
    foreach ( [ $GLOBALS['EP_APP_FILE'] ?? '', $GLOBALS['EP_DEBUG_FILE'] ?? '', $upload . '/outside.log' ] as $f ) {
        if ( '' !== $f && is_file( $f ) ) {
            @unlink( $f );
        }
    }
    if ( is_dir( $upload . '/presshub-ai' ) ) {
        @rmdir( $upload . '/presshub-ai' );
    }
    if ( is_dir( $upload ) ) {
        @rmdir( $upload );
    }
}

$EP_TOKEN = 'ph_exp_' . str_repeat( 'ab', 32 );
$EP_BODY_COMMON = [
    'from' => '2026-12-22T16:00:00Z',
    'to' => '2026-12-22T17:00:00Z',
];

// =====================================================================
// 1. Settings registration, sanitizers, fields and docs.
// =====================================================================
$storage = class_exists( 'PressHub_AI_Settings_Storage' );
ep_check( 'Rate-limit getter exists', $storage && method_exists( 'PressHub_AI_Settings_Storage', 'get_export_pull_rate_limit_per_hour' ) );
ep_check( 'Rate-limit default is 20', $storage && method_exists( 'PressHub_AI_Settings_Storage', 'get_export_pull_rate_limit_per_hour' ) && 20 === PressHub_AI_Settings_Storage::get_export_pull_rate_limit_per_hour() );
ep_check(
    'Rate-limit sanitizer clamps 1-240 with default 20',
    $storage && method_exists( 'PressHub_AI_Settings_Storage', 'sanitize_export_pull_rate_limit_per_hour' )
        && 1 === PressHub_AI_Settings_Storage::sanitize_export_pull_rate_limit_per_hour( 0 )
        && 240 === PressHub_AI_Settings_Storage::sanitize_export_pull_rate_limit_per_hour( 999 )
        && 20 === PressHub_AI_Settings_Storage::sanitize_export_pull_rate_limit_per_hour( 'abc' )
        && 55 === PressHub_AI_Settings_Storage::sanitize_export_pull_rate_limit_per_hour( '55' )
);
$reg_rate = PressHub_Settings_Registry::get( 'presshub_ai_export_pull_rate_limit_per_hour' );
ep_check(
    'Rate-limit setting registered in Logging & retention with unit/default',
    is_array( $reg_rate ) && 'ai' === ( $reg_rate['page'] ?? '' ) && 'advanced' === ( $reg_rate['tab'] ?? '' )
        && 'presshub_ai_logging' === ( $reg_rate['section'] ?? '' ) && 'integer' === ( $reg_rate['type'] ?? '' )
        && 20 === ( $reg_rate['default'] ?? null ) && ! empty( $reg_rate['unit'] ) && ! empty( $reg_rate['rendered'] )
);
ep_check(
    'Rate-limit field renderer exists and prints the field',
    method_exists( 'PressHub_AI_Settings_Render', 'render_export_pull_rate_limit_field' )
);
if ( method_exists( 'PressHub_AI_Settings_Render', 'render_export_pull_rate_limit_field' ) ) {
    ob_start();
    ( new PressHub_AI_Settings_Render() )->render_export_pull_rate_limit_field();
    $html_rate = (string) ob_get_clean();
    ep_check( 'Rate-limit field has name and unit', false !== strpos( $html_rate, 'name="presshub_ai_export_pull_rate_limit_per_hour"' ) && false !== strpos( $html_rate, 'hour' ) );
}

$social_storage = class_exists( 'PressHub_Social_Settings_Storage' );
ep_check( 'Token hash getter exists', $social_storage && method_exists( 'PressHub_Social_Settings_Storage', 'get_export_pull_token_hash' ) );
ep_check( 'Token default is empty', $social_storage && method_exists( 'PressHub_Social_Settings_Storage', 'get_export_pull_token_hash' ) && '' === PressHub_Social_Settings_Storage::get_export_pull_token_hash() );
if ( $social_storage && method_exists( 'PressHub_Social_Settings_Storage', 'sanitize_export_pull_token' ) ) {
    $plain = 'pasted-custom-export-token-1234567890';
    $hashed = PressHub_Social_Settings_Storage::sanitize_export_pull_token( $plain );
    ep_check( 'Token sanitizer hashes new values', $hashed === hash( 'sha256', $plain ) );
    $GLOBALS['OPTIONS_STORE']['presshub_social_export_pull_token'] = $hashed;
    ep_check( 'Token sanitizer keeps on empty', PressHub_Social_Settings_Storage::sanitize_export_pull_token( '' ) === $hashed );
    ep_check( 'Token sanitizer keeps on masked', PressHub_Social_Settings_Storage::sanitize_export_pull_token( '••••••••' ) === $hashed );
    ep_check( 'Token sanitizer clears on __CLEAR__', '' === PressHub_Social_Settings_Storage::sanitize_export_pull_token( '__CLEAR__' ) );
    ep_check( 'Token sanitizer refuses short values by keeping stored', PressHub_Social_Settings_Storage::sanitize_export_pull_token( 'short' ) === $hashed );
} else {
    ep_check( 'Token sanitizer exists', false );
}
if ( $social_storage && method_exists( 'PressHub_Social_Settings_Storage', 'validate_export_pull_token' ) ) {
    $e1 = PressHub_Social_Settings_Storage::validate_export_pull_token( [ 'presshub_social_export_pull_token' => 'short' ] );
    $e2 = PressHub_Social_Settings_Storage::validate_export_pull_token( [ 'presshub_social_export_pull_token' => 'long-enough-export-token-1234567890' ] );
    $e3 = PressHub_Social_Settings_Storage::validate_export_pull_token( [ 'presshub_social_export_pull_token' => '' ] );
    ep_check( 'Token validation refuses short, accepts long and empty', ! empty( $e1['presshub_social_export_pull_token'] ) && [] === $e2 && [] === $e3 );
} else {
    ep_check( 'Token validation helper exists', false );
}
$reg_tok = PressHub_Settings_Registry::get( 'presshub_social_export_pull_token' );
ep_check(
    'Token setting registered as secret in Connections -> Automation worker',
    is_array( $reg_tok ) && 'social' === ( $reg_tok['page'] ?? '' ) && 'worker' === ( $reg_tok['tab'] ?? '' )
        && 'presshub_social_worker_sec' === ( $reg_tok['section'] ?? '' ) && ! empty( $reg_tok['secret'] )
        && ! empty( $reg_tok['rendered'] ) && 'active' === ( $reg_tok['status'] ?? '' ) && '' === ( $reg_tok['default'] ?? null )
);
if ( class_exists( 'PressHub_Social_Settings_Render' ) && method_exists( 'PressHub_Social_Settings_Render', 'render_export_pull_token_field' ) ) {
    ob_start();
    ( new PressHub_Social_Settings_Render() )->render_export_pull_token_field();
    $html_tok = (string) ob_get_clean();
    ep_check(
        'Token field renders secret field, Remove box and Generate token button',
        false !== strpos( $html_tok, 'name="presshub_social_export_pull_token"' )
            && false !== strpos( $html_tok, 'name="presshub_social_export_pull_token_remove"' )
            && false !== strpos( $html_tok, 'id="presshub-social-generate-export-token"' )
            && false === strpos( $html_tok, 'style=' )
    );
} else {
    ep_check( 'Token field renderer exists', false );
}
$help_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-help-admin.php' );
$readme_src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/README.md' );
$arch_src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/architecture.md' );
ep_check( 'Help page mentions export pull', false !== stripos( $help_src, 'export pull' ) );
ep_check( 'README mentions export pull', false !== stripos( $readme_src, 'export pull' ) );
ep_check( 'architecture mentions export pull', false !== stripos( $arch_src, 'export pull' ) );
$uninstall_src = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
ep_check( 'Uninstall lists both new options', false !== strpos( $uninstall_src, 'presshub_ai_export_pull_rate_limit_per_hour' ) && false !== strpos( $uninstall_src, 'presshub_social_export_pull_token' ) );

// =====================================================================
// 2. Token generation AJAX.
// =====================================================================
ep_reset();
if ( class_exists( 'PressHub_Social_Ajax_Handlers' ) && method_exists( 'PressHub_Social_Ajax_Handlers', 'handle_regenerate_export_pull_token' ) ) {
    $GLOBALS['NONCE_VALID'] = false;
    try { PressHub_Social_Ajax_Handlers::handle_regenerate_export_pull_token(); } catch ( Throwable $t ) {}
    ep_check( 'Generate token refuses without valid nonce', '' === (string) ( $GLOBALS['OPTIONS_STORE']['presshub_social_export_pull_token'] ?? '' ) );
    $GLOBALS['NONCE_VALID'] = true;
    $GLOBALS['CURRENT_USER_CAPS'] = [ 'read' ];
    $_POST = [ 'nonce' => 'n' ];
    try { PressHub_Social_Ajax_Handlers::handle_regenerate_export_pull_token(); } catch ( Throwable $t ) {}
    ep_check( 'Generate token refuses without Social capability', '' === (string) ( $GLOBALS['OPTIONS_STORE']['presshub_social_export_pull_token'] ?? '' ) );
    $GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_others_posts' ];
    $GLOBALS['JSON_RESPONSES'] = [];
    $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] = [];
    $_POST = [ 'nonce' => 'n' ];
    try { PressHub_Social_Ajax_Handlers::handle_regenerate_export_pull_token(); } catch ( Throwable $t ) {}
    $resp = end( $GLOBALS['JSON_RESPONSES'] );
    $gen = (string) ( $resp['data']['token'] ?? '' );
    $stored = (string) ( $GLOBALS['OPTIONS_STORE']['presshub_social_export_pull_token'] ?? '' );
    ep_check( 'Generate token returns ph_exp_ + 64 hex once and stores its SHA-256 hash', 1 === preg_match( '/^ph_exp_[a-f0-9]{64}$/', $gen ) && $stored === hash( 'sha256', $gen ) && $stored !== $gen );
    ep_check( 'Generate token response says it is not shown again', false !== stripos( (string) ( $resp['data']['message'] ?? '' ), 'not shown again' ) );
    $audit_gen = ep_audit_rows( 'export_pull_token_regenerated' );
    ep_check( 'Generate token audited without the token value', 1 === count( $audit_gen ) && false === strpos( json_encode( $audit_gen ), $gen ) && false === strpos( json_encode( $audit_gen ), $stored ) );
    $ajax_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-social-ajax-handlers.php' );
    ep_check( 'Generate token response uses Cache-Control: no-store', false !== strpos( $ajax_src, 'no-store' ) );
    // Revoking via section save clears the token; a new custom token hashes.
    $GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_others_posts' ];
    $_POST = [];
    $saved = PressHub_Settings_Registry::save_section( 'connections', [ 'presshub_social_export_pull_token' => '', 'presshub_social_export_pull_token_remove' => '1' ] );
    ep_check( 'Remove box clears the stored token hash', ! array_key_exists( 'presshub_social_export_pull_token', $GLOBALS['OPTIONS_STORE'] ) );
    $custom = 'custom-export-token-1234567890abcdef';
    PressHub_Settings_Registry::save_section( 'connections', [ 'presshub_social_export_pull_token' => $custom ] );
    ep_check( 'Pasted custom token is stored hashed', ( $GLOBALS['OPTIONS_STORE']['presshub_social_export_pull_token'] ?? '' ) === hash( 'sha256', $custom ) );
} else {
    ep_check( 'Generate export pull token AJAX handler exists', false );
}

// =====================================================================
// 3. Routes + token auth + HTTPS.
// =====================================================================
ep_reset();
$wpdb->tables['wp_presshub_ai_audit_logs'] = [];
if ( class_exists( 'PressHub_AI_Export_Pull_Controller' ) ) {
    PressHub_AI_Export_Pull_Controller::register_routes();
}
$route_export = $GLOBALS['WP_REST_ROUTES']['presshub-social/v1']['/worker/export'] ?? null;
$route_pre    = $GLOBALS['WP_REST_ROUTES']['presshub-social/v1']['/worker/export/preflight'] ?? null;
ep_check( 'Routes /worker/export and /worker/export/preflight registered POST with auth callback', is_array( $route_export ) && 'POST' === ( $route_export['methods'] ?? '' ) && ! empty( $route_export['permission_callback'] ) && is_array( $route_pre ) && 'POST' === ( $route_pre['methods'] ?? '' ) && ! empty( $route_pre['permission_callback'] ) );

$auth_headers = [ 'authorization' => 'Bearer ' . $EP_TOKEN ];
ep_check( 'No token configured -> 401 missing_export_token', ep_err( ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $EP_BODY_COMMON, $auth_headers ) ), 'missing_export_token', 401 ) );
ep_set_token( $EP_TOKEN );
ep_check( 'Wrong token -> 403 invalid_export_token', ep_err( ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $EP_BODY_COMMON, [ 'authorization' => 'Bearer wrong-token-0000000000000000000000000000000000000000' ] ) ), 'invalid_export_token', 403 ) );
ep_check( 'Worker secret in X-PressHub-Secret rejected on export', ep_err( ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $EP_BODY_COMMON, [ 'x-presshub-secret' => 'ep-worker-fake-secret-123456' ] ) ), 'invalid_export_token', 403 ) );
ep_check( 'Worker secret in Authorization rejected on export', ep_err( ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $EP_BODY_COMMON, [ 'authorization' => 'Bearer ep-worker-fake-secret-123456' ] ) ), 'invalid_export_token', 403 ) );
ep_check( 'Token in query string is not accepted', ep_err( ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $EP_BODY_COMMON, [], json_encode( $EP_BODY_COMMON ) ) ), 'invalid_export_token', 403 ) );
ep_check( 'Invalid-token attempts are not audited', [] === ep_audit_rows( 'logs_export_refused' ) );
// Export token must not work on /worker/claim.
require_once dirname( __DIR__ ) . '/includes/class-social-rest-controller.php';
$claim_req = ep_req( '/worker/claim', [], [ 'authorization' => 'Bearer ' . $EP_TOKEN ] );
$claim_res = PressHub_Social_REST_Controller::verify_worker_secret( $claim_req );
ep_check( 'Export token rejected on /worker/claim', is_wp_error( $claim_res ) && 'invalid_worker_secret' === $claim_res->get_error_code() );
// Valid via Bearer and via X-PressHub-Export-Token.
$pre_a = ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', array_merge( $EP_BODY_COMMON, [ 'preset' => 'minimal' ] ), $auth_headers ) );
ep_check( 'Valid token via Authorization: Bearer accepted', is_array( $pre_a ) && ! empty( $pre_a['export_id'] ) );
$pre_b = ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', array_merge( $EP_BODY_COMMON, [ 'preset' => 'minimal' ] ), [ 'x-presshub-export-token' => $EP_TOKEN ] ) );
ep_check( 'Valid token via X-PressHub-Export-Token accepted', is_array( $pre_b ) && ! empty( $pre_b['export_id'] ) );
// HTTPS check.
$GLOBALS['WP_ENVIRONMENT_TYPE'] = 'production';
$GLOBALS['IS_SSL'] = false;
ep_check( 'Plain HTTP outside local environment -> 403 https_required', ep_err( ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $EP_BODY_COMMON, $auth_headers ) ), 'https_required', 403 ) );
$GLOBALS['WP_ENVIRONMENT_TYPE'] = 'local';
$pre_local = ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $EP_BODY_COMMON, $auth_headers ) );
ep_check( 'Plain HTTP allowed in local environment', is_array( $pre_local ) );
$GLOBALS['WP_ENVIRONMENT_TYPE'] = 'production';
$GLOBALS['IS_SSL'] = true;
// Rotation/revocation.
$GLOBALS['OPTIONS_STORE']['presshub_social_export_pull_token'] = hash( 'sha256', 'rotated-token-1234567890123456789012345678901234' );
ep_check( 'Rotated token stops the old token immediately', ep_err( ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $EP_BODY_COMMON, $auth_headers ) ), 'invalid_export_token', 403 ) );
unset( $GLOBALS['OPTIONS_STORE']['presshub_social_export_pull_token'] );
ep_check( 'Revoked token -> missing_export_token', ep_err( ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $EP_BODY_COMMON, $auth_headers ) ), 'missing_export_token', 401 ) );

// =====================================================================
// 4. Request validation, period conversion, presets, include_content.
// =====================================================================
ep_reset();
ep_set_token( $EP_TOKEN );
$GLOBALS['OPTIONS_STORE']['presshub_ai_export_pull_rate_limit_per_hour'] = 240;
$H = [ 'authorization' => 'Bearer ' . $EP_TOKEN ];
$pre = static function ( array $body ) use ( $H ) {
    return ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $body, $H ) );
};
ep_check( 'Invalid JSON body refused 400 export_invalid_request', ep_err( ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', [], $H, 'not json' ) ), 'export_invalid_request', 400 ) );
ep_check( 'Non-object JSON body refused', ep_err( ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', [], $H, '[1,2,3]' ) ), 'export_invalid_request', 400 ) );
ep_check( 'Body over 64 KB refused', ep_err( $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 'minimal', 'pad' => str_repeat( 'x', 70000 ) ] ) ), 'export_invalid_request', 400 ) );
ep_check( 'Unknown key refused', ep_err( $pre( array_merge( $EP_BODY_COMMON, [ 'unknown_key' => 1 ] ) ), 'export_invalid_request', 400 ) );
ep_check( 'Body via/trusted_pull keys refused and cannot grant pull', ep_err( $pre( array_merge( $EP_BODY_COMMON, [ 'via' => 'export_pull', 'trusted_pull' => true ] ) ), 'export_invalid_request', 400 ) );
ep_check( 'Wrong types refused (include_content string)', ep_err( $pre( array_merge( $EP_BODY_COMMON, [ 'include_content' => 'yes' ] ) ), 'export_invalid_request', 400 ) );
ep_check( 'Wrong types refused (preset int)', ep_err( $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 5 ] ) ), 'export_invalid_request', 400 ) );
ep_check( 'Unknown part name refused', ep_err( $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'nope' ] ] ) ), 'export_invalid_request', 400 ) );
ep_check( 'Parts with a named preset refused', ep_err( $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 'minimal', 'parts' => [ 'app_log' ] ] ) ), 'export_invalid_request', 400 ) );
ep_check( 'Missing period refused', ep_err( $pre( [ 'preset' => 'minimal' ] ), 'export_invalid_date', 400 ) );
ep_check( 'Invalid UTC date refused', ep_err( $pre( [ 'from' => '2026-12-22 16:00:00', 'to' => '2026-12-22T17:00:00Z' ] ), 'export_invalid_date', 400 ) );
ep_check( 'To before from refused', ep_err( $pre( [ 'from' => '2026-12-22T17:00:00Z', 'to' => '2026-12-22T16:00:00Z' ] ), 'export_invalid_range', 400 ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_log_export_max_span_days'] = 1;
$too_wide = $pre( [ 'from' => '2026-12-20T16:00:00Z', 'to' => '2026-12-22T17:00:00Z' ] );
ep_check( 'Range wider than max span refused naming limit', ep_err( $too_wide, 'export_span_too_wide', 400 ) && false !== strpos( $too_wide->get_error_message(), '1' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_log_export_max_span_days'] = 31;
$GLOBALS['OPTIONS_STORE']['presshub_ai_log_export_max_size_mb'] = 25;
$too_big = $pre( array_merge( $EP_BODY_COMMON, [ 'max_mb' => 26 ] ) );
ep_check( 'max_mb above configured maximum refused naming limit', ep_err( $too_big, 'export_max_mb_too_high', 400 ) && false !== strpos( $too_big->get_error_message(), '25' ) );
ep_check( 'max_mb below 1 refused', ep_err( $pre( array_merge( $EP_BODY_COMMON, [ 'max_mb' => 0 ] ) ), 'export_invalid_request', 400 ) );
ep_check( 'Wrong type from refused as invalid request', ep_err( $pre( [ 'from' => 123, 'to' => '2026-12-22T17:00:00Z' ] ), 'export_invalid_request', 400 ) );
$lower = $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 'minimal', 'max_mb' => 2 ] ) );
ep_check( 'Lower max_mb sets the effective per-request cap', is_array( $lower ) && 2 === ( $lower['limits']['max_size_mb'] ?? null ) && 2 * 1024 * 1024 === ( $lower['limits']['max_bytes'] ?? null ) );
ep_check( 'Unknown post ID refused', ep_err( $pre( array_merge( $EP_BODY_COMMON, [ 'post_ids' => [ 999999 ] ] ) ), 'export_post_not_found', 400 ) );
$GLOBALS['POSTS_STORE'][3303] = [ 'ID' => 3303, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'EP', 'post_content' => 'x', 'post_excerpt' => '', 'post_date' => '2026-12-22 18:40:00', 'post_date_gmt' => '2026-12-22 16:40:00', 'post_modified' => '2026-12-22 18:50:00', 'post_modified_gmt' => '2026-12-22 16:50:00', 'post_author' => 1, 'post_password' => '' ];
ep_check( 'post_types refuses attachment', ep_err( $pre( array_merge( $EP_BODY_COMMON, [ 'include_posts_in_range' => true, 'post_types' => [ 'attachment' ] ] ) ), 'export_invalid_request', 400 ) );
ep_check( 'post_types refuses revision', ep_err( $pre( array_merge( $EP_BODY_COMMON, [ 'include_posts_in_range' => true, 'post_types' => [ 'revision' ] ] ) ), 'export_invalid_request', 400 ) );
ep_check( 'post_types refuses unregistered/non-public type', ep_err( $pre( array_merge( $EP_BODY_COMMON, [ 'include_posts_in_range' => true, 'post_types' => [ 'internal' ] ] ) ), 'export_invalid_request', 400 ) );
$GLOBALS['POST_TYPES_REGISTERED'] = [ 'post' => [ 'public' => true ], 'page' => [ 'public' => true ], 'book' => [ 'public' => true ], 'attachment' => [ 'public' => true ], 'revision' => [ 'public' => false ] ];
$GLOBALS['POSTS_STORE'][4000] = [ 'ID' => 4000, 'post_type' => 'book', 'post_status' => 'publish', 'post_title' => 'Book', 'post_content' => 'x', 'post_excerpt' => '', 'post_date' => '2026-12-22 18:40:00', 'post_date_gmt' => '2026-12-22 16:40:00', 'post_modified' => '2026-12-22 18:50:00', 'post_modified_gmt' => '2026-12-22 16:50:00', 'post_author' => 1, 'post_password' => '' ];
$GLOBALS['GET_POSTS_RESULT'] = [ 4000 ];
$pub = $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'post_details' ], 'include_posts_in_range' => true, 'post_types' => [ 'book' ] ] ) );
ep_check( 'Registered public post type accepted', is_array( $pub ) );
$many_meta = [];
for ( $i = 0; $i < 51; $i++ ) {
    $many_meta[] = '_ep_meta_' . $i;
}
ep_check( 'More than 50 meta_keys refused', ep_err( $pre( array_merge( $EP_BODY_COMMON, [ 'meta_keys' => $many_meta ] ) ), 'export_invalid_request', 400 ) );
// UTC conversion preserves seconds.
$conv = PressHub_AI_Diagnostics_Export::parse_request( [
    'from' => '2026-12-22T16:00:00Z',
    'to' => '2026-12-22T17:30:45Z',
], true );
ep_check(
    'UTC period converts to site timezone with seconds preserved',
    is_array( $conv ) && ( $conv['from_utc'] ?? '' ) === '2026-12-22 16:00:00' && ( $conv['to_utc'] ?? '' ) === '2026-12-22 17:30:45'
        && ( $conv['from_local_sql'] ?? '' ) === '2026-12-22 18:00:00' && ( $conv['to_local_sql'] ?? '' ) === '2026-12-22 19:30:45'
);
// Presets and include_content.
$min = $pre( array_merge( $EP_BODY_COMMON ) );
ep_check( 'Default preset minimal selects app_log token_log audit_log only', is_array( $min ) && ( $min['parts'] ?? [] ) === [ 'app_log', 'token_log', 'audit_log' ] && false === ( $min['include_content'] ?? null ) );
$std = $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 'standard' ] ) );
$std_parts = is_array( $std ) ? ( $std['parts'] ?? [] ) : [];
ep_check( 'Standard preset selects the standard eight parts metadata-only', is_array( $std ) && ! array_diff( [ 'app_log', 'token_log', 'audit_log', 'generation_records', 'qa_reviews', 'post_details', 'settings', 'environment' ], $std_parts ) && ! in_array( 'prompt_templates', $std_parts, true ) && ! in_array( 'wp_debug_log', $std_parts, true ) && false === ( $std['include_content'] ?? null ) );
$full = $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 'full' ] ) );
$full_parts = is_array( $full ) ? ( $full['parts'] ?? [] ) : [];
ep_check( 'Full preset selects every part and include_content true', is_array( $full ) && ! array_diff( [ 'app_log', 'token_log', 'audit_log', 'generation_records', 'qa_reviews', 'wp_debug_log', 'prompt_templates', 'settings', 'environment', 'cron', 'social_state', 'post_details', 'research_day' ], $full_parts ) && true === ( $full['include_content'] ?? null ) );
$custom = $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'app_log', 'qa_reviews' ] ] ) );
ep_check( 'Custom preset selects exactly the listed parts', is_array( $custom ) && ( $custom['parts'] ?? [] ) === [ 'app_log', 'qa_reviews' ] && false === ( $custom['include_content'] ?? null ) );
$mini_content = $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 'minimal', 'include_content' => true ] ) );
ep_check( 'Explicit include_content true overrides minimal', is_array( $mini_content ) && true === ( $mini_content['include_content'] ?? null ) );
$full_nocontent = $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 'full', 'include_content' => false ] ) );
ep_check( 'Explicit include_content false overrides full', is_array( $full_nocontent ) && false === ( $full_nocontent['include_content'] ?? null ) );
$rd = $pre( array_merge( [ 'research_date' => '2026-12-22', 'preset' => 'minimal' ] ) );
ep_check(
    'research_date covers whole day in site timezone and expands its four parts',
    is_array( $rd ) && '2026-12-22 00:00:00' === ( PressHub_AI_Diagnostics_Export::parse_request( [ 'research_date' => '2026-12-22' ], true )['from_local_sql'] ?? '' )
        && '2026-12-22 23:59:59' === ( PressHub_AI_Diagnostics_Export::parse_request( [ 'research_date' => '2026-12-22' ], true )['to_local_sql'] ?? '' )
        && [] === array_diff( [ 'generation_records', 'post_details', 'qa_reviews', 'research_day' ], $rd['parts'] ?? [] )
        && in_array( 'app_log', $rd['parts'] ?? [], true )
);
ep_check( 'Preflight returns effective limits and availability fields', is_array( $full_nocontent ) && isset( $full_nocontent['limits']['max_span_days'], $full_nocontent['limits']['max_size_mb'], $full_nocontent['limits']['max_bytes'], $full_nocontent['counts'], $full_nocontent['part_status'] ) );

// =====================================================================
// 5. Trusted pull parameter + capability checks.
// =====================================================================
ep_reset();
$GLOBALS['POSTS_STORE'][3303] = [ 'ID' => 3303, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'EP', 'post_content' => 'x', 'post_excerpt' => '', 'post_date' => '2026-12-22 18:40:00', 'post_date_gmt' => '2026-12-22 16:40:00', 'post_modified' => '2026-12-22 18:50:00', 'post_modified_gmt' => '2026-12-22 16:50:00', 'post_author' => 1, 'post_password' => '' ];
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read' ];
$untrusted_direct = PressHub_AI_Diagnostics_Export::parse_request( array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'post_details' ], 'post_ids' => [ 3303 ] ] ), false );
ep_check( 'Untrusted post selection still requires edit_post', is_wp_error( $untrusted_direct ) && 'export_post_forbidden' === $untrusted_direct->get_error_code() );
$untrusted_flags = PressHub_AI_Diagnostics_Export::parse_request( array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'post_details' ], 'post_ids' => [ 3303 ], 'trusted_pull' => true, 'via' => 'export_pull' ] ), false );
ep_check( 'Body trusted_pull/via flags cannot bypass untrusted capability check', is_wp_error( $untrusted_flags ) && 'export_post_forbidden' !== $untrusted_flags->get_error_code() );
$trusted = PressHub_AI_Diagnostics_Export::parse_request( array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'post_details' ], 'post_ids' => [ 3303 ] ] ), true );
ep_check( 'Trusted pull skips user edit_post capability check without a trusted key in request', is_array( $trusted ) && empty( $trusted['trusted_pull'] ) && empty( $trusted['via'] ) === false && ( $trusted['via'] ?? '' ) === 'export_pull' );
$preflight_trusted = is_array( $trusted ) ? PressHub_AI_Diagnostics_Export::preflight( $trusted, true ) : new WP_Error( 'not_array','not array' );
ep_check( 'preflight accepts explicit trusted_pull parameter', is_array( $preflight_trusted ) && isset( $preflight_trusted['counts'] ) );

// =====================================================================
// 6. Rate limit and single-flight.
// =====================================================================
ep_reset();
ep_set_token( $EP_TOKEN );
$wpdb->tables['wp_presshub_ai_audit_logs'] = [];
$GLOBALS['OPTIONS_STORE']['presshub_ai_export_pull_rate_limit_per_hour'] = 2;
$r1 = ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $EP_BODY_COMMON, $H ) );
$r2 = ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $EP_BODY_COMMON, $H ) );
$r3 = ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $EP_BODY_COMMON, $H ) );
$GLOBALS['EP_HEADERS'] = [];
$r4 = ep_post( '/worker/export', ep_req( '/worker/export', $EP_BODY_COMMON, $H ) );
ep_check( 'Rate limit counts preflight and export and returns 429 with Retry-After', is_array( $r1 ) && is_array( $r2 ) && ep_err( $r3, 'export_rate_limited', 429 ) && (int) ep_header( 'Retry-After:' ) > 0 && (int) ep_header( 'Retry-After:' ) <= 3600 );
// Single-flight lock.
ep_reset();
ep_set_token( $EP_TOKEN );
$GLOBALS['OPTIONS_STORE']['presshub_ai_export_pull_rate_limit_per_hour'] = 20;
set_transient( 'presshub_export_pull_lock', time() + 600, 600 );
$GLOBALS['EP_HEADERS'] = [];
$locked = ep_post( '/worker/export', ep_req( '/worker/export', $EP_BODY_COMMON, $H ) );
ep_check( 'Concurrent export gets 429 export_in_progress with Retry-After', ep_err( $locked, 'export_in_progress', 429 ) && (int) ep_header( 'Retry-After:' ) > 0 );
$pre_while_locked = ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $EP_BODY_COMMON, $H ) );
ep_check( 'Preflight is allowed while an export runs', is_array( $pre_while_locked ) );
delete_transient( 'presshub_export_pull_lock' );

// Successful export streams with headers and releases the lock.
$out = '';
$seen_lock = null;
$emit = static function ( $chunk ) use ( &$out, &$seen_lock ) {
    $out .= $chunk;
    if ( null === $seen_lock ) {
        $store = $GLOBALS['TRANSIENT_STORE']['presshub_export_pull_lock'] ?? null;
        $seen_lock = is_array( $store ) ? ( (int) $store['expires_at'] - time() ) : null;
    }
};
$GLOBALS['EP_HEADERS'] = [];
$wpdb->tables['wp_presshub_ai_audit_logs'] = [];
$success_body = array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'settings' ] ] );
$res_ok = ep_post( '/worker/export', ep_req( '/worker/export', $success_body, $H ), $emit );
$json_ok = json_decode( $out, true );
ep_check( 'Export streams valid JSON with manifest export fields', is_array( $json_ok ) && ( $json_ok['format'] ?? '' ) === 'presshub-export' && ( $json_ok['manifest']['format'] ?? '' ) === 'presshub-export' && ! empty( $json_ok['manifest']['export_id'] ) && ( $json_ok['manifest']['via'] ?? '' ) === 'export_pull' && ( $json_ok['manifest']['preset'] ?? '' ) === 'custom' && false === ( $json_ok['manifest']['include_content'] ?? null ) );
$export_id_hdr = ep_header( 'X-PressHub-Export-Id:' );
ep_check( 'Export headers include attachment filename, export ID, nosniff and no-store', ( $export_id_hdr === ( $json_ok['manifest']['export_id'] ?? '' ) ) && 1 === preg_match( '/^[a-z0-9-]+$/', $export_id_hdr ) && false !== strpos( ep_header( 'Content-Type:' ), 'application/json' ) && 1 === preg_match( '/attachment; filename="presshub-export-.+-to-.+\.json"/', ep_header( 'Content-Disposition:' ) ) && 'nosniff' === ep_header( 'X-Content-Type-Options:' ) && false !== stripos( ep_header( 'Cache-Control:' ), 'no-store' ) );
ep_check( 'Single-flight lock set with bounded TTL during stream and released after', is_int( $seen_lock ) && $seen_lock > 60 && $seen_lock <= 600 && false === get_transient( 'presshub_export_pull_lock' ) );
$audit_ok = ep_audit_rows( 'logs_exported' );
$last_audit = $audit_ok ? end( $audit_ok ) : [];
$last_details = is_array( $last_audit ) ? ( json_decode( (string) ( $last_audit['details'] ?? '{}' ), true ) ?: [] ) : [];
ep_check( 'Successful export audited with via/export_id/preset/include_content and no content', ( $last_details['via'] ?? '' ) === 'export_pull' && ( $last_details['export_id'] ?? '' ) === $export_id_hdr && ( $last_details['preset'] ?? '' ) === 'custom' && array_key_exists( 'include_content', $last_details ) && isset( $last_details['counts'], $last_details['bytes'] ) && false === strpos( (string) ( $last_audit['details'] ?? '' ), 'part_' ) );
// Aborted stream still releases the lock.
ep_set_token( $EP_TOKEN );
delete_transient( 'presshub_export_pull_lock' );
$GLOBALS['OPTIONS_STORE']['presshub_ai_export_pull_rate_limit_per_hour'] = 20;
$GLOBALS['EP_HEADERS'] = [];
$aborted = ep_post( '/worker/export', ep_req( '/worker/export', $success_body, $H ), static function ( $chunk ) {
    throw new RuntimeException( 'emit failed' );
} );
ep_check( 'Aborted stream releases the single-flight lock in finally', $aborted instanceof RuntimeException && false === get_transient( 'presshub_export_pull_lock' ) );

// Read-only: options/posts/tables unchanged, no per-user last export notice.
ep_reset();
ep_set_token( $EP_TOKEN );
$wpdb->tables['wp_presshub_ai_audit_logs'] = [];
$GLOBALS['CURRENT_USER_ID'] = 1;
$GLOBALS['POSTS_STORE'][3303] = [ 'ID' => 3303, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'EP', 'post_content' => 'x', 'post_excerpt' => '', 'post_date' => '2026-12-22 18:40:00', 'post_date_gmt' => '2026-12-22 16:40:00', 'post_modified' => '2026-12-22 18:50:00', 'post_modified_gmt' => '2026-12-22 16:50:00', 'post_author' => 1, 'post_password' => '' ];
$GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'] = [];
$GLOBALS['OPTIONS_STORE']['presshub_ai_providers_migrated'] = 1;
$options_before = $GLOBALS['OPTIONS_STORE'];
$posts_before = $GLOBALS['POSTS_STORE'];
$out_ro = '';
ep_post( '/worker/export', ep_req( '/worker/export', array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'settings' ] ] ), $H ), static function ( $chunk ) use ( &$out_ro ) { $out_ro .= $chunk; } );
ep_check( 'Export is read-only for options and posts', $options_before === $GLOBALS['OPTIONS_STORE'] && $posts_before === $GLOBALS['POSTS_STORE'] );
ep_check( 'Pull export skips per-user last-export transient', false === get_transient( 'presshub_ai_export_last_1' ) );

// =====================================================================
// 7. include_content, presets, post selection, meta, passwords, masking.
// =====================================================================
$upload = ep_seed_full();
ep_set_token( $EP_TOKEN );
$GLOBALS['EP_HEADERS'] = [];
$wpdb->tables['wp_presshub_ai_audit_logs'] = [];
$out_gen_omit = '';
$body_gen = array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'generation_records' ], 'post_ids' => [ 3303 ], 'include_content' => false ] );
$res_gen_omit = ep_post( '/worker/export', ep_req( '/worker/export', $body_gen, $H ), static function ( $chunk ) use ( &$out_gen_omit ) { $out_gen_omit .= $chunk; } );
$data_omit = json_decode( $out_gen_omit, true );
$rec_omit = is_array( $data_omit ) ? ( $data_omit['parts']['generation_records']['records'][0] ?? [] ) : [];
ep_check( 'include_content false omits prompt/response fields with content_omitted', is_array( $rec_omit ) && array_key_exists( 'system_prompt', $rec_omit ) && null === $rec_omit['system_prompt'] && null === $rec_omit['user_prompt'] && null === $rec_omit['response_text'] && true === ( $rec_omit['content_omitted'] ?? null ) && false === strpos( $out_gen_omit, 'SYSTEM sk-EPGENLEAK' ) && false === strpos( $out_gen_omit, 'RESPONSE sk-EPGENLEAK2' ) );
ep_check( 'Minimal preset never includes prompt text or settings snapshot', ( function () use ( $H ) {
    $out = '';
    $r = ep_post( '/worker/export', ep_req( '/worker/export', $GLOBALS['EP_MINI_BODY'] ?? [ 'from' => '2026-12-22T16:00:00Z', 'to' => '2026-12-22T17:00:00Z' ], $H ), static function ( $chunk ) use ( &$out ) { $out .= $chunk; } );
    $d = json_decode( $out, true );
    return is_array( $d ) && ! isset( $d['parts']['generation_records'] ) && ! isset( $d['parts']['settings'] ) && false === strpos( $out, 'SYSTEM sk-EPGENLEAK' );
} )() );
// include_content true.
$out_gen_full = '';
$body_gen_true = array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'generation_records' ], 'post_ids' => [ 3303 ], 'include_content' => true ] );
ep_post( '/worker/export', ep_req( '/worker/export', $body_gen_true, $H ), static function ( $chunk ) use ( &$out_gen_full ) { $out_gen_full .= $chunk; } );
$data_full = json_decode( $out_gen_full, true );
$rec_full = is_array( $data_full ) ? ( $data_full['parts']['generation_records']['records'][0] ?? [] ) : [];
ep_check( 'include_content true keeps prompts and responses, masked', false !== strpos( (string) ( $rec_full['system_prompt'] ?? '' ), 'SYSTEM' ) && false !== strpos( (string) ( $rec_full['response_text'] ?? '' ), 'RESPONSE' ) && empty( $rec_full['content_omitted'] ) && false === strpos( $out_gen_full, 'sk-EPGENLEAK' ) && false === strpos( $out_gen_full, 'EPBearerLeak12345' ) && false === strpos( $out_gen_full, 'EPCONFIGPASS' ) );

// Post selection, meta allowlist/limits, post_password.
ep_reset();
ep_set_token( $EP_TOKEN );
$GLOBALS['POSTS_STORE'][3303] = [ 'ID' => 3303, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Post A', 'post_content' => 'Body A', 'post_excerpt' => 'Exc A', 'post_date' => '2026-12-22 18:40:00', 'post_date_gmt' => '2026-12-22 16:40:00', 'post_modified' => '2026-12-22 18:50:00', 'post_modified_gmt' => '2026-12-22 16:50:00', 'post_author' => 1, 'post_password' => '' ];
$GLOBALS['POSTS_STORE'][3400] = [ 'ID' => 3400, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Post B', 'post_content' => 'Body B', 'post_excerpt' => 'Exc B', 'post_date' => '2026-12-23 10:00:00', 'post_date_gmt' => '2026-12-23 08:00:00', 'post_modified' => '2026-12-23 10:00:00', 'post_modified_gmt' => '2026-12-23 08:00:00', 'post_author' => 1, 'post_password' => '' ];
$GLOBALS['POSTS_STORE'][3500] = [ 'ID' => 3500, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Page C', 'post_content' => 'Body C', 'post_excerpt' => '', 'post_date' => '2026-12-22 18:45:00', 'post_date_gmt' => '2026-12-22 16:45:00', 'post_modified' => '2026-12-22 18:45:00', 'post_modified_gmt' => '2026-12-22 16:45:00', 'post_author' => 1, 'post_password' => '' ];
update_post_meta( 3303, '_ep_extra', 'Extra OK' );
update_post_meta( 3303, '_secret_not_presshub', 'MUSTNOTLEAK' );
update_post_meta( 3303, '_ep_unlisted', 'UNLISTEDMETA' );
$GLOBALS['GET_POSTS_RESULT'] = [ 3303, 3400, 3500 ];
$wpdb->tables['wp_presshub_ai_audit_logs'] = [];
$out_pd = '';
$body_pd = array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'post_details' ], 'post_ids' => [ 3303 ], 'meta_keys' => [ '_ep_extra', '_secret_not_presshub' ] ] );
ep_post( '/worker/export', ep_req( '/worker/export', $body_pd, $H ), static function ( $chunk ) use ( &$out_pd ) { $out_pd .= $chunk; } );
$data_pd = json_decode( $out_pd, true );
$posts_pd = is_array( $data_pd ) ? ( $data_pd['parts']['post_details']['posts'] ?? [] ) : [];
$pd0 = $posts_pd[0] ?? [];
ep_check( 'post_ids selects that post and exports requested meta_key', is_array( $data_pd ) && 1 === count( $posts_pd ) && 3303 === ( $pd0['ID'] ?? 0 ) && 'Extra OK' === ( $pd0['presshub_meta']['_ep_extra'] ?? null ) );
ep_check( 'meta_keys cannot bypass secret blocklist or allowlist', ! isset( $pd0['presshub_meta']['_secret_not_presshub'] ) && false === strpos( $out_pd, 'MUSTNOTLEAK' ) && ! isset( $pd0['presshub_meta']['_ep_unlisted'] ) && false === strpos( $out_pd, 'UNLISTEDMETA' ) );
// Multiple post_ids.
$out_multi = '';
ep_post( '/worker/export', ep_req( '/worker/export', array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'post_details' ], 'post_ids' => [ 3303, 3400 ] ] ), $H ), static function ( $chunk ) use ( &$out_multi ) { $out_multi .= $chunk; } );
$data_multi = json_decode( $out_multi, true );
ep_check( 'Multiple post_ids are all included', is_array( $data_multi ) && [ 3303, 3400 ] === array_map( 'intval', array_column( $data_multi['parts']['post_details']['posts'] ?? [], 'ID' ) ) );
// include_posts_in_range filters by date and post_type, never attachment/revision.
$out_range = '';
$body_range = array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'post_details' ], 'include_posts_in_range' => true, 'post_types' => [ 'post' ] ] );
ep_post( '/worker/export', ep_req( '/worker/export', $body_range, $H ), static function ( $chunk ) use ( &$out_range ) { $out_range .= $chunk; } );
$data_range = json_decode( $out_range, true );
ep_check( 'include_posts_in_range picks posts in period for chosen post types', is_array( $data_range ) && [ 3303 ] === array_map( 'intval', array_column( $data_range['parts']['post_details']['posts'] ?? [], 'ID' ) ) );
// preflight warnings for post_details skipped without selection.
$pre_skip = ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', array_merge( $EP_BODY_COMMON, [ 'preset' => 'standard' ] ), $H ) );
ep_check( 'post_details skipped without post selection', is_array( $pre_skip ) && 'skipped' === ( $pre_skip['part_status']['post_details'] ?? '' ) );
// post_password exclusion.
$GLOBALS['POSTS_STORE'][3303]['post_password'] = 'POSTPASSEP';
$GLOBALS['POSTS_STORE'][3303]['post_content'] = 'PROTECTEDEPCONTENT';
$out_pw = '';
ep_post( '/worker/export', ep_req( '/worker/export', array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'post_details' ], 'post_ids' => [ 3303 ] ] ), $H ), static function ( $chunk ) use ( &$out_pw ) { $out_pw .= $chunk; } );
$data_pw = json_decode( $out_pw, true );
ep_check( 'post_password excluded with problem', false === strpos( $out_pw, 'POSTPASSEP' ) && false === strpos( $out_pw, 'PROTECTEDEPCONTENT' ) && is_array( $data_pw ) && 'post_password' === ( $data_pw['parts']['post_details']['posts'][0]['final_article']['omitted'] ?? '' ) && ! empty( array_filter( $data_pw['problems'] ?? [], static function ( $p ) { return ( $p['code'] ?? '' ) === 'post_password_protected'; } ) ) );
$GLOBALS['POSTS_STORE'][3303]['post_password'] = '';
$GLOBALS['POSTS_STORE'][3303]['post_content'] = 'Body A';
ep_cleanup( $upload );

// Full export masking across every part + audit success/refusal.
$upload = ep_seed_full();
ep_set_token( $EP_TOKEN );
$GLOBALS['EP_HEADERS'] = [];
$wpdb->tables['wp_presshub_ai_audit_logs'] = [];
$out_full = '';
$body_full = array_merge( $EP_BODY_COMMON, [
    'preset' => 'full',
    'include_content' => true,
    'post_ids' => [ 3303 ],
    'meta_keys' => [ '_ep_extra', '_secret_not_presshub' ],
] );
$res_full = ep_post( '/worker/export', ep_req( '/worker/export', $body_full, $H ), static function ( $chunk ) use ( &$out_full ) { $out_full .= $chunk; } );
$data_ff = json_decode( $out_full, true );
ep_check( 'Full export produces valid JSON with all selected parts', is_array( $data_ff ) && ! empty( $data_ff['parts'] ) && ! empty( $data_ff['manifest'] ) );
$secrets = [ 'sk-EPAPPLEAK', 'sk-EPGENLEAK', 'sk-EPGENLEAK2', 'EPBearerLeak12345', 'EPCONFIGPASS', 'sk-EPTOKENLEAK', 'sk-EPAUDITLEAK', 'sk-EPQALEAK', 'EPQAPASS', 'sk-EPSOCIALLEAK', 'sk-EPSOCIALCOPY', 'EPCOOKIE', 'sk-EPMETALEAK', 'SHOULDNOTEXPORTEP', 'sk-EPPOSTLEAK', 'sk-EPPROMPTLEAK', 'EPCRONSECRET', 'sk-EPDEBUGLEAK', 'EPDEBUGBPASS', 'ep-worker-fake-secret-123456', $EP_TOKEN ];
$leaked = [];
foreach ( $secrets as $s ) {
    if ( false !== strpos( $out_full, $s ) ) {
        $leaked[] = $s;
    }
}
ep_check( 'Fake secrets and tokens never appear in streamed bytes: ' . implode( ',', $leaked ), [] === $leaked );
ep_check( 'Full export audit has via, export_id, preset and include_content; no secrets', count( ep_audit_rows( 'logs_exported' ) ) >= 1 && false === strpos( json_encode( ep_audit_rows( 'logs_exported' ) ), 'sk-' ) && false === strpos( json_encode( ep_audit_rows( 'logs_exported' ) ), $EP_TOKEN ) );
// Authenticated refusal audited with reason code only.
$wpdb->tables['wp_presshub_ai_audit_logs'] = [];
$bad = ep_post( '/worker/export', ep_req( '/worker/export', array_merge( $EP_BODY_COMMON, [ 'preset' => 'minimal', 'bogus' => 'x' ] ), $H ) );
$refused = ep_audit_rows( 'logs_export_refused' );
$ref_details = $refused ? json_decode( (string) ( $refused[0]['details'] ?? '{}' ), true ) : null;
ep_check( 'Authenticated bad request audited as logs_export_refused with reason code only', ep_err( $bad, 'export_invalid_request', 400 ) && 1 === count( $refused ) && is_array( $ref_details ) && [ 'reason_code' ] === array_keys( $ref_details ) && 'export_invalid_request' === ( $ref_details['reason_code'] ?? '' ) && false === strpos( json_encode( $refused ), $EP_TOKEN ) );
// No readable parts refusal audited.
$GLOBALS['EP_TABLES'] = [];
PressHub_AI_Diagnostics_Export::set_table_exists_override( static function ( $table ) { return false; } );
$wpdb->tables['wp_presshub_ai_audit_logs'] = [];
$no_parts = ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'token_log' ] ] ), $H ) );
ep_check( 'No readable parts -> 400 no_readable_parts audited', ep_err( $no_parts, 'no_readable_parts', 400 ) && 1 === count( ep_audit_rows( 'logs_export_refused' ) ) );
ep_cleanup( $upload );

echo "\nExportPullTest: " . ( 0 === $ep_failures ? "OK ({$ep_checks} checks)" : "FAIL ({$ep_failures} of {$ep_checks} checks failed)" ) . "\n";
exit( 0 === $ep_failures ? 0 : 1 );
