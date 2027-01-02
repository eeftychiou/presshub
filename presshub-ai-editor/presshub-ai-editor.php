<?php
/**
 * Plugin Name: PressHub AI Co-Pilot
 * Description: AI Co-Authoring and Editorial Workflow for PressHub.
 * Version: 2.143.71
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Tested up to: 6.7
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: presshub-ai-editor
 * Domain Path: /languages
 * Author: Antigravity
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * 1.2.8 migration: the default max_tokens rose 2000 -> 3000 -> 10000.
 * A stored per-provider max_tokens option beats the default, so installs
 * that saved settings while 2000 was the default would stay capped at
 * 2000 forever. If a stored value equals the OLD default (2000) it was
 * almost certainly never a deliberate choice — delete it so the new
 * default applies. Custom values (anything else) are left untouched.
 * Runs once; guarded by the presshub_ai_migrated_max_tokens flag.
 */
if ( ! function_exists( 'presshub_ai_migrate_max_tokens_defaults' ) ) {
    function presshub_ai_migrate_max_tokens_defaults() {
        if ( '1' === get_option( 'presshub_ai_migrated_max_tokens', '0' ) ) {
            return;
        }
        foreach ( array( 'openai', 'anthropic', 'gemini' ) as $provider ) {
            $option = 'presshub_ai_max_tokens_' . $provider;
            $value  = class_exists( 'PressHub_Settings_Cleanup' ) ? PressHub_Settings_Cleanup::read_removed( $option, 0 ) : get_option( $option, 0 );
            if ( 2000 === (int) $value ) {
                delete_option( $option );
            }
        }
        update_option( 'presshub_ai_migrated_max_tokens', '1', false );
    }
}
add_action( 'admin_init', 'presshub_ai_migrate_max_tokens_defaults' );

/**
 * 2.52.0: policy fiches in social copy and shorts got 800 characters, which
 * after the block's instructions left too little room for a fiche, so most
 * fiches were never sent there. The default is now 1,200 and the framing-only
 * block has a short header. A saved budget that still equals the old default
 * (the Editorial knowledge section saves every row) is raised to the new
 * default; any other value was chosen by an editor and is kept. Runs once;
 * guarded by the presshub_ai_migrated_social_fiche_budgets flag.
 */
if ( ! function_exists( 'presshub_ai_migrate_social_fiche_budgets' ) ) {
    function presshub_ai_migrate_social_fiche_budgets() {
        if ( '1' === get_option( 'presshub_ai_migrated_social_fiche_budgets', '0' ) || ! class_exists( 'PressHub_AI_Policy_Fiches' ) ) {
            return;
        }
        $stored = get_option( 'presshub_ai_policy_fiches_budgets', [] );
        if ( is_array( $stored ) && $stored ) {
            $raised = [];
            foreach ( [ 'social_copy_', 'social_tiktok_shorts' ] as $action ) {
                if ( isset( $stored[ $action ] ) && PressHub_AI_Policy_Fiches::OLD_SOCIAL_BUDGET === (int) $stored[ $action ] ) {
                    $stored[ $action ] = PressHub_AI_Policy_Fiches::BUDGETS[ $action ];
                    $raised[]          = $action;
                }
            }
            if ( $raised ) {
                update_option( 'presshub_ai_policy_fiches_budgets', $stored );
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::info( 'Policy fiche budgets for social copy raised to the new default', [ 'actions' => $raised, 'from' => PressHub_AI_Policy_Fiches::OLD_SOCIAL_BUDGET ] );
                }
            }
        }
        update_option( 'presshub_ai_migrated_social_fiche_budgets', '1', false );
    }
}
add_action( 'admin_init', 'presshub_ai_migrate_social_fiche_budgets' );

/**
 * #263 repair: earlier saves unslashed JSON-encoded briefing sources, which
 * turned "Η" escapes into literal "u0397" text in names, categories
 * and notes. Turns such sequences (non-ASCII code points only, so ordinary
 * Latin text is never touched) back into characters. Runs once; guarded by
 * the presshub_ai_migrated_source_unicode flag.
 */
if ( ! function_exists( 'presshub_ai_migrate_repair_source_unicode' ) ) {
    function presshub_ai_migrate_repair_source_unicode() {
        if ( '1' === get_option( 'presshub_ai_migrated_source_unicode', '0' ) ) {
            return;
        }
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            return;
        }
        $sources = get_option( 'presshub_ai_briefing_sources', null );
        if ( is_array( $sources ) ) {
            $changed = false;
            foreach ( $sources as $i => $src ) {
                if ( ! is_array( $src ) ) {
                    continue;
                }
                foreach ( array( 'name', 'category', 'notes' ) as $field ) {
                    if ( isset( $src[ $field ] ) && is_string( $src[ $field ] ) ) {
                        $fixed = PressHub_AI_Settings_Storage::repair_unslashed_unicode( $src[ $field ] );
                        if ( $fixed !== $src[ $field ] ) {
                            $sources[ $i ][ $field ] = $fixed;
                            $changed                 = true;
                        }
                    }
                }
            }
            if ( $changed ) {
                update_option( 'presshub_ai_briefing_sources', $sources, false );
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::info( 'Repaired unslashed unicode in briefing source names (#263)', array( 'sources' => count( $sources ) ) );
                }
            }
        }
        update_option( 'presshub_ai_migrated_source_unicode', '1', false );
    }
}
add_action( 'admin_init', 'presshub_ai_migrate_repair_source_unicode' );

/**
 * Purge legacy flat provider tuning options (max_tokens, temperature, timeout)
 * from wp_options so they no longer shadow Provider Store records.
 * Also migrate any uncustomized 16384 provider records in Provider Store to 20000.
 */
if ( ! function_exists( 'presshub_ai_migrate_purge_legacy_provider_tuning' ) ) {
    function presshub_ai_migrate_purge_legacy_provider_tuning() {
        if ( '1' === get_option( 'presshub_ai_migrated_provider_store_precedence', '0' ) ) {
            return;
        }

        foreach ( array( 'openai', 'anthropic', 'gemini' ) as $provider ) {
            delete_option( 'presshub_ai_max_tokens_' . $provider );
            delete_option( 'presshub_ai_temperature_' . $provider );
            delete_option( 'presshub_ai_timeout_' . $provider );
        }

        if ( class_exists( 'PressHub_AI_Provider_Store' ) ) {
            $providers = PressHub_AI_Provider_Store::get_all( false );
            $mutated   = false;
            foreach ( $providers as $i => $prov ) {
                if ( isset( $prov['max_tokens'] ) && 16384 === (int) $prov['max_tokens'] ) {
                    $providers[ $i ]['max_tokens'] = 20000;
                    $mutated = true;
                }
            }
            if ( $mutated ) {
                update_option( PressHub_AI_Provider_Store::OPTION_CONFIGURED_PROVIDERS, $providers, false );
            }
        }

        update_option( 'presshub_ai_migrated_provider_store_precedence', '1', false );
    }
}
add_action( 'admin_init', 'presshub_ai_migrate_purge_legacy_provider_tuning' );

define( 'PRESSHUB_AI_VERSION', '2.143.71' );
define( 'PRESSHUB_AI_DIR', plugin_dir_path( __FILE__ ) );
define( 'PRESSHUB_AI_URL', plugin_dir_url( __FILE__ ) );

// PressHub Social Subsystem Constants (Unified)
if ( ! defined( 'PRESSHUB_SOCIAL_VERSION' ) ) {
    define( 'PRESSHUB_SOCIAL_VERSION', PRESSHUB_AI_VERSION );
}
if ( ! defined( 'PRESSHUB_SOCIAL_FILE' ) ) {
    define( 'PRESSHUB_SOCIAL_FILE', __FILE__ );
}
if ( ! defined( 'PRESSHUB_SOCIAL_PATH' ) ) {
    define( 'PRESSHUB_SOCIAL_PATH', PRESSHUB_AI_DIR );
}
if ( ! defined( 'PRESSHUB_SOCIAL_URL' ) ) {
    define( 'PRESSHUB_SOCIAL_URL', PRESSHUB_AI_URL );
}

// Include classes
require_once PRESSHUB_AI_DIR . 'includes/class-provider-defaults.php';
require_once PRESSHUB_AI_DIR . 'includes/class-provider-store.php';
require_once PRESSHUB_AI_DIR . 'includes/class-trace.php';
require_once PRESSHUB_AI_DIR . 'includes/class-secret-masker.php';
require_once PRESSHUB_AI_DIR . 'includes/class-log-paths.php';
require_once PRESSHUB_AI_DIR . 'includes/class-logger.php';
// Concern #2 split: load settings modules in parallel with the
// legacy facade. Cutover happens in T5; until then the
// `PressHub_AI_Settings` facade retains its full sanitise_*/render_*
// surface (PHP allows both an old class and a new, differently-named
// class to coexist in the same runtime).
require_once PRESSHUB_AI_DIR . 'includes/class-capabilities.php';
require_once PRESSHUB_AI_DIR . 'includes/class-admin-menu.php';
require_once PRESSHUB_AI_DIR . 'includes/class-settings-storage.php';
require_once PRESSHUB_AI_DIR . 'includes/class-settings-render.php';
// #247: a changed login or secret forgets its last connection test.
require_once PRESSHUB_AI_DIR . 'includes/class-connection-status.php';
PressHub_Connection_Status::register_hooks();
// #236: the AI models table; a model of the wrong type is never stored.
require_once PRESSHUB_AI_DIR . 'includes/class-model-tasks.php';
PressHub_Model_Tasks::register_hooks();
PressHub_Model_Catalog::register_hooks();
require_once PRESSHUB_AI_DIR . 'includes/class-settings-migration.php';
require_once PRESSHUB_AI_DIR . 'includes/class-settings.php';
require_once PRESSHUB_AI_DIR . 'includes/class-image-prompt-templates.php';
require_once PRESSHUB_AI_DIR . 'includes/class-metaboxes.php';
require_once PRESSHUB_AI_DIR . 'includes/class-ajax-handlers.php';
require_once PRESSHUB_AI_DIR . 'includes/class-api-client.php';
require_once PRESSHUB_AI_DIR . 'includes/class-seo.php';
require_once PRESSHUB_AI_DIR . 'includes/class-qa-reviewer.php';
require_once PRESSHUB_AI_DIR . 'includes/class-qa-review-store.php';
// #546: warning email to all editors on a failed legal check or missing-reply hold.
require_once PRESSHUB_AI_DIR . 'includes/class-legal-warnings.php';
require_once PRESSHUB_AI_DIR . 'includes/class-publish-gate.php';
require_once PRESSHUB_AI_DIR . 'includes/class-qa-reviews-admin.php';
require_once PRESSHUB_AI_DIR . 'includes/class-qa-held-admin.php';
require_once PRESSHUB_AI_DIR . 'includes/class-workflow.php';
require_once PRESSHUB_AI_DIR . 'includes/class-research-cleanup.php';
require_once PRESSHUB_AI_DIR . 'includes/class-research-live-stories.php';
PressHub_AI_Research_Live_Stories::register_hooks();
if ( file_exists( PRESSHUB_AI_DIR . 'includes/class-log-exposure-check.php' ) ) {
    require_once PRESSHUB_AI_DIR . 'includes/class-log-exposure-check.php';
}
require_once PRESSHUB_AI_DIR . 'includes/class-preset-sanitizer.php';
require_once PRESSHUB_AI_DIR . 'includes/class-preset-store.php';
require_once PRESSHUB_AI_DIR . 'includes/class-preset-resolver.php';
require_once PRESSHUB_AI_DIR . 'includes/class-admin-presets.php';
require_once PRESSHUB_AI_DIR . 'includes/class-author-presets.php';
require_once PRESSHUB_AI_DIR . 'includes/class-context-estimator.php';
require_once PRESSHUB_AI_DIR . 'includes/class-prompt-loader.php';
require_once PRESSHUB_AI_DIR . 'includes/class-news-harvester.php';
require_once PRESSHUB_AI_DIR . 'includes/class-pool-cleaner.php';
require_once PRESSHUB_AI_DIR . 'includes/class-imap-client.php';
require_once PRESSHUB_AI_DIR . 'includes/class-smtp-client.php';
require_once PRESSHUB_AI_DIR . 'includes/class-mime-parser.php';
require_once PRESSHUB_AI_DIR . 'includes/class-press-release-inbox.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-monitor.php';
require_once PRESSHUB_AI_DIR . 'includes/class-document-portal.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-trending.php';
require_once PRESSHUB_AI_DIR . 'includes/class-embeds.php';
require_once PRESSHUB_AI_DIR . 'includes/class-news-curator.php';
require_once PRESSHUB_AI_DIR . 'includes/class-podcast-producer.php';
require_once PRESSHUB_AI_DIR . 'includes/class-podcast-translations.php';
if ( function_exists( 'add_action' ) ) {
    add_action( 'before_delete_post', [ 'PressHub_AI_Podcast_Translations', 'on_before_delete_post' ] );
}
require_once PRESSHUB_AI_DIR . 'includes/class-audio-synthesizer.php';
require_once PRESSHUB_AI_DIR . 'includes/class-podcast-mp3.php';
require_once PRESSHUB_AI_DIR . 'includes/class-briefing-admin.php';
require_once PRESSHUB_AI_DIR . 'includes/class-token-logger.php';
require_once PRESSHUB_AI_DIR . 'includes/class-generation-recorder.php';
// 2.99.0: numbered versions of the prompt studio's prompts, linked to the generations that used them.
require_once PRESSHUB_AI_DIR . 'includes/class-prompt-versions.php';
PressHub_AI_Prompt_Versions::register_hooks();
require_once PRESSHUB_AI_DIR . 'includes/class-tts-call-recorder.php';
require_once PRESSHUB_AI_DIR . 'includes/class-tts-rate-limiter.php';
require_once PRESSHUB_AI_DIR . 'includes/class-tts-pronunciations.php';
require_once PRESSHUB_AI_DIR . 'includes/class-number-digits.php';
require_once PRESSHUB_AI_DIR . 'includes/class-generation-inspector.php';
require_once PRESSHUB_AI_DIR . 'includes/class-audit-logger.php';
require_once PRESSHUB_AI_DIR . 'includes/class-memory-store.php';
require_once PRESSHUB_AI_DIR . 'includes/class-memory-digest-builder.php';
require_once PRESSHUB_AI_DIR . 'includes/class-memory-rollup-builder.php';
require_once PRESSHUB_AI_DIR . 'includes/class-memory-context-builder.php';
require_once PRESSHUB_AI_DIR . 'includes/class-memory-editor.php';
require_once PRESSHUB_AI_DIR . 'includes/class-editorial-agenda.php';
require_once PRESSHUB_AI_DIR . 'includes/class-stakeholders.php';
require_once PRESSHUB_AI_DIR . 'includes/class-knowledge-cuts.php';
require_once PRESSHUB_AI_DIR . 'includes/class-research-story-scope.php';
require_once PRESSHUB_AI_DIR . 'includes/class-daily-dossier.php';
require_once PRESSHUB_AI_DIR . 'includes/class-gemini-batch.php';
require_once PRESSHUB_AI_DIR . 'includes/class-tts-batch.php';
PressHub_AI_TTS_Batch::register_hooks();
require_once PRESSHUB_AI_DIR . 'includes/class-gemini-batch-probe.php';
require_once PRESSHUB_AI_DIR . 'includes/class-memory-bridge.php';
PressHub_AI_Memory_Bridge::register_hooks();
require_once PRESSHUB_AI_DIR . 'includes/class-policy-fiches.php';
require_once PRESSHUB_AI_DIR . 'includes/class-fact-checks.php';
require_once PRESSHUB_AI_DIR . 'includes/class-corrections.php';
// #429: Daily News Research Articles slice 1 (web search providers, safe fetch, Web research model row).
require_once PRESSHUB_AI_DIR . 'includes/class-web-search.php';
// #433: Daily News Research Articles slice 2A (evidence pack, cuts, memory recall).
require_once PRESSHUB_AI_DIR . 'includes/class-research-evidence.php';
// #434: Daily News Research Articles slice 2B (topic chooser, repeat ledger, Research writer row).
require_once PRESSHUB_AI_DIR . 'includes/class-research-topic-selector.php';
// #520: email alerts to Research approvers when checks stop a draft or a run fails.
require_once PRESSHUB_AI_DIR . 'includes/class-research-notifications.php';
// #536 slice 2: principles departure review and note to approvers.
require_once PRESSHUB_AI_DIR . 'includes/class-research-principles.php';
// #473 (S2a): research orchestrator core, tool loop, limits, escalation.
require_once PRESSHUB_AI_DIR . 'includes/class-research-orchestrator.php';
require_once PRESSHUB_AI_DIR . 'includes/class-academic-search.php';
// AI journalist team drafting pipeline core, research profile and Preview (#428/#430).
require_once PRESSHUB_AI_DIR . 'includes/class-journalist-team.php';
require_once PRESSHUB_AI_DIR . 'includes/class-journalist-history.php';
require_once PRESSHUB_AI_DIR . 'includes/class-journalist-research-profile.php';
require_once PRESSHUB_AI_DIR . 'includes/class-journalist-pipeline.php';
require_once PRESSHUB_AI_DIR . 'includes/class-research-articles.php';
PressHub_AI_Research_Articles::register_hooks();
require_once PRESSHUB_AI_DIR . 'includes/class-research-articles-admin.php';
PressHub_AI_Research_Articles_Admin::register_hooks();
require_once PRESSHUB_AI_DIR . 'includes/class-journalist-questions.php';
PressHub_AI_Journalist_Questions::register_hooks();
require_once PRESSHUB_AI_DIR . 'includes/class-journalist-approval.php';
PressHub_AI_Journalist_Approval::register_hooks();
require_once PRESSHUB_AI_DIR . 'includes/class-approval-mail-store.php';
PressHub_AI_Approval_Mail_Store::register_hooks();
require_once PRESSHUB_AI_DIR . 'includes/class-approval-mailer.php';
require_once PRESSHUB_AI_DIR . 'includes/class-approval-mailbox.php';
PressHub_AI_Approval_Mailbox::register_hooks();
require_once PRESSHUB_AI_DIR . 'includes/class-research-corrections.php';
PressHub_AI_Research_Corrections::register_hooks();
// #536 slice 4: local research lessons store and editor acceptance screen.
require_once PRESSHUB_AI_DIR . 'includes/class-research-lessons.php';
PressHub_AI_Research_Lessons::register_hooks();
require_once PRESSHUB_AI_DIR . 'includes/class-fiches-admin.php';
require_once PRESSHUB_AI_DIR . 'includes/class-help-admin.php';
require_once PRESSHUB_AI_DIR . 'includes/class-update-backup.php';
require_once PRESSHUB_AI_DIR . 'includes/class-settings-transfer.php';
require_once PRESSHUB_AI_DIR . 'includes/class-settings-cleanup.php';
require_once PRESSHUB_AI_DIR . 'includes/class-diagnostics-export.php';
PressHub_AI_Diagnostics_Export::register_hooks();
require_once PRESSHUB_AI_DIR . 'includes/class-social-meta.php';

// Social Auto-Post Subsystem Classes
require_once PRESSHUB_AI_DIR . 'includes/class-social-logger.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-prompt-loader.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-settings-storage.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-activator.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-queue.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-posting-times.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-tiktok-narrator.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-image-library.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-ai-json.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-post-images.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-tiktok-shorts.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-story-check.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-trending-short.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-strips.php';
PressHub_Social_Strips::register_hooks();
require_once PRESSHUB_AI_DIR . 'includes/class-social-light-story.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-post-gate.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-tiktok-music.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-youtube.php';
PressHub_Social_TikTok_Shorts::register_hooks();
PressHub_Social_YouTube::register_hooks();
PressHub_Social_Post_Images::register_hooks();
PressHub_Social_Light_Story::register_hooks();
require_once PRESSHUB_AI_DIR . 'includes/class-social-meta-api-client.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-worker-client.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-ai-copywriter.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-dispatcher.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-metabox.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-queue-admin.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-settings-render.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-settings.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-ajax-handlers.php';
require_once PRESSHUB_AI_DIR . 'includes/class-social-rest-controller.php';
require_once PRESSHUB_AI_DIR . 'includes/class-export-pull-controller.php';

// TikTok photo posts: link card instead of TikTok's player.
PressHub_AI_Embeds::register();

// Register Social REST API routes
add_action( 'rest_api_init', [ 'PressHub_Social_REST_Controller', 'register_routes' ] );
add_action( 'rest_api_init', [ 'PressHub_AI_Export_Pull_Controller', 'register_routes' ] );
add_action( 'rest_api_init', [ 'PressHub_AI_Social_Monitor', 'register_routes' ] );
add_action( 'rest_api_init', [ 'PressHub_AI_Document_Portal', 'register_routes' ] );

// Register Social custom cron schedule interval
add_filter( 'cron_schedules', function( array $schedules ): array { // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- the social queue needs a one-minute interval.
    if ( ! isset( $schedules['presshub_social_interval'] ) ) {
        $schedules['presshub_social_interval'] = [
            'interval' => 60,
            'display'  => did_action( 'init' ) ? __( 'Every Minute (PressHub Social)', 'presshub-ai-editor' ) : 'Every Minute (PressHub Social)',
        ];
    }
    return $schedules;
} );

// Hook Social cron action to dispatcher
add_action( 'presshub_social_cron_dispatch', [ 'PressHub_Social_Dispatcher', 'process_due_queue' ] );

// Hook post status transition for social auto-posting (priority 20 runs after editorial workflow gate)
add_action( 'transition_post_status', [ 'PressHub_Social_Dispatcher', 'handle_post_status_transition' ], 20, 3 );
// 2.100.1: the deferred enqueue of a post published in a cron request.
add_action( 'presshub_social_enqueue_post', [ 'PressHub_Social_Dispatcher', 'handle_enqueue_event' ], 10, 2 );

/**
 * Auto-update hardening: force the canonical plugin folder name during
 * upgrades.
 *
 * WordPress renames the freshly-extracted update folder to match the
 * name of the INSTALLED plugin folder. If that folder was renamed or
 * typo'd (e.g. 'pressshub-ai-editor') the rename target already exists
 * and the update fails with "Unable to rename the update to match the
 * existing directory". Forcing destination_name makes WP always install
 * into the canonical 'presshub-ai-editor' folder and re-point the
 * active-plugin entry, so folder-name drift can never block updates.
 *
 * @since 1.2.0
 */
add_filter(
    'upgrader_package_options',
    function ( $options ) {
        if ( empty( $options['hook_extra']['plugin'] ) || ! is_string( $options['hook_extra']['plugin'] ) ) {
            return $options;
        }
        if ( false !== strpos( $options['hook_extra']['plugin'], 'presshub-ai-editor.php' ) ) {
            $options['destination_name'] = 'presshub-ai-editor';
        }
        return $options;
    }
);

/**
 * Activation: create custom database tables and schedule background crons.
 */
function presshub_ai_activate() {
    PressHub_AI_Token_Logger::create_table();
    PressHub_AI_Audit_Logger::create_table();
    PressHub_AI_Memory_Store::create_tables();
    PressHub_AI_Generation_Recorder::create_table();
    PressHub_AI_Prompt_Versions::create_tables();
    PressHub_AI_QA_Review_Store::create_table();
    if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
        PressHub_AI_Journalist_History::create_table();
    }
    PressHub_AI_Journalist_Questions::create_table();
    PressHub_AI_Journalist_Approval::create_table();
    if ( class_exists( 'PressHub_AI_Research_Orchestrator' ) ) {
        PressHub_AI_Research_Orchestrator::create_table();
    }
    if ( class_exists( 'PressHub_AI_Research_Lessons' ) ) {
        PressHub_AI_Research_Lessons::create_table();
    }
    if ( class_exists( 'PressHub_AI_Approval_Mail_Store' ) ) {
        PressHub_AI_Approval_Mail_Store::create_table();
    }
    if ( function_exists( 'presshub_ai_schedule_briefing_crons' ) ) {
        presshub_ai_schedule_briefing_crons();
    }
    if ( ! wp_next_scheduled( 'presshub_ai_prune_token_logs' ) ) {
        wp_schedule_event( time(), 'daily', 'presshub_ai_prune_token_logs' );
    }
    if ( ! wp_next_scheduled( 'presshub_ai_prune_audit_logs' ) ) {
        wp_schedule_event( time(), 'daily', 'presshub_ai_prune_audit_logs' );
    }
    if ( ! wp_next_scheduled( 'presshub_ai_prune_memory_entries' ) ) {
        wp_schedule_event( time(), 'daily', 'presshub_ai_prune_memory_entries' );
    }
    if ( ! wp_next_scheduled( PressHub_AI_Generation_Recorder::PRUNE_HOOK ) ) {
        wp_schedule_event( time(), 'daily', PressHub_AI_Generation_Recorder::PRUNE_HOOK );
    }
    if ( ! wp_next_scheduled( 'presshub_ai_prune_log_files' ) ) {
        wp_schedule_event( time(), 'daily', 'presshub_ai_prune_log_files' );
    }
    PressHub_AI_Memory_Rollup_Builder::ensure_cron_scheduled();
    if ( class_exists( 'PressHub_AI_Research_Articles' ) ) {
        PressHub_AI_Research_Articles::ensure_cron_scheduled();
    }
    if ( class_exists( 'PressHub_Social_Activator' ) ) {
        PressHub_Social_Activator::activate();
    }
}
register_activation_hook( __FILE__, 'presshub_ai_activate' );

/**
 * Deactivation: clear all scheduled crons so a deactivated plugin stops
 * scheduling work. Options, user metas and research posts are deliberately
 * kept on deactivation — uninstall.php removes them on full uninstall.
 */
function presshub_ai_deactivate() {
    wp_clear_scheduled_hook( 'presshub_ai_cleanup_research' );
    wp_clear_scheduled_hook( 'presshub_ai_do_research' );
    wp_clear_scheduled_hook( 'presshub_daily_news_harvest' );
    wp_clear_scheduled_hook( 'presshub_daily_news_generate' );
    wp_clear_scheduled_hook( 'presshub_noon_news_harvest' );
    wp_clear_scheduled_hook( 'presshub_noon_news_generate' );
    wp_clear_scheduled_hook( 'presshub_ai_retry_podcast_synthesis' );
    wp_clear_scheduled_hook( 'presshub_ai_prune_token_logs' );
    wp_clear_scheduled_hook( 'presshub_ai_prune_audit_logs' );
    wp_clear_scheduled_hook( 'presshub_ai_prune_memory_entries' );
    wp_clear_scheduled_hook( PressHub_AI_Generation_Recorder::PRUNE_HOOK );
    wp_clear_scheduled_hook( 'presshub_ai_prune_log_files' );
    wp_clear_scheduled_hook( PressHub_AI_Social_Trending::CRON_HOOK );
    wp_clear_scheduled_hook( PressHub_AI_Social_Trending::SLOT_HOOK );
    wp_clear_scheduled_hook( PressHub_Social_Light_Story::CRON_HOOK );
    wp_clear_scheduled_hook( PressHub_AI_Research_Articles::TICK_HOOK );
    if ( function_exists( 'wp_unschedule_hook' ) ) {
        wp_unschedule_hook( PressHub_AI_Social_Trending::AI_IMAGE_HOOK ); // Its events carry arguments.
        wp_unschedule_hook( PressHub_AI_Podcast_Mp3::DELETE_WAV_HOOK );
    }
    PressHub_AI_Memory_Rollup_Builder::clear_cron();
    if ( class_exists( 'PressHub_Social_Activator' ) ) {
        PressHub_Social_Activator::deactivate();
    }
}
register_deactivation_hook( __FILE__, 'presshub_ai_deactivate' );

// Prune token logs cron action
add_action( 'presshub_ai_prune_token_logs', function() {
    if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
        $days    = PressHub_AI_Settings_Storage::get_token_log_retention_days();
        $deleted = PressHub_AI_Token_Logger::prune_old_logs( $days );
        PressHub_AI_Logger::info( 'Token log pruned', [ 'rows_deleted' => $deleted, 'retention_days' => $days ] );
    }
} );

// Prune audit logs cron action
add_action( 'presshub_ai_prune_audit_logs', function() {
    if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
        PressHub_AI_Audit_Logger::prune_logs( PressHub_AI_Settings_Storage::get_audit_log_retention_days() );
    }
} );

// Prune rotated log files cron action (Issue #138; retention is Settings-First)
add_action( 'presshub_ai_prune_log_files', function() {
    $days    = PressHub_AI_Settings_Storage::get_log_file_retention_days();
    $deleted = PressHub_AI_Log_Paths::prune_rotated_files( $days );
    PressHub_AI_Logger::info( 'Rotated log files pruned', [ 'files_deleted' => $deleted, 'retention_days' => $days ] );
} );

// Prune memory entries cron action (Issue #132)
add_action( 'presshub_ai_prune_memory_entries', function() {
    if ( class_exists( 'PressHub_AI_Memory_Store' ) ) {
        PressHub_AI_Memory_Store::prune_old_entries();
    }
} );

// Prune generation records cron action (retention is Settings-First)
add_action( PressHub_AI_Generation_Recorder::PRUNE_HOOK, function() {
    if ( class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
        PressHub_AI_Generation_Recorder::prune( PressHub_AI_Settings_Storage::get_generation_record_retention_days() );
    }
} );


// Initialize GitHub Update Checker
// PRESSHUB_AI_SKIP_UPDATE_CHECKER lets hosts (and the unit-test harness)
// disable the embedded updater without deleting the library.
if ( ! defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' )
    && file_exists( PRESSHUB_AI_DIR . 'includes/plugin-update-checker/plugin-update-checker.php' ) ) {
    require_once PRESSHUB_AI_DIR . 'includes/plugin-update-checker/plugin-update-checker.php';
    
    $presshub_update_checker = YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
        'https://github.com/eeftychiou/presshub/',
        __FILE__,
        'presshub-ai-editor'
    );
    
    $presshub_update_checker->setBranch( 'main' );
    $presshub_update_checker->getVcsApi()->enableReleaseAssets( '/^presshub-ai-editor.*\.zip$/i' );
    
    $github_token = get_option( 'presshub_ai_github_token' );
    if ( ! empty( $github_token ) ) {
        $presshub_update_checker->setAuthentication( $github_token );
    }
}

function presshub_ai_init() {
    PressHub_Admin_Menu::register_hooks();
    new PressHub_AI_Settings();
    new PressHub_AI_Metaboxes();
    new PressHub_AI_Ajax_Handlers();
    new PressHub_AI_Workflow();
    new PressHub_AI_Briefing_Admin();
    new PressHub_AI_Generation_Inspector();
    new PressHub_AI_QA_Reviews_Admin();
    new PressHub_AI_QA_Held_Admin();
    new PressHub_AI_Memory_Editor();
    PressHub_AI_Editorial_Agenda::register_hooks();
    PressHub_AI_Stakeholders::register_hooks();
    PressHub_AI_Policy_Fiches::register_hooks();
    PressHub_AI_Fact_Checks::register_hooks();
    PressHub_AI_Corrections::register_hooks();
    PressHub_AI_Journalist_Team::register_hooks();
    if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
        PressHub_AI_Journalist_History::register_hooks();
    }
    PressHub_AI_Daily_Dossier::register_hooks();
    PressHub_AI_Gemini_Batch_Probe::register_hooks();
    PressHub_AI_Memory_Bridge::register_hooks();
    new PressHub_AI_Fiches_Admin();
    new PressHub_AI_Help_Admin();
    new PressHub_AI_Update_Backup();
    PressHub_Settings_Transfer::register_hooks();
    PressHub_Settings_Cleanup::register_hooks();
    new PressHub_AI_Social_Meta();
    PressHub_AI_Audio_Synthesizer::register_hooks();
    PressHub_AI_Podcast_Mp3::register_hooks();
    PressHub_AI_Social_Trending::register_hooks();
    PressHub_AI_Research_Cleanup::register();
    if ( class_exists( 'PressHub_AI_Log_Exposure_Check' ) ) {
        PressHub_AI_Log_Exposure_Check::register();
    }
    PressHub_AI_Memory_Store::register_hooks();
    PressHub_AI_Memory_Digest_Builder::init();
    PressHub_AI_Memory_Rollup_Builder::init();
    PressHub_AI_Research_Topic_Selector::register_hooks();
    PressHub_AI_Research_Orchestrator::register_hooks();
    PressHub_AI_Web_Search::register_cli();
    PressHub_AI_Research_Evidence::register_cli();
    PressHub_AI_Research_Topic_Selector::register_cli();
    PressHub_AI_Research_Articles::register_hooks();
    PressHub_AI_Journalist_Questions::register_hooks();
    PressHub_AI_Journalist_Approval::register_hooks();
    PressHub_AI_Approval_Mailbox::register_hooks();

    // Issue #138 (Clean Slate): once per upgrade, drop the old fixed-name log files.
    PressHub_AI_Log_Paths::run_upgrade();
    if ( ! wp_next_scheduled( 'presshub_ai_prune_log_files' ) ) {
        wp_schedule_event( time(), 'daily', 'presshub_ai_prune_log_files' );
    }

    if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
        if ( get_option( PressHub_AI_Token_Logger::DB_VERSION_OPTION ) !== PressHub_AI_Token_Logger::DB_VERSION ) {
            PressHub_AI_Token_Logger::create_table();
        }
        if ( ! wp_next_scheduled( 'presshub_ai_prune_token_logs' ) ) {
            wp_schedule_event( time(), 'daily', 'presshub_ai_prune_token_logs' );
        }
    }

    if ( class_exists( 'PressHub_AI_Memory_Store' ) ) {
        if ( get_option( PressHub_AI_Memory_Store::DB_VERSION_OPTION ) !== PressHub_AI_Memory_Store::DB_VERSION ) {
            PressHub_AI_Memory_Store::create_tables();
        }
        if ( ! wp_next_scheduled( 'presshub_ai_prune_memory_entries' ) ) {
            wp_schedule_event( time(), 'daily', 'presshub_ai_prune_memory_entries' );
        }
        PressHub_AI_Memory_Rollup_Builder::ensure_cron_scheduled();
    }

    if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
        if ( get_option( PressHub_AI_Audit_Logger::DB_VERSION_OPTION ) !== PressHub_AI_Audit_Logger::DB_VERSION ) {
            PressHub_AI_Audit_Logger::create_table();
        }
        if ( ! wp_next_scheduled( 'presshub_ai_prune_audit_logs' ) ) {
            wp_schedule_event( time(), 'daily', 'presshub_ai_prune_audit_logs' );
        }
    }

    if ( class_exists( 'PressHub_AI_QA_Review_Store' ) ) {
        PressHub_AI_QA_Review_Store::maybe_upgrade();
    }

    if ( class_exists( 'PressHub_AI_Research_Orchestrator' ) ) {
        PressHub_AI_Research_Orchestrator::maybe_upgrade();
    }

    if ( class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
        if ( get_option( PressHub_AI_Generation_Recorder::DB_VERSION_OPTION ) !== PressHub_AI_Generation_Recorder::DB_VERSION ) {
            PressHub_AI_Generation_Recorder::create_table();
        }
        if ( ! wp_next_scheduled( PressHub_AI_Generation_Recorder::PRUNE_HOOK ) ) {
            wp_schedule_event( time(), 'daily', PressHub_AI_Generation_Recorder::PRUNE_HOOK );
        }
    }

    // Initialize Social Auto-Post Subsystem
    if ( class_exists( 'PressHub_Social_Settings_Storage' ) && method_exists( 'PressHub_Social_Settings_Storage', 'seed_defaults' ) ) {
        PressHub_Social_Settings_Storage::seed_defaults();
        PressHub_Social_Settings_Storage::migrate_normalize_prompt_newlines();
    }
    if ( class_exists( 'PressHub_Social_Settings' ) && method_exists( 'PressHub_Social_Settings', 'init' ) ) {
        PressHub_Social_Settings::init();
    }
    if ( class_exists( 'PressHub_Social_Metabox' ) && method_exists( 'PressHub_Social_Metabox', 'init' ) ) {
        PressHub_Social_Metabox::init();
    }
    if ( class_exists( 'PressHub_Social_Queue_Admin' ) && method_exists( 'PressHub_Social_Queue_Admin', 'init' ) ) {
        PressHub_Social_Queue_Admin::init();
    }
    if ( class_exists( 'PressHub_Social_Ajax_Handlers' ) && method_exists( 'PressHub_Social_Ajax_Handlers', 'init' ) ) {
        PressHub_Social_Ajax_Handlers::init();
    }
    if ( class_exists( 'PressHub_Social_Activator' ) ) {
        PressHub_Social_Activator::activate();
    }
}
add_action( 'plugins_loaded', 'presshub_ai_init' );

/**
 * Enqueue Social Auto-Post admin scripts and stylesheets.
 */
add_action( 'admin_enqueue_scripts', function( string $hook_suffix ) {
    $is_post_edit     = in_array( $hook_suffix, [ 'post.php', 'post-new.php' ], true );
    $is_queue_page    = str_contains( $hook_suffix, 'presshub-social-queue' );
    $is_settings_page = str_contains( $hook_suffix, 'presshub_social' ) || str_contains( $hook_suffix, 'presshub-social' )
        // #246: the Social settings are sections of PressHub → Settings.
        || ( class_exists( 'PressHub_AI_Settings' ) && PressHub_AI_Settings::is_settings_hook( $hook_suffix ) );

    if ( ! $is_post_edit && ! $is_queue_page && ! $is_settings_page ) {
        return;
    }

    // Stylesheet
    wp_enqueue_style(
        'presshub-admin-social',
        PRESSHUB_SOCIAL_URL . 'assets/css/admin-social.css',
        [],
        PRESSHUB_SOCIAL_VERSION
    );

    $js_vars = [
        'ajaxurl' => admin_url( 'admin-ajax.php' ),
        'nonce'   => wp_create_nonce( 'presshub_social_nonce' ),
    ];

    // Post edit screen metabox script
    if ( $is_post_edit ) {
        wp_enqueue_script(
            'presshub-social-metabox',
            PRESSHUB_SOCIAL_URL . 'assets/js/admin-social-metabox.js',
            [ 'jquery' ],
            PRESSHUB_SOCIAL_VERSION,
            true
        );
        wp_localize_script( 'presshub-social-metabox', 'presshubSocial', $js_vars );
    }

    // Queue dashboard script
    if ( $is_queue_page ) {
        wp_enqueue_script(
            'presshub-social-queue',
            PRESSHUB_SOCIAL_URL . 'assets/js/admin-social-queue.js',
            [ 'jquery' ],
            PRESSHUB_SOCIAL_VERSION,
            true
        );
        wp_localize_script( 'presshub-social-queue', 'presshubSocial', $js_vars );
    }

    // Settings screen script
    if ( $is_settings_page ) {
        wp_enqueue_script(
            'presshub-social-settings',
            PRESSHUB_SOCIAL_URL . 'assets/js/admin-social-settings.js',
            [ 'jquery' ],
            PRESSHUB_SOCIAL_VERSION,
            true
        );
        wp_localize_script( 'presshub-social-settings', 'presshubSocial', $js_vars );
    }
} );

add_action( 'init', function() {
    register_post_type( 'presshub_research', [
        'labels' => [
            'name' => __( 'AI Research Logs', 'presshub-ai-editor' ),
            'singular_name' => __( 'AI Research Log', 'presshub-ai-editor' ),
        ],
        'public' => false,
        'show_ui' => false,
        'supports' => [ 'title', 'editor', 'custom-fields' ],
    ] );
} );


add_action('enqueue_block_editor_assets', function() {
    wp_enqueue_script(
        'presshub-ai-sidebar',
        PRESSHUB_AI_URL . 'assets/sidebar.js',
        ['jquery', 'wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-i18n'],
        PRESSHUB_AI_VERSION,
        true
    );
    wp_localize_script( 'presshub-ai-sidebar', 'presshubAI', [
        'ajax_url' => admin_url( 'admin-ajax.php' ),
        'nonce'    => wp_create_nonce( 'presshub_ai_nonce' )
    ] );
    // Issue #59 part B: the sidebar container width and the resize
    // handle styles live in assets/admin.css. Enqueue the file in the
    // block editor context so those rules actually reach the
    // Gutenberg sidebar (admin.css was previously only loaded on the
    // classic-metabox and settings pages, never on the post editor).
    wp_enqueue_style(
        'presshub-ai-admin-css',
        PRESSHUB_AI_URL . 'assets/admin.css',
        [],
        PRESSHUB_AI_VERSION
    );
});

add_action( 'presshub_ai_do_research', 'presshub_ai_execute_research_job' );

/**
 * NOTE ON WP-CRON DEPENDENCY:
 * Deep-research jobs are scheduled with wp_schedule_single_event(), which
 * only fires when WordPress itself is loaded (typically on site traffic).
 * On low-traffic sites a research job may sit 'pending' until someone
 * visits. For reliable execution, configure a real cron on the server:
 *
 *   wp config set DISABLE_WP_CRON true --raw
 *   # crontab:  * * * * * wp cron event run --due-now --path=/path/to/wp
 *
 * The AJAX response to the client includes 'scheduled_at' so the UI can
 * surface the expected execution time.
 */
function presshub_ai_execute_research_job( $research_id ) {
    $research_post = get_post( $research_id );
    if ( ! $research_post || 'presshub_research' !== $research_post->post_type ) {
        return;
    }

    // C-2 (Antigravity review): WP-Cron can fire the same scheduled event
    // twice (overlapping executions, manual `wp cron event run` while a
    // request-triggered run is still in flight). Once a job is
    // 'processing', a duplicate invocation must not start a second API
    // call — the first execution owns the job.
    if ( 'processing' === get_post_meta( $research_id, '_research_status', true ) ) {
        return;
    }

    update_post_meta( $research_id, '_research_status', 'processing' );
    
    $prompt = get_post_meta( $research_id, '_research_prompt', true );
    $associated_post_id = get_post_meta( $research_id, '_associated_post_id', true );
    
    $associated_post = get_post( $associated_post_id );
    $post_content = $associated_post ? $associated_post->post_content : '';
    
    $api = new PressHub_AI_API_Client();
    
    $sys_prompt = __( "You are a senior investigative research assistant. Your task is to perform an in-depth topic synthesis and research synthesis.\nUse the provided instructions and the current post draft context to compile a comprehensive, well-structured, and objective research report in clean HTML format. Use headings, lists, and quotes where appropriate. DO NOT output code block wrappers (like ```html). Only output the raw HTML.", 'presshub-ai-editor' );

    // C-3 (Antigravity review): the base prompt is filtered FIRST so a
    // filter that replaces the default keeps working, then the resolved
    // per-author preset is appended on top, and the final composition is
    // exposed through a dedicated hook for consumers that need to see or
    // adjust the whole composed prompt.
    $sys_prompt = apply_filters( 'presshub_ai_research_system_prompt', $sys_prompt );

    // Per-author instruction presets (2026-08-15 design §3.3): the author
    // who initiated the research gets their preset appended to the system
    // prompt. Unknown/absent initiator (user id 0) resolves to null and
    // leaves the prompt untouched.
    $research_user_id = (int) get_post_meta( $research_id, '_research_user_id', true );
    $preset = PressHub_AI_Preset_Resolver::resolve_for_user( $research_user_id, 'research', null );
    if ( $preset !== null ) {
        $sys_prompt .= "\n\n" . $preset;
    }

    $sys_prompt = apply_filters( 'presshub_ai_composed_research_system_prompt', $sys_prompt );

    $user_prompt = "User prompt / request: " . $prompt . "\n\nAssociated Post Content Context:\n" . $post_content;

    $gen_t0 = PressHub_AI_API_Client::begin_generation_record();
    $api->suppress_provider_prompt_log = true;
    $report = $api->call_provider( $sys_prompt, $user_prompt, false, [] );
    $api->suppress_provider_prompt_log = false;

    // Issue #140 - research generation record (raw provider response, before the HTML conversion).
    // Linked to the research post; the associated post is listed in the inputs.
    PressHub_AI_API_Client::finish_generation_record(
        $gen_t0,
        'research',
        $api,
        $sys_prompt,
        $user_prompt,
        $report,
        [
            'post_id' => (int) $research_id,
            'user_id' => $research_user_id,
            'config'  => [ 'action' => 'research' ],
            'inputs'  => [
                'associated_post_id' => (int) $associated_post_id,
                'user_id'            => $research_user_id,
            ],
        ]
    );

    // 1.2.9: research syntheses are inserted as HTML blocks — convert
    // Markdown output so the editor renders them properly.
    if ( ! is_wp_error( $report ) ) {
        $report = PressHub_AI_Markdown::to_html( $report );
    }

    presshub_ai_log_prompts( 'research', $sys_prompt, $user_prompt, is_wp_error( $report ) ? 'ERROR: ' . $report->get_error_message() : $report, PressHub_AI_API_Client::current_request_meta() );
    
    if ( is_wp_error( $report ) ) {
        update_post_meta( $research_id, '_research_status', 'failed' );
        update_post_meta( $research_id, '_error_message', $report->get_error_message() );
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::error(
                sprintf( 'PressHub AI: research job %d failed (provider error): %s', $research_id, $report->get_error_message() ),
                [ 'research_id' => (int) $research_id, 'stage' => 'provider', 'error' => $report->get_error_message() ]
            );
        }
        return;
    }
    
    $updated = wp_update_post( [
        'ID' => $research_id,
        'post_content' => wp_kses_post( $report )
    ] );
    
    if ( is_wp_error( $updated ) || 0 === $updated ) {
        $update_error = is_wp_error( $updated ) ? $updated->get_error_message() : 'Failed to update research post content.';
        update_post_meta( $research_id, '_research_status', 'failed' );
        update_post_meta( $research_id, '_error_message', $update_error );
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::error(
                sprintf( 'PressHub AI: research job %d failed (post update): %s', $research_id, $update_error ),
                [ 'research_id' => (int) $research_id, 'stage' => 'post_update', 'error' => $update_error ]
            );
        }
        return;
    }

    update_post_meta( $research_id, '_research_status', 'completed' );
}

/**
 * ----------------------------------------------------------------------
 * Daily News Briefing & AI Podcast WP-Cron Scheduling & Execution
 * ----------------------------------------------------------------------
 */

add_action( 'presshub_daily_news_harvest', 'presshub_ai_execute_harvest_cron' );
add_action( 'presshub_daily_news_generate', 'presshub_ai_execute_generation_cron' );
add_action( 'presshub_noon_news_harvest', 'presshub_ai_execute_noon_harvest_cron' );
add_action( 'presshub_noon_news_generate', 'presshub_ai_execute_noon_generation_cron' );
add_action( 'presshub_ai_retry_podcast_synthesis', 'presshub_ai_execute_synthesis_retry', 10, 2 );
add_action( 'presshub_ai_run_briefing_step', 'presshub_ai_execute_briefing_step', 10, 4 );
add_action( 'init', 'presshub_ai_maybe_sweep_lost_briefing_steps', 20 );
add_action( 'admin_init', 'presshub_ai_maybe_sweep_lost_briefing_steps' );
add_action( 'init', 'presshub_ai_maybe_sweep_unreleased_gates', 20 );
add_action( 'admin_init', 'presshub_ai_maybe_sweep_unreleased_gates' );
add_action( 'update_option_presshub_ai_briefing_schedule_enabled', 'presshub_ai_on_briefing_time_updated', 10, 3 );
add_action( 'update_option_presshub_ai_briefing_harvest_time', 'presshub_ai_on_briefing_time_updated', 10, 3 );
add_action( 'update_option_presshub_ai_briefing_generation_time', 'presshub_ai_on_briefing_time_updated', 10, 3 );
add_action( 'update_option_presshub_ai_briefing_noon_schedule_enabled', 'presshub_ai_on_briefing_time_updated', 10, 3 );
add_action( 'update_option_presshub_ai_briefing_noon_harvest_time', 'presshub_ai_on_briefing_time_updated', 10, 3 );
add_action( 'update_option_presshub_ai_briefing_noon_generation_time', 'presshub_ai_on_briefing_time_updated', 10, 3 );
add_action( 'add_option_presshub_ai_briefing_schedule_enabled', 'presshub_ai_on_briefing_option_added', 10, 2 );
add_action( 'add_option_presshub_ai_briefing_harvest_time', 'presshub_ai_on_briefing_option_added', 10, 2 );
add_action( 'add_option_presshub_ai_briefing_generation_time', 'presshub_ai_on_briefing_option_added', 10, 2 );
add_action( 'add_option_presshub_ai_briefing_noon_schedule_enabled', 'presshub_ai_on_briefing_option_added', 10, 2 );
add_action( 'add_option_presshub_ai_briefing_noon_harvest_time', 'presshub_ai_on_briefing_option_added', 10, 2 );
add_action( 'add_option_presshub_ai_briefing_noon_generation_time', 'presshub_ai_on_briefing_option_added', 10, 2 );
register_activation_hook( __FILE__, 'presshub_ai_schedule_briefing_crons' );

/**
 * Handle addition of briefing time/schedule options (first-time save in wp_options).
 *
 * @param string|null $option Option name.
 * @param mixed       $value  Option value.
 */
function presshub_ai_on_briefing_option_added( $option = null, $value = null ) {
    wp_clear_scheduled_hook( 'presshub_daily_news_harvest' );
    wp_clear_scheduled_hook( 'presshub_daily_news_generate' );
    wp_clear_scheduled_hook( 'presshub_noon_news_harvest' );
    wp_clear_scheduled_hook( 'presshub_noon_news_generate' );
    presshub_ai_schedule_briefing_crons();
}

/**
 * Handle updates to briefing time options: only reschedule when value changed.
 *
 * @param mixed $old_value Previous option value.
 * @param mixed $value     New option value.
 * @param mixed $option    Option name.
 */
function presshub_ai_on_briefing_time_updated( $old_value = null, $value = null, $option = null ) {
    if ( null !== $old_value && null !== $value && (string) $old_value === (string) $value ) {
        return;
    }
    wp_clear_scheduled_hook( 'presshub_daily_news_harvest' );
    wp_clear_scheduled_hook( 'presshub_daily_news_generate' );
    wp_clear_scheduled_hook( 'presshub_noon_news_harvest' );
    wp_clear_scheduled_hook( 'presshub_noon_news_generate' );
    presshub_ai_schedule_briefing_crons();
}

/**
 * Calculate the next timestamp for a given HH:MM time string.
 *
 * @param string   $time_str Time in HH:MM format.
 * @param int|null $now      Optional reference timestamp (defaults to current time).
 * @return int Unix timestamp for the next occurrence.
 */
function presshub_ai_get_cron_timestamp( $time_str, $now = null ) {
    if ( null === $now ) {
        $now = $GLOBALS['TIME_NOW'] ?? time();
    }
    if ( ! preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', trim( (string) $time_str ), $matches ) ) {
        $time_str = '06:30';
        $matches  = [ $time_str, '06', '30' ];
    }
    $hours   = (int) $matches[1];
    $minutes = (int) $matches[2];

    // Determine today's target timestamp in the site's local timezone.
    // get_option('timezone_string') or get_option('gmt_offset') applies.
    if ( function_exists( 'wp_timezone' ) ) {
        $site_tz = wp_timezone();
    } else {
        $site_tz = new DateTimeZone( 'UTC' );
    }
    
    $target = (new DateTime('now', $site_tz))
        ->setTimestamp($now) // Start from explicit now (essential for testing)
        ->setTime($hours, $minutes, 0);
        
    // If target time today has already passed, schedule for tomorrow
    if ( $target->getTimestamp() <= $now ) {
        $target->modify('+1 day');
    }
    
    return $target->getTimestamp();
}

/**
 * Schedule or re-schedule the daily morning news harvest and generation cron events.
 */
function presshub_ai_schedule_briefing_crons() {
    try {
        wp_clear_scheduled_hook( 'presshub_daily_news_harvest' );
        wp_clear_scheduled_hook( 'presshub_daily_news_generate' );
        wp_clear_scheduled_hook( 'presshub_noon_news_harvest' );
        wp_clear_scheduled_hook( 'presshub_noon_news_generate' );

        $is_morning_enabled = class_exists( 'PressHub_AI_Settings_Storage' )
            ? PressHub_AI_Settings_Storage::get_briefing_schedule_enabled()
            : (int) get_option( 'presshub_ai_briefing_schedule_enabled', 1 );

        if ( $is_morning_enabled ) {
            $harvest_time    = (string) get_option( 'presshub_ai_briefing_harvest_time', '06:30' );
            $generation_time = (string) get_option( 'presshub_ai_briefing_generation_time', '07:15' );

            $harvest_timestamp    = presshub_ai_get_cron_timestamp( $harvest_time );
            $generation_timestamp = presshub_ai_get_cron_timestamp( $generation_time );

            wp_schedule_event( $harvest_timestamp, 'daily', 'presshub_daily_news_harvest' );
            wp_schedule_event( $generation_timestamp, 'daily', 'presshub_daily_news_generate' );
        }

        $is_noon_enabled = class_exists( 'PressHub_AI_Settings_Storage' )
            ? PressHub_AI_Settings_Storage::get_briefing_noon_schedule_enabled()
            : (int) get_option( 'presshub_ai_briefing_noon_schedule_enabled', 1 );

        if ( $is_noon_enabled ) {
            $noon_harvest_time    = class_exists( 'PressHub_AI_Settings_Storage' )
                ? PressHub_AI_Settings_Storage::get_briefing_noon_harvest_time()
                : (string) get_option( 'presshub_ai_briefing_noon_harvest_time', '12:30' );
            $noon_generation_time = class_exists( 'PressHub_AI_Settings_Storage' )
                ? PressHub_AI_Settings_Storage::get_briefing_noon_generation_time()
                : (string) get_option( 'presshub_ai_briefing_noon_generation_time', '13:00' );

            $noon_harvest_timestamp    = presshub_ai_get_cron_timestamp( $noon_harvest_time );
            $noon_generation_timestamp = presshub_ai_get_cron_timestamp( $noon_generation_time );

            wp_schedule_event( $noon_harvest_timestamp, 'daily', 'presshub_noon_news_harvest' );
            wp_schedule_event( $noon_generation_timestamp, 'daily', 'presshub_noon_news_generate' );
        }
    } catch ( Throwable $t ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Cron scheduling error: ' . $t->getMessage() );
        }
    }
}

/**
 * Execute the automated Greek news harvest cron.
 *
 * @return array Harvest payload.
 */
function presshub_ai_execute_harvest_cron() {
    if ( function_exists( 'set_time_limit' ) ) {
        @set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
    }
    if ( function_exists( 'ignore_user_abort' ) ) {
        @ignore_user_abort( true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
    }

    if ( class_exists( 'PressHub_AI_Logger' ) ) {
        PressHub_AI_Logger::info( 'PressHub Daily News Harvest Cron started.' );
    }

    $harvester = new PressHub_AI_News_Harvester();
    $sources   = class_exists( 'PressHub_AI_Settings_Storage' )
        ? PressHub_AI_Settings_Storage::get_briefing_sources()
        : ( class_exists( 'PressHub_AI_Settings' ) ? PressHub_AI_Settings::default_briefing_sources() : [] );
    $result    = $harvester->harvest_all( $sources );

    if ( class_exists( 'PressHub_AI_Logger' ) ) {
        $count = is_array( $result['articles'] ?? null ) ? count( $result['articles'] ) : 0;
        PressHub_AI_Logger::info( sprintf( 'PressHub Daily News Harvest Cron completed: %d articles harvested.', $count ) );
    }

    return $result;
}

/**
 * Execute the automated news briefing generation cron (Text Story + Podcast Dialogue + Audio Synthesis).
 *
 * Issue #187: the story runs here, and the podcast script and the audio run as
 * their own cron steps (presshub_ai_run_briefing_step), each in a fresh request,
 * so the host's per-request time limit cannot kill synthesis half-way.
 *
 * @return array Generated results payload.
 */
function presshub_ai_execute_generation_cron() {
    return presshub_ai_execute_edition_generation_cron( 'morning' );
}

/**
 * Shared body of the morning and noon generation crons (Issue #187).
 *
 * @param string $edition morning | noon.
 * @return array{curation:mixed,podcast:mixed,synthesis:mixed} Results; 'scheduled'
 *               for a step handed to its own cron event.
 */
function presshub_ai_execute_edition_generation_cron( $edition = 'morning' ) {
    if ( function_exists( 'set_time_limit' ) ) {
        @set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
    }
    if ( function_exists( 'ignore_user_abort' ) ) {
        @ignore_user_abort( true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
    }

    $edition = 'noon' === $edition ? 'noon' : 'morning';
    $label   = 'noon' === $edition ? 'Noon News Briefing' : 'Daily News Briefing';
    $date    = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );

    if ( class_exists( 'PressHub_AI_Logger' ) ) {
        PressHub_AI_Logger::info( sprintf( 'noon' === $edition ? 'PressHub Noon News Generation Cron started for date: %s' : 'PressHub Daily News Generation Cron started for date: %s', $date ) );
    }

    $results = [
        'curation'  => null,
        'podcast'   => null,
        'synthesis' => null,
    ];

    // 2.100.1: remember the podcast script step before the curation starts. When
    // the curation finishes it queues the step as before (which replaces this
    // entry); when the host ends this request first (04/12: no podcast after a
    // slow morning), the lost-step sweep finds the entry overdue and queues it.
    $script_recorded   = false;
    $generation_start  = time();
    if ( presshub_ai_briefing_split_steps() ) {
        presshub_ai_record_pending_briefing_step( $date, $edition, 'script', 0, time() + presshub_ai_briefing_curation_grace_sec() );
        $script_recorded = isset( presshub_ai_read_pending_briefing_steps()[ presshub_ai_pending_briefing_step_key( $date, $edition, 'script', 0 ) ] );
    }

    // 1. Text story curation
    $curator = new PressHub_AI_News_Curator();
    $preset_text = (string) get_option( 'presshub_ai_briefing_text_preset', '' );
    $results['curation'] = $curator->generate_story( $date, null, $preset_text, [], $edition );

    if ( is_wp_error( $results['curation'] ) ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::error( $label . ' generation cron error in text story curation: ' . $results['curation']->get_error_message() );
        }
    } else {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            $post_id = is_array( $results['curation'] ) ? (int) ( $results['curation']['post_id'] ?? 0 ) : 0;
            PressHub_AI_Logger::info( sprintf( $label . ' text story curated successfully (post ID: %d)', $post_id ) );
        }
    }

    // 2.100.1: a curation that ran past the grace time may have had its script
    // step queued by the sweep already: skip it when that event is waiting or
    // has started. When the sweep gave up or could not queue it, queue it here.
    if ( $script_recorded && presshub_ai_briefing_step_taken_over( $date, $edition, 'script', 0, $generation_start ) ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( 'Podcast script step already queued or started while the curation ran; not queued again.', [ 'date' => $date, 'edition' => $edition ] );
        }
        $results['podcast']   = 'scheduled';
        $results['synthesis'] = 'scheduled';
        return $results;
    }

    // 2 + 3. Podcast script, then audio: each in its own request when possible.
    if ( presshub_ai_schedule_briefing_step( $date, $edition, 'script' ) ) {
        $results['podcast']   = 'scheduled';
        $results['synthesis'] = 'scheduled';
        return $results;
    }

    $results['podcast'] = presshub_ai_run_podcast_script_step( $date, $edition, false );
    if ( ! is_wp_error( $results['podcast'] ) ) {
        $results['synthesis'] = presshub_ai_run_podcast_audio_step( $date, $edition, 0, false );
    }

    return $results;
}

/**
 * Whether the podcast script and audio run as separate cron steps. On by
 * default; the `presshub_ai_briefing_split_steps` filter turns it off (every
 * step then runs in the generation request, as before 2.30.0).
 */
function presshub_ai_briefing_split_steps() {
    $on = function_exists( 'apply_filters' ) ? (bool) apply_filters( 'presshub_ai_briefing_split_steps', true ) : true;
    return $on && function_exists( 'wp_schedule_single_event' );
}

/**
 * Seconds the generation request has for the curation before the podcast
 * script step, recorded as pending when it starts, counts as due. The sweep
 * queues it presshub_ai_briefing_step_lost_after_sec() later. Filter:
 * `presshub_ai_briefing_curation_grace_sec`.
 */
function presshub_ai_briefing_curation_grace_sec() {
    $sec = function_exists( 'apply_filters' ) ? (int) apply_filters( 'presshub_ai_briefing_curation_grace_sec', 1200 ) : 1200;
    return max( 300, $sec );
}

/**
 * Seconds a scheduled audio step may spend on new TTS calls before it hands
 * over to a continuation step. Kept well under the ~300 s request limit seen
 * on the host; cached turns do not count against it. Filter:
 * `presshub_ai_briefing_step_time_budget_sec` (0 disables the budget).
 */
function presshub_ai_briefing_step_time_budget_sec() {
    $sec = function_exists( 'apply_filters' ) ? (int) apply_filters( 'presshub_ai_briefing_step_time_budget_sec', 180 ) : 180;
    return max( 0, $sec );
}

/**
 * How many continuation steps an audio synthesis may use. Filter:
 * `presshub_ai_briefing_step_max_continuations`.
 */
function presshub_ai_briefing_step_max_continuations() {
    $n = function_exists( 'apply_filters' ) ? (int) apply_filters( 'presshub_ai_briefing_step_max_continuations', 6 ) : 6;
    return max( 0, $n );
}

/**
 * Queue one briefing step as its own cron event (Issue #187).
 *
 * @param string $date    Briefing date (Y-m-d).
 * @param string $edition morning | noon.
 * @param string $step    script | audio | translate:<lang> | voice:<lang> | release:<post_id>.
 * @param int    $part    Audio continuation number (0 for the first run).
 * @param int    $delay   Seconds from now.
 * @return bool True when the event was queued; false means run it inline.
 */
function presshub_ai_schedule_briefing_step( $date, $edition, $step, $part = 0, $delay = 0 ) {
    if ( ! presshub_ai_briefing_split_steps() ) {
        return false;
    }
    $args = [ (string) $date, (string) $edition, (string) $step, (int) $part ];
    $due  = time() + max( 0, (int) $delay );
    // Record the step before saving its event: the event can start as soon
    // as it is saved, and starting clears the record.
    $previous = presshub_ai_record_pending_briefing_step( $date, $edition, $step, (int) $part, $due );
    // A long request (the generation cron runs for minutes) holds a copy of
    // the cron list taken when it started; writing it back would undo what
    // other requests scheduled since. Read the current list first.
    presshub_ai_refresh_cron_cache();
    $ok   = wp_schedule_single_event( $due, 'presshub_ai_run_briefing_step', $args );
    if ( false === $ok || ( function_exists( 'is_wp_error' ) && is_wp_error( $ok ) ) ) {
        // Put back what was there: the identical event may still be waiting.
        presshub_ai_restore_pending_briefing_step( $date, $edition, $step, (int) $part, $previous );
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Could not queue the briefing step as its own cron event; the caller runs it now or, when the same step is already waiting, leaves it to that event.', [
                'date'    => $date,
                'edition' => $edition,
                'step'    => $step,
                'part'    => (int) $part,
            ] );
        }
        return false;
    }
    if ( class_exists( 'PressHub_AI_Logger' ) ) {
        PressHub_AI_Logger::info( sprintf( 'Briefing step "%s" queued as its own cron event.', $step ), [
            'date'    => $date,
            'edition' => $edition,
            'part'    => (int) $part,
        ] );
    }
    return true;
}

/**
 * Cron handler for presshub_ai_run_briefing_step.
 *
 * @param string $date    Briefing date (Y-m-d).
 * @param string $edition morning | noon.
 * @param string $step    script | audio | translate:<lang> | voice:<lang> | release:<post_id>.
 * @param int    $part    Audio continuation number.
 * @return mixed Step result.
 */
function presshub_ai_execute_briefing_step( $date = '', $edition = 'morning', $step = 'script', $part = 0 ) {
    if ( function_exists( 'set_time_limit' ) ) {
        @set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
    }
    if ( function_exists( 'ignore_user_abort' ) ) {
        @ignore_user_abort( true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
    }
    $date    = (string) $date;
    $edition = 'noon' === $edition ? 'noon' : 'morning';

    // The event ran, so the lost-step sweep has nothing to watch for it.
    presshub_ai_mark_briefing_step_started( $date, $edition, (string) $step, (int) $part );
    presshub_ai_clear_pending_briefing_step( $date, $edition, (string) $step, (int) $part );

    // QA gate release in its own request (2.143.4, #483).
    if ( 0 === strpos( (string) $step, PressHub_AI_Publish_Gate::STEP_PREFIX ) ) {
        return presshub_ai_run_gate_release_step( (string) $date, $edition, (string) $step );
    }

    if ( 'audio' === $step ) {
        // A step run twice (a lost-step re-queue racing the original) must
        // not make a second podcast post. Continuations check this themselves.
        if ( 0 === (int) $part && presshub_ai_find_podcast_post_id( $date, $edition ) > 0 ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::info( 'Scheduled podcast audio step skipped: a podcast post already exists for this edition.', [ 'date' => $date, 'edition' => $edition ] );
            }
            return null;
        }
        return presshub_ai_run_podcast_audio_step( $date, $edition, (int) $part, true );
    }
    // English and Turkish versions: translate:<lang> and voice:<lang>.
    if ( 0 === strpos( (string) $step, 'translate:' ) || 0 === strpos( (string) $step, 'voice:' ) ) {
        try {
            return PressHub_AI_Podcast_Translations::run_step( $date, $edition, (string) $step, (int) $part, true );
        } catch ( \Throwable $t ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( 'Podcast language step failed with an exception: ' . $t->getMessage(), [ 'date' => $date, 'edition' => $edition, 'step' => $step ] );
            }
            return new WP_Error( 'translation_exception', $t->getMessage() );
        }
    }
    return presshub_ai_run_podcast_script_step( $date, $edition, true );
}

/**
 * Run a queued QA gate release step (`release:<post_id>`) for an automated
 * briefing or podcast post in its own cron request (2.143.4, #483).
 *
 * The post carries the target status prepare_insert() kept; release() reviews
 * it and moves it to that status, or holds it with the verdict saved.
 *
 * @param string $date    Briefing date (Y-m-d), for logging/context.
 * @param string $edition morning | noon.
 * @param string $step    release:<post_id>.
 * @return array|null Gate result, or null when the post is gone or not an automated post.
 */
function presshub_ai_run_gate_release_step( $date, $edition, $step ) {
    $post_id = (int) substr( (string) $step, strlen( PressHub_AI_Publish_Gate::STEP_PREFIX ) );
    if ( $post_id <= 0 ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Gate release step skipped: the step has no valid post ID.', [ 'step' => (string) $step ] );
        }
        return null;
    }
    $post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
    if ( ! $post ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( sprintf( 'Gate release step skipped: post #%d no longer exists.', $post_id ), [ 'post_id' => $post_id ] );
        }
        return null;
    }
    $context = PressHub_AI_Publish_Gate::context_for_post( $post );
    if ( ! in_array( $context, [ 'briefing', 'podcast' ], true ) ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( sprintf( 'Gate release step skipped: post #%d is not a briefing or podcast (%s).', $post_id, $context ), [ 'post_id' => $post_id ] );
        }
        return null;
    }
    $edition = 'noon' === (string) get_post_meta( $post_id, '_presshub_briefing_edition', true ) ? 'noon' : 'morning';
    $trigger = ( 'podcast' === $context ? 'podcast_' : 'briefing_' ) . $edition;
    if ( class_exists( 'PressHub_AI_Logger' ) ) {
        PressHub_AI_Logger::info( sprintf( 'Gate release step started for %s post #%d (%s).', $context, $post_id, $trigger ), [
            'post_id'  => $post_id,
            'context'  => $context,
            'trigger'  => $trigger,
            'date'     => (string) $date,
            'edition'  => (string) $edition,
        ] );
    }
    return PressHub_AI_Publish_Gate::release( $post_id, $context, $trigger );
}

/**
 * Seconds after saving before the gate release sweep picks up a post still
 * waiting with its target status and no review. Filter:
 * `presshub_ai_gate_release_sweep_delay_sec`. Default: 15 minutes.
 */
function presshub_ai_gate_release_sweep_delay_sec() {
    return PressHub_AI_Publish_Gate::release_sweep_delay_sec();
}

/**
 * Queued QA gate release sweep (2.143.4, #483): release a briefing or podcast
 * post that kept its target status with no review after saving.
 *
 * @param int|null $now Reference time (tests).
 * @return int Posts picked up.
 */
function presshub_ai_sweep_unreleased_gates( $now = null ) {
    return PressHub_AI_Publish_Gate::sweep_unreleased( $now );
}

/**
 * Run the gate release sweep at most every two minutes, in cron and admin
 * requests only (reads one transient when nothing needs releasing).
 */
function presshub_ai_maybe_sweep_unreleased_gates() {
    $doing_cron = function_exists( 'wp_doing_cron' ) && wp_doing_cron();
    $is_admin   = function_exists( 'is_admin' ) && is_admin() && ! ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() );
    if ( ! $doing_cron && ! $is_admin ) {
        return 0;
    }
    if ( 'init' === ( function_exists( 'current_action' ) ? current_action() : '' ) && ! $doing_cron ) {
        return 0; // Admin requests run it on admin_init.
    }
    if ( false !== get_transient( 'presshub_ai_gate_release_sweep_lock' ) ) {
        return 0;
    }
    set_transient( 'presshub_ai_gate_release_sweep_lock', 1, 2 * MINUTE_IN_SECONDS );
    try {
        return presshub_ai_sweep_unreleased_gates();
    } catch ( \Throwable $t ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Gate release sweep failed: ' . $t->getMessage() );
        }
        return 0;
    }
}

/**
 * Option that lists the briefing steps queued on presshub_ai_run_briefing_step
 * and not yet started (lost-step sweep, 2.65.0).
 */
const PRESSHUB_AI_PENDING_STEPS_OPTION = 'presshub_ai_briefing_pending_steps';

/**
 * Lock row for changes to the pending-steps option and for the sweep.
 */
const PRESSHUB_AI_PENDING_STEPS_LOCK = 'presshub_ai_briefing_pending_steps_lock';

/**
 * Drop this request's cached copy of the cron list so the next read comes
 * from the database.
 *
 * WordPress keeps the autoloaded `cron` option in memory for the whole
 * request. A request that runs for minutes and then schedules an event
 * writes that old copy back with its event added, and a request that started
 * earlier and finishes later can do the same to ours: an event queued in
 * between is silently lost (19/11/2026 noon edition: the script step was
 * queued at 13:18:56 and never ran). This only stops the first case; the
 * sweep below recovers from the second.
 */
function presshub_ai_refresh_cron_cache() {
    if ( function_exists( 'wp_cache_delete' ) ) {
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( 'cron', 'options' );
    }
}

/**
 * @return string Key of one step in the pending-steps option.
 */
function presshub_ai_pending_briefing_step_key( $date, $edition, $step, $part ) {
    return implode( '|', [ (string) $date, (string) $edition, (string) $step, (int) $part ] );
}

/**
 * Take the pending-steps lock (re-entrant within a request).
 *
 * add_option() upserts, so the lock row is inserted with INSERT IGNORE: only
 * the request whose insert affected a row holds it. A lock older than 30 s
 * is taken over. Waits up to about 3 s; when it still cannot get the lock it
 * returns false and the caller goes ahead unlocked, because a missed record
 * or clear is worse than a rare race.
 *
 * @return bool True when this request now holds the lock.
 */
function presshub_ai_pending_steps_lock() {
    if ( ! empty( $GLOBALS['presshub_ai_pending_steps_lock_depth'] ) ) {
        $GLOBALS['presshub_ai_pending_steps_lock_depth']++;
        return true;
    }
    global $wpdb;
    $ttl = 30;
    for ( $try = 0; $try < 30; $try++ ) {
        $now   = time();
        // "<time>:<token>": the time ages the lock, the token says whose it is.
        $value = $now . ':' . ( function_exists( 'wp_generate_password' ) ? wp_generate_password( 12, false ) : bin2hex( random_bytes( 6 ) ) );
        if ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
            $got = 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no')", PRESSHUB_AI_PENDING_STEPS_LOCK, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( ! $got ) {
                $held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT `option_value` FROM `{$wpdb->options}` WHERE `option_name` = %s", PRESSHUB_AI_PENDING_STEPS_LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                if ( '' !== $held && $now - (int) $held >= $ttl ) {
                    $got = 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET `option_value` = %s WHERE `option_name` = %s AND `option_value` = %s", $value, PRESSHUB_AI_PENDING_STEPS_LOCK, $held ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                }
            }
        } else {
            $held = (string) get_option( PRESSHUB_AI_PENDING_STEPS_LOCK, '' );
            $got  = ! ( '' !== $held && $now - (int) $held < $ttl );
            if ( $got ) {
                update_option( PRESSHUB_AI_PENDING_STEPS_LOCK, $value, false );
            }
        }
        if ( $got ) {
            $GLOBALS['presshub_ai_pending_steps_lock_depth'] = 1;
            $GLOBALS['presshub_ai_pending_steps_lock_value'] = $value;
            return true;
        }
        usleep( 100000 );
    }
    if ( class_exists( 'PressHub_AI_Logger' ) ) {
        PressHub_AI_Logger::warning( 'Could not take the briefing pending-steps lock within 3 s; going ahead without it.' );
    }
    return false;
}

/**
 * Release the pending-steps lock taken by presshub_ai_pending_steps_lock().
 * Only removes the row while it still holds this request's token, so a lock
 * another request took over after 30 s is left alone.
 *
 * @param bool $held What presshub_ai_pending_steps_lock() returned.
 */
function presshub_ai_pending_steps_unlock( $held ) {
    if ( ! $held ) {
        return;
    }
    $GLOBALS['presshub_ai_pending_steps_lock_depth'] = max( 0, (int) ( $GLOBALS['presshub_ai_pending_steps_lock_depth'] ?? 1 ) - 1 );
    if ( 0 !== $GLOBALS['presshub_ai_pending_steps_lock_depth'] ) {
        return;
    }
    $value = (string) ( $GLOBALS['presshub_ai_pending_steps_lock_value'] ?? '' );
    $GLOBALS['presshub_ai_pending_steps_lock_value'] = '';
    global $wpdb;
    if ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
        $wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE `option_name` = %s AND `option_value` = %s", PRESSHUB_AI_PENDING_STEPS_LOCK, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( PRESSHUB_AI_PENDING_STEPS_LOCK, 'options' );
        }
    } elseif ( (string) get_option( PRESSHUB_AI_PENDING_STEPS_LOCK, '' ) === $value ) {
        delete_option( PRESSHUB_AI_PENDING_STEPS_LOCK );
    }
}

/**
 * Read the pending steps from the database (not this request's cache, which
 * another request may have changed since).
 *
 * @return array<string,array> Steps by key.
 */
function presshub_ai_read_pending_briefing_steps() {
    if ( function_exists( 'wp_cache_delete' ) ) {
        wp_cache_delete( PRESSHUB_AI_PENDING_STEPS_OPTION, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
    }
    $steps = get_option( PRESSHUB_AI_PENDING_STEPS_OPTION, [] );
    return is_array( $steps ) ? $steps : [];
}

/**
 * Write the pending steps. Callers hold the lock.
 *
 * @param array<string,array> $steps Steps by key; empty deletes the option.
 */
function presshub_ai_write_pending_briefing_steps( array $steps ) {
    if ( empty( $steps ) ) {
        delete_option( PRESSHUB_AI_PENDING_STEPS_OPTION );
        return;
    }
    update_option( PRESSHUB_AI_PENDING_STEPS_OPTION, $steps, false );
}

/**
 * Remember a queued step until its event starts. Keeps the attempt count of
 * an earlier entry for the same step, and drops entries over two days old.
 *
 * @param string $date    Briefing date (Y-m-d).
 * @param string $edition morning | noon.
 * @param string $step    script | audio | translate:<lang> | voice:<lang>.
 * @param int    $part    Continuation number.
 * @param int    $due     Timestamp the event is queued for.
 * @return array|null The entry it replaced, for presshub_ai_restore_pending_briefing_step().
 */
function presshub_ai_record_pending_briefing_step( $date, $edition, $step, $part, $due ) {
    $lock = presshub_ai_pending_steps_lock();
    try {
        $steps = presshub_ai_read_pending_briefing_steps();
        $key   = presshub_ai_pending_briefing_step_key( $date, $edition, $step, $part );
        $old   = isset( $steps[ $key ] ) && is_array( $steps[ $key ] ) ? $steps[ $key ] : null;
        $now   = time();
        foreach ( $steps as $k => $entry ) {
            if ( ! is_array( $entry ) || (int) ( $entry['due'] ?? 0 ) < $now - 2 * DAY_IN_SECONDS ) {
                unset( $steps[ $k ] );
            }
        }
        $steps[ $key ] = [
            'date'     => (string) $date,
            'edition'  => (string) $edition,
            'step'     => (string) $step,
            'part'     => (int) $part,
            'due'      => (int) $due,
            'attempts' => (int) ( $old['attempts'] ?? 0 ),
        ];
        presshub_ai_write_pending_briefing_steps( $steps );
        return $old;
    } finally {
        presshub_ai_pending_steps_unlock( $lock );
    }
}

/**
 * Put back the entry a failed schedule replaced (or remove the new one).
 *
 * @param array|null $previous What presshub_ai_record_pending_briefing_step() returned.
 */
function presshub_ai_restore_pending_briefing_step( $date, $edition, $step, $part, $previous ) {
    $lock = presshub_ai_pending_steps_lock();
    try {
        $steps = presshub_ai_read_pending_briefing_steps();
        $key   = presshub_ai_pending_briefing_step_key( $date, $edition, $step, $part );
        if ( is_array( $previous ) ) {
            $steps[ $key ] = $previous;
        } else {
            unset( $steps[ $key ] );
        }
        presshub_ai_write_pending_briefing_steps( $steps );
    } finally {
        presshub_ai_pending_steps_unlock( $lock );
    }
}

/** Option: when each briefing step event last started, keyed like the pending steps. */
const PRESSHUB_AI_BRIEFING_STEPS_STARTED_OPTION = 'presshub_ai_briefing_steps_started';

/**
 * Note that a step's event started (entries older than two days are dropped).
 */
function presshub_ai_mark_briefing_step_started( $date, $edition, $step, $part, $now = null ) {
    $now     = null === $now ? time() : (int) $now;
    $started = get_option( PRESSHUB_AI_BRIEFING_STEPS_STARTED_OPTION, [] );
    $started = is_array( $started ) ? $started : [];
    foreach ( $started as $k => $at ) {
        if ( (int) $at < $now - 2 * DAY_IN_SECONDS ) {
            unset( $started[ $k ] );
        }
    }
    $started[ presshub_ai_pending_briefing_step_key( $date, $edition, $step, $part ) ] = $now;
    update_option( PRESSHUB_AI_BRIEFING_STEPS_STARTED_OPTION, $started, false );
}

/**
 * Whether a step is already in hand: its event is in the cron list, or it
 * started at or after $since. A step the sweep gave up on (or could not
 * queue) is neither, so the caller queues it.
 */
function presshub_ai_briefing_step_taken_over( $date, $edition, $step, $part, $since ) {
    // A long request holds an old copy of the cron list and of the options.
    presshub_ai_refresh_cron_cache();
    if ( function_exists( 'wp_cache_delete' ) ) {
        wp_cache_delete( PRESSHUB_AI_BRIEFING_STEPS_STARTED_OPTION, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
    }
    if ( function_exists( 'wp_next_scheduled' ) && false !== wp_next_scheduled( 'presshub_ai_run_briefing_step', [ (string) $date, (string) $edition, (string) $step, (int) $part ] ) ) {
        return true;
    }
    $started = get_option( PRESSHUB_AI_BRIEFING_STEPS_STARTED_OPTION, [] );
    $key     = presshub_ai_pending_briefing_step_key( $date, $edition, $step, $part );
    return is_array( $started ) && isset( $started[ $key ] ) && (int) $started[ $key ] >= (int) $since;
}

/**
 * Forget a step once its event has started, or once the same step was run
 * from the Daily Briefing Hub.
 */
function presshub_ai_clear_pending_briefing_step( $date, $edition, $step, $part ) {
    $lock = presshub_ai_pending_steps_lock();
    try {
        $steps = presshub_ai_read_pending_briefing_steps();
        $key   = presshub_ai_pending_briefing_step_key( $date, $edition, $step, $part );
        if ( isset( $steps[ $key ] ) ) {
            unset( $steps[ $key ] );
            presshub_ai_write_pending_briefing_steps( $steps );
        }
    } finally {
        presshub_ai_pending_steps_unlock( $lock );
    }
}

/**
 * Seconds past its due time before a step whose event is gone counts as
 * lost. Filter: `presshub_ai_briefing_step_lost_after_sec`.
 */
function presshub_ai_briefing_step_lost_after_sec() {
    $sec = function_exists( 'apply_filters' ) ? (int) apply_filters( 'presshub_ai_briefing_step_lost_after_sec', 300 ) : 300;
    return max( 60, $sec );
}

/**
 * How many times one lost step is queued again. Filter:
 * `presshub_ai_briefing_step_max_requeues`.
 */
function presshub_ai_briefing_step_max_requeues() {
    $n = function_exists( 'apply_filters' ) ? (int) apply_filters( 'presshub_ai_briefing_step_max_requeues', 2 ) : 2;
    return max( 0, $n );
}

/**
 * Run the lost-step sweep at most every two minutes, in cron and admin
 * requests only. Reads one non-autoloaded option when nothing is pending.
 */
function presshub_ai_maybe_sweep_lost_briefing_steps() {
    $doing_cron = function_exists( 'wp_doing_cron' ) && wp_doing_cron();
    $is_admin   = function_exists( 'is_admin' ) && is_admin() && ! ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() );
    if ( ! $doing_cron && ! $is_admin ) {
        return 0;
    }
    if ( 'init' === ( function_exists( 'current_action' ) ? current_action() : '' ) && ! $doing_cron ) {
        return 0; // Admin requests run it on admin_init.
    }
    if ( false !== get_transient( 'presshub_ai_step_sweep_lock' ) ) {
        return 0;
    }
    set_transient( 'presshub_ai_step_sweep_lock', 1, 2 * MINUTE_IN_SECONDS );
    try {
        return presshub_ai_sweep_lost_briefing_steps();
    } catch ( \Throwable $t ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Lost briefing step sweep failed: ' . $t->getMessage() );
        }
        return 0;
    }
}

/**
 * Queue again any briefing step whose cron event disappeared before it ran.
 *
 * A step is lost when it is past its due time by
 * presshub_ai_briefing_step_lost_after_sec(), has not started (starting
 * clears it) and its event is no longer in the cron list. An event that is
 * still listed, even late, is left to WordPress. Each step is queued again at
 * most presshub_ai_briefing_step_max_requeues() times; after that the sweep
 * logs an error and forgets it.
 *
 * The whole sweep holds the pending-steps lock, so a step that starts (and
 * clears itself) in the meantime is never written back, and two sweeps never
 * run at once. A scheduled audio step skips when the podcast post exists, so
 * the one remaining window (WordPress removes an event a moment before it
 * runs it) cannot make a second post.
 *
 * @param int|null $now Reference time (tests).
 * @return int Steps queued again.
 */
function presshub_ai_sweep_lost_briefing_steps( $now = null ) {
    // Cheap check without the lock: usually nothing is pending.
    if ( empty( presshub_ai_read_pending_briefing_steps() ) ) {
        return 0;
    }
    $now      = null === $now ? time() : (int) $now;
    $lost_sec = presshub_ai_briefing_step_lost_after_sec();
    $max      = presshub_ai_briefing_step_max_requeues();
    $requeued = 0;

    $lock = presshub_ai_pending_steps_lock();
    if ( ! $lock ) {
        return 0; // Another sweep or a busy writer: try on the next round.
    }
    try {
        $steps   = presshub_ai_read_pending_briefing_steps();
        $overdue = [];
        foreach ( $steps as $key => $entry ) {
            if ( ! is_array( $entry ) || '' === (string) ( $entry['date'] ?? '' ) || '' === (string) ( $entry['step'] ?? '' ) ) {
                $overdue[ $key ] = null; // Broken: drop it.
            } elseif ( (int) ( $entry['due'] ?? 0 ) + $lost_sec <= $now ) {
                $overdue[ $key ] = $entry;
            }
        }
        if ( empty( $overdue ) ) {
            return 0;
        }
        presshub_ai_refresh_cron_cache();

        foreach ( $overdue as $key => $entry ) {
            if ( null === $entry ) {
                unset( $steps[ $key ] );
                presshub_ai_write_pending_briefing_steps( $steps );
                continue;
            }
            $args = [ (string) $entry['date'], 'noon' === ( $entry['edition'] ?? '' ) ? 'noon' : 'morning', (string) $entry['step'], (int) ( $entry['part'] ?? 0 ) ];
            if ( function_exists( 'wp_next_scheduled' ) && false !== wp_next_scheduled( 'presshub_ai_run_briefing_step', $args ) ) {
                continue;
            }
            $context = [ 'date' => $args[0], 'edition' => $args[1], 'step' => $args[2], 'part' => $args[3], 'queued_for' => gmdate( 'c', (int) ( $entry['due'] ?? 0 ) ) ];
            $attempt = (int) ( $entry['attempts'] ?? 0 ) + 1;
            if ( $attempt > $max ) {
                unset( $steps[ $key ] );
                presshub_ai_write_pending_briefing_steps( $steps );
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::error( sprintf( 'Briefing step "%s" was lost from the cron list again and has been queued the maximum %d time(s); run it from the Daily Briefing Hub.', $args[2], $max ), $context );
                }
                continue;
            }

            // Save the attempt first: record_pending_briefing_step() keeps it.
            $steps[ $key ]['attempts'] = $attempt;
            presshub_ai_write_pending_briefing_steps( $steps );

            if ( presshub_ai_schedule_briefing_step( $args[0], $args[1], $args[2], $args[3] ) ) {
                $requeued++;
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning( sprintf( 'Briefing step "%s" was queued but its cron event disappeared before it ran; queued again (attempt %d of %d).', $args[2], $attempt, $max ), $context );
                }
            } else {
                $steps = presshub_ai_read_pending_briefing_steps();
                unset( $steps[ $key ] );
                presshub_ai_write_pending_briefing_steps( $steps );
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::error( sprintf( 'Briefing step "%s" was lost from the cron list and could not be queued again; run it from the Daily Briefing Hub.', $args[2] ), $context );
                }
            }
            // presshub_ai_schedule_briefing_step() rewrote the option.
            $steps = presshub_ai_read_pending_briefing_steps();
        }
        return $requeued;
    } finally {
        presshub_ai_pending_steps_unlock( $lock );
    }
}

/**
 * Podcast script step. On success, queues the audio step (or runs it inline
 * when $chain is true and it cannot be queued).
 *
 * @param string $date    Briefing date (Y-m-d).
 * @param string $edition morning | noon.
 * @param bool   $chain   Continue with the audio step.
 * @return array|WP_Error Script result.
 */
function presshub_ai_run_podcast_script_step( $date, $edition, $chain = true ) {
    $label    = 'noon' === $edition ? 'Noon News Briefing' : 'Daily News Briefing';
    $producer = new PressHub_AI_Podcast_Producer();
    $preset   = (string) get_option( 'presshub_ai_briefing_podcast_preset', '' );
    $duration = (string) get_option( 'presshub_ai_briefing_target_duration', '5_min' );
    $result   = $producer->generate_dialogue_script( $date, null, $preset, $duration, 'curated_briefing', [], $edition );

    if ( is_wp_error( $result ) ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::error( $label . ' generation cron error in podcast dialogue: ' . $result->get_error_message() );
        }
        return $result;
    }
    if ( class_exists( 'PressHub_AI_Logger' ) ) {
        PressHub_AI_Logger::info( $label . ' podcast dialogue generated successfully.' );
    }

    if ( $chain && ! presshub_ai_schedule_briefing_step( $date, $edition, 'audio' ) ) {
        presshub_ai_run_podcast_audio_step( $date, $edition, 0, false );
    }
    return $result;
}

/**
 * Audio synthesis step, guarded by the watchdog retry (#160).
 *
 * When $budgeted, new TTS calls stop after presshub_ai_briefing_step_time_budget_sec()
 * and a continuation step resumes from the turn cache in a fresh request, so a
 * long episode never runs into the host's request time limit.
 *
 * @param string $date     Briefing date (Y-m-d).
 * @param string $edition  morning | noon.
 * @param int    $part     Continuation number (0 for the first run).
 * @param bool   $budgeted Apply the time budget (scheduled steps only).
 * @return array|WP_Error|string Synthesis result, or 'continued'.
 */
function presshub_ai_run_podcast_audio_step( $date, $edition, $part = 0, $budgeted = false ) {
    $label = 'noon' === $edition ? 'Noon News Briefing' : 'Daily News Briefing';
    $part  = max( 0, (int) $part );

    if ( $part > 0 && presshub_ai_find_podcast_post_id( $date, $edition ) > 0 ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( 'Podcast synthesis continuation skipped: a podcast post already exists.', [ 'date' => $date, 'edition' => $edition, 'part' => $part ] );
        }
        presshub_ai_disarm_synthesis_watchdog( $date, $edition );
        return null;
    }

    // 2.74.0 - one audio job per edition: a job that finds another one voicing
    // this edition stops before touching its watchdog or scheduling a retry.
    if ( ! PressHub_AI_Audio_Synthesizer::acquire_run_lock( (string) $date, (string) $edition ) ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( 'Podcast audio step skipped: another audio job is already voicing this edition.', [ 'date' => $date, 'edition' => $edition, 'part' => $part ] );
        }
        return null;
    }

    // 2.113.0 - Speech on Gemini Batch: the edition's voice turns go out as one
    // Batch job first; the step is queued again when it ends (turn cache filled).
    if ( class_exists( 'PressHub_AI_TTS_Batch' ) ) {
        $gate = PressHub_AI_TTS_Batch::gate(
            'podcast:' . $date . ':' . $edition,
            static function () use ( $date, $edition ) {
                ( new PressHub_AI_Audio_Synthesizer() )->collect_podcast_requests( (string) $date, (string) $edition );
            },
            [ 'type' => 'podcast', 'date' => (string) $date, 'edition' => (string) $edition, 'part' => $part ]
        );
        if ( 'wait' === $gate ) {
            PressHub_AI_Audio_Synthesizer::release_run_lock( (string) $date, (string) $edition );
            return 'batch_waiting';
        }
    }

    presshub_ai_arm_synthesis_watchdog( $date, $edition );
    $budget = $budgeted ? presshub_ai_briefing_step_time_budget_sec() : 0;
    try {
        $synthesizer = new PressHub_AI_Audio_Synthesizer();
        if ( $budget > 0 && method_exists( $synthesizer, 'set_live_call_deadline' ) ) {
            $synthesizer->set_live_call_deadline( microtime( true ) + $budget );
        }
        $result = $synthesizer->synthesize_podcast( $date, '', $edition );

        if ( is_wp_error( $result ) ) {
            if ( 'synthesis_time_budget' !== $result->get_error_code() && class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( $label . ' generation cron error in audio synthesis: ' . $result->get_error_message() );
            }
        } else {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::info( $label . ' audio podcast synthesized successfully.' );
            }
            // synthesize_podcast() has started the English and Turkish versions.
        }
    } catch ( \Throwable $t ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::error( $label . ' generation cron exception in audio synthesis: ' . $t->getMessage(), [
                'exception' => $t->getMessage(),
                'trace'     => $t->getTraceAsString(),
            ] );
        }
        $result = new WP_Error( 'synthesis_exception', $t->getMessage() );
    }
    // The watchdog only covers a process that never returns: a returned
    // result replaces it (success: nothing to retry; error: the regular retry).
    presshub_ai_disarm_synthesis_watchdog( $date, $edition );
    PressHub_AI_Audio_Synthesizer::release_run_lock( (string) $date, (string) $edition );

    if ( is_wp_error( $result ) && 'synthesis_time_budget' === $result->get_error_code() ) {
        if ( $part < presshub_ai_briefing_step_max_continuations()
            && presshub_ai_schedule_briefing_step( $date, $edition, 'audio', $part + 1 )
        ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::info( sprintf( 'Podcast synthesis reached its %d s step budget; continuation %d resumes from the turn cache.', $budget, $part + 1 ), [ 'date' => $date, 'edition' => $edition ] );
            }
            return 'continued';
        }
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::error( $label . ' audio synthesis ran out of continuation steps.', [ 'date' => $date, 'edition' => $edition, 'part' => $part ] );
        }
    }
    if ( is_wp_error( $result ) ) {
        presshub_ai_maybe_schedule_synthesis_retry( $date, $edition, $result );
    }
    return $result;
}

/**
 * Error codes for which an automatic synthesis retry cannot help (Issue #153):
 * missing configuration, an empty script, or an exhausted per-day quota.
 *
 * @return string[]
 */
function presshub_ai_synthesis_retry_excluded_codes() {
    return [
        'tts_daily_quota_exceeded',
        'missing_tts_model',
        'missing_tts_voice',
        'no_gemini_key',
        'no_api_key',
        'empty_script',
    ];
}

/**
 * Issue #153 — after a scheduled synthesis fails, schedule one retry.
 *
 * The retry resumes from the turn cache, so only the missing turns are
 * requested again. Not scheduled when disabled (delay 0), for errors a retry
 * cannot fix, or when a retry for the same date and edition is already queued.
 *
 * @param string   $date    Briefing date (Y-m-d).
 * @param string   $edition morning | noon.
 * @param WP_Error $error   The synthesis error.
 * @return bool True when a retry was scheduled.
 */
function presshub_ai_maybe_schedule_synthesis_retry( $date, $edition, $error ) {
    $delay_min = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_cron_retry_delay_min() : 0;
    $code      = is_wp_error( $error ) ? (string) $error->get_error_code() : '';
    $args      = [ (string) $date, (string) $edition ];

    if ( $delay_min <= 0 ) {
        return false;
    }
    if ( in_array( $code, presshub_ai_synthesis_retry_excluded_codes(), true ) ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( 'Podcast synthesis failed with a non-retryable error; no automatic retry scheduled.', [
                'date'       => $date,
                'edition'    => $edition,
                'error_code' => $code,
            ] );
        }
        return false;
    }
    if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( 'presshub_ai_retry_podcast_synthesis', $args ) ) {
        return false;
    }

    $when = time() + $delay_min * 60;
    wp_schedule_single_event( $when, 'presshub_ai_retry_podcast_synthesis', $args );
    if ( class_exists( 'PressHub_AI_Logger' ) ) {
        PressHub_AI_Logger::warning( sprintf( 'Podcast synthesis failed; one automatic retry scheduled in %d minutes.', $delay_min ), [
            'date'          => $date,
            'edition'       => $edition,
            'error_code'    => $code,
            'error_message' => is_wp_error( $error ) ? $error->get_error_message() : '',
            'retry_at'      => gmdate( 'c', $when ),
        ] );
    }
    return true;
}

/**
 * Minutes after the start of a scheduled synthesis before the watchdog retry
 * fires. Longer than a normal synthesis (4-6 minutes) so the retry never runs
 * alongside the original.
 */
function presshub_ai_synthesis_watchdog_delay_min() {
    $delay_min = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_cron_retry_delay_min() : 0;
    return $delay_min > 0 ? max( 20, $delay_min ) : 0;
}

/**
 * Before a scheduled synthesis starts, queue its one retry in advance.
 *
 * When the host kills the PHP process mid-synthesis (time or memory limit),
 * synthesize_podcast() never returns and no error-driven retry is scheduled:
 * the podcast is silently lost (13/11/2026 morning edition). The watchdog
 * retry is queued first and removed as soon as synthesis returns, so it only
 * fires when the process died. It resumes from the turn cache and skips when
 * a podcast post already exists. Not armed when retries are disabled (delay 0).
 *
 * @param string $date    Briefing date (Y-m-d).
 * @param string $edition morning | noon.
 * @return bool True when the watchdog was armed.
 */
function presshub_ai_arm_synthesis_watchdog( $date, $edition ) {
    $delay_min = presshub_ai_synthesis_watchdog_delay_min();
    $args      = [ (string) $date, (string) $edition ];
    if ( $delay_min <= 0 || ! function_exists( 'wp_schedule_single_event' ) ) {
        return false;
    }
    if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( 'presshub_ai_retry_podcast_synthesis', $args ) ) {
        return false;
    }
    $when = time() + $delay_min * 60;
    wp_schedule_single_event( $when, 'presshub_ai_retry_podcast_synthesis', $args );
    if ( class_exists( 'PressHub_AI_Logger' ) ) {
        PressHub_AI_Logger::info( sprintf( 'Podcast synthesis watchdog armed: a retry runs in %d minutes unless synthesis finishes first.', $delay_min ), [
            'date'     => $date,
            'edition'  => $edition,
            'retry_at' => gmdate( 'c', $when ),
        ] );
    }
    return true;
}

/**
 * Remove the watchdog retry once synthesis has returned (success or error).
 *
 * @param string $date    Briefing date (Y-m-d).
 * @param string $edition morning | noon.
 */
function presshub_ai_disarm_synthesis_watchdog( $date, $edition ) {
    $args = [ (string) $date, (string) $edition ];
    if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_unschedule_event' ) ) {
        return;
    }
    $timestamp = wp_next_scheduled( 'presshub_ai_retry_podcast_synthesis', $args );
    if ( false !== $timestamp ) {
        wp_unschedule_event( $timestamp, 'presshub_ai_retry_podcast_synthesis', $args );
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::debug( 'Podcast synthesis watchdog disarmed: synthesis returned.', [
                'date'    => $date,
                'edition' => $edition,
            ] );
        }
    }
}

/**
 * Find the podcast post already published or drafted for a date and edition.
 *
 * @return int Post ID, 0 when none.
 */
function presshub_ai_find_podcast_post_id( $date, $edition ) {
    if ( ! function_exists( 'get_posts' ) ) {
        return 0;
    }
    $meta_query = [
        [ 'key' => '_presshub_briefing_date', 'value' => (string) $date ],
        [ 'key' => '_presshub_briefing_type', 'value' => 'podcast' ],
        [ 'key' => '_presshub_briefing_edition', 'value' => (string) $edition ],
    ];
    $posts = get_posts( [
        'post_type'      => 'post',
        'post_status'    => [ 'publish', 'pending', 'draft', 'future', 'private' ],
        'posts_per_page' => 1,
        'fields'         => 'ids',
        'meta_query'     => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded lookup for the day's podcast post.
    ] );
    $first = is_array( $posts ) && ! empty( $posts ) ? reset( $posts ) : 0;
    return is_object( $first ) ? (int) ( $first->ID ?? 0 ) : (int) $first;
}

/**
 * Issue #153 — run the one scheduled synthesis retry. Never reschedules.
 *
 * @param string $date    Briefing date (Y-m-d).
 * @param string $edition morning | noon.
 * @return array|WP_Error|null Synthesis result; null when skipped.
 */
function presshub_ai_execute_synthesis_retry( $date = '', $edition = 'morning' ) {
    if ( function_exists( 'set_time_limit' ) ) {
        @set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
    }
    if ( function_exists( 'ignore_user_abort' ) ) {
        @ignore_user_abort( true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
    }
    $date    = (string) $date;
    $edition = 'noon' === $edition ? 'noon' : 'morning';

    $existing = presshub_ai_find_podcast_post_id( $date, $edition );
    if ( $existing > 0 ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( 'Scheduled podcast synthesis retry skipped: a podcast post already exists.', [
                'date'    => $date,
                'edition' => $edition,
                'post_id' => $existing,
            ] );
        }
        return null;
    }

    if ( class_exists( 'PressHub_AI_Logger' ) ) {
        PressHub_AI_Logger::info( 'Scheduled podcast synthesis retry started.', [ 'date' => $date, 'edition' => $edition ] );
    }
    try {
        $synthesizer = new PressHub_AI_Audio_Synthesizer();
        $result      = $synthesizer->synthesize_podcast( $date, '', $edition );
    } catch ( \Throwable $t ) {
        $result = new WP_Error( 'synthesis_exception', $t->getMessage() );
    }

    // 2.74.0 - another job is voicing this edition right now; it finishes the episode.
    if ( is_wp_error( $result ) && 'synthesis_in_progress' === $result->get_error_code() ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( 'Scheduled podcast synthesis retry skipped: another audio job is voicing this edition.', [ 'date' => $date, 'edition' => $edition ] );
        }
        return null;
    }

    if ( is_wp_error( $result ) ) {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::error( 'Scheduled podcast synthesis retry failed; giving up. Re-run audio synthesis from the Daily Briefing Hub.', [
                'date'          => $date,
                'edition'       => $edition,
                'error_code'    => $result->get_error_code(),
                'error_message' => $result->get_error_message(),
            ] );
        }
    } elseif ( class_exists( 'PressHub_AI_Logger' ) ) {
        PressHub_AI_Logger::info( 'Scheduled podcast synthesis retry succeeded.', [ 'date' => $date, 'edition' => $edition ] );
    }
    return $result;
}

/**
 * Execute the automated Greek noon news harvest cron.
 *
 * @return array Harvest payload.
 */
function presshub_ai_execute_noon_harvest_cron() {
    if ( function_exists( 'set_time_limit' ) ) {
        @set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
    }
    if ( function_exists( 'ignore_user_abort' ) ) {
        @ignore_user_abort( true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the return value.
    }

    if ( class_exists( 'PressHub_AI_Logger' ) ) {
        PressHub_AI_Logger::info( 'PressHub Noon News Harvest Cron started.' );
    }

    $harvester = new PressHub_AI_News_Harvester();
    $sources   = class_exists( 'PressHub_AI_Settings_Storage' )
        ? PressHub_AI_Settings_Storage::get_briefing_sources()
        : ( class_exists( 'PressHub_AI_Settings' ) ? PressHub_AI_Settings::default_briefing_sources() : [] );
    $date      = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
    $budget    = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_harvest_time_budget() : 60;
    $result    = $harvester->harvest_all( $sources, $date, $budget, 'noon' );

    if ( class_exists( 'PressHub_AI_Logger' ) ) {
        $count = is_array( $result['articles'] ?? null ) ? count( $result['articles'] ) : 0;
        PressHub_AI_Logger::info( sprintf( 'PressHub Noon News Harvest Cron completed: %d articles harvested.', $count ) );
    }

    return $result;
}

/**
 * Execute the automated noon news briefing generation cron (Issue #187: the
 * script and audio run as their own cron steps, as for the morning edition).
 *
 * @return array Generated results payload.
 */
function presshub_ai_execute_noon_generation_cron() {
    return presshub_ai_execute_edition_generation_cron( 'noon' );
}


