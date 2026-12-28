<?php
/**
 * Stale research-log cleanup.
 *
 * presshub_research posts are created for every deep-research request and
 * are hidden from the admin UI (show_ui => false), so without a retention
 * policy they accumulate forever. This class deletes completed/failed
 * research logs older than a configurable number of days, once per day
 * via WP-Cron.
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class PressHub_AI_Research_Cleanup {

    /**
     * Default retention: keep completed/failed logs for 30 days.
     */
    const DEFAULT_RETENTION_DAYS = 30;

    /**
     * Register the daily cron event and its handler.
     */
    public static function register() {
        if ( ! wp_next_scheduled( 'presshub_ai_cleanup_research' ) ) {
            wp_schedule_event( time(), 'daily', 'presshub_ai_cleanup_research' );
        }
        add_action( 'presshub_ai_cleanup_research', [ self::class, 'run' ] );
    }

    /**
     * Delete stale research logs.
     *
     * When no explicit $days is passed (the cron path), the retention
     * window is read from the presshub_ai_research_retention_days option
     * (settings page, Rate Limits section), falling back to
     * DEFAULT_RETENTION_DAYS.
     *
     * @param int|null $days Retention window. Logs with a terminal status
     *                  (completed/failed) older than this many days are
     *                  deleted. Non-terminal logs are always kept.
     * @return int Number of posts deleted.
     */
    public static function run( $days = null ) {
        if ( null === $days ) {
            $days = (int) get_option( 'presshub_ai_research_retention_days', self::DEFAULT_RETENTION_DAYS );
        }
        $days = max( 1, (int) $days );

        // Issue #85 Tier 2: anchor date_query.before cutoff in WP-local TZ so that
        // the cutoff string matches post_date stamps written via current_time('mysql').
        // time() returns a TZ-neutral Unix timestamp; only the *formatting* TZ matters.
        $stale = get_posts( [
            'post_type'      => 'presshub_research',
            'post_status'    => 'any',
            'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded clean-up batch of stale research posts.
            'date_query'     => [
                'column' => 'post_date',
                'before' => function_exists( 'wp_date' )
                    ? wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS )
                    : gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ),
            ],
            'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded to stale research posts selected by date_query.
                [
                    'key'     => '_research_status',
                    'value'   => [ 'completed', 'failed' ],
                    'compare' => 'IN',
                ],
            ],
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ] );

        $deleted = 0;
        foreach ( $stale as $post_id ) {
            if ( wp_delete_post( $post_id, true ) ) {
                $deleted++;
            }
        }
        // #476 S3: prune stored orchestrator tool results with their own retention setting.
        if ( class_exists( 'PressHub_AI_Research_Orchestrator' ) && method_exists( 'PressHub_AI_Research_Orchestrator', 'prune_old_results' ) ) {
            PressHub_AI_Research_Orchestrator::prune_old_results();
        }
        // #536 slice 4: prune old/over-limit pending feedback and old dismissed lessons.
        if ( class_exists( 'PressHub_AI_Research_Lessons' ) && method_exists( 'PressHub_AI_Research_Lessons', 'prune' ) ) {
            PressHub_AI_Research_Lessons::prune();
        }
        // #565 (#554 slice 4): drop old per-date topic social search result caches.
        if ( class_exists( 'PressHub_AI_Research_Social_Search' ) && method_exists( 'PressHub_AI_Research_Social_Search', 'prune' ) ) {
            PressHub_AI_Research_Social_Search::prune();
        }
        return $deleted;
    }
}
