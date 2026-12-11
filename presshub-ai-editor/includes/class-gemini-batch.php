<?php
/**
 * PressHub_AI_Gemini_Batch — Gemini Batch API calls (2.112.0).
 *
 * Batch mode answers generateContent requests asynchronously at half the
 * Standard price, for text, image and speech models alike (Flex covers text
 * only). On presshub.cy the Batch speed test (2.107.0) measured about two
 * minutes per job.
 *
 * run_sync() sends one request as a one-request batch job and checks it until
 * it ends or the Batch wait (AI models → Lower-cost Gemini) runs out; a job
 * still waiting then is cancelled, so the caller sends the call again on
 * Standard and nothing fails because of Batch. The answer is returned as the
 * GenerateContentResponse the Standard call would have returned, so callers
 * parse it with the code they already have.
 *
 * Response shapes: the docs show both an Operation (metadata.state,
 * response.inlinedResponses) and a bare batch (state, dest.inlinedResponses);
 * both are read.
 *
 * @package presshub-ai-editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Gemini_Batch {

    const API_BASE = 'https://generativelanguage.googleapis.com/v1beta/';
    const TERMINAL = [ 'JOB_STATE_SUCCEEDED', 'JOB_STATE_FAILED', 'JOB_STATE_CANCELLED', 'JOB_STATE_EXPIRED' ];

    /** Seconds between checks: every POLL_FAST seconds for the first POLL_FAST_FOR seconds, then every POLL_SLOW. */
    const POLL_FAST     = 10;
    const POLL_FAST_FOR = 180;
    const POLL_SLOW     = 20;

    /** @var callable|null Test seam: fn( int $seconds ): void. */
    private static $sleeper = null;
    /** @var callable|null Test seam: fn(): float (seconds). */
    private static $clock = null;

    public static function set_sleeper( ?callable $sleeper ): void {
        self::$sleeper = $sleeper;
    }

    public static function set_clock( ?callable $clock ): void {
        self::$clock = $clock;
    }

    private static function now(): float {
        return null !== self::$clock ? (float) call_user_func( self::$clock ) : microtime( true );
    }

    private static function sleep( int $seconds ): void {
        if ( null !== self::$sleeper ) {
            call_user_func( self::$sleeper, $seconds );
            return;
        }
        sleep( max( 1, $seconds ) );
    }

    /**
     * Send a batch job.
     *
     * @param array<string,array> $requests key => GenerateContentRequest body.
     * @return string|WP_Error The job name (batches/…).
     */
    public static function submit( string $model, string $key, array $requests, string $display_name ) {
        $list = [];
        foreach ( $requests as $k => $request ) {
            $list[] = [ 'request' => $request, 'metadata' => [ 'key' => (string) $k ] ];
        }
        $body     = [
            'batch' => [
                'display_name' => substr( $display_name, 0, 120 ),
                'input_config' => [ 'requests' => [ 'requests' => $list ] ],
            ],
        ];
        $response = wp_remote_post( self::API_BASE . 'models/' . rawurlencode( $model ) . ':batchGenerateContent', [
            'headers' => [ 'Content-Type' => 'application/json', 'x-goog-api-key' => $key ],
            'body'    => wp_json_encode( $body ),
            'timeout' => 60,
        ] );
        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        $name = is_array( $json ) ? (string) ( $json['name'] ?? ( $json['metadata']['name'] ?? '' ) ) : '';
        if ( 200 !== $code || '' === $name ) {
            $msg = is_array( $json ) ? (string) ( $json['error']['message'] ?? '' ) : '';
            return new WP_Error( 'gemini_batch_submit', '' !== $msg ? sprintf( 'HTTP %d: %s', $code, substr( $msg, 0, 200 ) ) : sprintf( 'HTTP %d', $code ) );
        }
        return $name;
    }

    /** @return array|WP_Error The job as Google returns it. */
    public static function get( string $name, string $key ) {
        $response = wp_remote_get( self::API_BASE . $name, [
            'headers' => [ 'x-goog-api-key' => $key ],
            'timeout' => 60,
        ] );
        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( 200 !== $code || ! is_array( $json ) ) {
            $msg = is_array( $json ) ? (string) ( $json['error']['message'] ?? '' ) : '';
            return new WP_Error( 'gemini_batch_get', sprintf( 'HTTP %d%s', $code, '' !== $msg ? ': ' . substr( $msg, 0, 200 ) : '' ) );
        }
        return $json;
    }

    /** Cancel a job (best effort; a job that already ended is left as it is). */
    public static function cancel( string $name, string $key ): void {
        wp_remote_post( self::API_BASE . $name . ':cancel', [
            'headers' => [ 'Content-Type' => 'application/json', 'x-goog-api-key' => $key ],
            'body'    => '{}',
            'timeout' => 30,
        ] );
    }

    /** The job state wherever Google puts it (operation metadata or the batch itself). */
    public static function state_of( array $json ): string {
        foreach ( [ $json['metadata']['state'] ?? null, $json['state'] ?? null, $json['metadata']['batchState'] ?? null ] as $s ) {
            if ( is_string( $s ) && '' !== $s ) {
                $s = strtoupper( $s );
                return 0 === strpos( $s, 'JOB_STATE_' ) ? $s : ( 0 === strpos( $s, 'BATCH_STATE_' ) ? 'JOB_STATE_' . substr( $s, 12 ) : $s );
            }
        }
        if ( ! empty( $json['done'] ) ) {
            return empty( $json['error'] ) ? 'JOB_STATE_SUCCEEDED' : 'JOB_STATE_FAILED';
        }
        return '';
    }

    /**
     * The inline answers of a finished job, in either shape the docs show.
     *
     * @return array<int,array> Each { response?: GenerateContentResponse, error?: Status, metadata?: { key } }.
     */
    public static function inline_responses( array $json ): array {
        foreach ( [ $json['response'] ?? null, $json['dest'] ?? null, $json['metadata']['output'] ?? null ] as $holder ) {
            if ( ! is_array( $holder ) ) {
                continue;
            }
            $list = $holder['inlinedResponses'] ?? ( $holder['inlined_responses'] ?? null );
            if ( is_array( $list ) && isset( $list['inlinedResponses'] ) ) {
                $list = $list['inlinedResponses'];
            }
            if ( is_array( $list ) && isset( $list[0] ) && is_array( $list[0] ) ) {
                return array_values( $list );
            }
        }
        return [];
    }

    /** The first inline answer of a finished job, or null. */
    public static function first_response( array $json ): ?array {
        $list = self::inline_responses( $json );
        return $list[0] ?? null;
    }

    /**
     * Send one request as a batch job and wait for it.
     *
     * @param array $info Filled with: name, state, seconds, reason (why not served), kind
     *                    (submit | timeout | failed | error: not served; '' when served).
     * @return array|null The GenerateContentResponse, or null when Batch did not serve it
     *                    (the caller then sends the call on Standard).
     */
    public static function run_sync( string $model, string $key, array $request, int $wait, string $label, array &$info = [] ): ?array {
        $info    = [ 'name' => '', 'state' => '', 'seconds' => 0, 'reason' => '', 'kind' => '' ];
        $started = self::now();
        $name    = self::submit( $model, $key, [ 'r' => $request ], 'presshub-' . $label );
        if ( is_wp_error( $name ) ) {
            $info['kind']   = 'submit';
            $info['reason'] = $name->get_error_message();
            return null;
        }
        $info['name'] = $name;
        $deadline     = $started + max( 1, $wait );
        $job          = null;
        while ( true ) {
            $elapsed = self::now() - $started;
            $step    = $elapsed < self::POLL_FAST_FOR ? self::POLL_FAST : self::POLL_SLOW;
            if ( self::now() + $step > $deadline ) {
                $step = (int) max( 1, floor( $deadline - self::now() ) );
            }
            if ( self::now() >= $deadline ) {
                break;
            }
            self::sleep( $step );
            $got = self::get( $name, $key );
            if ( is_wp_error( $got ) ) {
                continue; // A failed check is tried again until the wait runs out.
            }
            $state         = self::state_of( $got );
            $info['state'] = $state;
            if ( in_array( $state, self::TERMINAL, true ) ) {
                $job = $got;
                break;
            }
        }
        $info['seconds'] = (int) round( self::now() - $started );
        if ( null === $job ) {
            self::cancel( $name, $key );
            $info['kind']   = 'timeout';
            $info['reason'] = sprintf( 'no answer within %d s; job cancelled', $wait );
            return null;
        }
        if ( 'JOB_STATE_SUCCEEDED' !== $info['state'] ) {
            $info['kind']   = 'failed';
            $info['reason'] = (string) ( $job['error']['message'] ?? $info['state'] );
            return null;
        }
        $answer = self::first_response( $job );
        if ( null === $answer || ! empty( $answer['error'] ) || ! is_array( $answer['response'] ?? null ) ) {
            $info['kind']   = 'error';
            $info['reason'] = (string) ( $answer['error']['message'] ?? 'the job ended without an answer' );
            return null;
        }
        return $answer['response'];
    }

    /** A WP HTTP response array holding $body, for callers that parse a Standard response. */
    public static function as_http_response( array $body ): array {
        return [
            'headers'  => [],
            'body'     => (string) wp_json_encode( $body ),
            'response' => [ 'code' => 200, 'message' => 'OK' ],
            'cookies'  => [],
        ];
    }
}
