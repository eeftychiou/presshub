<?php
/**
 * Document Portal ingestion (e.g. Parliament agendas & committee programs).
 *
 * Web portals protected by Cloudflare cannot be fetched directly by PHP, so
 * presshub-social-worker fetches the configured `document_portal` sources in
 * Chrome, downloads unseen PDF/DOCX files, and posts them one per request to
 * WordPress REST. WordPress extracts text (via Gemini for PDF or ZipArchive for
 * DOCX), deduplicates, and feeds both Harvest snapshots (use-once) and the
 * Daily Dossier (which in turn retains stories in Hindsight).
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Document_Portal {

    const OPTION_DOCS           = 'presshub_ai_document_portal_docs';
    const OPTION_BODY_PREFIX    = 'presshub_ai_document_portal_body_';
    const OPTION_SEEN           = 'presshub_ai_document_portal_seen';
    const OPTION_SEEN_FAILURES  = 'presshub_ai_document_portal_seen_failures';
    const OPTION_SEEDED_PORTALS = 'presshub_ai_document_portal_seeded_portals';
    const OPTION_LAST_SCAN      = 'presshub_ai_document_portal_last_scan';
    const OPTION_SCAN_STARTED   = 'presshub_ai_document_portal_scan_started';
    const ACTION_READ_PDF       = 'document_portal_read';

    const SCAN_LOCK_SEC        = 1800; // 30 minutes.
    const MAX_STORE_ITEMS      = 60;
    const MAX_SEEN_URLS        = 2000;
    const MAX_PDF_ATTEMPTS     = 3;
    const MAX_DOCS_PER_HARVEST = 10;
    const MAX_AGE_HOURS        = 168; // 7 days (covers weekly committee programs).
    const MAX_CHARS_PER_DOC    = 12000;
    const MAX_BYTES            = 15728640; // 15 MB.

    /**
     * Enabled `document_portal` sources from News Sources settings.
     *
     * @return array<int, array<string, string>>
     */
    public static function get_targets(): array {
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            return [];
        }
        $out = [];
        foreach ( PressHub_AI_Settings_Storage::get_briefing_sources() as $src ) {
            if ( ! is_array( $src ) || empty( $src['enabled'] ) ) {
                continue;
            }
            if ( 'document_portal' !== (string) ( $src['type'] ?? '' ) ) {
                continue;
            }
            $url = trim( (string) ( $src['url'] ?? '' ) );
            if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
                continue;
            }
            $out[] = [
                'source_id'   => (string) ( $src['id'] ?? '' ),
                'source_name' => (string) ( $src['name'] ?? $url ),
                'portal_url'  => $url,
            ];
        }
        return $out;
    }

    public static function is_scan_due( int $now, int $last_scan ): bool {
        if ( $last_scan <= 0 ) {
            return true;
        }
        $interval_min = class_exists( 'PressHub_AI_Settings_Storage' )
            ? PressHub_AI_Settings_Storage::get_social_monitor_interval_min()
            : 60;
        if ( $interval_min <= 0 ) {
            return false;
        }
        return ( $now - $last_scan ) >= ( $interval_min * 60 );
    }

    public static function get_scan_plan( bool $force = false, ?int $now = null ): array {
        $now       = $now ?? time();
        $targets   = self::get_targets();
        $last_scan = (int) get_option( self::OPTION_LAST_SCAN, 0 );
        $started   = (int) get_option( self::OPTION_SCAN_STARTED, 0 );
        $running   = $started > $last_scan && ( $now - $started ) < self::SCAN_LOCK_SEC;
        $due       = ! empty( $targets ) && ( $force || ( ! $running && self::is_scan_due( $now, $last_scan ) ) );

        $interval_min = class_exists( 'PressHub_AI_Settings_Storage' )
            ? PressHub_AI_Settings_Storage::get_social_monitor_interval_min()
            : 60;

        if ( ! $due ) {
            return [
                'due'          => false,
                'targets'      => [],
                'known_urls'   => [],
                'max_bytes'    => self::MAX_BYTES,
                'interval_min' => $interval_min,
                'last_scan'    => $last_scan,
                'server_ts'    => $now,
            ];
        }

        $seeded = self::load_seeded_portals();
        foreach ( $targets as $idx => $t ) {
            $targets[ $idx ]['seed'] = ! isset( $seeded[ $t['portal_url'] ] );
        }

        update_option( self::OPTION_SCAN_STARTED, $now, false );

        return [
            'due'          => true,
            'targets'      => $targets,
            'known_urls'   => array_keys( self::load_seen() ),
            'max_bytes'    => self::MAX_BYTES,
            'interval_min' => $interval_min,
            'last_scan'    => $last_scan,
            'server_ts'    => $now,
        ];
    }

    public static function load(): array {
        $raw = get_option( self::OPTION_DOCS, [] );
        return is_array( $raw ) ? $raw : [];
    }

    private static function save( array $docs ): void {
        uasort( $docs, static function ( $a, $b ) {
            return (int) ( $b['ingested_ts'] ?? 0 ) <=> (int) ( $a['ingested_ts'] ?? 0 );
        } );
        if ( count( $docs ) > self::MAX_STORE_ITEMS ) {
            $evicted = array_slice( $docs, self::MAX_STORE_ITEMS, null, true );
            foreach ( array_keys( $evicted ) as $old_id ) {
                delete_option( self::OPTION_BODY_PREFIX . $old_id );
            }
            $docs = array_slice( $docs, 0, self::MAX_STORE_ITEMS, true );
        }
        update_option( self::OPTION_DOCS, $docs, false );
    }

    public static function load_seen(): array {
        $raw = get_option( self::OPTION_SEEN, [] );
        return is_array( $raw ) ? $raw : [];
    }

    private static function save_seen( array $seen ): void {
        arsort( $seen );
        if ( count( $seen ) > self::MAX_SEEN_URLS ) {
            $seen = array_slice( $seen, 0, self::MAX_SEEN_URLS, true );
        }
        update_option( self::OPTION_SEEN, $seen, false );
    }

    public static function load_seen_failures(): array {
        $raw = get_option( self::OPTION_SEEN_FAILURES, [] );
        return is_array( $raw ) ? $raw : [];
    }

    private static function save_seen_failures( array $failures ): void {
        if ( count( $failures ) > self::MAX_SEEN_URLS ) {
            $failures = array_slice( $failures, -self::MAX_SEEN_URLS, null, true );
        }
        update_option( self::OPTION_SEEN_FAILURES, $failures, false );
    }

    public static function mark_urls_seen( array $urls, ?int $now = null ): int {
        $now        = $now ?? time();
        $seen       = self::load_seen();
        $marked     = 0;
        foreach ( $urls as $raw_url ) {
            $u = trim( (string) $raw_url );
            if ( '' === $u || ! preg_match( '#^https?://#i', $u ) ) {
                continue;
            }
            if ( ! isset( $seen[ $u ] ) ) {
                $marked++;
            }
            $seen[ $u ] = $now;
        }
        if ( ! empty( $urls ) ) {
            self::save_seen( $seen );
        }
        return $marked;
    }

    public static function load_seeded_portals(): array {
        $raw = get_option( self::OPTION_SEEDED_PORTALS, [] );
        return is_array( $raw ) ? $raw : [];
    }

    public static function seed_portal( string $portal_url, array $urls, ?int $now = null ): array {
        $now        = $now ?? time();
        $portal_url = trim( $portal_url );
        $seen       = self::load_seen();
        $valid_cnt  = 0;
        $seeded_cnt = 0;

        foreach ( $urls as $raw_url ) {
            $u = trim( (string) $raw_url );
            if ( '' === $u || ! preg_match( '#^https?://#i', $u ) ) {
                continue;
            }
            $valid_cnt++;
            if ( ! isset( $seen[ $u ] ) ) {
                $seeded_cnt++;
            }
            $seen[ $u ] = $now;
        }
        if ( $valid_cnt > 0 ) {
            self::save_seen( $seen );
        }

        // Only mark the portal as seeded if at least one valid link was recorded,
        // so an empty/maintenance page does not cause the next scan to flood the harvest.
        if ( '' !== $portal_url && $valid_cnt > 0 ) {
            $portals                = self::load_seeded_portals();
            $portals[ $portal_url ] = $now;
            update_option( self::OPTION_SEEDED_PORTALS, $portals, false );
        }

        return [
            'seeded'     => $seeded_cnt,
            'portal_url' => $portal_url,
            'marked'     => $valid_cnt > 0,
        ];
    }

    public static function doc_id( string $url ): string {
        return substr( md5( $url ), 0, 16 );
    }

    private static function log_info( string $message, array $context = [] ): void {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( $message, $context );
        }
    }

    private static function clean_text( $value, int $max ): string {
        $text = trim( (string) $value );
        if ( '' === $text ) {
            return '';
        }
        if ( function_exists( 'mb_substr' ) ) {
            return mb_substr( $text, 0, $max );
        }
        return substr( $text, 0, $max );
    }

    /**
     * Ingest downloaded PDF/DOCX items from the worker.
     *
     * @param array<int, array<string, mixed>> $items
     * @param callable|null                    $pdf_reader Optional test seam (bytes, mime, sys, user, action) => string|WP_Error.
     * @param int|null                         $now
     * @return array<string, mixed>
     */
    public static function ingest_items( array $items, ?callable $pdf_reader = null, ?int $now = null ): array {
        $now            = $now ?? time();
        $store          = self::load();
        $seen           = self::load_seen();
        $failures       = self::load_seen_failures();
        $seen_dirty     = false;
        $failures_dirty = false;

        $known_hashes = [];
        foreach ( $store as $existing ) {
            if ( ! empty( $existing['sha256'] ) ) {
                $known_hashes[ (string) $existing['sha256'] ] = true;
            }
        }

        $added   = 0;
        $skipped = 0;
        $errors  = [];

        foreach ( $items as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            $url = trim( (string) ( $item['url'] ?? '' ) );
            if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
                $skipped++;
                continue;
            }
            $id = self::doc_id( $url );
            if ( isset( $seen[ $url ] ) || isset( $store[ $id ] ) ) {
                $seen[ $url ] = $now;
                $seen_dirty   = true;
                $skipped++;
                continue;
            }

            $b64 = (string) ( $item['content_b64'] ?? '' );
            if ( '' === $b64 ) {
                $seen[ $url ] = $now;
                $seen_dirty   = true;
                $errors[]     = "Empty payload for {$url}";
                continue;
            }
            $bytes = base64_decode( $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes or encodes an API / transport payload, not obfuscating code.
            if ( false === $bytes || '' === $bytes ) {
                $seen[ $url ] = $now;
                $seen_dirty   = true;
                $errors[]     = "Invalid base64 payload for {$url}";
                continue;
            }
            if ( strlen( $bytes ) > self::MAX_BYTES ) {
                $seen[ $url ] = $now;
                $seen_dirty   = true;
                $errors[]     = "Document exceeds max size ({$url})";
                continue;
            }

            $sha256 = hash( 'sha256', $bytes );
            if ( isset( $known_hashes[ $sha256 ] ) ) {
                $seen[ $url ] = $now;
                $seen_dirty   = true;
                $skipped++;
                continue;
            }

            $mime     = strtolower( trim( (string) ( $item['mime'] ?? '' ) ) );
            $filename = strtolower( trim( (string) ( $item['filename'] ?? $url ) ) );
            $is_docx  = false !== strpos( $mime, 'wordprocessingml' ) || 1 === preg_match( '/\.docx(\?|$)/i', $filename );
            $is_pdf   = 'application/pdf' === $mime || 1 === preg_match( '/\.pdf(\?|$)/i', $filename ) || 0 === strncmp( $bytes, '%PDF', 4 );

            if ( $is_docx ) {
                $text = PressHub_AI_Press_Release_Inbox::docx_to_text( $bytes );
                $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
            } elseif ( $is_pdf ) {
                $mime   = 'application/pdf';
                $reader = $pdf_reader ?? [ 'PressHub_AI_Press_Release_Inbox', 'gemini_read_file' ];
                $sys    = 'Είσαι συντάκτης ειδήσεων. Εξήγαγε όλο το ουσιαστικό κείμενο, ημερομηνίες, επιτροπές, νομοσχέδια και θέματα ημερήσιας διάταξης από το επίσημο έγγραφο, με καθαρή δομή και χωρίς σχόλια.';
                $user   = 'Εξήγαγε το πλήρες κείμενο και τα θέματα αυτού του επίσημου εγγράφου στα ελληνικά.';
                $res    = call_user_func( $reader, $bytes, $mime, $sys, $user, self::ACTION_READ_PDF );
                if ( is_wp_error( $res ) ) {
                    $attempts          = (int) ( $failures[ $url ] ?? 0 ) + 1;
                    $failures[ $url ]  = $attempts;
                    $failures_dirty    = true;
                    if ( $attempts >= self::MAX_PDF_ATTEMPTS ) {
                        $seen[ $url ] = $now;
                        $seen_dirty   = true;
                        unset( $failures[ $url ] );
                    }
                    $errors[] = $res->get_error_message();
                    continue;
                }
                $text = (string) $res;
            } else {
                $seen[ $url ] = $now;
                $seen_dirty   = true;
                $errors[]     = "Unsupported document type for {$url}";
                continue;
            }

            $extracted_len = function_exists( 'mb_strlen' ) ? mb_strlen( (string) $text ) : strlen( (string) $text );
            $text          = self::clean_text( $text, self::MAX_CHARS_PER_DOC );
            if ( $extracted_len > self::MAX_CHARS_PER_DOC ) {
                self::log_info( 'Document portal: the document text limit cut the extracted text.', [
                    'reason' => 'clipped',
                    'limit'  => self::MAX_CHARS_PER_DOC,
                    'needed' => $extracted_len,
                    'kept'   => function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text ),
                    'url'    => $url,
                ] );
            }
            if ( '' === $text ) {
                $seen[ $url ] = $now;
                $seen_dirty   = true;
                if ( isset( $failures[ $url ] ) ) {
                    unset( $failures[ $url ] );
                    $failures_dirty = true;
                }
                $errors[] = "No extractable text for {$url}";
                continue;
            }

            $seen[ $url ] = $now;
            $seen_dirty   = true;
            if ( isset( $failures[ $url ] ) ) {
                unset( $failures[ $url ] );
                $failures_dirty = true;
            }

            $title = self::clean_text( $item['title'] ?? '', 250 );
            if ( '' === $title ) {
                $path  = (string) ( function_exists( 'wp_parse_url' ) ? wp_parse_url( $url, PHP_URL_PATH ) : parse_url( $url, PHP_URL_PATH ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback for when WordPress is not loaded (unit tests).
                $title = '' !== $path ? ( function_exists( 'wp_basename' ) ? wp_basename( $path ) : basename( $path ) ) : $url;
            }

            update_option( self::OPTION_BODY_PREFIX . $id, $text, false );

            $store[ $id ] = [
                'id'          => $id,
                'url'         => $url,
                'sha256'      => $sha256,
                'title'       => $title,
                'source_name' => self::clean_text( $item['source_name'] ?? 'Document Portal', 120 ),
                'portal_url'  => self::clean_text( $item['portal_url'] ?? '', 500 ),
                'mime'        => $mime,
                'ingested_ts' => $now,
                'used_in'     => '',
            ];
            $known_hashes[ $sha256 ] = true;
            $added++;
        }

        if ( $seen_dirty ) {
            self::save_seen( $seen );
        }
        if ( $failures_dirty ) {
            self::save_seen_failures( $failures );
        }

        if ( $added > 0 ) {
            self::save( $store );
            if ( function_exists( 'do_action' ) ) {
                do_action( 'presshub_ai_document_portal_ready' );
            }
        }

        return [
            'added'   => $added,
            'skipped' => $skipped,
            'errors'  => $errors,
        ];
    }

    private static function get_doc_text( array $doc ): string {
        if ( isset( $doc['text'] ) && '' !== (string) $doc['text'] ) {
            return (string) $doc['text'];
        }
        $id = (string) ( $doc['id'] ?? '' );
        if ( '' === $id ) {
            return '';
        }
        return (string) get_option( self::OPTION_BODY_PREFIX . $id, '' );
    }

    public static function to_article( array $doc, ?int $now = null ): array {
        $now         = $now ?? time();
        $source_name = trim( (string) ( $doc['source_name'] ?? 'Document Portal' ) );
        $title       = trim( (string) ( $doc['title'] ?? 'Document' ) );
        $full_title  = '' !== $source_name ? sprintf( '%s: %s', $source_name, $title ) : $title;
        $date_str    = function_exists( 'wp_date' )
            ? wp_date( 'j/n/Y H:i', (int) ( $doc['ingested_ts'] ?? $now ) )
            : gmdate( 'j/n/Y H:i', (int) ( $doc['ingested_ts'] ?? $now ) );
        $body        = self::get_doc_text( $doc );
        $content     = sprintf( "Επίσημο έγγραφο (%s, %s).\n\n%s", $source_name, $date_str, $body );

        return [
            'id'                 => 'doc_' . (string) $doc['id'],
            'url'                => (string) ( $doc['url'] ?? '' ),
            'title'              => $full_title,
            'content'            => $content,
            'source'             => $source_name,
            'source_type'        => 'document_portal',
            'tier'               => 'document_portal',
            'published_at'       => gmdate( 'c', (int) ( $doc['ingested_ts'] ?? $now ) ),
            'char_count'         => function_exists( 'mb_strlen' ) ? mb_strlen( $content ) : strlen( $content ),
            'is_manual'          => false,
            'is_social_post'     => false,
            'is_document_portal' => true,
            'harvested_at'       => gmdate( 'c', $now ),
        ];
    }

    private static function ready_docs( array $store, int $now, bool $include_used ): array {
        $max_age_sec = self::MAX_AGE_HOURS * 3600;
        $out         = [];
        foreach ( $store as $id => $doc ) {
            if ( ! is_array( $doc ) ) {
                continue;
            }
            $ts = (int) ( $doc['ingested_ts'] ?? 0 );
            if ( $ts > 0 && ( $now - $ts ) > $max_age_sec ) {
                continue;
            }
            if ( ! $include_used && '' !== (string) ( $doc['used_in'] ?? '' ) ) {
                continue;
            }
            if ( '' === self::get_doc_text( $doc ) ) {
                continue;
            }
            $out[ $id ] = $doc;
        }
        uasort( $out, static function ( $a, $b ) {
            return (int) ( $b['ingested_ts'] ?? 0 ) <=> (int) ( $a['ingested_ts'] ?? 0 );
        } );
        return $out;
    }

    /**
     * Return unseen documents for a harvest edition (use-once, capped per harvest).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function take_for_harvest( string $date, string $edition, ?int $now = null ): array {
        $now         = $now ?? time();
        $store       = self::load();
        $edition_tag = $date . ':' . $edition;
        $all_ready   = self::ready_docs( $store, $now, false );
        $ready       = array_slice( $all_ready, 0, self::MAX_DOCS_PER_HARVEST, true );
        if ( count( $all_ready ) > count( $ready ) ) {
            self::log_info( 'Document portal: the per-harvest document limit left documents for the next harvest.', [
                'reason'   => 'max_items',
                'picked'   => count( $ready ),
                'left_out' => count( $all_ready ) - count( $ready ),
                'limit'    => self::MAX_DOCS_PER_HARVEST,
                'needed'   => count( $all_ready ),
            ] );
        }
        if ( empty( $ready ) ) {
            return [];
        }

        $articles = [];
        foreach ( $ready as $id => $doc ) {
            $articles[]                 = self::to_article( $doc, $now );
            $store[ $id ]['used_in']    = $edition_tag;
        }
        self::save( $store );
        return $articles;
    }

    /**
     * Non-destructive view of recent documents for the Daily Dossier.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function peek_for_dossier( ?int $now = null ): array {
        $now   = $now ?? time();
        $store = self::load();
        $ready = self::ready_docs( $store, $now, true );
        $out   = [];
        foreach ( $ready as $doc ) {
            $out[] = self::to_article( $doc, $now );
        }
        return $out;
    }

    public static function mark_scan_done( ?int $now = null ): void {
        update_option( self::OPTION_LAST_SCAN, $now ?? time(), false );
    }

    /* ------------------------------------------------------------------
     * REST (worker, Pull Mode)
     * ---------------------------------------------------------------- */

    public static function register_routes(): void {
        $ns   = PressHub_Social_REST_Controller::REST_NAMESPACE;
        $auth = [ 'PressHub_Social_REST_Controller', 'verify_worker_secret' ];
        register_rest_route( $ns, '/documents/targets', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'rest_targets' ],
            'permission_callback' => $auth,
        ] );
        register_rest_route( $ns, '/documents/ingest', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'rest_ingest' ],
            'permission_callback' => $auth,
        ] );
    }

    private static function param( $request, string $key ) {
        if ( is_array( $request ) ) {
            return $request[ $key ] ?? null;
        }
        $val = method_exists( $request, 'get_param' ) ? $request->get_param( $key ) : null;
        if ( null === $val && method_exists( $request, 'get_json_params' ) ) {
            $json = $request->get_json_params();
            $val  = is_array( $json ) ? ( $json[ $key ] ?? null ) : null;
        }
        return $val;
    }

    public static function rest_targets( $request ) {
        $force = in_array( self::param( $request, 'force' ), [ 1, '1', true, 'true' ], true );
        return self::response( self::get_scan_plan( $force ) );
    }

    public static function rest_ingest( $request ) {
        $seed_only = in_array( self::param( $request, 'seed_only' ), [ 1, '1', true, 'true' ], true );
        $mark_done = self::param( $request, 'mark_scan_done' );
        $should_mark_done = null === $mark_done || in_array( $mark_done, [ 1, '1', true, 'true' ], true );

        if ( $seed_only ) {
            $portal_url = (string) ( self::param( $request, 'portal_url' ) ?? '' );
            $urls       = self::param( $request, 'urls' );
            $res        = self::seed_portal( $portal_url, is_array( $urls ) ? $urls : [] );
            if ( $should_mark_done ) {
                self::mark_scan_done();
            }
            return self::response( $res );
        }

        $skip_urls = self::param( $request, 'skip_urls' );
        $skipped_marked = is_array( $skip_urls ) && ! empty( $skip_urls )
            ? self::mark_urls_seen( $skip_urls )
            : 0;

        $items = self::param( $request, 'items' );
        if ( ! is_array( $items ) ) {
            $single = self::param( $request, 'item' );
            $items  = is_array( $single ) ? [ $single ] : [];
        }

        $res = ! empty( $items )
            ? self::ingest_items( $items )
            : [ 'added' => 0, 'skipped' => $skipped_marked, 'errors' => [] ];

        if ( $should_mark_done ) {
            self::mark_scan_done();
        }
        return self::response( $res );
    }

    private static function response( array $data ) {
        if ( function_exists( 'rest_ensure_response' ) ) {
            return rest_ensure_response( $data );
        }
        return $data;
    }
}
