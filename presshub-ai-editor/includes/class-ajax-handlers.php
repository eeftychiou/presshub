<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-capabilities.php';

require_once __DIR__ . '/class-rate-limiter.php';
require_once __DIR__ . '/class-preset-sanitizer.php';
require_once __DIR__ . '/class-preset-store.php';
require_once __DIR__ . '/class-preset-resolver.php';

class PressHub_AI_Ajax_Handlers {
    public function __construct() {
        add_action( 'wp_ajax_presshub_ai_generate_draft', [ $this, 'generate_draft' ] );
        add_action( 'wp_ajax_presshub_ai_run_review', [ $this, 'run_review' ] );
        add_action( 'wp_ajax_presshub_ai_test_api', [ $this, 'test_api_connection' ] );
        add_action( 'wp_ajax_presshub_ai_chat', [ $this, 'handle_chat_routing' ] );
        add_action( 'wp_ajax_presshub_ai_check_research', [ $this, 'check_research_status' ] );
        // Per-author instruction presets (2026-08-15 design §6.1).
        add_action( 'wp_ajax_presshub_ai_list_presets', [ $this, 'list_presets' ] );
        add_action( 'wp_ajax_presshub_ai_save_preset', [ $this, 'save_preset' ] );
        add_action( 'wp_ajax_presshub_ai_delete_preset', [ $this, 'delete_preset' ] );
        add_action( 'wp_ajax_presshub_ai_set_default_preset', [ $this, 'set_default_preset' ] );
        add_action( 'wp_ajax_presshub_ai_copy_default_preset', [ $this, 'copy_default_preset' ] );
        // Org defaults (2026-08-15 design §9 Q3 / Antigravity A-6).
        add_action( 'wp_ajax_presshub_ai_save_org_default', [ $this, 'save_org_default' ] );
        // Daily News Briefing & AI Podcast AJAX endpoints (Task 6).
        add_action( 'wp_ajax_presshub_ai_briefing_get_status', [ $this, 'briefing_get_status' ] );
        add_action( 'wp_ajax_presshub_ai_briefing_run_harvest', [ $this, 'briefing_run_harvest' ] );
        add_action( 'wp_ajax_presshub_ai_briefing_run_harvest_source', [ $this, 'briefing_run_harvest_source' ] );
        add_action( 'wp_ajax_presshub_ai_briefing_run_curation', [ $this, 'briefing_run_curation' ] );
        add_action( 'wp_ajax_presshub_ai_briefing_curate_text', [ $this, 'briefing_run_curation' ] );
        add_action( 'wp_ajax_presshub_ai_briefing_run_script', [ $this, 'briefing_run_script' ] );
        add_action( 'wp_ajax_presshub_ai_briefing_generate_podcast', [ $this, 'briefing_run_script' ] );
        add_action( 'wp_ajax_presshub_ai_briefing_save_script', [ $this, 'briefing_save_script' ] );
        add_action( 'wp_ajax_presshub_ai_briefing_generate_audio', [ $this, 'briefing_generate_audio' ] );
        add_action( 'wp_ajax_presshub_ai_test_tts_synthesis', [ $this, 'test_tts_synthesis' ] );
        add_action( 'wp_ajax_presshub_ai_preview_tts_payload', [ $this, 'preview_tts_payload' ] );
        add_action( 'wp_ajax_presshub_ai_regenerate_podcast_audio', [ $this, 'regenerate_podcast_audio' ] );
        add_action( 'wp_ajax_presshub_ai_briefing_upload', [ $this, 'briefing_upload' ] );
        add_action( 'wp_ajax_presshub_ai_memory_build_digest', [ $this, 'memory_build_digest' ] );
        add_action( 'wp_ajax_presshub_ai_memory_start_backfill', [ $this, 'memory_start_backfill' ] );
        add_action( 'wp_ajax_presshub_ai_memory_backfill_status', [ $this, 'memory_backfill_status' ] );
        // AI Featured Image Studio endpoints
        add_action( 'wp_ajax_presshub_ai_generate_image_prompt', [ $this, 'generate_image_prompt' ] );
        add_action( 'wp_ajax_presshub_ai_save_image_prompt_template', [ $this, 'save_image_prompt_template' ] );
        add_action( 'wp_ajax_presshub_ai_delete_image_prompt_template', [ $this, 'delete_image_prompt_template' ] );
        add_action( 'wp_ajax_presshub_ai_update_image_prompt_template', [ $this, 'update_image_prompt_template' ] );
        add_action( 'wp_ajax_presshub_ai_generate_featured_image', [ $this, 'generate_featured_image' ] );
        add_action( 'wp_ajax_presshub_ai_set_featured_image', [ $this, 'set_featured_image' ] );
        // AJAX Settings Save
        add_action( 'wp_ajax_presshub_ai_save_settings', [ $this, 'save_settings' ] );
        add_action( 'wp_ajax_presshub_ai_save_settings_section', [ $this, 'save_settings_section' ] );
        // #309 (E2): the same section save for a submit without JavaScript.
        require_once __DIR__ . '/class-settings-sections.php';
        add_action( 'admin_post_' . PressHub_Settings_Sections::POST_ACTION, [ $this, 'handle_section_post' ] );
        add_action( 'wp_ajax_presshub_dismiss_settings_whats_new', [ $this, 'dismiss_settings_whats_new' ] );
        // Dynamic AI Providers Manager AJAX endpoints (Task 6).
        add_action( 'wp_ajax_presshub_ai_save_provider', [ $this, 'save_provider' ] );
        add_action( 'wp_ajax_presshub_ai_test_source', [ $this, 'test_source' ] );
        add_action( 'wp_ajax_presshub_ai_test_press_inbox', [ $this, 'test_press_inbox' ] );
        add_action( 'wp_ajax_presshub_ai_test_approval_mailbox', [ $this, 'test_approval_mailbox' ] );
        add_action( 'wp_ajax_presshub_ai_test_academic_search', [ $this, 'test_academic_search' ] );
        add_action( 'wp_ajax_presshub_ai_delete_provider', [ $this, 'delete_provider' ] );
        add_action( 'wp_ajax_presshub_ai_test_provider', [ $this, 'test_provider' ] );
        add_action( 'wp_ajax_presshub_ai_fetch_provider_models', [ $this, 'fetch_provider_models' ] );
        // News Source Manager AJAX endpoints
        add_action( 'wp_ajax_presshub_ai_save_news_source', [ $this, 'save_news_source' ] );
        add_action( 'wp_ajax_presshub_ai_delete_news_source', [ $this, 'delete_news_source' ] );
        add_action( 'wp_ajax_presshub_ai_toggle_news_source', [ $this, 'toggle_news_source' ] );
        add_action( 'wp_ajax_presshub_ai_bulk_import_sources', [ $this, 'bulk_import_sources' ] );
        // Token & Usage Analytics AJAX endpoints (Task 6).
        add_action( 'wp_ajax_presshub_ai_fetch_token_logs', [ $this, 'fetch_token_logs' ] );
        add_action( 'wp_ajax_presshub_ai_export_token_csv', [ $this, 'export_token_csv' ] );
        add_action( 'wp_ajax_presshub_ai_clear_token_logs', [ $this, 'clear_token_logs' ] );
        // Configuration Audit Logs AJAX endpoints
        add_action( 'wp_ajax_presshub_ai_fetch_audit_logs', [ $this, 'fetch_audit_logs' ] );
        add_action( 'wp_ajax_presshub_ai_get_audit_logs', [ $this, 'fetch_audit_logs' ] );
        add_action( 'wp_ajax_presshub_ai_clear_audit_logs', [ $this, 'clear_audit_logs' ] );
        add_action( 'wp_ajax_presshub_ai_export_audit_csv', [ $this, 'export_audit_csv' ] );
        // Diagnostic Logs Endpoints
        add_action( 'wp_ajax_presshub_ai_get_logs', [ $this, 'get_logs' ] );
        add_action( 'wp_ajax_presshub_ai_clear_logs', [ $this, 'clear_logs' ] );
        add_action( 'wp_ajax_presshub_ai_download_log', [ $this, 'download_log' ] );
        add_action( 'admin_post_presshub_ai_download_log', [ $this, 'download_log' ] );
    }

    /**
     * Per-user rate-limit bucket key.
     */
    private function rate_limit_key(): string {
        return 'presshub_ai_rl_' . (int) get_current_user_id();
    }

    /**
     * The configured per-window limit. Defaults to 30/hour if the
     * setting hasn't been saved yet.
     */
    private function rate_limit_per_window(): int {
        return (int) get_option( 'presshub_ai_rate_limit_per_hour', 30 );
    }

    /**
     * The configured window length (seconds). Defaults to 3600 (1 hour).
     */
    private function rate_limit_window_seconds(): int {
        return (int) get_option( 'presshub_ai_rate_limit_window_seconds', 3600 );
    }

    /**
     * Check the rate limiter; if blocked, send a JSON error and abort
     * the caller via wp_send_json_error's die semantics.
     */
    private function enforce_rate_limit(): void {
        $limiter = new PressHub_AI_Rate_Limiter();
        $result  = $limiter->check(
            $this->rate_limit_key(),
            $this->rate_limit_per_window(),
            $this->rate_limit_window_seconds()
        );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }
    }

    /**
     * Record that a request just happened (only after the API call
     * succeeded — failed API calls don't burn the user's budget).
     */
    private function record_rate_limit(): void {
        $limiter = new PressHub_AI_Rate_Limiter();
        $limiter->record( $this->rate_limit_key() );
    }

    public function test_api_connection() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( PressHub_Capabilities::manage() ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ), 403 );
        }

        // P6: the per-provider Test Connection buttons send the target
        // provider; fall back to the active provider when absent.
        $provider = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : null;

        $api = new PressHub_AI_API_Client();
        $result = $api->test_connection( $provider );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }

        wp_send_json_success( __( 'API Connection Successful!', 'presshub-ai-editor' ) );
    }

    public function generate_draft() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        if ( isset( $_POST['post_id'] ) ) {
            $post_id = intval( $_POST['post_id'] );
            if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
                wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
            }
        }

        $sources = isset( $_POST['sources'] ) ? sanitize_textarea_field( wp_unslash( $_POST['sources'] ) ) : '';
        $instructions = isset( $_POST['instructions'] ) ? sanitize_textarea_field( wp_unslash( $_POST['instructions'] ) ) : '';

        // Per-request preset selection (2026-08-15 design §4.2): slug or
        // sentinel picked in the metabox; '' means "use the author's
        // default". Passed through to generate_draft() as the 4th arg.
        $preset_slug = sanitize_text_field( wp_unslash( $_POST['instruction_preset_id'] ?? '' ) );

        // Input length limits: guard the AI endpoints against oversized
        // payloads that would waste tokens / cost money (Settings-First).
        $max_source_chars = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_coauthor_max_source_chars() : 200000;
        if ( strlen( $sources ) > $max_source_chars ) {
            wp_send_json_error( sprintf( /* translators: %s: max source chars. */ __( 'Sources exceed the %s character limit.', 'presshub-ai-editor' ), number_format_i18n( $max_source_chars ) ) );
        }
        if ( strlen( $instructions ) > 5000 ) {
            wp_send_json_error( __( 'Instructions exceed the 5,000 character limit.', 'presshub-ai-editor' ) );
        }

        // Enforce the rate limit BEFORE touching any file: a blocked
        // request must not leave orphaned uploads behind (Medium-9).
        $this->enforce_rate_limit();

        $uploaded_files = [];
        if ( ! empty( $_FILES['files'] ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            $files = $_FILES['files']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.

            // Upload validation (Low-15): whitelist the extensions the AI
            // providers actually accept, and cap each file at 50 MB. The
            // WHOLE batch is validated before ANY file is moved, so a
            // mixed batch never leaves partially-moved files behind.
            $allowed_extensions = [ 'pdf', 'docx', 'mp3', 'mp4', 'wav', 'm4a' ];
            $max_file_size      = 50 * 1024 * 1024; // 50 MB

            $valid_files = [];
            foreach ( $files['name'] as $key => $value ) {
                if ( $files['name'][$key] ) {
                    $file = [
                        'name'     => $files['name'][$key],
                        'type'     => $files['type'][$key],
                        'tmp_name' => $files['tmp_name'][$key],
                        'error'    => $files['error'][$key],
                        'size'     => $files['size'][$key]
                    ];
                    $filetype = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
                    if ( ! in_array( strtolower( (string) ( $filetype['ext'] ?? '' ) ), $allowed_extensions, true ) ) {
                        wp_send_json_error( __( 'Unsupported file type. Allowed: PDF, DOCX, MP3, MP4, WAV, M4A.', 'presshub-ai-editor' ) );
                    }
                    if ( (int) $file['size'] > $max_file_size ) {
                        wp_send_json_error( __( 'File exceeds the 50 MB size limit.', 'presshub-ai-editor' ) );
                    }
                    $valid_files[] = $file;
                }
            }
            foreach ( $valid_files as $file ) {
                $movefile = wp_handle_upload( $file, [ 'test_form' => false ] );
                if ( $movefile && ! isset( $movefile['error'] ) ) {
                    $uploaded_files[] = $movefile['file']; // Absolute path
                }
            }
        }

        // Issue #44: pass the explicit module name so the API client
        // resolves the coauthor provider/model/keys deterministically
        // instead of relying on the no-args constructor's fallback chain.
        $api = new PressHub_AI_API_Client( 'coauthor' );
        $draft = $api->generate_draft( $sources, $instructions, $uploaded_files, $preset_slug, ! empty( $post_id ) ? (int) $post_id : 0 );

        // Clean up temporary uploads so we don't clutter the server unnecessarily
        foreach ( $uploaded_files as $file_path ) {
            @unlink( $file_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- failure is handled by the return value.
        }

        if ( is_wp_error( $draft ) ) {
            wp_send_json_error( $draft->get_error_message() );
        }

        if ( ! empty( $post_id ) && $post_id > 0 && function_exists( 'update_post_meta' ) ) {
            update_post_meta( $post_id, '_presshub_ai_coauthored', 1 );
        }

        // Suggested tags + meta description for the draft. They are applied in
        // the editor when the journalist inserts the draft (the block editor
        // would overwrite tags written server-side on its next save).
        // Nothing is written to the post here: the journalist may still discard the draft.
        $seo = null;
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_seo_auto_enabled() ) {
            require_once __DIR__ . '/class-seo.php';
            $draft_title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
            if ( '' === $draft_title && preg_match( '/<h[1-3][^>]*>(.*?)<\/h[1-3]>/is', (string) $draft, $hm ) ) {
                $draft_title = trim( wp_strip_all_tags( $hm[1] ) );
            }
            if ( '' === $draft_title && ! empty( $post_id ) ) {
                $draft_post  = get_post( (int) $post_id );
                $draft_title = ( $draft_post && isset( $draft_post->post_title ) ) ? (string) $draft_post->post_title : '';
            }
            $seo_res = PressHub_AI_SEO::generate_post_seo( $draft_title, (string) $draft, ! empty( $post_id ) ? (int) $post_id : 0 );
            if ( ! is_wp_error( $seo_res ) ) {
                $seo = $seo_res;
            }
        }

        $this->record_rate_limit();
        wp_send_json_success( [
            'draft' => wp_kses_post( $draft ),
            'seo'   => $seo,
        ] );
    }

    public function run_review() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $content = isset( $_POST['content'] ) ? wp_kses_post( wp_unslash( $_POST['content'] ) ) : '';
        if ( strlen( $content ) > 100000 ) {
            wp_send_json_error( __( 'Content exceeds the 100,000 character limit.', 'presshub-ai-editor' ) );
        }
        $post_id = isset( $_POST['post_id'] ) ? intval( $_POST['post_id'] ) : 0;

        if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $this->enforce_rate_limit();

        require_once __DIR__ . '/class-seo.php';
        require_once __DIR__ . '/class-publish-gate.php';
        $seo_input = $this->collect_seo_review_input( (int) $post_id, $content );
        $post      = $post_id ? get_post( $post_id ) : null;
        if ( $post ) {
            // The editor's unsaved title, excerpt and text are what gets reviewed.
            $post               = clone $post;
            $post->post_title   = $seo_input['title'];
            $post->post_excerpt = $seo_input['excerpt'];
            $post->post_content = $content;
            $gate = PressHub_AI_Publish_Gate::review_post( $post, 'review_button', [
                'force'     => true,
                'seo_input' => $seo_input,
                'content'   => $content,
            ] );
        } else {
            $gate = PressHub_AI_Publish_Gate::run( $content, 'post', 0, $seo_input );
        }

        if ( 'error' === ( $gate['verdict'] ?? '' ) ) {
            $error_msg = ! empty( $gate['feedback'] ) ? $gate['feedback'] : __( 'AI QA review evaluation failed.', 'presshub-ai-editor' );
            wp_send_json_error( $error_msg );
        }

        $scorecard = [
            'score'          => $gate['score'],
            'feedback'       => $gate['feedback'],
            'libel_risk'     => $gate['libel_risk'] ?? 'Low',
            'legal_concerns' => $gate['legal_concerns'] ?? 'None identified',
        ];

        $status_after = null;
        if ( $post ) {
            $status_after = (string) ( $post->post_status ?? '' );

            // High-1 guard: run_review() must never demote an
            // already-published post. Only non-published posts that pass
            // the gate (or only raise alerts) move to 'pending' for
            // editorial review.
            if ( ! PressHub_AI_Publish_Gate::holds( $gate ) && 'publish' !== $status_after ) {
                wp_update_post( [ 'ID' => $post_id, 'post_status' => 'pending' ] );
                $status_after = 'pending';
            }
        }

        $seo_review = ( 'skip' !== ( $gate['checks']['seo']['result'] ?? 'skip' ) ) ? $gate['checks']['seo']['review'] : null;

        $this->record_rate_limit();
        // ME-8 / F-29: report the post status after the review so the UI
        // can tell the journalist what happened ('pending' = moved to
        // editorial review, 'publish' = left alone, null = no post).
        wp_send_json_success( array_merge( $scorecard, [
            'status_after' => $status_after,
            'seo'          => $seo_review,
            'gate'         => [
                'verdict'      => $gate['verdict'],
                'legal'        => $gate['checks']['legal'] ?? [],
                'seo_result'   => $gate['checks']['seo']['result'] ?? 'skip',
                'seo_threshold' => $gate['checks']['seo']['threshold'] ?? null,
                'failed'       => array_keys( array_filter(
                    (array) ( $gate['checks'] ?? [] ),
                    static function ( $check ) {
                        return in_array( $check['result'] ?? '', [ 'fail', 'error' ], true );
                    }
                ) ),
            ],
        ] ) );
    }

    /**
     * Build the SEO review input from the editor state sent with the review
     * request, falling back to the saved post.
     *
     * The caller has already verified the AJAX nonce with check_ajax_referer(),
     * so the nonce sniff is disabled for this helper only.
     *
     * phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked by the calling AJAX handler.
     */
    private function collect_seo_review_input( int $post_id, string $content ): array {
        $post = $post_id > 0 ? get_post( $post_id ) : null;

        // When the editor sent its state (has_seo_context), empty values mean
        // "cleared in the editor" and must not fall back to the saved post.
        // jQuery drops empty arrays from the request, so the flag is the signal.
        $from_editor = ! empty( $_POST['has_seo_context'] );

        $title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
        if ( ! $from_editor && ! isset( $_POST['title'] ) && $post && isset( $post->post_title ) ) {
            $title = (string) $post->post_title;
        }
        $excerpt = isset( $_POST['excerpt'] ) ? sanitize_textarea_field( wp_unslash( $_POST['excerpt'] ) ) : '';
        if ( ! $from_editor && ! isset( $_POST['excerpt'] ) && $post && isset( $post->post_excerpt ) ) {
            $excerpt = (string) $post->post_excerpt;
        }

        $tags = [];
        foreach ( array_map( 'intval', (array) wp_unslash( $_POST['tag_ids'] ?? [] ) ) as $tid ) {
            $term = function_exists( 'get_term' ) ? get_term( (int) $tid, 'post_tag' ) : null;
            if ( $term && ! is_wp_error( $term ) && isset( $term->name ) ) {
                $tags[] = (string) $term->name;
            }
        }
        foreach ( array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['tag_names'] ?? [] ) ) as $tname ) {
            $tname = (string) $tname;
            if ( '' !== $tname ) {
                $tags[] = $tname;
            }
        }
        if ( ! $from_editor && ! isset( $_POST['tag_ids'] ) && ! isset( $_POST['tag_names'] ) && $post_id > 0 && function_exists( 'wp_get_post_tags' ) ) {
            foreach ( (array) wp_get_post_tags( $post_id ) as $t ) {
                if ( is_object( $t ) && isset( $t->name ) ) {
                    $tags[] = (string) $t->name;
                }
            }
        }

        $categories = [];
        if ( isset( $_POST['category_ids'] ) ) {
            $cat_ids = array_map( 'intval', (array) wp_unslash( $_POST['category_ids'] ) );
        } elseif ( ! $from_editor && $post_id > 0 && function_exists( 'wp_get_post_categories' ) ) {
            $cat_ids = (array) wp_get_post_categories( $post_id );
        } else {
            $cat_ids = [];
        }
        foreach ( $cat_ids as $cid ) {
            $name = function_exists( 'get_cat_name' ) ? (string) get_cat_name( (int) $cid ) : '';
            if ( '' !== $name ) {
                $categories[] = $name;
            }
        }

        $featured = isset( $_POST['featured_media'] ) ? intval( wp_unslash( $_POST['featured_media'] ) ) : ( ( ! $from_editor && $post_id > 0 && function_exists( 'get_post_thumbnail_id' ) ) ? (int) get_post_thumbnail_id( $post_id ) : 0 );

        return [
            'post_id'           => $post_id,
            'title'             => $title,
            'content'           => $content,
            'excerpt'           => $excerpt,
            'tags'              => array_values( array_unique( $tags ) ),
            'categories'        => $categories,
            'featured_image_id' => $featured,
        ];
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    public function handle_chat_routing() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $prompt = isset( $_POST['prompt'] ) ? sanitize_textarea_field( wp_unslash( $_POST['prompt'] ) ) : '';
        if ( strlen( $prompt ) > 100000 ) {
            wp_send_json_error( __( 'Prompt exceeds the 100,000 character limit.', 'presshub-ai-editor' ) );
        }
        $post_id = isset( $_POST['post_id'] ) ? intval( $_POST['post_id'] ) : 0;

        if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $article_content = isset( $_POST['article_content'] ) ? (string) wp_unslash( $_POST['article_content'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
        // Bytes, not characters: the cap protects the request size. The cut
        // is noted right before the chat call that sends the article.
        $article_bytes_cut = 0;
        if ( strlen( $article_content ) > 200000 ) {
            $article_bytes_cut = strlen( $article_content );
            $article_content   = substr( $article_content, 0, 200000 );
        }
        $article_title = isset( $_POST['article_title'] ) ? sanitize_text_field( wp_unslash( $_POST['article_title'] ) ) : '';

        // Hydrate from existing post in database if post_id is provided and content is not sent
        if ( '' === trim( $article_content ) && $post_id > 0 ) {
            $existing_post = get_post( $post_id );
            if ( $existing_post ) {
                $article_bytes_cut = 0; // the stored post is sent, not the cut request text
                $article_content   = (string) $existing_post->post_content;
                if ( '' === trim( $article_title ) ) {
                    $article_title = (string) $existing_post->post_title;
                }
            }
        }

        // Per-user rate limit for the AI-costly chat + research paths.
        $this->enforce_rate_limit();

        // Issue #44: pass the explicit module name so the API client
        // resolves the copilot provider/model/keys deterministically for
        // the chat routing / intent classification flow.
        $api = new PressHub_AI_API_Client( 'copilot' );
        $intent = $api->classify_intent( $prompt );

        if ( 'chat' === $intent ) {
            // Per-author presets apply to chat too (design §3.3). C-3
            // composition order: the filter below runs on the BASE prompt
            // FIRST (so full-replacement hooks no longer drop the preset),
            // the resolved preset is appended AFTER it, and the
            // presshub_ai_composed_chat_system_prompt filter sees the
            // final composed string. Legacy contract for
            // presshub_ai_chat_system_prompt: hooks receive the base
            // prompt; use string concatenation (or the composed filter)
            // to affect the preset-augmented prompt.
            $preset_slug = sanitize_text_field( wp_unslash( $_POST['instruction_preset_id'] ?? '' ) );
            $sys = apply_filters( 'presshub_ai_chat_system_prompt', __( 'You are a helpful AI journalist assistant.', 'presshub-ai-editor' ) );
            $preset = PressHub_AI_Preset_Resolver::resolve_for_user( get_current_user_id(), 'chat', $preset_slug );
            if ( $preset !== null ) {
                $sys .= "\n\n" . $preset;
            }

            // Hydrate article context and editorial revision guidelines if article text is present
            if ( '' !== trim( $article_content ) || '' !== trim( $article_title ) ) {
                $sys .= "\n\n" . __( '--- CURRENT ARTICLE CONTEXT ---', 'presshub-ai-editor' );
                if ( '' !== trim( $article_title ) ) {
                    $sys .= "\n" . sprintf( /* translators: %s: article title. */ __( 'Article Title: %s', 'presshub-ai-editor' ), $article_title );
                }
                if ( '' !== trim( $article_content ) ) {
                    $sys .= "\n" . __( 'Article Content:', 'presshub-ai-editor' ) . "\n" . $article_content;
                }
                $sys .= "\n\n" . __( 'EDITORIAL & REVISION INSTRUCTIONS:
When the user asks you to revise, edit, rewrite, improve, or address editor comments/feedback on the article:
1. Provide a concise, clear editorial explanation of your recommendations in conversational markdown.
2. For each specific section or sentence you propose revising in the article, output a structured revision block using this EXACT format:
<<<REVISION
ORIGINAL:
[exact original snippet or paragraph from the current article to be replaced]
REVISED:
[the improved revised text addressing the feedback]
SUMMARY:
[brief title or summary of the change, e.g. "Addressed Editor note on lead paragraph conciseness"]
REVISION>>>
You can output multiple <<<REVISION ... REVISION>>> blocks if multiple distinct changes are made across the article.', 'presshub-ai-editor' );
            }

            $sys = apply_filters( 'presshub_ai_composed_chat_system_prompt', $sys );
            $gen_t0 = PressHub_AI_API_Client::begin_generation_record();
            $cut_for = $api->get_action();
            if ( $article_bytes_cut && '' !== trim( $article_content ) && class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::note_material( $cut_for, __( 'Article text', 'presshub-ai-editor' ), 'clipped', 200000, $article_bytes_cut, 200000, 'bytes' );
            }
            $api->suppress_provider_prompt_log = true;
            $result = $api->call_provider( $sys, $prompt, false, [] );
            $api->suppress_provider_prompt_log = false;
            if ( $article_bytes_cut && class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::forget_material( $cut_for, __( 'Article text', 'presshub-ai-editor' ) );
            }
            // Issue #140 - copilot chat generation record. Linked to the post when there is one;
            // otherwise the user is identified by config.user_id (and inputs.user_id).
            PressHub_AI_API_Client::finish_generation_record(
                $gen_t0,
                'copilot_chat',
                $api,
                $sys,
                $prompt,
                $result,
                [
                    'post_id' => (int) $post_id,
                    'user_id' => get_current_user_id(),
                    'config'  => [ 'action' => 'copilot_chat', 'preset_id' => (string) $preset_slug ],
                    'inputs'  => [
                        'user_id'             => get_current_user_id(),
                        'post_id'             => (int) $post_id,
                        'has_article_context' => ( '' !== trim( $article_content ) || '' !== trim( $article_title ) ),
                    ],
                ]
            );
            presshub_ai_log_prompts( 'chat', $sys, $prompt, is_wp_error( $result ) ? 'ERROR: ' . $result->get_error_message() : $result, PressHub_AI_API_Client::current_request_meta() );
            if ( is_wp_error( $result ) ) {
                wp_send_json_error( $result->get_error_message() );
            }
            $this->record_rate_limit();

            $revisions = [];
            $pattern   = '/<<<REVISION\s*\nORIGINAL:\s*\n(.*?)\nREVISED:\s*\n(.*?)\nSUMMARY:\s*\n(.*?)\nREVISION>>>/s';
            if ( is_string( $result ) && preg_match_all( $pattern, $result, $matches, PREG_SET_ORDER ) ) {
                $rev_id = 1;
                foreach ( $matches as $m ) {
                    $revisions[] = [
                        'id'       => $rev_id++,
                        'original' => trim( $m[1] ),
                        'revised'  => trim( $m[2] ),
                        'summary'  => trim( $m[3] ),
                    ];
                }
                $cleaned_content = trim( preg_replace( $pattern, '', $result ) );
            } else {
                $cleaned_content = is_string( $result ) ? $result : '';
            }

            wp_send_json_success( [
                'type'      => 'chat',
                'content'   => $cleaned_content,
                'revisions' => $revisions,
            ] );
        } elseif ( 'research' === $intent ) {
            $research_id = wp_insert_post( [
                'post_type' => 'presshub_research',
                'post_title' => sprintf(
                    /* translators: 1: associated post id, 2: truncated user prompt. */
                    __( 'Research for post #%1$d: %2$s', 'presshub-ai-editor' ),
                    (int) $post_id,
                    wp_html_excerpt( $prompt, 50, '...' )
                ),
                // Low-16: insert as 'pending' directly — no publish-then-
                // revert dance through the editorial workflow guard.
                'post_status' => 'pending'
            ] );
            if ( ! $research_id || is_wp_error( $research_id ) ) {
                $error_msg = is_wp_error( $research_id ) ? $research_id->get_error_message() : __( 'Failed to create research post.', 'presshub-ai-editor' );
                wp_send_json_error( $error_msg );
            }
            update_post_meta( $research_id, '_research_status', 'pending' );
            update_post_meta( $research_id, '_research_prompt', $prompt );
            update_post_meta( $research_id, '_associated_post_id', $post_id );
            // Remember who initiated the research so the cron job can apply
            // that author's preset when composing the research prompt.
            update_post_meta( $research_id, '_research_user_id', get_current_user_id() );

            wp_schedule_single_event( time(), 'presshub_ai_do_research', [ $research_id ] );

            $this->record_rate_limit();
            wp_send_json_success( [ 'type' => 'research', 'status' => 'pending', 'research_id' => $research_id, 'scheduled_at' => time() ] );
        }
    }

    public function check_research_status() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $research_id = isset( $_POST['research_id'] ) ? intval( $_POST['research_id'] ) : 0;
        if ( ! current_user_can( 'edit_post', $research_id ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $post = get_post( $research_id );

        if ( ! $post || 'presshub_research' !== $post->post_type ) {
            wp_send_json_error( __( 'Invalid research post ID.', 'presshub-ai-editor' ) );
        }
        
        $status = get_post_meta( $research_id, '_research_status', true );

        if ( 'completed' === $status ) {
            wp_send_json_success( [ 'status' => 'completed', 'content' => $post->post_content ] );
        } elseif ( 'failed' === $status ) {
            $err = get_post_meta( $research_id, '_error_message', true );
            wp_send_json_success( [ 'status' => 'failed', 'error' => $err ] );
        } else {
            wp_send_json_success( [ 'status' => $status ? $status : 'pending' ] );
        }
    }

    // ------------------------------------------------------------------
    // Per-author instruction presets — AJAX CRUD (2026-08-15 design §6).
    //
    // All five handlers share the same nonce ('presshub_ai_nonce' /
    // 'nonce'), the same JSON envelope, and the same per-user coarse
    // throttle: max 60 preset mutations per minute (checked before the
    // mutation, recorded after it succeeds). The throttle uses a
    // dedicated, FORCE-ENABLED limiter (Medium-5) with its own bucket key
    // so preset CRUD is always throttled at 60/min and never consumes
    // the AI-call rate limit.
    // ------------------------------------------------------------------

    /**
     * Coarse per-user throttle bucket for preset mutations.
     */
    private function preset_throttle_key(): string {
        return 'presshub_ai_preset_' . (int) get_current_user_id();
    }

    /**
     * Check the preset throttle; wp_send_json_error when blocked.
     */
    private function enforce_preset_throttle(): void {
        $limiter = new PressHub_AI_Rate_Limiter( true );
        $result  = $limiter->check( $this->preset_throttle_key(), 60, 60 );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }
    }

    /**
     * Record a successful preset mutation against the throttle bucket.
     * The explicit limit/window args keep record() in sync with the
     * check() above.
     */
    private function record_preset_throttle(): void {
        $limiter = new PressHub_AI_Rate_Limiter( true );
        $limiter->record( $this->preset_throttle_key(), 60, 60 );
    }

    /**
     * AJAX: presshub_ai_list_presets — read-only listing for the metabox
     * dropdown and the profile/admin preset screens.
     *
     * Response: {
     *   own:          all of the author's presets (incl. disabled rows),
     *   defaults:     enabled plugin-default presets minus the slugs the
     *                 author has disabled,
     *   default_slug: the author's default preset slug ('' when unset),
     *   org:          { taxonomy: term slug => preset slug map,
     *                  role: role => preset slug map } — admin-curated
     *                 org defaults (2026-08-15 design §9 Q3), so the UI
     *                 can display the current assignments.
     * }
     */
    public function list_presets() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $user_id  = (int) get_current_user_id();
        $disabled = PressHub_AI_Preset_Store::get_disabled_defaults( $user_id );

        $defaults = [];
        foreach ( PressHub_AI_Preset_Store::get_plugin_defaults() as $preset ) {
            if ( ! $preset['enabled'] || in_array( $preset['slug'], $disabled, true ) ) {
                continue;
            }
            $defaults[] = $preset;
        }

        wp_send_json_success( [
            'own'          => PressHub_AI_Preset_Store::get_author_presets( $user_id ),
            'defaults'     => $defaults,
            'default_slug' => PressHub_AI_Preset_Store::get_author_default_slug( $user_id ),
            'org'          => [
                'taxonomy' => PressHub_AI_Preset_Store::get_taxonomy_presets(),
                'role'     => PressHub_AI_Preset_Store::get_role_presets(),
            ],
        ] );
    }

    /**
     * AJAX: presshub_ai_save_preset — create or update one preset.
     *
     * Thin wrapper (architect A-2): auth + sanitize input, then delegate
     * quota/upsert semantics to PressHub_AI_Preset_Store::upsert().
     *
     * POST params: scope ('author' default | 'plugin'), slug, name,
     * instruction_text, enabled ('1'/'0'; when omitted on an update the
     * existing enabled state is preserved, new presets default to enabled).
     *
     * Scope rules: 'author' requires edit_posts and always targets the
     * current user's own library; 'plugin' requires the PressHub capability and
     * targets the plugin-default option.
     */
    public function save_preset() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        $scope = isset( $_POST['scope'] ) ? sanitize_text_field( wp_unslash( $_POST['scope'] ) ) : 'author';
        if ( 'plugin' === $scope ) {
            if ( ! current_user_can( PressHub_Capabilities::manage() ) ) {
                wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ), 403 );
            }
        } elseif ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $slug            = isset( $_POST['slug'] ) ? sanitize_text_field( wp_unslash( $_POST['slug'] ) ) : '';
        $name            = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
        $instruction_text = isset( $_POST['instruction_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['instruction_text'] ) ) : '';

        if ( ! preg_match( PressHub_AI_Preset_Sanitizer::SLUG_REGEX, $slug ) ) {
            wp_send_json_error( __( 'Invalid preset slug. Use 1-40 lowercase letters, numbers, or hyphens.', 'presshub-ai-editor' ) );
        }
        if ( strlen( $name ) > PressHub_AI_Preset_Sanitizer::MAX_NAME_LENGTH ) {
            wp_send_json_error( __( 'Preset name exceeds the 80 character limit.', 'presshub-ai-editor' ) );
        }
        if ( strlen( $instruction_text ) > PressHub_AI_Preset_Sanitizer::MAX_INSTRUCTION_LEN ) {
            wp_send_json_error( __( 'Preset instructions exceed the 4,000 character limit.', 'presshub-ai-editor' ) );
        }

        $this->enforce_preset_throttle();

        $row = [
            'slug'             => $slug,
            'name'             => $name,
            'instruction_text' => $instruction_text,
        ];
        if ( isset( $_POST['enabled'] ) ) {
            $row['enabled'] = (bool) $_POST['enabled'];
        }

        $max = ( 'plugin' === $scope )
            ? PressHub_AI_Preset_Store::PLUGIN_MAX_PRESETS
            : PressHub_AI_Preset_Store::AUTHOR_MAX_PRESETS;

        $result = PressHub_AI_Preset_Store::upsert( $scope, (int) get_current_user_id(), $row, $max );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }

        $this->record_preset_throttle();
        wp_send_json_success( $result );
    }

    /**
     * AJAX: presshub_ai_delete_preset.
     *
     * Thin wrapper (architect A-2): auth + sanitize input, then delegate
     * to PressHub_AI_Preset_Store::remove().
     *
     * Author scope: soft delete — sets enabled=false but keeps the row so
     * existing selections don't break. Plugin scope (the PressHub capability):
     * hard delete — the row is removed from the plugin-default option.
     */
    public function delete_preset() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        $scope = isset( $_POST['scope'] ) ? sanitize_text_field( wp_unslash( $_POST['scope'] ) ) : 'author';
        if ( 'plugin' === $scope ) {
            if ( ! current_user_can( PressHub_Capabilities::manage() ) ) {
                wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ), 403 );
            }
        } elseif ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $slug = isset( $_POST['slug'] ) ? sanitize_text_field( wp_unslash( $_POST['slug'] ) ) : '';
        if ( ! preg_match( PressHub_AI_Preset_Sanitizer::SLUG_REGEX, $slug ) ) {
            wp_send_json_error( __( 'Invalid preset slug.', 'presshub-ai-editor' ) );
        }

        $this->enforce_preset_throttle();

        $removed = PressHub_AI_Preset_Store::remove(
            $scope,
            (int) get_current_user_id(),
            $slug,
            'plugin' === $scope
        );

        if ( ! $removed ) {
            wp_send_json_error( __( 'Preset not found.', 'presshub-ai-editor' ) );
        }

        $this->record_preset_throttle();
        wp_send_json_success( [ 'slug' => $slug ] );
    }

    /**
     * AJAX: presshub_ai_set_default_preset — update the author's default
     * preset slug (user meta 'presshub_ai_default_preset_id').
     *
     * POST param: slug. '' clears the default. Any non-empty slug must
     * name an enabled author preset, or an enabled plugin-default preset
     * the author has not disabled — exactly the entries the dropdown
     * offers, so the stored default can never silently resolve to nothing.
     */
    public function set_default_preset() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $slug    = isset( $_POST['slug'] ) ? sanitize_text_field( wp_unslash( $_POST['slug'] ) ) : '';
        $user_id = (int) get_current_user_id();

        if ( $slug !== '' ) {
            if ( ! preg_match( PressHub_AI_Preset_Sanitizer::SLUG_REGEX, $slug ) ) {
                wp_send_json_error( __( 'Invalid preset slug.', 'presshub-ai-editor' ) );
            }
            if ( ! $this->preset_slug_is_selectable( $user_id, $slug ) ) {
                wp_send_json_error( __( 'Preset not found or not enabled.', 'presshub-ai-editor' ) );
            }
        }

        $this->enforce_preset_throttle();
        PressHub_AI_Preset_Store::set_author_default_slug( $user_id, $slug );
        $this->record_preset_throttle();
        wp_send_json_success( [ 'default_slug' => $slug ] );
    }

    /**
     * AJAX: presshub_ai_copy_default_preset — copy a plugin-default preset
     * into the author's own library (copy-on-edit model, design §2.2).
     *
     * Thin wrapper (architect A-2): auth + sanitize input, then delegate
     * collision-suffix + quota semantics to
     * PressHub_AI_Preset_Store::copy_default_to_author().
     *
     * POST param: slug (must name an enabled plugin-default preset). On
     * slug collision in the author's library the copy is stored as
     * '<slug>-copy-<n>'. Enforces the 25-preset author quota.
     */
    public function copy_default_preset() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $slug = isset( $_POST['slug'] ) ? sanitize_text_field( wp_unslash( $_POST['slug'] ) ) : '';
        if ( ! preg_match( PressHub_AI_Preset_Sanitizer::SLUG_REGEX, $slug ) ) {
            wp_send_json_error( __( 'Invalid preset slug.', 'presshub-ai-editor' ) );
        }

        $this->enforce_preset_throttle();

        $result = PressHub_AI_Preset_Store::copy_default_to_author( (int) get_current_user_id(), $slug );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }

        $this->record_preset_throttle();
        wp_send_json_success( [ 'slug' => $result['slug'], 'preset' => $result ] );
    }

    /**
     * AJAX: presshub_ai_save_org_default — set or clear one admin-curated
     * org default (2026-08-15 design §9 Q3 / Antigravity A-6).
     *
     * Admin-only (the PressHub capability). POST params:
     *   scope: 'taxonomy' | 'role',
     *   key:   term slug (taxonomy scope) or role name (role scope),
     *   value: preset slug | '__none__' (disable presets at this layer)
     *          | '' (clear the assignment).
     *
     * Non-empty values must name an ENABLED plugin-default preset — the
     * same selectability contract as set_default_preset, so an org
     * default can never silently resolve to nothing. Shares the coarse
     * preset throttle (60 mutations/min/user).
     */
    public function save_org_default() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( PressHub_Capabilities::manage() ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ), 403 );
        }

        $scope = isset( $_POST['scope'] ) ? sanitize_text_field( wp_unslash( $_POST['scope'] ) ) : '';
        $key   = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
        $value = isset( $_POST['value'] ) ? sanitize_text_field( wp_unslash( $_POST['value'] ) ) : '';

        if ( 'taxonomy' !== $scope && 'role' !== $scope ) {
            wp_send_json_error( __( 'Invalid scope.', 'presshub-ai-editor' ) );
        }
        if ( ! preg_match( PressHub_AI_Preset_Sanitizer::SLUG_REGEX, $key ) ) {
            wp_send_json_error( __( 'Invalid key.', 'presshub-ai-editor' ) );
        }
        if ( $value !== '' && $value !== PressHub_AI_Preset_Store::ORG_NONE ) {
            if ( ! preg_match( PressHub_AI_Preset_Sanitizer::SLUG_REGEX, $value ) ) {
                wp_send_json_error( __( 'Invalid preset slug.', 'presshub-ai-editor' ) );
            }
            if ( ! $this->plugin_default_is_enabled( $value ) ) {
                wp_send_json_error( __( 'Preset not found or not enabled.', 'presshub-ai-editor' ) );
            }
        }

        $this->enforce_preset_throttle();

        if ( 'taxonomy' === $scope ) {
            $map = PressHub_AI_Preset_Store::get_taxonomy_presets();
            if ( $value === '' ) {
                unset( $map[ $key ] );
            } else {
                $map[ $key ] = $value;
            }
            $saved = PressHub_AI_Preset_Store::save_taxonomy_presets( $map );
        } else {
            $map = PressHub_AI_Preset_Store::get_role_presets();
            if ( $value === '' ) {
                unset( $map[ $key ] );
            } else {
                $map[ $key ] = $value;
            }
            $saved = PressHub_AI_Preset_Store::save_role_presets( $map );
        }

        $this->record_preset_throttle();
        wp_send_json_success( [
            'scope' => $scope,
            'key'   => $key,
            'value' => $saved[ $key ] ?? '',
        ] );
    }

    /**
     * Whether a slug names an enabled plugin-default preset.
     */
    private function plugin_default_is_enabled( string $slug ): bool {
        foreach ( PressHub_AI_Preset_Store::get_plugin_defaults() as $preset ) {
            if ( $preset['slug'] === $slug ) {
                return (bool) $preset['enabled'];
            }
        }
        return false;
    }

    /**
     * Whether a slug names an enabled, selectable preset for this author.
     */
    private function preset_slug_is_selectable( int $user_id, string $slug ): bool {
        foreach ( PressHub_AI_Preset_Store::get_author_presets( $user_id ) as $preset ) {
            if ( $preset['slug'] === $slug && $preset['enabled'] ) {
                return true;
            }
        }
        $disabled = PressHub_AI_Preset_Store::get_disabled_defaults( $user_id );
        foreach ( PressHub_AI_Preset_Store::get_plugin_defaults() as $preset ) {
            if ( $preset['slug'] === $slug && $preset['enabled'] && ! in_array( $slug, $disabled, true ) ) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------
    // Daily News Briefing & AI Podcast — AJAX Handlers (Task 6)
    // ------------------------------------------------------------------

    /**
     * Capability required for Daily Briefing Hub actions (Editors and above).
     */
    private function briefing_capability(): string {
        if ( class_exists( 'PressHub_AI_Briefing_Admin' ) && method_exists( 'PressHub_AI_Briefing_Admin', 'capability' ) ) {
            return PressHub_AI_Briefing_Admin::capability();
        }
        return PressHub_Capabilities::briefing();
    }

    /**
     * AJAX: presshub_ai_briefing_get_status — returns status for all 4 pipeline stages.
     */
    public function briefing_get_status() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( $this->briefing_capability() ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : ( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' ) );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
        }

        $edition = isset( $_POST['edition'] ) && 'noon' === sanitize_key( wp_unslash( $_POST['edition'] ) ) ? 'noon' : 'morning';

        require_once __DIR__ . '/class-briefing-admin.php';
        $admin  = new PressHub_AI_Briefing_Admin();
        $status = $admin->get_briefing_status( $date, $edition );

        wp_send_json_success( $status );
    }

    /**
     * AJAX: presshub_ai_briefing_run_harvest — triggers morning Greek news scraping.
     */
    public function briefing_run_harvest() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( $this->briefing_capability() ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        require_once __DIR__ . '/class-settings-storage.php';
        $budget = PressHub_AI_Settings_Storage::get_harvest_time_budget();

        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( (int) $budget + 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            wp_raise_memory_limit( 'admin' );
        }

        $date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : ( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' ) );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
        }

        $edition   = isset( $_POST['edition'] ) && 'noon' === sanitize_key( wp_unslash( $_POST['edition'] ) ) ? 'noon' : 'morning';
        $source_id = isset( $_POST['source_id'] ) ? sanitize_text_field( wp_unslash( $_POST['source_id'] ) ) : '';

        try {
            require_once __DIR__ . '/class-news-harvester.php';
            require_once __DIR__ . '/class-settings.php';
            require_once __DIR__ . '/class-settings-storage.php';

            $sources   = PressHub_AI_Settings_Storage::get_briefing_sources();
            $harvester = new PressHub_AI_News_Harvester();

            if ( ! empty( $source_id ) ) {
                $target_source = null;
                $normalized    = PressHub_AI_Settings_Storage::normalize_sources( $sources );
                foreach ( $normalized as $src ) {
                    if ( ( $src['id'] ?? '' ) === $source_id || ( $src['url'] ?? '' ) === $source_id ) {
                        $target_source = $src;
                        break;
                    }
                }
                if ( empty( $target_source ) ) {
                    $target_source = $source_id;
                }
                $result = $harvester->harvest_source( $target_source, $date, $budget, $edition );
            } else {
                $result = $harvester->harvest_all( $sources, $date, $budget, $edition );
            }

            wp_send_json_success( $result );
        } catch ( \Throwable $e ) {
            if ( $e instanceof \RuntimeException && 0 === strpos( $e->getMessage(), 'wp_send_json' ) ) {
                throw $e;
            }
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( 'Unhandled exception during news harvest: ' . $e->getMessage(), [
                    'exception' => $e->getMessage(),
                    'trace'     => $e->getTraceAsString(),
                    'date'      => $date,
                    'source_id' => $source_id,
                ] );
            }

            wp_send_json_error( [
                'message'   => sprintf( /* translators: %s: error message. */ __( 'Scrape failed: %s', 'presshub-ai-editor' ), $e->getMessage() ),
                'exception' => $e->getMessage(),
                'date'      => $date,
            ] );
        }
    }

    /**
     * AJAX: presshub_ai_briefing_run_harvest_source — triggers harvesting for a single source.
     */
    public function briefing_run_harvest_source() {
        return $this->briefing_run_harvest();
    }

    /**
     * AJAX: presshub_ai_briefing_run_curation — triggers text story curation agent.
     */
    public function briefing_run_curation() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( $this->briefing_capability() ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : ( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' ) );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
        }

        $edition   = isset( $_POST['edition'] ) && 'noon' === sanitize_key( wp_unslash( $_POST['edition'] ) ) ? 'noon' : 'morning';
        $preset_id = isset( $_POST['preset_id'] ) ? sanitize_text_field( wp_unslash( $_POST['preset_id'] ) ) : (string) get_option( 'presshub_ai_briefing_text_preset', '' );

        $selected_articles = [];
        if ( isset( $_POST['selected_articles'] ) ) {
            if ( is_array( $_POST['selected_articles'] ) ) {
                foreach ( (array) wp_unslash( $_POST['selected_articles'] ) as $item ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
                    if ( is_numeric( $item ) ) {
                        $selected_articles[] = (int) $item;
                    } elseif ( is_string( $item ) && '' !== trim( $item ) ) {
                        $selected_articles[] = sanitize_text_field( wp_unslash( $item ) );
                    }
                }
            } elseif ( is_string( $_POST['selected_articles'] ) && '' !== trim( $_POST['selected_articles'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
                $raw_items = explode( ',', sanitize_text_field( wp_unslash( $_POST['selected_articles'] ) ) );
                foreach ( $raw_items as $item ) {
                    $item = trim( $item );
                    if ( '' !== $item ) {
                        $selected_articles[] = is_numeric( $item ) ? (int) $item : $item;
                    }
                }
            }
        }

        $this->enforce_rate_limit();

        require_once __DIR__ . '/class-settings-storage.php';
        $budget = PressHub_AI_Settings_Storage::get_curation_time_budget();

        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( (int) $budget + 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            wp_raise_memory_limit( 'admin' );
        }

        try {
            require_once __DIR__ . '/class-news-curator.php';
            $curator = new PressHub_AI_News_Curator();
            $result  = $curator->generate_briefing( $date, null, $preset_id, $selected_articles, $edition );

            if ( is_wp_error( $result ) ) {
                wp_send_json_error( $result->get_error_message() );
            }

            $this->record_rate_limit();
            wp_send_json_success( $result );
        } catch ( \Throwable $e ) {
            if ( $e instanceof \RuntimeException && 0 === strpos( $e->getMessage(), 'wp_send_json' ) ) {
                throw $e;
            }
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( 'Unhandled exception during text story curation: ' . $e->getMessage(), [
                    'exception' => $e->getMessage(),
                    'trace'     => $e->getTraceAsString(),
                    'date'      => $date,
                    'preset_id' => $preset_id,
                ] );
            }

            wp_send_json_error( [
                'message'   => sprintf( /* translators: %s: error message. */ __( 'Text curation failed: %s', 'presshub-ai-editor' ), $e->getMessage() ),
                'exception' => $e->getMessage(),
                'date'      => $date,
            ] );
        }
    }

    /**
     * Alias for briefing_run_curation().
     */
    public function briefing_curate_text() {
        return $this->briefing_run_curation();
    }

    /**
     * AJAX: presshub_ai_briefing_run_script — triggers podcast dialogue script generation.
     */
    public function briefing_run_script() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( $this->briefing_capability() ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : ( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' ) );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
        }

        $edition   = isset( $_POST['edition'] ) && 'noon' === sanitize_key( wp_unslash( $_POST['edition'] ) ) ? 'noon' : 'morning';
        $preset_id = isset( $_POST['preset_id'] ) ? sanitize_text_field( wp_unslash( $_POST['preset_id'] ) ) : (string) get_option( 'presshub_ai_briefing_podcast_preset', '' );
        $duration  = isset( $_POST['duration'] ) ? sanitize_text_field( wp_unslash( $_POST['duration'] ) ) : (string) get_option( 'presshub_ai_briefing_target_duration', '5_min' );

        $context_mode = isset( $_POST['context_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['context_mode'] ) ) : 'curated_briefing';
        if ( ! in_array( $context_mode, [ 'curated_briefing', 'harvested_articles' ], true ) ) {
            $context_mode = 'curated_briefing';
        }

        $selected_articles = [];
        if ( isset( $_POST['selected_articles'] ) ) {
            if ( is_array( $_POST['selected_articles'] ) ) {
                foreach ( (array) wp_unslash( $_POST['selected_articles'] ) as $item ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
                    if ( is_numeric( $item ) ) {
                        $selected_articles[] = (int) $item;
                    } elseif ( is_string( $item ) && '' !== trim( $item ) ) {
                        $selected_articles[] = sanitize_text_field( wp_unslash( $item ) );
                    }
                }
            } elseif ( is_string( $_POST['selected_articles'] ) && '' !== trim( $_POST['selected_articles'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
                $raw_items = explode( ',', sanitize_text_field( wp_unslash( $_POST['selected_articles'] ) ) );
                foreach ( $raw_items as $item ) {
                    $item = trim( $item );
                    if ( '' !== $item ) {
                        $selected_articles[] = is_numeric( $item ) ? (int) $item : $item;
                    }
                }
            }
        }

        $this->enforce_rate_limit();

        require_once __DIR__ . '/class-settings-storage.php';
        $budget = PressHub_AI_Settings_Storage::get_curation_time_budget();

        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( (int) $budget + 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            wp_raise_memory_limit( 'admin' );
        }

        try {
            require_once __DIR__ . '/class-podcast-producer.php';
            // Run from the Hub: a queued script step for this edition is no longer needed.
            if ( function_exists( 'presshub_ai_clear_pending_briefing_step' ) ) {
                presshub_ai_clear_pending_briefing_step( $date, $edition, 'script', 0 );
            }
            // A generation still curating then does not queue the script again.
            if ( function_exists( 'presshub_ai_mark_briefing_step_started' ) ) {
                presshub_ai_mark_briefing_step_started( $date, $edition, 'script', 0 );
            }
            $producer = new PressHub_AI_Podcast_Producer();
            $result   = $producer->generate_dialogue_script( $date, null, $preset_id, $duration, $context_mode, $selected_articles, $edition );

            if ( is_wp_error( $result ) ) {
                wp_send_json_error( $result->get_error_message() );
            }

            $this->record_rate_limit();
            wp_send_json_success( $result );
        } catch ( \Throwable $e ) {
            if ( $e instanceof \RuntimeException && 0 === strpos( $e->getMessage(), 'wp_send_json' ) ) {
                throw $e;
            }
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( 'Unhandled exception during podcast script generation: ' . $e->getMessage(), [
                    'exception'    => $e->getMessage(),
                    'trace'        => $e->getTraceAsString(),
                    'date'         => $date,
                    'preset_id'    => $preset_id,
                    'duration'     => $duration,
                    'context_mode' => $context_mode,
                ] );
            }

            wp_send_json_error( [
                'message'   => sprintf( /* translators: %s: error message. */ __( 'Podcast script generation failed: %s', 'presshub-ai-editor' ), $e->getMessage() ),
                'exception' => $e->getMessage(),
                'date'      => $date,
            ] );
        }
    }

    /**
     * Alias for briefing_run_script().
     */
    public function briefing_generate_podcast() {
        return $this->briefing_run_script();
    }

    /**
     * AJAX: presshub_ai_briefing_save_script — saves edited podcast script text.
     */
    public function briefing_save_script() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( $this->briefing_capability() ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : ( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' ) );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
        }

        $edition = isset( $_POST['edition'] ) && 'noon' === sanitize_key( wp_unslash( $_POST['edition'] ) ) ? 'noon' : 'morning';

        $script = '';
        if ( isset( $_POST['script_b64'] ) && is_string( $_POST['script_b64'] ) ) {
            $raw_script = base64_decode( sanitize_text_field( wp_unslash( $_POST['script_b64'] ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes or encodes an API / transport payload, not obfuscating code.
            if ( false !== $raw_script ) {
                $script = (string) $raw_script;
            }
        } elseif ( isset( $_POST['script'] ) ) {
            $script = sanitize_textarea_field( wp_unslash( $_POST['script'] ) );
        }

        if ( empty( trim( $script ) ) ) {
            wp_send_json_error( __( 'Script cannot be empty.', 'presshub-ai-editor' ) );
        }

        require_once __DIR__ . '/class-podcast-producer.php';
        $producer = new PressHub_AI_Podcast_Producer();
        $saved    = $producer->save_script( $date, $script, '', 0, '', $edition );

        if ( ! $saved ) {
            wp_send_json_error( __( 'Failed to save podcast script to disk.', 'presshub-ai-editor' ) );
        }

        $turns = $producer->parse_script_turns( $script );

        wp_send_json_success( [
            'saved'       => true,
            'date'        => $date,
            'edition'     => $edition,
            'turns_count' => count( $turns ),
        ] );
    }

    /**
     * AJAX: presshub_ai_briefing_generate_audio — synthesizes podcast audio using Gemini TTS.
     */
    public function briefing_generate_audio() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( $this->briefing_capability() ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : ( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' ) );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
        }

        $edition = isset( $_POST['edition'] ) && 'noon' === sanitize_key( wp_unslash( $_POST['edition'] ) ) ? 'noon' : 'morning';

        $script = '';
        if ( isset( $_POST['script_b64'] ) && is_string( $_POST['script_b64'] ) ) {
            $raw_script = base64_decode( sanitize_text_field( wp_unslash( $_POST['script_b64'] ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes or encodes an API / transport payload, not obfuscating code.
            if ( false !== $raw_script ) {
                $script = (string) $raw_script;
            }
        } elseif ( isset( $_POST['script'] ) ) {
            $script = sanitize_textarea_field( wp_unslash( $_POST['script'] ) );
        }

        require_once __DIR__ . '/class-settings-storage.php';
        $budget = PressHub_AI_Settings_Storage::get_curation_audio_time_budget();

        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( (int) $budget + 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            wp_raise_memory_limit( 'admin' );
        }

        try {
            require_once __DIR__ . '/class-audio-synthesizer.php';
            // Run from the Hub: a queued audio step for this edition is no longer needed.
            if ( function_exists( 'presshub_ai_clear_pending_briefing_step' ) ) {
                presshub_ai_clear_pending_briefing_step( $date, $edition, 'audio', 0 );
            }
            $synthesizer = new PressHub_AI_Audio_Synthesizer();
            // Re-running an edition that already has its podcast post updates
            // that post: a new post would be published and sent to every
            // platform again.
            $existing_id = function_exists( 'presshub_ai_find_podcast_post_id' ) ? (int) presshub_ai_find_podcast_post_id( $date, $edition ) : 0;
            $result      = $synthesizer->synthesize_podcast( $date, $script, $edition, null, $existing_id );

            if ( is_wp_error( $result ) ) {
                wp_send_json_error( $result->get_error_message() );
            }

            wp_send_json_success( $result );
        } catch ( \Throwable $e ) {
            if ( $e instanceof \RuntimeException && 0 === strpos( $e->getMessage(), 'wp_send_json' ) ) {
                throw $e;
            }
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( 'Unhandled exception during podcast audio synthesis: ' . $e->getMessage(), [
                    'exception' => $e->getMessage(),
                    'trace'     => $e->getTraceAsString(),
                    'date'      => $date,
                ] );
            }

            wp_send_json_error( [
                'message'   => sprintf( /* translators: %s: error message. */ __( 'Audio synthesis failed: %s', 'presshub-ai-editor' ), $e->getMessage() ),
                'exception' => $e->getMessage(),
                'date'      => $date,
            ] );
        }
    }

    /**
     * AJAX: presshub_ai_regenerate_podcast_audio — regenerates podcast audio from corrected dialogue script.
     */
    public function regenerate_podcast_audio() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( $this->briefing_capability() ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied. Editors and above only.', 'presshub-ai-editor' ) ], 403 );
        }

        $post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
        $script  = isset( $_POST['script'] ) ? wp_unslash( $_POST['script'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.

        if ( empty( $post_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Missing post ID.', 'presshub-ai-editor' ) ], 400 );
        }

        if ( empty( trim( $script ) ) ) {
            wp_send_json_error( [ 'message' => __( 'Dialogue script cannot be empty.', 'presshub-ai-editor' ) ], 400 );
        }

        require_once __DIR__ . '/class-settings-storage.php';
        $budget = PressHub_AI_Settings_Storage::get_curation_audio_time_budget();

        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( (int) $budget + 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            wp_raise_memory_limit( 'admin' );
        }

        try {
            require_once __DIR__ . '/class-audio-synthesizer.php';
            $synthesizer = new PressHub_AI_Audio_Synthesizer();
            $result      = $synthesizer->regenerate_podcast_for_post( $post_id, $script );

            if ( is_wp_error( $result ) ) {
                wp_send_json_error( [ 'message' => $result->get_error_message() ], 500 );
            }

            wp_send_json_success( [
                'message'       => __( 'Podcast audio successfully regenerated and post updated!', 'presshub-ai-editor' ),
                'post_id'       => $post_id,
                'audio_url'     => $result['audio_url'] ?? '',
                'attachment_id' => $result['attachment_id'] ?? 0,
            ] );
        } catch ( \Throwable $e ) {
            if ( $e instanceof \RuntimeException && 0 === strpos( $e->getMessage(), 'wp_send_json' ) ) {
                throw $e;
            }
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( 'Unhandled exception during podcast audio regeneration: ' . $e->getMessage(), [
                    'exception' => $e->getMessage(),
                    'post_id'   => $post_id,
                ] );
            }
            wp_send_json_error( [ 'message' => sprintf( /* translators: %s: error message. */ __( 'Audio regeneration failed: %s', 'presshub-ai-editor' ), $e->getMessage() ) ], 500 );
        }
    }

    /**
     * AJAX: presshub_ai_briefing_upload — merges uploaded documents or pasted notes into daily pool.
     */
    public function briefing_upload() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( $this->briefing_capability() ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : ( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' ) );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
        }

        $edition = isset( $_POST['edition'] ) && 'noon' === sanitize_key( wp_unslash( $_POST['edition'] ) ) ? 'noon' : 'morning';
        $source  = isset( $_POST['source'] ) ? sanitize_text_field( wp_unslash( $_POST['source'] ) ) : __( 'Manual Upload', 'presshub-ai-editor' );
        $title   = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
        $content = isset( $_POST['content'] ) ? sanitize_textarea_field( wp_unslash( $_POST['content'] ) ) : '';
        $url     = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';

        $articles_to_merge = [];

        // 1. Text notes if present
        if ( ! empty( trim( $content ) ) || ! empty( trim( $title ) ) ) {
            $articles_to_merge[] = [
                'title'   => ! empty( trim( $title ) ) ? $title : __( 'Χειροκίνητη Σημείωση', 'presshub-ai-editor' ),
                'content' => $content,
                'source'  => ! empty( trim( $source ) ) ? $source : __( 'Manual Upload', 'presshub-ai-editor' ),
                'url'     => $url,
            ];
        }

        // 2. Uploaded files (PDF, DOCX, TXT)
        if ( ! empty( $_FILES['files'] ) && is_array( $_FILES['files']['name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
            require_once ABSPATH . 'wp-admin/includes/file.php';
            $files = $_FILES['files']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
            $allowed_extensions = [ 'pdf', 'docx', 'txt' ];
            $max_file_size      = 25 * 1024 * 1024; // 25 MB

            foreach ( $files['name'] as $key => $filename ) {
                if ( empty( $filename ) ) {
                    continue;
                }
                $file = [
                    'name'     => $files['name'][ $key ],
                    'type'     => $files['type'][ $key ],
                    'tmp_name' => $files['tmp_name'][ $key ],
                    'error'    => $files['error'][ $key ],
                    'size'     => $files['size'][ $key ],
                ];

                $filetype = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
                $ext      = strtolower( (string) ( $filetype['ext'] ?? pathinfo( $filename, PATHINFO_EXTENSION ) ) );
                if ( ! in_array( $ext, $allowed_extensions, true ) ) {
                    wp_send_json_error( sprintf( /* translators: %s: ext. */ __( 'Unsupported file type "%s". Allowed: PDF, DOCX, TXT.', 'presshub-ai-editor' ), $ext ) );
                }
                if ( (int) $file['size'] > $max_file_size ) {
                    wp_send_json_error( __( 'File exceeds the 25 MB limit.', 'presshub-ai-editor' ) );
                }

                $file_title = pathinfo( $filename, PATHINFO_FILENAME );
                $extracted_text = '';
                if ( 'txt' === $ext && file_exists( $file['tmp_name'] ) ) {
                    $extracted_text = (string) @file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- failure is handled by the return value.
                }

                $articles_to_merge[] = [
                    'title'   => $file_title,
                    'content' => $extracted_text ?: sprintf( /* translators: %s: filename. */ __( 'Attached file: %s', 'presshub-ai-editor' ), $filename ),
                    'source'  => ! empty( trim( $source ) ) ? $source : __( 'Manual Upload', 'presshub-ai-editor' ),
                    'url'     => '',
                ];
            }
        }

        if ( empty( $articles_to_merge ) ) {
            wp_send_json_error( __( 'No article content or files provided.', 'presshub-ai-editor' ) );
        }

        require_once __DIR__ . '/class-news-harvester.php';
        $harvester = new PressHub_AI_News_Harvester();
        $result    = $harvester->handle_manual_upload( $articles_to_merge, $date, $edition );
        wp_send_json_success( $result );
    }

    /**
     * AJAX: presshub_ai_memory_build_digest — build or retry daily memory digest for a post.
     */
    public function memory_build_digest() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( $this->briefing_capability() ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
        $force   = ! empty( $_POST['force'] );

        if ( $post_id <= 0 ) {
            $date    = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '';
            $edition = ( isset( $_POST['edition'] ) && 'noon' === sanitize_key( wp_unslash( $_POST['edition'] ) ) ) ? 'noon' : 'morning';
            if ( ! empty( $date ) && class_exists( 'PressHub_AI_Briefing_Admin' ) ) {
                $admin = new PressHub_AI_Briefing_Admin();
                $post  = $admin->find_briefing_post( $date, 'text', $edition );
                if ( $post && ! empty( $post->ID ) ) {
                    $post_id = (int) $post->ID;
                }
            }
        }

        if ( $post_id <= 0 ) {
            wp_send_json_error( __( 'Invalid or missing briefing post ID.', 'presshub-ai-editor' ) );
        }

        require_once __DIR__ . '/class-memory-digest-builder.php';
        $res = PressHub_AI_Memory_Digest_Builder::build_for_post( $post_id, null, $force );

        if ( is_wp_error( $res ) ) {
            wp_send_json_error( [
                'message' => $res->get_error_message(),
                'code'    => $res->get_error_code(),
            ] );
        }

        wp_send_json_success( $res );
    }

    /**
     * AJAX: presshub_ai_memory_start_backfill — start backfilling daily memory digests.
     */
    public function memory_start_backfill() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( $this->briefing_capability() ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        $from  = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
        $to    = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
        $force = ! empty( $_POST['force'] );

        require_once __DIR__ . '/class-memory-digest-builder.php';
        $state = PressHub_AI_Memory_Digest_Builder::start_backfill( $from, $to, $force );

        if ( is_wp_error( $state ) ) {
            wp_send_json_error( [
                'message' => $state->get_error_message(),
                'code'    => $state->get_error_code(),
            ] );
        }

        wp_send_json_success( $state );
    }

    /**
     * AJAX: presshub_ai_memory_backfill_status — get status of active or last backfill.
     */
    public function memory_backfill_status() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( $this->briefing_capability() ) ) {
            wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) );
        }

        require_once __DIR__ . '/class-memory-digest-builder.php';
        $state = get_option( PressHub_AI_Memory_Digest_Builder::BACKFILL_STATE_OPTION, null );

        wp_send_json_success( [ 'state' => $state ] );
    }

    /**
     * AJAX: presshub_ai_preview_tts_payload — builds and returns the JSON payload for inspection.
     */
    public function preview_tts_payload(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( $this->briefing_capability() ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        require_once __DIR__ . '/class-settings-storage.php';
        require_once __DIR__ . '/class-api-client.php';

        $text               = isset( $_POST['text'] ) ? wp_unslash( $_POST['text'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
        $speaker1           = isset( $_POST['speaker1'] ) ? sanitize_text_field( wp_unslash( $_POST['speaker1'] ) ) : PressHub_AI_Settings_Storage::get_voice_female();
        $speaker2           = isset( $_POST['speaker2'] ) ? sanitize_text_field( wp_unslash( $_POST['speaker2'] ) ) : PressHub_AI_Settings_Storage::get_voice_male();
        $speed              = isset( $_POST['speed'] ) ? floatval( $_POST['speed'] ) : PressHub_AI_Settings_Storage::get_voice_speed();
        $pitch              = isset( $_POST['pitch'] ) ? floatval( $_POST['pitch'] ) : PressHub_AI_Settings_Storage::get_voice_pitch();
        $style              = isset( $_POST['style'] ) ? sanitize_key( wp_unslash( $_POST['style'] ) ) : PressHub_AI_Settings_Storage::get_briefing_tts_style();
        $custom_style       = isset( $_POST['custom_style'] ) ? sanitize_text_field( wp_unslash( $_POST['custom_style'] ) ) : PressHub_AI_Settings_Storage::get_briefing_tts_custom_style();
        $payload_mode       = isset( $_POST['payload_mode'] ) ? sanitize_key( wp_unslash( $_POST['payload_mode'] ) ) : PressHub_AI_Settings_Storage::get_briefing_tts_payload_mode();
        $system_instruction = isset( $_POST['system_instruction'] ) ? wp_unslash( $_POST['system_instruction'] ) : PressHub_AI_Settings_Storage::get_briefing_tts_system_instruction(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
        $two_hosts          = ! empty( $_POST['two_hosts'] ) && '0' !== $_POST['two_hosts'] && 'false' !== $_POST['two_hosts'];

        if ( '' === trim( $text ) ) {
            if ( $two_hosts ) {
                $text = "Ομιλητής 1: Καλημέρα σας. Ξεκινάμε με τις σημαντικότερες ειδήσεις της ημέρας.\nΟμιλητής 2: Πράγματι, στο επίκεντρο βρίσκονται οι τελευταίες οικονομικές και πολιτικές εξελίξεις.";
            } else {
                $text = "Καλημέρα σας. Μεταδίδουμε τις κυριότερες ειδήσεις της ημέρας σε άμεση και υπεύθυνη ενημέρωση.";
            }
        }

        $multi_speakers = [];
        if ( $two_hosts ) {
            $multi_speakers = [
                [
                    'speaker'     => 'Presenter 1',
                    'voiceConfig' => [
                        'prebuiltVoiceConfig' => [ 'voiceName' => $speaker1 ],
                    ],
                ],
                [
                    'speaker'     => 'Presenter 2',
                    'voiceConfig' => [
                        'prebuiltVoiceConfig' => [ 'voiceName' => $speaker2 ],
                    ],
                ],
            ];
        }

        $used_style = ( 'custom' === $style && ! empty( $custom_style ) ) ? $custom_style : $style;

        $client  = new PressHub_AI_API_Client();
        $payload = $client->build_gemini_tts_request_body(
            $text,
            $speaker1,
            $two_hosts,
            $multi_speakers,
            $used_style,
            $speed,
            $pitch,
            $payload_mode,
            $system_instruction
        );

        $json_formatted = wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

        wp_send_json_success( [
            'payload'        => $payload,
            'json_formatted' => $json_formatted,
            'meta'           => [
                'payload_mode' => $payload_mode,
                'speaker1'     => $speaker1,
                'speaker2'     => $speaker2,
                'two_hosts'    => $two_hosts,
                'speed'        => $speed,
                'pitch'        => $pitch,
                'style'        => $style,
            ],
        ] );
    }

    /**
     * AJAX: presshub_ai_test_tts_synthesis — runs a live synthesis test against the Gemini endpoint.
     */
    public function test_tts_synthesis(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( $this->briefing_capability() ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        require_once __DIR__ . '/class-settings-storage.php';
        require_once __DIR__ . '/class-api-client.php';

        $text               = isset( $_POST['text'] ) ? wp_unslash( $_POST['text'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
        $speaker1           = isset( $_POST['speaker1'] ) ? sanitize_text_field( wp_unslash( $_POST['speaker1'] ) ) : PressHub_AI_Settings_Storage::get_voice_female();
        $speaker2           = isset( $_POST['speaker2'] ) ? sanitize_text_field( wp_unslash( $_POST['speaker2'] ) ) : PressHub_AI_Settings_Storage::get_voice_male();
        $speed              = isset( $_POST['speed'] ) ? floatval( $_POST['speed'] ) : PressHub_AI_Settings_Storage::get_voice_speed();
        $pitch              = isset( $_POST['pitch'] ) ? floatval( $_POST['pitch'] ) : PressHub_AI_Settings_Storage::get_voice_pitch();
        $style              = isset( $_POST['style'] ) ? sanitize_key( wp_unslash( $_POST['style'] ) ) : PressHub_AI_Settings_Storage::get_briefing_tts_style();
        $custom_style       = isset( $_POST['custom_style'] ) ? sanitize_text_field( wp_unslash( $_POST['custom_style'] ) ) : PressHub_AI_Settings_Storage::get_briefing_tts_custom_style();
        $payload_mode       = isset( $_POST['payload_mode'] ) ? sanitize_key( wp_unslash( $_POST['payload_mode'] ) ) : PressHub_AI_Settings_Storage::get_briefing_tts_payload_mode();
        $system_instruction = isset( $_POST['system_instruction'] ) ? wp_unslash( $_POST['system_instruction'] ) : PressHub_AI_Settings_Storage::get_briefing_tts_system_instruction(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
        $two_hosts          = ! empty( $_POST['two_hosts'] ) && '0' !== $_POST['two_hosts'] && 'false' !== $_POST['two_hosts'];

        if ( '' === trim( $text ) ) {
            if ( $two_hosts ) {
                $text = "Ομιλητής 1: Καλημέρα σας. Ξεκινάμε με τις σημαντικότερες ειδήσεις της ημέρας.\nΟμιλητής 2: Πράγματι, στο επίκεντρο βρίσκονται οι τελευταίες οικονομικές και πολιτικές εξελίξεις.";
            } else {
                $text = "Καλημέρα σας. Μεταδίδουμε τις κυριότερες ειδήσεις της ημέρας σε άμεση και υπεύθυνη ενημέρωση.";
            }
        }

        // 2.89.0: the test speaks the saved pronunciation list too, so a new line can be tried.
        if ( ! class_exists( 'PressHub_AI_TTS_Pronunciations' ) ) {
            require_once __DIR__ . '/class-tts-pronunciations.php';
        }
        $text = PressHub_AI_TTS_Pronunciations::apply( $text );

        $client = new PressHub_AI_API_Client();
        $result = $client->test_synthesize_speech( [
            'text'               => $text,
            'speaker1'           => $speaker1,
            'speaker2'           => $speaker2,
            'two_hosts'          => $two_hosts,
            'speed'              => $speed,
            'pitch'              => $pitch,
            'style'              => $style,
            'custom_style'       => $custom_style,
            'payload_mode'       => $payload_mode,
            'system_instruction' => $system_instruction,
        ] );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [
                'message' => $result->get_error_message(),
                'code'    => $result->get_error_code(),
            ] );
        }

        wp_send_json_success( $result );
    }

    /**
     * AJAX handler: save all PressHub AI settings cleanly and securely.
     */
    public function save_settings(): void {
        try {
            check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

            $cap = PressHub_Capabilities::manage();
            if ( ! current_user_can( $cap ) ) {
                wp_send_json_error( [ 'message' => __( 'Insufficient permissions to manage PressHub AI settings.', 'presshub-ai-editor' ) ], 403 );
            }

            $post_data = $_POST;
            if ( isset( $_POST['payload_b64'] ) && is_string( $_POST['payload_b64'] ) ) {
                $raw_json = base64_decode( wp_unslash( $_POST['payload_b64'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- raw payload (content, JSON or file upload); validated and sanitized when parsed below; base64 here is a transport encoding, not obfuscation.
                if ( false !== $raw_json ) {
                    $decoded = json_decode( $raw_json, true );
                    if ( is_array( $decoded ) ) {
                        $post_data = array_merge( $post_data, $decoded );
                    }
                }
            } elseif ( isset( $_POST['payload'] ) && is_string( $_POST['payload'] ) ) {
                $decoded = json_decode( wp_unslash( $_POST['payload'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
                if ( is_array( $decoded ) ) {
                    $post_data = array_merge( $post_data, $decoded );
                }
            } elseif ( isset( $_POST['settings'] ) && is_string( $_POST['settings'] ) ) {
                parse_str( $_POST['settings'], $parsed ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
                if ( is_array( $parsed ) ) {
                    $post_data = array_merge( $post_data, $parsed );
                }
            }

            require_once __DIR__ . '/class-settings.php';
            require_once __DIR__ . '/class-settings-storage.php';
            require_once __DIR__ . '/class-logger.php';

            PressHub_AI_Logger::debug( 'AJAX save_settings request received', [ 'raw_keys' => array_keys( $post_data ) ] );

            $GLOBALS['presshub_ai_save_post_data'] = $_POST;
            // #233: which options to write, their sanitizers and the checkbox /
            // secret handling all come from the settings registry, shared with
            // the per-tab save below and with options.php.
            $result      = PressHub_Settings_Registry::save_posted( 'ai', '', $post_data );
            $processed   = $result['saved_keys'];
            $saved_count = $result['count'];

            $saved_github       = (string) get_option( 'presshub_ai_github_token', '' );

            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::info( sprintf( 'Settings successfully saved (%d options updated)', $saved_count ), [
                    'user_id'   => get_current_user_id(),
                    'processed' => $processed,
                ] );
            }

            if ( class_exists( 'PressHub_AI_Settings_Storage' ) ) {
                PressHub_AI_Settings_Storage::log_settings_saved( $processed, $saved_count );
            }
        } catch ( Throwable $t ) {
            if ( $t instanceof RuntimeException && 0 === strpos( $t->getMessage(), 'wp_send_json' ) ) {
                throw $t;
            }
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( 'Exception in save_settings: ' . $t->getMessage(), [
                    'file' => basename( $t->getFile() ),
                    'line' => $t->getLine(),
                ] );
            }
            wp_send_json_error( [
                'message' => 'Error saving settings: ' . $t->getMessage() . ' (' . basename( $t->getFile() ) . ':' . $t->getLine() . ')'
            ], 500 );
        }

        wp_send_json_success( [
            'message' => sprintf( /* translators: %d: saved count. */ __( 'Settings saved successfully (%d options updated).', 'presshub-ai-editor' ), $saved_count ),
            'sources' => PressHub_AI_Settings_Storage::get_briefing_sources(),
            'masks'   => [
                'github_token'     => PressHub_AI_Settings::mask_key( $saved_github ),
            ],
        ] );
    }

    /**
     * AJAX handler: save PressHub AI settings for a specific tab / section.
     */
    public function save_settings_section(): void {
        try {
            check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

            $cap = PressHub_Capabilities::manage();
            if ( ! current_user_can( $cap ) ) {
                wp_send_json_error( [ 'message' => __( 'Insufficient permissions to manage PressHub AI settings.', 'presshub-ai-editor' ) ], 403 );
            }

            $tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';
            if ( empty( $tab ) && isset( $_POST['section'] ) ) {
                $tab = sanitize_key( wp_unslash( $_POST['section'] ) );
            }

            $post_data = $_POST;
            if ( isset( $_POST['payload_b64'] ) && is_string( $_POST['payload_b64'] ) ) {
                $raw_json = base64_decode( wp_unslash( $_POST['payload_b64'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- raw payload (content, JSON or file upload); validated and sanitized when parsed below; base64 here is a transport encoding, not obfuscation.
                if ( false !== $raw_json ) {
                    $decoded = json_decode( $raw_json, true );
                    if ( is_array( $decoded ) ) {
                        $post_data = array_merge( $post_data, $decoded );
                    }
                }
            } elseif ( isset( $_POST['payload'] ) && is_string( $_POST['payload'] ) ) {
                $decoded = json_decode( wp_unslash( $_POST['payload'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
                if ( is_array( $decoded ) ) {
                    $post_data = array_merge( $post_data, $decoded );
                }
            } elseif ( isset( $_POST['settings'] ) && is_string( $_POST['settings'] ) ) {
                parse_str( $_POST['settings'], $parsed ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
                if ( is_array( $parsed ) ) {
                    $post_data = array_merge( $post_data, $parsed );
                }
            }

            $saved = $this->perform_section_save( $tab, $post_data, 'ajax' );
            if ( ! $saved['ok'] ) {
                $error = [ 'message' => $saved['message'] ];
                if ( $saved['field_errors'] ) {
                    $error['field_errors'] = $saved['field_errors'];
                }
                wp_send_json_error( $error, 200 === $saved['status'] ? null : $saved['status'] );
            }
            $saved_keys           = $saved['saved_keys'];
            $saved_count          = $saved['count'];
            $model_warnings       = $saved['model_warnings'];
            $model_warning_fields = $saved['model_warning_fields'];
            $saved_github         = (string) get_option( 'presshub_ai_github_token', '' );
        } catch ( Throwable $t ) {
            if ( $t instanceof RuntimeException && 0 === strpos( $t->getMessage(), 'wp_send_json' ) ) {
                throw $t;
            }
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( 'Exception in save_settings_section: ' . $t->getMessage(), [
                    'file' => basename( $t->getFile() ),
                    'line' => $t->getLine(),
                ] );
            }
            wp_send_json_error( [
                'message' => 'Error saving section settings: ' . $t->getMessage() . ' (' . basename( $t->getFile() ) . ':' . $t->getLine() . ')'
            ], 500 );
        }

        wp_send_json_success( [
            'message'    => __( 'Settings saved successfully.', 'presshub-ai-editor' ),
            'tab'        => $tab,
            'saved_keys'     => $saved_keys,
            'count'          => $saved_count,
            'model_warnings' => $model_warnings,
            'model_warning_fields' => (object) $model_warning_fields,
            'sources'        => PressHub_AI_Settings_Storage::get_briefing_sources(),
            'masks'      => [
                'github_token'     => PressHub_AI_Settings::mask_key( $saved_github ),
            ],
        ] );
    }

    /**
     * The one section save behind the AJAX Save and the no-JS form (#246, #309 E2):
     * model check first (nothing is written when it refuses), then the section's
     * options only, across both option groups, then the audit event.
     *
     * @param array<string,mixed> $post_data Posted fields (unslashed for the no-JS form, JSON for AJAX).
     * @return array{ok:bool,status:int,message:string,field_errors:array,saved_keys:array,count:int,model_warnings:array,model_warning_fields:array}
     */
    public function perform_section_save( string $tab, array $post_data, string $via = 'ajax' ): array {
        $out = [
            'ok'                   => false,
            'status'               => 200,
            'message'              => '',
            'field_errors'         => [],
            'saved_keys'           => [],
            'count'                => 0,
            'model_warnings'       => [],
            'model_warning_fields' => [],
        ];
        require_once __DIR__ . '/class-settings.php';
        require_once __DIR__ . '/class-settings-storage.php';
        require_once __DIR__ . '/class-logger.php';

        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::debug( sprintf( 'Settings section save (%s) received for tab: %s', $via, $tab ), [ 'raw_keys' => array_keys( $post_data ) ] );
        }

        $GLOBALS['presshub_ai_save_post_data'] = $post_data;
        if ( class_exists( 'PressHub_Settings_Sections' ) && PressHub_Settings_Sections::exists( $tab ) ) {
            // #246: one Settings section, across both option groups. Social
            // sanitizers read their "_present" / "_remove" markers from $_POST.
            $with_social = current_user_can( PressHub_Capabilities::social() );
            $defs        = PressHub_Settings_Sections::definitions();
            if ( ! empty( $defs[ $tab ]['social'] ) && ! $with_social ) {
                $out['status']  = 403;
                $out['message'] = __( 'Insufficient permissions to manage PressHub Social settings.', 'presshub-ai-editor' );
                return $out;
            }
            foreach ( $post_data as $k => $v ) {
                if ( is_string( $k ) && ! isset( $_POST[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonces are verified in save_settings_section() and handle_section_post() before calling perform_section_save().
                    $_POST[ $k ] = $v;
                }
            }
            // #236: a model known to be the wrong type for its task is refused
            // before anything is written; an unknown one saves with a warning.
            require_once __DIR__ . '/class-model-tasks.php';
            $model_check = PressHub_Model_Tasks::validate( $post_data );
            if ( $model_check['errors'] ) {
                $out['message']      = __( 'Not saved. A model does not fit its task; see the fields listed above.', 'presshub-ai-editor' );
                $out['field_errors'] = $model_check['errors'];
                return $out;
            }
            // #429: the web search mode must match the Web research provider type.
            $search_errors = class_exists( 'PressHub_AI_Web_Search' ) ? PressHub_AI_Web_Search::validate_settings( $post_data ) : [];
            if ( $search_errors ) {
                $out['message']      = __( 'Not saved. The web search provider does not match its provider in AI models; see the field listed above.', 'presshub-ai-editor' );
                $out['field_errors'] = $search_errors;
                return $out;
            }
            // #474 S2b: the academic search contact email must be a valid address (Connections save only).
            $academic_errors = ( 'connections' === $tab && class_exists( 'PressHub_AI_Academic_Search' ) ) ? PressHub_AI_Academic_Search::validate_settings( $post_data ) : [];
            if ( $academic_errors ) {
                $out['message']      = __( 'Not saved. Enter a valid contact email for academic search; see the field listed above.', 'presshub-ai-editor' );
                $out['field_errors'] = $academic_errors;
                return $out;
            }
            // #513: a pasted export pull token shorter than 32 characters is refused before writing.
            if ( 'connections' === $tab && class_exists( 'PressHub_Social_Settings_Storage' ) && method_exists( 'PressHub_Social_Settings_Storage', 'validate_export_pull_token' ) ) {
                $export_token_errors = PressHub_Social_Settings_Storage::validate_export_pull_token( $post_data );
                if ( $export_token_errors ) {
                    $out['message']      = __( 'Not saved. The export pull token is too short; see the field listed above.', 'presshub-ai-editor' );
                    $out['field_errors'] = $export_token_errors;
                    return $out;
                }
            }
            // #434: research article minimum words must be less than maximum words.
            $topic_errors = class_exists( 'PressHub_AI_Research_Topic_Selector' ) ? PressHub_AI_Research_Topic_Selector::validate_settings( $post_data ) : [];
            if ( $topic_errors ) {
                $out['message']      = __( 'Not saved. The research article minimum length must be less than its maximum length; see the field listed above.', 'presshub-ai-editor' );
                $out['field_errors'] = $topic_errors;
                return $out;
            }
            // #445: an Approval Editor choice must be a WordPress user with the Daily Briefing permission.
            $approval_errors = class_exists( 'PressHub_AI_Journalist_Approval' ) ? PressHub_AI_Journalist_Approval::validate_settings( $post_data ) : [];
            if ( $approval_errors ) {
                $out['message']      = __( 'Not saved. The chosen Approval Editor is not a valid WordPress editor with the Daily Briefing permission; see the field listed above.', 'presshub-ai-editor' );
                $out['field_errors'] = $approval_errors;
                return $out;
            }
            // #447: the research article category must be 0 or an existing category.
            $research_errors = class_exists( 'PressHub_AI_Research_Articles' ) ? PressHub_AI_Research_Articles::validate_settings( $post_data ) : [];
            if ( $research_errors ) {
                $out['message']      = __( 'Not saved. The chosen research article category does not exist; see the field listed above.', 'presshub-ai-editor' );
                $out['field_errors'] = $research_errors;
                return $out;
            }
            // 2.105.2: a prompt over the limit is refused, never stored shortened.
            $prompt_errors = PressHub_AI_Settings_Storage::briefing_prompt_length_errors( $post_data );
            if ( $prompt_errors ) {
                $out['message']      = __( 'Not saved. A prompt is longer than the limit; see the fields listed above.', 'presshub-ai-editor' );
                $out['field_errors'] = $prompt_errors;
                return $out;
            }
            // #337: malformed daily roundup times are refused before anything is written.
            if ( array_key_exists( 'presshub_ai_social_trending_times', $post_data ) ) {
                $trending_times_error = PressHub_AI_Settings_Storage::trending_times_error( $post_data['presshub_ai_social_trending_times'] );
                if ( '' !== $trending_times_error ) {
                    $out['message']      = __( 'Not saved. A roundup time is not valid; see the field listed above.', 'presshub-ai-editor' );
                    $out['field_errors'] = [ 'presshub_ai_social_trending_times' => $trending_times_error ];
                    return $out;
                }
            }
            $warnings = $model_check['warnings'];
            if ( class_exists( 'PressHub_AI_Web_Search' ) ) {
                $warnings = array_merge( $warnings, PressHub_AI_Web_Search::warning_settings( $post_data ) );
            }
            foreach ( $warnings as $opt => $msg ) {
                $out['model_warnings'][] = PressHub_Model_Tasks::label_of( (string) $opt ) . ': ' . $msg;
            }
            $out['model_warning_fields'] = $warnings;
            if ( ! empty( $post_data['presshub_ai_research_approvers_present'] ) && ! array_key_exists( 'presshub_ai_research_approvers', $post_data ) ) {
                $post_data['presshub_ai_research_approvers'] = [];
            }
            $result = PressHub_Settings_Registry::save_section( $tab, $post_data, $with_social );
        } else {
            // #233: the registry decides which options belong to this tab, so a
            // tab's Save never writes (or zeroes) another tab's options. The no-JS
            // form only ever posts a Settings section.
            if ( 'ajax' !== $via || ( '' !== $tab && ! PressHub_Settings_Registry::options_map( 'ai', $tab ) ) ) {
                $out['status']  = 400;
                $out['message'] = __( 'Unknown settings section.', 'presshub-ai-editor' );
                return $out;
            }
            $result = PressHub_Settings_Registry::save_posted( 'ai', $tab, $post_data );
        }
        $out['ok']         = true;
        $out['saved_keys'] = $result['saved_keys'];
        $out['count']      = $result['count'];

        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( sprintf( 'Settings section "%s" successfully saved (%d options updated)', $tab, $out['count'] ), [
                'user_id'    => get_current_user_id(),
                'saved_keys' => $out['saved_keys'],
                'tab'        => $tab,
                'via'        => $via,
            ] );
        }
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            PressHub_AI_Settings_Storage::log_settings_saved( $out['saved_keys'], $out['count'], $tab ?: 'settings' );
        }
        return $out;
    }

    /**
     * admin-post: the Settings form submitted without JavaScript (#309, E2).
     * Saves the one section on screen, like the AJAX Save, then returns to it.
     */
    public function handle_section_post(): void {
        $tab = isset( $_POST['presshub_settings_section'] ) ? sanitize_key( wp_unslash( $_POST['presshub_settings_section'] ) ) : '';
        check_admin_referer( PressHub_Settings_Sections::post_nonce( $tab ) );
        if ( ! current_user_can( PressHub_Capabilities::manage() ) ) {
            wp_die( esc_html__( 'Insufficient permissions to manage PressHub AI settings.', 'presshub-ai-editor' ), '', [ 'response' => 403 ] );
        }
        $post_data = wp_unslash( $_POST );
        $post_data = is_array( $post_data ) ? $post_data : [];
        unset( $post_data['action'], $post_data['_wpnonce'], $post_data['_wp_http_referer'], $post_data['presshub_settings_section'] );

        try {
            $saved = $this->perform_section_save( $tab, $post_data, 'form' );
        } catch ( Throwable $t ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( 'Exception in handle_section_post: ' . $t->getMessage(), [ 'file' => basename( $t->getFile() ), 'line' => $t->getLine() ] );
            }
            $saved = [ 'ok' => false, 'message' => __( 'Not saved: an error occurred. See the PressHub log.', 'presshub-ai-editor' ), 'field_errors' => [], 'model_warnings' => [] ];
        }
        // A refusal for rights or an unknown section cannot be shown on that
        // section (the user cannot open it): say so here, as the capability check does.
        if ( empty( $saved['ok'] ) && in_array( (int) ( $saved['status'] ?? 200 ), [ 400, 403 ], true ) ) {
            wp_die( esc_html( (string) $saved['message'] ), '', [ 'response' => (int) $saved['status'] ] );
        }
        set_transient( PressHub_Settings_Sections::post_result_key( (int) get_current_user_id() ), [
            'section'        => $tab,
            'ok'             => (bool) $saved['ok'],
            'message'        => (string) $saved['message'],
            'field_errors'   => (array) $saved['field_errors'],
            'model_warnings' => (array) $saved['model_warnings'],
        ], 120 );

        $url = class_exists( 'PressHub_Settings_Sections' ) && PressHub_Settings_Sections::exists( $tab )
            ? PressHub_Settings_Sections::url( $tab )
            : admin_url( 'admin.php?page=presshub-ai' );
        wp_safe_redirect( add_query_arg( 'presshub_saved', '1', $url ) );
        exit;
    }

    /** Remembers, per user, that the "What's new in settings" panel was dismissed (#246). */
    public function dismiss_settings_whats_new(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        if ( ! PressHub_Capabilities::current_user_can_manage() ) {
            wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'presshub-ai-editor' ) ], 403 );
        }
        update_user_meta( get_current_user_id(), PressHub_Settings_Registry::WHATS_NEW_META, 1 );
        wp_send_json_success( [ 'dismissed' => true ] );
    }

    /**
     * AJAX endpoint to save or update an AI provider record.
     */
    public function save_provider(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        require_once __DIR__ . '/class-provider-store.php';

        $data = [];
        if ( isset( $_POST['provider_data'] ) ) {
            if ( is_array( $_POST['provider_data'] ) ) {
                $data = $_POST['provider_data']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
            } else {
                $decoded = json_decode( wp_unslash( (string) $_POST['provider_data'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
                if ( is_array( $decoded ) ) {
                    $data = $decoded;
                }
            }
        } elseif ( ! empty( $_POST['payload'] ) ) {
            $decoded = json_decode( wp_unslash( (string) $_POST['payload'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
            if ( is_array( $decoded ) ) {
                $data = $decoded;
            }
        } else {
            $data = $_POST;
        }

        if ( empty( $data ) || ! is_array( $data ) ) {
            wp_send_json_error( [ 'message' => __( 'Invalid provider data received.', 'presshub-ai-editor' ) ] );
        }

        try {
            $provider_id = PressHub_AI_Provider_Store::save_provider( $data );
            $provider    = PressHub_AI_Provider_Store::get( $provider_id );
        } catch ( Throwable $t ) {
            if ( $t instanceof RuntimeException && 0 === strpos( $t->getMessage(), 'wp_send_json' ) ) {
                throw $t;
            }
            wp_send_json_error( [
                'message' => __( 'Failed to save provider: ', 'presshub-ai-editor' ) . $t->getMessage(),
            ] );
        }

        // #247: its settings changed, so its last test no longer says anything.
        require_once __DIR__ . '/class-connection-status.php';
        PressHub_Connection_Status::forget( 'provider:' . sanitize_key( (string) $provider_id ) );

        wp_send_json_success( [
            'message'  => sprintf( /* translators: %s: provider ID. */ __( 'Provider "%s" saved successfully.', 'presshub-ai-editor' ), $provider['name'] ?? $provider_id ),
            'id'       => $provider_id,
            'provider' => $provider,
        ] );
    }

    /**
     * AJAX endpoint to delete a configured provider.
     */
    public function delete_provider(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        require_once __DIR__ . '/class-provider-store.php';

        $provider_id = isset( $_POST['provider_id'] ) ? sanitize_text_field( wp_unslash( $_POST['provider_id'] ) ) : '';
        if ( '' === $provider_id ) {
            wp_send_json_error( [ 'message' => __( 'Provider ID is required.', 'presshub-ai-editor' ) ] );
        }

        $deleted = PressHub_AI_Provider_Store::delete_provider( $provider_id );
        if ( ! $deleted ) {
            wp_send_json_error( [ 'message' => __( 'Provider not found or could not be deleted.', 'presshub-ai-editor' ) ] );
        }

        require_once __DIR__ . '/class-connection-status.php';
        PressHub_Connection_Status::forget( 'provider:' . sanitize_key( $provider_id ) );

        wp_send_json_success( [
            'message'     => __( 'Provider deleted successfully.', 'presshub-ai-editor' ),
            'provider_id' => $provider_id,
        ] );
    }

    /**
     * AJAX endpoint to test connectivity with a configured provider or test data.
     */
    public function test_provider(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        require_once __DIR__ . '/class-provider-store.php';
        require_once __DIR__ . '/class-api-client.php';

        $start_time = microtime( true );
        $api = new PressHub_AI_API_Client();

        if ( ! empty( $_POST['provider_data'] ) ) {
            $raw_data = is_array( $_POST['provider_data'] )
                ? $_POST['provider_data'] // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
                : json_decode( wp_unslash( (string) $_POST['provider_data'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.

            if ( is_array( $raw_data ) ) {
                if ( empty( $raw_data['id'] ) ) {
                    if ( ! empty( $_POST['provider_id'] ) ) {
                        $raw_data['id'] = sanitize_text_field( wp_unslash( $_POST['provider_id'] ) );
                    } elseif ( ! empty( $_POST['id'] ) ) {
                        $raw_data['id'] = sanitize_text_field( wp_unslash( $_POST['id'] ) );
                    }
                }
                $api->set_provider_config( $raw_data );
                $result = $api->test_connection();
            } else {
                $result = new WP_Error( 'invalid_data', __( 'Invalid provider configuration supplied.', 'presshub-ai-editor' ) );
            }
        } else {
            $provider_id = isset( $_POST['provider_id'] ) ? sanitize_text_field( wp_unslash( $_POST['provider_id'] ) ) : ( isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : null );
            $result = $api->test_connection( $provider_id );
        }

        $latency_ms = max( 1, (int) round( ( microtime( true ) - $start_time ) * 1000 ) );

        // #247: a test of a saved provider (not of unsaved modal fields) is the
        // status Connections shows until the next test.
        $saved_id = empty( $_POST['provider_data'] ) && isset( $provider_id ) && '' !== (string) $provider_id ? (string) $provider_id : '';
        $status   = '';
        if ( '' !== $saved_id ) {
            require_once __DIR__ . '/class-connection-status.php';
            PressHub_Connection_Status::record( 'provider:' . sanitize_key( $saved_id ), ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : __( 'Connected', 'presshub-ai-editor' ) );
            $status = PressHub_Connection_Status::render_pill( 'provider:' . sanitize_key( $saved_id ) );
        }

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [
                'message'    => $result->get_error_message(),
                'latency_ms' => $latency_ms,
                'status'     => $status,
            ] );
        }

        wp_send_json_success( [
            'message'    => __( 'API Connection Successful!', 'presshub-ai-editor' ),
            'response'   => is_string( $result ) ? $result : 'OK',
            'latency_ms' => $latency_ms,
            'status'     => $status,
        ] );
    }

    /**
     * AJAX endpoint to query live token logs and aggregated KPI summary stats.
     */
    public function fetch_token_logs(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        require_once __DIR__ . '/class-token-logger.php';

        $page        = max( 1, intval( wp_unslash( $_REQUEST['page'] ?? 1 ) ) );
        $per_page    = max( 1, min( 500, intval( wp_unslash( $_REQUEST['per_page'] ?? 20 ) ) ) );
        $action_filt = sanitize_text_field( wp_unslash( $_REQUEST['action_filter'] ?? ( $_REQUEST['action_trigger'] ?? '' ) ) );
        $provider    = sanitize_text_field( wp_unslash( $_REQUEST['provider'] ?? '' ) );
        $status      = sanitize_text_field( wp_unslash( $_REQUEST['status'] ?? '' ) );
        $date_range  = sanitize_text_field( wp_unslash( $_REQUEST['date_range'] ?? '30d' ) );
        $start_date  = sanitize_text_field( wp_unslash( $_REQUEST['start_date'] ?? '' ) );
        $end_date    = sanitize_text_field( wp_unslash( $_REQUEST['end_date'] ?? '' ) );
        $search      = sanitize_text_field( wp_unslash( $_REQUEST['search'] ?? '' ) );
        $method      = sanitize_key( wp_unslash( $_REQUEST['method'] ?? '' ) );

        if ( '' === $start_date && 'all' !== $date_range ) {
            if ( 'today' === $date_range ) {
                // Issue #85 Tier 2: anchor day-boundary cutoff in WP-local TZ so that
                // "today" matches the writer's current_time('mysql') stamp and the
                // 7d/30d/90d windows align with WP-local day boundaries, not UTC.
                $start_date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d 00:00:00' ) : gmdate( 'Y-m-d 00:00:00' );
            } elseif ( '7d' === $date_range ) {
                $start_date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d 00:00:00', strtotime( '-7 days' ) ) : gmdate( 'Y-m-d 00:00:00', strtotime( '-7 days' ) );
            } elseif ( '90d' === $date_range ) {
                $start_date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d 00:00:00', strtotime( '-90 days' ) ) : gmdate( 'Y-m-d 00:00:00', strtotime( '-90 days' ) );
            } else {
                $start_date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d 00:00:00', strtotime( '-30 days' ) ) : gmdate( 'Y-m-d 00:00:00', strtotime( '-30 days' ) );
            }
        }

        $query_args = [
            'page'       => $page,
            'per_page'   => $per_page,
            'action'     => $action_filt,
            'provider'   => $provider,
            'status'     => $status,
            'start_date' => $start_date,
            'end_date'   => $end_date,
            'search'     => $search,
            'method'     => $method,
        ];

        $logs_result = PressHub_AI_Token_Logger::get_logs( $query_args );
        $summary     = PressHub_AI_Token_Logger::get_summary_stats( $date_range ?: '30d' );

        wp_send_json_success( [
            'logs'    => $logs_result,
            'summary' => $summary,
        ] );
    }

    /**
     * AJAX endpoint to export filtered token logs to CSV.
     */
    public function export_token_csv(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        require_once __DIR__ . '/class-token-logger.php';

        $action_filt = sanitize_text_field( wp_unslash( $_REQUEST['action_filter'] ?? ( $_REQUEST['action_trigger'] ?? '' ) ) );
        $provider    = sanitize_text_field( wp_unslash( $_REQUEST['provider'] ?? '' ) );
        $status      = sanitize_text_field( wp_unslash( $_REQUEST['status'] ?? '' ) );
        $date_range  = sanitize_text_field( wp_unslash( $_REQUEST['date_range'] ?? 'all' ) );
        $start_date  = sanitize_text_field( wp_unslash( $_REQUEST['start_date'] ?? '' ) );
        $end_date    = sanitize_text_field( wp_unslash( $_REQUEST['end_date'] ?? '' ) );
        $search      = sanitize_text_field( wp_unslash( $_REQUEST['search'] ?? '' ) );
        $method      = sanitize_key( wp_unslash( $_REQUEST['method'] ?? '' ) );

        if ( '' === $start_date && 'all' !== $date_range ) {
            if ( 'today' === $date_range ) {
                // Issue #85 Tier 2: anchor day-boundary cutoff in WP-local TZ so that
                // "today" matches the writer's current_time('mysql') stamp and the
                // 7d/30d/90d windows align with WP-local day boundaries, not UTC.
                $start_date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d 00:00:00' ) : gmdate( 'Y-m-d 00:00:00' );
            } elseif ( '7d' === $date_range ) {
                $start_date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d 00:00:00', strtotime( '-7 days' ) ) : gmdate( 'Y-m-d 00:00:00', strtotime( '-7 days' ) );
            } elseif ( '90d' === $date_range ) {
                $start_date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d 00:00:00', strtotime( '-90 days' ) ) : gmdate( 'Y-m-d 00:00:00', strtotime( '-90 days' ) );
            } else {
                $start_date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d 00:00:00', strtotime( '-30 days' ) ) : gmdate( 'Y-m-d 00:00:00', strtotime( '-30 days' ) );
            }
        }

        $query_args = [
            'action'     => $action_filt,
            'provider'   => $provider,
            'status'     => $status,
            'start_date' => $start_date,
            'end_date'   => $end_date,
            'search'     => $search,
            'method'     => $method,
        ];

        $csv = PressHub_AI_Token_Logger::export_csv( $query_args );
        $filename = 'presshub-ai-token-logs-' . gmdate( 'Y-m-d' ) . '.csv';

        if ( isset( $_REQUEST['format'] ) && 'json' === $_REQUEST['format'] ) {
            wp_send_json_success( [
                'csv'      => $csv,
                'filename' => $filename,
            ] );
        }

        if ( ! headers_sent() ) {
            header( 'Content-Type: text/csv; charset=utf-8' );
            header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
            header( 'Pragma: no-cache' );
            header( 'Expires: 0' );
        }

        echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- file download (text/csv, text/plain), not HTML.
        exit;
    }

    /**
     * AJAX endpoint to truncate/clear all token activity logs.
     */
    public function clear_token_logs(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        require_once __DIR__ . '/class-token-logger.php';
        $cleared = PressHub_AI_Token_Logger::clear_all_logs();

        if ( ! $cleared ) {
            wp_send_json_error( [ 'message' => __( 'Failed to clear token logs.', 'presshub-ai-editor' ) ] );
        }

        wp_send_json_success( [ 'message' => __( 'Token logs cleared successfully.', 'presshub-ai-editor' ) ] );
    }

    /**
     * AJAX endpoint to query configuration audit logs.
     */
    public function fetch_audit_logs(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        require_once __DIR__ . '/class-audit-logger.php';

        $page        = max( 1, intval( wp_unslash( $_REQUEST['page'] ?? 1 ) ) );
        $per_page    = max( 1, min( 500, intval( wp_unslash( $_REQUEST['per_page'] ?? 20 ) ) ) );
        $event_type  = sanitize_text_field( wp_unslash( $_REQUEST['event_type'] ?? '' ) );
        $entity_type = sanitize_text_field( wp_unslash( $_REQUEST['entity_type'] ?? '' ) );
        $search      = sanitize_text_field( wp_unslash( $_REQUEST['search'] ?? '' ) );
        $start_date  = sanitize_text_field( wp_unslash( $_REQUEST['start_date'] ?? '' ) );
        $end_date    = sanitize_text_field( wp_unslash( $_REQUEST['end_date'] ?? '' ) );
        $orderby     = sanitize_key( wp_unslash( $_REQUEST['orderby'] ?? 'id' ) );
        $order       = sanitize_key( wp_unslash( $_REQUEST['order'] ?? 'DESC' ) );

        $query_args = [
            'page'        => $page,
            'per_page'    => $per_page,
            'event_type'  => $event_type,
            'entity_type' => $entity_type,
            'search'      => $search,
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'orderby'     => $orderby,
            'order'       => $order,
        ];

        $logs_result = PressHub_AI_Audit_Logger::get_logs( $query_args );

        wp_send_json_success( [
            'logs' => $logs_result,
        ] );
    }

    /**
     * Alias for fetch_audit_logs().
     */
    public function get_audit_logs(): void {
        $this->fetch_audit_logs();
    }

    /**
     * AJAX endpoint to export filtered configuration audit logs to CSV.
     */
    public function export_audit_csv(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        require_once __DIR__ . '/class-audit-logger.php';

        $event_type  = sanitize_text_field( wp_unslash( $_REQUEST['event_type'] ?? '' ) );
        $entity_type = sanitize_text_field( wp_unslash( $_REQUEST['entity_type'] ?? '' ) );
        $search      = sanitize_text_field( wp_unslash( $_REQUEST['search'] ?? '' ) );
        $start_date  = sanitize_text_field( wp_unslash( $_REQUEST['start_date'] ?? '' ) );
        $end_date    = sanitize_text_field( wp_unslash( $_REQUEST['end_date'] ?? '' ) );

        $query_args = [
            'event_type'  => $event_type,
            'entity_type' => $entity_type,
            'search'      => $search,
            'start_date'  => $start_date,
            'end_date'    => $end_date,
        ];

        $csv = PressHub_AI_Audit_Logger::export_csv( $query_args );
        $filename = 'presshub-ai-audit-logs-' . gmdate( 'Y-m-d' ) . '.csv';

        if ( isset( $_REQUEST['format'] ) && 'json' === $_REQUEST['format'] ) {
            wp_send_json_success( [
                'csv'      => $csv,
                'filename' => $filename,
            ] );
        }

        if ( ! headers_sent() ) {
            header( 'Content-Type: text/csv; charset=utf-8' );
            header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
            header( 'Pragma: no-cache' );
            header( 'Expires: 0' );
        }

        echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- file download (text/csv, text/plain), not HTML.
        exit;
    }

    /**
     * AJAX endpoint to clear all configuration audit logs.
     */
    public function clear_audit_logs(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        require_once __DIR__ . '/class-audit-logger.php';
        $cleared = PressHub_AI_Audit_Logger::clear_all_logs();

        if ( ! $cleared ) {
            wp_send_json_error( [ 'message' => __( 'Failed to clear audit logs.', 'presshub-ai-editor' ) ] );
        }

        wp_send_json_success( [ 'message' => __( 'Audit logs cleared successfully.', 'presshub-ai-editor' ) ] );
    }

    /**
     * AJAX endpoint to retrieve diagnostic log entries across targets.
     * Supports target: 'app' | 'prompts' | 'tts'.
     * Supports lines (default 50), trace_id filter, and search filter.
     */
    public function get_logs(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'presshub-ai-editor' ) ], 403 );
        }

        require_once __DIR__ . '/class-logger.php';

        $target   = isset( $_POST['target'] ) ? sanitize_key( wp_unslash( $_POST['target'] ) ) : 'app';
        if ( ! in_array( $target, [ 'app', 'prompts', 'tts' ], true ) ) {
            $target = 'app';
        }

        $lines    = isset( $_POST['lines'] ) ? max( 1, min( 500, (int) $_POST['lines'] ) ) : 50;
        $search   = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
        $trace_id = isset( $_POST['trace_id'] ) ? sanitize_text_field( wp_unslash( $_POST['trace_id'] ) ) : '';

        $file = $this->resolve_log_file( $target );
        if ( is_wp_error( $file ) ) {
            wp_send_json_error( [ 'message' => $this->log_dir_error_message( $file ) ] );
            return;
        }

        if ( 'prompts' === $target ) {
            $size = file_exists( $file ) ? filesize( $file ) : 0;
            $raw_lines = ( file_exists( $file ) && is_readable( $file ) )
                ? file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES )
                : [];
            if ( false === $raw_lines ) {
                $raw_lines = [];
            }

            $entries = [];
            foreach ( $raw_lines as $l ) {
                $trimmed = trim( $l );
                if ( '' === $trimmed ) {
                    continue;
                }

                if ( '' !== $trace_id && false === stripos( $trimmed, $trace_id ) ) {
                    continue;
                }

                if ( '' !== $search && false === stripos( $trimmed, $search ) ) {
                    continue;
                }

                $decoded = json_decode( $trimmed, true );
                if ( is_array( $decoded ) ) {
                    $entries[] = $decoded;
                } else {
                    $entries[] = [ 'raw' => $trimmed ];
                }
            }

            $slice = array_slice( $entries, -$lines );
            $plain = implode( "\n", array_map( function ( $e ) {
                return isset( $e['raw'] ) ? $e['raw'] : wp_json_encode( $e, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
            }, $slice ) );

            wp_send_json_success( [
                'target'     => 'prompts',
                'entries'    => $slice,
                'logs'       => $plain,
                'file'       => $file,
                'size_bytes' => $size,
                'total'      => count( $entries ),
            ] );
            return;
        }

        if ( 'tts' === $target ) {
            $size = file_exists( $file ) ? filesize( $file ) : 0;
            $raw_lines = ( file_exists( $file ) && is_readable( $file ) )
                ? file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES )
                : [];
            if ( false === $raw_lines ) {
                $raw_lines = [];
            }

            $entries = [];
            foreach ( $raw_lines as $l ) {
                $trimmed = trim( $l );
                if ( '' === $trimmed ) {
                    continue;
                }

                if ( '' !== $trace_id && false === stripos( $trimmed, $trace_id ) ) {
                    continue;
                }

                if ( '' !== $search && false === stripos( $trimmed, $search ) ) {
                    continue;
                }

                $json_str = $trimmed;
                $brace_pos = strpos( $trimmed, '{' );
                if ( false !== $brace_pos ) {
                    $json_str = substr( $trimmed, $brace_pos );
                }
                $decoded = json_decode( $json_str, true );
                if ( is_array( $decoded ) ) {
                    $entries[] = $decoded;
                } else {
                    $entries[] = [ 'raw' => $trimmed ];
                }
            }

            $slice = array_slice( $entries, -$lines );
            $plain = implode( "\n", array_map( function ( $e ) {
                return isset( $e['raw'] ) ? $e['raw'] : wp_json_encode( $e, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
            }, $slice ) );

            wp_send_json_success( [
                'target'     => 'tts',
                'entries'    => $slice,
                'logs'       => $plain,
                'file'       => $file,
                'size_bytes' => $size,
                'total'      => count( $entries ),
            ] );
            return;
        }

        // Default: 'app'
        $size = file_exists( $file ) ? filesize( $file ) : 0;
        $raw_lines = ( file_exists( $file ) && is_readable( $file ) )
            ? file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES )
            : [];
        if ( false === $raw_lines ) {
            $raw_lines = [];
        }

        $filtered = [];
        foreach ( $raw_lines as $l ) {
            if ( '' !== $trace_id && false === stripos( $l, $trace_id ) ) {
                continue;
            }
            if ( '' !== $search && false === stripos( $l, $search ) ) {
                continue;
            }
            $filtered[] = $l;
        }

        $slice = array_slice( $filtered, -$lines );

        wp_send_json_success( [
            'target'     => 'app',
            'logs'       => implode( "\n", $slice ),
            'entries'    => $slice,
            'file'       => $file,
            'size_bytes' => $size,
            'level'      => PressHub_AI_Logger::get_configured_level(),
            'total'      => count( $filtered ),
        ] );
    }

    /**
     * AJAX endpoint to clear diagnostic log files.
     * Supports target: 'app' | 'prompts' | 'tts' | 'all'.
     */
    public function clear_logs(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'presshub-ai-editor' ) ], 403 );
        }

        require_once __DIR__ . '/class-logger.php';

        $target = isset( $_POST['target'] ) ? sanitize_key( wp_unslash( $_POST['target'] ) ) : 'app';

        $dir = PressHub_AI_Log_Paths::get_dir();
        if ( is_wp_error( $dir ) ) {
            wp_send_json_error( [ 'message' => $this->log_dir_error_message( $dir ) ] );
            return;
        }

        $cleared       = [];
        $removed_files = 0;

        foreach ( PressHub_AI_Log_Paths::CHANNELS as $channel ) {
            if ( $target !== $channel && 'all' !== $target ) {
                continue;
            }
            // Delete the rotated copies first, then empty the current file.
            $removed_files += PressHub_AI_Log_Paths::delete_rotated_files( $channel );
            if ( 'app' === $channel ) {
                PressHub_AI_Logger::clear_log();
            } else {
                $f = PressHub_AI_Log_Paths::get_file( $channel );
                if ( ! is_wp_error( $f ) && file_exists( $f ) ) {
                    @file_put_contents( $f, '' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- failure is handled by the return value.
                }
            }
            $cleared[] = $channel;
        }

        PressHub_AI_Logger::info( sprintf( 'Diagnostic logs (%s) cleared by user %d', implode( ', ', $cleared ), get_current_user_id() ), [ 'rotated_files_deleted' => $removed_files ] );

        wp_send_json_success( [
            'target'        => $target,
            'cleared'       => $cleared,
            'removed_files' => $removed_files,
            'message'       => sprintf(
                /* translators: %d: number of rotated log files deleted */
                _n( 'Logs cleared successfully. %d rotated file removed.', 'Logs cleared successfully. %d rotated files removed.', $removed_files, 'presshub-ai-editor' ),
                $removed_files
            ),
        ] );
    }

    /**
     * Resolve a log channel to its current file via PressHub_AI_Log_Paths.
     * The app channel honours PressHub_AI_Logger::set_log_file_path() (tests).
     *
     * @return string|WP_Error
     */
    private function resolve_log_file( string $channel ) {
        if ( 'app' === $channel ) {
            return PressHub_AI_Logger::get_log_file_path();
        }
        return PressHub_AI_Log_Paths::get_file( $channel );
    }

    /**
     * Error text for an unusable log directory, always naming PRESSHUB_AI_LOG_DIR.
     */
    private function log_dir_error_message( WP_Error $error ): string {
        $message = $error->get_error_message();
        if ( false === strpos( $message, 'PRESSHUB_AI_LOG_DIR' ) ) {
            $message = 'PRESSHUB_AI_LOG_DIR: ' . $message;
        }
        return $message;
    }

    /**
     * Endpoint to download diagnostic log files.
     * Accessible via both wp_ajax_presshub_ai_download_log and admin_post_presshub_ai_download_log.
     * Supports target: 'app' | 'prompts' | 'tts' | 'all'.
     */
    public function download_log(): void {
        if ( isset( $_REQUEST['nonce'] ) ) {
            check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        } else {
            check_admin_referer( 'presshub_ai_download_log' );
        }

        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'presshub-ai-editor' ), 403 );
        }

        require_once __DIR__ . '/class-logger.php';

        $target   = isset( $_REQUEST['target'] ) ? sanitize_key( wp_unslash( $_REQUEST['target'] ) ) : 'app';
        $date_str = gmdate( 'Y-m-d' );

        $dir = PressHub_AI_Log_Paths::get_dir();
        if ( is_wp_error( $dir ) ) {
            wp_die( esc_html( $this->log_dir_error_message( $dir ) ), 500 );
        }

        if ( 'all' === $target ) {
            // Entry names offered to the browser are unchanged; only the source paths come from the helper.
            $files_to_zip = [
                'presshub-debug' . '.log' => $this->resolve_log_file( 'app' ),
                'presshub-ai-debug.jsonl'     => $this->resolve_log_file( 'prompts' ),
                'presshub-ai-tts-debug.jsonl' => $this->resolve_log_file( 'tts' ),
            ];

            if ( class_exists( 'ZipArchive' ) ) {
                $zip_path = tempnam( sys_get_temp_dir(), 'ph_log_zip_' );
                $zip      = new ZipArchive();
                if ( true === $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
                    foreach ( $files_to_zip as $entry_name => $file_path ) {
                        if ( file_exists( $file_path ) && is_readable( $file_path ) && filesize( $file_path ) > 0 ) {
                            $zip->addFile( $file_path, $entry_name );
                        } else {
                            $zip->addFromString( $entry_name, '' );
                        }
                    }
                    $zip->close();

                    if ( function_exists( 'nocache_headers' ) ) {
                        nocache_headers();
                    }
                    header( 'Content-Description: File Transfer' );
                    header( 'Content-Type: application/zip' );
                    header( 'Content-Disposition: attachment; filename="presshub-logs-' . $date_str . '.zip"' );
                    header( 'Expires: 0' );
                    header( 'Cache-Control: must-revalidate' );
                    header( 'Pragma: public' );
                    header( 'Content-Length: ' . filesize( $zip_path ) );
                    readfile( $zip_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- plugin-owned local file handling; WP_Filesystem is for remote or credentialed writes.
                    @unlink( $zip_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- failure is handled by the return value.
                    exit;
                }
            }

            // Fallback if ZipArchive is absent: concatenate into a combined plain text download
            $filename = 'presshub-all-logs-' . $date_str . '.log';
            if ( function_exists( 'nocache_headers' ) ) {
                nocache_headers();
            }
            header( 'Content-Description: File Transfer' );
            header( 'Content-Type: text/plain; charset=utf-8' );
            header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
            header( 'Expires: 0' );
            header( 'Cache-Control: must-revalidate' );
            header( 'Pragma: public' );

            foreach ( $files_to_zip as $name => $path ) {
                echo "=================================================================\n";
                echo "FILE: {$name}\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text file download, not HTML.
                echo "=================================================================\n";
                if ( file_exists( $path ) && is_readable( $path ) ) {
                    readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- plugin-owned local file handling; WP_Filesystem is for remote or credentialed writes.
                } else {
                    echo "(File empty or does not exist)\n";
                }
                echo "\n\n";
            }
            exit;
        }

        // Individual target download
        switch ( $target ) {
            case 'prompts':
                $file     = $this->resolve_log_file( 'prompts' );
                $filename = 'presshub-ai-debug-' . $date_str . '.jsonl';
                $mime     = 'application/x-jsonlines; charset=utf-8';
                break;
            case 'tts':
                $file     = $this->resolve_log_file( 'tts' );
                $filename = 'presshub-ai-tts-debug-' . $date_str . '.jsonl';
                $mime     = 'application/x-jsonlines; charset=utf-8';
                break;
            case 'app':
            default:
                $file     = $this->resolve_log_file( 'app' );
                $filename = 'presshub-debug-' . $date_str . '.log';
                $mime     = 'text/plain; charset=utf-8';
                break;
        }

        $content = ( is_string( $file ) && file_exists( $file ) && is_readable( $file ) ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local plugin file, not a remote URL.

        if ( function_exists( 'nocache_headers' ) ) {
            nocache_headers();
        }
        header( 'Content-Description: File Transfer' );
        header( 'Content-Type: ' . $mime );
        header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
        header( 'Expires: 0' );
        header( 'Cache-Control: must-revalidate' );
        header( 'Pragma: public' );
        header( 'Content-Length: ' . strlen( $content ) );

        echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- file download (text/csv, text/plain), not HTML.
        exit;
    }

    /**
     * AJAX endpoint to dynamically fetch available models from a provider API.
     */
    public function fetch_provider_models(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        require_once __DIR__ . '/class-provider-store.php';
        require_once __DIR__ . '/class-api-client.php';

        $api = new PressHub_AI_API_Client();
        $data = [];

        if ( ! empty( $_POST['provider_data'] ) ) {
            $raw_data = is_array( $_POST['provider_data'] )
                ? $_POST['provider_data'] // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
                : json_decode( wp_unslash( (string) $_POST['provider_data'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.

            if ( is_array( $raw_data ) ) {
                $data = $raw_data;
            }
        } elseif ( ! empty( $_POST['provider_id'] ) ) {
            $provider_id = sanitize_text_field( wp_unslash( $_POST['provider_id'] ) );
            $stored = PressHub_AI_Provider_Store::get( $provider_id );
            if ( $stored ) {
                $data = $stored;
            } else {
                $data = [ 'id' => $provider_id, 'type' => $provider_id ];
            }
        } elseif ( ! empty( $_POST['type'] ) ) {
            $data = $_POST;
        }

        if ( empty( $data ) ) {
            wp_send_json_error( [ 'message' => __( 'No provider configuration received.', 'presshub-ai-editor' ) ] );
        }

        $result = $api->fetch_remote_models( $data );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [
                'message' => $result->get_error_message(),
            ] );
        }

        wp_send_json_success( [
            'models'  => $result,
            'count'   => count( $result ),
            'message' => sprintf( /* translators: %d: result. */ __( 'Found %d models.', 'presshub-ai-editor' ), count( $result ) ),
        ] );
    }

    /**
     * AJAX endpoint to test connectivity and link discovery of a news source.
     */
    /**
     * Settings: test the saved press release inbox (IMAP) settings.
     * Read-only: nothing is moved or flagged.
     */
    public function test_press_inbox(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }
        $inbox  = new PressHub_AI_Press_Release_Inbox();
        $result = $inbox->test_connection();
        require_once __DIR__ . '/class-connection-status.php';
        PressHub_Connection_Status::record( 'press_inbox', ! empty( $result['success'] ), (string) ( $result['message'] ?? '' ) );
        $result['status'] = PressHub_Connection_Status::render_pill( 'press_inbox' );
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( 'Press release inbox connection test: ' . ( $result['success'] ? 'ok' : 'failed' ), [ 'message' => $result['message'] ] );
        }
        if ( $result['success'] ) {
            wp_send_json_success( $result );
        }
        wp_send_json_error( $result );
    }

    /**
     * Settings: test the saved dedicated approval mailbox (IMAP) settings.
     * Read-only: nothing is moved or flagged.
     */
    public function test_approval_mailbox(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }
        $mailbox  = new PressHub_AI_Approval_Mailbox();
        $incoming = $mailbox->test_connection();
        $outgoing = class_exists( 'PressHub_AI_Approval_Mailer' )
            ? PressHub_AI_Approval_Mailer::test_connection()
            : [ 'success' => false, 'message' => __( 'The outgoing approval mailbox sender is not loaded.', 'presshub-ai-editor' ) ];
        $ok    = ! empty( $incoming['success'] ) && ! empty( $outgoing['success'] );
        $parts = [];
        if ( empty( $incoming['success'] ) ) {
            $parts[] = sprintf( /* translators: %s: error message */ __( 'Incoming: %s', 'presshub-ai-editor' ), (string) ( $incoming['message'] ?? '' ) );
        }
        if ( empty( $outgoing['success'] ) ) {
            $parts[] = (string) ( $outgoing['message'] ?? '' );
        }
        $message = $ok
            ? (string) ( $incoming['message'] ?? '' ) . ' ' . (string) ( $outgoing['message'] ?? '' )
            : implode( ' ', $parts );
        $result = [
            'success'  => $ok,
            'message'  => trim( $message ),
            'incoming' => $incoming,
            'outgoing' => $outgoing,
        ];
        PressHub_Connection_Status::record( 'approval_mailbox', $ok, (string) ( $result['message'] ?? '' ) );
        $result['status'] = PressHub_Connection_Status::render_pill( 'approval_mailbox' );
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( 'Approval mailbox connection test: ' . ( $ok ? 'ok' : 'failed' ), [ 'message' => $result['message'] ] );
        }
        if ( $ok ) {
            wp_send_json_success( $result );
        }
        wp_send_json_error( $result );
    }

    /**
     * Settings: test the saved Academic search connection (OpenAlex + Crossref).
     * Read-only: one request per source, no retries, status recorded.
     */
    public function test_academic_search(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }
        if ( ! class_exists( 'PressHub_AI_Academic_Search' ) ) {
            wp_send_json_error( [ 'message' => __( 'Academic search is unavailable.', 'presshub-ai-editor' ) ] );
        }
        $result = PressHub_AI_Academic_Search::test_connection();
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( 'Academic search connection test: ' . ( ! empty( $result['success'] ) ? 'ok' : 'failed' ), [ 'message' => (string) ( $result['message'] ?? '' ) ] );
        }
        if ( ! empty( $result['success'] ) ) {
            wp_send_json_success( $result );
        }
        wp_send_json_error( $result );
    }

    public function test_source(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        $url  = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
        $type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : 'text_news';

        if ( empty( $url ) || ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
            wp_send_json_error( [ 'message' => __( 'Please provide a valid HTTP/HTTPS URL.', 'presshub-ai-editor' ) ] );
        }

        require_once __DIR__ . '/class-news-harvester.php';
        $start_time = microtime( true );
        $response   = wp_remote_get( $url, [
            'timeout'     => 12,
            'user-agent'  => PressHub_AI_News_Harvester::USER_AGENT,
            'redirection' => 5,
            'headers'     => [
                'Accept'          => 'text/html,application/xhtml+xml,application/xml,application/rss+xml;q=0.9,*/*;q=0.8',
                'Accept-Language' => 'el,el-GR;q=0.9,en;q=0.8',
            ],
        ] );
        $duration_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );

        if ( is_wp_error( $response ) ) {
            wp_send_json_error( [
                'status_code' => 0,
                'duration_ms' => $duration_ms,
                'message'     => sprintf( /* translators: 1: error message, 2: duration ms. */ __( 'Connection failed: %1$s (%2$dms)', 'presshub-ai-editor' ), $response->get_error_message(), $duration_ms ),
            ] );
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = (string) wp_remote_retrieve_body( $response );

        $harvester = new PressHub_AI_News_Harvester();
        if ( $harvester->is_cloudflare_or_blocked( $response, $body ) ) {
            wp_send_json_error( [
                'status_code' => $code,
                'duration_ms' => $duration_ms,
                'is_blocked'  => true,
                'message'     => sprintf( /* translators: 1: code, 2: duration ms. */ __( 'Bot protection / Cloudflare challenge detected (HTTP %1$d, %2$dms). This outlet may require manual text upload.', 'presshub-ai-editor' ), $code, $duration_ms ),
            ] );
        }

        if ( $code >= 400 ) {
            wp_send_json_error( [
                'status_code' => $code,
                'duration_ms' => $duration_ms,
                'message'     => sprintf( /* translators: 1: code, 2: duration ms. */ __( 'HTTP Error %1$d returned by source (%2$dms).', 'presshub-ai-editor' ), $code, $duration_ms ),
            ] );
        }

        $links_found = count( $harvester->extract_article_links_from_html( $body, $url ) );

        wp_send_json_success( [
            'status_code' => $code,
            'duration_ms' => $duration_ms,
            'links_found' => $links_found,
            'message'     => sprintf( /* translators: 1: code, 2: duration ms, 3: links found. */ __( 'Connected successfully (HTTP %1$d, %2$dms). Discovered %3$d article links.', 'presshub-ai-editor' ), $code, $duration_ms, $links_found ),
        ] );
    }

    /**
     * AJAX endpoint to bulk-import a paste buffer of news source URLs.
     *
     * Expects POST fields:
     *   - urls:    newline-delimited text (pipe / CSV / bare URL).
     *   - defaults: optional array (type, category, max_articles, enabled).
     *
     * Returns the merged sources list plus per-row outcome counters
     * (added / skipped_duplicates / invalid / truncated).
     */
    public function bulk_import_sources(): void {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );
        $cap = PressHub_Capabilities::manage();
        if ( ! current_user_can( $cap ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'presshub-ai-editor' ) ], 403 );
        }

        $raw = isset( $_POST['urls'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['urls'] ) ) : '';

        $defaults = [];
        if ( isset( $_POST['defaults'] ) ) {
            $raw_defaults = wp_unslash( $_POST['defaults'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
            if ( is_string( $raw_defaults ) ) {
                $decoded = json_decode( $raw_defaults, true );
                if ( is_array( $decoded ) ) {
                    $defaults = $decoded;
                }
            } elseif ( is_array( $raw_defaults ) ) {
                $defaults = $raw_defaults;
            }
        }

        if ( '' === trim( $raw ) ) {
            wp_send_json_error( [ 'message' => __( 'Please paste at least one URL.', 'presshub-ai-editor' ) ] );
        }

        try {
            $result = PressHub_AI_Settings_Storage::bulk_import_sources( $raw, $defaults );
        } catch ( Throwable $t ) {
            wp_send_json_error( [
                'message' => __( 'Bulk import failed: ', 'presshub-ai-editor' ) . $t->getMessage(),
            ] );
        }

        $message = sprintf(
            /* translators: 1: added, 2: duplicates skipped, 3: invalid */
            __( 'Imported %1$d source(s). Skipped %2$d duplicate(s). Ignored %3$d invalid line(s).', 'presshub-ai-editor' ),
            (int) $result['added'],
            (int) $result['skipped_duplicates'],
            (int) $result['invalid']
        );

        wp_send_json_success( [
            'message'           => $message,
            'added'             => (int) $result['added'],
            'skipped_duplicates'=> (int) $result['skipped_duplicates'],
            'invalid'           => (int) $result['invalid'],
            'truncated'         => (bool) $result['truncated'],
            'sources'           => $result['sources'],
        ] );
    }

    /**
     * AJAX: Draft an AI image prompt by analyzing the current article content.
     */
    public function generate_image_prompt() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( __( 'Unauthorized capability to draft image prompts.', 'presshub-ai-editor' ), 403 );
        }

        $post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
        $content = isset( $_POST['content'] ) ? (string) wp_unslash( $_POST['content'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
        $title   = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';

        // Draft from the article text, or from the dialogue script for podcast
        // posts (whose body is usually just the audio player).
        require_once __DIR__ . '/class-seo.php';
        $source  = PressHub_AI_SEO::resolve_image_source( $post_id, $content, $title );
        $content = $source['content'];
        $title   = $source['title'];

        if ( empty( trim( $content ) ) ) {
            wp_send_json_error( __( 'Please provide article content to analyze.', 'presshub-ai-editor' ) );
        }

        // Drafting template picked (and possibly edited) in the studio. An
        // empty template falls back to the Settings analysis prompt.
        require_once __DIR__ . '/class-image-prompt-templates.php';
        $template_id = isset( $_POST['template_id'] ) ? sanitize_key( wp_unslash( $_POST['template_id'] ) ) : '';
        $template    = isset( $_POST['template'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['template'] ) ) ) : '';
        if ( mb_strlen( $template ) > PressHub_AI_Image_Prompt_Templates::MAX_TEMPLATE_LEN ) {
            wp_send_json_error( __( 'The template text is too long.', 'presshub-ai-editor' ) );
        }
        if ( '' === $template && '' !== $template_id ) {
            $stored   = PressHub_AI_Image_Prompt_Templates::get( $template_id );
            $template = $stored ? $stored['template'] : '';
        }

        require_once __DIR__ . '/class-api-client.php';
        $client = new PressHub_AI_API_Client();
        $prompt = $client->analyze_article_for_image_prompt( $content, $title, $template, $template_id );

        if ( is_wp_error( $prompt ) ) {
            wp_send_json_error( $prompt->get_error_message() );
        }

        if ( $post_id > 0 && function_exists( 'update_post_meta' ) ) {
            update_post_meta( $post_id, '_presshub_ai_image_prompt', $prompt );
            if ( '' !== $template_id ) {
                update_post_meta( $post_id, PressHub_AI_Image_Prompt_Templates::POST_META, $template_id );
            }
        }

        wp_send_json_success( [
            'prompt'  => $prompt,
            'post_id' => $post_id,
        ] );
    }

    /**
     * AJAX: Save the (edited) drafting template as a new named template in
     * the Featured Image Studio list. Shared with every editor on the site.
     */
    public function save_image_prompt_template() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( __( 'Unauthorized capability to save image prompt templates.', 'presshub-ai-editor' ), 403 );
        }

        $name     = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
        $template = isset( $_POST['template'] ) ? sanitize_textarea_field( wp_unslash( $_POST['template'] ) ) : '';

        require_once __DIR__ . '/class-image-prompt-templates.php';
        $saved = PressHub_AI_Image_Prompt_Templates::add( $name, $template, (int) get_current_user_id() );
        if ( is_wp_error( $saved ) ) {
            wp_send_json_error( $saved->get_error_message() );
        }

        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'image_prompt_template_saved', 'image_prompt_template', (string) $saved['id'], [ 'name' => $saved['name'] ] );
        }

        wp_send_json_success( [
            'template' => $saved,
            'message'  => __( 'Template saved.', 'presshub-ai-editor' ),
        ] );
    }

    /**
     * AJAX: Change the name and text of a saved drafting template, from the
     * Settings template editor. Same rights as deleting it.
     */
    public function update_image_prompt_template() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( __( 'Unauthorized capability to change image prompt templates.', 'presshub-ai-editor' ), 403 );
        }

        $id       = isset( $_POST['template_id'] ) ? sanitize_key( wp_unslash( $_POST['template_id'] ) ) : '';
        $name     = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
        $template = isset( $_POST['template'] ) ? sanitize_textarea_field( wp_unslash( $_POST['template'] ) ) : '';

        require_once __DIR__ . '/class-image-prompt-templates.php';
        $tpl = PressHub_AI_Image_Prompt_Templates::get( $id );
        if ( $tpl && empty( $tpl['builtin'] ) && ! PressHub_AI_Image_Prompt_Templates::current_user_can_manage( $tpl ) ) {
            wp_send_json_error( __( 'Only the editor who saved this template, or an editor, can change it.', 'presshub-ai-editor' ), 403 );
        }

        $saved = PressHub_AI_Image_Prompt_Templates::update( $id, $name, $template );
        if ( is_wp_error( $saved ) ) {
            wp_send_json_error( $saved->get_error_message() );
        }

        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'image_prompt_template_updated', 'image_prompt_template', $id, [
                'name'         => $saved['name'],
                'renamed_from' => $tpl && $tpl['name'] !== $saved['name'] ? $tpl['name'] : '',
            ] );
        }

        wp_send_json_success( [
            'template' => $saved,
            'message'  => __( 'Template saved.', 'presshub-ai-editor' ),
        ] );
    }

    /**
     * AJAX: Delete a saved drafting template. Built-ins cannot be deleted;
     * a template can be deleted by whoever saved it or by an editor who can
     * edit others' posts.
     */
    public function delete_image_prompt_template() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( __( 'Unauthorized capability to delete image prompt templates.', 'presshub-ai-editor' ), 403 );
        }

        $id = isset( $_POST['template_id'] ) ? sanitize_key( wp_unslash( $_POST['template_id'] ) ) : '';

        require_once __DIR__ . '/class-image-prompt-templates.php';
        $tpl = PressHub_AI_Image_Prompt_Templates::get( $id );
        if ( $tpl && empty( $tpl['builtin'] ) && ! PressHub_AI_Image_Prompt_Templates::current_user_can_manage( $tpl ) ) {
            wp_send_json_error( __( 'Only the editor who saved this template, or an editor, can delete it.', 'presshub-ai-editor' ), 403 );
        }

        $result = PressHub_AI_Image_Prompt_Templates::delete( $id );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }

        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'image_prompt_template_deleted', 'image_prompt_template', $id, [ 'name' => $tpl ? $tpl['name'] : '' ] );
        }

        wp_send_json_success( [
            'template_id' => $id,
            'message'     => __( 'Template deleted.', 'presshub-ai-editor' ),
        ] );
    }

    /**
     * AJAX: Generate an editorial featured image from a visual prompt.
     */
    public function generate_featured_image() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( __( 'Unauthorized capability to generate images.', 'presshub-ai-editor' ), 403 );
        }

        $prompt  = isset( $_POST['prompt'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['prompt'] ) ) ) : '';
        $post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;

        if ( empty( $prompt ) ) {
            wp_send_json_error( __( 'Please draft or enter an image prompt first.', 'presshub-ai-editor' ) );
        }

        // Article context for the image's Media Library metadata (title, alt,
        // caption, description). Unsaved editor text wins over the saved post.
        $ctx_content = isset( $_POST['content'] ) ? (string) wp_unslash( $_POST['content'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw payload (content, JSON or file upload); validated and sanitized when parsed below.
        $ctx_title   = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';

        require_once __DIR__ . '/class-api-client.php';
        $context = PressHub_AI_SEO::resolve_image_source( $post_id, $ctx_content, $ctx_title );
        $client  = new PressHub_AI_API_Client();
        $result  = $client->generate_featured_image( $prompt, '', $post_id, [
            'title'   => $context['title'],
            'content' => $context['content'],
        ] );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }

        if ( $post_id > 0 && function_exists( 'update_post_meta' ) ) {
            update_post_meta( $post_id, '_presshub_ai_image_prompt', $prompt );
        }

        wp_send_json_success( $result );
    }

    /**
     * AJAX: Assign an image attachment as the featured image for an article.
     */
    public function set_featured_image() {
        check_ajax_referer( 'presshub_ai_nonce', 'nonce' );

        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( __( 'Unauthorized capability to assign featured images.', 'presshub-ai-editor' ), 403 );
        }

        $post_id       = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
        $attachment_id = isset( $_POST['attachment_id'] ) ? (int) $_POST['attachment_id'] : 0;
        $prompt        = isset( $_POST['prompt'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['prompt'] ) ) ) : '';

        if ( $post_id <= 0 || $attachment_id <= 0 ) {
            wp_send_json_error( __( 'Invalid post ID or attachment ID.', 'presshub-ai-editor' ) );
        }

        if ( function_exists( 'set_post_thumbnail' ) ) {
            set_post_thumbnail( $post_id, $attachment_id );
        }

        if ( ! empty( $prompt ) && function_exists( 'update_post_meta' ) ) {
            update_post_meta( $post_id, '_presshub_ai_image_prompt', $prompt );
        }

        wp_send_json_success( [
            'post_id'       => $post_id,
            'attachment_id' => $attachment_id,
            'message'       => __( 'Featured image assigned successfully.', 'presshub-ai-editor' ),
        ] );
    }
}
