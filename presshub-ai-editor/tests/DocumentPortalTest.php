<?php
/**
 * DocumentPortalTest — Parliament / document portal ingestion & dossier integration.
 */

require_once __DIR__ . '/wp-action-wrapper.php';
require_once __DIR__ . '/wordpress-stubs.php';

defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );

require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$failures = 0;
$checks   = 0;
function dp_check( $label, $condition ) {
    global $failures, $checks;
    $checks++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}

function dp_reset( array $opts = [] ) {
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_social_monitor_interval_min' => 60,
        'presshub_ai_briefing_sources'            => [
            [
                'id'           => 'src_plenary',
                'name'         => 'Βουλή - Ολομέλεια',
                'url'          => 'https://www.parliament.cy/el/plenary',
                'type'         => 'document_portal',
                'enabled'      => true,
                'category'     => 'Politics',
                'notes'        => '',
                'max_articles' => 5,
            ],
            [
                'id'           => 'src_comm_off',
                'name'         => 'Disabled Portal',
                'url'          => 'https://www.parliament.cy/el/disabled',
                'type'         => 'document_portal',
                'enabled'      => false,
                'category'     => 'Politics',
                'notes'        => '',
                'max_articles' => 5,
            ],
            [
                'id'           => 'src_web',
                'name'         => 'Philenews',
                'url'          => 'https://philenews.com',
                'type'         => 'text_news',
                'enabled'      => true,
                'category'     => 'General',
                'notes'        => '',
                'max_articles' => 5,
            ],
        ],
    ], $opts );
}

// 1. Targets & source normalization.
dp_reset();
$targets = PressHub_AI_Document_Portal::get_targets();
dp_check( 'only enabled document_portal sources returned', 1 === count( $targets ) );
dp_check( 'target carries portal_url', 'https://www.parliament.cy/el/plenary' === ( $targets[0]['portal_url'] ?? '' ) );

// 2. Scan plan due / interval / force.
$now  = 1700000000;
$plan = PressHub_AI_Document_Portal::get_scan_plan( false, $now );
dp_check( 'first scan is due', true === $plan['due'] );

PressHub_AI_Document_Portal::mark_scan_done( $now - 600 );
$plan2 = PressHub_AI_Document_Portal::get_scan_plan( false, $now );
dp_check( 'not due before interval elapses', false === $plan2['due'] );

$plan3 = PressHub_AI_Document_Portal::get_scan_plan( true, $now );
dp_check( 'force=true overrides interval', true === $plan3['due'] );

// 3. Ingest PDF, dedup by URL and SHA-256, and handle reader WP_Error.
$ready_fired = 0;
add_action( 'presshub_ai_document_portal_ready', static function () use ( &$ready_fired ) {
    $ready_fired++;
} );

$pdf_bytes = "%PDF-1.4\n%Mock agenda";
$res       = PressHub_AI_Document_Portal::ingest_items(
    [
        [
            'url'         => 'https://www.parliament.cy/images/media/redirectfile/agenda1.pdf',
            'title'       => 'Ημερήσια Διάταξη Ολομέλειας 14/12/2026',
            'source_name' => 'Βουλή - Ολομέλεια',
            'portal_url'  => 'https://www.parliament.cy/el/plenary',
            'mime'        => 'application/pdf',
            'filename'    => 'agenda1.pdf',
            'content_b64' => base64_encode( $pdf_bytes ),
        ],
        [
            // Same bytes at a different URL -> should be skipped by sha256.
            'url'         => 'https://www.parliament.cy/images/media/redirectfile/agenda1-copy.pdf',
            'title'       => 'Copy',
            'mime'        => 'application/pdf',
            'content_b64' => base64_encode( $pdf_bytes ),
        ],
    ],
    static function ( $bytes, $mime, $sys, $user, $action ) {
        return "Συζήτηση προϋπολογισμού 2027 και φορολογικά νομοσχέδια.";
    },
    $now
);
dp_check( '1 PDF added', 1 === (int) $res['added'] );
dp_check( '1 duplicate skipped by sha256', 1 === (int) $res['skipped'] );
dp_check( 'no errors on valid PDF', empty( $res['errors'] ) );
dp_check( 'ready action fired once', 1 === $ready_fired );

// Known URLs now includes agenda1.pdf.
$plan4 = PressHub_AI_Document_Portal::get_scan_plan( true, $now );
dp_check( 'known_urls contains ingested PDF', in_array( 'https://www.parliament.cy/images/media/redirectfile/agenda1.pdf', $plan4['known_urls'], true ) );

// Reader error does not store item.
$err_res = PressHub_AI_Document_Portal::ingest_items(
    [
        [
            'url'         => 'https://www.parliament.cy/images/media/redirectfile/broken.pdf',
            'mime'        => 'application/pdf',
            'content_b64' => base64_encode( "%PDF-1.4\nbroken" ),
        ],
    ],
    static function () {
        return new WP_Error( 'gemini_fail', 'Gemini temporarily unavailable' );
    },
    $now
);
dp_check( 'failed PDF not added', 0 === (int) $err_res['added'] );
dp_check( 'failed PDF error recorded', 1 === count( $err_res['errors'] ) );

// DOCX ingestion if ZipArchive is available.
if ( class_exists( 'ZipArchive' ) ) {
    $tmp = tempnam( sys_get_temp_dir(), 'dp_docx_' );
    $zip = new ZipArchive();
    if ( true === $zip->open( $tmp, ZipArchive::OVERWRITE ) ) {
        $zip->addFromString(
            'word/document.xml',
            '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Επιτροπή Οικονομικών: Συνεδρίαση Τρίτη 10:00</w:t></w:r></w:p></w:body></w:document>'
        );
        $zip->close();
        $docx_bytes = (string) file_get_contents( $tmp );
        @unlink( $tmp );

        $docx_res = PressHub_AI_Document_Portal::ingest_items( [
            [
                'url'         => 'https://www.parliament.cy/files/comm.docx',
                'title'       => 'Επιτροπή Οικονομικών',
                'source_name' => 'Επιτροπές Βουλής',
                'mime'        => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'filename'    => 'comm.docx',
                'content_b64' => base64_encode( $docx_bytes ),
            ],
        ], null, $now );
        dp_check( 'DOCX ingested cleanly', 1 === (int) $docx_res['added'] );
    }
}

// 4. peek_for_dossier and take_for_harvest.
$peek = PressHub_AI_Document_Portal::peek_for_dossier( $now );
dp_check( 'peek_for_dossier returns ingested articles', count( $peek ) >= 1 );
dp_check( 'article id starts with doc_', 0 === strpos( (string) ( $peek[0]['id'] ?? '' ), 'doc_' ) );
dp_check( 'article source_type is document_portal', 'document_portal' === ( $peek[0]['source_type'] ?? '' ) );

$harvest1 = PressHub_AI_Document_Portal::take_for_harvest( '2026-12-14', 'morning', $now );
dp_check( 'take_for_harvest returns items first time', count( $harvest1 ) >= 1 );
$harvest2 = PressHub_AI_Document_Portal::take_for_harvest( '2026-12-14', 'morning', $now );
dp_check( 'take_for_harvest does not repeat same edition', 0 === count( $harvest2 ) );
$peek_after = PressHub_AI_Document_Portal::peek_for_dossier( $now );
dp_check( 'peek_for_dossier still sees docs after harvest', count( $peek_after ) >= 1 );

// 5. REST endpoints.
$rest_plan = PressHub_AI_Document_Portal::rest_targets( [ 'force' => '1' ] );
dp_check( 'rest_targets returns due=true on force=1', true === ( $rest_plan['due'] ?? false ) );

if ( $failures > 0 ) {
    fwrite( STDERR, "FAILED ({$failures} of {$checks} checks)\n" );
    exit( 1 );
}
echo "OK - DocumentPortalTest: {$checks} checks passed\n";
