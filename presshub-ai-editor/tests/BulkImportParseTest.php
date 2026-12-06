<?php
/**
 * BulkImportParseTest — 2.108.0: bulk import reads the lines editors paste.
 *
 *  1. Old formats still work: "Name | URL", "Name,URL", a bare URL.
 *  2. A leading list marker ("• ", "- ", "1. ") is dropped.
 *  3. "Name: URL" and "Name - URL" keep the name.
 *  4. A site address without https:// (alone or after a name) gets https://.
 *  5. Text that is not an address, or another scheme, stays invalid.
 *  6. bulk_import_sources() adds the pasted Turkish Cypriot outlets.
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

$failures = 0;
$checks   = 0;
function bip_check( $label, $condition ) {
    global $failures, $checks;
    $checks++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}
function bip_one( string $line ): array {
    $c = PressHub_AI_Settings_Storage::parse_bulk_source_lines( $line );
    return $c[0] ?? [];
}

$S = 'PressHub_AI_Settings_Storage';

// 1. Old formats.
bip_check( 'pipe format', [ 'name' => 'Η Καθημερινή', 'url' => 'https://www.kathimerini.gr' ] === bip_one( 'Η Καθημερινή | https://www.kathimerini.gr' ) );
bip_check( 'comma format', [ 'name' => 'CNN', 'url' => 'https://www.cnn.com' ] === bip_one( 'CNN,https://www.cnn.com' ) );
bip_check( 'bare URL', [ 'name' => '', 'url' => 'https://www.naftemporiki.gr' ] === bip_one( 'https://www.naftemporiki.gr' ) );

// 2. List markers.
bip_check( 'bullet dropped', [ 'name' => 'CNN', 'url' => 'https://www.cnn.com' ] === bip_one( '• CNN | https://www.cnn.com' ) );
bip_check( 'dash dropped', [ 'name' => '', 'url' => 'https://www.cnn.com' ] === bip_one( '- https://www.cnn.com' ) );
bip_check( 'number dropped', [ 'name' => '', 'url' => 'https://www.cnn.com' ] === bip_one( '3. https://www.cnn.com' ) );

bip_check( 'domain starting with digits kept', [ 'name' => '', 'url' => 'https://24.com.cy' ] === bip_one( '24.com.cy' ) );
bip_check( 'short digit domain kept', [ 'name' => '', 'url' => 'https://365.gr' ] === bip_one( '365.gr' ) );
bip_check( 'numbered domain', [ 'name' => '', 'url' => 'https://24.com.cy' ] === bip_one( '1. 24.com.cy' ) );

// 3. Name: URL.
bip_check( 'colon with URL', [ 'name' => 'CNN', 'url' => 'https://edition.cnn.com/world' ] === bip_one( 'CNN: https://edition.cnn.com/world' ) );
bip_check( 'dash with URL', [ 'name' => 'CNN', 'url' => 'https://www.cnn.com' ] === bip_one( 'CNN - https://www.cnn.com' ) );

// 4. No scheme.
bip_check( 'Name: domain', [ 'name' => 'Yenidüzen', 'url' => 'https://yeniduzen.com' ] === bip_one( '• Yenidüzen: yeniduzen.com' ) );
bip_check( 'Turkish name kept', [ 'name' => 'Star Kıbrıs', 'url' => 'https://starkibris.net' ] === bip_one( '• Star Kıbrıs: starkibris.net' ) );
bip_check( 'bare domain', [ 'name' => '', 'url' => 'https://starkibris.net' ] === bip_one( 'starkibris.net' ) );
bip_check( 'www domain with path', [ 'name' => 'Old', 'url' => 'https://www.old.com/news' ] === bip_one( 'Old - www.old.com/news' ) );

// 5. Invalid stays invalid.
bip_check( 'plain text not a URL', 0 !== strpos( (string) ( bip_one( 'just some text' )['url'] ?? '' ), 'https://' ) );
bip_check( 'ftp not rewritten', 'ftp://bad.example' === ( bip_one( 'ftp://bad.example' )['url'] ?? '' ) );

// 6. The real paste.
update_option( 'presshub_ai_briefing_sources', [ [ 'id' => 'src_a', 'name' => 'A', 'url' => 'https://www.a.com', 'type' => 'text_news', 'enabled' => true ] ] );
$paste = "• Yenidüzen: yeniduzen.com\n• Havadis Gazetesi: havadiskibris.com\n• Diyalog Gazetesi: diyaloggazetesi.com\n• Star Kıbrıs: starkibris.net\n• Kıbrıs Gazetesi: kibrisgazetesi.com\n• Yeni Bakış: yenibakisgazetesi.com\n• Bugün Kıbrıs: bugunkibris.com\n• Özgür Gazete: ozgurgazetekibris.com\n• Gazedda Kıbrıs: gazeddakibris.com";
$res   = $S::bulk_import_sources( $paste );
bip_check( 'all nine added', 9 === (int) ( $res['added'] ?? -1 ) );
bip_check( 'none invalid', 0 === (int) ( $res['invalid'] ?? -1 ) );
$saved = get_option( 'presshub_ai_briefing_sources' );
$names = array_column( is_array( $saved ) ? $saved : [], 'name' );
bip_check( 'saved with names', in_array( 'Özgür Gazete', $names, true ) && in_array( 'Bugün Kıbrıs', $names, true ) );
bip_check( 'existing source kept', in_array( 'A', $names, true ) );

if ( $failures ) {
    fwrite( STDERR, "BulkImportParseTest: {$failures} of {$checks} checks failed\n" );
    exit( 1 );
}
echo "OK - BulkImportParseTest: {$checks} checks passed\n";
