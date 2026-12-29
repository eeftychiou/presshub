<?php
/**
 * REST API Controller for PressHub Social Local Worker (Pull Mode).
 *
 * Provides endpoints for worker heartbeats, job polling/claiming, and execution completion.
 *
 * @package PressHub_Social_AutoPost
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-social-settings-storage.php';
require_once __DIR__ . '/class-social-queue.php';

class PressHub_Social_REST_Controller {

    /**
     * REST API Route Namespace.
     */
    public const REST_NAMESPACE = 'presshub-social/v1';

    /**
     * Register REST API routes.
     *
     * @return void
     */
    public static function register_routes(): void {
        register_rest_route(
            self::REST_NAMESPACE,
            '/worker/heartbeat',
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'handle_heartbeat' ],
                'permission_callback' => [ __CLASS__, 'verify_worker_secret' ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/worker/claim',
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'handle_claim' ],
                'permission_callback' => [ __CLASS__, 'verify_worker_secret' ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/worker/youtube/token',
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'handle_youtube_token' ],
                'permission_callback' => [ __CLASS__, 'verify_worker_secret' ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/worker/facebook/token',
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'handle_facebook_token' ],
                'permission_callback' => [ __CLASS__, 'verify_worker_secret' ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/worker/complete',
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'handle_complete' ],
                'permission_callback' => [ __CLASS__, 'verify_worker_secret' ],
            ]
        );
    }

    /**
     * Permission callback: Verify worker shared secret token.
     *
     * @param WP_REST_Request|array $request
     * @return bool|WP_Error
     */
    public static function verify_worker_secret( $request ): bool|WP_Error {
        $expected = PressHub_Social_Settings_Storage::get_worker_secret();
        if ( '' === trim( $expected ) ) {
            return new WP_Error(
                'missing_worker_secret',
                __( 'Worker secret is not configured in WordPress settings.', 'presshub-ai-editor' ),
                [ 'status' => 401 ]
            );
        }

        $provided = self::extract_secret( $request );

        if ( '' === $provided || ! hash_equals( $expected, $provided ) ) {
            return new WP_Error(
                'invalid_worker_secret',
                __( 'Invalid worker secret.', 'presshub-ai-editor' ),
                [ 'status' => 403 ]
            );
        }

        return true;
    }

    /**
     * Extract secret token from request headers or environment.
     *
     * @param WP_REST_Request|array $request
     * @return string
     */
    protected static function extract_secret( $request ): string {
        $provided = '';

        if ( is_object( $request ) && method_exists( $request, 'get_header' ) ) {
            $provided = (string) (
                $request->get_header( 'x-presshub-secret' )
                ?: $request->get_header( 'x_presshub_secret' )
                ?: $request->get_header( 'x-worker-secret' )
                ?: $request->get_header( 'x_worker_secret' )
                ?: ''
            );

            if ( '' === $provided ) {
                $auth = (string) $request->get_header( 'authorization' );
                if ( preg_match( '/Bearer\s+(.+)$/i', $auth, $matches ) ) {
                    $provided = trim( $matches[1] );
                }
            }
        } elseif ( is_array( $request ) ) {
            $headers = $request['headers'] ?? [];
            if ( is_array( $headers ) ) {
                $provided = (string) (
                    $headers['x-presshub-secret']
                    ?? $headers['X-PressHub-Secret']
                    ?? $headers['x_presshub_secret']
                    ?? $headers['x-worker-secret']
                    ?? $headers['X-Worker-Secret']
                    ?? $headers['x_worker_secret']
                    ?? ''
                );
                if ( '' === $provided && ! empty( $headers['authorization'] ) ) {
                    if ( preg_match( '/Bearer\s+(.+)$/i', (string) $headers['authorization'], $matches ) ) {
                        $provided = trim( $matches[1] );
                    }
                } elseif ( '' === $provided && ! empty( $headers['Authorization'] ) ) {
                    if ( preg_match( '/Bearer\s+(.+)$/i', (string) $headers['Authorization'], $matches ) ) {
                        $provided = trim( $matches[1] );
                    }
                }
            }

            if ( '' === $provided ) {
                $provided = (string) (
                    $request['x-presshub-secret']
                    ?? $request['X-PressHub-Secret']
                    ?? $request['x-worker-secret']
                    ?? $request['X-Worker-Secret']
                    ?? ''
                );
            }
        }

        // Server header fallback
        if ( '' === $provided ) {
            if ( ! empty( $_SERVER['HTTP_X_PRESSHUB_SECRET'] ) ) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- shared secret compared with hash_equals(); sanitising would alter it.
                $provided = (string) wp_unslash( $_SERVER['HTTP_X_PRESSHUB_SECRET'] );
            } elseif ( ! empty( $_SERVER['HTTP_X_WORKER_SECRET'] ) ) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- shared secret compared with hash_equals(); sanitising would alter it.
                $provided = (string) wp_unslash( $_SERVER['HTTP_X_WORKER_SECRET'] );
            } elseif ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- bearer token is matched by regex and compared with hash_equals().
                if ( preg_match( '/Bearer\s+(.+)$/i', (string) wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ), $matches ) ) {
                    $provided = trim( $matches[1] );
                }
            }
        }

        return trim( $provided );
    }

    /**
     * Safely read a parameter from a request object or array.
     *
     * @param WP_REST_Request|array $request
     * @param string                $key
     * @param mixed                 $default
     * @return mixed
     */
    protected static function get_param( $request, string $key, $default = null ) {
        if ( is_object( $request ) ) {
            if ( method_exists( $request, 'get_param' ) ) {
                $val = $request->get_param( $key );
                if ( null !== $val ) {
                    return $val;
                }
            }
            if ( method_exists( $request, 'get_json_params' ) ) {
                $json = $request->get_json_params();
                if ( is_array( $json ) && isset( $json[ $key ] ) ) {
                    return $json[ $key ];
                }
            }
        }
        if ( is_array( $request ) ) {
            return $request[ $key ] ?? $default;
        }
        return $default;
    }

    /**
     * Update worker presence (last_seen and optional platform sessions).
     *
     * @param WP_REST_Request|array $request
     * @return void
     */
    protected static function update_worker_presence( $request ): void {
        update_option( 'presshub_social_worker_last_seen', time() );

        $sessions = self::get_param( $request, 'sessions' );
        if ( is_array( $sessions ) ) {
            $sanitized = [];
            foreach ( $sessions as $platform => $active ) {
                $platform_key = sanitize_key( (string) $platform );
                if ( in_array( $platform_key, PressHub_Social_Settings_Storage::PLATFORMS, true ) ) {
                    $sanitized[ $platform_key ] = (bool) $active;
                }
            }
            update_option( 'presshub_social_worker_sessions', $sanitized );
        }

        $capabilities = self::get_param( $request, 'capabilities' );
        if ( is_array( $capabilities ) && class_exists( 'PressHub_AI_Social_Monitor' ) && method_exists( 'PressHub_AI_Social_Monitor', 'note_research_worker_capabilities' ) ) {
            PressHub_AI_Social_Monitor::note_research_worker_capabilities( $capabilities );
        }
    }

    /**
     * Handle POST /presshub-social/v1/worker/heartbeat
     *
     * @param WP_REST_Request|array $request
     * @return array
     */
    public static function handle_heartbeat( $request ): array {
        self::update_worker_presence( $request );

        return [
            'ok'          => true,
            'mode'        => PressHub_Social_Settings_Storage::get_worker_mode(),
            'server_time' => gmdate( 'c' ),
        ];
    }

    /**
     * Handle POST /presshub-social/v1/worker/claim
     *
     * @param WP_REST_Request|array $request
     * @return array
     */
    public static function handle_claim( $request ): array {
        self::update_worker_presence( $request );

        $limit_param = self::get_param( $request, 'limit' );
        $limit       = ( $limit_param && (int) $limit_param > 0 )
            ? (int) $limit_param
            : PressHub_Social_Settings_Storage::get_batch_size();

        $sessions = self::get_param( $request, 'sessions' );
        $active_platforms = [];
        if ( is_array( $sessions ) ) {
            foreach ( $sessions as $p => $active ) {
                if ( ! empty( $active ) ) {
                    $active_platforms[] = sanitize_key( (string) $p );
                }
            }
        }

        // YouTube jobs go only to a worker that reported it can upload them, and only
        // while a channel is connected and the daily quota is not used up: otherwise they wait in the queue (Connections
        // shows why) instead of failing on the worker. An older worker that sends no
        // sessions (every platform) never gets them either.
        $youtube_ok = in_array( 'youtube', $active_platforms, true ) && class_exists( 'PressHub_Social_YouTube' ) && PressHub_Social_YouTube::is_connected() && 0 === PressHub_Social_YouTube::paused_until();
        if ( ! $youtube_ok && in_array( 'youtube', $active_platforms, true ) ) {
            $active_platforms = array_values( array_diff( $active_platforms, [ 'youtube' ] ) );
            if ( empty( $active_platforms ) ) {
                return [ 'ok' => true, 'jobs' => [] ];
            }
        } elseif ( empty( $active_platforms ) ) {
            // No list means every platform but YouTube. Filter in the query, so waiting
            // YouTube jobs at the front of the queue never crowd out the others.
            $active_platforms = PressHub_Social_Settings_Storage::ENGINE_PLATFORMS;
        }

        // Facebook Reels through the Graph API need no browser session, only a worker that
        // says it can upload them. Facebook link posts are API jobs then, so the only
        // Facebook jobs such a worker gets without a session are Reels.
        $capabilities  = self::get_param( $request, 'capabilities' );
        $reels_api     = is_array( $capabilities ) && in_array( 'facebook_reels_api', $capabilities, true )
            && class_exists( 'PressHub_Social_TikTok_Shorts' ) && PressHub_Social_TikTok_Shorts::facebook_reels_via_api();
        $fb_reels_only = false;
        // TikTok photo slides go only to a worker that can post them (1.10.0+): an older
        // worker would post them as a classic TikTok video. They wait in the queue.
        $slides_ok = is_array( $capabilities ) && class_exists( 'PressHub_Social_TikTok_Shorts' ) && in_array( PressHub_Social_TikTok_Shorts::SLIDES_CAPABILITY, $capabilities, true );
        // X video posts go only to a worker that renders shorts for X (1.12.0+): an older
        // worker would post an X short as a plain tweet. They wait in the queue.
        $x_video_ok = is_array( $capabilities ) && class_exists( 'PressHub_Social_TikTok_Shorts' ) && in_array( PressHub_Social_TikTok_Shorts::TWITTER_VIDEO_CAPABILITY, $capabilities, true );
        // Shorts in other languages go only to a worker that takes their end card line and
        // badge from the claim (1.14.0+): an older worker would end them in Greek. They wait.
        $languages_ok = is_array( $capabilities ) && class_exists( 'PressHub_Social_TikTok_Shorts' ) && in_array( PressHub_Social_TikTok_Shorts::LANGUAGES_CAPABILITY, $capabilities, true );
        if ( $reels_api && ! in_array( 'facebook', $active_platforms, true ) ) {
            $active_platforms[] = 'facebook';
            $fb_reels_only      = true;
        }

        // A TikTok short is claimed only once its script and audio are prepared in the
        // background, so this request never waits on an LLM or TTS call. Unprepared shorts
        // are passed over (their preparation is rescheduled) and the query looks past them,
        // so they never fill the batch and starve ready jobs queued behind them.
        $limit    = max( 1, $limit );
        $to_claim = [];
        $skipped  = [];
        for ( $round = 0; $round < 10 && count( $to_claim ) < $limit; $round++ ) {
            $batch = PressHub_Social_Queue::get_due_pending_jobs(
                $limit - count( $to_claim ),
                'automation',
                $active_platforms,
                array_merge( $skipped, array_map( fn( $j ) => (int) $j['id'], $to_claim ) )
            );
            if ( empty( $batch ) ) {
                break;
            }
            foreach ( $batch as $candidate ) {
                if ( $fb_reels_only && 'facebook' === ( $candidate['platform'] ?? '' ) && ! PressHub_Social_TikTok_Shorts::is_short_job( $candidate ) ) {
                    // A browser Facebook post, but this worker has no Facebook session.
                    $skipped[] = (int) $candidate['id'];
                    continue;
                }
                if ( ! $slides_ok && class_exists( 'PressHub_Social_TikTok_Shorts' ) && PressHub_Social_TikTok_Shorts::is_slides_job( $candidate ) ) {
                    if ( 'Waiting' !== substr( (string) ( $candidate['last_error'] ?? '' ), 0, 7 ) ) {
                        PressHub_Social_Queue::update_job( (int) $candidate['id'], [ 'last_error' => 'Waiting for a worker that can post TikTok photo slides (worker 1.10.0 or later).' ] );
                    }
                    $skipped[] = (int) $candidate['id'];
                    continue;
                }
                if ( ! $x_video_ok && 'twitter' === ( $candidate['platform'] ?? '' ) && class_exists( 'PressHub_Social_TikTok_Shorts' ) && PressHub_Social_TikTok_Shorts::is_short_job( $candidate ) ) {
                    if ( 'Waiting' !== substr( (string) ( $candidate['last_error'] ?? '' ), 0, 7 ) ) {
                        PressHub_Social_Queue::update_job( (int) $candidate['id'], [ 'last_error' => 'Waiting for a worker that can post videos to X (worker 1.12.0 or later).' ] );
                    }
                    $skipped[] = (int) $candidate['id'];
                    continue;
                }
                if ( ! $languages_ok && class_exists( 'PressHub_Social_TikTok_Shorts' ) && '' !== PressHub_Social_TikTok_Shorts::language_of( $candidate ) ) {
                    if ( 'Waiting' !== substr( (string) ( $candidate['last_error'] ?? '' ), 0, 7 ) ) {
                        PressHub_Social_Queue::update_job( (int) $candidate['id'], [ 'last_error' => 'Waiting for a worker that can post shorts in other languages (worker 1.14.0 or later).' ] );
                    }
                    $skipped[] = (int) $candidate['id'];
                    continue;
                }
                if ( 'youtube' === ( $candidate['platform'] ?? '' ) && ! $youtube_ok ) {
                    $skipped[] = (int) $candidate['id'];
                    continue;
                }
                // A podcast episode waits (for a while) for its shorts' story images, and
                // while it is longer than the channel may upload. It is moved later in the
                // queue with the reason as its note, without using an attempt.
                $hold = 'youtube' === ( $candidate['platform'] ?? '' ) ? PressHub_Social_YouTube::episode_hold( $candidate ) : null;
                if ( null !== $hold ) {
                    PressHub_Social_Queue::update_job( (int) $candidate['id'], [
                        'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + (int) $hold['delay'] ),
                        'last_error'   => (string) $hold['note'],
                    ] );
                    $skipped[] = (int) $candidate['id'];
                    continue;
                }
                // Social post gate: checked again against what went out since the job was
                // queued, before anything more is prepared for it; a stopped job is cancelled with the reason as its note.
                $gate_reason = PressHub_Social_Post_Gate::check_job( $candidate );
                if ( '' !== $gate_reason ) {
                    PressHub_Social_Post_Gate::block_job( (int) $candidate['id'], $gate_reason );
                    $skipped[] = (int) $candidate['id'];
                    continue;
                }
                if ( class_exists( 'PressHub_Social_TikTok_Shorts' ) && PressHub_Social_TikTok_Shorts::is_short_job( $candidate ) && ! PressHub_Social_TikTok_Shorts::is_ready( $candidate ) ) {
                    PressHub_Social_TikTok_Shorts::schedule_prepare( (int) ( $candidate['post_id'] ?? 0 ) );
                    $skipped[] = (int) $candidate['id'];
                    continue;
                }
                // An X video longer than X takes (the two-minute daily brief can be) is not
                // posted there; the X link post already went out.
                $too_long = class_exists( 'PressHub_Social_TikTok_Shorts' ) ? PressHub_Social_TikTok_Shorts::too_long_for_twitter( $candidate ) : '';
                if ( '' !== $too_long ) {
                    PressHub_Social_Queue::update_job( (int) $candidate['id'], [
                        'status'     => 'cancelled',
                        'last_error' => 'Not posted: ' . $too_long,
                    ] );
                    PressHub_Social_Logger::warning( sprintf( 'X video job #%d (post #%d) is not posted: %s Shorten the Daily Brief Script Length or raise the short voice speed.', (int) $candidate['id'], (int) ( $candidate['post_id'] ?? 0 ), $too_long ) );
                    $skipped[] = (int) $candidate['id'];
                    continue;
                }
                // A job waiting for its AI post images is claimed once they are ready.
                if ( class_exists( 'PressHub_Social_Post_Images' ) && ! PressHub_Social_Post_Images::ready_to_post( $candidate ) ) {
                    PressHub_Social_Post_Images::schedule_prepare( (int) ( $candidate['post_id'] ?? 0 ) );
                    $skipped[] = (int) $candidate['id'];
                    continue;
                }
                $to_claim[] = $candidate;
            }
        }
        $claimed_jobs = [];

        $site_name = function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : 'PressHub';
        if ( empty( $site_name ) ) {
            $site_name = 'PressHub';
        }

        $specs = [
            'instagram_card_width'   => PressHub_Social_Settings_Storage::get_instagram_card_width(),
            'instagram_card_height'  => PressHub_Social_Settings_Storage::get_instagram_card_height(),
            'tiktok_video_width'     => PressHub_Social_Settings_Storage::get_tiktok_video_width(),
            'tiktok_video_height'    => PressHub_Social_Settings_Storage::get_tiktok_video_height(),
            'tiktok_video_duration'  => PressHub_Social_Settings_Storage::get_tiktok_video_duration(),
        ];

        foreach ( $to_claim as $job ) {
            $job_id = (int) $job['id'];

            $is_short  = class_exists( 'PressHub_Social_TikTok_Shorts' ) && PressHub_Social_TikTok_Shorts::is_short_job( $job );
            $is_slides = $is_short && PressHub_Social_TikTok_Shorts::is_slides_job( $job );

            // Atomic: an overlapping claim that already took this job skips it.
            if ( ! PressHub_Social_Queue::claim_for_processing( $job_id ) ) {
                continue;
            }

            // Re-read the row: ready_to_post() may have just released it to the featured image.
            $job = PressHub_Social_Queue::get_job( $job_id ) ?? $job;

            // A held episode's "Waiting…" note no longer applies once it is handed out.
            if ( ( 'youtube' === ( $job['platform'] ?? '' ) || $is_slides || ( $is_short && 'twitter' === ( $job['platform'] ?? '' ) ) ) && str_starts_with( (string) ( $job['last_error'] ?? '' ), 'Waiting' ) ) {
                PressHub_Social_Queue::update_job( $job_id, [ 'last_error' => '' ] );
                $job['last_error'] = '';
            }

            // Every AI post image, for platforms that carry several (X, Facebook).
            if ( class_exists( 'PressHub_Social_Post_Images' ) ) {
                $media_urls = PressHub_Social_Post_Images::media_urls( $job );
                if ( ! empty( $media_urls ) ) {
                    $job['media_urls'] = $media_urls;
                }
            }

            $post_id    = (int) ( $job['post_id'] ?? 0 );

            // Never hand a job with an AI copy failure placeholder to the worker.
            // Attempt to regenerate copy on the spot; if that fails, mark the job failed.
            $raw_copy = (string) ( $job['post_copy'] ?? '' );
            if ( str_starts_with( ltrim( $raw_copy ), '[AI Copy Generation Failed:' ) ) {
                $platform_key = sanitize_key( (string) ( $job['platform'] ?? '' ) );
                if ( $post_id <= 0 || ! class_exists( 'PressHub_Social_AI_Copywriter' ) || ! method_exists( 'PressHub_Social_AI_Copywriter', 'generate_for_post' ) ) {
                    PressHub_Social_Queue::mark_failed( $job_id, 'Job has an AI copy generation failure placeholder and cannot be published.', [ 'error_code' => 'failed_copy_placeholder' ] );
                    continue;
                }
                $regenerated = PressHub_Social_AI_Copywriter::generate_for_post( $post_id, $platform_key );
                if ( is_wp_error( $regenerated ) ) {
                    PressHub_Social_Queue::mark_failed( $job_id, $regenerated->get_error_message(), [ 'error_code' => $regenerated->get_error_code() ] );
                    continue;
                }
                $regenerated_str = trim( (string) $regenerated );
                if ( '' === $regenerated_str || str_starts_with( ltrim( $regenerated_str ), '[AI Copy Generation Failed:' ) ) {
                    PressHub_Social_Queue::mark_failed( $job_id, 'Regenerated AI copy is empty or invalid.', [ 'error_code' => 'failed_copy_placeholder' ] );
                    continue;
                }
                $job['post_copy'] = $regenerated_str;
                PressHub_Social_Queue::update_job_copy( $job_id, $job['post_copy'] );
            }

            $post       = $post_id > 0 && function_exists( 'get_post' ) ? get_post( $post_id ) : null;
            $post_title = '';
            if ( $post ) {
                $post_title = is_object( $post ) ? ( $post->post_title ?? '' ) : ( $post['post_title'] ?? '' );
            }

            $post_url = $post_id > 0 && function_exists( 'get_permalink' ) ? (string) get_permalink( $post_id ) : '';
            if ( empty( $post_url ) && $post_id > 0 && function_exists( 'home_url' ) ) {
                $post_url = home_url( '/?p=' . $post_id );
            }

            // Resolve post thumbnail if media_url was not explicitly attached to queue record
            if ( empty( $job['media_url'] ) && $post_id > 0 && function_exists( 'has_post_thumbnail' ) && has_post_thumbnail( $post_id ) ) {
                $thumb_id  = get_post_thumbnail_id( $post_id );
                $thumb_url = wp_get_attachment_url( $thumb_id );
                if ( ! empty( $thumb_url ) ) {
                    $job['media_url']  = $thumb_url;
                    $job['media_type'] = 'image';
                }
            }

            // A TikTok short gets its own audio, caption and on-screen hook instead of the
            // full podcast.
            if ( $is_short ) {
                $short = PressHub_Social_TikTok_Shorts::attach_short( $job );
                if ( is_wp_error( $short ) ) {
                    PressHub_Social_Queue::mark_failed( $job_id, $short->get_error_message(), [ 'error_code' => $short->get_error_code() ] );
                    continue;
                }
                $job = $short;
            }

            // Resolve audio URL if post has podcast audio attached (never for photo slides)
            if ( ! $is_slides && empty( $job['audio_url'] ) && $post_id > 0 ) {
                if ( function_exists( 'get_post_meta' ) ) {
                    $audio_meta = get_post_meta( $post_id, '_presshub_audio_url', true );
                    if ( ! empty( $audio_meta ) ) {
                        $job['audio_url'] = esc_url_raw( (string) $audio_meta );
                    }
                }
                if ( empty( $job['audio_url'] ) && $post ) {
                    $content = is_object( $post ) ? ( $post->post_content ?? '' ) : ( $post['post_content'] ?? '' );
                    if ( ! empty( $content ) && preg_match( '/<audio[^>]+src=["\']([^"\']+)["\']/i', $content, $audio_matches ) ) {
                        $job['audio_url'] = esc_url_raw( $audio_matches[1] );
                    }
                }
            }

            // The TikTok job of a podcast episode (the whole audio) is rendered like the
            // YouTube episode, 9:16: the shorts' story images, one scene per topic, with
            // captions. Only for the podcast's own audio, whose timeline this is.
            if ( ! $is_short && 'tiktok' === ( $job['platform'] ?? '' ) && ! empty( $job['audio_url'] ) && $post_id > 0 && class_exists( 'PressHub_Social_YouTube' ) ) {
                $episode = PressHub_Social_YouTube::tiktok_episode_video( $post_id );
                if ( null !== $episode ) {
                    $job['tiktok_episode'] = $episode;
                    PressHub_Social_Logger::info( sprintf( 'TikTok episode job #%d (post #%d) is rendered 9:16 with %d story image(s) and %d timed turns.', $job_id, $post_id, count( (array) ( $episode['images'] ?? [] ) ), count( (array) ( $episode['segments'] ?? [] ) ) ), [ 'job_id' => $job_id, 'post_id' => $post_id ] );
                }
            }

            // Text-only TikTok articles get a Gemini TTS voice-over (Zero-Silent-Fallback:
            // if narration is enabled and fails, the job fails instead of posting a silent video).
            if ( ! $is_slides && 'tiktok' === ( $job['platform'] ?? '' ) && class_exists( 'PressHub_Social_TikTok_Narrator' ) ) {
                $narrated = PressHub_Social_TikTok_Narrator::attach_narration( $job );
                if ( is_wp_error( $narrated ) ) {
                    PressHub_Social_Queue::mark_failed( $job_id, $narrated->get_error_message(), [ 'error_code' => $narrated->get_error_code() ] );
                    continue;
                }
                $job = $narrated;
            }

            // A Facebook Reel says how to post it: through the Graph API (the worker asks for
            // a Page token right before it uploads) or with the browser session.
            if ( $is_short && 'facebook' === ( $job['platform'] ?? '' ) ) {
                $job['facebook_reel'] = [ 'mode' => $reels_api ? 'api' : 'browser' ];
            }

            // A YouTube video gets its title, description and upload settings. The
            // worker asks for an access token right before it uploads.
            if ( 'youtube' === ( $job['platform'] ?? '' ) && class_exists( 'PressHub_Social_YouTube' ) ) {
                $job['post_url'] = $post_url;
                $upload          = PressHub_Social_YouTube::attach_upload( $job );
                if ( is_wp_error( $upload ) ) {
                    PressHub_Social_Logger::error( $upload->get_error_message(), [ 'job_id' => $job_id, 'error_code' => $upload->get_error_code() ] );
                    PressHub_Social_Queue::mark_failed( $job_id, $upload->get_error_message(), [ 'error_code' => $upload->get_error_code() ] );
                    continue;
                }
                $job = $upload;
            }

            $job['post_title'] = $post_title;
            $job['post_url']   = $post_url;
            $job['site_name']  = $site_name;
            $job['specs']      = $specs;

            $claimed_jobs[] = $job;
        }

        return [
            'ok'   => true,
            'jobs' => $claimed_jobs,
        ];
    }

    /**
     * Handle POST /presshub-social/v1/worker/youtube/token
     *
     * A short-lived access token for the connected YouTube channel, asked for by the
     * worker right before an upload. The refresh token and client secret stay here.
     *
     * @param WP_REST_Request|array $request
     * @return array|WP_Error
     */
    public static function handle_youtube_token( $request ): array|WP_Error {
        self::update_worker_presence( $request );
        if ( ! class_exists( 'PressHub_Social_YouTube' ) ) {
            return new WP_Error( 'youtube_unavailable', 'PressHub_Social_YouTube is not loaded.', [ 'status' => 500 ] );
        }
        // refresh: YouTube refused the cached token, so get a new one from Google.
        $fresh = ! empty( self::get_param( $request, 'refresh', false ) );
        $token = PressHub_Social_YouTube::access_token( false, $fresh );
        if ( is_wp_error( $token ) ) {
            PressHub_Social_Logger::error( 'YouTube access token for the worker failed: ' . $token->get_error_message(), [ 'error_code' => $token->get_error_code() ] );
            return new WP_Error( $token->get_error_code(), $token->get_error_message(), [ 'status' => 409 ] );
        }
        return [
            'ok'           => true,
            'access_token' => $token['access_token'],
            'expires_at'   => $token['expires_at'],
            'expires_in'   => max( 0, $token['expires_at'] - time() ),
        ];
    }

    /**
     * Handle POST /presshub-social/v1/worker/facebook/token
     *
     * The Facebook Page's ID and a Page access token, asked for by the worker right
     * before it uploads a Reel through the Graph API.
     *
     * @param WP_REST_Request|array $request
     * @return array|WP_Error
     */
    public static function handle_facebook_token( $request ): array|WP_Error {
        self::update_worker_presence( $request );
        $page_id = PressHub_Social_Settings_Storage::get_meta_page_id();
        $token   = PressHub_Social_Settings_Storage::get_meta_access_token();
        if ( '' === $page_id || '' === $token ) {
            PressHub_Social_Logger::error( 'Facebook Page token for the worker failed: the Meta Page ID or access token is not set.' );
            return new WP_Error( 'facebook_not_configured', 'The Meta Page ID or access token is not set.', [ 'status' => 409 ] );
        }
        if ( ! class_exists( 'PressHub_Social_Meta_API_Client' ) ) {
            return new WP_Error( 'facebook_unavailable', 'PressHub_Social_Meta_API_Client is not loaded.', [ 'status' => 500 ] );
        }
        return [
            'ok'            => true,
            'page_id'       => $page_id,
            'access_token'  => PressHub_Social_Meta_API_Client::facebook_page_token( $page_id, $token ),
            'graph_version' => PressHub_Social_Meta_API_Client::GRAPH_API_VERSION,
        ];
    }

    /**
     * Handle POST /presshub-social/v1/worker/complete
     *
     * @param WP_REST_Request|array $request
     * @return array|WP_Error
     */
    public static function handle_complete( $request ): array|WP_Error {
        self::update_worker_presence( $request );

        $job_id            = (int) self::get_param( $request, 'job_id', 0 );
        $status            = sanitize_key( (string) self::get_param( $request, 'status', '' ) );
        $external_post_id  = (string) self::get_param( $request, 'external_post_id', '' );
        $external_post_url = (string) self::get_param( $request, 'external_post_url', '' );
        $error             = (string) self::get_param( $request, 'error', '' );
        $metadata          = (array) self::get_param( $request, 'metadata', [] );

        if ( $job_id <= 0 ) {
            return new WP_Error(
                'invalid_job_id',
                __( 'A valid positive job_id is required.', 'presshub-ai-editor' ),
                [ 'status' => 400 ]
            );
        }

        $job     = PressHub_Social_Queue::get_job( $job_id );
        $is_test = is_array( $job ) && class_exists( 'PressHub_Social_TikTok_Shorts' ) && PressHub_Social_TikTok_Shorts::is_test_job( $job );

        if ( 'test_rendered' === $status ) {
            if ( ! $is_test ) {
                return new WP_Error(
                    'not_a_test_render',
                    __( 'Only a TikTok short test render can be completed as test_rendered.', 'presshub-ai-editor' ),
                    [ 'status' => 400 ]
                );
            }
            PressHub_Social_Queue::mark_test_rendered( $job_id, sanitize_text_field( (string) ( $metadata['test_render_file'] ?? '' ) ) );
        } elseif ( 'published' === $status && $is_test ) {
            // A test render is never posted; a worker that posted it anyway is a bug.
            $status = 'failed';
            PressHub_Social_Queue::mark_failed( $job_id, 'A TikTok short test render was reported as published; test renders must not be posted.', $metadata );
        } elseif ( 'published' === $status ) {
            PressHub_Social_Queue::mark_published( $job_id, $external_post_id, $external_post_url, $metadata );
            if ( ! empty( $metadata['tiktok_slides_note'] ) ) {
                // The photo post went out without the sound picked for its mood.
                PressHub_Social_Logger::warning(
                    sprintf( 'TikTok photo slides (job #%d): %s', $job_id, sanitize_text_field( (string) $metadata['tiktok_slides_note'] ) ),
                    [ 'job_id' => $job_id, 'post_id' => (int) ( $job['post_id'] ?? 0 ) ]
                );
            }
            if ( 'youtube' === ( $job['platform'] ?? '' ) && ! empty( $metadata['youtube_episode_note'] ) ) {
                // The enhanced episode was published without something it should have had.
                PressHub_Social_Logger::warning(
                    sprintf( 'YouTube episode %s (job #%d): %s', $external_post_id, $job_id, sanitize_text_field( (string) $metadata['youtube_episode_note'] ) ),
                    [ 'job_id' => $job_id, 'post_id' => (int) ( $job['post_id'] ?? 0 ) ]
                );
            }
            if ( 'youtube' === ( $job['platform'] ?? '' ) && ! empty( $metadata['youtube_playlist_error'] ) ) {
                PressHub_Social_Logger::warning(
                    sprintf( 'YouTube video %s (job #%d) is uploaded but not in the podcast playlist: %s', $external_post_id, $job_id, sanitize_text_field( (string) $metadata['youtube_playlist_error'] ) ),
                    [ 'job_id' => $job_id, 'post_id' => (int) ( $job['post_id'] ?? 0 ) ]
                );
            }
        } elseif ( 'youtube' === ( $job['platform'] ?? '' ) && class_exists( 'PressHub_Social_YouTube' ) && in_array( (string) ( $metadata['youtube_error_reason'] ?? '' ), [ 'quota', 'auth' ], true ) ) {
            // Nothing was uploaded and the job itself is fine: it waits instead of failing,
            // and claims hand out no YouTube jobs until the quota resets or the channel is
            // connected again.
            $reason = '' !== $error ? $error : 'YouTube upload stopped.';
            if ( 'quota' === $metadata['youtube_error_reason'] ) {
                $until = PressHub_Social_YouTube::pause_for_quota( $reason );
                PressHub_Social_Queue::defer_job( $job_id, max( 60, $until - time() ), sprintf( 'Waiting for the daily YouTube quota (until %s UTC): %s', gmdate( 'Y-m-d H:i', $until ), $reason ) );
            } else {
                PressHub_Social_YouTube::require_reconnect( $reason );
                PressHub_Social_Queue::defer_job( $job_id, 0, 'Waiting for Connect YouTube (Settings → Connections): ' . $reason );
            }
            $status = 'deferred';
        } else {
            $status = 'failed';
            if ( 'youtube' === ( $job['platform'] ?? '' ) && 'refused' === (string) ( $metadata['youtube_error_reason'] ?? '' ) && is_array( $job ) ) {
                // YouTube refused the finished upload (too long, a bad file): the same
                // video would be refused again, so the job fails now instead of retrying.
                PressHub_Social_Queue::update_job( $job_id, [ 'attempts' => max( (int) ( $job['attempts'] ?? 0 ), (int) ( $job['max_attempts'] ?? 3 ) ) ] );
            }
            if ( is_array( $job ) && ! empty( $metadata['short_render_failed'] ) && class_exists( 'PressHub_Social_TikTok_Shorts' )
                && PressHub_Social_TikTok_Shorts::fallback_after_render_failure( $job, $error ) ) {
                // The article short could not be rendered on its last attempt: the job
                // is now the classic article post, pending again.
                $status = 'pending';
            } else {
                PressHub_Social_Queue::mark_failed( $job_id, '' !== $error ? $error : 'Worker reported failure', $metadata );
            }
        }

        return [
            'ok'     => true,
            'job_id' => $job_id,
            'status' => $status,
        ];
    }
}
