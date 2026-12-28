<?php
/**
 * Google Gemini Search Grounding adapter for Daily News Research Articles
 * (#411, Slice 1).
 *
 * One generateContent request per language/localization group (#554 slice 2)
 * with the google_search tool; the facade groups queries before calling the adapter. Parses
 * the grounded answer, the grounding chunks (cited pages) and the grounding
 * supports (snippets), resolves Google grounding redirect links through the
 * safe-fetch guard, and records the call.
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Search_Gemini implements PressHub_AI_Web_Search_Provider {

    /** @var array Resolved provider configuration from PressHub_AI_Web_Search. */
    private array $config;

    public function __construct( array $config ) {
        $this->config = $config;
    }

    /**
     * Run one grounded search request for the topic queries.
     *
     * @param string[] $queries Queries.
     * @param array    $options max_sources etc.
     * @return array|WP_Error
     */
    public function search( array $queries, array $options = [] ) {
        $started = microtime( true );
        $queries = array_values( array_map( 'strval', $queries ) );
        $model   = (string) ( $this->config['model'] ?? '' );
        $mode    = (string) ( $this->config['mode'] ?? PressHub_AI_Web_Search::MODE_GEMINI );
        $timeout = max( 10, min( 600, (int) ( $this->config['timeout'] ?? 300 ) ) );
        $started_at = $started;

        try {
            $system = PressHub_AI_Prompt_Loader::load( 'research/search_system.txt' );
        } catch ( Throwable $t ) {
            $error = new WP_Error( 'missing_search_prompt', __( 'The web search instructions file is missing.', 'presshub-ai-editor' ) );
            $this->record( $started_at, $queries, $error, '', '', [], 0 );
            PressHub_AI_Web_Search::log_event( 'error', 'Web search prompt asset is missing', [
                'action'     => PressHub_AI_Web_Search::ACTION,
                'provider'   => 'gemini',
                'model'      => $model,
                'error_code' => $error->get_error_code(),
            ] );
            return $error;
        }
        $lines = [];
        foreach ( $queries as $i => $query ) {
            $lines[] = ( $i + 1 ) . '. ' . $query;
        }
        $context = class_exists( 'PressHub_AI_Web_Search' ) ? PressHub_AI_Web_Search::search_context_line( $options ) : '';
        $user = __( 'Research these queries and answer factually from the sources you find:', 'presshub-ai-editor' ) . "\n"
            . ( '' !== $context ? $context . "\n" : '' )
            . implode( "\n", $lines );

        $body = [
            'contents'        => [ [ 'role' => 'user', 'parts' => [ [ 'text' => $user ] ] ] ],
            'systemInstruction' => [ 'parts' => [ [ 'text' => $system ] ] ],
            'tools'           => [ [ 'google_search' => (object) [] ] ],
        ];
        $url     = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent';
        $headers = [
            'Content-Type'   => 'application/json',
            'x-goog-api-key' => (string) ( $this->config['api_key'] ?? '' ),
        ];

        $attempt   = 0;
        $last_err  = null;
        $http_code = 0;
        while ( $attempt < PressHub_AI_Web_Search::MAX_ATTEMPTS ) {
            $attempt++;
            $t0       = microtime( true );
            $response = wp_remote_post( $url, [
                'body'       => wp_json_encode( $body ),
                'timeout'    => $timeout,
                'redirection' => 0,
                'headers'    => $headers,
            ] );
            $duration_ms = (int) round( ( microtime( true ) - $t0 ) * 1000 );

            if ( is_wp_error( $response ) ) {
                $last_err = new WP_Error(
                    'gemini_search_transport_error',
                    __( 'The web search could not reach Google Gemini.', 'presshub-ai-editor' ),
                    [ 'http_code' => 0, 'error_body' => PressHub_AI_Web_Search::mask_text( $response->get_error_message() ) ]
                );
                PressHub_AI_Web_Search::log_event( 'error', 'Web search request failed to connect', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'gemini',
                    'model'       => $model,
                    'mode'        => $mode,
                    'http_code'   => 0,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'gemini', $model, 0, 0, $duration_ms, 'error', $last_err->get_error_message(), [
                    'operation'   => 'grounding',
                    'mode'        => $mode,
                    'provider_id' => (string) ( $this->config['provider_id'] ?? '' ),
                    'http_code'   => 0,
                    'attempt'     => $attempt,
                    'queries'     => $queries,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                break;
            }

            $http_code = (int) wp_remote_retrieve_response_code( $response );
            $raw_body  = (string) wp_remote_retrieve_body( $response );

            if ( $http_code < 200 || $http_code >= 300 ) {
                $last_err = PressHub_AI_Web_Search::http_error( 'gemini_search', $http_code, $raw_body );
                $retryable = in_array( $http_code, [ 408, 429 ], true ) || ( $http_code >= 500 && $http_code <= 599 );
                $meta = [
                    'operation'   => 'grounding',
                    'mode'        => $mode,
                    'provider_id' => (string) ( $this->config['provider_id'] ?? '' ),
                    'http_code'   => $http_code,
                    'attempt'     => $attempt,
                    'queries'     => $queries,
                    'error_code'  => $last_err->get_error_code(),
                    'error_body'  => (string) ( $last_err->get_error_data()['error_body'] ?? '' ),
                    'retryable'   => $retryable,
                ];
                PressHub_AI_Web_Search::log_event( $retryable && $attempt < PressHub_AI_Web_Search::MAX_ATTEMPTS ? 'warning' : 'error', 'Web search request failed', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'gemini',
                    'model'       => $model,
                    'mode'        => $mode,
                    'http_code'   => $http_code,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'gemini', $model, 0, 0, $duration_ms, 'error', $last_err->get_error_message(), $meta );
                if ( $retryable && $attempt < PressHub_AI_Web_Search::MAX_ATTEMPTS ) {
                    continue;
                }
                break;
            }

            $data = json_decode( $raw_body, true );
            if ( ! is_array( $data ) ) {
                $last_err = new WP_Error( 'gemini_search_bad_response', __( 'Google Gemini returned an unreadable answer.', 'presshub-ai-editor' ), [ 'http_code' => $http_code ] );
                PressHub_AI_Web_Search::log_event( 'error', 'Web search response was not JSON', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'gemini',
                    'model'       => $model,
                    'mode'        => $mode,
                    'http_code'   => $http_code,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'gemini', $model, 0, 0, $duration_ms, 'error', $last_err->get_error_message(), [
                    'operation'  => 'grounding',
                    'mode'       => $mode,
                    'provider_id' => (string) ( $this->config['provider_id'] ?? '' ),
                    'http_code'  => $http_code,
                    'attempt'    => $attempt,
                    'queries'    => $queries,
                    'error_code' => $last_err->get_error_code(),
                ] );
                break;
            }
            if ( ! empty( $data['promptFeedback']['blockReason'] ) ) {
                $last_err = new WP_Error( 'gemini_search_blocked', __( 'Google Gemini blocked the search request.', 'presshub-ai-editor' ), [ 'http_code' => $http_code ] );
                PressHub_AI_Web_Search::log_event( 'error', 'Web search was blocked', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'gemini',
                    'model'       => $model,
                    'mode'        => $mode,
                    'http_code'   => $http_code,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'gemini', $model, 0, 0, $duration_ms, 'error', $last_err->get_error_message(), [
                    'operation'  => 'grounding',
                    'mode'       => $mode,
                    'provider_id' => (string) ( $this->config['provider_id'] ?? '' ),
                    'http_code'  => $http_code,
                    'attempt'    => $attempt,
                    'queries'    => $queries,
                    'error_code' => $last_err->get_error_code(),
                ] );
                break;
            }
            $candidate = isset( $data['candidates'][0] ) && is_array( $data['candidates'][0] ) ? $data['candidates'][0] : null;
            if ( null === $candidate ) {
                $last_err = new WP_Error( 'gemini_search_bad_response', __( 'Google Gemini returned no answer.', 'presshub-ai-editor' ), [ 'http_code' => $http_code ] );
                PressHub_AI_Web_Search::log_event( 'error', 'Web search returned no candidate', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'gemini',
                    'model'       => $model,
                    'mode'        => $mode,
                    'http_code'   => $http_code,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'gemini', $model, 0, 0, $duration_ms, 'error', $last_err->get_error_message(), [
                    'operation'  => 'grounding',
                    'mode'       => $mode,
                    'provider_id' => (string) ( $this->config['provider_id'] ?? '' ),
                    'http_code'  => $http_code,
                    'attempt'    => $attempt,
                    'queries'    => $queries,
                    'error_code' => $last_err->get_error_code(),
                ] );
                break;
            }

            // Success: build the normalised result.
            $synthesis = '';
            $parts     = isset( $candidate['content']['parts'] ) && is_array( $candidate['content']['parts'] ) ? $candidate['content']['parts'] : [];
            foreach ( $parts as $part ) {
                if ( isset( $part['text'] ) && is_scalar( $part['text'] ) ) {
                    $synthesis .= (string) $part['text'];
                }
            }
            $synthesis = trim( $synthesis );
            $meta_g    = isset( $candidate['groundingMetadata'] ) && is_array( $candidate['groundingMetadata'] ) ? $candidate['groundingMetadata'] : [];

            $reported = [];
            if ( isset( $meta_g['webSearchQueries'] ) && is_array( $meta_g['webSearchQueries'] ) ) {
                foreach ( $meta_g['webSearchQueries'] as $q ) {
                    if ( is_scalar( $q ) && '' !== trim( (string) $q ) ) {
                        $reported[] = trim( (string) $q );
                    }
                }
            }
            $queries_run = $reported ? array_slice( $reported, 0, max( 1, count( $queries ) ) ) : $queries;

            // Snippets per grounding chunk from the grounding supports.
            $chunk_snippets = [];
            if ( isset( $meta_g['groundingSupports'] ) && is_array( $meta_g['groundingSupports'] ) ) {
                foreach ( $meta_g['groundingSupports'] as $support ) {
                    if ( ! is_array( $support ) ) {
                        continue;
                    }
                    $segment = $support['segment']['text'] ?? '';
                    $indices = isset( $support['groundingChunkIndices'] ) && is_array( $support['groundingChunkIndices'] ) ? $support['groundingChunkIndices'] : [];
                    if ( ! is_scalar( $segment ) || '' === trim( (string) $segment ) ) {
                        continue;
                    }
                    foreach ( $indices as $idx ) {
                        $idx = (int) $idx;
                        $chunk_snippets[ $idx ][] = trim( (string) $segment );
                    }
                }
            }

            $raw_sources = [];
            $unsafe      = [];
            $chunks      = isset( $meta_g['groundingChunks'] ) && is_array( $meta_g['groundingChunks'] ) ? $meta_g['groundingChunks'] : [];
            foreach ( $chunks as $index => $chunk ) {
                $web   = is_array( $chunk ) && isset( $chunk['web'] ) && is_array( $chunk['web'] ) ? $chunk['web'] : [];
                $uri   = isset( $web['uri'] ) && is_scalar( $web['uri'] ) ? trim( (string) $web['uri'] ) : '';
                $title = PressHub_AI_Web_Search::clean_text( isset( $web['title'] ) && is_scalar( $web['title'] ) ? (string) $web['title'] : '' );
                if ( '' === $uri ) {
                    continue;
                }
                $resolved = $this->resolve_source_url( $uri );
                if ( is_wp_error( $resolved ) ) {
                    $unsafe[] = [
                        'title'  => $title,
                        'url'    => $uri,
                        'reason' => 'unsafe_url',
                    ];
                    PressHub_AI_Web_Search::log_event( 'warning', 'Web search source dropped by the safe link check', [
                        'action'     => PressHub_AI_Web_Search::ACTION,
                        'provider'   => 'gemini',
                        'model'      => $model,
                        'mode'       => $mode,
                        'error_code' => $resolved->get_error_code(),
                    ] );
                    continue;
                }
                $snippet = isset( $chunk_snippets[ (int) $index ] ) ? implode( ' ', $chunk_snippets[ (int) $index ] ) : '';
                $raw_sources[] = [
                    'title'   => $title,
                    'url'     => $resolved,
                    'snippet' => PressHub_AI_Web_Search::clean_text( $snippet ),
                ];
            }

            $merged  = PressHub_AI_Web_Search::merge_sources( $raw_sources, (int) ( $options['max_sources'] ?? $this->config['max_sources'] ?? 6 ), false, empty( $options['defer_selection'] ) );
            $dropped = array_merge( $unsafe, $merged['dropped'] );

            if ( '' === $synthesis && empty( $merged['sources'] ) ) {
                $last_err = new WP_Error( 'gemini_search_bad_response', __( 'Google Gemini returned no answer and no usable sources.', 'presshub-ai-editor' ), [ 'http_code' => $http_code ] );
                PressHub_AI_Web_Search::log_event( 'error', 'Web search returned no answer or sources', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'gemini',
                    'model'       => $model,
                    'mode'        => $mode,
                    'http_code'   => $http_code,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'gemini', $model, 0, 0, $duration_ms, 'error', $last_err->get_error_message(), [
                    'operation'   => 'grounding',
                    'mode'        => $mode,
                    'provider_id' => (string) ( $this->config['provider_id'] ?? '' ),
                    'http_code'   => $http_code,
                    'attempt'     => $attempt,
                    'queries'     => $queries,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                break;
            }

            $usage_meta = isset( $data['usageMetadata'] ) && is_array( $data['usageMetadata'] ) ? $data['usageMetadata'] : [];
            $prompt_tokens     = (int) ( $usage_meta['promptTokenCount'] ?? 0 );
            $completion_tokens = (int) ( $usage_meta['candidatesTokenCount'] ?? 0 );
            $total_tokens      = (int) ( $usage_meta['totalTokenCount'] ?? ( $prompt_tokens + $completion_tokens ) );

            $result = [
                'synthesis'   => $synthesis,
                'sources'     => $merged['sources'],
                'queries_run' => $queries_run,
                'provider'    => PressHub_AI_Web_Search::MODE_GEMINI,
                'model'       => $model,
                'usage'       => [
                    'prompt_tokens'     => $prompt_tokens,
                    'completion_tokens' => $completion_tokens,
                    'total_tokens'      => $total_tokens,
                ],
                'dropped'     => $dropped,
            ];

            PressHub_AI_Web_Search::log_event( 'info', 'Web search completed', [
                'action'      => PressHub_AI_Web_Search::ACTION,
                'provider'    => 'gemini',
                'model'       => $model,
                'mode'        => $mode,
                'http_code'   => $http_code,
                'duration_ms' => $duration_ms,
                'attempt'     => $attempt,
                'queries'     => count( $queries ),
                'sources'     => count( $merged['sources'] ),
                'dropped'     => count( $dropped ),
                'tokens'      => $total_tokens,
            ] );
            $source_urls = array_column( $merged['sources'], 'url' );
            PressHub_AI_Web_Search::log_token( 'gemini', $model, $prompt_tokens, $completion_tokens, $duration_ms, 'success', '', [
                'operation'   => 'grounding',
                'mode'        => $mode,
                'provider_id' => (string) ( $this->config['provider_id'] ?? '' ),
                'http_code'   => $http_code,
                'attempt'     => $attempt,
                'queries'     => $queries,
                'queries_run' => $queries_run,
                'source_urls' => $source_urls,
                'sources'     => count( $merged['sources'] ),
            ] );
            $this->record( $started_at, $queries, null, $system, $user, $result, (int) round( ( microtime( true ) - $started ) * 1000 ), $attempt );
            return $result;
        }

        if ( null === $last_err ) {
            $last_err = new WP_Error( 'gemini_search_http_error', __( 'The web search failed.', 'presshub-ai-editor' ) );
        }
        $this->record( $started_at, $queries, $last_err, $system, $user, [], (int) round( ( microtime( true ) - $started ) * 1000 ), $attempt );
        return $last_err;
    }

    /** Resolve a grounding chunk URI: Google redirects through the safe fetcher, others validated. */
    private function resolve_source_url( string $uri ) {
        if ( self::is_google_redirect_url( $uri ) ) {
            return PressHub_AI_Research_Web_Fetch::resolve_redirect( $uri );
        }
        $valid = PressHub_AI_Research_Web_Fetch::validate_url( $uri );
        if ( is_wp_error( $valid ) ) {
            return $valid;
        }
        return trim( $uri );
    }

    /** Whether a grounding chunk URI is a Google grounding redirect address. */
    public static function is_google_redirect_url( string $uri ): bool {
        $parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $uri ) : parse_url( $uri ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback when WordPress is not loaded.
        if ( ! is_array( $parts ) ) {
            return false;
        }
        $host = strtolower( (string) ( $parts['host'] ?? '' ) );
        $path = (string) ( $parts['path'] ?? '' );
        if ( 'vertexaisearch.cloud.google.com' === $host ) {
            return true;
        }
        if ( false !== strpos( $path, '/grounding-api-redirect' ) ) {
            return true;
        }
        return (bool) preg_match( '/(^|\.)google\.[a-z.]+$/', $host ) && '/url' === $path;
    }

    /** Record one generation record for this search call (success or error). */
    private function record( float $started, array $queries, ?WP_Error $error, string $system, string $user, array $result, int $duration_ms, int $attempts = 1 ): void {
        if ( ! class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            return;
        }
        $config = PressHub_AI_Web_Search::generation_config( $this->config, [
            'attempts'      => $attempts,
            'sources_count' => count( $result['sources'] ?? [] ),
            'queries_run'   => $result['queries_run'] ?? [],
        ] );
        $response_text = $error ? '' : (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        PressHub_AI_Generation_Recorder::record( [
            'kind'          => PressHub_AI_Web_Search::ACTION,
            'status'        => $error ? 'error' : 'success',
            'error_message' => $error ? PressHub_AI_Web_Search::mask_text( $error->get_error_message() ) : '',
            'config'        => $config,
            'inputs'        => [ 'queries' => $queries ],
            'system_prompt' => $system,
            'user_prompt'   => $user,
            'response_text' => $response_text,
            'usage'         => $error ? [] : ( $result['usage'] ?? [] ),
            'duration_ms'   => max( 0, $duration_ms ),
        ] );
    }
}
