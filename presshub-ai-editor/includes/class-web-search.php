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

    /** Web search routing modes (#564): one provider, or tier/language router. */
    const ROUTING_SINGLE        = 'single';
    const ROUTING_TIER_LANGUAGE = 'tier_language';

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

    /** Two-level public suffixes treated as one registrable-domain suffix (#554 slice 2). */
    const TWO_LEVEL_SUFFIXES = [
        'com.cy', 'org.cy', 'net.cy', 'gov.cy', 'ac.cy', 'edu.cy',
        'com.tr', 'org.tr', 'net.tr', 'gov.tr', 'edu.tr', 'ac.tr',
        'co.uk', 'org.uk', 'ac.uk', 'gov.uk', 'me.uk',
        'co.il', 'org.il', 'gov.il', 'ac.il',
        'com.gr', 'org.gr', 'net.gr', 'gov.gr', 'edu.gr',
        'com.au', 'net.au', 'org.au', 'edu.au', 'gov.au',
        'co.jp', 'ne.jp', 'or.jp', 'go.jp', 'ac.jp',
        'com.eg', 'org.eg', 'gov.eg', 'com.lb', 'gov.lb', 'com.sa', 'gov.sa',
        'com.ua', 'com.ru', 'co.za', 'co.kr', 'or.kr', 'com.br', 'com.mx', 'com.ar',
        'com.sg', 'com.hk', 'com.tw', 'com.cn', 'gov.cn',
    ];

    /** Common second-level labels under two-letter country TLDs. */
    const TWO_LEVEL_LABELS = [ 'com', 'org', 'net', 'gov', 'edu', 'ac', 'co', 'mil', 'nom', 'or', 'ne', 'go' ];

    /** Default BCP-47 localization per supported search language. */
    const DEFAULT_LOCALIZATION = [
        'el' => 'el-CY', 'en' => 'en-GB', 'tr' => 'tr-TR', 'ar' => 'ar-EG', 'he' => 'he-IL',
        'fr' => 'fr-FR', 'de' => 'de-DE', 'ru' => 'ru-RU', 'es' => 'es-ES', 'it' => 'it-IT', 'zh' => 'zh-CN',
    ];

    /** All supported search language codes (required list plus extra list). */
    public static function supported_languages(): array {
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            return array_values( array_unique( array_merge(
                PressHub_AI_Settings_Storage::research_search_languages(),
                PressHub_AI_Settings_Storage::research_extra_search_languages()
            ) ) );
        }
        return [ 'el', 'en', 'tr', 'ar', 'he', 'fr', 'de', 'ru', 'es', 'it', 'zh' ];
    }

    /** Human label of a search language code. */
    public static function language_label( string $code ): string {
        $labels = [
            'el' => __( 'Greek', 'presshub-ai-editor' ),
            'en' => __( 'English', 'presshub-ai-editor' ),
            'tr' => __( 'Turkish', 'presshub-ai-editor' ),
            'ar' => __( 'Arabic', 'presshub-ai-editor' ),
            'he' => __( 'Hebrew', 'presshub-ai-editor' ),
            'fr' => __( 'French', 'presshub-ai-editor' ),
            'de' => __( 'German', 'presshub-ai-editor' ),
            'ru' => __( 'Russian', 'presshub-ai-editor' ),
            'es' => __( 'Spanish', 'presshub-ai-editor' ),
            'it' => __( 'Italian', 'presshub-ai-editor' ),
            'zh' => __( 'Chinese', 'presshub-ai-editor' ),
        ];
        return $labels[ $code ] ?? $code;
    }

    /** Canonical BCP-47 locale (ll-RR / ll-Ssss-RR / ll) or '' when invalid. */
    public static function sanitize_localization( string $value ): string {
        $value = trim( str_replace( '_', '-', $value ) );
        if ( '' === $value ) {
            return '';
        }
        if ( ! preg_match( '/^([A-Za-z]{2,3})(?:-([A-Za-z]{4}))?(?:-([A-Za-z]{2}|\d{3}))?$/', $value, $m ) ) {
            return '';
        }
        $out = strtolower( $m[1] );
        if ( ! empty( $m[2] ) ) {
            $out .= '-' . ucfirst( strtolower( $m[2] ) );
        }
        if ( ! empty( $m[3] ) ) {
            $out .= '-' . ( ctype_digit( $m[3] ) ? $m[3] : strtoupper( $m[3] ) );
        }
        return $out;
    }

    /** Sensible default localization for a search language code. */
    public static function default_localization_for_language( string $lang ): string {
        $lang = sanitize_key( $lang );
        return (string) ( self::DEFAULT_LOCALIZATION[ $lang ] ?? '' );
    }

    /**
     * Resolve the localization for one normalized query entry: explicit valid
     * locale when given, else the language's sensible default.
     */
    public static function resolve_localization( string $language, string $localization ): string {
        $loc = self::sanitize_localization( $localization );
        if ( '' !== $loc ) {
            return $loc;
        }
        return self::default_localization_for_language( $language );
    }

    /**
     * One prompt context line for a per-language/localization search call.
     * Empty when no language or localization is known.
     */
    public static function search_context_line( array $options = [] ): string {
        $lang = sanitize_key( (string) ( $options['query_language'] ?? '' ) );
        if ( '' === $lang && isset( $options['query_languages'][0] ) && is_scalar( $options['query_languages'][0] ) ) {
            $lang = sanitize_key( (string) $options['query_languages'][0] );
        }
        $loc = self::sanitize_localization( (string) ( $options['query_localization'] ?? '' ) );
        if ( '' === $loc && isset( $options['query_localizations'][0] ) && is_scalar( $options['query_localizations'][0] ) ) {
            $loc = self::sanitize_localization( (string) $options['query_localizations'][0] );
        }
        if ( '' === $lang && '' === $loc ) {
            return '';
        }
        $context = '' !== $lang ? 'language ' . $lang . ( '' !== $loc ? ' (' . $loc . ')' : '' ) : 'localization ' . $loc;
        return 'Query context: ' . $context . '. Answer in that language and prefer primary, official and local sources for that locale.';
    }

    /**
     * Tell the language of a source text (for providers that return a mixed
     * list such as Gemini or DeepSeek Web Tools). Returns 'unknown' when it
     * cannot tell; it never assumes Greek.
     */
    public static function detect_language( string $text ): string {
        $text = wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        $text = trim( $text );
        if ( '' === $text ) {
            return 'unknown';
        }
        $count = static function ( string $pattern ) use ( $text ): int {
            return (int) preg_match_all( $pattern, $text );
        };
        $total  = $count( '/\p{L}/u' );
        if ( $total < 1 ) {
            return 'unknown';
        }
        $counts = [
            'el' => $count( '/\p{Greek}/u' ),
            'ar' => $count( '/\p{Arabic}/u' ),
            'he' => $count( '/\p{Hebrew}/u' ),
            'ru' => $count( '/\p{Cyrillic}/u' ),
            'zh' => $count( '/\p{Han}/u' ),
        ];
        $script_total = array_sum( $counts );
        $latin        = max( 0, $total - $script_total );
        $counts['latin'] = $latin;
        arsort( $counts );
        $keys   = array_keys( $counts );
        $top    = (string) $keys[0];
        $max    = (int) $counts[ $top ];
        if ( $max / $total < 0.5 ) {
            return 'unknown';
        }
        if ( 'latin' !== $top ) {
            return $top;
        }
        $lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
        $scores = [ 'en' => 0, 'tr' => 0, 'fr' => 0, 'de' => 0, 'es' => 0, 'it' => 0 ];
        if ( preg_match( '/[ğışİ]/u', $text ) ) { $scores['tr'] += 3; }
        if ( preg_match( '/ß/u', $text ) ) { $scores['de'] += 3; }
        if ( preg_match( '/[ñ¿¡]/u', $text ) ) { $scores['es'] += 3; }
        if ( preg_match( '/œ/u', $text ) ) { $scores['fr'] += 3; }
        $stopwords = [
            'en' => [ 'the', 'and', 'of', 'to', 'in', 'for', 'on', 'with', 'is', 'are', 'was', 'were', 'that', 'this', 'from', 'by', 'at', 'as', 'be', 'it', 'its', 'not', 'but', 'or', 'an', 'a', 'new', 'update', 'news', 'government', 'after', 'over', 'into', 'about', 'will', 'have', 'has' ],
            'tr' => [ 've', 'bir', 'bu', 'için', 'ile', 'da', 'de', 'olan', 'olarak', 'çok', 'daha', 'sonra', 'yeni', 'hükümet', 'gibi', 'kadar', 'var', 'yok', 'açıkladı', 'önlemleri' ],
            'fr' => [ 'le', 'la', 'les', 'des', 'du', 'de', 'et', 'est', 'dans', 'pour', 'que', 'qui', 'sur', 'une', 'un', 'avec', 'pas', 'au', 'aux', 'ce', 'cette', 'sont', 'nouveau', 'gouvernement' ],
            'de' => [ 'der', 'die', 'das', 'und', 'ist', 'nicht', 'den', 'dem', 'des', 'mit', 'von', 'auf', 'für', 'aus', 'bei', 'als', 'auch', 'nach', 'ein', 'eine', 'einen', 'neue', 'regierung' ],
            'es' => [ 'el', 'la', 'los', 'las', 'de', 'del', 'que', 'y', 'en', 'por', 'para', 'con', 'no', 'una', 'un', 'es', 'se', 'lo', 'como', 'más', 'pero', 'nuevo', 'gobierno' ],
            'it' => [ 'il', 'lo', 'la', 'gli', 'le', 'di', 'del', 'della', 'che', 'e', 'è', 'per', 'con', 'non', 'una', 'un', 'da', 'in', 'sono', 'come', 'anche', 'più', 'nuovo', 'governo' ],
        ];
        $words = preg_split( '/[^\p{L}]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY ) ?: [];
        foreach ( $words as $word ) {
            $word = (string) $word;
            foreach ( $stopwords as $lang => $list ) {
                if ( in_array( $word, $list, true ) ) {
                    $scores[ $lang ]++;
                }
            }
        }
        arsort( $scores );
        $skeys = array_keys( $scores );
        $best  = (string) $skeys[0];
        $bscore = (int) $scores[ $best ];
        $second = isset( $skeys[1] ) ? (int) $scores[ $skeys[1] ] : 0;
        if ( $bscore > 0 && $bscore > $second ) {
            return $best;
        }
        if ( $bscore > 0 && $bscore === $second ) {
            return 'unknown';
        }
        $long_words = array_filter( $words, static function ( $w ) { return ( function_exists( 'mb_strlen' ) ? mb_strlen( (string) $w, 'UTF-8' ) : strlen( (string) $w ) ) >= 3; } );
        return count( $words ) >= 2 && count( $long_words ) >= 1 ? 'en' : 'unknown';
    }

    /**
     * Normalize a raw query language tag (e.g. BCP-47 "en-gb" or POSIX "el_CY")
     * to its primary subtag and populate localization when omitted.
     *
     * @return array{0:string,1:string} [ $lang, $loc_raw ]
     */
    private static function normalize_query_language( string $lang_raw, string $loc_raw ): array {
        $lang_raw = trim( $lang_raw );
        if ( preg_match( '/^([A-Za-z]{2,3})[-_]([A-Za-z0-9]{2,8}(?:[-_][A-Za-z0-9]{2,8})*)$/', $lang_raw, $m ) ) {
            $primary = strtolower( $m[1] );
            if ( '' === $loc_raw ) {
                $candidate_loc = self::sanitize_localization( str_replace( '_', '-', $lang_raw ) );
                if ( '' !== $candidate_loc ) {
                    $loc_raw = $candidate_loc;
                }
            }
            return [ sanitize_key( $primary ), $loc_raw ];
        }
        return [ sanitize_key( $lang_raw ), $loc_raw ];
    }

    /**
     * Normalize query inputs (strings or entries with query/language/reason)
     * to a uniform list of entries.
     *
     * @return array<int,array{query:string,language:string,reason:string}>
     */
    public static function normalize_queries( array $queries ): array {
        $out = [];
        foreach ( $queries as $item ) {
            if ( is_array( $item ) ) {
                $query    = isset( $item['query'] ) && is_scalar( $item['query'] ) ? trim( (string) $item['query'] ) : ( isset( $item['q'] ) && is_scalar( $item['q'] ) ? trim( (string) $item['q'] ) : '' );
                $lang_raw = isset( $item['language'] ) && is_scalar( $item['language'] ) ? trim( (string) $item['language'] ) : '';
                $reason   = isset( $item['reason'] ) && is_scalar( $item['reason'] ) ? trim( (string) $item['reason'] ) : '';
                $loc_raw  = isset( $item['localization'] ) && is_scalar( $item['localization'] ) ? trim( (string) $item['localization'] ) : '';
                list( $lang, $loc_raw ) = self::normalize_query_language( $lang_raw, $loc_raw );
            } elseif ( is_scalar( $item ) ) {
                $query   = trim( (string) $item );
                $lang    = '';
                $reason  = '';
                $loc_raw = '';
            } else {
                continue;
            }
            if ( '' === $query ) {
                continue;
            }
            if ( '' === $lang ) {
                $lang = self::detect_language( $query );
                if ( 'unknown' === $lang ) {
                    $lang = '';
                }
            }
            $loc     = '' !== $loc_raw && '' === self::sanitize_localization( $loc_raw ) ? $loc_raw : self::sanitize_localization( $loc_raw );
            $primary = is_array( $item ) && ! empty( $item['primary'] );
            $out[]   = [ 'query' => $query, 'language' => $lang, 'reason' => $reason, 'localization' => $loc, 'primary' => $primary ];
        }
        return $out;
    }

    /** Query strings from a mixed list of strings or query entries. @return string[] */
    public static function query_strings( array $queries ): array {
        $out = [];
        foreach ( self::normalize_queries( $queries ) as $entry ) {
            $out[] = $entry['query'];
        }
        return $out;
    }

    /**
     * Whether a query text matches its language tag's script (#536 slice 3).
     * This technical contract stays a hard check: el needs Greek; ar Arabic;
     * he Hebrew; ru Cyrillic; zh Han; en/tr/fr/de/es/it use Latin letters and
     * not Greek. Unknown language tags are rejected separately.
     */
    public static function query_script_matches_language( string $query, string $lang ): bool {
        $query = trim( $query );
        if ( '' === $query ) {
            return false;
        }
        switch ( $lang ) {
            case 'el':
                return 1 === preg_match( '/\p{Greek}/u', $query );
            case 'en':
            case 'tr':
            case 'fr':
            case 'de':
            case 'es':
            case 'it':
                return 1 === preg_match( '/[A-Za-z]/', $query ) && 0 === preg_match( '/\p{Greek}/u', $query );
            case 'ar':
                return 1 === preg_match( '/\p{Arabic}/u', $query );
            case 'he':
                return 1 === preg_match( '/\p{Hebrew}/u', $query );
            case 'ru':
                return 1 === preg_match( '/\p{Cyrillic}/u', $query );
            case 'zh':
                return 1 === preg_match( '/\p{Han}/u', $query );
            default:
                return false;
        }
    }

    /**
     * Validate normalized query entries: only the technical contract stays
     * hard (#536 slice 3). A query must be non-empty, its language tag must be
     * supported, and its script must match the tag. Language mix, required
     * per-language queries, extra-language reasons, duplicate-query hygiene and
     * the query cap are editorial guidance in the prompts, not rejections here.
     *
     * @return true|WP_Error
     */
    public static function validate_query_entries( array $entries, int $max_queries = 0 ) {
        $entries = self::normalize_queries( $entries );
        if ( empty( $entries ) ) {
            return new WP_Error( 'no_search_queries', __( 'A research topic needs at least one web search query.', 'presshub-ai-editor' ) );
        }
        $supported = self::supported_languages();
        foreach ( $entries as $entry ) {
            $query = trim( (string) ( $entry['query'] ?? '' ) );
            $lang  = sanitize_key( (string) ( $entry['language'] ?? '' ) );
            if ( '' === $query ) {
                return new WP_Error( 'no_search_queries', __( 'Every web query needs a non-empty query text.', 'presshub-ai-editor' ) );
            }
            if ( '' === $lang || ! in_array( $lang, $supported, true ) ) {
                return new WP_Error(
                    'research_invalid_query_language',
                    sprintf(
                        /* translators: 1: query, 2: language code */
                        __( 'web query "%1$s" has a query language "%2$s" that is not a supported search language.', 'presshub-ai-editor' ),
                        $query,
                        $lang
                    )
                );
            }
            if ( ! self::query_script_matches_language( $query, $lang ) ) {
                return new WP_Error(
                    'research_query_language_mismatch',
                    sprintf(
                        /* translators: 1: query, 2: language code */
                        __( 'web query "%1$s" is tagged "%2$s" but its script does not match that language.', 'presshub-ai-editor' ),
                        $query,
                        $lang
                    )
                );
            }
            $loc_raw = trim( (string) ( $entry['localization'] ?? '' ) );
            if ( '' !== $loc_raw ) {
                $loc = self::sanitize_localization( $loc_raw );
                if ( '' === $loc || 0 !== strpos( $loc, $lang . '-' ) && $loc !== $lang ) {
                    return new WP_Error(
                        'research_invalid_localization',
                        sprintf(
                            /* translators: 1: query, 2: localization value */
                            __( 'web query "%1$s" has an invalid localization "%2$s". Use a BCP-47 locale that matches the query language, such as ru-RU, tr-TR, en-GB or el-CY.', 'presshub-ai-editor' ),
                            $query,
                            $loc_raw
                        )
                    );
                }
            }
        }
        return true;
    }

    /**
     * Registrable domain of a URL/host: host without leading www., reduced to
     * the registrable domain with two-level suffixes handled (.com.cy,
     * .com.tr, .co.uk ...), so en.philenews.com and www.philenews.com both
     * give philenews.com (#554 slice 2).
     */
    public static function registrable_domain( string $value ): string {
        $value = trim( $value );
        if ( '' === $value ) {
            return '';
        }
        $host = $value;
        if ( false !== strpos( $value, '://' ) || false !== strpos( $value, '/' ) ) {
            $parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $value ) : parse_url( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback when WordPress is not loaded.
            if ( is_array( $parts ) && ! empty( $parts['host'] ) ) {
                $host = (string) $parts['host'];
            }
        }
        $host = strtolower( rtrim( $host, '.' ) );
        $host = (string) preg_replace( '/^www\./i', '', $host );
        if ( '' === $host ) {
            return '';
        }
        // IPv4/IPv6 literals stay as they are.
        $bare = trim( $host, '[]' );
        if ( false !== filter_var( $bare, FILTER_VALIDATE_IP ) ) {
            return $host;
        }
        $labels = array_values( array_filter( explode( '.', $host ), 'strlen' ) );
        $count  = count( $labels );
        if ( $count <= 2 ) {
            return implode( '.', $labels );
        }
        $last2 = $labels[ $count - 2 ] . '.' . $labels[ $count - 1 ];
        $last  = $labels[ $count - 2 ];
        if ( in_array( $last2, self::TWO_LEVEL_SUFFIXES, true )
            || ( 2 === strlen( $labels[ $count - 1 ] ) && in_array( $last, self::TWO_LEVEL_LABELS, true ) ) ) {
            return implode( '.', array_slice( $labels, -3 ) );
        }
        return implode( '.', array_slice( $labels, -2 ) );
    }

    /** Website key: the registrable domain, so sibling subdomains and www/bare share one website. */
    public static function site_key( string $url ): string {
        return self::registrable_domain( $url );
    }

    /**
     * Route normalized query entries to the configured search backends (#564).
     * Primary-source (flagged primary) and non-Greek queries go to DeepSeek;
     * Greek non-primary queries go to Gemini. With one backend configured it
     * takes every query; with neither, both lists are empty.
     *
     * @param array $entries      Normalized query entries.
     * @param bool  $has_gemini   Whether the Gemini backend is configured.
     * @param bool  $has_deepseek Whether the DeepSeek Search API backend is configured.
     * @return array{gemini:array,deepseek:array}
     */
    public static function route_query_entries( array $entries, bool $has_gemini, bool $has_deepseek ): array {
        $out = [ 'gemini' => [], 'deepseek' => [] ];
        if ( ! $has_gemini && ! $has_deepseek ) {
            return $out;
        }
        if ( $has_gemini && ! $has_deepseek ) {
            $out['gemini'] = array_values( $entries );
            return $out;
        }
        if ( $has_deepseek && ! $has_gemini ) {
            $out['deepseek'] = array_values( $entries );
            return $out;
        }
        foreach ( $entries as $entry ) {
            $lang    = isset( $entry['language'] ) && is_scalar( $entry['language'] ) ? sanitize_key( (string) $entry['language'] ) : '';
            $primary = ! empty( $entry['primary'] );
            if ( $primary || ( '' !== $lang && 'el' !== $lang ) ) {
                $out['deepseek'][] = $entry;
            } else {
                $out['gemini'][] = $entry;
            }
        }
        return $out;
    }

    /** Whether a query carries optional site:/-site:/lang: operators (#564). */
    public static function has_query_operators( string $query ): bool {
        return 1 === preg_match( '/(?:^|\s)(?:-?site|lang):\S+/i', $query );
    }

    /** Remove optional site:/-site:/lang: operators from a query for the one clean retry (#564). */
    public static function strip_query_operators( string $query ): string {
        $clean = (string) preg_replace( '/(?:^|\s)(?:-?site|lang):\S+/i', ' ', $query );
        $clean = (string) preg_replace( '/\s+/u', ' ', $clean );
        return trim( $clean );
    }

    /**
     * Run a web search for a topic.
     *
     * @param array $queries Search queries (strings or entries with query/language/reason).
     * @param array $options Optional overrides: max_queries, max_sources, fetch_top, defer_selection.
     * @return array|WP_Error Normalised result or an error.
     */
    public static function search( array $queries, array $options = [] ) {
        $mode        = PressHub_AI_Settings_Storage::get_research_search_mode();
        // #536 slice 3: the query and source caps are editorial guidance in the
        // prompts, not hard clips/drops. Explicit caller options remain technical
        // ceilings for direct callers/tests; otherwise take up to the provider
        // technical ceiling and let the Orchestrator decide how many to use.
        $explicit_max_queries = isset( $options['max_queries'] ) ? max( 1, min( 6, (int) $options['max_queries'] ) ) : 0;
        $explicit_max_sources = isset( $options['max_sources'] ) ? max( 2, min( 12, (int) $options['max_sources'] ) ) : 0;
        $max_sources = $explicit_max_sources > 0 ? $explicit_max_sources : 12;
        $fetch_top   = isset( $options['fetch_top'] ) ? max( 0, min( 5, (int) $options['fetch_top'] ) ) : PressHub_AI_Settings_Storage::get_research_deepseek_fetch_top();

        $entries = self::normalize_queries( $queries );
        $supplied = $entries;
        if ( empty( $supplied ) ) {
            return new WP_Error( 'no_search_queries', __( 'No search query was given.', 'presshub-ai-editor' ) );
        }
        // #536 slice 3: revalidate the technical contract before searching when
        // entries carry a language tag (non-empty, supported tag, script match).
        $tagged = array_values( array_filter( $supplied, static function ( $entry ) {
            return '' !== (string) ( $entry['language'] ?? '' );
        } ) );
        if ( ! empty( $tagged ) ) {
            $validated = self::validate_query_entries( $tagged, 0 );
            if ( is_wp_error( $validated ) ) {
                return $validated;
            }
        }
        $send = $explicit_max_queries > 0 ? array_slice( $supplied, 0, $explicit_max_queries ) : $supplied;
        if ( count( $send ) < count( $supplied ) ) {
            self::log_event( 'info', 'Web search queries limited by explicit caller option', [
                'action'      => self::ACTION,
                'mode'        => $mode,
                'supplied'    => count( $supplied ),
                'kept'        => count( $send ),
                'limit'       => $explicit_max_queries,
                'reason'      => 'query_cap_option',
            ] );
        }
        $clamped_entries = [];
        $clamped         = [];
        foreach ( $send as $entry ) {
            $query = (string) $entry['query'];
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
            $entry['query']    = $clean;
            $clamped_entries[] = $entry;
            $clamped[]         = $clean;
        }
        foreach ( $clamped_entries as $ci => $entry ) {
            $clamped_entries[ $ci ]['localization'] = self::resolve_localization( (string) $entry['language'], (string) ( $entry['localization'] ?? '' ) );
        }
        $query_languages     = array_column( $clamped_entries, 'language' );
        $query_reasons       = array_column( $clamped_entries, 'reason' );
        $query_localizations = array_column( $clamped_entries, 'localization' );

        $defer   = ! empty( $options['defer_selection'] );
        $routing = ( class_exists( 'PressHub_AI_Settings_Storage' ) && method_exists( 'PressHub_AI_Settings_Storage', 'get_research_search_routing' ) )
            ? PressHub_AI_Settings_Storage::get_research_search_routing()
            : self::ROUTING_SINGLE;
        $use_router = self::ROUTING_TIER_LANGUAGE === $routing && in_array( $mode, [ self::MODE_GEMINI, self::MODE_DEEPSEEK_API ], true );
        if ( $use_router ) {
            // #564 slice 3: tier/language router. Primary-source and non-Greek
            // queries go to DeepSeek Search API, the rest to Gemini Search
            // Grounding. With only one backend configured that one takes all
            // queries; a configured backend that fails is a loud WP_Error.
            $backends = self::resolve_router_backends( $mode );
            if ( is_wp_error( $backends ) ) {
                self::dispatch_error( $mode, $clamped, $backends );
                return $backends;
            }
            $has_gemini   = is_array( $backends['gemini'] ?? null );
            $has_deepseek = is_array( $backends['deepseek'] ?? null );
            $routes       = self::route_query_entries( $clamped_entries, $has_gemini, $has_deepseek );
            $result       = null;
            $calls        = 0;
            if ( ! empty( $routes['gemini'] ) ) {
                $gcfg = $backends['gemini'];
                $gcfg['max_sources'] = $max_sources;
                $gcfg['fetch_top']   = $fetch_top;
                $gprovider = new PressHub_AI_Search_Gemini( $gcfg );
                $gres      = self::run_gemini_groups( $gprovider, (array) $routes['gemini'], $max_sources, $fetch_top, $defer, $calls );
                if ( is_wp_error( $gres ) ) {
                    return $gres;
                }
                $result = $gres;
            }
            if ( ! empty( $routes['deepseek'] ) ) {
                $dcfg = $backends['deepseek'];
                $dcfg['max_sources'] = $max_sources;
                $dcfg['fetch_top']   = $fetch_top;
                $dprovider = new PressHub_AI_Search_DeepSeek_API( $dcfg );
                $dentries  = array_values( (array) $routes['deepseek'] );
                $dres      = $dprovider->search( array_column( $dentries, 'query' ), [
                    'max_sources'         => $max_sources,
                    'fetch_top'           => $fetch_top,
                    'query_languages'     => array_column( $dentries, 'language' ),
                    'query_reasons'       => array_column( $dentries, 'reason' ),
                    'query_localizations' => array_column( $dentries, 'localization' ),
                    'defer_selection'     => $defer,
                ] );
                if ( is_wp_error( $dres ) ) {
                    return $dres;
                }
                if ( ! is_array( $dres ) ) {
                    return new WP_Error( 'search_bad_result', __( 'The web search provider returned an unusable result.', 'presshub-ai-editor' ) );
                }
                $calls++;
                $result = null === $result ? $dres : self::combine_provider_results( $result, $dres, $calls );
            }
            if ( ! is_array( $result ) ) {
                return new WP_Error( 'search_bad_result', __( 'The web search provider returned an unusable result.', 'presshub-ai-editor' ) );
            }
            // #572: the router merges results from both search services, so
            // keep one source per registrable outlet family and record every
            // dropped duplicate as outlet_duplicate (never silent).
            $outlet_dropped = [];
            $result['sources'] = self::dedupe_outlet_families( (array) ( $result['sources'] ?? [] ), $outlet_dropped );
            $result['dropped'] = array_merge( (array) ( $result['dropped'] ?? [] ), $outlet_dropped );
            $result['routing'] = [
                'mode'               => self::ROUTING_TIER_LANGUAGE,
                'gemini_configured'  => $has_gemini,
                'deepseek_configured'=> $has_deepseek,
                'gemini_queries'     => count( (array) $routes['gemini'] ),
                'deepseek_queries'   => count( (array) $routes['deepseek'] ),
                'outlet_duplicates'  => count( $outlet_dropped ),
            ];
            if ( $outlet_dropped ) {
                self::log_event( 'info', 'Router web search dropped duplicate outlet-family sources', [
                    'action' => self::ACTION,
                    'mode'   => $mode,
                    'count'  => count( $outlet_dropped ),
                    'urls'   => array_column( $outlet_dropped, 'url' ),
                ] );
            }
        } else {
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

            if ( in_array( $mode, [ self::MODE_GEMINI, self::MODE_DEEPSEEK_TOOLS ], true ) ) {
                // #554 slice 2: one provider call per language/localization group,
                // so each prompt carries one language context and its own cost/token row.
                $calls  = 0;
                if ( self::MODE_GEMINI === $mode ) {
                    $result = self::run_gemini_groups( $provider, $clamped_entries, $max_sources, $fetch_top, $defer, $calls );
                    if ( is_wp_error( $result ) ) {
                        return $result;
                    }
                } else {
                    $groups = [];
                    $order  = [];
                    foreach ( $clamped_entries as $entry ) {
                        $lang = sanitize_key( (string) $entry['language'] );
                        $loc  = (string) $entry['localization'];
                        $key  = $lang . '|' . strtolower( $loc );
                        if ( ! isset( $groups[ $key ] ) ) {
                            $groups[ $key ] = [ 'language' => $lang, 'localization' => $loc, 'entries' => [] ];
                            $order[]        = $key;
                        }
                        $groups[ $key ]['entries'][] = $entry;
                    }
                    $result = null;
                    foreach ( $order as $key ) {
                        $group   = $groups[ $key ];
                        $entries = (array) $group['entries'];
                        $res     = $provider->search( array_column( $entries, 'query' ), [
                            'max_sources'        => $max_sources,
                            'fetch_top'          => $fetch_top,
                            'query_languages'    => array_column( $entries, 'language' ),
                            'query_reasons'      => array_column( $entries, 'reason' ),
                            'query_localizations'=> array_column( $entries, 'localization' ),
                            'query_language'     => (string) $group['language'],
                            'query_localization' => (string) $group['localization'],
                            'defer_selection'    => $defer,
                        ] );
                        if ( is_wp_error( $res ) ) {
                            return $res;
                        }
                        if ( ! is_array( $res ) ) {
                            return new WP_Error( 'search_bad_result', __( 'The web search provider returned an unusable result.', 'presshub-ai-editor' ) );
                        }
                        $calls++;
                        $result = null === $result ? $res : self::combine_provider_results( $result, $res, $calls );
                    }
                }
            } else {
                $result = $provider->search( $clamped, [
                    'max_sources'         => $max_sources,
                    'fetch_top'           => $fetch_top,
                    'query_languages'     => $query_languages,
                    'query_reasons'       => $query_reasons,
                    'query_localizations' => $query_localizations,
                    'defer_selection'     => $defer,
                ] );
            }
        }
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        if ( ! is_array( $result ) ) {
            return new WP_Error( 'search_bad_result', __( 'The web search provider returned an unusable result.', 'presshub-ai-editor' ) );
        }
        $result['provider']    = (string) ( $result['provider'] ?? $mode );
        $result['model']       = (string) ( $result['model'] ?? '' );
        $sources               = isset( $result['sources'] ) && is_array( $result['sources'] ) ? array_values( $result['sources'] ) : [];
        $supported             = self::supported_languages();
        foreach ( $sources as $si => $source ) {
            if ( ! is_array( $source ) ) {
                continue;
            }
            $lang = isset( $source['language'] ) && is_scalar( $source['language'] ) ? sanitize_key( (string) $source['language'] ) : '';
            if ( '' === $lang || ! in_array( $lang, $supported, true ) ) {
                $detected = self::detect_language(
                    (string) ( $source['title'] ?? '' ) . ' ' .
                    (string) ( $source['snippet'] ?? '' ) . ' ' .
                    (string) ( $source['content'] ?? '' )
                );
                $lang = '' !== $detected ? $detected : 'unknown';
            }
            $sources[ $si ]['language'] = $lang;
        }
        $result['sources']     = $sources;
        $result['queries']     = $clamped_entries;
        $result['queries_run'] = isset( $result['queries_run'] ) && is_array( $result['queries_run'] ) ? array_values( $result['queries_run'] ) : $clamped;
        $result['usage']       = isset( $result['usage'] ) && is_array( $result['usage'] ) ? $result['usage'] : [];
        $result['dropped']     = isset( $result['dropped'] ) && is_array( $result['dropped'] ) ? array_values( $result['dropped'] ) : [];
        return $result;
    }

    /**
     * Run one Gemini/grounded provider over entries grouped by language and
     * localization, merging the results; returns WP_Error on any failed call.
     */
    private static function run_gemini_groups( $provider, array $entries_list, int $max_sources, int $fetch_top, bool $defer, int &$calls ) {
        $groups = [];
        $order  = [];
        foreach ( $entries_list as $entry ) {
            $lang = sanitize_key( (string) ( $entry['language'] ?? '' ) );
            $loc  = (string) ( $entry['localization'] ?? '' );
            $key  = $lang . '|' . strtolower( $loc );
            if ( ! isset( $groups[ $key ] ) ) {
                $groups[ $key ] = [ 'language' => $lang, 'localization' => $loc, 'entries' => [] ];
                $order[]        = $key;
            }
            $groups[ $key ]['entries'][] = $entry;
        }
        $result = null;
        foreach ( $order as $key ) {
            $group   = $groups[ $key ];
            $entries = (array) $group['entries'];
            $res     = $provider->search( array_column( $entries, 'query' ), [
                'max_sources'        => $max_sources,
                'fetch_top'          => $fetch_top,
                'query_languages'    => array_column( $entries, 'language' ),
                'query_reasons'      => array_column( $entries, 'reason' ),
                'query_localizations'=> array_column( $entries, 'localization' ),
                'query_language'     => (string) $group['language'],
                'query_localization' => (string) $group['localization'],
                'defer_selection'    => $defer,
            ] );
            if ( is_wp_error( $res ) ) {
                return $res;
            }
            if ( ! is_array( $res ) ) {
                return new WP_Error( 'search_bad_result', __( 'The web search provider returned an unusable result.', 'presshub-ai-editor' ) );
            }
            $calls++;
            $result = null === $result ? $res : self::combine_provider_results( $result, $res, $calls );
        }
        return is_array( $result ) ? $result : new WP_Error( 'search_bad_result', __( 'The web search provider returned an unusable result.', 'presshub-ai-editor' ) );
    }

    /** Merge two provider results from separate per-language calls (dedupe, no source cap). */
    private static function combine_provider_results( array $a, array $b, int $calls ): array {
        $sources = array_merge( (array) ( $a['sources'] ?? [] ), (array) ( $b['sources'] ?? [] ) );
        $merged  = self::merge_sources( $sources, 1000, false, false );
        $synthesis_parts = array_values( array_filter( [ (string) ( $a['synthesis'] ?? '' ), (string) ( $b['synthesis'] ?? '' ) ], 'strlen' ) );
        $usage_a = is_array( $a['usage'] ?? null ) ? $a['usage'] : [];
        $usage_b = is_array( $b['usage'] ?? null ) ? $b['usage'] : [];
        $usage   = self::sum_usage( $usage_a, $usage_b );
        $usage['provider_calls'] = $calls;
        $queries_run = array_values( array_unique( array_merge( (array) ( $a['queries_run'] ?? [] ), (array) ( $b['queries_run'] ?? [] ) ) ) );
        return [
            'synthesis'   => implode( "\n\n", $synthesis_parts ),
            'sources'     => $merged['sources'],
            'dropped'     => array_merge( (array) ( $a['dropped'] ?? [] ), (array) ( $b['dropped'] ?? [] ), (array) ( $merged['dropped'] ?? [] ) ),
            'queries_run' => $queries_run,
            'provider'    => (string) ( $b['provider'] ?? $a['provider'] ?? '' ),
            'model'       => (string) ( $b['model'] ?? $a['model'] ?? '' ),
            'usage'       => $usage,
        ];
    }

    /** Add numeric usage fields and nested tool-use counts across provider calls. */
    private static function sum_usage( array $a, array $b ): array {
        $out = $a;
        foreach ( $b as $key => $value ) {
            if ( is_array( $value ) && isset( $out[ $key ] ) && is_array( $out[ $key ] ) ) {
                foreach ( $value as $sub => $n ) {
                    if ( is_numeric( $n ) ) {
                        $out[ $key ][ $sub ] = (int) ( $out[ $key ][ $sub ] ?? 0 ) + (int) $n;
                    }
                }
            } elseif ( is_numeric( $value ) ) {
                $out[ $key ] = ( is_numeric( $out[ $key ] ?? null ) ? (int) $out[ $key ] : 0 ) + (int) $value;
            } elseif ( ! isset( $out[ $key ] ) ) {
                $out[ $key ] = $value;
            }
        }
        return $out;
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
        return self::resolve_module_search_config( $mode, 'research_search', 'presshub_ai_research_search_provider' );
    }

    /** Resolve one module-backed search provider configuration with loud checks. */
    private static function resolve_module_search_config( string $mode, string $module, string $option_name ) {
        $required = self::MODE_GEMINI === $mode ? 'gemini' : 'deepseek';
        $cfg      = PressHub_AI_API_Client::resolve_module_config( $module, true );
        $source   = (string) ( $cfg['provider_source'] ?? '' );
        $option   = trim( (string) get_option( $option_name, '' ) );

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
     * Resolve the two router backends for tier/language routing (#564).
     * The primary provider comes from the chosen Web research mode; the
     * DeepSeek Search API secondary backend is the DeepSeek search model row
     * (only when a provider is chosen there). A configured invalid backend is
     * a loud WP_Error, never a silent switch.
     *
     * @param string $mode Primary search mode (gemini_search or deepseek_search_api).
     * @return array{gemini:?array,deepseek:?array}|WP_Error
     */
    public static function resolve_router_backends( string $mode ) {
        $primary = self::resolve_provider_config( $mode );
        if ( is_wp_error( $primary ) ) {
            return $primary;
        }
        $gemini   = null;
        $deepseek = null;
        if ( self::MODE_GEMINI === $mode ) {
            $gemini = $primary;
            $secondary_option = trim( (string) get_option( 'presshub_ai_research_search_deepseek_provider', '' ) );
            if ( '' !== $secondary_option ) {
                $secondary = self::resolve_module_search_config( self::MODE_DEEPSEEK_API, 'research_search_deepseek', 'presshub_ai_research_search_deepseek_provider' );
                if ( is_wp_error( $secondary ) ) {
                    return $secondary;
                }
                $deepseek = $secondary;
            }
        } elseif ( self::MODE_DEEPSEEK_API === $mode ) {
            $deepseek = $primary;
        }
        return [ 'gemini' => $gemini, 'deepseek' => $deepseek ];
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
        $errors   = [];
        if ( array_key_exists( $mode_opt, $post_data ) && is_scalar( $post_data[ $mode_opt ] ) ) {
            $old_mode = PressHub_AI_Settings_Storage::get_research_search_mode();
            $new_mode = PressHub_AI_Settings_Storage::sanitize_research_search_mode( wp_unslash( (string) $post_data[ $mode_opt ] ) );
            if ( $new_mode !== $old_mode ) {
                $new_prov = array_key_exists( $prov_opt, $post_data ) && is_scalar( $post_data[ $prov_opt ] )
                    ? trim( (string) wp_unslash( (string) $post_data[ $prov_opt ] ) )
                    : trim( (string) get_option( $prov_opt, '' ) );
                $record = self::provider_record_for_validation( $new_prov );
                if ( null !== $record ) {
                    $required = self::MODE_GEMINI === $new_mode ? 'gemini' : 'deepseek';
                    if ( (string) ( $record['type'] ?? '' ) !== $required ) {
                        $errors[ $mode_opt ] = self::MODE_GEMINI === $new_mode
                            ? __( 'Gemini Search Grounding needs a Gemini provider for Web research. Pick one in Settings → AI models first, or keep DeepSeek Search API.', 'presshub-ai-editor' )
                            : __( 'DeepSeek Search API and DeepSeek Web Tools need a DeepSeek provider for Web research. Pick one in Settings → AI models first, or keep Gemini Search Grounding.', 'presshub-ai-editor' );
                    } elseif ( self::MODE_DEEPSEEK_TOOLS === $new_mode ) {
                        $model = array_key_exists( 'presshub_ai_research_search_model', $post_data ) && is_scalar( $post_data['presshub_ai_research_search_model'] )
                            ? trim( (string) wp_unslash( (string) $post_data['presshub_ai_research_search_model'] ) )
                            : trim( (string) get_option( 'presshub_ai_research_search_model', '' ) );
                        if ( '' === $model ) {
                            $model = trim( (string) ( $record['default_model'] ?? '' ) );
                        }
                        if ( self::DEEPSEEK_WEB_TOOLS_MODEL !== $model ) {
                            $errors[ $mode_opt ] = sprintf(
                                /* translators: 1: required model name, 2: chosen model name or empty */
                                __( 'DeepSeek Web Tools needs the %1$s model for Web research. Choose %1$s in Settings → AI models first, or keep another web search provider.', 'presshub-ai-editor' ),
                                self::DEEPSEEK_WEB_TOOLS_MODEL
                            );
                        }
                    }
                }
            }
        }
        return $errors;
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
     * Keep one source per registrable outlet family across router results
     * (#572). Literal IP hosts and empty hosts are not treated as an outlet
     * family. Sources stay in their ranked order; each dropped duplicate is
     * returned as a dropped entry with reason outlet_duplicate.
     *
     * @param array $sources Source rows in ranked order.
     * @param array $dropped Set to the dropped duplicate entries.
     * @return array Kept sources.
     */
    private static function dedupe_outlet_families( array $sources, array &$dropped ): array {
        $seen    = [];
        $kept    = [];
        $dropped = [];
        foreach ( $sources as $source ) {
            if ( ! is_array( $source ) || empty( $source['url'] ) || ! is_scalar( $source['url'] ) ) {
                continue;
            }
            $domain = self::site_key( (string) $source['url'] );
            $is_ip  = '' !== $domain && false !== filter_var( trim( $domain, '[]' ), FILTER_VALIDATE_IP );
            if ( '' !== $domain && ! $is_ip ) {
                if ( isset( $seen[ $domain ] ) ) {
                    $dropped[] = self::dropped_entry( $source, 'outlet_duplicate' );
                    continue;
                }
                $seen[ $domain ] = true;
            }
            $kept[] = $source;
        }
        return $kept;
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
    public static function merge_sources( array $sources, int $max_sources, bool $drop_low_score = false, bool $cap = true ): array {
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
                $old_lang = isset( $old['language'] ) ? (string) $old['language'] : '';
                $new_lang = isset( $source['language'] ) ? (string) $source['language'] : '';
                if ( ( '' === $old_lang || 'unknown' === $old_lang ) && '' !== $new_lang ) {
                    $old['language'] = $new_lang;
                } elseif ( '' !== $new_lang && $new_lang !== $old_lang ) {
                    $langs = isset( $old['languages'] ) && is_array( $old['languages'] ) ? $old['languages'] : [];
                    $langs[] = $old_lang;
                    $langs[] = $new_lang;
                    $old['languages'] = array_values( array_unique( array_filter( $langs, 'strlen' ) ) );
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

        if ( $cap && count( $entries ) > $max_sources ) {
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
        if ( isset( $source['language'] ) && is_scalar( $source['language'] ) && '' !== (string) $source['language'] ) {
            $entry['language'] = (string) $source['language'];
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
