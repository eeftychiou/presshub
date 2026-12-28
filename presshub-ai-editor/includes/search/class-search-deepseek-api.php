<?php
/**
 * DeepSeek Search API adapter for Daily News Research Articles (#411, Slice 1).
 *
 * Runs up to max_queries_per_topic Search requests (one per query) against
 * POST /v1/tools/search and optionally reads the top fetch_top kept pages
 * through POST /v1/tools/fetch. Results are deduplicated, ranked, low
 * relevance results (< 1.5) dropped when enough sources remain, capped to
 * max_sources_per_topic, and every source URL is checked by the safe-fetch
 * guard before it is kept. DeepSeek Web Tools (D6, #452) has its own
 * Chat Completions adapter in class-search-deepseek-tools.php.
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Search_DeepSeek_API implements PressHub_AI_Web_Search_Provider {

    const SEARCH_URL = 'https://api.deepseek.com/v1/tools/search';
    const FETCH_URL  = 'https://api.deepseek.com/v1/tools/fetch';

    /** @var array Resolved provider configuration. */
    private array $config;

    public function __construct( array $config ) {
        $this->config = $config;
    }

    /**
     * Run the DeepSeek search (and optional page fetch) for a topic.
     *
     * @param string[] $queries Queries already capped by the facade.
     * @param array    $options max_sources, fetch_top.
     * @return array|WP_Error
     */
    public function search( array $queries, array $options = [] ) {
        $started     = microtime( true );
        $queries     = array_values( array_map( 'strval', $queries ) );
        $mode        = (string) ( $this->config['mode'] ?? PressHub_AI_Web_Search::MODE_DEEPSEEK_API );
        $max_sources = max( 2, min( 12, (int) ( $options['max_sources'] ?? $this->config['max_sources'] ?? 6 ) ) );
        $fetch_top   = max( 0, min( 5, (int) ( $options['fetch_top'] ?? $this->config['fetch_top'] ?? 3 ) ) );
        $count       = max( 1, min( 50, $max_sources ) );
        $query_langs = isset( $options['query_languages'] ) && is_array( $options['query_languages'] ) ? array_values( $options['query_languages'] ) : [];
        $query_locs  = isset( $options['query_localizations'] ) && is_array( $options['query_localizations'] ) ? array_values( $options['query_localizations'] ) : [];
        $defer       = ! empty( $options['defer_selection'] );
        $operator_retries = 0;

        $raw             = [];
        $unsafe_dropped  = [];
        $queries_run     = [];
        $search_requests = 0;
        $fetch_requests  = 0;
        $fetch_failed    = 0;
        $attempts_total  = 0;
        $url_checks      = [];
        $unsafe_seen     = [];

        foreach ( $queries as $qi => $query ) {
            $query_language = isset( $query_langs[ $qi ] ) && is_scalar( $query_langs[ $qi ] ) ? sanitize_key( (string) $query_langs[ $qi ] ) : '';
            $clamped = PressHub_AI_Web_Search::clamp_query( $query );
            if ( $clamped !== $query ) {
                PressHub_AI_Web_Search::log_event( 'info', 'Web search query clipped to 10,000 characters', [
                    'action'         => PressHub_AI_Web_Search::ACTION,
                    'provider'       => 'deepseek',
                    'mode'           => $mode,
                    'original_chars' => function_exists( 'mb_strlen' ) ? mb_strlen( $query ) : strlen( $query ),
                    'limit'          => PressHub_AI_Web_Search::MAX_QUERY_CHARS,
                    'reason'         => 'query_length',
                ] );
            }
            // #564 slice 3: forward the Orchestrator-chosen BCP-47 localization.
            $loc = isset( $query_locs[ $qi ] ) && is_scalar( $query_locs[ $qi ] ) ? trim( (string) $query_locs[ $qi ] ) : '';
            $req_body = [ 'query' => $clamped, 'count' => $count ];
            if ( '' !== $loc ) {
                $req_body['localization'] = $loc;
            }
            $res = $this->request( self::SEARCH_URL, $req_body, 'search', $req_body );
            if ( is_wp_error( $res ) ) {
                $this->record( $started, $queries, $res, [], [ 'search_requests' => $search_requests, 'fetch_requests' => $fetch_requests, 'fetch_failed' => $fetch_failed ] );
                return $res;
            }
            $attempts_total += (int) ( $res['attempts'] ?? 1 );
            $queries_run[]   = $clamped;
            $search_requests++;
            $items = isset( $res['data']['results'] ) && is_array( $res['data']['results'] ) ? $res['data']['results'] : null;
            if ( null === $items ) {
                $error = new WP_Error( 'deepseek_search_bad_response', __( 'DeepSeek Search returned an unreadable answer.', 'presshub-ai-editor' ), [ 'operation' => 'search' ] );
                $this->record( $started, $queries, $error, [], [ 'search_requests' => $search_requests, 'fetch_requests' => $fetch_requests ] );
                return $error;
            }
            // #564 slice 3: a query with inline operators (site:/ -site:/ lang:)
            // that returns zero results is retried once without the operators.
            if ( empty( $items ) && self::has_query_operators( $clamped ) ) {
                $plain_query = self::strip_query_operators( $clamped );
                if ( '' !== $plain_query && $plain_query !== $clamped ) {
                    $operator_retries++;
                    $retry_body = $req_body;
                    $retry_body['query'] = $plain_query;
                    PressHub_AI_Web_Search::log_event( 'info', 'DeepSeek Search operator query returned no results; retrying once without operators', [
                        'action'    => PressHub_AI_Web_Search::ACTION,
                        'provider'  => 'deepseek',
                        'mode'      => $mode,
                        'localization' => $loc,
                    ] );
                    $retry = $this->request( self::SEARCH_URL, $retry_body, 'search', $retry_body );
                    if ( is_wp_error( $retry ) ) {
                        $this->record( $started, $queries, $retry, [], [ 'search_requests' => $search_requests, 'fetch_requests' => $fetch_requests, 'fetch_failed' => $fetch_failed ] );
                        return $retry;
                    }
                    $attempts_total += (int) ( $retry['attempts'] ?? 1 );
                    $search_requests++;
                    $retry_items = isset( $retry['data']['results'] ) && is_array( $retry['data']['results'] ) ? $retry['data']['results'] : null;
                    if ( null === $retry_items ) {
                        $error = new WP_Error( 'deepseek_search_bad_response', __( 'DeepSeek Search returned an unreadable answer.', 'presshub-ai-editor' ), [ 'operation' => 'search' ] );
                        $this->record( $started, $queries, $error, [], [ 'search_requests' => $search_requests, 'fetch_requests' => $fetch_requests ] );
                        return $error;
                    }
                    $items = $retry_items;
                }
            }
            foreach ( $items as $item ) {
                if ( ! is_array( $item ) ) {
                    continue;
                }
                $source = $this->parse_source( $item );
                if ( null === $source ) {
                    continue;
                }
                if ( ! array_key_exists( $source['url'], $url_checks ) ) {
                    $url_checks[ $source['url'] ] = PressHub_AI_Research_Web_Fetch::validate_url( $source['url'] );
                }
                $valid = $url_checks[ $source['url'] ];
                if ( is_wp_error( $valid ) ) {
                    if ( ! isset( $unsafe_seen[ $source['url'] ] ) ) {
                        $unsafe_seen[ $source['url'] ] = true;
                        $unsafe_dropped[]             = PressHub_AI_Web_Search::dropped_entry( $source, 'unsafe_url' );
                    }
                    PressHub_AI_Web_Search::log_event( 'warning', 'Web search source dropped by the safe link check', [
                        'action'     => PressHub_AI_Web_Search::ACTION,
                        'provider'   => 'deepseek',
                        'mode'       => $mode,
                        'error_code' => $valid->get_error_code(),
                    ] );
                    continue;
                }
                if ( '' !== $query_language ) {
                    $source['language'] = $query_language;
                }
                $raw[] = $source;
            }
        }

        $merged  = PressHub_AI_Web_Search::merge_sources( $raw, $max_sources, true, ! $defer );
        $dropped = array_merge( $unsafe_dropped, $merged['dropped'] );
        $sources = $merged['sources'];

        // Fetch the top kept pages through the DeepSeek Fetch API. A failed
        // fetch leaves that source with its snippet; it never fails the search.
        $to_fetch = min( $fetch_top, count( $sources ) );
        for ( $i = 0; $i < $to_fetch; $i++ ) {
            $url = (string) $sources[ $i ]['url'];
            $res = $this->request( self::FETCH_URL, [ 'url' => $url ], 'fetch', [ 'url' => $url ] );
            if ( is_wp_error( $res ) ) {
                $fetch_failed++;
                PressHub_AI_Web_Search::log_event( 'warning', 'DeepSeek Fetch did not return a page; keeping the source snippet', [
                    'action'     => PressHub_AI_Web_Search::ACTION,
                    'provider'   => 'deepseek',
                    'mode'       => $mode,
                    'error_code' => $res->get_error_code(),
                    'http_code'  => (int) ( $res->get_error_data()['http_code'] ?? 0 ),
                ] );
                continue;
            }
            $attempts_total += (int) ( $res['attempts'] ?? 1 );
            $data    = is_array( $res['data'] ?? null ) ? $res['data'] : [];
            $content = $data['content'] ?? ( $data['data']['content'] ?? ( $data['result']['content'] ?? '' ) );
            if ( ! is_string( $content ) || '' === trim( $content ) ) {
                $fetch_failed++;
                continue;
            }
            // DeepSeek returns clean page text; if it looks like HTML, strip it.
            if ( false !== strpos( $content, '<' ) && preg_match( '/<[a-z!\/]/i', $content ) ) {
                $content = PressHub_AI_Research_Web_Fetch::strip_html( $content );
            } else {
                $content = PressHub_AI_Research_Web_Fetch::normalize_text( $content );
            }
            if ( '' !== $content ) {
                $sources[ $i ]['content'] = $content;
                $fetch_requests++;
            }
        }

        $usage  = [
            'search_requests'   => $search_requests,
            'fetch_requests'    => $fetch_requests,
            'operator_retries'  => $operator_retries,
        ];
        $result = [
            'sources'     => $sources,
            'queries_run' => $queries_run,
            'provider'    => PressHub_AI_Web_Search::MODE_DEEPSEEK_API,
            'model'       => '',
            'usage'       => $usage,
            'dropped'     => $dropped,
        ];
        PressHub_AI_Web_Search::log_event( 'info', 'DeepSeek web search topic completed', [
            'action'          => PressHub_AI_Web_Search::ACTION,
            'provider'        => 'deepseek',
            'mode'            => $mode,
            'queries'         => $queries_run,
            'searches'        => $search_requests,
            'fetches'         => $fetch_requests,
            'fetch_failed'    => $fetch_failed,
            'sources'         => count( $sources ),
            'source_urls'     => array_column( $sources, 'url' ),
            'dropped'         => count( $dropped ),
        ] );
        $this->record( $started, $queries, null, $result, [
            'search_requests' => $search_requests,
            'fetch_requests'  => $fetch_requests,
            'fetch_failed'    => $fetch_failed,
            'source_urls'     => array_column( $sources, 'url' ),
        ], $attempts_total );
        return $result;
    }

    /**
     * POST one request with retry on 408/429/5xx only and structured logging.
     *
     * @param string $url       Endpoint.
     * @param array  $body      Request body.
     * @param string $operation search|fetch.
     * @param array  $log_extra Extra log metadata (query/url/count).
     * @return array{data:array,attempts:int}|WP_Error
     */
    private function request( string $url, array $body, string $operation, array $log_extra ) {
        $mode    = (string) ( $this->config['mode'] ?? PressHub_AI_Web_Search::MODE_DEEPSEEK_API );
        $timeout = max( 10, min( 600, (int) ( $this->config['timeout'] ?? 300 ) ) );
        $prefix  = 'search' === $operation ? 'deepseek_search' : 'deepseek_fetch';
        $headers = [
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . (string) ( $this->config['api_key'] ?? '' ),
        ];

        $attempt   = 0;
        $last_err  = null;
        $http_code = 0;
        while ( $attempt < PressHub_AI_Web_Search::MAX_ATTEMPTS ) {
            $attempt++;
            $t0       = microtime( true );
            $response = wp_remote_post( $url, [
                'body'        => wp_json_encode( $body ),
                'timeout'     => $timeout,
                'redirection' => 0,
                'headers'     => $headers,
            ] );
            $duration_ms = (int) round( ( microtime( true ) - $t0 ) * 1000 );
            $meta = array_merge( [
                'operation'   => $operation,
                'mode'        => $mode,
                'provider_id' => (string) ( $this->config['provider_id'] ?? '' ),
                'http_code'   => 0,
                'attempt'     => $attempt,
                'duration_ms' => $duration_ms,
            ], $log_extra );

            if ( is_wp_error( $response ) ) {
                $last_err = new WP_Error(
                    $prefix . '_transport_error',
                    'search' === $operation
                        ? __( 'The web search could not reach DeepSeek.', 'presshub-ai-editor' )
                        : __( 'DeepSeek Fetch could not be reached.', 'presshub-ai-editor' ),
                    [ 'operation' => $operation, 'http_code' => 0, 'error_body' => PressHub_AI_Web_Search::mask_text( $response->get_error_message() ) ]
                );
                $meta['error_code'] = $last_err->get_error_code();
                PressHub_AI_Web_Search::log_event( 'error', 'DeepSeek web search request failed to connect', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'deepseek',
                    'mode'        => $mode,
                    'operation'   => $operation,
                    'http_code'   => 0,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'deepseek', '', 0, 0, $duration_ms, 'error', $last_err->get_error_message(), $meta );
                break;
            }

            $http_code = (int) wp_remote_retrieve_response_code( $response );
            $raw_body  = (string) wp_remote_retrieve_body( $response );
            $meta['http_code'] = $http_code;

            if ( $http_code < 200 || $http_code >= 300 ) {
                $last_err  = PressHub_AI_Web_Search::http_error( $prefix, $http_code, $raw_body );
                $retryable = in_array( $http_code, [ 408, 429 ], true ) || ( $http_code >= 500 && $http_code <= 599 );
                $meta['error_code'] = $last_err->get_error_code();
                $meta['error_body'] = (string) ( $last_err->get_error_data()['error_body'] ?? '' );
                $meta['retryable']  = $retryable;
                PressHub_AI_Web_Search::log_event( $retryable && $attempt < PressHub_AI_Web_Search::MAX_ATTEMPTS ? 'warning' : 'error', 'DeepSeek web search request failed', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'deepseek',
                    'mode'        => $mode,
                    'operation'   => $operation,
                    'http_code'   => $http_code,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'deepseek', '', 0, 0, $duration_ms, 'error', $last_err->get_error_message(), $meta );
                if ( $retryable && $attempt < PressHub_AI_Web_Search::MAX_ATTEMPTS ) {
                    continue;
                }
                break;
            }

            $data = json_decode( $raw_body, true );
            if ( ! is_array( $data ) ) {
                $last_err = new WP_Error( $prefix . '_bad_response', 'search' === $operation ? __( 'DeepSeek Search returned an unreadable answer.', 'presshub-ai-editor' ) : __( 'DeepSeek Fetch returned an unreadable answer.', 'presshub-ai-editor' ), [ 'operation' => $operation, 'http_code' => $http_code ] );
                $meta['error_code'] = $last_err->get_error_code();
                PressHub_AI_Web_Search::log_event( 'error', 'DeepSeek web search response was not JSON', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'deepseek',
                    'mode'        => $mode,
                    'operation'   => $operation,
                    'http_code'   => $http_code,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'deepseek', '', 0, 0, $duration_ms, 'error', $last_err->get_error_message(), $meta );
                break;
            }

            PressHub_AI_Web_Search::log_event( 'info', 'DeepSeek web search request completed', [
                'action'      => PressHub_AI_Web_Search::ACTION,
                'provider'    => 'deepseek',
                'mode'        => $mode,
                'operation'   => $operation,
                'http_code'   => $http_code,
                'duration_ms' => $duration_ms,
                'attempt'     => $attempt,
            ] );
            PressHub_AI_Web_Search::log_token( 'deepseek', '', 0, 0, $duration_ms, 'success', '', $meta );
            return [ 'data' => $data, 'attempts' => $attempt ];
        }
        if ( null === $last_err ) {
            $last_err = new WP_Error( $prefix . '_http_error', __( 'The DeepSeek request failed.', 'presshub-ai-editor' ), [ 'operation' => $operation, 'http_code' => $http_code ] );
        }
        return $last_err;
    }

    /** Whether a query contains DeepSeek inline operators (site:, -site:, lang:). */
    public static function has_query_operators( string $query ): bool {
        return 1 === preg_match( '/(^|\s)(-?site:\S+|lang:\S+)/iu', $query );
    }

    /** Remove inline site:/-site:/lang: operators from a query, keeping the search terms. */
    public static function strip_query_operators( string $query ): string {
        $plain = (string) preg_replace( '/(^|\s)-?site:\S+/iu', ' ', $query );
        $plain = (string) preg_replace( '/(^|\s)lang:\S+/iu', ' ', $plain );
        $plain = (string) preg_replace( '/\s+/u', ' ', $plain );
        return trim( $plain );
    }

    /** Map one DeepSeek Search result to the normalised source shape. */
    private function parse_source( array $item ): ?array {
        $url = isset( $item['url'] ) && is_scalar( $item['url'] ) ? trim( (string) $item['url'] ) : ( isset( $item['link'] ) && is_scalar( $item['link'] ) ? trim( (string) $item['link'] ) : '' );
        if ( '' === $url ) {
            return null;
        }
        $title   = isset( $item['title'] ) && is_scalar( $item['title'] ) ? PressHub_AI_Web_Search::clean_text( (string) $item['title'] ) : '';
        $snippet = '';
        foreach ( [ 'snippet', 'summary' ] as $key ) {
            if ( '' === $snippet && isset( $item[ $key ] ) && is_scalar( $item[ $key ] ) ) {
                $snippet = PressHub_AI_Web_Search::clean_text( (string) $item[ $key ] );
            }
        }
        $source = [ 'title' => $title, 'url' => $url, 'snippet' => $snippet ];
        if ( isset( $item['content'] ) && is_string( $item['content'] ) && '' !== trim( $item['content'] ) ) {
            $source['content'] = PressHub_AI_Research_Web_Fetch::normalize_text( $item['content'] );
        }
        $score = null;
        foreach ( [ 'score', 'relevance_score' ] as $key ) {
            if ( null === $score && isset( $item[ $key ] ) && is_numeric( $item[ $key ] ) ) {
                $score = (float) $item[ $key ];
            }
        }
        if ( null !== $score ) {
            $source['score'] = $score;
        }
        if ( isset( $item['date'] ) && is_scalar( $item['date'] ) && '' !== trim( (string) $item['date'] ) ) {
            $source['date'] = trim( (string) $item['date'] );
        }
        foreach ( [ 'authority', 'authority_tier' ] as $key ) {
            if ( ! isset( $source['authority'] ) && isset( $item[ $key ] ) && is_numeric( $item[ $key ] ) ) {
                $source['authority'] = (int) $item[ $key ];
            }
        }
        return $source;
    }

    /** Record one generation record for this search call (success or error). */
    private function record( float $started, array $queries, ?WP_Error $error, array $result, array $usage, int $attempts = 0 ): void {
        if ( ! class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            return;
        }
        $duration_ms = (int) round( ( microtime( true ) - $started ) * 1000 );
        $config      = PressHub_AI_Web_Search::generation_config( $this->config, array_merge( [
            'attempts'      => $attempts,
            'sources_count' => count( $result['sources'] ?? [] ),
            'queries_run'   => $result['queries_run'] ?? [],
        ], $usage ) );
        $response_text = $error ? '' : (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        PressHub_AI_Generation_Recorder::record( [
            'kind'          => PressHub_AI_Web_Search::ACTION,
            'status'        => $error ? 'error' : 'success',
            'error_message' => $error ? PressHub_AI_Web_Search::mask_text( $error->get_error_message() ) : '',
            'config'        => $config,
            'inputs'        => [ 'queries' => $queries ],
            'system_prompt' => '',
            'user_prompt'   => implode( "\n", $queries ),
            'response_text' => $response_text,
            'usage'         => $error ? [] : $usage,
            'duration_ms'   => max( 0, $duration_ms ),
        ] );
    }
}
