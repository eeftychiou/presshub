<?php
/**
 * Tests for PressHub -> Research articles submenu and editorial workbench
 * (`PressHub_AI_Research_Articles_Admin`), direct signed-in approver actions
 * (`PressHub_AI_Journalist_Approval`), and removal of the Research articles
 * card from Daily Briefing Hub.
 */

if ( ! function_exists( 'wp_safe_redirect' ) ) {
    function wp_safe_redirect( $location, $status = 302 ) {
        throw new RuntimeException( 'wp_safe_redirect: ' . (string) $location );
    }
}
if ( ! function_exists( 'wp_die' ) ) {
    function wp_die( $message = '', $title = '', $args = [] ) {
        throw new RuntimeException( 'wp_die: ' . (string) $message );
    }
}
if ( ! function_exists( 'delete_post_meta' ) ) {
    function delete_post_meta( $post_id, $key, $value = '' ) {
        unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] );
        return true;
    }
}
if ( ! function_exists( 'add_query_arg' ) ) {
    function add_query_arg( $args, $url = '' ) {
        if ( is_array( $args ) ) {
            $sep = false === strpos( $url, '?' ) ? '?' : '&';
            return $url . $sep . http_build_query( $args );
        }
        return $url;
    }
}
if ( ! function_exists( 'wp_validate_redirect' ) ) {
    function wp_validate_redirect( $location, $default = '' ) {
        $location = (string) $location;
        if ( 0 === strpos( $location, 'https://example.com/' ) || 0 === strpos( $location, 'http://example.test/' ) || 0 === strpos( $location, '/' ) ) {
            return $location;
        }
        return $default;
    }
}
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
if ( ! function_exists( 'untrailingslashit' ) ) {
    function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }
}

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$failures = 0;
$checks   = 0;
function raa_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}


/** Seed a research article awaiting approval with a reviewed version, QA pass, state and tokens. */
function raa_seed_approval_post( int $pid, string $slug, string $body, array $state_over = [], array $token_users = [ 9 ] ): string {
    global $wpdb;
    $H     = 'PressHub_AI_Journalist_History';
    $AP    = 'PressHub_AI_Journalist_Approval';
    $RA    = 'PressHub_AI_Research_Articles';
    $today = $RA::today();
    $GLOBALS['POSTS_STORE'][ $pid ] = [
        'ID'           => $pid,
        'post_type'    => 'post',
        'post_status'  => 'pending',
        'post_title'   => 'Safety Story ' . $pid,
        'post_content' => $body,
        'post_excerpt' => 'Safety summary.',
        'post_date'    => $today . ' 10:00:00',
    ];
    $GLOBALS['POST_META_STORE'][ $pid ] = [
        '_presshub_research_article_date'      => $today,
        '_presshub_research_article_topic_key' => $slug,
        '_presshub_research_article_story_key' => $slug,
        '_presshub_journalist_team_state'      => 'awaiting_approval',
        '_presshub_research_article_sources'   => [
            [ 'ref' => 'web:1', 'kind' => 'web', 'source_type' => 'web_search', 'title' => 'Source One', 'url' => 'https://news.example/source-1', 'date' => $today, 'language' => 'en' ],
        ],
    ];
    $pack = [
        'date'             => $today,
        'topic'            => [ 'topic_key' => $slug, 'story_key' => $slug, 'title' => 'Safety Story ' . $pid, 'angle' => 'Test' ],
        'sources'          => [
            [ 'ref' => 'web:1', 'kind' => 'web', 'source_type' => 'web_search', 'title' => 'Source One', 'url' => 'https://news.example/source-1', 'date' => $today, 'content' => 'Official figures.', 'citable' => true, 'language' => 'en' ],
        ],
        'verified_sources' => [
            [ 'ref' => 'web:1', 'url' => 'https://news.example/source-1', 'title' => 'Source One', 'date' => $today, 'source_type' => 'web_search', 'kind' => 'web', 'language' => 'en' ],
        ],
        'source_stats'     => [],
        'cuts'             => [],
        'dropped'          => [],
    ];
    $H::record_work_request( $pid, [ 'date' => $today, 'topic_key' => $slug, 'story_key' => $slug, 'brief' => [ 'title' => 'Safety Story ' . $pid ] ], $pack );
    $v = $H::record_version( [ 'post_id' => $pid, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'title' => 'Safety Story ' . $pid, 'content' => $body, 'data' => [ 'summary' => 'v1' ] ] );
    $H::record_qa_result( $pid, [ 'passed' => true, 'verdict' => 'pass', 'feedback' => 'Ready.' ] );
    $hash  = md5( $body );
    $state = array_merge( [
        'round'          => 1,
        'approval_state' => 'awaiting_approval',
        'deadline'       => time() + 3600,
        'approver_id'    => 9,
        'approver_ids'   => array_values( array_map( 'intval', $token_users ) ),
        'version_id'     => (int) $v['id'],
        'version_hash'   => $hash,
        'comment_round'  => 0,
    ], $state_over );
    $AP::save_state( $pid, $state );
    foreach ( $token_users as $uid ) {
        $wpdb->insert( $AP::table(), [
            'post_id'      => $pid,
            'round'        => 1,
            'version_id'   => (int) $v['id'],
            'version_hash' => $hash,
            'user_id'      => (int) $uid,
            'recipient'    => 'ed' . (int) $uid . '@example.test',
            'token_hash'   => hash( 'sha256', 'tok_' . $pid . '_' . (int) $uid ),
            'created_at'   => time(),
            'expires_at'   => time() + 3600,
            'used_at'      => 0,
            'used_action'  => '',
        ] );
    }
    return $hash;
}

function raa_has_corrected_busy_fields( array $state ): bool {
    foreach ( [ 'corrected_busy_token', 'corrected_busy_started_at', 'corrected_busy_stage', 'corrected_previous_state', 'corrected_previous_marker' ] as $key ) {
        if ( array_key_exists( $key, $state ) ) {
            return true;
        }
    }
    return false;
}

function raa_audit_has( string $event_type, string $needle ): bool {
    global $wpdb;
    $table = PressHub_AI_Audit_Logger::get_table_name();
    $rows  = (array) $wpdb->get_results( "SELECT * FROM {$table} WHERE event_type = '" . $event_type . "' ORDER BY id ASC", ARRAY_A );
    foreach ( $rows as $row ) {
        if ( false !== strpos( (string) ( $row['details'] ?? '' ), $needle ) ) {
            return true;
        }
    }
    return false;
}

$A  = 'PressHub_AI_Research_Articles_Admin';
$RA = 'PressHub_AI_Research_Articles';
$AP = 'PressHub_AI_Journalist_Approval';
$H  = 'PressHub_AI_Journalist_History';
$Q  = 'PressHub_AI_Journalist_Questions';
$O  = 'PressHub_AI_Research_Orchestrator';
$M  = 'PressHub_AI_Approval_Mail_Store';

// 1. Class & asset contract.
$admin_file = dirname( __DIR__ ) . '/includes/class-research-articles-admin.php';
$css_file   = dirname( __DIR__ ) . '/assets/css/research-articles-admin.css';
raa_check( 'admin class file exists', is_readable( $admin_file ) );
raa_check( 'admin stylesheet exists', is_readable( $css_file ) );
raa_check( 'admin class exists', class_exists( $A ) );

if ( ! class_exists( $A ) ) {
    echo "ResearchArticlesAdminTest: {$checks} checks, {$failures} failed (class missing).\n";
    exit( 1 );
}

raa_check( 'PAGE_SLUG constant matches presshub-ai-research-articles', 'presshub-ai-research-articles' === $A::PAGE_SLUG );
raa_check( 'COMMISSION_ACTION constant exists', defined( $A . '::COMMISSION_ACTION' ) && '' !== (string) $A::COMMISSION_ACTION );
foreach ( [ 'register_hooks', 'add_admin_menu', 'enqueue_assets', 'url', 'article_url', 'topic_url', 'collect_articles', 'render_page', 'handle_commission' ] as $method ) {
    raa_check( "method {$method} exists", method_exists( $A, $method ) );
}
$admin_src = (string) file_get_contents( $admin_file );
raa_check( 'zero inline style= attributes in class-research-articles-admin.php', 0 === preg_match( '/\bstyle\s*=\s*["\']/i', $admin_src ) );
raa_check( 'admin class translated strings carry no block-level HTML', 0 === preg_match( '/\b(?:esc_html__|esc_html_e|esc_attr__|esc_attr_e|__)\s*\(\s*\'[^\']*<(?:p|div|ul|ol|li|h[1-6]|table|form)\b/i', $admin_src ) );

// 2. Menu order, capabilities, and scoped stylesheet enqueue.
$order_idx_hub = array_search( 'presshub-ai-briefing-hub', PressHub_Admin_Menu::ORDER, true );
$order_idx_ra  = array_search( 'presshub-ai-research-articles', PressHub_Admin_Menu::ORDER, true );
raa_check( 'submenu ordered right after Daily Briefing Hub', false !== $order_idx_hub && false !== $order_idx_ra && ( $order_idx_ra === $order_idx_hub + 1 ) );

$GLOBALS['SUBMENU_PAGES'] = [];
$A::add_admin_menu();
$subs = $GLOBALS['SUBMENU_PAGES'][ PressHub_Admin_Menu::PARENT ] ?? [];
raa_check(
    'submenu registered under PressHub with briefing capability and page title pattern',
    1 === count( $subs )
        && 'presshub-ai-research-articles' === ( $subs[0]['menu_slug'] ?? '' )
        && 'Research articles' === ( $subs[0]['menu_title'] ?? '' )
        && 0 === strpos( (string) ( $subs[0]['page_title'] ?? '' ), 'PressHub — ' )
        && PressHub_Capabilities::briefing() === ( $subs[0]['capability'] ?? '' )
);

// CSS enqueue scoped strictly to the page hook.
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts' ];
$GLOBALS['ENQUEUED_STYLES']   = [];
$A::enqueue_assets( 'presshub_page_presshub-ai-briefing-hub' );
raa_check( 'stylesheet not enqueued on unrelated admin page', ! isset( $GLOBALS['ENQUEUED_STYLES'][ $A::STYLE_HANDLE ] ) );
$A::enqueue_assets( 'presshub_page_presshub-ai-research-articles' );
raa_check( 'stylesheet enqueued on Research articles page hook', isset( $GLOBALS['ENQUEUED_STYLES'][ $A::STYLE_HANDLE ] ) );

// Author is denied access.
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'publish_posts' ];
$GLOBALS['CURRENT_USER_ID']   = 42;
$denied = false;
try {
    ob_start();
    $A::render_page();
} catch ( Throwable $t ) {
    $denied = true;
} finally {
    @ob_end_clean();
}
raa_check( 'author without briefing capability is refused render_page()', $denied );

// Set up users & tables for full workbench and approval tests.
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 9;
$GLOBALS['MOCK_USERS'] = [
    9  => (object) [ 'ID' => 9, 'display_name' => 'Editor Nine', 'user_login' => 'ed9', 'user_email' => 'ed9@example.test', 'roles' => [ 'editor' ], 'caps' => [ 'edit_others_posts' => true, 'publish_posts' => true ] ],
    10 => (object) [ 'ID' => 10, 'display_name' => 'Non-approver Ten', 'user_login' => 'ed10', 'user_email' => 'ed10@example.test', 'roles' => [ 'editor' ], 'caps' => [ 'edit_others_posts' => true, 'publish_posts' => true ] ],
    11 => (object) [ 'ID' => 11, 'display_name' => 'Approver Eleven', 'user_login' => 'ed11', 'user_email' => 'ed11@example.test', 'roles' => [ 'editor' ], 'caps' => [ 'edit_others_posts' => true, 'publish_posts' => true ] ],
    42 => (object) [ 'ID' => 42, 'display_name' => 'Author', 'user_login' => 'author', 'user_email' => 'author@example.test', 'roles' => [ 'author' ], 'caps' => [ 'edit_posts' => true ] ],
];
$GLOBALS['OPTIONS_STORE'] = [
    'presshub_ai_research_approvers'                  => [ 9 ],
    'presshub_ai_research_articles_stagger_min'       => 0,
    'presshub_ai_research_round_max_loops'            => 2,
    'presshub_ai_research_orchestrator_max_turns_per_article' => 20,
    'presshub_ai_research_orchestrator_max_turns_per_round'   => 8,
    'presshub_ai_qa_enabled'                          => 0,
    'presshub_ai_seo_review_enabled'                  => 0,
    'presshub_ai_image_feature_enabled'               => 0,
    'presshub_ai_seo_auto_enabled'                    => 0,
    'presshub_ai_configured_providers'                => [
        [ 'id' => 'openai-main', 'type' => 'openai', 'api_key' => 'sk-test-1234', 'enabled' => true ],
    ],
    'presshub_ai_research_orchestrator_provider'      => 'openai-main',
    'presshub_ai_research_orchestrator_model'         => 'gpt-4o',
    'presshub_ai_research_writer_provider'            => 'openai-main',
    'presshub_ai_research_writer_model'               => 'gpt-4o',
];
$GLOBALS['POSTS_STORE']     = [];
$GLOBALS['POST_META_STORE'] = [];
$GLOBALS['TRANSIENT_STORE'] = [];
$GLOBALS['SENT_EMAILS']     = [];
global $wpdb;
$wpdb->tables          = [];
$wpdb->auto_increments = [];
$wpdb->queries         = [];
$H::create_table();
$Q::create_table();
$AP::create_table();
$O::create_table();
$M::create_table();
PressHub_AI_Audit_Logger::create_table();
PressHub_AI_Generation_Recorder::create_table();

// Seed Post 501: awaiting_approval with 2 versions, QA pass, comment_report, tool result, email, and work_request.
$today = $RA::today();
$pid   = 501;
$body1 = '<p>Initial body with verified source <a href="https://news.example/source-1">Source One</a>.</p>';
$body2 = '<p>Revised body with verified source <a href="https://news.example/source-1">Source One</a> and more detail.</p>';
$GLOBALS['POSTS_STORE'][ $pid ] = [
    'ID'           => $pid,
    'post_type'    => 'post',
    'post_status'  => 'pending',
    'post_title'   => 'Grid Storage Outlook',
    'post_content' => $body2,
    'post_excerpt' => 'Short summary of grid storage.',
    'post_date'    => $today . ' 09:00:00',
];
$GLOBALS['POST_META_STORE'][ $pid ] = [
    '_presshub_research_article_date'      => $today,
    '_presshub_research_article_topic_key' => 'grid-storage',
    '_presshub_research_article_story_key' => 'grid-storage',
    '_presshub_journalist_team_state'      => 'awaiting_approval',
    '_presshub_research_article_warnings'  => [ 'Advisory quote note' ],
    '_presshub_research_orchestrator_usage' => [ 'article_turns' => 5, 'round' => 1, 'round_turns' => 3, 'round_searches' => 1, 'extra_turns' => 0, 'cost_article_usd' => 0.42 ],
];
$pack = [
    'date'             => $today,
    'topic'            => [ 'topic_key' => 'grid-storage', 'story_key' => 'grid-storage', 'title' => 'Grid Storage Outlook', 'angle' => 'Costs' ],
    'sources'          => [
        [ 'ref' => 'web:1', 'kind' => 'web', 'source_type' => 'web_search', 'title' => 'Source One', 'url' => 'https://news.example/source-1', 'date' => $today, 'content' => 'Official figures.', 'citable' => true, 'language' => 'en' ],
    ],
    'verified_sources' => [
        [ 'ref' => 'web:1', 'url' => 'https://news.example/source-1', 'title' => 'Source One', 'date' => $today, 'source_type' => 'web_search', 'kind' => 'web', 'language' => 'en' ],
    ],
    'source_stats'     => [ 'web' => [ 'label' => 'Web sources', 'kept' => 1, 'dropped' => 0, 'reasons' => [], 'notes' => [] ] ],
    'cuts'             => [],
    'dropped'          => [],
];
$H::record_work_request( $pid, [ 'date' => $today, 'topic_key' => 'grid-storage', 'story_key' => 'grid-storage', 'brief' => [ 'title' => 'Grid Storage Outlook' ] ], $pack );
$v1 = $H::record_version( [ 'post_id' => $pid, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'title' => 'Grid Storage v1', 'content' => $body1, 'data' => [ 'summary' => 'v1 summary' ] ] );
$v2 = $H::record_version( [ 'post_id' => $pid, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'title' => 'Grid Storage Outlook', 'content' => $body2, 'data' => [ 'summary' => 'v2 summary' ] ] );
$H::record_qa_result( $pid, [ 'passed' => true, 'verdict' => 'pass', 'feedback' => 'Ready for editors.' ] );
$H::record_decision( [ 'post_id' => $pid, 'role' => 'orchestrator', 'round' => 1, 'title' => 'Draft ready', 'content' => 'Moving to approval.', 'data' => [ 'decision' => 'ready' ] ] );
$H::record( [ 'post_id' => $pid, 'kind' => 'comment_report', 'round' => 1, 'author_type' => 'system', 'role' => 'orchestrator', 'title' => 'Round 1 report', 'content' => 'All done', 'data' => [ 'outcome' => 'revised', 'comment_report' => [ [ 'comment_id' => 'c1', 'text' => 'Clarify cost', 'status' => 'done' ] ] ] ] );
$v2_hash = md5( $body2 );
$raw_tok = 'tok_screen_test_123456';
$wpdb->insert( $AP::table(), [
    'post_id'      => $pid,
    'round'        => 1,
    'version_hash' => $v2_hash,
    'recipient'    => 'ed9@example.test',
    'token_hash'   => hash( 'sha256', $raw_tok ),
    'created_at'   => time(),
    'expires_at'   => time() + 3600,
    'used_at'      => 0,
    'used_action'  => '',
] );
$AP::save_state( $pid, [
    'round'          => 1,
    'approval_state' => 'awaiting_approval',
    'deadline'       => time() + 3600,
    'approver_id'    => 9,
    'approver_ids'   => [ 9 ],
    'version_id'     => (int) $v2['id'],
    'version_hash'   => $v2_hash,
    'comment_round'  => 0,
] );
$stored_rid = $O::make_result_id( $pid, 1, 1, 1 );
$O::store_result( $stored_rid, 'web_search', [ 'hits' => [ 'https://news.example/source-1' ] ], 'Found 1 official figure.', [ 'post_id' => $pid, 'round' => 1, 'turn' => 1 ] );
$M::record( [
    'direction'   => 'sent',
    'kind'        => 'approval',
    'post_id'     => $pid,
    'round'       => 1,
    'approver_id' => 9,
    'from_email'  => 'approvals@example.test',
    'to_email'    => 'ed9@example.test',
    'subject'     => 'Approval needed: Grid Storage Outlook',
    'body'        => 'Please review round 1.',
    'status'      => 'sent',
] );

// Seed an older post whose run state was pruned (still must appear in master list).
$old_pid = 502;
$GLOBALS['POSTS_STORE'][ $old_pid ] = [
    'ID'           => $old_pid,
    'post_type'    => 'post',
    'post_status'  => 'publish',
    'post_title'   => 'Archived Research Story',
    'post_content' => '<p>Published long ago.</p>',
    'post_excerpt' => 'Old summary.',
    'post_date'    => '2026-12-01 10:00:00',
];
$GLOBALS['POST_META_STORE'][ $old_pid ] = [
    '_presshub_research_article_date'      => '2026-12-01',
    '_presshub_research_article_topic_key' => 'archived-story',
    '_presshub_research_article_story_key' => 'archived-story',
    '_presshub_journalist_team_state'      => 'published',
];
$GLOBALS['GET_POSTS_RESULT'] = [ $pid, $old_pid ];

// Seed today's run state with one linked topic + one failed pre-post topic + one save-halted topic.
$RA::save_run_state( $today, [
    'date'       => $today,
    'status'     => 'running',
    'step'       => 'draft',
    'topics'     => [
        [ 'slug' => 'grid-storage', 'title' => 'Grid Storage Outlook', 'status' => 'done', 'post_id' => $pid, 'attempts' => 1 ],
        [ 'slug' => 'pre-post-fail', 'title' => 'Pre-post Failed Topic', 'status' => 'failed', 'post_id' => 0, 'attempts' => 2, 'error' => 'Search timeout' ],
        [ 'slug' => 'halted-topic', 'title' => 'Save Halted Topic', 'status' => 'pending', 'post_id' => 0, 'attempts' => 1, 'error' => '' ],
    ],
    'attempts'   => 0,
    'started_at' => time(),
    'next_at'    => 0,
    'error'      => '',
] );
set_transient( $RA::SAVE_FAIL_TRANSIENT_PREFIX . md5( $today . ':' . sanitize_key( sanitize_title( 'halted-topic' ) ) ), 1, 86400 );

// 3. Master list view.
$_GET = [ 'page' => $A::PAGE_SLUG ];
ob_start();
$A::render_page();
$list_html = (string) ob_get_clean();
raa_check(
    'master list shows run-state topics, pre-post failed topic, halted topic, and pruned older post',
    false !== strpos( $list_html, 'Grid Storage Outlook' )
        && false !== strpos( $list_html, 'Pre-post Failed Topic' )
        && false !== strpos( $list_html, 'Save Halted Topic' )
        && false !== strpos( $list_html, 'Archived Research Story' )
);
raa_check(
    'master list shows KPI filters, commission form, Run now, and links to lessons/settings',
    false !== strpos( $list_html, 'Needs editor action' )
        && false !== strpos( $list_html, $A::COMMISSION_ACTION )
        && false !== strpos( $list_html, $RA::RUN_ACTION )
        && false !== strpos( $list_html, 'presshub-ai-research-lessons' )
        && false !== strpos( $list_html, 'section=daily-briefing' )
);

// Status & search filters.
$filtered_att = $A::collect_articles( [ 'bucket' => 'attention' ] );
$att_titles   = array_column( $filtered_att, 'title' );
raa_check( 'attention filter includes failed and save-halted topics', in_array( 'Pre-post Failed Topic', $att_titles, true ) && in_array( 'Save Halted Topic', $att_titles, true ) && ! in_array( 'Archived Research Story', $att_titles, true ) );
$filtered_s = $A::collect_articles( [ 's' => 'archived' ] );
raa_check( 'search filter matches title case-insensitively', 1 === count( $filtered_s ) && 'Archived Research Story' === ( $filtered_s[0]['title'] ?? '' ) );

// 4. Commission handler.
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts' ];
$GLOBALS['NONCE_VALID']       = true;
$_POST                        = [ '_wpnonce' => 'valid', 'title' => 'New Topic', 'instructions' => 'Cover grid tariffs.' ];
$comm_denied = false;
try { $A::handle_commission(); } catch ( Throwable $t ) { $comm_denied = true; }
raa_check( 'handle_commission refuses author without briefing capability', $comm_denied );

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts' ];
$GLOBALS['NONCE_VALID']       = false;
$comm_bad_nonce = false;
try { $A::handle_commission(); } catch ( Throwable $t ) { $comm_bad_nonce = true; }
raa_check( 'handle_commission refuses invalid nonce', $comm_bad_nonce );

$GLOBALS['NONCE_VALID'] = true;
$_POST = [ '_wpnonce' => 'valid', 'title' => 'Water Desalination Plan', 'instructions' => 'Focus on 2027 tender terms.' ];
$comm_redirect = '';
try { $A::handle_commission(); } catch ( Throwable $t ) { $comm_redirect = $t->getMessage(); }
$_POST = [];
raa_check( 'handle_commission enqueues topic and redirects to workbench', 0 === strpos( $comm_redirect, 'wp_safe_redirect:' ) && false !== strpos( $comm_redirect, 'page=' . $A::PAGE_SLUG ) && false !== strpos( $comm_redirect, 'ph_ra_notice=commissioned' ) );

// 5. Workbench tabs.
$has_full_scan = static function ( array $queries, int $target_pid ): bool {
    foreach ( $queries as $q ) {
        if ( is_string( $q ) && 1 === preg_match( '/SELECT\s+\*\s+FROM\s+\S*presshub_journalist_team_history\s+WHERE\s+post_id\s*=\s*' . $target_pid . '\s+ORDER\s+BY\s+id\s+ASC/i', $q ) ) {
            return true;
        }
    }
    return false;
};

// 5a. Review tab (approver vs non-approver).
$_GET = [ 'page' => $A::PAGE_SLUG, 'post_id' => $pid, 'tab' => 'review' ];
ob_start();
$A::render_page();
$rev_html = (string) ob_get_clean();
raa_check(
    'workbench review tab shows draft, checklist, warnings, and direct approval forms for active approver',
    false !== strpos( $rev_html, 'Grid Storage Outlook' )
        && false === strpos( $rev_html, 'Official figures' )
        && false !== strpos( $rev_html, 'Revised body with verified source' )
        && false !== strpos( $rev_html, 'Advisory quote note' )
        && false !== strpos( $rev_html, 'name="approval_via" value="screen_direct"' )
        && false !== strpos( $rev_html, 'name="approval_action" value="approve"' )
        && false !== strpos( $rev_html, 'name="approval_action" value="comments"' )
        && false !== strpos( $rev_html, 'name="approval_action" value="corrected"' )
        && false !== strpos( $rev_html, 'name="expected_version_hash" value="' . esc_attr( $v2_hash ) . '"' )
);

$GLOBALS['CURRENT_USER_ID'] = 10;
ob_start();
$A::render_page();
$rev_ro_html = (string) ob_get_clean();
raa_check(
    'workbench review tab is read-only without direct approve forms for non-approver editor',
    false === strpos( $rev_ro_html, 'name="approval_via" value="screen_direct"' )
        && false !== stripos( $rev_ro_html, 'Only a configured Research approver' )
);
$GLOBALS['CURRENT_USER_ID'] = 9;

// 5b. Timeline tab (memory-safe history_light, actor filter, tool payload).
$wpdb->queries = [];
$_GET = [ 'page' => $A::PAGE_SLUG, 'post_id' => $pid, 'tab' => 'timeline', 'actor' => 'all' ];
ob_start();
$A::render_page();
$tl_html = (string) ob_get_clean();
raa_check(
    'workbench timeline tab renders Orchestrator usage, tool result, decision, and comment report without full history scan',
    false !== strpos( $tl_html, 'turns 5/' )
        && false !== strpos( $tl_html, 'Found 1 official figure.' )
        && false !== strpos( $tl_html, 'Draft ready' )
        && false !== strpos( $tl_html, 'Clarify cost' )
        && ! $has_full_scan( $wpdb->queries, $pid )
);
raa_check( 'rendered workbench/list tabs contain zero inline style attributes', 0 === preg_match( '/\bstyle\s*=\s*["\']/i', $tl_html ) && 0 === preg_match( '/\bstyle\s*=\s*["\']/i', $rev_html ) );

// Open payload links round-trip into the workbench viewer and audit the workbench source.
$wpdb->queries = [];
$_GET = [ 'page' => $A::PAGE_SLUG, 'post_id' => $pid, 'tab' => 'timeline', 'presshub_orchestrator_result' => $stored_rid, '_wpnonce' => wp_create_nonce( 'presshub_orchestrator_result_' . $stored_rid ) ];
ob_start();
$A::render_page();
$payload_html = (string) ob_get_clean();
raa_check(
    'timeline Open payload link targets the workbench viewer and round-trips the stored payload with audit',
    false !== strpos( $tl_html, 'page=presshub-ai-research-articles' )
        && false !== strpos( $tl_html, 'presshub_orchestrator_result=' )
        && false !== strpos( $payload_html, 'presshub-orchestrator-payload' )
        && false !== strpos( $payload_html, 'news.example/source-1' )
        && raa_audit_has( 'research_orchestrator_tool_result_opened', 'research_articles_workbench' )
);

// 5c. Revisions tab with word-level diff.
$_GET = [ 'page' => $A::PAGE_SLUG, 'post_id' => $pid, 'tab' => 'revisions', 'compare_from' => (int) $v1['id'], 'compare_to' => (int) $v2['id'] ];
ob_start();
$A::render_page();
$rv_html = (string) ob_get_clean();
raa_check(
    'workbench revisions tab lists versions and renders word-level diff',
    false !== strpos( $rv_html, 'v1' )
        && false !== strpos( $rv_html, 'v2' )
        && false !== strpos( $rv_html, 'presshub-pv-diff' )
        && false !== strpos( $rv_html, 'added' )
        && 0 === preg_match( '/\bstyle\s*=\s*["\']/i', $rv_html )
);

// 5d. Sources tab.
$_GET = [ 'page' => $A::PAGE_SLUG, 'post_id' => $pid, 'tab' => 'sources' ];
ob_start();
$A::render_page();
$sr_html = (string) ob_get_clean();
raa_check( 'workbench sources tab shows verified clickable source URL', false !== strpos( $sr_html, 'https://news.example/source-1' ) && false !== strpos( $sr_html, 'Source One' ) );

// 5e. Mail tab.
$_GET = [ 'page' => $A::PAGE_SLUG, 'post_id' => $pid, 'tab' => 'mail' ];
ob_start();
$A::render_page();
$ml_html = (string) ob_get_clean();
raa_check( 'workbench mail tab shows recorded approval email', false !== strpos( $ml_html, 'Approval needed: Grid Storage Outlook' ) && false !== strpos( $ml_html, 'Please review round 1.' ) );

// 5f. Pre-post failed topic workbench view.
$_GET = [ 'page' => $A::PAGE_SLUG, 'date' => $today, 'slug' => 'pre-post-fail', 'tab' => 'review' ];
ob_start();
$A::render_page();
$pp_html = (string) ob_get_clean();
raa_check( 'workbench opens pre-post failed topic with error and Retry button', false !== strpos( $pp_html, 'Pre-post Failed Topic' ) && false !== strpos( $pp_html, 'Search timeout' ) && false !== strpos( $pp_html, $RA::RETRY_ACTION ) );

// 6. Direct signed-in approver actions (without email token).
raa_check( 'token-based approve still strictly rejects empty token', is_wp_error( $AP::approve( $pid, '', 9 ) ) );
$non_approver_res = method_exists( $AP, 'approve_from_screen' ) ? $AP::approve_from_screen( $pid, 10, $v2_hash ) : new WP_Error( 'missing', 'missing' );
raa_check( 'approve_from_screen rejects non-approver editor', is_wp_error( $non_approver_res ) && 'approval_wrong_user' === $non_approver_res->get_error_code() );

$direct_approve = method_exists( $AP, 'approve_from_screen' ) ? $AP::approve_from_screen( $pid, 9, $v2_hash ) : new WP_Error( 'missing', 'missing' );
$tok_after      = $AP::get_tokens( $pid );
raa_check(
    'approve_from_screen succeeds for active approver without email token and invalidates outstanding tokens',
    ! is_wp_error( $direct_approve )
        && 'publish' === ( $GLOBALS['POSTS_STORE'][ $pid ]['post_status'] ?? '' )
        && ! empty( $tok_after[0]['used_at'] )
);


// 6b. Approval security guards on the screen_direct path, sibling tokens and audit provenance.
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 9;
$GLOBALS['NONCE_VALID']       = true;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9 ];

$pid_stale  = 601;
$hash_stale = raa_seed_approval_post( $pid_stale, 'stale-story', '<p>Reviewed stale body with <a href="https://news.example/source-1">Source One</a>.</p>' );
$GLOBALS['POSTS_STORE'][ $pid_stale ]['post_content'] = '<p>Edited by hand after the reviewed version.</p>';
$r_stale_approve = $AP::approve_from_screen( $pid_stale, 9, $hash_stale );
$r_stale_comments = $AP::submit_comments_from_screen( $pid_stale, 'Please revise.', 9, $hash_stale );
$r_stale_corrected = $AP::submit_corrected_from_screen( $pid_stale, 'Stale Title', '<p>Corrected body.</p>', 9, $hash_stale );
raa_check(
    'screen approve/comments/corrected refuse a post edited after the reviewed version',
    is_wp_error( $r_stale_approve ) && 'approval_stale_version' === $r_stale_approve->get_error_code()
        && is_wp_error( $r_stale_comments ) && 'approval_stale_version' === $r_stale_comments->get_error_code()
        && is_wp_error( $r_stale_corrected ) && 'approval_stale_version' === $r_stale_corrected->get_error_code()
        && 'pending' === ( $GLOBALS['POSTS_STORE'][ $pid_stale ]['post_status'] ?? '' )
        && 'awaiting_approval' === ( $AP::get_state( $pid_stale )['approval_state'] ?? '' )
);

$pid_tab  = 602;
$hash_tab = raa_seed_approval_post( $pid_tab, 'tab-story', '<p>Reviewed tab body with <a href="https://news.example/source-1">Source One</a>.</p>' );
$r_tab = $AP::approve_from_screen( $pid_tab, 9, 'deadbeefdeadbeef' );
raa_check(
    'screen approve refuses a mismatched expected_version_hash (stale browser tab)',
    is_wp_error( $r_tab ) && 'approval_stale_version' === $r_tab->get_error_code()
        && 'pending' === ( $GLOBALS['POSTS_STORE'][ $pid_tab ]['post_status'] ?? '' )
        && 'awaiting_approval' === ( $AP::get_state( $pid_tab )['approval_state'] ?? '' )
);

$pid_exp  = 603;
$hash_exp = raa_seed_approval_post( $pid_exp, 'expired-story', '<p>Expired story body.</p>', [ 'deadline' => time() - 10 ] );
$r_exp = $AP::approve_from_screen( $pid_exp, 9, $hash_exp );
raa_check( 'screen approve refuses an expired approval deadline', is_wp_error( $r_exp ) && 'approval_expired' === $r_exp->get_error_code() );

$pid_closed  = 604;
$hash_closed = raa_seed_approval_post( $pid_closed, 'closed-story', '<p>Closed story body.</p>', [ 'approval_state' => 'published' ] );
$r_closed = $AP::approve_from_screen( $pid_closed, 9, $hash_closed );
raa_check( 'screen approve refuses a closed approval state', is_wp_error( $r_closed ) && 'approval_not_waiting' === $r_closed->get_error_code() );

$pid_nonce  = 605;
$hash_nonce = raa_seed_approval_post( $pid_nonce, 'nonce-story', '<p>Nonce story body.</p>' );
$GLOBALS['NONCE_VALID'] = false;
$_POST = [
    '_wpnonce'              => 'bad',
    'post_id'               => $pid_nonce,
    'approval_action'       => 'approve',
    'approval_via'          => 'screen_direct',
    'expected_version_hash' => $hash_nonce,
    'redirect_to'           => admin_url( 'admin.php?page=' . $A::PAGE_SLUG . '&post_id=' . $pid_nonce ),
];
$bad_nonce = false;
try { $AP::handle_action(); } catch ( Throwable $t ) { $bad_nonce = 0 === strpos( $t->getMessage(), 'check_admin_referer' ); }
raa_check(
    'screen_direct handle_action refuses a bad nonce without publishing or consuming',
    $bad_nonce && 'pending' === ( $GLOBALS['POSTS_STORE'][ $pid_nonce ]['post_status'] ?? '' )
        && 'awaiting_approval' === ( $AP::get_state( $pid_nonce )['approval_state'] ?? '' )
        && 0 === (int) ( $AP::get_tokens( $pid_nonce )[0]['used_at'] ?? 1 )
);

$GLOBALS['NONCE_VALID']      = true;
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts' ];
$_POST['_wpnonce']           = 'valid';
$no_cap = false;
try { $AP::handle_action(); } catch ( Throwable $t ) { $no_cap = 0 === strpos( $t->getMessage(), 'wp_die' ); }
raa_check( 'screen_direct handle_action refuses a user without the briefing capability', $no_cap && 'pending' === ( $GLOBALS['POSTS_STORE'][ $pid_nonce ]['post_status'] ?? '' ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];

$pid_unknown  = 606;
$hash_unknown = raa_seed_approval_post( $pid_unknown, 'unknown-story', '<p>Unknown action body.</p>' );
foreach ( [ '', 'bogus' ] as $bad_action ) {
    $_POST = [
        '_wpnonce'              => 'valid',
        'post_id'               => $pid_unknown,
        'approval_action'       => $bad_action,
        'approval_via'          => 'screen_direct',
        'expected_version_hash' => $hash_unknown,
        'redirect_to'           => admin_url( 'admin.php?page=' . $A::PAGE_SLUG . '&post_id=' . $pid_unknown ),
    ];
    $redir = '';
    try { $AP::handle_action(); } catch ( Throwable $t ) { $redir = $t->getMessage(); }
    raa_check(
        'screen_direct fails closed for unknown/empty approval_action',
        0 === strpos( $redir, 'wp_safe_redirect:' ) && false !== strpos( $redir, 'ph_ra_error' )
            && 'pending' === ( $GLOBALS['POSTS_STORE'][ $pid_unknown ]['post_status'] ?? '' )
            && 'awaiting_approval' === ( $AP::get_state( $pid_unknown )['approval_state'] ?? '' )
    );
}
$_POST = [
    '_wpnonce'              => 'valid',
    'post_id'               => $pid_unknown,
    'approval_action'       => 'approve',
    'approval_via'          => 'screen_direct',
    'expected_version_hash' => '',
    'redirect_to'           => admin_url( 'admin.php?page=' . $A::PAGE_SLUG . '&post_id=' . $pid_unknown ),
];
$redir_missing = '';
try { $AP::handle_action(); } catch ( Throwable $t ) { $redir_missing = $t->getMessage(); }
raa_check( 'screen_direct refuses a form without expected_version_hash', 0 === strpos( $redir_missing, 'wp_safe_redirect:' ) && false !== strpos( $redir_missing, 'ph_ra_error' ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $pid_unknown ]['post_status'] ?? '' ) );

// The same fail-closed rule applies outside screen_direct: an unknown/empty action with a valid token must not approve.
$pid_unknown_tok  = 611;
$hash_unknown_tok = raa_seed_approval_post( $pid_unknown_tok, 'unknown-token-story', '<p>Token unknown action body.</p>' );
$raw_unknown_tok  = 'tok_' . $pid_unknown_tok . '_9';
foreach ( [ '', 'bogus' ] as $bad_action ) {
    $GLOBALS['CURRENT_USER_ID'] = 9;
    $_POST = [
        '_wpnonce'        => 'valid',
        'post_id'         => $pid_unknown_tok,
        'approval_action' => $bad_action,
        'token'           => $raw_unknown_tok,
        'redirect_to'     => admin_url( 'admin.php?page=' . $A::PAGE_SLUG . '&post_id=' . $pid_unknown_tok ),
    ];
    $redir_bad = '';
    try { $AP::handle_action(); } catch ( Throwable $t ) { $redir_bad = $t->getMessage(); }
    $tokens_bad = $AP::get_tokens( $pid_unknown_tok );
    raa_check(
        'unknown/empty approval_action is refused even with a valid token (no accidental approve)',
        0 === strpos( $redir_bad, 'wp_safe_redirect:' )
            && 'pending' === ( $GLOBALS['POSTS_STORE'][ $pid_unknown_tok ]['post_status'] ?? '' )
            && 'awaiting_approval' === ( $AP::get_state( $pid_unknown_tok )['approval_state'] ?? '' )
            && 0 === (int) ( $tokens_bad[0]['used_at'] ?? 1 )
    );
}

// Comments from the screen: acting approver's token is consumed, sibling token survives, via=screen_direct recorded.
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9, 11 ];
$pid_comments  = 607;
$hash_comments = raa_seed_approval_post( $pid_comments, 'comments-story', '<p>Comments story body with <a href="https://news.example/source-1">Source One</a>.</p>', [], [ 9, 11 ] );
$_POST = [
    '_wpnonce'              => 'valid',
    'post_id'               => $pid_comments,
    'approval_action'       => 'comments',
    'approval_via'          => 'screen_direct',
    'expected_version_hash' => $hash_comments,
    'comments'              => 'Tighten the opening paragraph.',
    'redirect_to'           => admin_url( 'admin.php?page=' . $A::PAGE_SLUG . '&post_id=' . $pid_comments . '&tab=review' ),
];
$redir_comments = '';
try { $AP::handle_action(); } catch ( Throwable $t ) { $redir_comments = $t->getMessage(); }
$state_comments = $AP::get_state( $pid_comments );
$tok9 = null; $tok11 = null;
foreach ( $AP::get_tokens( $pid_comments ) as $tr ) {
    if ( 9 === (int) $tr['user_id'] ) { $tok9 = $tr; }
    if ( 11 === (int) $tr['user_id'] ) { $tok11 = $tr; }
}
$hist_comments = $H::rows_by_kinds( $pid_comments, [ 'approval_answer' ] );
$hist_via = '';
foreach ( $hist_comments as $hr ) {
    if ( 'Approver comments' === (string) ( $hr['title'] ?? '' ) ) {
        $hist_via = (string) ( $hr['data']['via'] ?? '' );
    }
}
raa_check(
    'screen comments move to comments_open, consume only the acting approver token, keep sibling token, record via=screen_direct',
    0 === strpos( $redir_comments, 'wp_safe_redirect:' ) && false !== strpos( $redir_comments, 'ph_ra_notice=comments_sent' )
        && 'comments_open' === ( $state_comments['approval_state'] ?? '' )
        && $tok9 && (int) $tok9['used_at'] > 0 && 'comments' === (string) $tok9['used_action']
        && $tok11 && 0 === (int) $tok11['used_at']
        && 'screen_direct' === $hist_via
        && raa_audit_has( 'journalist_approval_comments', 'screen_direct' )
);

// Repeat screen comments are refused while the revision is queued; sibling comments wait for the next round.
$state_before_repeat = $AP::get_state( $pid_comments );
$events_before_repeat = count( (array) ( $GLOBALS['SCHEDULED_EVENTS'] ?? [] ) );
$repeat_comments = $AP::submit_comments_from_screen( $pid_comments, 'Second submit while open', 9, $hash_comments );
$sibling_comments = $AP::submit_comments( $pid_comments, 'tok_' . $pid_comments . '_11', 'Sibling submit while queued', 11 );
$state_after_repeat = $AP::get_state( $pid_comments );
$tok11_after_repeat = null;
foreach ( $AP::get_tokens( $pid_comments ) as $tr ) {
    if ( 11 === (int) $tr['user_id'] ) { $tok11_after_repeat = $tr; }
}
raa_check(
    'repeat screen comments while comments_open are refused (one comment per approver; none queued while revision runs)',
    is_wp_error( $repeat_comments ) && 'approval_comments_duplicate' === $repeat_comments->get_error_code()
        && is_wp_error( $sibling_comments ) && 'approval_revision_running' === $sibling_comments->get_error_code()
        && (int) ( $state_after_repeat['comment_round'] ?? 0 ) === (int) ( $state_before_repeat['comment_round'] ?? 0 )
        && count( (array) ( $state_after_repeat['round_comments'] ?? [] ) ) === count( (array) ( $state_before_repeat['round_comments'] ?? [] ) )
        && count( (array) ( $GLOBALS['SCHEDULED_EVENTS'] ?? [] ) ) === $events_before_repeat
        && $tok11_after_repeat && 0 === (int) $tok11_after_repeat['used_at']
);

$_GET = [ 'page' => $A::PAGE_SLUG, 'post_id' => $pid_comments, 'tab' => 'review' ];
ob_start();
$A::render_page();
$open_html = (string) ob_get_clean();
raa_check(
    'workbench hides direct approval and corrected forms while a comment revision is queued',
    false === strpos( $open_html, 'name="approval_via" value="screen_direct"' )
        && false !== strpos( $open_html, 'A comment revision is queued or running.' )
);

// Corrected version from the screen goes through the normal checks/QA gate and records screen_direct.
$pid_corr  = 608;
$hash_corr = raa_seed_approval_post( $pid_corr, 'corrected-story', '<p>Original reviewed body with <a href="https://news.example/source-1">Source One</a>.</p>' );
$_POST = [
    '_wpnonce'              => 'valid',
    'post_id'               => $pid_corr,
    'approval_action'       => 'corrected',
    'approval_via'          => 'screen_direct',
    'expected_version_hash' => $hash_corr,
    'corrected_title'       => 'Corrected Safety Story',
    'corrected_body'        => '<p>Corrected body with <a href="https://news.example/source-1">Source One</a>.</p>',
    'redirect_to'           => admin_url( 'admin.php?page=' . $A::PAGE_SLUG . '&post_id=' . $pid_corr . '&tab=review' ),
];
$redir_corr = '';
try { $AP::handle_action(); } catch ( Throwable $t ) { $redir_corr = $t->getMessage(); }
$state_corr = $AP::get_state( $pid_corr );
$hist_corr  = $H::rows_by_kinds( $pid_corr, [ 'corrected_version', 'approval_answer' ] );
$via_corr   = false;
foreach ( $hist_corr as $hr ) {
    if ( 'screen_direct' === (string) ( $hr['data']['via'] ?? '' ) ) {
        $via_corr = true;
    }
}
raa_check(
    'screen corrected version is checked, gated and recorded via=screen_direct',
    0 === strpos( $redir_corr, 'wp_safe_redirect:' ) && false !== strpos( $redir_corr, 'ph_ra_notice=' )
        && ! in_array( (string) ( $state_corr['approval_state'] ?? '' ), [ 'awaiting_approval', 'comments_open' ], true )
        && $via_corr
        && raa_audit_has( 'journalist_approval_corrected_submitted', 'screen_direct' )
);

// A corrected version marks the article busy before checks/review; sibling token, screen and mailbox approvals during the run are refused.
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9, 11 ];
$pid_race    = 613;
$hash_race   = raa_seed_approval_post( $pid_race, 'race-story', '<p>Original race body with <a href="https://news.example/source-1">Source One</a>.</p>', [], [ 9, 11 ] );
$race_reply  = 'race_reply_' . $pid_race;
foreach ( ( $wpdb->tables[ $AP::table() ] ?? [] ) as $ri => $rrow ) {
    if ( (int) ( $rrow['post_id'] ?? 0 ) === $pid_race && (int) ( $rrow['user_id'] ?? 0 ) === 11 ) {
        $wpdb->tables[ $AP::table() ][ $ri ]['reply_code_hash'] = hash( 'sha256', $race_reply );
    }
}
$race_seen = [];
add_action( 'presshub_ai_research_corrected_before_review', function ( $rpid, $ruid ) use ( &$race_seen, $pid_race, $hash_race, $race_reply, $AP ) {
    if ( (int) $rpid !== $pid_race ) {
        return;
    }
    $race_seen['token']      = $AP::approve( $rpid, 'tok_' . $rpid . '_11', 11 );
    $race_seen['screen']     = $AP::approve_from_screen( $rpid, 11, $hash_race );
    $race_seen['mail']       = $AP::handle_mailbox_reply( $rpid, $race_reply, 'approve', '', 11 );
    $race_seen['state_mid']  = (string) ( $AP::get_state( $rpid )['approval_state'] ?? '' );
    $race_seen['status_mid'] = (string) ( $GLOBALS['POSTS_STORE'][ $rpid ]['post_status'] ?? '' );
}, 10, 2 );
$GLOBALS['CURRENT_USER_ID'] = 9;
$race_res = $AP::submit_corrected_from_screen( $pid_race, 'Race Corrected Title', '<p>Corrected race body with <a href="https://news.example/source-1">Source One</a>.</p>', 9, $hash_race );
raa_check(
    'sibling approvals during the corrected-version review are refused and the old version never publishes',
    is_array( $race_res ) && 'published' === (string) ( $race_res['outcome'] ?? '' )
        && is_wp_error( $race_seen['token'] ?? null ) && 'approval_state_not_open' === ( $race_seen['token']->get_error_code() ?? '' )
        && is_wp_error( $race_seen['screen'] ?? null ) && 'approval_not_waiting' === ( $race_seen['screen']->get_error_code() ?? '' )
        && is_wp_error( $race_seen['mail'] ?? null ) && 'approval_state_not_open' === ( $race_seen['mail']->get_error_code() ?? '' )
        && 'corrected_pending_gate' === ( $race_seen['state_mid'] ?? '' )
        && 'pending' === ( $race_seen['status_mid'] ?? '' )
        && 'publish' === ( $GLOBALS['POSTS_STORE'][ $pid_race ]['post_status'] ?? '' )
        && false !== strpos( (string) ( $GLOBALS['POSTS_STORE'][ $pid_race ]['post_title'] ?? '' ), 'Race Corrected Title' )
);
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9 ];

// A corrected run that dies mid-way restores the earlier approval state, logs WARNING, audits, and approvals work again.
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9, 11 ];
$pid_die  = 614;
$hash_die = raa_seed_approval_post( $pid_die, 'die-story', '<p>Original die body with <a href="https://news.example/source-1">Source One</a>.</p>', [], [ 9, 11 ] );
$rec_log  = sys_get_temp_dir() . '/presshub-594-log-' . getmypid() . '.log';
@unlink( $rec_log );
PressHub_AI_Logger::set_log_file_path( $rec_log );
add_action( 'presshub_ai_research_corrected_before_review', function ( $rpid ) use ( $pid_die ) {
    if ( (int) $rpid === $pid_die ) {
        throw new RuntimeException( 'Simulated mid-run death' );
    }
}, 10, 2 );
$GLOBALS['CURRENT_USER_ID'] = 9;
$die_res = null; $die_threw = '';
try {
    $die_res = $AP::submit_corrected_from_screen( $pid_die, 'Die Corrected Title', '<p>Corrected die body with <a href="https://news.example/source-1">Source One</a>.</p>', 9, $hash_die );
} catch ( Throwable $t ) {
    $die_threw = $t->getMessage();
}
$state_die = $AP::get_state( $pid_die );
$log_die   = (string) PressHub_AI_Logger::get_recent_logs();
PressHub_AI_Logger::set_log_file_path( null );
@unlink( $rec_log );
$marker_die = (string) get_post_meta( $pid_die, '_presshub_journalist_team_state', true );
$status_die = (string) ( $GLOBALS['POSTS_STORE'][ $pid_die ]['post_status'] ?? '' );
$after_approve = $AP::approve( $pid_die, 'tok_' . $pid_die . '_11', 11 );
raa_check(
    'a corrected run dying mid-way restores the earlier approval state, logs WARNING, audits, and approvals work again',
    '' === $die_threw && is_wp_error( $die_res ) && 'approval_corrected_failed' === $die_res->get_error_code()
        && 'awaiting_approval' === ( $state_die['approval_state'] ?? '' )
        && empty( $state_die['corrected_busy_token'] )
        && '' !== (string) ( $state_die['error'] ?? '' )
        && 'awaiting_approval' === $marker_die
        && 'pending' === $status_die
        && false !== strpos( $log_die, '[WARNING]' )
        && false !== strpos( $log_die, 'Corrected version run did not finish' )
        && raa_audit_has( 'journalist_approval_corrected_recovered', 'Simulated mid-run death' )
        && ! is_wp_error( $after_approve )
        && 'publish' === ( $GLOBALS['POSTS_STORE'][ $pid_die ]['post_status'] ?? '' )
);
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9 ];

// Shutdown fallback, comments_open restoration, gate-stage catch, and refused-correction cleanliness.
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9, 11 ];
$rec_log2 = sys_get_temp_dir() . '/presshub-594-log2-' . getmypid() . '.log';
@unlink( $rec_log2 );
PressHub_AI_Logger::set_log_file_path( $rec_log2 );

// (a) Shutdown fallback during review restores the earlier state and approvals work again.
$pid_shut = 615;
$hash_shut = raa_seed_approval_post( $pid_shut, 'shutdown-review-story', '<p>Shutdown review body with <a href="https://news.example/source-1">Source One</a>.</p>', [], [ 9, 11 ] );
$state_shut = $AP::get_state( $pid_shut );
$state_shut['approval_state']           = 'corrected_pending_gate';
$state_shut['error']                    = '';
$state_shut['corrected_busy_token']     = 'busy_shutdown_615';
$state_shut['corrected_busy_started_at'] = time();
$state_shut['corrected_busy_stage']     = 'review';
$state_shut['corrected_previous_state'] = 'awaiting_approval';
$state_shut['corrected_previous_marker'] = 'awaiting_approval';
$AP::save_state( $pid_shut, $state_shut );
update_post_meta( $pid_shut, '_presshub_journalist_team_state', 'corrected_pending_gate' );
$AP::recover_corrected_on_shutdown( $pid_shut, 9, 'busy_shutdown_615' );
$after_shut = $AP::get_state( $pid_shut );
$marker_shut = (string) get_post_meta( $pid_shut, '_presshub_journalist_team_state', true );
$approve_shut = $AP::approve( $pid_shut, 'tok_' . $pid_shut . '_11', 11 );
raa_check(
    'shutdown fallback during review restores earlier state, clears busy fields, logs/audits and approvals work again',
    'awaiting_approval' === ( $after_shut['approval_state'] ?? '' )
        && 'awaiting_approval' === $marker_shut
        && '' !== (string) ( $after_shut['error'] ?? '' )
        && ! raa_has_corrected_busy_fields( $after_shut )
        && raa_audit_has( 'journalist_approval_corrected_recovered', '"source":"shutdown"' )
        && ! is_wp_error( $approve_shut )
        && 'publish' === ( $GLOBALS['POSTS_STORE'][ $pid_shut ]['post_status'] ?? '' )
);

// (b) Shutdown fallback during the gate marks Held by QA and audits the gate recovery.
$pid_shut_gate = 617;
raa_seed_approval_post( $pid_shut_gate, 'shutdown-gate-story', '<p>Shutdown gate body.</p>', [], [ 9, 11 ] );
$state_sg = $AP::get_state( $pid_shut_gate );
$state_sg['approval_state']           = 'corrected_pending_gate';
$state_sg['error']                    = '';
$state_sg['corrected_busy_token']     = 'busy_shutdown_gate_617';
$state_sg['corrected_busy_started_at'] = time();
$state_sg['corrected_busy_stage']     = 'gate';
$state_sg['corrected_previous_state'] = 'awaiting_approval';
$state_sg['corrected_previous_marker'] = 'awaiting_approval';
$AP::save_state( $pid_shut_gate, $state_sg );
update_post_meta( $pid_shut_gate, '_presshub_journalist_team_state', 'corrected_pending_gate' );
$AP::recover_corrected_on_shutdown( $pid_shut_gate, 9, 'busy_shutdown_gate_617' );
$after_sg = $AP::get_state( $pid_shut_gate );
raa_check(
    'shutdown fallback during the gate moves the article to held_qa with marker held, audit and cleared busy fields',
    'held_qa' === ( $after_sg['approval_state'] ?? '' )
        && 'held' === (string) get_post_meta( $pid_shut_gate, '_presshub_journalist_team_state', true )
        && '' !== (string) ( $after_sg['error'] ?? '' )
        && ! raa_has_corrected_busy_fields( $after_sg )
        && 'pending' === ( $GLOBALS['POSTS_STORE'][ $pid_shut_gate ]['post_status'] ?? '' )
        && raa_audit_has( 'journalist_approval_corrected_gate_recovered', '"source":"shutdown"' )
);

$log2_so_far = (string) PressHub_AI_Logger::get_recent_logs();
raa_check( 'shutdown recovery paths log WARNING lines', false !== strpos( $log2_so_far, '[WARNING]' ) && false !== strpos( $log2_so_far, 'Corrected version run did not finish' ) && false !== strpos( $log2_so_far, 'Corrected version check ended early' ) );

// (c) A comments_open previous state comes back as comments_open.
$pid_shut_open = 616;
raa_seed_approval_post( $pid_shut_open, 'shutdown-open-story', '<p>Shutdown open body.</p>', [], [ 9, 11 ] );
$state_so = $AP::get_state( $pid_shut_open );
$state_so['approval_state']           = 'corrected_pending_gate';
$state_so['error']                    = '';
$state_so['comments_started_at']      = time();
$state_so['corrected_busy_token']     = 'busy_shutdown_open_616';
$state_so['corrected_busy_started_at'] = time();
$state_so['corrected_busy_stage']     = 'review';
$state_so['corrected_previous_state'] = 'comments_open';
$state_so['corrected_previous_marker'] = 'comments_open';
$AP::save_state( $pid_shut_open, $state_so );
update_post_meta( $pid_shut_open, '_presshub_journalist_team_state', 'corrected_pending_gate' );
$AP::recover_corrected_on_shutdown( $pid_shut_open, 9, 'busy_shutdown_open_616' );
$after_so = $AP::get_state( $pid_shut_open );
raa_check(
    'shutdown fallback restores a comments_open previous state and marker, clearing busy fields',
    'comments_open' === ( $after_so['approval_state'] ?? '' )
        && 'comments_open' === (string) get_post_meta( $pid_shut_open, '_presshub_journalist_team_state', true )
        && (int) ( $after_so['comments_started_at'] ?? 0 ) > 0
        && ! raa_has_corrected_busy_fields( $after_so )
);

// (d) Gate-stage Throwable moves the article to held_qa, audits gate failure, logs WARNING.
$pid_gate = 618;
$hash_gate = raa_seed_approval_post( $pid_gate, 'gate-death-story', '<p>Original gate body with <a href="https://news.example/source-1">Source One</a>.</p>', [], [ 9, 11 ] );
add_action( 'presshub_ai_research_corrected_before_gate', function ( $gpid ) use ( $pid_gate ) {
    if ( (int) $gpid === $pid_gate ) {
        throw new RuntimeException( 'Simulated gate death' );
    }
}, 10, 2 );
$GLOBALS['CURRENT_USER_ID'] = 9;
$gate_res = $AP::submit_corrected_from_screen( $pid_gate, 'Gate Corrected Title', '<p>Gate corrected body with <a href="https://news.example/source-1">Source One</a>.</p>', 9, $hash_gate );
$state_gate = $AP::get_state( $pid_gate );
raa_check(
    'a Throwable in the gate stage moves the article to held_qa, clears busy fields, audits gate failure and logs WARNING',
    is_wp_error( $gate_res ) && 'approval_corrected_failed' === $gate_res->get_error_code()
        && 'held_qa' === ( $state_gate['approval_state'] ?? '' )
        && 'held' === (string) get_post_meta( $pid_gate, '_presshub_journalist_team_state', true )
        && ! raa_has_corrected_busy_fields( $state_gate )
        && 'pending' === ( $GLOBALS['POSTS_STORE'][ $pid_gate ]['post_status'] ?? '' )
        && raa_audit_has( 'journalist_approval_corrected_gate_failed', 'Simulated gate death' )
        && raa_audit_has( 'journalist_approval_corrected_gate_failed', '"result_state":"held_qa"' )
        && raa_audit_has( 'journalist_approval_corrected_gate_failed', '"moved_to_held":true' )
        && false !== strpos( (string) PressHub_AI_Logger::get_recent_logs(), 'Corrected version run failed after the draft was saved' )
);

// (e) A deterministic check refusal leaves no busy fields behind.
$pid_refuse = 619;
$hash_refuse = raa_seed_approval_post( $pid_refuse, 'refuse-death-story', '<p>Original refuse body.</p>', [], [ 9, 11 ] );
$refuse = $AP::submit_corrected_from_screen( $pid_refuse, 'Refused Corrected Title', '<p>Bad <a href="https://evil.example/unverified">link</a>.</p>', 9, $hash_refuse );
$state_refuse = $AP::get_state( $pid_refuse );
raa_check(
    'a refused corrected version leaves no corrected_busy_* fields and stays held_qa',
    is_array( $refuse ) && 'failed' === (string) ( $refuse['outcome'] ?? '' )
        && 'held_qa' === ( $state_refuse['approval_state'] ?? '' )
        && 'held' === (string) get_post_meta( $pid_refuse, '_presshub_journalist_team_state', true )
        && ! raa_has_corrected_busy_fields( $state_refuse )
);
PressHub_AI_Logger::set_log_file_path( null );
@unlink( $rec_log2 );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9 ];

// #595: Approve and Corrected are refused on all three paths while a comment revision is queued/running.
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9, 11 ];
$pid_lock  = 620;
$hash_lock = raa_seed_approval_post( $pid_lock, 'revision-lock-story', '<p>Revision lock body with <a href="https://news.example/source-1">Source One</a>.</p>', [], [ 9, 11 ] );
$state_lock = $AP::get_state( $pid_lock );
$state_lock['approval_state']    = 'comments_open';
$state_lock['comment_round']     = 1;
$state_lock['comments_started_at'] = time();
$state_lock['comments_queued']   = [ $pid_lock, 9, 1 ];
$state_lock['round_comments']    = [
    [ 'comment_id' => 'c_1_9_1', 'approver_id' => 9, 'round' => 1, 'version_hash' => $hash_lock, 'text' => 'Revise intro.', 'at' => time(), 'via' => 'screen_direct' ],
];
$AP::save_state( $pid_lock, $state_lock );
update_post_meta( $pid_lock, '_presshub_journalist_team_state', 'comments_open' );
$lock_reply_code = 'lock_reply_' . $pid_lock;
foreach ( ( $wpdb->tables[ $AP::table() ] ?? [] ) as $li => $lrow ) {
    if ( (int) ( $lrow['post_id'] ?? 0 ) === $pid_lock && (int) ( $lrow['user_id'] ?? 0 ) === 11 ) {
        $wpdb->tables[ $AP::table() ][ $li ]['reply_code_hash'] = hash( 'sha256', $lock_reply_code );
    }
}
$GLOBALS['CURRENT_USER_ID'] = 11;
$lock_token = 'tok_' . $pid_lock . '_11';
$lock_results = [
    'token_approve'     => $AP::approve( $pid_lock, $lock_token, 11 ),
    'token_corrected'   => $AP::submit_corrected( $pid_lock, $lock_token, 'Locked Corrected', '<p>Locked corrected body.</p>', 11 ),
    'screen_approve'    => $AP::approve_from_screen( $pid_lock, 11, $hash_lock ),
    'screen_corrected'  => $AP::submit_corrected_from_screen( $pid_lock, 'Locked Corrected', '<p>Locked corrected body.</p>', 11, $hash_lock ),
    'mail_approve'      => $AP::handle_mailbox_reply( $pid_lock, $lock_reply_code, 'approve', '', 11 ),
    'mail_corrected'    => $AP::handle_mailbox_reply( $pid_lock, $lock_reply_code, 'corrected', '<p>Locked corrected body.</p>', 11 ),
];
$lock_all_refused = true;
foreach ( $lock_results as $lr ) {
    if ( ! is_wp_error( $lr ) || 'approval_revision_running' !== $lr->get_error_code() || false === stripos( $lr->get_error_message(), 'comment revision' ) ) {
        $lock_all_refused = false;
    }
}
$state_after_lock = $AP::get_state( $pid_lock );
$tok11_lock = null;
foreach ( $AP::get_tokens( $pid_lock ) as $tr ) {
    if ( 11 === (int) $tr['user_id'] ) { $tok11_lock = $tr; }
}
raa_check(
    'token, screen and mailbox Approve/Corrected are refused with a clear reason while a comment revision is queued',
    $lock_all_refused
        && 'comments_open' === ( $state_after_lock['approval_state'] ?? '' )
        && 1 === (int) ( $state_after_lock['comment_round'] ?? 0 )
        && count( (array) ( $state_after_lock['round_comments'] ?? [] ) ) === 1
        && 'pending' === ( $GLOBALS['POSTS_STORE'][ $pid_lock ]['post_status'] ?? '' )
        && $tok11_lock && 0 === (int) $tok11_lock['used_at']
);
$_GET = [ 'page' => $A::PAGE_SLUG, 'post_id' => $pid_lock, 'tab' => 'review' ];
ob_start();
$A::render_page();
$lock_html = (string) ob_get_clean();
raa_check(
    'workbench does not offer Approve or Corrected while a comment revision is queued',
    false === strpos( $lock_html, 'name="approval_via" value="screen_direct"' )
        && false === strpos( $lock_html, 'name="approval_action" value="approve"' )
        && false === strpos( $lock_html, 'name="approval_action" value="corrected"' )
        && false !== strpos( $lock_html, 'A comment revision is queued or running.' )
);
$box_lock = $AP::render_box( get_post( $pid_lock ), $lock_token );
raa_check(
    'post-editor approval box hides Approve/Corrected forms and shows the revision note while a comment revision is queued',
    false === strpos( $box_lock, 'name="approval_action" value="approve"' )
        && false === strpos( $box_lock, 'name="approval_action" value="corrected"' )
        && false !== strpos( $box_lock, 'A comment revision is queued or running.' )
);
raa_check(
    'is_comment_revision_running requires comments_open and either queued or started half, ignoring leftover queued outside comments_open',
    true === $AP::is_comment_revision_running( [ 'approval_state' => 'comments_open', 'comments_queued' => [ 1, 2, 3 ] ] )
        && true === $AP::is_comment_revision_running( [ 'approval_state' => 'comments_open', 'comments_started_at' => time() ] )
        && false === $AP::is_comment_revision_running( [ 'approval_state' => 'awaiting_approval', 'comments_queued' => [ 1, 2, 3 ] ] )
);
$pid_queued_only  = 621;
raa_seed_approval_post( $pid_queued_only, 'queued-only-story', '<p>Queued only body.</p>', [], [ 9, 11 ] );
$state_qo = $AP::get_state( $pid_queued_only );
$state_qo['approval_state'] = 'comments_open';
$state_qo['comments_queued'] = [ $pid_queued_only, 9, 1 ];
unset( $state_qo['comments_started_at'] );
$AP::save_state( $pid_queued_only, $state_qo );
update_post_meta( $pid_queued_only, '_presshub_journalist_team_state', 'comments_open' );
$qo_res = $AP::approve( $pid_queued_only, 'tok_' . $pid_queued_only . '_11', 11 );
raa_check( 'queued-only comment revision (no comments_started_at) still refuses token approve', is_wp_error( $qo_res ) && 'approval_revision_running' === $qo_res->get_error_code() );

$pid_started_only  = 622;
$hash_started_only = raa_seed_approval_post( $pid_started_only, 'started-only-story', '<p>Started only body.</p>', [], [ 9, 11 ] );
$state_so = $AP::get_state( $pid_started_only );
$state_so['approval_state'] = 'comments_open';
$state_so['comments_started_at'] = time();
unset( $state_so['comments_queued'] );
$AP::save_state( $pid_started_only, $state_so );
update_post_meta( $pid_started_only, '_presshub_journalist_team_state', 'comments_open' );
$so_res = $AP::approve_from_screen( $pid_started_only, 11, $hash_started_only );
raa_check( 'started-only comment revision (no comments_queued) still refuses screen approve', is_wp_error( $so_res ) && 'approval_revision_running' === $so_res->get_error_code() );

$pid_leftover  = 623;
$hash_leftover = raa_seed_approval_post( $pid_leftover, 'leftover-queue-story', '<p>Leftover queue body.</p>', [], [ 9, 11 ] );
$state_lo = $AP::get_state( $pid_leftover );
$state_lo['approval_state'] = 'awaiting_approval';
$state_lo['comments_queued'] = [ $pid_leftover, 9, 1 ];
$AP::save_state( $pid_leftover, $state_lo );
update_post_meta( $pid_leftover, '_presshub_journalist_team_state', 'awaiting_approval' );
$lo_res = $AP::approve_from_screen( $pid_leftover, 9, $hash_leftover );
raa_check(
    'awaiting_approval with leftover comments_queued still allows approval',
    ! is_wp_error( $lo_res ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $pid_leftover ]['post_status'] ?? '' )
);

$_GET = [];
$GLOBALS['CURRENT_USER_ID'] = 9;
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9 ];

// Token paths remain strict and unchanged (valid single-use token works; empty token stays missing).
$pid_tok  = 609;
$hash_tok = raa_seed_approval_post( $pid_tok, 'token-story', '<p>Token story body with <a href="https://news.example/source-1">Source One</a>.</p>' );
$r_tok_approve = $AP::approve( $pid_tok, 'tok_' . $pid_tok . '_9', 9 );
$empty_comments = $AP::submit_comments( $pid_unknown, '', 'x', 9 );
$empty_corrected = $AP::submit_corrected( $pid_unknown, '', 'T', '<p>B</p>', 9 );
raa_check(
    'token approval still works with its single-use token and empty tokens stay approval_token_missing',
    ! is_wp_error( $r_tok_approve ) && 'publish' === ( $GLOBALS['POSTS_STORE'][ $pid_tok ]['post_status'] ?? '' )
        && is_wp_error( $empty_comments ) && 'approval_token_missing' === $empty_comments->get_error_code()
        && is_wp_error( $empty_corrected ) && 'approval_token_missing' === $empty_corrected->get_error_code()
        && raa_audit_has( 'journalist_approval_approve_published', '"via":"screen"' )
);

// 6c. Commission restrict/idempotency, full list + pagination, batched questions, bounded history/tab loads.
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts' ];
$GLOBALS['CURRENT_USER_ID']   = 10;
$GLOBALS['NONCE_VALID']       = true;
$_POST = [ '_wpnonce' => 'valid', 'title' => 'Not Allowed Topic', 'instructions' => 'x' ];
$comm_not_approver = false;
try { $A::handle_commission(); } catch ( Throwable $t ) { $comm_not_approver = 0 === strpos( $t->getMessage(), 'wp_die' ); }
raa_check( 'handle_commission refuses a briefing editor who is not an active Research approver', $comm_not_approver );
$_GET = [ 'page' => $A::PAGE_SLUG ];
ob_start();
$A::render_page();
$nonapprover_list = (string) ob_get_clean();
raa_check( 'commission form is hidden from a non-approver editor', false === strpos( $nonapprover_list, 'name="action" value="' . $A::COMMISSION_ACTION . '"' ) && false !== strpos( $nonapprover_list, 'Only a configured Research approver can commission' ) );

$GLOBALS['CURRENT_USER_ID'] = 9;
$state_before_dup = $RA::get_run_state( $today );
$topics_before_dup = count( (array) ( $state_before_dup['topics'] ?? [] ) );
$_POST = [ '_wpnonce' => 'valid', 'title' => 'Water Desalination Plan', 'instructions' => 'Duplicate submit.' ];
$dup_redirect = '';
try { $A::handle_commission(); } catch ( Throwable $t ) { $dup_redirect = $t->getMessage(); }
$state_after_dup = $RA::get_run_state( $today );
raa_check(
    'handle_commission rejects a duplicate same-day title (idempotency)',
    0 === strpos( $dup_redirect, 'wp_safe_redirect:' ) && false !== strpos( $dup_redirect, 'ph_ra_error' )
        && $topics_before_dup === count( (array) ( $state_after_dup['topics'] ?? [] ) )
);
$_POST = [];

$bulk_ids = [];
for ( $i = 1; $i <= 30; $i++ ) {
    $bid = 800 + $i;
    $bulk_ids[] = $bid;
    $bdate = '2026-10-' . sprintf( '%02d', $i );
    $GLOBALS['POSTS_STORE'][ $bid ] = [
        'ID' => $bid, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Bulk Research Story ' . $i,
        'post_content' => '<p>Bulk body.</p>', 'post_excerpt' => 'Bulk summary.', 'post_date' => $bdate . ' 08:00:00',
    ];
    $GLOBALS['POST_META_STORE'][ $bid ] = [
        '_presshub_research_article_date'      => $bdate,
        '_presshub_research_article_topic_key' => 'bulk-' . $i,
        '_presshub_research_article_story_key' => 'bulk-' . $i,
        '_presshub_journalist_team_state'      => 'published',
    ];
}
$GLOBALS['GET_POSTS_RESULT'] = array_merge( [ $pid, $old_pid ], $bulk_ids );
$wpdb->queries = [];
$all_collected = $A::collect_articles();
$q_queries = array_values( array_filter( $wpdb->queries, static function ( $q ) { return is_string( $q ) && false !== strpos( $q, 'journalist_questions' ); } ) );
raa_check(
    'collect_articles includes all research posts without a 200 cap and batches pending questions once',
    in_array( 'Bulk Research Story 30', array_column( $all_collected, 'title' ), true ) && count( $all_collected ) >= 31 && count( $q_queries ) <= 1
);

$_GET = [ 'page' => $A::PAGE_SLUG ];
ob_start();
$A::render_page();
$page1 = (string) ob_get_clean();
raa_check(
    'master list reports total and paginates the full set',
    false !== strpos( $page1, 'Showing 1–' ) && false !== strpos( $page1, ' of ' ) && false !== strpos( $page1, 'paged=2' )
);
$_GET = [ 'page' => $A::PAGE_SLUG, 's' => 'Bulk Research Story 30' ];
ob_start();
$A::render_page();
$search_page = (string) ob_get_clean();
raa_check( 'search over the full set finds an older research post and reports the match count', false !== strpos( $search_page, 'Bulk Research Story 30' ) && false !== strpos( $search_page, 'Showing 1–1 of 1' ) );

// Timeline uses bounded paged light history (no unbounded SELECT * scan) and only page rows reload data.
$pid_tl = 610;
$hash_tl = raa_seed_approval_post( $pid_tl, 'timeline-story', '<p>Timeline body.</p>' );
for ( $i = 1; $i <= 55; $i++ ) {
    $H::record_decision( [ 'post_id' => $pid_tl, 'role' => 'orchestrator', 'round' => 1, 'title' => 'Decision ' . $i, 'content' => 'Step ' . $i ] );
}
$wpdb->queries = [];
$_GET = [ 'page' => $A::PAGE_SLUG, 'post_id' => $pid_tl, 'tab' => 'timeline' ];
ob_start();
$A::render_page();
$tl_page1 = (string) ob_get_clean();
$tl_queries = array_values( array_filter( $wpdb->queries, static function ( $q ) {
    return is_string( $q ) && false !== strpos( $q, 'journalist_team_history' ) && false !== strpos( $q, 'LIMIT 50' );
} ) );
$tl_full_queries = array_values( array_filter( $wpdb->queries, static function ( $q ) {
    return is_string( $q ) && false !== strpos( $q, 'journalist_team_history' ) && 1 === preg_match( '/SELECT\s+\*\s+FROM\s+\S*presshub_journalist_team_history/i', $q );
} ) );
raa_check(
    'timeline loads history once per page: one bounded light page, no unbounded SELECT * history query',
    false !== strpos( $tl_page1, 'Page 1 of 2' ) && false !== strpos( $tl_page1, 'tl_page=2' ) && 1 === count( $tl_queries )
        && empty( $tl_full_queries )
        && false === strpos( $tl_page1, 'Decision 1<' )
);

// Review tab must not load the full work_request evidence blob; mail tab loads the mail store once.
$wpdb->queries = [];
$_GET = [ 'page' => $A::PAGE_SLUG, 'post_id' => $pid, 'tab' => 'review' ];
ob_start();
$A::render_page();
ob_end_clean();
$wr_queries = array_values( array_filter( $wpdb->queries, static function ( $q ) {
    return is_string( $q ) && false !== strpos( $q, 'journalist_team_history' ) && false !== strpos( $q, "kind = 'work_request'" );
} ) );
$wr_history_queries = array_values( array_filter( $wpdb->queries, static function ( $q ) {
    return is_string( $q ) && false !== strpos( $q, 'journalist_team_history' );
} ) );
raa_check( 'workbench review tab does not query the full work_request evidence row', empty( $wr_queries ) );
raa_check( 'workbench review tab loads no history rows (uses post meta + light package only)', empty( $wr_history_queries ) );
$light_pkg = $AP::approval_package( $pid, null, false );
raa_check( 'light review approval package still names the reviewed version hash', (string) ( $light_pkg['version_hash'] ?? '' ) === (string) ( $AP::get_state( $pid )['version_hash'] ?? '' ) && (string) ( $light_pkg['version_hash'] ?? '' ) !== '' );

$wpdb->queries = [];
$_GET = [ 'page' => $A::PAGE_SLUG, 'post_id' => $pid, 'tab' => 'mail' ];
ob_start();
$A::render_page();
ob_end_clean();
$mail_queries = array_values( array_filter( $wpdb->queries, static function ( $q ) {
    return is_string( $q ) && false !== strpos( $q, 'approval_mail' );
} ) );
raa_check( 'workbench mail tab loads the approval mail store once', count( $mail_queries ) <= 1 );

// Question asked before a working post exists is answerable on the workbench.
$q_before = $Q::ask( [
    'post_id'   => 0,
    'date'      => $today,
    'topic_key' => 'pre-post-fail',
    'work_key'  => $today . ':pre-post-fail',
    'question'  => 'Should we include the tariff table?',
    'reason'    => 'Need editor choice before drafting.',
    'blocking'  => false,
] );
$GLOBALS['CURRENT_USER_ID'] = 9;
$_GET = [ 'page' => $A::PAGE_SLUG, 'date' => $today, 'slug' => 'pre-post-fail', 'tab' => 'review' ];
ob_start();
$A::render_page();
$pp_q_html = (string) ob_get_clean();
raa_check(
    'workbench shows the answer form for a pre-post question (post_id 0)',
    ! is_wp_error( $q_before ) && false !== strpos( $pp_q_html, 'Should we include the tariff table?' ) && false !== strpos( $pp_q_html, 'name="question_id"' )
);

$_GET = [];
$_POST = [];
$GLOBALS['GET_POSTS_RESULT'] = [ $pid, $old_pid ];
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_approvers'] = [ 9 ];

// 7. Daily Briefing Hub no longer renders the Research articles card.
$hub_admin = new PressHub_AI_Briefing_Admin();
ob_start();
$hub_admin->render_hub_page( $today );
$hub_page_html = (string) ob_get_clean();
raa_check( 'Daily Briefing Hub no longer renders presshub-research-articles-card', false === strpos( $hub_page_html, 'presshub-research-articles-card' ) );

echo $failures > 0 ? "ResearchArticlesAdminTest: {$checks} checks, {$failures} failed.\n" : "ResearchArticlesAdminTest: ALL {$checks} CHECKS PASSED\nOK\n";
exit( $failures > 0 ? 1 : 0 );
