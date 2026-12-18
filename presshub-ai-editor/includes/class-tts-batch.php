<?php
/**
 * PressHub_AI_TTS_Batch — a post's voice in one Gemini Batch job (2.113.0).
 *
 * With Speech ticked under AI models → Lower-cost Gemini → Tasks on Gemini
 * Batch, the podcast audio step and each short's voice first run a collecting
 * pass (PressHub_AI_API_Client::begin_tts_collect()): every voice request that
 * is not in the turn cache is recorded with the cache file it would fill, and
 * nothing is sent or saved. The requests go to Google as one Batch job per
 * speech model, at half price, and the step stops ("wait").
 *
 * A WP-Cron check (CRON_HOOK) reads the jobs every POLL_EVERY seconds. Each
 * answer is written to its turn-cache file as WAV and logged on Usage &
 * logs (podcast_audio, service tier batch). When every job has ended, or the
 * Batch wait has run out (unfinished jobs are cancelled), the step is queued
 * again: it now finds the turns in the cache, and any turn Batch did not
 * answer is voiced at the normal price. Nothing fails because of Batch.
 *
 * State: a transient per key (podcast:<date>:<edition>, short:<post id>), kept
 * a day, so turns a job already had are not sent again; turns that are new
 * (a rewritten script) go in a new job.
 *
 * @package presshub-ai-editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_TTS_Batch {

    const STATE_PREFIX = 'presshub_ai_tts_batch_';
    const CRON_HOOK    = 'presshub_ai_tts_batch_poll';
    const TASK         = 'speech';
    const POLL_EVERY   = 30;
    /** Seconds past the deadline after which a waiting key is treated as ended (the check did not run). */
    const LATE_GRACE   = 180;
    const STATE_TTL    = DAY_IN_SECONDS;
    /** Beside a turn-cache file Batch wrote (2.114.0): the job's name, so the records show the turn as Batch. */
    const MARKER_SUFFIX = '.batch';

    /** @var int|null Test seam for the clock. */
    private static $now = null;

    public static function set_now( ?int $now ): void {
        self::$now = $now;
    }

    private static function now(): int {
        return self::$now ?? time();
    }

    public static function register_hooks(): void {
        if ( function_exists( 'add_action' ) ) {
            add_action( self::CRON_HOOK, [ __CLASS__, 'poll' ], 10, 1 );
        }
    }

    /** Speech is ticked for Batch, and no one waits on screen. */
    public static function enabled(): bool {
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            return false;
        }
        if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
            return false;
        }
        return in_array( self::TASK, PressHub_AI_Settings_Storage::get_gemini_batch_tasks(), true );
    }

    private static function state_name( string $key ): string {
        return self::STATE_PREFIX . md5( $key );
    }

    public static function state( string $key ): ?array {
        $s = get_transient( self::state_name( $key ) );
        return is_array( $s ) ? $s : null;
    }

    private static function save( array $state ): void {
        set_transient( self::state_name( (string) $state['key'] ), $state, self::STATE_TTL );
    }

    /**
     * Before a voice step: 'go' to voice now (Batch off, nothing to send, or the
     * key's job has ended), or 'wait' (a job is out; the step is queued again
     * through $resume when it ends).
     *
     * @param callable $collect Runs the step's voicing; called inside a collecting pass.
     * @param array    $resume  How to queue the step again: [ 'type' => 'podcast', 'date', 'edition', 'part' ]
     *                          or [ 'type' => 'shorts', 'post_id' ].
     */
    public static function gate( string $key, callable $collect, array $resume ): string {
        if ( ! self::enabled() ) {
            return 'go';
        }
        $state = self::state( $key );
        $tried = [];
        if ( null !== $state ) {
            if ( 'waiting' === ( $state['status'] ?? '' ) ) {
                if ( self::now() > (int) $state['deadline'] + self::LATE_GRACE ) {
                    // The check never finished the job: use what is cached, voice the rest.
                    self::finish( $state, false, false );
                    return 'go';
                }
                return 'wait';
            }
            // Ended earlier: turns it already sent are not sent again (Batch did
            // not answer them); new turns (a rewritten script) get a new job.
            $tried = (array) ( $state['items'] ?? [] );
        }

        PressHub_AI_API_Client::begin_tts_collect();
        try {
            $collect();
        } finally {
            $collected = PressHub_AI_API_Client::end_tts_collect();
        }

        $items  = [];
        $groups = [];
        foreach ( $collected as $hash => $req ) {
            $file = (string) ( $req['cache_file'] ?? '' );
            if ( '' === $file || file_exists( $file ) || isset( $tried[ $hash ] ) ) {
                continue; // Not cacheable (no date), already voiced, or Batch already had it.
            }
            $items[ $hash ]                            = [ 'cache_file' => $file, 'chars' => (int) $req['chars'], 'model' => (string) $req['model'], 'action' => (string) ( $req['action'] ?? 'podcast_audio' ) ];
            $groups[ (string) $req['model'] ][ $hash ] = $req['body'];
        }
        if ( empty( $items ) ) {
            return 'go';
        }

        $action  = (string) ( reset( $items )['action'] ?? 'podcast_audio' );
        $api_key = ( new PressHub_AI_API_Client( 'tts' ) )->resolve_gemini_api_key();
        $jobs    = [];
        foreach ( $groups as $model => $requests ) {
            $name = PressHub_AI_Gemini_Batch::submit( (string) $model, $api_key, $requests, 'presshub-voice-' . $key );
            if ( is_wp_error( $name ) ) {
                self::log( 'warning', sprintf( 'Voice Batch job for %s not sent (%s); these turns are voiced at the normal price.', $key, $name->get_error_message() ) );
                if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                    PressHub_AI_Token_Logger::log_tts_request( $action, 'gemini', (string) $model, 0, 0, 'error', sprintf( 'Batch not available (%s); sent again on Standard.', $name->get_error_message() ), [ 'service_tier' => 'batch', 'batch_fallback' => 'submit' ] );
                }
                continue;
            }
            $jobs[] = [ 'name' => $name, 'model' => (string) $model, 'ended' => false, 'count' => count( $requests ) ];
        }
        if ( empty( $jobs ) ) {
            return 'go';
        }

        $state = [
            'key'          => $key,
            'status'       => 'waiting',
            'jobs'         => $jobs,
            'items'        => $items,
            'resume'       => $resume,
            'action'       => $action,
            'submitted_at' => self::now(),
            'deadline'     => self::now() + PressHub_AI_Settings_Storage::get_gemini_batch_wait(),
            'written'      => 0,
        ];
        self::save( $state );
        self::schedule( $key, self::POLL_EVERY );
        self::log( 'info', sprintf( 'Voice of %s sent as %d Batch job(s) with %d request(s); the step resumes when they end (wait up to %d s).', $key, count( $jobs ), count( $items ), PressHub_AI_Settings_Storage::get_gemini_batch_wait() ) );
        return 'wait';
    }

    public static function schedule( string $key, int $delay ): void {
        if ( function_exists( 'presshub_ai_refresh_cron_cache' ) ) {
            presshub_ai_refresh_cron_cache();
        }
        if ( function_exists( 'wp_next_scheduled' ) && false !== wp_next_scheduled( self::CRON_HOOK, [ $key ] ) ) {
            return;
        }
        wp_schedule_single_event( self::now() + max( 0, $delay ), self::CRON_HOOK, [ $key ] );
    }

    /** WP-Cron: read the key's jobs, write what ended, and resume the step when all ended or the wait ran out. */
    public static function poll( $key = '' ): void {
        $key   = (string) $key;
        $state = self::state( $key );
        if ( null === $state || 'waiting' !== ( $state['status'] ?? '' ) ) {
            return;
        }
        $api_key = ( new PressHub_AI_API_Client( 'tts' ) )->resolve_gemini_api_key();
        foreach ( $state['jobs'] as $i => $job ) {
            if ( ! empty( $job['ended'] ) ) {
                continue;
            }
            $got = PressHub_AI_Gemini_Batch::get( (string) $job['name'], $api_key );
            if ( is_wp_error( $got ) ) {
                continue;
            }
            $st = PressHub_AI_Gemini_Batch::state_of( $got );
            if ( ! in_array( $st, PressHub_AI_Gemini_Batch::TERMINAL, true ) ) {
                continue;
            }
            $state['jobs'][ $i ]['ended'] = true;
            $state['jobs'][ $i ]['state'] = $st;
            if ( 'JOB_STATE_SUCCEEDED' === $st ) {
                $state['written'] += self::write_answers( $state, $got, (string) $job['name'] );
            } else {
                self::log( 'warning', sprintf( 'Voice Batch job %s for %s ended as %s; its turns are voiced at the normal price.', $job['name'], $key, $st ) );
            }
        }
        $open = array_filter( $state['jobs'], static function ( $j ) { return empty( $j['ended'] ); } );
        if ( empty( $open ) ) {
            self::finish( $state, true );
            return;
        }
        if ( self::now() >= (int) $state['deadline'] ) {
            foreach ( $open as $job ) {
                PressHub_AI_Gemini_Batch::cancel( (string) $job['name'], $api_key );
                if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                    PressHub_AI_Token_Logger::log_tts_request( (string) ( $state['action'] ?? 'podcast_audio' ), 'gemini', (string) $job['model'], 0, 0, 'error', sprintf( 'Batch not available (no answer within %d s; job cancelled); sent again on Standard.', (int) $state['deadline'] - (int) $state['submitted_at'] ), [ 'service_tier' => 'batch', 'batch_fallback' => 'timeout', 'batch_job' => (string) $job['name'] ] );
                }
            }
            self::finish( $state, true );
            return;
        }
        self::save( $state );
        self::schedule( $key, self::POLL_EVERY );
    }

    /** Write each answer of an ended job to its turn-cache file. Returns how many were written. */
    public static function write_answers( array $state, array $job, string $job_name ): int {
        $written = 0;
        foreach ( PressHub_AI_Gemini_Batch::inline_responses( $job ) as $answer ) {
            $hash = (string) ( $answer['metadata']['key'] ?? ( $answer['key'] ?? '' ) );
            $item = $state['items'][ $hash ] ?? null;
            if ( null === $item || ! empty( $answer['error'] ) || ! is_array( $answer['response'] ?? null ) ) {
                continue;
            }
            $resp = $answer['response'];
            $b64  = '';
            $mime = 'audio/pcm;rate=24000';
            foreach ( (array) ( $resp['candidates'][0]['content']['parts'] ?? [] ) as $part ) {
                $inline = $part['inlineData'] ?? ( $part['inline_data'] ?? null );
                if ( is_array( $inline ) && ! empty( $inline['data'] ) ) {
                    $b64  = (string) $inline['data'];
                    $mime = (string) ( $inline['mimeType'] ?? ( $inline['mime_type'] ?? $mime ) );
                    break;
                }
            }
            $raw = '' !== $b64 ? base64_decode( $b64, true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes or encodes an API / transport payload, not obfuscating code.
            if ( false === $raw || '' === $raw ) {
                continue;
            }
            $rate = preg_match( '/rate=(\d+)/i', $mime, $m ) ? (int) $m[1] : 24000;
            $wav  = 'RIFF' === substr( $raw, 0, 4 ) ? $raw : PressHub_AI_API_Client::pcm_to_wav( $raw, $rate );
            $dir  = dirname( (string) $item['cache_file'] );
            if ( ! is_dir( $dir ) ) {
                if ( function_exists( 'wp_mkdir_p' ) ) {
                    wp_mkdir_p( $dir );
                } else {
                    @mkdir( $dir, 0755, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- plugin-owned local file handling; failure is handled by the caller.
                }
            }
            if ( false === @file_put_contents( (string) $item['cache_file'], $wav, LOCK_EX ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- plugin-owned local file handling; failure is handled by the caller.
                continue;
            }
            @file_put_contents( (string) $item['cache_file'] . self::MARKER_SUFFIX, $job_name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- plugin-owned local file handling; failure is handled by the caller.
            $written++;
            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                $usage = PressHub_AI_API_Client::tts_usage( $resp );
                PressHub_AI_Token_Logger::log_tts_request( (string) ( $item['action'] ?? 'podcast_audio' ), 'gemini', (string) $item['model'], (int) $item['chars'], 0, 'success', null, array_merge( ! empty( $usage ) ? [ 'usage' => $usage ] : [], [ 'service_tier' => 'batch', 'batch_job' => $job_name ] ) );
            }
        }
        return $written;
    }

    /** Mark the key ended (kept a day) and queue its step again. */
    private static function finish( array $state, bool $log, bool $resume = true ): void {
        $state['status']   = 'done';
        $state['ended_at'] = self::now();
        self::save( $state );
        if ( $log ) {
            self::log( 'info', sprintf( 'Voice Batch for %s ended: %d of %d turns written to the cache after %d s; the step resumes now.', $state['key'], (int) $state['written'], count( (array) $state['items'] ), self::now() - (int) $state['submitted_at'] ) );
        }
        if ( $resume ) {
            self::resume( (array) $state['resume'] );
        }
    }

    private static function resume( array $resume ): void {
        $type = (string) ( $resume['type'] ?? '' );
        if ( 'podcast' === $type ) {
            $date    = (string) ( $resume['date'] ?? '' );
            $edition = (string) ( $resume['edition'] ?? 'morning' );
            $part    = (int) ( $resume['part'] ?? 0 );
            if ( function_exists( 'presshub_ai_schedule_briefing_step' ) && presshub_ai_schedule_briefing_step( $date, $edition, 'audio', $part ) ) {
                return;
            }
            if ( function_exists( 'presshub_ai_run_podcast_audio_step' ) ) {
                presshub_ai_run_podcast_audio_step( $date, $edition, $part, false );
            }
            return;
        }
        if ( 'shorts' === $type && class_exists( 'PressHub_Social_TikTok_Shorts' ) ) {
            PressHub_Social_TikTok_Shorts::schedule_prepare( (int) ( $resume['post_id'] ?? 0 ), 0 );
        }
    }

    private static function log( string $level, string $message ): void {
        if ( class_exists( 'PressHub_AI_Logger' ) && method_exists( 'PressHub_AI_Logger', $level ) ) {
            PressHub_AI_Logger::$level( '[Voice Batch] ' . $message );
        }
    }
}
