<?php
/**
 * Web search facade for Daily News Research Articles (#411, Slice 1).
 *
 * The facade reads the search settings, resolves the Web research model row
 * and key, caps the queries, calls the chosen provider adapter and returns
 * one normalised result:
 *
 *   array{
 *     synthesis?: string,
 *     sources: array<int,array{title:string,url:string,snippet:string,content?:string,score?:float,date?:string,authority?:int}>,
 *     queries_run: string[],
 *     provider: string,
 *     model: string,
 *     usage: array,
 *     dropped: array<int,array{title:string,url:string,score?:float,reason:string}>
 *   }
 *
 * The `dropped` list records every source removed by a limit (low relevance,
 * source cap) or by the safe-fetch guard, so a cut is never silent.
 *
 * Missing or mismatched providers and missing keys fail loudly with a
 * WP_Error; there is no silent fallback to another provider or model.
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-research-web-fetch.php';

interface PressHub_AI_Web_Search_Provider {
    /**
     * Run the provider for a list of queries.
     *
     * @param string[] $queries Queries, already capped by the facade.
     * @param array    $options max_sources, fetch_top.
     * @return array|WP_Error Normalised result or an error.
     */
    public function search( array $queries, array $options = [] );
}

class PressHub_AI_Web_Search {

    const MODE_GEMINI       = 'gemini_search';
    const MODE_DEEPSEEK_API = 'deepseek_search_api';
    const MODE_DEEPSEEK_TOOLS = 'deepseek_web_tools';

    /** The model DeepSeek Web Tools requires (deepseek-flash). */
    const DEEPSEEK_WEB_TOOLS_MODEL = 'deepseek-flash';

    /** Token log action and generation record action. */
    const ACTION = 'research_web_search';

    /** DeepSeek Search accepts queries up to 10,000 characters (not 128). */
    const MAX_QUERY_CHARS = 10000;

    /** One immediate retry for temporary 408/429/5xx errors. */
    const MAX_ATTEMPTS = 2;

    /** Low relevance cutoff for DeepSeek results (1.5+ is DeepSeek's high-quality band). */
    const LOW_SCORE = 1.5;

    /**
     * Run a web search for a topic.
     *
     * @param string[] $queries Search queries.
     * @param array    $options Optional overrides: max_queries, max_sources, fetch_top.
     * @return array|WP_Error Normalised result or an error.
     */
    public static function search( array $queries, array $options = [] ) {
        $mode        = PressHub_AI_Settings_Storage::get_research_search_mode();
        $max_queries = isset( $options['max_queries'] ) ? max( 1, min( 6, (int) $options['max_queries'] ) ) : PressHub_AI_Settings_Storage::get_research_max_queries_per_topic();
        $max_sources = isset( $options['max_sources'] ) ? max( 2, min( 12, (int) $options['max_sources'] ) ) : PressHub_AI_Settings_Storage::get_research_max_sources_per_topic();
        $fetch_top   = isset( $options['fetch_top'] ) ? max( 0, min( 5, (int) $options['fetch_top'] ) ) : PressHub_AI_Settings_Storage::get_research_deepseek_fetch_top();

        $supplied = [];
        foreach ( $queries as $query ) {
            if ( is_scalar( $query ) ) {
                $query = trim( (string) $query );
                if ( '' !== $query ) {
                    $supplied[] = $query;
                }
            }
        }
        $supplied = array_values( array_unique( $supplied ) );
        if ( empty( $supplied ) ) {
            return new WP_Error( 'no_search_queries', __( 'No search query was given.', 'presshub-ai-editor' ) );
        }
        $send = array_slice( $supplied, 0, $max_queries );
        if ( count( $send ) < count( $supplied ) ) {
            self::log_event( 'info', 'Web search queries clipped to the per-topic limit', [
                'action'      => self::ACTION,
                'mode'        => $mode,
                'supplied'    => count( $supplied ),
                'kept'        => count( $send ),
                'limit'       => $max_queries,
                'reason'      => 'query_cap',
            ] );
        }
        $clamped = [];
        foreach ( $send as $query ) {
            $clean = self::clamp_query( $query );
            if ( $clean !== $query ) {
                self::log_event( 'info', 'Web search query clipped to 10,000 characters', [
                    'action'         => self::ACTION,
                    'mode'           => $mode,
                    'original_chars' => function_exists( 'mb_strlen' ) ? mb_strlen( $query ) : strlen( $query ),
                    'limit'          => self::MAX_QUERY_CHARS,
                    'reason'         => 'query_length',
                ] );
            }
            $clamped[] = $clean;
        }

        $config = self::resolve_provider_config( $mode );
        if ( is_wp_error( $config ) ) {
            self::dispatch_error( $mode, $clamped, $config );
            return $config;
        }
        $config['max_sources'] = $max_sources;
        $config['fetch_top']   = $fetch_top;

        if ( self::MODE_GEMINI === $mode ) {
            $provider = new PressHub_AI_Search_Gemini( $config );
        } elseif ( self::MODE_DEEPSEEK_TOOLS === $mode ) {
            $provider = new PressHub_AI_Search_DeepSeek_Tools( $config );
        } else {
            $provider = new PressHub_AI_Search_DeepSeek_API( $config );
        }

        $result = $provider->search( $clamped, [ 'max_sources' => $max_sources, 'fetch_top' => $fetch_top ] );
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        if ( ! is_array( $result ) ) {
            return new WP_Error( 'search_bad_result', __( 'The web search provider returned an unusable result.', 'presshub-ai-editor' ) );
        }
        $result['provider']    = (string) ( $result['provider'] ?? $mode );
        $result['model']       = (string) ( $result['model'] ?? '' );
        $result['sources']     = isset( $result['sources'] ) && is_array( $result['sources'] ) ? array_values( $result['sources'] ) : [];
        $result['queries_run'] = isset( $result['queries_run'] ) && is_array( $result['queries_run'] ) ? array_values( $result['queries_run'] ) : $clamped;
        $result['usage']       = isset( $result['usage'] ) && is_array( $result['usage'] ) ? $result['usage'] : [];
        $result['dropped']     = isset( $result['dropped'] ) && is_array( $result['dropped'] ) ? array_values( $result['dropped'] ) : [];
        return $result;
    }

    /**
     * Resolve the Web research provider configuration for a mode and check
     * that provider type and key are present. Fails loudly, never falls back.
     *
     * @param string $mode Search mode.
     * @return array|WP_Error
     */
    public static function resolve_provider_config( string $mode ) {
        if ( ! in_array( $mode, [ self::MODE_GEMINI, self::MODE_DEEPSEEK_API, self::MODE_DEEPSEEK_TOOLS ], true ) ) {
            return new WP_Error( 'unsupported_search_mode', __( 'That web search provider is not available.', 'presshub-ai-editor' ), [ 'mode' => $mode ] );
        }
        $required = self::MODE_GEMINI === $mode ? 'gemini' : 'deepseek';
        $cfg      = PressHub_AI_API_Client::resolve_module_config( 'research_search', true );
        $source   = (string) ( $cfg['provider_source'] ?? '' );
        $option   = trim( (string) get_option( 'presshub_ai_research_search_provider', '' ) );

        if ( '' === $source || 0 === strpos( $source, 'class_defaults' ) ) {
            return new WP_Error(
                'missing_search_provider',
                __( 'No AI provider is configured for web research. Add a provider key in Connections and choose a provider for Web research in Settings → AI models.', 'presshub-ai-editor' ),
                [ 'mode' => $mode ]
            );
        }
        if ( '' !== $option && 'store_fallback:first_enabled_provider' === $source ) {
            return new WP_Error(
                'search_provider_not_found',
                __( 'The provider chosen for Web research is not in Connections. Choose an enabled provider in Settings → AI models.', 'presshub-ai-editor' ),
                [ 'mode' => $mode, 'provider_id' => $option ]
            );
        }
        if ( isset( $cfg['enabled'] ) && empty( $cfg['enabled'] ) ) {
            return new WP_Error(
                'search_provider_disabled',
                __( 'The provider chosen for Web research is switched off in Connections.', 'presshub-ai-editor' ),
                [ 'mode' => $mode, 'provider_id' => (string) ( $cfg['id'] ?? '' ) ]
            );
        }
        if ( (string) ( $cfg['type'] ?? '' ) !== $required ) {
            return new WP_Error(
                'search_provider_type_mismatch',
                sprintf(
                    /* translators: 1: search mode name, 2: required provider type, 3: chosen provider type */
                    __( '%1$s needs a %2$s provider for Web research, but the chosen provider is %3$s. Pick a matching provider in Settings → AI models or change the web search provider.', 'presshub-ai-editor' ),
                    $mode,
                    $required,
                    (string) ( $cfg['type'] ?? 'unknown' )
                ),
                [ 'mode' => $mode, 'provider_type' => (string) ( $cfg['type'] ?? '' ), 'required_type' => $required ]
            );
        }
        if ( '' === trim( (string) ( $cfg['api_key'] ?? '' ) ) ) {
            return new WP_Error(
                'missing_search_api_key',
                __( 'The provider chosen for Web research has no API key in Connections.', 'presshub-ai-editor' ),
                [ 'mode' => $mode, 'provider_id' => (string) ( $cfg['id'] ?? '' ) ]
            );
        }
        $selected_model = trim( (string) ( $cfg['model'] ?? '' ) );
        if ( self::MODE_GEMINI === $mode && '' === $selected_model ) {
            return new WP_Error(
                'missing_search_model',
                __( 'No model is chosen for Web research in Settings → AI models.', 'presshub-ai-editor' ),
                [ 'mode' => $mode ]
            );
        }
        if ( self::MODE_DEEPSEEK_TOOLS === $mode && self::DEEPSEEK_WEB_TOOLS_MODEL !== $selected_model ) {
            return new WP_Error(
                'search_model_not_web_tools',
                sprintf(
                    /* translators: 1: required model name, 2: chosen model name or empty */
                    __( 'DeepSeek Web Tools needs the %1$s model for Web research, but the chosen model is %2$s. Choose %1$s in Settings → AI models.', 'presshub-ai-editor' ),
                    self::DEEPSEEK_WEB_TOOLS_MODEL,
                    '' === $selected_model ? __( 'empty', 'presshub-ai-editor' ) : $selected_model
                ),
                [ 'mode' => $mode, 'model' => $selected_model, 'required_model' => self::DEEPSEEK_WEB_TOOLS_MODEL ]
            );
        }
        return [
            'mode'            => $mode,
            'provider_type'   => (string) ( $cfg['type'] ?? '' ),
            'provider_id'     => (string) ( $cfg['id'] ?? '' ),
            'provider_source' => $source,
            'model'           => (string) ( $cfg['model'] ?? '' ),
            'model_source'    => (string) ( $cfg['model_source'] ?? '' ),
            'api_key'         => (string) ( $cfg['api_key'] ?? '' ),
            'timeout'         => max( 10, min( 600, (int) ( $cfg['timeout'] ?? 300 ) ) ),
        ];
    }

    /**
     * Semantic save check for the web search provider setting: the chosen
     * search mode must match the effective Web research provider type.
     *
     * Only the mode section (Daily Briefing) is refused here. The provider
     * lives on another settings section (AI models); staging it first is
     * allowed (with a warning from warning_settings()) so switching between
     * Gemini and DeepSeek never deadlocks. A mismatch always fails at call
     * time in resolve_provider_config().
     *
     * @param array $post_data Posted settings values.
     * @return array<string,string> option => error message.
     */
    public static function validate_settings( array $post_data ): array {
        $mode_opt = 'presshub_ai_research_search_mode';
        $prov_opt = 'presshub_ai_research_search_provider';
        if ( ! array_key_exists( $mode_opt, $post_data ) || ! is_scalar( $post_data[ $mode_opt ] ) ) {
            return [];
        }
        $old_mode = PressHub_AI_Settings_Storage::get_research_search_mode();
        $new_mode = PressHub_AI_Settings_Storage::sanitize_research_search_mode( wp_unslash( (string) $post_data[ $mode_opt ] ) );
        if ( $new_mode === $old_mode ) {
            return [];
        }
        $new_prov = array_key_exists( $prov_opt, $post_data ) && is_scalar( $post_data[ $prov_opt ] )
            ? trim( (string) wp_unslash( (string) $post_data[ $prov_opt ] ) )
            : trim( (string) get_option( $prov_opt, '' ) );
        $record = self::provider_record_for_validation( $new_prov );
        if ( null === $record ) {
            return [];
        }
        $required = self::MODE_GEMINI === $new_mode ? 'gemini' : 'deepseek';
        if ( (string) ( $record['type'] ?? '' ) !== $required ) {
            $message = self::MODE_GEMINI === $new_mode
                ? __( 'Gemini Search Grounding needs a Gemini provider for Web research. Pick one in Settings → AI models first, or keep DeepSeek Search API.', 'presshub-ai-editor' )
                : __( 'DeepSeek Search API and DeepSeek Web Tools need a DeepSeek provider for Web research. Pick one in Settings → AI models first, or keep Gemini Search Grounding.', 'presshub-ai-editor' );
            return [ $mode_opt => $message ];
        }
        if ( self::MODE_DEEPSEEK_TOOLS === $new_mode ) {
            $model = array_key_exists( 'presshub_ai_research_search_model', $post_data ) && is_scalar( $post_data['presshub_ai_research_search_model'] )
                ? trim( (string) wp_unslash( (string) $post_data['presshub_ai_research_search_model'] ) )
                : trim( (string) get_option( 'presshub_ai_research_search_model', '' ) );
            if ( '' === $model ) {
                $model = trim( (string) ( $record['default_model'] ?? '' ) );
            }
            if ( self::DEEPSEEK_WEB_TOOLS_MODEL !== $model ) {
                return [ $mode_opt => sprintf(
                    /* translators: 1: required model name, 2: chosen model name or empty */
                    __( 'DeepSeek Web Tools needs the %1$s model for Web research. Choose %1$s in Settings → AI models first, or keep another web search provider.', 'presshub-ai-editor' ),
                    self::DEEPSEEK_WEB_TOOLS_MODEL
                ) ];
            }
        }
        return [];
    }

    /**
     * Non-blocking save warning when the Web research provider changes and
     * does not match the current search mode.
     *
     * @param array $post_data Posted settings values.
     * @return array<string,string> option => warning message.
     */
    public static function warning_settings( array $post_data ): array {
        $mode_opt = 'presshub_ai_research_search_mode';
        $prov_opt = 'presshub_ai_research_search_provider';
        if ( ! array_key_exists( $prov_opt, $post_data ) || ! is_scalar( $post_data[ $prov_opt ] ) ) {
            return [];
        }
        $new_prov = trim( (string) wp_unslash( (string) $post_data[ $prov_opt ] ) );
        $old_prov = trim( (string) get_option( $prov_opt, '' ) );
        if ( $new_prov === $old_prov ) {
            return [];
        }
        $mode   = ( array_key_exists( $mode_opt, $post_data ) && is_scalar( $post_data[ $mode_opt ] ) )
            ? PressHub_AI_Settings_Storage::sanitize_research_search_mode( wp_unslash( (string) $post_data[ $mode_opt ] ) )
            : PressHub_AI_Settings_Storage::get_research_search_mode();
        $record = self::provider_record_for_validation( $new_prov );
        if ( null === $record ) {
            return [];
        }
        $required = self::MODE_GEMINI === $mode ? 'gemini' : 'deepseek';
        if ( (string) ( $record['type'] ?? '' ) !== $required ) {
            $type_labels = [ 'gemini' => __( 'Gemini', 'presshub-ai-editor' ), 'deepseek' => __( 'DeepSeek', 'presshub-ai-editor' ) ];
            $have        = (string) ( $record['type'] ?? '' );
            return [
                $prov_opt => sprintf(
                    /* translators: 1: chosen provider type, 2: required provider type */
                    __( 'The Web research provider is %1$s, but the current web search provider needs %2$s. Change the web search provider in Daily Briefing to match.', 'presshub-ai-editor' ),
                    $type_labels[ $have ] ?? $have,
                    $type_labels[ $required ] ?? $required
                ),
            ];
        }
        if ( self::MODE_DEEPSEEK_TOOLS === $mode ) {
            $model = array_key_exists( 'presshub_ai_research_search_model', $post_data ) && is_scalar( $post_data['presshub_ai_research_search_model'] )
                ? trim( (string) wp_unslash( (string) $post_data['presshub_ai_research_search_model'] ) )
                : trim( (string) get_option( 'presshub_ai_research_search_model', '' ) );
            if ( '' === $model ) {
                $model = trim( (string) ( $record['default_model'] ?? '' ) );
            }
            if ( self::DEEPSEEK_WEB_TOOLS_MODEL !== $model ) {
                return [
                    $prov_opt => sprintf(
                        /* translators: %s: required model name */
                        __( 'DeepSeek Web Tools needs the %s model for Web research. Choose that model for Web research in Settings → AI models, or change the web search provider in Daily Briefing.', 'presshub-ai-editor' ),
                        self::DEEPSEEK_WEB_TOOLS_MODEL
                    ),
                ];
            }
        }
        return [];
    }

    /** Provider record for save checks: explicit row provider, or the first enabled provider. */
    private static function provider_record_for_validation( string $provider_id ): ?array {
        $provider_id = trim( $provider_id );
        if ( '' !== $provider_id ) {
            $rec = PressHub_AI_Provider_Store::get( $provider_id );
            if ( $rec ) {
                return $rec;
            }
            foreach ( PressHub_AI_Provider_Store::get_all( false ) as $p ) {
                if ( ( $p['type'] ?? '' ) === $provider_id ) {
                    return $p;
                }
            }
            return null;
        }
        $enabled = PressHub_AI_Provider_Store::get_all( true );
        return $enabled[0] ?? null;
    }

    /**
     * Merge, deduplicate, rank, drop low DeepSeek scores (only when enough
     * sources remain) and cap to the sources limit. Every removed source is
     * recorded in `dropped`.
     *
     * @param array $sources       Source rows.
     * @param int   $max_sources   Sources kept.
     * @param bool  $drop_low_score True for DeepSeek Search API results.
     * @return array{sources:array,dropped:array}
     */
    public static function merge_sources( array $sources, int $max_sources, bool $drop_low_score = false ): array {
        $max_sources = max( 1, $max_sources );
        $seen        = [];
        $entries     = [];
        foreach ( $sources as $source ) {
            if ( ! is_array( $source ) || empty( $source['url'] ) || ! is_scalar( $source['url'] ) ) {
                continue;
            }
            $source['url']     = trim( (string) $source['url'] );
            $source['title']   = isset( $source['title'] ) && is_scalar( $source['title'] ) ? (string) $source['title'] : '';
            $source['snippet'] = isset( $source['snippet'] ) && is_scalar( $source['snippet'] ) ? (string) $source['snippet'] : '';
            $key = self::source_key( $source['url'] );
            if ( isset( $seen[ $key ] ) ) {
                $idx = $seen[ $key ];
                $old = $entries[ $idx ]['source'];
                if ( '' === $old['snippet'] && '' !== $source['snippet'] ) {
                    $old['snippet'] = $source['snippet'];
                }
                if ( empty( $old['content'] ) && ! empty( $source['content'] ) ) {
                    $old['content'] = $source['content'];
                }
                if ( isset( $source['score'] ) && is_numeric( $source['score'] ) ) {
                    if ( ! isset( $old['score'] ) || (float) $source['score'] > (float) $old['score'] ) {
                        $old['score'] = (float) $source['score'];
                    }
                }
                if ( empty( $old['title'] ) && '' !== $source['title'] ) {
                    $old['title'] = $source['title'];
                }
                $entries[ $idx ]['source'] = $old;
                continue;
            }
            $seen[ $key ] = count( $entries );
            $entries[]    = [ 'index' => count( $entries ), 'source' => $source ];
        }

        usort( $entries, static function ( $a, $b ) {
            $sa = isset( $a['source']['score'] ) && is_numeric( $a['source']['score'] ) ? (float) $a['source']['score'] : -1.0;
            $sb = isset( $b['source']['score'] ) && is_numeric( $b['source']['score'] ) ? (float) $b['source']['score'] : -1.0;
            if ( $sa !== $sb ) {
                return $sa < $sb ? 1 : -1;
            }
            return $a['index'] <=> $b['index'];
        } );

        $dropped = [];
        if ( $drop_low_score ) {
            $would_remain = 0;
            foreach ( $entries as $entry ) {
                $score = $entry['source']['score'] ?? null;
                if ( ! is_numeric( $score ) || (float) $score >= self::LOW_SCORE ) {
                    $would_remain++;
                }
            }
            if ( $would_remain >= 2 ) {
                $kept = [];
                foreach ( $entries as $entry ) {
                    $score = $entry['source']['score'] ?? null;
                    if ( is_numeric( $score ) && (float) $score < self::LOW_SCORE ) {
                        $dropped[] = self::dropped_entry( $entry['source'], 'low_score' );
                    } else {
                        $kept[] = $entry;
                    }
                }
                $entries = $kept;
            }
        }

        if ( count( $entries ) > $max_sources ) {
            foreach ( array_slice( $entries, $max_sources ) as $extra ) {
                $dropped[] = self::dropped_entry( $extra['source'], 'max_sources' );
            }
            $entries = array_slice( $entries, 0, $max_sources );
        }

        $out = [];
        foreach ( $entries as $entry ) {
            $out[] = $entry['source'];
        }
        return [ 'sources' => $out, 'dropped' => $dropped ];
    }

    /** A dropped-source record for the `dropped` list. */
    public static function dropped_entry( array $source, string $reason ): array {
        $entry = [
            'title'  => (string) ( $source['title'] ?? '' ),
            'url'    => (string) ( $source['url'] ?? '' ),
            'reason' => $reason,
        ];
        if ( isset( $source['score'] ) && is_numeric( $source['score'] ) ) {
            $entry['score'] = (float) $source['score'];
        }
        return $entry;
    }

    /** Normalized address key for deduplication (fragment and default port removed). */
    public static function source_key( string $url ): string {
        $url   = trim( $url );
        $parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback when WordPress is not loaded.
        if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
            return strtolower( $url );
        }
        $scheme = strtolower( (string) $parts['scheme'] );
        $host   = strtolower( (string) $parts['host'] );
        $port   = isset( $parts['port'] ) ? (int) $parts['port'] : null;
        $default = 'http' === $scheme ? 80 : ( 'https' === $scheme ? 443 : 0 );
        $port_str = ( null !== $port && $port !== $default ) ? ':' . $port : '';
        $path   = isset( $parts['path'] ) && '' !== (string) $parts['path'] ? (string) $parts['path'] : '';
        $query  = isset( $parts['query'] ) ? '?' . (string) $parts['query'] : '';
        return $scheme . '://' . $host . $port_str . $path . $query;
    }

    /** Clamp a query to DeepSeek Search's 10,000-character limit. */
    public static function clamp_query( string $query ): string {
        $query = trim( $query );
        $len   = function_exists( 'mb_strlen' ) ? mb_strlen( $query ) : strlen( $query );
        if ( $len <= self::MAX_QUERY_CHARS ) {
            return $query;
        }
        return function_exists( 'mb_substr' ) ? mb_substr( $query, 0, self::MAX_QUERY_CHARS ) : substr( $query, 0, self::MAX_QUERY_CHARS );
    }

    /**
     * Clean outside text (titles, snippets, page text) for storage: no HTML
     * tags, decoded entities, normalised whitespace and valid UTF-8.
     */
    public static function clean_text( string $text ): string {
        $text = wp_strip_all_tags( $text );
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        return PressHub_AI_Research_Web_Fetch::normalize_text( $text );
    }

    /** Mask any known API key format in free text before it reaches a log or a record. */
    public static function mask_text( string $text ): string {
        return class_exists( 'PressHub_AI_Secret_Masker' ) ? PressHub_AI_Secret_Masker::mask_text( (string) $text ) : (string) $text;
    }

    /**
     * Build a WP_Error from an HTTP status, with masked, truncated error body.
     *
     * @param string $prefix    Error code prefix (gemini_search, deepseek_search, deepseek_fetch).
     * @param int    $http_code HTTP status.
     * @param string $body      Raw response body.
     */
    public static function http_error( string $prefix, int $http_code, string $body ): WP_Error {
        if ( 408 === $http_code ) {
            $code = $prefix . '_timeout';
            $msg  = sprintf( /* translators: %s: search provider name */ __( '%s timed out.', 'presshub-ai-editor' ), self::provider_label( $prefix ) );
        } elseif ( 429 === $http_code ) {
            $code = $prefix . '_rate_limited';
            $msg  = sprintf( /* translators: %s: search provider name */ __( '%s is rate limiting requests.', 'presshub-ai-editor' ), self::provider_label( $prefix ) );
        } elseif ( $http_code >= 500 && $http_code <= 599 ) {
            $code = $prefix . '_server_error';
            $msg  = sprintf( /* translators: 1: search provider name, 2: HTTP status */ __( '%1$s had a server error (HTTP %2$d).', 'presshub-ai-editor' ), self::provider_label( $prefix ), $http_code );
        } else {
            $suffixes = [ 400 => 'bad_request', 401 => 'unauthorized', 402 => 'insufficient_balance', 403 => 'forbidden', 404 => 'not_found', 413 => 'payload_too_large' ];
            if ( 403 === $http_code && 0 === strpos( $prefix, 'gemini' ) ) {
                // Gemini reports a key or permission refusal as 401/403; both are the same failure here.
                $suffixes[403] = 'unauthorized';
            }
            $code = $prefix . '_' . ( $suffixes[ $http_code ] ?? 'http_error' );
            $msg  = self::status_message( $prefix, $http_code );
        }
        $error_body = self::mask_text( self::truncate( $body, 500 ) );
        $detail     = self::provider_error_message( $body );
        if ( '' !== $detail ) {
            $msg .= ' ' . $detail;
        }
        return new WP_Error( $code, $msg, [ 'http_code' => $http_code, 'error_body' => $error_body ] );
    }

    private static function status_message( string $prefix, int $http_code ): string {
        if ( 'deepseek_search' === $prefix && 402 === $http_code ) {
            return __( 'DeepSeek reported no balance for the Search API (HTTP 402).', 'presshub-ai-editor' );
        }
        if ( 'deepseek_tools' === $prefix && 402 === $http_code ) {
            return __( 'DeepSeek reported no balance for Web Tools (HTTP 402).', 'presshub-ai-editor' );
        }
        if ( 'deepseek_fetch' === $prefix && 404 === $http_code ) {
            return __( 'DeepSeek found no usable content on that page (HTTP 404).', 'presshub-ai-editor' );
        }
        $messages = [
            400 => __( 'The web search provider rejected the request (HTTP 400).', 'presshub-ai-editor' ),
            401 => __( 'The web search provider rejected the API key (HTTP 401).', 'presshub-ai-editor' ),
            402 => __( 'The web search provider reported no balance (HTTP 402).', 'presshub-ai-editor' ),
            403 => __( 'The web search provider refused the request (HTTP 403).', 'presshub-ai-editor' ),
            404 => __( 'The web search provider found no result (HTTP 404).', 'presshub-ai-editor' ),
            413 => __( 'The web search request was too large (HTTP 413).', 'presshub-ai-editor' ),
        ];
        if ( isset( $messages[ $http_code ] ) ) {
            return $messages[ $http_code ];
        }
        return sprintf( /* translators: %d: HTTP status */ __( 'The web search provider answered with HTTP %d.', 'presshub-ai-editor' ), $http_code );
    }

    private static function provider_label( string $prefix ): string {
        if ( 0 === strpos( $prefix, 'gemini' ) ) {
            return __( 'Google Gemini Search Grounding', 'presshub-ai-editor' );
        }
        if ( 0 === strpos( $prefix, 'deepseek_tools' ) ) {
            return __( 'DeepSeek Web Tools', 'presshub-ai-editor' );
        }
        return __( 'DeepSeek Search API', 'presshub-ai-editor' );
    }

    /** Truncated, masked provider error text from a JSON error body, or ''. */
    public static function provider_error_message( string $body ): string {
        $decoded = json_decode( (string) $body, true );
        $message = '';
        if ( is_array( $decoded ) ) {
            if ( isset( $decoded['error']['message'] ) && is_scalar( $decoded['error']['message'] ) ) {
                $message = (string) $decoded['error']['message'];
            } elseif ( isset( $decoded['message'] ) && is_scalar( $decoded['message'] ) ) {
                $message = (string) $decoded['message'];
            }
        }
        $message = trim( self::mask_text( $message ) );
        if ( '' === $message ) {
            return '';
        }
        return '(' . self::truncate( $message, 200 ) . ')';
    }

    /** Truncate a string safely. */
    public static function truncate( string $text, int $max ): string {
        $text = trim( $text );
        $len  = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
        if ( $len <= $max ) {
            return $text;
        }
        return ( function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max ) ) . '…';
    }

    /**
     * Generation record config for a search call.
     *
     * @param array $config Provider config.
     * @param array $extra  Extra config keys.
     */
    public static function generation_config( array $config, array $extra = [] ): array {
        return array_merge( [
            'module'          => 'research_search',
            'action'          => self::ACTION,
            'mode'            => (string) ( $config['mode'] ?? '' ),
            'provider_type'   => (string) ( $config['provider_type'] ?? '' ),
            'provider_id'     => (string) ( $config['provider_id'] ?? '' ),
            'provider_source' => (string) ( $config['provider_source'] ?? '' ),
            'model'           => (string) ( $config['model'] ?? '' ),
            'model_source'    => (string) ( $config['model_source'] ?? '' ),
            'timeout'         => (int) ( $config['timeout'] ?? 0 ),
        ], $extra );
    }

    /** Record a failed search before any provider call. */
    private static function dispatch_error( string $mode, array $queries, WP_Error $error ): void {
        $message  = self::mask_text( $error->get_error_message() );
        $provider = self::MODE_GEMINI === $mode ? 'gemini' : 'deepseek';
        $data     = $error->get_error_data();
        $model    = is_array( $data ) && isset( $data['model'] ) && is_scalar( $data['model'] )
            ? trim( (string) $data['model'] )
            : trim( (string) get_option( 'presshub_ai_research_search_model', '' ) );
        self::log_event( 'error', 'Web search stopped before dispatch', [
            'action'     => self::ACTION,
            'mode'       => $mode,
            'error_code' => $error->get_error_code(),
            'error'      => $message,
            'queries'    => count( $queries ),
        ] );
        if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
            PressHub_AI_Token_Logger::log_dispatch_error(
                self::ACTION,
                $provider,
                $model,
                $error->get_error_code(),
                [
                    'mode'          => $mode,
                    'operation'     => self::MODE_DEEPSEEK_TOOLS === $mode ? 'web_tools' : ( self::MODE_GEMINI === $mode ? 'grounding' : 'search' ),
                    'error_message' => $message,
                    'queries'       => count( $queries ),
                ]
            );
        }
        if ( class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            PressHub_AI_Generation_Recorder::record( [
                'kind'          => self::ACTION,
                'status'        => 'error',
                'error_message' => $message,
                'config'        => [
                    'module'        => 'research_search',
                    'action'        => self::ACTION,
                    'mode'          => $mode,
                    'provider_type' => $provider,
                    'model'         => $model,
                ],
                'inputs'        => [ 'queries' => array_values( $queries ) ],
                'response_text' => '',
            ] );
        }
    }

    /**
     * Log one structured log line (keys are never passed here).
     */
    public static function log_event( string $level, string $message, array $context = [] ): void {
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

    /**
     * Write one token-log row for one provider HTTP attempt. Never receives
     * or stores an API key.
     */
    public static function log_token( string $provider, string $model, int $prompt_tokens, int $completion_tokens, int $duration_ms, string $status, string $error, array $metadata ): void {
        if ( ! class_exists( 'PressHub_AI_Token_Logger' ) ) {
            return;
        }
        PressHub_AI_Token_Logger::log_llm_request(
            self::ACTION,
            $provider,
            $model,
            max( 0, $prompt_tokens ),
            max( 0, $completion_tokens ),
            max( 0, $duration_ms ),
            'error' === $status ? 'error' : 'success',
            'error' === $status && '' !== $error ? self::mask_text( $error ) : null,
            $metadata
        );
    }

    /** Format a search result for the server-console test command. */
    public static function format_cli_result( array $result ): string {
        $lines   = [];
        $model   = (string) ( $result['model'] ?? '' );
        $lines[] = 'Web search provider: ' . (string) ( $result['provider'] ?? '' ) . ( '' !== $model ? ' · ' . $model : '' );
        $queries = (array) ( $result['queries_run'] ?? [] );
        $lines[] = 'Queries run: ' . count( $queries ) . ( $queries ? ' (' . implode( ', ', array_map( 'strval', $queries ) ) . ')' : '' );
        $sources = (array) ( $result['sources'] ?? [] );
        $lines[] = 'Sources kept: ' . count( $sources );
        foreach ( $sources as $i => $source ) {
            $extra = [];
            if ( isset( $source['score'] ) && is_numeric( $source['score'] ) ) {
                $extra[] = 'score ' . $source['score'];
            }
            if ( ! empty( $source['date'] ) ) {
                $extra[] = (string) $source['date'];
            }
            if ( isset( $source['authority'] ) ) {
                $extra[] = 'authority ' . (int) $source['authority'];
            }
            $lines[] = sprintf(
                '%d. %s — %s%s',
                (int) $i + 1,
                (string) ( $source['title'] ?? '' ),
                (string) ( $source['url'] ?? '' ),
                $extra ? ' (' . implode( ', ', $extra ) . ')' : ''
            );
            if ( '' !== (string) ( $source['snippet'] ?? '' ) ) {
                $lines[] = '   ' . self::truncate( (string) $source['snippet'], 240 );
            }
        }
        $dropped = (array) ( $result['dropped'] ?? [] );
        if ( $dropped ) {
            $lines[] = 'Dropped: ' . count( $dropped ) . ' (' . implode( ', ', array_unique( array_map( static function ( $d ) { return (string) ( $d['reason'] ?? '' ); }, $dropped ) ) ) . ')';
        }
        if ( isset( $result['synthesis'] ) && '' !== trim( (string) $result['synthesis'] ) ) {
            $lines[] = 'Grounded answer:';
            $lines[] = (string) $result['synthesis'];
        }
        return implode( "\n", $lines );
    }

    /** Register the WP-CLI search test command (D8). */
    public static function register_cli(): void {
        if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
            WP_CLI::add_command( 'presshub research search', [ __CLASS__, 'cli_search' ] );
        }
    }

    /**
     * `wp presshub research search <query>` — operator test from the server
     * console (Decision D8). There is no Settings "Test search" button yet.
     *
     * @param array $args       Positional args (query or queries).
     * @param array $assoc_args Flags (unused).
     */
    public static function cli_search( array $args, array $assoc_args ): void {
        if ( ! class_exists( 'WP_CLI' ) ) {
            return;
        }
        $queries = [];
        foreach ( $args as $arg ) {
            $arg = trim( (string) $arg );
            if ( '' !== $arg ) {
                $queries[] = $arg;
            }
        }
        if ( empty( $queries ) ) {
            WP_CLI::error( 'Please give a search query: wp presshub research search "<query>"' );
            return;
        }
        $result = self::search( $queries );
        if ( is_wp_error( $result ) ) {
            WP_CLI::error( $result->get_error_code() . ': ' . self::mask_text( $result->get_error_message() ) );
            return;
        }
        foreach ( explode( "\n", self::format_cli_result( $result ) ) as $line ) {
            WP_CLI::log( $line );
        }
        WP_CLI::success( 'Web search test complete.' );
    }
}

require_once __DIR__ . '/search/class-search-gemini.php';
require_once __DIR__ . '/search/class-search-deepseek-api.php';
require_once __DIR__ . '/search/class-search-deepseek-tools.php';
