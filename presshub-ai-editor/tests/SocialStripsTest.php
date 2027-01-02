<?php
/**
 * Social Media Strips tests:
 *  1. All 12 settings register with matching defaults, sanitize and clamp properly.
 *  2. Popular strip reads only published Social Queue jobs for allowed platforms, respects count, and falls back to WP post permalink/thumbnail.
 *  3. Trending strip reads Trending in Cyprus roundup items, filters platforms, deduplicates, ranks by engagement/score, and resolves photo_image attachments.
 *  4. get_strips_for_placement() returns independent strips for the same or different slots.
 *  5. Theme renderer outputs horizontal and vertical strips with aligned arrow buttons and escaped content.
 */

if ( ! function_exists( 'add_meta_box' ) ) { function add_meta_box( ...$a ) { return true; } }
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { return true; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
if ( ! function_exists( 'delete_post_meta' ) ) { function delete_post_meta( $post_id, $key, $value = '' ) { unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] ); return true; } }
if ( ! function_exists( 'add_shortcode' ) ) { function add_shortcode( $tag, $cb ) { $GLOBALS['SHORTCODES'][ $tag ] = $cb; } }
if ( ! function_exists( 'wp_get_attachment_image_url' ) ) {
    function wp_get_attachment_image_url( $id, $size = 'medium' ) {
        return $GLOBALS['MOCK_ATTACHMENTS'][ (int) $id ] ?? false;
    }
}
if ( ! function_exists( 'get_the_post_thumbnail_url' ) ) {
    function get_the_post_thumbnail_url( $post_id, $size = 'medium' ) {
        return $GLOBALS['MOCK_THUMBS'][ (int) $post_id ] ?? false;
    }
}
if ( ! function_exists( 'get_permalink' ) ) {
    function get_permalink( $post_id ) {
        return 'https://example.test/post/' . (int) $post_id . '/';
    }
}

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';
require_once dirname( __DIR__, 2 ) . '/presshub-minimalista/inc/social-strips.php';

$checks   = 0;
$failures = 0;
function ss_check( string $label, bool $ok ): void {
    global $checks, $failures;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$S = 'PressHub_Social_Settings_Storage';
$S::register_options();

// 1. Settings defaults & sanitization/clamping.
ss_check( 'Popular enabled defaults to false', false === $S::get_social_strip_popular_enabled() );
ss_check( 'Trending enabled defaults to false', false === $S::get_social_strip_trending_enabled() );
ss_check( 'Popular count clamps min to 1', 1 === $S::sanitize_social_strip_popular_count( -5 ) );
ss_check( 'Popular count clamps max to 30', 30 === $S::sanitize_social_strip_popular_count( 99 ) );
ss_check( 'Trending count clamps max to 30', 30 === $S::sanitize_social_strip_trending_count( 50 ) );
ss_check( 'Invalid placement falls back to default', 'after_header' === $S::sanitize_social_strip_popular_placement( 'bogus_slot' ) );
ss_check( 'Valid vertical orientation kept', 'vertical' === $S::sanitize_social_strip_trending_orientation( 'vertical' ) );
ss_check( 'Invalid orientation falls back to horizontal', 'horizontal' === $S::sanitize_social_strip_trending_orientation( 'diagonal' ) );
ss_check( 'Popular platforms filter out invalid values', [ 'twitter', 'facebook' ] === $S::sanitize_social_strip_popular_platforms( [ 'twitter', 'myspace', 'facebook' ] ) );
ss_check( 'Empty platforms array stays empty', [] === $S::sanitize_social_strip_popular_platforms( [] ) );

// 2. Popular strip from published Social Queue jobs.
PressHub_Social_Queue::reset_memory_store();
$GLOBALS['POSTS_STORE'] = [
    101 => (object) [ 'ID' => 101, 'post_title' => 'Cyprus Energy Update', 'comment_count' => 8, 'post_status' => 'publish' ],
    102 => (object) [ 'ID' => 102, 'post_title' => 'Limassol Port News', 'comment_count' => 2, 'post_status' => 'publish' ],
    103 => (object) [ 'ID' => 103, 'post_title' => 'Pending Draft Post', 'comment_count' => 50, 'post_status' => 'publish' ],
];
$GLOBALS['MOCK_THUMBS'] = [ 102 => 'https://example.test/thumb-102.jpg' ];

$j1 = PressHub_Social_Queue::enqueue( [
    'post_id'           => 101,
    'platform'          => 'twitter',
    'engine'            => 'automation',
    'status'            => 'published',
    'post_copy'         => 'Energy update tweet https://example.test/101',
    'media_url'         => 'https://example.test/img-101.jpg',
    'media_type'        => 'image',
    'external_post_url' => 'https://x.com/presshub/status/111',
    'dispatched_at'     => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
] );
$j2 = PressHub_Social_Queue::enqueue( [
    'post_id'       => 102,
    'platform'      => 'facebook',
    'engine'        => 'api',
    'status'        => 'published',
    'post_copy'     => 'Limassol port update!',
    'dispatched_at' => gmdate( 'Y-m-d H:i:s', time() - 1800 ),
] );
// Pending job must never appear.
PressHub_Social_Queue::enqueue( [
    'post_id'   => 103,
    'platform'  => 'twitter',
    'engine'    => 'automation',
    'status'    => 'pending',
    'post_copy' => 'Not published yet',
] );

$pop = PressHub_Social_Strips::get_popular_items( 10, [ 'twitter', 'facebook' ] );
ss_check( 'Popular returns only 2 published jobs', count( $pop ) === 2 );
ss_check( 'Popular orders higher-comment post first', 'popular_' . $j1 === ( $pop[0]['id'] ?? '' ) );
ss_check( 'Popular uses external URL and media URL when present', 'https://x.com/presshub/status/111' === $pop[0]['url'] && 'https://example.test/img-101.jpg' === $pop[0]['image_url'] );
ss_check( 'Popular falls back to WP permalink and thumbnail', 'https://example.test/post/102/' === $pop[1]['url'] && 'https://example.test/thumb-102.jpg' === $pop[1]['image_url'] );

$pop_fb_only = PressHub_Social_Strips::get_popular_items( 10, [ 'facebook' ] );
ss_check( 'Popular respects platform filter', count( $pop_fb_only ) === 1 && 'facebook' === $pop_fb_only[0]['platform'] );

// 3. Trending strip from PressHub_AI_Social_Trending roundup posts.
$trending_items = [
    [
        'key'         => 'x_9001',
        'platform'    => 'x',
        'id'          => '9001',
        'handle'      => 'cynews',
        'author_name' => 'Cyprus News',
        'url'         => 'https://x.com/cynews/status/9001',
        'text'        => 'Breaking development in Nicosia today <script>alert(1)</script>',
        'created_ts'  => time() - 600,
        'thumbnail'   => 'https://pbs.twimg.com/media/9001.jpg',
        'likes'       => 500,
        'comments'    => 40,
        'shares'      => 120,
        'views'       => 15000,
    ],
    [
        'key'         => 'tiktok_8001',
        'platform'    => 'tiktok',
        'id'          => '8001',
        'handle'      => 'cypulse',
        'author_name' => 'CyPulse',
        'url'         => 'https://www.tiktok.com/@cypulse/photo/8001',
        'text'        => 'Viral photo post from Limassol',
        'created_ts'  => time() - 900,
        'likes'       => 100,
        'comments'    => 10,
        'shares'      => 20,
    ],
    // Duplicate of x_9001 should be deduped.
    [
        'key'         => 'x_9001',
        'platform'    => 'x',
        'id'          => '9001',
        'url'         => 'https://x.com/cynews/status/9001',
        'text'        => 'Duplicate entry',
        'created_ts'  => time() - 600,
        'likes'       => 500,
    ],
];
$GLOBALS['OPTIONS_STORE'][ PressHub_AI_Social_Trending::OPTION_POSTS ]  = [ '2027-01-02' => 555 ];
$GLOBALS['OPTIONS_STORE'][ PressHub_AI_Social_Trending::OPTION_IMAGES ] = [ 'tiktok_8001' => 77 ];
$GLOBALS['MOCK_ATTACHMENTS']                                            = [ 77 => 'https://example.test/media/tiktok-77.jpg' ];
$GLOBALS['POST_META_STORE'][555][ PressHub_AI_Social_Trending::META_ITEMS ] = wp_json_encode( $trending_items );

$tr = PressHub_Social_Strips::get_trending_items( 10, [ 'x', 'tiktok' ] );
ss_check( 'Trending deduplicates items', count( $tr ) === 2 );
ss_check( 'Trending ranks higher engagement first', 'x_9001' === str_replace( 'trending_', '', $tr[0]['id'] ) );
ss_check( 'Trending resolves TikTok photo attachment URL', 'https://example.test/media/tiktok-77.jpg' === $tr[1]['image_url'] );

// 4. Placement lookup with both strips enabled independently.
$GLOBALS['OPTIONS_STORE']['presshub_social_strip_popular_enabled']      = 1;
$GLOBALS['OPTIONS_STORE']['presshub_social_strip_popular_placement']    = 'after_header';
$GLOBALS['OPTIONS_STORE']['presshub_social_strip_popular_orientation']  = 'horizontal';
$GLOBALS['OPTIONS_STORE']['presshub_social_strip_trending_enabled']     = 1;
$GLOBALS['OPTIONS_STORE']['presshub_social_strip_trending_placement']   = 'sidebar';
$GLOBALS['OPTIONS_STORE']['presshub_social_strip_trending_orientation'] = 'vertical';

$hdr_strips = PressHub_Social_Strips::get_strips_for_placement( 'after_header' );
$sb_strips  = PressHub_Social_Strips::get_strips_for_placement( 'sidebar' );
ss_check( 'after_header returns only popular strip', count( $hdr_strips ) === 1 && 'popular' === $hdr_strips[0]['type'] );
ss_check( 'sidebar returns only trending strip', count( $sb_strips ) === 1 && 'trending' === $sb_strips[0]['type'] );

// 5. Theme renderer outputs horizontal and vertical strips with aligned arrows & escaping.
ob_start();
presshub_minimalista_render_social_strip( $hdr_strips[0], false );
$html_h = (string) ob_get_clean();
ss_check( 'Horizontal strip has data-orientation="horizontal"', false !== strpos( $html_h, 'data-orientation="horizontal"' ) );
ss_check( 'Horizontal strip renders prev/next arrow buttons', false !== strpos( $html_h, 'phm-strip-prev' ) && false !== strpos( $html_h, 'phm-strip-next' ) );
ss_check( 'Horizontal strip contains Popular title', false !== strpos( $html_h, 'Popular on Social' ) );

ob_start();
presshub_minimalista_render_social_strip( $sb_strips[0], true );
$html_v = (string) ob_get_clean();
ss_check( 'Vertical sidebar strip has vertical and sidebar classes', false !== strpos( $html_v, 'phm-social-strip--vertical' ) && false !== strpos( $html_v, 'phm-social-strip--sidebar' ) );
ss_check( 'Vertical strip escapes script tags in trending text', false === strpos( $html_v, '<script>' ) );

// Shortcode registered.
ss_check( 'Shortcode presshub_social_strip is registered', isset( $GLOBALS['SHORTCODES']['presshub_social_strip'] ) );

// Multi-byte Greek UTF-8 truncation must never split a character and produce invalid UTF-8 (blank esc_html title).
$greek_item = [
    'key'        => 'facebook_6004',
    'platform'   => 'facebook',
    'id'         => '6004',
    'handle'     => 'presshubcy',
    'author_name'=> 'PressHub Cyprus',
    'url'        => 'https://www.facebook.com/presshubcy/posts/6004',
    'text'       => 'Τι σημαίνουν οι νέες διπλωματικές κινήσεις για την ενέργεια στην Κύπρο και την Ανατολική Μεσόγειο;',
    'created_ts' => time() - 100,
    'likes'      => 100,
    'comments'   => 10,
    'shares'     => 5,
];
$GLOBALS['OPTIONS_STORE'][ PressHub_AI_Social_Trending::OPTION_POSTS ] = [ '2027-01-03' => 666 ];
$GLOBALS['POST_META_STORE'][666][ PressHub_AI_Social_Trending::META_ITEMS ] = wp_json_encode( [ $greek_item ] );
$gr_items = PressHub_Social_Strips::get_trending_items( 5, [ 'facebook' ] );
ss_check( 'Greek trending title is valid UTF-8 and non-empty after truncation',
    count( $gr_items ) === 1
    && '' !== trim( (string) ( $gr_items[0]['title'] ?? '' ) )
    && 1 === preg_match( '//u', (string) $gr_items[0]['title'] )
);
ss_check( 'Horizontal strip renders prev arrow disabled initially', false !== strpos( $html_h, 'disabled="disabled"' ) && false !== strpos( $html_h, 'aria-disabled="true"' ) );

echo "SocialStripsTest: {$checks} checks, {$failures} failures\n";
if ( $failures > 0 ) {
    exit( 1 );
}
echo "OK\n";
