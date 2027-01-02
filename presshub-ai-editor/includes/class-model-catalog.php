<?php
/**
 * Known AI models and what each one can do (#236).
 *
 * One list, kept in the plugin and updated with releases. The AI models
 * table offers these per provider and task, plus "Other model ID…" for a
 * model that is not listed yet. Since 2.94.1 the models each enabled
 * provider lists through its API are also read once a day (and on "Refresh
 * model lists" in AI models) and offered under the curated ones, so a new
 * Gemini model shows up without a plugin release.
 *
 *  - A model known to be of the wrong kind for a task (a speech model on a
 *    text task, #169) is refused.
 *  - An unknown model ID is accepted with a warning, so a model can be used
 *    the day it ships.
 *
 * @package presshub-ai-editor
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_Model_Catalog {

    const TEXT   = 'text';
    const SPEECH = 'speech';
    const IMAGE  = 'image';
    const MUSIC  = 'music';
    const VIDEO  = 'video';
    const EMBED  = 'embedding';

    /** Models each provider listed through its API: [provider id => [models, at, error]]. Cache, not a setting. */
    const DISCOVERED_OPTION = 'presshub_ai_discovered_models';
    /** Daily refresh of the discovered models. */
    const REFRESH_HOOK      = 'presshub_ai_refresh_model_lists';
    /** admin-post action of "Refresh model lists". */
    const REFRESH_ACTION    = 'presshub_ai_refresh_model_lists_now';
    /** Provider types whose model list can be read (PressHub_AI_API_Client::fetch_remote_models()). */
    const DISCOVERABLE      = [ 'gemini', 'openai', 'anthropic', 'groq', 'mistral', 'deepseek', 'custom_openai', 'ollama_local' ];
    /** Most models kept per provider. */
    const DISCOVERED_MAX    = 300;

    /** @var callable|null Test seam: fn( array $provider ): string[]|WP_Error. */
    private static $fetcher = null;

    /**
     * Curated models per provider type => kind. Text models first, the
     * provider's best general model at the top.
     */
    const MODELS = [
        'gemini'        => [
            'gemini-3.1-pro'               => self::TEXT,
            'gemini-3.1-flash'             => self::TEXT,
            'gemini-2.5-pro'               => self::TEXT,
            'gemini-2.5-flash'             => self::TEXT,
            'gemini-2.5-flash-lite'        => self::TEXT,
            'gemini-2.0-flash'             => self::TEXT,
            'gemini-1.5-pro-latest'        => self::TEXT,
            'gemini-1.5-flash-latest'      => self::TEXT,
            'gemini-3.1-flash-tts-preview' => self::SPEECH,
            'gemini-2.5-flash-preview-tts' => self::SPEECH,
            'gemini-2.5-pro-preview-tts'   => self::SPEECH,
            'gemini-3.1-flash-image'       => self::IMAGE,
            'gemini-2.5-flash-image'       => self::IMAGE,
            'imagen-4.0-generate-001'      => self::IMAGE,
            'lyria-3-clip-preview'         => self::MUSIC,
            'lyria-3.5'                    => self::MUSIC,
        ],
        'openai'        => [
            'gpt-4.1'         => self::TEXT,
            'gpt-4.1-mini'    => self::TEXT,
            'gpt-4o'          => self::TEXT,
            'gpt-4o-mini'     => self::TEXT,
            'gpt-4-turbo'     => self::TEXT,
            'o1'              => self::TEXT,
            'o3-mini'         => self::TEXT,
            'dall-e-3'        => self::IMAGE,
            'gpt-image-1'     => self::IMAGE,
            'tts-1'           => self::SPEECH,
            'tts-1-hd'        => self::SPEECH,
            'gpt-4o-mini-tts' => self::SPEECH,
        ],
        'anthropic'     => [
            'claude-3-5-sonnet-20241022' => self::TEXT,
            'claude-3-5-sonnet-20240620' => self::TEXT,
            'claude-3-5-haiku-20241022'  => self::TEXT,
            'claude-3-opus-20240229'     => self::TEXT,
        ],
        'groq'          => [
            'llama-3.3-70b-versatile' => self::TEXT,
            'llama-3.1-8b-instant'    => self::TEXT,
            'mixtral-8x7b-32768'      => self::TEXT,
        ],
        'mistral'       => [
            'mistral-large-latest'  => self::TEXT,
            'mistral-medium-latest' => self::TEXT,
            'mistral-small-latest'  => self::TEXT,
            'codestral-latest'      => self::TEXT,
        ],
        'deepseek'      => [
            'deepseek-flash'    => self::TEXT,
            'deepseek-v4-pro'   => self::TEXT,
            'deepseek-chat'     => self::TEXT,
            'deepseek-reasoner' => self::TEXT,
        ],
        'ollama_local'  => [
            'llama3:latest'  => self::TEXT,
            'mistral:latest' => self::TEXT,
            'qwen2.5:latest' => self::TEXT,
            'phi3:latest'    => self::TEXT,
        ],
    ];

    /** "a speech model", "an image model": a kind as a phrase, for messages. */
    public static function kind_phrase( string $kind ): string {
        $phrases = [
            self::TEXT   => __( 'a text model', 'presshub-ai-editor' ),
            self::SPEECH => __( 'a speech model', 'presshub-ai-editor' ),
            self::IMAGE  => __( 'an image model', 'presshub-ai-editor' ),
            self::MUSIC  => __( 'a music model', 'presshub-ai-editor' ),
            self::VIDEO  => __( 'a video model', 'presshub-ai-editor' ),
            self::EMBED  => __( 'an embedding model', 'presshub-ai-editor' ),
        ];
        return $phrases[ $kind ] ?? $kind;
    }

    /** Name of each kind, for messages. */
    public static function kind_label( string $kind ): string {
        $labels = [
            self::TEXT   => __( 'text', 'presshub-ai-editor' ),
            self::SPEECH => __( 'speech', 'presshub-ai-editor' ),
            self::IMAGE  => __( 'image', 'presshub-ai-editor' ),
            self::MUSIC  => __( 'music', 'presshub-ai-editor' ),
            self::VIDEO  => __( 'video', 'presshub-ai-editor' ),
            self::EMBED  => __( 'embedding', 'presshub-ai-editor' ),
        ];
        return $labels[ $kind ] ?? $kind;
    }

    /** Strip the "models/" prefix some APIs return. */
    public static function normalize( string $model ): string {
        return (string) preg_replace( '#^models/#', '', trim( $model ) );
    }

    /**
     * Kind of a model: the curated list first, then the model ID's own
     * pattern. Null when nothing is known about it.
     */
    public static function kind_of( string $model ): ?string {
        $model = strtolower( self::normalize( $model ) );
        if ( '' === $model ) {
            return null;
        }
        foreach ( self::MODELS as $models ) {
            if ( isset( $models[ $model ] ) ) {
                return $models[ $model ];
            }
        }
        return self::kind_by_pattern( $model );
    }

    /** Kind read from the model ID alone (the #169 rule), or null. */
    public static function kind_by_pattern( string $model ): ?string {
        $model = strtolower( self::normalize( $model ) );
        $b     = '(^|[-_.\/:])';
        $e     = '([-_.\/:]|$)';
        if ( preg_match( "/{$b}tts{$e}/", $model ) || 0 === strpos( $model, 'tts-' ) ) {
            return self::SPEECH;
        }
        if ( preg_match( "/{$b}(image|imagen)/", $model ) || 0 === strpos( $model, 'dall-e' ) || 0 === strpos( $model, 'gpt-image' ) ) {
            return self::IMAGE;
        }
        if ( preg_match( "/{$b}lyria/", $model ) ) {
            return self::MUSIC;
        }
        if ( preg_match( "/{$b}veo{$e}/", $model ) || 0 === strpos( $model, 'veo-' ) ) {
            return self::VIDEO;
        }
        if ( preg_match( "/{$b}(embedding|embed){$e}/", $model ) || false !== strpos( $model, 'embedding' ) ) {
            return self::EMBED;
        }
        return null;
    }

    /** Whether the catalogue (or the provider's own model list) names this model. */
    public static function is_known( string $model, ?array $provider = null ): bool {
        $model = strtolower( self::normalize( $model ) );
        foreach ( self::MODELS as $models ) {
            if ( isset( $models[ $model ] ) ) {
                return true;
            }
        }
        if ( $provider ) {
            $own = array_merge( [ (string) ( $provider['default_model'] ?? '' ) ], (array) ( $provider['available_models'] ?? [] ), self::discovered( $provider ) );
            foreach ( $own as $m ) {
                if ( strtolower( self::normalize( (string) $m ) ) === $model ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Models of one kind for a provider record: the curated ones for its type,
     * then the provider's own list and default model when they are of that
     * kind (or, for text, when nothing marks them as another kind).
     *
     * @return string[]
     */
    public static function models_for( array $provider, string $kind ): array {
        $type = (string) ( $provider['type'] ?? '' );
        $out  = [];
        foreach ( self::MODELS[ $type ] ?? [] as $model => $k ) {
            if ( $k === $kind ) {
                $out[] = $model;
            }
        }
        $own = array_merge( [ (string) ( $provider['default_model'] ?? '' ) ], (array) ( $provider['available_models'] ?? [] ), self::discovered( $provider ) );
        foreach ( $own as $m ) {
            $m = self::normalize( (string) $m );
            if ( '' === $m || 'default' === $m || in_array( $m, $out, true ) ) {
                continue;
            }
            $k = self::kind_of( $m );
            if ( $k === $kind || ( null === $k && self::TEXT === $kind ) ) {
                $out[] = $m;
            }
        }
        return $out;
    }

    /**
     * Check a model against the kind a task needs.
     *
     * @return array{status:string,message:string} status: ok | warning | blocked
     */
    public static function check( string $kind, string $model, ?array $provider = null ): array {
        $model = self::normalize( $model );
        if ( '' === $model ) {
            return [ 'status' => 'ok', 'message' => '' ];
        }
        $found = self::kind_of( $model );
        if ( null !== $found && $found !== $kind ) {
            return [
                'status'  => 'blocked',
                /* translators: 1: model ID, 2: its kind (e.g. "a speech model"), 3: the kind the task needs (e.g. "a text model") */
                'message' => sprintf( __( '%1$s is %2$s. Pick %3$s.', 'presshub-ai-editor' ), $model, self::kind_phrase( $found ), self::kind_phrase( $kind ) ),
            ];
        }
        if ( ! self::is_known( $model, $provider ) ) {
            return [
                'status'  => 'warning',
                /* translators: 1: model ID, 2: kind (e.g. "text") */
                'message' => sprintf( __( 'PressHub doesn\'t know %1$s yet. Check that it supports %2$s.', 'presshub-ai-editor' ), $model, self::kind_label( $kind ) ),
            ];
        }
        return [ 'status' => 'ok', 'message' => '' ];
    }

    // ------------------------------------------------------------------
    // Models the providers list through their API (2.94.1).
    // ------------------------------------------------------------------

    public static function register_hooks(): void {
        add_action( self::REFRESH_HOOK, [ __CLASS__, 'refresh_discovered' ] );
        add_action( 'admin_post_' . self::REFRESH_ACTION, [ __CLASS__, 'handle_refresh_now' ] );
        add_action( 'admin_init', [ __CLASS__, 'schedule' ] );
    }

    /** Queue the daily refresh once. */
    public static function schedule(): void {
        if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) && ! wp_next_scheduled( self::REFRESH_HOOK ) ) {
            wp_schedule_event( time() + 300, 'daily', self::REFRESH_HOOK );
        }
    }

    public static function set_fetcher( ?callable $fetcher ): void {
        self::$fetcher = $fetcher;
    }

    /** The stored lists, by provider id. */
    public static function discovered_all(): array {
        $all = function_exists( 'get_option' ) ? get_option( self::DISCOVERED_OPTION, [] ) : [];
        return is_array( $all ) ? $all : [];
    }

    /**
     * Models a provider listed through its API at the last refresh (newest
     * versions first), or none.
     *
     * @return string[]
     */
    public static function discovered( array $provider ): array {
        $id  = (string) ( $provider['id'] ?? ( $provider['type'] ?? '' ) );
        $all = self::discovered_all();
        return '' !== $id && isset( $all[ $id ]['models'] ) && is_array( $all[ $id ]['models'] ) ? array_values( array_map( 'strval', $all[ $id ]['models'] ) ) : [];
    }

    /** When the lists were last read (0 = never). */
    public static function refreshed_at(): int {
        $at = 0;
        foreach ( self::discovered_all() as $row ) {
            $at = max( $at, (int) ( $row['at'] ?? 0 ) );
        }
        return $at;
    }

    /**
     * Read the model list of every enabled provider whose API lists models.
     * A provider that fails keeps its previous list and notes the error.
     *
     * @return array<string,int|string> provider id => model count, or the error message.
     */
    public static function refresh_discovered(): array {
        if ( ! class_exists( 'PressHub_AI_Provider_Store' ) ) {
            return [];
        }
        $all    = self::discovered_all();
        $result = [];
        $live   = [];
        foreach ( PressHub_AI_Provider_Store::get_all( true ) as $provider ) {
            $type = (string) ( $provider['type'] ?? '' );
            $id   = (string) ( $provider['id'] ?? $type );
            if ( '' === $id || ! in_array( $type, self::DISCOVERABLE, true ) ) {
                continue;
            }
            $live[ $id ] = true;
            try {
                if ( null !== self::$fetcher ) {
                    $models = call_user_func( self::$fetcher, $provider );
                } else {
                    $models = ( new PressHub_AI_API_Client( $provider ) )->fetch_remote_models( $provider );
                }
            } catch ( \Throwable $e ) {
                $models = new WP_Error( 'model_list_failed', $e->getMessage() );
            }
            $previous = (array) ( $all[ $id ]['models'] ?? [] );
            if ( is_wp_error( $models ) || ! is_array( $models ) || empty( $models ) ) {
                $error         = is_wp_error( $models ) ? $models->get_error_message() : 'The provider listed no models.';
                $all[ $id ]    = [ 'models' => $previous, 'at' => (int) ( $all[ $id ]['at'] ?? 0 ), 'error' => $error, 'tried' => time() ];
                $result[ $id ] = $error;
                continue;
            }
            $clean = [];
            foreach ( $models as $m ) {
                $m = self::normalize( (string) $m );
                if ( '' !== $m && 'default' !== $m && ! in_array( $m, $clean, true ) ) {
                    $clean[] = $m;
                }
            }
            // Newest versions first (gemini-3.5-flash before gemini-2.5-flash).
            usort( $clean, static function ( $a, $b ) {
                return strnatcasecmp( $b, $a );
            } );
            $clean         = array_slice( $clean, 0, self::DISCOVERED_MAX );
            $all[ $id ]    = [ 'models' => $clean, 'at' => time(), 'error' => '' ];
            $result[ $id ] = count( $clean );
        }
        // Providers removed or turned off: drop their lists.
        $all = array_intersect_key( $all, $live );
        if ( function_exists( 'update_option' ) ) {
            update_option( self::DISCOVERED_OPTION, $all, false );
        }
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( 'Model lists refreshed from the providers.', $result );
        }
        return $result;
    }

    /** AI models → "Refresh model lists". */
    public static function handle_refresh_now(): void {
        check_admin_referer( self::REFRESH_ACTION );
        if ( ! current_user_can( PressHub_Capabilities::manage() ) ) {
            wp_die( esc_html__( 'You are not allowed to do this.', 'presshub-ai-editor' ), 403 );
        }
        $result = self::refresh_discovered();
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'model_lists_refreshed', 'settings', 0, [ 'providers' => $result ] );
        }
        $back = wp_get_referer();
        if ( ! $back ) {
            $back = admin_url( 'admin.php?page=presshub-ai-settings' );
        }
        wp_safe_redirect( add_query_arg( 'presshub_models_refreshed', count( $result ), $back ) );
        exit;
    }

    /** The "Model lists from the providers" line of the AI models table. */
    public static function refresh_line(): string {
        $at   = self::refreshed_at();
        $when = $at > 0
            ? ( function_exists( 'wp_date' ) ? wp_date( 'j M Y H:i', $at ) : gmdate( 'j M Y H:i', $at ) )
            : __( 'not yet', 'presshub-ai-editor' );
        $errors = [];
        foreach ( self::discovered_all() as $id => $row ) {
            if ( '' !== (string) ( $row['error'] ?? '' ) ) {
                $errors[] = $id . ': ' . $row['error'];
            }
        }
        $url  = function_exists( 'wp_nonce_url' ) ? wp_nonce_url( admin_url( 'admin-post.php?action=' . self::REFRESH_ACTION ), self::REFRESH_ACTION ) : '';
        $out  = '<p class="presshub-model-refresh">';
        /* translators: %s: date and time */
        $out .= esc_html( sprintf( __( 'Models listed by your providers are read once a day and offered under the built-in list. Last read: %s.', 'presshub-ai-editor' ), $when ) );
        if ( '' !== $url ) {
            $out .= ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Refresh model lists now', 'presshub-ai-editor' ) . '</a>';
        }
        if ( $errors ) {
            /* translators: %s: provider ids and error messages */
            $out .= '<br /><span class="description">' . esc_html( sprintf( __( 'Could not read: %s', 'presshub-ai-editor' ), implode( '; ', $errors ) ) ) . '</span>';
        }
        return $out . '</p>';
    }
}
