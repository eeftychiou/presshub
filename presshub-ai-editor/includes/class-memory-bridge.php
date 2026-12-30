<?php
/**
 * PressHub_AI_Memory_Bridge — long-term memory through Hindsight (2.101.0).
 *
 * Hindsight runs next to the social worker on the editor's home server and
 * listens on localhost only. WordPress never calls it: it keeps a queue of
 * memory jobs, and the worker (Pull Mode) claims them, runs them against
 * Hindsight and posts the results back.
 *
 *   1. After each dossier refresh, on_dossier_refreshed() queues one `retain`
 *      job for the day (the stories whose revision Hindsight has not seen) and
 *      one `recall` job per story that has no recall cached for the day yet.
 *   2. The worker asks POST /worker/memory/claim. A retain job is built at claim
 *      time: one document per story, id `dossier:<date>:<key>`, so a story
 *      updated later in the day replaces its earlier document.
 *   3. It reports POST /worker/memory/complete (recall: the memories found) or
 *      POST /worker/memory/fail. A failed job is handed out again up to
 *      MAX_ATTEMPTS times; a claimed job not reported within CLAIM_TIMEOUT is
 *      handed out again.
 *   4. Recall results land in a cache per day (CACHE_PREFIX . Y-m-d). The
 *      dossier update, the podcast script and the shorts read the cache through
 *      recall_block(); they never wait for the worker. Without a cache (switch
 *      off, worker offline, Hindsight down) every output reads what it read
 *      before.
 *
 * The story ledger (PressHub_Social_Story_Check) still decides what counts as a
 * repeat; the recall block is background already reported, never news.
 *
 * Switch: `presshub_ai_memory_bridge_enabled` (Daily Briefing → Sources, under
 * Daily dossier, default off). Queue, retained revisions, caches and status are
 * runtime state in options (not autoloaded).
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Memory_Bridge {

    /** Runtime state: job id => job. */
    public const QUEUE_OPTION = 'presshub_ai_memory_bridge_queue';

    /** Runtime state: date => [ story key => revision Hindsight has ]. */
    public const RETAINED_OPTION = 'presshub_ai_memory_bridge_retained';

    /** Runtime state: digest entry id => fingerprint of what Hindsight has. */
    public const DIGESTS_OPTION = 'presshub_ai_memory_bridge_digests';

    /** Days of retained revisions kept, so a later backfill skips days Hindsight already has. */
    public const LEDGER_DAYS = 400;

    /** Runtime state: last retain, recall and error, counters. */
    public const STATUS_OPTION = 'presshub_ai_memory_bridge_status';

    /** Recall cache of one day: CACHE_PREFIX . Y-m-d. */
    public const CACHE_PREFIX = 'presshub_ai_memory_recall_';

    /**
     * Research-only recall cache of one day: RESEARCH_CACHE_PREFIX . Y-m-d.
     * Kept apart from the day cache because research recall keeps recent
     * developments (it does not skip the last SKIP_RECENT_DAYS days).
     */
    public const RESEARCH_CACHE_PREFIX = self::CACHE_PREFIX . 'research_';

    /** Research recall namespace: research:<date>:<slug>. */
    public const RESEARCH_NAMESPACE = 'research:';

    /** Memories kept per research recall answer (documented cap; cuts recorded). */
    public const RESEARCH_MAX_MEMORIES = 6;

    /** Default retain mission: PressHub_AI_Settings_Storage::MEMORY_BRIDGE_MISSION_DEFAULT. */
    public const DEFAULT_MISSION = PressHub_AI_Settings_Storage::MEMORY_BRIDGE_MISSION_DEFAULT;

    /** The Hindsight bank PressHub writes to and reads from. */
    public const BANK = 'presshub';

    /** Protocol constant: a claimed job not reported within this time is handed out again (s). */
    public const CLAIM_TIMEOUT = 3600; // 2.104.0: was 1800; the worker waits up to 55 min for a retain.

    /** Protocol constant: tries per job before it is dropped. */
    public const MAX_ATTEMPTS = 3;

    /** A recall job not done within this time is dropped: its day has moved on (s). */
    public const RECALL_TTL = 6 * HOUR_IN_SECONDS;

    /** A retain job not done within this time is dropped (s). */
    public const RETAIN_TTL = 3 * DAY_IN_SECONDS;

    /** Memories asked for per recall (the block keeps at most MAX_PER_STORY of them). */
    public const RECALL_LIMIT = 10;

    /** Memories per story in the prompt block. */
    public const MAX_PER_STORY = 5;

    /** Cache key prefix of a policy fiche's recall (story keys never contain ':'). */
    public const FICHE_PREFIX = 'fiche:';

    /** Memories per policy fiche kept for the fiche updater. */
    public const MAX_PER_FICHE = 8;

    /** Policy fiches recalled per day (the ones the dossier mentions most). */
    public const MAX_FICHE_RECALLS = 6;

    /** Cache key and document id prefix of a person (2.110.0). */
    public const PERSON_PREFIX = 'person:';

    /** Runtime state: person slug => { fp, name } of the profile Hindsight has (2.110.0). */
    public const PEOPLE_OPTION = 'presshub_ai_memory_bridge_people';

    /** Runtime state: post id => { doc, at, fingerprint } of retained published research articles (#449). */
    public const RESEARCH_RETAINED_OPTION = 'presshub_ai_memory_bridge_research_retained';

    /** Person profiles sent per retain job; the rest go in the next one. */
    public const PEOPLE_PER_JOB = 25;

    /** People recalled per dossier refresh (the ones the day's stories name most). */
    public const MAX_PERSON_RECALLS = 10;

    /** Memories per person kept for the prompts. */
    public const MAX_PER_PERSON = 6;

    /** Memories newer than this many days before the day are left out (the editorial memory's 7 days cover them). */
    public const SKIP_RECENT_DAYS = 7;

    /** Characters kept per memory. */
    public const MEMORY_CHARS = 600;

    /** Characters of a story document sent to Hindsight. */
    public const DOCUMENT_CHARS = 8000;

    /** Days of recall caches kept (retained revisions: LEDGER_DAYS). */
    public const KEEP_DAYS = 3;

    /** Jobs kept in the queue (oldest dropped first). */
    private const MAX_JOBS = 500;

    /** Seconds a failed job waits before it is handed out again, times its attempts. */
    public const RETRY_DELAY = 300;

    /** Backfill of older dossiers and daily digests: { started_at, total, done, failed, items, finished_at }. */
    public const BACKFILL_OPTION = 'presshub_ai_memory_bridge_backfill';

    /** admin-post action of the Hub's backfill button. */
    public const POST_BACKFILL = 'presshub_ai_memory_backfill';

    /** Longest recall block a prompt gets; stories past it are left out whole. */
    public const BLOCK_CHARS = 8000;

    /** Clock override for tests. */
    private static ?int $now = null;

    /** Sleeper override for tests (the memory wait loop). */
    private static $sleeper = null;

    public static function set_now( ?int $now ): void {
        self::$now = $now;
    }

    public static function set_sleeper( ?callable $sleeper ): void {
        self::$sleeper = $sleeper;
    }

    private static function now(): int {
        return self::$now ?? time();
    }

    private static bool $hooks_registered = false;

    public static function register_hooks(): void {
        if ( self::$hooks_registered || ! function_exists( 'add_action' ) ) {
            return;
        }
        self::$hooks_registered = true;
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
        add_action( 'presshub_ai_dossier_refreshed', [ __CLASS__, 'on_dossier_refreshed' ], 10, 2 );
        add_action( 'presshub_ai_stakeholders_changed', [ __CLASS__, 'on_stakeholders_changed' ], 10, 0 );
        add_action( 'presshub_ai_prune_memory_entries', [ __CLASS__, 'prune' ], 30, 0 );
        add_action( 'admin_post_' . self::POST_BACKFILL, [ __CLASS__, 'handle_admin_backfill' ] );
        add_action( 'transition_post_status', [ __CLASS__, 'on_post_status_transition' ], 10, 3 );
    }

    /** A published research article is retained once; drafts/previews/held/pending never are. */
    public static function on_post_status_transition( $new_status, $old_status, $post ): void {
        if ( 'publish' !== (string) $new_status || 'publish' === (string) $old_status ) {
            return;
        }
        if ( ! is_object( $post ) || empty( $post->ID ) ) {
            return;
        }
        if ( ! self::enabled() ) {
            return;
        }
        self::queue_research_retain( (int) $post->ID );
    }

    /** Queue the retain of one published research article (id retain:research:<post id>). */
    public static function queue_research_retain( int $post_id ): bool {
        if ( $post_id <= 0 || ! self::enabled() ) {
            return false;
        }
        $post = get_post( $post_id );
        if ( ! is_object( $post ) ) {
            return false;
        }
        $status = function_exists( 'get_post_status' ) ? (string) get_post_status( $post_id ) : (string) ( $post->post_status ?? '' );
        if ( 'publish' !== $status ) {
            return false;
        }
        $date = (string) get_post_meta( $post_id, '_presshub_research_article_date', true );
        if ( ! self::valid_date( $date ) ) {
            return false;
        }
        $slug = sanitize_title( (string) get_post_meta( $post_id, '_presshub_research_article_topic_key', true ) );
        if ( '' === $slug ) {
            $slug = sanitize_title( (string) get_post_meta( $post_id, '_presshub_research_article_story_key', true ) );
        }
        if ( '' === $slug ) {
            $slug = sanitize_title( (string) ( $post->post_name ?? '' ) );
        }
        if ( '' === $slug ) {
            $slug = 'article-' . $post_id;
        }
        $id    = 'retain:research:' . $post_id;
        $queue = self::get_queue();
        if ( isset( $queue[ $id ] ) ) {
            return true;
        }
        $queue[ $id ] = [
            'id'        => $id,
            'kind'      => 'retain',
            'source'    => 'research',
            'post_id'   => $post_id,
            'date'      => $date,
            'topic_key' => $slug,
            'story_key' => sanitize_title( (string) get_post_meta( $post_id, '_presshub_research_article_story_key', true ) ),
            'queued_at' => self::now(),
            'attempts'  => 0,
        ];
        self::save_queue( $queue );
        return true;
    }

    /** @return array<int, array{doc: string, at: int, fingerprint: string}> */
    public static function get_stored_research(): array {
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( self::RESEARCH_RETAINED_OPTION, 'options' );
        }
        $r = get_option( self::RESEARCH_RETAINED_OPTION, [] );
        return is_array( $r ) ? $r : [];
    }

    /**
     * One published research article as a Hindsight document: title, deck,
     * text (trimmed when too long), cuts, sources and date. Null when the
     * article is not published or is not a research article.
     *
     * @return array{document_id: string, content: string, timestamp: string, context: string, metadata: array}|null
     */
    public static function research_document( int $post_id ): ?array {
        if ( $post_id <= 0 ) {
            return null;
        }
        $post = get_post( $post_id );
        if ( ! is_object( $post ) ) {
            return null;
        }
        $status = function_exists( 'get_post_status' ) ? (string) get_post_status( $post_id ) : (string) ( $post->post_status ?? '' );
        if ( 'publish' !== $status ) {
            return null;
        }
        $date = (string) get_post_meta( $post_id, '_presshub_research_article_date', true );
        if ( ! self::valid_date( $date ) ) {
            return null;
        }
        $title = trim( (string) ( $post->post_title ?? '' ) );
        $deck  = trim( (string) ( $post->post_excerpt ?? '' ) );
        if ( '' === $deck && class_exists( 'PressHub_AI_Journalist_History' ) ) {
            $current = PressHub_AI_Journalist_History::current_version( $post_id );
            if ( is_array( $current ) ) {
                $deck = trim( (string) ( $current['data']['summary'] ?? '' ) );
            }
        }
        $html = (string) ( $post->post_content ?? '' );
        $with_breaks = preg_replace( '#<(?:br\s*/?|/p|/h[1-6]|/li|/div)[^>]*>#i', "$0
", $html );
        $text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( (string) $with_breaks ) : strip_tags( (string) $with_breaks ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback when WordPress is not loaded.
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = preg_replace( "/[ \t]+/u", ' ', $text );
        $text = trim( preg_replace( "/\n{3,}/u", "\n\n", (string) $text ) );
        $full_len = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
        $trimmed  = false;
        $cuts     = [];
        $trimmed_text = $text;
        if ( $full_len > self::DOCUMENT_CHARS ) {
            $trimmed      = true;
            $trimmed_text = ( function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::DOCUMENT_CHARS ) : substr( $text, 0, self::DOCUMENT_CHARS ) ) . '…';
            $cuts[]       = [
                'what'   => 'text',
                'reason' => 'clipped',
                'limit'  => self::DOCUMENT_CHARS,
                'needed' => $full_len,
                'kept'   => self::DOCUMENT_CHARS,
            ];
        }
        // Evidence cuts recorded with the work request travel with the retained article.
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            $wr_row = method_exists( 'PressHub_AI_Journalist_History', 'latest_by_kind' )
                ? PressHub_AI_Journalist_History::latest_by_kind( $post_id, 'work_request' )
                : null;
            if ( ! is_array( $wr_row ) && ! method_exists( 'PressHub_AI_Journalist_History', 'latest_by_kind' ) ) {
                foreach ( array_reverse( PressHub_AI_Journalist_History::history( $post_id ) ) as $row ) {
                    if ( 'work_request' === (string) ( $row['kind'] ?? '' ) ) {
                        $wr_row = $row;
                        break;
                    }
                }
            }
            if ( is_array( $wr_row ) ) {
                $pack_cuts = (array) ( $wr_row['data']['evidence_pack']['cuts'] ?? [] );
                foreach ( $pack_cuts as $cut ) {
                    if ( is_array( $cut ) ) {
                        $cuts[] = $cut;
                    } elseif ( is_scalar( $cut ) ) {
                        $cuts[] = [ 'what' => (string) $cut, 'reason' => 'clipped' ];
                    }
                }
            }
        }
        $raw_sources = get_post_meta( $post_id, '_presshub_research_article_sources', true );
        $raw_sources = is_array( $raw_sources ) ? $raw_sources : [];
        $source_records = [];
        $source_urls    = [];
        foreach ( $raw_sources as $src ) {
            if ( is_string( $src ) ) {
                $src = [ 'url' => $src ];
            }
            if ( ! is_array( $src ) ) {
                continue;
            }
            $url = trim( (string) ( $src['url'] ?? ( $src['link'] ?? '' ) ) );
            if ( '' === $url ) {
                continue;
            }
            $source_records[] = [
                'url'   => $url,
                'title' => trim( (string) ( $src['title'] ?? ( $src['name'] ?? '' ) ) ),
                'date'  => trim( (string) ( $src['date'] ?? ( $src['published'] ?? '' ) ) ),
            ];
            $source_urls[] = $url;
        }
        $max_sources = 12;
        if ( count( $source_records ) > $max_sources ) {
            $needed = count( $source_records );
            $source_records = array_slice( $source_records, 0, $max_sources );
            $source_urls    = array_column( $source_records, 'url' );
            $cuts[]         = [
                'what'   => 'sources',
                'reason' => 'max_items',
                'limit'  => $max_sources,
                'needed' => $needed,
                'kept'   => $max_sources,
            ];
        }
        $topic_key = sanitize_title( (string) get_post_meta( $post_id, '_presshub_research_article_topic_key', true ) );
        $story_key = sanitize_title( (string) get_post_meta( $post_id, '_presshub_research_article_story_key', true ) );
        if ( '' === $topic_key ) {
            $topic_key = '' !== $story_key ? $story_key : sanitize_title( (string) ( $post->post_name ?? '' ) );
        }
        if ( '' === $topic_key ) {
            $topic_key = 'article-' . $post_id;
        }
        $gmt = (string) ( $post->post_date_gmt ?? '' );
        if ( '' !== $gmt && '0000-00-00 00:00:00' !== $gmt ) {
            $timestamp = gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $gmt . ' UTC' ) );
        } else {
            $timestamp = $date . 'T12:00:00Z';
        }
        $url = function_exists( 'get_permalink' ) ? (string) get_permalink( $post_id ) : '';
        $lines = [
            'Ημερομηνία: ' . $date,
            'Τίτλος: ' . $title,
        ];
        if ( '' !== $deck ) {
            $lines[] = 'Υπότιτλος: ' . $deck;
        }
        if ( '' !== $story_key ) {
            $lines[] = 'Θέμα: ' . $story_key;
        }
        $lines[] = 'Κείμενο:';
        $lines[] = $trimmed_text;
        $lines[] = 'Πηγές:';
        if ( $source_records ) {
            foreach ( $source_records as $src ) {
                $lines[] = '- ' . $src['title'] . ( '' !== $src['title'] ? ' — ' : '' ) . $src['url'] . ( '' !== $src['date'] ? ' (' . $src['date'] . ')' : '' );
            }
        } else {
            $lines[] = '-';
        }
        if ( $cuts ) {
            $lines[] = 'Περικοπές (τι έμεινε έξω όταν μαζεύτηκε το υλικό):';
            foreach ( $cuts as $cut ) {
                if ( ! is_array( $cut ) ) {
                    continue;
                }
                $what = (string) ( $cut['what'] ?? ( $cut['item'] ?? '' ) );
                $why  = (string) ( $cut['reason'] ?? '' );
                if ( '' !== $what || '' !== $why ) {
                    $lines[] = '- ' . trim( $what . ( '' !== $why ? ' (' . $why . ')' : '' ) );
                }
            }
        }
        return [
            'document_id' => 'research:' . $date . ':' . $topic_key,
            'content'     => implode( "
", $lines ),
            'timestamp'   => $timestamp,
            'context'     => 'PressHub research article',
            'metadata'    => [
                'source'       => 'research',
                'date'         => $date,
                'post_id'      => $post_id,
                'topic_key'    => $topic_key,
                'story_key'    => $story_key,
                'title'        => $title,
                'deck'         => $deck,
                'url'          => $url,
                'text'         => $trimmed_text,
                'trimmed_text' => $trimmed_text,
                'trimmed'      => $trimmed,
                'text_length'  => $full_len,
                'cuts'         => $cuts,
                'sources'      => $source_records,
                'source_urls'  => $source_urls,
            ],
        ];
    }

    /** The bank's retain mission (Settings → What long-term memory keeps). */
    public static function mission(): string {
        return PressHub_AI_Settings_Storage::get_memory_bridge_mission();
    }

    public static function enabled(): bool {
        return class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_memory_bridge_enabled();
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
            uasort( $queue, static function ( $a, $b ) {
                return ( (int) ( $a['queued_at'] ?? 0 ) ) <=> ( (int) ( $b['queued_at'] ?? 0 ) );
            } );
            $evicted = array_slice( $queue, 0, count( $queue ) - self::MAX_JOBS, true );
            $queue   = array_slice( $queue, -self::MAX_JOBS, null, true );
        }
        update_option( self::QUEUE_OPTION, $queue, false );
        foreach ( $evicted ?? [] as $job ) {
            if ( ! empty( $job['backfill'] ) ) {
                self::backfill_step_done( false );
            }
        }
    }

    /**
     * Queue the retain of a day's dossier (one job per day). A job already waiting
     * covers it; a job out with the worker is left alone, and complete() queues the
     * day again when stories changed while it was out.
     */
    public static function queue_retain( string $date ): bool {
        if ( ! self::valid_date( $date ) ) {
            return false;
        }
        $id    = 'retain:dossier:' . $date;
        $queue = self::get_queue();
        if ( isset( $queue[ $id ] ) ) {
            return true;
        }
        $queue[ $id ] = [
            'id'        => $id,
            'kind'      => 'retain',
            'source'    => 'dossier',
            'date'      => $date,
            'queued_at' => self::now(),
            'attempts'  => 0,
        ];
        self::save_queue( $queue );
        return true;
    }

    /** Queue the recall of one story (a job already waiting for it is kept). */
    public static function queue_recall( string $date, string $key, string $query ): bool {
        $query = trim( $query );
        if ( ! self::valid_date( $date ) || '' === $key || '' === $query ) {
            return false;
        }
        $id    = 'recall:' . $date . ':' . $key;
        $queue = self::get_queue();
        if ( isset( $queue[ $id ] ) ) {
            return true;
        }
        $queue[ $id ] = [
            'id'        => $id,
            'kind'      => 'recall',
            'date'      => $date,
            'key'       => $key,
            'query'     => mb_substr( $query, 0, 500 ),
            'queued_at' => self::now(),
            'attempts'  => 0,
        ];
        self::save_queue( $queue );
        return true;
    }

    /**
     * Queue the research recalls of one chosen topic early (when the topic is
     * chosen or the run starts), so the worker can fill the cache before the
     * writer needs it. The keys match PressHub_AI_Research_Evidence::build():
     * <slug>, <slug>-2, ... for the topic's hindsight_queries.
     *
     * @param string[] $queries Hindsight queries of the topic.
     * @return string[] Cache keys queued (empty when the bridge is off).
     */
    public static function queue_research_topic( string $date, string $slug, array $queries ): array {
        if ( ! self::enabled() ) {
            return [];
        }
        $slug = sanitize_title( $slug );
        if ( '' === $slug ) {
            $slug = 'topic';
        }
        $queries = array_values( array_filter( array_map( static function ( $q ) {
            return is_scalar( $q ) ? trim( (string) $q ) : '';
        }, $queries ), 'strlen' ) );
        if ( empty( $queries ) ) {
            return [];
        }
        $keys = [];
        foreach ( $queries as $i => $query ) {
            $key = 0 === $i ? $slug : $slug . '-' . ( $i + 1 );
            $keys[] = $key;
            self::queue_research_recall( $date, $key, $query );
        }
        return $keys;
    }

    /**
     * Queue the recall of older coverage for one research topic question.
     * Uses the existing recall job kind and worker payload (no worker change);
     * the job carries source=research and the namespace research:<date>:<slug>
     * so complete() stores it in the separate research cache, not the day cache.
     */
    public static function queue_research_recall( string $date, string $key, string $query ): bool {
        $key   = trim( $key );
        $query = trim( $query );
        if ( ! self::valid_date( $date ) || '' === $key || '' === $query ) {
            return false;
        }
        $key = mb_substr( $key, 0, 120 );
        $id  = 'recall:' . self::RESEARCH_NAMESPACE . $date . ':' . $key;
        $queue = self::get_queue();
        if ( isset( $queue[ $id ] ) ) {
            return true;
        }
        $queue[ $id ] = [
            'id'        => $id,
            'kind'      => 'recall',
            'source'    => 'research',
            'date'      => $date,
            'key'       => self::RESEARCH_NAMESPACE . $date . ':' . $key,
            'query'     => mb_substr( $query, 0, 500 ),
            'queued_at' => self::now(),
            'attempts'  => 0,
        ];
        self::save_queue( $queue );
        return true;
    }

    /** Job kinds a worker handles when it does not say (workers before 1.18.0). */
    public const DEFAULT_KINDS = [ 'retain', 'recall' ];

    /** Job kinds that carry an editor's correction (handed out before everything else). */
    public const EDITOR_KINDS = [ 'search', 'invalidate', 'forget' ];

    /** Queue the retain of one accepted research lesson (document lesson:<id>). */
    public static function queue_lesson_retain( int $lesson_id ): bool {
        if ( $lesson_id <= 0 || ! self::enabled() ) {
            return false;
        }
        $id    = 'retain:lesson:' . $lesson_id;
        $queue = self::get_queue();
        if ( isset( $queue[ $id ] ) && empty( $queue[ $id ]['claimed_at'] ) ) {
            return true;
        }
        if ( isset( $queue[ $id ] ) ) {
            $queue[ $id ]['requeue'] = true; // Out with the worker: complete() queues it again.
            self::save_queue( $queue );
            return true;
        }
        $queue[ $id ] = [
            'id'        => $id,
            'kind'      => 'retain',
            'source'    => 'lesson',
            'lesson_id' => $lesson_id,
            'queued_at' => self::now(),
            'attempts'  => 0,
        ];
        self::save_queue( $queue );
        return true;
    }

    /** Memories asked for per query of a correction search. */
    public const SEARCH_LIMIT = 20;

    /** Queue the retain of an editor's correction (a job already waiting covers it). */
    public static function queue_correction_retain( string $correction_id ): bool {
        if ( '' === $correction_id ) {
            return false;
        }
        $id    = 'retain:correction:' . $correction_id;
        $queue = self::get_queue();
        if ( isset( $queue[ $id ] ) && empty( $queue[ $id ]['claimed_at'] ) ) {
            return true;
        }
        if ( isset( $queue[ $id ] ) ) {
            $queue[ $id ]['requeue'] = true; // Out with the worker: complete() queues it again.
            self::save_queue( $queue );
            return true;
        }
        $queue[ $id ] = [
            'id'         => $id,
            'kind'       => 'retain',
            'source'     => 'correction',
            'correction' => $correction_id,
            'queued_at'  => self::now(),
            'attempts'   => 0,
        ];
        self::save_queue( $queue );
        return true;
    }

    /** Queue a search of the bank for an editor's correction (replaces one still waiting). */
    public static function queue_search( string $correction_id, array $queries ): bool {
        $queries = array_values( array_filter( array_map( static function ( $q ) {
            return mb_substr( trim( (string) $q ), 0, 500 );
        }, $queries ), 'strlen' ) );
        if ( '' === $correction_id || empty( $queries ) ) {
            return false;
        }
        $id    = 'search:' . $correction_id;
        $queue = self::get_queue();
        $queue[ $id ] = [
            'id'         => $id,
            'kind'       => 'search',
            'correction' => $correction_id,
            'queries'    => array_slice( $queries, 0, 10 ),
            'queued_at'  => self::now(),
            'attempts'   => 0,
        ];
        self::save_queue( $queue );
        return true;
    }

    /** Queue the invalidation of memories an editor marked wrong. */
    public static function queue_invalidate( string $correction_id, array $memory_ids, string $reason ): bool {
        $memory_ids = array_values( array_unique( array_filter( array_map( 'strval', $memory_ids ), 'strlen' ) ) );
        if ( '' === $correction_id || empty( $memory_ids ) ) {
            return false;
        }
        $id    = 'invalidate:' . $correction_id . ':' . substr( md5( implode( ',', $memory_ids ) ), 0, 8 );
        $queue = self::get_queue();
        $queue[ $id ] = [
            'id'         => $id,
            'kind'       => 'invalidate',
            'correction' => $correction_id,
            'memory_ids' => $memory_ids,
            'reason'     => mb_substr( $reason, 0, 300 ),
            'queued_at'  => self::now(),
            'attempts'   => 0,
        ];
        self::save_queue( $queue );
        return true;
    }

    /** Queue the deletion of documents from the bank (a removed correction's own document). */
    public static function queue_forget( array $document_ids ): bool {
        $document_ids = array_values( array_unique( array_filter( array_map( 'strval', $document_ids ), 'strlen' ) ) );
        if ( empty( $document_ids ) ) {
            return false;
        }
        $id    = 'forget:' . substr( md5( implode( ',', $document_ids ) ), 0, 12 );
        $queue = self::get_queue();
        // A retain of the same correction/lesson still waiting has nothing left to send.
        foreach ( $document_ids as $doc ) {
            if ( class_exists( 'PressHub_AI_Corrections' ) && PressHub_AI_Corrections::is_correction_document( $doc ) ) {
                $rid = 'retain:correction:' . substr( $doc, strlen( PressHub_AI_Corrections::DOCUMENT_PREFIX ) );
                if ( isset( $queue[ $rid ] ) && empty( $queue[ $rid ]['claimed_at'] ) ) {
                    unset( $queue[ $rid ] );
                }
            }
            if ( class_exists( 'PressHub_AI_Research_Lessons' ) && PressHub_AI_Research_Lessons::is_lesson_document( $doc ) ) {
                $lid = PressHub_AI_Research_Lessons::lesson_id_from_document( $doc );
                $rid = 'retain:lesson:' . $lid;
                if ( isset( $queue[ $rid ] ) && empty( $queue[ $rid ]['claimed_at'] ) ) {
                    unset( $queue[ $rid ] );
                }
            }
        }
        $queue[ $id ] = [
            'id'           => $id,
            'kind'         => 'forget',
            'document_ids' => $document_ids,
            'queued_at'    => self::now(),
            'attempts'     => 0,
        ];
        self::save_queue( $queue );
        return true;
    }

    /**
     * Drop memories from the recall caches still kept, so today's outputs stop
     * using them before the worker has reached Hindsight.
     *
     * @param string[] $memory_ids
     * @return int Memories dropped.
     */
    public static function forget_cached( array $memory_ids ): int {
        $drop = array_fill_keys( array_map( 'strval', $memory_ids ), true );
        if ( empty( $drop ) ) {
            return 0;
        }
        $n = 0;
        for ( $i = 0; $i < self::KEEP_DAYS; $i++ ) {
            $date  = gmdate( 'Y-m-d', strtotime( self::today() . ' 00:00:00 UTC' ) - $i * DAY_IN_SECONDS );
            $cache = self::get_cache( $date );
            $dirty = false;
            foreach ( $cache as $key => $entry ) {
                $memories = (array) ( $entry['memories'] ?? [] );
                $kept     = array_values( array_filter( $memories, static function ( $m ) use ( $drop ) {
                    return ! isset( $drop[ (string) ( $m['id'] ?? '' ) ] );
                } ) );
                if ( count( $kept ) !== count( $memories ) ) {
                    $n                         += count( $memories ) - count( $kept );
                    $cache[ $key ]['memories'] = $kept;
                    $dirty                     = true;
                }
            }
            if ( $dirty ) {
                update_option( self::CACHE_PREFIX . $date, $cache, false );
            }
            $research = self::get_research_cache( $date );
            $rdirty   = false;
            foreach ( $research as $key => $entry ) {
                $memories = (array) ( $entry['memories'] ?? [] );
                $kept     = array_values( array_filter( $memories, static function ( $m ) use ( $drop ) {
                    return ! isset( $drop[ (string) ( $m['id'] ?? '' ) ] );
                } ) );
                if ( count( $kept ) !== count( $memories ) ) {
                    $n                           += count( $memories ) - count( $kept );
                    $research[ $key ]['memories'] = $kept;
                    $rdirty                       = true;
                }
            }
            if ( $rdirty ) {
                update_option( self::RESEARCH_CACHE_PREFIX . $date, $research, false );
            }
        }
        return $n;
    }

    /**
     * A dossier refresh saved new or changed stories: queue their retain and a
     * recall for each story that has none cached for the day.
     */
    public static function on_dossier_refreshed( $date = '', $dossier = null ): void {
        if ( ! self::enabled() || ! self::valid_date( (string) $date ) || ! is_array( $dossier ) ) {
            return;
        }
        $date = (string) $date;
        if ( ! empty( self::pending_stories( $date, $dossier ) ) ) {
            self::queue_retain( $date );
        }
        $cache = self::get_cache( $date );
        foreach ( (array) ( $dossier['stories'] ?? [] ) as $key => $story ) {
            if ( ! is_array( $story ) || isset( $cache[ (string) $key ] ) ) {
                continue;
            }
            self::queue_recall( $date, (string) $key, self::recall_query( $story ) );
        }
        self::queue_fiche_recalls( $date, $dossier, $cache );
        self::queue_person_recalls( $date, $dossier, $cache );
        // Profiles Hindsight does not have yet (first run, or a change it missed).
        if ( ! empty( self::pending_people()['documents'] ) ) {
            self::queue_people_retain();
        }
    }

    /**
     * Queue a recall for each policy fiche the day's stories mention (unlocked,
     * at most MAX_FICHE_RECALLS, none already cached for the day). The fiche
     * updater turns what comes back into suggestions for the editor.
     */
    private static function queue_fiche_recalls( string $date, array $dossier, array $cache ): void {
        if ( ! class_exists( 'PressHub_AI_Policy_Fiches' ) || ! PressHub_AI_Policy_Fiches::is_enabled() ) {
            return;
        }
        $text = '';
        foreach ( (array) ( $dossier['stories'] ?? [] ) as $story ) {
            if ( is_array( $story ) ) {
                $text .= (string) ( $story['title'] ?? '' ) . "\n" . (string) ( $story['summary'] ?? '' ) . "\n";
            }
        }
        if ( '' === trim( $text ) ) {
            return;
        }
        $n = 0;
        foreach ( PressHub_AI_Policy_Fiches::find_in_text( $text, null, false ) as $slug => $hit ) {
            if ( ! empty( $hit['fiche']['locked'] ) ) {
                continue;
            }
            if ( ++$n > self::MAX_FICHE_RECALLS ) {
                break;
            }
            if ( ! isset( $cache[ self::FICHE_PREFIX . $slug ] ) ) {
                self::queue_fiche_recall( $date, $hit['fiche'] );
            }
        }
    }

    /** Queue the recall of one policy fiche: its title and aliases. */
    public static function queue_fiche_recall( string $date, array $fiche ): bool {
        $slug = (string) ( $fiche['slug'] ?? '' );
        if ( '' === $slug || ! self::enabled() ) {
            return false;
        }
        return self::queue_recall( $date, self::FICHE_PREFIX . $slug, self::fiche_recall_query( $fiche ) );
    }

    /** What a fiche's recall asks: its title and aliases. */
    public static function fiche_recall_query( array $fiche ): string {
        $names = array_merge( [ (string) ( $fiche['title'] ?? '' ) ], array_map( 'strval', (array) ( $fiche['aliases'] ?? [] ) ) );
        $names = array_values( array_unique( array_filter( array_map( 'trim', $names ), 'strlen' ) ) );
        return implode( ', ', $names );
    }

    /**
     * Older coverage recalled for a policy fiche on a day, or null when the
     * switch is off or no recall has come back yet ([] when it found nothing).
     *
     * @return array<int, array{text: string, date: string}>|null
     */
    public static function fiche_memories( string $date, string $slug ): ?array {
        if ( ! self::enabled() ) {
            return null;
        }
        $cache = self::get_cache( $date );
        $entry = $cache[ self::FICHE_PREFIX . $slug ] ?? null;
        return is_array( $entry ) ? (array) ( $entry['memories'] ?? [] ) : null;
    }

    /* ------------------------------------------------------------------
     * People (2.110.0): the person profiles live in Hindsight, and what it
     * knows about a person is recalled before the briefs and podcasts run.
     * ---------------------------------------------------------------- */

    /** The people fiches changed: send the changed profiles to Hindsight. */
    public static function on_stakeholders_changed(): void {
        if ( self::enabled() ) {
            self::queue_people_retain();
        }
    }

    /** Queue the retain of the changed person profiles (one job; it is built at claim time). */
    public static function queue_people_retain(): bool {
        $id    = 'retain:people';
        $queue = self::get_queue();
        if ( isset( $queue[ $id ] ) ) {
            // A waiting job covers it; one out with the worker is queued again by complete().
            return true;
        }
        $queue[ $id ] = [
            'id'        => $id,
            'kind'      => 'retain',
            'source'    => 'people',
            'queued_at' => self::now(),
            'attempts'  => 0,
        ];
        self::save_queue( $queue );
        return true;
    }

    /** @return array<string, array{fp: string, name: string}> slug => profile Hindsight has. */
    public static function get_stored_people(): array {
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( self::PEOPLE_OPTION, 'options' );
        }
        $p = get_option( self::PEOPLE_OPTION, [] );
        return is_array( $p ) ? $p : [];
    }

    /**
     * One person profile as a Hindsight document. An edited fiche is marked as
     * checked by the editors, so it outranks what older coverage said. How many
     * editions named the person and when it was last seen are left out of the
     * text, so a mere sighting does not send the profile again.
     *
     * @return array{document_id: string, content: string, timestamp: string, context: string, metadata: array}
     */
    public static function person_document( string $slug, array $f ): array {
        $verified = 'edited' === ( $f['origin'] ?? '' );
        $name     = (string) ( $f['name'] ?? $slug );
        $lines    = [ 'Φάκελος προσώπου: ' . $name . ( '' !== (string) ( $f['name_en'] ?? '' ) ? ' (' . $f['name_en'] . ')' : '' ) ];
        if ( ! empty( $f['aliases'] ) ) {
            $lines[] = 'Αναφέρεται και ως: ' . implode( ', ', array_map( 'strval', (array) $f['aliases'] ) );
        }
        if ( $verified ) {
            $when    = substr( (string) ( $f['updated_at'] ?? '' ), 0, 10 );
            $lines[] = 'Τα στοιχεία ταυτότητας επιβεβαιώθηκαν από τη σύνταξη του PressHub' . ( self::valid_date( $when ) ? ' στις ' . $when : '' ) . ' και υπερισχύουν της παλαιότερης κάλυψης.';
        }
        $label = $verified ? 'Ιδιότητα (επιβεβαιωμένη)' : 'Ιδιότητα όπως αναφέρθηκε στην κάλυψη';
        if ( '' !== (string) ( $f['role'] ?? '' ) ) {
            $lines[] = $label . ': ' . $f['role'];
        }
        if ( '' !== (string) ( $f['party'] ?? '' ) ) {
            $lines[] = 'Κόμμα / παράταξη: ' . $f['party'];
        }
        if ( '' !== (string) ( $f['bio'] ?? '' ) ) {
            $lines[] = 'Σύντομο βιογραφικό: ' . $f['bio'];
        }
        $positions = (array) ( $f['positions'] ?? [] );
        if ( ! empty( $positions ) ) {
            $lines[] = 'Δηλωμένες θέσεις:';
            foreach ( $positions as $p ) {
                if ( ! is_array( $p ) ) {
                    continue;
                }
                $lines[] = '- ' . ( '' !== (string) ( $p['date'] ?? '' ) ? $p['date'] . ', ' : '' )
                    . ( '' !== (string) ( $p['topic'] ?? '' ) ? $p['topic'] . ': ' : '' )
                    . (string) ( $p['position'] ?? '' )
                    . ( '' !== (string) ( $p['url'] ?? '' ) ? ' (' . $p['url'] . ')' : '' );
            }
        }
        if ( '' !== (string) ( $f['first_seen'] ?? '' ) ) {
            $lines[] = 'Πρώτη αναφορά στις ενημερώσεις του PressHub: ' . $f['first_seen'];
        }
        $text = implode( "\n", $lines );
        if ( mb_strlen( $text ) > self::DOCUMENT_CHARS ) {
            $text = mb_substr( $text, 0, self::DOCUMENT_CHARS ) . '…';
        }
        $when = (string) ( $f['last_seen'] ?? '' );
        if ( $verified && self::valid_date( substr( (string) ( $f['updated_at'] ?? '' ), 0, 10 ) ) ) {
            $when = max( $when, substr( (string) $f['updated_at'], 0, 10 ) );
        }
        if ( ! self::valid_date( $when ) ) {
            $when = self::today();
        }
        return [
            'document_id' => self::PERSON_PREFIX . $slug,
            'content'     => $text,
            'timestamp'   => $when . 'T12:00:00Z',
            'context'     => $verified ? 'PressHub person profile, checked by the editors' : 'PressHub person profile',
            'metadata'    => [
                'source'   => 'person',
                'slug'     => $slug,
                'verified' => $verified ? '1' : '0',
                'date'     => $when,
            ],
        ];
    }

    /** The document that replaces the profile of a person merged into another one. */
    public static function merged_person_document( string $slug, string $old_name, array $into ): array {
        $name = (string) ( $into['name'] ?? '' );
        $en   = (string) ( $into['name_en'] ?? '' );
        return [
            'document_id' => self::PERSON_PREFIX . $slug,
            'content'     => sprintf( 'Το πρόσωπο «%s» είναι το ίδιο με «%s»%s. Ο χωριστός φάκελος συγχωνεύτηκε από τη σύνταξη του PressHub.', $old_name, $name, '' !== $en ? ' (' . $en . ')' : '' ),
            'timestamp'   => self::today() . 'T12:00:00Z',
            'context'     => 'PressHub person profile, checked by the editors',
            'metadata'    => [ 'source' => 'person', 'slug' => $slug, 'verified' => '1', 'merged' => '1', 'date' => self::today() ],
        ];
    }

    /**
     * Person profiles Hindsight does not have as they stand now, at most
     * PEOPLE_PER_JOB. Excluded fiches are not sent. A stored profile whose fiche
     * was merged into another (its name is now that fiche's alias) is replaced by
     * a note naming the other person; one that is simply gone (the oldest fiches
     * are dropped past the cap) stays in Hindsight and is forgotten here.
     *
     * @return array{documents: array, sent: array<string, array{fp: string, name: string}>, forget: string[], more: bool}
     */
    public static function pending_people(): array {
        $out = [ 'documents' => [], 'sent' => [], 'forget' => [], 'more' => false ];
        if ( ! class_exists( 'PressHub_AI_Stakeholders' ) || ! PressHub_AI_Stakeholders::is_enabled() ) {
            return $out;
        }
        $fiches = PressHub_AI_Stakeholders::all();
        $stored = self::get_stored_people();
        $add    = static function ( string $slug, array $doc, string $name ) use ( &$out, $stored ): bool {
            $fp = substr( md5( $doc['content'] ), 0, 16 );
            if ( $fp === (string) ( $stored[ $slug ]['fp'] ?? '' ) ) {
                return true;
            }
            if ( count( $out['documents'] ) >= self::PEOPLE_PER_JOB ) {
                $out['more'] = true;
                return false;
            }
            $out['documents'][]   = $doc;
            $out['sent'][ $slug ] = [ 'fp' => $fp, 'name' => $name ];
            return true;
        };
        // Most mentioned first, so the people in the news are stored first.
        uasort( $fiches, static function ( $a, $b ) {
            return [ (string) $b['last_seen'], (int) $b['mentions'] ] <=> [ (string) $a['last_seen'], (int) $a['mentions'] ];
        } );
        foreach ( $fiches as $slug => $f ) {
            if ( ! empty( $f['excluded'] ) ) {
                continue;
            }
            if ( ! $add( (string) $slug, self::person_document( (string) $slug, $f ), (string) $f['name'] ) ) {
                break;
            }
        }
        foreach ( $stored as $slug => $info ) {
            $slug = (string) $slug;
            if ( isset( $fiches[ $slug ] ) || ! empty( $info['merged'] ) ) {
                continue;
            }
            $old  = (string) ( $info['name'] ?? '' );
            $into = '' !== $old ? PressHub_AI_Stakeholders::find_slug( $fiches, $old ) : '';
            if ( '' === $into ) {
                $out['forget'][] = $slug;
                continue;
            }
            if ( ! $add( $slug, self::merged_person_document( $slug, $old, $fiches[ $into ] ), $old ) ) {
                break;
            }
            if ( isset( $out['sent'][ $slug ] ) ) {
                $out['sent'][ $slug ]['merged'] = true;
            }
        }
        return $out;
    }

    /**
     * Queue a recall for each person the day's stories name (not excluded, at
     * most MAX_PERSON_RECALLS, none already cached for the day).
     */
    private static function queue_person_recalls( string $date, array $dossier, array $cache ): void {
        if ( ! class_exists( 'PressHub_AI_Stakeholders' ) || ! PressHub_AI_Stakeholders::is_enabled() ) {
            return;
        }
        $text = '';
        foreach ( (array) ( $dossier['stories'] ?? [] ) as $story ) {
            if ( is_array( $story ) ) {
                $text .= (string) ( $story['title'] ?? '' ) . "\n" . (string) ( $story['summary'] ?? '' ) . "\n";
            }
        }
        if ( '' === trim( $text ) ) {
            return;
        }
        $n = 0;
        foreach ( PressHub_AI_Stakeholders::find_in_text( $text ) as $slug => $hit ) {
            if ( ++$n > self::MAX_PERSON_RECALLS ) {
                break;
            }
            if ( ! isset( $cache[ self::PERSON_PREFIX . $slug ] ) ) {
                self::queue_person_recall( $date, (string) $slug, $hit['fiche'] );
            }
        }
    }

    /** Queue the recall of one person for a day (a job already waiting for it is kept). */
    public static function queue_person_recall( string $date, string $slug, array $fiche ): bool {
        if ( '' === $slug || ! self::enabled() ) {
            return false;
        }
        return self::queue_recall( $date, self::PERSON_PREFIX . $slug, self::person_recall_query( $fiche ) );
    }

    /** What a person's recall asks: the name, the English name and the aliases. */
    public static function person_recall_query( array $fiche ): string {
        $names = array_merge( [ (string) ( $fiche['name'] ?? '' ), (string) ( $fiche['name_en'] ?? '' ) ], array_map( 'strval', (array) ( $fiche['aliases'] ?? [] ) ) );
        $names = array_values( array_unique( array_filter( array_map( 'trim', $names ), 'strlen' ) ) );
        return implode( ', ', $names );
    }

    /**
     * What Hindsight knows about a person on a day, or null when the switch is
     * off or no recall has come back yet ([] when it found nothing).
     *
     * @return array<int, array{text: string, date: string}>|null
     */
    public static function person_memories( string $date, string $slug ): ?array {
        if ( ! self::enabled() ) {
            return null;
        }
        $entry = self::get_cache( $date )[ self::PERSON_PREFIX . $slug ] ?? null;
        return is_array( $entry ) ? (array) ( $entry['memories'] ?? [] ) : null;
    }

    /** What a story's recall asks: its title and the start of its summary. */
    public static function recall_query( array $story ): string {
        $title   = trim( (string) ( $story['title'] ?? '' ) );
        $summary = trim( (string) ( $story['summary'] ?? '' ) );
        if ( '' !== $summary ) {
            $summary = mb_substr( $summary, 0, 240 );
        }
        return trim( $title . ( '' !== $summary ? '. ' . $summary : '' ) );
    }

    /**
     * Stories of a day's dossier whose revision Hindsight has not seen.
     *
     * @return array<string, array> key => story
     */
    public static function pending_stories( string $date, array $dossier, ?array $retained = null ): array {
        $retained = $retained ?? self::get_retained();
        $seen     = (array) ( $retained[ $date ] ?? [] );
        $pending  = [];
        foreach ( (array) ( $dossier['stories'] ?? [] ) as $key => $story ) {
            if ( ! is_array( $story ) ) {
                continue;
            }
            if ( (int) ( $story['revision'] ?? 1 ) > (int) ( $seen[ (string) $key ] ?? 0 ) ) {
                $pending[ (string) $key ] = $story;
            }
        }
        return $pending;
    }

    /**
     * One story as a Hindsight document.
     *
     * @return array{id: string, content: string, timestamp: string, metadata: array}
     */
    public static function story_document( string $date, string $key, array $story, array $dossier ): array {
        $content = class_exists( 'PressHub_AI_Daily_Dossier' )
            ? PressHub_AI_Daily_Dossier::render_story( $story, $dossier, true )
            : (string) ( $story['title'] ?? '' );
        $content = sprintf( "Ημερομηνία: %s\n%s", $date, $content );
        if ( mb_strlen( $content ) > self::DOCUMENT_CHARS ) {
            $content = mb_substr( $content, 0, self::DOCUMENT_CHARS ) . '…';
        }
        return [
            'document_id' => 'dossier:' . $date . ':' . $key,
            'content'   => $content,
            'timestamp' => $date . 'T12:00:00Z',
            'metadata'  => [
                'source'    => 'dossier',
                'date'      => $date,
                'story_key' => $key,
                'revision'  => (string) (int) ( $story['revision'] ?? 1 ),
                'status'    => (string) ( $story['status'] ?? '' ),
            ],
        ];
    }

    /**
     * Hand out the next job: recalls first (they feed today's outputs), then
     * retains, oldest first. Expired jobs and retains with nothing left to send
     * are dropped on the way.
     *
     * @return array|null The job as the worker sees it.
     */
    public static function claim_next( ?array $kinds = null ): ?array {
        $kinds = self::kinds( $kinds );
        // A backfill day with nothing to send is skipped; try the next ones.
        for ( $i = 0; $i < 50; $i++ ) {
            $job = self::claim_once( $kinds );
            if ( null !== $job ) {
                return $job;
            }
            $b = self::get_backfill();
            if ( empty( $b['items'] ) || ! empty( $b['finished_at'] ) ) {
                return null;
            }
        }
        return null;
    }

    /** The job kinds a worker named, limited to known ones; DEFAULT_KINDS when it named none. */
    public static function kinds( ?array $kinds ): array {
        $known = array_merge( self::DEFAULT_KINDS, self::EDITOR_KINDS );
        $kinds = array_values( array_intersect( $known, array_map( 'strval', (array) $kinds ) ) );
        return empty( $kinds ) ? self::DEFAULT_KINDS : $kinds;
    }

    /** Order of hand-out: editor corrections, research recalls, other recalls, live retains, the backfill. */
    private static function priority( array $job ): int {
        if ( in_array( $job['kind'] ?? '', self::EDITOR_KINDS, true ) || 'correction' === ( $job['source'] ?? '' ) ) {
            return 0;
        }
        if ( 'recall' === ( $job['kind'] ?? '' ) ) {
            return 'research' === ( $job['source'] ?? '' ) ? 1 : 2;
        }
        return empty( $job['backfill'] ) ? 3 : 4;
    }

    private static function claim_once( array $kinds = self::DEFAULT_KINDS ): ?array {
        $queue = self::get_queue();
        $now   = self::now();
        $dirty = self::feed_backfill( $queue );
        uasort( $queue, static function ( $a, $b ) {
            return ( self::priority( $a ) <=> self::priority( $b ) ) ?: ( (int) ( $a['queued_at'] ?? 0 ) <=> (int) ( $b['queued_at'] ?? 0 ) );
        } );
        $picked = null;
        foreach ( $queue as $id => $job ) {
            if ( ! in_array( (string) ( $job['kind'] ?? '' ), $kinds, true ) ) {
                continue; // This worker cannot run it; an updated one will.
            }
            $ttl = 'recall' === ( $job['kind'] ?? '' ) ? self::RECALL_TTL : self::RETAIN_TTL;
            if ( (int) ( $job['queued_at'] ?? 0 ) + $ttl < $now ) {
                unset( $queue[ $id ] );
                $dirty = true;
                self::log( 'info', sprintf( 'Memory job %s expired before the worker took it.', $id ) );
                self::correction_failed( $job, 'The worker did not take the job in time.', true );
                if ( ! empty( $job['backfill'] ) ) {
                    self::save_queue( $queue );
                    self::backfill_step_done( false );
                }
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
                self::note_error( sprintf( 'Memory job %s dropped after %d attempts.', $id, self::MAX_ATTEMPTS ) );
                self::correction_failed( $job, (string) ( $job['last_error'] ?? 'dropped after ' . self::MAX_ATTEMPTS . ' attempts' ), true );
                if ( ! empty( $job['backfill'] ) && ! self::backfill_requeue( $job ) ) {
                    self::save_queue( $queue );
                    self::backfill_step_done( false );
                }
                continue;
            }
            $payload = self::job_payload( $job );
            if ( null === $payload ) {
                unset( $queue[ $id ] );
                $dirty = true;
                if ( ! empty( $job['backfill'] ) ) {
                    self::save_queue( $queue );
                    self::backfill_step_done( true ); // Already stored, or nothing in it.
                }
                continue;
            }
            $job['claimed_at'] = $now;
            $job['attempts']   = (int) ( $job['attempts'] ?? 0 ) + 1;
            if ( 'retain' === $job['kind'] ) {
                $job['sent']        = $payload['sent'] ?? [];
                $job['fingerprint'] = (string) ( $payload['fingerprint'] ?? '' );
                unset( $payload['sent'], $payload['fingerprint'] );
            }
            $job['documents'] = count( (array) ( $payload['documents'] ?? [] ) );
            $queue[ $id ] = $job;
            $dirty        = true;
            $picked       = $payload + [ 'id' => $id, 'kind' => $job['kind'], 'attempt' => $job['attempts'], 'bank' => self::BANK ];
            break;
        }
        if ( $dirty ) {
            self::save_queue( $queue );
        }
        return $picked;
    }

    /** The work a job carries, built now; null when there is nothing to do. */
    private static function job_payload( array $job ): ?array {
        $kind = (string) ( $job['kind'] ?? '' );
        if ( 'search' === $kind ) {
            return [ 'queries' => array_values( (array) ( $job['queries'] ?? [] ) ), 'limit' => self::SEARCH_LIMIT ];
        }
        if ( 'invalidate' === $kind ) {
            return [ 'memory_ids' => array_values( (array) ( $job['memory_ids'] ?? [] ) ), 'reason' => (string) ( $job['reason'] ?? '' ) ];
        }
        if ( 'forget' === $kind ) {
            return [ 'document_ids' => array_values( (array) ( $job['document_ids'] ?? [] ) ) ];
        }
        if ( 'retain' === $kind && 'correction' === ( $job['source'] ?? '' ) ) {
            $doc = class_exists( 'PressHub_AI_Corrections' ) ? PressHub_AI_Corrections::document( (string) ( $job['correction'] ?? '' ) ) : null;
            return null === $doc ? null : [ 'documents' => [ $doc ], 'sent' => [] ];
        }
        if ( 'recall' === ( $job['kind'] ?? '' ) ) {
            return [
                'query' => (string) ( $job['query'] ?? '' ),
                // A fiche spans weeks of coverage and its last 7 days are left out: ask for more.
                // A person is asked for more too: a profile spans every story that named them.
                'limit' => self::is_wide_key( (string) ( $job['key'] ?? '' ) ) ? 2 * self::RECALL_LIMIT : self::RECALL_LIMIT,
                'date'  => (string) ( $job['date'] ?? '' ),
            ];
        }
        if ( 'retain' === ( $job['kind'] ?? '' ) && 'lesson' === ( $job['source'] ?? '' ) ) {
            $lesson_id = (int) ( $job['lesson_id'] ?? 0 );
            $doc       = ( $lesson_id > 0 && class_exists( 'PressHub_AI_Research_Lessons' ) ) ? PressHub_AI_Research_Lessons::document( $lesson_id ) : null;
            return null === $doc ? null : [ 'documents' => [ $doc ], 'sent' => [] ];
        }
        if ( 'retain' === ( $job['kind'] ?? '' ) && 'research' === ( $job['source'] ?? '' ) ) {
            $post_id = (int) ( $job['post_id'] ?? 0 );
            $doc     = self::research_document( $post_id );
            if ( null === $doc ) {
                return null;
            }
            $fingerprint = self::fingerprint( [ $doc ] );
            $stored      = self::get_stored_research();
            if ( '' !== (string) ( $stored[ $post_id ]['fingerprint'] ?? '' ) && $fingerprint === (string) $stored[ $post_id ]['fingerprint'] ) {
                return null;
            }
            return [ 'documents' => [ $doc ], 'sent' => [], 'fingerprint' => $fingerprint ];
        }
        if ( 'retain' === ( $job['kind'] ?? '' ) && 'people' === ( $job['source'] ?? '' ) ) {
            $pending = self::pending_people();
            if ( ! empty( $pending['forget'] ) ) {
                $stored = self::get_stored_people();
                foreach ( $pending['forget'] as $slug ) {
                    unset( $stored[ $slug ] );
                }
                update_option( self::PEOPLE_OPTION, $stored, false );
            }
            if ( empty( $pending['documents'] ) ) {
                return null;
            }
            return [ 'documents' => $pending['documents'], 'sent' => $pending['sent'] ];
        }
        if ( 'retain' === ( $job['kind'] ?? '' ) && 'digest' === ( $job['source'] ?? '' ) ) {
            $entry_id  = (int) ( $job['entry_id'] ?? 0 );
            $documents = self::digest_documents( $entry_id );
            if ( empty( $documents ) ) {
                return null;
            }
            $fingerprint = self::fingerprint( $documents );
            // Hindsight already has this digest as it stands now.
            if ( $fingerprint === ( self::get_stored_digests()[ $entry_id ] ?? '' ) ) {
                return null;
            }
            return [ 'documents' => $documents, 'sent' => [], 'fingerprint' => $fingerprint ];
        }
        if ( 'retain' !== ( $job['kind'] ?? '' ) || ! class_exists( 'PressHub_AI_Daily_Dossier' ) ) {
            return null;
        }
        $date    = (string) ( $job['date'] ?? '' );
        $dossier = PressHub_AI_Daily_Dossier::load( $date );
        if ( null === $dossier ) {
            return null;
        }
        $documents = [];
        $sent      = [];
        foreach ( self::pending_stories( $date, $dossier ) as $key => $story ) {
            $documents[]  = self::story_document( $date, (string) $key, $story, $dossier );
            $sent[ $key ] = (int) ( $story['revision'] ?? 1 );
        }
        if ( empty( $documents ) ) {
            return null;
        }
        return [ 'documents' => $documents, 'sent' => $sent ];
    }

    /**
     * The worker finished a job.
     *
     * @param array $result recall and search: { memories: [ { id?, text, date?, document_id?, metadata? } ] };
     *                      invalidate: { invalidated: [ id ], missing: [ id ] }.
     */
    public static function complete( string $id, array $result, int $attempt = 0 ): bool {
        $queue = self::get_queue();
        $job   = $queue[ $id ] ?? null;
        if ( ! is_array( $job ) || ! self::holds_claim( $job, $attempt ) ) {
            return false;
        }
        unset( $queue[ $id ] );
        self::save_queue( $queue );

        $status = self::get_status();
        $cid    = (string) ( $job['correction'] ?? '' );
        if ( 'search' === $job['kind'] ) {
            class_exists( 'PressHub_AI_Corrections' ) && PressHub_AI_Corrections::search_done( $cid, (array) ( $result['memories'] ?? [] ) );
        } elseif ( 'invalidate' === $job['kind'] ) {
            $done    = array_values( array_intersect( (array) $job['memory_ids'], array_map( 'strval', (array) ( $result['invalidated'] ?? [] ) ) ) );
            $missing = array_values( array_intersect( (array) $job['memory_ids'], array_map( 'strval', (array) ( $result['missing'] ?? [] ) ) ) );
            class_exists( 'PressHub_AI_Corrections' ) && PressHub_AI_Corrections::invalidate_done( $cid, $done, $missing );
            self::log( 'info', sprintf( 'Memory job %s: %d memories invalidated in Hindsight, %d already gone.', $id, count( $done ), count( $missing ) ) );
        } elseif ( 'forget' === $job['kind'] ) {
            self::log( 'info', sprintf( 'Memory job %s: %d documents deleted from Hindsight.', $id, count( (array) ( $job['document_ids'] ?? [] ) ) ) );
        } elseif ( 'lesson' === ( $job['source'] ?? '' ) ) {
            $lesson_id = (int) ( $job['lesson_id'] ?? 0 );
            $status['last_retain'] = self::now();
            $status['retained']    = (int) ( $status['retained'] ?? 0 ) + 1;
            if ( ! empty( $job['requeue'] ) && class_exists( 'PressHub_AI_Research_Lessons' ) ) {
                $lesson = PressHub_AI_Research_Lessons::get_lesson( $lesson_id );
                if ( is_array( $lesson ) && 'accepted' === (string) ( $lesson['status'] ?? '' ) ) {
                    self::queue_lesson_retain( $lesson_id );
                }
            }
            self::log( 'info', sprintf( 'Memory job %s: lesson %d mirrored to Hindsight.', $id, $lesson_id ) );
        } elseif ( 'correction' === ( $job['source'] ?? '' ) ) {
            class_exists( 'PressHub_AI_Corrections' ) && PressHub_AI_Corrections::retained( $cid );
            $status['last_retain'] = self::now();
            $status['retained']    = (int) ( $status['retained'] ?? 0 ) + 1;
            if ( ! empty( $job['requeue'] ) ) {
                self::queue_correction_retain( $cid ); // Edited while the job was out.
            }
        } elseif ( 'recall' === $job['kind'] && 'research' === ( $job['source'] ?? '' ) ) {
            $cuts     = [];
            $memories = self::clean_research_memories( (array) ( $result['memories'] ?? [] ), (string) $job['date'], (string) $job['key'], $cuts );
            $cache    = self::get_research_cache( (string) $job['date'] );
            $entry    = [ 'at' => self::now(), 'memories' => $memories ];
            if ( ! empty( $cuts ) ) {
                $entry['cuts'] = $cuts;
            }
            $cache[ (string) $job['key'] ] = $entry;
            update_option( self::RESEARCH_CACHE_PREFIX . $job['date'], $cache, false );
            $status['last_recall'] = self::now();
            $status['recalls']     = (int) ( $status['recalls'] ?? 0 ) + 1;
        } elseif ( 'recall' === $job['kind'] ) {
            $cuts     = [];
            $memories = self::clean_memories( (array) ( $result['memories'] ?? [] ), (string) $job['date'], (string) $job['key'], $cuts );
            $cache    = self::get_cache( (string) $job['date'] );
            $entry    = [ 'at' => self::now(), 'memories' => $memories ];
            if ( ! empty( $cuts ) ) {
                $entry['cuts'] = $cuts;
            }
            $cache[ (string) $job['key'] ] = $entry;
            update_option( self::CACHE_PREFIX . $job['date'], $cache, false );
            $status['last_recall'] = self::now();
            $status['recalls']     = (int) ( $status['recalls'] ?? 0 ) + 1;
        } elseif ( 'retain' === ( $job['kind'] ?? '' ) && 'research' === ( $job['source'] ?? '' ) ) {
            $post_id = (int) ( $job['post_id'] ?? 0 );
            $stored  = self::get_stored_research();
            $entry   = [
                'doc'         => 'research:' . (string) ( $job['date'] ?? '' ) . ':' . (string) ( $job['topic_key'] ?? '' ),
                'at'          => self::now(),
                'fingerprint' => (string) ( $job['fingerprint'] ?? '' ),
            ];
            $stored[ $post_id ] = $entry;
            update_option( self::RESEARCH_RETAINED_OPTION, $stored, false );
            if ( $post_id > 0 ) {
                update_post_meta( $post_id, '_presshub_research_article_memory_retained', [
                    'doc_id'      => $entry['doc'],
                    'retained_at' => self::now(),
                    'fingerprint' => $entry['fingerprint'],
                ] );
            }
            $status['last_retain']       = self::now();
            $status['retained']          = (int) ( $status['retained'] ?? 0 ) + 1;
            $status['research_retained'] = count( $stored );
        } elseif ( 'people' === ( $job['source'] ?? '' ) ) {
            $stored = self::get_stored_people();
            foreach ( (array) ( $job['sent'] ?? [] ) as $slug => $info ) {
                $stored[ (string) $slug ] = is_array( $info ) ? $info : [];
            }
            update_option( self::PEOPLE_OPTION, $stored, false );
            $status['last_retain'] = self::now();
            $status['retained']    = (int) ( $status['retained'] ?? 0 ) + count( (array) ( $job['sent'] ?? [] ) );
            $status['people']      = count( $stored );
            // More than one job's worth, or fiches changed while the job was out.
            if ( ! empty( self::pending_people()['documents'] ) ) {
                self::queue_people_retain();
            }
        } elseif ( 'digest' === ( $job['source'] ?? '' ) ) {
            if ( '' !== (string) ( $job['fingerprint'] ?? '' ) ) {
                $stored = self::get_stored_digests();
                $stored[ (int) ( $job['entry_id'] ?? 0 ) ] = (string) $job['fingerprint'];
                update_option( self::DIGESTS_OPTION, $stored, false );
            }
            $status['last_retain'] = self::now();
            $status['retained']    = (int) ( $status['retained'] ?? 0 ) + (int) ( $job['documents'] ?? 0 );
        } else {
            $retained = self::get_retained();
            $day      = (array) ( $retained[ $job['date'] ] ?? [] );
            foreach ( (array) ( $job['sent'] ?? [] ) as $key => $revision ) {
                $day[ (string) $key ] = max( (int) ( $day[ (string) $key ] ?? 0 ), (int) $revision );
            }
            $retained[ $job['date'] ] = $day;
            update_option( self::RETAINED_OPTION, $retained, false );
            $status['last_retain'] = self::now();
            $status['retained']    = (int) ( $status['retained'] ?? 0 ) + count( (array) ( $job['sent'] ?? [] ) );
            // Stories updated while the job was out go in the next one.
            $dossier = class_exists( 'PressHub_AI_Daily_Dossier' ) ? PressHub_AI_Daily_Dossier::load( (string) $job['date'] ) : null;
            if ( is_array( $dossier ) && ! empty( self::pending_stories( (string) $job['date'], $dossier ) ) ) {
                self::queue_retain( (string) $job['date'] );
            }
        }
        update_option( self::STATUS_OPTION, $status, false );
        if ( ! empty( $job['backfill'] ) ) {
            self::backfill_step_done( true );
        }
        return true;
    }

    /**
     * True when the job is out with the worker and, when the worker names its
     * attempt, that attempt is the current claim (a late answer from a claim that
     * timed out and was handed out again is refused).
     */
    private static function holds_claim( array $job, int $attempt ): bool {
        if ( empty( $job['claimed_at'] ) ) {
            return false;
        }
        return $attempt <= 0 || $attempt === (int) ( $job['attempts'] ?? 0 );
    }

    /** The worker could not run a job: hand it out again later (claim_next drops it after MAX_ATTEMPTS). */
    public static function fail( string $id, string $error, int $attempt = 0 ): bool {
        $queue = self::get_queue();
        if ( ! isset( $queue[ $id ] ) || ! is_array( $queue[ $id ] ) || ! self::holds_claim( $queue[ $id ], $attempt ) ) {
            return false;
        }
        $queue[ $id ]['claimed_at'] = 0;
        // Wait before the next try, so a short Hindsight outage does not use up every attempt.
        $queue[ $id ]['not_before'] = self::now() + self::RETRY_DELAY * max( 1, (int) ( $queue[ $id ]['attempts'] ?? 1 ) );
        $queue[ $id ]['last_error'] = mb_substr( $error, 0, 300 );
        self::save_queue( $queue );
        self::note_error( sprintf( 'Memory job %s failed (attempt %d of %d): %s', $id, (int) ( $queue[ $id ]['attempts'] ?? 0 ), self::MAX_ATTEMPTS, mb_substr( $error, 0, 300 ) ) );
        self::correction_failed( $queue[ $id ], $error, false );
        return true;
    }

    /** Tell the correction a job of it failed, so the Memory page shows why. */
    private static function correction_failed( array $job, string $error, bool $final ): void {
        $cid = (string) ( $job['correction'] ?? '' );
        if ( '' === $cid || ! class_exists( 'PressHub_AI_Corrections' ) ) {
            return;
        }
        $kind = 'retain' === ( $job['kind'] ?? '' ) ? 'retain' : (string) ( $job['kind'] ?? '' );
        PressHub_AI_Corrections::job_failed( $cid, $kind, $error, $final );
    }

    /**
     * Memories as the prompt uses them: text cut to MEMORY_CHARS, older than
     * SKIP_RECENT_DAYS before the day, not the story's own document of that day,
     * newest first, at most MAX_PER_STORY (MAX_PER_FICHE for a policy fiche).
     * $cuts receives the cuts made here (clipped text and the item cap) so the
     * prompt that uses the cache can record them in the generation record (#418).
     *
     * @param array|null $cuts Output: cuts made while cleaning this cache entry.
     * @return array<int, array{text: string, date: string}>
     */
    public static function clean_memories( array $raw, string $date, string $key, ?array &$cuts = null ): array {
        $cuts    = [];
        $person  = 0 === strpos( $key, self::PERSON_PREFIX );
        // A person's latest positions matter as much as old ones: only the day itself
        // (already in the material) is left out.
        $cutoff  = $person ? $date : gmdate( 'Y-m-d', (int) strtotime( $date . ' 00:00:00 UTC' ) - self::SKIP_RECENT_DAYS * DAY_IN_SECONDS );
        $own     = 'dossier:' . $date . ':' . $key;
        $out     = [];
        $seen    = [];
        $fixes   = [];
        $dropped = class_exists( 'PressHub_AI_Corrections' ) ? PressHub_AI_Corrections::invalidated_ids() : [];
        $seq     = 0;
        foreach ( $raw as $m ) {
            if ( ! is_array( $m ) ) {
                continue;
            }
            $text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) ( $m['text'] ?? '' ) ) ) );
            $doc  = (string) ( $m['document_id'] ?? '' );
            $mid  = is_scalar( $m['id'] ?? null ) ? (string) $m['id'] : '';
            if ( '' === $text || $doc === $own || ( '' !== $mid && isset( $dropped[ $mid ] ) ) ) {
                continue;
            }
            // An editor's correction: kept however recent, ahead of the rest.
            if ( class_exists( 'PressHub_AI_Corrections' ) && PressHub_AI_Corrections::is_correction_document( $doc ) ) {
                // Switched off or removed: Hindsight may still have it until the forget job runs.
                if ( ! PressHub_AI_Corrections::is_active( substr( $doc, strlen( PressHub_AI_Corrections::DOCUMENT_PREFIX ) ) ) ) {
                    continue;
                }
                $norm = mb_strtolower( $text );
                if ( ! isset( $seen[ $norm ] ) ) {
                    $seen[ $norm ] = true;
                    $when          = substr( (string) ( $m['metadata']['date'] ?? '' ), 0, 10 );
                    $when          = self::valid_date( $when ) ? $when : $date;
                    ++$seq;
                    $len = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
                    $fix = array_filter( [ 'text' => mb_substr( $text, 0, self::MEMORY_CHARS ), 'date' => $when, 'correction' => true, 'id' => $mid ] );
                    if ( $len > self::MEMORY_CHARS ) {
                        $fix['_clip_needed'] = $len;
                        $fix['_clip_when']   = $when;
                        $fix['_clip_n']      = $seq;
                    }
                    $fixes[] = $fix;
                }
                continue;
            }
            $when = substr( (string) ( $m['date'] ?? ( $m['metadata']['date'] ?? '' ) ), 0, 10 );
            if ( ! self::valid_date( $when ) && preg_match( '/^dossier:(\d{4}-\d{2}-\d{2}):/', (string) ( $m['document_id'] ?? '' ), $mm ) ) {
                $when = $mm[1];
            }
            // This person's own profile (not another's) is kept whatever its date: it is the profile as it stands.
            $profile = $person && (string) ( $m['document_id'] ?? '' ) === $key;
            if ( $profile ) {
                $when = self::valid_date( $when ) ? min( $when, $date ) : $date;
            } elseif ( ! self::valid_date( $when ) || $when >= $cutoff ) {
                continue;
            }
            $norm = mb_strtolower( $text );
            if ( isset( $seen[ $norm ] ) ) {
                continue;
            }
            $seen[ $norm ] = true;
            ++$seq;
            $len  = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
            $item = [ 'text' => mb_substr( $text, 0, self::MEMORY_CHARS ), 'date' => $when ];
            if ( '' !== $mid ) {
                $item['id'] = $mid; // So an editor's invalidation can drop it from the cache.
            }
            if ( $len > self::MEMORY_CHARS ) {
                $item['_clip_needed'] = $len;
                $item['_clip_when']   = $when;
                $item['_clip_n']      = $seq;
            }
            $out[] = $item;
        }
        usort( $out, static function ( $a, $b ) {
            return strcmp( $b['date'], $a['date'] );
        } );
        $max  = $person ? self::MAX_PER_PERSON : ( 0 === strpos( $key, self::FICHE_PREFIX ) ? self::MAX_PER_FICHE : self::MAX_PER_STORY );
        $all  = array_merge( $fixes, $out );
        $kept = array_slice( $all, 0, $max );
        $clipped = 0;
        foreach ( $kept as $k => $it ) {
            if ( ! isset( $it['_clip_needed'] ) ) {
                continue;
            }
            $cuts[] = [
                'reason' => 'clipped',
                'limit'  => self::MEMORY_CHARS,
                'needed' => (int) $it['_clip_needed'],
                'kept'   => self::MEMORY_CHARS,
                'when'   => (string) ( $it['_clip_when'] ?? $it['date'] ?? '' ),
                'n'      => (int) ( $it['_clip_n'] ?? ( $k + 1 ) ),
            ];
            unset( $kept[ $k ]['_clip_needed'], $kept[ $k ]['_clip_when'], $kept[ $k ]['_clip_n'] );
            ++$clipped;
        }
        $over = max( 0, count( $all ) - $max );
        if ( $over > 0 ) {
            $cuts[] = [ 'reason' => 'max_items', 'limit' => $max, 'needed' => count( $all ) ];
        }
        if ( $cuts ) {
            self::log( 'info', sprintf( 'Memory recall cache for %s cut memories by its limits: %d clipped to %d characters, %d over the %d-item cap.', $key, $clipped, self::MEMORY_CHARS, $over, $max ), [
                'key'         => $key,
                'date'        => $date,
                'clipped'     => $clipped,
                'limit_chars' => self::MEMORY_CHARS,
                'left_out'    => $over,
                'items_cap'   => $max,
                'items_found' => count( $all ),
            ] );
        }
        return $kept;
    }

    /**
     * Memories for a research topic from the research recall cache entry:
     * keeps recent developments (no SKIP_RECENT_DAYS), drops memories dated
     * after the target day, its own retained article document, invalidated
     * memories, inactive corrections and duplicates; clips each memory to
     * MEMORY_CHARS and caps at RESEARCH_MAX_MEMORIES. $cuts receives the cuts
     * made here (clipped text and the item cap), recorded by the caller.
     *
     * @param array|null $cuts Output: cuts made while cleaning this answer.
     * @return array<int, array{text: string, date: string}>
     */
    public static function clean_research_memories( array $raw, string $date, string $key, ?array &$cuts = null ): array {
        $cuts    = [];
        $own     = $key;
        $out     = [];
        $seen    = [];
        $fixes   = [];
        $dropped = class_exists( 'PressHub_AI_Corrections' ) ? PressHub_AI_Corrections::invalidated_ids() : [];
        $seq     = 0;
        foreach ( $raw as $m ) {
            if ( ! is_array( $m ) ) {
                continue;
            }
            $text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) ( $m['text'] ?? '' ) ) ) );
            $doc  = (string) ( $m['document_id'] ?? '' );
            $mid  = is_scalar( $m['id'] ?? null ) ? (string) $m['id'] : '';
            if ( '' === $text || $doc === $own || ( '' !== $mid && isset( $dropped[ $mid ] ) ) ) {
                continue;
            }
            if ( class_exists( 'PressHub_AI_Corrections' ) && PressHub_AI_Corrections::is_correction_document( $doc ) ) {
                if ( ! PressHub_AI_Corrections::is_active( substr( $doc, strlen( PressHub_AI_Corrections::DOCUMENT_PREFIX ) ) ) ) {
                    continue;
                }
                $norm = mb_strtolower( $text );
                if ( ! isset( $seen[ $norm ] ) ) {
                    $seen[ $norm ] = true;
                    $when          = substr( (string) ( $m['metadata']['date'] ?? '' ), 0, 10 );
                    $when          = self::valid_date( $when ) ? $when : $date;
                    ++$seq;
                    $len = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
                    $fix = array_filter( [ 'text' => mb_substr( $text, 0, self::MEMORY_CHARS ), 'date' => $when, 'correction' => true, 'id' => $mid ] );
                    if ( $len > self::MEMORY_CHARS ) {
                        $fix['_clip_needed'] = $len;
                        $fix['_clip_when']   = $when;
                        $fix['_clip_n']      = $seq;
                    }
                    $fixes[] = $fix;
                }
                continue;
            }
            $when = substr( (string) ( $m['date'] ?? ( $m['metadata']['date'] ?? '' ) ), 0, 10 );
            if ( ! self::valid_date( $when ) && preg_match( '/^research:(\d{4}-\d{2}-\d{2}):/', (string) ( $m['document_id'] ?? '' ), $mm ) ) {
                $when = $mm[1];
            }
            // Research recall keeps recent coverage too, but never material dated after the target day.
            if ( ! self::valid_date( $when ) || $when > $date ) {
                continue;
            }
            $norm = mb_strtolower( $text );
            if ( isset( $seen[ $norm ] ) ) {
                continue;
            }
            $seen[ $norm ] = true;
            ++$seq;
            $len  = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
            $item = [ 'text' => mb_substr( $text, 0, self::MEMORY_CHARS ), 'date' => $when ];
            if ( '' !== $mid ) {
                $item['id'] = $mid;
            }
            // Keep the document tie so evidence can check whether it still
            // points to a published PressHub article in our own database.
            if ( '' !== $doc ) {
                $item['document_id'] = $doc;
            }
            if ( isset( $m['metadata'] ) && is_array( $m['metadata'] ) && isset( $m['metadata']['post_id'] ) && is_numeric( $m['metadata']['post_id'] ) && (int) $m['metadata']['post_id'] > 0 ) {
                $item['post_id'] = (int) $m['metadata']['post_id'];
            }
            if ( $len > self::MEMORY_CHARS ) {
                $item['_clip_needed'] = $len;
                $item['_clip_when']   = $when;
                $item['_clip_n']      = $seq;
            }
            $out[] = $item;
        }
        usort( $out, static function ( $a, $b ) {
            return strcmp( $b['date'], $a['date'] );
        } );
        $max  = self::RESEARCH_MAX_MEMORIES;
        $all  = array_merge( $fixes, $out );
        $kept = array_slice( $all, 0, $max );
        $clipped = 0;
        foreach ( $kept as $k => $it ) {
            if ( ! isset( $it['_clip_needed'] ) ) {
                continue;
            }
            $cuts[] = [
                'reason' => 'clipped',
                'limit'  => self::MEMORY_CHARS,
                'needed' => (int) $it['_clip_needed'],
                'kept'   => self::MEMORY_CHARS,
                'when'   => (string) ( $it['_clip_when'] ?? $it['date'] ?? '' ),
                'n'      => (int) ( $it['_clip_n'] ?? ( $k + 1 ) ),
            ];
            unset( $kept[ $k ]['_clip_needed'], $kept[ $k ]['_clip_when'], $kept[ $k ]['_clip_n'] );
            ++$clipped;
        }
        $over = max( 0, count( $all ) - $max );
        if ( $over > 0 ) {
            $cuts[] = [ 'reason' => 'max_items', 'limit' => $max, 'needed' => count( $all ) ];
        }
        if ( $cuts ) {
            self::log( 'info', sprintf( 'Research memory recall cache for %s cut memories by its limits: %d clipped to %d characters, %d over the %d-item cap.', $key, $clipped, self::MEMORY_CHARS, $over, $max ), [
                'key'         => $key,
                'date'        => $date,
                'clipped'     => $clipped,
                'limit_chars' => self::MEMORY_CHARS,
                'left_out'    => $over,
                'items_cap'   => $max,
                'items_found' => count( $all ),
            ] );
        }
        return array_values( $kept );
    }

    /** Recall keys that span weeks of coverage (a policy fiche, a person). */
    private static function is_wide_key( string $key ): bool {
        return 0 === strpos( $key, self::FICHE_PREFIX ) || 0 === strpos( $key, self::PERSON_PREFIX );
    }

    /* ------------------------------------------------------------------
     * Reading the cache
     * ---------------------------------------------------------------- */

    /** @return array<string, array{at: int, memories: array}> */
    public static function get_cache( string $date ): array {
        if ( ! self::valid_date( $date ) ) {
            return [];
        }
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( self::CACHE_PREFIX . $date, 'options' );
        }
        $cache = get_option( self::CACHE_PREFIX . $date, [] );
        return is_array( $cache ) ? $cache : [];
    }

    /** @return array<string, array{at: int, memories: array}> Research recall cache for a day. */
    public static function get_research_cache( string $date ): array {
        if ( ! self::valid_date( $date ) ) {
            return [];
        }
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( self::RESEARCH_CACHE_PREFIX . $date, 'options' );
        }
        $cache = get_option( self::RESEARCH_CACHE_PREFIX . $date, [] );
        return is_array( $cache ) ? $cache : [];
    }

    /** Namespace key of a research recall: research:<date>:<slug> (idempotent). */
    public static function research_namespace( string $date, string $key ): string {
        $key = trim( $key );
        if ( 0 === strpos( $key, self::RESEARCH_NAMESPACE ) ) {
            return $key;
        }
        return self::RESEARCH_NAMESPACE . $date . ':' . $key;
    }

    /**
     * Cached research memories for one topic (read-only: never calls Hindsight
     * or the worker). When $for names an AI action, the cache entry's cuts are
     * noted for that call through PressHub_AI_Knowledge_Cuts.
     *
     * @param string[]   $keys Cache keys (slugs or namespaces).
     * @param array|null $cuts Output: cuts noted for the caller (same shape as Knowledge_Cuts rows).
     * @return array<int, array{text: string, date: string, key: string}>
     */
    public static function research_memories( string $date, array $keys, string $for = '', ?array &$cuts = null ): array {
        $cuts  = [];
        $cache = self::get_research_cache( $date );
        $out   = [];
        $seen  = [];
        foreach ( $keys as $key ) {
            $ns    = self::research_namespace( $date, (string) $key );
            $entry = $cache[ $ns ] ?? null;
            if ( ! is_array( $entry ) ) {
                continue;
            }
            if ( '' !== $for && class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                foreach ( (array) ( $entry['cuts'] ?? [] ) as $cut ) {
                    if ( ! is_array( $cut ) ) {
                        continue;
                    }
                    $reason = (string) ( $cut['reason'] ?? '' );
                    if ( 'clipped' === $reason ) {
                        $item = sprintf( /* translators: 1: memory date, 2: namespace, 3: memory number. */ __( 'Memory from %1$s in %2$s (#%3$d)', 'presshub-ai-editor' ), (string) ( $cut['when'] ?? '' ), $ns, (int) ( $cut['n'] ?? 0 ) );
                        PressHub_AI_Knowledge_Cuts::note_material( $for, $item, 'clipped', (int) ( $cut['limit'] ?? self::MEMORY_CHARS ), (int) ( $cut['needed'] ?? 0 ), (int) ( $cut['kept'] ?? self::MEMORY_CHARS ) );
                        $cuts[] = [ 'item' => $item, 'reason' => 'clipped', 'limit' => (int) ( $cut['limit'] ?? self::MEMORY_CHARS ), 'needed' => (int) ( $cut['needed'] ?? 0 ), 'kept' => (int) ( $cut['kept'] ?? self::MEMORY_CHARS ) ];
                    } elseif ( 'max_items' === $reason ) {
                        $item = sprintf( /* translators: %s: namespace. */ __( 'Memories in %s', 'presshub-ai-editor' ), $ns );
                        PressHub_AI_Knowledge_Cuts::note_material( $for, $item, 'max_items', (int) ( $cut['limit'] ?? 0 ), (int) ( $cut['needed'] ?? 0 ) );
                        $cuts[] = [ 'item' => $item, 'reason' => 'max_items', 'limit' => (int) ( $cut['limit'] ?? 0 ), 'needed' => (int) ( $cut['needed'] ?? 0 ) ];
                    }
                }
            }
            foreach ( (array) ( $entry['memories'] ?? [] ) as $m ) {
                if ( ! is_array( $m ) ) {
                    continue;
                }
                $text = (string) ( $m['text'] ?? '' );
                if ( '' === $text ) {
                    continue;
                }
                $norm = mb_strtolower( trim( preg_replace( '/\s+/u', ' ', $text ) ) );
                if ( isset( $seen[ $norm ] ) ) {
                    continue;
                }
                $seen[ $norm ] = true;
                $row = [ 'text' => $text, 'date' => (string) ( $m['date'] ?? '' ), 'key' => $ns ];
                if ( ! empty( $m['correction'] ) ) {
                    $row['correction'] = true;
                }
                if ( ! empty( $m['id'] ) ) {
                    $row['id'] = (string) $m['id'];
                }
                if ( ! empty( $m['document_id'] ) ) {
                    $row['document_id'] = (string) $m['document_id'];
                }
                if ( ! empty( $m['post_id'] ) ) {
                    $row['post_id'] = (int) $m['post_id'];
                }
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * Wait for the worker to fill the cached research recalls: only reads the
     * cache and the local job queue (never calls Hindsight). Returns true when
     * every key has a cache entry; on timeout/offline it logs a WARNING and
     * reports the missing keys so the caller uses cached and local evidence.
     *
     * @param string[]   $keys Cache keys (slugs or namespaces).
     * @param array|null $missing Output: keys still missing after the wait.
     */
    public static function wait_for_research_recall( string $date, array $keys, int $wait_seconds, ?array &$missing = null ): bool {
        $social_missing = [];
        return self::wait_for_research_background( $date, $keys, [], $wait_seconds, $missing, $social_missing );
    }

    /**
     * Shared wait for the background research lookups (#565): long-term memory
     * recall and the topic social search run inside the same bound, never as
     * two waits added together. Only reads the local caches and job queues
     * (never calls Hindsight or the worker). Missing keys are reported and a
     * WARNING is logged per kind so the run continues with cached/local evidence.
     *
     * @param string[]   $memory_keys  Memory recall cache keys.
     * @param string[]   $social_keys  Topic slugs for the social search.
     * @param array|null $memory_missing Output: memory keys still missing.
     * @param array|null $social_missing Output: social slugs still missing.
     */
    public static function wait_for_research_background( string $date, array $memory_keys, array $social_keys, int $wait_seconds, ?array &$memory_missing = null, ?array &$social_missing = null ): bool {
        $memory_keys = array_values( array_unique( array_map( 'strval', $memory_keys ) ) );
        $social_keys = array_values( array_unique( array_map( 'strval', $social_keys ) ) );
        $memory_missing = $memory_keys;
        $social_missing = $social_keys;
        if ( empty( $memory_keys ) && empty( $social_keys ) ) {
            return true;
        }
        $wait_memory = ! empty( $memory_keys ) && self::enabled();
        $wait_social = ! empty( $social_keys ) && class_exists( 'PressHub_AI_Social_Monitor' )
            && method_exists( 'PressHub_AI_Social_Monitor', 'research_search_missing' )
            && method_exists( 'PressHub_AI_Social_Monitor', 'research_search_pending' );
        $deadline = self::now() + max( 0, $wait_seconds );
        while ( true ) {
            if ( $wait_memory ) {
                $cache = self::get_research_cache( $date );
                $still = [];
                foreach ( $memory_keys as $key ) {
                    if ( ! array_key_exists( self::research_namespace( $date, $key ), $cache ) ) {
                        $still[] = $key;
                    }
                }
                $memory_missing = $still;
            } else {
                $memory_missing = $memory_keys;
            }
            if ( $wait_social ) {
                $social_missing = PressHub_AI_Social_Monitor::research_search_missing( $date, $social_keys );
            } else {
                $social_missing = $social_keys;
            }
            $mem_done = empty( $memory_keys ) || ( $wait_memory && empty( $memory_missing ) );
            $soc_done = empty( $social_keys ) || ( $wait_social && empty( $social_missing ) );
            if ( $mem_done && $soc_done ) {
                return true;
            }
            $mem_pending = $wait_memory && ! empty( $memory_missing ) && self::research_jobs_pending( $date, $memory_missing );
            $soc_pending = $wait_social && ! empty( $social_missing ) && PressHub_AI_Social_Monitor::research_search_pending( $date, $social_missing, self::now() );
            if ( self::now() >= $deadline || ( ! $mem_pending && ! $soc_pending ) ) {
                break;
            }
            if ( null !== self::$sleeper ) {
                call_user_func( self::$sleeper, 1 );
            } else {
                sleep( 1 );
            }
        }
        if ( $wait_memory && ! empty( $memory_missing ) ) {
            self::log( 'warning', sprintf( 'Research memory recall was not ready after %d second(s); using cached and local evidence.', max( 0, $wait_seconds ) ), [
                'date'         => $date,
                'missing'      => $memory_missing,
                'wait_seconds' => max( 0, $wait_seconds ),
            ] );
        }
        if ( $wait_social && ! empty( $social_missing ) ) {
            self::log( 'warning', sprintf( 'Research topic social search was not ready after %d second(s); using cached and local evidence.', max( 0, $wait_seconds ) ), [
                'date'         => $date,
                'missing'      => $social_missing,
                'wait_seconds' => max( 0, $wait_seconds ),
            ] );
        }
        return ( empty( $memory_keys ) || ( $wait_memory && empty( $memory_missing ) ) )
            && ( empty( $social_keys ) || ( $wait_social && empty( $social_missing ) ) );
    }

    /** Whether any research recall job for these keys is still waiting or out with the worker. */
    private static function research_jobs_pending( string $date, array $keys ): bool {
        $wanted = [];
        foreach ( $keys as $key ) {
            $wanted[ self::research_namespace( $date, (string) $key ) ] = true;
        }
        $now = self::now();
        foreach ( self::get_queue() as $job ) {
            if ( 'recall' !== ( $job['kind'] ?? '' ) || 'research' !== ( $job['source'] ?? '' ) || (string) ( $job['date'] ?? '' ) !== $date ) {
                continue;
            }
            if ( ! isset( $wanted[ (string) ( $job['key'] ?? '' ) ] ) ) {
                continue;
            }
            if ( (int) ( $job['queued_at'] ?? 0 ) + self::RECALL_TTL >= $now ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The "what we wrote before" block for a day's stories, '' when the switch is
     * off or nothing older was found. $for is the action of the AI call the
     * block goes into ('daily_dossier', 'briefing_curation', 'podcast_script',
     * 'social_tiktok_shorts'); the cuts made by the memory limits and the block
     * limit are recorded for that call (#418).
     *
     * @param array  $stories key => story (title used as the heading).
     * @param string $for     Action of the sending call.
     */
    public static function recall_block( string $date, array $stories, string $for = '' ): string {
        if ( ! self::enabled() ) {
            return '';
        }
        $cache   = self::get_cache( $date );
        $entries = [];
        foreach ( $stories as $key => $story ) {
            $key      = (string) $key;
            $entry    = $cache[ $key ] ?? null;
            $memories = is_array( $entry ) ? (array) ( $entry['memories'] ?? [] ) : [];
            if ( empty( $memories ) || ! is_array( $story ) ) {
                continue;
            }
            $title = (string) ( $story['title'] ?? $key );
            $lines = [ '### ' . $title ];
            foreach ( $memories as $m ) {
                $lines[] = ! empty( $m['correction'] )
                    ? sprintf( '- ΔΙΟΡΘΩΣΗ ΤΗΣ ΣΥΝΤΑΞΗΣ (%s, υπερισχύει): %s', (string) ( $m['date'] ?? '' ), (string) ( $m['text'] ?? '' ) )
                    : sprintf( '- %s: %s', (string) ( $m['date'] ?? '' ), (string) ( $m['text'] ?? '' ) );
            }
            $entries[] = [
                'title' => $title,
                'part'  => implode( "\n", $lines ),
                'cuts'  => is_array( $entry['cuts'] ?? null ) ? $entry['cuts'] : [],
            ];
        }
        $parts = [];
        $used  = 0;
        $count = count( $entries );
        for ( $i = 0; $i < $count; $i++ ) {
            $entry = $entries[ $i ];
            $len   = function_exists( 'mb_strlen' ) ? mb_strlen( $entry['part'] ) : strlen( $entry['part'] );
            if ( ! empty( $parts ) && $used + $len > self::BLOCK_CHARS ) {
                if ( '' !== $for && class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                    $room = max( 0, self::BLOCK_CHARS - $used );
                    for ( $j = $i; $j < $count; $j++ ) {
                        $left = function_exists( 'mb_strlen' ) ? mb_strlen( $entries[ $j ]['part'] ) : strlen( $entries[ $j ]['part'] );
                        PressHub_AI_Knowledge_Cuts::note_material(
                            $for,
                            sprintf( /* translators: %s: story title. */ __( 'Recall story %s', 'presshub-ai-editor' ), $entries[ $j ]['title'] ),
                            'no_room',
                            self::BLOCK_CHARS,
                            $left,
                            -1,
                            '',
                            $room
                        );
                    }
                }
                break;
            }
            if ( '' !== $for && class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                foreach ( $entry['cuts'] as $cut ) {
                    if ( ! is_array( $cut ) ) {
                        continue;
                    }
                    $reason = (string) ( $cut['reason'] ?? '' );
                    if ( 'clipped' === $reason ) {
                        PressHub_AI_Knowledge_Cuts::note_material(
                            $for,
                            sprintf( /* translators: 1: memory date, 2: story title, 3: memory number. */ __( 'Memory from %1$s in %2$s (#%3$d)', 'presshub-ai-editor' ), (string) ( $cut['when'] ?? '' ), $entry['title'], (int) ( $cut['n'] ?? 0 ) ),
                            'clipped',
                            (int) ( $cut['limit'] ?? self::MEMORY_CHARS ),
                            (int) ( $cut['needed'] ?? 0 ),
                            (int) ( $cut['kept'] ?? self::MEMORY_CHARS )
                        );
                    } elseif ( 'max_items' === $reason ) {
                        PressHub_AI_Knowledge_Cuts::note_material(
                            $for,
                            sprintf( /* translators: %s: story title. */ __( 'Memories in %s', 'presshub-ai-editor' ), $entry['title'] ),
                            'max_items',
                            (int) ( $cut['limit'] ?? 0 ),
                            (int) ( $cut['needed'] ?? 0 )
                        );
                    }
                }
            }
            $used  += $len + 2;
            $parts[] = $entry['part'];
        }
        if ( empty( $parts ) ) {
            return '';
        }
        return strtr( PressHub_AI_Prompt_Loader::load( 'memory/recall_block.txt' ), [
            '{date}'    => $date,
            '{stories}' => implode( "\n\n", $parts ),
        ] );
    }

    /* ------------------------------------------------------------------
     * Backfill: older dossiers first, then the daily memory digests
     * ---------------------------------------------------------------- */

    public static function get_backfill(): array {
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( self::BACKFILL_OPTION, 'options' );
        }
        $b = get_option( self::BACKFILL_OPTION, [] );
        return is_array( $b ) ? $b : [];
    }

    /**
     * Start (or restart) storing older coverage in Hindsight: every stored
     * dossier before today, newest first, then every active daily digest
     * before today, newest first. The worker takes one day at a time, only
     * when no live job is waiting. Re-sending a day replaces its documents.
     *
     * @return int Days to store.
     */
    public static function start_backfill(): int {
        $today = self::today();
        $items = [];
        global $wpdb;
        if ( class_exists( 'PressHub_AI_Daily_Dossier' ) && isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'get_col' ) ) {
            $prefix = PressHub_AI_Daily_Dossier::OPTION_PREFIX;
            $dates  = [];
            foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ) as $name ) {
                $date = substr( (string) $name, strlen( $prefix ) );
                if ( self::valid_date( $date ) && $date < $today ) {
                    $dates[] = $date;
                }
            }
            rsort( $dates );
            $retained = self::get_retained(); // read once, not per day
            foreach ( $dates as $date ) {
                $dossier = PressHub_AI_Daily_Dossier::load( $date );
                // Only days with stories Hindsight does not have yet (all of them before 2.104.0 kept a record).
                if ( is_array( $dossier ) && ! empty( self::pending_stories( $date, $dossier, $retained ) ) ) {
                    $items[] = [ 'source' => 'dossier', 'date' => $date ];
                }
            }
        }
        if ( class_exists( 'PressHub_AI_Memory_Store' ) ) {
            $yesterday = gmdate( 'Y-m-d', (int) strtotime( $today . ' 00:00:00 UTC' ) - DAY_IN_SECONDS );
            $entries   = PressHub_AI_Memory_Store::get_entries_for_range( '2000-01-01', $yesterday, 'daily', 'active' );
            $stored    = self::get_stored_digests();
            foreach ( array_reverse( (array) $entries ) as $e ) {
                if ( ! empty( $e['id'] ) && isset( $stored[ (int) $e['id'] ] ) ) {
                    $docs = self::digest_documents( (int) $e['id'] );
                    if ( empty( $docs ) || self::fingerprint( $docs ) === $stored[ (int) $e['id'] ] ) {
                        continue; // Hindsight has it as it stands.
                    }
                }
                if ( ! empty( $e['id'] ) && self::valid_date( (string) ( $e['period_start'] ?? '' ) ) ) {
                    $items[] = [ 'source' => 'digest', 'date' => (string) $e['period_start'], 'edition' => (string) ( $e['edition'] ?? '' ), 'entry_id' => (int) $e['id'] ];
                }
            }
        }
        // Jobs of an earlier run still in the queue finish as ordinary jobs and are not counted.
        $queue = self::get_queue();
        foreach ( $queue as $qid => $job ) {
            unset( $queue[ $qid ]['backfill'] );
        }
        self::save_queue( $queue );
        update_option( self::BACKFILL_OPTION, [
            'started_at'  => self::now(),
            'total'       => count( $items ),
            'done'        => 0,
            'failed'      => 0,
            'items'       => $items,
            'finished_at' => empty( $items ) ? self::now() : 0,
        ], false );
        self::log( 'info', sprintf( 'Long-term memory backfill started: %d days to store.', count( $items ) ) );
        return count( $items );
    }

    /**
     * Put the next backfill day in the queue when no live job is waiting.
     *
     * @param array $queue The queue, changed in place.
     * @return bool True when a job was added.
     */
    private static function feed_backfill( array &$queue ): bool {
        foreach ( $queue as $job ) {
            $free = empty( $job['claimed_at'] ) || (int) $job['claimed_at'] + self::CLAIM_TIMEOUT <= self::now();
            if ( $free && (int) ( $job['not_before'] ?? 0 ) <= self::now() ) {
                return false; // Something can be handed out already.
            }
        }
        $b = self::get_backfill();
        if ( empty( $b['items'] ) || ! empty( $b['finished_at'] ) ) {
            return false;
        }
        $item = array_shift( $b['items'] );
        update_option( self::BACKFILL_OPTION, $b, false );
        $id  = 'digest' === ( $item['source'] ?? '' )
            ? 'retain:digest:' . (int) ( $item['entry_id'] ?? 0 )
            : 'retain:dossier:' . (string) ( $item['date'] ?? '' );
        if ( isset( $queue[ $id ] ) ) {
            // The day is already queued as a live job, which stores it: count it.
            self::backfill_step_done( true );
            return false;
        }
        $queue[ $id ] = [
            'id'        => $id,
            'kind'      => 'retain',
            'source'    => (string) ( $item['source'] ?? 'dossier' ),
            'date'      => (string) ( $item['date'] ?? '' ),
            'entry_id'  => (int) ( $item['entry_id'] ?? 0 ),
            'queued_at' => self::now(),
            'attempts'  => 0,
            'backfill'  => true,
            'requeued'  => ! empty( $item['requeued'] ),
        ];
        return true;
    }

    /**
     * A backfill day dropped after MAX_ATTEMPTS goes back to the end of the list
     * once, so a bad hour does not lose it.
     *
     * @return bool True when it was put back.
     */
    private static function backfill_requeue( array $job ): bool {
        if ( ! empty( $job['requeued'] ) ) {
            return false;
        }
        $b = self::get_backfill();
        if ( empty( $b['total'] ) || ! empty( $b['finished_at'] ) ) {
            return false;
        }
        $b['items'][] = [
            'source'   => (string) ( $job['source'] ?? 'dossier' ),
            'date'     => (string) ( $job['date'] ?? '' ),
            'entry_id' => (int) ( $job['entry_id'] ?? 0 ),
            'requeued' => true,
        ];
        update_option( self::BACKFILL_OPTION, $b, false );
        return true;
    }

    /** One backfill day stored (or given up): count it, and finish when none are left. */
    private static function backfill_step_done( bool $ok ): void {
        $b = self::get_backfill();
        if ( empty( $b['total'] ) ) {
            return;
        }
        $b[ $ok ? 'done' : 'failed' ] = (int) ( $b[ $ok ? 'done' : 'failed' ] ?? 0 ) + 1;
        $out = false; // Another day of this run still with the worker or waiting to retry.
        foreach ( self::get_queue() as $job ) {
            if ( ! empty( $job['backfill'] ) ) {
                $out = true;
                break;
            }
        }
        if ( empty( $b['items'] ) && ! $out && empty( $b['finished_at'] ) ) {
            $b['finished_at'] = self::now();
            // Today's stories were recalled against an empty bank: recall them again at the next refresh.
            delete_option( self::CACHE_PREFIX . self::today() );
            self::log( 'info', sprintf( 'Long-term memory backfill finished: %d stored, %d failed.', (int) $b['done'], (int) $b['failed'] ) );
        }
        update_option( self::BACKFILL_OPTION, $b, false );
    }

    /**
     * A daily memory digest's stories as Hindsight documents.
     *
     * @return array<int, array>
     */
    public static function digest_documents( int $entry_id ): array {
        if ( $entry_id <= 0 || ! class_exists( 'PressHub_AI_Memory_Store' ) ) {
            return [];
        }
        $entry = PressHub_AI_Memory_Store::get_entry( $entry_id );
        if ( ! is_array( $entry ) || 'active' !== ( $entry['status'] ?? '' ) ) {
            return [];
        }
        $date    = (string) ( $entry['period_start'] ?? '' );
        $edition = (string) ( $entry['edition'] ?? '' );
        if ( ! self::valid_date( $date ) ) {
            return [];
        }
        $content = PressHub_AI_Memory_Store::decode_content( (string) ( $entry['content_json'] ?? '' ) );
        $hour    = 'morning' === $edition ? '07' : '12';
        $label   = 'morning' === $edition ? 'πρωινό' : ( 'noon' === $edition ? 'μεσημεριανό' : '' );
        $docs    = [];
        foreach ( (array) ( $content['stories'] ?? [] ) as $story ) {
            $key = is_array( $story ) ? (string) ( $story['key'] ?? '' ) : '';
            if ( '' === $key || '' === trim( (string) ( $story['title'] ?? '' ) ) ) {
                continue;
            }
            $lines = [
                sprintf( 'Ημερομηνία: %s%s', $date, '' !== $label ? ' (' . $label . ' δελτίο PressHub)' : '' ),
                'Θέμα: ' . trim( (string) $story['title'] ),
                'Τι γράψαμε: ' . trim( (string) ( $story['development'] ?? '' ) ),
                'Κατάσταση: ' . (string) ( $story['status'] ?? '' ),
            ];
            $entities = array_filter( array_map( 'strval', (array) ( $story['entities'] ?? [] ) ) );
            if ( ! empty( $entities ) ) {
                $lines[] = 'Πρόσωπα και φορείς: ' . implode( ', ', $entities );
            }
            $urls = array_filter( array_map( 'strval', (array) ( $story['source_urls'] ?? [] ) ) );
            if ( ! empty( $urls ) ) {
                $lines[] = 'Πηγές: ' . implode( ' ', array_slice( $urls, 0, 5 ) );
            }
            $text = implode( "\n", $lines );
            if ( mb_strlen( $text ) > self::DOCUMENT_CHARS ) {
                $text = mb_substr( $text, 0, self::DOCUMENT_CHARS ) . '…';
            }
            $docs[] = [
                'document_id' => 'digest:' . $date . ':' . ( '' !== $edition ? $edition : 'day' ) . ':' . $key,
                'content'     => $text,
                'timestamp'   => $date . 'T' . $hour . ':00:00Z',
                'context'     => 'PressHub daily memory digest',
                'metadata'    => [
                    'source'    => 'digest',
                    'date'      => $date,
                    'edition'   => $edition,
                    'story_key' => $key,
                    'status'    => (string) ( $story['status'] ?? '' ),
                ],
            ];
        }
        return $docs;
    }

    /** The Hub's "Store older coverage" button. */
    public static function handle_admin_backfill(): void {
        if ( ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            wp_die( esc_html__( 'Permission denied.', 'presshub-ai-editor' ) );
        }
        check_admin_referer( self::POST_BACKFILL );
        $days = self::enabled() ? self::start_backfill() : -1;
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'memory_backfill_started', 'memory', 0, [ 'days' => $days ] );
        }
        $url = add_query_arg( [ 'page' => 'presshub-ai-briefing-hub', 'memory_backfill' => $days ], admin_url( 'admin.php' ) );
        if ( function_exists( 'wp_safe_redirect' ) ) {
            wp_safe_redirect( $url . '#presshub-dossier-section' );
            exit;
        }
    }

    /** The day in the site's time zone, as the dossier counts it. */
    public static function today(): string {
        if ( null !== self::$now ) {
            // Clock override (tests): the day of the overridden time, in the site's time zone when known.
            return function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', self::$now ) : gmdate( 'Y-m-d', self::$now );
        }
        if ( class_exists( 'PressHub_AI_Daily_Dossier' ) && method_exists( 'PressHub_AI_Daily_Dossier', 'today' ) ) {
            return (string) PressHub_AI_Daily_Dossier::today();
        }
        return gmdate( 'Y-m-d', self::now() );
    }

    /* ------------------------------------------------------------------
     * Status and housekeeping
     * ---------------------------------------------------------------- */

    /** @return array<string, array<string, int>> */
    public static function get_retained(): array {
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( self::RETAINED_OPTION, 'options' );
        }
        $r = get_option( self::RETAINED_OPTION, [] );
        return is_array( $r ) ? $r : [];
    }

    public static function get_status(): array {
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( self::STATUS_OPTION, 'options' );
        }
        $s = get_option( self::STATUS_OPTION, [] );
        return is_array( $s ) ? $s : [];
    }

    /** One line for the Briefing Hub. */
    public static function status_line(): string {
        if ( ! self::enabled() ) {
            return '';
        }
        $s      = self::get_status();
        $queue  = self::get_queue();
        $fmt    = static function ( int $t ): string {
            if ( $t <= 0 ) {
                return 'never';
            }
            return function_exists( 'wp_date' ) ? (string) wp_date( 'd/m H:i', $t ) : gmdate( 'd/m H:i', $t );
        };
        $line = sprintf(
            'Long-term memory: last stored %s, last recall %s, %d job(s) waiting.',
            $fmt( (int) ( $s['last_retain'] ?? 0 ) ),
            $fmt( (int) ( $s['last_recall'] ?? 0 ) ),
            count( $queue )
        );
        if ( ! empty( $s['people'] ) ) {
            $line .= sprintf( ' %d person profile(s) stored.', (int) $s['people'] );
        }
        if ( ! empty( $s['research_retained'] ) ) {
            $line .= sprintf( ' %d research article(s) stored.', (int) $s['research_retained'] );
        }
        $b = self::get_backfill();
        if ( ! empty( $b['total'] ) ) {
            $line .= empty( $b['finished_at'] )
                ? sprintf( ' Storing older coverage: %d of %d days done.', (int) $b['done'] + (int) $b['failed'], (int) $b['total'] )
                : sprintf( ' Older coverage stored on %s (%d days, %d failed).', $fmt( (int) $b['finished_at'] ), (int) $b['total'], (int) $b['failed'] );
        }
        if ( '' !== (string) ( $s['last_error'] ?? '' ) && (int) ( $s['last_error_at'] ?? 0 ) > max( (int) ( $s['last_retain'] ?? 0 ), (int) ( $s['last_recall'] ?? 0 ) ) ) {
            $line .= ' Last error: ' . (string) $s['last_error'];
        }
        return $line;
    }

    /** @return array<int, string> digest entry id => fingerprint Hindsight has. */
    public static function get_stored_digests(): array {
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( self::DIGESTS_OPTION, 'options' );
        }
        $d = get_option( self::DIGESTS_OPTION, [] );
        return is_array( $d ) ? $d : [];
    }

    /** Short fingerprint of the documents a retain sends. */
    private static function fingerprint( array $documents ): string {
        return substr( md5( (string) wp_json_encode( array_map( static function ( $d ) {
            return [ $d['document_id'] ?? '', $d['content'] ?? '' ];
        }, $documents ) ) ), 0, 16 );
    }

    /** Drop recall caches older than KEEP_DAYS and retained revisions older than LEDGER_DAYS. */
    public static function prune(): int {
        $cutoff   = gmdate( 'Y-m-d', self::now() - self::KEEP_DAYS * DAY_IN_SECONDS );
        $ledger   = gmdate( 'Y-m-d', self::now() - self::LEDGER_DAYS * DAY_IN_SECONDS );
        $done     = 0;
        $retained = self::get_retained();
        foreach ( array_keys( $retained ) as $date ) {
            if ( (string) $date < $ledger ) {
                unset( $retained[ $date ] );
                $done++;
            }
        }
        update_option( self::RETAINED_OPTION, $retained, false );
        global $wpdb;
        if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'get_col' ) ) {
            $names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::CACHE_PREFIX ) . '%' ) );
            foreach ( (array) $names as $name ) {
                $tail = substr( (string) $name, strlen( self::CACHE_PREFIX ) );
                if ( 0 === strpos( $tail, 'research_' ) ) {
                    $tail = substr( $tail, strlen( 'research_' ) );
                }
                if ( self::valid_date( $tail ) && $tail < $cutoff ) {
                    delete_option( (string) $name );
                    $done++;
                }
            }
        }
        return $done;
    }

    private static function note_error( string $message ): void {
        $status                  = self::get_status();
        $status['last_error']    = mb_substr( $message, 0, 300 );
        $status['last_error_at'] = self::now();
        update_option( self::STATUS_OPTION, $status, false );
        self::log( 'warning', $message );
    }

    private static function log( string $level, string $message, array $context = [] ): void {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            'warning' === $level ? PressHub_AI_Logger::warning( $message, $context ) : PressHub_AI_Logger::info( $message, $context );
        }
    }

    public static function valid_date( string $date ): bool {
        return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date );
    }

    /* ------------------------------------------------------------------
     * REST (worker, Pull Mode)
     * ---------------------------------------------------------------- */

    public static function register_routes(): void {
        $ns   = PressHub_Social_REST_Controller::REST_NAMESPACE;
        $auth = [ 'PressHub_Social_REST_Controller', 'verify_worker_secret' ];
        register_rest_route( $ns, '/worker/memory/claim', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'rest_claim' ],
            'permission_callback' => $auth,
        ] );
        register_rest_route( $ns, '/worker/memory/complete', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'rest_complete' ],
            'permission_callback' => $auth,
        ] );
        register_rest_route( $ns, '/worker/memory/fail', [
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
     * POST /worker/memory/claim → { enabled, job: null | job }.
     * Body: { kinds?: [ retain, recall, search, invalidate, forget ] } (worker 1.18.0+; older workers
     * send none and get retain and recall only).
     * Job: { id, kind, attempt, bank, documents? [ {document_id, content, timestamp, context?, metadata} ],
     * query?, limit?, date? (recall), queries? (search), memory_ids?, reason? (invalidate), document_ids? (forget) }.
     */
    public static function rest_claim( $request ): array {
        if ( ! self::enabled() ) {
            return [ 'enabled' => false, 'job' => null ];
        }
        $kinds = self::param( $request, 'kinds' );
        return [ 'enabled' => true, 'mission' => self::mission(), 'job' => self::claim_next( is_array( $kinds ) ? $kinds : null ) ];
    }

    /** POST /worker/memory/complete { id, attempt?, memories?, invalidated?, missing? } */
    public static function rest_complete( $request ): array {
        $result = [];
        foreach ( [ 'memories', 'invalidated', 'missing' ] as $key ) {
            $val            = self::param( $request, $key );
            $result[ $key ] = is_array( $val ) ? $val : [];
        }
        return [ 'ok' => self::complete( (string) self::param( $request, 'id' ), $result, (int) self::param( $request, 'attempt' ) ) ];
    }

    /** POST /worker/memory/fail { id, attempt?, error } */
    public static function rest_fail( $request ): array {
        return [ 'ok' => self::fail( (string) self::param( $request, 'id' ), (string) self::param( $request, 'error' ), (int) self::param( $request, 'attempt' ) ) ];
    }
}
