<?php
/**
 * Topic-scoped social search jobs for research articles (#565, #554 slice 4).
 *
 * After the day's topics are chosen (and again idempotently when the evidence
 * pack is built), WordPress queues one job per topic for the social worker.
 * The worker claims it only when it announces the topic_social_search
 * capability, scans the topic-chosen search URLs (per language/locale, never
 * a hard-coded Greek/Cyprus query) on X and TikTok and posts the public
 * results back. Results are cached per date/topic and are verified and tagged
 * social_primary by the evidence pipeline; the social monitor store and its
 * used markers are never touched.
 *
 * Routes (presshub-social/v1, worker secret):
 *   POST /worker/social-search/claim     { capabilities: [ topic_social_search ] } -> { job: null | job }
 *   POST /worker/social-search/complete  { id, attempt?, posts?, errors? } -> { ok: bool }
 *   POST /worker/social-search/fail      { id, attempt?, error } -> { ok: bool }
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Research_Social_Search {

    /** Worker capability required to receive a topic social search job. */
    const CAPABILITY = 'topic_social_search';

    /** Job kind seen by the worker. */
    const JOB_KIND = 'topic_social_search';

    const QUEUE_OPTION   = 'presshub_ai_research_social_queue';
    const CACHE_PREFIX   = 'presshub_ai_research_social_';

    /** A claimed job not reported back after this long may be handed out again (s). */
    const CLAIM_TIMEOUT = 10 * 60;
    /** Wait before handing out a failed job again (s, multiplied by attempt). */
    const RETRY_DELAY = 60;
    /** Attempts before a job is dropped and recorded as failed. */
    const MAX_ATTEMPTS = 2;
    /** A job not taken by any worker after this long expires (s). */
    const JOB_TTL = 6 * HOUR_IN_SECONDS;
    /** Protocol protection constant: pages visited for one topic job at most. */
    const MAX_TARGETS = 8;
    /** Days per-date cached results are kept before the daily research cleanup drops them. */
    const CACHE_KEEP_DAYS = 7;
    /** Protocol cap on queued jobs to bound the option size. */
    const MAX_JOBS = 200;

    /** Test clock override. */
    private static ?int $now_override = null;

    public static function set_now( ?int $now ): void {
        self::$now_override = $now;
    }

    public static function now(): int {
        return null !== self::$now_override ? self::$now_override : time();
    }

    public static function valid_date( string $date ): bool {
        return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date );
    }

    public static function job_id( string $date, string $slug ): string {
        return 'social:' . $date . ':' . $slug;
    }

    /** Whether the worker announced the new capability on its claim request. */
    public static function supports_capability( $capabilities ): bool {
        if ( ! is_array( $capabilities ) ) {
            return false;
        }
        foreach ( $capabilities as $capability ) {
            if ( is_scalar( $capability ) && self::CAPABILITY === (string) $capability ) {
                return true;
            }
        }
        return false;
    }

    /* ------------------------------------------------------------------
     * Queue
     * ---------------------------------------------------------------- */

    /** @return array<string, array> */
    public static function get_queue(): array {
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( self::QUEUE_OPTION, 'options' );
        }
        $queue = get_option( self::QUEUE_OPTION, [] );
        return is_array( $queue ) ? $queue : [];
    }

    private static function save_queue( array $queue ): void {
        if ( count( $queue ) > self::MAX_JOBS ) {
            uasort( $queue, static function ( $a, $b ): int {
                return ( (int) ( $a['queued_at'] ?? 0 ) ) <=> ( (int) ( $b['queued_at'] ?? 0 ) );
            } );
            $queue = array_slice( $queue, -self::MAX_JOBS, null, true );
        }
        update_option( self::QUEUE_OPTION, $queue, false );
    }

    /**
     * Queue one topic social search job. Idempotent while a job or a result
     * for the same date/topic exists. Targets use each topic query's own
     * language and locale.
     */
    public static function queue_topic( string $date, string $slug, array $topic ): bool {
        $slug = sanitize_title( $slug );
        if ( ! self::valid_date( $date ) || '' === $slug ) {
            return false;
        }
        if ( self::has_result( $date, $slug ) ) {
            return false;
        }
        $id    = self::job_id( $date, $slug );
        $queue = self::get_queue();
        if ( isset( $queue[ $id ] ) ) {
            return true;
        }
        $queries = self::topic_queries( $topic );
        if ( empty( $queries ) ) {
            self::log( 'info', 'Topic social search not queued: the topic has no usable search query.', [ 'date' => $date, 'slug' => $slug ] );
            return false;
        }
        $max_age = self::max_age_hours();
        $targets = self::build_targets( $queries, $date, $max_age );
        if ( empty( $targets ) ) {
            return false;
        }
        $primary = $queries[0];
        $job     = [
            'id'            => $id,
            'kind'          => self::JOB_KIND,
            'date'          => $date,
            'slug'          => $slug,
            'topic_key'     => $slug,
            'title'         => self::clean( (string) ( $topic['title'] ?? '' ), 200 ),
            'language'      => (string) ( $primary['language'] ?? '' ),
            'locale'        => (string) ( $primary['locale'] ?? '' ),
            'queries'       => $queries,
            'targets'       => $targets,
            'max_age_hours' => $max_age,
            'max_results'   => self::max_results(),
            'queued_at'     => self::now(),
            'attempts'      => 0,
        ];
        $queue[ $id ] = $job;
        self::save_queue( $queue );
        self::log( 'info', 'Research topic social search job queued.', [
            'date'    => $date,
            'slug'    => $slug,
            'language'=> (string) $job['language'],
            'locale'  => (string) $job['locale'],
            'targets' => count( $targets ),
        ] );
        return true;
    }

    /** @return int */
    private static function max_age_hours(): int {
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) && method_exists( 'PressHub_AI_Settings_Storage', 'get_social_monitor_max_age_hours' ) ) {
            return max( 1, (int) PressHub_AI_Settings_Storage::get_social_monitor_max_age_hours() );
        }
        return 24;
    }

    /** @return int */
    private static function max_results(): int {
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) && method_exists( 'PressHub_AI_Settings_Storage', 'get_research_social_max_results' ) ) {
            return max( 1, (int) PressHub_AI_Settings_Storage::get_research_social_max_results() );
        }
        return 6;
    }

    /**
     * Normalised queries of a topic with their query language and locale.
     *
     * @return array<int, array{query:string, language:string, locale:string}>
     */
    public static function topic_queries( array $topic ): array {
        $raw = (array) ( $topic['web_queries'] ?? [] );
        $out = self::normalize_entries( $raw );
        if ( empty( $out ) ) {
            $title = self::clean( (string) ( $topic['title'] ?? '' ), 200 );
            if ( '' !== $title ) {
                $out = self::normalize_entries( [ [ 'query' => $title, 'language' => PressHub_AI_Web_Search::detect_language( $title ) ] ] );
            }
        }
        $queries = [];
        $seen    = [];
        foreach ( $out as $entry ) {
            $key = $entry['language'] . '|' . $entry['query'];
            if ( isset( $seen[ $key ] ) ) {
                continue;
            }
            $seen[ $key ] = true;
            $queries[]    = [
                'query'    => $entry['query'],
                'language' => $entry['language'],
                'locale'   => $entry['locale'],
            ];
        }
        return $queries;
    }

    /**
     * Normalise raw or already-normalised query entries with language + locale.
     *
     * @return array<int, array{query:string, language:string, locale:string}>
     */
    private static function normalize_entries( array $entries ): array {
        if ( class_exists( 'PressHub_AI_Web_Search' ) && method_exists( 'PressHub_AI_Web_Search', 'normalize_queries' ) ) {
            $entries = PressHub_AI_Web_Search::normalize_queries( $entries );
        }
        $out = [];
        foreach ( $entries as $entry ) {
            if ( ! is_array( $entry ) ) {
                continue;
            }
            $query = isset( $entry['query'] ) && is_scalar( $entry['query'] ) ? trim( (string) $entry['query'] ) : '';
            if ( '' === $query ) {
                continue;
            }
            $lang = isset( $entry['language'] ) && is_scalar( $entry['language'] ) ? sanitize_key( (string) $entry['language'] ) : '';
            if ( '' === $lang && class_exists( 'PressHub_AI_Web_Search' ) ) {
                $lang = PressHub_AI_Web_Search::detect_language( $query );
                if ( 'unknown' === $lang ) {
                    $lang = '';
                }
            }
            $locale = '';
            if ( isset( $entry['localization'] ) && is_scalar( $entry['localization'] ) && class_exists( 'PressHub_AI_Web_Search' ) && method_exists( 'PressHub_AI_Web_Search', 'sanitize_localization' ) ) {
                $locale = PressHub_AI_Web_Search::sanitize_localization( (string) $entry['localization'] );
            }
            if ( '' === $locale && '' !== $lang && class_exists( 'PressHub_AI_Web_Search' ) && method_exists( 'PressHub_AI_Web_Search', 'default_localization_for_language' ) ) {
                $locale = PressHub_AI_Web_Search::default_localization_for_language( $lang );
            }
            $out[] = [ 'query' => $query, 'language' => $lang, 'locale' => $locale ];
        }
        return $out;
    }

    /**
     * Worker search pages for the topic's queries, one X and one TikTok search
     * per query, using that query's language and locale (never a fixed
     * Cyprus/Greek query).
     *
     * @param array  $queries        Raw or normalised query entries.
     * @param string $date           Run date (YYYY-MM-DD).
     * @param int    $max_age_hours  Age window for the X since: filter.
     * @return array<int, array{platform:string,url:string,label:string,language:string,locale:string,query:string}>
     */
    public static function build_targets( array $queries, string $date = '', int $max_age_hours = 24 ): array {
        $entries = self::normalize_entries( $queries );
        $since   = '';
        if ( self::valid_date( $date ) ) {
            $since = gmdate( 'Y-m-d', (int) strtotime( $date . ' 00:00:00 UTC' ) - max( 1, $max_age_hours ) * 3600 );
        }
        $targets = [];
        foreach ( $entries as $entry ) {
            $query  = $entry['query'];
            $lang   = $entry['language'];
            $locale = $entry['locale'];
            $xq     = $query . ( '' !== $lang ? ' lang:' . $lang : '' ) . ' -filter:replies -filter:retweets' . ( '' !== $since ? ' since:' . $since : '' );
            $targets[] = [
                'platform' => 'x',
                'url'      => 'https://x.com/search?q=' . rawurlencode( $xq ) . '&src=typed_query&f=top',
                'label'    => 'X: ' . self::clean( $query, 120 ),
                'language' => $lang,
                'locale'   => $locale,
                'query'    => $query,
            ];
            $tt_url = 'https://www.tiktok.com/search/video?q=' . rawurlencode( $query ) . ( '' !== $lang ? '&lang=' . rawurlencode( $lang ) : '' );
            $targets[] = [
                'platform' => 'tiktok',
                'url'      => $tt_url,
                'label'    => 'TikTok: ' . self::clean( $query, 120 ),
                'language' => $lang,
                'locale'   => $locale,
                'query'    => $query,
            ];
        }
        if ( count( $targets ) > self::MAX_TARGETS ) {
            $skipped = count( $targets ) - self::MAX_TARGETS;
            $targets = array_slice( $targets, 0, self::MAX_TARGETS );
            self::log( 'info', 'Topic social search targets were cut to the page limit.', [
                'date'    => $date,
                'kept'    => count( $targets ),
                'skipped' => $skipped,
                'limit'   => self::MAX_TARGETS,
            ] );
        }
        return $targets;
    }

    /* ------------------------------------------------------------------
     * Worker claim / complete / fail
     * ---------------------------------------------------------------- */

    /**
     * Hand the next waiting job to a worker that announced the capability.
     * A worker without the capability gets null and the queue is untouched.
     */
    public static function claim_next( array $capabilities = [] ): ?array {
        if ( ! self::supports_capability( $capabilities ) ) {
            return null;
        }
        $queue = self::get_queue();
        $now   = self::now();
        $dirty = false;
        uasort( $queue, static function ( $a, $b ): int {
            return ( (int) ( $a['queued_at'] ?? 0 ) ) <=> ( (int) ( $b['queued_at'] ?? 0 ) );
        } );
        $picked = null;
        foreach ( $queue as $id => $job ) {
            if ( ! is_array( $job ) ) {
                unset( $queue[ $id ] );
                $dirty = true;
                continue;
            }
            $id = (string) $id;
            if ( (int) ( $job['queued_at'] ?? 0 ) + self::JOB_TTL < $now ) {
                unset( $queue[ $id ] );
                $dirty = true;
                self::log( 'warning', sprintf( 'Topic social search job %s expired before the worker took it.', $id ), [
                    'date' => (string) ( $job['date'] ?? '' ),
                    'slug' => (string) ( $job['slug'] ?? '' ),
                ] );
                continue;
            }
            $claimed = (int) ( $job['claimed_at'] ?? 0 );
            if ( $claimed > 0 && $claimed + self::CLAIM_TIMEOUT > $now ) {
                continue; // In hand.
            }
            if ( (int) ( $job['not_before'] ?? 0 ) > $now ) {
                continue; // Failed recently; waiting before the next try.
            }
            if ( (int) ( $job['attempts'] ?? 0 ) >= self::MAX_ATTEMPTS ) {
                unset( $queue[ $id ] );
                $dirty = true;
                $error = (string) ( $job['last_error'] ?? 'dropped after ' . self::MAX_ATTEMPTS . ' attempts' );
                self::store_result( (string) ( $job['date'] ?? '' ), (string) ( $job['slug'] ?? '' ), [], $error, true );
                self::log( 'warning', sprintf( 'Topic social search job %s dropped after %d attempts: %s', $id, self::MAX_ATTEMPTS, $error ), [
                    'date' => (string) ( $job['date'] ?? '' ),
                    'slug' => (string) ( $job['slug'] ?? '' ),
                ] );
                continue;
            }
            $job['claimed_at'] = $now;
            $job['attempts']   = (int) ( $job['attempts'] ?? 0 ) + 1;
            $queue[ $id ]      = $job;
            $picked            = self::job_payload( $job );
            $dirty             = true;
            break;
        }
        if ( $dirty ) {
            self::save_queue( $queue );
        }
        return $picked;
    }

    private static function job_payload( array $job ): array {
        return [
            'id'            => (string) $job['id'],
            'kind'          => self::JOB_KIND,
            'attempt'       => (int) ( $job['attempts'] ?? 0 ),
            'date'          => (string) ( $job['date'] ?? '' ),
            'slug'          => (string) ( $job['slug'] ?? '' ),
            'topic_key'     => (string) ( $job['topic_key'] ?? ( $job['slug'] ?? '' ) ),
            'title'         => (string) ( $job['title'] ?? '' ),
            'language'      => (string) ( $job['language'] ?? '' ),
            'locale'        => (string) ( $job['locale'] ?? '' ),
            'queries'       => (array) ( $job['queries'] ?? [] ),
            'targets'       => (array) ( $job['targets'] ?? [] ),
            'max_age_hours' => (int) ( $job['max_age_hours'] ?? 24 ),
            'max_results'   => (int) ( $job['max_results'] ?? self::max_results() ),
        ];
    }

    private static function holds_claim( array $job, int $attempt ): bool {
        if ( empty( $job['claimed_at'] ) ) {
            return false;
        }
        return $attempt <= 0 || $attempt === (int) ( $job['attempts'] ?? 0 );
    }

    /** The worker finished a topic social search job. */
    public static function complete( string $id, array $result, int $attempt = 0 ): bool {
        $queue = self::get_queue();
        $job   = $queue[ $id ] ?? null;
        if ( ! is_array( $job ) || ! self::holds_claim( $job, $attempt ) ) {
            return false;
        }
        unset( $queue[ $id ] );
        self::save_queue( $queue );

        $raw_posts = isset( $result['posts'] ) && is_array( $result['posts'] )
            ? $result['posts']
            : ( array_is_list( $result ) ? $result : [] );
        $errors = isset( $result['errors'] ) && is_array( $result['errors'] ) ? $result['errors'] : [];
        if ( $errors ) {
            self::log( 'warning', 'Topic social search worker reported scan problems.', [
                'id'     => $id,
                'errors' => array_slice( $errors, 0, 10 ),
            ] );
        }
        $max     = self::max_results();
        $posts   = self::normalize_posts( $raw_posts, $max );
        $date    = (string) ( $job['date'] ?? '' );
        $slug    = (string) ( $job['slug'] ?? '' );
        self::store_result( $date, $slug, $posts, '', false );
        self::log( 'info', 'Topic social search completed.', [
            'date'       => $date,
            'slug'       => $slug,
            'received'   => count( $raw_posts ),
            'kept'       => count( $posts ),
            'limit'      => $max,
            'dropped'    => max( 0, count( $raw_posts ) - count( $posts ) ),
        ] );
        return true;
    }

    /** The worker could not run a job: hand it out again later, drop after MAX_ATTEMPTS. */
    public static function fail( string $id, string $error, int $attempt = 0 ): bool {
        $queue = self::get_queue();
        $job   = $queue[ $id ] ?? null;
        if ( ! is_array( $job ) || ! self::holds_claim( $job, $attempt ) ) {
            return false;
        }
        $error = mb_substr( trim( $error ), 0, 300 );
        $attempts = (int) ( $job['attempts'] ?? 1 );
        $queue[ $id ]['claimed_at'] = 0;
        $queue[ $id ]['not_before'] = self::now() + self::RETRY_DELAY * max( 1, $attempts );
        $queue[ $id ]['last_error'] = $error;
        if ( $attempts >= self::MAX_ATTEMPTS ) {
            unset( $queue[ $id ] );
            self::store_result( (string) ( $job['date'] ?? '' ), (string) ( $job['slug'] ?? '' ), [], $error, true );
            self::log( 'warning', sprintf( 'Topic social search job %s failed (attempt %d of %d): %s', $id, $attempts, self::MAX_ATTEMPTS, $error ), [
                'date' => (string) ( $job['date'] ?? '' ),
                'slug' => (string) ( $job['slug'] ?? '' ),
            ] );
        } else {
            self::log( 'warning', sprintf( 'Topic social search job %s failed (attempt %d of %d): %s', $id, $attempts, self::MAX_ATTEMPTS, $error ), [
                'date' => (string) ( $job['date'] ?? '' ),
                'slug' => (string) ( $job['slug'] ?? '' ),
            ] );
        }
        self::save_queue( $queue );
        return true;
    }

    /**
     * Normalise worker posts to the stored post shape used by the evidence
     * pipeline: known platform, numeric id, handle, non-empty text, public
     * canonical URL, created timestamp, capped to the result setting.
     */
    public static function normalize_posts( array $posts, int $max_results ): array {
        $out  = [];
        $seen = [];
        $max  = max( 1, $max_results );
        foreach ( $posts as $raw ) {
            if ( ! is_array( $raw ) ) {
                continue;
            }
            $platform = strtolower( trim( (string) ( $raw['platform'] ?? '' ) ) );
            if ( ! in_array( $platform, [ 'x', 'tiktok', 'facebook' ], true ) ) {
                continue;
            }
            $post_id = preg_replace( '/\D+/', '', (string) ( $raw['id'] ?? ( $raw['post_id'] ?? '' ) ) );
            $post_id = (string) $post_id;
            if ( '' === $post_id || strlen( $post_id ) > 25 ) {
                continue;
            }
            $handle = strtolower( ltrim( trim( (string) ( $raw['handle'] ?? '' ) ), '@' ) );
            if ( 'x' === $platform && ! preg_match( '/^[a-z0-9_]{1,15}$/', $handle ) ) {
                continue;
            }
            if ( 'tiktok' === $platform && ! preg_match( '/^[a-z0-9_.]{2,24}$/', $handle ) ) {
                continue;
            }
            if ( 'facebook' === $platform && '' === $handle ) {
                continue;
            }
            $text = self::clean( (string) ( $raw['text'] ?? '' ), 5000 );
            if ( '' === $text ) {
                continue;
            }
            $created_ts = 0;
            if ( isset( $raw['created_ts'] ) && is_numeric( $raw['created_ts'] ) ) {
                $created_ts = (int) $raw['created_ts'];
            } elseif ( isset( $raw['created_at'] ) && is_scalar( $raw['created_at'] ) ) {
                $created_ts = (int) strtotime( (string) $raw['created_at'] );
            }
            if ( $created_ts <= 0 ) {
                continue;
            }
            $raw_url = trim( (string) ( $raw['url'] ?? '' ) );
            if ( 'x' === $platform ) {
                $url = 'https://x.com/' . $handle . '/status/' . $post_id;
            } elseif ( 'tiktok' === $platform ) {
                $url = preg_match( '#^https://(www\.)?tiktok\.com/@[A-Za-z0-9_.]+/(video|photo)/\d+$#i', $raw_url )
                    ? $raw_url
                    : 'https://www.tiktok.com/@' . $handle . '/video/' . $post_id;
            } else {
                if ( '' === $raw_url || ! preg_match( '#^https://([a-z0-9-]+\.)*facebook\.com/#i', $raw_url ) ) {
                    continue;
                }
                $url = $raw_url;
            }
            $id = $platform . '_' . $post_id;
            if ( isset( $seen[ $id ] ) ) {
                continue;
            }
            $seen[ $id ] = true;
            $author      = self::clean( (string) ( $raw['author_name'] ?? '' ), 120 );
            $language    = class_exists( 'PressHub_AI_Web_Search' ) ? PressHub_AI_Web_Search::detect_language( $text ) : '';
            $out[]       = [
                'id'          => $id,
                'platform'    => $platform,
                'post_id'     => $post_id,
                'handle'      => $handle,
                'author_name' => '' !== $author ? $author : '@' . $handle,
                'source_name' => '' !== $author ? $author : '@' . $handle,
                'url'         => $url,
                'text'        => $text,
                'created_ts'  => $created_ts,
                'language'    => $language,
                'source'      => 'topic_search',
            ];
            if ( count( $out ) >= $max ) {
                break;
            }
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     * Results cache
     * ---------------------------------------------------------------- */

    /** Whether a completed (or finally failed) worker answer exists for this date/topic. */
    public static function has_result( string $date, string $slug ): bool {
        if ( ! self::valid_date( $date ) ) {
            return false;
        }
        $cache = get_option( self::CACHE_PREFIX . $date, [] );
        return is_array( $cache ) && isset( $cache[ $slug ] ) && is_array( $cache[ $slug ] );
    }

    /** @return array[] Cached worker posts for this date/topic (empty when none/failed). */
    public static function get_results( string $date, string $slug ): array {
        if ( ! self::has_result( $date, $slug ) ) {
            return [];
        }
        $cache = get_option( self::CACHE_PREFIX . $date, [] );
        $posts = $cache[ $slug ]['posts'] ?? [];
        return is_array( $posts ) ? array_values( $posts ) : [];
    }

    /** Whether a job for this date/topic is still queued or out with a worker. */
    public static function job_pending( string $date, string $slug, ?int $now = null ): bool {
        $id = self::job_id( $date, sanitize_title( $slug ) );
        $queue = self::get_queue();
        if ( ! isset( $queue[ $id ] ) || ! is_array( $queue[ $id ] ) ) {
            return false;
        }
        $now = null === $now ? self::now() : $now;
        return (int) ( $queue[ $id ]['queued_at'] ?? 0 ) + self::JOB_TTL >= $now;
    }

    private static function store_result( string $date, string $slug, array $posts, string $error, bool $failed ): void {
        if ( ! self::valid_date( $date ) || '' === $slug ) {
            return;
        }
        $cache = get_option( self::CACHE_PREFIX . $date, [] );
        $cache = is_array( $cache ) ? $cache : [];
        $cache[ $slug ] = [
            'at'     => self::now(),
            'posts'  => array_values( $posts ),
            'failed' => $failed,
            'error'  => mb_substr( trim( $error ), 0, 300 ),
        ];
        update_option( self::CACHE_PREFIX . $date, $cache, false );
    }

    /** Drop per-date result caches older than the keep window (called by research cleanup). */
    public static function prune( int $keep_days = 0 ): int {
        $keep_days = $keep_days > 0 ? $keep_days : self::CACHE_KEEP_DAYS;
        $cutoff    = gmdate( 'Y-m-d', self::now() - $keep_days * DAY_IN_SECONDS );
        $removed   = 0;
        global $wpdb;
        if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'get_col' ) ) {
            $names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::CACHE_PREFIX ) . '%' ) );
            foreach ( (array) $names as $name ) {
                $date = substr( (string) $name, strlen( self::CACHE_PREFIX ) );
                if ( self::valid_date( $date ) && $date < $cutoff ) {
                    delete_option( (string) $name );
                    $removed++;
                }
            }
        }
        return $removed;
    }

    /* ------------------------------------------------------------------
     * REST (worker, Pull Mode)
     * ---------------------------------------------------------------- */

    public static function register_routes(): void {
        $ns   = PressHub_Social_REST_Controller::REST_NAMESPACE;
        $auth = [ 'PressHub_Social_REST_Controller', 'verify_worker_secret' ];
        register_rest_route( $ns, '/worker/social-search/claim', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'rest_claim' ],
            'permission_callback' => $auth,
        ] );
        register_rest_route( $ns, '/worker/social-search/complete', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'rest_complete' ],
            'permission_callback' => $auth,
        ] );
        register_rest_route( $ns, '/worker/social-search/fail', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'rest_fail' ],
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

    /**
     * POST /worker/social-search/claim
     * Body: { capabilities: [ topic_social_search ] } -> { job: null | job }.
     */
    public static function rest_claim( $request ): array {
        $capabilities = self::param( $request, 'capabilities' );
        return [ 'job' => self::claim_next( is_array( $capabilities ) ? $capabilities : [] ) ];
    }

    /**
     * POST /worker/social-search/complete { id, attempt?, posts?, errors? } -> { ok: bool }.
     */
    public static function rest_complete( $request ): array {
        $id      = (string) self::param( $request, 'id' );
        $attempt = (int) self::param( $request, 'attempt' );
        $posts   = self::param( $request, 'posts' );
        $errors  = self::param( $request, 'errors' );
        return [ 'ok' => self::complete( $id, [
            'posts'  => is_array( $posts ) ? $posts : [],
            'errors' => is_array( $errors ) ? $errors : [],
        ], $attempt ) ];
    }

    /** POST /worker/social-search/fail { id, attempt?, error } -> { ok: bool }. */
    public static function rest_fail( $request ): array {
        return [ 'ok' => self::fail( (string) self::param( $request, 'id' ), (string) self::param( $request, 'error' ), (int) self::param( $request, 'attempt' ) ) ];
    }

    /* ------------------------------------------------------------------
     * Helpers
     * ---------------------------------------------------------------- */

    private static function clean( $value, int $max ): string {
        $value = is_string( $value ) ? $value : '';
        $value = wp_strip_all_tags( $value, false );
        $value = preg_replace( "/[\x00-\x08\x0B\x0C\x0E-\x1F]/u", '', (string) $value );
        $value = trim( (string) preg_replace( '/\s+/u', ' ', (string) $value ) );
        return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
    }

    private static function log( string $level, string $message, array $context = [] ): void {
        if ( class_exists( 'PressHub_AI_Logger' ) && method_exists( 'PressHub_AI_Logger', $level ) ) {
            PressHub_AI_Logger::$level( $message, $context );
        }
    }
}
