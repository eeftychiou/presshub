<?php
/**
 * PressHub AI Editor — Settings storage module (Concern #2 split).
 *
 * Owns the Settings-API option registration + every sanitize_callback
 * registered against the 'presshub_ai_options' group. Plus the
 * shared autoload=false secret contract and the re-entrancy guard
 * that prevents infinite recursion when update_option() triggers the
 * registered sanitize_option filter.
 *
 * @package presshub-ai-editor
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-settings-registry.php';

/**
 * Storage layer for PressHub AI Settings.
 *
 * Companion to {@see PressHub_AI_Settings} (thin facade),
 * {@see PressHub_AI_Settings_Render}, and
 * {@see PressHub_AI_Settings_Migration}.
 *
 * The $sanitizing_secrets guard is per-class (not global) so that the
 * recursion test in SettingsSanitizeTest:290-300 remains meaningful.
 *
 * NOTE: As of T1 this class is loaded in parallel with
 * PressHub_AI_Settings (which still owns the active sanitize_*
 * methods). Two classes with the SAME name cannot co-exist; this is a
 * DIFFERENT class, so the parallel-declaration is safe and the
 * 46/46 test floor remains green. Cutover happens in T5.
 */
class PressHub_AI_Settings_Storage {

    /** #474: longest stored OpenAlex API key (characters). */
    const MAX_ACADEMIC_KEY_CHARS = 512;

    const PROVIDERS = [ 'openai', 'anthropic', 'gemini' ];

    /**
     * Re-entrancy guard for sanitize_secret to prevent infinite recursion when
     * update_option() triggers the registered sanitize_option filter.
     *
     * @var array<string, bool>
     */
    private static $sanitizing_secrets = [];


    // ------------------------------------------------------------------
    // Settings-API option registration.
    //
    // Body lifted verbatim from PressHub_AI_Settings::register_settings()
    // (class-settings.php lines 181-532). In the original class the
    // `[ __CLASS__, 'sanitize_*' ]` callbacks resolved to
    // PressHub_AI_Settings; here __CLASS__ resolves to this class so the
    // registered callbacks point at PressHub_AI_Settings_Storage. The
    // literal text is identical — PHP's __CLASS__ magic constant makes
    // the rewrite semantically correct without any string edits.
    // ------------------------------------------------------------------

    public static function init(): void {
        self::seed_default_podcast_prompts();
    }

    public static function register_options(): void {
        self::seed_default_podcast_prompts();
        self::seed_default_research_topic_prompt();
        self::seed_default_research_principles();
        if ( ! class_exists( 'PressHub_AI_Journalist_Team' ) ) {
            require_once __DIR__ . '/class-journalist-team.php';
        }
        PressHub_AI_Journalist_Team::seed_default_journalist_prompts();

        // Render callbacks point at the render module (Concern #2 T5).
        $render = new PressHub_AI_Settings_Render();

        // --- General ---
        // #309 (E1): presshub_ai_provider is gone; the provider is chosen per task in AI models.

        // Fetch source URLs server-side (2026-08-16): models cannot browse
        // URLs, so the plugin fetches + extracts article text itself.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_fetch_urls', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_fetch_urls' ],
            'type'              => 'boolean',
        ] );

        // Prompt inspection toggle (1.2.5): appends the exact SYSTEM/USER
        // prompts to the protected log folder (prompts channel).
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_debug_prompts', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_fetch_urls' ],
            'type'              => 'boolean',
        ] );

        // --- Providers ---
        // "Remove stored key" checkboxes: posting 1 deletes the secret so
        // a compromised key can be revoked through the UI (the masked
        // round-trip alone can never clear a key).
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_remove_github_token', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_remove_github_token' ],
            'type'              => 'boolean',
        ] );
        // #309 (E1): the per-provider model, temperature, max tokens and timeout,
        // the OpenAI organization and the Anthropic version live on each
        // provider in Connections; the old flat options were removed by the
        // settings clean-up.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_github_token', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_github_token' ],
            'type'              => 'string',
        ] );

        // --- Rate limits ---
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_rate_limit_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_boolean' ],
            'type'              => 'boolean',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_rate_limit_per_hour', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_rate_limit_per_hour' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_rate_limit_window_seconds', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_rate_limit_window_seconds' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_retention_days', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_retention_days' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_orchestrator_result_retention_days', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_orchestrator_result_retention_days' ],
            'type'              => 'integer',
            'default'           => 30,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_log_level', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_log_level' ],
            'type'              => 'string',
        ] );

        // --- Daily Briefing & AI Podcast ---
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_model', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_model' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_timeout', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_timeout' ],
            'type'              => 'integer',
        ] );
        // Issue #80 — Settings-First: TTS payload debug log toggle. When enabled
        // every Gemini TTS API call appends detailed request/response JSON
        // entries to the protected log folder (tts channel) via the
        // `presshub_ai_tts_payload_log` action, so operators can diagnose
        // voice drift or unexpected voice allocation without touching code.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_log_tts_payloads', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_boolean' ],
            'type'              => 'boolean',
        ] );

        // Issue #131 - Settings-First: generation record retention (days). Daily cron
        // prunes presshub_ai_generation_records rows older than this window.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_generation_record_retention_days', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_generation_record_retention_days' ],
            'type'              => 'integer',
            'default'           => 90,
        ] );

        // Issue #138 - Settings-First: log retention windows (days).
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_log_file_retention_days', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_log_file_retention_days' ],
            'type'              => 'integer',
            'default'           => 14,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_token_log_retention_days', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_token_log_retention_days' ],
            'type'              => 'integer',
            'default'           => 60,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_audit_log_retention_days', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_audit_log_retention_days' ],
            'type'              => 'integer',
            'default'           => 90,
        ] );
        // #456: limits for the Export logs & diagnostics download.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_log_export_max_span_days', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_log_export_max_span_days' ],
            'type'              => 'integer',
            'default'           => 31,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_log_export_max_size_mb', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_log_export_max_size_mb' ],
            'type'              => 'integer',
            'default'           => 25,
        ] );
        // #601 S2: collapse identical repeated app_log/debug.log/audit_log rows.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_log_export_collapse_repeats', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_log_export_collapse_repeats' ],
            'type'              => 'integer',
            'default'           => 1,
        ] );
        // #513: rate limit for the on-demand export pull API.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_export_pull_rate_limit_per_hour', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_export_pull_rate_limit_per_hour' ],
            'type'              => 'integer',
            'default'           => 20,
        ] );
        // #296: how many pre-update backups PressHub → Backups keeps.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_backup_keep', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_backup_keep' ],
            'type'              => 'integer',
            'default'           => 5,
        ] );

        // Settings-First: Social & OpenGraph metadata master toggle and scope.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_social_meta_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_boolean' ],
            'type'              => 'boolean',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_social_meta_all_posts', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_boolean' ],
            'type'              => 'boolean',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_sources', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_sources' ],
            'type'              => 'array',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_schedule_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_boolean' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_harvest_time', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_harvest_time' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_generation_time', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_generation_time' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_noon_schedule_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_noon_schedule_enabled' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_noon_harvest_time', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_noon_harvest_time' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_noon_generation_time', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_noon_generation_time' ],
            'type'              => 'string',
        ] );
        // Social media monitoring (X / TikTok via the social worker).
        foreach ( array_merge( self::get_social_monitor_options_map(), self::get_social_trending_options_map() ) as $sm_option => $sm_sanitizer ) {
            PressHub_Settings_Registry::register( 'presshub_ai_options', $sm_option, [
                'sanitize_callback' => $sm_sanitizer,
            ] );
        }
        // Press release inbox (IMAP): every knob registered through one map.
        foreach ( self::get_press_inbox_options_map() as $press_option => $press_sanitizer ) {
            PressHub_Settings_Registry::register( 'presshub_ai_options', $press_option, [
                'sanitize_callback' => $press_sanitizer,
            ] );
        }
        foreach ( self::get_approval_mailbox_options_map() as $approval_mailbox_option => $approval_mailbox_sanitizer ) {
            PressHub_Settings_Registry::register( 'presshub_ai_options', $approval_mailbox_option, [
                'sanitize_callback' => $approval_mailbox_sanitizer,
            ] );
        }
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_harvest_time_budget', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_harvest_time_budget' ],
            'type'              => 'integer',
        ] );
        // 2.93.0: the daily dossier (PressHub_AI_Daily_Dossier).
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_dossier_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_checkbox' ],
            'type'              => 'integer',
            'default'           => 0,
        ] );
        // 2.101.0: long-term memory through Hindsight (PressHub_AI_Memory_Bridge).
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_memory_bridge_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_checkbox' ],
            'type'              => 'integer',
            'default'           => 0,
        ] );
        // 2.105.0: what Hindsight keeps from each document (the bank's retain mission).
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_memory_bridge_mission', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_memory_bridge_mission' ],
            'type'              => 'string',
            'default'           => self::MEMORY_BRIDGE_MISSION_DEFAULT,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_dossier_update_minutes', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_dossier_update_minutes' ],
            'type'              => 'integer',
            'default'           => 30,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_dossier_max_items', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_dossier_max_items' ],
            'type'              => 'integer',
            'default'           => 150,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_dossier_max_chars_per_item', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_dossier_max_chars_per_item' ],
            'type'              => 'integer',
            'default'           => 4000,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_dossier_prompt_chars', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_dossier_prompt_chars' ],
            'type'              => 'integer',
            'default'           => 40000,
        ] );
        // Issue #61 — Settings-First: the curation LLM context cap (max articles
        // and max chars per article) must be operator-configurable, not
        // hard-coded apply_filters() defaults. Both knobs follow the same
        // six-step registration pattern as presshub_ai_harvest_time_budget.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_curation_max_articles', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_curation_max_articles' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_curation_max_chars_per_article', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_curation_max_chars_per_article' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_text_preset', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_preset_slug' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_preset', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_preset_slug' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_target_duration', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_duration' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_host_count', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_host_count' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_host_female', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_host_female' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_host_male', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_host_male' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_host_tertiary', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_host_tertiary' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_voice_female', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_voice_female' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_voice_male', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_voice_male' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_voice_tertiary', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_voice_tertiary' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_languages', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_podcast_languages' ],
            'type'              => 'array',
            'default'           => [],
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_language_notes', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_podcast_language_notes' ],
            'type'              => 'array',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_language_voices', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_podcast_language_voices' ],
            'type'              => 'array',
            'default'           => [],
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_audio_split_by_topic', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_audio_split_by_topic' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_audio_transition_sfx', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_audio_transition_sfx' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_audio_intro_sfx', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_audio_transition_sfx' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_audio_outro_sfx', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_audio_transition_sfx' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_voice_speed', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_voice_speed' ],
            'type'              => 'number',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_voice_pitch', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_voice_pitch' ],
            'type'              => 'number',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_style', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_style' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_custom_style', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_custom_style' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_payload_mode', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_payload_mode' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_system_instruction', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_system_instruction' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_tts_pronunciations', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_tts_pronunciations' ],
            'type'              => 'string',
            'default'           => '',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_turn_pause_ms', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_turn_pause_ms' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_podcast_mp3_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_checkbox' ],
            'type'              => 'integer',
            'default'           => 1,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_podcast_mp3_bitrate', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_podcast_mp3_bitrate' ],
            'type'              => 'integer',
            'default'           => self::PODCAST_MP3_BITRATE_DEFAULT,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_topic_pause_ms', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_topic_pause_ms' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_request_delay_ms', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_request_delay_ms' ],
            'type'              => 'integer',
        ] );
        // 2.74.0 - fewer Gemini speech requests per episode (temporary, while the daily quota is low).
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_request_mode', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_request_mode' ],
            'type'              => 'string',
            'default'           => self::TTS_REQUEST_MODE_DEFAULT,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_request_max_chars', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_request_max_chars' ],
            'type'              => 'integer',
            'default'           => self::TTS_REQUEST_MAX_CHARS_DEFAULT,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_max_retries', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_max_retries' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_retry_backoff_ms', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_retry_backoff_ms' ],
            'type'              => 'integer',
        ] );
        // Issue #153 — Gemini TTS rate limiting.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_requests_per_minute', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_requests_per_minute' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_max_retry_wait_ms', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_max_retry_wait_ms' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_tts_cron_retry_delay_min', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_tts_cron_retry_delay_min' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_text_category', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_category_id' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_category', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_category_id' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_text_status', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_status' ],
            'type'              => 'string',
        ] );
        // Issue #65 — Settings-First: operator-configurable title prefix
        // prepended to the generated Text Story post title (e.g. "Πρωινή
        // Ενημέρωση:"). Empty string disables the prefix so the curator's
        // headline is used verbatim.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_text_title_prefix', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_text_title_prefix' ],
            'type'              => 'string',
        ] );
        // Issue #65 — Settings-First: date() format token appended after
        // the title prefix and headline (default "d/m/Y"). Empty string
        // disables the date suffix.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_text_title_date_format', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_text_title_date_format' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_noon_text_title_prefix', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_noon_text_title_prefix' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_title_prefix', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_podcast_title_prefix' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_noon_podcast_title_prefix', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_noon_podcast_title_prefix' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_featured_image_ids_morning', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_featured_image_ids' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_featured_image_ids_noon', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_featured_image_ids' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_featured_image_source', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_featured_image_source' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_featured_image_source', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_podcast_featured_image_source' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_image_template', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_image_template' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_image_template', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_podcast_image_template' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_social_trending_image_template', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_social_trending_image_template' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_light_story_image_template', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_light_story_image_template' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_article_image_template', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_article_image_template' ],
            'type'              => 'string',
        ] );
        foreach ( [ 'presshub_ai_briefing_noon_image_template', 'presshub_ai_briefing_noon_podcast_image_template' ] as $tpl_option ) {
            PressHub_Settings_Registry::register( 'presshub_ai_options', $tpl_option, [
                'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_image_template' ],
                'type'              => 'string',
            ] );
        }
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_social_trending_image_source', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_social_trending_image_source' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_image_feature_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_image_feature_enabled' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_image_prompt_provider', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_image_prompt_provider' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_image_prompt_model', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_image_prompt_model' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_image_generation_provider', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_image_generation_provider' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_image_aspect_ratio', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_image_aspect_ratio' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_image_analysis_prompt', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_image_analysis_prompt' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_image_metadata_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_image_metadata_enabled' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_seo_auto_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_seo_auto_enabled' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_seo_enhance_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_seo_enhance_enabled' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_seo_max_tags', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_seo_max_tags' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_seo_review_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_seo_review_enabled' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_include_text', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_podcast_include_text' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_status', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_status' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_text_prompt', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_prompt' ],
            'type'              => 'string',
        ] );

        // Modular Module Provider & Model Options (Task 6)
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_coauthor_provider', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_provider_id' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_coauthor_model', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_model_string' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_coauthor_temperature', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_temperature' ],
            'type'              => 'number',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_coauthor_max_tokens', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_max_tokens' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_coauthor_timeout', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_timeout' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_coauthor_max_source_chars', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_coauthor_max_source_chars' ],
            'type'              => 'integer',
        ] );

        // Gemini Flex tier (2.92.0): which text tasks try it, and how long they wait.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_gemini_flex_tasks', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_gemini_flex_tasks' ],
            'type'              => 'array',
            'default'           => [],
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_gemini_flex_wait', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_gemini_flex_wait' ],
            'type'              => 'integer',
            'default'           => self::GEMINI_FLEX_WAIT_DEFAULT,
        ] );
        // Gemini Batch (2.112.0): which tasks run as Batch jobs, and how long they wait.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_gemini_batch_tasks', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_gemini_batch_tasks' ],
            'type'              => 'array',
            'default'           => [],
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_gemini_batch_wait', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_gemini_batch_wait' ],
            'type'              => 'integer',
            'default'           => self::GEMINI_BATCH_WAIT_DEFAULT,
        ] );

        // Automated AI Editorial QA Review System (v2.3.9)
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_qa_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_checkbox' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_qa_include_briefings', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_checkbox' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_qa_min_score', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_qa_min_score' ],
            'type'              => 'integer',
        ] );
        // #490: bounded retries with backoff for the QA gate release sweep.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_gate_release_sweep_max_attempts', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_gate_release_sweep_max_attempts' ],
            'type'              => 'integer',
            'default'           => self::GATE_RELEASE_SWEEP_MAX_ATTEMPTS_DEFAULT,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_gate_release_sweep_backoff_min', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_gate_release_sweep_backoff_min' ],
            'type'              => 'integer',
            'default'           => self::GATE_RELEASE_SWEEP_BACKOFF_MIN_DEFAULT,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_qa_notify_editor', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_checkbox' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_qa_editor_email', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_qa_editor_email' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_qa_article_prompt', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_qa_prompt' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_qa_briefing_prompt', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_qa_prompt' ],
            'type'              => 'string',
        ] );
        // Publish gate (2.47.0): legal and SEO checks beside the editorial score.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_qa_legal_action', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_qa_legal_action' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_qa_legal_fail_risk', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_qa_legal_fail_risk' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_qa_seo_action', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_qa_seo_action' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_qa_seo_min_score', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_qa_seo_min_score' ],
            'type'              => 'integer',
        ] );
        // Publish gate coverage (2.48.0): which publish paths the gate checks.
        foreach ( [ 'presshub_ai_qa_check_editors', 'presshub_ai_qa_include_podcasts', 'presshub_ai_qa_include_trending' ] as $gate_option ) {
            PressHub_Settings_Registry::register( 'presshub_ai_options', $gate_option, [
                'sanitize_callback' => [ __CLASS__, 'sanitize_qa_coverage_flag' ],
                'type'              => 'integer',
            ] );
        }

        // #236: Editorial QA can run on its own model; empty = same as Co-author.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_qa_provider', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_provider_id' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_qa_model', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_model_string' ],
            'type'              => 'string',
        ] );

        // #429: Web research (Daily News Research Articles slice 1). Only the
        // search settings read by this slice are registered; other research
        // settings arrive with the slices that read them.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_memory_wait_min', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_memory_wait_min' ],
            'type'              => 'integer',
        ] );
        // Ongoing developing research stories settings.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_live_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_live_enabled' ],
            'type'              => 'boolean',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_live_default_interval_hours', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_live_default_interval_hours' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_live_max_active', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_live_max_active' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_live_auto_pause_idle_checks', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_live_auto_pause_idle_checks' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_search_mode', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_search_mode' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_max_queries_per_topic', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_max_queries_per_topic' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_max_sources_per_topic', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_max_sources_per_topic' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_deepseek_fetch_top', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_deepseek_fetch_top' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_search_routing', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_search_routing' ],
            'type'              => 'string',
            'default'           => 'single',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_pdf_max_bytes', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_pdf_max_bytes' ],
            'type'              => 'integer',
            'default'           => 5242880,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_pdf_max_pages', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_pdf_max_pages' ],
            'type'              => 'integer',
            'default'           => 20,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_search_languages', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_search_languages' ],
            'type'              => 'array',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_extra_search_languages', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_extra_search_languages' ],
            'type'              => 'integer',
            'default'           => 1,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_max_sources_per_website', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_max_sources_per_website' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_min_source_languages', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_min_source_languages' ],
            'type'              => 'integer',
        ] );
        // #473 S2a: Research Orchestrator limits and its own frontier model row.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_orchestrator_max_turns_per_article', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_orchestrator_max_turns_per_article' ],
            'type'              => 'integer',
            'default'           => 20,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_orchestrator_max_turns_per_round', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_orchestrator_max_turns_per_round' ],
            'type'              => 'integer',
            'default'           => 8,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_max_cost_per_article', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_max_cost_per_article' ],
            'type'              => 'number',
            'default'           => 5.0,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_max_cost_per_day', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_max_cost_per_day' ],
            'type'              => 'number',
            'default'           => 50.0,
        ] );
        // #474 S2b: academic search switch and its Connections login (OpenAlex key + contact email).
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_academic_search_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_academic_search_enabled' ],
            'type'              => 'integer',
            'default'           => 1,
        ] );
        foreach ( self::get_academic_search_options_map() as $academic_option => $academic_sanitizer ) {
            PressHub_Settings_Registry::register( 'presshub_ai_options', $academic_option, [
                'sanitize_callback' => $academic_sanitizer,
            ] );
        }
        // #475 S2c: approval round limits and multi-approver list.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_round_max_searches', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_round_max_searches' ],
            'type'              => 'integer',
            'default'           => 2,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_round_max_loops', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_round_max_loops' ],
            'type'              => 'integer',
            'default'           => 2,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_approvers', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_approvers' ],
            'type'              => 'array',
            'default'           => [],
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_orchestrator_provider', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_provider_id' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_orchestrator_model', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_model_string' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_orchestrator_temperature', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_temperature' ],
            'type'              => 'number',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_orchestrator_max_tokens', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_max_tokens' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_orchestrator_timeout', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_timeout' ],
            'type'              => 'integer',
        ] );

        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_search_provider', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_provider_id' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_search_model', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_model_string' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_search_timeout', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_timeout' ],
            'type'              => 'integer',
        ] );
        // #564 slice 3: DeepSeek router backend row and PDF reader model row.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_search_deepseek_provider', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_provider_id' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_search_deepseek_model', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_model_string' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_search_deepseek_timeout', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_timeout' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_pdf_provider', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_provider_id' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_pdf_model', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_model_string' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_pdf_temperature', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_temperature' ],
            'type'              => 'number',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_pdf_max_tokens', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_max_tokens' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_pdf_timeout', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_timeout' ],
            'type'              => 'integer',
        ] );

        // #434: Daily News Research Articles slice 2B: topic chooser settings,
        // the topic prompt and the Research writer model row.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_articles_count', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_articles_count' ],
            'type'              => 'integer',
            'default'           => 2,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_articles_dedup_days', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_articles_dedup_days' ],
            'type'              => 'integer',
            'default'           => 14,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_articles_min_words', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_articles_min_words' ],
            'type'              => 'integer',
            'default'           => 450,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_articles_max_words', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_articles_max_words' ],
            'type'              => 'integer',
            'default'           => 900,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_topic_prompt', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_topic_prompt' ],
            'type'              => 'string',
        ] );
        // #536 slice 1: editorial principles guidance for the Research Orchestrator.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_principles', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_principles' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_principles_max_chars', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_principles_max_chars' ],
            'type'              => 'integer',
            'default'           => 4000,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_principles_review_chars', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_principles_review_chars' ],
            'type'              => 'integer',
            'default'           => 12000,
        ] );
        // #536 slice 4: accepted lessons budgets for the Research Orchestrator.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_lessons_max_count', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_lessons_max_count' ],
            'type'              => 'integer',
            'default'           => 20,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_lessons_max_chars', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_lessons_max_chars' ],
            'type'              => 'integer',
            'default'           => 2000,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_writer_provider', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_provider_id' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_writer_model', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_model_string' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_writer_temperature', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_temperature' ],
            'type'              => 'number',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_writer_max_tokens', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_max_tokens' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_writer_timeout', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_timeout' ],
            'type'              => 'integer',
        ] );

        // 2.94.1: the daily dossier can run on its own model; empty = same as the Briefing curator.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_daily_dossier_provider', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_provider_id' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_daily_dossier_model', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_model_string' ],
            'type'              => 'string',
        ] );

        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_copilot_provider', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_provider_id' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_copilot_model', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_model_string' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_copilot_temperature', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_temperature' ],
            'type'              => 'number',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_copilot_max_tokens', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_max_tokens' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_copilot_timeout', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_timeout' ],
            'type'              => 'integer',
        ] );

        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_text_provider', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_provider_id' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_text_model', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_model_string' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_text_temperature', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_temperature' ],
            'type'              => 'number',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_text_max_tokens', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_max_tokens' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_text_timeout', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_timeout' ],
            'type'              => 'integer',
        ] );

        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_provider', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_provider_id' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_model', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_model_string' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_temperature', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_temperature' ],
            'type'              => 'number',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_max_tokens', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_max_tokens' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_timeout', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_optional_timeout' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_tts_provider', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_provider_id' ],
            'type'              => 'string',
        ] );

        // Editorial Memory Options (Issue #132)
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_memory_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_memory_enabled' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_memory_daily_days', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_memory_daily_days' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_memory_background_days', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_memory_background_days' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_memory_briefing_budget_chars', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_memory_briefing_budget_chars' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_memory_podcast_budget_chars', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_memory_podcast_budget_chars' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_memory_retention_days', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_memory_retention_days' ],
            'type'              => 'integer',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_memory_provider', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_provider_id' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_memory_model', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_model_string' ],
            'type'              => 'string',
        ] );
        // Issue #90 — Settings-First: podcast dialogue style selector.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_style', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_podcast_style' ],
            'type'              => 'string',
        ] );
        // Issue #90 — per-style prompt overrides (3 styles × 3 host counts = 9).
        // Each option key uses the sanitize_briefing_prompt() callback (already in place).
        $styles_for_settings = [ 'default_greek_chat', 'bbc_broadcasting_standards', 'conversational_news_reporting' ];
        foreach ( $styles_for_settings as $style_key ) {
            foreach ( [ 1, 2, 3 ] as $host_count_n ) {
                PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_briefing_podcast_prompt_' . $host_count_n . '_' . $style_key, [
                    // #233: same sanitizer as the settings screen's AJAX save,
                    // so options.php and AJAX store the same value.
                    'sanitize_callback' => [ __CLASS__, 'sanitize_briefing_prompt' ],
                    'type'              => 'string',
                ] );
            }
        }

        // #233 step 5: switches that were filter-only. Each default equals the
        // value the code used before, and the filter still runs on top.
        foreach ( [ 'presshub_ai_policy_fiches_enabled', 'presshub_ai_stakeholders_enabled', 'presshub_ai_claim_check_enabled', 'presshub_ai_pool_cleanup_enabled', 'presshub_ai_podcast_show_notes_enabled', 'presshub_ai_podcast_lead_enabled', 'presshub_ai_fact_checks_enabled' ] as $switch ) {
            PressHub_Settings_Registry::register( 'presshub_ai_options', $switch, [
                'sanitize_callback' => [ __CLASS__, 'sanitize_checkbox' ],
                'type'              => 'integer',
                'default'           => 1,
            ] );
        }
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_fact_check_days', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_fact_check_days' ],
            'type'              => 'integer',
            'default'           => 30,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_pool_max_age_hours', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_pool_max_age_hours' ],
            'type'              => 'integer',
            'default'           => 48,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_pool_duplicate_similarity', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_pool_duplicate_similarity' ],
            'type'              => 'number',
            'default'           => 0.6,
        ] );
        foreach ( self::context_budget_options() as $budget_option => $unused_defaults ) {
            PressHub_Settings_Registry::register( 'presshub_ai_options', $budget_option, [
                'sanitize_callback' => [ __CLASS__, 'sanitize_' . substr( $budget_option, strlen( 'presshub_ai_' ) ) ],
                'type'              => 'array',
            ] );
        }

        // #442 (#428 slice 4): questions to editors during drafting.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_journalist_team_max_human_questions', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_journalist_max_human_questions' ],
            'type'              => 'integer',
            'default'           => 1,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_journalist_team_human_answer_wait_min', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_journalist_human_answer_wait_min' ],
            'type'              => 'integer',
            'default'           => 30,
        ] );
        // #445 (#428 slice 5): approval wait and approval spacing; the single Approval Editor,
        // comment rounds and target status were retired in #475/#476.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_journalist_team_approval_wait_hours', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_journalist_approval_wait_hours' ],
            'type'              => 'integer',
            'default'           => 24,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_articles_stagger_min', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_articles_stagger_min' ],
            'type'              => 'integer',
            'default'           => 90,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_articles_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_checkbox' ],
            'type'              => 'integer',
            'default'           => 0,
        ] );
        // #533: reader-facing AI-assistance note and named journalist sign-off.
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_ai_note_enabled', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_ai_note_enabled' ],
            'type'              => 'integer',
            'default'           => 0,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_ai_note_template', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_ai_note_template' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_ai_note_page_id', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_ai_note_page_id' ],
            'type'              => 'integer',
            'default'           => 0,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_correction_notice_template', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_correction_notice_template' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_update_notice_template', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_update_notice_template' ],
            'type'              => 'string',
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_trigger_fallback_min', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_research_trigger_fallback_min' ],
            'type'              => 'integer',
            'default'           => 45,
        ] );
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_research_articles_category', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_category_id' ],
            'type'              => 'integer',
            'default'           => 0,
        ] );
        foreach ( [ 'editor', 'researcher', 'investigator', 'writer', 'fact_checker', 'copy_editor', 'legal_reviewer', 'seo_editor' ] as $team_role ) {
            PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_journalist_team_prompt_' . $team_role, [
                'sanitize_callback' => [ __CLASS__, 'sanitize_journalist_prompt' ],
                'type'              => 'string',
            ] );
            PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_journalist_' . $team_role . '_provider', [
                'sanitize_callback' => [ __CLASS__, 'sanitize_provider_id' ],
                'type'              => 'string',
            ] );
            PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_journalist_' . $team_role . '_model', [
                'sanitize_callback' => [ __CLASS__, 'sanitize_model_string' ],
                'type'              => 'string',
            ] );
        }
        PressHub_Settings_Registry::register( 'presshub_ai_options', 'presshub_ai_social_trending_max_per_account', [
            'sanitize_callback' => [ __CLASS__, 'sanitize_trending_max_per_account' ],
            'type'              => 'integer',
            'default'           => 1,
        ] );

        // --- Settings API sections and fields ---
        // Only these two sections are printed field by field (by
        // render_section_with_fields()); every other section renders its own
        // rows, so it registers no add_settings_field() calls (#237).
        // The Settings API UI functions live in wp-admin, which REST requests
        // and WP-CLI do not load. Every option is already registered above, so
        // skip only the UI registration there (#557).
        if ( ! function_exists( 'add_settings_section' ) || ! function_exists( 'add_settings_field' ) ) {
            return;
        }
        add_settings_section( 'presshub_ai_github', __( 'Plugin Updates & GitHub Integration', 'presshub-ai-editor' ), [ $render, 'render_github_section' ], 'presshub-ai' );
        add_settings_section( 'presshub_ai_social', __( 'Social & OpenGraph Metadata', 'presshub-ai-editor' ), [ $render, 'render_social_section' ], 'presshub-ai' );

        add_settings_field( 'presshub_ai_github_token', __( 'GitHub Token (optional)', 'presshub-ai-editor' ), [ $render, 'render_github_token_field' ], 'presshub-ai', 'presshub_ai_github' );

        add_settings_field( 'presshub_ai_social_meta_enabled', __( 'Enable Social Metadata (OpenGraph & Twitter Cards)', 'presshub-ai-editor' ), [ $render, 'render_social_meta_enabled_field' ], 'presshub-ai', 'presshub_ai_social' );
        add_settings_field( 'presshub_ai_social_meta_all_posts', __( 'Enable for All Published Posts', 'presshub-ai-editor' ), [ $render, 'render_social_meta_all_posts_field' ], 'presshub-ai', 'presshub_ai_social' );
    }


    // ------------------------------------------------------------------
    // Sanitize callbacks (P5).
    //
    // Body lifted verbatim from class-settings.php lines 2038-2370
    // (just the sanitize_* public statics). T5 cut the facade and
    // retargeted add_settings_field callbacks from $this to a
    // $render = new PressHub_AI_Settings_Render() instance so the
    // render_*_field callbacks resolve on the render module.
    // ------------------------------------------------------------------

    /**
     * 1.2.4: fetch-source-URLs toggle ('1'/'0' only).
     */
    public static function sanitize_fetch_urls( $value ) {
        return '1' === $value || 1 === $value || 'on' === $value ? '1' : '0';
    }

    /**
     * Generic checkbox sanitizer returning 1 or 0.
     */
    public static function sanitize_checkbox( $value ): int {
        return ( '1' === (string) $value || 1 === $value || 'on' === (string) $value || true === $value ) ? 1 : 0;
    }

    /**
     * QA minimum score sanitizer, clamped between 50 and 100. Default: 80.
     */
    public static function sanitize_qa_min_score( $value ): int {
        $val = (int) wp_unslash( $value );
        if ( $val < 50 ) {
            return 50;
        }
        if ( $val > 100 ) {
            return 100;
        }
        return $val;
    }

    /**
     * QA editor notification email sanitizer.
     */
    public static function sanitize_qa_editor_email( $value ): string {
        $value = trim( (string) wp_unslash( $value ) );
        if ( '' === $value ) {
            return '';
        }
        if ( function_exists( 'sanitize_email' ) ) {
            $sanitized = sanitize_email( $value );
        } else {
            $sanitized = filter_var( $value, FILTER_SANITIZE_EMAIL );
        }
        if ( function_exists( 'is_email' ) ) {
            return is_email( $sanitized ) ? (string) $sanitized : '';
        }
        return filter_var( $sanitized, FILTER_VALIDATE_EMAIL ) ? (string) $sanitized : '';
    }

    /**
     * QA review prompt template sanitizer.
     * Trims, unslashes, and clamps prompt text to 10,000 characters.
     */
    public static function sanitize_qa_prompt( $value ): string {
        $value = wp_unslash( $value );
        if ( ! is_string( $value ) ) {
            return '';
        }
        return substr( trim( $value ), 0, 10000 );
    }

    public static function sanitize_github_token( $value ) {
        return self::sanitize_secret( $value, 'presshub_ai_github_token' );
    }

    /**
     * "Remove stored key" checkbox sanitizers: posting 1 deletes the
     * secret option outright (the only UI path that can clear a key, since
     * empty/masked posts preserve the saved value). The flag option itself
     * is stored as 0 either way.
     */
    public static function sanitize_remove_github_token( $value ) {
        return self::sanitize_remove_key( $value, 'presshub_ai_github_token' );
    }

    private static function sanitize_remove_key( $value, $option_name ) {
        if ( in_array( $value, [ 1, '1', true, 'on', 'true', 'yes' ], true ) ) {
            delete_option( $option_name );
        }
        return 0;
    }

    public static function sanitize_research_retention_days( $value ) {
        $n = (int) wp_unslash( $value );
        return max( 1, min( 3650, $n ) );
    }

    /** #476 S3: how long stored orchestrator tool results are kept (1-365 days, default 30). */
    public static function sanitize_research_orchestrator_result_retention_days( $value ): int {
        if ( is_string( $value ) ) {
            $value = wp_unslash( $value );
        }
        if ( ! is_numeric( $value ) ) {
            return 30;
        }
        return max( 1, min( 365, (int) $value ) );
    }

    public static function get_research_orchestrator_result_retention_days(): int {
        return self::sanitize_research_orchestrator_result_retention_days( get_option( 'presshub_ai_research_orchestrator_result_retention_days', 30 ) );
    }

    /**
     * Sanitize the generation record retention window (days).
     * Non-numeric input falls back to the documented default of 90; numeric input is clamped to 7-365.
     *
     * @param mixed $value Raw value.
     * @return int
     */
    public static function sanitize_generation_record_retention_days( $value ): int {
        if ( is_string( $value ) ) {
            $value = wp_unslash( $value );
        }
        if ( ! is_numeric( $value ) ) {
            return 90;
        }
        return max( 7, min( 365, (int) $value ) );
    }

    /**
     * Generation record retention window in days (default 90, clamped 7-365).
     *
     * @return int
     */
    public static function get_generation_record_retention_days(): int {
        return self::sanitize_generation_record_retention_days( get_option( 'presshub_ai_generation_record_retention_days', 90 ) );
    }

    /**
     * Sanitize the log_file_retention_days window (days).
     * Non-numeric input falls back to the default of 14; numeric input is clamped to 1-90.
     *
     * @param mixed $value Raw value.
     * @return int
     */
    public static function sanitize_log_file_retention_days( $value ): int {
        if ( is_string( $value ) ) {
            $value = wp_unslash( $value );
        }
        if ( ! is_numeric( $value ) ) {
            return 14;
        }
        return max( 1, min( 90, (int) $value ) );
    }

    /**
     * log_file_retention_days in days (default 14, clamped 1-90).
     *
     * @return int
     */
    public static function get_log_file_retention_days(): int {
        return self::sanitize_log_file_retention_days( get_option( 'presshub_ai_log_file_retention_days', 14 ) );
    }

    /**
     * Sanitize the token_log_retention_days window (days).
     * Non-numeric input falls back to the default of 60; numeric input is clamped to 7-365.
     *
     * @param mixed $value Raw value.
     * @return int
     */
    public static function sanitize_token_log_retention_days( $value ): int {
        if ( is_string( $value ) ) {
            $value = wp_unslash( $value );
        }
        if ( ! is_numeric( $value ) ) {
            return 60;
        }
        return max( 7, min( 365, (int) $value ) );
    }

    /**
     * token_log_retention_days in days (default 60, clamped 7-365).
     *
     * @return int
     */
    public static function get_token_log_retention_days(): int {
        return self::sanitize_token_log_retention_days( get_option( 'presshub_ai_token_log_retention_days', 60 ) );
    }

    /**
     * Sanitize the audit_log_retention_days window (days).
     * Non-numeric input falls back to the default of 90; numeric input is clamped to 30-730.
     *
     * @param mixed $value Raw value.
     * @return int
     */
    public static function sanitize_audit_log_retention_days( $value ): int {
        if ( is_string( $value ) ) {
            $value = wp_unslash( $value );
        }
        if ( ! is_numeric( $value ) ) {
            return 90;
        }
        return max( 30, min( 730, (int) $value ) );
    }

    /**
     * audit_log_retention_days in days (default 90, clamped 30-730).
     *
     * @return int
     */
    public static function get_audit_log_retention_days(): int {
        return self::sanitize_audit_log_retention_days( get_option( 'presshub_ai_audit_log_retention_days', 90 ) );
    }

    /**
     * Sanitize the maximum time span for a logs & diagnostics export (#456).
     * Clamped to 1-366 days, default 31.
     *
     * @param mixed $value Raw value.
     * @return int
     */
    public static function sanitize_log_export_max_span_days( $value ): int {
        if ( is_string( $value ) ) {
            $value = wp_unslash( $value );
        }
        if ( ! is_numeric( $value ) ) {
            return 31;
        }
        return max( 1, min( 366, (int) $value ) );
    }

    /**
     * Maximum export span in days (#456), default 31, clamped 1-366.
     *
     * @return int
     */
    public static function get_log_export_max_span_days(): int {
        return self::sanitize_log_export_max_span_days( get_option( 'presshub_ai_log_export_max_span_days', 31 ) );
    }

    /**
     * Sanitize the maximum download size for a logs & diagnostics export (#456).
     * Clamped to 1-200 MB, default 25.
     *
     * @param mixed $value Raw value.
     * @return int
     */
    public static function sanitize_log_export_max_size_mb( $value ): int {
        if ( is_string( $value ) ) {
            $value = wp_unslash( $value );
        }
        if ( ! is_numeric( $value ) ) {
            return 25;
        }
        return max( 1, min( 200, (int) $value ) );
    }

    /**
     * Maximum export download size in MB (#456), default 25, clamped 1-200.
     *
     * @return int
     */
    public static function get_log_export_max_size_mb(): int {
        return self::sanitize_log_export_max_size_mb( get_option( 'presshub_ai_log_export_max_size_mb', 25 ) );
    }

    /**
     * Sanitize the repeat-collapse toggle for log exports (#601 S2).
     *
     * @param mixed $value Raw value.
     * @return int 1 when on, 0 when off.
     */
    public static function sanitize_log_export_collapse_repeats( $value ): int {
        return self::sanitize_checkbox( $value );
    }

    /**
     * Whether identical repeated app_log/debug.log/audit_log export rows are
     * collapsed, default on (#601 S2).
     *
     * @return bool
     */
    public static function get_log_export_collapse_repeats(): bool {
        return 1 === self::sanitize_log_export_collapse_repeats( get_option( 'presshub_ai_log_export_collapse_repeats', 1 ) );
    }

    /**
     * Sanitize the export pull rate limit (#513): requests per hour for the
     * on-demand pull token. Clamped to 1-240, default 20.
     *
     * @param mixed $value Raw value.
     * @return int
     */
    public static function sanitize_export_pull_rate_limit_per_hour( $value ): int {
        if ( is_string( $value ) ) {
            $value = wp_unslash( $value );
        }
        if ( ! is_numeric( $value ) ) {
            return 20;
        }
        return max( 1, min( 240, (int) $value ) );
    }

    /**
     * Export pull rate limit in requests per hour (#513), default 20, clamped 1-240.
     *
     * @return int
     */
    public static function get_export_pull_rate_limit_per_hour(): int {
        return self::sanitize_export_pull_rate_limit_per_hour( get_option( 'presshub_ai_export_pull_rate_limit_per_hour', 20 ) );
    }

    /**
     * Sanitize backup_keep (#296): how many backups to keep.
     * Non-numeric input falls back to the default of 5; numeric input is clamped to 1-20.
     *
     * @param mixed $value Raw value.
     * @return int
     */
    public static function sanitize_backup_keep( $value ): int {
        if ( is_string( $value ) ) {
            $value = wp_unslash( $value );
        }
        if ( ! is_numeric( $value ) ) {
            return 5;
        }
        return max( 1, min( 20, (int) $value ) );
    }

    /**
     * backup_keep: backups PressHub keeps (default 5, clamped 1-20).
     *
     * @return int
     */
    public static function get_backup_keep(): int {
        return self::sanitize_backup_keep( get_option( 'presshub_ai_backup_keep', 5 ) );
    }

    /**
     * Per-module temperature that may be left empty (#233). Empty stores ''
     * so the API client keeps falling back to the provider's temperature.
     *
     * @return float|string
     */
    public static function sanitize_optional_temperature( $value ) {
        $value = is_string( $value ) ? trim( wp_unslash( $value ) ) : $value;
        if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
            return '';
        }
        return round( max( 0.0, min( 2.0, (float) $value ) ), 2 );
    }

    /**
     * Per-module timeout in seconds that may be left empty (#233). Empty
     * stores '' so the provider's timeout applies; otherwise 10–600 s, the
     * range the API client accepts.
     *
     * @return int|string
     */
    public static function sanitize_optional_timeout( $value ) {
        $value = is_string( $value ) ? trim( wp_unslash( $value ) ) : $value;
        if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
            return '';
        }
        return max( 10, min( 600, (int) $value ) );
    }

    public static function sanitize_max_tokens( $value ) {
        if ( null === $value || '' === trim( (string) $value ) ) {
            return 0;
        }
        $n = (int) wp_unslash( $value );
        if ( 0 === $n && is_numeric( $value ) ) {
            // A stored 0 means "provider default", the same as empty, so
            // re-saving or importing it keeps it (#233).
            return 0;
        }
        if ( $n <= 0 ) {
            return 1;
        }
        return max( 1, min( 65536, $n ) );
    }

    public static function sanitize_rate_limit_per_hour( $value ) {
        $n = (int) wp_unslash( $value );
        return max( 1, min( 10000, $n ) );
    }

    public static function sanitize_rate_limit_window_seconds( $value ) {
        $n = (int) wp_unslash( $value );
        return max( 1, min( 86400, $n ) );
    }

    public static function sanitize_boolean( $value ) {
        return in_array( $value, [ 1, '1', true, 'on', 'true', 'yes' ], true ) ? 1 : 0;
    }

    public static function sanitize_log_level( $value ): string {
        $value = strtoupper( trim( (string) wp_unslash( $value ) ) );
        if ( in_array( $value, [ 'DEBUG', 'INFO', 'WARNING', 'ERROR', 'OFF' ], true ) ) {
            return $value;
        }
        return 'INFO';
    }

    /**
     * Supported media types for News Source Manager.
     *
     * @return array<string, array{label: string, description: string, active: bool, badge_label: string, badge_class: string, icon: string}>
     */
    public static function get_supported_media_types(): array {
        return [
            'text_news'     => [
                'label'       => __( 'News Website (HTML)', 'presshub-ai-editor' ),
                'description' => __( 'Standard digital news portal / website scraped by the HTML engine.', 'presshub-ai-editor' ),
                'active'      => true,
                'badge_label' => __( 'Active Harvester', 'presshub-ai-editor' ),
                'badge_class' => 'badge-active',
                'icon'        => 'dashicons-admin-site-alt3',
            ],
            'rss_feed'      => [
                'label'       => __( 'RSS / Atom Feed', 'presshub-ai-editor' ),
                'description' => __( 'Dedicated XML/RSS or Atom feed with structured story links.', 'presshub-ai-editor' ),
                'active'      => true,
                'badge_label' => __( 'Active Harvester', 'presshub-ai-editor' ),
                'badge_class' => 'badge-active',
                'icon'        => 'dashicons-rss',
            ],
            'document_portal' => [
                'label'       => __( 'Document Portal (PDF / DOCX)', 'presshub-ai-editor' ),
                'description' => __( 'Web page publishing PDF or Word documents (e.g. Parliament agendas), fetched via the worker browser.', 'presshub-ai-editor' ),
                'active'      => true,
                'badge_label' => __( 'Document Portal', 'presshub-ai-editor' ),
                'badge_class' => 'badge-active',
                'icon'        => 'dashicons-media-document',
            ],
            'social_x'      => [
                'label'       => __( 'X (Twitter) Account', 'presshub-ai-editor' ),
                'description' => __( 'Posts from one X account (e.g. https://x.com/handle), read by the social worker. Videos are transcribed by Gemini.', 'presshub-ai-editor' ),
                'active'      => true,
                'badge_label' => __( 'Social Monitor', 'presshub-ai-editor' ),
                'badge_class' => 'badge-active',
                'icon'        => 'dashicons-twitter',
            ],
            'social_tiktok' => [
                'label'       => __( 'TikTok Account', 'presshub-ai-editor' ),
                'description' => __( 'Videos from one TikTok account (e.g. https://www.tiktok.com/@handle), read by the social worker and transcribed by Gemini.', 'presshub-ai-editor' ),
                'active'      => true,
                'badge_label' => __( 'Social Monitor', 'presshub-ai-editor' ),
                'badge_class' => 'badge-active',
                'icon'        => 'dashicons-video-alt2',
            ],
            'social_facebook' => [
                'label'       => __( 'Facebook Page', 'presshub-ai-editor' ),
                'description' => __( 'Posts from one public Facebook Page or profile (e.g. https://www.facebook.com/pagename or https://www.facebook.com/profile.php?id=123), read by the social worker with its Facebook reader session.', 'presshub-ai-editor' ),
                'active'      => true,
                'badge_label' => __( 'Social Monitor', 'presshub-ai-editor' ),
                'badge_class' => 'badge-active',
                'icon'        => 'dashicons-facebook',
            ],
            'youtube'       => [
                'label'       => __( 'YouTube Channel / Playlist', 'presshub-ai-editor' ),
                'description' => __( 'YouTube video channels, video playlists, and vlogs (planned multi-modal pipeline).', 'presshub-ai-editor' ),
                'active'      => false,
                'badge_label' => __( 'Planned Multi-Modal', 'presshub-ai-editor' ),
                'badge_class' => 'badge-planned',
                'icon'        => 'dashicons-video-alt3',
            ],
            'vlog'          => [
                'label'       => __( 'Video / Vlog Feed', 'presshub-ai-editor' ),
                'description' => __( 'Video feeds and streaming clips (planned multi-modal pipeline).', 'presshub-ai-editor' ),
                'active'      => false,
                'badge_label' => __( 'Planned Multi-Modal', 'presshub-ai-editor' ),
                'badge_class' => 'badge-planned',
                'icon'        => 'dashicons-video-alt',
            ],
            'podcast_audio' => [
                'label'       => __( 'Audio Podcast / RSS', 'presshub-ai-editor' ),
                'description' => __( 'Audio feeds and podcast RSS for future Whisper / Gemini audio transcription.', 'presshub-ai-editor' ),
                'active'      => false,
                'badge_label' => __( 'Planned Multi-Modal', 'presshub-ai-editor' ),
                'badge_class' => 'badge-planned',
                'icon'        => 'dashicons-format-audio',
            ],
        ];
    }

    /**
     * Normalize and sanitize news sources into structured schema.
     * Supports JSON strings, structured source arrays, legacy string lists, and plain URL arrays.
     *
     * @param mixed $value JSON string, array of objects, array of URLs, or newline-delimited string.
     * @return array[] List of structured source arrays.
     */
    /** Issue #196 — source priority: 1 (low) to 5 (high), 3 is normal. */
    const SOURCE_PRIORITY_DEFAULT = 3;

    public static function sanitize_source_priority( $value ): int {
        $v = is_numeric( $value ) ? (int) $value : self::SOURCE_PRIORITY_DEFAULT;
        return max( 1, min( 5, $v ) );
    }

    /**
     * Issue #196 — host => priority for the configured sources (enabled or
     * not), so harvested articles, which carry only their URL, can be weighted.
     *
     * @return array<string,int>
     */
    public static function get_source_priority_map(): array {
        $map = [];
        foreach ( self::normalize_sources( self::get_briefing_sources() ) as $src ) {
            $host = strtolower( preg_replace( '/^www\./i', '', (string) wp_parse_url( (string) ( $src['url'] ?? '' ), PHP_URL_HOST ) ) );
            if ( '' === $host ) {
                continue;
            }
            $p = self::sanitize_source_priority( $src['priority'] ?? self::SOURCE_PRIORITY_DEFAULT );
            // Two sources on one host: the higher priority wins.
            $map[ $host ] = max( $map[ $host ] ?? 0, $p );
        }
        return $map;
    }

    /**
     * Source alignment: who a source tends to speak for. Used to label articles
     * in the curation context and to warn when a pool has only one side.
     * '' = not set. Labels: PressHub_AI_Settings_Render::alignment_labels().
     */
    const SOURCE_ALIGNMENTS = [
        'government'     => true,
        'opposition'     => true,
        'independent'    => true,
        'institutional'  => true,
        'social_partner' => true,
    ];

    public static function sanitize_source_alignment( $value ): string {
        $v = is_string( $value ) ? sanitize_key( $value ) : '';
        return isset( self::SOURCE_ALIGNMENTS[ $v ] ) ? $v : '';
    }

    /**
     * Host => alignment for the configured sources that have one (enabled or
     * not). Two sources on one host: the first one that is set wins.
     *
     * @return array<string,string>
     */
    public static function get_source_alignment_map(): array {
        $map = [];
        foreach ( self::normalize_sources( self::get_briefing_sources() ) as $src ) {
            $alignment = self::sanitize_source_alignment( $src['alignment'] ?? '' );
            $host      = strtolower( preg_replace( '/^www\./i', '', (string) wp_parse_url( (string) ( $src['url'] ?? '' ), PHP_URL_HOST ) ) );
            if ( '' === $alignment || '' === $host || isset( $map[ $host ] ) ) {
                continue;
            }
            $map[ $host ] = $alignment;
        }
        return $map;
    }

    /**
     * #263: turns "uXXXX" text left behind by unslashed JSON escapes back
     * into characters. Only non-ASCII, non-surrogate code points are
     * replaced, so ordinary Latin text is never touched.
     */
    public static function repair_unslashed_unicode( string $text ): string {
        if ( false === stripos( $text, 'u' ) ) {
            return $text;
        }
        return (string) preg_replace_callback(
            '/u([0-9a-fA-F]{4})/',
            function ( $m ) {
                $cp = hexdec( $m[1] );
                if ( $cp < 0x80 || ( $cp >= 0xD800 && $cp <= 0xDFFF ) ) {
                    return $m[0];
                }
                return function_exists( 'mb_chr' ) ? (string) mb_chr( $cp, 'UTF-8' ) : html_entity_decode( '&#' . $cp . ';', ENT_QUOTES, 'UTF-8' );
            },
            $text
        );
    }

    public static function normalize_sources( $value ): array {
        if ( empty( $value ) ) {
            return PressHub_AI_Settings_Migration::default_structured_sources();
        }

        // If JSON string, decode it. Decode before unslashing (#263):
        // wp_unslash() on JSON strips the backslash of every \uXXXX escape,
        // so Greek names were stored as "u0397u03bb...". options.php has
        // already unslashed the value; a still-slashed AJAX value is not
        // valid JSON, so the unslashed form is tried only then.
        if ( is_string( $value ) ) {
            $trimmed = trim( $value );
            if ( '' === $trimmed ) {
                return PressHub_AI_Settings_Migration::default_structured_sources();
            }
            $decoded = null;
            if ( ( '[' === $trimmed[0] && ']' === substr( $trimmed, -1 ) ) || ( '{' === $trimmed[0] && '}' === substr( $trimmed, -1 ) ) ) {
                $decoded = json_decode( $trimmed, true );
                if ( ! is_array( $decoded ) ) {
                    $decoded = json_decode( wp_unslash( $trimmed ), true );
                }
            }
            $value = is_array( $decoded ) ? $decoded : wp_unslash( $trimmed );
        } else {
            $value = wp_unslash( $value );
        }

        $supported_types = array_keys( self::get_supported_media_types() );
        $clean_sources   = [];
        $seen_urls       = [];

        if ( is_array( $value ) ) {
            foreach ( $value as $item ) {
                if ( is_string( $item ) ) {
                    // Legacy URL string in array
                    $url = trim( strip_tags( $item ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback for when WordPress is not loaded (unit tests), or plain tag removal where wp_strip_all_tags() would also drop content.
                    if ( '' === $url || ! preg_match( '/^https?:\/\/[^\s]+$/i', $url ) || ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
                        continue;
                    }
                    $norm_url = strtolower( rtrim( $url, '/' ) );
                    if ( isset( $seen_urls[ $norm_url ] ) ) {
                        continue;
                    }
                    $seen_urls[ $norm_url ] = true;

                    $host      = (string) wp_parse_url( $url, PHP_URL_HOST );
                    $host_name = ucfirst( preg_replace( '/^www\./i', '', $host ) );

                    $clean_sources[] = [
                        'id'           => 'src_' . substr( md5( $norm_url ), 0, 8 ),
                        'name'         => $host_name ?: $url,
                        'url'          => esc_url_raw( $url ),
                        'type'         => 'text_news',
                        'enabled'      => true,
                        'category'     => 'General',
                        'notes'        => '',
                        'max_articles' => 5,
                        'priority'     => self::SOURCE_PRIORITY_DEFAULT,
                        'alignment'    => '',
                    ];
                } elseif ( is_array( $item ) ) {
                    // Structured source object
                    $raw_url = trim( (string) ( $item['url'] ?? '' ) );
                    if ( '' === $raw_url || ! preg_match( '/^https?:\/\/[^\s]+$/i', $raw_url ) || ! filter_var( $raw_url, FILTER_VALIDATE_URL ) ) {
                        continue;
                    }
                    $url      = esc_url_raw( $raw_url );
                    $norm_url = strtolower( rtrim( $url, '/' ) );
                    if ( isset( $seen_urls[ $norm_url ] ) ) {
                        continue;
                    }
                    $seen_urls[ $norm_url ] = true;

                    $id = sanitize_key( (string) ( $item['id'] ?? '' ) );
                    if ( empty( $id ) ) {
                        $id = 'src_' . substr( md5( $norm_url ), 0, 8 );
                    }

                    $host      = (string) wp_parse_url( $url, PHP_URL_HOST );
                    $host_name = ucfirst( preg_replace( '/^www\./i', '', $host ) );
                    $name      = sanitize_text_field( (string) ( $item['name'] ?? '' ) );
                    if ( '' === trim( $name ) ) {
                        $name = $host_name ?: $url;
                    }

                    $type = sanitize_key( (string) ( $item['type'] ?? 'text_news' ) );
                    if ( ! in_array( $type, $supported_types, true ) ) {
                        $type = 'text_news';
                    }

                    $enabled = true;
                    if ( isset( $item['enabled'] ) ) {
                        $val = $item['enabled'];
                        $enabled = ( true === $val || 1 === $val || '1' === $val || 'true' === $val );
                    }

                    $category = sanitize_text_field( (string) ( $item['category'] ?? 'General' ) );
                    if ( '' === trim( $category ) ) {
                        $category = 'General';
                    }

                    $notes = sanitize_textarea_field( (string) ( $item['notes'] ?? '' ) );

                    $max_articles = isset( $item['max_articles'] ) ? max( 1, min( 30, (int) $item['max_articles'] ) ) : 5;

                    $priority = self::sanitize_source_priority( $item['priority'] ?? self::SOURCE_PRIORITY_DEFAULT );

                    $clean_sources[] = [
                        'id'           => $id,
                        'name'         => $name,
                        'url'          => $url,
                        'type'         => $type,
                        'enabled'      => $enabled,
                        'category'     => $category,
                        'notes'        => $notes,
                        'max_articles' => $max_articles,
                        'priority'     => $priority,
                        'alignment'    => self::sanitize_source_alignment( $item['alignment'] ?? '' ),
                    ];
                }
            }
        } elseif ( is_string( $value ) ) {
            // Legacy plaintext newline-separated URLs
            $lines = preg_split( '/[\r\n,]+/', $value );
            foreach ( (array) $lines as $line ) {
                $line = trim( strip_tags( (string) $line ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback for when WordPress is not loaded (unit tests), or plain tag removal where wp_strip_all_tags() would also drop content.
                if ( '' === $line || ! preg_match( '/^https?:\/\/[^\s]+$/i', $line ) || ! filter_var( $line, FILTER_VALIDATE_URL ) ) {
                    continue;
                }
                $norm_url = strtolower( rtrim( $line, '/' ) );
                if ( isset( $seen_urls[ $norm_url ] ) ) {
                    continue;
                }
                $seen_urls[ $norm_url ] = true;

                $host      = (string) wp_parse_url( $line, PHP_URL_HOST );
                $host_name = ucfirst( preg_replace( '/^www\./i', '', $host ) );

                $clean_sources[] = [
                    'id'           => 'src_' . substr( md5( $norm_url ), 0, 8 ),
                    'name'         => $host_name ?: $line,
                    'url'          => esc_url_raw( $line ),
                    'type'         => 'text_news',
                    'enabled'      => true,
                    'category'     => 'General',
                    'notes'        => '',
                    'max_articles' => 5,
                ];
            }
        }

        return array_values( $clean_sources );
    }

    /**
     * Sanitizer callback for presshub_ai_briefing_sources.
     *
     * @param mixed $value
     * @return array[] Sanitized structured sources.
     */
    public static function sanitize_briefing_sources( $value ): array {
        return self::normalize_sources( $value );
    }

    /**
     * Helper to retrieve structured briefing sources from database.
     *
     * @return array[] Structured sources.
     */
    public static function get_briefing_sources(): array {
        $raw = get_option( 'presshub_ai_briefing_sources', null );
        if ( null === $raw || '' === $raw || [] === $raw ) {
            return PressHub_AI_Settings_Migration::default_structured_sources();
        }
        return self::normalize_sources( $raw );
    }

    /**
     * Maximum number of source entries accepted in a single bulk import.
     */
    const BULK_IMPORT_MAX_LINES = 100;

    /**
     * Bulk-import a newline-separated list of news source URLs.
     *
     * Accepts these text formats per line (auto-detected), with or without
     * a leading list marker ("• ", "- ", "1. "):
     *   1. "Name | URL"  (pipe-delimited; URL may contain additional pipes)
     *   2. "Name,URL"    (CSV-style)
     *   3. Bare URL      (https?://...)
     *   4. "Name: URL" or "Name - URL" (2.108.0)
     *   5. A site address without https://, alone or after a name
     *      ("Name: example.com"); https:// is added (2.108.0)
     *
     * Lines containing non-http(s) schemes, malformed URLs, or empty
     * content are silently skipped and counted as invalid. Existing
     * sources are kept untouched; URLs that already exist (normalized
     * by lowercased + trailing-slash trimmed) are skipped and counted
     * as duplicates.
     *
     * On success, the resulting merged list is persisted to the
     * `presshub_ai_briefing_sources` option and a configuration audit
     * entry of type `news_source_bulk_import` is recorded.
     *
     * @param string $raw_text  Raw paste content from the bulk-import modal.
     * @param array  $defaults  Optional defaults: type (text_news|rss_feed),
     *                          category (string), max_articles (1-30, int),
     *                          enabled (bool).
     * @return array{ added: int, skipped_duplicates: int, invalid: int,
     *                sources: array[], truncated: bool }
     */
    public static function bulk_import_sources( string $raw_text, array $defaults = [] ): array {
        $existing = self::get_briefing_sources();

        $default_type     = isset( $defaults['type'] ) && is_string( $defaults['type'] )
            ? sanitize_key( (string) $defaults['type'] )
            : 'text_news';
        $supported_types  = array_keys( self::get_supported_media_types() );
        if ( ! in_array( $default_type, $supported_types, true ) ) {
            $default_type = 'text_news';
        }

        $default_category = isset( $defaults['category'] ) && is_string( $defaults['category'] )
            ? sanitize_text_field( (string) $defaults['category'] )
            : 'General';
        if ( '' === trim( $default_category ) ) {
            $default_category = 'General';
        }

        $default_max_articles = isset( $defaults['max_articles'] )
            ? max( 1, min( 30, (int) $defaults['max_articles'] ) )
            : 5;

        $default_enabled = true;
        if ( array_key_exists( 'enabled', $defaults ) ) {
            $val = $defaults['enabled'];
            $default_enabled = ( true === $val || 1 === $val || '1' === $val || 'true' === $val );
        }

        $candidates = self::parse_bulk_source_lines( $raw_text );

        $truncated      = false;
        $invalid_count  = 0;
        $added_count    = 0;
        $dup_count      = 0;

        // Build a lookup of existing normalized URLs for fast dedup.
        $existing_keys = [];
        foreach ( $existing as $src ) {
            if ( empty( $src['url'] ) ) {
                continue;
            }
            $norm = strtolower( rtrim( (string) $src['url'], '/' ) );
            if ( '' !== $norm ) {
                $existing_keys[ $norm ] = true;
            }
        }

        $merged = $existing;

        $line_count = 0;
        foreach ( $candidates as $candidate ) {
            $line_count++;
            if ( $line_count > self::BULK_IMPORT_MAX_LINES ) {
                $truncated = true;
                break;
            }

            $raw_url  = isset( $candidate['url'] ) ? trim( (string) $candidate['url'] ) : '';
            $raw_name = isset( $candidate['name'] ) ? trim( (string) $candidate['name'] ) : '';

            if ( '' === $raw_url || ! preg_match( '/^https?:\/\/[^\s]+$/i', $raw_url ) || ! filter_var( $raw_url, FILTER_VALIDATE_URL ) ) {
                $invalid_count++;
                continue;
            }

            $url     = esc_url_raw( $raw_url );
            $norm_url = strtolower( rtrim( $url, '/' ) );

            if ( isset( $existing_keys[ $norm_url ] ) ) {
                $dup_count++;
                continue;
            }
            $existing_keys[ $norm_url ] = true;

            $host      = (string) wp_parse_url( $url, PHP_URL_HOST );
            $host_name = ucfirst( preg_replace( '/^www\./i', '', $host ) );

            $name = sanitize_text_field( $raw_name );
            if ( '' === $name ) {
                $name = $host_name ?: $url;
            }

            $type = $default_type;

            $merged[] = [
                'id'           => 'src_' . substr( md5( $norm_url ), 0, 8 ),
                'name'         => $name,
                'url'          => $url,
                'type'         => $type,
                'enabled'      => $default_enabled,
                'category'     => $default_category,
                'notes'        => '',
                'max_articles' => $default_max_articles,
            ];
            $added_count++;
        }

        if ( $added_count > 0 ) {
            update_option( 'presshub_ai_briefing_sources', array_values( $merged ), false );

            if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
                $details = [
                    'added'              => $added_count,
                    'skipped_duplicates' => $dup_count,
                    'invalid'            => $invalid_count,
                    'default_type'       => $default_type,
                    'default_category'   => $default_category,
                    'max_articles'       => $default_max_articles,
                    'enabled_default'    => $default_enabled,
                    'truncated'          => $truncated,
                    'lines_submitted'    => $line_count,
                ];
                PressHub_AI_Audit_Logger::log(
                    'news_source_bulk_import',
                    'news_source',
                    'bulk_' . ( function_exists( 'current_time' ) ? current_time( 'timestamp' ) : time() ),
                    $details
                );
            }
        }

        return [
            'added'              => $added_count,
            'skipped_duplicates' => $dup_count,
            'invalid'            => $invalid_count,
            'sources'            => array_values( $merged ),
            'truncated'          => $truncated,
        ];
    }

    /**
     * Parse a bulk-import paste buffer into structured {name,url} candidates.
     *
     * Supports three formats per non-empty line:
     *   1. "Name | URL"  — pipe delimiter; the rightmost segment containing
     *                      http(s):// is treated as the URL.
     *   2. "Name,URL"    — CSV with the URL segment containing http(s)://.
     *   3. Bare URL      — the entire line.
     *
     * @param string $raw_text Raw paste content.
     * @return array<int, array{name?: string, url?: string}> Ordered candidates.
     */
    public static function parse_bulk_source_lines( string $raw_text ): array {
        if ( '' === trim( $raw_text ) ) {
            return [];
        }

        $candidates = [];
        // Split on newlines or commas that appear OUTSIDE of obvious URL segments.
        $lines = preg_split( '/[\r\n]+/', $raw_text );
        if ( ! is_array( $lines ) ) {
            return [];
        }

        foreach ( $lines as $line ) {
            $line = (string) $line;
            $trimmed = trim( strip_tags( $line ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback for when WordPress is not loaded (unit tests), or plain tag removal where wp_strip_all_tags() would also drop content.
            // 2.108.0: drop a list marker pasted from a document or chat
            // ("• ", "- ", "* ", "1. ", "2) ").
            $trimmed = trim( (string) preg_replace( '/^(?:[\x{2022}\x{00B7}\x{25AA}\x{25CF}\x{2023}\x{2043}\x{2013}\x{2014}*+\-]+\s*|\d{1,3}[.)]\s+)/u', '', $trimmed ) );
            if ( '' === $trimmed ) {
                continue;
            }

            // Format 1: "Name | URL" — URL must contain http(s)://.
            if ( strpos( $trimmed, '|' ) !== false ) {
                $parts = explode( '|', $trimmed );
                // Find first segment containing http(s):// — that's the URL;
                // everything before it (joined by '|') is the name.
                $url_idx = -1;
                foreach ( $parts as $idx => $segment ) {
                    if ( preg_match( '/https?:\/\/[^\s]+/i', $segment ) ) {
                        $url_idx = $idx;
                        break;
                    }
                }
                if ( $url_idx > 0 ) {
                    $name_parts = array_slice( $parts, 0, $url_idx );
                    $url_part   = trim( $parts[ $url_idx ] );
                    $name       = trim( implode( '|', $name_parts ) );
                    $candidates[] = [
                        'name' => $name,
                        'url'  => $url_part,
                    ];
                    continue;
                }
                if ( $url_idx === 0 ) {
                    // Leading pipe with URL after: "| URL" — skip name.
                    $candidates[] = [
                        'name' => '',
                        'url'  => trim( $parts[0] ),
                    ];
                    continue;
                }
                // No http(s) in any segment — fall through and treat as
                // single URL candidate (will fail validation if invalid).
            }

            // Format 2: "Name,URL" — first segment containing http(s):// is URL.
            if ( strpos( $trimmed, ',' ) !== false ) {
                $parts = explode( ',', $trimmed );
                $url_idx = -1;
                foreach ( $parts as $idx => $segment ) {
                    if ( preg_match( '/https?:\/\/[^\s]+/i', $segment ) ) {
                        $url_idx = $idx;
                        break;
                    }
                }
                if ( $url_idx > 0 ) {
                    $name_parts = array_slice( $parts, 0, $url_idx );
                    $url_part   = trim( $parts[ $url_idx ] );
                    $name       = trim( implode( ',', $name_parts ) );
                    $candidates[] = [
                        'name' => $name,
                        'url'  => $url_part,
                    ];
                    continue;
                }
                if ( $url_idx === 0 ) {
                    $candidates[] = [
                        'name' => '',
                        'url'  => trim( $parts[0] ),
                    ];
                    continue;
                }
            }

            // Format 4 (2.108.0): "Name: URL", "Name - URL" or "Name URL",
            // a URL anywhere after the name.
            if ( preg_match( '/^(.*?)\s*(https?:\/\/\S+)\s*$/iu', $trimmed, $m ) && '' !== trim( $m[1] ) ) {
                $candidates[] = [
                    'name' => self::bulk_source_name( $m[1] ),
                    'url'  => $m[2],
                ];
                continue;
            }

            // Format 5 (2.108.0): a site address without http(s)://, alone or
            // after a name ("Yenidüzen: yeniduzen.com", "starkibris.net").
            // https:// is added.
            if ( ! preg_match( '/https?:\/\//i', $trimmed )
                && preg_match( '/^(?:(.*?)[\s:|,;\x{2013}\x{2014}\-]+)?((?:www\.)?[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)*\.[a-z]{2,}(?:\/\S*)?)$/iu', $trimmed, $m ) ) {
                $candidates[] = [
                    'name' => self::bulk_source_name( (string) $m[1] ),
                    'url'  => 'https://' . $m[2],
                ];
                continue;
            }

            // Format 3: bare URL.
            $candidates[] = [
                'name' => '',
                'url'  => $trimmed,
            ];
        }

        return $candidates;
    }

    /** A bulk-import name without the separator that came before its URL. */
    private static function bulk_source_name( string $name ): string {
        return trim( (string) preg_replace( '/[\s:|,;\x{2013}\x{2014}\-]+$/u', '', $name ) );
    }

    public static function sanitize_harvest_time( $value ) {
        return self::sanitize_time_format( $value, self::default_briefing_harvest_time() );
    }

    public static function sanitize_generation_time( $value ) {
        return self::sanitize_time_format( $value, self::default_briefing_generation_time() );
    }

    public static function sanitize_briefing_noon_schedule_enabled( $value ): int {
        return self::sanitize_boolean( $value );
    }

    public static function sanitize_briefing_noon_harvest_time( $value ) {
        return self::sanitize_time_format( $value, self::default_briefing_noon_harvest_time() );
    }

    public static function sanitize_briefing_noon_generation_time( $value ) {
        return self::sanitize_time_format( $value, self::default_briefing_noon_generation_time() );
    }

    // ------------------------------------------------------------------
    // Daily dossier (2.93.0)
    // ------------------------------------------------------------------

    /** Daily dossier on (default off). */
    public static function get_dossier_enabled(): bool {
        return 1 === (int) get_option( 'presshub_ai_dossier_enabled', 0 );
    }

    /** Long-term memory through Hindsight on (2.101.0, default off; needs the daily dossier). */
    public static function get_memory_bridge_enabled(): bool {
        return self::get_dossier_enabled() && 1 === (int) get_option( 'presshub_ai_memory_bridge_enabled', 0 );
    }

    /** What Hindsight keeps from each document unless Settings say otherwise (the bank's retain mission). */
    public const MEMORY_BRIDGE_MISSION_DEFAULT = "PressHub's news coverage in Greek, English and Turkish: Cyprus and the Turkish Cypriot community, Greece, Turkey, the EU and Europe, and international news. Who did what, when, and what was claimed.";

    /** One paragraph, at most 1000 characters. */
    public static function sanitize_memory_bridge_mission( $value ): string {
        $text = function_exists( 'sanitize_textarea_field' ) ? sanitize_textarea_field( (string) $value ) : trim( strip_tags( (string) $value ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback for when WordPress is not loaded (unit tests), or plain tag removal where wp_strip_all_tags() would also drop content.
        $text = trim( preg_replace( '/\\s+/u', ' ', $text ) );
        return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 1000 ) : substr( $text, 0, 1000 );
    }

    /** Earlier defaults: a value saved unchanged from one of them follows the current default. */
    public const MEMORY_BRIDGE_MISSION_OLD_DEFAULTS = [
        "PressHub's Greek-language news coverage: Cyprus and the Turkish Cypriot community, Greece, Turkey, the EU and Europe, and international news. Who did what, when, and what was claimed.",
    ];

    /** The bank's retain mission as stored (cleaned), or the default when empty or an earlier default. */
    public static function get_memory_bridge_mission(): string {
        $m = self::sanitize_memory_bridge_mission( get_option( 'presshub_ai_memory_bridge_mission', self::MEMORY_BRIDGE_MISSION_DEFAULT ) );
        return '' !== $m && ! in_array( $m, self::MEMORY_BRIDGE_MISSION_OLD_DEFAULTS, true ) ? $m : self::MEMORY_BRIDGE_MISSION_DEFAULT;
    }

    /** Minutes between dossier updates from new social posts (0 to 240, 0 = only at harvests, default 30). */
    public static function sanitize_dossier_update_minutes( $value ): int {
        $n = is_numeric( $value ) ? (int) $value : 30;
        return max( 0, min( 240, $n ) );
    }

    public static function get_dossier_update_minutes(): int {
        return self::sanitize_dossier_update_minutes( get_option( 'presshub_ai_dossier_update_minutes', 30 ) );
    }

    /** Pool items read per dossier build or update (10 to 400, default 150). */
    public static function sanitize_dossier_max_items( $value ): int {
        $n = is_numeric( $value ) ? (int) $value : 150;
        return max( 10, min( 400, $n ) );
    }

    public static function get_dossier_max_items(): int {
        return self::sanitize_dossier_max_items( get_option( 'presshub_ai_dossier_max_items', 150 ) );
    }

    /** Characters of each pool item sent to the dossier call (500 to 20000, default 4000). */
    public static function sanitize_dossier_max_chars_per_item( $value ): int {
        $n = is_numeric( $value ) ? (int) $value : 4000;
        return max( 500, min( 20000, $n ) );
    }

    public static function get_dossier_max_chars_per_item(): int {
        return self::sanitize_dossier_max_chars_per_item( get_option( 'presshub_ai_dossier_max_chars_per_item', 4000 ) );
    }

    /** Characters of the dossier sent to the podcast script and the shorts (2000 to 200000, default 40000). */
    public static function sanitize_dossier_prompt_chars( $value ): int {
        $n = is_numeric( $value ) ? (int) $value : 40000;
        return max( 2000, min( 200000, $n ) );
    }

    public static function get_dossier_prompt_chars(): int {
        return self::sanitize_dossier_prompt_chars( get_option( 'presshub_ai_dossier_prompt_chars', 40000 ) );
    }

    public static function sanitize_harvest_time_budget( $value ): int {
        $value = wp_unslash( $value );
        if ( ! is_numeric( $value ) ) {
            return 60;
        }
        $n = (int) $value;
        return max( 10, min( 900, $n ) );
    }

    /**
     * Sanitize the maximum number of articles forwarded to the curation LLM.
     *
     * Clamps to the documented safe bounds [1, 200]; falls back to the
     * default (40) for non-numeric input. Issue #61 — Settings-First: the
     * cap must be operator-configurable, and the bounds live here so
     * business logic never re-implements floor/ceiling guards.
     *
     * @param mixed $value Raw input value.
     * @return int Clamped integer within [1, 200], default 40.
     */
    public static function sanitize_curation_max_articles( $value ): int {
        $value = wp_unslash( $value );
        if ( ! is_numeric( $value ) ) {
            return 40;
        }
        $n = (int) $value;
        return max( 1, min( 200, $n ) );
    }

    /**
     * Sanitize the per-article character cap inside the curation prompt.
     *
     * Clamps to the documented safe bounds [100, 400000]; falls back to the
     * default (3000) for non-numeric input. The wide upper bound lets
     * operators with very large context models (e.g. Gemini Pro 1M,
     * Claude Sonnet 4.5) feed a single article in full. Issue #61.
     *
     * @param mixed $value Raw input value.
     * @return int Clamped integer within [100, 400000], default 3000.
     */
    public static function sanitize_curation_max_chars_per_article( $value ): int {
        $value = wp_unslash( $value );
        if ( ! is_numeric( $value ) ) {
            return 3000;
        }
        $n = (int) $value;
        return max( 100, min( 400000, $n ) );
    }

    /**
     * Helper to retrieve configured curation time budget from database (clamped 30–600s, default 120s).
     *
     * @return int Configured execution time budget in seconds for curation/script generation.
     */
    public static function get_curation_time_budget(): int {
        $budget = (int) get_option( 'presshub_ai_curation_time_budget', 120 );
        return ( $budget >= 30 && $budget <= 600 ) ? $budget : 120;
    }

    /**
     * Helper to retrieve configured audio synthesis time budget from database (clamped 30–900s, default 180s).
     *
     * @return int Configured execution time budget in seconds for TTS audio synthesis.
     */
    public static function get_curation_audio_time_budget(): int {
        $budget = (int) get_option( 'presshub_ai_curation_audio_time_budget', 180 );
        return ( $budget >= 30 && $budget <= 900 ) ? $budget : 180;
    }

    /**
     * Helper to retrieve configured briefing TTS model from database.
     *
     * @return string Configured TTS model or empty string to use speech provider default.
     */
    public static function get_briefing_tts_model(): string {
        return (string) get_option( 'presshub_ai_briefing_tts_model', '' );
    }

    /**
     * Helper to retrieve configured briefing TTS timeout from database (clamped 60–900s, default 300s).
     *
     * @return int Configured HTTP timeout in seconds for speech generation.
     */
    public static function get_briefing_tts_timeout(): int {
        $timeout = (int) get_option( 'presshub_ai_briefing_tts_timeout', 300 );
        return ( $timeout >= 60 && $timeout <= 900 ) ? $timeout : 300;
    }

    /**
     * Helper to retrieve configured podcast host count (clamped 1–3, default 2).
     *
     * @return int Configured number of hosts (1 solo, 2 co-hosts, 3 roundtable).
     */
    public static function get_briefing_host_count(): int {
        $count = (int) get_option( 'presshub_ai_briefing_host_count', 2 );
        if ( $count < 1 ) {
            return 1;
        }
        if ( $count > 3 ) {
            return 3;
        }
        return $count;
    }

    /**
     * Helper to retrieve configured tertiary host name (default 'Presenter 3').
     *
     * @return string Third host name.
     */
    public static function get_briefing_host_tertiary(): string {
        $host = (string) get_option( 'presshub_ai_briefing_host_tertiary', 'Presenter 3' );
        $host = trim( $host );
        return ! empty( $host ) ? $host : 'Presenter 3';
    }

    public static function get_briefing_host_female(): string {
        $val = (string) get_option( 'presshub_ai_briefing_host_female', self::default_briefing_host_female() );
        $clean = self::sanitize_text( $val );
        return '' !== $clean ? $clean : self::default_briefing_host_female();
    }

    public static function get_briefing_host_male(): string {
        $val = (string) get_option( 'presshub_ai_briefing_host_male', self::default_briefing_host_male() );
        $clean = self::sanitize_text( $val );
        return '' !== $clean ? $clean : self::default_briefing_host_male();
    }

    public static function get_briefing_podcast_tts_provider(): string {
        return self::sanitize_provider_id( (string) get_option( 'presshub_ai_briefing_podcast_tts_provider', '' ) );
    }

    public static function get_briefing_target_duration(): string {
        return self::sanitize_briefing_duration( (string) get_option( 'presshub_ai_briefing_target_duration', self::default_briefing_target_duration() ) );
    }

    public static function get_briefing_text_category(): int {
        return self::sanitize_category_id( get_option( 'presshub_ai_briefing_text_category', 0 ) );
    }

    public static function get_briefing_podcast_category(): int {
        return self::sanitize_category_id( get_option( 'presshub_ai_briefing_podcast_category', 0 ) );
    }

    public static function get_briefing_text_status(): string {
        return self::sanitize_briefing_status( (string) get_option( 'presshub_ai_briefing_text_status', 'pending' ) );
    }

    public static function get_briefing_podcast_status(): string {
        return self::sanitize_briefing_status( (string) get_option( 'presshub_ai_briefing_podcast_status', 'pending' ) );
    }

    public static function get_briefing_podcast_preset(): string {
        return self::sanitize_preset_slug( (string) get_option( 'presshub_ai_briefing_podcast_preset', '' ) );
    }

    public static function get_briefing_tts_turn_pause_ms(): int {
        return self::sanitize_briefing_tts_turn_pause_ms( get_option( 'presshub_ai_briefing_tts_turn_pause_ms', self::default_briefing_tts_turn_pause_ms() ) );
    }

    public static function get_briefing_tts_topic_pause_ms(): int {
        return self::sanitize_briefing_tts_topic_pause_ms( get_option( 'presshub_ai_briefing_tts_topic_pause_ms', self::default_briefing_tts_topic_pause_ms() ) );
    }

    public static function get_briefing_tts_request_delay_ms(): int {
        return self::sanitize_briefing_tts_request_delay_ms( get_option( 'presshub_ai_briefing_tts_request_delay_ms', self::default_briefing_tts_request_delay_ms() ) );
    }

    /**
     * How podcast turns become Gemini speech requests (2.74.0):
     * per_turn (one request per turn, the default), same_voice (back-to-back
     * turns by the same voice in one request) or two_voices (two hosts in one
     * request, names kept in the text, plus same_voice joining).
     */
    public static function get_briefing_tts_request_mode(): string {
        return self::sanitize_briefing_tts_request_mode( get_option( 'presshub_ai_briefing_tts_request_mode', self::TTS_REQUEST_MODE_DEFAULT ) );
    }

    /** Most characters of script text in one joined speech request. */
    public static function get_briefing_tts_request_max_chars(): int {
        return self::sanitize_briefing_tts_request_max_chars( get_option( 'presshub_ai_briefing_tts_request_max_chars', self::TTS_REQUEST_MAX_CHARS_DEFAULT ) );
    }

    public static function get_briefing_tts_max_retries(): int {
        return self::sanitize_briefing_tts_max_retries( get_option( 'presshub_ai_briefing_tts_max_retries', self::default_briefing_tts_max_retries() ) );
    }

    public static function get_briefing_tts_retry_backoff_ms(): int {
        return self::sanitize_briefing_tts_retry_backoff_ms( get_option( 'presshub_ai_briefing_tts_retry_backoff_ms', self::default_briefing_tts_retry_backoff_ms() ) );
    }

    /** Issue #153 — max Gemini TTS requests per model per minute (0 = no pacing). */
    public static function get_briefing_tts_requests_per_minute(): int {
        return self::sanitize_briefing_tts_requests_per_minute( get_option( 'presshub_ai_briefing_tts_requests_per_minute', self::default_briefing_tts_requests_per_minute() ) );
    }

    /** Issue #153 — cap on a 429 wait taken from the server's retry hint. */
    public static function get_briefing_tts_max_retry_wait_ms(): int {
        return self::sanitize_briefing_tts_max_retry_wait_ms( get_option( 'presshub_ai_briefing_tts_max_retry_wait_ms', self::default_briefing_tts_max_retry_wait_ms() ) );
    }

    /** Issue #153 — minutes before one automatic retry of a failed scheduled synthesis (0 = off). */
    public static function get_briefing_tts_cron_retry_delay_min(): int {
        return self::sanitize_briefing_tts_cron_retry_delay_min( get_option( 'presshub_ai_briefing_tts_cron_retry_delay_min', self::default_briefing_tts_cron_retry_delay_min() ) );
    }

    /**
     * Helper to retrieve configured female voice persona.
     *
     * Issue #89 — Settings-First pattern (AGENTS.md): business logic must
     * read voice options via a static helper, not via direct get_option()
     * calls. The allow-list is derived from the bundled voice-catalog
     * manifest at `assets/data/tts-voice-catalog.json` so the helper
     * stays in sync with shipped voices without hardcoded duplication.
     *
     * Defaults to the Gemini voice 'Kore'. A stored value is kept as long
     * as it is present in the manifest.
     *
     * @return string Female voice persona identifier.
     */
    public static function get_voice_female(): string {
        $default = 'Kore';
        $voice = (string) get_option( 'presshub_ai_briefing_voice_female', $default );
        $allowed = self::voice_catalog_allow_list();
        return in_array( $voice, $allowed, true ) ? $voice : $default;
    }

    /**
     * Helper to retrieve configured male voice persona.
     *
     * Issue #89 — Settings-First pattern (AGENTS.md). Same allow-list
     * source as get_voice_female().
     *
     * @return string Male voice persona identifier.
     */
    public static function get_voice_male(): string {
        $default = 'Fenrir';
        $voice = (string) get_option( 'presshub_ai_briefing_voice_male', $default );
        $allowed = self::voice_catalog_allow_list();
        return in_array( $voice, $allowed, true ) ? $voice : $default;
    }

    /** Default third presenter voice (registry default, #309 E9). */
    public static function default_voice_tertiary(): string {
        return 'Puck';
    }

    /** Default log level when none is chosen: as PressHub_AI_Logger, DEBUG with WP_DEBUG, else INFO (#309 E9). */
    public static function default_log_level(): string {
        return ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ? 'DEBUG' : 'INFO';
    }

    /**
     * Helper to retrieve configured tertiary voice persona (default 'Puck').
     *
     * @return string Third host voice persona.
     */
    public static function get_voice_tertiary(): string {
        $default = self::default_voice_tertiary();
        $voice = (string) get_option( 'presshub_ai_briefing_voice_tertiary', $default );
        $allowed = self::voice_catalog_allow_list();
        return in_array( $voice, $allowed, true ) ? $voice : $default;
    }

    /**
     * Helper to retrieve configured Presenter 1 voice persona (alias for get_voice_female).
     *
     * @return string Presenter 1 voice identifier.
     */
    public static function get_voice_presenter_1(): string {
        return self::get_voice_female();
    }

    /**
     * Helper to retrieve configured Presenter 2 voice persona (alias for get_voice_male).
     *
     * @return string Presenter 2 voice identifier.
     */
    public static function get_voice_presenter_2(): string {
        return self::get_voice_male();
    }

    /**
     * Helper to retrieve configured Presenter 3 voice persona (alias for get_voice_tertiary).
     *
     * @return string Presenter 3 voice identifier.
     */
    public static function get_voice_presenter_3(): string {
        return self::get_voice_tertiary();
    }

    /**
     * Build the canonical allow-list of voice identifiers from the bundled
     * voice-catalog manifest. Returns a flat array of `name` strings.
     *
     * The manifest is the sole source of truth. If the manifest cannot be read,
     * an error is logged and an empty array is returned.
     *
     * @return array<int, string> Flat list of permitted voice identifiers.
     */
    public static function voice_catalog_allow_list(): array {
        static $cached = null;
        if ( null !== $cached ) {
            return $cached;
        }
        $path = dirname( __DIR__ ) . '/assets/data/tts-voice-catalog.json';
        if ( is_file( $path ) && is_readable( $path ) ) {
            $decoded = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local plugin file, not a remote URL.
            if ( is_array( $decoded ) && isset( $decoded['engines'] ) && is_array( $decoded['engines'] ) ) {
                $names = [];
                foreach ( $decoded['engines'] as $engine ) {
                    if ( ! is_array( $engine ) || empty( $engine['voices'] ) ) {
                        continue;
                    }
                    foreach ( $engine['voices'] as $voice ) {
                        if ( is_array( $voice ) && ! empty( $voice['name'] ) ) {
                            $names[] = (string) $voice['name'];
                        }
                    }
                }
                if ( ! empty( $names ) ) {
                    $cached = array_values( array_unique( $names ) );
                    return $cached;
                }
            }
        }
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::error( 'TTS voice catalog manifest is missing or unreadable at: ' . $path );
        }
        $cached = [];
        return $cached;
    }

    /**
     * Helper to check if audio synthesis should be split and generated per topic (default true).
     *
     * @return bool True if audio should be split by topic, false otherwise.
     */
    public static function get_briefing_audio_split_by_topic(): bool {
        $val = get_option( 'presshub_ai_briefing_audio_split_by_topic', 1 );
        return (bool) (int) $val;
    }

    /** Seconds a Flex call waits before it is sent again on Standard: default and bounds. */
    const GEMINI_FLEX_WAIT_DEFAULT = 960;
    const GEMINI_FLEX_WAIT_MIN     = 30;
    const GEMINI_FLEX_WAIT_MAX     = 1800;

    /**
     * Text tasks (ids of PressHub_Model_Tasks::flex_tasks()) whose Gemini calls
     * ask for the Flex tier: half price, slower, and turned away when Google is
     * busy (then the call is sent again on Standard). Default: none.
     *
     * @return string[]
     */
    public static function get_gemini_flex_tasks(): array {
        return self::sanitize_gemini_flex_tasks( get_option( 'presshub_ai_gemini_flex_tasks', [] ) );
    }

    /** Known text task ids only, in table order, each once. */
    public static function sanitize_gemini_flex_tasks( $value ): array {
        if ( null === $value ) {
            // Not in this save (another section's form): keep what is stored.
            $value = get_option( 'presshub_ai_gemini_flex_tasks', [] );
        }
        $value = is_array( $value ) ? array_map( 'strval', $value ) : [];
        if ( ! class_exists( 'PressHub_Model_Tasks' ) ) {
            require_once __DIR__ . '/class-model-tasks.php';
        }
        return array_values( array_intersect( array_keys( PressHub_Model_Tasks::flex_tasks() ), $value ) );
    }

    /** Seconds a Flex call waits for Gemini before it is sent again on Standard (30 to 1800). Default 960: Google's 15-minute Flex target plus a minute. */
    public static function get_gemini_flex_wait(): int {
        return self::sanitize_gemini_flex_wait( get_option( 'presshub_ai_gemini_flex_wait', self::GEMINI_FLEX_WAIT_DEFAULT ) );
    }

    public static function sanitize_gemini_flex_wait( $value ): int {
        if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
            return self::GEMINI_FLEX_WAIT_DEFAULT;
        }
        return max( self::GEMINI_FLEX_WAIT_MIN, min( self::GEMINI_FLEX_WAIT_MAX, (int) $value ) );
    }

    /** Seconds a Batch call waits for Gemini before its job is cancelled and the call sent on Standard (2.112.0). */
    const GEMINI_BATCH_WAIT_DEFAULT = 900;
    const GEMINI_BATCH_WAIT_MIN     = 60;
    const GEMINI_BATCH_WAIT_MAX     = 3600;

    /**
     * Tasks (ids of PressHub_Model_Tasks::batch_tasks(): the text tasks and
     * Image generation) whose Gemini calls run as Batch jobs (2.112.0): half
     * price, answered in minutes, and sent on Standard when no answer comes
     * within the Batch wait. A task on Batch does not also try Flex. Default: none.
     *
     * @return string[]
     */
    public static function get_gemini_batch_tasks(): array {
        return self::sanitize_gemini_batch_tasks( get_option( 'presshub_ai_gemini_batch_tasks', [] ) );
    }

    /** Known Batch task ids only, in table order, each once. */
    public static function sanitize_gemini_batch_tasks( $value ): array {
        if ( null === $value ) {
            $value = get_option( 'presshub_ai_gemini_batch_tasks', [] );
        }
        $value = is_array( $value ) ? array_map( 'strval', $value ) : [];
        if ( ! class_exists( 'PressHub_Model_Tasks' ) ) {
            require_once __DIR__ . '/class-model-tasks.php';
        }
        return array_values( array_intersect( array_keys( PressHub_Model_Tasks::batch_tasks() ), $value ) );
    }

    /** Seconds a Batch call waits (60 to 3,600). Default 900 (15 minutes). */
    public static function get_gemini_batch_wait(): int {
        return self::sanitize_gemini_batch_wait( get_option( 'presshub_ai_gemini_batch_wait', self::GEMINI_BATCH_WAIT_DEFAULT ) );
    }

    public static function sanitize_gemini_batch_wait( $value ): int {
        if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
            return self::GEMINI_BATCH_WAIT_DEFAULT;
        }
        return max( self::GEMINI_BATCH_WAIT_MIN, min( self::GEMINI_BATCH_WAIT_MAX, (int) $value ) );
    }

    /**
     * Languages the Daily Briefing podcast is also made in (codes of
     * PressHub_AI_Podcast_Translations::LANGUAGES, e.g. [ 'en', 'tr' ]). Default: none.
     *
     * @return string[]
     */
    public static function get_briefing_podcast_languages(): array {
        return self::sanitize_briefing_podcast_languages( get_option( 'presshub_ai_briefing_podcast_languages', [] ) );
    }

    /** Known language codes only, in the order of LANGUAGES, each once. */
    public static function sanitize_briefing_podcast_languages( $value ): array {
        if ( null === $value ) {
            // Not in this save (another tab's form): keep what is stored.
            $value = get_option( 'presshub_ai_briefing_podcast_languages', [] );
        }
        $value = is_array( $value ) ? array_map( 'strval', $value ) : [];
        $known = class_exists( 'PressHub_AI_Podcast_Translations' ) ? array_keys( PressHub_AI_Podcast_Translations::LANGUAGES ) : [ 'en', 'tr' ];
        return array_values( array_intersect( $known, $value ) );
    }

    /**
     * Translator's notes for one language: place names, terms and wording the
     * translation of the podcast must follow. Default: the built-in notes.
     */
    public static function get_briefing_podcast_language_notes( string $lang ): string {
        $all = get_option( 'presshub_ai_briefing_podcast_language_notes', null );
        $notes = ( is_array( $all ) && array_key_exists( $lang, $all ) ) ? self::sanitize_language_notes_text( $all[ $lang ] ) : '';
        // An emptied box goes back to the built-in notes.
        return '' !== $notes ? $notes : self::default_briefing_podcast_language_notes( $lang );
    }

    /** Built-in translator's notes of a language ('' for an unknown one). */
    public static function default_briefing_podcast_language_notes( string $lang ): string {
        $defaults = class_exists( 'PressHub_AI_Podcast_Translations' ) ? PressHub_AI_Podcast_Translations::default_notes() : [];
        return (string) ( $defaults[ $lang ] ?? '' );
    }

    /** Notes per known language, each plain text of at most 4,000 characters. */
    public static function sanitize_briefing_podcast_language_notes( $value ): array {
        $value = is_array( $value ) ? $value : [];
        $known = class_exists( 'PressHub_AI_Podcast_Translations' ) ? array_keys( PressHub_AI_Podcast_Translations::LANGUAGES ) : [ 'en', 'tr' ];
        $out   = [];
        foreach ( $known as $lang ) {
            $out[ $lang ] = array_key_exists( $lang, $value )
                ? self::sanitize_language_notes_text( $value[ $lang ] )
                : self::get_briefing_podcast_language_notes( $lang );
        }
        return $out;
    }

    private static function sanitize_language_notes_text( $text ): string {
        $text = is_string( $text ) ? $text : '';
        $text = function_exists( 'wp_unslash' ) ? wp_unslash( $text ) : $text;
        $text = function_exists( 'sanitize_textarea_field' ) ? sanitize_textarea_field( $text ) : trim( strip_tags( $text ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback for when WordPress is not loaded (unit tests), or plain tag removal where wp_strip_all_tags() would also drop content.
        return mb_substr( trim( $text ), 0, 4000 );
    }

    /**
     * Voices of one language's podcast, keyed presenter_1..presenter_3. An empty
     * voice means the Greek podcast's voice for that presenter (the default).
     *
     * @return array{presenter_1:string,presenter_2:string,presenter_3:string}
     */
    public static function get_briefing_podcast_language_voices( string $lang ): array {
        $all = self::sanitize_briefing_podcast_language_voices( get_option( 'presshub_ai_briefing_podcast_language_voices', [] ) );
        return $all[ $lang ] ?? [ 'presenter_1' => '', 'presenter_2' => '', 'presenter_3' => '' ];
    }

    /**
     * Voice names per known language and presenter; anything else is dropped. A
     * language or presenter missing from the posted value (another tab's form, or a
     * presenter hidden while the podcast has fewer hosts) keeps its stored voice.
     */
    public static function sanitize_briefing_podcast_language_voices( $value ): array {
        $stored = get_option( 'presshub_ai_briefing_podcast_language_voices', [] );
        $stored = is_array( $stored ) ? $stored : [];
        $value  = is_array( $value ) ? $value : [];
        $known  = class_exists( 'PressHub_AI_Podcast_Translations' ) ? array_keys( PressHub_AI_Podcast_Translations::LANGUAGES ) : [ 'en', 'tr' ];
        $out    = [];
        foreach ( $known as $lang ) {
            $row = is_array( $value[ $lang ] ?? null ) ? $value[ $lang ] : [];
            $old = is_array( $stored[ $lang ] ?? null ) ? $stored[ $lang ] : [];
            foreach ( [ 'presenter_1', 'presenter_2', 'presenter_3' ] as $p ) {
                $voice = array_key_exists( $p, $row ) ? $row[ $p ] : ( $old[ $p ] ?? '' );
                $voice = is_string( $voice ) ? trim( $voice ) : '';
                // Gemini voice names (Kore).
                $out[ $lang ][ $p ] = preg_match( '/^[A-Za-z0-9][A-Za-z0-9_\-]{1,63}$/', $voice ) ? $voice : '';
            }
        }
        return $out;
    }

    /**
     * Is the automated AI Editorial QA review system enabled?
     * Default is true (1).
     *
     * @return bool
     */
    public static function get_qa_enabled(): bool {
        $val = get_option( 'presshub_ai_qa_enabled', 1 );
        return ( 1 === (int) $val || '1' === (string) $val || true === $val || 'on' === (string) $val );
    }

    /**
     * Should Daily Briefing Hub posts be included in the AI QA review?
     * Default is true (1).
     *
     * @return bool
     */
    public static function get_qa_include_briefings(): bool {
        $val = get_option( 'presshub_ai_qa_include_briefings', 1 );
        return ( 1 === (int) $val || '1' === (string) $val || true === $val || 'on' === (string) $val );
    }

    /**
     * Minimum passing score threshold for the AI QA review.
     * Default is 80 (bounded between 50 and 100).
     *
     * @return int
     */
    public static function get_qa_min_score(): int {
        $val = (int) get_option( 'presshub_ai_qa_min_score', 80 );
        if ( $val < 50 ) {
            return 50;
        }
        if ( $val > 100 ) {
            return 100;
        }
        return $val;
    }

    /** Gate release sweep retry settings (#490): defaults and safe bounds. */
    const GATE_RELEASE_SWEEP_MAX_ATTEMPTS_DEFAULT = 3;
    const GATE_RELEASE_SWEEP_MAX_ATTEMPTS_MIN     = 1;
    const GATE_RELEASE_SWEEP_MAX_ATTEMPTS_MAX     = 10;
    const GATE_RELEASE_SWEEP_BACKOFF_MIN_DEFAULT  = 15;
    const GATE_RELEASE_SWEEP_BACKOFF_MIN_MIN      = 1;
    const GATE_RELEASE_SWEEP_BACKOFF_MIN_MAX      = 120;

    public static function default_gate_release_sweep_max_attempts(): int {
        return self::GATE_RELEASE_SWEEP_MAX_ATTEMPTS_DEFAULT;
    }

    /** Maximum gate release attempts, clamped to 1 - 10. Default: 3. */
    public static function sanitize_gate_release_sweep_max_attempts( $value ): int {
        if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
            return self::GATE_RELEASE_SWEEP_MAX_ATTEMPTS_DEFAULT;
        }
        return max( self::GATE_RELEASE_SWEEP_MAX_ATTEMPTS_MIN, min( self::GATE_RELEASE_SWEEP_MAX_ATTEMPTS_MAX, (int) $value ) );
    }

    public static function get_gate_release_sweep_max_attempts(): int {
        return self::sanitize_gate_release_sweep_max_attempts( get_option( 'presshub_ai_gate_release_sweep_max_attempts', self::default_gate_release_sweep_max_attempts() ) );
    }

    public static function default_gate_release_sweep_backoff_min(): int {
        return self::GATE_RELEASE_SWEEP_BACKOFF_MIN_DEFAULT;
    }

    /** Minutes before retrying a failed gate release, clamped to 1 - 120. Default: 15. */
    public static function sanitize_gate_release_sweep_backoff_min( $value ): int {
        if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
            return self::GATE_RELEASE_SWEEP_BACKOFF_MIN_DEFAULT;
        }
        return max( self::GATE_RELEASE_SWEEP_BACKOFF_MIN_MIN, min( self::GATE_RELEASE_SWEEP_BACKOFF_MIN_MAX, (int) $value ) );
    }

    public static function get_gate_release_sweep_backoff_min(): int {
        return self::sanitize_gate_release_sweep_backoff_min( get_option( 'presshub_ai_gate_release_sweep_backoff_min', self::default_gate_release_sweep_backoff_min() ) );
    }

    /**
     * Should editor be notified via email on failing reviews?
     * Default is true (1).
     *
     * @return bool
     */
    public static function get_qa_notify_editor(): bool {
        $val = get_option( 'presshub_ai_qa_notify_editor', 1 );
        return ( 1 === (int) $val || '1' === (string) $val || true === $val || 'on' === (string) $val );
    }

    /**
     * Configured email address for QA failure notifications.
     * If empty, caller falls back to site admin_email.
     *
     * @return string
     */
    public static function get_qa_editor_email(): string {
        $email = (string) get_option( 'presshub_ai_qa_editor_email', '' );
        $email = sanitize_email( trim( $email ) );
        return is_email( $email ) ? $email : '';
    }

    /**
     * User prompt template for Article QA review.
     * Falls back to the external asset default if the option is empty.
     *
     * @return string
     */
    public static function get_qa_article_prompt(): string {
        $custom = (string) get_option( 'presshub_ai_qa_article_prompt', '' );
        if ( '' !== trim( $custom ) ) {
            return $custom;
        }
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        return PressHub_AI_Prompt_Loader::get_article_qa_prompt();
    }

    /**
     * User prompt template for Daily Briefing QA review.
     * Falls back to the external asset default if the option is empty.
     *
     * @return string
     */
    public static function get_qa_briefing_prompt(): string {
        $custom = (string) get_option( 'presshub_ai_qa_briefing_prompt', '' );
        if ( '' !== trim( $custom ) ) {
            return $custom;
        }
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        return PressHub_AI_Prompt_Loader::get_briefing_qa_prompt();
    }

    // ------------------------------------------------------------------
    // Publish gate: legal and SEO checks (2.47.0)
    // ------------------------------------------------------------------

    /** What a failed legal check does: off, alert (publish and email) or hold (keep pending). */
    const QA_LEGAL_ACTIONS = [ 'off', 'alert', 'hold' ];

    /** What a failed SEO check does: alert (publish and email) or hold. */
    const QA_SEO_ACTIONS = [ 'alert', 'hold' ];

    /** Lowest legal risk that fails the legal check. */
    const QA_LEGAL_FAIL_RISKS = [ 'high', 'medium' ];

    public static function default_qa_legal_action(): string {
        return 'alert';
    }

    public static function sanitize_qa_legal_action( $value ): string {
        $value = sanitize_key( (string) wp_unslash( $value ) );
        return in_array( $value, self::QA_LEGAL_ACTIONS, true ) ? $value : self::default_qa_legal_action();
    }

    /** Legal check action: 'off', 'alert' or 'hold'. Default: alert. */
    public static function get_qa_legal_action(): string {
        return self::sanitize_qa_legal_action( get_option( 'presshub_ai_qa_legal_action', self::default_qa_legal_action() ) );
    }

    public static function default_qa_legal_fail_risk(): string {
        return 'high';
    }

    public static function sanitize_qa_legal_fail_risk( $value ): string {
        $value = sanitize_key( (string) wp_unslash( $value ) );
        return in_array( $value, self::QA_LEGAL_FAIL_RISKS, true ) ? $value : self::default_qa_legal_fail_risk();
    }

    /** Lowest legal risk that fails: 'high' (only High) or 'medium' (Medium or High). Default: high. */
    public static function get_qa_legal_fail_risk(): string {
        return self::sanitize_qa_legal_fail_risk( get_option( 'presshub_ai_qa_legal_fail_risk', self::default_qa_legal_fail_risk() ) );
    }

    public static function default_qa_seo_action(): string {
        return 'alert';
    }

    public static function sanitize_qa_seo_action( $value ): string {
        $value = sanitize_key( (string) wp_unslash( $value ) );
        return in_array( $value, self::QA_SEO_ACTIONS, true ) ? $value : self::default_qa_seo_action();
    }

    /** SEO check action: 'alert' or 'hold'. Default: alert. */
    public static function get_qa_seo_action(): string {
        return self::sanitize_qa_seo_action( get_option( 'presshub_ai_qa_seo_action', self::default_qa_seo_action() ) );
    }

    public static function default_qa_seo_min_score(): int {
        return 60;
    }

    /** Minimum SEO score, clamped to 0 - 100. */
    public static function sanitize_qa_seo_min_score( $value ): int {
        if ( '' === $value || null === $value ) {
            return self::default_qa_seo_min_score();
        }
        return max( 0, min( 100, (int) wp_unslash( $value ) ) );
    }

    /** Minimum SEO score (0 - 100) the SEO check needs. Default: 60. */
    public static function get_qa_seo_min_score(): int {
        return self::sanitize_qa_seo_min_score( get_option( 'presshub_ai_qa_seo_min_score', self::default_qa_seo_min_score() ) );
    }

    /** Default of the three coverage switches below: on. */
    public static function default_qa_coverage_flag(): int {
        return 1;
    }

    /** A coverage switch: 1 or 0. Anything else falls back to the default. */
    public static function sanitize_qa_coverage_flag( $value ): int {
        if ( null === $value || '' === $value ) {
            return 0; // An unticked checkbox posts the hidden "0" or nothing.
        }
        $value = is_string( $value ) ? strtolower( trim( wp_unslash( $value ) ) ) : $value;
        if ( in_array( $value, [ 1, '1', true, 'on', 'yes' ], true ) ) {
            return 1;
        }
        if ( in_array( $value, [ 0, '0', false, 'off', 'no' ], true ) ) {
            return 0;
        }
        return self::default_qa_coverage_flag();
    }

    private static function qa_coverage_flag( string $option ): bool {
        $value = get_option( $option, self::default_qa_coverage_flag() );
        return 1 === self::sanitize_qa_coverage_flag( false === $value ? self::default_qa_coverage_flag() : $value );
    }

    /** Check posts that editors and admins publish. Default: on. */
    public static function get_qa_check_editors(): bool {
        return self::qa_coverage_flag( 'presshub_ai_qa_check_editors' );
    }

    /** Check Daily Briefing podcast posts. Default: on. */
    public static function get_qa_include_podcasts(): bool {
        return self::qa_coverage_flag( 'presshub_ai_qa_include_podcasts' );
    }

    /** Check the Trending in Cyprus roundup. Default: on. */
    public static function get_qa_include_trending(): bool {
        return self::qa_coverage_flag( 'presshub_ai_qa_include_trending' );
    }

    /**
     * Helper to get the selected sound effect to inject between topics (default 'silence').
     *
     * @return string SFX identifier.
     */
    public static function get_briefing_audio_transition_sfx(): string {
        return (string) get_option( 'presshub_ai_briefing_audio_transition_sfx', 'silence' );
    }

    public static function get_briefing_audio_intro_sfx(): string {
        return (string) get_option( 'presshub_ai_briefing_audio_intro_sfx', 'silence' );
    }

    public static function get_briefing_audio_outro_sfx(): string {
        return (string) get_option( 'presshub_ai_briefing_audio_outro_sfx', 'silence' );
    }

    public static function get_podcast_prompt_1( string $style = '' ): string {
        return self::resolve_podcast_prompt( 1, 'presshub_ai_briefing_podcast_prompt_1', $style );
    }

    public static function get_podcast_prompt_2( string $style = '' ): string {
        return self::resolve_podcast_prompt( 2, 'presshub_ai_briefing_podcast_prompt_2', $style );
    }

    public static function get_podcast_prompt_3( string $style = '' ): string {
        return self::resolve_podcast_prompt( 3, 'presshub_ai_briefing_podcast_prompt_3', $style );
    }

    /**
     * Get the configured briefing text story curation prompt.
     * If empty or not set, loads the built-in default from PressHub_AI_Prompt_Loader.
     *
     * @return string Active curation system prompt template.
     */
    public static function get_curation_prompt(): string {
        $saved = (string) get_option( 'presshub_ai_briefing_text_prompt', '' );
        if ( '' !== trim( $saved ) ) {
            return $saved;
        }
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        return PressHub_AI_Prompt_Loader::get_curation_prompt();
    }

    /**
     * Issue #90 / Issue #108 — shared resolver for podcast prompt options. Reads
     * `${prefix}_${style}` first; if null (never saved in DB), retrieves default,
     * seeds it in the database and returns it.
     * If the stored value is empty or whitespace-only (operator explicitly cleared it),
     * returns '' without silent fallback.
     *
     * @param int    $host_count Number of presenters (1, 2, or 3).
     * @param string $option_prefix e.g. 'presshub_ai_briefing_podcast_prompt_1'.
     * @param string $style Style key. Empty string = use the active saved style.
     * @return string The resolved prompt template.
     */
    private static function resolve_podcast_prompt( int $host_count, string $option_prefix, string $style ): string {
        $style_key = '' !== $style ? $style : self::get_podcast_style();

        $per_style_option = $option_prefix . '_' . $style_key;
        $val              = get_option( $per_style_option, null );
        if ( null === $val || ( is_string( $val ) && str_starts_with( trim( $val ), 'You are' ) ) ) {
            if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
                require_once __DIR__ . '/class-prompt-loader.php';
            }
            $val = PressHub_AI_Prompt_Loader::get_podcast_prompt( $host_count, $style_key );
            update_option( $per_style_option, $val );
            return $val;
        }

        return (string) $val;
    }

    /**
     * Issue #108 — Seed built-in default prompts for all 9 style x presenter count options
     * if they have not yet been stored in the database, or upgrade legacy English templates.
     */
    public static function seed_default_podcast_prompts( bool $force = false ): void {
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        $styles = [ 'default_greek_chat', 'bbc_broadcasting_standards', 'conversational_news_reporting' ];
        foreach ( $styles as $style_key ) {
            foreach ( [ 1, 2, 3 ] as $host_count ) {
                $option_name = 'presshub_ai_briefing_podcast_prompt_' . $host_count . '_' . $style_key;
                $current     = get_option( $option_name, null );
                if ( null === $current || ( is_string( $current ) && str_starts_with( trim( $current ), 'You are' ) ) || $force ) {
                    $default = PressHub_AI_Prompt_Loader::get_podcast_prompt( $host_count, $style_key );
                    update_option( $option_name, $default );
                }
            }
        }
    }

    /**
     * Issue #90 — Settings-First: get the active podcast dialogue style.
     *
     * @return string One of 'default_greek_chat', 'bbc_broadcasting_standards',
     *                'conversational_news_reporting'.
     */
    public static function get_podcast_style(): string {
        return (string) get_option( 'presshub_ai_briefing_podcast_style', 'default_greek_chat' );
    }

    /**
     * Issue #90 — Settings-First sanitizer for presshub_ai_briefing_podcast_style.
     * Accepts only one of the three known style keys; falls back to
     * 'default_greek_chat' for unknown / empty / non-string values.
     */
    public static function sanitize_podcast_style( $value ): string {
        $value = (string) wp_unslash( $value );
        $allowed = [ 'default_greek_chat', 'bbc_broadcasting_standards', 'conversational_news_reporting' ];
        return in_array( $value, $allowed, true ) ? $value : 'default_greek_chat';
    }

    /**
     * Helper to retrieve configured harvest time budget from database (clamped 10–900s, default 60s).
     *
     * @return int Configured execution time budget in seconds.
     */
    public static function get_harvest_time_budget(): int {
        $budget = (int) get_option( 'presshub_ai_harvest_time_budget', 60 );
        return ( $budget >= 10 && $budget <= 900 ) ? $budget : 60;
    }

    /* ---------------------------------------------------------------------
     * Press release inbox (IMAP)
     *
     * A dedicated mailbox (e.g. press@presshub.cy) is read before every
     * harvest; each email becomes a press-release article in the news pool.
     * ------------------------------------------------------------------- */

    /**
     * Option => sanitizer map for the press release inbox. Used by
     * register_setting(), the Daily Briefing section save and the global
     * settings save, so the three never drift apart.
     *
     * @return array<string, callable>
     */
    public static function get_press_inbox_options_map(): array {
        return [
            'presshub_ai_press_inbox_enabled'             => [ __CLASS__, 'sanitize_boolean' ],
            'presshub_ai_press_inbox_host'                => [ __CLASS__, 'sanitize_press_inbox_host' ],
            'presshub_ai_press_inbox_port'                => [ __CLASS__, 'sanitize_press_inbox_port' ],
            'presshub_ai_press_inbox_encryption'          => [ __CLASS__, 'sanitize_press_inbox_encryption' ],
            'presshub_ai_press_inbox_verify_ssl'          => [ __CLASS__, 'sanitize_boolean' ],
            'presshub_ai_press_inbox_username'            => [ __CLASS__, 'sanitize_press_inbox_username' ],
            'presshub_ai_press_inbox_password'            => [ __CLASS__, 'sanitize_press_inbox_password' ],
            'presshub_ai_remove_press_inbox_password'     => [ __CLASS__, 'sanitize_remove_press_inbox_password' ],
            'presshub_ai_press_inbox_folder'              => [ __CLASS__, 'sanitize_press_inbox_folder' ],
            'presshub_ai_press_inbox_processed_folder'    => [ __CLASS__, 'sanitize_press_inbox_processed_folder' ],
            'presshub_ai_press_inbox_allowed_senders'     => [ __CLASS__, 'sanitize_press_inbox_allowed_senders' ],
            'presshub_ai_press_inbox_max_messages'        => [ __CLASS__, 'sanitize_press_inbox_max_messages' ],
            'presshub_ai_press_inbox_max_age_hours'       => [ __CLASS__, 'sanitize_press_inbox_max_age_hours' ],
            'presshub_ai_press_inbox_max_attachment_mb'   => [ __CLASS__, 'sanitize_press_inbox_max_attachment_mb' ],
            'presshub_ai_press_inbox_timeout'             => [ __CLASS__, 'sanitize_press_inbox_timeout' ],
            'presshub_ai_press_inbox_extract_attachments' => [ __CLASS__, 'sanitize_boolean' ],
        ];
    }

    /** #474 S2b: academic search connection (Connections: OpenAlex key + contact email). */
    public static function get_academic_search_options_map(): array {
        return [
            'presshub_ai_research_academic_contact_email'              => [ __CLASS__, 'sanitize_research_academic_contact_email' ],
            'presshub_ai_research_academic_openalex_api_key'          => [ __CLASS__, 'sanitize_research_academic_openalex_api_key' ],
            'presshub_ai_remove_research_academic_openalex_api_key'   => [ __CLASS__, 'sanitize_remove_research_academic_openalex_api_key' ],
        ];
    }

    /** #451: dedicated approval mailbox login (Connections) and reading settings. */
    public static function get_approval_mailbox_options_map(): array {
        return [
            'presshub_ai_approval_mailbox_enabled'           => [ __CLASS__, 'sanitize_boolean' ],
            'presshub_ai_approval_mailbox_host'              => [ __CLASS__, 'sanitize_approval_mailbox_host' ],
            'presshub_ai_approval_mailbox_port'              => [ __CLASS__, 'sanitize_approval_mailbox_port' ],
            'presshub_ai_approval_mailbox_encryption'        => [ __CLASS__, 'sanitize_approval_mailbox_encryption' ],
            'presshub_ai_approval_mailbox_verify_ssl'        => [ __CLASS__, 'sanitize_boolean' ],
            'presshub_ai_approval_mailbox_username'          => [ __CLASS__, 'sanitize_approval_mailbox_username' ],
            'presshub_ai_approval_mailbox_password'          => [ __CLASS__, 'sanitize_approval_mailbox_password' ],
            'presshub_ai_remove_approval_mailbox_password'   => [ __CLASS__, 'sanitize_remove_approval_mailbox_password' ],
            'presshub_ai_approval_mailbox_timeout'           => [ __CLASS__, 'sanitize_approval_mailbox_timeout' ],
            'presshub_ai_approval_mailbox_folder'            => [ __CLASS__, 'sanitize_approval_mailbox_folder' ],
            'presshub_ai_approval_mailbox_processed_folder'  => [ __CLASS__, 'sanitize_approval_mailbox_processed_folder' ],
            'presshub_ai_approval_mailbox_max_messages'      => [ __CLASS__, 'sanitize_approval_mailbox_max_messages' ],
            'presshub_ai_approval_mailbox_poll_minutes'      => [ __CLASS__, 'sanitize_approval_mailbox_poll_minutes' ],
            'presshub_ai_approval_mailbox_smtp_host'         => [ __CLASS__, 'sanitize_approval_mailbox_smtp_host' ],
            'presshub_ai_approval_mailbox_smtp_port'         => [ __CLASS__, 'sanitize_approval_mailbox_smtp_port' ],
            'presshub_ai_approval_mailbox_smtp_encryption'   => [ __CLASS__, 'sanitize_approval_mailbox_smtp_encryption' ],
            'presshub_ai_approval_mailbox_sent_folder'       => [ __CLASS__, 'sanitize_approval_mailbox_sent_folder' ],
        ];
    }

    public static function sanitize_approval_mailbox_host( $value ): string {
        return self::sanitize_press_inbox_host( $value );
    }

    public static function sanitize_approval_mailbox_port( $value ): int {
        $n = (int) self::clamp_int_option( $value, 1, 65535, 993 );
        return $n;
    }

    public static function sanitize_approval_mailbox_encryption( $value ): string {
        $v = strtolower( trim( (string) wp_unslash( $value ) ) );
        return in_array( $v, [ 'ssl', 'tls', 'none' ], true ) ? $v : 'ssl';
    }

    public static function sanitize_approval_mailbox_username( $value ): string {
        return sanitize_text_field( trim( (string) wp_unslash( $value ) ) );
    }

    public static function sanitize_approval_mailbox_password( $value ): string {
        $option = 'presshub_ai_approval_mailbox_password';
        if ( ! empty( self::$sanitizing_secrets[ $option ] ) ) {
            return is_string( $value ) ? $value : '';
        }
        self::$sanitizing_secrets[ $option ] = true;
        try {
            $value    = is_string( $value ) ? str_replace( [ "
", "
" ], '', $value ) : '';
            $existing = (string) get_option( $option, '' );
            if ( '' === $value || false !== strpos( $value, '••••' ) ) {
                $final = $existing;
            } else {
                $final = substr( $value, 0, 512 );
            }
            if ( $final !== $existing ) {
                require_once __DIR__ . '/class-connection-status.php';
                PressHub_Connection_Status::forget( 'approval_mailbox' );
            }
            update_option( $option, $final, false );
            return $final;
        } finally {
            unset( self::$sanitizing_secrets[ $option ] );
        }
    }

    public static function sanitize_remove_approval_mailbox_password( $value ) {
        return self::sanitize_remove_key( $value, 'presshub_ai_approval_mailbox_password' );
    }

    public static function sanitize_approval_mailbox_timeout( $value ): int {
        return (int) self::clamp_int_option( $value, 5, 120, 30 );
    }

    public static function sanitize_approval_mailbox_folder( $value ): string {
        return self::sanitize_imap_folder_name( $value, 'INBOX' );
    }

    public static function sanitize_approval_mailbox_processed_folder( $value ): string {
        return self::sanitize_imap_folder_name( $value, 'Processed' );
    }

    public static function sanitize_approval_mailbox_max_messages( $value ): int {
        return (int) self::clamp_int_option( $value, 1, 100, 20 );
    }

    public static function sanitize_approval_mailbox_poll_minutes( $value ): int {
        return (int) self::clamp_int_option( $value, 1, 60, 5 );
    }

    public static function get_approval_mailbox_enabled(): bool {
        return 1 === (int) get_option( 'presshub_ai_approval_mailbox_enabled', 0 );
    }

    public static function get_approval_mailbox_host(): string {
        return self::sanitize_approval_mailbox_host( get_option( 'presshub_ai_approval_mailbox_host', '' ) );
    }

    public static function get_approval_mailbox_port(): int {
        return self::sanitize_approval_mailbox_port( get_option( 'presshub_ai_approval_mailbox_port', 993 ) );
    }

    public static function get_approval_mailbox_encryption(): string {
        return self::sanitize_approval_mailbox_encryption( get_option( 'presshub_ai_approval_mailbox_encryption', 'ssl' ) );
    }

    public static function get_approval_mailbox_verify_ssl(): bool {
        return 1 === (int) get_option( 'presshub_ai_approval_mailbox_verify_ssl', 1 );
    }

    public static function get_approval_mailbox_username(): string {
        return self::sanitize_approval_mailbox_username( get_option( 'presshub_ai_approval_mailbox_username', '' ) );
    }

    public static function get_approval_mailbox_password(): string {
        return (string) get_option( 'presshub_ai_approval_mailbox_password', '' );
    }

    public static function get_approval_mailbox_timeout(): int {
        return self::sanitize_approval_mailbox_timeout( get_option( 'presshub_ai_approval_mailbox_timeout', 30 ) );
    }

    public static function get_approval_mailbox_folder(): string {
        return self::sanitize_approval_mailbox_folder( get_option( 'presshub_ai_approval_mailbox_folder', 'INBOX' ) );
    }

    public static function get_approval_mailbox_processed_folder(): string {
        return self::sanitize_approval_mailbox_processed_folder( get_option( 'presshub_ai_approval_mailbox_processed_folder', 'Processed' ) );
    }

    public static function get_approval_mailbox_max_messages(): int {
        return self::sanitize_approval_mailbox_max_messages( get_option( 'presshub_ai_approval_mailbox_max_messages', 20 ) );
    }

    public static function get_approval_mailbox_poll_minutes(): int {
        return self::sanitize_approval_mailbox_poll_minutes( get_option( 'presshub_ai_approval_mailbox_poll_minutes', 5 ) );
    }

    public static function sanitize_approval_mailbox_smtp_host( $value ): string {
        return self::sanitize_press_inbox_host( $value );
    }

    public static function sanitize_approval_mailbox_smtp_port( $value ): int {
        return (int) self::clamp_int_option( $value, 1, 65535, 587 );
    }

    public static function sanitize_approval_mailbox_smtp_encryption( $value ): string {
        $v = strtolower( trim( (string) wp_unslash( $value ) ) );
        return in_array( $v, [ 'ssl', 'tls', 'none' ], true ) ? $v : 'tls';
    }

    public static function sanitize_approval_mailbox_sent_folder( $value ): string {
        return self::sanitize_imap_folder_name( $value, 'Sent' );
    }

    public static function get_approval_mailbox_smtp_host(): string {
        return self::sanitize_approval_mailbox_smtp_host( get_option( 'presshub_ai_approval_mailbox_smtp_host', '' ) );
    }

    public static function get_approval_mailbox_smtp_port(): int {
        return self::sanitize_approval_mailbox_smtp_port( get_option( 'presshub_ai_approval_mailbox_smtp_port', 587 ) );
    }

    public static function get_approval_mailbox_smtp_encryption(): string {
        return self::sanitize_approval_mailbox_smtp_encryption( get_option( 'presshub_ai_approval_mailbox_smtp_encryption', 'tls' ) );
    }

    public static function get_approval_mailbox_sent_folder(): string {
        return self::sanitize_approval_mailbox_sent_folder( get_option( 'presshub_ai_approval_mailbox_sent_folder', 'Sent' ) );
    }

    private static function clamp_int_option( $value, int $min, int $max, int $default ): int {
        $value = wp_unslash( $value );
        if ( ! is_numeric( $value ) ) {
            return $default;
        }
        return max( $min, min( $max, (int) $value ) );
    }

    public static function sanitize_press_inbox_host( $value ): string {
        $value = strtolower( trim( (string) wp_unslash( $value ) ) );
        $value = preg_replace( '#^[a-z]+://#', '', $value );
        $value = preg_replace( '/[^a-z0-9.\-]/', '', (string) $value );
        return substr( (string) $value, 0, 253 );
    }

    public static function sanitize_press_inbox_port( $value ): int {
        return self::clamp_int_option( $value, 1, 65535, 993 );
    }

    public static function sanitize_press_inbox_encryption( $value ): string {
        $value = strtolower( trim( (string) wp_unslash( $value ) ) );
        return in_array( $value, [ 'ssl', 'tls', 'none' ], true ) ? $value : 'ssl';
    }

    public static function sanitize_press_inbox_username( $value ): string {
        $value = trim( wp_strip_all_tags( (string) wp_unslash( $value ) ) );
        $value = preg_replace( '/[\r\n\t]+/', '', $value );
        return substr( (string) $value, 0, 254 );
    }

    /**
     * Mailbox password. Stored exactly as typed (passwords may contain
     * "<", quotes or spaces). An empty or masked submission keeps the
     * stored value, like the API key fields.
     */
    public static function sanitize_press_inbox_password( $value ): string {
        // Not unslashed: options.php and the settings AJAX handlers both pass
        // an already-unslashed value, and a password may contain backslashes.
        $option = 'presshub_ai_press_inbox_password';
        // update_option() below re-enters this callback through the
        // sanitize_option filter that register_setting() installs.
        if ( ! empty( self::$sanitizing_secrets[ $option ] ) ) {
            return is_string( $value ) ? $value : '';
        }
        self::$sanitizing_secrets[ $option ] = true;
        try {
            $value    = is_string( $value ) ? str_replace( [ "\r", "\n" ], '', $value ) : '';
            $existing = (string) get_option( $option, '' );
            if ( '' === $value || false !== strpos( $value, '••••' ) ) {
                $final = $existing;
            } else {
                $final = substr( $value, 0, 512 );
            }
            if ( $final !== $existing ) {
                // #247: the last mailbox test no longer applies.
                require_once __DIR__ . '/class-connection-status.php';
                PressHub_Connection_Status::forget( 'press_inbox' );
            }
            update_option( $option, $final, false );
            return $final;
        } finally {
            unset( self::$sanitizing_secrets[ $option ] );
        }
    }

    public static function sanitize_remove_press_inbox_password( $value ) {
        return self::sanitize_remove_key( $value, 'presshub_ai_press_inbox_password' );
    }

    private static function sanitize_imap_folder_name( $value, string $default ): string {
        $value = trim( (string) wp_unslash( $value ) );
        if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $value, 'UTF-8' ) ) {
            $value = (string) preg_replace( '/[^\x20-\x7e]/', '', $value );
        }
        // Printable text (Greek is fine: it is sent as modified UTF-7); no
        // control characters, quotes, backslashes or wildcards.
        $value = preg_replace( '/[\x00-\x1f\x7f]|["\\\\*%]/u', '', $value );
        $value = function_exists( 'mb_substr' ) ? mb_substr( (string) $value, 0, 100, 'UTF-8' ) : substr( (string) $value, 0, 200 );
        $value = trim( (string) $value );
        return '' === $value ? $default : $value;
    }

    public static function sanitize_press_inbox_folder( $value ): string {
        return self::sanitize_imap_folder_name( $value, 'INBOX' );
    }

    public static function sanitize_press_inbox_processed_folder( $value ): string {
        return self::sanitize_imap_folder_name( $value, 'Processed' );
    }

    /**
     * One sender per line: a full address (pio@pio.moi.gov.cy) or a domain
     * (moi.gov.cy or @moi.gov.cy, which also matches its subdomains).
     */
    public static function sanitize_press_inbox_allowed_senders( $value ): string {
        $value = (string) wp_unslash( $value );
        $clean = [];
        foreach ( preg_split( '/[\r\n,;]+/', $value ) as $line ) {
            $line = strtolower( trim( $line ) );
            $line = ltrim( $line, '@' );
            if ( '' === $line ) {
                continue;
            }
            if ( preg_match( '/^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$/', $line ) || preg_match( '/^[a-z0-9.\-]+\.[a-z]{2,}$/', $line ) ) {
                $clean[ $line ] = true;
            }
            if ( count( $clean ) >= 500 ) {
                break;
            }
        }
        return implode( "\n", array_keys( $clean ) );
    }

    public static function sanitize_press_inbox_max_messages( $value ): int {
        return self::clamp_int_option( $value, 1, 100, 15 );
    }

    public static function sanitize_press_inbox_max_age_hours( $value ): int {
        return self::clamp_int_option( $value, 1, 720, 48 );
    }

    public static function sanitize_press_inbox_max_attachment_mb( $value ): int {
        return self::clamp_int_option( $value, 1, 25, 10 );
    }

    public static function sanitize_press_inbox_timeout( $value ): int {
        return self::clamp_int_option( $value, 5, 120, 30 );
    }

    public static function get_press_inbox_enabled(): bool {
        return 1 === (int) get_option( 'presshub_ai_press_inbox_enabled', 0 );
    }

    public static function get_press_inbox_host(): string {
        return self::sanitize_press_inbox_host( get_option( 'presshub_ai_press_inbox_host', '' ) );
    }

    public static function get_press_inbox_port(): int {
        return self::sanitize_press_inbox_port( get_option( 'presshub_ai_press_inbox_port', 993 ) );
    }

    public static function get_press_inbox_encryption(): string {
        return self::sanitize_press_inbox_encryption( get_option( 'presshub_ai_press_inbox_encryption', 'ssl' ) );
    }

    public static function get_press_inbox_verify_ssl(): bool {
        return 1 === (int) get_option( 'presshub_ai_press_inbox_verify_ssl', 1 );
    }

    public static function get_press_inbox_username(): string {
        return (string) get_option( 'presshub_ai_press_inbox_username', '' );
    }

    public static function get_press_inbox_password(): string {
        return (string) get_option( 'presshub_ai_press_inbox_password', '' );
    }

    public static function get_press_inbox_folder(): string {
        return self::sanitize_press_inbox_folder( get_option( 'presshub_ai_press_inbox_folder', 'INBOX' ) );
    }

    public static function get_press_inbox_processed_folder(): string {
        return self::sanitize_press_inbox_processed_folder( get_option( 'presshub_ai_press_inbox_processed_folder', 'Processed' ) );
    }

    /** @return string[] */
    public static function get_press_inbox_allowed_senders(): array {
        $raw = self::sanitize_press_inbox_allowed_senders( get_option( 'presshub_ai_press_inbox_allowed_senders', '' ) );
        return '' === $raw ? [] : explode( "\n", $raw );
    }

    public static function get_press_inbox_max_messages(): int {
        return self::sanitize_press_inbox_max_messages( get_option( 'presshub_ai_press_inbox_max_messages', 15 ) );
    }

    public static function get_press_inbox_max_age_hours(): int {
        return self::sanitize_press_inbox_max_age_hours( get_option( 'presshub_ai_press_inbox_max_age_hours', 48 ) );
    }

    public static function get_press_inbox_max_attachment_mb(): int {
        return self::sanitize_press_inbox_max_attachment_mb( get_option( 'presshub_ai_press_inbox_max_attachment_mb', 10 ) );
    }

    public static function get_press_inbox_timeout(): int {
        return self::sanitize_press_inbox_timeout( get_option( 'presshub_ai_press_inbox_timeout', 30 ) );
    }

    public static function get_press_inbox_extract_attachments(): bool {
        return 1 === (int) get_option( 'presshub_ai_press_inbox_extract_attachments', 1 );
    }

    /* ---------------------------------------------------------------------
     * Social media monitoring (X / TikTok / Facebook)
     *
     * Accounts are News Sources of type social_x / social_tiktok /
     * social_facebook; the
     * social worker scans them and posts what it finds to WordPress.
     * ------------------------------------------------------------------- */

    /**
     * @return array<string, callable>
     */
    public static function get_social_monitor_options_map(): array {
        return [
            'presshub_ai_social_monitor_enabled'                => [ __CLASS__, 'sanitize_boolean' ],
            'presshub_ai_social_monitor_interval_min'           => [ __CLASS__, 'sanitize_social_monitor_interval_min' ],
            'presshub_ai_social_monitor_max_age_hours'          => [ __CLASS__, 'sanitize_social_monitor_max_age_hours' ],
            'presshub_ai_social_monitor_max_posts_per_account'  => [ __CLASS__, 'sanitize_social_monitor_max_posts_per_account' ],
            'presshub_ai_social_monitor_max_posts_per_harvest'  => [ __CLASS__, 'sanitize_social_monitor_max_posts_per_harvest' ],
            'presshub_ai_social_monitor_x_list_url'             => [ __CLASS__, 'sanitize_social_monitor_x_list_url' ],
            'presshub_ai_social_monitor_transcribe_videos'      => [ __CLASS__, 'sanitize_boolean' ],
            'presshub_ai_social_monitor_max_video_seconds'      => [ __CLASS__, 'sanitize_social_monitor_max_video_seconds' ],
            'presshub_ai_social_monitor_max_video_mb'           => [ __CLASS__, 'sanitize_social_monitor_max_video_mb' ],
        ];
    }

    public static function sanitize_social_monitor_interval_min( $value ): int {
        return self::clamp_int_option( $value, 30, 1440, 120 );
    }

    public static function sanitize_social_monitor_max_age_hours( $value ): int {
        return self::clamp_int_option( $value, 1, 168, 24 );
    }

    public static function sanitize_social_monitor_max_posts_per_account( $value ): int {
        return self::clamp_int_option( $value, 1, 50, 10 );
    }

    public static function sanitize_social_monitor_max_posts_per_harvest( $value ): int {
        return self::clamp_int_option( $value, 1, 100, 15 );
    }

    /**
     * Optional private X List (https://x.com/i/lists/123): one page for all X accounts.
     */
    public static function sanitize_social_monitor_x_list_url( $value ): string {
        $value = trim( (string) wp_unslash( $value ) );
        if ( preg_match( '#^https://(?:www\.)?(?:x|twitter)\.com/i/lists/(\d+)#i', $value, $m ) ) {
            return 'https://x.com/i/lists/' . $m[1];
        }
        return '';
    }

    public static function sanitize_social_monitor_max_video_seconds( $value ): int {
        return self::clamp_int_option( $value, 10, 600, 180 );
    }

    public static function sanitize_social_monitor_max_video_mb( $value ): int {
        return self::clamp_int_option( $value, 1, 20, 15 );
    }

    public static function get_social_monitor_enabled(): bool {
        return 1 === (int) get_option( 'presshub_ai_social_monitor_enabled', 0 );
    }

    public static function get_social_monitor_interval_min(): int {
        return self::sanitize_social_monitor_interval_min( get_option( 'presshub_ai_social_monitor_interval_min', 120 ) );
    }

    public static function get_social_monitor_max_age_hours(): int {
        return self::sanitize_social_monitor_max_age_hours( get_option( 'presshub_ai_social_monitor_max_age_hours', 24 ) );
    }

    public static function get_social_monitor_max_posts_per_account(): int {
        return self::sanitize_social_monitor_max_posts_per_account( get_option( 'presshub_ai_social_monitor_max_posts_per_account', 10 ) );
    }

    public static function get_social_monitor_max_posts_per_harvest(): int {
        return self::sanitize_social_monitor_max_posts_per_harvest( get_option( 'presshub_ai_social_monitor_max_posts_per_harvest', 15 ) );
    }

    public static function get_social_monitor_x_list_url(): string {
        return self::sanitize_social_monitor_x_list_url( get_option( 'presshub_ai_social_monitor_x_list_url', '' ) );
    }

    public static function get_social_monitor_transcribe_videos(): bool {
        return 1 === (int) get_option( 'presshub_ai_social_monitor_transcribe_videos', 1 );
    }

    public static function get_social_monitor_max_video_seconds(): int {
        return self::sanitize_social_monitor_max_video_seconds( get_option( 'presshub_ai_social_monitor_max_video_seconds', 180 ) );
    }

    public static function get_social_monitor_max_video_mb(): int {
        return self::sanitize_social_monitor_max_video_mb( get_option( 'presshub_ai_social_monitor_max_video_mb', 15 ) );
    }

    /* ---------------------------------------------------------------------
     * Trending in Cyprus: social roundup posts
     *
     * Every N hours the most engaging recent posts about Cyprus on X,
     * TikTok, Instagram and Facebook are collected (worker + Instagram
     * Graph API) and published as one post in their own category.
     * ------------------------------------------------------------------- */

    const SOCIAL_TRENDING_DEFAULT_KEYWORDS = "Κύπρος\nΚύπρου\nΛευκωσία\nΛεμεσός\nΛάρνακα\nΠάφος\nΑμμόχωστος\nCyprus\nNicosia\nLimassol";
    const SOCIAL_TRENDING_DEFAULT_HASHTAGS = "cyprus\nκύπρος\nlimassol";
    const SOCIAL_TRENDING_DEFAULT_TITLE    = 'Τι συζητά η Κύπρος στα social – {date}';
    const SOCIAL_TRENDING_DEFAULT_CATEGORY = 'Trending στα Social';
    /** Starter list of Cypriot news Pages (each checked to exist on Facebook, 14/11/2026). */
    const SOCIAL_TRENDING_DEFAULT_FACEBOOK_PAGES = "https://www.facebook.com/philenews\nhttps://www.facebook.com/SigmaLive\nhttps://www.facebook.com/Kathimerini.com.cy\nhttps://www.facebook.com/alphanews.live\nhttps://www.facebook.com/omegalivecy\nhttps://www.facebook.com/rik.cybc\nhttps://www.facebook.com/24hcomcy\nhttps://www.facebook.com/cyprus.times\nhttps://www.facebook.com/CyprusMail\nhttps://www.facebook.com/inCYPRUS";
    const SOCIAL_TRENDING_DEFAULT_EXCLUDED = "crypto\nbitcoin\nforex\nairdrop\ncasino\nbetting\nonlyfans\nescort\n#realestate";
    /** Daily go-live times of the trending roundup (site time zone). */
    const SOCIAL_TRENDING_DEFAULT_TIMES = '08:00, 14:00, 22:00';

    /**
     * @return array<string, callable>
     */
    public static function get_social_trending_options_map(): array {
        return [
            'presshub_ai_social_trending_enabled'           => [ __CLASS__, 'sanitize_boolean' ],
            'presshub_ai_social_trending_times'             => [ __CLASS__, 'sanitize_social_trending_times' ],
            'presshub_ai_social_trending_platform_x'        => [ __CLASS__, 'sanitize_boolean' ],
            'presshub_ai_social_trending_platform_tiktok'   => [ __CLASS__, 'sanitize_boolean' ],
            'presshub_ai_social_trending_platform_instagram' => [ __CLASS__, 'sanitize_boolean' ],
            'presshub_ai_social_trending_platform_facebook' => [ __CLASS__, 'sanitize_boolean' ],
            'presshub_ai_social_trending_keywords'          => [ __CLASS__, 'sanitize_social_trending_keywords' ],
            'presshub_ai_social_trending_hashtags'          => [ __CLASS__, 'sanitize_social_trending_hashtags' ],
            'presshub_ai_social_trending_facebook_pages'    => [ __CLASS__, 'sanitize_social_trending_facebook_pages' ],
            'presshub_ai_social_trending_category'          => [ __CLASS__, 'sanitize_social_trending_category' ],
            'presshub_ai_social_trending_post_mode'         => [ __CLASS__, 'sanitize_social_trending_post_mode' ],
            'presshub_ai_social_trending_post_status'       => [ __CLASS__, 'sanitize_social_trending_post_status' ],
            'presshub_ai_social_trending_title'             => [ __CLASS__, 'sanitize_social_trending_title' ],
            'presshub_ai_social_trending_max_items'         => [ __CLASS__, 'sanitize_social_trending_max_items' ],
            'presshub_ai_social_trending_max_per_platform'  => [ __CLASS__, 'sanitize_social_trending_max_per_platform' ],
            'presshub_ai_social_trending_max_age_hours'     => [ __CLASS__, 'sanitize_social_trending_max_age_hours' ],
            'presshub_ai_social_trending_min_engagement'    => [ __CLASS__, 'sanitize_social_trending_min_engagement' ],
            'presshub_ai_social_trending_excluded_words'    => [ __CLASS__, 'sanitize_social_trending_excluded_words' ],
            'presshub_ai_social_trending_briefing_enabled'  => [ __CLASS__, 'sanitize_boolean' ],
            'presshub_ai_social_trending_summary_enabled'   => [ __CLASS__, 'sanitize_boolean' ],
            'presshub_ai_social_trending_briefing_count'    => [ __CLASS__, 'sanitize_social_trending_briefing_count' ],
        ];
    }

    public static function get_social_trending_boolean_options(): array {
        return [
            'presshub_ai_social_trending_enabled',
            'presshub_ai_social_trending_platform_x',
            'presshub_ai_social_trending_platform_tiktok',
            'presshub_ai_social_trending_platform_instagram',
            'presshub_ai_social_trending_platform_facebook',
            'presshub_ai_social_trending_briefing_enabled',
            'presshub_ai_social_trending_summary_enabled',
        ];
    }

    /**
     * Daily go-live times of the trending roundup: comma-separated 24-hour
     * times in the site time zone, normalised, de-duplicated, sorted and capped
     * at 24. Anything unreadable falls back to the default times.
     */
    public static function sanitize_social_trending_times( $value ): string {
        $value  = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
        $value  = trim( (string) wp_unslash( $value ) );
        $tokens = preg_split( '/[\s,;]+/', $value );
        $out    = [];
        foreach ( (array) $tokens as $token ) {
            if ( preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', (string) $token, $m ) ) {
                $out[ sprintf( '%02d:%02d', (int) $m[1], (int) $m[2] ) ] = true;
                if ( count( $out ) >= 24 ) {
                    break;
                }
            }
        }
        if ( ! $out ) {
            return self::SOCIAL_TRENDING_DEFAULT_TIMES;
        }
        $times = array_keys( $out );
        sort( $times );
        return implode( ', ', $times );
    }

    /**
     * A field error for the daily roundup times, or '' when the value is valid.
     * The section Save refuses bad times with this before writing anything (#337).
     */
    public static function trending_times_error( $value ): string {
        $value = is_array( $value ) ? '' : trim( (string) wp_unslash( (string) $value ) );
        if ( '' === $value ) {
            return __( 'Add at least one time, for example 08:00, 14:00, 22:00.', 'presshub-ai-editor' );
        }
        $seen = [];
        foreach ( (array) preg_split( '/[\s,;]+/', $value ) as $token ) {
            if ( '' === $token ) {
                continue;
            }
            if ( ! preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', (string) $token, $m ) ) {
                return sprintf(
                    /* translators: %s: the invalid time typed by the editor */
                    __( '"%s" is not a time like 08:00.', 'presshub-ai-editor' ),
                    $token
                );
            }
            $seen[ sprintf( '%02d:%02d', (int) $m[1], (int) $m[2] ) ] = true;
        }
        if ( count( $seen ) > 24 ) {
            return __( 'Use at most 24 times a day.', 'presshub-ai-editor' );
        }
        return '';
    }

    public static function sanitize_social_trending_max_items( $value ): int {
        return self::clamp_int_option( $value, 3, 50, 15 );
    }

    public static function sanitize_social_trending_max_per_platform( $value ): int {
        return self::clamp_int_option( $value, 1, 20, 5 );
    }

    public static function sanitize_social_trending_max_age_hours( $value ): int {
        return self::clamp_int_option( $value, 1, 72, 24 );
    }

    public static function sanitize_social_trending_min_engagement( $value ): int {
        return self::clamp_int_option( $value, 0, 100000, 20 );
    }

    public static function sanitize_social_trending_briefing_count( $value ): int {
        return self::clamp_int_option( $value, 1, 15, 5 );
    }

    /** One entry per line; trimmed, de-duplicated, at most $max entries of $len characters. */
    private static function sanitize_lines( $value, int $max, int $len ): array {
        $value = is_array( $value ) ? implode( "\n", $value ) : (string) wp_unslash( (string) $value );
        $out   = [];
        foreach ( preg_split( '/[\r\n]+/', $value ) as $line ) {
            $line = trim( wp_strip_all_tags( (string) $line ) );
            $line = function_exists( 'mb_substr' ) ? mb_substr( $line, 0, $len ) : substr( $line, 0, $len );
            $key  = function_exists( 'mb_strtolower' ) ? mb_strtolower( $line ) : strtolower( $line );
            if ( '' !== $line && ! isset( $out[ $key ] ) ) {
                $out[ $key ] = $line;
            }
            if ( count( $out ) >= $max ) {
                break;
            }
        }
        return array_values( $out );
    }

    /** Posts containing one of these words or phrases (whole words, any case) are left out. */
    public static function sanitize_social_trending_excluded_words( $value ): string {
        return implode( "\n", self::sanitize_lines( $value, 100, 60 ) );
    }

    public static function get_social_trending_excluded_words(): array {
        $raw = get_option( 'presshub_ai_social_trending_excluded_words', self::SOCIAL_TRENDING_DEFAULT_EXCLUDED );
        return array_values( array_filter( explode( "\n", self::sanitize_social_trending_excluded_words( $raw ) ) ) );
    }

    public static function sanitize_social_trending_keywords( $value ): string {
        return implode( "\n", self::sanitize_lines( $value, 20, 60 ) );
    }

    /** Instagram hashtags: letters, digits and underscores, without '#'. At most 5 (Graph API allows 30 per week). */
    public static function sanitize_social_trending_hashtags( $value ): string {
        $tags = [];
        foreach ( self::sanitize_lines( $value, 20, 60 ) as $tag ) {
            $tag = ltrim( $tag, '#' );
            $tag = function_exists( 'mb_strtolower' ) ? mb_strtolower( $tag ) : strtolower( $tag );
            if ( preg_match( '/^[\p{L}\p{N}_]{1,60}$/u', $tag ) && ! in_array( $tag, $tags, true ) ) {
                $tags[] = $tag;
            }
            if ( count( $tags ) >= 5 ) {
                break;
            }
        }
        return implode( "\n", $tags );
    }

    /** Facebook Page URLs, normalised to https://www.facebook.com/<page>. */
    public static function sanitize_social_trending_facebook_pages( $value ): string {
        $pages = [];
        foreach ( self::sanitize_lines( $value, 30, 300 ) as $line ) {
            if ( ! preg_match( '#^https?://(?:www\.|m\.|web\.)?facebook\.com/(.+)$#i', $line, $m ) ) {
                continue;
            }
            $path = trim( (string) wp_parse_url( 'https://x/' . $m[1], PHP_URL_PATH ), '/' );
            $query = (string) wp_parse_url( 'https://x/' . $m[1], PHP_URL_QUERY );
            if ( 'profile.php' === $path && preg_match( '/(?:^|&)id=(\d+)/', $query, $q ) ) {
                $url = 'https://www.facebook.com/profile.php?id=' . $q[1];
            } elseif ( preg_match( '#^[A-Za-z0-9.\-]{2,100}$#', $path ) ) {
                $url = 'https://www.facebook.com/' . $path;
            } else {
                continue;
            }
            if ( ! in_array( $url, $pages, true ) ) {
                $pages[] = $url;
            }
        }
        return implode( "\n", $pages );
    }

    public static function sanitize_social_trending_category( $value ): string {
        $value = trim( wp_strip_all_tags( (string) wp_unslash( (string) $value ) ) );
        $value = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 100 ) : substr( $value, 0, 100 );
        return '' !== $value ? $value : self::SOCIAL_TRENDING_DEFAULT_CATEGORY;
    }

    /** daily: one post per day, updated each run; rolling: one post, always updated; each: a new post every run. */
    public static function sanitize_social_trending_post_mode( $value ): string {
        $value = (string) $value;
        return in_array( $value, [ 'daily', 'rolling', 'each' ], true ) ? $value : 'daily';
    }

    public static function sanitize_social_trending_post_status( $value ): string {
        return 'draft' === (string) $value ? 'draft' : 'publish';
    }

    public static function sanitize_social_trending_title( $value ): string {
        $value = trim( wp_strip_all_tags( (string) wp_unslash( (string) $value ) ) );
        $value = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 200 ) : substr( $value, 0, 200 );
        return '' !== $value ? $value : self::SOCIAL_TRENDING_DEFAULT_TITLE;
    }

    public static function get_social_trending_enabled(): bool {
        return 1 === (int) get_option( 'presshub_ai_social_trending_enabled', 0 );
    }

    /**
     * Daily roundup go-live times in the site time zone, as a sorted list of
     * 'HH:MM' strings. Default: 08:00, 14:00, 22:00.
     *
     * @return string[]
     */
    public static function get_social_trending_times(): array {
        $raw = self::sanitize_social_trending_times( get_option( 'presshub_ai_social_trending_times', self::SOCIAL_TRENDING_DEFAULT_TIMES ) );
        return '' === $raw ? [] : explode( ', ', $raw );
    }

    /**
     * Platforms switched on for the roundup.
     *
     * @return string[] Subset of x, tiktok, instagram, facebook.
     */
    public static function get_social_trending_platforms(): array {
        $out = [];
        foreach ( [ 'x', 'tiktok', 'instagram', 'facebook' ] as $p ) {
            if ( 1 === (int) get_option( 'presshub_ai_social_trending_platform_' . $p, 1 ) ) {
                $out[] = $p;
            }
        }
        return $out;
    }

    public static function get_social_trending_keywords(): array {
        $raw = get_option( 'presshub_ai_social_trending_keywords', self::SOCIAL_TRENDING_DEFAULT_KEYWORDS );
        $raw = '' === trim( (string) $raw ) ? self::SOCIAL_TRENDING_DEFAULT_KEYWORDS : $raw;
        return array_values( array_filter( explode( "\n", self::sanitize_social_trending_keywords( $raw ) ) ) );
    }

    public static function get_social_trending_hashtags(): array {
        $raw = get_option( 'presshub_ai_social_trending_hashtags', self::SOCIAL_TRENDING_DEFAULT_HASHTAGS );
        return array_values( array_filter( explode( "\n", self::sanitize_social_trending_hashtags( $raw ) ) ) );
    }

    public static function get_social_trending_facebook_pages(): array {
        // Until the setting is saved, the starter list applies, so Facebook works out of the box.
        return array_values( array_filter( explode( "\n", self::sanitize_social_trending_facebook_pages( get_option( 'presshub_ai_social_trending_facebook_pages', self::SOCIAL_TRENDING_DEFAULT_FACEBOOK_PAGES ) ) ) ) );
    }

    public static function get_social_trending_category(): string {
        return self::sanitize_social_trending_category( get_option( 'presshub_ai_social_trending_category', self::SOCIAL_TRENDING_DEFAULT_CATEGORY ) );
    }

    public static function get_social_trending_post_mode(): string {
        return self::sanitize_social_trending_post_mode( get_option( 'presshub_ai_social_trending_post_mode', 'daily' ) );
    }

    public static function get_social_trending_post_status(): string {
        return self::sanitize_social_trending_post_status( get_option( 'presshub_ai_social_trending_post_status', 'publish' ) );
    }

    public static function get_social_trending_title(): string {
        return self::sanitize_social_trending_title( get_option( 'presshub_ai_social_trending_title', self::SOCIAL_TRENDING_DEFAULT_TITLE ) );
    }

    public static function get_social_trending_max_items(): int {
        return self::sanitize_social_trending_max_items( get_option( 'presshub_ai_social_trending_max_items', 15 ) );
    }

    public static function get_social_trending_max_per_platform(): int {
        return self::sanitize_social_trending_max_per_platform( get_option( 'presshub_ai_social_trending_max_per_platform', 5 ) );
    }

    public static function get_social_trending_max_age_hours(): int {
        return self::sanitize_social_trending_max_age_hours( get_option( 'presshub_ai_social_trending_max_age_hours', 24 ) );
    }

    public static function get_social_trending_min_engagement(): int {
        return self::sanitize_social_trending_min_engagement( get_option( 'presshub_ai_social_trending_min_engagement', 20 ) );
    }

    /** Open each roundup with a short AI summary of what the posts are about (on by default). */
    public static function get_social_trending_summary_enabled(): bool {
        return 1 === (int) get_option( 'presshub_ai_social_trending_summary_enabled', 1 );
    }

    /** Add the top trending posts to each briefing edition (off by default). */
    public static function get_social_trending_briefing_enabled(): bool {
        return 1 === (int) get_option( 'presshub_ai_social_trending_briefing_enabled', 0 );
    }

    /** How many trending posts go into one edition. */
    public static function get_social_trending_briefing_count(): int {
        return self::sanitize_social_trending_briefing_count( get_option( 'presshub_ai_social_trending_briefing_count', 5 ) );
    }

    /**
     * Helper to retrieve the operator-configurable "Raw debug dump: TTS payloads" TTS
     * toggle. Issue #80 — Settings-First: when enabled, every Gemini TTS API
     * call appends a detailed JSON entry (endpoint URL, masked headers,
     * speaker-voice mapping, prompt text, full request body, response
     * metadata) to the protected log folder (tts channel) via the
     * `presshub_ai_tts_payload_log` action. Defaults to false so production
     * log size is preserved.
     *
     * @return bool True when TTS payload debug logging is enabled.
     */
    public static function get_log_tts_payloads(): bool {
        return '1' === (string) get_option( 'presshub_ai_log_tts_payloads', '0' );
    }

    /**
     * Helper to retrieve the operator-configurable "Log AI prompts" toggle.
     *
     * @return bool True when debug prompt logging is enabled.
     */
    public static function get_debug_prompts(): bool {
        return '1' === (string) get_option( 'presshub_ai_debug_prompts', '0' );
    }

    /**
     * Helper to retrieve the maximum number of articles forwarded to the
     * curation LLM (clamped 1–200, default 40). Issue #61 — Settings-First:
     * the authoritative value lives in the WordPress option; this helper is
     * the single read path for all consumers (curator, briefing admin UI,
     * AJAX token-log metadata, and the News Pool Inspector mirror).
     *
     * @return int Configured curation max-articles cap.
     */
    public static function get_curation_max_articles(): int {
        $value = (int) get_option( 'presshub_ai_curation_max_articles', 40 );
        return ( $value >= 1 && $value <= 200 ) ? $value : 40;
    }

    /**
     * Helper to retrieve the per-article character cap inside the curation
     * prompt (clamped 100–400000, default 3000). Issue #61 — Settings-First.
     *
     * @return int Configured curation per-article char cap.
     */
    public static function get_curation_max_chars_per_article(): int {
        $value = (int) get_option( 'presshub_ai_curation_max_chars_per_article', 3000 );
        return ( $value >= 100 && $value <= 400000 ) ? $value : 3000;
    }

    /**
     * Settings-First getter for Briefing Podcast Scriptwriter Maximum Output Tokens.
     * Returns 0 if unset or < 64 (meaning no module override, use provider default).
     */
    public static function get_briefing_podcast_max_tokens(): int {
        $value = (int) get_option( 'presshub_ai_briefing_podcast_max_tokens', 0 );
        return ( $value >= 64 && $value <= 65536 ) ? $value : 0;
    }

    /**
     * Settings-First getter for Briefing Text Story Curator Maximum Output Tokens.
     * Returns 0 if unset or < 64 (meaning no module override, use provider default).
     */
    public static function get_briefing_text_max_tokens(): int {
        $value = (int) get_option( 'presshub_ai_briefing_text_max_tokens', 0 );
        return ( $value >= 64 && $value <= 65536 ) ? $value : 0;
    }

    /**
     * Settings-First getter for AI Co-Author Maximum Source Material Characters.
     * Returns clamped value between 1,000 and 1,000,000. Defaults to 200,000.
     *
     * @return int Clamped character limit.
     */
    public static function get_coauthor_max_source_chars(): int {
        $value = (int) get_option( 'presshub_ai_coauthor_max_source_chars', 200000 );
        return ( $value >= 1000 && $value <= 1000000 ) ? $value : 200000;
    }

    /**
     * Settings-First getter for OpenGraph & Twitter Cards social metadata master toggle.
     * Defaults to true (1).
     *
     * @return bool
     */
    public static function get_social_meta_enabled(): bool {
        $val = get_option( 'presshub_ai_social_meta_enabled', '1' );
        return '1' === (string) $val || true === $val || 1 === $val;
    }

    /**
     * Settings-First getter for social metadata scope (all posts vs PressHub posts only).
     * Defaults to true (1).
     *
     * @return bool
     */
    public static function get_social_meta_all_posts(): bool {
        $val = get_option( 'presshub_ai_social_meta_all_posts', '1' );
        return '1' === (string) $val || true === $val || 1 === $val;
    }

    /**
     * Sanitize AI Co-Author Maximum Source Material Characters.
     * Clamps between 1,000 and 1,000,000 characters. Default 200,000.
     *
     * @param mixed $value Raw input value.
     * @return int Sanitized character limit (1,000 - 1,000,000).
     */
    public static function sanitize_coauthor_max_source_chars( $value ): int {
        $val = (int) $value;
        if ( $val <= 0 ) {
            return 200000;
        }
        return max( 1000, min( 1000000, $val ) );
    }

    /**
     * Issue #65 — Sanitize the operator-configurable title prefix prepended
     * to the generated Text Story post title. Clamps to a 60-character
     * max so a runaway value can't break the post title field; falls back
     * to the documented default "Πρωινή Ενημέρωση:" for empty or non-string
     * input. An explicitly empty string disables the prefix (the curator's
     * headline is then used verbatim).
     *
     * @param mixed $value Raw input value.
     * @return string Sanitized prefix (0–60 chars).
     */
    public static function sanitize_briefing_text_title_prefix( $value ): string {
        if ( ! is_string( $value ) ) {
            return self::default_briefing_text_title_prefix();
        }
        $clean = sanitize_text_field( wp_unslash( $value ) );
        return substr( trim( $clean ), 0, 60 );
    }

    /**
     * Issue #65 — Sanitize the operator-configurable date() format token
     * appended after the title prefix and headline. The token is validated
     * by running it through a sandboxed date() round-trip; anything that
     * produces output containing characters outside the safe ASCII set
     * (letters, digits, common separators) is rejected. Empty input is
     * accepted and disables the date suffix.
     *
     * @param mixed $value Raw input value.
     * @return string Sanitized format token (or empty string).
     */
    public static function sanitize_briefing_text_title_date_format( $value ): string {
        if ( ! is_string( $value ) ) {
            return self::default_briefing_text_title_date_format();
        }
        $clean = trim( (string) wp_unslash( $value ) );
        if ( '' === $clean ) {
            return '';
        }
        // Accept only printable ASCII letters, digits, and the standard
        // date() separators. This rejects PHP format injection / control
        // characters without trying to enumerate every legal token.
        if ( ! preg_match( '/^[A-Za-z0-9\/\-\.\s,:_]+$/', $clean ) ) {
            return self::default_briefing_text_title_date_format();
        }
        // Round-trip through date() to ensure PHP accepts it. We use the
        // current timestamp and a known-safe timezone-independent check.
        $sample = @date( $clean ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
        if ( false === $sample || '' === $sample ) {
            return self::default_briefing_text_title_date_format();
        }
        // Cap at 30 characters so a malicious operator can't blow up the title.
        return substr( $clean, 0, 30 );
    }

    /**
     * Issue #65 — Default title prefix ("Πρωινή Ενημέρωση:"). Used as the
     * fallback when the option is unset or contains invalid input.
     */
    public static function default_briefing_text_title_prefix(): string {
        return 'Πρωινή Ενημέρωση:';
    }

    /**
     * Issue #65 — Default date() format token ("d/m/Y"). Used as the
     * fallback when the option is unset or contains invalid input.
     */
    public static function default_briefing_text_title_date_format(): string {
        return 'd/m/Y';
    }

    /**
     * Issue #65 — Helper to retrieve the operator-configurable title prefix
     * prepended to the generated Text Story post title. Always returns a
     * sanitized string in [0, 60] characters; falls back to the documented
     * default "Πρωινή Ενημέρωση:" when the option is missing or invalid.
     *
     * @return string Configured title prefix.
     */
    public static function get_briefing_text_title_prefix(): string {
        $value = get_option( 'presshub_ai_briefing_text_title_prefix', null );
        if ( null === $value ) {
            return self::default_briefing_text_title_prefix();
        }
        return self::sanitize_briefing_text_title_prefix( $value );
    }

    /**
     * Issue #65 — Helper to retrieve the operator-configurable date()
     * format token appended after the title prefix and headline. Returns
     * a sanitized token (or empty string to disable). Falls back to the
     * documented default "d/m/Y" when the option is missing or invalid.
     *
     * @return string Configured date format token.
     */
    public static function get_briefing_text_title_date_format(): string {
        $value = get_option( 'presshub_ai_briefing_text_title_date_format', null );
        if ( null === $value ) {
            return self::default_briefing_text_title_date_format();
        }
        return self::sanitize_briefing_text_title_date_format( $value );
    }

    public static function default_briefing_noon_text_title_prefix(): string {
        return 'Μεσημβρινή Ενημέρωση:';
    }

    public static function sanitize_briefing_noon_text_title_prefix( $value ): string {
        if ( ! is_string( $value ) ) {
            return self::default_briefing_noon_text_title_prefix();
        }
        $clean = sanitize_text_field( wp_unslash( $value ) );
        if ( '' === trim( $clean ) ) {
            return self::default_briefing_noon_text_title_prefix();
        }
        return mb_substr( trim( $clean ), 0, 60, 'UTF-8' );
    }

    public static function get_briefing_noon_text_title_prefix(): string {
        $value = get_option( 'presshub_ai_briefing_noon_text_title_prefix', null );
        if ( null === $value ) {
            return self::default_briefing_noon_text_title_prefix();
        }
        return self::sanitize_briefing_noon_text_title_prefix( $value );
    }

    public static function default_briefing_podcast_title_prefix(): string {
        return 'Πρωινό Podcast Ενημέρωσης - ';
    }

    public static function sanitize_briefing_podcast_title_prefix( $value ): string {
        if ( ! is_string( $value ) ) {
            return self::default_briefing_podcast_title_prefix();
        }
        $clean = sanitize_text_field( wp_unslash( $value ) );
        if ( '' === trim( $clean ) ) {
            return self::default_briefing_podcast_title_prefix();
        }
        $raw = wp_unslash( $value );
        if ( substr( $raw, -1 ) === ' ' && substr( $clean, -1 ) !== ' ' ) {
            $clean .= ' ';
        }
        return mb_substr( $clean, 0, 60, 'UTF-8' );
    }

    public static function get_briefing_podcast_title_prefix(): string {
        // #309 (E1): the old morning name was copied here by the settings clean-up.
        $value = get_option( 'presshub_ai_briefing_podcast_title_prefix', null );
        if ( null === $value ) {
            return self::default_briefing_podcast_title_prefix();
        }
        return self::sanitize_briefing_podcast_title_prefix( $value );
    }

    public static function get_briefing_morning_podcast_title_prefix(): string {
        return self::get_briefing_podcast_title_prefix();
    }

    public static function default_briefing_noon_podcast_title_prefix(): string {
        return 'Μεσημβρινό Podcast Ενημέρωσης - ';
    }

    public static function sanitize_briefing_noon_podcast_title_prefix( $value ): string {
        if ( ! is_string( $value ) ) {
            return self::default_briefing_noon_podcast_title_prefix();
        }
        $clean = sanitize_text_field( wp_unslash( $value ) );
        if ( '' === trim( $clean ) ) {
            return self::default_briefing_noon_podcast_title_prefix();
        }
        $raw = wp_unslash( $value );
        if ( substr( $raw, -1 ) === ' ' && substr( $clean, -1 ) !== ' ' ) {
            $clean .= ' ';
        }
        return mb_substr( $clean, 0, 60, 'UTF-8' );
    }

    public static function get_briefing_noon_podcast_title_prefix(): string {
        $value = get_option( 'presshub_ai_briefing_noon_podcast_title_prefix', null );
        if ( null === $value ) {
            return self::default_briefing_noon_podcast_title_prefix();
        }
        return self::sanitize_briefing_noon_podcast_title_prefix( $value );
    }

    private static function sanitize_time_format( $value, $default = '06:30' ): string {
        $value = trim( (string) wp_unslash( $value ) );
        if ( preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', $value, $matches ) ) {
            return sprintf( '%02d:%02d', (int) $matches[1], (int) $matches[2] );
        }
        return $default;
    }

    public static function sanitize_preset_slug( $value ): string {
        $value = self::sanitize_slug( $value );
        return substr( $value, 0, 50 );
    }

    public static function sanitize_briefing_duration( $value ): string {
        $clean = strtolower( trim( (string) wp_unslash( $value ) ) );
        if ( in_array( $clean, [ '3_min', '5_min', '10_min' ], true ) ) {
            return $clean;
        }
        return self::default_briefing_target_duration();
    }

    public static function sanitize_briefing_host_female( $value ): string {
        $clean = self::sanitize_text( $value );
        return '' !== $clean ? substr( $clean, 0, 50 ) : self::default_briefing_host_female();
    }

    public static function sanitize_briefing_host_male( $value ): string {
        $clean = self::sanitize_text( $value );
        return '' !== $clean ? substr( $clean, 0, 50 ) : self::default_briefing_host_male();
    }

    public static function sanitize_briefing_host_count( $value ): int {
        $val = (int) $value;
        if ( $val < 1 ) {
            return 1;
        }
        if ( $val > 3 ) {
            return 3;
        }
        return $val;
    }

    public static function sanitize_briefing_host_tertiary( $value ): string {
        $clean = self::sanitize_text( $value );
        return '' !== $clean ? substr( $clean, 0, 50 ) : 'Κώστας';
    }

    public static function sanitize_voice_tertiary( $value ): string {
        // Issue #89 — allow-list is now derived from the bundled
        // voice-catalog manifest (see voice_catalog_allow_list()) so the
        // sanitizer stays in sync with shipped voices without duplicating
        // the canonical name list in PHP.
        $value  = trim( (string) wp_unslash( $value ) );
        $allowed = self::voice_catalog_allow_list();
        return in_array( $value, $allowed, true ) ? $value : 'Puck';
    }

    public static function sanitize_briefing_audio_split_by_topic( $value ): int {
        return ! empty( $value ) ? 1 : 0;
    }

    public static function sanitize_briefing_audio_transition_sfx( $value ): string {
        $clean = is_string( $value ) ? sanitize_text_field( trim( wp_unslash( $value ) ) ) : 'silence';
        $valid = [ 'silence' ];
        
        $audio_dir = plugin_dir_path( dirname( __FILE__ ) ) . 'assets/audio/';
        if ( is_dir( $audio_dir ) ) {
            // Scan for both WAV and MP3
            $files = array_merge( (array) glob( $audio_dir . '*.wav' ), (array) glob( $audio_dir . '*.mp3' ) );
            if ( $files ) {
                foreach ( $files as $file ) {
                    $valid[] = basename( $file ); // keep extension for exact matching later
                }
            }
        }
        
        return in_array( $clean, $valid, true ) ? $clean : 'silence';
    }

    public static function sanitize_briefing_tts_model( $value ): string {
        $clean = self::sanitize_text( $value );
        return '' !== $clean ? substr( $clean, 0, 100 ) : '';
    }

    public static function sanitize_briefing_tts_timeout( $value ): int {
        $val = (int) $value;
        if ( $val < 60 ) {
            return 60;
        }
        if ( $val > 900 ) {
            return 900;
        }
        return $val;
    }

    public static function sanitize_voice_female( $value ): string {
        // Issue #89 — allow-list is derived from the bundled voice-catalog manifest.
        $value  = trim( (string) wp_unslash( $value ) );
        $allowed = self::voice_catalog_allow_list();
        return in_array( $value, $allowed, true ) ? $value : self::default_briefing_voice_female();
    }

    public static function sanitize_voice_male( $value ): string {
        // Issue #89 — allow-list is derived from the bundled voice-catalog manifest.
        $value = trim( (string) wp_unslash( $value ) );
        $allowed = self::voice_catalog_allow_list();
        return in_array( $value, $allowed, true ) ? $value : self::default_briefing_voice_male();
    }

    public static function sanitize_voice_speed( $value ): float {
        $value = wp_unslash( $value );
        if ( ! is_numeric( $value ) ) {
            return 1.0;
        }
        $speed = (float) $value;
        return round( max( 0.85, min( 1.25, $speed ) ), 2 );
    }

    public static function sanitize_voice_pitch( $value ): float {
        $value = wp_unslash( $value );
        if ( ! is_numeric( $value ) ) {
            return 0.0;
        }
        $pitch = (float) $value;
        return round( max( -4.0, min( 4.0, $pitch ) ), 1 );
    }

    public static function sanitize_briefing_tts_style( $value ): string {
        $allowed = [
            'formal',
            'natural',
            'cheerful',
            'storyteller',
            'calm',
            'dramatic',
            'poetic',
            'epic',
            'whisper',
            'energetic',
            'custom',
        ];
        $value = strtolower( trim( (string) wp_unslash( $value ) ) );
        return in_array( $value, $allowed, true ) ? $value : self::default_briefing_tts_style();
    }

    public static function sanitize_briefing_tts_custom_style( $value ): string {
        $value = wp_unslash( $value );
        if ( ! is_string( $value ) ) {
            return '';
        }
        return substr( trim( $value ), 0, 2000 );
    }

    public static function sanitize_briefing_tts_payload_mode( $value ): string {
        $allowed = [ 'structured', 'hybrid_instruction', 'legacy' ];
        $value   = strtolower( trim( (string) wp_unslash( $value ) ) );
        return in_array( $value, $allowed, true ) ? $value : self::default_briefing_tts_payload_mode();
    }

    public static function sanitize_briefing_tts_system_instruction( $value ): string {
        $value = wp_unslash( $value );
        if ( ! is_string( $value ) ) {
            return self::default_briefing_tts_system_instruction();
        }
        $trimmed = trim( $value );
        return '' === $trimmed ? self::default_briefing_tts_system_instruction() : substr( $trimmed, 0, 5000 );
    }

    public static function sanitize_briefing_status( $value ): string {
        $allowed = [ 'pending', 'publish', 'draft' ];
        $value = strtolower( trim( (string) wp_unslash( $value ) ) );
        return in_array( $value, $allowed, true ) ? $value : 'pending';
    }

    public static function sanitize_category_id( $value ): int {
        $n = (int) wp_unslash( $value );
        return max( 0, $n );
    }

    /**
     * Longest curator or podcast prompt a save keeps, in characters (2.105.2).
     * Until 2.105.1 the sanitizer cut at 10,000 bytes, about 5,700 Greek
     * characters, so long Greek prompts lost their end on every save.
     */
    const BRIEFING_PROMPT_MAX_CHARS = 50000;

    /** #533: longest reader-facing AI-assistance note template kept on save. */
    const RESEARCH_AI_NOTE_TEMPLATE_MAX_CHARS = 2000;
    const RESEARCH_CORRECTION_NOTICE_TEMPLATE_MAX_CHARS = 500;
    const RESEARCH_UPDATE_NOTICE_TEMPLATE_MAX_CHARS = 500;

    /** Options saved through sanitize_briefing_prompt(). */
    public static function briefing_prompt_options(): array {
        $options = [ 'presshub_ai_briefing_text_prompt' ];
        foreach ( [ 'default_greek_chat', 'bbc_broadcasting_standards', 'conversational_news_reporting' ] as $style_key ) {
            foreach ( [ 1, 2, 3 ] as $host_count ) {
                $options[] = 'presshub_ai_briefing_podcast_prompt_' . $host_count . '_' . $style_key;
            }
        }
        return $options;
    }

    public static function prompt_length( string $text ): int {
        return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
    }

    /**
     * Field errors for posted prompts longer than BRIEFING_PROMPT_MAX_CHARS.
     * The section save refuses them before writing anything, so a prompt is
     * never stored shortened.
     *
     * @param array<string,mixed> $post Posted fields.
     * @return array<string,string> option => message
     */
    public static function briefing_prompt_length_errors( array $post ): array {
        $errors = [];
        foreach ( self::briefing_prompt_options() as $option ) {
            if ( ! isset( $post[ $option ] ) || ! is_string( $post[ $option ] ) ) {
                continue;
            }
            $length = self::prompt_length( trim( (string) wp_unslash( $post[ $option ] ) ) );
            if ( $length > self::BRIEFING_PROMPT_MAX_CHARS ) {
                $errors[ $option ] = sprintf(
                    /* translators: 1: characters in the prompt, 2: the limit */
                    __( 'This prompt has %1$s characters; the limit is %2$s. Shorten it and save again.', 'presshub-ai-editor' ),
                    number_format_i18n( $length ),
                    number_format_i18n( self::BRIEFING_PROMPT_MAX_CHARS )
                );
            }
        }
        return $errors;
    }

    public static function sanitize_briefing_prompt( $value ): string {
        $value = wp_unslash( $value );
        if ( ! is_string( $value ) ) {
            return '';
        }
        $value  = trim( $value );
        $length = self::prompt_length( $value );
        if ( $length <= self::BRIEFING_PROMPT_MAX_CHARS ) {
            return $value;
        }
        // Only reached by a save path that skips briefing_prompt_length_errors()
        // (options.php). Cut on a character, never inside one, and say so.
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Briefing prompt shortened to the character limit on save', [
                'chars' => $length,
                'limit' => self::BRIEFING_PROMPT_MAX_CHARS,
            ] );
        }
        return function_exists( 'mb_substr' )
            ? mb_substr( $value, 0, self::BRIEFING_PROMPT_MAX_CHARS, 'UTF-8' )
            : substr( $value, 0, self::BRIEFING_PROMPT_MAX_CHARS );
    }

    /** Pronunciation list for the voice (2.89.0), see PressHub_AI_TTS_Pronunciations::sanitize(). */
    public static function sanitize_tts_pronunciations( $value ): string {
        if ( ! class_exists( 'PressHub_AI_TTS_Pronunciations' ) ) {
            require_once __DIR__ . '/class-tts-pronunciations.php';
        }
        return PressHub_AI_TTS_Pronunciations::sanitize( $value );
    }

    public static function sanitize_briefing_tts_turn_pause_ms( $value ): int {
        $val = is_numeric( $value ) ? (int) $value : self::default_briefing_tts_turn_pause_ms();
        return max( 0, min( 2000, $val ) );
    }

    public static function sanitize_briefing_tts_topic_pause_ms( $value ): int {
        $val = is_numeric( $value ) ? (int) $value : self::default_briefing_tts_topic_pause_ms();
        return max( 0, min( 5000, $val ) );
    }

    public static function sanitize_briefing_tts_request_delay_ms( $value ): int {
        $val = is_numeric( $value ) ? (int) $value : self::default_briefing_tts_request_delay_ms();
        return max( 0, min( 5000, $val ) );
    }

    public static function sanitize_briefing_tts_request_mode( $value ): string {
        $value = is_string( $value ) ? trim( $value ) : '';
        return in_array( $value, self::TTS_REQUEST_MODES, true ) ? $value : self::TTS_REQUEST_MODE_DEFAULT;
    }

    public static function sanitize_briefing_tts_request_max_chars( $value ): int {
        $val = is_numeric( $value ) ? (int) $value : self::TTS_REQUEST_MAX_CHARS_DEFAULT;
        return max( self::TTS_REQUEST_MAX_CHARS_MIN, min( self::TTS_REQUEST_MAX_CHARS_MAX, $val ) );
    }

    public static function sanitize_briefing_tts_max_retries( $value ): int {
        $val = is_numeric( $value ) ? (int) $value : self::default_briefing_tts_max_retries();
        return max( 0, min( 5, $val ) );
    }

    public static function sanitize_briefing_tts_retry_backoff_ms( $value ): int {
        $val = is_numeric( $value ) ? (int) $value : self::default_briefing_tts_retry_backoff_ms();
        return max( 500, min( 15000, $val ) );
    }

    public static function sanitize_briefing_tts_requests_per_minute( $value ): int {
        $val = is_numeric( $value ) ? (int) $value : self::default_briefing_tts_requests_per_minute();
        return max( 0, min( 600, $val ) );
    }

    public static function sanitize_briefing_tts_max_retry_wait_ms( $value ): int {
        $val = is_numeric( $value ) ? (int) $value : self::default_briefing_tts_max_retry_wait_ms();
        return max( 1000, min( 120000, $val ) );
    }

    public static function sanitize_briefing_tts_cron_retry_delay_min( $value ): int {
        $val = is_numeric( $value ) ? (int) $value : self::default_briefing_tts_cron_retry_delay_min();
        return max( 0, min( 120, $val ) );
    }

    public static function sanitize_provider_id( $value ): string {
        return sanitize_text_field( trim( (string) wp_unslash( $value ) ) );
    }

    public static function sanitize_model_string( $value ): string {
        $clean = sanitize_text_field( trim( (string) wp_unslash( $value ) ) );
        return preg_replace( '#^models/#', '', $clean );
    }


    // ------------------------------------------------------------------
    // Private helpers (P5 + P6).
    // ------------------------------------------------------------------

    /**
     * Shared secret sanitizer: strips tags/newlines, caps length, and —
     * critically — preserves the saved value when the post is empty or is
     * the masked placeholder (so re-saving the form never wipes a key the
     * admin didn't touch).
     *
     * Secrets are persisted with autoload disabled (update_option 3rd arg)
     * so they are only fetched from the DB on demand instead of riding
     * along on every request. The Settings API's own update_option call
     * afterwards keeps the existing autoload value, so the flag sticks.
     */
    private static function sanitize_secret( $value, $option_name ) {
        if ( ! empty( self::$sanitizing_secrets[ $option_name ] ) ) {
            return $value;
        }

        self::$sanitizing_secrets[ $option_name ] = true;

        try {
            $value = wp_unslash( $value );
            if ( ! is_string( $value ) ) {
                $value = '';
            }
            $value    = trim( $value );
            $existing = (string) get_option( $option_name, '' );

            if ( '' === $value || false !== strpos( $value, '••••' ) ) {
                $final = $existing;
            } else {
                $value = wp_strip_all_tags( $value );
                $value = preg_replace( '/[\r\n\t]+/', ' ', $value );
                $value = trim( $value );
                if ( strlen( $value ) > 512 ) {
                    $value = substr( $value, 0, 512 );
                }
                $final = $value;
            }

            update_option( $option_name, $final, false );

            return $final;
        } finally {
            unset( self::$sanitizing_secrets[ $option_name ] );
        }
    }

    /**
     * Generic text sanitizer: unslash, strip tags, collapse newlines/tabs,
     * trim. Mirrors sanitize_text_field for the stub environment.
     */
    private static function sanitize_text( $value ) {
        $value = wp_unslash( $value );
        if ( ! is_string( $value ) ) {
            return '';
        }
        $value = sanitize_text_field( $value );
        $value = wp_strip_all_tags( $value );
        $value = preg_replace( '/[\r\n\t]+/', ' ', $value );
        return trim( $value );
    }

    /**
     * Slug-like sanitizer (lowercase alphanumerics, dashes, underscores).
     */
    private static function sanitize_slug( $value ) {
        $value = wp_unslash( $value );
        $value = wp_strip_all_tags( (string) $value );
        $value = strtolower( trim( $value ) );
        $value = preg_replace( '/[^a-z0-9\-_]/', '', $value );
        return substr( $value, 0, 100 );
    }


    // ------------------------------------------------------------------
    // Default delegators used by sanitize_* fallbacks.
    //
    // These delegate to PressHub_AI_Provider_Defaults (the single
    // source of truth — class-provider-defaults.php) so that the
    // storage class never diverges from the facade's return values.
    // (The per-provider sanitizers went with their options in #309 E1;
    // provider tuning is sanitized by PressHub_AI_Provider_Store.)
    //
    // The "briefing" defaults (host names, harvest time, voice,
    // style, etc.) live on PressHub_AI_Settings itself for now;
    // when the migration module is filled in (T4), these forwarders
    // become PressHub_AI_Settings_Migration::default_*() or move
    // directly onto that class.
    // ------------------------------------------------------------------

    public static function default_model( string $provider = 'openai' ): string {
        return PressHub_AI_Provider_Defaults::default_model( $provider );
    }

    public static function default_temperature(): float {
        return PressHub_AI_Provider_Defaults::default_temperature();
    }

    public static function get_briefing_schedule_enabled(): int {
        return (int) get_option( 'presshub_ai_briefing_schedule_enabled', 1 );
    }

    public static function default_briefing_harvest_time(): string {
        return '06:30';
    }

    public static function default_briefing_generation_time(): string {
        return '07:15';
    }

    public static function get_briefing_harvest_time(): string {
        $value = get_option( 'presshub_ai_briefing_harvest_time', self::default_briefing_harvest_time() );
        return self::sanitize_harvest_time( $value );
    }

    public static function default_briefing_noon_schedule_enabled(): int {
        return 1;
    }

    public static function get_briefing_noon_schedule_enabled(): int {
        return (int) get_option( 'presshub_ai_briefing_noon_schedule_enabled', 1 );
    }

    public static function is_briefing_noon_schedule_enabled(): bool {
        return (bool) self::get_briefing_noon_schedule_enabled();
    }

    public static function default_briefing_noon_harvest_time(): string {
        return '12:00';
    }

    public static function get_briefing_noon_harvest_time(): string {
        $value = get_option( 'presshub_ai_briefing_noon_harvest_time', self::default_briefing_noon_harvest_time() );
        return self::sanitize_briefing_noon_harvest_time( $value );
    }

    public static function default_briefing_noon_generation_time(): string {
        return '12:45';
    }

    public static function get_briefing_noon_generation_time(): string {
        $value = get_option( 'presshub_ai_briefing_noon_generation_time', self::default_briefing_noon_generation_time() );
        return self::sanitize_briefing_noon_generation_time( $value );
    }

    public static function sanitize_briefing_featured_image_ids( $value ): string {
        if ( is_array( $value ) ) {
            $ids = array_map( 'intval', $value );
        } else {
            $parts = explode( ',', (string) $value );
            $ids = array_map( 'intval', array_map( 'trim', $parts ) );
        }
        $valid = array_filter( $ids, function( $id ) {
            return $id > 0;
        } );
        $unique = array_values( array_unique( $valid ) );
        return implode( ',', $unique );
    }

    /**
     * Helper to parse string or array of IDs into array of unique positive integers.
     *
     * @param mixed $val Value to parse.
     * @return int[]
     */
    private static function parse_ids_to_array( $val ): array {
        if ( is_array( $val ) ) {
            $parts = $val;
        } else {
            $parts = explode( ',', (string) $val );
        }
        $ids = [];
        foreach ( $parts as $p ) {
            $id = (int) trim( (string) $p );
            if ( $id > 0 ) {
                $ids[] = $id;
            }
        }
        return array_values( array_unique( $ids ) );
    }

    public static function get_briefing_featured_image_ids_morning(): array {
        $val = (string) get_option( 'presshub_ai_briefing_featured_image_ids_morning', '' );
        // #309 (E1): the old single pool was copied here by the settings clean-up.
        return self::parse_ids_to_array( $val );
    }

    public static function get_briefing_featured_image_ids_noon(): array {
        $val = (string) get_option( 'presshub_ai_briefing_featured_image_ids_noon', '' );
        return self::parse_ids_to_array( $val );
    }

    public static function get_briefing_featured_image_ids( string $edition = '' ): array {
        if ( 'noon' === $edition ) {
            $noon_ids = self::get_briefing_featured_image_ids_noon();
            if ( ! empty( $noon_ids ) ) {
                return $noon_ids;
            }
            return self::get_briefing_featured_image_ids_morning();
        }

        return self::get_briefing_featured_image_ids_morning();
    }

    /**
     * Retrieve array of featured image (thumbnail) IDs already assigned to briefing or podcast
     * posts for the specified date, optionally excluding a specific post ID (e.g. the post currently being saved).
     *
     * Used for same-day featured image collision avoidance across morning/noon text briefings and podcasts.
     *
     * @param string $date            Briefing date (YYYY-MM-DD).
     * @param int    $exclude_post_id Optional post ID to exclude from consideration. Default 0.
     * @return int[] Unique array of thumbnail attachment IDs already in use on that date.
     */
    public static function get_used_briefing_thumbnail_ids_for_date( string $date, int $exclude_post_id = 0 ): array {
        $used_ids        = [];
        $exclude_post_id = (int) $exclude_post_id;

        // 1. Check unit test stubs / globals ($GLOBALS['WP_TEST_POSTS'] and $GLOBALS['POST_META_STORE'])
        if ( ! empty( $GLOBALS['WP_TEST_POSTS'] ) && is_array( $GLOBALS['WP_TEST_POSTS'] ) ) {
            foreach ( $GLOBALS['WP_TEST_POSTS'] as $key => $post_item ) {
                $pid     = 0;
                $p_date  = '';
                $p_thumb = 0;

                if ( is_object( $post_item ) ) {
                    $pid     = (int) ( $post_item->ID ?? $key );
                    $p_date  = (string) ( $post_item->_presshub_briefing_date ?? ( $post_item->meta['_presshub_briefing_date'] ?? '' ) );
                    $p_thumb = (int) ( $post_item->_thumbnail_id ?? ( $post_item->thumbnail_id ?? 0 ) );
                } elseif ( is_array( $post_item ) ) {
                    $pid     = (int) ( $post_item['ID'] ?? $key );
                    $p_date  = (string) ( $post_item['_presshub_briefing_date'] ?? ( $post_item['meta']['_presshub_briefing_date'] ?? '' ) );
                    $p_thumb = (int) ( $post_item['_thumbnail_id'] ?? ( $post_item['meta']['_thumbnail_id'] ?? ( $post_item['thumbnail_id'] ?? 0 ) ) );
                } else {
                    $pid = (int) $post_item;
                }

                if ( $pid <= 0 || ( $exclude_post_id > 0 && $pid === $exclude_post_id ) ) {
                    continue;
                }

                if ( empty( $p_date ) && function_exists( 'get_post_meta' ) ) {
                    $p_date = (string) get_post_meta( $pid, '_presshub_briefing_date', true );
                }

                if ( $p_date === $date ) {
                    if ( 0 === $p_thumb && function_exists( 'get_post_thumbnail_id' ) ) {
                        $p_thumb = (int) get_post_thumbnail_id( $pid );
                    }
                    if ( 0 === $p_thumb && ! empty( $GLOBALS['POST_THUMBNAILS'][ $pid ] ) ) {
                        $p_thumb = (int) $GLOBALS['POST_THUMBNAILS'][ $pid ];
                    }
                    if ( 0 === $p_thumb && function_exists( 'get_post_meta' ) ) {
                        $p_thumb = (int) get_post_meta( $pid, '_thumbnail_id', true );
                    }
                    if ( $p_thumb > 0 ) {
                        $used_ids[] = $p_thumb;
                    }
                }
            }
        }

        if ( ! empty( $GLOBALS['POST_META_STORE'] ) && is_array( $GLOBALS['POST_META_STORE'] ) ) {
            foreach ( $GLOBALS['POST_META_STORE'] as $pid => $metas ) {
                $pid = (int) $pid;
                if ( $pid <= 0 || ( $exclude_post_id > 0 && $pid === $exclude_post_id ) ) {
                    continue;
                }
                if ( isset( $metas['_presshub_briefing_date'] ) && (string) $metas['_presshub_briefing_date'] === $date ) {
                    $thumb_id = 0;
                    if ( function_exists( 'get_post_thumbnail_id' ) ) {
                        $thumb_id = (int) get_post_thumbnail_id( $pid );
                    }
                    if ( 0 === $thumb_id && ! empty( $GLOBALS['POST_THUMBNAILS'][ $pid ] ) ) {
                        $thumb_id = (int) $GLOBALS['POST_THUMBNAILS'][ $pid ];
                    }
                    if ( 0 === $thumb_id && ! empty( $metas['_thumbnail_id'] ) ) {
                        $thumb_id = (int) $metas['_thumbnail_id'];
                    }
                    if ( $thumb_id > 0 ) {
                        $used_ids[] = $thumb_id;
                    }
                }
            }
        }

        // 2. Query live WordPress posts via get_posts
        if ( function_exists( 'get_posts' ) ) {
            $found_posts = get_posts( [
                'post_type'      => 'post',
                'post_status'    => [ 'publish', 'draft', 'future', 'pending', 'private' ],
                'posts_per_page' => 50,
                'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded lookup for one day's briefing posts.
                    [
                        'key'     => '_presshub_briefing_date',
                        'value'   => $date,
                        'compare' => '=',
                    ],
                ],
            ] );

            if ( ! empty( $found_posts ) && is_array( $found_posts ) ) {
                foreach ( $found_posts as $p ) {
                    $pid = is_object( $p ) ? (int) $p->ID : (int) $p;
                    if ( $pid <= 0 || ( $exclude_post_id > 0 && $pid === $exclude_post_id ) ) {
                        continue;
                    }
                    $thumb_id = 0;
                    if ( function_exists( 'get_post_thumbnail_id' ) ) {
                        $thumb_id = (int) get_post_thumbnail_id( $pid );
                    }
                    if ( 0 === $thumb_id && ! empty( $GLOBALS['POST_THUMBNAILS'][ $pid ] ) ) {
                        $thumb_id = (int) $GLOBALS['POST_THUMBNAILS'][ $pid ];
                    }
                    if ( 0 === $thumb_id && function_exists( 'get_post_meta' ) ) {
                        $thumb_id = (int) get_post_meta( $pid, '_thumbnail_id', true );
                    }
                    if ( $thumb_id > 0 ) {
                        $used_ids[] = $thumb_id;
                    }
                }
            }
        }

        return array_values( array_unique( array_filter( array_map( 'intval', $used_ids ), function ( $id ) {
            return $id > 0;
        } ) ) );
    }

    public static function get_random_briefing_featured_image_id( string $edition = 'morning', array $exclude_ids = [] ): int {
        $pool = self::get_briefing_featured_image_ids( $edition );
        if ( empty( $pool ) ) {
            return 0;
        }

        if ( ! empty( $exclude_ids ) ) {
            $available = array_values( array_diff( $pool, array_map( 'intval', $exclude_ids ) ) );
            if ( ! empty( $available ) ) {
                $pool = $available;
            }
        }

        $idx = array_rand( $pool );
        return (int) $pool[ $idx ];
    }

    public static function default_briefing_featured_image_source(): string {
        return 'pool';
    }

    public static function sanitize_briefing_featured_image_source( $value ): string {
        $val = trim( (string) $value );
        return in_array( $val, [ 'pool', 'auto_generate' ], true ) ? $val : self::default_briefing_featured_image_source();
    }

    public static function sanitize_briefing_podcast_featured_image_source( $value ): string {
        return self::sanitize_briefing_featured_image_source( $value );
    }

    public static function get_briefing_featured_image_source(): string {
        return (string) get_option( 'presshub_ai_briefing_featured_image_source', self::default_briefing_featured_image_source() );
    }

    public static function get_briefing_podcast_featured_image_source(): string {
        return (string) get_option( 'presshub_ai_briefing_podcast_featured_image_source', self::default_briefing_featured_image_source() );
    }

    /** Featured Image Studio template for automatic briefing images: Editorial photo. */
    public static function default_briefing_image_template(): string {
        return 'editorial_photo';
    }

    /** A template id that exists (built-in or saved); anything else is the default. */
    public static function sanitize_briefing_image_template( $value ): string {
        $id = sanitize_key( (string) $value );
        if ( '' === $id ) {
            return self::default_briefing_image_template();
        }
        if ( ! class_exists( 'PressHub_AI_Image_Prompt_Templates' ) ) {
            require_once __DIR__ . '/class-image-prompt-templates.php';
        }
        return null !== PressHub_AI_Image_Prompt_Templates::get( $id ) ? $id : self::default_briefing_image_template();
    }

    public static function sanitize_briefing_podcast_image_template( $value ): string {
        return self::sanitize_briefing_image_template( $value );
    }

    /**
     * Trending in Cyprus template: Editorial cartoon. The roundup is drawn from
     * unverified social posts, so an illustration is not mistaken for a news photo.
     */
    public static function default_social_trending_image_template(): string {
        return 'editorial_cartoon';
    }

    public static function sanitize_social_trending_image_template( $value ): string {
        $id = sanitize_key( (string) $value );
        if ( '' === $id ) {
            return self::default_social_trending_image_template();
        }
        if ( ! class_exists( 'PressHub_AI_Image_Prompt_Templates' ) ) {
            require_once __DIR__ . '/class-image-prompt-templates.php';
        }
        return null !== PressHub_AI_Image_Prompt_Templates::get( $id ) ? $id : self::default_social_trending_image_template();
    }

    /**
     * Daily light story template (2.100.0): Editorial illustration, so a feel-good story
     * gets a bright picture that is not taken for a news photo.
     */
    public static function default_light_story_image_template(): string {
        return 'editorial_illustration';
    }

    public static function sanitize_light_story_image_template( $value ): string {
        $id = sanitize_key( (string) $value );
        if ( '' === $id ) {
            return self::default_light_story_image_template();
        }
        if ( ! class_exists( 'PressHub_AI_Image_Prompt_Templates' ) ) {
            require_once __DIR__ . '/class-image-prompt-templates.php';
        }
        return null !== PressHub_AI_Image_Prompt_Templates::get( $id ) ? $id : self::default_light_story_image_template();
    }

    /** Research articles image template (2.123.0): Editorial photo. */
    public static function default_research_article_image_template(): string {
        return 'editorial_photo';
    }

    public static function sanitize_research_article_image_template( $value ): string {
        $id = sanitize_key( (string) $value );
        if ( '' === $id ) {
            return self::default_research_article_image_template();
        }
        if ( ! class_exists( 'PressHub_AI_Image_Prompt_Templates' ) ) {
            require_once __DIR__ . '/class-image-prompt-templates.php';
        }
        return null !== PressHub_AI_Image_Prompt_Templates::get( $id ) ? $id : self::default_research_article_image_template();
    }

    /** Default template of one automatic post type. */
    public static function default_auto_image_template( string $kind ): string {
        if ( 'social_trending' === $kind ) {
            return self::default_social_trending_image_template();
        }
        if ( 'research_article' === $kind ) {
            return self::default_research_article_image_template();
        }
        return 'light_story' === $kind ? self::default_light_story_image_template() : self::default_briefing_image_template();
    }

    /**
     * The automatic post types that make an AI featured image, in the order
     * of the Settings table: kind => template option.
     */
    public static function auto_image_template_options(): array {
        return [
            'briefing_morning' => 'presshub_ai_briefing_image_template',
            'briefing_noon'    => 'presshub_ai_briefing_noon_image_template',
            'podcast_morning'  => 'presshub_ai_briefing_podcast_image_template',
            'podcast_noon'     => 'presshub_ai_briefing_noon_podcast_image_template',
            'social_trending'  => 'presshub_ai_social_trending_image_template',
            'light_story'      => 'presshub_ai_light_story_image_template',
            'research_article' => 'presshub_ai_research_article_image_template',
        ];
    }

    /**
     * Template id for one automatic post type (a kind of auto_image_template_options()).
     * Read it through PressHub_AI_Image_Prompt_Templates::resolve(), which handles a deleted one.
     */
    public static function get_auto_image_template( string $kind ): string {
        $options = self::auto_image_template_options();
        if ( ! isset( $options[ $kind ] ) ) {
            return self::default_briefing_image_template();
        }
        $id = (string) get_option( $options[ $kind ], self::default_auto_image_template( $kind ) );
        return '' !== $id ? $id : self::default_auto_image_template( $kind );
    }

    /** Briefing or podcast template for an edition. */
    public static function get_briefing_edition_image_template( string $type, string $edition ): string {
        $kind = ( 'podcast' === $type ? 'podcast_' : 'briefing_' ) . ( 'noon' === $edition ? 'noon' : 'morning' );
        return self::get_auto_image_template( $kind );
    }

    /** Trending in Cyprus featured image: the top post's picture (default) or an AI image. */
    public static function default_social_trending_image_source(): string {
        return 'top_post';
    }

    public static function sanitize_social_trending_image_source( $value ): string {
        $val = trim( (string) $value );
        return in_array( $val, [ 'top_post', 'auto_generate' ], true ) ? $val : self::default_social_trending_image_source();
    }

    public static function get_social_trending_image_source(): string {
        return self::sanitize_social_trending_image_source( get_option( 'presshub_ai_social_trending_image_source', self::default_social_trending_image_source() ) );
    }

    public static function default_image_feature_enabled(): int {
        return 0;
    }

    public static function sanitize_image_feature_enabled( $value ): int {
        return ( ! empty( $value ) && '0' !== $value && false !== $value ) ? 1 : 0;
    }

    public static function get_image_feature_enabled(): bool {
        return (bool) get_option( 'presshub_ai_image_feature_enabled', self::default_image_feature_enabled() );
    }

    public static function default_image_prompt_provider(): string {
        return '';
    }

    public static function sanitize_image_prompt_provider( $value ): string {
        return self::sanitize_provider_id( $value );
    }

    public static function sanitize_image_prompt_model( $value ): string {
        return self::sanitize_model_string( $value );
    }

    public static function default_image_generation_provider(): string {
        return '';
    }

    public static function sanitize_image_generation_provider( $value ): string {
        return self::sanitize_provider_id( $value );
    }

    public static function default_image_aspect_ratio(): string {
        return '16:9';
    }

    public static function sanitize_image_aspect_ratio( $value ): string {
        $val = trim( (string) $value );
        return in_array( $val, [ '16:9', '1:1', '4:3' ], true ) ? $val : self::default_image_aspect_ratio();
    }

    public static function get_image_aspect_ratio(): string {
        return (string) get_option( 'presshub_ai_image_aspect_ratio', self::default_image_aspect_ratio() );
    }

    public static function default_image_analysis_prompt(): string {
        if ( class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            try {
                return PressHub_AI_Prompt_Loader::load( 'article_image_analysis_prompt.txt' );
            } catch ( Throwable $t ) {
            }
        }
        return '';
    }

    public static function sanitize_image_analysis_prompt( $value ): string {
        $clean = trim( (string) $value );
        return '' !== $clean ? $clean : self::default_image_analysis_prompt();
    }

    public static function get_image_analysis_prompt(): string {
        $prompt = (string) get_option( 'presshub_ai_image_analysis_prompt', '' );
        if ( '' === trim( $prompt ) ) {
            return self::default_image_analysis_prompt();
        }
        return $prompt;
    }

    /**
     * SEO & media metadata knobs (Settings-First).
     *
     * presshub_ai_image_metadata_enabled: write AI alt text, title, caption and
     *   description onto generated featured images. Default: on.
     * presshub_ai_seo_auto_enabled: fill tags, meta description and focus
     *   keyphrase on automated briefing / podcast posts and co-author drafts. Default: on.
     * presshub_ai_seo_max_tags: maximum number of tags assigned per post (1-15). Default: 8.
     * presshub_ai_seo_review_enabled: add a separate SEO score to the AI editorial review. Default: on.
     */
    public static function sanitize_image_metadata_enabled( $value ): int {
        return self::sanitize_checkbox( $value );
    }

    public static function get_image_metadata_enabled(): bool {
        return 1 === (int) get_option( 'presshub_ai_image_metadata_enabled', 1 );
    }

    public static function sanitize_seo_auto_enabled( $value ): int {
        return self::sanitize_checkbox( $value );
    }

    public static function get_seo_auto_enabled(): bool {
        return 1 === (int) get_option( 'presshub_ai_seo_auto_enabled', 1 );
    }

    /**
     * presshub_ai_briefing_seo_enhance_enabled: structural SEO for Daily
     * Briefing text posts (title within 65 characters, validated inline
     * source links plus a "Πηγές" list, short paragraphs, tag links and a
     * "Διαβάστε επίσης" list). See PressHub_AI_Briefing_SEO. Default: on.
     */
    public static function sanitize_briefing_seo_enhance_enabled( $value ): int {
        return self::sanitize_checkbox( $value );
    }

    public static function get_briefing_seo_enhance_enabled(): bool {
        return 1 === (int) get_option( 'presshub_ai_briefing_seo_enhance_enabled', 1 );
    }

    public static function default_seo_max_tags(): int {
        return 8;
    }

    public static function sanitize_seo_max_tags( $value ): int {
        $val = (int) $value;
        if ( $val <= 0 ) {
            return self::default_seo_max_tags();
        }
        return max( 1, min( 15, $val ) );
    }

    public static function get_seo_max_tags(): int {
        return self::sanitize_seo_max_tags( get_option( 'presshub_ai_seo_max_tags', self::default_seo_max_tags() ) );
    }

    public static function sanitize_seo_review_enabled( $value ): int {
        return self::sanitize_checkbox( $value );
    }

    public static function get_seo_review_enabled(): bool {
        return 1 === (int) get_option( 'presshub_ai_seo_review_enabled', 1 );
    }

    public static function sanitize_briefing_podcast_include_text( $value ): int {
        return ( ! empty( $value ) && '0' !== $value && false !== $value ) ? 1 : 0;
    }

    public static function get_briefing_podcast_include_text(): bool {
        return (bool) get_option( 'presshub_ai_briefing_podcast_include_text', 0 );
    }

    public static function default_briefing_target_duration(): string {
        return '5_min';
    }

    public static function default_briefing_host_female(): string {
        return 'Μαρία';
    }

    public static function default_briefing_host_male(): string {
        return 'Νίκος';
    }

    public static function default_briefing_tts_model(): string {
        return 'gemini-3.1-flash-tts-preview';
    }

    public static function default_briefing_voice_female(): string {
        return 'Kore';
    }

    public static function default_briefing_voice_male(): string {
        return 'Fenrir';
    }

    public static function default_briefing_tts_style(): string {
        return 'formal';
    }

    public static function default_briefing_tts_custom_style(): string {
        return '';
    }

    public static function default_briefing_tts_turn_pause_ms(): int {
        return 250;
    }

    public static function default_briefing_tts_topic_pause_ms(): int {
        return 600;
    }

    public static function default_briefing_tts_request_delay_ms(): int {
        return 250;
    }

    public static function default_briefing_tts_max_retries(): int {
        return 2;
    }

    public static function default_briefing_tts_retry_backoff_ms(): int {
        return 2000;
    }

    /** Gemini Tier 1 allows 10 TTS requests per model per minute; stay one below. */
    public static function default_briefing_tts_requests_per_minute(): int {
        return 9;
    }

    public static function default_briefing_tts_max_retry_wait_ms(): int {
        return 60000;
    }

    public static function default_briefing_tts_cron_retry_delay_min(): int {
        return 5;
    }

    public static function default_briefing_tts_payload_mode(): string {
        return 'structured';
    }

    public static function default_briefing_tts_system_instruction(): string {
        if ( class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            try {
                $prompt = PressHub_AI_Prompt_Loader::load( 'tts/default_gemini_tts_system_instruction.txt' );
                if ( '' !== trim( $prompt ) ) {
                    return $prompt;
                }
            } catch ( \Throwable $e ) {
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::error( 'Failed to load TTS system instruction prompt asset: ' . $e->getMessage() );
                }
                return '';
            }
        }
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::error( 'Failed to load TTS system instruction prompt asset: prompt file missing or empty.' );
        }
        return '';
    }

    public static function get_briefing_tts_payload_mode(): string {
        $value = (string) get_option( 'presshub_ai_briefing_tts_payload_mode', self::default_briefing_tts_payload_mode() );
        return self::sanitize_briefing_tts_payload_mode( $value );
    }

    public static function get_briefing_tts_system_instruction(): string {
        $value = (string) get_option( 'presshub_ai_briefing_tts_system_instruction', '' );
        return '' !== trim( $value ) ? $value : self::default_briefing_tts_system_instruction();
    }

    public static function get_voice_speed(): float {
        $val = get_option( 'presshub_ai_briefing_voice_speed', 1.0 );
        return self::sanitize_voice_speed( $val );
    }

    public static function get_voice_pitch(): float {
        $val = get_option( 'presshub_ai_briefing_voice_pitch', 0.0 );
        return self::sanitize_voice_pitch( $val );
    }

    public static function get_briefing_tts_style(): string {
        $val = get_option( 'presshub_ai_briefing_tts_style', self::default_briefing_tts_style() );
        return self::sanitize_briefing_tts_style( $val );
    }

    public static function get_briefing_tts_custom_style(): string {
        $val = get_option( 'presshub_ai_briefing_tts_custom_style', '' );
        return self::sanitize_briefing_tts_custom_style( $val );
    }

    public static function resolve_briefing_tts_style_instruction( string $style = '', string $custom = '' ): string {
        if ( '' === $style ) {
            $style = self::get_briefing_tts_style();
        }
        if ( 'custom' === $style ) {
            if ( '' === $custom ) {
                $custom = self::get_briefing_tts_custom_style();
            }
            if ( '' !== trim( $custom ) ) {
                return trim( $custom );
            }
        }

        $style_map = [
            'formal'      => 'Say in a professional, authoritative, articulate Greek news broadcast tone:',
            'natural'     => 'Say naturally and clearly in Greek with warm human cadence:',
            'cheerful'    => 'Say cheerfully, enthusiastically, and with a bright uplifting smile in Greek:',
            'storyteller' => 'Say like an engaging, captivating storyteller with theatrical pacing and expressive pauses in Greek:',
            'calm'        => 'Say in a peaceful, gentle, soothing, and relaxing tone in Greek:',
            'dramatic'    => 'Say with intense dramatic emotion, resonant weight, and vivid inflection in Greek:',
            'poetic'      => 'Say with deep lyrical emotion, soft melodic rhythm, and poetic sensitivity in Greek:',
            'epic'        => 'Say in a grand, legendary, classical ancient oratorical style in Greek:',
            'whisper'     => 'Say in a soft, intimate, gentle quiet whisper in Greek:',
            'energetic'   => 'Say with high energy, vibrant excitement, and dynamic rhythm in Greek:',
        ];

        return $style_map[ $style ] ?? $style_map['formal'];
    }

    /**
     * Option => sanitize callback for one settings tab (#233: read from the
     * settings registry, so it always matches what the tab renders).
     * An empty section, or "all", returns every option on the AI settings page.
     *
     * @param string $section Tab key (providers, coauthor, qa, briefing, images, copilot, advanced).
     * @return array<string,callable>
     */
    public static function get_section_options_map( string $section = '' ): array {
        return PressHub_Settings_Registry::options_map( 'ai', $section );
    }

    /**
     * Record an audit log entry for saved configuration settings.
     *
     * @param array  $updated_keys List of updated option keys.
     * @param int    $count        Count of updated options.
     * @param string $section      Section or tab name.
     * @return int|null Inserted audit log ID.
     */
    public static function log_settings_saved( array $updated_keys = [], int $count = 0, string $section = 'presshub_ai_options' ): ?int {
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            return PressHub_AI_Audit_Logger::log(
                'settings_saved',
                'settings',
                $section,
                [
                    'section'       => $section,
                    'options_count' => $count ?: count( $updated_keys ),
                    'updated_keys'  => $updated_keys,
                ]
            );
        }
        return null;
    }
    // ------------------------------------------------------------------
    // Issue #132: Editorial Memory Settings Getters & Sanitizers
    // ------------------------------------------------------------------

    public static function get_memory_enabled(): bool {
        $val = get_option( 'presshub_ai_memory_enabled', null );
        if ( null === $val ) {
            return true;
        }
        return 1 === (int) $val;
    }

    public static function sanitize_memory_enabled( $value ): int {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize callback; the Settings API verifies the nonce before it runs.
        if ( null === $value && empty( $_POST['presshub_ai_memory_enabled_present'] ) && ! empty( $_POST ) ) {
            return self::get_memory_enabled() ? 1 : 0;
        }
        return ( '1' === (string) $value || 1 === $value || 'on' === (string) $value || true === $value ) ? 1 : 0;
    }

    public static function get_memory_daily_days(): int {
        $val = (int) get_option( 'presshub_ai_memory_daily_days', 7 );
        return ( $val >= 0 && $val <= 14 ) ? $val : 7;
    }

    public static function sanitize_memory_daily_days( $value ): int {
        $value = wp_unslash( $value );
        if ( ! is_numeric( $value ) ) {
            return 7;
        }
        $n = (int) $value;
        return max( 0, min( 14, $n ) );
    }

    public static function get_memory_background_days(): int {
        $daily = self::get_memory_daily_days();
        $val   = (int) get_option( 'presshub_ai_memory_background_days', 30 );
        if ( $val < $daily ) {
            $val = $daily;
        }
        return ( $val >= 0 && $val <= 90 ) ? $val : max( 30, $daily );
    }

    public static function sanitize_memory_background_days( $value, ?int $context_daily = null ): int {
        $value = wp_unslash( $value );
        $daily = null !== $context_daily ? $context_daily : self::get_memory_daily_days();
        if ( null === $context_daily ) {
            if ( isset( $GLOBALS['presshub_ai_save_post_data']['presshub_ai_memory_daily_days'] ) ) {
                $daily = self::sanitize_memory_daily_days( $GLOBALS['presshub_ai_save_post_data']['presshub_ai_memory_daily_days'] );
            } elseif ( isset( $_POST['presshub_ai_memory_daily_days'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Settings API verifies the nonce before sanitize callbacks run.
                $daily = self::sanitize_memory_daily_days( sanitize_text_field( wp_unslash( $_POST['presshub_ai_memory_daily_days'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
            }
        }
        if ( ! is_numeric( $value ) ) {
            return max( 30, $daily );
        }
        $n = (int) $value;
        $n = max( 0, min( 90, $n ) );
        if ( $n < $daily ) {
            $n = $daily;
        }
        return $n;
    }

    public static function get_memory_briefing_budget_chars(): int {
        $val = (int) get_option( 'presshub_ai_memory_briefing_budget_chars', 12000 );
        return ( $val >= 0 && $val <= 60000 ) ? $val : 12000;
    }

    public static function sanitize_memory_briefing_budget_chars( $value ): int {
        $value = wp_unslash( $value );
        if ( ! is_numeric( $value ) ) {
            return 12000;
        }
        $n = (int) $value;
        return max( 0, min( 60000, $n ) );
    }

    public static function get_memory_podcast_budget_chars(): int {
        $val = (int) get_option( 'presshub_ai_memory_podcast_budget_chars', 6000 );
        return ( $val >= 0 && $val <= 60000 ) ? $val : 6000;
    }

    public static function sanitize_memory_podcast_budget_chars( $value ): int {
        $value = wp_unslash( $value );
        if ( ! is_numeric( $value ) ) {
            return 6000;
        }
        $n = (int) $value;
        return max( 0, min( 60000, $n ) );
    }

    public static function get_memory_retention_days(): int {
        $val = (int) get_option( 'presshub_ai_memory_retention_days', 180 );
        return ( $val >= 30 && $val <= 730 ) ? $val : 180;
    }

    public static function sanitize_memory_retention_days( $value ): int {
        $value = wp_unslash( $value );
        if ( ! is_numeric( $value ) ) {
            return 180;
        }
        $n = (int) $value;
        return max( 30, min( 730, $n ) );
    }


    // ------------------------------------------------------------------
    // #233 step 5: Editorial knowledge switches (were filter-only)
    // ------------------------------------------------------------------

    /** A stored 0/1 switch whose default is on. */
    public static function get_switch( string $option ): bool {
        $val = get_option( $option, null );
        if ( null === $val || '' === $val ) {
            return true;
        }
        return 1 === (int) $val;
    }

    public static function get_policy_fiches_enabled(): bool {
        return self::get_switch( 'presshub_ai_policy_fiches_enabled' );
    }

    public static function get_stakeholders_enabled(): bool {
        return self::get_switch( 'presshub_ai_stakeholders_enabled' );
    }

    public static function get_claim_check_enabled(): bool {
        return self::get_switch( 'presshub_ai_claim_check_enabled' );
    }

    public static function get_fact_checks_enabled(): bool {
        return self::get_switch( 'presshub_ai_fact_checks_enabled' );
    }

    /** How many days a fact check in the editorial memory is used (1 to 180, default 30). */
    public static function sanitize_fact_check_days( $value ): int {
        $n = is_numeric( $value ) ? (int) $value : 30;
        return max( 1, min( 180, $n ) );
    }

    public static function get_fact_check_days(): int {
        return self::sanitize_fact_check_days( get_option( 'presshub_ai_fact_check_days', 30 ) );
    }

    public static function get_pool_cleanup_enabled(): bool {
        return self::get_switch( 'presshub_ai_pool_cleanup_enabled' );
    }

    public static function get_podcast_show_notes_enabled(): bool {
        return self::get_switch( 'presshub_ai_podcast_show_notes_enabled' );
    }

    public static function get_podcast_lead_enabled(): bool {
        return self::get_switch( 'presshub_ai_podcast_lead_enabled' );
    }

    /** MP3 bitrates offered for the podcast episodes (kbps); the voice is 24 kHz mono. */
    public const PODCAST_MP3_BITRATES = [ 48, 64, 96, 128 ];

    public const PODCAST_MP3_BITRATE_DEFAULT = 64;

    /** Speech request modes (2.74.0): see get_briefing_tts_request_mode(). */
    public const TTS_REQUEST_MODES        = [ 'per_turn', 'same_voice', 'two_voices' ];
    public const TTS_REQUEST_MODE_DEFAULT = 'per_turn';

    /** Characters of script text in one joined speech request: default and range. */
    public const TTS_REQUEST_MAX_CHARS_DEFAULT = 1500;
    public const TTS_REQUEST_MAX_CHARS_MIN     = 300;
    public const TTS_REQUEST_MAX_CHARS_MAX     = 4000;

    /** Whether the worker converts WAV podcast episodes to MP3. Default: on. */
    public static function get_podcast_mp3_enabled(): bool {
        return self::get_switch( 'presshub_ai_podcast_mp3_enabled' );
    }

    public static function sanitize_podcast_mp3_bitrate( $value ): int {
        $n = is_numeric( $value ) ? (int) $value : self::PODCAST_MP3_BITRATE_DEFAULT;
        return in_array( $n, self::PODCAST_MP3_BITRATES, true ) ? $n : self::PODCAST_MP3_BITRATE_DEFAULT;
    }

    /** MP3 bitrate of the podcast episodes, in kbps. Default: 64. */
    public static function get_podcast_mp3_bitrate(): int {
        return self::sanitize_podcast_mp3_bitrate( get_option( 'presshub_ai_podcast_mp3_bitrate', self::PODCAST_MP3_BITRATE_DEFAULT ) );
    }

    public static function sanitize_pool_max_age_hours( $value ): int {
        $n = is_numeric( $value ) ? (int) $value : 48;
        return max( 1, min( 720, $n ) );
    }

    public static function get_pool_max_age_hours(): int {
        return self::sanitize_pool_max_age_hours( get_option( 'presshub_ai_pool_max_age_hours', 48 ) );
    }

    public static function sanitize_pool_duplicate_similarity( $value ): float {
        $f = is_numeric( $value ) ? (float) $value : 0.6;
        return round( max( 0.1, min( 1.0, $f ) ), 2 );
    }

    public static function get_pool_duplicate_similarity(): float {
        return self::sanitize_pool_duplicate_similarity( get_option( 'presshub_ai_pool_duplicate_similarity', 0.6 ) );
    }

    public static function sanitize_trending_max_per_account( $value ): int {
        $n = is_numeric( $value ) ? (int) $value : 1;
        return max( 1, min( 10, $n ) );
    }

    public static function get_trending_max_per_account(): int {
        return self::sanitize_trending_max_per_account( get_option( 'presshub_ai_social_trending_max_per_account', 1 ) );
    }

    /**
     * Context budget options => the code defaults they start from (characters
     * per AI action). The classes keep their BUDGETS constants as the defaults.
     *
     * @return array<string,array<string,int>>
     */
    public static function context_budget_options(): array {
        return [
            'presshub_ai_policy_fiches_budgets'     => class_exists( 'PressHub_AI_Policy_Fiches' ) ? PressHub_AI_Policy_Fiches::BUDGETS : [],
            'presshub_ai_stakeholders_budgets'      => class_exists( 'PressHub_AI_Stakeholders' ) ? PressHub_AI_Stakeholders::BUDGETS : [],
            'presshub_ai_editorial_agenda_budgets'  => class_exists( 'PressHub_AI_Editorial_Agenda' ) ? PressHub_AI_Editorial_Agenda::BUDGETS : [],
            'presshub_ai_fact_checks_budgets'       => class_exists( 'PressHub_AI_Fact_Checks' ) ? PressHub_AI_Fact_Checks::BUDGETS : [],
            'presshub_ai_corrections_budgets'       => class_exists( 'PressHub_AI_Corrections' ) ? PressHub_AI_Corrections::BUDGETS : [],
        ];
    }

    /**
     * Stored budgets over the code defaults. Only the default actions are kept,
     * each 0 to 20,000 characters (0 = that action gets none).
     *
     * @param mixed $value Posted or stored value.
     */
    public static function sanitize_context_budgets( $value, array $defaults ): array {
        $value = is_array( $value ) ? $value : [];
        $out   = [];
        foreach ( $defaults as $action => $default ) {
            $raw            = $value[ $action ] ?? null;
            $out[ $action ] = ( null === $raw || '' === $raw || ! is_numeric( $raw ) ) ? (int) $default : max( 0, min( 20000, (int) $raw ) );
        }
        return $out;
    }

    public static function sanitize_policy_fiches_budgets( $value ): array {
        return self::sanitize_context_budgets( $value, self::context_budget_options()['presshub_ai_policy_fiches_budgets'] );
    }

    public static function sanitize_stakeholders_budgets( $value ): array {
        return self::sanitize_context_budgets( $value, self::context_budget_options()['presshub_ai_stakeholders_budgets'] );
    }

    public static function sanitize_editorial_agenda_budgets( $value ): array {
        return self::sanitize_context_budgets( $value, self::context_budget_options()['presshub_ai_editorial_agenda_budgets'] );
    }

    public static function sanitize_fact_checks_budgets( $value ): array {
        return self::sanitize_context_budgets( $value, self::context_budget_options()['presshub_ai_fact_checks_budgets'] );
    }

    public static function sanitize_corrections_budgets( $value ): array {
        return self::sanitize_context_budgets( $value, self::context_budget_options()['presshub_ai_corrections_budgets'] );
    }

    /** Effective budgets for one budget option: stored values over the defaults. */
    public static function get_context_budgets( string $option, array $defaults ): array {
        $stored = get_option( $option, [] );
        return is_array( $stored ) && $stored ? self::sanitize_context_budgets( $stored, $defaults ) : $defaults;
    }

    public static function default_policy_fiches_budgets(): array {
        return self::context_budget_options()['presshub_ai_policy_fiches_budgets'];
    }

    public static function default_stakeholders_budgets(): array {
        return self::context_budget_options()['presshub_ai_stakeholders_budgets'];
    }

    public static function default_editorial_agenda_budgets(): array {
        return self::context_budget_options()['presshub_ai_editorial_agenda_budgets'];
    }

    public static function default_fact_checks_budgets(): array {
        return self::context_budget_options()['presshub_ai_fact_checks_budgets'];
    }

    // ------------------------------------------------------------------
    // #429: Web search settings for Daily News Research Articles (slice 1).
    // ------------------------------------------------------------------

    /** Required web search languages (fixed list, canonical order). */
    public static function research_search_languages(): array {
        return [ 'el', 'en', 'tr' ];
    }

    /** Extra relevant search languages allowed for spare queries (fixed list). */
    public static function research_extra_search_languages(): array {
        return [ 'ar', 'he', 'fr', 'de', 'ru', 'es', 'it', 'zh' ];
    }

    /** Default selected web search languages: Greek, English and Turkish. */
    public static function default_research_search_languages(): array {
        return [ 'el', 'en', 'tr' ];
    }

    /** Sanitize the web search languages: a non-empty subset of the fixed list, in fixed order. */
    public static function sanitize_research_search_languages( $value ): array {
        $values = is_array( $value ) ? $value : [ $value ];
        $clean  = [];
        foreach ( $values as $item ) {
            if ( ! is_scalar( $item ) ) {
                continue;
            }
            $code = sanitize_key( trim( (string) wp_unslash( (string) $item ) ) );
            if ( in_array( $code, self::research_search_languages(), true ) ) {
                $clean[ $code ] = true;
            }
        }
        $out = [];
        foreach ( self::research_search_languages() as $code ) {
            if ( isset( $clean[ $code ] ) ) {
                $out[] = $code;
            }
        }
        return $out ? $out : self::default_research_search_languages();
    }

    public static function get_research_search_languages(): array {
        return self::sanitize_research_search_languages( get_option( 'presshub_ai_research_search_languages', self::default_research_search_languages() ) );
    }

    /** Checkbox sanitizer for spare searches in other relevant languages (1/0). */
    public static function sanitize_research_extra_search_languages( $value ): int {
        return self::sanitize_checkbox( $value );
    }

    public static function get_research_extra_search_languages(): bool {
        return (bool) get_option( 'presshub_ai_research_extra_search_languages', 1 );
    }

    /** Maximum sources kept from one website (1-6, default 2). */
    public static function sanitize_research_max_sources_per_website( $value ): int {
        $value = is_string( $value ) ? wp_unslash( $value ) : $value;
        $n     = is_numeric( $value ) ? (int) $value : 2;
        return max( 1, min( 6, $n ) );
    }

    public static function get_research_max_sources_per_website(): int {
        return self::sanitize_research_max_sources_per_website( get_option( 'presshub_ai_research_max_sources_per_website', 2 ) );
    }

    /** Research Orchestrator turns per article (1-60, default 20). */
    public static function sanitize_research_orchestrator_max_turns_per_article( $value ): int {
        $value = is_string( $value ) ? wp_unslash( $value ) : $value;
        $n     = is_numeric( $value ) ? (int) $value : 20;
        return max( 1, min( 60, $n ) );
    }

    public static function get_research_orchestrator_max_turns_per_article(): int {
        return self::sanitize_research_orchestrator_max_turns_per_article( get_option( 'presshub_ai_research_orchestrator_max_turns_per_article', 20 ) );
    }

    /** Research Orchestrator turns per approval round (1-30, default 8). */
    public static function sanitize_research_orchestrator_max_turns_per_round( $value ): int {
        $value = is_string( $value ) ? wp_unslash( $value ) : $value;
        $n     = is_numeric( $value ) ? (int) $value : 8;
        return max( 1, min( 30, $n ) );
    }

    public static function get_research_orchestrator_max_turns_per_round(): int {
        return self::sanitize_research_orchestrator_max_turns_per_round( get_option( 'presshub_ai_research_orchestrator_max_turns_per_round', 8 ) );
    }

    /** Estimated cost ceiling per article in USD (0-100, default 5.00; 0 = no ceiling). */
    public static function sanitize_research_max_cost_per_article( $value ): float {
        $value = is_string( $value ) ? wp_unslash( $value ) : $value;
        $n     = is_numeric( $value ) ? (float) $value : 5.0;
        return round( max( 0.0, min( 100.0, $n ) ), 2 );
    }

    public static function get_research_max_cost_per_article(): float {
        return self::sanitize_research_max_cost_per_article( get_option( 'presshub_ai_research_max_cost_per_article', '5.00' ) );
    }

    /** Estimated cost ceiling per day in USD (0-1000, default 50.00; 0 = no ceiling). */
    public static function sanitize_research_max_cost_per_day( $value ): float {
        $value = is_string( $value ) ? wp_unslash( $value ) : $value;
        $n     = is_numeric( $value ) ? (float) $value : 50.0;
        return round( max( 0.0, min( 1000.0, $n ) ), 2 );
    }

    public static function get_research_max_cost_per_day(): float {
        return self::sanitize_research_max_cost_per_day( get_option( 'presshub_ai_research_max_cost_per_day', '50.00' ) );
    }

    /** #474 S2b: academic search switch (on by default). */
    public static function sanitize_research_academic_search_enabled( $value ): int {
        return self::sanitize_checkbox( $value );
    }

    public static function get_research_academic_search_enabled(): bool {
        return 1 === (int) self::sanitize_research_academic_search_enabled( get_option( 'presshub_ai_research_academic_search_enabled', 1 ) );
    }

    /** #474 S2b: contact email (polite pool) of the Academic search connection. */
    public static function sanitize_research_academic_contact_email( $value ): string {
        $value = trim( (string) wp_unslash( $value ) );
        if ( '' === $value ) {
            return '';
        }
        $clean = function_exists( 'sanitize_email' ) ? sanitize_email( $value ) : $value;
        return false !== strpos( $clean, '@' ) ? strtolower( trim( $clean ) ) : '';
    }

    public static function get_research_academic_contact_email(): string {
        return self::sanitize_research_academic_contact_email( get_option( 'presshub_ai_research_academic_contact_email', '' ) );
    }

    /** #474 S2b: OpenAlex API key (masked secret; empty/masked keeps the stored key). */
    public static function sanitize_research_academic_openalex_api_key( $value ): string {
        $option = 'presshub_ai_research_academic_openalex_api_key';
        if ( ! empty( self::$sanitizing_secrets[ $option ] ) ) {
            return is_string( $value ) ? $value : '';
        }
        self::$sanitizing_secrets[ $option ] = true;
        try {
            $value    = is_string( $value ) ? str_replace( [ "\r", "\n" ], '', $value ) : '';
            $existing = (string) get_option( $option, '' );
            if ( '' === trim( $value ) || false !== strpos( $value, '••••' ) ) {
                $final = $existing;
            } else {
                $final = substr( trim( $value ), 0, self::MAX_ACADEMIC_KEY_CHARS );
            }
            if ( $final !== $existing ) {
                if ( class_exists( 'PressHub_Connection_Status' ) ) {
                    PressHub_Connection_Status::forget( 'academic_search' );
                }
            }
            update_option( $option, $final, false );
            return $final;
        } finally {
            unset( self::$sanitizing_secrets[ $option ] );
        }
    }

    public static function get_research_academic_openalex_api_key(): string {
        return trim( (string) get_option( 'presshub_ai_research_academic_openalex_api_key', '' ) );
    }

    public static function sanitize_remove_research_academic_openalex_api_key( $value ) {
        if ( in_array( $value, [ 1, '1', true, 'on', 'true', 'yes' ], true ) ) {
            delete_option( 'presshub_ai_research_academic_openalex_api_key' );
            if ( class_exists( 'PressHub_Connection_Status' ) ) {
                PressHub_Connection_Status::forget( 'academic_search' );
            }
        }
        return 0;
    }

    /** Minimum source languages per topic (1-3, default 1). */
    public static function sanitize_research_min_source_languages( $value ): int {
        $value = is_string( $value ) ? wp_unslash( $value ) : $value;
        $n     = is_numeric( $value ) ? (int) $value : 1;
        return max( 1, min( 3, $n ) );
    }

    public static function get_research_min_source_languages(): int {
        return self::sanitize_research_min_source_languages( get_option( 'presshub_ai_research_min_source_languages', 1 ) );
    }

    /** Search mode default: Google Gemini Search Grounding. */
    public static function default_research_search_mode(): string {
        return 'gemini_search';
    }

    /** Allowed search modes (Gemini Search Grounding, DeepSeek Search API, DeepSeek Web Tools). */
    public static function research_search_modes(): array {
        return [ 'gemini_search', 'deepseek_search_api', 'deepseek_web_tools' ];
    }

    /** Sanitize the search mode: one of the three providers, else the default. */
    public static function sanitize_research_search_mode( $value ): string {
        $clean = sanitize_key( trim( (string) wp_unslash( $value ) ) );
        return in_array( $clean, self::research_search_modes(), true ) ? $clean : self::default_research_search_mode();
    }

    public static function get_research_search_mode(): string {
        return self::sanitize_research_search_mode( get_option( 'presshub_ai_research_search_mode', 'gemini_search' ) );
    }

    /** Maximum search queries run for one topic (1-6, default 3). */
    public static function sanitize_research_max_queries_per_topic( $value ): int {
        $value = is_string( $value ) ? wp_unslash( $value ) : $value;
        $n     = is_numeric( $value ) ? (int) $value : 3;
        return max( 1, min( 6, $n ) );
    }

    public static function get_research_max_queries_per_topic(): int {
        return self::sanitize_research_max_queries_per_topic( get_option( 'presshub_ai_research_max_queries_per_topic', 3 ) );
    }

    /** Maximum external sources kept for one topic (2-12, default 6). */
    public static function sanitize_research_max_sources_per_topic( $value ): int {
        $value = is_string( $value ) ? wp_unslash( $value ) : $value;
        $n     = is_numeric( $value ) ? (int) $value : 6;
        return max( 2, min( 12, $n ) );
    }

    public static function get_research_max_sources_per_topic(): int {
        return self::sanitize_research_max_sources_per_topic( get_option( 'presshub_ai_research_max_sources_per_topic', 6 ) );
    }

    /** Full pages fetched per topic through the DeepSeek Fetch API (0-5, default 3). */
    public static function sanitize_research_deepseek_fetch_top( $value ): int {
        $value = is_string( $value ) ? wp_unslash( $value ) : $value;
        $n     = is_numeric( $value ) ? (int) $value : 3;
        return max( 0, min( 5, $n ) );
    }

    public static function get_research_deepseek_fetch_top(): int {
        return self::sanitize_research_deepseek_fetch_top( get_option( 'presshub_ai_research_deepseek_fetch_top', 3 ) );
    }

    /** Search routing: one provider or the tier/language router (default single). */
    public static function research_search_routings(): array {
        return [ 'single', 'tier_language' ];
    }

    public static function default_research_search_routing(): string {
        return 'single';
    }

    public static function sanitize_research_search_routing( $value ): string {
        $clean = sanitize_key( trim( (string) wp_unslash( $value ) ) );
        return in_array( $clean, self::research_search_routings(), true ) ? $clean : self::default_research_search_routing();
    }

    public static function get_research_search_routing(): string {
        return self::sanitize_research_search_routing( get_option( 'presshub_ai_research_search_routing', 'single' ) );
    }

    /** Largest PDF web page read by the model (65,536 to 20,971,520 bytes, default 5,242,880). */
    public static function sanitize_research_pdf_max_bytes( $value ): int {
        $value = is_string( $value ) ? wp_unslash( $value ) : $value;
        $n     = is_numeric( $value ) ? (int) $value : 5242880;
        return max( 65536, min( 20971520, $n ) );
    }

    public static function get_research_pdf_max_bytes(): int {
        return self::sanitize_research_pdf_max_bytes( get_option( 'presshub_ai_research_pdf_max_bytes', 5242880 ) );
    }

    /** Most pages a research PDF may have (1 to 100, default 20). */
    public static function sanitize_research_pdf_max_pages( $value ): int {
        $value = is_string( $value ) ? wp_unslash( $value ) : $value;
        $n     = is_numeric( $value ) ? (int) $value : 20;
        return max( 1, min( 100, $n ) );
    }

    public static function get_research_pdf_max_pages(): int {
        return self::sanitize_research_pdf_max_pages( get_option( 'presshub_ai_research_pdf_max_pages', 20 ) );
    }

    /** Maximum wait for cached long-term memory recall (0-30 minutes, default 10). */
    public static function sanitize_research_memory_wait_min( $value ): int {
        $value = is_string( $value ) ? wp_unslash( $value ) : $value;
        $n     = is_numeric( $value ) ? (int) $value : 10;
        return max( 0, min( 30, $n ) );
    }

    public static function get_research_memory_wait_min(): int {
        return self::sanitize_research_memory_wait_min( get_option( 'presshub_ai_research_memory_wait_min', 10 ) );
    }

    /** Ongoing developing research stories master switch (default off). */
    public static function sanitize_research_live_enabled( $value ): bool {
        return in_array( $value, [ 1, '1', true, 'on', 'yes', 'true' ], true );
    }

    public static function get_research_live_enabled(): bool {
        return self::sanitize_research_live_enabled( get_option( 'presshub_ai_research_live_enabled', false ) );
    }

    /** Default update check interval for ongoing stories (1-48 hours, default 4). */
    public static function sanitize_research_live_default_interval_hours( $value ): int {
        $value = is_string( $value ) ? wp_unslash( $value ) : $value;
        $n     = is_numeric( $value ) ? (int) $value : 4;
        return max( 1, min( 48, $n ) );
    }

    public static function get_research_live_default_interval_hours(): int {
        return self::sanitize_research_live_default_interval_hours( get_option( 'presshub_ai_research_live_default_interval_hours', 4 ) );
    }

    /** Maximum simultaneously active ongoing stories (1-10 stories, default 3). */
    public static function sanitize_research_live_max_active( $value ): int {
        $value = is_string( $value ) ? wp_unslash( $value ) : $value;
        $n     = is_numeric( $value ) ? (int) $value : 3;
        return max( 1, min( 10, $n ) );
    }

    public static function get_research_live_max_active(): int {
        return self::sanitize_research_live_max_active( get_option( 'presshub_ai_research_live_max_active', 3 ) );
    }

    /** Auto-pause an ongoing story after N consecutive idle checks (0-50 checks, 0 disables, default 12). */
    public static function sanitize_research_live_auto_pause_idle_checks( $value ): int {
        $value = is_string( $value ) ? wp_unslash( $value ) : $value;
        $n     = is_numeric( $value ) ? (int) $value : 12;
        return max( 0, min( 50, $n ) );
    }

    public static function get_research_live_auto_pause_idle_checks(): int {
        return self::sanitize_research_live_auto_pause_idle_checks( get_option( 'presshub_ai_research_live_auto_pause_idle_checks', 12 ) );
    }
    public static function default_corrections_budgets(): array {
        return self::context_budget_options()['presshub_ai_corrections_budgets'];
    }

    // ------------------------------------------------------------------
    // AI journalist team work limits and prompt fields (#428/#430 slice 1).
    // ------------------------------------------------------------------

    public static function sanitize_journalist_max_drafting_rounds( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        if ( ! is_numeric( $value ) ) {
            return 2;
        }
        return max( 1, min( 4, (int) $value ) );
    }

    public static function sanitize_journalist_max_calls( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        if ( ! is_numeric( $value ) ) {
            return 30;
        }
        return max( 12, min( 60, (int) $value ) );
    }

    public static function sanitize_journalist_max_active_minutes( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        if ( ! is_numeric( $value ) ) {
            return 45;
        }
        return max( 5, min( 120, (int) $value ) );
    }

    /** Maximum questions to human editors per article (0-3, default 1; 0 turns asking off). */
    public static function sanitize_journalist_max_human_questions( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        if ( ! is_numeric( $value ) ) {
            return 1;
        }
        return max( 0, min( 3, (int) $value ) );
    }

    public static function get_journalist_max_human_questions(): int {
        return self::sanitize_journalist_max_human_questions( get_option( 'presshub_ai_journalist_team_max_human_questions', 1 ) );
    }

    /** Wait for a human answer per question in minutes (5-120, default 30). */
    public static function sanitize_journalist_human_answer_wait_min( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        if ( ! is_numeric( $value ) ) {
            return 30;
        }
        return max( 5, min( 120, (int) $value ) );
    }

    public static function get_journalist_human_answer_wait_min(): int {
        return self::sanitize_journalist_human_answer_wait_min( get_option( 'presshub_ai_journalist_team_human_answer_wait_min', 30 ) );
    }

    /** #475 S2c: maximum searches per approval round (0-6, default 2). */
    public static function sanitize_research_round_max_searches( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        if ( ! is_numeric( $value ) ) {
            return 2;
        }
        return max( 0, min( 6, (int) $value ) );
    }

    public static function get_research_round_max_searches(): int {
        return self::sanitize_research_round_max_searches( get_option( 'presshub_ai_research_round_max_searches', 2 ) );
    }

    /** #475 S2c: maximum revision loops per approval round (1-5, default 2). */
    public static function sanitize_research_round_max_loops( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        if ( ! is_numeric( $value ) ) {
            return 2;
        }
        return max( 1, min( 5, (int) $value ) );
    }

    public static function get_research_round_max_loops(): int {
        return self::sanitize_research_round_max_loops( get_option( 'presshub_ai_research_round_max_loops', 2 ) );
    }

    /** #475 S2c: configured research approvers (list of unique positive user IDs). */
    public static function sanitize_research_approvers( $value ): array {
        if ( is_string( $value ) ) {
            $value = '' === trim( $value ) ? [] : preg_split( '/[\s,]+/', trim( $value ) );
        }
        if ( ! is_array( $value ) ) {
            return [];
        }
        $out = [];
        foreach ( $value as $item ) {
            $id = is_scalar( $item ) && is_numeric( $item ) ? (int) $item : 0;
            if ( $id > 0 && ! in_array( $id, $out, true ) ) {
                $out[] = $id;
            }
        }
        return $out;
    }

    public static function get_research_approvers(): array {
        return self::sanitize_research_approvers( get_option( 'presshub_ai_research_approvers', [] ) );
    }

    /** Approval wait in hours (1-168, default 24). */
    public static function sanitize_journalist_approval_wait_hours( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        if ( ! is_numeric( $value ) ) {
            return 24;
        }
        return max( 1, min( 168, (int) $value ) );
    }

    public static function get_journalist_approval_wait_hours(): int {
        return self::sanitize_journalist_approval_wait_hours( get_option( 'presshub_ai_journalist_team_approval_wait_hours', 24 ) );
    }

    /** Maximum comment rounds (1-5, default 2). */
    public static function sanitize_journalist_max_comment_rounds( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        if ( ! is_numeric( $value ) ) {
            return 2;
        }
        return max( 1, min( 5, (int) $value ) );
    }

    /** #411 target status for the single-writer path when the team is off (pending/draft/publish). */
    public static function sanitize_research_articles_status( $value ): string {
        $value = sanitize_key( is_scalar( $value ) ? (string) wp_unslash( $value ) : '' );
        return in_array( $value, [ 'pending', 'draft', 'publish' ], true ) ? $value : 'pending';
    }

    /** Publish spacing in minutes (0-360, default 90); 0 publishes immediately. */
    public static function sanitize_research_articles_stagger_min( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        if ( ! is_numeric( $value ) ) {
            return 90;
        }
        return max( 0, min( 360, (int) $value ) );
    }

    public static function get_research_articles_stagger_min(): int {
        return self::sanitize_research_articles_stagger_min( get_option( 'presshub_ai_research_articles_stagger_min', 90 ) );
    }

    /** Master switch for the automatic daily research run (default off). */
    public static function get_research_articles_enabled(): bool {
        return (bool) get_option( 'presshub_ai_research_articles_enabled', 0 );
    }

    // ------------------------------------------------------------------
    // #533: reader-facing AI-assistance note and named journalist sign-off.
    // ------------------------------------------------------------------

    /** Reader-facing AI-assistance note switch (default off). */
    public static function sanitize_research_ai_note_enabled( $value ): int {
        return self::sanitize_checkbox( $value );
    }

    public static function get_research_ai_note_enabled(): bool {
        return 1 === (int) self::sanitize_research_ai_note_enabled( get_option( 'presshub_ai_research_ai_note_enabled', 0 ) );
    }

    /** Greek AI-assistance note template; empty means use the built-in asset. */
    public static function sanitize_research_ai_note_template( $value ): string {
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        $text   = trim( self::sanitize_editorial_prompt_text( $value ) );
        $length = self::prompt_length( $text );
        if ( $length <= self::RESEARCH_AI_NOTE_TEMPLATE_MAX_CHARS ) {
            return $text;
        }
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Research AI-assistance note template shortened to the character limit on save', [
                'chars' => $length,
                'limit' => self::RESEARCH_AI_NOTE_TEMPLATE_MAX_CHARS,
            ] );
        }
        return function_exists( 'mb_substr' )
            ? mb_substr( $text, 0, self::RESEARCH_AI_NOTE_TEMPLATE_MAX_CHARS, 'UTF-8' )
            : substr( $text, 0, self::RESEARCH_AI_NOTE_TEMPLATE_MAX_CHARS );
    }

    public static function get_research_ai_note_template(): string {
        $stored = get_option( 'presshub_ai_research_ai_note_template', '' );
        if ( is_string( $stored ) && '' !== trim( $stored ) ) {
            return trim( $stored );
        }
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        return trim( PressHub_AI_Prompt_Loader::get_research_ai_note_template() );
    }

    /** Optional published WordPress page for the AI-use link (0 = none). */
    public static function sanitize_research_ai_note_page_id( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : 0;
        $n     = is_numeric( $value ) ? (int) $value : 0;
        return max( 0, $n );
    }

    public static function get_research_ai_note_page_id(): int {
        return self::sanitize_research_ai_note_page_id( get_option( 'presshub_ai_research_ai_note_page_id', 0 ) );
    }

    // ------------------------------------------------------------------
    // #534: Greek correction and update notice templates for published
    // research articles.
    // ------------------------------------------------------------------

    /** Shared bounded plain-text template sanitizer for the #534 notice templates. */
    private static function sanitize_research_notice_template( $value, int $max, string $label ): string {
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        $text   = trim( self::sanitize_editorial_prompt_text( $value ) );
        $length = self::prompt_length( $text );
        if ( $length <= $max ) {
            return $text;
        }
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Research notice template shortened to the character limit on save', [
                'template' => $label,
                'chars'    => $length,
                'limit'    => $max,
            ] );
        }
        return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max, 'UTF-8' ) : substr( $text, 0, $max );
    }

    /** Greek correction notice template; empty means use the built-in asset. */
    public static function sanitize_research_correction_notice_template( $value ): string {
        return self::sanitize_research_notice_template( $value, self::RESEARCH_CORRECTION_NOTICE_TEMPLATE_MAX_CHARS, 'correction' );
    }

    public static function get_research_correction_notice_template(): string {
        $stored = get_option( 'presshub_ai_research_correction_notice_template', '' );
        if ( is_string( $stored ) && '' !== trim( $stored ) ) {
            return trim( $stored );
        }
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        return trim( PressHub_AI_Prompt_Loader::get_research_correction_notice_template() );
    }

    /** Greek update notice template; empty means use the built-in asset. */
    public static function sanitize_research_update_notice_template( $value ): string {
        return self::sanitize_research_notice_template( $value, self::RESEARCH_UPDATE_NOTICE_TEMPLATE_MAX_CHARS, 'update' );
    }

    public static function get_research_update_notice_template(): string {
        $stored = get_option( 'presshub_ai_research_update_notice_template', '' );
        if ( is_string( $stored ) && '' !== trim( $stored ) ) {
            return trim( $stored );
        }
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        return trim( PressHub_AI_Prompt_Loader::get_research_update_notice_template() );
    }

    /** Minutes after the morning brief before running without the podcast (0-240, default 45). */
    public static function sanitize_research_trigger_fallback_min( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        if ( ! is_numeric( $value ) ) {
            return 45;
        }
        return max( 0, min( 240, (int) $value ) );
    }

    public static function get_research_trigger_fallback_min(): int {
        return self::sanitize_research_trigger_fallback_min( get_option( 'presshub_ai_research_trigger_fallback_min', 45 ) );
    }

    /** WordPress category ID for research articles (0 = site default). */
    public static function get_research_articles_category(): int {
        return self::sanitize_category_id( get_option( 'presshub_ai_research_articles_category', 0 ) );
    }

    /**
     * Prompt text fields are plain text; empty means use the built-in asset.
     * HTML tag names such as <h2> and <p> are part of the instructions and must
     * survive sanitising, so this does not call sanitize_textarea_field().
     */
    public static function sanitize_editorial_prompt_text( $value ): string {
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        $text = (string) wp_unslash( $value );
        if ( function_exists( 'wp_check_invalid_utf8' ) ) {
            $text = wp_check_invalid_utf8( $text );
        }
        return trim( (string) $text );
    }

    /** Prompt text fields are textarea text; empty means use the built-in asset. */
    public static function sanitize_journalist_prompt( $value ): string {
        return self::sanitize_editorial_prompt_text( $value );
    }

    // ------------------------------------------------------------------
    // Daily News Research Articles slice 2B (#434): topic chooser settings.
    // ------------------------------------------------------------------

    /** Research articles per day (1-5, default 2). */
    public static function sanitize_research_articles_count( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        $n     = is_numeric( $value ) ? (int) $value : 2;
        return max( 1, min( 5, $n ) );
    }

    public static function get_research_articles_count(): int {
        return self::sanitize_research_articles_count( get_option( 'presshub_ai_research_articles_count', 2 ) );
    }

    /** Days before a research story key may repeat without a new development (1-60, default 14). */
    public static function sanitize_research_articles_dedup_days( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        $n     = is_numeric( $value ) ? (int) $value : 14;
        return max( 1, min( 60, $n ) );
    }

    public static function get_research_articles_dedup_days(): int {
        return self::sanitize_research_articles_dedup_days( get_option( 'presshub_ai_research_articles_dedup_days', 14 ) );
    }

    /** Minimum article length in words (300-1500, default 450). */
    public static function sanitize_research_articles_min_words( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        $n     = is_numeric( $value ) ? (int) $value : 450;
        return max( 300, min( 1500, $n ) );
    }

    public static function get_research_articles_min_words(): int {
        return self::sanitize_research_articles_min_words( get_option( 'presshub_ai_research_articles_min_words', 450 ) );
    }

    /** Maximum article length in words (400-3000, default 900). */
    public static function sanitize_research_articles_max_words( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        $n     = is_numeric( $value ) ? (int) $value : 900;
        return max( 400, min( 3000, $n ) );
    }

    public static function get_research_articles_max_words(): int {
        return self::sanitize_research_articles_max_words( get_option( 'presshub_ai_research_articles_max_words', 900 ) );
    }

    /** Topic chooser prompt text; an empty value uses the built-in asset. */
    public static function sanitize_research_topic_prompt( $value ): string {
        return self::sanitize_editorial_prompt_text( $value );
    }

    /**
     * sha256 of earlier shipped topic chooser prompts (trimmed, LF line endings).
     * A stored prompt that still equals one was never edited, so it is replaced
     * by the current default; an edited prompt is kept (design principle 7.3).
     */
    private const LEGACY_RESEARCH_TOPIC_PROMPT_HASHES = [
        'f6f3ad65082a350efff8ec7702bb84468697f5b36138ad66dc2ab369becf63d1', // #434: before #460 (no story_summary/key_names; string web queries).
        'd95ef1f0db2d5ac6c4666f434594e0bc9e1089187be1f21af7225cd213de07a5', // #460/#462-pre: no per-query language objects (#462).
        'fc5e72b1b09876831b6b61c28561e3add64a4cc9c670ae4d59846bb68c3f085a', // #564/#633-pre: rigid story_summary/key_names/count rules in prompt.
    ];

    public static function is_legacy_research_topic_prompt( string $prompt ): bool {
        $normalized = trim( str_replace( [ "\r\n", "\r" ], "\n", $prompt ) );
        return in_array( hash( 'sha256', $normalized ), self::LEGACY_RESEARCH_TOPIC_PROMPT_HASHES, true );
    }

    /** Replace an unedited old default with the current asset, persist it and log it (#485). */
    private static function upgrade_legacy_research_topic_prompt( string $stored ): string {
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        $option  = 'presshub_ai_research_topic_prompt';
        $default = PressHub_AI_Prompt_Loader::get_research_topic_selector_prompt();
        update_option( $option, $default );
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Saved topic chooser prompt was an unedited older built-in default; upgraded to the current default.', [
                'option'       => $option,
                'stored_hash'  => md5( trim( str_replace( [ "\r\n", "\r" ], "\n", $stored ) ) ),
                'current_hash' => md5( trim( str_replace( [ "\r\n", "\r" ], "\n", $default ) ) ),
            ] );
        }
        return $default;
    }

    /** Seed the topic chooser prompt from assets/prompts/research/topic_selector.txt when never saved, or upgrade an unedited old default. */
    public static function seed_default_research_topic_prompt( bool $force = false ): void {
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        $option  = 'presshub_ai_research_topic_prompt';
        $current = get_option( $option, null );
        if ( null === $current || $force ) {
            try {
                update_option( $option, PressHub_AI_Prompt_Loader::get_research_topic_selector_prompt() );
            } catch ( \Throwable $e ) {
                // Missing asset: the getter fails loudly at call time.
            }
            return;
        }
        if ( is_string( $current ) && self::is_legacy_research_topic_prompt( $current ) ) {
            try {
                self::upgrade_legacy_research_topic_prompt( $current );
            } catch ( \Throwable $e ) {
                // Missing asset: the getter fails loudly at call time.
            }
        }
    }

    public static function get_research_topic_prompt(): string {
        $stored = get_option( 'presshub_ai_research_topic_prompt', '' );
        if ( is_string( $stored ) && '' !== trim( $stored ) ) {
            if ( self::is_legacy_research_topic_prompt( $stored ) ) {
                return self::upgrade_legacy_research_topic_prompt( $stored );
            }
            return $stored;
        }
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        return PressHub_AI_Prompt_Loader::get_research_topic_selector_prompt();
    }

    // ------------------------------------------------------------------
    // #536 slice 1: editorial principles for the Research Orchestrator.
    // ------------------------------------------------------------------

    /** Prompt text fields are plain textarea text; empty means use the built-in asset. */
    public static function sanitize_research_principles( $value ): string {
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        $text = (string) wp_unslash( $value );
        if ( function_exists( 'wp_check_invalid_utf8' ) ) {
            $text = wp_check_invalid_utf8( $text );
        }
        $text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text );
        return trim( (string) $text );
    }

    /** Editorial principles characters sent to the Orchestrator (500-10000, default 4000). */
    public static function sanitize_research_principles_max_chars( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        $n     = is_numeric( $value ) ? (int) $value : 4000;
        return max( 500, min( 10000, $n ) );
    }

    public static function get_research_principles_max_chars(): int {
        return self::sanitize_research_principles_max_chars( get_option( 'presshub_ai_research_principles_max_chars', 4000 ) );
    }

    /** Article characters reviewed against the principles (2000-30000, default 12000). */
    public static function sanitize_research_principles_review_chars( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        $n     = is_numeric( $value ) ? (int) $value : 12000;
        return max( 2000, min( 30000, $n ) );
    }

    public static function get_research_principles_review_chars(): int {
        return self::sanitize_research_principles_review_chars( get_option( 'presshub_ai_research_principles_review_chars', 12000 ) );
    }

    // #536 slice 4: accepted lessons sent to the Orchestrator (count 1-50 default 20; chars 200-5000 default 2000).
    public static function sanitize_research_lessons_max_count( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        $n     = is_numeric( $value ) ? (int) $value : 20;
        return max( 1, min( 50, $n ) );
    }

    public static function get_research_lessons_max_count(): int {
        return self::sanitize_research_lessons_max_count( get_option( 'presshub_ai_research_lessons_max_count', 20 ) );
    }

    public static function sanitize_research_lessons_max_chars( $value ): int {
        $value = is_scalar( $value ) ? wp_unslash( $value ) : '';
        $n     = is_numeric( $value ) ? (int) $value : 2000;
        return max( 200, min( 5000, $n ) );
    }

    public static function get_research_lessons_max_chars(): int {
        return self::sanitize_research_lessons_max_chars( get_option( 'presshub_ai_research_lessons_max_chars', 2000 ) );
    }

    /**
     * sha256 hashes of earlier shipped editorial principles defaults (trimmed,
     * LF line endings). An unedited stored copy is upgraded to the current
     * asset; an edited prompt is kept (design principle 7.3).
     */
    private const LEGACY_RESEARCH_PRINCIPLES_HASHES = [
        'db25efe852a356ce2c40e64f60d04c07e6e9bb9c313e160a4db555c3add08ef6', // #536 slice 1: before #566 (no Originality & Source-Tier Diversity principle).
    ];

    public static function is_legacy_research_principles( string $prompt ): bool {
        $normalized = trim( str_replace( [ "\r\n", "\r" ], "\n", $prompt ) );
        return in_array( hash( 'sha256', $normalized ), self::LEGACY_RESEARCH_PRINCIPLES_HASHES, true );
    }

    /** Replace an unedited old editorial principles default with the current asset and log it. */
    private static function upgrade_legacy_research_principles( string $stored ): string {
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        $option  = 'presshub_ai_research_principles';
        $default = PressHub_AI_Prompt_Loader::get_research_editorial_principles();
        update_option( $option, $default );
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Saved editorial principles were an unedited older built-in default; upgraded to the current default.', [
                'option'       => $option,
                'stored_hash'  => md5( trim( str_replace( [ "\r\n", "\r" ], "\n", $stored ) ) ),
                'current_hash' => md5( trim( str_replace( [ "\r\n", "\r" ], "\n", $default ) ) ),
            ] );
        }
        return $default;
    }

    /** Seed editorial principles from assets/prompts/research/editorial_principles.txt when never saved, or upgrade an unedited old default. */
    public static function seed_default_research_principles( bool $force = false ): void {
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        $option  = 'presshub_ai_research_principles';
        $current = get_option( $option, null );
        if ( null === $current || $force ) {
            try {
                update_option( $option, PressHub_AI_Prompt_Loader::get_research_editorial_principles() );
            } catch ( \Throwable $e ) {
                // Missing asset: the getter fails loudly at call time.
            }
            return;
        }
        if ( is_string( $current ) && self::is_legacy_research_principles( $current ) ) {
            try {
                self::upgrade_legacy_research_principles( $current );
            } catch ( \Throwable $e ) {
                // Missing asset: the getter fails loudly at call time.
            }
        }
    }

    public static function get_research_principles(): string {
        $stored = get_option( 'presshub_ai_research_principles', '' );
        if ( is_string( $stored ) && '' !== trim( $stored ) ) {
            if ( self::is_legacy_research_principles( $stored ) ) {
                return self::upgrade_legacy_research_principles( $stored );
            }
            return $stored;
        }
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        return PressHub_AI_Prompt_Loader::get_research_editorial_principles();
    }

    // ------------------------------------------------------------------
    // Daily News Research Articles slice 2 (#428/#439): team switches and
    // the single-writer article prompt (#411 off/fallback only).
    // ------------------------------------------------------------------

    public static function sanitize_research_writer_prompt( $value ): string {
        return self::sanitize_editorial_prompt_text( $value );
    }

}
