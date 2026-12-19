<?php
/**
 * PressHub_AI_Podcast_Producer — Greek Daily News Briefing Podcast Producer Agent.
 *
 * Coordinates prompt composition with placeholder hydration ({date}, {articles_context},
 * {sources_list}, {duration_text}, {word_budget}, {host1_name}, {host2_name}), duration-based
 * word budget tuning, preset resolution, AI generation, strict dialogue parsing for the
 * generic [SPEAKER_N]: tags the system prompt contract requires (with legacy Greek-name
 * [Μαρία]: / [Νίκος]: / [Κώστας]: fallbacks), and daily briefing script persistence.
 *
 * @package PressHub_AI_Editor
 * @since 1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-preset-store.php';
require_once __DIR__ . '/class-preset-resolver.php';
require_once __DIR__ . '/class-news-harvester.php';
require_once __DIR__ . '/class-news-curator.php';
require_once __DIR__ . '/class-prompt-loader.php';
require_once __DIR__ . '/class-api-client.php';

class PressHub_AI_Podcast_Producer {

    /** Option key for podcast preset slug. */
    const OPTION_PRESET = 'presshub_ai_briefing_podcast_preset';

    /** Option key for target duration option. */
    const OPTION_DURATION = 'presshub_ai_briefing_target_duration';

    /** Option key for female host name. */
    const OPTION_HOST_FEMALE = 'presshub_ai_briefing_host_female';

    /** Option key for male host name. */
    const OPTION_HOST_MALE = 'presshub_ai_briefing_host_male';

    /**
     * @internal Issue #131 - what the most recent build_dialogue_prompt() call
     * fed to the model (context mode, briefing text vs article list, articles
     * dropped by the selected_article_ids filter).
     *
     * @var array<string,mixed>
     */
    private static $last_input_breakdown = [];

    /**
     * @internal Issue #135 - editorial memory manifest for the most recent build_dialogue_prompt() call.
     *
     * @var array<string,mixed>
     */
    private static array $last_memory_manifest = [];

    /**
     * @internal Issue #135 - character count of the rendered memory block in the most recent build_dialogue_prompt() call.
     */
    private static int $last_memory_chars = 0;

    /**
     * @internal Issue #135 - estimated token cost of the rendered memory block in the most recent build_dialogue_prompt() call.
     */
    private static int $last_memory_tokens_estimate = 0;

    /**
     * @internal 2.99.0 - prompt versions the most recent build_dialogue_prompt() call used.
     *
     * @var array<int,array>
     */
    private static array $last_prompt_versions = [];

    /**
     * Get duration and pacing specifications based on duration option.
     *
     * @param string $duration_option Duration option (e.g. '3_min', '5_min', '10_min').
     * @return array Duration specification array with minutes, target_words, target_turns, and description.
     */
    public function get_duration_specs( string $duration_option ): array {
        $clean = strtolower( trim( $duration_option ) );

        if ( in_array( $clean, [ '3_min', '3_minutes', '3min', '3', '3 minutes' ], true ) ) {
            return [
                'minutes'      => 3,
                'target_words' => 450,
                'target_turns' => '6-8',
                'description'  => __( '3 λεπτά (~450 λέξεις, 6-8 διάλογοι)', 'presshub-ai-editor' ),
            ];
        }

        if ( in_array( $clean, [ '10_min', '10_minutes', '10min', '10', '10 minutes' ], true ) ) {
            return [
                'minutes'      => 10,
                'target_words' => 1500,
                'target_turns' => '20+',
                'description'  => __( '10 λεπτά (~1500 λέξεις, 20+ διάλογοι)', 'presshub-ai-editor' ),
            ];
        }

        // Default to 5 minutes
        return [
            'minutes'      => 5,
            'target_words' => 750,
            'target_turns' => '12-15',
            'description'  => __( '5 λεπτά (~750 λέξεις, 12-15 διάλογοι)', 'presshub-ai-editor' ),
        ];
    }

    /**
     * Issue #90 — Get the base podcast producer system prompt template for a
     * given (style, host_count) combination. Three styles are shipped:
     * default_greek_chat (current Greek NotebookLM-style chat, kept for
     * back-compat), bbc_broadcasting_standards (formal, neutral,
     * third-person English house style), and conversational_news_reporting
     * (informal, first-person, opinionated co-host conversation). All
     * templates use the generic [SPEAKER_N]: label convention rather than
     * concrete presenter names.
     *
     * @param int    $host_count Number of presenters (1 solo, 2 co-hosts, 3 roundtable).
     * @param string $style      Style key. Unknown values fall back to 'default_greek_chat'.
     * @return string Base system prompt template.
     */
    public static function get_default_dialogue_prompt( int $host_count = 2, string $style = 'default_greek_chat' ): string {
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        return PressHub_AI_Prompt_Loader::get_podcast_prompt( $host_count, $style );
    }

    /**
     * Issue #131 - per-article entries (id/title/source/url/chars_sent) for the
     * generation record. This producer applies no caps, so truncated is false.
     *
     * @param array $articles Articles actually passed to the prompt.
     * @return array<int,array<string,mixed>>
     */
    private static function breakdown_articles( array $articles ): array {
        $out = [];
        foreach ( array_values( $articles ) as $i => $article ) {
            $out[] = self::breakdown_identity( $article, (int) $i ) + [
                'chars_sent' => self::content_length( $article ),
                'truncated'  => false,
            ];
        }
        return $out;
    }

    /**
     * @internal Issue #131 - character length of an article's (trimmed) content.
     */
    private static function content_length( $article ): int {
        $content = ( is_array( $article ) && ! empty( $article['content'] ) ) ? trim( (string) $article['content'] ) : '';
        return function_exists( 'mb_strlen' ) ? (int) mb_strlen( $content ) : (int) strlen( $content );
    }

    /**
     * @internal Issue #131 - id/title/source/url identity for breakdown entries.
     * id = article['id'] if set, else sha1(url) if url set, else 'idx:N'.
     */
    private static function breakdown_identity( $article, int $index ): array {
        $article = is_array( $article ) ? $article : [];
        $url     = ! empty( $article['url'] ) ? trim( (string) $article['url'] ) : '';
        if ( isset( $article['id'] ) && '' !== (string) $article['id'] ) {
            $id = (string) $article['id'];
        } elseif ( '' !== $url ) {
            $id = sha1( $url );
        } else {
            $id = 'idx:' . $index;
        }
        return [
            'id'     => $id,
            'title'  => ! empty( $article['title'] ) ? trim( (string) $article['title'] ) : '',
            'source' => ! empty( $article['source'] ) ? trim( (string) $article['source'] ) : '',
            'url'    => $url,
        ];
    }

    /**
     * Issue #131 - what the most recent build_dialogue_prompt() call used as
     * input: context_mode (requested), context_used ('curated_briefing' |
     * 'harvested_articles'), briefing_text_used, briefing_chars,
     * articles_in_system_prompt, articles (sent list) and not_selected.
     *
     * @return array<string,mixed>
     */
    public function last_input_breakdown(): array {
        return is_array( self::$last_input_breakdown ) ? self::$last_input_breakdown : [];
    }

    /**
     * Issue #135 - editorial memory manifest from the most recent build_dialogue_prompt() call.
     */
    public function last_memory_manifest(): array {
        return self::$last_memory_manifest;
    }

    /**
     * 2.99.0 - prompt versions (PressHub_AI_Prompt_Versions refs) the most
     * recent build_dialogue_prompt() call used; goes on the podcast_script record.
     */
    public function last_prompt_versions(): array {
        return self::$last_prompt_versions;
    }

    /**
     * Issue #135 - character count of the rendered memory block from the most recent build_dialogue_prompt() call.
     */
    public function last_memory_chars(): int {
        return self::$last_memory_chars;
    }

    /**
     * Issue #135 - estimated tokens of the rendered memory block from the most recent build_dialogue_prompt() call.
     */
    public function last_memory_tokens_estimate(): int {
        return self::$last_memory_tokens_estimate;
    }

    /**
     * The daily dossier block for the podcast script prompt (2.93.0), or ''
     * when there is no usable dossier. A cut by "Dossier characters per
     * prompt" is recorded on the podcast_script call.
     */
    public static function dossier_block( string $date ): string {
        if ( ! class_exists( 'PressHub_AI_Daily_Dossier' ) ) {
            return '';
        }
        $dossier = PressHub_AI_Daily_Dossier::usable( $date );
        if ( null === $dossier ) {
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::forget_material( 'podcast_script', 'daily dossier' );
            }
            return '';
        }
        try {
            return PressHub_AI_Daily_Dossier::prompt_block( $dossier, 'podcast', 'podcast_script' );
        } catch ( \Throwable $e ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Podcast script: the daily dossier block could not be built; the script is written from the brief only.', [ 'date' => $date, 'error' => $e->getMessage() ] );
            }
            return '';
        }
    }

    public function get_sources_list( array $articles ): string {
        $sources = [];
        foreach ( $articles as $article ) {
            if ( ! empty( $article['source'] ) ) {
                $sources[] = trim( (string) $article['source'] );
            }
        }
        $unique = array_values( array_unique( array_filter( $sources ) ) );
        return ! empty( $unique ) ? implode( ', ', $unique ) : __( 'Καμία πηγή', 'presshub-ai-editor' );
    }

    /**
     * Format array of articles into a structured textual context.
     *
     * @param array $articles List of article items.
     * @return string Formatted context string.
     */
    public function format_articles_context( array $articles ): string {
        if ( empty( $articles ) ) {
            return __( 'Δεν υπάρχουν διαθέσιμα άρθρα.', 'presshub-ai-editor' );
        }

        $blocks = [];
        foreach ( $articles as $index => $article ) {
            $num     = $index + 1;
            $title   = ! empty( $article['title'] ) ? trim( (string) $article['title'] ) : __( 'Χωρίς τίτλο', 'presshub-ai-editor' );
            $source  = ! empty( $article['source'] ) ? trim( (string) $article['source'] ) : __( 'Άγνωστη πηγή', 'presshub-ai-editor' );
            $url     = ! empty( $article['url'] ) ? trim( (string) $article['url'] ) : '';
            $content = ! empty( $article['content'] ) ? trim( (string) $article['content'] ) : '';

            $block = "### {$num}. {$title}\n";
            $block .= "**Πηγή:** {$source}";
            if ( ! empty( $url ) ) {
                $block .= " | **URL:** {$url}";
            }
            if ( ! empty( $content ) ) {
                $block .= "\n\n{$content}";
            }

            $blocks[] = $block;
        }

        return implode( "\n\n---\n\n", $blocks );
    }

    /**
     * Hydrate placeholders in a template string with actual briefing & podcast specs.
     *
     * Issue #90 — Breaking change: the `$host1` / `$host2` / `$host3` parameters
     * and the `{hostN_name}` placeholders have been removed. All built-in prompt
     * templates now use the generic `[SPEAKER_N]:` label convention. Operator
     * custom prompts that still reference `{host1_name}` etc. will retain those
     * literal tokens in the hydrated output; operators should re-save their
     * customizations using the new convention.
     *
     * @param string $template Template string containing {date}, {articles_context}, etc.
     * @param string $date     Briefing date.
     * @param array  $articles Harvested articles.
     * @param string $duration Duration option.
     * @return string Hydrated text.
     */
    public function hydrate_prompt( string $template, string $date, array $articles = [], string $duration = '' ): string {
        if ( empty( $date ) ) {
            $date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
        }

        $specs = $this->get_duration_specs( $duration );

        $replacements = [
            '{date}'             => $date,
            '{articles_context}' => $this->format_articles_context( $articles ),
            '{sources_list}'     => $this->get_sources_list( $articles ),
            '{duration_text}'    => $specs['description'],
            '{word_budget}'      => (string) $specs['target_words'],
        ];

        return str_replace( array_keys( $replacements ), array_values( $replacements ), $template );
    }

    /**
     * Build the system and user prompts for podcast dialogue generation, applying presets, context modes and filters.
     *
     * @param array       $articles             Harvested articles array.
     * @param string      $preset_id            Optional preset slug override.
     * @param string      $duration             Target duration option ('3_min', '5_min', '10_min').
     * @param string      $date                 Target briefing date (YYYY-MM-DD).
     * @param string      $context_mode         Context mode ('curated_briefing' or 'harvested_articles').
     * @param array       $selected_article_ids Optional list of selected article IDs to filter by.
     * @param string|null $briefing_text        Optional explicit briefing text to use in 'curated_briefing' mode.
     * @param string      $edition              Briefing edition ('morning' or 'noon').
     * @return array Associative array with 'system_prompt' and 'user_prompt'.
     */
    public function build_dialogue_prompt( array $articles, string $preset_id = '', string $duration = '', string $date = '', string $context_mode = 'curated_briefing', array $selected_article_ids = [], ?string $briefing_text = null, string $edition = 'morning' ): array {
        $edition = ( 'noon' === $edition ) ? 'noon' : 'morning';

        if ( empty( $date ) ) {
            $date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
        }

        if ( empty( $duration ) ) {
            $duration = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_target_duration() : (string) get_option( self::OPTION_DURATION, '5_min' );
        }

        $specs = $this->get_duration_specs( $duration );

        // Issue #131 - start each build with a clean input breakdown.
        $not_selected = [];
        self::$last_input_breakdown         = [];
        self::$last_memory_manifest        = [];
        self::$last_memory_chars           = 0;
        self::$last_memory_tokens_estimate = 0;

        // Filter articles if selected_article_ids is provided and non-empty
        if ( ! empty( $selected_article_ids ) && is_array( $selected_article_ids ) ) {
            $filtered = [];
            foreach ( $articles as $idx => $article ) {
                $id      = $article['id'] ?? null;
                $url     = $article['url'] ?? null;
                $str_idx = (string) $idx;

                $matched = false;
                foreach ( $selected_article_ids as $target_id ) {
                    $target_str = (string) $target_id;
                    if ( null !== $id && (string) $id === $target_str ) {
                        $matched = true;
                        break;
                    }
                    if ( null !== $url && (string) $url === $target_str ) {
                        $matched = true;
                        break;
                    }
                    if ( $str_idx === $target_str ) {
                        $matched = true;
                        break;
                    }
                }

                if ( $matched ) {
                    $filtered[] = $article;
                } else {
                    $not_selected[] = self::breakdown_identity( $article, (int) $idx ) + [ 'reason' => 'not_selected' ];
                }
            }
            $articles = array_values( $filtered );
        }

        // Host configuration (Issue #90: only host_count is needed now;
        // host names are no longer injected into the prompt).
        $host_count = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_host_count() : (int) get_option( 'presshub_ai_briefing_host_count', 2 );
        if ( $host_count < 1 || $host_count > 3 ) {
            $host_count = 2;
        }

        // Issue #90 — Active dialogue style (default_greek_chat |
        // bbc_broadcasting_standards | conversational_news_reporting).
        $style = class_exists( 'PressHub_AI_Settings_Storage' )
            ? PressHub_AI_Settings_Storage::get_podcast_style()
            : 'default_greek_chat';

        // 1. Base dialogue prompt & filter (system prompt defines persona, rules, speaker tags only)
        $base_prompt = '';
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            if ( 1 === $host_count ) {
                $base_prompt = PressHub_AI_Settings_Storage::get_podcast_prompt_1( $style );
            } elseif ( 3 === $host_count ) {
                $base_prompt = PressHub_AI_Settings_Storage::get_podcast_prompt_3( $style );
            } else {
                $base_prompt = PressHub_AI_Settings_Storage::get_podcast_prompt_2( $style );
            }
        }

        if ( '' === trim( (string) $base_prompt ) ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( 'Dialogue prompt is missing or empty', [
                    'style'      => $style,
                    'host_count' => $host_count,
                ] );
            }
            throw new InvalidArgumentException( sprintf( /* translators: 1: style, 2: host count. */ __( 'No dialogue prompt configured for style "%1$s" and %2$d presenter(s). Please configure the prompt in PressHub -> Settings -> Daily Briefing Hub -> Podcast script.', 'presshub-ai-editor' ), $style, $host_count ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception message, not output; escaped where it is printed.
        }

        // 2.99.0: the prompt studio version this script is written with.
        self::$last_prompt_versions = [];
        if ( class_exists( 'PressHub_AI_Prompt_Versions' ) ) {
            $ref = PressHub_AI_Prompt_Versions::ref(
                PressHub_AI_Prompt_Versions::podcast_key( in_array( $host_count, [ 1, 3 ], true ) ? $host_count : 2, $style ),
                (string) $base_prompt
            );
            self::$last_prompt_versions = null !== $ref ? [ $ref ] : [];
        }
        $base_prompt = apply_filters( 'presshub_ai_podcast_producer_system_prompt', $base_prompt );
        $has_memory_in_system = ( false !== strpos( $base_prompt, '{memory_context}' ) );
        $articles_in_system   = ( false !== strpos( $base_prompt, '{articles_context}' ) );

        // 2.93.0: when the script is written from articles (harvested mode, or
        // curated mode with no brief yet) and there is a daily dossier, its
        // stories are the articles, before anything is hydrated with them.
        if ( empty( $selected_article_ids ) && class_exists( 'PressHub_AI_Daily_Dossier' ) ) {
            $from_articles = 'curated_briefing' !== $context_mode;
            if ( ! $from_articles ) {
                if ( null === $briefing_text ) {
                    $briefing_text = ( new PressHub_AI_News_Curator() )->get_briefing_content( $date, $edition );
                }
                $from_articles = '' === trim( (string) $briefing_text );
            }
            $dossier = $from_articles ? PressHub_AI_Daily_Dossier::usable( $date ) : null;
            if ( null !== $dossier ) {
                $articles = PressHub_AI_Daily_Dossier::articles_within( $dossier, 'podcast_script' );
            }
        }

        // 2. Hydrate placeholders (Issue #90: no host-name args).
        $system_prompt = $this->hydrate_prompt( $base_prompt, $date, $articles, $duration );

        // 3. Resolve author/org/plugin preset
        $user_id = get_current_user_id();
        if ( $user_id <= 0 ) {
            $user_id = 1;
        }

        if ( empty( $preset_id ) ) {
            $preset_id = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_podcast_preset() : (string) get_option( self::OPTION_PRESET, '' );
        }

        $preset = PressHub_AI_Preset_Resolver::resolve_for_user( $user_id, 'podcast', $preset_id );
        if ( null !== $preset && '' !== trim( $preset ) ) {
            $system_prompt .= "\n\n" . trim( $preset );
        }

        // 4. Filter composed system prompt
        $system_prompt = apply_filters( 'presshub_ai_composed_podcast_system_prompt', $system_prompt );

        // 5. Build user prompt based on context mode & host count
        // Issue #90 - presenter_mention now uses generic [SPEAKER_N] labels
        // rather than the operator-configured host names, mirroring the system
        // prompt's generic-label convention.
        if ( 1 === $host_count ) {
            $presenter_mention = sprintf( __( 'The script should be delivered by the single presenter labelled [SPEAKER_1]. The presenter must never refer to themselves by name. Any dates (e.g. 03/05/2026) must be converted and written out in natural spoken words (e.g. 3 Μαΐου 2026 / 3rd of May 2026) for optimal TTS performance.', 'presshub-ai-editor' ) );
        } elseif ( 3 === $host_count ) {
            $presenter_mention = sprintf( __( 'The script should be delivered by the three presenters labelled [SPEAKER_1], [SPEAKER_2] and [SPEAKER_3]. The presenters must never refer to each other or themselves by name. Any dates (e.g. 03/05/2026) must be converted and written out in natural spoken words (e.g. 3 Μαΐου 2026 / 3rd of May 2026) for optimal TTS performance.', 'presshub-ai-editor' ) );
        } else {
            $presenter_mention = sprintf( __( 'The script should be delivered by the two presenters labelled [SPEAKER_1] and [SPEAKER_2]. The presenters must never refer to each other or themselves by name. Any dates (e.g. 03/05/2026) must be converted and written out in natural spoken words (e.g. 3 Μαΐου 2026 / 3rd of May 2026) for optimal TTS performance.', 'presshub-ai-editor' ) );
        }

        if ( 'curated_briefing' === $context_mode ) {
            if ( null === $briefing_text ) {
                $curator = new PressHub_AI_News_Curator();
                $briefing_text = $curator->get_briefing_content( $date, $edition );
            }

            if ( ! empty( $briefing_text ) && '' !== trim( $briefing_text ) ) {
                $edition_label = ( 'noon' === $edition )
                    ? __( 'Μεσημβρινής Ενημέρωσης (Curated Noon Briefing)', 'presshub-ai-editor' )
                    : __( 'Πρωινής Ενημέρωσης (Curated Morning Briefing)', 'presshub-ai-editor' );
                $podcast_task_label = ( 'noon' === $edition )
                    ? __( 'μεσημβρινού podcast', 'presshub-ai-editor' )
                    : __( 'podcast', 'presshub-ai-editor' );
                $briefing_ref_label = ( 'noon' === $edition )
                    ? __( 'μεσημβρινή ενημέρωση', 'presshub-ai-editor' )
                    : __( 'πρωινή ενημέρωση', 'presshub-ai-editor' );

                $briefing_chars = function_exists( 'mb_strlen' ) ? (int) mb_strlen( trim( $briefing_text ), 'UTF-8' ) : (int) strlen( trim( $briefing_text ) );

                // 2.93.0: the daily dossier next to the brief, for exact facts,
                // names and attributed quotes.
                $dossier_block = self::dossier_block( $date );
                $dossier_chars = function_exists( 'mb_strlen' ) ? (int) mb_strlen( $dossier_block, 'UTF-8' ) : (int) strlen( $dossier_block );

                // Issue #135: Compute effective memory budget and build tiered memory context
                $configured_mem_budget     = PressHub_AI_Settings_Storage::get_memory_podcast_budget_chars();
                // Issue #188: the model's input window, not the module's max output tokens.
                $configured_context_tokens = PressHub_AI_Context_Estimator::model_context_window_tokens( 'briefing_podcast' );

                $full_prompt_chars    = mb_strlen( $system_prompt, 'UTF-8' ) + $briefing_chars + $dossier_chars;
                $effective_mem_budget = PressHub_AI_Context_Estimator::compute_memory_budget_for_context(
                    $configured_mem_budget,
                    $full_prompt_chars,
                    $configured_context_tokens
                );

                if ( $effective_mem_budget < $configured_mem_budget && class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::warning(
                        'Memory budget shrunk to fit model context limit alongside podcast input',
                        [
                            'configured_budget' => $configured_mem_budget,
                            'effective_budget'  => $effective_mem_budget,
                            'input_chars'       => $full_prompt_chars,
                        ]
                    );
                }

                $mem = class_exists( 'PressHub_AI_Memory_Context_Builder' )
                    ? PressHub_AI_Memory_Context_Builder::build( $date, $edition, 'podcast', $effective_mem_budget )
                    : [ 'text' => '', 'used_morning_digest' => false, 'manifest' => [ 'enabled' => false ] ];

                self::$last_memory_manifest        = $mem['manifest'] ?? [];
                self::$last_memory_chars           = (int) ( $mem['manifest']['used_chars'] ?? 0 );
                self::$last_memory_tokens_estimate = (int) ( $mem['manifest']['tokens_estimate'] ?? 0 );

                if ( class_exists( 'PressHub_AI_Context_Estimator' ) ) {
                    PressHub_AI_Context_Estimator::estimate_prompt_with_memory( trim( $briefing_text ), (string) ( $mem['text'] ?? '' ) );
                }

                if ( $has_memory_in_system ) {
                    if ( '' !== ( $mem['text'] ?? '' ) ) {
                        $system_prompt = str_replace( '{memory_context}', $mem['text'], $system_prompt );
                    } else {
                        $system_prompt = PressHub_AI_Memory_Context_Builder::strip_placeholder( $system_prompt );
                    }
                    $memory_user_block = '';
                } else {
                    $memory_user_block = ( '' !== ( $mem['text'] ?? '' ) ) ? "\n\n" . trim( $mem['text'] ) . "\n" : '';
                }

                self::$last_input_breakdown = [
                    'context_mode'              => $context_mode,
                    'context_used'              => 'curated_briefing',
                    'briefing_text_used'        => true,
                    'briefing_chars'            => $briefing_chars,
                    'dossier_chars'             => $dossier_chars,
                    'memory_chars'              => self::$last_memory_chars,
                    'memory_tokens_estimate'    => self::$last_memory_tokens_estimate,
                    'articles_in_system_prompt' => $articles_in_system,
                    'articles'                  => $articles_in_system ? self::breakdown_articles( $articles ) : [],
                    'not_selected'              => $not_selected,
                ];

                $user_prompt = sprintf(
                    "Ημερομηνία: %s\nΣτόχος Διάρκειας: %s\nΠροϋπολογισμός Λέξεων: περίπου %d λέξεις%s\n\nΠαρακάτω ακολουθεί το συνταχθέν κείμενο της %s:\n\n%s\n\nΠαρακαλώ συνέταξε το πλήρες κείμενο %s στα Ελληνικά με %s βασισμένο στην παραπάνω %s.",
                    $date,
                    $specs['description'],
                    $specs['target_words'],
                    $memory_user_block,
                    $edition_label,
                    trim( $briefing_text ),
                    $podcast_task_label,
                    $presenter_mention,
                    $briefing_ref_label
                );
                if ( '' !== $dossier_block ) {
                    $user_prompt .= "\n\n" . $dossier_block;
                }

                return [
                    'system_prompt' => $system_prompt,
                    'user_prompt'   => $user_prompt,
                ];
            }
        }

        // Default / Fallback: 'harvested_articles' mode (with a daily dossier,
        // $articles already holds its stories, see above).
        $sources = $this->get_sources_list( $articles );
        $context = $this->format_articles_context( $articles );
        $articles_chars = function_exists( 'mb_strlen' ) ? (int) mb_strlen( $context, 'UTF-8' ) : (int) strlen( $context );

        // Issue #135: Compute effective memory budget and build tiered memory context
        $configured_mem_budget     = PressHub_AI_Settings_Storage::get_memory_podcast_budget_chars();
        // Issue #188: the model's input window, not the module's max output tokens.
        $configured_context_tokens = PressHub_AI_Context_Estimator::model_context_window_tokens( 'briefing_podcast' );

        $full_prompt_chars    = mb_strlen( $system_prompt, 'UTF-8' ) + $articles_chars;
        $effective_mem_budget = PressHub_AI_Context_Estimator::compute_memory_budget_for_context(
            $configured_mem_budget,
            $full_prompt_chars,
            $configured_context_tokens
        );

        if ( $effective_mem_budget < $configured_mem_budget && class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning(
                'Memory budget shrunk to fit model context limit alongside podcast input',
                [
                    'configured_budget' => $configured_mem_budget,
                    'effective_budget'  => $effective_mem_budget,
                    'input_chars'       => $full_prompt_chars,
                ]
            );
        }

        $mem = class_exists( 'PressHub_AI_Memory_Context_Builder' )
            ? PressHub_AI_Memory_Context_Builder::build( $date, $edition, 'podcast', $effective_mem_budget )
            : [ 'text' => '', 'used_morning_digest' => false, 'manifest' => [ 'enabled' => false ] ];

        self::$last_memory_manifest        = $mem['manifest'] ?? [];
        self::$last_memory_chars           = (int) ( $mem['manifest']['used_chars'] ?? 0 );
        self::$last_memory_tokens_estimate = (int) ( $mem['manifest']['tokens_estimate'] ?? 0 );

        if ( class_exists( 'PressHub_AI_Context_Estimator' ) ) {
            PressHub_AI_Context_Estimator::estimate_prompt_with_memory( $context, (string) ( $mem['text'] ?? '' ) );
        }

        if ( $has_memory_in_system ) {
            if ( '' !== ( $mem['text'] ?? '' ) ) {
                $system_prompt = str_replace( '{memory_context}', $mem['text'], $system_prompt );
            } else {
                $system_prompt = PressHub_AI_Memory_Context_Builder::strip_placeholder( $system_prompt );
            }
            $memory_user_block = '';
        } else {
            $memory_user_block = ( '' !== ( $mem['text'] ?? '' ) ) ? "\n\n" . trim( $mem['text'] ) . "\n" : '';
        }

        self::$last_input_breakdown = [
            'context_mode'              => $context_mode,
            'context_used'              => 'harvested_articles',
            'briefing_text_used'        => false,
            'briefing_chars'            => 0,
            'memory_chars'              => self::$last_memory_chars,
            'memory_tokens_estimate'    => self::$last_memory_tokens_estimate,
            'articles_in_system_prompt' => $articles_in_system,
            'articles'                  => self::breakdown_articles( $articles ),
            'not_selected'              => $not_selected,
        ];

        $podcast_task_label = ( 'noon' === $edition )
            ? __( 'μεσημβρινού podcast', 'presshub-ai-editor' )
            : __( 'podcast', 'presshub-ai-editor' );

        $user_prompt = sprintf(
            "Ημερομηνία: %s\nΣτόχος Διάρκειας: %s\nΠροϋπολογισμός Λέξεων: περίπου %d λέξεις\nΠηγές: %s%s\n\nΠαρακάτω ακολουθεί το συλλεχθέν υλικό ειδήσεων:\n\n%s\n\nΠαρακαλώ συνέταξε το πλήρες κείμενο %s στα Ελληνικά με %s.",
            $date,
            $specs['description'],
            $specs['target_words'],
            $sources,
            $memory_user_block,
            $context,
            $podcast_task_label,
            $presenter_mention
        );

        return [
            'system_prompt' => $system_prompt,
            'user_prompt'   => $user_prompt,
        ];
    }

    /**
     * Parse raw podcast script into structured speaker turns.
     *
     * The system-prompt contract requires the LLM to emit lines in the generic
     * `[SPEAKER_N]:` form (Issue #90 — `[SPEAKER_1]:`, `[SPEAKER_2]:`, `[SPEAKER_3]:`,
     * also `[HOST_N]:`). Those tags are the canonical, first-class input.
     *
     * Legacy Greek-name formats remain supported for back-compat with operators
     * who customized earlier prompts:
     *   - [Μαρία]: Καλημέρα...
     *   - **[Μαρία]:** Καλημέρα...
     *   - **[Νίκος]**: Καλημέρα...
     *   - **Μαρία:** Καλημέρα...
     *   - Μαρία: Καλημέρα...
     *   - [Κώστας]: Καλημέρα...
     *
     * @param string $raw_script    Raw dialogue script.
     * @param string $female_host   Primary host name (default 'Presenter 1').
     * @param string $male_host     Secondary host name (default 'Presenter 2').
     * @param string $tertiary_host Tertiary host name (default 'Presenter 3').
     * @return array List of structured turns [['speaker' => 'female'|'male'|'tertiary', 'speaker_name' => '...', 'text' => '...'], ...]
     */
    public function parse_script_turns( string $raw_script, string $female_host = 'Presenter 1', string $male_host = 'Presenter 2', string $tertiary_host = 'Presenter 3' ): array {
        $raw_script = trim( $raw_script );
        if ( empty( $raw_script ) ) {
            return [];
        }

        $lines = explode( "\n", $raw_script );
        $turns = [];
        $current_speaker = null;
        $current_speaker_name = null;
        $current_text_lines = [];

        // Regular expression matching speaker lines like:
        // [Μαρία]: ..., **[Μαρία]:** ..., **[Μαρία]**: ..., **Μαρία:** ..., Μαρία: ...
        $tag_pattern = '/^(?:\s*[*_#\s]*)\s*(?:\[|\()?([^\n:\]\)]+)(?:\]|\))?\s*(?:[*_]*)\s*:\s*(?:[*_]*)\s*(.*)$/u';

        foreach ( $lines as $line ) {
            $trimmed_line = trim( $line );
            if ( '' === $trimmed_line ) {
                continue;
            }

            // Ignore topic boundary markers so they never leak into turn text
            if ( preg_match( '/^(?:\[|\<\!\-\-|\={2,3}|\#{2,3})\s*TOPIC(?:_START|_END)?/iu', $trimmed_line ) ) {
                continue;
            }

            if ( preg_match( $tag_pattern, $trimmed_line, $matches ) ) {
                $raw_speaker_tag = trim( $matches[1] );
                $line_content    = trim( $matches[2] );

                // Clean speaker tag of markdown symbols or brackets
                $clean_speaker = trim( preg_replace( '/[^\p{L}\p{N}\s]+/u', '', $raw_speaker_tag ) );

                // First-class canonical format: the system prompt (Issue #90) explicitly
                // tells the LLM to emit [SPEAKER_1]: / [SPEAKER_2]: / [SPEAKER_3]: (also
                // [PRESENTER_N]: and [HOST_N]: as tolerated aliases) and forbids any other tag.
                // We extract the numeric index once and bucket by N, falling through to the legacy
                // Greek-name / English-alias clauses only if no [SPEAKER_N]/[PRESENTER_N]/[HOST_N] match.
                $speaker_idx = null;
                if ( preg_match( '/^(?:speaker|presenter|host)[_\s]?([123])$/iu', $clean_speaker, $idx_match ) ) {
                    $speaker_idx = (int) $idx_match[1];
                }

                // Determine speaker identity.
                $matched_type = null;
                $matched_name = null;

                if ( 1 === $speaker_idx ) {
                    // [SPEAKER_1]:, [PRESENTER_1]:, or [HOST_1]: -> female lead.
                    $matched_type = 'female';
                    $matched_name = $female_host;
                } elseif ( 2 === $speaker_idx ) {
                    // [SPEAKER_2]:, [PRESENTER_2]:, or [HOST_2]: -> male secondary.
                    $matched_type = 'male';
                    $matched_name = $male_host;
                } elseif ( 3 === $speaker_idx && ! empty( $tertiary_host ) ) {
                    // [SPEAKER_3]:, [PRESENTER_3]:, or [HOST_3]: -> tertiary roundtable analyst.
                    $matched_type = 'tertiary';
                    $matched_name = $tertiary_host;
                } elseif ( false !== mb_stripos( $clean_speaker, $female_host ) || false !== stripos( $clean_speaker, 'maria' ) || false !== mb_stripos( $clean_speaker, 'μαρία' ) || false !== stripos( $clean_speaker, 'female' ) || false !== stripos( $clean_speaker, 'host1' ) || false !== stripos( $clean_speaker, 'host 1' ) || false !== stripos( $clean_speaker, 'presenter 1' ) || false !== stripos( $clean_speaker, 'presenter1' ) ) {
                    // Legacy fallback: Greek-name / English-alias recognition for back-compat
                    // with operators who customized earlier prompts before Issue #90.
                    $matched_type = 'female';
                    $matched_name = $female_host;
                } elseif ( ! empty( $tertiary_host ) && ( false !== mb_stripos( $clean_speaker, $tertiary_host ) || false !== stripos( $clean_speaker, 'host3' ) || false !== stripos( $clean_speaker, 'host 3' ) || false !== stripos( $clean_speaker, 'presenter 3' ) || false !== stripos( $clean_speaker, 'presenter3' ) || false !== stripos( $clean_speaker, 'tertiary' ) || false !== mb_stripos( $clean_speaker, 'κώστας' ) ) ) {
                    $matched_type = 'tertiary';
                    $matched_name = $tertiary_host;
                } elseif ( false !== mb_stripos( $clean_speaker, $male_host ) || false !== stripos( $clean_speaker, 'nikos' ) || false !== mb_stripos( $clean_speaker, 'νίκος' ) || false !== stripos( $clean_speaker, 'male' ) || false !== stripos( $clean_speaker, 'host2' ) || false !== stripos( $clean_speaker, 'host 2' ) || false !== stripos( $clean_speaker, 'presenter 2' ) || false !== stripos( $clean_speaker, 'presenter2' ) ) {
                    $matched_type = 'male';
                    $matched_name = $male_host;
                }

                if ( null !== $matched_type ) {
                    // Save previous turn if it exists
                    if ( null !== $current_speaker && ! empty( $current_text_lines ) ) {
                        $full_turn_text = trim( implode( "\n", $current_text_lines ) );
                        // Strip any lingering markdown bold wrappers from the text edges
                        $full_turn_text = trim( preg_replace( '/^\*\*|\*\*$/', '', $full_turn_text ) );
                        if ( '' !== $full_turn_text ) {
                            $turns[] = [
                                'speaker'      => $current_speaker,
                                'speaker_name' => $current_speaker_name,
                                'text'         => $full_turn_text,
                            ];
                        }
                    }

                    $current_speaker      = $matched_type;
                    $current_speaker_name = $matched_name;
                    $current_text_lines   = [];

                    // Strip any leading/trailing markdown asterisks from line content
                    $line_content = trim( preg_replace( '/^\*\*|\*\*$/', '', $line_content ) );
                    if ( '' !== $line_content ) {
                        $current_text_lines[] = $line_content;
                    }
                    continue;
                }
            }

            // If we are currently inside a turn, append this continuation line
            if ( null !== $current_speaker ) {
                // Ignore Markdown title headings like "### Title" if they look like header metadata
                if ( 0 === strpos( $trimmed_line, '#' ) && empty( $current_text_lines ) ) {
                    continue;
                }
                // Ignore horizontal divider lines like "---" or "___"
                if ( preg_match( '/^[-=_*]{3,}$/', $trimmed_line ) ) {
                    continue;
                }
                // Ignore stage directions enclosed entirely in parentheses, brackets, or braces, e.g. (μουσική), [intro music]
                if ( preg_match( '/^\s*[\(\[\{].*?[\)\]\}]\s*$/u', $trimmed_line ) ) {
                    continue;
                }
                $current_text_lines[] = $trimmed_line;
            }
        }

        // Flush last turn
        if ( null !== $current_speaker && ! empty( $current_text_lines ) ) {
            $full_turn_text = trim( implode( "\n", $current_text_lines ) );
            $full_turn_text = trim( preg_replace( '/^\*\*|\*\*$/', '', $full_turn_text ) );
            if ( '' !== $full_turn_text ) {
                $turns[] = [
                    'speaker'      => $current_speaker,
                    'speaker_name' => $current_speaker_name,
                    'text'         => $full_turn_text,
                ];
            }
        }

        return $turns;
    }

    /**
     * Parse podcast script into structured topic sections.
     *
     * Identifies topic boundaries formatted like:
     *   [TOPIC_START: Title of Topic]
     *   ... dialogue ...
     *   [TOPIC_END]
     *
     * Also supports Markdown/HTML variants:
     *   <!-- TOPIC_START: Title --> ... <!-- TOPIC_END -->
     *   === TOPIC: Title ===
     *   ### TOPIC: Title
     *
     * If no explicit topic markers are found, splits the turns into logical chunks (4-6 turns each)
     * to prevent neural multi-speaker voice drift.
     *
     * @param string $raw_script     Raw script text.
     * @param string $female_host    Lead host name (default 'Presenter 1').
     * @param string $male_host      Secondary host name (default 'Presenter 2').
     * @param string $tertiary_host  Tertiary host name (default 'Presenter 3').
     * @param int    $fallback_chunk Fallback turn chunk size (default 5).
     * @return array List of topic blocks: [['title' => '...', 'script' => '...', 'turns' => [...]], ...]
     */
    public function parse_script_topics( string $raw_script, string $female_host = 'Presenter 1', string $male_host = 'Presenter 2', string $tertiary_host = 'Presenter 3', int $fallback_chunk = 5 ): array {
        $raw_script = trim( $raw_script );
        if ( empty( $raw_script ) ) {
            return [];
        }

        $topics = [];

        // Check for [TOPIC_START: <title>] ... [TOPIC_END] or HTML/Markdown markers
        $has_explicit_topics = (
            false !== stripos( $raw_script, 'TOPIC_START' )
            || false !== stripos( $raw_script, 'TOPICSTART' )
            || false !== stripos( $raw_script, 'TOPIC:' )
        );

        if ( $has_explicit_topics ) {
            $lines = explode( "\n", $raw_script );
            $current_title = null;
            $current_topic_lines = [];

            foreach ( $lines as $line ) {
                $trimmed = trim( $line );

                // Match [TOPIC_START: Title] or <!-- TOPIC_START: Title --> or === TOPIC: Title === or ### TOPIC: Title or TOPICSTART: Title
                if ( preg_match( '/^(?:\[|\<\!\-\-|\={2,3}|\#{2,3})?\s*TOPIC(?:_?START)?\s*:\s*([^\]\>\=]+)(?:\]|\-\-\>|\={2,3})?/iu', $trimmed, $m ) ) {
                    // Flush previous topic if any
                    if ( null !== $current_title || ! empty( $current_topic_lines ) ) {
                        $topic_text = trim( implode( "\n", $current_topic_lines ) );
                        if ( '' !== $topic_text ) {
                            $turns = $this->parse_script_turns( $topic_text, $female_host, $male_host, $tertiary_host );
                            if ( ! empty( $turns ) ) {
                                $topics[] = [
                                    'title'  => $current_title ?: __( 'Ενότητα', 'presshub-ai-editor' ),
                                    'script' => $topic_text,
                                    'turns'  => $turns,
                                ];
                            }
                        }
                    }

                    $current_title = trim( $m[1] );
                    $current_topic_lines = [];
                    continue;
                }

                // Match [TOPIC_END] or <!-- TOPIC_END --> or TOPICEND]
                if ( preg_match( '/^(?:\[|\<\!\-\-)?\s*TOPIC_?END\s*(?:\]|\-\-\>)?/iu', $trimmed ) ) {
                    if ( ! empty( $current_topic_lines ) ) {
                        $topic_text = trim( implode( "\n", $current_topic_lines ) );
                        if ( '' !== $topic_text ) {
                            $turns = $this->parse_script_turns( $topic_text, $female_host, $male_host, $tertiary_host );
                            if ( ! empty( $turns ) ) {
                                $topics[] = [
                                    'title'  => $current_title ?: __( 'Ενότητα', 'presshub-ai-editor' ),
                                    'script' => $topic_text,
                                    'turns'  => $turns,
                                ];
                            }
                        }
                    }
                    $current_title = null;
                    $current_topic_lines = [];
                    continue;
                }

                if ( null !== $current_title || ! empty( $current_topic_lines ) ) {
                    $current_topic_lines[] = $line;
                }
            }

            // Flush remaining lines
            if ( ! empty( $current_topic_lines ) ) {
                $topic_text = trim( implode( "\n", $current_topic_lines ) );
                if ( '' !== $topic_text ) {
                    $turns = $this->parse_script_turns( $topic_text, $female_host, $male_host, $tertiary_host );
                    if ( ! empty( $turns ) ) {
                        $topics[] = [
                            'title'  => $current_title ?: __( 'Ενότητα', 'presshub-ai-editor' ),
                            'script' => $topic_text,
                            'turns'  => $turns,
                        ];
                    }
                }
            }
        }

        // If explicit parsing yielded topics, return them
        if ( ! empty( $topics ) ) {
            return $topics;
        }

        // Fallback: No explicit topic markers found in script.
        // Chunk all parsed turns into groups of $fallback_chunk turns (e.g. 5 turns)
        $all_turns = $this->parse_script_turns( $raw_script, $female_host, $male_host, $tertiary_host );
        if ( empty( $all_turns ) ) {
            return [];
        }

        $chunks = array_chunk( $all_turns, max( 2, $fallback_chunk ) );
        foreach ( $chunks as $idx => $chunk_turns ) {
            $num = $idx + 1;
            $script_parts = [];
            foreach ( $chunk_turns as $turn ) {
                $name = $turn['speaker_name'] ?? ( 'female' === $turn['speaker'] ? $female_host : $male_host );
                $script_parts[] = "[{$name}]: " . $turn['text'];
            }
            $topics[] = [
                'title'  => sprintf( /* translators: %d: num. */ __( 'Ενότητα %d', 'presshub-ai-editor' ), $num ),
                'script' => implode( "\n\n", $script_parts ),
                'turns'  => $chunk_turns,
            ];
        }

        return $topics;
    }

    /**
     * Save generated podcast dialogue script to briefing storage directory.
     *
     * @param string $date             Briefing date (YYYY-MM-DD).
     * @param string $script           Dialogue script text.
     * @param string $context_mode     Optional — 'curated_briefing' or 'harvested_articles' (Issue #79).
     * @param int    $source_post_id   Optional source WP post ID (curated mode).
     * @param string $attempted_at     Optional ISO 8601 attempted timestamp.
     * @param string $edition          Briefing edition ('morning' or 'noon').
     * @param int    $generation_record_id Optional Issue #131 generation record ID, stored in the sidecar meta.
     * @return bool True on success, false on failure.
     */
    public function save_script( string $date, string $script, string $context_mode = '', int $source_post_id = 0, string $attempted_at = '', string $edition = 'morning', int $generation_record_id = 0 ): bool {
        // Smart parameter shift: if caller called save_script($date, $script, $edition)
        if ( in_array( $context_mode, [ 'morning', 'noon' ], true ) && 'morning' === $edition && 0 === $source_post_id && '' === $attempted_at ) {
            $edition = $context_mode;
            $context_mode = '';
        }
        $edition = ( 'noon' === $edition ) ? 'noon' : 'morning';

        if ( empty( $date ) ) {
            $date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
        }

        $harvester = new PressHub_AI_News_Harvester();
        $dir       = $harvester->get_snapshot_dir( $date );

        if ( ! is_dir( $dir ) ) {
            if ( function_exists( 'wp_mkdir_p' ) ) {
                wp_mkdir_p( $dir );
            } else {
                @mkdir( $dir, 0755, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- failure is handled by the return value.
            }
        }

        $filename = ( 'noon' === $edition ) ? 'podcast-script-noon.txt' : 'podcast-script.txt';
        $path     = trailingslashit( $dir ) . $filename;
        $saved    = ( false !== @file_put_contents( $path, $script ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- failure is handled by the return value.

        // Issue #79 — persist execution lifecycle metadata for the Briefing
        // Hub stage card. Kept in a sibling JSON file (no WP post) so the
        // aggregator can rebuild "Curated Morning Briefing" vs "Direct
        // Harvested Articles" without parsing the script body. Schema is
        // additive and forward-compatible: missing/old files simply yield
        // null/empty values in the aggregator.
        $normalized_context = in_array( $context_mode, [ 'curated_briefing', 'harvested_articles' ], true ) ? $context_mode : '';
        $meta_filename      = ( 'noon' === $edition ) ? 'podcast-script-noon.meta.json' : 'podcast-script.meta.json';
        $meta_path          = trailingslashit( $dir ) . $meta_filename;
        $sidecar_exists     = file_exists( $meta_path );
        // Persistence rule: write the sidecar only when (a) the caller
        // explicitly supplied a recognized context_mode (or non-zero source
        // post id), OR (b) no sidecar exists yet. This prevents a follow-up
        // call with a bogus context_mode from erasing a previously-persisted
        // valid mode while still allowing an existing-script re-save to
        // stamp completed_at and attempted_at on the first invocation.
        if ( $saved && ( '' !== $normalized_context || $source_post_id > 0 || ( '' !== (string) $attempted_at && ! $sidecar_exists ) ) ) {
            $meta = [
                'context_mode'   => $normalized_context,
                'source_post_id' => max( 0, $source_post_id ),
                'attempted_at'   => (string) $attempted_at,
                'completed_at'   => function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' ),
                'edition'        => $edition,
                'generation_record_id' => max( 0, $generation_record_id ),
            ];
            @file_put_contents( $meta_path, wp_json_encode( $meta, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- failure is handled by the return value.
        }

        // Issue #134: deterministic podcast opening/closing line capture for editorial memory
        if ( $saved && class_exists( 'PressHub_AI_Memory_Store' ) ) {
            if ( class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_memory_enabled() ) {
                $turns = $this->parse_script_turns( $script );
                if ( ! empty( $turns ) ) {
                    $first_turn   = reset( $turns );
                    $last_turn    = end( $turns );
                    $opening_line = trim( (string) ( $first_turn['text'] ?? '' ) );
                    $closing_line = trim( (string) ( $last_turn['text'] ?? '' ) );
                    PressHub_AI_Memory_Store::update_podcast_lines(
                        $date,
                        $edition,
                        $opening_line,
                        $closing_line,
                        $source_post_id > 0 ? $source_post_id : null
                    );
                }
            } else {
                if ( class_exists( 'PressHub_AI_Logger' ) ) {
                    PressHub_AI_Logger::info(
                        'Podcast memory lines update skipped: editorial memory is disabled',
                        [ 'date' => $date, 'edition' => $edition ]
                    );
                }
            }
        }

        return $saved;
    }

    /**
     * Issue #79 — Read podcast-script lifecycle metadata (context mode,
     * source post ID, attempted/completed timestamps) previously written
     * by save_script(). Returns an empty array when no metadata file
     * exists (legacy runs).
     *
     * @param string $date    Briefing date (YYYY-MM-DD).
     * @param string $edition Briefing edition ('morning' or 'noon').
     * @return array{context_mode:string,source_post_id:int,attempted_at:string,completed_at:string,edition:string,generation_record_id:int}
     */
    public function get_script_meta( string $date, string $edition = 'morning' ): array {
        $edition = ( 'noon' === $edition ) ? 'noon' : 'morning';
        if ( empty( $date ) ) {
            $date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
        }

        $defaults = [
            'context_mode'   => '',
            'source_post_id' => 0,
            'attempted_at'   => '',
            'completed_at'   => '',
            'edition'        => $edition,
            'generation_record_id' => 0,
        ];

        $harvester     = new PressHub_AI_News_Harvester();
        $meta_filename = ( 'noon' === $edition ) ? 'podcast-script-noon.meta.json' : 'podcast-script.meta.json';
        $path          = trailingslashit( $harvester->get_snapshot_dir( $date ) ) . $meta_filename;

        if ( ! file_exists( $path ) ) {
            return $defaults;
        }

        $content = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- failure is handled by the return value.
        if ( false === $content || '' === trim( $content ) ) {
            return $defaults;
        }

        $decoded = json_decode( $content, true );
        if ( ! is_array( $decoded ) ) {
            return $defaults;
        }

        $mode = isset( $decoded['context_mode'] ) && in_array( $decoded['context_mode'], [ 'curated_briefing', 'harvested_articles' ], true )
            ? $decoded['context_mode']
            : '';

        return [
            'context_mode'   => $mode,
            'source_post_id' => isset( $decoded['source_post_id'] ) ? (int) $decoded['source_post_id'] : 0,
            'attempted_at'   => isset( $decoded['attempted_at'] ) ? (string) $decoded['attempted_at'] : '',
            'completed_at'   => isset( $decoded['completed_at'] ) ? (string) $decoded['completed_at'] : '',
            'edition'        => isset( $decoded['edition'] ) ? (string) $decoded['edition'] : $edition,
            'generation_record_id' => isset( $decoded['generation_record_id'] ) ? max( 0, (int) $decoded['generation_record_id'] ) : 0,
        ];
    }

    /**
     * Load podcast dialogue script from briefing storage directory.
     *
     * @param string $date    Briefing date (YYYY-MM-DD).
     * @param string $edition Briefing edition ('morning' or 'noon').
     * @return string|null Script content or null if not found.
     */
    public function get_script( string $date, string $edition = 'morning' ): ?string {
        $edition = ( 'noon' === $edition ) ? 'noon' : 'morning';
        if ( empty( $date ) ) {
            $date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
        }

        $harvester = new PressHub_AI_News_Harvester();
        $filename  = ( 'noon' === $edition ) ? 'podcast-script-noon.txt' : 'podcast-script.txt';
        $path      = trailingslashit( $harvester->get_snapshot_dir( $date ) ) . $filename;

        if ( ! file_exists( $path ) ) {
            return null;
        }

        $content = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- failure is handled by the return value.
        if ( false === $content || '' === trim( $content ) ) {
            return null;
        }

        return $content;
    }

    /**
     * Generate daily podcast dialogue script from harvested articles snapshot or curated briefing.
     *
     * @param string                       $date                 Target date (YYYY-MM-DD).
     * @param PressHub_AI_API_Client|null $api_client           Optional API client instance.
     * @param string                       $preset_id            Optional preset slug override.
     * @param string                       $duration             Optional duration option override ('3_min', '5_min', '10_min').
     * @param string                       $context_mode         Context mode ('curated_briefing' or 'harvested_articles').
     * @param array                        $selected_article_ids Optional list of selected article IDs to filter by.
     * @param string                       $edition              Briefing edition ('morning' or 'noon').
     * @return array|WP_Error Result payload array or WP_Error on failure.
     */
    public function generate_dialogue_script( string $date = '', ?PressHub_AI_API_Client $api_client = null, string $preset_id = '', string $duration = '', string $context_mode = 'curated_briefing', array $selected_article_ids = [], string $edition = 'morning' ) {
        $edition = ( 'noon' === $edition ) ? 'noon' : 'morning';
        if ( empty( $date ) ) {
            $date = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
        }

        // 1. Load snapshot from harvester
        $harvester = new PressHub_AI_News_Harvester();
        $snapshot  = $harvester->load_snapshot( $date, $edition );
        $articles  = ( ! empty( $snapshot ) && ! empty( $snapshot['articles'] ) && is_array( $snapshot['articles'] ) ) ? $snapshot['articles'] : [];

        // 2.115.4: every harvested article ticked in the Hub is no selection,
        // so the daily dossier is used.
        if ( PressHub_AI_News_Curator::selection_is_whole_pool( $selected_article_ids, $articles ) ) {
            $selected_article_ids = [];
        }

        if ( empty( $articles ) ) {
            $briefing_content = null;
            if ( 'curated_briefing' === $context_mode ) {
                $curator = new PressHub_AI_News_Curator();
                $briefing_content = $curator->get_briefing_content( $date, $edition );
            }

            if ( empty( $briefing_content ) ) {
                return new WP_Error(
                    'no_articles',
                    sprintf( /* translators: 1: date, 2: edition. */ __( 'No harvested articles found for date: %1$s (%2$s edition)', 'presshub-ai-editor' ), $date, $edition )
                );
            }
        }

        // 2. Build prompts (context mode, preset, duration, date, article filtering, edition)
        $prompts = $this->build_dialogue_prompt( $articles, $preset_id, $duration, $date, $context_mode, $selected_article_ids, null, $edition );

        // 3. Call AI provider
        if ( null === $api_client ) {
            $api_client = new PressHub_AI_API_Client( 'briefing_podcast' );
        }
        if ( method_exists( $api_client, 'set_action' ) ) {
            $api_client->set_action( 'podcast_script' );
        }

        $style = class_exists( 'PressHub_AI_Settings_Storage' )
            ? PressHub_AI_Settings_Storage::get_podcast_style()
            : 'default_greek_chat';

        $model_source    = method_exists( $api_client, 'get_model_source' ) ? $api_client->get_model_source() : '';
        $provider_source = method_exists( $api_client, 'get_provider_source' ) ? $api_client->get_provider_source() : '';

        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            $pod_provider_id = method_exists( $api_client, 'get_provider_id' ) ? $api_client->get_provider_id() : ( method_exists( $api_client, 'get_provider' ) ? $api_client->get_provider() : '' );
            $pod_model       = method_exists( $api_client, 'get_model' ) ? $api_client->get_model() : '';
            PressHub_AI_Logger::info(
                sprintf(
                    'Starting podcast script generation for %s (edition: %s): provider=%s, model=%s, style=%s (source: %s)',
                    $date,
                    $edition,
                    $pod_provider_id,
                    $pod_model,
                    $style,
                    $model_source
                )
            );
        }

        $turn_metadata = [
            'style'           => $style,
            'model_source'    => $model_source,
            'provider_source' => $provider_source,
            'edition'         => $edition,
        ];

        // Issue #131 - reset usage capture so the record reflects only this call.
        if ( class_exists( 'PressHub_AI_Token_Logger' ) && method_exists( 'PressHub_AI_Token_Logger', 'reset_last_llm_request' ) ) {
            PressHub_AI_Token_Logger::reset_last_llm_request();
        }
        $gen_t0 = microtime( true );
        $api_client->suppress_provider_prompt_log = true;
        $response = $api_client->call_provider( $prompts['system_prompt'], $prompts['user_prompt'], false, [], null, $turn_metadata );
        $api_client->suppress_provider_prompt_log = false;
        $gen_duration_ms = (int) round( ( microtime( true ) - $gen_t0 ) * 1000 );

        // Issue #131 - persist the complete generation record (success and error).
        $record_id = 0;
        if ( class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            $gen_usage = ( class_exists( 'PressHub_AI_Token_Logger' ) && method_exists( 'PressHub_AI_Token_Logger', 'get_last_llm_request' ) )
                ? ( PressHub_AI_Token_Logger::get_last_llm_request() ?? [] )
                : [];
            $record_duration = ! empty( $duration )
                ? $duration
                : ( class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_target_duration() : '5_min' );
            // What call_provider() added to the system prompt (editorial agenda,
            // people and policy fiches): the record keeps the prompt as sent
            // and lists the fiches, like every other generation record.
            $gen_injected = method_exists( 'PressHub_AI_Generation_Recorder', 'apply_injected_context' )
                ? PressHub_AI_Generation_Recorder::apply_injected_context( $prompts['system_prompt'], [] )
                : [ $prompts['system_prompt'], [] ];
            $record_id = (int) PressHub_AI_Generation_Recorder::record( [
                'kind'          => 'podcast_script',
                'briefing_date' => $date,
                'edition'       => $edition,
                'status'        => is_wp_error( $response ) ? 'error' : 'success',
                'error_message' => is_wp_error( $response ) ? $response->get_error_message() : '',
                'memory'        => $this->last_memory_manifest(),
                'config'        => array_merge( PressHub_AI_Generation_Recorder::build_client_config(
                    $api_client,
                    [
                        'preset_id'    => $preset_id,
                        'edition'      => $edition,
                        'context_mode' => $context_mode,
                        'duration'     => $record_duration,
                        'style'        => $style,
                        'prompt_versions' => $this->last_prompt_versions(),
                    ]
                ), $gen_injected[1] ),
                'inputs'        => $this->last_input_breakdown() + [ 'selected_article_ids' => $selected_article_ids ],
                'system_prompt' => (string) $gen_injected[0],
                'user_prompt'   => $prompts['user_prompt'],
                'response_text' => is_wp_error( $response ) ? '' : (string) $response,
                'usage'         => $gen_usage,
                'duration_ms'   => $gen_duration_ms,
            ] );
        }

        if ( function_exists( 'presshub_ai_log_prompts' ) ) {
            $req_meta = method_exists( $api_client, 'get_request_meta' )
                ? $api_client->get_request_meta()
                : PressHub_AI_API_Client::current_request_meta();
            presshub_ai_log_prompts(
                'podcast_script',
                $prompts['system_prompt'],
                $prompts['user_prompt'],
                is_wp_error( $response ) ? 'ERROR: ' . $response->get_error_message() : $response,
                $req_meta
            );
        }

        if ( is_wp_error( $response ) ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( 'Podcast script AI generation error: ' . $response->get_error_message() );
            }
            return $response;
        }

        // 4. Parse turns
        $host1 = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_host_female() : (string) get_option( self::OPTION_HOST_FEMALE, 'Μαρία' );
        if ( empty( trim( $host1 ) ) ) {
            $host1 = 'Μαρία';
        }
        $host1 = apply_filters( 'presshub_ai_podcast_host1_name', $host1 );

        $host2 = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_host_male() : (string) get_option( self::OPTION_HOST_MALE, 'Νίκος' );
        if ( empty( trim( $host2 ) ) ) {
            $host2 = 'Νίκος';
        }
        $host2 = apply_filters( 'presshub_ai_podcast_host2_name', $host2 );

        $host3 = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_host_tertiary() : 'Presenter 3';
        if ( empty( trim( $host3 ) ) ) {
            $host3 = 'Presenter 3';
        }
        $host3 = apply_filters( 'presshub_ai_podcast_host3_name', $host3 );

        $turns = $this->parse_script_turns( $response, $host1, $host2, $host3 );
        if ( empty( $turns ) ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Failed parsing dialogue turns from AI script: ' . substr( $response, 0, 300 ) );
            }
            return new WP_Error(
                'invalid_dialogue_format',
                __( 'Failed to parse dialogue turns from generated podcast script.', 'presshub-ai-editor' )
            );
        }

        foreach ( $turns as &$turn ) {
            $turn['model_source']    = $model_source;
            $turn['provider_source'] = $provider_source;
        }
        unset( $turn );

        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( sprintf( 'Generated podcast script for %s (edition: %s): %d turns parsed', $date, $edition, count( $turns ) ) );
        }

        // Issue #79 — record the timestamp when script generation was *attempted*
        // so the Briefing Hub stage card can later show "Attempted at HH:MM:SS"
        // even if the LLM call later fails. Mirrors the spec's request for
        // start-and-finish timestamps per pipeline stage.
        $script_attempted_at = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );

        // 5. Persist script to daily briefing directory
        // Issue #79 — pass through context mode + source post id + attempted
        // timestamp so get_script_meta() can later rebuild "Curated Morning
        // Briefing vs Direct Harvested Articles" without parsing the body.
        // We deliberately avoid importing PressHub_AI_Briefing_Admin here
        // (cross-class include would risk a circular require chain). Inline
        // a small get_posts() lookup mirroring its find_briefing_post() logic.
        $briefing_source_post_id = 0;
        if ( 'curated_briefing' === $context_mode && function_exists( 'get_posts' ) ) {
            $meta_query = [
                [ 'key' => '_presshub_briefing_date', 'value' => $date ],
                [ 'key' => '_presshub_briefing_type', 'value' => 'text' ],
            ];
            if ( 'noon' === $edition ) {
                $meta_query[] = [ 'key' => '_presshub_briefing_edition', 'value' => 'noon' ];
            } else {
                $meta_query[] = [
                    'relation' => 'OR',
                    [ 'key' => '_presshub_briefing_edition', 'value' => 'morning' ],
                    [ 'key' => '_presshub_briefing_edition', 'compare' => 'NOT EXISTS' ],
                ];
            }
            $briefing_posts = get_posts( [
                'post_type'      => 'post',
                'post_status'    => 'any',
                'posts_per_page' => 1,
                'meta_query'     => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded lookup for one briefing post.
            ] );
            if ( ! empty( $briefing_posts ) ) {
                $briefing_source_post_id = (int) $briefing_posts[0]->ID;
            }
        }
        $this->save_script( $date, $response, $context_mode, $briefing_source_post_id, $script_attempted_at, $edition, $record_id );

        // 6. Calculate word count
        $word_count = (int) PressHub_AI_Context_Estimator::utf8_word_count( $response );

        return [
            'date'         => $date,
            'edition'      => $edition,
            'raw_script'   => $response,
            'turns'        => $turns,
            'turns_count'  => count( $turns ),
            'word_count'   => $word_count,
            'duration'     => ! empty( $duration ) ? $duration : '5_min',
            'context_mode' => $context_mode,
            'saved'        => true,
            // Issue #131 - persisted generation record (0 when not recorded).
            'generation_record_id' => (int) $record_id,
        ];
    }
}
