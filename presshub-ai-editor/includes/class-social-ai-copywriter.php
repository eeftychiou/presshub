<?php
/**
 * PressHub Social AI Copywriter
 *
 * Generates platform-tailored social media copy and captions for published
 * WordPress posts, supporting both dynamic LLM generation and static template substitution.
 *
 * Adheres strictly to the Zero-Silent-Fallback and Clean Slate Architecture principles.
 *
 * @package PressHub_Social_AutoPost
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-social-logger.php';
require_once __DIR__ . '/class-social-prompt-loader.php';
require_once __DIR__ . '/class-social-settings-storage.php';

class PressHub_Social_AI_Copywriter {

    /**
     * Optional callable override for isolated unit testing.
     * Signature: callable( string $sys_prompt, string $user_prompt, array $resolved_config ): string|WP_Error
     *
     * @var callable|null
     */
    private static $custom_ai_caller = null;

    /**
     * Set a custom AI caller for testing or interception.
     *
     * @param callable|null $caller Callable or null to reset.
     * @return void
     */
    public static function set_ai_caller( ?callable $caller ): void {
        self::$custom_ai_caller = $caller;
    }

    /**
     * Retrieve the active custom AI caller, if any.
     *
     * @return callable|null
     */
    public static function get_ai_caller(): ?callable {
        return self::$custom_ai_caller;
    }

    /**
     * Generate social copy for a WordPress post on the specified platform.
     *
     * @param int    $post_id WordPress post ID.
     * @param string $platform Target platform (twitter, facebook, instagram, tiktok).
     * @param bool   $force_ai Whether to force AI dynamic copywriting even if copy_mode is set to template.
     * @return string|WP_Error Generated social text or WP_Error on failure.
     */
    public static function generate_for_post( int $post_id, string $platform, bool $force_ai = false ) {
        $article_data = self::build_article_data( $post_id );
        if ( is_wp_error( $article_data ) ) {
            return $article_data;
        }

        $res = self::generate_from_data( $article_data, $platform, $force_ai );
        self::forget_cuts();
        return $res;
    }

    /** The post's cuts were recorded with its calls (or no call ran): drop them. */
    private static function forget_cuts(): void {
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            PressHub_AI_Knowledge_Cuts::forget_material( 'social_copy_' );
        }
    }

    /**
     * Generate social copy for a WordPress post across all specified (or enabled) platforms.
     *
     * @param int   $post_id WordPress post ID.
     * @param array $platforms Optional list of platforms; defaults to enabled platforms.
     * @param bool  $force_ai Whether to force AI dynamic copywriting.
     * @return array|WP_Error Associative array of platform => copy string, or WP_Error on failure.
     */
    public static function generate_all_for_post( int $post_id, array $platforms = [], bool $force_ai = false ) {
        $article_data = self::build_article_data( $post_id );
        if ( is_wp_error( $article_data ) ) {
            return $article_data;
        }

        if ( empty( $platforms ) ) {
            $platforms = method_exists( 'PressHub_Social_Settings_Storage', 'get_ready_platforms' )
                ? PressHub_Social_Settings_Storage::get_ready_platforms()
                : ( method_exists( 'PressHub_Social_Settings_Storage', 'get_enabled_platforms' )
                    ? PressHub_Social_Settings_Storage::get_enabled_platforms()
                    : [] );
        }
        if ( empty( $platforms ) ) {
            self::forget_cuts();
            return [];
        }

        $results = [];
        $errors  = [];

        foreach ( $platforms as $platform ) {
            $platform = sanitize_key( $platform );
            if ( ! in_array( $platform, PressHub_Social_Settings_Storage::PLATFORMS, true ) ) {
                continue;
            }
            $res = self::generate_from_data( $article_data, $platform, $force_ai );
            if ( is_wp_error( $res ) ) {
                $errors[ $platform ] = $res->get_error_message();
            } else {
                $results[ $platform ] = $res;
            }
        }
        self::forget_cuts();

        if ( empty( $results ) && ! empty( $errors ) ) {
            $first_err = reset( $errors );
            return new WP_Error( 'all_platforms_failed', $first_err );
        }

        return $results;
    }

    /**
     * Generate social copy from an article data array for the specified platform.
     *
     * @param array  $article_data Article metadata array (title, excerpt, content, url, site_name, hashtags).
     * @param string $platform Target platform (twitter, facebook, instagram, tiktok).
     * @param bool   $force_ai Whether to force AI dynamic copywriting even if copy_mode is set to template.
     * @return string|WP_Error Generated social copy or WP_Error on failure.
     */
    public static function generate_from_data( array $article_data, string $platform, bool $force_ai = false ) {
        $platform = sanitize_key( $platform );

        if ( ! in_array( $platform, PressHub_Social_Settings_Storage::PLATFORMS, true ) ) {
            $msg = sprintf( /* translators: %s: platform. */ __( 'Unsupported social platform: %s', 'presshub-ai-editor' ), $platform );
            PressHub_Social_Logger::error( $msg, [ 'platform' => $platform ] );
            return new WP_Error( 'invalid_platform', $msg );
        }

        $copy_mode = PressHub_Social_Settings_Storage::get_copy_mode();

        // ------------------------------------------------------------------
        // Mode 1: Static Template Substitution (bypassed if $force_ai is true)
        // ------------------------------------------------------------------
        if ( 'template' === $copy_mode && ! $force_ai ) {
            $template = PressHub_Social_Settings_Storage::get_platform_template( $platform );

            // Zero-Silent-Fallback: Fail loudly if template is empty.
            if ( '' === trim( $template ) ) {
                $msg = sprintf( /* translators: %s: platform. */ __( 'No template configured for platform "%s".', 'presshub-ai-editor' ), $platform );
                PressHub_Social_Logger::error( $msg, [ 'platform' => $platform ] );
                return new WP_Error( 'missing_social_template', $msg );
            }

            $site_name = ! empty( $article_data['site_name'] ) ? $article_data['site_name'] : ( function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : 'PressHub' );
            $site_name = preg_replace( '/\.(?:cy|com|org|net|ai|io|gr)$/iu', '', $site_name );
            if ( '' === trim( $site_name ) ) {
                $site_name = 'PressHub';
            }
            $url       = $article_data['url'] ?? '';

            $replacements = [
                '{title}'     => $article_data['title'] ?? '',
                '{excerpt}'   => $article_data['excerpt'] ?? '',
                '{content}'   => $article_data['content'] ?? '',
                '{url}'       => $url,
                '{site_name}' => $site_name,
                '{hashtags}'  => $article_data['hashtags'] ?? '',
            ];

            $rendered = str_replace( array_keys( $replacements ), array_values( $replacements ), $template );
            $rendered = trim( $rendered );

            if ( 'twitter' === $platform ) {
                $rendered = self::sanitize_twitter_copy( $rendered, $url, true );
            }

            return $rendered;
        }

        // ------------------------------------------------------------------
        // Mode 2: Dynamic AI Copywriter (LLM)
        // ------------------------------------------------------------------
        $sys_prompt    = PressHub_Social_Settings_Storage::get_system_prompt();
        $user_template = PressHub_Social_Settings_Storage::get_platform_prompt( $platform );

        // Zero-Silent-Fallback: Never substitute hidden inline code strings or switch to template mode silently.
        if ( '' === trim( $sys_prompt ) || '' === trim( $user_template ) ) {
            $missing = [];
            if ( '' === trim( $sys_prompt ) ) {
                $missing[] = 'presshub_social_prompt_system';
            }
            if ( '' === trim( $user_template ) ) {
                $missing[] = 'presshub_social_prompt_' . $platform;
            }

            $msg = sprintf(
                /* translators: 1: platform, 2: prompt name. */ __( 'Missing required prompt configuration for %1$s: %2$s is empty. Please configure prompt in Settings.', 'presshub-ai-editor' ),
                $platform,
                implode( ', ', $missing )
            );
            PressHub_Social_Logger::error( $msg, [ 'platform' => $platform, 'missing' => $missing ] );
            return new WP_Error( 'missing_social_prompt', $msg );
        }

        // Resolve AI provider configuration strictly following Clean Slate Precedence.
        $resolved_config = self::resolve_ai_provider_config();
        if ( is_wp_error( $resolved_config ) ) {
            return $resolved_config;
        }

        $site_name = ! empty( $article_data['site_name'] ) ? $article_data['site_name'] : ( function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : 'PressHub' );
        $site_name = preg_replace( '/\.(?:cy|com|org|net|ai|io|gr)$/iu', '', $site_name );
        if ( '' === trim( $site_name ) ) {
            $site_name = 'PressHub';
        }
        $url       = $article_data['url'] ?? '';
        $max_chars        = ( 'twitter' === $platform ) ? PressHub_Social_Settings_Storage::get_twitter_max_chars() : 280;
        $prompt_max_chars = ( 'twitter' === $platform ) ? max( 280, $max_chars ) : $max_chars;

        $replacements = [
            '{title}'     => $article_data['title'] ?? '',
            '{excerpt}'   => $article_data['excerpt'] ?? '',
            '{content}'   => $article_data['content'] ?? '',
            '{url}'       => $url,
            '{site_name}' => $site_name,
            '{max_chars}' => (string) $prompt_max_chars,
            '{hashtags}'  => $article_data['hashtags'] ?? '',
        ];

        $composed_user_prompt = str_replace( array_keys( $replacements ), array_values( $replacements ), $user_template );

        // Call AI provider.
        $raw_result = null;
        if ( null !== self::$custom_ai_caller ) {
            $raw_result = call_user_func( self::$custom_ai_caller, $sys_prompt, $composed_user_prompt, $resolved_config );
        } else {
            if ( ! class_exists( 'PressHub_AI_API_Client' ) ) {
                $msg = __( 'PressHub AI API Client not found. Please ensure PressHub AI Editor plugin is active.', 'presshub-ai-editor' );
                PressHub_Social_Logger::error( $msg );
                return new WP_Error( 'missing_api_client', $msg );
            }

            try {
                $client = new PressHub_AI_API_Client( $resolved_config );
                if ( method_exists( $client, 'set_action' ) ) {
                    $client->set_action( 'social_copy_' . $platform );
                }
                // 2.99.0: the generation record names the prompt versions used.
                if ( class_exists( 'PressHub_AI_Prompt_Versions' ) && property_exists( $client, 'generation_record_config' ) ) {
                    $client->generation_record_config = [
                        'prompt_versions' => PressHub_AI_Prompt_Versions::clean_refs( [
                            PressHub_AI_Prompt_Versions::ref( 'presshub_social_prompt_system', $sys_prompt ),
                            PressHub_AI_Prompt_Versions::ref( 'presshub_social_prompt_' . $platform, $user_template ),
                        ] ),
                    ];
                }

                $metadata = [
                    'platform'        => $platform,
                    'provider_source' => $resolved_config['provider_source'] ?? '',
                    'model_source'    => $resolved_config['model_source'] ?? '',
                ];

                $raw_result = $client->call_provider(
                    $sys_prompt,
                    $composed_user_prompt,
                    false,
                    [],
                    $resolved_config['temperature'],
                    $metadata
                );
            } catch ( Exception $e ) {
                $msg = sprintf( /* translators: 1: platform, 2: error message. */ __( 'AI copywriter exception for %1$s: %2$s', 'presshub-ai-editor' ), $platform, $e->getMessage() );
                PressHub_Social_Logger::error( $msg, [ 'platform' => $platform, 'exception' => $e->getMessage() ] );
                return new WP_Error( 'ai_dispatch_exception', $msg );
            }
        }

        // Verify result (Zero-Silent-Fallback).
        if ( is_wp_error( $raw_result ) ) {
            PressHub_Social_Logger::error(
                sprintf( 'AI copy generation failed for %s: %s', $platform, $raw_result->get_error_message() ),
                [ 'platform' => $platform, 'error_code' => $raw_result->get_error_code() ]
            );
            return $raw_result;
        }

        if ( ! is_string( $raw_result ) || '' === trim( $raw_result ) ) {
            $msg = sprintf( /* translators: %s: platform. */ __( 'AI provider returned an empty response for %s.', 'presshub-ai-editor' ), $platform );
            PressHub_Social_Logger::error( $msg, [ 'platform' => $platform ] );
            return new WP_Error( 'empty_ai_response', $msg );
        }

        $copy = trim( $raw_result );

        // Strip enclosing quotes if model wrapped the whole response in quotation marks.
        if ( ( str_starts_with( $copy, '"' ) && str_ends_with( $copy, '"' ) ) ||
             ( str_starts_with( $copy, '“' ) && str_ends_with( $copy, '”' ) ) ) {
            $copy = trim( mb_substr( $copy, 1, -1, 'UTF-8' ) );
        }

        // A podcast's script spells numbers out for the voice and the model copies that;
        // post text is read, so they become digits ("είκοσι οκτώ" → "28", 2.91.0).
        if ( class_exists( 'PressHub_AI_Number_Digits' ) ) {
            $copy = PressHub_AI_Number_Digits::apply( $copy );
        }

        // Every post carries hashtags: when the model left them out, add the post's own.
        $copy = self::ensure_hashtags( $copy, (string) ( $article_data['hashtags'] ?? '' ), $platform );

        // For Twitter, enforce single URL rule and character cap cleanly while preserving article URL.
        if ( 'twitter' === $platform ) {
            $copy = self::sanitize_twitter_copy( $copy, $url, true );
        }

        return $copy;
    }

    /** Whether a text has at least one hashtag ("#" + letters/digits, not inside a word or URL). */
    public static function has_hashtag( string $text ): bool {
        return (bool) preg_match( '/(?<![\p{L}\p{N}_\/&])#[\p{L}\p{M}\p{N}_]*\p{L}/u', $text );
    }

    /**
     * Append hashtags to a copy that has none, on a new paragraph.
     * X/Twitter gets the first 2 (its copy is short), the other platforms up to 5.
     *
     * @param string $copy     Post copy.
     * @param string $hashtags Space-separated hashtags, e.g. from build_hashtags_for_post().
     * @param string $platform Target platform.
     */
    public static function ensure_hashtags( string $copy, string $hashtags, string $platform = '' ): string {
        $copy = trim( $copy );
        if ( '' === $copy || self::has_hashtag( $copy ) ) {
            return $copy;
        }
        $tags = array_values( array_unique( array_filter(
            preg_split( '/\s+/u', trim( $hashtags ) ) ?: [],
            static function ( $t ) { return (bool) preg_match( '/^#[\p{L}\p{M}\p{N}_]*\p{L}[\p{L}\p{M}\p{N}_]*$/u', $t ); }
        ) ) );
        if ( empty( $tags ) ) {
            return $copy;
        }
        $tags = array_slice( $tags, 0, 'twitter' === $platform ? 2 : 5 );
        return $copy . "\n\n" . implode( ' ', $tags );
    }

    /**
     * Whether a model writes text. Speech (TTS), image, video, music and embedding models
     * reject text and JSON requests ("JSON mode is not enabled for this model").
     */
    public static function is_text_model( string $model ): bool {
        $model = strtolower( trim( preg_replace( '#^models/#', '', $model ) ) );
        if ( '' === $model ) {
            return true;
        }
        return ! preg_match( '/(^|[-_.\/])(tts|image|imagen|lyria|veo|embedding|embed)([-_.\/]|$)/', $model );
    }

    /**
     * Whether a provider record can write social copy: a text provider type whose model
     * (the module model override, else the record's default model) is a text model.
     */
    public static function is_text_provider( array $record, string $model_override = '' ): bool {
        $model = '' !== $model_override ? $model_override : (string) ( $record['default_model'] ?? '' );
        return self::is_text_model( $model );
    }

    /**
     * Resolve AI provider configuration strictly following Clean Slate Architecture precedence:
     * 1. Per-module explicit override option (presshub_social_ai_provider / presshub_social_ai_*)
     * 2. Configured provider record from PressHub_AI_Provider_Store (first enabled if none specified)
     * 3. Class defaults from PressHub_AI_Provider_Defaults
     *
     * @param bool $quiet No log lines (the settings screen shows the result instead, #236).
     * @return array|WP_Error Resolved provider configuration array or WP_Error.
     */
    public static function resolve_ai_provider_config( bool $quiet = false ) {
        $module_provider_id = PressHub_Social_Settings_Storage::get_ai_provider();
        $provider_record    = null;
        $provider_source    = '';

        if ( class_exists( 'PressHub_AI_Provider_Store' ) ) {
            if ( '' !== $module_provider_id ) {
                $candidate = PressHub_AI_Provider_Store::get( $module_provider_id );
                $module_model = PressHub_Social_Settings_Storage::get_ai_model();
                if ( null !== $candidate && ! self::is_text_provider( $candidate, $module_model ) ) {
                    // A speech, image or music model cannot write copy or JSON; every job would fail.
                    $quiet || PressHub_Social_Logger::warning(
                        sprintf(
                            'Social copy provider "%s" uses "%s", which is not a text model. Using the first enabled text provider instead. Pick a text model in PressHub > Settings > AI models > Social copy.',
                            $module_provider_id,
                            '' !== $module_model ? $module_model : (string) ( $candidate['default_model'] ?? '' )
                        ),
                        [ 'module_provider' => $module_provider_id ]
                    );
                } elseif ( null !== $candidate && ! empty( $candidate['enabled'] ) && ( ! empty( $candidate['api_key'] ) || 'ollama_local' === ( $candidate['type'] ?? '' ) ) ) {
                    $provider_record = $candidate;
                    $provider_source = 'module_override:presshub_social_ai_provider';
                } else {
                    $quiet || PressHub_Social_Logger::warning(
                        sprintf( 'Module configured provider "%s" is disabled or missing an API key. Falling back to active store provider.', $module_provider_id ),
                        [ 'module_provider' => $module_provider_id ]
                    );
                }
            }

            if ( null === $provider_record ) {
                $enabled = PressHub_AI_Provider_Store::get_all( true );
                if ( ! empty( $enabled ) && is_array( $enabled ) ) {
                    foreach ( $enabled as $ep ) {
                        $ep_type = $ep['type'] ?? '';
                        if ( ! empty( $ep['enabled'] ) && ( ! empty( $ep['api_key'] ) || 'ollama_local' === $ep_type ) && self::is_text_provider( $ep ) ) {
                            $provider_record = $ep;
                            $provider_source = 'store_fallback:first_enabled_provider';
                            break;
                        }
                    }
                    if ( null === $provider_record ) {
                        $provider_record = $enabled[0];
                        $provider_source = 'store_fallback:first_enabled_provider';
                    }
                }
            }
        }

        if ( null === $provider_record ) {
            $msg = __( 'No AI provider is configured or enabled in PressHub AI Editor.', 'presshub-ai-editor' );
            $quiet || PressHub_Social_Logger::error( $msg, [ 'requested_id' => $module_provider_id ] );
            return new WP_Error( 'missing_ai_provider', $msg );
        }

        $type        = $provider_record['type'] ?? 'openai';
        $provider_id = $provider_record['id'] ?? $type;
        $name        = $provider_record['name'] ?? ucwords( str_replace( [ '_', '-' ], ' ', $type ) );
        $base_url    = $provider_record['base_url'] ?? '';
        $headers     = $provider_record['headers'] ?? [];
        $api_key     = (string) ( $provider_record['api_key'] ?? '' );

        // API Key verification.
        if ( 'ollama_local' !== $type && '' === trim( $api_key ) ) {
            $msg = sprintf( /* translators: 1: name, 2: provider ID. */ __( 'AI provider "%1$s" (ID: %2$s) does not have an API key configured.', 'presshub-ai-editor' ), $name, $provider_id );
            $quiet || PressHub_Social_Logger::error( $msg, [ 'provider_id' => $provider_id, 'type' => $type ] );
            return new WP_Error( 'missing_ai_api_key', $msg );
        }

        // Model resolution: Module override -> Provider default -> Class defaults.
        $model        = '';
        $model_source = '';
        $module_model = PressHub_Social_Settings_Storage::get_ai_model();

        if ( '' !== $module_model ) {
            $model        = $module_model;
            $model_source = 'module_override:presshub_social_ai_model';
        } elseif ( ! empty( $provider_record['default_model'] ) ) {
            $model        = (string) $provider_record['default_model'];
            $model_source = 'provider_store_default:' . $provider_id;
        } elseif ( class_exists( 'PressHub_AI_Provider_Defaults' ) ) {
            $model        = PressHub_AI_Provider_Defaults::default_model( $type );
            $model_source = 'class_defaults:PressHub_AI_Provider_Defaults';
        } else {
            $model        = 'gpt-4o';
            $model_source = 'fallback:gpt-4o';
        }
        $model = preg_replace( '#^models/#', '', $model );

        // Temperature resolution.
        $module_temp = PressHub_Social_Settings_Storage::get_ai_temperature();
        if ( null !== $module_temp ) {
            $temperature = $module_temp;
        } elseif ( isset( $provider_record['temperature'] ) && '' !== (string) $provider_record['temperature'] ) {
            $temperature = max( 0.0, min( 2.0, (float) $provider_record['temperature'] ) );
        } elseif ( class_exists( 'PressHub_AI_Provider_Defaults' ) ) {
            $temperature = PressHub_AI_Provider_Defaults::default_temperature();
        } else {
            $temperature = 0.7;
        }

        // Max Tokens resolution.
        $module_tokens = PressHub_Social_Settings_Storage::get_ai_max_tokens();
        if ( $module_tokens >= 64 ) {
            $max_tokens = min( 65536, $module_tokens );
        } elseif ( ! empty( $provider_record['max_tokens'] ) && (int) $provider_record['max_tokens'] >= 64 ) {
            $max_tokens = min( 65536, (int) $provider_record['max_tokens'] );
        } elseif ( class_exists( 'PressHub_AI_Provider_Defaults' ) ) {
            $max_tokens = PressHub_AI_Provider_Defaults::default_max_tokens();
        } else {
            $max_tokens = 2000;
        }

        // Timeout resolution.
        $module_timeout = PressHub_Social_Settings_Storage::get_ai_timeout();
        if ( $module_timeout >= 10 ) {
            $timeout = min( 600, $module_timeout );
        } elseif ( ! empty( $provider_record['timeout'] ) && (int) $provider_record['timeout'] >= 10 ) {
            $timeout = min( 600, (int) $provider_record['timeout'] );
        } elseif ( class_exists( 'PressHub_AI_Provider_Defaults' ) ) {
            $timeout = PressHub_AI_Provider_Defaults::default_timeout( $type );
        } else {
            $timeout = 120;
        }

        $quiet || PressHub_Social_Logger::info(
            sprintf(
                '[Social AI Resolution] Module: "social_copy" | Provider: "%s" (%s, ID: %s, source: %s) | Model: "%s" (source: %s)',
                $name,
                $type,
                $provider_id,
                $provider_source,
                $model,
                $model_source
            ),
            [
                'provider_source' => $provider_source,
                'model_source'    => $model_source,
                'model'           => $model,
                'temperature'     => $temperature,
                'max_tokens'      => $max_tokens,
                'timeout'         => $timeout,
            ]
        );

        return [
            'module'           => 'social_copy',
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
            'enabled'          => true,
            'is_system'        => $provider_record['is_system'] ?? false,
            'provider_source'  => $provider_source,
            'model_source'     => $model_source,
        ];
    }

    /**
     * Clean podcast dialogue script by stripping topic markers and speaker tags.
     *
     * @param string $script Raw podcast script text.
     * @return string Cleaned plain text script.
     */
    public static function clean_podcast_script( string $script ): string {
        if ( '' === trim( $script ) ) {
            return '';
        }

        // Delegate to Audio Synthesizer strip_topic_markers if loaded
        if ( class_exists( 'PressHub_AI_Audio_Synthesizer' ) ) {
            $synth = new PressHub_AI_Audio_Synthesizer();
            if ( method_exists( $synth, 'strip_topic_markers' ) ) {
                $script = $synth->strip_topic_markers( $script );
            }
        }

        // Strip line-level topic markers
        $lines = preg_split( '/\r?\n/', $script );
        $out   = [];
        foreach ( $lines as $line ) {
            $trimmed = trim( $line );
            if ( '' === $trimmed ) {
                continue;
            }
            if ( preg_match( '/^(?:\[|\<\!\-\-|\={2,3}|\#{2,3})?\s*TOPIC(?:_?START)?\s*(?::[^\n\]\>\=]*)?(?:\]|\-\-\>|\={2,3})?$/iu', $trimmed ) ||
                 preg_match( '/^(?:\[|\<\!\-\-)?\s*TOPIC_?END\s*(?:\]|\-\-\>)?$/iu', $trimmed ) ) {
                continue;
            }
            $out[] = $line;
        }
        $script = implode( "\n", $out );

        // Strip inline topic markers
        $script = preg_replace( '/\[\s*TOPIC(?:_?START)?\s*(?::[^\]]*)?\]/iu', '', $script );
        $script = preg_replace( '/\[\s*TOPIC_?END\s*\]/iu', '', $script );
        $script = preg_replace( '/\<\!\-\-\s*TOPIC(?:_?START)?\s*(?::[^\>]*)?\-\-\>/iu', '', $script );
        $script = preg_replace( '/\<\!\-\-\s*TOPIC_?END\s*\-\-\>/iu', '', $script );
        $script = preg_replace( '/(?:\={2,3}|\#{2,3})\s*TOPIC(?:_?START)?\s*(?::[^\=\#\n]*)?(?:\={2,3}|\#{2,3})/iu', '', $script );

        // Strip speaker tags:
        // Bracketed tags: [SPEAKER_0]:, **[SPEAKER_1]:**, [Presenter 1]:, [Host 1]:, etc.
        $script = preg_replace( '/(?:\*{1,2})?\[\s*(?:SPEAKER_\d+|Presenter\s*\d+|Host\s*\d+|Speaker\s*\d+)(?:\s*\([^)]*\))?\s*\](?:\*{1,2})?\s*:\s*(?:\*{1,2})?/iu', '', $script );
        // Unbracketed tags: SPEAKER_0:, Presenter 1:, Host 1:, etc.
        $script = preg_replace( '/\b(?:SPEAKER_\d+|Presenter\s*\d+|Host\s*\d+)(?:\s*\([^)]*\))?\s*:\s*/iu', '', $script );

        // Strip shortcodes if WordPress function is present
        if ( function_exists( 'strip_shortcodes' ) ) {
            $script = strip_shortcodes( $script );
        }

        // Strip HTML tags and decode entities
        $clean = function_exists( 'wp_strip_all_tags' )
            ? wp_strip_all_tags( html_entity_decode( $script, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) )
            : strip_tags( html_entity_decode( $script, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback for when WordPress is not loaded (unit tests), or plain tag removal where wp_strip_all_tags() would also drop content.

        // Collapse multiple whitespace/newlines into a single space
        $clean = preg_replace( '/\s+/', ' ', $clean );

        return trim( $clean );
    }

    /**
     * Build normalized article data from a WordPress post.
     *
     * @param int $post_id WordPress post ID.
     * @return array|WP_Error Article metadata array or WP_Error.
     */
    public static function build_article_data( int $post_id ) {
        // The cuts of this post's text are noted for every platform's call
        // (social_copy_*); an earlier post's notes go first.
        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            PressHub_AI_Knowledge_Cuts::forget_material( 'social_copy_' );
        }
        $post = get_post( $post_id );
        if ( ! is_object( $post ) ) {
            $msg = sprintf( /* translators: %d: post ID. */ __( 'Post ID %d not found.', 'presshub-ai-editor' ), $post_id );
            PressHub_Social_Logger::error( $msg, [ 'post_id' => $post_id ] );
            return new WP_Error( 'invalid_post', $msg );
        }

        $title = function_exists( 'get_the_title' ) ? get_the_title( $post ) : (string) ( $post->post_title ?? '' );

        // Excerpt resolution.
        $raw_content = (string) ( $post->post_content ?? '' );
        $raw_excerpt = (string) ( $post->post_excerpt ?? '' );
        $excerpt     = ( function_exists( 'has_excerpt' ) && has_excerpt( $post ) ) ? $raw_excerpt : $raw_excerpt;
        if ( '' === trim( $excerpt ) ) {
            $stripped_body = wp_strip_all_tags( function_exists( 'strip_shortcodes' ) ? strip_shortcodes( $raw_content ) : $raw_content );
            $excerpt       = wp_trim_words( $stripped_body, 50, '...' );
        }

        // Clean plain text content clamped to 3000 chars for context.
        $content = wp_strip_all_tags( function_exists( 'strip_shortcodes' ) ? strip_shortcodes( $raw_content ) : $raw_content );
        $content = preg_replace( '/\s+/', ' ', $content );
        $content = trim( $content );
        $content = class_exists( 'PressHub_AI_Knowledge_Cuts' )
            ? PressHub_AI_Knowledge_Cuts::clip_material( 'social_copy_', $content, 3000, __( 'Post text', 'presshub-ai-editor' ) )
            : mb_substr( $content, 0, 3000, 'UTF-8' );

        // Podcast script / dialogue ingestion:
        // When content is short (< 300 chars), or post is marked as podcast/briefing,
        // or post has podcast script meta attached, look up dialogue script from postmeta
        // (_presshub_podcast_script) or snapshot files to provide full editorial context.
        $briefing_type     = function_exists( 'get_post_meta' ) ? (string) get_post_meta( $post_id, '_presshub_briefing_type', true ) : '';
        $is_podcast        = ( 'podcast' === $briefing_type );
        $has_podcast_meta  = false;
        if ( function_exists( 'get_post_meta' ) ) {
            $m = (string) get_post_meta( $post_id, '_presshub_podcast_script', true );
            if ( '' !== trim( $m ) ) {
                $has_podcast_meta = true;
            }
        }

        if ( mb_strlen( trim( $content ), 'UTF-8' ) < 300 || $is_podcast || 'briefing' === $briefing_type || $has_podcast_meta ) {
            // 1. Check canonical postmeta _presshub_podcast_script
            $podcast_script = function_exists( 'get_post_meta' ) ? (string) get_post_meta( $post_id, '_presshub_podcast_script', true ) : '';

            // 2. Check alternative common podcast script meta keys
            if ( '' === trim( $podcast_script ) && function_exists( 'get_post_meta' ) ) {
                $alt_keys = [ '_presshub_script', 'presshub_podcast_script', 'podcast_script' ];
                foreach ( $alt_keys as $alt_key ) {
                    $alt_val = (string) get_post_meta( $post_id, $alt_key, true );
                    if ( '' !== trim( $alt_val ) ) {
                        $podcast_script = $alt_val;
                        break;
                    }
                }
            }

            // 3. Fallback to Harvester/Producer snapshot files on disk
            if ( '' === trim( $podcast_script ) ) {
                $date    = function_exists( 'get_post_meta' ) ? (string) get_post_meta( $post_id, '_presshub_briefing_date', true ) : '';
                if ( '' === trim( $date ) && ! empty( $post->post_date ) ) {
                    $date = substr( (string) $post->post_date, 0, 10 );
                }
                $edition = function_exists( 'get_post_meta' ) ? (string) get_post_meta( $post_id, '_presshub_briefing_edition', true ) : 'morning';
                if ( '' === trim( $edition ) ) {
                    $edition = 'morning';
                }

                if ( ! empty( $date ) ) {
                    if ( class_exists( 'PressHub_AI_Podcast_Producer' ) ) {
                        $producer = new PressHub_AI_Podcast_Producer();
                        if ( method_exists( $producer, 'get_script' ) ) {
                            $file_script = $producer->get_script( $date, $edition );
                            if ( ! empty( $file_script ) ) {
                                $podcast_script = (string) $file_script;
                            }
                        }
                    }

                    $snapshot_dir = '';
                    if ( class_exists( 'PressHub_AI_News_Harvester' ) ) {
                        $harvester = new PressHub_AI_News_Harvester();
                        if ( method_exists( $harvester, 'get_snapshot_dir' ) ) {
                            $snapshot_dir = $harvester->get_snapshot_dir( $date );
                        }
                    }
                    if ( empty( $snapshot_dir ) && function_exists( 'wp_upload_dir' ) ) {
                        $uploads = wp_upload_dir();
                        if ( ! empty( $uploads['basedir'] ) ) {
                            $clean_date   = preg_replace( '/[^0-9\-]/', '', $date );
                            $snapshot_dir = rtrim( $uploads['basedir'], '/\\' ) . '/presshub-briefings/' . $clean_date;
                        }
                    }

                    if ( ! empty( $snapshot_dir ) ) {
                        $slash_dir = function_exists( 'trailingslashit' ) ? trailingslashit( $snapshot_dir ) : rtrim( $snapshot_dir, '/\\' ) . '/';
                        $filenames = ( 'noon' === $edition )
                            ? [ 'podcast-script-noon.txt', 'podcast-script.txt' ]
                            : [ 'podcast-script.txt', 'podcast-script-noon.txt' ];

                        foreach ( $filenames as $fn ) {
                            $fpath = $slash_dir . $fn;
                            if ( file_exists( $fpath ) ) {
                                $fcontent = @file_get_contents( $fpath ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- failure is handled by the return value.
                                if ( false !== $fcontent && '' !== trim( $fcontent ) ) {
                                    $podcast_script = $fcontent;
                                    break;
                                }
                            }
                        }
                    }
                }
            }

            // 4. Ingest and clean podcast script
            if ( '' !== trim( $podcast_script ) ) {
                $cleaned = self::clean_podcast_script( $podcast_script );
                if ( '' !== $cleaned ) {
                    if ( mb_strlen( $cleaned, 'UTF-8' ) > mb_strlen( $content, 'UTF-8' ) || $is_podcast || '' === trim( $content ) ) {
                        if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                            // The script replaces the post text, so the post text's cut is not sent.
                            PressHub_AI_Knowledge_Cuts::forget_material( 'social_copy_', __( 'Post text', 'presshub-ai-editor' ) );
                            $content = PressHub_AI_Knowledge_Cuts::clip_material( 'social_copy_', $cleaned, 4000, __( 'Podcast script', 'presshub-ai-editor' ) );
                        } else {
                            $content = mb_substr( $cleaned, 0, 4000, 'UTF-8' );
                        }
                    }
                    if ( '' === trim( $excerpt ) || mb_strlen( $excerpt, 'UTF-8' ) < 40 || false !== strpos( $excerpt, 'TOPIC' ) || false !== strpos( $excerpt, 'SPEAKER_' ) ) {
                        $excerpt = function_exists( 'wp_trim_words' ) ? wp_trim_words( $cleaned, 50, '...' ) : mb_substr( $cleaned, 0, 250, 'UTF-8' );
                    }
                }
            }
        }

        $url       = function_exists( 'get_permalink' ) ? ( get_permalink( $post_id ) ?: '' ) : '';
        $site_name = function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : 'PressHub';
        $site_name = preg_replace( '/\.(?:cy|com|org|net|ai|io|gr)$/iu', '', $site_name );
        if ( '' === trim( $site_name ) ) {
            $site_name = 'PressHub';
        }
        $hashtags  = self::build_hashtags_for_post( $post_id );

        return [
            'post_id'   => $post_id,
            'title'     => $title,
            'excerpt'   => trim( $excerpt ),
            'content'   => $content,
            'url'       => $url,
            'site_name' => $site_name,
            'hashtags'  => $hashtags,
        ];
    }

    /**
     * Generate formatted hashtags for a post from its tags and categories.
     *
     * @param int $post_id WordPress post ID.
     * @return string Space-separated hashtags (e.g. "#Tech #WordPress").
     */
    public static function build_hashtags_for_post( int $post_id ): string {
        $tags      = function_exists( 'wp_get_post_tags' ) ? wp_get_post_tags( $post_id ) : [];
        $tags_list = [];

        if ( ! empty( $tags ) && ! is_wp_error( $tags ) ) {
            foreach ( $tags as $tag ) {
                $tag_name = preg_replace( '/[^\p{L}\p{N}]+/u', '', $tag->name );
                if ( '' !== $tag_name ) {
                    $tags_list[] = '#' . $tag_name;
                }
                if ( count( $tags_list ) >= 5 ) {
                    break;
                }
            }
        }

        if ( empty( $tags_list ) ) {
            $categories = function_exists( 'wp_get_post_categories' ) ? wp_get_post_categories( $post_id, [ 'fields' => 'all' ] ) : [];
            if ( ! empty( $categories ) && ! is_wp_error( $categories ) ) {
                foreach ( $categories as $cat ) {
                    if ( 'uncategorized' === strtolower( $cat->slug ) ) {
                        continue;
                    }
                    $cat_name = preg_replace( '/[^\p{L}\p{N}]+/u', '', $cat->name );
                    if ( '' !== $cat_name ) {
                        $tags_list[] = '#' . $cat_name;
                    }
                    if ( count( $tags_list ) >= 3 ) {
                        break;
                    }
                }
            }
        }

        if ( empty( $tags_list ) ) {
            return '#News';
        }

        return implode( ' ', array_unique( $tags_list ) );
    }

    /**
     * Calculate effective Twitter character length according to Twitter/X standards.
     * All URLs (http:// or https://) are converted to 23-character t.co shortlinks.
     *
     * @param string $text Raw tweet text.
     * @return int Effective character length.
     */
    public static function get_twitter_effective_length( string $text ): int {
        // Twitter counts any URL as exactly 23 characters (t.co shortlink).
        $without_urls = preg_replace( '#https?://[^\s]+#iu', str_repeat( 'X', 23 ), $text );
        return mb_strlen( $without_urls, 'UTF-8' );
    }

    /**
     * Strictly sanitize tweet copy enforcing the Single URL Rule and Brand Sanitization:
     * 1. Guarantees at most one URL (the article permalink) is present in the tweet.
     * 2. Strips any secondary URLs, homepage links (e.g. https://presshub.cy), or extra links.
     * 3. Replaces standalone domain names like 'PressHub.Cy' or 'presshub.cy' outside the article URL with plain 'PressHub'
     *    so X/Twitter does not auto-link them as a second URL and suppress the featured image card.
     * 4. Enforces the Twitter character cap via truncate_twitter_text().
     *
     * @param string $text Raw tweet text.
     * @param string $url  Designated article URL.
     * @param bool   $append_if_missing Whether to append the article URL if not present. Default false.
     * @param int    $max_chars Optional character limit budget. Defaults to PressHub_Social_Settings_Storage::get_twitter_max_chars().
     * @return string Cleaned tweet text with at most one link.
     */
    public static function sanitize_twitter_copy( string $text, string $url = '', bool $append_if_missing = false, int $max_chars = 0 ): string {
        $text = trim( $text );
        if ( '' === $text ) {
            return '';
        }

        // 1. Detect target URL if not explicitly provided
        $target_url = trim( $url );
        if ( '' === $target_url ) {
            if ( preg_match_all( '#https?://\S+#i', $text, $url_matches ) && ! empty( $url_matches[0] ) ) {
                $longest = '';
                foreach ( $url_matches[0] as $u ) {
                    if ( strlen( $u ) > strlen( $longest ) ) {
                        $longest = $u;
                    }
                }
                $target_url = $longest;
            }
        }

        // 2. Protect the designated article URL with a placeholder token
        $has_url = false;
        if ( '' !== $target_url ) {
            $clean_target = rtrim( $target_url, '/' );
            $pattern      = '#https?://' . preg_quote( preg_replace( '#^https?://#i', '', $clean_target ), '#' ) . '/?#i';
            if ( preg_match( $pattern, $text ) ) {
                $has_url = true;
                $text    = preg_replace( $pattern, '___PRESSHUB_SINGLE_URL_TOKEN___', $text, 1 );
            }
        }

        // 3. Strip ANY remaining http:// or https:// URLs from the tweet
        $text = preg_replace( '#https?://\S+#i', '', $text );

        // 4. Replace any standalone domain names that Twitter auto-links as secondary URLs
        $text = preg_replace( '#(?:https?://)?(?:www\.)?presshub\.cy/?\b#iu', 'PressHub', $text );
        $text = preg_replace( '#\bPressHub\.(?:cy|com)\b#u', 'PressHub', $text );
        $text = preg_replace( '#\bpresshub\.(?:cy|com)\b#iu', 'PressHub', $text );
        $text = preg_replace( '#PressHub\.Cy#u', 'PressHub', $text );
        $text = preg_replace( '#PressHub\.cy#u', 'PressHub', $text );
        $text = preg_replace( '#presshub\.cy#iu', 'PressHub', $text );

        // 5. Restore the single protected article URL
        if ( $has_url ) {
            $text = str_replace( '___PRESSHUB_SINGLE_URL_TOKEN___', $target_url, $text );
        } elseif ( $append_if_missing && '' !== $target_url ) {
            $text = rtrim( $text ) . "\n\n" . $target_url;
            $has_url = true;
        }

        // 6. Clean up whitespace
        $text = preg_replace( '/[ \t]+/', ' ', $text );
        $text = preg_replace( '/\n{3,}/', "\n\n", $text );
        $text = trim( $text );

        // 7. Enforce Twitter character cap
        if ( $max_chars <= 0 ) {
            $max_chars = PressHub_Social_Settings_Storage::get_twitter_max_chars();
        }
        return self::truncate_twitter_text( $text, $max_chars, $has_url ? $target_url : '' );
    }

    /**
     * Truncate text strictly to max_chars for Twitter/X while ensuring the article URL
     * is fully preserved without truncation, correctly counting URLs as 23 characters (t.co).
     *
     * @param string $text Raw tweet text.
     * @param int    $max_chars Maximum allowed characters (typically 280).
     * @param string $url Article URL to preserve.
     * @return string Truncated tweet text.
     */
    public static function truncate_twitter_text( string $text, int $max_chars, string $url = '' ): string {
        $text = trim( $text );
        if ( '' === $text ) {
            return '';
        }

        // If effective Twitter length fits within max_chars, return text as-is.
        if ( self::get_twitter_effective_length( $text ) <= $max_chars ) {
            return $text;
        }

        $has_url = ( '' !== $url && false !== mb_strpos( $text, $url, 0, 'UTF-8' ) );

        // Case 1: URL is present in the text: isolate the URL and truncate editorial prefix text.
        if ( $has_url ) {
            $parts  = explode( $url, $text, 2 );
            $prefix = trim( $parts[0] );
            $suffix = isset( $parts[1] ) ? trim( $parts[1] ) : '';

            // Calculate effective length of suffix (e.g. hashtags).
            $suffix_eff = '' !== $suffix ? self::get_twitter_effective_length( $suffix ) : 0;

            // Twitter standard: URL counts as 23 chars. Add room for spaces and ellipsis.
            $reserved_chars = 23 + 4 + ( $suffix_eff > 0 ? ( $suffix_eff + 1 ) : 0 );
            $available_prefix = max( 20, $max_chars - $reserved_chars );

            $truncated_prefix = mb_substr( $prefix, 0, $available_prefix, 'UTF-8' );
            $last_space       = mb_strrpos( $truncated_prefix, ' ', 0, 'UTF-8' );
            if ( false !== $last_space && $last_space > 20 ) {
                $truncated_prefix = mb_substr( $truncated_prefix, 0, $last_space, 'UTF-8' );
            }

            $result = rtrim( $truncated_prefix ) . '... ' . $url;
            if ( '' !== $suffix ) {
                $result .= ' ' . $suffix;
            }

            return trim( $result );
        }

        // Case 2: URL is provided but not in text: append URL to truncated text.
        if ( '' !== $url ) {
            // URL takes 23 chars + 4 for "... " and space.
            $avail_text = max( 20, $max_chars - 23 - 4 );
            $truncated  = mb_substr( $text, 0, $avail_text, 'UTF-8' );
            $last_space = mb_strrpos( $truncated, ' ', 0, 'UTF-8' );
            if ( false !== $last_space && $last_space > 20 ) {
                $truncated = mb_substr( $truncated, 0, $last_space, 'UTF-8' );
            }
            return rtrim( $truncated ) . '... ' . $url;
        }

        // Case 3: No URL provided: simple ellipsis truncation.
        $clamp_target = max( 10, $max_chars - 3 );
        $truncated    = mb_substr( $text, 0, $clamp_target, 'UTF-8' );
        $last_space   = mb_strrpos( $truncated, ' ', 0, 'UTF-8' );
        if ( false !== $last_space && $last_space > 20 ) {
            $truncated = mb_substr( $truncated, 0, $last_space, 'UTF-8' );
        }
        return rtrim( $truncated ) . '...';
    }
}
