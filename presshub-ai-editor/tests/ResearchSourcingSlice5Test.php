<?php
/**
 * #566 (#554 slice 5): originality/source-tier principle in prompts, legacy
 * default upgrade, and the full Source Mix (kept/dropped by source_type and
 * tier) in the QA review and approval package email.
 *
 * Acceptance tests written before implementation (red first).
 */

if ( ! function_exists( 'delete_post_meta' ) ) { function delete_post_meta( $post_id, $key, $value = '' ) { unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] ); return true; } }
if ( ! function_exists( 'add_meta_box' ) ) { function add_meta_box( ...$a ) { return true; } }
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
        return $u && ( ! empty( $u->allcaps[ $cap ] ) || in_array( $cap, (array) ( $u->caps ?? [] ), true ) );
    }
}
if ( ! function_exists( 'set_url_scheme' ) ) { function set_url_scheme( $url, $scheme = null ) { return 'https' === $scheme ? preg_replace( '#^http://#i', 'https://', (string) $url ) : (string) $url; } }
require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
require_once __DIR__ . '/settings-sections-helper.php';

$failures = 0;
$checks   = 0;
function s5_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$E = 'PressHub_AI_Research_Evidence';
$S = 'PressHub_AI_Settings_Storage';
$H = 'PressHub_AI_Journalist_History';
$A = 'PressHub_AI_Journalist_Approval';
$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
( new PressHub_AI_Settings() )->register_settings();
PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Token_Logger::create_table();
PressHub_AI_Audit_Logger::create_table();
PressHub_AI_QA_Review_Store::create_table();
PressHub_AI_Journalist_History::create_table();
PressHub_AI_Journalist_Approval::create_table();

function s5_reset( array $over = [] ): void {
    global $wpdb;
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_qa_notify_editor' => 1,
        'presshub_ai_qa_editor_email' => 'qa-editor@example.test',
        'admin_email' => 'site-admin@example.test',
        'blogname' => 'PressHub',
        'presshub_ai_briefing_sources' => [
            [ 'id' => 'src_news', 'name' => 'News', 'url' => 'https://www.news.com.cy', 'type' => 'text_news', 'enabled' => true ],
            [ 'id' => 'src_gov', 'name' => 'Gov', 'url' => 'https://data.gov.cy', 'type' => 'text_news', 'enabled' => true ],
        ],
    ], $over );
    $GLOBALS['POSTS_STORE'] = [];
    $GLOBALS['POST_META_STORE'] = [];
    $GLOBALS['SENT_EMAILS'] = [];
    $GLOBALS['MOCK_USERS'] = [];
    $GLOBALS['CURRENT_USER_ID'] = 1;
    $wpdb->tables = [];
    $wpdb->auto_increments = [];
    PressHub_AI_Journalist_History::create_table();
    PressHub_AI_Journalist_Approval::create_table();
    PressHub_AI_QA_Review_Store::create_table();
}

function s5_sources(): array {
    return [
        [ 'ref' => 'web:1', 'url' => 'https://data.gov.cy/report', 'title' => 'Official data', 'source_type' => 'web_search', 'kind' => 'web', 'language' => 'el' ],
        [ 'ref' => 'web:2', 'url' => 'https://www.worldwire.org/story', 'title' => 'World report', 'source_type' => 'web_search', 'kind' => 'web', 'language' => 'en' ],
        [ 'ref' => 'web:3', 'url' => 'https://en.news.com.cy/b', 'title' => 'English edition', 'source_type' => 'web_search', 'kind' => 'web', 'language' => 'en' ],
        [ 'ref' => 'web:4', 'url' => 'https://www.news.com.cy/a', 'title' => 'Greek edition', 'source_type' => 'web_search', 'kind' => 'web', 'language' => 'el' ],
        [ 'ref' => 'archive:1', 'url' => 'https://example.test/archive/1', 'title' => 'Archive', 'source_type' => 'archive', 'kind' => 'internal', 'language' => 'el' ],
    ];
}

function s5_pack( array $extra = [] ): array {
    return array_merge( [
        'verified_sources' => s5_sources(),
        'sources' => s5_sources(),
        'source_stats' => [
            'web' => [ 'label' => 'Web sources', 'kept' => 4, 'dropped' => 2, 'reasons' => [ 'no_page_text' => 1, 'not_relevant' => 1 ], 'notes' => [], 'tiers' => [ 'primary_official' => 1, 'international_media' => 1, 'daily_news_outlet' => 2 ] ],
            'social' => [ 'label' => 'Social posts', 'kept' => 1, 'dropped' => 3, 'reasons' => [ 'not_relevant' => 3 ], 'notes' => [], 'tiers' => [ 'social_primary' => 3 ] ],
            'academic' => [ 'label' => 'Academic papers', 'kept' => 1, 'dropped' => 0, 'reasons' => [], 'notes' => [], 'tiers' => [] ],
            'archive' => [ 'label' => 'Own published articles', 'kept' => 1, 'dropped' => 0, 'reasons' => [], 'notes' => [], 'tiers' => [] ],
        ],
        'cut_metric' => [
            'by_source_type' => [
                'web_search' => [ 'kept' => 4, 'dropped' => 2 ],
                'academic' => [ 'kept' => 1, 'dropped' => 0 ],
                'archive' => [ 'kept' => 1, 'dropped' => 0 ],
                'social_post' => [ 'kept' => 1, 'dropped' => 3 ],
                'press_release' => [ 'kept' => 0, 'dropped' => 0 ],
                'document' => [ 'kept' => 0, 'dropped' => 0 ],
                'trending' => [ 'kept' => 0, 'dropped' => 0 ],
                'dossier_story' => [ 'kept' => 0, 'dropped' => 0 ],
                'memory' => [ 'kept' => 0, 'dropped' => 0 ],
                'correction' => [ 'kept' => 0, 'dropped' => 0 ],
                'ledger' => [ 'kept' => 0, 'dropped' => 0 ],
            ],
            'by_tier' => [
                'primary_official' => [ 'kept' => 1, 'dropped' => 1 ],
                'academic' => [ 'kept' => 1, 'dropped' => 0 ],
                'international_media' => [ 'kept' => 1, 'dropped' => 1 ],
                'social_primary' => [ 'kept' => 1, 'dropped' => 3 ],
                'daily_news_outlet' => [ 'kept' => 2, 'dropped' => 2 ],
                'archive' => [ 'kept' => 1, 'dropped' => 0 ],
            ],
        ],
    ], $extra );
}

function s5_make_post( int $id, array $sources, array $pack = [] ): void {
    $GLOBALS['POSTS_STORE'][ $id ] = [
        'ID' => $id, 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Research draft',
        'post_content' => '<p>Body</p><h2>Πηγές</h2>', 'post_excerpt' => 'Summary', 'post_author' => 9,
    ];
    $GLOBALS['POST_META_STORE'][ $id ] = [
        '_presshub_research_article_date' => '2026-12-20',
        '_presshub_research_article_topic_key' => 'roads',
        '_presshub_research_article_story_key' => 'roads',
        '_presshub_research_article_sources' => $sources,
    ];
    if ( $pack ) {
        $req = PressHub_AI_Journalist_Research_Profile::work_request_from_evidence( '2026-12-20', [
            'slug' => 'roads', 'story_key' => 'roads', 'title' => 'Road changes', 'angle' => 'Angle',
            'key_questions' => [], 'web_queries' => [], 'hindsight_queries' => [],
        ], $pack, $id, 'team' );
        PressHub_AI_Journalist_History::record_work_request( $id, $req, $pack );
    }
}

// =========================================================================
// A. Prompt assets: originality/source-tier principle and orchestrator gaps.
// =========================================================================
$root = dirname( __DIR__ );
$principles = (string) file_get_contents( $root . '/assets/prompts/research/editorial_principles.txt' );
s5_check( 'editorial principles add an Originality & Source-Tier Diversity principle', false !== stripos( $principles, 'Originality & Source-Tier Diversity' ) && false !== stripos( $principles, 'daily_news_outlet' ) && false !== stripos( $principles, 'source tier' ) && false !== stripos( $principles, 'hard limits' ) );
$orch = (string) file_get_contents( $root . '/assets/prompts/research/orchestrator.txt' );
s5_check( 'orchestrator prompt closes gaps when daily_news_outlet dominates the source_mix', false !== strpos( $orch, 'daily_news_outlet' ) && false !== stripos( $orch, 'dominates' ) && false !== strpos( $orch, 'source_mix' ) && false !== strpos( $orch, 'source_tier' ) && false !== stripos( $orch, 'gap' ) );
s5_check( 'orchestrator prompt allows any story-geography language/localization and the slice 3/4 tools (academic, PDF, social)', false !== stripos( $orch, 'localization' ) && false !== stripos( $orch, 'BCP-47' ) && false !== strpos( $orch, 'academic_search' ) && false !== stripos( $orch, 'PDF' ) && false !== strpos( $orch, 'social_monitor' ) && ( false !== stripos( $orch, 'geometry' ) || false !== stripos( $orch, 'geography' ) ) );

// =========================================================================
// B. Legacy default upgrade for the stored editorial principles text.
// =========================================================================
s5_reset();
$legacy_path = __DIR__ . '/fixtures/research-editorial-principles-pre-566.txt';
$legacy_text = (string) file_get_contents( $legacy_path );
$legacy_hash = hash( 'sha256', trim( str_replace( [ "\r\n", "\r" ], "\n", $legacy_text ) ) );
s5_check( 'legacy editorial principles fixture matches the shipped pre-566 default hash', 'db25efe852a356ce2c40e64f60d04c07e6e9bb9c313e160a4db555c3add08ef6' === $legacy_hash );
s5_check( 'settings expose legacy editorial principles detection and upgrade', method_exists( $S, 'is_legacy_research_principles' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles'] = $legacy_text;
$upgraded = $S::get_research_principles();
s5_check( 'unedited old stored editorial principles upgrade to the current asset and persist', method_exists( $S, 'is_legacy_research_principles' ) && false !== stripos( $upgraded, 'Originality & Source-Tier Diversity' ) && trim( (string) ( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles'] ?? '' ) ) === trim( (string) file_get_contents( $root . '/assets/prompts/research/editorial_principles.txt' ) ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles'] = 'My edited principles marker.';
s5_check( 'edited stored editorial principles are kept unchanged', 'My edited principles marker.' === $S::get_research_principles() );
$GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles'] = $legacy_text;
$S::seed_default_research_principles();
s5_check( 'seeding upgrades an unedited stored old default too', false !== stripos( (string) ( $GLOBALS['OPTIONS_STORE']['presshub_ai_research_principles'] ?? '' ), 'Originality & Source-Tier Diversity' ) );

// =========================================================================
// C. Full Source Mix helper: kept/dropped by source_type and tier.
// =========================================================================
s5_reset();
$sources = s5_sources();
$pack = s5_pack();
s5_check( 'source_mix_full helper exists', method_exists( $E, 'source_mix_full' ) && method_exists( $E, 'source_mix_full_lines' ) && method_exists( $E, 'source_mix_full_text' ) );
$full = method_exists( $E, 'source_mix_full' ) ? $E::source_mix_full( $sources, $pack ) : [];
$by_type = (array) ( $full['by_source_type'] ?? [] );
$by_tier = (array) ( $full['by_tier'] ?? [] );
s5_check( 'full source mix reports kept/dropped by source_type', 4 === (int) ( $by_type['web_search']['kept'] ?? -1 ) && 2 === (int) ( $by_type['web_search']['dropped'] ?? -1 ) && 1 === (int) ( $by_type['social_post']['kept'] ?? -1 ) && 3 === (int) ( $by_type['social_post']['dropped'] ?? -1 ) && 1 === (int) ( $by_type['academic']['kept'] ?? -1 ) && 0 === (int) ( $by_type['academic']['dropped'] ?? -1 ) && 1 === (int) ( $by_type['archive']['kept'] ?? -1 ) );
s5_check( 'full source mix reports kept/dropped by tier', 1 === (int) ( $by_tier['primary_official']['kept'] ?? -1 ) && 1 === (int) ( $by_tier['primary_official']['dropped'] ?? -1 ) && 1 === (int) ( $by_tier['academic']['kept'] ?? -1 ) && 1 === (int) ( $by_tier['international_media']['kept'] ?? -1 ) && 1 === (int) ( $by_tier['social_primary']['kept'] ?? -1 ) && 3 === (int) ( $by_tier['social_primary']['dropped'] ?? -1 ) && 2 === (int) ( $by_tier['daily_news_outlet']['kept'] ?? -1 ) && 2 === (int) ( $by_tier['daily_news_outlet']['dropped'] ?? -1 ) && 1 === (int) ( $by_tier['archive']['kept'] ?? -1 ) );
$full_lines = method_exists( $E, 'source_mix_full_lines' ) ? $E::source_mix_full_lines( $sources, $pack ) : [];
$full_text = method_exists( $E, 'source_mix_full_text' ) ? $E::source_mix_full_text( $sources, $pack ) : '';
s5_check( 'full source mix lines keep the one-line summary and add source_type and tier kept/dropped breakdowns', count( $full_lines ) >= 2 && false !== strpos( (string) ( $full_lines[0] ?? '' ), 'source_type' ) && false !== strpos( (string) ( $full_lines[0] ?? '' ), 'Web search 4/2' ) && false !== strpos( (string) ( $full_lines[0] ?? '' ), 'Social post 1/3' ) && false !== strpos( (string) ( $full_lines[1] ?? '' ), 'tier' ) && false !== strpos( (string) ( $full_lines[1] ?? '' ), 'Daily news 2/2' ) && false !== strpos( (string) ( $full_lines[1] ?? '' ), 'Social 1/3' ) && false !== strpos( $full_text, 'Source mix:' ) && false !== strpos( $full_text, 'Primary/official 1/1' ) );
$fallback_stats = method_exists( $E, 'source_mix_full' ) ? $E::source_mix_full( $sources, [ 'source_stats' => $pack['source_stats'] ] ) : [];
s5_check( 'full source mix derives dropped/tier counts from source_stats when cut_metric is absent', method_exists( $E, 'source_mix_full' ) && 4 === (int) ( $fallback_stats['by_source_type']['web_search']['kept'] ?? -1 ) && 2 === (int) ( $fallback_stats['by_source_type']['web_search']['dropped'] ?? -1 ) && 2 === (int) ( $fallback_stats['by_tier']['daily_news_outlet']['dropped'] ?? -1 ) && 3 === (int) ( $fallback_stats['by_tier']['social_primary']['dropped'] ?? -1 ) );
$fallback_only = method_exists( $E, 'source_mix_full' ) ? $E::source_mix_full( $sources, [] ) : [];
s5_check( 'full source mix falls back to the verified sources when no pack is stored', method_exists( $E, 'source_mix_full' ) && 4 === (int) ( $fallback_only['by_source_type']['web_search']['kept'] ?? -1 ) && 0 === (int) ( $fallback_only['by_source_type']['web_search']['dropped'] ?? -1 ) && 2 === (int) ( $fallback_only['by_tier']['daily_news_outlet']['kept'] ?? -1 ) );

// Evidence build records kept/dropped tiers in cut_metric.
$built = null;
try {
    $ref = new ReflectionMethod( $E, 'build_cut_metric' );
    $ref->setAccessible( true );
    $built = $ref->invoke( null, $pack['source_stats'], [], [], [], $sources );
} catch ( ReflectionException $e ) {
    $built = null;
}
s5_check( 'cut metric aggregates kept/dropped by tier from verified sources and dropped tiers', is_array( $built ) && 1 === (int) ( $built['by_tier']['primary_official']['kept'] ?? -1 ) && 2 === (int) ( $built['by_tier']['daily_news_outlet']['kept'] ?? -1 ) && 2 === (int) ( $built['by_tier']['daily_news_outlet']['dropped'] ?? -1 ) && 3 === (int) ( $built['by_tier']['social_primary']['dropped'] ?? -1 ) );

// History work_request keeps the stats needed by QA and approval later.
s5_reset();
s5_make_post( 930, $sources, $pack );
$stored_pack = method_exists( $H, 'latest_evidence_pack' ) ? $H::latest_evidence_pack( 930 ) : [];
s5_check( 'work_request history stores source_stats and cut_metric for QA/approval Source Mix', method_exists( $H, 'latest_evidence_pack' ) && ! empty( $stored_pack['source_stats'] ) && ! empty( $stored_pack['cut_metric']['by_source_type'] ) && ! empty( $stored_pack['cut_metric']['by_tier'] ) );

// =========================================================================
// D. QA review email (gate and plain failure) includes the full Source Mix.
// =========================================================================
s5_reset();
s5_make_post( 930, $sources, $pack );
$GLOBALS['SENT_EMAILS'] = [];
$gate_sent = PressHub_AI_QA_Reviewer::notify_editor_failure( 930, [
    'score' => 20, 'feedback' => 'Low score.', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'verdict' => 'fail', 'content_hash' => 'h-gate',
    'checks' => [
        'editorial' => [ 'result' => 'fail', 'score' => 20, 'threshold' => 80, 'feedback' => 'Low score.' ],
        'legal' => [ 'result' => 'pass' ],
        'seo' => [ 'result' => 'pass' ],
    ],
], 'post' );
$gate_mail = (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' );
s5_check( 'QA gate email shows the full Source Mix by source_type and tier with kept/dropped counts', $gate_sent && false !== strpos( $gate_mail, 'Source mix:' ) && false !== strpos( $gate_mail, 'Source mix by source_type (kept/dropped):' ) && false !== strpos( $gate_mail, 'Web search 4/2' ) && false !== strpos( $gate_mail, 'Social post 1/3' ) && false !== strpos( $gate_mail, 'Source mix by tier (kept/dropped):' ) && false !== strpos( $gate_mail, 'Daily news 2/2' ) && false !== strpos( $gate_mail, 'Social 1/3' ) && false !== strpos( $gate_mail, 'el 3' ) && false !== strpos( $gate_mail, 'en 2' ) );

$GLOBALS['SENT_EMAILS'] = [];
$plain_sent = PressHub_AI_QA_Reviewer::notify_editor_failure( 930, [
    'score' => 20, 'feedback' => 'Low score.', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'verdict' => 'fail', 'content_hash' => 'h-plain',
], 'post' );
$plain_mail = (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' );
s5_check( 'QA failure email also shows the full Source Mix with kept/dropped counts', $plain_sent && false !== strpos( $plain_mail, 'Source mix by source_type (kept/dropped):' ) && false !== strpos( $plain_mail, 'Web search 4/2' ) && false !== strpos( $plain_mail, 'Source mix by tier (kept/dropped):' ) && false !== strpos( $plain_mail, 'Daily news 2/2' ) );

// =========================================================================
// E. Approval package and email include the full Source Mix, escaped.
// =========================================================================
s5_reset( [
    'presshub_ai_research_approvers' => [ 9 ],
    'presshub_ai_journalist_team_approval_wait_hours' => 24,
] + presshub_test_mail_options() );
$GLOBALS['CURRENT_USER_ID'] = 9;
$GLOBALS['MOCK_USERS'] = [
    9 => (object) [ 'ID' => 9, 'user_email' => 'approver@example.test', 'display_name' => 'Approver', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, PressHub_Capabilities::briefing() => true ] ],
];
$post_pack = s5_pack( [
    'cut_metric' => array_merge( s5_pack()['cut_metric'], [
        'by_source_type' => array_merge( s5_pack()['cut_metric']['by_source_type'], [
            '<script>alert("source-mix-xss")</script>' => [ 'kept' => 1, 'dropped' => 0 ],
        ] ),
    ] ),
] );
s5_make_post( 931, $sources, $post_pack );
$pkg = $A::approval_package( 931, [ 'round' => 1 ] );
$pkg_lines = (array) ( $pkg['source_mix_full_lines'] ?? [] );
$pkg_full = (array) ( $pkg['source_mix_full'] ?? [] );
s5_check( 'approval package keeps the one-line Source Mix and adds full kept/dropped mix', false !== strpos( (string) ( $pkg['source_mix_line'] ?? '' ), 'Source mix:' ) && 4 === (int) ( $pkg_full['by_source_type']['web_search']['kept'] ?? -1 ) && 2 === (int) ( $pkg_full['by_source_type']['web_search']['dropped'] ?? -1 ) && 2 === (int) ( $pkg_full['by_tier']['daily_news_outlet']['kept'] ?? -1 ) && 2 === (int) ( $pkg_full['by_tier']['daily_news_outlet']['dropped'] ?? -1 ) );
$GLOBALS['SENT_EMAILS'] = [];
$approval_sent = false;
$approval_body = '';
if ( method_exists( $A, 'send_approval_email' ) ) {
    $m = new ReflectionMethod( $A, 'send_approval_email' );
    $m->setAccessible( true );
    $approval_sent = (bool) $m->invoke( null, 931, 'RAWTOKEN', [ 'round' => 1, 'deadline' => time() + 3600, 'approver_id' => 9 ], '', '', 9, $pkg, 'approval' );
    $approval_body = (string) ( $GLOBALS['SENT_EMAILS'][0]['message'] ?? '' );
}
s5_check( 'approval email shows the full Source Mix by source_type and tier with kept/dropped counts', $approval_sent && false !== strpos( $approval_body, 'Source mix' ) && false !== strpos( $approval_body, 'Source mix by source_type (kept/dropped):' ) && false !== strpos( $approval_body, 'Web search 4/2' ) && false !== strpos( $approval_body, 'Source mix by tier (kept/dropped):' ) && false !== strpos( $approval_body, 'Daily news 2/2' ) && false !== strpos( $approval_body, 'Social 1/3' ) );
s5_check( 'approval email escapes the full Source Mix HTML', false !== strpos( $approval_body, '&lt;script&gt;alert(&quot;source-mix-xss&quot;)&lt;/script&gt;' ) && false === strpos( $approval_body, '<script>alert("source-mix-xss")</script>' ) && false !== strpos( (string) ( $pkg_lines[0] ?? '' ), '<script>' ) );

// Approval package with no stored pack still shows the kept mix from sources.
s5_reset( [
    'presshub_ai_research_approvers' => [ 9 ],
    'presshub_ai_journalist_team_approval_wait_hours' => 24,
] + presshub_test_mail_options() );
$GLOBALS['CURRENT_USER_ID'] = 9;
$GLOBALS['MOCK_USERS'] = [
    9 => (object) [ 'ID' => 9, 'user_email' => 'approver@example.test', 'display_name' => 'Approver', 'roles' => [ 'editor' ], 'allcaps' => [ 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, PressHub_Capabilities::briefing() => true ] ],
];
s5_make_post( 932, $sources, [] );
$pkg_no_pack = $A::approval_package( 932, [ 'round' => 1 ] );
$lines_no_pack = (array) ( $pkg_no_pack['source_mix_full_lines'] ?? [] );
s5_check( 'approval package without a stored pack still shows the full Source Mix with zero drops', count( $lines_no_pack ) >= 2 && false !== strpos( (string) ( $lines_no_pack[0] ?? '' ), 'Web search 4/0' ) && false !== strpos( (string) ( $lines_no_pack[1] ?? '' ), 'Daily news 2/0' ) );

// =========================================================================
// F. Help, docs and version bump.
// =========================================================================
$help = (string) file_get_contents( $root . '/includes/class-help-admin.php' );
s5_check( 'Help explains the originality/source-tier principle and full Source Mix in QA and approval emails', false !== stripos( $help, 'Originality' ) && false !== stripos( $help, 'source-tier' ) && false !== stripos( $help, 'daily_news_outlet' ) && false !== stripos( $help, 'kept/dropped' ) && false !== stripos( $help, 'Source Mix' ) );
$docs = (string) file_get_contents( dirname( $root ) . '/docs/research-orchestrator.md' );
s5_check( 'research orchestrator docs record slice 5 behaviour', false !== strpos( $docs, 'Originality & Source-Tier Diversity' ) && false !== strpos( $docs, 'daily_news_outlet' ) && false !== stripos( $docs, 'kept/dropped' ) && false !== strpos( $docs, 'slice 5' ) && false !== strpos( $docs, '#566' ) );
$plugin_src = (string) file_get_contents( $root . '/presshub-ai-editor.php' );
$s5_has_bump = 1 === preg_match( '/\* Version:\s*([0-9.]+)/', $plugin_src, $s5_vh ) && 1 === preg_match( "/define\( 'PRESSHUB_AI_VERSION', '([^']+)' \);/", $plugin_src, $s5_vc );
s5_check( 'plugin version is bumped above 2.143.42 in header and constant', $s5_has_bump && version_compare( $s5_vh[1], '2.143.42', '>' ) && $s5_vh[1] === $s5_vc[1] && PRESSHUB_AI_VERSION === $s5_vh[1] );

echo "ResearchSourcingSlice5Test: {$checks} checks, {$failures} failed.\n";
if ( 0 === $failures ) {
    echo "OK\n";
}
exit( $failures > 0 ? 1 : 0 );
