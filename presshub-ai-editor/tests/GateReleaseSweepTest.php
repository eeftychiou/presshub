<?php
/**
 * GateReleaseSweepTest — the QA gate release runs as its own cron step and a
 * sweep releases automated posts left pending with a target status and no
 * review (2.143.4, #483).
 *
 * On 24/12/2026 the morning brief was saved as Pending with
 * _presshub_gate_target_status = publish, and the generation request ended
 * before PressHub_AI_Publish_Gate::release() ran. The brief waited on the
 * Held by QA page until an editor published it by hand.
 *
 * Covers:
 *   1. Saving a briefing post queues its gate release as its own cron step;
 *      the step runs release() and publishes (or holds) the post.
 *   2. With split steps off the gate still runs inline (fallback).
 *   3. A release step for a missing or non-briefing post does nothing.
 *   4. The sweep releases a briefing or podcast post that kept a target
 *      status with no review for the delay, with a WARNING.
 *   5. The sweep leaves alone a fresh post, a reviewed (held) post, a post
 *      that is not a briefing/podcast, and a post with no target status.
 *   6. The throttled entry point runs in cron only once per lock window.
 *   7. Wiring: hooks, uninstall transient cleanup.
 */

// A tiny meta_query evaluator so the sweep's real query is exercised against
// the stubbed post/meta stores.
$GLOBALS['GRS_GET_POSTS_CALLS'] = [];
function grs_meta_query_match( int $post_id, array $mq ): bool {
    $relation = strtoupper( (string) ( $mq['relation'] ?? 'AND' ) );
    $results  = [];
    foreach ( $mq as $key => $clause ) {
        if ( 'relation' === $key || ! is_array( $clause ) ) {
            continue;
        }
        if ( isset( $clause[0] ) && is_array( $clause[0] ) ) {
            $results[] = grs_meta_query_match( $post_id, $clause );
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
        $GLOBALS['GRS_GET_POSTS_CALLS'][] = $args;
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
            if ( ! empty( $args['meta_query'] ) && is_array( $args['meta_query'] ) && ! grs_meta_query_match( (int) $id, $args['meta_query'] ) ) {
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

$failures = 0;
$checks   = 0;
function grs_check( $label, $condition ) {
    global $failures, $checks;
    $checks++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}

$log_file = sys_get_temp_dir() . '/presshub-grs-log-' . uniqid() . '.log';
PressHub_AI_Logger::set_log_file_path( $log_file );
$GLOBALS['GRS_LOG_FILE'] = $log_file;

function grs_reply( array $reply ): void {
    $GLOBALS['GRS_AI_CALLS'] = 0;
    $GLOBALS['CAPTURE_FILTER'] = function () use ( $reply ) {
        $GLOBALS['GRS_AI_CALLS']++;
        return [
            'response' => [ 'code' => 200 ],
            'body'     => json_encode( [ 'choices' => [ [ 'message' => [ 'content' => json_encode( $reply ) ] ] ] ] ),
        ];
    };
}

function grs_reset( array $options = [] ): void {
    global $wpdb;
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_configured_providers'                => presshub_test_provider_keys( 'mock-key' ),
        'presshub_ai_qa_enabled'                          => 1,
        'presshub_ai_qa_include_briefings'                => 1,
        'presshub_ai_qa_include_podcasts'                 => 1,
        'presshub_ai_qa_notify_editor'                    => 0,
        'presshub_ai_seo_review_enabled'                  => 0,
        'presshub_ai_seo_auto_enabled'                    => 0,
        'presshub_ai_briefing_seo_enhance_enabled'        => 0,
        'presshub_ai_briefing_text_status'                => 'publish',
        'presshub_ai_briefing_featured_image_source'      => 'pool',
        'presshub_ai_briefing_featured_image_ids_morning' => '',
        'presshub_ai_briefing_featured_image_ids_noon'    => '',
        'presshub_ai_image_feature_enabled'               => 0,
        'presshub_ai_memory_enabled'                      => 0,
        'gmt_offset'                                      => 0,
    ], $options );
    $GLOBALS['POST_META_STORE']      = [];
    $GLOBALS['POSTS_STORE']          = [];
    $GLOBALS['SCHEDULED_EVENTS']     = [];
    $GLOBALS['NEXT_SCHEDULED']       = [];
    $GLOBALS['TRANSIENT_STORE']      = [];
    $GLOBALS['WP_DOING_CRON']        = false;
    $GLOBALS['GET_POSTS_RESULT']     = [];
    $GLOBALS['GRS_GET_POSTS_CALLS']  = [];
    $GLOBALS['CAPTURE_FILTER']       = null;
    $GLOBALS['CAPTURED_REQUESTS']    = [];
    $GLOBALS['GRS_AI_CALLS']         = 0;
    $GLOBALS['WP_INSERT_POST_COUNTER'] = 100;
    $GLOBALS['WP_UPDATE_POST_CALLS'] = 0;
    $GLOBALS['POST_STATUSES']        = [];
    $GLOBALS['presshub_ai_pending_steps_lock_depth'] = 0;
    $wpdb->tables                    = [];
    $wpdb->auto_increments           = [];
    delete_transient( 'presshub_ai_gate_release_sweep_lock' );
    PressHub_AI_QA_Review_Store::create_table();
    file_put_contents( $GLOBALS['GRS_LOG_FILE'], '' );
}

function grs_log(): string {
    return (string) file_get_contents( $GLOBALS['GRS_LOG_FILE'] );
}

function grs_post( int $id, string $type, string $edition, string $saved_at, array $meta = [], string $status = 'pending' ): void {
    $GLOBALS['POSTS_STORE'][ $id ] = [
        'ID'            => $id,
        'post_title'    => 'Briefing ' . $id,
        'post_content'  => '<p>Κείμενο ειδήσεων για τη σημερινή ενημέρωση ' . $id . '.</p>',
        'post_excerpt'  => 'Περίληψη για τη σημερινή ενημέρωση ' . $id . '.',
        'post_type'     => 'post',
        'post_status'   => $status,
        'post_author'   => 0,
        'post_date'     => $saved_at,
        'post_date_gmt' => '0000-00-00 00:00:00',
    ];
    $GLOBALS['POST_META_STORE'][ $id ] = array_merge( [
        '_presshub_briefing_date'                        => substr( $saved_at, 0, 10 ),
        '_presshub_briefing_type'                        => $type,
        '_presshub_briefing_edition'                     => $edition,
        PressHub_AI_Publish_Gate::META_TARGET_STATUS     => 'publish',
    ], $meta );
}

function grs_events_for_step( int $post_id ): array {
    return array_values( array_filter( (array) $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) use ( $post_id ) {
        return 'presshub_ai_run_briefing_step' === ( $e['hook'] ?? '' )
            && 'release:' . $post_id === (string) ( $e['args'][2] ?? '' );
    } ) );
}

$clean = [ 'score' => 90, 'feedback' => 'Καλό.', 'libel_risk' => 'Low', 'legal_concerns' => 'None identified', 'legal_issues' => [] ];
function grs_has_release_step(): bool { return defined( 'PressHub_AI_Publish_Gate::STEP_PREFIX' ); }

// =========================================================================
// 1. Saving a briefing queues release as its own step; the step releases it
// =========================================================================
grs_reset();
grs_reply( $clean );
$curator = new PressHub_AI_News_Curator();
$post_id = $curator->create_wordpress_post( '<h1>Σημερινή Είδηση</h1><p>Αναλυτικό κείμενο της πρωινής ενημέρωσης.</p>', '2026-12-24', 'Σημερινή Είδηση', 'morning' );
grs_check( 'save: briefing post created', is_int( $post_id ) && $post_id > 0 );
$events = grs_events_for_step( (int) $post_id );
grs_check( 'save: the gate release is queued as its own cron step', 1 === count( $events ) && [ '2026-12-24', 'morning', 'release:' . $post_id, 0 ] === array_values( (array) $events[0]['args'] ) );
grs_check( 'save: the generation request does not run the gate inline', 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && 'publish' === get_post_meta( $post_id, PressHub_AI_Publish_Gate::META_TARGET_STATUS, true ) && 0 === $GLOBALS['GRS_AI_CALLS'] && ! is_array( get_post_meta( $post_id, PressHub_AI_Publish_Gate::META_REVIEW, true ) ) );
grs_check( 'save: the release step is recorded as a pending briefing step', isset( get_option( PRESSHUB_AI_PENDING_STEPS_OPTION, [] )[ '2026-12-24|morning|' . 'release:' . $post_id . '|0' ] ) );
grs_check( 'release step: the handler supports release:<post_id> steps', grs_has_release_step() );

if ( grs_has_release_step() && 1 === count( $events ) ) {
    // Simulate the separate cron request: the generation request has ended.
    file_put_contents( $log_file, '' );
    $GLOBALS['CAPTURED_REQUESTS'] = [];
    $result = presshub_ai_execute_briefing_step( '2026-12-24', 'morning', 'release:' . $post_id, 0 );
    grs_check( 'step: the release step returns the gate result', is_array( $result ) && 'pass' === ( $result['verdict'] ?? '' ) && 'briefing' === ( $result['context'] ?? '' ) );
    grs_check( 'step: the brief is published and its target cleared', 'publish' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && '' === (string) get_post_meta( $post_id, PressHub_AI_Publish_Gate::META_TARGET_STATUS, true ) );
    $review = get_post_meta( $post_id, PressHub_AI_Publish_Gate::META_REVIEW, true );
    grs_check( 'step: the QA review is saved in post meta', is_array( $review ) && 'pass' === ( $review['verdict'] ?? '' ) && 'briefing' === ( $review['context'] ?? '' ) );
    grs_check( 'step: the pending briefing step is cleared', ! isset( get_option( PRESSHUB_AI_PENDING_STEPS_OPTION, [] )[ '2026-12-24|morning|' . 'release:' . $post_id . '|0' ] ) );
    grs_check( 'step: the log shows the release step ran', false !== strpos( grs_log(), '[INFO]' ) && false !== strpos( grs_log(), 'QA gate review (briefing_morning) for post #' . $post_id . ': PASS' ) );

    // A held verdict still saves its review and keeps the post pending.
    grs_reset();
    grs_reply( array_merge( $clean, [ 'score' => 40 ] ) );
    $post_id = $curator->create_wordpress_post( '<p>Κείμενο που δεν περνά.</p>', '2026-12-24', 'Αδύναμο', 'morning' );
    presshub_ai_execute_briefing_step( '2026-12-24', 'morning', 'release:' . $post_id, 0 );
    $review = get_post_meta( $post_id, PressHub_AI_Publish_Gate::META_REVIEW, true );
    grs_check( 'step: a held brief stays pending with its review', 'pending' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && is_array( $review ) && 'hold' === ( $review['verdict'] ?? '' ) );
} else {
    grs_check( 'step: the queued release step could run', false );
}

// =========================================================================
// 2. Split steps off: the gate runs inline as before (fallback branch)
// =========================================================================
grs_reset();
grs_reply( $clean );
add_filter( 'presshub_ai_briefing_split_steps', '__return_false' );
$post_id = $curator->create_wordpress_post( '<p>Κείμενο χωρίς split steps.</p>', '2026-12-24', 'Άμεση έκδοση', 'noon' );
remove_all_filters( 'presshub_ai_briefing_split_steps' );
grs_check( 'fallback: with split steps off no release step is queued', [] === grs_events_for_step( (int) $post_id ) );
grs_check( 'fallback: the gate runs inline and publishes the brief', 'publish' === ( $GLOBALS['POSTS_STORE'][ $post_id ]['post_status'] ?? '' ) && '' === (string) get_post_meta( $post_id, PressHub_AI_Publish_Gate::META_TARGET_STATUS, true ) && is_array( get_post_meta( $post_id, PressHub_AI_Publish_Gate::META_REVIEW, true ) ) );

// =========================================================================
// 3. A release step for a missing or non-briefing post does nothing
// =========================================================================
grs_reset();
grs_reply( $clean );
file_put_contents( $log_file, '' );
if ( grs_has_release_step() ) {
    $missing = presshub_ai_execute_briefing_step( '2026-12-24', 'morning', 'release:999999', 0 );
    grs_check( 'guard: a missing post is skipped without an AI call', null === $missing && 0 === $GLOBALS['GRS_AI_CALLS'] );
    $GLOBALS['POSTS_STORE'][ 8801 ] = [ 'ID' => 8801, 'post_title' => 'Article', 'post_content' => '<p>Κείμενο άρθρου.</p>', 'post_excerpt' => '', 'post_type' => 'post', 'post_status' => 'pending', 'post_author' => 0 ];
    $GLOBALS['POST_META_STORE'][ 8801 ] = [ PressHub_AI_Publish_Gate::META_TARGET_STATUS => 'publish' ];
    $other = presshub_ai_execute_briefing_step( '2026-12-24', 'morning', 'release:8801', 0 );
    grs_check( 'guard: a non-briefing post is skipped without an AI call', null === $other && 0 === $GLOBALS['GRS_AI_CALLS'] && 'pending' === $GLOBALS['POSTS_STORE'][8801]['post_status'] );
} else {
    grs_check( 'guard: release steps are supported', false );
}

// =========================================================================
// 4. Sweep releases an old briefing / podcast with a target and no review
// =========================================================================
$has_sweep = function_exists( 'presshub_ai_sweep_unreleased_gates' );
grs_check( 'sweep: the gate release sweep exists', $has_sweep );
if ( $has_sweep ) {
    grs_reset();
    grs_reply( $clean );
    $now = 1798003200; // 2026-12-23 08:00:00 UTC
    grs_post( 7001, 'text', 'morning', gmdate( 'Y-m-d H:i:s', $now - 16 * 60 ) );
    grs_post( 7002, 'podcast', 'noon', gmdate( 'Y-m-d H:i:s', $now - 20 * 60 ) );
    grs_post( 7003, 'text', 'morning', gmdate( 'Y-m-d H:i:s', $now - 5 * 60 ) ); // too fresh
    grs_post( 7004, 'text', 'morning', gmdate( 'Y-m-d H:i:s', $now - 60 * 60 ), [ PressHub_AI_Publish_Gate::META_REVIEW => [ 'verdict' => 'hold', 'context' => 'briefing' ] ] );
    grs_post( 7005, 'text', 'morning', gmdate( 'Y-m-d H:i:s', $now - 60 * 60 ), [ '_presshub_briefing_type' => 'other' ] );
    grs_post( 7006, 'text', 'morning', gmdate( 'Y-m-d H:i:s', $now - 60 * 60 ), [ PressHub_AI_Publish_Gate::META_TARGET_STATUS => '' ] );
    $GLOBALS['POSTS_STORE'][ 7007 ] = [ 'ID' => 7007, 'post_title' => 'Article', 'post_content' => '<p>Κείμενο άρθρου.</p>', 'post_excerpt' => '', 'post_type' => 'post', 'post_status' => 'pending', 'post_author' => 0, 'post_date' => gmdate( 'Y-m-d H:i:s', $now - 60 * 60 ), 'post_date_gmt' => '0000-00-00 00:00:00' ];
    $GLOBALS['POST_META_STORE'][ 7007 ] = [ PressHub_AI_Publish_Gate::META_TARGET_STATUS => 'publish' ];

    $picked = presshub_ai_sweep_unreleased_gates( $now );
    grs_check( 'sweep: default delay is 15 minutes', 900 === presshub_ai_gate_release_sweep_delay_sec() );
    grs_check( 'sweep: picks up only the old unreviewed briefing and podcast', 2 === $picked );
    grs_check( 'sweep: the briefing is published and its target cleared', 'publish' === $GLOBALS['POSTS_STORE'][7001]['post_status'] && '' === (string) get_post_meta( 7001, PressHub_AI_Publish_Gate::META_TARGET_STATUS, true ) && is_array( get_post_meta( 7001, PressHub_AI_Publish_Gate::META_REVIEW, true ) ) );
    grs_check( 'sweep: the podcast is published and its target cleared', 'publish' === $GLOBALS['POSTS_STORE'][7002]['post_status'] && '' === (string) get_post_meta( 7002, PressHub_AI_Publish_Gate::META_TARGET_STATUS, true ) );
    $pod_log = grs_log();
    grs_check( 'sweep: the warning names the post and the 15 minute window', false !== strpos( $pod_log, '[WARNING]' ) && false !== strpos( $pod_log, 'QA gate release for briefing post #7001 did not run within 15 minutes of saving; running it now.' ) && false !== strpos( $pod_log, 'QA gate release for podcast post #7002 did not run within 15 minutes of saving; running it now.' ) );
    grs_check( 'sweep: the release itself logs the QA verdicts', false !== strpos( $pod_log, 'QA gate review (briefing_morning) for post #7001: PASS' ) && false !== strpos( $pod_log, 'QA gate review (podcast_noon) for post #7002: PASS' ) );
    grs_check( 'sweep: the fresh post is left pending', 'pending' === $GLOBALS['POSTS_STORE'][7003]['post_status'] && '' === (string) get_post_meta( 7003, PressHub_AI_Publish_Gate::META_REVIEW, true ) );
    grs_check( 'sweep: an already reviewed post is left alone', 'pending' === $GLOBALS['POSTS_STORE'][7004]['post_status'] && 'hold' === ( get_post_meta( 7004, PressHub_AI_Publish_Gate::META_REVIEW, true )['verdict'] ?? '' ) );
    grs_check( 'sweep: a non-briefing post and a post with no target are left alone', 'pending' === $GLOBALS['POSTS_STORE'][7007]['post_status'] && '' === (string) get_post_meta( 7007, PressHub_AI_Publish_Gate::META_REVIEW, true ) && 'pending' === $GLOBALS['POSTS_STORE'][7006]['post_status'] && '' === (string) get_post_meta( 7005, PressHub_AI_Publish_Gate::META_REVIEW, true ) );

    // The delay is filterable (and never below a minute).
    grs_reset();
    grs_reply( $clean );
    grs_post( 7010, 'text', 'morning', gmdate( 'Y-m-d H:i:s', time() - 30 ) );
    add_filter( 'presshub_ai_gate_release_sweep_delay_sec', static function () { return 10; } );
    grs_check( 'sweep: a delay under a minute is clamped to 60 seconds', 60 === presshub_ai_gate_release_sweep_delay_sec() );
    remove_all_filters( 'presshub_ai_gate_release_sweep_delay_sec' );
    grs_check( 'sweep: a 30 second old post is not picked up at the clamped delay', 0 === presshub_ai_sweep_unreleased_gates( time() ) );

    // An error verdict still saves its review (the brief is held, not lost).
    grs_reset();
    $GLOBALS['OPTIONS_STORE']['presshub_ai_configured_providers'] = [];
    $GLOBALS['CAPTURE_FILTER'] = null;
    grs_post( 7011, 'text', 'morning', gmdate( 'Y-m-d H:i:s', $now - 30 * 60 ) );
    file_put_contents( $log_file, '' );
    $picked = presshub_ai_sweep_unreleased_gates( $now );
    $err_review = get_post_meta( 7011, PressHub_AI_Publish_Gate::META_REVIEW, true );
    grs_check( 'sweep: a review that cannot run is picked up and still saves an error review', 1 === $picked && 'pending' === $GLOBALS['POSTS_STORE'][7011]['post_status'] && is_array( $err_review ) && 'error' === ( $err_review['verdict'] ?? '' ) && false !== strpos( grs_log(), 'QA gate review (briefing_morning) for post #7011: ERROR' ) );

    // =========================================================================
    // 6. Throttled entry point
    // =========================================================================
    grs_reset();
    grs_reply( $clean );
    grs_post( 7020, 'text', 'morning', gmdate( 'Y-m-d H:i:s', time() - 20 * 60 ) );
    grs_check( 'entry: not run in a front-end request', 0 === presshub_ai_maybe_sweep_unreleased_gates() && 'pending' === $GLOBALS['POSTS_STORE'][7020]['post_status'] );
    $GLOBALS['WP_DOING_CRON'] = true;
    grs_check( 'entry: runs in a cron request', 1 === presshub_ai_maybe_sweep_unreleased_gates() && 'publish' === $GLOBALS['POSTS_STORE'][7020]['post_status'] );
    grs_post( 7021, 'text', 'noon', gmdate( 'Y-m-d H:i:s', time() - 20 * 60 ) );
    grs_check( 'entry: a second call inside the lock window does nothing', 0 === presshub_ai_maybe_sweep_unreleased_gates() && 'pending' === $GLOBALS['POSTS_STORE'][7021]['post_status'] );
}

// =========================================================================
// 7. Wiring
// =========================================================================
grs_check( 'wiring: the sweep runs on init and admin_init', false !== has_action( 'init', 'presshub_ai_maybe_sweep_unreleased_gates' ) && false !== has_action( 'admin_init', 'presshub_ai_maybe_sweep_unreleased_gates' ) );
grs_check( 'wiring: a release step is queued on the briefing step hook', has_action( 'presshub_ai_run_briefing_step', 'presshub_ai_execute_briefing_step' ) !== false || ! empty( $GLOBALS['ACTIONS']['presshub_ai_run_briefing_step'] ) );
$uninstall = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
grs_check( 'wiring: uninstall clears the gate sweep lock transient', false !== strpos( $uninstall, "'presshub_ai_gate_release_sweep_lock'" ) );

@unlink( $log_file );

if ( $failures > 0 ) {
    fwrite( STDERR, "{$failures} of {$checks} checks failed\n" );
    exit( 1 );
}
echo "OK ({$checks} checks)\n";
