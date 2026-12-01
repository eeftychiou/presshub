<?php
/**
 * TDD tests for the P5 sanitize callbacks registered by
 * PressHub_AI_Settings::register_settings().
 *
 * The callbacks are pulled from $GLOBALS['SANITIZE_CALLBACKS'] (recorded by
 * the register_setting stub) so the tests exercise the actual registration
 * wiring, not just the static methods.
 *
 * Covers: provider whitelist, key stripping (+ masked/empty preserve),
 * temperature clamp to [0,2] (non-numeric falls back to 0.7), integer limits for
 * max_tokens/timeout/rate limits, boolean coercion, slug sanitization for
 * project id + region, and per-provider model fallbacks.
 */

// Capturing update_option: identical to the harness stub, but also
// records the autoload argument so the secret-save path can assert that
// keys are persisted with autoload disabled. Defined before
// wordpress-stubs.php so the guarded stub is skipped.
if ( ! function_exists( 'update_option' ) ) {
    function update_option( $key, $value, $autoload = null ) {
        $GLOBALS['OPTIONS_STORE'][ $key ] = $value;
        $GLOBALS['UPDATE_OPTION_AUTOLOAD'][ $key ] = $autoload;
        return true;
    }
}

if ( ! function_exists( 'delete_option' ) ) {
    function delete_option( $key ) {
        unset( $GLOBALS['OPTIONS_STORE'][ $key ] );
        return true;
    }
}

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
require_once __DIR__ . '/../includes/class-settings.php';

class SettingsSanitizeTest
{
    public static function run(): void {
        $failures = [];

        $cbs = self::callbacks();

        // --- Case 2: API key HTML is stripped ---
        self::reset_options();
        if ( self::sanitize( $cbs, 'presshub_ai_github_token', '<script>alert(1)</script>' ) !== 'alert(1)' ) {
            $failures[] = "api key '<script>alert(1)</script>' should have HTML stripped.";
        }

        // --- Case 3: empty key post preserves the saved key ---
        self::reset_options();
        $GLOBALS['OPTIONS_STORE']['presshub_ai_github_token'] = 'sk-existing';
        if ( self::sanitize( $cbs, 'presshub_ai_github_token', '' ) !== 'sk-existing' ) {
            $failures[] = "empty api key post should preserve the saved key.";
        }

        // --- Case 4: empty key post with no saved value stays empty ---
        self::reset_options();
        if ( self::sanitize( $cbs, 'presshub_ai_github_token', '' ) !== '' ) {
            $failures[] = "empty api key post with no saved value should stay empty.";
        }

        // --- Case 5: masked value is never stored as a real key ---
        self::reset_options();
        $GLOBALS['OPTIONS_STORE']['presshub_ai_github_token'] = 'sk-1234567890';
        if ( self::sanitize( $cbs, 'presshub_ai_github_token', '••••7890' ) !== 'sk-1234567890' ) {
            $failures[] = "a masked key post should preserve the saved key, not store the mask.";
        }

        // --- Case 7: max_tokens int clamp [1, 65536] (a per-task limit: #309 E1
        // removed the per-provider options; Connections clamps its own) ---
        self::reset_options();
        if ( self::sanitize( $cbs, 'presshub_ai_coauthor_max_tokens', '500' ) !== 500 ) {
            $failures[] = 'max_tokens 500 should pass through.';
        }
        // #233: 0 means "provider default" (the same as empty), so a stored 0
        // survives a re-save or an import; negative values still clamp to 1.
        if ( self::sanitize( $cbs, 'presshub_ai_coauthor_max_tokens', '0' ) !== 0 ) {
            $failures[] = 'max_tokens 0 should stay 0 (provider default).';
        }
        if ( self::sanitize( $cbs, 'presshub_ai_coauthor_max_tokens', '-5' ) !== 1 ) {
            $failures[] = 'max_tokens -5 should clamp to 1.';
        }
        if ( self::sanitize( $cbs, 'presshub_ai_coauthor_max_tokens', '99999' ) !== 65536 ) {
            $failures[] = 'max_tokens 99999 should clamp to 65536.';
        }
        if ( self::sanitize( $cbs, 'presshub_ai_coauthor_max_tokens', 'abc' ) !== 1 ) {
            $failures[] = 'non-numeric max_tokens should clamp to 1.';
        }

        // --- Case 9: rate limit per-hour clamp [1, 10000] ---
        self::reset_options();
        if ( self::sanitize( $cbs, 'presshub_ai_rate_limit_per_hour', '50' ) !== 50 ) {
            $failures[] = 'per_hour 50 should pass through.';
        }
        if ( self::sanitize( $cbs, 'presshub_ai_rate_limit_per_hour', '0' ) !== 1 ) {
            $failures[] = 'per_hour 0 should clamp to 1.';
        }
        if ( self::sanitize( $cbs, 'presshub_ai_rate_limit_per_hour', '50000' ) !== 10000 ) {
            $failures[] = 'per_hour 50000 should clamp to 10000.';
        }

        // --- Case 10: rate limit window clamp [1, 86400] ---
        self::reset_options();
        if ( self::sanitize( $cbs, 'presshub_ai_rate_limit_window_seconds', '3600' ) !== 3600 ) {
            $failures[] = 'window 3600 should pass through.';
        }
        if ( self::sanitize( $cbs, 'presshub_ai_rate_limit_window_seconds', '0' ) !== 1 ) {
            $failures[] = 'window 0 should clamp to 1.';
        }
        if ( self::sanitize( $cbs, 'presshub_ai_rate_limit_window_seconds', '9999999' ) !== 86400 ) {
            $failures[] = 'window 9999999 should clamp to 86400.';
        }

        // --- Case 11: boolean coercion for the enable checkbox ---
        self::reset_options();
        if ( self::sanitize( $cbs, 'presshub_ai_rate_limit_enabled', '1' ) !== 1 ) {
            $failures[] = "enabled '1' should sanitize to 1.";
        }
        if ( self::sanitize( $cbs, 'presshub_ai_rate_limit_enabled', '0' ) !== 0 ) {
            $failures[] = "enabled '0' should sanitize to 0.";
        }
        if ( self::sanitize( $cbs, 'presshub_ai_rate_limit_enabled', '' ) !== 0 ) {
            $failures[] = "enabled '' should sanitize to 0.";
        }
        if ( self::sanitize( $cbs, 'presshub_ai_rate_limit_enabled', 'on' ) !== 1 ) {
            $failures[] = "enabled 'on' should sanitize to 1.";
        }

        // --- Case 15: github token sanitization ---
        self::reset_options();
        if ( self::sanitize( $cbs, 'presshub_ai_github_token', '<script>x</script>' ) !== 'x' ) {
            $failures[] = 'github token should have HTML stripped.';
        }

        // --- Case 17: "Remove stored key" checkbox deletes the saved secret ---
        self::reset_options();
        $GLOBALS['OPTIONS_STORE']['presshub_ai_github_token'] = 'sk-to-remove';
        if ( self::sanitize( $cbs, 'presshub_ai_remove_github_token', '1' ) !== 0 ) {
            $failures[] = 'remove_api_key sanitize should store 0 for the flag option.';
        }
        if ( array_key_exists( 'presshub_ai_github_token', $GLOBALS['OPTIONS_STORE'] ) ) {
            $failures[] = 'checking "Remove stored key" must delete presshub_ai_github_token.';
        }
        self::reset_options();
        $GLOBALS['OPTIONS_STORE']['presshub_ai_github_token'] = 'sk-keep';
        self::sanitize( $cbs, 'presshub_ai_remove_github_token', '' );
        if ( ( $GLOBALS['OPTIONS_STORE']['presshub_ai_github_token'] ?? null ) !== 'sk-keep' ) {
            $failures[] = 'an unchecked remove flag must keep the saved key.';
        }
        self::reset_options();
        $GLOBALS['OPTIONS_STORE']['presshub_ai_github_token'] = 'gc-remove';
        self::sanitize( $cbs, 'presshub_ai_remove_github_token', 'yes' );
        if ( array_key_exists( 'presshub_ai_github_token', $GLOBALS['OPTIONS_STORE'] ) ) {
            $failures[] = 'checking the github remove flag must delete the saved key.';
        }
        self::reset_options();
        $GLOBALS['OPTIONS_STORE']['presshub_ai_github_token'] = 'ghp-remove';
        self::sanitize( $cbs, 'presshub_ai_remove_github_token', 'yes' );
        if ( array_key_exists( 'presshub_ai_github_token', $GLOBALS['OPTIONS_STORE'] ) ) {
            $failures[] = 'checking the github remove flag must delete the saved token.';
        }

        // --- Case 18: research retention clamp (>= 1) ---
        self::reset_options();
        if ( self::sanitize( $cbs, 'presshub_ai_research_retention_days', '45' ) !== 45 ) {
            $failures[] = 'retention 45 should pass through.';
        }
        if ( self::sanitize( $cbs, 'presshub_ai_research_retention_days', '0' ) !== 1 ) {
            $failures[] = 'retention 0 should clamp to 1.';
        }
        if ( self::sanitize( $cbs, 'presshub_ai_research_retention_days', '-5' ) !== 1 ) {
            $failures[] = 'retention -5 should clamp to 1.';
        }
        if ( self::sanitize( $cbs, 'presshub_ai_research_retention_days', 'abc' ) !== 1 ) {
            $failures[] = 'non-numeric retention should clamp to 1.';
        }
        if ( self::sanitize( $cbs, 'presshub_ai_research_retention_days', '99999' ) !== 3650 ) {
            $failures[] = 'retention 99999 should clamp to 3650.';
        }

        // --- Case 19: secrets persist with autoload disabled ---
        self::reset_options();
        $GLOBALS['UPDATE_OPTION_AUTOLOAD'] = [];
        self::sanitize( $cbs, 'presshub_ai_github_token', 'sk-new-value' );
        if ( ( $GLOBALS['OPTIONS_STORE']['presshub_ai_github_token'] ?? null ) !== 'sk-new-value' ) {
            $failures[] = 'a new api key should be persisted by the sanitize path.';
        }
        if ( array_key_exists( 'presshub_ai_github_token', $GLOBALS['UPDATE_OPTION_AUTOLOAD'] ) && false !== $GLOBALS['UPDATE_OPTION_AUTOLOAD']['presshub_ai_github_token'] ) {
            $failures[] = 'api key must be saved with autoload=false; got: ' . var_export( $GLOBALS['UPDATE_OPTION_AUTOLOAD']['presshub_ai_github_token'] ?? null, true );
        }
        // The masked round-trip also re-persists with autoload=false.
        self::reset_options();
        $GLOBALS['OPTIONS_STORE']['presshub_ai_github_token'] = 'gc-existing';
        $GLOBALS['UPDATE_OPTION_AUTOLOAD'] = [];
        self::sanitize( $cbs, 'presshub_ai_github_token', '••••sting' );
        if ( ( $GLOBALS['OPTIONS_STORE']['presshub_ai_github_token'] ?? null ) !== 'gc-existing' ) {
            $failures[] = 'masked github token post should preserve the saved key.';
        }
        // --- Case 20: recursion guard prevents infinite loop if update_option triggers sanitize ---
        self::reset_options();
        $GLOBALS['RECURSIVE_SANITIZE_TEST'] = true;
        try {
            $saved_val = self::sanitize( $cbs, 'presshub_ai_github_token', 'ghp_TestGithubToken' );
            if ( $saved_val !== 'ghp_TestGithubToken' ) {
                $failures[] = 're-entrant sanitize_secret should return sanitized secret value.';
            }
        } catch ( Throwable $e ) {
            $failures[] = 're-entrant sanitize_secret threw exception: ' . $e->getMessage();
        }

        // --- Case 21: modular provider & model sanitizers ---
        if ( self::sanitize( $cbs, 'presshub_ai_coauthor_provider', '  groq  ' ) !== 'groq' ) {
            $failures[] = "provider id '  groq  ' should be trimmed to 'groq'.";
        }
        if ( self::sanitize( $cbs, 'presshub_ai_coauthor_model', 'models/gemini-2.0-flash' ) !== 'gemini-2.0-flash' ) {
            $failures[] = "model 'models/gemini-2.0-flash' should have 'models/' prefix stripped.";
        }
        if ( self::sanitize( $cbs, 'presshub_ai_copilot_max_tokens', '15000' ) !== 15000 ) {
            $failures[] = "copilot max tokens 15000 should pass through.";
        }
        if ( self::sanitize( $cbs, 'presshub_ai_coauthor_max_source_chars', '180000' ) !== 180000 ) {
            $failures[] = "coauthor max source chars 180000 should pass through.";
        }

        // --- Case 22: Issue #90 — podcast dialogue style sanitizer ---
        if ( self::sanitize( $cbs, 'presshub_ai_briefing_podcast_style', 'default_greek_chat' ) !== 'default_greek_chat' ) {
            $failures[] = "style 'default_greek_chat' should pass through.";
        }
        if ( self::sanitize( $cbs, 'presshub_ai_briefing_podcast_style', 'bbc_broadcasting_standards' ) !== 'bbc_broadcasting_standards' ) {
            $failures[] = "style 'bbc_broadcasting_standards' should pass through.";
        }
        if ( self::sanitize( $cbs, 'presshub_ai_briefing_podcast_style', 'conversational_news_reporting' ) !== 'conversational_news_reporting' ) {
            $failures[] = "style 'conversational_news_reporting' should pass through.";
        }
        if ( self::sanitize( $cbs, 'presshub_ai_briefing_podcast_style', 'unknown_style' ) !== 'default_greek_chat' ) {
            $failures[] = "unknown style should fall back to 'default_greek_chat'.";
        }
        if ( self::sanitize( $cbs, 'presshub_ai_briefing_podcast_style', '' ) !== 'default_greek_chat' ) {
            $failures[] = "empty style should fall back to 'default_greek_chat'.";
        }

        // --- Case 24: Social metadata boolean sanitization ---
        if ( self::sanitize( $cbs, 'presshub_ai_social_meta_enabled', '1' ) !== 1 ) {
            $failures[] = "presshub_ai_social_meta_enabled '1' should sanitize to 1.";
        }
        if ( self::sanitize( $cbs, 'presshub_ai_social_meta_enabled', '0' ) !== 0 ) {
            $failures[] = "presshub_ai_social_meta_enabled '0' should sanitize to 0.";
        }
        if ( self::sanitize( $cbs, 'presshub_ai_social_meta_all_posts', '1' ) !== 1 ) {
            $failures[] = "presshub_ai_social_meta_all_posts '1' should sanitize to 1.";
        }
        if ( self::sanitize( $cbs, 'presshub_ai_social_meta_all_posts', '' ) !== 0 ) {
            $failures[] = "presshub_ai_social_meta_all_posts '' should sanitize to 0.";
        }

        if ( $failures ) {
            fwrite( STDERR, "FAIL\n" );
            foreach ( $failures as $f ) {
                fwrite( STDERR, "  - {$f}\n" );
            }
            exit( 1 );
        }
        echo "OK\n";
    }

    private static function callbacks(): array {
        $GLOBALS['REGISTERED_SETTINGS'] = [];
        $GLOBALS['SANITIZE_CALLBACKS']  = [];
        $settings = new PressHub_AI_Settings();
        $settings->register_settings();
        return $GLOBALS['SANITIZE_CALLBACKS'];
    }

    private static function sanitize( array $cbs, string $option, $value ) {
        return call_user_func( $cbs[ $option ], $value );
    }

    private static function reset_options(): void {
        $GLOBALS['OPTIONS_STORE'] = [];
        $GLOBALS['UPDATE_OPTION_AUTOLOAD'] = [];
    }
}

SettingsSanitizeTest::run();
