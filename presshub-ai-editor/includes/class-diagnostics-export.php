<?php
/**
 * Export logs & diagnostics for a chosen time period (#456).
 *
 * One card on PressHub -> Usage & logs lets an editor with the manage
 * capability choose From/To (site timezone, minute precision), an optional
 * Post ID and an optional Research date, tick the logs and WordPress /
 * PressHub information to include, and download one streamed JSON file.
 *
 * Security: manage capability (+ edit_post for a Post ID), POST nonce,
 * allowlisted fields, deep removal of secret-like keys and
 * PressHub_AI_Secret_Masker on every value; no temporary files in public
 * folders; every export/refusal is written to the audit log.
 *
 * @package presshub-ai-editor
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Diagnostics_Export {

    const ACTION       = 'presshub_ai_export_diagnostics';
    const NONCE_ACTION = 'presshub_ai_export_diagnostics';
    const FORMAT       = 'presshub-export';
    const FORMAT_VER   = 1;
    const BATCH_SIZE   = 200;
    const LAST_PREFIX  = 'presshub_ai_export_last_';
    /**
     * Internal safety cap on the app_log `unparsed_samples` list (metadata is not
     * covered by the streaming size check). Not a settings knob: it only bounds a
     * diagnostic sample; the full orphan count stays in the part notes.
     */
    const UNPARSED_SAMPLE_LIMIT = 50;

    /** Log-like parts whose identical repeated rows are collapsed when the setting is on (#601 S2). */
    const REPEAT_COLLAPSE_PARTS = [ 'app_log', 'wp_debug_log', 'audit_log' ];

    /** Option prefixes snapshotted by the pipeline_state part (#601 S2). */
    const PIPELINE_LOCK_PREFIXES = [
        'presshub_ai_research_articles_lock',
        'presshub_ai_journalist_team_lock_',
        'presshub_ai_dossier_lock_',
        'presshub_ai_approval_mailbox_poll_lock',
    ];
    const PIPELINE_BREAKER_PREFIX = 'presshub_ai_ra_sf_';

    const PARTS = [
        'app_log',
        'token_log',
        'audit_log',
        'generation_records',
        'qa_reviews',
        'wp_debug_log',
        'prompt_templates',
        'settings',
        'environment',
        'cron',
        'pipeline_state',
        'social_state',
        'post_details',
        'research_tool_results',
        'research_approval_rounds',
        'research_comment_reports',
        'journalist_history',
        'journalist_questions',
        'research_costs',
    ];

    /** The six Research Orchestrator / research-article debugging parts (#513). */
    const RESEARCH_PARTS = [
        'research_tool_results',
        'research_approval_rounds',
        'research_comment_reports',
        'journalist_history',
        'journalist_questions',
        'research_costs',
    ];

    const DEFAULT_PARTS = [
        'app_log'          => true,
        'token_log'        => true,
        'audit_log'        => true,
        'generation_records' => true,
        'qa_reviews'       => true,
        'wp_debug_log'     => false,
        'prompt_templates' => true,
        'settings'         => true,
        'environment'      => true,
        'cron'             => true,
        'pipeline_state'   => true,
        'social_state'     => true,
        'post_details'     => true,
        'research_tool_results'    => true,
        'research_approval_rounds' => true,
        'research_comment_reports' => true,
        'journalist_history'       => true,
        'journalist_questions'     => true,
        'research_costs'           => true,
    ];

    const PART_LIST_KEY = [
        'app_log'            => 'entries',
        'token_log'          => 'rows',
        'audit_log'          => 'rows',
        'generation_records' => 'records',
        'qa_reviews'         => 'rows',
        'wp_debug_log'       => 'lines',
        'prompt_templates'   => 'prompts',
        'settings'           => 'options',
        'environment'        => 'items',
        'cron'               => 'events',
        'pipeline_state'     => 'items',
        'social_state'       => 'items',
        'post_details'       => 'posts',
        'research_tool_results'    => 'items',
        'research_approval_rounds' => 'items',
        'research_comment_reports' => 'items',
        'journalist_history'       => 'rows',
        'journalist_questions'     => 'rows',
        'research_costs'           => 'items',
        'research_day'       => 'items',
    ];

    /** Shared preset map for the browser card and the export pull API (#513). */
    const PULL_PRESETS = [
        'minimal'  => [ 'app_log', 'token_log', 'audit_log', 'journalist_questions', 'research_costs' ],
        'standard' => [ 'app_log', 'token_log', 'audit_log', 'journalist_questions', 'research_costs', 'generation_records', 'qa_reviews', 'post_details', 'settings', 'environment', 'pipeline_state', 'research_tool_results', 'research_approval_rounds', 'research_comment_reports', 'journalist_history' ],
    ];

    const PULL_ALLOWED_KEYS = [
        'preset', 'parts', 'from', 'to', 'research_date', 'include_content',
        'post_ids', 'include_posts_in_range', 'post_types', 'meta_keys', 'max_mb',
    ];

    /** Test seams (reset after tests). */
    private static ?int $max_bytes_override = null;
    private static ?string $debug_log_override = null;
    private static $table_exists_override = null;
    private static $emit_override = null;
    private static $pipeline_options_override = null;

    public static function register_hooks(): void {
        if ( function_exists( 'add_action' ) ) {
            add_action( 'admin_post_' . self::ACTION, [ __CLASS__, 'handle_export' ] );
        }
    }

    public static function set_max_bytes_override( ?int $bytes ): void {
        self::$max_bytes_override = $bytes;
    }

    public static function set_debug_log_path_override( ?string $path ): void {
        self::$debug_log_override = $path;
    }

    public static function set_table_exists_override( ?callable $resolver ): void {
        self::$table_exists_override = $resolver;
    }

    public static function set_emit_override( ?callable $emit ): void {
        self::$emit_override = $emit;
    }

    /** Test seam: return raw wp_options rows (option_name/option_value) for pipeline_state. */
    public static function set_pipeline_options_override( ?callable $resolver ): void {
        self::$pipeline_options_override = $resolver;
    }

    public static function reset_test_seams(): void {
        self::$max_bytes_override        = null;
        self::$debug_log_override        = null;
        self::$table_exists_override     = null;
        self::$emit_override             = null;
        self::$pipeline_options_override = null;
    }

    /** Shared export id generator (#513); the CLI validates ^[a-z0-9-]+$. */
    public static function new_export_id(): string {
        $rand = function_exists( 'random_bytes' ) ? bin2hex( random_bytes( 5 ) ) : strtolower( (string) wp_generate_password( 10, false ) );
        return 'exp-' . gmdate( 'Ymd-His' ) . '-' . substr( $rand, 0, 10 );
    }

    /** Shared preflight summary for both paths (#513). */
    public static function preflight_summary( array $req, array $plan ): array {
        $ordered = [];
        foreach ( self::PARTS as $part ) {
            if ( ! empty( $req['parts'][ $part ] ) ) {
                $ordered[] = $part;
            }
        }
        if ( ! empty( $req['parts']['research_day'] ) ) {
            $ordered[] = 'research_day';
        }
        $estimated_cuts = [];
        foreach ( (array) ( $plan['warnings'] ?? [] ) as $warning ) {
            if ( is_array( $warning ) && 'size_warning' === ( $warning['code'] ?? '' ) ) {
                $estimated_cuts[] = $warning;
            }
        }
        return [
            'export_id'          => (string) ( $req['export_id'] ?? '' ),
            'via'                => (string) ( $req['via'] ?? '' ),
            'preset'             => (string) ( $req['preset'] ?? '' ),
            'include_content'    => ! empty( $req['include_content'] ),
            'from_utc'           => (string) ( $req['from_utc'] ?? '' ),
            'to_utc'             => (string) ( $req['to_utc'] ?? '' ),
            'from_local'         => (string) ( $req['from_local'] ?? '' ),
            'to_local'           => (string) ( $req['to_local'] ?? '' ),
            'parts'              => $ordered,
            'counts'             => (array) ( $plan['counts'] ?? [] ),
            'part_status'        => (array) ( $plan['part_status'] ?? [] ),
            'availability'       => (array) ( $plan['availability'] ?? [] ),
            'problems'           => (array) ( $plan['problems'] ?? [] ),
            'warnings'           => (array) ( $plan['warnings'] ?? [] ),
            'estimated_cuts'     => $estimated_cuts,
            'downloadable_parts' => (array) ( $plan['downloadable_parts'] ?? [] ),
            'needs_confirmation' => ! empty( $plan['needs_confirmation'] ),
            'limits'             => [
                'max_span_days'       => (int) ( $req['max_span_days'] ?? 0 ),
                'max_size_mb'         => (int) ( $req['max_size_mb'] ?? 0 ),
                'max_bytes'           => (int) ( $req['max_bytes'] ?? 0 ),
                'rate_limit_per_hour' => class_exists( 'PressHub_AI_Settings_Storage' ) && method_exists( 'PressHub_AI_Settings_Storage', 'get_export_pull_rate_limit_per_hour' )
                    ? PressHub_AI_Settings_Storage::get_export_pull_rate_limit_per_hour()
                    : 20,
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Card on PressHub -> Usage & logs.
    // ------------------------------------------------------------------

    /** Shared preset part set (#513): minimal, standard, full or [] for custom. */
    public static function preset_parts( string $preset ): array {
        if ( 'minimal' === $preset || 'standard' === $preset ) {
            return self::PULL_PRESETS[ $preset ];
        }
        if ( 'full' === $preset ) {
            return array_merge( self::PARTS, [ 'research_day' ] );
        }
        return [];
    }

    public static function render_card(): void {
        self::render_last_export_notice();
        $from_default = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d\TH:i', time() - ( defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 ) ) : gmdate( 'Y-m-d\TH:i', time() - ( defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 ) );
        $to_default   = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d\TH:i', time() ) : gmdate( 'Y-m-d\TH:i', time() );
        $timezone     = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : ( function_exists( 'wp_timezone' ) ? wp_timezone()->getName() : 'UTC' );
        $max_span     = PressHub_AI_Settings_Storage::get_log_export_max_span_days();
        $max_size     = PressHub_AI_Settings_Storage::get_log_export_max_size_mb();
        $settings_url = class_exists( 'PressHub_Settings_Sections' ) && method_exists( 'PressHub_Settings_Sections', 'url' )
            ? PressHub_Settings_Sections::url( 'site-system' )
            : admin_url( 'admin.php?page=presshub-ai&section=site-system' );
        $settings_url .= '#logging-retention';
        $connections_url = class_exists( 'PressHub_Settings_Sections' ) && method_exists( 'PressHub_Settings_Sections', 'url' )
            ? PressHub_Settings_Sections::url( 'connections', 'automation-worker' )
            : admin_url( 'admin.php?page=presshub-ai&section=connections#automation-worker' );
        $logs  = [ 'app_log', 'token_log', 'audit_log', 'generation_records', 'qa_reviews' ];
        $infos = [ 'prompt_templates', 'settings', 'environment', 'cron', 'pipeline_state', 'social_state', 'wp_debug_log', 'post_details' ];
        $research = self::RESEARCH_PARTS;
        $labels = self::part_labels();
        $part_preset_map = [];
        foreach ( [ 'minimal', 'standard', 'full' ] as $preset_key ) {
            foreach ( self::preset_parts( $preset_key ) as $part_key ) {
                $part_preset_map[ $part_key ][] = $preset_key;
            }
        }
        ?>
        <div class="presshub-token-dashboard presshub-diagnostics-export" id="presshub-export-logs">
            <h2><?php echo esc_html__( 'Export logs & diagnostics', 'presshub-ai-editor' ); ?></h2>
            <p><?php echo esc_html__( 'Download one JSON file for a chosen time period: logs, every AI call with its exact prompt and reply, prompt templates and their history, QA publish-gate reviews, settings without keys, environment, cron, social queue state and a chosen post’s final text/history. API keys, passwords and tokens are never exported.', 'presshub-ai-editor' ); ?></p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="presshub-export-form">
                <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
                <input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) ); ?>" />

                <div class="ph-display-flex ph-gap-12px ph-flex-wrap-wrap ph-align-items-flex-end ph-margin-bottom-12px">
                    <div>
                        <label for="presshub-export-preset"><strong><?php echo esc_html__( 'Preset', 'presshub-ai-editor' ); ?></strong></label><br />
                        <select id="presshub-export-preset" name="preset">
                            <option value="minimal" selected="selected"><?php echo esc_html__( 'Minimal (logs, audit, questions, research costs)', 'presshub-ai-editor' ); ?></option>
                            <option value="standard"><?php echo esc_html__( 'Standard (logs, prompts metadata, research debugging parts)', 'presshub-ai-editor' ); ?></option>
                            <option value="full"><?php echo esc_html__( 'Full (everything, with prompt and response text)', 'presshub-ai-editor' ); ?></option>
                            <option value="custom"><?php echo esc_html__( 'Custom (choose the parts below)', 'presshub-ai-editor' ); ?></option>
                        </select>
                    </div>
                    <div>
                        <label for="presshub-export-from"><strong><?php echo esc_html__( 'From', 'presshub-ai-editor' ); ?></strong></label><br />
                        <input type="datetime-local" id="presshub-export-from" name="from_local" value="<?php echo esc_attr( $from_default ); ?>" required="required" />
                    </div>
                    <div>
                        <label for="presshub-export-to"><strong><?php echo esc_html__( 'To', 'presshub-ai-editor' ); ?></strong></label><br />
                        <input type="datetime-local" id="presshub-export-to" name="to_local" value="<?php echo esc_attr( $to_default ); ?>" required="required" />
                    </div>
                    <div>
                        <label for="presshub-export-post"><strong><?php echo esc_html__( 'Post ID(s) (optional, comma-separated)', 'presshub-ai-editor' ); ?></strong></label><br />
                        <input type="text" id="presshub-export-post" name="post_id" value="" />
                    </div>
                    <div>
                        <label for="presshub-export-research-date"><strong><?php echo esc_html__( 'Research date (optional, whole day)', 'presshub-ai-editor' ); ?></strong></label><br />
                        <input type="date" id="presshub-export-research-date" name="research_date" value="" />
                    </div>
                    <div>
                        <label for="presshub-export-max-mb"><strong><?php echo esc_html__( 'Max size (MB, optional)', 'presshub-ai-editor' ); ?></strong></label><br />
                        <input type="number" id="presshub-export-max-mb" name="max_mb" min="1" max="<?php echo esc_attr( (string) $max_size ); ?>" step="1" placeholder="<?php echo esc_attr( (string) $max_size ); ?>" />
                    </div>
                </div>
                <p class="ph-margin-top-10px">
                    <label for="presshub-export-include-content"><strong><?php echo esc_html__( 'Include prompt and response text', 'presshub-ai-editor' ); ?></strong></label>
                    <select id="presshub-export-include-content" name="include_content">
                        <option value="" selected="selected"><?php echo esc_html__( 'Preset default (off in Minimal and Standard, on in Full)', 'presshub-ai-editor' ); ?></option>
                        <option value="1"><?php echo esc_html__( 'Yes', 'presshub-ai-editor' ); ?></option>
                        <option value="0"><?php echo esc_html__( 'No', 'presshub-ai-editor' ); ?></option>
                    </select>
                    <span class="description"><?php echo esc_html__( 'Preset default keeps generation records metadata-only in Minimal and Standard and includes prompts and responses in Full; Yes/No overrides the preset.', 'presshub-ai-editor' ); ?></span>
                </p>
                <fieldset class="ph-margin-top-10px">
                    <legend><strong><?php echo esc_html__( 'Post range (optional)', 'presshub-ai-editor' ); ?></strong></legend>
                    <input type="hidden" name="include_posts_in_range" value="0" />
                    <label for="presshub-export-posts-in-range">
                        <input type="checkbox" id="presshub-export-posts-in-range" name="include_posts_in_range" value="1" />
                        <?php echo esc_html__( 'Include posts whose date or last change is inside the period', 'presshub-ai-editor' ); ?>
                    </label>
                    <span class="ph-margin-left-12px"><?php echo esc_html__( 'Post types:', 'presshub-ai-editor' ); ?></span>
                    <?php
                    $public_types = function_exists( 'get_post_types' ) ? (array) get_post_types( [ 'public' => true ], 'names' ) : [ 'post' ];
                    $public_types = array_values( array_filter( $public_types, static function ( $pt ) { return ! in_array( (string) $pt, [ 'attachment', 'revision' ], true ); } ) );
                    if ( empty( $public_types ) ) { $public_types = [ 'post' ]; }
                    foreach ( $public_types as $pt ) : ?>
                        <label for="presshub-export-post-type-<?php echo esc_attr( (string) $pt ); ?>" class="ph-margin-left-8px">
                            <input type="checkbox" id="presshub-export-post-type-<?php echo esc_attr( (string) $pt ); ?>" name="post_types[]" value="<?php echo esc_attr( (string) $pt ); ?>" <?php echo 'post' === $pt ? 'checked="checked"' : ''; ?> />
                            <?php echo esc_html( (string) $pt ); ?>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <p class="description"><?php echo esc_html( sprintf( /* translators: %s: timezone name. */ __( 'Times are in the site timezone (%s). A Research date covers that whole day (00:00–23:59:59) and pulls the day’s complete research run.', 'presshub-ai-editor' ), $timezone ) ); ?></p>

                <fieldset class="ph-margin-top-10px">
                    <legend><strong><?php echo esc_html__( 'Logs', 'presshub-ai-editor' ); ?></strong></legend>
                    <?php foreach ( $logs as $part ) : ?>
                        <input type="hidden" name="parts[<?php echo esc_attr( $part ); ?>]" value="0" />
                        <label for="presshub-export-part-<?php echo esc_attr( $part ); ?>" class="ph-margin-right-12px">
                            <input type="checkbox" id="presshub-export-part-<?php echo esc_attr( $part ); ?>" name="parts[<?php echo esc_attr( $part ); ?>]" data-presets="<?php echo esc_attr( implode( ' ', $part_preset_map[ $part ] ?? [ 'full' ] ) ); ?>" value="1" <?php echo in_array( $part, self::preset_parts( 'minimal' ), true ) ? 'checked="checked"' : ''; ?> />
                            <?php echo esc_html( $labels[ $part ] ); ?>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <fieldset class="ph-margin-top-10px">
                    <legend><strong><?php echo esc_html__( 'WordPress & PressHub information', 'presshub-ai-editor' ); ?></strong></legend>
                    <?php foreach ( $infos as $part ) : ?>
                        <input type="hidden" name="parts[<?php echo esc_attr( $part ); ?>]" value="0" />
                        <label for="presshub-export-part-<?php echo esc_attr( $part ); ?>" class="ph-margin-right-12px">
                            <input type="checkbox" id="presshub-export-part-<?php echo esc_attr( $part ); ?>" name="parts[<?php echo esc_attr( $part ); ?>]" data-presets="<?php echo esc_attr( implode( ' ', $part_preset_map[ $part ] ?? [ 'full' ] ) ); ?>" value="1" <?php echo in_array( $part, self::preset_parts( 'minimal' ), true ) ? 'checked="checked"' : ''; ?> />
                            <?php echo esc_html( $labels[ $part ] ); ?>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <fieldset class="ph-margin-top-10px">
                    <legend><strong><?php echo esc_html__( 'Research Orchestrator & research articles', 'presshub-ai-editor' ); ?></strong></legend>
                    <?php foreach ( $research as $part ) : ?>
                        <input type="hidden" name="parts[<?php echo esc_attr( $part ); ?>]" value="0" />
                        <label for="presshub-export-part-<?php echo esc_attr( $part ); ?>" class="ph-margin-right-12px">
                            <input type="checkbox" id="presshub-export-part-<?php echo esc_attr( $part ); ?>" name="parts[<?php echo esc_attr( $part ); ?>]" data-presets="<?php echo esc_attr( implode( ' ', $part_preset_map[ $part ] ?? [ 'full' ] ) ); ?>" value="1" <?php echo in_array( $part, self::preset_parts( 'minimal' ), true ) ? 'checked="checked"' : ''; ?> />
                            <?php echo esc_html( $labels[ $part ] ); ?>
                        </label>
                    <?php endforeach; ?>
                </fieldset>

                <details class="ph-margin-top-10px">
                    <summary><?php echo esc_html__( 'Advanced: extra post meta keys', 'presshub-ai-editor' ); ?></summary>
                    <label for="presshub-export-meta-keys"><?php echo esc_html__( 'Extra post meta keys to include (comma or newline separated, maximum 50)', 'presshub-ai-editor' ); ?></label><br />
                    <textarea id="presshub-export-meta-keys" name="meta_keys" rows="2" cols="50" class="large-text code"></textarea>
                    <p class="description"><?php echo esc_html__( 'Must be in the PressHub allowlist or listed here; secret-like keys are still blocked and every value is still masked.', 'presshub-ai-editor' ); ?></p>
                </details>
                <p class="description ph-margin-top-10px">
                    <?php echo esc_html( sprintf( /* translators: 1: max span days, 2: max size MB. */ __( 'Limits: maximum %1$d days per export and %2$d MB per file. ', 'presshub-ai-editor' ), $max_span, $max_size ) ); ?>
                    <a href="<?php echo esc_url( $settings_url ); ?>"><?php echo esc_html__( 'Change export limits in Logging & retention', 'presshub-ai-editor' ); ?></a>
                </p>
                <p class="description">
                    <?php echo esc_html__( 'WordPress debug.log is off by default and only has lines when WP_DEBUG_LOG is enabled in wp-config.php. Exports may contain article text, prompts, editor usernames/IPs and settings values; API keys and passwords are never included.', 'presshub-ai-editor' ); ?>
                </p>
                <p class="description">
                    <?php echo esc_html__( 'Pulling exports on demand from the worker server uses a separate read-only export pull token. ', 'presshub-ai-editor' ); ?>
                    <a href="<?php echo esc_url( $connections_url ); ?>"><?php echo esc_html__( 'Change export pull token in Connections', 'presshub-ai-editor' ); ?></a>
                </p>
                <p><button type="submit" class="button button-primary" id="presshub-export-submit"><?php echo esc_html__( 'Export logs & diagnostics', 'presshub-ai-editor' ); ?></button></p>
            </form>
        </div>
        <?php
    }

    private static function part_labels(): array {
        return [
            'app_log'            => __( 'Application log', 'presshub-ai-editor' ),
            'token_log'          => __( 'AI call log (token)', 'presshub-ai-editor' ),
            'audit_log'          => __( 'Audit log', 'presshub-ai-editor' ),
            'generation_records' => __( 'Generation records (every AI call, prompts & replies)', 'presshub-ai-editor' ),
            'qa_reviews'         => __( 'QA publish-gate reviews', 'presshub-ai-editor' ),
            'wp_debug_log'       => __( 'WordPress debug.log (off by default)', 'presshub-ai-editor' ),
            'prompt_templates'   => __( 'Prompt templates & version history', 'presshub-ai-editor' ),
            'settings'           => __( 'Settings snapshot (no keys)', 'presshub-ai-editor' ),
            'environment'        => __( 'Environment & setup', 'presshub-ai-editor' ),
            'cron'               => __( 'Scheduled jobs (cron)', 'presshub-ai-editor' ),
            'pipeline_state'     => __( 'Pipeline state (research runs, locks, breakers, next cron)', 'presshub-ai-editor' ),
            'social_state'       => __( 'Social queue & worker state', 'presshub-ai-editor' ),
            'post_details'       => __( 'Selected post details (final text, meta, history)', 'presshub-ai-editor' ),
            'research_tool_results'    => __( 'Research Orchestrator stored tool results (full payloads)', 'presshub-ai-editor' ),
            'research_approval_rounds' => __( 'Research approval rounds, approval emails & answers', 'presshub-ai-editor' ),
            'research_comment_reports' => __( 'Approval round comment reports', 'presshub-ai-editor' ),
            'journalist_history'       => __( 'Journalist team history (drafts, QA, decisions)', 'presshub-ai-editor' ),
            'journalist_questions'     => __( 'Human questions & answers', 'presshub-ai-editor' ),
            'research_costs'           => __( 'Research Orchestrator costs & limits', 'presshub-ai-editor' ),
            'research_day'       => __( 'Whole day’s research run', 'presshub-ai-editor' ),
        ];
    }

    private static function render_last_export_notice(): void {
        $uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        if ( $uid <= 0 || ! function_exists( 'get_transient' ) ) {
            return;
        }
        $last = get_transient( self::LAST_PREFIX . $uid );
        if ( ! is_array( $last ) ) {
            return;
        }
        $status = (string) ( $last['status'] ?? '' );
        if ( '' === $status ) {
            return;
        }
        $class = 'complete' === $status ? 'notice-success' : 'notice-warning';
        $text  = sprintf(
            /* translators: 1: status, 2: bytes, 3: cuts, 4: problems. */
            __( 'Last export: %1$s (%2$d bytes, %3$d cuts, %4$d problems).', 'presshub-ai-editor' ),
            $status,
            (int) ( $last['bytes'] ?? 0 ),
            (int) ( $last['cuts_count'] ?? 0 ),
            (int) ( $last['problems_count'] ?? 0 )
        );
        echo '<div class="notice ' . esc_attr( $class ) . ' inline"><p>' . esc_html( $text ) . '</p></div>';
    }

    // ------------------------------------------------------------------
    // Request validation.
    // ------------------------------------------------------------------

    /**
     * Normalise one export request (#513). The entry point is explicit: the
     * pull controller passes 'pull' and the browser card passes 'browser'; both
     * share the same preset map, normaliser result, preflight and stream writer.
     *
     * @param array  $raw          Request fields (pull JSON body or browser form).
     * @param bool   $trusted_pull Internal explicit flag; never read from the body.
     * @param string $source       'pull' (API) or 'browser' (Usage & logs card).
     * @return array|WP_Error Normalized request or error.
     */
    public static function parse_request( array $raw, bool $trusted_pull = false, string $source = '' ) {
        if ( '' === $source ) {
            $source = $trusted_pull ? 'pull' : 'browser';
        }
        $source = strtolower( $source );
        if ( 'pull' === $source || 'api' === $source ) {
            return self::parse_pull_request( $raw, $trusted_pull );
        }
        if ( self::is_modern_browser_request( $raw ) ) {
            return self::parse_modern_browser_request( $raw, $trusted_pull );
        }
        return self::parse_legacy_browser_request( $raw );
    }

    /** Legacy Usage & logs card shape (no shared preset/form controls). */
    private static function parse_legacy_browser_request( array $raw ) {
        $tz      = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
        $tz_name = function_exists( 'wp_timezone_string' ) ? (string) wp_timezone_string() : $tz->getName();

        $from_raw      = sanitize_text_field( wp_unslash( (string) ( $raw['from_local'] ?? '' ) ) );
        $to_raw        = sanitize_text_field( wp_unslash( (string) ( $raw['to_local'] ?? '' ) ) );
        $research_date = sanitize_text_field( wp_unslash( (string) ( $raw['research_date'] ?? '' ) ) );
        $post_raw      = sanitize_text_field( wp_unslash( (string) ( $raw['post_id'] ?? '' ) ) );
        $post_id       = '' === $post_raw ? 0 : absint( $post_raw );

        $selected = [];
        $parts_in = isset( $raw['parts'] ) && is_array( $raw['parts'] ) ? $raw['parts'] : [];
        foreach ( self::PARTS as $part ) {
            $selected[ $part ] = ! empty( $parts_in[ $part ] ) && '0' !== (string) $parts_in[ $part ];
        }

        if ( '' !== $research_date ) {
            if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $research_date ) || ! checkdate( (int) substr( $research_date, 5, 2 ), (int) substr( $research_date, 8, 2 ), (int) substr( $research_date, 0, 4 ) ) ) {
                return new WP_Error( 'export_invalid_research_date', __( 'Choose a valid Research date (YYYY-MM-DD).', 'presshub-ai-editor' ) );
            }
            $from_dt = new DateTimeImmutable( $research_date . ' 00:00:00', $tz );
            $to_dt   = new DateTimeImmutable( $research_date . ' 23:59:59', $tz );
            $selected['generation_records'] = true;
            $selected['post_details']       = true;
            $selected['qa_reviews']         = true;
            $selected['research_day']       = true;
            foreach ( self::RESEARCH_PARTS as $rpart ) {
                $selected[ $rpart ] = true;
            }
        } else {
            $from_dt = self::parse_local_datetime( $from_raw, $tz, false );
            if ( null === $from_dt ) {
                return new WP_Error( 'export_invalid_date', __( 'Choose a valid From date and time.', 'presshub-ai-editor' ) );
            }
            $to_dt = self::parse_local_datetime( $to_raw, $tz, false );
            if ( null === $to_dt ) {
                return new WP_Error( 'export_invalid_date', __( 'Choose a valid To date and time.', 'presshub-ai-editor' ) );
            }
        }

        $from_ts = $from_dt->getTimestamp();
        $to_ts   = $to_dt->getTimestamp();
        if ( $to_ts < $from_ts ) {
            return new WP_Error( 'export_invalid_range', __( 'The To time must be after the From time.', 'presshub-ai-editor' ) );
        }

        $max_span_days = PressHub_AI_Settings_Storage::get_log_export_max_span_days();
        if ( ( $to_ts - $from_ts ) > ( $max_span_days * ( defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 ) ) ) {
            return new WP_Error(
                'export_span_too_wide',
                sprintf( /* translators: %d: maximum days. */ __( 'That time range is wider than the %d-day export limit. Narrow From/To or change the limit in Settings → Site & system → Logging & retention.', 'presshub-ai-editor' ), $max_span_days )
            );
        }

        if ( empty( array_filter( $selected ) ) ) {
            return new WP_Error( 'export_no_parts', __( 'Choose at least one part to export.', 'presshub-ai-editor' ) );
        }

        if ( $post_id > 0 ) {
            $post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
            if ( null === $post ) {
                return new WP_Error( 'export_post_not_found', __( 'That post ID does not exist.', 'presshub-ai-editor' ) );
            }
            if ( function_exists( 'current_user_can' ) && ! current_user_can( 'edit_post', $post_id ) ) {
                return new WP_Error( 'export_post_forbidden', __( 'You cannot edit that post, so it cannot be exported.', 'presshub-ai-editor' ) );
            }
            if ( '' !== $research_date ) {
                $post_date = (string) get_post_meta( $post_id, '_presshub_research_article_date', true );
                $day_posts = self::research_day_post_ids( $research_date );
                if ( $post_date !== $research_date && ! in_array( $post_id, $day_posts, true ) ) {
                    return new WP_Error( 'export_post_not_in_research_day', __( 'That post is not part of the chosen Research date’s run. Clear one of the two fields.', 'presshub-ai-editor' ) );
                }
            }
        }

        $max_size_mb = PressHub_AI_Settings_Storage::get_log_export_max_size_mb();
        $max_bytes   = null !== self::$max_bytes_override ? max( 1, (int) self::$max_bytes_override ) : max( 1, $max_size_mb * 1024 * 1024 );

        $from_local = '' !== $research_date ? $research_date . ' 00:00' : $from_dt->format( 'Y-m-d H:i' );
        $to_local   = '' !== $research_date ? $research_date . ' 23:59:59' : $to_dt->format( 'Y-m-d H:i' );

        return [
            'from_ts'                => $from_ts,
            'to_ts'                  => $to_ts,
            'from_local'             => $from_local,
            'to_local'               => $to_local,
            'from_local_sql'         => $from_dt->format( 'Y-m-d H:i:s' ),
            'to_local_sql'           => $to_dt->format( 'Y-m-d H:i:s' ),
            'from_utc'               => gmdate( 'Y-m-d H:i:s', $from_ts ),
            'to_utc'                 => gmdate( 'Y-m-d H:i:s', $to_ts ),
            'timezone'               => $tz_name,
            'parts'                  => $selected,
            'post_id'                => $post_id,
            'post_ids'               => $post_id > 0 ? [ $post_id ] : [],
            'research_date'          => $research_date,
            'confirm'                => ! empty( $raw['confirm'] ),
            'max_span_days'          => $max_span_days,
            'max_size_mb'            => $max_size_mb,
            'max_bytes'              => $max_bytes,
            'include_content'        => true,
            'preset'                 => 'custom',
            'via'                    => 'browser',
            'export_id'              => '',
            'include_posts_in_range' => false,
            'post_type_list'         => [ 'post' ],
            'meta_keys'              => [],
        ];
    }

    /** Whether a browser card request uses the shared preset/form controls (#513). */
    private static function is_modern_browser_request( array $raw ): bool {
        foreach ( [ 'preset', 'include_content', 'include_posts_in_range', 'post_types', 'meta_keys', 'max_mb', 'post_ids' ] as $key ) {
            if ( array_key_exists( $key, $raw ) ) {
                return true;
            }
        }
        return false;
    }

    private static function form_bool( $value ): bool {
        if ( is_bool( $value ) ) {
            return $value;
        }
        if ( is_array( $value ) ) {
            return ! empty( $value );
        }
        $value = strtolower( trim( (string) $value ) );
        return ! in_array( $value, [ '', '0', 'false', 'off', 'no' ], true );
    }

    /** Browser card form: normalise the same controls to the pull body and reuse one normaliser. */
    private static function parse_modern_browser_request( array $raw, bool $trusted_pull ) {
        $preset = array_key_exists( 'preset', $raw ) ? (string) $raw['preset'] : 'minimal';
        if ( ! in_array( $preset, [ 'minimal', 'standard', 'full', 'custom' ], true ) ) {
            return new WP_Error( 'export_invalid_request', __( 'Choose a valid export preset (minimal, standard, full or custom).', 'presshub-ai-editor' ) );
        }
        $pull = [ 'preset' => $preset ];
        $research_date_raw = array_key_exists( 'research_date', $raw ) ? trim( (string) wp_unslash( $raw['research_date'] ) ) : '';
        if ( '' !== $research_date_raw ) {
            $pull['research_date'] = sanitize_text_field( $research_date_raw );
        } else {
            $tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
            $from_local = trim( (string) wp_unslash( $raw['from_local'] ?? '' ) );
            $to_local   = trim( (string) wp_unslash( $raw['to_local'] ?? '' ) );
            $from_dt    = self::parse_local_datetime( $from_local, $tz, true );
            if ( null === $from_dt ) {
                return new WP_Error( 'export_invalid_date', __( 'Choose a valid From date and time.', 'presshub-ai-editor' ) );
            }
            $to_dt = self::parse_local_datetime( $to_local, $tz, true );
            if ( null === $to_dt ) {
                return new WP_Error( 'export_invalid_date', __( 'Choose a valid To date and time.', 'presshub-ai-editor' ) );
            }
            $pull['from'] = gmdate( 'Y-m-d\TH:i:s\Z', $from_dt->getTimestamp() );
            $pull['to']   = gmdate( 'Y-m-d\TH:i:s\Z', $to_dt->getTimestamp() );
        }
        if ( 'custom' === $preset ) {
            $parts_map = isset( $raw['parts'] ) && is_array( $raw['parts'] ) ? $raw['parts'] : [];
            $list      = [];
            foreach ( self::PARTS as $part ) {
                if ( ! empty( $parts_map[ $part ] ) && '0' !== (string) $parts_map[ $part ] ) {
                    $list[] = $part;
                }
            }
            if ( ! empty( $parts_map['research_day'] ) && '0' !== (string) $parts_map['research_day'] ) {
                $list[] = 'research_day';
            }
            $pull['parts'] = $list;
        }
        if ( array_key_exists( 'include_content', $raw ) && null !== $raw['include_content'] && '' !== (string) $raw['include_content'] ) {
            // Tri-state control: '' means "preset default" (omitted here so parse_pull_request uses the shared preset map).
            $pull['include_content'] = self::form_bool( $raw['include_content'] );
        }
        $post_ids = [];
        if ( array_key_exists( 'post_ids', $raw ) ) {
            $raw_ids = is_array( $raw['post_ids'] ) ? $raw['post_ids'] : preg_split( '/[\s,]+/', (string) $raw['post_ids'] );
            foreach ( (array) $raw_ids as $id ) {
                $id = trim( (string) $id );
                if ( '' === $id ) {
                    continue;
                }
                if ( ! ctype_digit( $id ) || (int) $id <= 0 ) {
                    return new WP_Error( 'export_invalid_request', __( 'post_ids must be a list of positive post IDs.', 'presshub-ai-editor' ) );
                }
                $post_ids[] = (int) $id;
            }
        } elseif ( array_key_exists( 'post_id', $raw ) ) {
            $raw_ids = preg_split( '/[\s,]+/', trim( (string) $raw['post_id'] ) );
            foreach ( (array) $raw_ids as $id ) {
                $id = trim( (string) $id );
                if ( '' === $id ) {
                    continue;
                }
                if ( ! ctype_digit( $id ) || (int) $id <= 0 ) {
                    return new WP_Error( 'export_invalid_request', __( 'post_id must be a positive post ID.', 'presshub-ai-editor' ) );
                }
                $post_ids[] = (int) $id;
            }
        }
        $pull['post_ids'] = array_values( array_unique( $post_ids ) );
        if ( array_key_exists( 'include_posts_in_range', $raw ) ) {
            $pull['include_posts_in_range'] = self::form_bool( $raw['include_posts_in_range'] );
        }
        if ( array_key_exists( 'post_types', $raw ) ) {
            $pts = is_array( $raw['post_types'] ) ? $raw['post_types'] : preg_split( '/[\s,]+/', (string) $raw['post_types'] );
            $clean = [];
            foreach ( (array) $pts as $pt ) {
                $pt = trim( (string) wp_unslash( $pt ) );
                if ( '' !== $pt ) {
                    $clean[] = sanitize_key( $pt );
                }
            }
            $pull['post_types'] = $clean;
        }
        if ( array_key_exists( 'meta_keys', $raw ) ) {
            $mks = is_array( $raw['meta_keys'] ) ? $raw['meta_keys'] : preg_split( '/[\r\n,]+/', (string) $raw['meta_keys'] );
            $clean_mk = [];
            foreach ( (array) $mks as $mk ) {
                $mk = trim( sanitize_text_field( (string) wp_unslash( $mk ) ) );
                if ( '' !== $mk ) {
                    $clean_mk[] = $mk;
                }
            }
            $pull['meta_keys'] = $clean_mk;
        }
        if ( array_key_exists( 'max_mb', $raw ) && '' !== trim( (string) $raw['max_mb'] ) ) {
            $max_raw = trim( (string) $raw['max_mb'] );
            if ( ! ctype_digit( $max_raw ) ) {
                return new WP_Error( 'export_invalid_request', __( 'max_mb must be a whole number of at least 1.', 'presshub-ai-editor' ) );
            }
            $pull['max_mb'] = (int) $max_raw;
        }
        $req = self::parse_pull_request( $pull, $trusted_pull );
        if ( is_wp_error( $req ) ) {
            return $req;
        }
        $req['via']      = 'browser';
        $req['preset']   = $preset;
        $req['confirm']  = ! empty( $raw['confirm'] );
        $req['export_id'] = '';
        return $req;
    }

    /** Strict pull-API request in, normalized builder request or WP_Error out. */
    private static function parse_pull_request( array $raw, bool $trusted_pull ) {
        foreach ( $raw as $key => $value ) {
            if ( ! is_string( $key ) || ! in_array( $key, self::PULL_ALLOWED_KEYS, true ) ) {
                return new WP_Error( 'export_invalid_request', __( 'Unknown export request field.', 'presshub-ai-editor' ) );
            }
        }

        $preset = 'minimal';
        if ( array_key_exists( 'preset', $raw ) ) {
            if ( ! is_string( $raw['preset'] ) || ! in_array( $raw['preset'], [ 'minimal', 'standard', 'full', 'custom' ], true ) ) {
                return new WP_Error( 'export_invalid_request', __( 'Choose a valid export preset (minimal, standard, full or custom).', 'presshub-ai-editor' ) );
            }
            $preset = $raw['preset'];
        }
        if ( array_key_exists( 'include_content', $raw ) && ! is_bool( $raw['include_content'] ) ) {
            return new WP_Error( 'export_invalid_request', __( 'include_content must be true or false.', 'presshub-ai-editor' ) );
        }
        if ( array_key_exists( 'include_posts_in_range', $raw ) && ! is_bool( $raw['include_posts_in_range'] ) ) {
            return new WP_Error( 'export_invalid_request', __( 'include_posts_in_range must be true or false.', 'presshub-ai-editor' ) );
        }

        $all_parts = array_merge( self::PARTS, [ 'research_day' ] );
        $parts     = [];
        if ( array_key_exists( 'parts', $raw ) ) {
            if ( 'custom' !== $preset ) {
                return new WP_Error( 'export_invalid_request', __( 'parts is only allowed with the custom preset.', 'presshub-ai-editor' ) );
            }
            if ( ! is_array( $raw['parts'] ) || [] === $raw['parts'] || ! self::is_list_array( $raw['parts'] ) ) {
                return new WP_Error( 'export_invalid_request', __( 'parts must be a non-empty list of part names.', 'presshub-ai-editor' ) );
            }
            foreach ( $raw['parts'] as $part ) {
                if ( ! is_string( $part ) || ! in_array( $part, $all_parts, true ) ) {
                    return new WP_Error( 'export_invalid_request', __( 'Unknown export part name.', 'presshub-ai-editor' ) );
                }
                $parts[ $part ] = true;
            }
        }
        if ( 'custom' === $preset ) {
            if ( empty( $parts ) ) {
                return new WP_Error( 'export_invalid_request', __( 'List at least one part for a custom export.', 'presshub-ai-editor' ) );
            }
        } else {
            foreach ( self::preset_parts( $preset ) as $part ) {
                $parts[ $part ] = true;
            }
        }

        $include_content = array_key_exists( 'include_content', $raw )
            ? (bool) $raw['include_content']
            : ( 'full' === $preset );

        $research_date = '';
        if ( array_key_exists( 'research_date', $raw ) ) {
            if ( ! is_string( $raw['research_date'] ) ) {
                return new WP_Error( 'export_invalid_request', __( 'research_date must be a YYYY-MM-DD string.', 'presshub-ai-editor' ) );
            }
            $research_date = trim( $raw['research_date'] );
            if ( '' !== $research_date && ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $research_date ) || ! checkdate( (int) substr( $research_date, 5, 2 ), (int) substr( $research_date, 8, 2 ), (int) substr( $research_date, 0, 4 ) ) ) ) {
                return new WP_Error( 'export_invalid_research_date', __( 'Choose a valid Research date (YYYY-MM-DD).', 'presshub-ai-editor' ) );
            }
        }

        $tz      = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
        $tz_name = function_exists( 'wp_timezone_string' ) ? (string) wp_timezone_string() : $tz->getName();

        if ( '' !== $research_date ) {
            $from_dt = new DateTimeImmutable( $research_date . ' 00:00:00', $tz );
            $to_dt   = new DateTimeImmutable( $research_date . ' 23:59:59', $tz );
            foreach ( array_merge( [ 'generation_records', 'post_details', 'qa_reviews', 'research_day' ], self::RESEARCH_PARTS ) as $forced ) {
                $parts[ $forced ] = true;
            }
        } else {
            foreach ( [ 'from', 'to' ] as $key ) {
                if ( ! array_key_exists( $key, $raw ) ) {
                    return new WP_Error( 'export_invalid_date', __( 'Choose a valid UTC From and To date and time.', 'presshub-ai-editor' ) );
                }
                if ( ! is_string( $raw[ $key ] ) ) {
                    return new WP_Error( 'export_invalid_request', __( 'from and to must be UTC ISO-8601 strings.', 'presshub-ai-editor' ) );
                }
            }
            $from_utc_dt = self::parse_utc_datetime( (string) $raw['from'] );
            if ( null === $from_utc_dt ) {
                return new WP_Error( 'export_invalid_date', __( 'Choose a valid UTC From date and time (YYYY-MM-DDTHH:MM:SSZ).', 'presshub-ai-editor' ) );
            }
            $to_utc_dt = self::parse_utc_datetime( (string) $raw['to'] );
            if ( null === $to_utc_dt ) {
                return new WP_Error( 'export_invalid_date', __( 'Choose a valid UTC To date and time (YYYY-MM-DDTHH:MM:SSZ).', 'presshub-ai-editor' ) );
            }
            $from_dt = $from_utc_dt->setTimezone( $tz );
            $to_dt   = $to_utc_dt->setTimezone( $tz );
        }

        $from_ts = $from_dt->getTimestamp();
        $to_ts   = $to_dt->getTimestamp();
        if ( $to_ts < $from_ts ) {
            return new WP_Error( 'export_invalid_range', __( 'The To time must be after the From time.', 'presshub-ai-editor' ) );
        }
        $max_span_days = PressHub_AI_Settings_Storage::get_log_export_max_span_days();
        if ( ( $to_ts - $from_ts ) > ( $max_span_days * ( defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 ) ) ) {
            return new WP_Error(
                'export_span_too_wide',
                sprintf( /* translators: %d: maximum days. */ __( 'That time range is wider than the %d-day export limit. Narrow From/To or change the limit in Settings → Site & system → Logging & retention.', 'presshub-ai-editor' ), $max_span_days )
            );
        }

        $post_ids = [];
        if ( array_key_exists( 'post_ids', $raw ) ) {
            if ( ! is_array( $raw['post_ids'] ) || ! self::is_list_array( $raw['post_ids'] ) ) {
                return new WP_Error( 'export_invalid_request', __( 'post_ids must be a list of positive post IDs.', 'presshub-ai-editor' ) );
            }
            foreach ( $raw['post_ids'] as $pid ) {
                if ( ! is_int( $pid ) || $pid <= 0 ) {
                    return new WP_Error( 'export_invalid_request', __( 'post_ids must be a list of positive post IDs.', 'presshub-ai-editor' ) );
                }
                $post_ids[] = $pid;
            }
            $post_ids = array_values( array_unique( $post_ids ) );
            foreach ( $post_ids as $pid ) {
                $post = function_exists( 'get_post' ) ? get_post( $pid ) : null;
                if ( null === $post ) {
                    return new WP_Error( 'export_post_not_found', __( 'One of the selected post IDs does not exist.', 'presshub-ai-editor' ) );
                }
                if ( ! $trusted_pull && function_exists( 'current_user_can' ) && ! current_user_can( 'edit_post', $pid ) ) {
                    return new WP_Error( 'export_post_forbidden', __( 'You cannot edit that post, so it cannot be exported.', 'presshub-ai-editor' ) );
                }
                if ( '' !== $research_date ) {
                    $post_date = (string) get_post_meta( $pid, '_presshub_research_article_date', true );
                    $day_posts = self::research_day_post_ids( $research_date );
                    if ( $post_date !== $research_date && ! in_array( $pid, $day_posts, true ) ) {
                        return new WP_Error( 'export_post_not_in_research_day', __( 'That post is not part of the chosen Research date’s run. Clear one of the two.', 'presshub-ai-editor' ) );
                    }
                }
            }
        }

        $include_posts_in_range = ! empty( $raw['include_posts_in_range'] );
        $post_type_list         = [ 'post' ];
        if ( array_key_exists( 'post_types', $raw ) ) {
            if ( ! is_array( $raw['post_types'] ) || [] === $raw['post_types'] || ! self::is_list_array( $raw['post_types'] ) ) {
                return new WP_Error( 'export_invalid_request', __( 'post_types must be a non-empty list of public post types.', 'presshub-ai-editor' ) );
            }
            $registered = function_exists( 'get_post_types' ) ? (array) get_post_types( [ 'public' => true ], 'names' ) : [];
            $post_type_list = [];
            foreach ( $raw['post_types'] as $post_type ) {
                if ( ! is_string( $post_type ) || '' === $post_type || in_array( $post_type, [ 'attachment', 'revision' ], true ) || ! in_array( $post_type, $registered, true ) ) {
                    return new WP_Error( 'export_invalid_request', __( 'post_types must be registered public post types, never attachment or revision.', 'presshub-ai-editor' ) );
                }
                $post_type_list[] = $post_type;
            }
            $post_type_list = array_values( array_unique( $post_type_list ) );
        }

        $meta_keys = [];
        if ( array_key_exists( 'meta_keys', $raw ) ) {
            if ( ! is_array( $raw['meta_keys'] ) || ! self::is_list_array( $raw['meta_keys'] ) ) {
                return new WP_Error( 'export_invalid_request', __( 'meta_keys must be a list of meta key names.', 'presshub-ai-editor' ) );
            }
            if ( count( $raw['meta_keys'] ) > 50 ) {
                return new WP_Error( 'export_invalid_request', __( 'At most 50 extra meta keys may be requested.', 'presshub-ai-editor' ) );
            }
            foreach ( $raw['meta_keys'] as $meta_key ) {
                if ( ! is_string( $meta_key ) || '' === trim( $meta_key ) || strlen( $meta_key ) > 255 || false !== strpos( $meta_key, "\0" ) ) {
                    return new WP_Error( 'export_invalid_request', __( 'meta_keys must be non-empty meta key names.', 'presshub-ai-editor' ) );
                }
                $meta_keys[] = $meta_key;
            }
            $meta_keys = array_values( array_unique( $meta_keys ) );
        }

        $max_size_mb = PressHub_AI_Settings_Storage::get_log_export_max_size_mb();
        if ( array_key_exists( 'max_mb', $raw ) ) {
            if ( ! is_int( $raw['max_mb'] ) || $raw['max_mb'] < 1 ) {
                return new WP_Error( 'export_invalid_request', __( 'max_mb must be a whole number of at least 1.', 'presshub-ai-editor' ) );
            }
            if ( $raw['max_mb'] > $max_size_mb ) {
                return new WP_Error(
                    'export_max_mb_too_high',
                    sprintf( /* translators: %d: configured maximum size in MB. */ __( 'max_mb is above the configured %d MB export size limit.', 'presshub-ai-editor' ), $max_size_mb )
                );
            }
            $max_size_mb = (int) $raw['max_mb'];
        }
        $max_bytes = null !== self::$max_bytes_override ? max( 1, (int) self::$max_bytes_override ) : max( 1, $max_size_mb * 1024 * 1024 );

        $from_local = '' !== $research_date ? $research_date . ' 00:00:00' : $from_dt->format( 'Y-m-d H:i:s' );
        $to_local   = '' !== $research_date ? $research_date . ' 23:59:59' : $to_dt->format( 'Y-m-d H:i:s' );

        return [
            'from_ts'                => $from_ts,
            'to_ts'                  => $to_ts,
            'from_local'             => $from_local,
            'to_local'               => $to_local,
            'from_local_sql'         => $from_dt->format( 'Y-m-d H:i:s' ),
            'to_local_sql'           => $to_dt->format( 'Y-m-d H:i:s' ),
            'from_utc'               => gmdate( 'Y-m-d H:i:s', $from_ts ),
            'to_utc'                 => gmdate( 'Y-m-d H:i:s', $to_ts ),
            'timezone'               => $tz_name,
            'parts'                  => $parts,
            'post_id'                => 1 === count( $post_ids ) ? $post_ids[0] : 0,
            'post_ids'               => $post_ids,
            'research_date'          => $research_date,
            'confirm'                => false,
            'max_span_days'          => $max_span_days,
            'max_size_mb'            => $max_size_mb,
            'max_bytes'              => $max_bytes,
            'include_content'        => $include_content,
            'preset'                 => $preset,
            'via'                    => $trusted_pull ? 'export_pull' : '',
            'export_id'              => '',
            'include_posts_in_range' => $include_posts_in_range,
            'post_type_list'         => $post_type_list,
            'meta_keys'              => $meta_keys,
        ];
    }

    private static function is_list_array( array $value ): bool {
        return [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
    }

    private static function parse_utc_datetime( string $raw ): ?DateTimeImmutable {
        $raw = trim( $raw );
        if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})Z$/', $raw, $m ) ) {
            return null;
        }
        if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59 ) {
            return null;
        }
        try {
            $dt = new DateTimeImmutable( $raw, new DateTimeZone( 'UTC' ) );
        } catch ( Exception $e ) {
            return null;
        }
        return $dt->format( 'Y-m-d\TH:i:s\Z' ) === $raw ? $dt : null;
    }

    private static function parse_local_datetime( string $raw, DateTimeZone $tz, bool $with_seconds ): ?DateTimeImmutable {
        $raw = trim( $raw );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?$/', $raw ) ) {
            return null;
        }
        $normalized = str_replace( 'T', ' ', $raw );
        try {
            $dt = new DateTimeImmutable( $normalized, $tz );
        } catch ( Exception $e ) {
            return null;
        }
        $has_seconds = 1 === preg_match( '/:\d{2}:\d{2}$/', $normalized );
        $check = $dt->format( $has_seconds ? 'Y-m-d H:i:s' : 'Y-m-d H:i' );
        return $check === $normalized ? $dt : null;
    }

    // ------------------------------------------------------------------
    // Preflight (lightweight; only COUNT(*), filesize() and existence).
    // ------------------------------------------------------------------

    /**
     * @param array $req Parsed request.
     * @return array Summary, problems, warnings and downloadable parts.
     */
    public static function preflight( array $req, bool $trusted_pull = false ): array {
        $problems     = [];
        $warnings     = [];
        $counts       = [];
        $part_status  = [];
        $downloadable = [];
        $research_availability = [];
        $parts        = $req['parts'];
        $post_id      = (int) $req['post_id'];
        $research     = (string) $req['research_date'];

        if ( isset( $parts['app_log'] ) && $parts['app_log'] ) {
            $info = self::app_log_files_info();
            if ( ! empty( $info['problem'] ) ) {
                $problems[] = $info['problem'];
                $part_status['app_log'] = 'unreadable';
            } else {
                $counts['app_log'] = null;
                $part_status['app_log'] = empty( $info['files'] ) ? 'no_file' : 'ok';
                $downloadable[] = 'app_log';
            }
        }

        if ( isset( $parts['wp_debug_log'] ) && $parts['wp_debug_log'] ) {
            $dbg = self::debug_log_info();
            $counts['wp_debug_log'] = null;
            $part_status['wp_debug_log'] = $dbg['status'];
            if ( 'disabled_by_site' === $dbg['status'] ) {
                $warnings[] = [ 'part' => 'wp_debug_log', 'code' => 'debug_log_disabled', 'message' => __( 'WordPress debug logging is off (WP_DEBUG_LOG is not enabled in wp-config.php), so debug.log is marked disabled_by_site. Enable WP_DEBUG and WP_DEBUG_LOG before reproducing the problem; the export does not change wp-config.php.', 'presshub-ai-editor' ) ];
                $downloadable[] = 'wp_debug_log';
            } elseif ( 'unreadable' === $dbg['status'] ) {
                $problems[] = [ 'part' => 'wp_debug_log', 'code' => 'debug_log_unreadable', 'message' => __( 'WordPress debug.log exists but cannot be read.', 'presshub-ai-editor' ) ];
            } else {
                $downloadable[] = 'wp_debug_log';
            }
        }

        $table_parts = [
            'token_log'          => class_exists( 'PressHub_AI_Token_Logger' ) ? PressHub_AI_Token_Logger::get_table_name() : '',
            'audit_log'          => class_exists( 'PressHub_AI_Audit_Logger' ) ? PressHub_AI_Audit_Logger::get_table_name() : '',
            'generation_records' => class_exists( 'PressHub_AI_Generation_Recorder' ) ? PressHub_AI_Generation_Recorder::get_table_name() : '',
            'qa_reviews'         => class_exists( 'PressHub_AI_QA_Review_Store' ) ? PressHub_AI_QA_Review_Store::get_table_name() : '',
        ];
        foreach ( $table_parts as $part => $table ) {
            if ( empty( $parts[ $part ] ) ) {
                continue;
            }
            if ( '' === $table || ! self::table_exists( $table ) ) {
                $problems[] = [ 'part' => $part, 'code' => 'table_missing', 'message' => sprintf( /* translators: %s: part label. */ __( '%s table is missing or not installed; this part is unreadable.', 'presshub-ai-editor' ), self::part_labels()[ $part ] ?? $part ) ];
                $part_status[ $part ] = 'unreadable';
                continue;
            }
            $count = self::count_table_range( $table, $req['from_local_sql'], $req['to_local_sql'] );
            if ( null === $count ) {
                $problems[] = [ 'part' => $part, 'code' => 'table_unreadable', 'message' => sprintf( /* translators: %s: part label. */ __( '%s could not be read from the database.', 'presshub-ai-editor' ), self::part_labels()[ $part ] ?? $part ) ];
                $part_status[ $part ] = 'unreadable';
                continue;
            }
            $counts[ $part ] = $count;
            $part_status[ $part ] = 'ok';
            $downloadable[] = $part;
        }

        if ( isset( $parts['prompt_templates'] ) && $parts['prompt_templates'] ) {
            $assets_dir = dirname( __DIR__ ) . '/assets/prompts';
            if ( ! is_dir( $assets_dir ) || ! is_readable( $assets_dir ) ) {
                $problems[] = [ 'part' => 'prompt_templates', 'code' => 'prompt_assets_unreadable', 'message' => __( 'The plugin prompt template folder cannot be read.', 'presshub-ai-editor' ) ];
                $part_status['prompt_templates'] = 'unreadable';
            } else {
                $counts['prompt_templates'] = null;
                $part_status['prompt_templates'] = 'ok';
                if ( class_exists( 'PressHub_AI_Prompt_Versions' ) && ! self::table_exists( PressHub_AI_Prompt_Versions::versions_table() ) ) {
                    $problems[] = [ 'part' => 'prompt_templates', 'code' => 'prompt_versions_missing', 'message' => __( 'The prompt version history table is missing; current prompts and shipped files are still exported, marked no_history.', 'presshub-ai-editor' ) ];
                    $part_status['prompt_templates'] = 'partial';
                }
                $downloadable[] = 'prompt_templates';
            }
        }

        foreach ( [ 'settings', 'environment', 'pipeline_state' ] as $part ) {
            if ( ! empty( $parts[ $part ] ) ) {
                $counts[ $part ] = null;
                $part_status[ $part ] = 'ok';
                $downloadable[] = $part;
            }
        }

        if ( ! empty( $parts['cron'] ) ) {
            $counts['cron'] = function_exists( '_get_cron_array' ) ? null : 0;
            $part_status['cron'] = function_exists( '_get_cron_array' ) ? 'ok' : 'unavailable';
            if ( ! function_exists( '_get_cron_array' ) ) {
                $warnings[] = [ 'part' => 'cron', 'code' => 'cron_unavailable', 'message' => __( 'WordPress cron functions are not available in this request.', 'presshub-ai-editor' ) ];
            }
            $downloadable[] = 'cron';
        }

        if ( ! empty( $parts['social_state'] ) ) {
            $queue_table = class_exists( 'PressHub_Social_Activator' ) ? PressHub_Social_Activator::get_table_name() : '';
            if ( '' === $queue_table || ! self::table_exists( $queue_table ) ) {
                $problems[] = [ 'part' => 'social_state', 'code' => 'social_table_missing', 'message' => __( 'The social queue table is missing or not installed; social state is unreadable.', 'presshub-ai-editor' ) ];
                $part_status['social_state'] = 'unreadable';
            } else {
                $count = self::count_table_range( $queue_table, $req['from_local_sql'], $req['to_local_sql'] );
                if ( null === $count ) {
                    $problems[] = [ 'part' => 'social_state', 'code' => 'social_table_unreadable', 'message' => __( 'The social queue could not be read from the database.', 'presshub-ai-editor' ) ];
                    $part_status['social_state'] = 'unreadable';
                } else {
                    $counts['social_state'] = $count;
                    $part_status['social_state'] = 'ok';
                    $downloadable[] = 'social_state';
                }
            }
        }

        if ( ! empty( $parts['post_details'] ) ) {
            $selected_posts = self::context_post_ids( $req );
            if ( ! empty( $req['include_posts_in_range'] ) ) {
                $selected_posts = array_values( array_unique( array_merge( $selected_posts, self::range_post_ids( $req ) ) ) );
            }
            $has_post_selection = ! empty( $selected_posts ) || ! empty( $req['include_posts_in_range'] ) || (int) $post_id > 0 || '' !== $research;
            if ( ! $has_post_selection ) {
                $part_status['post_details'] = 'skipped';
                $counts['post_details'] = 0;
            } else {
                $count = 0;
                foreach ( $selected_posts as $selected_pid ) {
                    if ( ! $trusted_pull && function_exists( 'current_user_can' ) && ! current_user_can( 'edit_post', (int) $selected_pid ) ) {
                        $problems[] = [ 'part' => 'post_details', 'code' => 'post_forbidden', 'message' => sprintf( /* translators: %d: post ID. */ __( 'You cannot edit post #%d.', 'presshub-ai-editor' ), (int) $selected_pid ) ];
                        continue;
                    }
                    $count++;
                }
                $counts['post_details'] = $count;
                $part_status['post_details'] = $count > 0 ? 'ok' : 'skipped';
                if ( $count > 0 ) {
                    $downloadable[] = 'post_details';
                }
            }
        }

        if ( ! empty( $parts['research_day'] ) || '' !== $research ) {
            if ( '' === $research ) {
                $part_status['research_day'] = 'skipped';
            } else {
                $run = class_exists( 'PressHub_AI_Research_Articles' ) ? PressHub_AI_Research_Articles::get_run_state( $research ) : null;
                $day_posts = self::research_day_post_ids( $research );
                if ( empty( $run ) && empty( $day_posts ) ) {
                    $part_status['research_day'] = 'no_run';
                    $warnings[] = [ 'part' => 'research_day', 'code' => 'no_run', 'message' => sprintf( /* translators: %s: date. */ __( 'No research run was found for %s; the file will say no_run.', 'presshub-ai-editor' ), $research ) ];
                } else {
                    $part_status['research_day'] = 'ok';
                    $downloadable[] = 'research_day';
                }
                $downloadable[] = 'research_day';
            }
        }

        // Research Orchestrator / research article parts (#513).
        $research_selected = [];
        foreach ( self::RESEARCH_PARTS as $rpart ) {
            if ( ! empty( $parts[ $rpart ] ) ) {
                $research_selected[] = $rpart;
            }
        }
        if ( ! empty( $research_selected ) ) {
            $research_ctx = self::build_context( $req );
            foreach ( $research_selected as $rpart ) {
                $info = self::preflight_research_part( $rpart, $req, $research_ctx );
                $part_status[ $rpart ] = (string) ( $info['status'] ?? 'ok' );
                if ( 'unavailable' === $part_status[ $rpart ] ) {
                    continue;
                }
                $counts[ $rpart ] = (int) ( $info['count'] ?? 0 );
                if ( ! empty( $info['problems'] ) ) {
                    $problems = array_merge( $problems, (array) $info['problems'] );
                }
                if ( ! empty( $info['warnings'] ) ) {
                    $warnings = array_merge( $warnings, (array) $info['warnings'] );
                }
                if ( 'unreadable' !== $part_status[ $rpart ] ) {
                    $downloadable[] = $rpart;
                }
                if ( ! empty( $info['availability'] ) ) {
                    $research_availability[ $rpart ] = (array) $info['availability'];
                }
            }
        }

        // Size warning from log files only (no payload reads).
        if ( ! empty( $parts['app_log'] ) || ! empty( $parts['wp_debug_log'] ) ) {
            $log_bytes = 0;
            if ( ! empty( $parts['app_log'] ) && empty( $problems ) ) {
                $info = self::app_log_files_info();
                foreach ( (array) ( $info['files'] ?? [] ) as $f ) {
                    if ( is_array( $f ) && ! empty( $f['path'] ) && is_readable( $f['path'] ) ) {
                        $log_bytes += (int) filesize( $f['path'] );
                    }
                }
            }
            if ( ! empty( $parts['wp_debug_log'] ) ) {
                $dbg = self::debug_log_info();
                if ( ! empty( $dbg['path'] ) && is_readable( $dbg['path'] ) ) {
                    $log_bytes += (int) filesize( $dbg['path'] );
                }
            }
            if ( $log_bytes > (int) $req['max_bytes'] ) {
                $warnings[] = [ 'part' => 'app_log', 'code' => 'size_warning', 'message' => sprintf( /* translators: 1: bytes, 2: limit. */ __( 'The selected log files are about %1$d bytes, larger than the %2$d-byte limit; the export will stop at the limit and record the cut in the file.', 'presshub-ai-editor' ), $log_bytes, (int) $req['max_bytes'] ) ];
            }
        }

        if ( empty( $downloadable ) ) {
            $problems[] = [ 'part' => 'all', 'code' => 'no_readable_parts', 'message' => __( 'None of the selected parts can be read, so no file can be downloaded.', 'presshub-ai-editor' ) ];
        }

        $availability = $research_availability;
        if ( ! empty( $parts['app_log'] ) && 'unreadable' !== ( $part_status['app_log'] ?? '' ) ) {
            $availability['app_log'] = self::availability( 'app' );
        }
        foreach ( $table_parts as $part => $table ) {
            if ( ! empty( $parts[ $part ] ) && 'unreadable' !== ( $part_status[ $part ] ?? '' ) && '' !== $table && self::table_exists( $table ) ) {
                $availability[ $part ] = self::availability_table( $part, $table );
            }
        }
        if ( ! empty( $parts['social_state'] ) && 'unreadable' !== ( $part_status['social_state'] ?? '' ) ) {
            $queue_table = class_exists( 'PressHub_Social_Activator' ) ? PressHub_Social_Activator::get_table_name() : '';
            if ( '' !== $queue_table && self::table_exists( $queue_table ) ) {
                $availability['social_state'] = self::availability_table( 'social_state', $queue_table );
            }
        }

        return [
            'problems'         => $problems,
            'warnings'         => $warnings,
            'counts'           => $counts,
            'part_status'      => $part_status,
            'availability'     => $availability,
            'downloadable_parts' => array_values( array_unique( $downloadable ) ),
            'needs_confirmation' => ! empty( $problems ) || ! empty( $warnings ),
        ];
    }

    // ------------------------------------------------------------------
    // Lightweight preflight for research parts (#600).
    //
    // Preflight must never load full rows or payloads: it streams minimal
    // columns in bounded batches to report counts/status/availability only.
    // ------------------------------------------------------------------

    private static function preflight_research_part( string $part, array $req, array $ctx ): array {
        $method = 'preflight_' . $part;
        if ( ! is_callable( [ __CLASS__, $method ] ) ) {
            return [ 'status' => 'unavailable', 'count' => 0, 'problems' => [], 'warnings' => [], 'availability' => [] ];
        }
        return self::$method( $req, $ctx );
    }

    private static function preflight_missing_table( string $part, string $message ): array {
        return [
            'status'       => 'unreadable',
            'count'        => 0,
            'problems'     => [ [ 'part' => $part, 'code' => 'table_missing', 'message' => $message ] ],
            'warnings'     => [],
            'availability' => [],
        ];
    }

    /** Stream rows of an internal table selecting only the listed columns (created_at UTC range). */
    private static function each_utc_row( string $table, array $columns, string $from_utc, string $to_utc, callable $callback, string $extra_where = '', array $extra_args = [] ): void {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
            return;
        }
        $cols = implode( ', ', $columns );
        $where = 'created_at >= %s AND created_at <= %s' . ( '' !== $extra_where ? ' AND ' . $extra_where : '' );
        $offset = 0;
        while ( true ) {
            $args = array_merge( [ $from_utc, $to_utc ], $extra_args, [ self::BATCH_SIZE, $offset ] );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table and column allowlists; placeholders prepared below.
            $sql = $wpdb->prepare( "SELECT {$cols} FROM {$table} WHERE {$where} ORDER BY id ASC LIMIT %d OFFSET %d", ...$args );
            $batch = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
            if ( ! is_array( $batch ) || empty( $batch ) ) {
                break;
            }
            foreach ( $batch as $row ) {
                if ( is_array( $row ) ) {
                    $callback( $row );
                }
            }
            if ( count( $batch ) < self::BATCH_SIZE ) {
                break;
            }
            $offset += self::BATCH_SIZE;
        }
    }

    /** Stream rows of an internal table selecting only the listed columns (no time window). */
    private static function each_all_row( string $table, array $columns, callable $callback ): void {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
            return;
        }
        $cols = implode( ', ', $columns );
        $offset = 0;
        while ( true ) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table and column allowlists; placeholders prepared below.
            $sql = $wpdb->prepare( "SELECT {$cols} FROM {$table} ORDER BY id ASC LIMIT %d OFFSET %d", self::BATCH_SIZE, $offset );
            $batch = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
            if ( ! is_array( $batch ) || empty( $batch ) ) {
                break;
            }
            foreach ( $batch as $row ) {
                if ( is_array( $row ) ) {
                    $callback( $row );
                }
            }
            if ( count( $batch ) < self::BATCH_SIZE ) {
                break;
            }
            $offset += self::BATCH_SIZE;
        }
    }

    private static function preflight_research_tool_results( array $req, array $ctx ): array {
        $table = class_exists( 'PressHub_AI_Research_Orchestrator' ) ? PressHub_AI_Research_Orchestrator::table() : '';
        if ( '' === $table || ! self::table_exists( $table ) ) {
            return self::preflight_missing_table( 'research_tool_results', __( 'The Research Orchestrator tool results table is missing or not installed.', 'presshub-ai-editor' ) );
        }
        $count = 0;
        $omitted = [];
        $pw_cache = [];
        self::each_utc_row( $table, [ 'id', 'post_id', 'created_at' ], (string) $req['from_utc'], (string) $req['to_utc'], static function ( $row ) use ( $req, $ctx, &$count, &$omitted, &$pw_cache ) {
            $pid = (int) ( $row['post_id'] ?? 0 );
            if ( self::filters_active( $req ) && ! self::research_filters_match_post( $pid, $req, $ctx ) ) {
                return;
            }
            $count++;
            if ( ! isset( $pw_cache[ $pid ] ) ) {
                $pw_cache[ $pid ] = self::post_is_password_protected( $pid );
            }
            if ( $pw_cache[ $pid ] ) {
                $omitted[ $pid ] = true;
            }
        } );
        $problems = [];
        foreach ( array_keys( $omitted ) as $pid ) {
            $problems[] = [ 'part' => 'research_tool_results', 'code' => 'post_password_protected', 'message' => sprintf( /* translators: %d: post ID. */ __( 'Post #%d is password protected; its stored tool payloads were omitted.', 'presshub-ai-editor' ), (int) $pid ) ];
        }
        $days  = self::research_retention_days( 'tool_results' );
        $avail = self::availability_table( 'research_tool_results', $table );
        $avail['retention_days'] = $days;
        if ( $days > 0 && (int) $req['from_ts'] < ( time() - $days * 86400 ) ) {
            $avail['range_before_retention'] = true;
            $avail['note'] = sprintf( /* translators: %d: days. */ __( 'Stored tool results are pruned after %d days; older data may be missing.', 'presshub-ai-editor' ), $days );
        }
        return [ 'status' => empty( $problems ) ? 'ok' : 'partial', 'count' => $count, 'problems' => $problems, 'warnings' => [], 'availability' => $avail ];
    }

    private static function preflight_journalist_history( array $req, array $ctx ): array {
        $table = class_exists( 'PressHub_AI_Journalist_History' ) ? PressHub_AI_Journalist_History::table() : '';
        if ( '' === $table || ! self::table_exists( $table ) ) {
            return self::preflight_missing_table( 'journalist_history', __( 'The journalist history table is missing or not installed.', 'presshub-ai-editor' ) );
        }
        $count = 0;
        $omitted = [];
        $pw_cache = [];
        self::each_utc_row( $table, [ 'id', 'post_id', 'date', 'kind', 'approval_state', 'created_at' ], (string) $req['from_utc'], (string) $req['to_utc'], static function ( $row ) use ( $req, $ctx, &$count, &$omitted, &$pw_cache ) {
            $pid = (int) ( $row['post_id'] ?? 0 );
            if ( ! self::research_filters_match_post( $pid, $req, $ctx, $row ) ) {
                return;
            }
            $count++;
            if ( ! isset( $pw_cache[ $pid ] ) ) {
                $pw_cache[ $pid ] = self::post_is_password_protected( $pid );
            }
            if ( $pw_cache[ $pid ] ) {
                $omitted[ $pid ] = true;
            }
        } );
        $problems = [];
        foreach ( array_keys( $omitted ) as $pid ) {
            $problems[] = [ 'part' => 'journalist_history', 'code' => 'post_password_protected', 'message' => sprintf( /* translators: %d: post ID. */ __( 'Post #%d is password protected; its draft content was omitted from journalist history.', 'presshub-ai-editor' ), (int) $pid ) ];
        }
        $days  = self::research_retention_days( 'history' );
        $avail = self::availability_table( 'journalist_history', $table );
        $avail['retention_days'] = $days;
        if ( $days > 0 && (int) $req['from_ts'] < ( time() - $days * 86400 ) ) {
            $avail['range_before_retention'] = true;
            $avail['note'] = sprintf( /* translators: %d: days. */ __( 'Journalist history is kept for %d days; older rows may be missing.', 'presshub-ai-editor' ), $days );
        }
        return [ 'status' => empty( $problems ) ? 'ok' : 'partial', 'count' => $count, 'problems' => $problems, 'warnings' => [], 'availability' => $avail ];
    }

    private static function preflight_journalist_questions( array $req, array $ctx ): array {
        $table = class_exists( 'PressHub_AI_Journalist_Questions' ) ? PressHub_AI_Journalist_Questions::table() : '';
        if ( '' === $table || ! self::table_exists( $table ) ) {
            return self::preflight_missing_table( 'journalist_questions', __( 'The journalist questions table is missing or not installed.', 'presshub-ai-editor' ) );
        }
        $count   = 0;
        $from_ts = (int) $req['from_ts'];
        $to_ts   = (int) $req['to_ts'];
        self::each_all_row( $table, [ 'id', 'post_id', 'date', 'created_at', 'updated_at' ], static function ( $row ) use ( $req, $ctx, $from_ts, $to_ts, &$count ) {
            $created = (int) ( $row['created_at'] ?? 0 );
            $updated = (int) ( $row['updated_at'] ?? 0 );
            if ( ! ( ( $created >= $from_ts && $created <= $to_ts ) || ( $updated >= $from_ts && $updated <= $to_ts ) ) ) {
                return;
            }
            $pid = (int) ( $row['post_id'] ?? 0 );
            if ( ! self::research_filters_match_post( $pid, $req, $ctx, $row ) ) {
                return;
            }
            $count++;
        } );
        return [ 'status' => 'ok', 'count' => $count, 'problems' => [], 'warnings' => [], 'availability' => [] ];
    }

    private static function preflight_research_approval_rounds( array $req, array $ctx ): array {
        $table = class_exists( 'PressHub_AI_Journalist_History' ) ? PressHub_AI_Journalist_History::table() : '';
        $available = '' !== $table && self::table_exists( $table );
        $history_pids = [];
        if ( $available ) {
            self::each_utc_row( $table, [ 'id', 'post_id', 'date', 'kind', 'created_at' ], (string) $req['from_utc'], (string) $req['to_utc'], static function ( $row ) use ( $req, $ctx, &$history_pids ) {
                $kind = (string) ( $row['kind'] ?? '' );
                if ( ! in_array( $kind, [ 'approval_email', 'approval_answer' ], true ) ) {
                    return;
                }
                $pid = (int) ( $row['post_id'] ?? 0 );
                if ( ! self::research_filters_match_post( $pid, $req, $ctx, $row ) ) {
                    return;
                }
                $history_pids[ $pid ] = true;
            } );
        }
        $candidates = self::approval_candidate_post_ids_for_pids( $req, $ctx, array_keys( $history_pids ) );
        $count   = 0;
        $from_ts = (int) $req['from_ts'];
        $to_ts   = (int) $req['to_ts'];
        foreach ( $candidates as $pid ) {
            $state       = self::approval_state_meta( $pid );
            $has_history = isset( $history_pids[ $pid ] );
            if ( null === $state && ! $has_history ) {
                continue;
            }
            if ( ! self::filters_active( $req ) ) {
                $updated  = is_array( $state ) ? (int) ( $state['updated_at'] ?? 0 ) : 0;
                $in_range = ( $updated >= $from_ts && $updated <= $to_ts ) || $updated === 0 || $has_history;
                if ( ! $in_range ) {
                    continue;
                }
            }
            $count++;
        }
        $problems = [];
        if ( ! $available ) {
            $problems[] = [ 'part' => 'research_approval_rounds', 'code' => 'table_missing', 'message' => __( 'The journalist history table is missing; approval rounds are exported without approval email/answer history.', 'presshub-ai-editor' ) ];
        }
        return [ 'status' => empty( $problems ) ? 'ok' : 'partial', 'count' => $count, 'problems' => $problems, 'warnings' => [], 'availability' => [] ];
    }

    private static function preflight_research_comment_reports( array $req, array $ctx ): array {
        $table = class_exists( 'PressHub_AI_Journalist_History' ) ? PressHub_AI_Journalist_History::table() : '';
        $available = '' !== $table && self::table_exists( $table );
        $seen = [];
        $count = 0;
        $history_pids = [];
        $add_seen = static function ( int $pid, int $round, array $rep ) use ( &$seen, &$count ): void {
            $comment_id = (string) ( $rep['comment_id'] ?? '' );
            $status     = (string) ( $rep['status'] ?? '' );
            $reason     = (string) ( $rep['reason'] ?? '' );
            $text       = (string) ( $rep['text'] ?? '' );
            $hash       = md5( implode( '|', [ $pid, $round, $comment_id, $status, $reason, $text ] ) );
            if ( isset( $seen[ $hash ] ) ) {
                return;
            }
            $seen[ $hash ] = true;
            $count++;
        };
        if ( $available ) {
            self::each_utc_row( $table, [ 'id', 'post_id', 'date', 'round', 'kind', 'created_at', 'data' ], (string) $req['from_utc'], (string) $req['to_utc'], static function ( $row ) use ( $req, $ctx, &$history_pids, $add_seen ) {
                if ( 'comment_report' !== (string) ( $row['kind'] ?? '' ) ) {
                    return;
                }
                $pid = (int) ( $row['post_id'] ?? 0 );
                if ( ! self::research_filters_match_post( $pid, $req, $ctx, $row ) ) {
                    return;
                }
                $history_pids[ $pid ] = true;
                $data   = self::decode_json_or_raw( $row['data'] ?? '' );
                $data   = is_array( $data ) ? $data : [];
                $reports = isset( $data['comment_report'] ) && is_array( $data['comment_report'] ) ? $data['comment_report'] : [];
                $round  = (int) ( $data['round'] ?? ( $row['round'] ?? 0 ) );
                foreach ( $reports as $rep ) {
                    if ( is_array( $rep ) ) {
                        $add_seen( $pid, $round, $rep );
                    }
                }
            }, 'kind = %s', [ 'comment_report' ] );
        }
        $candidates = self::approval_candidate_post_ids_for_pids( $req, $ctx, array_keys( $history_pids ) );
        $from_ts = (int) $req['from_ts'];
        $to_ts   = (int) $req['to_ts'];
        foreach ( $candidates as $pid ) {
            $state = self::approval_state_meta( $pid );
            if ( ! is_array( $state ) || empty( $state['comment_report'] ) || ! is_array( $state['comment_report'] ) ) {
                continue;
            }
            if ( ! self::filters_active( $req ) ) {
                $updated  = (int) ( $state['updated_at'] ?? 0 );
                $in_range = $updated === 0 || ( $updated >= $from_ts && $updated <= $to_ts );
                if ( ! $in_range ) {
                    continue;
                }
            }
            $round = (int) ( $state['round'] ?? 0 );
            foreach ( $state['comment_report'] as $rep ) {
                if ( is_array( $rep ) ) {
                    $add_seen( $pid, $round, $rep );
                }
            }
        }
        $problems = [];
        if ( ! $available ) {
            $problems[] = [ 'part' => 'research_comment_reports', 'code' => 'table_missing', 'message' => __( 'The journalist history table is missing; comment reports are exported from the current approval state only.', 'presshub-ai-editor' ) ];
        }
        return [ 'status' => empty( $problems ) ? 'ok' : 'partial', 'count' => $count, 'problems' => $problems, 'warnings' => [], 'availability' => [] ];
    }

    private static function preflight_research_costs( array $req, array $ctx ): array {
        $from_date = substr( (string) $req['from_local_sql'], 0, 10 );
        $to_date   = substr( (string) $req['to_local_sql'], 0, 10 );
        $post_ids  = [];
        if ( self::filters_active( $req ) ) {
            $post_ids = self::current_filter_post_ids( $req, $ctx );
        } elseif ( function_exists( 'get_posts' ) ) {
            $found = get_posts( [
                'post_type'        => 'any',
                'post_status'      => 'any',
                'numberposts'      => -1,
                'fields'           => 'ids',
                'suppress_filters' => true,
                'meta_key'         => '_presshub_research_article_date',
                'meta_query'       => [ [
                    'key'     => '_presshub_research_article_date',
                    'value'   => [ $from_date, $to_date ],
                    'compare' => 'BETWEEN',
                    'type'    => 'CHAR',
                ] ],
            ] );
            foreach ( (array) $found as $id ) {
                $id = (int) $id;
                if ( $id <= 0 ) {
                    continue;
                }
                $date = (string) get_post_meta( $id, '_presshub_research_article_date', true );
                if ( '' !== $date && $date >= $from_date && $date <= $to_date ) {
                    $post_ids[] = $id;
                }
            }
        }
        $post_ids   = array_values( array_unique( array_map( 'intval', array_filter( $post_ids ) ) ) );
        $usage_key  = class_exists( 'PressHub_AI_Research_Orchestrator' ) ? PressHub_AI_Research_Orchestrator::USAGE_META : '_presshub_research_orchestrator_usage';
        $usage_count = 0;
        foreach ( $post_ids as $pid ) {
            $usage = get_post_meta( $pid, $usage_key, true );
            if ( is_array( $usage ) && ! empty( $usage ) ) {
                $usage_count++;
            }
        }
        $ledger_key = class_exists( 'PressHub_AI_Research_Orchestrator' ) ? PressHub_AI_Research_Orchestrator::DAY_COST_OPTION : 'presshub_ai_research_orchestrator_day_costs';
        $ledger = get_option( $ledger_key, [] );
        $ledger_count = 0;
        if ( is_array( $ledger ) ) {
            foreach ( $ledger as $date => $usd ) {
                $date = (string) $date;
                if ( $date >= $from_date && $date <= $to_date ) {
                    $ledger_count++;
                }
            }
        }
        $limits_count = class_exists( 'PressHub_AI_Research_Orchestrator' ) && method_exists( 'PressHub_AI_Research_Orchestrator', 'limits' ) ? 1 : 0;
        return [ 'status' => 'ok', 'count' => $usage_count + $ledger_count + $limits_count, 'problems' => [], 'warnings' => [], 'availability' => [ 'ledger_days' => 30 ] ];
    }

    /** Approval candidate post IDs from explicit history post IDs (lightweight preflight, #600). */
    private static function approval_candidate_post_ids_for_pids( array $req, array $ctx, array $history_pids ): array {
        $ids = [];
        if ( self::filters_active( $req ) ) {
            foreach ( self::current_filter_post_ids( $req, $ctx ) as $id ) {
                $ids[] = (int) $id;
            }
        } else {
            $index_key = class_exists( 'PressHub_AI_Journalist_Approval' ) ? PressHub_AI_Journalist_Approval::INDEX_OPTION : 'presshub_ai_journalist_team_approval_posts';
            foreach ( (array) get_option( $index_key, [] ) as $id ) {
                if ( (int) $id > 0 ) {
                    $ids[] = (int) $id;
                }
            }
            if ( function_exists( 'get_posts' ) ) {
                $found = get_posts( [
                    'post_type'        => 'any',
                    'post_status'      => 'any',
                    'numberposts'      => -1,
                    'fields'           => 'ids',
                    'suppress_filters' => true,
                    'meta_key'         => class_exists( 'PressHub_AI_Journalist_Approval' ) ? PressHub_AI_Journalist_Approval::META_APPROVAL : '_presshub_journalist_team_approval',
                ] );
                foreach ( (array) $found as $id ) {
                    if ( (int) $id > 0 ) {
                        $ids[] = (int) $id;
                    }
                }
            }
        }
        foreach ( $history_pids as $pid ) {
            $pid = (int) $pid;
            if ( $pid > 0 ) {
                $ids[] = $pid;
            }
        }
        $ids = array_values( array_unique( $ids ) );
        sort( $ids );
        return $ids;
    }

    private static function context_post_ids( array $req ): array {
        $ids = [];
        foreach ( (array) ( $req['post_ids'] ?? [] ) as $id ) {
            if ( (int) $id > 0 ) {
                $ids[] = (int) $id;
            }
        }
        if ( empty( $ids ) && (int) ( $req['post_id'] ?? 0 ) > 0 ) {
            $ids[] = (int) $req['post_id'];
        }
        if ( ! empty( $ids ) ) {
            return array_values( array_unique( $ids ) );
        }
        if ( '' !== (string) ( $req['research_date'] ?? '' ) ) {
            return self::research_day_post_ids( (string) $req['research_date'] );
        }
        return [];
    }

    /** Post IDs exported by post_details: chosen posts plus in-range posts when asked. */
    private static function post_details_ids( array $req, array $ctx = [] ): array {
        $ids = ! empty( $ctx['post_ids'] ) ? (array) $ctx['post_ids'] : self::context_post_ids( $req );
        if ( ! empty( $req['include_posts_in_range'] ) ) {
            $ids = array_merge( $ids, self::range_post_ids( $req ) );
        }
        return array_values( array_unique( array_map( 'intval', array_filter( $ids ) ) ) );
    }

    /** Posts whose post_date or post_modified falls inside the window for the chosen post types. */
    private static function range_post_ids( array $req ): array {
        if ( ! function_exists( 'get_posts' ) ) {
            return [];
        }
        $types = ! empty( $req['post_type_list'] ) && is_array( $req['post_type_list'] ) ? array_values( $req['post_type_list'] ) : [ 'post' ];
        $from  = (string) ( $req['from_local_sql'] ?? '' );
        $to    = (string) ( $req['to_local_sql'] ?? '' );
        $args  = [
            'post_type'        => $types,
            'post_status'      => 'any',
            'numberposts'      => -1,
            'fields'           => 'ids',
            'suppress_filters' => true,
            'orderby'          => 'ID',
            'order'            => 'ASC',
        ];
        if ( '' !== $from && '' !== $to ) {
            $args['date_query'] = [
                'relation' => 'OR',
                [ 'column' => 'post_date', 'after' => $from, 'before' => $to, 'inclusive' => true ],
                [ 'column' => 'post_modified', 'after' => $from, 'before' => $to, 'inclusive' => true ],
            ];
        }
        $found = get_posts( $args );
        $ids   = [];
        foreach ( (array) $found as $pid ) {
            $pid = (int) $pid;
            if ( $pid <= 0 ) {
                continue;
            }
            $post = get_post( $pid );
            if ( ! is_object( $post ) ) {
                continue;
            }
            $type = (string) ( $post->post_type ?? '' );
            if ( ! in_array( $type, $types, true ) || in_array( $type, [ 'attachment', 'revision' ], true ) ) {
                continue;
            }
            $date     = (string) ( $post->post_date ?? '' );
            $modified = (string) ( $post->post_modified ?? '' );
            $in_range = ( '' !== $from && '' !== $to && '' !== $date && $date >= $from && $date <= $to )
                || ( '' !== $from && '' !== $to && '' !== $modified && $modified >= $from && $modified <= $to );
            if ( $in_range ) {
                $ids[] = $pid;
            }
        }
        return array_values( array_unique( $ids ) );
    }

    private static function research_day_post_ids( string $date ): array {
        $ids = [];
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return [];
        }
        $index = get_option( 'presshub_ai_research_articles_posts', [] );
        if ( is_array( $index ) ) {
            foreach ( $index as $key => $id ) {
                if ( 0 === strpos( (string) $key, $date . ':' ) && (int) $id > 0 ) {
                    $ids[] = (int) $id;
                }
            }
        }
        if ( class_exists( 'PressHub_AI_Research_Articles' ) && method_exists( 'PressHub_AI_Research_Articles', 'get_run_state' ) ) {
            $run = PressHub_AI_Research_Articles::get_run_state( $date );
            if ( is_array( $run ) ) {
                foreach ( (array) ( $run['topics'] ?? [] ) as $topic ) {
                    if ( is_array( $topic ) && (int) ( $topic['post_id'] ?? 0 ) > 0 ) {
                        $ids[] = (int) $topic['post_id'];
                    }
                }
            }
        }
        if ( function_exists( 'get_posts' ) ) {
            $found = get_posts( [
                'post_type'      => 'any',
                'post_status'    => 'any',
                'meta_key'       => '_presshub_research_article_date', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one post lookup for the export.
                'meta_value'     => $date, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one post lookup for the export.
                'numberposts'    => -1,
                'fields'         => 'ids',
                'suppress_filters' => true,
            ] );
            foreach ( (array) $found as $id ) {
                if ( (int) $id > 0 ) {
                    $post_date_check = (string) get_post_meta( (int) $id, '_presshub_research_article_date', true );
                    if ( '' === $post_date_check || $post_date_check === $date ) {
                        $ids[] = (int) $id;
                    }
                }
            }
        }
        return array_values( array_unique( $ids ) );
    }

    // ------------------------------------------------------------------
    // Handle the POST download.
    // ------------------------------------------------------------------

    public static function handle_export(): void {
        check_admin_referer( self::NONCE_ACTION );
        if ( ! current_user_can( PressHub_Capabilities::manage() ) ) {
            wp_die( esc_html__( 'You do not have permission to export PressHub logs.', 'presshub-ai-editor' ), 403 );
        }

        $raw = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
        $req = self::parse_request( $raw, false, 'browser' );
        if ( is_wp_error( $req ) ) {
            self::audit_refused( $req->get_error_code(), $req->get_error_message(), $raw );
            wp_die( esc_html( $req->get_error_message() ), esc_html__( 'Export logs & diagnostics', 'presshub-ai-editor' ), [ 'response' => 400, 'back_link' => true ] );
        }
        $req['export_id'] = self::new_export_id();
        if ( '' === (string) ( $req['via'] ?? '' ) ) {
            $req['via'] = 'browser';
        }

        $plan = self::preflight( $req );
        if ( $plan['needs_confirmation'] && empty( $req['confirm'] ) ) {
            wp_die( self::render_confirmation( $req, $plan ), esc_html__( 'Export logs & diagnostics — check the warnings', 'presshub-ai-editor' ), [ 'response' => 200, 'back_link' => true ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_confirmation() escapes every value.
        }
        if ( empty( $plan['downloadable_parts'] ) ) {
            self::audit_refused( 'no_readable_parts', __( 'No selected part could be read.', 'presshub-ai-editor' ), $raw );
            wp_die( esc_html__( 'None of the selected parts can be read; no export was created.', 'presshub-ai-editor' ), esc_html__( 'Export logs & diagnostics', 'presshub-ai-editor' ), [ 'response' => 400, 'back_link' => true ] );
        }

        if ( null === self::$emit_override ) {
            if ( function_exists( 'set_time_limit' ) && ! @set_time_limit( 0 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- guarded best-effort for long streaming exports.
                // Ignore restricted hosts.
            }
            while ( ob_get_level() > 0 ) {
                @ob_end_flush(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- flush existing buffers before streaming.
            }
            if ( ! headers_sent() ) {
                if ( function_exists( 'nocache_headers' ) ) {
                    nocache_headers();
                }
                header( 'Content-Type: application/json; charset=utf-8' );
                header( 'Content-Disposition: attachment; filename="' . self::filename( $req ) . '"' );
                header( 'X-Content-Type-Options: nosniff' );
                header( 'Cache-Control: no-store, no-cache, must-revalidate' );
            }
        }
        $emit = null !== self::$emit_override ? self::$emit_override : static function ( string $chunk ): void {
            echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- streamed JSON file download.
            if ( function_exists( 'flush' ) ) {
                flush();
            }
        };
        self::stream_export( $req, $plan, $emit, false );
        if ( null === self::$emit_override && 'cli' !== PHP_SAPI ) {
            exit;
        }
    }

    private static function render_confirmation( array $req, array $plan ): string {
        $lines = [];
        foreach ( array_merge( $plan['problems'], $plan['warnings'] ) as $item ) {
            if ( is_array( $item ) && ! empty( $item['message'] ) ) {
                $lines[] = (string) $item['message'];
            }
        }
        $html  = '<div class="wrap"><h1>' . esc_html__( 'Export logs & diagnostics — check the warnings', 'presshub-ai-editor' ) . '</h1>';
        $html .= '<p>' . esc_html__( 'The export can continue, but the parts or limits below will be marked in the file. Nothing is omitted silently.', 'presshub-ai-editor' ) . '</p>';
        $html .= '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $lines ) ) . '</li></ul>';
        $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
        $html .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_ACTION ) ) . '" />';
        $html .= '<input type="hidden" name="confirm" value="1" />';
        $html .= '<input type="hidden" name="from_local" value="' . esc_attr( $req['from_local'] ) . '" />';
        $html .= '<input type="hidden" name="to_local" value="' . esc_attr( $req['to_local'] ) . '" />';
        $html .= '<input type="hidden" name="preset" value="' . esc_attr( (string) ( $req['preset'] ?? 'custom' ) ?: 'custom' ) . '" />';
        $html .= '<input type="hidden" name="include_content" value="' . ( ! empty( $req['include_content'] ) ? '1' : '0' ) . '" />';
        $html .= '<input type="hidden" name="include_posts_in_range" value="' . ( ! empty( $req['include_posts_in_range'] ) ? '1' : '0' ) . '" />';
        $post_ids = array_values( array_map( 'intval', (array) ( $req['post_ids'] ?? [] ) ) );
        if ( 1 === count( $post_ids ) ) {
            $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_ids[0] ) . '" />';
        } elseif ( count( $post_ids ) > 1 ) {
            foreach ( $post_ids as $pid ) {
                $html .= '<input type="hidden" name="post_ids[]" value="' . esc_attr( (string) $pid ) . '" />';
            }
        }
        if ( '' !== (string) ( $req['research_date'] ?? '' ) ) {
            $html .= '<input type="hidden" name="research_date" value="' . esc_attr( (string) $req['research_date'] ) . '" />';
        }
        foreach ( (array) ( $req['post_type_list'] ?? [] ) as $pt ) {
            $html .= '<input type="hidden" name="post_types[]" value="' . esc_attr( (string) $pt ) . '" />';
        }
        $meta_keys_val = implode( "\n", (array) ( $req['meta_keys'] ?? [] ) );
        if ( '' !== $meta_keys_val ) {
            $html .= '<input type="hidden" name="meta_keys" value="' . esc_attr( $meta_keys_val ) . '" />';
        }
        if ( (int) ( $req['max_size_mb'] ?? 0 ) > 0 && class_exists( 'PressHub_AI_Settings_Storage' ) && (int) $req['max_size_mb'] < PressHub_AI_Settings_Storage::get_log_export_max_size_mb() ) {
            $html .= '<input type="hidden" name="max_mb" value="' . esc_attr( (string) (int) $req['max_size_mb'] ) . '" />';
        }
        foreach ( self::PARTS as $part ) {
            if ( ! empty( $req['parts'][ $part ] ) ) {
                $html .= '<input type="hidden" name="parts[' . esc_attr( $part ) . ']" value="1" />';
            }
        }
        if ( ! empty( $req['parts']['research_day'] ) ) {
            $html .= '<input type="hidden" name="parts[research_day]" value="1" />';
        }
        $html .= '<p><button type="submit" class="button button-primary">' . esc_html__( 'Download the available parts', 'presshub-ai-editor' ) . '</button> ';
        $html .= '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=presshub-ai-usage' ) ) . '">' . esc_html__( 'Cancel', 'presshub-ai-editor' ) . '</a></p>';
        $html .= '</form></div>';
        return $html;
    }

    private static function filename( array $req ): string {
        $a = function_exists( 'wp_date' ) ? wp_date( 'Ymd-Hi', $req['from_ts'] ) : gmdate( 'Ymd-Hi', $req['from_ts'] );
        $b = function_exists( 'wp_date' ) ? wp_date( 'Ymd-Hi', $req['to_ts'] ) : gmdate( 'Ymd-Hi', $req['to_ts'] );
        return 'presshub-export-' . $a . '-to-' . $b . '.json';
    }

    /** Export filename for a normalized request (used by the pull endpoint). */
    public static function filename_for( array $req ): string {
        return self::filename( $req );
    }

    // ------------------------------------------------------------------
    // Streaming writer.
    // ------------------------------------------------------------------

    /**
     * Stream the JSON export. Returns the export summary (also audited and
     * stored as the user's last-export notice).
     *
     * @param array    $req    Parsed request.
     * @param array    $plan   Preflight result (optional array() computes it).
     * @param callable $emit   Receives JSON chunks.
     * @return array Summary.
     */
    public static function stream_export( array $req, array $plan, callable $emit, bool $trusted_pull = false ): array {
        if ( empty( $plan ) ) {
            $plan = self::preflight( $req );
        }
        $ctx = self::build_context( $req );

        $limit      = max( 1, (int) $req['max_bytes'] );
        $tail_reserve = min( 8192, max( 1024, (int) ( $limit / 3 ) ) );
        $soft_limit = max( 1, $limit - $tail_reserve );

        $bytes    = 0;
        $cuts     = [];
        $problems = [];
        $parts_summary = [];
        $counts   = [];
        $cut_all  = false;

        $write = static function ( string $chunk ) use ( &$bytes, $emit ): void {
            if ( '' === $chunk ) {
                return;
            }
            $bytes += strlen( $chunk );
            $emit( $chunk );
        };

        $ordered = [];
        foreach ( self::PARTS as $part ) {
            if ( ! empty( $req['parts'][ $part ] ) ) {
                $ordered[] = $part;
            }
        }
        if ( ! empty( $req['parts']['research_day'] ) || '' !== (string) $req['research_date'] ) {
            $ordered[] = 'research_day';
        }

        $skipped = [];
        foreach ( self::PARTS as $part ) {
            if ( empty( $req['parts'][ $part ] ) ) {
                $skipped[] = [ 'part' => $part, 'reason' => 'not_selected' ];
            }
        }
        if ( empty( $req['parts']['research_day'] ) && '' === (string) $req['research_date'] ) {
            $skipped[] = [ 'part' => 'research_day', 'reason' => 'no_research_date' ];
        }

        $post_filter = null;
        if ( self::filters_active( $req ) ) {
            $post_filter = [
                'post_id'          => (int) ( $req['post_id'] ?? 0 ),
                'post_ids'         => array_values( array_map( 'intval', (array) ( $req['post_ids'] ?? [] ) ) ),
                'research_date'    => (string) ( $req['research_date'] ?? '' ),
                'filter_post_ids'  => array_values( $ctx['post_ids'] ?? [] ),
                'record_ids'       => array_values( $ctx['record_ids'] ?? [] ),
                'trace_ids'        => array_values( $ctx['trace_ids'] ?? [] ),
            ];
        }

        $collapse_repeats = class_exists( 'PressHub_AI_Settings_Storage' ) && method_exists( 'PressHub_AI_Settings_Storage', 'get_log_export_collapse_repeats' )
            ? PressHub_AI_Settings_Storage::get_log_export_collapse_repeats()
            : true;

        $prefix = [
            'format'          => self::FORMAT,
            'format_version'  => self::FORMAT_VER,
            'generated_at'    => gmdate( 'c' ),
            'site'            => function_exists( 'home_url' ) ? home_url() : '',
            'timezone'        => $req['timezone'],
            'from_local'      => $req['from_local'],
            'to_local'        => $req['to_local'],
            'from_utc'        => $req['from_utc'],
            'to_utc'          => $req['to_utc'],
            'post_id'         => (int) $req['post_id'],
            'research_date'   => (string) $req['research_date'],
            'post_filter'     => $post_filter,
            'limits'          => [
                'max_span_days' => (int) $req['max_span_days'],
                'max_size_mb'   => (int) $req['max_size_mb'],
                'max_bytes'     => $limit,
                'collapse_repeats' => (bool) $collapse_repeats,
            ],
            'selected'        => $ordered,
            'skipped'         => $skipped,
        ];
        $prefix_json = wp_json_encode( $prefix, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        if ( false === $prefix_json ) {
            $prefix_json = '{}';
        }
        $write( substr( $prefix_json, 0, -1 ) . ',"parts":{' );

        $first_part = true;
        foreach ( $ordered as $part ) {
            if ( ! $first_part ) {
                $write( ',' );
            }
            $first_part = false;

            if ( $cut_all ) {
                $obj = [ 'status' => 'not_exported', 'reason' => 'max_size', 'count' => 0, 'notes' => [ __( 'Not exported because the maximum size was reached in an earlier part.', 'presshub-ai-editor' ) ] ];
                $write( '"' . $part . '":' . wp_json_encode( $obj, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
                $parts_summary[ $part ] = [ 'status' => 'not_exported', 'count' => 0 ];
                continue;
            }

            $list_key = self::PART_LIST_KEY[ $part ] ?? 'items';
            $write( '"' . $part . '":{"' . $list_key . '":[' );
            $part_count = 0;
            $part_status = 'ok';
            $part_notes = [];
            $part_cuts = [];
            $part_problems = [];
            $part_availability = [];
            $part_extra = [];
            $part_cut = false;
            $collapse_enabled = $collapse_repeats && in_array( $part, self::REPEAT_COLLAPSE_PARTS, true );
            $collapse_groups  = [];
            $collapsed_rows   = 0;
            $collapsed_groups_count = 0;
            $buffered_bytes   = 0;
            $buffered_groups_count = 0;

            $record_size_cut = static function () use ( &$part_count, &$part_cut, &$cut_all, &$cuts, &$bytes, $limit, $part, $plan ): void {
                if ( $part_cut ) {
                    return;
                }
                $part_cut = true;
                $cut_all  = true;
                $total    = $plan['counts'][ $part ] ?? null;
                $cuts[]   = [
                    'part'          => $part,
                    'reason'        => 'max_size',
                    'limit_bytes'   => $limit,
                    'bytes_at_cut'  => $bytes,
                    'exported_count' => $part_count,
                    'total_count'   => is_int( $total ) ? $total : null,
                    'note'          => __( 'Stopped at a whole line/record before the maximum file size; remaining content was not exported.', 'presshub-ai-editor' ),
                ];
            };

            $emit_clean = static function ( $clean ) use ( &$part_count, &$part_cut, &$cut_all, &$bytes, $soft_limit, $write, $record_size_cut ): bool {
                if ( $cut_all || $part_cut ) {
                    return false;
                }
                $encoded = wp_json_encode( $clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
                if ( false === $encoded ) {
                    return true;
                }
                $chunk = ( $part_count > 0 ? ',' : '' ) . $encoded;
                if ( $bytes + strlen( $chunk ) > $soft_limit ) {
                    $record_size_cut();
                    return false;
                }
                $write( $chunk );
                $part_count++;
                return true;
            };

            $flush_collapse_groups = static function () use ( &$collapse_groups, &$collapsed_rows, &$collapsed_groups_count, &$buffered_bytes, &$buffered_groups_count, $emit_clean ): bool {
                $ok = true;
                foreach ( $collapse_groups as $group ) {
                    $row     = $group['row'];
                    $grouped = (int) $group['count'] > 1;
                    if ( $grouped ) {
                        $row['repeat_count']         = (int) $group['count'];
                        $row['first_timestamp_utc']  = (string) $group['first_ts'];
                        $row['last_timestamp_utc']   = (string) $group['last_ts'];
                    }
                    if ( ! $emit_clean( $row ) ) {
                        $ok = false;
                        break;
                    }
                    if ( $grouped ) {
                        $collapsed_rows += (int) $group['count'] - 1;
                        $collapsed_groups_count++;
                    }
                }
                $collapse_groups        = [];
                $buffered_bytes         = 0;
                $buffered_groups_count  = 0;
                return $ok;
            };

            $add = static function ( $item ) use ( &$collapse_groups, &$buffered_bytes, &$buffered_groups_count, $collapse_enabled, $emit_clean, $flush_collapse_groups, &$part_cut, &$cut_all, &$bytes, $soft_limit, $part, &$part_count, $record_size_cut ): bool {
                if ( $cut_all || $part_cut ) {
                    return false;
                }
                $clean = self::deep_mask_strip( $item );
                if ( ! $collapse_enabled || ! is_array( $clean ) ) {
                    return $emit_clean( $clean );
                }
                $ts  = (string) ( $clean['timestamp_utc'] ?? '' );
                $key = self::repeat_identity_key( $part, $clean );
                if ( isset( $collapse_groups[ $key ] ) ) {
                    $old_count    = (int) $collapse_groups[ $key ]['count'];
                    $old_overhead = (int) $collapse_groups[ $key ]['overhead'];
                    $old_first_ts = (string) $collapse_groups[ $key ]['first_ts'];
                    $old_last_ts  = (string) $collapse_groups[ $key ]['last_ts'];
                    $collapse_groups[ $key ]['count'] = $old_count + 1;
                    if ( '' !== $ts ) {
                        if ( '' === $collapse_groups[ $key ]['first_ts'] || $ts < $collapse_groups[ $key ]['first_ts'] ) {
                            $collapse_groups[ $key ]['first_ts'] = $ts;
                        }
                        if ( '' === $collapse_groups[ $key ]['last_ts'] || $ts > $collapse_groups[ $key ]['last_ts'] ) {
                            $collapse_groups[ $key ]['last_ts'] = $ts;
                        }
                    }
                    $new_overhead = self::collapse_repeat_overhead( (int) $collapse_groups[ $key ]['count'], (string) $collapse_groups[ $key ]['first_ts'], (string) $collapse_groups[ $key ]['last_ts'] );
                    $collapse_groups[ $key ]['overhead'] = $new_overhead;
                    $buffered_delta = max( 0, $new_overhead - $old_overhead );
                    $buffered_bytes += $buffered_delta;
                    if ( $bytes + $buffered_bytes > $soft_limit ) {
                        // Back off the grown group to its last count that fits before cutting (#610), instead of flushing a row that may no longer fit and dropping the whole group.
                        $collapse_groups[ $key ]['count']     = $old_count;
                        $collapse_groups[ $key ]['first_ts']  = $old_first_ts;
                        $collapse_groups[ $key ]['last_ts']   = $old_last_ts;
                        $collapse_groups[ $key ]['overhead']  = $old_overhead;
                        $buffered_bytes -= $buffered_delta;
                        $flush_collapse_groups();
                        $record_size_cut();
                        return false;
                    }
                    return true;
                }
                $encoded     = wp_json_encode( $clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
                $encoded_len = is_string( $encoded ) ? strlen( $encoded ) : 0;
                $prospective = $buffered_bytes + ( $buffered_groups_count > 0 ? 1 : 0 ) + $encoded_len;
                if ( $bytes + $prospective > $soft_limit ) {
                    // The unique buffered rows would pass the limit: flush what fits, record the cut and stop the producer reading.
                    $flush_collapse_groups();
                    $record_size_cut();
                    return false;
                }
                $collapse_groups[ $key ] = [ 'row' => $clean, 'count' => 1, 'first_ts' => $ts, 'last_ts' => $ts, 'overhead' => 0 ];
                $buffered_bytes         = $prospective;
                $buffered_groups_count++;
                return true;
            };

            $producer_method = 'produce_' . $part;
            if ( is_callable( [ __CLASS__, $producer_method ] ) ) {
                try {
                    $result = self::$producer_method( $req, $ctx, $add, $plan, $trusted_pull );
                } catch ( Throwable $t ) {
                    $result = [ 'status' => 'unreadable', 'notes' => [], 'cuts' => [], 'problems' => [ [ 'part' => $part, 'code' => 'exception', 'message' => $t->getMessage() ] ], 'availability' => [], 'extra' => [] ];
                }
                if ( is_array( $result ) ) {
                    $part_status       = (string) ( $result['status'] ?? $part_status );
                    $part_notes        = array_merge( $part_notes, (array) ( $result['notes'] ?? [] ) );
                    $part_cuts         = array_merge( $part_cuts, (array) ( $result['cuts'] ?? [] ) );
                    $part_problems     = array_merge( $part_problems, (array) ( $result['problems'] ?? [] ) );
                    $part_availability = (array) ( $result['availability'] ?? [] );
                    $part_extra        = (array) ( $result['extra'] ?? [] );
                }
            } else {
                $part_status = 'unavailable';
                $part_notes[] = __( 'No exporter is registered for this part.', 'presshub-ai-editor' );
            }

            if ( $collapse_enabled && ! empty( $collapse_groups ) ) {
                $flush_collapse_groups();
            }
            if ( $collapse_enabled && $collapsed_rows > 0 ) {
                $part_notes[] = sprintf( /* translators: 1: collapsed rows, 2: collapsed groups. */ __( 'Collapsed %1$d identical repeated rows into %2$d rows.', 'presshub-ai-editor' ), $collapsed_rows, $collapsed_groups_count );
            }

            if ( $part_cut ) {
                $part_status = 'partial';
                $part_notes[] = __( 'Stopped at the maximum file size.', 'presshub-ai-editor' );
            }
            if ( ! empty( $part_problems ) ) {
                if ( 'ok' === $part_status ) {
                    $part_status = 'partial';
                }
                $problems = array_merge( $problems, $part_problems );
            }
            if ( ! empty( $part_cuts ) ) {
                if ( 'ok' === $part_status ) {
                    $part_status = 'partial';
                }
                $cuts = array_merge( $cuts, $part_cuts );
            }

            $meta = array_merge(
                [
                    'status'       => $part_status,
                    'count'        => $part_count,
                    'notes'        => array_values( $part_notes ),
                    'availability' => $part_availability,
                ],
                self::deep_mask_strip( $part_extra ),
                [
                    'problems' => array_values( $part_problems ),
                    'cuts'     => array_values( $part_cuts ),
                ]
            );
            $meta_json = wp_json_encode( $meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
            if ( false === $meta_json ) {
                $meta_json = '{}';
            }
            $write( '],' . substr( $meta_json, 1 ) );
            $parts_summary[ $part ] = [ 'status' => $part_status, 'count' => $part_count ];
            $counts[ $part ] = $part_count;
        }
        $write( '}' );

        $status = empty( $cuts ) && empty( $problems ) ? 'complete' : 'partial';
        $manifest = [
            'format'           => self::FORMAT,
            'format_version'   => self::FORMAT_VER,
            'generated_at'     => $prefix['generated_at'],
            'site'             => $prefix['site'],
            'timezone'         => $req['timezone'],
            'from_local'       => $req['from_local'],
            'to_local'         => $req['to_local'],
            'from_utc'         => $req['from_utc'],
            'to_utc'           => $req['to_utc'],
            'post_filter'      => $post_filter,
            'limits'           => $prefix['limits'],
            'selected'         => $ordered,
            'skipped'          => $skipped,
            'parts'            => $parts_summary,
            'counts'           => $counts,
            'cuts_count'       => count( $cuts ),
            'problems_count'   => count( $problems ),
            'export_page'      => admin_url( 'admin.php?page=presshub-ai-usage' ),
        ];
        $manifest['export_id']       = (string) ( $req['export_id'] ?? '' );
        $manifest['via']             = '' !== (string) ( $req['via'] ?? '' ) ? (string) $req['via'] : 'browser';
        $manifest['preset']          = (string) ( $req['preset'] ?? '' );
        $manifest['include_content'] = ! empty( $req['include_content'] );
        $tail   = [
            'status'   => $status,
            'cuts'     => array_values( $cuts ),
            'problems' => array_values( $problems ),
            'manifest' => $manifest,
        ];
        $tail_json = wp_json_encode( $tail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        if ( false === $tail_json ) {
            $tail_json = '{"status":"partial","cuts":[],"problems":[]}';
        }
        $write( ',' . substr( $tail_json, 1 ) );

        $summary = [
            'status'         => $status,
            'bytes'          => $bytes,
            'cuts_count'     => count( $cuts ),
            'problems_count' => count( $problems ),
            'counts'         => $counts,
            'parts'          => $parts_summary,
            'filename'       => self::filename( $req ),
        ];

        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            $audit_details = [
                'status'        => $status,
                'from_utc'      => $req['from_utc'],
                'to_utc'        => $req['to_utc'],
                'timezone'      => $req['timezone'],
                'selected'      => $ordered,
                'post_id'       => (int) $req['post_id'],
                'research_date' => (string) $req['research_date'],
                'limits'        => $prefix['limits'],
                'counts'        => $counts,
                'bytes'         => $bytes,
                'cuts_count'    => count( $cuts ),
                'problems_count' => count( $problems ),
                'cut_reasons'   => array_values( array_unique( array_map( static function ( $c ) { return (string) ( $c['reason'] ?? '' ); }, $cuts ) ) ),
                'problem_codes' => array_values( array_unique( array_map( static function ( $p ) { return (string) ( $p['code'] ?? '' ); }, $problems ) ) ),
            ];
            $audit_details['via']             = '' !== (string) ( $req['via'] ?? '' ) ? (string) $req['via'] : 'browser';
            $audit_details['export_id']       = (string) ( $req['export_id'] ?? '' );
            $audit_details['preset']          = (string) ( $req['preset'] ?? '' );
            $audit_details['include_content'] = ! empty( $req['include_content'] );
            PressHub_AI_Audit_Logger::log( 'logs_exported', 'logs', '', $audit_details );
        }
        if ( function_exists( 'set_transient' ) && 'export_pull' !== (string) ( $req['via'] ?? '' ) ) {
            $uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
            if ( $uid > 0 ) {
                set_transient( self::LAST_PREFIX . $uid, $summary, 10 * ( defined( 'MINUTE_IN_SECONDS' ) ? MINUTE_IN_SECONDS : 60 ) );
            }
        }

        return $summary;
    }

    private static function audit_refused( string $code, string $message, array $raw ): void {
        if ( ! class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            return;
        }
        PressHub_AI_Audit_Logger::log(
            'logs_export_refused',
            'logs',
            '',
            [
                'reason_code'   => sanitize_key( $code ),
                'reason'        => sanitize_text_field( $message ),
                'post_id'       => isset( $raw['post_id'] ) ? absint( $raw['post_id'] ) : 0,
                'research_date' => isset( $raw['research_date'] ) ? sanitize_text_field( (string) $raw['research_date'] ) : '',
                'from_local'    => isset( $raw['from_local'] ) ? sanitize_text_field( (string) $raw['from_local'] ) : '',
                'to_local'      => isset( $raw['to_local'] ) ? sanitize_text_field( (string) $raw['to_local'] ) : '',
            ]
        );
    }

    // ------------------------------------------------------------------
    // Context for Post ID / Research date filters.
    // ------------------------------------------------------------------

    private static function build_context( array $req ): array {
        $ctx = [
            'post_ids'       => [],
            'range_post_ids' => [],
            'record_ids'     => [],
            'trace_ids'      => [],
            'posts'          => [],
            'research'       => null,
        ];
        $post_id = (int) $req['post_id'];
        $date    = (string) $req['research_date'];
        $post_ids = array_values( array_unique( array_map( 'intval', array_filter( (array) ( $req['post_ids'] ?? [] ) ) ) ) );

        if ( ! empty( $post_ids ) ) {
            $ctx['post_ids'] = $post_id > 0 ? [ $post_id ] : $post_ids;
        } elseif ( $post_id > 0 ) {
            $ctx['post_ids'][] = $post_id;
        } elseif ( '' !== $date ) {
            $ctx['post_ids'] = self::research_day_post_ids( $date );
        }
        if ( ! empty( $req['include_posts_in_range'] ) ) {
            $ctx['range_post_ids'] = self::range_post_ids( $req );
        }

        if ( '' !== $date ) {
            $ctx['research'] = self::research_day_context( $date, $post_id );
            if ( $post_id <= 0 && empty( $post_ids ) ) {
                $ctx['post_ids'] = array_values( array_unique( array_merge( $ctx['post_ids'], $ctx['research']['post_ids'] ) ) );
            }
        }

        $record_ids = [];
        $trace_ids  = [];
        foreach ( $ctx['post_ids'] as $pid ) {
            $link = self::post_links( (int) $pid );
            $record_ids = array_merge( $record_ids, $link['record_ids'] );
            $trace_ids  = array_merge( $trace_ids, $link['trace_ids'] );
        }
        if ( is_array( $ctx['research'] ) ) {
            $record_ids = array_merge( $record_ids, $ctx['research']['record_ids'] );
            $trace_ids  = array_merge( $trace_ids, $ctx['research']['trace_ids'] );
        }
        if ( $post_id > 0 && '' !== $date && is_array( $ctx['research'] ) && ! empty( $ctx['research']['narrow_record_ids'] ) ) {
            $record_ids = $ctx['research']['narrow_record_ids'];
            $trace_ids  = $ctx['research']['narrow_trace_ids'];
        }
        $ctx['record_ids'] = array_values( array_unique( array_map( 'intval', array_filter( $record_ids ) ) ) );
        $ctx['trace_ids']  = array_values( array_unique( array_filter( array_map( 'strval', $trace_ids ) ) ) );
        return $ctx;
    }

    private static function post_links( int $post_id ): array {
        $records = [];
        $meta    = get_post_meta( $post_id, '_presshub_generation_record_ids', true );
        if ( is_array( $meta ) ) {
            $records = array_merge( $records, array_map( 'intval', $meta ) );
        }
        $old = get_post_meta( $post_id, '_generation_record_ids', true );
        if ( is_array( $old ) ) {
            $records = array_merge( $records, array_map( 'intval', $old ) );
        }
        $trace_ids = [];
        $table = class_exists( 'PressHub_AI_Generation_Recorder' ) ? PressHub_AI_Generation_Recorder::get_table_name() : '';
        if ( '' !== $table && self::table_exists( $table ) ) {
            global $wpdb;
            if ( isset( $wpdb ) && is_object( $wpdb ) ) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, trace_id FROM {$table} WHERE post_id = %d ORDER BY id ASC", $post_id ), ARRAY_A );
                foreach ( is_array( $rows ) ? $rows : [] as $row ) {
                    $records[] = (int) ( $row['id'] ?? 0 );
                    if ( ! empty( $row['trace_id'] ) ) {
                        $trace_ids[] = (string) $row['trace_id'];
                    }
                }
                $records = array_values( array_unique( array_filter( $records ) ) );
                if ( ! empty( $records ) ) {
                    $in = implode( ',', array_map( 'intval', $records ) );
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- comma list of ints.
                    $trows = $wpdb->get_results( "SELECT id, trace_id FROM {$table} WHERE id IN ({$in}) ORDER BY id ASC", ARRAY_A );
                    foreach ( is_array( $trows ) ? $trows : [] as $row ) {
                        if ( ! empty( $row['trace_id'] ) ) {
                            $trace_ids[] = (string) $row['trace_id'];
                        }
                    }
                }
                $trace_ids = array_values( array_unique( array_filter( $trace_ids ) ) );
                if ( ! empty( $trace_ids ) ) {
                    $quoted = array_map( static function ( $t ) use ( $wpdb ) {
                        return $wpdb->prepare( '%s', $t );
                    }, $trace_ids );
                    $in = implode( ',', $quoted );
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- trace ids prepared above.
                    $same = $wpdb->get_results( "SELECT id, trace_id FROM {$table} WHERE trace_id IN ({$in}) ORDER BY id ASC", ARRAY_A );
                    foreach ( is_array( $same ) ? $same : [] as $row ) {
                        $records[] = (int) ( $row['id'] ?? 0 );
                        if ( ! empty( $row['trace_id'] ) ) {
                            $trace_ids[] = (string) $row['trace_id'];
                        }
                    }
                }
            }
        }
        return [
            'record_ids' => array_values( array_unique( array_filter( $records ) ) ),
            'trace_ids'  => array_values( array_unique( $trace_ids ) ),
        ];
    }

    private static function research_day_context( string $date, int $narrow_post = 0 ): array {
        $run = class_exists( 'PressHub_AI_Research_Articles' ) ? PressHub_AI_Research_Articles::get_run_state( $date ) : null;
        $ledger = [];
        if ( class_exists( 'PressHub_AI_Research_Topic_Selector' ) && method_exists( 'PressHub_AI_Research_Topic_Selector', 'get_ledger' ) ) {
            foreach ( (array) PressHub_AI_Research_Topic_Selector::get_ledger() as $entry ) {
                if ( is_array( $entry ) && (string) ( $entry['date'] ?? '' ) === $date ) {
                    $ledger[] = $entry;
                }
            }
        }
        $post_ids = self::research_day_post_ids( $date );
        $record_ids = [];
        $trace_ids  = [];
        if ( is_array( $run ) ) {
            foreach ( (array) ( $run['topics'] ?? [] ) as $topic ) {
                if ( is_array( $topic ) ) {
                    foreach ( (array) ( $topic['generation_record_ids'] ?? [] ) as $rid ) {
                        $record_ids[] = (int) $rid;
                    }
                }
            }
        }
        foreach ( $post_ids as $pid ) {
            $link = self::post_links( (int) $pid );
            $record_ids = array_merge( $record_ids, $link['record_ids'] );
            $trace_ids  = array_merge( $trace_ids, $link['trace_ids'] );
        }
        // Research-kind records created in the day with the date in config/inputs.
        $table = class_exists( 'PressHub_AI_Generation_Recorder' ) ? PressHub_AI_Generation_Recorder::get_table_name() : '';
        $day_start = $date . ' 00:00:00';
        $day_end   = $date . ' 23:59:59';
        $narrow_records = [];
        $narrow_traces  = [];
        if ( '' !== $table && self::table_exists( $table ) ) {
            $offset = 0;
            while ( true ) {
                global $wpdb;
                if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
                    break;
                }
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, trace_id, kind, post_id, config_json, inputs_json FROM {$table} WHERE created_at >= %s AND created_at <= %s ORDER BY id ASC LIMIT %d OFFSET %d", $day_start, $day_end, self::BATCH_SIZE, $offset ), ARRAY_A );
                if ( ! is_array( $rows ) || empty( $rows ) ) {
                    break;
                }
                foreach ( $rows as $row ) {
                    $kind = (string) ( $row['kind'] ?? '' );
                    $is_research_kind = ( 0 === strpos( $kind, 'research_' ) || 0 === strpos( $kind, 'journalist_' ) );
                    $has_date = false;
                    if ( $is_research_kind ) {
                        $combined = (string) ( $row['config_json'] ?? '' ) . ' ' . (string) ( $row['inputs_json'] ?? '' );
                        $has_date = ( false !== strpos( $combined, '"' . $date . '"' ) );
                    }
                    if ( $is_research_kind && ( $has_date || (int) ( $row['post_id'] ?? 0 ) === $narrow_post ) ) {
                        $narrow_records[] = (int) $row['id'];
                        if ( ! empty( $row['trace_id'] ) ) {
                            $narrow_traces[] = (string) $row['trace_id'];
                        }
                    }
                }
                if ( count( $rows ) < self::BATCH_SIZE ) {
                    break;
                }
                $offset += self::BATCH_SIZE;
            }
        }
        if ( $narrow_post > 0 ) {
            $link = self::post_links( $narrow_post );
            $narrow_records = array_values( array_unique( array_merge( $narrow_records, $link['record_ids'] ) ) );
            $narrow_traces  = array_values( array_unique( array_merge( $narrow_traces, $link['trace_ids'] ) ) );
            $post_ids = in_array( $narrow_post, $post_ids, true ) ? [ $narrow_post ] : [ $narrow_post ];
        } else {
            $record_ids = array_values( array_unique( array_merge( $record_ids, $narrow_records ) ) );
            $trace_ids  = array_values( array_unique( array_merge( $trace_ids, $narrow_traces ) ) );
        }
        return [
            'date'           => $date,
            'run'            => is_array( $run ) ? $run : null,
            'ledger'         => $ledger,
            'post_ids'       => $post_ids,
            'record_ids'     => array_values( array_unique( array_map( 'intval', array_filter( $record_ids ) ) ) ),
            'trace_ids'      => array_values( array_unique( array_filter( array_map( 'strval', $trace_ids ) ) ) ),
            'narrow_record_ids' => array_values( array_unique( array_filter( $narrow_records ) ) ),
            'narrow_trace_ids'  => array_values( array_unique( array_filter( $narrow_traces ) ) ),
        ];
    }

    // ------------------------------------------------------------------
    // Producers.
    // ------------------------------------------------------------------

    private static function produce_app_log( array $req, array $ctx, callable $add, array $plan ): array {
        $info = self::app_log_files_info();
        if ( ! empty( $info['problem'] ) ) {
            return [ 'status' => 'unreadable', 'notes' => [ (string) $info['problem']['message'] ], 'problems' => [ $info['problem'] ] ];
        }
        if ( empty( $info['files'] ) ) {
            return [ 'status' => 'no_file', 'notes' => [ __( 'No application log file exists yet.', 'presshub-ai-editor' ) ], 'availability' => self::availability( 'app' ) ];
        }
        $notes = [];
        $problems = [];
        $orphans = 0;
        $orphan_samples = [];
        $sampling = ! self::filters_active( $req );
        $filtered_out = 0;
        foreach ( $info['files'] as $file_info ) {
            $path = (string) ( $file_info['path'] ?? '' );
            $label = (string) ( $file_info['label'] ?? 'app' );
            $fh = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read-only stream of a plugin-owned log file.
            if ( ! $fh ) {
                $problems[] = [ 'part' => 'app_log', 'code' => 'app_log_unreadable', 'message' => sprintf( /* translators: %s: file label. */ __( 'Could not read %s.', 'presshub-ai-editor' ), $label ) ];
                continue;
            }
            $line_no = 0;
            $current = null;
            $after_timestamped = false;
            $pending_blanks = 0;
            while ( ( $line = fgets( $fh ) ) !== false ) {
                $line_no++;
                $line = rtrim( $line, "\r\n" );
                if ( '' === trim( $line ) ) {
                    if ( null !== $current ) {
                        $pending_blanks++;
                    }
                    continue;
                }
                if ( ! preg_match( '/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) UTC\]\s+\[([A-Z]+)\]/', $line, $m ) ) {
                    if ( null !== $current ) {
                        for ( $b = 0; $b < $pending_blanks; $b++ ) {
                            $current['continuation_lines'][] = '';
                        }
                        $pending_blanks = 0;
                        $current['continuation_lines'][] = $line;
                    } elseif ( ! $after_timestamped ) {
                        // A timestamp-less line before any entry in this file has no parent to attach to.
                        $orphans++;
                        if ( $sampling && count( $orphan_samples ) < self::UNPARSED_SAMPLE_LIMIT ) {
                            $orphan_samples[] = [ 'source' => $label, 'line' => $line ];
                        }
                    }
                    // Otherwise it is a continuation of an excluded (out of range / filtered) entry.
                    continue;
                }
                if ( null !== $current ) {
                    if ( ! $add( $current ) ) {
                        fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- read-only stream.
                        break 2;
                    }
                    $current = null;
                }
                $after_timestamped = true;
                $pending_blanks = 0;
                $ts = $m[1];
                if ( $ts < $req['from_utc'] || $ts > $req['to_utc'] ) {
                    continue;
                }
                if ( ! self::log_line_matches_filter( $line, $req, $ctx ) ) {
                    $filtered_out++;
                    continue;
                }
                $trace = '';
                if ( preg_match( '/\[(tr_[A-Za-z0-9_.\-]+)\]/', $line, $tm ) ) {
                    $trace = $tm[1];
                }
                $current = [
                    'timestamp_utc'      => self::iso_utc_from_utc( $ts ),
                    'level'              => $m[2],
                    'trace_id'           => $trace,
                    'source'             => $label,
                    'line'               => $line,
                    'continuation_lines' => [],
                ];
            }
            if ( null !== $current ) {
                if ( ! $add( $current ) ) {
                    fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- read-only stream.
                    break;
                }
            }
            fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- read-only stream.
        }
        if ( $orphans > 0 ) {
            if ( ! $sampling ) {
                $notes[] = sprintf( /* translators: %d: lines. */ __( '%d log lines had no timestamp and were left out because a post or research filter is active.', 'presshub-ai-editor' ), $orphans );
            } elseif ( $orphans > count( $orphan_samples ) ) {
                $notes[] = sprintf( /* translators: 1: total lines, 2: kept samples. */ __( '%1$d log lines had no timestamp (not limited to the time window); the first %2$d were kept in unparsed_samples.', 'presshub-ai-editor' ), $orphans, count( $orphan_samples ) );
            } else {
                $notes[] = sprintf( /* translators: %d: lines. */ __( '%d log lines had no timestamp (not limited to the time window) and were kept in unparsed_samples.', 'presshub-ai-editor' ), $orphans );
            }
        }
        if ( $filtered_out > 0 ) {
            $notes[] = sprintf( /* translators: %d: lines. */ __( '%d log lines were outside the filters and were not included.', 'presshub-ai-editor' ), $filtered_out );
        }
        return [
            'status'       => empty( $problems ) ? 'ok' : 'partial',
            'notes'        => $notes,
            'problems'     => $problems,
            'availability' => self::availability( 'app' ),
            'extra'        => [ 'unparsed_samples' => self::deep_mask_strip( $orphan_samples ) ],
        ];
    }

    private static function produce_wp_debug_log( array $req, array $ctx, callable $add, array $plan ): array {
        $dbg = self::debug_log_info();
        if ( 'disabled_by_site' === $dbg['status'] ) {
            return [ 'status' => 'disabled_by_site', 'notes' => [ __( 'WordPress debug logging is off (WP_DEBUG_LOG is not enabled), so there is no debug.log to export.', 'presshub-ai-editor' ) ] ];
        }
        if ( 'unreadable' === $dbg['status'] ) {
            return [ 'status' => 'unreadable', 'notes' => [ __( 'WordPress debug.log cannot be read.', 'presshub-ai-editor' ) ], 'problems' => [ [ 'part' => 'wp_debug_log', 'code' => 'debug_log_unreadable', 'message' => __( 'WordPress debug.log cannot be read.', 'presshub-ai-editor' ) ] ] ];
        }
        if ( 'no_file' === $dbg['status'] || empty( $dbg['path'] ) ) {
            return [ 'status' => 'no_file', 'notes' => [ __( 'WordPress debug.log is enabled but no file exists yet.', 'presshub-ai-editor' ) ] ];
        }
        $fh = @fopen( (string) $dbg['path'], 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read-only stream of WordPress debug.log.
        if ( ! $fh ) {
            return [ 'status' => 'unreadable', 'notes' => [ __( 'WordPress debug.log cannot be opened.', 'presshub-ai-editor' ) ], 'problems' => [ [ 'part' => 'wp_debug_log', 'code' => 'debug_log_unreadable', 'message' => __( 'WordPress debug.log cannot be opened.', 'presshub-ai-editor' ) ] ] ];
        }
        $unparsed = 0;
        $filtered_unparsed = 0;
        $matched  = 0;
        $filter_active = self::filters_active( $req );
        $current  = null;
        $after_timestamped = false;
        $pending_blanks = 0;
        while ( ( $line = fgets( $fh ) ) !== false ) {
            $line = rtrim( $line, "\r\n" );
            if ( '' === trim( $line ) ) {
                if ( null !== $current ) {
                    $pending_blanks++;
                }
                continue;
            }
            if ( ! preg_match( '/^\[(\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2}) UTC\]/', $line, $m ) ) {
                if ( null !== $current ) {
                    for ( $b = 0; $b < $pending_blanks; $b++ ) {
                        $current['continuation_lines'][] = '';
                    }
                    $pending_blanks = 0;
                    $current['continuation_lines'][] = $line;
                } elseif ( ! $after_timestamped ) {
                    if ( $filter_active ) {
                        $filtered_unparsed++;
                    } else {
                        $unparsed++;
                    }
                }
                continue;
            }
            if ( null !== $current ) {
                if ( ! $add( $current ) ) {
                    $current = null;
                    break;
                }
                $current = null;
            }
            $after_timestamped = true;
            $pending_blanks = 0;
            $dt = DateTimeImmutable::createFromFormat( '!d-M-Y H:i:s', $m[1], new DateTimeZone( 'UTC' ) );
            $dt_errors = DateTimeImmutable::getLastErrors();
            $dt_valid = false !== $dt && ( false === $dt_errors || ( 0 === (int) ( $dt_errors['warning_count'] ?? 0 ) && 0 === (int) ( $dt_errors['error_count'] ?? 0 ) ) );
            if ( ! $dt_valid ) {
                // A malformed or impossible timestamp (e.g. 31-Feb, which PHP would roll over) is unparseable like a leading orphan: under a filter leave it out with the count note instead of cutting (#612/#614).
                if ( $filter_active ) {
                    $filtered_unparsed++;
                } else {
                    $unparsed++;
                }
                continue;
            }
            $ts = $dt->format( 'Y-m-d H:i:s' );
            if ( $ts < $req['from_utc'] || $ts > $req['to_utc'] ) {
                continue;
            }
            if ( ! self::log_line_matches_filter( $line, $req, $ctx ) ) {
                continue;
            }
            $matched++;
            $current = [
                'timestamp_utc'      => self::iso_utc_from_utc( $ts ),
                'line'               => $line,
                'continuation_lines' => [],
            ];
        }
        if ( null !== $current ) {
            $add( $current );
        }
        fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- read-only stream.
        return [
            'status' => 'ok',
            'notes'  => array_filter( [
                $matched > 0 ? '' : __( 'WordPress debug.log has no lines in the chosen range.', 'presshub-ai-editor' ),
                $filtered_unparsed > 0 ? sprintf( /* translators: %d: lines. */ __( '%d debug.log lines had no parseable timestamp and were left out because a post or research filter is active.', 'presshub-ai-editor' ), $filtered_unparsed ) : '',
                $unparsed > 0 ? sprintf( /* translators: %d: lines. */ __( '%d debug.log lines had no parseable timestamp and were not included.', 'presshub-ai-editor' ), $unparsed ) : '',
            ] ),
            'cuts'   => $unparsed > 0 ? [ [ 'part' => 'wp_debug_log', 'reason' => 'unparsed_lines', 'count' => $unparsed, 'note' => __( 'debug.log lines without a parseable timestamp were left out.', 'presshub-ai-editor' ) ] ] : [],
        ];
    }

    private static function produce_token_log( array $req, array $ctx, callable $add, array $plan ): array {
        return self::produce_db_part( 'token_log', class_exists( 'PressHub_AI_Token_Logger' ) ? PressHub_AI_Token_Logger::get_table_name() : '', $req, $ctx, $add, static function ( array $row ) use ( $req, $ctx ) : ?array {
            if ( ! self::db_row_matches_filter( $row, $req, $ctx, 'token' ) ) {
                return null;
            }
            if ( isset( $row['metadata'] ) && is_string( $row['metadata'] ) && '' !== $row['metadata'] ) {
                $decoded = json_decode( $row['metadata'], true );
                $row['metadata'] = is_array( $decoded ) ? $decoded : $row['metadata'];
            }
            $meta = is_array( $row['metadata'] ?? null ) ? $row['metadata'] : [];
            $action = trim( (string) ( $row['action_trigger'] ?? '' ) );
            if ( '' === $action ) {
                foreach ( [ 'action', 'action_trigger' ] as $k ) {
                    if ( isset( $meta[ $k ] ) && is_scalar( $meta[ $k ] ) && '' !== trim( (string) $meta[ $k ] ) ) {
                        $action = trim( (string) $meta[ $k ] );
                        break;
                    }
                }
            }
            $row['action_trigger'] = $action;
            $row['action']         = $action;
            $row['timestamp_utc']  = self::iso_utc_from_local( (string) ( $row['created_at'] ?? '' ) );
            return $row;
        }, [ 'trace_id' ] );
    }

    private static function produce_audit_log( array $req, array $ctx, callable $add, array $plan ): array {
        return self::produce_db_part( 'audit_log', class_exists( 'PressHub_AI_Audit_Logger' ) ? PressHub_AI_Audit_Logger::get_table_name() : '', $req, $ctx, $add, static function ( array $row ) use ( $req, $ctx ) : ?array {
            if ( isset( $row['details'] ) && is_string( $row['details'] ) && '' !== $row['details'] ) {
                $decoded = json_decode( $row['details'], true );
                $row['details'] = is_array( $decoded ) ? $decoded : $row['details'];
            }
            if ( ! self::db_row_matches_filter( $row, $req, $ctx, 'audit' ) ) {
                return null;
            }
            $row['timestamp_utc'] = self::iso_utc_from_local( (string) ( $row['created_at'] ?? '' ) );
            return $row;
        }, [ 'event_type', 'entity_type', 'entity_id' ] );
    }

    private static function produce_generation_records( array $req, array $ctx, callable $add, array $plan ): array {
        $json_cols = [
            'config_json'    => 'config',
            'inputs_json'    => 'inputs',
            'memory_json'    => 'memory',
            'tts_json'       => 'tts',
            'tts_calls_json' => 'tts_calls',
            'usage_json'     => 'usage',
        ];
        return self::produce_db_part( 'generation_records', class_exists( 'PressHub_AI_Generation_Recorder' ) ? PressHub_AI_Generation_Recorder::get_table_name() : '', $req, $ctx, $add, static function ( array $row ) use ( $req, $ctx, $json_cols ) : ?array {
            if ( ! self::db_row_matches_filter( $row, $req, $ctx, 'generation' ) ) {
                return null;
            }
            foreach ( $json_cols as $col => $key ) {
                $raw = (string) ( $row[ $col ] ?? '' );
                $decoded = '' === $raw ? null : json_decode( $raw, true );
                $row[ $key ] = is_array( $decoded ) ? $decoded : ( 'tts' === $key ? null : ( '' === $raw ? [] : $decoded ) );
                unset( $row[ $col ] );
            }
            foreach ( [ 'id', 'post_id', 'duration_ms' ] as $int_key ) {
                if ( isset( $row[ $int_key ] ) ) {
                    $row[ $int_key ] = (int) $row[ $int_key ];
                }
            }
            $row['prompt_versions'] = (array) ( $row['config']['prompt_versions'] ?? [] );
            $row['timestamp_utc'] = self::iso_utc_from_local( (string) ( $row['created_at'] ?? '' ) );
            if ( empty( $req['include_content'] ) ) {
                $row['system_prompt']  = null;
                $row['user_prompt']    = null;
                $row['response_text']  = null;
                $row['content_omitted'] = true;
            }
            return $row;
        }, [ 'kind', 'trace_id' ], static function ( array $row ) use ( $req, $ctx ) : bool {
            $filters = self::filters_active( $req );
            if ( ! $filters ) {
                return true;
            }
            $id = (int) ( $row['id'] ?? 0 );
            if ( in_array( $id, $ctx['record_ids'], true ) ) {
                return true;
            }
            if ( ! empty( $row['trace_id'] ) && in_array( (string) $row['trace_id'], $ctx['trace_ids'], true ) ) {
                return true;
            }
            return ! empty( $row['post_id'] ) && in_array( (int) $row['post_id'], $ctx['post_ids'], true );
        } );
    }

    private static function produce_qa_reviews( array $req, array $ctx, callable $add, array $plan ): array {
        return self::produce_db_part( 'qa_reviews', class_exists( 'PressHub_AI_QA_Review_Store' ) ? PressHub_AI_QA_Review_Store::get_table_name() : '', $req, $ctx, $add, static function ( array $row ) use ( $req, $ctx ) : ?array {
            if ( ! self::db_row_matches_filter( $row, $req, $ctx, 'qa' ) ) {
                return null;
            }
            if ( isset( $row['details_json'] ) && '' !== (string) $row['details_json'] ) {
                $decoded = json_decode( (string) $row['details_json'], true );
                $row['details'] = is_array( $decoded ) ? $decoded : [];
            } else {
                $row['details'] = [];
            }
            unset( $row['details_json'] );
            foreach ( [ 'id', 'post_id', 'user_id', 'override_user_id', 'editorial_score', 'editorial_threshold', 'seo_score', 'seo_threshold' ] as $k ) {
                if ( isset( $row[ $k ] ) ) {
                    $row[ $k ] = (int) $row[ $k ];
                }
            }
            $details = is_array( $row['details'] ?? null ) ? $row['details'] : [];
            $checks  = isset( $details['checks'] ) && is_array( $details['checks'] ) ? $details['checks'] : [];
            $d_ed    = isset( $checks['editorial'] ) && is_array( $checks['editorial'] ) ? $checks['editorial'] : ( isset( $details['editorial'] ) && is_array( $details['editorial'] ) ? $details['editorial'] : [] );
            $d_lg    = isset( $checks['legal'] ) && is_array( $checks['legal'] ) ? $checks['legal'] : ( isset( $details['legal'] ) && is_array( $details['legal'] ) ? $details['legal'] : [] );
            $d_seo   = isset( $checks['seo'] ) && is_array( $checks['seo'] ) ? $checks['seo'] : ( isset( $details['seo'] ) && is_array( $details['seo'] ) ? $details['seo'] : [] );

            $trigger = trim( (string) ( $row['trigger_type'] ?? '' ) );
            if ( '' === $trigger && isset( $details['trigger'] ) && is_scalar( $details['trigger'] ) ) {
                $trigger = trim( (string) $details['trigger'] );
            }
            $ed_result = self::qa_check_value( $row['editorial_result'] ?? '', $d_ed['result'] ?? '' );
            $lg_result = self::qa_check_value( $row['legal_result'] ?? '', $d_lg['result'] ?? '' );
            $seo_result = self::qa_check_value( $row['seo_result'] ?? '', $d_seo['result'] ?? '' );
            $ed_score  = self::qa_int_value( $row['editorial_score'] ?? null, $d_ed['score'] ?? null );
            $ed_thresh = self::qa_int_value( $row['editorial_threshold'] ?? null, $d_ed['threshold'] ?? null );
            $seo_score = self::qa_int_value( $row['seo_score'] ?? null, $d_seo['score'] ?? null );
            $seo_thresh = self::qa_int_value( $row['seo_threshold'] ?? null, $d_seo['threshold'] ?? null );
            $lg_risk   = trim( (string) ( $row['legal_risk'] ?? '' ) );
            if ( '' === $lg_risk && isset( $d_lg['risk'] ) && is_scalar( $d_lg['risk'] ) ) {
                $lg_risk = trim( (string) $d_lg['risk'] );
            }

            // Keep the stored flat columns untouched so a store/details disagreement stays visible;
            // the normalized trigger and nested blocks carry the merged values.
            $row['trigger']              = $trigger;
            $row['editorial']            = [ 'result' => $ed_result, 'score' => $ed_score, 'threshold' => $ed_thresh ];
            $row['legal']                = [ 'result' => $lg_result, 'risk' => $lg_risk ];
            $row['seo']                  = [ 'result' => $seo_result, 'score' => $seo_score, 'threshold' => $seo_thresh ];
            $row['timestamp_utc']        = self::iso_utc_from_local( (string) ( $row['created_at'] ?? '' ) );
            return $row;
        } );
    }

    private static function produce_db_part( string $part, string $table, array $req, array $ctx, callable $add, callable $transform, array $extra_filter_keys = [], ?callable $row_filter = null ): array {
        if ( '' === $table || ! self::table_exists( $table ) ) {
            return [ 'status' => 'unreadable', 'notes' => [ sprintf( /* translators: %s: part. */ __( '%s table is missing or not installed.', 'presshub-ai-editor' ), $part ) ], 'problems' => [ [ 'part' => $part, 'code' => 'table_missing', 'message' => sprintf( /* translators: %s: part. */ __( '%s table is missing or not installed.', 'presshub-ai-editor' ), $part ) ] ] ];
        }
        $availability = self::availability_table( $part, $table );
        $filtered_out = 0;
        $offset = 0;
        $problems = [];
        while ( true ) {
            global $wpdb;
            if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
                $problems[] = [ 'part' => $part, 'code' => 'db_unavailable', 'message' => __( 'The database is not available.', 'presshub-ai-editor' ) ];
                break;
            }
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
            $sql = $wpdb->prepare( "SELECT * FROM {$table} WHERE created_at >= %s AND created_at <= %s ORDER BY id ASC LIMIT %d OFFSET %d", $req['from_local_sql'], $req['to_local_sql'], self::BATCH_SIZE, $offset );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
            $rows = $wpdb->get_results( $sql, ARRAY_A );
            if ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) {
                $problems[] = [ 'part' => $part, 'code' => 'table_unreadable', 'message' => __( 'Database read failed.', 'presshub-ai-editor' ) ];
                if ( property_exists( $wpdb, 'last_error' ) ) {
                    $wpdb->last_error = '';
                }
                break;
            }
            if ( ! is_array( $rows ) || empty( $rows ) ) {
                break;
            }
            foreach ( $rows as $row ) {
                if ( null !== $row_filter && ! $row_filter( $row ) ) {
                    $filtered_out++;
                    continue;
                }
                $item = $transform( $row );
                if ( null === $item ) {
                    $filtered_out++;
                    continue;
                }
                if ( ! $add( $item ) ) {
                    break 2;
                }
            }
            if ( count( $rows ) < self::BATCH_SIZE ) {
                break;
            }
            $offset += self::BATCH_SIZE;
        }
        $notes = [];
        if ( $filtered_out > 0 ) {
            $notes[] = sprintf( /* translators: %d: rows. */ __( '%d rows were outside the post/trace filter and were not included.', 'presshub-ai-editor' ), $filtered_out );
        }
        return [
            'status'       => empty( $problems ) ? 'ok' : 'partial',
            'notes'        => $notes,
            'problems'     => $problems,
            'availability' => $availability,
            'cuts'         => $filtered_out > 0 ? [ [ 'part' => $part, 'reason' => 'post_filter', 'count' => $filtered_out, 'note' => __( 'Rows outside the chosen post/trace filter were left out.', 'presshub-ai-editor' ) ] ] : [],
        ];
    }

    private static function produce_prompt_templates( array $req, array $ctx, callable $add, array $plan, bool $trusted_pull = false ): array {
        $notes = [];
        $problems = [];
        $status = 'ok';
        if ( class_exists( 'PressHub_AI_Prompt_Versions' ) ) {
            $versions_table = PressHub_AI_Prompt_Versions::versions_table();
            if ( ! self::table_exists( $versions_table ) ) {
                $problems[] = [ 'part' => 'prompt_templates', 'code' => 'prompt_versions_missing', 'message' => __( 'The prompt version history table is missing; current prompts are exported with no_history.', 'presshub-ai-editor' ) ];
                $notes[] = __( 'Prompt version history is unavailable (no_history).', 'presshub-ai-editor' );
            }
            foreach ( PressHub_AI_Prompt_Versions::tracked() as $key => $entry ) {
                $cap = PressHub_AI_Prompt_Versions::capability_for( $key );
                if ( ! $trusted_pull && function_exists( 'current_user_can' ) && ! current_user_can( $cap ) ) {
                    $item = [ 'key' => $key, 'kind' => 'prompt', 'status' => 'skipped', 'reason' => 'capability' ];
                    if ( ! $add( $item ) ) {
                        break;
                    }
                    continue;
                }
                $current = PressHub_AI_Prompt_Versions::current_text( $key );
                $versions_table = PressHub_AI_Prompt_Versions::versions_table();
                $versions = self::table_exists( $versions_table ) ? PressHub_AI_Prompt_Versions::versions( $key ) : [];
                $current_hash = '' !== $current ? md5( $current ) : '';
                $found_current = false;
                $version_rows = [];
                foreach ( $versions as $v ) {
                    if ( (string) ( $v['content_hash'] ?? '' ) === $current_hash ) {
                        $found_current = true;
                    }
                    $used = [];
                    $uses_table = PressHub_AI_Prompt_Versions::uses_table();
                    if ( self::table_exists( $uses_table ) ) {
                        global $wpdb;
                        if ( isset( $wpdb ) && is_object( $wpdb ) ) {
                            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                            $urows = $wpdb->get_results( $wpdb->prepare( "SELECT record_id FROM {$uses_table} WHERE version_id = %d ORDER BY record_id DESC", (int) $v['id'] ), ARRAY_A );
                            foreach ( is_array( $urows ) ? $urows : [] as $urow ) {
                                $used[] = (int) ( $urow['record_id'] ?? 0 );
                            }
                        }
                    }
                    $version_rows[] = [
                        'id'            => (int) $v['id'],
                        'version'       => (int) $v['version'],
                        'content'       => (string) $v['content'],
                        'content_hash'  => (string) $v['content_hash'],
                        'source'        => (string) $v['source'],
                        'restored_from' => (int) $v['restored_from'],
                        'user_id'       => (int) $v['user_id'],
                        'created_at'    => (string) $v['created_at'],
                        'timestamp_utc' => self::iso_utc_from_local( (string) ( $v['created_at'] ?? '' ) ),
                        'used_by_records' => $used,
                    ];
                }
                $item = [
                    'key'              => $key,
                    'kind'             => 'prompt',
                    'label'            => PressHub_AI_Prompt_Versions::label( $key ),
                    'current_text'     => $current,
                    'current_hash'     => $current_hash,
                    'current_version'  => $found_current ? 'in_history' : ( empty( $version_rows ) ? 'no_history' : 'unversioned_current' ),
                    'versions'         => $version_rows,
                ];
                if ( empty( $version_rows ) ) {
                    $notes[] = __( 'Some prompts have no saved version history yet (no_history).', 'presshub-ai-editor' );
                }
                if ( ! $add( $item ) ) {
                    break;
                }
            }
        } else {
            $status = 'unavailable';
            $problems[] = [ 'part' => 'prompt_templates', 'code' => 'prompt_versions_unavailable', 'message' => __( 'Prompt version history is unavailable.', 'presshub-ai-editor' ) ];
        }

        // Shipped prompt files currently on disk (fixed plugin assets/prompts folder only).
        $base = realpath( dirname( __DIR__ ) . '/assets/prompts' );
        if ( false !== $base && is_dir( $base ) ) {
            try {
                $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ) );
                $files = [];
                foreach ( $it as $file ) {
                    if ( ! $file->isFile() || $file->isLink() || 'txt' !== strtolower( $file->getExtension() ) ) {
                        continue;
                    }
                    $real = $file->getRealPath();
                    if ( false === $real || 0 !== strpos( $real, $base . DIRECTORY_SEPARATOR ) ) {
                        continue;
                    }
                    $files[] = $real;
                }
                sort( $files );
                foreach ( $files as $real ) {
                    $rel = ltrim( str_replace( '\\', '/', substr( $real, strlen( $base ) ) ), '/' );
                    $content = @file_get_contents( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- read-only plugin prompt asset.
                    if ( false === $content ) {
                        $problems[] = [ 'part' => 'prompt_templates', 'code' => 'prompt_asset_unreadable', 'message' => sprintf( /* translators: %s: path. */ __( 'Could not read prompt asset %s.', 'presshub-ai-editor' ), $rel ) ];
                        continue;
                    }
                    if ( ! $add( [ 'key' => 'asset:' . $rel, 'kind' => 'shipped_asset', 'path' => $rel, 'hash' => hash( 'sha256', $content ), 'text' => $content, 'history' => 'none (shipped file; past calls are in generation records)' ] ) ) {
                        break;
                    }
                }
            } catch ( Throwable $t ) {
                $problems[] = [ 'part' => 'prompt_templates', 'code' => 'prompt_assets_unreadable', 'message' => __( 'The prompt template folder could not be read.', 'presshub-ai-editor' ) ];
            }
        } else {
            $problems[] = [ 'part' => 'prompt_templates', 'code' => 'prompt_assets_unreadable', 'message' => __( 'The plugin prompt template folder could not be read.', 'presshub-ai-editor' ) ];
        }
        if ( ! empty( $problems ) ) {
            $status = 'partial';
        }
        return [ 'status' => $status, 'notes' => array_values( array_unique( $notes ) ), 'problems' => $problems ];
    }

    private static function produce_settings( array $req, array $ctx, callable $add, array $plan ): array {
        $extra = [ 'secrets_left_out' => [], 'connections' => [] ];
        if ( class_exists( 'PressHub_Settings_Transfer' ) && method_exists( 'PressHub_Settings_Transfer', 'export_data' ) ) {
            $data = PressHub_Settings_Transfer::export_data();
            $extra['secrets_left_out'] = array_values( (array) ( $data['secrets_left_out'] ?? [] ) );
            foreach ( (array) ( $data['options'] ?? [] ) as $key => $value ) {
                if ( ! $add( [ 'key' => (string) $key, 'value' => $value ] ) ) {
                    break;
                }
            }
        } else {
            return [ 'status' => 'unavailable', 'notes' => [ __( 'Settings export is unavailable.', 'presshub-ai-editor' ) ], 'problems' => [ [ 'part' => 'settings', 'code' => 'settings_export_unavailable', 'message' => __( 'Settings export is unavailable.', 'presshub-ai-editor' ) ] ] ];
        }
        $connections = [];
        if ( class_exists( 'PressHub_AI_Provider_Store' ) ) {
            foreach ( (array) PressHub_AI_Provider_Store::get_all( false ) as $prov ) {
                if ( ! is_array( $prov ) ) {
                    continue;
                }
                $safe = [
                    'id'            => (string) ( $prov['id'] ?? '' ),
                    'name'          => (string) ( $prov['name'] ?? '' ),
                    'type'          => (string) ( $prov['type'] ?? '' ),
                    'enabled'       => ! empty( $prov['enabled'] ),
                    'default_model' => (string) ( $prov['default_model'] ?? '' ),
                    'key_configured' => '' !== trim( (string) ( $prov['api_key'] ?? '' ) ),
                ];
                foreach ( [ 'endpoint', 'api_endpoint', 'base_url' ] as $ek ) {
                    if ( isset( $prov[ $ek ] ) && is_scalar( $prov[ $ek ] ) && '' !== trim( (string) $prov[ $ek ] ) ) {
                        $safe['endpoint'] = (string) $prov[ $ek ];
                        break;
                    }
                }
                $connections[] = $safe;
            }
        }
        if ( class_exists( 'PressHub_Connection_Status' ) ) {
            foreach ( (array) PressHub_Connection_Status::all() as $id => $entry ) {
                if ( is_array( $entry ) ) {
                    $connections[] = [
                        'check_id'   => (string) $id,
                        'ok'         => ! empty( $entry['ok'] ),
                        'text'       => (string) ( $entry['text'] ?? '' ),
                        'checked_at' => (int) ( $entry['checked_at'] ?? 0 ),
                        'expires_at' => (int) ( $entry['expires_at'] ?? 0 ),
                    ];
                }
            }
        }
        $extra['connections'] = $connections;
        return [ 'status' => 'ok', 'extra' => $extra ];
    }

    private static function produce_environment( array $req, array $ctx, callable $add, array $plan ): array {
        $items = [];
        $items[] = [ 'key' => 'presshub_version', 'value' => defined( 'PRESSHUB_AI_VERSION' ) ? (string) PRESSHUB_AI_VERSION : '' ];
        $wp_version = '';
        if ( function_exists( 'get_bloginfo' ) ) {
            $wp_version = (string) get_bloginfo( 'version' );
        } elseif ( isset( $GLOBALS['wp_version'] ) ) {
            $wp_version = (string) $GLOBALS['wp_version'];
        }
        $items[] = [ 'key' => 'wordpress_version', 'value' => $wp_version ];
        $items[] = [ 'key' => 'php_version', 'value' => PHP_VERSION ];
        $exts = [];
        foreach ( [ 'intl', 'curl', 'mbstring', 'openssl', 'json', 'zip', 'gd', 'imagick' ] as $ext ) {
            $exts[ $ext ] = extension_loaded( $ext );
        }
        $items[] = [ 'key' => 'php_extensions', 'value' => $exts ];
        $items[] = [ 'key' => 'php_memory_limit', 'value' => (string) ini_get( 'memory_limit' ) ];
        $items[] = [ 'key' => 'php_max_execution_time', 'value' => (string) ini_get( 'max_execution_time' ) ];
        $items[] = [ 'key' => 'database_type', 'value' => defined( 'DB_ENGINE' ) ? (string) DB_ENGINE : 'mysql' ];
        $items[] = [ 'key' => 'site_url', 'value' => function_exists( 'home_url' ) ? (string) home_url() : '' ];
        $items[] = [ 'key' => 'timezone', 'value' => function_exists( 'wp_timezone_string' ) ? (string) wp_timezone_string() : ( function_exists( 'wp_timezone' ) ? wp_timezone()->getName() : 'UTC' ) ];
        $items[] = [ 'key' => 'locale', 'value' => function_exists( 'get_locale' ) ? (string) get_locale() : (string) get_option( 'WPLANG', '' ) ];
        $items[] = [ 'key' => 'wp_debug', 'value' => defined( 'WP_DEBUG' ) && WP_DEBUG ];
        $items[] = [ 'key' => 'wp_debug_log', 'value' => defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ];
        $items[] = [ 'key' => 'disable_wp_cron', 'value' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ];
        $items[] = [ 'key' => 'debug_log_status', 'value' => self::debug_log_info()['status'] ];
        $plugins = [];
        $active = get_option( 'active_plugins', [] );
        if ( is_array( $active ) ) {
            foreach ( $active as $plugin ) {
                $plugin = (string) $plugin;
                $label = $plugin;
                $version = '';
                if ( defined( 'WP_PLUGIN_DIR' ) && function_exists( 'get_file_data' ) ) {
                    $file = WP_PLUGIN_DIR . '/' . $plugin;
                    if ( is_readable( $file ) ) {
                        $data = get_file_data( $file, [ 'Name' => 'Plugin Name', 'Version' => 'Version' ] );
                        if ( ! empty( $data['Name'] ) ) {
                            $label = (string) $data['Name'];
                        }
                        $version = (string) ( $data['Version'] ?? '' );
                    }
                }
                $plugins[] = [ 'name' => $label, 'version' => $version ];
            }
        }
        $items[] = [ 'key' => 'active_plugins', 'value' => $plugins ];
        $theme = [ 'name' => '', 'version' => '' ];
        if ( function_exists( 'wp_get_theme' ) ) {
            $t = wp_get_theme();
            if ( is_object( $t ) ) {
                $theme = [ 'name' => (string) $t->get( 'Name' ), 'version' => (string) $t->get( 'Version' ) ];
            }
        }
        $items[] = [ 'key' => 'active_theme', 'value' => $theme ];
        if ( class_exists( 'PressHub_Setup_Check' ) ) {
            try {
                $items[] = [ 'key' => 'setup_check_problems', 'value' => PressHub_Setup_Check::problems() ];
            } catch ( Throwable $t ) {
                $items[] = [ 'key' => 'setup_check_problems', 'value' => [ 'error' => __( 'Setup Check could not run.', 'presshub-ai-editor' ) ] ];
            }
        }
        if ( class_exists( 'PressHub_Connection_Status' ) ) {
            $cs = [];
            foreach ( (array) PressHub_Connection_Status::all() as $id => $entry ) {
                if ( is_array( $entry ) ) {
                    $cs[] = [ 'check_id' => (string) $id, 'ok' => ! empty( $entry['ok'] ), 'text' => (string) ( $entry['text'] ?? '' ), 'checked_at' => (int) ( $entry['checked_at'] ?? 0 ) ];
                }
            }
            $items[] = [ 'key' => 'connection_status', 'value' => $cs ];
        }
        foreach ( $items as $item ) {
            if ( ! $add( $item ) ) {
                break;
            }
        }
        return [
            'status' => 'ok',
            'extra'  => [ 'debug_log' => [ 'status' => self::debug_log_info()['status'] ] ],
        ];
    }

    private static function produce_cron( array $req, array $ctx, callable $add, array $plan ): array {
        if ( ! function_exists( '_get_cron_array' ) ) {
            return [ 'status' => 'unavailable', 'notes' => [ __( 'WordPress cron functions are not available in this request.', 'presshub-ai-editor' ) ] ];
        }
        $crons = _get_cron_array();
        $rows = 0;
        if ( is_array( $crons ) ) {
            $now = time();
            foreach ( $crons as $timestamp => $hooks ) {
                if ( ! is_array( $hooks ) ) {
                    continue;
                }
                foreach ( $hooks as $hook => $events ) {
                    if ( 0 !== strpos( (string) $hook, 'presshub_' ) ) {
                        continue;
                    }
                    foreach ( (array) $events as $event ) {
                        $args = (array) ( $event['args'] ?? [] );
                        $event_row = [
                            'hook'          => (string) $hook,
                            'next_run_utc'  => gmdate( 'Y-m-d H:i:s', (int) $timestamp ),
                            'next_run_local' => function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i:s', (int) $timestamp ) : gmdate( 'Y-m-d H:i:s', (int) $timestamp ),
                            'schedule'      => (string) ( $event['schedule'] ?? 'single' ),
                            'interval'      => isset( $event['interval'] ) ? (int) $event['interval'] : 0,
                            'overdue'       => (int) $timestamp < $now,
                            'args'          => $args,
                        ];
                        $rows++;
                        if ( ! $add( $event_row ) ) {
                            return [ 'status' => 'ok', 'notes' => [] ];
                        }
                    }
                }
            }
        }
        return [ 'status' => 'ok', 'notes' => $rows > 0 ? [] : [ __( 'No PressHub cron events are scheduled.', 'presshub-ai-editor' ) ] ];
    }

    /**
     * Read-only pipeline snapshot (#601 S2): today's and yesterday's research
     * run states (without evidence_pack blobs), active locks with expiry/TTL,
     * active presshub_ai_ra_sf_* circuit-breaker transients and next PressHub
     * WP-Cron times. Secrets are masked by the exporter.
     */
    private static function produce_pipeline_state( array $req, array $ctx, callable $add, array $plan ): array {
        $now       = time();
        $notes     = [];
        $today     = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', $now ) : gmdate( 'Y-m-d', $now );
        $yesterday = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', $now - ( defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 ) ) : gmdate( 'Y-m-d', $now - 86400 );
        $raw_states = [];
        foreach ( [ $today, $yesterday ] as $date ) {
            $state = get_option( 'presshub_ai_research_articles_run_' . $date, null );
            $state = is_array( $state ) ? $state : null;
            $raw_states[ $date ] = $state;
            if ( ! $add( self::pipeline_run_summary( $date, $state ) ) ) {
                return [ 'status' => 'ok', 'notes' => $notes ];
            }
        }

        // Map hashed lock/breaker option names back to dates and topics from the run states.
        $lock_labels    = [];
        $breaker_labels = [];
        foreach ( $raw_states as $date => $state ) {
            if ( null === $state ) {
                continue;
            }
            foreach ( (array) ( $state['topics'] ?? [] ) as $topic ) {
                if ( ! is_array( $topic ) ) {
                    continue;
                }
                $key = (string) ( $topic['topic_key'] ?? $topic['slug'] ?? '' );
                if ( '' === $key ) {
                    continue;
                }
                if ( class_exists( 'PressHub_AI_Research_Articles' ) && method_exists( 'PressHub_AI_Research_Articles', 'post_lock_option' ) ) {
                    $lock_labels[ PressHub_AI_Research_Articles::post_lock_option( $date, $key ) ] = [ 'date' => $date, 'topic_key' => $key ];
                }
                $slug = (string) ( $topic['slug'] ?? $key );
                $slug = function_exists( 'sanitize_title' ) ? sanitize_title( $slug ) : $slug;
                $slug = function_exists( 'sanitize_key' ) ? sanitize_key( (string) $slug ) : (string) $slug;
                if ( '' !== $slug ) {
                    $breaker_labels[ 'presshub_ai_ra_sf_' . md5( $date . ':' . $slug ) ] = [ 'date' => $date, 'topic_key' => $key ];
                }
            }
        }

        $prefixes = array_merge(
            self::PIPELINE_LOCK_PREFIXES,
            [
                '_transient_' . self::PIPELINE_BREAKER_PREFIX,
                '_transient_timeout_' . self::PIPELINE_BREAKER_PREFIX,
            ]
        );
        $readable = true;
        $option_rows = self::read_pipeline_option_rows( $prefixes, $readable );
        if ( ! $readable ) {
            $notes[] = __( 'Lock and circuit-breaker state could not be read from the options table in this request.', 'presshub-ai-editor' );
        }
        $option_map = [];
        foreach ( $option_rows as $row ) {
            $option_map[ (string) ( $row['option_name'] ?? '' ) ] = $row['option_value'] ?? '';
        }

        $locks = [];
        foreach ( $option_map as $option => $value ) {
            if ( ! self::pipeline_option_has_prefix( (string) $option, self::PIPELINE_LOCK_PREFIXES ) ) {
                continue;
            }
            if ( '' === trim( (string) $value ) ) {
                continue;
            }
            $locks[] = self::pipeline_lock_item( (string) $option, $value, $now, $lock_labels );
        }
        usort( $locks, static function ( $a, $b ) {
            return strcmp( (string) ( $a['option'] ?? '' ), (string) ( $b['option'] ?? '' ) );
        } );
        foreach ( $locks as $lock ) {
            if ( ! $add( $lock ) ) {
                return [ 'status' => 'ok', 'notes' => $notes ];
            }
        }

        $breakers = [];
        $seen_breakers = [];
        foreach ( $option_map as $option => $value ) {
            $option = (string) $option;
            if ( 0 !== strpos( $option, '_transient_' ) || 0 === strpos( $option, '_transient_timeout_' ) ) {
                continue;
            }
            $key = substr( $option, strlen( '_transient_' ) );
            if ( 0 !== strpos( $key, self::PIPELINE_BREAKER_PREFIX ) ) {
                continue;
            }
            $timeout_name = '_transient_timeout_' . $key;
            $expires_at   = isset( $option_map[ $timeout_name ] ) && is_numeric( $option_map[ $timeout_name ] ) ? (int) $option_map[ $timeout_name ] : 0;
            if ( $expires_at > 0 && $expires_at <= $now ) {
                continue;
            }
            $item = [
                'kind'           => 'circuit_breaker',
                'key'            => $key,
                'value'          => self::pipeline_decode_value( $value ),
                'expires_at'     => $expires_at,
                'expires_at_utc' => self::iso_utc_from_ts( $expires_at ),
                'ttl_seconds'    => $expires_at > 0 ? max( 0, $expires_at - $now ) : 0,
                'active'         => true,
                'source'         => 'wp_options',
            ];
            if ( isset( $breaker_labels[ $key ] ) ) {
                $item['date']      = (string) ( $breaker_labels[ $key ]['date'] ?? '' );
                $item['topic_key'] = (string) ( $breaker_labels[ $key ]['topic_key'] ?? '' );
            }
            $breakers[] = $item;
            $seen_breakers[ $key ] = true;
        }
        // With a persistent object cache transients live outside wp_options; read the known
        // date/topic breaker keys through get_transient() only then, so an ordinary WP DB
        // export never touches (or deletes) wp_options transient rows (read-only snapshot #607).
        $external_cache = function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
        if ( $external_cache && function_exists( 'get_transient' ) ) {
            foreach ( $breaker_labels as $key => $label ) {
                if ( isset( $seen_breakers[ $key ] ) ) {
                    continue;
                }
                $transient = get_transient( $key );
                if ( false === $transient ) {
                    continue;
                }
                $breakers[] = [
                    'kind'           => 'circuit_breaker',
                    'key'            => $key,
                    'value'          => self::pipeline_decode_value( $transient ),
                    'expires_at'     => 0,
                    'expires_at_utc' => '',
                    'ttl_seconds'    => 0,
                    'active'         => true,
                    'source'         => 'object_cache',
                    'date'           => (string) ( $label['date'] ?? '' ),
                    'topic_key'      => (string) ( $label['topic_key'] ?? '' ),
                ];
            }
        }
        if ( $external_cache ) {
            $notes[] = __( 'A persistent object cache is active; circuit breakers are read from the object cache for today’s and yesterday’s run topics.', 'presshub-ai-editor' );
        }
        usort( $breakers, static function ( $a, $b ) {
            return strcmp( (string) ( $a['key'] ?? '' ), (string) ( $b['key'] ?? '' ) );
        } );
        foreach ( $breakers as $breaker ) {
            if ( ! $add( $breaker ) ) {
                return [ 'status' => 'ok', 'notes' => $notes ];
            }
        }

        if ( function_exists( '_get_cron_array' ) ) {
            $crons = _get_cron_array();
            $hooks = [];
            if ( is_array( $crons ) ) {
                foreach ( $crons as $timestamp => $entries ) {
                    if ( ! is_array( $entries ) ) {
                        continue;
                    }
                    $timestamp = (int) $timestamp;
                    foreach ( $entries as $hook => $events ) {
                        $hook = (string) $hook;
                        if ( 0 !== strpos( $hook, 'presshub_' ) ) {
                            continue;
                        }
                        $events = is_array( $events ) ? $events : [];
                        if ( ! isset( $hooks[ $hook ] ) ) {
                            $first_event = [];
                            foreach ( $events as $event ) {
                                if ( is_array( $event ) ) {
                                    $first_event = $event;
                                    break;
                                }
                            }
                            $hooks[ $hook ] = [
                                'ts'           => $timestamp,
                                'schedule'     => (string) ( $first_event['schedule'] ?? 'single' ),
                                'args'         => (array) ( $first_event['args'] ?? [] ),
                                'event_count'  => count( $events ),
                            ];
                        } else {
                            if ( $timestamp < $hooks[ $hook ]['ts'] ) {
                                $first_event = [];
                                foreach ( $events as $event ) {
                                    if ( is_array( $event ) ) {
                                        $first_event = $event;
                                        break;
                                    }
                                }
                                $hooks[ $hook ]['ts']       = $timestamp;
                                $hooks[ $hook ]['schedule'] = (string) ( $first_event['schedule'] ?? $hooks[ $hook ]['schedule'] );
                                $hooks[ $hook ]['args']     = (array) ( $first_event['args'] ?? $hooks[ $hook ]['args'] );
                            }
                            $hooks[ $hook ]['event_count'] += count( $events );
                        }
                    }
                }
            }
            uasort( $hooks, static function ( $a, $b ) {
                if ( $a['ts'] === $b['ts'] ) {
                    return 0;
                }
                return $a['ts'] <=> $b['ts'];
            } );
            foreach ( $hooks as $hook => $info ) {
                $item = [
                    'kind'          => 'next_cron',
                    'hook'          => (string) $hook,
                    'next_run_utc'  => self::iso_utc_from_ts( (int) $info['ts'] ),
                    'next_run_local' => function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d H:i:s', (int) $info['ts'] ) : gmdate( 'Y-m-d H:i:s', (int) $info['ts'] ),
                    'schedule'      => (string) $info['schedule'],
                    'event_count'   => (int) $info['event_count'],
                    'overdue'       => (int) $info['ts'] < $now,
                    'args'          => (array) $info['args'],
                ];
                if ( ! $add( $item ) ) {
                    return [ 'status' => 'ok', 'notes' => $notes ];
                }
            }
        } else {
            $notes[] = __( 'WordPress cron functions are not available in this request.', 'presshub-ai-editor' );
        }

        return [ 'status' => 'ok', 'notes' => $notes ];
    }

    /** Summarize one research run state without evidence_pack or other heavy blobs (#601 S2). */
    private static function pipeline_run_summary( string $date, ?array $state ): array {
        $item = [
            'kind'            => 'research_run',
            'date'            => $date,
            'present'         => null !== $state,
            'status'          => '',
            'step'            => '',
            'mode'            => '',
            'attempts'        => 0,
            'post_id'         => 0,
            'topic_key'       => '',
            'last_error'      => '',
            'started_at'      => 0,
            'started_at_utc'  => '',
            'updated_at'      => 0,
            'updated_at_utc'  => '',
            'next_at'         => 0,
            'next_at_utc'     => '',
            'topics'          => [],
        ];
        if ( null === $state ) {
            return $item;
        }
        $item['status']     = (string) ( $state['status'] ?? '' );
        $item['step']       = (string) ( $state['step'] ?? '' );
        $item['mode']       = (string) ( $state['mode'] ?? '' );
        $item['attempts']   = (int) ( $state['attempts'] ?? 0 );
        $item['last_error'] = (string) ( $state['error'] ?? '' );
        foreach ( [ 'started_at', 'updated_at', 'next_at' ] as $key ) {
            $item[ $key ]           = (int) ( $state[ $key ] ?? 0 );
            $item[ $key . '_utc' ]  = self::iso_utc_from_ts( (int) $item[ $key ] );
        }
        $topics = [];
        $first_topic_key = '';
        $first_post_id = 0;
        $active_topic_key = '';
        $active_post_id = 0;
        $last_topic_error = '';
        foreach ( (array) ( $state['topics'] ?? [] ) as $topic ) {
            if ( ! is_array( $topic ) ) {
                continue;
            }
            $key      = (string) ( $topic['topic_key'] ?? $topic['slug'] ?? '' );
            $post_id  = (int) ( $topic['post_id'] ?? 0 );
            $status   = (string) ( $topic['status'] ?? '' );
            $error    = (string) ( $topic['error'] ?? '' );
            $next_at  = (int) ( $topic['next_at'] ?? 0 );
            $topics[] = [
                'topic_key'   => $key,
                'slug'        => (string) ( $topic['slug'] ?? $key ),
                'story_key'   => (string) ( $topic['story_key'] ?? '' ),
                'title'       => (string) ( $topic['title'] ?? '' ),
                'status'      => $status,
                'post_id'     => $post_id,
                'attempts'    => (int) ( $topic['attempts'] ?? 0 ),
                'last_error'  => $error,
                'next_at'     => $next_at,
                'next_at_utc' => self::iso_utc_from_ts( $next_at ),
                'path'        => (string) ( $topic['path'] ?? '' ),
                'fallback'    => ! empty( $topic['fallback'] ),
            ];
            if ( '' === $first_topic_key ) {
                $first_topic_key = $key;
            }
            if ( 0 === $first_post_id && $post_id > 0 ) {
                $first_post_id = $post_id;
            }
            if ( '' === $active_topic_key && ! in_array( $status, [ 'done', 'failed', 'held', 'dropped' ], true ) ) {
                $active_topic_key = $key;
                $active_post_id   = $post_id;
            }
            if ( '' !== $error ) {
                $last_topic_error = $error;
            }
        }
        $item['topics']    = $topics;
        // Top-level fields point at the first non-terminal (queued/running) topic, else the first topic.
        $item['topic_key'] = '' !== $active_topic_key ? $active_topic_key : $first_topic_key;
        $item['post_id']   = '' !== $active_topic_key ? $active_post_id : $first_post_id;
        if ( '' === $item['last_error'] ) {
            $item['last_error'] = $last_topic_error;
        }
        return $item;
    }

    /** Build one normalized lock snapshot item (#601 S2). */
    private static function pipeline_lock_item( string $option, $raw_value, int $now, array $lock_labels ): array {
        $value = self::pipeline_decode_value( $raw_value );
        $expires_at = 0;
        $owner      = '';
        if ( is_array( $value ) ) {
            $expires_at = (int) ( $value['expires_at'] ?? 0 );
            $owner      = (string) ( $value['token'] ?? '' );
        } else {
            $text = is_scalar( $value ) ? (string) $value : '';
            if ( false !== strpos( $text, '|' ) ) {
                list( $exp, $tok ) = explode( '|', $text, 2 );
                $expires_at = (int) $exp;
                $owner      = (string) $tok;
            } elseif ( 0 === strpos( $option, 'presshub_ai_dossier_lock_' ) && false !== strpos( $text, ':' ) ) {
                list( $start, $tok ) = explode( ':', $text, 2 );
                $ttl = class_exists( 'PressHub_AI_Daily_Dossier' ) ? (int) PressHub_AI_Daily_Dossier::LOCK_TTL : 5400;
                $expires_at = (int) $start + $ttl;
                $owner      = (string) $tok;
            } elseif ( 0 === strpos( $option, 'presshub_ai_dossier_lock_' ) && is_numeric( $text ) ) {
                $ttl = class_exists( 'PressHub_AI_Daily_Dossier' ) ? (int) PressHub_AI_Daily_Dossier::LOCK_TTL : 5400;
                $expires_at = (int) $text + $ttl;
            } elseif ( is_numeric( $text ) ) {
                $expires_at = (int) $text;
            } else {
                $owner = $text;
            }
        }
        $item = [
            'kind'           => 'lock',
            'type'           => 'lock',
            'option'         => $option,
            'owner'          => self::mask_pipeline_value( $owner ),
            'expires_at'     => $expires_at,
            'expires_at_utc' => self::iso_utc_from_ts( $expires_at ),
            'ttl_seconds'    => $expires_at > 0 ? max( 0, $expires_at - $now ) : 0,
            'active'         => $expires_at > $now,
        ];
        if ( 'presshub_ai_research_articles_lock' === $option ) {
            $item['type'] = 'research_date';
            if ( preg_match( '/^run_(\d{4}-\d{2}-\d{2})_/', $owner, $m ) ) {
                $item['date'] = $m[1];
            }
        } elseif ( 0 === strpos( $option, 'presshub_ai_journalist_team_lock_' ) ) {
            // Same option row for Research post locks and Journalist History run locks; History only deletes it,
            // so the live lock is always a research post lock (#607 review).
            $item['type'] = 'research_post';
            if ( isset( $lock_labels[ $option ] ) ) {
                $item['date']      = (string) ( $lock_labels[ $option ]['date'] ?? '' );
                $item['topic_key'] = (string) ( $lock_labels[ $option ]['topic_key'] ?? '' );
            }
        } elseif ( 0 === strpos( $option, 'presshub_ai_dossier_lock_' ) ) {
            $item['type'] = 'dossier';
            $item['date'] = substr( $option, strlen( 'presshub_ai_dossier_lock_' ) );
        } elseif ( 'presshub_ai_approval_mailbox_poll_lock' === $option ) {
            $item['type'] = 'approval_mailbox';
        }
        return $item;
    }

    /** Read raw option rows for pipeline_state (production wp_options or test seam). */
    private static function read_pipeline_option_rows( array $prefixes, bool &$readable ): array {
        $readable = true;
        if ( null !== self::$pipeline_options_override ) {
            $rows = call_user_func( self::$pipeline_options_override, $prefixes );
            $rows = is_array( $rows ) ? $rows : [];
        } else {
            global $wpdb;
            if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->options ) || '' === (string) $wpdb->options || ! method_exists( $wpdb, 'get_results' ) ) {
                $readable = false;
                return [];
            }
            $where = [];
            $args  = [];
            foreach ( $prefixes as $prefix ) {
                $where[] = 'option_name LIKE %s';
                $escaped = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $prefix ) : addcslashes( (string) $prefix, '_%\\' );
                $args[]  = $escaped . '%';
            }
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal options table name; LIKE placeholders prepared below.
            $sql = $wpdb->prepare( "SELECT option_name, option_value FROM `{$wpdb->options}` WHERE " . implode( ' OR ', $where ), ...$args );
            $rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
            $rows = is_array( $rows ) ? $rows : [];
        }
        $out = [];
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $name = (string) ( $row['option_name'] ?? '' );
            if ( self::pipeline_option_has_prefix( $name, $prefixes ) ) {
                $out[] = [ 'option_name' => $name, 'option_value' => $row['option_value'] ?? '' ];
            }
        }
        return $out;
    }

    private static function pipeline_option_has_prefix( string $name, array $prefixes ): bool {
        foreach ( $prefixes as $prefix ) {
            if ( 0 === strpos( $name, (string) $prefix ) ) {
                return true;
            }
        }
        return false;
    }

    private static function pipeline_decode_value( $value ) {
        if ( ! is_string( $value ) ) {
            return $value;
        }
        if ( function_exists( 'maybe_unserialize' ) ) {
            return maybe_unserialize( $value );
        }
        if ( 0 === strpos( $value, 'a:' ) || 0 === strpos( $value, 'O:' ) ) {
            $un = @unserialize( $value, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- plain option values only.
            if ( false !== $un ) {
                return $un;
            }
        }
        return $value;
    }

    private static function mask_pipeline_value( string $value ): string {
        if ( '' === $value ) {
            return '';
        }
        if ( class_exists( 'PressHub_AI_Secret_Masker' ) ) {
            return PressHub_AI_Secret_Masker::mask_value( $value );
        }
        return '••••';
    }

    private static function iso_utc_from_ts( int $ts ): string {
        return $ts > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $ts ) : '';
    }

    /** Exact JSON byte overhead added when a repeated group is flushed with count/first/last fields. */
    private static function collapse_repeat_overhead( int $count, string $first_ts, string $last_ts ): int {
        if ( $count < 2 ) {
            return 0;
        }
        $first = wp_json_encode( $first_ts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        $last  = wp_json_encode( $last_ts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        $suffix = ',"repeat_count":' . $count . ',"first_timestamp_utc":' . ( is_string( $first ) ? $first : '""' ) . ',"last_timestamp_utc":' . ( is_string( $last ) ? $last : '""' );
        return strlen( $suffix );
    }

    /** Canonical identity for repeat collapse: ignore id/created_at/timestamp and log-line timestamp prefix. */
    private static function repeat_identity_key( string $part, array $row ): string {
        $copy = $row;
        unset( $copy['id'], $copy['created_at'], $copy['timestamp_utc'], $copy['first_timestamp_utc'], $copy['last_timestamp_utc'], $copy['repeat_count'] );
        if ( 'app_log' === $part ) {
            unset( $copy['source'] );
            if ( isset( $copy['line'] ) && is_string( $copy['line'] ) ) {
                $copy['line'] = (string) preg_replace( '/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC\]\s*/', '', $copy['line'] );
            }
        } elseif ( 'wp_debug_log' === $part ) {
            if ( isset( $copy['line'] ) && is_string( $copy['line'] ) ) {
                $copy['line'] = (string) preg_replace( '/^\[[^\]]+\]\s*/', '', $copy['line'] );
            }
        }
        $canonical = self::canonicalize_repeat_value( $copy );
        $encoded   = wp_json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        return md5( is_string( $encoded ) ? $encoded : serialize( $canonical ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- fallback only when JSON encoding fails.
    }

    private static function canonicalize_repeat_value( $value ) {
        if ( ! is_array( $value ) ) {
            return $value;
        }
        $out = [];
        foreach ( $value as $k => $v ) {
            $out[ $k ] = self::canonicalize_repeat_value( $v );
        }
        $is_list = [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
        if ( ! $is_list ) {
            ksort( $out );
        }
        return $out;
    }

    private static function produce_social_state( array $req, array $ctx, callable $add, array $plan ): array {
        $table = class_exists( 'PressHub_Social_Activator' ) ? PressHub_Social_Activator::get_table_name() : '';
        if ( '' === $table || ! self::table_exists( $table ) ) {
            return [ 'status' => 'unreadable', 'notes' => [ __( 'The social queue table is missing or not installed.', 'presshub-ai-editor' ) ], 'problems' => [ [ 'part' => 'social_state', 'code' => 'social_table_missing', 'message' => __( 'The social queue table is missing or not installed.', 'presshub-ai-editor' ) ] ] ];
        }
        $counts = [];
        $jobs = 0;
        global $wpdb;
        if ( isset( $wpdb ) && is_object( $wpdb ) ) {
            // Counts (bounded batches; no payload).
            $offset = 0;
            $post_filter = self::filters_active( $req );
            while ( true ) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, post_id, platform, status FROM {$table} ORDER BY id ASC LIMIT %d OFFSET %d", self::BATCH_SIZE, $offset ), ARRAY_A );
                if ( ! is_array( $rows ) || empty( $rows ) ) {
                    break;
                }
                foreach ( $rows as $row ) {
                    if ( $post_filter && ! in_array( (int) ( $row['post_id'] ?? 0 ), $ctx['post_ids'], true ) ) {
                        continue;
                    }
                    $platform = (string) ( $row['platform'] ?? '' );
                    $status   = (string) ( $row['status'] ?? '' );
                    $counts[ $platform ]['_total'] = (int) ( $counts[ $platform ]['_total'] ?? 0 ) + 1;
                    $counts[ $platform ][ $status ] = (int) ( $counts[ $platform ][ $status ] ?? 0 ) + 1;
                }
                if ( count( $rows ) < self::BATCH_SIZE ) {
                    break;
                }
                $offset += self::BATCH_SIZE;
            }
            // Jobs in range (no payload/media/metadata/copy).
            $offset = 0;
            while ( true ) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                $sql = $wpdb->prepare( "SELECT id, post_id, platform, engine, status, attempts, scheduled_at, updated_at, created_at, last_error FROM {$table} WHERE created_at >= %s AND created_at <= %s ORDER BY id ASC LIMIT %d OFFSET %d", $req['from_local_sql'], $req['to_local_sql'], self::BATCH_SIZE, $offset );
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
                $rows = $wpdb->get_results( $sql, ARRAY_A );
                if ( ! is_array( $rows ) || empty( $rows ) ) {
                    break;
                }
                foreach ( $rows as $row ) {
                    if ( self::filters_active( $req ) && ! in_array( (int) ( $row['post_id'] ?? 0 ), $ctx['post_ids'], true ) ) {
                        continue;
                    }
                    $keys = [ 'id', 'post_id', 'platform', 'engine', 'status', 'attempts', 'scheduled_at', 'updated_at', 'created_at', 'last_error' ];
                    $item = [];
                    foreach ( $keys as $key ) {
                        if ( array_key_exists( $key, $row ) ) {
                            $item[ $key ] = $row[ $key ];
                        }
                    }
                    $item['timestamp_utc'] = self::iso_utc_from_utc( (string) ( $row['created_at'] ?? '' ) );
                    $jobs++;
                    if ( ! $add( $item ) ) {
                        break 2;
                    }
                }
                if ( count( $rows ) < self::BATCH_SIZE ) {
                    break;
                }
                $offset += self::BATCH_SIZE;
            }
        }
        $worker = [];
        if ( class_exists( 'PressHub_Social_Settings_Storage' ) ) {
            $worker['mode'] = method_exists( 'PressHub_Social_Settings_Storage', 'get_worker_mode' ) ? PressHub_Social_Settings_Storage::get_worker_mode() : '';
        }
        $last_seen = (int) get_option( 'presshub_social_worker_last_seen', 0 );
        $worker['last_seen'] = $last_seen > 0 ? gmdate( 'c', $last_seen ) : '';
        $sessions = get_option( 'presshub_social_worker_sessions', [] );
        $present = [];
        if ( is_array( $sessions ) ) {
            foreach ( $sessions as $platform => $session ) {
                $present[ (string) $platform ] = ! empty( $session );
            }
        }
        $worker['sessions_present'] = $present;
        if ( ! $add( [ 'kind' => 'worker', 'worker' => $worker, 'counts' => $counts ] ) ) {
            // Max size hit on worker item; still record part partial via writer.
        }
        return [
            'status'       => 'ok',
            'availability' => self::availability_table( 'social_state', $table ),
            'extra'        => [ 'counts' => $counts ],
        ];
    }

    private static function produce_post_details( array $req, array $ctx, callable $add, array $plan, bool $trusted_pull = false ): array {
        $post_ids = self::post_details_ids( $req, $ctx );
        if ( empty( $post_ids ) ) {
            $note = ! empty( $req['include_posts_in_range'] ) ? __( 'No post matched.', 'presshub-ai-editor' ) : __( 'No Post ID or Research date was chosen.', 'presshub-ai-editor' );
            return [ 'status' => 'skipped', 'notes' => [ $note ] ];
        }
        $problems = [];
        $base_meta_allow = [
            '_presshub_research_article_date', '_presshub_research_article_topic_key', '_presshub_research_article_story_key',
            '_presshub_research_article_sources', '_presshub_research_article_warning', '_presshub_research_article_slot',
            '_presshub_research_article_path', '_presshub_research_article_fallback', '_presshub_research_article_fallback_reason',
            '_presshub_social_story', '_presshub_generation_record_ids', '_generation_record_ids', '_presshub_prompt_version_refs',
            '_presshub_qa_score', '_presshub_qa_feedback', '_presshub_qa_libel_risk', '_presshub_qa_legal_concerns',
            '_presshub_ai_gate_review', '_presshub_journalist_team_state', '_presshub_journalist_team_last_failure',
            '_presshub_drafting_version_hash', '_presshub_briefing_date', '_presshub_briefing_type', '_presshub_briefing_edition',
            '_presshub_topic_key', '_story_key', '_topic_key', '_sources', '_presshub_research_article_path',
            '_presshub_research_article_fallback', '_presshub_research_article_warning',
        ];
        $extra_meta = array_values( (array) ( $req['meta_keys'] ?? [] ) );
        foreach ( $post_ids as $pid ) {
            $post = get_post( (int) $pid );
            if ( null === $post || ! is_object( $post ) ) {
                $problems[] = [ 'part' => 'post_details', 'code' => 'post_missing', 'message' => sprintf( /* translators: %d: post ID. */ __( 'Post #%d was not found.', 'presshub-ai-editor' ), (int) $pid ) ];
                continue;
            }
            if ( ! $trusted_pull && function_exists( 'current_user_can' ) && ! current_user_can( 'edit_post', (int) $pid ) ) {
                $problems[] = [ 'part' => 'post_details', 'code' => 'post_forbidden', 'message' => sprintf( /* translators: %d: post ID. */ __( 'You cannot edit post #%d.', 'presshub-ai-editor' ), (int) $pid ) ];
                continue;
            }
            $item = [
                'ID'               => (int) ( $post->ID ?? $pid ),
                'post_type'        => (string) ( $post->post_type ?? '' ),
                'post_status'      => (string) ( $post->post_status ?? '' ),
                'post_title'       => (string) ( $post->post_title ?? '' ),
                'post_name'        => (string) ( $post->post_name ?? '' ),
                'post_date'        => (string) ( $post->post_date ?? '' ),
                'post_date_gmt'    => (string) ( $post->post_date_gmt ?? '' ),
                'post_modified'    => (string) ( $post->post_modified ?? '' ),
                'post_modified_gmt' => (string) ( $post->post_modified_gmt ?? '' ),
                'post_author'      => (int) ( $post->post_author ?? 0 ),
                'permalink'        => function_exists( 'get_permalink' ) ? (string) get_permalink( (int) $pid ) : '',
            ];
            $password = (string) ( $post->post_password ?? '' );
            if ( '' !== $password ) {
                $item['final_article'] = [ 'omitted' => 'post_password', 'post_title' => (string) ( $post->post_title ?? '' ) ];
                $problems[] = [ 'part' => 'post_details', 'code' => 'post_password_protected', 'message' => sprintf( /* translators: %d: post ID. */ __( 'Post #%d is password protected; its content was not exported and the password is never exported.', 'presshub-ai-editor' ), (int) $pid ) ];
            } else {
                $item['final_article'] = [
                    'post_content'     => (string) ( $post->post_content ?? '' ),
                    'post_excerpt'     => (string) ( $post->post_excerpt ?? '' ),
                    'post_title'       => (string) ( $post->post_title ?? '' ),
                    'post_status'      => (string) ( $post->post_status ?? '' ),
                    'post_modified'    => (string) ( $post->post_modified ?? '' ),
                    'post_modified_gmt' => (string) ( $post->post_modified_gmt ?? '' ),
                    'permalink'        => $item['permalink'],
                ];
            }
            if ( function_exists( 'wp_get_post_terms' ) ) {
                $cats = wp_get_post_terms( (int) $pid, 'category', [ 'fields' => 'names' ] );
                $tags = wp_get_post_terms( (int) $pid, 'post_tag', [ 'fields' => 'names' ] );
                $item['categories'] = is_wp_error( $cats ) ? [] : array_values( (array) $cats );
                $item['tags']       = is_wp_error( $tags ) ? [] : array_values( (array) $tags );
            } else {
                $item['categories'] = [];
                $item['tags']       = [];
            }
            $meta = [];
            foreach ( array_unique( array_merge( $base_meta_allow, $extra_meta ) ) as $mkey ) {
                if ( ! in_array( $mkey, $base_meta_allow, true ) ) {
                    $secret_key = self::is_secret_key( $mkey ) || ( class_exists( 'PressHub_AI_Secret_Masker' ) && PressHub_AI_Secret_Masker::is_sensitive_key( $mkey ) );
                    if ( $secret_key ) {
                        continue;
                    }
                }
                $val = get_post_meta( (int) $pid, $mkey, true );
                if ( '' !== $val && null !== $val && [] !== $val ) {
                    $meta[ $mkey ] = $val;
                }
            }
            // Approval state: only status/round/deadline/slot, never tokens/hashes/recipient.
            if ( class_exists( 'PressHub_AI_Journalist_Approval' ) && method_exists( 'PressHub_AI_Journalist_Approval', 'get_state' ) ) {
                $state = PressHub_AI_Journalist_Approval::get_state( (int) $pid );
                if ( is_array( $state ) ) {
                    $meta['_approval_state_summary'] = [
                        'approval_state' => (string) ( $state['approval_state'] ?? '' ),
                        'round'          => (int) ( $state['round'] ?? 0 ),
                        'deadline'       => (int) ( $state['deadline'] ?? 0 ),
                        'scheduled_slot' => (int) ( $state['scheduled_slot'] ?? 0 ),
                    ];
                }
            }
            $item['presshub_meta'] = $meta;

            $date = (string) get_post_meta( (int) $pid, '_presshub_research_article_date', true );
            if ( '' !== $date && class_exists( 'PressHub_AI_Research_Articles' ) && method_exists( 'PressHub_AI_Research_Articles', 'get_run_state' ) ) {
                $run = PressHub_AI_Research_Articles::get_run_state( $date );
                if ( is_array( $run ) ) {
                    $item['research_run_state'] = $run;
                }
            }
            if ( '' !== $date && class_exists( 'PressHub_AI_Daily_Dossier' ) && method_exists( 'PressHub_AI_Daily_Dossier', 'load' ) ) {
                $dossier = PressHub_AI_Daily_Dossier::load( $date );
                if ( is_array( $dossier ) ) {
                    $stories = [];
                    foreach ( (array) ( $dossier['stories'] ?? [] ) as $key => $story ) {
                        if ( is_array( $story ) ) {
                            $stories[ (string) $key ] = [
                                'key'      => (string) ( $story['key'] ?? $key ),
                                'title'    => (string) ( $story['title'] ?? '' ),
                                'status'   => (string) ( $story['status'] ?? '' ),
                                'sources'  => count( (array) ( $story['sources'] ?? [] ) ),
                                'quotes'   => count( (array) ( $story['quotes'] ?? [] ) ),
                            ];
                        }
                    }
                    $item['dossier_summary'] = [
                        'date'        => $date,
                        'story_count' => count( $stories ),
                        'stories'     => $stories,
                    ];
                }
            }
            $history = [];
            if ( class_exists( 'PressHub_AI_Journalist_History' ) && method_exists( 'PressHub_AI_Journalist_History', 'history' ) && self::table_exists( PressHub_AI_Journalist_History::table() ) ) {
                $rows = PressHub_AI_Journalist_History::history( (int) $pid );
                foreach ( (array) $rows as $row ) {
                    if ( is_array( $row ) ) {
                        $history[] = self::sanitize_history_row( $row, '' !== $password );
                    }
                }
            }
            $item['history'] = $history;
            $item['linked_generation_record_ids'] = self::post_links( (int) $pid )['record_ids'];
            $item['trace_ids'] = self::post_links( (int) $pid )['trace_ids'];
            if ( ! $add( $item ) ) {
                break;
            }
        }
        return [
            'status'   => empty( $problems ) ? 'ok' : 'partial',
            'notes'    => empty( $post_ids ) ? [ __( 'No post matched.', 'presshub-ai-editor' ) ] : [],
            'problems' => $problems,
        ];
    }

    private static function produce_research_day( array $req, array $ctx, callable $add, array $plan ): array {
        $date = (string) $req['research_date'];
        if ( '' === $date ) {
            return [ 'status' => 'skipped', 'notes' => [ __( 'No Research date was chosen.', 'presshub-ai-editor' ) ] ];
        }
        $research = is_array( $ctx['research'] ?? null ) ? $ctx['research'] : self::research_day_context( $date, (int) $req['post_id'] );
        $run = $research['run'] ?? null;
        $ledger = (array) ( $research['ledger'] ?? [] );
        $posts  = (array) ( $research['post_ids'] ?? [] );
        $record_ids = (array) ( $research['record_ids'] ?? [] );
        foreach ( $research['narrow_record_ids'] ?? [] as $rid ) {
            $record_ids[] = $rid;
        }
        $record_ids = array_values( array_unique( array_map( 'intval', array_filter( $record_ids ) ) ) );
        $research_post_traces = [];
        foreach ( $posts as $pid ) {
            $research_post_traces = array_merge( $research_post_traces, self::post_links( (int) $pid )['trace_ids'] );
        }
        $trace_ids = array_values( array_unique( array_filter( array_map( 'strval', array_merge( (array) ( $research['trace_ids'] ?? [] ), $research_post_traces, (array) ( $research['narrow_trace_ids'] ?? [] ) ) ) ) ) );
        $topics = [];
        if ( is_array( $run ) && isset( $run['topics'] ) && is_array( $run['topics'] ) ) {
            foreach ( $run['topics'] as $topic ) {
                if ( is_array( $topic ) ) {
                    $topics[] = $topic;
                }
            }
        }
        if ( null === $run && empty( $ledger ) && empty( $posts ) && empty( $record_ids ) ) {
            return [ 'status' => 'no_run', 'notes' => [ sprintf( /* translators: %s: date. */ __( 'No research run was found for %s.', 'presshub-ai-editor' ), $date ) ] ];
        }
        $item = [
            'kind'         => 'research_day',
            'date'         => $date,
            'run_state'    => $run,
            'ledger'       => $ledger,
            'topics'       => $topics,
            'post_ids'     => $posts,
            'record_ids'   => $record_ids,
            'trace_ids'    => $trace_ids,
            'narrowed_post_id' => (int) $req['post_id'],
        ];
        $add( $item );
        return [ 'status' => 'ok', 'notes' => [] ];
    }

    // ------------------------------------------------------------------
    // Research Orchestrator / research article parts (#513).
    // ------------------------------------------------------------------

    private static function post_is_password_protected( int $post_id ): bool {
        if ( $post_id <= 0 || ! function_exists( 'get_post' ) ) {
            return false;
        }
        $post = get_post( $post_id );
        return is_object( $post ) && (string) ( $post->post_password ?? '' ) !== '';
    }

    private static function decode_json_or_raw( $value ) {
        if ( ! is_string( $value ) ) {
            return $value;
        }
        $trimmed = trim( $value );
        if ( '' === $trimmed ) {
            return '';
        }
        $decoded = json_decode( $trimmed, true );
        if ( JSON_ERROR_NONE === json_last_error() && ( is_array( $decoded ) || is_object( $decoded ) ) ) {
            return $decoded;
        }
        return $value;
    }

    private static function read_utc_table_rows( string $table, string $from_utc, string $to_utc ): array {
        global $wpdb;
        $rows = [];
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
            return $rows;
        }
        $offset = 0;
        while ( true ) {
            $sql = $wpdb->prepare(
                "SELECT * FROM {$table} WHERE created_at >= %s AND created_at <= %s ORDER BY id ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                $from_utc,
                $to_utc,
                self::BATCH_SIZE,
                $offset
            );
            $batch = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
            if ( ! is_array( $batch ) || empty( $batch ) ) {
                break;
            }
            foreach ( $batch as $row ) {
                if ( is_array( $row ) ) {
                    $rows[] = $row;
                }
            }
            if ( count( $batch ) < self::BATCH_SIZE ) {
                break;
            }
            $offset += self::BATCH_SIZE;
        }
        return $rows;
    }

    private static function read_all_table_rows( string $table ): array {
        global $wpdb;
        $rows = [];
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
            return $rows;
        }
        $offset = 0;
        while ( true ) {
            $sql = $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id ASC LIMIT %d OFFSET %d", self::BATCH_SIZE, $offset ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
            $batch = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
            if ( ! is_array( $batch ) || empty( $batch ) ) {
                break;
            }
            foreach ( $batch as $row ) {
                if ( is_array( $row ) ) {
                    $rows[] = $row;
                }
            }
            if ( count( $batch ) < self::BATCH_SIZE ) {
                break;
            }
            $offset += self::BATCH_SIZE;
        }
        return $rows;
    }

    private static function current_filter_post_ids( array $req, array $ctx ): array {
        $ids = array_values( array_unique( array_map( 'intval', array_filter( (array) ( $ctx['post_ids'] ?? [] ) ) ) ) );
        return $ids;
    }

    private static function row_date_matches_research( array $row, array $req ): bool {
        $date = (string) ( $req['research_date'] ?? '' );
        return '' !== $date && (string) ( $row['date'] ?? '' ) === $date;
    }

    private static function research_filters_match_post( int $pid, array $req, array $ctx, array $row = null ): bool {
        if ( ! self::filters_active( $req ) ) {
            return true;
        }
        $ids = self::current_filter_post_ids( $req, $ctx );
        if ( $pid > 0 && in_array( $pid, $ids, true ) ) {
            return true;
        }
        return null !== $row && self::row_date_matches_research( $row, $req );
    }

    private static function research_retention_days( string $kind ): int {
        if ( 'tool_results' === $kind && class_exists( 'PressHub_AI_Settings_Storage' ) && method_exists( 'PressHub_AI_Settings_Storage', 'get_research_orchestrator_result_retention_days' ) ) {
            return (int) PressHub_AI_Settings_Storage::get_research_orchestrator_result_retention_days();
        }
        if ( 'history' === $kind && class_exists( 'PressHub_AI_Journalist_History' ) ) {
            return (int) PressHub_AI_Journalist_History::RETENTION_DAYS;
        }
        return 0;
    }

    private static function collect_research_tool_results( array $req, array $ctx ): array {
        $table = class_exists( 'PressHub_AI_Research_Orchestrator' ) ? PressHub_AI_Research_Orchestrator::table() : '';
        if ( '' === $table || ! self::table_exists( $table ) ) {
            return [
                'items'        => [],
                'status'       => 'unreadable',
                'problems'     => [ [ 'part' => 'research_tool_results', 'code' => 'table_missing', 'message' => __( 'The Research Orchestrator tool results table is missing or not installed.', 'presshub-ai-editor' ) ] ],
                'notes'        => [],
                'cuts'         => [],
                'availability' => [],
            ];
        }
        $rows     = self::read_utc_table_rows( $table, (string) $req['from_utc'], (string) $req['to_utc'] );
        $items    = [];
        $problems = [];
        $omitted  = [];
        foreach ( $rows as $row ) {
            $pid = (int) ( $row['post_id'] ?? 0 );
            if ( self::filters_active( $req ) && ! self::research_filters_match_post( $pid, $req, $ctx ) ) {
                continue;
            }
            $payload_raw = (string) ( $row['payload'] ?? '' );
            $payload     = self::decode_json_or_raw( $payload_raw );
            if ( '' === $payload_raw ) {
                $payload = null;
            }
            $item = [
                'result_id'  => (string) ( $row['result_id'] ?? '' ),
                'post_id'    => $pid,
                'round'      => (int) ( $row['round'] ?? 0 ),
                'turn'       => (int) ( $row['turn'] ?? 0 ),
                'tool'       => (string) ( $row['tool'] ?? '' ),
                'summary'    => (string) ( $row['summary'] ?? '' ),
                'payload'    => $payload,
                'created_at' => (string) ( $row['created_at'] ?? '' ),
                'timestamp_utc' => self::iso_utc_from_utc( (string) ( $row['created_at'] ?? '' ) ),
            ];
            if ( self::post_is_password_protected( $pid ) ) {
                $item['summary']        = null;
                $item['payload']        = null;
                $item['payload_omitted'] = 'post_password';
                $omitted[ $pid ]        = true;
            }
            $items[] = $item;
        }
        foreach ( array_keys( $omitted ) as $pid ) {
            $problems[] = [ 'part' => 'research_tool_results', 'code' => 'post_password_protected', 'message' => sprintf( /* translators: %d: post ID. */ __( 'Post #%d is password protected; its stored tool payloads were omitted.', 'presshub-ai-editor' ), (int) $pid ) ];
        }
        $days = self::research_retention_days( 'tool_results' );
        $avail = self::availability_table( 'research_tool_results', $table );
        $avail['retention_days'] = $days;
        if ( $days > 0 && (int) $req['from_ts'] < ( time() - $days * 86400 ) ) {
            $avail['range_before_retention'] = true;
            $avail['note'] = sprintf( /* translators: %d: days. */ __( 'Stored tool results are pruned after %d days; older data may be missing.', 'presshub-ai-editor' ), $days );
        }
        return [
            'items'        => $items,
            'status'       => empty( $problems ) ? 'ok' : 'partial',
            'problems'     => $problems,
            'notes'        => [],
            'cuts'         => [],
            'availability' => $avail,
        ];
    }

    private static function collect_journalist_history( array $req, array $ctx ): array {
        $table = class_exists( 'PressHub_AI_Journalist_History' ) ? PressHub_AI_Journalist_History::table() : '';
        if ( '' === $table || ! self::table_exists( $table ) ) {
            return [
                'items'        => [],
                'status'       => 'unreadable',
                'problems'     => [ [ 'part' => 'journalist_history', 'code' => 'table_missing', 'message' => __( 'The journalist history table is missing or not installed.', 'presshub-ai-editor' ) ] ],
                'notes'        => [],
                'cuts'         => [],
                'availability' => [],
            ];
        }
        $rows     = self::read_utc_table_rows( $table, (string) $req['from_utc'], (string) $req['to_utc'] );
        $items    = [];
        $problems = [];
        $omitted  = [];
        foreach ( $rows as $row ) {
            $pid = (int) ( $row['post_id'] ?? 0 );
            if ( ! self::research_filters_match_post( $pid, $req, $ctx, $row ) ) {
                continue;
            }
            $omit = self::post_is_password_protected( $pid );
            $item = self::sanitize_history_row( $row, $omit );
            if ( $omit ) {
                $omitted[ $pid ] = true;
            }
            $items[] = $item;
        }
        foreach ( array_keys( $omitted ) as $pid ) {
            $problems[] = [ 'part' => 'journalist_history', 'code' => 'post_password_protected', 'message' => sprintf( /* translators: %d: post ID. */ __( 'Post #%d is password protected; its draft content was omitted from journalist history.', 'presshub-ai-editor' ), (int) $pid ) ];
        }
        $days = self::research_retention_days( 'history' );
        $avail = self::availability_table( 'journalist_history', $table );
        $avail['retention_days'] = $days;
        if ( $days > 0 && (int) $req['from_ts'] < ( time() - $days * 86400 ) ) {
            $avail['range_before_retention'] = true;
            $avail['note'] = sprintf( /* translators: %d: days. */ __( 'Journalist history is kept for %d days; older rows may be missing.', 'presshub-ai-editor' ), $days );
        }
        return [
            'items'        => $items,
            'status'       => empty( $problems ) ? 'ok' : 'partial',
            'problems'     => $problems,
            'notes'        => [],
            'cuts'         => [],
            'availability' => $avail,
        ];
    }

    private static function strip_approval_secret_keys( $value ) {
        if ( ! is_array( $value ) ) {
            return $value;
        }
        $out = [];
        foreach ( $value as $k => $v ) {
            $lower = strtolower( (string) $k );
            if ( in_array( $lower, [ 'raw', 'raw_token', 'raw_reply_code', 'raw_approval_token', 'token_hash', 'reply_code_hash', 'reply_code', 'token', 'approval_token' ], true ) || substr( $lower, -6 ) === '_token' || substr( $lower, -11 ) === '_reply_code' || substr( $lower, -11 ) === '_token_hash' ) {
                continue;
            }
            $out[ $k ] = self::strip_approval_secret_keys( $v );
        }
        return $out;
    }

    private static function sanitize_history_row( array $row, bool $omit_content = false ): array {
        $data = self::decode_json_or_raw( $row['data'] ?? '' );
        $row['data'] = is_array( $data ) ? $data : [];
        unset( $row['data_json'], $row['token_hash'], $row['reply_code_hash'] );
        if ( in_array( (string) ( $row['kind'] ?? '' ), [ 'approval_email', 'approval_answer' ], true ) ) {
            $row['data'] = self::strip_approval_secret_keys( $row['data'] );
            unset( $row['raw'], $row['raw_token'], $row['raw_reply_code'], $row['reply_code'] );
        }
        foreach ( [ 'id', 'post_id', 'round', 'version_no', 'user_id', 'generation_record_id' ] as $k ) {
            if ( isset( $row[ $k ] ) ) {
                $row[ $k ] = (int) $row[ $k ];
            }
        }
        $kind   = (string) ( $row['kind'] ?? '' );
        $status = trim( (string) ( $row['approval_state'] ?? '' ) );
        if ( '' === $status && isset( $row['data']['status'] ) && is_scalar( $row['data']['status'] ) ) {
            $status = trim( (string) $row['data']['status'] );
        }
        if ( '' === $status ) {
            $status = $kind;
        }
        $summary = '';
        foreach ( [ 'summary', 'story_summary', 'feedback' ] as $key ) {
            if ( isset( $row['data'][ $key ] ) && is_scalar( $row['data'][ $key ] ) && '' !== trim( (string) $row['data'][ $key ] ) ) {
                $summary = trim( (string) $row['data'][ $key ] );
                break;
            }
        }
        if ( '' === $summary ) {
            $summary = trim( (string) ( $row['title'] ?? '' ) );
        }
        $row['status']        = $status;
        $row['summary']       = $summary;
        $row['timestamp_utc'] = self::iso_utc_from_utc( (string) ( $row['created_at'] ?? '' ) );
        if ( $omit_content ) {
            $row['content']          = null;
            $row['summary']          = null;
            $row['content_omitted']  = 'post_password';
        }
        return $row;
    }

    private static function collect_journalist_questions( array $req, array $ctx ): array {
        $table = class_exists( 'PressHub_AI_Journalist_Questions' ) ? PressHub_AI_Journalist_Questions::table() : '';
        if ( '' === $table || ! self::table_exists( $table ) ) {
            return [
                'items'        => [],
                'status'       => 'unreadable',
                'problems'     => [ [ 'part' => 'journalist_questions', 'code' => 'table_missing', 'message' => __( 'The journalist questions table is missing or not installed.', 'presshub-ai-editor' ) ] ],
                'notes'        => [],
                'cuts'         => [],
                'availability' => [],
            ];
        }
        $rows  = self::read_all_table_rows( $table );
        $items = [];
        $from_ts = (int) $req['from_ts'];
        $to_ts   = (int) $req['to_ts'];
        $int_keys = [ 'id', 'post_id', 'blocking', 'draft_version', 'answered_by', 'answered_at', 'expires_at', 'late_by', 'late_at', 'email_sent', 'reply_user_id', 'reply_user_is_approver', 'reply_used_at', 'created_at', 'updated_at' ];
        foreach ( $rows as $row ) {
            $created = (int) ( $row['created_at'] ?? 0 );
            $updated = (int) ( $row['updated_at'] ?? 0 );
            if ( ! ( ( $created >= $from_ts && $created <= $to_ts ) || ( $updated >= $from_ts && $updated <= $to_ts ) ) ) {
                continue;
            }
            $pid = (int) ( $row['post_id'] ?? 0 );
            if ( ! self::research_filters_match_post( $pid, $req, $ctx, $row ) ) {
                continue;
            }
            foreach ( $int_keys as $k ) {
                if ( isset( $row[ $k ] ) ) {
                    $row[ $k ] = (int) $row[ $k ];
                }
            }
            foreach ( [ 'choices', 'source_links', 'state', 'contributions' ] as $json_key ) {
                if ( array_key_exists( $json_key, $row ) ) {
                    $row[ $json_key ] = self::decode_json_or_raw( $row[ $json_key ] );
                }
            }
            unset( $row['reply_code_hash'], $row['reply_code'] );
            $items[] = $row;
        }
        return [
            'items'        => $items,
            'status'       => 'ok',
            'problems'     => [],
            'notes'        => [],
            'cuts'         => [],
            'availability' => [],
        ];
    }

    private static function approval_history_rows( array $req, array $ctx ): array {
        $table = class_exists( 'PressHub_AI_Journalist_History' ) ? PressHub_AI_Journalist_History::table() : '';
        if ( '' === $table || ! self::table_exists( $table ) ) {
            return [ 'rows' => [], 'available' => false ];
        }
        $all = self::read_utc_table_rows( $table, (string) $req['from_utc'], (string) $req['to_utc'] );
        $rows = [];
        foreach ( $all as $row ) {
            $kind = (string) ( $row['kind'] ?? '' );
            if ( ! in_array( $kind, [ 'approval_email', 'approval_answer' ], true ) ) {
                continue;
            }
            $pid = (int) ( $row['post_id'] ?? 0 );
            if ( ! self::research_filters_match_post( $pid, $req, $ctx, $row ) ) {
                continue;
            }
            $rows[] = $row;
        }
        return [ 'rows' => $rows, 'available' => true ];
    }

    private static function approval_state_meta( int $pid ): ?array {
        if ( $pid <= 0 ) {
            return null;
        }
        $key = class_exists( 'PressHub_AI_Journalist_Approval' ) ? PressHub_AI_Journalist_Approval::META_APPROVAL : '_presshub_journalist_team_approval';
        $raw = get_post_meta( $pid, $key, true );
        return is_array( $raw ) && ! empty( $raw ) ? $raw : null;
    }

    private static function approval_candidate_post_ids( array $req, array $ctx, array $history_rows ): array {
        $ids = [];
        if ( self::filters_active( $req ) ) {
            foreach ( self::current_filter_post_ids( $req, $ctx ) as $id ) {
                $ids[] = (int) $id;
            }
        } else {
            $index_key = class_exists( 'PressHub_AI_Journalist_Approval' ) ? PressHub_AI_Journalist_Approval::INDEX_OPTION : 'presshub_ai_journalist_team_approval_posts';
            foreach ( (array) get_option( $index_key, [] ) as $id ) {
                if ( (int) $id > 0 ) {
                    $ids[] = (int) $id;
                }
            }
            if ( function_exists( 'get_posts' ) ) {
                $found = get_posts( [
                    'post_type'        => 'any',
                    'post_status'      => 'any',
                    'numberposts'      => -1,
                    'fields'           => 'ids',
                    'suppress_filters' => true,
                    'meta_key'         => class_exists( 'PressHub_AI_Journalist_Approval' ) ? PressHub_AI_Journalist_Approval::META_APPROVAL : '_presshub_journalist_team_approval',
                ] );
                foreach ( (array) $found as $id ) {
                    if ( (int) $id > 0 ) {
                        $ids[] = (int) $id;
                    }
                }
            }
        }
        foreach ( $history_rows as $row ) {
            $pid = (int) ( $row['post_id'] ?? 0 );
            if ( $pid > 0 ) {
                $ids[] = $pid;
            }
        }
        $ids = array_values( array_unique( $ids ) );
        sort( $ids );
        return $ids;
    }

    private static function sanitize_approval_state( int $pid, array $state ): array {
        return [
            'post_id'         => $pid,
            'round'           => (int) ( $state['round'] ?? 0 ),
            'approval_state'  => (string) ( $state['approval_state'] ?? '' ),
            'deadline'        => (int) ( $state['deadline'] ?? 0 ),
            'approver_ids'    => array_values( array_map( 'intval', (array) ( $state['approver_ids'] ?? [] ) ) ),
            'approvals'       => (array) ( $state['approvals'] ?? [] ),
            'round_comments'  => (array) ( $state['round_comments'] ?? [] ),
            'conflicts'       => (array) ( $state['conflicts'] ?? [] ),
            'scheduled_slot'  => (int) ( $state['scheduled_slot'] ?? 0 ),
            'error'           => (string) ( $state['error'] ?? '' ),
            'blocked_reason'  => (string) ( $state['blocked_reason'] ?? '' ),
            'version_hash'    => (string) ( $state['version_hash'] ?? '' ),
            'comment_round'   => (int) ( $state['comment_round'] ?? 0 ),
            'updated_at'      => (int) ( $state['updated_at'] ?? 0 ),
        ];
    }

    private static function collect_research_approval_rounds( array $req, array $ctx ): array {
        $hist = self::approval_history_rows( $req, $ctx );
        $from_ts = (int) $req['from_ts'];
        $to_ts   = (int) $req['to_ts'];
        $rows_by_post = [];
        foreach ( $hist['rows'] as $row ) {
            $pid = (int) ( $row['post_id'] ?? 0 );
            $rows_by_post[ $pid ][] = self::sanitize_history_row( $row, false );
        }
        $candidates = self::approval_candidate_post_ids( $req, $ctx, $hist['rows'] );
        $items = [];
        foreach ( $candidates as $pid ) {
            $state = self::approval_state_meta( $pid );
            $prows = $rows_by_post[ $pid ] ?? [];
            if ( null === $state && empty( $prows ) ) {
                continue;
            }
            if ( ! self::filters_active( $req ) ) {
                $updated  = is_array( $state ) ? (int) ( $state['updated_at'] ?? 0 ) : 0;
                $in_range = ( $updated >= $from_ts && $updated <= $to_ts ) || $updated === 0 || ! empty( $prows );
                if ( ! $in_range ) {
                    continue;
                }
            }
            $item = null !== $state ? self::sanitize_approval_state( $pid, $state ) : [ 'post_id' => $pid, 'round' => 0, 'approval_state' => '', 'deadline' => 0, 'approver_ids' => [], 'approvals' => [], 'round_comments' => [], 'conflicts' => [], 'scheduled_slot' => 0, 'error' => '', 'blocked_reason' => '', 'version_hash' => '', 'comment_round' => 0, 'updated_at' => 0 ];
            $item['history'] = $prows;
            $items[] = $item;
        }
        $problems = [];
        $notes = [];
        if ( ! $hist['available'] ) {
            $problems[] = [ 'part' => 'research_approval_rounds', 'code' => 'table_missing', 'message' => __( 'The journalist history table is missing; approval rounds are exported without approval email/answer history.', 'presshub-ai-editor' ) ];
            $notes[] = __( 'Approval email/answer history is unavailable.', 'presshub-ai-editor' );
        }
        return [
            'items'        => $items,
            'status'       => empty( $problems ) ? 'ok' : 'partial',
            'problems'     => $problems,
            'notes'        => $notes,
            'cuts'         => [],
            'availability' => [],
        ];
    }

    private static function collect_research_comment_reports( array $req, array $ctx ): array {
        $table = class_exists( 'PressHub_AI_Journalist_History' ) ? PressHub_AI_Journalist_History::table() : '';
        $items = [];
        $seen = [];
        $add_report = static function ( int $pid, int $round, array $rep, string $outcome, string $note, int $comment_round, string $created_at, int $history_id ) use ( &$items, &$seen ): void {
            $comment_id = (string) ( $rep['comment_id'] ?? '' );
            $status     = (string) ( $rep['status'] ?? '' );
            $reason     = (string) ( $rep['reason'] ?? '' );
            $text       = (string) ( $rep['text'] ?? '' );
            $key        = implode( '|', [ $pid, $round, $comment_id, $status, $reason, $text ] );
            if ( isset( $seen[ $key ] ) ) {
                return;
            }
            $seen[ $key ] = true;
            $items[] = [
                'post_id'        => $pid,
                'round'          => $round,
                'comment_id'     => $comment_id,
                'approvers'      => array_values( array_map( 'intval', (array) ( $rep['approvers'] ?? [] ) ) ),
                'text'           => $text,
                'kind'           => (string) ( $rep['kind'] ?? '' ),
                'status'         => $status,
                'reason'         => $reason,
                'searches_tried' => (array) ( $rep['searches_tried'] ?? [] ),
                'sources_used'   => (array) ( $rep['sources_used'] ?? [] ),
                'outcome'        => $outcome,
                'note'           => $note,
                'comment_round'  => $comment_round,
                'created_at'     => $created_at,
                'timestamp_utc'  => self::iso_utc_from_utc( $created_at ),
                'history_id'     => $history_id,
            ];
        };
        $history_available = '' !== $table && self::table_exists( $table );
        $history_rows = [];
        if ( $history_available ) {
            $all = self::read_utc_table_rows( $table, (string) $req['from_utc'], (string) $req['to_utc'] );
            foreach ( $all as $row ) {
                if ( 'comment_report' !== (string) ( $row['kind'] ?? '' ) ) {
                    continue;
                }
                $pid = (int) ( $row['post_id'] ?? 0 );
                if ( ! self::research_filters_match_post( $pid, $req, $ctx, $row ) ) {
                    continue;
                }
                $history_rows[] = $row;
            }
        }
        foreach ( $history_rows as $row ) {
            $data   = self::decode_json_or_raw( $row['data'] ?? '' );
            $data   = is_array( $data ) ? $data : [];
            $reports = isset( $data['comment_report'] ) && is_array( $data['comment_report'] ) ? $data['comment_report'] : [];
            $round  = (int) ( $data['round'] ?? ( $row['round'] ?? 0 ) );
            $outcome = (string) ( $data['outcome'] ?? '' );
            $note    = (string) ( $data['note'] ?? '' );
            $comment_round = (int) ( $data['comment_round'] ?? 0 );
            foreach ( $reports as $rep ) {
                if ( is_array( $rep ) ) {
                    $add_report( (int) ( $row['post_id'] ?? 0 ), $round, $rep, $outcome, $note, $comment_round, (string) ( $row['created_at'] ?? '' ), (int) ( $row['id'] ?? 0 ) );
                }
            }
        }
        // Current approval state comment_report snapshots (selected posts or changed in period).
        $state_history_rows = $history_rows;
        $candidates = self::approval_candidate_post_ids( $req, $ctx, $state_history_rows );
        $from_ts = (int) $req['from_ts'];
        $to_ts   = (int) $req['to_ts'];
        foreach ( $candidates as $pid ) {
            $state = self::approval_state_meta( $pid );
            if ( ! is_array( $state ) || empty( $state['comment_report'] ) || ! is_array( $state['comment_report'] ) ) {
                continue;
            }
            if ( ! self::filters_active( $req ) ) {
                $updated = (int) ( $state['updated_at'] ?? 0 );
                $in_range = $updated === 0 || ( $updated >= $from_ts && $updated <= $to_ts );
                if ( ! $in_range ) {
                    continue;
                }
            }
            $round = (int) ( $state['round'] ?? 0 );
            $updated = (int) ( $state['updated_at'] ?? 0 );
            $created = $updated > 0 ? gmdate( 'Y-m-d H:i:s', $updated ) : '';
            foreach ( $state['comment_report'] as $rep ) {
                if ( is_array( $rep ) ) {
                    $add_report( $pid, $round, $rep, '', '', (int) ( $state['comment_round'] ?? 0 ), $created, 0 );
                }
            }
        }
        $problems = [];
        $notes = [];
        if ( ! $history_available ) {
            $problems[] = [ 'part' => 'research_comment_reports', 'code' => 'table_missing', 'message' => __( 'The journalist history table is missing; comment reports are exported from the current approval state only.', 'presshub-ai-editor' ) ];
            $notes[] = __( 'Comment report history is unavailable.', 'presshub-ai-editor' );
        }
        return [
            'items'        => $items,
            'status'       => empty( $problems ) ? 'ok' : 'partial',
            'problems'     => $problems,
            'notes'        => $notes,
            'cuts'         => [],
            'availability' => [],
        ];
    }

    private static function collect_research_costs( array $req, array $ctx ): array {
        $from_date = substr( (string) $req['from_local_sql'], 0, 10 );
        $to_date   = substr( (string) $req['to_local_sql'], 0, 10 );
        $post_ids = [];
        if ( self::filters_active( $req ) ) {
            $post_ids = self::current_filter_post_ids( $req, $ctx );
        } elseif ( function_exists( 'get_posts' ) ) {
            $found = get_posts( [
                'post_type'        => 'any',
                'post_status'      => 'any',
                'numberposts'      => -1,
                'fields'           => 'ids',
                'suppress_filters' => true,
                'meta_key'         => '_presshub_research_article_date',
                'meta_query'       => [ [
                    'key'     => '_presshub_research_article_date',
                    'value'   => [ $from_date, $to_date ],
                    'compare' => 'BETWEEN',
                    'type'    => 'CHAR',
                ] ],
            ] );
            foreach ( (array) $found as $id ) {
                $id = (int) $id;
                if ( $id <= 0 ) {
                    continue;
                }
                $date = (string) get_post_meta( $id, '_presshub_research_article_date', true );
                if ( '' !== $date && $date >= $from_date && $date <= $to_date ) {
                    $post_ids[] = $id;
                }
            }
        }
        $post_ids = array_values( array_unique( array_map( 'intval', array_filter( $post_ids ) ) ) );
        sort( $post_ids );
        $items = [];
        $usage_key = class_exists( 'PressHub_AI_Research_Orchestrator' ) ? PressHub_AI_Research_Orchestrator::USAGE_META : '_presshub_research_orchestrator_usage';
        foreach ( $post_ids as $pid ) {
            $usage = get_post_meta( $pid, $usage_key, true );
            if ( ! is_array( $usage ) || empty( $usage ) ) {
                continue;
            }
            $items[] = [
                'kind'             => 'article_usage',
                'post_id'          => $pid,
                'research_date'    => (string) get_post_meta( $pid, '_presshub_research_article_date', true ),
                'article_turns'    => (int) ( $usage['article_turns'] ?? 0 ),
                'round'            => (int) ( $usage['round'] ?? 0 ),
                'round_turns'      => (int) ( $usage['round_turns'] ?? 0 ),
                'round_searches'   => (int) ( $usage['round_searches'] ?? 0 ),
                'round1_searches'  => (int) ( $usage['round1_searches'] ?? 0 ),
                'extra_turns'      => (int) ( $usage['extra_turns'] ?? 0 ),
                'cost_article_usd' => (float) ( $usage['cost_article_usd'] ?? 0 ),
            ];
        }
        $ledger_key = class_exists( 'PressHub_AI_Research_Orchestrator' ) ? PressHub_AI_Research_Orchestrator::DAY_COST_OPTION : 'presshub_ai_research_orchestrator_day_costs';
        $ledger = get_option( $ledger_key, [] );
        if ( is_array( $ledger ) ) {
            ksort( $ledger );
            foreach ( $ledger as $date => $usd ) {
                $date = (string) $date;
                if ( $date >= $from_date && $date <= $to_date ) {
                    $items[] = [
                        'kind'          => 'day_ledger',
                        'date'          => $date,
                        'cost_day_usd'  => (float) $usd,
                    ];
                }
            }
        }
        if ( class_exists( 'PressHub_AI_Research_Orchestrator' ) && method_exists( 'PressHub_AI_Research_Orchestrator', 'limits' ) ) {
            $items[] = [
                'kind'   => 'limits',
                'limits' => PressHub_AI_Research_Orchestrator::limits(),
            ];
        }
        return [
            'items'        => $items,
            'status'       => 'ok',
            'problems'     => [],
            'notes'        => [],
            'cuts'         => [],
            'availability' => [ 'ledger_days' => 30 ],
        ];
    }

    private static function stream_collected_part( array $collected, callable $add ): array {
        foreach ( (array) ( $collected['items'] ?? [] ) as $item ) {
            if ( ! $add( $item ) ) {
                break;
            }
        }
        return [
            'status'       => (string) ( $collected['status'] ?? 'ok' ),
            'notes'        => (array) ( $collected['notes'] ?? [] ),
            'problems'     => (array) ( $collected['problems'] ?? [] ),
            'cuts'         => (array) ( $collected['cuts'] ?? [] ),
            'availability' => (array) ( $collected['availability'] ?? [] ),
        ];
    }

    private static function produce_research_tool_results( array $req, array $ctx, callable $add, array $plan, bool $trusted_pull = false ): array {
        return self::stream_collected_part( self::collect_research_tool_results( $req, $ctx ), $add );
    }

    private static function produce_research_approval_rounds( array $req, array $ctx, callable $add, array $plan, bool $trusted_pull = false ): array {
        return self::stream_collected_part( self::collect_research_approval_rounds( $req, $ctx ), $add );
    }

    private static function produce_research_comment_reports( array $req, array $ctx, callable $add, array $plan, bool $trusted_pull = false ): array {
        return self::stream_collected_part( self::collect_research_comment_reports( $req, $ctx ), $add );
    }

    private static function produce_journalist_history( array $req, array $ctx, callable $add, array $plan, bool $trusted_pull = false ): array {
        return self::stream_collected_part( self::collect_journalist_history( $req, $ctx ), $add );
    }

    private static function produce_journalist_questions( array $req, array $ctx, callable $add, array $plan, bool $trusted_pull = false ): array {
        return self::stream_collected_part( self::collect_journalist_questions( $req, $ctx ), $add );
    }

    private static function produce_research_costs( array $req, array $ctx, callable $add, array $plan, bool $trusted_pull = false ): array {
        return self::stream_collected_part( self::collect_research_costs( $req, $ctx ), $add );
    }

    // ------------------------------------------------------------------
    // Helpers.
    // ------------------------------------------------------------------

    /**
     * Convert a site-local MySQL datetime (as stored by token/audit/QA logs) to ISO-8601 UTC.
     *
     * The stored value has no offset; for the ambiguous local hour when DST ends,
     * DateTimeImmutable resolves it to the first (DST) occurrence.
     */
    private static function iso_utc_from_local( string $local ): string {
        $local = trim( $local );
        if ( '' === $local ) {
            return '';
        }
        try {
            $tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
            return ( new DateTimeImmutable( $local, $tz ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
        } catch ( Exception $e ) {
            return '';
        }
    }

    /** Format an already-UTC MySQL datetime as ISO-8601 UTC. */
    private static function iso_utc_from_utc( string $utc ): string {
        $utc = trim( $utc );
        if ( '' === $utc ) {
            return '';
        }
        try {
            return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d\TH:i:s\Z' );
        } catch ( Exception $e ) {
            return '';
        }
    }

    /** Prefer a populated QA check column; fall back to the stored gate details. */
    private static function qa_check_value( $column, $detail ): string {
        $column = is_scalar( $column ) ? trim( (string) $column ) : '';
        if ( '' !== $column && 'skip' !== $column ) {
            return $column;
        }
        $detail = is_scalar( $detail ) ? trim( (string) $detail ) : '';
        return '' !== $detail ? $detail : $column;
    }

    /** Prefer an int QA score/threshold column; fall back to the stored gate details. */
    private static function qa_int_value( $column, $detail ): ?int {
        if ( null !== $column && '' !== $column && is_numeric( $column ) ) {
            return (int) $column;
        }
        if ( null !== $detail && '' !== $detail && is_numeric( $detail ) ) {
            return (int) $detail;
        }
        return null;
    }

    private static function filters_active( array $req ): bool {
        return ! empty( $req['post_ids'] ) || (int) ( $req['post_id'] ?? 0 ) > 0 || '' !== (string) ( $req['research_date'] ?? '' );
    }

    private static function db_row_matches_filter( array $row, array $req, array $ctx, string $kind ): bool {
        if ( ! self::filters_active( $req ) ) {
            return true;
        }
        $post_ids = (array) ( $ctx['post_ids'] ?? [] );
        $record_ids = (array) ( $ctx['record_ids'] ?? [] );
        $trace_ids = (array) ( $ctx['trace_ids'] ?? [] );
        if ( 'token' === $kind ) {
            $meta = $row['metadata'] ?? [];
            if ( is_string( $meta ) && '' !== $meta ) {
                $decoded = json_decode( $meta, true );
                $meta = is_array( $decoded ) ? $decoded : [];
            }
            if ( is_array( $meta ) ) {
                if ( ! empty( $meta['trace_id'] ) && in_array( (string) $meta['trace_id'], $trace_ids, true ) ) {
                    return true;
                }
                if ( ! empty( $meta['post_id'] ) && in_array( (int) $meta['post_id'], $post_ids, true ) ) {
                    return true;
                }
            }
            return false;
        }
        if ( 'audit' === $kind ) {
            if ( isset( $row['entity_type'], $row['entity_id'] ) && 'post' === (string) $row['entity_type'] && in_array( (int) $row['entity_id'], $post_ids, true ) ) {
                return true;
            }
            $details = $row['details'] ?? [];
            if ( is_string( $details ) && '' !== $details ) {
                $decoded = json_decode( $details, true );
                $details = is_array( $decoded ) ? $decoded : [];
            }
            if ( is_array( $details ) ) {
                if ( ! empty( $details['post_id'] ) && in_array( (int) $details['post_id'], $post_ids, true ) ) {
                    return true;
                }
                if ( ! empty( $details['trace_id'] ) && in_array( (string) $details['trace_id'], $trace_ids, true ) ) {
                    return true;
                }
            }
            return false;
        }
        if ( 'qa' === $kind ) {
            return ! empty( $row['post_id'] ) && in_array( (int) $row['post_id'], $post_ids, true );
        }
        return true;
    }

    private static function log_line_matches_filter( string $line, array $req, array $ctx ): bool {
        if ( ! self::filters_active( $req ) ) {
            return true;
        }
        $post_ids = (array) ( $ctx['post_ids'] ?? [] );
        $trace_ids = (array) ( $ctx['trace_ids'] ?? [] );
        if ( preg_match( '/\[(tr_[A-Za-z0-9_.\-]+)\]/', $line, $m ) && in_array( $m[1], $trace_ids, true ) ) {
            return true;
        }
        $json_pos = strpos( $line, '{' );
        if ( false !== $json_pos ) {
            $decoded = json_decode( substr( $line, $json_pos ), true );
            if ( is_array( $decoded ) ) {
                if ( ! empty( $decoded['trace_id'] ) && in_array( (string) $decoded['trace_id'], $trace_ids, true ) ) {
                    return true;
                }
                if ( ! empty( $decoded['post_id'] ) && in_array( (int) $decoded['post_id'], $post_ids, true ) ) {
                    return true;
                }
            }
        }
        foreach ( $post_ids as $pid ) {
            if ( false !== strpos( $line, '"post_id":' . (int) $pid ) ) {
                return true;
            }
        }
        return false;
    }

    private static function app_log_files_info(): array {
        $info = [ 'files' => [], 'problem' => null ];
        if ( ! class_exists( 'PressHub_AI_Log_Paths' ) ) {
            $info['problem'] = [ 'part' => 'app_log', 'code' => 'log_paths_unavailable', 'message' => __( 'The PressHub log path helper is unavailable.', 'presshub-ai-editor' ) ];
            return $info;
        }
        $dir = PressHub_AI_Log_Paths::get_dir();
        if ( is_wp_error( $dir ) ) {
            $info['problem'] = [ 'part' => 'app_log', 'code' => 'log_dir_unreadable', 'message' => $dir->get_error_message() ];
            return $info;
        }
        $file = PressHub_AI_Log_Paths::get_file( 'app' );
        if ( is_wp_error( $file ) ) {
            $info['problem'] = [ 'part' => 'app_log', 'code' => 'app_log_path_error', 'message' => $file->get_error_message() ];
            return $info;
        }
        $real_dir = realpath( $dir );
        if ( false === $real_dir ) {
            return $info;
        }
        $base = basename( $file );
        $candidates = [];
        if ( is_file( $file ) ) {
            $candidates[] = [ 'path' => $file, 'label' => $base ];
        }
        $rotated = glob( rtrim( $dir, '/\\' ) . '/' . $base . '.*.old' );
        if ( is_array( $rotated ) ) {
            sort( $rotated );
            foreach ( $rotated as $rot ) {
                $candidates[] = [ 'path' => $rot, 'label' => basename( $rot ) ];
            }
        }
        foreach ( $candidates as $cand ) {
            $path = (string) $cand['path'];
            if ( is_link( $path ) ) {
                $info['problem'] = [ 'part' => 'app_log', 'code' => 'unsafe_log_path', 'message' => sprintf( /* translators: %s: file label. */ __( 'Skipped a symlinked log path: %s.', 'presshub-ai-editor' ), (string) $cand['label'] ) ];
                continue;
            }
            $real = realpath( $path );
            if ( false === $real || dirname( $real ) !== $real_dir ) {
                $info['problem'] = [ 'part' => 'app_log', 'code' => 'unsafe_log_path', 'message' => sprintf( /* translators: %s: file label. */ __( 'Skipped a log path outside the PressHub log folder: %s.', 'presshub-ai-editor' ), (string) $cand['label'] ) ];
                continue;
            }
            if ( is_file( $real ) && ! is_readable( $real ) ) {
                $info['problem'] = [ 'part' => 'app_log', 'code' => 'app_log_unreadable', 'message' => sprintf( /* translators: %s: file label. */ __( 'The application log file %s cannot be read.', 'presshub-ai-editor' ), (string) $cand['label'] ) ];
                continue;
            }
            if ( is_file( $real ) ) {
                $info['files'][] = [ 'path' => $real, 'label' => (string) $cand['label'] ];
            }
        }
        return $info;
    }

    private static function debug_log_info(): array {
        $path = null;
        if ( null !== self::$debug_log_override ) {
            $path = self::$debug_log_override;
        } elseif ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
            if ( is_string( WP_DEBUG_LOG ) && '' !== trim( WP_DEBUG_LOG ) ) {
                $path = WP_DEBUG_LOG;
            } elseif ( defined( 'WP_CONTENT_DIR' ) ) {
                $path = rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/debug.log';
            }
        }
        if ( null === $path ) {
            return [ 'status' => 'disabled_by_site', 'path' => '', 'problem' => null ];
        }
        if ( is_link( $path ) ) {
            return [ 'status' => 'unreadable', 'path' => '', 'problem' => 'symlink' ];
        }
        if ( ! file_exists( $path ) ) {
            return [ 'status' => 'no_file', 'path' => $path, 'problem' => null ];
        }
        if ( ! is_file( $path ) || ! is_readable( $path ) ) {
            return [ 'status' => 'unreadable', 'path' => $path, 'problem' => 'unreadable' ];
        }
        return [ 'status' => filesize( $path ) > 0 ? 'ok' : 'empty', 'path' => $path, 'problem' => null ];
    }

    private static function table_exists( string $table ): bool {
        if ( null !== self::$table_exists_override ) {
            return (bool) call_user_func( self::$table_exists_override, $table );
        }
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return false;
        }
        $like  = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table ) : $table;
        $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- existence check for optional tables.
        return is_string( $found ) && $found === $table;
    }

    private static function count_table_range( string $table, string $from, string $to ): ?int {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return null;
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
        $sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE created_at >= %s AND created_at <= %s", $from, $to );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
        $count = $wpdb->get_var( $sql );
        if ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) {
            if ( property_exists( $wpdb, 'last_error' ) ) {
                $wpdb->last_error = '';
            }
            return null;
        }
        return null === $count ? 0 : (int) $count;
    }

    private static function availability( string $channel ): array {
        $retention = 0;
        if ( 'app' === $channel && class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            $retention = PressHub_AI_Settings_Storage::get_log_file_retention_days();
        }
        return [ 'retention_days' => $retention ];
    }

    private static function availability_table( string $part, string $table ): array {
        $availability = [];
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            if ( 'token_log' === $part ) {
                $availability['retention_days'] = PressHub_AI_Settings_Storage::get_token_log_retention_days();
            } elseif ( 'audit_log' === $part ) {
                $availability['retention_days'] = PressHub_AI_Settings_Storage::get_audit_log_retention_days();
            } elseif ( 'generation_records' === $part ) {
                $availability['retention_days'] = PressHub_AI_Settings_Storage::get_generation_record_retention_days();
            }
        }
        global $wpdb;
        if ( isset( $wpdb ) && is_object( $wpdb ) ) {
            $min = $wpdb->get_var( "SELECT MIN(created_at) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- internal table name.
            $max = $wpdb->get_var( "SELECT MAX(created_at) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- internal table name.
            $availability['oldest'] = null === $min ? '' : (string) $min;
            $availability['newest'] = null === $max ? '' : (string) $max;
        }
        return $availability;
    }

    /**
     * Recursively strip secret-like keys and mask every string value.
     */
    private static function deep_mask_strip( $value ) {
        if ( is_object( $value ) ) {
            $value = get_object_vars( $value );
        }
        if ( is_array( $value ) ) {
            $out = [];
            foreach ( $value as $key => $item ) {
                if ( is_string( $key ) && self::is_secret_key( $key ) ) {
                    continue;
                }
                $out[ $key ] = self::deep_mask_strip( $item );
            }
            return $out;
        }
        if ( is_string( $value ) ) {
            $masked = class_exists( 'PressHub_AI_Secret_Masker' ) ? PressHub_AI_Secret_Masker::mask_text( $value ) : $value;
            // Approval links carry raw tokens in query parameters (#513 security check): mask the
            // known parameter names and any long token-like query value regardless of its name.
            $masked = preg_replace_callback(
                '~([?&](?:presshub_approval|approval_token|approval|token|reply[_-]?code|raw_reply_code|code|key)=)([^&\s"\'<>#]+)~i',
                static function ( $m ) {
                    $decoded = rawurldecode( $m[2] );
                    $masked_val = class_exists( 'PressHub_AI_Secret_Masker' ) ? PressHub_AI_Secret_Masker::mask_value( $decoded ) : '••••';
                    return $m[1] . $masked_val;
                },
                $masked
            );
            $masked = preg_replace_callback(
                '~([?&][A-Za-z0-9_\-]+=)([A-Za-z0-9_\-%]{32,})(?=[&#\s"\'<>]|$)~',
                static function ( $m ) {
                    $decoded = rawurldecode( $m[2] );
                    $masked_val = class_exists( 'PressHub_AI_Secret_Masker' ) ? PressHub_AI_Secret_Masker::mask_value( $decoded ) : '••••';
                    return $m[1] . $masked_val;
                },
                $masked
            );
            $masked = preg_replace_callback(
                '/(password|passwd|secret|token|api_key|apikey|authorization|cookie|token_hash|reply_code_hash|reply[\s_-]?code)\s*([:=])\s*["\']?([^\s"\',;}\]]+)/i',
                static function ( $m ) {
                    $masked_val = class_exists( 'PressHub_AI_Secret_Masker' ) ? PressHub_AI_Secret_Masker::mask_value( $m[3] ) : '••••';
                    return $m[1] . $m[2] . ' ' . $masked_val;
                },
                $masked
            );
            return is_string( $masked ) ? $masked : $value;
        }
        return $value;
    }

    private static function is_secret_key( string $key ): bool {
        $k = strtolower( $key );
        $blocked = [
            'token', 'token_hash', 'reply_code', 'reply_code_hash', 'raw_token', 'auth_token',
            'access_token', 'refresh_token', 'password', 'passwd', 'pass', 'pwd', 'secret',
            'api_key', 'apikey', 'authorization', 'bearer', 'cookie', 'cookies', 'nonce',
            'user_pass', 'client_secret', 'credential', 'credentials', 'signature',
        ];
        if ( in_array( $k, $blocked, true ) ) {
            return true;
        }
        foreach ( [ '_password', '_passwd', '_secret', '_token', '_token_hash', '_api_key', '_apikey', '_reply_code', '_reply_code_hash', '_authorization', '_cookie' ] as $suffix ) {
            if ( strlen( $k ) > strlen( $suffix ) && substr( $k, -strlen( $suffix ) ) === $suffix ) {
                return true;
            }
        }
        return false;
    }
}
