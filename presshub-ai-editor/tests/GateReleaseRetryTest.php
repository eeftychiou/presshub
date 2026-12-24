<?php
/**
 * GateReleaseRetryTest — bounded retries with backoff and a per-post lock for
 * the QA gate release sweep (#490, 2.143.5).
 *
 * On a failing release (the request is cut off before it writes a review),
 * the #483 sweep used to call release() again every two minutes forever, with
 * overlapping requests. The sweep now stores per-post attempts and the last
 * attempt time, backs off, skips a post while its release may still be
 * running, and stops after the configured number of attempts with an ERROR log
 * and a held error review + editor alert.
 *
 * Covers:
 *   1. Settings: maximum attempts and backoff defaults, clamps and getters.
 *   2. A release that never writes a review is called at most N times, with
 *      backoff and the per-post lock between attempts.
 *   3. Two sweep passes inside the per-post lock window call release() once.
 *   4. After the last attempt the post stays Pending with an error review,
 *      an ERROR log and the editor alert; no further sweeps call release().
 *   5. A killed last attempt is finalised after the lock window without
 *      calling release() again.
 *   6. The normal path (first sweep succeeds) still publishes and saves the
 *      review.
 */

$GLOBALS['GRT_GET_POSTS_CALLS'] = [];
function grt_meta_query_match( int $post_id, array $mq ): bool {
    $relation = strtoupper( (string) ( $mq['relation'] ?? 'AND' ) );
    $results  = [];
    foreach ( $mq as $key => $clause ) {
        if ( 'relation' === $key || ! is_array( $clause ) ) {
            continue;
        }
        if ( isset( $clause[0] ) && is_array( $clause[0] ) ) {
            $results[] = grt_meta_query_match( $post_id, $clause );
            continue;
        }
        $mkey    = (string) ( $clause['key'] ?? '' );
        $compare = strtoupper( (string) ( $clause['compare'] ?? '=' ) );
        $metas   = $GLOBALS['POST_META_STORE'][ $post_id ] ?? [];
        $exists  = is_array( $metas ) && array_key_exists( $mkey, $metas );
        $value   = $exists ? $metas[ $mkey ] : null;
        if ( 'EXISTS' === $compare ) {
            $results[] = $exists;
        } elseif ( 'NOT EXISTS' === $compare ) {
            $results[] = ! $exists;
        } elseif ( 'IN' === $compare ) {
            $results[] = $exists && in_array( (string) $value, array_map( 'strval', (array) ( $clause['value'] ?? [] ) ), true );
        } elseif ( 'NOT IN' === $compare ) {
            $results[] = ! $exists || ! in_array( (string) $value, array_map( 'strval', (array) ( $clause['value'] ?? [] ) ), true );
        } else {
            $results[] = $exists && (string) $value === (string) ( $clause['value'] ?? '' );
        }
    }
    return 'OR' === $relation ? in_array( true, $results, true ) : ! in_array( false, $results, true );
}
if ( ! function_exists( 'get_posts' ) ) {
    function get_posts( $args = [] ) {
        $GLOBALS['GRT_GET_POSTS_CALLS'][] = $args;
        $args     = is_array( $args ) ? $args : [];
        $out      = [];
        $type     = (string) ( $args['post_type'] ?? 'post' );
        $statuses = $args['post_status'] ?? 'publish';
        $statuses = is_array( $statuses ) ? $statuses : [ $statuses ];
        if ( in_array( 'any', $statuses, true ) ) {
            $statuses = [ 'publish', 'pending', 'draft', 'future', 'private' ];
        }
        $limit = (int) ( $args['posts_per_page'] ?? 5 );
        foreach ( ( $GLOBALS['POSTS_STORE'] ?? [] ) as $id => $post ) {
            if ( (string) ( $post['post_type'] ?? 'post' ) !== $type ) {
                continue;
            }
            if ( ! in_array( (string) ( $post['post_status'] ?? '' ), $statuses, true ) ) {
                continue;
            }
            if ( ! empty( $args['post__in'] ) && ! in_array( (int) $id, array_map( 'intval', (array) $args['post__in'] ), true ) ) {
                continue;
            }
            if ( ! empty( $args['meta_query'] ) && is_array( $args['meta_query'] ) && ! grt_meta_query_match( (int) $id, $args['meta_query'] ) ) {
                continue;
            }
            $out[] = $id;
            if ( $limit > 0 && count( $out ) >= $limit ) {
                break;
            }
        }
        if ( 'ids' !== ( $args['fields'] ?? '' ) ) {
            return array_map( 'get_post', $out );
        }
        return $out;
    }
}

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
if ( ! function_exists( 'delete_post_meta' ) ) {
    function delete_post_meta( $post_id, $key, $value = '' ) {
        unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] );
        return true;
    }
}
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

class Grt_Failing_Gate extends PressHub_AI_Publish_Gate {
    public static $calls = [];
    /** Simulate a request cut off before release() writes a review. */
    public static function release( int $post_id, string $context, string $trigger, array $opts = [] ): ?array {
        self::$calls[] = [ 'post_id' => $post_id, 'context' => $context, 'trigger' => $trigger ];
        return null;
    }
}

$failures = 0;
$checks   = 0;
function grt_check( $label, $condition ) {
    global $failures, $checks;
    $checks++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}

$log_file = sys_get_temp_dir() . '/presshub-grt-log-' . uniqid() . '.log';
PressHub_AI_Logger::set_log_file_path( $log_file );
$GLOBALS['GRT_LOG_FILE'] = $log_file;
$GLOBALS['GRT_MAILS']    = [];

function grt_reply( array $reply ): void {
    $GLOBALS['CAPTURE_FILTER'] = function () use ( $reply ) {
        return [
            'response' => [ 'code' => 200 ],
            'body'     => json_encode( [ 'choices' => [ [ 'message' => [ 'content' => json_encode( $reply ) ] ] ] ] ),
        ];
    };
}

function grt_reset( array $options = [] ): void {
    global $wpdb;
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_configured_providers'           => presshub_test_provider_keys( 'mock-key' ),
        'presshub_ai_qa_enabled'                     => 1,
        'presshub_ai_qa_include_briefings'           => 1,
        'presshub_ai_qa_include_podcasts'            => 1,
        'presshub_ai_qa_notify_editor'               => 1,
        'presshub_ai_qa_editor_email'                => 'qa-editor@example.test',
        'admin_email'                                => 'admin@example.test',
        'presshub_ai_seo_review_enabled'             => 0,
        'presshub_ai_seo_auto_enabled'               => 0,
        'presshub_ai_briefing_seo_enhance_enabled'   => 0,
        'presshub_ai_briefing_text_status'           => 'publish',
        'presshub_ai_briefing_featured_image_source' => 'pool',
        'presshub_ai_briefing_featured_image_ids_morning' => '',
        'presshub_ai_briefing_featured_image_ids_noon'    => '',
        'presshub_ai_image_feature_enabled'          => 0,
        'presshub_ai_memory_enabled'                 => 0,
        'presshub_ai_gemini_flex_wait'               => 30,
        'presshub_ai_gemini_batch_wait'              => 60,
        'presshub_ai_gate_release_sweep_max_attempts' => 3,
        'presshub_ai_gate_release_sweep_backoff_min'  => 2,
        'gmt_offset'                                 => 0,
    ], $options );
    $GLOBALS['POST_META_STORE']       = [];
    $GLOBALS['POSTS_STORE']           = [];
    $GLOBALS['SCHEDULED_EVENTS']      = [];
    $GLOBALS['NEXT_SCHEDULED']        = [];
    $GLOBALS['TRANSIENT_STORE']       = [];
    $GLOBALS['WP_DOING_CRON']         = false;
    $GLOBALS['GET_POSTS_RESULT']      = [];
    $GLOBALS['GRT_GET_POSTS_CALLS']   = [];
    $GLOBALS['CAPTURE_FILTER']        = null;
    $GLOBALS['CAPTURED_REQUESTS']     = [];
    $GLOBALS['GRT_MAILS']             = [];
    $GLOBALS['GRT_LOG_FILE']          = $GLOBALS['GRT_LOG_FILE'] ?? $log_file;
    $GLOBALS['MOCK_WP_MAIL_CB']       = static function ( $to, $subject, $message, $headers ) {
        $GLOBALS['GRT_MAILS'][] = [ 'to' => $to, 'subject' => $subject, 'message' => $message ];
        return true;
    };
    $GLOBALS['WP_UPDATE_POST_CALLS']  = 0;
    $GLOBALS['POST_STATUSES']         = [];
    $wpdb->tables                     = [];
    $wpdb->auto_increments            = [];
    Grt_Failing_Gate::$calls          = [];
    delete_transient( 'presshub_ai_gate_release_sweep_lock' );
    delete_transient( 'presshub_ai_qa_held_count' );
    PressHub_AI_QA_Review_Store::create_table();
    file_put_contents( $GLOBALS['GRT_LOG_FILE'], '' );
}

function grt_log(): string {
    return (string) file_get_contents( $GLOBALS['GRT_LOG_FILE'] );
}

function grt_brief( int $id, string $saved_at ): void {
    $GLOBALS['POSTS_STORE'][ $id ] = [
        'ID'            => $id,
        'post_title'    => 'Briefing ' . $id,
        'post_content'  => '<p>Κείμενο ειδήσεων για τη σημερινή ενημέρωση ' . $id . '.</p>',
        'post_excerpt'  => 'Περίληψη για τη σημερινή ενημέρωση ' . $id . '.',
        'post_type'     => 'post',
        'post_status'   => 'pending',
        'post_author'   => 0,
        'post_date'     => $saved_at,
        'post_date_gmt' => '0000-00-00 00:00:00',
    ];
    $GLOBALS['POST_META_STORE'][ $id ] = [
        '_presshub_briefing_date'                    => substr( $saved_at, 0, 10 ),
        '_presshub_briefing_type'                    => 'text',
        '_presshub_briefing_edition'                 => 'morning',
        PressHub_AI_Publish_Gate::META_TARGET_STATUS => 'publish',
    ];
}

// =========================================================================
// 1. Settings: defaults, clamps and getters
// =========================================================================
$has_settings = method_exists( 'PressHub_AI_Settings_Storage', 'get_gate_release_sweep_max_attempts' )
    && method_exists( 'PressHub_AI_Settings_Storage', 'get_gate_release_sweep_backoff_min' );
grt_check( 'settings: maximum attempts and backoff settings exist', $has_settings );
if ( $has_settings ) {
    grt_reset( [ 'presshub_ai_gate_release_sweep_max_attempts' => null, 'presshub_ai_gate_release_sweep_backoff_min' => null ] );
    unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_gate_release_sweep_max_attempts'], $GLOBALS['OPTIONS_STORE']['presshub_ai_gate_release_sweep_backoff_min'] );
    grt_check( 'settings: defaults are 3 attempts and 15 minutes', 3 === PressHub_AI_Settings_Storage::get_gate_release_sweep_max_attempts() && 15 === PressHub_AI_Settings_Storage::get_gate_release_sweep_backoff_min() );
    grt_check( 'settings: maximum attempts is clamped to 1 - 10', 1 === PressHub_AI_Settings_Storage::sanitize_gate_release_sweep_max_attempts( 0 ) && 1 === PressHub_AI_Settings_Storage::sanitize_gate_release_sweep_max_attempts( -4 ) && 10 === PressHub_AI_Settings_Storage::sanitize_gate_release_sweep_max_attempts( 50 ) && 3 === PressHub_AI_Settings_Storage::sanitize_gate_release_sweep_max_attempts( '' ) );
    grt_check( 'settings: backoff is clamped to 1 - 120 minutes', 1 === PressHub_AI_Settings_Storage::sanitize_gate_release_sweep_backoff_min( 0 ) && 120 === PressHub_AI_Settings_Storage::sanitize_gate_release_sweep_backoff_min( 999 ) && 15 === PressHub_AI_Settings_Storage::sanitize_gate_release_sweep_backoff_min( 'nonsense' ) );
    grt_check( 'settings: a stored value is read through the getters', 7 === ( static function () {
        $GLOBALS['OPTIONS_STORE']['presshub_ai_gate_release_sweep_max_attempts'] = 7;
        $GLOBALS['OPTIONS_STORE']['presshub_ai_gate_release_sweep_backoff_min']  = 42;
        return PressHub_AI_Settings_Storage::get_gate_release_sweep_max_attempts() === 7 && PressHub_AI_Settings_Storage::get_gate_release_sweep_backoff_min() === 42 ? 7 : 0;
    } )() );
    grt_check( 'settings: the per-post lock is Flex/Batch wait plus the 60 s margin', method_exists( 'PressHub_AI_Publish_Gate', 'release_lock_window_sec' ) && 1020 === ( static function () {
        $GLOBALS['OPTIONS_STORE']['presshub_ai_gemini_flex_wait']  = 960;
        $GLOBALS['OPTIONS_STORE']['presshub_ai_gemini_batch_wait'] = 900;
        return PressHub_AI_Publish_Gate::release_lock_window_sec();
    } )() );
}

// =========================================================================
// 2 + 3 + 4. Failing release: lock, backoff, cap, error log and alert
// =========================================================================
grt_reset();
grt_reply( [ 'score' => 90, 'feedback' => 'ok', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'legal_issues' => [] ] );
$t0 = 1798003200;
grt_brief( 7101, gmdate( 'Y-m-d H:i:s', $t0 ) );

grt_check( 'retry: nothing runs before the initial 15 minute delay', 0 === Grt_Failing_Gate::sweep_unreleased( $t0 + 899 ) && [] === Grt_Failing_Gate::$calls );
$t1 = $t0 + 900;
$picked = Grt_Failing_Gate::sweep_unreleased( $t1 );
grt_check( 'retry: the first sweep calls release() once and records attempt 1', 1 === $picked && 1 === count( Grt_Failing_Gate::$calls ) && 1 === (int) get_post_meta( 7101, '_presshub_gate_release_attempts', true ) && $t1 === (int) get_post_meta( 7101, '_presshub_gate_release_last_try', true ) );

// Two sweep passes inside the per-post lock / backoff window call release() only once.
$picked = Grt_Failing_Gate::sweep_unreleased( $t1 + 119 );
grt_check( 'retry: a second pass inside the lock window does not call release() again', 0 === $picked && 1 === count( Grt_Failing_Gate::$calls ) && 1 === (int) get_post_meta( 7101, '_presshub_gate_release_attempts', true ) && $t1 === (int) get_post_meta( 7101, '_presshub_gate_release_last_try', true ) );

$t2 = $t1 + 120;
$picked = Grt_Failing_Gate::sweep_unreleased( $t2 );
grt_check( 'retry: after the lock/backoff window attempt 2 runs', 1 === $picked && 2 === count( Grt_Failing_Gate::$calls ) && 2 === (int) get_post_meta( 7101, '_presshub_gate_release_attempts', true ) && $t2 === (int) get_post_meta( 7101, '_presshub_gate_release_last_try', true ) );

// The next wait doubles (backoff 2 * 2 = 4 minutes = 240 s; lock is 120 s).
$picked = Grt_Failing_Gate::sweep_unreleased( $t2 + 239 );
grt_check( 'retry: the backoff doubles between attempts (skipped at 239 s)', 0 === $picked && 2 === count( Grt_Failing_Gate::$calls ) && 2 === (int) get_post_meta( 7101, '_presshub_gate_release_attempts', true ) );

$t3 = $t2 + 240;
$picked = Grt_Failing_Gate::sweep_unreleased( $t3 );
$review = get_post_meta( 7101, PressHub_AI_Publish_Gate::META_REVIEW, true );
grt_check( 'retry: attempt 3 is the cap and release() is called exactly 3 times', 1 === $picked && 3 === count( Grt_Failing_Gate::$calls ) && 3 === (int) get_post_meta( 7101, '_presshub_gate_release_attempts', true ) );
grt_check( 'retry: after the cap the post stays Pending with an error review holding it', 'pending' === $GLOBALS['POSTS_STORE'][7101]['post_status'] && 'publish' === get_post_meta( 7101, PressHub_AI_Publish_Gate::META_TARGET_STATUS, true ) && is_array( $review ) && 'error' === ( $review['verdict'] ?? '' ) && PressHub_AI_Publish_Gate::holds( $review ) );
grt_check( 'retry: the final error review matches the post hash so Publish anyway works', is_array( $review ) && PressHub_AI_Publish_Gate::input_hash_for_post( get_post( 7101 ), 'briefing' ) === ( $review['content_hash'] ?? '' ) );
$log = grt_log();
grt_check( 'retry: the stop is logged at ERROR with the failure count', false !== strpos( $log, '[ERROR]' ) && false !== strpos( $log, 'QA gate release for briefing post #7101 stopped after 3 attempts' ) && false !== strpos( $log, 'QA release failed 3 times; publish or review by hand.' ) );
grt_check( 'retry: the editor alert email is sent once with the failure text', 1 === count( $GLOBALS['GRT_MAILS'] ) && 'qa-editor@example.test' === ( $GLOBALS['GRT_MAILS'][0]['to'] ?? '' ) && false !== strpos( (string) ( $GLOBALS['GRT_MAILS'][0]['message'] ?? '' ), 'QA release failed 3 times; publish or review by hand.' ) );
grt_check( 'retry: warnings note the retry attempts', false !== strpos( $log, 'QA gate release for briefing post #7101: retry 2 of 3 after a failed release.' ) && false !== strpos( $log, 'QA gate release for briefing post #7101: retry 3 of 3 after a failed release.' ) );

// No later sweep calls release() again once the error review exists.
$picked = Grt_Failing_Gate::sweep_unreleased( $t3 + 5000 );
grt_check( 'retry: later sweeps never call release() again', 0 === $picked && 3 === count( Grt_Failing_Gate::$calls ) && 1 === count( $GLOBALS['GRT_MAILS'] ) );

// =========================================================================
// 5. A killed last attempt is finalised after the lock window
// =========================================================================
grt_reset();
grt_reply( [ 'score' => 90, 'feedback' => 'ok', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'legal_issues' => [] ] );
$now = $t0 + 5000;
grt_brief( 7102, gmdate( 'Y-m-d H:i:s', $now - 3600 ) );
update_post_meta( 7102, '_presshub_gate_release_attempts', 3 );
update_post_meta( 7102, '_presshub_gate_release_last_try', $now - 119 );
$picked = Grt_Failing_Gate::sweep_unreleased( $now );
grt_check( 'cap: a last attempt still inside the lock window is left alone', 0 === $picked && [] === Grt_Failing_Gate::$calls && ! is_array( get_post_meta( 7102, PressHub_AI_Publish_Gate::META_REVIEW, true ) ) );
$picked = Grt_Failing_Gate::sweep_unreleased( $now + 1 );
$review = get_post_meta( 7102, PressHub_AI_Publish_Gate::META_REVIEW, true );
grt_check( 'cap: after the lock window the killed release is finalised without another call', 1 === $picked && [] === Grt_Failing_Gate::$calls && is_array( $review ) && 'error' === ( $review['verdict'] ?? '' ) && 'pending' === $GLOBALS['POSTS_STORE'][7102]['post_status'] );
grt_check( 'cap: the finalisation logs an ERROR and emails the editor', false !== strpos( grt_log(), 'QA gate release for briefing post #7102 stopped after 3 attempts' ) && 1 === count( $GLOBALS['GRT_MAILS'] ) );

// =========================================================================
// 6. Normal path: the first sweep succeeds as before
// =========================================================================
grt_reset();
grt_reply( [ 'score' => 90, 'feedback' => 'ok', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'legal_issues' => [] ] );
$clean_brief_id = 7103;
grt_brief( $clean_brief_id, gmdate( 'Y-m-d H:i:s', $t0 ) );
$picked = PressHub_AI_Publish_Gate::sweep_unreleased( $t0 + 900 );
$review = get_post_meta( $clean_brief_id, PressHub_AI_Publish_Gate::META_REVIEW, true );
grt_check( 'normal: the first sweep releases and publishes once', 1 === $picked && 'publish' === $GLOBALS['POSTS_STORE'][ $clean_brief_id ]['post_status'] && '' === (string) get_post_meta( $clean_brief_id, PressHub_AI_Publish_Gate::META_TARGET_STATUS, true ) && is_array( $review ) && 'pass' === ( $review['verdict'] ?? '' ) );
grt_check( 'normal: attempt state records the one attempt', 1 === (int) get_post_meta( $clean_brief_id, '_presshub_gate_release_attempts', true ) && $t0 + 900 === (int) get_post_meta( $clean_brief_id, '_presshub_gate_release_last_try', true ) );
grt_check( 'normal: no held message or alert on success', [] === $GLOBALS['GRT_MAILS'] && false === strpos( grt_log(), '[ERROR]' ) );

@unlink( $log_file );

if ( $failures > 0 ) {
    fwrite( STDERR, "{$failures} of {$checks} checks failed\n" );
    exit( 1 );
}
echo "OK ({$checks} checks)\n";
