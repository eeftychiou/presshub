<?php
/**
 * PressHub_AI_Research_Evidence — the evidence pack for Daily News Research
 * Articles (#411 slice 2A, issue #433).
 *
 * Builds one topic's evidence pack:
 *  - the web search results from Slice 1 (#429), with page text fetched safely
 *    where the provider did not already return it;
 *  - internal sources: Daily Dossier stories, Document Portal filings, press
 *    releases, social monitor posts, trending signals, cached long-term memory
 *    recall, related published archive posts, editor corrections and the
 *    recent-research ledger;
 *  - the verified source list (addresses that may be linked or cited).
 *
 * External web content is untrusted data. The shared editorial guidance
 * (agenda, people and policy fiches, fact checks) is not copied into this
 * custom pack: the writer action `research_article` has budgets in those
 * classes and gets its guidance through the existing shared mechanism.
 *
 * Every cap and clip goes through PressHub_AI_Knowledge_Cuts for the
 * `research_article` action and is also summarised in the pack's `cuts` list
 * so the preview command can show it; nothing is dropped silently. Dossier
 * quotes are checked word-for-word against their source with
 * PressHub_AI_Daily_Dossier::is_verbatim() and a quote that is not found is
 * dropped and counted. #536 slice 3: fewer than two usable external sources
 * and fewer source languages than the guidance target are visible guidance
 * warnings, never a topic failure (no hard floor); a missing search provider
 * or key still propagates its WP_Error with no fallback to internal material.
 *
 * @package PressHub_AI_Editor
 * @since 2.120.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Research_Evidence {

    /** Knowledge_Cuts action and generation record action of the writer call. */
    const ACTION = 'research_article';

    /** Legacy threshold used only for a non-blocking guidance warning (#536 slice 3; no hard floor). */
    const MIN_EXTERNAL_SOURCES = 2;

    /**
     * Documented internal limits (characters / item counts). Every cut is
     * recorded for ACTION through PressHub_AI_Knowledge_Cuts.
     */
    const WEB_SOURCE_CHARS     = 6000;
    const INTERNAL_SOURCE_CHARS = 4000;
    const MEMORY_SOURCE_CHARS  = 600;
    const DOSSIER_MAX          = 4;
    const PRESS_MAX            = 4;
    const DOCUMENTS_MAX        = 5;
    const SOCIAL_MAX           = 5;
    const TRENDING_MAX         = 5;
    const MEMORY_MAX           = 8;
    const ARCHIVE_MAX          = 10;
    const ARCHIVE_SCAN_MAX     = 20;
    const CORRECTIONS_MAX      = 10;
    const LEDGER_MAX           = 5;

    private const LEDGER_OPTION = 'presshub_ai_research_articles_recent';

    private const TRENDING_OPTION = 'presshub_ai_social_trending_candidates';
    private const TRENDING_POOL   = 'presshub_ai_social_trending_briefing_pool';

    /**
     * Approved public source types that may become citable and appear in Πηγές.
     * Dossier entries, editor corrections, memory and ledger items are always internal.
     */
    const CITABLE_SOURCE_TYPES = [
        'web_search',
        'press_release',
        'document',
        'social_post',
        'trending',
        'archive',
        'academic',
    ];

    /** Whether a source_type is on the approved public citable list. */
    public static function is_citable_source_type( string $source_type ): bool {
        return in_array( sanitize_key( $source_type ), self::CITABLE_SOURCE_TYPES, true );
    }

    /**
     * Source-tier taxonomy (#554 slice 1; slice 2 ranks candidates with it).
     * Defined once so build_view(), the Slice 2 selector and later slices agree.
     */
    const SOURCE_TIERS = [ 'primary_official', 'academic', 'international_media', 'social_primary', 'daily_news_outlet', 'archive' ];

    /** Official/public-interest domain suffix patterns for the primary_official tier. */
    const OFFICIAL_DOMAIN_SUFFIXES = [ 'europa.eu', 'un.org', 'un.int', 'who.int', 'imf.org', 'worldbank.org', 'oecd.org', 'coe.int', 'eib.org' ];

    /** Social-platform domain suffix patterns for the social_primary tier. */
    const SOCIAL_DOMAIN_SUFFIXES = [ 'x.com', 'twitter.com', 'facebook.com', 'fb.com', 'instagram.com', 'tiktok.com', 'youtube.com', 'linkedin.com', 'threads.net' ];

    /** @return string[] The ordered source-tier list. */
    public static function source_tiers(): array {
        return self::SOURCE_TIERS;
    }

    /** Lower-case host of a URL without a leading www. */
    public static function source_domain( string $url ): string {
        $parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( trim( $url ) ) : parse_url( trim( $url ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback when WordPress is not loaded.
        $host  = is_array( $parts ) && ! empty( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
        return '' !== $host ? (string) preg_replace( '/^www\./i', '', $host ) : '';
    }

    /** Whether a domain looks like an official/public-institution address. */
    public static function is_official_domain( string $domain ): bool {
        $domain = strtolower( trim( $domain ) );
        if ( '' === $domain ) {
            return false;
        }
        foreach ( self::OFFICIAL_DOMAIN_SUFFIXES as $suffix ) {
            if ( $domain === $suffix || substr( $domain, -strlen( '.' . $suffix ) ) === '.' . $suffix ) {
                return true;
            }
        }
        $labels = explode( '.', $domain );
        if ( in_array( 'gov', $labels, true ) || in_array( 'mil', $labels, true ) || 'int' === end( $labels ) ) {
            return true;
        }
        return false;
    }

    /** Whether a domain is a social platform. */
    public static function is_social_domain( string $domain ): bool {
        $domain = strtolower( trim( $domain ) );
        if ( '' === $domain ) {
            return false;
        }
        foreach ( self::SOCIAL_DOMAIN_SUFFIXES as $suffix ) {
            if ( $domain === $suffix || substr( $domain, -strlen( '.' . $suffix ) ) === '.' . $suffix ) {
                return true;
            }
        }
        return false;
    }

    /** Registrable website key of a URL (sibling subdomains and www count as one website). */
    public static function source_website( string $url ): string {
        if ( class_exists( 'PressHub_AI_Web_Search' ) && method_exists( 'PressHub_AI_Web_Search', 'site_key' ) ) {
            return (string) PressHub_AI_Web_Search::site_key( $url );
        }
        return self::source_domain( $url );
    }

    /** Whether a domain is one of the configured daily-news harvester feeds (compared on the registrable domain, #554 slice 2). */
    public static function is_daily_news_domain( string $domain ): bool {
        $domain = self::source_website( trim( $domain ) );
        if ( '' === $domain || ! class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            return false;
        }
        foreach ( (array) PressHub_AI_Settings_Storage::get_briefing_sources() as $src ) {
            if ( ! is_array( $src ) ) {
                continue;
            }
            if ( isset( $src['enabled'] ) && empty( $src['enabled'] ) ) {
                continue;
            }
            $type = sanitize_key( (string) ( $src['type'] ?? '' ) );
            if ( '' !== $type && ! in_array( $type, [ 'text_news', 'rss_feed' ], true ) ) {
                continue;
            }
            $host = self::source_website( (string) ( $src['url'] ?? '' ) );
            if ( '' !== $host && $host === $domain ) {
                return true;
            }
        }
        return false;
    }

    /** Source tier of a verified/pack source, one of source_tiers(). */
    public static function source_tier( array $source ): string {
        $source_type = sanitize_key( (string) ( $source['source_type'] ?? '' ) );
        if ( 'archive' === $source_type ) {
            return 'archive';
        }
        if ( 'academic' === $source_type ) {
            return 'academic';
        }
        $domain = self::source_domain( (string) ( $source['url'] ?? '' ) );
        if ( '' !== $domain && self::is_social_domain( $domain ) ) {
            return 'social_primary';
        }
        if ( in_array( $source_type, [ 'social_post', 'trending' ], true ) ) {
            return 'social_primary';
        }
        if ( '' !== $domain && self::is_official_domain( $domain ) ) {
            return 'primary_official';
        }
        if ( in_array( $source_type, [ 'document', 'press_release' ], true ) ) {
            return 'primary_official';
        }
        if ( '' !== $domain && self::is_daily_news_domain( $domain ) ) {
            return 'daily_news_outlet';
        }
        return 'international_media';
    }

    /** Compact source-mix counts by language and source tier. */
    public static function source_mix( array $sources ): array {
        $mix = [
            'languages' => [],
            'tiers'     => array_fill_keys( self::SOURCE_TIERS, 0 ),
        ];
        foreach ( $sources as $source ) {
            if ( ! is_array( $source ) ) {
                continue;
            }
            $lang = sanitize_key( (string) ( $source['language'] ?? '' ) );
            if ( '' === $lang ) {
                $lang = 'unknown';
            }
            $mix['languages'][ $lang ] = (int) ( $mix['languages'][ $lang ] ?? 0 ) + 1;
            $tier = self::source_tier( $source );
            if ( isset( $mix['tiers'][ $tier ] ) ) {
                $mix['tiers'][ $tier ] = (int) $mix['tiers'][ $tier ] + 1;
            }
        }
        ksort( $mix['languages'] );
        return $mix;
    }

    /** Human labels of the source tiers for the one-line Source Mix. */
    public static function source_mix_labels(): array {
        return [
            'primary_official'    => __( 'Primary/official', 'presshub-ai-editor' ),
            'academic'            => __( 'Academic', 'presshub-ai-editor' ),
            'international_media' => __( 'International media', 'presshub-ai-editor' ),
            'social_primary'      => __( 'Social', 'presshub-ai-editor' ),
            'daily_news_outlet'   => __( 'Daily news', 'presshub-ai-editor' ),
            'archive'             => __( 'Archive', 'presshub-ai-editor' ),
        ];
    }

    /** Compact one-line summary of the source mix by tier and languages (no label prefix). */
    public static function source_mix_summary( array $sources ): string {
        if ( empty( $sources ) ) {
            return '';
        }
        $mix    = self::source_mix( $sources );
        $labels = self::source_mix_labels();
        $tiers  = [];
        foreach ( self::SOURCE_TIERS as $tier ) {
            $tiers[] = ( $labels[ $tier ] ?? $tier ) . ' ' . (int) ( $mix['tiers'][ $tier ] ?? 0 );
        }
        $langs = [];
        foreach ( (array) $mix['languages'] as $code => $count ) {
            $langs[] = (string) $code . ' ' . (int) $count;
        }
        return implode( ', ', $tiers ) . '; Languages: ' . ( $langs ? implode( ', ', $langs ) : 'none' );
    }

    /** One-line Source Mix (by tier + languages) for QA review and approval emails (#554 slice 2). */
    public static function source_mix_line( array $sources ): string {
        $summary = self::source_mix_summary( $sources );
        return '' !== $summary ? 'Source mix: ' . $summary : '';
    }

    /** Human labels of the source_type keys in the full Source Mix (#554 slice 5). */
    public static function source_type_labels(): array {
        return [
            'web_search'    => __( 'Web search', 'presshub-ai-editor' ),
            'academic'      => __( 'Academic', 'presshub-ai-editor' ),
            'archive'       => __( 'Archive', 'presshub-ai-editor' ),
            'social_post'   => __( 'Social post', 'presshub-ai-editor' ),
            'trending'      => __( 'Trending', 'presshub-ai-editor' ),
            'document'      => __( 'Document', 'presshub-ai-editor' ),
            'press_release' => __( 'Press release', 'presshub-ai-editor' ),
            'dossier_story' => __( 'Dossier story', 'presshub-ai-editor' ),
            'memory'        => __( 'Memory', 'presshub-ai-editor' ),
            'correction'    => __( 'Correction', 'presshub-ai-editor' ),
            'ledger'        => __( 'Research ledger', 'presshub-ai-editor' ),
        ];
    }

    /** Map a source_stats kind to its canonical source_type key. */
    private static function source_type_for_kind( string $kind ): string {
        $map = [
            'web'           => 'web_search',
            'academic'      => 'academic',
            'archive'       => 'archive',
            'social'        => 'social_post',
            'press_release' => 'press_release',
            'document'      => 'document',
            'trending'      => 'trending',
            'dossier'       => 'dossier_story',
            'memory'        => 'memory',
            'correction'    => 'correction',
            'ledger'        => 'ledger',
            'web_search'    => 'web_search',
            'social_post'   => 'social_post',
            'dossier_story' => 'dossier_story',
        ];
        return (string) ( $map[ $kind ] ?? '' );
    }

    /** Canonical source_type of a verified/source row (falls back to its kind). */
    private static function source_type_for_source( array $source ): string {
        $type = sanitize_key( (string) ( $source['source_type'] ?? '' ) );
        if ( '' !== $type ) {
            return $type;
        }
        $kind = sanitize_key( (string) ( $source['kind'] ?? '' ) );
        return '' !== $kind ? self::source_type_for_kind( $kind ) : '';
    }

    /** Source tier inferred from a source_stats kind (web needs the URL for its tier). */
    private static function stat_kind_tier( string $kind, string $url = '' ): string {
        if ( 'web' === $kind ) {
            return '' !== $url ? self::source_tier( [ 'source_type' => 'web_search', 'url' => $url ] ) : '';
        }
        $tiers = [
            'academic'      => 'academic',
            'archive'       => 'archive',
            'social'        => 'social_primary',
            'social_post'   => 'social_primary',
            'trending'      => 'social_primary',
            'press_release' => 'primary_official',
            'document'      => 'primary_official',
        ];
        return (string) ( $tiers[ $kind ] ?? '' );
    }

    /**
     * Full Source Mix (#554 slice 5): kept/dropped counts by source_type and
     * source tier, plus languages. Uses the evidence pack's cut_metric when
     * available, then source_stats, then the verified source list alone.
     *
     * @param array $sources Verified/kept source rows.
     * @param array $pack    Stored evidence pack (source_stats, cut_metric).
     * @return array{by_source_type:array,by_tier:array,languages:array,has_activity:bool}
     */
    public static function source_mix_full( array $sources, array $pack = [] ): array {
        $by_type = [];
        foreach ( self::source_type_labels() as $type => $label ) {
            $by_type[ $type ] = [ 'kept' => 0, 'dropped' => 0 ];
        }
        $metric_types = ( isset( $pack['cut_metric']['by_source_type'] ) && is_array( $pack['cut_metric']['by_source_type'] ) ) ? $pack['cut_metric']['by_source_type'] : null;
        if ( is_array( $metric_types ) && $metric_types ) {
            foreach ( $metric_types as $type => $row ) {
                if ( ! is_array( $row ) ) {
                    continue;
                }
                $type = (string) $type;
                if ( '' === $type ) {
                    continue;
                }
                $by_type[ $type ] = [
                    'kept'    => (int) ( $row['kept'] ?? 0 ),
                    'dropped' => (int) ( $row['dropped'] ?? 0 ),
                ];
            }
        } elseif ( isset( $pack['source_stats'] ) && is_array( $pack['source_stats'] ) ) {
            foreach ( $pack['source_stats'] as $kind => $row ) {
                if ( ! is_array( $row ) ) {
                    continue;
                }
                $type = self::source_type_for_kind( (string) $kind );
                if ( '' === $type ) {
                    continue;
                }
                $by_type[ $type ] = [
                    'kept'    => (int) ( $row['kept'] ?? 0 ),
                    'dropped' => (int) ( $row['dropped'] ?? 0 ),
                ];
            }
        }
        $source_type_counts = [];
        $source_tier_counts = [];
        foreach ( $sources as $source ) {
            if ( ! is_array( $source ) ) {
                continue;
            }
            $type = self::source_type_for_source( $source );
            if ( '' !== $type ) {
                $source_type_counts[ $type ] = (int) ( $source_type_counts[ $type ] ?? 0 ) + 1;
            }
            $tier = self::source_tier( $source );
            if ( in_array( $tier, self::SOURCE_TIERS, true ) ) {
                $source_tier_counts[ $tier ] = (int) ( $source_tier_counts[ $tier ] ?? 0 ) + 1;
            }
        }
        foreach ( $source_type_counts as $type => $count ) {
            if ( ! isset( $by_type[ $type ] ) ) {
                $by_type[ $type ] = [ 'kept' => 0, 'dropped' => 0 ];
            }
            $by_type[ $type ]['kept'] = max( (int) $by_type[ $type ]['kept'], (int) $count );
        }

        $by_tier = [];
        foreach ( self::SOURCE_TIERS as $tier ) {
            $by_tier[ $tier ] = [ 'kept' => 0, 'dropped' => 0 ];
        }
        $metric_tiers = ( isset( $pack['cut_metric']['by_tier'] ) && is_array( $pack['cut_metric']['by_tier'] ) ) ? $pack['cut_metric']['by_tier'] : null;
        if ( is_array( $metric_tiers ) && $metric_tiers ) {
            foreach ( self::SOURCE_TIERS as $tier ) {
                if ( isset( $metric_tiers[ $tier ] ) && is_array( $metric_tiers[ $tier ] ) ) {
                    $by_tier[ $tier ] = [
                        'kept'    => (int) ( $metric_tiers[ $tier ]['kept'] ?? 0 ),
                        'dropped' => (int) ( $metric_tiers[ $tier ]['dropped'] ?? 0 ),
                    ];
                }
            }
        } elseif ( isset( $pack['source_stats'] ) && is_array( $pack['source_stats'] ) ) {
            foreach ( $pack['source_stats'] as $kind => $row ) {
                if ( ! is_array( $row ) ) {
                    continue;
                }
                $dropped = (int) ( $row['dropped'] ?? 0 );
                if ( $dropped <= 0 ) {
                    continue;
                }
                $tiers = ( isset( $row['tiers'] ) && is_array( $row['tiers'] ) && $row['tiers'] ) ? $row['tiers'] : [];
                if ( $tiers ) {
                    foreach ( $tiers as $tier => $count ) {
                        if ( isset( $by_tier[ $tier ] ) ) {
                            $by_tier[ $tier ]['dropped'] = (int) $by_tier[ $tier ]['dropped'] + (int) $count;
                        }
                    }
                } else {
                    $tier = self::stat_kind_tier( (string) $kind );
                    if ( '' !== $tier && isset( $by_tier[ $tier ] ) ) {
                        $by_tier[ $tier ]['dropped'] = (int) $by_tier[ $tier ]['dropped'] + $dropped;
                    }
                }
            }
            foreach ( $by_type as $type => $row ) {
                if ( 'web_search' === $type || (int) $row['kept'] <= 0 ) {
                    continue;
                }
                $tier = self::stat_kind_tier( self::source_type_for_kind( $type ) );
                if ( '' !== $tier && isset( $by_tier[ $tier ] ) ) {
                    $by_tier[ $tier ]['kept'] = max( (int) $by_tier[ $tier ]['kept'], (int) $row['kept'] );
                }
            }
        }
        foreach ( self::SOURCE_TIERS as $tier ) {
            $by_tier[ $tier ]['kept'] = max( (int) $by_tier[ $tier ]['kept'], (int) ( $source_tier_counts[ $tier ] ?? 0 ) );
        }

        $has_activity = ! empty( $sources );
        if ( ! $has_activity ) {
            foreach ( $by_type as $row ) {
                if ( (int) $row['kept'] > 0 || (int) $row['dropped'] > 0 ) {
                    $has_activity = true;
                    break;
                }
            }
        }
        return [
            'by_source_type' => $by_type,
            'by_tier'        => $by_tier,
            'languages'      => self::source_mix( $sources )['languages'],
            'has_activity'   => $has_activity,
        ];
    }

    /** Full Source Mix lines: kept/dropped by source_type and by tier (#554 slice 5). */
    public static function source_mix_full_lines( array $sources, array $pack = [] ): array {
        $full = self::source_mix_full( $sources, $pack );
        if ( empty( $full['has_activity'] ) ) {
            return [];
        }
        $type_labels = self::source_type_labels();
        $type_parts  = [];
        foreach ( (array) $full['by_source_type'] as $type => $row ) {
            if ( (int) ( $row['kept'] ?? 0 ) <= 0 && (int) ( $row['dropped'] ?? 0 ) <= 0 ) {
                continue;
            }
            $label        = $type_labels[ $type ] ?? (string) $type;
            $type_parts[] = $label . ' ' . (int) ( $row['kept'] ?? 0 ) . '/' . (int) ( $row['dropped'] ?? 0 );
        }
        $tier_labels = self::source_mix_labels();
        $tier_parts  = [];
        foreach ( (array) $full['by_tier'] as $tier => $row ) {
            if ( (int) ( $row['kept'] ?? 0 ) <= 0 && (int) ( $row['dropped'] ?? 0 ) <= 0 ) {
                continue;
            }
            $label        = $tier_labels[ $tier ] ?? (string) $tier;
            $tier_parts[] = $label . ' ' . (int) ( $row['kept'] ?? 0 ) . '/' . (int) ( $row['dropped'] ?? 0 );
        }
        $lines = [];
        if ( $type_parts ) {
            $lines[] = 'Source mix by source_type (kept/dropped): ' . implode( ', ', $type_parts );
        }
        if ( $tier_parts ) {
            $lines[] = 'Source mix by tier (kept/dropped): ' . implode( ', ', $tier_parts );
        }
        return $lines;
    }

    /** One-line summary plus the full kept/dropped Source Mix as plain text. */
    public static function source_mix_full_text( array $sources, array $pack = [] ): string {
        $lines = [];
        $line  = self::source_mix_line( $sources );
        if ( '' !== $line ) {
            $lines[] = $line;
        }
        foreach ( self::source_mix_full_lines( $sources, $pack ) as $full_line ) {
            $lines[] = $full_line;
        }
        return implode( "\n", $lines );
    }

    /**
     * Cut metric for fresh-export acceptance checks (#554 slice 2): dropped vs
     * kept pre-loop sources by source_type and tier; clips are reported
     * separately and never counted as drops.
     */
    private static function build_cut_metric( array $stats, array $cuts, array $website_counts, array $language_website_sets, array $verified = [] ): array {
        $map = [
            'web'           => 'web_search',
            'academic'      => 'academic',
            'archive'       => 'archive',
            'social'        => 'social_post',
            'press_release' => 'press_release',
            'document'      => 'document',
            'trending'      => 'trending',
            'dossier'       => 'dossier_story',
            'memory'        => 'memory',
            'correction'    => 'correction',
            'ledger'        => 'ledger',
        ];
        $by_type = [];
        foreach ( $map as $kind => $type ) {
            $by_type[ $type ] = [
                'kept'    => (int) ( $stats[ $kind ]['kept'] ?? 0 ),
                'dropped' => (int) ( $stats[ $kind ]['dropped'] ?? 0 ),
            ];
        }
        $by_tier = [];
        foreach ( self::SOURCE_TIERS as $tier ) {
            $by_tier[ $tier ] = [ 'kept' => 0, 'dropped' => 0 ];
        }
        foreach ( $verified as $source ) {
            if ( ! is_array( $source ) ) {
                continue;
            }
            $type = self::source_type_for_source( $source );
            if ( '' !== $type && ! self::is_citable_source_type( $type ) ) {
                continue;
            }
            $tier = self::source_tier( $source );
            if ( isset( $by_tier[ $tier ] ) ) {
                $by_tier[ $tier ]['kept'] = (int) $by_tier[ $tier ]['kept'] + 1;
            }
        }
        foreach ( $stats as $kind => $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $tiers = ( isset( $row['tiers'] ) && is_array( $row['tiers'] ) ) ? $row['tiers'] : [];
            foreach ( $tiers as $tier => $count ) {
                if ( isset( $by_tier[ $tier ] ) ) {
                    $by_tier[ $tier ]['dropped'] = (int) $by_tier[ $tier ]['dropped'] + (int) $count;
                }
            }
        }
        $internal = [ 'social_post', 'trending', 'document', 'archive' ];
        $internal_drops = [];
        foreach ( $internal as $type ) {
            $internal_drops[ $type ] = (int) ( $by_type[ $type ]['dropped'] ?? 0 );
        }
        $clips = 0;
        foreach ( $cuts as $cut ) {
            if ( 'clipped' === (string) ( $cut['reason'] ?? '' ) ) {
                $clips++;
            }
        }
        return [
            'definition'                    => 'Dropped vs kept pre-loop sources by source_type and tier; clips are reported separately and excluded from drops.',
            'by_source_type'                => $by_type,
            'by_tier'                       => $by_tier,
            'internal_dropped_by_source_type' => $internal_drops,
            'clip_count'                    => $clips,
            'clips_excluded'                => true,
            'website_counts'                => $website_counts,
            'language_websites'             => array_map( 'count', $language_website_sets ),
        ];
    }

    /** Canonical URL key for discovery deduplication. */
    private static function discovery_url_key( string $url ): string {
        $url   = trim( $url );
        $parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback when WordPress is not loaded.
        if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
            return strtolower( $url );
        }
        $scheme = strtolower( (string) ( $parts['scheme'] ?? 'https' ) );
        $host   = self::source_domain( $url );
        $port   = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
        $path   = (string) ( $parts['path'] ?? '' );
        $path   = rtrim( $path, '/' );
        $query  = isset( $parts['query'] ) && '' !== (string) $parts['query'] ? '?' . (string) $parts['query'] : '';
        $frag   = isset( $parts['fragment'] ) && '' !== (string) $parts['fragment'] ? '#' . (string) $parts['fragment'] : '';
        $port_s = ( $port > 0 && ! ( ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ) ) ? ':' . $port : '';
        return $scheme . '://' . $host . $port_s . $path . $query . $frag;
    }

    /** Detect a source language: given tag when supported, else text detection or 'unknown'. */
    private static function discovery_language( string $given, string $text ): string {
        $supported = class_exists( 'PressHub_AI_Web_Search' ) ? PressHub_AI_Web_Search::supported_languages() : [];
        $lang      = sanitize_key( $given );
        if ( '' !== $lang && in_array( $lang, $supported, true ) ) {
            return $lang;
        }
        $detected = class_exists( 'PressHub_AI_Web_Search' ) ? PressHub_AI_Web_Search::detect_language( $text ) : '';
        return '' !== $detected ? $detected : 'unknown';
    }

    /**
     * Merge one Orchestrator discovery tool result into the evidence pack and
     * the writer work request (#554 slice 1).
     *
     * Every candidate goes through the same checks as pre-loop evidence: safe
     * URL validation, safe page fetch when page text is missing, citable
     * source-type allowlist, duplicate removal, language detection and clipping
     * with recorded cuts. Only verified candidates get a source id and enter
     * verified_sources; every dropped candidate is recorded as a cut (AGENTS.md
     * §13) and in the pack dropped/source_stats lists.
     *
     * @param string $tool    Discovery tool id (web_search, academic_search, fetch_source, archive_search, social_monitor, document_portal).
     * @param array  $payload Tool result payload.
     * @param array  $pack    Current evidence pack.
     * @param array  $request Current normalized writer work request.
     * @param array  $options date, post_id, exclude_post_id, topic.
     * @return array{pack:array,request:array,added:array,dropped:array,cuts:array}
     */
    public static function merge_discovery_result( string $tool, array $payload, array $pack, array $request, array $options = [] ): array {
        $tool       = sanitize_key( $tool );
        $pack       = is_array( $pack ) ? $pack : [];
        $request    = is_array( $request ) ? $request : [];
        $pack['sources']          = isset( $pack['sources'] ) && is_array( $pack['sources'] ) ? $pack['sources'] : [];
        $pack['verified_sources'] = isset( $pack['verified_sources'] ) && is_array( $pack['verified_sources'] ) ? $pack['verified_sources'] : [];
        $pack['cuts']             = isset( $pack['cuts'] ) && is_array( $pack['cuts'] ) ? $pack['cuts'] : [];
        $pack['dropped']          = isset( $pack['dropped'] ) && is_array( $pack['dropped'] ) ? $pack['dropped'] : [];
        $pack['source_stats']     = isset( $pack['source_stats'] ) && is_array( $pack['source_stats'] ) ? $pack['source_stats'] : self::new_source_stats();
        $request['verified_sources'] = isset( $request['verified_sources'] ) && is_array( $request['verified_sources'] ) ? $request['verified_sources'] : [];
        if ( ! isset( $request['evidence_pack'] ) || ! is_array( $request['evidence_pack'] ) ) {
            $request['evidence_pack'] = [];
        }
        if ( ! isset( $request['evidence_pack']['sources'] ) || ! is_array( $request['evidence_pack']['sources'] ) ) {
            $request['evidence_pack']['sources'] = [];
        }

        $date = isset( $options['date'] ) && is_scalar( $options['date'] ) ? trim( (string) $options['date'] ) : '';
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = isset( $pack['date'] ) && is_scalar( $pack['date'] ) ? trim( (string) $pack['date'] ) : '';
        }
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = self::today();
        }
        $exclude_post_id = isset( $options['exclude_post_id'] ) && is_numeric( $options['exclude_post_id'] )
            ? max( 0, (int) $options['exclude_post_id'] )
            : max( 0, (int) ( $options['post_id'] ?? 0 ) );
        $topic = isset( $options['topic'] ) && is_array( $options['topic'] ) ? $options['topic'] : ( isset( $pack['topic'] ) && is_array( $pack['topic'] ) ? $pack['topic'] : [] );
        $terms = self::terms( $topic );

        $seen_urls = [];
        $seen_refs = [];
        $seen_ids  = [];
        $seen_dois = [];
        foreach ( array_merge( $pack['sources'], $pack['verified_sources'], $request['verified_sources'] ) as $existing ) {
            if ( ! is_array( $existing ) ) {
                continue;
            }
            $ref = (string) ( $existing['ref'] ?? '' );
            if ( '' !== $ref ) {
                $seen_refs[ $ref ] = true;
            }
            $rid = sanitize_key( (string) ( $existing['id'] ?? $ref ) );
            if ( '' !== $rid ) {
                $seen_ids[ $rid ] = true;
            }
            $url = trim( (string) ( $existing['url'] ?? '' ) );
            if ( '' !== $url ) {
                $seen_urls[ self::discovery_url_key( $url ) ] = true;
            }
            $doi = strtolower( trim( (string) ( $existing['doi'] ?? '' ) ) );
            if ( '' !== $doi ) {
                $seen_dois[ $doi ] = true;
            }
        }
        $next_web      = 0;
        $next_academic = 0;
        foreach ( array_keys( $seen_refs ) as $existing_ref ) {
            if ( preg_match( '/^web:(\d+)$/', (string) $existing_ref, $m ) ) {
                $next_web = max( $next_web, (int) $m[1] );
            }
            if ( preg_match( '/^academic:(\d+)$/', (string) $existing_ref, $m ) ) {
                $next_academic = max( $next_academic, (int) $m[1] );
            }
        }

        $added       = [];
        $dropped_now = [];
        $cuts_now    = [];

        $drop = function ( string $stat_kind, string $reason, string $label, string $url = '', string $title = '', string $detail = '' ) use ( $tool, &$pack, &$cuts_now, &$dropped_now ): void {
            if ( ! isset( $pack['source_stats'][ $stat_kind ] ) || ! is_array( $pack['source_stats'][ $stat_kind ] ) ) {
                $pack['source_stats'][ $stat_kind ] = [ 'label' => self::source_kind_label( $stat_kind ), 'kept' => 0, 'dropped' => 0, 'reasons' => [], 'notes' => [], 'tiers' => [] ];
            }
            self::stat_drop( $pack['source_stats'], $stat_kind, $reason, 1, self::stat_kind_tier( $stat_kind, $url ) );
            $label = trim( $label );
            if ( '' === $label ) {
                $label = '' !== $title ? $title : $url;
            }
            if ( '' === $label ) {
                $label = 'untitled source';
            }
            $short = function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 160 ) : substr( $label, 0, 160 );
            $item  = 'discovery ' . $tool . ' dropped (' . $reason . '): ' . $short;
            $cut   = [ 'item' => $item, 'reason' => 'no_room', 'detail' => $reason, 'limit' => 0, 'needed' => 1 ];
            if ( '' !== $url ) {
                $cut['url'] = $url;
            }
            $pack['cuts'][] = $cut;
            $cuts_now[]     = $cut;
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::note_material( self::ACTION, $item, 'no_room', 0, 1 );
            }
            $row = [ 'ref' => '', 'url' => $url, 'title' => $title, 'reason' => $reason ];
            if ( '' !== $detail ) {
                $row['detail'] = $detail;
            }
            $pack['dropped'][] = $row;
            $dropped_now[]     = $row;
        };

        $accept = function ( array $prepared ) use ( &$pack, &$request, &$seen_refs, &$seen_ids, &$seen_urls, &$seen_dois, &$next_web, &$next_academic, &$added, &$cuts_now, $drop ): void {
            $source_type = sanitize_key( (string) ( $prepared['source_type'] ?? '' ) );
            $kind        = (string) ( $prepared['kind'] ?? 'internal' );
            $title       = trim( (string) ( $prepared['title'] ?? '' ) );
            $url         = trim( (string) ( $prepared['url'] ?? '' ) );
            $label       = '' !== $title ? $title : $url;
            $stat_map    = [ 'web_search' => 'web', 'academic' => 'academic', 'social_post' => 'social', 'document' => 'document', 'archive' => 'archive' ];
            $stat_kind   = $stat_map[ $source_type ] ?? $kind;
            if ( ! self::is_citable_source_type( $source_type ) ) {
                $drop( $stat_kind, 'not_citable', $label, $url, $title );
                return;
            }
            if ( '' === $url ) {
                $drop( $stat_kind, 'no_public_link', $label, '', $title );
                return;
            }
            $url_key = self::discovery_url_key( $url );
            if ( '' !== $url_key && isset( $seen_urls[ $url_key ] ) ) {
                $drop( $stat_kind, 'duplicate', $label, $url, $title );
                return;
            }
            $doi = strtolower( trim( (string) ( $prepared['doi'] ?? '' ) ) );
            if ( '' !== $doi && isset( $seen_dois[ $doi ] ) ) {
                $drop( $stat_kind, 'duplicate', $label, $url, $title );
                return;
            }
            $fixed_ref = trim( (string) ( $prepared['ref'] ?? '' ) );
            if ( '' !== $fixed_ref && ( isset( $seen_refs[ $fixed_ref ] ) || isset( $seen_ids[ sanitize_key( $fixed_ref ) ] ) ) ) {
                $drop( $stat_kind, 'duplicate', $label, $url, $title );
                return;
            }
            if ( '' !== $fixed_ref ) {
                $ref = $fixed_ref;
            } else {
                $prefix = 'academic' === $source_type ? 'academic' : 'web';
                $n      = 'academic' === $prefix ? $next_academic : $next_web;
                do {
                    $n++;
                    $candidate = $prefix . ':' . $n;
                } while ( isset( $seen_refs[ $candidate ] ) || isset( $seen_ids[ sanitize_key( $candidate ) ] ) );
                if ( 'academic' === $prefix ) {
                    $next_academic = $n;
                } else {
                    $next_web = $n;
                }
                $ref = $candidate;
            }
            $id = sanitize_key( $ref );

            $content = (string) ( $prepared['content'] ?? '' );
            $limit   = max( 1, (int) ( $prepared['limit'] ?? self::WEB_SOURCE_CHARS ) );
            $need    = function_exists( 'mb_strlen' ) ? mb_strlen( $content ) : strlen( $content );
            if ( $need > $limit ) {
                $local_cuts = [];
                $content    = self::clip( $content, $limit, (string) ( $prepared['clip_label'] ?? 'discovery source' ) . ' ' . $ref, $local_cuts );
                foreach ( $local_cuts as $one ) {
                    $pack['cuts'][] = $one;
                    $cuts_now[]     = $one;
                }
            } elseif ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::forget_material( self::ACTION, (string) ( $prepared['clip_label'] ?? 'discovery source' ) . ' ' . $ref );
            }

            $language = sanitize_key( (string) ( $prepared['language'] ?? '' ) );
            $source   = array_merge( [
                'ref'         => $ref,
                'kind'        => $kind,
                'source_type' => $source_type,
                'title'       => $title,
                'url'         => $url,
                'date'        => (string) ( $prepared['date'] ?? '' ),
                'snippet'     => (string) ( $prepared['snippet'] ?? '' ),
                'content'     => $content,
                'quotes'      => [],
                'citable'     => true,
            ], is_array( $prepared['source_extra'] ?? null ) ? $prepared['source_extra'] : [] );
            if ( '' !== $language ) {
                $source['language'] = $language;
            }
            $publisher = trim( (string) ( $prepared['publisher'] ?? '' ) );
            if ( '' === $publisher ) {
                $publisher = self::publisher_for_source( $source_type, $source );
            }
            $verified_row = array_merge( [
                'ref'         => $ref,
                'url'         => $url,
                'title'       => $title,
                'publisher'   => $publisher,
                'date'        => (string) ( $prepared['date'] ?? '' ),
                'source_type' => $source_type,
                'kind'        => $kind,
                'language'    => $language,
            ], is_array( $prepared['verified_extra'] ?? null ) ? $prepared['verified_extra'] : [] );

            $pack['sources'][]          = $source;
            $pack['verified_sources'][] = $verified_row;
            $request['verified_sources'][] = [
                'id'          => $id,
                'title'       => $title,
                'url'         => esc_url_raw( $url ),
                'publisher'   => $publisher,
                'date'        => (string) ( $prepared['date'] ?? '' ),
                'language'    => $language,
                'type'        => sanitize_key( $kind ),
                'source_type' => $source_type,
                'text'        => $content,
            ];
            if ( ! isset( $pack['source_stats'][ $stat_kind ] ) || ! is_array( $pack['source_stats'][ $stat_kind ] ) ) {
                $pack['source_stats'][ $stat_kind ] = [ 'label' => self::source_kind_label( $stat_kind ), 'kept' => 0, 'dropped' => 0, 'reasons' => [], 'notes' => [] ];
            }
            self::stat_keep( $pack['source_stats'], $stat_kind );
            $seen_refs[ $ref ] = true;
            $seen_ids[ $id ]   = true;
            if ( '' !== $url_key ) {
                $seen_urls[ $url_key ] = true;
            }
            if ( '' !== $doi ) {
                $seen_dois[ $doi ] = true;
            }
            $added[] = [
                'ref'         => $ref,
                'id'          => $id,
                'url'         => $url,
                'title'       => $title,
                'source_type' => $source_type,
                'tier'        => self::source_tier( $verified_row ),
            ];
        };

        if ( 'web_search' === $tool ) {
            foreach ( (array) ( $payload['sources'] ?? [] ) as $src ) {
                if ( ! is_array( $src ) ) {
                    continue;
                }
                $url     = trim( (string) ( $src['url'] ?? '' ) );
                $title   = self::clean( (string) ( $src['title'] ?? '' ) );
                $snippet = self::clean( (string) ( $src['snippet'] ?? '' ) );
                $label   = '' !== $title ? $title : $url;
                if ( '' === $url ) {
                    $drop( 'web', 'no_public_link', $label, '', $title );
                    continue;
                }
                if ( isset( $seen_urls[ self::discovery_url_key( $url ) ] ) ) {
                    $drop( 'web', 'duplicate', $label, $url, $title );
                    continue;
                }
                $valid = PressHub_AI_Research_Web_Fetch::validate_url( $url );
                if ( is_wp_error( $valid ) ) {
                    $drop( 'web', 'unsafe_url', $label, $url, $title );
                    continue;
                }
                $content = isset( $src['content'] ) && is_string( $src['content'] ) ? trim( $src['content'] ) : '';
                if ( '' === $content ) {
                    $fetched = PressHub_AI_Research_Web_Fetch::fetch( $url, [ 'post_id' => (int) ( $options['post_id'] ?? $exclude_post_id ), 'date' => $date ] );
                    if ( is_wp_error( $fetched ) ) {
                        $fail = self::fetch_failure_reason( $fetched );
                        $drop( 'web', $fail['reason'], $label, $url, $title, $fail['detail'] );
                        continue;
                    }
                    $content = trim( (string) ( $fetched['text'] ?? '' ) );
                    if ( ! empty( $fetched['url'] ) && is_scalar( $fetched['url'] ) ) {
                        $url = trim( (string) $fetched['url'] );
                    }
                }
                if ( '' === $content ) {
                    $drop( 'web', 'no_page_text', $label, $url, $title );
                    continue;
                }
                $content = PressHub_AI_Web_Search::clean_text( $content );
                if ( '' === $content ) {
                    $drop( 'web', 'empty', $label, $url, $title );
                    continue;
                }
                $lang = self::discovery_language( (string) ( $src['language'] ?? '' ), $title . ' ' . $snippet . ' ' . $content );
                $extra_source = [];
                if ( isset( $src['score'] ) && is_numeric( $src['score'] ) ) {
                    $extra_source['score'] = (float) $src['score'];
                }
                if ( isset( $src['authority'] ) && is_numeric( $src['authority'] ) ) {
                    $extra_source['authority'] = (int) $src['authority'];
                }
                $accept( [
                    'kind' => 'web', 'source_type' => 'web_search', 'title' => $title, 'url' => $url,
                    'date' => sanitize_text_field( (string) ( $src['date'] ?? '' ) ), 'snippet' => $snippet,
                    'content' => $content, 'language' => $lang, 'publisher' => (string) ( $src['publisher'] ?? '' ),
                    'limit' => self::WEB_SOURCE_CHARS, 'clip_label' => 'discovery web source', 'source_extra' => $extra_source,
                ] );
            }
        } elseif ( 'fetch_source' === $tool ) {
            $url     = trim( (string) ( $payload['url'] ?? '' ) );
            $content = trim( (string) ( $payload['text'] ?? '' ) );
            $title   = trim( (string) ( $payload['title'] ?? '' ) );
            if ( '' === $url ) {
                $drop( 'web', 'no_public_link', $title, '', $title );
            } elseif ( is_wp_error( PressHub_AI_Research_Web_Fetch::validate_url( $url ) ) ) {
                $drop( 'web', 'unsafe_url', $title, $url, $title );
            } elseif ( '' === $content ) {
                $drop( 'web', 'no_page_text', $title, $url, $title );
            } else {
                $content = PressHub_AI_Web_Search::clean_text( $content );
                if ( '' === $content ) {
                    $drop( 'web', 'empty', $title, $url, $title );
                } else {
                    if ( '' === $title ) {
                        $parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback when WordPress is not loaded.
                        $host  = self::source_domain( $url );
                        $path  = is_array( $parts ) ? trim( (string) ( $parts['path'] ?? '' ), '/' ) : '';
                        $title = '' !== $host ? $host . ( '' !== $path ? '/' . $path : '' ) : $url;
                    }
                    $lang = self::discovery_language( '', $title . ' ' . $content );
                    $accept( [
                        'kind' => 'web', 'source_type' => 'web_search', 'title' => self::clean( $title ), 'url' => $url,
                        'date' => $date, 'snippet' => '', 'content' => $content, 'language' => $lang,
                        'limit' => self::WEB_SOURCE_CHARS, 'clip_label' => 'discovery web source',
                    ] );
                }
            }
        } elseif ( 'academic_search' === $tool ) {
            foreach ( (array) ( $payload['sources'] ?? [] ) as $src ) {
                if ( ! is_array( $src ) ) {
                    continue;
                }
                $url   = trim( (string) ( $src['url'] ?? '' ) );
                $title = self::clean( (string) ( $src['title'] ?? '' ) );
                $label = '' !== $title ? $title : $url;
                if ( '' === $url ) {
                    $drop( 'academic', 'no_public_link', $label, '', $title );
                    continue;
                }
                if ( is_wp_error( PressHub_AI_Research_Web_Fetch::validate_url( $url ) ) ) {
                    $drop( 'academic', 'unsafe_url', $label, $url, $title );
                    continue;
                }
                $content = trim( (string) ( $src['content'] ?? '' ) );
                if ( '' === $content ) {
                    $content = trim( (string) ( $src['abstract'] ?? '' ) );
                }
                if ( '' === $content ) {
                    $drop( 'academic', 'no_page_text', $label, $url, $title );
                    continue;
                }
                $language = self::discovery_language( (string) ( $src['language'] ?? '' ), $title . ' ' . $content );
                $doi      = strtolower( trim( (string) ( $src['doi'] ?? '' ) ) );
                $source_extra = [];
                foreach ( [ 'authors', 'year', 'venue', 'publisher', 'doi', 'abstract', 'origin' ] as $meta_key ) {
                    if ( isset( $src[ $meta_key ] ) && '' !== $src[ $meta_key ] ) {
                        $source_extra[ $meta_key ] = $src[ $meta_key ];
                    }
                }
                $verified_extra = [];
                foreach ( [ 'doi', 'authors', 'year', 'venue', 'publisher', 'origin' ] as $meta_key ) {
                    if ( isset( $src[ $meta_key ] ) && '' !== $src[ $meta_key ] ) {
                        $verified_extra[ $meta_key ] = $src[ $meta_key ];
                    }
                }
                $accept( [
                    'kind' => 'academic', 'source_type' => 'academic', 'title' => $title, 'url' => $url,
                    'date' => (string) ( $src['date'] ?? '' ), 'snippet' => (string) ( $src['snippet'] ?? '' ),
                    'content' => self::clean( $content ), 'language' => $language, 'doi' => $doi,
                    'publisher' => (string) ( $src['publisher'] ?? ( $src['venue'] ?? '' ) ),
                    'limit' => self::WEB_SOURCE_CHARS, 'clip_label' => 'discovery academic source',
                    'source_extra' => $source_extra, 'verified_extra' => $verified_extra,
                ] );
            }
        } elseif ( 'social_monitor' === $tool ) {
            $posts = array_is_list( $payload ) ? $payload : array_values( $payload );
            foreach ( $posts as $post ) {
                if ( ! is_array( $post ) ) {
                    continue;
                }
                $text  = self::clean( (string) ( $post['text'] ?? '' ) );
                $label = '@' . ltrim( self::clean( (string) ( $post['handle'] ?? '' ) ), '@' ) . ' (' . self::clean( (string) ( $post['platform'] ?? '' ) ) . ')';
                if ( '' === $text ) {
                    $drop( 'social', 'empty', $label, '', $label );
                    continue;
                }
                if ( $terms ) {
                    $haystack = $text . ' ' . self::clean( (string) ( $post['platform'] ?? '' ) ) . ' ' . self::clean( (string) ( $post['handle'] ?? '' ) );
                    if ( self::relevance_score( $haystack, $terms ) < 1 ) {
                        $drop( 'social', 'not_relevant', $label, '', $label );
                        continue;
                    }
                }
                $url = trim( (string) ( $post['url'] ?? '' ) );
                if ( '' === $url ) {
                    $drop( 'social', 'no_public_link', $label, '', $label );
                    continue;
                }
                if ( is_wp_error( PressHub_AI_Research_Web_Fetch::validate_url( $url ) ) ) {
                    $drop( 'social', 'unsafe_url', $label, $url, $label );
                    continue;
                }
                $id_raw = trim( (string) ( $post['id'] ?? '' ) );
                if ( '' === $id_raw ) {
                    $id_raw = substr( md5( $url ), 0, 8 );
                }
                $ts   = (int) ( $post['created_ts'] ?? 0 );
                $lang = self::discovery_language( (string) ( $post['language'] ?? '' ), $text );
                $accept( [
                    'kind' => 'internal', 'source_type' => 'social_post', 'ref' => 'social:' . $id_raw,
                    'title' => $label, 'url' => $url, 'date' => $ts > 0 ? gmdate( 'Y-m-d', $ts ) : $date,
                    'snippet' => '', 'content' => $text, 'language' => $lang, 'publisher' => '',
                    'limit' => self::INTERNAL_SOURCE_CHARS, 'clip_label' => 'discovery social post',
                ] );
            }
        } elseif ( 'document_portal' === $tool ) {
            $docs = array_is_list( $payload ) ? $payload : array_values( $payload );
            foreach ( $docs as $doc ) {
                if ( ! is_array( $doc ) ) {
                    continue;
                }
                $title = self::clean( (string) ( $doc['title'] ?? '' ) );
                $label = '' !== $title ? $title : (string) ( $doc['source_name'] ?? '' );
                if ( '' === $title ) {
                    $drop( 'document', 'empty', $label, '', $label );
                    continue;
                }
                if ( $terms ) {
                    $haystack = $title . ' ' . self::clean( (string) ( $doc['source_name'] ?? '' ) );
                    if ( self::relevance_score( $haystack, $terms ) < 1 ) {
                        $drop( 'document', 'not_relevant', $label, '', $title );
                        continue;
                    }
                }
                $id   = trim( (string) ( $doc['id'] ?? '' ) );
                $prefix = class_exists( 'PressHub_AI_Document_Portal' ) && defined( 'PressHub_AI_Document_Portal::OPTION_BODY_PREFIX' ) ? (string) PressHub_AI_Document_Portal::OPTION_BODY_PREFIX : 'presshub_ai_document_portal_body_';
                $body = isset( $doc['text'] ) && '' !== trim( (string) $doc['text'] )
                    ? (string) $doc['text']
                    : ( '' !== $id ? (string) get_option( $prefix . $id, '' ) : '' );
                $body = trim( $body );
                if ( '' === $body ) {
                    $drop( 'document', 'empty', $label, (string) ( $doc['url'] ?? '' ), $title );
                    continue;
                }
                $url = trim( (string) ( $doc['url'] ?? '' ) );
                if ( '' === $url ) {
                    $drop( 'document', 'no_public_link', $label, '', $title );
                    continue;
                }
                if ( is_wp_error( PressHub_AI_Research_Web_Fetch::validate_url( $url ) ) ) {
                    $drop( 'document', 'unsafe_url', $label, $url, $title );
                    continue;
                }
                if ( '' === $id ) {
                    $id = substr( md5( $url ), 0, 8 );
                }
                $ts   = (int) ( $doc['ingested_ts'] ?? 0 );
                $lang = self::discovery_language( '', $title . ' ' . $body );
                $accept( [
                    'kind' => 'internal', 'source_type' => 'document', 'ref' => 'document:' . $id,
                    'title' => $title, 'url' => $url, 'date' => $ts > 0 ? gmdate( 'Y-m-d', $ts ) : $date,
                    'snippet' => self::clean( (string) ( $doc['source_name'] ?? '' ) ), 'content' => self::clean( $body ),
                    'language' => $lang, 'publisher' => self::clean( (string) ( $doc['source_name'] ?? '' ) ),
                    'limit' => self::INTERNAL_SOURCE_CHARS, 'clip_label' => 'discovery document',
                ] );
            }
        } elseif ( 'archive_search' === $tool ) {
            $items = isset( $payload['results'] ) && is_array( $payload['results'] ) ? $payload['results'] : ( array_is_list( $payload ) ? $payload : array_values( $payload ) );
            foreach ( $items as $item ) {
                if ( ! is_array( $item ) ) {
                    continue;
                }
                $pid   = (int) ( $item['id'] ?? 0 );
                $title = self::clean( (string) ( $item['title'] ?? '' ) );
                if ( $pid <= 0 ) {
                    $drop( 'archive', 'empty', $title, '', $title );
                    continue;
                }
                if ( $pid === $exclude_post_id ) {
                    $drop( 'archive', 'current_article', $title, '', $title );
                    continue;
                }
                $post = function_exists( 'get_post' ) ? get_post( $pid ) : null;
                if ( ! $post ) {
                    $drop( 'archive', 'not_public', $title, '', $title );
                    continue;
                }
                $status = (string) ( is_object( $post ) ? ( $post->post_status ?? '' ) : ( $post['post_status'] ?? '' ) );
                $ptype  = (string) ( is_object( $post ) ? ( $post->post_type ?? '' ) : ( $post['post_type'] ?? '' ) );
                if ( '' !== $status && 'publish' !== $status ) {
                    $drop( 'archive', 'not_published', $title, '', $title );
                    continue;
                }
                if ( '' !== $ptype && 'post' !== $ptype ) {
                    $drop( 'archive', 'not_research_article', $title, '', $title );
                    continue;
                }
                if ( '' === $title ) {
                    $title = self::clean( (string) ( is_object( $post ) ? ( $post->post_title ?? '' ) : ( $post['post_title'] ?? '' ) ) );
                }
                $body = (string) ( is_object( $post ) ? ( $post->post_content ?? '' ) : ( $post['post_content'] ?? '' ) );
                $body = trim( PressHub_AI_Research_Web_Fetch::strip_html( $body ) );
                $content = trim( $title . ( '' !== $body ? "\n" . $body : '' ) );
                if ( '' === $content ) {
                    $drop( 'archive', 'empty', $title, '', $title );
                    continue;
                }
                $url = function_exists( 'get_permalink' ) ? (string) get_permalink( $pid ) : (string) ( $item['url'] ?? '' );
                if ( '' === $url || is_wp_error( PressHub_AI_Research_Web_Fetch::validate_url( $url ) ) ) {
                    $drop( 'archive', '' === $url ? 'no_public_link' : 'unsafe_url', $title, $url, $title );
                    continue;
                }
                $item_date = (string) ( $item['date'] ?? '' );
                if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $item_date ) ) {
                    $pd = (string) ( is_object( $post ) ? ( $post->post_date ?? '' ) : ( $post['post_date'] ?? '' ) );
                    $item_date = preg_match( '/^\d{4}-\d{2}-\d{2}/', $pd ) ? substr( $pd, 0, 10 ) : $date;
                }
                $lang = self::discovery_language( '', $content );
                $accept( [
                    'kind' => 'internal', 'source_type' => 'archive', 'ref' => 'archive:' . $pid,
                    'title' => $title, 'url' => $url, 'date' => $item_date, 'snippet' => '',
                    'content' => $content, 'language' => $lang, 'publisher' => 'PressHub',
                    'limit' => self::INTERNAL_SOURCE_CHARS, 'clip_label' => 'discovery archive post',
                ] );
            }
        }

        return [
            'pack'    => $pack,
            'request' => $request,
            'added'   => $added,
            'dropped' => $dropped_now,
            'cuts'    => $cuts_now,
        ];
    }

    /** Latest token log row id (0 when token logging is unavailable). */
    private static function latest_token_log_id(): int {
        if ( ! class_exists( 'PressHub_AI_Token_Logger' ) ) {
            return 0;
        }
        $logs  = PressHub_AI_Token_Logger::get_logs( [ 'per_page' => 1, 'page' => 1 ] );
        $first = $logs['items'][0] ?? null;
        return is_array( $first ) ? (int) ( $first['id'] ?? 0 ) : 0;
    }

    /** Cost of PDF reader token rows after a token log id. */
    private static function pdf_cost_since( int $after_id ): float {
        if ( ! class_exists( 'PressHub_AI_Token_Logger' ) || ! class_exists( 'PressHub_AI_Research_Web_Fetch' ) ) {
            return 0.0;
        }
        $logs  = PressHub_AI_Token_Logger::get_logs( [ 'per_page' => 200, 'page' => 1 ] );
        $total = 0.0;
        foreach ( (array) ( $logs['items'] ?? [] ) as $row ) {
            if ( (int) ( $row['id'] ?? 0 ) > $after_id && PressHub_AI_Research_Web_Fetch::PDF_ACTION === (string) ( $row['action_trigger'] ?? '' ) ) {
                $total += (float) ( $row['cost_usd'] ?? 0.0 );
            }
        }
        return round( $total, 6 );
    }

    /**
     * Map a safe-fetch WP_Error to the recorded drop reason and detail (#564):
     * consent/paywall pages get their own reason; PDF limit/extraction failures
     * stay no_page_text with the specific detail.
     *
     * @return array{reason:string,detail:string}
     */
    public static function fetch_failure_reason( WP_Error $error ): array {
        $code = (string) $error->get_error_code();
        if ( 'consent_wall_or_paywall' === $code ) {
            $data = $error->get_error_data();
            return [ 'reason' => 'consent_or_paywall', 'detail' => is_array( $data ) ? (string) ( $data['subtype'] ?? '' ) : '' ];
        }
        return [ 'reason' => 'no_page_text', 'detail' => $code ];
    }

    public static function today(): string {
        return function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', time() ) : gmdate( 'Y-m-d' );
    }

    /** Source kinds tracked on the Briefing Hub (kept / dropped and why). */
    public static function source_kind_labels(): array {
        return [
            'web'           => __( 'Web sources', 'presshub-ai-editor' ),
            'archive'       => __( 'Own published articles', 'presshub-ai-editor' ),
            'social'        => __( 'Social posts', 'presshub-ai-editor' ),
            'memory'        => __( 'Memory', 'presshub-ai-editor' ),
            'dossier'       => __( 'Dossier stories', 'presshub-ai-editor' ),
            'press_release' => __( 'Press releases', 'presshub-ai-editor' ),
            'document'      => __( 'Documents', 'presshub-ai-editor' ),
            'trending'      => __( 'Trending signals', 'presshub-ai-editor' ),
            'academic'      => __( 'Academic papers', 'presshub-ai-editor' ),
            'correction'    => __( 'Editor corrections', 'presshub-ai-editor' ),
            'ledger'        => __( 'Recent research ledger', 'presshub-ai-editor' ),
        ];
    }

    /** Human label of a source kind key. */
    public static function source_kind_label( string $kind ): string {
        $labels = self::source_kind_labels();
        return (string) ( $labels[ $kind ] ?? $kind );
    }

    /** Human label of a drop or citation reason code. */
    public static function source_reason_label( string $reason ): string {
        $labels = [
            'not_relevant'                => __( 'none matched the topic', 'presshub-ai-editor' ),
            'no_public_link'              => __( 'no public link', 'presshub-ai-editor' ),
            'unsafe_url'                  => __( 'unsafe link', 'presshub-ai-editor' ),
            'no_page_text'                => __( 'no page text', 'presshub-ai-editor' ),
            'website_cap'                 => __( 'over the per-website limit', 'presshub-ai-editor' ),
            'max_sources'                 => __( 'over the sources limit', 'presshub-ai-editor' ),
            'max_items'                   => __( 'over the item limit', 'presshub-ai-editor' ),
            'low_score'                   => __( 'low relevance score', 'presshub-ai-editor' ),
            'current_article'             => __( 'this article itself', 'presshub-ai-editor' ),
            'empty'                       => __( 'empty text', 'presshub-ai-editor' ),
            'not_linked'                  => __( 'not tied to a published PressHub article', 'presshub-ai-editor' ),
            'linked_article_not_published'=> __( 'linked article is no longer published', 'presshub-ai-editor' ),
            'not_published'               => __( 'not published', 'presshub-ai-editor' ),
            'not_public'                  => __( 'not public', 'presshub-ai-editor' ),
            'not_research_article'        => __( 'linked record is not a PressHub article', 'presshub-ai-editor' ),
            'citable_via_article'         => __( 'citable through its published PressHub article', 'presshub-ai-editor' ),
            'duplicate'                   => __( 'duplicate DOI or record', 'presshub-ai-editor' ),
        ];
        return (string) ( $labels[ $reason ] ?? $reason );
    }

    /** Fresh per-kind stats structure. */
    private static function new_source_stats(): array {
        $stats = [];
        foreach ( self::source_kind_labels() as $key => $label ) {
            $stats[ $key ] = [
                'label'   => $label,
                'kept'    => 0,
                'dropped' => 0,
                'reasons' => [],
                'notes'   => [],
                'tiers'   => [],
            ];
        }
        return $stats;
    }

    private static function stat_keep( array &$stats, string $kind, int $count = 1 ): void {
        if ( ! isset( $stats[ $kind ] ) ) {
            $stats[ $kind ] = [ 'label' => self::source_kind_label( $kind ), 'kept' => 0, 'dropped' => 0, 'reasons' => [], 'notes' => [], 'tiers' => [] ];
        }
        $stats[ $kind ]['kept'] = (int) ( $stats[ $kind ]['kept'] ?? 0 ) + max( 0, $count );
    }

    private static function stat_drop( array &$stats, string $kind, string $reason, int $count = 1, string $tier = '' ): void {
        if ( $count <= 0 ) {
            return;
        }
        if ( ! isset( $stats[ $kind ] ) ) {
            $stats[ $kind ] = [ 'label' => self::source_kind_label( $kind ), 'kept' => 0, 'dropped' => 0, 'reasons' => [], 'notes' => [], 'tiers' => [] ];
        }
        $stats[ $kind ]['dropped'] = (int) ( $stats[ $kind ]['dropped'] ?? 0 ) + $count;
        $reason = '' !== $reason ? $reason : 'not_relevant';
        $stats[ $kind ]['reasons'][ $reason ] = (int) ( $stats[ $kind ]['reasons'][ $reason ] ?? 0 ) + $count;
        if ( '' === $tier ) {
            $tier = self::stat_kind_tier( $kind );
        }
        if ( '' !== $tier && in_array( $tier, self::SOURCE_TIERS, true ) ) {
            if ( ! isset( $stats[ $kind ]['tiers'] ) || ! is_array( $stats[ $kind ]['tiers'] ) ) {
                $stats[ $kind ]['tiers'] = [];
            }
            $stats[ $kind ]['tiers'][ $tier ] = (int) ( $stats[ $kind ]['tiers'][ $tier ] ?? 0 ) + $count;
        }
    }

    private static function stat_note( array &$stats, string $kind, string $reason, int $count = 1 ): void {
        if ( $count <= 0 ) {
            return;
        }
        if ( ! isset( $stats[ $kind ] ) ) {
            $stats[ $kind ] = [ 'label' => self::source_kind_label( $kind ), 'kept' => 0, 'dropped' => 0, 'reasons' => [], 'notes' => [] ];
        }
        $stats[ $kind ]['notes'][ $reason ] = (int) ( $stats[ $kind ]['notes'][ $reason ] ?? 0 ) + $count;
    }

    /** Stats stored in a pack, or derived from its sources for older/simple packs. */
    public static function pack_source_stats( array $pack ): array {
        if ( isset( $pack['source_stats'] ) && is_array( $pack['source_stats'] ) && $pack['source_stats'] ) {
            return $pack['source_stats'];
        }
        $stats = self::new_source_stats();
        $map   = [
            'web_search'    => 'web',
            'archive'       => 'archive',
            'academic'      => 'academic',
            'social_post'   => 'social',
            'memory'        => 'memory',
            'dossier_story' => 'dossier',
            'press_release' => 'press_release',
            'document'      => 'document',
            'trending'      => 'trending',
            'correction'    => 'correction',
            'ledger'        => 'ledger',
        ];
        foreach ( (array) ( $pack['sources'] ?? [] ) as $source ) {
            if ( ! is_array( $source ) ) {
                continue;
            }
            $kind = $map[ (string) ( $source['source_type'] ?? '' ) ] ?? '';
            if ( '' !== $kind ) {
                self::stat_keep( $stats, $kind );
            }
        }
        return $stats;
    }

    /** Register the WP-CLI evidence preview command. */
    public static function register_cli(): void {
        if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
            WP_CLI::add_command( 'presshub research evidence', [ __CLASS__, 'cli_evidence' ] );
        }
    }

    /**
     * `wp presshub research evidence <query> [<query>...] [--date=YYYY-MM-DD]
     * [--story-key=key] [--memory-query=text] [--wait=seconds] [--no-fetch]`
     * — operator preview of one topic's evidence pack. No post, no AI call,
     * no ledger change. Default waits 0 seconds for memory recall (pass
     * --wait=600 to wait as a real run would with the default setting).
     *
     * @param array $args       Positional queries.
     * @param array $assoc_args Flags.
     */
    public static function cli_evidence( array $args, array $assoc_args ): void {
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
            WP_CLI::error( 'Please give at least one search query: wp presshub research evidence "<query>"' );
            return;
        }
        $date = isset( $assoc_args['date'] ) ? trim( (string) $assoc_args['date'] ) : self::today();
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            WP_CLI::error( 'Please give the date as YYYY-MM-DD: wp presshub research evidence "<query>" --date=YYYY-MM-DD' );
            return;
        }
        $title = trim( implode( ' ', $queries ) );
        $slug  = sanitize_title( $title );
        if ( '' === $slug ) {
            $slug = 'topic';
        }
        $story_key = isset( $assoc_args['story-key'] ) ? sanitize_title( (string) $assoc_args['story-key'] ) : $slug;
        $memory_query = isset( $assoc_args['memory-query'] ) ? trim( (string) $assoc_args['memory-query'] ) : '';
        $memory_queries = '' !== $memory_query ? [ $memory_query ] : $queries;
        $wait = isset( $assoc_args['wait'] ) ? max( 0, (int) $assoc_args['wait'] ) : 0;
        $topic = [
            'slug'                 => $slug,
            'title'                => $title,
            'angle'                => '',
            'story_key'            => $story_key,
            'key_questions'        => [],
            'web_queries'          => $queries,
            'hindsight_queries'    => $memory_queries,
            'matched_dossier_keys' => '' !== $story_key ? [ $story_key ] : [],
            'matched_entities'     => [],
            'whats_new'            => '',
        ];
        $options = [ 'date' => $date, 'wait_seconds' => $wait, 'fetch_pages' => ! isset( $assoc_args['no-fetch'] ) ];
        $pack    = self::build( $topic, $options );
        if ( is_wp_error( $pack ) ) {
            WP_CLI::error( $pack->get_error_code() . ': ' . $pack->get_error_message() );
            return;
        }
        if ( ! empty( $pack['cuts'] ) && class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            // No AI call follows the preview, so its cuts are logged here.
            PressHub_AI_Knowledge_Cuts::log( 'material', self::ACTION, $pack['cuts'] );
        }
        foreach ( explode( "\n", self::format_cli_result( $pack ) ) as $line ) {
            WP_CLI::log( $line );
        }
        WP_CLI::success( 'Research evidence preview complete.' );
    }

    /** Plain-text preview of an evidence pack for the server console. */
    public static function format_cli_result( array $pack ): string {
        $sources   = (array) ( $pack['sources'] ?? [] );
        $web_count = 0;
        $internal  = 0;
        foreach ( $sources as $s ) {
            if ( 'web' === ( $s['kind'] ?? '' ) ) {
                $web_count++;
            } else {
                $internal++;
            }
        }
        $lines   = [];
        $lines[] = sprintf( 'Research evidence for %s: %s', (string) ( $pack['date'] ?? '' ), (string) ( $pack['topic']['title'] ?? '' ) );
        $search  = (array) ( $pack['search'] ?? [] );
        $lines[] = sprintf(
            'Provider: %s · queries: %d · dropped by search: %d',
            (string) ( $search['provider'] ?? '' ),
            count( (array) ( $search['queries_run'] ?? [] ) ),
            count( (array) ( $search['dropped'] ?? [] ) )
        );
        if ( ! empty( $search['language_counts'] ) && is_array( $search['language_counts'] ) ) {
            $lang_bits = [];
            foreach ( $search['language_counts'] as $code => $count ) {
                $lang_bits[] = $code . '=' . (int) $count;
            }
            $lines[] = 'Source languages: ' . implode( ', ', $lang_bits );
        }
        foreach ( (array) ( $search['warnings'] ?? [] ) as $warning ) {
            if ( is_array( $warning ) && ! empty( $warning['message'] ) ) {
                $lines[] = 'Warning: ' . (string) $warning['message'];
            }
        }
        $lines[] = 'Web sources: ' . $web_count;
        $lines[] = 'Internal sources: ' . $internal;
        $lines[] = 'Verified sources: ' . count( (array) ( $pack['verified_sources'] ?? [] ) );
        $memory  = (array) ( $pack['memory'] ?? [] );
        $lines[] = sprintf(
            'Memory: %s · keys: %d · missing: %d · memories: %d',
            ! empty( $memory['enabled'] ) ? 'enabled' : 'disabled',
            count( (array) ( $memory['keys'] ?? [] ) ),
            count( (array) ( $memory['missing'] ?? [] ) ),
            (int) ( $memory['count'] ?? 0 )
        );
        $lines[] = 'Quotes dropped: ' . (int) ( $pack['quotes_dropped'] ?? 0 );
        $lines[] = 'Sources dropped: ' . count( (array) ( $pack['dropped'] ?? [] ) );
        $lines[] = 'Cuts: ' . count( (array) ( $pack['cuts'] ?? [] ) );
        $lines[] = 'Sources:';
        foreach ( $sources as $s ) {
            $lines[] = sprintf(
                '- [%s] (%s) %s%s (%d chars)',
                (string) ( $s['ref'] ?? '' ),
                (string) ( $s['source_type'] ?? '' ),
                (string) ( $s['title'] ?? '' ),
                '' !== (string) ( $s['url'] ?? '' ) ? ' — ' . (string) $s['url'] : '',
                function_exists( 'mb_strlen' ) ? mb_strlen( (string) ( $s['content'] ?? '' ) ) : strlen( (string) ( $s['content'] ?? '' ) )
            );
        }
        if ( ! empty( $memory['missing'] ) ) {
            $lines[] = 'Missing memory keys: ' . implode( ', ', array_map( 'strval', (array) $memory['missing'] ) );
        }
        foreach ( (array) ( $pack['dropped'] ?? [] ) as $d ) {
            $lines[] = sprintf( '- dropped [%s] %s (%s)', (string) ( $d['reason'] ?? '' ), (string) ( $d['url'] ?? '' ), (string) ( $d['title'] ?? '' ) );
        }
        if ( ! empty( $pack['cuts'] ) ) {
            $lines[] = 'Cuts:';
            foreach ( (array) $pack['cuts'] as $c ) {
                $lines[] = sprintf(
                    '- [%s] %s (limit %d, needed %d)',
                    (string) ( $c['reason'] ?? '' ),
                    (string) ( $c['item'] ?? '' ),
                    (int) ( $c['limit'] ?? 0 ),
                    (int) ( $c['needed'] ?? 0 )
                );
            }
        }
        return implode( "\n", $lines );
    }

    /**
     * Build one topic's evidence pack.
     *
     * @param array $topic   Topic as designed in #427 §4.2: slug/topic_key,
     *                       title, angle, story_key, web_queries,
     *                       hindsight_queries, matched_dossier_keys,
     *                       matched_entities, key_questions, whats_new.
     * @param array $options date, wait_seconds (null = memory wait setting),
     *                       fetch_pages (default true).
     * @return array|WP_Error
     */
    public static function build( array $topic, array $options = [] ) {
        $date = isset( $options['date'] ) && is_scalar( $options['date'] )
            ? trim( (string) $options['date'] )
            : ( isset( $topic['date'] ) && is_scalar( $topic['date'] ) ? trim( (string) $topic['date'] ) : self::today() );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return new WP_Error( 'research_invalid_date', __( 'Invalid research date.', 'presshub-ai-editor' ) );
        }
        if ( ! class_exists( 'PressHub_AI_Web_Search' ) || ! class_exists( 'PressHub_AI_Research_Web_Fetch' ) ) {
            return new WP_Error( 'research_search_unavailable', __( 'The web search layer is not available.', 'presshub-ai-editor' ) );
        }
        $query_entries = PressHub_AI_Web_Search::normalize_queries( (array) ( $topic['web_queries'] ?? [] ) );
        if ( empty( $query_entries ) ) {
            return new WP_Error( 'research_no_queries', __( 'A research topic needs at least one web search query.', 'presshub-ai-editor' ) );
        }
        $query_check = PressHub_AI_Web_Search::validate_query_entries( $query_entries, PressHub_AI_Settings_Storage::get_research_max_queries_per_topic() );
        if ( is_wp_error( $query_check ) ) {
            self::log( 'error', 'Research evidence: web queries do not match the search language settings.', [
                'action'     => self::ACTION,
                'date'       => $date,
                'topic_key'  => sanitize_title( (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) ) ),
                'error_code' => $query_check->get_error_code(),
            ] );
            return new WP_Error( 'research_invalid_queries', $query_check->get_error_message(), [ 'reason' => $query_check->get_error_code() ] );
        }
        // #564: primary-source queries (Optional) are marked primary so the
        // tier/language router sends them to DeepSeek; they join the search
        // just like web queries.
        $primary_entries = PressHub_AI_Web_Search::normalize_queries( (array) ( $topic['primary_queries'] ?? [] ) );
        if ( ! empty( $primary_entries ) ) {
            foreach ( $primary_entries as $pi => $entry ) {
                $primary_entries[ $pi ]['primary'] = true;
            }
            $primary_check = PressHub_AI_Web_Search::validate_query_entries( $primary_entries, 0 );
            if ( is_wp_error( $primary_check ) ) {
                self::log( 'error', 'Research evidence: primary queries do not match the search language settings.', [
                    'action'     => self::ACTION,
                    'date'       => $date,
                    'topic_key'  => sanitize_title( (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) ) ),
                    'error_code' => $primary_check->get_error_code(),
                ] );
                return new WP_Error( 'research_invalid_queries', $primary_check->get_error_message(), [ 'reason' => $primary_check->get_error_code() ] );
            }
        }
        $search_entries = array_merge( $query_entries, $primary_entries );

        $slug      = sanitize_title( (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? ( $topic['title'] ?? '' ) ) ) );
        if ( '' === $slug ) {
            $slug = 'topic';
        }
        $story_key = sanitize_title( (string) ( $topic['story_key'] ?? '' ) );
        $title     = trim( (string) ( $topic['title'] ?? '' ) );
        $terms     = self::terms( $topic );
        $identity_terms = self::identity_terms( $topic );
        $matched_keys = self::string_list( $topic['matched_dossier_keys'] ?? [] );

        $cuts            = [];
        $sources         = [];
        $dropped         = [];
        $verified        = [];
        $quotes_dropped  = 0;
        $search_dropped  = [];
        $search_warnings = [];
        $language_counts = [];
        $source_stats    = self::new_source_stats();
        $exclude_post_id = isset( $options['exclude_post_id'] ) && is_numeric( $options['exclude_post_id'] )
            ? max( 0, (int) $options['exclude_post_id'] )
            : max( 0, (int) ( $topic['post_id'] ?? 0 ) );
        $archive_by_post_id = [];

        $record_post_id = isset( $options['post_id'] ) && is_numeric( $options['post_id'] )
            ? max( 0, (int) $options['post_id'] )
            : $exclude_post_id;
        $pdf_cost_start = self::latest_token_log_id();

        // ------------------------------------------------------------------
        // 1. Web search results (Slice 1) + page text + balanced language turns.
        // ------------------------------------------------------------------
        $search = PressHub_AI_Web_Search::search( $search_entries, [ 'defer_selection' => true ] );
        if ( is_wp_error( $search ) ) {
            self::log( 'error', 'Research evidence: web search failed; the topic cannot proceed.', [
                'action'     => self::ACTION,
                'date'       => $date,
                'topic_key'  => $slug,
                'error_code' => $search->get_error_code(),
            ] );
            return $search;
        }
        $fetch_pages    = ! array_key_exists( 'fetch_pages', $options ) || (bool) $options['fetch_pages'];
        $search_dropped = [];
        if ( isset( $search['dropped'] ) && is_array( $search['dropped'] ) ) {
            foreach ( $search['dropped'] as $sd ) {
                if ( is_array( $sd ) ) {
                    if ( isset( $sd['title'] ) && is_scalar( $sd['title'] ) ) {
                        $sd['title'] = self::clean( (string) $sd['title'] );
                    }
                    if ( isset( $sd['url'] ) && is_scalar( $sd['url'] ) ) {
                        $sd['url'] = trim( (string) $sd['url'] );
                    }
                    $search_dropped[] = $sd;
                }
            }
        }
        $supported_langs = PressHub_AI_Web_Search::supported_languages();
        $candidates      = [];
        $candidate_index = 0;
        foreach ( (array) ( $search['sources'] ?? [] ) as $src ) {
            if ( ! is_array( $src ) ) {
                continue;
            }
            $candidate_index++;
            $url = isset( $src['url'] ) && is_scalar( $src['url'] ) ? trim( (string) $src['url'] ) : '';
            if ( '' === $url ) {
                continue;
            }
            $src_title   = isset( $src['title'] ) && is_scalar( $src['title'] ) ? self::clean( (string) $src['title'] ) : '';
            $src_snippet = isset( $src['snippet'] ) && is_scalar( $src['snippet'] ) ? self::clean( (string) $src['snippet'] ) : '';
            $src_date    = isset( $src['date'] ) && is_scalar( $src['date'] ) ? trim( (string) $src['date'] ) : '';
            $url_check   = PressHub_AI_Research_Web_Fetch::validate_url( $url );
            if ( is_wp_error( $url_check ) ) {
                $search_dropped[] = PressHub_AI_Web_Search::dropped_entry( [ 'title' => $src_title, 'url' => $url ], 'unsafe_url' );
                self::log( 'warning', 'Research evidence: web source dropped by the safe link check before taking a slot.', [
                    'action'     => self::ACTION,
                    'date'       => $date,
                    'topic_key'  => $slug,
                    'error_code' => $url_check->get_error_code(),
                ] );
                continue;
            }
            $content = isset( $src['content'] ) && is_string( $src['content'] ) ? trim( $src['content'] ) : '';
            $lang    = isset( $src['language'] ) && is_scalar( $src['language'] ) ? sanitize_key( (string) $src['language'] ) : '';
            if ( '' === $lang || ! in_array( $lang, $supported_langs, true ) ) {
                $detected = PressHub_AI_Web_Search::detect_language( $src_title . ' ' . $src_snippet . ' ' . $content );
                $lang     = '' !== $detected ? $detected : 'unknown';
            }
            $candidates[] = [
                'index'      => $candidate_index,
                'title'      => $src_title,
                'url'        => $url,
                'date'       => $src_date,
                'snippet'    => $src_snippet,
                'content'    => $content,
                'language'   => $lang,
                'score'      => isset( $src['score'] ) && is_numeric( $src['score'] ) ? (float) $src['score'] : null,
                'authority'  => isset( $src['authority'] ) && is_numeric( $src['authority'] ) ? (int) $src['authority'] : null,
                'tier'       => self::source_tier( [ 'source_type' => 'web_search', 'url' => $url ] ),
            ];
        }

        // #536 slice 3: language-balanced ordering stays helpful, but the
        // source caps and per-website cap are editorial guidance, not drops.
        // Only hard rules (safe URL, page text, citable allowlist) drop sources.
        $selected_langs = PressHub_AI_Settings_Storage::get_research_search_languages();
        $extra_langs    = PressHub_AI_Settings_Storage::research_extra_search_languages();
        $query_langs    = [];
        foreach ( $query_entries as $entry ) {
            $ql = sanitize_key( (string) ( $entry['language'] ?? '' ) );
            if ( '' !== $ql ) {
                $query_langs[ $ql ] = true;
            }
        }
        $turn_langs = [];
        foreach ( array_unique( array_merge( $selected_langs, $extra_langs ) ) as $lang ) {
            if ( isset( $query_langs[ $lang ] ) || in_array( $lang, $selected_langs, true ) ) {
                $turn_langs[] = $lang;
            }
        }
        // #554 slice 2: tier-rank candidates so primary, official, academic,
        // international and social sources come before daily_news_outlet
        // sources; language balancing stays within each tier. No hard drop.
        $tier_order = [ 'primary_official' => 0, 'academic' => 1, 'international_media' => 2, 'social_primary' => 3, 'archive' => 4, 'daily_news_outlet' => 5 ];
        $buckets    = [];
        foreach ( $candidates as $cand ) {
            $tier = (string) ( $cand['tier'] ?? 'international_media' );
            if ( ! isset( $tier_order[ $tier ] ) ) {
                $tier = 'international_media';
            }
            $lang = (string) $cand['language'];
            if ( 'unknown' === $lang || ! in_array( $lang, $turn_langs, true ) ) {
                $buckets[ $tier ]['unknown'][] = $cand;
            } else {
                $buckets[ $tier ]['langs'][ $lang ][] = $cand;
            }
        }
        $sort_group = static function ( array &$list ): void {
            usort( $list, static function ( $a, $b ) {
                $sa = null !== $a['score'] ? (float) $a['score'] : -1.0;
                $sb = null !== $b['score'] ? (float) $b['score'] : -1.0;
                if ( $sa !== $sb ) {
                    return $sa < $sb ? 1 : -1;
                }
                return (int) $a['index'] <=> (int) $b['index'];
            } );
        };
        $ordered = [];
        foreach ( array_keys( $tier_order ) as $tier ) {
            if ( empty( $buckets[ $tier ] ) ) {
                continue;
            }
            foreach ( $turn_langs as $lang ) {
                if ( ! empty( $buckets[ $tier ]['langs'][ $lang ] ) ) {
                    $sort_group( $buckets[ $tier ]['langs'][ $lang ] );
                }
            }
            if ( ! empty( $buckets[ $tier ]['unknown'] ) ) {
                $sort_group( $buckets[ $tier ]['unknown'] );
            }
            while ( true ) {
                $picked = false;
                foreach ( $turn_langs as $lang ) {
                    if ( ! empty( $buckets[ $tier ]['langs'][ $lang ] ) ) {
                        $ordered[] = array_shift( $buckets[ $tier ]['langs'][ $lang ] );
                        $picked    = true;
                    }
                }
                if ( ! $picked ) {
                    break;
                }
            }
            foreach ( (array) ( $buckets[ $tier ]['unknown'] ?? [] ) as $cand ) {
                $ordered[] = $cand;
            }
        }
        $selected = $ordered;
        $selection_drops = [];
        $leftover        = 0;
        $website_cap_drops = [];
        $web_index = 0;
        $website_counts = [];
        $language_website_sets = [];
        foreach ( $selected as $cand ) {
            $url     = (string) $cand['url'];
            $content = (string) $cand['content'];
            $fetch_error = null;
            if ( '' === $content && $fetch_pages ) {
                $fetched = PressHub_AI_Research_Web_Fetch::fetch( $url, [ 'post_id' => $record_post_id, 'date' => $date ] );
                if ( is_wp_error( $fetched ) ) {
                    $fetch_error = $fetched;
                    self::log( 'warning', 'Research evidence: safe page fetch failed; the source has no page text.', [
                        'action'     => self::ACTION,
                        'ref'        => 'web:candidate-' . (int) $cand['index'],
                        'error_code' => $fetched->get_error_code(),
                    ] );
                } else {
                    $content = trim( (string) ( $fetched['text'] ?? '' ) );
                    if ( ! empty( $fetched['url'] ) && is_scalar( $fetched['url'] ) ) {
                        $url = trim( (string) $fetched['url'] );
                    }
                }
            }
            if ( '' === $content ) {
                $fail     = $fetch_error instanceof WP_Error ? self::fetch_failure_reason( $fetch_error ) : [ 'reason' => 'no_page_text', 'detail' => '' ];
                $drop_row = [ 'ref' => 'web:candidate-' . (int) $cand['index'], 'url' => $url, 'title' => (string) $cand['title'], 'reason' => $fail['reason'] ];
                if ( '' !== $fail['detail'] ) {
                    $drop_row['detail'] = $fail['detail'];
                }
                $dropped[] = $drop_row;
                self::stat_drop( $source_stats, 'web', $fail['reason'], 1, self::stat_kind_tier( 'web', $url ) );
                continue;
            }
            // Search/page text is untrusted outside text: clean it before it is
            // stored or shown anywhere (titles/snippets were cleaned above).
            $content  = PressHub_AI_Web_Search::clean_text( $content );
            $language = (string) $cand['language'];
            if ( 'unknown' === $language || '' === $language ) {
                $detected = PressHub_AI_Web_Search::detect_language( (string) $cand['title'] . ' ' . (string) $cand['snippet'] . ' ' . $content );
                $language = '' !== $detected ? $detected : 'unknown';
            }
            $ref     = 'web:' . ( ++$web_index );
            $content = self::clip( $content, self::WEB_SOURCE_CHARS, 'web source ' . $ref, $cuts );
            $website = self::source_website( $url );
            $tier    = self::source_tier( [ 'source_type' => 'web_search', 'url' => $url ] );
            $source  = [
                'ref'         => $ref,
                'kind'        => 'web',
                'source_type' => 'web_search',
                'title'       => (string) $cand['title'],
                'url'         => $url,
                'date'        => (string) $cand['date'],
                'snippet'     => (string) $cand['snippet'],
                'content'     => $content,
                'language'    => $language,
                'website'     => $website,
                'source_tier' => $tier,
                'quotes'      => [],
                'citable'     => true,
            ];
            if ( null !== $cand['score'] ) {
                $source['score'] = (float) $cand['score'];
            }
            if ( null !== $cand['authority'] ) {
                $source['authority'] = (int) $cand['authority'];
            }
            $sources[] = $source;
            self::stat_keep( $source_stats, 'web' );
            if ( '' !== $website ) {
                $website_counts[ $website ] = (int) ( $website_counts[ $website ] ?? 0 ) + 1;
            }
            if ( 'unknown' !== $language && in_array( $language, $supported_langs, true ) ) {
                if ( '' !== $website ) {
                    $language_website_sets[ $language ][ $website ] = true;
                }
                $language_counts[ $language ] = isset( $language_website_sets[ $language ] ) ? count( $language_website_sets[ $language ] ) : 0;
            }
        }
        $language_websites = [];
        foreach ( $language_website_sets as $lang_code => $site_set ) {
            $language_websites[ $lang_code ] = count( $site_set );
        }
        $website_guidance = [];
        $website_limit    = max( 1, (int) PressHub_AI_Settings_Storage::get_research_max_sources_per_website() );
        foreach ( $website_counts as $site_key => $site_count ) {
            if ( (int) $site_count > $website_limit ) {
                $website_guidance[ $site_key ] = [ 'count' => (int) $site_count, 'limit' => $website_limit ];
                self::stat_note( $source_stats, 'web', 'over_website_guidance' );
            }
        }
        if ( $website_guidance ) {
            self::log( 'info', 'Research evidence: some websites exceed the per-website guidance; sources were kept (guidance only).', [
                'action'     => self::ACTION,
                'date'       => $date,
                'topic_key'  => $slug,
                'limit'      => $website_limit,
                'websites'   => $website_guidance,
            ] );
        }
        $search_dropped = array_merge( $search_dropped, $selection_drops );
        foreach ( $search_dropped as $sd ) {
            $reason = is_array( $sd ) ? (string) ( $sd['reason'] ?? 'not_relevant' ) : 'not_relevant';
            $sd_url = is_array( $sd ) ? (string) ( $sd['url'] ?? '' ) : '';
            self::stat_drop( $source_stats, 'web', $reason, 1, self::stat_kind_tier( 'web', $sd_url ) );
        }
        foreach ( $selection_drops as $drop ) {
            $dropped[] = $drop;
        }
        foreach ( $turn_langs as $lang ) {
            if ( empty( $language_counts[ $lang ] ) ) {
                $message = sprintf(
                    /* translators: %s: language label */
                    __( 'No %s sources were found for this topic.', 'presshub-ai-editor' ),
                    PressHub_AI_Web_Search::language_label( $lang )
                );
                $search_warnings[] = [ 'language' => $lang, 'reason' => 'no_sources', 'message' => $message ];
                self::log( 'warning', 'Research evidence: no sources found for a search language.', [
                    'action'    => self::ACTION,
                    'date'      => $date,
                    'topic_key' => $slug,
                    'language'  => $lang,
                    'reason'    => 'no_sources',
                ] );
            }
        }
        // ------------------------------------------------------------------
        // 1b. Academic pre-loop (#564 slice 3): when the Academic search
        //     connection is configured, run academic_queries before the loop.
        //     Results go through the Slice 1 pipeline (safe URL/verify,
        //     source_id, tier academic). Missing connection or failure is
        //     skipped and logged; it never fails the topic.
        // ------------------------------------------------------------------
        $academic_summary = [ 'skipped' => true, 'reason' => '', 'kept' => 0, 'dropped' => 0, 'queries' => [] ];
        $academic_queries = self::string_list( $topic['academic_queries'] ?? [] );
        if ( empty( $academic_queries ) ) {
            $academic_summary['reason'] = 'no_queries';
            self::log( 'info', 'Research evidence: academic pre-loop skipped', [
                'action' => self::ACTION, 'date' => $date, 'topic_key' => $slug, 'reason' => 'no_queries',
            ] );
        } elseif ( ! class_exists( 'PressHub_AI_Academic_Search' ) ) {
            $academic_summary['reason'] = 'unavailable';
            self::log( 'info', 'Research evidence: academic pre-loop skipped', [
                'action' => self::ACTION, 'date' => $date, 'topic_key' => $slug, 'reason' => 'unavailable',
            ] );
        } elseif ( ! PressHub_AI_Academic_Search::is_enabled() ) {
            $academic_summary['reason'] = 'disabled';
            self::log( 'info', 'Research evidence: academic pre-loop skipped', [
                'action' => self::ACTION, 'date' => $date, 'topic_key' => $slug, 'reason' => 'disabled',
            ] );
        } else {
            $academic_config = PressHub_AI_Academic_Search::configuration();
            if ( is_wp_error( $academic_config ) ) {
                $academic_summary['reason'] = $academic_config->get_error_code();
                self::log( 'info', 'Research evidence: academic pre-loop skipped', [
                    'action' => self::ACTION, 'date' => $date, 'topic_key' => $slug, 'reason' => $academic_config->get_error_code(),
                ] );
            } else {
                $academic_entries = PressHub_AI_Web_Search::normalize_queries( $academic_queries );
                $academic_result  = PressHub_AI_Academic_Search::search( $academic_entries );
                if ( is_wp_error( $academic_result ) ) {
                    $academic_summary['reason'] = $academic_result->get_error_code();
                    self::log( 'warning', 'Research evidence: academic pre-loop search failed; continuing without academic sources.', [
                        'action' => self::ACTION, 'date' => $date, 'topic_key' => $slug, 'reason' => $academic_result->get_error_code(),
                    ] );
                } else {
                    $acad_sources = isset( $academic_result['sources'] ) && is_array( $academic_result['sources'] ) ? $academic_result['sources'] : [];
                    foreach ( $acad_sources as $ai => $asrc ) {
                        if ( ! is_array( $asrc ) ) {
                            continue;
                        }
                        $has_text = isset( $asrc['content'] ) && '' !== trim( (string) $asrc['content'] );
                        if ( ! $has_text && isset( $asrc['abstract'] ) && '' !== trim( (string) $asrc['abstract'] ) ) {
                            $has_text = true;
                        }
                        if ( ! $has_text && ! empty( $asrc['url'] ) && ! is_wp_error( PressHub_AI_Research_Web_Fetch::validate_url( (string) $asrc['url'] ) ) ) {
                            $fetched = PressHub_AI_Research_Web_Fetch::fetch( (string) $asrc['url'], [ 'post_id' => $record_post_id, 'date' => $date ] );
                            if ( is_wp_error( $fetched ) ) {
                                self::log( 'warning', 'Research evidence: academic page fetch failed; recorded as no page text.', [
                                    'action' => self::ACTION, 'date' => $date, 'topic_key' => $slug, 'error_code' => $fetched->get_error_code(),
                                ] );
                                $academic_result['sources'][ $ai ]['content'] = '';
                            } else {
                                $academic_result['sources'][ $ai ]['content'] = trim( (string) ( $fetched['text'] ?? '' ) );
                            }
                        }
                    }
                    $academic_pack = [
                        'date'            => $date,
                        'topic'           => [ 'topic_key' => $slug, 'title' => $title ],
                        'sources'         => $sources,
                        'verified_sources'=> [],
                        'cuts'            => $cuts,
                        'dropped'         => $dropped,
                        'source_stats'    => $source_stats,
                    ];
                    $merged_academic = self::merge_discovery_result( 'academic_search', $academic_result, $academic_pack, [], [
                        'date'            => $date,
                        'post_id'         => $exclude_post_id,
                        'exclude_post_id' => $exclude_post_id,
                        'topic'           => $topic,
                    ] );
                    $sources         = (array) ( $merged_academic['pack']['sources'] ?? $sources );
                    $cuts            = (array) ( $merged_academic['pack']['cuts'] ?? $cuts );
                    $dropped         = (array) ( $merged_academic['pack']['dropped'] ?? $dropped );
                    $source_stats    = (array) ( $merged_academic['pack']['source_stats'] ?? $source_stats );
                    $acad_added      = (array) ( $merged_academic['added'] ?? [] );
                    $academic_summary = [
                        'skipped' => false,
                        'reason'  => '',
                        'kept'    => count( $acad_added ),
                        'dropped' => count( (array) ( $merged_academic['dropped'] ?? [] ) ),
                        'cuts'    => count( (array) ( $merged_academic['cuts'] ?? [] ) ),
                        'queries' => $academic_queries,
                    ];
                    // Keep language/website accounting in step with added academic sources.
                    foreach ( (array) $merged_academic['pack']['sources'] as $src_row ) {
                        if ( 'academic' !== ( $src_row['source_type'] ?? '' ) ) {
                            continue;
                        }
                        $alang = sanitize_key( (string) ( $src_row['language'] ?? '' ) );
                        if ( '' !== $alang && in_array( $alang, $supported_langs, true ) && ! isset( $language_counts[ $alang ] ) ) {
                            $language_counts[ $alang ] = 0;
                        }
                        $asite = self::source_website( (string) ( $src_row['url'] ?? '' ) );
                        if ( '' !== $alang && '' !== $asite ) {
                            $language_website_sets[ $alang ][ $asite ] = true;
                            $language_counts[ $alang ] = count( $language_website_sets[ $alang ] );
                        }
                    }
                    self::log( 'info', 'Research evidence: academic pre-loop finished', [
                        'action' => self::ACTION, 'date' => $date, 'topic_key' => $slug,
                        'kept' => $academic_summary['kept'], 'dropped' => $academic_summary['dropped'],
                    ] );
                }
            }
        }

        // #564: pre-loop PDF extraction is a priced model call; record its
        // cost toward the per-article/day ceilings when the caller (pre-loop
        // evidence build) asks for it. Orchestrator tool calls are counted by
        // the loop's own token-log delta, so they leave record_cost off.
        $pdf_cost_usd = self::pdf_cost_since( $pdf_cost_start );
        if ( $pdf_cost_usd > 0.0 && ! empty( $options['record_cost'] ) && $record_post_id > 0 && class_exists( 'PressHub_AI_Research_Orchestrator' ) && method_exists( 'PressHub_AI_Research_Orchestrator', 'record_cost' ) ) {
            PressHub_AI_Research_Orchestrator::record_cost( $record_post_id, $date, $pdf_cost_usd );
        }

        $external_usable = count( array_filter( $sources, static function ( $s ) {
            return in_array( (string) ( $s['kind'] ?? '' ), [ 'web', 'academic' ], true ) && '' !== (string) ( $s['content'] ?? '' );
        } ) );
        if ( $external_usable < self::MIN_EXTERNAL_SOURCES ) {
            // #536 slice 3: no hard floor; the principles review may report a departure.
            $message = sprintf(
                /* translators: %d: usable sources found */
                __( 'Fewer than two usable outside sources were found (%d); the Orchestrator decides how many outside sources to use.', 'presshub-ai-editor' ),
                (int) $external_usable
            );
            $search_warnings[] = [ 'language' => '', 'reason' => 'fewer_than_two_external', 'message' => $message ];
            self::log( 'info', 'Research evidence: fewer than two usable external sources; continuing as editorial guidance.', [
                'action'    => self::ACTION,
                'date'      => $date,
                'topic_key' => $slug,
                'usable'    => $external_usable,
            ] );
        }
        $min_languages = PressHub_AI_Settings_Storage::get_research_min_source_languages();
        $found_langs   = array_values( array_keys( array_filter( $language_counts ) ) );
        if ( count( $found_langs ) < $min_languages ) {
            // #536 slice 3: language mix is guidance in the prompt, never a stop.
            $message = sprintf(
                /* translators: 1: languages found, 2: guidance target languages, 3: found language codes */
                __( 'Sources were found in %1$d language(s) (%3$s); the guidance target is %2$d. The Orchestrator decides the language mix.', 'presshub-ai-editor' ),
                count( $found_langs ),
                $min_languages,
                $found_langs ? implode( ', ', $found_langs ) : 'none'
            );
            $search_warnings[] = [ 'language' => '', 'reason' => 'fewer_source_languages', 'message' => $message ];
            self::log( 'info', 'Research evidence: fewer source languages than the guidance target; continuing.', [
                'action'    => self::ACTION,
                'date'      => $date,
                'topic_key' => $slug,
                'languages' => $found_langs,
                'guidance'  => $min_languages,
            ] );
        }

        // ------------------------------------------------------------------
        // 2. Daily Dossier stories, press releases and Dossier items.
        // ------------------------------------------------------------------
        $dossier = class_exists( 'PressHub_AI_Daily_Dossier' ) ? PressHub_AI_Daily_Dossier::load( $date ) : null;
        if ( is_array( $dossier ) ) {
            $stories = [];
            foreach ( (array) ( $dossier['stories'] ?? [] ) as $skey => $story ) {
                if ( ! is_array( $story ) || empty( $story['title'] ) ) {
                    continue;
                }
                if ( empty( $story['key'] ) && is_string( $skey ) ) {
                    $story['key'] = $skey;
                }
                $stories[] = $story;
            }
            $candidates  = [];
            $order       = 0;
            $has_chosen  = '' !== $story_key || ! empty( $matched_keys );
            foreach ( $stories as $story ) {
                $key = (string) ( $story['key'] ?? '' );
                if ( '' === $key ) {
                    continue;
                }
                // #455 slice 1 (#460): a topic that names a Dossier story gets
                // only the story (or keys) it names; loose text matching must
                // not add another story of the day to the evidence pack.
                $matched = ( '' !== $story_key && $key === $story_key ) || in_array( $key, $matched_keys, true );
                if ( ! $has_chosen ) {
                    $matched = self::matches_text( wp_json_encode( $story ), $terms );
                }
                if ( ! $matched ) {
                    self::stat_drop( $source_stats, 'dossier', 'not_relevant' );
                    continue;
                }
                $prio = ( '' !== $story_key && $key === $story_key ? 40 : 0 )
                    + ( in_array( $key, $matched_keys, true ) ? 30 : 0 )
                    + (int) ( $story['importance'] ?? 3 );
                $candidates[] = [ 'prio' => $prio, 'order' => $order++, 'story' => $story ];
            }
            if ( $candidates ) {
                usort( $candidates, static function ( $a, $b ) {
                    return ( $b['prio'] <=> $a['prio'] ) ?: ( $a['order'] <=> $b['order'] );
                } );
                $dossier_items = (array) ( $dossier['items'] ?? [] );
                foreach ( $candidates as $cand ) {
                    $story   = $cand['story'];
                    $key     = (string) $story['key'];
                    $quotes  = [];
                    foreach ( (array) ( $story['quotes'] ?? [] ) as $q ) {
                        if ( ! is_array( $q ) ) {
                            continue;
                        }
                        $qtext = trim( (string) ( $q['text'] ?? '' ) );
                        $item_key = (string) ( $q['item'] ?? '' );
                        $item  = isset( $dossier_items[ $item_key ] ) && is_array( $dossier_items[ $item_key ] ) ? $dossier_items[ $item_key ] : [];
                        $full  = (string) ( $item['full'] ?? ( $item['content'] ?? '' ) );
                        if ( '' === $qtext || '' === $full || ! self::is_verbatim( $qtext, $full ) ) {
                            $quotes_dropped++;
                            continue;
                        }
                        $quotes[] = [
                            'text'    => $qtext,
                            'speaker' => (string) ( $q['speaker'] ?? '' ),
                            'role'    => (string) ( $q['role'] ?? '' ),
                        ];
                    }
                    $render_story            = $story;
                    $render_story['quotes']  = $quotes;
                    $content                 = trim( PressHub_AI_Daily_Dossier::render_story( $render_story, $dossier, true ) );
                    $content                 = self::clip( $content, self::INTERNAL_SOURCE_CHARS, 'dossier story ' . $key, $cuts );
                    $story_date              = substr( (string) ( $story['updated_at'] ?? '' ), 0, 10 );
                    $sources[]  = [
                        'ref'         => 'dossier:' . $key,
                        'kind'        => 'internal',
                        'source_type' => 'dossier_story',
                        'title'       => self::clean( (string) $story['title'] ),
                        'url'         => '',
                        'date'        => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $story_date ) ? $story_date : $date,
                        'snippet'     => self::clean( (string) ( $story['summary'] ?? '' ) ),
                        'content'     => $content,
                        'quotes'      => $quotes,
                        'citable'     => false,
                    ];
                    self::stat_keep( $source_stats, 'dossier' );
                }
            }
            if ( $quotes_dropped > 0 ) {
                self::log( 'warning', 'Research evidence dropped Dossier quotes that were not found verbatim in their source.', [
                    'action'         => self::ACTION,
                    'date'           => $date,
                    'quotes_dropped' => $quotes_dropped,
                ] );
            }

            // Press releases stored in the Dossier items.
            $press = [];
            $order = 0;
            foreach ( (array) ( $dossier['items'] ?? [] ) as $item_key => $item ) {
                if ( ! is_array( $item ) || 'press_release' !== (string) ( $item['meta']['kind'] ?? '' ) ) {
                    continue;
                }
                $text = (string) ( $item['meta']['title'] ?? '' ) . ' ' . (string) ( $item['full'] ?? ( $item['content'] ?? '' ) );
                if ( ! self::matches_text( $text, $terms ) ) {
                    self::stat_drop( $source_stats, 'press_release', 'not_relevant' );
                    continue;
                }
                $body = trim( (string) ( $item['full'] ?? ( $item['content'] ?? '' ) ) );
                if ( '' === $body ) {
                    self::stat_drop( $source_stats, 'press_release', 'empty' );
                    continue;
                }
                $when = substr( (string) ( $item['meta']['published_at'] ?? '' ), 0, 10 );
                $press[] = [
                    'order' => $order++,
                    'ref'   => 'press:' . (string) $item_key,
                    'title' => self::clean( (string) ( $item['meta']['title'] ?? __( 'Press release', 'presshub-ai-editor' ) ) ),
                    'url'   => trim( (string) ( $item['meta']['url'] ?? '' ) ),
                    'date'  => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $when ) ? $when : $date,
                    'body'  => $body,
                    'src'   => self::clean( (string) ( $item['meta']['source'] ?? '' ) ),
                ];
            }
            if ( $press ) {
                usort( $press, static function ( $a, $b ) {
                    return strcmp( (string) $b['date'], (string) $a['date'] ) ?: ( $a['order'] <=> $b['order'] );
                } );
                foreach ( $press as $pr ) {
                    $content  = self::clip( $pr['body'], self::INTERNAL_SOURCE_CHARS, 'press release ' . $pr['ref'], $cuts );
                    $sources[] = [
                        'ref'         => $pr['ref'],
                        'kind'        => 'internal',
                        'source_type' => 'press_release',
                        'title'       => $pr['title'],
                        'url'         => $pr['url'],
                        'date'        => $pr['date'],
                        'snippet'     => $pr['src'],
                        'content'     => $content,
                        'quotes'      => [],
                        'citable'     => false,
                    ];
                    self::stat_keep( $source_stats, 'press_release' );
                }
            }
        }

        // ------------------------------------------------------------------
        // 3. Document Portal filings (tight relevance + per-type cap, #554 slice 2).
        // ------------------------------------------------------------------
        if ( class_exists( 'PressHub_AI_Document_Portal' ) ) {
            $docs = PressHub_AI_Document_Portal::load();
            $matches = [];
            foreach ( $docs as $doc ) {
                if ( ! is_array( $doc ) || empty( $doc['title'] ) ) {
                    self::stat_drop( $source_stats, 'document', 'empty' );
                    continue;
                }
                $id = (string) ( $doc['id'] ?? '' );
                $prefix = defined( 'PressHub_AI_Document_Portal::OPTION_BODY_PREFIX' ) ? (string) PressHub_AI_Document_Portal::OPTION_BODY_PREFIX : 'presshub_ai_document_portal_body_';
                $body = isset( $doc['text'] ) && '' !== trim( (string) $doc['text'] )
                    ? (string) $doc['text']
                    : (string) get_option( $prefix . $id, '' );
                $body = trim( $body );
                if ( '' === $body ) {
                    self::log( 'warning', 'Research evidence: a Document Portal filing had no text.', [ 'action' => self::ACTION, 'ref' => 'document:' . $id ] );
                    self::stat_drop( $source_stats, 'document', 'empty' );
                    continue;
                }
                $title = self::clean( (string) $doc['title'] );
                $hay   = $title . ' ' . self::clean( (string) ( $doc['source_name'] ?? '' ) ) . ' ' . ( function_exists( 'mb_substr' ) ? mb_substr( $body, 0, 4000 ) : substr( $body, 0, 4000 ) );
                $sc    = self::internal_score( $hay, $terms, $identity_terms );
                if ( ! self::passes_internal_relevance( $sc ) ) {
                    self::stat_drop( $source_stats, 'document', 'not_relevant' );
                    continue;
                }
                $matches[] = [ 'doc' => $doc, 'id' => $id, 'title' => $title, 'body' => $body, 'score' => $sc['score'] ];
            }
            usort( $matches, static function ( $a, $b ) {
                return ( (int) $b['score'] <=> (int) $a['score'] )
                    ?: ( (int) ( $b['doc']['ingested_ts'] ?? 0 ) <=> (int) ( $a['doc']['ingested_ts'] ?? 0 ) );
            } );
            foreach ( $matches as $m ) {
                $doc     = $m['doc'];
                $id      = (string) $m['id'];
                $title   = (string) $m['title'];
                $body    = (string) $m['body'];
                $content = self::clip( $body, self::INTERNAL_SOURCE_CHARS, 'document ' . $title, $cuts );
                $ts      = (int) ( $doc['ingested_ts'] ?? 0 );
                $sources[] = [
                    'ref'         => 'document:' . $id,
                    'kind'        => 'internal',
                    'source_type' => 'document',
                    'title'       => $title,
                    'url'         => trim( (string) ( $doc['url'] ?? '' ) ),
                    'date'        => $ts > 0 ? gmdate( 'Y-m-d', $ts ) : $date,
                    'snippet'     => self::clean( (string) ( $doc['source_name'] ?? '' ) ),
                    'content'     => $content,
                    'quotes'      => [],
                    'citable'     => false,
                ];
                self::stat_keep( $source_stats, 'document' );
            }
        }

        // ------------------------------------------------------------------
        // 3B. Background lookups (#565): memory recall and topic social search
        //     are queued early and share one wait bound (never two waits).
        // ------------------------------------------------------------------
        $memory_queries = self::string_list( $topic['hindsight_queries'] ?? [] );
        $bridge_on      = class_exists( 'PressHub_AI_Memory_Bridge' ) && PressHub_AI_Memory_Bridge::enabled();
        $memory_keys    = [];
        $memory_missing = [];
        $memory_count   = 0;
        if ( $bridge_on && $memory_queries && class_exists( 'PressHub_AI_Memory_Bridge' ) ) {
            if ( method_exists( 'PressHub_AI_Memory_Bridge', 'queue_research_topic' ) ) {
                $memory_keys = PressHub_AI_Memory_Bridge::queue_research_topic( $date, $slug, $memory_queries );
            } else {
                foreach ( $memory_queries as $i => $mq ) {
                    $memory_keys[] = $i === 0 ? $slug : $slug . '-' . ( $i + 1 );
                }
                foreach ( $memory_keys as $i => $mk ) {
                    PressHub_AI_Memory_Bridge::queue_research_recall( $date, $mk, $memory_queries[ $i ] );
                }
            }
        }
        $social_keys    = [];
        $social_missing = [];
        $social_args    = [];
        $social_on      = class_exists( 'PressHub_AI_Social_Monitor' )
            && method_exists( 'PressHub_AI_Social_Monitor', 'research_topic_search_args' )
            && method_exists( 'PressHub_AI_Social_Monitor', 'queue_research_search' )
            && method_exists( 'PressHub_AI_Social_Monitor', 'research_search_results' );
        if ( $social_on ) {
            $social_args = PressHub_AI_Social_Monitor::research_topic_search_args( $topic, $date );
            if ( '' !== (string) ( $social_args['query'] ?? '' ) ) {
                PressHub_AI_Social_Monitor::queue_research_search( $date, $slug, $social_args );
                $social_keys = [ $slug ];
                if ( method_exists( 'PressHub_AI_Social_Monitor', 'research_search_worker_incompatible' ) && PressHub_AI_Social_Monitor::research_search_worker_incompatible() ) {
                    self::log( 'warning', 'Research topic social search skipped waiting: the active pull worker has not advertised the research_social_search capability (update presshub-social-worker to 1.21.0+).', [
                        'action'    => self::ACTION,
                        'date'      => $date,
                        'topic_key' => $slug,
                    ] );
                }
            }
        }
        $wait = array_key_exists( 'wait_seconds', $options ) && null !== $options['wait_seconds']
            ? max( 0, (int) $options['wait_seconds'] )
            : PressHub_AI_Settings_Storage::get_research_memory_wait_min() * 60;
        if ( ( $memory_keys || $social_keys ) && class_exists( 'PressHub_AI_Memory_Bridge' ) && method_exists( 'PressHub_AI_Memory_Bridge', 'wait_for_research_background' ) ) {
            PressHub_AI_Memory_Bridge::wait_for_research_background( $date, $memory_keys, $social_keys, $wait, $memory_missing, $social_missing );
        }
        $social_posts = $social_on && $social_keys ? PressHub_AI_Social_Monitor::research_search_results( $date, $slug ) : [];

        // ------------------------------------------------------------------
        // 4. Social monitor posts and Trending signals.
        // ------------------------------------------------------------------
        if ( class_exists( 'PressHub_AI_Social_Monitor' ) ) {
            $posts = PressHub_AI_Social_Monitor::load();
            $matches = [];
            foreach ( $posts as $post ) {
                if ( ! is_array( $post ) ) {
                    continue;
                }
                $raw_text = trim( (string) ( $post['text'] ?? '' ) );
                $text     = self::clean( $raw_text );
                if ( '' === $text ) {
                    self::stat_drop( $source_stats, 'social', 'empty' );
                    continue;
                }
                $haystack = $text . ' ' . self::clean( (string) ( $post['platform'] ?? '' ) ) . ' ' . self::clean( (string) ( $post['handle'] ?? '' ) );
                $sc       = self::internal_score( $haystack, $terms, $identity_terms );
                $score    = (int) $sc['score'];
                if ( ! self::passes_internal_relevance( $sc ) ) {
                    self::stat_drop( $source_stats, 'social', 'not_relevant' );
                    continue;
                }
                // Public social posts need a public, safe link to be citable.
                $url = trim( (string) ( $post['url'] ?? '' ) );
                if ( '' === $url ) {
                    self::stat_drop( $source_stats, 'social', 'no_public_link' );
                    self::log( 'warning', 'Research evidence: a matching social post had no public link and was dropped.', [
                        'action'    => self::ACTION,
                        'social_id' => (string) ( $post['id'] ?? '' ),
                        'reason'    => 'no_public_link',
                    ] );
                    continue;
                }
                $url_check = PressHub_AI_Research_Web_Fetch::validate_url( $url );
                if ( is_wp_error( $url_check ) ) {
                    self::stat_drop( $source_stats, 'social', 'unsafe_url' );
                    $dropped[] = [
                        'ref'    => 'social:' . (string) ( $post['id'] ?? '' ),
                        'url'    => $url,
                        'title'  => self::clean( (string) ( $post['handle'] ?? '' ) ),
                        'reason' => 'unsafe_url',
                    ];
                    continue;
                }
                $matches[] = [
                    'post'  => $post,
                    'score' => $score,
                    'text'  => $text,
                    'url'   => $url,
                    'ts'    => (int) ( $post['created_ts'] ?? 0 ),
                ];
            }
            usort( $matches, static function ( $a, $b ) {
                return ( $b['score'] <=> $a['score'] ) ?: ( (int) $b['ts'] <=> (int) $a['ts'] );
            } );
            foreach ( $matches as $match ) {
                $post    = $match['post'];
                $id      = (string) ( $post['id'] ?? '' );
                $handle  = self::clean( (string) ( $post['handle'] ?? '' ) );
                $platform = self::clean( (string) ( $post['platform'] ?? '' ) );
                $label   = sprintf( '@%s (%s)', ltrim( $handle, '@' ), $platform );
                $text    = self::clip( $match['text'], self::INTERNAL_SOURCE_CHARS, 'social post ' . $id, $cuts );
                $ts      = (int) ( $post['created_ts'] ?? 0 );
                $sources[] = [
                    'ref'         => 'social:' . $id,
                    'kind'        => 'internal',
                    'source_type' => 'social_post',
                    'title'       => $label,
                    'url'         => $match['url'],
                    'date'        => $ts > 0 ? gmdate( 'Y-m-d', $ts ) : $date,
                    'snippet'     => '',
                    'content'     => $text,
                    'quotes'      => [],
                    'citable'     => true,
                ];
                self::stat_keep( $source_stats, 'social' );
            }
        }
        if ( class_exists( 'PressHub_AI_Social_Trending' ) ) {
            $items = get_option( PressHub_AI_Social_Trending::OPTION_CANDIDATES, [] );
            if ( ! is_array( $items ) || empty( $items ) ) {
                $items = get_option( 'presshub_ai_social_trending_briefing_pool', [] );
            }
            $matches = [];
            $index   = 0;
            foreach ( (array) $items as $ik => $item ) {
                if ( ! is_array( $item ) ) {
                    continue;
                }
                $text = self::clean( (string) ( $item['text'] ?? ( $item['title'] ?? '' ) ) );
                if ( '' === $text ) {
                    self::stat_drop( $source_stats, 'trending', 'not_relevant' );
                    continue;
                }
                $sc = self::internal_score( $text, $terms, $identity_terms );
                if ( ! self::passes_internal_relevance( $sc ) ) {
                    self::stat_drop( $source_stats, 'trending', 'not_relevant' );
                    continue;
                }
                $key = isset( $item['key'] ) && is_scalar( $item['key'] ) && '' !== (string) $item['key'] ? (string) $item['key'] : ( is_string( $ik ) && '' !== $ik ? $ik : 'item-' . $index );
                $matches[] = [ 'key' => $key, 'text' => $text, 'platform' => self::clean( (string) ( $item['platform'] ?? '' ) ), 'url' => trim( (string) ( $item['url'] ?? '' ) ), 'created_ts' => (int) ( $item['created_ts'] ?? 0 ), 'score' => (int) $sc['score'] ];
                $index++;
            }
            usort( $matches, static function ( $a, $b ) {
                return ( (int) $b['score'] <=> (int) $a['score'] ) ?: ( (int) $b['created_ts'] <=> (int) $a['created_ts'] );
            } );
            foreach ( $matches as $it ) {
                $content = self::clip( $it['text'], self::INTERNAL_SOURCE_CHARS, 'trending signal ' . $it['key'], $cuts );
                $sources[] = [
                    'ref'         => 'trending:' . $it['key'],
                    'kind'        => 'internal',
                    'source_type' => 'trending',
                    'title'       => self::clip( $it['text'], 120, 'trending title ' . $it['key'], $cuts ),
                    'url'         => $it['url'],
                    'date'        => $it['created_ts'] > 0 ? gmdate( 'Y-m-d', $it['created_ts'] ) : $date,
                    'snippet'     => $it['platform'],
                    'content'     => $content,
                    'quotes'      => [],
                    'citable'     => false,
                ];
                self::stat_keep( $source_stats, 'trending' );
            }
        }

        // ------------------------------------------------------------------
        // 5. Cached research long-term memory recall (never calls Hindsight).
        // ------------------------------------------------------------------
        if ( $bridge_on && $memory_keys && class_exists( 'PressHub_AI_Memory_Bridge' ) ) {
            $memory_cuts = [];
            $memories    = PressHub_AI_Memory_Bridge::research_memories( $date, $memory_keys, self::ACTION, $memory_cuts );
            foreach ( $memory_cuts as $mc ) {
                $cuts[] = $mc;
            }
            foreach ( $memories as $i => $memory ) {
                $text = self::clean( (string) ( $memory['text'] ?? '' ) );
                if ( '' === $text ) {
                    self::stat_drop( $source_stats, 'memory', 'empty' );
                    continue;
                }
                $ns   = (string) ( $memory['key'] ?? 'research:' . $date . ':' . $slug );
                $ref  = 'memory:' . $ns . ':' . ( $i + 1 );
                $text = self::clip( $text, self::MEMORY_SOURCE_CHARS, 'memory ' . $ref, $cuts );
                $sources[] = [
                    'ref'         => $ref,
                    'kind'        => 'internal',
                    'source_type' => 'memory',
                    'title'       => self::clip( $text, 120, 'memory title ' . $ref, $cuts ),
                    'url'         => '',
                    'date'        => (string) ( $memory['date'] ?? $date ),
                    'snippet'     => '',
                    'content'     => $text,
                    'quotes'      => [],
                    'citable'     => false,
                ];
                self::stat_keep( $source_stats, 'memory' );
                $memory_count++;

                // #463: a memory is citable ONLY through a still-published
                // PressHub article found in our own database. The citation
                // then points to and quotes that article, never a URL or
                // summary supplied by memory. Other memory stays background.
                $link = self::resolve_memory_article( $memory, $exclude_post_id );
                $article = is_array( $link['article'] ?? null ) ? $link['article'] : null;
                if ( null !== $article ) {
                    $post_id = (int) ( $article['id'] ?? 0 );
                    $url     = (string) ( $article['url'] ?? '' );
                    if ( $post_id > 0 && '' !== $url ) {
                        if ( ! isset( $archive_by_post_id[ $post_id ] ) ) {
                            $sources[]                  = self::archive_source( $article, $cuts );
                            $archive_by_post_id[ $post_id ] = count( $sources ) - 1;
                            self::stat_keep( $source_stats, 'archive' );
                        }
                        self::stat_note( $source_stats, 'memory', 'citable_via_article' );
                    } else {
                        self::stat_note( $source_stats, 'memory', 'not_linked' );
                    }
                } else {
                    self::stat_note( $source_stats, 'memory', (string) ( $link['reason'] ?? 'not_linked' ) );
                }
            }
        }

        // ------------------------------------------------------------------
        // 6. Related published archive posts, ranked by relevance across the
        //    topic's el/en/tr key names (never newest-first), excluding the
        //    article being written.
        // ------------------------------------------------------------------
        $matches = self::archive_candidates( $topic, $terms, $date, $exclude_post_id, $source_stats, $cuts );
        foreach ( $matches as $ap ) {
            if ( isset( $archive_by_post_id[ (int) $ap['id'] ] ) ) {
                continue;
            }
            $sources[] = self::archive_source( $ap, $cuts );
            $archive_by_post_id[ (int) $ap['id'] ] = count( $sources ) - 1;
            self::stat_keep( $source_stats, 'archive' );
        }

        // ------------------------------------------------------------------
        // 7. Editor corrections (authoritative internal notes; active ones).
        // ------------------------------------------------------------------
        if ( class_exists( 'PressHub_AI_Corrections' ) && method_exists( 'PressHub_AI_Corrections', 'active' ) ) {
            $matches = [];
            foreach ( (array) PressHub_AI_Corrections::active() as $c ) {
                if ( ! is_array( $c ) ) {
                    continue;
                }
                $fact  = trim( (string) ( $c['fact'] ?? '' ) );
                $wrong = trim( (string) ( $c['wrong'] ?? '' ) );
                if ( '' === $fact ) {
                    self::stat_drop( $source_stats, 'correction', 'empty' );
                    continue;
                }
                $hay = $fact . ' ' . $wrong . ' ' . implode( ' ', (array) ( $c['match'] ?? [] ) );
                if ( ! self::matches_text( $hay, $terms ) ) {
                    self::stat_drop( $source_stats, 'correction', 'not_relevant' );
                    continue;
                }
                $matches[] = $c;
            }
            foreach ( $matches as $c ) {
                $id     = (string) ( $c['id'] ?? '' );
                $fact   = trim( (string) ( $c['fact'] ?? '' ) );
                $wrong  = trim( (string) ( $c['wrong'] ?? '' ) );
                $body   = $fact . ( '' !== $wrong ? "\n" . sprintf( /* translators: %s: the wrong claim a correction replaces. */ __( 'Earlier wrong claim: %s', 'presshub-ai-editor' ), $wrong ) : '' );
                $body   = self::clip( $body, self::INTERNAL_SOURCE_CHARS, 'correction ' . $id, $cuts );
                $since  = (string) ( $c['since'] ?? '' );
                $sources[] = [
                    'ref'         => 'correction:' . $id,
                    'kind'        => 'internal',
                    'source_type' => 'correction',
                    'title'       => __( 'Editor correction', 'presshub-ai-editor' ),
                    'url'         => '',
                    'date'        => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $since ) ? $since : $date,
                    'snippet'     => '',
                    'content'     => $body,
                    'quotes'      => [],
                    'citable'     => false,
                ];
                self::stat_keep( $source_stats, 'correction' );
            }
        }

        // ------------------------------------------------------------------
        // 8. Recent research ledger entry for the same story/topic.
        // ------------------------------------------------------------------
        $ledger = get_option( self::LEDGER_OPTION, [] );
        if ( is_array( $ledger ) && $ledger ) {
            $matches = [];
            foreach ( $ledger as $entry ) {
                if ( ! is_array( $entry ) ) {
                    continue;
                }
                $eslug = (string) ( $entry['topic_key'] ?? '' );
                $ekey  = (string) ( $entry['story_key'] ?? '' );
                $hit   = ( '' !== $story_key && $ekey === $story_key ) || $eslug === $slug || self::matches_text( (string) ( $entry['title'] ?? '' ) . ' ' . (string) ( $entry['angle'] ?? '' ), $terms );
                if ( ! $hit ) {
                    self::stat_drop( $source_stats, 'ledger', 'not_relevant' );
                    continue;
                }
                $matches[] = $entry;
            }
            foreach ( $matches as $entry ) {
                $edate = (string) ( $entry['date'] ?? '' );
                $eslug = (string) ( $entry['topic_key'] ?? 'topic' );
                $post_id = (int) ( $entry['post_id'] ?? 0 );
                $url     = $post_id > 0 && function_exists( 'get_permalink' ) ? (string) get_permalink( $post_id ) : '';
                $lines   = [ (string) ( $entry['title'] ?? '' ) ];
                if ( '' !== (string) ( $entry['angle'] ?? '' ) ) {
                    $lines[] = (string) $entry['angle'];
                }
                if ( '' !== (string) ( $entry['whats_new'] ?? '' ) ) {
                    $lines[] = (string) $entry['whats_new'];
                }
                $content = self::clip( trim( implode( "\n", array_filter( $lines ) ) ), self::INTERNAL_SOURCE_CHARS, 'ledger entry ' . $edate . ':' . $eslug, $cuts );
                $sources[] = [
                    'ref'         => 'ledger:' . $edate . ':' . $eslug,
                    'kind'        => 'internal',
                    'source_type' => 'ledger',
                    'title'       => self::clean( (string) ( $entry['title'] ?? '' ) ),
                    'url'         => $url,
                    'date'        => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $edate ) ? $edate : $date,
                    'snippet'     => self::clean( (string) ( $entry['angle'] ?? '' ) ),
                    'content'     => $content,
                    'quotes'      => [],
                    'citable'     => false,
                ];
                self::stat_keep( $source_stats, 'ledger' );
            }
        }

        // ------------------------------------------------------------------
        // 9. Verify addresses: only approved public source types with
        //    validated URLs are citable/linked.
        // ------------------------------------------------------------------
        foreach ( $sources as $i => $source ) {
            $source_type = (string) ( $source['source_type'] ?? '' );
            if ( ! self::is_citable_source_type( $source_type ) ) {
                $sources[ $i ]['citable'] = false;
                continue;
            }
            $url = (string) ( $source['url'] ?? '' );
            if ( '' === $url ) {
                $sources[ $i ]['citable'] = false;
                continue;
            }
            if ( 'web' === ( $source['kind'] ?? '' ) ) {
                $sources[ $i ]['citable'] = true;
            } else {
                $valid = PressHub_AI_Research_Web_Fetch::validate_url( $url );
                if ( is_wp_error( $valid ) ) {
                    self::log( 'warning', 'Research evidence: an internal source address failed the safe link check and was removed from the verified list.', [
                        'action'     => self::ACTION,
                        'ref'        => (string) ( $source['ref'] ?? '' ),
                        'error_code' => $valid->get_error_code(),
                    ] );
                    $sources[ $i ]['url']     = '';
                    $sources[ $i ]['citable'] = false;
                    continue;
                }
                $sources[ $i ]['citable'] = true;
            }
            $publisher = trim( (string) ( $sources[ $i ]['publisher'] ?? '' ) );
            if ( '' === $publisher ) {
                $publisher = self::publisher_for_source( $source_type, $sources[ $i ] );
            }
            $verified_row = [
                'ref'         => (string) ( $source['ref'] ?? '' ),
                'url'         => (string) $sources[ $i ]['url'],
                'title'       => (string) ( $sources[ $i ]['title'] ?? '' ),
                'publisher'   => $publisher,
                'date'        => (string) ( $sources[ $i ]['date'] ?? '' ),
                'source_type' => $source_type,
                'kind'        => (string) ( $sources[ $i ]['kind'] ?? '' ),
                'language'    => (string) ( $sources[ $i ]['language'] ?? '' ),
            ];
            if ( 'academic' === $source_type ) {
                foreach ( [ 'doi', 'authors', 'year', 'venue', 'origin' ] as $meta_key ) {
                    if ( isset( $sources[ $i ][ $meta_key ] ) && '' !== $sources[ $i ][ $meta_key ] ) {
                        $verified_row[ $meta_key ] = $sources[ $i ][ $meta_key ];
                    }
                }
            }
            $verified[] = $verified_row;
        }

        $merged_social = null;
        $pack = [
            'date'             => $date,
            'topic'            => [
                'topic_key' => $slug,
                'story_key' => $story_key,
                'title'     => $title,
                'angle'     => (string) ( $topic['angle'] ?? '' ),
            ],
            'sources'          => $sources,
            'verified_sources' => $verified,
            'dropped'          => $dropped,
            'source_stats'     => $source_stats,
            'cuts'             => $cuts,
        ];
        if ( $social_posts ) {
            $base_req  = [ 'evidence_pack' => [ 'sources' => $sources ], 'verified_sources' => $verified ];
            $merged_social = self::merge_discovery_result( 'social_monitor', $social_posts, $pack, $base_req, [
                'date'            => $date,
                'post_id'         => $exclude_post_id,
                'exclude_post_id' => $exclude_post_id,
                'topic'           => $topic,
            ] );
            if ( is_array( $merged_social['pack'] ?? null ) ) {
                $pack         = $merged_social['pack'];
                $sources      = (array) ( $pack['sources'] ?? [] );
                $verified     = (array) ( $pack['verified_sources'] ?? [] );
                $dropped      = (array) ( $pack['dropped'] ?? [] );
                $source_stats = (array) ( $pack['source_stats'] ?? $source_stats );
                $cuts         = (array) ( $pack['cuts'] ?? $cuts );
                self::log( 'info', 'Research evidence: merged topic social search results through the discovery verification pipeline.', [
                    'action'    => self::ACTION,
                    'date'      => $date,
                    'topic_key' => $slug,
                    'results'   => count( $social_posts ),
                    'added'     => count( (array) ( $merged_social['added'] ?? [] ) ),
                    'dropped'   => count( (array) ( $merged_social['dropped'] ?? [] ) ),
                ] );
            }
        }
        $social_search = [
            'enabled'  => (bool) $social_on,
            'keys'     => $social_keys,
            'missing'  => $social_missing,
            'count'    => count( $social_posts ),
            'query'    => $social_on ? (string) ( $social_args['query'] ?? '' ) : '',
            'language' => $social_on ? (string) ( $social_args['language'] ?? '' ) : '',
            'locale'   => $social_on ? (string) ( $social_args['locale'] ?? '' ) : '',
            'added'    => is_array( $merged_social['added'] ?? null ) ? count( $merged_social['added'] ) : 0,
            'dropped'  => is_array( $merged_social['dropped'] ?? null ) ? count( $merged_social['dropped'] ) : 0,
        ];
        $type_guidance = [];
        foreach ( [
            'social_post' => [ 'kind' => 'social', 'limit' => self::SOCIAL_MAX ],
            'document'    => [ 'kind' => 'document', 'limit' => self::DOCUMENTS_MAX ],
            'trending'    => [ 'kind' => 'trending', 'limit' => self::TRENDING_MAX ],
            'archive'     => [ 'kind' => 'archive', 'limit' => self::ARCHIVE_MAX ],
        ] as $type_key => $type_cap ) {
            $kept = (int) ( $source_stats[ $type_cap['kind'] ]['kept'] ?? 0 );
            if ( $kept > (int) $type_cap['limit'] ) {
                $type_guidance[ $type_key ] = [ 'count' => $kept, 'limit' => (int) $type_cap['limit'] ];
                self::stat_note( $source_stats, $type_cap['kind'], 'over_type_guidance' );
            }
        }
        if ( $type_guidance ) {
            self::log( 'info', 'Research evidence: some internal source types exceed their per-type guidance; sources were kept (guidance only).', [
                'action'   => self::ACTION,
                'date'     => $date,
                'types'    => $type_guidance,
            ] );
        }
        $cut_metric    = self::build_cut_metric( $source_stats, $cuts, $website_counts, $language_website_sets, $verified );
        $source_mix    = self::source_mix( $verified );
        $source_mix_line = self::source_mix_line( $verified );
        self::log( 'info', 'Research evidence pack built', [
            'action'          => self::ACTION,
            'date'            => $date,
            'topic_key'       => $slug,
            'sources'         => count( $sources ),
            'web_sources'     => $external_usable,
            'verified'        => count( $verified ),
            'quotes_dropped'  => $quotes_dropped,
            'memory_keys'     => count( $memory_keys ),
            'memory_missing'  => count( $memory_missing ),
            'cuts'            => count( $cuts ),
            'source_stats'    => $source_stats,
            'cut_metric'      => $cut_metric,
            'website_guidance'=> $website_guidance,
            'type_guidance'   => $type_guidance,
            'source_mix_line' => $source_mix_line,
        ] );

        return [
            'date'             => $date,
            'topic'            => [
                'topic_key' => $slug,
                'story_key' => $story_key,
                'title'     => $title,
                'angle'     => (string) ( $topic['angle'] ?? '' ),
            ],
            'sources'          => $sources,
            'verified_sources' => $verified,
            'dropped'          => $dropped,
            'source_stats'     => $source_stats,
            'warnings'         => $search_warnings,
            'cuts'             => $cuts,
            'cut_metric'       => $cut_metric,
            'source_mix'       => $source_mix,
            'source_mix_line'  => $source_mix_line,
            'quotes_dropped'   => $quotes_dropped,
            'memory'           => [
                'enabled' => (bool) $bridge_on,
                'keys'    => $memory_keys,
                'missing' => $memory_missing,
                'count'   => $memory_count,
            ],
            'social_search'    => $social_search,
            'search'           => [
                'provider'               => (string) ( $search['provider'] ?? '' ),
                'model'                  => (string) ( $search['model'] ?? '' ),
                'queries_run'            => (array) ( $search['queries_run'] ?? [] ),
                'queries'                => $search_entries,
                'academic'               => $academic_summary,
                'pdf_cost_usd'           => round( $pdf_cost_usd, 6 ),
                'search_languages'       => PressHub_AI_Settings_Storage::get_research_search_languages(),
                'extra_languages_enabled'=> PressHub_AI_Settings_Storage::get_research_extra_search_languages(),
                'min_source_languages'   => (int) $min_languages,
                'language_counts'        => $language_counts,
                'language_websites'      => $language_websites,
                'website_counts'         => $website_counts,
                'website_guidance'       => $website_guidance,
                'type_guidance'          => $type_guidance,
                'warnings'               => $search_warnings,
                'dropped'                => $search_dropped,
                'usage'                  => (array) ( $search['usage'] ?? [] ),
            ],
        ];
    }

    public static function is_verbatim( string $quote, string $source ): bool {
        if ( class_exists( 'PressHub_AI_Daily_Dossier' ) ) {
            return PressHub_AI_Daily_Dossier::is_verbatim( $quote, $source );
        }
        return false !== strpos( $source, $quote );
    }

    /** Clip material for ACTION and record the cut both in Knowledge_Cuts and the pack summary. */
    private static function clip( string $text, int $limit, string $what, array &$cuts ): string {
        $len = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
        if ( $len <= $limit ) {
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::forget_material( self::ACTION, $what );
            }
            return $text;
        }
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            $text = PressHub_AI_Knowledge_Cuts::clip_material( self::ACTION, $text, $limit, $what, '…' );
        } else {
            $text = ( function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : substr( $text, 0, $limit ) ) . '…';
        }
        $cuts[] = [ 'item' => $what, 'reason' => 'clipped', 'limit' => $limit, 'needed' => $len, 'kept' => $limit ];
        return $text;
    }

    /** Record a max-items cut for ACTION. */
    private static function note_max( string $what, int $limit, int $needed, array &$cuts ): void {
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            PressHub_AI_Knowledge_Cuts::note_material( self::ACTION, $what, 'max_items', $limit, $needed );
        }
        $cuts[] = [ 'item' => $what, 'reason' => 'max_items', 'limit' => $limit, 'needed' => $needed ];
    }

    /**
     * Related published archive posts ranked by relevance across the topic's
     * el/en/tr key names (never newest-first). The article being written
     * ($exclude_post_id) is always excluded and recorded.
     *
     * @return array<int, array{id:int,title:string,content:string,date:string,url:string}>
     */
    private static function archive_candidates( array $topic, array $terms, string $date, int $exclude_post_id, array &$stats, array &$cuts ): array {
        $key_names = [];
        if ( isset( $topic['key_names'] ) && is_array( $topic['key_names'] ) ) {
            foreach ( $topic['key_names'] as $names ) {
                foreach ( self::string_list( $names ) as $name ) {
                    $key_names[] = $name;
                }
            }
        }
        $key_names = array_values( array_unique( array_filter( $key_names, 'strlen' ) ) );
        $key_terms = [];
        foreach ( $key_names as $name ) {
            $folded = self::fold( $name );
            if ( '' === $folded ) {
                continue;
            }
            $key_terms[ $folded ] = true;
            foreach ( preg_split( '/\s+/u', $folded, -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $word ) {
                if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $word ) : strlen( $word ) ) >= 3 ) {
                    $key_terms[ $word ] = true;
                }
            }
        }
        $key_terms = array_keys( $key_terms );

        $queries = $key_names;
        if ( empty( $queries ) ) {
            $fallback = trim( (string) ( $topic['title'] ?? '' ) );
            if ( '' !== $fallback ) {
                $queries[] = $fallback;
            }
        }
        if ( empty( $queries ) || ! function_exists( 'get_posts' ) ) {
            return [];
        }

        $raw = [];
        foreach ( array_values( array_unique( $queries ) ) as $query ) {
            $args = [
                'post_type'      => 'post',
                'post_status'    => 'publish',
                'posts_per_page' => self::ARCHIVE_SCAN_MAX,
                's'              => (string) $query,
                'orderby'        => 'relevance',
                'order'          => 'DESC',
                'no_found_rows'  => true,
            ];
            if ( $exclude_post_id > 0 ) {
                $args['post__not_in'] = [ $exclude_post_id ];
            }
            foreach ( (array) get_posts( $args ) as $post ) {
                $pid = self::post_field( $post, 'ID', 0 );
                if ( $pid <= 0 || isset( $raw[ $pid ] ) ) {
                    continue;
                }
                $raw[ $pid ] = $post;
            }
        }

        $candidates = [];
        foreach ( $raw as $pid => $post ) {
            $pid = (int) $pid;
            $ptitle = trim( (string) self::post_field( $post, 'post_title', '' ) );
            $pbody  = (string) self::post_field( $post, 'post_content', '' );
            if ( $pid <= 0 || '' === $ptitle ) {
                self::stat_drop( $stats, 'archive', 'empty' );
                continue;
            }
            if ( $pid === $exclude_post_id ) {
                self::stat_drop( $stats, 'archive', 'current_article' );
                continue;
            }
            $status = (string) self::post_field( $post, 'post_status', '' );
            if ( '' !== $status && 'publish' !== $status ) {
                self::stat_drop( $stats, 'archive', 'not_published' );
                continue;
            }
            $ptype = (string) self::post_field( $post, 'post_type', '' );
            if ( '' !== $ptype && 'post' !== $ptype ) {
                self::stat_drop( $stats, 'archive', 'not_relevant' );
                continue;
            }
            $folded_title = self::fold( $ptitle );
            $folded_body  = self::fold( $pbody );
            $score        = 0;
            if ( $key_terms ) {
                foreach ( $key_terms as $term ) {
                    if ( self::contains_term( $folded_title, $term ) ) {
                        $score += 10;
                    } elseif ( self::contains_term( $folded_body, $term ) ) {
                        $score += 4;
                    }
                }
                if ( $score < 1 ) {
                    self::stat_drop( $stats, 'archive', 'not_relevant' );
                    continue;
                }
            } else {
                $score = self::relevance_score( $ptitle, $terms ) * 2 + self::relevance_score( $pbody, $terms );
                if ( $score < 2 ) {
                    self::stat_drop( $stats, 'archive', 'not_relevant' );
                    continue;
                }
            }
            $pdate = substr( (string) self::post_field( $post, 'post_date', '' ), 0, 10 );
            if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $pdate ) ) {
                $pdate = substr( (string) self::post_field( $post, 'post_date_gmt', '' ), 0, 10 );
            }
            $url = function_exists( 'get_permalink' ) ? (string) get_permalink( $pid ) : (string) self::post_field( $post, 'guid', '' );
            $candidates[] = [
                'id'      => $pid,
                'title'   => $ptitle,
                'content' => $pbody,
                'date'    => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $pdate ) ? $pdate : $date,
                'url'     => $url,
                'score'   => $score,
            ];
        }
        usort( $candidates, static function ( $a, $b ) {
            return ( (int) $b['score'] <=> (int) $a['score'] )
                ?: strcmp( (string) $b['date'], (string) $a['date'] )
                ?: ( (int) $b['id'] <=> (int) $a['id'] );
        } );
        return $candidates;
    }

    /** One archive source from a published PressHub article (citable as "PressHub, <date>"). */
    private static function archive_source( array $article, array &$cuts ): array {
        $body    = trim( PressHub_AI_Research_Web_Fetch::strip_html( (string) ( $article['content'] ?? '' ) ) );
        $title   = self::clean( (string) ( $article['title'] ?? '' ) );
        $content = trim( $title . ( '' !== $body ? "\n" . $body : '' ) );
        $content = self::clip( $content, self::INTERNAL_SOURCE_CHARS, 'archive post ' . (int) ( $article['id'] ?? 0 ), $cuts );
        return [
            'ref'         => 'archive:' . (int) ( $article['id'] ?? 0 ),
            'kind'        => 'internal',
            'source_type' => 'archive',
            'title'       => $title,
            'publisher'   => 'PressHub',
            'url'         => (string) ( $article['url'] ?? '' ),
            'date'        => (string) ( $article['date'] ?? '' ),
            'snippet'     => '',
            'content'     => $content,
            'quotes'      => [],
            'citable'     => false,
        ];
    }

    /** Publisher/label shown for a verified source kind. */
    private static function publisher_for_source( string $source_type, array $source ): string {
        if ( 'archive' === $source_type ) {
            return 'PressHub';
        }
        // Social posts are titled "@account (platform)"; Πηγές then shows
        // that label with the date, without repeating it as the publisher.
        return '';
    }

    /**
     * Resolve a memory item to a still-published PressHub article found in
     * our own database. Never uses a URL or summary from the memory itself.
     *
     * @return array{article:?array,reason:string}
     */
    private static function resolve_memory_article( array $memory, int $exclude_post_id ): array {
        $document_id = isset( $memory['document_id'] ) && is_scalar( $memory['document_id'] ) ? trim( (string) $memory['document_id'] ) : '';
        $hint_id     = isset( $memory['post_id'] ) && is_numeric( $memory['post_id'] ) ? max( 0, (int) $memory['post_id'] ) : 0;
        $doc_date    = '';
        $doc_slug    = '';
        if ( preg_match( '/^research:(\d{4}-\d{2}-\d{2}):(.+)$/u', $document_id, $m ) ) {
            $doc_date = $m[1];
            $doc_slug = sanitize_title( $m[2] );
        }
        if ( '' === $document_id && $hint_id <= 0 ) {
            return [ 'article' => null, 'reason' => 'not_linked' ];
        }

        $origins = [];
        $objects = [];
        if ( $hint_id > 0 ) {
            $origins[ $hint_id ][] = 'hint';
            $hint_post = function_exists( 'get_post' ) ? get_post( $hint_id ) : null;
            if ( is_object( $hint_post ) || is_array( $hint_post ) ) {
                $objects[ $hint_id ] = $hint_post;
            }
        }
        if ( class_exists( 'PressHub_AI_Memory_Bridge' ) && method_exists( 'PressHub_AI_Memory_Bridge', 'get_stored_research' ) ) {
            foreach ( (array) PressHub_AI_Memory_Bridge::get_stored_research() as $stored_post_id => $row ) {
                if ( is_array( $row ) && (int) $stored_post_id > 0 && '' !== $document_id && (string) ( $row['doc'] ?? '' ) === $document_id ) {
                    $origins[ (int) $stored_post_id ][] = 'stored';
                }
            }
        }
        if ( '' !== $doc_date && '' !== $doc_slug && function_exists( 'get_posts' ) ) {
            $meta_queries = [
                [
                    [ 'key' => '_presshub_research_article_date', 'value' => $doc_date ],
                    [ 'key' => '_presshub_research_article_topic_key', 'value' => $doc_slug ],
                ],
                [
                    [ 'key' => '_presshub_research_article_date', 'value' => $doc_date ],
                    [ 'key' => '_presshub_research_article_story_key', 'value' => $doc_slug ],
                ],
            ];
            foreach ( $meta_queries as $meta_query ) {
                $found = get_posts( [
                    'post_type'      => 'post',
                    'post_status'    => 'publish',
                    'posts_per_page' => self::ARCHIVE_SCAN_MAX,
                    'meta_query'     => $meta_query,
                    'no_found_rows'  => true,
                ] );
                foreach ( (array) $found as $post ) {
                    $pid = (int) self::post_field( $post, 'ID', 0 );
                    if ( $pid <= 0 ) {
                        continue;
                    }
                    $origins[ $pid ][] = 'query';
                    if ( ! isset( $objects[ $pid ] ) ) {
                        $objects[ $pid ] = $post;
                    }
                }
            }
            if ( empty( $origins ) ) {
                // Fallback for a database lookup that cannot run a meta query:
                // scan recent published posts and check their own meta below.
                foreach ( (array) get_posts( [
                    'post_type'      => 'post',
                    'post_status'    => 'publish',
                    'posts_per_page' => self::ARCHIVE_SCAN_MAX,
                    'no_found_rows'  => true,
                ] ) as $post ) {
                    $pid = (int) self::post_field( $post, 'ID', 0 );
                    if ( $pid > 0 ) {
                        $origins[ $pid ][] = 'scan';
                        $objects[ $pid ]   = $post;
                    }
                }
            }
        }
        if ( ! isset( $objects[ $hint_id ] ) && $hint_id > 0 && function_exists( 'get_posts' ) ) {
            foreach ( (array) get_posts( [
                'post_type'      => 'post',
                'post_status'    => 'publish',
                'posts_per_page' => self::ARCHIVE_SCAN_MAX,
                'post__in'       => [ $hint_id ],
                'no_found_rows'  => true,
            ] ) as $post ) {
                if ( (int) self::post_field( $post, 'ID', 0 ) === $hint_id ) {
                    $objects[ $hint_id ] = $post;
                    break;
                }
            }
        }
        if ( empty( $origins ) ) {
            return [ 'article' => null, 'reason' => 'not_linked' ];
        }

        $reason = 'not_linked';
        foreach ( $origins as $pid => $origin_list ) {
            $pid = (int) $pid;
            if ( $pid <= 0 ) {
                continue;
            }
            if ( $pid === $exclude_post_id ) {
                $reason = 'current_article';
                continue;
            }
            $post = $objects[ $pid ] ?? null;
            if ( null === $post ) {
                continue;
            }
            $title   = trim( (string) self::post_field( $post, 'post_title', '' ) );
            $content = (string) self::post_field( $post, 'post_content', '' );
            if ( '' === $title ) {
                $reason = 'not_linked';
                continue;
            }
            $status = '';
            if ( function_exists( 'get_post_status' ) ) {
                $s = get_post_status( $pid );
                if ( is_string( $s ) ) {
                    $status = $s;
                }
            }
            if ( '' === $status ) {
                $status = (string) self::post_field( $post, 'post_status', '' );
            }
            if ( '' !== $status && 'publish' !== $status ) {
                $reason = 'linked_article_not_published';
                continue;
            }
            $ptype = (string) self::post_field( $post, 'post_type', '' );
            if ( '' !== $ptype && 'post' !== $ptype ) {
                $reason = 'not_research_article';
                continue;
            }
            $password = (string) self::post_field( $post, 'post_password', '' );
            if ( '' !== $password ) {
                $reason = 'not_public';
                continue;
            }
            $meta_date  = (string) get_post_meta( $pid, '_presshub_research_article_date', true );
            $meta_topic = (string) get_post_meta( $pid, '_presshub_research_article_topic_key', true );
            $meta_story = (string) get_post_meta( $pid, '_presshub_research_article_story_key', true );
            if ( '' !== $meta_date || '' !== $meta_topic || '' !== $meta_story ) {
                if ( '' !== $doc_date && '' !== $meta_date && $meta_date !== $doc_date ) {
                    $reason = 'not_linked';
                    continue;
                }
                if ( '' !== $doc_slug && $meta_topic !== $doc_slug && $meta_story !== $doc_slug ) {
                    $reason = 'not_linked';
                    continue;
                }
            } elseif ( '' !== $doc_slug ) {
                $matched = in_array( 'stored', $origin_list, true ) || in_array( 'hint', $origin_list, true );
                if ( ! $matched ) {
                    $name_slug = sanitize_title( (string) self::post_field( $post, 'post_name', '' ) );
                    $title_slug = sanitize_title( $title );
                    $fold_title = self::fold( $title );
                    $matched = $name_slug === $doc_slug || $title_slug === $doc_slug || false !== strpos( $fold_title, self::fold( $doc_slug ) );
                }
                if ( ! $matched ) {
                    $reason = 'not_linked';
                    continue;
                }
            }
            $pdate = substr( (string) self::post_field( $post, 'post_date', '' ), 0, 10 );
            if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $pdate ) ) {
                $pdate = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $meta_date ) ? $meta_date : $doc_date;
            }
            $url = function_exists( 'get_permalink' ) ? (string) get_permalink( $pid ) : '';
            return [
                'article' => [
                    'id'      => $pid,
                    'title'   => $title,
                    'content' => $content,
                    'date'    => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $pdate ) ? $pdate : self::today(),
                    'url'     => $url,
                ],
                'reason'  => '',
            ];
        }
        return [ 'article' => null, 'reason' => '' !== $reason ? $reason : 'not_linked' ];
    }

    /** Read a field from a post object or array returned by get_posts()/get_post(). */
    private static function post_field( $post, string $field, $default = '' ) {
        if ( is_object( $post ) ) {
            return property_exists( $post, $field ) ? $post->$field : $default;
        }
        if ( is_array( $post ) ) {
            return array_key_exists( $field, $post ) ? $post[ $field ] : $default;
        }
        return $default;
    }

    private static function string_list( $value ): array {
        $out = [];
        foreach ( (array) $value as $v ) {
            if ( is_scalar( $v ) ) {
                $v = trim( (string) $v );
                if ( '' !== $v ) {
                    $out[] = $v;
                }
            }
        }
        return array_values( array_unique( $out ) );
    }

    /** Folded identity terms from the topic's key names and matched entities (strong-match signal). */
    private static function identity_terms( array $topic ): array {
        $out = [];
        $add = static function ( string $text ) use ( &$out ): void {
            $folded = self::fold( $text );
            if ( '' === $folded ) {
                return;
            }
            $out[ $folded ] = true;
            foreach ( preg_split( '/\s+/u', $folded, -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $word ) {
                if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( (string) $word ) : strlen( (string) $word ) ) >= 3 ) {
                    $out[ (string) $word ] = true;
                }
            }
        };
        foreach ( (array) ( $topic['key_names'] ?? [] ) as $names ) {
            foreach ( self::string_list( $names ) as $name ) {
                $add( $name );
            }
        }
        foreach ( self::string_list( $topic['matched_entities'] ?? [] ) as $name ) {
            $add( $name );
        }
        return array_keys( $out );
    }

    /** Score an internal item with terms plus whether it matches an identity term. */
    private static function internal_score( string $text, array $terms, array $identity_terms ): array {
        $score    = self::relevance_score( $text, $terms );
        $folded   = self::fold( $text );
        $identity = false;
        foreach ( $identity_terms as $term ) {
            if ( '' !== (string) $term && self::contains_term( $folded, (string) $term ) ) {
                $identity = true;
                break;
            }
        }
        return [ 'score' => $score, 'identity' => $identity ];
    }

    /** Tighter pre-loop relevance rule for social, trending, document and archive items (#554 slice 2). */
    private static function passes_internal_relevance( array $score ): bool {
        return ! empty( $score['identity'] ) || (int) ( $score['score'] ?? 0 ) >= 2;
    }

    private static function terms( array $topic ): array {
        $out = [];
        // Key names in el/en/tr (including short names such as UN/BM) are the
        // primary identity terms for matching social posts and own articles.
        foreach ( (array) ( $topic['key_names'] ?? [] ) as $names ) {
            foreach ( self::string_list( $names ) as $name ) {
                $folded = self::fold( $name );
                if ( '' === $folded ) {
                    continue;
                }
                $len = function_exists( 'mb_strlen' ) ? mb_strlen( $folded ) : strlen( $folded );
                if ( $len >= 2 ) {
                    $out[ $folded ] = true;
                }
                foreach ( preg_split( '/\s+/u', $folded, -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $word ) {
                    if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $word ) : strlen( $word ) ) >= 3 ) {
                        $out[ $word ] = true;
                    }
                }
            }
        }
        $text = implode( ' ', array_filter( [
            (string) ( $topic['title'] ?? '' ),
            (string) ( $topic['angle'] ?? '' ),
            (string) ( $topic['story_summary'] ?? '' ),
            (string) ( $topic['whats_new'] ?? '' ),
            (string) ( $topic['story_key'] ?? '' ),
            implode( ' ', self::string_list( $topic['key_questions'] ?? [] ) ),
            implode( ' ', self::string_list( $topic['matched_entities'] ?? [] ) ),
            implode( ' ', self::string_list( $topic['matched_dossier_keys'] ?? [] ) ),
        ] ) );
        $folded = self::fold( $text );
        foreach ( preg_split( '/\s+/u', $folded, -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $word ) {
            if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $word ) : strlen( $word ) ) >= 3 ) {
                $out[ $word ] = true;
            }
        }
        return array_keys( $out );
    }

    private static function contains_term( string $folded, string $term ): bool {
        if ( '' === $term || '' === $folded ) {
            return false;
        }
        $len = function_exists( 'mb_strlen' ) ? mb_strlen( $term ) : strlen( $term );
        if ( $len <= 3 ) {
            return 1 === preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $term, '/' ) . '(?![\p{L}\p{N}])/u', $folded );
        }
        $key = $len > 6 ? ( function_exists( 'mb_substr' ) ? mb_substr( $term, 0, 6 ) : substr( $term, 0, 6 ) ) : $term;
        return '' !== $key && false !== strpos( $folded, $key );
    }

    private static function matches_text( string $text, array $terms ): bool {
        return self::relevance_score( $text, $terms ) > 0;
    }

    private static function relevance_score( string $text, array $terms ): int {
        if ( empty( $terms ) ) {
            return 0;
        }
        $folded = self::fold( $text );
        if ( '' === $folded ) {
            return 0;
        }
        $score = 0;
        foreach ( $terms as $term ) {
            if ( self::contains_term( $folded, (string) $term ) ) {
                $score++;
            }
        }
        return $score;
    }

    private static function fold( string $text ): string {
        if ( class_exists( 'PressHub_AI_Stakeholders' ) ) {
            return PressHub_AI_Stakeholders::fold( $text );
        }
        $text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
        return trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text ) );
    }

    private static function clean( string $text ): string {
        $text = wp_strip_all_tags( $text );
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = (string) preg_replace( '/\s+/u', ' ', $text );
        return trim( $text );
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
