<?php
/**
 * #557: the settings export must work in REST and WP-CLI requests, where
 * wp-admin is not loaded and add_settings_section()/add_settings_field()
 * do not exist.
 *
 * The export registers both settings pages on demand
 * (PressHub_Settings_Registry::ensure_registered()), so option registration
 * must not depend on the Settings API UI functions being loaded.
 */

// Simulate a REST/CLI request: wordpress-stubs.php leaves the Settings API UI
// functions undefined when this constant is set.
define( 'PRESSHUB_TEST_NO_SETTINGS_API', true );

require_once __DIR__ . '/wp-action-wrapper.php';
require_once __DIR__ . '/wordpress-stubs.php';
if ( ! function_exists( 'untrailingslashit' ) ) {
    function untrailingslashit( $value ) {
        return rtrim( (string) $value, '/\\' );
    }
}
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once __DIR__ . '/../presshub-ai-editor.php';
require_once __DIR__ . '/../includes/class-social-settings.php';
require_once __DIR__ . '/../includes/class-social-settings-render.php';

class SettingsExportRestCliTest {

    public static function run(): void {
        $failures = [];

        if ( function_exists( 'add_settings_section' ) || function_exists( 'add_settings_field' ) ) {
            $failures[] = 'Fixture error: the Settings API UI functions must be undefined in this test.';
        }

        $stored = [
            'presshub_ai_fetch_urls'          => '1',
            'presshub_ai_pool_max_age_hours'  => 36,
            'presshub_social_copy_mode'       => 'template',
            // A secret stays out of the export and is listed by name only.
            'presshub_ai_github_token'        => 'ghp_EXAMPLETOKEN00000000000000000091',
        ];
        $GLOBALS['OPTIONS_STORE'] = $stored;

        // 1. Direct export (the path the diagnostics settings part calls).
        PressHub_Settings_Registry::reset();
        $export = null;
        $exported_count = -1;
        try {
            $export = PressHub_Settings_Transfer::export_data();
        } catch ( \Throwable $e ) {
            $failures[] = 'Exported settings without the Settings API UI should not throw: ' . $e->getMessage();
        }
        if ( is_array( $export ) ) {
            if ( ( $export['format'] ?? '' ) !== PressHub_Settings_Transfer::FORMAT ) {
                $failures[] = 'Export format is wrong.';
            }
            foreach ( [ 'presshub_ai_fetch_urls', 'presshub_ai_pool_max_age_hours', 'presshub_social_copy_mode' ] as $key ) {
                if ( ! array_key_exists( $key, $export['options'] ?? [] ) ) {
                    $failures[] = "Export is missing stored option {$key}.";
                }
            }
            if ( array_key_exists( 'presshub_ai_github_token', $export['options'] ?? [] ) || ! in_array( 'presshub_ai_github_token', $export['secrets_left_out'] ?? [], true ) ) {
                $failures[] = 'Export must keep the GitHub token out of options and list it as left out.';
            }
            if ( count( $export['options'] ?? [] ) < 3 ) {
                $failures[] = 'Export should contain the stored non-secret options, got ' . count( $export['options'] ?? [] ) . '.';
            }
            $exported_count = count( $export['options'] ?? [] );
        }

        // Both pages registered without the Settings API UI functions.
        $registered = PressHub_Settings_Registry::registered();
        if ( ! isset( $registered['presshub_ai_fetch_urls'], $registered['presshub_social_copy_mode'] ) ) {
            $failures[] = 'Export must register both the AI and Social option sets without the Settings API UI.';
        }
        if ( false === PressHub_Settings_Registry::sanitizer( 'presshub_social_copy_mode' ) ) {
            $failures[] = 'Social options need their sanitize callbacks even without the Settings API UI.';
        }

        // 2. Diagnostics settings part returns ok (no fatal, no partial/problem).
        if ( class_exists( 'PressHub_AI_Diagnostics_Export' ) ) {
            $method = new ReflectionMethod( 'PressHub_AI_Diagnostics_Export', 'produce_settings' );
            $method->setAccessible( true );
            $items  = [];
            $add    = static function ( $item ) use ( &$items ) {
                $items[] = $item;
                return true;
            };
            $result = null;
            try {
                $result = $method->invoke( null, [], [], $add, [] );
            } catch ( \Throwable $e ) {
                $failures[] = 'Diagnostics settings part threw without the Settings API UI: ' . $e->getMessage();
            }
            if ( is_array( $result ) ) {
                if ( ( $result['status'] ?? '' ) !== 'ok' ) {
                    $failures[] = 'Diagnostics settings part status should be ok, got ' . (string) ( $result['status'] ?? '' ) . '.';
                }
                if ( ! empty( $result['problems'] ) || ! empty( $result['notes'] ) ) {
                    $failures[] = 'Diagnostics settings part should have no problems or notes.';
                }
                if ( count( $items ) !== $exported_count || count( $items ) < 3 ) {
                    $failures[] = 'Diagnostics settings part should add the exported options (' . $exported_count . '), added ' . count( $items ) . '.';
                }
                if ( ! in_array( 'presshub_ai_github_token', (array) ( $result['extra']['secrets_left_out'] ?? [] ), true ) ) {
                    $failures[] = 'Diagnostics settings part should list the token as left out.';
                }
            }
        } else {
            $failures[] = 'Diagnostics export class is unavailable.';
        }

        // 3. Admin settings registration classes can be invoked without the
        //    Settings API UI and still register every option.
        PressHub_Settings_Registry::reset();
        try {
            ( new PressHub_AI_Settings() )->register_settings();
            ( new PressHub_Social_Settings() )->register_settings();
        } catch ( \Throwable $e ) {
            $failures[] = 'Settings registration threw without the Settings API UI: ' . $e->getMessage();
        }
        $registered = PressHub_Settings_Registry::registered();
        if ( ! isset( $registered['presshub_ai_fetch_urls'], $registered['presshub_social_copy_mode'] ) ) {
            $failures[] = 'Admin settings registration should still register options without the Settings API UI.';
        }

        if ( $failures ) {
            echo "FAIL\n";
            foreach ( $failures as $f ) {
                echo "  - {$f}\n";
            }
            exit( 1 );
        }
        echo "SettingsExportRestCliTest: export and settings registration work without wp-admin Settings API.\nOK\n";
    }
}

SettingsExportRestCliTest::run();
