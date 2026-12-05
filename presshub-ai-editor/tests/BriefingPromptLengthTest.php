<?php
/**
 * 2.105.2: long Greek curator and podcast prompts are saved whole.
 *
 * Until 2.105.1 sanitize_briefing_prompt() cut every prompt at 10,000 bytes
 * (about 5,700 Greek characters). Edits past that point were dropped without a
 * word, the stored value did not change, and the prompt history kept no new
 * version. Now the limit is BRIEFING_PROMPT_MAX_CHARS characters, the section
 * save refuses a longer prompt with a field error, and a cut (options.php only)
 * never splits a character.
 */

require_once __DIR__ . '/wordpress-stubs.php';
if ( ! function_exists( 'untrailingslashit' ) ) {
    function untrailingslashit( $value ) {
        return rtrim( (string) $value, '/\\' );
    }
}
require_once __DIR__ . '/wp-action-wrapper.php';
require_once __DIR__ . '/../includes/class-provider-defaults.php';
require_once __DIR__ . '/../includes/class-provider-store.php';
require_once __DIR__ . '/../includes/class-audit-logger.php';
require_once __DIR__ . '/../includes/class-settings-storage.php';
require_once __DIR__ . '/../includes/class-settings-render.php';
require_once __DIR__ . '/../includes/class-settings.php';
require_once __DIR__ . '/../includes/class-ajax-handlers.php';
foreach ( [ 'class-social-settings-storage.php', 'class-social-tiktok-narrator.php', 'class-social-tiktok-music.php', 'class-social-tiktok-shorts.php', 'class-social-post-images.php', 'class-social-image-library.php', 'class-social-ai-copywriter.php' ] as $presshub_f ) {
    require_once __DIR__ . '/../includes/' . $presshub_f;
}

class BriefingPromptLengthTest {

    private static array $failures = [];

    private static function check( bool $ok, string $what ): void {
        if ( ! $ok ) {
            self::$failures[] = $what;
        }
    }

    /** A Greek text of $chars characters (2 bytes each in UTF-8), ending in a marker. */
    private static function greek( int $chars ): string {
        $end  = 'ΤΕΛΟΣ';
        $body = str_repeat( 'α', $chars - mb_strlen( $end, 'UTF-8' ) );
        return $body . $end;
    }

    private static function save( PressHub_AI_Ajax_Handlers $handlers, string $tab, array $payload ): array {
        $_POST = [
            'tab'         => $tab,
            'nonce'       => 'valid_nonce',
            'payload_b64' => base64_encode( json_encode( $payload ) ),
        ];
        $GLOBALS['NONCE_VALID']       = true;
        $GLOBALS['CURRENT_USER_CAPS'] = [ 'manage_options', 'edit_others_posts' ];
        $GLOBALS['JSON_RESPONSES']    = [];
        try {
            $handlers->save_settings_section();
        } catch ( Throwable $t ) {
            // wp_send_json_* stubs throw to end the request.
        }
        $_POST = [];
        $resp  = end( $GLOBALS['JSON_RESPONSES'] );
        return is_array( $resp ) ? $resp : [];
    }

    public static function run(): void {
        $max = PressHub_AI_Settings_Storage::BRIEFING_PROMPT_MAX_CHARS;

        // 1. Sanitizer: a 7,000-character Greek prompt (14,000 bytes) is kept whole.
        $long = self::greek( 7000 );
        $kept = PressHub_AI_Settings_Storage::sanitize_briefing_prompt( $long );
        self::check( $kept === $long, 'sanitizer keeps a 7,000-character Greek prompt whole' );

        // 2. Sanitizer over the limit: cut on a character, valid UTF-8, exactly $max characters.
        $over = self::greek( $max + 10 );
        $cut  = PressHub_AI_Settings_Storage::sanitize_briefing_prompt( $over );
        self::check( mb_strlen( $cut, 'UTF-8' ) === $max, 'sanitizer cuts to the character limit' );
        self::check( mb_check_encoding( $cut, 'UTF-8' ), 'sanitizer never splits a character' );

        // 3. Every prompt option uses the sanitizer and is covered by the length check.
        PressHub_Settings_Registry::reset();
        PressHub_Settings_Registry::ensure_registered();
        $options = PressHub_AI_Settings_Storage::briefing_prompt_options();
        self::check( 10 === count( $options ), 'curator prompt and 9 podcast prompts are listed' );
        foreach ( $options as $option ) {
            $cb = PressHub_Settings_Registry::sanitizer( $option );
            self::check( is_array( $cb ) && 'sanitize_briefing_prompt' === ( $cb[1] ?? '' ), "{$option} is saved through sanitize_briefing_prompt()" );
        }

        // 4. Section save: the 2-presenter BBC prompt, longer than 10,000 bytes, is stored whole.
        $handlers = new PressHub_AI_Ajax_Handlers();
        $key      = 'presshub_ai_briefing_podcast_prompt_2_bbc_broadcasting_standards';
        $tab      = '';
        foreach ( PressHub_Settings_Sections::definitions() as $slug => $def ) {
            if ( isset( PressHub_Settings_Sections::entries( (string) $slug )[ $key ] ) ) {
                $tab = (string) $slug;
                break;
            }
        }
        self::check( '' !== $tab, 'the podcast prompt belongs to a Settings section' );
        update_option( $key, 'old' );
        $resp = self::save( $handlers, $tab, [ $key => $long ] );
        self::check( ! empty( $resp['success'] ), 'section save with a long prompt succeeds' );
        self::check( get_option( $key ) === $long, 'section save stores the long prompt whole (end marker kept)' );

        // 5. Section save over the limit: refused with a field error, nothing written.
        update_option( $key, 'old' );
        $resp = self::save( $handlers, $tab, [ $key => $over ] );
        self::check( empty( $resp['success'] ), 'section save over the limit is refused' );
        self::check( isset( $resp['data']['field_errors'][ $key ] ), 'the refusal names the prompt field' );
        self::check( 'old' === get_option( $key ), 'nothing is written when a prompt is over the limit' );

        if ( self::$failures ) {
            echo "FAIL\n";
            foreach ( self::$failures as $f ) {
                echo "  - {$f}\n";
            }
            exit( 1 );
        }
        echo "BriefingPromptLengthTest: long prompts saved whole, over-long prompts refused.\nOK\n";
    }
}

BriefingPromptLengthTest::run();
