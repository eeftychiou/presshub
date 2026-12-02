<?php
/**
 * handle_chat_routing() after the Google Cloud media path was removed (2.95.0).
 *
 * The chat router used to send "image" prompts to Vertex AI Imagen and "report"
 * prompts to Google Cloud Text-to-Speech, gated to admins. Both routes are gone:
 * whatever the classifier answers, only chat and research are handled, for authors
 * and admins alike, and no request goes to aiplatform.googleapis.com or
 * texttospeech.googleapis.com.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
require_once __DIR__ . '/../includes/class-api-client.php';
require_once __DIR__ . '/../includes/class-ajax-handlers.php';

class ChatRoutingNoGoogleCloudTest
{
    public static function run(): void {
        $failures = [];

        $admin = [ 'edit_posts', 'manage_options', 'edit_others_posts' ];
        foreach ( [
            'image_author'    => [ 'edit_posts', 'image' ],
            'report_author'   => [ 'edit_posts', 'report' ],
            'image_admin'     => [ $admin, 'image' ],
            'report_admin'    => [ $admin, 'report' ],
            'chat_author'     => [ 'edit_posts', 'chat' ],
            'research_author' => [ 'edit_posts', 'research' ],
            'chat_admin'      => [ $admin, 'chat' ],
        ] as $key => [ $caps, $intent ] ) {
            self::reset_world();
            $GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'] = presshub_test_provider_keys( 'openai-key' );
            $GLOBALS['OPTIONS_STORE']['presshub_ai_provider'] = 'openai';
            $GLOBALS['CAPTURE_FILTER'] = function ( $existing, $req ) use ( $intent ) {
                [ $url ] = $req;
                if ( str_contains( $url, 'api.openai.com' ) ) {
                    return [
                        'response' => [ 'code' => 200 ],
                        'body'     => json_encode( [
                            'choices' => [
                                [ 'message' => [ 'content' => $intent ] ],
                            ],
                        ] ),
                    ];
                }
                return [ 'response' => [ 'code' => 200 ], 'body' => '{}' ];
            };
            $GLOBALS['NONCE_VALID'] = true;

            $GLOBALS['CURRENT_USER_CAPS'] = is_array( $caps ) ? $caps : [ $caps ];
            $_POST = [
                'prompt'  => 'some test prompt',
                'post_id' => '0',
                'nonce'   => 'valid',
            ];

            $handler = new PressHub_AI_Ajax_Handlers();
            $thrown = null;
            try {
                $handler->handle_chat_routing();
            } catch ( Throwable $e ) {
                $thrown = $e;
            }

            if ( null === $thrown || ! str_contains( $thrown->getMessage(), 'wp_send_json_success' ) ) {
                $failures[] = "{$key}: handler should reach wp_send_json_success for intent={$intent}, got: " . ( $thrown ? $thrown->getMessage() : 'no response' );
            }
            $last = end( $GLOBALS['JSON_RESPONSES'] );
            $type = is_array( $last ) ? (string) ( $last['data']['type'] ?? '' ) : '';
            $want = 'research' === $intent ? 'research' : 'chat';
            if ( $want !== $type ) {
                $failures[] = "{$key}: classifier said {$intent}, response type should be {$want}, got '{$type}'";
            }
            foreach ( (array) ( $GLOBALS['CAPTURED_REQUESTS'] ?? [] ) as $req ) {
                $url = is_array( $req ) ? (string) ( $req['url'] ?? $req[0] ?? '' ) : (string) $req;
                if ( str_contains( $url, 'aiplatform.googleapis.com' ) || str_contains( $url, 'texttospeech.googleapis.com' ) ) {
                    $failures[] = "{$key}: a request went to Google Cloud: {$url}";
                }
            }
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

    private static function reset_world(): void {
        $GLOBALS['POST_META_STORE'] = [];
        $GLOBALS['OPTIONS_STORE'] = [];
        $GLOBALS['CURRENT_USER_CAPS'] = [];
        $GLOBALS['POST_STATUSES'] = [];
        $GLOBALS['HOOK_INVOCATION_COUNT'] = 0;
        $GLOBALS['WP_UPDATE_POST_CALLS'] = 0;
        $GLOBALS['HOOK_INVOCATION_LOG'] = [];
        $GLOBALS['DO_ACTION_LOG'] = [];
        $GLOBALS['TRANSITION_HANDLERS'] = [];
        $GLOBALS['CAPTURED_REQUESTS'] = [];
        $GLOBALS['CAPTURE_FILTER'] = null;
        $GLOBALS['JSON_RESPONSES'] = [];
        $GLOBALS['WP_INSERTED_POSTS'] = [];
        $GLOBALS['WP_INSERT_POST_COUNTER'] = 100;
        $GLOBALS['SCHEDULED_EVENTS'] = [];
        $GLOBALS['NONCE_VALID'] = false;
        $_POST = [];
    }
}

ChatRoutingNoGoogleCloudTest::run();