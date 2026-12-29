<?php
/**
 * Daily light story (2.100.0): one feel-good Cyprus story a day, as a site post and its short.
 *
 * The news shorts come from the Daily Briefing, which keeps only the day's most important
 * stories, so a light story never makes the cut. Once a day, from the hour set in Social
 * publishing → Shorts & Reels → Daily light story, tick() (hourly WP-Cron) reads the day's
 * harvested news articles (morning and noon snapshots, PressHub_AI_News_Harvester; posts of
 * monitored and trending social accounts are left out, 2.106.1) and makes two AI calls with
 * the copywriter provider and model:
 *
 * 1. The pick (`presshub_social_prompt_light_story`, social_light_story.txt) reads every
 *    article's title and opening and answers {pick, tier, reason}: tier A is a feel-good
 *    story, tier B good news about Cyprus (achievements, culture, nature, community), used
 *    only when there is no A. `"pick": 0` (nothing in either tier) skips the day.
 * 2. The article (`presshub_social_prompt_light_story_write`, social_light_story_write.txt)
 *    is written from the picked article's whole text, in PressHub's own words.
 *
 * Until 2.106.1 one call offered only the first 20 items of each harvest, which were mostly
 * politicians' posts, and the AI rightly found nothing light (4/12).
 *
 * The article is published as an ordinary post in the light story category (default
 * «Καλά Νέα»), with a source link at the end and post meta META_SOURCE. It is inserted as
 * pending, gets its AI featured image (template of the `light_story` kind in Writing & QA →
 * Featured images → Automatic images, when Generate featured images is on), and is then
 * released through the QA publish gate in the `post` context. Publishing it hands it to the
 * usual social dispatch, so it gets its article short on every platform where Article
 * Shorts go, with the badge of its category. PressHub_Social_TikTok_Shorts::get_plan() adds
 * short_prompt_block() (social_light_story_short.txt) to its plan prompt: a playful hook,
 * the upbeat mood, bright images and a comment question that invites the viewer's story.
 *
 * State per day is in OPTION_STATE (date, status, post id, attempts). A failed run is tried
 * again at the next tick, up to MAX_ATTEMPTS a day. The source URLs and titles of the last
 * RECENT_KEPT light stories are kept in OPTION_RECENT, so a source article is never used
 * twice and the prompt can avoid repeating a theme.
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_Social_Light_Story {

    const CRON_HOOK     = 'presshub_social_light_story_tick';
    const RUN_ACTION    = 'presshub_social_light_story_run_now';
    const OPTION_STATE  = 'presshub_social_light_story_state';
    const OPTION_RECENT = 'presshub_social_light_story_recent';
    const LOCK          = 'presshub_social_light_story_lock';
    const LOCK_SEC      = 900;

    /** Post meta: the source article's URL (also marks a post as the light story). */
    const META_SOURCE = '_presshub_light_story_source';

    /** Generation record kind and Usage & logs action of the pick. */
    const RECORD_KIND = 'light_story';
    const ACTION      = 'social_light_story';

    /** Runs of one day before it is given up. */
    const MAX_ATTEMPTS = 3;
    /** Earlier light stories remembered (used sources and titles). */
    const RECENT_KEPT = 30;
    /** Earlier titles shown to the AI so it does not repeat a theme. */
    const RECENT_IN_PROMPT = 10;
    /** Most articles offered to the AI in one call (2.106.1: every news item of a normal day). */
    const MAX_CANDIDATES = 200;
    /** Characters of each article's text in the pick list. */
    const CANDIDATE_TEXT_CHARS = 300;
    /** Characters of the picked article's text the article is written from. */
    const WRITE_TEXT_CHARS = 5000;
    /** Harvest items that are not news articles (posts of monitored accounts, trending posts). */
    const SKIPPED_SOURCE_TYPES = [ 'social_post' ];
    /** Fewest and most words of the article the AI writes. */
    const MIN_WORDS = 60;
    const MAX_WORDS = 450;
    /** Longest title kept. */
    const MAX_TITLE_CHARS = 120;

    /** @var callable|null fn( string $sys, string $user ): string|WP_Error — AI override for tests. */
    public static $ai_caller = null;
    /** @var callable|null fn( int $post_id, string $title, string $content ): int — image override for tests. */
    public static $image_maker = null;

    public static function register_hooks(): void {
        add_action( self::CRON_HOOK, [ __CLASS__, 'cron_tick' ] );
        add_action( 'admin_post_' . self::RUN_ACTION, [ __CLASS__, 'handle_run_now' ] );
        if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time() + 600, 'hourly', self::CRON_HOOK );
        }
    }

    public static function cron_tick(): void {
        try {
            self::tick();
        } catch ( \Throwable $t ) {
            PressHub_Social_Logger::error( 'Daily light story: the run stopped: ' . $t->getMessage() );
        }
    }

    /** "Pick today's light story now" in the settings (runs even before the hour, once a day). */
    public static function handle_run_now(): void {
        if ( ! current_user_can( PressHub_Capabilities::social() ) ) {
            wp_die( esc_html__( 'You are not allowed to do this.', 'presshub-ai-editor' ), 403 );
        }
        check_admin_referer( self::RUN_ACTION );
        $result = self::run( null, true );
        $status = is_wp_error( $result ) ? 'error' : ( $result > 0 ? 'done' : 'none' );
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'light_story_run_now', 'post', (string) ( is_wp_error( $result ) ? 0 : $result ), [ 'status' => $status ] );
        }
        // The outcome is shown under the switch (the day's state), so no notice is needed.
        $back = wp_get_referer();
        wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=presshub-ai&section=social-publishing' ) );
        exit;
    }

    /** Local date and hour of a timestamp in the site's time zone. */
    private static function local( int $now ): array {
        $date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d', $now ) : gmdate( 'Y-m-d', $now );
        $hour = (int) ( function_exists( 'wp_date' ) ? wp_date( 'G', $now ) : gmdate( 'G', $now ) );
        return [ $date, $hour ];
    }

    public static function get_state(): array {
        $state = get_option( self::OPTION_STATE, [] );
        return is_array( $state ) ? $state : [];
    }

    private static function save_state( array $state ): void {
        update_option( self::OPTION_STATE, $state, false );
    }

    /**
     * Whether today's light story is still to be made: the switch is on, the hour has come
     * and today has not been done, skipped or given up yet.
     */
    public static function due( int $now ): bool {
        if ( ! PressHub_Social_Settings_Storage::get_light_story_enabled() ) {
            return false;
        }
        [ $date, $hour ] = self::local( $now );
        if ( $hour < PressHub_Social_Settings_Storage::get_light_story_hour() ) {
            return false;
        }
        return self::open_today( $date );
    }

    /**
     * Whether today is still open: not done or skipped, and (unless $force, the settings
     * button) not given up after MAX_ATTEMPTS failed runs.
     */
    private static function open_today( string $date, bool $force = false ): bool {
        $state = self::get_state();
        if ( ( $state['date'] ?? '' ) !== $date ) {
            return true;
        }
        if ( in_array( (string) ( $state['status'] ?? '' ), [ 'done', 'none' ], true ) ) {
            return false;
        }
        return $force || (int) ( $state['attempts'] ?? 0 ) < self::MAX_ATTEMPTS;
    }

    public static function tick( ?int $now = null ): void {
        $now = $now ?? time();
        if ( self::due( $now ) ) {
            self::run( $now );
        }
    }

    /**
     * Make today's light story.
     *
     * @param bool $force Run now even before the hour (still once a day, switch on or off).
     * @return int|WP_Error The new post's id, 0 when nothing fitted or it was not due.
     */
    public static function run( ?int $now = null, bool $force = false ) {
        $now           = $now ?? time();
        [ $date ]      = self::local( $now );
        if ( ! self::open_today( $date, $force ) ) {
            return 0;
        }
        if ( ! $force && ! self::due( $now ) ) {
            return 0;
        }
        if ( function_exists( 'get_transient' ) && get_transient( self::LOCK ) ) {
            return 0;
        }
        if ( function_exists( 'set_transient' ) ) {
            set_transient( self::LOCK, 1, self::LOCK_SEC );
        }
        $state    = self::get_state();
        $attempts = ( ( $state['date'] ?? '' ) === $date ? (int) ( $state['attempts'] ?? 0 ) : 0 ) + 1;
        self::save_state( [ 'date' => $date, 'status' => 'running', 'attempts' => $attempts, 'at' => $now ] );
        try {
            $result = self::make( $date, $now );
        } catch ( \Throwable $t ) {
            $result = new WP_Error( 'light_story_exception', $t->getMessage() );
        } finally {
            if ( function_exists( 'delete_transient' ) ) {
                delete_transient( self::LOCK );
            }
        }
        if ( is_wp_error( $result ) ) {
            self::save_state( [ 'date' => $date, 'status' => 'failed', 'attempts' => $attempts, 'at' => $now, 'error' => $result->get_error_message() ] );
            PressHub_Social_Logger::error( sprintf( 'Daily light story for %s failed (attempt %d of %d): %s', $date, $attempts, self::MAX_ATTEMPTS, $result->get_error_message() ) );
            return $result;
        }
        if ( is_array( $result ) ) {
            self::save_state( [ 'date' => $date, 'status' => 'none', 'attempts' => $attempts, 'at' => $now, 'reason' => (string) ( $result['reason'] ?? '' ) ] );
            PressHub_Social_Logger::info( sprintf( 'Daily light story for %s: no light story today (%s).', $date, '' !== (string) ( $result['reason'] ?? '' ) ? $result['reason'] : 'nothing fitted' ) );
            return 0;
        }
        self::save_state( [ 'date' => $date, 'status' => 'done', 'attempts' => $attempts, 'at' => $now, 'post_id' => (int) $result ] );
        return (int) $result;
    }

    /**
     * The day's harvested articles that can be offered: with a URL, a title and text, not
     * used by an earlier light story, one per URL and title, at most MAX_CANDIDATES shared
     * between the morning and noon harvests.
     */
    public static function candidates( string $date ): array {
        if ( ! class_exists( 'PressHub_AI_News_Harvester' ) ) {
            return [];
        }
        $used      = array_flip( array_map( static fn( $r ) => (string) ( $r['url'] ?? '' ), self::recent() ) );
        $harvester = new PressHub_AI_News_Harvester();
        $by_edition = [ 'morning' => [], 'noon' => [] ];
        $seen       = [];
        foreach ( [ 'morning', 'noon' ] as $edition ) {
            $snapshot = $harvester->load_snapshot( $date, $edition );
            foreach ( (array) ( $snapshot['articles'] ?? [] ) as $a ) {
                if ( ! is_array( $a ) ) {
                    continue;
                }
                // Politicians' and parties' posts filled most of the list on 4/12; the light
                // story is picked from news articles only.
                if ( ! empty( $a['is_social_post'] ) || in_array( (string) ( $a['source_type'] ?? '' ), self::SKIPPED_SOURCE_TYPES, true ) || in_array( (string) ( $a['tier'] ?? '' ), self::SKIPPED_SOURCE_TYPES, true ) ) {
                    continue;
                }
                $url   = trim( (string) ( $a['url'] ?? '' ) );
                $title = trim( (string) ( $a['title'] ?? '' ) );
                $text  = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $a['content'] ?? '' ) ) );
                if ( ! preg_match( '#^https?://#i', $url ) || '' === $title || '' === $text || isset( $used[ $url ] ) ) {
                    continue;
                }
                $key = mb_strtolower( $title, 'UTF-8' );
                if ( isset( $seen[ $url ] ) || isset( $seen[ $key ] ) ) {
                    continue;
                }
                $seen[ $url ] = $seen[ $key ] = true;
                $by_edition[ $edition ][] = [
                    'url'     => $url,
                    'title'   => $title,
                    'content' => $text,
                    'source'  => trim( (string) ( $a['source'] ?? '' ) ) ?: (string) wp_parse_url( $url, PHP_URL_HOST ),
                ];
            }
        }
        // Both harvests get a fair share: half each, and what one leaves goes to the other.
        $morning = $by_edition['morning'];
        $noon    = $by_edition['noon'];
        $total   = count( $morning ) + count( $noon );
        if ( $total > self::MAX_CANDIDATES ) {
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::note_material( self::ACTION, __( 'Candidate articles', 'presshub-ai-editor' ), 'max_items', self::MAX_CANDIDATES, $total );
            }
        } elseif ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            PressHub_AI_Knowledge_Cuts::forget_material( self::ACTION, __( 'Candidate articles', 'presshub-ai-editor' ) );
        }
        $half    = intdiv( self::MAX_CANDIDATES, 2 );
        $take_m  = min( count( $morning ), max( $half, self::MAX_CANDIDATES - count( $noon ) ) );
        $take_n  = min( count( $noon ), self::MAX_CANDIDATES - $take_m );
        return array_merge( array_slice( $morning, 0, $take_m ), array_slice( $noon, 0, $take_n ) );
    }

    /** Earlier light stories, newest last: [{url, title, date, post_id}]. */
    public static function recent(): array {
        $list = get_option( self::OPTION_RECENT, [] );
        return is_array( $list ) ? array_values( array_filter( $list, 'is_array' ) ) : [];
    }

    private static function remember( array $entry ): void {
        $list   = self::recent();
        $list[] = $entry;
        update_option( self::OPTION_RECENT, array_slice( $list, -self::RECENT_KEPT ), false );
    }

    /** The numbered article list of the prompt. */
    public static function articles_block( array $candidates ): string {
        $lines = [];
        foreach ( $candidates as $i => $c ) {
            // The opening of each article: enough to judge it. The article is then
            // written from the picked one's whole text (build_write_prompt()).
            $text = (string) $c['content'];
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                $text = PressHub_AI_Knowledge_Cuts::clip_material(
                    self::ACTION,
                    $text,
                    self::CANDIDATE_TEXT_CHARS,
                    sprintf( /* translators: 1: article number, 2: article title. */ __( 'Article %1$d (%2$s)', 'presshub-ai-editor' ), $i + 1, (string) $c['title'] ),
                    '…'
                );
            } elseif ( mb_strlen( $text ) > self::CANDIDATE_TEXT_CHARS ) {
                $text = mb_substr( $text, 0, self::CANDIDATE_TEXT_CHARS ) . '…';
            }
            $lines[] = sprintf( '%d. [%s] %s: %s', $i + 1, $c['source'], $c['title'], $text );
        }
        return implode( "\n", $lines );
    }

    public static function build_prompt( string $template, string $date, array $candidates ): string {
        $site   = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '';
        $titles = array_map( static fn( $r ) => '- ' . (string) ( $r['title'] ?? '' ), array_slice( self::recent(), -self::RECENT_IN_PROMPT ) );
        return strtr( $template, [
            '{site_name}' => '' !== $site ? $site : 'PressHub',
            '{date}'      => $date,
            '{recent}'    => empty( $titles ) ? '(καμία ακόμη)' : implode( "\n", $titles ),
            '{articles}'  => self::articles_block( $candidates ),
        ] );
    }

    /**
     * Read the pick.
     *
     * @return array|WP_Error {pick:int, tier, reason}; pick 0 = none fitted.
     */
    public static function parse_pick( string $raw, int $count ) {
        $error   = null;
        $fixes   = [];
        $decoded = PressHub_Social_AI_Json::decode( $raw, $fixes, $error );
        if ( null === $decoded ) {
            return new WP_Error( 'light_story_invalid_json', (string) $error );
        }
        if ( ! array_key_exists( 'pick', $decoded ) || ! is_numeric( $decoded['pick'] ) ) {
            return new WP_Error( 'light_story_no_pick', 'the answer has no "pick" number.' );
        }
        $pick   = (int) $decoded['pick'];
        $reason = trim( (string) ( is_scalar( $decoded['reason'] ?? null ) ? $decoded['reason'] : '' ) );
        $tier   = strtoupper( trim( (string) ( is_scalar( $decoded['tier'] ?? null ) ? $decoded['tier'] : '' ) ) );
        if ( 0 === $pick ) {
            return [ 'pick' => 0, 'tier' => '', 'reason' => $reason ];
        }
        if ( $pick < 1 || $pick > $count ) {
            return new WP_Error( 'light_story_bad_pick', sprintf( 'article %d is not in the list of %d.', $pick, $count ) );
        }
        return [ 'pick' => $pick, 'tier' => in_array( $tier, [ 'A', 'B' ], true ) ? $tier : '', 'reason' => $reason ];
    }

    /**
     * Read the written article.
     *
     * @return array|WP_Error {title, excerpt, content}
     */
    public static function parse_article( string $raw ) {
        $error   = null;
        $fixes   = [];
        $decoded = PressHub_Social_AI_Json::decode( $raw, $fixes, $error );
        if ( null === $decoded ) {
            return new WP_Error( 'light_story_invalid_json', (string) $error );
        }
        $title   = trim( (string) ( is_scalar( $decoded['title'] ?? null ) ? $decoded['title'] : '' ), " \t\n\r\0\x0B\"«»" );
        $excerpt = trim( (string) ( is_scalar( $decoded['excerpt'] ?? null ) ? $decoded['excerpt'] : '' ) );
        $content = trim( (string) ( is_scalar( $decoded['content'] ?? null ) ? $decoded['content'] : '' ) );
        if ( '' === $title ) {
            return new WP_Error( 'light_story_no_title', 'the answer has no title.' );
        }
        $words = count( preg_split( '/\s+/u', $content, -1, PREG_SPLIT_NO_EMPTY ) ?: [] );
        if ( $words < self::MIN_WORDS || $words > self::MAX_WORDS ) {
            return new WP_Error( 'light_story_bad_length', sprintf( 'the article has %d words (expected %d to %d).', $words, self::MIN_WORDS, self::MAX_WORDS ) );
        }
        if ( mb_strlen( $title ) > self::MAX_TITLE_CHARS ) {
            $title = rtrim( mb_substr( $title, 0, self::MAX_TITLE_CHARS - 1 ) ) . '…';
        }
        return [ 'title' => $title, 'excerpt' => $excerpt, 'content' => $content ];
    }

    /** The writing prompt for the picked article. */
    public static function build_write_prompt( string $template, string $date, array $source ): string {
        $site = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '';
        $text = (string) $source['content'];
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            $text = PressHub_AI_Knowledge_Cuts::clip_material(
                self::ACTION,
                $text,
                self::WRITE_TEXT_CHARS,
                sprintf( /* translators: %s: picked article title. */ __( 'Picked article (%s)', 'presshub-ai-editor' ), (string) $source['title'] ),
                '…'
            );
        } elseif ( mb_strlen( $text ) > self::WRITE_TEXT_CHARS ) {
            $text = mb_substr( $text, 0, self::WRITE_TEXT_CHARS ) . '…';
        }
        return strtr( $template, [
            '{site_name}' => '' !== $site ? $site : 'PressHub',
            '{date}'      => $date,
            '{title}'     => (string) $source['title'],
            '{source}'    => (string) $source['source'],
            '{content}'   => $text,
        ] );
    }

    /**
     * One AI call asked again once when its answer cannot be used.
     *
     * @param callable $parse fn( string $raw ): array|WP_Error
     * @return array|WP_Error The parsed answer.
     */
    private static function ask( string $sys, string $user, string $prompt_key, string $template, callable $parse, array &$record_ids, string $what ) {
        $parsed     = null;
        $prompt_now = $user;
        try {
            for ( $attempt = 1; $attempt <= 2; $attempt++ ) {
                [ $raw, $record_id, $log_id ] = self::call_ai( $sys, $prompt_now, $prompt_key, $template );
                if ( $record_id > 0 ) {
                    $record_ids[] = $record_id;
                }
                if ( is_wp_error( $raw ) && 'empty_ai_response' !== $raw->get_error_code() ) {
                    return $raw;
                }
                $parsed = is_wp_error( $raw ) ? $raw : $parse( (string) $raw );
                if ( ! is_wp_error( $parsed ) ) {
                    return $parsed;
                }
                PressHub_Social_AI_Json::mark_unusable( $record_id, $log_id, $parsed );
                PressHub_Social_Logger::warning( sprintf( 'Daily light story: the %s is not usable (attempt %d of 2): %s', $what, $attempt, $parsed->get_error_message() ) );
                $prompt_now = PressHub_Social_AI_Json::retry_prompt( $user, $parsed );
            }
            return new WP_Error( $parsed->get_error_code(), $parsed->get_error_message() . PressHub_Social_AI_Json::records_suffix( $record_ids ) );
        } finally {
            // Taken by the call, or the path ended without one.
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::forget_material( self::ACTION );
            }
        }
    }

    /**
     * Pick and publish the day's light story.
     *
     * @return int|array|WP_Error Post id; ['reason' => …] when nothing fitted; or an error.
     */
    private static function make( string $date, int $now ) {
        $template = PressHub_Social_Settings_Storage::get_light_story_prompt();
        if ( '' === $template ) {
            return new WP_Error( 'missing_light_story_prompt', 'the Daily Light Story prompt (presshub_social_prompt_light_story) is empty. Restore it in Social publishing → Shorts & Reels → Prompts.' );
        }
        $write_template = PressHub_Social_Settings_Storage::get_light_story_write_prompt();
        if ( '' === $write_template ) {
            return new WP_Error( 'missing_light_story_write_prompt', 'the Daily Light Story writing prompt (presshub_social_prompt_light_story_write) is empty. Restore it in Social publishing → Shorts & Reels → Prompts.' );
        }
        $candidates = self::candidates( $date );
        if ( empty( $candidates ) ) {
            // Tried again at the next tick: the noon harvest may still come.
            return new WP_Error( 'light_story_no_articles', sprintf( 'no harvested news articles for %s that an earlier light story has not used.', $date ) );
        }
        $sys        = PressHub_Social_Settings_Storage::get_system_prompt();
        $record_ids = [];
        $count      = count( $candidates );

        // 1. Pick one from the titles and openings of every news article of the day.
        $pick = self::ask( $sys, self::build_prompt( $template, $date, $candidates ), 'presshub_social_prompt_light_story', $template, static fn( string $raw ) => self::parse_pick( $raw, $count ), $record_ids, 'pick' );
        if ( is_wp_error( $pick ) ) {
            return $pick;
        }
        if ( 0 === $pick['pick'] ) {
            return [ 'reason' => $pick['reason'] ];
        }
        $source = $candidates[ $pick['pick'] - 1 ];
        PressHub_Social_Logger::info( sprintf( 'Daily light story for %s: picked article %d of %d (tier %s), "%s" from %s (%s).', $date, $pick['pick'], $count, '' !== $pick['tier'] ? $pick['tier'] : '?', $source['title'], $source['url'], $pick['reason'] ) );

        // 2. Write the article from the picked article's whole text.
        $article = self::ask( $sys, self::build_write_prompt( $write_template, $date, $source ), 'presshub_social_prompt_light_story_write', $write_template, [ __CLASS__, 'parse_article' ], $record_ids, 'article' );
        if ( is_wp_error( $article ) ) {
            return $article;
        }
        $id = self::insert_post( $article, $source, $date, $record_ids );
        if ( is_wp_error( $id ) ) {
            return $id;
        }
        self::remember( [ 'url' => $source['url'], 'title' => $article['title'], 'date' => $date, 'post_id' => $id, 'tier' => $pick['tier'] ] );
        PressHub_Social_Logger::info( sprintf( 'Daily light story for %s: post #%d "%s".', $date, $id, $article['title'] ) );
        return $id;
    }

    /** Post content: the article and a source line. */
    public static function build_content( string $markdown, array $source ): string {
        $html = class_exists( 'PressHub_AI_Markdown' ) ? PressHub_AI_Markdown::to_html( $markdown ) : '<p>' . esc_html( $markdown ) . '</p>';
        $html = (string) preg_replace( '#<h1[^>]*>.*?</h1>#isu', '', $html );
        return trim( $html ) . "\n\n" . sprintf(
            '<p class="presshub-light-story-source">%s <a href="%s" target="_blank" rel="noopener">%s</a></p>',
            esc_html( 'Πηγή:' ),
            esc_url( $source['url'] ),
            esc_html( $source['source'] )
        );
    }

    /** @return int|WP_Error */
    private static function insert_post( array $parsed, array $source, string $date, array $record_ids ) {
        $cat     = self::ensure_category();
        $postarr = [
            'post_title'   => $parsed['title'],
            'post_content' => self::build_content( $parsed['content'], $source ),
            'post_excerpt' => $parsed['excerpt'],
            // Pending until its image is in place, then released through the QA gate.
            'post_status'  => 'pending',
            'post_type'    => 'post',
            'post_author'  => self::post_author(),
            'meta_input'   => [
                self::META_SOURCE => $source['url'],
                '_presshub_light_story_date' => $date,
            ],
        ];
        if ( class_exists( 'PressHub_AI_Publish_Gate' ) ) {
            $postarr['meta_input'][ PressHub_AI_Publish_Gate::META_TARGET_STATUS ] = 'publish';
        }
        if ( $cat > 0 ) {
            $postarr['post_category'] = [ $cat ];
        }
        $id = wp_insert_post( $postarr, true );
        if ( is_wp_error( $id ) ) {
            return $id;
        }
        if ( (int) $id <= 0 ) {
            return new WP_Error( 'insert_failed', 'wp_insert_post returned 0.' );
        }
        $id = (int) $id;
        if ( class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            foreach ( $record_ids as $rid ) {
                PressHub_AI_Generation_Recorder::attach_to_post( $id, (int) $rid );
            }
        }
        self::maybe_set_image( $id, $parsed['title'], $parsed['content'] );
        self::release( $id );
        return $id;
    }

    /** Through the QA gate (post context); without the gate, straight to publish. */
    private static function release( int $post_id ): void {
        if ( class_exists( 'PressHub_AI_Publish_Gate' ) ) {
            try {
                PressHub_AI_Publish_Gate::release( $post_id, 'post', 'light_story' );
                return;
            } catch ( \Throwable $t ) {
                PressHub_Social_Logger::warning( sprintf( 'Daily light story: the QA gate could not run for post #%d (%s); it stays in Pending Review.', $post_id, $t->getMessage() ) );
                return;
            }
        }
        wp_update_post( [ 'ID' => $post_id, 'post_status' => 'publish' ] );
    }

    /** The AI featured image, when Generate featured images is on; a failure keeps the post without one. */
    private static function maybe_set_image( int $post_id, string $title, string $content ): void {
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) || ! PressHub_AI_Settings_Storage::get_image_feature_enabled() ) {
            return;
        }
        try {
            if ( is_callable( self::$image_maker ) ) {
                $att = (int) call_user_func( self::$image_maker, $post_id, $title, $content );
            } else {
                if ( function_exists( 'set_time_limit' ) ) {
                    @set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- may be disabled by the host.
                }
                require_once __DIR__ . '/class-image-prompt-templates.php';
                require_once __DIR__ . '/class-api-client.php';
                $tpl    = PressHub_AI_Image_Prompt_Templates::resolve( PressHub_AI_Settings_Storage::get_auto_image_template( 'light_story' ), 'light_story', PressHub_AI_Settings_Storage::default_light_story_image_template() );
                $client = new PressHub_AI_API_Client();
                $prompt = $client->analyze_article_for_image_prompt( $content, $title, $tpl['template'], $tpl['id'] );
                if ( is_wp_error( $prompt ) || '' === trim( (string) $prompt ) ) {
                    PressHub_Social_Logger::warning( sprintf( 'Daily light story: the image prompt for post #%d failed (%s); it goes out without a featured image.', $post_id, is_wp_error( $prompt ) ? $prompt->get_error_message() : 'empty prompt' ) );
                    return;
                }
                $img = $client->generate_featured_image( (string) $prompt, '', $post_id, [ 'template_id' => $tpl['id'] ] );
                $att = ( is_wp_error( $img ) || empty( $img['id'] ) ) ? 0 : (int) $img['id'];
                if ( 0 === $att ) {
                    PressHub_Social_Logger::warning( sprintf( 'Daily light story: the image for post #%d failed (%s); it goes out without a featured image.', $post_id, is_wp_error( $img ) ? $img->get_error_message() : 'no attachment' ) );
                }
            }
            if ( $att > 0 ) {
                set_post_thumbnail( $post_id, $att );
            }
        } catch ( \Throwable $t ) {
            PressHub_Social_Logger::warning( sprintf( 'Daily light story: the image for post #%d failed (%s); it goes out without a featured image.', $post_id, $t->getMessage() ) );
        }
    }

    public static function ensure_category(): int {
        $name = PressHub_Social_Settings_Storage::get_light_story_category();
        if ( function_exists( 'get_term_by' ) ) {
            $term = get_term_by( 'name', $name, 'category' );
            if ( $term && ! is_wp_error( $term ) ) {
                return (int) $term->term_id;
            }
        }
        $slug = function_exists( 'sanitize_title' ) ? sanitize_title( $name ) : '';
        $slug = '' !== $slug ? $slug : 'light-story';
        if ( function_exists( 'get_term_by' ) ) {
            $term = get_term_by( 'slug', $slug, 'category' );
            if ( $term && ! is_wp_error( $term ) ) {
                return (int) $term->term_id;
            }
        }
        if ( ! function_exists( 'wp_insert_term' ) ) {
            return 0;
        }
        $res = wp_insert_term( $name, 'category', [ 'slug' => $slug ] );
        if ( is_wp_error( $res ) ) {
            $existing = $res->get_error_data( 'term_exists' );
            return is_numeric( $existing ) ? (int) $existing : 0;
        }
        return (int) ( $res['term_id'] ?? 0 );
    }

    private static function post_author(): int {
        if ( function_exists( 'get_users' ) ) {
            $admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ID' ] );
            if ( ! empty( $admins ) ) {
                return (int) ( is_object( $admins[0] ) ? $admins[0]->ID : $admins[0] );
            }
        }
        return 1;
    }

    /** Whether a post is a daily light story. */
    public static function is_light_story( int $post_id ): bool {
        return $post_id > 0 && function_exists( 'get_post_meta' ) && '' !== (string) get_post_meta( $post_id, self::META_SOURCE, true );
    }

    /** What the short's plan prompt gets for a light story (social_light_story_short.txt). */
    public static function short_prompt_block(): string {
        $site = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '';
        return strtr( PressHub_Social_Prompt_Loader::load( 'social_light_story_short.txt' ), [ '{site_name}' => '' !== $site ? $site : 'PressHub' ] );
    }

    /**
     * One AI call with the copywriter's provider and model, recorded as a `light_story`
     * generation record.
     *
     * @return array{0:string|WP_Error,1:int,2:int} Answer, record id, Usage & logs row id.
     */
    private static function call_ai( string $sys, string $user, string $prompt_key, string $template ): array {
        $record_id = 0;
        $log_id    = 0;
        if ( null !== self::$ai_caller ) {
            $result = PressHub_Social_AI_Json::test_result( call_user_func( self::$ai_caller, $sys, $user ), $record_id, $log_id );
        } else {
            $config = PressHub_Social_AI_Copywriter::resolve_ai_provider_config();
            if ( is_wp_error( $config ) ) {
                return [ $config, 0, 0 ];
            }
            $client = null;
            $t0     = PressHub_AI_API_Client::begin_generation_record();
            try {
                $client = new PressHub_AI_API_Client( $config );
                if ( method_exists( $client, 'set_action' ) ) {
                    $client->set_action( self::ACTION );
                }
                $client->suppress_provider_prompt_log = true;
                $result = $client->call_provider( $sys, $user, true, [], $config['temperature'], [ 'platform' => 'site', 'purpose' => 'light_story' ] );
            } catch ( \Exception $e ) {
                $result = new WP_Error( 'ai_dispatch_exception', $e->getMessage() );
            }
            if ( null !== $client ) {
                $client->suppress_provider_prompt_log = false;
                $log_id    = PressHub_Social_AI_Json::last_log_id();
                $versions  = class_exists( 'PressHub_AI_Prompt_Versions' ) ? PressHub_AI_Prompt_Versions::clean_refs( [
                    PressHub_AI_Prompt_Versions::ref( $prompt_key, $template ),
                    PressHub_AI_Prompt_Versions::ref( 'presshub_social_prompt_system', $sys ),
                ] ) : [];
                $record_id = (int) PressHub_AI_API_Client::finish_generation_record( $t0, self::RECORD_KIND, $client, $sys, $user, $result, [
                    'config' => [ 'action' => self::ACTION, 'platform' => 'site', 'prompt_versions' => $versions ],
                ] );
            }
        }
        if ( is_wp_error( $result ) ) {
            return [ $result, $record_id, $log_id ];
        }
        if ( ! is_string( $result ) || '' === trim( $result ) ) {
            return [ new WP_Error( 'empty_ai_response', 'the AI provider returned an empty answer for the daily light story.' ), $record_id, $log_id ];
        }
        return [ $result, $record_id, $log_id ];
    }
}
