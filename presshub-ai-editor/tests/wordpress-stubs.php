<?php
/**
 * Minimal WordPress function stubs for PressHub AI Editor unit tests.
 *
 * These shims let us load plugin classes without a full WordPress install.
 * Each function is intentionally simple — only enough surface area for the
 * behaviour under test.
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', sys_get_temp_dir() . '/presshub-test/' );
}

// Materialise empty stubs at ABSPATH/wp-admin/includes/ so the plugin's
// require_once calls don't fatal. This must happen here (not just once on
// a dev machine) because CI runners start with an empty temp dir.
if ( ! is_dir( ABSPATH . 'wp-admin/includes' ) ) {
    mkdir( ABSPATH . 'wp-admin/includes', 0777, true );
}
foreach ( [ 'image.php', 'file.php', 'media.php' ] as $stub_file ) {
    $stub_path = ABSPATH . 'wp-admin/includes/' . $stub_file;
    if ( ! file_exists( $stub_path ) ) {
        file_put_contents( $stub_path, '' );
    }
}

if ( ! defined( 'HOOK_INVOCATION_COUNT' ) ) {
    // Tracks how many times transition_post_status handlers fire.
    $GLOBALS['HOOK_INVOCATION_COUNT'] = 0;
    $GLOBALS['HOOK_INVOCATION_LOG'] = [];
    $GLOBALS['WP_UPDATE_POST_CALLS'] = 0;
    // Storage for the current "active" transition.
    $GLOBALS['CURRENT_TRANSITION'] = null;
}



if ( ! function_exists( 'checked' ) ) {
    function checked( $checked, $current = true, $echo = true ) {
        $result = ( (string) $checked === (string) $current ) ? " checked='checked'" : '';
        if ( $echo ) {
            echo $result;
        }
        return $result;
    }
}

if ( ! function_exists( 'selected' ) ) {
    function selected( $selected, $current = true, $echo = true ) {
        $result = ( (string) $selected === (string) $current ) ? " selected='selected'" : '';
        if ( $echo ) {
            echo $result;
        }
        return $result;
    }
}

if ( ! function_exists( 'is_email' ) ) {
    function is_email( $email ) {
        return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
    }
}

if ( ! function_exists( 'sanitize_email' ) ) {
    function sanitize_email( $email ) {
        return filter_var( $email, FILTER_SANITIZE_EMAIL );
    }
}

if ( ! function_exists( 'get_post_meta' ) ) {
    function get_post_meta( $post_id, $key, $single = false ) {
        $store = $GLOBALS['POST_META_STORE'] ?? [];
        return $store[ $post_id ][ $key ] ?? ( $single ? '' : [] );
    }
}

if ( ! function_exists( 'update_post_meta' ) ) {
    function update_post_meta( $post_id, $key, $value ) {
        // As WordPress: the value is unslashed before it is stored.
        $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] = function_exists( 'wp_unslash' ) ? wp_unslash( $value ) : $value;
        return true;
    }
}


if ( ! function_exists( 'delete_post_meta_by_key' ) ) {
    function delete_post_meta_by_key( $meta_key ) {
        foreach ( (array) ( $GLOBALS['POST_META_STORE'] ?? [] ) as $post_id => $meta ) {
            if ( is_array( $meta ) ) {
                unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $meta_key ] );
            }
        }
        return true;
    }
}

if ( ! function_exists( 'get_users' ) ) {
    function get_users( $args = [] ) {
        $users = (array) ( $GLOBALS['MOCK_USERS'] ?? [] );
        $out   = [];
        $roles = is_array( $args['role__in'] ?? null ) ? $args['role__in'] : [];
        foreach ( $users as $u ) {
            if ( empty( $u->ID ) ) {
                continue;
            }
            if ( $roles ) {
                $has = isset( $u->roles ) && is_array( $u->roles ) ? $u->roles : [];
                if ( ! array_intersect( $has, $roles ) ) {
                    continue;
                }
            }
            $out[] = $u;
        }
        return $out;
    }
}
if ( ! function_exists( 'get_userdata' ) ) {
    function get_userdata( $user_id ) {
        return $GLOBALS['MOCK_USERS'][ (int) $user_id ] ?? null;
    }
}

if ( ! function_exists( 'get_user_by' ) ) {
    function get_user_by( $field, $value ) {
        foreach ( (array) ( $GLOBALS['MOCK_USERS'] ?? [] ) as $u ) {
            if ( 'email' === $field && strtolower( (string) ( $u->user_email ?? '' ) ) === strtolower( trim( (string) $value ) ) ) {
                return $u;
            }
            if ( 'id' === $field && (int) ( $u->ID ?? 0 ) === (int) $value ) {
                return $u;
            }
            if ( 'login' === $field && (string) ( $u->user_login ?? '' ) === (string) $value ) {
                return $u;
            }
        }
        return false;
    }
}

if ( ! function_exists( 'admin_url' ) ) {
    function admin_url( $path = '' ) {
        return 'https://example.com/wp-admin/' . ltrim( $path, '/' );
    }
}

if ( ! function_exists( 'wp_mail' ) ) {
    function wp_mail( $to, $subject, $message, $headers = '', $attachments = [] ) {
        if ( isset( $GLOBALS['MOCK_WP_MAIL_CB'] ) && is_callable( $GLOBALS['MOCK_WP_MAIL_CB'] ) ) {
            return call_user_func( $GLOBALS['MOCK_WP_MAIL_CB'], $to, $subject, $message, $headers, $attachments );
        }
        $GLOBALS['SENT_EMAILS'][] = compact( 'to', 'subject', 'message', 'headers', 'attachments' );
        return true;
    }
}

if ( ! function_exists( 'get_option' ) ) {
    function get_option( $key, $default = false ) {
        $opts = $GLOBALS['OPTIONS_STORE'] ?? [];
        $value = array_key_exists( $key, $opts ) ? $opts[ $key ] : $default;
        if ( function_exists( 'apply_filters' ) ) {
            $value = apply_filters( 'pre_option_' . $key, $value, $key );
        }
        return $value;
    }
}

if ( ! function_exists( 'update_option' ) ) {
    /**
     * Stubbed update_option. Stores the value and records every call
     * (including the autoload argument) in UPDATE_OPTION_CALLS so tests
     * can assert autoload flags (P-1: preset options must not autoload).
     */
    function update_option( $key, $value, $autoload = null ) {
        $old_value = $GLOBALS['OPTIONS_STORE'][ $key ] ?? false;
        if ( ! empty( $GLOBALS['UPDATE_OPTION_FAIL_KEYS'] ) && in_array( $key, (array) $GLOBALS['UPDATE_OPTION_FAIL_KEYS'], true ) ) {
            return false;
        }
        // As in WordPress: "pre_update_option_{$key}" can change or refuse the new value.
        if ( function_exists( 'apply_filters' ) ) {
            $value = apply_filters( 'pre_update_option_' . $key, $value, $old_value, $key );
        }
        $GLOBALS['OPTIONS_STORE'][ $key ] = $value;
        $GLOBALS['UPDATE_OPTION_CALLS'][] = [ $key, $value, $autoload ];
        if ( function_exists( 'do_action' ) ) {
            do_action( 'update_option_' . $key, $old_value, $value, $key );
            do_action( 'update_option', $key, $old_value, $value );
        }
        return true;
    }
}

if ( ! function_exists( 'delete_option' ) ) {
    function delete_option( $key ) {
        $existed = array_key_exists( $key, $GLOBALS['OPTIONS_STORE'] ?? [] );
        unset( $GLOBALS['OPTIONS_STORE'][ $key ] );
        // As in WordPress, "delete_option_{$key}" fires only when the option existed.
        if ( $existed && function_exists( 'do_action' ) ) {
            do_action( 'delete_option_' . $key, $key );
        }
        return true;
    }
}

if ( ! function_exists( 'current_user_can' ) ) {
    function current_user_can( $capability ) {
        $caps = $GLOBALS['CURRENT_USER_CAPS'] ?? [];
        return in_array( $capability, $caps, true );
    }
}

if ( ! function_exists( 'wp_update_post' ) ) {
    /**
     * Stubbed wp_update_post. Records every call and triggers
     * transition_post_status again — exactly the recursion the bug describes.
     */
    function wp_update_post( $postarr, $wp_error = false ) {
        // Bail if we've exceeded the recursion safety cap.
        if ( ( $GLOBALS['RECURSION_MAX_CALLS'] ?? 0 ) > 0 &&
             ( $GLOBALS['WP_UPDATE_POST_CALLS'] ?? 0 ) >= $GLOBALS['RECURSION_MAX_CALLS'] ) {
            throw new RuntimeException( 'wp_update_post recursion safety cap reached' );
        }

        $post_id = $postarr['ID'] ?? 0;
        $new_status = $postarr['post_status'] ?? 'publish';
        $old_status = $GLOBALS['POST_STATUSES'][ $post_id ] ?? 'draft';
        $GLOBALS['POST_STATUSES'][ $post_id ] = $new_status;
        $GLOBALS['POSTS_STORE'][ $post_id ] = array_merge( $GLOBALS['POSTS_STORE'][ $post_id ] ?? [], $postarr );
        $GLOBALS['WP_UPDATE_POST_CALLS']++;
        $GLOBALS['HOOK_INVOCATION_LOG'][] = [
            'post_id' => $post_id,
            'old' => $old_status,
            'new' => $new_status,
        ];

        // Recreate the transition_post_status re-fire so tests can observe
        // the recursion hazard. The re-fired post carries the same
        // post_type as the original (from POST_TYPES, defaulting to 'post')
        // — real WP always passes a full WP_Post here, and the workflow's
        // post_type guard (Antigravity C-5) must not mask recursion bugs.
        $re_fired_post = (object) [
            'ID'        => $post_id,
            'post_type' => $GLOBALS['POST_TYPES'][ $post_id ] ?? 'post',
        ];
        if ( ! empty( $GLOBALS['RECURSION_TEST_MODE'] ) ) {
            do_action( 'transition_post_status', 'publish', $new_status, $re_fired_post );
        } else {
            do_action( 'transition_post_status', $new_status, $old_status, $re_fired_post );
        }
        return $post_id;
    }
}

if ( ! function_exists( 'add_action' ) ) {
    function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
        $GLOBALS['ACTIONS'][ $hook ][] = $callback;
        if ( 'transition_post_status' === $hook ) {
            $GLOBALS['TRANSITION_HANDLERS'][] = $callback;
        }
    }
}

if ( ! function_exists( 'do_action' ) ) {
    function do_action( $hook, ...$args ) {
        $GLOBALS['DO_ACTION_LOG'][] = [ 'hook' => $hook, 'args' => $args ];
        if ( 'transition_post_status' === $hook && isset( $GLOBALS['TRANSITION_HANDLERS'] ) ) {
            foreach ( $GLOBALS['TRANSITION_HANDLERS'] as $cb ) {
                $GLOBALS['HOOK_INVOCATION_COUNT']++;
                call_user_func_array( $cb, $args );
            }
        } elseif ( isset( $GLOBALS['ACTIONS'][ $hook ] ) ) {
            foreach ( $GLOBALS['ACTIONS'][ $hook ] as $cb ) {
                call_user_func_array( $cb, $args );
            }
        }
    }
}



if ( ! function_exists( 'wp_remote_post' ) ) {
    /**
     * Stubbed wp_remote_post. Records every call and consults an optional
     * capture filter set by tests; otherwise returns a fake success that
     * the API client will treat as 'no predictions' and fall back to mock.
     */
    function wp_remote_post( $url, $args = [] ) {
        $GLOBALS['CAPTURED_REQUESTS'][] = [ $url, $args ];
        if ( isset( $GLOBALS['CAPTURE_FILTER'] ) ) {
            $captured = call_user_func( $GLOBALS['CAPTURE_FILTER'], null, [ $url, $args ] );
            if ( $captured !== null ) return $captured;
        }
        return [
            'response' => [ 'code' => 200 ],
            'body'     => '{"predictions":[]}',
        ];
    }
}

if ( ! function_exists( 'wp_remote_get' ) ) {
    function wp_remote_get( $url, $args = [] ) {
        $GLOBALS['CAPTURED_GETS'][] = [ $url, $args ];
        if ( isset( $GLOBALS['GET_RESPONSE_FILTER'] ) ) {
            $r = call_user_func( $GLOBALS['GET_RESPONSE_FILTER'], $url, $args );
            if ( $r !== null ) {
                return $r;
            }
        }
        return new WP_Error( 'no_network', 'stub: network disabled in tests' );
    }
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
    function wp_remote_retrieve_response_code( $response ) {
        if ( is_array( $response ) ) {
            return (int) ( $response['response']['code'] ?? 0 );
        }
        return 0;
    }
}

if ( ! function_exists( 'trailingslashit' ) ) {
    function trailingslashit( $path ) {
        return rtrim( (string) $path, '/\\' ) . '/';
    }
}

if ( ! function_exists( 'wp_upload_dir' ) ) {
    function wp_upload_dir() {
        $basedir = $GLOBALS['UPLOAD_DIR'] ?? sys_get_temp_dir() . '/presshub-uploads';
        return [ 'basedir' => $basedir, 'baseurl' => 'http://example.test/wp-content/uploads', 'path' => $basedir, 'url' => 'http://example.test/wp-content/uploads' ];
    }
}

if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( $data, $options = 0, $depth = 512 ) {
        return json_encode( $data, $options, $depth );
    }
}

if ( ! function_exists( 'wp_mkdir_p' ) ) {
    function wp_mkdir_p( $target ) {
        if ( is_dir( $target ) ) return true;
        return @mkdir( $target, 0777, true );
    }
}

if ( ! function_exists( 'esc_url_raw' ) ) {
    function esc_url_raw( $url ) {
        return filter_var( $url, FILTER_SANITIZE_URL ) ?: (string) $url;
    }
}

if ( ! function_exists( 'esc_url' ) ) {
    function esc_url( $url ) {
        return htmlspecialchars( (string) esc_url_raw( $url ), ENT_QUOTES, 'UTF-8' );
    }
}

if ( ! function_exists( 'sanitize_html_class' ) ) {
    function sanitize_html_class( $class, $fallback = '' ) {
        $sanitized = preg_replace( '|%[a-fA-F0-9][a-fA-F0-9]|', '', (string) $class );
        $sanitized = preg_replace( '/[^A-Za-z0-9_-]/', '', $sanitized );
        return '' === $sanitized ? $fallback : $sanitized;
    }
}

if ( ! function_exists( 'number_format_i18n' ) ) {
    function number_format_i18n( $number, $decimals = 0 ) {
        return number_format( (float) $number, (int) $decimals );
    }
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
    function wp_remote_retrieve_body( $response ) {
        if ( is_array( $response ) ) return $response['body'] ?? '';
        return '';
    }
}

if ( ! function_exists( 'register_setting' ) ) {
    function register_setting( $option_group, $option_name, $args = [] ) {
        $GLOBALS['REGISTERED_SETTINGS'][] = $option_name;
        if ( is_array( $args ) && ! empty( $args['sanitize_callback'] ) ) {
            $GLOBALS['SANITIZE_CALLBACKS'][ $option_name ] = $args['sanitize_callback'];
        }
    }
}

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        public $code;
        public $message;
        public $data;
        public function __construct( $code = '', $message = '', $data = '' ) {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
        public function get_error_data( $code = '' ) { return '' === $this->data ? null : $this->data; }
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $thing ) {
        return $thing instanceof WP_Error;
    }
}

if ( ! function_exists( 'get_temp_dir' ) ) {
    function get_temp_dir() {
        return sys_get_temp_dir() . '/';
    }
}

if ( ! function_exists( 'media_handle_sideload' ) ) {
    /**
     * Stubbed media_handle_sideload(). Returns a configurable fake media id,
     * or a WP_Error when SIDELOAD_FAIL is set. Captures the file_array so
     * tests can assert filename propagation through the sideload_media helper.
     */
    function media_handle_sideload( $file_array, $post_id = 0, $title = null, $post_data = [] ) {
        if ( isset( $GLOBALS['SIDELOAD_CAPTURE'] ) ) {
            $GLOBALS['SIDELOAD_CAPTURE'][] = $file_array;
        }
        if ( ! empty( $GLOBALS['SIDELOAD_LAST_POST_ID_OVERRIDE'] ) ) {
            $GLOBALS['SIDELOAD_LAST_POST_ID'] = $post_id;
        }
        if ( ! empty( $GLOBALS['SIDELOAD_LAST_TITLE_OVERRIDE'] ) ) {
            $GLOBALS['SIDELOAD_LAST_TITLE'] = $title;
        }
        if ( ! empty( $GLOBALS['SIDELOAD_FAIL'] ) ) {
            return new WP_Error( $GLOBALS['SIDELOAD_FAIL']['code'], $GLOBALS['SIDELOAD_FAIL']['msg'] );
        }
        $id = $GLOBALS['SIDELOAD_RETURN_ID'] ?? null;
        if ( $id ) {
            return $id;
        }
        return $GLOBALS['SIDELOAD_FIXED_ID'] ?? 1;
    }
}

if ( ! function_exists( 'wp_get_attachment_url' ) ) {
    function wp_get_attachment_url( $id ) {
        return 'http://example.test/?attachment_id=' . $id;
    }
}

if ( ! function_exists( 'wp_handle_upload' ) ) {
    /**
     * Stubbed wp_handle_upload. Counts every invocation (HANDLE_UPLOAD_CALLS)
     * so tests can assert that uploads never happen after a rate-limit
     * rejection or validation failure. Tests may install a canned success
     * via HANDLE_UPLOAD_RESULT.
     */
    function wp_handle_upload( &$file, $overrides = false, $time = null ) {
        $GLOBALS['HANDLE_UPLOAD_CALLS'] = ( $GLOBALS['HANDLE_UPLOAD_CALLS'] ?? 0 ) + 1;
        if ( isset( $GLOBALS['HANDLE_UPLOAD_RESULT'] ) ) {
            return $GLOBALS['HANDLE_UPLOAD_RESULT'];
        }
        return [ 'error' => 'wp_handle_upload not stubbed' ];
    }
}

if ( ! function_exists( 'wp_check_filetype_and_ext' ) ) {
    /**
     * Stubbed wp_check_filetype_and_ext. Derives the extension from the
     * filename — the real function consults the WP mime whitelist, which
     * is exactly the behaviour the upload-validation tests need.
     */
    function wp_check_filetype_and_ext( $file, $filename, $mimes = null ) {
        $ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
        return [
            'ext'             => $ext,
            'type'            => 'application/octet-stream',
            'proper_filename' => false,
        ];
    }
}

if ( ! function_exists( 'get_post' ) ) {
    /**
     * Stubbed get_post. Backed by a simple map ($GLOBALS['POSTS_STORE'],
     * keyed by post ID, values are arrays) so tests can plant posts with
     * a given status and observe status-guard behaviour.
     */
    function get_post( $post = null, $output = null, $filter = 'raw' ) {
        $store = $GLOBALS['POSTS_STORE'] ?? [];
        $id    = is_object( $post ) ? (int) $post->ID : (int) $post;
        if ( ! isset( $store[ $id ] ) ) {
            return null;
        }
        return (object) $store[ $id ];
    }
}

// In the stubbed environment, real wp-admin includes don't exist. We
// materialise empty stubs at ABSPATH/wp-admin/includes/ so the plugin's
// require_once calls don't fatal. See TestBootstrap.

if ( ! function_exists( 'check_ajax_referer' ) ) {
    /**
     * Stubbed check_ajax_referer. By default the nonce is valid; tests can
     * flip NONCE_VALID to false to exercise the permission failure path.
     */
    function check_ajax_referer( $action = -1, $query_arg = false, $die = true ) {
        if ( empty( $GLOBALS['NONCE_VALID'] ) ) {
            if ( $die ) {
                throw new RuntimeException( 'check_ajax_referer failed' );
            }
            return false;
        }
        return true;
    }
}

if ( ! function_exists( 'check_admin_referer' ) ) {
    function check_admin_referer( $action = -1, $query_arg = '_wpnonce' ) {
        if ( empty( $GLOBALS['NONCE_VALID'] ) ) {
            throw new RuntimeException( 'check_admin_referer failed' );
        }
        return true;
    }
}

if ( ! function_exists( 'wp_send_json_error' ) ) {
    function wp_send_json_error( $data = null, $status_code = null, $options = 0 ) {
        $GLOBALS['JSON_RESPONSES'][] = [ 'success' => false, 'data' => $data, 'status' => $status_code ];
        // Mirror WP's behavior: wp_send_json_error calls wp_die() internally.
        throw new RuntimeException( 'wp_send_json_error: ' . ( is_string( $data ) ? $data : wp_json_encode( $data ) ) );
    }
}

if ( ! function_exists( 'wp_send_json_success' ) ) {
    function wp_send_json_success( $data = null, $status_code = null, $options = 0 ) {
        $GLOBALS['JSON_RESPONSES'][] = [ 'success' => true, 'data' => $data ];
        throw new RuntimeException( 'wp_send_json_success' );
    }
}

if ( ! function_exists( 'wp_insert_post' ) ) {
    function wp_insert_post( $postarr, $wp_error = false ) {
        $id = $GLOBALS['WP_INSERT_POST_COUNTER'] = ( $GLOBALS['WP_INSERT_POST_COUNTER'] ?? 100 ) + 1;
        $GLOBALS['WP_INSERTED_POSTS'][] = $postarr;
        $GLOBALS['POSTS_STORE'][ $id ] = array_merge( [ 'ID' => $id ], $postarr );
        if ( ! empty( $postarr['meta_input'] ) && is_array( $postarr['meta_input'] ) ) {
            foreach ( $postarr['meta_input'] as $k => $v ) {
                $GLOBALS['POST_META_STORE'][ $id ][ $k ] = function_exists( 'wp_unslash' ) ? wp_unslash( $v ) : $v;
            }
        }
        return $id;
    }
}

if ( ! function_exists( 'wp_schedule_single_event' ) ) {
    function wp_schedule_single_event( $timestamp, $hook, $args = [] ) {
        if ( ! empty( $GLOBALS['SCHEDULE_SINGLE_EVENT_FAIL'] ) ) {
            return false;
        }
        $GLOBALS['SCHEDULED_EVENTS'][] = [ 'time' => $timestamp, 'hook' => $hook, 'args' => $args ];
        return true;
    }
}

if ( ! function_exists( 'wp_unschedule_event' ) ) {
    function wp_unschedule_event( $timestamp, $hook, $args = [] ) {
        $GLOBALS['UNSCHEDULED_EVENTS'][] = [ 'time' => $timestamp, 'hook' => $hook, 'args' => $args ];
        if ( isset( $GLOBALS['NEXT_SCHEDULED'][ $hook ] ) ) {
            unset( $GLOBALS['NEXT_SCHEDULED'][ $hook ] );
        }
        if ( isset( $GLOBALS['RECURRING_EVENTS'] ) ) {
            $GLOBALS['RECURRING_EVENTS'] = array_values( array_filter(
                $GLOBALS['RECURRING_EVENTS'],
                function ( $e ) use ( $hook ) {
                    return ( $e['hook'] ?? '' ) !== $hook;
                }
            ) );
        }
        $GLOBALS['SCHEDULED_EVENTS'] = array_values( array_filter(
            (array) ( $GLOBALS['SCHEDULED_EVENTS'] ?? [] ),
            function ( $e ) use ( $timestamp, $hook, $args ) {
                return ! ( (int) ( $e['time'] ?? 0 ) === (int) $timestamp && ( $e['hook'] ?? '' ) === $hook && ( $e['args'] ?? [] ) === $args );
            }
        ) );
        return true;
    }
}

if ( ! function_exists( 'wp_html_excerpt' ) ) {
    function wp_html_excerpt( $str, $length, $more = '&hellip;' ) {
        $str = wp_strip_all_tags( $str );
        if ( strlen( $str ) > $length ) {
            $str = substr( $str, 0, $length ) . $more;
        }
        return $str;
    }
}

if ( ! function_exists( 'get_the_excerpt' ) ) {
    function get_the_excerpt( $post = null ) {
        $post = function_exists( 'get_post' ) ? get_post( $post ) : null;
        $excerpt = $post ? ( $post->post_excerpt ?? '' ) : '';
        return function_exists( 'apply_filters' ) ? apply_filters( 'get_the_excerpt', $excerpt, $post ) : $excerpt;
    }
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
    function wp_strip_all_tags( $string, $remove_breaks = false ) {
        return strip_tags( $string );
    }
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
    function sanitize_textarea_field( $str ) {
        return trim( $str );
    }
}

if ( ! function_exists( 'sanitize_title' ) ) {
    function sanitize_title( $title ) {
        $title = strtolower( trim( (string) $title ) );
        $title = preg_replace( '/[^a-z0-9_\-\s]/', '', $title );
        return preg_replace( '/[\s_]+/', '-', $title );
    }
}

if ( ! function_exists( 'wp_timezone' ) ) {
    function wp_timezone() {
        $name = get_option( 'timezone_string', '' );
        if ( is_string( $name ) && '' !== trim( $name ) ) {
            try {
                return new DateTimeZone( trim( $name ) );
            } catch ( Exception $e ) {
                // Fall back to the offset below, as WordPress does.
            }
        }
        $offset = (float) get_option( 'gmt_offset', 0 );
        $secs   = (int) round( $offset * 3600 );
        if ( 0 === $secs ) {
            return new DateTimeZone( 'UTC' );
        }
        return new DateTimeZone( sprintf( '%s%02d:%02d', $secs < 0 ? '-' : '+', intdiv( abs( $secs ), 3600 ), intdiv( abs( $secs ) % 3600, 60 ) ) );
    }
}

if ( ! function_exists( 'get_current_user_id' ) ) {
    function get_current_user_id() {
        return (int) ( $GLOBALS['CURRENT_USER_ID'] ?? 0 );
    }
}

if ( ! function_exists( 'get_transient' ) ) {
    /**
     * Stubbed get_transient. Reads from a process-local store. Returns the
     * stored value, or false when missing/expired. Supports a controllable
     * clock via TIME_NOW for deterministic window-expiry tests.
     */
    function get_transient( $key ) {
        $store = $GLOBALS['TRANSIENT_STORE'] ?? [];
        if ( ! array_key_exists( $key, $store ) ) {
            return false;
        }
        $entry = $store[ $key ];
        $expires_at = $entry['expires_at'] ?? 0;
        $now = $GLOBALS['TIME_NOW'] ?? time();
        if ( $expires_at > 0 && $expires_at <= $now ) {
            unset( $GLOBALS['TRANSIENT_STORE'][ $key ] );
            return false;
        }
        return $entry['value'];
    }
}

if ( ! function_exists( 'set_transient' ) ) {
    /**
     * Stubbed set_transient. Stores value + computed expiry in the same
     * process-local store. Expiry is computed from TIME_NOW when supplied
     * (tests), otherwise real time() (production).
     */
    function set_transient( $key, $value, $expiration = 0 ) {
        $now = $GLOBALS['TIME_NOW'] ?? time();
        $GLOBALS['TRANSIENT_STORE'][ $key ] = [
            'value'      => $value,
            'expires_at' => $expiration > 0 ? $now + $expiration : 0,
        ];
        return true;
    }
}

if ( ! function_exists( 'delete_transient' ) ) {
    function delete_transient( $key ) {
        unset( $GLOBALS['TRANSIENT_STORE'][ $key ] );
        return true;
    }
}

if ( ! function_exists( 'wp_kses_post' ) ) {
    /**
     * Stubbed wp_kses_post. Without a real WP install we just strip tags —
     * the existing tests don't actually validate the HTML round-trip.
     */
    function wp_kses_post( $data ) {
        return is_string( $data ) ? trim( $data ) : $data;
    }
}

if ( ! function_exists( '__' ) ) {
    /**
     * Stubbed translation function. Without WP's l10n stack we just pass
     * the string through; the rate limiter's error messages are still
     * meaningful English for end users.
     */
    function __( $text, $domain = null ) {
        return $text;
    }
}

if ( ! function_exists( '_n' ) ) {
    function _n( $single, $plural, $number, $domain = null ) {
        return 1 === (int) $number ? $single : $plural;
    }
}

if ( ! function_exists( 'wp_generate_password' ) ) {
    function wp_generate_password( $length = 12, $special_chars = true, $extra_special_chars = false ) {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $out   = '';
        for ( $i = 0; $i < $length; $i++ ) {
            $out .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
        }
        return $out;
    }
}

if ( ! function_exists( 'date_i18n' ) ) {
    function date_i18n( $format, $timestamp_with_offset = false, $gmt = false ) {
        $timestamp = ( false === $timestamp_with_offset ) ? time() : $timestamp_with_offset;
        return date( $format, $timestamp );
    }
}

// i18n sweep (2026-08-16): esc_*__ mirror __() in the stub environment
// so tests can render translated output without a full WP l10n stack.
// In real WP these are the standard esc_html__ / esc_attr__ helpers.
if ( ! function_exists( 'esc_html__' ) ) {
    function esc_html__( $text, $domain = null ) {
        return htmlspecialchars( (string) __( $text, $domain ), ENT_QUOTES, 'UTF-8' );
    }
}

if ( ! function_exists( 'esc_html_e' ) ) {
    function esc_html_e( $text, $domain = null ) {
        echo htmlspecialchars( (string) __( $text, $domain ), ENT_QUOTES, 'UTF-8' );
    }
}

if ( ! function_exists( 'esc_attr__' ) ) {
    function esc_attr__( $text, $domain = null ) {
        return htmlspecialchars( (string) __( $text, $domain ), ENT_QUOTES, 'UTF-8' );
    }
}

if ( ! function_exists( 'esc_attr_e' ) ) {
    function esc_attr_e( $text, $domain = null ) {
        echo htmlspecialchars( (string) __( $text, $domain ), ENT_QUOTES, 'UTF-8' );
    }
}

if ( ! function_exists( 'esc_html_x' ) ) {
    function esc_html_x( $text, $context, $domain = null ) {
        return htmlspecialchars( (string) __( $text, $domain ), ENT_QUOTES, 'UTF-8' );
    }
}

// --- Stubs for the admin presets page (org defaults, 2026-08-15 §9 Q3) ---

if ( ! function_exists( 'esc_html' ) ) {
    function esc_html( $text ) {
        return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
    }
}

if ( ! function_exists( 'wp_kses' ) ) {
    function wp_kses( $content, $allowed_html = [] ) {
        $tags = '<' . implode( '><', array_keys( (array) $allowed_html ) ) . '>';
        return strip_tags( (string) $content, '<>' === $tags ? '' : $tags );
    }
}

if ( ! function_exists( 'absint' ) ) {
    function absint( $maybeint ) {
        return abs( (int) $maybeint );
    }
}

if ( ! function_exists( 'esc_attr' ) ) {
    function esc_attr( $text ) {
        return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
    }
}

if ( ! function_exists( 'esc_textarea' ) ) {
    function esc_textarea( $text ) {
        return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
    }
}

if ( ! function_exists( 'get_terms' ) ) {
    /**
     * Stubbed get_terms. Returns the process-local TERMS_STORE array of
     * term objects (term_id / name / slug), or [] by default so admin
     * page renders degrade gracefully in tests. Real WP returns
     * WP_Term[] or a WP_Error on failure — callers must handle both.
     */
    function get_terms( $args = [], $deprecated = '' ) {
        $store = $GLOBALS['TERMS_STORE'] ?? [];
        if ( ! is_array( $store ) ) {
            return [];
        }
        return $store;
    }
}

// --- Stubs for research cleanup + prompt filters ---

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
    define( 'DAY_IN_SECONDS', 86400 );
}

if ( ! function_exists( 'add_filter' ) ) {
    function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
        $GLOBALS['FILTERS'][ $tag ][] = [ 'callback' => $callback, 'priority' => $priority, 'accepted_args' => $accepted_args ];
        return true;
    }
}

if ( ! function_exists( 'remove_filter' ) ) {
    function remove_filter( $tag, $callback, $priority = 10 ) {
        unset( $GLOBALS['FILTERS'][ $tag ] );
        return true;
    }
}

if ( ! function_exists( 'remove_all_filters' ) ) {
    function remove_all_filters( $tag ) {
        unset( $GLOBALS['FILTERS'][ $tag ] );
        return true;
    }
}

if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( $tag, $value, ...$args ) {
        foreach ( ( $GLOBALS['FILTERS'][ $tag ] ?? [] ) as $entry ) {
            $value = call_user_func_array( $entry['callback'], array_merge( [ $value ], $args ) );
        }
        return $value;
    }
}

if ( ! function_exists( '__return_true' ) ) {
    function __return_true() { return true; }
}

if ( ! function_exists( '__return_false' ) ) {
    function __return_false() { return false; }
}

if ( ! function_exists( 'get_posts' ) ) {
    function get_posts( $args = [] ) {
        return $GLOBALS['GET_POSTS_RESULT'] ?? [];
    }
}

if ( ! function_exists( 'wp_delete_post' ) ) {
    function wp_delete_post( $post_id, $force = false ) {
        $GLOBALS['DELETED_POSTS'][] = [ 'id' => $post_id, 'force' => $force ];
        return true;
    }
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
    function wp_next_scheduled( $hook, $args = [] ) {
        return $GLOBALS['NEXT_SCHEDULED'][ $hook ] ?? false;
    }
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
    function wp_schedule_event( $timestamp, $recurrence, $hook, $args = [] ) {
        $GLOBALS['RECURRING_EVENTS'][] = [ 'time' => $timestamp, 'recurrence' => $recurrence, 'hook' => $hook, 'args' => $args ];
        return true;
    }
}

// --- Stubs for presets feature (user meta) + settings overhaul (Settings API) ---

if ( ! function_exists( 'get_user_meta' ) ) {
    function get_user_meta( $user_id, $key, $single = false ) {
        $store = $GLOBALS['USER_META_STORE'] ?? [];
        $val = $store[ $user_id ][ $key ] ?? ( $single ? '' : [] );
        return $val;
    }
}

if ( ! function_exists( 'update_user_meta' ) ) {
    function update_user_meta( $user_id, $key, $value ) {
        $GLOBALS['USER_META_STORE'][ $user_id ][ $key ] = $value;
        return true;
    }
}

if ( ! function_exists( 'delete_user_meta' ) ) {
    function delete_user_meta( $user_id, $key, $value = '' ) {
        unset( $GLOBALS['USER_META_STORE'][ $user_id ][ $key ] );
        return true;
    }
}

if ( ! function_exists( 'wp_get_current_user' ) ) {
    function wp_get_current_user() {
        $id = (int) ( $GLOBALS['CURRENT_USER_ID'] ?? 0 );
        return (object) [ 'ID' => $id, 'roles' => $GLOBALS['CURRENT_USER_ROLES'] ?? [] ];
    }
}

if ( ! function_exists( 'admin_url' ) ) {
    function admin_url( $path = '' ) {
        return 'http://example.test/wp-admin/' . ltrim( $path, '/' );
    }
}

if ( ! function_exists( 'add_query_arg' ) ) {
    function add_query_arg( ...$args ) {
        if ( is_array( $args[0] ) ) {
            $qs  = $args[0];
            $url = $args[1] ?? '';
        } elseif ( count( $args ) >= 3 ) {
            $qs  = [ $args[0] => $args[1] ];
            $url = $args[2];
        } elseif ( count( $args ) === 2 ) {
            $qs  = [ $args[0] => $args[1] ];
            $url = '';
        } else {
            return '';
        }
        $parts    = explode( '?', $url, 2 );
        $base     = $parts[0];
        $existing = [];
        if ( isset( $parts[1] ) ) {
            parse_str( $parts[1], $existing );
        }
        $combined = array_merge( $existing, $qs );
        return $base . ( ! empty( $combined ) ? '?' . http_build_query( $combined ) : '' );
    }
}

if ( ! function_exists( 'wp_slash' ) ) {
    function wp_slash( $value ) {
        // As WordPress: strings, and every string inside arrays.
        if ( is_array( $value ) ) {
            return array_map( 'wp_slash', $value );
        }
        return is_string( $value ) ? addslashes( $value ) : $value;
    }
}

if ( ! function_exists( 'wp_unslash' ) ) {
    function wp_unslash( $value ) {
        // As WordPress (stripslashes_deep): strings, and every string inside arrays.
        if ( is_array( $value ) ) {
            return array_map( 'wp_unslash', $value );
        }
        return is_string( $value ) ? stripslashes( $value ) : $value;
    }
}

// REST and WP-CLI requests load no wp-admin, so the Settings API UI
// functions are absent; PRESSHUB_TEST_NO_SETTINGS_API simulates that (#557).
if ( ! defined( 'PRESSHUB_TEST_NO_SETTINGS_API' ) && ! function_exists( 'add_settings_section' ) ) {
    function add_settings_section( $id, $title, $callback, $page ) {
        $GLOBALS['SECTIONS'][ $page ][] = [ 'id' => $id, 'title' => $title, 'callback' => $callback ];
        // Same shape as WordPress, for renderers that print one section at a time.
        $GLOBALS['wp_settings_sections'][ $page ][ $id ] = [ 'id' => $id, 'title' => $title, 'callback' => $callback ];
        return true;
    }
}

if ( ! defined( 'PRESSHUB_TEST_NO_SETTINGS_API' ) && ! function_exists( 'add_settings_field' ) ) {
    function add_settings_field( $id, $title, $callback, $page, $section, $args = [] ) {
        $GLOBALS['FIELDS'][ $page ][ $section ][] = [ 'id' => $id, 'title' => $title, 'callback' => $callback, 'args' => $args ];
        return true;
    }
}

if ( ! defined( 'PRESSHUB_TEST_NO_SETTINGS_API' ) && ! function_exists( 'do_settings_sections' ) ) {
    function do_settings_sections( $page ) {
        $GLOBALS['RENDERED_SECTIONS'][ $page ] = true;
    }
}

if ( ! defined( 'PRESSHUB_TEST_NO_SETTINGS_API' ) && ! function_exists( 'do_settings_fields' ) ) {
    function do_settings_fields( $page, $section ) {
        $fields = $GLOBALS['FIELDS'][ $page ][ $section ] ?? [];
        foreach ( $fields as $field ) {
            echo '<tr class="' . ( isset( $field['id'] ) ? esc_attr( $field['id'] ) : '' ) . '">';
            echo '<th scope="row">' . ( isset( $field['title'] ) ? esc_html( $field['title'] ) : '' ) . '</th>';
            echo '<td>';
            if ( ! empty( $field['callback'] ) && is_callable( $field['callback'] ) ) {
                call_user_func( $field['callback'], $field['args'] ?? [] );
            }
            echo '</td>';
            echo '</tr>';
        }
    }
}

if ( ! function_exists( 'untrailingslashit' ) ) {
    function untrailingslashit( $value ) {
        return rtrim( (string) $value, '/\\' );
    }
}

if ( ! function_exists( 'wp_nonce_url' ) ) {
    function wp_nonce_url( $actionurl, $action = -1, $name = '_wpnonce' ) {
        return $actionurl . ( false === strpos( (string) $actionurl, '?' ) ? '?' : '&' ) . $name . '=' . wp_create_nonce( $action );
    }
}

if ( ! defined( 'PRESSHUB_TEST_NO_SETTINGS_API' ) && ! function_exists( 'settings_fields' ) ) {
    function settings_fields( $option_group ) {
        $GLOBALS['RENDERED_SETTINGS_FIELDS'][ $option_group ] = true;
    }
}

if ( ! function_exists( 'add_help_tab' ) ) {
    function add_help_tab( $args ) {
        $GLOBALS['HELP_TABS'][] = $args;
        return true;
    }
}

if ( ! function_exists( 'wp_die' ) ) {
    function wp_die( $message = '', $title = '', $args = [] ) {
        throw new RuntimeException( 'wp_die: ' . ( is_string( $message ) ? $message : json_encode( $message ) ) );
    }
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $str ) {
        return trim( strip_tags( (string) $str ) );
    }
}

if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $key ) {
        $key = strtolower( (string) $key );
        return preg_replace( '/[^a-z0-9_\-]/', '', $key );
    }
}

if ( ! function_exists( 'sanitize_file_name' ) ) {
    function sanitize_file_name( $filename ) {
        return preg_replace( '/[^a-zA-Z0-9_\-\.]/', '', (string) $filename );
    }
}

if ( ! function_exists( 'sanitize_user' ) ) {
    function sanitize_user( $username, $strict = false ) {
        $raw = (string) $username;
        $clean = preg_replace( '/[\x00-\x1F\x7F]/', '', $raw );
        if ( $strict ) {
            $clean = preg_replace( '|[^a-z0-9 _.\-@]|i', '', $clean );
        }
        return trim( $clean );
    }
}

if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
    function wp_clear_scheduled_hook( $hook, $args = [] ) {
        $GLOBALS['CLEARED_HOOKS'][] = [ 'hook' => $hook, 'args' => $args ];
        if ( isset( $GLOBALS['RECURRING_EVENTS'] ) ) {
            $GLOBALS['RECURRING_EVENTS'] = array_values( array_filter(
                $GLOBALS['RECURRING_EVENTS'],
                function ( $e ) use ( $hook ) {
                    return ( $e['hook'] ?? '' ) !== $hook;
                }
            ) );
        }
        if ( isset( $GLOBALS['NEXT_SCHEDULED'][ $hook ] ) ) {
            unset( $GLOBALS['NEXT_SCHEDULED'][ $hook ] );
        }
        return true;
    }
}

if ( ! function_exists( 'register_activation_hook' ) ) {
    function register_activation_hook( $file, $callback ) {
        $GLOBALS['ACTIVATION_HOOKS'][] = [ 'file' => $file, 'callback' => $callback ];
    }
}

if ( ! function_exists( 'register_deactivation_hook' ) ) {
    function register_deactivation_hook( $file, $callback ) {
        $GLOBALS['DEACTIVATION_HOOKS'][] = [ 'file' => $file, 'callback' => $callback ];
    }
}

if ( ! function_exists( 'plugin_dir_path' ) ) {
    function plugin_dir_path( $file ) {
        return dirname( $file ) . '/';
    }
}

if ( ! function_exists( 'plugin_dir_url' ) ) {
    function plugin_dir_url( $file ) {
        return 'http://example.test/wp-content/plugins/presshub-ai-editor/';
    }
}


// D-3: the API client logs provider errors via error_log(). error_log is
// a PHP built-in (cannot be stubbed), so redirect the log target to a
// temp file instead — keeps test output clean and leaves the messages
// inspectable at PRESSHUB_TEST_ERROR_LOG for any future logging tests.
if ( ! defined( 'PRESSHUB_TEST_ERROR_LOG' ) ) {
    define( 'PRESSHUB_TEST_ERROR_LOG', sys_get_temp_dir() . '/presshub-test-error.log' );
    ini_set( 'error_log', PRESSHUB_TEST_ERROR_LOG );
}

if ( ! function_exists( 'add_submenu_page' ) ) {
    function add_submenu_page( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = '', $position = null ) {
        $GLOBALS['SUBMENU_PAGES'][ $parent_slug ][] = [
            'page_title' => $page_title,
            'menu_title' => $menu_title,
            'capability' => $capability,
            'menu_slug'  => $menu_slug,
            'callback'   => $callback,
            'position'   => $position,
        ];
        return 'settings_page_' . $menu_slug;
    }
}

if ( ! function_exists( 'add_menu_page' ) ) {
    function add_menu_page( $page_title, $menu_title, $capability, $menu_slug, $callback = '', $icon_url = '', $position = null ) {
        $GLOBALS['MENU_PAGES'][] = [
            'page_title' => $page_title,
            'menu_title' => $menu_title,
            'capability' => $capability,
            'menu_slug'  => $menu_slug,
            'callback'   => $callback,
            'icon_url'   => $icon_url,
            'position'   => $position,
        ];
        return 'toplevel_page_' . $menu_slug;
    }
}

if ( ! function_exists( 'add_options_page' ) ) {
    function add_options_page( $page_title, $menu_title, $capability, $menu_slug, $callback = '', $position = null ) {
        return add_submenu_page( 'options-general.php', $page_title, $menu_title, $capability, $menu_slug, $callback, $position );
    }
}

if ( ! function_exists( 'wp_enqueue_script' ) ) {
    function wp_enqueue_script( $handle, $src = '', $deps = [], $ver = false, $in_footer = false ) {
        $GLOBALS['ENQUEUED_SCRIPTS'][ $handle ] = [
            'src'       => $src,
            'deps'      => $deps,
            'ver'       => $ver,
            'in_footer' => $in_footer,
        ];
    }
}

if ( ! function_exists( 'wp_enqueue_style' ) ) {
    function wp_enqueue_style( $handle, $src = '', $deps = [], $ver = false, $media = 'all' ) {
        $GLOBALS['ENQUEUED_STYLES'][ $handle ] = [
            'src'   => $src,
            'deps'  => $deps,
            'ver'   => $ver,
            'media' => $media,
        ];
    }
}

if ( ! function_exists( 'wp_localize_script' ) ) {
    function wp_localize_script( $handle, $object_name, $data ) {
        $GLOBALS['LOCALIZED_SCRIPTS'][ $handle ] = [
            'object_name' => $object_name,
            'data'        => $data,
        ];
    }
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
    function wp_create_nonce( $action = -1 ) {
        return 'test-nonce';
    }
}

if ( ! function_exists( 'wp_verify_nonce' ) ) {
    function wp_verify_nonce( $nonce, $action = -1 ) {
        return ! empty( $nonce );
    }
}

if ( ! function_exists( 'get_edit_post_link' ) ) {
    function get_edit_post_link( $post_id = 0, $context = 'display' ) {
        return 'http://example.test/wp-admin/post.php?post=' . (int) $post_id . '&action=edit';
    }
}

if ( ! function_exists( 'get_permalink' ) ) {
    function get_permalink( $post = 0, $leavename = false ) {
        $id = is_object( $post ) ? (int) $post->ID : (int) $post;
        return 'http://example.test/?p=' . $id;
    }
}

if ( ! defined( 'ARRAY_A' ) ) {
    define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'OBJECT' ) ) {
    define( 'OBJECT', 'OBJECT' );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
    define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
    define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
    define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! function_exists( 'current_time' ) ) {
    function current_time( $type, $gmt = 0 ) {
        return 'mysql' === $type ? ( $GLOBALS['CURRENT_TEST_TIME'] ?? gmdate( 'Y-m-d H:i:s' ) ) : time();
    }
}

// Issue #83 — wp_date() stub. Mirrors WordPress' production behaviour:
// formats a timestamp in the site's *local* timezone (offset by
// gmt_offset). Honours $GLOBALS['CURRENT_TEST_TIME'] for deterministic
// time injection, and $GLOBALS['WP_GMT_OFFSET'] for offset injection.
// Without this stub, code paths using wp_date('Y-m-d') would fall back
// to gmdate() and reintroduce the UTC vs. WP-local mismatch.
if ( ! function_exists( 'wp_date' ) ) {
    function wp_date( $format, $timestamp = null, ?DateTimeZone $timezone = null ) {
        if ( null === $timestamp ) {
            $timestamp = $GLOBALS['CURRENT_TEST_TIME'] ?? time();
            if ( is_string( $timestamp ) ) {
                $timestamp = strtotime( $timestamp );
            }
        }
        $offset_hours = (float) ( $GLOBALS['WP_GMT_OFFSET'] ?? get_option( 'gmt_offset', 0 ) );
        // PHP DateTimeZone only accepts whole-hour or :15/:30/:45 fractional
        // offsets in the form ±HH:MM. Round to nearest minute and emit a
        // valid zone identifier. Use 'UTC' for 0-offset for clarity.
        $offset_seconds = (int) round( $offset_hours * 3600 );
        if ( 0 === $offset_seconds ) {
            $tz = new DateTimeZone( 'UTC' );
        } else {
            $sign     = ( $offset_seconds >= 0 ) ? '+' : '-';
            $abs_sec  = abs( $offset_seconds );
            $hh       = (int) floor( $abs_sec / 3600 );
            $mm       = (int) floor( ( $abs_sec % 3600 ) / 60 );
            $tz = new DateTimeZone( sprintf( '%s%02d:%02d', $sign, $hh, $mm ) );
        }
        $dt = new DateTime( '@' . (int) $timestamp );
        $dt->setTimezone( $tz );
        return $dt->format( $format );
    }
}

if ( ! function_exists( 'get_current_user_id' ) ) {
    function get_current_user_id() {
        return $GLOBALS['CURRENT_USER_ID'] ?? 1;
    }
}

if ( ! function_exists( 'dbDelta' ) ) {
    function dbDelta( $queries = '', $execute = true ) {
        global $wpdb;
        $GLOBALS['DBDELTA_QUERIES'][] = $queries;
        if ( is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && is_string( $queries ) ) {
            $wpdb->query( $queries );
        }
        return [ 'table_created' ];
    }
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
    function wp_next_scheduled( $hook, $args = [] ) {
        return $GLOBALS['NEXT_SCHEDULED'][ $hook ] ?? false;
    }
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
    function wp_schedule_event( $timestamp, $recurrence, $hook, $args = [] ) {
        $GLOBALS['SCHEDULED_CRONS'][] = [
            'timestamp'  => $timestamp,
            'recurrence' => $recurrence,
            'hook'       => $hook,
            'args'       => $args,
        ];
        $GLOBALS['NEXT_SCHEDULED'][ $hook ] = $timestamp;
        return true;
    }
}

if ( ! class_exists( 'PressHub_Test_WPDB' ) ) {
    class PressHub_Test_WPDB {
        public $prefix = 'wp_';
        public $usermeta = 'wp_usermeta';
        public $insert_id = 0;
        public $queries = [];
        public $tables = [];
        public $auto_increments = [];

        public function get_charset_collate() {
            return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
        }

        public function esc_like( $text ) {
            return addcslashes( (string) $text, '_%\\' );
        }

        public function prepare( $query, ...$args ) {
            if ( isset( $args[0] ) && is_array( $args[0] ) && 1 === count( $args ) ) {
                $args = $args[0];
            }
            foreach ( $args as $arg ) {
                if ( is_int( $arg ) || is_float( $arg ) ) {
                    $query = preg_replace( '/%[df]/', (string) $arg, $query, 1 );
                } else {
                    $escaped = "'" . addslashes( (string) $arg ) . "'";
                    $query = preg_replace( '/%s/', $escaped, $query, 1 );
                }
            }
            return $query;
        }

        public function update( $table, $data, $where, $format = null, $where_format = null ) {
            $this->queries[] = [ 'update', $table, $data, $where ];
            if ( ! isset( $this->tables[ $table ] ) ) {
                return 0;
            }
            $updated = 0;
            foreach ( $this->tables[ $table ] as &$row ) {
                $match = true;
                foreach ( $where as $wk => $wv ) {
                    if ( (string) ( $row[ $wk ] ?? '' ) !== (string) $wv ) {
                        $match = false;
                        break;
                    }
                }
                if ( $match ) {
                    foreach ( $data as $dk => $dv ) {
                        $row[ $dk ] = $dv;
                    }
                    $updated++;
                }
            }
            return $updated;
        }

        public function delete( $table, $where, $where_format = null ) {
            $this->queries[] = [ 'delete', $table, $where ];
            if ( ! isset( $this->tables[ $table ] ) ) {
                return 0;
            }
            $before = count( $this->tables[ $table ] );
            $this->tables[ $table ] = array_values( array_filter( $this->tables[ $table ], function( $row ) use ( $where ) {
                foreach ( $where as $wk => $wv ) {
                    if ( (string) ( $row[ $wk ] ?? '' ) === (string) $wv ) {
                        return false;
                    }
                }
                return true;
            } ) );
            return $before - count( $this->tables[ $table ] );
        }

        public function replace( $table, $data, $format = null ) {
            $this->queries[] = [ 'replace', $table, $data ];
            if ( ! isset( $this->tables[ $table ] ) ) {
                $this->tables[ $table ] = [];
            }
            // Remove existing row matching primary/unique keys if any
            $this->tables[ $table ] = array_values( array_filter( $this->tables[ $table ], function( $row ) use ( $data ) {
                if ( isset( $data['rollup_id'], $data['digest_id'] ) ) {
                    if ( (int) ($row['rollup_id'] ?? 0) === (int) $data['rollup_id'] && (int) ($row['digest_id'] ?? 0) === (int) $data['digest_id'] ) return false;
                }
                return true;
            } ) );
            $this->tables[ $table ][] = $data;
            return 1;
        }

        public function insert( $table, $data, $format = null ) {
            $this->queries[] = [ 'insert', $table, $data ];
            if ( ! isset( $this->tables[ $table ] ) ) {
                $this->tables[ $table ] = [];
            }
            if ( ! isset( $this->auto_increments[ $table ] ) ) {
                $this->auto_increments[ $table ] = 0;
            }
            $this->auto_increments[ $table ]++;
            $this->insert_id = $this->auto_increments[ $table ];
            $row = $data;
            if ( ! isset( $row['id'] ) || empty( $row['id'] ) ) {
                $row['id'] = $this->insert_id;
            }
            $this->tables[ $table ][] = $row;
            return 1;
        }

        public function query( $sql ) {
            $this->queries[] = $sql;
            if ( preg_match( '/CREATE TABLE (?:IF NOT EXISTS )?`?([a-zA-Z0-9_]+)`?/i', $sql, $m ) ) {
                $tbl = $m[1];
                if ( ! isset( $this->tables[ $tbl ] ) ) {
                    $this->tables[ $tbl ] = [];
                    $this->auto_increments[ $tbl ] = 0;
                }
                return true;
            }
            if ( preg_match( '/^\s*UPDATE `?([a-zA-Z0-9_]+)`?\s+SET\s+(.*?)\s+WHERE\s+(.*?)\s*$/is', $sql, $m ) ) {
                $tbl = $m[1];
                $set = $m[2];
                $where = $m[3];
                if ( ! isset( $this->tables[ $tbl ] ) ) {
                    return 0;
                }
                $assign = [];
                if ( preg_match_all( "/`?([a-zA-Z0-9_]+)`?\s*=\s*(NULL|'(?:[^'\\\\]|\\\\.)*'|-?\d+(?:\.\d+)?)/i", $set, $am, PREG_SET_ORDER ) ) {
                    foreach ( $am as $a ) {
                        $val = $a[2];
                        if ( 'NULL' === strtoupper( $val ) ) {
                            $val = null;
                        } elseif ( strlen( $val ) >= 2 && "'" === $val[0] ) {
                            $val = stripcslashes( substr( $val, 1, -1 ) );
                        } elseif ( is_numeric( $val ) ) {
                            $val = false === strpos( $val, '.' ) ? (int) $val : (float) $val;
                        }
                        $assign[ $a[1] ] = $val;
                    }
                }
                $conds = [];
                $parts = preg_split( '/\s+AND\s+/i', $where );
                foreach ( (array) $parts as $part ) {
                    if ( ! preg_match( "/^\s*`?([a-zA-Z0-9_]+)`?\s*(=|!=|<>|>=|<=|>|<)\s*(NULL|'(?:[^'\\\\]|\\\\.)*'|-?\d+(?:\.\d+)?)\s*$/i", $part, $cm ) ) {
                        return 0;
                    }
                    $val = $cm[3];
                    if ( 'NULL' === strtoupper( $val ) ) {
                        $val = null;
                    } elseif ( strlen( $val ) >= 2 && "'" === $val[0] ) {
                        $val = stripcslashes( substr( $val, 1, -1 ) );
                    } elseif ( is_numeric( $val ) ) {
                        $val = false === strpos( $val, '.' ) ? (int) $val : (float) $val;
                    }
                    $conds[] = [ $cm[1], $cm[2], $val ];
                }
                $updated = 0;
                foreach ( $this->tables[ $tbl ] as &$row ) {
                    $match = true;
                    foreach ( $conds as $c ) {
                        list( $col, $op, $val ) = $c;
                        $cur = $row[ $col ] ?? '';
                        if ( is_int( $val ) || is_float( $val ) ) {
                            $left = is_numeric( $cur ) ? ( 0 + $cur ) : 0;
                            $right = 0 + $val;
                            if ( '=' === $op ) { $ok = $left == $right; }
                            elseif ( '!=' === $op || '<>' === $op ) { $ok = $left != $right; }
                            elseif ( '>' === $op ) { $ok = $left > $right; }
                            elseif ( '>=' === $op ) { $ok = $left >= $right; }
                            elseif ( '<' === $op ) { $ok = $left < $right; }
                            else { $ok = $left <= $right; }
                        } else {
                            $left = (string) $cur;
                            $right = (string) $val;
                            if ( '=' === $op ) { $ok = $left === $right; }
                            elseif ( '!=' === $op || '<>' === $op ) { $ok = $left !== $right; }
                            elseif ( '>' === $op ) { $ok = $left > $right; }
                            elseif ( '>=' === $op ) { $ok = $left >= $right; }
                            elseif ( '<' === $op ) { $ok = $left < $right; }
                            else { $ok = $left <= $right; }
                        }
                        if ( ! $ok ) {
                            $match = false;
                            break;
                        }
                    }
                    if ( $match ) {
                        foreach ( $assign as $ak => $av ) {
                            $row[ $ak ] = $av;
                        }
                        $updated++;
                    }
                }
                return $updated;
            }
            if ( preg_match( '/TRUNCATE (?:TABLE )?`?([a-zA-Z0-9_]+)`?/i', $sql, $m ) ) {
                $tbl = $m[1];
                $this->tables[ $tbl ] = [];
                $this->auto_increments[ $tbl ] = 0;
                return true;
            }
            if ( preg_match( '/DROP TABLE (?:IF EXISTS )?`?([a-zA-Z0-9_]+)`?/i', $sql, $m ) ) {
                unset( $this->tables[ $m[1] ], $this->auto_increments[ $m[1] ] );
                return true;
            }
            if ( preg_match( '/DELETE FROM `?([a-zA-Z0-9_]+)`?(?: WHERE (.*))?/i', $sql, $m ) ) {
                $tbl = $m[1];
                $where = $m[2] ?? '';
                if ( empty( $where ) ) {
                    $count = count( $this->tables[ $tbl ] ?? [] );
                    $this->tables[ $tbl ] = [];
                    return $count;
                }
                if ( preg_match( "/created_at < '([^']+)'/i", $where, $wm ) ) {
                    $cutoff = $wm[1];
                    $before = count( $this->tables[ $tbl ] ?? [] );
                    $this->tables[ $tbl ] = array_values( array_filter( $this->tables[ $tbl ] ?? [], function( $r ) use ( $cutoff ) {
                        return ( $r['created_at'] ?? '' ) >= $cutoff;
                    } ) );
                    return $before - count( $this->tables[ $tbl ] );
                }
                return 1;
            }
            return 1;
        }

        public function get_var( $sql ) {
            $this->queries[] = $sql;
            if ( preg_match( '/SELECT COUNT\(\*\) FROM `?([a-zA-Z0-9_]+)`?(?: WHERE (.*))?/i', $sql, $m ) ) {
                $tbl = $m[1];
                $where = $m[2] ?? '';
                $rows = $this->filter_rows( $tbl, $where );
                return count( $rows );
            }
            $results = $this->get_results( $sql, ARRAY_A );
            if ( ! empty( $results ) && is_array( $results[0] ) ) {
                return reset( $results[0] );
            }
            return null;
        }

        public function get_row( $sql, $output = OBJECT ) {
            $results = $this->get_results( $sql, $output );
            return ! empty( $results ) ? $results[0] : null;
        }

        public function get_results( $sql, $output = OBJECT ) {
            $this->queries[] = $sql;
            if ( preg_match( '/SELECT r\.id FROM `?([a-zA-Z0-9_]+)`? r\s+INNER JOIN `?([a-zA-Z0-9_]+)`? l ON r\.id = l\.rollup_id\s+WHERE l\.digest_id = (\d+) AND r\.scope = \'weekly\' AND r\.status = \'active\'/is', $sql, $m ) ) {
                $rtbl = $m[1];
                $ltbl = $m[2];
                $did  = (int) $m[3];
                $linked_rollups = [];
                foreach ( $this->tables[ $ltbl ] ?? [] as $link ) {
                    if ( (int) ( $link['digest_id'] ?? 0 ) === $did ) {
                        $linked_rollups[] = (int) ( $link['rollup_id'] ?? 0 );
                    }
                }
                $matching = [];
                foreach ( $this->tables[ $rtbl ] ?? [] as $r ) {
                    if ( in_array( (int) ( $r['id'] ?? 0 ), $linked_rollups, true ) && ( $r['scope'] ?? '' ) === 'weekly' && ( $r['status'] ?? '' ) === 'active' ) {
                        $matching[] = [ 'id' => (int) $r['id'] ];
                    }
                }
                if ( OBJECT === $output ) {
                    return array_map( function( $r ) { return (object) $r; }, $matching );
                }
                return $matching;
            }

            if ( preg_match( '/SELECT (\*|id|[a-z_]+(?:,\s*[a-z_]+)+|[a-z_]+) FROM `?([a-zA-Z0-9_]+)`?(?: WHERE (.*?))?(?: ORDER BY ((?:[a-zA-Z0-9_]+ (?:ASC|DESC)(?:,\s*)?)+))?(?: LIMIT (\d+)(?: OFFSET (\d+))?)?$/i', $sql, $m ) ) {
                $cols    = $m[1];
                $tbl     = $m[2];
                $where   = $m[3] ?? '';
                $order_clause = trim( $m[4] ?? '' );
                $limit   = isset( $m[5] ) && '' !== $m[5] ? (int) $m[5] : null;
                $offset  = isset( $m[6] ) && '' !== $m[6] ? (int) $m[6] : 0;

                $rows = $this->filter_rows( $tbl, $where );

                if ( ! empty( $order_clause ) ) {
                    // Check first order by column and direction
                    if ( preg_match( '/^([a-zA-Z0-9_]+)\s*(ASC|DESC)?/i', $order_clause, $om ) ) {
                        $orderby = $om[1];
                        $order   = strtoupper( $om[2] ?? 'ASC' );
                        usort( $rows, function( $a, $b ) use ( $orderby, $order ) {
                            $va = $a[ $orderby ] ?? '';
                            $vb = $b[ $orderby ] ?? '';
                            if ( $va == $vb ) return 0;
                            if ( 'DESC' === $order ) {
                                return ( $va < $vb ) ? 1 : -1;
                            }
                            return ( $va > $vb ) ? 1 : -1;
                        } );
                    }
                }

                if ( null !== $limit ) {
                    $rows = array_slice( $rows, $offset, $limit );
                }

                if ( 'id' === $cols ) {
                    $rows = array_map( function( $r ) {
                        return [ 'id' => (int) ( $r['id'] ?? 0 ) ];
                    }, $rows );
                }
                // Additive: explicit column projection (e.g. "SELECT id, kind FROM ...").
                if ( '*' !== $cols && 'id' !== $cols ) {
                    $wanted = array_map( 'trim', explode( ',', $cols ) );
                    $rows   = array_map( function( $r ) use ( $wanted ) {
                        return array_intersect_key( $r, array_flip( $wanted ) );
                    }, $rows );
                }

                if ( OBJECT === $output ) {
                    return array_map( function( $r ) { return (object) $r; }, $rows );
                }
                return $rows;
            }

            return [];
        }

        private function filter_rows( string $tbl, string $where ): array {
            $rows = $this->tables[ $tbl ] ?? [];
            if ( empty( $where ) || '1=1' === trim( $where ) ) {
                return $rows;
            }

            return array_values( array_filter( $rows, function( $row ) use ( $where ) {
                if ( preg_match( '/(?<![A-Za-z0-9_])id = (\d+)/', $where, $m ) ) {
                    if ( (int) ( $row['id'] ?? 0 ) !== (int) $m[1] ) return false;
                }
                if ( preg_match( "/action_trigger = '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['action_trigger'] ?? '' ) !== $m[1] ) return false;
                }
                if ( preg_match( "/provider = '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['provider'] ?? '' ) !== $m[1] ) return false;
                }
                if ( preg_match( "/event_type = '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['event_type'] ?? '' ) !== $m[1] ) return false;
                }
                if ( preg_match( "/entity_type = '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['entity_type'] ?? '' ) !== $m[1] ) return false;
                }
                if ( preg_match( "/status = '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['status'] ?? '' ) !== $m[1] ) return false;
                }
                if ( preg_match( "/created_at >= '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['created_at'] ?? '' ) < $m[1] ) return false;
                }
                if ( preg_match( "/created_at <= '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['created_at'] ?? '' ) > $m[1] ) return false;
                }
                if ( preg_match( "/metadata NOT LIKE '%([^%]+)%'/", $where, $m ) ) {
                    if ( false !== strpos( (string) ( $row['metadata'] ?? '' ), stripslashes( $m[1] ) ) ) return false;
                }
                if ( preg_match( "/(?:model|action_trigger|provider|error_message|metadata) LIKE '%([^%]+)%'/", $where, $m ) ) {
                    $term = stripslashes( $m[1] );
                    $matched = false;
                    foreach ( [ 'model', 'action_trigger', 'provider', 'error_message', 'metadata' ] as $col ) {
                        if ( false !== stripos( (string) ( $row[ $col ] ?? '' ), $term ) ) {
                            $matched = true;
                            break;
                        }
                    }
                    if ( ! $matched ) return false;
                }
                if ( preg_match( "/(?:event_type|entity_type|entity_id|user_login|details|ip_address) LIKE '%([^%]+)%'/", $where, $m ) ) {
                    $term = stripslashes( $m[1] );
                    $matched = false;
                    foreach ( [ 'event_type', 'entity_type', 'entity_id', 'user_login', 'details', 'ip_address' ] as $col ) {
                        if ( false !== stripos( (string) ( $row[ $col ] ?? '' ), $term ) ) {
                            $matched = true;
                            break;
                        }
                    }
                    if ( ! $matched ) return false;
                }
                if ( preg_match( "/\bid = (\d+)/", $where, $m ) ) {
                    if ( (int) ( $row['id'] ?? 0 ) !== (int) $m[1] ) return false;
                }
                if ( preg_match( "/(?<![A-Za-z0-9_])kind = '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['kind'] ?? '' ) !== $m[1] ) return false;
                }
                if ( preg_match( "/(?<![A-Za-z0-9_])kind\s*(?:!=|<>)\s*'([^']+)'/", $where, $m ) ) {
                    if ( (string) ( $row['kind'] ?? '' ) === $m[1] ) return false;
                }
                if ( preg_match( "/(?<![A-Za-z0-9_])kind IN \(([^)]*)\)/i", $where, $m ) ) {
                    $allowed = array_map( static function ( $v ) { return stripslashes( trim( $v, " \t\n\r\0\x0B'\"" ) ); }, explode( ',', $m[1] ) );
                    if ( ! in_array( (string) ( $row['kind'] ?? '' ), $allowed, true ) ) return false;
                }
                if ( preg_match( "/briefing_date >= '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['briefing_date'] ?? '' ) < $m[1] ) return false;
                }
                if ( preg_match( "/briefing_date <= '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['briefing_date'] ?? '' ) > $m[1] ) return false;
                }
                // QA reviews (PressHub_AI_QA_Review_Store).
                if ( preg_match( "/(?<![A-Za-z0-9_])post_id = (\d+)/", $where, $m ) ) {
                    if ( (int) ( $row['post_id'] ?? 0 ) !== (int) $m[1] ) return false;
                }
                if ( preg_match( "/(?<![A-Za-z0-9_])trace_id = '([^']*)'/", $where, $m ) ) {
                    if ( (string) ( $row['trace_id'] ?? '' ) !== stripslashes( $m[1] ) ) return false;
                }
                if ( preg_match( "/(?<![A-Za-z0-9_])trace_id IN \(([^)]*)\)/i", $where, $m ) ) {
                    $allowed = array_map( static function ( $v ) { return stripslashes( trim( $v, " \t\n\r\0\x0B'\"" ) ); }, explode( ',', $m[1] ) );
                    if ( ! in_array( (string) ( $row['trace_id'] ?? '' ), $allowed, true ) ) return false;
                }
                if ( preg_match( "/verdict = '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['verdict'] ?? '' ) !== $m[1] ) return false;
                }
                if ( preg_match( "/(editorial|legal|seo)_result = '([^']+)'/", $where, $m ) ) {
                    if ( ( $row[ $m[1] . '_result' ] ?? '' ) !== $m[2] ) return false;
                }
                if ( preg_match( "/source_post_id = (\d+)/", $where, $m ) ) {
                    if ( (int) ( $row['source_post_id'] ?? 0 ) !== (int) $m[1] ) return false;
                }
                if ( preg_match( "/scope = '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['scope'] ?? '' ) !== $m[1] ) return false;
                }
                if ( preg_match( "/edition = '([^']*)'/", $where, $m ) ) {
                    if ( (string) ( $row['edition'] ?? '' ) !== $m[1] ) return false;
                }
                if ( preg_match( "/period_start = '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['period_start'] ?? '' ) !== $m[1] ) return false;
                }
                if ( preg_match( "/period_start <= '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['period_start'] ?? '' ) > $m[1] ) return false;
                }
                if ( preg_match( "/period_end >= '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['period_end'] ?? '' ) < $m[1] ) return false;
                }
                if ( preg_match( "/period_end < '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['period_end'] ?? '' ) >= $m[1] ) return false;
                }
                // Prompt versions (PressHub_AI_Prompt_Versions, 2.99.0).
                if ( preg_match( "/prompt_key = '([^']+)'/", $where, $m ) ) {
                    if ( ( $row['prompt_key'] ?? '' ) !== stripslashes( $m[1] ) ) return false;
                }
                if ( preg_match( "/version_id = (\d+)/", $where, $m ) ) {
                    if ( (int) ( $row['version_id'] ?? 0 ) !== (int) $m[1] ) return false;
                }
                if ( preg_match( "/(?<![A-Za-z0-9_])id IN \(([0-9, ]+)\)/", $where, $m ) ) {
                    if ( ! in_array( (int) ( $row['id'] ?? 0 ), array_map( 'intval', explode( ',', $m[1] ) ), true ) ) return false;
                }
                return true;
            } ) );
        }
    }
}

if ( ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
    $GLOBALS['wpdb'] = new PressHub_Test_WPDB();
}

if ( ! function_exists( 'wp_doing_cron' ) ) {
    function wp_doing_cron() {
        return ( defined( 'DOING_CRON' ) && DOING_CRON ) || ! empty( $GLOBALS['WP_DOING_CRON'] );
    }
}

if ( ! isset( $GLOBALS['POST_THUMBNAILS'] ) ) {
    $GLOBALS['POST_THUMBNAILS'] = [];
}

if ( ! function_exists( 'set_post_thumbnail' ) ) {
    function set_post_thumbnail( $post, $thumbnail_id ) {
        $post_id = is_object( $post ) ? $post->ID : (int) $post;
        $GLOBALS['POST_THUMBNAILS'][ $post_id ] = (int) $thumbnail_id;
        update_post_meta( $post_id, '_thumbnail_id', (int) $thumbnail_id );
        return true;
    }
}

if ( ! function_exists( 'has_post_thumbnail' ) ) {
    function has_post_thumbnail( $post = null ) {
        if ( empty( $post ) ) {
            $post = function_exists( 'get_queried_object' ) ? get_queried_object() : null;
        }
        $post_id = is_object( $post ) ? $post->ID : (int) $post;
        return ! empty( $GLOBALS['POST_THUMBNAILS'][ $post_id ] ) || ! empty( get_post_meta( $post_id, '_thumbnail_id', true ) );
    }
}

if ( ! function_exists( 'get_post_thumbnail_id' ) ) {
    function get_post_thumbnail_id( $post = null ) {
        if ( empty( $post ) ) {
            $post = function_exists( 'get_queried_object' ) ? get_queried_object() : null;
        }
        $post_id = is_object( $post ) ? $post->ID : (int) $post;
        return $GLOBALS['POST_THUMBNAILS'][ $post_id ] ?? ( (int) get_post_meta( $post_id, '_thumbnail_id', true ) ?: 0 );
    }
}

if ( ! function_exists( 'wp_get_attachment_image_src' ) ) {
    function wp_get_attachment_image_src( $attachment_id, $size = 'thumbnail', $icon = false ) {
        if ( empty( $attachment_id ) ) {
            return false;
        }
        return [ "https://example.com/wp-content/uploads/image-{$attachment_id}.jpg", 1200, 630, false ];
    }
}

if ( ! function_exists( 'wp_get_attachment_image_url' ) ) {
    function wp_get_attachment_image_url( $attachment_id, $size = 'thumbnail', $icon = false ) {
        $src = function_exists( 'wp_get_attachment_image_src' ) ? wp_get_attachment_image_src( $attachment_id, $size, $icon ) : false;
        return is_array( $src ) ? $src[0] : false;
    }
}

if ( ! function_exists( 'wp_enqueue_media' ) ) {
    function wp_enqueue_media() {}
}

if ( ! function_exists( 'get_queried_object' ) ) {
    function get_queried_object() {
        return $GLOBALS['QUERIED_OBJECT'] ?? null;
    }
}

if ( ! function_exists( 'is_singular' ) ) {
    function is_singular( $post_types = '' ) {
        return ! empty( $GLOBALS['IS_SINGULAR'] );
    }
}

if ( ! function_exists( 'is_single' ) ) {
    function is_single( $post = '' ) {
        return ! empty( $GLOBALS['IS_SINGLE'] );
    }
}

if ( ! function_exists( 'strip_shortcodes' ) ) {
    function strip_shortcodes( $content ) {
        return preg_replace( '/\[[^\]]+\]/', '', (string) $content );
    }
}

if ( ! function_exists( 'wp_trim_words' ) ) {
    function wp_trim_words( $text, $num_words = 55, $more = null ) {
        if ( null === $more ) {
            $more = '&hellip;';
        }
        $words = preg_split( '/[\n\r\t ]+/', trim( (string) $text ), $num_words + 1, PREG_SPLIT_NO_EMPTY );
        if ( count( $words ) > $num_words ) {
            array_pop( $words );
            $text = implode( ' ', $words );
            $text = $text . $more;
        } else {
            $text = implode( ' ', $words );
        }
        return $text;
    }
}

if ( ! function_exists( 'wp_nonce_field' ) ) {
    function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ) {
        $nonce = wp_create_nonce( $action );
        $html = '<input type="hidden" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $nonce ) . '" />';
        if ( $referer ) {
            $html .= '<input type="hidden" name="_wp_http_referer" value="/" />';
        }
        if ( $echo ) {
            echo $html;
        }
        return $html;
    }
}

if ( ! function_exists( 'wp_rand' ) ) {
    function wp_rand( $min = 0, $max = 0 ) {
        return $max > $min ? mt_rand( (int) $min, (int) $max ) : mt_rand();
    }
}

if ( ! function_exists( 'esc_js' ) ) {
    function esc_js( $text ) {
        return addslashes( htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ) );
    }
}

if ( ! function_exists( 'presshub_test_provider_keys' ) ) {
    /**
     * #237: API keys live only on Connections providers. Tests that used to
     * set the old single key option seed one provider per type with that key.
     */
    function presshub_test_provider_keys( string $key, array $types = [ 'openai', 'anthropic', 'gemini' ] ): array {
        $out = [];
        foreach ( $types as $type ) {
            $out[] = [ 'id' => $type . '-test', 'type' => $type, 'name' => ucfirst( $type ), 'enabled' => true, 'api_key' => $key ];
        }
        return $out;
    }
}
if ( ! function_exists( 'presshub_test_providers' ) ) {
    /**
     * Connections records with $active first (#309 E1: the first enabled
     * provider is the active one; there is no presshub_ai_provider option).
     * $fields are merged into the active record (model, tuning, headers).
     */
    function presshub_test_providers( string $key, string $active, array $fields = [], array $types = [ 'openai', 'anthropic', 'gemini' ] ): array {
        $types = array_values( array_unique( array_merge( [ $active ], $types ) ) );
        $out   = presshub_test_provider_keys( $key, $types );
        $out[0] = array_merge( $out[0], $fields );
        return $out;
    }
}

if ( ! function_exists( 'wp_parse_url' ) ) {
    function wp_parse_url( $url, $component = -1 ) {
        return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- test stub.
    }
}

if ( ! function_exists( 'wp_delete_file' ) ) {
    function wp_delete_file( $file ) {
        if ( is_file( $file ) ) {
            unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test stub.
        }
    }
}

/*
 * #549 test double for the outgoing approval mailbox SMTP path. Production
 * code speaks SMTP through PressHub_AI_Smtp_Client; tests script the socket
 * transport and expose sent messages in the familiar SENT_EMAILS shape.
 */
if ( ! class_exists( 'PressHub_Test_Smtp_Transport' ) ) {
    class PressHub_Test_Smtp_Transport {
        public $lines = [];
        public $sent = [];
        private $data_mode = false;
        private $data_buf = '';
        private $auth_step = '';
        private $auth_user = '';

        public function open( string $host, int $port, string $encryption, int $timeout, bool $verify_ssl ) {
            $this->lines[] = '220 smtp.test ESMTP';
            return true;
        }
        public function enable_crypto(): bool { return true; }
        public function read_line(): ?string {
            if ( empty( $this->lines ) ) { return null; }
            return array_shift( $this->lines ) . "\r\n";
        }
        public function write( string $data ): bool {
            if ( $this->data_mode ) {
                $this->data_buf .= $data;
                $pos = strpos( $this->data_buf, "\r\n.\r\n" );
                if ( false === $pos ) { return true; }
                $raw = substr( $this->data_buf, 0, $pos );
                $this->data_buf = '';
                $this->data_mode = false;
                $raw = str_replace( "\r\n..", "\r\n.", $raw );
                $mail = self::parse_raw( $raw );
                $ok = true;
                if ( isset( $GLOBALS['MOCK_WP_MAIL_CB'] ) && is_callable( $GLOBALS['MOCK_WP_MAIL_CB'] ) ) {
                    $ok = (bool) call_user_func( $GLOBALS['MOCK_WP_MAIL_CB'], $mail['to'], $mail['subject'], $mail['message'], $mail['headers'], [] );
                }
                if ( $ok ) {
                    $this->sent[] = $raw;
                    $GLOBALS['SENT_EMAILS'][] = $mail;
                    $this->lines[] = '250 2.0.0 OK queued';
                } else {
                    $this->lines[] = '554 5.7.1 Message rejected by test stub';
                }
                return true;
            }
            foreach ( preg_split( "/\r\n/", trim( $data ) ) as $line ) {
                if ( '' === $line ) { continue; }
                $upper = strtoupper( $line );
                if ( '' !== $this->auth_step ) {
                    if ( 'user' === $this->auth_step ) {
                        $this->auth_user = base64_decode( $line );
                        $this->auth_step = 'pass';
                        $this->lines[] = '334 UGFzc3dvcmQ6';
                    } else {
                        $this->auth_step = '';
                        $this->lines[] = '235 2.7.0 Authentication successful';
                    }
                    continue;
                }
                if ( 0 === strpos( $upper, 'EHLO' ) || 0 === strpos( $upper, 'HELO' ) ) {
                    $this->lines[] = '250-smtp.test';
                    $this->lines[] = '250-AUTH PLAIN LOGIN';
                    $this->lines[] = '250 STARTTLS';
                } elseif ( 0 === strpos( $upper, 'STARTTLS' ) ) {
                    $this->lines[] = '220 2.0.0 Ready';
                } elseif ( 0 === strpos( $upper, 'AUTH LOGIN' ) ) {
                    $this->auth_step = 'user';
                    $this->lines[] = '334 VXNlcm5hbWU6';
                } elseif ( 0 === strpos( $upper, 'AUTH PLAIN' ) ) {
                    $this->lines[] = '235 2.7.0 Authentication successful';
                } elseif ( 0 === strpos( $upper, 'MAIL FROM:' ) || 0 === strpos( $upper, 'RCPT TO:' ) || 0 === strpos( $upper, 'RSET' ) ) {
                    $this->lines[] = '250 2.0.0 OK';
                } elseif ( 'DATA' === $upper ) {
                    $this->data_mode = true;
                    $this->data_buf = '';
                    $this->lines[] = '354 End data with <CR><LF>.<CR><LF>';
                } elseif ( 0 === strpos( $upper, 'QUIT' ) ) {
                    $this->lines[] = '221 2.0.0 Bye';
                } else {
                    $this->lines[] = '500 5.5.1 Unknown command';
                }
            }
            return true;
        }
        public function close(): void {}

        private static function parse_raw( string $raw ): array {
            $parts = preg_split( "/\r\n\r\n/", $raw, 2 );
            $header_block = (string) ( $parts[0] ?? '' );
            $body = (string) ( $parts[1] ?? '' );
            $header_block = preg_replace( "/\r\n[ \t]+/", ' ', $header_block );
            $headers = [];
            $map = [];
            foreach ( preg_split( "/\r\n/", $header_block ) as $line ) {
                $colon = strpos( $line, ':' );
                if ( false === $colon ) { continue; }
                $name = trim( substr( $line, 0, $colon ) );
                $value = trim( substr( $line, $colon + 1 ) );
                $map[ strtolower( $name ) ] = $value;
                $headers[] = $name . ': ' . $value;
            }
            $to = (string) ( $map['to'] ?? '' );
            if ( preg_match( '/<([^>]+)>/', $to, $m ) ) { $to = $m[1]; }
            $subject = (string) ( $map['subject'] ?? '' );
            if ( function_exists( 'iconv_mime_decode' ) ) {
                $subject = (string) iconv_mime_decode( $subject, 0, 'UTF-8' );
            } elseif ( preg_match( '/^=\?UTF-8\?B\?(.+)\?=$/i', $subject, $m ) ) {
                $subject = (string) base64_decode( $m[1] );
            }
            if ( false !== stripos( (string) ( $map['content-transfer-encoding'] ?? '' ), 'base64' ) ) {
                $body = (string) base64_decode( preg_replace( '/\r\n/', '', $body ) );
            }
            return [ 'to' => $to, 'subject' => $subject, 'message' => $body, 'headers' => $headers ];
        }
    }

    class PressHub_Test_Approval_Imap_Client {
        public $appends = [];
        public function connect( $host, $port, $enc = 'ssl', $timeout = 30, $verify = true ) { return true; }
        public function login( $u, $p ) { return true; }
        public function select( $folder ) { return [ 'exists' => 0 ]; }
        public function search_uids( $criteria ) { return []; }
        public function fetch_meta( $uids ) { return []; }
        public function fetch_raw( $uid ) { return new WP_Error( 'imap_fetch_empty', 'missing' ); }
        public function list_folders() { return [ 'INBOX', 'Sent', 'Processed' ]; }
        public function create_folder( $name ) { return true; }
        public function get_delimiter() { return '.'; }
        public function get_personal_namespace_prefix() { return ''; }
        public function add_flags( $uid, $flags ) { return true; }
        public function move( $uid, $folder ) { return true; }
        public function append( string $folder, string $raw, array $flags = [] ) { $this->appends[] = [ $folder, $raw ]; return true; }
        public function disconnect(): void {}
    }
}

add_filter( 'presshub_ai_smtp_transport', static function ( $t, $config = [] ) { return new PressHub_Test_Smtp_Transport(); }, 10, 2 );
add_filter( 'presshub_ai_approval_imap_client', static function ( $t = null ) { return new PressHub_Test_Approval_Imap_Client(); }, 10, 2 );
add_filter( 'presshub_ai_approval_mailbox_client', static function ( $t = null ) { return new PressHub_Test_Approval_Imap_Client(); }, 10, 2 );

if ( ! function_exists( 'presshub_test_mail_options' ) ) {
    /** #549: saved approval mailbox settings for tests that send approval mail. */
    function presshub_test_mail_options(): array {
        return [
            'presshub_ai_approval_mailbox_username'        => 'approvals@example.test',
            'presshub_ai_approval_mailbox_password'        => 's3cret',
            'presshub_ai_approval_mailbox_smtp_host'       => 'smtp.approval.test',
            'presshub_ai_approval_mailbox_smtp_port'       => 587,
            'presshub_ai_approval_mailbox_smtp_encryption' => 'tls',
            'presshub_ai_approval_mailbox_sent_folder'     => 'Sent',
        ];
    }
}
