<?php
/**
 * PressHub_AI_Daily_Dossier — the day's internal news dossier (2.93.0).
 *
 * After the morning harvest, one AI call reads the whole pool (articles,
 * press releases, posts of the monitored social accounts) and writes a list
 * of the day's stories. Each story keeps its facts, what is new since the
 * editorial memory last saw it, verbatim quotes with the person who said them
 * (for a monitored account: name, @handle, platform, alignment and link) and
 * the pool items it came from. The dossier is never published.
 *
 * Through the day the dossier is updated with what arrives later: the noon
 * harvest, manual uploads, single-source harvests and new posts of the
 * monitored accounts (read from the social monitor's store without marking
 * them used, so the next harvest still takes them). An update sends only the
 * new items and the current stories; the AI returns the stories that change
 * and the new ones, and PressHub merges them by story key.
 *
 * The written brief, the podcast script and the shorts are written from it:
 * - the brief reads the stories in place of the raw pool (as_articles());
 * - the podcast script gets the dossier next to the brief (prompt_block());
 * - the shorts of a podcast post get it next to the podcast script.
 * Without a dossier (switch off, not built yet, failed) every output reads
 * what it read before.
 *
 * Quotes are checked in code: a quote that is not found word for word in the
 * item it names is dropped, so a paraphrase is never shown as a quote.
 *
 * Storage: one option per day (OPTION_PREFIX . Y-m-d, not autoloaded), kept
 * as long as editorial memory entries (pruned on the same daily cron).
 *
 * @package presshub-ai-editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Daily_Dossier {

    const OPTION_PREFIX = 'presshub_ai_dossier_day_';
    const CRON_HOOK     = 'presshub_ai_dossier_refresh';
    const ACTION        = 'daily_dossier';
    const RECORD_KIND   = 'daily_dossier';
    const POST_REFRESH  = 'presshub_ai_dossier_refresh_now';
    const LOCK_PREFIX   = 'presshub_ai_dossier_lock_';
    /** Seconds a refresh may hold the day's lock (two attempts, each a Flex wait of up to 30 minutes plus a Standard retry). */
    const LOCK_TTL      = 5400;
    /** Seconds before a refresh queued by a harvest runs (lets the request finish). */
    const HARVEST_DELAY = 15;
    /** Seconds before a busy refresh tries again. */
    const BUSY_RETRY    = 300;
    /** Update history entries kept per day. */
    const HISTORY_MAX   = 40;
    /** AI attempts per refresh: the second one gets the reason the first was unusable. */
    const ATTEMPTS      = 2;
    const SCHEMA        = 1;

    /** @var callable|null Test seam: fn( string $sys, string $user ): string|WP_Error. */
    private static $ai_caller = null;
    /** @var int|null Test seam for the clock. */
    private static $now = null;

    public static function set_ai_caller( ?callable $caller ): void {
        self::$ai_caller = $caller;
    }

    public static function set_now( ?int $now ): void {
        self::$now = $now;
    }

    private static function now(): int {
        return self::$now ?? time();
    }

    // ------------------------------------------------------------------
    // Hooks and triggers
    // ------------------------------------------------------------------

    public static function register_hooks(): void {
        if ( ! function_exists( 'add_action' ) ) {
            return;
        }
        add_action( self::CRON_HOOK, [ __CLASS__, 'handle_cron' ], 10, 1 );
        add_action( 'presshub_ai_harvest_snapshot_saved', [ __CLASS__, 'on_snapshot_saved' ], 10, 2 );
        add_action( 'presshub_ai_social_monitor_posts_ready', [ __CLASS__, 'on_social_posts' ], 10, 0 );
        add_action( 'presshub_ai_document_portal_ready', [ __CLASS__, 'on_social_posts' ], 10, 0 );
        add_action( 'presshub_ai_prune_memory_entries', [ __CLASS__, 'prune' ], 20, 0 );
        add_action( 'admin_post_' . self::POST_REFRESH, [ __CLASS__, 'handle_admin_refresh' ] );
    }

    public static function enabled(): bool {
        return class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_dossier_enabled();
    }

    public static function today(): string {
        return function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', self::now() ) : gmdate( 'Y-m-d', self::now() );
    }

    /**
     * A harvest (morning, noon, one source or a manual upload) saved its
     * snapshot: queue an update of that day's dossier.
     */
    public static function on_snapshot_saved( $date = '', $edition = 'morning' ): void {
        if ( ! self::enabled() || ! self::valid_date( (string) $date ) ) {
            return;
        }
        self::schedule( (string) $date, self::HARVEST_DELAY );
    }

    /**
     * New posts of the monitored accounts (or a transcript) arrived: queue an
     * update of today's dossier, at most once per "Dossier update interval".
     * Nothing happens before the morning harvest built today's dossier.
     */
    public static function on_social_posts(): void {
        if ( ! self::enabled() ) {
            return;
        }
        $minutes = PressHub_AI_Settings_Storage::get_dossier_update_minutes();
        if ( $minutes <= 0 ) {
            return;
        }
        $date    = self::today();
        $dossier = self::load( $date );
        if ( null === $dossier || empty( $dossier['stories'] ) ) {
            return;
        }
        $last  = (int) strtotime( (string) ( $dossier['updated_at'] ?? '' ) );
        $delay = max( 0, ( $last + $minutes * 60 ) - self::now() );
        self::schedule( $date, $delay );
    }

    /**
     * Queue one refresh of a day's dossier. A refresh already waiting is kept
     * (it reads whatever is new when it runs).
     */
    public static function schedule( string $date, int $delay = 0 ): bool {
        if ( ! function_exists( 'wp_schedule_single_event' ) ) {
            return false;
        }
        if ( function_exists( 'presshub_ai_refresh_cron_cache' ) ) {
            presshub_ai_refresh_cron_cache();
        }
        if ( function_exists( 'wp_next_scheduled' ) && false !== wp_next_scheduled( self::CRON_HOOK, [ $date ] ) ) {
            return true;
        }
        $ok = wp_schedule_single_event( self::now() + max( 0, $delay ), self::CRON_HOOK, [ $date ] );
        return false !== $ok && ! ( function_exists( 'is_wp_error' ) && is_wp_error( $ok ) );
    }

    public static function handle_cron( $date = '' ): void {
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }
        $date = self::valid_date( (string) $date ) ? (string) $date : self::today();
        if ( ! self::enabled() ) {
            return;
        }
        $result = self::refresh( $date, 'scheduled' );
        if ( is_wp_error( $result ) && 'dossier_busy' === $result->get_error_code() ) {
            self::schedule( $date, self::BUSY_RETRY );
        }
    }

    /**
     * Before the brief is written: read what arrived since the last update, so
     * the brief starts from the whole pool. Returns the dossier to use, or null.
     */
    public static function for_generation( string $date ): ?array {
        if ( ! self::enabled() ) {
            return null;
        }
        $result = self::refresh( $date, 'generation' );
        if ( is_wp_error( $result ) && class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Daily dossier: the update before the brief did not run; the brief uses the dossier as it is (or the harvested pool when there is none).', [
                'date'  => $date,
                'error' => $result->get_error_message(),
            ] );
        }
        return self::usable( $date );
    }

    /** The day's dossier when it is on and has stories, else null. */
    public static function usable( string $date ): ?array {
        if ( ! self::enabled() ) {
            return null;
        }
        $dossier = self::load( $date );
        return ( null !== $dossier && ! empty( $dossier['stories'] ) ) ? $dossier : null;
    }

    // ------------------------------------------------------------------
    // Storage
    // ------------------------------------------------------------------

    public static function valid_date( string $date ): bool {
        return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date );
    }

    public static function option_name( string $date ): string {
        return self::OPTION_PREFIX . preg_replace( '/[^0-9\-]/', '', $date );
    }

    public static function load( string $date ): ?array {
        if ( ! self::valid_date( $date ) ) {
            return null;
        }
        $raw = get_option( self::option_name( $date ), null );
        if ( is_string( $raw ) && '' !== $raw ) {
            $raw = json_decode( $raw, true );
        }
        return is_array( $raw ) && isset( $raw['stories'] ) ? $raw : null;
    }

    public static function save( string $date, array $dossier ): void {
        $json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $dossier, JSON_UNESCAPED_UNICODE ) : json_encode( $dossier, JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- fallback for when WordPress is not loaded (unit tests).
        if ( false === $json ) {
            return;
        }
        update_option( self::option_name( $date ), $json, false );
    }

    public static function empty_dossier( string $date ): array {
        return [
            'schema'     => self::SCHEMA,
            'date'       => $date,
            'created_at' => '',
            'updated_at' => '',
            'revision'   => 0,
            'next_ref'   => 1,
            'items'      => [],
            'stories'    => [],
            'history'    => [],
            'last_error' => '',
        ];
    }

    /** Delete the dossiers older than the editorial memory retention. */
    public static function prune(): int {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->options ) || ! method_exists( $wpdb, 'get_col' ) ) {
            return 0;
        }
        $days   = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_memory_retention_days() : 365;
        $cutoff = gmdate( 'Y-m-d', self::now() - max( 1, $days ) * DAY_IN_SECONDS );
        $done   = 0;
        // The day's dossiers, and any lock a fatal error left behind.
        foreach ( [ self::OPTION_PREFIX, self::LOCK_PREFIX ] as $prefix ) {
            $names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
            foreach ( (array) $names as $name ) {
                $date = substr( (string) $name, strlen( $prefix ) );
                if ( self::valid_date( $date ) && $date < $cutoff ) {
                    delete_option( (string) $name );
                    $done++;
                }
            }
        }
        return $done;
    }

    // ------------------------------------------------------------------
    // Building and updating
    // ------------------------------------------------------------------

    /**
     * Read the pool items the dossier has not seen yet and build or update it.
     *
     * @return array|WP_Error {status: built|updated|unchanged, ...}
     */
    public static function refresh( string $date, string $trigger = 'manual', $api_client = null ) {
        if ( ! self::valid_date( $date ) ) {
            return new WP_Error( 'dossier_bad_date', 'Invalid dossier date.' );
        }
        $lock = self::take_lock( $date );
        if ( null === $lock ) {
            return new WP_Error( 'dossier_busy', 'Another update of this dossier is running.' );
        }
        try {
            return self::run_refresh( $date, $trigger, $api_client );
        } finally {
            self::release_lock( $date, $lock );
        }
    }

    /**
     * Take the day's lock atomically. The row is inserted with INSERT IGNORE,
     * so only one request gets it; a lock older than LOCK_TTL is taken over
     * with a compare-and-set UPDATE. Without $wpdb (tests) it falls back to
     * the options API.
     *
     * @return string|null The token that holds the lock, or null when busy.
     */
    private static function take_lock( string $date ): ?string {
        global $wpdb;
        $name  = self::LOCK_PREFIX . $date;
        $now   = self::now();
        $value = $now . ':' . ( function_exists( 'wp_generate_password' ) ? wp_generate_password( 12, false ) : bin2hex( random_bytes( 6 ) ) );
        if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
            if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no')", $name, $value ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                return $value;
            }
            $held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT `option_value` FROM `{$wpdb->options}` WHERE `option_name` = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( '' !== $held && $now - (int) $held >= self::LOCK_TTL
                && 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET `option_value` = %s WHERE `option_name` = %s AND `option_value` = %s", $value, $name, $held ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                return $value;
            }
            return null;
        }
        $held = (string) get_option( $name, '' );
        if ( '' !== $held && $now - (int) $held < self::LOCK_TTL ) {
            return null;
        }
        update_option( $name, $value, false );
        return $value;
    }

    /** Release the lock only while it still holds this request's token. */
    private static function release_lock( string $date, string $value ): void {
        global $wpdb;
        $name = self::LOCK_PREFIX . $date;
        if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
            $wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE `option_name` = %s AND `option_value` = %s", $name, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( function_exists( 'wp_cache_delete' ) ) {
                wp_cache_delete( $name, 'options' );
            }
        } elseif ( (string) get_option( $name, '' ) === $value ) {
            delete_option( $name );
        }
    }

    private static function run_refresh( string $date, string $trigger, $api_client ) {
        $dossier = self::load( $date ) ?? self::empty_dossier( $date );
        $batch   = self::collect_items( $date, $dossier );
        $items   = $batch['items'];
        if ( empty( $items ) ) {
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::forget_material( self::ACTION );
            }
            return [ 'status' => 'unchanged', 'revision' => (int) $dossier['revision'] ];
        }
        $mode = empty( $dossier['stories'] ) ? 'build' : 'update';

        try {
            $prompts = self::build_prompts( $date, $mode, $dossier, $items );
        } catch ( \Throwable $e ) {
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::forget_material( self::ACTION );
            }
            return self::fail( $date, $dossier, $trigger, $mode, count( $items ), new WP_Error( 'dossier_prompt_missing', $e->getMessage() ), 0 );
        }

        $user_prompt = $prompts['user'];
        $parsed      = null;
        $record_id   = 0;
        for ( $attempt = 1; $attempt <= self::ATTEMPTS; $attempt++ ) {
            $call      = self::call_ai( $prompts['system'], $user_prompt, $date, $mode, $trigger, $attempt, $items, $batch, $api_client );
            $record_id = $call['record_id'];
            if ( is_wp_error( $call['response'] ) ) {
                return self::fail( $date, $dossier, $trigger, $mode, count( $items ), $call['response'], $record_id );
            }
            $parsed = self::parse_response( (string) $call['response'], $items );
            if ( ! is_wp_error( $parsed ) ) {
                break;
            }
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::log( $attempt < self::ATTEMPTS ? 'WARNING' : 'ERROR', sprintf( 'Daily dossier: unusable AI answer (attempt %d of %d): %s', $attempt, self::ATTEMPTS, $parsed->get_error_message() ), [ 'date' => $date, 'record_id' => $record_id ] );
            }
            $user_prompt = $prompts['user'] . "\n\nΗ προηγούμενη απάντηση δεν ήταν χρήσιμη: " . $parsed->get_error_message() . "\nΕπίστρεψε μόνο έγκυρο JSON στη μορφή που ζητήθηκε.";
        }
        if ( is_wp_error( $parsed ) ) {
            return self::fail( $date, $dossier, $trigger, $mode, count( $items ), $parsed, $record_id );
        }

        $now_iso = gmdate( 'c', self::now() );
        $merge   = self::merge( $dossier, $parsed['stories'], $items, $now_iso );
        $dossier = $merge['dossier'];
        foreach ( $items as $item ) {
            $dossier['items'][ $item['key'] ] = $item['meta'];
        }
        $dossier['next_ref']   = (int) $batch['next_ref'];
        $dossier['revision']   = (int) $dossier['revision'] + 1;
        $dossier['updated_at'] = $now_iso;
        if ( '' === (string) $dossier['created_at'] ) {
            $dossier['created_at'] = $now_iso;
        }
        $dossier['last_error'] = '';
        $dossier['history'][]  = [
            'at'              => $now_iso,
            'trigger'         => $trigger,
            'mode'            => $mode,
            'status'          => 'ok',
            'items'           => count( $items ),
            'left_out'        => (int) $batch['left_out'],
            'stories_new'     => $merge['new'],
            'stories_updated' => $merge['updated'],
            'quotes_dropped'  => (int) $parsed['quotes_dropped'],
            'stories_dropped' => (int) $parsed['stories_dropped'],
            'merged_flagged'  => (array) $parsed['merged_flagged'],
            'record_id'       => $record_id,
        ];
        $dossier['history'] = array_slice( $dossier['history'], -self::HISTORY_MAX );
        self::save( $date, $dossier );
        if ( function_exists( 'do_action' ) ) {
            // 2.101.0: long-term memory (PressHub_AI_Memory_Bridge) stores the changed stories.
            do_action( 'presshub_ai_dossier_refreshed', $date, $dossier );
        }

        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            if ( ! empty( $parsed['merged_flagged'] ) ) {
                PressHub_AI_Logger::warning( sprintf( 'Daily dossier: flagged %d story(ies) possibly joining a second event for %s: %s', count( $parsed['merged_flagged'] ), $date, implode( ', ', array_column( $parsed['merged_flagged'], 'key' ) ) ), [
                    'date'           => $date,
                    'trigger'        => $trigger,
                    'record_id'      => $record_id,
                    'merged_flagged' => $parsed['merged_flagged'],
                ] );
            }
            PressHub_AI_Logger::info( sprintf( 'Daily dossier %s for %s: %d new item(s), %d new and %d updated stories (%d in all).', 'build' === $mode ? 'built' : 'updated', $date, count( $items ), $merge['new'], $merge['updated'], count( $dossier['stories'] ) ), [
                'date'            => $date,
                'trigger'         => $trigger,
                'revision'        => $dossier['revision'],
                'quotes_dropped'  => $parsed['quotes_dropped'],
                'stories_dropped' => $parsed['stories_dropped'],
                'merged_flagged'  => array_column( $parsed['merged_flagged'], 'key' ),
                'left_out'        => $batch['left_out'],
                'record_id'       => $record_id,
            ] );
        }
        if ( $batch['left_out'] > 0 ) {
            // The rest goes into the next update.
            self::schedule( $date, 60 );
        }

        return [
            'status'          => 'build' === $mode ? 'built' : 'updated',
            'revision'        => (int) $dossier['revision'],
            'items'           => count( $items ),
            'stories'         => count( $dossier['stories'] ),
            'stories_new'     => $merge['new'],
            'stories_updated' => $merge['updated'],
            'record_id'       => $record_id,
        ];
    }

    private static function fail( string $date, array $dossier, string $trigger, string $mode, int $items, WP_Error $error, int $record_id ): WP_Error {
        $dossier['last_error'] = $error->get_error_message();
        $dossier['history'][]  = [
            'at'        => gmdate( 'c', self::now() ),
            'trigger'   => $trigger,
            'mode'      => $mode,
            'status'    => 'error',
            'items'     => $items,
            'error'     => mb_substr( $error->get_error_message(), 0, 300 ),
            'record_id' => $record_id,
        ];
        $dossier['history'] = array_slice( $dossier['history'], -self::HISTORY_MAX );
        self::save( $date, $dossier );
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::error( 'Daily dossier ' . ( 'build' === $mode ? 'build' : 'update' ) . ' failed: ' . $error->get_error_message(), [
                'date'      => $date,
                'trigger'   => $trigger,
                'items'     => $items,
                'record_id' => $record_id,
            ] );
        }
        return $error;
    }

    /**
     * The pool items of the day the dossier has not read yet, oldest first
     * after the manual uploads, press releases and social posts (as the
     * harvest orders them), within "Dossier items per update".
     *
     * @return array{items: array, left_out: int, next_ref: int}
     */
    public static function collect_items( string $date, array $dossier ): array {
        $pool = [];
        if ( class_exists( 'PressHub_AI_News_Harvester' ) ) {
            $harvester = new PressHub_AI_News_Harvester();
            foreach ( [ 'morning', 'noon' ] as $edition ) {
                $snapshot = $harvester->load_snapshot( $date, $edition );
                foreach ( (array) ( $snapshot['articles'] ?? [] ) as $article ) {
                    if ( is_array( $article ) ) {
                        $article['_edition'] = $edition;
                        $pool[]              = $article;
                    }
                }
            }
        }
        // Posts of the monitored accounts that arrived since: only for today,
        // and only once the morning harvest has made the dossier.
        if ( $date === self::today() && ! empty( $dossier['stories'] ) && class_exists( 'PressHub_AI_Social_Monitor' ) ) {
            try {
                foreach ( PressHub_AI_Social_Monitor::peek_for_dossier( self::now() ) as $article ) {
                    $article['_edition'] = 'social';
                    $pool[]              = $article;
                }
            } catch ( \Throwable $e ) {
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning( 'Daily dossier: could not read the social monitor posts: ' . $e->getMessage() );
                }
            }
        }
        if ( $date === self::today() && ! empty( $dossier['stories'] ) && class_exists( 'PressHub_AI_Document_Portal' ) ) {
            try {
                foreach ( PressHub_AI_Document_Portal::peek_for_dossier( self::now() ) as $article ) {
                    $article['_edition'] = 'document_portal';
                    $pool[]              = $article;
                }
            } catch ( \Throwable $e ) {
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning( 'Daily dossier: could not read the document portal items: ' . $e->getMessage() );
                }
            }
        }

        $known = (array) ( $dossier['items'] ?? [] );
        $fresh = [];
        $seen  = [];
        foreach ( $pool as $article ) {
            $key = self::item_key( $article );
            if ( '' === $key || isset( $known[ $key ] ) || isset( $seen[ $key ] ) ) {
                continue;
            }
            $content = trim( (string) ( $article['content'] ?? '' ) );
            if ( '' === $content && '' === trim( (string) ( $article['title'] ?? '' ) ) ) {
                continue;
            }
            $seen[ $key ] = true;
            $fresh[]      = [ 'key' => $key, 'article' => $article ];
        }

        $max      = PressHub_AI_Settings_Storage::get_dossier_max_items();
        $left_out = max( 0, count( $fresh ) - $max );
        if ( $left_out > 0 && class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            PressHub_AI_Knowledge_Cuts::note_material( self::ACTION, 'pool items (the rest go into the next update)', 'max_items', $max, count( $fresh ) );
        } elseif ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            PressHub_AI_Knowledge_Cuts::forget_material( self::ACTION, 'pool items (the rest go into the next update)' );
        }
        $fresh     = array_slice( $fresh, 0, $max );
        $max_chars = PressHub_AI_Settings_Storage::get_dossier_max_chars_per_item();
        $next_ref  = max( 1, (int) ( $dossier['next_ref'] ?? 1 ) );
        $items     = [];
        foreach ( $fresh as $row ) {
            $article = $row['article'];
            $ref     = 'I' . $next_ref++;
            $title   = trim( (string) ( $article['title'] ?? '' ) );
            $content = trim( (string) ( $article['content'] ?? '' ) );
            $content = str_replace( [ '<<<ΥΛΙΚΟ>>>', '<<<ΤΕΛΟΣ ΥΛΙΚΟΥ>>>' ], '', $content );
            $full    = $content;
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                $content = PressHub_AI_Knowledge_Cuts::clip_material( self::ACTION, $content, $max_chars, sprintf( '%s %s', $ref, '' !== $title ? $title : (string) ( $article['url'] ?? '' ) ), '…' );
            } elseif ( mb_strlen( $content ) > $max_chars ) {
                $content = mb_substr( $content, 0, $max_chars ) . '…';
            }
            $items[] = [
                'key'     => $row['key'],
                'ref'     => $ref,
                'content' => $content,
                'full'    => $full,
                'meta'    => self::item_meta( $article, $ref ),
            ];
        }
        return [ 'items' => $items, 'left_out' => $left_out, 'next_ref' => $next_ref ];
    }

    /** A pool item's identity: its id, else its address, else its title. */
    public static function item_key( array $article ): string {
        $id = trim( (string) ( $article['id'] ?? '' ) );
        if ( '' !== $id ) {
            $variant = trim( (string) ( $article['dossier_variant'] ?? '' ) );
            return 'id:' . $id . ( '' !== $variant ? '#' . $variant : '' );
        }
        $url = trim( (string) ( $article['url'] ?? '' ) );
        if ( '' !== $url ) {
            return 'url:' . md5( $url );
        }
        $title = trim( (string) ( $article['title'] ?? '' ) );
        return '' !== $title ? 'title:' . md5( mb_strtolower( $title ) ) : '';
    }

    /** What the dossier keeps of a pool item (no body text). */
    public static function item_meta( array $article, string $ref ): array {
        $is_press  = ! empty( $article['is_press_release'] ) || 'press_release' === ( $article['source_type'] ?? '' );
        $is_social = ! $is_press && ( ! empty( $article['is_social_post'] ) || 'social_post' === ( $article['source_type'] ?? '' ) );
        $alignment = class_exists( 'PressHub_AI_News_Curator' ) ? PressHub_AI_News_Curator::article_alignment( $article ) : '';
        $author    = '';
        if ( $is_social ) {
            // The monitor's source reads "X · Name (@handle)".
            $source = (string) ( $article['source'] ?? '' );
            if ( preg_match( '/·\s*(.+?)\s*\((?:@|facebook\.com)/u', $source, $m ) ) {
                $author = trim( $m[1] );
            }
        }
        return [
            'ref'          => $ref,
            'title'        => mb_substr( trim( (string) ( $article['title'] ?? '' ) ), 0, 300 ),
            'url'          => (string) ( $article['url'] ?? '' ),
            'source'       => mb_substr( trim( (string) ( $article['source'] ?? '' ) ), 0, 200 ),
            'kind'         => $is_press ? 'press_release' : ( $is_social ? 'social_post' : ( ! empty( $article['is_manual'] ) ? 'manual' : 'article' ) ),
            'platform'     => $is_social ? (string) ( $article['platform'] ?? '' ) : '',
            'handle'       => $is_social ? (string) ( $article['handle'] ?? '' ) : '',
            'author'       => $author,
            'alignment'    => $alignment,
            'published_at' => (string) ( $article['published_at'] ?? '' ),
            'edition'      => (string) ( $article['_edition'] ?? '' ),
            'added_at'     => gmdate( 'c', self::now() ),
        ];
    }

    /** The memory's recent stories (key: title — last development), for stable keys. */
    public static function memory_stories( string $date ): string {
        $lines = [];
        if ( class_exists( 'PressHub_AI_Memory_Store' ) && class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_memory_enabled() ) {
            try {
                $from    = gmdate( 'Y-m-d', (int) strtotime( $date . ' -7 days' ) );
                $entries = PressHub_AI_Memory_Store::get_entries_for_range( $from, $date, 'daily' );
                $stories = [];
                foreach ( (array) $entries as $entry ) {
                    if ( ! in_array( (string) ( $entry['status'] ?? '' ), [ 'active', 'stale' ], true ) ) {
                        continue;
                    }
                    $content = PressHub_AI_Memory_Store::decode_content( (string) ( $entry['content_json'] ?? '' ) );
                    foreach ( (array) ( $content['stories'] ?? [] ) as $story ) {
                        if ( empty( $story['key'] ) || empty( $story['title'] ) || false === ( $story['include'] ?? true ) ) {
                            continue;
                        }
                        // Newest entry wins (entries come oldest first or in any order: keep the latest date).
                        $at = (string) ( $entry['period_start'] ?? '' ) . (string) ( $entry['edition'] ?? '' );
                        $k  = (string) $story['key'];
                        if ( ! isset( $stories[ $k ] ) || $stories[ $k ]['at'] <= $at ) {
                            $stories[ $k ] = [ 'at' => $at, 'title' => (string) $story['title'], 'development' => (string) ( $story['development'] ?? '' ), 'date' => (string) ( $entry['period_start'] ?? '' ) ];
                        }
                    }
                }
                foreach ( $stories as $k => $s ) {
                    $lines[] = sprintf( '- %s: %s (%s)%s', $k, $s['title'], $s['date'], '' !== trim( $s['development'] ) ? ' — ' . trim( $s['development'] ) : '' );
                }
            } catch ( \Throwable $e ) {
                $lines = [];
            }
        }
        return empty( $lines ) ? 'Κανένα (η συντακτική μνήμη δεν έχει θέματα για τις τελευταίες 7 ημέρες).' : implode( "\n", $lines );
    }

    /**
     * @return array{system: string, user: string}
     */
    public static function build_prompts( string $date, string $mode, array $dossier, array $items ): array {
        $template = PressHub_AI_Prompt_Loader::load( 'update' === $mode ? 'dossier/update.txt' : 'dossier/build.txt' );
        $system   = strtr( $template, [
            '{date}'           => $date,
            '{memory_stories}' => self::memory_stories( $date ),
        ] );

        $blocks = [];
        foreach ( $items as $item ) {
            $blocks[] = self::render_item( $item );
        }
        $user = sprintf( "Ημερομηνία: %s\n", $date );
        if ( 'update' === $mode ) {
            $user .= "\nΤρέχοντα θέματα του φακέλου (" . count( $dossier['stories'] ) . "):\n\n" . self::render_current( $dossier ) . "\n";
            $history = class_exists( 'PressHub_AI_Memory_Bridge' ) ? PressHub_AI_Memory_Bridge::recall_block( $date, (array) $dossier['stories'], self::ACTION ) : '';
            if ( '' !== $history ) {
                $user .= "\n" . $history . "\n";
            }
            $user .= "\nΝέο υλικό (" . count( $items ) . " στοιχεία):\n\n";
        } else {
            $user .= "\nΥλικό της ημέρας (" . count( $items ) . " στοιχεία):\n\n";
        }
        $user .= implode( "\n\n---\n\n", $blocks );
        return [ 'system' => $system, 'user' => $user ];
    }

    private static function render_item( array $item ): string {
        $m     = $item['meta'];
        $parts = [];
        if ( '' !== $m['source'] ) {
            $parts[] = 'Πηγή: ' . $m['source'];
        }
        $pub = strtotime( (string) $m['published_at'] );
        if ( false !== $pub && $pub > 0 ) {
            $parts[] = 'Δημοσίευση: ' . ( function_exists( 'wp_date' ) ? wp_date( 'j/n/Y H:i', $pub ) : gmdate( 'j/n/Y H:i', $pub ) );
        }
        $kinds = [
            'press_release' => 'Δελτίο Τύπου (θέση του αποστολέα)',
            'social_post'   => 'Ανάρτηση λογαριασμού που παρακολουθούμε (θέση του κατόχου)',
            'manual'        => 'Υλικό που ανέβασε η σύνταξη',
        ];
        if ( isset( $kinds[ $m['kind'] ] ) ) {
            $parts[] = 'Είδος: ' . $kinds[ $m['kind'] ];
        }
        if ( '' !== $m['alignment'] && class_exists( 'PressHub_AI_News_Curator' ) ) {
            $label = PressHub_AI_News_Curator::alignment_label_el( $m['alignment'] );
            if ( '' !== $label ) {
                $parts[] = 'Τάση: ' . $label;
            }
        }
        $out = '[' . $item['ref'] . '] ' . ( '' !== $m['title'] ? $m['title'] : '(χωρίς τίτλο)' );
        if ( ! empty( $parts ) ) {
            $out .= "\n" . implode( ' | ', $parts );
        }
        if ( '' !== $m['url'] ) {
            $out .= "\nURL: " . $m['url'];
        }
        if ( '' !== $item['content'] ) {
            $out .= "\n<<<ΥΛΙΚΟ>>>\n" . $item['content'] . "\n<<<ΤΕΛΟΣ ΥΛΙΚΟΥ>>>";
        }
        return $out;
    }

    /**
     * The current stories, as the update call sees them. Kept inside the
     * Dossier prompt size setting: the most important stories go in full,
     * the rest as one line with their key, so the AI keeps those keys and
     * the prompt stops growing through the day.
     */
    private static function render_current( array $dossier ): string {
        $budget = PressHub_AI_Settings_Storage::get_dossier_prompt_chars();
        $used   = 0;
        $out    = [];
        $short  = 0;
        $total  = 0;
        $all    = self::sorted_stories( $dossier );
        foreach ( $all as $s ) {
            $head  = sprintf( '- key: %s | %s | σημασία %d/5 | %s', $s['key'], $s['title'], (int) $s['importance'], $s['status'] );
            $block = $head . "\n  Σύνοψη: " . $s['summary'];
            foreach ( (array) $s['facts'] as $fact ) {
                $block .= "\n  • " . $fact;
            }
            if ( ! empty( $s['quotes'] ) ) {
                $block .= "\n  Δηλώσεις ήδη στον φάκελο: " . count( $s['quotes'] );
            }
            $total += mb_strlen( $block, 'UTF-8' ) + 1;
            if ( $used + mb_strlen( $block, 'UTF-8' ) > $budget ) {
                $block = $head;
                ++$short;
            }
            $used += mb_strlen( $block, 'UTF-8' ) + 1;
            $out[] = $block;
        }
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            if ( $short > 0 ) {
                PressHub_AI_Knowledge_Cuts::note_material( self::ACTION, 'current stories sent in full', 'prompt_chars', $budget, $total, $used );
            } else {
                PressHub_AI_Knowledge_Cuts::forget_material( self::ACTION, 'current stories sent in full' );
            }
        }
        return implode( "\n", $out );
    }

    /**
     * One AI call with its generation record.
     *
     * @return array{response: string|WP_Error, record_id: int}
     */
    private static function call_ai( string $sys, string $user, string $date, string $mode, string $trigger, int $attempt, array $items, array $batch, $api_client ): array {
        if ( null !== self::$ai_caller ) {
            $response = call_user_func( self::$ai_caller, $sys, $user );
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::start_call( self::ACTION );
            }
            return [ 'response' => $response, 'record_id' => 0 ];
        }
        if ( null === $api_client ) {
            $api_client = new PressHub_AI_API_Client( 'daily_dossier' );
        }
        if ( method_exists( $api_client, 'set_action' ) ) {
            $api_client->set_action( self::ACTION );
        }
        // Gemini Flex (AI models → Lower-cost Gemini, "Daily dossier"): the
        // background builds and updates may wait for it; the update the brief
        // waits on stays on Standard so the brief is not held up.
        if ( property_exists( $api_client, 'allow_flex' ) ) {
            $api_client->allow_flex = 'generation' !== $trigger;
        }
        if ( class_exists( 'PressHub_AI_Token_Logger' ) && method_exists( 'PressHub_AI_Token_Logger', 'reset_last_llm_request' ) ) {
            PressHub_AI_Token_Logger::reset_last_llm_request();
        }
        $t0         = microtime( true );
        $suppressed = $api_client->suppress_provider_prompt_log;
        $api_client->suppress_provider_prompt_log = true;
        try {
            $response = $api_client->call_provider( $sys, $user, true, [], null, [
                'briefing_date' => $date,
                'mode'          => $mode,
                'trigger'       => $trigger,
                'attempt'       => $attempt,
                'items'         => count( $items ),
            ] );
        } catch ( \Throwable $e ) {
            $response = new WP_Error( 'dossier_ai_exception', $e->getMessage() );
        } finally {
            $api_client->suppress_provider_prompt_log = $suppressed;
        }
        $duration_ms = (int) round( ( microtime( true ) - $t0 ) * 1000 );

        $record_id = 0;
        if ( class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            $usage    = ( class_exists( 'PressHub_AI_Token_Logger' ) && method_exists( 'PressHub_AI_Token_Logger', 'get_last_llm_request' ) ) ? ( PressHub_AI_Token_Logger::get_last_llm_request() ?? [] ) : [];
            $injected = PressHub_AI_Generation_Recorder::apply_injected_context( $sys, [] );
            $config   = array_merge( PressHub_AI_Generation_Recorder::build_client_config( $api_client, [ 'mode' => $mode, 'trigger' => $trigger, 'attempt' => $attempt ] ), $injected[1] );
            $record_id = (int) PressHub_AI_Generation_Recorder::record( [
                'kind'          => self::RECORD_KIND,
                'briefing_date' => $date,
                'edition'       => '',
                'status'        => is_wp_error( $response ) ? 'error' : 'success',
                'error_message' => is_wp_error( $response ) ? $response->get_error_message() : '',
                'config'        => $config,
                'inputs'        => [
                    'mode'     => $mode,
                    'trigger'  => $trigger,
                    'items'    => array_map( static function ( $i ) {
                        return [ 'ref' => $i['ref'], 'title' => $i['meta']['title'], 'source' => $i['meta']['source'], 'kind' => $i['meta']['kind'], 'chars_sent' => mb_strlen( $i['content'] ), 'chars_original' => mb_strlen( $i['full'] ) ];
                    }, $items ),
                    'left_out' => (int) $batch['left_out'],
                ],
                'system_prompt' => (string) $injected[0],
                'user_prompt'   => $user,
                'response_text' => is_wp_error( $response ) ? '' : (string) $response,
                'usage'         => $usage,
                'duration_ms'   => $duration_ms,
            ] );
        }
        return [ 'response' => $response, 'record_id' => $record_id ];
    }

    /**
     * Check the AI's stories: keys, fields, sources and quotes. A quote that
     * is not word for word in the item it names is dropped; a story with no
     * known source is dropped; a story the one-event heuristic flags is kept
     * and recorded as a warning in merged_flagged.
     *
     * @param array $items This call's items (ref => content for the checks).
     * @return array{stories: array, quotes_dropped: int, stories_dropped: int, merged_flagged: array}|WP_Error
     */
    public static function parse_response( string $raw, array $items ) {
        $clean = trim( $raw );
        $clean = (string) preg_replace( '/^```(?:json)?\s*|\s*```$/u', '', $clean );
        $data  = json_decode( $clean, true );
        if ( ! is_array( $data ) ) {
            $start = strpos( $clean, '{' );
            $end   = strrpos( $clean, '}' );
            if ( false !== $start && false !== $end && $end > $start ) {
                $data = json_decode( substr( $clean, $start, $end - $start + 1 ), true );
            }
        }
        if ( ! is_array( $data ) || ! isset( $data['stories'] ) || ! is_array( $data['stories'] ) ) {
            return new WP_Error( 'dossier_invalid_json', 'the answer is not a JSON object with a "stories" list.' );
        }

        $by_ref = [];
        foreach ( $items as $item ) {
            $by_ref[ strtoupper( $item['ref'] ) ] = $item;
        }
        $stories         = [];
        $quotes_dropped  = 0;
        $stories_dropped = 0;
        $merged_flagged  = [];
        foreach ( $data['stories'] as $s ) {
            if ( ! is_array( $s ) ) {
                $stories_dropped++;
                continue;
            }
            $title = self::text( $s['title'] ?? '', 300 );
            $key   = self::sanitize_key_slug( (string) ( $s['key'] ?? '' ) );
            if ( '' === $key && '' !== $title ) {
                // A key in Greek letters (or none): a stable one from the title.
                $key = 'story-' . substr( md5( mb_strtolower( $title ) ), 0, 10 );
            }
            if ( '' === $key || '' === $title ) {
                $stories_dropped++;
                continue;
            }
            $sources = [];
            foreach ( (array) ( $s['sources'] ?? [] ) as $ref ) {
                $ref = strtoupper( trim( (string) $ref, " []\t\n" ) );
                if ( isset( $by_ref[ $ref ] ) ) {
                    $sources[ $by_ref[ $ref ]['key'] ] = true;
                }
            }
            $quotes = [];
            foreach ( (array) ( $s['quotes'] ?? [] ) as $q ) {
                if ( ! is_array( $q ) ) {
                    $quotes_dropped++;
                    continue;
                }
                $text = self::text( $q['text'] ?? '', 1200 );
                $text = trim( (string) preg_replace( '/^[\s"\'«»“”„‘’]+|[\s"\'«»“”„‘’]+$/u', '', $text ) );
                $ref  = strtoupper( trim( (string) ( $q['ref'] ?? '' ), " []\t\n" ) );
                if ( '' === $text || ! isset( $by_ref[ $ref ] ) || ! self::is_verbatim( $text, $by_ref[ $ref ]['full'] ) ) {
                    $quotes_dropped++;
                    continue;
                }
                $quotes[] = [
                    'text'    => $text,
                    'speaker' => self::text( $q['speaker'] ?? '', 160 ),
                    'role'    => self::text( $q['role'] ?? '', 160 ),
                    'item'    => $by_ref[ $ref ]['key'],
                ];
                $sources[ $by_ref[ $ref ]['key'] ] = true;
            }
            if ( empty( $sources ) ) {
                $stories_dropped++;
                $quotes_dropped += count( $quotes );
                continue;
            }
            $facts = [];
            foreach ( (array) ( $s['facts'] ?? [] ) as $f ) {
                $f = self::text( $f, 600 );
                if ( '' !== $f ) {
                    $facts[] = $f;
                }
            }
            $summary   = self::text( $s['summary'] ?? '', 1500 );
            $whats_new = self::text( $s['whats_new'] ?? '', 800 );
            // #455 slice 1 (#460): one event per story. A sentence that starts
            // with a separate-event phrase and names a new actor/body joins a
            // second event. #598 option B: the heuristic is advisory only — keep
            // the story and record a warning so no legitimate story is lost.
            if ( class_exists( 'PressHub_AI_Research_Story_Scope' ) ) {
                $joined = PressHub_AI_Research_Story_Scope::separate_event_sentence( [
                    'title'   => $title,
                    'summary' => $summary,
                    'facts'   => $facts,
                ] );
                if ( '' !== $joined ) {
                    $merged_flagged[] = [
                        'key'      => $key,
                        'sentence' => mb_substr( $joined, 0, 200, 'UTF-8' ),
                    ];
                }
            }
            $status = (string) ( $s['status'] ?? 'new' );
            $stories[] = [
                'key'        => $key,
                'title'      => $title,
                'category'   => self::text( $s['category'] ?? '', 60 ),
                'importance' => max( 1, min( 5, (int) ( $s['importance'] ?? 3 ) ) ),
                'status'     => in_array( $status, [ 'new', 'developing', 'resolved' ], true ) ? $status : 'new',
                'summary'    => $summary,
                'whats_new'  => $whats_new,
                'facts'      => $facts,
                'quotes'     => $quotes,
                'sources'    => array_keys( $sources ),
            ];
        }
        if ( empty( $stories ) && ! empty( $data['stories'] ) ) {
            return new WP_Error( 'dossier_no_valid_stories', 'no story had a key, a title and a source code from the material.' );
        }
        return [ 'stories' => $stories, 'quotes_dropped' => $quotes_dropped, 'stories_dropped' => $stories_dropped, 'merged_flagged' => $merged_flagged ];
    }

    /**
     * Whether $quote appears in $source as whole words, ignoring case,
     * spacing, the Greek final sigma and the kind of quote marks and dashes.
     */
    public static function is_verbatim( string $quote, string $source ): bool {
        $norm = static function ( string $t ): string {
            $t = strtr( $t, [ '“' => '"', '”' => '"', '„' => '"', '«' => '"', '»' => '"', '‘' => "'", '’' => "'", '–' => '-', '—' => '-', "\u{00A0}" => ' ' ] );
            $t = (string) preg_replace( '/\s+/u', ' ', $t );
            $t = trim( function_exists( 'mb_strtolower' ) ? mb_strtolower( $t, 'UTF-8' ) : strtolower( $t ) );
            return strtr( $t, [ 'ς' => 'σ' ] );
        };
        $q = $norm( $quote );
        if ( mb_strlen( $q, 'UTF-8' ) < 3 ) {
            return false;
        }
        return 1 === preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $q, '/' ) . '(?![\p{L}\p{N}])/u', $norm( $source ) );
    }

    private static function text( $value, int $max ): string {
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        $v = trim( (string) preg_replace( '/\s+/u', ' ', (string) $value ) );
        return mb_strlen( $v, 'UTF-8' ) > $max ? mb_substr( $v, 0, $max, 'UTF-8' ) : $v;
    }

    public static function sanitize_key_slug( string $key ): string {
        $key = strtolower( trim( $key ) );
        $key = (string) preg_replace( '/[^a-z0-9]+/', '-', $key );
        return substr( trim( $key, '-' ), 0, 80 );
    }

    /**
     * Merge the AI's stories into the dossier: a known key gets its new text,
     * importance and status, and keeps its earlier quotes and sources next to
     * the new ones; a new key is added.
     *
     * @return array{dossier: array, new: int, updated: int}
     */
    public static function merge( array $dossier, array $stories, array $items, string $now_iso ): array {
        $new     = 0;
        $updated = 0;
        foreach ( $stories as $s ) {
            $key = $s['key'];
            if ( isset( $dossier['stories'][ $key ] ) ) {
                $old    = $dossier['stories'][ $key ];
                $quotes = (array) ( $old['quotes'] ?? [] );
                $seen   = [];
                foreach ( $quotes as $q ) {
                    $seen[ mb_strtolower( (string) $q['text'] ) ] = true;
                }
                foreach ( $s['quotes'] as $q ) {
                    if ( ! isset( $seen[ mb_strtolower( $q['text'] ) ] ) ) {
                        $quotes[] = $q;
                        $seen[ mb_strtolower( $q['text'] ) ] = true;
                    }
                }
                $dossier['stories'][ $key ] = array_merge( $old, [
                    'title'      => $s['title'],
                    'category'   => '' !== $s['category'] ? $s['category'] : (string) ( $old['category'] ?? '' ),
                    'importance' => $s['importance'],
                    'status'     => $s['status'],
                    'summary'    => '' !== $s['summary'] ? $s['summary'] : (string) ( $old['summary'] ?? '' ),
                    'whats_new'  => '' !== $s['whats_new'] ? $s['whats_new'] : (string) ( $old['whats_new'] ?? '' ),
                    'facts'      => ! empty( $s['facts'] ) ? $s['facts'] : (array) ( $old['facts'] ?? [] ),
                    'quotes'     => $quotes,
                    'sources'    => array_values( array_unique( array_merge( (array) ( $old['sources'] ?? [] ), $s['sources'] ) ) ),
                    'updated_at' => $now_iso,
                    'revision'   => (int) ( $old['revision'] ?? 1 ) + 1,
                ] );
                $updated++;
            } else {
                $dossier['stories'][ $key ] = $s + [
                    'first_seen' => $now_iso,
                    'updated_at' => $now_iso,
                    'revision'   => 1,
                ];
                $new++;
            }
        }
        return [ 'dossier' => $dossier, 'new' => $new, 'updated' => $updated ];
    }

    // ------------------------------------------------------------------
    // Reading it: brief, podcast, shorts
    // ------------------------------------------------------------------

    /** Stories, most important first, then most recently updated. */
    public static function sorted_stories( array $dossier ): array {
        $stories = array_values( array_filter( (array) ( $dossier['stories'] ?? [] ), 'is_array' ) );
        usort( $stories, static function ( $a, $b ) {
            return ( (int) ( $b['importance'] ?? 0 ) <=> (int) ( $a['importance'] ?? 0 ) )
                ?: strcmp( (string) ( $b['updated_at'] ?? '' ), (string) ( $a['updated_at'] ?? '' ) );
        } );
        return $stories;
    }

    /** How a quote's speaker is named: name (role), and the account and platform for a post. */
    public static function speaker_line( array $quote, array $item ): string {
        $name = '' !== (string) ( $quote['speaker'] ?? '' ) ? (string) $quote['speaker'] : (string) ( $item['author'] ?? '' );
        $bits = [];
        if ( '' !== (string) ( $quote['role'] ?? '' ) ) {
            $bits[] = (string) $quote['role'];
        }
        if ( 'social_post' === ( $item['kind'] ?? '' ) ) {
            $platforms = [ 'x' => 'X', 'tiktok' => 'TikTok', 'facebook' => 'Facebook' ];
            $platform  = $platforms[ (string) ( $item['platform'] ?? '' ) ] ?? (string) ( $item['platform'] ?? '' );
            $handle    = (string) ( $item['handle'] ?? '' );
            $bits[]    = trim( 'ανάρτηση στο ' . $platform . ( '' !== $handle && 'facebook' !== ( $item['platform'] ?? '' ) ? ' (@' . $handle . ')' : '' ) );
        } elseif ( 'press_release' === ( $item['kind'] ?? '' ) ) {
            $bits[] = 'δελτίο τύπου';
        } elseif ( '' !== (string) ( $item['source'] ?? '' ) ) {
            $bits[] = 'στο ' . (string) $item['source'];
        }
        if ( '' !== (string) ( $item['alignment'] ?? '' ) && class_exists( 'PressHub_AI_News_Curator' ) ) {
            $label = PressHub_AI_News_Curator::alignment_label_el( (string) $item['alignment'] );
            if ( '' !== $label ) {
                $bits[] = 'τάση: ' . $label;
            }
        }
        return trim( $name . ( ! empty( $bits ) ? ' (' . implode( ', ', $bits ) . ')' : '' ) );
    }

    /**
     * One story as text. $links adds each source's address (the brief links
     * its sources; the podcast and the shorts need only the names).
     */
    public static function render_story( array $s, array $dossier, bool $links, bool $heading = true ): string {
        $items = (array) ( $dossier['items'] ?? [] );
        $lines = [];
        if ( $heading ) {
            $lines[] = sprintf( '### %s [σημασία %d/5%s]', (string) $s['title'], (int) $s['importance'], '' !== (string) ( $s['category'] ?? '' ) ? ', ' . $s['category'] : '' );
        } else {
            $lines[] = sprintf( 'Σημασία: %d/5%s | Κατάσταση: %s', (int) $s['importance'], '' !== (string) ( $s['category'] ?? '' ) ? ' | Κατηγορία: ' . $s['category'] : '', (string) ( $s['status'] ?? 'new' ) );
        }
        if ( '' !== (string) ( $s['summary'] ?? '' ) ) {
            $lines[] = 'Σύνοψη: ' . $s['summary'];
        }
        if ( '' !== (string) ( $s['whats_new'] ?? '' ) ) {
            $lines[] = 'Τι νέο: ' . $s['whats_new'];
        }
        if ( ! empty( $s['facts'] ) ) {
            $lines[] = 'Στοιχεία:';
            foreach ( (array) $s['facts'] as $fact ) {
                $lines[] = '- ' . $fact;
            }
        }
        if ( ! empty( $s['quotes'] ) ) {
            $lines[] = 'Δηλώσεις (αυτολεξεί):';
            foreach ( (array) $s['quotes'] as $q ) {
                $item    = (array) ( $items[ $q['item'] ?? '' ] ?? [] );
                $line    = '- «' . $q['text'] . '» — ' . self::speaker_line( $q, $item );
                if ( $links && '' !== (string) ( $item['url'] ?? '' ) ) {
                    $line .= ' — ' . $item['url'];
                }
                $lines[] = $line;
            }
        }
        $sources = [];
        foreach ( (array) ( $s['sources'] ?? [] ) as $key ) {
            $item = (array) ( $items[ $key ] ?? [] );
            if ( empty( $item ) ) {
                continue;
            }
            $name = '' !== (string) ( $item['source'] ?? '' ) ? (string) $item['source'] : (string) ( $item['title'] ?? '' );
            if ( $links ) {
                $sources[] = '- ' . trim( (string) ( $item['title'] ?? '' ) . ' — ' . $name . ( '' !== (string) ( $item['url'] ?? '' ) ? ' — ' . $item['url'] : '' ), ' —' );
            } else {
                $sources[ $name ] = $name;
            }
        }
        if ( ! empty( $sources ) ) {
            if ( $links ) {
                $lines[] = 'Πηγές:';
                $lines   = array_merge( $lines, array_values( $sources ) );
            } else {
                $lines[] = 'Πηγές: ' . implode( '; ', $sources );
            }
        }
        return implode( "\n", $lines );
    }

    /**
     * The stories as curation "articles", most important first, so the brief
     * reads the dossier through the curator's own caps, breakdown and memory.
     */
    public static function as_articles( array $dossier, int $since = 0 ): array {
        $items    = (array) ( $dossier['items'] ?? [] );
        $articles = [];
        foreach ( self::sorted_stories( $dossier ) as $s ) {
            $content = self::render_story( $s, $dossier, true, false );
            if ( $since > 0 ) {
                // Noon edition: say which stories moved since the morning brief.
                $changed  = (int) strtotime( (string) ( $s['updated_at'] ?? '' ) ) > $since;
                $content .= "\n" . ( $changed ? 'Νέο ή με νέα στοιχεία μετά την πρωινή έκδοση.' : 'Χωρίς νέα στοιχεία μετά την πρωινή έκδοση.' );
            }
            $first   = (array) ( $items[ $s['sources'][0] ?? '' ] ?? [] );
            $outlets = [];
            foreach ( (array) $s['sources'] as $key ) {
                $src = (string) ( $items[ $key ]['source'] ?? '' );
                if ( '' !== $src ) {
                    $outlets[ $src ] = $src;
                }
            }
            $articles[] = [
                'id'               => 'dossier:' . $s['key'],
                'url'              => (string) ( $first['url'] ?? '' ),
                'title'            => (string) $s['title'],
                'source'           => implode( ', ', array_slice( array_values( $outlets ), 0, 6 ) ),
                'content'          => $content,
                'published_at'     => (string) ( $s['updated_at'] ?? '' ),
                'source_type'      => 'dossier_story',
                'is_dossier_story' => true,
                'story_key'        => (string) $s['key'],
                'importance'       => (int) $s['importance'],
            ];
        }
        return $articles;
    }

    /**
     * The stories as articles, kept inside the Dossier prompt size setting
     * (most important first). A cut is recorded on the $for call.
     */
    public static function articles_within( array $dossier, string $for ): array {
        $budget = PressHub_AI_Settings_Storage::get_dossier_prompt_chars();
        $all    = self::as_articles( $dossier );
        $kept   = [];
        $used   = 0;
        $total  = 0;
        $full   = false;
        foreach ( $all as $article ) {
            $len    = mb_strlen( (string) $article['title'] . (string) $article['content'], 'UTF-8' );
            $total += $len;
            // Most important first: once one does not fit, the rest stay out.
            if ( $full || ( ! empty( $kept ) && $used + $len > $budget ) ) {
                $full = true;
                continue;
            }
            $used  += $len;
            $kept[] = $article;
        }
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            if ( count( $kept ) < count( $all ) ) {
                PressHub_AI_Knowledge_Cuts::note_material( $for, 'daily dossier stories', 'prompt_chars', $budget, $total, $used );
            } else {
                PressHub_AI_Knowledge_Cuts::forget_material( $for, 'daily dossier stories' );
            }
        }
        return $kept;
    }

    /**
     * The dossier block added to the podcast and shorts prompts. $for is the
     * action of the call it goes into ('podcast_script', 'social_tiktok_shorts'),
     * so a cut by "Dossier characters per prompt" is recorded on that call.
     */
    public static function prompt_block( array $dossier, string $use, string $for ): string {
        $stories = [];
        foreach ( self::sorted_stories( $dossier ) as $s ) {
            $stories[] = self::render_story( $s, $dossier, false );
        }
        $text  = implode( "\n\n", $stories );
        $limit = PressHub_AI_Settings_Storage::get_dossier_prompt_chars();
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            $text = PressHub_AI_Knowledge_Cuts::clip_material( $for, $text, $limit, 'daily dossier', '…' );
        } elseif ( mb_strlen( $text ) > $limit ) {
            $text = mb_substr( $text, 0, $limit ) . '…';
        }
        $updated = strtotime( (string) ( $dossier['updated_at'] ?? '' ) );
        $history = class_exists( 'PressHub_AI_Memory_Bridge' ) ? PressHub_AI_Memory_Bridge::recall_block( (string) ( $dossier['date'] ?? '' ), (array) ( $dossier['stories'] ?? [] ), $for ) : '';
        if ( '' !== $history ) {
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                $history = PressHub_AI_Knowledge_Cuts::clip_material( $for, $history, max( 2000, (int) ( $limit / 4 ) ), 'long-term memory', '…' );
            }
            $history = "\n\n" . $history;
        }
        return strtr( PressHub_AI_Prompt_Loader::load( 'dossier/consumer_block.txt' ), [
            '{date}'    => (string) ( $dossier['date'] ?? '' ),
            '{updated}' => false !== $updated && $updated > 0 ? ( function_exists( 'wp_date' ) ? wp_date( 'H:i', $updated ) : gmdate( 'H:i', $updated ) ) : '',
            '{use}'     => trim( PressHub_AI_Prompt_Loader::load( 'dossier/use_' . $use . '.txt' ) ),
            '{stories}' => $text,
        ] ) . $history;
    }

    /** The instruction added to the curation user prompt when the brief reads the dossier. */
    public static function briefing_rules(): string {
        return "\n\n" . trim( PressHub_AI_Prompt_Loader::load( 'dossier/use_briefing.txt' ) );
    }

    // ------------------------------------------------------------------
    // Briefing Hub
    // ------------------------------------------------------------------

    public static function handle_admin_refresh(): void {
        if ( ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            wp_die( esc_html__( 'Permission denied.', 'presshub-ai-editor' ) );
        }
        check_admin_referer( self::POST_REFRESH );
        $date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : self::today();
        $date = self::valid_date( $date ) ? $date : self::today();
        $ok   = self::enabled() && self::schedule( $date, 0 );
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'dossier_refresh_requested', 'dossier', 0, [ 'date' => $date, 'queued' => $ok ] );
        }
        $url = add_query_arg( [ 'page' => 'presshub-ai-briefing-hub', 'briefing_date' => $date, 'dossier_queued' => $ok ? 1 : 0 ], admin_url( 'admin.php' ) );
        if ( function_exists( 'wp_safe_redirect' ) ) {
            wp_safe_redirect( $url . '#presshub-dossier-section' );
            exit;
        }
    }

    /** The Hub's dossier panel: state, stories and an "Update now" button. */
    public static function render_hub_section( string $date ): string {
        $enabled = self::enabled();
        $dossier = self::load( $date );
        ob_start();
        ?>
        <section class="presshub-section-container presshub-dossier-section" id="presshub-dossier-section">
            <div class="presshub-section-header">
                <div class="presshub-section-title-wrap">
                    <h2>🗂️ <?php echo esc_html__( 'Daily dossier (internal, never published)', 'presshub-ai-editor' ); ?></h2>
                    <p class="description"><?php echo esc_html__( 'The day\'s stories with their facts, verbatim quotes and sources. Built after the morning harvest and updated as new harvests and posts of monitored accounts arrive. The brief, the podcast script and the shorts are written from it.', 'presshub-ai-editor' ); ?></p>
                </div>
            </div>
            <?php if ( ! $enabled ) : ?>
                <p><?php echo esc_html__( 'The daily dossier is off.', 'presshub-ai-editor' ); ?>
                <?php if ( class_exists( 'PressHub_Settings_Sections' ) ) : ?>
                    <a href="<?php echo esc_url( PressHub_Settings_Sections::url( 'daily-briefing', 'briefing-sources' ) ); ?>"><?php echo esc_html__( 'Turn it on in Daily Briefing → Sources & harvesting', 'presshub-ai-editor' ); ?></a>
                <?php endif; ?>
                </p>
            <?php else : ?>
                <?php if ( isset( $_GET['dossier_queued'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
                    <p class="notice notice-info inline"><?php echo esc_html( '1' === sanitize_key( wp_unslash( $_GET['dossier_queued'] ) ) ? __( 'Dossier update queued. Reload this page in a minute or two.', 'presshub-ai-editor' ) : __( 'The dossier update could not be queued.', 'presshub-ai-editor' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?></p>
                <?php endif; ?>
                <?php if ( null === $dossier || ( empty( $dossier['stories'] ) && empty( $dossier['history'] ) ) ) : ?>
                    <p><?php echo esc_html__( 'No dossier for this day yet. It is built after the harvest.', 'presshub-ai-editor' ); ?></p>
                    <?php $memory_line = class_exists( 'PressHub_AI_Memory_Bridge' ) ? PressHub_AI_Memory_Bridge::status_line() : ''; ?>
                    <?php if ( '' !== $memory_line ) : ?>
                        <p class="description"><?php echo esc_html( $memory_line ); ?></p>
                    <?php endif; ?>
                <?php else : ?>
                    <?php
                    $updated = strtotime( (string) $dossier['updated_at'] );
                    $quotes  = 0;
                    foreach ( (array) $dossier['stories'] as $s ) {
                        $quotes += count( (array) ( $s['quotes'] ?? [] ) );
                    }
                    ?>
                    <p>
                        <?php
                        echo esc_html( sprintf(
                            /* translators: 1: number of stories, 2: number of quotes, 3: number of pool items read, 4: number of updates, 5: time of the last update */
                            __( '%1$d stories, %2$d quotes, %3$d pool items read, %4$d updates. Last update: %5$s.', 'presshub-ai-editor' ),
                            count( (array) $dossier['stories'] ),
                            $quotes,
                            count( (array) $dossier['items'] ),
                            (int) $dossier['revision'],
                            false !== $updated && $updated > 0 ? ( function_exists( 'wp_date' ) ? wp_date( 'j/n/Y H:i', $updated ) : gmdate( 'j/n/Y H:i', $updated ) ) : '—'
                        ) );
                        ?>
                    </p>
                    <?php if ( '' !== (string) $dossier['last_error'] ) : ?>
                        <p class="notice notice-error inline"><?php echo esc_html( sprintf( /* translators: %s: error message */ __( 'The last update failed: %s', 'presshub-ai-editor' ), (string) $dossier['last_error'] ) ); ?></p>
                    <?php endif; ?>
                    <?php $memory_line = class_exists( 'PressHub_AI_Memory_Bridge' ) ? PressHub_AI_Memory_Bridge::status_line() : ''; ?>
                    <?php if ( '' !== $memory_line ) : ?>
                        <p class="description"><?php echo esc_html( $memory_line ); ?></p>
                        <?php if ( isset( $_GET['memory_backfill'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
                            <?php $bf_days = (int) $_GET['memory_backfill']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
                            <p class="notice notice-info inline"><?php echo esc_html( 0 === $bf_days ? __( 'Long-term memory already has every older day, so nothing was queued.', 'presshub-ai-editor' ) : ( $bf_days > 0 ? sprintf( /* translators: %d: number of days */ __( 'Storing %d older days in long-term memory. The worker takes one day at a time, after the day\'s own jobs.', 'presshub-ai-editor' ), $bf_days ) : __( 'Long-term memory is off, so nothing was queued.', 'presshub-ai-editor' ) ) ); ?></p>
                        <?php endif; ?>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                            <input type="hidden" name="action" value="<?php echo esc_attr( PressHub_AI_Memory_Bridge::POST_BACKFILL ); ?>" />
                            <?php wp_nonce_field( PressHub_AI_Memory_Bridge::POST_BACKFILL ); ?>
                            <button type="submit" class="button button-secondary"><?php echo esc_html__( 'Store older dossiers and digests in long-term memory', 'presshub-ai-editor' ); ?></button>
                            <span class="description"><?php echo esc_html__( 'Only days long-term memory does not have yet, or that changed since, are sent.', 'presshub-ai-editor' ); ?></span>
                        </form>
                    <?php endif; ?>
                    <?php foreach ( self::sorted_stories( $dossier ) as $s ) : ?>
                        <details class="presshub-dossier-story">
                            <summary><strong><?php echo esc_html( (string) $s['title'] ); ?></strong> · <?php echo esc_html( sprintf( /* translators: 1: importance 1-5, 2: number of quotes, 3: number of sources */ __( 'importance %1$d/5 · %2$d quotes · %3$d sources', 'presshub-ai-editor' ), (int) $s['importance'], count( (array) $s['quotes'] ), count( (array) $s['sources'] ) ) ); ?></summary>
                            <pre class="presshub-dossier-story-text"><?php echo esc_html( self::render_story( $s, $dossier, true, false ) ); ?></pre>
                        </details>
                    <?php endforeach; ?>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr( self::POST_REFRESH ); ?>" />
                    <input type="hidden" name="date" value="<?php echo esc_attr( $date ); ?>" />
                    <?php wp_nonce_field( self::POST_REFRESH ); ?>
                    <button type="submit" class="button button-secondary"><?php echo esc_html__( 'Update the dossier now', 'presshub-ai-editor' ); ?></button>
                </form>
            <?php endif; ?>
        </section>
        <?php
        return (string) ob_get_clean();
    }
}
