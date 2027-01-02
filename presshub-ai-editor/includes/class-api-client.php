<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-provider-defaults.php';
require_once __DIR__ . '/class-provider-store.php';
require_once __DIR__ . '/class-preset-sanitizer.php';
require_once __DIR__ . '/class-preset-store.php';
require_once __DIR__ . '/class-preset-resolver.php';
require_once __DIR__ . '/class-url-fetcher.php';
require_once __DIR__ . '/class-markdown.php';
require_once __DIR__ . '/class-logger.php';
require_once __DIR__ . '/class-token-logger.php';
require_once __DIR__ . '/class-prompt-loader.php';
require_once __DIR__ . '/class-seo.php';

/**
 * Optional prompt inspection: when the presshub_ai_debug_prompts option
 * (Settings → General → "Log AI prompts") or the presshub_ai_debug_prompts
 * filter (returns true) is active, the exact composed SYSTEM and USER
 * prompts are appended to the protected log folder (prompts log) before
 * every provider call, and mirrored via the presshub_ai_prompt_log action
 * so code can hook it (e.g. audit storage).
 *
 * The uploads directory is used so the log is trivially findable via the
 * host file manager and never blocked by wp-content permissions.
 *
 * @since 1.2.3 (filter), 1.2.5 (settings toggle + uploads file)
 */
if ( ! function_exists( 'presshub_ai_log_prompts' ) ) {
    /**
     * Append the composed prompts (and, when $response is passed, the
     * provider's response) to the protected log folder (prompts log).
     *
     * @param string       $endpoint   draft|scorecard|chat|research
     * @param string       $sys_prompt Composed SYSTEM prompt.
     * @param string       $user_prompt Composed USER prompt.
     * @param string|null  $response   Provider text response, or an
     *                                 error string ('ERROR: ...') to log.
     * @param string       $meta       Optional request config line
     *                                 (e.g. "provider=openai model=gpt-4o
     *                                 max_tokens=2000").
     */
    function presshub_ai_log_prompts( $endpoint, $sys_prompt, $user_prompt, $response = null, $meta = '' ) {
        $debug_enabled = apply_filters( 'presshub_ai_debug_prompts', get_option( 'presshub_ai_debug_prompts', '0' ) === '1' );
        if ( ! $debug_enabled ) {
            return;
        }
        // #138: path comes from the helper; a WP_Error (bad PRESSHUB_AI_LOG_DIR) skips the write.
        $log_file = PressHub_AI_Log_Paths::get_file( 'prompts' );
        $stamp    = gmdate( 'Y-m-d H:i:s' );
        $trace_id = class_exists( 'PressHub_AI_Trace' ) ? PressHub_AI_Trace::get_or_create_trace_id() : '';

        // Auto-rotate if > 8MB
        if ( ! is_wp_error( $log_file ) && file_exists( $log_file ) && filesize( $log_file ) > 8 * 1024 * 1024 ) {
            $rotated = $log_file . '.' . gmdate( 'Ymd_His' ) . '.old';
            @rename( $log_file, $rotated ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- failure is handled by the return value.
        }

        $entry = [
            'trace_id'       => $trace_id,
            'timestamp'      => $stamp,
            'endpoint'       => (string) $endpoint,
            'config'         => class_exists( 'PressHub_AI_Secret_Masker' ) ? PressHub_AI_Secret_Masker::mask_text( (string) $meta ) : (string) $meta,
            'system_prompt'  => (string) $sys_prompt,
            'user_prompt'    => (string) $user_prompt,
            'response'       => null !== $response ? (string) $response : null,
            'response_chars' => null !== $response ? strlen( (string) $response ) : 0,
        ];

        $json = wp_json_encode( $entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        if ( false !== $json && ! is_wp_error( $log_file ) ) {
            @file_put_contents( $log_file, $json . "\n", FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- failure is handled by the return value.
        }

        do_action( 'presshub_ai_prompt_log', $endpoint, $sys_prompt, $user_prompt, $response, $meta, $trace_id );
    }
}

class PressHub_AI_API_Client {
    private $api_key;
    private $gemini_api_key;
    private $briefing_tts_api_key;
    private $provider;
    private $provider_id;
    private $model;
    private $temperature;
    private $max_tokens;
    private $timeout;
    private $base_url = '';
    private $headers = [];
    private $module = null;
    private $provider_config = null;
    private $current_action = 'coauthor_draft';
    private $provider_source = '';
    private $model_source = '';

    /**
     * When true, call_provider() will not log to presshub_ai_log_prompts() and will not store
     * a `generic` generation record (Issue #140). Used by endpoints (generate_draft, scorecard,
     * chat, research, briefing, podcast script) that manage their own prompt logging and record
     * their own generation kind, so a call is never recorded twice.
     *
     * @var bool
     */
    public $suppress_provider_prompt_log = false;

    /** Modules whose empty provider and model mean "same as" another module, whose parameters they always use. */
    const MODULE_SAME_AS = [
        'qa'            => 'coauthor',
        'daily_dossier' => 'briefing_text',
        // AI journalist team (#428/#430): every role follows the #411 Research
        // writer row for provider/model unless its own override is set, and
        // always uses the parent's temperature, max tokens and timeout.
        'journalist_editor'           => 'research_writer',
        'journalist_researcher'       => 'research_writer',
        'journalist_investigator'     => 'research_writer',
        'journalist_writer'           => 'research_writer',
        'journalist_fact_checker'     => 'research_writer',
        'journalist_copy_editor'      => 'research_writer',
        'journalist_legal_reviewer'   => 'research_writer',
        'journalist_seo_editor'       => 'research_writer',
    ];

    /** False keeps this client's calls on Standard even when its task is ticked for Flex (a caller someone waits on). */
    public $allow_flex = true;

    /**
     * 2.99.0: extra config keys for the `generic` generation record that
     * call_provider() stores (for example the social copy's prompt_versions).
     *
     * @var array
     */
    public array $generation_record_config = [];

    /**
     * Request-config line for the debug log: mirrors the constructor's
     * option resolution (provider, model, max_tokens) so truncation is
     * diagnosable at a glance (a saved max_tokens option overrides the
     * provider default).
     */
    public static function current_request_meta(): string {
        $provider   = '';
        $model      = '';
        $max_tokens = 0;

        if ( class_exists( 'PressHub_AI_Provider_Store' ) ) {
            $enabled = PressHub_AI_Provider_Store::get_all( true );
            if ( ! empty( $enabled ) && is_array( $enabled ) ) {
                $prov       = $enabled[0];
                $provider   = (string) ( $prov['type'] ?? 'openai' );
                $model      = (string) ( $prov['default_model'] ?? '' );
                $max_tokens = (int) ( $prov['max_tokens'] ?? PressHub_AI_Provider_Defaults::default_max_tokens() );
            }
        }

        // #309 (E1): only Connections; the old flat provider options are gone.
        if ( '' === $provider ) {
            $provider = 'openai';
        }
        if ( $max_tokens <= 0 ) {
            $max_tokens = PressHub_AI_Provider_Defaults::default_max_tokens();
        }

        return 'provider=' . $provider
            . ' model=' . ( '' !== $model ? $model : 'default' )
            . ' max_tokens=' . $max_tokens;
    }

    /**
     * Resolve provider configuration for a specific functional module.
     *
     * Supported modules:
     *   - 'coauthor'
     *   - 'briefing_text'
     *   - 'briefing_podcast'
     *   - 'briefing_memory'
     *   - 'copilot'
     *   - 'tts'
     *
     * Falls back to the first enabled provider in PressHub_AI_Provider_Store
     * or legacy global options if no module-specific provider is configured.
     *
     * @param string $module Module identifier.
     * @return array Resolved provider configuration array.
     */
    public static function resolve_module_config( string $module, bool $quiet = false ): array {
        $module = sanitize_key( $module );

        // #236: Editorial QA runs on the Co-author settings unless its own
        // provider or model is set, and the daily dossier (2.94.1) on the
        // Briefing curator's. Both always use their parent's parameters.
        $prov_module  = $module;
        $model_module = $module;
        $param_module = $module;
        if ( isset( self::MODULE_SAME_AS[ $module ] ) ) {
            $parent       = self::MODULE_SAME_AS[ $module ];
            $has_provider = '' !== trim( (string) get_option( "presshub_ai_{$module}_provider", '' ) );
            $has_model    = '' !== trim( (string) get_option( "presshub_ai_{$module}_model", '' ) );
            $prov_module  = $has_provider ? $module : $parent;
            $model_module = $has_model ? $module : ( $has_provider ? '' : $parent );
            $param_module = $parent;
        }

        // 1. Get module-configured provider ID or engine
        $provider_id     = '';
        $provider_source = '';
        if ( 'tts' === $module || 'podcast_tts' === $module ) {
            $provider_id = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_podcast_tts_provider() : (string) get_option( 'presshub_ai_briefing_podcast_tts_provider', '' );
            if ( '' !== $provider_id ) {
                $provider_source = 'module_option:presshub_ai_briefing_podcast_tts_provider';
            } else {
                $provider_id = (string) get_option( 'presshub_ai_briefing_tts_provider', '' );
                if ( '' !== $provider_id ) {
                    $provider_source = 'module_option:presshub_ai_briefing_tts_provider';
                }
            }
        } else {
            $provider_id = (string) get_option( "presshub_ai_{$prov_module}_provider", '' );
            if ( '' !== $provider_id ) {
                $provider_source = "module_option:presshub_ai_{$prov_module}_provider";
            }
        }
        $provider_id = trim( $provider_id );

        // 2. Fetch provider record from Provider Store
        $provider_record = null;
        if ( '' !== $provider_id ) {
            $provider_record = PressHub_AI_Provider_Store::get( $provider_id );
            if ( null === $provider_record ) {
                $all_providers = PressHub_AI_Provider_Store::get_all( false );
                foreach ( $all_providers as $p ) {
                    if ( ( $p['type'] ?? '' ) === $provider_id || ( $p['id'] ?? '' ) === $provider_id ) {
                        $provider_record = $p;
                        break;
                    }
                }
            }
            if ( null === $provider_record ) {
                $provider_source = '';
            }
        }

        $from_store = true;

        // 3. Fallback to first enabled provider if none configured or not found
        if ( null === $provider_record ) {
            $enabled_providers = PressHub_AI_Provider_Store::get_all( true );
            if ( ! empty( $enabled_providers ) ) {
                if ( 'tts' === $module ) {
                    foreach ( $enabled_providers as $ep ) {
                        if ( 'gemini' === ( $ep['type'] ?? '' ) ) {
                            $provider_record = $ep;
                            break;
                        }
                    }
                } elseif ( 'image_generation' === $module ) {
                    foreach ( $enabled_providers as $ep ) {
                        if ( in_array( $ep['type'] ?? '', [ 'gemini', 'openai' ], true ) ) {
                            $provider_record = $ep;
                            break;
                        }
                    }
                }
                if ( null === $provider_record ) {
                    $provider_record = $enabled_providers[0];
                }
                $provider_source = 'store_fallback:first_enabled_provider';
            }
        }

        // 4. No provider in Connections: the OpenAI defaults (#309 E1: the
        // old presshub_ai_provider option is gone).
        if ( null === $provider_record ) {
            $from_store      = false;
            $provider_record = PressHub_AI_Provider_Store::get_default_provider_record( 'openai' );
            $provider_record['id'] = 'openai';
            $provider_record['api_key'] = self::lookup_provider_key_by_type( (string) ( $provider_record['type'] ?? 'openai' ) );
            $provider_source = 'class_defaults:no_provider';
        }

        $type        = $provider_record['type'] ?? 'openai';
        $provider_id = $provider_record['id'] ?? $type;
        $name        = $provider_record['name'] ?? ucwords( str_replace( [ '_', '-' ], ' ', $type ) );
        $base_url    = $provider_record['base_url'] ?? '';
        $headers     = $provider_record['headers'] ?? [];
        $api_key     = $provider_record['api_key'] ?? '';

        // API key fallback (#237: only Connections; the legacy key options are not read).
        if ( empty( $api_key ) ) {
            $api_key = self::lookup_provider_key_by_type( (string) $type );
        }

        // 5. Model resolution:
        // Module override -> Specific provider ID override -> Provider record default model -> Provider defaults class
        $model        = '';
        $model_source = '';
        if ( 'tts' === $module || 'podcast_tts' === $module ) {
            $opt_tts_model = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_model() : (string) get_option( 'presshub_ai_briefing_tts_model', '' );
            if ( '' !== $opt_tts_model ) {
                $model        = $opt_tts_model;
                $model_source = 'module_override:presshub_ai_briefing_tts_model';
            } elseif ( $from_store && ! empty( $provider_record['default_model'] ) && ( 'gemini' !== $type || false !== strpos( (string) $provider_record['default_model'], 'tts' ) ) ) {
                $model        = $provider_record['default_model'];
                $model_source = "provider_store_default:{$provider_id}";
            }
            // Issue #113: No silent model fallback for TTS in resolve_module_config
        } elseif ( 'image_generation' === $module ) {
            if ( ! empty( $provider_record['default_model'] ) ) {
                $model        = $provider_record['default_model'];
                $model_source = "provider_store_default:{$provider_id}";
            } elseif ( 'openai' === $type ) {
                $model        = 'dall-e-3';
                $model_source = 'module_default:openai_dalle3';
            } else {
                $model        = 'gemini-3.1-flash-image';
                $model_source = 'module_default:gemini_flash_image';
            }
        } else {
            $opt_module_model = '' !== $model_module ? (string) get_option( "presshub_ai_{$model_module}_model", '' ) : '';
            if ( '' !== $opt_module_model ) {
                $model        = $opt_module_model;
                $model_source = "module_override:presshub_ai_{$model_module}_model";
            }

            if ( '' === $model && $provider_id !== $type ) {
                $opt_prov_model = (string) get_option( 'presshub_ai_model_' . $provider_id, '' );
                if ( '' !== $opt_prov_model ) {
                    $model        = $opt_prov_model;
                    $model_source = "provider_id_override:presshub_ai_model_{$provider_id}";
                }
            }

            if ( '' === $model && $from_store && ! empty( $provider_record['default_model'] ) ) {
                $model        = $provider_record['default_model'];
                $model_source = "provider_store_default:{$provider_id}";
            }

            if ( '' === $model ) {
                $model        = PressHub_AI_Provider_Defaults::default_model( $type );
                $model_source = 'class_defaults:PressHub_AI_Provider_Defaults';
            }
        }
        $model = preg_replace( '#^models/#', '', $model );

        if ( ! $quiet && class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info(
                sprintf(
                    '[API Client Resolution] Module: "%s" | Provider: "%s" (%s, ID: %s, source: %s) | Model: "%s" (source: %s)',
                    $module,
                    $name,
                    $type,
                    $provider_id,
                    $provider_source,
                    $model,
                    $model_source
                )
            );
        }

        // 6. Temperature resolution: Module override -> Provider Store record -> Default
        $opt_temp = ( 'tts' === $module )
            ? get_option( 'presshub_ai_briefing_tts_temperature', null )
            : get_option( "presshub_ai_{$param_module}_temperature", null );

        if ( null !== $opt_temp && '' !== $opt_temp ) {
            $temperature = max( 0.0, min( 2.0, (float) $opt_temp ) );
        } elseif ( isset( $provider_record['temperature'] ) ) {
            $temperature = (float) $provider_record['temperature'];
        } else {
            $temperature = PressHub_AI_Provider_Defaults::default_temperature();
        }

        // 7. Max Tokens resolution: Module override -> Provider Store record -> Default
        $opt_tokens = ( 'tts' === $module )
            ? get_option( 'presshub_ai_briefing_tts_max_tokens', null )
            : get_option( "presshub_ai_{$param_module}_max_tokens", null );

        if ( null !== $opt_tokens && '' !== $opt_tokens && (int) $opt_tokens >= 64 ) {
            $max_tokens = min( 65536, (int) $opt_tokens );
        } elseif ( isset( $provider_record['max_tokens'] ) && (int) $provider_record['max_tokens'] >= 64 ) {
            $max_tokens = min( 65536, (int) $provider_record['max_tokens'] );
        } else {
            $max_tokens = PressHub_AI_Provider_Defaults::default_max_tokens();
        }

        // 8. Timeout resolution: Module override -> Provider Store record -> Default
        $opt_timeout = ( 'tts' === $module )
            ? get_option( 'presshub_ai_briefing_tts_timeout', null )
            : get_option( "presshub_ai_{$param_module}_timeout", null );

        if ( null !== $opt_timeout && '' !== $opt_timeout && (int) $opt_timeout >= 10 ) {
            $timeout = max( 10, min( 600, (int) $opt_timeout ) );
        } elseif ( isset( $provider_record['timeout'] ) && (int) $provider_record['timeout'] >= 10 ) {
            $timeout = (int) $provider_record['timeout'];
        } else {
            $timeout = PressHub_AI_Provider_Defaults::default_timeout( $type );
        }

        // 9. Standard headers (#309 E1: the OpenAI organization and the
        // Anthropic API version live on the provider in Connections).
        if ( ! is_array( $headers ) ) {
            $headers = [];
        }
        if ( 'anthropic' === $type && empty( $headers['anthropic-version'] ) ) {
            $headers['anthropic-version'] = self::DEFAULT_ANTHROPIC_VERSION;
        }

        return [
            'module'           => $module,
            'id'               => $provider_id,
            'provider'         => $provider_id,
            'type'             => $type,
            'name'             => $name,
            'api_key'          => $api_key,
            'base_url'         => $base_url,
            'model'            => $model,
            'default_model'    => $model,
            'available_models' => $provider_record['available_models'] ?? [ $model ],
            'temperature'      => $temperature,
            'max_tokens'       => $max_tokens,
            'timeout'          => $timeout,
            'headers'          => $headers,
            'enabled'          => $provider_record['enabled'] ?? true,
            'is_system'        => $provider_record['is_system'] ?? false,
            'provider_source'  => $provider_source,
            'model_source'     => $model_source,
        ];
    }

    /**
     * Constructor.
     *
     * @param string|array|null $module_or_provider Optional module name ('coauthor', 'briefing_text', etc.),
     *                                              provider config array, provider ID string, or null.
     */
    public function __construct( $module_or_provider = null ) {
        if ( is_array( $module_or_provider ) ) {
            $this->set_provider_config( $module_or_provider );
            return;
        }

        if ( is_string( $module_or_provider ) && in_array( $module_or_provider, [ 'coauthor', 'briefing_text', 'daily_dossier', 'briefing_podcast', 'briefing_memory', 'copilot', 'tts', 'podcast_tts', 'image_prompt', 'image_generation', 'qa', 'research_search', 'research_writer', 'journalist_editor', 'journalist_researcher', 'journalist_investigator', 'journalist_writer', 'journalist_fact_checker', 'journalist_copy_editor', 'journalist_legal_reviewer', 'journalist_seo_editor', 'research_orchestrator' ], true ) ) {
            $this->set_module( $module_or_provider );
            return;
        }

        // Check if string is a provider ID configured in Provider Store
        if ( is_string( $module_or_provider ) && '' !== trim( $module_or_provider ) ) {
            $store_prov = PressHub_AI_Provider_Store::get( trim( $module_or_provider ) );
            if ( $store_prov ) {
                if ( empty( $store_prov['provider_source'] ) ) {
                    $store_prov['provider_source'] = 'store_id:' . trim( $module_or_provider );
                }
                if ( empty( $store_prov['model_source'] ) ) {
                    $store_prov['model_source'] = 'provider_store_default:' . trim( $module_or_provider );
                }
                $this->set_provider_config( $store_prov );
                return;
            }
        }

        // No explicit module / ID supplied — Issue #44: route through the
        // Provider Store's first enabled entry (#309 E1: the old
        // presshub_ai_provider option no longer takes precedence; it is gone).
        if ( class_exists( 'PressHub_AI_Provider_Store' ) ) {
            $enabled = PressHub_AI_Provider_Store::get_all( true );
            if ( ! empty( $enabled ) && is_array( $enabled ) ) {
                $first_prov = $enabled[0];
                if ( empty( $first_prov['provider_source'] ) ) {
                    $first_prov['provider_source'] = 'store_fallback:first_enabled_provider';
                }
                if ( empty( $first_prov['model_source'] ) ) {
                    $first_prov['model_source'] = 'provider_store_default:' . ( $first_prov['id'] ?? $first_prov['type'] );
                }
                $this->set_provider_config( $first_prov );

                if ( empty( $this->briefing_tts_api_key ) ) {
                    $this->briefing_tts_api_key = $this->gemini_api_key;
                }
                return;
            }
        }

        // A provider type named by the caller, or the OpenAI defaults (#309 E1:
        // the old flat provider options are gone; Connections holds the rest).
        $this->provider = ( is_string( $module_or_provider ) && ! empty( $module_or_provider ) )
            ? $module_or_provider
            : 'openai';

        $this->provider_source = 'class_defaults:no_provider';
        $this->model_source    = 'class_defaults:PressHub_AI_Provider_Defaults';

        // #237: keys come from Connections only (the provider of this type).
        $this->api_key              = self::lookup_provider_key_by_type( (string) $this->provider );
        $this->gemini_api_key       = self::lookup_provider_key_by_type( 'gemini' );
        $this->briefing_tts_api_key = $this->gemini_api_key;

        $this->model       = $this->resolve_model( $this->provider );
        $this->temperature = PressHub_AI_Provider_Defaults::default_temperature();
        $this->max_tokens  = PressHub_AI_Provider_Defaults::default_max_tokens();
        $this->timeout     = PressHub_AI_Provider_Defaults::default_timeout( $this->provider );

        $configured = PressHub_AI_Provider_Store::get( $this->provider );
        if ( $configured ) {
            $this->provider_source = 'provider_store:' . $this->provider;
            $this->base_url = $configured['base_url'] ?? '';
            $this->headers  = $configured['headers'] ?? [];
            if ( ! empty( $configured['api_key'] ) ) {
                $this->api_key = $configured['api_key'];
            }
            if ( isset( $configured['temperature'] ) ) {
                $this->temperature = (float) $configured['temperature'];
            }
            if ( isset( $configured['max_tokens'] ) ) {
                $this->max_tokens = (int) $configured['max_tokens'];
            }
            if ( isset( $configured['timeout'] ) ) {
                $this->timeout = (int) $configured['timeout'];
            }
            if ( ! empty( $configured['default_model'] ) ) {
                $this->model = $configured['default_model'];
            }
        }
    }

    /**
     * Issue #44 diagnostic helper.
     *
     * Records a 'no_api_key' dispatch attempt in the token-log activity
     * table so admins can see why a request never went out, instead of
     * being left to wonder why no row was logged at all. Best-effort:
     * silently no-ops when the logger class is not loaded (isolated unit
     * tests).
     *
     * @param string $action Logical action name, e.g. 'coauthor_draft'.
     */
    private function log_missing_api_key( string $action ): void {
        if ( ! class_exists( 'PressHub_AI_Token_Logger' ) ) {
            return;
        }
        $provider = (string) ( $this->provider ?? '' );
        $model    = (string) ( $this->model ?? '' );
        PressHub_AI_Token_Logger::log_dispatch_error(
            $action,
            $provider,
            $model,
            'no_api_key',
            array(
                'stage'           => 'pre_dispatch',
                'request_action'  => $this->current_action,
                'has_api_key'     => ! empty( $this->api_key ),
            )
        );
    }

    /**
     * Set the current functional module context on this API client.
     *
     * @param string $module 'coauthor'|'briefing_text'|'briefing_podcast'|'copilot'|'tts'
     * @return self
     */
    public function set_module( string $module ): self {
        $this->module = $module;
        $config = self::resolve_module_config( $module );
        $this->set_provider_config( $config );
        $this->provider_source = $config['provider_source'] ?? '';
        $this->model_source    = $config['model_source'] ?? '';

        if ( 'tts' === $module || 'podcast_tts' === $module ) {
            $this->current_action = 'podcast_audio';
        } elseif ( 'briefing_podcast' === $module ) {
            $this->current_action = 'podcast_script';
        } elseif ( 'briefing_memory' === $module ) {
            $this->current_action = 'briefing_memory';
        } elseif ( 'briefing_text' === $module ) {
            $this->current_action = 'briefing_curation';
        } elseif ( 'daily_dossier' === $module ) {
            $this->current_action = 'daily_dossier';
        } elseif ( 'coauthor' === $module || 'qa' === $module ) {
            $this->current_action = 'coauthor_draft';
        } elseif ( 'copilot' === $module ) {
            $this->current_action = 'copilot_chat';
        }

        if ( empty( $this->gemini_api_key ) ) {
            $this->gemini_api_key = self::lookup_provider_key_by_type( 'gemini' );
        }
        if ( empty( $this->briefing_tts_api_key ) ) {
            $this->briefing_tts_api_key = $this->gemini_api_key;
        }
        return $this;
    }

    /**
     * Get the active module context, if any.
     *
     * @return string|null
     */
    public function get_module(): ?string {
        return $this->module;
    }

    /**
     * Set provider configuration directly on this API client.
     *
     * @param array $config Provider configuration record.
     * @return self
     */
    public function set_provider_config( array $config ): self {
        $this->provider_config = $config;
        $this->provider        = $config['type'] ?? ( $config['provider'] ?? 'openai' );
        $this->provider_id     = $config['id'] ?? ( $config['provider'] ?? $this->provider );
        $this->api_key         = $config['api_key'] ?? '';
        $this->provider_source = $config['provider_source'] ?? ( $this->provider_source ?: 'custom_config' );
        $this->model_source    = $config['model_source'] ?? ( $this->model_source ?: 'custom_config' );

        // If API key is empty or masked, attempt to lookup saved record.
        if ( ( empty( $this->api_key ) || false !== strpos( $this->api_key, '•' ) ) && ! empty( $config['id'] ) ) {
            if ( class_exists( 'PressHub_AI_Provider_Store' ) ) {
                $saved = PressHub_AI_Provider_Store::get( (string) $config['id'] );
                if ( ! empty( $saved['api_key'] ) ) {
                    $this->api_key = $saved['api_key'];
                }
            }
        }

        // If still empty, another Connections provider of the same type (#237:
        // the legacy key options are no longer read).
        if ( empty( $this->api_key ) || false !== strpos( $this->api_key, '•' ) ) {
            $this->api_key = self::lookup_provider_key_by_type( (string) $this->provider );
        }

        $this->model           = ! empty( $config['model'] ) ? $config['model'] : ( $config['default_model'] ?? '' );
        $this->model           = preg_replace( '#^models/#', '', $this->model );
        $this->temperature     = isset( $config['temperature'] ) ? (float) $config['temperature'] : PressHub_AI_Provider_Defaults::default_temperature();
        $this->max_tokens      = isset( $config['max_tokens'] ) ? (int) $config['max_tokens'] : PressHub_AI_Provider_Defaults::default_max_tokens();
        $this->timeout         = isset( $config['timeout'] ) ? (int) $config['timeout'] : PressHub_AI_Provider_Defaults::default_timeout( $this->provider );
        $this->base_url        = $config['base_url'] ?? '';
        $this->headers         = $config['headers'] ?? [];

        if ( 'gemini' === $this->provider ) {
            $this->gemini_api_key = $this->api_key;
        }
        return $this;
    }

    /**
     * Get the resolved provider slug or type.
     *
     * @return string
     */
    public function get_provider(): string {
        return (string) ( $this->provider ?? '' );
    }

    /**
     * Get the resolved provider ID.
     *
     * @return string
     */
    public function get_provider_id(): string {
        return (string) ( $this->provider_id ?? $this->provider ?? '' );
    }

    /**
     * Get the resolved model name.
     *
     * @return string
     */
    public function get_model(): string {
        return (string) ( $this->model ?? '' );
    }

    /**
     * Get the source identifier for how the provider was resolved.
     *
     * @return string
     */
    public function get_provider_source(): string {
        return (string) $this->provider_source;
    }

    /**
     * Get the source identifier for how the model was resolved.
     *
     * @return string
     */
    public function get_model_source(): string {
        return (string) $this->model_source;
    }

    /**
     * Diagnostic request-metadata string reflecting this client's resolved
     * configuration and resolution source.
     *
     * @return string e.g. "provider=gemini provider_id=gemini-main model=gemini-3.1-flash-lite [source: provider_store_default:gemini-main] max_tokens=16384"
     */
    public function get_request_meta(): string {
        $provider    = (string) ( $this->provider ?? 'openai' );
        $provider_id = (string) ( $this->provider_id ?? $provider );
        $model       = (string) ( $this->model ?? 'default' );
        $max_tokens  = (int) ( $this->max_tokens ?? PressHub_AI_Provider_Defaults::default_max_tokens() );
        $model_src   = (string) $this->model_source;

        $source_part = '' !== $model_src ? " [source: {$model_src}]" : '';

        return sprintf(
            'provider=%s provider_id=%s model=%s%s max_tokens=%d',
            $provider,
            $provider_id,
            $model,
            $source_part,
            $max_tokens
        );
    }

    /**
     * Resolved sampling temperature of this client instance.
     *
     * @return float
     */
    public function get_temperature(): float {
        return (float) ( $this->temperature ?? 0.0 );
    }

    /**
     * Resolved max output tokens of this client instance.
     *
     * @return int
     */
    public function get_max_tokens(): int {
        return (int) ( $this->max_tokens ?? PressHub_AI_Provider_Defaults::default_max_tokens() );
    }

    /**
     * Resolved request timeout (seconds) of this client instance.
     *
     * @return int
     */
    public function get_timeout(): int {
        return (int) ( $this->timeout ?? 0 );
    }

    /**
     * Find an unmasked API key from the Provider Store by `type` field.
     *
     * Issue #43 cross-cutting hydration needs the Gemini record's
     * API key even when the first enabled Provider Store record is a
     * different provider — but Provider Store IDs are not stable
     * across migrations (e.g. `gemini-main` vs `gemini`), so a direct
     * `PressHub_AI_Provider_Store::get( 'gemini' )` call would silently
     * return null. This helper iterates every record and matches on
     * the stable `type` field instead.
     *
     * Returns an empty string when no record matches OR the matched
     * record's key is masked (`•`) so callers can fall through to
     * legacy option lookups.
     *
     * @param string $type Provider type slug ('gemini', 'openai', 'anthropic', etc.)
     * @return string Unmasked API key, or '' when not found / masked.
     */
    public static function lookup_provider_key_by_type( string $type ): string {
        if ( ! class_exists( 'PressHub_AI_Provider_Store' ) ) {
            return '';
        }
        $records = PressHub_AI_Provider_Store::get_all( false );
        foreach ( $records as $record ) {
            if ( ! is_array( $record ) ) {
                continue;
            }
            if ( ( $record['type'] ?? '' ) !== $type ) {
                continue;
            }
            $candidate = (string) ( $record['api_key'] ?? '' );
            if ( '' === $candidate || false !== strpos( $candidate, '•' ) ) {
                continue;
            }
            return $candidate;
        }
        return '';
    }

    /**
     * Get the active provider configuration array.
     *
     * @return array|null
     */
    public function get_provider_config(): ?array {
        return $this->provider_config;
    }

    /**
     * Set action trigger context for token and activity logging.
     *
     * @param string $action Action identifier (e.g. 'coauthor_draft', 'copilot_chat', 'briefing_curation').
     * @return self
     */
    public function set_action( string $action ): self {
        $this->current_action = sanitize_key( $action ) ?: sanitize_text_field( $action );
        return $this;
    }

    /**
     * Get active action trigger context.
     *
     * @return string
     */
    public function get_action(): string {
        return $this->current_action ?: 'coauthor_draft';
    }

    /** anthropic-version header when the provider in Connections sets none. */
    const DEFAULT_ANTHROPIC_VERSION = '2023-06-01';

    /** The anthropic-version of the current provider (#309 E1). */
    private function anthropic_version(): string {
        $version = is_array( $this->headers ) ? trim( (string) ( $this->headers['anthropic-version'] ?? '' ) ) : '';
        return '' !== $version ? $version : self::DEFAULT_ANTHROPIC_VERSION;
    }

    /**
     * The provider's default model (#309 E1: the old per-provider model
     * options are gone; a provider's model is set in Connections).
     *
     * A leading 'models/' path fragment is stripped (Low-17) so users can
     * paste full model paths like 'models/gemini-2.0-flash' without the
     * request URL ending up as '/models/models/gemini-2.0-flash:...'.
     */
    private function resolve_model( $provider ): string {
        return preg_replace( '#^models/#', '', PressHub_AI_Provider_Defaults::default_model( $provider ) );
    }

    /**
     * Test the connection for a specific provider (defaults to the active
     * one). Re-snapshots the target provider's config so testing a
     * non-active provider uses its own model/tuning.
     *
     * @param string|null $provider openai|anthropic|gemini|custom provider ID
     */
    public function test_connection( $provider = null ) {
        $this->current_action = 'custom_test';
        if ( ! empty( $provider ) ) {
            $prov_record = PressHub_AI_Provider_Store::get( $provider );
            if ( null === $prov_record ) {
                $all_provs = PressHub_AI_Provider_Store::get_all( false );
                foreach ( $all_provs as $p ) {
                    if ( ( $p['type'] ?? '' ) === $provider || ( $p['id'] ?? '' ) === $provider ) {
                        $prov_record = $p;
                        break;
                    }
                }
            }
            if ( $prov_record ) {
                $this->set_provider_config( $prov_record );
            } else {
                if ( ! in_array( $provider, [ 'openai', 'anthropic', 'gemini' ], true ) ) {
                    $provider = 'openai';
                }
                $this->provider    = $provider;
                // #237: no Connections provider of this type, so no key.
                $this->api_key     = self::lookup_provider_key_by_type( $provider );
                $this->model       = $this->resolve_model( $provider );
                $this->temperature = PressHub_AI_Provider_Defaults::default_temperature();
                $this->max_tokens  = PressHub_AI_Provider_Defaults::default_max_tokens();
                $this->timeout     = PressHub_AI_Provider_Defaults::default_timeout( $provider );
            }
        }

        if ( empty( $this->api_key ) && 'ollama_local' !== $this->provider ) {
            // Issue #44: log the missing-key state before returning.
            $this->log_missing_api_key( 'custom_test' );
            return new WP_Error( 'no_api_key', __( 'API key is missing.', 'presshub-ai-editor' ) );
        }

        $is_tts = ( false !== stripos( (string) $this->model, 'tts' ) || false !== stripos( (string) $this->model, 'audio' ) );
        if ( $is_tts ) {
            $speech_res = $this->synthesize_speech_via_gemini( 'Hello', 'Kore', true, 'natural' );
            if ( is_wp_error( $speech_res ) ) {
                return $speech_res;
            }
            return __( 'Speech API Connection Successful! (Audio generated)', 'presshub-ai-editor' );
        }

        $sys  = 'You are a test bot.';
        $user = 'Reply with exactly the word "Hello" and nothing else.';
        return $this->call_provider( $sys, $user, false, [] );
    }

    public function generate_draft( $sources, $instructions, $uploaded_files = [], $preset_slug = '', int $post_id = 0 ) {
        $this->current_action = 'coauthor_draft';
        if ( empty( $this->api_key ) ) {
            // Issue #44: log the missing-key state before returning so the
            // operator can see *why* the request never went out.
            $this->log_missing_api_key( 'coauthor_draft' );
            return new WP_Error( 'no_api_key', __( 'API key is missing.', 'presshub-ai-editor' ) );
        }

        $sys_prompt = apply_filters( 'presshub_ai_draft_system_prompt', __( 'You are a professional AI journalist.', 'presshub-ai-editor' ) );

        // Per-author instruction presets (2026-08-15 design §3): the
        // resolver returns at most ONE instruction text to append, or null
        // when no preset applies (unknown/disabled/empty preset, '__none__'
        // sentinel, endpoint gating, or no presets configured). The default
        // '' falls back to the author's own default preset — backward
        // compatible with the pre-preset 3-arg call.
        //
        // C-3 composition order: the filter above runs on the BASE prompt
        // FIRST (so hooks that fully replace the string no longer drop the
        // author's preset), the resolved preset is appended AFTER it, and
        // the presshub_ai_composed_system_prompt filter below sees the
        // final composed string. Legacy contract for
        // presshub_ai_draft_system_prompt: hooks receive the base prompt;
        // use string concatenation (or the composed filter) to affect the
        // preset-augmented prompt.
        $preset = PressHub_AI_Preset_Resolver::resolve_for_user(
            get_current_user_id(),
            'draft',
            $preset_slug
        );
        if ( $preset !== null ) {
            $sys_prompt .= "\n\n" . $preset;
        }

        $sys_prompt = apply_filters( 'presshub_ai_composed_system_prompt', $sys_prompt );

        // URL sourcing (2026-08-16): models cannot browse URLs — fetch and
        // extract each source URL server-side so the article text actually
        // reaches the model (presshub_ai_fetch_urls option / filter).
        $sources = PressHub_AI_URL_Fetcher::process_sources( $sources, $this->get_action() );

        $user_prompt = "Write a news article draft based on the following sources.\n\nSources:\n" . $sources . "\n\nInstructions:\n" . $instructions
            . "\n\nFormat the draft as clean HTML for a WordPress post: use <h2> for section headings, <p> for paragraphs and <strong> for emphasis. Do NOT use Markdown syntax (no **, ## or *), and do NOT wrap the output in code fences.";
        $user_prompt = apply_filters( 'presshub_ai_draft_user_prompt', $user_prompt, $sources, $instructions );

        $gen_t0 = self::begin_generation_record();
        $this->suppress_provider_prompt_log = true;
        $result = $this->call_provider( $sys_prompt, $user_prompt, false, $uploaded_files );
        $this->suppress_provider_prompt_log = false;
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            PressHub_AI_Knowledge_Cuts::forget_material( $this->get_action() ); // taken by the call, or the call never ran
        }

        // Issue #140 - generation record with the raw provider response (before Markdown conversion).
        self::finish_generation_record(
            $gen_t0,
            'coauthor_draft',
            $this,
            $sys_prompt,
            $user_prompt,
            $result,
            [
                'post_id' => $post_id,
                'config'  => [ 'preset_id' => (string) $preset_slug ],
                'inputs'  => [
                    'uploaded_files' => array_map(
                        static function ( $file ) {
                            return is_string( $file ) ? basename( $file ) : '';
                        },
                        array_values( (array) $uploaded_files )
                    ),
                ],
            ]
        );

        // 1.2.9: models often return Markdown — convert to clean HTML so
        // the inserted draft renders properly in the WordPress editor.
        if ( ! is_wp_error( $result ) ) {
            $result = PressHub_AI_Markdown::to_html( $result );
        }

        presshub_ai_log_prompts( 'draft', $sys_prompt, $user_prompt, is_wp_error( $result ) ? 'ERROR: ' . $result->get_error_message() : $result, self::current_request_meta() );

        return $result;
    }

    public function generate_scorecard( $content, string $prompt_template = '', int $post_id = 0 ) {
        $this->current_action = 'coauthor_scorecard';
        if ( empty( $this->api_key ) ) {
            // Issue #44: log the missing-key state before returning.
            $this->log_missing_api_key( 'coauthor_scorecard' );
            return new WP_Error( 'no_api_key', __( 'API key is missing.', 'presshub-ai-editor' ) );
        }

        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }

        $sys_prompt = PressHub_AI_Prompt_Loader::get_scorecard_system_prompt();
        $sys_prompt = apply_filters( 'presshub_ai_scorecard_system_prompt', $sys_prompt );

        if ( '' === trim( $prompt_template ) ) {
            if ( class_exists( 'PressHub_AI_Settings_Storage' ) ) {
                $prompt_template = PressHub_AI_Settings_Storage::get_qa_article_prompt();
            } else {
                $prompt_template = PressHub_AI_Prompt_Loader::get_article_qa_prompt();
            }
        }

        if ( '' === trim( $prompt_template ) ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( 'Missing required scorecard prompt template' );
            }
            return new WP_Error( 'missing_scorecard_prompt', __( 'Scorecard prompt template is missing or unreadable.', 'presshub-ai-editor' ) );
        }

        if ( false !== strpos( $prompt_template, '{content}' ) ) {
            $user_prompt = str_replace( '{content}', (string) $content, $prompt_template );
        } else {
            $user_prompt = rtrim( $prompt_template ) . "\n\nDraft:\n" . (string) $content;
        }
        $user_prompt = apply_filters( 'presshub_ai_scorecard_user_prompt', $user_prompt, $content );

        $gen_t0 = self::begin_generation_record();
        $this->suppress_provider_prompt_log = true;
        $result = $this->call_provider( $sys_prompt, $user_prompt, true, [] );
        $this->suppress_provider_prompt_log = false;
        // Issue #140 - generation record (raw provider response, before JSON parsing).
        self::finish_generation_record( $gen_t0, 'scorecard', $this, $sys_prompt, $user_prompt, $result, [ 'post_id' => $post_id ] );
        presshub_ai_log_prompts( 'scorecard', $sys_prompt, $user_prompt, is_wp_error( $result ) ? 'ERROR: ' . $result->get_error_message() : $result, self::current_request_meta() );
        
        if ( is_wp_error( $result ) ) return $result;
        
        $result = preg_replace('/```json\s*/', '', $result);
        $result = preg_replace('/```\s*/', '', $result);
        
        $decoded = json_decode( $result, true );
        if ( $decoded && isset( $decoded['score'] ) ) {
            return $decoded;
        }
        
        return new WP_Error( 'json_error', __( 'Failed to parse scorecard JSON.', 'presshub-ai-editor' ) );
    }

    /**
     * JSON call for the SEO / media-metadata helpers (PressHub_AI_SEO), stored as
     * an `seo` generation record linked to the post instead of a generic one.
     *
     * @return string|WP_Error Raw provider reply.
     */
    public function call_seo_json( string $sys_prompt, string $user_prompt, string $action, int $post_id = 0 ) {
        $this->current_action = $action;
        if ( empty( $this->api_key ) ) {
            $this->log_missing_api_key( $action );
            return new WP_Error( 'no_api_key', __( 'API key is missing.', 'presshub-ai-editor' ) );
        }
        $gen_t0 = self::begin_generation_record();
        $this->suppress_provider_prompt_log = true;
        $result = $this->call_provider( $sys_prompt, $user_prompt, true, [], 0.2 );
        $this->suppress_provider_prompt_log = false;
        self::finish_generation_record( $gen_t0, 'seo', $this, $sys_prompt, $user_prompt, $result, [ 'post_id' => $post_id ] );
        presshub_ai_log_prompts( $action, $sys_prompt, $user_prompt, is_wp_error( $result ) ? 'ERROR: ' . $result->get_error_message() : $result, $this->get_request_meta() );
        return $result;
    }

    public function classify_intent( $prompt ) {
        $this->current_action = 'classify_intent';
        $sys_prompt = __( "You are an orchestrator routing user prompts to specialized tools. Classify the user prompt into exactly one of these lowercase strings: 'chat' or 'research'.\n- 'chat': Normal Q&A, general questions, writing suggestions, conversations.\n- 'research': Comprehensive synthesis, deep analysis, research on a topic, or requests for a deep investigation.\nOutput ONLY the lowercase classification string (e.g. 'chat' or 'research') and absolutely nothing else.", 'presshub-ai-editor' );
        $sys_prompt = apply_filters( 'presshub_ai_classify_intent_prompt', $sys_prompt );

        // Route through the user's configured provider so classifier cost
        // and behaviour match the rest of the system. Falls back to the
        // default provider if none is configured. Temperature is locked to
        // 0.0 for deterministic classification.
        $result = $this->call_provider( $sys_prompt, $prompt, false, [], 0.0 );
        if ( is_wp_error( $result ) ) {
            return 'chat'; // Default fallback
        }

        $classified = preg_replace( '/[\`"\'\.]/', '', trim( strtolower( $result ) ) );
        // Basic validation
        if ( in_array( $classified, [ 'chat', 'research' ], true ) ) {
            return $classified;
        }
        return 'chat';
    }

    /**
     * Shared media-sideload helper used by every code path that needs to
     * attach an externally produced asset (image or audio) to a post.
     *
     * Writes $data to a fresh tmp file, requires the wp-admin media
     * helpers, sideloads via media_handle_sideload(), unlinks the tmp
     * file, and returns ['id' => $media_id, 'url' => $attachment_url]
     * on success or a WP_Error on failure. WP_Error propagates untouched
     * so callers can decide how to surface it.
     *
     * @param string $filename Filename for the new attachment (must
     *                         include extension; wp_check_filetype
     *                         relies on it).
     * @param string $data     Raw bytes to write into the tmp file.
     *                         Caller is responsible for any prior
     *                         base64 / JSON decoding.
     * @param int    $post_id  Post to attach the media to (0 = no parent).
     * @param string $title    Title for the new attachment.
     * @return array|WP_Error  ['id' => int, 'url' => string] or WP_Error.
     */
    private function sideload_media( $filename, $data, $post_id, $title ) {
        $filepath = get_temp_dir() . $filename;
        file_put_contents( $filepath, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writes a plugin-owned log, cache or export file.

        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';

        $file_array = [
            'name'     => $filename,
            'tmp_name' => $filepath,
        ];

        $media_id = media_handle_sideload( $file_array, $post_id, $title );
        @unlink( $filepath ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- failure is handled by the return value.

        if ( is_wp_error( $media_id ) ) {
            return $media_id;
        }

        return [
            'id'  => $media_id,
            'url' => wp_get_attachment_url( $media_id ),
        ];
    }

    /**
     * Analyze article content and generate a descriptive, realistic editorial image prompt.
     *
     * @param string $content Article content or summary.
     * @param string $title    Optional article title or headline.
     * @param string $template Optional drafting template chosen in the Featured Image Studio
     *                         (may be edited). Empty uses the Settings analysis prompt.
     * @param string $template_id Id of the chosen template; picks the matching system prompt.
     * @return string|WP_Error Generated image prompt string on success, WP_Error on failure.
     */
    public function analyze_article_for_image_prompt( string $content, string $title = '', string $template = '', string $template_id = '' ) {
        $this->current_action = 'generate_image_prompt';
        $client = new self( 'image_prompt' );
        // The call runs on $client, so the action goes there too. Without it the
        // call ran as coauthor_draft and got the co-author's full policy fiches
        // and agenda instead of the image prompt's short agenda.
        $client->set_action( 'generate_image_prompt' );

        if ( ! class_exists( 'PressHub_AI_Image_Prompt_Templates' ) ) {
            require_once __DIR__ . '/class-image-prompt-templates.php';
        }

        if ( '' === trim( $template ) ) {
            $template_id = PressHub_AI_Image_Prompt_Templates::DEFAULT_ID;
            $template    = class_exists( 'PressHub_AI_Settings_Storage' )
                ? PressHub_AI_Settings_Storage::get_image_analysis_prompt()
                : '';

            if ( empty( $template ) && class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
                try {
                    $template = PressHub_AI_Prompt_Loader::load( 'article_image_analysis_prompt.txt' );
                } catch ( Throwable $t ) {
                }
            }
        }

        if ( empty( $template ) ) {
            return new WP_Error( 'missing_template', __( 'Image analysis prompt template is missing.', 'presshub-ai-editor' ) );
        }

        // Strip HTML and clamp excessively long text to protect token budgets
        $clean_content = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $content ) : strip_tags( $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback for when WordPress is not loaded (unit tests), or plain tag removal where wp_strip_all_tags() would also drop content.
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            // Always called, so a text that fits drops an earlier note.
            $clean_content = PressHub_AI_Knowledge_Cuts::clip_material( 'generate_image_prompt', $clean_content, 8000, __( 'Article text', 'presshub-ai-editor' ), '...' );
        } elseif ( mb_strlen( $clean_content ) > 8000 ) {
            $clean_content = mb_substr( $clean_content, 0, 8000 ) . '...';
        }

        $user_prompt = PressHub_AI_Image_Prompt_Templates::render( $template, $title, $clean_content );
        $sys_prompt  = PressHub_AI_Image_Prompt_Templates::system_prompt_for( '' === $template_id ? PressHub_AI_Image_Prompt_Templates::DEFAULT_ID : $template_id );

        $result = $client->call_provider( $sys_prompt, $user_prompt, false, [], 0.3 );
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            PressHub_AI_Knowledge_Cuts::forget_material( 'generate_image_prompt' ); // taken by the call, or the call never ran
        }
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        $clean_result = trim( (string) $result );
        $clean_result = trim( $clean_result, "\"'`" );
        if ( preg_match( '/^```(?:markdown|text)?\s*(.*?)\s*```$/is', $clean_result, $m ) ) {
            $clean_result = trim( $m[1] );
        }

        return $clean_result;
    }

    /**
     * Synthesize an editorial featured image using the configured AI image generation provider.
     *
     * @param string $prompt       Visual prompt description.
     * @param string $aspect_ratio Desired aspect ratio ('16:9', '1:1', '4:3'). Defaults to settings option.
     * @param int    $post_id      Optional post ID to attach the image to.
     * @param array  $context      Optional article context for the Media Library metadata:
     *                             ['title' => string, 'content' => string]. When omitted it is
     *                             read from $post_id (post text, or the podcast script).
     *                             'ai_metadata' => false skips the metadata LLM call and builds
     *                             it from 'description' (the image's own plan text) instead.
     *                             #575: 'template_id', 'source_kind' (featured, tiktok_short,
     *                             post_images), 'action' (generate_featured_image,
     *                             generate_short_image, generate_social_image) and 'style'
     *                             are stored on the attachment and used for Usage & logs.
     * @return array|WP_Error Array with 'id', 'url', 'prompt' on success, WP_Error on failure.
     */
    public function generate_featured_image( string $prompt, string $aspect_ratio = '', int $post_id = 0, array $context = [] ) {
        $t0     = self::begin_generation_record();
        $trace  = [];
        $result = $this->run_featured_image_generation( $prompt, $aspect_ratio, $post_id, $trace, $context );
        $action = isset( $trace['action'] ) && is_string( $trace['action'] ) ? $trace['action'] : 'generate_featured_image';
        $this->record_image_generation( $t0, $action, $prompt, $result, $post_id, $trace );
        return $result;
    }

    /** Source kind of a generated image (#575): featured, tiktok_short or post_images. */
    private static function resolve_image_source_kind( array $context ): string {
        $source = isset( $context['source_kind'] ) && is_scalar( $context['source_kind'] ) ? (string) $context['source_kind'] : '';
        $source = function_exists( 'sanitize_key' ) ? sanitize_key( $source ) : strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $source ) );
        return in_array( $source, [ 'featured', 'tiktok_short', 'post_images' ], true ) ? $source : 'featured';
    }

    /** Template id stored on a generated image: context, post studio template, source default. */
    private static function resolve_image_template_id( array $context, string $source_kind, int $post_id ): string {
        $template_id = isset( $context['template_id'] ) && is_scalar( $context['template_id'] ) ? trim( (string) $context['template_id'] ) : '';
        if ( '' === $template_id && 'featured' === $source_kind && $post_id > 0 && function_exists( 'get_post_meta' ) ) {
            $template_id = trim( (string) get_post_meta( $post_id, '_presshub_ai_image_template', true ) );
        }
        $template_id = function_exists( 'sanitize_key' ) ? sanitize_key( $template_id ) : strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $template_id ) );
        if ( '' === $template_id ) {
            if ( 'tiktok_short' === $source_kind ) {
                return 'short';
            }
            if ( 'post_images' === $source_kind ) {
                return 'post_image';
            }
            return 'editorial_photo';
        }
        return $template_id;
    }

    /** Usage & logs action of a generated image: featured, short or social post. */
    private static function resolve_image_log_action( array $context, string $source_kind ): string {
        $allowed  = [ 'generate_featured_image', 'generate_short_image', 'generate_social_image' ];
        $explicit = isset( $context['action'] ) && is_scalar( $context['action'] ) ? (string) $context['action'] : '';
        if ( in_array( $explicit, $allowed, true ) ) {
            return $explicit;
        }
        if ( 'post_images' === $source_kind ) {
            return 'generate_social_image';
        }
        if ( 'tiktok_short' === $source_kind ) {
            return 'generate_short_image';
        }
        return 'generate_featured_image';
    }

    /**
     * Style identity stored on a generated image (#575): the template id for featured
     * images, or the sha256 of the normalized exact style string for Shorts/social.
     */
    private static function resolve_image_style_hash( array $context, string $source_kind, string $template_id ): string {
        if ( 'featured' === $source_kind ) {
            return $template_id;
        }
        $style = isset( $context['style'] ) && is_scalar( $context['style'] ) ? (string) $context['style'] : '';
        $style = trim( (string) preg_replace( '/\s+/u', ' ', $style ) );
        $style = function_exists( 'mb_strtolower' ) ? mb_strtolower( $style, 'UTF-8' ) : strtolower( $style );
        return hash( 'sha256', $style );
    }

    /**
     * Issue #140: store an `image_generation` generation record and link it to the
     * created attachment and its parent post. The record's user prompt is the image
     * prompt exactly as sent; there is no system prompt for image endpoints.
     *
     * @param float          $t0      begin_generation_record() value.
     * @param string         $action  config.action.
     * @param string         $prompt  Image prompt as sent.
     * @param array|WP_Error $result  Result of the generation.
     * @param int            $post_id Parent post (0 when none).
     * @param array          $trace   Resolved request details collected by the generation method.
     */
    private function record_image_generation( float $t0, string $action, string $prompt, $result, int $post_id, array $trace ): void {
        $attachment_id = ( is_array( $result ) && isset( $result['id'] ) ) ? (int) $result['id'] : 0;
        $outcome       = $result;
        if ( is_array( $result ) ) {
            $outcome = sprintf( 'Image generated successfully (ID: %d, URL: %s)', $attachment_id, (string) ( $result['url'] ?? '' ) );
            if ( ! empty( $trace['placeholder_reason'] ) ) {
                $outcome = new WP_Error( 'image_placeholder', (string) $trace['placeholder_reason'] );
            }
        }
        $client_for_config = isset( $trace['client'] ) && is_object( $trace['client'] ) ? $trace['client'] : $this;
        $record_id = self::finish_generation_record(
            $t0,
            'image_generation',
            $client_for_config,
            '',
            $prompt,
            $outcome,
            [
                'post_id' => $post_id,
                'config'  => array_filter(
                    [
                        'action'        => $action,
                        'provider_type' => (string) ( $trace['type'] ?? '' ),
                        'model'         => (string) ( $trace['model'] ?? '' ),
                        'aspect_ratio'  => (string) ( $trace['aspect_ratio'] ?? '' ),
                    ],
                    static function ( $value ) {
                        return '' !== $value;
                    }
                ),
                'inputs'  => [
                    'attachment_id'  => $attachment_id,
                    'attachment_url' => is_array( $result ) ? (string) ( $result['url'] ?? '' ) : '',
                    'parent_post_id' => $post_id,
                ],
            ]
        );
        if ( $record_id > 0 && $attachment_id > 0 && class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            PressHub_AI_Generation_Recorder::attach_to_post( $attachment_id, $record_id );
        }
    }

    /**
     * Generation body for generate_featured_image(). Fills $trace with the resolved
     * request details (client, provider type, model, aspect ratio) for the record.
     */
    private function run_featured_image_generation( string $prompt, string $aspect_ratio, int $post_id, array &$trace, array $context = [] ) {
        $this->current_action = 'generate_image';
        $client = new self( 'image_generation' );
        $trace['client'] = $client;

        // Resolve source/template/action before any early return so failed attempts
        // (for example a missing API key) still carry the split action in the record.
        $source_kind = self::resolve_image_source_kind( $context );
        $template_id = self::resolve_image_template_id( $context, $source_kind, $post_id );
        $action      = self::resolve_image_log_action( $context, $source_kind );
        $style_hash  = self::resolve_image_style_hash( $context, $source_kind, $template_id );
        $trace['source_kind'] = $source_kind;
        $trace['template_id'] = $template_id;
        $trace['style_hash']  = $style_hash;
        $trace['action']      = $action;

        if ( empty( $client->api_key ) ) {
            $client->log_missing_api_key( 'generate_image' );
            return new WP_Error( 'no_api_key', __( 'No API key configured for AI image generation provider.', 'presshub-ai-editor' ) );
        }

        if ( empty( $aspect_ratio ) && class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            $aspect_ratio = PressHub_AI_Settings_Storage::get_image_aspect_ratio();
        }
        if ( empty( $aspect_ratio ) ) {
            $aspect_ratio = '16:9';
        }

        $type  = $client->provider_config['type'] ?? $client->provider;
        $model = $client->model;
        $trace['type']         = (string) $type;
        $trace['model']        = (string) $model;
        $trace['aspect_ratio'] = (string) $aspect_ratio;

        $start_time = microtime( true );
        $image_data = null;
        $mime_type  = 'image/jpeg';
        $ext        = 'jpg';

        if ( 'gemini' === $type ) {
            $model_name = preg_replace( '#^models/#', '', $model );
            if ( empty( $model_name ) ) {
                $model_name = 'gemini-3.1-flash-image';
            }
            $trace['model'] = (string) $model_name;
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model_name . ':generateContent';

            $body = [
                'contents' => [
                    [
                        'role'  => 'user',
                        'parts' => [
                            [ 'text' => $prompt ],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'responseModalities' => [ 'IMAGE' ],
                    'imageConfig'        => [
                        'aspectRatio' => $aspect_ratio,
                        'imageSize'   => '1K',
                    ],
                ],
            ];

            // Gemini Batch (2.112.0): Image generation ticked under Lower-cost Gemini.
            $image_tier = '';
            $response   = null;
            if ( $this->allow_flex && $client->wants_gemini_batch( 'image_generation' ) ) {
                $response = $client->gemini_batch_call( (string) $model_name, $body, $action );
                if ( null !== $response ) {
                    $image_tier = 'batch';
                }
            }
            if ( null === $response ) {
                $start_time = microtime( true );
                $response   = wp_remote_post( $url, [
                    'headers' => [
                        'Content-Type'   => 'application/json',
                        'x-goog-api-key' => $client->api_key,
                    ],
                    'body'    => wp_json_encode( $body ),
                    'timeout' => max( 60, (int) $client->timeout ),
                ] );
            }

            $duration_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );

            if ( is_wp_error( $response ) ) {
                if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                    PressHub_AI_Token_Logger::log_llm_request( $action, 'gemini', $model_name, 0, 0, $duration_ms, 'error', $response->get_error_message() );
                }
                return $response;
            }

            $resp_code = wp_remote_retrieve_response_code( $response );
            $raw_body  = wp_remote_retrieve_body( $response );
            $json      = json_decode( $raw_body, true );

            if ( 200 !== $resp_code || ! empty( $json['error'] ) ) {
                $err_msg = $json['error']['message'] ?? ( 'Gemini image generation HTTP ' . $resp_code );
                if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                    PressHub_AI_Token_Logger::log_llm_request( $action, 'gemini', $model_name, 0, 0, $duration_ms, 'error', $err_msg );
                }
                return new WP_Error( 'gemini_image_error', $err_msg );
            }

            $candidate = $json['candidates'][0] ?? [];
            $parts     = $candidate['content']['parts'] ?? [];
            $found_b64 = '';
            foreach ( $parts as $p ) {
                if ( ! empty( $p['inlineData']['data'] ) ) {
                    $found_b64 = $p['inlineData']['data'];
                    $mime_type = $p['inlineData']['mimeType'] ?? 'image/jpeg';
                    break;
                } elseif ( ! empty( $p['inline_data']['data'] ) ) {
                    $found_b64 = $p['inline_data']['data'];
                    $mime_type = $p['inline_data']['mime_type'] ?? 'image/jpeg';
                    break;
                }
            }

            if ( empty( $found_b64 ) ) {
                return new WP_Error( 'gemini_no_image', __( 'Gemini did not return image data.', 'presshub-ai-editor' ) );
            }

            $image_data = base64_decode( $found_b64 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes or encodes an API / transport payload, not obfuscating code.
            $ext        = ( false !== strpos( $mime_type, 'png' ) ) ? 'png' : 'jpg';

            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_llm_request( $action, 'gemini', $model_name, 0, 0, $duration_ms, 'success', '', 'batch' === $image_tier ? [ 'service_tier' => 'batch' ] : [] );
            }
        } elseif ( 'openai' === $type ) {
            $model_name = ! empty( $model ) ? $model : 'dall-e-3';
            $trace['model'] = (string) $model_name;
            $url        = 'https://api.openai.com/v1/images/generations';
            // Portrait ratios (9:16 for TikTok shorts, 3:4) get the portrait size.
            $size       = ( '1:1' === $aspect_ratio ) ? '1024x1024' : ( in_array( $aspect_ratio, [ '9:16', '3:4' ], true ) ? '1024x1792' : '1792x1024' );

            $body = [
                'model'           => $model_name,
                'prompt'          => $prompt,
                'n'               => 1,
                'size'            => $size,
                'response_format' => 'b64_json',
            ];

            $headers = [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $client->api_key,
            ];
            if ( ! empty( $client->headers['OpenAI-Organization'] ) ) {
                $headers['OpenAI-Organization'] = $client->headers['OpenAI-Organization'];
            }

            $response = wp_remote_post( $url, [
                'headers' => $headers,
                'body'    => wp_json_encode( $body ),
                'timeout' => max( 60, (int) $client->timeout ),
            ] );

            $duration_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );

            if ( is_wp_error( $response ) ) {
                if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                    PressHub_AI_Token_Logger::log_llm_request( $action, 'openai', $model_name, 0, 0, $duration_ms, 'error', $response->get_error_message() );
                }
                return $response;
            }

            $resp_code = wp_remote_retrieve_response_code( $response );
            $raw_body  = wp_remote_retrieve_body( $response );
            $json      = json_decode( $raw_body, true );

            if ( 200 !== $resp_code || ! empty( $json['error'] ) ) {
                $err_msg = $json['error']['message'] ?? ( 'OpenAI image generation HTTP ' . $resp_code );
                if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                    PressHub_AI_Token_Logger::log_llm_request( $action, 'openai', $model_name, 0, 0, $duration_ms, 'error', $err_msg );
                }
                return new WP_Error( 'openai_image_error', $err_msg );
            }

            $b64 = $json['data'][0]['b64_json'] ?? '';
            if ( ! empty( $b64 ) ) {
                $image_data = base64_decode( $b64 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes or encodes an API / transport payload, not obfuscating code.
                $mime_type  = 'image/png';
                $ext        = 'png';
            } elseif ( ! empty( $json['data'][0]['url'] ) ) {
                $dl = wp_remote_get( $json['data'][0]['url'], [ 'timeout' => 30 ] );
                if ( ! is_wp_error( $dl ) && 200 === wp_remote_retrieve_response_code( $dl ) ) {
                    $image_data = wp_remote_retrieve_body( $dl );
                    $mime_type  = 'image/png';
                    $ext        = 'png';
                }
            }

            if ( empty( $image_data ) ) {
                return new WP_Error( 'openai_no_image', __( 'OpenAI did not return image data.', 'presshub-ai-editor' ) );
            }

            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_llm_request( $action, 'openai', $model_name, 0, 0, $duration_ms, 'success', '' );
            }
        } else {
            return new WP_Error( 'unsupported_image_provider', sprintf( /* translators: %s: type. */ __( 'Image generation is not supported for provider type "%s". Please select Gemini or OpenAI.', 'presshub-ai-editor' ), $type ) );
        }

        if ( empty( $image_data ) ) {
            return new WP_Error( 'image_synthesis_failed', __( 'Could not synthesize image data.', 'presshub-ai-editor' ) );
        }

        // Describe the image for the Media Library (title, alt, caption, description,
        // descriptive filename) so it can be found and reused later.
        $article_title   = (string) ( $context['title'] ?? '' );
        $article_content = (string) ( $context['content'] ?? '' );
        $plan_meta       = isset( $context['ai_metadata'] ) && false === $context['ai_metadata'];
        // Plan-described images only need the title, so they skip the lookup when they have one.
        if ( ( '' === trim( $article_title ) || ( ! $plan_meta && '' === trim( $article_content ) ) ) && $post_id > 0 ) {
            $post_ctx        = PressHub_AI_SEO::article_context_for_post( $post_id );
            $article_title   = '' !== trim( $article_title ) ? $article_title : $post_ctx['title'];
            $article_content = '' !== trim( $article_content ) ? $article_content : $post_ctx['content'];
        }
        // Social post images and TikTok short frames are described by the AI plan
        // that asked for them, so they pass 'ai_metadata' => false and get the
        // deterministic metadata from that description: one LLM call less per image.
        if ( $plan_meta ) {
            $described  = trim( (string) ( $context['description'] ?? '' ) );
            $media_meta = PressHub_AI_SEO::fallback_image_metadata( '' !== $described ? $described : $prompt, $article_title );
            $media_meta['source'] = 'plan';
        } else {
            $media_meta = PressHub_AI_SEO::generate_image_metadata( $prompt, $article_title, PressHub_AI_SEO::clean_text( $article_content ), $post_id );
        }
        $trace['media_meta_source'] = (string) ( $media_meta['source'] ?? '' );

        // Sideload into WordPress Media Library
        $filename = PressHub_AI_SEO::image_filename( $media_meta, $ext );
        $title    = '' !== $media_meta['title'] ? $media_meta['title'] : 'AI Featured Image ' . gmdate( 'Y-m-d H:i' );
        $sideload = $this->sideload_media( $filename, $image_data, $post_id, $title );

        if ( is_wp_error( $sideload ) ) {
            if ( function_exists( 'presshub_ai_log_prompts' ) ) {
                $meta_line = sprintf( 'provider=%s model=%s aspect_ratio=%s', $type, $model_name, $aspect_ratio );
                presshub_ai_log_prompts( 'generate_image', 'Generate featured image (aspect ratio: ' . $aspect_ratio . ')', $prompt, 'ERROR: ' . $sideload->get_error_message(), $meta_line );
            }
            return $sideload;
        }

        $media_id = (int) $sideload['id'];
        PressHub_AI_SEO::apply_image_metadata( $media_id, $media_meta );
        if ( $media_id > 0 && function_exists( 'update_post_meta' ) ) {
            update_post_meta( $media_id, '_presshub_ai_image_prompt', $prompt );
            // #575: source and style identity for the forward-only reuse slice.
            update_post_meta( $media_id, '_presshub_ai_image_aspect', $aspect_ratio );
            if ( '' !== $template_id ) {
                update_post_meta( $media_id, '_presshub_ai_image_template', $template_id );
            }
            update_post_meta( $media_id, '_presshub_ai_image_source_kind', $source_kind );
            update_post_meta( $media_id, '_presshub_ai_image_style_hash', $style_hash );
        }

        if ( $post_id > 0 && function_exists( 'update_post_meta' ) ) {
            update_post_meta( $post_id, '_presshub_ai_image_prompt', $prompt );
        }

        if ( function_exists( 'presshub_ai_log_prompts' ) ) {
            $meta_line = sprintf( 'provider=%s model=%s aspect_ratio=%s', $type, $model_name, $aspect_ratio );
            $resp_desc = sprintf( 'Image generated successfully (ID: %d, URL: %s)', $media_id, $sideload['url'] );
            presshub_ai_log_prompts( 'generate_image', 'Generate featured image (aspect ratio: ' . $aspect_ratio . ')', $prompt, $resp_desc, $meta_line );
        }

        return [
            'id'       => $media_id,
            'url'      => $sideload['url'],
            'prompt'   => $prompt,
            'title'    => $media_meta['title'],
            'alt_text' => $media_meta['alt_text'],
            'caption'  => $media_meta['caption'],
        ];
    }

    /**
     * Write a provider failure to the plugin log (not to the bare PHP log).
     * PressHub_AI_Logger mirrors WARNING+ to the PHP error log itself and
     * adds the trace ID and masks secrets.
     *
     * @param string               $provider    Provider slug.
     * @param string               $model       Model or voice identifier.
     * @param string               $message     Error message.
     * @param array|WP_Error|mixed $response    HTTP response (for the status code).
     * @param int|null             $duration_ms Request duration, when known.
     */
    private function log_provider_error( $provider, $model, $message, $response = null, $duration_ms = null ) {
        if ( ! class_exists( 'PressHub_AI_Logger' ) ) {
            return;
        }
        $message = (string) $message;
        $context = [
            'provider' => (string) $provider,
            'model'    => (string) $model,
            'action'   => $this->get_action(),
        ];
        if ( null !== $response && ! is_wp_error( $response ) ) {
            $context['http_code'] = (int) wp_remote_retrieve_response_code( $response );
        }
        if ( null !== $duration_ms ) {
            $context['duration_ms'] = (int) $duration_ms;
        }
        $context['error'] = $message;
        PressHub_AI_Logger::error( sprintf( '[%s] API error: %s', $provider, $message ), $context );
    }

    /**
     * Wrap raw PCM audio data into a valid 16-bit mono RIFF/WAV container.
     *
     * @param string $pcm_data        Raw binary PCM buffer.
     * @param int    $sample_rate     Sample rate in Hz (default 24000).
     * @param int    $channels        Number of channels (default 1).
     * @param int    $bits_per_sample Bits per sample (default 16).
     * @return string Binary WAV data.
     */
    public static function pcm_to_wav( string $pcm_data, int $sample_rate = 24000, int $channels = 1, int $bits_per_sample = 16 ): string {
        $data_len = strlen( $pcm_data );
        $byte_rate = (int) ( $sample_rate * $channels * ( $bits_per_sample / 8 ) );
        $block_align = (int) ( $channels * ( $bits_per_sample / 8 ) );

        $header = 'RIFF'
            . pack( 'V', 36 + $data_len )
            . 'WAVE'
            . 'fmt '
            . pack( 'V', 16 )               // Subchunk1Size (16 for PCM)
            . pack( 'v', 1 )                // AudioFormat (1 = PCM)
            . pack( 'v', $channels )        // NumChannels
            . pack( 'V', $sample_rate )     // SampleRate
            . pack( 'V', $byte_rate )       // ByteRate
            . pack( 'v', $block_align )     // BlockAlign
            . pack( 'v', $bits_per_sample ) // BitsPerSample
            . 'data'
            . pack( 'V', $data_len );

        return $header . $pcm_data;
    }

    /**
     * Issue #80 — Build a normalized TTS payload log entry used by both the
     * "request" and "response" log emissions. The entry is a plain PHP array
     * that downstream code (log file writer, action listener, CLI inspector)
     * can render however it prefers.
     *
     * @param string $phase One of "request" | "response".
     * @param array  $data  Phase-specific fields. Kept shallow so the file
     *                      writer never has to walk deep structures.
     * @return array{phase:string, timestamp:string, data:array}
     */
    public static function build_tts_payload_log_entry( string $phase, array $data ): array {
        $trace_id = class_exists( 'PressHub_AI_Trace' ) ? PressHub_AI_Trace::get_or_create_trace_id() : '';
        return [
            'trace_id'  => $trace_id,
            'phase'     => $phase,
            'timestamp' => gmdate( 'Y-m-d H:i:s' ),
            'data'      => $data,
        ];
    }

    /**
     * Issue #80 — Persist a single TTS payload log entry to
     * the protected log folder (TTS log) and mirror it on the
     * presshub_ai_tts_payload_log action so developer scripts / CLI tools
     * can intercept the same payload without parsing the file.
     *
     * The action receives the raw entry array so consumers can shape their
     * own downstream storage (Slack, Sentry, audit table, etc.).
     *
     * @param array $entry Entry as produced by {@see self::build_tts_payload_log_entry()}.
     */
    public static function write_tts_payload_log( array $entry ): void {
        if ( empty( $entry['trace_id'] ) && class_exists( 'PressHub_AI_Trace' ) ) {
            $entry['trace_id'] = PressHub_AI_Trace::get_or_create_trace_id();
        }

        // Mask header/config-like fields only; prompt text and request
        // bodies stay verbatim for debugging.
        if ( class_exists( 'PressHub_AI_Secret_Masker' ) && ! empty( $entry['data'] ) && is_array( $entry['data'] ) ) {
            foreach ( [ 'headers', 'config', 'endpoint', 'endpoint_masked', 'url' ] as $masked_field ) {
                if ( isset( $entry['data'][ $masked_field ] ) ) {
                    $entry['data'][ $masked_field ] = is_array( $entry['data'][ $masked_field ] )
                        ? PressHub_AI_Secret_Masker::mask_array( $entry['data'][ $masked_field ] )
                        : PressHub_AI_Secret_Masker::mask_text( (string) $entry['data'][ $masked_field ] );
                }
            }
        }

        $json = wp_json_encode( $entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        if ( false === $json || '' === $json ) {
            return;
        }

        // Mirror via the action hook first so any hooked listener sees the
        // payload even if the file write is later disabled or restricted.
        if ( function_exists( 'do_action' ) ) {
            do_action( 'presshub_ai_tts_payload_log', $entry, $json );
        }

        // #138: path comes from the helper; a WP_Error (bad PRESSHUB_AI_LOG_DIR) skips the write.
        $log_file = PressHub_AI_Log_Paths::get_file( 'tts' );
        if ( is_wp_error( $log_file ) ) {
            return;
        }

        $line     = sprintf( "[%s] %s\n", $entry['timestamp'] ?? gmdate( 'Y-m-d H:i:s' ), $json );

        // Auto-rotate if the file grows past 8 MB to avoid filling uploads.
        if ( file_exists( $log_file ) && filesize( $log_file ) > 8 * 1024 * 1024 ) {
            $rotated = $log_file . '.' . gmdate( 'Ymd_His' ) . '.old';
            @rename( $log_file, $rotated ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- failure is handled by the return value.
        }

        @file_put_contents( $log_file, $line, FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- failure is handled by the return value.
    }

    /**
     * Issue #80 — Mask any `key=` query parameter in a Gemini TTS endpoint
     * URL so log entries can show the full URL without leaking the API key.
     * The query string replacement is intentionally narrow (only the `key`
     * parameter is touched) to preserve every other endpoint detail.
     *
     * @param string $url Full Gemini TTS endpoint URL.
     * @return string URL with `key=...` value replaced by `key=***masked***`.
     */
    public static function mask_api_key_in_url( string $url ): string {
        if ( '' === $url ) {
            return $url;
        }
        $masked = preg_replace( '/([?&])key=[^&\s]+/', '$1key=***masked***', $url );
        return is_string( $masked ) ? $masked : $url;
    }

    /**
     * Synthesize natural Greek speech using Google AI Studio Gemini Flash Audio (logosAI replication).
     *
     * @param string      $text            Spoken dialogue or turn text.
     * @param string      $voice_name      Gemini prebuilt voice name ('Kore', 'Fenrir', 'Puck', 'Charon', 'Zephyr', 'Aoede', etc.).
     * @param bool        $as_wav          Whether to return complete WAV container (default true) or raw PCM.
     * @param string      $style           Delivery style ('formal', 'natural', 'cheerful', 'storyteller', 'calm', etc.) or custom instruction.
     * @param array|null  $speaker_configs Optional multi-speaker configuration:
     *                                     [
     *                                         [ 'speaker' => 'Μαρία', 'voice' => 'Kore' ],
     *                                         [ 'speaker' => 'Νίκος', 'voice' => 'Fenrir' ],
     *                                     ]
     * @return string|WP_Error Binary audio data or WP_Error on failure.
     */
    /**
     * Resolve the active Google Gemini API key for TTS operations.
     *
     * @return string API key or empty string.
     */
    public function resolve_gemini_api_key(): string {
        $tts_provider_id = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_podcast_tts_provider() : (string) get_option( 'presshub_ai_briefing_podcast_tts_provider', '' );
        $provider_record = null;

        if ( class_exists( 'PressHub_AI_Provider_Store' ) ) {
            if ( ! empty( $tts_provider_id ) ) {
                $provider_record = PressHub_AI_Provider_Store::get( $tts_provider_id );
            }
            if ( null === $provider_record ) {
                $all_providers = PressHub_AI_Provider_Store::get_all( true );
                foreach ( $all_providers as $p ) {
                    if ( ( $p['type'] ?? '' ) === 'gemini' ) {
                        $provider_record = $p;
                        break;
                    }
                }
            }
        }

        $tts_api_key = '';
        if ( ! empty( $this->api_key ) && 'gemini' === $this->provider ) {
            $tts_api_key = $this->api_key;
        } elseif ( ! empty( $provider_record['api_key'] ) ) {
            $tts_api_key = $provider_record['api_key'];
        }
        if ( empty( $tts_api_key ) ) {
            $tts_api_key = ! empty( $this->briefing_tts_api_key ) ? $this->briefing_tts_api_key : $this->gemini_api_key;
        }
        if ( empty( $tts_api_key ) ) {
            $tts_api_key = self::lookup_provider_key_by_type( 'gemini' );
        }
        return $tts_api_key;
    }

    /**
     * Compose sustained turn-level style directive string for Gemini 3.8 TTS speech_metadata.style.
     * Incorporates delivery emotion, pacing/speed, and pitch tuning as specified in Google's official TTS documentation.
     *
     * @param string $style_description Base delivery style description.
     * @param float  $speed             Speaking rate multiplier (e.g. 1.15).
     * @param float  $pitch             Pitch tuning in semitones (e.g. +1.0).
     * @return string Composed style directive for speech_metadata.style.
     */
    public static function compose_tts_style_string( string $style_description, float $speed = 1.0, float $pitch = 0.0 ): string {
        $components = [ rtrim( trim( $style_description ), '.' ) ];

        // Pacing / Speed guidance per official Google TTS prompt guide
        if ( abs( $speed - 1.0 ) >= 0.02 ) {
            $pace_desc = 'normal pace';
            if ( $speed <= 0.88 ) {
                $pace_desc = 'very slow and deliberate pace';
            } elseif ( $speed <= 0.96 ) {
                $pace_desc = 'measured, unhurried pace';
            } elseif ( $speed >= 1.18 ) {
                $pace_desc = 'rapid, brisk broadcast pace';
            } elseif ( $speed >= 1.05 ) {
                $pace_desc = 'brisk and lively pace';
            }
            $components[] = sprintf( 'Speaking rate: %.2fx %s', $speed, $pace_desc );
        }

        // Pitch guidance per official Google TTS prompt guide
        if ( abs( $pitch ) >= 0.2 ) {
            $pitch_desc = $pitch > 0 ? 'higher pitch' : 'lower, deeper pitch';
            if ( $pitch >= 2.0 ) {
                $pitch_desc = 'noticeably higher bright pitch';
            } elseif ( $pitch <= -2.0 ) {
                $pitch_desc = 'deep resonant baritone low pitch';
            }
            $components[] = sprintf( 'Voice pitch: %+0.1f semitones %s', $pitch, $pitch_desc );
        }

        return implode( '. ', $components ) . '.';
    }

    /**
     * Build the complete request body array for Gemini TTS API calls.
     *
     * Supports configurable payload modes:
     * - 'structured' (default): Official Gemini 3.8 TTS REST specification. Clean dialogue transcript
     *   in parts, emotional/delivery style + speed + pitch in turn-level speech_metadata.style,
     *   speaker mapping in speechConfig.multiSpeakerVoiceConfig. Completely eliminates prompt narration.
     *   Does not use top-level systemInstruction (not part of the official 3.8 TTS REST schema).
     * - 'hybrid_instruction': sends turn speech_metadata.style AND includes top-level systemInstruction block.
     * - 'legacy': legacy fallback prepending style prompt directly into the prompt text string.
     *
     * @param string $text                      Script text to synthesize.
     * @param string $voice_name                Single speaker voice name (default 'Kore').
     * @param bool   $is_multi_speaker          Whether multi-speaker configuration is active.
     * @param array  $multi_speakers            Array of multi-speaker configurations.
     * @param string $style                     Delivery style key or custom prompt instruction.
     * @param float  $speed                     Speaking rate (default 1.0).
     * @param float  $pitch                     Voice pitch tuning in semitones (default 0.0).
     * @param string $payload_mode              Payload structure mode ('structured', 'hybrid_instruction', 'legacy').
     * @param string $custom_system_instruction Optional custom system instruction template.
     * @param bool   $labelled_dialogue         2.74.0: send a two-speaker script as one text
     *                                          with its "Name: line" labels kept (the names
     *                                          match speakerVoiceConfigs), which is how Gemini
     *                                          picks the voice of each line. Without it the
     *                                          labels are stripped into separate parts, which
     *                                          Gemini does not route by speaker.
     * @return array Complete request body array.
     */
    public static function build_gemini_tts_request_body(
        string $text,
        string $voice_name = '',
        bool $is_multi_speaker = false,
        array $multi_speakers = [],
        string $style = 'formal',
        float $speed = 1.0,
        float $pitch = 0.0,
        string $payload_mode = 'structured',
        string $custom_system_instruction = '',
        bool $labelled_dialogue = false
    ): array {
        $style_instructions = [
            'natural'     => 'Say naturally and clearly in Greek with warm human cadence:',
            'formal'      => 'Say in a professional, authoritative, articulate Greek news broadcast tone:',
            'cheerful'    => 'Say cheerfully, enthusiastically, and with a bright uplifting smile in Greek:',
            'storyteller' => 'Say like an engaging, captivating storyteller with theatrical pacing and expressive pauses in Greek:',
            'calm'        => 'Say in a peaceful, gentle, soothing, and relaxing tone in Greek:',
            'dramatic'    => 'Say with intense dramatic emotion, resonant weight, and vivid inflection in Greek:',
            'poetic'      => 'Say with deep lyrical emotion, soft melodic rhythm, and poetic sensitivity in Greek:',
            'epic'        => 'Say in a grand, legendary, classical ancient oratorical style in Greek:',
            'whisper'     => 'Say in a soft, intimate, gentle quiet whisper in Greek:',
            'energetic'   => 'Say with high energy, vibrant excitement, and dynamic rhythm in Greek:',
        ];
        $style_descriptions = [
            'natural'     => 'Natural and clear human broadcast cadence in Greek',
            'formal'      => 'Professional, authoritative, articulate Greek news broadcast tone',
            'cheerful'    => 'Cheerful, enthusiastic, and bright delivery in Greek',
            'storyteller' => 'Engaging narrative storytelling with theatrical pacing in Greek',
            'calm'        => 'Peaceful, soothing, and gentle tone in Greek',
            'dramatic'    => 'Intense dramatic resonance and inflection in Greek',
            'poetic'      => 'Lyrical emotion and melodic rhythm in Greek',
            'epic'        => 'Grand, legendary classical oratorical delivery in Greek',
            'whisper'     => 'Soft, intimate, quiet whisper in Greek',
            'energetic'   => 'High energy, vibrant excitement, and dynamic rhythm in Greek',
        ];

        $instruction       = $style_instructions[ $style ] ?? ( ! empty( $style ) && strlen( $style ) > 15 ? $style : $style_instructions['formal'] );
        $style_description = $style_descriptions[ $style ] ?? ( ! empty( $style ) ? $style : $style_descriptions['formal'] );
        $composed_style    = self::compose_tts_style_string( $style_description, $speed, $pitch );
        $clean_text        = trim( $text );

        $speech_config = $is_multi_speaker
            ? [
                'multiSpeakerVoiceConfig' => [
                    'speakerVoiceConfigs' => $multi_speakers,
                ],
            ]
            : [
                'voiceConfig' => [
                    'prebuiltVoiceConfig' => [
                        'voiceName' => $voice_name,
                    ],
                ],
            ];

        // Legacy mode: prepend instruction directly to transcript text
        if ( 'legacy' === $payload_mode ) {
            $normalized_legacy_text = $clean_text;
            if ( $is_multi_speaker ) {
                $normalized_legacy_text = preg_replace_callback(
                    '/(?:^|\n+)\[?(Presenter\s+\d+|Speaker\s+\d+|Ομιλητής\s+\d+|Παρουσιαστής\s+\d+)\]?:\s*/u',
                    function( $m ) use ( $multi_speakers ) {
                        $prefix = ( 0 === strpos( $m[0], "\n" ) ) ? "\n" : '';
                        if ( preg_match( '/(\d+)/', $m[1], $num ) ) {
                            $idx = (int) $num[1] - 1;
                            $name = $multi_speakers[ $idx ]['speaker'] ?? ( 'Presenter ' . $num[1] );
                            return $prefix . $name . ': ';
                        }
                        return $prefix . $m[1] . ': ';
                    },
                    $clean_text
                );
            }
            $prompt_text = $is_multi_speaker ? ( $instruction . "\n\n" . $normalized_legacy_text ) : ( $instruction . "\n\"" . $clean_text . "\"" );
            return [
                'contents' => [
                    [
                        'role'  => 'user',
                        'parts' => [
                            [ 'text' => $prompt_text ],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'responseModalities' => [ 'AUDIO' ],
                    'speechConfig'       => $speech_config,
                ],
            ];
        }

        // Modern modes ('structured', 'hybrid_instruction', 'speech_metadata', 'system_instruction')
        $parts = [];
        if ( $is_multi_speaker && $labelled_dialogue ) {
            // One part holding the whole labelled dialogue: Gemini reads the labels to
            // choose each line's voice and does not speak them.
            $part = [ 'text' => $clean_text ];
            if ( 'system_instruction' !== $payload_mode ) {
                $part['speech_metadata'] = [ 'style' => $composed_style ];
            }
            $parts[] = $part;
        } elseif ( $is_multi_speaker ) {
            $speaker_tags = [ 'Presenter\s*\d+', 'Speaker[_\s]*\d+', 'Host[_\s]*\d+', 'Ομιλητής\s*\d+', 'Παρουσιαστής\s*\d+' ];
            if ( ! empty( $multi_speakers ) ) {
                foreach ( $multi_speakers as $ms ) {
                    if ( ! empty( $ms['speaker'] ) ) {
                        $speaker_tags[] = preg_quote( trim( $ms['speaker'] ), '/' );
                    }
                }
            }
            $tag_regex = implode( '|', array_unique( $speaker_tags ) );
            $pattern   = '/(?:^|\n+)\[?(' . $tag_regex . ')\]?:\s*(.+?)(?=(?:\n+\[?(?:' . $tag_regex . ')\]?:)|$)/usi';
            if ( preg_match_all( $pattern, $clean_text, $matches, PREG_SET_ORDER ) ) {
                foreach ( $matches as $m ) {
                    $speaker_tag = trim( $m[1] );
                    $turn_text   = trim( $m[2] );
                    if ( '' !== $turn_text ) {
                        $matched_speaker = $speaker_tag;
                        if ( preg_match( '/(\d+)/', $speaker_tag, $num_match ) ) {
                            $spk_idx = (int) $num_match[1] - 1;
                            if ( isset( $multi_speakers[ $spk_idx ]['speaker'] ) ) {
                                $matched_speaker = $multi_speakers[ $spk_idx ]['speaker'];
                            } else {
                                $matched_speaker = 'Presenter ' . $num_match[1];
                            }
                        }

                        // Clean any leftover brackets, colons, or redundant speaker prefixes from turn text
                        $clean_turn_text = preg_replace( '/^\[?(?:Presenter\s*\d+|Speaker\s*\d+|Ομιλητής\s*\d+|Παρουσιαστής\s*\d+|' . preg_quote( $matched_speaker, '/' ) . ')\s*\]?:\s*/iu', '', $turn_text );
                        $clean_turn_text = trim( $clean_turn_text );

                        // Clean turn text without inline speaker prefix so the TTS model does not vocalize
                        // speaker labels ("Presenter 1" / "Presenter 2") aloud in the generated audio.
                        $part = [ 'text' => $clean_turn_text ];
                        if ( 'system_instruction' !== $payload_mode ) {
                            $part['speech_metadata'] = [
                                'speaker' => $matched_speaker,
                                'style'   => $composed_style,
                            ];
                        }
                        $parts[] = $part;
                    }
                }
            }
        }

        if ( empty( $parts ) ) {
            $monologue_clean = preg_replace( '/^\s*\[?(?:Presenter\s*\d+|Speaker[_\s]*\d+|Host[_\s]*\d+|Ομιλητής\s*\d+|Παρουσιαστής\s*\d+|SPEAKER_\d+|HOST_\d+)\]?:\s*/ui', '', $clean_text );
            $part = [ 'text' => $monologue_clean ];
            if ( 'system_instruction' !== $payload_mode ) {
                $part['speech_metadata'] = [
                    'style' => $composed_style,
                ];
            }
            $parts[] = $part;
        }

        $gen_body = [
            'contents' => [
                [
                    'role'  => 'user',
                    'parts' => $parts,
                ],
            ],
            'generationConfig' => [
                'responseModalities' => [ 'AUDIO' ],
                'speechConfig'       => $speech_config,
            ],
        ];

        // Top-level systemInstruction is only included if explicitly requested via hybrid_instruction or system_instruction
        if ( in_array( $payload_mode, [ 'hybrid_instruction', 'system_instruction' ], true ) ) {
            $sys_template = ! empty( $custom_system_instruction )
                ? $custom_system_instruction
                : ( class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_system_instruction() : '' );
            if ( empty( $sys_template ) ) {
                $sys_template = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::default_briefing_tts_system_instruction() : '';
            }

            $p1_v = $voice_name;
            $p2_v = '';
            if ( ! empty( $multi_speakers[0]['voiceConfig']['prebuiltVoiceConfig']['voiceName'] ) ) {
                $p1_v = $multi_speakers[0]['voiceConfig']['prebuiltVoiceConfig']['voiceName'];
            }
            if ( ! empty( $multi_speakers[1]['voiceConfig']['prebuiltVoiceConfig']['voiceName'] ) ) {
                $p2_v = $multi_speakers[1]['voiceConfig']['prebuiltVoiceConfig']['voiceName'];
            }

            $speed_str   = number_format( $speed > 0 ? $speed : 1.0, 2 );
            $pitch_str   = ( $pitch >= 0 ? '+' : '' ) . number_format( $pitch, 1 );
            $p2_display  = ! empty( $p2_v ) ? $p2_v : 'None (Solo Broadcaster)';

            $system_instruction_text = str_replace(
                [ '{style_instruction}', '{speed}', '{pitch}', '{presenter_1_voice}', '{presenter_2_voice}', '{speaker1}', '{speaker2}' ],
                [ $style_description, $speed_str, $pitch_str, $p1_v, $p2_display, $p1_v, $p2_display ],
                $sys_template
            );

            if ( '' !== trim( $system_instruction_text ) ) {
                $gen_body['systemInstruction'] = [
                    'parts' => [
                        [ 'text' => $system_instruction_text ],
                    ],
                ];
            }
        }

        return $gen_body;
    }

    /**
     * Test speech synthesis and return audio data URI alongside complete JSON request payload breakdown.
     *
     * @param array $args Options for test synthesis (text, engine, model, style, presenter_1_voice, presenter_2_voice, speed, pitch, payload_mode, system_instruction, preview_only).
     * @return array|WP_Error Array with audio_data_url, request_payload, request_json, duration_ms, audio_bytes, etc., or WP_Error.
     */
    public function test_synthesize_speech( array $args = [] ): array|WP_Error {
        $trace  = [];
        $result = $this->run_test_synthesize_speech( $args, $trace );

        // Issue #140 - the settings test button has no parent generation record, so the
        // call lands in a `tts_test` record (only when a request was actually sent).
        if ( ! empty( $trace['dispatched'] ) && class_exists( 'PressHub_AI_TTS_Call_Recorder' ) ) {
            $raw_bytes = is_array( $result ) ? (int) ( $result['raw_bytes'] ?? 0 ) : 0;
            $rate      = is_array( $result ) ? (int) ( $result['sample_rate'] ?? 0 ) : 0;
            PressHub_AI_TTS_Call_Recorder::log_call( [
                'phase'         => 'request',
                'engine'        => 'gemini',
                'model'         => (string) ( $trace['model'] ?? '' ),
                'voice'         => (string) ( $trace['voice'] ?? '' ),
                'speakers'      => $trace['speakers'] ?? null,
                'text'          => (string) ( $trace['text'] ?? '' ),
                'request'       => is_array( $trace['request'] ?? null ) ? $trace['request'] : [],
                'endpoint'      => (string) ( $trace['endpoint'] ?? '' ),
                'settings'      => (array) ( $trace['settings'] ?? [] ),
                'http_status'   => (int) ( $trace['http_status'] ?? 0 ),
                'error'         => is_wp_error( $result ) ? $result->get_error_message() : '',
                'duration_ms'   => (int) ( $trace['duration_ms'] ?? 0 ),
                'audio_bytes'   => $raw_bytes,
                'audio_seconds' => ( $rate > 0 && $raw_bytes > 0 ) ? $raw_bytes / ( $rate * 2 ) : null,
            ] );
        }
        return $result;
    }

    /**
     * Body of test_synthesize_speech(). Fills $trace with the request that was sent.
     */
    private function run_test_synthesize_speech( array $args, array &$trace ): array|WP_Error {
        $text             = ! empty( $args['text'] ) ? (string) $args['text'] : "[Presenter 1]: Καλημέρα σας από το PressHub AI. Αυτή είναι μια ζωντανή δοκιμή παραγωγής φωνής.\n\n[Presenter 2]: Επιβεβαιώνουμε τη φυσική ροή του διαλόγου, το ρυθμό εκφώνησης και τον επαγγελματικό τόνο.";
        $engine           = ! empty( $args['engine'] ) ? (string) $args['engine'] : 'gemini';
        $style            = ! empty( $args['style'] ) ? (string) $args['style'] : ( class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_style() : 'formal' );
        $custom_style     = $args['custom_style'] ?? ( class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_custom_style() : '' );
        $p1_voice         = ! empty( $args['speaker1'] ) ? (string) $args['speaker1'] : ( ! empty( $args['presenter_1_voice'] ) ? (string) $args['presenter_1_voice'] : ( class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_voice_presenter_1() : 'Kore' ) );
        $p2_voice         = ! empty( $args['speaker2'] ) ? (string) $args['speaker2'] : ( ! empty( $args['presenter_2_voice'] ) ? (string) $args['presenter_2_voice'] : ( class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_voice_presenter_2() : 'Fenrir' ) );
        $speed            = isset( $args['speed'] ) ? (float) $args['speed'] : ( class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_voice_speed() : 1.0 );
        $pitch            = isset( $args['pitch'] ) ? (float) $args['pitch'] : ( class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_voice_pitch() : 0.0 );
        $payload_mode     = ! empty( $args['payload_mode'] ) ? (string) $args['payload_mode'] : ( class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_payload_mode() : 'structured' );
        $sys_instruction  = $args['system_instruction'] ?? ( class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_system_instruction() : '' );
        $is_multi_speaker = isset( $args['two_hosts'] )
            ? ( ! empty( $args['two_hosts'] ) && '0' !== $args['two_hosts'] && 'false' !== $args['two_hosts'] )
            : ( ( $args['host_count'] ?? 2 ) >= 2 );

        $multi_speakers   = [];
        if ( $is_multi_speaker ) {
            $multi_speakers = [
                [
                    'speaker'     => 'Presenter 1',
                    'voiceConfig' => [
                        'prebuiltVoiceConfig' => [ 'voiceName' => $p1_voice ],
                    ],
                ],
                [
                    'speaker'     => 'Presenter 2',
                    'voiceConfig' => [
                        'prebuiltVoiceConfig' => [ 'voiceName' => $p2_voice ],
                    ],
                ],
            ];
        }

        $used_style = ( 'custom' === $style && ! empty( $custom_style ) ) ? $custom_style : $style;
        $gen_body = self::build_gemini_tts_request_body(
            $text,
            $p1_voice,
            $is_multi_speaker,
            $multi_speakers,
            $used_style,
            $speed,
            $pitch,
            $payload_mode,
            $sys_instruction
        );

        $configured_model = ! empty( $args['model'] ) ? (string) $args['model'] : '';
        if ( empty( $configured_model ) ) {
            $configured_model = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_model() : (string) get_option( 'presshub_ai_briefing_tts_model', '' );
        }
        if ( empty( $configured_model ) && class_exists( 'PressHub_AI_Provider_Store' ) ) {
            $tts_provider_id = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_podcast_tts_provider() : (string) get_option( 'presshub_ai_briefing_podcast_tts_provider', '' );
            $provider_record = ! empty( $tts_provider_id ) ? PressHub_AI_Provider_Store::get( $tts_provider_id ) : null;
            if ( null === $provider_record ) {
                $all_providers = PressHub_AI_Provider_Store::get_all( true );
                foreach ( $all_providers as $p ) {
                    if ( ( $p['type'] ?? '' ) === 'gemini' ) {
                        $provider_record = $p;
                        break;
                    }
                }
            }
            if ( ! empty( $provider_record['default_model'] ) && ( 'gemini' !== ( $provider_record['type'] ?? '' ) || false !== strpos( (string) $provider_record['default_model'], 'tts' ) ) ) {
                $configured_model = $provider_record['default_model'];
            }
        }
        if ( empty( $configured_model ) || 'journey' === $configured_model ) {
            if ( ! empty( $args['preview_only'] ) ) {
                $configured_model = 'unconfigured';
            } else {
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::error( '[TTS] Missing required TTS model in test_synthesize_speech.' );
                }
                return new WP_Error( 'missing_tts_model', __( 'No Speech AI model configured. Please pick a speech model in Settings → AI models → Speech or configure a default model on your Gemini provider.', 'presshub-ai-editor' ) );
            }
        }

        $tts_api_key = $this->resolve_gemini_api_key();
        $gen_url     = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $configured_model ) . ':generateContent?key=' . rawurlencode( $tts_api_key );
        $masked_url  = self::mask_api_key_in_url( $gen_url );
        $masked_key  = class_exists( 'PressHub_AI_Provider_Store' ) ? PressHub_AI_Provider_Store::mask_key( $tts_api_key ) : '***masked***';

        $headers = [
            'Content-Type'   => 'application/json',
            'x-goog-api-key' => $tts_api_key,
            'User-Agent'     => 'aistudio-build',
        ];
        $headers_masked = [
            'Content-Type'   => 'application/json',
            'x-goog-api-key' => $masked_key,
            'User-Agent'     => 'aistudio-build',
        ];

        $request_json = wp_json_encode( $gen_body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

        // If preview-only requested (no actual API dispatch)
        if ( ! empty( $args['preview_only'] ) ) {
            return [
                'preview_only'    => true,
                'endpoint_masked' => $masked_url,
                'headers_masked'  => $headers_masked,
                'request_payload' => $gen_body,
                'request_json'    => $request_json,
                'model'           => $configured_model,
            ];
        }

        if ( empty( $tts_api_key ) ) {
            return new WP_Error(
                'no_gemini_key',
                __( 'Google AI Studio Gemini API key is missing. Add a key to a Gemini provider in Settings → Connections.', 'presshub-ai-editor' ),
                [
                    'endpoint_masked' => $masked_url,
                    'headers_masked'  => $headers_masked,
                    'request_payload' => $gen_body,
                    'request_json'    => $request_json,
                ]
            );
        }

        // Issue #153 — the test button shares the per-model requests-per-minute budget.
        require_once __DIR__ . '/class-tts-rate-limiter.php';
        PressHub_AI_TTS_Rate_Limiter::acquire( (string) $configured_model );

        // Execute live request
        $trace = [
            'dispatched' => true,
            'model'      => $configured_model,
            'voice'      => $is_multi_speaker ? '' : $p1_voice,
            'speakers'   => $is_multi_speaker
                ? [ [ 'speaker' => 'Presenter 1', 'voice' => $p1_voice ], [ 'speaker' => 'Presenter 2', 'voice' => $p2_voice ] ]
                : null,
            'text'       => $text,
            'request'    => $gen_body,
            'endpoint'   => $gen_url,
            'settings'   => [ 'style' => $used_style, 'speed' => $speed, 'pitch' => $pitch, 'payload_mode' => $payload_mode ],
        ];
        $start_time = microtime( true );
        $response   = wp_remote_post( $gen_url, [
            'headers' => $headers,
            'body'    => wp_json_encode( $gen_body ),
            'timeout' => 90,
        ] );
        $duration_ms = max( 1, (int) round( ( microtime( true ) - $start_time ) * 1000 ) );
        $trace['duration_ms'] = $duration_ms;

        if ( is_wp_error( $response ) ) {
            return new WP_Error(
                'tts_test_failed',
                sprintf( /* translators: %s: error message. */ __( 'Gemini TTS request failed: %s', 'presshub-ai-editor' ), $response->get_error_message() ),
                [
                    'endpoint_masked' => $masked_url,
                    'headers_masked'  => $headers_masked,
                    'request_payload' => $gen_body,
                    'request_json'    => $request_json,
                    'duration_ms'     => $duration_ms,
                ]
            );
        }

        $code     = wp_remote_retrieve_response_code( $response );
        $body_raw = wp_remote_retrieve_body( $response );
        $res_json = json_decode( $body_raw, true );
        $trace['http_status'] = (int) $code;

        if ( 200 !== $code ) {
            $err_detail = $res_json['error']['message'] ?? ( 'HTTP ' . $code . ': ' . substr( $body_raw, 0, 500 ) );
            return new WP_Error(
                'tts_api_error',
                sprintf( /* translators: 1: code, 2: err detail. */ __( 'Gemini API Error (%1$d): %2$s', 'presshub-ai-editor' ), $code, $err_detail ),
                [
                    'endpoint_masked' => $masked_url,
                    'headers_masked'  => $headers_masked,
                    'request_payload' => $gen_body,
                    'request_json'    => $request_json,
                    'duration_ms'     => $duration_ms,
                    'http_code'       => $code,
                    'raw_response'    => $res_json,
                ]
            );
        }

        // Extract audio base64
        $audio_base64 = null;
        $mime_type    = 'audio/pcm;rate=24000';
        if ( isset( $res_json['candidates'][0]['content']['parts'] ) ) {
            foreach ( $res_json['candidates'][0]['content']['parts'] as $part ) {
                if ( ! empty( $part['inlineData']['data'] ) ) {
                    $audio_base64 = $part['inlineData']['data'];
                    $mime_type    = $part['inlineData']['mimeType'] ?? $mime_type;
                    break;
                } elseif ( ! empty( $part['inline_data']['data'] ) ) {
                    $audio_base64 = $part['inline_data']['data'];
                    $mime_type    = $part['inline_data']['mime_type'] ?? $mime_type;
                    break;
                }
            }
        }

        if ( empty( $audio_base64 ) ) {
            return new WP_Error(
                'no_audio_in_response',
                __( 'API returned 200 OK but no audio data was present in candidate parts.', 'presshub-ai-editor' ),
                [
                    'endpoint_masked' => $masked_url,
                    'headers_masked'  => $headers_masked,
                    'request_payload' => $gen_body,
                    'request_json'    => $request_json,
                    'duration_ms'     => $duration_ms,
                    'raw_response'    => $res_json,
                ]
            );
        }

        $raw_pcm = base64_decode( $audio_base64 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes or encodes an API / transport payload, not obfuscating code.
        $sample_rate = 24000;
        if ( preg_match( '/rate=(\d+)/i', $mime_type, $rm ) ) {
            $sample_rate = (int) $rm[1];
        }
        $wav_binary = ( substr( $raw_pcm, 0, 4 ) === 'RIFF' ) ? $raw_pcm : self::pcm_to_wav( $raw_pcm, $sample_rate );
        $data_url   = 'data:audio/wav;base64,' . base64_encode( $wav_binary ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- decodes or encodes an API / transport payload, not obfuscating code.

        return [
            'success'         => true,
            'audio_data_url'  => $data_url,
            'audio_bytes'     => strlen( $wav_binary ),
            'raw_bytes'       => strlen( $raw_pcm ),
            'sample_rate'     => $sample_rate,
            'duration_ms'     => $duration_ms,
            'model'           => $configured_model,
            'endpoint_masked' => $masked_url,
            'headers_masked'  => $headers_masked,
            'request_payload' => $gen_body,
            'json_payload'    => $gen_body,
            'request_json'    => $request_json,
        ];
    }

    /**
     * Issue #140: decoded audio length (and seconds for PCM) in a Gemini TTS response,
     * measured from the base64 length so the audio is not decoded a second time.
     *
     * @param array  $res_body     Decoded response JSON.
     * @param string $default_mime Mime type to assume when the part carries none.
     * @return array{bytes:int,seconds:float|null}
     */
    private static function summarize_gemini_audio( array $res_body, string $default_mime ): array {
        $parts = $res_body['candidates'][0]['content']['parts'] ?? [];
        foreach ( is_array( $parts ) ? $parts : [] as $part ) {
            $b64  = $part['inlineData']['data'] ?? ( $part['inline_data']['data'] ?? '' );
            $mime = $part['inlineData']['mimeType'] ?? ( $part['inline_data']['mime_type'] ?? $default_mime );
            if ( is_string( $b64 ) && '' !== $b64 ) {
                $bytes   = class_exists( 'PressHub_AI_TTS_Call_Recorder' ) ? PressHub_AI_TTS_Call_Recorder::base64_decoded_length( $b64 ) : (int) floor( strlen( $b64 ) * 3 / 4 );
                $seconds = null;
                if ( preg_match( '/rate=(\d+)/i', (string) $mime, $m ) && (int) $m[1] > 0 ) {
                    $seconds = $bytes / ( (int) $m[1] * 2 ); // 16-bit mono PCM.
                }
                return [ 'bytes' => $bytes, 'seconds' => $seconds ];
            }
        }
        return [ 'bytes' => 0, 'seconds' => null ];
    }

    /**
     * The speech model a Gemini TTS call uses (2.107.1, shared with the Batch
     * speed test): this client's model when it is a Gemini speech client, else
     * the Speech row's model option, else the speech provider's default model.
     * '' when none is set.
     */
    public function resolve_gemini_tts_model(): string {
        $provider_record = null;
        $tts_provider_id = class_exists( 'PressHub_AI_Settings_Storage' )
            ? PressHub_AI_Settings_Storage::get_briefing_podcast_tts_provider()
            : '';
        if ( ! empty( $tts_provider_id ) && class_exists( 'PressHub_AI_Provider_Store' ) ) {
            $provider_record = PressHub_AI_Provider_Store::get( $tts_provider_id );
        }

        $configured_model = ! empty( $this->model ) && 'gemini' === $this->provider && ( 'tts' === $this->module || false !== strpos( (string) $this->model, 'tts' ) )
            ? $this->model
            : ( class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_model() : '' );
        if ( empty( $configured_model ) && ! empty( $provider_record['default_model'] ) && ( 'gemini' !== ( $provider_record['type'] ?? '' ) || false !== strpos( (string) $provider_record['default_model'], 'tts' ) ) ) {
            $configured_model = $provider_record['default_model'];
        }
        return (string) $configured_model;
    }

    public function synthesize_speech_via_gemini(
        string $text,
        string $voice_name = '',
        bool $as_wav = true,
        string $style = 'formal',
        $speaker_configs = null,
        float $speed = 1.0,
        float $pitch = 0.0
    ) {
        $tts_api_key = $this->resolve_gemini_api_key();

        if ( empty( $tts_api_key ) ) {
            $err_msg = __( 'Google AI Studio Gemini API key is missing. Add a key to a Gemini provider in Settings → Connections.', 'presshub-ai-editor' );
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( '[LogosAI Speech] ' . $err_msg );
            }
            return new WP_Error( 'no_gemini_key', $err_msg );
        }

        if ( empty( trim( $voice_name ) ) && empty( $speaker_configs ) ) {
            $err_msg = __( 'No TTS voice persona configured for speech synthesis.', 'presshub-ai-editor' );
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( '[LogosAI Speech] ' . $err_msg );
            }
            return new WP_Error( 'missing_tts_voice', $err_msg );
        }

        $clean_text        = trim( $text );
        $is_multi_speaker  = false;
        $multi_speakers    = [];
        $labelled_dialogue = false;
        if ( ! empty( $speaker_configs ) && is_array( $speaker_configs ) && count( $speaker_configs ) >= 2 ) {
            foreach ( $speaker_configs as $sc ) {
                if ( ! empty( $sc['labelled'] ) ) {
                    $labelled_dialogue = true;
                }
                if ( ! empty( $sc['speaker'] ) && ! empty( $sc['voice'] ) ) {
                    $multi_speakers[] = [
                        'speaker'     => (string) $sc['speaker'],
                        'voiceConfig' => [
                            'prebuiltVoiceConfig' => [
                                'voiceName' => (string) $sc['voice'],
                            ],
                        ],
                    ];
                }
            }
            if ( count( $multi_speakers ) === 2 ) {
                $is_multi_speaker = true;
            }
        }

        // Resolve operational tuning
        $speed = ( $speed > 0 ) ? $speed : ( class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_voice_speed() : 1.0 );
        $pitch = ( 0.0 !== $pitch || ! class_exists( 'PressHub_AI_Settings_Storage' ) ) ? $pitch : PressHub_AI_Settings_Storage::get_voice_pitch();
        $payload_mode    = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_payload_mode() : 'structured';
        $sys_instruction = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_system_instruction() : '';

        // Build request body
        $gen_body = self::build_gemini_tts_request_body(
            $clean_text,
            $voice_name,
            $is_multi_speaker,
            $multi_speakers,
            $style,
            $speed,
            $pitch,
            $payload_mode,
            $sys_instruction,
            $is_multi_speaker && $labelled_dialogue
        );

        // Resolve Model cascade
        $configured_model = $this->resolve_gemini_tts_model();
        if ( empty( $configured_model ) || 'journey' === $configured_model ) {
            $err_msg = __( 'No Speech AI model configured. Please specify a TTS model in Daily Briefing Settings or configure a default model on your Gemini provider.', 'presshub-ai-editor' );
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( '[LogosAI Speech] ' . $err_msg );
            }
            return new WP_Error( 'missing_tts_model', $err_msg );
        }

        $tts_models = [ $configured_model ];

        $audio_base64  = null;
        $mime_type     = 'audio/pcm;rate=24000';
        $last_error    = '';
        $used_model    = '';
        $tts_usage     = []; // 2.90.0: the response's token counts, for the cost estimate.
        $start_time    = microtime( true );

        // 2.113.0: voice in Batch. A collecting pass records the request (with the
        // turn-cache file the synthesizer will read) and returns a silent stand-in.
        if ( null !== self::$tts_collecting ) {
            self::$tts_collecting[ self::tts_request_hash( (string) $configured_model, $gen_body ) ] = [
                'model'      => (string) $configured_model,
                'body'       => $gen_body,
                'chars'      => mb_strlen( $clean_text ),
                'cache_file' => self::$tts_collect_target,
                'action'     => ( '' !== (string) $this->get_action() && 'coauthor_draft' !== $this->get_action() ) ? (string) $this->get_action() : 'podcast_audio',
            ];
            return self::silent_wav( mb_strlen( $clean_text ) );
        }

        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            if ( $is_multi_speaker ) {
                $sp_desc = implode( ', ', array_map( function( $s ) {
                    return $s['speaker'] . '=' . ( $s['voiceConfig']['prebuiltVoiceConfig']['voiceName'] ?? '' );
                }, $multi_speakers ) );
                PressHub_AI_Logger::info( sprintf( '[LogosAI Speech] Initiating Multi-Speaker TTS: target_model="%s", speakers="%s", style="%s", speed=%.2f, pitch=%.1f, mode="%s", chars=%d', $configured_model, $sp_desc, $style, $speed, $pitch, $payload_mode, mb_strlen( $clean_text ) ) );
            } else {
                PressHub_AI_Logger::info( sprintf( '[LogosAI Speech] Initiating TTS: target_model="%s", voice="%s", style="%s", speed=%.2f, pitch=%.1f, mode="%s", chars=%d', $configured_model, $voice_name, $style, $speed, $pitch, $payload_mode, mb_strlen( $clean_text ) ) );
            }
        }

        require_once __DIR__ . '/class-settings-storage.php';
        $http_timeout = max(
            180,
            (int) $this->timeout,
            PressHub_AI_Settings_Storage::get_briefing_tts_timeout()
        );

        require_once __DIR__ . '/class-tts-rate-limiter.php';
        $max_retries = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_max_retries() : 2;
        $backoff_ms  = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_retry_backoff_ms() : 2000;
        $max_wait_ms = PressHub_AI_Settings_Storage::get_briefing_tts_max_retry_wait_ms();
        $error_code  = 'gemini_audio_error';

        foreach ( $tts_models as $model ) {
            // Issue #153 — wait applied before the next attempt (server retry hint or backoff).
            $retry_wait_ms     = 0;
            $retry_wait_source = '';
            $gen_url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent?key=' . rawurlencode( $tts_api_key );

            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::debug( sprintf( '[LogosAI Speech] POST %s with model "%s"', 'generateContent', $model ) );
            }

            $tts_payload_log_enabled = class_exists( 'PressHub_AI_Settings_Storage' )
                && PressHub_AI_Settings_Storage::get_log_tts_payloads();

            for ( $attempt = 0; $attempt <= $max_retries; $attempt++ ) {
                // Issue #153 — stay under the per-model requests-per-minute budget.
                $paced_ms            = PressHub_AI_TTS_Rate_Limiter::acquire( (string) $model );
                $tts_call_started_at = microtime( true );

                if ( $tts_payload_log_enabled ) {
                    $tts_req_entry = [
                        'model'           => $model,
                        'endpoint_masked' => self::mask_api_key_in_url( $gen_url ),
                        'headers'         => [
                            'Content-Type'   => 'application/json',
                            'x-goog-api-key' => class_exists( 'PressHub_AI_Provider_Store' )
                                ? PressHub_AI_Provider_Store::mask_key( $tts_api_key )
                                : '***masked***',
                            'User-Agent'     => 'aistudio-build',
                        ],
                        'speaker_mapping'  => $is_multi_speaker ? $multi_speakers : null,
                        'voice_name'       => $is_multi_speaker ? null : $voice_name,
                        'style'            => $style,
                        'speed'            => $speed,
                        'pitch'            => $pitch,
                        'payload_mode'     => $payload_mode,
                        'is_multi_speaker' => $is_multi_speaker,
                        'request_body'     => $gen_body,
                        'chars'            => mb_strlen( $clean_text ),
                    ];
                    if ( $attempt > 0 ) {
                        $tts_req_entry['retry_attempt'] = $attempt;
                    }
                    self::write_tts_payload_log( self::build_tts_payload_log_entry( 'request', $tts_req_entry ) );
                }

                $gen_res = wp_remote_post( $gen_url, [
                    'headers' => [
                        'Content-Type'   => 'application/json',
                        'x-goog-api-key' => $tts_api_key,
                        'User-Agent'     => 'aistudio-build',
                    ],
                    'body'    => wp_json_encode( $gen_body ),
                    'timeout' => $http_timeout,
                ] );

                $tts_latency_ms = (int) round( ( microtime( true ) - $tts_call_started_at ) * 1000 );
                $is_wp_err      = is_wp_error( $gen_res );
                $code           = $is_wp_err ? 0 : wp_remote_retrieve_response_code( $gen_res );
                $raw_body       = $is_wp_err ? '' : (string) wp_remote_retrieve_body( $gen_res );
                $res_body       = json_decode( $raw_body, true );

                $error_msg_from_body = $res_body['error']['message'] ?? '';
                $error_status        = $res_body['error']['status'] ?? '';
                $error_body_excerpt  = ( '' !== $raw_body && 200 !== $code ) ? substr( $raw_body, 0, 500 ) : '';

                // Issue #140 - per-call TTS entry on the parent generation record. Always on:
                // independent of the raw debug dump toggle (presshub_ai_log_tts_payloads).
                if ( class_exists( 'PressHub_AI_TTS_Call_Recorder' ) ) {
                    $call_audio = $is_wp_err ? [ 'bytes' => 0, 'seconds' => null ] : self::summarize_gemini_audio( is_array( $res_body ) ? $res_body : [], $mime_type );
                    if ( $is_wp_err ) {
                        $call_error = $gen_res->get_error_message();
                    } elseif ( '' !== $error_msg_from_body ) {
                        $call_error = $error_msg_from_body;
                    } elseif ( 200 !== $code ) {
                        $call_error = 'HTTP ' . $code;
                    } elseif ( 0 === $call_audio['bytes'] ) {
                        $call_error = 'No audio payload in response';
                    } else {
                        $call_error = '';
                    }
                    $call_speakers = null;
                    if ( $is_multi_speaker ) {
                        $call_speakers = [];
                        foreach ( $multi_speakers as $ms ) {
                            $call_speakers[] = [
                                'speaker' => (string) ( $ms['speaker'] ?? '' ),
                                'voice'   => (string) ( $ms['voiceConfig']['prebuiltVoiceConfig']['voiceName'] ?? '' ),
                            ];
                        }
                    }
                    PressHub_AI_TTS_Call_Recorder::log_call( [
                        'phase'          => 'request',
                        'engine'         => 'gemini',
                        'model'          => (string) $tts_models[0],
                        'fallback_model' => ( $model !== $tts_models[0] ) ? (string) $model : '',
                        'voice'          => $is_multi_speaker ? '' : (string) $voice_name,
                        'speakers'       => $call_speakers,
                        'text'           => $clean_text,
                        'request'        => $gen_body,
                        'endpoint'       => $gen_url,
                        'settings'       => [ 'style' => $style, 'speed' => $speed, 'pitch' => $pitch, 'payload_mode' => $payload_mode ],
                        'http_status'    => (int) $code,
                        'error'          => $call_error,
                        'duration_ms'    => $tts_latency_ms,
                        'audio_bytes'    => $call_audio['bytes'],
                        'audio_seconds'  => $call_audio['seconds'],
                        'retry_attempt'  => $attempt,
                        'wait_ms'        => $paced_ms + $retry_wait_ms,
                        'wait_source'    => $retry_wait_source,
                    ] );
                }

                if ( $tts_payload_log_enabled ) {
                    $tts_log_meta = [
                        'model'      => $model,
                        'endpoint'   => self::mask_api_key_in_url( $gen_url ),
                        'latency_ms' => $tts_latency_ms,
                    ];
                    if ( $is_wp_err ) {
                        $tts_log_meta['wp_error']      = true;
                        $tts_log_meta['error_code']    = $gen_res->get_error_code();
                        $tts_log_meta['error_message'] = $gen_res->get_error_message();
                    } else {
                        $tts_log_meta['http_code'] = $code;
                        $tts_log_meta['mime_type'] = wp_remote_retrieve_header( $gen_res, 'content-type' );
                        $tts_log_meta['bytes']     = strlen( $raw_body );
                    }
                    if ( 200 !== $code ) {
                        if ( '' !== $error_msg_from_body ) {
                            $tts_log_meta['error_message'] = $error_msg_from_body;
                        }
                        if ( '' !== $error_status ) {
                            $tts_log_meta['error_status'] = $error_status;
                        }
                        if ( '' !== $error_body_excerpt ) {
                            $tts_log_meta['error_body'] = $error_body_excerpt;
                        }
                    }
                    if ( $attempt > 0 ) {
                        $tts_log_meta['retry_attempt'] = $attempt;
                        $tts_log_meta['backoff_ms']    = (int) ( $backoff_ms * ( 2 ** ( $attempt - 1 ) ) );
                    }
                    self::write_tts_payload_log( self::build_tts_payload_log_entry( 'response', $tts_log_meta ) );
                }

                if ( ! $is_wp_err ) {
                    if ( function_exists( 'wp_raise_memory_limit' ) ) {
                        wp_raise_memory_limit( 'admin' );
                    }
                    if ( 200 === $code && isset( $res_body['candidates'][0]['content']['parts'] ) ) {
                        foreach ( $res_body['candidates'][0]['content']['parts'] as $part ) {
                            if ( ! empty( $part['inlineData']['data'] ) ) {
                                $audio_base64 = $part['inlineData']['data'];
                                $mime_type    = $part['inlineData']['mimeType'] ?? $mime_type;
                                $used_model   = $model;
                                $tts_usage    = self::tts_usage( $res_body );
                                break 2;
                            } elseif ( ! empty( $part['inline_data']['data'] ) ) {
                                $audio_base64 = $part['inline_data']['data'];
                                $mime_type    = $part['inline_data']['mime_type'] ?? $mime_type;
                                $used_model   = $model;
                                $tts_usage    = self::tts_usage( $res_body );
                                break 2;
                            }
                        }
                    }

                    if ( '' !== $error_msg_from_body ) {
                        $last_error = $error_msg_from_body;
                        if ( class_exists( 'PressHub_AI_Logger' ) ) {
                            PressHub_AI_Logger::warning( sprintf( '[LogosAI Speech] Model "%s" HTTP %d error: %s', $model, $code, $last_error ) );
                        }
                    }
                } else {
                    $last_error = $gen_res->get_error_message();
                    if ( class_exists( 'PressHub_AI_Logger' ) ) {
                        PressHub_AI_Logger::warning( sprintf( '[LogosAI Speech] Model "%s" connection error: %s', $model, $last_error ) );
                    }
                }

                // Issue #153 — a per-day quota will not reset within any retry window: fail now.
                if ( 429 === $code && is_array( $res_body ) && PressHub_AI_TTS_Rate_Limiter::is_daily_quota( $res_body ) ) {
                    $error_code = 'tts_daily_quota_exceeded';
                    $last_error = sprintf(
                        /* translators: 1: model, 2: provider error message */
                        __( 'Gemini daily speech quota exceeded for model "%1$s"; synthesis stopped without retrying. %2$s', 'presshub-ai-editor' ),
                        $model,
                        $error_msg_from_body
                    );
                    if ( class_exists( 'PressHub_AI_Logger' ) ) {
                        PressHub_AI_Logger::error( '[LogosAI Speech] Daily quota exceeded; not retrying.', [
                            'provider'  => 'gemini',
                            'model'     => $model,
                            'http_code' => $code,
                            'attempt'   => $attempt,
                        ] );
                    }
                    break;
                }

                // Check if retryable (HTTP 429, 500, 502, 503, 504 or WP_Error)
                $is_retryable = $is_wp_err || in_array( $code, [ 429, 500, 502, 503, 504 ], true );
                if ( $is_retryable && $attempt < $max_retries ) {
                    // Issue #153 — on 429 wait as long as the server asks (capped);
                    // otherwise use the exponential backoff.
                    $hint = null;
                    if ( 429 === $code && is_array( $res_body ) ) {
                        $retry_after = function_exists( 'wp_remote_retrieve_header' ) ? (string) wp_remote_retrieve_header( $gen_res, 'retry-after' ) : '';
                        $hint        = PressHub_AI_TTS_Rate_Limiter::parse_retry_delay( $res_body, $retry_after );
                    }
                    if ( null !== $hint ) {
                        $retry_wait_ms     = min( $max_wait_ms, $hint['ms'] + random_int( 250, 1000 ) );
                        $retry_wait_source = $hint['source'];
                    } else {
                        $retry_wait_ms     = (int) ( $backoff_ms * ( 2 ** $attempt ) );
                        $retry_wait_source = 'backoff';
                    }
                    if ( class_exists( 'PressHub_AI_Logger' ) ) {
                        PressHub_AI_Logger::warning( sprintf(
                            '[LogosAI Speech] Retryable %s on model "%s" (attempt %d/%d). Waiting %d ms (%s)...',
                            $is_wp_err ? 'connection error' : "HTTP {$code}",
                            $model,
                            $attempt + 1,
                            $max_retries,
                            $retry_wait_ms,
                            $retry_wait_source
                        ), [
                            'provider'           => 'gemini',
                            'model'              => $model,
                            'http_code'          => $code,
                            'wait_ms'            => $retry_wait_ms,
                            'retry_delay_source' => $retry_wait_source,
                            'server_hint_ms'     => null !== $hint ? $hint['ms'] : null,
                        ] );
                    }
                    PressHub_AI_TTS_Rate_Limiter::sleep_ms( $retry_wait_ms );
                    continue;
                }

                break;
            }
        }

        $action     = $this->get_action();
        $log_action = ( ! empty( $action ) && 'coauthor_draft' !== $action ) ? $action : 'podcast_audio';

        if ( empty( $audio_base64 ) ) {
            $duration_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );
            $err_msg = $last_error ?: __( 'No audio payload received from Gemini Speech model.', 'presshub-ai-editor' );
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( sprintf( '[LogosAI Speech] Synthesis failed for all models: %s', $err_msg ) );
            }
            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_tts_request( $log_action, 'gemini', $configured_model, mb_strlen( $clean_text ), $duration_ms, 'error', $err_msg );
            }
            if ( function_exists( 'presshub_ai_log_prompts' ) ) {
                $sys_desc = ! empty( $sys_instruction ) ? $sys_instruction : ( 'Delivery tone: ' . $style );
                $meta_line = sprintf( 'engine=gemini model=%s voice=%s style=%s speed=%.2f pitch=%.1f chars=%d', $configured_model, $voice_name, $style, $speed, $pitch, mb_strlen( $clean_text ) );
                presshub_ai_log_prompts( 'podcast_tts', $sys_desc, $clean_text, 'ERROR: ' . $err_msg, $meta_line );
            }
            return new WP_Error( $error_code, $err_msg );
        }

        $raw_audio = base64_decode( $audio_base64 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes or encodes an API / transport payload, not obfuscating code.
        if ( false === $raw_audio || '' === $raw_audio ) {
            return new WP_Error( 'decode_failed', __( 'Failed to decode base64 audio from Gemini.', 'presshub-ai-editor' ) );
        }

        $duration_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( sprintf( '[LogosAI Speech] Success with model "%s" in %d ms (raw audio: %d bytes)', $used_model, $duration_ms, strlen( $raw_audio ) ) );
        }
        if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
            PressHub_AI_Token_Logger::log_tts_request( $log_action, 'gemini', $used_model ?: $configured_model, mb_strlen( $clean_text ), $duration_ms, 'success', null, ! empty( $tts_usage ) ? [ 'usage' => $tts_usage ] : [] );
        }

        // If it is PCM data, extract sample rate or default to 24000
        $sample_rate = 24000;
        if ( preg_match( '/rate=(\d+)/i', $mime_type, $m ) ) {
            $sample_rate = (int) $m[1];
        }

        $final_audio = ( $as_wav && substr( $raw_audio, 0, 4 ) !== 'RIFF' ) ? self::pcm_to_wav( $raw_audio, $sample_rate ) : $raw_audio;

        if ( function_exists( 'presshub_ai_log_prompts' ) ) {
            $sys_desc = ! empty( $sys_instruction ) ? $sys_instruction : ( 'Delivery tone: ' . $style );
            $meta_line = sprintf( 'engine=gemini model=%s voice=%s style=%s speed=%.2f pitch=%.1f chars=%d', $used_model ?: $configured_model, $voice_name, $style, $speed, $pitch, mb_strlen( $clean_text ) );
            $resp_desc = sprintf( 'Audio generated (%d bytes, mime: %s)', strlen( (string) $final_audio ), $mime_type );
            presshub_ai_log_prompts( 'podcast_tts', $sys_desc, $clean_text, $resp_desc, $meta_line );
        }

        return $final_audio;
    }

    /**
     * Issue #140: start capturing a generation record (usage reset + start time).
     * Safe when the recorder class is not loaded (isolated unit tests).
     */
    public static function begin_generation_record(): float {
        return class_exists( 'PressHub_AI_Generation_Recorder' ) ? PressHub_AI_Generation_Recorder::begin_call() : microtime( true );
    }

    /**
     * Issue #140: store a generation record for a finished call. Never throws.
     *
     * @return int Record ID, or 0 when nothing was stored.
     */
    public static function finish_generation_record( float $started_at, string $kind, $client, $sys_prompt, $user_prompt, $result, array $extra = [] ): int {
        if ( ! class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            return 0;
        }
        return PressHub_AI_Generation_Recorder::finish_call( $started_at, $kind, $client, $sys_prompt, $user_prompt, $result, $extra );
    }

    /**
     * @param float|null $temperature Explicit temperature override (used to
     *                                lock classify_intent / audio scripts to
     *                                0.0); null uses the provider's configured
     *                                temperature.
     * @param array      $metadata    Optional structured metadata (e.g. Issue
     *                                #61 pool-vs-LLM cap observability keys)
     *                                stored on the success token-log row's
     *                                metadata JSON column. Empty by default so
     *                                every existing call site keeps its current
     *                                behaviour.
     */
    public function call_provider( $sys_prompt, $user_prompt, $json_mode, $files, $temperature = null, array $metadata = [] ) {
        // Issue #140: callers that record themselves (briefing, podcast script,
        // co-author draft/scorecard, copilot chat, research) set
        // $suppress_provider_prompt_log; every other call gets a `generic`
        // generation record below. begin_call() also resets usage capture.
        $generic_record = empty( $this->suppress_provider_prompt_log ) && class_exists( 'PressHub_AI_Generation_Recorder' );
        $generic_t0     = $generic_record ? self::begin_generation_record() : 0.0;

        // Policy fiches match against the call's own material: the user prompt and
        // the system prompt as the caller built it, before the agenda (whose theme
        // titles would otherwise match on every call) and the people fiches.
        $policy_material = ( is_string( $user_prompt ) ? $user_prompt : '' ) . "\n" . ( is_string( $sys_prompt ) ? $sys_prompt : '' );

        // Issue #198: the editor's current agenda goes into every editorial call.
        if ( class_exists( 'PressHub_AI_Editorial_Agenda' ) ) {
            $sys_prompt = PressHub_AI_Editorial_Agenda::apply( $sys_prompt, $this->get_action() );
        }
        // Issue #197: fiches of the people named in the material (after the agenda,
        // so the recorder can rebuild the prompt as sent from both).
        if ( class_exists( 'PressHub_AI_Stakeholders' ) ) {
            $sys_prompt = PressHub_AI_Stakeholders::apply( $sys_prompt, $user_prompt, $this->get_action() );
        }
        // Policy fiches (principles, framing, claims to check) of the policy files
        // in the material; last, so the recorder can rebuild the prompt as sent.
        if ( class_exists( 'PressHub_AI_Policy_Fiches' ) ) {
            $sys_prompt = PressHub_AI_Policy_Fiches::apply( $sys_prompt, $policy_material, $this->get_action() );
        }
        // Fact checks in the editorial memory (claims, photos or videos found false)
        // that the material repeats; after the fiches, matched on the same material.
        if ( class_exists( 'PressHub_AI_Fact_Checks' ) ) {
            $sys_prompt = PressHub_AI_Fact_Checks::apply( $sys_prompt, $policy_material, $this->get_action() );
        }

        // Material the caller cut to fit its limits (noted with
        // PressHub_AI_Knowledge_Cuts::clip_material()) belongs to this call.
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            PressHub_AI_Knowledge_Cuts::start_call( $this->get_action() );
        }

        if ( $this->provider === 'anthropic' ) {
            $result = $this->call_anthropic( $sys_prompt, $user_prompt, $files, $temperature, $metadata );
        } elseif ( $this->provider === 'gemini' ) {
            $result = $this->call_gemini( $sys_prompt, $user_prompt, $json_mode, $files, $temperature, $metadata );
        } elseif ( $this->provider === 'custom_openai' || in_array( $this->provider, [ 'groq', 'mistral', 'deepseek', 'ollama_local' ], true ) || ( ! empty( $this->base_url ) && false === strpos( $this->base_url, 'api.openai.com' ) ) ) {
            $config = is_array( $this->provider_config ) ? $this->provider_config : [
                'type'        => $this->provider,
                'base_url'    => $this->base_url,
                'api_key'     => $this->api_key,
                'model'       => $this->model,
                'temperature' => null === $temperature ? $this->temperature : (float) $temperature,
                'max_tokens'  => $this->max_tokens,
                'timeout'     => $this->timeout,
                'headers'     => $this->headers,
            ];
            $result = $this->call_custom_openai( $config, $sys_prompt, $user_prompt, $json_mode, $files, $temperature, $metadata );
        } else {
            $result = $this->call_openai( $sys_prompt, $user_prompt, $json_mode, $files, $temperature, $metadata );
        }

        if ( empty( $this->suppress_provider_prompt_log ) && function_exists( 'presshub_ai_log_prompts' ) ) {
            $action_map = [
                'coauthor_draft'     => 'draft',
                'coauthor_scorecard' => 'scorecard',
                'briefing_curation'  => 'curation',
                'podcast_script'     => 'podcast_script',
                'copilot_chat'       => 'chat',
                'classify_intent'    => 'classify_intent',
                'summarize_url'      => 'summarize_url',
                'generate_title'     => 'generate_title',
                'research'           => 'research',
            ];
            $action_key = $this->get_action();
            $endpoint   = $action_map[ $action_key ] ?? ( 0 === strpos( $action_key, 'social_copy' ) ? 'social_copy' : $action_key );
            $resp_str   = is_wp_error( $result ) ? ( 'ERROR: ' . $result->get_error_message() ) : (string) $result;
            presshub_ai_log_prompts( $endpoint, $sys_prompt, $user_prompt, $resp_str, $this->get_request_meta() );
        }

        if ( $generic_record ) {
            // The action name is the record's `action` (config.action); no post link.
            $generic_inputs = [];
            if ( is_array( $files ) && ! empty( $files ) ) {
                $generic_inputs['files'] = array_map(
                    static function ( $file ) {
                        return is_string( $file ) ? basename( $file ) : '';
                    },
                    array_values( $files )
                );
            }
            self::finish_generation_record( $generic_t0, 'generic', $this, $sys_prompt, $user_prompt, $result, [ 'inputs' => $generic_inputs, 'config' => $this->generation_record_config ] );
        }

        return $result;
    }

    /**
     * Cache and reasoning token counts from a provider's usage block, for the
     * token log's metadata. Only non-zero counts are returned, so rows without
     * caching or thinking stay as they were.
     *
     * - Gemini: `cachedContentTokenCount` (implicit or explicit cache hits, part of
     *   promptTokenCount) and `thoughtsTokenCount` (thinking tokens, billed as
     *   output but NOT part of candidatesTokenCount).
     * - OpenAI-compatible: `prompt_tokens_details.cached_tokens` and
     *   `completion_tokens_details.reasoning_tokens`.
     * - Anthropic: `cache_read_input_tokens` and `cache_creation_input_tokens`.
     *
     * @param string $format 'gemini', 'openai' or 'anthropic'.
     * @param mixed  $body   Decoded response body.
     * @return array<string,int>
     */
    /** Transient set for a day when Gemini refuses the Flex field (value: the model). */
    const GEMINI_FLEX_UNSUPPORTED = 'presshub_ai_gemini_flex_unsupported';

    /**
     * Whether this Gemini text call asks for the Flex tier: its task is ticked
     * under AI models → Lower-cost Gemini (Flex), and Gemini has not refused
     * the field in the last day. Speech models have no Flex tier.
     */
    private function wants_gemini_flex( bool $is_tts_model ): bool {
        if ( $is_tts_model || ! $this->allow_flex || 'gemini' !== $this->provider || ! class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            return false;
        }
        $tasks = PressHub_AI_Settings_Storage::get_gemini_flex_tasks();
        if ( empty( $tasks ) ) {
            return false;
        }
        if ( function_exists( 'get_transient' ) && false !== get_transient( self::GEMINI_FLEX_UNSUPPORTED ) ) {
            return false;
        }
        if ( ! class_exists( 'PressHub_Model_Tasks' ) ) {
            require_once __DIR__ . '/class-model-tasks.php';
        }
        $task = PressHub_Model_Tasks::task_of_call( $this->module, $this->get_action() );
        return '' !== $task && in_array( $task, $tasks, true );
    }

    /** @var array|null 2.113.0: voice requests recorded by a collecting pass (hash => model, body, chars, cache_file); null when not collecting. */
    private static $tts_collecting = null;
    /** @var string 2.113.0: turn-cache file of the request being collected ('' = not cached). */
    private static $tts_collect_target = '';

    /** Start recording voice requests instead of sending them (synthesize_speech_via_gemini() returns silence). */
    public static function begin_tts_collect(): void {
        self::$tts_collecting     = [];
        self::$tts_collect_target = '';
    }

    /** Stop recording; returns what was recorded: hash => [ model, body, chars, cache_file ]. */
    public static function end_tts_collect(): array {
        $out                      = (array) self::$tts_collecting;
        self::$tts_collecting     = null;
        self::$tts_collect_target = '';
        return $out;
    }

    public static function is_collecting_tts(): bool {
        return null !== self::$tts_collecting;
    }

    /** The turn-cache file the next collected request fills (set by the synthesizer). */
    public static function set_tts_collect_target( string $cache_file ): void {
        self::$tts_collect_target = $cache_file;
    }

    /** Identity of a voice request: its model and exact body. */
    public static function tts_request_hash( string $model, array $body ): string {
        return hash( 'sha256', $model . '|' . (string) wp_json_encode( $body ) );
    }

    /** A silent 24 kHz mono WAV long enough for $chars characters (0.1 s each), for the collecting pass. */
    public static function silent_wav( int $chars ): string {
        $samples = (int) max( 2400, $chars * 2400 );
        return self::pcm_to_wav( str_repeat( "\0", $samples * 2 ), 24000 );
    }

    /**
     * Whether this Gemini call runs as a Batch job (2.112.0): its task is ticked
     * under AI models → Lower-cost Gemini → Tasks on Gemini Batch. Never for a
     * call someone waits on: a client with allow_flex off, or an admin-ajax request.
     *
     * @param string $task Task id; '' maps the call with task_of_call().
     */
    private function wants_gemini_batch( string $task = '' ): bool {
        if ( ! $this->allow_flex || 'gemini' !== $this->provider || ! class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            return false;
        }
        if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
            return false;
        }
        $tasks = PressHub_AI_Settings_Storage::get_gemini_batch_tasks();
        if ( empty( $tasks ) ) {
            return false;
        }
        if ( ! class_exists( 'PressHub_Model_Tasks' ) ) {
            require_once __DIR__ . '/class-model-tasks.php';
        }
        if ( '' === $task ) {
            $task = PressHub_Model_Tasks::task_of_call( $this->module, $this->get_action() );
        }
        return '' !== $task && in_array( $task, $tasks, true );
    }

    /**
     * Send one Gemini request as a Batch job and wait up to the Batch wait.
     * Returns a WP HTTP response holding the answer, or null when Batch did not
     * serve it (an error row "Batch not available (…); sent again on Standard."
     * is logged, and the caller sends the call on Standard).
     *
     * @param int $duration_ms Set to the time the Batch attempt took.
     */
    private function gemini_batch_call( string $model, array $body, string $action, ?int &$duration_ms = null ): ?array {
        require_once __DIR__ . '/class-gemini-batch.php';
        $wait = PressHub_AI_Settings_Storage::get_gemini_batch_wait();
        if ( function_exists( 'set_time_limit' ) ) {
            // Room for the Batch wait plus a Standard retry.
            @set_time_limit( $wait + max( 60, (int) $this->timeout ) + 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }
        $info   = [];
        $start  = microtime( true );
        $answer = PressHub_AI_Gemini_Batch::run_sync( $model, (string) $this->api_key, $body, $wait, $action, $info );
        $duration_ms = (int) round( ( microtime( true ) - $start ) * 1000 );
        if ( null !== $answer ) {
            return PressHub_AI_Gemini_Batch::as_http_response( $answer );
        }
        if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
            PressHub_AI_Token_Logger::log_llm_request( $action, 'gemini', $model, 0, 0, $duration_ms, 'error', sprintf( 'Batch not available (%s); sent again on Standard.', $info['reason'] ), [ 'service_tier' => 'batch', 'batch_fallback' => $info['kind'], 'batch_job' => $info['name'] ] );
        }
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( sprintf( '[Gemini Batch] %s on model "%s" not served by Batch (%s); retrying on Standard.', $action, $model, $info['reason'] ) );
        }
        return null;
    }

    /**
     * Why a Flex call was not served, or null when it was answered.
     * busy: 429 / 503 / 504, refused before it ran, so not billed (Google sheds
     * Flex work and never moves it to Standard on its own). timeout: no answer
     * within the Flex wait; Google may still finish and bill the Flex job, so
     * the Standard retry can mean paying for the call 1.5 times.
     * unsupported: a 400 that names the tier field.
     *
     * @param array|WP_Error $response
     * @return array{kind: string, reason: string}|null
     */
    public static function gemini_flex_turned_away( $response ): ?array {
        if ( is_wp_error( $response ) ) {
            return [ 'kind' => 'timeout', 'reason' => $response->get_error_message() ];
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        $message = is_array( $decoded ) ? trim( (string) ( $decoded['error']['message'] ?? '' ) ) : '';
        if ( 429 === $code || 503 === $code || 504 === $code ) {
            // Google's own words go in the log, so "at capacity" can be told
            // apart from a model or project that Flex does not serve (2.93.1).
            return [ 'kind' => 'busy', 'reason' => 'HTTP ' . $code . ( '' !== $message ? ': ' . substr( $message, 0, 200 ) : '' ) ];
        }
        if ( 400 === $code ) {
            if ( false !== stripos( $message, 'tier' ) ) {
                return [ 'kind' => 'unsupported', 'reason' => 'HTTP 400: ' . substr( $message, 0, 160 ) ];
            }
        }
        return null;
    }

    /**
     * The serving tier of a Gemini answer for the token log: the response's
     * usageMetadata.serviceTier, or the tier asked for when the response does
     * not say. Nothing for Standard, so old and new Standard rows look alike.
     */
    public static function gemini_tier_meta( $body, string $requested ): array {
        if ( 'batch' === $requested ) {
            return [ 'service_tier' => 'batch' ];
        }
        $served = is_array( $body ) ? strtolower( (string) ( $body['usageMetadata']['serviceTier'] ?? '' ) ) : '';
        $served = str_replace( 'service_tier_', '', $served );
        $tier   = ( '' === $served || 'unspecified' === $served ) ? $requested : $served;
        return ( '' === $tier || 'standard' === $tier ) ? [] : [ 'service_tier' => $tier ];
    }

    /**
     * Token counts of a Gemini TTS response (2.90.0), for PressHub_AI_Cost_Estimator:
     * prompt_tokens (text in) and output_tokens (audio out). Empty when not reported.
     *
     * @param mixed $body Decoded generateContent response.
     */
    public static function tts_usage( $body ): array {
        $u = is_array( $body ) && is_array( $body['usageMetadata'] ?? null ) ? $body['usageMetadata'] : [];
        if ( ! isset( $u['promptTokenCount'] ) && ! isset( $u['candidatesTokenCount'] ) ) {
            return [];
        }
        return [
            'prompt_tokens' => max( 0, (int) ( $u['promptTokenCount'] ?? 0 ) ),
            'output_tokens' => max( 0, (int) ( $u['candidatesTokenCount'] ?? 0 ) ),
        ];
    }

    public static function usage_extras( string $format, $body ): array {
        if ( ! is_array( $body ) ) {
            return [];
        }
        $map = [];
        if ( 'gemini' === $format ) {
            $u   = is_array( $body['usageMetadata'] ?? null ) ? $body['usageMetadata'] : [];
            $map = [
                'cached_tokens'   => $u['cachedContentTokenCount'] ?? 0,
                'thoughts_tokens' => $u['thoughtsTokenCount'] ?? 0,
            ];
        } elseif ( 'openai' === $format ) {
            $u   = is_array( $body['usage'] ?? null ) ? $body['usage'] : [];
            $map = [
                'cached_tokens'    => $u['prompt_tokens_details']['cached_tokens'] ?? 0,
                'reasoning_tokens' => $u['completion_tokens_details']['reasoning_tokens'] ?? 0,
            ];
        } elseif ( 'anthropic' === $format ) {
            $u   = is_array( $body['usage'] ?? null ) ? $body['usage'] : [];
            $map = [
                'cached_tokens'         => $u['cache_read_input_tokens'] ?? 0,
                'cache_creation_tokens' => $u['cache_creation_input_tokens'] ?? 0,
            ];
        }
        $out = [];
        foreach ( $map as $key => $value ) {
            if ( is_numeric( $value ) && (int) $value > 0 ) {
                $out[ $key ] = (int) $value;
            }
        }
        return $out;
    }

    /**
     * Normalize a DeepSeek API base URL to the root used by /files endpoints.
     */
    private function deepseek_files_base_url( string $base_url ): string {
        $base = trim( $base_url );
        if ( '' === $base ) {
            return 'https://api.deepseek.com';
        }
        $base = preg_replace( '#/chat/completions/?$#i', '', rtrim( $base, '/' ) );
        $base = preg_replace( '#/v1/?$#i', '', rtrim( (string) $base, '/' ) );
        $base = rtrim( (string) $base, '/' );
        return '' !== $base ? $base : 'https://api.deepseek.com';
    }

    /**
     * Map a local file path and MIME type to a DeepSeek Files API purpose.
     *
     * @return string|WP_Error Purpose string ('text_recognition' or 'user_data') or WP_Error for unsupported types.
     */
    private function deepseek_file_purpose( string $file_path, string $mime ) {
        $mime_l = strtolower( trim( $mime ) );
        $ext    = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );

        $unsupported_exts = [ 'mp4', 'webm', 'mov', 'avi', 'mkv', 'mp3', 'wav', 'ogg', 'm4a', 'flac' ];
        if ( 0 === strpos( $mime_l, 'video/' ) || 0 === strpos( $mime_l, 'audio/' ) || in_array( $ext, $unsupported_exts, true ) ) {
            return new WP_Error(
                'file_error',
                __( 'DeepSeek Files API supports PDFs, documents (Word/PowerPoint), images, and text/spreadsheet files (audio/video are not supported).', 'presshub-ai-editor' )
            );
        }

        $doc_mimes = [
            'application/pdf',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ];
        $doc_exts = [ 'pdf', 'doc', 'docx', 'ppt', 'pptx' ];
        if ( in_array( $mime_l, $doc_mimes, true ) || in_array( $ext, $doc_exts, true ) ) {
            return 'text_recognition';
        }

        $user_data_mimes = [
            'image/jpeg',
            'image/jpg',
            'image/png',
            'image/gif',
            'image/webp',
            'text/plain',
            'text/markdown',
            'text/csv',
            'application/json',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];
        $user_data_exts = [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'txt', 'md', 'csv', 'json', 'xls', 'xlsx' ];
        if ( in_array( $mime_l, $user_data_mimes, true ) || in_array( $ext, $user_data_exts, true ) ) {
            return 'user_data';
        }

        return new WP_Error(
            'file_error',
            __( 'DeepSeek Files API supports PDFs, documents (Word/PowerPoint), images, and text/spreadsheet files (audio/video are not supported).', 'presshub-ai-editor' )
        );
    }

    /**
     * Detect a file's MIME type with extension fallback.
     */
    private function detect_file_mime( string $file_path ): string {
        $mime = '';
        if ( function_exists( 'mime_content_type' ) && is_readable( $file_path ) ) {
            $detected = @mime_content_type( $file_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- fallback below handles failures.
            if ( is_string( $detected ) && '' !== trim( $detected ) ) {
                $mime = strtolower( trim( $detected ) );
            }
        }
        $ext     = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );
        $ext_map = [
            'pdf'  => 'application/pdf',
            'doc'  => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'ppt'  => 'application/vnd.ms-powerpoint',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            'txt'  => 'text/plain',
            'md'   => 'text/markdown',
            'csv'  => 'text/csv',
            'json' => 'application/json',
            'xls'  => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'mp4'  => 'video/mp4',
            'webm' => 'video/webm',
            'mov'  => 'video/quicktime',
            'mp3'  => 'audio/mpeg',
            'wav'  => 'audio/wav',
        ];
        if ( ( '' === $mime || 'application/octet-stream' === $mime ) && isset( $ext_map[ $ext ] ) ) {
            return $ext_map[ $ext ];
        }
        return '' !== $mime ? $mime : 'application/octet-stream';
    }

    /**
     * Upload a local file to the DeepSeek Files API (`POST /files`).
     *
     * Sends fields in the required order: `purpose`, `expires_after[anchor]`,
     * `expires_after[seconds]`, and then `file`.
     *
     * @return string|WP_Error Uploaded file_id (e.g. `file-api-...`) or WP_Error.
     */
    private function upload_deepseek_file( string $file_path, string $api_key, string $base_url, array $extra_headers, int $timeout ) {
        if ( '' === $file_path || ! is_readable( $file_path ) ) {
            return new WP_Error( 'file_error', __( 'The file could not be read for DeepSeek upload.', 'presshub-ai-editor' ) );
        }
        $bytes = @file_get_contents( $file_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads local file to upload to DeepSeek Files API.
        if ( false === $bytes || '' === $bytes ) {
            return new WP_Error( 'file_error', __( 'The file is empty or unreadable for DeepSeek upload.', 'presshub-ai-editor' ) );
        }

        $mime    = $this->detect_file_mime( $file_path );
        $purpose = $this->deepseek_file_purpose( $file_path, $mime );
        if ( is_wp_error( $purpose ) ) {
            return $purpose;
        }

        $filename = preg_replace( '/["\r\n\\\\]+/', '_', basename( $file_path ) );
        if ( ! is_string( $filename ) || '' === $filename ) {
            $filename = 'document.bin';
        }

        $boundary = '----PressHubDeepSeek' . bin2hex( random_bytes( 12 ) );
        $eol      = "\r\n";
        $body     = '';

        // Required DeepSeek order: purpose MUST precede file.
        foreach ( [
            'purpose'                => $purpose,
            'expires_after[anchor]'  => 'created_at',
            'expires_after[seconds]' => '3600',
        ] as $field_name => $field_value ) {
            $body .= '--' . $boundary . $eol;
            $body .= 'Content-Disposition: form-data; name="' . $field_name . '"' . $eol . $eol;
            $body .= $field_value . $eol;
        }

        $body .= '--' . $boundary . $eol;
        $body .= 'Content-Disposition: form-data; name="file"; filename="' . $filename . '"' . $eol;
        $body .= 'Content-Type: ' . $mime . $eol . $eol;
        $body .= $bytes . $eol;
        $body .= '--' . $boundary . '--' . $eol;

        $headers = [];
        foreach ( $extra_headers as $hk => $hv ) {
            $hk_trim = trim( (string) $hk );
            if ( '' === $hk_trim || 0 === strcasecmp( $hk_trim, 'Content-Type' ) ) {
                continue;
            }
            $headers[ $hk_trim ] = (string) $hv;
        }
        if ( '' !== $api_key ) {
            $headers['Authorization'] = 'Bearer ' . $api_key;
        }
        $headers['Content-Type'] = 'multipart/form-data; boundary=' . $boundary;

        $endpoint   = $this->deepseek_files_base_url( $base_url ) . '/files';
        $start_time = microtime( true );
        $response   = wp_remote_post( $endpoint, [
            'headers' => $headers,
            'body'    => $body,
            'timeout' => max( 120, $timeout ),
        ] );
        $duration_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );

        if ( is_wp_error( $response ) ) {
            $this->log_provider_error( 'deepseek', $this->model, 'DeepSeek file upload failed: ' . $response->get_error_message(), $response, $duration_ms );
            return new WP_Error( 'deepseek_file_upload_failed', $response->get_error_message() );
        }

        $code    = (int) wp_remote_retrieve_response_code( $response );
        $decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( $code >= 200 && $code < 300 && is_array( $decoded ) && ! empty( $decoded['id'] ) && is_string( $decoded['id'] ) ) {
            return trim( $decoded['id'] );
        }

        $err_msg = is_array( $decoded ) && ! empty( $decoded['error']['message'] )
            ? (string) $decoded['error']['message']
            : sprintf( /* translators: %d: HTTP status code */ __( 'DeepSeek Files API returned HTTP %d during file upload.', 'presshub-ai-editor' ), $code );
        $this->log_provider_error( 'deepseek', $this->model, $err_msg, $response, $duration_ms );
        return new WP_Error( 'deepseek_file_upload_failed', $err_msg );
    }

    /**
     * Best-effort delete of an uploaded DeepSeek file (`DELETE /files/:file_id`).
     */
    private function delete_deepseek_file( string $file_id, string $api_key, string $base_url, array $extra_headers ): void {
        $file_id = trim( $file_id );
        if ( '' === $file_id || ! function_exists( 'wp_remote_request' ) ) {
            return;
        }
        $headers = [];
        foreach ( $extra_headers as $hk => $hv ) {
            $hk_trim = trim( (string) $hk );
            if ( '' === $hk_trim || 0 === strcasecmp( $hk_trim, 'Content-Type' ) ) {
                continue;
            }
            $headers[ $hk_trim ] = (string) $hv;
        }
        if ( '' !== $api_key ) {
            $headers['Authorization'] = 'Bearer ' . $api_key;
        }
        $endpoint = $this->deepseek_files_base_url( $base_url ) . '/files/' . rawurlencode( $file_id );
        $response = wp_remote_request( $endpoint, [
            'method'  => 'DELETE',
            'headers' => $headers,
            'timeout' => 15,
        ] );
        if ( is_wp_error( $response ) ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Failed to delete temporary DeepSeek file.', [
                    'provider' => 'deepseek',
                    'file_id'  => $file_id,
                    'error'    => $response->get_error_message(),
                ] );
            }
            return;
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( $code < 200 || $code >= 300 ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::debug( 'Temporary DeepSeek file deletion returned non-2xx status.', [
                    'provider'  => 'deepseek',
                    'file_id'   => $file_id,
                    'http_code' => $code,
                ] );
            }
        }
    }

    /**
     * Call a custom OpenAI-compatible chat completions endpoint.
     *
     * @param array|null  $provider_config Provider configuration record.
     * @param string      $sys_prompt      System prompt.
     * @param string      $user_prompt     User prompt.
     * @param bool        $json_mode       Whether to request JSON object response format.
     * @param array       $files           Uploaded files (supported for DeepSeek via the Files API).
     * @param float|null  $temperature     Explicit temperature override.
     * @param array       $metadata        Optional token-log metadata to attach on success.
     * @return string|WP_Error Response text or WP_Error on failure.
     */
    public function call_custom_openai( $provider_config, $sys_prompt, $user_prompt, $json_mode = false, $files = [], $temperature = null, array $metadata = [] ) {
        if ( ! is_array( $provider_config ) ) {
            $provider_config = is_array( $this->provider_config ) ? $this->provider_config : [
                'base_url'    => $this->base_url,
                'api_key'     => $this->api_key,
                'model'       => $this->model,
                'temperature' => $this->temperature,
                'max_tokens'  => $this->max_tokens,
                'timeout'     => $this->timeout,
                'headers'     => $this->headers,
            ];
        }

        $provider_name = ! empty( $provider_config['type'] ) ? $provider_config['type'] : 'custom_openai';

        if ( ! empty( $files ) && 'deepseek' !== $provider_name ) {
            return new WP_Error( 'file_error', __( 'Custom OpenAI endpoints do not support direct PDF/Audio uploads natively in this integration. Please select Google Gemini, Anthropic (PDF), or DeepSeek (deepseek-flash) for files.', 'presshub-ai-editor' ) );
        }

        $base_url = trim( (string) ( $provider_config['base_url'] ?? '' ) );
        if ( empty( $base_url ) ) {
            return new WP_Error( 'invalid_base_url', __( 'Custom endpoint base URL is missing.', 'presshub-ai-editor' ) );
        }

        // Endpoint URL: append /chat/completions if not present
        if ( preg_match( '#/chat/completions/?$#i', $base_url ) ) {
            $endpoint_url = rtrim( $base_url, '/' );
        } else {
            $endpoint_url = rtrim( $base_url, '/' ) . '/chat/completions';
        }

        $model = ! empty( $provider_config['model'] ) ? $provider_config['model'] : ( $provider_config['default_model'] ?? 'default' );
        $model = preg_replace( '#^models/#', '', $model );

        $max_tokens = isset( $provider_config['max_tokens'] ) ? max( 1, (int) $provider_config['max_tokens'] ) : PressHub_AI_Provider_Defaults::default_max_tokens();
        $temp       = null !== $temperature ? (float) $temperature : ( isset( $provider_config['temperature'] ) ? (float) $provider_config['temperature'] : PressHub_AI_Provider_Defaults::default_temperature() );
        $timeout    = isset( $provider_config['timeout'] ) ? max( 1, (int) $provider_config['timeout'] ) : PressHub_AI_Provider_Defaults::DEFAULT_TIMEOUT;

        $api_key       = trim( (string) ( $provider_config['api_key'] ?? '' ) );
        $extra_headers = ( ! empty( $provider_config['headers'] ) && is_array( $provider_config['headers'] ) ) ? $provider_config['headers'] : [];

        $uploaded_file_ids = [];
        $user_content      = $user_prompt;
        if ( ! empty( $files ) && 'deepseek' === $provider_name ) {
            $content_parts = [];
            foreach ( $files as $file_path ) {
                $fid = $this->upload_deepseek_file( (string) $file_path, $api_key, $base_url, $extra_headers, $timeout );
                if ( is_wp_error( $fid ) ) {
                    foreach ( $uploaded_file_ids as $prev_id ) {
                        $this->delete_deepseek_file( $prev_id, $api_key, $base_url, $extra_headers );
                    }
                    return $fid;
                }
                $uploaded_file_ids[] = $fid;
                $content_parts[]     = [
                    'type'    => 'file',
                    'file_id' => $fid,
                ];
            }
            $content_parts[] = [
                'type' => 'text',
                'text' => $user_prompt,
            ];
            $user_content = $content_parts;
        }

        $messages = [];
        if ( '' !== (string) $sys_prompt ) {
            $messages[] = [ 'role' => 'system', 'content' => $sys_prompt ];
        }
        $messages[] = [ 'role' => 'user', 'content' => $user_content ];

        $body = [
            'model'       => $model,
            'messages'    => $messages,
            'max_tokens'  => $max_tokens,
            'temperature' => $temp,
        ];
        if ( $json_mode ) {
            $body['response_format'] = [ 'type' => 'json_object' ];
        }

        $headers = [
            'Content-Type' => 'application/json',
        ];

        if ( '' !== $api_key ) {
            $headers['Authorization'] = 'Bearer ' . $api_key;
        }

        if ( ! empty( $extra_headers ) ) {
            foreach ( $extra_headers as $hk => $hv ) {
                if ( '' !== trim( (string) $hk ) ) {
                    $headers[ trim( (string) $hk ) ] = (string) $hv;
                }
            }
        }

        $start_time = microtime( true );
        $action     = $this->get_action();

        try {
            $response = wp_remote_post( $endpoint_url, [
                'headers' => $headers,
                'body'    => wp_json_encode( $body ),
                'timeout' => $timeout,
            ] );
        } finally {
            foreach ( $uploaded_file_ids as $fid ) {
                $this->delete_deepseek_file( $fid, $api_key, $base_url, $extra_headers );
            }
        }

        $duration_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );

        if ( is_wp_error( $response ) ) {
            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_llm_request( $action, $provider_name, $model, 0, 0, $duration_ms, 'error', $response->get_error_message() );
            }
            $this->log_provider_error( $provider_name, $model, $response->get_error_message(), $response, $duration_ms );
            return $response;
        }

        $res_body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( isset( $res_body['choices'][0]['message']['content'] ) ) {
            $prompt_tokens     = (int) ( $res_body['usage']['prompt_tokens'] ?? 0 );
            $completion_tokens = (int) ( $res_body['usage']['completion_tokens'] ?? 0 );
            $finish_reason     = (string) ( $res_body['choices'][0]['finish_reason'] ?? '' );

            if ( 'length' === $finish_reason ) {
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning( sprintf( 'LLM output truncated: provider "%s", model "%s" reached maximum output tokens limit (%d tokens).', $provider_name, $model, $max_tokens ) );
                }
                if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                    PressHub_AI_Token_Logger::log_llm_request( $action, $provider_name, $model, $prompt_tokens, $completion_tokens, $duration_ms, 'error', 'LLM output truncated: maximum output tokens limit reached (finish_reason: length).', [ 'truncated' => true, 'finish_reason' => 'length', 'max_tokens' => $max_tokens ] );
                }
                return new WP_Error( 'output_truncated', __( 'The AI response was truncated because it reached the maximum output tokens limit. Please increase Maximum Output Tokens in settings or request a shorter response.', 'presshub-ai-editor' ) );
            }

            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_llm_request( $action, $provider_name, $model, $prompt_tokens, $completion_tokens, $duration_ms, 'success', null, array_merge( $metadata, self::usage_extras( 'openai', $res_body ) ) );
            }
            return $res_body['choices'][0]['message']['content'];
        }
        if ( isset( $res_body['error']['message'] ) ) {
            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_llm_request( $action, $provider_name, $model, 0, 0, $duration_ms, 'error', $res_body['error']['message'] );
            }
            $this->log_provider_error( $provider_name, $model, $res_body['error']['message'], $response, $duration_ms );
            return new WP_Error( 'api_error', $res_body['error']['message'] );
        }

        if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
            PressHub_AI_Token_Logger::log_llm_request( $action, $provider_name, $model, 0, 0, $duration_ms, 'error', 'Invalid response from custom endpoint.' );
        }
        $this->log_provider_error( $provider_name, $model, 'Invalid response from custom endpoint.', $response, $duration_ms );
        return new WP_Error( 'api_error', __( 'Invalid response from custom endpoint.', 'presshub-ai-editor' ) );
    }

    private function call_openai( $sys_prompt, $user_prompt, $json_mode, $files, $temperature = null, array $metadata = [] ) {
        if ( ! empty( $files ) ) {
            return new WP_Error( 'file_error', __( 'OpenAI chat completions do not support direct PDF/Audio uploads natively in this basic integration. Please select Google Gemini for multi-modal files.', 'presshub-ai-editor' ) );
        }

        $body = [
            'model' => $this->model,
            'messages' => [
                [ 'role' => 'system', 'content' => $sys_prompt ],
                [ 'role' => 'user', 'content' => $user_prompt ]
            ],
            'max_tokens' => $this->max_tokens,
            'temperature' => null === $temperature ? $this->temperature : (float) $temperature
        ];
        if ( $json_mode ) $body['response_format'] = [ 'type' => 'json_object' ];

        $headers = [
            'Authorization' => 'Bearer ' . $this->api_key,
            'Content-Type'  => 'application/json'
        ];
        // P6: optional OpenAI-Organization header, set on the provider in Connections (#309 E1).
        $org = is_array( $this->headers ) ? trim( (string) ( $this->headers['OpenAI-Organization'] ?? '' ) ) : '';
        if ( '' !== $org ) {
            $headers['OpenAI-Organization'] = $org;
        }

        $start_time = microtime( true );
        $action     = $this->get_action();

        $response = wp_remote_post( 'https://api.openai.com/v1/chat/completions', [
            'headers' => $headers,
            'body' => wp_json_encode( $body ),
            'timeout' => $this->timeout
        ] );

        $duration_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );

        if ( is_wp_error( $response ) ) {
            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_llm_request( $action, 'openai', $this->model, 0, 0, $duration_ms, 'error', $response->get_error_message() );
            }
            $this->log_provider_error( 'openai', $this->model, $response->get_error_message(), $response, $duration_ms );
            return $response;
        }
        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( isset( $body['choices'][0]['message']['content'] ) ) {
            $prompt_tokens     = (int) ( $body['usage']['prompt_tokens'] ?? 0 );
            $completion_tokens = (int) ( $body['usage']['completion_tokens'] ?? 0 );
            $finish_reason     = (string) ( $body['choices'][0]['finish_reason'] ?? '' );

            if ( 'length' === $finish_reason ) {
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning( sprintf( 'LLM output truncated: provider "openai", model "%s" reached maximum output tokens limit (%d tokens).', $this->model, $this->max_tokens ) );
                }
                if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                    PressHub_AI_Token_Logger::log_llm_request( $action, 'openai', $this->model, $prompt_tokens, $completion_tokens, $duration_ms, 'error', 'LLM output truncated: maximum output tokens limit reached (finish_reason: length).', [ 'truncated' => true, 'finish_reason' => 'length', 'max_tokens' => $this->max_tokens ] );
                }
                return new WP_Error( 'output_truncated', __( 'The AI response was truncated because it reached the maximum output tokens limit. Please increase Maximum Output Tokens in settings or request a shorter response.', 'presshub-ai-editor' ) );
            }

            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_llm_request( $action, 'openai', $this->model, $prompt_tokens, $completion_tokens, $duration_ms, 'success', null, array_merge( $metadata, self::usage_extras( 'openai', $body ) ) );
            }
            return $body['choices'][0]['message']['content'];
        }
        if ( isset( $body['error']['message'] ) ) {
            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_llm_request( $action, 'openai', $this->model, 0, 0, $duration_ms, 'error', $body['error']['message'] );
            }
            $this->log_provider_error( 'openai', $this->model, $body['error']['message'], $response, $duration_ms );
            return new WP_Error( 'api_error', $body['error']['message'] );
        }
        if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
            PressHub_AI_Token_Logger::log_llm_request( $action, 'openai', $this->model, 0, 0, $duration_ms, 'error', 'Invalid response from OpenAI.' );
        }
        $this->log_provider_error( 'openai', $this->model, 'Invalid response from OpenAI.', $response, $duration_ms );
        return new WP_Error( 'api_error', __( 'Invalid response from OpenAI.', 'presshub-ai-editor' ) );
    }

    private function call_anthropic( $sys_prompt, $user_prompt, $files, $temperature = null, array $metadata = [] ) {
        $content_array = [];
        
        foreach ( $files as $file_path ) {
            $mime = mime_content_type( $file_path );
            if ( $mime === 'application/pdf' ) {
                $content_array[] = [
                    'type' => 'document',
                    'source' => [
                        'type' => 'base64',
                        'media_type' => 'application/pdf',
                        'data' => base64_encode( file_get_contents( $file_path ) ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- decodes or encodes an API / transport payload, not obfuscating code.
                    ]
                ];
            } else {
                return new WP_Error( 'file_error', __( 'Anthropic only supports PDF document uploads. Audio/Video not supported.', 'presshub-ai-editor' ) );
            }
        }
        
        $content_array[] = [
            'type' => 'text',
            'text' => $user_prompt
        ];

        // P6: the anthropic-version header, set on the provider in Connections (#309 E1).
        $version = $this->anthropic_version();

        $start_time = microtime( true );
        $action     = $this->get_action();

        $response = wp_remote_post( 'https://api.anthropic.com/v1/messages', [
            'headers' => [
                'x-api-key' => $this->api_key,
                'anthropic-version' => $version,
                'Content-Type' => 'application/json'
            ],
            'body' => wp_json_encode( [
                'model' => $this->model,
                'system' => $sys_prompt,
                'messages' => [
                    [ 'role' => 'user', 'content' => $content_array ]
                ],
                'max_tokens' => $this->max_tokens,
                'temperature' => null === $temperature ? $this->temperature : (float) $temperature
            ] ),
            'timeout' => $this->timeout
        ] );

        $duration_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );

        if ( is_wp_error( $response ) ) {
            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_llm_request( $action, 'anthropic', $this->model, 0, 0, $duration_ms, 'error', $response->get_error_message() );
            }
            $this->log_provider_error( 'anthropic', $this->model, $response->get_error_message(), $response, $duration_ms );
            return $response;
        }
        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( isset( $body['content'][0]['text'] ) ) {
            $prompt_tokens     = (int) ( $body['usage']['input_tokens'] ?? 0 );
            $completion_tokens = (int) ( $body['usage']['output_tokens'] ?? 0 );
            $stop_reason       = (string) ( $body['stop_reason'] ?? '' );

            if ( in_array( $stop_reason, [ 'max_tokens', 'length' ], true ) ) {
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning( sprintf( 'LLM output truncated: provider "anthropic", model "%s" reached maximum output tokens limit (%d tokens).', $this->model, $this->max_tokens ) );
                }
                if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                    PressHub_AI_Token_Logger::log_llm_request( $action, 'anthropic', $this->model, $prompt_tokens, $completion_tokens, $duration_ms, 'error', 'LLM output truncated: maximum output tokens limit reached (stop_reason: max_tokens).', [ 'truncated' => true, 'stop_reason' => $stop_reason, 'max_tokens' => $this->max_tokens ] );
                }
                return new WP_Error( 'output_truncated', __( 'The AI response was truncated because it reached the maximum output tokens limit. Please increase Maximum Output Tokens in settings or request a shorter response.', 'presshub-ai-editor' ) );
            }

            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_llm_request( $action, 'anthropic', $this->model, $prompt_tokens, $completion_tokens, $duration_ms, 'success', null, array_merge( $metadata, self::usage_extras( 'anthropic', $body ) ) );
            }
            return $body['content'][0]['text'];
        }
        if ( isset( $body['error']['message'] ) ) {
            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_llm_request( $action, 'anthropic', $this->model, 0, 0, $duration_ms, 'error', $body['error']['message'] );
            }
            $this->log_provider_error( 'anthropic', $this->model, $body['error']['message'], $response, $duration_ms );
            return new WP_Error( 'api_error', $body['error']['message'] );
        }
        if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
            PressHub_AI_Token_Logger::log_llm_request( $action, 'anthropic', $this->model, 0, 0, $duration_ms, 'error', 'Invalid response from Anthropic.' );
        }
        $this->log_provider_error( 'anthropic', $this->model, 'Invalid response from Anthropic.', $response, $duration_ms );
        return new WP_Error( 'api_error', __( 'Invalid response from Anthropic.', 'presshub-ai-editor' ) );
    }

    private function call_gemini( $sys_prompt, $user_prompt, $json_mode, $files, $temperature = null, array $metadata = [] ) {
        // S-1: the API key travels in the x-goog-api-key header (as in the
        // speech calls), NEVER in the URL query string — URLs end up in
        // server access logs, proxies, CDNs and referer headers.
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . $this->model . ':generateContent';
        
        $is_tts_model = ( false !== stripos( (string) $this->model, 'tts' ) || false !== stripos( (string) $this->model, 'audio' ) );
        if ( $is_tts_model && ! empty( $sys_prompt ) ) {
            $user_prompt = trim( $sys_prompt . "\n\n" . $user_prompt );
            $sys_prompt  = '';
        }

        $parts = [];
        foreach ( $files as $file_path ) {
            $mime = mime_content_type( $file_path );
            $parts[] = [
                'inlineData' => [
                    'mimeType' => $mime,
                    'data' => base64_encode( file_get_contents( $file_path ) ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- decodes or encodes an API / transport payload, not obfuscating code.
                ]
            ];
        }
        $parts[] = [ 'text' => $user_prompt ];

        $body = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => $parts
                ]
            ]
        ];

        if ( ! empty( $sys_prompt ) && ! $is_tts_model ) {
            $body['systemInstruction'] = [
                'parts' => [ [ 'text' => $sys_prompt ] ]
            ];
        }
        
        $body['generationConfig'] = [
            'temperature'     => null === $temperature ? $this->temperature : (float) $temperature,
            'maxOutputTokens' => $this->max_tokens,
        ];
        if ( $json_mode ) {
            $body['generationConfig']['responseMimeType'] = 'application/json';
        }

        $action  = $this->get_action();
        $referer = function_exists( 'home_url' ) ? trailingslashit( home_url() ) : 'https://presshub.cy/';
        $request = [
            'headers' => [
                'Content-Type'   => 'application/json',
                'x-goog-api-key' => $this->api_key,
                'Referer'        => $referer,
            ],
            'timeout' => $this->timeout,
        ];

        // Gemini Flex tier (2.92.0): half price, slower, shed when Google is busy.
        // A Flex call that is turned away or not answered within the Flex wait is
        // sent again on Standard, so a task never fails because of Flex.
        $tier = '';
        // Gemini Batch (2.112.0): half price as a Batch job; not served within the
        // Batch wait, the call goes on Standard (a Batch task never tries Flex).
        if ( ! $is_tts_model && $this->wants_gemini_batch() ) {
            $batched = $this->gemini_batch_call( (string) $this->model, $body, $action, $duration_ms );
            if ( null !== $batched ) {
                $response = $batched;
                $tier     = 'batch';
            } else {
                $tier = 'batch_fallback';
            }
        } elseif ( $this->wants_gemini_flex( $is_tts_model ) ) {
            $flex_body                = $body;
            $flex_body['serviceTier'] = 'flex';
            $flex_wait                = PressHub_AI_Settings_Storage::get_gemini_flex_wait();
            if ( function_exists( 'set_time_limit' ) ) {
                // Room for the Flex wait plus a Standard retry.
                @set_time_limit( $flex_wait + max( 60, (int) $this->timeout ) + 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            }
            $start_time               = microtime( true );
            $response                 = wp_remote_post( $url, [ 'body' => wp_json_encode( $flex_body ), 'timeout' => $flex_wait ] + $request );
            $duration_ms              = (int) round( ( microtime( true ) - $start_time ) * 1000 );
            $turned_away              = self::gemini_flex_turned_away( $response );
            if ( null === $turned_away ) {
                $tier = 'flex';
            } else {
                if ( 'unsupported' === $turned_away['kind'] && function_exists( 'set_transient' ) ) {
                    // The model or the API refused the field: stop asking for a day.
                    set_transient( self::GEMINI_FLEX_UNSUPPORTED, (string) $this->model, DAY_IN_SECONDS );
                }
                if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                    PressHub_AI_Token_Logger::log_llm_request( $action, 'gemini', $this->model, 0, 0, $duration_ms, 'error', sprintf( 'Flex not available (%s); sent again on Standard.', $turned_away['reason'] ), [ 'service_tier' => 'flex', 'flex_fallback' => $turned_away['kind'] ] );
                }
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::info( sprintf( '[Gemini Flex] %s on model "%s" not served on Flex (%s); retrying on Standard.', $action, $this->model, $turned_away['reason'] ) );
                }
            }
        }
        if ( 'batch_fallback' === $tier ) {
            $tier = '';
        }
        if ( 'flex' !== $tier && 'batch' !== $tier ) {
            $start_time  = microtime( true );
            $response    = wp_remote_post( $url, [ 'body' => wp_json_encode( $body ) ] + $request );
            $duration_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );
        }

        if ( is_wp_error( $response ) ) {
            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_llm_request( $action, 'gemini', $this->model, 0, 0, $duration_ms, 'error', $response->get_error_message() );
            }
            // D-3: surface provider failures in the server log; the error
            // itself still propagates to the caller unchanged.
            $this->log_provider_error( 'gemini', $this->model, $response->get_error_message(), $response, $duration_ms );
            return $response;
        }
        $http_code = (int) wp_remote_retrieve_response_code( $response );
        $body      = json_decode( wp_remote_retrieve_body( $response ), true );

        $candidate         = ( is_array( $body ) && isset( $body['candidates'][0] ) && is_array( $body['candidates'][0] ) ) ? $body['candidates'][0] : [];
        $prompt_tokens     = (int) ( $body['usageMetadata']['promptTokenCount'] ?? 0 );
        $completion_tokens = (int) ( $body['usageMetadata']['candidatesTokenCount'] ?? 0 );
        $finish_reason     = (string) ( $candidate['finishReason'] ?? ( $candidate['finish_reason'] ?? '' ) );
        $block_reason      = (string) ( $body['promptFeedback']['blockReason'] ?? '' );

        if ( in_array( strtoupper( $finish_reason ), [ 'MAX_TOKENS', 'LENGTH' ], true ) ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( sprintf( 'LLM output truncated: provider "gemini", model "%s" reached maximum output tokens limit (%d tokens).', $this->model, $this->max_tokens ) );
            }
            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_llm_request( $action, 'gemini', $this->model, $prompt_tokens, $completion_tokens, $duration_ms, 'error', 'LLM output truncated: maximum output tokens limit reached (finishReason: MAX_TOKENS).', array_merge( [ 'truncated' => true, 'finish_reason' => $finish_reason, 'max_tokens' => $this->max_tokens ], self::usage_extras( 'gemini', $body ), self::gemini_tier_meta( $body, $tier ) ) );
            }
            return new WP_Error( 'output_truncated', __( 'The AI response was truncated because it reached the maximum output tokens limit. Please increase Maximum Output Tokens in settings or request a shorter response.', 'presshub-ai-editor' ) );
        }

        $parts        = ( isset( $candidate['content']['parts'] ) && is_array( $candidate['content']['parts'] ) ) ? $candidate['content']['parts'] : [];
        $answer_parts = [];
        $any_parts    = [];
        foreach ( $parts as $part ) {
            if ( ! is_array( $part ) || ! isset( $part['text'] ) ) {
                continue;
            }
            $part_text   = (string) $part['text'];
            $any_parts[] = $part_text;
            if ( empty( $part['thought'] ) ) {
                $answer_parts[] = $part_text;
            }
        }
        $extracted_parts = ! empty( $answer_parts ) ? $answer_parts : $any_parts;
        if ( ! empty( $extracted_parts ) ) {
            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_llm_request( $action, 'gemini', $this->model, $prompt_tokens, $completion_tokens, $duration_ms, 'success', null, array_merge( $metadata, self::usage_extras( 'gemini', $body ), self::gemini_tier_meta( $body, $tier ) ) );
            }
            return implode( '', $extracted_parts );
        }
        if ( isset( $body['error']['message'] ) ) {
            if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
                PressHub_AI_Token_Logger::log_llm_request( $action, 'gemini', $this->model, 0, 0, $duration_ms, 'error', $body['error']['message'] );
            }
            $this->log_provider_error( 'gemini', $this->model, $body['error']['message'], $response, $duration_ms );
            return new WP_Error( 'api_error', $body['error']['message'] );
        }

        $reason_parts = [];
        if ( $http_code >= 400 || 0 === $http_code ) {
            $reason_parts[] = sprintf( 'HTTP %d', $http_code );
        }
        if ( '' !== $finish_reason ) {
            $reason_parts[] = 'finishReason: ' . $finish_reason;
        }
        if ( '' !== $block_reason ) {
            $reason_parts[] = 'blockReason: ' . $block_reason;
        }
        $err_msg = ! empty( $reason_parts )
            ? sprintf( 'Invalid response from Gemini (%s).', implode( ', ', $reason_parts ) )
            : __( 'Invalid response from Gemini.', 'presshub-ai-editor' );

        if ( class_exists( 'PressHub_AI_Token_Logger' ) ) {
            PressHub_AI_Token_Logger::log_llm_request( $action, 'gemini', $this->model, $prompt_tokens, $completion_tokens, $duration_ms, 'error', $err_msg, array_merge( self::usage_extras( 'gemini', $body ), self::gemini_tier_meta( $body, $tier ) ) );
        }
        $this->log_provider_error( 'gemini', $this->model, $err_msg, $response, $duration_ms );
        return new WP_Error( 'api_error', $err_msg );
    }
    /**
     * Dynamically fetch available models from a provider's models API endpoint.
     *
     * Supports OpenAI, Anthropic, Gemini, Groq, Mistral, DeepSeek, Ollama,
     * and Custom OpenAI-compatible endpoints.
     *
     * @param array|string|null $provider_config Optional provider configuration array or ID.
     * @return array|WP_Error List of model string identifiers or WP_Error on failure.
     */
    public function fetch_remote_models( $provider_config = null ) {
        if ( is_array( $provider_config ) ) {
            $this->set_provider_config( $provider_config );
        } elseif ( is_string( $provider_config ) && '' !== trim( $provider_config ) ) {
            $store_prov = PressHub_AI_Provider_Store::get( trim( $provider_config ) );
            if ( $store_prov ) {
                $this->set_provider_config( $store_prov );
            } else {
                $tmpl = PressHub_AI_Provider_Defaults::get_template( trim( $provider_config ) );
                if ( $tmpl ) {
                    $this->set_provider_config( $tmpl );
                }
            }
        }

        $type     = ! empty( $this->provider ) ? $this->provider : 'openai';
        $api_key  = $this->api_key;
        $base_url = trim( (string) $this->base_url );

        // If API key is empty or masked, try looking up saved provider by ID
        if ( ( empty( $api_key ) || false !== strpos( $api_key, '•' ) ) && ! empty( $this->provider_id ) ) {
            if ( class_exists( 'PressHub_AI_Provider_Store' ) ) {
                $saved = PressHub_AI_Provider_Store::get( (string) $this->provider_id );
                if ( ! empty( $saved['api_key'] ) ) {
                    $api_key = $saved['api_key'];
                    $this->api_key = $api_key;
                }
            }
        }

        // Another Connections provider of the same type if still empty (#237).
        if ( empty( $api_key ) || false !== strpos( $api_key, '•' ) ) {
            $api_key = self::lookup_provider_key_by_type( (string) $type );
        }

        if ( empty( $api_key ) && 'ollama_local' !== $type ) {
            return new WP_Error( 'no_api_key', __( 'API key is required to discover available models.', 'presshub-ai-editor' ) );
        }

        $models = [];

        if ( 'anthropic' === $type ) {
            $version = $this->anthropic_version();
            $headers = [
                'x-api-key'         => $api_key,
                'anthropic-version' => $version,
                'Content-Type'      => 'application/json',
            ];
            if ( ! empty( $this->headers ) && is_array( $this->headers ) ) {
                $headers = array_merge( $headers, $this->headers );
            }

            $endpoint = ! empty( $base_url ) ? rtrim( $base_url, '/' ) . '/models' : 'https://api.anthropic.com/v1/models';
            $response = wp_remote_get( $endpoint, [
                'headers' => $headers,
                'timeout' => 30,
            ] );

            if ( is_wp_error( $response ) ) {
                return $response;
            }

            $code     = wp_remote_retrieve_response_code( $response );
            $res_body = json_decode( wp_remote_retrieve_body( $response ), true );

            if ( $code < 200 || $code >= 300 || ! is_array( $res_body ) ) {
                $msg = $res_body['error']['message'] ?? sprintf( /* translators: %d: code. */ __( 'Anthropic API returned HTTP %d', 'presshub-ai-editor' ), $code );
                return new WP_Error( 'api_error', $msg );
            }

            if ( isset( $res_body['data'] ) && is_array( $res_body['data'] ) ) {
                foreach ( $res_body['data'] as $item ) {
                    if ( isset( $item['id'] ) && is_string( $item['id'] ) ) {
                        $models[] = trim( $item['id'] );
                    }
                }
            }
        } elseif ( 'gemini' === $type ) {
            $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models?key=' . rawurlencode( $api_key );
            if ( ! empty( $base_url ) ) {
                $base = preg_replace( '#/models/?$#i', '', rtrim( $base_url, '/' ) );
                $endpoint = $base . '/models?key=' . rawurlencode( $api_key );
            }

            $referer  = function_exists( 'home_url' ) ? trailingslashit( home_url() ) : 'https://presshub.cy/';
            $headers  = [
                'x-goog-api-key' => $api_key,
                'Content-Type'   => 'application/json',
                'Referer'        => $referer,
            ];
            if ( ! empty( $this->headers ) && is_array( $this->headers ) ) {
                $headers = array_merge( $headers, $this->headers );
            }

            // 2.94.1: Google pages the list (50 by default); read every page.
            $page_token = '';
            for ( $page = 0; $page < 10; $page++ ) {
                $url      = $endpoint . '&pageSize=1000' . ( '' !== $page_token ? '&pageToken=' . rawurlencode( $page_token ) : '' );
                $response = wp_remote_get( $url, [
                    'headers' => $headers,
                    'timeout' => 30,
                ] );

                if ( is_wp_error( $response ) ) {
                    return $response;
                }

                $code     = wp_remote_retrieve_response_code( $response );
                $res_body = json_decode( wp_remote_retrieve_body( $response ), true );

                if ( $code < 200 || $code >= 300 || ! is_array( $res_body ) ) {
                    $msg = $res_body['error']['message'] ?? sprintf( /* translators: %d: code. */ __( 'Google Gemini API returned HTTP %d', 'presshub-ai-editor' ), $code );
                    return new WP_Error( 'api_error', $msg );
                }

                if ( isset( $res_body['models'] ) && is_array( $res_body['models'] ) ) {
                    foreach ( $res_body['models'] as $item ) {
                        $raw_name = $item['name'] ?? ( $item['id'] ?? '' );
                        if ( is_string( $raw_name ) && '' !== trim( $raw_name ) ) {
                            $m = preg_replace( '#^models/#', '', trim( $raw_name ) );
                            if ( '' !== $m ) {
                                $models[] = $m;
                            }
                        }
                    }
                }
                $page_token = (string) ( $res_body['nextPageToken'] ?? '' );
                if ( '' === $page_token ) {
                    break;
                }
            }
        } elseif ( 'ollama_local' === $type ) {
            $base = ! empty( $base_url ) ? rtrim( $base_url, '/' ) : 'http://localhost:11434/v1';
            $base_clean = preg_replace( '#/chat/completions/?$#i', '', $base );
            $v1_endpoint = preg_match( '#/models/?$#i', $base_clean ) ? $base_clean : $base_clean . '/models';

            $headers = [ 'Content-Type' => 'application/json' ];
            if ( ! empty( $api_key ) ) {
                $headers['Authorization'] = 'Bearer ' . $api_key;
            }
            if ( ! empty( $this->headers ) && is_array( $this->headers ) ) {
                $headers = array_merge( $headers, $this->headers );
            }

            // 1. Try OpenAI-compatible /v1/models endpoint
            $response = wp_remote_get( $v1_endpoint, [
                'headers' => $headers,
                'timeout' => 15,
            ] );

            $success = false;
            if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
                $res_body = json_decode( wp_remote_retrieve_body( $response ), true );
                if ( isset( $res_body['data'] ) && is_array( $res_body['data'] ) ) {
                    foreach ( $res_body['data'] as $item ) {
                        if ( isset( $item['id'] ) && is_string( $item['id'] ) ) {
                            $models[] = trim( $item['id'] );
                            $success = true;
                        }
                    }
                }
            }

            // 2. Fallback to native Ollama /api/tags endpoint
            if ( ! $success ) {
                $root_url = preg_replace( '#/v1.*$#i', '', $base_clean );
                $tags_endpoint = rtrim( $root_url, '/' ) . '/api/tags';

                $tags_res = wp_remote_get( $tags_endpoint, [
                    'headers' => $headers,
                    'timeout' => 15,
                ] );

                if ( ! is_wp_error( $tags_res ) && 200 === wp_remote_retrieve_response_code( $tags_res ) ) {
                    $tags_body = json_decode( wp_remote_retrieve_body( $tags_res ), true );
                    if ( isset( $tags_body['models'] ) && is_array( $tags_body['models'] ) ) {
                        foreach ( $tags_body['models'] as $item ) {
                            $m_name = $item['name'] ?? ( $item['model'] ?? '' );
                            if ( is_string( $m_name ) && '' !== trim( $m_name ) ) {
                                $models[] = trim( $m_name );
                            }
                        }
                    }
                } elseif ( is_wp_error( $tags_res ) && empty( $models ) ) {
                    return $tags_res;
                }
            }
        } else {
            // OpenAI, Groq, Mistral, DeepSeek, Custom OpenAI
            if ( empty( $base_url ) ) {
                if ( 'openai' === $type ) {
                    $base_url = 'https://api.openai.com/v1';
                } elseif ( 'groq' === $type ) {
                    $base_url = 'https://api.groq.com/openai/v1';
                } elseif ( 'mistral' === $type ) {
                    $base_url = 'https://api.mistral.ai/v1';
                } elseif ( 'deepseek' === $type ) {
                    $base_url = 'https://api.deepseek.com';
                } else {
                    return new WP_Error( 'invalid_base_url', __( 'Custom endpoint base URL is missing.', 'presshub-ai-editor' ) );
                }
            }

            $base_clean = preg_replace( '#/chat/completions/?$#i', '', rtrim( $base_url, '/' ) );
            $endpoint = preg_match( '#/models/?$#i', $base_clean ) ? $base_clean : $base_clean . '/models';

            $headers = [
                'Content-Type' => 'application/json',
            ];
            if ( ! empty( $api_key ) ) {
                $headers['Authorization'] = 'Bearer ' . $api_key;
            }
            if ( ! empty( $this->headers ) && is_array( $this->headers ) ) {
                $headers = array_merge( $headers, $this->headers );
            }

            $response = wp_remote_get( $endpoint, [
                'headers' => $headers,
                'timeout' => 30,
            ] );

            if ( is_wp_error( $response ) ) {
                return $response;
            }

            $code     = wp_remote_retrieve_response_code( $response );
            $res_body = json_decode( wp_remote_retrieve_body( $response ), true );

            if ( $code < 200 || $code >= 300 || ! is_array( $res_body ) ) {
                $msg = $res_body['error']['message'] ?? sprintf( /* translators: %d: code. */ __( 'API returned HTTP %d for models discovery', 'presshub-ai-editor' ), $code );
                return new WP_Error( 'api_error', $msg );
            }

            if ( isset( $res_body['data'] ) && is_array( $res_body['data'] ) ) {
                foreach ( $res_body['data'] as $item ) {
                    if ( is_string( $item ) ) {
                        $models[] = trim( $item );
                    } elseif ( isset( $item['id'] ) && is_string( $item['id'] ) ) {
                        $models[] = trim( $item['id'] );
                    } elseif ( isset( $item['name'] ) && is_string( $item['name'] ) ) {
                        $models[] = trim( $item['name'] );
                    }
                }
            } elseif ( isset( $res_body['models'] ) && is_array( $res_body['models'] ) ) {
                foreach ( $res_body['models'] as $item ) {
                    if ( is_string( $item ) ) {
                        $models[] = trim( $item );
                    } elseif ( isset( $item['id'] ) && is_string( $item['id'] ) ) {
                        $models[] = trim( $item['id'] );
                    } elseif ( isset( $item['name'] ) && is_string( $item['name'] ) ) {
                        $models[] = trim( $item['name'] );
                    }
                }
            } elseif ( isset( $res_body[0] ) ) {
                foreach ( $res_body as $item ) {
                    if ( is_string( $item ) ) {
                        $models[] = trim( $item );
                    } elseif ( isset( $item['id'] ) && is_string( $item['id'] ) ) {
                        $models[] = trim( $item['id'] );
                    } elseif ( isset( $item['name'] ) && is_string( $item['name'] ) ) {
                        $models[] = trim( $item['name'] );
                    }
                }
            }
        }

        // Clean, deduplicate and sort discovered models
        $clean_models = [];
        foreach ( $models as $m ) {
            $m_clean = preg_replace( '#^models/#', '', trim( (string) $m ) );
            if ( '' !== $m_clean && ! in_array( $m_clean, $clean_models, true ) ) {
                $clean_models[] = $m_clean;
            }
        }

        if ( empty( $clean_models ) ) {
            return new WP_Error( 'no_models_found', __( 'No models found in the provider API response.', 'presshub-ai-editor' ) );
        }

        natcasesort( $clean_models );
        return array_values( $clean_models );
    }
}
