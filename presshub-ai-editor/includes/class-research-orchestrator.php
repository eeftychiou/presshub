<?php
/**
 * PressHub_AI_Research_Orchestrator — frontier-model core for the research article
 * system (#470 / #473, S2a).
 *
 * Own frontier connection/model row, tool loop (summary returned to the
 * orchestrator; full payload stored and opened on demand through
 * open_tool_result), per-article/per-round turn limits, per-article/per-day
 * estimated cost limits, escalation to human editors, generation records,
 * cuts, audit records and explicit failures (no silent fallback).
 *
 * @package PressHub_AI_Editor
 * @since 2.139.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Research_Orchestrator {

    const ACTION = 'research_orchestrator';
    const KIND   = 'research_orchestrator';

    const DB_VERSION        = '1.0.0';
    const DB_VERSION_OPTION = 'presshub_ai_research_orchestrator_db_version';

    /** Post meta: usage counters/cost for one article. */
    const USAGE_META = '_presshub_research_orchestrator_usage';

    /** Post meta: latest escalation notice for human editors. */
    const NOTICE_META = '_presshub_research_orchestrator_notice';

    /** Post meta: lightweight loop checkpoint for resuming across WP-Cron requests. */
    const CHECKPOINT_META = '_presshub_research_orchestrator_checkpoint';

    /** Default per-request wall-clock budget (seconds) before checkpointing to a fresh cron tick. */
    const DEFAULT_TIME_BUDGET_SECONDS = 300;

    /** Option: per-day estimated cost ledger (date => USD). */
    const DAY_COST_OPTION = 'presshub_ai_research_orchestrator_day_costs';

    /** Option: recent escalation notices (editor/help visibility until S3). */
    const NOTICES_OPTION = 'presshub_ai_research_orchestrator_notices';

    /** Provider types that can serve a text frontier model. */
    const TEXT_PROVIDER_TYPES = [ 'openai', 'anthropic', 'gemini', 'groq', 'mistral', 'deepseek', 'custom_openai', 'ollama_local' ];

    /** Maximum characters of the deterministic summary returned to the orchestrator. */
    const SUMMARY_MAX_CHARS = 700;

    /** Maximum stored payload JSON bytes before a visible cut (large results are clipped, never silently). */
    const PAYLOAD_MAX_BYTES = 2097152;

    /** Round turns kept at the end of round 1 for the first draft (#503). */
    const DRAFT_RESERVE_TURNS = 2;

    /** Hard cap on consecutive blocked/refused tool calls per run, so refunded turns cannot loop forever (#503). */
    const MAX_BLOCKED_TOOL_CALLS = 20;

    /** Maximum multiplier allowed when a human editor authorizes extra turns. */
    const MAX_TURN_MULTIPLIER = 2;

    /** Discovery tools whose verified results merge into the writer evidence (#554 slice 1). */
    const DISCOVERY_TOOLS = [ 'web_search', 'academic_search', 'fetch_source', 'archive_search', 'social_monitor', 'document_portal' ];

    private static bool $hooks_registered = false;

    /** @var callable|null Test seam: fn(): float (seconds). */
    private static $clock = null;

    /** Set (or clear with null) the wall-clock callable used for checkpoint tests. */
    public static function set_clock( ?callable $clock ): void {
        self::$clock = $clock;
    }

    public static function table(): string {
        global $wpdb;
        $prefix = isset( $wpdb ) && is_object( $wpdb ) ? (string) ( $wpdb->prefix ?? 'wp_' ) : 'wp_';
        return $prefix . 'presshub_research_orchestrator_results';
    }

    public static function create_table(): void {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return;
        }
        $table_name      = self::table();
        $charset_collate = method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';
        $sql             = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            result_id varchar(191) NOT NULL,
            post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            round int(10) unsigned NOT NULL DEFAULT 0,
            turn int(10) unsigned NOT NULL DEFAULT 0,
            tool varchar(64) NOT NULL DEFAULT '',
            summary longtext NULL,
            payload longtext NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY result_id (result_id),
            KEY post_id (post_id)
        ) {$charset_collate};";
        if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        if ( function_exists( 'dbDelta' ) ) {
            dbDelta( $sql );
        } elseif ( method_exists( $wpdb, 'query' ) ) {
            $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- internal table DDL.
        }
        update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
    }

    public static function maybe_upgrade(): void {
        if ( (string) get_option( self::DB_VERSION_OPTION, '' ) !== self::DB_VERSION ) {
            self::create_table();
        }
    }

    public static function register_hooks(): void {
        if ( self::$hooks_registered ) {
            return;
        }
        self::$hooks_registered = true;
        add_action( 'delete_post', [ __CLASS__, 'on_delete_post' ] );
    }

    public static function on_delete_post( $post_id ): void {
        $post_id = (int) $post_id;
        if ( $post_id > 0 ) {
            self::purge_post_results( $post_id );
        }
    }

    /* ------------------------------------------------------------------
     * Configuration (own frontier connection/model row)
     * ---------------------------------------------------------------- */

    /**
     * Validate the orchestrator model configuration. Fails loudly; never
     * borrows another model/provider or falls back to a first enabled provider.
     *
     * @return array{provider:string,type:string,model:string,base_url:string}|WP_Error
     */
    public static function configuration() {
        $provider_id = trim( (string) get_option( 'presshub_ai_research_orchestrator_provider', '' ) );
        if ( '' === $provider_id ) {
            return new WP_Error(
                'research_orchestrator_provider_missing',
                __( 'The Research Orchestrator has no provider chosen. Choose its own frontier provider in Settings → AI models.', 'presshub-ai-editor' )
            );
        }
        if ( ! class_exists( 'PressHub_AI_Provider_Store' ) ) {
            return new WP_Error( 'research_orchestrator_provider_store_missing', __( 'The provider store is unavailable; the Research Orchestrator cannot run.', 'presshub-ai-editor' ) );
        }
        $provider = PressHub_AI_Provider_Store::get( $provider_id );
        if ( ! is_array( $provider ) ) {
            return new WP_Error(
                'research_orchestrator_provider_invalid',
                sprintf( /* translators: %s: provider id */ __( 'The Research Orchestrator provider "%s" is not in Connections. Choose its own frontier provider in Settings → AI models.', 'presshub-ai-editor' ), $provider_id )
            );
        }
        if ( empty( $provider['enabled'] ) ) {
            return new WP_Error(
                'research_orchestrator_provider_disabled',
                __( 'The Research Orchestrator provider is switched off in Connections. Enable it or choose another frontier provider.', 'presshub-ai-editor' )
            );
        }
        $type = strtolower( (string) ( $provider['type'] ?? '' ) );
        $key  = trim( (string) ( $provider['api_key'] ?? '' ) );
        if ( ! in_array( $type, self::TEXT_PROVIDER_TYPES, true ) ) {
            return new WP_Error(
                'research_orchestrator_provider_not_text',
                __( 'The Research Orchestrator needs a text provider; choose a frontier-capable text provider for its own connection.', 'presshub-ai-editor' )
            );
        }
        if ( '' === $key && 'ollama_local' !== $type ) {
            return new WP_Error(
                'research_orchestrator_provider_no_key',
                __( 'The Research Orchestrator provider has no API key in Connections.', 'presshub-ai-editor' )
            );
        }
        $model = self::resolve_model( $provider );
        if ( '' === $model ) {
            return new WP_Error(
                'research_orchestrator_model_missing',
                __( 'The Research Orchestrator has no model chosen. Choose its own frontier model in Settings → AI models.', 'presshub-ai-editor' )
            );
        }
        $estimate = PressHub_AI_Cost_Estimator::estimate( [
            'action_trigger'    => self::ACTION,
            'provider'          => $type,
            'model'             => $model,
            'prompt_tokens'     => 1,
            'completion_tokens' => 1,
            'status'            => 'success',
        ] );
        if ( empty( $estimate['priced'] ) ) {
            return new WP_Error(
                'research_orchestrator_model_unpriced',
                sprintf( /* translators: %s: model id */ __( 'The Research Orchestrator model "%s" has no price in the cost estimator, so the cost limits cannot be enforced. Add its price with the presshub_ai_cost_prices filter or choose a priced model.', 'presshub-ai-editor' ), $model )
            );
        }
        $asset = self::prompt_asset_path();
        if ( '' === $asset || ! is_readable( $asset ) ) {
            return new WP_Error( 'research_orchestrator_prompt_missing', __( 'The Research Orchestrator prompt asset is missing.', 'presshub-ai-editor' ) );
        }
        return [
            'provider' => $provider_id,
            'type'     => $type,
            'model'    => $model,
            'base_url' => (string) ( $provider['base_url'] ?? '' ),
        ];
    }

    /**
     * The model the orchestrator uses from its validated provider record: its
     * own explicit model override, then that provider's model override, then
     * the provider's default_model (normalized) — the same order as the AI
     * models row and API client (#493). Never another task's or provider's
     * model; '' when none is set.
     *
     * @param array $provider Validated provider record.
     */
    public static function resolve_model( array $provider ): string {
        $model = trim( (string) get_option( 'presshub_ai_research_orchestrator_model', '' ) );
        if ( '' === $model ) {
            $provider_id = (string) ( $provider['id'] ?? '' );
            $type        = (string) ( $provider['type'] ?? '' );
            if ( '' !== $provider_id && $provider_id !== $type ) {
                $model = trim( (string) get_option( 'presshub_ai_model_' . $provider_id, '' ) );
            }
        }
        if ( '' === $model ) {
            $model = trim( (string) ( $provider['default_model'] ?? '' ) );
        }
        if ( '' === $model ) {
            return '';
        }
        return class_exists( 'PressHub_Model_Catalog' )
            ? PressHub_Model_Catalog::normalize( $model )
            : (string) preg_replace( '#^models/#', '', $model );
    }

    /** Setup Check problem text when research articles are on and the orchestrator model is invalid. */
    public static function setup_problem(): string {
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) || ! PressHub_AI_Settings_Storage::get_research_articles_enabled() ) {
            return '';
        }
        $config = self::configuration();
        if ( is_wp_error( $config ) ) {
            return sprintf(
                /* translators: %s: reason the orchestrator cannot run */
                __( 'Daily research articles are switched on, but the Research Orchestrator cannot run: %s', 'presshub-ai-editor' ),
                $config->get_error_message()
            );
        }
        return '';
    }

    private static function prompt_asset_path(): string {
        return dirname( __DIR__ ) . '/assets/prompts/research/orchestrator.txt';
    }

    public static function system_prompt(): string {
        $path = self::prompt_asset_path();
        if ( ! is_readable( $path ) ) {
            throw new RuntimeException( 'Research orchestrator prompt asset is missing.' );
        }
        $content = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin asset.
        if ( '' === trim( $content ) ) {
            throw new RuntimeException( 'Research orchestrator prompt asset is empty.' );
        }
        return $content;
    }

    /* ------------------------------------------------------------------
     * Settings and limits
     * ---------------------------------------------------------------- */

    public static function limits(): array {
        return [
            'max_turns_per_article' => PressHub_AI_Settings_Storage::get_research_orchestrator_max_turns_per_article(),
            'max_turns_per_round'   => PressHub_AI_Settings_Storage::get_research_orchestrator_max_turns_per_round(),
            'max_cost_per_article'  => PressHub_AI_Settings_Storage::get_research_max_cost_per_article(),
            'max_cost_per_day'      => PressHub_AI_Settings_Storage::get_research_max_cost_per_day(),
            'round_max_searches'    => PressHub_AI_Settings_Storage::get_research_round_max_searches(),
            'round_max_loops'       => PressHub_AI_Settings_Storage::get_research_round_max_loops(),
        ];
    }

    /** Read usage + persisted cost ledger for an article/round. */
    public static function usage( int $post_id, string $date, int $round = 1 ): array {
        $usage = [
            'article_turns'     => 0,
            'round'             => max( 1, $round ),
            'round_turns'       => 0,
            'round_searches'    => 0,
            'round1_searches'   => 0,
            'extra_turns'       => 0,
            'extra_round_turns' => 0,
            // #623: question id that already received answered-resume headroom.
            'headroom_qid'      => 0,
            'cost_article_usd'  => 0.0,
            'cost_day_date'     => $date,
            'cost_day_usd'      => 0.0,
        ];
        if ( $post_id > 0 ) {
            $meta = get_post_meta( $post_id, self::USAGE_META, true );
            if ( is_array( $meta ) ) {
                $usage['article_turns']     = max( 0, (int) ( $meta['article_turns'] ?? 0 ) );
                $usage['round']             = max( 1, (int) ( $meta['round'] ?? $round ) );
                $usage['round_turns']       = max( 0, (int) ( $meta['round_turns'] ?? 0 ) );
                $usage['round_searches']    = max( 0, (int) ( $meta['round_searches'] ?? 0 ) );
                $usage['round1_searches']   = max( 0, (int) ( $meta['round1_searches'] ?? 0 ) );
                $usage['extra_turns']       = max( 0, (int) ( $meta['extra_turns'] ?? 0 ) );
                $usage['extra_round_turns'] = max( 0, (int) ( $meta['extra_round_turns'] ?? 0 ) );
                $usage['headroom_qid']      = max( 0, (int) ( $meta['headroom_qid'] ?? 0 ) );
                $usage['cost_article_usd']  = max( 0.0, (float) ( $meta['cost_article_usd'] ?? 0.0 ) );
            }
        }
        if ( $usage['round'] !== max( 1, $round ) ) {
            $usage['round']             = max( 1, $round );
            $usage['round_turns']       = 0;
            $usage['round_searches']    = 0;
            $usage['extra_round_turns'] = 0;
            $usage['headroom_qid']      = 0;
        }
        $days = get_option( self::DAY_COST_OPTION, [] );
        if ( is_array( $days ) && isset( $days[ $date ] ) ) {
            $usage['cost_day_usd'] = max( 0.0, (float) $days[ $date ] );
        }
        return $usage;
    }

    private static function save_usage( int $post_id, string $date, array $usage ): void {
        if ( $post_id > 0 ) {
            update_post_meta( $post_id, self::USAGE_META, [
                'article_turns'     => max( 0, (int) $usage['article_turns'] ),
                'round'             => max( 1, (int) $usage['round'] ),
                'round_turns'       => max( 0, (int) $usage['round_turns'] ),
                'round_searches'    => max( 0, (int) ( $usage['round_searches'] ?? 0 ) ),
                'round1_searches'   => max( 0, (int) ( $usage['round1_searches'] ?? 0 ) ),
                'extra_turns'       => max( 0, (int) ( $usage['extra_turns'] ?? 0 ) ),
                'extra_round_turns' => max( 0, (int) ( $usage['extra_round_turns'] ?? 0 ) ),
                'headroom_qid'      => max( 0, (int) ( $usage['headroom_qid'] ?? 0 ) ),
                'cost_article_usd'  => round( max( 0.0, (float) $usage['cost_article_usd'] ), 6 ),
            ] );
        }
        // #580: the day total is only ever increased through add_day_cost().
    }

    /**
     * Record estimated cost for an article/day (used by callers/tests and the
     * loop after tool/worker calls). Returns the updated usage.
     */
    public static function record_cost( int $post_id, string $date, float $usd, int $round = 0 ): array {
        $usd   = max( 0.0, $usd );
        if ( $round <= 0 ) {
            $meta  = $post_id > 0 ? get_post_meta( $post_id, self::USAGE_META, true ) : [];
            $round = is_array( $meta ) && ! empty( $meta['round'] ) ? max( 1, (int) $meta['round'] ) : 1;
        }
        $usage = self::usage( $post_id, $date, $round );
        $usage['cost_article_usd'] += $usd;
        $usage['cost_day_usd']      = self::add_day_cost( $date, $usd );
        self::save_usage( $post_id, $date, $usage );
        return $usage;
    }

    /** Effective turn limits including authorized extras, hard-capped at MAX_TURN_MULTIPLIER × base. */
    public static function effective_turn_limits( array $usage, ?array $limits = null ): array {
        $limits        = is_array( $limits ) ? $limits : self::limits();
        $base_article  = max( 0, (int) ( $limits['max_turns_per_article'] ?? 0 ) );
        $base_round    = max( 0, (int) ( $limits['max_turns_per_round'] ?? 0 ) );
        $max_article   = $base_article * self::MAX_TURN_MULTIPLIER;
        $max_round     = $base_round * self::MAX_TURN_MULTIPLIER;
        $extra_article = min( $base_article, max( 0, (int) ( $usage['extra_turns'] ?? 0 ) ) );
        $extra_round   = min( $base_round, max( 0, (int) ( $usage['extra_round_turns'] ?? 0 ) ) );
        return [
            'base_article'            => $base_article,
            'base_round'              => $base_round,
            'max_article'             => $max_article,
            'max_round'               => $max_round,
            'extra_article'           => $extra_article,
            'extra_round'             => $extra_round,
            'article_limit'           => min( $max_article, $base_article + $extra_article ),
            'round_limit'             => min( $max_round, $base_round + $extra_round ),
            'remaining_article_extra' => max( 0, $base_article - $extra_article ),
            'remaining_round_extra'   => max( 0, $base_round - $extra_round ),
        ];
    }

    /** Whether a human editor may still authorize extra turns (strictly bounded at 2× base limits). */
    public static function can_authorize_extra_turns( int $post_id, string $date, string $code = '', ?array $limits = null ): bool {
        $stored_meta = $post_id > 0 ? get_post_meta( $post_id, self::USAGE_META, true ) : [];
        $round       = is_array( $stored_meta ) && ! empty( $stored_meta['round'] ) ? max( 1, (int) $stored_meta['round'] ) : 1;
        $usage       = self::usage( $post_id, $date, $round );
        $eff         = self::effective_turn_limits( $usage, $limits );
        if ( (int) $usage['article_turns'] >= (int) $eff['max_article'] ) {
            return false;
        }
        if ( 'max_turns_per_article' === $code ) {
            return (int) $eff['remaining_article_extra'] > 0;
        }
        if ( 'max_turns_per_round' === $code ) {
            return (int) $usage['round_turns'] < (int) $eff['max_round']
                && ( (int) $eff['remaining_article_extra'] > 0 || (int) $usage['article_turns'] < (int) $eff['article_limit'] );
        }
        return (int) $eff['remaining_article_extra'] > 0;
    }

    /** Grant a bounded extra-turn allowance for a human CONTINUE reply (hard-capped at 2× max turns). */
    public static function grant_extra_turns( int $post_id, string $date, int $turns, int $round = 0 ): array {
        $stored_meta = $post_id > 0 ? get_post_meta( $post_id, self::USAGE_META, true ) : [];
        $prev_round  = is_array( $stored_meta ) && ! empty( $stored_meta['round'] ) ? max( 1, (int) $stored_meta['round'] ) : 1;
        if ( $round <= 0 ) {
            $round = $prev_round;
        }
        $same_round        = ( $round === $prev_round );
        $usage             = self::usage( $post_id, $date, $round );
        $limits            = self::limits();
        $max_article_extra = max( 0, (int) ( $limits['max_turns_per_article'] ?? 0 ) );
        $max_round_extra   = max( 0, (int) ( $limits['max_turns_per_round'] ?? 0 ) );
        $grant             = max( 0, $turns );
        $usage['extra_turns'] = min( $max_article_extra, max( 0, (int) ( $usage['extra_turns'] ?? 0 ) ) + $grant );
        if ( $same_round ) {
            $usage['extra_round_turns'] = min( $max_round_extra, max( 0, (int) ( $usage['extra_round_turns'] ?? 0 ) ) + $grant );
        } else {
            $usage['extra_round_turns'] = 0;
        }
        self::save_usage( $post_id, $date, $usage );
        return $usage;
    }

    /** Manual retry / new round: clear extra turns and round counters, keep article/cost totals. */
    public static function reset_round_budget( int $post_id, string $date ): array {
        $usage = self::usage( $post_id, $date, 1 );
        $usage['round']             = 1;
        $usage['round_turns']       = 0;
        $usage['round_searches']    = 0;
        $usage['round1_searches']   = 0;
        $usage['extra_turns']       = 0;
        $usage['extra_round_turns'] = 0;
        $usage['headroom_qid']      = 0;
        self::save_usage( $post_id, $date, $usage );
        return $usage;
    }

    /**
     * #623: resuming from an answered non-limit question grants only the turn
     * headroom still missing so at least one base round of turns remains from
     * the current counters (round and article), never at a cost-cap stop and
     * strictly inside the 2x cap. Logged/audited with the real grant and
     * remembered per question id so retries do not stack.
     */
    private static function grant_answered_question_headroom( array $context, int $post_id, string $date, int $round, array $usage, array $limits ): array {
        $question_id = max( 0, (int) ( $context['resume_question_id'] ?? 0 ) );
        if ( $question_id <= 0 ) {
            return $usage;
        }
        if ( (int) ( $usage['headroom_qid'] ?? 0 ) === $question_id ) {
            return $usage;
        }
        $answer = null;
        foreach ( (array) ( $context['human_answers'] ?? [] ) as $row ) {
            if ( is_array( $row ) && (int) ( $row['question_id'] ?? 0 ) === $question_id ) {
                $answer = $row;
                break;
            }
        }
        if ( ! is_array( $answer ) ) {
            return $usage;
        }
        $status = sanitize_key( (string) ( $answer['status'] ?? '' ) );
        if ( ! in_array( $status, [ 'answered', 'declined' ], true ) ) {
            return $usage;
        }
        $reason = sanitize_key( (string) ( $answer['reason'] ?? '' ) );
        if ( in_array( $reason, [ 'max_turns_per_article', 'max_turns_per_round', 'max_cost_per_article', 'max_cost_per_day' ], true ) ) {
            return $usage;
        }
        if ( null !== self::cost_limit_stop( $usage, $limits ) ) {
            return $usage;
        }
        $base_round   = max( 0, (int) ( $limits['max_turns_per_round'] ?? 0 ) );
        $base_article = max( 0, (int) ( $limits['max_turns_per_article'] ?? 0 ) );
        if ( $base_round <= 0 || ! self::can_authorize_extra_turns( $post_id, $date, 'max_turns_per_round', $limits ) ) {
            return $usage;
        }
        $before = self::effective_turn_limits( $usage, $limits );
        // Leave at least one base round of turns available from the current counters, inside 2x caps.
        $target_round_limit   = min( (int) $before['max_round'], (int) $usage['round_turns'] + $base_round );
        $target_article_limit = min( (int) $before['max_article'], (int) $usage['article_turns'] + $base_round );
        $add_round   = max( 0, $target_round_limit - (int) $before['round_limit'] );
        $add_article = max( 0, $target_article_limit - (int) $before['article_limit'] );
        if ( 0 === $add_round && 0 === $add_article ) {
            $usage['headroom_qid'] = $question_id;
            self::save_usage( $post_id, $date, $usage );
            return $usage;
        }
        $usage['extra_round_turns'] = min( $base_round, max( 0, (int) ( $usage['extra_round_turns'] ?? 0 ) ) + $add_round );
        $usage['extra_turns']       = min( $base_article, max( 0, (int) ( $usage['extra_turns'] ?? 0 ) ) + $add_article );
        $usage['headroom_qid']      = $question_id;
        self::save_usage( $post_id, $date, $usage );
        $after = self::effective_turn_limits( $usage, $limits );
        $granted_round   = (int) $after['extra_round'] - (int) $before['extra_round'];
        $granted_article = (int) $after['extra_article'] - (int) $before['extra_article'];
        self::log_and_audit( 'info', 'Research Orchestrator granted bounded turn headroom after an editor answered a non-limit question.', [
            'action'               => self::ACTION,
            'post_id'              => $post_id,
            'date'                 => $date,
            'round'                => $round,
            'question_id'          => $question_id,
            'reason_code'          => $reason,
            'answer_status'        => $status,
            'event'                => 'answered_question_headroom',
            'turn_limit'           => 'round',
            'granted_turns'        => $granted_round,
            'granted_article_turns' => $granted_article,
            'extra_turns'          => (int) $usage['extra_turns'],
            'extra_round_turns'    => (int) $usage['extra_round_turns'],
            'round_limit_before'   => (int) $before['round_limit'],
            'round_limit_after'    => (int) $after['round_limit'],
            'article_limit_before' => (int) $before['article_limit'],
            'article_limit_after'  => (int) $after['article_limit'],
            'max_round_limit'      => (int) $after['max_round'],
            'max_article_limit'    => (int) $after['max_article'],
        ] );
        return $usage;
    }

    /**
     * #580: estimated cost of the calls this PHP request logged since a mark
     * from latest_token_log_id(). Only this request's own calls count, so
     * AI work elsewhere on the site is never charged to the article, and
     * there is no row cap.
     */
    private static function cost_from_token_logs_since( int $mark ): float {
        if ( ! class_exists( 'PressHub_AI_Token_Logger' ) || ! method_exists( 'PressHub_AI_Token_Logger', 'request_cost_since' ) ) {
            return 0.0;
        }
        return PressHub_AI_Token_Logger::request_cost_since( $mark );
    }

    /** #580: a mark in this request's own cost ledger (see cost_from_token_logs_since()). */
    private static function latest_token_log_id(): int {
        if ( ! class_exists( 'PressHub_AI_Token_Logger' ) || ! method_exists( 'PressHub_AI_Token_Logger', 'request_cost_mark' ) ) {
            return 0;
        }
        return PressHub_AI_Token_Logger::request_cost_mark();
    }

    /** #580: public mark/measure pair for callers outside the loop (evidence build, post preparation). */
    public static function cost_mark(): int {
        return self::latest_token_log_id();
    }

    /**
     * #580: charge the calls logged since $mark to the article and the day.
     * Updates $usage in place and saves it. Returns the charged USD.
     */
    private static function charge( int $post_id, string $date, array &$usage, int $mark ): float {
        $delta = self::cost_from_token_logs_since( $mark );
        if ( $delta > 0 ) {
            $usage['cost_article_usd'] = (float) ( $usage['cost_article_usd'] ?? 0.0 ) + $delta;
            $usage['cost_day_usd']     = self::add_day_cost( $date, $delta );
            self::save_usage( $post_id, $date, $usage );
        }
        return $delta;
    }

    /**
     * #580: add to the day's spend. With the real options table this is a
     * compare-and-swap on the stored row (retried a few times), so two
     * requests adding at the same moment cannot lose each other's cost.
     * Without it (unit-test stubs) it adds to a freshly read copy.
     * Returns the new day total.
     */
    private static function add_day_cost( string $date, float $usd ): float {
        $usd = max( 0.0, $usd );
        global $wpdb;
        $atomic = isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_var' );
        if ( $atomic ) {
            for ( $try = 0; $try < 8; $try++ ) {
                $raw  = $wpdb->get_var( $wpdb->prepare( "SELECT `option_value` FROM `{$wpdb->options}` WHERE `option_name` = %s", self::DAY_COST_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $days = null === $raw ? [] : ( function_exists( 'maybe_unserialize' ) ? maybe_unserialize( (string) $raw ) : @unserialize( (string) $raw, [ 'allowed_classes' => false ] ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
                $days = self::add_to_days( is_array( $days ) ? $days : [], $date, $usd );
                $next = function_exists( 'maybe_serialize' ) ? maybe_serialize( $days ) : serialize( $days ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
                if ( null === $raw ) {
                    $done = 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no')", self::DAY_COST_OPTION, $next ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                } else {
                    $done = 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET `option_value` = %s WHERE `option_name` = %s AND `option_value` = %s", $next, self::DAY_COST_OPTION, (string) $raw ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                    // An unchanged value (rounding to zero) matches no row but is fine.
                    $done = $done || $next === (string) $raw;
                }
                if ( $done ) {
                    if ( function_exists( 'wp_cache_delete' ) ) {
                        wp_cache_delete( self::DAY_COST_OPTION, 'options' );
                        wp_cache_delete( 'notoptions', 'options' );
                    }
                    return (float) $days[ $date ];
                }
            }
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Research day cost could not be updated atomically after several tries; writing it directly.', [ 'date' => $date ] );
            }
        }
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( self::DAY_COST_OPTION, 'options' );
        }
        $days = get_option( self::DAY_COST_OPTION, [] );
        $days = self::add_to_days( is_array( $days ) ? $days : [], $date, $usd );
        update_option( self::DAY_COST_OPTION, $days, false );
        return (float) $days[ $date ];
    }

    /** Add $usd to $days[$date] and keep the last 30 days. */
    private static function add_to_days( array $days, string $date, float $usd ): array {
        $days[ $date ] = round( max( 0.0, (float) ( $days[ $date ] ?? 0.0 ) + $usd ), 6 );
        if ( count( $days ) > 30 ) {
            ksort( $days );
            $days = array_slice( $days, -30, null, true );
        }
        return $days;
    }

    /* ------------------------------------------------------------------
     * Tool results store
     * ---------------------------------------------------------------- */

    /**
     * Generate a result id that is unique per post/round/turn/sequence.
     */
    public static function make_result_id( int $post_id, int $round, int $turn, int $seq = 1 ): string {
        return 'result:' . $post_id . ':' . $round . ':' . $turn . ':' . $seq;
    }

    public static function store_result( string $result_id, string $tool, array $payload, string $summary, array $context = [] ): bool {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return false;
        }
        $post_id = max( 0, (int) ( $context['post_id'] ?? 0 ) );
        $round   = max( 0, (int) ( $context['round'] ?? 0 ) );
        $turn    = max( 0, (int) ( $context['turn'] ?? 0 ) );
        $json    = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $json ) ) {
            $json = '{}';
        }
        $raw_len = strlen( $json );
        if ( $raw_len > self::PAYLOAD_MAX_BYTES ) {
            $json = substr( $json, 0, self::PAYLOAD_MAX_BYTES );
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::note_material( self::ACTION, 'tool payload ' . $result_id, 'clipped', self::PAYLOAD_MAX_BYTES, $raw_len, self::PAYLOAD_MAX_BYTES, 'bytes' );
            }
        }
        $row = [
            'result_id'  => $result_id,
            'post_id'    => $post_id,
            'round'      => $round,
            'turn'       => $turn,
            'tool'       => $tool,
            'summary'    => $summary,
            'payload'    => $json,
            'created_at' => gmdate( 'Y-m-d H:i:s' ),
        ];
        $inserted = $wpdb->replace( self::table(), $row );
        return false !== $inserted;
    }

    /**
     * Open one stored result by result_id (from the same article if known).
     *
     * @return array{result_id:string,tool:string,summary:string,payload:array,created_at:string}|WP_Error
     */
    public static function get_result( string $result_id, int $post_id = 0 ) {
        global $wpdb;
        $result_id = trim( $result_id );
        if ( '' === $result_id ) {
            return new WP_Error( 'research_orchestrator_result_missing', __( 'No result id was given to open.', 'presshub-ai-editor' ) );
        }
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
            return new WP_Error( 'research_orchestrator_result_store_unavailable', __( 'The orchestrator result store is unavailable.', 'presshub-ai-editor' ) );
        }
        $table = self::table();
        if ( $post_id > 0 ) {
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d", $post_id ), ARRAY_A );
        } else {
            $rows = $wpdb->get_results( "SELECT * FROM {$table}", ARRAY_A );
        }
        foreach ( (array) $rows as $row ) {
            if ( (string) ( $row['result_id'] ?? '' ) === $result_id ) {
                $payload = json_decode( (string) ( $row['payload'] ?? '' ), true );
                return [
                    'result_id'  => $result_id,
                    'tool'       => (string) ( $row['tool'] ?? '' ),
                    'summary'    => (string) ( $row['summary'] ?? '' ),
                    'payload'    => is_array( $payload ) ? $payload : [],
                    'created_at' => (string) ( $row['created_at'] ?? '' ),
                ];
            }
        }
        return new WP_Error( 'research_orchestrator_result_not_found', sprintf( /* translators: %s: result id */ __( 'No stored tool result with id %s.', 'presshub-ai-editor' ), $result_id ) );
    }

    public static function purge_post_results( int $post_id ): void {
        global $wpdb;
        if ( $post_id > 0 && isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'delete' ) ) {
            $wpdb->delete( self::table(), [ 'post_id' => $post_id ] );
        }
        self::clear_checkpoint( $post_id );
    }

    /** Load a saved loop checkpoint for a post, optionally requiring a matching scope. */
    public static function load_checkpoint( int $post_id, string $scope = '' ): ?array {
        if ( $post_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
            return null;
        }
        $cp = get_post_meta( $post_id, self::CHECKPOINT_META, true );
        if ( ! is_array( $cp ) || empty( $cp ) ) {
            return null;
        }
        if ( '' !== $scope && (string) ( $cp['scope'] ?? '' ) !== $scope ) {
            return null;
        }
        return $cp;
    }

    /** Persist a lightweight loop checkpoint (never stores evidence_pack or request blobs). */
    private static function save_checkpoint( int $post_id, array $checkpoint ): void {
        if ( $post_id > 0 && function_exists( 'update_post_meta' ) ) {
            unset( $checkpoint['evidence_pack'], $checkpoint['request'] );
            update_post_meta( $post_id, self::CHECKPOINT_META, $checkpoint );
        }
    }

    /** Remove any saved loop checkpoint for a post. */
    public static function clear_checkpoint( int $post_id ): void {
        if ( $post_id > 0 && function_exists( 'delete_post_meta' ) ) {
            delete_post_meta( $post_id, self::CHECKPOINT_META );
        }
    }

    /** Persist newly merged discovery evidence immediately so crashes never lose verified sources. */
    private static function persist_merged_evidence( int $post_id, array $request, array $evidence_pack ): void {
        if ( $post_id <= 0 ) {
            return;
        }
        if ( class_exists( 'PressHub_AI_Journalist_History' ) && method_exists( 'PressHub_AI_Journalist_History', 'record_work_request' ) ) {
            PressHub_AI_Journalist_History::record_work_request( $post_id, $request, $evidence_pack );
        }
        if ( function_exists( 'update_post_meta' ) ) {
            $verified_meta = array_values( (array) ( $evidence_pack['verified_sources'] ?? [] ) );
            if ( class_exists( 'PressHub_AI_Research_Articles' ) && defined( 'PressHub_AI_Research_Articles::META_SOURCES' ) ) {
                update_post_meta( $post_id, PressHub_AI_Research_Articles::META_SOURCES, $verified_meta );
            }
            update_post_meta( $post_id, '_sources', $verified_meta );
        }
    }

    /**
     * #476 S3: list stored tool result summaries for one article, grouped
     * read-only for the Hub view (the full payload is never returned here).
     *
     * @return array<int,array{result_id:string,post_id:int,round:int,turn:int,tool:string,summary:string,created_at:string}>
     */
    public static function results_for_post( int $post_id ): array {
        global $wpdb;
        if ( $post_id <= 0 || ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
            return [];
        }
        $table = self::table();
        $rows  = $wpdb->get_results( $wpdb->prepare( "SELECT result_id, post_id, round, turn, tool, summary, created_at FROM {$table} WHERE post_id = %d", $post_id ), ARRAY_A );
        $out   = [];
        foreach ( (array) $rows as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $out[] = [
                'result_id'  => (string) ( $row['result_id'] ?? '' ),
                'post_id'    => (int) ( $row['post_id'] ?? 0 ),
                'round'      => (int) ( $row['round'] ?? 0 ),
                'turn'       => (int) ( $row['turn'] ?? 0 ),
                'tool'       => (string) ( $row['tool'] ?? '' ),
                'summary'    => (string) ( $row['summary'] ?? '' ),
                'created_at' => (string) ( $row['created_at'] ?? '' ),
            ];
        }
        usort( $out, static function ( $a, $b ) {
            return [ (int) $a['round'], (int) $a['turn'], (string) $a['result_id'] ] <=> [ (int) $b['round'], (int) $b['turn'], (string) $b['result_id'] ];
        } );
        return $out;
    }

    /**
     * #476 S3: prune stored tool results older than the retention setting
     * (or the given number of days). Deletes only the expired rows and
     * records the pruning in the audit log.
     *
     * @param int|null $days Days to keep; null uses the setting.
     * @return int Number of rows pruned.
     */
    public static function prune_old_results( ?int $days = null ): int {
        global $wpdb;
        if ( null === $days ) {
            $days = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_orchestrator_result_retention_days() : 30;
        }
        $days = max( 1, (int) $days );
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) || ! method_exists( $wpdb, 'delete' ) ) {
            return 0;
        }
        $table  = self::table();
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * 86400 );
        $rows   = $wpdb->get_results( "SELECT result_id, created_at FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- internal table name.
        $pruned = 0;
        foreach ( (array) $rows as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $created = (string) ( $row['created_at'] ?? '' );
            if ( '' !== $created && $created < $cutoff && '' !== (string) ( $row['result_id'] ?? '' ) ) {
                if ( false !== $wpdb->delete( $table, [ 'result_id' => (string) $row['result_id'] ] ) ) {
                    $pruned++;
                }
            }
        }
        if ( $pruned > 0 ) {
            if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
                PressHub_AI_Audit_Logger::log( 'research_orchestrator_results_pruned', 'research_orchestrator', '', [
                    'days' => $days, 'cutoff' => $cutoff, 'pruned' => $pruned,
                ] );
            }
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::info( 'Research Orchestrator pruned stored tool results older than the retention window.', [
                    'action' => self::ACTION, 'days' => $days, 'cutoff' => $cutoff, 'pruned' => $pruned,
                ] );
            }
        }
        return $pruned;
    }

    public static function clear_all_results(): void {
        global $wpdb;
        if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) ) {
            $wpdb->query( 'TRUNCATE TABLE ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- internal table name.
        }
    }

    /* ------------------------------------------------------------------
     * Tool registry / executor
     * ---------------------------------------------------------------- */

    /**
     * Registered tools. S2c adds the approval tools.
     *
     * @return array<string,array>
     */
    public static function tools(): array {
        $tools = [
            'web_search' => [
                'label'       => __( 'Web search', 'presshub-ai-editor' ),
                'description' => 'Search the web in Greek, English, Turkish (and allowed extra languages). Args: queries (structured array), options.',
                'cost_class'  => 'search',
                'required'    => [ 'queries' ],
                'call'        => static function ( array $args ) {
                    if ( ! class_exists( 'PressHub_AI_Web_Search' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'Web search is unavailable.', 'presshub-ai-editor' ) );
                    }
                    return PressHub_AI_Web_Search::search( (array) ( $args['queries'] ?? [] ), (array) ( $args['options'] ?? [] ) );
                },
            ],
            'academic_search' => [
                'label'       => __( 'Academic search', 'presshub-ai-editor' ),
                'description' => 'Search scholarly papers via OpenAlex and Crossref (DOI metadata, verified links, recorded drops/cuts). Args: queries (strings or {query,language} entries), language (optional), filters {from_year,to_year}.',
                'cost_class'  => 'academic_api',
                'required'    => [ 'queries' ],
                'call'        => static function ( array $args ) {
                    if ( ! class_exists( 'PressHub_AI_Academic_Search' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'Academic search is unavailable.', 'presshub-ai-editor' ) );
                    }
                    return PressHub_AI_Academic_Search::search( (array) ( $args['queries'] ?? [] ), [
                        'language' => (string) ( $args['language'] ?? '' ),
                        'filters'  => (array) ( $args['filters'] ?? [] ),
                    ] );
                },
            ],
            'fetch_source' => [
                'label'       => __( 'Fetch source', 'presshub-ai-editor' ),
                'description' => 'Validate and safely fetch one public URL. Args: url.',
                'cost_class'  => 'network',
                'required'    => [ 'url' ],
                'call'        => static function ( array $args, array $context = [] ) {
                    if ( ! class_exists( 'PressHub_AI_Research_Web_Fetch' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'Safe fetch is unavailable.', 'presshub-ai-editor' ) );
                    }
                    $url = esc_url_raw( (string) ( $args['url'] ?? '' ) );
                    $valid = PressHub_AI_Research_Web_Fetch::validate_url( $url );
                    if ( is_wp_error( $valid ) ) {
                        return $valid;
                    }
                    return PressHub_AI_Research_Web_Fetch::fetch( $url, [
                        'post_id' => (int) ( $context['post_id'] ?? 0 ),
                        'date'    => (string) ( $context['date'] ?? '' ),
                    ] );
                },
            ],
            'build_evidence' => [
                'label'       => __( 'Build evidence pack', 'presshub-ai-editor' ),
                'description' => 'Build or refresh the evidence pack with cuts and per-source keeps/drops. Args: topic, options.',
                'cost_class'  => 'research',
                'required'    => [ 'topic' ],
                'call'        => static function ( array $args ) {
                    if ( ! class_exists( 'PressHub_AI_Research_Evidence' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'Evidence pack is unavailable.', 'presshub-ai-editor' ) );
                    }
                    return PressHub_AI_Research_Evidence::build( (array) ( $args['topic'] ?? [] ), (array) ( $args['options'] ?? [] ) );
                },
            ],
            'memory_recall' => [
                'label'       => __( 'Memory recall', 'presshub-ai-editor' ),
                'description' => 'Queue/read cached long-term memory recall. Args: date, slug, queries, wait_seconds.',
                'cost_class'  => 'background',
                'required'    => [ 'date', 'slug' ],
                'call'        => static function ( array $args ) {
                    if ( ! class_exists( 'PressHub_AI_Memory_Bridge' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'Memory recall is unavailable.', 'presshub-ai-editor' ) );
                    }
                    $date   = (string) ( $args['date'] ?? '' );
                    $slug   = (string) ( $args['slug'] ?? '' );
                    $queries = array_values( array_filter( array_map( 'strval', (array) ( $args['queries'] ?? [] ) ), 'strlen' ) );
                    $keys   = $queries ? PressHub_AI_Memory_Bridge::queue_research_topic( $date, $slug, $queries ) : [ $slug ];
                    $wait   = max( 0, (int) ( $args['wait_seconds'] ?? 0 ) );
                    $missing = [];
                    PressHub_AI_Memory_Bridge::wait_for_research_recall( $date, $keys, $wait, $missing );
                    $cuts = [];
                    $items = PressHub_AI_Memory_Bridge::research_memories( $date, $keys, self::ACTION, $cuts );
                    return [ 'memories' => $items, 'cuts' => $cuts, 'missing' => $missing ];
                },
            ],
            'dossier_read' => [
                'label'       => __( 'Read dossier', 'presshub-ai-editor' ),
                'description' => 'Read the day\'s internal Daily Dossier (background only, never citable). Args: date, story_key.',
                'cost_class'  => 'deterministic',
                'required'    => [ 'date' ],
                'call'        => static function ( array $args ) {
                    if ( ! class_exists( 'PressHub_AI_Daily_Dossier' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'Daily Dossier is unavailable.', 'presshub-ai-editor' ) );
                    }
                    $dossier = PressHub_AI_Daily_Dossier::load( (string) ( $args['date'] ?? '' ) );
                    if ( null === $dossier ) {
                        return [ 'dossier' => null, 'stories' => [] ];
                    }
                    $stories = (array) ( $dossier['stories'] ?? [] );
                    $key = (string) ( $args['story_key'] ?? '' );
                    if ( '' !== $key ) {
                        $story = $stories[ $key ] ?? null;
                        return [ 'story_key' => $key, 'story' => $story, 'rendered' => is_array( $story ) ? PressHub_AI_Daily_Dossier::render_story( $story, $dossier, true ) : '' ];
                    }
                    return [ 'dossier' => $dossier, 'stories' => $stories ];
                },
            ],
            'document_portal' => [
                'label'       => __( 'Read Document Portal', 'presshub-ai-editor' ),
                'description' => 'Read Document Portal filings. Args: none/filters.',
                'cost_class'  => 'deterministic',
                'required'    => [],
                'call'        => static function () {
                    if ( ! class_exists( 'PressHub_AI_Document_Portal' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'Document Portal is unavailable.', 'presshub-ai-editor' ) );
                    }
                    return PressHub_AI_Document_Portal::load();
                },
            ],
            'social_monitor' => [
                'label'       => __( 'Search social monitor', 'presshub-ai-editor' ),
                'description' => 'Read public monitored social posts with public links, filtered by topic. Args: query (or topic/keywords), language (el/en/tr/...), date or since/until (YYYY-MM-DD), limit. Never marks posts as used.',
                'cost_class'  => 'deterministic',
                'required'    => [],
                'call'        => static function ( array $args = [], array $context = [] ) {
                    if ( ! class_exists( 'PressHub_AI_Social_Monitor' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'Social monitor is unavailable.', 'presshub-ai-editor' ) );
                    }
                    if ( method_exists( 'PressHub_AI_Social_Monitor', 'search' ) ) {
                        return PressHub_AI_Social_Monitor::search( $args );
                    }
                    return PressHub_AI_Social_Monitor::load();
                },
            ],
            'archive_search' => [
                'label'       => __( 'Search own archive', 'presshub-ai-editor' ),
                'description' => 'Find published PressHub articles by relevance, excluding the current article. Args: query, exclude_post_id, limit.',
                'cost_class'  => 'deterministic',
                'required'    => [],
                'call'        => static function ( array $args ) {
                    if ( ! function_exists( 'get_posts' ) ) {
                        return [];
                    }
                    $limit = max( 1, min( 50, (int) ( $args['limit'] ?? 10 ) ) );
                    $posts = get_posts( [
                        'post_type'      => 'post',
                        'post_status'    => 'publish',
                        'posts_per_page' => $limit,
                        's'              => (string) ( $args['query'] ?? '' ),
                        'post__not_in'   => array_filter( [ (int) ( $args['exclude_post_id'] ?? 0 ) ] ),
                        'no_found_rows'  => true,
                    ] );
                    $out = [];
                    foreach ( (array) $posts as $post ) {
                        $out[] = [
                            'id'    => is_object( $post ) ? (int) ( $post->ID ?? 0 ) : (int) ( $post['ID'] ?? 0 ),
                            'title' => is_object( $post ) ? (string) ( $post->post_title ?? '' ) : (string) ( $post['post_title'] ?? '' ),
                            'date'  => is_object( $post ) ? substr( (string) ( $post->post_date ?? '' ), 0, 10 ) : substr( (string) ( $post['post_date'] ?? '' ), 0, 10 ),
                        ];
                    }
                    return $out;
                },
            ],
            'guidance_context' => [
                'label'       => __( 'Read editorial guidance', 'presshub-ai-editor' ),
                'description' => 'Read active corrections, policy/people fiches and editorial agenda guidance. Args: action, text.',
                'cost_class'  => 'deterministic',
                'required'    => [],
                'call'        => static function ( array $args ) {
                    $out = [];
                    if ( class_exists( 'PressHub_AI_Corrections' ) ) {
                        $out['corrections'] = PressHub_AI_Corrections::active();
                    }
                    $action = (string) ( $args['action'] ?? self::ACTION );
                    $text   = (string) ( $args['text'] ?? '' );
                    if ( class_exists( 'PressHub_AI_Policy_Fiches' ) ) {
                        $out['policy_fiches'] = PressHub_AI_Policy_Fiches::apply( '', $text, $action );
                    }
                    if ( class_exists( 'PressHub_AI_Stakeholders' ) ) {
                        $out['stakeholders'] = PressHub_AI_Stakeholders::apply( '', $text, $action );
                    }
                    if ( class_exists( 'PressHub_AI_Fact_Checks' ) ) {
                        $out['fact_checks'] = PressHub_AI_Fact_Checks::apply( '', $text, $action );
                    }
                    if ( class_exists( 'PressHub_AI_Editorial_Agenda' ) ) {
                        $out['editorial_agenda'] = PressHub_AI_Editorial_Agenda::apply( '', $action );
                    }
                    return $out;
                },
            ],
            'topic_select' => [
                'label'       => __( 'Choose topic', 'presshub-ai-editor' ),
                'description' => 'Choose one story/topic and el/en/tr queries. Args: selection arguments.',
                'cost_class'  => 'cheap_ai',
                'required'    => [],
                'call'        => static function ( array $args ) {
                    if ( ! class_exists( 'PressHub_AI_Research_Topic_Selector' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'Topic chooser is unavailable.', 'presshub-ai-editor' ) );
                    }
                    return PressHub_AI_Research_Topic_Selector::select( $args );
                },
            ],
            'worker_role' => [
                'label'       => __( 'Run worker role', 'presshub-ai-editor' ),
                'description' => 'Run one reused worker role (editor, researcher, investigator, writer, fact_checker, copy_editor, legal_reviewer, seo_editor) for a bounded stage. Args: role, request.',
                'cost_class'  => 'cheap_ai',
                'required'    => [ 'role', 'request' ],
                'call'        => static function ( array $args ) {
                    if ( ! class_exists( 'PressHub_AI_Journalist_Pipeline' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'Worker role runner is unavailable.', 'presshub-ai-editor' ) );
                    }
                    $request = (array) ( $args['request'] ?? [] );
                    return PressHub_AI_Journalist_Pipeline::run( $request );
                },
            ],
            'code_checks' => [
                'label'       => __( 'Run code checks', 'presshub-ai-editor' ),
                'description' => 'Run shared code checks (links, quotes, Πηγές, structure, sections, length, story scope, outside sources). Args: draft, request, blocking.',
                'cost_class'  => 'deterministic',
                'required'    => [ 'draft', 'request' ],
                'call'        => static function ( array $args ) {
                    if ( ! class_exists( 'PressHub_AI_Journalist_Pipeline' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'Code checks are unavailable.', 'presshub-ai-editor' ) );
                    }
                    return PressHub_AI_Journalist_Pipeline::run_final_checks( $args['draft'] ?? [], (array) ( $args['request'] ?? [] ), (array) ( $args['blocking'] ?? [] ) );
                },
            ],
            'verify_urls' => [
                'label'       => __( 'Verify source URLs', 'presshub-ai-editor' ),
                'description' => 'Validate candidate sources under the citable allowlist. Args: candidates.',
                'cost_class'  => 'deterministic',
                'required'    => [ 'candidates' ],
                'call'        => static function ( array $args ) {
                    $verified = [];
                    $dropped  = [];
                    foreach ( (array) ( $args['candidates'] ?? [] ) as $cand ) {
                        if ( ! is_array( $cand ) ) {
                            continue;
                        }
                        $url = esc_url_raw( (string) ( $cand['url'] ?? '' ) );
                        $type = sanitize_key( (string) ( $cand['source_type'] ?? 'web_search' ) );
                        $valid = class_exists( 'PressHub_AI_Research_Web_Fetch' ) ? PressHub_AI_Research_Web_Fetch::validate_url( $url ) : new WP_Error( 'tool_unavailable', 'Fetch validator unavailable.' );
                        $citable = class_exists( 'PressHub_AI_Research_Evidence' ) ? PressHub_AI_Research_Evidence::is_citable_source_type( $type ) : in_array( $type, [ 'web_search', 'archive', 'social_post', 'academic' ], true );
                        if ( is_wp_error( $valid ) || ! $citable ) {
                            $dropped[] = [ 'url' => $url, 'reason' => is_wp_error( $valid ) ? $valid->get_error_code() : 'not_citable' ];
                            continue;
                        }
                        $cand['url'] = $url;
                        $verified[] = $cand;
                    }
                    return [ 'verified' => $verified, 'dropped' => $dropped ];
                },
            ],
            'prepare_post' => [
                'label'       => __( 'Prepare working post', 'presshub-ai-editor' ),
                'description' => 'Finalize post: image, auto-SEO, internal links and QA gate. Args: post_id, path, date, topic, records, prompt_refs.',
                'cost_class'  => 'existing_media_qa',
                'required'    => [ 'post_id' ],
                'call'        => static function ( array $args ) {
                    if ( ! class_exists( 'PressHub_AI_Research_Articles' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'Research article preparation is unavailable.', 'presshub-ai-editor' ) );
                    }
                    $r = PressHub_AI_Research_Articles::prepare_post( (int) ( $args['post_id'] ?? 0 ), (string) ( $args['path'] ?? 'team' ), (string) ( $args['date'] ?? '' ), (array) ( $args['topic'] ?? [] ), (array) ( $args['records'] ?? [] ), (array) ( $args['prompt_refs'] ?? [] ) );
                    return is_wp_error( $r ) ? $r : [ 'result' => $r ];
                },
            ],
            'qa_gate' => [
                'label'       => __( 'QA gate', 'presshub-ai-editor' ),
                'description' => 'Review content through the publish gate. Args: content, context, trigger.',
                'cost_class'  => 'existing_qa',
                'required'    => [ 'content' ],
                'call'        => static function ( array $args ) {
                    if ( ! class_exists( 'PressHub_AI_Publish_Gate' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'QA gate is unavailable.', 'presshub-ai-editor' ) );
                    }
                    return PressHub_AI_Publish_Gate::review_content( (string) ( $args['content'] ?? '' ), (string) ( $args['context'] ?? 'research_article' ), (string) ( $args['trigger'] ?? 'research_orchestrator' ) );
                },
            ],
            'seo_review' => [
                'label'       => __( 'SEO review', 'presshub-ai-editor' ),
                'description' => 'Auto-SEO metadata for a post or review input. Args: post_id, title, content, context/input.',
                'cost_class'  => 'cheap_ai',
                'required'    => [],
                'call'        => static function ( array $args ) {
                    if ( ! class_exists( 'PressHub_AI_SEO' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'SEO is unavailable.', 'presshub-ai-editor' ) );
                    }
                    if ( isset( $args['input'] ) && is_array( $args['input'] ) && method_exists( 'PressHub_AI_SEO', 'review' ) ) {
                        return PressHub_AI_SEO::review( $args['input'] );
                    }
                    if ( ! empty( $args['post_id'] ) && method_exists( 'PressHub_AI_SEO', 'auto_optimize_post' ) ) {
                        return [ 'ok' => PressHub_AI_SEO::auto_optimize_post( (int) $args['post_id'], (string) ( $args['title'] ?? '' ), (string) ( $args['content'] ?? '' ), (string) ( $args['context'] ?? 'post' ) ) ];
                    }
                    return new WP_Error( 'tool_invalid_args', __( 'SEO review needs a post_id/title/content or input.', 'presshub-ai-editor' ) );
                },
            ],
            'ask_human' => [
                'label'       => __( 'Ask human editors', 'presshub-ai-editor' ),
                'description' => 'Create a human question/escalation. Args: question, reason, date, topic_key, post_id, blocking.',
                'cost_class'  => 'deterministic',
                'required'    => [ 'question' ],
                'call'        => static function ( array $args, array $context = [] ) {
                    if ( ! class_exists( 'PressHub_AI_Journalist_Questions' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'Human questions are unavailable.', 'presshub-ai-editor' ) );
                    }
                    $post_id = max( 0, (int) ( $args['post_id'] ?? ( $context['post_id'] ?? 0 ) ) );
                    $date    = (string) ( $args['date'] ?? ( $context['date'] ?? '' ) );
                    $topic   = sanitize_title( (string) ( $args['topic_key'] ?? ( $context['topic_key'] ?? '' ) ) );
                    if ( $post_id > 0 ) {
                        $args['post_id'] = $post_id;
                    }
                    if ( '' !== $date ) {
                        $args['date'] = $date;
                    }
                    if ( '' !== $topic ) {
                        $args['topic_key'] = $topic;
                    }
                    if ( empty( $args['work_key'] ) && '' !== $date && '' !== $topic ) {
                        $args['work_key'] = $date . ':' . $topic;
                    }
                    if ( ! array_key_exists( 'blocking', $args ) ) {
                        $args['blocking'] = true;
                    }
                    return PressHub_AI_Journalist_Questions::ask( $args );
                },
            ],
            'record_history' => [
                'label'       => __( 'Record history', 'presshub-ai-editor' ),
                'description' => 'Record a version/contribution/report in team history. Args: kind, data.',
                'cost_class'  => 'deterministic',
                'required'    => [ 'kind', 'data' ],
                'call'        => static function ( array $args ) {
                    if ( ! class_exists( 'PressHub_AI_Journalist_History' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'History is unavailable.', 'presshub-ai-editor' ) );
                    }
                    $kind = sanitize_key( (string) ( $args['kind'] ?? 'contribution' ) );
                    $data = (array) ( $args['data'] ?? [] );
                    if ( 'version' === $kind ) {
                        return PressHub_AI_Journalist_History::record_version( $data );
                    }
                    if ( 'contribution' === $kind ) {
                        return PressHub_AI_Journalist_History::record_contribution( $data );
                    }
                    return PressHub_AI_Journalist_History::record_work_request( (int) ( $data['post_id'] ?? 0 ), (array) ( $data['request'] ?? [] ), (array) ( $data['evidence'] ?? [] ) );
                },
            ],
            'knowledge_read' => [
                'label'       => __( 'Read knowledge', 'presshub-ai-editor' ),
                'description' => 'Read active corrections, prompt versions and guidance records. Args: none.',
                'cost_class'  => 'deterministic',
                'required'    => [],
                'call'        => static function () {
                    $out = [];
                    if ( class_exists( 'PressHub_AI_Corrections' ) ) {
                        $out['corrections'] = PressHub_AI_Corrections::active();
                    }
                    return $out;
                },
            ],
            'media_generate' => [
                'label'       => __( 'Generate media', 'presshub-ai-editor' ),
                'description' => 'Generate a featured/social image through the existing media API. Args: prompt, aspect_ratio, post_id, context.',
                'cost_class'  => 'image',
                'required'    => [ 'prompt' ],
                'call'        => static function ( array $args ) {
                    $client = new PressHub_AI_API_Client( 'image_prompt' );
                    if ( ! method_exists( $client, 'generate_featured_image' ) ) {
                        return new WP_Error( 'tool_unavailable', __( 'Image generation is unavailable.', 'presshub-ai-editor' ) );
                    }
                    return $client->generate_featured_image( (string) ( $args['prompt'] ?? '' ), (string) ( $args['aspect_ratio'] ?? '' ), (int) ( $args['post_id'] ?? 0 ), (array) ( $args['context'] ?? [] ) );
                },
            ],
            'open_tool_result' => [
                'label'       => __( 'Open full tool result', 'presshub-ai-editor' ),
                'description' => 'Open the full stored payload for a previous result_id when its summary is not enough. Args: result_id.',
                'cost_class'  => 'deterministic',
                'required'    => [ 'result_id' ],
                'call'        => static function ( array $args, array $context ) {
                    return self::get_result( (string) ( $args['result_id'] ?? '' ), (int) ( $context['post_id'] ?? 0 ) );
                },
            ],
        ];
        $filtered = apply_filters( 'presshub_ai_research_orchestrator_tools', $tools );
        return is_array( $filtered ) ? $filtered : $tools;
    }

    /** Compact tool catalog for the model prompt (id, description, cost class). */
    public static function tool_catalog(): array {
        $out = [];
        $academic_available = class_exists( 'PressHub_AI_Academic_Search' )
            && PressHub_AI_Academic_Search::is_enabled()
            && ! is_wp_error( PressHub_AI_Academic_Search::configuration() );
        foreach ( self::tools() as $id => $def ) {
            // #564: academic_search is only advertised when its connection is valid.
            if ( 'academic_search' === (string) $id && ! $academic_available ) {
                continue;
            }
            $out[] = [
                'id'          => (string) $id,
                'description' => (string) ( $def['description'] ?? '' ),
                'cost_class'  => (string) ( $def['cost_class'] ?? 'deterministic' ),
            ];
        }
        return $out;
    }

    /**
     * Deterministic short summary of a tool result. Never includes the full
     * payload; the full payload stays in the result store.
     */
    public static function summarize_tool( string $tool, array $execution, array $context = [] ): string {
        $ok    = ! empty( $execution['ok'] );
        $error = (string) ( $execution['error'] ?? '' );
        $data  = is_array( $execution['payload'] ?? null ) ? $execution['payload'] : [];
        $bits  = [ $tool . ': ' . ( $ok ? 'ok' : 'error' ) ];
        if ( '' !== $error ) {
            $bits[] = 'error=' . $error;
        }
        if ( $ok ) {
            if ( 'code_checks' === $tool ) {
                $total  = 0;
                $passed = 0;
                $failed = [];
                foreach ( $data as $check_row ) {
                    if ( ! is_array( $check_row ) || ! isset( $check_row['name'] ) ) {
                        continue;
                    }
                    $total++;
                    if ( ! empty( $check_row['passed'] ) ) {
                        $passed++;
                    } else {
                        $failed[] = trim( (string) $check_row['name'] . ': ' . (string) ( $check_row['reason'] ?? '' ) );
                    }
                }
                $bits[] = 'passed=' . $passed . '/' . $total;
                if ( $failed ) {
                    $bits[] = 'failed=' . implode( '; ', $failed );
                }
            }
            $keys = array_keys( $data );
            $bits[] = 'keys=' . ( $keys ? implode( ',', array_slice( $keys, 0, 8 ) ) : 'none' );
            foreach ( [ 'sources', 'verified_sources', 'memories', 'results', 'items', 'stories', 'checks', 'candidates', 'dropped' ] as $list_key ) {
                if ( isset( $data[ $list_key ] ) && is_array( $data[ $list_key ] ) ) {
                    $bits[] = $list_key . '=' . count( $data[ $list_key ] );
                }
            }
            if ( isset( $data['source_stats'] ) && is_array( $data['source_stats'] ) ) {
                $kept = 0;
                $drop = 0;
                foreach ( $data['source_stats'] as $row ) {
                    $kept += (int) ( $row['kept'] ?? 0 );
                    $drop += (int) ( $row['dropped'] ?? 0 );
                }
                $bits[] = 'sources kept=' . $kept . ' dropped=' . $drop;
            }
            if ( isset( $data['warnings'] ) && is_array( $data['warnings'] ) ) {
                $bits[] = 'warnings=' . count( $data['warnings'] );
            }
            if ( isset( $data['cuts'] ) && is_array( $data['cuts'] ) ) {
                $bits[] = 'cuts=' . count( $data['cuts'] );
            }
            if ( isset( $data['evidence_merge'] ) && is_array( $data['evidence_merge'] ) ) {
                $merge_added = (array) ( $data['evidence_merge']['added'] ?? [] );
                $bits[] = 'citable_added=' . count( $merge_added );
                if ( $merge_added ) {
                    $ids = array_values( array_filter( array_column( $merge_added, 'id' ), 'strlen' ) );
                    if ( $ids ) {
                        $bits[] = 'citable_ids=' . implode( ',', array_slice( $ids, 0, 8 ) );
                    }
                }
                if ( ! empty( $data['evidence_merge']['dropped'] ) ) {
                    $bits[] = 'unverified_dropped=' . (int) $data['evidence_merge']['dropped'];
                }
            }
        }
        $summary = implode( '; ', $bits );
        $len = function_exists( 'mb_strlen' ) ? mb_strlen( $summary ) : strlen( $summary );
        if ( $len > self::SUMMARY_MAX_CHARS ) {
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::note_material( self::ACTION, 'tool summary ' . (string) ( $context['result_id'] ?? $tool ), 'clipped', self::SUMMARY_MAX_CHARS, $len, self::SUMMARY_MAX_CHARS );
            }
            $summary = function_exists( 'mb_substr' ) ? mb_substr( $summary, 0, self::SUMMARY_MAX_CHARS ) . '…' : substr( $summary, 0, self::SUMMARY_MAX_CHARS ) . '...';
        }
        return $summary;
    }

    /** Execute one allowlisted tool and return its envelope. */
    private static function execute_tool( string $tool, array $args, array $context, string $result_id ): array {
        $tools = self::tools();
        if ( ! isset( $tools[ $tool ] ) || ! is_array( $tools[ $tool ] ) ) {
            return [ 'ok' => false, 'payload' => [], 'error' => 'tool_not_allowed: ' . $tool, 'tool' => $tool ];
        }
        $def = $tools[ $tool ];
        $call = $def['call'] ?? null;
        if ( ! is_callable( $call ) ) {
            return [ 'ok' => false, 'payload' => [], 'error' => 'tool_not_callable', 'tool' => $tool ];
        }
        try {
            $result = call_user_func( $call, $args, $context );
        } catch ( \Throwable $e ) {
            return [ 'ok' => false, 'payload' => [ 'error' => $e->getMessage() ], 'error' => $e->getMessage(), 'tool' => $tool ];
        }
        if ( is_wp_error( $result ) ) {
            return [ 'ok' => false, 'payload' => [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'data' => $result->get_error_data() ], 'error' => $result->get_error_message(), 'tool' => $tool ];
        }
        $payload = is_array( $result ) ? $result : [ 'value' => $result ];
        return [ 'ok' => true, 'payload' => $payload, 'error' => '', 'tool' => $tool ];
    }

    /* ------------------------------------------------------------------
     * Decision loop
     * ---------------------------------------------------------------- */

    /**
     * Run the bounded orchestrator tool loop.
     *
     * @param array $context {post_id, date, round, goal, state, topic_key}
     * @param array $options {decide?: callable, ...}
     * @return array|WP_Error Stop result or configuration/API WP_Error.
     */
    public static function run( array $context, array $options = [] ) {
        $post_id = max( 0, (int) ( $context['post_id'] ?? 0 ) );
        $date    = (string) ( $context['date'] ?? '' );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return new WP_Error( 'research_orchestrator_invalid_date', __( 'The Research Orchestrator needs a valid YYYY-MM-DD date.', 'presshub-ai-editor' ) );
        }
        $round = max( 1, (int) ( $context['round'] ?? 1 ) );

        $config = self::configuration();
        if ( is_wp_error( $config ) ) {
            self::log_and_audit( 'error', 'Research Orchestrator cannot run: ' . $config->get_error_message(), [
                'action'   => self::ACTION,
                'post_id'  => $post_id,
                'date'     => $date,
                'round'    => $round,
                'error'    => $config->get_error_code(),
            ] );
            return $config;
        }

        $limits  = self::limits();
        $usage   = self::usage( $post_id, $date, $round );
        $summaries = [];
        $opened    = [];
        $events    = [];
        $records   = [];
        $keep_plan_record = static function ( $p ) use ( &$records ): void {
            if ( ! is_array( $p ) ) {
                return;
            }
            $rid = (int) ( $p['_record_id'] ?? $p['record_id'] ?? 0 );
            if ( $rid > 0 && ! in_array( $rid, $records, true ) ) {
                $records[] = $rid;
            }
        };

        $force_draft = ! empty( $context['force_draft'] );
        $scope       = ! empty( $context['checkpoint_scope'] )
            ? (string) $context['checkpoint_scope']
            : ( ! empty( $context['is_approval_round'] )
                ? 'approval:' . $round . ':' . max( 1, (int) ( $context['loop'] ?? 1 ) )
                : 'topic:' . $round );
        $allow_checkpoint = ! empty( $options['allow_checkpoint'] ) && $post_id > 0;
        $clock            = ( isset( $options['clock'] ) && is_callable( $options['clock'] ) )
            ? $options['clock']
            : ( is_callable( self::$clock )
                ? self::$clock
                : static function (): float {
                    return microtime( true );
                } );
        $request_started  = (float) call_user_func( $clock );
        $time_budget      = array_key_exists( 'time_budget_seconds', $options )
            ? (float) $options['time_budget_seconds']
            : (float) ( class_exists( 'PressHub_AI_Settings_Storage' )
                ? PressHub_AI_Settings_Storage::get_research_orchestrator_time_budget_sec()
                : self::DEFAULT_TIME_BUDGET_SECONDS );
        $turns_in_request = 0;

        $repair_used        = false;
        $seq                = 0;
        $latest_draft       = is_array( $context['draft'] ?? null ) ? $context['draft'] : null;
        $draft_dirty        = false;
        $written_checks     = [];
        $written_warnings   = [];
        $role_reviews       = [ 'fact_checker' => null, 'legal_reviewer' => null ];
        $prompt_refs        = [];
        $blocked_calls      = 0;
        $last_blocked_error = '';
        $resuming_cp        = null;

        if ( $force_draft ) {
            self::clear_checkpoint( $post_id );
        } elseif ( $post_id > 0 ) {
            $resuming_cp = self::load_checkpoint( $post_id, $scope );
        }

        if ( ! $force_draft ) {
            $usage = self::grant_answered_question_headroom( $context, $post_id, $date, $round, $usage, $limits );
            $pre = self::limit_stop_for_context( $context, $usage, $limits );
            $pre_can_reserve_init = ( is_array( $resuming_cp ) && null !== $pre && 'max_turns_per_round' === (string) ( $pre['code'] ?? '' ) && self::can_reserve_draft( $context, $round, $usage, $limits ) );
            if ( null !== $pre && ! $pre_can_reserve_init ) {
                self::clear_checkpoint( $post_id );
                return self::escalate( $context, $usage, $limits, $pre['code'], $pre['message'], $pre['details'], $summaries, $events, $records );
            }
        }

        if ( is_array( $resuming_cp ) ) {
            $cp                 = $resuming_cp;
            $seq                = max( 0, (int) ( $cp['seq'] ?? 0 ) );
            $summaries          = is_array( $cp['summaries'] ?? null ) ? array_values( $cp['summaries'] ) : [];
            $events             = is_array( $cp['events'] ?? null ) ? array_values( $cp['events'] ) : [];
            $records            = is_array( $cp['records'] ?? null ) ? array_values( array_map( 'intval', $cp['records'] ) ) : [];
            $prompt_refs        = is_array( $cp['prompt_refs'] ?? null ) ? array_values( $cp['prompt_refs'] ) : [];
            $draft_dirty        = ! empty( $cp['draft_dirty'] );
            if ( $draft_dirty && is_array( $cp['latest_draft'] ?? null ) ) {
                $latest_draft = $cp['latest_draft'];
            }
            if ( is_array( $cp['role_reviews'] ?? null ) ) {
                $role_reviews = [
                    'fact_checker'   => is_array( $cp['role_reviews']['fact_checker'] ?? null ) ? $cp['role_reviews']['fact_checker'] : null,
                    'legal_reviewer' => is_array( $cp['role_reviews']['legal_reviewer'] ?? null ) ? $cp['role_reviews']['legal_reviewer'] : null,
                ];
            }
            if ( array_key_exists( 'qa_gate', $cp ) && null !== $cp['qa_gate'] ) {
                $context['qa_gate'] = $cp['qa_gate'];
            }
            $blocked_calls      = max( 0, (int) ( $cp['blocked_calls'] ?? 0 ) );
            $last_blocked_error = (string) ( $cp['last_blocked_error'] ?? '' );
            $repair_used        = ! empty( $cp['repair_used'] );
            foreach ( (array) ( $cp['opened_ids'] ?? [] ) as $oid ) {
                $oid = trim( (string) $oid );
                if ( '' === $oid ) {
                    continue;
                }
                $loaded = self::get_result( $oid, $post_id );
                if ( ! is_wp_error( $loaded ) && is_array( $loaded ) ) {
                    $opened[ $oid ] = isset( $loaded['payload'] ) && is_array( $loaded['payload'] ) ? $loaded['payload'] : $loaded;
                }
            }
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::info( 'Research Orchestrator resumed from saved checkpoint.', [
                    'action'    => self::ACTION,
                    'post_id'   => $post_id,
                    'round'     => $round,
                    'scope'     => $scope,
                    'summaries' => count( $summaries ),
                ] );
            }
        }

        $make_checkpoint_return = static function () use (
            $post_id,
            $date,
            $round,
            $scope,
            $clock,
            $request_started,
            $time_budget,
            &$seq,
            &$summaries,
            &$opened,
            &$events,
            &$records,
            &$prompt_refs,
            &$draft_dirty,
            &$latest_draft,
            &$role_reviews,
            &$context,
            &$blocked_calls,
            &$last_blocked_error,
            &$repair_used,
            &$usage,
            $limits
        ): array {
            $elapsed = max( 0.0, (float) call_user_func( $clock ) - $request_started );
            $cp_data = [
                'scope'              => $scope,
                'post_id'            => $post_id,
                'date'               => $date,
                'round'              => $round,
                'seq'                => $seq,
                'summaries'          => $summaries,
                'opened_ids'         => array_keys( $opened ),
                'events'             => $events,
                'records'            => $records,
                'prompt_refs'        => $prompt_refs,
                'draft_dirty'        => $draft_dirty,
                'latest_draft'       => $draft_dirty && is_array( $latest_draft ) ? $latest_draft : null,
                'role_reviews'       => $role_reviews,
                'qa_gate'            => $context['qa_gate'] ?? null,
                'blocked_calls'      => $blocked_calls,
                'last_blocked_error' => $last_blocked_error,
                'repair_used'        => $repair_used,
                'updated_at'         => time(),
            ];
            self::save_checkpoint( $post_id, $cp_data );
            self::log_and_audit( 'info', 'Research Orchestrator checkpointed for next background request.', [
                'action'    => self::ACTION,
                'post_id'   => $post_id,
                'date'      => $date,
                'round'     => $round,
                'turn'      => (int) $usage['article_turns'],
                'scope'     => $scope,
                'elapsed_s' => round( $elapsed, 2 ),
                'budget_s'  => round( $time_budget, 2 ),
                'summaries' => count( $summaries ),
                'event'     => 'checkpointed',
            ] );
            return [
                'status'                => 'checkpointed',
                'reason_code'           => 'time_budget',
                'reason'                => __( 'The Research Orchestrator saved its progress and scheduled the next turn in a fresh background request.', 'presshub-ai-editor' ),
                'checkpoint'            => $cp_data,
                'context'               => $context,
                'usage'                 => $usage,
                'limits'                => $limits,
                'summaries'             => $summaries,
                'opened'                => array_keys( $opened ),
                'events'                => $events,
                'generation_record_ids' => $records,
                'prompt_version_refs'   => $prompt_refs,
            ];
        };

        if ( $force_draft ) {
            $cost_stop = self::cost_limit_stop( $usage, $limits );
            if ( null !== $cost_stop ) {
                return self::escalate( $context, $usage, $limits, $cost_stop['code'], $cost_stop['message'], $cost_stop['details'], $summaries, $events, $records );
            }
            $events[] = [
                'turn'       => (int) $usage['article_turns'],
                'decision'   => 'forced_draft',
                'reason'     => __( 'Human editor chose WRITE NOW; drafting with the current evidence.', 'presshub-ai-editor' ),
                'assignment' => null,
                'forced'     => true,
            ];
            $written = self::writer_round_draft( $context, is_array( $context['draft'] ?? null ) ? $context['draft'] : null, $records, $prompt_refs, '', $usage );
            if ( empty( $written['ok'] ) ) {
                return self::escalate(
                    $context,
                    $usage,
                    $limits,
                    (string) ( $written['code'] ?? 'writer_failed' ),
                    (string) ( $written['reason'] ?? __( 'The writer role could not produce a valid draft.', 'presshub-ai-editor' ) ),
                    (array) ( $written['details'] ?? [] ),
                    $summaries,
                    $events,
                    $records
                );
            }
            $reviews = [];
            if ( ! empty( $context['request'] ) && is_array( $context['request'] ) && class_exists( 'PressHub_AI_Journalist_Pipeline' ) ) {
                $rev_check = self::ensure_required_reviews(
                    $written['draft'],
                    $context,
                    [ 'fact_checker' => null, 'legal_reviewer' => null ],
                    [],
                    $usage,
                    $limits,
                    $records,
                    $prompt_refs,
                    false
                );
                if ( empty( $rev_check['ok'] ) ) {
                    return self::escalate(
                        $context,
                        $usage,
                        $limits,
                        (string) ( $rev_check['code'] ?? 'review_blocking_findings' ),
                        (string) ( $rev_check['reason'] ?? __( 'Fact-check or legal review blocked this draft.', 'presshub-ai-editor' ) ),
                        (array) ( $rev_check['details'] ?? [] ),
                        $summaries,
                        $events,
                        $records
                    );
                }
                $reviews = (array) ( $rev_check['reviews'] ?? [] );
            }
            self::log_and_audit( 'info', 'Research Orchestrator stopped: ready', [
                'action'       => self::ACTION,
                'post_id'      => $post_id,
                'date'         => $date,
                'round'        => $round,
                'turn'         => (int) $usage['article_turns'],
                'status'       => 'ready',
                'event'        => 'stopped',
                'forced_draft' => true,
                'write_now'    => true,
            ] );
            return [
                'status'        => 'ready',
                'reason_code'   => 'ready',
                'reason'        => __( 'Human editor chose WRITE NOW; drafted with the current evidence.', 'presshub-ai-editor' ),
                'draft'         => $written['draft'],
                'checks'        => (array) ( $written['checks'] ?? [] ),
                'warnings'      => (array) ( $written['warnings'] ?? [] ),
                'reviews'       => $reviews,
                'issues'        => [],
                'open_doubts'   => [],
                'context'       => $context,
                'usage'         => $usage,
                'limits'        => $limits,
                'summaries'     => $summaries,
                'opened'        => array_keys( $opened ),
                'events'        => $events,
                'generation_record_ids' => $records,
                'prompt_version_refs'   => $prompt_refs,
            ];
        }
        while ( true ) {
            $pre = self::limit_stop_for_context( $context, $usage, $limits );
            $pre_can_reserve = ( null !== $pre && 'max_turns_per_round' === (string) ( $pre['code'] ?? '' ) && self::can_reserve_draft( $context, $round, $usage, $limits ) );
            if ( null !== $pre && ! $pre_can_reserve ) {
                self::clear_checkpoint( $post_id );
                return self::escalate( $context, $usage, $limits, $pre['code'], $pre['message'], $pre['details'], $summaries, $events, $records );
            }
            if ( $turns_in_request > 0 && $allow_checkpoint && $time_budget > 0 && ( (float) call_user_func( $clock ) - $request_started ) >= $time_budget ) {
                return $make_checkpoint_return();
            }
            if ( $pre_can_reserve ) {
                self::clear_checkpoint( $post_id );
                return self::reserved_draft_result( $context, $usage, $limits, $summaries, $events, $records, $prompt_refs, $latest_draft, $draft_dirty, $opened, $role_reviews );
            }
            if ( $blocked_calls >= self::MAX_BLOCKED_TOOL_CALLS ) {
                self::clear_checkpoint( $post_id );
                if ( self::can_reserve_draft( $context, $round, $usage, $limits ) ) {
                    return self::reserved_draft_result( $context, $usage, $limits, $summaries, $events, $records, $prompt_refs, $latest_draft, $draft_dirty, $opened, $role_reviews );
                }
                return self::escalate(
                    $context,
                    $usage,
                    $limits,
                    'tool_calls_refused',
                    sprintf(
                        /* translators: 1: refused calls count, 2: last error */
                        __( 'The Research Orchestrator had %1$d tool calls refused in a row and stopped for the human editors. Last error: %2$s', 'presshub-ai-editor' ),
                        $blocked_calls,
                        '' !== $last_blocked_error ? $last_blocked_error : __( 'a tool call was refused.', 'presshub-ai-editor' )
                    ),
                    [ 'refused_calls' => $blocked_calls, 'last_error' => $last_blocked_error ],
                    $summaries,
                    $events,
                    $records
                );
            }
            // #503/#626: reserve the last turns of round 1 or an approval comment revision for the draft.
            $eff_round = self::effective_turn_limits( $usage, $limits );
            if ( self::can_reserve_draft( $context, $round, $usage, $limits ) && ! $draft_dirty && (int) $usage['round_turns'] >= max( 1, (int) $eff_round['round_limit'] - self::DRAFT_RESERVE_TURNS ) ) {
                self::clear_checkpoint( $post_id );
                return self::reserved_draft_result( $context, $usage, $limits, $summaries, $events, $records, $prompt_refs, $latest_draft, $draft_dirty, $opened, $role_reviews );
            }

            $turns_in_request++;
            $usage['article_turns']++;
            $usage['round_turns']++;
            self::save_usage( $post_id, $date, $usage );
            $turn = (int) $usage['article_turns'];

            // #578: keep this worker's locks alive through a long topic.
            if ( class_exists( 'PressHub_AI_Research_Articles' ) && method_exists( 'PressHub_AI_Research_Articles', 'refresh_held_locks' ) ) {
                PressHub_AI_Research_Articles::refresh_held_locks();
            }
            $view = self::build_view( $context, $usage, $limits, $summaries, $opened );
            // #580: the orchestrator's own (frontier-model) decision is charged too.
            $decide_mark = self::latest_token_log_id();
            $plan = self::decide( $view, $context, $options );
            self::charge( $post_id, $date, $usage, $decide_mark );
            if ( is_wp_error( $plan ) ) {
                self::clear_checkpoint( $post_id );
                self::log_and_audit( 'error', 'Research Orchestrator decision failed: ' . $plan->get_error_message(), [
                    'action'  => self::ACTION,
                    'post_id' => $post_id,
                    'date'    => $date,
                    'round'   => $round,
                    'turn'    => $turn,
                ] );
                return $plan;
            }

            $keep_plan_record( $plan );
            $validation = self::validate_plan( $plan );
            if ( ! $validation['ok'] && ! $repair_used ) {
                $repair_used = true;
                // #503: an invalid plan is a refused tool call, not a productive turn.
                $usage['article_turns'] = max( 0, (int) $usage['article_turns'] - 1 );
                $usage['round_turns']   = max( 0, (int) $usage['round_turns'] - 1 );
                self::save_usage( $post_id, $date, $usage );
                $pre = self::limit_stop_for_context( $context, $usage, $limits );
                if ( null !== $pre ) {
                    self::clear_checkpoint( $post_id );
                    return self::escalate( $context, $usage, $limits, $pre['code'], $pre['message'], $pre['details'], $summaries, $events, $records );
                }
                $usage['article_turns']++;
                $usage['round_turns']++;
                self::save_usage( $post_id, $date, $usage );
                $turn = (int) $usage['article_turns'];
                $repair_view = self::build_view( $context, $usage, $limits, $summaries, $opened );
                $repair_view['validation_error'] = $validation['error'];
                $repair_view['invalid_plan']     = $plan;
                $decide_mark = self::latest_token_log_id();
                $plan        = self::decide( $repair_view, $context, $options );
                self::charge( $post_id, $date, $usage, $decide_mark );
                if ( is_wp_error( $plan ) ) {
                    self::clear_checkpoint( $post_id );
                    return $plan;
                }
                $keep_plan_record( $plan );
                $validation = self::validate_plan( $plan );
            }
            if ( ! $validation['ok'] ) {
                // #503: the repair retry was not productive either; do not charge a turn.
                $usage['article_turns'] = max( 0, (int) $usage['article_turns'] - 1 );
                $usage['round_turns']   = max( 0, (int) $usage['round_turns'] - 1 );
                self::save_usage( $post_id, $date, $usage );
                $msg = sprintf( /* translators: %s: validation error */ __( 'The Research Orchestrator returned an invalid plan: %s', 'presshub-ai-editor' ), $validation['error'] );
                self::clear_checkpoint( $post_id );
                return self::escalate( $context, $usage, $limits, 'invalid_plan', $msg, [ 'validation_error' => $validation['error'] ], $summaries, $events, $records );
            }

            $decision = $validation['decision'];
            $events[] = [
                'turn'       => $turn,
                'decision'   => $decision,
                'reason'     => (string) ( $plan['reason'] ?? '' ),
                'assignment' => $validation['assignment'] ?? null,
            ];

            if ( 'ready' === $decision || 'report' === $decision ) {
                self::clear_checkpoint( $post_id );
                if ( 'ready' === $decision && ! $draft_dirty && ! empty( $context['request'] ) && is_array( $context['request'] ) && class_exists( 'PressHub_AI_Journalist_Pipeline' ) ) {
                    $written = self::writer_round_draft( $context, $latest_draft, $records, $prompt_refs, (string) ( $plan['reason'] ?? '' ), $usage );
                    if ( empty( $written['ok'] ) ) {
                        return self::escalate(
                            $context,
                            $usage,
                            $limits,
                            (string) ( $written['code'] ?? 'writer_failed' ),
                            (string) ( $written['reason'] ?? __( 'The writer role could not produce a valid draft.', 'presshub-ai-editor' ) ),
                            (array) ( $written['details'] ?? [] ),
                            $summaries,
                            $events,
                            $records
                        );
                    }
                    $latest_draft = $written['draft'];
                    $written_checks   = (array) ( $written['checks'] ?? [] );
                    $written_warnings = (array) ( $written['warnings'] ?? [] );
                    $role_reviews     = [ 'fact_checker' => null, 'legal_reviewer' => null ];
                    $context['qa_gate'] = null;
                }
                $waivers = is_array( $plan['waivers'] ?? null ) ? $plan['waivers'] : [];
                $reviews = [];
                if ( 'ready' === $decision && is_array( $latest_draft ) && ! empty( $context['request'] ) && is_array( $context['request'] ) && class_exists( 'PressHub_AI_Journalist_Pipeline' ) ) {
                    $rev_check = self::ensure_required_reviews( $latest_draft, $context, $role_reviews, $waivers, $usage, $limits, $records, $prompt_refs );
                    if ( empty( $rev_check['ok'] ) ) {
                        return self::escalate(
                            $context,
                            $usage,
                            $limits,
                            (string) ( $rev_check['code'] ?? 'review_blocking_findings' ),
                            (string) ( $rev_check['reason'] ?? __( 'Fact-check or legal review blocked this draft.', 'presshub-ai-editor' ) ),
                            (array) ( $rev_check['details'] ?? [] ),
                            $summaries,
                            $events,
                            $records
                        );
                    }
                    $reviews = (array) ( $rev_check['reviews'] ?? [] );
                }
                self::log_and_audit( 'info', 'Research Orchestrator stopped: ' . $decision, [
                    'action'  => self::ACTION,
                    'post_id' => $post_id,
                    'date'    => $date,
                    'round'   => $round,
                    'turn'    => $turn,
                    'status'  => $decision,
                    'event'   => 'stopped',
                ] );
                return [
                    'status'                => $decision === 'ready' ? 'ready' : 'report',
                    'reason_code'           => $decision,
                    'reason'                => (string) ( $plan['reason'] ?? '' ),
                    'draft'                 => $latest_draft,
                    'checks'                => $written_checks,
                    'warnings'              => $written_warnings,
                    'reviews'               => $reviews,
                    'issues'                => array_values( array_map( 'strval', (array) ( $plan['issues'] ?? [] ) ) ),
                    'open_doubts'           => array_values( array_map( 'strval', (array) ( $plan['open_doubts'] ?? [] ) ) ),
                    'comment_outcomes'      => self::sanitize_comment_outcomes( $plan['comment_outcomes'] ?? [] ),
                    'context'               => $context,
                    'usage'                 => $usage,
                    'limits'                => $limits,
                    'summaries'             => $summaries,
                    'opened'                => array_keys( $opened ),
                    'events'                => $events,
                    'generation_record_ids' => $records,
                    'prompt_version_refs'   => $prompt_refs,
                ];
            }
            if ( 'ask_editors' === $decision ) {
                $issues = array_values( array_map( 'strval', (array) ( $plan['issues'] ?? [] ) ) );
                $msg    = (string) ( $plan['reason'] ?? '' );
                if ( '' === trim( $msg ) ) {
                    $msg = $issues ? implode( '; ', $issues ) : __( 'The Research Orchestrator asked for human editors.', 'presshub-ai-editor' );
                }
                self::clear_checkpoint( $post_id );
                return self::escalate( $context, $usage, $limits, 'stuck_or_unsure', $msg, [
                    'issues'           => $issues,
                    'open_doubts'      => array_values( array_map( 'strval', (array) ( $plan['open_doubts'] ?? [] ) ) ),
                    'comment_outcomes' => self::sanitize_comment_outcomes( $plan['comment_outcomes'] ?? [] ),
                ], $summaries, $events, $records );
            }

            // continue: execute exactly one allowlisted tool.
            $assignment = $validation['assignment'];
            $tool       = (string) $assignment['tool'];
            $args       = (array) $assignment['args'];
            $seq++;
            $result_id  = self::make_result_id( $post_id, $round, $turn, $seq );
            $before_id  = self::latest_token_log_id();
            $is_search_tool = in_array( $tool, [ 'web_search', 'academic_search', 'fetch_source', 'memory_recall', 'archive_search' ], true );
            if ( $is_search_tool ) {
                if ( ! empty( $context['is_approval_round'] ) ) {
                    // #536 slice 3: the approval-round search cap is guidance shown
                    // in the view, not a hard refusal (cost/turn caps still apply).
                    $usage['round_searches'] = (int) ( $usage['round_searches'] ?? 0 ) + 1;
                } else {
                    // #554 slice 1: Round-1 discovery searches are counted
                    // separately and never consume the approval-round guidance.
                    $usage['round1_searches'] = (int) ( $usage['round1_searches'] ?? 0 ) + 1;
                }
                self::save_usage( $post_id, $date, $usage );
            }
            $execution = self::execute_tool( $tool, $args, $context, $result_id );
            $blocked = empty( $execution['ok'] );
            $merge_result = null;
            if ( ! $blocked
                && in_array( $tool, self::DISCOVERY_TOOLS, true )
                && ! empty( $context['request'] ) && is_array( $context['request'] )
                && class_exists( 'PressHub_AI_Research_Evidence' )
                && method_exists( 'PressHub_AI_Research_Evidence', 'merge_discovery_result' ) ) {
                $merge_result = PressHub_AI_Research_Evidence::merge_discovery_result(
                    $tool,
                    (array) ( $execution['payload'] ?? [] ),
                    (array) ( $context['evidence_pack'] ?? [] ),
                    (array) $context['request'],
                    [
                        'date'            => $date,
                        'post_id'         => $post_id,
                        'round'           => $round,
                        'topic'           => (array) ( $context['topic'] ?? [] ),
                        'exclude_post_id' => $post_id,
                    ]
                );
                if ( is_array( $merge_result ) ) {
                    $context['evidence_pack'] = $merge_result['pack'];
                    $context['request']       = $merge_result['request'];
                    if ( ! empty( $merge_result['added'] ) ) {
                        self::persist_merged_evidence( $post_id, $context['request'], $context['evidence_pack'] );
                    }
                    if ( class_exists( 'PressHub_AI_Logger' ) ) {
                        PressHub_AI_Logger::info( 'Research Orchestrator merged verified discovery sources into the writer evidence.', [
                            'action'  => self::ACTION,
                            'post_id' => $post_id,
                            'date'    => $date,
                            'round'   => $round,
                            'tool'    => $tool,
                            'added'   => count( (array) ( $merge_result['added'] ?? [] ) ),
                            'dropped' => count( (array) ( $merge_result['dropped'] ?? [] ) ),
                            'cuts'    => count( (array) ( $merge_result['cuts'] ?? [] ) ),
                        ] );
                    }
                    if ( is_array( $execution['payload'] ?? null ) ) {
                        $execution['payload']['evidence_merge'] = [
                            'added'   => array_map( static function ( $a ) {
                                return [ 'ref' => (string) ( $a['ref'] ?? '' ), 'id' => (string) ( $a['id'] ?? '' ), 'url' => (string) ( $a['url'] ?? '' ), 'source_type' => (string) ( $a['source_type'] ?? '' ), 'tier' => (string) ( $a['tier'] ?? '' ) ];
                            }, (array) ( $merge_result['added'] ?? [] ) ),
                            'dropped' => count( (array) ( $merge_result['dropped'] ?? [] ) ),
                            'cuts'    => count( (array) ( $merge_result['cuts'] ?? [] ) ),
                        ];
                    }
                }
            }
            if ( ! $blocked && is_array( $execution['payload'] ?? null ) ) {
                if ( 'worker_role' === $tool && is_array( $execution['payload']['parsed'] ?? null ) ) {
                    $w_role = sanitize_key( (string) ( $args['role'] ?? '' ) );
                    if ( isset( $execution['payload']['parsed']['body'] ) ) {
                        $latest_draft = $execution['payload']['parsed'];
                        $draft_dirty  = true;
                        $role_reviews = [ 'fact_checker' => null, 'legal_reviewer' => null ];
                        $context['qa_gate'] = null;
                    } elseif ( in_array( $w_role, [ 'fact_checker', 'legal_reviewer' ], true ) ) {
                        $role_reviews[ $w_role ] = $execution['payload']['parsed'];
                    }
                    if ( ! empty( $execution['payload']['generation_record_id'] ) ) {
                        $records[] = (int) $execution['payload']['generation_record_id'];
                    }
                    if ( ! empty( $execution['payload']['prompt_version_ref'] ) ) {
                        $prompt_refs[] = $execution['payload']['prompt_version_ref'];
                    }
                } elseif ( 'code_checks' === $tool && is_array( $execution['payload']['draft'] ?? null ) ) {
                    $latest_draft = $execution['payload']['draft'];
                    $draft_dirty  = true;
                    $role_reviews = [ 'fact_checker' => null, 'legal_reviewer' => null ];
                    $context['qa_gate'] = null;
                } elseif ( 'publish_gate_review' === $tool && ! empty( $execution['ok'] ) && is_array( $execution['payload'] ?? null ) ) {
                    $context['qa_gate'] = $execution['payload'];
                }
            }

            $is_open = ( 'open_tool_result' === $tool );
            if ( $is_open && ! empty( $execution['ok'] ) && is_array( $execution['payload'] ?? null ) ) {
                $opened_id = (string) ( $args['result_id'] ?? '' );
                if ( '' !== $opened_id ) {
                    $opened[ $opened_id ] = isset( $execution['payload']['payload'] ) && is_array( $execution['payload']['payload'] ) ? $execution['payload']['payload'] : $execution['payload'];
                }
                if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
                    PressHub_AI_Audit_Logger::log( 'research_orchestrator_tool_result_opened', 'research_orchestrator', (string) $post_id, [
                        'post_id'   => $post_id,
                        'round'     => $round,
                        'turn'      => $turn,
                        'result_id' => $opened_id,
                    ] );
                }
            }

            $summary = self::summarize_tool( $tool, $execution, [ 'result_id' => $result_id ] );
            if ( ! $is_open ) {
                self::store_result( $result_id, $tool, (array) ( $execution['payload'] ?? [] ), $summary, [
                    'post_id' => $post_id,
                    'round'   => $round,
                    'turn'    => $turn,
                ] );
            }

            $summary_row = [
                'result_id' => $result_id,
                'tool'      => $tool,
                'ok'        => ! empty( $execution['ok'] ),
                'error'     => (string) ( $execution['error'] ?? '' ),
                'summary'   => $summary,
                'opened'    => $is_open,
            ];
            if ( '' !== (string) ( $assignment['comment_id'] ?? '' ) ) {
                $summary_row['comment_id'] = (string) $assignment['comment_id'];
            }
            if ( is_array( $merge_result ) ) {
                $summary_row['verified_added']   = count( (array) ( $merge_result['added'] ?? [] ) );
                $summary_row['verified_dropped'] = count( (array) ( $merge_result['dropped'] ?? [] ) );
            }
            $summaries[] = $summary_row;

            if ( 'prepare_post' === $tool ) {
                // #580: prepare_post() charges its own image/SEO/QA calls to the
                // article and the day, so the loop only picks up those totals.
                $cost_delta = self::cost_from_token_logs_since( $before_id );
                $fresh      = self::usage( $post_id, $date, max( 1, (int) ( $usage['round'] ?? 1 ) ) );
                if ( (int) ( $args['post_id'] ?? 0 ) === $post_id ) {
                    $usage['cost_article_usd'] = max( (float) ( $usage['cost_article_usd'] ?? 0.0 ), (float) $fresh['cost_article_usd'] );
                }
                $usage['cost_day_usd'] = max( (float) ( $usage['cost_day_usd'] ?? 0.0 ), (float) $fresh['cost_day_usd'] );
            } else {
                $cost_delta = self::charge( $post_id, $date, $usage, $before_id );
            }

            self::log_and_audit( 'info', 'Research Orchestrator tool call: ' . $tool, [
                'action'    => self::ACTION,
                'post_id'   => $post_id,
                'date'      => $date,
                'round'     => $round,
                'turn'      => $turn,
                'tool'      => $tool,
                'result_id' => $result_id,
                'ok'        => ! $blocked,
                'blocked'   => $blocked,
                'cost_usd'  => $cost_delta,
                'event'     => 'tool_call',
            ] );

            if ( $blocked ) {
                // #503: a refused or failed tool call is not a productive turn.
                $last_event = count( $events ) - 1;
                if ( $last_event >= 0 ) {
                    $events[ $last_event ]['blocked'] = true;
                    $events[ $last_event ]['error']   = (string) ( $execution['error'] ?? '' );
                }
                $blocked_calls++;
                $last_blocked_error = (string) ( $execution['error'] ?? '' );
                $usage['article_turns'] = max( 0, (int) $usage['article_turns'] - 1 );
                $usage['round_turns']   = max( 0, (int) $usage['round_turns'] - 1 );
                if ( $is_search_tool ) {
                    if ( ! empty( $context['is_approval_round'] ) ) {
                        $usage['round_searches'] = max( 0, (int) ( $usage['round_searches'] ?? 0 ) - 1 );
                    } else {
                        $usage['round1_searches'] = max( 0, (int) ( $usage['round1_searches'] ?? 0 ) - 1 );
                    }
                }
                self::save_usage( $post_id, $date, $usage );
            }

            if ( 'ask_human' === $tool && ! $blocked && is_array( $execution['payload'] ?? null ) && ! empty( $execution['payload']['id'] ) ) {
                self::clear_checkpoint( $post_id );
                $question = $execution['payload'];
                $qtext    = (string) ( $question['question'] ?? __( 'The Research Orchestrator asked for human editors.', 'presshub-ai-editor' ) );
                $events[] = [
                    'turn'       => $turn,
                    'decision'   => 'ask_human',
                    'reason'     => $qtext,
                    'assignment' => $assignment,
                ];
                self::log_and_audit( 'info', 'Research Orchestrator waiting for human editors: ' . $qtext, [
                    'action'      => self::ACTION,
                    'post_id'     => $post_id,
                    'date'        => $date,
                    'round'       => $round,
                    'turn'        => $turn,
                    'question_id' => (int) $question['id'],
                    'event'       => 'waiting_question',
                ] );
                return [
                    'status'        => 'needs_editors',
                    'escalated'     => true,
                    'reason_code'   => 'human_question',
                    'reason'        => $qtext,
                    'question_id'   => (int) $question['id'],
                    'question'      => $question,
                    'draft'         => $latest_draft,
                    'context'       => $context,
                    'usage'         => $usage,
                    'limits'        => $limits,
                    'summaries'     => $summaries,
                    'events'        => $events,
                    'generation_record_ids' => $records,
                    'prompt_version_refs'   => $prompt_refs,
                ];
            }

            $post = self::limit_stop_for_context( $context, $usage, $limits );
            if ( null !== $post ) {
                if ( 'max_turns_per_round' === (string) ( $post['code'] ?? '' ) && self::can_reserve_draft( $context, $round, $usage, $limits ) ) {
                    if ( $allow_checkpoint && $time_budget > 0 && ( (float) call_user_func( $clock ) - $request_started ) >= $time_budget ) {
                        return $make_checkpoint_return();
                    }
                    self::clear_checkpoint( $post_id );
                    return self::reserved_draft_result( $context, $usage, $limits, $summaries, $events, $records, $prompt_refs, $latest_draft, $draft_dirty, $opened, $role_reviews );
                }
                self::clear_checkpoint( $post_id );
                return self::escalate( $context, $usage, $limits, $post['code'], $post['message'], $post['details'], $summaries, $events, $records );
            }
        }
    }

    /** Whether round 1 has a work request and the writer role available to draft from current evidence (#503). */
    private static function can_draft_round_one( array $context, int $round ): bool {
        return 1 === $round
            && empty( $context['is_approval_round'] )
            && class_exists( 'PressHub_AI_Journalist_Pipeline' )
            && ! empty( $context['request'] )
            && is_array( $context['request'] );
    }

    /** Whether an approval comment revision has a request, comments and the writer role available to revise (#626). */
    private static function can_draft_approval_round( array $context ): bool {
        return ! empty( $context['is_approval_round'] )
            && class_exists( 'PressHub_AI_Journalist_Pipeline' )
            && ! empty( $context['request'] )
            && is_array( $context['request'] )
            && ! empty( $context['sorted_comments'] )
            && is_array( $context['sorted_comments'] );
    }

    /** Whether this run can reserve its last round turns for a draft (round 1 or an approval revision). */
    private static function can_reserve_draft( array $context, int $round, array $usage, array $limits ): bool {
        if ( self::can_draft_round_one( $context, $round ) ) {
            return true;
        }
        return self::can_draft_approval_round( $context ) && null === self::cost_limit_stop( $usage, $limits );
    }

    /**
     * #626: in an approval revision a cost ceiling takes precedence over a round
     * turn-limit stop when both are reached on the same turn, so editors are not
     * offered a CONTINUE that cannot succeed until the cost cap changes.
     */
    private static function limit_stop_for_context( array $context, array $usage, array $limits ): ?array {
        $stop = self::limit_stop( $usage, $limits );
        if ( null !== $stop && self::can_draft_approval_round( $context ) ) {
            $cost_stop = self::cost_limit_stop( $usage, $limits );
            if ( null !== $cost_stop ) {
                return $cost_stop;
            }
        }
        return $stop;
    }

    /**
     * Run the writer role from the context work request and run the final
     * code checks on its draft (#503, shared by ready and the round-1 reserve).
     *
     * @return array{ok:bool,draft?:array,code?:string,reason?:string,details?:array}
     */
    private static function writer_round_draft( array $context, ?array $latest_draft, array &$records, array &$prompt_refs, string $ready_reason = '', ?array &$usage = null ): array {
        if ( ! class_exists( 'PressHub_AI_Journalist_Pipeline' ) ) {
            return [ 'ok' => false, 'code' => 'writer_unavailable', 'reason' => __( 'The writer role is unavailable.', 'presshub-ai-editor' ), 'details' => [] ];
        }
        $request = is_array( $context['request'] ?? null ) ? $context['request'] : [];
        if ( empty( $request ) ) {
            return [ 'ok' => false, 'code' => 'missing_request', 'reason' => __( 'No work request is available to draft from.', 'presshub-ai-editor' ), 'details' => [] ];
        }
        $w_instr = '';
        $lines   = [];
        $ready_reason = trim( $ready_reason );
        if ( '' !== $ready_reason ) {
            $lines[] = $ready_reason;
        }
        $editor_instructions = trim( (string) ( $request['brief']['editor_instructions'] ?? '' ) );
        if ( '' !== $editor_instructions ) {
            $lines[] = "Editor commissioning instructions (editorial guidance — cite only verified sources):\n" . $editor_instructions;
        }
        if ( ! empty( $context['sorted_comments'] ) && is_array( $context['sorted_comments'] ) ) {
            foreach ( $context['sorted_comments'] as $sc ) {
                $text = trim( (string) ( $sc['text'] ?? '' ) );
                if ( '' !== $text ) {
                    $lines[] = '- ' . $text;
                }
            }
        }
        if ( $lines ) {
            $w_instr = implode( "\n", $lines );
        }
        $w_mark = self::latest_token_log_id();
        $w_res = PressHub_AI_Journalist_Pipeline::run_single_role( 'writer', $request, [
            'round'        => max( 1, (int) ( $context['round'] ?? 1 ) ),
            'draft'        => $latest_draft,
            'instructions' => $w_instr,
        ] );
        // #580: the writer draft is charged to the article and the day.
        if ( is_array( $usage ) ) {
            self::charge( max( 0, (int) ( $context['post_id'] ?? 0 ) ), (string) ( $context['date'] ?? '' ), $usage, $w_mark );
        }
        if ( is_wp_error( $w_res ) ) {
            return [ 'ok' => false, 'code' => $w_res->get_error_code(), 'reason' => $w_res->get_error_message(), 'details' => [] ];
        }
        if ( ! empty( $w_res['generation_record_id'] ) ) {
            $records[] = (int) $w_res['generation_record_id'];
        }
        if ( ! empty( $w_res['prompt_version_ref'] ) ) {
            $prompt_refs[] = $w_res['prompt_version_ref'];
        }
        if ( empty( $w_res['ok'] ) || ! is_array( $w_res['parsed'] ?? null ) ) {
            return [
                'ok'      => false,
                'code'    => (string) ( $w_res['code'] ?? 'writer_failed' ),
                'reason'  => (string) ( $w_res['reason'] ?? __( 'The writer role could not produce a valid draft.', 'presshub-ai-editor' ) ),
                'details' => [],
            ];
        }
        $w_draft        = $w_res['parsed'];
        $extra_warnings = [];
        $normalize_draft = static function ( array $draft ) use ( $request ): array {
            $warnings = [];
            if ( class_exists( 'PressHub_AI_Journalist_Research_Profile' ) ) {
                $draft['source_ids'] = PressHub_AI_Journalist_Research_Profile::drop_unverified_source_ids( (array) ( $draft['source_ids'] ?? [] ), $request, 'writer' );
                list( $clean_body, $stripped_piges ) = PressHub_AI_Journalist_Research_Profile::strip_writer_piges( (string) ( $draft['body'] ?? '' ) );
                if ( $stripped_piges ) {
                    $warnings[] = 'A Writer-generated Πηγές section was stripped so code could rebuild the verified Πηγές list.';
                }
                $repaired = PressHub_AI_Journalist_Research_Profile::repair_links( $clean_body, $request, false );
                $draft['body'] = (string) $repaired['body'];
            }
            return [ $draft, $warnings ];
        };
        list( $w_draft, $extra_warnings ) = $normalize_draft( $w_draft );
        $checks = PressHub_AI_Journalist_Pipeline::run_final_checks( $w_draft, $request );
        $failed = array_values( array_filter( $checks, static function ( $c ) {
            return empty( $c['passed'] );
        } ) );
        $quote_warnings = [];
        foreach ( $checks as $c ) {
            if ( 'quotes' === ( $c['name'] ?? '' ) ) {
                $quote_warnings = array_values( array_filter( array_map( 'strval', (array) ( $c['warnings'] ?? [] ) ), 'strlen' ) );
            }
        }
        // #531: if final code checks fail or quote warnings fire, give the Writer
        // one bounded revision attempt before auto-repairing links / proceeding.
        if ( ! empty( $failed ) || ! empty( $quote_warnings ) ) {
            $reason_parts = [];
            foreach ( $failed as $c ) {
                $part = trim( (string) ( $c['name'] ?? '' ) . ': ' . (string) ( $c['reason'] ?? '' ) );
                if ( '' !== $part ) {
                    $reason_parts[] = $part;
                }
            }
            foreach ( $quote_warnings as $qw ) {
                $reason_parts[] = 'quotes: ' . $qw;
            }
            $reasons      = implode( '; ', $reason_parts );
            $revise_instr = trim( $w_instr . "\nFix these failed code checks before returning the draft: " . $reasons );
            $rev_mark     = self::latest_token_log_id();
            $rev_res      = PressHub_AI_Journalist_Pipeline::run_single_role( 'writer', $request, [
                'round'        => max( 1, (int) ( $context['round'] ?? 1 ) ),
                'draft'        => $w_draft,
                'instructions' => $revise_instr,
            ] );
            // #580: the Writer revision is charged like the first draft.
            if ( is_array( $usage ) ) {
                self::charge( max( 0, (int) ( $context['post_id'] ?? 0 ) ), (string) ( $context['date'] ?? '' ), $usage, $rev_mark );
            }
            if ( ! is_wp_error( $rev_res ) ) {
                if ( ! empty( $rev_res['generation_record_id'] ) ) {
                    $records[] = (int) $rev_res['generation_record_id'];
                }
                if ( ! empty( $rev_res['prompt_version_ref'] ) ) {
                    $prompt_refs[] = $rev_res['prompt_version_ref'];
                }
                if ( ! empty( $rev_res['ok'] ) && is_array( $rev_res['parsed'] ?? null ) ) {
                    list( $w_draft, $extra_warnings ) = $normalize_draft( $rev_res['parsed'] );
                    $checks = PressHub_AI_Journalist_Pipeline::run_final_checks( $w_draft, $request );
                    $failed = array_values( array_filter( $checks, static function ( $c ) {
                        return empty( $c['passed'] );
                    } ) );
                }
            }
        }
        // After retry, auto-unlink any remaining unverified inline links instead of hard-stopping.
        $links_failed = false;
        foreach ( $failed as $c ) {
            if ( 'links' === ( $c['name'] ?? '' ) ) {
                $links_failed = true;
                break;
            }
        }
        if ( $links_failed && class_exists( 'PressHub_AI_Journalist_Research_Profile' ) ) {
            $unlinked_res = PressHub_AI_Journalist_Research_Profile::repair_links( (string) ( $w_draft['body'] ?? '' ), $request, true );
            $w_draft['body'] = (string) $unlinked_res['body'];
            $unlinked_urls   = array_values( array_unique( (array) ( $unlinked_res['unlinked'] ?? [] ) ) );
            if ( ! empty( $unlinked_urls ) ) {
                $unlink_warn = 'Unverified inline link(s) were converted to plain text because they did not match the verified source list: ' . implode( ', ', $unlinked_urls );
                $extra_warnings[] = $unlink_warn;
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning( 'Research Orchestrator converted unverified inline links to plain text.', [
                        'action'         => 'research_orchestrator',
                        'post_id'        => (int) ( $context['post_id'] ?? 0 ),
                        'unlinked_count' => count( $unlinked_res['unlinked'] ),
                        'unlinked_urls'  => $unlinked_urls,
                    ] );
                }
                if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                    PressHub_AI_Knowledge_Cuts::note_material( 'research_article', 'unverified inline links unlinked', 'no_room', 0, count( $unlinked_res['unlinked'] ) );
                }
            }
            $checks = PressHub_AI_Journalist_Pipeline::run_final_checks( $w_draft, $request );
            $failed = array_values( array_filter( $checks, static function ( $c ) {
                return empty( $c['passed'] );
            } ) );
        }
        if ( ! empty( $failed ) ) {
            $reasons = implode( '; ', array_filter( array_map( static function ( $c ) {
                return trim( (string) ( $c['name'] ?? '' ) . ': ' . (string) ( $c['reason'] ?? '' ) );
            }, $failed ) ) );
            return [
                'ok'      => false,
                'code'    => 'code_checks_failed',
                'reason'  => $reasons ?: __( 'The draft failed code checks.', 'presshub-ai-editor' ),
                'details' => [ 'checks' => $checks ],
            ];
        }
        if ( ! empty( $extra_warnings ) ) {
            foreach ( $checks as $idx => $check ) {
                if ( 'links' === ( $check['name'] ?? '' ) ) {
                    $link_warns = array_values( array_filter( $extra_warnings, static function ( $w ) {
                        return 0 === strpos( $w, 'Unverified inline link(s)' );
                    } ) );
                    if ( $link_warns ) {
                        $checks[ $idx ]['warnings'] = array_values( array_unique( array_merge( (array) ( $check['warnings'] ?? [] ), $link_warns ) ) );
                    }
                } elseif ( 'sources' === ( $check['name'] ?? '' ) ) {
                    $piges_warns = array_values( array_filter( $extra_warnings, static function ( $w ) {
                        return 0 === strpos( $w, 'A Writer-generated Πηγές' );
                    } ) );
                    if ( $piges_warns ) {
                        $checks[ $idx ]['warnings'] = array_values( array_unique( array_merge( (array) ( $check['warnings'] ?? [] ), $piges_warns ) ) );
                    }
                }
            }
        }
        $warnings = $extra_warnings;
        foreach ( $checks as $check ) {
            foreach ( (array) ( $check['warnings'] ?? [] ) as $warning ) {
                $warnings[] = (string) $warning;
            }
        }
        return [
            'ok'       => true,
            'draft'    => PressHub_AI_Journalist_Pipeline::finalize_draft( $w_draft ),
            'checks'   => $checks,
            'warnings' => array_values( array_unique( array_filter( $warnings, 'strlen' ) ) ),
        ];
    }

    /**
     * #532: ensure fact_checker and legal_reviewer have run on the current draft,
     * or have an explicit reasoned waiver (legal review cannot be waived when
     * an allegation is present).
     *
     * Normal `ready` enforces `limit_stop()` (`$enforce_turn_limit = true`).
     * Bounded exception paths (`force_draft` WRITE NOW human override and
     * `reserved_draft_result` system-reserved end-of-round draft) pass
     * `$enforce_turn_limit = false` so they still enforce `cost_limit_stop()`
     * and record turns/cost in `usage` without being blocked by the turn cap.
     */
    private static function ensure_required_reviews( array $draft, array $context, array $role_reviews, array $waivers, array &$usage, array $limits, array &$records, array &$prompt_refs, bool $enforce_turn_limit = true ): array {
        $request = (array) ( $context['request'] ?? [] );
        $post_id = max( 0, (int) ( $context['post_id'] ?? 0 ) );
        $date    = (string) ( $context['date'] ?? '' );
        $round   = max( 1, (int) ( $context['round'] ?? 1 ) );
        $has_allegation_ctx = ! empty( $context['has_allegation'] )
            || ! empty( $context['qa_gate']['has_allegation'] )
            || ! empty( $draft['has_allegation'] );
        if ( ! $has_allegation_ctx && $post_id > 0 && class_exists( 'PressHub_AI_Publish_Gate' ) && function_exists( 'get_post_meta' ) ) {
            $stored_gate = get_post_meta( $post_id, PressHub_AI_Publish_Gate::META_REVIEW, true );
            if ( is_array( $stored_gate ) && ! empty( $stored_gate['has_allegation'] ) ) {
                $has_allegation_ctx = true;
            }
        }
        $out     = [];
        $roles   = [
            'fact_checker'   => 'fact_check',
            'legal_reviewer' => 'legal_review',
        ];
        foreach ( $roles as $role => $waiver_key ) {
            $parsed = is_array( $role_reviews[ $role ] ?? null ) ? $role_reviews[ $role ] : null;
            $waived = is_array( $waivers[ $waiver_key ] ?? null ) ? $waivers[ $waiver_key ] : [];
            $w_flag = ! empty( $waived['waived'] );
            $w_why  = sanitize_text_field( trim( (string) ( $waived['reason'] ?? '' ) ) );

            if ( null === $parsed && $w_flag && '' !== $w_why ) {
                if ( 'legal_reviewer' === $role && $has_allegation_ctx ) {
                    $w_flag = false;
                } else {
                    $out[ $waiver_key ] = [
                        'status'        => 'waived',
                        'waiver_reason' => $w_why,
                        'summary'       => '',
                    ];
                    continue;
                }
            }
            if ( null === $parsed ) {
                $stop = self::cost_limit_stop( $usage, $limits );
                if ( null !== $stop ) {
                    return [ 'ok' => false, 'code' => $stop['code'], 'reason' => $stop['message'], 'details' => $stop['details'] ];
                }
                if ( $enforce_turn_limit ) {
                    $turn_stop = self::limit_stop( $usage, $limits );
                    if ( null !== $turn_stop ) {
                        return [ 'ok' => false, 'code' => $turn_stop['code'], 'reason' => $turn_stop['message'], 'details' => $turn_stop['details'] ];
                    }
                }
                $usage['article_turns']++;
                $usage['round_turns']++;
                self::save_usage( $post_id, $date, $usage );
                $before_id = self::latest_token_log_id();
                $res = PressHub_AI_Journalist_Pipeline::run_single_role( $role, $request, [
                    'round' => $round,
                    'draft' => $draft,
                ] );
                self::charge( $post_id, $date, $usage, $before_id );
                if ( is_wp_error( $res ) ) {
                    return [ 'ok' => false, 'code' => $res->get_error_code(), 'reason' => $res->get_error_message(), 'details' => [] ];
                }
                if ( ! empty( $res['generation_record_id'] ) ) {
                    $records[] = (int) $res['generation_record_id'];
                }
                if ( ! empty( $res['prompt_version_ref'] ) ) {
                    $prompt_refs[] = $res['prompt_version_ref'];
                }
                if ( empty( $res['ok'] ) || ! is_array( $res['parsed'] ?? null ) ) {
                    return [
                        'ok'      => false,
                        'code'    => (string) ( $res['code'] ?? ( $role . '_failed' ) ),
                        'reason'  => (string) ( $res['reason'] ?? __( 'Required review role failed.', 'presshub-ai-editor' ) ),
                        'details' => [],
                    ];
                }
                $parsed = $res['parsed'];
            }
            if ( 'fact_checker' === $role ) {
                $blocking = 0;
                $non_blk  = 0;
                $reasons  = [];
                foreach ( (array) ( $parsed['ledger'] ?? [] ) as $item ) {
                    if ( ! is_array( $item ) ) {
                        continue;
                    }
                    if ( ! empty( $item['blocking'] ) ) {
                        $blocking++;
                        $reasons[] = (string) ( $item['claim'] ?? $item['note'] ?? '' );
                    } else {
                        $non_blk++;
                    }
                }
                $out['fact_check'] = [
                    'status'             => 'completed',
                    'summary'            => sanitize_text_field( (string) ( $parsed['summary'] ?? '' ) ),
                    'blocking_count'     => $blocking,
                    'non_blocking_count' => $non_blk,
                    'waiver_reason'      => '',
                ];
                if ( $blocking > 0 ) {
                    return [
                        'ok'      => false,
                        'code'    => 'review_blocking_findings',
                        'reason'  => 'Fact-Checker reported blocking findings: ' . implode( '; ', array_filter( $reasons ) ),
                        'details' => [ 'role' => 'fact_checker', 'reviews' => $out ],
                    ];
                }
            } else {
                $blocking = 0;
                $reasons  = [];
                foreach ( (array) ( $parsed['findings'] ?? [] ) as $item ) {
                    if ( is_array( $item ) && ! empty( $item['blocking'] ) ) {
                        $blocking++;
                        $reasons[] = (string) ( $item['reason'] ?? $item['passage'] ?? '' );
                    }
                }
                $has_allegation = ! empty( $parsed['has_allegation'] );
                $ror_raw        = sanitize_key( (string) ( $parsed['right_of_reply_status'] ?? 'not_applicable' ) );
                $ror_status     = in_array( $ror_raw, [ 'not_applicable', 'included', 'sought_no_reply', 'missing' ], true ) ? $ror_raw : 'not_applicable';
                $out['legal_review'] = [
                    'status'                 => 'completed',
                    'risk'                   => sanitize_key( (string) ( $parsed['risk'] ?? 'low' ) ),
                    'recommend_human_review' => ! empty( $parsed['recommend_human_review'] ),
                    'has_allegation'         => $has_allegation,
                    'right_of_reply_status'  => $ror_status,
                    'summary'                => sanitize_text_field( (string) ( $parsed['summary'] ?? '' ) ),
                    'blocking_count'         => $blocking,
                    'waiver_reason'          => '',
                ];
                if ( $blocking > 0 || ! empty( $parsed['recommend_human_review'] ) || ( $has_allegation && 'missing' === $ror_status ) ) {
                    if ( $blocking > 0 ) {
                        $why = 'Legal Reviewer reported blocking findings: ' . implode( '; ', array_filter( $reasons ) );
                    } elseif ( $has_allegation && 'missing' === $ror_status ) {
                        $why = __( 'Article contains a named allegation without a right of reply or note that one was sought.', 'presshub-ai-editor' );
                    } else {
                        $why = __( 'Legal Reviewer recommended human review before publishing.', 'presshub-ai-editor' );
                    }
                    $findings_out = [];
                    foreach ( (array) ( $parsed['findings'] ?? [] ) as $finding ) {
                        if ( ! is_array( $finding ) ) {
                            continue;
                        }
                        $findings_out[] = [
                            'passage'        => sanitize_text_field( (string) ( $finding['passage'] ?? '' ) ),
                            'reason'         => sanitize_text_field( (string) ( $finding['reason'] ?? '' ) ),
                            'recommendation' => sanitize_text_field( (string) ( $finding['recommendation'] ?? '' ) ),
                            'blocking'       => ! empty( $finding['blocking'] ),
                        ];
                    }
                    return [
                        'ok'      => false,
                        'code'    => 'review_blocking_findings',
                        'reason'  => $why,
                        'details' => [
                            'role'       => 'legal_reviewer',
                            'reviews'    => $out,
                            'findings'   => $findings_out,
                            'draft_hash' => md5( (string) wp_json_encode( $draft ) ),
                        ],
                    ];
                }
            }
        }
        return [ 'ok' => true, 'reviews' => $out ];
    }

    /**
     * Finish round 1 or an approval comment revision with a draft produced from
     * the current request, evidence and editor comments, before the per-round
     * turn limit can escalate without one (#503, #626).
     */
    private static function reserved_draft_result( array $context, array $usage, array $limits, array $summaries, array $events, array $records, array $prompt_refs, ?array $latest_draft, bool $draft_dirty, array $opened, array $role_reviews = [] ): array {
        $post_id   = max( 0, (int) ( $context['post_id'] ?? 0 ) );
        $date      = (string) ( $context['date'] ?? '' );
        $round     = max( 1, (int) ( $context['round'] ?? 1 ) );
        $turn      = (int) $usage['article_turns'];
        $is_approval = ! empty( $context['is_approval_round'] );
        $reason    = $is_approval
            ? __( 'The approval comment revision reserved its last turns for the revised draft; drafting now with the editor comments and the current evidence.', 'presshub-ai-editor' )
            : __( 'Round 1 reserved its last turns for the draft; drafting now with the current evidence.', 'presshub-ai-editor' );
        $events[] = [
            'turn'       => $turn,
            'decision'   => 'forced_draft',
            'reserved_for' => $is_approval ? 'approval_round' : 'round_one',
            'reason'     => $reason,
            'assignment' => null,
            'forced'     => true,
        ];
        $draft = is_array( $latest_draft ) ? $latest_draft : null;
        $written_checks   = [];
        $written_warnings = [];
        if ( ! $draft_dirty || ! is_array( $draft ) ) {
            $written = self::writer_round_draft( $context, $latest_draft, $records, $prompt_refs, '', $usage );
            if ( empty( $written['ok'] ) ) {
                return self::escalate(
                    $context,
                    $usage,
                    $limits,
                    (string) ( $written['code'] ?? 'writer_failed' ),
                    (string) ( $written['reason'] ?? __( 'The writer role could not produce a valid draft.', 'presshub-ai-editor' ) ),
                    (array) ( $written['details'] ?? [] ),
                    $summaries,
                    $events,
                    $records
                );
            }
            $draft = $written['draft'];
            $written_checks   = (array) ( $written['checks'] ?? [] );
            $written_warnings = (array) ( $written['warnings'] ?? [] );
            $role_reviews     = [ 'fact_checker' => null, 'legal_reviewer' => null ];
            $context['qa_gate'] = null;
        }
        $reviews = [];
        if ( is_array( $draft ) && ! empty( $context['request'] ) && is_array( $context['request'] ) && class_exists( 'PressHub_AI_Journalist_Pipeline' ) ) {
            $rev_check = self::ensure_required_reviews( $draft, $context, $role_reviews, [], $usage, $limits, $records, $prompt_refs, false );
            if ( empty( $rev_check['ok'] ) ) {
                return self::escalate(
                    $context,
                    $usage,
                    $limits,
                    (string) ( $rev_check['code'] ?? 'review_blocking_findings' ),
                    (string) ( $rev_check['reason'] ?? __( 'Fact-check or legal review blocked this draft.', 'presshub-ai-editor' ) ),
                    (array) ( $rev_check['details'] ?? [] ),
                    $summaries,
                    $events,
                    $records
                );
            }
            $reviews = (array) ( $rev_check['reviews'] ?? [] );
        }
        self::log_and_audit( 'info', 'Research Orchestrator stopped: ready', [
            'action'       => self::ACTION,
            'post_id'      => $post_id,
            'date'         => $date,
            'round'        => $round,
            'turn'         => $turn,
            'status'       => 'ready',
            'event'        => 'stopped',
            'forced_draft' => true,
        ] );
        return [
            'status'        => 'ready',
            'reason_code'   => 'ready',
            'reason'        => $reason,
            'draft'         => $draft,
            'checks'        => $written_checks,
            'warnings'      => $written_warnings,
            'reviews'       => $reviews,
            'issues'        => [],
            'open_doubts'   => [],
            'context'       => $context,
            'usage'         => $usage,
            'limits'        => $limits,
            'summaries'     => $summaries,
            'opened'        => array_keys( $opened ),
            'events'        => $events,
            'generation_record_ids' => $records,
            'prompt_version_refs'   => $prompt_refs,
        ];
    }

    /** Check turn and cost limits; return stop info or null. */
    private static function limit_stop( array $usage, array $limits ): ?array {
        $eff           = self::effective_turn_limits( $usage, $limits );
        $article_limit = (int) $eff['article_limit'];
        if ( $usage['article_turns'] >= $article_limit ) {
            return [
                'code'    => 'max_turns_per_article',
                'message' => sprintf( /* translators: 1: used turns, 2: limit */ __( 'The Research Orchestrator reached its per-article turn limit (%1$d/%2$d) and stopped for the human editors.', 'presshub-ai-editor' ), $usage['article_turns'], $article_limit ),
                'details' => [
                    'turn_limit'           => 'article',
                    'used'                 => $usage['article_turns'],
                    'limit'                => $article_limit,
                    'extra_turns'          => (int) $eff['extra_article'],
                    'max_authorized_limit' => (int) $eff['max_article'],
                ],
            ];
        }
        $round_limit = (int) $eff['round_limit'];
        if ( $usage['round_turns'] >= $round_limit ) {
            return [
                'code'    => 'max_turns_per_round',
                'message' => sprintf( /* translators: 1: used turns, 2: limit */ __( 'The Research Orchestrator reached its per-round turn limit (%1$d/%2$d) and stopped for the human editors.', 'presshub-ai-editor' ), $usage['round_turns'], $round_limit ),
                'details' => [
                    'turn_limit'           => 'round',
                    'used'                 => $usage['round_turns'],
                    'limit'                => $round_limit,
                    'extra_round_turns'    => (int) $eff['extra_round'],
                    'max_authorized_limit' => (int) $eff['max_round'],
                ],
            ];
        }
        if ( $limits['max_cost_per_article'] > 0 && $usage['cost_article_usd'] >= $limits['max_cost_per_article'] ) {
            return [
                'code'    => 'max_cost_per_article',
                'message' => sprintf( /* translators: 1: used USD, 2: limit USD */ __( 'The Research Orchestrator reached its per-article estimated cost limit ($%1$.2f/$%2$.2f) and stopped for the human editors.', 'presshub-ai-editor' ), $usage['cost_article_usd'], $limits['max_cost_per_article'] ),
                'details' => [ 'cost_limit' => 'article', 'used_usd' => round( $usage['cost_article_usd'], 4 ), 'limit_usd' => $limits['max_cost_per_article'] ],
            ];
        }
        if ( $limits['max_cost_per_day'] > 0 && $usage['cost_day_usd'] >= $limits['max_cost_per_day'] ) {
            return [
                'code'    => 'max_cost_per_day',
                'message' => sprintf( /* translators: 1: used USD, 2: limit USD */ __( 'The Research Orchestrator reached its per-day estimated cost limit ($%1$.2f/$%2$.2f) and stopped for the human editors.', 'presshub-ai-editor' ), $usage['cost_day_usd'], $limits['max_cost_per_day'] ),
                'details' => [ 'cost_limit' => 'day', 'used_usd' => round( $usage['cost_day_usd'], 4 ), 'limit_usd' => $limits['max_cost_per_day'] ],
            ];
        }
        return null;
    }

    /** Cost ceilings only (used by WRITE NOW, which bypasses turn limits but never cost caps). */
    private static function cost_limit_stop( array $usage, array $limits ): ?array {
        if ( $limits['max_cost_per_article'] > 0 && $usage['cost_article_usd'] >= $limits['max_cost_per_article'] ) {
            return [
                'code'    => 'max_cost_per_article',
                'message' => sprintf( /* translators: 1: used USD, 2: limit USD */ __( 'The Research Orchestrator reached its per-article estimated cost limit ($%1$.2f/$%2$.2f) and stopped for the human editors.', 'presshub-ai-editor' ), $usage['cost_article_usd'], $limits['max_cost_per_article'] ),
                'details' => [ 'cost_limit' => 'article', 'used_usd' => round( $usage['cost_article_usd'], 4 ), 'limit_usd' => $limits['max_cost_per_article'] ],
            ];
        }
        if ( $limits['max_cost_per_day'] > 0 && $usage['cost_day_usd'] >= $limits['max_cost_per_day'] ) {
            return [
                'code'    => 'max_cost_per_day',
                'message' => sprintf( /* translators: 1: used USD, 2: limit USD */ __( 'The Research Orchestrator reached its per-day estimated cost limit ($%1$.2f/$%2$.2f) and stopped for the human editors.', 'presshub-ai-editor' ), $usage['cost_day_usd'], $limits['max_cost_per_day'] ),
                'details' => [ 'cost_limit' => 'day', 'used_usd' => round( $usage['cost_day_usd'], 4 ), 'limit_usd' => $limits['max_cost_per_day'] ],
            ];
        }
        return null;
    }

    private static function build_view( array $context, array $usage, array $limits, array $summaries, array $opened ): array {
        $view = [
            'goal'            => (string) ( $context['goal'] ?? '' ),
            'post_id'         => (int) ( $context['post_id'] ?? 0 ),
            'date'            => (string) ( $context['date'] ?? '' ),
            'round'           => (int) ( $context['round'] ?? 1 ),
            'topic_key'       => (string) ( $context['topic_key'] ?? '' ),
            'state'           => is_array( $context['state'] ?? null ) ? $context['state'] : [],
            'summaries'       => $summaries,
            'human_answers'   => array_values( (array) ( $context['human_answers'] ?? [] ) ),
            'opened_payloads' => $opened,
            'tools'           => self::tool_catalog(),
            'editorial_principles' => self::editorial_principles_for_view(),
            'guidance'        => self::guidance(),
            'limits'          => [
                'turns_article_used'   => $usage['article_turns'],
                'turns_article_limit'  => (int) self::effective_turn_limits( $usage, $limits )['article_limit'],
                'extra_turns'          => (int) self::effective_turn_limits( $usage, $limits )['extra_article'],
                'turns_round_used'     => $usage['round_turns'],
                'turns_round_limit'    => (int) self::effective_turn_limits( $usage, $limits )['round_limit'],
                'extra_round_turns'    => (int) self::effective_turn_limits( $usage, $limits )['extra_round'],
                'round_searches_used'  => (int) ( $usage['round_searches'] ?? 0 ),
                'round1_searches_used' => (int) ( $usage['round1_searches'] ?? 0 ),
                'cost_article_usd'     => round( (float) $usage['cost_article_usd'], 4 ),
                'cost_article_limit'   => $limits['max_cost_per_article'],
                'cost_day_usd'         => round( (float) $usage['cost_day_usd'], 4 ),
                'cost_day_limit'       => $limits['max_cost_per_day'],
            ],
        ];
        if ( ! empty( $context['topic'] ) && is_array( $context['topic'] ) ) {
            $topic_view = [
                'title' => (string) ( $context['topic']['title'] ?? '' ),
                'angle' => (string) ( $context['topic']['angle'] ?? '' ),
            ];
            $ed_instr = trim( (string) ( $context['topic']['editor_instructions'] ?? '' ) );
            if ( '' !== $ed_instr ) {
                $topic_view['editor_instructions'] = $ed_instr;
            }
            $comm_via = trim( (string) ( $context['topic']['commissioned_via'] ?? '' ) );
            if ( '' !== $comm_via ) {
                $topic_view['commissioned_via'] = $comm_via;
            }
            $view['topic'] = $topic_view;
        }
        $verified_sources = ! empty( $context['evidence_pack']['verified_sources'] ) && is_array( $context['evidence_pack']['verified_sources'] )
            ? array_values( $context['evidence_pack']['verified_sources'] )
            : [];
        if ( $verified_sources ) {
            $evidence_tiers = class_exists( 'PressHub_AI_Research_Evidence' ) && method_exists( 'PressHub_AI_Research_Evidence', 'source_tier' );
            $evidence_domain = class_exists( 'PressHub_AI_Research_Evidence' ) && method_exists( 'PressHub_AI_Research_Evidence', 'source_domain' );
            $view['evidence_sources'] = array_map( static function ( $s ) use ( $evidence_tiers, $evidence_domain ) {
                $url = trim( (string) ( $s['url'] ?? '' ) );
                return [
                    'id'          => sanitize_key( (string) ( $s['id'] ?? $s['ref'] ?? '' ) ),
                    'title'       => (string) ( $s['title'] ?? '' ),
                    'kind'        => (string) ( $s['source_type'] ?? $s['kind'] ?? '' ),
                    'domain'      => $evidence_domain ? PressHub_AI_Research_Evidence::source_domain( $url ) : '',
                    'language'    => sanitize_key( (string) ( $s['language'] ?? '' ) ),
                    'source_tier' => $evidence_tiers ? PressHub_AI_Research_Evidence::source_tier( $s ) : '',
                ];
            }, $verified_sources );
        }
        if ( class_exists( 'PressHub_AI_Research_Evidence' ) && method_exists( 'PressHub_AI_Research_Evidence', 'source_mix' ) ) {
            $view['source_mix'] = PressHub_AI_Research_Evidence::source_mix( $verified_sources );
        }
        if ( ! empty( $context['draft'] ) && is_array( $context['draft'] ) ) {
            $view['draft'] = [
                'headline' => (string) ( $context['draft']['headline'] ?? '' ),
                'summary'  => (string) ( $context['draft']['summary'] ?? '' ),
            ];
        }
        if ( ! empty( $context['sorted_comments'] ) && is_array( $context['sorted_comments'] ) ) {
            $view['sorted_comments'] = $context['sorted_comments'];
        }
        $lessons = self::editorial_lessons_for_view();
        if ( '' !== $lessons ) {
            $view['editorial_lessons'] = $lessons;
        }
        return $view;
    }

    /** #536 slice 4: accepted editorial lessons for the view, with over-limit cuts recorded. */
    private static function editorial_lessons_for_view(): string {
        if ( ! class_exists( 'PressHub_AI_Research_Lessons' ) ) {
            return '';
        }
        $selection = PressHub_AI_Research_Lessons::for_view();
        return (string) ( $selection['text'] ?? '' );
    }

    /**
     * #536 slice 1: editorial principles text for the Orchestrator view,
     * clipped to the configured character budget with the cut recorded.
     */
    private static function editorial_principles_for_view(): string {
        $text = class_exists( 'PressHub_AI_Settings_Storage' )
            ? PressHub_AI_Settings_Storage::get_research_principles()
            : '';
        if ( '' === $text ) {
            return '';
        }
        $limit = class_exists( 'PressHub_AI_Settings_Storage' )
            ? PressHub_AI_Settings_Storage::get_research_principles_max_chars()
            : 4000;
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            $text = PressHub_AI_Knowledge_Cuts::clip_material( self::ACTION, $text, $limit, 'editorial principles', '…' );
        }
        return $text;
    }

    /**
     * #536 slice 3: editorial guidance settings passed to the Orchestrator and
     * review view as guidance, never as hard caps (hard limits stay in
     * limits()/code checks).
     */
    private static function guidance(): array {
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            return [];
        }
        return [
            'note'                          => 'Editorial guidance only, never a hard limit: weigh these for the story and explain departures in the note to approvers.',
            'daily_topic_count'             => (int) PressHub_AI_Settings_Storage::get_research_articles_count(),
            'max_queries_per_topic'         => (int) PressHub_AI_Settings_Storage::get_research_max_queries_per_topic(),
            'max_sources_per_topic'         => (int) PressHub_AI_Settings_Storage::get_research_max_sources_per_topic(),
            'max_sources_per_website'       => (int) PressHub_AI_Settings_Storage::get_research_max_sources_per_website(),
            'repeat_window_days'            => (int) PressHub_AI_Settings_Storage::get_research_articles_dedup_days(),
            'search_languages'              => array_values( (array) PressHub_AI_Settings_Storage::get_research_search_languages() ),
            'extra_search_languages_enabled'=> (bool) PressHub_AI_Settings_Storage::get_research_extra_search_languages(),
            'extra_search_languages'        => array_values( (array) PressHub_AI_Settings_Storage::research_extra_search_languages() ),
            'min_source_languages'          => (int) PressHub_AI_Settings_Storage::get_research_min_source_languages(),
            'max_human_questions'           => (int) PressHub_AI_Settings_Storage::get_journalist_max_human_questions(),
            'round_max_searches'            => (int) PressHub_AI_Settings_Storage::get_research_round_max_searches(),
            'min_words'                     => (int) PressHub_AI_Settings_Storage::get_research_articles_min_words(),
            'max_words'                     => (int) PressHub_AI_Settings_Storage::get_research_articles_max_words(),
        ];
    }

    private static function decide( array $view, array $context, array $options ) {
        if ( isset( $options['decide'] ) && is_callable( $options['decide'] ) ) {
            return call_user_func( $options['decide'], $view, $context );
        }
        return self::decide_with_model( $view, $context );
    }

    /**
     * #536 slice 2: one bounded principles review call on the Orchestrator
     * model/action. It reports departures from the editorial principles and
     * records cost/turns; it never stops the article. The review view carries
     * the principles, the draft (body clipped with a recorded cut), hard-check
     * results, warnings and the topic. Audit/log entries carry ids, counts and
     * principle labels only (never note or draft text).
     *
     * @param array $context {post_id, date, round, draft, topic, checks, warnings, version_hash}
     * @return array{status:string,departures:array,error:string,record_id:int,warnings:array}
     */
    public static function review_principles( array $context ): array {
        $post_id      = max( 0, (int) ( $context['post_id'] ?? 0 ) );
        $date         = (string) ( $context['date'] ?? '' );
        $round        = max( 1, (int) ( $context['round'] ?? 1 ) );
        $version_hash = (string) ( $context['version_hash'] ?? '' );

        $config = self::configuration();
        if ( is_wp_error( $config ) ) {
            return self::review_failure( $post_id, $date, $round, $version_hash, $config->get_error_message(), 0 );
        }
        $limits = self::limits();
        $usage  = self::usage( $post_id, $date, $round );
        $stop   = self::limit_stop( $usage, $limits );
        if ( null !== $stop ) {
            return self::review_failure( $post_id, $date, $round, $version_hash, (string) $stop['message'], 0 );
        }
        try {
            $system = PressHub_AI_Prompt_Loader::get_research_principles_review_prompt();
        } catch ( \Throwable $e ) {
            return self::review_failure( $post_id, $date, $round, $version_hash, $e->getMessage(), 0 );
        }
        $principles = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_principles() : '';
        $principles_limit = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_principles_max_chars() : 4000;
        $review_limit = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_principles_review_chars() : 12000;
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            PressHub_AI_Knowledge_Cuts::forget_material( self::ACTION );
            if ( '' !== $principles ) {
                $principles = PressHub_AI_Knowledge_Cuts::clip_material( self::ACTION, $principles, $principles_limit, 'editorial principles', '…' );
            }
        }
        $draft = is_array( $context['draft'] ?? null ) ? $context['draft'] : [];
        $body  = (string) ( $draft['body'] ?? '' );
        $body_needed = function_exists( 'mb_strlen' ) ? mb_strlen( $body ) : strlen( $body );
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            $body = PressHub_AI_Knowledge_Cuts::clip_material( self::ACTION, $body, $review_limit, 'reviewed draft', '…' );
        }
        $checks = [];
        foreach ( (array) ( $context['checks'] ?? [] ) as $check ) {
            if ( ! is_array( $check ) ) {
                continue;
            }
            $checks[] = [
                'name'   => (string) ( $check['name'] ?? '' ),
                'passed' => ! empty( $check['passed'] ),
                'reason' => (string) ( $check['reason'] ?? '' ),
            ];
        }
        $warnings = array_values( array_filter( array_map( 'strval', (array) ( $context['warnings'] ?? [] ) ), 'strlen' ) );
        $topic    = is_array( $context['topic'] ?? null ) ? $context['topic'] : [];
        $view     = [
            'task'       => 'principles_review',
            'principles' => $principles,
            'topic'      => [
                'title' => (string) ( $topic['title'] ?? '' ),
                'angle' => (string) ( $topic['angle'] ?? '' ),
            ],
            'draft'      => [
                'headline' => (string) ( $draft['headline'] ?? '' ),
                'summary'  => (string) ( $draft['summary'] ?? '' ),
                'body'     => $body,
            ],
            'checks'     => $checks,
            'warnings'   => $warnings,
            'guidance'   => self::guidance(),
        ];
        $lessons = self::editorial_lessons_for_view();
        if ( '' !== $lessons ) {
            $view['editorial_lessons'] = $lessons;
        }
        $user = wp_json_encode( $view, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $user ) ) {
            $user = '{}';
        }
        $client = new PressHub_AI_API_Client( 'research_orchestrator' );
        $client->set_action( self::ACTION );
        $client->suppress_provider_prompt_log = true;
        $started = class_exists( 'PressHub_AI_Generation_Recorder' ) ? PressHub_AI_Generation_Recorder::begin_call() : microtime( true );
        $before_id = self::latest_token_log_id();
        $result = $client->call_provider(
            $system,
            $user,
            true,
            [],
            null,
            [
                'action'  => self::ACTION,
                'post_id' => $post_id,
                'date'    => $date,
                'round'   => $round,
            ]
        );
        $record_id = 0;
        if ( class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            $record_id = PressHub_AI_Generation_Recorder::finish_call(
                $started,
                self::KIND,
                $client,
                $system,
                $user,
                $result,
                [
                    'config' => [
                        'action' => self::ACTION,
                        'role'   => 'principles_review',
                        'module' => 'research_orchestrator',
                        'round'  => $round,
                        'date'   => $date,
                    ],
                    'inputs' => [
                        'editorial_principles_chars' => function_exists( 'mb_strlen' ) ? mb_strlen( $principles ) : strlen( $principles ),
                        'editorial_lessons_chars'    => function_exists( 'mb_strlen' ) ? mb_strlen( $lessons ) : strlen( $lessons ),
                        'reviewed_draft_chars'       => function_exists( 'mb_strlen' ) ? mb_strlen( $body ) : strlen( $body ),
                        'reviewed_draft_full_chars'  => $body_needed,
                        'checks'                     => count( $checks ),
                        'warnings'                   => count( $warnings ),
                    ],
                    'post_id' => $post_id,
                ]
            );
        }
        $cost_delta = self::cost_from_token_logs_since( $before_id );
        if ( $cost_delta > 0 ) {
            self::record_cost( $post_id, $date, $cost_delta, $round );
        }

        $parsed = class_exists( 'PressHub_AI_Research_Principles' )
            ? PressHub_AI_Research_Principles::parse_model_answer( $result )
            : [ 'ok' => false, 'error' => __( 'The principles review parser is unavailable.', 'presshub-ai-editor' ), 'departures' => [], 'warnings' => [] ];
        if ( empty( $parsed['ok'] ) ) {
            return self::review_failure( $post_id, $date, $round, $version_hash, (string) ( $parsed['error'] ?? __( 'The principles review did not complete.', 'presshub-ai-editor' ) ), $record_id );
        }
        foreach ( (array) ( $parsed['warnings'] ?? [] ) as $warning ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Research principles review: ' . (string) $warning, [
                    'action'  => self::ACTION,
                    'post_id' => $post_id,
                    'date'    => $date,
                    'round'   => $round,
                ] );
            }
        }
        $departures = is_array( $parsed['departures'] ?? null ) ? array_values( $parsed['departures'] ) : [];
        $labels     = array_values( array_map( static function ( $d ) {
            return (string) ( $d['principle'] ?? '' );
        }, $departures ) );
        $count     = count( $departures );
        $phrase    = 1 === $count ? '1 departure' : $count . ' departures';
        $message   = sprintf(
            'Research principles review: %s (post %d, round %d)%s',
            $phrase,
            $post_id,
            $round,
            $labels ? ': ' . implode( ', ', $labels ) : ''
        );
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( $message, [
                'action'     => self::ACTION,
                'post_id'    => $post_id,
                'date'       => $date,
                'round'      => $round,
                'departures' => $count,
                'principles' => $labels,
                'record_id'  => $record_id,
            ] );
        }
        self::audit_principles_review( $post_id, $round, $version_hash, $count, $labels );
        return [
            'status'     => 'ok',
            'departures' => $departures,
            'error'      => '',
            'record_id'  => $record_id,
            'warnings'   => (array) ( $parsed['warnings'] ?? [] ),
        ];
    }

    /** Store/report a failed or skipped principles review without stopping the article. */
    private static function review_failure( int $post_id, string $date, int $round, string $version_hash, string $error, int $record_id ): array {
        $error = trim( $error );
        if ( '' === $error ) {
            $error = __( 'The principles review did not complete.', 'presshub-ai-editor' );
        }
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Research principles review did not complete: ' . $error, [
                'action'    => self::ACTION,
                'post_id'   => $post_id,
                'date'      => $date,
                'round'     => $round,
                'error'     => $error,
                'record_id' => $record_id,
            ] );
        }
        self::audit_principles_review( $post_id, $round, $version_hash, 0, [] );
        return [
            'status'     => 'failed',
            'departures' => [],
            'error'      => $error,
            'record_id'  => $record_id,
            'warnings'   => [],
        ];
    }

    /** One audit event per review: ids, count and principle labels only (no note/draft text). */
    private static function audit_principles_review( int $post_id, int $round, string $version_hash, int $departure_count, array $labels ): void {
        if ( ! class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            return;
        }
        PressHub_AI_Audit_Logger::log( 'research_principles_reviewed', 'research_article', (string) $post_id, [
            'post_id'         => $post_id,
            'round'           => $round,
            'version_hash'    => $version_hash,
            'departure_count' => $departure_count,
            'principles'      => array_values( array_map( 'strval', $labels ) ),
        ] );
    }

    /** Make one orchestrator model call and return the decoded plan array or WP_Error. */
    public static function decide_with_model( array $view, array $context ) {
        try {
            $system = self::system_prompt();
        } catch ( \Throwable $e ) {
            return new WP_Error( 'research_orchestrator_prompt_missing', $e->getMessage() );
        }
        $user = wp_json_encode( $view, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $user ) ) {
            $user = '{}';
        }
        $client = new PressHub_AI_API_Client( 'research_orchestrator' );
        $client->set_action( self::ACTION );
        $client->suppress_provider_prompt_log = true;
        $started = class_exists( 'PressHub_AI_Generation_Recorder' ) ? PressHub_AI_Generation_Recorder::begin_call() : microtime( true );
        $result  = $client->call_provider(
            $system,
            $user,
            true,
            [],
            null,
            [
                'action'  => self::ACTION,
                'post_id' => (int) ( $context['post_id'] ?? 0 ),
                'date'    => (string) ( $context['date'] ?? '' ),
                'round'   => (int) ( $context['round'] ?? 1 ),
            ]
        );
        $record_id = 0;
        if ( class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            $record_id = PressHub_AI_Generation_Recorder::finish_call(
                $started,
                self::KIND,
                $client,
                $system,
                $user,
                $result,
                [
                    'config' => [
                        'action' => self::ACTION,
                        'role'   => 'orchestrator',
                        'module' => 'research_orchestrator',
                        'round'  => (int) ( $context['round'] ?? 1 ),
                        'date'   => (string) ( $context['date'] ?? '' ),
                    ],
                    'inputs' => [
                        'summaries' => count( (array) ( $view['summaries'] ?? [] ) ),
                        'tools'     => count( (array) ( $view['tools'] ?? [] ) ),
                        'editorial_principles_chars' => function_exists( 'mb_strlen' ) ? mb_strlen( (string) ( $view['editorial_principles'] ?? '' ) ) : strlen( (string) ( $view['editorial_principles'] ?? '' ) ),
                        'editorial_lessons_chars'    => function_exists( 'mb_strlen' ) ? mb_strlen( (string) ( $view['editorial_lessons'] ?? '' ) ) : strlen( (string) ( $view['editorial_lessons'] ?? '' ) ),
                    ],
                    'post_id' => (int) ( $context['post_id'] ?? 0 ),
                ]
            );
        }
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        $decoded = is_array( $result ) ? $result : json_decode( (string) $result, true );
        if ( ! is_array( $decoded ) ) {
            $text = trim( (string) $result );
            if ( preg_match( '/\{.*\}/s', $text, $m ) ) {
                $decoded = json_decode( $m[0], true );
            }
        }
        if ( ! is_array( $decoded ) ) {
            return [
                'decision' => '__invalid__',
                'reason'   => __( 'The orchestrator response was not valid JSON.', 'presshub-ai-editor' ),
                'raw'      => mb_substr( (string) $result, 0, 500 ),
                'record_id' => $record_id,
            ];
        }
        $decoded['_record_id'] = $record_id;
        return $decoded;
    }

    /** Validate the plan JSON contract. */
    public static function validate_plan( $plan ): array {
        if ( ! is_array( $plan ) ) {
            return [ 'ok' => false, 'error' => 'plan is not an object', 'decision' => '', 'assignment' => null ];
        }
        $decision = sanitize_key( (string) ( $plan['decision'] ?? '' ) );
        if ( in_array( $decision, [ 'continue', 'ready', 'ask_editors', 'report' ], true ) ) {
            if ( 'continue' !== $decision ) {
                return [ 'ok' => true, 'error' => '', 'decision' => $decision, 'assignment' => null ];
            }
            $assignment = $plan['assignment'] ?? null;
            if ( ! is_array( $assignment ) ) {
                return [ 'ok' => false, 'error' => 'continue needs one assignment object', 'decision' => '', 'assignment' => null ];
            }
            $tool = sanitize_key( (string) ( $assignment['tool'] ?? '' ) );
            $tools = self::tools();
            if ( '' === $tool || ! isset( $tools[ $tool ] ) ) {
                return [ 'ok' => false, 'error' => 'tool is not on the allowlist: ' . $tool, 'decision' => '', 'assignment' => null ];
            }
            $args = $assignment['args'] ?? [];
            if ( ! is_array( $args ) ) {
                return [ 'ok' => false, 'error' => 'assignment args must be an object', 'decision' => '', 'assignment' => null ];
            }
            $required = (array) ( $tools[ $tool ]['required'] ?? [] );
            foreach ( $required as $req ) {
                if ( ! array_key_exists( $req, $args ) ) {
                    return [ 'ok' => false, 'error' => 'missing required arg: ' . $req, 'decision' => '', 'assignment' => null ];
                }
            }
            return [
                'ok'         => true,
                'error'      => '',
                'decision'   => 'continue',
                'assignment' => [
                    'tool'       => $tool,
                    'reason'     => sanitize_textarea_field( (string) ( $assignment['reason'] ?? '' ) ),
                    'args'       => $args,
                    'comment_id' => sanitize_text_field( (string) ( $assignment['comment_id'] ?? '' ) ),
                ],
            ];
        }
        return [ 'ok' => false, 'error' => 'decision must be continue, ready, ask_editors or report', 'decision' => '', 'assignment' => null ];
    }

    /** Stop and tell human editors (D5): stored notice + log + audit + question alert when available. */
    private static function escalate( array $context, array $usage, array $limits, string $code, string $message, array $details, array $summaries, array $events, array $records ): array {
        $post_id = max( 0, (int) ( $context['post_id'] ?? 0 ) );
        $date    = (string) ( $context['date'] ?? '' );
        $round   = max( 1, (int) ( $context['round'] ?? 1 ) );
        $notice  = [
            'code'            => $code,
            'message'         => $message,
            'details'         => $details,
            'post_id'         => $post_id,
            'date'            => $date,
            'round'           => $round,
            'article_turns'   => (int) $usage['article_turns'],
            'round_turns'     => (int) $usage['round_turns'],
            'cost_article_usd'=> round( (float) $usage['cost_article_usd'], 4 ),
            'cost_day_usd'    => round( (float) $usage['cost_day_usd'], 4 ),
            'limits'          => $limits,
            'created_at'      => gmdate( 'Y-m-d H:i:s' ),
        ];
        if ( $post_id > 0 ) {
            update_post_meta( $post_id, self::NOTICE_META, $notice );
        }
        $all = get_option( self::NOTICES_OPTION, [] );
        if ( ! is_array( $all ) ) {
            $all = [];
        }
        $all[] = $notice;
        if ( count( $all ) > 50 ) {
            $all = array_slice( $all, -50 );
        }
        update_option( self::NOTICES_OPTION, $all, false );

        $question_id = 0;
        if ( class_exists( 'PressHub_AI_Journalist_Questions' ) && $post_id > 0 ) {
            try {
                $q = PressHub_AI_Journalist_Questions::ask( [
                    'post_id'   => $post_id,
                    'date'      => $date,
                    'topic_key' => sanitize_title( (string) ( $context['topic_key'] ?? '' ) ),
                    'work_key'  => $date . ':' . sanitize_title( (string) ( $context['topic_key'] ?? '' ) ),
                    'question'  => $message,
                    'reason'    => $code,
                    'blocking'   => false,
                    'skip_email' => class_exists( 'PressHub_AI_Research_Notifications' ),
                    'state'      => [ 'orchestrator_notice' => $notice ],
                ] );
                if ( is_array( $q ) ) {
                    $question_id = (int) ( $q['id'] ?? 0 );
                }
            } catch ( \Throwable $e ) {
                // The stored notice, log and audit record still tell editors.
                $question_id = 0;
            }
        }
        $notice['question_id'] = $question_id;

        if ( $question_id > 0 && class_exists( 'PressHub_AI_Research_Notifications' ) ) {
            PressHub_AI_Research_Notifications::notify_article_stopped( [
                'post_id'     => $post_id,
                'date'        => $date,
                'title'       => (string) ( $context['title'] ?? '' ),
                'question_id' => $question_id,
                'round'       => $round,
                'attempt'     => max( 1, (int) ( $context['attempt'] ?? 1 ) ),
                'code'        => $code,
                'reason'      => $message,
                'checks'      => is_array( $details['checks'] ?? null ) ? $details['checks'] : [],
            ] );
        }

        // #546: a legal review stop also warns every editor (always on).
        if ( class_exists( 'PressHub_AI_Legal_Warnings' )
            && 'review_blocking_findings' === $code
            && 'legal_reviewer' === (string) ( $details['role'] ?? '' ) ) {
            try {
                PressHub_AI_Legal_Warnings::notify_research_stop( $post_id, $details, $message, $date );
            } catch ( \Throwable $e ) {
                // The stored notice, question, approver email, log and audit still tell editors.
            }
        }

        self::log_and_audit( 'warning', 'Research Orchestrator stopped for human editors: ' . $message, [
            'action'       => self::ACTION,
            'post_id'      => $post_id,
            'date'         => $date,
            'round'        => $round,
            'reason_code'  => $code,
            'details'      => $details,
            'question_id'  => $question_id,
            'article_turns'=> (int) $usage['article_turns'],
            'cost_article' => round( (float) $usage['cost_article_usd'], 4 ),
        ] );

        return [
            'status'                => 'needs_editors',
            'escalated'             => true,
            'reason_code'           => $code,
            'reason'                => $message,
            'details'               => $details,
            'comment_outcomes'      => self::sanitize_comment_outcomes( $details['comment_outcomes'] ?? [] ),
            'notice'                => $notice,
            'question_id'           => $question_id,
            'context'               => $context,
            'usage'                 => $usage,
            'limits'                => $limits,
            'summaries'             => $summaries,
            'events'                => $events,
            'generation_record_ids' => $records,
        ];
    }

    /**
     * Normalize optional Orchestrator-reported per-comment outcomes.
     *
     * @param mixed $raw Raw comment_outcomes value from the plan JSON.
     * @return array<int,array{comment_id:string,status:string,reason:string}>
     */
    private static function sanitize_comment_outcomes( $raw ): array {
        if ( ! is_array( $raw ) ) {
            return [];
        }
        $out = [];
        foreach ( $raw as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            $cid    = trim( (string) ( $item['comment_id'] ?? '' ) );
            $status = sanitize_key( (string) ( $item['status'] ?? '' ) );
            if ( '' === $cid || ! in_array( $status, [ 'done', 'done_in_part', 'not_done' ], true ) ) {
                continue;
            }
            $reason = function_exists( 'sanitize_textarea_field' )
                ? sanitize_textarea_field( (string) ( $item['reason'] ?? '' ) )
                : trim( (string) ( $item['reason'] ?? '' ) );
            $out[] = [
                'comment_id' => $cid,
                'status'     => $status,
                'reason'     => $reason,
            ];
        }
        return $out;
    }

    /**
     * Deterministic fingerprint of a draft's editorial content, used to detect
     * whether an approval round actually produced a revised version.
     *
     * @param mixed $draft Draft array or null.
     */
    private static function draft_fingerprint( $draft ): string {
        if ( ! is_array( $draft ) ) {
            return '';
        }
        $source_ids = array_values( array_unique( array_filter( array_map( 'strval', (array) ( $draft['source_ids'] ?? [] ) ), 'strlen' ) ) );
        sort( $source_ids );
        $payload = [
            'headline'   => trim( (string) ( $draft['headline'] ?? '' ) ),
            'summary'    => trim( (string) ( $draft['summary'] ?? '' ) ),
            'body'       => trim( (string) ( $draft['body'] ?? '' ) ),
            'source_ids' => $source_ids,
        ];
        $encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $payload ) : json_encode( $payload );
        return md5( is_string( $encoded ) ? $encoded : '' );
    }

    /**
     * #475 (S2c) & #633: Normalize pooled approver comments without regex
     * classification or blocking. Interpreting editorial vs. research work,
     * rule-violating requests, and conflicts belongs in prompt space inside
     * the Research Orchestrator (`ask_editors` / `comment_outcomes`).
     *
     * @return array<int,array>
     */
    public static function sort_approval_comments( array $pooled_comments ): array {
        $sorted = [];
        foreach ( $pooled_comments as $c ) {
            if ( ! is_array( $c ) ) {
                continue;
            }
            $text = trim( (string) ( $c['text'] ?? '' ) );
            if ( '' === $text ) {
                continue;
            }
            $sorted[] = [
                'comment_id' => (string) ( $c['comment_id'] ?? '' ),
                'approvers'  => array_values( array_map( 'intval', (array) ( $c['approvers'] ?? [] ) ) ),
                'text'       => $text,
                'kind'       => 'comment',
                'reason'     => '',
            ];
        }
        return $sorted;
    }

    /**
     * #475 (S2c) & #633: Run one orchestrated approval-comment round.
     * Passes round_max_searches as Orchestrator guidance (#536 slice 3),
     * enforces the hard round_max_loops loop cap, passes all pooled comments
     * to the Orchestrator (no regex pre-blocking), and builds a per-comment
     * report from Orchestrator `comment_outcomes` or observable run facts.
     */
    public static function run_approval_round( array $context, array $options = [] ) {
        $post_id = max( 0, (int) ( $context['post_id'] ?? 0 ) );
        $round   = max( 1, (int) ( $context['round'] ?? 1 ) );
        $loop    = max( 1, (int) ( $context['loop'] ?? $round ) );
        $limits  = self::limits();
        $max_loops = max( 1, (int) ( $limits['round_max_loops'] ?? 2 ) );
        if ( $loop > $max_loops ) {
            return new WP_Error( 'approval_round_limit', sprintf( __( 'Approval-round revision loop limit (%d) reached.', 'presshub-ai-editor' ), $max_loops ) );
        }
        $pooled = (array) ( $context['pooled_comments'] ?? [] );
        $sorted = self::sort_approval_comments( $pooled );

        $run_out = null;
        if ( ! empty( $sorted ) ) {
            $date_for_usage = (string) ( $context['date'] ?? '' );
            $scope          = ! empty( $context['checkpoint_scope'] )
                ? (string) $context['checkpoint_scope']
                : 'approval:' . $round . ':' . $loop;
            $resuming       = ( $post_id > 0 && is_array( self::load_checkpoint( $post_id, $scope ) ) );
            // Each approval revision loop gets a fresh round-turn budget while
            // preserving article_turns, round_searches, extra_turns, and costs.
            // Never reset round_turns when resuming a checkpointed tick.
            if ( $post_id > 0 && ! $resuming ) {
                $u = self::usage( $post_id, $date_for_usage, $round );
                $u['round_turns']       = 0;
                $u['extra_round_turns'] = 0;
                self::save_usage( $post_id, $date_for_usage, $u );
            }
            $before_verified_ids = array_values( array_map( 'strval', array_column( (array) ( $context['request']['verified_sources'] ?? [] ), 'id' ) ) );
            $run_ctx = array_merge( $context, [
                'is_approval_round' => true,
                'checkpoint_scope'  => $scope,
                'sorted_comments'   => $sorted,
                'goal'              => (string) ( $context['goal'] ?? 'Handle approver comments for round ' . $round ),
            ] );
            if ( empty( $run_ctx['evidence_pack'] ) || ! is_array( $run_ctx['evidence_pack'] ) ) {
                $hydrated = ( $post_id > 0 && class_exists( 'PressHub_AI_Journalist_History' ) && method_exists( 'PressHub_AI_Journalist_History', 'latest_evidence_pack' ) )
                    ? PressHub_AI_Journalist_History::latest_evidence_pack( $post_id )
                    : [];
                if ( is_array( $hydrated ) && ! empty( $hydrated ) ) {
                    $run_ctx['evidence_pack'] = $hydrated;
                } elseif ( ! empty( $context['request']['verified_sources'] ) && is_array( $context['request']['verified_sources'] ) ) {
                    $vs = array_values( $context['request']['verified_sources'] );
                    $run_ctx['evidence_pack'] = [ 'verified_sources' => $vs, 'sources' => $vs ];
                }
            }
            $run_out = self::run( $run_ctx, $options );
            if ( is_wp_error( $run_out ) ) {
                return $run_out;
            }
            if ( is_array( $run_out ) && 'checkpointed' === (string) ( $run_out['status'] ?? '' ) ) {
                return [
                    'status'                => 'checkpointed',
                    'escalated'             => false,
                    'reason_code'           => (string) ( $run_out['reason_code'] ?? 'time_budget' ),
                    'reason'                => (string) ( $run_out['reason'] ?? '' ),
                    'checkpoint'            => (array) ( $run_out['checkpoint'] ?? [] ),
                    'sorted_comments'       => $sorted,
                    'summaries'             => (array) ( $run_out['summaries'] ?? [] ),
                    'generation_record_ids' => (array) ( $run_out['generation_record_ids'] ?? [] ),
                    'prompt_version_refs'   => (array) ( $run_out['prompt_version_refs'] ?? [] ),
                    'context'               => is_array( $run_out['context'] ?? null ) ? $run_out['context'] : $context,
                ];
            }
            // #554 slice 1: persist verified discovery sources added during the round
            // if run() has not already persisted the exact same verified source list.
            if ( is_array( $run_out['context'] ?? null ) ) {
                $merged_ctx   = $run_out['context'];
                $merged_req   = is_array( $merged_ctx['request'] ?? null ) ? $merged_ctx['request'] : null;
                $merged_pack  = is_array( $merged_ctx['evidence_pack'] ?? null ) ? $merged_ctx['evidence_pack'] : null;
                if ( null !== $merged_req && null !== $merged_pack ) {
                    $after_verified_ids = array_values( array_map( 'strval', array_column( (array) ( $merged_req['verified_sources'] ?? [] ), 'id' ) ) );
                    $pid = ! empty( $context['post_id'] ) ? max( 0, (int) $context['post_id'] ) : 0;
                    $stored_verified_ids = $before_verified_ids;
                    if ( $pid > 0 && class_exists( 'PressHub_AI_Journalist_History' ) && method_exists( 'PressHub_AI_Journalist_History', 'latest_evidence_pack' ) ) {
                        $latest_pack = PressHub_AI_Journalist_History::latest_evidence_pack( $pid );
                        if ( is_array( $latest_pack ) && ! empty( $latest_pack['verified_sources'] ) && is_array( $latest_pack['verified_sources'] ) ) {
                            $stored_verified_ids = array_values( array_map( 'strval', array_column( $latest_pack['verified_sources'], 'id' ) ) );
                        }
                    }
                    if ( $after_verified_ids !== $before_verified_ids && $after_verified_ids !== $stored_verified_ids && $pid > 0 ) {
                        self::persist_merged_evidence( $pid, $merged_req, $merged_pack );
                    }
                }
            }
        }

        $summaries           = is_array( $run_out ) ? (array) ( $run_out['summaries'] ?? [] ) : [];
        $searches_tried      = [];
        $searches_by_comment = [];
        $sources_added       = [];
        $search_failures     = 0;
        $search_limited      = false;
        foreach ( $summaries as $sum ) {
            $tool = (string) ( $sum['tool'] ?? '' );
            if ( in_array( $tool, [ 'web_search', 'academic_search', 'fetch_source', 'memory_recall', 'archive_search' ], true ) ) {
                $search_label     = $tool . ( ! empty( $sum['ok'] ) ? ' (ok)' : ' (failed)' );
                $searches_tried[] = $search_label;
                $sum_cid          = trim( (string) ( $sum['comment_id'] ?? '' ) );
                if ( '' !== $sum_cid ) {
                    $searches_by_comment[ $sum_cid ][] = $search_label;
                }
                if ( empty( $sum['ok'] ) ) {
                    $search_failures++;
                    if ( false !== stripos( (string) ( $sum['error'] ?? '' ), 'limit' ) ) {
                        $search_limited = true;
                    }
                } elseif ( array_key_exists( 'verified_added', $sum ) ) {
                    if ( (int) $sum['verified_added'] > 0 ) {
                        $sources_added[] = (string) ( $sum['result_id'] ?? '' );
                    }
                } elseif ( false === strpos( (string) ( $sum['summary'] ?? '' ), 'sources=0' ) ) {
                    $sources_added[] = (string) ( $sum['result_id'] ?? '' );
                }
            }
        }
        $draft_out       = is_array( $run_out ) && isset( $run_out['draft'] ) && is_array( $run_out['draft'] ) ? $run_out['draft'] : null;
        $before_draft_fp = self::draft_fingerprint( $context['draft'] ?? null );
        $after_draft_fp  = self::draft_fingerprint( $draft_out );
        $draft_revised   = ( null !== $draft_out ) && ( '' === $before_draft_fp || $after_draft_fp !== $before_draft_fp );
        $escalated       = is_array( $run_out ) && ( ! empty( $run_out['escalated'] ) || 'needs_editors' === (string) ( $run_out['status'] ?? '' ) );
        $run_reason      = is_array( $run_out ) ? trim( (string) ( $run_out['reason'] ?? '' ) ) : '';
        $outcomes_by_id  = [];
        if ( is_array( $run_out ) && ! empty( $run_out['comment_outcomes'] ) && is_array( $run_out['comment_outcomes'] ) ) {
            foreach ( self::sanitize_comment_outcomes( $run_out['comment_outcomes'] ) as $oc ) {
                $outcomes_by_id[ $oc['comment_id'] ] = $oc;
            }
        }

        $report = [];
        foreach ( $sorted as $c ) {
            $cid              = (string) ( $c['comment_id'] ?? '' );
            $comment_searches = ! empty( $searches_by_comment )
                ? (array) ( $searches_by_comment[ $cid ] ?? [] )
                : $searches_tried;
            $entry = [
                'comment_id'     => $cid,
                'approvers'      => $c['approvers'],
                'text'           => (string) ( $c['text'] ?? '' ),
                'kind'           => (string) $c['kind'],
                'status'         => 'done',
                'reason'         => '',
                'sources_used'   => [],
                'searches_tried' => [],
            ];
            if ( isset( $outcomes_by_id[ $cid ] ) ) {
                $entry['status'] = $outcomes_by_id[ $cid ]['status'];
                $entry['reason'] = $outcomes_by_id[ $cid ]['reason'];
                if ( ! empty( $searches_by_comment[ $cid ] ) ) {
                    $entry['searches_tried'] = $searches_by_comment[ $cid ];
                    if ( 'not_done' !== $entry['status'] && ! empty( $sources_added ) ) {
                        $entry['sources_used'] = $sources_added;
                    }
                } elseif ( 'not_done' !== $entry['status'] && ! empty( $sources_added ) ) {
                    $entry['searches_tried'] = $comment_searches;
                    $entry['sources_used']   = $sources_added;
                }
            } elseif ( $escalated ) {
                $entry['status'] = 'not_done';
                $entry['reason'] = '' !== $run_reason
                    ? $run_reason
                    : __( 'The Research Orchestrator stopped and asked editors to decide.', 'presshub-ai-editor' );
                if ( ! empty( $comment_searches ) ) {
                    $entry['searches_tried'] = $comment_searches;
                }
            } elseif ( ! empty( $comment_searches ) && empty( $sources_added ) ) {
                $entry['searches_tried'] = $comment_searches;
                if ( ! $draft_revised ) {
                    $entry['status'] = 'not_done';
                    $entry['reason'] = ( $search_failures > 0 || $search_limited )
                        ? __( 'No citable public sources were found (some searches failed or hit a cost/turn cap); no revised draft was produced.', 'presshub-ai-editor' )
                        : __( 'No citable public sources were found; no revised draft was produced.', 'presshub-ai-editor' );
                } else {
                    $entry['status'] = 'done_in_part';
                    $entry['reason'] = __( 'No citable public sources were found from the searches tried; the draft was revised with existing evidence only.', 'presshub-ai-editor' );
                }
            } elseif ( ! $draft_revised ) {
                $entry['status'] = 'not_done';
                $entry['reason'] = __( 'No revised draft was produced; the article was sent without this change.', 'presshub-ai-editor' );
                if ( ! empty( $comment_searches ) ) {
                    $entry['searches_tried'] = $comment_searches;
                }
            } elseif ( ! empty( $comment_searches ) && ! empty( $sources_added ) && ( $search_failures > 0 || $search_limited ) ) {
                $entry['status']         = 'done_in_part';
                $entry['searches_tried'] = $comment_searches;
                $entry['sources_used']   = $sources_added;
                $entry['reason']         = __( 'Some searches failed or were skipped; the sources that were found were used.', 'presshub-ai-editor' );
            } else {
                $entry['status'] = 'done';
                $entry['reason'] = __( 'Handled in the new version.', 'presshub-ai-editor' );
                if ( ! empty( $sources_added ) && ! empty( $comment_searches ) ) {
                    $entry['searches_tried'] = $comment_searches;
                    $entry['sources_used']   = $sources_added;
                }
            }
            $report[] = $entry;
        }
        if ( $post_id > 0 ) {
            self::log_and_audit( 'info', 'Research Orchestrator approval round report built', [
                'action'   => self::ACTION,
                'post_id'  => $post_id,
                'date'     => (string) ( $context['date'] ?? '' ),
                'round'    => $round,
                'turn'     => 0,
                'event'    => 'round_reported',
                'statuses' => array_count_values( array_column( $report, 'status' ) ),
                'searches_tried' => count( $searches_tried ),
            ] );
        }

        $prev_summary = $post_id > 0 ? get_post_meta( $post_id, '_presshub_research_orchestrator_summary', true ) : [];
        $prev_summary = is_array( $prev_summary ) ? $prev_summary : [];
        $round_reviews = is_array( $run_out ) && ! empty( $run_out['reviews'] )
            ? (array) $run_out['reviews']
            : ( is_array( $prev_summary['reviews'] ?? null ) ? $prev_summary['reviews'] : [] );
        $round_checks = is_array( $run_out ) && ! empty( $run_out['checks'] ) ? (array) $run_out['checks'] : [];
        $round_code_ok = ! empty( $round_checks )
            ? empty( array_filter( $round_checks, static function ( $c ) { return is_array( $c ) && empty( $c['passed'] ); } ) )
            : ! empty( $prev_summary['code_checks_ok'] );
        if ( $post_id > 0 ) {
            update_post_meta( $post_id, '_presshub_research_orchestrator_summary', [
                'what_it_did'    => array_column( $summaries, 'summary' ),
                'could_not_find' => array_values( array_filter( array_map( static function ( $r ) {
                    return 'not_done' === $r['status'] ? $r['reason'] : '';
                }, $report ), 'strlen' ) ),
                'open_doubts'    => is_array( $run_out ) ? (array) ( $run_out['open_doubts'] ?? [] ) : [],
                'usage'          => is_array( $run_out ) ? (array) ( $run_out['usage'] ?? [] ) : [],
                'reviews'        => $round_reviews,
                'code_checks_ok' => $round_code_ok,
            ] );
        }

        return [
            'status'                => is_array( $run_out ) ? (string) ( $run_out['status'] ?? 'ready' ) : 'ready',
            'escalated'             => is_array( $run_out ) && ! empty( $run_out['escalated'] ),
            'reason_code'           => is_array( $run_out ) ? (string) ( $run_out['reason_code'] ?? '' ) : '',
            'reason'                => is_array( $run_out ) ? (string) ( $run_out['reason'] ?? '' ) : '',
            'draft'                 => is_array( $run_out ) && isset( $run_out['draft'] ) ? $run_out['draft'] : null,
            'comment_report'        => $report,
            'sorted_comments'       => $sorted,
            'searches_tried'        => $searches_tried,
            'sources_added'         => $sources_added,
            'summaries'             => $summaries,
            'checks'                => is_array( $run_out ) ? (array) ( $run_out['checks'] ?? [] ) : [],
            'warnings'              => is_array( $run_out ) ? (array) ( $run_out['warnings'] ?? [] ) : [],
            'reviews'               => $round_reviews,
            'generation_record_ids' => is_array( $run_out ) ? (array) ( $run_out['generation_record_ids'] ?? [] ) : [],
            'prompt_version_refs'   => is_array( $run_out ) ? (array) ( $run_out['prompt_version_refs'] ?? [] ) : [],
            'context'               => is_array( $run_out ) && isset( $run_out['context'] ) ? $run_out['context'] : $context,
        ];
    }

    /** Recent escalation notices for editors/Hub/Help (until S3 Hub view). */
    public static function notices(): array {
        $all = get_option( self::NOTICES_OPTION, [] );
        return is_array( $all ) ? $all : [];
    }

    private static function log_and_audit( string $level, string $message, array $context ): void {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            if ( 'error' === $level ) {
                PressHub_AI_Logger::error( $message, $context );
            } elseif ( 'warning' === $level ) {
                PressHub_AI_Logger::warning( $message, $context );
            } else {
                PressHub_AI_Logger::info( $message, $context );
            }
        }
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            $post_id = (int) ( $context['post_id'] ?? 0 );
            PressHub_AI_Audit_Logger::log(
                'research_orchestrator_' . ( 'error' === $level ? 'error' : ( 'warning' === $level ? 'escalated' : (string) ( $context['event'] ?? 'call' ) ) ),
                'research_orchestrator',
                (string) $post_id,
                $context
            );
        }
    }
}
