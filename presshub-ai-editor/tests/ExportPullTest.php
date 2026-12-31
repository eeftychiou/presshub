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
        'wp_presshub_research_orchestrator_results',
        'wp_presshub_journalist_team_questions',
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
    file_put_contents( $app, "[2026-12-22 16:30:00 UTC] [INFO] [tr_ep] Note sk-EPAPPLEAK {\"post_id\":3303}\nstack frame continuation\n" );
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
    $wpdb->tables['wp_presshub_journalist_team_history'] = [
        [
            'id' => 201, 'output_type' => 'research_article', 'work_key' => '2026-12-22:topic-one', 'post_id' => 3303,
            'date' => '2026-12-22', 'edition' => 'morning', 'topic_key' => 'topic-one', 'story_key' => 'un',
            'round' => 1, 'kind' => 'version', 'version_no' => 1, 'approval_state' => 'draft', 'author_type' => 'ai_role',
            'user_id' => 0, 'role' => 'writer', 'provider' => 'gemini', 'model' => 'gemini-flash', 'prompt_version' => 'v1',
            'generation_record_id' => 101, 'title' => 'Draft title',
            'content' => 'Draft content sk-EPDRAFTLEAK',
            'data' => json_encode( [ 'summary' => 'sk-EPHISTORYDATA', 'sources' => [ 'x' ] ] ),
            'created_at' => '2026-12-22 16:20:00',
        ],
        [
            'id' => 202, 'output_type' => 'research_article', 'work_key' => '2026-12-22:topic-one', 'post_id' => 3303,
            'date' => '2026-12-22', 'edition' => 'morning', 'topic_key' => 'topic-one', 'story_key' => 'un',
            'round' => 2, 'kind' => 'comment_report', 'version_no' => 0, 'approval_state' => 'comments_open', 'author_type' => 'system',
            'user_id' => 0, 'role' => 'orchestrator', 'provider' => '', 'model' => '', 'prompt_version' => '',
            'generation_record_id' => 0, 'title' => 'Approval round comment report',
            'content' => 'Report sk-EPREPORTCONTENTLEAK',
            'data' => json_encode( [
                'comment_report' => [ [
                    'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Fix sk-EPREPORTLEAK', 'kind' => 'editorial',
                    'status' => 'done_in_part', 'reason' => 'partial sk-EPREASONLEAK', 'searches_tried' => [ 'web_search' ],
                    'sources_used' => [],
                ] ],
                'outcome' => 'awaiting_approval', 'note' => 'note sk-EPNOTELAK', 'round' => 2, 'comment_round' => 1,
            ] ),
            'created_at' => '2026-12-22 16:25:00',
        ],
        [
            'id' => 203, 'output_type' => 'research_article', 'work_key' => '2026-12-22:topic-one', 'post_id' => 3303,
            'date' => '2026-12-22', 'edition' => 'morning', 'topic_key' => 'topic-one', 'story_key' => 'un',
            'round' => 2, 'kind' => 'approval_email', 'version_no' => 0, 'approval_state' => 'awaiting_approval', 'author_type' => 'system',
            'user_id' => 0, 'role' => 'approval_editor', 'provider' => '', 'model' => '', 'prompt_version' => '',
            'generation_record_id' => 0, 'title' => 'Approval email',
            'content' => 'Approval email sent. Link https://example.test/wp-admin/post.php?post=3303&action=edit&presshub_approval=EPLINKSECRET1234567890ABCDEFGHIJKLMN and approval_token=EPFORMSECRET2',
            'data' => json_encode( [
                'action' => 'approval_email', 'token_hash' => 'EPEMAILTOKENHASH', 'raw_token' => 'EPEMAILRAWTOKEN',
                'reply_code_hash' => 'EPEMAILREPLYHASH', 'raw_reply_code' => 'EPEMAILRAWREPLY',
                'approval_link' => 'https://example.test/wp-admin/post.php?post=3303&action=edit&presshub_approval=EPLINK2SECRET1234567890ABCDEFGHIJ&custom_approval=EPCUSTOMSECRET1234567890ABCDEFGHIJ',
                'note' => 'approval_token=EPFORMSECRET and reply_code=EPREPLYCODESECRET',
            ] ),
            'created_at' => '2026-12-22 16:26:00',
        ],
        [
            'id' => 204, 'output_type' => 'research_article', 'work_key' => '2026-12-22:topic-one', 'post_id' => 3303,
            'date' => '2026-12-22', 'edition' => 'morning', 'topic_key' => 'topic-one', 'story_key' => 'un',
            'round' => 2, 'kind' => 'approval_answer', 'version_no' => 0, 'approval_state' => 'approved', 'author_type' => 'human',
            'user_id' => 9, 'role' => 'approval_editor', 'provider' => '', 'model' => '', 'prompt_version' => '',
            'generation_record_id' => 0, 'title' => 'Approved',
            'content' => 'Approval Editor approved.',
            'data' => json_encode( [ 'action' => 'approve', 'token_hash' => 'EPANSWERTOKENHASH', 'reply_code_hash' => 'EPANSWERREPLYHASH', 'comments' => 'sk-EPANSWERLEAK' ] ),
            'created_at' => '2026-12-22 16:27:00',
        ],
        [
            'id' => 205, 'output_type' => 'research_article', 'work_key' => '2026-12-22:topic-one', 'post_id' => 3303,
            'date' => '2026-12-22', 'edition' => 'morning', 'topic_key' => 'topic-one', 'story_key' => 'un',
            'round' => 2, 'kind' => 'version', 'version_no' => 2, 'approval_state' => 'draft', 'author_type' => 'ai_role',
            'user_id' => 0, 'role' => 'writer', 'provider' => 'gemini', 'model' => 'gemini-flash', 'prompt_version' => 'v1',
            'generation_record_id' => 101, 'title' => 'Late draft',
            'content' => 'Late content OUTOFPROFILE',
            'data' => '{}',
            'created_at' => '2026-12-22 18:30:00',
        ],
    ];
    $wpdb->tables['wp_presshub_research_orchestrator_results'] = [
        [
            'id' => 1, 'result_id' => 'result:3303:1:1:1', 'post_id' => 3303, 'round' => 1, 'turn' => 1,
            'tool' => 'web_search', 'summary' => 'Search sk-EPTOOLSUMMARYLEAK',
            'payload' => json_encode( [ 'query' => 'sk-EPTOOLPAYLOADLEAK', 'items' => [ 'a', 'b' ] ] ),
            'created_at' => '2026-12-22 16:30:00',
        ],
        [
            'id' => 2, 'result_id' => 'result:3303:1:2:1', 'post_id' => 3303, 'round' => 1, 'turn' => 2,
            'tool' => 'fetch_source', 'summary' => 'Late tool',
            'payload' => json_encode( [ 'late' => 'OUTOFPROFILE' ] ),
            'created_at' => '2026-12-22 18:30:00',
        ],
    ];
    $wpdb->tables['wp_presshub_journalist_team_questions'] = [
        [
            'id' => 301, 'post_id' => 3303, 'work_key' => '2026-12-22:topic-one', 'date' => '2026-12-22',
            'topic_key' => 'topic-one', 'question' => 'Question sk-EPQUESTIONLEAK?', 'reason' => 'Reason sk-EPQREASONLEAK',
            'blocking' => 1, 'choices' => json_encode( [ 'Yes', 'No' ] ), 'evidence_summary' => 'Evidence sk-EPEVIDENCELEAK',
            'source_links' => json_encode( [ [ 'title' => 'T', 'url' => 'https://example.org/a' ] ] ), 'draft_version' => 2,
            'status' => 'answered', 'answer' => 'Answer sk-EPANSWERLEAK2', 'decline_reason' => '',
            'answered_by' => 9, 'answered_at' => strtotime( '2026-12-22 16:35:00 UTC' ), 'expires_at' => strtotime( '2026-12-22 17:00:00 UTC' ),
            'state' => json_encode( [ 'state' => [ 'demo' => true ] ] ),
            'contributions' => json_encode( [ [ 'type' => 'question_answer', 'answer' => 'sk-EPCONTRIBLEAK' ] ] ),
            'late_answer' => '', 'late_by' => 0, 'late_at' => 0, 'email_sent' => 1, 'email_error' => '',
            'reply_code_hash' => 'EPQREPLYHASHLEAK', 'message_id' => 'question-301@example.test',
            'reply_user_id' => 9, 'reply_user_is_approver' => 1, 'reply_used_at' => 0,
            'answered_via' => 'email', 'run_action' => 'answer',
            'created_at' => strtotime( '2026-12-22 16:30:00 UTC' ), 'updated_at' => strtotime( '2026-12-22 16:35:00 UTC' ),
        ],
    ];
    $GLOBALS['POST_META_STORE'][3303]['_presshub_journalist_team_approval'] = [
        'round' => 2, 'approval_state' => 'comments_open', 'deadline' => strtotime( '2026-12-23 16:00:00 UTC' ),
        'approver_id' => 9, 'approver_ids' => [ 9 ], 'approvals' => [ 9 => [ 'user_id' => 9, 'version_hash' => 'vh1', 'at' => 1797950000, 'via' => 'screen' ] ],
        'round_comments' => [ [ 'comment_id' => 'c1', 'approver_id' => 9, 'round' => 2, 'version_hash' => 'vh1', 'text' => 'Comment sk-EPCOMMENTLEAK', 'at' => 1797950100, 'via' => 'screen' ] ],
        'comment_report' => [ [ 'comment_id' => 'c1', 'approvers' => [ 9 ], 'text' => 'Fix sk-EPREPORTLEAK', 'kind' => 'editorial', 'status' => 'done_in_part', 'reason' => 'partial sk-EPREASONLEAK', 'searches_tried' => [ 'web_search' ], 'sources_used' => [] ] ],
        'conflicts' => [], 'scheduled_slot' => 0, 'error' => 'Error sk-EPERRORLEAK', 'blocked_reason' => 'Blocked sk-EPBLOCKLEAK',
        'version_hash' => 'vh1', 'comment_round' => 1, 'updated_at' => strtotime( '2026-12-22 16:30:00 UTC' ),
        'tokens' => [ [ 'token_hash' => 'EPAPPROVALTOKENHASH', 'reply_code_hash' => 'EPREPLYHASH', 'raw' => 'EPRAWTOKEN', 'raw_reply_code' => 'EPRAWREPLY' ] ],
        'token_hash' => 'EPAPPROVALTOKENHASH2', 'reply_code_hash' => 'EPREPLYHASH2', 'recipient' => 'approver@example.test', 'email_sent' => true,
    ];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_journalist_team_approval_posts'] = [ 3303 ];
    $GLOBALS['POST_META_STORE'][3303]['_presshub_research_orchestrator_usage'] = [ 'article_turns' => 7, 'round' => 2, 'round_turns' => 3, 'round_searches' => 2, 'extra_turns' => 1, 'cost_article_usd' => 0.42 ];
    $GLOBALS['OPTIONS_STORE']['presshub_ai_research_orchestrator_day_costs'] = [ '2026-12-21' => 0.5, '2026-12-22' => 1.25, '2026-12-23' => 9.99 ];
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
$masked_ep_token = PressHub_AI_Secret_Masker::mask_text( 'leaked ' . $EP_TOKEN . ' in text' );
ep_check( 'Secret masker masks ph_exp_ tokens in text', class_exists( 'PressHub_AI_Secret_Masker' ) && false === strpos( $masked_ep_token, $EP_TOKEN ) && false !== strpos( $masked_ep_token, '••••' ) && false !== strpos( $masked_ep_token, 'leaked ' ) && false !== strpos( $masked_ep_token, ' in text' ) );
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
], true, 'pull' );
ep_check(
    'UTC period converts to site timezone with seconds preserved',
    is_array( $conv ) && ( $conv['from_utc'] ?? '' ) === '2026-12-22 16:00:00' && ( $conv['to_utc'] ?? '' ) === '2026-12-22 17:30:45'
        && ( $conv['from_local_sql'] ?? '' ) === '2026-12-22 18:00:00' && ( $conv['to_local_sql'] ?? '' ) === '2026-12-22 19:30:45'
);
// Presets and include_content.
$min = $pre( array_merge( $EP_BODY_COMMON ) );
ep_check( 'Default preset minimal selects the five minimal parts only', is_array( $min ) && ( $min['parts'] ?? [] ) === [ 'app_log', 'token_log', 'audit_log', 'journalist_questions', 'research_costs' ] && false === ( $min['include_content'] ?? null ) );
$std = $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 'standard' ] ) );
$std_parts = is_array( $std ) ? ( $std['parts'] ?? [] ) : [];
ep_check( 'Standard preset selects the standard parts including pipeline_state and the four heavier research parts', is_array( $std ) && ! array_diff( [ 'app_log', 'token_log', 'audit_log', 'journalist_questions', 'research_costs', 'pipeline_state', 'generation_records', 'qa_reviews', 'post_details', 'settings', 'environment', 'research_tool_results', 'research_approval_rounds', 'research_comment_reports', 'journalist_history' ], $std_parts ) && ! in_array( 'prompt_templates', $std_parts, true ) && ! in_array( 'wp_debug_log', $std_parts, true ) && false === ( $std['include_content'] ?? null ) && array_key_exists( 'pipeline_state', (array) ( $std['counts'] ?? [] ) ) && 'ok' === ( $std['part_status']['pipeline_state'] ?? '' ) );
$full = $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 'full' ] ) );
$full_parts = is_array( $full ) ? ( $full['parts'] ?? [] ) : [];
ep_check( 'Full preset selects every part including the six research parts and include_content true', is_array( $full ) && ! array_diff( [ 'app_log', 'token_log', 'audit_log', 'generation_records', 'qa_reviews', 'wp_debug_log', 'prompt_templates', 'settings', 'environment', 'cron', 'social_state', 'post_details', 'research_tool_results', 'research_approval_rounds', 'research_comment_reports', 'journalist_history', 'journalist_questions', 'research_costs', 'research_day' ], $full_parts ) && true === ( $full['include_content'] ?? null ) );
$custom = $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'app_log', 'qa_reviews' ] ] ) );
ep_check( 'Custom preset selects exactly the listed parts', is_array( $custom ) && ( $custom['parts'] ?? [] ) === [ 'app_log', 'qa_reviews' ] && false === ( $custom['include_content'] ?? null ) );
$mini_content = $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 'minimal', 'include_content' => true ] ) );
ep_check( 'Explicit include_content true overrides minimal', is_array( $mini_content ) && true === ( $mini_content['include_content'] ?? null ) );
$full_nocontent = $pre( array_merge( $EP_BODY_COMMON, [ 'preset' => 'full', 'include_content' => false ] ) );
ep_check( 'Explicit include_content false overrides full', is_array( $full_nocontent ) && false === ( $full_nocontent['include_content'] ?? null ) );
$rd = $pre( array_merge( [ 'research_date' => '2026-12-22', 'preset' => 'minimal' ] ) );
ep_check(
    'research_date covers whole day in site timezone and expands its four parts',
    is_array( $rd ) && '2026-12-22 00:00:00' === ( PressHub_AI_Diagnostics_Export::parse_request( [ 'research_date' => '2026-12-22' ], true, 'pull' )['from_local_sql'] ?? '' )
        && '2026-12-22 23:59:59' === ( PressHub_AI_Diagnostics_Export::parse_request( [ 'research_date' => '2026-12-22' ], true, 'pull' )['to_local_sql'] ?? '' )
        && [] === array_diff( [ 'generation_records', 'post_details', 'qa_reviews', 'research_day', 'research_tool_results', 'research_approval_rounds', 'research_comment_reports', 'journalist_history', 'journalist_questions', 'research_costs' ], $rd['parts'] ?? [] )
        && in_array( 'app_log', $rd['parts'] ?? [], true )
);
ep_check( 'Preflight returns effective limits and availability fields', is_array( $full_nocontent ) && isset( $full_nocontent['limits']['max_span_days'], $full_nocontent['limits']['max_size_mb'], $full_nocontent['limits']['max_bytes'], $full_nocontent['counts'], $full_nocontent['part_status'] ) );

// =====================================================================
// 5. Trusted pull parameter + capability checks.
// =====================================================================
ep_reset();
$GLOBALS['POSTS_STORE'][3303] = [ 'ID' => 3303, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'EP', 'post_content' => 'x', 'post_excerpt' => '', 'post_date' => '2026-12-22 18:40:00', 'post_date_gmt' => '2026-12-22 16:40:00', 'post_modified' => '2026-12-22 18:50:00', 'post_modified_gmt' => '2026-12-22 16:50:00', 'post_author' => 1, 'post_password' => '' ];
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read' ];
$untrusted_direct = PressHub_AI_Diagnostics_Export::parse_request( array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'post_details' ], 'post_ids' => [ 3303 ] ] ), false, 'pull' );
ep_check( 'Untrusted post selection still requires edit_post', is_wp_error( $untrusted_direct ) && 'export_post_forbidden' === $untrusted_direct->get_error_code() );
$untrusted_flags = PressHub_AI_Diagnostics_Export::parse_request( array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'post_details' ], 'post_ids' => [ 3303 ], 'trusted_pull' => true, 'via' => 'export_pull' ] ), false, 'pull' );
ep_check( 'Body trusted_pull/via flags cannot bypass untrusted capability check', is_wp_error( $untrusted_flags ) && 'export_post_forbidden' !== $untrusted_flags->get_error_code() );
$trusted = PressHub_AI_Diagnostics_Export::parse_request( array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'post_details' ], 'post_ids' => [ 3303 ] ] ), true, 'pull' );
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
// A real second claim attempt during the first stream is refused and cannot stream.
ep_reset();
ep_set_token( $EP_TOKEN );
$GLOBALS['OPTIONS_STORE']['presshub_ai_export_pull_rate_limit_per_hour'] = 20;
$GLOBALS['EP_HEADERS'] = [];
$out_during = '';
$second_during = null;
ep_post( '/worker/export', ep_req( '/worker/export', $success_body, $H ), static function ( $chunk ) use ( &$out_during, &$second_during, $success_body, $H ) {
    $out_during .= $chunk;
    if ( null === $second_during ) {
        $second_during = ep_post( '/worker/export', ep_req( '/worker/export', $success_body, $H ) );
    }
} );
ep_check( 'Second claim attempt during a stream fails with 429 export_in_progress and streams nothing', ep_err( $second_during, 'export_in_progress', 429 ) && is_array( json_decode( $out_during, true ) ) && false === get_option( 'presshub_export_pull_lock', false ) && false === get_transient( 'presshub_export_pull_lock' ) );

// Option-backed lock: stale lock takeover and atomic failure path.
ep_reset();
ep_set_token( $EP_TOKEN );
$GLOBALS['OPTIONS_STORE']['presshub_ai_export_pull_rate_limit_per_hour'] = 20;
$GLOBALS['EP_HEADERS'] = [];
update_option( 'presshub_export_pull_lock', time() + 600, false );
$opt_locked = ep_post( '/worker/export', ep_req( '/worker/export', $success_body, $H ) );
ep_check( 'Option lock refuses while fresh without overwriting it', ep_err( $opt_locked, 'export_in_progress', 429 ) && (int) get_option( 'presshub_export_pull_lock', 0 ) > time() );
ep_reset();
ep_set_token( $EP_TOKEN );
$GLOBALS['OPTIONS_STORE']['presshub_ai_export_pull_rate_limit_per_hour'] = 20;
$GLOBALS['EP_HEADERS'] = [];
update_option( 'presshub_export_pull_lock', time() - ( 700 ), false );
$out_stale = '';
$stale_res = ep_post( '/worker/export', ep_req( '/worker/export', $success_body, $H ), static function ( $chunk ) use ( &$out_stale ) { $out_stale .= $chunk; } );
ep_check( 'Stale option lock is taken over once and released', is_array( json_decode( $out_stale, true ) ) && false === get_option( 'presshub_export_pull_lock', false ) );
// Atomic database path: INSERT IGNORE claim, conditional UPDATE takeover, DELETE release.
$real_wpdb = $GLOBALS['wpdb'];
$make_fake_lock_wpdb = static function ( string $held_value ) {
    return new class( $held_value ) {
        public $options = 'wp_options';
        public $insert_id = 0;
        public $queries = [];
        public $rows = [];
        public function __construct( string $held_value ) {
            if ( '' !== $held_value ) {
                $this->rows['presshub_export_pull_lock'] = $held_value;
            }
        }
        public function prepare( $query, ...$args ) {
            $i = 0;
            return preg_replace_callback( '/%[sd]/', function ( $m ) use ( $args, &$i ) {
                $v = $args[ $i++ ] ?? '';
                return '%s' === $m[0] ? "'" . addslashes( (string) $v ) . "'" : (string) (int) $v;
            }, (string) $query );
        }
        public function query( $sql ) {
            $this->queries[] = (string) $sql;
            if ( false !== stripos( $sql, 'INSERT IGNORE INTO `wp_options`' ) ) {
                if ( isset( $this->rows['presshub_export_pull_lock'] ) ) {
                    return 0;
                }
                if ( preg_match( "/VALUES \('([^']*)', '([^']*)'/", $sql, $m ) ) {
                    $this->rows[ $m[1] ] = $m[2];
                }
                return 1;
            }
            if ( 0 === stripos( $sql, 'UPDATE `wp_options`' ) ) {
                if ( preg_match( "/SET `option_value` = '([^']*)' WHERE `option_name` = '([^']*)' AND `option_value` = '([^']*)'/", $sql, $m ) ) {
                    if ( ( $this->rows[ $m[2] ] ?? null ) === $m[3] ) {
                        $this->rows[ $m[2] ] = $m[1];
                        return 1;
                    }
                }
                return 0;
            }
            if ( 0 === stripos( $sql, 'DELETE FROM `wp_options`' ) ) {
                if ( preg_match( "/WHERE `option_name` = '([^']*)' AND `option_value` = '([^']*)'/", $sql, $m ) ) {
                    if ( ( $this->rows[ $m[1] ] ?? null ) === $m[2] ) {
                        unset( $this->rows[ $m[1] ] );
                        return 1;
                    }
                    return 0;
                }
                if ( preg_match( "/WHERE `option_name` = '([^']*)'/", $sql, $m ) && isset( $this->rows[ $m[1] ] ) ) {
                    unset( $this->rows[ $m[1] ] );
                    return 1;
                }
                return 0;
            }
            return 1;
        }
        public function get_var( $sql ) {
            $this->queries[] = (string) $sql;
            if ( preg_match( "/SELECT `option_value` FROM `wp_options` WHERE `option_name` = '([^']*)'/", $sql, $m ) ) {
                return $this->rows[ $m[1] ] ?? null;
            }
            return null;
        }
        public function insert( $table, $data, $format = null ) {
            $this->insert_id = 1;
            return 1;
        }
    };
};
$fake_fresh = $make_fake_lock_wpdb( (string) time() );
$GLOBALS['wpdb'] = $fake_fresh;
$GLOBALS['EP_HEADERS'] = [];
$atomic_refused = ep_post( '/worker/export', ep_req( '/worker/export', $success_body, $H ) );
$GLOBALS['wpdb'] = $real_wpdb;
$atomic_refused_q = implode( "\n", $fake_fresh->queries );
ep_check( 'Atomic claim failure returns 429 export_in_progress without touching the held lock', ep_err( $atomic_refused, 'export_in_progress', 429 ) && false !== stripos( $atomic_refused_q, 'INSERT IGNORE' ) && false === stripos( $atomic_refused_q, 'UPDATE `wp_options`' ) && false === stripos( $atomic_refused_q, 'DELETE FROM `wp_options`' ) && isset( $fake_fresh->rows['presshub_export_pull_lock'] ) );
$fake_stale = $make_fake_lock_wpdb( (string) ( time() - 700 ) );
$GLOBALS['wpdb'] = $fake_stale;
$out_atomic = '';
$atomic_ok = ep_post( '/worker/export', ep_req( '/worker/export', $success_body, $H ), static function ( $chunk ) use ( &$out_atomic ) { $out_atomic .= $chunk; } );
$GLOBALS['wpdb'] = $real_wpdb;
$atomic_q = implode( "\n", $fake_stale->queries );
ep_check( 'Atomic stale-lock takeover uses conditional UPDATE and DELETE release', is_array( json_decode( $out_atomic, true ) ) && false !== stripos( $atomic_q, 'INSERT IGNORE' ) && false !== stripos( $atomic_q, 'UPDATE `wp_options`' ) && false !== stripos( $atomic_q, 'DELETE FROM `wp_options`' ) && ! isset( $fake_stale->rows['presshub_export_pull_lock'] ) );
// A claims, A's claim becomes stale, B takes over, A releases -> B's lock stays held and a third export gets 429.
ep_reset();
ep_set_token( $EP_TOKEN );
$GLOBALS['OPTIONS_STORE']['presshub_ai_export_pull_rate_limit_per_hour'] = 20;
$GLOBALS['EP_HEADERS'] = [];
$fake_owner = $make_fake_lock_wpdb( '' );
$GLOBALS['wpdb'] = $fake_owner;
$out_owner = '';
$seen_claims = [];
$claim_b = '';
$b_takeover_ok = false;
$owner_res = ep_post( '/worker/export', ep_req( '/worker/export', $success_body, $H ), static function ( $chunk ) use ( &$out_owner, &$seen_claims, &$claim_b, &$b_takeover_ok, $fake_owner ) {
    $out_owner .= $chunk;
    if ( empty( $seen_claims ) ) {
        $claim_a = (string) ( $fake_owner->rows['presshub_export_pull_lock'] ?? '' );
        $transient_a = get_transient( 'presshub_export_pull_lock' );
        // Age A's claim past the 10-minute TTL and let its transient expire (as in production).
        if ( preg_match( '/^\d+\|([a-f0-9]+)$/', $claim_a, $m ) ) {
            $fake_owner->rows['presshub_export_pull_lock'] = ( time() - 700 ) . '|' . $m[1];
        }
        delete_transient( 'presshub_export_pull_lock' );
        // B's real acquire_lock() code takes over the stale lock with a new unique owner token.
        $rm = new ReflectionMethod( 'PressHub_AI_Export_Pull_Controller', 'acquire_lock' );
        $rm->setAccessible( true );
        $claim_b = $rm->invoke( null );
        $b_takeover_ok = is_string( $claim_b ) && false !== strpos( $claim_b, '|' ) && ( $fake_owner->rows['presshub_export_pull_lock'] ?? null ) === $claim_b && get_transient( 'presshub_export_pull_lock' ) === $claim_b;
        $seen_claims = [ $claim_a, $transient_a, $claim_b ];
    }
} );
// A's finally has now run release_lock($claim_a); restore the real wpdb and verify B still owns the lock.
$GLOBALS['wpdb'] = $real_wpdb;
$owner_q = implode( "\n", $fake_owner->queries );
ep_check( 'Slow export release leaves the newer holder claim in place (option and transient)', is_array( json_decode( $out_owner, true ) ) && $b_takeover_ok && 3 === count( $seen_claims ) && preg_match( '/^\d+\|[a-f0-9]+$/', (string) $seen_claims[0] ) && $seen_claims[0] === $seen_claims[1] && $seen_claims[0] !== $seen_claims[2] && false !== strpos( $owner_q, "AND `option_value` = '" . $seen_claims[0] . "'" ) && ( $fake_owner->rows['presshub_export_pull_lock'] ?? null ) === $seen_claims[2] && get_transient( 'presshub_export_pull_lock' ) === $seen_claims[2] );
$GLOBALS['wpdb'] = $fake_owner;
$third_blocked = ep_post( '/worker/export', ep_req( '/worker/export', $success_body, $H ) );
$GLOBALS['wpdb'] = $real_wpdb;
ep_check( 'Third export while B still holds the takeover lock gets 429 export_in_progress', ep_err( $third_blocked, 'export_in_progress', 429 ) && ( $fake_owner->rows['presshub_export_pull_lock'] ?? null ) === $seen_claims[2] && get_transient( 'presshub_export_pull_lock' ) === $seen_claims[2] );
delete_transient( 'presshub_export_pull_lock' );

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
$secrets = [ 'sk-EPAPPLEAK', 'sk-EPGENLEAK', 'sk-EPGENLEAK2', 'EPBearerLeak12345', 'EPCONFIGPASS', 'sk-EPTOKENLEAK', 'sk-EPAUDITLEAK', 'sk-EPQALEAK', 'EPQAPASS', 'sk-EPSOCIALLEAK', 'sk-EPSOCIALCOPY', 'EPCOOKIE', 'sk-EPMETALEAK', 'SHOULDNOTEXPORTEP', 'sk-EPPOSTLEAK', 'sk-EPPROMPTLEAK', 'EPCRONSECRET', 'sk-EPDEBUGLEAK', 'EPDEBUGBPASS', 'ep-worker-fake-secret-123456', $EP_TOKEN,
    'sk-EPDRAFTLEAK', 'sk-EPHISTORYDATA', 'sk-EPREPORTCONTENTLEAK', 'sk-EPREPORTLEAK', 'sk-EPREASONLEAK', 'sk-EPNOTELAK',
    'EPLINKSECRET1234567890ABCDEFGHIJKLMN', 'EPFORMSECRET2', 'EPEMAILTOKENHASH', 'EPEMAILRAWTOKEN', 'EPEMAILREPLYHASH', 'EPEMAILRAWREPLY',
    'EPLINK2SECRET1234567890ABCDEFGHIJ', 'EPCUSTOMSECRET1234567890ABCDEFGHIJ', 'EPFORMSECRET', 'EPREPLYCODESECRET',
    'EPANSWERTOKENHASH', 'EPANSWERREPLYHASH', 'sk-EPANSWERLEAK', 'EPAPPROVALTOKENHASH', 'EPAPPROVALTOKENHASH2', 'EPREPLYHASH', 'EPREPLYHASH2',
    'EPRAWTOKEN', 'EPRAWREPLY', 'sk-EPCOMMENTLEAK', 'sk-EPERRORLEAK', 'sk-EPBLOCKLEAK',
    'sk-EPTOOLSUMMARYLEAK', 'sk-EPTOOLPAYLOADLEAK', 'sk-EPQUESTIONLEAK', 'sk-EPQREASONLEAK', 'sk-EPEVIDENCELEAK',
    'sk-EPANSWERLEAK2', 'sk-EPCONTRIBLEAK', 'EPQREPLYHASHLEAK' ];
$leaked = [];
foreach ( $secrets as $s ) {
    if ( false !== strpos( $out_full, $s ) ) {
        $leaked[] = $s;
    }
}
ep_check( 'Fake secrets and tokens never appear in streamed bytes: ' . implode( ',', $leaked ), [] === $leaked );
ep_check( 'Full export audit has via, export_id, preset and include_content; no secrets', count( ep_audit_rows( 'logs_exported' ) ) >= 1 && false === strpos( json_encode( ep_audit_rows( 'logs_exported' ) ), 'sk-' ) && false === strpos( json_encode( ep_audit_rows( 'logs_exported' ) ), $EP_TOKEN ) );
// Research debugging parts present with expected content and period/post filters.
$pff = is_array( $data_ff ) ? ( $data_ff['parts'] ?? [] ) : [];
$tool_items = $pff['research_tool_results']['items'] ?? [];
ep_check( 'research_tool_results exports in-period decoded payload only', 1 === count( $tool_items ) && 'result:3303:1:1:1' === ( $tool_items[0]['result_id'] ?? '' ) && is_array( $tool_items[0]['payload'] ?? null ) && 'sk-EPTOOLPAYLOADLEAK' !== ( $tool_items[0]['payload']['query'] ?? '' ) && false === strpos( json_encode( $tool_items ), 'OUTOFPROFILE' ) && 30 === (int) ( $pff['research_tool_results']['availability']['retention_days'] ?? 0 ) );
ep_check( 'research_tool_results rows carry ISO-8601 UTC timestamp_utc', ( $tool_items[0]['timestamp_utc'] ?? '' ) === '2026-12-22T16:30:00Z' );
$round_items = $pff['research_approval_rounds']['items'] ?? [];
$round0 = $round_items[0] ?? [];
ep_check( 'research_approval_rounds exports safe approval state and approval email/answer rows', 1 === count( $round_items ) && 3303 === (int) ( $round0['post_id'] ?? 0 ) && 2 === (int) ( $round0['round'] ?? 0 ) && 'comments_open' === ( $round0['approval_state'] ?? '' ) && ! isset( $round0['tokens'] ) && ! isset( $round0['token_hash'] ) && ! isset( $round0['reply_code_hash'] ) && 2 === count( $round0['history'] ?? [] ) && in_array( 'approval_email', array_column( $round0['history'] ?? [], 'kind' ), true ) && in_array( 'approval_answer', array_column( $round0['history'] ?? [], 'kind' ), true ) );
$report_items = $pff['research_comment_reports']['items'] ?? [];
ep_check( 'research_comment_reports exports per-comment reports with outcome/note', 1 === count( $report_items ) && 'c1' === ( $report_items[0]['comment_id'] ?? '' ) && 'done_in_part' === ( $report_items[0]['status'] ?? '' ) && 'awaiting_approval' === ( $report_items[0]['outcome'] ?? '' ) && false !== strpos( (string) ( $report_items[0]['text'] ?? '' ), 'Fix' ) );
ep_check( 'research_comment_reports rows carry ISO-8601 UTC timestamp_utc', ( $report_items[0]['timestamp_utc'] ?? '' ) === '2026-12-22T16:25:00Z' );
$hist_items = $pff['journalist_history']['rows'] ?? [];
$hist_ids = array_map( 'intval', array_column( $hist_items, 'id' ) );
ep_check( 'journalist_history exports in-period rows with decoded data and no out-of-period row', [ 201, 202, 203, 204 ] === $hist_ids && ! in_array( 205, $hist_ids, true ) && is_array( $hist_items[0]['data'] ?? null ) && ! isset( $hist_items[0]['data_json'] ) && 7 === (int) ( $pff['journalist_history']['availability']['retention_days'] ?? 0 ) );
$all_hist_have_status_summary = true;
foreach ( $hist_items as $h ) {
    if ( '' === (string) ( $h['status'] ?? '' ) || '' === (string) ( $h['summary'] ?? '' ) ) {
        $all_hist_have_status_summary = false;
    }
}
ep_check( 'journalist_history rows include ISO-8601 UTC timestamp_utc, non-empty status and concise summary', $all_hist_have_status_summary && ( $hist_items[0]['timestamp_utc'] ?? '' ) === '2026-12-22T16:20:00Z' && ( $hist_items[0]['status'] ?? '' ) === 'draft' && ( $hist_items[1]['status'] ?? '' ) === 'comments_open' && ( $hist_items[1]['summary'] ?? '' ) === 'Approval round comment report' && ( $hist_items[3]['status'] ?? '' ) === 'approved' && ( $hist_items[3]['summary'] ?? '' ) === 'Approved' && ( $hist_items[1]['timestamp_utc'] ?? '' ) === '2026-12-22T16:25:00Z' );
ep_check( 'app_log multiline continuation is attached in the pull export without an unparsed cut', ( $pff['app_log']['entries'][0]['continuation_lines'][0] ?? '' ) === 'stack frame continuation' && ( $pff['app_log']['entries'][0]['timestamp_utc'] ?? '' ) === '2026-12-22T16:30:00Z' && empty( $pff['app_log']['cuts'] ?? [] ) );
$q_items = $pff['journalist_questions']['rows'] ?? [];
ep_check( 'journalist_questions exports decoded choices/state and hides reply_code_hash', 1 === count( $q_items ) && 301 === (int) ( $q_items[0]['id'] ?? 0 ) && is_array( $q_items[0]['choices'] ?? null ) && is_array( $q_items[0]['state'] ?? null ) && is_array( $q_items[0]['contributions'] ?? null ) && ! isset( $q_items[0]['reply_code_hash'] ) );
$cost_items = $pff['research_costs']['items'] ?? [];
$cost_kinds = array_column( $cost_items, 'kind' );
$cost_article = array_values( array_filter( $cost_items, static function ( $i ) { return ( $i['kind'] ?? '' ) === 'article_usage' && 3303 === (int) ( $i['post_id'] ?? 0 ); } ) );
$cost_days = array_values( array_filter( $cost_items, static function ( $i ) { return ( $i['kind'] ?? '' ) === 'day_ledger'; } ) );
$cost_limits = array_values( array_filter( $cost_items, static function ( $i ) { return ( $i['kind'] ?? '' ) === 'limits'; } ) );
ep_check( 'research_costs exports article usage, in-period day ledger and limits snapshot', ! empty( $cost_article ) && 7 === (int) ( $cost_article[0]['article_turns'] ?? 0 ) && (float) ( $cost_article[0]['cost_article_usd'] ?? 0 ) === 0.42 && 1 === count( $cost_days ) && '2026-12-22' === ( $cost_days[0]['date'] ?? '' ) && (float) ( $cost_days[0]['cost_day_usd'] ?? 0 ) === 1.25 && 1 === count( $cost_limits ) && isset( $cost_limits[0]['limits']['max_turns_per_article'], $cost_limits[0]['limits']['round_max_searches'] ) && 30 === (int) ( $pff['research_costs']['availability']['ledger_days'] ?? 0 ) );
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

// =====================================================================
// 8. Research date expands the six research parts and narrows to that day.
// =====================================================================
$upload = ep_seed_full();
ep_set_token( $EP_TOKEN );
$GLOBALS['EP_HEADERS'] = [];
$wpdb->tables['wp_presshub_ai_audit_logs'] = [];
$GLOBALS['POSTS_STORE'][3400] = [
    'ID' => 3400, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Other day',
    'post_content' => 'Other day body', 'post_excerpt' => '', 'post_date' => '2026-12-23 10:00:00',
    'post_date_gmt' => '2026-12-23 08:00:00', 'post_modified' => '2026-12-23 10:00:00', 'post_modified_gmt' => '2026-12-23 08:00:00',
    'post_author' => 1, 'post_password' => '',
];
update_post_meta( 3400, '_presshub_research_article_date', '2026-12-23' );
update_post_meta( 3400, '_presshub_research_orchestrator_usage', [ 'article_turns' => 2, 'round' => 1, 'round_turns' => 1, 'round_searches' => 0, 'extra_turns' => 0, 'cost_article_usd' => 1.0 ] );
$GLOBALS['POST_META_STORE'][3400]['_presshub_journalist_team_approval'] = [
    'round' => 1, 'approval_state' => 'awaiting_approval', 'approver_ids' => [ 9 ], 'updated_at' => strtotime( '2026-12-22 16:40:00 UTC' ),
    'version_hash' => 'vh2', 'history_note' => 'OTHERDAYAPPROVAL',
];
$GLOBALS['OPTIONS_STORE']['presshub_ai_journalist_team_approval_posts'] = [ 3303, 3400 ];
$wpdb->tables['wp_presshub_journalist_team_history'][] = [
    'id' => 206, 'output_type' => 'research_article', 'work_key' => '2026-12-23:other', 'post_id' => 3400,
    'date' => '2026-12-23', 'edition' => 'morning', 'topic_key' => 'other', 'story_key' => 'other', 'round' => 1,
    'kind' => 'version', 'version_no' => 1, 'approval_state' => 'draft', 'author_type' => 'ai_role', 'user_id' => 0,
    'role' => 'writer', 'provider' => 'gemini', 'model' => 'gemini-flash', 'prompt_version' => 'v1',
    'generation_record_id' => 0, 'title' => 'Other day draft', 'content' => 'OTHERDAYHISTORY', 'data' => '{}',
    'created_at' => '2026-12-22 16:40:00',
];
$wpdb->tables['wp_presshub_journalist_team_questions'][] = [
    'id' => 302, 'post_id' => 3400, 'work_key' => '2026-12-23:other', 'date' => '2026-12-23', 'topic_key' => 'other',
    'question' => 'OTHERDAYQUESTION', 'reason' => 'r', 'blocking' => 1, 'choices' => '[]', 'evidence_summary' => '',
    'source_links' => '[]', 'draft_version' => 1, 'status' => 'pending', 'answer' => '', 'decline_reason' => '',
    'answered_by' => 0, 'answered_at' => 0, 'expires_at' => 0, 'state' => '{}', 'contributions' => '[]',
    'late_answer' => '', 'late_by' => 0, 'late_at' => 0, 'email_sent' => 0, 'email_error' => '',
    'reply_code_hash' => '', 'message_id' => '', 'reply_user_id' => 0, 'reply_user_is_approver' => 0, 'reply_used_at' => 0,
    'answered_via' => '', 'run_action' => '', 'created_at' => strtotime( '2026-12-22 16:40:00 UTC' ), 'updated_at' => strtotime( '2026-12-22 16:40:00 UTC' ),
];
$wpdb->tables['wp_presshub_research_orchestrator_results'][] = [
    'id' => 3, 'result_id' => 'result:3400:1:1:1', 'post_id' => 3400, 'round' => 1, 'turn' => 1,
    'tool' => 'web_search', 'summary' => 'OTHERDAYTOOL', 'payload' => '{"x":"OTHERDAYPAYLOAD"}', 'created_at' => '2026-12-22 16:40:00',
];
$GLOBALS['GET_POSTS_RESULT'] = [ 3303, 3400 ];
$out_rd = '';
$body_rd = [ 'research_date' => '2026-12-22', 'preset' => 'custom', 'parts' => [ 'research_tool_results', 'research_approval_rounds', 'research_comment_reports', 'journalist_history', 'journalist_questions', 'research_costs' ] ];
$pre_rd = ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $body_rd, $H ) );
ep_check( 'Preflight counts and availability cover the six research parts', is_array( $pre_rd ) && isset( $pre_rd['counts']['research_tool_results'], $pre_rd['counts']['research_approval_rounds'], $pre_rd['counts']['research_comment_reports'], $pre_rd['counts']['journalist_history'], $pre_rd['counts']['journalist_questions'], $pre_rd['counts']['research_costs'] ) && 30 === (int) ( $pre_rd['availability']['research_tool_results']['retention_days'] ?? 0 ) && 7 === (int) ( $pre_rd['availability']['journalist_history']['retention_days'] ?? 0 ) && 30 === (int) ( $pre_rd['availability']['research_costs']['ledger_days'] ?? 0 ) );
ep_post( '/worker/export', ep_req( '/worker/export', $body_rd, $H ), static function ( $chunk ) use ( &$out_rd ) { $out_rd .= $chunk; } );
$data_rd = json_decode( $out_rd, true );
$p_rd = is_array( $data_rd ) ? ( $data_rd['parts'] ?? [] ) : [];
$rd_tool_ids = array_map( 'intval', array_column( $p_rd['research_tool_results']['items'] ?? [], 'post_id' ) );
$rd_round_ids = array_map( 'intval', array_column( $p_rd['research_approval_rounds']['items'] ?? [], 'post_id' ) );
$rd_hist_ids = array_map( 'intval', array_column( $p_rd['journalist_history']['rows'] ?? [], 'id' ) );
$rd_q_ids = array_map( 'intval', array_column( $p_rd['journalist_questions']['rows'] ?? [], 'id' ) );
$rd_cost_posts = array_map( 'intval', array_column( array_filter( $p_rd['research_costs']['items'] ?? [], static function ( $i ) { return ( $i['kind'] ?? '' ) === 'article_usage'; } ), 'post_id' ) );
$rd_days = array_column( array_filter( $p_rd['research_costs']['items'] ?? [], static function ( $i ) { return ( $i['kind'] ?? '' ) === 'day_ledger'; } ), 'date' );
$pre_rd_counts_match = is_array( $pre_rd ) && is_array( $p_rd );
if ( $pre_rd_counts_match ) {
    foreach ( [ 'research_tool_results', 'research_approval_rounds', 'research_comment_reports', 'journalist_history', 'journalist_questions', 'research_costs' ] as $rp ) {
        $stream_count = 'journalist_history' === $rp || 'journalist_questions' === $rp ? count( $p_rd[ $rp ]['rows'] ?? [] ) : count( $p_rd[ $rp ]['items'] ?? [] );
        if ( (int) ( $pre_rd['counts'][ $rp ] ?? -1 ) !== $stream_count ) {
            $pre_rd_counts_match = false;
        }
    }
}
ep_check( 'Preflight research counts match streamed items/rows with research_date and post filters', $pre_rd_counts_match );
ep_check( 'research_date narrows all six research parts to that day and posts', is_array( $data_rd ) && [] === array_diff( $rd_tool_ids, [ 3303 ] ) && ! in_array( 3400, $rd_tool_ids, true ) && [ 3303 ] === $rd_round_ids && ! in_array( 3400, $rd_round_ids, true ) && ! in_array( 206, $rd_hist_ids, true ) && ! in_array( 302, $rd_q_ids, true ) && [ 3303 ] === $rd_cost_posts && [ '2026-12-22' ] === array_values( $rd_days ) && false === strpos( $out_rd, 'OTHERDAYHISTORY' ) && false === strpos( $out_rd, 'OTHERDAYQUESTION' ) && false === strpos( $out_rd, 'OTHERDAYTOOL' ) && false === strpos( $out_rd, 'OTHERDAYAPPROVAL' ) );
ep_cleanup( $upload );

// =====================================================================
// 9. Approval-link token masking and post_password exclusion.
// =====================================================================
$upload = ep_seed_full();
ep_set_token( $EP_TOKEN );
$wpdb->tables['wp_presshub_ai_audit_logs'] = [];
$out_links = '';
ep_post( '/worker/export', ep_req( '/worker/export', array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'journalist_history', 'research_approval_rounds' ], 'post_ids' => [ 3303 ], 'include_content' => true ] ), $H ), static function ( $chunk ) use ( &$out_links ) { $out_links .= $chunk; } );
$link_secrets = [ 'EPLINKSECRET1234567890ABCDEFGHIJKLMN', 'EPLINK2SECRET1234567890ABCDEFGHIJ', 'EPCUSTOMSECRET1234567890ABCDEFGHIJ', 'EPFORMSECRET', 'EPFORMSECRET2', 'EPREPLYCODESECRET', 'EPEMAILTOKENHASH', 'EPEMAILRAWTOKEN', 'EPEMAILREPLYHASH', 'EPEMAILRAWREPLY', 'EPANSWERTOKENHASH', 'EPANSWERREPLYHASH', 'EPAPPROVALTOKENHASH', 'EPAPPROVALTOKENHASH2', 'EPREPLYHASH', 'EPREPLYHASH2', 'EPRAWTOKEN', 'EPRAWREPLY' ];
$link_leaks = [];
foreach ( $link_secrets as $ls ) {
    if ( false !== strpos( $out_links, $ls ) ) {
        $link_leaks[] = $ls;
    }
}
$data_links = json_decode( $out_links, true );
$link_round = is_array( $data_links ) ? ( $data_links['parts']['research_approval_rounds']['items'][0] ?? [] ) : [];
ep_check( 'Approval-link tokens, raw reply codes and approval hashes are masked/removed: ' . implode( ',', $link_leaks ), [] === $link_leaks && false !== strpos( $out_links, '••••' ) && ! isset( $link_round['tokens'] ) && isset( $link_round['round'], $link_round['approver_ids'] ) );
// post_password excludes journalist_history draft content (and research tool payloads).
$GLOBALS['POSTS_STORE'][3303]['post_password'] = 'HISTORYPASSWORD';
$GLOBALS['POSTS_STORE'][3303]['post_content'] = 'PROTECTEDHISTORYCONTENT';
$out_pw2 = '';
ep_post( '/worker/export', ep_req( '/worker/export', array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'journalist_history', 'research_tool_results' ], 'post_ids' => [ 3303 ], 'include_content' => true ] ), $H ), static function ( $chunk ) use ( &$out_pw2 ) { $out_pw2 .= $chunk; } );
$data_pw2 = json_decode( $out_pw2, true );
$pw_hist = is_array( $data_pw2 ) ? ( $data_pw2['parts']['journalist_history']['rows'][0] ?? [] ) : [];
$pw_tool = is_array( $data_pw2 ) ? ( $data_pw2['parts']['research_tool_results']['items'][0] ?? [] ) : [];
$pw_problems = is_array( $data_pw2 ) ? array_column( $data_pw2['problems'] ?? [], 'code' ) : [];
ep_check( 'post_password omits journalist_history draft content and summary with a recorded problem', false === strpos( $out_pw2, 'Draft content' ) && false === strpos( $out_pw2, 'HISTORYPASSWORD' ) && array_key_exists( 'content', $pw_hist ) && null === $pw_hist['content'] && array_key_exists( 'summary', $pw_hist ) && null === $pw_hist['summary'] && 'post_password' === ( $pw_hist['content_omitted'] ?? '' ) && in_array( 'post_password_protected', $pw_problems, true ) );
ep_check( 'post_password omits research_tool_results payload too', false === strpos( $out_pw2, 'sk-EPTOOLPAYLOADLEAK' ) && ! is_array( $pw_tool['payload'] ?? null ) && '' !== (string) ( $pw_tool['payload_omitted'] ?? '' ) );
$pre_pw = ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'journalist_history', 'research_tool_results' ], 'post_ids' => [ 3303 ] ] ), $H ) );
$pre_pw_problem_codes = is_array( $pre_pw ) ? array_column( $pre_pw['problems'] ?? [], 'code' ) : [];
ep_check( 'Preflight marks password-protected research parts partial with recorded problems', is_array( $pre_pw ) && 'partial' === ( $pre_pw['part_status']['journalist_history'] ?? '' ) && 'partial' === ( $pre_pw['part_status']['research_tool_results'] ?? '' ) && in_array( 'post_password_protected', $pre_pw_problem_codes, true ) );
$GLOBALS['POSTS_STORE'][3303]['post_password'] = '';
$GLOBALS['POSTS_STORE'][3303]['post_content'] = '<p>Body sk-EPPOSTLEAK</p>';
$out_nopw = '';
ep_post( '/worker/export', ep_req( '/worker/export', array_merge( $EP_BODY_COMMON, [ 'preset' => 'custom', 'parts' => [ 'journalist_history' ], 'post_ids' => [ 3303 ] ] ), $H ), static function ( $chunk ) use ( &$out_nopw ) { $out_nopw .= $chunk; } );
$data_nopw = json_decode( $out_nopw, true );
ep_check( 'Unprotected draft content is exported in journalist_history', false !== strpos( $out_nopw, 'Draft content' ) && is_array( $data_nopw ) && false !== strpos( (string) ( $data_nopw['parts']['journalist_history']['rows'][0]['content'] ?? '' ), 'Draft content' ) );
ep_cleanup( $upload );

// =====================================================================
// 10. Browser card controls and browser/pull parity.
// =====================================================================
ep_reset();
ob_start();
PressHub_AI_Diagnostics_Export::render_card();
$card_ep = (string) ob_get_clean();
$control_checks = [
    'name="preset"' => false !== strpos( $card_ep, 'name="preset"' ),
    'preset options' => false !== strpos( $card_ep, 'value="minimal"' ) && false !== strpos( $card_ep, 'value="standard"' ) && false !== strpos( $card_ep, 'value="full"' ) && false !== strpos( $card_ep, 'value="custom"' ),
    'include_content' => false !== strpos( $card_ep, 'name="include_content"' ),
    'include_content tri-state default' => false !== strpos( $card_ep, '<select id="presshub-export-include-content" name="include_content">' ) && false !== strpos( $card_ep, '<option value="" selected="selected">' ) && false === strpos( $card_ep, 'name="include_content_override"' ),
    'part checkboxes carry preset map' => false !== strpos( $card_ep, 'data-presets="minimal standard full"' ) && false !== strpos( $card_ep, 'data-presets="full"' ),
    'include_posts_in_range' => false !== strpos( $card_ep, 'name="include_posts_in_range"' ),
    'post_types' => false !== strpos( $card_ep, 'name="post_types[]"' ),
    'meta_keys' => false !== strpos( $card_ep, 'name="meta_keys"' ),
    'max_mb' => false !== strpos( $card_ep, 'name="max_mb"' ),
    'six research part checkboxes' => false !== strpos( $card_ep, 'name="parts[research_tool_results]"' ) && false !== strpos( $card_ep, 'name="parts[research_approval_rounds]"' ) && false !== strpos( $card_ep, 'name="parts[research_comment_reports]"' ) && false !== strpos( $card_ep, 'name="parts[journalist_history]"' ) && false !== strpos( $card_ep, 'name="parts[journalist_questions]"' ) && false !== strpos( $card_ep, 'name="parts[research_costs]"' ),
    'pipeline_state checkbox' => false !== strpos( $card_ep, 'name="parts[pipeline_state]"' ),
    'no inline style' => false === strpos( $card_ep, 'style=' ),
];
foreach ( $control_checks as $label => $ok ) {
    ep_check( 'Browser card has ' . $label, $ok );
}
$admin_js_ep = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin.js' );
ep_check( 'Admin JS syncs export preset with include_content tri-state default and part checkboxes', false !== strpos( $admin_js_ep, 'function syncExportPresetCard()' ) && false !== strpos( $admin_js_ep, '$form.find(\'#presshub-export-include-content\').val(\'\')' ) && false !== strpos( $admin_js_ep, 'data-presets' ) && false !== strpos( $admin_js_ep, "'#presshub-export-preset'" ) );

// Parity: same fixtures through the browser card handler and the pull controller.
$run_parity_case = static function ( string $label, array $browser_raw, array $pull_body, $EP_TOKEN, array $H ) {
    global $wpdb;
    $upload = ep_seed_full();
    ep_set_token( $EP_TOKEN );
    $GLOBALS['EP_HEADERS'] = [];
    $wpdb->tables['wp_presshub_ai_audit_logs'] = [];
    $browser_raw = array_merge( [ 'from_local' => '2026-12-22T18:00', 'to_local' => '2026-12-22T19:00', 'research_date' => '', 'post_id' => '', 'include_posts_in_range' => '0', 'post_types' => [ 'post' ], 'meta_keys' => '', 'max_mb' => '', 'confirm' => '1' ], $browser_raw );
    $pull_body = array_merge( [ 'from' => '2026-12-22T16:00:00Z', 'to' => '2026-12-22T17:00:00Z' ], $pull_body );
    $browser_req = PressHub_AI_Diagnostics_Export::parse_request( $browser_raw, false, 'browser' );
    $pull_req = PressHub_AI_Diagnostics_Export::parse_request( $pull_body, true, 'pull' );
    $req_ok = is_array( $browser_req ) && is_array( $pull_req );
    $same_req = false;
    if ( $req_ok ) {
        $rb = $browser_req;
        $rp = $pull_req;
        $rb['export_id'] = $rp['export_id'] = 'x';
        $rb['via'] = $rp['via'] = 'x';
        unset( $rb['confirm'], $rp['confirm'] );
        $same_req = $rb === $rp;
    }
    $browser_plan = $req_ok ? PressHub_AI_Diagnostics_Export::preflight( $browser_req, false ) : [];
    $browser_summary = $req_ok && method_exists( 'PressHub_AI_Diagnostics_Export', 'preflight_summary' ) ? PressHub_AI_Diagnostics_Export::preflight_summary( $browser_req, $browser_plan ) : [];
    $pull_pre = ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $pull_body, $H ) );
    $norm_pre = static function ( $row ) {
        if ( ! is_array( $row ) ) {
            return $row;
        }
        foreach ( [ 'export_id', 'via' ] as $k ) {
            if ( array_key_exists( $k, $row ) ) {
                $row[ $k ] = 'NORMALISED';
            }
        }
        return $row;
    };
    $pre_ok = is_array( $pull_pre ) && $norm_pre( $browser_summary ) === $norm_pre( $pull_pre );
    $out_pull = '';
    ep_post( '/worker/export', ep_req( '/worker/export', $pull_body, $H ), static function ( $chunk ) use ( &$out_pull ) { $out_pull .= $chunk; } );
    $out_browser = '';
    $has_emit_seam = method_exists( 'PressHub_AI_Diagnostics_Export', 'set_emit_override' );
    if ( $has_emit_seam ) {
        PressHub_AI_Diagnostics_Export::set_emit_override( static function ( $chunk ) use ( &$out_browser ) { $out_browser .= $chunk; } );
    }
    $GLOBALS['NONCE_VALID'] = true;
    $_POST = array_merge( $browser_raw, [ 'action' => PressHub_AI_Diagnostics_Export::ACTION, '_wpnonce' => 'valid' ] );
    $_REQUEST = $_POST;
    try {
        PressHub_AI_Diagnostics_Export::handle_export();
    } catch ( Throwable $t ) {
        $out_browser .= '';
    }
    $_POST = [];
    $_REQUEST = [];
    if ( $has_emit_seam ) {
        PressHub_AI_Diagnostics_Export::set_emit_override( null );
    }
    $data_pull = json_decode( $out_pull, true );
    $data_browser = json_decode( $out_browser, true );
    $norm_stream = static function ( $value ) use ( &$norm_stream ) {
        if ( ! is_array( $value ) ) {
            return $value;
        }
        $out = [];
        foreach ( $value as $k => $v ) {
            if ( in_array( (string) $k, [ 'generated_at', 'export_id', 'via' ], true ) ) {
                $out[ $k ] = 'NORMALISED';
            } else {
                $out[ $k ] = $norm_stream( $v );
            }
        }
        return $out;
    };
    $stream_ok = is_array( $data_browser ) && is_array( $data_pull ) && $norm_stream( $data_browser ) === $norm_stream( $data_pull );
    ep_cleanup( $upload );
    return [ 'req' => $browser_req, 'data_browser' => $data_browser, 'data_pull' => $data_pull, 'same_req' => $same_req, 'pre_ok' => $pre_ok, 'stream_ok' => $stream_ok ];
};
$minimal_parts_map = [];
foreach ( PressHub_AI_Diagnostics_Export::preset_parts( 'minimal' ) as $mp ) {
    $minimal_parts_map[ $mp ] = '1';
}
$parity_cases = [
    'minimal untouched default controls' => [
        [ 'preset' => 'minimal', 'include_content' => '', 'parts' => $minimal_parts_map ],
        [ 'preset' => 'minimal' ],
    ],
    'standard untouched default controls' => [
        [ 'preset' => 'standard', 'include_content' => '', 'parts' => $minimal_parts_map ],
        [ 'preset' => 'standard' ],
    ],
    'full untouched default controls' => [
        [ 'preset' => 'full', 'include_content' => '', 'parts' => $minimal_parts_map ],
        [ 'preset' => 'full' ],
    ],
    'standard with explicit post/meta/max controls' => [
        [ 'preset' => 'standard', 'include_content' => '0', 'post_id' => '3303', 'meta_keys' => "_ep_extra\n_secret_not_presshub", 'max_mb' => '5' ],
        [ 'preset' => 'standard', 'include_content' => false, 'post_ids' => [ 3303 ], 'meta_keys' => [ '_ep_extra', '_secret_not_presshub' ], 'max_mb' => 5 ],
    ],
    'full with explicit include_content false override' => [
        [ 'preset' => 'full', 'include_content' => '0', 'parts' => PressHub_AI_Diagnostics_Export::preset_parts( 'full' ) ],
        [ 'preset' => 'full', 'include_content' => false ],
    ],
    'minimal with explicit include_content true override' => [
        [ 'preset' => 'minimal', 'include_content' => '1', 'parts' => $minimal_parts_map ],
        [ 'preset' => 'minimal', 'include_content' => true ],
    ],
];
foreach ( $parity_cases as $case_label => $case ) {
    $par = $run_parity_case( $case_label, $case[0], $case[1], $EP_TOKEN, $H );
    ep_check( "Browser form normalises to the same request as the pull body ({$case_label})", $par['same_req'] );
    ep_check( "Browser and pull preflight results match after normalising export_id/via ({$case_label})", $par['pre_ok'] );
    ep_check( "Browser and pull streamed JSON are identical after normalising generated_at/export_id/via ({$case_label})", $par['stream_ok'] );
    $expected_ic = 'full untouched default controls' === $case_label || 'minimal with explicit include_content true override' === $case_label;
    if ( 'full with explicit include_content false override' === $case_label ) {
        $expected_ic = false;
    }
    ep_check( "Browser and pull manifest include_content agrees for {$case_label}", is_array( $par['data_browser'] ) && $expected_ic === (bool) ( $par['data_browser']['manifest']['include_content'] ?? ! $expected_ic ) && ( $par['data_browser']['manifest']['include_content'] ?? null ) === ( $par['data_pull']['manifest']['include_content'] ?? null ) );
    if ( 'standard with explicit post/meta/max controls' === $case_label ) {
        ep_check( 'Browser export manifest carries export_id, via browser, preset and include_content', is_array( $par['data_browser'] ) && is_array( $par['data_pull'] ) && 1 === preg_match( '/^[a-z0-9-]+$/', (string) ( $par['data_browser']['manifest']['export_id'] ?? '' ) ) && 'browser' === ( $par['data_browser']['manifest']['via'] ?? '' ) && 'standard' === ( $par['data_browser']['manifest']['preset'] ?? '' ) && false === ( $par['data_browser']['manifest']['include_content'] ?? null ) && [] === array_values( array_diff( array_keys( $par['data_browser']['parts'] ?? [] ), array_keys( $par['data_pull']['parts'] ?? [] ) ) ) );
        ep_check( 'Browser explicit post/meta/max controls reach the normalised request', is_array( $par['req'] ) && ( $par['req']['post_ids'] ?? [] ) === [ 3303 ] && ( $par['req']['meta_keys'] ?? [] ) === [ '_ep_extra', '_secret_not_presshub' ] && ( $par['req']['max_size_mb'] ?? 0 ) === 5 && ( $par['req']['via'] ?? '' ) === 'browser' );
    }
}

// =====================================================================
// 12. #600: multi-day standard preflight stays lightweight and fails structured.
// =====================================================================
$upload = ep_seed_full();
ep_set_token( $EP_TOKEN );
$GLOBALS['EP_HEADERS'] = [];
$wpdb->tables['wp_presshub_ai_audit_logs'] = [];
for ( $i = 0; $i < 205; $i++ ) {
    $created = gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-20 17:00:00 UTC' ) + $i * 300 );
    $wpdb->tables['wp_presshub_research_orchestrator_results'][] = [
        'id' => 1000 + $i, 'result_id' => 'result:3303:2:' . $i . ':1', 'post_id' => 3303, 'round' => 2, 'turn' => $i,
        'tool' => 'web_search', 'summary' => 'Multi-day tool ' . $i,
        'payload' => json_encode( [ 'query' => 'q' . $i, 'body' => str_repeat( 'P', 4096 ) ] ),
        'created_at' => $created,
    ];
    $wpdb->tables['wp_presshub_journalist_team_history'][] = [
        'id' => 1000 + $i, 'output_type' => 'research_article', 'work_key' => '2026-12-22:topic-one', 'post_id' => 3303,
        'date' => '2026-12-22', 'edition' => 'morning', 'topic_key' => 'topic-one', 'story_key' => 'un',
        'round' => 1, 'kind' => 'version', 'version_no' => 10 + $i, 'approval_state' => 'draft', 'author_type' => 'ai_role',
        'user_id' => 0, 'role' => 'writer', 'provider' => 'gemini', 'model' => 'gemini-flash', 'prompt_version' => 'v1',
        'generation_record_id' => 101, 'title' => 'Multi-day draft ' . $i,
        'content' => 'CONTENT-' . $i . '-' . str_repeat( 'C', 4096 ),
        'data' => json_encode( [ 'summary' => 'multi', 'blob' => str_repeat( 'D', 4096 ) ] ),
        'created_at' => $created,
    ];
}
$wpdb->queries = [];
$body_48h = [
    'from' => '2026-12-20T16:00:00Z',
    'to' => '2026-12-22T17:00:00Z',
    'preset' => 'standard',
];
$pre_48h = ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', $body_48h, $H ) );
$pre_48h_queries = (array) $wpdb->queries;
$heavy_preflight_queries = array_filter( $pre_48h_queries, static function ( $q ) {
    if ( ! is_string( $q ) ) {
        return false;
    }
    if ( ! preg_match( '/wp_presshub_(research_orchestrator_results|journalist_team_history|journalist_team_questions)/', $q ) ) {
        return false;
    }
    if ( preg_match( '/SELECT\s+\*/i', $q ) ) {
        return true;
    }
    if ( preg_match( '/\bpayload\b/i', $q ) ) {
        return true;
    }
    if ( preg_match( '/\bcontent\b/i', $q ) ) {
        return true;
    }
    return false;
} );
$tool_offset_200 = array_filter( $pre_48h_queries, static function ( $q ) {
    return is_string( $q ) && false !== strpos( $q, 'wp_presshub_research_orchestrator_results' ) && false !== strpos( $q, 'OFFSET 200' );
} );
$hist_offset_200 = array_filter( $pre_48h_queries, static function ( $q ) {
    return is_string( $q ) && false !== strpos( $q, 'wp_presshub_journalist_team_history' ) && false !== strpos( $q, 'OFFSET 200' );
} );
ep_check( '48h standard preflight succeeds with multi-batch research counts', is_array( $pre_48h ) && 206 === (int) ( $pre_48h['counts']['research_tool_results'] ?? -1 ) && 209 === (int) ( $pre_48h['counts']['journalist_history'] ?? -1 ) && 1 === (int) ( $pre_48h['counts']['research_approval_rounds'] ?? -1 ) && 1 === (int) ( $pre_48h['counts']['research_comment_reports'] ?? -1 ) && 1 === (int) ( $pre_48h['counts']['journalist_questions'] ?? -1 ) && 4 === (int) ( $pre_48h['counts']['research_costs'] ?? -1 ) );
ep_check( '48h standard preflight streams minimal research columns in batches (no full rows, no payload/content columns)', empty( $heavy_preflight_queries ) && ! empty( $tool_offset_200 ) && ! empty( $hist_offset_200 ) );
// #610 item 4: preflight counts equal streamed counts on the unfiltered multi-batch/dedupe fixture.
$out_48h = '';
ep_post( '/worker/export', ep_req( '/worker/export', $body_48h, $H ), static function ( $chunk ) use ( &$out_48h ) { $out_48h .= $chunk; } );
$data_48h = json_decode( $out_48h, true );
$stream_48h_counts = [];
foreach ( [ 'research_tool_results', 'research_approval_rounds', 'research_comment_reports', 'journalist_history', 'journalist_questions', 'research_costs' ] as $rp48 ) {
    $stream_48h_counts[ $rp48 ] = 'journalist_history' === $rp48 || 'journalist_questions' === $rp48
        ? count( $data_48h['parts'][ $rp48 ]['rows'] ?? [] )
        : count( $data_48h['parts'][ $rp48 ]['items'] ?? [] );
}
$parity_48h = is_array( $pre_48h ) && is_array( $data_48h );
if ( $parity_48h ) {
    foreach ( $stream_48h_counts as $rp48 => $count48 ) {
        if ( (int) ( $pre_48h['counts'][ $rp48 ] ?? -1 ) !== $count48 ) {
            $parity_48h = false;
        }
    }
}
ep_check( 'Preflight research counts match streamed counts on the unfiltered 48h fixture (filter/dedupe parity)', $parity_48h && 206 === (int) ( $stream_48h_counts['research_tool_results'] ?? -1 ) && 209 === (int) ( $stream_48h_counts['journalist_history'] ?? -1 ) && 1 === (int) ( $stream_48h_counts['research_comment_reports'] ?? -1 ) && 1 === (int) ( $stream_48h_counts['journalist_questions'] ?? -1 ) && 4 === (int) ( $stream_48h_counts['research_costs'] ?? -1 ) );
$log_path_before = (string) ( $GLOBALS['EP_APP_FILE'] ?? '' );
$log_before = '' !== $log_path_before && is_file( $log_path_before ) ? (string) file_get_contents( $log_path_before ) : '';
PressHub_AI_Diagnostics_Export::set_table_exists_override( static function ( $table ) {
    if ( false !== strpos( (string) $table, 'token_logs' ) ) {
        throw new RuntimeException( 'simulated preflight failure SELECT * FROM wp_secret sk-PREFLIGHTLEAK' );
    }
    return true;
} );
$GLOBALS['EP_HEADERS'] = [];
$bad_preflight = ep_post( '/worker/export/preflight', ep_req( '/worker/export/preflight', array_merge( $EP_BODY_COMMON, [ 'preset' => 'standard' ] ), $H ) );
$log_after = '' !== $log_path_before && is_file( $log_path_before ) ? (string) file_get_contents( $log_path_before ) : '';
$log_added = 0 === strpos( $log_after, $log_before ) ? substr( $log_after, strlen( $log_before ) ) : $log_after;
$preflight_log_lines = array_values( array_filter( explode( "\n", $log_added ), static function ( $line ) { return false !== strpos( $line, 'Export preflight failed' ); } ) );
$preflight_log_line = $preflight_log_lines[0] ?? '';
ep_check( 'Unexpected preflight failure returns a structured JSON WP_Error instead of an uncaught 500', ep_err( $bad_preflight, 'export_preflight_failed', 500 ) && false !== strpos( (string) $bad_preflight->get_error_message(), 'Try a shorter time range' ) );
$masked_preflight_message = class_exists( 'PressHub_AI_Secret_Masker' ) ? PressHub_AI_Secret_Masker::mask_text( 'simulated preflight failure SELECT * FROM wp_secret sk-PREFLIGHTLEAK' ) : '';
ep_check( 'Preflight failure logs a generic message with masked exception message in structured context, not the raw line', '' !== $preflight_log_line && false !== strpos( $preflight_log_line, '[ERROR] Export preflight failed {' ) && false === strpos( $preflight_log_line, 'Export preflight failed:' ) && false === strpos( $preflight_log_line, 'sk-PREFLIGHTLEAK' ) && '' !== $masked_preflight_message && false !== strpos( $masked_preflight_message, '••••' ) && false !== strpos( $preflight_log_line, '"exception":"RuntimeException"' ) && false !== strpos( $preflight_log_line, '"exception_message":"' . $masked_preflight_message . '"' ) );
PressHub_AI_Diagnostics_Export::set_table_exists_override( null );
PressHub_AI_Diagnostics_Export::set_debug_log_path_override( null );
ep_cleanup( $upload );

echo "\nExportPullTest: " . ( 0 === $ep_failures ? "OK ({$ep_checks} checks)" : "FAIL ({$ep_failures} of {$ep_checks} checks failed)" ) . "\n";
exit( 0 === $ep_failures ? 0 : 1 );
