<?php
/**
 * Setup check (#247): what stops PressHub from working right now, each with
 * a link to its fix. Shown at the top of Settings → Connections and as a
 * small box on the Daily Briefing Hub.
 *
 * Built only from stored settings, the worker's last heartbeat and the
 * cached test results in PressHub_Connection_Status, so it makes no remote
 * request.
 *
 * @package presshub-ai-editor
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-connection-status.php';
require_once __DIR__ . '/class-settings-sections.php';

class PressHub_Setup_Check {

    /** Avoid repeating the same approval mailbox configuration error in one request. */
    private static bool $approval_mailbox_config_logged = false;
    private static bool $approval_outgoing_config_logged = false;

    /** A pull worker heard from within this many seconds is running (as in the worker client). */
    const WORKER_ONLINE_SECONDS = 180;

    /**
     * @return array<int,array{text:string,url:string,link:string,level:string}>
     */
    public static function problems( int $now = 0 ): array {
        $now      = $now ?: time();
        $problems = [];
        $add      = static function ( string $text, string $anchor, string $link, string $level = 'error' ) use ( &$problems ) {
            $problems[ $text ] = [
                'text'  => $text,
                'url'   => PressHub_Settings_Sections::url( 'connections', $anchor ),
                'link'  => $link,
                'level' => $level,
            ];
        };

        // AI providers: at least one enabled provider that can be called.
        $providers = [];
        if ( ! class_exists( 'PressHub_AI_Provider_Store' ) && file_exists( __DIR__ . '/class-provider-store.php' ) ) {
            require_once __DIR__ . '/class-provider-store.php';
        }
        if ( class_exists( 'PressHub_AI_Provider_Store' ) ) {
            foreach ( PressHub_AI_Provider_Store::get_all( false ) as $p ) {
                $providers[ (string) ( $p['id'] ?? '' ) ] = $p;
            }
            $usable = array_filter( $providers, static function ( $p ) {
                return ! empty( $p['enabled'] ) && ( ! empty( $p['api_key'] ) || 'ollama_local' === ( $p['type'] ?? '' ) );
            } );
            if ( ! $usable ) {
                $add( __( 'No AI provider has a key, so drafting, QA and the Daily Briefing cannot run.', 'presshub-ai-editor' ), 'ai-providers', __( 'Add a provider key', 'presshub-ai-editor' ) );
            }
        }

        // #475: research articles are switched on, but no usable approver is chosen.
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_research_articles_enabled() ) {
            $approvers   = PressHub_AI_Settings_Storage::get_research_approvers();
            $valid_count = 0;
            foreach ( $approvers as $uid ) {
                $ok = class_exists( 'PressHub_AI_Journalist_Approval' ) ? PressHub_AI_Journalist_Approval::is_valid_approver( (int) $uid ) : ( (int) $uid > 0 );
                if ( $ok ) {
                    $valid_count++;
                }
            }
            if ( 0 === $valid_count ) {
                $text = __( 'Daily research articles are switched on, but no valid Research approver is chosen; finished articles cannot be sent for approval or published.', 'presshub-ai-editor' );
                $problems[ $text ] = [
                    'text'  => $text,
                    'url'   => PressHub_Settings_Sections::url( 'daily-briefing', 'presshub_ai_research_approvers' ),
                    'link'  => __( 'Choose Research approvers', 'presshub-ai-editor' ),
                    'level' => 'error',
                ];
            }
        }

        // #583: with the QA gate off, research articles are finalised without an approval round.
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_research_articles_enabled() && ! PressHub_AI_Settings_Storage::get_qa_enabled() ) {
            $text = __( 'Daily research articles are switched on, but the QA gate is off, so finished research articles never get an approval round or an approval email; they wait in Pending until an editor finds them.', 'presshub-ai-editor' );
            $section = class_exists( 'PressHub_Settings_Sections' ) ? PressHub_Settings_Sections::section_of( 'presshub_ai_qa_enabled' ) : '';
            $problems[ $text ] = [
                'text'  => $text,
                'url'   => PressHub_Settings_Sections::url( '' !== $section ? $section : 'quality', 'presshub_ai_qa_enabled' ),
                'link'  => __( 'Switch the QA gate on', 'presshub-ai-editor' ),
                'level' => 'warning',
            ];
        }

        // #447: daily research articles are switched on but web search has no usable provider/key.
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_research_articles_enabled() && class_exists( 'PressHub_AI_Web_Search' ) ) {
            try {
                $search_config = PressHub_AI_Web_Search::resolve_provider_config( PressHub_AI_Settings_Storage::get_research_search_mode() );
            } catch ( \Throwable $t ) {
                $search_config = new WP_Error( 'research_search_check_failed', $t->getMessage() );
            }
            if ( is_wp_error( $search_config ) ) {
                $code = (string) $search_config->get_error_code();
                $providers_issue = in_array( $code, [ 'missing_search_api_key', 'search_provider_disabled' ], true );
                /* translators: %s: the reason web search cannot run */
                $text = sprintf( __( 'Daily research articles are switched on, but web search cannot run: %s', 'presshub-ai-editor' ), $search_config->get_error_message() );
                $problems[ $text ] = [
                    'text'  => $text,
                    'url'   => PressHub_Settings_Sections::url( $providers_issue ? 'connections' : 'ai-models', $providers_issue ? 'ai-providers' : 'model-research-search' ),
                    'link'  => $providers_issue ? __( 'Add a Web research provider key', 'presshub-ai-editor' ) : __( 'Fix the Web research model', 'presshub-ai-editor' ),
                    'level' => 'error',
                ];
            }
        }

        // #473: research articles on, but the Research Orchestrator has no valid own frontier model.
        if ( class_exists( 'PressHub_AI_Research_Orchestrator' ) && class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_research_articles_enabled() ) {
            $orch_problem = PressHub_AI_Research_Orchestrator::setup_problem();
            if ( '' !== $orch_problem ) {
                $problems[ $orch_problem ] = [
                    'text'  => $orch_problem,
                    'url'   => PressHub_Settings_Sections::url( 'ai-models', 'model-research-orchestrator' ),
                    'link'  => __( 'Choose the Research Orchestrator frontier model', 'presshub-ai-editor' ),
                    'level' => 'error',
                ];
            }
        }

        // PDF reader provider check: supports Gemini, Anthropic, and DeepSeek (deepseek-flash via Files API).
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_research_articles_enabled() && class_exists( 'PressHub_AI_API_Client' ) ) {
            $pdf_cfg = PressHub_AI_API_Client::resolve_module_config( 'research_pdf', true );
            if ( is_array( $pdf_cfg ) && ! empty( $pdf_cfg['type'] ) ) {
                $pdf_type  = strtolower( (string) $pdf_cfg['type'] );
                $pdf_model = strtolower( (string) ( $pdf_cfg['model'] ?? ( $pdf_cfg['default_model'] ?? '' ) ) );
                if ( ! in_array( $pdf_type, [ 'gemini', 'anthropic', 'deepseek' ], true ) ) {
                    $text = __( 'Daily research articles are switched on, but the PDF reader provider does not support PDF files. Choose Google Gemini, Anthropic, or DeepSeek (deepseek-flash via the Files API).', 'presshub-ai-editor' );
                    $problems[ $text ] = [
                        'text'  => $text,
                        'url'   => PressHub_Settings_Sections::url( 'ai-models', 'model-research-pdf' ),
                        'link'  => __( 'Fix the PDF reader model', 'presshub-ai-editor' ),
                        'level' => 'warning',
                    ];
                } elseif ( 'deepseek' === $pdf_type && in_array( $pdf_model, [ 'deepseek-chat', 'deepseek-reasoner' ], true ) ) {
                    /* translators: %s: configured DeepSeek model name */
                    $text = sprintf( __( 'The PDF reader uses DeepSeek with %s, but DeepSeek Files API PDF reading requires deepseek-flash.', 'presshub-ai-editor' ), $pdf_model );
                    $problems[ $text ] = [
                        'text'  => $text,
                        'url'   => PressHub_Settings_Sections::url( 'ai-models', 'model-research-pdf' ),
                        'link'  => __( 'Switch PDF reader to deepseek-flash', 'presshub-ai-editor' ),
                        'level' => 'warning',
                    ];
                }
            }
        }

        // #474: academic search on while research articles are on, but its connection is incomplete.
        if ( class_exists( 'PressHub_AI_Academic_Search' ) && class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_research_articles_enabled() && PressHub_AI_Settings_Storage::get_research_academic_search_enabled() ) {
            $academic_problem = PressHub_AI_Academic_Search::setup_problem();
            if ( '' !== $academic_problem ) {
                $problems[ $academic_problem ] = [
                    'text'  => $academic_problem,
                    'url'   => PressHub_Settings_Sections::url( 'connections', 'academic-search' ),
                    'link'  => __( 'Finish the Academic search connection', 'presshub-ai-editor' ),
                    'level' => 'error',
                ];
            }
        }

        // Press inbox: switched on but the login is incomplete.
        $inbox_on = class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_press_inbox_enabled();
        if ( $inbox_on && ( '' === PressHub_AI_Settings_Storage::get_press_inbox_host() || '' === PressHub_AI_Settings_Storage::get_press_inbox_username() || '' === PressHub_AI_Settings_Storage::get_press_inbox_password() ) ) {
            $add( __( 'The press inbox is switched on, but its server, user name or password is missing.', 'presshub-ai-editor' ), 'press-inbox', __( 'Finish the press inbox login', 'presshub-ai-editor' ) );
        }

        // #451: approval mailbox reading switched on but its dedicated login is incomplete.
        $approval_mailbox_on = class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_approval_mailbox_enabled();
        if ( $approval_mailbox_on && ( '' === PressHub_AI_Settings_Storage::get_approval_mailbox_host() || '' === PressHub_AI_Settings_Storage::get_approval_mailbox_username() || '' === PressHub_AI_Settings_Storage::get_approval_mailbox_password() ) ) {
            $add( __( 'The approval mailbox is switched on, but its server, user name or password is missing; approval replies cannot be read (secure links still work).', 'presshub-ai-editor' ), 'approval-mailbox', __( 'Finish the approval mailbox login', 'presshub-ai-editor' ) );
            if ( ! self::$approval_mailbox_config_logged && class_exists( 'PressHub_AI_Logger' ) ) {
                self::$approval_mailbox_config_logged = true;
                PressHub_AI_Logger::error( 'Approval mailbox is switched on, but its server, user name or password is missing; approval replies cannot be read.' );
            }
        }
        // #549: approval and report emails go out over SMTP as the approval mailbox.
        $research_articles_on = class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_research_articles_enabled();
        $approval_mailbox_needed = $approval_mailbox_on || $research_articles_on;
        if ( $approval_mailbox_needed && class_exists( 'PressHub_AI_Approval_Mailer' ) ) {
            $outgoing_problem = PressHub_AI_Approval_Mailer::setup_problem();
            if ( '' !== $outgoing_problem ) {
                $add( $outgoing_problem, 'approval-mailbox', __( 'Finish the approval mailbox login', 'presshub-ai-editor' ) );
                if ( ! self::$approval_outgoing_config_logged && class_exists( 'PressHub_AI_Logger' ) ) {
                    self::$approval_outgoing_config_logged = true;
                    PressHub_AI_Logger::error( 'Approval emails cannot be sent: the outgoing approval mailbox (SMTP server, mailbox email address or password) is missing.' );
                }
            }
        }

        // Social platforms and the worker.
        $social     = class_exists( 'PressHub_Social_Settings_Storage' ) && PressHub_Settings_Sections::can_social();
        $pull       = $social && 'pull' === PressHub_Social_Settings_Storage::get_worker_mode();
        $automation = [];
        if ( $social ) {
            $sessions = get_option( 'presshub_social_worker_sessions', [] );
            $sessions = is_array( $sessions ) ? $sessions : [];
            foreach ( PressHub_Social_Settings_Storage::get_enabled_platforms() as $p ) {
                $label = self::platform_label( $p );
                $auto  = 'automation' === PressHub_Social_Settings_Storage::get_platform_engine( $p );
                if ( $auto ) {
                    $automation[] = $p;
                }
                if ( 'youtube' === $p ) {
                    $yt        = class_exists( 'PressHub_Social_YouTube' );
                    $videos_on = PressHub_Social_Settings_Storage::get_youtube_shorts_enabled() || PressHub_Social_Settings_Storage::get_youtube_podcast_enabled();
                    if ( $yt && '' !== PressHub_Social_YouTube::reconnect_reason() ) {
                        // With a YouTube video switch on, the Shorts check below says this.
                        if ( ! $videos_on ) {
                        /* translators: %s: Google's error */
                        $add( sprintf( __( 'YouTube uploads stopped: Google refused the stored sign-in (%s). Connect YouTube again.', 'presshub-ai-editor' ), PressHub_Social_YouTube::reconnect_reason() ), 'social-accounts', __( 'Connect YouTube', 'presshub-ai-editor' ) );
                        }
                    } elseif ( ! ( $yt && PressHub_Social_YouTube::is_connected() ) ) {
                        // With a YouTube video switch on, the Shorts check below says this.
                        if ( ! $videos_on ) {
                            $add( __( 'YouTube is switched on, but no YouTube channel is connected.', 'presshub-ai-editor' ), 'social-accounts', __( 'Connect YouTube', 'presshub-ai-editor' ) );
                        }
                    } elseif ( ! $pull ) {
                        // With a YouTube video switch on, the Shorts check below says this.
                        if ( ! $videos_on ) {
                            $add( __( 'YouTube is switched on, but uploads need the worker in Pull mode.', 'presshub-ai-editor' ), 'automation-worker', __( 'Change worker mode', 'presshub-ai-editor' ) );
                        }
                    } elseif ( ! PressHub_Social_Settings_Storage::is_platform_configured( $p ) ) {
                        $add( __( 'YouTube is switched on, but the worker has not said it can upload to YouTube yet. Update and restart the worker.', 'presshub-ai-editor' ), 'automation-worker', __( 'Check the worker', 'presshub-ai-editor' ) );
                    }
                    if ( $yt && PressHub_Social_YouTube::paused_until() > 0 ) {
                        /* translators: %s: UTC date and time */
                        $add( sprintf( __( 'The daily YouTube upload quota is used up. YouTube jobs wait until %s UTC.', 'presshub-ai-editor' ), gmdate( 'Y-m-d H:i', PressHub_Social_YouTube::paused_until() ) ), 'social-accounts', __( 'See YouTube', 'presshub-ai-editor' ), 'warning' );
                    }
                    if ( ! $videos_on ) {
                        $off_text              = __( 'YouTube is on in the platform list, but YouTube Shorts and podcast episodes are both off, so nothing is uploaded.', 'presshub-ai-editor' );
                        $problems[ $off_text ] = [
                            'text'  => $off_text,
                            'url'   => PressHub_Settings_Sections::url( 'social-publishing', 'shorts' ),
                            'link'  => __( 'Turn on Shorts or episodes', 'presshub-ai-editor' ),
                            'level' => 'warning',
                        ];
                    }
                } elseif ( ! PressHub_Social_Settings_Storage::is_platform_configured( $p ) ) {
                    if ( $auto ) {
                        /* translators: %s: platform name */
                        $add( sprintf( __( '%s is switched on, but the worker has not reported a login for it.', 'presshub-ai-editor' ), $label ), 'automation-worker', __( 'Check the worker', 'presshub-ai-editor' ) );
                    } else {
                        /* translators: %s: platform name */
                        $add( sprintf( __( '%s is switched on, but its account details are missing.', 'presshub-ai-editor' ), $label ), 'social-accounts', __( 'Add the account details', 'presshub-ai-editor' ) );
                    }
                } elseif ( $auto && $pull && array_key_exists( $p, $sessions ) && empty( $sessions[ $p ] ) ) {
                    /* translators: %s: platform name */
                    $add( sprintf( __( '%s needs a new login on the worker. Its posts wait until then.', 'presshub-ai-editor' ), $label ), 'automation-worker', __( 'See the worker logins', 'presshub-ai-editor' ) );
                }
            }
            if ( $pull && $automation ) {
                $last = (int) get_option( 'presshub_social_worker_last_seen', 0 );
                if ( $last <= 0 || ( $now - $last ) > self::WORKER_ONLINE_SECONDS ) {
                    $text = $last > 0
                        /* translators: %s: time the worker was last heard from */
                        ? sprintf( __( 'The worker is not running (last heard from %s). Posts on the automation engine wait until it is back.', 'presshub-ai-editor' ), PressHub_Connection_Status::time_label( $last, $now ) )
                        : __( 'The worker has never reported in. Posts on the automation engine wait until it runs.', 'presshub-ai-editor' );
                    $add( $text, 'automation-worker', __( 'Check the worker', 'presshub-ai-editor' ) );
                }
            }
            if ( ! class_exists( 'PressHub_Social_Settings_Render' ) && file_exists( __DIR__ . '/class-social-settings-render.php' ) ) {
                require_once __DIR__ . '/class-social-settings-render.php';
            }
            if ( class_exists( 'PressHub_Social_Settings_Render' ) ) {
                foreach ( ( new PressHub_Social_Settings_Render() )->shorts_unmet_requirements() as $issue ) {
                    $problems[ $issue['text'] ] = [ 'text' => $issue['text'], 'url' => $issue['url'], 'link' => $issue['link'], 'level' => 'error' ];
                }
            }
        }

        // The last result of each test that still matters.
        foreach ( PressHub_Connection_Status::all() as $id => $entry ) {
            $target = self::check_target( (string) $id, $providers, $social, $pull, $automation, $inbox_on, $approval_mailbox_needed );
            if ( ! $target ) {
                continue;
            }
            $d = PressHub_Connection_Status::describe( $entry, $now );
            if ( 'error' === $d['state'] ) {
                /* translators: 1: connection name, 2: status, 3: "checked HH:MM" */
                $add( sprintf( __( '%1$s: %2$s (%3$s).', 'presshub-ai-editor' ), $target['label'], $d['label'], $d['checked'] ), $target['anchor'], __( 'Fix and test again', 'presshub-ai-editor' ) );
            } elseif ( 'warning' === $d['state'] ) {
                /* translators: 1: connection name, 2: e.g. "Valid, 3 days left" */
                $add( sprintf( __( '%1$s: the token expires soon (%2$s).', 'presshub-ai-editor' ), $target['label'], $d['label'] ), $target['anchor'], __( 'Replace the token', 'presshub-ai-editor' ), 'warning' );
            }
        }

        return array_values( $problems );
    }

    /**
     * Name and anchor of a cached check, or null when it no longer matters
     * (provider deleted, platform switched off, inbox off).
     */
    private static function check_target( string $id, array $providers, bool $social, bool $pull, array $automation, bool $inbox_on, bool $approval_mailbox_needed = false ): ?array {
        if ( 0 === strpos( $id, 'provider:' ) ) {
            $pid = substr( $id, 9 );
            foreach ( $providers as $key => $p ) {
                if ( sanitize_key( (string) $key ) === $pid && ! empty( $p['enabled'] ) ) {
                    return [ 'label' => (string) ( $p['name'] ?? $key ), 'anchor' => 'ai-providers' ];
                }
            }
            return null;
        }
        if ( 'press_inbox' === $id ) {
            return $inbox_on ? [ 'label' => __( 'Press inbox', 'presshub-ai-editor' ), 'anchor' => 'press-inbox' ] : null;
        }
        if ( 'approval_mailbox' === $id ) {
            return $approval_mailbox_needed ? [ 'label' => __( 'Approval mailbox', 'presshub-ai-editor' ), 'anchor' => 'approval-mailbox' ] : null;
        }
        if ( 'worker' === $id ) {
            // In Pull mode the heartbeat above is the better signal.
            return $social && ! $pull && $automation ? [ 'label' => __( 'Automation worker', 'presshub-ai-editor' ), 'anchor' => 'automation-worker' ] : null;
        }
        if ( 0 === strpos( $id, 'social:' ) && $social ) {
            $p = substr( $id, 7 );
            if ( 'youtube' === $p && class_exists( 'PressHub_Social_YouTube' ) && '' !== PressHub_Social_YouTube::reconnect_reason() ) {
                return null; // The refused sign-in is already listed above.
            }
            if ( PressHub_Social_Settings_Storage::is_platform_enabled( $p ) ) {
                // YouTube's sign-in is in Social platform accounts, not on the worker.
                $auto = 'youtube' !== $p && 'automation' === PressHub_Social_Settings_Storage::get_platform_engine( $p );
                return [ 'label' => self::platform_label( $p ), 'anchor' => $auto ? 'automation-worker' : 'social-accounts' ];
            }
        }
        return null;
    }

    private static function platform_label( string $p ): string {
        return class_exists( 'PressHub_Social_Settings_Render' ) ? PressHub_Social_Settings_Render::platform_label( $p ) : ucfirst( $p );
    }

    /**
     * The setup check box. A static notice with a heading (not an alert),
     * so it is read in page order.
     *
     * @param bool $compact The Daily Briefing Hub box: at most three items and a link to the rest.
     */
    public static function render( bool $compact = false ): string {
        $problems = self::problems();
        $id       = $compact ? 'presshub-setup-check-hub' : 'presshub-setup-check';
        // On Connections: one button that runs every Test on the page.
        $recheck  = $compact ? '' : '<p class="presshub-conn-recheck"><button type="button" class="button presshub-conn-recheck-all">' . esc_html__( 'Recheck all connections', 'presshub-ai-editor' ) . '</button> '
            . '<span class="presshub-conn-recheck-status" role="status" aria-live="polite"></span></p>';
        if ( ! $problems ) {
            return '<div class="notice notice-success inline presshub-setup-check is-ok" id="' . esc_attr( $id ) . '"><h2 class="presshub-setup-check-title">' . esc_html__( 'Setup check', 'presshub-ai-editor' ) . '</h2><p>'
                . esc_html__( 'Everything is connected.', 'presshub-ai-editor' ) . '</p>' . $recheck . '</div>';
        }
        $shown = $compact ? array_slice( $problems, 0, 3 ) : $problems;
        $out   = '<div class="notice notice-warning inline presshub-setup-check" id="' . esc_attr( $id ) . '">';
        $out  .= '<h2 class="presshub-setup-check-title">' . esc_html__( 'Setup check', 'presshub-ai-editor' ) . '</h2>';
        /* translators: %d: number of problems */
        $out  .= '<p>' . esc_html( sprintf( _n( '%d thing needs attention:', '%d things need attention:', count( $problems ), 'presshub-ai-editor' ), count( $problems ) ) ) . '</p><ul class="presshub-setup-check-list">';
        foreach ( $shown as $p ) {
            $out .= '<li class="is-' . esc_attr( $p['level'] ) . '">' . esc_html( $p['text'] ) . ' <a href="' . esc_url( $p['url'] ) . '">' . esc_html( $p['link'] ) . '</a></li>';
        }
        $out .= '</ul>' . $recheck;
        if ( $compact ) {
            $out .= '<p><a href="' . esc_url( PressHub_Settings_Sections::url( 'connections' ) ) . '">' . esc_html__( 'Open Connections', 'presshub-ai-editor' ) . '</a></p>';
        }
        $out .= '</div>';
        return $out;
    }
}
