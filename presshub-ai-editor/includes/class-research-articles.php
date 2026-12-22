<?php
/**
 * PressHub_AI_Research_Articles — the #411 daily research-article run state
 * machine and the #428 slice 2 integration with the AI journalist team.
 *
 * One working draft post per date + topic key; topic choice and the evidence
 * pack come from #411 slices 1-2 (#429, #433, #434). The team replaces only
 * the drafting stage when its master switch is on; when it is off, or after a
 * team failure with the fallback switch on, the single writer (#411 path)
 * drafts the same post. All articles stay Pending and pass the existing image,
 * automatic SEO, internal links and QA gate steps; nothing is published
 * automatically in this slice.
 *
 * State (not settings):
 *  - option `presshub_ai_research_articles_run_<date>`: daily run record;
 *  - option `presshub_ai_research_articles_lock`: the short daily lock;
 *  - option `presshub_ai_research_articles_runs`: dates with a run record;
 *  - option `presshub_ai_research_articles_posts`: date:topic => working post ID;
 *  - option `presshub_ai_journalist_team_lock_<md5(date:topic)>`: per-post lock.
 * Run/lock state is pruned after 7 days only when no active team marker
 * (draft/fallback/awaiting_approval/comments_open/corrected_pending_gate)
 * remains; post markers and history stay. Uninstall removes it all.
 *
 * @package PressHub_AI_Editor
 * @since 2.123.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Research_Articles {

    const RUN_PREFIX      = 'presshub_ai_research_articles_run_';
    const RUN_INDEX       = 'presshub_ai_research_articles_runs';
    const POSTS_OPTION    = 'presshub_ai_research_articles_posts';
    const LOCK_OPTION     = 'presshub_ai_research_articles_lock';
    const POST_LOCK_PREFIX = 'presshub_ai_journalist_team_lock_';

    const META_DATE        = '_presshub_research_article_date';
    const META_TOPIC_KEY   = '_presshub_research_article_topic_key';
    const META_STORY_KEY   = '_presshub_research_article_story_key';
    const META_SOURCES     = '_presshub_research_article_sources';
    const META_STATE       = '_presshub_journalist_team_state';
    const META_FALLBACK    = '_presshub_research_article_fallback';
    const META_FALLBACK_REASON = '_presshub_research_article_fallback_reason';
    const META_LAST_FAILURE = '_presshub_journalist_team_last_failure';
    const META_RECORDS     = '_presshub_generation_record_ids';
    const META_WARNING     = '_presshub_research_article_warning';
    const META_SCHEDULED_SLOT = '_presshub_research_article_slot';
    const PIPELINE_FIRED_OPTION = 'presshub_ai_research_articles_pipeline_fired';

    const STATE_DRAFT       = 'draft';
    const STATE_FALLBACK    = 'fallback';
    const STATE_HELD        = 'held';
    const STATE_FINALISED   = 'finalised';
    const ACTIVE_MARKERS    = [ 'draft', 'fallback', 'awaiting_approval', 'comments_open', 'corrected_pending_gate' ];
    const TERMINAL_MARKERS  = [ 'finalised', 'held', 'scheduled', 'published' ];

    const RUN_ACTION       = 'presshub_ai_research_articles_run_now';
    const RETRY_ACTION     = 'presshub_ai_research_articles_retry_topic';
    const TICK_HOOK        = 'presshub_ai_research_articles_tick';
    const STEP_HOOK        = 'presshub_ai_research_articles_step';
    const COMPLETE_HOOK    = 'presshub_ai_morning_pipeline_complete';

    const LOCK_TTL         = 900;
    const POST_LOCK_TTL    = 900;
    const MAX_ATTEMPTS     = 3;
    const PRUNE_DAYS       = 7;
    const ATTEMPT_PREFIX   = 'presshub_ai_research_article_attempt_';

    public static function today(): string {
        return function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', time() ) : gmdate( 'Y-m-d' );
    }

    private static bool $hooks_registered = false;

    public static function register_hooks(): void {
        if ( self::$hooks_registered ) {
            return;
        }
        self::$hooks_registered = true;
        add_action( 'admin_post_' . self::RUN_ACTION, [ __CLASS__, 'handle_run_now' ] );
        add_action( 'admin_post_' . self::RETRY_ACTION, [ __CLASS__, 'handle_retry_topic' ] );
        add_action( self::TICK_HOOK, [ __CLASS__, 'handle_tick' ] );
        add_action( self::STEP_HOOK, [ __CLASS__, 'handle_step' ] );
        add_action( self::COMPLETE_HOOK, [ __CLASS__, 'on_morning_pipeline_complete' ] );
        add_action( 'presshub_ai_prune_memory_entries', [ __CLASS__, 'prune' ] );
        add_action( 'update_option_presshub_ai_journalist_team_enabled', [ __CLASS__, 'on_team_switch_changed' ], 10, 2 );
        add_action( 'transition_post_status', [ __CLASS__, 'on_post_status_transition' ], 10, 3 );
        add_action( self::TICK_HOOK . '_schedule', [ __CLASS__, 'handle_tick' ] );
        self::ensure_cron_scheduled();
    }

    /** Schedule the hourly watchdog tick once (WP-Cron). */
    public static function ensure_cron_scheduled(): void {
        if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::TICK_HOOK ) && function_exists( 'wp_schedule_event' ) ) {
            wp_schedule_event( time() + 600, 'hourly', self::TICK_HOOK );
        }
    }

    /**
     * Semantic settings check: the research article category must be 0 (site
     * default) or an existing WordPress category.
     *
     * @param array $post_data Posted settings values.
     * @return array<string,string> option => error message.
     */
    public static function validate_settings( array $post_data ): array {
        $key = 'presshub_ai_research_articles_category';
        if ( ! array_key_exists( $key, $post_data ) ) {
            return [];
        }
        $category = class_exists( 'PressHub_AI_Settings_Storage' )
            ? PressHub_AI_Settings_Storage::sanitize_category_id( $post_data[ $key ] )
            : max( 0, (int) $post_data[ $key ] );
        if ( $category > 0 && ! self::category_exists( $category ) ) {
            return [ $key => __( 'Choose an existing WordPress category, or 0 for the site default category.', 'presshub-ai-editor' ) ];
        }
        return [];
    }

    /** Whether a WordPress category ID exists (no remote calls). */
    public static function category_exists( int $category_id ): bool {
        if ( $category_id <= 0 ) {
            return false;
        }
        if ( function_exists( 'term_exists' ) ) {
            return (bool) term_exists( $category_id, 'category' );
        }
        if ( function_exists( 'get_term' ) ) {
            $term = get_term( $category_id, 'category' );
            return is_object( $term ) || is_array( $term );
        }
        if ( function_exists( 'get_terms' ) ) {
            foreach ( (array) get_terms( [ 'taxonomy' => 'category', 'hide_empty' => false, 'include' => [ $category_id ] ] ) as $term ) {
                $id = (int) ( is_object( $term ) ? ( $term->term_id ?? 0 ) : ( $term['term_id'] ?? 0 ) );
                if ( $id === $category_id ) {
                    return true;
                }
            }
        }
        return false;
    }

    // ------------------------------------------------------------------
    // Run state, locks and working posts.
    // ------------------------------------------------------------------

    public static function get_run_state( string $date ): ?array {
        $state = get_option( self::RUN_PREFIX . $date, null );
        return is_array( $state ) ? $state : null;
    }

    public static function save_run_state( string $date, array $state ): void {
        $state['date']       = $date;
        $state['updated_at'] = time();
        update_option( self::RUN_PREFIX . $date, $state, false );
        $index = get_option( self::RUN_INDEX, [] );
        $index = is_array( $index ) ? $index : [];
        if ( ! in_array( $date, $index, true ) ) {
            $index[] = $date;
            update_option( self::RUN_INDEX, array_values( array_unique( $index ) ), false );
        }
    }

    private static function delete_run_state( string $date ): void {
        delete_option( self::RUN_PREFIX . $date );
        $index = get_option( self::RUN_INDEX, [] );
        if ( is_array( $index ) ) {
            $index = array_values( array_filter( $index, static function ( $d ) use ( $date ) { return (string) $d !== $date; } ) );
            update_option( self::RUN_INDEX, $index, false );
        }
    }

    public static function post_lock_option( string $date, string $topic_key ): string {
        return self::POST_LOCK_PREFIX . md5( $date . ':' . sanitize_key( $topic_key ) );
    }

    /** Acquire the per-post lock; a stale lock (past its expiry) is taken over. */
    public static function acquire_post_lock( string $date, string $topic_key, int $ttl = self::POST_LOCK_TTL ) {
        $option  = self::post_lock_option( $date, $topic_key );
        $current = get_option( $option, 0 );
        $expires = is_array( $current ) ? (int) ( $current['expires_at'] ?? 0 ) : (int) $current;
        if ( $expires > time() ) {
            return new WP_Error( 'research_post_locked', __( 'Another worker is already drafting this research article. Try again in a few minutes.', 'presshub-ai-editor' ) );
        }
        update_option( $option, time() + max( 1, $ttl ), false );
        return true;
    }

    public static function release_post_lock( string $date, string $topic_key ): void {
        delete_option( self::post_lock_option( $date, $topic_key ) );
    }

    /** Acquire the short daily run lock. Returns a token or WP_Error. */
    public static function acquire_date_lock( string $date, int $ttl = self::LOCK_TTL ) {
        $current = get_option( self::LOCK_OPTION, null );
        if ( is_array( $current ) && (int) ( $current['expires_at'] ?? 0 ) > time() ) {
            return new WP_Error( 'research_articles_busy', __( 'A research articles run is already running. Try again in a few minutes.', 'presshub-ai-editor' ) );
        }
        $token = 'run_' . $date . '_' . wp_rand( 100000, 999999 );
        update_option( self::LOCK_OPTION, [ 'date' => $date, 'expires_at' => time() + max( 1, $ttl ), 'token' => $token ], false );
        return $token;
    }

    public static function release_date_lock( string $token ): void {
        $current = get_option( self::LOCK_OPTION, null );
        if ( is_array( $current ) && hash_equals( (string) ( $current['token'] ?? '' ), $token ) ) {
            delete_option( self::LOCK_OPTION );
        }
    }

    /** Existing working post IDs for one date + topic key, found by post markers. */
    public static function find_working_posts( string $date, string $topic_key ): array {
        $slug = sanitize_title( $topic_key );
        if ( '' === $slug ) {
            return [];
        }
        $ids = [];
        if ( function_exists( 'get_posts' ) ) {
            $found = get_posts( [
                'post_type'        => 'post',
                'post_status'      => 'any',
                'posts_per_page'   => 20,
                'fields'           => 'ids',
                'no_found_rows'    => true,
                'suppress_filters' => false,
                'meta_query'       => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded lookup by research post markers.
                    'relation' => 'AND',
                    [ 'key' => self::META_DATE, 'value' => $date ],
                    [ 'key' => self::META_TOPIC_KEY, 'value' => $slug ],
                ],
            ] );
            foreach ( (array) $found as $item ) {
                $id = is_object( $item ) ? (int) ( $item->ID ?? 0 ) : (int) $item;
                if ( $id > 0 ) {
                    $ids[] = $id;
                }
            }
        }
        $index = get_option( self::POSTS_OPTION, [] );
        $key   = $date . ':' . $slug;
        if ( is_array( $index ) && ! empty( $index[ $key ] ) ) {
            $ids[] = (int) $index[ $key ];
        }
        $ids = array_values( array_unique( $ids ) );
        $out = [];
        foreach ( $ids as $id ) {
            $post = function_exists( 'get_post' ) ? get_post( $id ) : null;
            if ( ! $post || 'post' !== (string) ( $post->post_type ?? 'post' ) || 'trash' === (string) ( $post->post_status ?? '' ) ) {
                continue;
            }
            if ( $date !== (string) get_post_meta( $id, self::META_DATE, true ) ) {
                continue;
            }
            $post_slug = (string) get_post_meta( $id, self::META_TOPIC_KEY, true );
            if ( '' === $post_slug ) {
                $post_slug = (string) get_post_meta( $id, '_topic_key', true );
            }
            if ( $slug !== sanitize_title( $post_slug ) ) {
                continue;
            }
            $out[] = $id;
        }
        return array_values( array_unique( $out ) );
    }

    /**
     * Find or create the one working draft post for a date + topic key.
     *
     * @return int|WP_Error Post ID, or WP_Error when an existing post stops the run.
     */
    public static function ensure_working_post( string $date, array $topic ) {
        $slug = sanitize_title( (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) ) );
        if ( '' === $slug || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return new WP_Error( 'research_invalid_topic', __( 'The research topic key or date is invalid.', 'presshub-ai-editor' ) );
        }
        $existing = self::find_working_posts( $date, $slug );
        if ( count( $existing ) > 1 ) {
            return new WP_Error( 'research_duplicate_posts', __( 'More than one research post exists for this date and topic; the run stopped instead of overwriting them.', 'presshub-ai-editor' ) );
        }
        if ( 1 === count( $existing ) ) {
            $post_id = (int) $existing[0];
            $marker  = (string) get_post_meta( $post_id, self::META_STATE, true );
            if ( '' === $marker ) {
                return new WP_Error( 'research_unmarked_post', __( 'An existing post for this date and topic has no team marker; it belongs to another workflow and was not reused.', 'presshub-ai-editor' ) );
            }
            if ( ! in_array( $marker, self::ACTIVE_MARKERS, true ) ) {
                return new WP_Error( 'research_closed_post', sprintf( /* translators: %s: marker */ __( 'An existing post for this date and topic is already finished (%s) and is not reopened.', 'presshub-ai-editor' ), $marker ) );
            }
            self::remember_post( $date, $slug, $post_id );
            return $post_id;
        }
        $story_key = sanitize_title( (string) ( $topic['story_key'] ?? '' ) );
        $author    = 0;
        if ( function_exists( 'get_users' ) ) {
            $admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ID' ] );
            if ( ! empty( $admins ) ) {
                $author = (int) ( is_object( $admins[0] ) ? $admins[0]->ID : $admins[0] );
            }
        }
        $category = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_articles_category() : 0;
        $postarr  = [
            'post_type'    => 'post',
            'post_status'  => 'draft',
            'post_title'   => sanitize_text_field( (string) ( $topic['title'] ?? '' ) ),
            'post_content' => '',
            'post_excerpt' => '',
            'post_author'  => $author,
            'meta_input'   => [
                self::META_DATE              => $date,
                self::META_TOPIC_KEY         => $slug,
                self::META_STORY_KEY         => $story_key,
                '_topic_key'                 => $slug,
                '_story_key'                 => $story_key,
                self::META_STATE             => self::STATE_DRAFT,
                '_presshub_research_article_path' => 'draft',
            ],
        ];
        if ( $category > 0 ) {
            if ( self::category_exists( $category ) ) {
                $postarr['post_category'] = [ $category ];
            } elseif ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Research article category does not exist; the post uses the site default category.', [ 'category_id' => $category ] );
            }
        }
        $post_id = wp_insert_post( $postarr, true );
        if ( is_wp_error( $post_id ) || (int) $post_id <= 0 ) {
            return new WP_Error( 'research_post_create_failed', __( 'The working draft post could not be created.', 'presshub-ai-editor' ) );
        }
        $post_id = (int) $post_id;
        self::remember_post( $date, $slug, $post_id );
        return $post_id;
    }

    private static function remember_post( string $date, string $slug, int $post_id ): void {
        $index = get_option( self::POSTS_OPTION, [] );
        $index = is_array( $index ) ? $index : [];
        $index[ $date . ':' . $slug ] = $post_id;
        update_option( self::POSTS_OPTION, $index, false );
    }

    // ------------------------------------------------------------------
    // Daily run: start, step, retry, watchdog.
    // ------------------------------------------------------------------

    /** Start the day's run once (topics chosen from #411's topic chooser). */
    public static function start_run( string $date ) {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return new WP_Error( 'research_invalid_date', __( 'Invalid research date.', 'presshub-ai-editor' ) );
        }
        $existing = self::get_run_state( $date );
        if ( is_array( $existing ) && ! empty( $existing['topics'] ) ) {
            return $existing;
        }
        if ( ! class_exists( 'PressHub_AI_Research_Topic_Selector' ) ) {
            return new WP_Error( 'research_topic_chooser_unavailable', __( 'The research topic chooser is unavailable.', 'presshub-ai-editor' ) );
        }
        $selected = PressHub_AI_Research_Topic_Selector::select( [ 'date' => $date ] );
        if ( is_wp_error( $selected ) ) {
            self::save_run_state( $date, [
                'date' => $date, 'status' => 'failed', 'step' => 'topics', 'topics' => [],
                'attempts' => 0, 'started_at' => time(), 'next_at' => 0,
                'error' => $selected->get_error_message(),
            ] );
            return $selected;
        }
        $topics = [];
        foreach ( (array) ( $selected['topics'] ?? [] ) as $topic ) {
            if ( ! is_array( $topic ) ) {
                continue;
            }
            $slug = sanitize_title( (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) ) );
            if ( '' === $slug ) {
                continue;
            }
            $topic['slug']                  = $slug;
            $topic['topic_key']             = $slug;
            $topic['status']                = 'pending';
            $topic['post_id']               = 0;
            $topic['attempts']              = 0;
            $topic['next_at']               = 0;
            $topic['path']                  = PressHub_AI_Settings_Storage::get_journalist_team_enabled() ? 'team' : '';
            $topic['fallback']              = false;
            $topic['error']                 = '';
            $topic['generation_record_ids'] = [];
            $topic['prompt_version_refs']   = [];
            $topics[] = $topic;
        }
        // #463: keep the recall queue warm for every chosen topic as soon as
        // the run starts (the selector already queues; this is idempotent).
        if ( class_exists( 'PressHub_AI_Memory_Bridge' ) && method_exists( 'PressHub_AI_Memory_Bridge', 'queue_research_topic' ) ) {
            foreach ( $topics as $chosen ) {
                PressHub_AI_Memory_Bridge::queue_research_topic(
                    $date,
                    (string) ( $chosen['slug'] ?? '' ),
                    (array) ( $chosen['hindsight_queries'] ?? [] )
                );
            }
        }
        $state = [
            'date'       => $date,
            'status'     => empty( $topics ) ? 'no_topics' : 'running',
            'step'       => 'draft',
            'topics'     => $topics,
            'attempts'   => 0,
            'started_at' => time(),
            'next_at'    => 0,
            'error'      => (string) ( $selected['reason'] ?? '' ),
            'mode'       => (string) ( $selected['status'] ?? '' ),
            'rejections' => array_values( (array) ( $selected['rejected_slots'] ?? [] ) ),
        ];
        self::save_run_state( $date, $state );
        return $state;
    }

    /** Run now: start (if needed) and process the day's pending topics. */
    public static function run_now( string $date = '' ) {
        $date = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : self::today();
        $state = self::start_run( $date );
        if ( is_wp_error( $state ) ) {
            return $state;
        }
        for ( $i = 0; $i < 20; $i++ ) {
            $has_pending = false;
            foreach ( (array) ( $state['topics'] ?? [] ) as $topic ) {
                if ( 'pending' === (string) ( $topic['status'] ?? '' ) ) {
                    $has_pending = true;
                    break;
                }
            }
            if ( ! $has_pending ) {
                break;
            }
            $next = self::step( $date );
            if ( is_wp_error( $next ) ) {
                return $next;
            }
            $state = $next;
        }
        return $state;
    }

    /** Process the next pending topic of a day (watchdog-safe; one short lock). */
    public static function step( string $date = '' ) {
        $date  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : self::today();
        $state = self::get_run_state( $date );
        if ( null === $state ) {
            return new WP_Error( 'research_no_run', __( 'No research articles run exists for that date.', 'presshub-ai-editor' ) );
        }
        $lock = self::acquire_date_lock( $date );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            $state = self::get_run_state( $date ) ?? $state;
            $index = -1;
            foreach ( (array) ( $state['topics'] ?? [] ) as $i => $topic ) {
                if ( 'pending' === (string) ( $topic['status'] ?? '' ) ) {
                    $index = (int) $i;
                    break;
                }
            }
            if ( $index < 0 ) {
                $state = self::finalise_run_state( $state );
                self::save_run_state( $date, $state );
                return $state;
            }
            $topic = (array) $state['topics'][ $index ];
            $topic['attempts'] = (int) ( $topic['attempts'] ?? 0 ) + 1;
            $result            = self::run_topic( $date, $topic );
            if ( is_wp_error( $result ) ) {
                // Lock contention or a hard stop: leave the topic pending for the watchdog/retry.
                return $result;
            }
            $state['topics'][ $index ] = $result;
            $pending_left = false;
            foreach ( (array) $state['topics'] as $t ) {
                if ( 'pending' === (string) ( $t['status'] ?? '' ) ) {
                    $pending_left = true;
                    break;
                }
            }
            $state = self::finalise_run_state( $state );
            self::save_run_state( $date, $state );
            if ( $pending_left && function_exists( 'wp_schedule_single_event' ) ) {
                wp_schedule_single_event( time() + 60, self::STEP_HOOK, [ $date ] );
            }
            return $state;
        } finally {
            self::release_date_lock( (string) $lock );
        }
    }

    /** Derive the run status from its topics. */
    private static function finalise_run_state( array $state ): array {
        $topics = (array) ( $state['topics'] ?? [] );
        if ( empty( $topics ) ) {
            return $state;
        }
        $pending = 0;
        $waiting = 0;
        $failed  = 0;
        $held    = 0;
        $done    = 0;
        foreach ( $topics as $topic ) {
            $status = (string) ( $topic['status'] ?? 'pending' );
            if ( 'pending' === $status ) {
                $pending++;
            } elseif ( 'waiting_question' === $status ) {
                $waiting++;
            } elseif ( 'failed' === $status ) {
                $failed++;
            } elseif ( 'held' === $status ) {
                $held++;
            } elseif ( 'done' === $status ) {
                $done++;
            }
        }
        if ( $pending > 0 || $waiting > 0 ) {
            $state['status'] = 'running';
        } elseif ( 0 === $done && 0 === $held && $failed > 0 ) {
            $state['status'] = 'failed';
        } elseif ( $failed > 0 ) {
            $state['status'] = 'partial';
        } else {
            $state['status'] = 'done';
        }
        return $state;
    }

    /** Watchdog/engine resume: step the date's run state when it exists. */
    public static function resume( string $date = '' ) {
        $date = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : self::today();
        if ( null === self::get_run_state( $date ) ) {
            return new WP_Error( 'research_no_run', __( 'No research articles run exists for that date.', 'presshub-ai-editor' ) );
        }
        return self::step( $date );
    }

    /** Retry one failed/held topic by slug. */
    public static function retry_topic( string $date, string $slug ) {
        $date  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : self::today();
        $slug  = sanitize_title( $slug );
        $state = self::get_run_state( $date );
        if ( null === $state ) {
            return new WP_Error( 'research_no_run', __( 'No research articles run exists for that date.', 'presshub-ai-editor' ) );
        }
        $found = -1;
        foreach ( (array) ( $state['topics'] ?? [] ) as $i => $topic ) {
            if ( sanitize_title( (string) ( $topic['slug'] ?? '' ) ) === $slug ) {
                $found = (int) $i;
                break;
            }
        }
        if ( $found < 0 ) {
            return new WP_Error( 'research_topic_missing', __( 'That research topic is not part of the day\'s run.', 'presshub-ai-editor' ) );
        }
        $topic = (array) $state['topics'][ $found ];
        if ( in_array( (string) ( $topic['status'] ?? '' ), [ 'done', 'held' ], true ) ) {
            return new WP_Error( 'research_topic_not_retryable', __( 'That research topic is already finished and is not overwritten.', 'presshub-ai-editor' ) );
        }
        if ( (int) ( $topic['attempts'] ?? 0 ) >= self::MAX_ATTEMPTS ) {
            return new WP_Error( 'research_attempts_exhausted', __( 'This research topic already used its 3 attempts for today; the editor was alerted.', 'presshub-ai-editor' ) );
        }
        $topic['status'] = 'pending';
        $topic['error']  = '';
        $topic['next_at'] = 0;
        $state['topics'][ $found ] = $topic;
        $state['status'] = 'running';
        self::save_run_state( $date, $state );
        return self::step( $date );
    }

    // ------------------------------------------------------------------
    // Drafting one topic: evidence -> team (or single writer) -> post prep.
    // ------------------------------------------------------------------

    private static function build_evidence( string $date, array $topic, int $exclude_post_id = 0 ) {
        $override = apply_filters( 'presshub_ai_research_articles_evidence_pack', null, $date, $topic );
        if ( is_array( $override ) ) {
            return $override;
        }
        if ( ! class_exists( 'PressHub_AI_Research_Evidence' ) ) {
            return new WP_Error( 'research_evidence_unavailable', __( 'The research evidence layer is unavailable.', 'presshub-ai-editor' ) );
        }
        return PressHub_AI_Research_Evidence::build( $topic, [
            'date'            => $date,
            'exclude_post_id' => $exclude_post_id > 0 ? $exclude_post_id : (int) ( $topic['post_id'] ?? 0 ),
        ] );
    }

    /** Process one topic into its working post. Returns the updated topic record or WP_Error on lock contention. */
    public static function run_topic( string $date, array $topic ) {
        $slug = sanitize_title( (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) ) );
        if ( '' === $slug ) {
            return self::failed_topic( $topic, __( 'The research topic has no key.', 'presshub-ai-editor' ) );
        }
        $lock = self::acquire_post_lock( $date, $slug );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            $post = self::ensure_working_post( $date, $topic );
            if ( is_wp_error( $post ) ) {
                return self::failed_topic( $topic, $post->get_error_message() );
            }
            $post_id     = (int) $post;
            $team_on     = PressHub_AI_Settings_Storage::get_journalist_team_enabled();
            $fallback_on = PressHub_AI_Settings_Storage::get_journalist_team_fallback_enabled();
            $started_path = (string) ( $topic['path'] ?? '' );
            $was_team    = ( 'team' === $started_path );
            $resume_qid  = (int) ( $topic['resume_question_id'] ?? 0 );
            $team_failure_reason = trim( (string) ( $topic['team_failure_reason'] ?? '' ) );

            $pack = ( isset( $topic['evidence_pack'] ) && is_array( $topic['evidence_pack'] ) && ! empty( $topic['evidence_pack'] ) ) ? $topic['evidence_pack'] : null;
            if ( ! is_array( $pack ) ) {
                $pack = self::build_evidence( $date, $topic, $post_id );
                if ( is_wp_error( $pack ) ) {
                    return self::failed_topic( $topic, $pack->get_error_message(), $post_id );
                }
            }
            $topic['evidence_pack'] = $pack;
            $topic['source_stats']  = self::pack_source_stats( $pack );

            // #441: snapshot the work request/evidence pack and current draft before drafting.
            $current_draft = null;
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                $base_req = PressHub_AI_Journalist_Research_Profile::work_request_from_evidence( $date, $topic, $pack, $post_id, $team_on ? 'team' : 'single' );
                PressHub_AI_Journalist_History::record_work_request( $post_id, $base_req, $pack );
                $current_draft = PressHub_AI_Journalist_History::draft_for_request( $post_id );
            }

            $all_records    = self::post_records( $post_id );
            $prompt_refs    = get_post_meta( $post_id, '_presshub_prompt_version_refs', true );
            $prompt_refs    = is_array( $prompt_refs ) ? array_values( $prompt_refs ) : [];
            $wrote          = false;
            $path           = '';
            $fallback       = false;
            $team_error     = '';
            $last_out       = null;
            $team_attempted = false;
            $handback       = null;

            // 1a. Resume a paused team run after a human answer, decline or open non-blocking timeout.
            if ( $resume_qid > 0 ) {
                $question = class_exists( 'PressHub_AI_Journalist_Questions' ) ? PressHub_AI_Journalist_Questions::get_question( $resume_qid ) : null;
                unset( $topic['resume_question_id'] );
                if ( null === $question ) {
                    return self::failed_topic( $topic, __( 'The waiting team question record is missing; the run stopped instead of continuing without it.', 'presshub-ai-editor' ), $post_id, $all_records, '' );
                }
                $team_attempted = true;
                $path           = 'team';
                $topic['path']  = 'team';
                $out            = PressHub_AI_Journalist_Pipeline::resume( $question );
                self::record_team_history( $post_id, $out );
                $last_out       = $out;
                $all_records    = self::merge_records( $post_id, $all_records, (array) ( $out['generation_record_ids'] ?? [] ) );
                $prompt_refs    = array_values( array_unique( array_merge( $prompt_refs, (array) ( $out['prompt_version_refs'] ?? [] ) ), SORT_REGULAR ) );
                if ( 'handback' === (string) ( $out['status'] ?? '' ) ) {
                    $handback = $out;
                } elseif ( 'done' === (string) ( $out['status'] ?? '' ) && is_array( $out['draft'] ?? null ) ) {
                    self::save_draft( $post_id, $date, $topic, $out['draft'], $pack, $all_records, $prompt_refs, 'team', false, '', $out );
                    $wrote = true;
                } else {
                    $team_error = trim( (string) ( $out['reason'] ?? '' ) );
                    if ( '' === $team_error ) {
                        $team_error = (string) ( $out['code'] ?? __( 'The team could not continue after the human answer.', 'presshub-ai-editor' ) );
                    }
                    update_post_meta( $post_id, self::META_LAST_FAILURE, [
                        'status'                => 'failed',
                        'code'                  => (string) ( $out['code'] ?? '' ),
                        'reason'                => $team_error,
                        'contributions'         => (array) ( $out['contributions'] ?? [] ),
                        'generation_record_ids' => array_map( 'intval', (array) ( $out['generation_record_ids'] ?? [] ) ),
                        'at'                    => gmdate( 'c' ),
                    ] );
                }
            } elseif ( '' !== $team_failure_reason ) {
                // A blocking question timed out, or the master switch was turned off while waiting.
                $team_attempted = true;
                $path           = 'team';
                $topic['path']  = 'team';
                $team_error     = $team_failure_reason;
                update_post_meta( $post_id, self::META_LAST_FAILURE, [
                    'status'                => 'failed',
                    'reason'                => $team_error,
                    'generation_record_ids' => array_map( 'intval', $all_records ),
                    'at'                    => gmdate( 'c' ),
                ] );
            } elseif ( $team_on ) {
                // 1b. Team path when the master switch is on.
                $team_attempted = true;
                $path           = 'team';
                $topic['path']  = 'team';
                $req = PressHub_AI_Journalist_Research_Profile::work_request_from_evidence( $date, $topic, $pack, $post_id, 'team' );
                if ( is_array( $current_draft ) ) {
                    $req['current_draft_version'] = $current_draft;
                }
                $out = PressHub_AI_Journalist_Pipeline::run( $req );
                self::record_team_history( $post_id, $out );
                $last_out = $out;
                $all_records = self::merge_records( $post_id, $all_records, (array) ( $out['generation_record_ids'] ?? [] ) );
                $prompt_refs = array_values( array_unique( array_merge( $prompt_refs, (array) ( $out['prompt_version_refs'] ?? [] ) ), SORT_REGULAR ) );
                if ( 'handback' === (string) ( $out['status'] ?? '' ) ) {
                    $handback = $out;
                } elseif ( 'done' === (string) ( $out['status'] ?? '' ) && is_array( $out['draft'] ?? null ) ) {
                    self::save_draft( $post_id, $date, $topic, $out['draft'], $pack, $all_records, $prompt_refs, 'team', false, '', $out );
                    $wrote = true;
                } else {
                    $team_error = trim( (string) ( $out['reason'] ?? '' ) );
                    if ( '' === $team_error ) {
                        $team_error = (string) ( $out['code'] ?? __( 'The team could not draft the article.', 'presshub-ai-editor' ) );
                    }
                    update_post_meta( $post_id, self::META_LAST_FAILURE, [
                        'status'               => 'failed',
                        'code'                 => (string) ( $out['code'] ?? '' ),
                        'reason'               => $team_error,
                        'contributions'        => (array) ( $out['contributions'] ?? [] ),
                        'generation_record_ids'=> array_map( 'intval', (array) ( $out['generation_record_ids'] ?? [] ) ),
                        'at'                   => gmdate( 'c' ),
                    ] );
                }
            }

            // 1c. Pause on the question the Editor just asked; no preparation, no publication.
            if ( null !== $handback ) {
                $new_q = is_array( $handback['question'] ?? null ) ? $handback['question'] : null;
                $new_qid = $new_q ? (int) ( $new_q['id'] ?? 0 ) : (int) ( $handback['requests'][0]['question_id'] ?? 0 );
                $topic['status']               = 'waiting_question';
                $topic['question_id']          = $new_qid;
                $topic['error']                = '';
                $topic['post_id']              = $post_id;
                $topic['path']                 = 'team';
                $topic['fallback']             = false;
                $topic['generation_record_ids'] = $all_records;
                $topic['prompt_version_refs']  = $prompt_refs;
                $topic['next_at']              = 0;
                $topic['evidence_pack']        = $pack;
                $topic['source_stats']         = self::pack_source_stats( $pack );
                unset( $topic['team_failure_reason'] );
                update_post_meta( $post_id, self::META_STATE, self::STATE_DRAFT );
                update_post_meta( $post_id, '_presshub_research_article_path', 'team' );
                return $topic;
            }
            unset( $topic['team_failure_reason'] );

            // 2. Single-writer path: team off baseline, visible fallback, or switch-off mid-run.
            if ( ! $wrote ) {
                $switch_off_mid_run = ( ! $team_on && $was_team );
                if ( $team_attempted ) {
                    if ( ! $fallback_on ) {
                        return self::failed_topic( $topic, sprintf( /* translators: %s: team failure */ __( 'Team drafting failed and the fallback switch is off: %s', 'presshub-ai-editor' ), $team_error ), $post_id, $all_records, $team_error );
                    }
                    $path     = 'fallback';
                    $fallback = true;
                } elseif ( $switch_off_mid_run ) {
                    if ( ! $fallback_on ) {
                        return self::failed_topic( $topic, __( 'The AI journalist team switch was turned off mid-run and the fallback switch is off, so the topic failed without another AI call.', 'presshub-ai-editor' ), $post_id, $all_records, 'team switch turned off mid-run' );
                    }
                    $path     = 'fallback';
                    $fallback = true;
                } else {
                    $path = 'single';
                }
                $mode = 'single' === $path ? 'single' : 'fallback';
                $req  = PressHub_AI_Journalist_Research_Profile::work_request_from_evidence( $date, $topic, $pack, $post_id, $mode );
                $out  = PressHub_AI_Research_Writer::write( $req );
                if ( is_wp_error( $out ) ) {
                    $writer_error = $out->get_error_message();
                    $message = $team_attempted
                        ? sprintf( /* translators: 1: team error, 2: fallback error */ __( 'Team drafting failed (%1$s) and the single-writer fallback also failed: %2$s', 'presshub-ai-editor' ), $team_error, $writer_error )
                        : ( $switch_off_mid_run
                            ? sprintf( /* translators: 1: switch error, 2: fallback error */ __( 'The team switch was turned off mid-run and the single-writer fallback failed: %2$s', 'presshub-ai-editor' ), $writer_error )
                            : $writer_error );
                    return self::failed_topic( $topic, $message, $post_id, $all_records, $team_error );
                }
                $all_records = self::merge_records( $post_id, $all_records, (array) ( $out['generation_record_ids'] ?? [] ) );
                $prompt_refs = array_values( array_unique( array_merge( $prompt_refs, (array) ( $out['prompt_version_refs'] ?? [] ) ), SORT_REGULAR ) );
                $reason_text = $team_attempted
                    ? sprintf( /* translators: %s: team failure */ __( 'Team drafting failed: %s', 'presshub-ai-editor' ), $team_error )
                    : ( $switch_off_mid_run ? __( 'The AI journalist team switch was turned off mid-run; the single writer finished the article.', 'presshub-ai-editor' ) : '' );
                self::save_draft( $post_id, $date, $topic, $out['draft'], $pack, $all_records, $prompt_refs, $path, $fallback, $reason_text, $out );
                $wrote = true;
                if ( '' !== $team_error ) {
                    $last_out = $last_out ?: [];
                    $last_out['status'] = 'failed';
                    $last_out['reason'] = $team_error;
                }
            }

            // 3. Same-post final steps: Pending, image, auto-SEO, internal links, QA gate.
            if ( ! empty( $topic['open_questions'] ) ) {
                update_post_meta( $post_id, PressHub_AI_Journalist_Questions::META_OPEN_QUESTIONS, array_values( (array) $topic['open_questions'] ) );
            }
            $prep = self::prepare_post( $post_id, $path, $date, $topic, $all_records, $prompt_refs, $fallback, $team_error );
            if ( is_wp_error( $prep ) ) {
                return self::failed_topic( $topic, $prep->get_error_message(), $post_id, $all_records, $team_error );
            }
            $verdict = (string) ( $prep['verdict'] ?? 'pass' );
            if ( in_array( $verdict, [ 'hold', 'error' ], true ) ) {
                $hold_reason = trim( (string) ( $prep['feedback'] ?? '' ) ) ?: sprintf( /* translators: %s: verdict */ __( 'Held by QA (%s).', 'presshub-ai-editor' ), $verdict );
                update_post_meta( $post_id, self::META_STATE, self::STATE_HELD );
                update_post_meta( $post_id, '_presshub_research_article_path', $path );
                if ( $team_on && class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
                    PressHub_AI_Journalist_Approval::on_qa_hold( $post_id, $hold_reason, $prep );
                }
                $topic['status'] = 'held';
                $topic['error']  = $hold_reason;
            } elseif ( $team_on && PressHub_AI_Settings_Storage::get_qa_enabled() && class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
                // Team on (team or fallback article): the approval loop replaces Pending approval.
                update_post_meta( $post_id, '_presshub_research_article_path', $path );
                $approval = PressHub_AI_Journalist_Approval::start_approval( $post_id );
                if ( is_wp_error( $approval ) ) {
                    $topic['status'] = 'done';
                    $topic['error']  = $approval->get_error_message();
                    $topic['approval_blocked'] = true;
                } else {
                    $topic['status'] = 'done';
                    $topic['error']  = $fallback ? (string) get_post_meta( $post_id, self::META_FALLBACK_REASON, true ) : '';
                    $topic['approval_state'] = (string) ( $approval['approval_state'] ?? 'awaiting_approval' );
                    $topic['approval_round'] = (int) ( $approval['round'] ?? 0 );
                }
            } else {
                $status_now = (string) ( get_post( $post_id )->post_status ?? 'pending' );
                $final_marker = ( 'fallback' === $path && $team_on ) ? self::STATE_FALLBACK : ( 'publish' === $status_now ? 'published' : ( 'future' === $status_now ? 'scheduled' : self::STATE_FINALISED ) );
                update_post_meta( $post_id, self::META_STATE, $final_marker );
                update_post_meta( $post_id, '_presshub_research_article_path', $path );
                $topic['status'] = 'done';
                $topic['error']  = $fallback ? (string) get_post_meta( $post_id, self::META_FALLBACK_REASON, true ) : '';
            }
            $topic['post_id']               = $post_id;
            $topic['path']                  = $path;
            $topic['fallback']              = (bool) $fallback;
            $topic['generation_record_ids'] = $all_records;
            $topic['prompt_version_refs']   = $prompt_refs;
            $topic['source_stats']          = self::pack_source_stats( $pack );
            $topic['next_at']               = 0;
            return $topic;
        } finally {
            self::release_post_lock( $date, $slug );
        }
    }

    /** Prompt versions as a compact value for the history row. */
    private static function history_prompt_ref( array $refs ): string {
        $ids = [];
        foreach ( $refs as $ref ) {
            if ( is_array( $ref ) && ! empty( $ref['version_id'] ) ) {
                $ids[] = (int) $ref['version_id'];
            }
        }
        return implode( ',', array_values( array_unique( $ids ) ) );
    }

    /** Provider and model of a generation record, for the history row. */
    private static function history_record_model( int $record_id ): array {
        if ( $record_id <= 0 || ! class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            return [ '', '' ];
        }
        $rec = PressHub_AI_Generation_Recorder::get( $record_id );
        if ( ! is_array( $rec ) ) {
            return [ '', '' ];
        }
        $cfg = is_array( $rec['config'] ?? null ) ? $rec['config'] : [];
        $provider = (string) ( $cfg['provider'] ?? ( $rec['provider'] ?? '' ) );
        $model    = (string) ( $cfg['model'] ?? ( $rec['model'] ?? '' ) );
        return [ $provider, $model ];
    }

    /** Record the team's role contributions and editor decisions in history (#441). */
    private static function record_team_history( int $post_id, array $out ): void {
        if ( $post_id <= 0 || ! class_exists( 'PressHub_AI_Journalist_History' ) ) {
            return;
        }
        $cuts = (array) ( $out['cuts'] ?? [] );
        foreach ( (array) ( $out['contributions'] ?? [] ) as $contribution ) {
            if ( ! is_array( $contribution ) ) {
                continue;
            }
            $role_slug = sanitize_key( (string) ( $contribution['role_slug'] ?? '' ) );
            if ( '' === $role_slug ) {
                continue;
            }
            $record_id = (int) ( $contribution['generation_record_id'] ?? 0 );
            list( $provider, $model ) = self::history_record_model( $record_id );
            $row = [
                'post_id'              => $post_id,
                'round'                => max( 0, (int) ( $contribution['round'] ?? 0 ) ),
                'role'                 => $role_slug,
                'provider'             => $provider,
                'model'                => $model,
                'prompt_version'       => self::history_prompt_ref( (array) ( $contribution['prompt_versions'] ?? [] ) ),
                'generation_record_id' => $record_id,
                'author_type'          => 'ai_role',
                'title'                => trim( PressHub_AI_Journalist_Team::role_label( $role_slug ) . ' ' . (string) ( $contribution['stage'] ?? '' ) ),
                'content'              => (string) ( $contribution['summary'] ?? '' ),
                'data'                 => [
                    'action'          => (string) ( $contribution['action'] ?? '' ),
                    'stage'           => (string) ( $contribution['stage'] ?? '' ),
                    'role_slug'       => $role_slug,
                    'summary'         => (string) ( $contribution['summary'] ?? '' ),
                    'findings'        => (array) ( $contribution['data']['findings'] ?? ( $contribution['data']['ledger'] ?? [] ) ),
                    'prompt_versions' => (array) ( $contribution['prompt_versions'] ?? [] ),
                    'cuts'            => (array) ( $cuts[ $role_slug ] ?? [] ),
                    'result'          => (array) ( $contribution['data'] ?? [] ),
                ],
            ];
            if ( 'editor' === $role_slug ) {
                PressHub_AI_Journalist_History::record_decision( $row );
            } else {
                PressHub_AI_Journalist_History::record_contribution( $row );
            }
        }
    }

    private static function failed_topic( array $topic, string $error, int $post_id = 0, array $records = [], string $team_error = '' ): array {
        $topic['status'] = 'failed';
        $topic['error']  = $error;
        if ( $post_id > 0 ) {
            $topic['post_id'] = $post_id;
            if ( ! empty( $records ) ) {
                self::merge_records( $post_id, self::post_records( $post_id ), $records );
            }
            update_post_meta( $post_id, self::META_LAST_FAILURE, [
                'status' => 'failed',
                'reason' => $error,
                'team_reason' => $team_error,
                'generation_record_ids' => array_map( 'intval', $records ),
                'at' => gmdate( 'c' ),
            ] );
        }
        if ( ! empty( $records ) ) {
            $topic['generation_record_ids'] = array_values( array_unique( array_merge( (array) ( $topic['generation_record_ids'] ?? [] ), $records ) ) );
        }
        return $topic;
    }

    private static function post_records( int $post_id ): array {
        $ids = get_post_meta( $post_id, self::META_RECORDS, true );
        $ids = is_array( $ids ) ? array_map( 'intval', $ids ) : [];
        $old = get_post_meta( $post_id, '_generation_record_ids', true );
        if ( is_array( $old ) ) {
            $ids = array_merge( $ids, array_map( 'intval', $old ) );
        }
        return array_values( array_unique( array_filter( $ids ) ) );
    }

    private static function merge_records( int $post_id, array $current, array $new ): array {
        $ids = array_values( array_unique( array_filter( array_merge( array_map( 'intval', $current ), array_map( 'intval', $new ) ) ) ) );
        update_post_meta( $post_id, self::META_RECORDS, $ids );
        update_post_meta( $post_id, '_generation_record_ids', $ids );
        return $ids;
    }

    /** Save the accepted draft onto the working post (still Draft until prepare_post). */
    private static function save_draft( int $post_id, string $date, array $topic, array $draft, array $pack, array $records, array $prompt_refs, string $path, bool $fallback, string $reason, array $team_out = [] ): void {
        $title   = sanitize_text_field( (string) ( $draft['headline'] ?? '' ) );
        $summary = sanitize_textarea_field( (string) ( $draft['summary'] ?? '' ) );
        $body    = (string) ( $draft['body'] ?? '' );
        $piges   = (string) ( $draft['piges'] ?? '' );
        $content = wp_kses_post( $body . $piges );
        $slug    = sanitize_title( (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) ) );
        $story   = sanitize_title( (string) ( $topic['story_key'] ?? '' ) );
        $sources = array_values( (array) ( $pack['verified_sources'] ?? [] ) );
        update_post_meta( $post_id, self::META_DATE, $date );
        update_post_meta( $post_id, self::META_TOPIC_KEY, $slug );
        update_post_meta( $post_id, self::META_STORY_KEY, $story );
        update_post_meta( $post_id, '_topic_key', $slug );
        update_post_meta( $post_id, '_story_key', $story );
        update_post_meta( $post_id, self::META_SOURCES, $sources );
        update_post_meta( $post_id, '_sources', $sources );
        update_post_meta( $post_id, self::META_RECORDS, array_values( array_map( 'intval', $records ) ) );
        update_post_meta( $post_id, '_generation_record_ids', array_values( array_map( 'intval', $records ) ) );
        if ( ! empty( $prompt_refs ) ) {
            update_post_meta( $post_id, '_presshub_prompt_version_refs', $prompt_refs );
        }
        update_post_meta( $post_id, self::META_STATE, $fallback ? self::STATE_FALLBACK : self::STATE_DRAFT );
        update_post_meta( $post_id, '_presshub_research_article_path', $path );
        if ( $fallback ) {
            update_post_meta( $post_id, self::META_FALLBACK, 1 );
            update_post_meta( $post_id, self::META_FALLBACK_REASON, $reason );
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Research article used single-writer fallback.', [
                    'action'    => 'research_article',
                    'post_id'   => $post_id,
                    'date'      => $date,
                    'topic_key' => $slug,
                    'reason'    => $reason,
                ] );
            }
        } else {
            delete_post_meta( $post_id, self::META_FALLBACK );
            delete_post_meta( $post_id, self::META_FALLBACK_REASON );
        }
        // D4: pre-fill the research-keyed social story tag from the topic's
        // Dossier story key. Concrete new-development text only; never the angle.
        if ( '' !== $story ) {
            $social_topic = '' !== $title ? $title : trim( (string) ( $topic['title'] ?? '' ) );
            update_post_meta( $post_id, '_presshub_social_story', [
                'story_key' => 'research-' . $story,
                'topic'     => $social_topic,
                'whats_new' => trim( (string) ( $topic['whats_new'] ?? '' ) ),
                'dev_hash'  => '',
            ] );
        }
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            PressHub_AI_Journalist_History::begin_internal_write();
        }
        try {
            wp_update_post( [
                'ID'           => $post_id,
                'post_title'   => $title,
                'post_content' => $content,
                'post_excerpt' => $summary,
                'post_status'  => 'draft',
            ] );
        } finally {
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::end_internal_write();
            }
        }
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            if ( $fallback ) {
                $kind        = 'system_fallback';
                $author_type = 'system';
                $role        = 'single_writer';
            } elseif ( 'team' === $path ) {
                $kind        = 'version';
                $author_type = 'ai_role';
                $role        = 'writer';
            } else {
                $kind        = 'version';
                $author_type = 'system';
                $role        = 'single_writer';
            }
            $gen_record = 0;
            if ( 'team' === $path && ! empty( $team_out['contributions'] ) ) {
                foreach ( (array) $team_out['contributions'] as $contribution ) {
                    if ( is_array( $contribution ) && (int) ( $contribution['generation_record_id'] ?? 0 ) > 0 ) {
                        $gen_record = (int) $contribution['generation_record_id'];
                        if ( 'writer' === (string) ( $contribution['role_slug'] ?? '' ) ) {
                            $role = 'writer';
                        }
                    }
                }
            } elseif ( ! empty( $records ) ) {
                $gen_record = (int) end( $records );
            }
            list( $provider, $model ) = self::history_record_model( $gen_record );
            PressHub_AI_Journalist_History::record_version( [
                'post_id'              => $post_id,
                'kind'                 => $kind,
                'author_type'          => $author_type,
                'role'                 => $role,
                'provider'             => $provider,
                'model'                => $model,
                'prompt_version'       => self::history_prompt_ref( $prompt_refs ),
                'generation_record_id' => $gen_record,
                'title'                => $title,
                'content'              => $content,
                'data'                 => [
                    'date'                  => $date,
                    'topic_key'             => $slug,
                    'story_key'             => $story,
                    'summary'               => $summary,
                    'source_ids'            => array_values( array_map( 'strval', (array) ( $draft['source_ids'] ?? [] ) ) ),
                    'path'                  => $path,
                    'fallback'              => (bool) $fallback,
                    'fallback_reason'       => $reason,
                    'cuts'                  => (array) ( $team_out['cuts'] ?? [] ),
                    'checks'                => (array) ( $team_out['checks'] ?? [] ),
                    'generation_record_ids' => array_values( array_map( 'intval', $records ) ),
                    'prompt_versions'       => (array) $prompt_refs,
                ],
            ] );
        }
    }

    /**
     * Finalise the same post, then image, auto-SEO, internal links and the
     * existing QA gate. While the team is on the target is always Pending
     * (approval or correction comes next); when the team is off the #411
     * target status (pending/draft/publish) applies.
     *
     * @return array|WP_Error QA gate result (verdict pass/alert/hold/error).
     */
    public static function prepare_post( int $post_id, string $path, string $date, array $topic, array $records = [], array $prompt_refs = [], bool $fallback = false, string $team_error = '' ) {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return new WP_Error( 'research_post_missing', __( 'The working draft post no longer exists.', 'presshub-ai-editor' ) );
        }
        $title   = (string) ( $post->post_title ?? '' );
        $content = (string) ( $post->post_content ?? '' );

        // Team on: always Pending until the Approval Editor acts (#428 slice 5).
        // Team off: the #411 target status setting applies (pending/draft/publish).
        $team_on  = PressHub_AI_Settings_Storage::get_journalist_team_enabled();
        $target   = $team_on ? 'pending' : PressHub_AI_Settings_Storage::get_research_articles_status();
        if ( ! in_array( $target, [ 'pending', 'draft', 'publish' ], true ) ) {
            $target = 'pending';
        }
        update_post_meta( $post_id, PressHub_AI_Publish_Gate::META_TARGET_STATUS, $target );
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            PressHub_AI_Journalist_History::begin_internal_write();
        }
        try {
            wp_update_post( [ 'ID' => $post_id, 'post_status' => 'pending' ] );
        } finally {
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::end_internal_write();
            }
        }

        // 1. Featured image (same automatic image flow; D17: an image failure
        //    keeps a would-be-published article Pending with a recorded warning).
        $image = self::maybe_set_image( $post_id, $title, $content );
        if ( $image['enabled'] && ! $image['ok'] ) {
            $warning = __( 'The featured image could not be made; the article stays Pending for the editor instead of publishing without one.', 'presshub-ai-editor' );
            update_post_meta( $post_id, self::META_WARNING, $warning );
            if ( in_array( $target, [ 'publish', 'future' ], true ) ) {
                $target = 'pending';
            }
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Research article featured image failed; keeping it Pending instead of publishing without one.', [ 'post_id' => $post_id ] );
            }
        } elseif ( $image['enabled'] && $image['ok'] && function_exists( 'delete_post_meta' ) ) {
            delete_post_meta( $post_id, self::META_WARNING );
        }

        // 2. Automatic SEO: the live journalist_writer row (mapped in PressHub_AI_SEO).
        if ( class_exists( 'PressHub_AI_SEO' ) ) {
            try {
                PressHub_AI_SEO::auto_optimize_post( $post_id, $title, $content, 'research_article' );
            } catch ( \Throwable $t ) {
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning( 'Research article automatic SEO failed: ' . $t->getMessage(), [ 'post_id' => $post_id ] );
                }
            }
        }

        // 3. Internal links (existing step), before Πηγές.
        if ( class_exists( 'PressHub_AI_Briefing_SEO' ) ) {
            try {
                $linked = PressHub_AI_Briefing_SEO::add_internal_links( $post_id, $content );
                if ( is_array( $linked ) && isset( $linked['html'] ) && (string) $linked['html'] !== $content ) {
                    $content = (string) $linked['html'];
                }
            } catch ( \Throwable $t ) {
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning( 'Research article internal links failed: ' . $t->getMessage(), [ 'post_id' => $post_id ] );
                }
            }
        }

        // Team off with the Publish target and spacing > 0: reserve the next
        // free future slot and schedule the same post instead of publishing now.
        $schedule = [];
        if ( ! $team_on && 'publish' === $target ) {
            $spacing = PressHub_AI_Settings_Storage::get_research_articles_stagger_min();
            if ( $spacing > 0 ) {
                $slot = (int) get_post_meta( $post_id, self::META_SCHEDULED_SLOT, true );
                if ( $slot <= time() && class_exists( 'PressHub_AI_Journalist_Approval' ) && method_exists( 'PressHub_AI_Journalist_Approval', 'next_publish_slot' ) ) {
                    $slot = (int) PressHub_AI_Journalist_Approval::next_publish_slot( $post_id );
                    if ( $slot > 0 ) {
                        update_post_meta( $post_id, self::META_SCHEDULED_SLOT, $slot );
                    }
                }
                if ( $slot > time() ) {
                    $target   = 'future';
                    $gmt      = gmdate( 'Y-m-d H:i:s', $slot );
                    $local    = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i:s', $slot ) : $gmt;
                    $schedule = [
                        'post_date'     => $local,
                        'post_date_gmt' => $gmt,
                    ];
                }
            }
        }

        // Force Pending again and update the linked content before the QA gate.
        $post = get_post( $post_id ) ?: $post;
        $excerpt = (string) ( $post->post_excerpt ?? '' );
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            PressHub_AI_Journalist_History::begin_internal_write();
        }
        try {
            wp_update_post( array_merge( [
                'ID'           => $post_id,
                'post_title'   => $title,
                'post_content' => $content,
                'post_excerpt' => $excerpt,
                'post_status'  => 'pending',
            ], $schedule ) );
        } finally {
            if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
                PressHub_AI_Journalist_History::end_internal_write();
            }
        }
        update_post_meta( $post_id, PressHub_AI_Publish_Gate::META_TARGET_STATUS, $target );

        // 4. Existing QA gate (post context as in #427); hold/error notification is the existing one.
        $gate = PressHub_AI_Publish_Gate::release( $post_id, 'post', 'research_article' );
        $result = is_array( $gate ) ? $gate : [ 'verdict' => 'pass', 'context' => 'post', 'checks' => [] ];
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            // Keep history in step with the final post (internal links / Πηγές)
            // and record the QA result against that current version.
            PressHub_AI_Journalist_History::sync_post_version( $post_id );
            PressHub_AI_Journalist_History::record_qa_result( $post_id, $result );
        }
        return $result;
    }

    /**
     * Automatic featured image using the Research articles template row (#439).
     *
     * @return array{enabled:bool,ok:bool} Whether automatic images ran and whether a thumbnail was set.
     */
    private static function maybe_set_image( int $post_id, string $title, string $content ): array {
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) || ! PressHub_AI_Settings_Storage::get_image_feature_enabled() ) {
            return [ 'enabled' => false, 'ok' => false ];
        }
        $ok = false;
        try {
            require_once __DIR__ . '/class-image-prompt-templates.php';
            require_once __DIR__ . '/class-api-client.php';
            $tpl    = PressHub_AI_Image_Prompt_Templates::resolve( PressHub_AI_Settings_Storage::get_auto_image_template( 'research_article' ), 'research_article', PressHub_AI_Settings_Storage::default_research_article_image_template() );
            $client = new PressHub_AI_API_Client();
            $prompt = $client->analyze_article_for_image_prompt( $content, $title, $tpl['template'], $tpl['id'] );
            if ( is_wp_error( $prompt ) || '' === trim( (string) $prompt ) ) {
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning( 'Research article image prompt failed; the article stays Pending without a featured image.', [ 'post_id' => $post_id ] );
                }
                return [ 'enabled' => true, 'ok' => false ];
            }
            $img = $client->generate_featured_image( (string) $prompt, '', $post_id );
            $att = ( is_wp_error( $img ) || empty( $img['id'] ) ) ? 0 : (int) $img['id'];
            if ( $att > 0 ) {
                if ( function_exists( 'set_post_thumbnail' ) ) {
                    set_post_thumbnail( $post_id, $att );
                }
                $ok = true;
            }
        } catch ( \Throwable $t ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Research article featured image failed: ' . $t->getMessage(), [ 'post_id' => $post_id ] );
            }
        }
        return [ 'enabled' => true, 'ok' => $ok ];
    }

    // ------------------------------------------------------------------
    // Switch-off, watchdog, Hub and pruning.
    // ------------------------------------------------------------------

    /**
     * When the team switch is turned off: finished Pending posts close to team
     * automation; a topic waiting for a human question has that question
     * cancelled and will run the single-writer fallback (or fail) at the next
     * step, as the design's switch-off rule says.
     */
    public static function on_team_switch_changed( $old_value, $new_value ): void {
        if ( ! empty( $new_value ) ) {
            return;
        }
        $index = get_option( self::RUN_INDEX, [] );
        foreach ( (array) ( is_array( $index ) ? $index : [] ) as $date ) {
            $state = self::get_run_state( (string) $date );
            if ( null === $state ) {
                continue;
            }
            $changed   = false;
            $needs_step = false;
            foreach ( (array) ( $state['topics'] ?? [] ) as $i => $topic ) {
                if ( 'waiting_question' === (string) ( $topic['status'] ?? '' ) ) {
                    $qid = (int) ( $topic['question_id'] ?? 0 );
                    if ( $qid > 0 && class_exists( 'PressHub_AI_Journalist_Questions' ) ) {
                        PressHub_AI_Journalist_Questions::cancel_question( $qid, __( 'The AI journalist team switch was turned off while waiting for an answer.', 'presshub-ai-editor' ) );
                    }
                    $state['topics'][ $i ]['status']              = 'pending';
                    $state['topics'][ $i ]['resume_question_id']  = 0;
                    $state['topics'][ $i ]['team_failure_reason'] = __( 'The AI journalist team switch was turned off while waiting for a human answer.', 'presshub-ai-editor' );
                    $state['topics'][ $i ]['error']               = '';
                    $changed    = true;
                    $needs_step = true;
                    continue;
                }
                $pid = (int) ( $topic['post_id'] ?? 0 );
                if ( $pid <= 0 ) {
                    continue;
                }
                $marker = (string) get_post_meta( $pid, self::META_STATE, true );
                $post   = get_post( $pid );
                if ( in_array( $marker, self::ACTIVE_MARKERS, true ) && $post && 'pending' === (string) ( $post->post_status ?? '' ) ) {
                    update_post_meta( $pid, self::META_STATE, self::STATE_FINALISED );
                    $changed = true;
                }
            }
            if ( $changed ) {
                $state['status'] = 'running';
                self::save_run_state( (string) $date, $state );
                if ( $needs_step && function_exists( 'wp_schedule_single_event' ) ) {
                    wp_schedule_single_event( time() + 1, self::STEP_HOOK, [ (string) $date ] );
                }
            }
        }
        if ( class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
            PressHub_AI_Journalist_Approval::on_team_switch_off();
        }
    }

    /** Question deadline passed: blocking -> team failure/fallback; non-blocking -> open + continue. */
    public static function on_question_timeout( array $question, bool $blocking ): bool {
        $date = (string) ( $question['date'] ?? '' );
        $run  = self::get_run_state( $date );
        if ( null === $run ) {
            return false;
        }
        $qid = (int) ( $question['id'] ?? 0 );
        $idx = self::find_topic_index( $run, $question );
        if ( $idx < 0 ) {
            return false;
        }
        $topic = (array) $run['topics'][ $idx ];
        if ( 'waiting_question' !== (string) ( $topic['status'] ?? '' ) || (int) ( $topic['question_id'] ?? 0 ) !== $qid ) {
            return false;
        }
        if ( $blocking ) {
            $topic['status']              = 'pending';
            $topic['resume_question_id']  = 0;
            $topic['team_failure_reason'] = sprintf( /* translators: %s: question */ __( 'The blocking question to human editors timed out without an answer: %s', 'presshub-ai-editor' ), (string) ( $question['question'] ?? '' ) );
            $topic['error']               = '';
        } else {
            $summary = [
                'id'          => $qid,
                'question'    => (string) ( $question['question'] ?? '' ),
                'reason'      => (string) ( $question['reason'] ?? '' ),
                'blocking'    => false,
                'asked_at'    => (int) ( $question['created_at'] ?? 0 ),
                'expired_at'  => (int) ( $question['expires_at'] ?? 0 ),
                'status'      => 'open',
            ];
            $topic['open_questions'] = array_values( (array) ( $topic['open_questions'] ?? [] ) );
            $topic['open_questions'][] = $summary;
            $topic['status']             = 'pending';
            $topic['resume_question_id'] = $qid;
            $topic['error']              = '';
            if ( (int) ( $question['post_id'] ?? 0 ) > 0 && class_exists( 'PressHub_AI_Journalist_Questions' ) ) {
                $meta = get_post_meta( (int) $question['post_id'], PressHub_AI_Journalist_Questions::META_OPEN_QUESTIONS, true );
                $meta = is_array( $meta ) ? $meta : [];
                $meta[] = $summary;
                update_post_meta( (int) $question['post_id'], PressHub_AI_Journalist_Questions::META_OPEN_QUESTIONS, $meta );
            }
        }
        $run['topics'][ $idx ] = $topic;
        $run['status'] = 'running';
        self::save_run_state( $date, $run );
        $result = self::step( $date );
        if ( is_wp_error( $result ) && function_exists( 'wp_schedule_single_event' ) ) {
            wp_schedule_single_event( time() + 1, self::STEP_HOOK, [ $date ] );
        }
        return true;
    }

    /** Store a late answer in the run record without restarting a finished run. */
    public static function record_late_answer( array $question, array $contribution ): bool {
        $date = (string) ( $question['date'] ?? '' );
        $run  = self::get_run_state( $date );
        if ( null === $run ) {
            return false;
        }
        $idx = self::find_topic_index( $run, $question );
        if ( $idx < 0 ) {
            return false;
        }
        $topic = (array) $run['topics'][ $idx ];
        $topic['late_answers'] = array_values( (array) ( $topic['late_answers'] ?? [] ) );
        $topic['late_answers'][] = $contribution;
        $run['topics'][ $idx ] = $topic;
        self::save_run_state( $date, $run );
        return true;
    }

    private static function find_topic_index( array $run, array $question ): int {
        $qid   = (int) ( $question['id'] ?? 0 );
        $qpost = (int) ( $question['post_id'] ?? 0 );
        $qslug = sanitize_title( (string) ( $question['topic_key'] ?? '' ) );
        foreach ( (array) ( $run['topics'] ?? [] ) as $i => $topic ) {
            $pid  = (int) ( $topic['post_id'] ?? 0 );
            $slug = sanitize_title( (string) ( $topic['slug'] ?? '' ) );
            if ( ( $qpost > 0 && $pid === $qpost ) || ( '' !== $qslug && $slug === $qslug ) ) {
                if ( 'waiting_question' === (string) ( $topic['status'] ?? '' ) || (int) ( $topic['question_id'] ?? 0 ) === $qid ) {
                    return (int) $i;
                }
            }
        }
        return -1;
    }

    /** Watchdog: resume unfinished runs and expire due questions (never starts a new run). */
    public static function handle_tick(): void {
        if ( class_exists( 'PressHub_AI_Journalist_Questions' ) ) {
            PressHub_AI_Journalist_Questions::expire_due();
        }
        if ( class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
            PressHub_AI_Journalist_Approval::expire_due();
        }
        if ( class_exists( 'PressHub_AI_Approval_Mailbox' ) && method_exists( 'PressHub_AI_Approval_Mailbox', 'poll_if_enabled' ) ) {
            PressHub_AI_Approval_Mailbox::poll_if_enabled();
        }
        $index = get_option( self::RUN_INDEX, [] );
        $dates = is_array( $index ) ? $index : [];
        $today = self::today();
        if ( ! in_array( $today, $dates, true ) ) {
            $dates[] = $today;
        }
        foreach ( $dates as $date ) {
            $date  = (string) $date;
            $state = self::get_run_state( $date );
            if ( null === $state ) {
                continue;
            }
            $has_pending = false;
            foreach ( (array) ( $state['topics'] ?? [] ) as $topic ) {
                if ( 'pending' === (string) ( $topic['status'] ?? '' ) ) {
                    $has_pending = true;
                    break;
                }
            }
            if ( $has_pending ) {
                self::step( $date );
            }
        }
        // Fallback timer: start today's missed run when the feature is on and
        // the morning brief is ready (with the podcast, or after the grace period).
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_research_articles_enabled() && null === self::get_run_state( $today ) && self::morning_pipeline_due( $today ) ) {
            self::run_now( $today );
        }
    }

    /** Find today's morning text briefing or morning podcast post ID, or 0. */
    private static function find_morning_post( string $date, string $type ): int {
        if ( ! function_exists( 'get_posts' ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! in_array( $type, [ 'text', 'podcast' ], true ) ) {
            return 0;
        }
        $found = get_posts( [
            'post_type'        => 'post',
            'post_status'      => [ 'publish', 'future', 'pending', 'draft' ],
            'posts_per_page'   => 20,
            'fields'           => 'ids',
            'no_found_rows'    => true,
            'suppress_filters' => false,
            'meta_query'       => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded lookup by briefing date/type.
                'relation' => 'AND',
                [ 'key' => '_presshub_briefing_date', 'value' => $date ],
                [ 'key' => '_presshub_briefing_type', 'value' => $type ],
                [ 'key' => '_presshub_briefing_edition', 'value' => 'morning' ],
            ],
        ] );
        foreach ( (array) $found as $item ) {
            $id = is_object( $item ) ? (int) ( $item->ID ?? 0 ) : (int) $item;
            if ( $id <= 0 ) {
                continue;
            }
            $post = function_exists( 'get_post' ) ? get_post( $id ) : null;
            if ( ! $post || 'post' !== (string) ( $post->post_type ?? 'post' ) || 'trash' === (string) ( $post->post_status ?? '' ) ) {
                continue;
            }
            if ( $date !== (string) get_post_meta( $id, '_presshub_briefing_date', true )
                || $type !== (string) get_post_meta( $id, '_presshub_briefing_type', true )
                || 'morning' !== (string) get_post_meta( $id, '_presshub_briefing_edition', true ) ) {
                continue;
            }
            return $id;
        }
        return 0;
    }

    /**
     * Fire presshub_ai_morning_pipeline_complete once when both today's morning
     * text briefing and morning podcast exist (called by the Curator and the
     * Audio Synthesizer after they save a morning post).
     */
    public static function notify_morning_post_saved( string $date ): void {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return;
        }
        $brief_id   = self::find_morning_post( $date, 'text' );
        $podcast_id = self::find_morning_post( $date, 'podcast' );
        if ( $brief_id <= 0 || $podcast_id <= 0 ) {
            return;
        }
        $fired = get_option( self::PIPELINE_FIRED_OPTION, [] );
        $fired = is_array( $fired ) ? $fired : [];
        if ( ! empty( $fired[ $date ] ) ) {
            return;
        }
        $fired[ $date ] = time();
        update_option( self::PIPELINE_FIRED_OPTION, $fired, false );
        if ( function_exists( 'do_action' ) ) {
            do_action( self::COMPLETE_HOOK, $date, $brief_id, $podcast_id );
        }
    }

    /** Whether the fallback timer / watchdog should start today's run now. */
    public static function morning_pipeline_due( string $date, ?int $now = null ): bool {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return false;
        }
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) || ! PressHub_AI_Settings_Storage::get_research_articles_enabled() ) {
            return false;
        }
        if ( null !== self::get_run_state( $date ) ) {
            return false;
        }
        $brief_id = self::find_morning_post( $date, 'text' );
        if ( $brief_id <= 0 ) {
            return false;
        }
        if ( self::find_morning_post( $date, 'podcast' ) > 0 ) {
            return true;
        }
        $fallback = PressHub_AI_Settings_Storage::get_research_trigger_fallback_min();
        if ( $fallback <= 0 ) {
            return false;
        }
        $post = function_exists( 'get_post' ) ? get_post( $brief_id ) : null;
        if ( ! $post ) {
            return false;
        }
        $ts = 0;
        $gmt = trim( (string) ( $post->post_date_gmt ?? '' ) );
        if ( '' !== $gmt && '0000-00-00 00:00:00' !== $gmt ) {
            $ts = (int) strtotime( $gmt . ' UTC' );
        }
        if ( $ts <= 0 ) {
            $local = trim( (string) ( $post->post_date ?? '' ) );
            if ( '' !== $local ) {
                $ts = (int) strtotime( $local );
            }
        }
        if ( $ts <= 0 ) {
            return false;
        }
        return ( $now ?? time() ) >= $ts + $fallback * 60;
    }

    public static function handle_step( $date = '' ): void {
        $date = is_string( $date ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : self::today();
        if ( null !== self::get_run_state( $date ) ) {
            self::step( $date );
        }
    }

    /** Morning briefing/podcast completion event: resume an existing run, or start one when the enable switch is on. */
    public static function on_morning_pipeline_complete( $date = '' ): void {
        $date = is_string( $date ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : self::today();
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) || ! PressHub_AI_Settings_Storage::get_research_articles_enabled() ) {
            return;
        }
        if ( null !== self::get_run_state( $date ) ) {
            self::handle_step( $date );
            return;
        }
        self::run_now( $date );
    }

    /** Keep the post state marker in step with WordPress status changes (editor publish/schedule). */
    public static function on_post_status_transition( $new_status, $old_status, $post ): void {
        if ( ! is_object( $post ) || empty( $post->ID ) || 'post' !== (string) ( $post->post_type ?? '' ) ) {
            return;
        }
        $post_id = (int) $post->ID;
        if ( '' === (string) get_post_meta( $post_id, self::META_DATE, true ) || '' === (string) get_post_meta( $post_id, self::META_STATE, true ) ) {
            return;
        }
        if ( 'publish' === $new_status && 'publish' !== $old_status ) {
            update_post_meta( $post_id, self::META_STATE, 'published' );
        } elseif ( 'future' === $new_status && 'future' !== $old_status ) {
            update_post_meta( $post_id, self::META_STATE, 'scheduled' );
        }
    }

    /** Per-source-kind stats stored on a topic from its evidence pack. */
    private static function pack_source_stats( array $pack ): array {
        if ( class_exists( 'PressHub_AI_Research_Evidence' ) && method_exists( 'PressHub_AI_Research_Evidence', 'pack_source_stats' ) ) {
            return PressHub_AI_Research_Evidence::pack_source_stats( $pack );
        }
        return [];
    }

    /** Hub list: per source kind how many were kept and dropped, and why. */
    private static function render_hub_source_stats( array $stats ): string {
        if ( empty( $stats ) ) {
            return '';
        }
        $html = '<div class="presshub-research-source-stats"><p><strong>' . esc_html__( 'Sources kept and dropped for this topic:', 'presshub-ai-editor' ) . '</strong></p><ul>';
        foreach ( $stats as $kind => $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $label = trim( (string) ( $row['label'] ?? '' ) );
            if ( '' === $label && class_exists( 'PressHub_AI_Research_Evidence' ) ) {
                $label = PressHub_AI_Research_Evidence::source_kind_label( (string) $kind );
            }
            $kept    = (int) ( $row['kept'] ?? 0 );
            $dropped = (int) ( $row['dropped'] ?? 0 );
            $line    = sprintf(
                /* translators: 1: source kind, 2: kept count, 3: dropped count */
                __( '%1$s: %2$d kept, %3$d dropped', 'presshub-ai-editor' ),
                '' !== $label ? $label : (string) $kind,
                $kept,
                $dropped
            );
            $reasons = [];
            foreach ( (array) ( $row['reasons'] ?? [] ) as $reason => $count ) {
                if ( (int) $count <= 0 ) {
                    continue;
                }
                $rlabel = class_exists( 'PressHub_AI_Research_Evidence' ) ? PressHub_AI_Research_Evidence::source_reason_label( (string) $reason ) : (string) $reason;
                $reasons[] = sprintf( '%s (%s) ×%d', $rlabel, (string) $reason, (int) $count );
            }
            $notes = [];
            foreach ( (array) ( $row['notes'] ?? [] ) as $note => $count ) {
                if ( (int) $count <= 0 ) {
                    continue;
                }
                $nlabel = class_exists( 'PressHub_AI_Research_Evidence' ) ? PressHub_AI_Research_Evidence::source_reason_label( (string) $note ) : (string) $note;
                $notes[] = sprintf( '%s (%s) ×%d', $nlabel, (string) $note, (int) $count );
            }
            $html .= '<li data-kind="' . esc_attr( (string) $kind ) . '"><strong>' . esc_html( $line ) . '</strong>';
            if ( $reasons ) {
                $html .= ' — ' . esc_html( implode( '; ', $reasons ) );
            }
            if ( $notes ) {
                $html .= ' · ' . esc_html( implode( '; ', $notes ) );
            }
            $html .= '</li>';
        }
        $html .= '</ul></div>';
        return $html;
    }

    /** Hub card: today's research run, team status, Run now and Retry failed topic. */
    public static function render_hub_card( string $date = '' ): string {
        if ( function_exists( 'current_user_can' ) && ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            return '';
        }
        $date  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : self::today();
        $state = self::get_run_state( $date );
        $team  = PressHub_AI_Settings_Storage::get_journalist_team_enabled();
        $html  = '<section class="presshub-section-container presshub-research-articles-card" id="presshub-research-articles-card">';
        $html .= '<div class="presshub-section-header"><div class="presshub-section-title-wrap"><h2>📰 ' . esc_html__( 'Research articles', 'presshub-ai-editor' ) . '</h2>';
        $html .= '<p class="description">' . esc_html( $team
            ? __( 'The AI journalist team drafts research articles when it is switched on. Articles stay Pending; nothing is published automatically.', 'presshub-ai-editor' )
            : __( 'The AI journalist team is off, so the single-writer research path runs. Articles stay Pending; nothing is published automatically.', 'presshub-ai-editor' ) ) . '</p>';
        $html .= '</div></div>';

        $status = $state ? (string) ( $state['status'] ?? 'running' ) : 'not_started';
        $labels = [
            'not_started' => __( 'Not started today', 'presshub-ai-editor' ),
            'running'     => __( 'Running', 'presshub-ai-editor' ),
            'done'        => __( 'Finished', 'presshub-ai-editor' ),
            'partial'     => __( 'Finished with failures', 'presshub-ai-editor' ),
            'failed'      => __( 'Failed', 'presshub-ai-editor' ),
            'no_topics'   => __( 'No suitable topics today', 'presshub-ai-editor' ),
        ];
        $html .= '<p class="presshub-research-status"><strong>' . esc_html__( 'Today\'s run:', 'presshub-ai-editor' ) . '</strong> ' . esc_html( $labels[ $status ] ?? $status );
        if ( $state && ! empty( $state['error'] ) ) {
            $html .= ' — ' . esc_html( (string) $state['error'] );
        }
        $html .= '</p>';

        if ( $state && ! empty( $state['topics'] ) ) {
            $html .= '<ul class="presshub-research-topics">';
            foreach ( (array) $state['topics'] as $topic ) {
                $pid     = (int) ( $topic['post_id'] ?? 0 );
                $tstatus = (string) ( $topic['status'] ?? 'pending' );
                $tlabels = [
                    'waiting_question' => __( 'Waiting for a human answer', 'presshub-ai-editor' ),
                    'pending'          => __( 'Pending', 'presshub-ai-editor' ),
                    'done'             => __( 'Finished', 'presshub-ai-editor' ),
                    'held'             => __( 'Held by QA', 'presshub-ai-editor' ),
                    'failed'           => __( 'Failed', 'presshub-ai-editor' ),
                ];
                $line    = (string) ( $topic['title'] ?? ( $topic['slug'] ?? '' ) );
                $html   .= '<li data-status="' . esc_attr( $tstatus ) . '"><strong>' . esc_html( $line ) . '</strong> — ' . esc_html( $tlabels[ $tstatus ] ?? $tstatus );
                if ( ! empty( $topic['fallback'] ) ) {
                    $html .= ' · ' . esc_html__( 'single-writer fallback', 'presshub-ai-editor' );
                }
                if ( ! empty( $topic['error'] ) ) {
                    $html .= ' — <span class="presshub-research-error">' . esc_html( (string) $topic['error'] ) . '</span>';
                }
                if ( $pid > 0 ) {
                    $warning = (string) get_post_meta( $pid, self::META_WARNING, true );
                    if ( '' !== $warning ) {
                        $html .= ' — <span class="presshub-research-warning">' . esc_html( $warning ) . '</span>';
                    }
                }
                $topic_stats = is_array( $topic['source_stats'] ?? null ) ? $topic['source_stats'] : (array) ( $topic['evidence_pack']['source_stats'] ?? [] );
                if ( $topic_stats ) {
                    $html .= self::render_hub_source_stats( $topic_stats );
                }
                if ( $pid > 0 ) {
                    $html .= ' · <a href="' . esc_url( admin_url( 'post.php?post=' . $pid . '&action=edit' ) ) . '">' . esc_html__( 'Open draft', 'presshub-ai-editor' ) . '</a>';
                    $html .= ' · <a href="' . esc_url( admin_url( 'post.php?post=' . $pid . '&action=edit#presshub-team-history' ) ) . '">' . esc_html__( 'Team history', 'presshub-ai-editor' ) . '</a>';
                }
                $html .= '</li>';
            }
            $html .= '</ul>';
        }
        if ( $state && ! empty( $state['rejections'] ) ) {
            $html .= '<div class="presshub-research-rejections"><p><strong>' . esc_html__( 'Topics left out (one story check):', 'presshub-ai-editor' ) . '</strong></p><ul>';
            foreach ( (array) $state['rejections'] as $rejection ) {
                if ( ! is_array( $rejection ) ) {
                    continue;
                }
                $rlabel = trim( (string) ( $rejection['title'] ?? '' ) );
                if ( '' === $rlabel ) {
                    $rlabel = (string) ( $rejection['slug'] ?? ( $rejection['story_key'] ?? '' ) );
                }
                $html .= '<li><strong>' . esc_html( $rlabel ) . '</strong> — <span class="presshub-research-error">' . esc_html( (string) ( $rejection['reason'] ?? '' ) ) . '</span></li>';
            }
            $html .= '</ul></div>';
        }

        // Run now: permission + single-use security code checked in handle_run_now().
        $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-research-run-now">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr( self::RUN_ACTION ) . '" />';
        $html .= '<input type="hidden" name="date" value="' . esc_attr( $date ) . '" />';
        $html .= wp_nonce_field( self::RUN_ACTION, '_wpnonce', false, false );
        $html .= '<button type="submit" class="button button-primary">' . esc_html__( 'Run now', 'presshub-ai-editor' ) . '</button>';
        $html .= '</form>';

        // Retry failed topic (one form per failed topic; a disabled hint when none failed).
        $failed = [];
        foreach ( (array) ( $state['topics'] ?? [] ) as $topic ) {
            if ( 'failed' === (string) ( $topic['status'] ?? '' ) ) {
                $failed[] = $topic;
            }
        }
        if ( $failed ) {
            foreach ( $failed as $topic ) {
                $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-research-retry">';
                $html .= '<input type="hidden" name="action" value="' . esc_attr( self::RETRY_ACTION ) . '" />';
                $html .= '<input type="hidden" name="date" value="' . esc_attr( $date ) . '" />';
                $html .= '<input type="hidden" name="slug" value="' . esc_attr( (string) ( $topic['slug'] ?? '' ) ) . '" />';
                $html .= wp_nonce_field( self::RETRY_ACTION, '_wpnonce', false, false );
                $html .= '<button type="submit" class="button button-secondary">' . esc_html__( 'Retry failed topic', 'presshub-ai-editor' ) . '</button>';
                $html .= '</form>';
            }
        } else {
            $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-research-retry">';
            $html .= '<input type="hidden" name="action" value="' . esc_attr( self::RETRY_ACTION ) . '" />';
            $html .= wp_nonce_field( self::RETRY_ACTION, '_wpnonce', false, false );
            $html .= '<button type="button" class="button button-secondary" disabled="disabled">' . esc_html__( 'Retry failed topic', 'presshub-ai-editor' ) . '</button> <span class="description">' . esc_html__( 'No failed topic to retry.', 'presshub-ai-editor' ) . '</span>';
            $html .= '</form>';
        }
        if ( class_exists( 'PressHub_AI_Journalist_Questions' ) ) {
            $html .= PressHub_AI_Journalist_Questions::render_hub_section( $date );
        }
        if ( class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
            $html .= PressHub_AI_Journalist_Approval::render_hub_section( $date );
        }
        $html .= '</section>';
        return $html;
    }

    public static function handle_run_now(): void {
        if ( ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            wp_die( esc_html__( 'You are not allowed to do this.', 'presshub-ai-editor' ), 403 );
        }
        check_admin_referer( self::RUN_ACTION );
        $date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : self::today();
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = self::today();
        }
        $result = self::run_now( $date );
        $state  = self::get_run_state( $date );
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'research_articles_run_now', 'research_run', $date, [
                'status' => is_wp_error( $result ) ? 'error' : (string) ( $state['status'] ?? 'done' ),
                'error'  => is_wp_error( $result ) ? $result->get_error_code() : '',
            ] );
        }
        $back = function_exists( 'wp_get_referer' ) ? wp_get_referer() : '';
        wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=presshub-ai&section=daily-briefing' ) );
        exit;
    }

    public static function handle_retry_topic(): void {
        if ( ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            wp_die( esc_html__( 'You are not allowed to do this.', 'presshub-ai-editor' ), 403 );
        }
        check_admin_referer( self::RETRY_ACTION );
        $date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : self::today();
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = self::today();
        }
        $slug   = isset( $_POST['slug'] ) ? sanitize_text_field( wp_unslash( $_POST['slug'] ) ) : '';
        $result = self::retry_topic( $date, $slug );
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'research_articles_retry_topic', 'research_topic', $slug, [
                'date'   => $date,
                'status' => is_wp_error( $result ) ? 'error' : 'done',
                'error'  => is_wp_error( $result ) ? $result->get_error_message() : '',
            ] );
        }
        $back = function_exists( 'wp_get_referer' ) ? wp_get_referer() : '';
        wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=presshub-ai&section=daily-briefing' ) );
        exit;
    }

    /**
     * Daily pruning: remove run/lock state older than 7 days only when no
     * active team marker remains; post markers and history stay.
     *
     * @return int Number of run records removed.
     */
    public static function prune( $today = null ): int {
        $today = is_string( $today ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $today ) ? $today : self::today();
        $cutoff = gmdate( 'Y-m-d', strtotime( $today . ' -' . self::PRUNE_DAYS . ' days' ) );
        $index  = get_option( self::RUN_INDEX, [] );
        $index  = is_array( $index ) ? $index : [];
        $removed = 0;
        foreach ( $index as $date ) {
            $date = (string) $date;
            if ( $date >= $cutoff ) {
                continue;
            }
            $state = self::get_run_state( $date );
            if ( null === $state ) {
                self::delete_run_state( $date );
                continue;
            }
            $all_terminal = true;
            foreach ( (array) ( $state['topics'] ?? [] ) as $topic ) {
                $pid = (int) ( $topic['post_id'] ?? 0 );
                if ( $pid <= 0 ) {
                    $all_terminal = false;
                    break;
                }
                $marker = (string) get_post_meta( $pid, self::META_STATE, true );
                if ( in_array( $marker, self::ACTIVE_MARKERS, true ) || '' === $marker ) {
                    $all_terminal = false;
                    break;
                }
                if ( ! in_array( $marker, self::TERMINAL_MARKERS, true ) && 'failed' !== (string) ( $topic['status'] ?? '' ) ) {
                    $all_terminal = false;
                    break;
                }
            }
            if ( $all_terminal ) {
                self::delete_run_state( $date );
                $removed++;
            }
        }
        $lock = get_option( self::LOCK_OPTION, null );
        if ( is_array( $lock ) && (int) ( $lock['expires_at'] ?? 0 ) <= time() ) {
            delete_option( self::LOCK_OPTION );
        }
        $fired = get_option( self::PIPELINE_FIRED_OPTION, [] );
        if ( is_array( $fired ) ) {
            $kept = [];
            foreach ( $fired as $date => $at ) {
                if ( (string) $date >= $cutoff ) {
                    $kept[ (string) $date ] = (int) $at;
                }
            }
            if ( count( $kept ) !== count( $fired ) ) {
                update_option( self::PIPELINE_FIRED_OPTION, $kept, false );
            }
        }
        return $removed;
    }
}
