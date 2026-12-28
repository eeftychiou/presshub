<?php
/**
 * DeepSeek Web Tools adapter for Daily News Research Articles (#452 / #411 D6).
 *
 * One Chat Completions call per language/localization group (#554 slice 2) on
 * deepseek-flash with the server-side
 * deepseek_web_search and deepseek_read_url tools and thinking enabled: the
 * model searches the web and opens pages itself inside the model call. The
 * adapter normalises the returned sources (search `sources` and opened `page`
 * entries), checks every URL with the safe-fetch guard, matches Chat
 * Completions `annotations[].url_citation` citations against those returned
 * sources (unmatched or unsafe citations are dropped and recorded), caps
 * sources through the shared merger, and records the verbatim prompt and
 * response in a generation record. Server-side searches and fetches are not
 * billed per request; the deepseek-flash token use is priced as a text call
 * because the token-log row carries operation `web_tools`.
 *
 * @package PressHub_AI_Editor
 * @since 2.131.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Search_DeepSeek_Tools implements PressHub_AI_Web_Search_Provider {

    const CHAT_URL = 'https://api.deepseek.com/chat/completions';

    /** @var array Resolved provider configuration. */
    private array $config;

    public function __construct( array $config ) {
        $this->config = $config;
    }

    /**
     * Run one DeepSeek Web Tools Chat Completions request for the topic.
     *
     * @param string[] $queries Queries already capped by the facade.
     * @param array    $options max_sources etc.
     * @return array|WP_Error Normalised result or an error.
     */
    public function search( array $queries, array $options = [] ) {
        $started = microtime( true );
        $queries = array_values( array_map( 'strval', $queries ) );
        $model   = trim( (string) ( $this->config['model'] ?? '' ) );
        $mode    = PressHub_AI_Web_Search::MODE_DEEPSEEK_TOOLS;
        $timeout = max( 10, min( 600, (int) ( $this->config['timeout'] ?? 300 ) ) );

        if ( PressHub_AI_Web_Search::DEEPSEEK_WEB_TOOLS_MODEL !== $model ) {
            $error = new WP_Error(
                'search_model_not_web_tools',
                sprintf(
                    /* translators: %s: required model name */
                    __( 'DeepSeek Web Tools needs the %s model for Web research.', 'presshub-ai-editor' ),
                    PressHub_AI_Web_Search::DEEPSEEK_WEB_TOOLS_MODEL
                ),
                [ 'mode' => $mode, 'model' => $model, 'required_model' => PressHub_AI_Web_Search::DEEPSEEK_WEB_TOOLS_MODEL ]
            );
            PressHub_AI_Web_Search::log_event( 'error', 'DeepSeek Web Tools stopped: wrong model', [
                'action'     => PressHub_AI_Web_Search::ACTION,
                'provider'   => 'deepseek',
                'model'      => $model,
                'mode'       => $mode,
                'error_code' => $error->get_error_code(),
            ] );
            $this->record( $started, $queries, $error, '', '', '', [], 0 );
            return $error;
        }

        try {
            $system = PressHub_AI_Prompt_Loader::load( 'research/search_system.txt' );
        } catch ( \Throwable $t ) {
            $error = new WP_Error( 'missing_search_prompt', __( 'The web search instructions file is missing.', 'presshub-ai-editor' ) );
            PressHub_AI_Web_Search::log_event( 'error', 'Web search prompt asset is missing', [
                'action'     => PressHub_AI_Web_Search::ACTION,
                'provider'   => 'deepseek',
                'model'      => $model,
                'mode'       => $mode,
                'error_code' => $error->get_error_code(),
            ] );
            $this->record( $started, $queries, $error, '', '', '', [], 0 );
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
            'model'    => $model,
            'thinking' => [ 'type' => 'enabled' ],
            'tools'    => [
                [ 'type' => 'deepseek_web_search' ],
                [ 'type' => 'deepseek_read_url' ],
            ],
            'messages' => [
                [ 'role' => 'system', 'content' => $system ],
                [ 'role' => 'user', 'content' => $user ],
            ],
        ];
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
            $response = wp_remote_post( self::CHAT_URL, [
                'body'        => wp_json_encode( $body ),
                'timeout'     => $timeout,
                'redirection' => 0,
                'headers'     => $headers,
            ] );
            $duration_ms = (int) round( ( microtime( true ) - $t0 ) * 1000 );
            $meta        = [
                'operation'   => 'web_tools',
                'mode'        => $mode,
                'provider_id' => (string) ( $this->config['provider_id'] ?? '' ),
                'http_code'   => 0,
                'attempt'     => $attempt,
                'queries'     => $queries,
            ];

            if ( is_wp_error( $response ) ) {
                $last_err = new WP_Error(
                    'deepseek_tools_transport_error',
                    __( 'The web search could not reach DeepSeek Web Tools.', 'presshub-ai-editor' ),
                    [ 'operation' => 'web_tools', 'http_code' => 0, 'error_body' => PressHub_AI_Web_Search::mask_text( $response->get_error_message() ) ]
                );
                $meta['error_code'] = $last_err->get_error_code();
                PressHub_AI_Web_Search::log_event( 'error', 'DeepSeek Web Tools request failed to connect', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'deepseek',
                    'model'       => $model,
                    'mode'        => $mode,
                    'http_code'   => 0,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'deepseek', $model, 0, 0, $duration_ms, 'error', $last_err->get_error_message(), $meta );
                break;
            }

            $http_code = (int) wp_remote_retrieve_response_code( $response );
            $raw_body  = (string) wp_remote_retrieve_body( $response );
            $meta['http_code'] = $http_code;

            if ( $http_code < 200 || $http_code >= 300 ) {
                $last_err  = PressHub_AI_Web_Search::http_error( 'deepseek_tools', $http_code, $raw_body );
                $retryable = in_array( $http_code, [ 408, 429 ], true ) || ( $http_code >= 500 && $http_code <= 599 );
                $meta['error_code'] = $last_err->get_error_code();
                $meta['error_body'] = (string) ( $last_err->get_error_data()['error_body'] ?? '' );
                $meta['retryable']  = $retryable;
                PressHub_AI_Web_Search::log_event( $retryable && $attempt < PressHub_AI_Web_Search::MAX_ATTEMPTS ? 'warning' : 'error', 'DeepSeek Web Tools request failed', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'deepseek',
                    'model'       => $model,
                    'mode'        => $mode,
                    'http_code'   => $http_code,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'deepseek', $model, 0, 0, $duration_ms, 'error', $last_err->get_error_message(), $meta );
                if ( $retryable && $attempt < PressHub_AI_Web_Search::MAX_ATTEMPTS ) {
                    continue;
                }
                break;
            }

            $data = json_decode( $raw_body, true );
            if ( ! is_array( $data ) ) {
                $last_err = new WP_Error( 'deepseek_tools_bad_response', __( 'DeepSeek Web Tools returned an unreadable answer.', 'presshub-ai-editor' ), [ 'operation' => 'web_tools', 'http_code' => $http_code ] );
                $meta['error_code'] = $last_err->get_error_code();
                PressHub_AI_Web_Search::log_event( 'error', 'DeepSeek Web Tools response was not JSON', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'deepseek',
                    'model'       => $model,
                    'mode'        => $mode,
                    'http_code'   => $http_code,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'deepseek', $model, 0, 0, $duration_ms, 'error', $last_err->get_error_message(), $meta );
                break;
            }
            if ( isset( $data['error'] ) && is_array( $data['error'] ) && ! isset( $data['choices'] ) ) {
                $detail  = PressHub_AI_Web_Search::provider_error_message( $raw_body );
                $last_err = new WP_Error(
                    'deepseek_tools_generation_error',
                    trim( __( 'DeepSeek Web Tools failed to generate an answer.', 'presshub-ai-editor' ) . ' ' . $detail ),
                    [ 'operation' => 'web_tools', 'http_code' => $http_code ]
                );
                $meta['error_code'] = $last_err->get_error_code();
                PressHub_AI_Web_Search::log_event( 'error', 'DeepSeek Web Tools generation failed', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'deepseek',
                    'model'       => $model,
                    'mode'        => $mode,
                    'http_code'   => $http_code,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'deepseek', $model, 0, 0, $duration_ms, 'error', $last_err->get_error_message(), $meta );
                break;
            }
            $choice = isset( $data['choices'][0] ) && is_array( $data['choices'][0] ) ? $data['choices'][0] : null;
            if ( null === $choice ) {
                $last_err = new WP_Error( 'deepseek_tools_bad_response', __( 'DeepSeek Web Tools returned no answer.', 'presshub-ai-editor' ), [ 'operation' => 'web_tools', 'http_code' => $http_code ] );
                $meta['error_code'] = $last_err->get_error_code();
                PressHub_AI_Web_Search::log_event( 'error', 'DeepSeek Web Tools returned no choice', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'deepseek',
                    'model'       => $model,
                    'mode'        => $mode,
                    'http_code'   => $http_code,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'deepseek', $model, 0, 0, $duration_ms, 'error', $last_err->get_error_message(), $meta );
                break;
            }
            if ( 'content_filter' === (string) ( $choice['finish_reason'] ?? '' ) ) {
                $last_err = new WP_Error( 'deepseek_tools_content_filtered', __( 'DeepSeek Web Tools refused the answer on content review.', 'presshub-ai-editor' ), [ 'operation' => 'web_tools', 'http_code' => $http_code ] );
                $meta['error_code'] = $last_err->get_error_code();
                PressHub_AI_Web_Search::log_event( 'error', 'DeepSeek Web Tools answer was blocked by content review', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'deepseek',
                    'model'       => $model,
                    'mode'        => $mode,
                    'http_code'   => $http_code,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'deepseek', $model, 0, 0, $duration_ms, 'error', $last_err->get_error_message(), $meta );
                break;
            }

            $parsed = $this->parse_success( $data, $queries, $options );
            if ( '' === $parsed['synthesis'] && empty( $parsed['sources'] ) ) {
                $last_err = new WP_Error( 'deepseek_tools_bad_response', __( 'DeepSeek Web Tools returned no answer and no usable sources.', 'presshub-ai-editor' ), [ 'operation' => 'web_tools', 'http_code' => $http_code ] );
                $meta['error_code'] = $last_err->get_error_code();
                PressHub_AI_Web_Search::log_event( 'error', 'DeepSeek Web Tools returned no answer or sources', [
                    'action'      => PressHub_AI_Web_Search::ACTION,
                    'provider'    => 'deepseek',
                    'model'       => $model,
                    'mode'        => $mode,
                    'http_code'   => $http_code,
                    'duration_ms' => $duration_ms,
                    'attempt'     => $attempt,
                    'error_code'  => $last_err->get_error_code(),
                ] );
                PressHub_AI_Web_Search::log_token( 'deepseek', $model, 0, 0, $duration_ms, 'error', $last_err->get_error_message(), $meta );
                break;
            }

            $usage   = $parsed['usage'];
            $result  = [
                'synthesis'   => $parsed['synthesis'],
                'sources'     => $parsed['sources'],
                'queries_run' => $parsed['queries_run'],
                'provider'    => $mode,
                'model'       => $model,
                'usage'       => $usage,
                'dropped'     => $parsed['dropped'],
            ];
            $source_urls = array_column( $result['sources'], 'url' );
            $meta['queries_run']     = $result['queries_run'];
            $meta['source_urls']     = $source_urls;
            $meta['sources']         = count( $result['sources'] );
            $meta['dropped']         = count( $result['dropped'] );
            $meta['cached_tokens']   = (int) ( $usage['cached_tokens'] ?? 0 );
            $meta['server_tool_use'] = (array) ( $usage['server_tool_use'] ?? [] );
            PressHub_AI_Web_Search::log_event( 'info', 'DeepSeek Web Tools search completed', [
                'action'      => PressHub_AI_Web_Search::ACTION,
                'provider'    => 'deepseek',
                'model'       => $model,
                'mode'        => $mode,
                'http_code'   => $http_code,
                'duration_ms' => $duration_ms,
                'attempt'     => $attempt,
                'queries'     => count( $result['queries_run'] ),
                'sources'     => count( $result['sources'] ),
                'dropped'     => count( $result['dropped'] ),
                'tokens'      => (int) ( $usage['total_tokens'] ?? 0 ),
                'searches'    => (int) ( $usage['server_tool_use']['tool_search'] ?? 0 ),
                'fetches'     => (int) ( $usage['server_tool_use']['tool_fetch'] ?? 0 ),
            ] );
            PressHub_AI_Web_Search::log_token(
                'deepseek',
                $model,
                (int) ( $usage['prompt_tokens'] ?? 0 ),
                (int) ( $usage['completion_tokens'] ?? 0 ),
                $duration_ms,
                'success',
                '',
                $meta
            );
            $this->record( $started, $queries, null, $system, $user, $raw_body, $result, (int) round( ( microtime( true ) - $started ) * 1000 ), $attempt );
            return $result;
        }

        if ( null === $last_err ) {
            $last_err = new WP_Error( 'deepseek_tools_http_error', __( 'The DeepSeek Web Tools request failed.', 'presshub-ai-editor' ), [ 'operation' => 'web_tools', 'http_code' => $http_code ] );
        }
        $this->record( $started, $queries, $last_err, $system, $user, '', [], (int) round( ( microtime( true ) - $started ) * 1000 ), $attempt );
        return $last_err;
    }

    /**
     * Normalise the Chat Completions answer: sources/pages, safe links,
     * citations, drops and token/tool usage.
     *
     * @param array $data    Decoded response body.
     * @param array $queries Supplied queries (fallback for queries_run).
     * @param array $options Adapter options.
     * @return array
     */
    private function parse_success( array $data, array $queries, array $options ): array {
        $message = isset( $data['choices'][0]['message'] ) && is_array( $data['choices'][0]['message'] ) ? $data['choices'][0]['message'] : [];
        $content = isset( $message['content'] ) && is_scalar( $message['content'] ) ? trim( (string) $message['content'] ) : '';

        $raw_sources = [];
        $dropped     = [];
        $seen_drops  = [];
        $queries_run = [];
        $url_checks  = [];
        $seen_urls   = [];
        $unsafe_logged = [];

        $note_drop = static function ( array $source, string $reason ) use ( &$dropped, &$seen_drops ): void {
            $url = (string) ( $source['url'] ?? '' );
            $key = $url . '|' . $reason;
            if ( isset( $seen_drops[ $key ] ) ) {
                return;
            }
            $seen_drops[ $key ] = true;
            $dropped[]          = PressHub_AI_Web_Search::dropped_entry( $source, $reason );
        };
        $safe_url = static function ( string $url ) use ( &$url_checks, &$seen_urls ): bool {
            if ( '' === $url ) {
                return false;
            }
            if ( isset( $seen_urls[ $url ] ) ) {
                return true;
            }
            if ( ! isset( $url_checks[ $url ] ) ) {
                $url_checks[ $url ] = PressHub_AI_Research_Web_Fetch::validate_url( $url );
            }
            $valid = $url_checks[ $url ];
            if ( is_wp_error( $valid ) ) {
                return false;
            }
            $seen_urls[ $url ] = true;
            return true;
        };
        $parse_source = static function ( array $item, string $title_field = 'title', string $snippet_field = 'snippet', string $date_fields = 'published_at' ) : array {
            $url     = isset( $item['url'] ) && is_scalar( $item['url'] ) ? trim( (string) $item['url'] ) : '';
            $title   = isset( $item[ $title_field ] ) && is_scalar( $item[ $title_field ] ) ? PressHub_AI_Web_Search::clean_text( (string) $item[ $title_field ] ) : '';
            $snippet = isset( $item[ $snippet_field ] ) && is_scalar( $item[ $snippet_field ] ) ? PressHub_AI_Web_Search::clean_text( (string) $item[ $snippet_field ] ) : '';
            $date    = '';
            foreach ( array_filter( array_map( 'trim', explode( ',', $date_fields ) ) ) as $field ) {
                if ( '' === $date && isset( $item[ $field ] ) && is_scalar( $item[ $field ] ) ) {
                    $date = self::normalize_date( (string) $item[ $field ] );
                }
            }
            $source = [ 'title' => $title, 'url' => $url, 'snippet' => $snippet ];
            if ( '' !== $date ) {
                $source['date'] = $date;
            }
            return $source;
        };

        $input_langs = isset( $options['query_languages'] ) && is_array( $options['query_languages'] ) ? array_values( $options['query_languages'] ) : [];
        $lang_by_query = [];
        foreach ( $queries as $qi => $q ) {
            if ( isset( $input_langs[ $qi ] ) && is_scalar( $input_langs[ $qi ] ) && '' !== trim( (string) $input_langs[ $qi ] ) ) {
                $lang_by_query[ trim( (string) $q ) ] = sanitize_key( trim( (string) $input_langs[ $qi ] ) );
            }
        }
        $steps = isset( $message['server_tool_calls'] ) && is_array( $message['server_tool_calls'] ) ? $message['server_tool_calls'] : [];
        foreach ( $steps as $step ) {
            if ( ! is_array( $step ) || ! isset( $step['calls'] ) || ! is_array( $step['calls'] ) ) {
                continue;
            }
            foreach ( $step['calls'] as $call ) {
                if ( ! is_array( $call ) ) {
                    continue;
                }
                $action = isset( $call['action'] ) && is_array( $call['action'] ) ? $call['action'] : [];
                $call_lang = '';
                if ( 'search' === (string) ( $action['type'] ?? '' ) && isset( $action['queries'] ) && is_array( $action['queries'] ) ) {
                    foreach ( $action['queries'] as $q ) {
                        if ( is_scalar( $q ) && '' !== trim( (string) $q ) ) {
                            $q = trim( (string) $q );
                            if ( '' === $call_lang && isset( $lang_by_query[ $q ] ) ) {
                                $call_lang = $lang_by_query[ $q ];
                            }
                            if ( ! in_array( $q, $queries_run, true ) ) {
                                $queries_run[] = $q;
                            }
                        }
                    }
                }
                if ( isset( $call['sources'] ) && is_array( $call['sources'] ) ) {
                    foreach ( $call['sources'] as $item ) {
                        if ( ! is_array( $item ) ) {
                            continue;
                        }
                        $source = $parse_source( $item, 'title', 'snippet', 'published_at,page_age' );
                        if ( '' === $source['url'] ) {
                            continue;
                        }
                        if ( ! $safe_url( $source['url'] ) ) {
                            $note_drop( $source, 'unsafe_url' );
                            if ( ! isset( $unsafe_logged[ $source['url'] ] ) ) {
                                $unsafe_logged[ $source['url'] ] = true;
                                PressHub_AI_Web_Search::log_event( 'warning', 'Web search source dropped by the safe link check', [
                                    'action'     => PressHub_AI_Web_Search::ACTION,
                                    'provider'   => 'deepseek',
                                    'model'      => (string) ( $this->config['model'] ?? '' ),
                                    'mode'       => PressHub_AI_Web_Search::MODE_DEEPSEEK_TOOLS,
                                    'error_code' => 'unsafe_url',
                                ] );
                            }
                            continue;
                        }
                        if ( '' !== $call_lang ) {
                            $source['language'] = $call_lang;
                        }
                        $raw_sources[] = $source;
                    }
                }
                if ( isset( $call['page'] ) && is_array( $call['page'] ) ) {
                    $page = $parse_source( $call['page'], 'title', 'snippet', 'published_at' );
                    if ( '' !== $page['url'] ) {
                        if ( ! $safe_url( $page['url'] ) ) {
                            $note_drop( $page, 'unsafe_url' );
                            if ( ! isset( $unsafe_logged[ $page['url'] ] ) ) {
                                $unsafe_logged[ $page['url'] ] = true;
                                PressHub_AI_Web_Search::log_event( 'warning', 'Web search page dropped by the safe link check', [
                                    'action'     => PressHub_AI_Web_Search::ACTION,
                                    'provider'   => 'deepseek',
                                    'model'      => (string) ( $this->config['model'] ?? '' ),
                                    'mode'       => PressHub_AI_Web_Search::MODE_DEEPSEEK_TOOLS,
                                    'error_code' => 'unsafe_url',
                                ] );
                            }
                        } else {
                            $raw_sources[] = $page;
                        }
                    }
                }
            }
        }

        // Keep cited returned sources ahead of uncited ones when the source
        // limit cuts the list, so a citation to a returned source is not lost
        // because an uncited result took the last slot.
        $cited_keys = [];
        $annotations = isset( $message['annotations'] ) && is_array( $message['annotations'] ) ? $message['annotations'] : [];
        foreach ( $annotations as $annotation ) {
            if ( is_array( $annotation ) && 'url_citation' === (string) ( $annotation['type'] ?? '' ) ) {
                $cite_url = isset( $annotation['url_citation']['url'] ) && is_scalar( $annotation['url_citation']['url'] ) ? trim( (string) $annotation['url_citation']['url'] ) : '';
                if ( '' !== $cite_url ) {
                    $cited_keys[ PressHub_AI_Web_Search::source_key( $cite_url ) ] = true;
                }
            }
        }
        if ( ! empty( $cited_keys ) ) {
            $cited_sources   = [];
            $uncited_sources = [];
            foreach ( $raw_sources as $raw_source ) {
                if ( isset( $cited_keys[ PressHub_AI_Web_Search::source_key( (string) $raw_source['url'] ) ] ) ) {
                    $cited_sources[] = $raw_source;
                } else {
                    $uncited_sources[] = $raw_source;
                }
            }
            $raw_sources = array_merge( $cited_sources, $uncited_sources );
        }

        $max_sources = max( 2, min( 12, (int) ( $options['max_sources'] ?? $this->config['max_sources'] ?? 6 ) ) );
        $merged      = PressHub_AI_Web_Search::merge_sources( $raw_sources, $max_sources, false, empty( $options['defer_selection'] ) );
        $sources     = $merged['sources'];
        foreach ( $merged['dropped'] as $drop ) {
            $note_drop( [ 'title' => (string) ( $drop['title'] ?? '' ), 'url' => (string) ( $drop['url'] ?? '' ) ], (string) ( $drop['reason'] ?? 'max_sources' ) );
        }

        // Citations: every cited URL is safe-checked and must match a kept
        // returned source; unmatched or unsafe citations are dropped and recorded.
        $source_keys = [];
        foreach ( $sources as $source ) {
            $source_keys[ PressHub_AI_Web_Search::source_key( (string) $source['url'] ) ] = true;
        }
        $annotations = isset( $message['annotations'] ) && is_array( $message['annotations'] ) ? $message['annotations'] : [];
        foreach ( $annotations as $annotation ) {
            if ( ! is_array( $annotation ) || 'url_citation' !== (string) ( $annotation['type'] ?? '' ) ) {
                continue;
            }
            $citation = isset( $annotation['url_citation'] ) && is_array( $annotation['url_citation'] ) ? $annotation['url_citation'] : [];
            $url      = isset( $citation['url'] ) && is_scalar( $citation['url'] ) ? trim( (string) $citation['url'] ) : '';
            if ( '' === $url ) {
                continue;
            }
            if ( isset( $source_keys[ PressHub_AI_Web_Search::source_key( $url ) ] ) ) {
                continue;
            }
            $title = isset( $citation['title'] ) && is_scalar( $citation['title'] ) ? PressHub_AI_Web_Search::clean_text( (string) $citation['title'] ) : '';
            if ( ! $safe_url( $url ) ) {
                $note_drop( [ 'title' => $title, 'url' => $url ], 'unsafe_url' );
                if ( ! isset( $unsafe_logged[ $url ] ) ) {
                    $unsafe_logged[ $url ] = true;
                    PressHub_AI_Web_Search::log_event( 'warning', 'Web search citation dropped by the safe link check', [
                        'action'     => PressHub_AI_Web_Search::ACTION,
                        'provider'   => 'deepseek',
                        'model'      => (string) ( $this->config['model'] ?? '' ),
                        'mode'       => PressHub_AI_Web_Search::MODE_DEEPSEEK_TOOLS,
                        'error_code' => 'unsafe_url',
                    ] );
                }
                continue;
            }
            $note_drop( [ 'title' => $title, 'url' => $url ], 'citation_not_in_sources' );
            PressHub_AI_Web_Search::log_event( 'info', 'Web search citation was not in the returned sources and was dropped', [
                'action'   => PressHub_AI_Web_Search::ACTION,
                'provider' => 'deepseek',
                'model'    => (string) ( $this->config['model'] ?? '' ),
                'mode'     => PressHub_AI_Web_Search::MODE_DEEPSEEK_TOOLS,
                'reason'   => 'citation_not_in_sources',
            ] );
        }

        $raw_usage  = isset( $data['usage'] ) && is_array( $data['usage'] ) ? $data['usage'] : [];
        $prompt     = max( 0, (int) ( $raw_usage['prompt_tokens'] ?? ( $raw_usage['input_tokens'] ?? 0 ) ) );
        $completion = max( 0, (int) ( $raw_usage['completion_tokens'] ?? ( $raw_usage['output_tokens'] ?? 0 ) ) );
        $total      = max( 0, (int) ( $raw_usage['total_tokens'] ?? ( $prompt + $completion ) ) );
        $cached     = max( 0, (int) ( $raw_usage['prompt_cache_hit_tokens'] ?? ( $raw_usage['prompt_tokens_details']['cached_tokens'] ?? ( $raw_usage['cache_read_input_tokens'] ?? 0 ) ) ) );
        $usage_tools = isset( $raw_usage['server_tool_use'] ) && is_array( $raw_usage['server_tool_use'] ) ? $raw_usage['server_tool_use'] : [];
        $tool_use = [
            'tool_search'      => max( 0, (int) ( $usage_tools['tool_search'] ?? ( $usage_tools['web_search_requests'] ?? 0 ) ) ),
            'tool_fetch'       => max( 0, (int) ( $usage_tools['tool_fetch'] ?? ( $usage_tools['web_fetch_requests'] ?? 0 ) ) ),
            'tool_image_search' => max( 0, (int) ( $usage_tools['tool_image_search'] ?? 0 ) ),
        ];
        if ( empty( $usage_tools ) ) {
            foreach ( $steps as $step ) {
                foreach ( (array) ( $step['calls'] ?? [] ) as $call ) {
                    if ( ! is_array( $call ) ) {
                        continue;
                    }
                    $type = (string) ( $call['action']['type'] ?? '' );
                    if ( 'search' === $type ) {
                        $tool_use['tool_search']++;
                    } elseif ( in_array( $type, [ 'open_page', 'read_link', 'find_in_page' ], true ) ) {
                        $tool_use['tool_fetch']++;
                    }
                }
            }
        }

        return [
            'synthesis'   => $content,
            'sources'     => $sources,
            'queries_run' => $queries_run ?: $queries,
            'dropped'     => $dropped,
            'usage'       => [
                'prompt_tokens'     => $prompt,
                'completion_tokens' => $completion,
                'total_tokens'      => $total,
                'cached_tokens'     => $cached,
                'server_tool_use'   => $tool_use,
            ],
        ];
    }

    /** Normalise a publication date to YYYY-MM-DD when it starts with one. */
    private static function normalize_date( string $value ): string {
        $value = trim( $value );
        if ( preg_match( '/^(\d{4}-\d{2}-\d{2})/', $value, $m ) ) {
            return $m[1];
        }
        return $value;
    }

    /**
     * Record one generation record for this search call (success or error).
     * Success stores the verbatim prompt and the raw provider response.
     */
    private function record( float $started, array $queries, ?WP_Error $error, string $system, string $user, string $raw_response, array $result, int $duration_ms, int $attempts = 0 ): void {
        if ( ! class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            return;
        }
        $config = PressHub_AI_Web_Search::generation_config( $this->config, [
            'attempts'      => max( 1, $attempts ),
            'sources_count' => count( $result['sources'] ?? [] ),
            'queries_run'   => $result['queries_run'] ?? [],
        ] );
        PressHub_AI_Generation_Recorder::record( [
            'kind'          => PressHub_AI_Web_Search::ACTION,
            'status'        => $error ? 'error' : 'success',
            'error_message' => $error ? PressHub_AI_Web_Search::mask_text( $error->get_error_message() ) : '',
            'config'        => $config,
            'inputs'        => [ 'queries' => $queries ],
            'system_prompt' => $system,
            'user_prompt'   => $user,
            'response_text' => $error ? '' : $raw_response,
            'usage'         => $error ? [] : ( $result['usage'] ?? [] ),
            'duration_ms'   => max( 0, $duration_ms ),
        ] );
    }
}
