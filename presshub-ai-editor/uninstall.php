<?php
/**
 * PressHub AI Editor — uninstall handler.
 *
 * Runs when the plugin is deleted from the Plugins screen (after
 * deactivation). Removes everything the plugin created:
 *
 *   - every presshub_ai_* option (provider, models, tuning, API keys,
 *     rate limits, preset library, migration flag, retention);
 *   - per-user metas (author presets, default preset, disabled defaults)
 *     for ALL users;
 *   - every presshub_research log post (deep-research history).
 *
 * Research crons are cleared here as well (belt-and-braces; the
 * deactivation hook already clears them).
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

$presshub_ai_options = [
    // General / provider.
    'presshub_ai_provider',
    'presshub_ai_model',
    // Per-provider model + tuning.
    'presshub_ai_model_openai',
    'presshub_ai_model_anthropic',
    'presshub_ai_model_gemini',
    'presshub_ai_temperature_openai',
    'presshub_ai_temperature_anthropic',
    'presshub_ai_temperature_gemini',
    'presshub_ai_max_tokens_openai',
    'presshub_ai_max_tokens_anthropic',
    'presshub_ai_max_tokens_gemini',
    'presshub_ai_timeout_openai',
    'presshub_ai_timeout_anthropic',
    'presshub_ai_timeout_gemini',
    // Secrets (autoload disabled).
    'presshub_ai_api_key',
    // #237: removed in 2.46.0; a differing key may be kept one more release.
    'presshub_ai_gemini_api_key',
    'presshub_ai_briefing_tts_api_key',
    'presshub_ai_remove_briefing_tts_api_key',
    'presshub_ai_google_cloud_api_key',
    'presshub_ai_github_token',
    // "Remove stored key" checkboxes (stored as 0/1 flags).
    'presshub_ai_remove_api_key',
    'presshub_ai_remove_google_cloud_api_key',
    'presshub_ai_remove_github_token',
    // Provider extras.
    'presshub_ai_openai_org',
    'presshub_ai_anthropic_version',
    'presshub_ai_imagen_region',
    'presshub_ai_gcloud_project_id',
    // Removed in 2.95.0 (clean-up 4) with Google Cloud TTS.
    'presshub_ai_briefing_tts_engine',
    // Rate limits + research retention.
    'presshub_ai_rate_limit_enabled',
    'presshub_ai_rate_limit_per_hour',
    'presshub_ai_rate_limit_window_seconds',
    'presshub_ai_research_retention_days',
    // #456: logs & diagnostics export limits.
    'presshub_ai_log_export_max_span_days',
    'presshub_ai_log_export_max_size_mb',
    'presshub_ai_log_export_collapse_repeats',
    // #513: on-demand export pull rate limit and hashed pull token.
    'presshub_ai_export_pull_rate_limit_per_hour',
    'presshub_social_export_pull_token',
    // Presets + migration flag.
    'presshub_ai_default_presets',
    'presshub_ai_migrated_models',
    // Press release inbox (IMAP), including the stored mailbox password.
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
    'presshub_ai_approval_mailbox_enabled',
    'presshub_ai_approval_mailbox_host',
    'presshub_ai_approval_mailbox_port',
    'presshub_ai_approval_mailbox_encryption',
    'presshub_ai_approval_mailbox_verify_ssl',
    'presshub_ai_approval_mailbox_username',
    'presshub_ai_approval_mailbox_password',
    'presshub_ai_remove_approval_mailbox_password',
    'presshub_ai_journalist_team_enabled',
    'presshub_ai_journalist_team_fallback_enabled',
    'presshub_ai_journalist_team_max_drafting_rounds',
    'presshub_ai_journalist_team_max_calls',
    'presshub_ai_journalist_team_max_active_minutes',
    'presshub_ai_journalist_team_fact_checker_enabled',
    'presshub_ai_journalist_team_copy_editor_enabled',
    'presshub_ai_journalist_team_legal_reviewer_enabled',
    'presshub_ai_journalist_team_seo_editor_enabled',
    'presshub_ai_journalist_team_approval_editor',
    'presshub_ai_journalist_team_max_comment_rounds',
    'presshub_ai_research_articles_status',
    'presshub_ai_research_writer_prompt',
    'presshub_ai_approval_mailbox_timeout',
    'presshub_ai_approval_mailbox_folder',
    'presshub_ai_approval_mailbox_processed_folder',
    'presshub_ai_approval_mailbox_max_messages',
    'presshub_ai_approval_mailbox_poll_minutes',
    // #549: outgoing approval mailbox (SMTP) and Sent folder.
    'presshub_ai_approval_mailbox_smtp_host',
    'presshub_ai_approval_mailbox_smtp_port',
    'presshub_ai_approval_mailbox_smtp_encryption',
    'presshub_ai_approval_mailbox_sent_folder',
    // Social media monitoring (X / TikTok) settings and post store.
    'presshub_ai_social_monitor_enabled',
    'presshub_ai_social_monitor_interval_min',
    'presshub_ai_social_monitor_max_age_hours',
    'presshub_ai_social_monitor_max_posts_per_account',
    'presshub_ai_social_monitor_max_posts_per_harvest',
    'presshub_ai_social_monitor_x_list_url',
    'presshub_ai_social_monitor_transcribe_videos',
    'presshub_ai_social_monitor_max_video_seconds',
    'presshub_ai_social_monitor_max_video_mb',
    'presshub_ai_social_monitor_posts',
    'presshub_ai_social_monitor_last_scan',
    'presshub_ai_social_monitor_scan_started',
    'presshub_ai_social_monitor_research_queue',
    'presshub_ai_social_search_worker_seen',
    // Document portal ingestion store.
    'presshub_ai_document_portal_docs',
    'presshub_ai_document_portal_seen',
    'presshub_ai_document_portal_seen_failures',
    'presshub_ai_document_portal_seeded_portals',
    'presshub_ai_document_portal_last_scan',
    'presshub_ai_document_portal_scan_started',
    'presshub_ai_social_trending_enabled',
    'presshub_ai_social_trending_interval_hours',
    'presshub_ai_social_trending_share_after_hour',
    'presshub_ai_social_trending_quiet_from_hour',
    'presshub_ai_social_trending_quiet_until_hour',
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
    'presshub_ai_social_trending_briefing_pool',
    'presshub_ai_pool_first_seen',
    'presshub_ai_social_trending_state',
    'presshub_ai_social_trending_candidates',
    'presshub_ai_social_trending_posts',
    'presshub_ai_social_trending_ig_tag_ids',
    'presshub_ai_social_trending_images',
    'presshub_social_light_story_state',
    'presshub_social_light_story_recent',
    'presshub_ai_image_metadata_enabled',
    'presshub_ai_image_prompt_templates',
    'presshub_ai_briefing_image_template',
    'presshub_ai_briefing_podcast_image_template',
    'presshub_ai_briefing_noon_image_template',
    'presshub_ai_briefing_noon_podcast_image_template',
    'presshub_ai_social_trending_image_template',
    'presshub_ai_social_trending_image_source',
    'presshub_ai_briefing_pending_steps',
    'presshub_ai_briefing_pending_steps_lock',
    'presshub_ai_briefing_steps_started',
    'presshub_ai_memory_bridge_enabled',
    'presshub_ai_memory_bridge_queue',
    'presshub_ai_memory_bridge_retained',
    'presshub_ai_memory_bridge_status',
    'presshub_ai_memory_bridge_backfill',
    'presshub_ai_memory_bridge_digests',
    'presshub_ai_memory_bridge_people',
    'presshub_ai_memory_bridge_research_retained',
    'presshub_ai_batch_probe_runs',
    'presshub_ai_memory_bridge_mission',
    'presshub_ai_seo_auto_enabled',
    'presshub_ai_briefing_seo_enhance_enabled',
    'presshub_ai_seo_max_tags',
    'presshub_ai_seo_review_enabled',
    'presshub_ai_editorial_agenda',
    'presshub_ai_editorial_agenda_history',
    'presshub_ai_editorial_agenda_suggestion',
    'presshub_ai_stakeholders',
    'presshub_ai_corrections',
    'presshub_ai_corrections_invalidated',
    'presshub_ai_policy_fiches',
    'presshub_ai_discovered_models',
    'presshub_ai_policy_candidates',
    'presshub_ai_policy_alerts',
    'presshub_ai_policy_draft_state',
    'presshub_ai_editorial_agenda_budgets',
    'presshub_ai_stakeholders_budgets',
    'presshub_ai_policy_fiches_budgets',
    // Podcast post switches.
    'presshub_ai_podcast_show_notes_enabled',
    'presshub_ai_podcast_lead_enabled',
    'presshub_ai_podcast_mp3_enabled',
    'presshub_ai_podcast_mp3_bitrate',
    'presshub_ai_podcast_mp3_queue',
    'presshub_ai_migrated_social_fiche_budgets',
    // Settings clean-up (#237): its bookkeeping and the pre-clean-up copy.
    'presshub_settings_cleanup_version',
    'presshub_settings_cleanup_report',
    'presshub_settings_cleanup_export',
    'presshub_settings_cleanup_export_2',
    'presshub_settings_cleanup_export_3',
    'presshub_settings_cleanup_export_4',
    'presshub_settings_cleanup_export_5',
    'presshub_settings_cleanup_export_6',
    'presshub_settings_cleanup_notice',
    'presshub_settings_cleanup_lock',
];

// #309 (E7): every registered setting, from the registry itself, so a new
// setting is removed without editing this list ...
$presshub_ai_registry = defined( 'ABSPATH' ) && is_readable( __DIR__ . '/includes/settings-registry-data.php' ) ? include __DIR__ . '/includes/settings-registry-data.php' : [];
if ( is_array( $presshub_ai_registry ) ) {
    $presshub_ai_options = array_merge( $presshub_ai_options, array_keys( $presshub_ai_registry ) );
}
// ... and the stores and state PressHub keeps outside the registry.
$presshub_ai_options = array_merge( $presshub_ai_options, [
    'presshub_ai_configured_providers',
    'presshub_ai_providers_migrated',
    'presshub_ai_taxonomy_presets',
    'presshub_ai_role_presets',
    'presshub_social_tiktok_shorts_music_library',
    'presshub_social_youtube_refresh_token',
    'presshub_social_youtube_channel',
    'presshub_social_youtube_needs_reconnect',
    'presshub_social_youtube_paused_until',
    'presshub_ai_memory_backfill_state',
    // AI journalist team preview records (#428/#430); team settings are registry options.
    'presshub_ai_journalist_team_previews',
    'presshub_ai_journalist_team_run_index',
    'presshub_ai_journalist_team_history_db_version',
    // #434 research topic repeat ledger (runtime state).
    'presshub_ai_research_articles_recent',
    'presshub_ai_log_file_suffix',
    'presshub_ai_log_paths_version',
    'presshub_ai_audit_logs_db_version',
    'presshub_ai_generation_records_db_version',
    'presshub_ai_prompt_versions_db_version',
    'presshub_ai_prompt_versions_baseline',
    'presshub_ai_memory_db_version',
    'presshub_ai_qa_reviews_db_version',
    'presshub_ai_token_logs_db_version',
    'presshub_social_worker_last_seen',
    'presshub_social_worker_sessions',
    // One-time migration and repair flags.
    'presshub_ai_migrated_models',
    'presshub_ai_migrated_max_tokens',
    'presshub_ai_migrated_source_unicode',
    'presshub_ai_migrated_provider_store_precedence',
    'presshub_ai_migrated_deprecated_gemini',
    'presshub_social_upgraded_prompts_v284',
    'presshub_social_upgraded_prompts_v269',
    'presshub_social_repaired_v263',
    'presshub_social_migrated_prompt_newlines',
    'presshub_social_migrated_light_story_category',
] );
$presshub_ai_options = array_values( array_unique( $presshub_ai_options ) );

// Per-user preset data for every user.
$presshub_ai_user_meta_keys = [
    'presshub_ai_author_presets',
    'presshub_ai_default_preset_id',
    'presshub_ai_disabled_default_presets',
    // #309 (E7): the dismissed "What's new in settings" panel.
    'presshub_settings_whats_new_246_dismissed',
];

// C-6/P-4 (Antigravity review): with $wpdb available, the per-user metas
// collapse into ONE bulk DELETE — no user enumeration at all. Without it
// (hostile hosts), walk users in 200-user batches so uninstall stays
// bounded on large sites.
global $wpdb;

if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->usermeta ) ) {
    $presshub_ai_placeholders = implode( ', ', array_fill( 0, count( $presshub_ai_user_meta_keys ), '%s' ) );
    $wpdb->query( $wpdb->prepare(
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name from $wpdb; the %s placeholders are built from the key count.
        "DELETE FROM {$wpdb->usermeta} WHERE meta_key IN ( {$presshub_ai_placeholders} )",
        $presshub_ai_user_meta_keys
    ) );
} else {
    $presshub_ai_offset = 0;
    while ( true ) {
        $presshub_ai_user_ids = get_users( [
            'fields' => 'ID',
            'number' => 200,
            'offset' => $presshub_ai_offset,
        ] );
        if ( empty( $presshub_ai_user_ids ) ) {
            break;
        }
        foreach ( $presshub_ai_user_ids as $presshub_ai_user_id ) {
            foreach ( $presshub_ai_user_meta_keys as $presshub_ai_meta_key ) {
                delete_user_meta( $presshub_ai_user_id, $presshub_ai_meta_key );
            }
        }
        $presshub_ai_offset += count( $presshub_ai_user_ids );
    }
}

// #309 (E7): everything a site holds, run once per site on multisite (posts,
// post meta, options, transients and crons are per site; user meta is not).
$presshub_ai_uninstall_site = static function () use ( $presshub_ai_options ): void {
    global $wpdb;
    foreach ( $presshub_ai_options as $presshub_ai_option ) {
        delete_option( $presshub_ai_option );
    }
    // Dynamic research runtime state (#439): fixed option names and the dated
    // run records named by the run index (the prefix SQL below catches any
    // leftovers on a real WordPress install).
    $presshub_ai_research_run_index = get_option( 'presshub_ai_research_articles_runs', [] );
    foreach ( [ 'presshub_ai_research_articles_lock', 'presshub_ai_research_articles_posts', 'presshub_ai_research_articles_runs', 'presshub_ai_research_articles_pipeline_fired', 'presshub_ai_research_notifications_sent', 'presshub_ai_research_approvers_migrated', 'presshub_ai_research_live_stories', 'presshub_ai_journalist_team_questions_db_version', 'presshub_ai_journalist_team_approval_db_version', 'presshub_ai_journalist_team_approval_slots', 'presshub_ai_journalist_team_approval_posts', 'presshub_ai_approval_mail_db_version', 'presshub_ai_research_orchestrator_db_version', 'presshub_ai_research_orchestrator_day_costs', 'presshub_ai_research_orchestrator_notices', 'presshub_ai_approval_mailbox_poll_lock' ] as $presshub_ai_research_option ) {
        delete_option( $presshub_ai_research_option );
    }
    foreach ( (array) ( is_array( $presshub_ai_research_run_index ) ? $presshub_ai_research_run_index : [] ) as $presshub_ai_research_date ) {
        delete_option( 'presshub_ai_research_articles_run_' . (string) $presshub_ai_research_date );
    }
    // #442: team questions table and post markers.
    if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->prefix ) && method_exists( $wpdb, 'query' ) ) {
        $presshub_ai_questions_table = (string) $wpdb->prefix . 'presshub_journalist_team_questions';
        $wpdb->query( "DROP TABLE IF EXISTS {$presshub_ai_questions_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name built from the WordPress table prefix.
        $presshub_ai_approval_tokens_table = (string) $wpdb->prefix . 'presshub_journalist_team_approval_tokens';
        $wpdb->query( "DROP TABLE IF EXISTS {$presshub_ai_approval_tokens_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name built from the WordPress table prefix.
    }
    if ( function_exists( 'delete_transient' ) ) {
        foreach ( [
            'presshub_connection_status',
            'presshub_social_youtube_access_token',
            'presshub_social_youtube_long_uploads',
            'presshub_ai_log_exposure_status',
            'presshub_ai_backup_exposure',
            'presshub_ai_qa_held_count',
            'presshub_ai_step_sweep_lock',
            'presshub_ai_gate_release_sweep_lock',
        ] as $presshub_ai_transient ) {
            delete_transient( $presshub_ai_transient );
        }
    }
    // Transients with a per-user or per-request suffix (settings import,
    // no-JS save result, YouTube OAuth state, TTS pacing), and the audio run
    // locks of each date and edition (2.74.0), and the daily dossiers (2.93.0).
    if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'esc_like' ) ) {
        foreach ( [ '_transient_presshub_', '_transient_timeout_presshub_', 'presshub_ai_audio_run_lock_', 'presshub_ai_dossier_day_', 'presshub_ai_dossier_lock_', 'presshub_ai_memory_recall_', 'presshub_ai_social_search_', 'presshub_ai_document_portal_body_', 'presshub_ai_research_articles_', 'presshub_ai_journalist_team_lock_', 'presshub_ai_journalist_team_run_' ] as $presshub_ai_prefix ) {
            $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like( $presshub_ai_prefix ) . '%'
            ) );
        }
    }

    // All research log posts (any status), 200 per batch.
    $presshub_ai_offset = 0;
    while ( true ) {
        $presshub_ai_research_posts = get_posts( [
            'post_type'      => 'presshub_research',
            'post_status'    => 'any',
            'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded uninstall batch of 200 research posts.
            'offset'         => $presshub_ai_offset,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ] );
        if ( empty( $presshub_ai_research_posts ) ) {
            break;
        }
        foreach ( $presshub_ai_research_posts as $presshub_ai_post_id ) {
            wp_delete_post( $presshub_ai_post_id, true );
        }
        $presshub_ai_offset += count( $presshub_ai_research_posts );
    }

    // SEO metadata and SEO review results stored on posts.
    if ( function_exists( 'delete_post_meta_by_key' ) ) {
        delete_post_meta_by_key( '_presshub_ai_seo' );
        delete_post_meta_by_key( '_presshub_ai_image_aspect' );
        delete_post_meta_by_key( '_presshub_ai_image_template' );
        delete_post_meta_by_key( '_presshub_ai_image_source_kind' );
        delete_post_meta_by_key( '_presshub_ai_image_style_hash' );
        delete_post_meta_by_key( '_presshub_ai_image_summary' );
        delete_post_meta_by_key( '_presshub_ai_image_subject_tags' );
        delete_post_meta_by_key( '_presshub_trending_ai_image_queued' );
        delete_post_meta_by_key( '_presshub_trending_ai_release_pending' );
        delete_post_meta_by_key( '_presshub_trending_ai_watchdog_release' );
        delete_post_meta_by_key( '_presshub_trending_ai_image_cuts' );
        delete_post_meta_by_key( '_presshub_journalist_team_state' );
        delete_post_meta_by_key( '_presshub_journalist_team_last_failure' );
        delete_post_meta_by_key( '_presshub_drafting_version_hash' );
        delete_post_meta_by_key( '_presshub_research_article_date' );
        delete_post_meta_by_key( '_presshub_research_article_topic_key' );
        delete_post_meta_by_key( '_presshub_research_article_story_key' );
        delete_post_meta_by_key( '_presshub_research_article_sources' );
        delete_post_meta_by_key( '_presshub_research_article_path' );
        delete_post_meta_by_key( '_presshub_journalist_team_human_contributions' );
        delete_post_meta_by_key( '_presshub_journalist_team_open_questions' );
        delete_post_meta_by_key( '_presshub_journalist_team_approval' );
        delete_post_meta_by_key( '_presshub_research_article_fallback' );
        delete_post_meta_by_key( '_presshub_research_article_fallback_reason' );
        delete_post_meta_by_key( '_presshub_research_article_memory_retained' );
        delete_post_meta_by_key( '_presshub_research_article_warning' );
        delete_post_meta_by_key( '_presshub_research_article_slot' );
        delete_post_meta_by_key( '_presshub_research_corrections' );
        delete_post_meta_by_key( '_presshub_research_corrections_html' );
        delete_post_meta_by_key( '_presshub_research_orchestrator_usage' );
        delete_post_meta_by_key( '_presshub_research_orchestrator_notice' );
        delete_post_meta_by_key( '_presshub_research_live_story' );
        delete_post_meta_by_key( '_presshub_research_live_pending_update' );
        delete_post_meta_by_key( '_presshub_light_story_source' );
        delete_post_meta_by_key( '_presshub_light_story_date' );
        delete_post_meta_by_key( '_presshub_ai_seo_review' );
        delete_post_meta_by_key( '_presshub_policy_source_hash' );
        delete_post_meta_by_key( '_presshub_stakeholders_source_hash' );
    }

    // #473 S2a: drop the research orchestrator stored tool-result table.
    if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->prefix ) && method_exists( $wpdb, 'query' ) ) {
        $presshub_ai_orch_table = $wpdb->prefix . 'presshub_research_orchestrator_results';
        $wpdb->query( "DROP TABLE IF EXISTS `{$presshub_ai_orch_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- validated plugin table name.
    }

    // #428 slice 3 (#441): drop the team history table (prefix presshub_ makes it part of backups).
    if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->prefix ) && method_exists( $wpdb, 'query' ) ) {
        $presshub_ai_history_table = $wpdb->prefix . 'presshub_journalist_team_history';
        $wpdb->query( "DROP TABLE IF EXISTS `{$presshub_ai_history_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- validated plugin table name.
    }

    // #536 slice 4: drop the research lessons table (prefix presshub_ makes it part of backups).
    if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->prefix ) && method_exists( $wpdb, 'query' ) ) {
        $presshub_ai_lessons_table = $wpdb->prefix . 'presshub_research_lessons';
        $wpdb->query( "DROP TABLE IF EXISTS `{$presshub_ai_lessons_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- validated plugin table name.
    }

    // #549: drop the approval mailbox sent/received mail record table.
    if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->prefix ) && method_exists( $wpdb, 'query' ) ) {
        $presshub_ai_approval_mail_table = $wpdb->prefix . 'presshub_approval_mail';
        $wpdb->query( "DROP TABLE IF EXISTS `{$presshub_ai_approval_mail_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- validated plugin table name.
    }

    // Belt-and-braces: no scheduled work may survive uninstall.
    wp_clear_scheduled_hook( 'presshub_ai_cleanup_research' );
    wp_clear_scheduled_hook( 'presshub_ai_do_research' );
    wp_clear_scheduled_hook( 'presshub_ai_social_trending_tick' );
    wp_clear_scheduled_hook( 'presshub_social_light_story_tick' );
    wp_clear_scheduled_hook( 'presshub_ai_research_articles_tick' );
    wp_clear_scheduled_hook( 'presshub_ai_approval_mailbox_poll' );
    if ( function_exists( 'wp_unschedule_hook' ) ) {
        wp_unschedule_hook( 'presshub_ai_social_trending_ai_image' );
        wp_unschedule_hook( 'presshub_ai_podcast_mp3_delete_wav' );
        wp_unschedule_hook( 'presshub_ai_dossier_refresh' );
        wp_unschedule_hook( 'presshub_ai_batch_probe_poll' );
        wp_unschedule_hook( 'presshub_ai_tts_batch_poll' );
        wp_unschedule_hook( 'presshub_ai_refresh_model_lists' );
        wp_unschedule_hook( 'presshub_social_enqueue_post' );
        wp_unschedule_hook( 'presshub_ai_journalist_team_question_timeout' );
        wp_unschedule_hook( 'presshub_ai_journalist_team_approval_timeout' );
        wp_unschedule_hook( 'presshub_ai_journalist_team_approval_recheck' );
        wp_unschedule_hook( 'presshub_ai_research_live_update_step' );
    }
};

if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) && function_exists( 'switch_to_blog' ) ) {
    foreach ( (array) get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) as $presshub_ai_site_id ) {
        switch_to_blog( (int) $presshub_ai_site_id );
        $presshub_ai_uninstall_site();
        restore_current_blog();
    }
} else {
    $presshub_ai_uninstall_site();
}
