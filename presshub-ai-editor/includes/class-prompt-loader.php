<?php
/**
 * PressHub_AI_Prompt_Loader — Dedicated prompt template asset loader.
 *
 * Externalizes prompt engineering templates from PHP business logic into
 * dedicated asset files located in `assets/prompts/`.
 *
 * Implements the Zero-Silent-Fallback Principle: if a requested template
 * file is missing, empty, or unreadable on disk, execution fails loudly
 * with a RuntimeException and logs an ERROR to PressHub_AI_Logger.
 *
 * @package PressHub_AI_Editor
 * @since 2.3.3
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Prompt_Loader {

    /**
     * In-memory cache for prompt templates to avoid redundant disk I/O.
     *
     * @var array<string, string>
     */
    private static array $cache = [];

    /**
     * Get the base directory path for prompt asset templates.
     *
     * @return string Normalized directory path.
     */
    public static function get_prompts_dir(): string {
        return dirname( __DIR__ ) . '/assets/prompts';
    }

    /**
     * Clear the in-memory prompt template cache.
     *
     * @return void
     */
    public static function clear_cache(): void {
        self::$cache = [];
    }

    /**
     * Load a prompt template from disk by relative path.
     *
     * @param string $relative_path Relative path from assets/prompts (e.g. 'podcast/default_greek_chat_2.txt').
     * @return string Prompt template contents.
     * @throws InvalidArgumentException If relative path attempts directory traversal.
     * @throws RuntimeException If the template file is missing, unreadable, or empty.
     */
    public static function load( string $relative_path ): string {
        $clean_path = str_replace( [ '\\', "\0" ], [ '/', '' ], trim( $relative_path ) );

        if ( str_contains( $clean_path, '..' ) ) {
            throw new InvalidArgumentException(
                sprintf( 'Directory traversal detected in prompt path: %s', esc_html( $relative_path ) )
            );
        }

        if ( isset( self::$cache[ $clean_path ] ) ) {
            return self::$cache[ $clean_path ];
        }

        $full_path = self::get_prompts_dir() . '/' . ltrim( $clean_path, '/' );

        if ( ! file_exists( $full_path ) || ! is_readable( $full_path ) ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error(
                    'Missing prompt template asset file',
                    [
                        'relative_path' => $clean_path,
                        'full_path'     => $full_path,
                    ]
                );
            }
            throw new RuntimeException(
                sprintf( 'Prompt template asset file missing or unreadable: %s', $clean_path ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception message, not output; escaped where it is printed.
            );
        }

        $content = file_get_contents( $full_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local plugin file, not a remote URL.
        if ( false === $content || '' === trim( $content ) ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error(
                    'Prompt template asset file is empty',
                    [
                        'relative_path' => $clean_path,
                        'full_path'     => $full_path,
                    ]
                );
            }
            throw new RuntimeException(
                sprintf( 'Prompt template asset file is empty: %s', $clean_path ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception message, not output; escaped where it is printed.
            );
        }

        self::$cache[ $clean_path ] = $content;
        return $content;
    }

    /**
     * Get the built-in default podcast dialogue prompt for a given host count and style.
     *
     * @param int    $host_count Number of presenters (1, 2, or 3).
     * @param string $style      Dialogue style key.
     * @return string Loaded prompt template.
     */
    public static function get_podcast_prompt( int $host_count = 2, string $style = 'default_greek_chat' ): string {
        $allowed_styles = [ 'default_greek_chat', 'bbc_broadcasting_standards', 'conversational_news_reporting' ];
        if ( ! in_array( $style, $allowed_styles, true ) ) {
            $style = 'default_greek_chat';
        }

        $host_count = ( $host_count >= 1 && $host_count <= 3 ) ? $host_count : 2;

        $file = sprintf( 'podcast/%s_%d.txt', $style, $host_count );
        return self::load( $file );
    }

    /**
     * Get the built-in default news curation briefing prompt.
     *
     * @return string Loaded curation prompt template.
     */
    public static function get_curation_prompt(): string {
        return self::load( 'curation/default_greek_briefing.txt' );
    }

    /**
     * Get the built-in default scorecard evaluation system prompt.
     *
     * @return string Loaded scorecard system prompt template.
     */
    public static function get_scorecard_system_prompt(): string {
        return self::load( 'scorecard/default_scorecard_system.txt' );
    }

    /**
     * Get the built-in default user prompt template for Article QA review.
     *
     * @return string Loaded article QA prompt template.
     */
    public static function get_article_qa_prompt(): string {
        return self::load( 'scorecard/article_qa_user_prompt.txt' );
    }

    /**
     * Get the built-in default user prompt template for Daily Briefing QA review.
     *
     * @return string Loaded briefing QA prompt template.
     */
    public static function get_briefing_qa_prompt(): string {
        return self::load( 'scorecard/briefing_qa_user_prompt.txt' );
    }

    /**
     * Get the built-in default editorial memory context instructions.
     *
     * @return string Loaded memory context instructions prompt template.
     */
    public static function get_memory_context_instructions(): string {
        return self::load( 'memory/context_instructions.txt' );
    }

    /**
     * Get the built-in default daily memory digest prompt.
     *
     * @return string Loaded daily digest prompt template.
     */
    public static function get_daily_digest_prompt(): string {
        return self::load( 'memory/daily_digest.txt' );
    }

    /**
     * Load the weekly background rollup prompt template (Issue #136).
     *
     * @return string
     */
    public static function get_weekly_rollup_prompt(): string {
        return self::load( 'memory/weekly_rollup.txt' );
    }

    /** Role slugs of the AI journalist team with their own prompt asset. */
    const JOURNALIST_ROLES = [ 'editor', 'researcher', 'investigator', 'writer', 'fact_checker', 'copy_editor', 'legal_reviewer', 'seo_editor' ];

    /**
     * Built-in default system prompt for one AI journalist team role (#428/#430).
     * The role prompt assets live in assets/prompts/journalist_team/<role>.txt.
     *
     * @param string $role One of JOURNALIST_ROLES.
     * @return string Loaded prompt template.
     */
    public static function get_journalist_prompt( string $role ): string {
        $role = strtolower( trim( $role ) );
        if ( ! in_array( $role, self::JOURNALIST_ROLES, true ) ) {
            throw new InvalidArgumentException(
                sprintf( 'Unknown journalist team role: %s', $role ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception message, not output; escaped where it is printed.
            );
        }
        return self::load( 'journalist_team/' . $role . '.txt' );
    }

    /**
     * Built-in default topic chooser system prompt for daily research articles
     * (#411 slice 2B, #434). The prompt asset lives in
     * assets/prompts/research/topic_selector.txt.
     *
     * @return string Loaded prompt template.
     */
    public static function get_research_topic_selector_prompt(): string {
        return self::load( 'research/topic_selector.txt' );
    }

    /**
     * Built-in default editorial principles for daily research articles
     * (#536 slice 1). The prompt asset lives in
     * assets/prompts/research/editorial_principles.txt.
     *
     * @return string Loaded prompt template.
     */
    public static function get_research_editorial_principles(): string {
        return self::load( 'research/editorial_principles.txt' );
    }

    /** #533: default reader-facing AI-assistance note template. */
    public static function get_research_ai_note_template(): string {
        return self::load( 'research/ai_note.txt' );
    }

    /**
     * Built-in principles review system prompt for daily research articles
     * (#536 slice 2). The prompt asset lives in
     * assets/prompts/research/principles_review.txt.
     *
     * @return string Loaded prompt template.
     */
    public static function get_research_principles_review_prompt(): string {
        return self::load( 'research/principles_review.txt' );
    }

    /** #534: default Greek correction notice template for published research articles. */
    public static function get_research_correction_notice_template(): string {
        return self::load( 'research/correction_notice.txt' );
    }

    /** #534: default Greek update notice template for published research articles. */
    public static function get_research_update_notice_template(): string {
        return self::load( 'research/update_notice.txt' );
    }

}
