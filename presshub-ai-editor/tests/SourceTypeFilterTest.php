<?php
/**
 * SourceTypeFilterTest — 2.108.0: the sources list can be filtered by type.
 *
 *  1. source_type_group(): web (news websites, RSS), social (social_*), media (rest).
 *  2. source_type_filter_options(): "All types", the three groups and every
 *     supported type, each with its count.
 *  3. render_source_row() carries data-type for the filter.
 *  4. assets/admin.js re-renders rows with data-type, uses the same groups,
 *     and filters on change.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';

if ( ! function_exists( 'plugin_dir_path' ) ) {
    function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
}
if ( ! function_exists( 'plugin_dir_url' ) ) {
    function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; }
}
if ( ! function_exists( 'register_deactivation_hook' ) ) {
    function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; }
}
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );

require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
require_once dirname( __DIR__ ) . '/includes/class-settings-render.php';

$failures = 0;
$checks   = 0;
function stf_check( $label, $condition ) {
    global $failures, $checks;
    $checks++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}

$r = 'PressHub_AI_Settings_Render';

// 1. Groups.
stf_check( 'text_news is web', 'web' === $r::source_type_group( 'text_news' ) );
stf_check( 'rss_feed is web', 'web' === $r::source_type_group( 'rss_feed' ) );
stf_check( 'document_portal is web', 'web' === $r::source_type_group( 'document_portal' ) );
stf_check( 'social_x is social', 'social' === $r::source_type_group( 'social_x' ) );
stf_check( 'social_tiktok is social', 'social' === $r::source_type_group( 'social_tiktok' ) );
stf_check( 'social_facebook is social', 'social' === $r::source_type_group( 'social_facebook' ) );
stf_check( 'youtube is media', 'media' === $r::source_type_group( 'youtube' ) );
stf_check( 'podcast_audio is media', 'media' === $r::source_type_group( 'podcast_audio' ) );

// 2. Options and counts.
$sources = [
    [ 'type' => 'text_news' ],
    [ 'type' => 'text_news' ],
    [ 'type' => 'rss_feed' ],
    [ 'type' => 'social_x' ],
    [ 'type' => 'social_facebook' ],
    [ 'type' => 'youtube' ],
];
$opts = $r::source_type_filter_options( $sources );
$top  = $opts[''] ?? [];
stf_check( 'All types counts every source', 'All types (6)' === ( $top[''] ?? '' ) );
stf_check( 'web group count', 'News websites & RSS (3)' === ( $top['group:web'] ?? '' ) );
stf_check( 'social group count', 'Social media (2)' === ( $top['group:social'] ?? '' ) );
stf_check( 'media group count', 'Video & audio (1)' === ( $top['group:media'] ?? '' ) );
$single = $opts['One type'] ?? [];
foreach ( array_keys( PressHub_AI_Settings_Storage::get_supported_media_types() ) as $key ) {
    stf_check( "single option for {$key}", isset( $single[ $key ] ) );
}
stf_check( 'single text_news count', 'News Website (HTML) (2)' === ( $single['text_news'] ?? '' ) );
stf_check( 'single social_tiktok count is 0', 'TikTok Account (0)' === ( $single['social_tiktok'] ?? '' ) );

// 3. Row data-type.
$render = new PressHub_AI_Settings_Render();
$row    = $render->render_source_row( [ 'id' => 'src_x', 'name' => 'X', 'url' => 'https://x.com/someone', 'type' => 'social_x', 'enabled' => true ] );
stf_check( 'row carries data-type', false !== strpos( $row, 'data-type="social_x"' ) );

// The filter is a view choice, not a setting: it must not mark the section unsaved.
ob_start();
$render->render_briefing_sources_field();
$field = (string) ob_get_clean();
stf_check( 'filter select is skipped by the dirty tracker', 1 === preg_match( '/<select id="presshub-sources-type-filter" class="[^"]*\\bpresshub-no-dirty\\b/', $field ) );

// 4. Page script.
$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin.js' );
stf_check( 'JS rows carry data-type', false !== strpos( $js, "'\" data-type=\"' + presshubEsc(typeKey)" ) );
stf_check( 'JS has the group function', false !== strpos( $js, 'function presshubSourceTypeGroup(type)' ) );
stf_check( 'JS filters on change', false !== strpos( $js, "on('change', '#presshub-sources-type-filter', applySourcesTypeFilter)" ) );
stf_check( 'JS re-applies the filter after a re-render', 1 <= substr_count( $js, "applySourcesTypeFilter();\n    }" ) );

if ( $failures ) {
    fwrite( STDERR, "SourceTypeFilterTest: {$failures} of {$checks} checks failed\n" );
    exit( 1 );
}
echo "OK - SourceTypeFilterTest: {$checks} checks passed\n";
