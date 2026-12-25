<?php
/**
 * AJAX Handlers for PressHub Social Auto-Post.
 *
 * @package PressHub_Social_Autopost
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-capabilities.php';

class PressHub_Social_Ajax_Handlers {

    /**
     * Register AJAX action hooks.
     *
     * @return void
     */
    public static function init(): void {
        add_action( 'wp_ajax_presshub_social_generate_copy', [ __CLASS__, 'handle_generate_copy' ] );
        add_action( 'wp_ajax_presshub_social_enqueue_post', [ __CLASS__, 'handle_enqueue_post' ] );
        add_action( 'wp_ajax_presshub_social_test_connection', [ __CLASS__, 'handle_test_connection' ] );
        add_action( 'wp_ajax_presshub_social_regenerate_worker_secret', [ __CLASS__, 'handle_regenerate_worker_secret' ] );
        add_action( 'wp_ajax_presshub_social_regenerate_export_pull_token', [ __CLASS__, 'handle_regenerate_export_pull_token' ] );
        add_action( 'wp_ajax_presshub_social_retry_job', [ __CLASS__, 'handle_retry_job' ] );
        add_action( 'wp_ajax_presshub_social_cancel_job', [ __CLASS__, 'handle_cancel_job' ] );
        add_action( 'wp_ajax_presshub_social_dispatch_now', [ __CLASS__, 'handle_dispatch_now' ] );
        add_action( 'wp_ajax_presshub_social_regenerate_job_copy', [ __CLASS__, 'handle_regenerate_job_copy' ] );
        add_action( 'wp_ajax_presshub_social_update_job_copy', [ __CLASS__, 'handle_update_job_copy' ] );
        add_action( 'wp_ajax_presshub_social_repost_job', [ __CLASS__, 'handle_repost_job' ] );
        add_action( 'wp_ajax_presshub_social_render_test_shorts', [ __CLASS__, 'handle_render_test_shorts' ] );
        add_action( 'wp_ajax_presshub_social_generate_music_track', [ __CLASS__, 'handle_generate_music_track' ] );
    }

    /**
     * AJAX handler: Generate social copy with AI for a post.
     * Capability: edit_posts.
     *
     * @return void
     */
    public static function handle_generate_copy(): void {
        check_ajax_referer( 'presshub_social_nonce', 'nonce' );

        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        $post_id  = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
        $platform = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : '';

        if ( $post_id <= 0 ) {
            wp_send_json_error( [ 'message' => __( 'Invalid post ID provided.', 'presshub-ai-editor' ) ], 400 );
        }

        if ( ! class_exists( 'PressHub_Social_AI_Copywriter' ) ) {
            wp_send_json_error( [ 'message' => __( 'AI Copywriter module is unavailable.', 'presshub-ai-editor' ) ], 500 );
        }

        if ( ! empty( $platform ) ) {
            $copy = PressHub_Social_AI_Copywriter::generate_for_post( $post_id, $platform, true );
            if ( is_wp_error( $copy ) ) {
                wp_send_json_error( [ 'message' => $copy->get_error_message() ], 400 );
            }
            if ( '' !== trim( (string) $copy ) ) {
                update_post_meta( $post_id, '_presshub_social_copy_' . $platform, (string) $copy );
            }
            wp_send_json_success( [
                'post_id'  => $post_id,
                'platform' => $platform,
                'copy'     => $copy,
            ] );
        } else {
            $copies = PressHub_Social_AI_Copywriter::generate_all_for_post( $post_id, [], true );
            if ( is_wp_error( $copies ) ) {
                wp_send_json_error( [ 'message' => $copies->get_error_message() ], 400 );
            }
            if ( is_array( $copies ) ) {
                foreach ( $copies as $plat => $copy_text ) {
                    if ( '' !== trim( (string) $copy_text ) ) {
                        update_post_meta( $post_id, '_presshub_social_copy_' . sanitize_key( $plat ), (string) $copy_text );
                    }
                }
            }
            wp_send_json_success( [
                'post_id' => $post_id,
                'copy'    => $copies,
            ] );
        }
    }

    /**
     * AJAX handler: Manually enqueue social posts for a given post ID from the editor metabox.
     * Capability: edit_posts.
     *
     * @return void
     */
    public static function handle_enqueue_post(): void {
        check_ajax_referer( 'presshub_social_nonce', 'nonce' );

        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        $post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
        if ( $post_id <= 0 ) {
            wp_send_json_error( [ 'message' => __( 'Invalid post ID provided.', 'presshub-ai-editor' ) ], 400 );
        }

        // Persist selected platforms if passed from metabox
        $platforms = [];
        if ( isset( $_POST['platforms'] ) && is_array( $_POST['platforms'] ) ) {
            foreach ( array_map( 'sanitize_key', (array) wp_unslash( $_POST['platforms'] ) ) as $sanitized ) {
                if ( in_array( $sanitized, PressHub_Social_Queue::VALID_PLATFORMS, true ) ) {
                    if ( class_exists( 'PressHub_Social_Settings_Storage' ) && method_exists( 'PressHub_Social_Settings_Storage', 'is_platform_ready' ) ) {
                        if ( ! PressHub_Social_Settings_Storage::is_platform_ready( $sanitized ) ) {
                            continue;
                        }
                    }
                    $platforms[] = $sanitized;
                }
            }
            update_post_meta( $post_id, '_presshub_social_platforms', $platforms );
        }

        // Persist any custom copy overrides sent from metabox textareas
        if ( isset( $_POST['copies'] ) && is_array( $_POST['copies'] ) ) {
            foreach ( PressHub_Social_Queue::VALID_PLATFORMS as $slug ) {
                if ( isset( $_POST['copies'][ $slug ] ) ) {
                    $copy_val = sanitize_textarea_field( wp_unslash( $_POST['copies'][ $slug ] ) );
                    if ( '' !== trim( $copy_val ) ) {
                        if ( 'twitter' === $slug && class_exists( 'PressHub_Social_AI_Copywriter' ) && method_exists( 'PressHub_Social_AI_Copywriter', 'sanitize_twitter_copy' ) ) {
                            $article_url = function_exists( 'get_permalink' ) ? ( get_permalink( $post_id ) ?: '' ) : '';
                            $copy_val    = PressHub_Social_AI_Copywriter::sanitize_twitter_copy( $copy_val, $article_url );
                        }
                        update_post_meta( $post_id, '_presshub_social_copy_' . $slug, $copy_val );
                    } else {
                        delete_post_meta( $post_id, '_presshub_social_copy_' . $slug );
                    }
                }
            }
        }

        $job_ids = PressHub_Social_Dispatcher::enqueue_for_post( $post_id, $platforms );
        if ( empty( $job_ids ) ) {
            wp_send_json_error( [
                'message' => __( 'No social jobs were enqueued. Please ensure at least one enabled and configured platform is selected.', 'presshub-ai-editor' ),
            ], 400 );
        }

        wp_send_json_success( [
            'message' => sprintf( /* translators: %d: job ids. */ __( 'Successfully queued %d social post(s).', 'presshub-ai-editor' ), count( $job_ids ) ),
            'post_id' => $post_id,
            'job_ids' => $job_ids,
        ] );
    }

    /**
     * AJAX handler: queue a test render of a podcast post's TikTok shorts (real prompts,
     * voices and images; the worker saves the videos and posts nothing).
     * Capability: PressHub_Capabilities::social() (each test render calls the LLM, TTS and image APIs).
     *
     * @return void
     */
    public static function handle_render_test_shorts(): void {
        check_ajax_referer( 'presshub_social_nonce', 'nonce' );

        if ( ! current_user_can( PressHub_Capabilities::social() ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        $post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
        $ids     = PressHub_Social_TikTok_Shorts::enqueue_test_render( $post_id );
        if ( is_wp_error( $ids ) ) {
            wp_send_json_error( [ 'message' => ucfirst( $ids->get_error_message() ) ], 400 );
        }

        wp_send_json_success( [
            'message' => sprintf(
                /* translators: %d: number of test shorts */
                __( 'Queued %d test shorts. They are prepared with the real prompts, voices and images, then the worker saves the videos in its output folder under tiktok-short-tests (nothing is posted). Follow them in the Social Queue.', 'presshub-ai-editor' ),
                count( $ids )
            ),
            'job_ids' => $ids,
        ] );
    }

    /**
     * AJAX handler: generate one missing background music track for TikTok shorts (one
     * Lyria call). The settings page calls it again while `remaining` is above 0.
     * `reset=1` first deletes every track, so a new set is made.
     * Capability: PressHub_Capabilities::social() (each call spends on the Gemini API).
     *
     * @return void
     */
    public static function handle_generate_music_track(): void {
        check_ajax_referer( 'presshub_social_nonce', 'nonce' );

        if ( ! current_user_can( PressHub_Capabilities::social() ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- one Lyria call can take a minute or more.
        }

        if ( ! empty( $_POST['reset'] ) ) {
            PressHub_Social_TikTok_Music::clear_library();
        }

        $result = PressHub_Social_TikTok_Music::generate_next();
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => ucfirst( $result->get_error_message() ) ], 400 );
        }

        wp_send_json_success( [
            'mood'      => $result['mood'],
            'url'       => $result['track']['url'] ?? '',
            'remaining' => (int) $result['remaining'],
            'message'   => '' === $result['mood']
                ? __( 'Every mood has its tracks.', 'presshub-ai-editor' )
                : sprintf(
                    /* translators: 1: mood, 2: tracks still to make */
                    __( 'Made a %1$s track. %2$d to go.', 'presshub-ai-editor' ),
                    $result['mood'],
                    (int) $result['remaining']
                ),
        ] );
    }

    /**
     * AJAX handler: make a new worker secret (#247). The new secret is
     * returned once so it can be copied into the worker's .env; the page
     * shows only its masked form afterwards. The worker cannot sign in
     * until it has the new secret.
     * Capability: the Social capability.
     *
     * @return void
     */
    public static function handle_regenerate_worker_secret(): void {
        check_ajax_referer( 'presshub_social_nonce', 'nonce' );

        if ( ! current_user_can( PressHub_Capabilities::social() ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        $secret = wp_generate_password( 32, false );
        update_option( 'presshub_social_worker_secret', $secret );
        // #309 (E4): audited, never with the secret itself.
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'worker_secret_regenerated', 'setting', 'presshub_social_worker_secret', [ 'masked' => PressHub_Social_Logger::mask_secret( $secret ) ] );
        }
        require_once __DIR__ . '/class-connection-status.php';
        PressHub_Connection_Status::forget( 'worker' );
        // The worker's last heartbeat was signed with the old secret.
        delete_option( 'presshub_social_worker_last_seen' );

        // The page swaps in the worker card and pill as they now are.
        $card = '';
        if ( class_exists( 'PressHub_Social_Settings_Render' ) || is_readable( __DIR__ . '/class-social-settings-render.php' ) ) {
            require_once __DIR__ . '/class-social-settings-render.php';
            ob_start();
            ( new PressHub_Social_Settings_Render() )->render_worker_status();
            $card = (string) ob_get_clean();
        }

        wp_send_json_success( [
            'secret'      => $secret,
            'masked'      => PressHub_Social_Logger::mask_secret( $secret ),
            'status_html' => PressHub_Connection_Status::render_pill( 'worker' ),
            'card_html'   => $card,
            'message' => __( 'New secret made. Copy it now into PRESSHUB_WORKER_SECRET in the worker’s .env file and restart the worker. It is not shown again.', 'presshub-ai-editor' ),
        ] );
    }

    /**
     * AJAX handler: generate a new export pull token (#513). Returns the
     * plaintext once with Cache-Control: no-store; only its SHA-256 hash is
     * stored. Audited without the value.
     * Capability: the Social capability.
     *
     * @return void
     */
    public static function handle_regenerate_export_pull_token(): void {
        check_ajax_referer( 'presshub_social_nonce', 'nonce' );

        if ( ! current_user_can( PressHub_Capabilities::social() ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        $token = 'ph_exp_' . bin2hex( random_bytes( 32 ) );
        PressHub_Social_Settings_Storage::store_export_pull_token_hash( hash( 'sha256', $token ) );
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'export_pull_token_regenerated', 'setting', 'presshub_social_export_pull_token', [] );
        }
        if ( function_exists( 'nocache_headers' ) ) {
            nocache_headers();
        }
        if ( ! function_exists( 'headers_sent' ) || ! headers_sent() ) {
            header( 'Cache-Control: no-store, no-cache, must-revalidate' );
        }

        wp_send_json_success( [
            'token'   => $token,
            'masked'  => '••••••••',
            'message' => __( 'New export pull token made. Copy it now; it is not shown again.', 'presshub-ai-editor' ),
        ] );
    }

    /**
     * AJAX handler: Test credentials or connection for a social platform or worker.
     * Capability: PressHub_Capabilities::social().
     *
     * @return void
     */
    public static function handle_test_connection(): void {
        check_ajax_referer( 'presshub_social_nonce', 'nonce' );

        if ( ! current_user_can( PressHub_Capabilities::social() ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        $platform = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : '';

        if ( empty( $platform ) ) {
            wp_send_json_error( [ 'message' => __( 'No platform specified for connection test.', 'presshub-ai-editor' ) ], 400 );
        }

        if ( 'worker' === $platform ) {
            $res = PressHub_Social_Worker_Client::check_health();
        } elseif ( 'youtube' === $platform && class_exists( 'PressHub_Social_YouTube' ) ) {
            // YouTube is tested against the API: the sign-in lives here, not on the worker.
            $res = PressHub_Social_YouTube::test_connection();
        } else {
            $engine = class_exists( 'PressHub_Social_Settings_Storage' ) && method_exists( 'PressHub_Social_Settings_Storage', 'get_platform_engine' )
                ? PressHub_Social_Settings_Storage::get_platform_engine( $platform )
                : 'api';

            if ( 'automation' === $engine ) {
                $res = PressHub_Social_Worker_Client::verify_session( $platform );
            } else {
                $res = PressHub_Social_Meta_API_Client::test_connection( $platform );
            }
        }

        // #247: the result is the status Connections shows until the next test.
        require_once dirname( __DIR__ ) . '/includes/class-connection-status.php';
        $check_id = 'worker' === $platform ? 'worker' : 'social:' . $platform;
        if ( is_wp_error( $res ) ) {
            PressHub_Connection_Status::record( $check_id, false, $res->get_error_message() );
            wp_send_json_error( [ 'message' => $res->get_error_message(), 'status' => PressHub_Connection_Status::render_pill( $check_id ) ], 400 );
        }
        $ok = ! isset( $res['success'] ) || ! empty( $res['success'] );
        if ( isset( $res['status'] ) && is_string( $res['status'] ) && in_array( $res['status'], [ 'error', 'offline', 'failed' ], true ) ) {
            $ok = false;
        }
        PressHub_Connection_Status::record( $check_id, $ok, (string) ( $res['message'] ?? '' ), (int) ( $res['expires_at'] ?? 0 ) );
        $res['status_html'] = PressHub_Connection_Status::render_pill( $check_id );

        wp_send_json_success( $res );
    }

    /**
     * AJAX handler: Retry a failed or cancelled queue job.
     * Capability: PressHub_Capabilities::social().
     *
     * @return void
     */
    public static function handle_retry_job(): void {
        check_ajax_referer( 'presshub_social_nonce', 'nonce' );

        if ( ! current_user_can( PressHub_Capabilities::social() ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        $job_id       = isset( $_POST['job_id'] ) ? (int) $_POST['job_id'] : 0;
        $dispatch_now = ! empty( $_POST['dispatch_now'] );

        if ( $job_id <= 0 ) {
            wp_send_json_error( [ 'message' => __( 'Invalid job ID.', 'presshub-ai-editor' ) ], 400 );
        }

        $existing = PressHub_Social_Queue::get_job( $job_id );
        if ( is_array( $existing ) && 'youtube' === ( $existing['platform'] ?? '' ) && class_exists( 'PressHub_Social_YouTube' ) && ! PressHub_Social_YouTube::can_retry( $existing ) ) {
            wp_send_json_error( [ 'message' => 'published' === ( $existing['status'] ?? '' )
                ? __( 'This video is already on YouTube. Retrying would upload it a second time. Delete it on YouTube first and use Re-post.', 'presshub-ai-editor' )
                : __( 'This YouTube job is still uploading. Retry is offered once it has been stuck for 3 hours.', 'presshub-ai-editor' ) ], 409 );
        }

        $success = PressHub_Social_Queue::retry_job( $job_id );
        if ( ! $success ) {
            wp_send_json_error( [ 'message' => __( 'Could not reset job in queue.', 'presshub-ai-editor' ) ], 400 );
        }

        if ( $dispatch_now ) {
            $dispatch_result = PressHub_Social_Dispatcher::dispatch_job( $job_id );
            if ( is_wp_error( $dispatch_result ) ) {
                if ( 'pull_mode_queued' === $dispatch_result->get_error_code() ) {
                    wp_send_json_success( [
                        'message' => __( 'Job retried and queued for local worker.', 'presshub-ai-editor' ),
                        'job_id'  => $job_id,
                    ] );
                }
                if ( in_array( $dispatch_result->get_error_code(), [ PressHub_Social_Meta_API_Client::INSTAGRAM_PENDING_CODE, 'social_post_images_pending' ], true ) ) {
                    wp_send_json_success( [
                        'message' => $dispatch_result->get_error_message(),
                        'job_id'  => $job_id,
                    ] );
                }
                wp_send_json_error( [
                    'message' => sprintf( /* translators: %s: error message. */ __( 'Job retried but dispatch failed: %s', 'presshub-ai-editor' ), $dispatch_result->get_error_message() ),
                    'job_id'  => $job_id,
                ], 400 );
            }
            wp_send_json_success( [
                'message' => __( 'Job retried and dispatched successfully.', 'presshub-ai-editor' ),
                'job_id'  => $job_id,
            ] );
        }

        wp_send_json_success( [
            'message' => __( 'Job rescheduled for processing.', 'presshub-ai-editor' ),
            'job_id'  => $job_id,
        ] );
    }

    /**
     * AJAX handler: Cancel a pending job.
     * Capability: PressHub_Capabilities::social().
     *
     * @return void
     */
    public static function handle_cancel_job(): void {
        check_ajax_referer( 'presshub_social_nonce', 'nonce' );

        if ( ! current_user_can( PressHub_Capabilities::social() ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        $job_id = isset( $_POST['job_id'] ) ? (int) $_POST['job_id'] : 0;
        if ( $job_id <= 0 ) {
            wp_send_json_error( [ 'message' => __( 'Invalid job ID.', 'presshub-ai-editor' ) ], 400 );
        }

        $success = PressHub_Social_Queue::cancel_job( $job_id );
        if ( ! $success ) {
            wp_send_json_error( [ 'message' => __( 'Could not cancel job.', 'presshub-ai-editor' ) ], 400 );
        }

        wp_send_json_success( [
            'message' => __( 'Job cancelled.', 'presshub-ai-editor' ),
            'job_id'  => $job_id,
        ] );
    }

    /**
     * AJAX handler: Dispatch a specific job or all due jobs immediately.
     * Capability: PressHub_Capabilities::social().
     *
     * @return void
     */
    public static function handle_dispatch_now(): void {
        check_ajax_referer( 'presshub_social_nonce', 'nonce' );

        if ( ! current_user_can( PressHub_Capabilities::social() ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        $job_id = isset( $_POST['job_id'] ) ? (int) $_POST['job_id'] : 0;

        if ( $job_id > 0 ) {
            $result = PressHub_Social_Dispatcher::dispatch_job( $job_id );
            if ( is_wp_error( $result ) ) {
                if ( 'pull_mode_queued' === $result->get_error_code() ) {
                    wp_send_json_success( [
                        'message' => __( 'Job is queued in Pull Mode and will be picked up by your local worker.', 'presshub-ai-editor' ),
                        'job_id'  => $job_id,
                    ] );
                }
                if ( in_array( $result->get_error_code(), [ PressHub_Social_Meta_API_Client::INSTAGRAM_PENDING_CODE, 'social_post_images_pending' ], true ) ) {
                    wp_send_json_success( [
                        'message' => $result->get_error_message(),
                        'job_id'  => $job_id,
                    ] );
                }
                wp_send_json_error( [ 'message' => $result->get_error_message(), 'job_id' => $job_id ], 400 );
            }
            wp_send_json_success( [
                'message' => __( 'Job dispatched successfully.', 'presshub-ai-editor' ),
                'job_id'  => $job_id,
            ] );
        } else {
            $summary = PressHub_Social_Dispatcher::process_due_queue();
            wp_send_json_success( [
                'message' => sprintf( /* translators: 1: number of jobs processed, 2: number of successes, 3: number of failures. */ __( 'Processed %1$d due job(s): %2$d succeeded, %3$d failed.', 'presshub-ai-editor' ), $summary['total_due'], $summary['succeeded'], $summary['failed'] ),
                'summary' => $summary,
            ] );
        }
    }

    /**
     * AJAX handler: Regenerate social media copy for an existing queue job using AI prompts.
     * Capability: PressHub_Capabilities::social() (Social Queue page only, #235).
     *
     * @return void
     */
    public static function handle_regenerate_job_copy(): void {
        check_ajax_referer( 'presshub_social_nonce', 'nonce' );

        if ( ! current_user_can( PressHub_Capabilities::social() ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        $job_id = isset( $_POST['job_id'] ) ? (int) $_POST['job_id'] : 0;
        if ( $job_id <= 0 ) {
            wp_send_json_error( [ 'message' => __( 'Invalid job ID.', 'presshub-ai-editor' ) ], 400 );
        }

        $job = PressHub_Social_Queue::get_job( $job_id );
        if ( ! $job ) {
            wp_send_json_error( [ 'message' => __( 'Job not found in queue.', 'presshub-ai-editor' ) ], 404 );
        }

        $post_id  = (int) ( $job['post_id'] ?? 0 );
        $platform = sanitize_key( (string) ( $job['platform'] ?? '' ) );

        if ( $post_id <= 0 || empty( $platform ) ) {
            wp_send_json_error( [ 'message' => __( 'Job is missing post ID or platform.', 'presshub-ai-editor' ) ], 400 );
        }

        // A TikTok short's copy belongs to its story: regenerating it means going back to
        // the short's generated caption, never the copywriter's full-post copy.
        if ( class_exists( 'PressHub_Social_TikTok_Shorts' ) && PressHub_Social_TikTok_Shorts::is_short_job( $job ) ) {
            $caption = PressHub_Social_TikTok_Shorts::generated_caption( $job );
            if ( '' === $caption ) {
                wp_send_json_error( [ 'message' => __( 'This TikTok short is still being prepared; its caption is written with its script.', 'presshub-ai-editor' ) ], 400 );
            }
            PressHub_Social_Queue::update_job_copy( $job_id, $caption );
            wp_send_json_success( [
                'message'  => __( 'TikTok short caption restored.', 'presshub-ai-editor' ),
                'job_id'   => $job_id,
                'post_id'  => $post_id,
                'platform' => $platform,
                'new_copy' => $caption,
                'preview'  => wp_trim_words( $caption, 15 ),
            ] );
        }

        // An English or Turkish episode's description is its translation's, never the
        // Greek copywriter's.
        if ( class_exists( 'PressHub_Social_YouTube' ) && '' !== PressHub_Social_YouTube::episode_language( $job ) && class_exists( 'PressHub_AI_Podcast_Translations' ) ) {
            $entry   = PressHub_AI_Podcast_Translations::get_entry( $post_id, PressHub_Social_YouTube::episode_language( $job ) );
            $caption = trim( (string) ( $entry['description'] ?? '' ) );
            if ( '' === $caption ) {
                $caption = trim( (string) ( $entry['title'] ?? '' ) );
            }
            if ( '' === $caption ) {
                wp_send_json_error( [ 'message' => __( 'This episode\'s translation has no description.', 'presshub-ai-editor' ) ], 400 );
            }
            PressHub_Social_Queue::update_job_copy( $job_id, $caption );
            wp_send_json_success( [
                'message'  => __( 'Translated episode description restored.', 'presshub-ai-editor' ),
                'job_id'   => $job_id,
                'post_id'  => $post_id,
                'platform' => $platform,
                'new_copy' => $caption,
                'preview'  => wp_trim_words( $caption, 15 ),
            ] );
        }

        if ( ! class_exists( 'PressHub_Social_AI_Copywriter' ) ) {
            wp_send_json_error( [ 'message' => __( 'AI Copywriter module is unavailable.', 'presshub-ai-editor' ) ], 500 );
        }

        $new_copy = PressHub_Social_AI_Copywriter::generate_for_post( $post_id, $platform, true );
        if ( is_wp_error( $new_copy ) ) {
            wp_send_json_error( [ 'message' => $new_copy->get_error_message() ], 400 );
        }

        $new_copy_str = trim( (string) $new_copy );
        if ( '' === $new_copy_str ) {
            wp_send_json_error( [ 'message' => __( 'Generated copy was empty.', 'presshub-ai-editor' ) ], 400 );
        }

        // Update the queue record's copy
        PressHub_Social_Queue::update_job_copy( $job_id, $new_copy_str );

        // Also sync postmeta for consistency
        update_post_meta( $post_id, '_presshub_social_copy_' . $platform, $new_copy_str );

        wp_send_json_success( [
            'message'  => sprintf( /* translators: %s: platform. */ __( 'AI copy regenerated for %s.', 'presshub-ai-editor' ), ucfirst( $platform ) ),
            'job_id'   => $job_id,
            'post_id'  => $post_id,
            'platform' => $platform,
            'new_copy' => $new_copy_str,
            'preview'  => wp_trim_words( $new_copy_str, 15 ),
        ] );
    }

    /**
     * AJAX handler: Update the copy of an existing queue job.
     * Capability: PressHub_Capabilities::social() (Social Queue page only, #235).
     *
     * @return void
     */
    public static function handle_update_job_copy(): void {
        check_ajax_referer( 'presshub_social_nonce', 'nonce' );

        if ( ! current_user_can( PressHub_Capabilities::social() ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        $job_id    = isset( $_POST['job_id'] ) ? (int) $_POST['job_id'] : 0;
        $post_copy = isset( $_POST['post_copy'] ) ? sanitize_textarea_field( wp_unslash( $_POST['post_copy'] ) ) : '';

        if ( $job_id <= 0 ) {
            wp_send_json_error( [ 'message' => __( 'Invalid job ID.', 'presshub-ai-editor' ) ], 400 );
        }

        if ( '' === trim( $post_copy ) ) {
            wp_send_json_error( [ 'message' => __( 'Post copy cannot be empty.', 'presshub-ai-editor' ) ], 400 );
        }

        $job = PressHub_Social_Queue::get_job( $job_id );
        if ( ! $job ) {
            wp_send_json_error( [ 'message' => __( 'Job not found.', 'presshub-ai-editor' ) ], 404 );
        }

        $updated = PressHub_Social_Queue::update_job_copy( $job_id, $post_copy );
        if ( ! $updated ) {
            wp_send_json_error( [ 'message' => __( 'Could not update post copy.', 'presshub-ai-editor' ) ], 400 );
        }

        // A TikTok short's caption is its own; it is not the post's TikTok copy.
        $is_short = class_exists( 'PressHub_Social_TikTok_Shorts' ) && PressHub_Social_TikTok_Shorts::is_short_job( $job );
        // Nor is an English or Turkish episode's description the post's (Greek) YouTube copy.
        $is_lang = class_exists( 'PressHub_Social_YouTube' ) && '' !== PressHub_Social_YouTube::episode_language( $job );
        if ( ! $is_short && ! $is_lang && ! empty( $job['post_id'] ) && ! empty( $job['platform'] ) ) {
            update_post_meta( (int) $job['post_id'], '_presshub_social_copy_' . sanitize_key( $job['platform'] ), $post_copy );
        }

        wp_send_json_success( [
            'message'   => __( 'Job copy updated successfully.', 'presshub-ai-editor' ),
            'job_id'    => $job_id,
            'post_copy' => $post_copy,
            'preview'   => wp_trim_words( $post_copy, 15 ),
        ] );
    }

    /**
     * AJAX handler: Create a new queue job from an existing job with modified copy and dispatch it.
     * Leaves the original job completely untouched.
     * Capability: PressHub_Capabilities::social() (Social Queue page only, #235).
     *
     * @return void
     */
    public static function handle_repost_job(): void {
        check_ajax_referer( 'presshub_social_nonce', 'nonce' );

        if ( ! current_user_can( PressHub_Capabilities::social() ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        $source_job_id = isset( $_POST['job_id'] ) ? (int) $_POST['job_id'] : 0;
        $custom_copy   = isset( $_POST['post_copy'] ) ? sanitize_textarea_field( wp_unslash( $_POST['post_copy'] ) ) : '';
        $dispatch_now  = ! isset( $_POST['dispatch_now'] ) || ! empty( $_POST['dispatch_now'] );

        if ( $source_job_id <= 0 ) {
            wp_send_json_error( [ 'message' => __( 'Invalid source job ID.', 'presshub-ai-editor' ) ], 400 );
        }

        $new_job_id = PressHub_Social_Queue::repost_as_new_job( $source_job_id, $custom_copy );
        if ( is_wp_error( $new_job_id ) ) {
            wp_send_json_error( [ 'message' => $new_job_id->get_error_message() ], 400 );
        }

        $dispatch_message = '';
        if ( $dispatch_now ) {
            $dispatch_result = PressHub_Social_Dispatcher::dispatch_job( $new_job_id, false );
            if ( is_wp_error( $dispatch_result ) ) {
                $dispatch_message = sprintf( /* translators: %s: error message. */ __( ' (Warning: dispatch encountered: %s)', 'presshub-ai-editor' ), $dispatch_result->get_error_message() );
            }
        }

        wp_send_json_success( [
            'message'    => sprintf( /* translators: 1: new job ID, 2: dispatch message. */ __( 'New social post #%1$d created and queued.%2$s', 'presshub-ai-editor' ), $new_job_id, $dispatch_message ),
            'new_job_id' => $new_job_id,
            'source_id'  => $source_job_id,
        ] );
    }
}
