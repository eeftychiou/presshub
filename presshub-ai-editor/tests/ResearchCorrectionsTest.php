<?php
/**
 * #534: corrections and updates for published research articles with a visible
 * Greek reader notice, stored history, audit trail and opt-in editorial
 * corrections guidance for later research runs.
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
if ( ! function_exists( 'untrailingslashit' ) ) {
    function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }
}
if ( ! function_exists( 'get_users' ) ) {
    function get_users( $args = [] ) {
        $out = [];
        foreach ( (array) ( $GLOBALS['MOCK_USERS'] ?? [] ) as $u ) {
            if ( ! empty( $u->ID ) ) { $out[] = $u; }
        }
        return $out;
    }
}
if ( ! function_exists( 'user_can' ) ) {
    function user_can( $user_id, $cap ) {
        $u = $GLOBALS['MOCK_USERS'][ (int) $user_id ] ?? null;
        if ( ! $u ) { return false; }
        return ! empty( $u->allcaps[ $cap ] ) || in_array( $cap, (array) ( $u->caps ?? [] ), true );
    }
}
require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
if ( ! function_exists( 'set_url_scheme' ) ) {
    function set_url_scheme( $url, $scheme = null ) {
        if ( 'https' === $scheme ) { return preg_replace( '#^http://#i', 'https://', (string) $url ); }
        return (string) $url;
    }
}
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$failures = 0;
$checks   = 0;
function rc_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$T  = 'PressHub_AI_Research_Corrections';
$C  = 'PressHub_AI_Corrections';
$S  = 'PressHub_AI_Settings_Storage';
$L  = 'PressHub_AI_Prompt_Loader';
$RA = 'PressHub_AI_Research_Articles';

rc_check( 'corrections class exists', class_exists( $T ) );
if ( ! class_exists( $T ) ) {
    echo "ResearchCorrectionsTest: {$checks} checks, {$failures} failed.\n";
    exit( 1 );
}
$T::register_hooks();
$RA::register_hooks();
( new PressHub_AI_Settings() )->register_settings();
PressHub_AI_Audit_Logger::create_table();
PressHub_AI_Journalist_History::create_table();

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 9;
$GLOBALS['MOCK_USERS'] = [
    9  => (object) [ 'ID' => 9, 'display_name' => 'Anna Editor', 'user_email' => 'anna@example.test', 'user_login' => 'anna_login', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'publish_posts' => true ] ],
    12 => (object) [ 'ID' => 12, 'display_name' => 'Subscriber Person', 'user_email' => 'sub@example.test', 'user_login' => 'sub_login', 'roles' => [ 'subscriber' ], 'allcaps' => [ 'read' => true ] ],
];
$now = strtotime( '2026-12-26 10:00:00 UTC' );
$GLOBALS['CURRENT_TEST_TIME'] = $now;
$GLOBALS['WP_GMT_OFFSET']     = 0;
$T::set_now( $now );
$C::set_now( $now );
$GLOBALS['OPTIONS_STORE'] = [];

function rc_reset_post( int $id, string $status = 'publish', bool $research = true, string $title = 'Αλλαγές στους δρόμους της Λευκωσίας', string $body = '' ): void {
    if ( '' === $body ) {
        $body = '<p>Πρώτη παράγραφος για τις αλλαγές στους δρόμους.</p><h2>Πηγές</h2><ul><li><a href="https://example.test/a">Πηγή</a></li></ul>';
    }
    $GLOBALS['POSTS_STORE'][ $id ] = [
        'ID'           => $id,
        'post_type'    => 'post',
        'post_status'  => $status,
        'post_title'   => $title,
        'post_content' => $body,
        'post_excerpt' => '',
    ];
    $GLOBALS['POST_STATUSES'][ $id ] = $status;
    $GLOBALS['POST_META_STORE'][ $id ] = [];
    if ( $research ) {
        $GLOBALS['POST_META_STORE'][ $id ]['_presshub_research_article_date']      = '2026-12-26';
        $GLOBALS['POST_META_STORE'][ $id ]['_presshub_research_article_topic_key'] = 'road-tolls-2026-12-26';
        $GLOBALS['POST_META_STORE'][ $id ]['_presshub_research_article_story_key'] = 'road-tolls';
        $GLOBALS['POST_META_STORE'][ $id ]['_presshub_journalist_team_state']       = 'published' === $status ? 'published' : 'held';
    }
}

$published_body = '<p>Πρώτη παράγραφος για τις αλλαγές στους δρόμους.</p><h2>Πηγές</h2><ul><li><a href="https://example.test/a">Πηγή</a></li></ul>';
rc_reset_post( 101, 'publish', true, 'Αλλαγές στους δρόμους της Λευκωσίας', $published_body );
rc_reset_post( 102, 'draft', true );
rc_reset_post( 103, 'pending', true );
rc_reset_post( 104, 'publish', false );
rc_reset_post( 105, 'future', true );

// ---------------------------------------------------------------------
// 1. Templates: asset defaults, settings registration, sanitizer, prefill.
// ---------------------------------------------------------------------
rc_check( 'default correction template asset', 'Διόρθωση — {date}: {text}' === trim( $L::get_research_correction_notice_template() ) );
rc_check( 'default update template asset', 'Ενημέρωση — {date}: {text}' === trim( $L::get_research_update_notice_template() ) );
rc_check( 'storage getters fall back to assets', 'Διόρθωση — {date}: {text}' === $S::get_research_correction_notice_template() && 'Ενημέρωση — {date}: {text}' === $S::get_research_update_notice_template() );
update_option( 'presshub_ai_research_correction_notice_template', "  Διόρθωση: {date} — {text}  " );
update_option( 'presshub_ai_research_update_notice_template', "##  Ενημέρωση: {date} — {text}  " );
rc_check( 'storage getters read saved templates trimmed', 'Διόρθωση: {date} — {text}' === $S::get_research_correction_notice_template() && '##  Ενημέρωση: {date} — {text}' === $S::get_research_update_notice_template() );
$long = str_repeat( 'α', 900 );
rc_check( 'template sanitizer bounds length at 500 chars', 500 === mb_strlen( $S::sanitize_research_correction_notice_template( $long ) ) && 500 === mb_strlen( $S::sanitize_research_update_notice_template( $long ) ) );
rc_check( 'empty custom template falls back to asset', '' === $S::sanitize_research_correction_notice_template( '   ' ) );
$registry = PressHub_Settings_Registry::all();
rc_check( 'both templates registered active rendered in briefing/research', isset( $registry['presshub_ai_research_correction_notice_template'], $registry['presshub_ai_research_update_notice_template'] )
    && 'active' === ( $registry['presshub_ai_research_correction_notice_template']['status'] ?? '' )
    && 'active' === ( $registry['presshub_ai_research_update_notice_template']['status'] ?? '' )
    && ! empty( $registry['presshub_ai_research_correction_notice_template']['rendered'] )
    && ! empty( $registry['presshub_ai_research_update_notice_template']['rendered'] )
    && 'briefing' === ( $registry['presshub_ai_research_correction_notice_template']['tab'] ?? '' )
    && 'research' === ( $registry['presshub_ai_research_correction_notice_template']['group'] ?? '' )
    && 'briefing' === ( $registry['presshub_ai_research_update_notice_template']['tab'] ?? '' )
    && 'research' === ( $registry['presshub_ai_research_update_notice_template']['group'] ?? '' ) );
$renderer = new PressHub_AI_Settings_Render();
ob_start();
$renderer->render_research_correction_notice_template_field();
$field_c = (string) ob_get_clean();
ob_start();
$renderer->render_research_update_notice_template_field();
$field_u = (string) ob_get_clean();
rc_check( 'template fields print Load default template and Clear with asset defaults', false !== strpos( $field_c, 'Load default template' ) && false !== strpos( $field_c, 'Διόρθωση' ) && false !== strpos( $field_u, 'Load default template' ) && false !== strpos( $field_u, 'Ενημέρωση' ) && false === strpos( $field_c, 'style=' ) && false === strpos( $field_u, 'style=' ) );
// Reset templates to defaults for the rest of the test.
delete_option( 'presshub_ai_research_correction_notice_template' );
delete_option( 'presshub_ai_research_update_notice_template' );

// ---------------------------------------------------------------------
// 2. Visibility and published-research gate.
// ---------------------------------------------------------------------
rc_check( 'published research post recognised; unpublished/other not', true === $T::is_published_research_article( 101 )
    && false === $T::is_published_research_article( 102 )
    && false === $T::is_published_research_article( 103 )
    && false === $T::is_published_research_article( 104 )
    && false === $T::is_published_research_article( 105 )
    && false === $T::is_published_research_article( 999 ) );
$box = $T::render_box( get_post( 101 ) );
rc_check( 'box shows on published research article prefilled corrections/updates', false !== strpos( $box, 'id="presshub-research-corrections"' ) );
rc_check( 'box contains both prefilled Greek notices with today date', false !== strpos( $box, 'Διόρθωση — 26 December 2026: ' ) && false !== strpos( $box, 'Ενημέρωση — 26 December 2026: ' ) );
rc_check( 'box has correction memory checkbox checked by default and no checkbox in update form', 1 === preg_match( '/name="feed_memory"[^>]*checked="checked"/', $box ) && 2 === substr_count( $box, 'name="correction_type"' ) );
rc_check( 'box has separate nonce forms and no inline styles', 2 === substr_count( $box, 'name="_wpnonce"' ) && 2 === substr_count( $box, 'admin-post.php' ) && false === strpos( $box, 'style=' ) );
rc_check( 'box hidden for draft/pending/future/non-research posts', '' === $T::render_box( get_post( 102 ) ) && '' === $T::render_box( get_post( 103 ) ) && '' === $T::render_box( get_post( 104 ) ) && '' === $T::render_box( get_post( 105 ) ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read' ];
rc_check( 'box hidden without Daily Briefing permission', '' === $T::render_box( get_post( 101 ) ) );
$no_cap = $T::record( 101, [ 'type' => 'correction', 'notice' => 'Διόρθωση — 26 December 2026: Λάθος.' ] );
rc_check( 'record refused without Daily Briefing permission', is_wp_error( $no_cap ) && 'forbidden' === $no_cap->get_error_code() );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['META_BOXES'] = [];
$T::add_meta_box( 'post', get_post( 101 ) );
$T::add_meta_box( 'post', get_post( 102 ) );
rc_check( 'meta box registered only for published research article', isset( $GLOBALS['META_BOXES'][ $T::METABOX_ID ] ) && 1 === count( $GLOBALS['META_BOXES'] ) );

// ---------------------------------------------------------------------
// 3. Refusals: non-published post, invalid type, missing notice.
// ---------------------------------------------------------------------
foreach ( [ 102, 103, 104, 105 ] as $bad_post ) {
    $r = $T::record( $bad_post, [ 'type' => 'correction', 'notice' => 'Διόρθωση — 26 December 2026: Λάθος.' ] );
    rc_check( "record refuses non-published/other post {$bad_post}", is_wp_error( $r ) && 'not_published_research_article' === $r->get_error_code() );
}
$bad_type = $T::record( 101, [ 'type' => 'delete', 'notice' => 'Διόρθωση — 26 December 2026: Λάθος.' ] );
rc_check( 'record refuses unknown type', is_wp_error( $bad_type ) && 'invalid_type' === $bad_type->get_error_code() );
$no_notice = $T::record( 101, [ 'type' => 'correction', 'notice' => '   ' ] );
rc_check( 'record refuses blank notice', is_wp_error( $no_notice ) && 'missing_notice' === $no_notice->get_error_code() );
rc_check( 'refused saves leave content and records untouched', $published_body === get_post( 101 )->post_content && [] === $T::get_records( 101 ) );

// Handler guards (permission + nonce) run before redirect/exit.
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read' ];
$threw = false;
try {
    $T::handle_record();
} catch ( \Throwable $e ) {
    $threw = false !== strpos( $e->getMessage(), 'wp_die' );
}
rc_check( 'handler refuses without permission before nonce', $threw );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['NONCE_VALID'] = false;
$threw = false;
try {
    $T::handle_record();
} catch ( \Throwable $e ) {
    $threw = false !== strpos( $e->getMessage(), 'check_admin_referer failed' );
}
rc_check( 'handler checks its own nonce', $threw );
$GLOBALS['NONCE_VALID'] = true;

// ---------------------------------------------------------------------
// 4. Record a correction: notice at top, record data, memory feed, audit.
// ---------------------------------------------------------------------
$c_notice = 'Διόρθωση — 26 December 2026: Το άρθρο ανέφερε λανθασμένα τον αριθμό των θέσεων στάθμευσης· η ορθή τιμή είναι 120.';
$c_reason = 'Έλεγχος πηγής: το δελτίο τύπου του δήμου δίνει 120 θέσεις.';
$GLOBALS['OPTIONS_STORE']['presshub_ai_corrections'] = [];
$GLOBALS['OPTIONS_STORE']['presshub_ai_memory_bridge_enabled'] = 0;
$res = $T::record( 101, [ 'type' => 'correction', 'notice' => $c_notice, 'reason' => $c_reason, 'feed_memory' => true ] );
rc_check( 'record correction returns record array, not WP_Error', is_array( $res ) && ! is_wp_error( $res ) );
$record = is_array( $res ) ? $res : [];
rc_check( 'record stores type, notice, reason, timestamp, editor display name and version fingerprint', 'correction' === ( $record['type'] ?? '' )
    && $c_notice === ( $record['notice'] ?? '' )
    && $c_reason === ( $record['reason'] ?? '' )
    && $now === (int) ( $record['date'] ?? 0 )
    && 9 === (int) ( $record['editor_id'] ?? 0 )
    && 'Anna Editor' === ( $record['editor_name'] ?? '' )
    && md5( $published_body ) === ( $record['version_hash'] ?? '' )
    && false === strpos( (string) ( $record['editor_name'] ?? '' ), 'anna@example' )
    && false === strpos( (string) ( $record['editor_name'] ?? '' ), 'anna_login' ) );
$content = (string) get_post( 101 )->post_content;
rc_check( 'public notice block is placed at the top of the article before the first paragraph and Πηγές', 0 === strpos( $content, '<div class="presshub-research-notices"' )
    && false !== strpos( $content, 'presshub-research-notice-correction' )
    && false !== strpos( $content, $c_notice )
    && strpos( $content, $c_notice ) < strpos( $content, 'Πρώτη παράγραφος' )
    && strpos( $content, 'Πρώτη παράγραφος' ) < strpos( $content, 'Πηγές' ) );
$stored = $T::get_records( 101 );
rc_check( 'record stored on the article meta', 1 === count( $stored ) && $c_notice === ( $stored[0]['notice'] ?? '' ) );
rc_check( 'public notice block stored for safe rebuilds', $T::get_notice_html( 101 ) === $content ? false : '' !== $T::get_notice_html( 101 ) && 0 === strpos( (string) $T::get_notice_html( 101 ), '<div class="presshub-research-notices"' ) );
$mem_id = (string) ( $record['memory_id'] ?? '' );
rc_check( 'correction added to editorial corrections guidance with id', '' !== $mem_id );
$mem = '' !== $mem_id ? $C::get( $mem_id ) : null;
rc_check( 'memory correction fact ties notice to story key and article title, keeps internal reason as wrong claim', is_array( $mem )
    && false !== strpos( (string) ( $mem['fact'] ?? '' ), $c_notice )
    && false !== strpos( (string) ( $mem['fact'] ?? '' ), 'road-tolls' )
    && false !== strpos( (string) ( $mem['fact'] ?? '' ), 'Αλλαγές στους δρόμους της Λευκωσίας' )
    && $c_reason === (string) ( $mem['wrong'] ?? '' )
    && true === ( $mem['active'] ?? false )
    && '2026-12-26' === (string) ( $mem['since'] ?? '' ) );
rc_check( 'memory correction match terms include story key and title names', is_array( $mem ) && in_array( 'road-tolls', (array) ( $mem['match'] ?? [] ), true ) && in_array( 'Αλλαγές', (array) ( $mem['match'] ?? [] ), true ) );
$audit_rows = $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] ?? [];
$our_audit = null;
foreach ( $audit_rows as $row ) {
    if ( 'research_correction_recorded' === (string) ( $row['event_type'] ?? '' ) ) { $our_audit = $row; }
}
rc_check( 'correction save audited with editor, date and type', is_array( $our_audit ) && 'post' === (string) ( $our_audit['entity_type'] ?? '' ) && '101' === (string) ( $our_audit['entity_id'] ?? '' ) );
$audit_details = is_array( $our_audit ) ? (string) ( $our_audit['details'] ?? '' ) : '';
rc_check( 'audit details include type/date/editor without notice body or reason', false !== strpos( $audit_details, '"type":"correction"' ) && false !== strpos( $audit_details, '"date":"2026-12-26"' ) && false !== strpos( $audit_details, '"editor_id":9' ) && false === strpos( $audit_details, $c_reason ) && false === strpos( $audit_details, $c_notice ) );
$after_first = (string) get_post( 101 )->post_content;

// ---------------------------------------------------------------------
// 5. Edit article text, preserve notices, record an update.
// ---------------------------------------------------------------------
$edited_content = str_replace( 'Πρώτη παράγραφος για τις αλλαγές στους δρόμους.', 'Πρώτη παράγραφος μετά τη διόρθωση του ρεπορτάζ.', $after_first ) . '<p>Νέα παράγραφος με στοιχεία.</p>';
$saved_data = PressHub_AI_Research_Corrections::preserve_notices_on_save(
    [ 'post_type' => 'post', 'post_status' => 'publish', 'post_content' => $edited_content ],
    [ 'ID' => 101 ]
);
$saved = is_array( $saved_data ) ? (string) ( $saved_data['post_content'] ?? '' ) : '';
$edited_clean = '<p>Πρώτη παράγραφος μετά τη διόρθωση του ρεπορτάζ.</p><h2>Πηγές</h2><ul><li><a href="https://example.test/a">Πηγή</a></li></ul><p>Νέα παράγραφος με στοιχεία.</p>';
rc_check( 'normal article save keeps the canonical notice block at the top and edited text', 0 === strpos( $saved, '<div class="presshub-research-notices"' )
    && false !== strpos( $saved, $c_notice )
    && false !== strpos( $saved, 'Πρώτη παράγραφος μετά τη διόρθωση του ρεπορτάζ.' )
    && 1 === substr_count( $saved, '<div class="presshub-research-notices"' )
    && $saved === $T::get_notice_html( 101 ) . $edited_clean );
$GLOBALS['POSTS_STORE'][ 101 ]['post_content'] = $saved;
$T::set_now( $now + 3600 );
$C::set_now( $now + 3600 );
$u_notice = 'Ενημέρωση — 26 December 2026: Προστέθηκαν τα νέα στοιχεία της σημερινής ανακοίνωσης.';
$u_res = $T::record( 101, [ 'type' => 'update', 'notice' => $u_notice, 'reason' => 'Νέα ανακοίνωση δήμου.', 'feed_memory' => true ] );
$records = $T::get_records( 101 );
rc_check( 'update recorded and offered memory feed ignored', is_array( $u_res ) && 'update' === ( $records[0]['type'] ?? '' ) && '' === (string) ( $records[0]['memory_id'] ?? '' ) && false === (bool) ( $records[0]['feed_memory'] ?? true ) && 1 === count( $C::active() ) );
rc_check( 'records kept newest first and append-only (both notices remain)', 2 === count( $records ) && 'correction' === ( $records[1]['type'] ?? '' ) && $c_notice === ( $records[1]['notice'] ?? '' ) );
$content2 = (string) get_post( 101 )->post_content;
$pos_u = strpos( $content2, $u_notice );
$pos_c = strpos( $content2, $c_notice );
rc_check( 'public block lists newest update first, older correction stays visible after it', false !== $pos_u && false !== $pos_c && $pos_u < $pos_c && 0 === strpos( $content2, '<div class="presshub-research-notices"' ) && 2 === substr_count( $content2, '<p class="presshub-research-notice-' ) );
rc_check( 'update version fingerprint matches edited body without the notice block', md5( $edited_clean ) === ( $records[0]['version_hash'] ?? '' ) && $records[0]['version_hash'] !== $records[1]['version_hash'] && 0 === strpos( $content2, $T::get_notice_html( 101 ) . $edited_clean ) );
$update_audit = null;
foreach ( ( $GLOBALS['wpdb']->tables['wp_presshub_ai_audit_logs'] ?? [] ) as $row ) {
    if ( 'research_update_recorded' === (string) ( $row['event_type'] ?? '' ) ) { $update_audit = $row; }
}
rc_check( 'update save audited with type/date/editor', is_array( $update_audit ) && false !== strpos( (string) ( $update_audit['details'] ?? '' ), '"type":"update"' ) && false !== strpos( (string) ( $update_audit['details'] ?? '' ), '"date":"2026-12-26"' ) );

// A normal save that tries to drop or rewrite the notice block cannot remove it.
$dropped_data = $T::preserve_notices_on_save(
    [ 'post_type' => 'post', 'post_status' => 'publish', 'post_content' => '<p>Άλλη αλλαγή χωρίς το πλαίσιο.</p>' ],
    [ 'ID' => 101 ]
);
$dropped = is_array( $dropped_data ) ? (string) ( $dropped_data['post_content'] ?? '' ) : '';
rc_check( 'notices cannot be edited away from the public article on a normal save', 0 === strpos( $dropped, $T::get_notice_html( 101 ) ) && false !== strpos( $dropped, 'Άλλη αλλαγή χωρίς το πλαίσιο.' ) && false !== strpos( $dropped, $u_notice ) && false !== strpos( $dropped, $c_notice ) && 1 === substr_count( $dropped, '<div class="presshub-research-notices"' ) );
$tampered_data = $T::preserve_notices_on_save(
    [ 'post_type' => 'post', 'post_status' => 'publish', 'post_content' => str_replace( $c_notice, 'Παραποιημένη ειδοποίηση', $dropped ) ],
    [ 'ID' => 101 ]
);
$tampered = is_array( $tampered_data ) ? (string) ( $tampered_data['post_content'] ?? '' ) : '';
rc_check( 'tampered notice text is replaced with the stored canonical notices', false === strpos( $tampered, 'Παραποιημένη ειδοποίηση' ) && false !== strpos( $tampered, $c_notice ) && 0 === strpos( $tampered, $T::get_notice_html( 101 ) ) );

// ---------------------------------------------------------------------
// 6. Opt-out, escaping and memory-feed failure tolerance.
// ---------------------------------------------------------------------
rc_reset_post( 201, 'publish', true, 'Δεύτερο άρθρο για τα διόδια', '<p>Σώμα δεύτερου άρθρου.</p>' );
$before_mem = count( $C::active() );
$opt_out = $T::record( 201, [ 'type' => 'correction', 'notice' => 'Διόρθωση — 26 December 2026: <script>alert(1)</script> Λάθος.', 'reason' => '<b>εσωτερικό</b>', 'feed_memory' => false ] );
$opts = $T::get_records( 201 );
rc_check( 'unchecked correction saves the notice but does not feed editorial guidance', is_array( $opt_out ) && 1 === count( $opts ) && '' === (string) ( $opts[0]['memory_id'] ?? 'x' ) && false === (bool) ( $opts[0]['feed_memory'] ?? true ) && $before_mem === count( $C::active() ) );
$box201 = $T::render_box( get_post( 201 ) );
$hub201 = $T::render_hub_box( 201 );
rc_check( 'notice, reason and editor text escaped in box and public block', false === strpos( (string) get_post( 201 )->post_content, '<script>' ) && false !== strpos( (string) get_post( 201 )->post_content, '&lt;script&gt;' ) && false === strpos( $box201, '<script>' ) && false === strpos( $box201, '<b>εσωτερικό</b>' ) && false !== strpos( $box201, '&lt;b&gt;εσωτερικό&lt;/b&gt;' ) && false === strpos( $hub201, '<script>' ) && false !== strpos( $hub201, 'Anna Editor' ) && false !== strpos( $hub201, 'road-tolls' ) && false !== strpos( $hub201, 'Δεύτερο άρθρο για τα διόδια' ) );
rc_check( 'hub box links to the article corrections box and hidden without permission', false !== strpos( $hub201, 'post.php?post=201' ) && false !== strpos( $hub201, '#presshub-research-corrections' ) && '' === $T::render_hub_box( 102 ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read' ];
rc_check( 'hub box hidden without Daily Briefing permission', '' === $T::render_hub_box( 201 ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];

rc_reset_post( 301, 'publish', true, 'X', '<p>Σύντομο.</p>' );
$GLOBALS['POST_META_STORE'][ 301 ]['_presshub_research_article_story_key'] = '';
$GLOBALS['POST_META_STORE'][ 301 ]['_presshub_research_article_topic_key'] = '';
$before_mem = count( $C::active() );
$feed_fail = $T::record( 301, [ 'type' => 'correction', 'notice' => 'Διόρθωση — 26 December 2026: Κάτι λάθος.', 'feed_memory' => true ] );
$ff = $T::get_records( 301 );
rc_check( 'notice still saved when editorial guidance feed cannot find a usable term', is_array( $feed_fail ) && 1 === count( $ff ) && '' === (string) ( $ff[0]['memory_id'] ?? 'x' ) && ! empty( $ff[0]['memory_error'] ) && $before_mem === count( $C::active() ) && 0 === strpos( (string) get_post( 301 )->post_content, '<div class="presshub-research-notices"' ) );

// Long notice is bounded before saving.
$long_notice = str_repeat( 'α', 700 );
$long_res = $T::record( 301, [ 'type' => 'update', 'notice' => $long_notice, 'feed_memory' => false ] );
$rec301 = $T::get_records( 301 );
rc_check( 'over-long notice is clipped to MAX_NOTICE before writing', is_array( $long_res ) && mb_strlen( (string) ( $rec301[0]['notice'] ?? '' ) ) <= $T::MAX_NOTICE && mb_strlen( (string) ( $rec301[0]['notice'] ?? '' ) ) > 0 );

// ---------------------------------------------------------------------
// 7. Hub card shows corrections for a published research article.
// ---------------------------------------------------------------------
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_articles_run_2026-12-26'] = [
    'status' => 'done',
    'topics' => [
        [ 'post_id' => 101, 'status' => 'done', 'slug' => 'road-tolls-2026-12-26', 'title' => 'Αλλαγές στους δρόμους της Λευκωσίας' ],
        [ 'post_id' => 201, 'status' => 'done', 'slug' => 'tolls-2026-12-26', 'title' => 'Δεύτερο άρθρο για τα διόδια' ],
        [ 'post_id' => 102, 'status' => 'pending', 'slug' => 'pending-one', 'title' => 'Εκκρεμές' ],
    ],
];
$old_get = $_GET;
$_GET = [ 'page' => 'presshub-ai-research-articles', 'post_id' => 101, 'tab' => 'review' ];
ob_start();
PressHub_AI_Research_Articles_Admin::render_page();
$card = (string) ob_get_clean();
rc_check( 'Research articles workbench shows the full corrections list for a published article', false !== strpos( $card, 'presshub-research-corrections-hub' )
    && false !== strpos( $card, $c_notice )
    && false !== strpos( $card, $u_notice )
    && false !== strpos( $card, 'Anna Editor' ) );
$_GET = [ 'page' => 'presshub-ai-research-articles', 'date' => '2026-12-26' ];
ob_start();
PressHub_AI_Research_Articles_Admin::render_page();
$corr_list = (string) ob_get_clean();
rc_check( 'Research articles list shows the pending topic row on that date', false !== strpos( $corr_list, 'Post #102' ) );
$_GET = [ 'page' => 'presshub-ai-research-articles', 'post_id' => 201, 'tab' => 'review' ];
ob_start();
PressHub_AI_Research_Articles_Admin::render_page();
$card201 = (string) ob_get_clean();
$_GET = $old_get;
rc_check( 'workbench escapes correction and internal reason text', false === strpos( $card201, '<script>' ) && false !== strpos( $card201, '&lt;script&gt;' ) && false !== strpos( $card201, '&lt;b&gt;εσωτερικό&lt;/b&gt;' ) );

// ---------------------------------------------------------------------
// 8. Help page explains corrections and updates.
// ---------------------------------------------------------------------
$help = PressHub_AI_Help_Admin::build_page();
$plain_help = wp_strip_all_tags( $help );
rc_check( 'Help explains corrections and updates for published research articles', false !== stripos( $plain_help, 'Corrections and updates' )
    && false !== stripos( $plain_help, 'published research article' )
    && false !== stripos( $plain_help, 'internal corrections' )
    && false !== stripos( $plain_help, 'Correction notice template' ) );

if ( $failures > 0 ) {
    echo "ResearchCorrectionsTest: FAIL ({$failures} of {$checks} checks failed)\n";
    exit( 1 );
}
echo "ResearchCorrectionsTest: ALL {$checks} CHECKS PASSED\n";
echo "OK\n";
