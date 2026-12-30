<?php
/**
 * #428 slice 3 (#441): AI journalist team draft history, comparison, restore,
 * human-save detection, Team history box, Hub link, permissions and cleanup.
 */

if ( ! function_exists( 'wp_safe_redirect' ) ) {
    function wp_safe_redirect( $location, $status = 302 ) {
        throw new RuntimeException( 'wp_safe_redirect: ' . (string) $location );
    }
}
if ( ! function_exists( 'delete_post_meta' ) ) {
    function delete_post_meta( $post_id, $key, $value = '' ) {
        unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] );
        return true;
    }
}
if ( ! function_exists( 'add_meta_box' ) ) {
    function add_meta_box( $id, $title, $callback, $screen = null, $context = 'advanced', $priority = 'default' ) {
        $GLOBALS['META_BOXES'][ $id ] = [ 'title' => $title, 'callback' => $callback, 'screen' => $screen ];
    }
}
if ( ! function_exists( 'delete_post_meta_by_key' ) ) {
    function delete_post_meta_by_key( $key ) {
        foreach ( $GLOBALS['POST_META_STORE'] ?? [] as $pid => $metas ) {
            unset( $GLOBALS['POST_META_STORE'][ $pid ][ $key ] );
        }
        return true;
    }
}
if ( ! function_exists( 'wp_unschedule_hook' ) ) {
    function wp_unschedule_hook( $hook ) {
        $GLOBALS['UNSCHEDULED_HOOKS'][] = $hook;
        return true;
    }
}
if ( ! function_exists( 'is_multisite' ) ) {
    function is_multisite() {
        return false;
    }
}
require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
add_filter( 'presshub_ai_cost_prices', static function ( $prices ) {
    $prices['text']['gpt-4o'] = [ 'in' => 2.50, 'out' => 10.00, 'cache' => 1.25 ];
    return $prices;
} );
PressHub_AI_Cost_Estimator::reset();


$failures = 0;
$checks   = 0;
function jh_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

// Red-first contract guard: the history class and its public API are new.
$H = 'PressHub_AI_Journalist_History';
$methods = [ 'table', 'create_table', 'register_hooks', 'run_lock_option', 'record_version', 'record_work_request', 'record_contribution', 'record_decision', 'record_approval', 'record_qa_result', 'record_preview', 'history', 'versions', 'get', 'current_version', 'compare', 'restore_version', 'can_restore', 'draft_for_request', 'on_post_updated', 'begin_internal_write', 'end_internal_write', 'add_meta_box', 'render_history_box', 'handle_restore', 'on_delete_post', 'prune', 'get_post_run_state', 'save_run_state', 'run_option' ];
$has_class = class_exists( $H );
jh_check( 'history class file exists', is_readable( dirname( __DIR__ ) . '/includes/class-journalist-history.php' ) );
jh_check( 'history class exists', $has_class );
jh_check( 'uninstall cleans the history table and markers', false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' ), 'presshub_journalist_team_history' ) && false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' ), '_presshub_drafting_version_hash' ) );
if ( $has_class ) {
    jh_check( 'history table name uses presshub prefix', 'wp_presshub_journalist_team_history' === $H::table() );
    jh_check( 'table has required columns in schema', strpos( (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-journalist-history.php' ), 'approval_state' ) !== false && strpos( (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-journalist-history.php' ), 'generation_record_id' ) !== false && strpos( (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-journalist-history.php' ), 'system_fallback' ) !== false );
    foreach ( $methods as $m ) {
        jh_check( "history method {$m} exists", method_exists( $H, $m ) );
    }
    foreach ( [ 'version', 'contribution', 'decision', 'human_contribution', 'approval_email', 'approval_answer', 'corrected_version', 'qa_result', 'system_fallback', 'preview' ] as $kind ) {
        jh_check( "history kind {$kind} declared", defined( $H . '::KINDS' ) && in_array( $kind, $H::KINDS, true ) );
    }
    foreach ( [ 'awaiting_approval', 'comments_open', 'corrected_pending_gate', 'approved', 'expired', 'held_qa', 'published' ] as $state ) {
        jh_check( "approval state {$state} declared", defined( $H . '::APPROVAL_STATES' ) && in_array( $state, $H::APPROVAL_STATES, true ) );
    }
}
if ( ! $has_class || ! method_exists( $H, 'record_version' ) ) {
    echo "JournalistHistoryTest: {$checks} checks, {$failures} failed (history class/methods missing).\n";
    exit( 1 );
}

$H::register_hooks();
$H::create_table();
$S = 'PressHub_AI_Settings_Storage';
$RA = 'PressHub_AI_Research_Articles';
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts' ];
$GLOBALS['CURRENT_USER_ID']   = 7;
if ( class_exists( 'PressHub_AI_Settings' ) ) {
    ( new PressHub_AI_Settings() )->register_settings();
}
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Prompt_Versions::create_tables();
PressHub_AI_Token_Logger::create_table();
PressHub_AI_QA_Review_Store::create_table();
PressHub_AI_Audit_Logger::create_table();

global $wpdb;
$table = $H::table();
jh_check( 'history table created in wpdb', isset( $wpdb->tables[ $table ] ) && [] === $wpdb->tables[ $table ] );
$GLOBALS['META_BOXES'] = [];

// A research post with the #411/team markers.
$post_id = 50;
$GLOBALS['POSTS_STORE'][ $post_id ] = [ 'ID' => $post_id, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Πρώτος τίτλος', 'post_content' => '<p>Παλιά λέξη πρώτης έκδοσης.</p>', 'post_excerpt' => 'Πρώτη σύνοψη' ];
$GLOBALS['POST_META_STORE'][ $post_id ] = [
    '_presshub_research_article_date'      => '2026-12-20',
    '_presshub_research_article_topic_key' => 'roads',
    '_presshub_research_article_story_key' => 'roads',
    '_presshub_journalist_team_state'      => 'draft',
];
$work_key = '2026-12-20:roads';

// ---------------------------------------------------------------------
// 1. Records, versions, append-only history and current pointer.
// ---------------------------------------------------------------------
$wr = $H::record_work_request( $post_id, [ 'date' => '2026-12-20', 'topic_key' => 'roads', 'story_key' => 'roads', 'brief' => [ 'title' => 'Θέμα', 'angle' => 'Γωνία', 'questions' => [ 'Ερώτηση;' ] ], 'limits' => [ 'max_calls' => 30 ], 'mode' => 'team' ], [ 'cuts' => [ [ 'item' => 'web:1', 'reason' => 'clipped', 'limit' => 6000 ] ], 'memory' => [ 'enabled' => true, 'count' => 2 ], 'verified_sources' => [ [ 'url' => 'https://news.example/a' ] ], 'dropped' => [ [ 'url' => 'https://bad.example', 'reason' => 'no_page_text' ] ] ] );
jh_check( 'work request snapshot is recorded', ! is_wp_error( $wr ) && 'work_request' === ( $wr['kind'] ?? '' ) && 'Θέμα' === ( $wr['data']['brief']['title'] ?? '' ) && 6000 === (int) ( $wr['data']['evidence_pack']['cuts'][0]['limit'] ?? 0 ) && 2 === (int) ( $wr['data']['evidence_pack']['memory']['count'] ?? 0 ) );

$v1 = $H::record_version( [ 'post_id' => $post_id, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'provider' => 'openai', 'model' => 'gpt-4o', 'prompt_version' => '{"v":1}', 'generation_record_id' => 77, 'title' => 'Πρώτος τίτλος', 'content' => '<p>Παλιά λέξη πρώτης έκδοσης.</p>', 'data' => [ 'summary' => 'Πρώτη σύνοψη', 'source_ids' => [ 'web1' ] ] ] );
jh_check( 'v1 recorded with number 1 and current pointer', ! is_wp_error( $v1 ) && 1 === (int) ( $v1['version_no'] ?? 0 ) && (int) $v1['id'] === (int) $H::current_version( $post_id )['id'] && ( $v1['data']['source_ids'][0] ?? '' ) === 'web1' );
jh_check( 'content hash is bound to the current version', md5( '<p>Παλιά λέξη πρώτης έκδοσης.</p>' ) === (string) get_post_meta( $post_id, '_presshub_drafting_version_hash', true ) );

$c1 = $H::record_contribution( [ 'post_id' => $post_id, 'role' => 'researcher', 'provider' => 'openai', 'model' => 'gpt-4o', 'generation_record_id' => 78, 'round' => 1, 'title' => 'Researcher notes', 'content' => 'Σημειώσεις έρευνας', 'data' => [ 'sources' => [ 'web1' ] ] ] );
jh_check( 'role contribution recorded with record link', ! is_wp_error( $c1 ) && 'contribution' === ( $c1['kind'] ?? '' ) && 78 === (int) ( $c1['generation_record_id'] ?? 0 ) && 1 === (int) ( $c1['round'] ?? 0 ) );
$d1 = $H::record_decision( [ 'post_id' => $post_id, 'role' => 'editor', 'round' => 1, 'title' => 'Write', 'content' => 'Γράψε το άρθρο', 'data' => [ 'decision' => 'write' ] ] );
jh_check( 'editor decision recorded', ! is_wp_error( $d1 ) && 'decision' === ( $d1['kind'] ?? '' ) && 'write' === ( $d1['data']['decision'] ?? '' ) );

$GLOBALS['POSTS_STORE'][ $post_id ]['post_title']   = 'Δεύτερος τίτλος';
$GLOBALS['POSTS_STORE'][ $post_id ]['post_content'] = '<p>Νέα λέξη δεύτερης έκδοσης.</p>';
$v2 = $H::record_version( [ 'post_id' => $post_id, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'copy_editor', 'provider' => 'openai', 'model' => 'gpt-4o', 'prompt_version' => '{"v":2}', 'generation_record_id' => 79, 'title' => 'Δεύτερος τίτλος', 'content' => '<p>Νέα λέξη δεύτερης έκδοσης.</p>', 'data' => [ 'summary' => 'Δεύτερη σύνοψη' ] ] );
jh_check( 'v2 gets the next number and moves the pointer', ! is_wp_error( $v2 ) && 2 === (int) $v2['version_no'] && (int) $v2['id'] === (int) $H::current_version( $post_id )['id'] );
$hist = $H::history( $post_id );
$kinds = array_column( $hist, 'kind' );
jh_check( 'history keeps work request, contributions, decisions and versions', in_array( 'work_request', $kinds, true ) && in_array( 'contribution', $kinds, true ) && in_array( 'decision', $kinds, true ) && 2 === count( $H::versions( $post_id ) ) );
$old_v1 = $H::get( (int) $v1['id'] );
jh_check( 'old version is not changed when a new one is added', 'Πρώτος τίτλος' === $old_v1['title'] && '<p>Παλιά λέξη πρώτης έκδοσης.</p>' === $old_v1['content'] && 1 === (int) $old_v1['version_no'] );
jh_check( 'latest current version equals post content', $H::current_version( $post_id )['title'] === $GLOBALS['POSTS_STORE'][ $post_id ]['post_title'] && $H::current_version( $post_id )['content'] === $GLOBALS['POSTS_STORE'][ $post_id ]['post_content'] );

$approval = $H::record_approval( $post_id, 'approval_email', [ 'approval_state' => 'awaiting_approval', 'round' => 1, 'approval_editor' => 9, 'token_hash' => 'hash-only', 'raw_token' => 'secret-token-xyz', 'comments' => 'Σχόλια', 'data' => [ 'raw_token' => 'secret-token-xyz', 'token' => 'secret-token-xyz', 'token_hash' => 'hash-only', 'wait_deadline' => '2026-12-21' ] ] );
$approval_json = wp_json_encode( $approval );
jh_check( 'approval record placeholder stores state and metadata', ! is_wp_error( $approval ) && 'approval_email' === ( $approval['kind'] ?? '' ) && 'awaiting_approval' === ( $approval['approval_state'] ?? '' ) && 'hash-only' === ( $approval['data']['token_hash'] ?? '' ) );
jh_check( 'approval record never stores a raw token', false === strpos( $approval_json, 'secret-token-xyz' ) && false === strpos( (string) $approval['data_json'], 'secret-token-xyz' ) && ! isset( $approval['data']['raw_token'] ) && ! isset( $approval['data']['token'] ) );

$GLOBALS['POSTS_STORE'][ $post_id ]['post_title']   = 'Τίτλος fallback';
$GLOBALS['POSTS_STORE'][ $post_id ]['post_content'] = '<p>Κείμενο fallback.</p>';
$fb = $H::record_version( [ 'post_id' => $post_id, 'kind' => 'system_fallback', 'author_type' => 'system', 'role' => 'single_writer', 'provider' => 'openai', 'model' => 'gpt-4o-mini', 'title' => 'Τίτλος fallback', 'content' => '<p>Κείμενο fallback.</p>', 'data' => [ 'origin' => 'fallback', 'reason' => 'team failed' ] ] );
jh_check( 'system/fallback version is numbered and current', ! is_wp_error( $fb ) && 'system_fallback' === $fb['kind'] && 'system' === $fb['author_type'] && 3 === (int) $fb['version_no'] && (int) $fb['id'] === (int) $H::current_version( $post_id )['id'] && 3 === count( $H::versions( $post_id ) ) );
$qa = $H::record_qa_result( $post_id, [ 'passed' => true, 'verdict' => 'pass', 'feedback' => 'Εντάξει', 'findings' => [] ] );
jh_check( 'QA result is recorded against the version hash', ! is_wp_error( $qa ) && 'qa_result' === $qa['kind'] && true === ( $qa['data']['passed'] ?? null ) && md5( '<p>Κείμενο fallback.</p>' ) === (string) ( $qa['data']['version_hash'] ?? '' ) );

// ---------------------------------------------------------------------
// 2. Compare any two versions, showing added/removed words.
// ---------------------------------------------------------------------
$cmp = $H::compare( $post_id, (int) $v1['id'], (int) $v2['id'] );
jh_check( 'compare returns diff html and stats', ! is_wp_error( $cmp ) && false !== strpos( (string) ( $cmp['html'] ?? '' ), '<del class="presshub-pv-del">' ) && false !== strpos( (string) ( $cmp['html'] ?? '' ), '<ins class="presshub-pv-ins">' ) && (int) ( $cmp['stats']['added'] ?? 0 ) > 0 && (int) ( $cmp['stats']['removed'] ?? 0 ) > 0 );
jh_check( 'compare shows old and new words', false !== strpos( (string) $cmp['html'], 'Παλιά' ) && false !== strpos( (string) $cmp['html'], 'Νέα' ) && false !== strpos( (string) $cmp['html'], 'πρώτης' ) && false !== strpos( (string) $cmp['html'], 'δεύτερης' ) );
$cmp_current = $H::compare( $post_id, (int) $v1['id'], 'current' );
jh_check( 'compare accepts the current article as a side', ! is_wp_error( $cmp_current ) && 'current' === ( $cmp_current['to']['which'] ?? 'current' ) || ( ! is_wp_error( $cmp_current ) && (int) $cmp_current['to']['id'] === (int) $fb['id'] ) );
$cmp_bad = $H::compare( $post_id, 999999, (int) $v2['id'] );
jh_check( 'compare refuses a missing version', is_wp_error( $cmp_bad ) );

// ---------------------------------------------------------------------
// 3. Restore while active: new version, old kept, gate and terminal rules.
// ---------------------------------------------------------------------
$before_restore = count( $H::versions( $post_id ) );
$restored = $H::restore_version( $post_id, (int) $v1['id'], 7 );
jh_check( 'restore creates a new human version and keeps old ones', ! is_wp_error( $restored ) && 4 === (int) $restored['version_no'] && 'human_contribution' === $restored['kind'] && 'human' === $restored['author_type'] && 7 === (int) $restored['user_id'] && 'Πρώτος τίτλος' === $restored['title'] && '<p>Παλιά λέξη πρώτης έκδοσης.</p>' === $restored['content'] && 'restore' === ( $restored['data']['action'] ?? '' ) && (int) $restored['data']['restored_from'] === (int) $v1['id'] && $before_restore + 1 === count( $H::versions( $post_id ) ) );
jh_check( 'restore moves the pointer and updates the post content', (int) $restored['id'] === (int) $H::current_version( $post_id )['id'] && 'Πρώτος τίτλος' === $GLOBALS['POSTS_STORE'][ $post_id ]['post_title'] && '<p>Παλιά λέξη πρώτης έκδοσης.</p>' === $GLOBALS['POSTS_STORE'][ $post_id ]['post_content'] && md5( '<p>Παλιά λέξη πρώτης έκδοσης.</p>' ) === (string) get_post_meta( $post_id, '_presshub_drafting_version_hash', true ) );
jh_check( 'restored row stays independent and old rows are untouched', 1 === (int) $H::get( (int) $v1['id'] )['version_no'] && 2 === (int) $H::get( (int) $v2['id'] )['version_no'] && '<p>Παλιά λέξη πρώτης έκδοσης.</p>' !== $H::get( (int) $v2['id'] )['content'] );

// Awaiting approval needs a current passing gate; restoring moves the post back to draft.
update_post_meta( $post_id, '_presshub_journalist_team_state', 'awaiting_approval' );
$GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] = 'pending';
$no_gate = $H::restore_version( $post_id, (int) $v2['id'], 7 );
jh_check( 'restore while awaiting approval refuses without a current passing gate', is_wp_error( $no_gate ) && 'history_restore_gate' === $no_gate->get_error_code() );
$H::record_qa_result( $post_id, [ 'passed' => true, 'verdict' => 'pass', 'feedback' => 'OK', 'findings' => [] ] );
$gate_restore = $H::restore_version( $post_id, (int) $v2['id'], 7 );
jh_check( 'restore while awaiting approval with passing gate creates a new draft version', ! is_wp_error( $gate_restore ) && 5 === (int) $gate_restore['version_no'] && 'draft' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'draft' === $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] && 'Δεύτερος τίτλος' === $GLOBALS['POSTS_STORE'][ $post_id ]['post_title'] );

// A stale QA hash cannot authorise restore while awaiting approval again.
update_post_meta( $post_id, '_presshub_journalist_team_state', 'awaiting_approval' );
$GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] = 'pending';
$stale_restore = $H::restore_version( $post_id, (int) $v1['id'], 7 );
jh_check( 'restore rejects an awaiting-approval article whose QA hash is stale', is_wp_error( $stale_restore ) && 'history_restore_gate' === $stale_restore->get_error_code() );
foreach ( [ 'published', 'scheduled', 'held', 'finalised' ] as $terminal ) {
    update_post_meta( $post_id, '_presshub_journalist_team_state', $terminal );
    $count_before = count( $H::versions( $post_id ) );
    $closed = $H::restore_version( $post_id, (int) $v1['id'], 7 );
    jh_check( "restore is refused once the post is {$terminal}", is_wp_error( $closed ) && 'history_restore_closed' === $closed->get_error_code() && $count_before === count( $H::versions( $post_id ) ) );
}

// ---------------------------------------------------------------------
// 4. Human manual save detection; team writes are ignored.
// ---------------------------------------------------------------------
update_post_meta( $post_id, '_presshub_journalist_team_state', 'draft' );
$GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] = 'draft';
$before_human = count( $H::versions( $post_id ) );
$post_after = (object) [ 'ID' => $post_id, 'post_type' => 'post', 'post_title' => 'Ανθρώπινη αλλαγή', 'post_content' => '<p>Ανθρώπινο κείμενο.</p>', 'post_excerpt' => 'Ανθρώπινη σύνοψη' ];
$H::begin_internal_write();
$H::on_post_updated( $post_id, $post_after, null );
$H::end_internal_write();
jh_check( 'team internal write is not recorded as a human edit', $before_human === count( $H::versions( $post_id ) ) );
$GLOBALS['CURRENT_USER_ID'] = 7;
$GLOBALS['POSTS_STORE'][ $post_id ]['post_title'] = 'Ανθρώπινη αλλαγή';
$GLOBALS['POSTS_STORE'][ $post_id ]['post_content'] = '<p>Ανθρώπινο κείμενο.</p>';
$GLOBALS['POSTS_STORE'][ $post_id ]['post_excerpt'] = 'Ανθρώπινη σύνοψη';
$H::on_post_updated( $post_id, $post_after, (object) [ 'ID' => $post_id ] );
$human_versions = $H::versions( $post_id );
$human_row = end( $human_versions );
jh_check( 'human manual save becomes a new numbered human version', count( $human_versions ) === $before_human + 1 && 'human_contribution' === $human_row['kind'] && 'human' === $human_row['author_type'] && 7 === (int) $human_row['user_id'] && 'Ανθρώπινη αλλαγή' === $human_row['title'] && '<p>Ανθρώπινο κείμενο.</p>' === $human_row['content'] && (int) $human_row['id'] === (int) $H::current_version( $post_id )['id'] );
$H::on_post_updated( $post_id, $post_after, (object) [ 'ID' => $post_id ] );
jh_check( 'identical save does not duplicate a human version', count( $H::versions( $post_id ) ) === $before_human + 1 );
$draft = $H::draft_for_request( $post_id );
jh_check( 'next team step gets the human text as current draft', is_array( $draft ) && 'Ανθρώπινη αλλαγή' === ( $draft['headline'] ?? '' ) && false !== strpos( (string) ( $draft['body'] ?? '' ), 'Ανθρώπινο κείμενο' ) && (int) ( $draft['version_id'] ?? 0 ) === (int) $human_row['id'] );

// Human edit while awaiting approval returns to draft and invalidates the gate hash.
update_post_meta( $post_id, '_presshub_journalist_team_state', 'awaiting_approval' );
$GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] = 'pending';
$H::on_post_updated( $post_id, (object) [ 'ID' => $post_id, 'post_type' => 'post', 'post_title' => 'Αλλαγή σε αναμονή', 'post_content' => '<p>Νέο κείμενο σε αναμονή.</p>', 'post_excerpt' => 'Σύνοψη' ], (object) [ 'ID' => $post_id ] );
jh_check( 'human edit while awaiting approval marks the post draft', 'draft' === get_post_meta( $post_id, '_presshub_journalist_team_state', true ) && 'draft' === $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] && md5( '<p>Νέο κείμενο σε αναμονή.</p>' ) === (string) get_post_meta( $post_id, '_presshub_drafting_version_hash', true ) );

// ---------------------------------------------------------------------
// 5. Next team step builds on the human edit; team/fallback runs record history.
// ---------------------------------------------------------------------
$providers = [ [ 'id' => 'openai-main', 'type' => 'openai', 'name' => 'OpenAI', 'enabled' => true, 'api_key' => 'sk-test', 'base_url' => 'https://api.openai.com/v1', 'default_model' => 'gpt-4o', 'available_models' => [ 'gpt-4o', 'gpt-4o-mini' ] ] ];
$GLOBALS['OPTIONS_STORE'] = [
    'presshub_ai_configured_providers' => $providers,
    'presshub_ai_research_writer_provider' => 'openai-main',
    'presshub_ai_research_writer_model' => 'gpt-4o',
    'presshub_ai_research_orchestrator_provider' => 'openai-main',
    'presshub_ai_research_orchestrator_model' => 'gpt-4o',
    'presshub_ai_research_search_provider' => 'openai-main',
    'presshub_ai_research_search_model' => 'gpt-4o',
    'presshub_ai_journalist_team_enabled' => 1,
    'presshub_ai_journalist_team_fallback_enabled' => 1,
    'presshub_ai_seo_auto_enabled' => 0,
    'presshub_ai_image_feature_enabled' => 0,
    'presshub_ai_qa_enabled' => 0,
    'presshub_ai_seo_review_enabled' => 0,
    'presshub_ai_journalist_team_max_calls' => 30,
    'presshub_ai_journalist_team_max_drafting_rounds' => 2,
    'presshub_ai_journalist_team_max_active_minutes' => 45,
    'presshub_ai_research_articles_min_words' => 450,
    'presshub_ai_research_articles_max_words' => 900,
];
$GLOBALS['GET_POSTS_RESULT'] = [ $post_id ];
$GLOBALS['BH_DATE'] = '2026-12-20';
$topic = [ 'slug' => 'roads', 'topic_key' => 'roads', 'story_key' => 'roads', 'title' => 'Θέμα δρόμων', 'angle' => 'Γωνία', 'story_summary' => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης από τη Δευτέρα και αντιδράσεις κατοίκων.', 'key_names' => [ 'el' => [ 'Λευκωσία', 'δρόμοι' ], 'en' => [ 'Nicosia', 'roads' ], 'tr' => [ 'Lefkoşa', 'yollar' ] ], 'key_questions' => [ 'Ερώτηση;' ], 'web_queries' => [ 'q1' ], 'hindsight_queries' => [], 'matched_dossier_keys' => [], 'matched_entities' => [], 'whats_new' => '' ];
$pack = [
    'date' => '2026-12-20',
    'topic' => [ 'topic_key' => 'roads', 'story_key' => 'roads', 'title' => 'Θέμα δρόμων', 'angle' => 'Γωνία' ],
    'sources' => [
        [ 'ref' => 'web:1', 'kind' => 'web', 'source_type' => 'web_search', 'title' => 'Πηγή 1', 'url' => 'https://news.example/a', 'date' => '2026-12-19', 'content' => 'Ο εκπρόσωπος δήλωσε: Η αλλαγή ισχύει από τη Δευτέρα στην κεντρική λεωφόρο.', 'citable' => true ],
        [ 'ref' => 'web:2', 'kind' => 'web', 'source_type' => 'web_search', 'title' => 'Πηγή 2', 'url' => 'https://news.example/b', 'date' => '2026-12-19', 'content' => 'Οι κάτοικοι ζητούν καθημερινή ενημέρωση για τα έργα.', 'citable' => true ],
    ],
    'verified_sources' => [
        [ 'ref' => 'web:1', 'url' => 'https://news.example/a', 'title' => 'Πηγή 1', 'date' => '2026-12-19', 'source_type' => 'web_search', 'kind' => 'web' ],
        [ 'ref' => 'web:2', 'url' => 'https://news.example/b', 'title' => 'Πηγή 2', 'date' => '2026-12-19', 'source_type' => 'web_search', 'kind' => 'web' ],
    ],
    'dropped' => [], 'cuts' => [], 'quotes_dropped' => 0,
    'memory' => [ 'enabled' => false, 'keys' => [], 'missing' => [], 'count' => 0 ],
    'search' => [ 'provider' => 'openai', 'model' => 'gpt-4o', 'queries_run' => [ 'q1' ], 'dropped' => [], 'usage' => [] ],
];
add_filter( 'presshub_ai_research_articles_evidence_pack', static function () use ( $pack ) { return $pack; }, 10, 3 );
$body_text = 'Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης με στόχο την ασφάλεια πεζών και ποδηλάτων. ';
$body_text .= 'Σύμφωνα με την επίσημη ενημέρωση τα έργα θα εκτελεστούν σε φάσεις και οι αρμόδιες υπηρεσίες θα ενημερώνουν καθημερινά το κοινό για τις αλλαγές στη διαδρομή των λεωφορείων. ';
$body_text .= 'Τοπικοί φορείς ζητούν διαφάνεια και έγκαιρη πληροφόρηση ενώ οι έμποροι εκφράζουν ανησυχία για την κίνηση πελατών στην περιοχή. ';
$body_html = '<p>' . str_repeat( $body_text, 3 ) . '</p>';
$hh_links  = [ 'https://news.example/a' => 'Πηγή 1', 'https://news.example/b' => 'Πηγή 2' ];
foreach ( [ 'Νέες κυκλοφοριακές ρυθμίσεις', 'Αντιδράσεις κατοίκων' ] as $i => $heading ) {
    $url = array_keys( $hh_links )[ $i ];
    $body_html .= '<h2>' . $heading . '</h2><p>' . str_repeat( $body_text, 2 ) . ' <a href="' . esc_url( $url ) . '">' . esc_html( $hh_links[ $url ] ) . '</a>.</p>';
}
$body_html .= '<p>Ο εκπρόσωπος δήλωσε: «Η αλλαγή ισχύει από τη Δευτέρα στην κεντρική λεωφόρο.» και παρέπεμψε στις ανακοινώσεις.</p>';
$article_json = wp_json_encode( [ 'headline' => 'Τελικός τίτλος ομάδας', 'summary' => 'Σύνοψη ομάδας.', 'body' => $body_html, 'source_ids' => [ 'web1', 'web2' ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$team_answers = static function () use ( $article_json ): array {
    return [
        wp_json_encode( [ 'decision' => 'ready', 'reason' => 'Έτοιμο.', 'issues' => [], 'open_doubts' => [], 'waivers' => [ 'fact_check' => [ 'waived' => true, 'reason' => 'Test fixture' ], 'legal_review' => [ 'waived' => true, 'reason' => 'Test fixture' ] ] ], JSON_UNESCAPED_UNICODE ),
        $article_json,
    ];
};
$GLOBALS['BH_REQUESTS'] = [];
$GLOBALS['BH_QUEUE'] = $team_answers();
$GLOBALS['CAPTURE_FILTER'] = static function ( $pre, $args ) {
    $GLOBALS['BH_REQUESTS'][] = [ 'url' => (string) ( $args[0] ?? '' ), 'args' => (array) ( $args[1] ?? [] ) ];
    $next = array_shift( $GLOBALS['BH_QUEUE'] );
    return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => (string) $next ] ] ] ] ) ];
};
// Keep the post active so run_topic builds on the human version.
$GLOBALS['GET_POSTS_RESULT'] = [ $post_id ];
$run = $RA::run_topic( '2026-12-20', $topic );
jh_check( 'team run completes on the human-edited draft', ! is_wp_error( $run ) && 'done' === ( $run['status'] ?? '' ) && (int) ( $run['post_id'] ?? 0 ) === $post_id );
$writer_prompt = '';
foreach ( $GLOBALS['BH_REQUESTS'] as $req ) {
    $b = (string) ( $req['args']['body'] ?? '' );
    $decoded = json_decode( $b, true );
    if ( is_array( $decoded ) && isset( $decoded['messages'] ) && is_array( $decoded['messages'] ) ) {
        $b = implode( "\n", array_map( static function ( $m ) { return (string) ( $m['content'] ?? '' ); }, $decoded['messages'] ) );
    }
    if ( false !== strpos( $b, 'Previous draft to revise' ) ) {
        $writer_prompt = $b;
    }
}
jh_check( 'next team step gives the writer the human draft to revise', '' !== $writer_prompt && false !== strpos( $writer_prompt, 'Νέο κείμενο σε αναμονή' ) );
$after_run = $H::versions( $post_id );
$latest_run = end( $after_run );
jh_check( 'team run adds a new AI version and keeps the human one', 'version' === $latest_run['kind'] && 'ai_role' === $latest_run['author_type'] && 'Τελικός τίτλος ομάδας' === $latest_run['title'] && (int) $latest_run['id'] === (int) $H::current_version( $post_id )['id'] && $latest_run['version_no'] === (int) $human_row['version_no'] + 2 );
$run_kinds = array_column( $H::history( $post_id ), 'kind' );
jh_check( 'team run records contributions, decisions, QA and history', in_array( 'contribution', $run_kinds, true ) && in_array( 'decision', $run_kinds, true ) && in_array( 'qa_result', $run_kinds, true ) );
jh_check( 'latest current version equals the post content after the team run', $H::current_version( $post_id )['title'] === $GLOBALS['POSTS_STORE'][ $post_id ]['post_title'] && $H::current_version( $post_id )['content'] === $GLOBALS['POSTS_STORE'][ $post_id ]['post_content'] );

// Orchestrator failure stops cleanly with no fallback; direct system_fallback version still records and moves the pointer.
$post_fb = 51;
$GLOBALS['OPTIONS_STORE']['presshub_ai_journalist_team_max_human_questions'] = 0;
$GLOBALS['POSTS_STORE'][ $post_fb ] = [ 'ID' => $post_fb, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Θέμα fallback', 'post_content' => '', 'post_excerpt' => '' ];
$GLOBALS['POST_META_STORE'][ $post_fb ] = [ '_presshub_research_article_date' => '2026-12-20', '_presshub_research_article_topic_key' => 'fb', '_presshub_research_article_story_key' => 'fb', '_presshub_journalist_team_state' => 'draft' ];
$GLOBALS['GET_POSTS_RESULT'] = [ $post_fb ];
$GLOBALS['BH_QUEUE'] = [ 'bad one', 'bad two' ];
$topic_fb = array_merge( $topic, [ 'slug' => 'fb', 'topic_key' => 'fb', 'story_key' => 'fb', 'title' => 'Θέμα fallback' ] );
$run_fb = $RA::run_topic( '2026-12-20', $topic_fb );
$fb_rec = $H::record_version( [ 'post_id' => $post_fb, 'kind' => 'system_fallback', 'author_type' => 'system', 'role' => 'single_writer', 'title' => 'Θέμα fallback', 'content' => '<p>System content</p>' ] );
$fb_versions = $H::versions( $post_fb );
$fb_row = end( $fb_versions );
jh_check( 'orchestrator invalid plans stop for editors with no fallback and system_fallback record_version moves pointer', ! is_wp_error( $run_fb ) && 'waiting_question' === ( $run_fb['status'] ?? '' ) && ! empty( $run_fb['question_id'] ) && empty( $run_fb['fallback'] ) && is_array( $fb_rec ) && 'system_fallback' === $fb_row['kind'] && 'system' === $fb_row['author_type'] && (int) $fb_row['id'] === (int) $H::current_version( $post_fb )['id'] );

// ---------------------------------------------------------------------
// 6. Team history box, compare UI, restore form, Hub link, permissions.
// ---------------------------------------------------------------------
$GLOBALS['META_BOXES'] = [];
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts' ];
jh_check( 'Team history box renders nothing without Daily Briefing permission', '' === $H::render_history_box( get_post( $post_id ) ) );
$H::add_meta_box( 'post', get_post( $post_id ) );
jh_check( 'Team history meta box is not registered without Daily Briefing permission', empty( $GLOBALS['META_BOXES'][ $H::METABOX_ID ] ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', PressHub_Capabilities::briefing() ];
$GLOBALS['META_BOXES'] = [];
$H::add_meta_box( 'post', get_post( $post_id ) );
jh_check( 'Team history meta box is registered on a research article', ! empty( $GLOBALS['META_BOXES'][ $H::METABOX_ID ] ) && 'post' === ( $GLOBALS['META_BOXES'][ $H::METABOX_ID ]['screen'] ?? '' ) );
$box = $H::render_history_box( get_post( $post_id ) );
jh_check( 'Team history box lists versions, maker, model and record link', false !== strpos( $box, 'Team history' ) && false !== strpos( $box, 'v1' ) && false !== strpos( $box, 'record_id=77' ) && false !== strpos( $box, 'gpt-4o' ) && false !== strpos( $box, 'Πρώτος τίτλος' ) );
jh_check( 'Team history box shows QA result and compare controls', false !== strpos( $box, 'Εντάξει' ) && false !== strpos( $box, 'name="presshub_team_from"' ) && false !== strpos( $box, 'name="presshub_team_to"' ) && false !== strpos( $box, 'presshub_team_compare' ) );
update_post_meta( $post_id, '_presshub_journalist_team_state', 'draft' );
$box_active = $H::render_history_box( get_post( $post_id ) );
jh_check( 'Team history box offers restore while active with a nonce', false !== strpos( $box_active, 'action="' . admin_url( 'admin-post.php' ) . '"' ) && false !== strpos( $box_active, 'value="' . $H::RESTORE_ACTION . '"' ) && false !== strpos( $box_active, 'Restore' ) && false !== strpos( $box_active, '_wpnonce' ) );
update_post_meta( $post_id, '_presshub_journalist_team_state', 'published' );
$box_closed = $H::render_history_box( get_post( $post_id ) );
jh_check( 'Team history box is view-only after a terminal marker', false === strpos( $box_closed, 'value="' . $H::RESTORE_ACTION . '"' ) && false !== strpos( $box_closed, 'view-only' ) );
update_post_meta( $post_id, '_presshub_journalist_team_state', 'draft' );
$_GET['presshub_team_from'] = (int) $v1['id'];
$_GET['presshub_team_to']   = (int) $v2['id'];
$box_compare = $H::render_history_box( get_post( $post_id ) );
unset( $_GET['presshub_team_from'], $_GET['presshub_team_to'] );
jh_check( 'Team history box shows the chosen comparison', false !== strpos( $box_compare, 'presshub-pv-diff' ) && false !== strpos( $box_compare, '<ins class="presshub-pv-ins">' ) && false !== strpos( $box_compare, '<del class="presshub-pv-del">' ) );
$GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] = 'pending';
$GLOBALS['POSTS_STORE'][ $post_id ]['post_title']  = 'Πρώτος τίτλος';
$GLOBALS['POSTS_STORE'][ $post_id ]['post_content'] = '<p>Παλιά λέξη πρώτης έκδοσης.</p>';
$GLOBALS['POST_META_STORE'][ $post_id ]['_presshub_research_article_date'] = '2026-12-20';
$GLOBALS['POST_META_STORE'][ $post_id ]['_presshub_research_article_topic_key'] = 'roads';
$GLOBALS['POST_META_STORE'][ $post_id ]['_presshub_journalist_team_state'] = 'draft';
$RA::save_run_state( '2026-12-20', [ 'date' => '2026-12-20', 'status' => 'done', 'topics' => [ [ 'slug' => 'roads', 'title' => 'Θέμα δρόμων', 'status' => 'done', 'post_id' => $post_id ] ], 'attempts' => 0, 'started_at' => time(), 'updated_at' => time(), 'next_at' => 0, 'error' => '' ] );
$hub = $RA::render_hub_card( '2026-12-20' );
jh_check( 'Daily Briefing Hub research card links to Team history', false !== strpos( $hub, 'post.php?post=' . $post_id . '&amp;action=edit#presshub-team-history' ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts' ];
add_filter( 'presshub_ai_briefing_cap', static function () { return 'manage_options'; } );
$box_denied = $H::render_history_box( get_post( $post_id ) );
jh_check( 'Team history box hides all entries without Daily Briefing permission', '' === $box_denied );

// Restore handler: permission, nonce and audit.
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts' ];
$GLOBALS['NONCE_VALID'] = 1;
$_POST = [ 'post_id' => $post_id, 'version_id' => (int) $v1['id'] ];
$denied = false;
try { $H::handle_restore(); } catch ( RuntimeException $e ) { $denied = 0 === strpos( $e->getMessage(), 'wp_die:' ); }
jh_check( 'restore handler requires Daily Briefing permission', $denied );
remove_all_filters( 'presshub_ai_briefing_cap' );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', PressHub_Capabilities::briefing() ];
$GLOBALS['NONCE_VALID'] = 0;
$bad_nonce = false;
try { $H::handle_restore(); } catch ( RuntimeException $e ) { $bad_nonce = 0 === strpos( $e->getMessage(), 'check_admin_referer failed' ); }
jh_check( 'restore handler verifies the nonce', $bad_nonce );
$GLOBALS['NONCE_VALID'] = 1;
$before_handler = count( $H::versions( $post_id ) );
$audit_before = count( $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] ?? [] );
$redirect = '';
try { $H::handle_restore(); } catch ( RuntimeException $e ) { $redirect = $e->getMessage(); }
$audit_after = count( $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] ?? [] );
jh_check( 'restore handler restores, audits and redirects back to the editor', 0 === strpos( $redirect, 'wp_safe_redirect:' ) && false !== strpos( $redirect, '#presshub-team-history' ) && count( $H::versions( $post_id ) ) === $before_handler + 1 && $audit_after === $audit_before + 1 );
$_POST = [];

// Team generation records need Daily Briefing permission in the inspector.
$rec_id = PressHub_AI_Generation_Recorder::record( [ 'kind' => 'journalist_writer', 'status' => 'success', 'system_prompt' => 's', 'user_prompt' => 'u', 'response' => 'r', 'config' => [ 'role' => 'writer', 'user_id' => 7 ], 'post_id' => $post_id ] );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts' ];
add_filter( 'presshub_ai_briefing_cap', static function () { return 'manage_options'; } );
jh_check( 'team generation record is hidden without Daily Briefing permission', $rec_id > 0 && ! PressHub_AI_Generation_Inspector::can_view_record( (int) $rec_id ) );
remove_all_filters( 'presshub_ai_briefing_cap' );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', PressHub_Capabilities::briefing() ];
jh_check( 'team generation record opens with Daily Briefing permission', PressHub_AI_Generation_Inspector::can_view_record( (int) $rec_id ) );
jh_check( 'team kinds are not interactive author kinds', ! in_array( 'journalist_writer', PressHub_AI_Generation_Recorder::AUTHOR_KINDS, true ) && PressHub_AI_Generation_Recorder::user_can_open( 'journalist_writer', 7, 7 ) );

// ---------------------------------------------------------------------
// 7. Scoped prune: active post run survives, terminal/preview/no-post prune.
// ---------------------------------------------------------------------
// Active post-linked state and pointer survive past 7 days.
$opt = $H::run_option( $work_key );
jh_check( 'run state uses a presshub option keyed by output and work hash', 0 === strpos( $opt, 'presshub_ai_journalist_team_run_research_article_' ) );
$state = $H::get_post_run_state( $post_id );
jh_check( 'post run state carries output type, work key and current pointer', is_array( $state ) && 'research_article' === ( $state['output_type'] ?? '' ) && $work_key === ( $state['work_key'] ?? '' ) && (int) ( $state['current_version_id'] ?? 0 ) === (int) $H::current_version_id( $post_id ) );
$H::save_run_state( $work_key, array_merge( $state, [ 'updated_at' => strtotime( '2026-12-01 00:00:00' ), 'created_at' => strtotime( '2026-12-01 00:00:00' ), 'date' => '2026-12-20' ] ) );
$GLOBALS['OPTIONS_STORE'][ $H::run_lock_option( $work_key ) ] = time() + 3600;
update_post_meta( $post_id, '_presshub_journalist_team_state', 'draft' );
$H::prune( '2027-01-10' );
jh_check( 'active post-linked run state and pointer are not pruned after 7 days', is_array( get_option( $opt, null ) ) && (int) get_option( $opt, null )['current_version_id'] === (int) $H::current_version( $post_id )['id'] && false !== $H::current_version( $post_id ) );
// Preview and no-post rows, run state and lock prune after 7 days.
$preview = $H::record_preview( [ 'status' => 'done', 'draft' => [ 'headline' => 'Προεπισκόπηση', 'body' => '<p>Δείγμα</p>', 'full_html' => '<h1>Προεπισκόπηση</h1><p>Δείγμα</p>' ], 'calls' => 2, 'generation_record_ids' => [], 'cuts' => [] ], 7, [ 'date' => '2026-12-20', 'topic_key' => 'preview-topic', 'work_key' => 'preview:2026-12-20:preview-topic' ] );
jh_check( 'preview is stored as a no-post history row', ! is_wp_error( $preview ) && 0 === (int) $preview['post_id'] && 'preview' === $preview['kind'] );
$no_post = $H::record( [ 'kind' => 'contribution', 'post_id' => 0, 'work_key' => 'failed:2026-12-20:nopost', 'title' => 'No post', 'content' => 'x', 'created_at' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 00:00:00' ) ) ] );
$H::record_preview( [ 'status' => 'failed', 'reason' => 'no post', 'draft' => null ], 7, [ 'date' => '2026-12-20', 'topic_key' => 'old-preview', 'work_key' => 'preview:2026-12-20:old-preview' ] );
foreach ( $wpdb->tables[ $table ] as &$row_ref ) {
    if ( 'preview' === ( $row_ref['kind'] ?? '' ) || 0 === (int) ( $row_ref['post_id'] ?? 0 ) ) {
        $row_ref['created_at'] = '2026-12-01 00:00:00';
    }
}
unset( $row_ref );
$preview_key = 'preview:2026-12-20:old-preview';
$preview_opt = $H::run_option( $preview_key );
$H::save_run_state( $preview_key, [ 'output_type' => 'research_article', 'work_key' => $preview_key, 'post_id' => 0, 'updated_at' => strtotime( '2026-12-01 00:00:00' ), 'created_at' => strtotime( '2026-12-01 00:00:00' ) ] );
$GLOBALS['OPTIONS_STORE'][ $H::run_lock_option( $preview_key ) ] = time() + 3600;
$removed = $H::prune( '2027-01-10' );
jh_check( 'preview and no-post rows are pruned after 7 days', $removed >= 3 && null === $H::get( (int) $preview['id'] ) && ! is_array( get_option( $preview_opt, null ) ) && ! isset( $GLOBALS['OPTIONS_STORE'][ $H::run_lock_option( $preview_key ) ] ) );
// Terminal post run state prunes; history rows and marker stay.
$post_term = 52;
$GLOBALS['POSTS_STORE'][ $post_term ] = [ 'ID' => $post_term, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Τερματικό', 'post_content' => '<p>Τελικό κείμενο.</p>', 'post_excerpt' => '' ];
$GLOBALS['POST_META_STORE'][ $post_term ] = [ '_presshub_research_article_date' => '2026-12-20', '_presshub_research_article_topic_key' => 'terminal', '_presshub_research_article_story_key' => 'terminal', '_presshub_journalist_team_state' => 'finalised' ];
$vt = $H::record_version( [ 'post_id' => $post_term, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'title' => 'Τερματικό', 'content' => '<p>Τελικό κείμενο.</p>', 'data' => [] ] );
$term_wk = '2026-12-20:terminal';
$term_opt = $H::run_option( $term_wk );
$term_state = $H::get_post_run_state( $post_term );
$H::save_run_state( $term_wk, array_merge( $term_state, [ 'updated_at' => strtotime( '2026-12-01 00:00:00' ), 'created_at' => strtotime( '2026-12-01 00:00:00' ) ] ) );
$H::prune( '2027-01-10' );
jh_check( 'terminal run state prunes after 7 days but history rows and marker stay', ! is_array( get_option( $term_opt, null ) ) && 'finalised' === get_post_meta( $post_term, '_presshub_journalist_team_state', true ) && 1 === count( $H::versions( $post_term ) ) && (int) $H::current_version( $post_term )['id'] === (int) $vt['id'] );

// Post deletion deletes history, run state, lock and markers.
$del_wk = '2026-12-20:terminal';
$lock_del = $H::run_lock_option( $del_wk );
$GLOBALS['OPTIONS_STORE'][ $lock_del ] = time() + 3600;
$H::save_run_state( $del_wk, $term_state );
do_action( 'before_delete_post', $post_term );
jh_check( 'deleting the post removes its history rows, run state, lock and markers', [] === array_values( array_filter( $H::history( $post_term ), static function ( $r ) use ( $post_term ) { return (int) $r['post_id'] === $post_term; } ) ) && ! is_array( get_option( $term_opt, null ) ) && ! isset( $GLOBALS['OPTIONS_STORE'][ $lock_del ] ) && '' === (string) get_post_meta( $post_term, '_presshub_journalist_team_state', true ) && '' === (string) get_post_meta( $post_term, '_presshub_drafting_version_hash', true ) );

// Memory-safe SQL-filtered history queries (prevent OOM on posts with many work_request rows).
$post_oom = 55;
$GLOBALS['POSTS_STORE'][ $post_oom ] = [
    'ID'           => $post_oom,
    'post_type'    => 'post',
    'post_status'  => 'pending',
    'post_title'   => 'OOM Guard Article',
    'post_content' => '<p>Second version content.</p>',
    'post_excerpt' => 'Summary',
];
$GLOBALS['POST_META_STORE'][ $post_oom ] = [
    '_presshub_research_article_date'      => '2026-12-30',
    '_presshub_research_article_topic_key' => 'oom-guard',
    '_presshub_research_article_story_key' => 'oom-guard',
    '_presshub_journalist_team_state'      => 'awaiting_approval',
];
$H::record_work_request( $post_oom, [ 'date' => '2026-12-30', 'topic_key' => 'oom-guard', 'story_key' => 'oom-guard', 'brief' => [ 'title' => 'OOM Guard Article' ] ], [ 'notes' => str_repeat( 'A', 50000 ), 'sources' => [ [ 'ref' => 'web:1', 'source_type' => 'web_search', 'url' => 'https://news.example/oom-1', 'title' => 'First' ] ], 'verified_sources' => [ [ 'ref' => 'web:1', 'source_type' => 'web_search', 'url' => 'https://news.example/oom-1', 'title' => 'First' ] ] ] );
$H::record_version( [ 'post_id' => $post_oom, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'title' => 'OOM v1', 'content' => '<p>First version content.</p>', 'data' => [ 'summary' => 'v1' ] ] );
$H::record_work_request( $post_oom, [ 'date' => '2026-12-30', 'topic_key' => 'oom-guard', 'story_key' => 'oom-guard', 'brief' => [ 'title' => 'OOM Guard Article' ] ], [ 'notes' => str_repeat( 'B', 50000 ), 'sources' => [ [ 'ref' => 'web:1', 'source_type' => 'web_search', 'url' => 'https://news.example/oom-2', 'title' => 'Second' ] ], 'verified_sources' => [ [ 'ref' => 'web:1', 'source_type' => 'web_search', 'url' => 'https://news.example/oom-2', 'title' => 'Second' ] ] ] );
$oom_v2 = $H::record_version( [ 'post_id' => $post_oom, 'kind' => 'version', 'author_type' => 'ai_role', 'role' => 'writer', 'title' => 'OOM v2', 'content' => '<p>Second version content.</p>', 'data' => [ 'summary' => 'v2' ] ] );
$H::record_qa_result( $post_oom, [ 'passed' => true, 'verdict' => 'pass', 'feedback' => 'Looks good.' ] );
$H::record( [ 'post_id' => $post_oom, 'kind' => 'comment_report', 'round' => 1, 'author_type' => 'system', 'role' => 'orchestrator', 'title' => 'Round 1 report', 'content' => 'Done', 'data' => [ 'outcome' => 'revised', 'comment_report' => [ [ 'comment_id' => 'c1', 'text' => 'Verify date', 'status' => 'done' ] ] ] ] );
$H::record_work_request( $post_oom, [ 'date' => '2026-12-30', 'topic_key' => 'oom-guard', 'story_key' => 'oom-guard', 'brief' => [ 'title' => 'OOM Guard Article' ] ], [ 'notes' => str_repeat( 'C', 50000 ), 'sources' => [ [ 'ref' => 'web:1', 'source_type' => 'web_search', 'url' => 'https://news.example/oom-latest', 'title' => 'Latest' ] ], 'verified_sources' => [ [ 'ref' => 'web:1', 'source_type' => 'web_search', 'url' => 'https://news.example/oom-latest', 'title' => 'Latest' ] ] ] );

$has_full_history_scan = static function ( array $queries, int $pid ): bool {
    foreach ( $queries as $q ) {
        if ( is_string( $q ) && 1 === preg_match( '/SELECT\s+\*\s+FROM\s+\S*presshub_journalist_team_history\s+WHERE\s+post_id\s*=\s*' . $pid . '\s+ORDER\s+BY\s+id\s+ASC/i', $q ) ) {
            return true;
        }
    }
    return false;
};

$wpdb->queries = [];
$oom_latest_wr = method_exists( $H, 'latest_by_kind' ) ? $H::latest_by_kind( $post_oom, 'work_request' ) : null;
$oom_q_latest  = implode( "\n", $wpdb->queries );
jh_check(
    'latest_by_kind returns newest work_request with SQL kind filter and LIMIT 1',
    is_array( $oom_latest_wr )
        && false !== strpos( (string) ( $oom_latest_wr['data']['evidence_pack']['sources'][0]['url'] ?? '' ), 'https://news.example/oom-latest' )
        && false !== strpos( $oom_q_latest, "kind = 'work_request'" )
        && false !== stripos( $oom_q_latest, 'LIMIT 1' )
        && ! $has_full_history_scan( $wpdb->queries, $post_oom )
);

$wpdb->queries = [];
$oom_pack = $H::latest_evidence_pack( $post_oom );
jh_check(
    'latest_evidence_pack reads only latest work_request via LIMIT 1 without full scan',
    'https://news.example/oom-latest' === (string) ( $oom_pack['sources'][0]['url'] ?? '' )
        && ! $has_full_history_scan( $wpdb->queries, $post_oom )
);

$wpdb->queries = [];
$oom_reports = method_exists( $H, 'rows_by_kinds' ) ? $H::rows_by_kinds( $post_oom, [ 'comment_report' ] ) : [];
$oom_q_rep   = implode( "\n", $wpdb->queries );
jh_check(
    'rows_by_kinds returns only requested comment_report rows via SQL kind IN filter',
    1 === count( $oom_reports )
        && 'comment_report' === (string) ( $oom_reports[0]['kind'] ?? '' )
        && false !== stripos( $oom_q_rep, "kind IN ('comment_report')" )
        && ! $has_full_history_scan( $wpdb->queries, $post_oom )
);

$wpdb->queries = [];
$oom_versions = $H::versions( $post_oom );
jh_check(
    'versions queries only version kinds without full history scan',
    2 === count( $oom_versions )
        && 1 === (int) ( $oom_versions[0]['version_no'] ?? 0 )
        && 2 === (int) ( $oom_versions[1]['version_no'] ?? 0 )
        && ! $has_full_history_scan( $wpdb->queries, $post_oom )
);

$wpdb->queries = [];
$oom_light = method_exists( $H, 'history_light' ) ? $H::history_light( $post_oom ) : [];
$oom_light_wr = array_values( array_filter( $oom_light, static function ( $r ) { return 'work_request' === ( $r['kind'] ?? '' ); } ) );
$oom_light_qa = array_values( array_filter( $oom_light, static function ( $r ) { return 'qa_result' === ( $r['kind'] ?? '' ); } ) );
$oom_light_cr = array_values( array_filter( $oom_light, static function ( $r ) { return 'comment_report' === ( $r['kind'] ?? '' ); } ) );
jh_check(
    'history_light omits work_request data blobs while preserving qa_result and comment_report data in id order',
    7 === count( $oom_light )
        && 3 === count( $oom_light_wr )
        && [] === ( $oom_light_wr[0]['data'] ?? null )
        && '' === (string) ( $oom_light_wr[0]['data_json'] ?? 'nonempty' )
        && ! empty( $oom_light_qa[0]['data']['passed'] )
        && 'Verify date' === (string) ( $oom_light_cr[0]['data']['comment_report'][0]['text'] ?? '' )
        && ! $has_full_history_scan( $wpdb->queries, $post_oom )
);

update_post_meta( $post_oom, '_presshub_journalist_team_approval', [ 'approval_state' => 'awaiting_approval', 'round' => 1, 'comment_round' => 0, 'approver_id' => 9, 'approver_ids' => [ 9 ], 'deadline' => time() + 3600 ] );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'manage_options' ];
$wpdb->queries = [];
$oom_hist_html = $H::render_history_box( get_post( $post_oom ) );
$oom_pkg       = class_exists( 'PressHub_AI_Journalist_Approval' ) ? PressHub_AI_Journalist_Approval::approval_package( $post_oom ) : [];
$oom_box_html  = class_exists( 'PressHub_AI_Journalist_Approval' ) ? PressHub_AI_Journalist_Approval::render_box( get_post( $post_oom ) ) : '';
jh_check(
    'rendering Team history box and Approval box runs zero unfiltered full history scans',
    ! $has_full_history_scan( $wpdb->queries, $post_oom )
        && false !== strpos( $oom_hist_html, 'OOM v2' )
        && false !== strpos( $oom_hist_html, 'QA passed' )
        && false !== strpos( $oom_hist_html, 'Verify date' )
        && 'https://news.example/oom-latest' === (string) ( $oom_pkg['sources'][0]['url'] ?? '' )
        && false !== strpos( $oom_box_html, 'Editor approval' )
);

// work_key_for_post() without post meta and on_delete_post() avoid full history scans.
unset( $GLOBALS['POST_META_STORE'][ $post_oom ]['_presshub_research_article_date'], $GLOBALS['POST_META_STORE'][ $post_oom ]['_presshub_research_article_topic_key'] );
$wpdb->queries = [];
$oom_wk = $H::work_key_for_post( $post_oom );
jh_check(
    'work_key_for_post avoids full history scan when meta is missing',
    '2026-12-30:oom-guard' === $oom_wk && ! $has_full_history_scan( $wpdb->queries, $post_oom )
);
$wpdb->queries = [];
$H::on_delete_post( $post_oom );
jh_check(
    'on_delete_post avoids full history scan',
    ! $has_full_history_scan( $wpdb->queries, $post_oom )
);

// Uninstall cleanup: drop history table, remove history options and team markers.
$GLOBALS['OPTIONS_STORE']['presshub_ai_journalist_team_history_db_version'] = '1.0.0';
$GLOBALS['POSTS_STORE'][ $post_id ]['ID'] = $post_id;
$GLOBALS['POST_META_STORE'][ $post_id ]['_presshub_journalist_team_state'] = 'draft';
$GLOBALS['POST_META_STORE'][ $post_id ]['_presshub_drafting_version_hash'] = 'abc';
$GLOBALS['GET_POSTS_RESULT'] = [];
$wpdb->queries = [];
defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', 'presshub-ai-editor/presshub-ai-editor.php' );
include dirname( __DIR__ ) . '/uninstall.php';
$drop_logged = false;
foreach ( $wpdb->queries as $q ) {
    if ( is_string( $q ) && false !== stripos( $q, 'DROP TABLE' ) && false !== strpos( $q, 'presshub_journalist_team_history' ) ) {
        $drop_logged = true;
    }
}
jh_check( 'uninstall drops the history table', $drop_logged );
jh_check( 'uninstall removes history options and team markers', ! isset( $GLOBALS['OPTIONS_STORE']['presshub_ai_journalist_team_history_db_version'] ) && ! isset( $GLOBALS['OPTIONS_STORE'][ $H::RUN_INDEX ] ) && '' === (string) ( $GLOBALS['POST_META_STORE'][ $post_id ]['_presshub_journalist_team_state'] ?? '' ) && '' === (string) ( $GLOBALS['POST_META_STORE'][ $post_id ]['_presshub_drafting_version_hash'] ?? '' ) );

echo $failures > 0 ? "JournalistHistoryTest: {$checks} checks, {$failures} failed.\n" : "JournalistHistoryTest: OK ({$checks} checks)\n";
exit( $failures > 0 ? 1 : 0 );
