<?php
/**
 * PressHub_AI_Academic_Search — the academic_search tool for the Research
 * Orchestrator (#470 / #474, S2b).
 *
 * Queries OpenAlex and Crossref once per configured source per call, merges
 * and dedupes the results by DOI, cleans all untrusted metadata, validates
 * every address with the same safe-link check as web search (only public
 * https links become citable), keeps the academic source type on the
 * approved citable allowlist, applies the visible query/source/per-website
 * limits and records every drop and limit cut (PressHub_AI_Knowledge_Cuts).
 *
 * The connection lives in Settings → Connections → Academic search: an
 * OpenAlex API key (masked secret) and a contact email used in the polite
 * pool mailto parameter of both APIs. Loading Connections makes no remote
 * request; the Test button records its result in PressHub_Connection_Status.
 * A switched-off setting or missing connection fails loudly with no silent
 * fallback to web search.
 *
 * @package PressHub_AI_Editor
 * @since 2.141.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Academic_Search {

    /** Connection status check id (PressHub_Connection_Status). */
    const CHECK_ID = 'academic_search';

    /** Own log/audit action. */
    const ACTION = 'research_academic_search';

    /** Knowledge Cuts action of the orchestrator call that receives the result. */
    const CUTS_ACTION = 'research_orchestrator';

    const OPENALEX_ENDPOINT = 'https://api.openalex.org/works';
    const CROSSREF_ENDPOINT = 'https://api.crossref.org/works';

    /** Provider label stored on the normalised result. */
    const PROVIDER = 'openalex+crossref';

    /** Maximum OpenAlex API key length stored. */
    const MAX_KEY_CHARS = 512;

    /** Maximum characters shown from a provider error message. */
    const MAX_ERROR_CHARS = 240;

    /** Whether the academic search switch is on. */
    public static function is_enabled(): bool {
        return class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_research_academic_search_enabled();
    }

    /**
     * Validate the Academic search connection. Fails loudly; never falls back
     * to another connection or to web search.
     *
     * @return array{email:string,openalex_api_key:string,timeout:int}|WP_Error
     */
    public static function configuration() {
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            return new WP_Error( 'academic_search_config_unavailable', __( 'The settings store is unavailable; academic search cannot run.', 'presshub-ai-editor' ) );
        }
        $raw_email = trim( (string) get_option( 'presshub_ai_research_academic_contact_email', '' ) );
        $email     = PressHub_AI_Settings_Storage::get_research_academic_contact_email();
        if ( '' === $email ) {
            if ( '' !== $raw_email ) {
                return new WP_Error(
                    'academic_contact_email_invalid',
                    __( 'The Academic search contact email in Settings → Connections is not a valid email address.', 'presshub-ai-editor' )
                );
            }
            return new WP_Error(
                'academic_contact_email_missing',
                __( 'Academic search needs a contact email in Settings → Connections → Academic search.', 'presshub-ai-editor' )
            );
        }
        if ( ! is_email( $email ) ) {
            return new WP_Error(
                'academic_contact_email_invalid',
                __( 'The Academic search contact email in Settings → Connections is not a valid email address.', 'presshub-ai-editor' )
            );
        }
        $key = PressHub_AI_Settings_Storage::get_research_academic_openalex_api_key();
        if ( '' === $key ) {
            return new WP_Error(
                'academic_openalex_key_missing',
                __( 'Academic search needs an OpenAlex API key in Settings → Connections → Academic search.', 'presshub-ai-editor' )
            );
        }
        $timeout = class_exists( 'PressHub_AI_Research_Web_Fetch' ) ? (int) PressHub_AI_Research_Web_Fetch::TIMEOUT : 10;
        return [
            'email'             => $email,
            'openalex_api_key'  => $key,
            'timeout'           => max( 1, $timeout ),
        ];
    }

    /** Setup Check problem text when academic search is on but its connection is invalid. */
    public static function setup_problem(): string {
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) || ! PressHub_AI_Settings_Storage::get_research_articles_enabled() || ! PressHub_AI_Settings_Storage::get_research_academic_search_enabled() ) {
            return '';
        }
        $config = self::configuration();
        if ( is_wp_error( $config ) ) {
            return sprintf(
                /* translators: %s: reason academic search cannot run */
                __( 'Academic search is switched on for daily research articles, but its connection is not ready: %s', 'presshub-ai-editor' ),
                $config->get_error_message()
            );
        }
        return '';
    }

    /**
     * Semantic save check: a typed contact email must be a valid address.
     *
     * @param array $post_data Posted settings values.
     * @return array<string,string> option => error message.
     */
    public static function validate_settings( array $post_data ): array {
        $option = 'presshub_ai_research_academic_contact_email';
        $errors = [];
        if ( array_key_exists( $option, $post_data ) && is_scalar( $post_data[ $option ] ) && class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            $raw   = trim( (string) wp_unslash( (string) $post_data[ $option ] ) );
            $clean = PressHub_AI_Settings_Storage::sanitize_research_academic_contact_email( $raw );
            if ( '' !== $raw && ( '' === $clean || ! is_email( $clean ) ) ) {
                $errors[ $option ] = __( 'Enter a valid contact email for academic search; OpenAlex and Crossref use it in their polite pool.', 'presshub-ai-editor' );
            }
        }
        return $errors;
    }

    /**
     * Settings → Connections "Test connection": queries OpenAlex and Crossref
     * once each with the saved settings (one request per configured source, no
     * retries), records the result in PressHub_Connection_Status and returns
     * the new pill. Never logs or returns the key.
     *
     * @return array{success:bool,message:string,status:string}
     */
    public static function test_connection(): array {
        if ( ! class_exists( 'PressHub_Connection_Status' ) && file_exists( __DIR__ . '/class-connection-status.php' ) ) {
            require_once __DIR__ . '/class-connection-status.php';
        }
        $config = self::configuration();
        if ( is_wp_error( $config ) ) {
            $message = $config->get_error_message();
            $ok      = false;
            if ( class_exists( 'PressHub_Connection_Status' ) ) {
                PressHub_Connection_Status::record( self::CHECK_ID, false, $message );
            }
            return [
                'success' => $ok,
                'message' => $message,
                'status'  => class_exists( 'PressHub_Connection_Status' ) ? PressHub_Connection_Status::render_pill( self::CHECK_ID ) : '',
            ];
        }

        $errors = [];
        $probe  = 'scholarly research';
        $opens  = self::fetch_openalex( $probe, 1, $config, [ 'from_year' => 0, 'to_year' => 0 ] );
        if ( is_wp_error( $opens ) ) {
            $errors[] = $opens->get_error_message();
        }
        $cross = self::fetch_crossref( $probe, 1, $config, [ 'from_year' => 0, 'to_year' => 0 ] );
        if ( is_wp_error( $cross ) ) {
            $errors[] = $cross->get_error_message();
        }
        $ok      = empty( $errors );
        $message = $ok
            ? __( 'Connected to OpenAlex and Crossref.', 'presshub-ai-editor' )
            : implode( '; ', $errors );
        if ( class_exists( 'PressHub_Connection_Status' ) ) {
            PressHub_Connection_Status::record( self::CHECK_ID, $ok, $message );
        }
        if ( ! $ok ) {
            self::log( 'warning', 'Academic search connection test failed', [ 'action' => self::ACTION, 'message' => $message ] );
        }
        return [
            'success' => $ok,
            'message' => $message,
            'status'  => class_exists( 'PressHub_Connection_Status' ) ? PressHub_Connection_Status::render_pill( self::CHECK_ID ) : '',
        ];
    }

    /**
     * Run one academic search. Each call makes one request per configured
     * source (OpenAlex and Crossref); the supplied queries are combined into
     * the search text. Results are merged, verified, capped and every drop or
     * cut recorded.
     *
     * @param array $queries Structured query entries or strings.
     * @param array $options {language: string, filters: {from_year?: int, to_year?: int}}
     * @return array|WP_Error Normalised result or a loud error.
     */
    public static function search( array $queries, array $options = [] ) {
        if ( ! self::is_enabled() ) {
            return new WP_Error(
                'academic_search_disabled',
                __( 'Academic search is switched off in Daily Briefing → Research articles.', 'presshub-ai-editor' )
            );
        }
        $config = self::configuration();
        if ( is_wp_error( $config ) ) {
            self::log( 'error', 'Academic search cannot run: ' . $config->get_error_message(), [
                'action' => self::ACTION,
                'error'  => $config->get_error_code(),
            ] );
            return $config;
        }

        $entries = class_exists( 'PressHub_AI_Web_Search' ) ? PressHub_AI_Web_Search::normalize_queries( $queries ) : [];
        if ( empty( $entries ) ) {
            return new WP_Error( 'academic_no_queries', __( 'Academic search needs at least one query.', 'presshub-ai-editor' ) );
        }

        $default_language = '';
        if ( isset( $options['language'] ) && is_scalar( $options['language'] ) && '' !== trim( (string) $options['language'] ) ) {
            $default_language = sanitize_key( trim( (string) $options['language'] ) );
            $supported        = class_exists( 'PressHub_AI_Web_Search' ) ? PressHub_AI_Web_Search::supported_languages() : [ $default_language ];
            if ( ! in_array( $default_language, $supported, true ) ) {
                return new WP_Error(
                    'academic_invalid_language',
                    sprintf(
                        /* translators: %s: language code */
                        __( 'Academic search language "%s" is not a supported search language.', 'presshub-ai-editor' ),
                        $default_language
                    )
                );
            }
        }
        foreach ( $entries as $i => $entry ) {
            if ( '' === (string) ( $entry['language'] ?? '' ) && '' !== $default_language ) {
                $entries[ $i ]['language'] = $default_language;
            }
        }

        $filters = self::normalize_filters( (array) ( $options['filters'] ?? [] ) );
        if ( is_wp_error( $filters ) ) {
            return $filters;
        }

        $cuts = [];
        $cut  = static function ( string $item, string $reason, int $limit, int $needed, int $kept = -1 ) use ( &$cuts ): void {
            $row = [
                'item'   => $item,
                'reason' => $reason,
                'limit'  => $limit,
                'needed' => $needed,
            ];
            if ( $kept >= 0 ) {
                $row['kept'] = $kept;
            }
            $cuts[] = $row;
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::note_material( self::CUTS_ACTION, $item, $reason, $limit, $needed, $kept );
            }
        };

        $max_queries = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_max_queries_per_topic() : 3;
        $supplied    = count( $entries );
        $send        = array_slice( $entries, 0, max( 1, $max_queries ) );
        if ( count( $send ) < $supplied ) {
            $cut( 'academic search queries', 'max_items', max( 1, $max_queries ), $supplied );
        }

        $query_parts = [];
        $query_limit = ( class_exists( 'PressHub_AI_Web_Search' ) && defined( 'PressHub_AI_Web_Search::MAX_QUERY_CHARS' ) ) ? (int) PressHub_AI_Web_Search::MAX_QUERY_CHARS : 10000;
        foreach ( $send as $entry ) {
            $raw   = (string) ( $entry['query'] ?? '' );
            $clean = class_exists( 'PressHub_AI_Web_Search' ) ? PressHub_AI_Web_Search::clamp_query( $raw ) : trim( $raw );
            if ( $clean !== $raw ) {
                $needed = function_exists( 'mb_strlen' ) ? mb_strlen( $raw ) : strlen( $raw );
                $cut( 'academic search query', 'clipped', $query_limit, $needed, $query_limit );
            }
            if ( '' !== $clean ) {
                $query_parts[] = $clean;
            }
        }
        if ( empty( $query_parts ) ) {
            return new WP_Error( 'academic_no_queries', __( 'Academic search needs at least one query.', 'presshub-ai-editor' ) );
        }
        $query_text = implode( ' OR ', $query_parts );

        $max_sources  = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_max_sources_per_topic() : 6;
        $max_per_site = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_max_sources_per_website() : 2;
        $max_sources  = max( 1, min( 12, (int) $max_sources ) );
        $max_per_site = max( 1, min( 6, (int) $max_per_site ) );

        $raw            = [];
        $source_errors  = [];
        $warnings       = [];
        $openalex       = self::fetch_openalex( $query_text, $max_sources, $config, $filters );
        if ( is_wp_error( $openalex ) ) {
            $source_errors[] = $openalex;
            $warnings[]      = [ 'source' => 'openalex', 'code' => $openalex->get_error_code(), 'message' => $openalex->get_error_message() ];
        } else {
            $raw = array_merge( $raw, $openalex );
        }
        $crossref = self::fetch_crossref( $query_text, $max_sources, $config, $filters );
        if ( is_wp_error( $crossref ) ) {
            $source_errors[] = $crossref;
            $warnings[]      = [ 'source' => 'crossref', 'code' => $crossref->get_error_code(), 'message' => $crossref->get_error_message() ];
        } else {
            $raw = array_merge( $raw, $crossref );
        }
        if ( count( $source_errors ) >= 2 ) {
            $parts = [];
            foreach ( $source_errors as $err ) {
                $parts[] = $err->get_error_message();
            }
            self::log( 'error', 'Academic search failed: both sources failed.', [
                'action'     => self::ACTION,
                'openalex'   => ( $openalex instanceof WP_Error ) ? $openalex->get_error_code() : '',
                'crossref'   => ( $crossref instanceof WP_Error ) ? $crossref->get_error_code() : '',
            ] );
            return new WP_Error( 'academic_search_failed', implode( '; ', $parts ) );
        }
        foreach ( $source_errors as $err ) {
            self::log( 'warning', 'Academic search source failed: ' . $err->get_error_message(), [
                'action' => self::ACTION,
                'error'  => $err->get_error_code(),
            ] );
        }

        $dropped          = [];
        $reason_counts    = [];
        $seen_doi         = [];
        $seen_title       = [];
        $eligible         = [];
        $drop             = static function ( array $cand, string $reason, string $url = '' ) use ( &$dropped, &$reason_counts ): void {
            $url = '' !== $url ? $url : (string) ( $cand['url'] ?? '' );
            $dropped[] = [
                'origin' => (string) ( $cand['origin'] ?? '' ),
                'title'  => (string) ( $cand['title'] ?? '' ),
                'doi'    => (string) ( $cand['doi'] ?? '' ),
                'url'    => $url,
                'reason' => $reason,
            ];
            $reason_counts[ $reason ] = (int) ( $reason_counts[ $reason ] ?? 0 ) + 1;
        };

        foreach ( $raw as $cand ) {
            if ( ! is_array( $cand ) ) {
                continue;
            }
            $title = self::clean( (string) ( $cand['title'] ?? '' ) );
            if ( '' === $title ) {
                $drop( $cand, 'empty' );
                continue;
            }
            $cand['title'] = $title;
            $doi = self::normalize_doi( (string) ( $cand['doi'] ?? '' ) );
            $cand['doi'] = $doi;

            $url    = trim( (string) ( $cand['url'] ?? '' ) );
            $valid  = '' !== $url ? PressHub_AI_Research_Web_Fetch::validate_url( $url ) : new WP_Error( 'no_url', __( 'No public link.', 'presshub-ai-editor' ) );
            $scheme = '';
            if ( '' !== $url ) {
                $parts  = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback when WordPress is not loaded.
                $scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
            }
            if ( '' === $url ) {
                $drop( $cand, 'no_public_link' );
                continue;
            }
            if ( is_wp_error( $valid ) || 'https' !== $scheme ) {
                $drop( $cand, 'unsafe_url', $url );
                continue;
            }
            $cand['url'] = $url;

            if ( '' !== $doi ) {
                if ( isset( $seen_doi[ $doi ] ) ) {
                    $drop( $cand, 'duplicate' );
                    continue;
                }
                $seen_doi[ $doi ] = true;
            } else {
                $tkey = function_exists( 'mb_strtolower' ) ? mb_strtolower( $title . '|' . (int) ( $cand['year'] ?? 0 ), 'UTF-8' ) : strtolower( $title . '|' . (int) ( $cand['year'] ?? 0 ) );
                if ( isset( $seen_title[ $tkey ] ) ) {
                    $drop( $cand, 'duplicate' );
                    continue;
                }
                $seen_title[ $tkey ] = true;
            }

            $abstract = self::clean( (string) ( $cand['abstract'] ?? '' ) );
            $authors  = array_values( array_filter( array_map( [ __CLASS__, 'clean' ], array_map( 'strval', (array) ( $cand['authors'] ?? [] ) ) ), 'strlen' ) );
            $venue    = self::clean( (string) ( $cand['venue'] ?? '' ) );
            $year     = max( 0, (int) ( $cand['year'] ?? 0 ) );
            $date     = (string) ( $cand['date'] ?? '' );
            if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
                $date = $year > 0 ? $year . '-01-01' : '';
            }
            $language = sanitize_key( (string) ( $cand['language'] ?? '' ) );
            if ( '' === $language || 'unknown' === $language ) {
                $detected = class_exists( 'PressHub_AI_Web_Search' ) ? PressHub_AI_Web_Search::detect_language( $title . ' ' . $abstract ) : 'unknown';
                $language = '' !== $detected ? $detected : 'unknown';
            }
            if ( '' === $abstract ) {
                $meta = array_filter( [ $title, implode( ', ', $authors ), $venue, $year > 0 ? (string) $year : '' ], 'strlen' );
                $abstract = implode( '. ', $meta );
            }
            $cand['abstract'] = $abstract;
            $cand['authors']  = $authors;
            $cand['venue']    = $venue;
            $cand['year']     = $year;
            $cand['date']     = $date;
            $cand['language'] = $language;
            $eligible[]       = $cand;
        }

        $sources          = [];
        $verified         = [];
        $site_counts      = [];
        $site_needed      = [];
        $venue_over       = 0;
        $max_cap_over     = 0;
        $eligible_count   = count( $eligible );
        $source_chars     = ( class_exists( 'PressHub_AI_Research_Evidence' ) && defined( 'PressHub_AI_Research_Evidence::WEB_SOURCE_CHARS' ) ) ? (int) PressHub_AI_Research_Evidence::WEB_SOURCE_CHARS : 6000;
        $ref_index        = 0;
        foreach ( $eligible as $cand ) {
            if ( count( $sources ) >= $max_sources ) {
                $max_cap_over++;
                $drop( $cand, 'max_sources' );
                continue;
            }
            $site = self::site_key( $cand );
            $site_needed[ $site ] = (int) ( $site_needed[ $site ] ?? 0 ) + 1;
            if ( ( $site_counts[ $site ] ?? 0 ) >= $max_per_site ) {
                $venue_over++;
                $drop( $cand, 'website_cap' );
                continue;
            }
            $site_counts[ $site ] = (int) ( $site_counts[ $site ] ?? 0 ) + 1;
            $ref                  = 'academic:' . ( ++$ref_index );
            $content              = (string) $cand['abstract'];
            $content_len          = function_exists( 'mb_strlen' ) ? mb_strlen( $content ) : strlen( $content );
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                $content = PressHub_AI_Knowledge_Cuts::clip_material( self::CUTS_ACTION, $content, $source_chars, 'academic source ' . $ref, '…' );
            } elseif ( $content_len > $source_chars ) {
                $content = ( function_exists( 'mb_substr' ) ? mb_substr( $content, 0, $source_chars ) : substr( $content, 0, $source_chars ) ) . '…';
            }
            if ( $content_len > $source_chars ) {
                $cuts[] = [
                    'item'   => 'academic source ' . $ref,
                    'reason' => 'clipped',
                    'limit'  => $source_chars,
                    'needed' => $content_len,
                    'kept'   => $source_chars,
                ];
            }
            $snippet = function_exists( 'mb_substr' ) ? mb_substr( $content, 0, 320 ) : substr( $content, 0, 320 );
            $source  = [
                'ref'         => $ref,
                'kind'        => 'academic',
                'source_type' => 'academic',
                'title'       => (string) $cand['title'],
                'authors'     => $cand['authors'],
                'year'        => (int) $cand['year'],
                'venue'       => (string) $cand['venue'],
                'publisher'   => (string) ( $cand['publisher'] ?? $cand['venue'] ),
                'doi'         => (string) $cand['doi'],
                'url'         => (string) $cand['url'],
                'date'        => (string) $cand['date'],
                'language'    => (string) $cand['language'],
                'abstract'    => (string) $cand['abstract'],
                'content'     => $content,
                'snippet'     => $snippet,
                'quotes'      => [],
                'citable'     => true,
                'origin'      => (string) ( $cand['origin'] ?? '' ),
            ];
            $sources[] = $source;
            $verified[] = [
                'ref'         => $ref,
                'url'         => $source['url'],
                'title'       => $source['title'],
                'publisher'   => '' !== $source['venue'] ? $source['venue'] : $source['publisher'],
                'date'        => $source['date'],
                'source_type' => 'academic',
                'kind'        => 'academic',
                'language'    => $source['language'],
                'doi'         => $source['doi'],
                'authors'     => $source['authors'],
                'year'        => $source['year'],
                'origin'      => $source['origin'],
            ];
        }

        if ( $max_cap_over > 0 ) {
            $cut( 'academic sources', 'max_items', $max_sources, $eligible_count );
        }
        if ( $venue_over > 0 ) {
            $needed_site = $max_per_site;
            foreach ( $site_needed as $n ) {
                $needed_site = max( $needed_site, (int) $n );
            }
            $cut( 'academic sources per website', 'max_items', $max_per_site, $needed_site );
        }

        if ( empty( $sources ) && empty( $source_errors ) ) {
            $warnings[] = [
                'source'  => 'academic',
                'code'    => 'no_results',
                'message' => __( 'Academic search returned no citable results for the query.', 'presshub-ai-editor' ),
            ];
        }

        $label = class_exists( 'PressHub_AI_Research_Evidence' ) ? PressHub_AI_Research_Evidence::source_kind_label( 'academic' ) : __( 'Academic papers', 'presshub-ai-editor' );
        $stats = [
            'academic' => [
                'label'   => $label,
                'kept'    => count( $sources ),
                'dropped' => count( $dropped ),
                'reasons' => $reason_counts,
                'notes'   => [],
            ],
        ];

        if ( ! empty( $cuts ) && class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            PressHub_AI_Knowledge_Cuts::log( 'material', self::CUTS_ACTION, $cuts );
        }
        self::log( 'info', 'Academic search finished', [
            'action'    => self::ACTION,
            'kept'      => count( $sources ),
            'dropped'   => count( $dropped ),
            'warnings'  => count( $warnings ),
            'cuts'      => count( $cuts ),
            'languages' => array_values( array_unique( array_column( $entries, 'language' ) ) ),
        ] );

        return [
            'provider'         => self::PROVIDER,
            'sources'          => $sources,
            'verified_sources' => $verified,
            'dropped'          => $dropped,
            'source_stats'     => $stats,
            'cuts'             => $cuts,
            'warnings'         => $warnings,
            'queries'          => $send,
            'queries_run'      => [ $query_text ],
            'query_sent'       => $query_text,
            'filters'          => $filters,
            'source_errors'    => array_map(
                static function ( $err ) {
                    return [ 'code' => $err->get_error_code(), 'message' => $err->get_error_message() ];
                },
                $source_errors
            ),
        ];
    }

    /** Year filters for the two APIs. */
    private static function normalize_filters( array $filters ) {
        $from = array_key_exists( 'from_year', $filters ) ? $filters['from_year'] : 0;
        $to   = array_key_exists( 'to_year', $filters ) ? $filters['to_year'] : 0;
        if ( ! is_numeric( $from ) && 0 !== $from ) {
            return new WP_Error( 'academic_invalid_filter', __( 'Academic search from_year must be a year between 1000 and 2100.', 'presshub-ai-editor' ) );
        }
        if ( ! is_numeric( $to ) && 0 !== $to ) {
            return new WP_Error( 'academic_invalid_filter', __( 'Academic search to_year must be a year between 1000 and 2100.', 'presshub-ai-editor' ) );
        }
        $from = (int) $from;
        $to   = (int) $to;
        if ( $from < 0 || $to < 0 || ( $from > 0 && ( $from < 1000 || $from > 2100 ) ) || ( $to > 0 && ( $to < 1000 || $to > 2100 ) ) ) {
            return new WP_Error( 'academic_invalid_filter', __( 'Academic search years must be between 1000 and 2100.', 'presshub-ai-editor' ) );
        }
        if ( $from > 0 && $to > 0 && $from > $to ) {
            return new WP_Error( 'academic_invalid_filter', __( 'Academic search from_year cannot be after to_year.', 'presshub-ai-editor' ) );
        }
        return [ 'from_year' => $from, 'to_year' => $to ];
    }

    private static function openalex_filter( array $filters ): string {
        $parts = [];
        if ( ! empty( $filters['from_year'] ) ) {
            $parts[] = 'from_publication_date:' . (int) $filters['from_year'] . '-01-01';
        }
        if ( ! empty( $filters['to_year'] ) ) {
            $parts[] = 'to_publication_date:' . (int) $filters['to_year'] . '-12-31';
        }
        return implode( ',', $parts );
    }

    private static function crossref_filter( array $filters ): string {
        $parts = [];
        if ( ! empty( $filters['from_year'] ) ) {
            $parts[] = 'from-pub-date:' . (int) $filters['from_year'] . '-01-01';
        }
        if ( ! empty( $filters['to_year'] ) ) {
            $parts[] = 'until-pub-date:' . (int) $filters['to_year'] . '-12-31';
        }
        return implode( ',', $parts );
    }

    /** One OpenAlex request; returns normalised candidates or WP_Error. */
    private static function fetch_openalex( string $query, int $per_page, array $config, array $filters ) {
        $args = [
            'search'  => $query,
            'per-page' => max( 1, min( 50, $per_page ) ),
            'mailto'  => (string) $config['email'],
            'api_key' => (string) $config['openalex_api_key'],
        ];
        $filter = self::openalex_filter( $filters );
        if ( '' !== $filter ) {
            $args['filter'] = $filter;
        }
        $url = self::OPENALEX_ENDPOINT . '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
        $json = self::get_json( $url, (int) $config['timeout'], 'OpenAlex' );
        if ( is_wp_error( $json ) ) {
            return $json;
        }
        if ( ! isset( $json['results'] ) || ! is_array( $json['results'] ) ) {
            return new WP_Error( 'academic_openalex_bad_response', __( 'OpenAlex returned an unexpected response.', 'presshub-ai-editor' ) );
        }
        return self::parse_openalex( $json['results'] );
    }

    /** One Crossref request; returns normalised candidates or WP_Error. */
    private static function fetch_crossref( string $query, int $rows, array $config, array $filters ) {
        $args = [
            'query'  => $query,
            'rows'   => max( 1, min( 50, $rows ) ),
            'mailto' => (string) $config['email'],
        ];
        $filter = self::crossref_filter( $filters );
        if ( '' !== $filter ) {
            $args['filter'] = $filter;
        }
        $url = self::CROSSREF_ENDPOINT . '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
        $json = self::get_json( $url, (int) $config['timeout'], 'Crossref' );
        if ( is_wp_error( $json ) ) {
            return $json;
        }
        if ( ! isset( $json['message']['items'] ) || ! is_array( $json['message']['items'] ) ) {
            return new WP_Error( 'academic_crossref_bad_response', __( 'Crossref returned an unexpected response.', 'presshub-ai-editor' ) );
        }
        return self::parse_crossref( $json['message']['items'] );
    }

    /** GET a JSON document once (timeout only, no retry, no redirect fallback of our own). */
    private static function get_json( string $url, int $timeout, string $label ) {
        $response = wp_remote_get( $url, [
            'timeout' => max( 1, $timeout ),
            'headers' => [
                'Accept'     => 'application/json',
                'User-Agent' => class_exists( 'PressHub_AI_Research_Web_Fetch' ) ? PressHub_AI_Research_Web_Fetch::USER_AGENT : 'PressHub-AI-Research/1.0',
            ],
        ] );
        if ( is_wp_error( $response ) ) {
            return new WP_Error(
                'academic_' . strtolower( $label ) . '_failed',
                sprintf(
                    /* translators: 1: source name, 2: error message */
                    __( '%1$s failed: %2$s', 'presshub-ai-editor' ),
                    $label,
                    self::truncate( self::mask( $response->get_error_message() ) )
                )
            );
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( 200 !== $code ) {
            return new WP_Error(
                'academic_' . strtolower( $label ) . '_http_error',
                sprintf(
                    /* translators: 1: source name, 2: HTTP status code */
                    __( '%1$s returned HTTP %2$d.', 'presshub-ai-editor' ),
                    $label,
                    $code
                )
            );
        }
        $decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $decoded ) ) {
            return new WP_Error(
                'academic_' . strtolower( $label ) . '_bad_json',
                sprintf(
                    /* translators: %s: source name */
                    __( '%s returned malformed JSON.', 'presshub-ai-editor' ),
                    $label
                )
            );
        }
        return $decoded;
    }

    /** Normalise OpenAlex works into candidate records. */
    private static function parse_openalex( array $works ): array {
        $out = [];
        foreach ( $works as $work ) {
            if ( ! is_array( $work ) ) {
                continue;
            }
            $doi   = self::normalize_doi( (string) ( $work['doi'] ?? '' ) );
            $url   = '' !== $doi ? 'https://doi.org/' . $doi : '';
            if ( '' === $url ) {
                $url = trim( (string) ( $work['primary_location']['landing_page_url'] ?? '' ) );
            }
            if ( '' === $url ) {
                $url = trim( (string) ( $work['id'] ?? '' ) );
            }
            $venue = (string) ( $work['primary_location']['source']['display_name'] ?? '' );
            if ( '' === $venue ) {
                $venue = (string) ( $work['host_venue']['display_name'] ?? '' );
            }
            $authors = [];
            foreach ( (array) ( $work['authorships'] ?? [] ) as $authorship ) {
                $name = trim( (string) ( $authorship['author']['display_name'] ?? '' ) );
                if ( '' !== $name ) {
                    $authors[] = $name;
                }
            }
            $year = 0;
            if ( isset( $work['publication_year'] ) && is_numeric( $work['publication_year'] ) ) {
                $year = (int) $work['publication_year'];
            }
            $date = trim( (string) ( $work['publication_date'] ?? '' ) );
            $out[] = [
                'origin'   => 'openalex',
                'title'    => (string) ( $work['title'] ?? $work['display_name'] ?? '' ),
                'authors'  => $authors,
                'year'     => $year,
                'date'     => $date,
                'venue'    => $venue,
                'publisher' => $venue,
                'doi'      => $doi,
                'abstract' => self::openalex_abstract( $work['abstract_inverted_index'] ?? null ),
                'url'      => $url,
                'language' => (string) ( $work['language'] ?? '' ),
            ];
        }
        return $out;
    }

    /** Rebuild the plain abstract from OpenAlex's inverted index. */
    private static function openalex_abstract( $index ): string {
        if ( ! is_array( $index ) || empty( $index ) ) {
            return '';
        }
        $words = [];
        foreach ( $index as $word => $positions ) {
            if ( ! is_array( $positions ) ) {
                continue;
            }
            foreach ( $positions as $pos ) {
                $pos = (int) $pos;
                if ( $pos >= 0 && $pos < 50000 ) {
                    $words[ $pos ] = (string) $word;
                }
            }
        }
        if ( empty( $words ) ) {
            return '';
        }
        ksort( $words );
        return implode( ' ', $words );
    }

    /** Normalise Crossref items into candidate records. */
    private static function parse_crossref( array $items ): array {
        $out = [];
        foreach ( $items as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            $doi = self::normalize_doi( (string) ( $item['DOI'] ?? '' ) );
            $url = '' !== $doi ? 'https://doi.org/' . $doi : '';
            if ( '' === $url ) {
                $url = trim( (string) ( $item['URL'] ?? '' ) );
            }
            if ( '' === $url && ! empty( $item['link'][0]['URL'] ) ) {
                $url = trim( (string) $item['link'][0]['URL'] );
            }
            $title = $item['title'] ?? '';
            if ( is_array( $title ) ) {
                $title = implode( ' ', array_map( 'strval', $title ) );
            }
            $authors = [];
            foreach ( (array) ( $item['author'] ?? [] ) as $author ) {
                if ( ! is_array( $author ) ) {
                    continue;
                }
                $name = isset( $author['name'] ) && is_scalar( $author['name'] ) && '' !== trim( (string) $author['name'] )
                    ? trim( (string) $author['name'] )
                    : trim( ( (string) ( $author['given'] ?? '' ) ) . ' ' . ( (string) ( $author['family'] ?? '' ) ) );
                if ( '' !== $name ) {
                    $authors[] = $name;
                }
            }
            $year = 0;
            $date = '';
            foreach ( [ 'published', 'published-print', 'published-online', 'issued', 'created' ] as $date_key ) {
                if ( ! empty( $item[ $date_key ]['date-parts'][0][0] ) && is_numeric( $item[ $date_key ]['date-parts'][0][0] ) ) {
                    $year = (int) $item[ $date_key ]['date-parts'][0][0];
                    $month = (int) ( $item[ $date_key ]['date-parts'][0][1] ?? 0 );
                    $day   = (int) ( $item[ $date_key ]['date-parts'][0][2] ?? 0 );
                    if ( $year > 0 ) {
                        $date = sprintf( '%04d-%02d-%02d', $year, max( 1, min( 12, $month ?: 1 ) ), max( 1, min( 31, $day ?: 1 ) ) );
                    }
                    break;
                }
            }
            $container = $item['container-title'] ?? '';
            if ( is_array( $container ) ) {
                $container = implode( ' ', array_map( 'strval', $container ) );
            }
            $abstract = (string) ( $item['abstract'] ?? '' );
            $out[]    = [
                'origin'    => 'crossref',
                'title'     => (string) $title,
                'authors'   => $authors,
                'year'      => $year,
                'date'      => $date,
                'venue'     => (string) $container,
                'publisher' => (string) ( $item['publisher'] ?? '' ),
                'doi'       => $doi,
                'abstract'  => $abstract,
                'url'       => $url,
                'language'  => (string) ( $item['language'] ?? '' ),
            ];
        }
        return $out;
    }

    /** Normalise a DOI to its bare lowercase form (for dedupe/DOI resolver links). */
    public static function normalize_doi( string $doi ): string {
        $doi = trim( $doi );
        $doi = (string) preg_replace( '#^https?://(?:dx\.)?doi\.org/#i', '', $doi );
        $doi = (string) preg_replace( '#^doi:\s*#i', '', $doi );
        return strtolower( trim( $doi, " \t\n\r\0\x0B/" ) );
    }

    /** Website/venue key for the per-website cap (DOI links group by venue). */
    private static function site_key( array $source ): string {
        $url   = (string) ( $source['url'] ?? '' );
        $venue = trim( (string) ( $source['venue'] ?? '' ) );
        $host  = '';
        if ( '' !== $url ) {
            $parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback when WordPress is not loaded.
            $host  = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';
        }
        $host = (string) preg_replace( '/^www\./i', '', $host );
        if ( 'doi.org' === $host && '' !== $venue ) {
            $key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $venue, 'UTF-8' ) : strtolower( $venue );
            return 'venue:' . $key;
        }
        return '' !== $host ? $host : 'unknown';
    }

    /** Clean outside text for storage (no tags, decoded entities, valid UTF-8). */
    private static function clean( string $text ): string {
        if ( class_exists( 'PressHub_AI_Web_Search' ) ) {
            return PressHub_AI_Web_Search::clean_text( $text );
        }
        $text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text );
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = preg_replace( '/\s+/u', ' ', $text );
        return trim( (string) $text );
    }

    private static function mask( string $text ): string {
        return class_exists( 'PressHub_AI_Web_Search' ) ? PressHub_AI_Web_Search::mask_text( $text ) : $text;
    }

    private static function truncate( string $text ): string {
        $text = trim( preg_replace( '/\s+/', ' ', $text ) );
        $len  = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
        if ( $len <= self::MAX_ERROR_CHARS ) {
            return $text;
        }
        return ( function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::MAX_ERROR_CHARS ) : substr( $text, 0, self::MAX_ERROR_CHARS ) ) . '…';
    }

    private static function log( string $level, string $message, array $context = [] ): void {
        if ( ! class_exists( 'PressHub_AI_Logger' ) ) {
            return;
        }
        if ( 'error' === $level ) {
            PressHub_AI_Logger::error( $message, $context );
        } elseif ( 'warning' === $level ) {
            PressHub_AI_Logger::warning( $message, $context );
        } else {
            PressHub_AI_Logger::info( $message, $context );
        }
    }
}
