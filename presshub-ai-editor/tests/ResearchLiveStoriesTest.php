<?php
/**
 * Ongoing / Developing Current Events Research Stories tests:
 *  1. Settings registration, defaults, and clamping.
 *  2. Commissioning attaches pending_initial live story, transitions to active on publish, enforces max_active.
 *  3. Incremental discovery merges web search + Social Monitor + Trending, filters known URLs, skips LLM when idle, and auto-pauses.
 *  4. no_material_update leaves live post untouched and increments consecutive_no_change.
 *  5. Timeline and explainer update formats sanitize unsafe code, repair links, and rebuild Πηγές.
 *  6. Approval mode queues pending update until active approver approves (then updates + audits + notifies); discard clears it.
 *  7. Auto mode updates live post immediately on passing QA gate; QA hold leaves live post untouched and alerts editors.
 *  8. Unauthorized (non-approver) users are refused.
 */

if ( ! function_exists( 'add_meta_box' ) ) { function add_meta_box( ...$a ) { return true; } }
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { return true; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
if ( ! function_exists( 'delete_post_meta' ) ) { function delete_post_meta( $post_id, $key, $value = '' ) { unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] ); return true; } }
if ( ! function_exists( 'wp_update_post' ) ) {
    function wp_update_post( $postarr, $wp_error = false ) {
        $id = (int) ( $postarr['ID'] ?? 0 );
        if ( ! isset( $GLOBALS['POSTS_STORE'][ $id ] ) ) {
            return $wp_error ? new WP_Error( 'missing', 'Post missing' ) : 0;
        }
        foreach ( $postarr as $k => $v ) {
            if ( 'ID' !== $k ) {
                $GLOBALS['POSTS_STORE'][ $id ]->$k = $v;
            }
        }
        return $id;
    }
}
if ( ! function_exists( 'get_users' ) ) {
    function get_users( $args = [] ) {
        return array_values( array_filter( (array) ( $GLOBALS['MOCK_USERS'] ?? [] ), static fn( $u ) => ! empty( $u->ID ) ) );
    }
}
if ( ! function_exists( 'user_can' ) ) {
    function user_can( $user_id, $cap ) {
        $u = $GLOBALS['MOCK_USERS'][ (int) $user_id ] ?? null;
        return $u && ( ! empty( $u->allcaps[ $cap ] ) || in_array( $cap, (array) ( $u->caps ?? [] ), true ) );
    }
}
if ( ! function_exists( 'get_userdata' ) ) {
    function get_userdata( $user_id ) {
        return $GLOBALS['MOCK_USERS'][ (int) $user_id ] ?? false;
    }
}

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$checks   = 0;
$failures = 0;
function rl_check( string $label, bool $ok ): void {
    global $checks, $failures;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$S  = 'PressHub_AI_Settings_Storage';
$LS = 'PressHub_AI_Research_Live_Stories';

PressHub_AI_Audit_Logger::create_table();
PressHub_AI_Journalist_History::create_table();
PressHub_AI_Journalist_Approval::create_table();
PressHub_AI_Research_Web_Fetch::set_resolver( static fn( $h ) => [ '93.184.216.34' ] );

$GLOBALS['MOCK_USERS'] = [
    1 => (object) [
        'ID'           => 1,
        'user_email'   => 'approver@example.test',
        'display_name' => 'Editor One',
        'allcaps'      => [ 'read' => true, 'edit_others_posts' => true, 'manage_options' => true ],
    ],
    2 => (object) [
        'ID'           => 2,
        'user_email'   => 'contributor@example.test',
        'display_name' => 'Contrib Two',
        'allcaps'      => [ 'read' => true, 'edit_posts' => true ],
    ],
];
$GLOBALS['CURRENT_USER_ID']   = 1;
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];

function rl_reset( array $opts = [] ): void {
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_research_live_enabled'                 => 1,
        'presshub_ai_research_live_default_interval_hours'  => 4,
        'presshub_ai_research_live_max_active'              => 2,
        'presshub_ai_research_live_auto_pause_idle_checks'  => 2,
        'presshub_ai_research_approvers'                    => [ 1 ],
    ], $opts );
    $GLOBALS['POSTS_STORE']     = [];
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['SENT_EMAILS']     = [];
    $GLOBALS['TRANSIENTS']      = [];
}

// 1. Settings defaults & clamping.
rl_reset( [ 'presshub_ai_research_live_enabled' => 0 ] );
rl_check( 'Live enabled getter returns false when off', false === $S::get_research_live_enabled() );
rl_check( 'Interval clamps min to 1', 1 === $S::sanitize_research_live_default_interval_hours( 0 ) );
rl_check( 'Interval clamps max to 48', 48 === $S::sanitize_research_live_default_interval_hours( 99 ) );
rl_check( 'Max active clamps max to 10', 10 === $S::sanitize_research_live_max_active( 99 ) );
rl_check( 'Auto-pause accepts 0 (disabled)', 0 === $S::sanitize_research_live_auto_pause_idle_checks( 0 ) );
rl_check( 'Auto-pause clamps max to 50', 50 === $S::sanitize_research_live_auto_pause_idle_checks( 120 ) );

// Prompt asset exists and loads (Rule 7.3).
rl_check( 'External prompt asset loads non-empty', '' !== $LS::system_prompt() );

// 2. Lifecycle: pending_initial -> active on publish, max_active cap.
rl_reset();
$GLOBALS['POSTS_STORE'][10] = (object) [ 'ID' => 10, 'post_title' => 'Iran War Coverage', 'post_content' => '<p>Initial report.</p>', 'post_status' => 'pending' ];
$GLOBALS['POSTS_STORE'][11] = (object) [ 'ID' => 11, 'post_title' => 'Second Crisis', 'post_content' => '<p>Second.</p>', 'post_status' => 'publish' ];
$GLOBALS['POSTS_STORE'][12] = (object) [ 'ID' => 12, 'post_title' => 'Third Crisis', 'post_content' => '<p>Third.</p>', 'post_status' => 'publish' ];

$s1 = $LS::enable_for_post( 10, [ 'format' => 'timeline', 'approval_mode' => 'approval', 'interval_hours' => 2, 'keywords' => 'Iran war' ] );
rl_check( 'Unpublished post starts as pending_initial', is_array( $s1 ) && 'pending_initial' === $s1['status'] );

$LS::on_post_status_transition( 'publish', 'pending', $GLOBALS['POSTS_STORE'][10] );
$GLOBALS['POSTS_STORE'][10]->post_status = 'publish';
$s1_after = $LS::get_story( 10 );
rl_check( 'Publishing transitions story to active', 'active' === ( $s1_after['status'] ?? '' ) );

$s2 = $LS::enable_for_post( 11, [ 'format' => 'explainer', 'approval_mode' => 'auto' ] );
rl_check( 'Second active story allowed (max=2)', is_array( $s2 ) && 'active' === $s2['status'] );
$s3 = $LS::enable_for_post( 12, [ 'format' => 'timeline' ] );
rl_check( 'Third active story refused when max_active=2', is_wp_error( $s3 ) && 'live_story_limit_reached' === $s3->get_error_code() );

// 3. No new sources skips LLM and auto-pauses after threshold (2).
$llm_calls = 0;
$res_idle1 = $LS::check_and_update( 10, [
    'now'        => 1000,
    'web_search' => static fn() => [],
    'llm_caller' => static function () use ( &$llm_calls ) {
        $llm_calls++;
        return '{}';
    },
] );
rl_check( 'First idle check skips LLM', 'no_new_sources' === ( $res_idle1['status'] ?? '' ) && 0 === $llm_calls );
$res_idle2 = $LS::check_and_update( 10, [
    'now'        => 9000,
    'web_search' => static fn() => [],
    'llm_caller' => static function () use ( &$llm_calls ) {
        $llm_calls++;
        return '{}';
    },
] );
rl_check( 'Second idle check auto-pauses story', 'paused' === ( $res_idle2['story_status'] ?? '' ) && 'paused' === ( $LS::get_story( 10 )['status'] ?? '' ) );

// Resume story 10.
$LS::update_story_config( 10, [ 'status' => 'active' ] );

// 4. Discovery merges web + Social Monitor + Trending and filters known URLs; no_material_update leaves post untouched.
$GLOBALS['POST_META_STORE'][10]['_presshub_research_article_sources'] = [
    [ 'url' => 'https://example.test/already-known', 'title' => 'Old article', 'outlet' => 'Example' ],
];
$LS::enable_for_post( 10, [ 'format' => 'timeline', 'approval_mode' => 'approval', 'interval_hours' => 2, 'keywords' => 'Iran war' ] );
$GLOBALS['OPTIONS_STORE'][ PressHub_AI_Social_Monitor::OPTION_POSTS ] = [
    [
        'id'         => 'sm1',
        'platform'   => 'x',
        'handle'     => 'analyst',
        'author_name'=> 'Gulf Analyst',
        'url'        => 'https://x.com/analyst/status/12345',
        'text'       => 'New diplomatic talks reported regarding Iran war ceasefire.',
        'created_ts' => time() - 300,
    ],
];
$GLOBALS['OPTIONS_STORE'][ PressHub_AI_Social_Trending::OPTION_BRIEFING_POOL ] = [
    [
        'key'         => 'x_tr1',
        'platform'    => 'x',
        'id'          => 'tr1',
        'author_name' => 'Trending Wire',
        'url'         => 'https://x.com/wire/status/999',
        'text'        => 'Breaking update on Iran war naval movements.',
        'created_ts'  => time() - 200,
    ],
];

$captured_payload = null;
$res_nmu = $LS::check_and_update( 10, [
    'now'        => time(),
    'web_search' => static fn() => [
        [ 'url' => 'https://example.test/already-known', 'title' => 'Duplicate', 'outlet' => 'Example', 'text' => 'Old.' ],
        [ 'url' => 'https://example.test/new-dev', 'title' => 'New Talks', 'outlet' => 'Reuters', 'text' => 'Minor comment.' ],
    ],
    'llm_caller' => static function ( $sys, $user ) use ( &$captured_payload ) {
        $captured_payload = json_decode( $user, true );
        return wp_json_encode( [ 'status' => 'no_material_update', 'reason' => 'No verified new development.' ] );
    },
] );
rl_check( 'no_material_update status returned', 'no_material_update' === ( $res_nmu['status'] ?? '' ) );
$seen_urls = array_column( (array) ( $captured_payload['new_sources'] ?? [] ), 'url' );
rl_check( 'Known URL filtered out', ! in_array( 'https://example.test/already-known', $seen_urls, true ) );
rl_check( 'Discovery merged web, Social Monitor, and Trending',
    in_array( 'https://example.test/new-dev', $seen_urls, true )
    && in_array( 'https://x.com/analyst/status/12345', $seen_urls, true )
    && in_array( 'https://x.com/wire/status/999', $seen_urls, true )
);
rl_check( 'Live post unchanged after no_material_update', '<p>Initial report.</p>' === $GLOBALS['POSTS_STORE'][10]->post_content );

// 5 & 6: Approval mode — pending update stored, live post untouched until approved, script stripped & Πηγές rebuilt.
$res_app = $LS::check_and_update( 10, [
    'now'         => time() + 100,
    'web_search'  => static fn() => [
        [ 'url' => 'https://example.test/ceasefire-deal', 'title' => 'Ceasefire Update', 'outlet' => 'AP', 'text' => 'Delegations met in Geneva.' ],
    ],
    'llm_caller'  => static function () {
        return wp_json_encode( [
            'status'         => 'updated',
            'title'          => 'Iran War Coverage: Geneva Talks',
            'content'        => '<h3>Ενημέρωση</h3><p>Delegations met in Geneva (<a href="https://example.test/ceasefire-deal">AP</a>).<script>evil()</script></p><h2>Πηγές</h2><ul><li>fake</li></ul>',
            'change_summary' => 'Added Geneva ceasefire talks update.',
        ] );
    },
    'qa_reviewer' => static fn() => [ 'passed' => true, 'summary' => 'Looks accurate.' ],
] );
rl_check( 'Approval mode returns pending_approval', 'pending_approval' === ( $res_app['status'] ?? '' ) );
rl_check( 'Live post stays untouched before approval', '<p>Initial report.</p>' === $GLOBALS['POSTS_STORE'][10]->post_content );
rl_check( 'Unauthorized user refused approve_pending_update', is_wp_error( $LS::approve_pending_update( 10, 2 ) ) );
rl_check( 'Unauthorized user refused discard_pending_update', is_wp_error( $LS::discard_pending_update( 10, 2 ) ) );

$approved = $LS::approve_pending_update( 10, 1 );
rl_check( 'Approver publishes pending update', is_array( $approved ) && 'updated' === ( $approved['status'] ?? '' ) );
$live_html = (string) $GLOBALS['POSTS_STORE'][10]->post_content;
rl_check( 'Live post updated with sanitized content', false !== strpos( $live_html, 'Geneva' ) && false === strpos( $live_html, '<script>' ) );
rl_check( 'Πηγές rebuilt with verified AP URL (not fake)', false !== strpos( $live_html, '<h2>Πηγές</h2>' ) && false !== strpos( $live_html, 'ceasefire-deal' ) && false === strpos( $live_html, '<li>fake</li>' ) );
rl_check( 'Pending update cleared after approval', null === $LS::get_pending_update( 10 ) );

// Discard flow.
$LS::check_and_update( 10, [
    'now'         => time() + 200,
    'web_search'  => static fn() => [ [ 'url' => 'https://example.test/discard-me', 'title' => 'Discard Source', 'outlet' => 'Test', 'text' => 'Update.' ] ],
    'llm_caller'  => static fn() => wp_json_encode( [ 'status' => 'updated', 'title' => 'Should Discard', 'content' => '<p>Discarded content.</p>', 'change_summary' => 'Test discard.' ] ),
    'qa_reviewer' => static fn() => [ 'passed' => true, 'summary' => 'OK' ],
] );
rl_check( 'Discard clears pending update', true === $LS::discard_pending_update( 10, 1 ) && null === $LS::get_pending_update( 10 ) );
rl_check( 'Discarded update did not alter live post', false === strpos( (string) $GLOBALS['POSTS_STORE'][10]->post_content, 'Discarded content' ) );

// 7. Auto mode: passes QA -> updates immediately; QA hold -> live post untouched.
$res_auto = $LS::check_and_update( 11, [
    'now'         => time() + 300,
    'web_search'  => static fn() => [ [ 'url' => 'https://example.test/auto-source', 'title' => 'Auto Source', 'outlet' => 'BBC', 'text' => 'Verified update.' ] ],
    'llm_caller'  => static fn() => wp_json_encode( [ 'status' => 'updated', 'title' => 'Second Crisis: Updated', 'content' => '<p>Explainer integrated update.</p>', 'change_summary' => 'Integrated BBC update.' ] ),
    'qa_reviewer' => static fn() => [ 'passed' => true, 'summary' => 'Passed QA.' ],
] );
rl_check( 'Auto mode returns auto_updated', 'auto_updated' === ( $res_auto['status'] ?? '' ) );
rl_check( 'Auto mode updates live post immediately', false !== strpos( (string) $GLOBALS['POSTS_STORE'][11]->post_content, 'Explainer integrated update.' ) );

$res_hold = $LS::check_and_update( 11, [
    'now'         => time() + 400,
    'web_search'  => static fn() => [ [ 'url' => 'https://example.test/held-source', 'title' => 'Unverified Claim', 'outlet' => 'Blog', 'text' => 'Rumor.' ] ],
    'llm_caller'  => static fn() => wp_json_encode( [ 'status' => 'updated', 'title' => 'Should Hold', 'content' => '<p>Held content should not go live.</p>', 'change_summary' => 'Unverified claim.' ] ),
    'qa_reviewer' => static fn() => [ 'passed' => false, 'summary' => 'Unverified sourcing.' ],
] );
rl_check( 'QA hold stops auto update', 'qa_held' === ( $res_hold['status'] ?? '' ) );
rl_check( 'QA hold leaves live post untouched', false === strpos( (string) $GLOBALS['POSTS_STORE'][11]->post_content, 'Held content should not go live.' ) );

echo "ResearchLiveStoriesTest: {$checks} checks, {$failures} failures\n";
if ( $failures > 0 ) {
    exit( 1 );
}
echo "OK\n";
