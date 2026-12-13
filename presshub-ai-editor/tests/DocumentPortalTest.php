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

// 2. Scan plan due / interval / lock / force / seed flag.
$now  = 1700000000;
$plan = PressHub_AI_Document_Portal::get_scan_plan( false, $now );
dp_check( 'first scan is due', true === $plan['due'] );
dp_check( 'unseeded portal has seed=true', true === ( $plan['targets'][0]['seed'] ?? false ) );

// Active scan lock blocks a second non-forced scan before mark_scan_done().
$plan_locked = PressHub_AI_Document_Portal::get_scan_plan( false, $now + 60 );
dp_check( 'scan lock blocks concurrent scan', false === $plan_locked['due'] );

PressHub_AI_Document_Portal::mark_scan_done( $now + 60 );
$plan2 = PressHub_AI_Document_Portal::get_scan_plan( false, $now + 600 );
dp_check( 'not due before interval elapses', false === $plan2['due'] );

$plan3 = PressHub_AI_Document_Portal::get_scan_plan( true, $now + 600 );
dp_check( 'force=true overrides interval and lock', true === $plan3['due'] );

// 3. First-run seeding populates seen map and clears seed=true without downloading.
$seed_res = PressHub_AI_Document_Portal::seed_portal(
    'https://www.parliament.cy/el/plenary',
    [ 'https://www.parliament.cy/archive-2025.pdf' ],
    $now
);
dp_check( 'seed_portal records 1 url', 1 === (int) $seed_res['seeded'] );
$plan_after_seed = PressHub_AI_Document_Portal::get_scan_plan( true, $now );
dp_check( 'seeded portal now has seed=false', false === ( $plan_after_seed['targets'][0]['seed'] ?? true ) );
dp_check( 'seeded url appears in known_urls', in_array( 'https://www.parliament.cy/archive-2025.pdf', $plan_after_seed['known_urls'], true ) );

// 4. Ingest PDF, dedup by URL/SHA-256, and separate body storage.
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
            // Same bytes at a different URL -> skipped by sha256.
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

// Body is stored outside OPTION_DOCS.
$stored_meta = PressHub_AI_Document_Portal::load();
$doc_id      = PressHub_AI_Document_Portal::doc_id( 'https://www.parliament.cy/images/media/redirectfile/agenda1.pdf' );
dp_check( 'OPTION_DOCS metadata omits heavy text', ! isset( $stored_meta[ $doc_id ]['text'] ) );
dp_check( 'body option stores extracted text', false !== strpos( (string) get_option( PressHub_AI_Document_Portal::OPTION_BODY_PREFIX . $doc_id, '' ), 'προϋπολογισμού 2027' ) );

// Reader error does not store doc, but DOES record URL in seen map so it is not retried forever.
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
$plan_after_err = PressHub_AI_Document_Portal::get_scan_plan( true, $now );
dp_check( 'failed PDF url recorded in known_urls', in_array( 'https://www.parliament.cy/images/media/redirectfile/broken.pdf', $plan_after_err['known_urls'], true ) );

// Re-ingesting a URL that was dropped from OPTION_DOCS is still skipped via OPTION_SEEN.
$seen_only_url = 'https://www.parliament.cy/images/media/redirectfile/broken.pdf';
$retry_res     = PressHub_AI_Document_Portal::ingest_items(
    [
        [
            'url'         => $seen_only_url,
            'mime'        => 'application/pdf',
            'content_b64' => base64_encode( "%PDF-1.4\nbroken" ),
        ],
    ],
    static function () {
        return 'Should not be called';
    },
    $now
);
dp_check( 'failed/evicted URL skipped via seen map', 1 === (int) $retry_res['skipped'] && 0 === (int) $retry_res['added'] );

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

// 5. peek_for_dossier & use-once take_for_harvest across editions.
$peek = PressHub_AI_Document_Portal::peek_for_dossier( $now );
dp_check( 'peek_for_dossier returns ingested articles', count( $peek ) >= 1 );
dp_check( 'article id starts with doc_', 0 === strpos( (string) ( $peek[0]['id'] ?? '' ), 'doc_' ) );
dp_check( 'article harvested_at uses deterministic $now', gmdate( 'c', $now ) === ( $peek[0]['harvested_at'] ?? '' ) );

$harvest_morning = PressHub_AI_Document_Portal::take_for_harvest( '2026-12-14', 'morning', $now );
dp_check( 'take_for_harvest returns items in morning', count( $harvest_morning ) >= 1 );
$harvest_noon = PressHub_AI_Document_Portal::take_for_harvest( '2026-12-14', 'noon', $now );
dp_check( 'use-once: noon does not repeat morning docs', 0 === count( $harvest_noon ) );
$harvest_next_day = PressHub_AI_Document_Portal::take_for_harvest( '2026-12-15', 'morning', $now + 86400 );
dp_check( 'use-once: next day does not repeat docs', 0 === count( $harvest_next_day ) );
$peek_after = PressHub_AI_Document_Portal::peek_for_dossier( $now );
dp_check( 'peek_for_dossier still sees docs after harvest', count( $peek_after ) >= 1 );

// 6. Per-edition harvest cap (MAX_DOCS_PER_HARVEST = 10).
dp_reset();
$batch = [];
for ( $i = 1; $i <= 12; $i++ ) {
    $batch[] = [
        'url'         => "https://www.parliament.cy/doc-{$i}.pdf",
        'title'       => "Doc {$i}",
        'mime'        => 'application/pdf',
        'content_b64' => base64_encode( "%PDF-1.4\nDoc {$i}" ),
    ];
}
PressHub_AI_Document_Portal::ingest_items( $batch, static function ( $b ) {
    return "Body for " . md5( $b );
}, $now );
$capped = PressHub_AI_Document_Portal::take_for_harvest( '2026-12-16', 'morning', $now );
dp_check( 'take_for_harvest caps to MAX_DOCS_PER_HARVEST (10)', 10 === count( $capped ) );
$remainder = PressHub_AI_Document_Portal::take_for_harvest( '2026-12-16', 'noon', $now );
dp_check( 'remaining 2 docs go to next harvest', 2 === count( $remainder ) );

// 7. REST endpoints (single item + seed_only + mark_scan_done).
$rest_seed = PressHub_AI_Document_Portal::rest_ingest( [
    'seed_only'      => true,
    'portal_url'     => 'https://www.parliament.cy/el/plenary',
    'urls'           => [ 'https://www.parliament.cy/seeded-via-rest.pdf' ],
    'mark_scan_done' => false,
] );
dp_check( 'rest_ingest seed_only returns seeded=1', 1 === (int) ( $rest_seed['seeded'] ?? 0 ) );

if ( $failures > 0 ) {
    fwrite( STDERR, "FAILED ({$failures} of {$checks} checks)\n" );
    exit( 1 );
}
echo "OK - DocumentPortalTest: {$checks} checks passed\n";
