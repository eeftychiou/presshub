<?php
/**
 * SocialTrendingTest — Trending in Cyprus roundup post.
 *
 * Test cases:
 *   1. Settings: sanitizers (lines, hashtags, Facebook Pages, enums, clamps), map and booleans.
 *   2. Runs: disabled, not due, due; worker-only run waits; Instagram-only run publishes at once.
 *   3. Worker plan: targets (X search, TikTok searches, Facebook Pages), handed out once, re-handed after lock.
 *   4. Ingest: stale run refused, validation (platform, ids, age, URLs), canonical URLs.
 *   5. Selection: min engagement, per-platform cap, per-account cap, mixed order, recency beats size.
 *   6. Publishing: category created, daily post updated in place, new day = new post, rolling, each, draft.
 *   7. Content: embeds for X/TikTok, quotes for Instagram/Facebook, escaped text.
 *   8. Instagram Graph API: hashtag ids cached, top media mapped, errors tolerated.
 *   9. Cron tick: a run whose worker never reports is published after the wait.
 *  10. REST handlers and settings render.
 */

require_once __DIR__ . '/wp-action-wrapper.php';
require_once __DIR__ . '/wordpress-stubs.php';

defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );

$GLOBALS['TERMS'] = [];
function get_term_by( $field, $value, $taxonomy = '' ) {
    foreach ( $GLOBALS['TERMS'] as $t ) {
        if ( ( 'name' === $field && $t->name === $value ) || ( 'slug' === $field && $t->slug === $value ) ) {
            return $t;
        }
    }
    return false;
}
function wp_insert_term( $name, $taxonomy, $args = [] ) {
    $id = 500 + count( $GLOBALS['TERMS'] );
    $GLOBALS['TERMS'][] = (object) [ 'term_id' => $id, 'name' => $name, 'slug' => $args['slug'] ?? $name ];
    return [ 'term_id' => $id, 'term_taxonomy_id' => $id ];
}
function get_users( $args = [] ) {
    return [ 7 ];
}
function wp_nonce_url( $url, $action = -1 ) {
    return $url . '&_wpnonce=test';
}

require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$failures = 0;
function st_check( $label, $condition ) {
    global $failures;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}

function st_reset( array $opts = [] ) {
    $GLOBALS['OPTIONS_STORE'] = array_merge( [
        'presshub_ai_social_trending_enabled'            => 1,
        // Fixed go-live times around the test clock (gmt_offset 2, so $now is 11:53 local).
        'presshub_ai_social_trending_times'              => '11:30, 17:30, 23:30',
        'presshub_ai_social_trending_platform_x'         => 1,
        'presshub_ai_social_trending_platform_tiktok'    => 1,
        'presshub_ai_social_trending_platform_instagram' => 0,
        'presshub_ai_social_trending_platform_facebook'  => 1,
        'presshub_ai_social_trending_facebook_pages'     => "https://www.facebook.com/philenews",
        'presshub_ai_social_trending_min_engagement'     => 10,
        'gmt_offset'                                     => 2,
        'presshub_ai_social_trending_summary_enabled'    => 0,
        // The QA gate on the roundup is tested in PublishGateTest.
        'presshub_ai_qa_include_trending'                => 0,
    ], $opts );
    $GLOBALS['TERMS']               = [];
    $GLOBALS['POSTS_STORE']         = [];
    $GLOBALS['WP_INSERTED_POSTS']   = [];
    $GLOBALS['POST_META_STORE']     = [];
    $GLOBALS['WP_UPDATE_POST_CALLS'] = 0;
    PressHub_AI_Social_Trending::$http_get = null;
    PressHub_AI_Social_Trending::$summary_caller = null;
    PressHub_AI_Social_Trending::$clock = null;
}

function st_post( string $platform, string $id, int $likes, int $age_min, array $extra = [] ) {
    $base = $GLOBALS['ST_NOW'] ?? $GLOBALS['now'];
    return array_merge( [
        'platform'    => $platform,
        'id'          => $id,
        'handle'      => 'acct' . $id,
        'author_name' => 'Account ' . $id,
        'url'         => '',
        'text'        => 'Κείμενο ' . $id,
        'created_at'  => gmdate( 'c', $base - $age_min * 60 ),
        'media'       => [ 'type' => 'none', 'duration_sec' => 0 ],
        'metrics'     => [ 'likes' => $likes, 'comments' => 0, 'shares' => 0, 'views' => 0 ],
    ], $extra );
}

$now = 1794650000; // fixed: 2026-11-14 ~09:13 UTC
$S   = 'PressHub_AI_Settings_Storage';
$T   = 'PressHub_AI_Social_Trending';

// =========================================================================
// 1. Settings
// =========================================================================
st_check( 'sanitize: keywords trimmed, deduped, html stripped', "Κύπρος\nCyprus" === $S::sanitize_social_trending_keywords( "  Κύπρος \n\nCyprus\nκύπρος\n" ) );
st_check( 'sanitize: hashtags lowercased, # removed, junk dropped, max 5', "cyprus\nκύπρος\na\nb\nc" === $S::sanitize_social_trending_hashtags( "#Cyprus\nΚύπρος\nbad tag\na\nb\nc\nd" ) );
st_check( 'sanitize: facebook pages normalised', "https://www.facebook.com/philenews\nhttps://www.facebook.com/profile.php?id=12345" === $S::sanitize_social_trending_facebook_pages( "https://m.facebook.com/philenews/?ref=x\nhttps://www.facebook.com/profile.php?id=12345&sk=about\nhttps://evil.com/philenews\nhttps://www.facebook.com/philenews" ) );
st_check( 'sanitize: post mode enum', 'daily' === $S::sanitize_social_trending_post_mode( 'weird' ) && 'each' === $S::sanitize_social_trending_post_mode( 'each' ) );
st_check( 'sanitize: post status enum', 'publish' === $S::sanitize_social_trending_post_status( 'private' ) && 'draft' === $S::sanitize_social_trending_post_status( 'draft' ) );
st_check( 'sanitize: daily times normalised, deduped and sorted', method_exists( $S, 'sanitize_social_trending_times' ) && '08:00, 14:00, 22:00' === $S::sanitize_social_trending_times( "22:00\n8:00, 14:00\n08:00" ) );
st_check( 'sanitize: invalid times dropped, all-invalid falls back to the default', method_exists( $S, 'sanitize_social_trending_times' ) && '08:00' === $S::sanitize_social_trending_times( '08:00, noon, 25:00' ) && '08:00, 14:00, 22:00' === $S::sanitize_social_trending_times( 'noon' ) );
st_check( 'sanitize: daily times refuse bad values with a field error', method_exists( $S, 'trending_times_error' ) && '' !== $S::trending_times_error( '08:00, 25:00' ) && '' !== $S::trending_times_error( 'noon' ) && '' !== $S::trending_times_error( '' ) && '' === $S::trending_times_error( '08:00, 14:00' ) );
st_check( 'default: daily times 08:00, 14:00, 22:00', method_exists( $S, 'get_social_trending_times' ) && [ '08:00', '14:00', '22:00' ] === $S::get_social_trending_times() );
st_check( 'sanitize: empty category falls back', $S::SOCIAL_TRENDING_DEFAULT_CATEGORY === $S::sanitize_social_trending_category( '  ' ) );
$map = $S::get_social_trending_options_map();
st_check( 'map: every boolean is in the map', [] === array_diff( $S::get_social_trending_boolean_options(), array_keys( $map ) ) );
st_check( 'map: merged into the social listening section map (#234)', isset( $S::get_section_options_map( 'social_listening' )['presshub_ai_social_trending_times'] ) );
st_reset( [ 'presshub_ai_social_trending_keywords' => '' ] );
st_check( 'defaults: empty keywords use the defaults', in_array( 'Cyprus', $S::get_social_trending_keywords(), true ) );
unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_facebook_pages'] );
st_check( 'defaults: unsaved Facebook Pages use the starter list', 10 === count( $S::get_social_trending_facebook_pages() ) && 'https://www.facebook.com/philenews' === $S::get_social_trending_facebook_pages()[0] );
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_facebook_pages'] = '';
st_check( 'defaults: an emptied list stays empty', [] === $S::get_social_trending_facebook_pages() );
st_check( 'defaults: platforms read from options', [ 'x', 'tiktok', 'facebook' ] === $S::get_social_trending_platforms() );

// =========================================================================
// 2. Runs
// =========================================================================
st_reset( [ 'presshub_ai_social_trending_enabled' => 0 ] );
st_check( 'run: disabled never starts', null === $T::maybe_start_run( $now ) );

st_reset();
$state = $T::maybe_start_run( $now );
st_check( 'run: first run starts', is_array( $state ) && ! empty( $state['open'] ) && ! empty( $state['worker_pending'] ) );
$run_id = $state['run_id'];
st_check( 'run: open run is returned again, not restarted', $run_id === $T::maybe_start_run( $now + 60 )['run_id'] );

st_reset( [
    'presshub_ai_social_trending_platform_x'         => 0,
    'presshub_ai_social_trending_platform_tiktok'    => 0,
    'presshub_ai_social_trending_platform_facebook'  => 0,
    'presshub_ai_social_trending_platform_instagram' => 0,
] );
st_check( 'run: nothing readable -> no run, note left', null === $T::maybe_start_run( $now ) && '' !== $T::get_state()['last_note'] );

st_reset( [ 'presshub_ai_social_trending_platform_facebook' => 1, 'presshub_ai_social_trending_platform_x' => 0, 'presshub_ai_social_trending_platform_tiktok' => 0, 'presshub_ai_social_trending_facebook_pages' => '' ] );
st_check( 'run: facebook without pages is not a worker platform', null === $T::maybe_start_run( $now ) );

// =========================================================================
// 3. Worker plan
// =========================================================================
st_reset();
$plan = $T::get_worker_plan( false, $now );
st_check( 'plan: due with run id', true === $plan['due'] && '' !== $plan['run_id'] );
$by = [];
foreach ( $plan['targets'] as $t ) {
    $by[ $t['platform'] ][] = $t['url'];
}
st_check( 'plan: Greek and other X searches on the Top tab', 2 === count( $by['x'] ?? [] ) && false !== strpos( $by['x'][0], 'f=top' ) );
$xg = rawurldecode( $by['x'][0] );
$xe = rawurldecode( $by['x'][1] );
st_check( 'plan: Greek X search uses lang:el and a lower bar', false !== strpos( $xg, 'Κύπρος OR Κύπρου OR Λευκωσία' ) && false !== strpos( $xg, 'lang:el' ) && false !== strpos( $xg, 'min_faves:5' ) && false === strpos( $xg, 'Cyprus' ) );
st_check( 'plan: other X search has a higher bar and no language', '(Cyprus OR Nicosia OR Limassol) -filter:replies -filter:retweets min_faves:20 since:' . gmdate( 'Y-m-d', $now - 24 * 3600 ) === explode( 'q=', explode( '&src', $xe )[0] )[1] );
st_check( 'plan: Greek X search asks for recent posts too', false !== strpos( $xg, ' since:' . gmdate( 'Y-m-d', $now - 24 * 3600 ) ) );
st_check( 'plan: TikTok hashtag pages first, then two searches', [ 'https://www.tiktok.com/tag/cyprus', 'https://www.tiktok.com/tag/' . rawurlencode( 'κύπρος' ), 'https://www.tiktok.com/tag/limassol' ] === array_slice( $by['tiktok'] ?? [], 0, 3 ) && 5 === count( $by['tiktok'] ) && 'https://www.tiktok.com/search/video?q=' . rawurlencode( 'Κύπρος' ) === $by['tiktok'][3] && 'https://www.tiktok.com/search/video?q=Cyprus' === $by['tiktok'][4] );
// Many terms: X queries split to stay under the length limit, capped in pages.
$many = [];
for ( $i = 1; $i <= 20; $i++ ) {
    $many[] = 'Λέξη' . $i . 'μεγάλη' . str_repeat( 'α', 20 );
}
$chunks = $T::chunk_or_terms( $many, 200 );
st_check( 'x chunks: every chunk fits', count( $chunks ) > 1 && max( array_map( static function ( $c ) { return mb_strlen( implode( ' OR ', $c ) ); }, $chunks ) ) <= 200 && 20 === count( array_merge( ...$chunks ) ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_keywords'] = implode( "\n", $many );
$xs = array_filter( $T::build_targets(), static function ( $t ) { return 'x' === $t['platform']; } );
st_check( 'x chunks: long term lists split, each query under the limit, page cap', count( $xs ) > 1 && count( $xs ) <= $T::MAX_X_PAGES && max( array_map( static function ( $t ) { return mb_strlen( rawurldecode( explode( '&src', explode( 'q=', $t['url'] )[1] )[0] ) ); }, $xs ) ) <= $T::X_QUERY_MAX_CHARS );
unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_keywords'] );
st_check( 'plan: facebook pages', [ 'https://www.facebook.com/philenews' ] === ( $by['facebook'] ?? [] ) );
st_check( 'plan: not handed out twice', false === $T::get_worker_plan( false, $now + 60 )['due'] );
st_check( 'plan: handed out again after the lock', true === $T::get_worker_plan( false, $now + $T::PLAN_LOCK_SEC + 1 )['due'] );
st_reset( [ 'presshub_ai_social_trending_keywords' => "Κύπρος\nΑγία Νάπα" ] );
$plan = $T::get_worker_plan( false, $now );
st_check( 'plan: multi-word terms quoted for X', false !== strpos( rawurldecode( $plan['targets'][0]['url'] ), '"Αγία Νάπα"' ) );
st_check( 'plan: no English terms -> one X search', 1 === count( array_filter( $plan['targets'], static function ( $t ) { return 'x' === $t['platform']; } ) ) );

// =========================================================================
// 4. Ingest
// =========================================================================
st_reset();
$plan = $T::get_worker_plan( false, $now );
$res  = $T::ingest_worker_posts( 'wrong', [], [], $now );
st_check( 'ingest: stale run refused', is_wp_error( $res ) && 'stale_run' === $res->get_error_code() );
st_check( 'ingest: the 409 says which run replaced it', false !== strpos( $res->get_error_message(), 'run ' . $plan['run_id'] . ' replaced it' ) );
// #179: a forced start (Refresh now / ?force=1) keeps a run the worker is still reading.
$forced = $T::maybe_start_run( $now + 120, true );
st_check( 'force: a run being read is not replaced', $plan['run_id'] === ( $forced['run_id'] ?? '' ) );
st_check( 'force: its results are still accepted', ! is_wp_error( $T::ingest_worker_posts( $plan['run_id'], [], [], $now + 130 ) ) );
st_reset();
$plan   = $T::get_worker_plan( false, $now );
$forced = $T::maybe_start_run( $now + $T::PLAN_LOCK_SEC + 1, true );
st_check( 'force: after the lock a forced start replaces the run', $plan['run_id'] !== ( $forced['run_id'] ?? '' ) );
st_reset();
$plan = $T::get_worker_plan( false, $now );

st_check( 'normalize: x canonical url', 'https://x.com/acct1/status/1' === $T::normalize_item( st_post( 'x', '1', 50, 30, [ 'url' => 'https://evil.com' ] ), $now )['url'] );
st_check( 'normalize: x non-numeric id rejected', null === $T::normalize_item( st_post( 'x', 'abc', 50, 30 ), $now ) );
st_check( 'normalize: too old rejected', null === $T::normalize_item( st_post( 'x', '2', 50, 25 * 60 ), $now ) );
st_check( 'normalize: future rejected', null === $T::normalize_item( st_post( 'x', '3', 50, -60 ), $now ) );
st_check( 'normalize: unknown platform rejected', null === $T::normalize_item( st_post( 'myspace', '4', 50, 30 ), $now ) );
st_check( 'normalize: tiktok photo url kept', 'https://www.tiktok.com/@acct5/photo/5' === $T::normalize_item( st_post( 'tiktok', '5', 50, 30, [ 'url' => 'https://www.tiktok.com/@acct5/photo/5' ] ), $now )['url'] );
st_check( 'normalize: facebook url canonical', 'https://www.facebook.com/philenews/posts/pfbid0xyz' === $T::normalize_item( st_post( 'facebook', '123456', 50, 30, [ 'url' => 'https://m.facebook.com/philenews/posts/pfbid0xyz?__cft__=abc' ] ), $now )['url'] );
st_check( 'normalize: facebook permalink.php keeps ids only', 'https://www.facebook.com/permalink.php?story_fbid=99&id=12' === $T::facebook_url( 'https://www.facebook.com/permalink.php?story_fbid=99&id=12&__tn__=x', '99' ) );
st_check( 'normalize: facebook foreign host replaced', 'https://www.facebook.com/77' === $T::facebook_url( 'https://evil.com/x', '77' ) );
st_check( 'normalize: html stripped from text', 'hi there' === $T::normalize_item( st_post( 'x', '6', 50, 30, [ 'text' => '<b>hi</b> there' ] ), $now )['text'] );
st_check( 'normalize: string counts accepted', 1234 === $T::normalize_item( st_post( 'x', '7', 0, 30, [ 'metrics' => [ 'likes' => '1,234' ] ] ), $now )['likes'] );
st_check( 'normalize: instagram needs a permalink', null === $T::normalize_item( st_post( 'instagram', '8', 50, 30, [ 'url' => 'https://evil.com/p/x' ] ), $now ) );

// =========================================================================
// 5. Selection
// =========================================================================
st_reset( [ 'presshub_ai_social_trending_max_items' => 6, 'presshub_ai_social_trending_max_per_platform' => 3 ] );
$cands = [];
foreach ( [
    st_post( 'x', '11', 500, 60 ),
    st_post( 'x', '12', 400, 60 ),
    st_post( 'x', '13', 300, 60 ),
    st_post( 'x', '14', 200, 60 ),
    st_post( 'x', '15', 4, 60 ),                                   // below the Greek bar (half of 10)
    st_post( 'tiktok', '21', 9000, 60 ),
    st_post( 'tiktok', '22', 8000, 60, [ 'handle' => 'acct21' ] ),
    st_post( 'tiktok', '23', 7000, 60, [ 'handle' => 'acct21' ] ), // third by same account
    st_post( 'facebook', '31', 50, 60 ),
] as $raw ) {
    $c = $T::normalize_item( $raw, $now );
    $cands[ $c['key'] ] = $c;
}
$picked = $T::select( $cands, $now );
$keys   = array_map( static function ( $p ) { return $p['key']; }, $picked );
st_check( 'select: total cap (5 left after the one-per-account rule)', 5 === count( $picked ) );
st_check( 'select: below min engagement dropped', ! in_array( 'x_15', $keys, true ) );
st_check( 'select: one post per account by default (#192)', ! in_array( 'tiktok_22', $keys, true ) && ! in_array( 'tiktok_23', $keys, true ) );
st_check( 'select: platforms take turns, strongest first', [ 'tiktok_21', 'x_11', 'facebook_31', 'x_12', 'x_13' ] === $keys );
add_filter( 'presshub_social_trending_max_per_account', static function () { return 2; } );
$keys2 = array_map( static function ( $p ) { return $p['key']; }, $T::select( $cands, $now ) );
remove_all_filters( 'presshub_social_trending_max_per_account' );
st_check( 'select: the per-account cap can be raised to 2', ! in_array( 'tiktok_23', $keys2, true ) && [ 'tiktok_21', 'x_11', 'facebook_31', 'tiktok_22', 'x_12', 'x_13' ] === $keys2 );
// Greek posts get half the engagement bar, matching the Greek X search's min_faves.
$gr = $T::normalize_item( st_post( 'x', '51', 6, 30 ), $now );
$en = $T::normalize_item( st_post( 'x', '52', 6, 30, [ 'text' => 'Cyprus news in English' ] ), $now );
$gk = array_map( static function ( $p ) { return $p['key']; }, $T::select( [ $gr['key'] => $gr, $en['key'] => $en ], $now ) );
st_check( 'select: Greek post passes at half the bar, English post does not', [ 'x_51' ] === $gk );
st_check( 'select: Greek bar is half, never below 1, 0 when off', 5 === $T::min_engagement_for_greek( 10 ) && 1 === $T::min_engagement_for_greek( 1 ) && 0 === $T::min_engagement_for_greek( 0 ) );
// Excluded words and accounts without a handle.
$spam  = $T::normalize_item( st_post( 'x', '43', 900, 30, [ 'text' => 'Free BITCOIN airdrop Cyprus' ] ), $now );
$ok    = $T::normalize_item( st_post( 'x', '44', 900, 30, [ 'text' => 'Bitcoiners? no: Cyprus news' ] ), $now );
$words = $S::get_social_trending_excluded_words();
st_check( 'exclude: default list has spam words', in_array( 'crypto', $words, true ) );
st_check( 'exclude: whole word, any case', $T::is_excluded( $spam, $words ) && ! $T::is_excluded( $ok, $words ) );
st_check( 'exclude: dropped from selection', [] === $T::select( [ $spam['key'] => $spam ], $now ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_excluded_words'] = "ακίνητα προς πώληση";
st_check( 'exclude: custom Greek phrase', $T::is_excluded( $T::normalize_item( st_post( 'facebook', '45', 90, 30, [ 'text' => 'Ακίνητα προς πώληση στη Λεμεσό' ] ), $now ), $S::get_social_trending_excluded_words() ) );
unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_excluded_words'] );
$fb = [];
foreach ( [ '46', '47', '48' ] as $fid ) {
    $c = $T::normalize_item( st_post( 'facebook', $fid, 100 + (int) $fid, 30, [ 'handle' => '', 'author_name' => 'Δήμος Λεμεσού' ] ), $now );
    $fb[ $c['key'] ] = $c;
}
st_check( 'select: no handle -> capped by author name (one per account)', 1 === count( $T::select( $fb, $now ) ) );
st_check( 'account key: id handles kept', 'id-1000641' === $T::account_key( $T::normalize_item( st_post( 'facebook', '49', 100, 30, [ 'handle' => 'id-1000641' ] ), $now ) ) );
// Same story on several accounts / platforms is shown once.
$dup = [];
foreach ( [
    st_post( 'x', '51', 500, 30, [ 'text' => 'Μεγάλη φωτιά στη Λεμεσό, εκκενώνονται χωριά https://philenews.com/fotia-lemesos/ #cyprus' ] ),
    st_post( 'tiktok', '52', 9000, 30, [ 'text' => 'Δείτε εδώ: https://www.philenews.com/fotia-lemesos' ] ),
    st_post( 'x', '53', 300, 30, [ 'text' => '@someone Μεγάλη φωτιά στη Λεμεσό!! Εκκενώνονται χωριά' ] ),
    st_post( 'x', '54', 200, 30, [ 'text' => 'Something else entirely about Paphos airport https://x.com/a/status/1' ] ),
    st_post( 'facebook', '55', 200, 30, [ 'text' => 'Short' ] ),
    st_post( 'facebook', '56', 150, 30, [ 'text' => 'Short' ] ),
] as $raw ) {
    $c = $T::normalize_item( $raw, $now );
    $dup[ $c['key'] ] = $c;
}
$dk = array_map( static function ( $p ) { return $p['key']; }, $T::select( $dup, $now ) );
st_check( 'dedup: shared link across platforms shown once', in_array( 'tiktok_52', $dk, true ) xor in_array( 'x_51', $dk, true ) );
st_check( 'dedup: same text by another account dropped', ! in_array( 'x_53', $dk, true ) );
st_check( 'dedup: platform links and short texts are not fingerprints', in_array( 'x_54', $dk, true ) && in_array( 'facebook_55', $dk, true ) && in_array( 'facebook_56', $dk, true ) );
$fresh = $T::normalize_item( st_post( 'x', '41', 100, 30 ), $now );
$old   = $T::normalize_item( st_post( 'x', '42', 400, 20 * 60 ), $now );
st_check( 'score: fresh post with traction beats an older bigger one', $T::score( $fresh, $now ) > $T::score( $old, $now ) );

// =========================================================================
// 6. Publishing
// =========================================================================
st_reset();
$plan = $T::get_worker_plan( false, $now );
$res  = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '11', 500, 60 ), st_post( 'tiktok', '21', 900, 30 ), st_post( 'x', 'bad', 1, 1 ) ], [], $now );
st_check( 'publish: accepted / rejected counted', 2 === $res['accepted'] && 1 === $res['rejected'] && $res['post_id'] > 0 );
$first_id = $res['post_id'];
$ins      = $GLOBALS['WP_INSERTED_POSTS'][0] ?? [];
st_check( 'publish: category created and used', 1 === count( $GLOBALS['TERMS'] ) && [ $GLOBALS['TERMS'][0]->term_id ] === ( $ins['post_category'] ?? null ) );
st_check( 'publish: published by an administrator', 'publish' === $ins['post_status'] && 7 === $ins['post_author'] );
st_check( 'publish: title has the local date', 'Τι συζητά η Κύπρος στα social – 14/11/2026' === $ins['post_title'] );
st_check( 'publish: meta key is the day', 'day:2026-11-14' === $ins['meta_input'][ $T::META_KEY ] );
$state = $T::get_state();
st_check( 'publish: run closed with count', empty( $state['open'] ) && 2 === $state['last_count'] && $first_id === $state['last_post_id'] );
st_check( 'publish: candidates cleared', [] === get_option( $T::OPTION_CANDIDATES ) );
// #337: a slot that has passed publishes at once (see section 12 for future slots).
$state = $T::get_state();
st_check( 'publish: a roundup finished after its slot goes live at once', 'publish' === $ins['post_status'] && ( $state['slot'] ?? 0 ) === 0 );

// Next run, same day: same post updated, no new category.
$later = $now + 6 * 3600 + 5;
$plan  = $T::get_worker_plan( false, $later );
st_check( 'publish: next run due at the next daily slot', true === $plan['due'] );
$res = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '51', 800, 10 ) ], [], $later );
st_check( 'publish: same day updates the same post', $first_id === $res['post_id'] && 1 === count( $GLOBALS['WP_INSERTED_POSTS'] ) && 1 === $GLOBALS['WP_UPDATE_POST_CALLS'] && 1 === count( $GLOBALS['TERMS'] ) );
st_check( 'publish: updated content has the new post', false !== strpos( $GLOBALS['POSTS_STORE'][ $first_id ]['post_content'], 'acct51/status/51' ) );

// Next day: new post.
$next_day = $now + 86400;
$GLOBALS['ST_NOW'] = $next_day;
$plan     = $T::get_worker_plan( false, $next_day );
$res      = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '61', 800, 10 ) ], [], $next_day );
st_check( 'publish: new day creates a new post', $res['post_id'] !== $first_id && 2 === count( $GLOBALS['WP_INSERTED_POSTS'] ) );

// A trashed day post is recreated.
$GLOBALS['POSTS_STORE'][ $res['post_id'] ]['post_status'] = 'trash';
$again = $next_day + 7 * 3600;
$GLOBALS['ST_NOW'] = $again;
$plan  = $T::get_worker_plan( false, $again );
$res2  = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '62', 800, 10 ) ], [], $again );
st_check( 'publish: trashed post is not reused', $res2['post_id'] !== $res['post_id'] );

// Nothing selected: post untouched, note left.
unset( $GLOBALS['ST_NOW'] );
st_reset();
$plan = $T::get_worker_plan( false, $now );
$res  = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '71', 1, 10 ) ], [ [ 'platform' => 'x', 'url' => 'u', 'error' => 'login' ] ], $now );
st_check( 'publish: nothing selected -> no post', 0 === $res['post_id'] && empty( $GLOBALS['WP_INSERTED_POSTS'] ) && false !== strpos( $T::get_state()['last_note'], 'No post passed' ) );

// Rolling and each modes, draft status.
st_reset( [ 'presshub_ai_social_trending_post_mode' => 'rolling', 'presshub_ai_social_trending_post_status' => 'draft' ] );
$plan = $T::get_worker_plan( false, $now );
$a    = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '81', 100, 10 ) ], [], $now );
$plan = $T::get_worker_plan( false, $now + 86400 * 3 );
$GLOBALS['ST_NOW'] = $now + 86400 * 3;
$b    = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '82', 100, 10 ) ], [], $now + 86400 * 3 );
unset( $GLOBALS['ST_NOW'] );
st_check( 'mode rolling: one post forever', $a['post_id'] === $b['post_id'] && 'draft' === $GLOBALS['WP_INSERTED_POSTS'][0]['post_status'] );
st_reset( [ 'presshub_ai_social_trending_post_mode' => 'each' ] );
$plan = $T::get_worker_plan( false, $now );
$a    = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '91', 100, 10 ) ], [], $now );
$plan = $T::get_worker_plan( false, $now + 6 * 3600 );
$b    = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '92', 100, 10 ) ], [], $now + 6 * 3600 );
st_check( 'mode each: a post per run', $a['post_id'] !== $b['post_id'] && 2 === count( $GLOBALS['WP_INSERTED_POSTS'] ) );

// Existing category reused (matched by name).
st_reset();
$GLOBALS['TERMS'][] = (object) [ 'term_id' => 42, 'name' => $S::SOCIAL_TRENDING_DEFAULT_CATEGORY, 'slug' => 'whatever' ];
st_check( 'category: existing one reused', 42 === $T::ensure_category() && 1 === count( $GLOBALS['TERMS'] ) );

// =========================================================================
// 7. Content
// =========================================================================
st_reset();
$items = [
    $T::normalize_item( st_post( 'x', '101', 1500, 90, [ 'metrics' => [ 'likes' => 1500, 'comments' => 20, 'shares' => 30, 'views' => 25000 ] ] ), $now ),
    $T::normalize_item( st_post( 'tiktok', '102', 100, 30 ), $now ),
    $T::normalize_item( st_post( 'instagram', '103', 100, 30, [ 'url' => 'https://www.instagram.com/p/AbC_1/', 'text' => 'Ηλιοβασίλεμα <script>alert(1)</script> & θάλασσα', 'author_name' => '' ] ), $now ),
    $T::normalize_item( st_post( 'facebook', '104', 100, 30, [ 'url' => 'https://www.facebook.com/philenews/posts/1' ] ), $now ),
];
$html = $T::build_content( $items, $now );
st_check( 'content: X embed via twitter.com', false !== strpos( $html, '<!-- wp:embed {"url":"https://twitter.com/acct101/status/101"' ) && false !== strpos( $html, 'wp-block-embed-twitter' ) );
st_check( 'content: TikTok embed', false !== strpos( $html, '"providerNameSlug":"tiktok"' ) );
st_check( 'content: Instagram official embed markup, caption escaped inside', false !== strpos( $html, '<blockquote class="instagram-media" data-instgrm-permalink="https://www.instagram.com/p/AbC_1/" data-instgrm-version="14"' ) && false === strpos( $html, '<script>' ) && false !== strpos( $html, 'Δείτε την ανάρτηση στο Instagram' ) && false !== strpos( $html, '<!-- wp:html -->' ) );
st_check( 'content: Facebook embedded post plugin markup', false !== strpos( $html, '<div class="fb-post" data-href="https://www.facebook.com/philenews/posts/1"' ) && false !== strpos( $html, 'class="fb-xfbml-parse-ignore"' ) );
st_check( 'content: cards with platform badges', 4 === substr_count( $html, '<div class="wp-block-group presshub-trending-card' ) && false !== strpos( $html, 'presshub-trending-badge-instagram">Instagram</span>' ) );
st_check( 'content: rank, author and handle in the heading', false !== strpos( $html, '<span class="presshub-trending-rank">1.</span> Account 101 <span class="presshub-trending-handle">@acct101</span>' ) );
st_check( 'content: Instagram without author shows handle', false !== strpos( $html, '<span class="presshub-trending-rank">3.</span> @acct103 <span class="presshub-trending-badge' ) );
$fbv  = $T::normalize_item( st_post( 'facebook', '105', 100, 30, [ 'url' => 'https://www.facebook.com/philenews/videos/9', 'media' => [ 'type' => 'video' ] ] ), $now );
st_check( 'content: Facebook video uses fb-video', false !== strpos( $T::embed_block( $fbv ), '<div class="fb-video"' ) );
// Facebook reels: a bare facebook.com/<post id> link cannot be embedded ("Video unavailable").
$fb_bare = $T::normalize_item( st_post( 'facebook', '106', 100, 30, [ 'url' => 'https://www.facebook.com/1787118390090840', 'media' => [ 'type' => 'video' ] ] ), $now );
$fb_bare_html = $T::embed_block( $fb_bare );
st_check( 'content: bare Facebook link becomes a quote card with a link', false === strpos( $fb_bare_html, 'fb-video' ) && false === strpos( $fb_bare_html, 'fb-post' ) && false !== strpos( $fb_bare_html, 'presshub-trending-fallback' ) && false !== strpos( $fb_bare_html, 'href="https://www.facebook.com/1787118390090840"' ) );
$fb_watch = $T::normalize_item( st_post( 'facebook', '107', 100, 30, [ 'url' => 'https://www.facebook.com/watch/?v=1026139433848847&__cft__=x', 'media' => [ 'type' => 'video' ] ] ), $now );
st_check( 'normalize: Facebook watch link keeps only v', 'https://www.facebook.com/watch/?v=1026139433848847' === $fb_watch['url'] );
st_check( 'content: Facebook watch link uses fb-video', false !== strpos( $T::embed_block( $fb_watch ), '<div class="fb-video" data-href="https://www.facebook.com/watch/?v=1026139433848847"' ) );
$fb_reel = $T::normalize_item( st_post( 'facebook', '108', 100, 30, [ 'url' => 'https://www.facebook.com/reel/1026139433848847', 'media' => [ 'type' => 'video' ] ] ), $now );
st_check( 'content: Facebook reel link uses fb-video', false !== strpos( $T::embed_block( $fb_reel ), '<div class="fb-video" data-href="https://www.facebook.com/reel/1026139433848847"' ) );
$fb_vpost = $T::normalize_item( st_post( 'facebook', '109', 100, 30, [ 'url' => 'https://www.facebook.com/philenews/posts/pfbid0xyz', 'media' => [ 'type' => 'video' ] ] ), $now );
st_check( 'content: a video inside a posts/ link uses the post plugin', false !== strpos( $T::embed_block( $fb_vpost ), '<div class="fb-post" data-href="https://www.facebook.com/philenews/posts/pfbid0xyz"' ) );
st_check( 'facebook urls: bare / video detection', $T::is_bare_facebook_url( 'https://www.facebook.com/123456/' ) && ! $T::is_bare_facebook_url( 'https://www.facebook.com/philenews' ) && $T::is_facebook_video_url( 'https://www.facebook.com/philenews/videos/9' ) && ! $T::is_facebook_video_url( 'https://www.facebook.com/philenews/posts/9' ) );
// oEmbed fallback: a link WordPress cannot embed becomes a readable card.
$T::$oembed_check = static function ( $url ) { return false === strpos( $url, '/status/101' ); };
$fallback = $T::build_content( $items, $now );
st_check( 'content: failed X oEmbed falls back to a quote card', false === strpos( $fallback, 'twitter.com/acct101/status/101"' ) && false !== strpos( $fallback, 'presshub-trending-fallback' ) && false !== strpos( $fallback, 'Δείτε την ανάρτηση στο X' ) && false !== strpos( $fallback, '"providerNameSlug":"tiktok"' ) );
$T::$oembed_check = null;
st_check( 'content: stats line', false !== strpos( $html, '1.500 likes · 20 σχόλια · 30 αναδημοσιεύσεις · 25K προβολές · πριν από 1 ώρα' ) );
st_check( 'content: facebook reactions wording', false !== strpos( $html, '100 αντιδράσεις' ) );
st_check( 'content: intro names platforms', false !== strpos( $html, 'X, TikTok, Instagram, Facebook' ) );

// Featured image: the top post with a picture, sideloaded once per post.
function has_post_thumbnail( $id ) { return ! empty( $GLOBALS['THUMBS'][ $id ] ); }
function set_post_thumbnail( $id, $att ) { $GLOBALS['THUMBS'][ $id ] = $att; return true; }
st_reset();
$GLOBALS['THUMBS'] = [];
$sideloads = [];
$T::$sideload = static function ( $url, $post_id, $desc ) use ( &$sideloads ) { $sideloads[] = [ $url, $post_id, $desc ]; return 9000 + count( $sideloads ); };
$plan = $T::get_worker_plan( false, $now );
$res  = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '201', 900, 10 ), st_post( 'tiktok', '202', 800, 10, [ 'thumbnail' => 'https://p16-sign.tiktokcdn.com/c.jpeg' ] ) ], [], $now );
st_check( 'featured: top post with a picture is sideloaded and set', 1 === count( $sideloads ) && 'https://p16-sign.tiktokcdn.com/c.jpeg' === $sideloads[0][0] && $res['post_id'] === $sideloads[0][1] && 9001 === $GLOBALS['THUMBS'][ $res['post_id'] ] );
$plan = $T::get_worker_plan( false, $now + 6 * 3600 + 5 );
$T::ingest_worker_posts( $plan['run_id'], [ st_post( 'tiktok', '203', 800, 10, [ 'thumbnail' => 'https://p16-sign.tiktokcdn.com/d.jpeg' ] ) ], [], $now + 6 * 3600 + 5 );
st_check( 'featured: not replaced on later updates', 1 === count( $sideloads ) );
st_check( 'featured: no picture, nothing to do', 0 === $T::maybe_set_featured_image( 77, [ $T::normalize_item( st_post( 'x', '204', 1, 10 ), $now ) ] ) );
$T::$sideload = static function () { return new WP_Error( 'http', 'expired' ); };
st_check( 'featured: sideload failure tolerated', 0 === $T::maybe_set_featured_image( 78, [ $T::normalize_item( st_post( 'x', '205', 1, 10, [ 'thumbnail' => 'https://pbs.twimg.com/media/a.jpg' ] ), $now ) ] ) && empty( $GLOBALS['THUMBS'][78] ) );
$T::$sideload = null;
// Roundup featured image source: an AI image with the Trending in Cyprus template, drawn in a job of
// its own (not in the worker's request); the top post picture stands in and stays if drawing fails.
$ai_calls = [];
$T::$ai_image = static function ( $content, $title, $tpl, $pid ) use ( &$ai_calls ) { $ai_calls[] = [ $content, $tpl['id'], $pid ]; return 9500; };
$T::$sideload = static function () { return 9600; };
$GLOBALS['SCHEDULED_EVENTS'] = [];
$ai_jobs = static function () { return array_values( array_filter( (array) $GLOBALS['SCHEDULED_EVENTS'], static function ( $e ) { return 'presshub_ai_social_trending_ai_image' === $e['hook']; } ) ); };
$ai_items = [ $T::normalize_item( st_post( 'x', '206', 1, 10, [ 'text' => 'Heatwave in Nicosia', 'thumbnail' => 'https://pbs.twimg.com/media/b.jpg' ] ), $now ) ];
st_check( 'featured source: top post by default', 'top_post' === $S::get_social_trending_image_source() && 9600 === $T::maybe_set_featured_image( 81, $ai_items ) && [] === $ai_jobs() );
st_check( 'featured source: sanitized', 'top_post' === $S::sanitize_social_trending_image_source( 'weird' ) && 'auto_generate' === $S::sanitize_social_trending_image_source( 'auto_generate' ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_image_source'] = 'auto_generate';
$GLOBALS['OPTIONS_STORE']['presshub_ai_image_feature_enabled'] = 0;
st_check( 'featured source: AI off falls back to the top post, no job', 9600 === $T::maybe_set_featured_image( 82, $ai_items ) && [] === $ai_jobs() );
$GLOBALS['OPTIONS_STORE']['presshub_ai_image_feature_enabled'] = 1;
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_image_template'] = 'landscape_aerial';
st_check( 'featured source: AI queues a job, top post picture meanwhile', 9600 === $T::maybe_set_featured_image( 83, $ai_items ) && 1 === count( $ai_jobs() ) && [] === $ai_calls );
$job = $ai_jobs()[0];
st_check( 'featured source: release waits for the AI image', '1' === (string) get_post_meta( 83, '_presshub_trending_ai_release_pending', true ) );
st_check( 'featured source: job carries the post and its texts only', [ 83, [ 'Heatwave in Nicosia' ] ] === $job['args'] );
unset( $GLOBALS['THUMBS'][83] );
$T::maybe_set_featured_image( 83, $ai_items );
st_check( 'featured source: queued once per post', 1 === count( $ai_jobs() ) );
if ( ! function_exists( 'delete_post_meta' ) ) {
    function delete_post_meta( $post_id, $key, $value = '' ) { unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] ); return true; }
}
$GLOBALS['POSTS_STORE'][83] = [ 'ID' => 83, 'post_title' => 'Trending', 'post_status' => 'pending' ];
$GLOBALS['POST_META_STORE'][83]['_presshub_gate_target_status'] = 'publish';
st_check( 'featured source: job sets the AI image with the chosen template', 9500 === $T::run_ai_featured_image( 83, [ 'Heatwave in Nicosia' ] ) && 9500 === $GLOBALS['THUMBS'][83] && 1 === count( $ai_calls ) && 'landscape_aerial' === $ai_calls[0][1] && false !== strpos( $ai_calls[0][0], 'Heatwave in Nicosia' ) && 83 === $ai_calls[0][2] );
st_check( 'featured source: the job releases the post after the image', '' === (string) get_post_meta( 83, '_presshub_trending_ai_release_pending', true ) && '' === (string) get_post_meta( 83, '_presshub_gate_target_status', true ) );
$T::$ai_image = static function () { return new WP_Error( 'api', 'down' ); };
$GLOBALS['THUMBS'][84] = 9600;
$GLOBALS['POSTS_STORE'][84] = [ 'ID' => 84, 'post_title' => 'Trending' ];
st_check( 'featured source: a failed job keeps the top post picture', 0 === $T::run_ai_featured_image( 84, [ 'Heatwave' ] ) && 9600 === $GLOBALS['THUMBS'][84] );
st_check( 'featured source: job for a deleted post does nothing', 0 === $T::run_ai_featured_image( 999, [ 'x' ] ) );
$GLOBALS['POSTS_STORE'][85] = [ 'ID' => 85, 'post_title' => 'Trending', 'post_status' => 'trash' ];
$n_calls = count( $ai_calls );
st_check( 'featured source: job for a trashed post draws nothing', 0 === $T::run_ai_featured_image( 85, [ 'x' ] ) && $n_calls === count( $ai_calls ) );
$T::$ai_image = static function ( $c, $t, $tpl ) use ( &$ai_calls ) { $ai_calls[] = [ $c, $tpl['id'], 0 ]; return 9700; };
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_image_source'] = 'top_post';
$GLOBALS['POST_META_STORE'][84]['_presshub_trending_ai_release_pending'] = '1';
st_check( 'featured source: source switched back before the job: no drawing, still released', 0 === $T::run_ai_featured_image( 84, [ 'x' ] ) && $n_calls === count( $ai_calls ) && '' === (string) get_post_meta( 84, '_presshub_trending_ai_release_pending', true ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_image_source'] = 'auto_generate';
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_image_template'] = 'custom_gone';
$T::run_ai_featured_image( 84, [ 'x' ] );
st_check( 'featured source: a missing template falls back to Editorial cartoon', 'editorial_cartoon' === end( $ai_calls )[1] );
// Watchdog: a job that never ran releases the roundup with the stand-in after 15 minutes.
$GLOBALS['POSTS_STORE'][86] = [ 'ID' => 86, 'post_title' => 'Trending', 'post_status' => 'pending' ];
$GLOBALS['POST_META_STORE'][86] = [ '_presshub_trending_ai_release_pending' => '1', '_presshub_trending_ai_image_queued' => (string) ( $now - 60 ), '_presshub_gate_target_status' => 'publish' ];
st_check( 'watchdog: a fresh job is waited for', false === $T::maybe_release_stale_ai_wait( 86, $now ) && '1' === $GLOBALS['POST_META_STORE'][86]['_presshub_trending_ai_release_pending'] );
st_check( 'watchdog: a stale job releases the roundup', true === $T::maybe_release_stale_ai_wait( 86, $now + 901 ) && empty( $GLOBALS['POST_META_STORE'][86]['_presshub_trending_ai_release_pending'] ) && empty( $GLOBALS['POST_META_STORE'][86]['_presshub_gate_target_status'] ) && 'publish' === get_post( 86 )->post_status );
$T::$ai_image = static function () { return 9800; };
unset( $GLOBALS['THUMBS'][86] );
st_check( 'watchdog: a late job keeps the released picture and does not release again', 0 === $T::run_ai_featured_image( 86, [ 'x' ] ) && empty( $GLOBALS['THUMBS'][86] ) );
// A new roundup with an AI image planned is held as pending even with the gate off for Trending.
$GLOBALS['SCHEDULED_EVENTS'] = [];
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_image_source'] = 'auto_generate';
$GLOBALS['ST_NOW'] = $now + 2 * 86400;
$plan = $T::get_worker_plan( false, $now + 2 * 86400 );
$res  = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '207', 900, 10, [ 'text' => 'Storm over Limassol', 'thumbnail' => 'https://pbs.twimg.com/media/c.jpg' ] ) ], [], $now + 2 * 86400 );
unset( $GLOBALS['ST_NOW'] );
$rid  = (int) ( $res['post_id'] ?? 0 );
$rpost = get_post( $rid );
st_check( 'held for the AI image: new roundup pending with its target status kept', $rid > 0 && 'pending' === ( $rpost->post_status ?? '' ) && '' !== (string) get_post_meta( $rid, '_presshub_gate_target_status', true ) && 1 === count( $ai_jobs() ) );
$T::$ai_image = null;
unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_image_source'], $GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_image_template'], $GLOBALS['POSTS_STORE'][83], $GLOBALS['POSTS_STORE'][84] );
// TikTok photo posts: first image from the Media Library, never TikTok's player.
$GLOBALS['THUMBS'] = [];
unset( $GLOBALS['OPTIONS_STORE'][ $T::OPTION_IMAGES ] );
$sideloads = [];
$T::$sideload = static function ( $url, $post_id, $desc ) use ( &$sideloads ) { $sideloads[] = [ $url, $post_id, $desc ]; return 9100 + count( $sideloads ); };
$tp = $T::normalize_item( st_post( 'tiktok', '301', 900, 10, [ 'url' => 'https://www.tiktok.com/@acct301/photo/301', 'thumbnail' => 'https://p16-sign.tiktokcdn.com/p.jpeg', 'media' => [ 'type' => 'image' ] ] ), $now );
$tp_html = $T::embed_block( $tp );
st_check( 'photo: image card instead of the player', 0 === strpos( $tp_html, '<!-- wp:image {"id":9101,' ) && false === strpos( $tp_html, 'wp:embed' ) && false === stripos( $tp_html, 'iframe' ) );
st_check( 'photo: image and caption link to the post', 2 === substr_count( $tp_html, 'href="https://www.tiktok.com/@acct301/photo/301"' ) && false !== strpos( $tp_html, 'Δείτε όλη την ανάρτηση στο TikTok' ) );
st_check( 'photo: Media Library copy shown, not the signed TikTok link', false !== strpos( $tp_html, 'src="https://example.com/wp-content/uploads/image-9101.jpg"' ) && false === strpos( $tp_html, 'tiktokcdn' ) );
st_check( 'photo: post text used as alt', false !== strpos( $tp_html, 'alt="Κείμενο 301"' ) );
st_check( 'photo: sideloaded once, unattached', 1 === count( $sideloads ) && 'https://p16-sign.tiktokcdn.com/p.jpeg' === $sideloads[0][0] && 0 === $sideloads[0][1] );
$T::embed_block( $tp );
st_check( 'photo: later roundup updates reuse the copy', 1 === count( $sideloads ) && 9101 === get_option( $T::OPTION_IMAGES )['tiktok_301'] );
st_check( 'photo: featured image reuses the copy', 9101 === $T::maybe_set_featured_image( 79, [ $tp ] ) && 1 === count( $sideloads ) && 9101 === $GLOBALS['THUMBS'][79] );
$tv = $T::normalize_item( st_post( 'tiktok', '302', 900, 10, [ 'url' => 'https://www.tiktok.com/@acct302/video/302', 'thumbnail' => 'https://p16-sign.tiktokcdn.com/v.jpeg' ] ), $now );
st_check( 'photo: TikTok videos keep the embed', false !== strpos( $T::embed_block( $tv ), '"providerNameSlug":"tiktok"' ) && 1 === count( $sideloads ) );
$tn = $T::normalize_item( st_post( 'tiktok', '303', 900, 10, [ 'url' => 'https://www.tiktok.com/@acct303/photo/303' ] ), $now );
$tn_html = $T::embed_block( $tn );
st_check( 'photo: no image, quote card with link', false !== strpos( $tn_html, 'presshub-trending-fallback' ) && false !== strpos( $tn_html, 'href="https://www.tiktok.com/@acct303/photo/303"' ) && false === strpos( $tn_html, 'wp:embed' ) );
$T::$sideload = static function () { return new WP_Error( 'http', 'expired' ); };
$tf = $T::normalize_item( st_post( 'tiktok', '304', 900, 10, [ 'url' => 'https://www.tiktok.com/@acct304/photo/304', 'thumbnail' => 'https://p16-sign.tiktokcdn.com/f.jpeg' ] ), $now );
$tf_html = $T::embed_block( $tf );
st_check( 'photo: failed copy, quote card with link', false !== strpos( $tf_html, 'presshub-trending-fallback' ) && false === strpos( $tf_html, 'wp:image' ) && ! isset( get_option( $T::OPTION_IMAGES )['tiktok_304'] ) );
$failed_calls = 0;
$T::$sideload = static function () use ( &$failed_calls ) { $failed_calls++; return new WP_Error( 'http', 'expired' ); };
st_check( 'photo: failed copy not downloaded again for the featured image', 0 === $T::maybe_set_featured_image( 80, [ $tf ] ) && 0 === $failed_calls && empty( $GLOBALS['THUMBS'][80] ) );
$T::$sideload = static function ( $url ) use ( &$sideloads ) { $sideloads[] = [ $url ]; return 9200 + count( $sideloads ); };
$GLOBALS['OPTIONS_STORE'][ $T::OPTION_IMAGES ] = [];
for ( $i = 0; $i < $T::IMAGES_KEPT + 5; $i++ ) {
    $T::photo_image( [ 'key' => 'tiktok_k' . $i, 'platform' => 'tiktok', 'id' => 'k' . $i, 'handle' => 'h', 'author_name' => '', 'url' => 'https://www.tiktok.com/@h/photo/' . $i, 'thumbnail' => 'https://p16-sign.tiktokcdn.com/' . $i . '.jpeg' ] );
}
$imap = get_option( $T::OPTION_IMAGES );
st_check( 'photo: image map capped, oldest dropped', $T::IMAGES_KEPT === count( $imap ) && ! isset( $imap['tiktok_k0'] ) && isset( $imap[ 'tiktok_k' . ( $T::IMAGES_KEPT + 4 ) ] ) );
$T::$sideload = null;
st_check( 'front css: platform badges styled', false !== strpos( $T::front_css(), '.presshub-trending-badge-facebook' ) );

// =========================================================================
// 8. Instagram Graph API
// =========================================================================
st_reset( [
    'presshub_ai_social_trending_platform_x'         => 0,
    'presshub_ai_social_trending_platform_tiktok'    => 0,
    'presshub_ai_social_trending_platform_facebook'  => 0,
    'presshub_ai_social_trending_platform_instagram' => 1,
    'presshub_ai_social_trending_hashtags'           => "cyprus\nlimassol",
    'presshub_social_instagram_account_id'           => '178414',
    'presshub_social_meta_access_token'              => 'TOKEN',
] );
$calls = [];
$T::$http_get = static function ( $url ) use ( &$calls, $now ) {
    $calls[] = $url;
    if ( false !== strpos( $url, 'ig_hashtag_search' ) ) {
        if ( false !== strpos( $url, 'q=limassol' ) ) {
            return [ 'response' => [ 'code' => 400 ], 'body' => '{"error":{"message":"limit reached"}}' ];
        }
        return [ 'response' => [ 'code' => 200 ], 'body' => '{"data":[{"id":"1789"}]}' ];
    }
    return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'data' => [
        [ 'id' => '9001', 'caption' => 'Λευκωσία', 'media_type' => 'IMAGE', 'like_count' => 300, 'comments_count' => 12, 'permalink' => 'https://www.instagram.com/p/XyZ/', 'timestamp' => gmdate( 'Y-m-d\TH:i:sO', $now - 7200 ), 'media_url' => 'https://cdn.example/i.jpg' ],
        [ 'id' => '9002', 'caption' => 'old', 'media_type' => 'VIDEO', 'like_count' => 9000, 'comments_count' => 1, 'permalink' => 'https://www.instagram.com/reel/Old/', 'timestamp' => gmdate( 'Y-m-d\TH:i:sO', $now - 5 * 86400 ) ],
    ] ] ) ];
};
$state = $T::maybe_start_run( $now );
st_check( 'instagram: run published at once (no worker)', is_array( $state ) && empty( $state['open'] ) && 1 === $state['last_count'] && $state['last_post_id'] > 0 );
st_check( 'instagram: hashtag id cached, failed tag tolerated', [ 'cyprus' => '1789' ] === get_option( $T::OPTION_IG_TAG_IDS ) );
st_check( 'instagram: token and user id sent', false !== strpos( $calls[1], '/1789/top_media?user_id=178414' ) && false !== strpos( $calls[1], 'access_token=TOKEN' ) );
$n = count( $calls );
$T::fetch_instagram( $now );
st_check( 'instagram: cached id skips the lookup next time', false === strpos( $calls[ $n ], 'ig_hashtag_search' ) );
$ig = $T::fetch_instagram( $now );
st_check( 'instagram: old media filtered, counts mapped', 1 === count( $ig ) && 300 === $ig[0]['likes'] && 12 === $ig[0]['comments'] && 'https://cdn.example/i.jpg' === $ig[0]['thumbnail'] );

// =========================================================================
// 9. Cron tick
// =========================================================================
st_reset();
$T::tick( $now );
st_check( 'tick: starts a due run', ! empty( $T::get_state()['open'] ) );
$T::tick( $now + 600 );
st_check( 'tick: waits for the worker', ! empty( $T::get_state()['open'] ) );
$T::tick( $now + $T::WORKER_WAIT_SEC + 1 );
$state = $T::get_state();
st_check( 'tick: closes a run the worker never reported', empty( $state['open'] ) && false !== strpos( $state['last_note'], 'did not report' ) );
$T::tick( $now + $T::WORKER_WAIT_SEC + 120 );
st_check( 'tick: no new run before the interval', empty( $T::get_state()['open'] ) );

// =========================================================================
// 10. REST and render
// =========================================================================
st_reset();
// Fixed clock (#423): rest_plan/rest_posts take no $now, so without the
// injected clock the REST checks depend on the real time of day and only
// pass while a go-live slot happens to be due.
$GLOBALS['ST_NOW'] = $now;
$T::$clock = static function () {
    return $GLOBALS['ST_NOW'] ?? time();
};
$plan = $T::rest_plan( [] );
$plan = $plan instanceof WP_REST_Response ? $plan->get_data() : $plan;
st_check( 'rest: plan', true === $plan['due'] );
$bad = $T::rest_posts( [ 'run_id' => $plan['run_id'], 'posts' => 'nope' ] );
st_check( 'rest: posts must be an array', is_wp_error( $bad ) );
$ok = $T::rest_posts( [ 'run_id' => $plan['run_id'], 'posts' => [ st_post( 'x', '111', 100, 10 ) ] ] );
$ok = $ok instanceof WP_REST_Response ? $ok->get_data() : $ok;
st_check( 'rest: posts accepted', 1 === $ok['accepted'] );

ob_start();
( new PressHub_AI_Settings_Render() )->render_social_trending_rows();
$out = ob_get_clean();
st_check( 'render: daily times field present, retired fields gone', false !== strpos( $out, 'name="presshub_ai_social_trending_times"' ) && false === strpos( $out, 'name="presshub_ai_social_trending_interval_hours"' ) && false === strpos( $out, 'name="presshub_ai_social_trending_share_after_hour"' ) && false === strpos( $out, 'name="presshub_ai_social_trending_quiet_from_hour"' ) && false !== strpos( $out, 'name="presshub_ai_social_trending_platform_instagram"' ) && false !== strpos( $out, 'name="presshub_ai_social_trending_post_mode"' ) );
st_check( 'render: next go-live times shown under the field', false !== strpos( $out, 'Next roundups:' ) && false !== strpos( $out, 'site time zone' ) );
st_check( 'render: starter list button', false !== strpos( $out, 'Load the starter list of Cyprus news Pages' ) );
st_check( 'render: refresh-now link when enabled', false !== strpos( $out, 'action=' . $T::RUN_ACTION ) );

// Editorial QA gate leaves roundup posts alone (they follow their own status setting).
st_reset( [ 'presshub_ai_qa_enabled' => 1 ] );
$GLOBALS['CURRENT_USER_CAPS'] = [];
$GLOBALS['POST_META_STORE'][ 900 ][ $T::META_KEY ] = 'day:2026-11-14';
$GLOBALS['WP_UPDATE_POST_CALLS'] = 0;
( new PressHub_AI_Workflow() )->enforce_editorial_workflow( 'publish', 'new', (object) [ 'ID' => 900, 'post_type' => 'post', 'post_content' => 'x' ] );
st_check( 'workflow: roundup post not sent back to pending', 0 === $GLOBALS['WP_UPDATE_POST_CALLS'] );

// QA gate on the roundup: reviewed on insert and when its set of posts
// changes (summary on or off), not when only the numbers change.
st_reset( [ 'presshub_ai_qa_include_trending' => 1, 'presshub_ai_qa_enabled' => 1, 'presshub_ai_social_trending_post_mode' => 'daily' ] );
global $wpdb;
$wpdb->tables = [];
$qa_rows = function () { return PressHub_AI_QA_Review_Store::count(); };
$GLOBALS['ST_NOW'] = $now;
$plan = $T::get_worker_plan( false, $now );
$res  = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '71', 500, 60 ), st_post( 'tiktok', '72', 900, 30 ) ], [], $now );
$gid  = (int) $res['post_id'];
st_check( 'gate: new roundup is reviewed', 1 === $qa_rows() );
st_check( 'gate: a roundup whose review cannot run is held', 'pending' === ( $GLOBALS['POSTS_STORE'][ $gid ]['post_status'] ?? '' ) );
$held_content = (string) ( $GLOBALS['POSTS_STORE'][ $gid ]['post_content'] ?? '' );
$GLOBALS['ST_NOW'] = $now + 7200;
$plan = $T::get_worker_plan( true, $now + 7200 );
$T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '71', 900, 60 ), st_post( 'tiktok', '72', 1500, 30 ) ], [], $now + 7200 );
st_check( 'gate: same posts with new numbers are not reviewed again; rows ' . $qa_rows(), 1 === $qa_rows() );
st_check( 'gate: a held roundup keeps the text it was reviewed on, so Publish anyway still matches', $held_content === (string) ( $GLOBALS['POSTS_STORE'][ $gid ]['post_content'] ?? '' ) && 'pending' === ( $GLOBALS['POSTS_STORE'][ $gid ]['post_status'] ?? '' ) );
$GLOBALS['ST_NOW'] = $now + 14400;
$plan = $T::get_worker_plan( true, $now + 14400 );
$T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '71', 900, 60 ), st_post( 'x', '73', 2500, 30 ) ], [], $now + 14400 );
st_check( 'gate: a new set of posts is reviewed again with the summary off; rows ' . $qa_rows(), 2 === $qa_rows() );

// =========================================================================
// 11. Briefing: trending posts as one harvest item
// =========================================================================
unset( $GLOBALS['ST_NOW'] );
$sources = json_encode( [
    [ 'id' => 's1', 'name' => 'Philenews', 'url' => 'https://www.philenews.com/', 'type' => 'text_news', 'enabled' => true, 'category' => 'General', 'notes' => '', 'max_articles' => 5 ],
    [ 'id' => 's2', 'name' => 'Omega', 'url' => 'https://omegalive.com.cy/', 'type' => 'text_news', 'enabled' => true, 'category' => 'General', 'notes' => '', 'max_articles' => 5 ],
    [ 'id' => 's3', 'name' => 'BBC', 'url' => 'https://www.bbc.com/news', 'type' => 'text_news', 'enabled' => true, 'category' => 'General', 'notes' => '', 'max_articles' => 5 ],
    [ 'id' => 's4', 'name' => 'Volt', 'url' => 'https://x.com/VoltCyprus', 'type' => 'social_x', 'enabled' => true, 'category' => 'Social', 'notes' => '', 'max_articles' => 5 ],
] );
st_reset( [ 'presshub_ai_briefing_sources' => $sources ] );
$names = $T::news_site_names();
st_check( 'briefing: news site names from text/RSS sources only', [ 'philenews', 'omegalive', 'bbc' ] === $names );
st_check( 'briefing: news accounts recognised', $T::is_news_account( [ 'handle' => 'philenews' ], $names ) && $T::is_news_account( [ 'handle' => 'omegalivecy' ], $names ) && $T::is_news_account( [ 'handle' => 'BBCcy' ], $names ) );
st_check( 'briefing: short names do not catch other accounts', ! $T::is_news_account( [ 'handle' => 'bbcfoodlover' ], $names ) && ! $T::is_news_account( [ 'handle' => 'acct1' ], $names ) );

$bi = [];
foreach ( [
    st_post( 'x', '61', 300, 30, [ 'text' => 'Πρώτη δημοφιλής ανάρτηση' ] ),
    st_post( 'x', '62', 200, 30, [ 'text' => 'Δεύτερη ανάρτηση' ] ),
    st_post( 'facebook', '63', 900, 30, [ 'handle' => 'philenews', 'text' => 'Είδηση από μέσο' ] ),
    st_post( 'x', '64', 800, 30, [ 'handle' => 'voltcyprus', 'text' => 'Από παρακολουθούμενο λογαριασμό' ] ),
    st_post( 'x', '65', 100, 30, [ 'text' => str_repeat( 'λ', 700 ) ] ),
] as $raw ) {
    $bi[] = $T::normalize_item( $raw, $now );
}
$T::add_to_briefing_pool( $bi, $now );
st_check( 'briefing: off by default, nothing taken', [] === $T::take_for_briefing( '2026-11-14', 'morning', $now ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_briefing_enabled'] = 1;
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_briefing_count']   = 2;
$arts = $T::take_for_briefing( '2026-11-14', 'morning', $now );
st_check( 'briefing: one grouped item', 1 === count( $arts ) && ! empty( $arts[0]['is_social_post'] ) && ! empty( $arts[0]['is_trending'] ) );
st_check( 'briefing: best two, news site and monitored account left out', [ 'x_61', 'x_62' ] === $arts[0]['trending_keys'] );
st_check( 'briefing: item says it is public conversation', false !== strpos( $arts[0]['content'], 'όχι επιβεβαιωμένες ειδήσεις' ) && false !== strpos( $arts[0]['content'], '@acct61' ) && false !== strpos( $arts[0]['content'], 'https://x.com/acct61/status/61' ) );
$arts2 = $T::take_for_briefing( '2026-11-14', 'noon', $now + 60 );
st_check( 'briefing: posts are not used twice', 1 === count( $arts2 ) && [ 'x_65' ] === $arts2[0]['trending_keys'] );
st_check( 'briefing: long text cut', false !== strpos( $arts2[0]['content'], str_repeat( 'λ', $T::BRIEFING_TEXT_CHARS ) . '…' ) && false === strpos( $arts2[0]['content'], str_repeat( 'λ', $T::BRIEFING_TEXT_CHARS + 1 ) ) );
st_check( 'briefing: nothing left', [] === $T::take_for_briefing( '2026-11-15', 'morning', $now + 120 ) );
$T::add_to_briefing_pool( [ $bi[0] ], $now + 200 );
st_check( 'briefing: re-pooling keeps the used marker', '2026-11-14|morning' === $GLOBALS['OPTIONS_STORE'][ $T::OPTION_BRIEFING_POOL ]['x_61']['used_in'] );
$T::add_to_briefing_pool( [], $now + $T::BRIEFING_POOL_TTL + 3600 );
st_check( 'briefing: old pool entries dropped', [] === $GLOBALS['OPTIONS_STORE'][ $T::OPTION_BRIEFING_POOL ] );
// Too old for the age window: not offered even if unused.
st_reset( [ 'presshub_ai_briefing_sources' => $sources, 'presshub_ai_social_trending_briefing_enabled' => 1 ] );
$T::add_to_briefing_pool( [ $T::normalize_item( st_post( 'x', '66', 300, 30 ), $now ) ], $now );
st_check( 'briefing: posts past the age window skipped', [] === $T::take_for_briefing( '2026-11-15', 'morning', $now + 25 * 3600 ) );
// finalize_run feeds the pool.
st_reset();
$GLOBALS['OPTIONS_STORE'][ $T::OPTION_CANDIDATES ] = [ 'x_67' => $T::normalize_item( st_post( 'x', '67', 300, 30 ), $now ) ];
$T::finalize_run( $now );
st_check( 'briefing: a run adds its picks to the pool', isset( $GLOBALS['OPTIONS_STORE'][ $T::OPTION_BRIEFING_POOL ]['x_67'] ) );

st_reset( [ 'presshub_ai_social_trending_times' => '08:00, 14:00, 22:00' ] );
$GLOBALS['WP_INSERTED_POSTS'] = [];
$early = 1794634200; // 2026-11-14 07:30 local (UTC+2)
$early_plan = $T::get_worker_plan( false, $early );
$GLOBALS['ST_NOW'] = $early;
$early_res  = $T::ingest_worker_posts( $early_plan['run_id'], [ st_post( 'x', '61', 500, 30 ) ], [], $early );
unset( $GLOBALS['ST_NOW'] );
$early_ins  = $GLOBALS['WP_INSERTED_POSTS'][0] ?? [];
st_check( 'hold: an early roundup is inserted as a scheduled post for its 08:00 slot', ( $early_res['post_id'] ?? 0 ) > 0 && 'future' === ( $early_ins['post_status'] ?? '' ) && '2026-11-14 08:00:00' === ( $early_ins['post_date'] ?? '' ) && '2026-11-14 06:00:00' === ( $early_ins['post_date_gmt'] ?? '' ) );

// =========================================================================
// AI summary at the top of the roundup
// =========================================================================
st_reset( [ 'presshub_ai_social_trending_summary_enabled' => 1 ] );
$GLOBALS['WP_INSERTED_POSTS'] = [];
$sum_calls = [];
$T::$summary_caller = static function ( $sys, $user ) use ( &$sum_calls ) {
    $sum_calls[] = $user;
    return '```json' . "\n" . '{"summary":"Συζήτηση για <b>το Κυπριακό</b> https://evil.example/x και τις εκλογές."}' . "\n```";
};
$plan = $T::get_worker_plan( false, $now );
$res  = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '301', 500, 30, [ 'text' => 'Κυπριακό: νέα συνάντηση' ] ), st_post( 'tiktok', '302', 400, 30 ) ], [], $now );
$pid  = (int) ( $res['post_id'] ?? 0 );
$body = (string) ( $GLOBALS['POSTS_STORE'][ $pid ]['post_content'] ?? '' );
st_check( 'summary: AI asked once with the posts in the prompt', 1 === count( $sum_calls ) && false !== strpos( $sum_calls[0], 'Κυπριακό: νέα συνάντηση' ) && false !== strpos( $sum_calls[0], '1. [X] Account 301' ) && false === strpos( $sum_calls[0], '{posts}' ) );
st_check( 'summary: first block of the post, tags and links stripped', 0 === strpos( $body, '<!-- wp:paragraph {"className":"presshub-trending-summary"} -->' ) && false !== strpos( $body, '<p class="presshub-trending-summary">Συζήτηση για το Κυπριακό και τις εκλογές.</p>' ) && false === strpos( $body, 'evil.example' ) && strpos( $body, 'presshub-trending-summary' ) < strpos( $body, 'presshub-trending-intro' ) );
st_check( 'summary: stored on the post with the posts hash', is_array( $GLOBALS['POST_META_STORE'][ $pid ][ $T::META_SUMMARY ] ?? null ) && $T::summary_hash( [ [ 'key' => 'x_301' ], [ 'key' => 'tiktok_302' ] ] ) === $GLOBALS['POST_META_STORE'][ $pid ][ $T::META_SUMMARY ]['hash'] );
// Same posts on the next refresh: reused, no new AI call.
$plan = $T::get_worker_plan( false, $now + 6 * 3600 );
$res2 = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '301', 900, 30, [ 'text' => 'Κυπριακό: νέα συνάντηση' ] ), st_post( 'tiktok', '302', 400, 30 ) ], [], $now + 6 * 3600 );
st_check( 'summary: same posts reuse the stored summary', $pid === (int) ( $res2['post_id'] ?? 0 ) && 1 === count( $sum_calls ) && false !== strpos( (string) $GLOBALS['POSTS_STORE'][ $pid ]['post_content'], 'Συζήτηση για το Κυπριακό' ) );
// Different posts: written again; an AI failure leaves the roundup without a summary.
$T::$summary_caller = static function () use ( &$sum_calls ) { $sum_calls[] = 'fail'; return new WP_Error( 'http', 'quota' ); };
$plan = $T::get_worker_plan( false, $now + 12 * 3600 );
$res3 = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '303', 900, 30 ) ], [], $now + 12 * 3600 );
$body3 = (string) ( $GLOBALS['POSTS_STORE'][ (int) $res3['post_id'] ]['post_content'] ?? '' );
st_check( 'summary: new posts call the AI again; failure publishes without it', 2 === count( $sum_calls ) && (int) $res3['post_id'] > 0 && false === strpos( $body3, 'presshub-trending-summary' ) && false !== strpos( $body3, 'presshub-trending-intro' ) );
// Switched off: no AI call.
st_reset();
$T::$summary_caller = static function () use ( &$sum_calls ) { $sum_calls[] = 'off'; return '{"summary":"x"}'; };
$plan = $T::get_worker_plan( false, $now );
$T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '304', 500, 30 ) ], [], $now );
st_check( 'summary: disabled setting skips the AI', 2 === count( $sum_calls ) );
st_check( 'summary: parse rejects replies without a summary', is_wp_error( $T::parse_summary( 'not json' ) ) && is_wp_error( $T::parse_summary( '{"summary":"  "}' ) ) );
st_check( 'summary: long replies capped', mb_strlen( $T::parse_summary( '{"summary":"' . str_repeat( 'α', 2000 ) . '"}' ) ) <= $T::SUMMARY_MAX_CHARS + 1 );
st_check( 'front css: summary styled', false !== strpos( $T::front_css(), '.presshub-trending-summary' ) );
$T::$summary_caller = null;

// Roundups saved before 2.40.0: bare facebook.com/<id> plugin blocks become link cards on display.
$legacy = '<div class="presshub-trending-embed presshub-trending-embed-facebook"><div class="fb-video" data-href="https://www.facebook.com/1786820783453934" data-width="500" data-show-text="true" data-lazy="true"><blockquote cite="https://www.facebook.com/1786820783453934" class="fb-xfbml-parse-ignore"><p><a href="https://www.facebook.com/1786820783453934">x</a></p></blockquote></div></div>'
    . '<div class="presshub-trending-embed presshub-trending-embed-facebook"><div class="fb-video" data-href="https://www.facebook.com/reel/1026139433848847" data-width="500"></div></div>'
    . '<div class="presshub-trending-embed presshub-trending-embed-facebook"><div class="fb-post" data-href="https://www.facebook.com/VoltCyprus/posts/pfbid0j9" data-width="500"></div></div>';
$fixed = $T::filter_legacy_facebook_embeds( $legacy );
st_check( 'legacy: bare Facebook link loses the plugin class, keeps its link', false !== strpos( $fixed, '<div class="presshub-trending-fb-link" data-href="https://www.facebook.com/1786820783453934"' ) && false !== strpos( $fixed, '<a href="https://www.facebook.com/1786820783453934">' ) );
st_check( 'legacy: reel and posts links untouched', false !== strpos( $fixed, '<div class="fb-video" data-href="https://www.facebook.com/reel/1026139433848847"' ) && false !== strpos( $fixed, '<div class="fb-post" data-href="https://www.facebook.com/VoltCyprus/posts/pfbid0j9"' ) );
st_check( 'legacy: other content untouched', '<div class="fb-video" data-href="https://www.facebook.com/123"></div>' === $T::filter_legacy_facebook_embeds( '<div class="fb-video" data-href="https://www.facebook.com/123"></div>' ) );

// Items meta survives WordPress's unslash (2.87.1): update_post_meta() and meta_input
// strip backslashes, so unslashed JSON lost its quotes' escapes and its \uXXXX letters.
st_reset();
$GLOBALS['ST_NOW'] = $now;
$plan   = $T::get_worker_plan( false, $now );
$tricky = 'Ο "Πρόεδρος" είπε: C:\\path 😀';
$res    = $T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '71', 500, 60, [ 'text' => $tricky ] ) ], [], $now );
// The stubs unslash meta as WordPress does, so the store holds what the site would.
$back   = json_decode( (string) ( $GLOBALS['POST_META_STORE'][ $res['post_id'] ][ $T::META_ITEMS ] ?? '' ), true );
st_check( 'items meta: decodes after unslash (new post)', is_array( $back ) && $tricky === ( $back[0]['text'] ?? null ) );
// Same day: the update path (update_post_meta), read back by the short's items().
$later = $now + 6 * 3600 + 5;
$GLOBALS['ST_NOW'] = $later;
$plan  = $T::get_worker_plan( false, $later );
$T::ingest_worker_posts( $plan['run_id'], [ st_post( 'x', '72', 800, 10, [ 'text' => $tricky ] ) ], [], $later );
$short_items = PressHub_Social_Trending_Short::items( $res['post_id'] );
st_check( 'items meta: decodes after unslash (update), the short sees the posts', 1 <= count( $short_items ) && $tricky === ( $short_items[0]['text'] ?? null ) );
unset( $GLOBALS['ST_NOW'] );

// =========================================================================
// 12. Daily schedule (#337)
// =========================================================================
// Use the Cyprus site time zone (wp_timezone()) so summer and winter times are right.
function st_local( string $local ): int {
    return ( new DateTimeImmutable( $local, new DateTimeZone( 'Europe/Nicosia' ) ) )->getTimestamp();
}
st_reset( [
    'timezone_string'                       => 'Europe/Nicosia',
    'presshub_ai_social_trending_times'     => '08:00, 14:00, 22:00',
    'presshub_ai_social_trending_state'     => [],
] );
// Due window: starts RUN_LEAD_SEC before the slot, skipped once more than SLOT_LATE_SEC late.
$slot8 = st_local( '2026-11-14 08:00:00' );
$lead  = method_exists( $T, 'run_lead_sec' ) ? $T::run_lead_sec() : ( defined( 'PressHub_AI_Social_Trending::RUN_LEAD_SEC' ) ? $T::RUN_LEAD_SEC : 2400 );
st_check( 'schedule: run lead defaults to 40 minutes', 2400 === $lead );
st_check( 'schedule: not due before slot minus lead', method_exists( $T, 'due_slot' ) && null === $T::due_slot( $slot8 - $lead - 1, 0 ) );
st_check( 'schedule: due at slot minus lead', method_exists( $T, 'due_slot' ) && $slot8 === $T::due_slot( $slot8 - $lead, 0 ) );
st_check( 'schedule: still due in the lead window before the slot', method_exists( $T, 'due_slot' ) && $slot8 === $T::due_slot( $slot8 - 60, 0 ) );
st_check( 'schedule: due up to two hours late', method_exists( $T, 'due_slot' ) && $slot8 === $T::due_slot( $slot8 + 7200, 0 ) );
st_check( 'schedule: missed slot older than two hours is skipped', method_exists( $T, 'due_slot' ) && null === $T::due_slot( $slot8 + 7201, 0 ) );
st_check( 'schedule: a slot whose start is not after last_run is not due twice', method_exists( $T, 'due_slot' ) && null === $T::due_slot( $slot8 - $lead, $slot8 - $lead ) && $slot8 === $T::due_slot( $slot8 - $lead, $slot8 - $lead - 1 ) );

// Starts at slot minus lead; finishes early -> future post at the slot in site time.
st_reset( [ 'timezone_string' => 'Europe/Nicosia', 'presshub_ai_social_trending_times' => '12:00, 18:00' ] );
$slot12 = st_local( '2026-11-14 12:00:00' );
$GLOBALS['ST_NOW'] = $slot12 - $lead + 60; // 11:21 local
$started = $T::maybe_start_run( $slot12 - $lead + 60 );
st_check( 'schedule: run starts at its slot start (not 08:00)', is_array( $started ) && $slot12 === (int) ( $started['slot'] ?? -1 ) );
$GLOBALS['OPTIONS_STORE'][ $T::OPTION_CANDIDATES ] = [ 'x_501' => $T::normalize_item( st_post( 'x', '501', 300, 30 ), $slot12 - 600 ) ];
$pid_early = $T::finalize_run( $slot12 - 600 ); // 11:50 local, before the 12:00 slot
$ins_early = $GLOBALS['WP_INSERTED_POSTS'][0] ?? [];
st_check( 'schedule: early finish is saved as a future post for the slot', $pid_early > 0 && 'future' === ( $ins_early['post_status'] ?? '' ) && '2026-11-14 12:00:00' === ( $ins_early['post_date'] ?? '' ) && '2026-11-14 10:00:00' === ( $ins_early['post_date_gmt'] ?? '' ) );
st_check( 'schedule: closed run clears its slot', 0 === (int) ( $T::get_state()['slot'] ?? -1 ) );

// Finishes late -> published at once.
st_reset( [ 'timezone_string' => 'Europe/Nicosia', 'presshub_ai_social_trending_times' => '08:00, 14:00, 22:00' ] );
$GLOBALS['ST_NOW'] = $slot8 + 3600; // 09:00 local, an hour late
$late_started = $T::maybe_start_run( $slot8 + 3600 );
st_check( 'schedule: a late run still starts within the two-hour window', is_array( $late_started ) && $slot8 === (int) ( $late_started['slot'] ?? -1 ) );
$GLOBALS['OPTIONS_STORE'][ $T::OPTION_CANDIDATES ] = [ 'x_502' => $T::normalize_item( st_post( 'x', '502', 300, 30 ), $slot8 + 3600 ) ];
$pid_late = $T::finalize_run( $slot8 + 4200 ); // 09:10 local
$ins_late = $GLOBALS['WP_INSERTED_POSTS'][0] ?? [];
st_check( 'schedule: late finish is published immediately', $pid_late > 0 && 'publish' === ( $ins_late['post_status'] ?? '' ) );

// No run in the old quiet hours: a 03:00 configured slot does start.
st_reset( [ 'timezone_string' => 'Europe/Nicosia', 'presshub_ai_social_trending_times' => '03:00', 'presshub_ai_social_trending_quiet_from_hour' => 0, 'presshub_ai_social_trending_quiet_until_hour' => 6 ] );
$slot3 = st_local( '2026-11-14 03:00:00' );
$GLOBALS['ST_NOW'] = $slot3 - 1800; // 02:30 local
st_check( 'schedule: old quiet hours no longer block a configured night slot', method_exists( $T, 'due_slot' ) && null !== $T::maybe_start_run( $slot3 - 1800 ) );

// Refresh now ignores the schedule and publishes at once.
st_reset( [ 'timezone_string' => 'Europe/Nicosia', 'presshub_ai_social_trending_times' => '22:00' ] );
$forced = $T::maybe_start_run( st_local( '2026-11-14 12:00:00' ), true );
st_check( 'schedule: Refresh now starts outside any slot and publishes at once', is_array( $forced ) && 0 === (int) ( $forced['slot'] ?? -1 ) );
$GLOBALS['OPTIONS_STORE'][ $T::OPTION_CANDIDATES ] = [ 'x_503' => $T::normalize_item( st_post( 'x', '503', 300, 30 ), st_local( '2026-11-14 12:00:00' ) ) ];
$pid_forced = $T::finalize_run( st_local( '2026-11-14 12:01:00' ) );
st_check( 'schedule: Refresh now post is published now', $pid_forced > 0 && 'publish' === ( $GLOBALS['WP_INSERTED_POSTS'][0]['post_status'] ?? '' ) );

// Next slot start and the next few go-live times, in site time.
st_reset( [ 'timezone_string' => 'Europe/Nicosia', 'presshub_ai_social_trending_times' => '08:00, 14:00, 22:00' ] );
$noon = st_local( '2026-11-14 12:00:00' );
st_check( 'schedule: next slot start is the next time minus lead', method_exists( $T, 'next_slot_start' ) && ( st_local( '2026-11-14 14:00:00' ) - $lead ) === $T::next_slot_start( $noon ) );
$next = method_exists( $T, 'next_slot_times' ) ? $T::next_slot_times( $noon, 3 ) : [];
st_check( 'schedule: next three go-live times across midnight', [ st_local( '2026-11-14 14:00:00' ), st_local( '2026-11-14 22:00:00' ), st_local( '2026-11-15 08:00:00' ) ] === $next );
// Summer time: 08:00 Nicosia is 05:00 UTC, not 06:00 UTC.
st_check( 'schedule: uses wp_timezone() in summer time', method_exists( $T, 'due_slot' ) && st_local( '2026-07-14 08:00:00' ) === $T::due_slot( st_local( '2026-07-14 07:30:00' ), 0 ) );
st_check( 'schedule: summer 08:00 Nicosia is 05:00 UTC', '2026-07-14T05:00:00+00:00' === gmdate( 'c', st_local( '2026-07-14 08:00:00' ) ) );

// Single cron event at the next slot start; rescheduled when times change; due event not pushed out.
$slot_hook = defined( $T . '::SLOT_HOOK' ) ? $T::SLOT_HOOK : 'presshub_ai_social_trending_slot';
st_reset( [ 'timezone_string' => 'Europe/Nicosia', 'presshub_ai_social_trending_times' => '08:00, 14:00, 22:00' ] );
$GLOBALS['NEXT_SCHEDULED']   = [];
$GLOBALS['SCHEDULED_EVENTS'] = [];
$GLOBALS['UNSCHEDULED_EVENTS'] = [];
$next14 = st_local( '2026-11-14 14:00:00' ) - $lead;
$sched = method_exists( $T, 'schedule_next_slot' ) ? $T::schedule_next_slot( $noon ) : 0;
$first_ev = $GLOBALS['SCHEDULED_EVENTS'][0] ?? [];
st_check( 'schedule: single event at the next slot start', $next14 === $sched && $next14 === ( $first_ev['time'] ?? 0 ) && $slot_hook === ( $first_ev['hook'] ?? '' ) && 1 === count( $GLOBALS['SCHEDULED_EVENTS'] ) );
// WordPress records the event for wp_next_scheduled(); the stub only records SCHEDULED_EVENTS.
$GLOBALS['NEXT_SCHEDULED'][ $slot_hook ] = $next14;
$again_sched = method_exists( $T, 'schedule_next_slot' ) ? $T::schedule_next_slot( $noon ) : 0;
st_check( 'schedule: scheduled once, not duplicated', $again_sched === $sched && 1 === count( $GLOBALS['SCHEDULED_EVENTS'] ) );
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_times'] = '09:00, 21:00';
$changed_sched = method_exists( $T, 'schedule_next_slot' ) ? $T::schedule_next_slot( $noon ) : 0;
$new_ev = end( $GLOBALS['SCHEDULED_EVENTS'] );
st_check( 'schedule: changing times moves the event to the new next slot start', ( st_local( '2026-11-14 21:00:00' ) - $lead ) === $changed_sched && ( st_local( '2026-11-14 21:00:00' ) - $lead ) === ( $new_ev['time'] ?? 0 ) && $slot_hook === ( $new_ev['hook'] ?? '' ) );
// At the slot start the due event stays where it is, so it can fire on time.
$start14 = st_local( '2026-11-14 14:00:00' ) - $lead;
$GLOBALS['NEXT_SCHEDULED'][ $slot_hook ] = $start14;
$kept_due = method_exists( $T, 'schedule_next_slot' ) ? $T::schedule_next_slot( $start14 ) : 0;
st_check( 'schedule: a due event is left to fire, not pushed to the next slot', $start14 === $kept_due );
$GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_enabled'] = 0;
$off_sched = method_exists( $T, 'schedule_next_slot' ) ? $T::schedule_next_slot( $noon ) : -1;
st_check( 'schedule: disabling the roundup clears the slot event', 0 === $off_sched && empty( $GLOBALS['NEXT_SCHEDULED'][ $slot_hook ] ) );

// The one-time move of the old schedule goes through PressHub_Settings_Cleanup (rule 4.3).
st_check( 'cleanup: no separate migrate routine or flag in the trending class', ! method_exists( $T, 'maybe_migrate_schedule' ) && ! defined( $T . '::MIGRATED_OPTION' ) && ! method_exists( $T, 'times_from_legacy_schedule' ) );
$run_cleanup_5 = static function ( array $old, ?string $existing = null ) use ( $T ) {
    st_reset( $old );
    unset( $GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_times'] );
    if ( null !== $existing ) {
        $GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_times'] = $existing;
    }
    $GLOBALS['OPTIONS_STORE'][ PressHub_Settings_Cleanup::VERSION_OPTION ] = 4;
    $report = PressHub_Settings_Cleanup::run();
    return [ $GLOBALS['OPTIONS_STORE'], $report ];
};
$live_old = [
    'presshub_ai_social_trending_interval_hours'  => 8,
    'presshub_ai_social_trending_quiet_from_hour' => 0,
    'presshub_ai_social_trending_quiet_until_hour' => 6,
    'presshub_ai_social_trending_share_after_hour' => 8,
];
[ $st5, $rep5 ] = $run_cleanup_5( $live_old );
st_check( 'cleanup 5: old live values become 08:00, 14:00, 22:00', method_exists( 'PressHub_Settings_Cleanup', 'run' ) && '08:00, 14:00, 22:00' === ( $st5['presshub_ai_social_trending_times'] ?? '' ) );
st_check( 'cleanup 5: old rows deleted and reported as copied', empty( array_intersect( array_keys( $live_old ), array_keys( $st5 ) ) ) && empty( array_diff_key( $live_old, array_intersect_key( (array) ( $rep5['copied'] ?? [] ), $live_old ) ) ) );
[ $st5, $rep5 ] = $run_cleanup_5( [
    'presshub_ai_social_trending_interval_hours'  => 6,
    'presshub_ai_social_trending_quiet_from_hour' => 0,
    'presshub_ai_social_trending_quiet_until_hour' => 6,
    'presshub_ai_social_trending_share_after_hour' => 8,
] );
st_check( 'cleanup 5: custom interval and share-after raised to the hour', '08:00, 12:00, 18:00' === ( $st5['presshub_ai_social_trending_times'] ?? '' ) );
[ $st5, $rep5 ] = $run_cleanup_5( [
    'presshub_ai_social_trending_interval_hours'  => 8,
    'presshub_ai_social_trending_quiet_from_hour' => 22,
    'presshub_ai_social_trending_quiet_until_hour' => 6,
    'presshub_ai_social_trending_share_after_hour' => 0,
] );
st_check( 'cleanup 5: wrapping quiet hours and share-after 0', '06:00, 14:00' === ( $st5['presshub_ai_social_trending_times'] ?? '' ) );
[ $st5, $rep5 ] = $run_cleanup_5( $live_old, '09:30' );
st_check( 'cleanup 5: an existing times setting is never overwritten', '09:30' === ( $st5['presshub_ai_social_trending_times'] ?? '' ) && empty( array_intersect_key( (array) ( $rep5['copied'] ?? [] ), $live_old ) ) );

// Section save refuses malformed times with a field error and writes nothing.
st_reset( [ 'timezone_string' => 'Europe/Nicosia', 'presshub_ai_social_trending_times' => '08:00, 14:00, 22:00' ] );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'manage_options', 'edit_others_posts', 'edit_posts' ];
$handlers = class_exists( 'PressHub_AI_Ajax_Handlers' ) ? new PressHub_AI_Ajax_Handlers() : null;
$refused  = $handlers ? $handlers->perform_section_save( 'social-listening', [ 'presshub_ai_social_trending_times' => '08:00, 25:00' ] ) : [];
st_check( 'schedule: section save refuses a bad time with a field error', ! empty( $refused ) && empty( $refused['ok'] ) && isset( $refused['field_errors']['presshub_ai_social_trending_times'] ) );
st_check( 'schedule: refused save writes nothing', '08:00, 14:00, 22:00' === ( $GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_times'] ?? '' ) );
$saved_ok = $handlers ? $handlers->perform_section_save( 'social-listening', [ 'presshub_ai_social_trending_times' => '07:30, 12:30, 17:00, 21:00' ] ) : [];
st_check( 'schedule: section save stores a valid list', ! empty( $saved_ok['ok'] ) && '07:30, 12:30, 17:00, 21:00' === ( $GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_times'] ?? '' ) && ! isset( $GLOBALS['OPTIONS_STORE']['presshub_ai_social_trending_interval_hours'] ) );

if ( $failures > 0 ) {
    fwrite( STDERR, "{$failures} failure(s)\n" );
    exit( 1 );
}
echo "OK\n";
