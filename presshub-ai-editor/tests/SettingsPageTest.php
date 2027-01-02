<?php
/**
 * TDD tests for the P1-P6 settings overhaul (class-settings.php).
 *
 * Covers:
 *   - P1: sections registered with the expected ids in the expected order,
 *     fields registered under the right sections, render_settings_page()
 *     invokes settings_fields() + do_settings_sections(), and a help tab is
 *     added.
 *   - P2: every registered option gets a callable sanitize callback; the
 *     legacy presshub_ai_model migration is idempotent (guarded by
 *     presshub_ai_migrated_models) and only writes into the active
 *     provider's key when that key is empty.
 *   - P3: render_settings_page() is gated by the presshub_ai_settings_cap
 *     filter (default manage_options).
 *   - P4: API-key fields render a masked value/placeholder (last 4 chars)
 *     and never render the raw key.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
require_once __DIR__ . '/../includes/class-settings.php';
require_once __DIR__ . '/settings-sections-helper.php';

class SettingsPageTest
{
    public static function run(): void {
        $failures = [];

        // --- Case 1: sections registered with the expected ids, in order ---
        // #237: only the sections printed field by field (render_section_with_fields)
        // register Settings API sections and fields; the others print their own rows.
        self::reset_world();
        $settings = new PressHub_AI_Settings();
        $settings->register_settings();
        $sections    = $GLOBALS['SECTIONS']['presshub-ai'] ?? [];
        $section_ids = array_column( $sections, 'id' );
        $expected    = [ 'presshub_ai_github', 'presshub_ai_social' ];
        if ( $section_ids !== $expected ) {
            $failures[] = 'Sections should be registered in order ' . implode( ', ', $expected ) . '; got: ' . implode( ', ', $section_ids );
        }

        // --- Case 2: fields land in the right sections ---
        $fields = $GLOBALS['FIELDS']['presshub-ai'] ?? [];
        if ( array_diff( array_keys( $fields ), $expected ) ) {
            $failures[] = 'No settings fields outside the two printed sections; got: ' . implode( ', ', array_keys( $fields ) );
        }

        $github = array_column( $fields['presshub_ai_github'] ?? [], 'id' );
        if ( [ 'presshub_ai_github_token' ] !== $github ) {
            $failures[] = 'presshub_ai_github_token should be registered in presshub_ai_github; got: ' . implode( ', ', $github );
        }

        $social_fields = array_column( $fields['presshub_ai_social'] ?? [], 'id' );
        if ( [ 'presshub_ai_social_meta_enabled', 'presshub_ai_social_meta_all_posts' ] !== $social_fields ) {
            $failures[] = 'presshub_ai_social should hold the two metadata fields; got: ' . implode( ', ', $social_fields );
        }

        // --- Case 3: every registered option has a callable sanitize callback ---
        $registered = $GLOBALS['REGISTERED_SETTINGS'] ?? [];
        $expected_options = [
            'presshub_ai_github_token',
            'presshub_ai_fetch_urls',
            'presshub_ai_debug_prompts',
            'presshub_ai_rate_limit_enabled',
            'presshub_ai_rate_limit_per_hour',
            'presshub_ai_rate_limit_window_seconds',
            'presshub_ai_research_retention_days',
            'presshub_ai_research_orchestrator_result_retention_days',
            'presshub_ai_log_level',
            // Issue #80 — Settings-First: granular TTS payload debug toggle.
            'presshub_ai_log_tts_payloads',
            // Issue #131 — Settings-First: generation record retention window (days).
            'presshub_ai_generation_record_retention_days',
            // Issue #138 — Settings-First: log retention windows (days).
            'presshub_ai_log_file_retention_days',
            'presshub_ai_token_log_retention_days',
            'presshub_ai_audit_log_retention_days',
            'presshub_ai_log_export_max_span_days',
            'presshub_ai_log_export_max_size_mb',
            'presshub_ai_log_export_collapse_repeats',
            'presshub_ai_export_pull_rate_limit_per_hour',
            'presshub_ai_backup_keep',
            'presshub_ai_social_meta_enabled',
            'presshub_ai_social_meta_all_posts',
            'presshub_ai_remove_github_token',
            'presshub_ai_briefing_tts_model',
            'presshub_ai_briefing_tts_timeout',
            'presshub_ai_briefing_sources',
            'presshub_ai_briefing_schedule_enabled',
            'presshub_ai_briefing_harvest_time',
            'presshub_ai_briefing_generation_time',
            'presshub_ai_harvest_time_budget',
            'presshub_ai_dossier_enabled',
            'presshub_ai_memory_bridge_enabled',
            'presshub_ai_memory_bridge_mission',
            'presshub_ai_dossier_update_minutes',
            'presshub_ai_dossier_max_items',
            'presshub_ai_dossier_max_chars_per_item',
            'presshub_ai_dossier_prompt_chars',
            // Press release inbox (IMAP).
            'presshub_ai_press_inbox_enabled',
            'presshub_ai_press_inbox_host',
            'presshub_ai_press_inbox_port',
            'presshub_ai_press_inbox_encryption',
            'presshub_ai_press_inbox_verify_ssl',
            'presshub_ai_press_inbox_username',
            'presshub_ai_press_inbox_password',
            'presshub_ai_press_inbox_folder',
            'presshub_ai_press_inbox_processed_folder',
            'presshub_ai_press_inbox_allowed_senders',
            'presshub_ai_press_inbox_max_messages',
            'presshub_ai_press_inbox_max_age_hours',
            'presshub_ai_press_inbox_max_attachment_mb',
            'presshub_ai_press_inbox_timeout',
            'presshub_ai_press_inbox_extract_attachments',
            'presshub_ai_remove_press_inbox_password',
            // Social media monitoring (X / TikTok).
            'presshub_ai_social_monitor_enabled',
            'presshub_ai_social_monitor_interval_min',
            'presshub_ai_social_monitor_max_age_hours',
            'presshub_ai_social_monitor_max_posts_per_account',
            'presshub_ai_social_monitor_max_posts_per_harvest',
            'presshub_ai_social_monitor_x_list_url',
            'presshub_ai_social_monitor_transcribe_videos',
            'presshub_ai_social_monitor_max_video_seconds',
            'presshub_ai_social_monitor_max_video_mb',
            'presshub_ai_social_trending_enabled',
            'presshub_ai_social_trending_platform_x',
            'presshub_ai_social_trending_platform_tiktok',
            'presshub_ai_social_trending_platform_instagram',
            'presshub_ai_social_trending_platform_facebook',
            'presshub_ai_social_trending_keywords',
            'presshub_ai_social_trending_hashtags',
            'presshub_ai_social_trending_facebook_pages',
            'presshub_ai_social_trending_category',
            'presshub_ai_social_trending_post_mode',
            'presshub_ai_social_trending_post_status',
            'presshub_ai_social_trending_title',
            'presshub_ai_social_trending_max_items',
            'presshub_ai_social_trending_max_per_platform',
            'presshub_ai_social_trending_max_age_hours',
            'presshub_ai_social_trending_min_engagement',
            'presshub_ai_social_trending_excluded_words',
            'presshub_ai_social_trending_briefing_enabled',
            'presshub_ai_social_trending_summary_enabled',
            'presshub_ai_social_trending_briefing_count',
            'presshub_ai_curation_max_articles',
            'presshub_ai_curation_max_chars_per_article',
            'presshub_ai_briefing_text_preset',
            'presshub_ai_briefing_podcast_preset',
            'presshub_ai_briefing_target_duration',
            'presshub_ai_briefing_host_count',
            // Issue #90 — host-name fields intentionally hidden from UI.
            'presshub_ai_briefing_voice_female',
            'presshub_ai_briefing_voice_male',
            'presshub_ai_briefing_voice_tertiary',
            'presshub_ai_briefing_voice_speed',
            'presshub_ai_briefing_voice_pitch',
            'presshub_ai_briefing_audio_split_by_topic',
            'presshub_ai_briefing_podcast_languages',
            'presshub_ai_briefing_podcast_language_notes',
            'presshub_ai_briefing_podcast_language_voices',
            'presshub_ai_briefing_audio_transition_sfx',
            'presshub_ai_briefing_audio_intro_sfx',
            'presshub_ai_briefing_audio_outro_sfx',
            'presshub_ai_podcast_mp3_enabled',
            'presshub_ai_podcast_mp3_bitrate',
            'presshub_ai_briefing_tts_style',
            'presshub_ai_briefing_tts_custom_style',
            'presshub_ai_briefing_tts_payload_mode',
            'presshub_ai_briefing_tts_system_instruction',
            'presshub_ai_briefing_text_category',
            'presshub_ai_briefing_podcast_category',
            'presshub_ai_briefing_text_status',
            // Issue #65 — Settings-First: title prefix and date format
            // for the generated Text Story post.
            'presshub_ai_briefing_text_title_prefix',
            'presshub_ai_briefing_text_title_date_format',
            'presshub_ai_briefing_podcast_status',
            'presshub_ai_briefing_noon_schedule_enabled',
            'presshub_ai_briefing_noon_harvest_time',
            'presshub_ai_briefing_noon_generation_time',
            'presshub_ai_briefing_noon_text_title_prefix',
            'presshub_ai_briefing_podcast_title_prefix',
            'presshub_ai_briefing_noon_podcast_title_prefix',
            'presshub_ai_briefing_featured_image_ids_morning',
            'presshub_ai_briefing_featured_image_ids_noon',
            'presshub_ai_briefing_featured_image_source',
            'presshub_ai_briefing_podcast_featured_image_source',
            'presshub_ai_briefing_image_template',
            'presshub_ai_briefing_podcast_image_template',
            'presshub_ai_briefing_noon_image_template',
            'presshub_ai_briefing_noon_podcast_image_template',
            'presshub_ai_social_trending_image_template',
            'presshub_ai_light_story_image_template',
            'presshub_ai_social_trending_image_source',
            // Issue #132 — Editorial Memory
            'presshub_ai_memory_enabled',
            'presshub_ai_memory_daily_days',
            'presshub_ai_memory_background_days',
            'presshub_ai_memory_briefing_budget_chars',
            'presshub_ai_memory_podcast_budget_chars',
            'presshub_ai_memory_retention_days',
            'presshub_ai_briefing_memory_provider',
            'presshub_ai_briefing_memory_model',
            'presshub_ai_image_feature_enabled',
            'presshub_ai_image_prompt_provider',
            'presshub_ai_image_prompt_model',
            'presshub_ai_image_generation_provider',
            'presshub_ai_image_aspect_ratio',
            'presshub_ai_image_analysis_prompt',
            'presshub_ai_image_metadata_enabled',
            'presshub_ai_seo_auto_enabled',
            'presshub_ai_briefing_seo_enhance_enabled',
            'presshub_ai_seo_max_tags',
            'presshub_ai_seo_review_enabled',
            'presshub_ai_briefing_podcast_include_text',
            'presshub_ai_briefing_text_prompt',
            // Issue #90 — 11 new options (1 style selector + 9 per-style prompt overrides + 1 hidden host-name that we kept for legacy readers).
            'presshub_ai_briefing_podcast_style',
            'presshub_ai_briefing_podcast_prompt_1_default_greek_chat',
            'presshub_ai_briefing_podcast_prompt_2_default_greek_chat',
            'presshub_ai_briefing_podcast_prompt_3_default_greek_chat',
            'presshub_ai_briefing_podcast_prompt_1_bbc_broadcasting_standards',
            'presshub_ai_briefing_podcast_prompt_2_bbc_broadcasting_standards',
            'presshub_ai_briefing_podcast_prompt_3_bbc_broadcasting_standards',
            'presshub_ai_briefing_podcast_prompt_1_conversational_news_reporting',
            'presshub_ai_briefing_podcast_prompt_2_conversational_news_reporting',
            'presshub_ai_briefing_podcast_prompt_3_conversational_news_reporting',
            // Issue #90 — host-name options kept for legacy readers (UI hidden).
            'presshub_ai_briefing_host_female',
            'presshub_ai_briefing_host_male',
            'presshub_ai_briefing_host_tertiary',
            'presshub_ai_coauthor_provider',
            'presshub_ai_coauthor_model',
            'presshub_ai_coauthor_temperature',
            'presshub_ai_coauthor_max_tokens',
            'presshub_ai_coauthor_timeout',
            'presshub_ai_coauthor_max_source_chars',
            'presshub_ai_gemini_flex_tasks',
            'presshub_ai_gemini_flex_wait',
            'presshub_ai_gemini_batch_tasks',
            'presshub_ai_gemini_batch_wait',
            'presshub_ai_copilot_provider',
            'presshub_ai_copilot_model',
            'presshub_ai_copilot_temperature',
            'presshub_ai_copilot_max_tokens',
            'presshub_ai_copilot_timeout',
            'presshub_ai_briefing_text_provider',
            'presshub_ai_briefing_text_model',
            'presshub_ai_briefing_text_temperature',
            'presshub_ai_briefing_text_max_tokens',
            'presshub_ai_briefing_text_timeout',
            'presshub_ai_briefing_podcast_provider',
            'presshub_ai_briefing_podcast_model',
            'presshub_ai_briefing_podcast_temperature',
            'presshub_ai_briefing_podcast_max_tokens',
            'presshub_ai_briefing_podcast_timeout',
            'presshub_ai_briefing_podcast_tts_provider',
            // Issue #132 — Editorial Memory Options
            'presshub_ai_memory_enabled',
            'presshub_ai_memory_daily_days',
            'presshub_ai_memory_background_days',
            'presshub_ai_memory_briefing_budget_chars',
            'presshub_ai_memory_podcast_budget_chars',
            'presshub_ai_memory_retention_days',
            'presshub_ai_briefing_memory_provider',
            'presshub_ai_briefing_memory_model',
            'presshub_ai_briefing_tts_turn_pause_ms',
            'presshub_ai_tts_pronunciations',
            'presshub_ai_briefing_tts_topic_pause_ms',
            'presshub_ai_briefing_tts_request_delay_ms',
            'presshub_ai_briefing_tts_request_mode',
            'presshub_ai_briefing_tts_request_max_chars',
            'presshub_ai_briefing_tts_max_retries',
            'presshub_ai_briefing_tts_retry_backoff_ms',
            // Issue #153 — Gemini TTS rate limiting
            'presshub_ai_briefing_tts_requests_per_minute',
            'presshub_ai_briefing_tts_max_retry_wait_ms',
            'presshub_ai_briefing_tts_cron_retry_delay_min',
            'presshub_ai_qa_enabled',
            'presshub_ai_qa_include_briefings',
            'presshub_ai_qa_min_score',
            'presshub_ai_qa_notify_editor',
            'presshub_ai_qa_editor_email',
            'presshub_ai_qa_article_prompt',
            'presshub_ai_qa_briefing_prompt',
            // 2.47.0 — publish gate: legal and SEO checks
            'presshub_ai_qa_legal_action',
            'presshub_ai_qa_legal_fail_risk',
            'presshub_ai_qa_seo_action',
            'presshub_ai_qa_seo_min_score',
            'presshub_ai_qa_check_editors',
            'presshub_ai_qa_include_podcasts',
            'presshub_ai_qa_include_trending',
            // #490 — gate release sweep retry limit and backoff
            'presshub_ai_gate_release_sweep_max_attempts',
            'presshub_ai_gate_release_sweep_backoff_min',
            // #236 — Editorial QA's own model (empty: same as Co-author)
            'presshub_ai_qa_provider',
            'presshub_ai_qa_model',
            'presshub_ai_daily_dossier_provider',
            'presshub_ai_daily_dossier_model',
            // #233 — switches that were filter-only (Editorial knowledge tab, Briefing)
            'presshub_ai_policy_fiches_enabled',
            'presshub_ai_stakeholders_enabled',
            'presshub_ai_claim_check_enabled',
            'presshub_ai_pool_cleanup_enabled',
            'presshub_ai_podcast_show_notes_enabled',
            'presshub_ai_podcast_lead_enabled',
            'presshub_ai_pool_max_age_hours',
            'presshub_ai_pool_duplicate_similarity',
            'presshub_ai_policy_fiches_budgets',
            'presshub_ai_stakeholders_budgets',
            'presshub_ai_editorial_agenda_budgets',
            'presshub_ai_fact_checks_enabled',
            'presshub_ai_fact_check_days',
            'presshub_ai_fact_checks_budgets',
            'presshub_ai_social_trending_max_per_account',
            'presshub_ai_social_trending_times',
            // #429 — Daily News Research Articles slice 1: search settings and Web research model row.
            'presshub_ai_research_search_mode',
            'presshub_ai_research_max_queries_per_topic',
            'presshub_ai_research_search_languages',
            'presshub_ai_research_extra_search_languages',
            'presshub_ai_research_max_sources_per_website',
            'presshub_ai_research_min_source_languages',
            'presshub_ai_research_max_sources_per_topic',
            'presshub_ai_research_deepseek_fetch_top',
            'presshub_ai_research_search_provider',
            'presshub_ai_research_search_model',
            'presshub_ai_research_search_timeout',
            // #564 — slice 3: search router, PDF limits, DeepSeek router row and PDF reader row.
            'presshub_ai_research_search_routing',
            'presshub_ai_research_pdf_max_bytes',
            'presshub_ai_research_pdf_max_pages',
            'presshub_ai_research_search_deepseek_provider',
            'presshub_ai_research_search_deepseek_model',
            'presshub_ai_research_search_deepseek_timeout',
            'presshub_ai_research_pdf_provider',
            'presshub_ai_research_pdf_model',
            'presshub_ai_research_pdf_temperature',
            'presshub_ai_research_pdf_max_tokens',
            'presshub_ai_research_pdf_timeout',
            'presshub_ai_research_memory_wait_min',
            // Ongoing developing research stories.
            'presshub_ai_research_live_enabled',
            'presshub_ai_research_live_default_interval_hours',
            'presshub_ai_research_live_max_active',
            'presshub_ai_research_live_auto_pause_idle_checks',
            // #473 — S2a research orchestrator limits and its own frontier model row.
            'presshub_ai_research_orchestrator_max_turns_per_article',
            'presshub_ai_research_orchestrator_max_turns_per_round',
            'presshub_ai_research_max_cost_per_article',
            'presshub_ai_research_max_cost_per_day',
            'presshub_ai_research_round_max_searches',
            'presshub_ai_research_round_max_loops',
            'presshub_ai_research_approvers',
            'presshub_ai_research_orchestrator_provider',
            'presshub_ai_research_orchestrator_model',
            'presshub_ai_research_orchestrator_temperature',
            'presshub_ai_research_orchestrator_max_tokens',
            'presshub_ai_research_orchestrator_timeout',
            // #474 — S2b academic search switch and its Connections login.
            'presshub_ai_research_academic_search_enabled',
            'presshub_ai_research_academic_contact_email',
            'presshub_ai_research_academic_openalex_api_key',
            'presshub_ai_remove_research_academic_openalex_api_key',
            // #434 — Daily News Research Articles slice 2B: topic chooser settings, prompt and Research writer model row.
            'presshub_ai_research_articles_count',
            'presshub_ai_research_articles_dedup_days',
            'presshub_ai_research_articles_min_words',
            'presshub_ai_research_articles_max_words',
            'presshub_ai_research_topic_prompt',
            'presshub_ai_research_principles',
            'presshub_ai_research_principles_max_chars',
            'presshub_ai_research_principles_review_chars',
            'presshub_ai_research_lessons_max_count',
            'presshub_ai_research_lessons_max_chars',
            'presshub_ai_research_writer_provider',
            'presshub_ai_research_writer_model',
            'presshub_ai_research_writer_temperature',
            'presshub_ai_research_writer_max_tokens',
            'presshub_ai_research_writer_timeout',
            // #439 — #428 slice 2: team switches, single-writer prompt and research image template.
            'presshub_ai_research_article_image_template',
            // #442 — #428 slice 4: questions to editors during drafting.
            'presshub_ai_journalist_team_max_human_questions',
            'presshub_ai_journalist_team_human_answer_wait_min',
            // #445 — #428 slice 5: Approval Editor, approval wait, comment rounds, target status and approval spacing.
            'presshub_ai_journalist_team_approval_wait_hours',
            'presshub_ai_research_articles_stagger_min',
            // #451 — approval by email reply through a dedicated Connections approval mailbox.
            'presshub_ai_approval_mailbox_enabled',
            'presshub_ai_approval_mailbox_folder',
            'presshub_ai_approval_mailbox_processed_folder',
            'presshub_ai_approval_mailbox_max_messages',
            'presshub_ai_approval_mailbox_poll_minutes',
            'presshub_ai_approval_mailbox_host',
            'presshub_ai_approval_mailbox_port',
            'presshub_ai_approval_mailbox_encryption',
            'presshub_ai_approval_mailbox_verify_ssl',
            'presshub_ai_approval_mailbox_username',
            'presshub_ai_approval_mailbox_password',
            'presshub_ai_remove_approval_mailbox_password',
            'presshub_ai_approval_mailbox_timeout',
            // #549 — outgoing SMTP and Sent folder for approval emails, in Connections with the mailbox login.
            'presshub_ai_approval_mailbox_smtp_host',
            'presshub_ai_approval_mailbox_smtp_port',
            'presshub_ai_approval_mailbox_smtp_encryption',
            'presshub_ai_approval_mailbox_sent_folder',
            // #447 — #411 slices 3/4: enable switch, fallback grace, category and settings validation.
            'presshub_ai_research_articles_enabled',
            'presshub_ai_research_trigger_fallback_min',
            'presshub_ai_research_articles_category',
            // #533 — reader-facing AI-assistance note and named sign-off.
            'presshub_ai_research_ai_note_enabled',
            'presshub_ai_research_ai_note_template',
            'presshub_ai_research_ai_note_page_id',
            // #534 — correction and update notice templates for published research articles.
            'presshub_ai_research_correction_notice_template',
            'presshub_ai_research_update_notice_template',
            // #428/#430 slice 1 — AI journalist team settings, prompts, model rows and Corrections budget.
            'presshub_ai_journalist_team_prompt_editor',
            'presshub_ai_journalist_team_prompt_researcher',
            'presshub_ai_journalist_team_prompt_investigator',
            'presshub_ai_journalist_team_prompt_writer',
            'presshub_ai_journalist_team_prompt_fact_checker',
            'presshub_ai_journalist_team_prompt_copy_editor',
            'presshub_ai_journalist_team_prompt_legal_reviewer',
            'presshub_ai_journalist_team_prompt_seo_editor',
            'presshub_ai_journalist_editor_provider',
            'presshub_ai_journalist_editor_model',
            'presshub_ai_journalist_researcher_provider',
            'presshub_ai_journalist_researcher_model',
            'presshub_ai_journalist_investigator_provider',
            'presshub_ai_journalist_investigator_model',
            'presshub_ai_journalist_writer_provider',
            'presshub_ai_journalist_writer_model',
            'presshub_ai_journalist_fact_checker_provider',
            'presshub_ai_journalist_fact_checker_model',
            'presshub_ai_journalist_copy_editor_provider',
            'presshub_ai_journalist_copy_editor_model',
            'presshub_ai_journalist_legal_reviewer_provider',
            'presshub_ai_journalist_legal_reviewer_model',
            'presshub_ai_journalist_seo_editor_provider',
            'presshub_ai_journalist_seo_editor_model',
            'presshub_ai_corrections_budgets',
        ];

        $missing = array_diff( $expected_options, $registered );
        $extra   = array_diff( $registered, $expected_options );
        if ( $missing || $extra ) {
            $failures[] = 'Registered options should be exactly the expected set; missing: ' . implode( ', ', $missing ) . '; extra: ' . implode( ', ', $extra );
        }
        foreach ( $registered as $option ) {
            if ( empty( $GLOBALS['SANITIZE_CALLBACKS'][ $option ] ) || ! is_callable( $GLOBALS['SANITIZE_CALLBACKS'][ $option ] ) ) {
                $failures[] = "Option {$option} has no callable sanitize callback.";
            }
        }
        // The legacy single-model option must no longer be a form option.
        if ( in_array( 'presshub_ai_model', $registered, true ) ) {
            $failures[] = 'Legacy presshub_ai_model should not be registered as a form option.';
        }

        // --- Case 4: render invokes settings_fields + do_settings_sections and adds the help tab ---
        self::reset_world();
        $GLOBALS['CURRENT_USER_CAPS'] = [ 'manage_options', 'edit_others_posts' ];
        $settings = new PressHub_AI_Settings();
        $settings->register_settings();
        ob_start();
        $html = '';
        try {
            $settings->render_settings_page();
            $html = ob_get_clean();
        } catch ( Throwable $e ) {
            ob_end_clean();
            $failures[] = 'render_settings_page() threw with manage_options cap: ' . $e->getMessage();
        }
        // #309 (E2): without JavaScript the form saves one section through admin-post, never options.php.
        if ( false === strpos( $html, 'admin-post.php' ) || false !== strpos( $html, 'action="options.php"' ) || false === strpos( $html, 'name="action" value="' . PressHub_Settings_Sections::POST_ACTION . '"' ) || false === strpos( $html, 'name="presshub_settings_section"' ) ) {
            $failures[] = 'render_settings_page() should post the section form to admin-post.php with its action and section, not options.php.';
        }
        if ( ! empty( $GLOBALS['RENDERED_SETTINGS_FIELDS']['presshub_ai_options'] ) ) {
            $failures[] = 'render_settings_page() must not print settings_fields( presshub_ai_options ): a no-JS options.php submit saves the whole option group.';
        }
        // #246: the page renders one section pane (the default, Connections).
        if ( false === strpos( $html, 'id="presshub-tab-pane-connections"' ) ) {
            $failures[] = 'render_settings_page() should render the default section pane (Connections).';
        }
        $tabs = $GLOBALS['HELP_TABS'] ?? [];
        if ( empty( $tabs ) ) {
            $failures[] = 'render_settings_page() should register a help tab.';
        } else {
            $tab = end( $tabs );
            if ( ( $tab['id'] ?? '' ) !== 'presshub-ai-help' ) {
                $failures[] = 'Help tab id should be presshub-ai-help; got: ' . var_export( $tab, true );
            }
            if ( false === strpos( (string) ( $tab['content'] ?? '' ), 'PressHub AI' ) ) {
                $failures[] = 'Help tab content should mention PressHub AI; got: ' . var_export( $tab, true );
            }
        }
        if ( false === strpos( $html, 'presshub-ai-settings-form' ) ) {
            $failures[] = 'render_settings_page() should output the settings form.';
        }
        // #246: one section per page load; the fields below live in several sections.
        $html .= presshub_test_render_all_sections();
        if ( false === strpos( $html, 'name="presshub_ai_log_tts_payloads"' ) ) {
            $failures[] = 'render_settings_page() should output presshub_ai_log_tts_payloads input.';
        }
        if ( false === strpos( $html, 'name="presshub_ai_social_meta_enabled"' ) ) {
            $failures[] = 'render_settings_page() should output presshub_ai_social_meta_enabled input.';
        }
        if ( false === strpos( $html, 'name="presshub_ai_social_meta_all_posts"' ) ) {
            $failures[] = 'render_settings_page() should output presshub_ai_social_meta_all_posts input.';
        }
        if ( false === strpos( $html, 'name="presshub_ai_briefing_voice_pitch"' ) ) {
            $failures[] = 'render_settings_page() should output presshub_ai_briefing_voice_pitch input.';
        }
        if ( false === strpos( $html, 'name="presshub_ai_briefing_tts_model"' ) ) {
            $failures[] = 'render_settings_page() should output presshub_ai_briefing_tts_model input.';
        }
        foreach ( [
            'presshub_ai_qa_enabled',
            'presshub_ai_qa_include_briefings',
            'presshub_ai_qa_min_score',
            'presshub_ai_qa_notify_editor',
            'presshub_ai_qa_editor_email',
            'presshub_ai_qa_article_prompt',
            'presshub_ai_qa_briefing_prompt',
            'presshub_ai_qa_legal_action',
            'presshub_ai_qa_legal_fail_risk',
            'presshub_ai_qa_seo_action',
            'presshub_ai_qa_seo_min_score',
            'presshub_ai_qa_check_editors',
            'presshub_ai_qa_include_podcasts',
            'presshub_ai_qa_include_trending',
            'presshub_ai_gate_release_sweep_max_attempts',
            'presshub_ai_gate_release_sweep_backoff_min',
        ] as $qa_field ) {
            if ( false === strpos( $html, 'name="' . $qa_field . '"' ) ) {
                $failures[] = "render_settings_page() should output {$qa_field} input.";
            }
        }

        // --- Case 5: capability gate — no cap means wp_die, no form output ---
        self::reset_world();
        $GLOBALS['CURRENT_USER_CAPS'] = [];
        $settings = new PressHub_AI_Settings();
        ob_start();
        $thrown = null;
        try {
            $settings->render_settings_page();
        } catch ( Throwable $e ) {
            $thrown = $e;
        }
        $output = ob_get_clean();
        if ( ! $thrown || false === stripos( $thrown->getMessage(), 'permission' ) ) {
            $failures[] = 'render_settings_page() should wp_die without the settings cap; got: ' . ( $thrown ? $thrown->getMessage() : 'no exception' );
        }
        if ( false !== strpos( $output, '<form' ) ) {
            $failures[] = 'render_settings_page() must not emit the form without the settings cap.';
        }

        // --- Case 6: presshub_ai_settings_cap filter widens and narrows the gate ---
        self::reset_world();
        $GLOBALS['CURRENT_USER_CAPS'] = [ 'edit_others_posts' ];
        add_filter( 'presshub_ai_settings_cap', function () { return 'edit_others_posts'; } );
        $settings = new PressHub_AI_Settings();
        ob_start();
        $html = '';
        try {
            $settings->render_settings_page();
            $html = ob_get_clean();
        } catch ( Throwable $e ) {
            ob_end_clean();
            $failures[] = 'render_settings_page() should render with the filtered cap: ' . $e->getMessage();
        }
        if ( false === strpos( $html, 'presshub-ai-settings-form' ) ) {
            $failures[] = 'render_settings_page() should output the form when the filtered cap is held.';
        }

        self::reset_world();
        $GLOBALS['CURRENT_USER_CAPS'] = [ 'edit_posts' ]; // holds manage_options but NOT the filtered cap
        add_filter( 'presshub_ai_settings_cap', function () { return 'edit_others_posts'; } );
        $settings = new PressHub_AI_Settings();
        ob_start();
        $thrown = null;
        try {
            $settings->render_settings_page();
        } catch ( Throwable $e ) {
            $thrown = $e;
        }
        ob_end_clean();
        if ( ! $thrown || false === stripos( $thrown->getMessage(), 'permission' ) ) {
            $failures[] = 'render_settings_page() should reject when the user lacks the filtered cap; got: ' . ( $thrown ? $thrown->getMessage() : 'no exception' );
        }

        // --- Case 7: masked API-key display (P4) ---
        self::reset_world();
        $GLOBALS['OPTIONS_STORE']['presshub_ai_github_token'] = 'sk-1234567890';
        $settings = new PressHub_AI_Settings();
        ob_start();
        $settings->render_github_token_field();
        $html = ob_get_clean();
        if ( false === strpos( $html, '••••7890' ) ) {
            $failures[] = 'API key field should display the masked key (last 4 chars); got: ' . $html;
        }
        if ( false !== strpos( $html, 'sk-1234567890' ) ) {
            $failures[] = 'API key field must never render the raw key.';
        }

        // --- Case 8: legacy presshub_ai_model migration, idempotent ---
        self::reset_world();
        $GLOBALS['OPTIONS_STORE']['presshub_ai_provider'] = 'anthropic';
        $GLOBALS['OPTIONS_STORE']['presshub_ai_model']    = 'gpt-4o-legacy';
        PressHub_AI_Settings::migrate_legacy_model();
        if ( ( $GLOBALS['OPTIONS_STORE']['presshub_ai_model_anthropic'] ?? null ) !== 'gpt-4o-legacy' ) {
            $failures[] = 'Migration should copy the legacy model into the active provider key (anthropic).';
        }
        if ( empty( $GLOBALS['OPTIONS_STORE']['presshub_ai_migrated_models'] ) ) {
            $failures[] = 'Migration should set presshub_ai_migrated_models.';
        }
        // Idempotent: a second run must not overwrite a newer value.
        $GLOBALS['OPTIONS_STORE']['presshub_ai_model_anthropic'] = 'claude-3-5-sonnet-20241022';
        PressHub_AI_Settings::migrate_legacy_model();
        if ( $GLOBALS['OPTIONS_STORE']['presshub_ai_model_anthropic'] !== 'claude-3-5-sonnet-20241022' ) {
            $failures[] = 'Migration must be idempotent (must not re-run once the flag is set).';
        }
        // Only-if-empty: a pre-existing per-provider value is never overwritten.
        self::reset_world();
        $GLOBALS['OPTIONS_STORE']['presshub_ai_provider']        = 'anthropic';
        $GLOBALS['OPTIONS_STORE']['presshub_ai_model']           = 'legacy-value';
        $GLOBALS['OPTIONS_STORE']['presshub_ai_model_anthropic'] = 'claude-3';
        PressHub_AI_Settings::migrate_legacy_model();
        if ( $GLOBALS['OPTIONS_STORE']['presshub_ai_model_anthropic'] !== 'claude-3' ) {
            $failures[] = 'Migration must not overwrite a non-empty per-provider model.';
        }
        // Gemini target key works too.
        self::reset_world();
        $GLOBALS['OPTIONS_STORE']['presshub_ai_provider'] = 'gemini';
        $GLOBALS['OPTIONS_STORE']['presshub_ai_model']    = 'gemini-legacy';
        PressHub_AI_Settings::migrate_legacy_model();
        if ( ( $GLOBALS['OPTIONS_STORE']['presshub_ai_model_gemini'] ?? null ) !== 'gemini-legacy' ) {
            $failures[] = 'Migration should target the gemini key when gemini is active.';
        }

        // --- Case 9: "Remove stored key" checkboxes + retention field render ---
        self::reset_world();
        $GLOBALS['OPTIONS_STORE']['presshub_ai_github_token']      = '«redacted:ghp-…»';
        $settings = new PressHub_AI_Settings();
        foreach ( [
            'render_github_token_field'      => 'presshub_ai_remove_github_token',
        ] as $renderer => $remove_flag ) {
            ob_start();
            $settings->{$renderer}();
            $html = ob_get_clean();
            if ( false === strpos( $html, 'name="' . $remove_flag . '"' ) ) {
                $failures[] = "{$renderer} should render the {$remove_flag} checkbox; got: " . $html;
            }
        }
        // Without a saved key no masked value is shown.
        self::reset_world();
        $settings = new PressHub_AI_Settings();
        ob_start();
        $settings->render_github_token_field();
        $html = ob_get_clean();
        if ( false !== strpos( $html, '••••' ) ) {
            $failures[] = 'render_github_token_field() must not show a masked key when no key is saved.';
        }
        // Retention field renders with the default value and its option id.
        self::reset_world();
        $settings = new PressHub_AI_Settings();
        ob_start();
        $settings->render_research_retention_days_field();
        $html = ob_get_clean();
        if ( false === strpos( $html, 'name="presshub_ai_research_retention_days"' ) || false === strpos( $html, 'value="30"' ) ) {
            $failures[] = 'render_research_retention_days_field() should render the option with the 30-day default; got: ' . $html;
        }

        // --- Case 10: save_settings AJAX handler ---
        require_once __DIR__ . '/../includes/class-ajax-handlers.php';
        self::reset_world();
        $GLOBALS['NONCE_VALID'] = true;
        $GLOBALS['CURRENT_USER_CAPS'] = [ 'manage_options', 'edit_others_posts' ];
        $_POST = [
            'nonce'                 => 'valid_nonce',
            'presshub_ai_fetch_urls'=> '1',
            // #309 (E1): removed options are not registered, so they are not saved.
            'presshub_ai_provider'  => 'gemini',
            'presshub_ai_model_gemini' => 'gemini-2.0-flash',
            'presshub_ai_max_tokens_gemini' => '12000',
        ];

        $ajax = new PressHub_AI_Ajax_Handlers();
        $thrown = false;
        try {
            $ajax->save_settings();
        } catch ( Throwable $e ) {
            $thrown = true;
        }

        if ( empty( $GLOBALS['OPTIONS_STORE']['presshub_ai_fetch_urls'] ) ) {
            $failures[] = 'save_settings AJAX should save presshub_ai_fetch_urls.';
        }
        foreach ( [ 'presshub_ai_provider', 'presshub_ai_model_gemini', 'presshub_ai_max_tokens_gemini' ] as $gone ) {
            if ( array_key_exists( $gone, $GLOBALS['OPTIONS_STORE'] ) ) {
                $failures[] = "save_settings AJAX must not save the removed option {$gone}.";
            }
        }

        if ( $failures ) {
            fwrite( STDERR, "FAIL\n" );
            foreach ( $failures as $f ) {
                fwrite( STDERR, "  - {$f}\n" );
            }
            exit( 1 );
        }
        echo "OK\n";
    }

    private static function reset_world(): void {
        $GLOBALS['OPTIONS_STORE']            = [];
        $GLOBALS['CURRENT_USER_CAPS']        = [];
        $GLOBALS['CURRENT_USER_ID']          = 0;
        $GLOBALS['REGISTERED_SETTINGS']      = [];
        $GLOBALS['SANITIZE_CALLBACKS']       = [];
        $GLOBALS['SECTIONS']                 = [];
        $GLOBALS['FIELDS']                   = [];
        $GLOBALS['RENDERED_SECTIONS']        = [];
        $GLOBALS['RENDERED_SETTINGS_FIELDS'] = [];
        $GLOBALS['HELP_TABS']                = [];
        $GLOBALS['FILTERS']                  = [];
    }
}

SettingsPageTest::run();
