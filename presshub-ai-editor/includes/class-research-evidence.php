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
 * dropped and counted. Fewer than two usable external sources (verified URL
 * with page text) fails the topic loudly (D11); a missing search provider or
 * key propagates its WP_Error with no fallback to internal material.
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

    /** D11: fewer usable external sources fails the topic. */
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
            ];
        }
        return $stats;
    }

    private static function stat_keep( array &$stats, string $kind, int $count = 1 ): void {
        if ( ! isset( $stats[ $kind ] ) ) {
            $stats[ $kind ] = [ 'label' => self::source_kind_label( $kind ), 'kept' => 0, 'dropped' => 0, 'reasons' => [], 'notes' => [] ];
        }
        $stats[ $kind ]['kept'] = (int) ( $stats[ $kind ]['kept'] ?? 0 ) + max( 0, $count );
    }

    private static function stat_drop( array &$stats, string $kind, string $reason, int $count = 1 ): void {
        if ( $count <= 0 ) {
            return;
        }
        if ( ! isset( $stats[ $kind ] ) ) {
            $stats[ $kind ] = [ 'label' => self::source_kind_label( $kind ), 'kept' => 0, 'dropped' => 0, 'reasons' => [], 'notes' => [] ];
        }
        $stats[ $kind ]['dropped'] = (int) ( $stats[ $kind ]['dropped'] ?? 0 ) + $count;
        $reason = '' !== $reason ? $reason : 'not_relevant';
        $stats[ $kind ]['reasons'][ $reason ] = (int) ( $stats[ $kind ]['reasons'][ $reason ] ?? 0 ) + $count;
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

        $slug      = sanitize_title( (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? ( $topic['title'] ?? '' ) ) ) );
        if ( '' === $slug ) {
            $slug = 'topic';
        }
        $story_key = sanitize_title( (string) ( $topic['story_key'] ?? '' ) );
        $title     = trim( (string) ( $topic['title'] ?? '' ) );
        $terms     = self::terms( $topic );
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

        // ------------------------------------------------------------------
        // 1. Web search results (Slice 1) + page text + balanced language turns.
        // ------------------------------------------------------------------
        $search = PressHub_AI_Web_Search::search( $query_entries, [ 'defer_selection' => true ] );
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
            ];
        }

        // Turns by language, at most N per website, up to the sources limit.
        $max_web        = PressHub_AI_Settings_Storage::get_research_max_sources_per_topic();
        $max_per_site   = PressHub_AI_Settings_Storage::get_research_max_sources_per_website();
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
        $groups  = [];
        $unknown = [];
        foreach ( $candidates as $cand ) {
            $lang = (string) $cand['language'];
            if ( 'unknown' === $lang || ! in_array( $lang, $turn_langs, true ) ) {
                $unknown[] = $cand;
            } else {
                $groups[ $lang ][] = $cand;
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
        foreach ( $turn_langs as $lang ) {
            if ( ! empty( $groups[ $lang ] ) ) {
                $sort_group( $groups[ $lang ] );
            }
        }
        $sort_group( $unknown );
        $selected        = [];
        $site_counts     = [];
        $selection_drops = [];
        $max_site_needed = [];
        foreach ( $candidates as $cand ) {
            $site = PressHub_AI_Web_Search::site_key( (string) $cand['url'] );
            $max_site_needed[ $site ] = ( $max_site_needed[ $site ] ?? 0 ) + 1;
        }
        while ( count( $selected ) < $max_web ) {
            $picked = false;
            foreach ( $turn_langs as $lang ) {
                if ( count( $selected ) >= $max_web ) {
                    break;
                }
                while ( ! empty( $groups[ $lang ] ) ) {
                    $cand = array_shift( $groups[ $lang ] );
                    $site = PressHub_AI_Web_Search::site_key( (string) $cand['url'] );
                    if ( ( $site_counts[ $site ] ?? 0 ) >= $max_per_site ) {
                        $selection_drops[] = PressHub_AI_Web_Search::dropped_entry( $cand, 'website_cap' );
                        continue;
                    }
                    $site_counts[ $site ] = ( $site_counts[ $site ] ?? 0 ) + 1;
                    $selected[]           = $cand;
                    $picked               = true;
                    break;
                }
            }
            if ( ! $picked ) {
                break;
            }
        }
        while ( count( $selected ) < $max_web && ! empty( $unknown ) ) {
            $cand = array_shift( $unknown );
            $site = PressHub_AI_Web_Search::site_key( (string) $cand['url'] );
            if ( ( $site_counts[ $site ] ?? 0 ) >= $max_per_site ) {
                $selection_drops[] = PressHub_AI_Web_Search::dropped_entry( $cand, 'website_cap' );
                continue;
            }
            $site_counts[ $site ] = ( $site_counts[ $site ] ?? 0 ) + 1;
            $selected[]           = $cand;
        }
        $leftover = 0;
        foreach ( $groups as $list ) {
            foreach ( $list as $cand ) {
                $selection_drops[] = PressHub_AI_Web_Search::dropped_entry( $cand, 'max_sources' );
                $leftover++;
            }
        }
        foreach ( $unknown as $cand ) {
            $selection_drops[] = PressHub_AI_Web_Search::dropped_entry( $cand, 'max_sources' );
            $leftover++;
        }
        $website_cap_drops = array_values( array_filter( $selection_drops, static function ( $d ) {
            return 'website_cap' === ( $d['reason'] ?? '' );
        } ) );
        if ( $website_cap_drops ) {
            $needed = $max_per_site + 1;
            foreach ( $max_site_needed as $count ) {
                if ( $count > $needed ) {
                    $needed = $count;
                }
            }
            $cuts[] = [ 'item' => 'web sources per website', 'reason' => 'website_cap', 'limit' => $max_per_site, 'needed' => $needed ];
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::note_material( self::ACTION, 'web sources per website', 'max_items', $max_per_site, $needed );
            }
        }
        if ( $leftover > 0 ) {
            $needed = count( $selected ) + $leftover;
            $cuts[] = [ 'item' => 'web sources', 'reason' => 'max_sources', 'limit' => $max_web, 'needed' => $needed ];
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::note_material( self::ACTION, 'web sources', 'max_items', $max_web, $needed );
            }
        }
        $web_index = 0;
        foreach ( $selected as $cand ) {
            $url     = (string) $cand['url'];
            $content = (string) $cand['content'];
            if ( '' === $content && $fetch_pages ) {
                $fetched = PressHub_AI_Research_Web_Fetch::fetch( $url );
                if ( is_wp_error( $fetched ) ) {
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
                $dropped[] = [ 'ref' => 'web:candidate-' . (int) $cand['index'], 'url' => $url, 'title' => (string) $cand['title'], 'reason' => 'no_page_text' ];
                self::stat_drop( $source_stats, 'web', 'no_page_text' );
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
            if ( 'unknown' !== $language && in_array( $language, $supported_langs, true ) ) {
                $language_counts[ $language ] = ( $language_counts[ $language ] ?? 0 ) + 1;
            }
        }
        $search_dropped = array_merge( $search_dropped, $selection_drops );
        foreach ( $search_dropped as $sd ) {
            $reason = is_array( $sd ) ? (string) ( $sd['reason'] ?? 'not_relevant' ) : 'not_relevant';
            self::stat_drop( $source_stats, 'web', $reason );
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
        $external_usable = count( array_filter( $sources, static function ( $s ) {
            return in_array( (string) ( $s['kind'] ?? '' ), [ 'web', 'academic' ], true ) && '' !== (string) ( $s['content'] ?? '' );
        } ) );
        if ( $external_usable < self::MIN_EXTERNAL_SOURCES ) {
            self::log( 'error', 'Research evidence: fewer than two usable external sources; the topic cannot proceed.', [
                'action'     => self::ACTION,
                'date'       => $date,
                'topic_key'  => $slug,
                'usable'     => $external_usable,
                'required'   => self::MIN_EXTERNAL_SOURCES,
                'warnings'   => $search_warnings,
            ] );
            return new WP_Error(
                'research_insufficient_sources',
                sprintf(
                    /* translators: 1: usable sources found, 2: required minimum */
                    __( 'Research articles need at least %2$d usable external sources with page text; found %1$d.', 'presshub-ai-editor' ),
                    $external_usable,
                    self::MIN_EXTERNAL_SOURCES
                ),
                [ 'usable' => $external_usable, 'required' => self::MIN_EXTERNAL_SOURCES ]
            );
        }
        $min_languages = PressHub_AI_Settings_Storage::get_research_min_source_languages();
        $found_langs   = array_values( array_keys( array_filter( $language_counts ) ) );
        if ( count( $found_langs ) < $min_languages ) {
            self::log( 'error', 'Research evidence: fewer source languages than the minimum; the topic cannot proceed.', [
                'action'     => self::ACTION,
                'date'       => $date,
                'topic_key'  => $slug,
                'languages'  => $found_langs,
                'required'   => $min_languages,
                'warnings'   => $search_warnings,
            ] );
            return new WP_Error(
                'research_insufficient_source_languages',
                sprintf(
                    /* translators: 1: languages found, 2: minimum languages, 3: found language codes */
                    __( 'Research articles need sources in at least %2$d languages; found %1$d (%3$s).', 'presshub-ai-editor' ),
                    count( $found_langs ),
                    $min_languages,
                    $found_langs ? implode( ', ', $found_langs ) : 'none'
                ),
                [ 'languages' => $found_langs, 'required' => $min_languages, 'warnings' => $search_warnings ]
            );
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
                $needed = count( $candidates );
                if ( $needed > self::DOSSIER_MAX ) {
                    self::note_max( 'dossier stories', self::DOSSIER_MAX, $needed, $cuts );
                    self::stat_drop( $source_stats, 'dossier', 'max_items', $needed - self::DOSSIER_MAX );
                    $candidates = array_slice( $candidates, 0, self::DOSSIER_MAX );
                }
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
                $needed = count( $press );
                if ( $needed > self::PRESS_MAX ) {
                    self::note_max( 'press releases', self::PRESS_MAX, $needed, $cuts );
                    self::stat_drop( $source_stats, 'press_release', 'max_items', $needed - self::PRESS_MAX );
                    $press = array_slice( $press, 0, self::PRESS_MAX );
                }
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
        // 3. Document Portal filings.
        // ------------------------------------------------------------------
        if ( class_exists( 'PressHub_AI_Document_Portal' ) ) {
            $docs = PressHub_AI_Document_Portal::load();
            $matches = [];
            foreach ( $docs as $doc ) {
                if ( ! is_array( $doc ) || empty( $doc['title'] ) ) {
                    self::stat_drop( $source_stats, 'document', 'empty' );
                    continue;
                }
                if ( ! self::matches_text( (string) $doc['title'] . ' ' . (string) ( $doc['source_name'] ?? '' ), $terms ) ) {
                    self::stat_drop( $source_stats, 'document', 'not_relevant' );
                    continue;
                }
                $matches[] = $doc;
            }
            usort( $matches, static function ( $a, $b ) {
                return (int) ( $b['ingested_ts'] ?? 0 ) <=> (int) ( $a['ingested_ts'] ?? 0 );
            } );
            $needed = count( $matches );
            if ( $needed > self::DOCUMENTS_MAX ) {
                self::note_max( 'documents', self::DOCUMENTS_MAX, $needed, $cuts );
                self::stat_drop( $source_stats, 'document', 'max_items', $needed - self::DOCUMENTS_MAX );
                $matches = array_slice( $matches, 0, self::DOCUMENTS_MAX );
            }
            foreach ( $matches as $doc ) {
                $id   = (string) ( $doc['id'] ?? '' );
                $body = isset( $doc['text'] ) && '' !== trim( (string) $doc['text'] )
                    ? (string) $doc['text']
                    : (string) get_option( PressHub_AI_Document_Portal::OPTION_BODY_PREFIX . $id, '' );
                $body = trim( $body );
                if ( '' === $body ) {
                    self::log( 'warning', 'Research evidence: a Document Portal filing had no text.', [ 'action' => self::ACTION, 'ref' => 'document:' . $id ] );
                    self::stat_drop( $source_stats, 'document', 'empty' );
                    continue;
                }
                $content = self::clip( $body, self::INTERNAL_SOURCE_CHARS, 'document ' . (string) $doc['title'], $cuts );
                $ts      = (int) ( $doc['ingested_ts'] ?? 0 );
                $sources[] = [
                    'ref'         => 'document:' . $id,
                    'kind'        => 'internal',
                    'source_type' => 'document',
                    'title'       => self::clean( (string) $doc['title'] ),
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
                $score    = self::relevance_score( $haystack, $terms );
                if ( $score < 1 ) {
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
            if ( count( $matches ) > self::SOCIAL_MAX ) {
                $over = count( $matches ) - self::SOCIAL_MAX;
                self::note_max( 'social posts', self::SOCIAL_MAX, count( $matches ), $cuts );
                self::stat_drop( $source_stats, 'social', 'max_items', $over );
                $matches = array_slice( $matches, 0, self::SOCIAL_MAX );
            }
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
                if ( '' === $text || ! self::matches_text( $text, $terms ) ) {
                    self::stat_drop( $source_stats, 'trending', 'not_relevant' );
                    continue;
                }
                $key = isset( $item['key'] ) && is_scalar( $item['key'] ) && '' !== (string) $item['key'] ? (string) $item['key'] : ( is_string( $ik ) && '' !== $ik ? $ik : 'item-' . $index );
                $matches[] = [ 'key' => $key, 'text' => $text, 'platform' => self::clean( (string) ( $item['platform'] ?? '' ) ), 'url' => trim( (string) ( $item['url'] ?? '' ) ), 'created_ts' => (int) ( $item['created_ts'] ?? 0 ) ];
                $index++;
            }
            if ( count( $matches ) > self::TRENDING_MAX ) {
                $over = count( $matches ) - self::TRENDING_MAX;
                self::note_max( 'trending signals', self::TRENDING_MAX, count( $matches ), $cuts );
                self::stat_drop( $source_stats, 'trending', 'max_items', $over );
                $matches = array_slice( $matches, 0, self::TRENDING_MAX );
            }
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
            $wait = array_key_exists( 'wait_seconds', $options ) && null !== $options['wait_seconds']
                ? max( 0, (int) $options['wait_seconds'] )
                : PressHub_AI_Settings_Storage::get_research_memory_wait_min() * 60;
            PressHub_AI_Memory_Bridge::wait_for_research_recall( $date, $memory_keys, $wait, $memory_missing );
            $memory_cuts = [];
            $memories    = PressHub_AI_Memory_Bridge::research_memories( $date, $memory_keys, self::ACTION, $memory_cuts );
            foreach ( $memory_cuts as $mc ) {
                $cuts[] = $mc;
            }
            $needed = count( $memories );
            if ( $needed > self::MEMORY_MAX ) {
                self::note_max( 'memories', self::MEMORY_MAX, $needed, $cuts );
                self::stat_drop( $source_stats, 'memory', 'max_items', $needed - self::MEMORY_MAX );
                $memories = array_slice( $memories, 0, self::MEMORY_MAX );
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
            if ( count( $matches ) > self::CORRECTIONS_MAX ) {
                self::note_max( 'corrections', self::CORRECTIONS_MAX, count( $matches ), $cuts );
                self::stat_drop( $source_stats, 'correction', 'max_items', count( $matches ) - self::CORRECTIONS_MAX );
                $matches = array_slice( $matches, 0, self::CORRECTIONS_MAX );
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
            if ( count( $matches ) > self::LEDGER_MAX ) {
                self::note_max( 'recent research ledger entries', self::LEDGER_MAX, count( $matches ), $cuts );
                self::stat_drop( $source_stats, 'ledger', 'max_items', count( $matches ) - self::LEDGER_MAX );
                $matches = array_slice( $matches, 0, self::LEDGER_MAX );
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
            $verified[] = [
                'ref'         => (string) ( $source['ref'] ?? '' ),
                'url'         => (string) $sources[ $i ]['url'],
                'title'       => (string) ( $sources[ $i ]['title'] ?? '' ),
                'publisher'   => $publisher,
                'date'        => (string) ( $sources[ $i ]['date'] ?? '' ),
                'source_type' => $source_type,
                'kind'        => (string) ( $sources[ $i ]['kind'] ?? '' ),
                'language'    => (string) ( $sources[ $i ]['language'] ?? '' ),
            ];
        }

        self::log( 'info', 'Research evidence pack built', [
            'action'         => self::ACTION,
            'date'           => $date,
            'topic_key'      => $slug,
            'sources'        => count( $sources ),
            'web_sources'    => $external_usable,
            'verified'       => count( $verified ),
            'quotes_dropped' => $quotes_dropped,
            'memory_keys'    => count( $memory_keys ),
            'memory_missing' => count( $memory_missing ),
            'cuts'           => count( $cuts ),
            'source_stats'   => $source_stats,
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
            'quotes_dropped'   => $quotes_dropped,
            'memory'           => [
                'enabled' => (bool) $bridge_on,
                'keys'    => $memory_keys,
                'missing' => $memory_missing,
                'count'   => $memory_count,
            ],
            'search'           => [
                'provider'               => (string) ( $search['provider'] ?? '' ),
                'model'                  => (string) ( $search['model'] ?? '' ),
                'queries_run'            => (array) ( $search['queries_run'] ?? [] ),
                'queries'                => $query_entries,
                'search_languages'       => PressHub_AI_Settings_Storage::get_research_search_languages(),
                'extra_languages_enabled'=> PressHub_AI_Settings_Storage::get_research_extra_search_languages(),
                'min_source_languages'   => (int) $min_languages,
                'language_counts'        => $language_counts,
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
                if ( $score < 1 ) {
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
        $needed = count( $candidates );
        if ( $needed > self::ARCHIVE_MAX ) {
            self::note_max( 'archive posts', self::ARCHIVE_MAX, $needed, $cuts );
            self::stat_drop( $stats, 'archive', 'max_items', $needed - self::ARCHIVE_MAX );
            $candidates = array_slice( $candidates, 0, self::ARCHIVE_MAX );
        }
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
