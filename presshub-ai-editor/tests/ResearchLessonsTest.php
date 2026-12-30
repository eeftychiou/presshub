<?php
/**
 * #536 slice 4: local lessons store and editor acceptance.
 * Acceptance tests written before implementation (red first).
 */

if ( ! function_exists( 'wp_safe_redirect' ) ) {
    function wp_safe_redirect( $location, $status = 302 ) { throw new RuntimeException( 'wp_safe_redirect: ' . (string) $location ); }
}
if ( ! function_exists( 'get_users' ) ) {
    function get_users( $args = [] ) {
        $out = [];
        foreach ( (array) ( $GLOBALS['MOCK_USERS'] ?? [] ) as $u ) { if ( ! empty( $u->ID ) ) { $out[] = $u; } }
        return $out;
    }
}
if ( ! function_exists( 'delete_post_meta' ) ) {
    function delete_post_meta( $post_id, $key, $value = '' ) { unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] ); return true; }
}
if ( ! function_exists( 'set_url_scheme' ) ) {
    function set_url_scheme( $url, $scheme = null ) { return 'https' === $scheme ? preg_replace( '#^http://#i', 'https://', (string) $url ) : (string) $url; }
}
require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
if ( ! function_exists( 'add_meta_box' ) ) { function add_meta_box( $id, $title, $callback, $screen = null, $context = 'advanced', $priority = 'default' ) { return true; } }
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );

$log_file = sys_get_temp_dir() . '/presshub-rl-test-' . uniqid() . '.log';
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
PressHub_AI_Logger::set_log_file_path( $log_file );
require_once __DIR__ . '/settings-sections-helper.php';

$failures = 0;
$checks   = 0;
function rl_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) { $failures++; echo "  FAIL: {$label}\n"; }
}

$L = 'PressHub_AI_Research_Lessons';
$S = 'PressHub_AI_Settings_Storage';
$O = 'PressHub_AI_Research_Orchestrator';
$C = 'PressHub_AI_Knowledge_Cuts';
$has_class = class_exists( $L );
$has_capture = $has_class && method_exists( $L, 'capture_comment' ) && method_exists( $L, 'capture_corrected' ) && method_exists( $L, 'capture_conflict' ) && method_exists( $L, 'capture_approved_departures' );
$has_crud = $has_class && method_exists( $L, 'accept_lesson' ) && method_exists( $L, 'dismiss_lesson' ) && method_exists( $L, 'retire_lesson' ) && method_exists( $L, 'restore_lesson' ) && method_exists( $L, 'selection' ) && method_exists( $L, 'prune' );

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 9;
$GLOBALS['MOCK_USERS'] = [
    9  => (object) [ 'ID' => 9, 'user_email' => 'editor@example.test', 'display_name' => 'Editor Nine', 'user_login' => 'editor9', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'publish_posts' => true ] ],
    10 => (object) [ 'ID' => 10, 'user_email' => 'other@example.test', 'display_name' => 'Editor Ten', 'user_login' => 'editor10', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'publish_posts' => true ] ],
];
( new PressHub_AI_Settings() )->register_settings();
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Token_Logger::create_table();
PressHub_AI_Audit_Logger::create_table();
PressHub_AI_QA_Review_Store::create_table();
PressHub_AI_Journalist_History::create_table();
PressHub_AI_Journalist_Approval::create_table();
PressHub_AI_Research_Orchestrator::create_table();
if ( $has_class && method_exists( $L, 'create_table' ) ) { $L::create_table(); }

$audit_rows = static function (): array {
    global $wpdb;
    foreach ( (array) ( $wpdb->tables ?? [] ) as $name => $rows ) {
        if ( false !== strpos( (string) $name, 'audit' ) ) { return array_values( (array) $rows ); }
    }
    return [];
};
$reset_world = static function ( array $extra = [] ) use ( $L, $has_class ): void {
    global $log_file;
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_research_lessons_max_count' => 20,
        'presshub_ai_research_lessons_max_chars' => 2000,
        'presshub_ai_research_principles' => 'Principles marker.',
        'presshub_ai_configured_providers' => [ [ 'id' => 'gemini-main', 'type' => 'gemini', 'name' => 'Gemini', 'enabled' => true, 'api_key' => 'test-gemini-key-slice4', 'default_model' => 'gemini-2.5-pro', 'available_models' => [ 'gemini-2.5-pro' ] ] ],
        'presshub_ai_research_articles_enabled' => 1,
        'presshub_ai_research_orchestrator_provider' => 'gemini-main',
        'presshub_ai_research_orchestrator_model' => 'gemini-2.5-pro',
        'presshub_ai_research_approvers' => [ 9 ],
    ], presshub_test_mail_options(), $extra );
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['SENT_EMAILS'] = [];
    $GLOBALS['SCHEDULED_EVENTS'] = [];
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $GLOBALS['CAPTURE_FILTER'] = null;
    $GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
    $GLOBALS['CURRENT_USER_ID'] = 9;
    $GLOBALS['NONCE_VALID'] = true;
    global $wpdb;
    $wpdb->tables = [];
    $wpdb->auto_increments = [];
    PressHub_AI_Generation_Recorder::create_table();
    PressHub_AI_Token_Logger::create_table();
    PressHub_AI_Audit_Logger::create_table();
    PressHub_AI_QA_Review_Store::create_table();
    PressHub_AI_Journalist_History::create_table();
    PressHub_AI_Journalist_Approval::create_table();
    PressHub_AI_Research_Orchestrator::create_table();
    if ( $has_class && method_exists( $L, 'create_table' ) ) { $L::create_table(); }
    PressHub_AI_Knowledge_Cuts::clear_pending();
    PressHub_AI_Knowledge_Cuts::clear_last_material();
    if ( ! empty( $log_file ) ) { @file_put_contents( $log_file, '' ); }
};
$log_text = static function () use ( $log_file ): string { return file_exists( $log_file ) ? (string) file_get_contents( $log_file ) : ''; };

// ---------------------------------------------------------------------
// 1. Settings, table and install/uninstall wiring.
// ---------------------------------------------------------------------
$all = PressHub_Settings_Registry::all();
$count_entry = $all['presshub_ai_research_lessons_max_count'] ?? null;
$chars_entry = $all['presshub_ai_research_lessons_max_chars'] ?? null;
rl_check( 'lessons_max_count setting: label, default 20, bounds unit lessons, research group', is_array( $count_entry ) && 'Accepted lessons sent to the Orchestrator' === ( $count_entry['label'] ?? '' ) && 20 === ( $count_entry['default'] ?? null ) && 'integer' === ( $count_entry['type'] ?? '' ) && 'lessons' === ( $count_entry['unit'] ?? '' ) && 'research' === ( $count_entry['group'] ?? '' ) && ! empty( $count_entry['rendered'] ) && '' !== trim( (string) ( $count_entry['help'] ?? '' ) ) );
rl_check( 'lessons_max_chars setting: label, default 2000, unit characters', is_array( $chars_entry ) && 'Lesson characters sent to the Orchestrator' === ( $chars_entry['label'] ?? '' ) && 2000 === ( $chars_entry['default'] ?? null ) && 'integer' === ( $chars_entry['type'] ?? '' ) && 'characters' === ( $chars_entry['unit'] ?? '' ) && 'research' === ( $chars_entry['group'] ?? '' ) );
$daily = presshub_test_render_section( 'daily-briefing' );
rl_check( 'Daily Briefing renders both lessons settings', false !== strpos( $daily, 'name="presshub_ai_research_lessons_max_count"' ) && false !== strpos( $daily, 'name="presshub_ai_research_lessons_max_chars"' ) );
$has_san = method_exists( $S, 'sanitize_research_lessons_max_count' ) && method_exists( $S, 'sanitize_research_lessons_max_chars' ) && method_exists( $S, 'get_research_lessons_max_count' ) && method_exists( $S, 'get_research_lessons_max_chars' );
rl_check( 'lessons settings sanitizers/getters exist', $has_san );
if ( $has_san ) {
    rl_check( 'lessons count clamps 1-50 default 20', 1 === $S::sanitize_research_lessons_max_count( 0 ) && 50 === $S::sanitize_research_lessons_max_count( 99 ) && 20 === $S::sanitize_research_lessons_max_count( 'x' ) && 20 === $S::get_research_lessons_max_count() );
    rl_check( 'lessons chars clamps 200-5000 default 2000', 200 === $S::sanitize_research_lessons_max_chars( 10 ) && 5000 === $S::sanitize_research_lessons_max_chars( 99999 ) && 2000 === $S::sanitize_research_lessons_max_chars( 'x' ) && 2000 === $S::get_research_lessons_max_chars() );
} else {
    rl_check( 'lessons count clamps 1-50 default 20', false );
    rl_check( 'lessons chars clamps 200-5000 default 2000', false );
}
$uninstall_src = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
rl_check( 'lessons table class/helpers exist', $has_capture && $has_crud && method_exists( $L, 'create_table' ) && method_exists( $L, 'register_hooks' ) && method_exists( $L, 'render_page' ) && method_exists( $L, 'handle_action' ) );
rl_check( 'lessons table uses presshub_ prefix and is dropped by uninstall', $has_class && 0 === strpos( $L::table(), 'wp_presshub_' ) && false !== strpos( $L::table(), 'presshub_research_lessons' ) && false !== strpos( $uninstall_src, 'presshub_research_lessons' ) );
if ( $has_class && method_exists( $L, 'table' ) && method_exists( $L, 'create_table' ) ) {
    $reset_world();
    rl_check( 'create_table creates the lessons table and records its DB version', isset( $GLOBALS['wpdb']->tables[ $L::table() ] ) && defined( $L . '::DB_VERSION_OPTION' ) && $L::DB_VERSION === get_option( $L::DB_VERSION_OPTION ) );
} else {
    rl_check( 'create_table creates the lessons table and records its DB version', false );
}

if ( $has_capture && $has_crud ) {
    // -----------------------------------------------------------------
    // 2. Pending feedback capture: comment, corrected, conflict,
    //    approved departures (deduped; plain approval creates none).
    // -----------------------------------------------------------------
    $reset_world();
    $c = $L::capture_comment( 55, 9, 1, 'c_1_9_1', str_repeat( 'Λέξη ', 140 ) . '<script>x</script>' );
    $row = is_int( $c ) && $c > 0 ? $L::get_lesson( $c ) : null;
    rl_check( 'comment feedback is stored pending, actor/post/round kept, clipped to 500 plain chars', is_array( $row ) && 'pending' === ( $row['status'] ?? '' ) && 'comment' === ( $row['source_type'] ?? '' ) && 55 === (int) ( $row['post_id'] ?? 0 ) && 1 === (int) ( $row['round'] ?? 0 ) && 9 === (int) ( $row['actor_id'] ?? 0 ) && 'Editor Nine' === ( $row['actor_name'] ?? '' ) && 'c_1_9_1' === ( $row['source_ref'] ?? '' ) && mb_strlen( (string) ( $row['source_summary'] ?? '' ) ) <= 500 && false === strpos( (string) ( $row['source_summary'] ?? '' ), '<script>' ) );
    $cor = $L::capture_corrected( 55, 9, 2, 77, 'HASH_ABC' );
    $crow = is_int( $cor ) && $cor > 0 ? $L::get_lesson( $cor ) : null;
    rl_check( 'corrected version feedback keeps version id/hash and summary', is_array( $crow ) && 'corrected' === ( $crow['source_type'] ?? '' ) && '77' === (string) ( $crow['source_ref'] ?? '' ) && false !== stripos( (string) ( $crow['source_summary'] ?? '' ), 'Corrected version submitted at round 2' ) );
    $conf = $L::capture_conflict( 55, 10, 2, str_repeat( 'Conflict ', 100 ) );
    $cfrow = is_int( $conf ) && $conf > 0 ? $L::get_lesson( $conf ) : null;
    rl_check( 'conflict feedback is stored pending and clipped to 500', is_array( $cfrow ) && 'conflict' === ( $cfrow['source_type'] ?? '' ) && mb_strlen( (string) ( $cfrow['source_summary'] ?? '' ) ) <= 500 );
    $plain = $L::capture_approved_departures( 56, 1, [ 9, 10 ] );
    rl_check( 'a plain approval with no departure creates no pending feedback', 0 === (int) $plain );
    update_post_meta( 56, '_presshub_research_principle_notes', [
        [ 'principle' => 'Sources and corroboration', 'note' => 'Only one official filing.', 'round' => 1, 'at' => time() ],
        [ 'principle' => 'Length', 'note' => 'A little over target.', 'round' => 1, 'at' => time() ],
    ] );
    update_post_meta( 56, '_presshub_research_principle_review', [ 'status' => 'ok', 'error' => '', 'round' => 1, 'at' => time(), 'reviewed_hash' => 'h', 'departure_count' => 2, 'principle_labels' => [ 'Sources and corroboration', 'Length' ], 'record_id' => 0 ] );
    $dep = $L::capture_approved_departures( 56, 1, [ 9, 10 ], 'HASH_DEP' );
    $drow = is_int( $dep ) && $dep > 0 ? $L::get_lesson( $dep ) : null;
    rl_check( 'approved departure feedback lists labels, notes and approving approvers', is_array( $drow ) && 'approval_departure' === ( $drow['source_type'] ?? '' ) && false !== strpos( (string) ( $drow['source_summary'] ?? '' ), 'Sources and corroboration' ) && false !== strpos( (string) ( $drow['source_summary'] ?? '' ), 'Only one official filing.' ) && false !== strpos( (string) ( $drow['source_summary'] ?? '' ), 'Length' ) && false !== strpos( (string) ( $drow['source_summary'] ?? '' ), 'Editor Nine' ) && false !== strpos( (string) ( $drow['source_summary'] ?? '' ), 'Editor Ten' ) );
    $dep2 = $L::capture_approved_departures( 56, 1, [ 9, 10 ], 'HASH_DEP' );
    $deps = array_values( array_filter( $L::get_by_status( '' ), static function ( $r ) { return 'approval_departure' === ( $r['source_type'] ?? '' ); } ) );
    rl_check( 'approved departure feedback is captured once per post/round', 0 === (int) $dep2 && 1 === count( $deps ) );

    // -----------------------------------------------------------------
    // 2b. Real approval flow hook: an approved version with departure
    //     notes captures approval_departure; a plain approval captures none.
    // -----------------------------------------------------------------
    $reset_world();
    $H = 'PressHub_AI_Journalist_History';
    $A = 'PressHub_AI_Journalist_Approval';
    $pid = 701;
    $content = '<p>Article body for lessons hook.</p>';
    $GLOBALS['POSTS_STORE'][ $pid ] = [ 'ID' => $pid, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Lessons hook article', 'post_content' => $content, 'post_excerpt' => '' ];
    $H::record_version( [ 'post_id' => $pid, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'title' => 'Lessons hook article', 'content' => $content ] );
    $H::record_qa_result( $pid, [ 'passed' => true, 'verdict' => 'pass' ] );
    update_post_meta( $pid, '_presshub_research_principle_notes', [ [ 'principle' => 'Sources and corroboration', 'note' => 'One filing only.', 'round' => 1, 'at' => time() ] ] );
    update_post_meta( $pid, '_presshub_research_principle_review', [ 'status' => 'ok', 'error' => '', 'round' => 1, 'at' => time(), 'reviewed_hash' => 'h', 'departure_count' => 1, 'principle_labels' => [ 'Sources and corroboration' ], 'record_id' => 0 ] );
    $started = $A::start_approval( $pid );
    $raw = '';
    foreach ( (array) $GLOBALS['SENT_EMAILS'] as $mail ) {
        if ( preg_match( '/presshub_approval=([A-Za-z0-9_%\-]+)/', (string) ( $mail['message'] ?? '' ), $m ) ) { $raw = rawurldecode( $m[1] ); break; }
    }
    $approved = $raw !== '' ? $A::approve( $pid, $raw, 9 ) : null;
    $dep_rows = array_values( array_filter( $L::get_by_status( '' ), static function ( $r ) use ( $pid ) { return 'approval_departure' === ( $r['source_type'] ?? '' ) && $pid === (int) ( $r['post_id'] ?? 0 ); } ) );
    rl_check( 'real approval flow captures approved departure notes with approver names once', is_array( $started ) && is_array( $approved ) && 1 === count( $dep_rows ) && false !== strpos( (string) ( $dep_rows[0]['source_summary'] ?? '' ), 'Sources and corroboration' ) && false !== strpos( (string) ( $dep_rows[0]['source_summary'] ?? '' ), 'One filing only.' ) && false !== strpos( (string) ( $dep_rows[0]['source_summary'] ?? '' ), 'Editor Nine' ) );
    $reset_world();
    $pid2 = 702;
    $GLOBALS['POSTS_STORE'][ $pid2 ] = [ 'ID' => $pid2, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Plain approval', 'post_content' => $content, 'post_excerpt' => '' ];
    $H::record_version( [ 'post_id' => $pid2, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'title' => 'Plain approval', 'content' => $content ] );
    $H::record_qa_result( $pid2, [ 'passed' => true, 'verdict' => 'pass' ] );
    $A::start_approval( $pid2 );
    $raw2 = '';
    foreach ( (array) $GLOBALS['SENT_EMAILS'] as $mail ) {
        if ( preg_match( '/presshub_approval=([A-Za-z0-9_%\-]+)/', (string) ( $mail['message'] ?? '' ), $m ) ) { $raw2 = rawurldecode( $m[1] ); break; }
    }
    $plain_res = $raw2 !== '' ? $A::approve( $pid2, $raw2, 9 ) : null;
    $plain_dep = array_filter( $L::get_by_status( '' ), static function ( $r ) use ( $pid2 ) { return 'approval_departure' === ( $r['source_type'] ?? '' ) && $pid2 === (int) ( $r['post_id'] ?? 0 ); } );
    rl_check( 'plain approval with no departure creates no pending feedback', is_array( $plain_res ) && empty( $plain_dep ) );

    // -----------------------------------------------------------------
    // 2c. Real approval flow hooks: saved comments, conflict note and a
    //     saved corrected version become pending feedback (no model call).
    // -----------------------------------------------------------------
    $reset_world( [ 'presshub_ai_research_approvers' => [ 9, 10 ] ] );
    $H = 'PressHub_AI_Journalist_History';
    $A = 'PressHub_AI_Journalist_Approval';
    $pid3 = 703;
    $GLOBALS['POSTS_STORE'][ $pid3 ] = [ 'ID' => $pid3, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Comments hook article', 'post_content' => $content, 'post_excerpt' => '' ];
    $H::record_version( [ 'post_id' => $pid3, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'title' => 'Comments hook article', 'content' => $content ] );
    $H::record_qa_result( $pid3, [ 'passed' => true, 'verdict' => 'pass' ] );
    $A::start_approval( $pid3 );
    $tokens = [];
    foreach ( (array) $GLOBALS['SENT_EMAILS'] as $mail ) {
        if ( preg_match( '/presshub_approval=([A-Za-z0-9_%\-]+)/', (string) ( $mail['message'] ?? '' ), $m ) ) {
            $to = (string) ( $mail['to'] ?? '' );
            $tokens[ false !== strpos( $to, 'editor@example.test' ) ? 9 : 10 ] = rawurldecode( $m[1] );
        }
    }
    $r1 = isset( $tokens[9] ) ? $A::submit_comments( $pid3, $tokens[9], 'Please keep the paragraph.', 9 ) : null;
    $L::capture_conflict( $pid3, 10, 1, 'Approvers submitted conflicting requests: keep vs remove.' );
    $comment_rows = array_values( array_filter( $L::get_by_status( '' ), static function ( $r ) use ( $pid3 ) { return 'comment' === ( $r['source_type'] ?? '' ) && $pid3 === (int) ( $r['post_id'] ?? 0 ); } ) );
    $conflict_rows = array_values( array_filter( $L::get_by_status( '' ), static function ( $r ) use ( $pid3 ) { return 'conflict' === ( $r['source_type'] ?? '' ) && $pid3 === (int) ( $r['post_id'] ?? 0 ); } ) );
    rl_check( 'real comments flow captures saved comment immediately and conflict capture records pending conflict', 1 === count( $comment_rows ) && 1 === count( $conflict_rows ) && false !== strpos( (string) ( $conflict_rows[0]['source_summary'] ?? '' ), 'conflicting' ) );
    $reset_world();
    $pid4 = 704;
    $GLOBALS['POSTS_STORE'][ $pid4 ] = [ 'ID' => $pid4, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Corrected hook article', 'post_content' => $content, 'post_excerpt' => '' ];
    $H::record_version( [ 'post_id' => $pid4, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'title' => 'Corrected hook article', 'content' => $content ] );
    $H::record_qa_result( $pid4, [ 'passed' => true, 'verdict' => 'pass' ] );
    $A::start_approval( $pid4 );
    $raw4 = '';
    foreach ( (array) $GLOBALS['SENT_EMAILS'] as $mail ) {
        if ( preg_match( '/presshub_approval=([A-Za-z0-9_%\-]+)/', (string) ( $mail['message'] ?? '' ), $m ) ) { $raw4 = rawurldecode( $m[1] ); break; }
    }
    $corr_res = $raw4 !== '' ? $A::submit_corrected( $pid4, $raw4, 'Corrected title', '<p>Body with <a href="https://unverified.example/story">unverified link</a></p>', 9 ) : null;
    $corr_rows = array_values( array_filter( $L::get_by_status( '' ), static function ( $r ) use ( $pid4 ) { return 'corrected' === ( $r['source_type'] ?? '' ) && $pid4 === (int) ( $r['post_id'] ?? 0 ); } ) );
    rl_check( 'real corrected flow captures the saved version id/hash summary, not the full body', is_array( $corr_res ) && 'failed' === ( $corr_res['outcome'] ?? '' ) && 1 === count( $corr_rows ) && '' !== (string) ( $corr_rows[0]['source_ref'] ?? '' ) && false !== strpos( (string) ( $corr_rows[0]['source_summary'] ?? '' ), 'Corrected version submitted at round' ) && false === strpos( (string) ( $corr_rows[0]['source_summary'] ?? '' ), 'unverified' ) );

    // -----------------------------------------------------------------
    // 3. Editor acceptance, edit, dismiss, retire/restore, manual lesson.
    // -----------------------------------------------------------------
    $reset_world();
    $p1 = $L::capture_comment( 61, 9, 1, 'c1', 'Add a map.' );
    $bad_accept = $L::accept_lesson( (int) $p1, '   ', 9 );
    rl_check( 'accept requires a non-empty lesson text', is_wp_error( $bad_accept ) && 'pending' === ( $L::get_lesson( (int) $p1 )['status'] ?? '' ) );
    $long = '<b>' . str_repeat( 'Μάθημα ', 60 ) . "</b>\n<script>x</script>";
    $ok_accept = $L::accept_lesson( (int) $p1, $long, 9 );
    $arow = $L::get_lesson( (int) $p1 );
    rl_check( 'accept stores sanitized single-line text max 240, status accepted, who/when', true === $ok_accept && 'accepted' === ( $arow['status'] ?? '' ) && mb_strlen( (string) ( $arow['lesson_text'] ?? '' ) ) <= 240 && false === strpos( (string) ( $arow['lesson_text'] ?? '' ), '<' ) && false === strpos( (string) ( $arow['lesson_text'] ?? '' ), "\n" ) && 9 === (int) ( $arow['accepted_by'] ?? 0 ) && ! empty( $arow['accepted_at'] ) );
    $edit_ok = $L::update_lesson_text( (int) $p1, 'Edited lesson text.', 10 );
    $erow = $L::get_lesson( (int) $p1 );
    rl_check( 'editing an accepted lesson is saved and records editor/when', true === $edit_ok && 'Edited lesson text.' === ( $erow['lesson_text'] ?? '' ) && 10 === (int) ( $erow['edited_by'] ?? 0 ) && ! empty( $erow['edited_at'] ) );
    $ret_ok = $L::retire_lesson( (int) $p1, 10 );
    $rrow = $L::get_lesson( (int) $p1 );
    rl_check( 'retire marks retired with who/when', true === $ret_ok && 'retired' === ( $rrow['status'] ?? '' ) && 10 === (int) ( $rrow['retired_by'] ?? 0 ) && ! empty( $rrow['retired_at'] ) );
    $res_ok = $L::restore_lesson( (int) $p1, 9 );
    rl_check( 'restore returns a retired lesson to accepted, audited', true === $res_ok && 'accepted' === ( $L::get_lesson( (int) $p1 )['status'] ?? '' ) );
    $p2 = $L::capture_comment( 62, 9, 1, 'c2', 'Dismiss me.' );
    $dis_ok = $L::dismiss_lesson( (int) $p2, 9 );
    rl_check( 'dismiss marks dismissed and keeps it out of selection', true === $dis_ok && 'dismissed' === ( $L::get_lesson( (int) $p2 )['status'] ?? '' ) && ! in_array( (int) $p2, $L::selection()['over_ids'], true ) && false === strpos( (string) $L::selection()['text'], 'Dismiss me' ) );
    $man = $L::add_manual_lesson( '  <i>Check official filings first.</i>  ', 9 );
    $mrow = is_int( $man ) && $man > 0 ? $L::get_lesson( $man ) : null;
    rl_check( 'manual lesson is saved directly accepted, plain text max 240, source manual', is_array( $mrow ) && 'accepted' === ( $mrow['status'] ?? '' ) && 'manual' === ( $mrow['source_type'] ?? '' ) && 'Check official filings first.' === ( $mrow['lesson_text'] ?? '' ) && 9 === (int) ( $mrow['accepted_by'] ?? 0 ) );
    $edits = array_filter( $audit_rows(), static function ( $r ) { return in_array( (string) ( $r['event_type'] ?? '' ), [ 'research_lesson_accepted', 'research_lesson_edited', 'research_lesson_retired', 'research_lesson_restored', 'research_lesson_dismissed', 'research_lesson_created' ], true ); } );
    $details_blob = implode( ' ', array_map( static function ( $r ) { return (string) ( $r['details'] ?? '' ); }, $edits ) );
    rl_check( 'lesson writes are audited without lesson text', count( $edits ) >= 5 && false === strpos( $details_blob, 'Edited lesson text.' ) && false === strpos( $details_blob, 'Check official filings first.' ) );

    // -----------------------------------------------------------------
    // 4. Prompt inclusion, limits, cuts, editor sent column.
    // -----------------------------------------------------------------
    $reset_world( [ 'presshub_ai_research_lessons_max_count' => 2, 'presshub_ai_research_lessons_max_chars' => 2000 ] );
    $ids = [];
    $ids[] = (int) $L::add_manual_lesson( 'Lesson Alpha', 9 );
    $ids[] = (int) $L::add_manual_lesson( 'Lesson Beta', 9 );
    $ids[] = (int) $L::add_manual_lesson( 'Lesson Gamma', 9 );
    $sel = $L::selection();
    rl_check( 'selection takes newest accepted lessons up to count limit and lists the over-limit ids', 2 === count( $sel['selected_ids'] ) && 1 === count( $sel['over_ids'] ) && false !== strpos( (string) $sel['text'], 'Lesson Gamma' ) && false !== strpos( (string) $sel['text'], 'Lesson Beta' ) && false === strpos( (string) $sel['text'], 'Lesson Alpha' ) && false !== stripos( (string) $sel['text'], 'editorial guidance' ) && false !== stripos( (string) $sel['text'], 'hard limits' ) );
    $GLOBALS['CAPTURE_FILTER'] = null;
    $GLOBALS['CURRENT_USER_ID'] = 9;
    $captured = null;
    PressHub_AI_Knowledge_Cuts::clear_pending();
    $run = $O::run( [ 'post_id' => 71, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'Lessons view' ], [ 'decide' => static function ( array $view ) use ( &$captured ) { $captured = $view; return [ 'decision' => 'ready', 'reason' => 'done' ]; } ] );
    PressHub_AI_Knowledge_Cuts::start_call( 'research_orchestrator' );
    $cuts = (array) PressHub_AI_Knowledge_Cuts::last_material();
    $cut_items = array_column( $cuts, 'item' );
    rl_check( 'Orchestrator view carries editorial_lessons only for accepted lessons with guidance wording', is_array( $captured ) && false !== strpos( (string) ( $captured['editorial_lessons'] ?? '' ), 'Lesson Gamma' ) && false !== strpos( (string) ( $captured['editorial_lessons'] ?? '' ), 'Lesson Beta' ) && false === strpos( (string) ( $captured['editorial_lessons'] ?? '' ), 'Lesson Alpha' ) );
    rl_check( 'over-limit accepted lessons record an editorial lessons cut through Knowledge_Cuts', in_array( 'editorial lessons', $cut_items, true ) && false !== stripos( $log_text(), 'editorial lessons' ) );
    // Character budget: whole lessons until the budget is reached.
    $reset_world( [ 'presshub_ai_research_lessons_max_count' => 20, 'presshub_ai_research_lessons_max_chars' => 200 ] );
    $L::add_manual_lesson( str_repeat( 'A', 120 ), 9 );
    $L::add_manual_lesson( str_repeat( 'B', 120 ), 9 );
    $sel2 = $L::selection();
    rl_check( 'character budget includes whole lessons until full and marks the rest over limit', 1 === count( $sel2['selected_ids'] ) && 1 === count( $sel2['over_ids'] ) && false === strpos( (string) $sel2['text'], str_repeat( 'A', 120 ) . str_repeat( 'B', 120 ) ) );
    // No accepted lessons => no field in view.
    $reset_world();
    $captured = null;
    $O::run( [ 'post_id' => 72, 'date' => '2026-12-20', 'round' => 1, 'goal' => 'No lessons' ], [ 'decide' => static function ( array $view ) use ( &$captured ) { $captured = $view; return [ 'decision' => 'ready', 'reason' => 'done' ]; } ] );
    rl_check( 'Orchestrator view omits editorial_lessons when no accepted lesson exists', is_array( $captured ) && ! array_key_exists( 'editorial_lessons', $captured ) );

    // -----------------------------------------------------------------
    // 5. Screen, handler, nonce, capability, Hub/Help links.
    // -----------------------------------------------------------------
    $reset_world( [ 'presshub_ai_research_lessons_max_count' => 2 ] );
    $p_pending = $L::capture_comment( 81, 9, 1, 'c9', 'Source feedback <b>bold</b>' );
    $acc1 = (int) $L::add_manual_lesson( 'Accepted <script>alpha</script>', 9 );
    $L::add_manual_lesson( 'Accepted second', 9 );
    $L::add_manual_lesson( 'Accepted third over limit', 9 );
    $retired_id = (int) $L::add_manual_lesson( 'Retired sample lesson', 9 );
    $L::retire_lesson( $retired_id, 10 );
    ob_start();
    try { $L::render_page(); } finally { $html = (string) ob_get_clean(); }
    rl_check( 'screen renders Pending feedback, Accepted lessons and Retired lessons lists', false !== strpos( $html, 'Pending feedback' ) && false !== strpos( $html, 'Accepted lessons' ) && false !== strpos( $html, 'Retired lessons' ) );
    rl_check( 'screen shows source post/round/actor, feedback escaped, lesson forms with nonce', false !== strpos( $html, 'Editor Nine' ) && false !== strpos( $html, 'Source feedback' ) && false === strpos( $html, '<script>' ) && false !== strpos( $html, 'name="_wpnonce"' ) && false !== strpos( $html, 'Accept lesson' ) && false !== strpos( $html, 'Dismiss' ) && false !== strpos( $html, 'Retire' ) && false !== strpos( $html, 'Restore' ) );
    rl_check( 'screen shows legacy/least-recent accepted lesson as not sent over limit', false !== strpos( $html, 'Not sent (over limit)' ) );
    rl_check( 'screen has no inline styles', false === strpos( $html, 'style=' ) );
    $GLOBALS['CURRENT_USER_CAPS'] = [ 'read' ];
    $denied = false;
    try { $L::render_page(); } catch ( Throwable $e ) { $denied = true; }
    rl_check( 'screen requires Daily Briefing capability', $denied );
    $GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
    $reset_world();
    $_POST = [ 'lesson_text' => 'Handler manual lesson', 'do' => 'add' ];
    $redirected = '';
    try { $L::handle_action(); } catch ( RuntimeException $e ) { $redirected = $e->getMessage(); }
    $_POST = [];
    $hrows = array_values( array_filter( $L::get_by_status( 'accepted' ), static function ( $r ) { return 'Handler manual lesson' === ( $r['lesson_text'] ?? '' ); } ) );
    rl_check( 'admin-post handler writes a manual lesson and redirects', false !== strpos( $redirected, 'wp_safe_redirect:' ) && 1 === count( $hrows ) );
    $GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
    $GLOBALS['GLOBALS']['DOING_AJAX'] = false;
    $old_get = $_GET;
    $_GET = [ 'page' => 'presshub-ai-research-articles' ];
    ob_start();
    PressHub_AI_Research_Articles_Admin::render_page();
    $card = (string) ob_get_clean();
    $_GET = $old_get;
    rl_check( 'Research articles page links to Research lessons', false !== strpos( $card, 'presshub-ai-research-lessons' ) );
    $help_html = PressHub_AI_Help_Admin::build_page();
    rl_check( 'Help mentions the Research lessons screen and its limits', false !== stripos( $help_html, 'Research lessons' ) && false !== stripos( $help_html, 'Accepted lessons sent to the Orchestrator' ) );

    // -----------------------------------------------------------------
    // 6. Pruning: pending older than 60 days or over 50 rows; dismissed
    //    older than 30 days; recorded count.
    // -----------------------------------------------------------------
    $reset_world();
    $now = 2000000000;
    $keep = (int) $L::add_manual_lesson( 'Kept accepted old lesson', 9 );
    global $wpdb;
    $wpdb->update( $L::table(), [ 'updated_at' => gmdate( 'Y-m-d H:i:s', $now - 90 * 86400 ) ], [ 'id' => $keep ] );
    $old_pending = [];
    for ( $i = 0; $i < 55; $i++ ) {
        $id = (int) $L::capture_comment( 90 + $i, 9, 1, 'c' . $i, 'Feedback ' . $i );
        $old_pending[] = $id;
        $wpdb->update( $L::table(), [ 'created_at' => gmdate( 'Y-m-d H:i:s', $now - ( $i < 2 ? 61 : 1 ) * 86400 ) ], [ 'id' => $id ] );
    }
    $dismissed_old = (int) $L::capture_comment( 150, 9, 1, 'cd', 'Dismiss old' );
    $L::dismiss_lesson( $dismissed_old, 9 );
    $wpdb->update( $L::table(), [ 'updated_at' => gmdate( 'Y-m-d H:i:s', $now - 31 * 86400 ), 'dismissed_at' => gmdate( 'Y-m-d H:i:s', $now - 31 * 86400 ) ], [ 'id' => $dismissed_old ] );
    $pr = $L::prune( $now );
    $pending_left = $L::get_by_status( 'pending' );
    $dismissed_left = $L::get_by_status( 'dismissed' );
    $audits = array_values( array_filter( $audit_rows(), static function ( $r ) { return 'research_lessons_pruned' === ( $r['event_type'] ?? '' ); } ) );
    rl_check( 'prune removes old pending, keeps at most 50 newest pending, removes old dismissed, keeps accepted', is_array( $pr ) && 50 === count( $pending_left ) && null === $L::get_lesson( $old_pending[0] ) && null === $L::get_lesson( $old_pending[1] ) && null === $L::get_lesson( $old_pending[2] ) && null !== $L::get_lesson( $old_pending[54] ) && null === $L::get_lesson( $dismissed_old ) && 0 === count( $dismissed_left ) && null !== $L::get_lesson( $keep ) );
    rl_check( 'prune records the pruned count in audit/log', 1 === count( $audits ) && false !== strpos( (string) ( $audits[0]['details'] ?? '' ), 'pending' ) );
} else {
    foreach ( [
        'comment feedback is stored pending, actor/post/round kept, clipped to 500 plain chars',
        'approved departure feedback lists labels, notes and approving approvers',
        'accept stores sanitized single-line text max 240, status accepted, who/when',
        'selection takes newest accepted lessons up to count limit and lists the over-limit ids',
        'Orchestrator view carries editorial_lessons only for accepted lessons with guidance wording',
        'over-limit accepted lessons record an editorial lessons cut through Knowledge_Cuts',
        'screen renders Pending feedback, Accepted lessons and Retired lessons lists',
        'screen shows legacy/least-recent accepted lesson as not sent over limit',
        'prune removes old pending, keeps at most 50 newest pending, removes old dismissed, keeps accepted',
    ] as $label ) { rl_check( $label, false ); }
}

@unlink( $log_file );
echo "ResearchLessonsTest: {$checks} checks\n";
if ( $failures > 0 ) { echo "FAIL ({$failures})\n"; exit( 1 ); }
echo "OK\n";
