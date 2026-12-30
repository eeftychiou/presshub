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
$non_approver_res = method_exists( $AP, 'approve_from_screen' ) ? $AP::approve_from_screen( $pid, 10 ) : new WP_Error( 'missing', 'missing' );
raa_check( 'approve_from_screen rejects non-approver editor', is_wp_error( $non_approver_res ) && 'approval_wrong_user' === $non_approver_res->get_error_code() );

$direct_approve = method_exists( $AP, 'approve_from_screen' ) ? $AP::approve_from_screen( $pid, 9 ) : new WP_Error( 'missing', 'missing' );
$tok_after      = $AP::get_tokens( $pid );
raa_check(
    'approve_from_screen succeeds for active approver without email token and invalidates outstanding tokens',
    ! is_wp_error( $direct_approve )
        && 'publish' === ( $GLOBALS['POSTS_STORE'][ $pid ]['post_status'] ?? '' )
        && ! empty( $tok_after[0]['used_at'] )
);

// 7. Daily Briefing Hub no longer renders the Research articles card.
$hub_admin = new PressHub_AI_Briefing_Admin();
ob_start();
$hub_admin->render_hub_page( $today );
$hub_page_html = (string) ob_get_clean();
raa_check( 'Daily Briefing Hub no longer renders presshub-research-articles-card', false === strpos( $hub_page_html, 'presshub-research-articles-card' ) );

echo $failures > 0 ? "ResearchArticlesAdminTest: {$checks} checks, {$failures} failed.\n" : "ResearchArticlesAdminTest: ALL {$checks} CHECKS PASSED\nOK\n";
exit( $failures > 0 ? 1 : 0 );
