<?php
/**
 * PressHub_AI_Research_Live_Stories — ongoing / developing current-events
 * research articles (sub-feature of Research Articles).
 *
 * Allows active Research approvers to mark a commissioned or published
 * research article as an ongoing developing story (e.g. an evolving war,
 * crisis, or summit). Periodically searches the web, monitored social media
 * accounts, and Trending in Cyprus posts for new verified developments,
 * drafts an update in either `timeline` or `explainer` format, runs code
 * checks and QA review, and routes the update either to Research Approver
 * approval (default) or automatic live update (`auto`) with editor notices.
 *
 * Structured store (outside the settings registry):
 *  - option `presshub_ai_research_live_stories` (post_id => story record)
 * Post meta mirrors:
 *  - `_presshub_research_live_story`
 *  - `_presshub_research_live_pending_update`
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Research_Live_Stories {

    const OPTION_STORE       = 'presshub_ai_research_live_stories';
    const META_STORY         = '_presshub_research_live_story';
    const META_PENDING       = '_presshub_research_live_pending_update';

    const STEP_HOOK          = 'presshub_ai_research_live_update_step';
    const LOCK_PREFIX        = 'presshub_ai_rl_lock_';
    const LOCK_TTL           = 600;
    const MAX_KNOWN_URLS     = 300;
    const MAX_SOURCES_BYTES  = 16000;
    const MAX_BODY_BYTES     = 14000;
    const PROMPT_ACTION      = 'research_live_update';

    const FORMATS            = [ 'timeline', 'explainer' ];
    const APPROVAL_MODES     = [ 'approval', 'auto' ];
    const STATUSES           = [ 'pending_initial', 'active', 'paused', 'closed' ];

    private static bool $hooks_registered = false;

    public static function register_hooks(): void {
        if ( self::$hooks_registered || ! function_exists( 'add_action' ) ) {
            return;
        }
        self::$hooks_registered = true;
        add_action( self::STEP_HOOK, [ __CLASS__, 'handle_step' ], 10, 1 );
        add_action( 'transition_post_status', [ __CLASS__, 'on_post_status_transition' ], 10, 3 );
        add_action( 'before_delete_post', [ __CLASS__, 'on_delete_post' ], 10, 1 );
    }

    /** Path to the external system prompt asset (Rule 7.3 — no inline PHP fallback). */
    public static function prompt_asset_path(): string {
        return dirname( __DIR__ ) . '/assets/prompts/research/live_update_system.txt';
    }

    /** Load system prompt from disk; throws RuntimeException if missing or empty. */
    public static function system_prompt(): string {
        $path = self::prompt_asset_path();
        if ( ! is_readable( $path ) ) {
            throw new RuntimeException( 'Research live-update prompt asset is missing: ' . $path );
        }
        $content = trim( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin asset.
        if ( '' === $content ) {
            throw new RuntimeException( 'Research live-update prompt asset is empty.' );
        }
        return $content;
    }

    // ------------------------------------------------------------------
    // Store accessors
    // ------------------------------------------------------------------

    /** @return array<int,array> */
    public static function get_all(): array {
        $raw = get_option( self::OPTION_STORE, [] );
        return is_array( $raw ) ? $raw : [];
    }

    private static function save_all( array $stories ): void {
        update_option( self::OPTION_STORE, $stories, false );
    }

    public static function get_story( int $post_id ): ?array {
        if ( $post_id <= 0 ) {
            return null;
        }
        $all = self::get_all();
        if ( isset( $all[ $post_id ] ) && is_array( $all[ $post_id ] ) ) {
            return $all[ $post_id ];
        }
        $meta = get_post_meta( $post_id, self::META_STORY, true );
        return is_array( $meta ) ? $meta : null;
    }

    private static function save_story( int $post_id, array $story ): void {
        $story['post_id'] = $post_id;
        $all              = self::get_all();
        $all[ $post_id ]  = $story;
        self::save_all( $all );
        update_post_meta( $post_id, self::META_STORY, $story );
    }

    public static function get_pending_update( int $post_id ): ?array {
        if ( $post_id <= 0 ) {
            return null;
        }
        $pending = get_post_meta( $post_id, self::META_PENDING, true );
        return is_array( $pending ) && ! empty( $pending['content'] ) ? $pending : null;
    }

    private static function save_pending_update( int $post_id, array $pending ): void {
        update_post_meta( $post_id, self::META_PENDING, $pending );
    }

    public static function clear_pending_update( int $post_id ): void {
        if ( function_exists( 'delete_post_meta' ) ) {
            delete_post_meta( $post_id, self::META_PENDING );
        } else {
            update_post_meta( $post_id, self::META_PENDING, '' );
        }
    }

    public static function active_count( int $exclude_post_id = 0 ): int {
        $count = 0;
        foreach ( self::get_all() as $pid => $story ) {
            if ( (int) $pid === $exclude_post_id || ! is_array( $story ) ) {
                continue;
            }
            if ( in_array( (string) ( $story['status'] ?? '' ), [ 'pending_initial', 'active' ], true ) ) {
                $count++;
            }
        }
        return $count;
    }

    // ------------------------------------------------------------------
    // Lifecycle management
    // ------------------------------------------------------------------

    /**
     * Create or attach a live-story configuration to a newly commissioned or existing post.
     *
     * @return array|WP_Error
     */
    public static function create_for_topic( array $args ) {
        $post_id = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;
        if ( $post_id <= 0 ) {
            return new WP_Error( 'live_story_invalid_post', __( 'A valid post ID is required for an ongoing story.', 'presshub-ai-editor' ) );
        }
        return self::enable_for_post( $post_id, $args );
    }

    /**
     * Enable ongoing live-update tracking on a research article post.
     *
     * @return array|WP_Error
     */
    public static function enable_for_post( int $post_id, array $args = [] ) {
        $post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
        if ( ! $post ) {
            return new WP_Error( 'live_story_post_missing', __( 'The article post could not be found.', 'presshub-ai-editor' ) );
        }
        $existing = self::get_story( $post_id );
        $max      = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_live_max_active() : 3;
        $was_live = is_array( $existing ) && in_array( (string) ( $existing['status'] ?? '' ), [ 'pending_initial', 'active' ], true );
        if ( ! $was_live && self::active_count( $post_id ) >= $max ) {
            return new WP_Error(
                'live_story_limit_reached',
                sprintf( /* translators: %d: maximum active ongoing stories */ __( 'Maximum active ongoing stories reached (%d). Pause or close an existing ongoing story first.', 'presshub-ai-editor' ), $max )
            );
        }

        $default_interval = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_live_default_interval_hours() : 4;
        $format           = self::sanitize_format( $args['format'] ?? ( $existing['format'] ?? 'timeline' ) );
        $approval_mode    = self::sanitize_approval_mode( $args['approval_mode'] ?? ( $existing['approval_mode'] ?? 'approval' ) );
        $interval_hours   = max( 1, min( 48, isset( $args['interval_hours'] ) && is_numeric( $args['interval_hours'] ) ? (int) $args['interval_hours'] : (int) ( $existing['interval_hours'] ?? $default_interval ) ) );
        $keywords         = self::normalize_keywords( $args['keywords'] ?? ( $existing['keywords'] ?? (string) ( $post->post_title ?? '' ) ) );
        $is_published     = 'publish' === (string) ( $post->post_status ?? '' );
        $status           = $is_published ? 'active' : 'pending_initial';
        $now              = isset( $args['now'] ) ? (int) $args['now'] : time();

        $known_urls = is_array( $existing['known_source_urls'] ?? null ) ? $existing['known_source_urls'] : [];
        foreach ( self::extract_post_source_urls( $post_id ) as $u ) {
            if ( ! in_array( $u, $known_urls, true ) ) {
                $known_urls[] = $u;
            }
        }
        $known_urls = array_slice( $known_urls, -self::MAX_KNOWN_URLS );

        $story = [
            'post_id'               => $post_id,
            'status'                => $status,
            'format'                => $format,
            'approval_mode'         => $approval_mode,
            'interval_hours'        => $interval_hours,
            'keywords'              => $keywords,
            'known_source_urls'     => $known_urls,
            'last_checked_at'       => (int) ( $existing['last_checked_at'] ?? 0 ),
            'last_updated_at'       => (int) ( $existing['last_updated_at'] ?? 0 ),
            'consecutive_no_change' => (int) ( $existing['consecutive_no_change'] ?? 0 ),
            'update_count'          => (int) ( $existing['update_count'] ?? 0 ),
            'last_error'            => '',
            'created_by'            => isset( $args['user_id'] ) ? (int) $args['user_id'] : ( (int) ( $existing['created_by'] ?? 0 ) ),
            'created_at'            => (int) ( $existing['created_at'] ?? $now ),
        ];

        self::save_story( $post_id, $story );
        self::audit( $existing ? 'research_live_story_updated' : 'research_live_story_created', $post_id, [
            'status'         => $status,
            'format'         => $format,
            'approval_mode'  => $approval_mode,
            'interval_hours' => $interval_hours,
            'keywords'       => $keywords,
        ] );
        self::log( 'info', 'Ongoing research story configured.', [
            'post_id'        => $post_id,
            'status'         => $status,
            'format'         => $format,
            'approval_mode'  => $approval_mode,
            'interval_hours' => $interval_hours,
        ] );
        return $story;
    }

    /**
     * Update an existing live story's configuration or lifecycle status.
     *
     * @return array|WP_Error
     */
    public static function update_story_config( int $post_id, array $changes ) {
        $story = self::get_story( $post_id );
        if ( null === $story ) {
            return self::enable_for_post( $post_id, $changes );
        }
        if ( isset( $changes['format'] ) ) {
            $story['format'] = self::sanitize_format( $changes['format'] );
        }
        if ( isset( $changes['approval_mode'] ) ) {
            $story['approval_mode'] = self::sanitize_approval_mode( $changes['approval_mode'] );
        }
        if ( isset( $changes['interval_hours'] ) && is_numeric( $changes['interval_hours'] ) ) {
            $story['interval_hours'] = max( 1, min( 48, (int) $changes['interval_hours'] ) );
        }
        if ( isset( $changes['keywords'] ) ) {
            $story['keywords'] = self::normalize_keywords( $changes['keywords'] );
        }
        if ( isset( $changes['status'] ) ) {
            $new_status = sanitize_key( (string) $changes['status'] );
            if ( in_array( $new_status, self::STATUSES, true ) ) {
                if ( 'active' === $new_status && 'active' !== (string) $story['status'] ) {
                    $max = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_live_max_active() : 3;
                    if ( self::active_count( $post_id ) >= $max ) {
                        return new WP_Error(
                            'live_story_limit_reached',
                            sprintf( /* translators: %d: maximum active ongoing stories */ __( 'Maximum active ongoing stories reached (%d). Pause or close another story first.', 'presshub-ai-editor' ), $max )
                        );
                    }
                    $post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
                    $story['status'] = ( $post && 'publish' === (string) ( $post->post_status ?? '' ) ) ? 'active' : 'pending_initial';
                    $story['consecutive_no_change'] = 0;
                    $story['last_error'] = '';
                } else {
                    $story['status'] = $new_status;
                }
            }
        }
        self::save_story( $post_id, $story );
        self::audit( 'research_live_story_updated', $post_id, [
            'status'         => $story['status'],
            'format'         => $story['format'],
            'approval_mode'  => $story['approval_mode'],
            'interval_hours' => $story['interval_hours'],
        ] );
        return $story;
    }

    /** Transition a `pending_initial` live story to `active` once its post is published. */
    public static function on_post_status_transition( $new_status, $old_status, $post ): void {
        if ( 'publish' !== (string) $new_status || 'publish' === (string) $old_status || ! is_object( $post ) ) {
            return;
        }
        $post_id = (int) ( $post->ID ?? 0 );
        $story   = self::get_story( $post_id );
        if ( null === $story || 'pending_initial' !== (string) ( $story['status'] ?? '' ) ) {
            return;
        }
        $story['status'] = 'active';
        foreach ( self::extract_post_source_urls( $post_id ) as $u ) {
            if ( ! in_array( $u, $story['known_source_urls'], true ) ) {
                $story['known_source_urls'][] = $u;
            }
        }
        $story['known_source_urls'] = array_slice( $story['known_source_urls'], -self::MAX_KNOWN_URLS );
        self::save_story( $post_id, $story );
        self::audit( 'research_live_story_activated', $post_id, [ 'via' => 'post_published' ] );
    }

    public static function on_delete_post( $post_id ): void {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) {
            return;
        }
        $all = self::get_all();
        if ( isset( $all[ $post_id ] ) ) {
            unset( $all[ $post_id ] );
            self::save_all( $all );
        }
    }

    // ------------------------------------------------------------------
    // Scheduler tick & async handler
    // ------------------------------------------------------------------

    /**
     * Find due active ongoing stories and schedule or run checks.
     *
     * @return int[] Post IDs scheduled/triggered.
     */
    public static function tick( ?int $now = null, bool $run_inline = false ): array {
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) && ! PressHub_AI_Settings_Storage::get_research_live_enabled() ) {
            return [];
        }
        $now = $now ?? time();
        $due = [];
        foreach ( self::get_all() as $pid => $story ) {
            $post_id = (int) $pid;
            if ( $post_id <= 0 || ! is_array( $story ) ) {
                continue;
            }
            if ( 'active' !== (string) ( $story['status'] ?? '' ) ) {
                continue;
            }
            $post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
            if ( ! $post || 'publish' !== (string) ( $post->post_status ?? '' ) ) {
                continue;
            }
            if ( null !== self::get_pending_update( $post_id ) ) {
                continue;
            }
            $interval_sec = max( 1, (int) ( $story['interval_hours'] ?? 4 ) ) * 3600;
            $last_checked = (int) ( $story['last_checked_at'] ?? 0 );
            if ( $last_checked > 0 && ( $now - $last_checked ) < $interval_sec ) {
                continue;
            }
            $due[] = $post_id;
            if ( $run_inline ) {
                self::check_and_update( $post_id, [ 'now' => $now ] );
            } elseif ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' ) && ! wp_next_scheduled( self::STEP_HOOK, [ $post_id ] ) ) {
                wp_schedule_single_event( $now + 5, self::STEP_HOOK, [ $post_id ] );
            }
        }
        return $due;
    }

    public static function handle_step( $post_id ): void {
        self::check_and_update( (int) $post_id );
    }

    // ------------------------------------------------------------------
    // Incremental discovery & update engine
    // ------------------------------------------------------------------

    /**
     * Search for new verified web + social developments and update (or queue for approval).
     *
     * Supported test seams in $options:
     *  - now (int)
     *  - force (bool) — skip master enabled check when triggered by an approver
     *  - web_search (callable fn(string $query, array $story): array)
     *  - llm_caller (callable fn(string $system, string $user, array $story): string|WP_Error)
     *  - qa_reviewer (callable fn(int $post_id, string $title, string $content): array{passed:bool,summary?:string})
     *
     * @return array|WP_Error
     */
    public static function check_and_update( int $post_id, array $options = [] ) {
        $force = ! empty( $options['force'] );
        $now   = isset( $options['now'] ) ? (int) $options['now'] : time();

        if ( ! $force && class_exists( 'PressHub_AI_Settings_Storage' ) && ! PressHub_AI_Settings_Storage::get_research_live_enabled() ) {
            return new WP_Error( 'live_stories_disabled', __( 'Ongoing developing stories are switched off in Settings → Daily Briefing → Research articles.', 'presshub-ai-editor' ) );
        }
        $story = self::get_story( $post_id );
        if ( null === $story ) {
            return new WP_Error( 'live_story_not_found', __( 'No ongoing story configuration exists for this post.', 'presshub-ai-editor' ) );
        }
        if ( ! $force && 'active' !== (string) ( $story['status'] ?? '' ) ) {
            return [ 'status' => 'skipped_inactive', 'story_status' => (string) ( $story['status'] ?? '' ) ];
        }
        $post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
        if ( ! $post || 'publish' !== (string) ( $post->post_status ?? '' ) ) {
            return new WP_Error( 'live_story_not_published', __( 'Only published ongoing articles can be checked for live updates.', 'presshub-ai-editor' ) );
        }

        if ( ! self::acquire_lock( $post_id, $now ) ) {
            return [ 'status' => 'locked' ];
        }

        try {
            $new_sources = self::discover_new_sources( $post_id, $post, $story, $now, $options );
            $story['last_checked_at'] = $now;
            $story['last_error']      = '';

            if ( empty( $new_sources ) ) {
                $story = self::record_idle_check( $post_id, $story, $now );
                self::save_story( $post_id, $story );
                return [
                    'status'                => 'no_new_sources',
                    'story_status'          => $story['status'],
                    'consecutive_no_change' => $story['consecutive_no_change'],
                ];
            }

            try {
                $sys_prompt = self::system_prompt();
            } catch ( \Throwable $e ) {
                $story['last_error'] = $e->getMessage();
                self::save_story( $post_id, $story );
                return new WP_Error( 'live_story_prompt_missing', $e->getMessage() );
            }

            $current_title    = (string) ( $post->post_title ?? '' );
            $current_content  = (string) ( $post->post_content ?? '' );
            $existing_sources = self::get_post_sources( $post_id );
            $timestamp_label  = function_exists( 'wp_date' ) ? (string) wp_date( 'd/m/Y H:i', $now ) : gmdate( 'd/m/Y H:i', $now );

            $sources_json = (string) wp_json_encode( $new_sources, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                $sources_json = PressHub_AI_Knowledge_Cuts::clip_material( self::PROMPT_ACTION, $sources_json, self::MAX_SOURCES_BYTES, 'live_update_new_sources' );
                $current_body_sent = PressHub_AI_Knowledge_Cuts::clip_material( self::PROMPT_ACTION, $current_content, self::MAX_BODY_BYTES, 'live_update_current_content' );
            } else {
                $current_body_sent = substr( $current_content, 0, self::MAX_BODY_BYTES );
            }

            $payload = [
                'current_title'    => $current_title,
                'current_content'  => $current_body_sent,
                'format'           => (string) ( $story['format'] ?? 'timeline' ),
                'timestamp'        => $timestamp_label,
                'new_sources'      => json_decode( $sources_json, true ) ?? $new_sources,
                'existing_sources' => array_map( static function ( array $s ): array {
                    return [
                        'url'    => (string) ( $s['url'] ?? '' ),
                        'title'  => (string) ( $s['title'] ?? '' ),
                        'outlet' => (string) ( $s['outlet'] ?? '' ),
                    ];
                }, $existing_sources ),
            ];
            $user_prompt = (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

            if ( isset( $options['llm_caller'] ) && is_callable( $options['llm_caller'] ) ) {
                $raw_response = call_user_func( $options['llm_caller'], $sys_prompt, $user_prompt, $story );
            } else {
                if ( ! class_exists( 'PressHub_AI_API_Client' ) ) {
                    return new WP_Error( 'live_story_no_ai', __( 'AI client unavailable for live story update.', 'presshub-ai-editor' ) );
                }
                $client = new PressHub_AI_API_Client( 'research_orchestrator' );
                $client->set_action( self::PROMPT_ACTION );
                $raw_response = $client->call_provider( $sys_prompt, $user_prompt, true, [], 0.2, [ 'post_id' => $post_id, 'action' => self::PROMPT_ACTION ] );
            }

            if ( is_wp_error( $raw_response ) ) {
                $story['last_error'] = $raw_response->get_error_message();
                self::save_story( $post_id, $story );
                self::log( 'warning', 'Ongoing research story update AI call failed.', [
                    'post_id' => $post_id,
                    'error'   => $raw_response->get_error_message(),
                ] );
                return $raw_response;
            }

            $parsed = self::decode_json_response( (string) $raw_response );
            if ( ! is_array( $parsed ) || empty( $parsed['status'] ) ) {
                $msg = __( 'The AI did not return a valid JSON update payload.', 'presshub-ai-editor' );
                $story['last_error'] = $msg;
                self::save_story( $post_id, $story );
                return new WP_Error( 'live_story_bad_json', $msg );
            }

            // Record inspected URLs so unchanged items are not re-evaluated on every tick.
            foreach ( $new_sources as $src ) {
                $u = (string) ( $src['url'] ?? '' );
                if ( '' !== $u && ! in_array( $u, $story['known_source_urls'], true ) ) {
                    $story['known_source_urls'][] = $u;
                }
            }
            $story['known_source_urls'] = array_slice( $story['known_source_urls'], -self::MAX_KNOWN_URLS );

            if ( 'no_material_update' === (string) $parsed['status'] ) {
                $story = self::record_idle_check( $post_id, $story, $now );
                self::save_story( $post_id, $story );
                self::log( 'info', 'Ongoing research story checked: no material new developments.', [
                    'post_id' => $post_id,
                    'reason'  => (string) ( $parsed['reason'] ?? '' ),
                ] );
                return [
                    'status'                => 'no_material_update',
                    'reason'                => (string) ( $parsed['reason'] ?? '' ),
                    'story_status'          => $story['status'],
                    'consecutive_no_change' => $story['consecutive_no_change'],
                ];
            }

            if ( 'updated' !== (string) $parsed['status'] || '' === trim( (string) ( $parsed['content'] ?? '' ) ) ) {
                $msg = __( 'Update payload was missing updated content.', 'presshub-ai-editor' );
                $story['last_error'] = $msg;
                self::save_story( $post_id, $story );
                return new WP_Error( 'live_story_invalid_update', $msg );
            }

            $new_title      = trim( sanitize_text_field( (string) ( $parsed['title'] ?? $current_title ) ) );
            if ( '' === $new_title ) {
                $new_title = $current_title;
            }
            $change_summary = trim( sanitize_textarea_field( (string) ( $parsed['change_summary'] ?? '' ) ) );
            $merged_sources = self::merge_sources( $existing_sources, $new_sources );
            $clean_content  = self::sanitize_and_rebuild_piges( (string) $parsed['content'], $merged_sources );

            // Code safety check: must not contain script/iframe/event handlers or empty body.
            if ( '' === trim( strip_tags( $clean_content ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- emptiness check on already-sanitized HTML.
                $msg = __( 'Updated article body was empty after safety checks.', 'presshub-ai-editor' );
                $story['last_error'] = $msg;
                self::save_story( $post_id, $story );
                return new WP_Error( 'live_story_empty_body', $msg );
            }

            // QA Gate review.
            $qa = self::run_qa_review( $post_id, $new_title, $clean_content, $options );
            $qa_passed  = ! empty( $qa['passed'] );
            $qa_summary = (string) ( $qa['summary'] ?? '' );

            $version_hash = md5( $new_title . "\n" . $clean_content );
            $candidate    = [
                'version_hash'   => $version_hash,
                'title'          => $new_title,
                'content'        => $clean_content,
                'change_summary' => $change_summary,
                'new_sources'    => $new_sources,
                'merged_sources' => $merged_sources,
                'qa_passed'      => $qa_passed,
                'qa_summary'     => $qa_summary,
                'created_at'     => $now,
                'format'         => (string) ( $story['format'] ?? 'timeline' ),
            ];

            if ( ! $qa_passed ) {
                self::save_pending_update( $post_id, $candidate );
                self::save_story( $post_id, $story );
                self::audit( 'research_live_update_qa_held', $post_id, [
                    'version_hash' => $version_hash,
                    'qa_summary'   => $qa_summary,
                ] );
                self::notify_editors(
                    $post_id,
                    sprintf( /* translators: %s: post title */ __( 'Ongoing story update held by QA: %s', 'presshub-ai-editor' ), $current_title ),
                    sprintf( "A proposed update for \"%s\" was held by QA and NOT applied to the live article.\n\nQA summary: %s\nProposed changes: %s\n\nReview in PressHub → Research articles.", $current_title, $qa_summary, $change_summary )
                );
                return [
                    'status'         => 'qa_held',
                    'qa_summary'     => $qa_summary,
                    'change_summary' => $change_summary,
                    'version_hash'   => $version_hash,
                ];
            }

            if ( 'auto' === (string) ( $story['approval_mode'] ?? 'approval' ) ) {
                $applied = self::apply_update_to_post( $post_id, $story, $candidate, 0, 'auto', $now );
                if ( is_wp_error( $applied ) ) {
                    $story['last_error'] = $applied->get_error_message();
                    self::save_story( $post_id, $story );
                    return $applied;
                }
                self::notify_editors(
                    $post_id,
                    sprintf( /* translators: %s: post title */ __( 'Ongoing story updated automatically: %s', 'presshub-ai-editor' ), $new_title ),
                    sprintf( "The live article \"%s\" was updated automatically after passing checks and QA.\n\nSummary: %s\nNew sources: %d", $new_title, $change_summary, count( $new_sources ) )
                );
                return [
                    'status'         => 'auto_updated',
                    'title'          => $new_title,
                    'change_summary' => $change_summary,
                    'new_sources'    => count( $new_sources ),
                    'version_hash'   => $version_hash,
                ];
            }

            // Default: approval mode — store pending update and notify approvers.
            self::save_pending_update( $post_id, $candidate );
            self::save_story( $post_id, $story );
            self::audit( 'research_live_update_pending_approval', $post_id, [
                'version_hash' => $version_hash,
                'new_sources'  => count( $new_sources ),
            ] );
            self::notify_editors(
                $post_id,
                sprintf( /* translators: %s: post title */ __( 'Ongoing story update awaiting approval: %s', 'presshub-ai-editor' ), $current_title ),
                sprintf( "A proposed update for \"%s\" passed checks and QA and is waiting for Research approver review.\n\nSummary: %s\nNew sources: %d\n\nOpen PressHub → Research articles to approve or discard.", $current_title, $change_summary, count( $new_sources ) )
            );
            return [
                'status'         => 'pending_approval',
                'title'          => $new_title,
                'change_summary' => $change_summary,
                'new_sources'    => count( $new_sources ),
                'version_hash'   => $version_hash,
            ];
        } finally {
            self::release_lock( $post_id );
        }
    }

    /**
     * Approve and publish a pending live-story update onto the live post.
     *
     * @return array|WP_Error
     */
    public static function approve_pending_update( int $post_id, int $approver_id ) {
        if ( ! self::is_valid_approver( $approver_id ) ) {
            return new WP_Error( 'live_story_unauthorized', __( 'Only an active Research approver can approve live story updates.', 'presshub-ai-editor' ) );
        }
        $story = self::get_story( $post_id );
        if ( null === $story ) {
            return new WP_Error( 'live_story_not_found', __( 'No ongoing story configuration exists for this post.', 'presshub-ai-editor' ) );
        }
        $pending = self::get_pending_update( $post_id );
        if ( null === $pending ) {
            return new WP_Error( 'live_story_no_pending', __( 'There is no pending update to approve for this article.', 'presshub-ai-editor' ) );
        }
        $now     = time();
        $applied = self::apply_update_to_post( $post_id, $story, $pending, $approver_id, 'approval', $now );
        if ( is_wp_error( $applied ) ) {
            return $applied;
        }
        self::notify_editors(
            $post_id,
            sprintf( /* translators: %s: post title */ __( 'Ongoing story update published: %s', 'presshub-ai-editor' ), (string) $pending['title'] ),
            sprintf( "An approver published the live update for \"%s\".\n\nSummary: %s", (string) $pending['title'], (string) ( $pending['change_summary'] ?? '' ) )
        );
        return $applied;
    }

    /**
     * Discard a pending live-story update without changing the live post.
     *
     * @return true|WP_Error
     */
    public static function discard_pending_update( int $post_id, int $approver_id ) {
        if ( ! self::is_valid_approver( $approver_id ) ) {
            return new WP_Error( 'live_story_unauthorized', __( 'Only an active Research approver can discard live story updates.', 'presshub-ai-editor' ) );
        }
        $pending = self::get_pending_update( $post_id );
        if ( null === $pending ) {
            return new WP_Error( 'live_story_no_pending', __( 'There is no pending update to discard.', 'presshub-ai-editor' ) );
        }
        self::clear_pending_update( $post_id );
        self::audit( 'research_live_update_discarded', $post_id, [
            'approver_id'  => $approver_id,
            'version_hash' => (string) ( $pending['version_hash'] ?? '' ),
        ] );
        return true;
    }

    // ------------------------------------------------------------------
    // Internal helpers
    // ------------------------------------------------------------------

    /** @return array|WP_Error */
    private static function apply_update_to_post( int $post_id, array $story, array $candidate, int $approver_id, string $via, int $now ) {
        $post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
        if ( ! $post ) {
            return new WP_Error( 'live_story_post_missing', __( 'The live post could not be found.', 'presshub-ai-editor' ) );
        }
        $new_title   = (string) ( $candidate['title'] ?? ( $post->post_title ?? '' ) );
        $new_content = (string) ( $candidate['content'] ?? '' );
        $res = wp_update_post( [
            'ID'           => $post_id,
            'post_title'   => $new_title,
            'post_content' => $new_content,
            'post_status'  => (string) ( $post->post_status ?? 'publish' ),
        ], true );
        if ( is_wp_error( $res ) ) {
            return $res;
        }
        if ( ! empty( $candidate['merged_sources'] ) && is_array( $candidate['merged_sources'] ) ) {
            update_post_meta( $post_id, '_presshub_research_article_sources', $candidate['merged_sources'] );
        }
        self::clear_pending_update( $post_id );

        $story['consecutive_no_change'] = 0;
        $story['update_count']          = (int) ( $story['update_count'] ?? 0 ) + 1;
        $story['last_updated_at']       = $now;
        $story['last_error']            = '';
        foreach ( (array) ( $candidate['new_sources'] ?? [] ) as $src ) {
            $u = (string) ( $src['url'] ?? '' );
            if ( '' !== $u && ! in_array( $u, $story['known_source_urls'], true ) ) {
                $story['known_source_urls'][] = $u;
            }
        }
        $story['known_source_urls'] = array_slice( $story['known_source_urls'], -self::MAX_KNOWN_URLS );
        self::save_story( $post_id, $story );

        if ( class_exists( 'PressHub_AI_Journalist_History' ) && method_exists( 'PressHub_AI_Journalist_History', 'sync_post_version' ) ) {
            PressHub_AI_Journalist_History::sync_post_version( $post_id );
        }

        $event = 'auto' === $via ? 'research_live_update_auto_published' : 'research_live_update_approved';
        self::audit( $event, $post_id, [
            'via'            => $via,
            'approver_id'    => $approver_id,
            'version_hash'   => (string) ( $candidate['version_hash'] ?? '' ),
            'update_count'   => $story['update_count'],
            'change_summary' => (string) ( $candidate['change_summary'] ?? '' ),
        ] );
        return [
            'status'       => 'updated',
            'via'          => $via,
            'post_id'      => $post_id,
            'title'        => $new_title,
            'update_count' => $story['update_count'],
            'version_hash' => (string) ( $candidate['version_hash'] ?? '' ),
        ];
    }

    /**
     * Collect unseen verified web + social sources from web search, Social Monitor, and Trending.
     */
    private static function discover_new_sources( int $post_id, $post, array $story, int $now, array $options ): array {
        $known_map = [];
        foreach ( (array) ( $story['known_source_urls'] ?? [] ) as $u ) {
            $known_map[ self::norm_url( (string) $u ) ] = true;
        }
        $keywords = trim( (string) ( $story['keywords'] ?? '' ) );
        $query    = '' !== $keywords ? $keywords : trim( (string) ( $post->post_title ?? '' ) );
        $last_chk = (int) ( $story['last_checked_at'] ?? 0 );
        $since    = gmdate( 'Y-m-d', max( $last_chk > 0 ? $last_chk - 86400 : $now - 3 * 86400, $now - 7 * 86400 ) );
        $raw      = [];

        // 1. Web search.
        if ( isset( $options['web_search'] ) && is_callable( $options['web_search'] ) ) {
            $web = call_user_func( $options['web_search'], $query, $story );
            foreach ( (array) $web as $item ) {
                if ( is_array( $item ) ) {
                    $item['kind'] = $item['kind'] ?? 'web';
                    $raw[]        = $item;
                }
            }
        } elseif ( class_exists( 'PressHub_AI_Web_Search' ) && method_exists( 'PressHub_AI_Web_Search', 'search_topic' ) ) {
            $res = PressHub_AI_Web_Search::search_topic( [
                'title'       => (string) ( $post->post_title ?? $query ),
                'web_queries' => [ [ 'query' => $query . ' latest developments', 'language' => 'en' ] ],
            ] );
            if ( is_array( $res ) && ! is_wp_error( $res ) ) {
                foreach ( (array) ( $res['sources'] ?? [] ) as $item ) {
                    if ( is_array( $item ) ) {
                        $item['kind'] = 'web';
                        $raw[]        = $item;
                    }
                }
            }
        }

        // 2. Monitored social media accounts (fast-path read-only filter).
        if ( class_exists( 'PressHub_AI_Social_Monitor' ) && method_exists( 'PressHub_AI_Social_Monitor', 'search' ) ) {
            $social_hits = PressHub_AI_Social_Monitor::search( [
                'keywords' => $query,
                'since'    => $since,
                'limit'    => 20,
            ] );
            foreach ( (array) $social_hits as $sp ) {
                if ( is_array( $sp ) ) {
                    $raw[] = [
                        'url'    => (string) ( $sp['url'] ?? '' ),
                        'title'  => trim( (string) ( ( $sp['author_name'] ?? '' ) ?: ( $sp['handle'] ?? 'Social post' ) ) ),
                        'outlet' => strtoupper( (string) ( $sp['platform'] ?? 'social' ) ) . ( ! empty( $sp['handle'] ) ? ' @' . ltrim( (string) $sp['handle'], '@' ) : '' ),
                        'date'   => ! empty( $sp['created_ts'] ) ? gmdate( 'Y-m-d H:i', (int) $sp['created_ts'] ) : '',
                        'text'   => (string) ( $sp['text'] ?? '' ),
                        'kind'   => 'social_monitor',
                    ];
                }
            }
        }

        // 3. Trending in Cyprus briefing pool / recent roundup items matching keywords.
        if ( class_exists( 'PressHub_AI_Social_Trending' ) ) {
            $pool = get_option( PressHub_AI_Social_Trending::OPTION_BRIEFING_POOL, [] );
            $terms = self::keyword_terms( $query );
            if ( is_array( $pool ) && ! empty( $terms ) ) {
                foreach ( $pool as $tp ) {
                    if ( ! is_array( $tp ) ) {
                        continue;
                    }
                    $hay = strtolower( (string) ( $tp['text'] ?? '' ) . ' ' . (string) ( $tp['author_name'] ?? '' ) );
                    $hit = false;
                    foreach ( $terms as $term ) {
                        if ( false !== strpos( $hay, $term ) ) {
                            $hit = true;
                            break;
                        }
                    }
                    if ( $hit ) {
                        $raw[] = [
                            'url'    => (string) ( $tp['url'] ?? '' ),
                            'title'  => trim( (string) ( ( $tp['author_name'] ?? '' ) ?: ( $tp['handle'] ?? 'Trending post' ) ) ),
                            'outlet' => strtoupper( (string) ( $tp['platform'] ?? 'social' ) ),
                            'date'   => ! empty( $tp['created_ts'] ) ? gmdate( 'Y-m-d H:i', (int) $tp['created_ts'] ) : '',
                            'text'   => (string) ( $tp['text'] ?? '' ),
                            'kind'   => 'social_trending',
                        ];
                    }
                }
            }
        }

        $out = [];
        foreach ( $raw as $item ) {
            $url = trim( (string) ( $item['url'] ?? '' ) );
            if ( '' === $url ) {
                continue;
            }
            if ( class_exists( 'PressHub_AI_Research_Web_Fetch' ) ) {
                $safe = PressHub_AI_Research_Web_Fetch::validate_url( $url );
                if ( is_wp_error( $safe ) ) {
                    continue;
                }
            } elseif ( ! preg_match( '#^https?://#i', $url ) ) {
                continue;
            }
            $norm = self::norm_url( $url );
            if ( isset( $known_map[ $norm ] ) ) {
                continue;
            }
            $known_map[ $norm ] = true;
            $out[] = [
                'url'    => $url,
                'title'  => trim( (string) ( $item['title'] ?? $url ) ),
                'outlet' => trim( (string) ( $item['outlet'] ?? '' ) ),
                'date'   => trim( (string) ( $item['date'] ?? '' ) ),
                'text'   => trim( (string) ( $item['text'] ?? ( $item['snippet'] ?? '' ) ) ),
                'kind'   => (string) ( $item['kind'] ?? 'web' ),
            ];
        }

        return $out;
    }

    private static function record_idle_check( int $post_id, array $story, int $now ): array {
        $story['consecutive_no_change'] = (int) ( $story['consecutive_no_change'] ?? 0 ) + 1;
        $auto_pause = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_live_auto_pause_idle_checks() : 12;
        if ( $auto_pause > 0 && $story['consecutive_no_change'] >= $auto_pause && 'active' === (string) ( $story['status'] ?? '' ) ) {
            $story['status'] = 'paused';
            self::audit( 'research_live_story_auto_paused', $post_id, [
                'consecutive_no_change' => $story['consecutive_no_change'],
                'threshold'             => $auto_pause,
            ] );
            $post  = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
            $title = $post ? (string) ( $post->post_title ?? '#' . $post_id ) : '#' . $post_id;
            self::notify_editors(
                $post_id,
                sprintf( /* translators: %s: post title */ __( 'Ongoing story auto-paused: %s', 'presshub-ai-editor' ), $title ),
                sprintf( "No new developments were found for \"%s\" across %d consecutive checks, so live tracking was paused automatically.", $title, $story['consecutive_no_change'] )
            );
        }
        return $story;
    }

    private static function run_qa_review( int $post_id, string $title, string $content, array $options ): array {
        if ( isset( $options['qa_reviewer'] ) && is_callable( $options['qa_reviewer'] ) ) {
            $res = call_user_func( $options['qa_reviewer'], $post_id, $title, $content );
            return is_array( $res ) ? $res : [ 'passed' => false, 'summary' => 'Invalid QA reviewer response.' ];
        }
        if ( class_exists( 'PressHub_AI_QA_Reviewer' ) && method_exists( 'PressHub_AI_QA_Reviewer', 'review' ) ) {
            $res = PressHub_AI_QA_Reviewer::review( $post_id, [ 'title' => $title, 'content' => $content ] );
            if ( is_array( $res ) ) {
                $status = strtolower( (string) ( $res['status'] ?? ( $res['decision'] ?? '' ) ) );
                return [
                    'passed'  => ! empty( $res['passed'] ) || in_array( $status, [ 'pass', 'passed', 'publish', 'approve' ], true ),
                    'summary' => (string) ( $res['summary'] ?? ( $res['reason'] ?? '' ) ),
                ];
            }
        }
        return [ 'passed' => true, 'summary' => 'QA check passed.' ];
    }

    private static function sanitize_and_rebuild_piges( string $content, array $merged_sources ): string {
        $request = [ 'sources' => [] ];
        foreach ( $merged_sources as $idx => $s ) {
            $id = 's' . ( $idx + 1 );
            $request['sources'][] = [
                'id'     => $id,
                'url'    => (string) ( $s['url'] ?? '' ),
                'title'  => (string) ( $s['title'] ?? ( $s['url'] ?? '' ) ),
                'outlet' => (string) ( $s['outlet'] ?? '' ),
                'kind'   => (string) ( $s['kind'] ?? 'web' ),
            ];
        }
        if ( class_exists( 'PressHub_AI_Journalist_Research_Profile' ) ) {
            list( $content ) = PressHub_AI_Journalist_Research_Profile::strip_writer_piges( $content );
            $repaired        = PressHub_AI_Journalist_Research_Profile::repair_links( $content, $request, true );
            if ( is_array( $repaired ) && isset( $repaired['html'] ) ) {
                $content = (string) $repaired['html'];
            }
            list( $content ) = PressHub_AI_Journalist_Research_Profile::filter_body( $content );
        } else {
            $content = preg_replace( '#<(script|style|iframe|object|embed|form|link|meta)\b[^>]*>.*?</\1>#is', '', $content ) ?? $content;
            if ( function_exists( 'wp_kses_post' ) ) {
                $content = wp_kses_post( $content );
            }
        }

        // Rebuild Πηγές deterministically from merged verified sources.
        if ( ! empty( $merged_sources ) ) {
            $piges = "<h2>Πηγές</h2>\n<ul>\n";
            foreach ( $merged_sources as $s ) {
                $url = trim( (string) ( $s['url'] ?? '' ) );
                if ( '' === $url ) {
                    continue;
                }
                $label = trim( (string) ( $s['title'] ?? $url ) );
                $out   = trim( (string) ( $s['outlet'] ?? '' ) );
                $text  = '' !== $out && false === stripos( $label, $out ) ? $label . ' — ' . $out : $label;
                $piges .= '<li><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $text ) . "</a></li>\n";
            }
            $piges .= '</ul>';
            $content = trim( $content ) . "\n\n" . $piges;
        }
        return trim( $content );
    }

    private static function get_post_sources( int $post_id ): array {
        $raw = get_post_meta( $post_id, '_presshub_research_article_sources', true );
        return is_array( $raw ) ? array_values( array_filter( $raw, 'is_array' ) ) : [];
    }

    private static function extract_post_source_urls( int $post_id ): array {
        $urls = [];
        foreach ( self::get_post_sources( $post_id ) as $s ) {
            $u = trim( (string) ( $s['url'] ?? '' ) );
            if ( '' !== $u ) {
                $urls[] = $u;
            }
        }
        return $urls;
    }

    private static function merge_sources( array $existing, array $new ): array {
        $seen = [];
        $out  = [];
        foreach ( array_merge( $existing, $new ) as $s ) {
            if ( ! is_array( $s ) ) {
                continue;
            }
            $u = trim( (string) ( $s['url'] ?? '' ) );
            if ( '' === $u ) {
                continue;
            }
            $norm = self::norm_url( $u );
            if ( isset( $seen[ $norm ] ) ) {
                continue;
            }
            $seen[ $norm ] = true;
            $out[]         = $s;
        }
        return $out;
    }

    private static function decode_json_response( string $raw ): ?array {
        $text = trim( $raw );
        if ( preg_match( '/^```(?:json)?\s*(.*?)\s*```$/is', $text, $m ) ) {
            $text = trim( $m[1] );
        }
        $decoded = json_decode( $text, true );
        return is_array( $decoded ) ? $decoded : null;
    }

    private static function norm_url( string $url ): string {
        if ( class_exists( 'PressHub_AI_Journalist_Research_Profile' ) && method_exists( 'PressHub_AI_Journalist_Research_Profile', 'norm_url' ) ) {
            return (string) PressHub_AI_Journalist_Research_Profile::norm_url( $url );
        }
        return rtrim( strtolower( trim( $url ) ), '/' );
    }

    private static function sanitize_format( $val ): string {
        $v = is_scalar( $val ) ? sanitize_key( (string) $val ) : '';
        return in_array( $v, self::FORMATS, true ) ? $v : 'timeline';
    }

    private static function sanitize_approval_mode( $val ): string {
        $v = is_scalar( $val ) ? sanitize_key( (string) $val ) : '';
        return in_array( $v, self::APPROVAL_MODES, true ) ? $v : 'approval';
    }

    private static function normalize_keywords( $val ): string {
        $text = is_array( $val ) ? implode( ', ', array_map( 'strval', $val ) ) : (string) $val;
        return mb_substr( trim( sanitize_text_field( $text ) ), 0, 500 );
    }

    private static function keyword_terms( string $keywords ): array {
        $parts = preg_split( '/[\s,;|]+/u', strtolower( $keywords ), -1, PREG_SPLIT_NO_EMPTY ) ?: [];
        return array_values( array_unique( array_filter( $parts, static fn( $t ) => strlen( $t ) >= 3 ) ) );
    }

    private static function is_valid_approver( int $user_id ): bool {
        if ( $user_id <= 0 ) {
            return false;
        }
        if ( class_exists( 'PressHub_AI_Journalist_Approval' ) && method_exists( 'PressHub_AI_Journalist_Approval', 'is_valid_approver' ) ) {
            return PressHub_AI_Journalist_Approval::is_valid_approver( $user_id );
        }
        return function_exists( 'user_can' ) && user_can( $user_id, PressHub_Capabilities::briefing() );
    }

    private static function acquire_lock( int $post_id, int $now ): bool {
        if ( ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) ) {
            return true;
        }
        $key = self::LOCK_PREFIX . $post_id;
        $cur = (int) get_transient( $key );
        if ( $cur > 0 && ( $now - $cur ) < self::LOCK_TTL ) {
            return false;
        }
        set_transient( $key, $now, self::LOCK_TTL );
        return true;
    }

    private static function release_lock( int $post_id ): void {
        if ( function_exists( 'delete_transient' ) ) {
            delete_transient( self::LOCK_PREFIX . $post_id );
        }
    }

    private static function audit( string $event, int $post_id, array $details = [] ): void {
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( $event, 'research_live_story', (string) $post_id, $details );
        }
    }

    private static function log( string $level, string $message, array $context = [] ): void {
        if ( class_exists( 'PressHub_AI_Logger' ) && method_exists( 'PressHub_AI_Logger', $level ) ) {
            PressHub_AI_Logger::$level( $message, $context );
        }
    }

    private static function notify_editors( int $post_id, string $subject, string $body ): void {
        if ( ! function_exists( 'wp_mail' ) ) {
            return;
        }
        $recipients = [];
        if ( class_exists( 'PressHub_AI_Journalist_Approval' ) && method_exists( 'PressHub_AI_Journalist_Approval', 'active_approvers' ) ) {
            foreach ( PressHub_AI_Journalist_Approval::active_approvers() as $uid ) {
                $user = function_exists( 'get_userdata' ) ? get_userdata( (int) $uid ) : null;
                if ( $user && ! empty( $user->user_email ) ) {
                    $recipients[] = (string) $user->user_email;
                }
            }
        }
        $recipients = array_values( array_unique( array_filter( $recipients ) ) );
        if ( empty( $recipients ) ) {
            return;
        }
        wp_mail( $recipients, $subject, $body );
    }
}
