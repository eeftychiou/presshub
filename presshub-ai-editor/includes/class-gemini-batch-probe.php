<?php
/**
 * PressHub_AI_Gemini_Batch_Probe — times Gemini Batch mode (2.107.0).
 *
 * Flex covers Gemini text models only. Images and speech, more than half of
 * the AI bill, are half price only through Google's Batch API, which answers
 * asynchronously "within 24 hours". Before the shorts, post images and their
 * voices move to Batch, this probe measures how long Google really takes on
 * presshub.cy's own models.
 *
 * "Run a Batch speed test" (AI models → Lower-cost Gemini) sends three batch
 * jobs, one request each, to the models PressHub uses: a short Greek text
 * (Briefing curator model), one 9:16 image (Image generation model) and one
 * voice line (Speech model). A WP-Cron check reads each job until it ends and
 * keeps Google's own create and end times, so the turnaround does not depend
 * on how often WP-Cron runs. Results are listed under the button; each answer
 * is logged on Usage & logs (action batch_probe, service tier batch, half
 * price) and stored as a generation record. Images and audio are not saved.
 *
 * Nothing else uses Batch yet: this class only measures.
 *
 * Storage: option OPTION (not autoloaded), the last MAX_RUNS runs.
 *
 * @package presshub-ai-editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Gemini_Batch_Probe {

    const OPTION       = 'presshub_ai_batch_probe_runs';
    const ADMIN_ACTION = 'presshub_ai_batch_probe';
    const CRON_HOOK    = 'presshub_ai_batch_probe_poll';
    const ACTION       = 'batch_probe';
    const API_BASE     = 'https://generativelanguage.googleapis.com/v1beta/';
    const MAX_RUNS     = 20;
    /** Google expires a batch after 48 hours; stop checking a little later. */
    const GIVE_UP_AFTER = 49 * 3600;
    const KINDS         = [ 'text', 'image', 'speech' ];
    const TERMINAL      = [ 'JOB_STATE_SUCCEEDED', 'JOB_STATE_FAILED', 'JOB_STATE_CANCELLED', 'JOB_STATE_EXPIRED' ];

    const TEXT_PROMPT   = 'Γράψε τρεις σύντομες προτάσεις για έναν πρωινό περίπατο στη Λευκωσία.';
    const IMAGE_PROMPT  = 'Editorial photograph of the Venetian walls of Nicosia at sunrise, warm light, no people, no text.';
    const SPEECH_TEXT   = 'Καλημέρα από το PressHub. Αυτή είναι μια σύντομη δοκιμή φωνής.';

    /** @var int|null Test seam for the clock. */
    private static $now = null;

    public static function set_now( ?int $now ): void {
        self::$now = $now;
    }

    private static function now(): int {
        return self::$now ?? time();
    }

    public static function register_hooks(): void {
        if ( ! function_exists( 'add_action' ) ) {
            return;
        }
        add_action( 'admin_post_' . self::ADMIN_ACTION, [ __CLASS__, 'handle_admin_start' ] );
        add_action( self::CRON_HOOK, [ __CLASS__, 'poll' ], 10, 1 );
    }

    // ------------------------------------------------------------------
    // Runs
    // ------------------------------------------------------------------

    /** @return array<int,array> Runs, newest first. */
    public static function runs(): array {
        $runs = get_option( self::OPTION, [] );
        return is_array( $runs ) ? array_values( $runs ) : [];
    }

    private static function save_runs( array $runs ): void {
        $runs = array_slice( array_values( $runs ), 0, self::MAX_RUNS );
        update_option( self::OPTION, $runs, false );
    }

    private static function find_run( string $id ): ?array {
        foreach ( self::runs() as $run ) {
            if ( ( $run['id'] ?? '' ) === $id ) {
                return $run;
            }
        }
        return null;
    }

    private static function put_run( array $run ): void {
        $runs = self::runs();
        foreach ( $runs as $i => $r ) {
            if ( ( $r['id'] ?? '' ) === $run['id'] ) {
                $runs[ $i ] = $run;
                self::save_runs( $runs );
                return;
            }
        }
        array_unshift( $runs, $run );
        self::save_runs( $runs );
    }

    /**
     * The API key of the provider a task actually uses (2.107.1), falling back
     * to the first Gemini key in Connections.
     */
    private static function client_key( PressHub_AI_API_Client $client ): string {
        $cfg = $client->get_provider_config();
        $key = is_array( $cfg ) ? (string) ( $cfg['api_key'] ?? '' ) : '';
        return '' !== $key ? $key : (string) PressHub_AI_API_Client::lookup_provider_key_by_type( 'gemini' );
    }

    /**
     * The three requests of a run: kind => [ model, key, request body ] or a
     * reason the kind is skipped (string).
     *
     * @return array<string,array|string>
     */
    public static function build_requests(): array {
        $out = [];

        // Text: the Briefing curator's model.
        $text_client = new PressHub_AI_API_Client( 'briefing_text' );
        if ( 'gemini' !== $text_client->get_provider() ) {
            $out['text'] = __( 'The Briefing curator model is not a Gemini model.', 'presshub-ai-editor' );
        } else {
            $out['text'] = [
                'model'   => self::model_id( $text_client->get_model() ),
                'key'     => self::client_key( $text_client ),
                'prompt'  => self::TEXT_PROMPT,
                'request' => [
                    'contents' => [ [ 'role' => 'user', 'parts' => [ [ 'text' => self::TEXT_PROMPT ] ] ] ],
                ],
            ];
        }

        // Image: the Image generation model, as the shorts ask for it (9:16, 1K).
        $image_client = new PressHub_AI_API_Client( 'image_generation' );
        if ( 'gemini' !== $image_client->get_provider() ) {
            $out['image'] = __( 'The Image generation model is not a Gemini model.', 'presshub-ai-editor' );
        } else {
            $model        = self::model_id( $image_client->get_model() );
            $out['image'] = [
                'model'   => '' !== $model ? $model : 'gemini-3.1-flash-image',
                'key'     => self::client_key( $image_client ),
                'prompt'  => self::IMAGE_PROMPT,
                'request' => [
                    'contents'         => [ [ 'role' => 'user', 'parts' => [ [ 'text' => self::IMAGE_PROMPT ] ] ] ],
                    'generationConfig' => [
                        'responseModalities' => [ 'IMAGE' ],
                        'imageConfig'        => [ 'aspectRatio' => '9:16', 'imageSize' => '1K' ],
                    ],
                ],
            ];
        }

        // Speech: the Speech model with the first presenter's voice, built like a podcast turn.
        // 2.107.1: resolved like the podcast's own voice: the Speech model setting, or
        // else the default model of the Speech provider (the setting is often empty).
        $tts_client = new PressHub_AI_API_Client( 'tts' );
        $tts_model  = self::model_id( $tts_client->get_model() );
        if ( '' === $tts_model ) {
            $out['speech'] = __( 'No Speech model is chosen.', 'presshub-ai-editor' );
        } elseif ( 0 !== strpos( strtolower( $tts_model ), 'gemini' ) ) {
            $out['speech'] = __( 'The Speech model is not a Gemini model.', 'presshub-ai-editor' );
        } else {
            $out['speech'] = [
                'model'   => $tts_model,
                'key'     => $tts_client->resolve_gemini_api_key(),
                'prompt'  => self::SPEECH_TEXT,
                'request' => PressHub_AI_API_Client::build_gemini_tts_request_body(
                    self::SPEECH_TEXT,
                    PressHub_AI_Settings_Storage::get_voice_presenter_1(),
                    false,
                    [],
                    PressHub_AI_Settings_Storage::get_briefing_tts_style(),
                    1.0,
                    0.0,
                    PressHub_AI_Settings_Storage::get_briefing_tts_payload_mode(),
                    PressHub_AI_Settings_Storage::get_briefing_tts_system_instruction()
                ),
            ];
        }

        foreach ( $out as $kind => $req ) {
            if ( is_array( $req ) && '' === (string) $req['key'] ) {
                $out[ $kind ] = __( 'No Gemini API key in Connections.', 'presshub-ai-editor' );
            }
        }
        return $out;
    }

    private static function model_id( string $model ): string {
        return (string) preg_replace( '#^models/#', '', trim( $model ) );
    }

    /**
     * Start a run: one batch job per kind. Returns the run.
     */
    public static function start(): array {
        $now = self::now();
        $run = [
            'id'         => 'run-' . $now . '-' . substr( md5( (string) wp_rand() . microtime() ), 0, 6 ),
            'started_at' => $now,
            'jobs'       => [],
        ];
        foreach ( self::build_requests() as $kind => $req ) {
            if ( ! is_array( $req ) ) {
                $run['jobs'][ $kind ] = [ 'state' => 'SKIPPED', 'error' => (string) $req ];
                continue;
            }
            $run['jobs'][ $kind ] = self::submit( $kind, $req, $run['id'] );
        }
        self::put_run( $run );
        if ( self::has_open_jobs( $run ) ) {
            self::schedule( $run['id'], 60 );
        }
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'batch_probe_started', 'settings', 0, [ 'run' => $run['id'] ] );
        }
        return $run;
    }

    private static function submit( string $kind, array $req, string $run_id ): array {
        $job  = [
            'model'        => $req['model'],
            'prompt'       => $req['prompt'],
            'submitted_at' => self::now(),
            'state'        => 'SUBMIT_FAILED',
        ];
        $body = [
            'batch' => [
                'display_name' => 'presshub-probe-' . $kind . '-' . $run_id,
                'input_config' => [
                    'requests' => [
                        'requests' => [
                            [ 'request' => $req['request'], 'metadata' => [ 'key' => $kind ] ],
                        ],
                    ],
                ],
            ],
        ];
        $response = wp_remote_post( self::API_BASE . 'models/' . rawurlencode( $req['model'] ) . ':batchGenerateContent', [
            'headers' => [ 'Content-Type' => 'application/json', 'x-goog-api-key' => $req['key'] ],
            'body'    => wp_json_encode( $body ),
            'timeout' => 60,
        ] );
        if ( is_wp_error( $response ) ) {
            $job['error'] = $response->get_error_message();
            return $job;
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        $name = is_array( $json ) ? (string) ( $json['name'] ?? ( $json['metadata']['name'] ?? '' ) ) : '';
        if ( 200 !== $code || '' === $name ) {
            $job['error'] = (string) ( $json['error']['message'] ?? sprintf( 'HTTP %d', $code ) );
            return $job;
        }
        $job['name']  = $name;
        $job['state'] = (string) ( self::state_of( $json ) ?: 'JOB_STATE_PENDING' );
        return $job;
    }

    public static function schedule( string $run_id, int $delay ): void {
        if ( ! function_exists( 'wp_schedule_single_event' ) ) {
            return;
        }
        if ( function_exists( 'wp_next_scheduled' ) && false !== wp_next_scheduled( self::CRON_HOOK, [ $run_id ] ) ) {
            return;
        }
        wp_schedule_single_event( self::now() + max( 0, $delay ), self::CRON_HOOK, [ $run_id ] );
    }

    private static function has_open_jobs( array $run ): bool {
        foreach ( (array) ( $run['jobs'] ?? [] ) as $job ) {
            if ( ! empty( $job['name'] ) && ! in_array( (string) ( $job['state'] ?? '' ), self::TERMINAL, true ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * WP-Cron: read each open job of a run once, then check again later
     * (every minute for the first hour, every 5 minutes up to 6 hours, then
     * every 15 minutes) until every job has ended or Google has expired it.
     */
    public static function poll( $run_id = '' ): void {
        $run = self::find_run( (string) $run_id );
        if ( null === $run ) {
            return;
        }
        $requests = null;
        foreach ( $run['jobs'] as $kind => $job ) {
            if ( empty( $job['name'] ) || in_array( (string) ( $job['state'] ?? '' ), self::TERMINAL, true ) ) {
                continue;
            }
            $requests = $requests ?? self::build_requests();
            $key      = is_array( $requests[ $kind ] ?? null ) ? (string) $requests[ $kind ]['key'] : PressHub_AI_API_Client::lookup_provider_key_by_type( 'gemini' );
            $run['jobs'][ $kind ] = self::check_job( (string) $kind, $job, $key );
        }
        $age = self::now() - (int) $run['started_at'];
        if ( self::has_open_jobs( $run ) && $age >= self::GIVE_UP_AFTER ) {
            foreach ( $run['jobs'] as $kind => $job ) {
                if ( ! empty( $job['name'] ) && ! in_array( (string) ( $job['state'] ?? '' ), self::TERMINAL, true ) ) {
                    $run['jobs'][ $kind ]['state'] = 'JOB_STATE_EXPIRED';
                    $run['jobs'][ $kind ]['error'] = __( 'Still not finished after 49 hours; no longer checked.', 'presshub-ai-editor' );
                }
            }
        }
        self::put_run( $run );
        if ( self::has_open_jobs( $run ) ) {
            self::schedule( $run['id'], self::next_delay( $age ) );
        }
    }

    public static function next_delay( int $age ): int {
        if ( $age < 3600 ) {
            return 60;
        }
        return $age < 6 * 3600 ? 300 : 900;
    }

    private static function check_job( string $kind, array $job, string $key ): array {
        $response = wp_remote_get( self::API_BASE . $job['name'], [
            'headers' => [ 'x-goog-api-key' => $key ],
            'timeout' => 60,
        ] );
        $job['checked_at'] = self::now();
        if ( is_wp_error( $response ) ) {
            $job['last_error'] = $response->get_error_message();
            return $job;
        }
        $json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! is_array( $json ) ) {
            $job['last_error'] = (string) ( $json['error']['message'] ?? sprintf( 'HTTP %d', (int) wp_remote_retrieve_response_code( $response ) ) );
            return $job;
        }
        unset( $job['last_error'] );
        $state = self::state_of( $json );
        if ( '' === $state ) {
            $state = ! empty( $json['done'] ) ? ( empty( $json['error'] ) ? 'JOB_STATE_SUCCEEDED' : 'JOB_STATE_FAILED' ) : (string) ( $job['state'] ?? 'JOB_STATE_PENDING' );
        }
        $job['state'] = $state;
        if ( ! in_array( $state, self::TERMINAL, true ) ) {
            return $job;
        }

        // Google's own times when it gives them, else when this check saw the end.
        $meta              = is_array( $json['metadata'] ?? null ) ? $json['metadata'] : $json;
        $created           = self::parse_time( $meta['createTime'] ?? ( $meta['create_time'] ?? '' ) );
        $ended             = self::parse_time( $meta['endTime'] ?? ( $meta['end_time'] ?? ( $meta['updateTime'] ?? '' ) ) );
        $job['created_at'] = $created ?: (int) $job['submitted_at'];
        $job['ended_at']   = $ended ?: self::now();
        $job['exact']      = $ended > 0 && $created > 0;
        $job['seconds']    = max( 0, (int) $job['ended_at'] - (int) $job['created_at'] );

        if ( 'JOB_STATE_SUCCEEDED' !== $state ) {
            $job['error'] = (string) ( $json['error']['message'] ?? $state );
            self::log_result( $kind, $job, [], $job['error'] );
            return $job;
        }
        $answer = self::first_response( $json );
        if ( null === $answer || ! empty( $answer['error'] ) ) {
            $job['error'] = (string) ( $answer['error']['message'] ?? __( 'The batch ended without an answer.', 'presshub-ai-editor' ) );
            self::log_result( $kind, $job, [], $job['error'] );
            return $job;
        }
        $resp           = is_array( $answer['response'] ?? null ) ? $answer['response'] : $answer;
        $job['output']  = self::describe_output( $resp );
        $job['usage']   = self::usage( $resp );
        if ( '' === $job['output'] ) {
            $job['error'] = __( 'The answer had no text, image or audio.', 'presshub-ai-editor' );
        }
        self::log_result( $kind, $job, $resp, (string) ( $job['error'] ?? '' ) );
        return $job;
    }

    /** The job state wherever Google puts it (operation metadata or the batch itself). */
    public static function state_of( array $json ): string {
        foreach ( [ $json['metadata']['state'] ?? null, $json['state'] ?? null, $json['metadata']['batchState'] ?? null ] as $s ) {
            if ( is_string( $s ) && '' !== $s ) {
                $s = strtoupper( $s );
                return 0 === strpos( $s, 'JOB_STATE_' ) ? $s : ( 0 === strpos( $s, 'BATCH_STATE_' ) ? 'JOB_STATE_' . substr( $s, 12 ) : $s );
            }
        }
        return '';
    }

    /** The first inline answer of a finished batch, in either shape the docs show. */
    public static function first_response( array $json ): ?array {
        foreach ( [ $json['response'] ?? null, $json['dest'] ?? null, $json['metadata']['output'] ?? null ] as $holder ) {
            if ( ! is_array( $holder ) ) {
                continue;
            }
            $list = $holder['inlinedResponses'] ?? ( $holder['inlined_responses'] ?? null );
            if ( is_array( $list ) && isset( $list['inlinedResponses'] ) ) {
                $list = $list['inlinedResponses'];
            }
            if ( is_array( $list ) && isset( $list[0] ) && is_array( $list[0] ) ) {
                return $list[0];
            }
        }
        return null;
    }

    /** "text, 212 chars" / "image/png, 1.2 MB" / "audio/L16, 180 KB"; '' when nothing came back. */
    public static function describe_output( array $resp ): string {
        foreach ( (array) ( $resp['candidates'][0]['content']['parts'] ?? [] ) as $part ) {
            $inline = $part['inlineData'] ?? ( $part['inline_data'] ?? null );
            if ( is_array( $inline ) && ! empty( $inline['data'] ) ) {
                $bytes = (int) floor( strlen( (string) $inline['data'] ) * 3 / 4 );
                $mime  = (string) ( $inline['mimeType'] ?? ( $inline['mime_type'] ?? 'data' ) );
                return $mime . ', ' . ( function_exists( 'size_format' ) ? size_format( $bytes ) : $bytes . ' B' );
            }
            if ( isset( $part['text'] ) && '' !== trim( (string) $part['text'] ) && empty( $part['thought'] ) ) {
                return sprintf( 'text, %d chars', function_exists( 'mb_strlen' ) ? mb_strlen( (string) $part['text'] ) : strlen( (string) $part['text'] ) );
            }
        }
        return '';
    }

    private static function usage( array $resp ): array {
        $u = is_array( $resp['usageMetadata'] ?? null ) ? $resp['usageMetadata'] : [];
        return [
            'prompt_tokens'   => (int) ( $u['promptTokenCount'] ?? 0 ),
            'output_tokens'   => (int) ( $u['candidatesTokenCount'] ?? 0 ),
            'thoughts_tokens' => (int) ( $u['thoughtsTokenCount'] ?? 0 ),
        ];
    }

    private static function parse_time( $value ): int {
        if ( ! is_string( $value ) || '' === $value ) {
            return 0;
        }
        $ts = strtotime( $value );
        return false === $ts ? 0 : (int) $ts;
    }

    /** Usage & logs row (half price, tier batch) and a generation record for one finished job. */
    private static function log_result( string $kind, array $job, array $resp, string $error ): void {
        $usage  = (array) ( $job['usage'] ?? [] );
        $status = '' === $error ? 'success' : 'error';
        $ms     = 1000 * (int) ( $job['seconds'] ?? 0 );
        $meta   = [ 'service_tier' => 'batch', 'batch_kind' => $kind, 'batch_job' => (string) ( $job['name'] ?? '' ) ];
        if ( 'text' === $kind ) {
            $meta['thoughts_tokens'] = (int) ( $usage['thoughts_tokens'] ?? 0 );
        }
        if ( 'speech' === $kind ) {
            $meta['usage'] = [ 'prompt_tokens' => (int) ( $usage['prompt_tokens'] ?? 0 ), 'output_tokens' => (int) ( $usage['output_tokens'] ?? 0 ) ];
        }
        if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
            $is_text = 'text' === $kind;
            PressHub_AI_Token_Logger::log_llm_request(
                self::ACTION,
                'gemini',
                (string) $job['model'],
                $is_text ? (int) ( $usage['prompt_tokens'] ?? 0 ) : 0,
                $is_text ? (int) ( $usage['output_tokens'] ?? 0 ) : 0,
                $ms,
                $status,
                '' === $error ? null : $error,
                $meta,
                0
            );
        }
        if ( class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            $text = '';
            if ( 'text' === $kind ) {
                foreach ( (array) ( $resp['candidates'][0]['content']['parts'] ?? [] ) as $part ) {
                    if ( isset( $part['text'] ) && empty( $part['thought'] ) ) {
                        $text .= (string) $part['text'];
                    }
                }
            }
            PressHub_AI_Generation_Recorder::record( [
                'kind'          => 'generic',
                'status'        => $status,
                'error_message' => $error,
                'config'        => [ 'provider' => 'gemini', 'model' => (string) $job['model'], 'action' => self::ACTION, 'service_tier' => 'batch', 'batch_kind' => $kind ],
                'inputs'        => [ 'batch_job' => (string) ( $job['name'] ?? '' ) ],
                'user_prompt'   => (string) ( $job['prompt'] ?? '' ),
                'response_text' => '' !== $text ? $text : (string) ( $job['output'] ?? '' ),
                'usage'         => $usage,
                'duration_ms'   => $ms,
            ] );
        }
    }

    // ------------------------------------------------------------------
    // Admin
    // ------------------------------------------------------------------

    public static function handle_admin_start(): void {
        if ( ! current_user_can( PressHub_Capabilities::manage() ) ) {
            wp_die( esc_html__( 'Permission denied.', 'presshub-ai-editor' ) );
        }
        check_admin_referer( self::ADMIN_ACTION );
        self::start();
        $url = class_exists( 'PressHub_Settings_Sections' ) ? PressHub_Settings_Sections::url( 'ai-models', 'presshub-batch-probe' ) : admin_url( 'admin.php?page=presshub-ai-settings' );
        if ( function_exists( 'wp_safe_redirect' ) ) {
            wp_safe_redirect( $url );
            exit;
        }
    }

    public static function start_url(): string {
        return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ADMIN_ACTION ), self::ADMIN_ACTION );
    }

    /** "4 min 10 s" style duration. */
    public static function format_seconds( int $s ): string {
        if ( $s < 60 ) {
            /* translators: %d: seconds */
            return sprintf( __( '%d s', 'presshub-ai-editor' ), $s );
        }
        if ( $s < 3600 ) {
            /* translators: 1: minutes, 2: seconds */
            return sprintf( __( '%1$d min %2$d s', 'presshub-ai-editor' ), intdiv( $s, 60 ), $s % 60 );
        }
        /* translators: 1: hours, 2: minutes */
        return sprintf( __( '%1$d h %2$d min', 'presshub-ai-editor' ), intdiv( $s, 3600 ), intdiv( $s % 3600, 60 ) );
    }

    /** One cell of the results table. */
    public static function cell( array $job ): string {
        $state = (string) ( $job['state'] ?? '' );
        if ( 'SKIPPED' === $state ) {
            return __( 'Skipped: ', 'presshub-ai-editor' ) . (string) ( $job['error'] ?? '' );
        }
        if ( 'SUBMIT_FAILED' === $state ) {
            return __( 'Not sent: ', 'presshub-ai-editor' ) . (string) ( $job['error'] ?? '' );
        }
        if ( ! in_array( $state, self::TERMINAL, true ) ) {
            $since = self::now() - (int) ( $job['submitted_at'] ?? self::now() );
            /* translators: %s: time waited so far */
            $out = sprintf( __( 'Waiting, %s so far', 'presshub-ai-editor' ), self::format_seconds( max( 0, $since ) ) );
            return empty( $job['last_error'] ) ? $out : $out . ' (' . (string) $job['last_error'] . ')';
        }
        $took = self::format_seconds( (int) ( $job['seconds'] ?? 0 ) ) . ( empty( $job['exact'] ) ? ' ' . __( '(approx.)', 'presshub-ai-editor' ) : '' );
        if ( 'JOB_STATE_SUCCEEDED' === $state && empty( $job['error'] ) ) {
            /* translators: 1: duration, 2: what came back */
            return sprintf( __( 'Done in %1$s: %2$s', 'presshub-ai-editor' ), $took, (string) ( $job['output'] ?? '' ) );
        }
        /* translators: 1: duration, 2: error */
        return sprintf( __( 'Failed after %1$s: %2$s', 'presshub-ai-editor' ), $took, (string) ( $job['error'] ?? $state ) );
    }

    /** The button and the results table, under the Flex settings. */
    public static function render_panel(): string {
        $runs   = self::runs();
        $labels = [
            'text'   => __( 'Text', 'presshub-ai-editor' ),
            'image'  => __( 'Image', 'presshub-ai-editor' ),
            'speech' => __( 'Voice', 'presshub-ai-editor' ),
        ];
        ob_start();
        ?>
        <div class="presshub-batch-probe" id="presshub-batch-probe">
            <h3><?php echo esc_html__( 'Batch speed test', 'presshub-ai-editor' ); ?></h3>
            <p class="description"><?php echo esc_html__( 'Google\'s Batch mode is also half price, and unlike Flex it covers images and voice. It answers "within 24 hours". This test sends one text, one image and one voice request to your models as three batch jobs and shows how long Google took for each. Each costs a fraction of a cent. Nothing else uses Batch yet.', 'presshub-ai-editor' ); ?></p>
            <p><a class="button" href="<?php echo esc_url( self::start_url() ); ?>"><?php echo esc_html__( 'Run a Batch speed test', 'presshub-ai-editor' ); ?></a></p>
            <?php if ( ! empty( $runs ) ) : ?>
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th><?php echo esc_html__( 'Started', 'presshub-ai-editor' ); ?></th>
                            <?php foreach ( $labels as $label ) : ?>
                                <th><?php echo esc_html( $label ); ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $runs as $run ) : ?>
                            <tr>
                                <td><?php echo esc_html( function_exists( 'wp_date' ) ? (string) wp_date( 'j M H:i', (int) $run['started_at'] ) : gmdate( 'j M H:i', (int) $run['started_at'] ) ); ?></td>
                                <?php foreach ( array_keys( $labels ) as $kind ) : ?>
                                    <td>
                                        <?php echo esc_html( self::cell( (array) ( $run['jobs'][ $kind ] ?? [] ) ) ); ?>
                                        <?php if ( ! empty( $run['jobs'][ $kind ]['model'] ) ) : ?>
                                            <br /><code><?php echo esc_html( (string) $run['jobs'][ $kind ]['model'] ); ?></code>
                                        <?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="description"><?php echo esc_html__( 'Times are Google\'s own, from when it took the job to when it finished. Reload the page to see new results; a waiting job is checked every minute for the first hour.', 'presshub-ai-editor' ); ?></p>
            <?php endif; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }
}
