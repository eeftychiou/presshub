<?php
/**
 * On-demand export pull REST controller (#513, part of #512).
 *
 * Read-only endpoints that stream the #456 logs & diagnostics export for the
 * worker server, authenticated with a dedicated hashed export pull token:
 *
 *   POST /wp-json/presshub-social/v1/worker/export
 *   POST /wp-json/presshub-social/v1/worker/export/preflight
 *
 * HTTPS is required (local development excepted), requests are rate limited
 * per token, and only one export streams at a time. The token never grants a
 * WordPress login or the worker's posting secret.
 *
 * @package presshub-ai-editor
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Export_Pull_Controller {

    const REST_NAMESPACE = 'presshub-social/v1';
    const ROUTE_EXPORT    = '/worker/export';
    const ROUTE_PREFLIGHT = '/worker/export/preflight';
    const TOKEN_PREFIX    = 'ph_exp_';
    const TOKEN_OPTION    = 'presshub_social_export_pull_token';
    const RATE_PREFIX     = 'presshub_export_pull_rate_';
    const LOCK_TRANSIENT  = 'presshub_export_pull_lock';
    const LOCK_OPTION     = 'presshub_export_pull_lock';
    const LOCK_TTL        = 600;
    const RATE_WINDOW     = 3600;
    const MAX_BODY_BYTES  = 65536;

    /** Test seams (reset after tests). */
    private static $header_sink = null;
    private static $emit_override = null;

    public static function register_routes(): void {
        if ( ! function_exists( 'register_rest_route' ) ) {
            return;
        }
        register_rest_route(
            self::REST_NAMESPACE,
            self::ROUTE_EXPORT,
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'handle_export' ],
                'permission_callback' => [ __CLASS__, 'verify_request' ],
            ]
        );
        register_rest_route(
            self::REST_NAMESPACE,
            self::ROUTE_PREFLIGHT,
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'handle_preflight' ],
                'permission_callback' => [ __CLASS__, 'verify_request' ],
            ]
        );
    }

    public static function set_header_sink( ?callable $sink ): void {
        self::$header_sink = $sink;
    }

    public static function set_emit_override( ?callable $emit ): void {
        self::$emit_override = $emit;
    }

    public static function reset_test_seams(): void {
        self::$header_sink   = null;
        self::$emit_override = null;
    }

    // ------------------------------------------------------------------
    // Authentication and transport guards.
    // ------------------------------------------------------------------

    /**
     * REST permission callback: HTTPS then export pull token.
     *
     * @param WP_REST_Request|array $request Request.
     * @return bool|WP_Error
     */
    public static function verify_request( $request ) {
        $https = self::check_https();
        if ( is_wp_error( $https ) ) {
            return $https;
        }
        return self::verify_export_token( $request );
    }

    /** HTTPS required, except in the local development environment (#513). */
    public static function check_https() {
        $ssl = function_exists( 'is_ssl' ) ? (bool) is_ssl() : false;
        if ( ! $ssl && ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) ) {
            $ssl = true;
        }
        if ( $ssl ) {
            return true;
        }
        $env = function_exists( 'wp_get_environment_type' ) ? (string) wp_get_environment_type() : 'production';
        if ( 'local' === $env ) {
            return true;
        }
        return new WP_Error(
            'https_required',
            __( 'HTTPS is required for export pull requests.', 'presshub-ai-editor' ),
            [ 'status' => 403 ]
        );
    }

    /**
     * Verify the dedicated export pull token against its stored SHA-256 hash.
     * Worker secret headers are ignored; the token is only read from headers.
     *
     * @param WP_REST_Request|array $request Request.
     * @return bool|WP_Error
     */
    public static function verify_export_token( $request ) {
        $stored = class_exists( 'PressHub_Social_Settings_Storage' ) && method_exists( 'PressHub_Social_Settings_Storage', 'get_export_pull_token_hash' )
            ? PressHub_Social_Settings_Storage::get_export_pull_token_hash()
            : (string) get_option( self::TOKEN_OPTION, '' );
        if ( '' === trim( $stored ) ) {
            return new WP_Error(
                'missing_export_token',
                __( 'No export pull token is configured.', 'presshub-ai-editor' ),
                [ 'status' => 401 ]
            );
        }
        $provided = self::extract_export_token( $request );
        if ( '' === $provided || ! hash_equals( $stored, hash( 'sha256', $provided ) ) ) {
            return new WP_Error(
                'invalid_export_token',
                __( 'Invalid export pull token.', 'presshub-ai-editor' ),
                [ 'status' => 403 ]
            );
        }
        return true;
    }

    /**
     * Read the token from Authorization: Bearer or X-PressHub-Export-Token.
     * X-PressHub-Secret, query strings and the request body are never read.
     *
     * @param WP_REST_Request|array $request Request.
     * @return string
     */
    protected static function extract_export_token( $request ): string {
        $provided = '';
        if ( is_object( $request ) && method_exists( $request, 'get_header' ) ) {
            $provided = (string) ( $request->get_header( 'x-presshub-export-token' )
                ?: $request->get_header( 'x_presshub_export_token' )
                ?: '' );
            if ( '' === $provided ) {
                $auth = (string) ( $request->get_header( 'authorization' ) ?: '' );
                if ( preg_match( '/^Bearer\s+(.+)$/i', trim( $auth ), $matches ) ) {
                    $provided = trim( $matches[1] );
                }
            }
        } elseif ( is_array( $request ) ) {
            $headers = $request['headers'] ?? [];
            if ( is_array( $headers ) ) {
                foreach ( $headers as $key => $value ) {
                    $lower = strtolower( (string) $key );
                    if ( in_array( $lower, [ 'x-presshub-export-token', 'x_presshub_export_token' ], true ) ) {
                        $provided = (string) $value;
                    } elseif ( 'authorization' === $lower ) {
                        $auth = (string) $value;
                        if ( preg_match( '/^Bearer\s+(.+)$/i', trim( $auth ), $matches ) ) {
                            $provided = trim( $matches[1] );
                        }
                    }
                }
            }
        }
        if ( '' === $provided ) {
            if ( ! empty( $_SERVER['HTTP_X_PRESSHUB_EXPORT_TOKEN'] ) ) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- token compared with hash_equals(); sanitising would alter it.
                $provided = (string) wp_unslash( $_SERVER['HTTP_X_PRESSHUB_EXPORT_TOKEN'] );
            } elseif ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- token compared with hash_equals(); sanitising would alter it.
                if ( preg_match( '/^Bearer\s+(.+)$/i', trim( (string) wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) ), $matches ) ) {
                    $provided = trim( $matches[1] );
                }
            }
        }
        return trim( $provided );
    }

    // ------------------------------------------------------------------
    // Route handlers.
    // ------------------------------------------------------------------

    /**
     * POST /worker/export/preflight — validate and report counts/limits only.
     *
     * @param WP_REST_Request|array $request Request.
     * @return array|WP_Error
     */
    public static function handle_preflight( $request ) {
        $auth = self::verify_request( $request );
        if ( is_wp_error( $auth ) ) {
            return $auth;
        }
        $limited = self::enforce_rate_limit( $request );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $body = self::read_body( $request );
        if ( is_wp_error( $body ) ) {
            return self::refuse( $body->get_error_code(), $body->get_error_message(), 400 );
        }
        $req = PressHub_AI_Diagnostics_Export::parse_request( $body, true, 'pull' );
        if ( is_wp_error( $req ) ) {
            return self::refuse( $req->get_error_code(), $req->get_error_message(), 400 );
        }
        $req['export_id'] = self::generate_export_id();
        $plan = self::run_preflight( $req );
        if ( is_wp_error( $plan ) ) {
            return $plan;
        }
        if ( empty( $plan['downloadable_parts'] ) ) {
            return self::refuse( 'no_readable_parts', __( 'None of the selected parts can be read, so no export can be made.', 'presshub-ai-editor' ), 400 );
        }
        try {
            return PressHub_AI_Diagnostics_Export::preflight_summary( $req, $plan );
        } catch ( Throwable $t ) {
            return self::preflight_error( $t, $req );
        }
    }

    /**
     * Run preflight, turning an unexpected failure into a structured JSON error
     * instead of an uncaught HTTP 500 (#600).
     *
     * @param array $req Normalised request.
     * @return array|WP_Error
     */
    private static function run_preflight( array $req ) {
        try {
            return PressHub_AI_Diagnostics_Export::preflight( $req, true );
        } catch ( Throwable $t ) {
            return self::preflight_error( $t, $req );
        }
    }

    private static function preflight_error( Throwable $t, array $req ): WP_Error {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            // Both maskings stay on purpose: Logger::log() runs mask_text() on the message and mask_array() on
            // context, but for a free-text value under a non-sensitive key mask_array() only calls mask_if_secret()
            // (whole-value secrets), not mask_text(), so embedded key prefixes in the exception message need this explicit mask.
            $exception_message = class_exists( 'PressHub_AI_Secret_Masker' )
                ? PressHub_AI_Secret_Masker::mask_text( (string) $t->getMessage() )
                : '••••';
            PressHub_AI_Logger::error(
                'Export preflight failed',
                [
                    'via'               => (string) ( $req['via'] ?? 'export_pull' ),
                    'preset'            => (string) ( $req['preset'] ?? '' ),
                    'from_utc'          => (string) ( $req['from_utc'] ?? '' ),
                    'to_utc'            => (string) ( $req['to_utc'] ?? '' ),
                    'export_id'         => (string) ( $req['export_id'] ?? '' ),
                    'exception'         => get_class( $t ),
                    'exception_message' => $exception_message,
                ]
            );
        }
        return self::refuse(
            'export_preflight_failed',
            __( 'The export preflight could not be completed. Try a shorter time range or fewer parts.', 'presshub-ai-editor' ),
            500
        );
    }

    /**
     * POST /worker/export — validate, preflight and stream the export JSON.
     *
     * @param WP_REST_Request|array $request Request.
     * @return array|WP_Error
     */
    public static function handle_export( $request ) {
        $auth = self::verify_request( $request );
        if ( is_wp_error( $auth ) ) {
            return $auth;
        }
        $limited = self::enforce_rate_limit( $request );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $body = self::read_body( $request );
        if ( is_wp_error( $body ) ) {
            return self::refuse( $body->get_error_code(), $body->get_error_message(), 400 );
        }
        $req = PressHub_AI_Diagnostics_Export::parse_request( $body, true, 'pull' );
        if ( is_wp_error( $req ) ) {
            return self::refuse( $req->get_error_code(), $req->get_error_message(), 400 );
        }
        $req['export_id'] = self::generate_export_id();
        $plan = self::run_preflight( $req );
        if ( is_wp_error( $plan ) ) {
            return $plan;
        }
        if ( empty( $plan['downloadable_parts'] ) ) {
            return self::refuse( 'no_readable_parts', __( 'None of the selected parts can be read, so no export can be made.', 'presshub-ai-editor' ), 400 );
        }

        $lock = self::acquire_lock();
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        $lock_claim = is_string( $lock ) ? $lock : '';
        $override = self::$emit_override;
        if ( null === $override && 'cli' !== PHP_SAPI ) {
            if ( function_exists( 'set_time_limit' ) ) {
                @set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- guarded best-effort for long streaming exports.
            }
            while ( ob_get_level() > 0 ) {
                @ob_end_flush(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- flush existing buffers before streaming.
            }
        }
        self::send_export_headers( $req );
        $emit = null !== $override ? $override : static function ( string $chunk ): void {
            echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- streamed JSON file download.
            if ( function_exists( 'flush' ) ) {
                flush();
            }
        };
        try {
            $summary = PressHub_AI_Diagnostics_Export::stream_export( $req, $plan, $emit, true );
        } finally {
            self::release_lock( $lock_claim );
        }
        if ( null === $override && 'cli' !== PHP_SAPI ) {
            exit;
        }
        $summary['export_id'] = (string) $req['export_id'];
        return $summary;
    }

    // ------------------------------------------------------------------
    // Request body, rate limit, single-flight, headers.
    // ------------------------------------------------------------------

    /**
     * Decode the JSON object body, capped at 64 KB.
     *
     * @param WP_REST_Request|array $request Request.
     * @return array|WP_Error
     */
    private static function read_body( $request ) {
        $raw = null;
        if ( is_object( $request ) && method_exists( $request, 'get_body' ) ) {
            $raw = $request->get_body();
        }
        if ( ( null === $raw || '' === $raw ) && is_array( $request ) ) {
            if ( isset( $request['body'] ) && is_string( $request['body'] ) ) {
                $raw = $request['body'];
            } elseif ( isset( $request['json'] ) && is_array( $request['json'] ) ) {
                $raw = wp_json_encode( $request['json'] );
            }
        }
        if ( ( null === $raw || '' === $raw ) && is_object( $request ) && method_exists( $request, 'get_json_params' ) ) {
            $json = $request->get_json_params();
            if ( is_array( $json ) ) {
                $raw = wp_json_encode( $json );
            }
        }
        if ( null === $raw || '' === $raw ) {
            if ( is_array( $request ) ) {
                $candidate = $request;
                unset( $candidate['headers'] );
                $has_field = false;
                foreach ( class_exists( 'PressHub_AI_Diagnostics_Export' ) ? PressHub_AI_Diagnostics_Export::PULL_ALLOWED_KEYS : [] as $body_key ) {
                    if ( array_key_exists( $body_key, $candidate ) ) {
                        $has_field = true;
                        break;
                    }
                }
                if ( $has_field ) {
                    $raw = wp_json_encode( $candidate );
                }
            }
        }
        if ( ! is_string( $raw ) ) {
            $raw = '';
        }
        if ( strlen( $raw ) > self::MAX_BODY_BYTES ) {
            return new WP_Error( 'export_invalid_request', __( 'The export request body is larger than 64 KB.', 'presshub-ai-editor' ) );
        }
        $trimmed = trim( $raw );
        if ( '' === $trimmed || '{' !== $trimmed[0] || '}' !== substr( $trimmed, -1 ) ) {
            return new WP_Error( 'export_invalid_request', __( 'The export request body must be a JSON object.', 'presshub-ai-editor' ) );
        }
        $data = json_decode( $raw, true );
        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
            return new WP_Error( 'export_invalid_request', __( 'The export request body is not valid JSON.', 'presshub-ai-editor' ) );
        }
        return $data;
    }

    /**
     * Always-on fixed-window rate limit per token, counting preflight and export.
     *
     * @param WP_REST_Request|array $request Request.
     * @return bool|WP_Error
     */
    private static function enforce_rate_limit( $request ) {
        if ( ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) ) {
            return true;
        }
        $provided = self::extract_export_token( $request );
        $limit    = class_exists( 'PressHub_AI_Settings_Storage' ) && method_exists( 'PressHub_AI_Settings_Storage', 'get_export_pull_rate_limit_per_hour' )
            ? PressHub_AI_Settings_Storage::get_export_pull_rate_limit_per_hour()
            : 20;
        $key      = self::RATE_PREFIX . substr( hash( 'sha256', $provided ), 0, 16 );
        $now      = time();
        $state    = get_transient( $key );
        if ( ! is_array( $state ) || ! isset( $state['start'], $state['count'] ) || ( $now - (int) $state['start'] ) >= self::RATE_WINDOW ) {
            $state = [ 'start' => $now, 'count' => 0 ];
        }
        $state['count'] = (int) $state['count'] + 1;
        $remaining      = max( 1, self::RATE_WINDOW - ( $now - (int) $state['start'] ) );
        set_transient( $key, $state, $remaining );
        if ( $state['count'] > $limit ) {
            self::emit_header( 'Retry-After: ' . $remaining );
            return self::refuse(
                'export_rate_limited',
                __( 'Too many export pull requests in this hour. Try again later.', 'presshub-ai-editor' ),
                429,
                [ 'retry_after' => $remaining ]
            );
        }
        return true;
    }

    private static function has_db_options_table(): bool {
        global $wpdb;
        return isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_var' );
    }

    /**
     * Parse a stored lock value: "[expires_unix_ts]|[owner_token]" or a bare
     * numeric timestamp from an older/seeded lock.
     *
     * @return array{0:int,1:string} [expires timestamp, owner token]
     */
    private static function parse_lock_claim( $value ): array {
        if ( is_string( $value ) && false !== strpos( $value, '|' ) ) {
            $parts = explode( '|', $value, 2 );
            return [ (int) $parts[0], (string) $parts[1] ];
        }
        if ( is_numeric( $value ) ) {
            return [ (int) $value, '' ];
        }
        return [ 0, '' ];
    }

    /** One export at a time, claimed atomically with an owner token, bounded TTL, released conditionally. */
    private static function acquire_lock() {
        $now   = time();
        $claim = $now . '|' . ( function_exists( 'random_bytes' ) ? bin2hex( random_bytes( 8 ) ) : strtolower( (string) wp_generate_password( 16, false ) ) );
        // Support a lock seeded through the transient API (older callers/tests); our claims are options.
        if ( function_exists( 'get_transient' ) ) {
            $seeded = get_transient( self::LOCK_TRANSIENT );
            if ( false !== $seeded ) {
                [ $seed_expires, $seed_owner ] = self::parse_lock_claim( $seeded );
                $expires = $seed_expires > 0 ? $seed_expires : $now + self::LOCK_TTL;
                $retry   = max( 1, min( self::LOCK_TTL, $expires - $now ) );
                self::emit_header( 'Retry-After: ' . $retry );
                return self::refuse( 'export_in_progress', __( 'Another export is already running. Try again shortly.', 'presshub-ai-editor' ), 429, [ 'retry_after' => $retry ] );
            }
        }
        $acquired = false;
        $retry    = self::LOCK_TTL;
        if ( self::has_db_options_table() ) {
            global $wpdb;
            // add_option() upserts on some WordPress versions; INSERT IGNORE is the one atomic claim.
            $inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no')", self::LOCK_OPTION, $claim ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( 1 === (int) $inserted ) {
                $acquired = true;
            } else {
                $held_raw = (string) $wpdb->get_var( $wpdb->prepare( "SELECT `option_value` FROM `{$wpdb->options}` WHERE `option_name` = %s", self::LOCK_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                [ $held_ts, $held_owner ] = self::parse_lock_claim( $held_raw );
                if ( $held_ts > 0 && ( $now - $held_ts ) < self::LOCK_TTL ) {
                    $retry = max( 1, self::LOCK_TTL - ( $now - $held_ts ) );
                } else {
                    // Stale lock: take it over only if nobody else changed it first.
                    $taken = $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET `option_value` = %s WHERE `option_name` = %s AND `option_value` = %s", $claim, self::LOCK_OPTION, $held_raw ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                    if ( 1 === (int) $taken ) {
                        $acquired = true;
                    }
                }
            }
        } else {
            // Fallback when the options table object is unavailable (unit-test stubs): add_option is
            // the atomic first-writer claim where WordPress provides it.
            $held_raw = (string) get_option( self::LOCK_OPTION, '' );
            [ $held_ts, $held_owner ] = self::parse_lock_claim( $held_raw );
            if ( $held_ts > 0 && ( $now - $held_ts ) < self::LOCK_TTL ) {
                $retry = max( 1, self::LOCK_TTL - ( $now - $held_ts ) );
            } elseif ( function_exists( 'add_option' ) ) {
                if ( add_option( self::LOCK_OPTION, $claim, '', false ) ) {
                    $acquired = true;
                } else {
                    if ( $held_ts > 0 && (string) get_option( self::LOCK_OPTION, '' ) === $held_raw ) {
                        delete_option( self::LOCK_OPTION );
                    }
                    if ( add_option( self::LOCK_OPTION, $claim, '', false ) ) {
                        $acquired = true;
                    } else {
                        $retry = self::LOCK_TTL;
                    }
                }
            } else {
                // Minimal stub environments without add_option(): the DB path above is used on WordPress.
                update_option( self::LOCK_OPTION, $claim, false );
                $acquired = true;
            }
        }
        if ( ! $acquired ) {
            self::emit_header( 'Retry-After: ' . $retry );
            return self::refuse( 'export_in_progress', __( 'Another export is already running. Try again shortly.', 'presshub-ai-editor' ), 429, [ 'retry_after' => $retry ] );
        }
        if ( function_exists( 'set_transient' ) ) {
            set_transient( self::LOCK_TRANSIENT, $claim, self::LOCK_TTL );
        }
        return $claim;
    }

    /** Delete the lock only when this export still owns it (option and transient). */
    private static function release_lock( string $claim ): void {
        if ( '' === $claim ) {
            return;
        }
        if ( self::has_db_options_table() ) {
            global $wpdb;
            $wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE `option_name` = %s AND `option_value` = %s", self::LOCK_OPTION, $claim ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( function_exists( 'wp_cache_delete' ) ) {
                wp_cache_delete( self::LOCK_OPTION, 'options' );
            }
        } elseif ( (string) get_option( self::LOCK_OPTION, '' ) === $claim ) {
            delete_option( self::LOCK_OPTION );
        }
        if ( function_exists( 'get_transient' ) && function_exists( 'delete_transient' ) && get_transient( self::LOCK_TRANSIENT ) === $claim ) {
            delete_transient( self::LOCK_TRANSIENT );
        }
    }

    private static function send_export_headers( array $req ): void {
        $filename = class_exists( 'PressHub_AI_Diagnostics_Export' ) ? PressHub_AI_Diagnostics_Export::filename_for( $req ) : 'presshub-export.json';
        self::emit_header( 'Content-Type: application/json; charset=utf-8' );
        self::emit_header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
        self::emit_header( 'X-PressHub-Export-Id: ' . (string) $req['export_id'] );
        self::emit_header( 'X-Content-Type-Options: nosniff' );
        self::emit_header( 'Cache-Control: no-store, no-cache, must-revalidate' );
    }

    private static function emit_header( string $line ): void {
        if ( is_callable( self::$header_sink ) ) {
            call_user_func( self::$header_sink, $line );
            return;
        }
        if ( function_exists( 'header' ) && ( ! function_exists( 'headers_sent' ) || ! headers_sent() ) ) {
            header( $line );
        }
    }

    private static function generate_export_id(): string {
        return PressHub_AI_Diagnostics_Export::new_export_id();
    }

    /**
     * Audited refusal: logs_export_refused with reason_code only; never content
     * or a token. Returns a WP_Error with its HTTP status.
     *
     * @param string $code    Error code / reason code.
     * @param string $message Message.
     * @param int    $status  HTTP status.
     * @param array  $data    Extra error data (e.g. retry_after).
     * @return WP_Error
     */
    private static function refuse( string $code, string $message, int $status = 400, array $data = [] ): WP_Error {
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log(
                'logs_export_refused',
                'logs',
                '',
                [ 'reason_code' => sanitize_key( $code ) ]
            );
        }
        $data['status'] = $status;
        return new WP_Error( $code, $message, $data );
    }

}
