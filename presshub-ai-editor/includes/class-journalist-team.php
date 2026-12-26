<?php
/**
 * PressHub_AI_Journalist_Team — AI journalist team registry, settings and
 * the permission-protected Preview action (#428 revision 4, #430 slice 1).
 *
 * Slice 1 builds the reusable drafting core, the eight roles and Preview on a
 * sample work request. A preview creates or changes no post, sends no email
 * and makes no approval token; there is no scheduled entry point.
 *
 * @package PressHub_AI_Editor
 * @since 2.118.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Journalist_Team {

    /** Option/action prefix of the team settings. */
    const PREFIX = 'presshub_ai_journalist_team_';

    /** Role slugs in definition order (the order the design lists them). */
    const ROLE_SLUGS = [ 'editor', 'researcher', 'investigator', 'writer', 'fact_checker', 'copy_editor', 'legal_reviewer', 'seo_editor' ];

    /** Eight role actions = eight generation kinds = eight prompt/module names. */
    const ACTIONS = [
        'journalist_editor',
        'journalist_researcher',
        'journalist_investigator',
        'journalist_writer',
        'journalist_fact_checker',
        'journalist_copy_editor',
        'journalist_legal_reviewer',
        'journalist_seo_editor',
    ];

    /** Roles whose calls get the explicit bounded Corrections block. */
    const CORRECTIONS_ACTIONS = [
        'journalist_editor',
        'journalist_researcher',
        'journalist_investigator',
        'journalist_fact_checker',
        'journalist_legal_reviewer',
    ];

    /** Preview admin-post action, nonce action and runtime-state option. */
    const PREVIEW_ACTION  = 'presshub_ai_journalist_team_preview';
    const PREVIEW_NONCE   = 'presshub_ai_journalist_team_preview';
    const PREVIEW_OPTION  = 'presshub_ai_journalist_team_previews';
    const PREVIEW_RETENTION_DAYS = 7;
    const PREVIEW_MAX     = 20;

    /** Clock override for preview-record retention tests. */
    private static ?int $now = null;

    public static function set_now( ?int $now ): void {
        self::$now = $now;
    }

    public static function now(): int {
        return self::$now ?? time();
    }

    /** Label of each role in the prompt UI and preview output. */
    public static function role_label( string $role ): string {
        $labels = [
            'editor'         => __( 'Editor', 'presshub-ai-editor' ),
            'researcher'     => __( 'Researcher', 'presshub-ai-editor' ),
            'investigator'   => __( 'Investigator', 'presshub-ai-editor' ),
            'writer'         => __( 'Writer', 'presshub-ai-editor' ),
            'fact_checker'   => __( 'Fact-Checker', 'presshub-ai-editor' ),
            'copy_editor'    => __( 'Copy Editor', 'presshub-ai-editor' ),
            'legal_reviewer' => __( 'Legal Reviewer', 'presshub-ai-editor' ),
            'seo_editor'     => __( 'SEO Editor', 'presshub-ai-editor' ),
        ];
        return $labels[ $role ] ?? $role;
    }

    /** Plain labels of the eight actions/kinds (design Appendix A.2). */
    public static function action_label( string $action ): string {
        $labels = [
            'journalist_editor'         => __( 'Journalist editor', 'presshub-ai-editor' ),
            'journalist_researcher'     => __( 'Journalist researcher', 'presshub-ai-editor' ),
            'journalist_investigator'   => __( 'Journalist investigator', 'presshub-ai-editor' ),
            'journalist_writer'         => __( 'Journalist writer', 'presshub-ai-editor' ),
            'journalist_fact_checker'   => __( 'Journalist fact-checker', 'presshub-ai-editor' ),
            'journalist_copy_editor'    => __( 'Journalist copy editor', 'presshub-ai-editor' ),
            'journalist_legal_reviewer' => __( 'Journalist legal reviewer', 'presshub-ai-editor' ),
            'journalist_seo_editor'     => __( 'Journalist SEO editor', 'presshub-ai-editor' ),
        ];
        return $labels[ $action ] ?? $action;
    }

    /**
     * The eight roles: label, action/kind/module, prompt option and asset,
     * model row/options and specialist switch option ('' for the core four).
     *
     * @return array<string,array<string,string|bool>>
     */
    public static function roles(): array {
        $roles = [];
        foreach ( self::ROLE_SLUGS as $slug ) {
            $action = 'journalist_' . $slug;
            $roles[ $slug ] = [
                'slug'            => $slug,
                'label'           => self::role_label( $slug ),
                'action'          => $action,
                'kind'            => $action,
                'module'          => $action,
                'model_task'      => $action,
                'prompt_option'   => self::PREFIX . 'prompt_' . $slug,
                'prompt_asset'    => 'journalist_team/' . $slug . '.txt',
                'provider_option' => 'presshub_ai_' . $action . '_provider',
                'model_option'    => 'presshub_ai_' . $action . '_model',
                'switch_option'   => in_array( $slug, [ 'editor', 'researcher', 'investigator', 'writer' ], true ) ? '' : self::PREFIX . $slug . '_enabled',
                'specialist'      => ! in_array( $slug, [ 'editor', 'researcher', 'investigator', 'writer' ], true ),
            ];
        }
        return $roles;
    }

    /** Role definition by slug (empty array when unknown). */
    public static function role( string $role ): array {
        $roles = self::roles();
        return $roles[ $role ] ?? [];
    }

    /** Whether an optional role is switched on (core roles are always on). */
    public static function role_enabled( string $role ): bool {
        $def = self::role( $role );
        if ( empty( $def ) ) {
            return false;
        }
        if ( '' === (string) $def['switch_option'] ) {
            return true;
        }
        $getter = 'get_journalist_' . $role . '_enabled';
        return method_exists( 'PressHub_AI_Settings_Storage', $getter )
            ? PressHub_AI_Settings_Storage::$getter()
            : PressHub_AI_Settings_Storage::get_switch( (string) $def['switch_option'] );
    }

    /**
     * sha256 hashes of earlier shipped role prompt defaults (trimmed, LF line
     * endings). An unedited stored copy of one is upgraded to the current asset;
     * an edited prompt is kept (design principle 7.3).
     *
     * @var array<string,string[]>
     */
    const LEGACY_PROMPT_HASHES = [
        // #518: writer prompt as stored before 2.144.0 (WordPress
        // sanitize_textarea_field stripped the HTML tag names, and the raw
        // asset hash covers installs where the sanitizer did not run).
        'presshub_ai_journalist_team_prompt_writer' => [
            'b178266be0ffccf9cf87487c962772849deb0dcf9240af8f85ba9a037804d03d',
            '14611bec944ee98310fe4f656daa921d8269739b5b46b1958a2c2ae517b1fbe8',
        ],
        // #531 / #532: earlier fact_checker and legal_reviewer defaults so
        // unedited stored copies upgrade automatically.
        'presshub_ai_journalist_team_prompt_fact_checker' => [
            '63623aa3fdb32d378b047d20bea9b7a56041190845d26585a9666f538be0193a',
            '98a40fbef447944c8fc339c81f1de583c88cabd014472af37bbc6dc1bf12ee7e',
        ],
        'presshub_ai_journalist_team_prompt_legal_reviewer' => [
            'f893ecb9e3eef325977e46e65e7b22ef3fc122154b6777aafa1dc5efc12093b3',
            '32eea02507e5600bd79b37d66527c454e4671f5dbd09005779ba3763c99e526d',
            '43486c4ca68a75585c91f163db295e672b054b8fd0a311a2a4efb5255276b3bf',
        ],
    ];

    /** Whether a stored role prompt is an unedited earlier built-in default. */
    public static function is_legacy_journalist_prompt( string $option, string $prompt ): bool {
        $hashes = self::LEGACY_PROMPT_HASHES[ $option ] ?? [];
        if ( empty( $hashes ) ) {
            return false;
        }
        $normalized = trim( str_replace( [ "\r\n", "\r" ], "\n", $prompt ) );
        return in_array( hash( 'sha256', $normalized ), $hashes, true );
    }

    /** Replace an unedited old role prompt default with its current asset and log it. */
    private static function upgrade_legacy_journalist_prompt( string $role, string $option, string $stored ): string {
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        $default = PressHub_AI_Prompt_Loader::get_journalist_prompt( $role );
        update_option( $option, $default );
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Saved journalist role prompt was an unedited older built-in default; upgraded to the current default.', [
                'option'       => $option,
                'role'         => $role,
                'stored_hash'  => md5( trim( str_replace( [ "\r\n", "\r" ], "\n", $stored ) ) ),
                'current_hash' => md5( trim( str_replace( [ "\r\n", "\r" ], "\n", $default ) ) ),
            ] );
        }
        $fresh = get_option( $option, $default );
        return is_string( $fresh ) && '' !== trim( $fresh ) ? $fresh : $default;
    }

    /** The role's active prompt: stored text when non-empty, else its asset default. */
    public static function role_prompt( string $role ): string {
        $def = self::role( $role );
        if ( empty( $def ) ) {
            return '';
        }
        $option = (string) $def['prompt_option'];
        $stored = get_option( $option, '' );
        if ( is_string( $stored ) && '' !== trim( $stored ) ) {
            if ( self::is_legacy_journalist_prompt( $option, $stored ) ) {
                try {
                    return self::upgrade_legacy_journalist_prompt( $role, $option, $stored );
                } catch ( \Throwable $e ) {
                    return $stored;
                }
            }
            return $stored;
        }
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        return PressHub_AI_Prompt_Loader::get_journalist_prompt( $role );
    }

    /** Seed the eight role prompts from their assets when never saved. */
    public static function seed_default_journalist_prompts( bool $force = false ): void {
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        foreach ( self::ROLE_SLUGS as $slug ) {
            $option  = self::PREFIX . 'prompt_' . $slug;
            $current = get_option( $option, null );
            if ( null === $current || $force ) {
                try {
                    $default = PressHub_AI_Prompt_Loader::get_journalist_prompt( $slug );
                } catch ( \Throwable $e ) {
                    continue;
                }
                update_option( $option, $default );
            } elseif ( is_string( $current ) && self::is_legacy_journalist_prompt( $option, $current ) ) {
                try {
                    self::upgrade_legacy_journalist_prompt( $slug, $option, $current );
                } catch ( \Throwable $e ) {
                    // Keep the stored prompt if the asset cannot be read.
                }
            }
        }
    }

    /**
     * Effective work limits (request overrides merged over settings, clamped).
     *
     * @param array $overrides Optional request limits.
     * @return array{max_drafting_rounds:int,max_calls:int,max_active_minutes:int}
     */
    public static function limits( array $overrides = [] ): array {
        // #476 S3: the retired team drafting-budget settings are gone; worker
        // role invocations use these safe internal defaults unless a caller
        // passes explicit overrides (the orchestrator has its own turn/cost limits).
        $rounds = $overrides['max_drafting_rounds'] ?? 2;
        $calls  = $overrides['max_calls'] ?? 30;
        $mins   = $overrides['max_active_minutes'] ?? 45;
        $max_questions = $overrides['max_human_questions'] ?? PressHub_AI_Settings_Storage::get_journalist_max_human_questions();
        $wait_min      = $overrides['human_answer_wait_min'] ?? PressHub_AI_Settings_Storage::get_journalist_human_answer_wait_min();
        return [
            'max_drafting_rounds' => PressHub_AI_Settings_Storage::sanitize_journalist_max_drafting_rounds( $rounds ),
            'max_calls'           => PressHub_AI_Settings_Storage::sanitize_journalist_max_calls( $calls ),
            'max_active_minutes'  => PressHub_AI_Settings_Storage::sanitize_journalist_max_active_minutes( $mins ),
            'max_human_questions' => PressHub_AI_Settings_Storage::sanitize_journalist_max_human_questions( $max_questions ),
            'human_answer_wait_min' => PressHub_AI_Settings_Storage::sanitize_journalist_human_answer_wait_min( $wait_min ),
        ];
    }

    // ------------------------------------------------------------------
    // Hooks and Preview.
    // ------------------------------------------------------------------

    public static function register_hooks(): void {
        if ( ! function_exists( 'add_action' ) ) {
            return;
        }
        add_action( 'admin_post_' . self::PREVIEW_ACTION, [ __CLASS__, 'handle_preview' ] );
        // Preview record retention rides the existing daily prune cron; no new
        // scheduled entry point and no preview ever runs from a schedule.
        add_action( 'presshub_ai_prune_memory_entries', [ __CLASS__, 'prune_previews' ], 30 );
    }

    /** Preview handler: security code, Daily Briefing permission, audit, store, redirect. */
    public static function handle_preview(): void {
        check_admin_referer( self::PREVIEW_NONCE );
        if ( ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            wp_die( esc_html__( 'You do not have permission to run the AI journalist team preview.', 'presshub-ai-editor' ) );
        }
        $output = PressHub_AI_Journalist_Pipeline::run( PressHub_AI_Journalist_Research_Profile::sample_work_request() );
        $user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $id     = self::store_preview( $output, $user_id );
        if ( class_exists( 'PressHub_AI_Journalist_History' ) ) {
            PressHub_AI_Journalist_History::record_preview( $output, $user_id, [ 'date' => gmdate( 'Y-m-d' ), 'topic_key' => 'preview', 'work_key' => 'preview:' . $id ] );
        }
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log(
                'journalist_team_preview_run',
                'journalist_team_preview',
                $id,
                [
                    'status'                 => (string) ( $output['status'] ?? 'failed' ),
                    'reason'                 => (string) ( $output['reason'] ?? '' ),
                    'calls'                  => (int) ( $output['calls'] ?? 0 ),
                    'generation_record_ids'  => array_map( 'intval', (array) ( $output['generation_record_ids'] ?? [] ) ),
                ]
            );
        }
        $url = function_exists( 'add_query_arg' )
            ? add_query_arg( [ 'page' => 'presshub-ai-briefing-hub', 'journalist_preview' => rawurlencode( (string) $id ) ], admin_url( 'admin.php' ) )
            : admin_url( 'admin.php?page=presshub-ai-briefing-hub&journalist_preview=' . rawurlencode( (string) $id ) );
        if ( function_exists( 'wp_safe_redirect' ) ) {
            wp_safe_redirect( $url );
            exit;
        }
    }

    /** Store one preview result in runtime state (option), pruning old rows first. */
    public static function store_preview( array $output, int $user_id = 0 ): string {
        self::prune_previews();
        $records = self::previews();
        $id      = 'p' . substr( md5( wp_json_encode( $output ) . '|' . microtime( true ) . '|' . wp_rand( 1, 999999 ) ), 0, 12 );
        $records[ $id ] = [
            'id'         => $id,
            'created_at' => self::now(),
            'user_id'    => max( 0, $user_id ),
            'output'     => $output,
        ];
        // Keep the newest records, at most PREVIEW_MAX.
        uasort( $records, static function ( $a, $b ) {
            return ( (int) ( $b['created_at'] ?? 0 ) ) <=> ( (int) ( $a['created_at'] ?? 0 ) );
        } );
        if ( count( $records ) > self::PREVIEW_MAX ) {
            $records = array_slice( $records, 0, self::PREVIEW_MAX, true );
        }
        update_option( self::PREVIEW_OPTION, $records, false );
        return $id;
    }

    /**
     * Stored preview records, newest first (no prompt/secret data beyond the
     * preview output). Expired records are pruned on read.
     *
     * @return array<string,array>
     */
    public static function previews(): array {
        self::prune_previews();
        $raw = get_option( self::PREVIEW_OPTION, [] );
        if ( ! is_array( $raw ) ) {
            return [];
        }
        uasort( $raw, static function ( $a, $b ) {
            return ( (int) ( $b['created_at'] ?? 0 ) ) <=> ( (int) ( $a['created_at'] ?? 0 ) );
        } );
        return $raw;
    }

    /** Remove preview records older than the 7-day retention. */
    public static function prune_previews(): int {
        $raw = get_option( self::PREVIEW_OPTION, [] );
        if ( ! is_array( $raw ) || empty( $raw ) ) {
            return 0;
        }
        $cutoff  = self::now() - self::PREVIEW_RETENTION_DAYS * 86400;
        $removed = 0;
        foreach ( $raw as $id => $record ) {
            if ( (int) ( $record['created_at'] ?? 0 ) < $cutoff ) {
                unset( $raw[ $id ] );
                $removed++;
            }
        }
        if ( $removed > 0 ) {
            if ( empty( $raw ) ) {
                delete_option( self::PREVIEW_OPTION );
            } else {
                update_option( self::PREVIEW_OPTION, $raw, false );
            }
        }
        return $removed;
    }

    /**
     * The Preview box on the Daily Briefing Hub: explicit action on sample
     * evidence, showing the latest draft, role contributions, record links and
     * cuts. Only users with the Daily Briefing permission see it.
     *
     * @return string HTML (empty without permission).
     */
    public static function render_preview_box(): string {
        if ( ! function_exists( 'current_user_can' ) || ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            return '';
        }
        $previews = self::previews();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display selection.
        $requested = isset( $_GET['journalist_preview'] ) && is_scalar( $_GET['journalist_preview'] ) ? sanitize_key( (string) $_GET['journalist_preview'] ) : '';
        $current   = ( '' !== $requested && isset( $previews[ $requested ] ) ) ? $previews[ $requested ] : ( reset( $previews ) ?: null );

        $html  = '<div id="presshub-journalist-team-preview" class="postbox presshub-card">';
        $html .= '<h2>' . esc_html__( 'AI journalist team preview', 'presshub-ai-editor' ) . '</h2>';
        $html .= '<p class="description">' . esc_html__( 'Runs the AI journalist team on a sample work request. It creates or changes no post, sends no email and makes no approval token; it never runs on a schedule.', 'presshub-ai-editor' ) . '</p>';
        $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr( self::PREVIEW_ACTION ) . '" />';
        $html .= function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::PREVIEW_NONCE, '_wpnonce', true, false ) : '';
        $html .= '<p><button type="submit" class="button button-primary">' . esc_html__( 'Run preview', 'presshub-ai-editor' ) . '</button></p>';
        $html .= '</form>';

        if ( is_array( $current ) ) {
            $output = (array) ( $current['output'] ?? [] );
            $status = (string) ( $output['status'] ?? 'failed' );
            $html  .= '<hr /><h3>' . esc_html__( 'Latest preview', 'presshub-ai-editor' ) . '</h3>';
            $html  .= '<p><strong>' . esc_html__( 'Status:', 'presshub-ai-editor' ) . '</strong> ' . esc_html( $status );
            if ( ! empty( $output['reason'] ) ) {
                $html .= ' — ' . esc_html( (string) $output['reason'] );
            }
            $html .= '</p>';
            if ( is_array( $output['draft'] ?? null ) ) {
                $draft = $output['draft'];
                $html .= '<h4>' . esc_html__( 'Draft', 'presshub-ai-editor' ) . '</h4>';
                $html .= '<div class="presshub-journalist-preview-draft">' . wp_kses_post( (string) ( $draft['full_html'] ?? '' ) ) . '</div>';
            }
            $contributions = (array) ( $output['contributions'] ?? [] );
            if ( $contributions ) {
                $html .= '<h4>' . esc_html__( 'Role contributions', 'presshub-ai-editor' ) . '</h4><ol>';
                foreach ( $contributions as $c ) {
                    $role  = (string) ( $c['role_slug'] ?? '' );
                    $label = (string) ( $c['role'] ?? $role );
                    $html .= '<li><strong>' . esc_html( $label ) . '</strong> — ' . esc_html( (string) ( $c['stage'] ?? '' ) ) . ': ' . esc_html( (string) ( $c['summary'] ?? '' ) ) . '</li>';
                }
                $html .= '</ol>';
            }
            $records = array_map( 'intval', (array) ( $output['generation_record_ids'] ?? [] ) );
            if ( $records ) {
                $html .= '<h4>' . esc_html__( 'Generation records', 'presshub-ai-editor' ) . '</h4><p>';
                $links = [];
                foreach ( $records as $rid ) {
                    $url = function_exists( 'add_query_arg' )
                        ? add_query_arg( [ 'page' => 'presshub-ai-generation-records', 'record_id' => $rid ], admin_url( 'admin.php' ) )
                        : admin_url( 'admin.php?page=presshub-ai-generation-records&record_id=' . $rid );
                    $links[] = '<a href="' . esc_url( $url ) . '">#' . (int) $rid . '</a>';
                }
                $html .= implode( ', ', $links ) . '</p>';
            }
            $cuts = (array) ( $output['cuts'] ?? [] );
            if ( $cuts ) {
                $html .= '<h4>' . esc_html__( 'Cuts recorded', 'presshub-ai-editor' ) . '</h4><ul>';
                foreach ( $cuts as $role => $items ) {
                    $lines = class_exists( 'PressHub_AI_Knowledge_Cuts' ) ? PressHub_AI_Knowledge_Cuts::describe( (array) $items ) : [];
                    $html .= '<li><strong>' . esc_html( (string) $role ) . '</strong>: ' . esc_html( implode( '; ', $lines ) ) . '</li>';
                }
                $html .= '</ul>';
            }
        }
        $html .= '</div>';
        return $html;
    }
}
