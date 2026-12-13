<?php
/**
 * Document Portal ingestion (e.g. Parliament agendas & committee programs).
 *
 * Web portals protected by Cloudflare cannot be fetched directly by PHP, so
 * presshub-social-worker fetches the configured `document_portal` sources in
 * Chrome, downloads unseen PDF/DOCX files, and posts them to WordPress REST.
 * WordPress extracts text (via Gemini for PDF or ZipArchive for DOCX),
 * deduplicates, and feeds both Harvest snapshots and the Daily Dossier
 * (which in turn retains stories in Hindsight).
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Document_Portal {

    const OPTION_DOCS         = 'presshub_ai_document_portal_docs';
    const OPTION_LAST_SCAN    = 'presshub_ai_document_portal_last_scan';
    const OPTION_SCAN_STARTED = 'presshub_ai_document_portal_scan_started';
    const ACTION_READ_PDF     = 'document_portal_read';

    const MAX_STORE_ITEMS   = 120;
    const MAX_AGE_HOURS     = 168; // 7 days (covers weekly committee programs).
    const MAX_CHARS_PER_DOC = 40000;
    const MAX_BYTES         = 15728640; // 15 MB.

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
        $due       = ! empty( $targets ) && ( $force || self::is_scan_due( $now, $last_scan ) );

        $store      = self::load();
        $known_urls = [];
        foreach ( $store as $doc ) {
            if ( ! empty( $doc['url'] ) ) {
                $known_urls[] = (string) $doc['url'];
            }
        }

        return [
            'due'          => $due,
            'targets'      => $targets,
            'known_urls'   => array_values( array_unique( $known_urls ) ),
            'max_bytes'    => self::MAX_BYTES,
            'interval_min' => class_exists( 'PressHub_AI_Settings_Storage' )
                ? PressHub_AI_Settings_Storage::get_social_monitor_interval_min()
                : 60,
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
            $docs = array_slice( $docs, 0, self::MAX_STORE_ITEMS, true );
        }
        update_option( self::OPTION_DOCS, $docs, false );
    }

    public static function doc_id( string $url ): string {
        return substr( md5( $url ), 0, 16 );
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
        $now   = $now ?? time();
        $store = self::load();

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
            if ( isset( $store[ $id ] ) ) {
                $skipped++;
                continue;
            }

            $b64 = (string) ( $item['content_b64'] ?? '' );
            if ( '' === $b64 ) {
                $errors[] = "Empty payload for {$url}";
                continue;
            }
            $bytes = base64_decode( $b64, true );
            if ( false === $bytes || '' === $bytes ) {
                $errors[] = "Invalid base64 payload for {$url}";
                continue;
            }
            if ( strlen( $bytes ) > self::MAX_BYTES ) {
                $errors[] = "Document exceeds max size ({$url})";
                continue;
            }

            $sha256 = hash( 'sha256', $bytes );
            if ( isset( $known_hashes[ $sha256 ] ) ) {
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
                    $errors[] = $res->get_error_message();
                    continue;
                }
                $text = (string) $res;
            } else {
                $errors[] = "Unsupported document type for {$url}";
                continue;
            }

            $text = self::clean_text( $text, self::MAX_CHARS_PER_DOC );
            if ( '' === $text ) {
                $errors[] = "No extractable text for {$url}";
                continue;
            }

            $title = self::clean_text( $item['title'] ?? '', 250 );
            if ( '' === $title ) {
                $path  = (string) wp_parse_url( $url, PHP_URL_PATH );
                $title = '' !== $path ? wp_basename( $path ) : $url;
            }

            $store[ $id ] = [
                'id'            => $id,
                'url'           => $url,
                'sha256'        => $sha256,
                'title'         => $title,
                'source_name'   => self::clean_text( $item['source_name'] ?? 'Document Portal', 120 ),
                'portal_url'    => self::clean_text( $item['portal_url'] ?? '', 500 ),
                'mime'          => $mime,
                'text'          => $text,
                'ingested_ts'   => $now,
                'used_editions' => [],
            ];
            $known_hashes[ $sha256 ] = true;
            $added++;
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

    public static function to_article( array $doc ): array {
        $source_name = trim( (string) ( $doc['source_name'] ?? 'Document Portal' ) );
        $title       = trim( (string) ( $doc['title'] ?? 'Document' ) );
        $full_title  = '' !== $source_name ? sprintf( '%s: %s', $source_name, $title ) : $title;
        $date_str    = function_exists( 'wp_date' )
            ? wp_date( 'j/n/Y H:i', (int) ( $doc['ingested_ts'] ?? time() ) )
            : gmdate( 'j/n/Y H:i', (int) ( $doc['ingested_ts'] ?? time() ) );
        $content     = sprintf( "Επίσημο έγγραφο (%s, %s).\n\n%s", $source_name, $date_str, (string) ( $doc['text'] ?? '' ) );

        return [
            'id'                 => 'doc_' . (string) $doc['id'],
            'url'                => (string) ( $doc['url'] ?? '' ),
            'title'              => $full_title,
            'content'            => $content,
            'source'             => $source_name,
            'source_type'        => 'document_portal',
            'tier'               => 'document_portal',
            'published_at'       => gmdate( 'c', (int) ( $doc['ingested_ts'] ?? time() ) ),
            'char_count'         => function_exists( 'mb_strlen' ) ? mb_strlen( $content ) : strlen( $content ),
            'is_manual'          => false,
            'is_social_post'     => false,
            'is_document_portal' => true,
            'harvested_at'       => gmdate( 'c' ),
        ];
    }

    private static function ready_docs( array $store, int $now, bool $include_used, string $edition_tag = '' ): array {
        $max_age_sec = self::MAX_AGE_HOURS * 3600;
        $out         = [];
        foreach ( $store as $id => $doc ) {
            if ( ! is_array( $doc ) || empty( $doc['text'] ) ) {
                continue;
            }
            $ts = (int) ( $doc['ingested_ts'] ?? 0 );
            if ( $ts > 0 && ( $now - $ts ) > $max_age_sec ) {
                continue;
            }
            $used = (array) ( $doc['used_editions'] ?? [] );
            if ( ! $include_used && '' !== $edition_tag && in_array( $edition_tag, $used, true ) ) {
                continue;
            }
            $out[ $id ] = $doc;
        }
        return $out;
    }

    /**
     * Return unseen documents for a harvest edition and mark them used for that edition.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function take_for_harvest( string $date, string $edition, ?int $now = null ): array {
        $now         = $now ?? time();
        $store       = self::load();
        $edition_tag = $date . ':' . $edition;
        $ready       = self::ready_docs( $store, $now, false, $edition_tag );
        if ( empty( $ready ) ) {
            return [];
        }

        $articles = [];
        foreach ( $ready as $id => $doc ) {
            $articles[] = self::to_article( $doc );
            $store[ $id ]['used_editions'][] = $edition_tag;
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
            $out[] = self::to_article( $doc );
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
        $items = self::param( $request, 'items' );
        $items = is_array( $items ) ? $items : [];
        $res   = self::ingest_items( $items );
        self::mark_scan_done();
        return self::response( $res );
    }

    private static function response( array $data ) {
        if ( function_exists( 'rest_ensure_response' ) ) {
            return rest_ensure_response( $data );
        }
        return $data;
    }
}
