<?php
/**
 * LightStoryTest — the daily light story (2.100.0).
 *
 * Test cases:
 *   1. Settings: off by default, hour 18 clamped to 0–23, category Χαμόγελο, prompt seeded
 *      from social_light_story.txt with its placeholders.
 *   2. due(): only with the switch on, from the hour, once a day; a failed day is tried
 *      again up to MAX_ATTEMPTS.
 *   3. candidates(): morning and noon harvest, without empty items, duplicates or sources
 *      an earlier light story used.
 *   4. parse(): a pick, "pick": 0, a number outside the list, a missing title, a length
 *      outside the bounds.
 *   5. run(): the AI's pick becomes a post in the category with the source link and the
 *      source meta, goes through the gate to publish, gets its image, and is remembered;
 *      "pick": 0 posts nothing and closes the day; no articles is a retryable failure;
 *      an unusable answer is asked for again once.
 *   6. The short of a light story gets the light story block (and a new plan hash); an
 *      ordinary article does not.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';

if ( ! function_exists( 'plugin_dir_path' ) ) {
    function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
}
if ( ! function_exists( 'plugin_dir_url' ) ) {
    function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; }
}
if ( ! function_exists( 'register_deactivation_hook' ) ) {
    function register_deactivation_hook( $file, $callback ) { $GLOBALS['DEACTIVATION_HOOKS'][] = $callback; }
}
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );

require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$checks   = 0;
$failures = 0;

function ls_check( $label, $condition ) {
    global $failures, $checks;
    $checks++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}

$S = 'PressHub_Social_Settings_Storage';
$L = 'PressHub_Social_Light_Story';

$GLOBALS['UPLOAD_DIR'] = sys_get_temp_dir() . '/presshub-light-story-' . getmypid();
$GLOBALS['WP_GMT_OFFSET'] = 2;

function ls_reset() {
    foreach ( [ 'presshub_social_light_story_enabled', 'presshub_social_light_story_hour', 'presshub_social_light_story_category', PressHub_Social_Light_Story::OPTION_STATE, PressHub_Social_Light_Story::OPTION_RECENT, 'presshub_ai_image_feature_enabled', 'presshub_ai_qa_enabled' ] as $o ) {
        delete_option( $o );
    }
    $GLOBALS['TRANSIENT_STORE']    = [];
    $GLOBALS['WP_INSERTED_POSTS']  = [];
    PressHub_Social_Light_Story::$ai_caller   = null;
    PressHub_Social_Light_Story::$image_maker = null;
}

function ls_article( string $n, string $title, string $text, string $source = 'Φιλελεύθερος' ): array {
    return [ 'url' => 'https://example.cy/news/' . $n, 'title' => $title, 'content' => $text, 'source' => $source ];
}

function ls_harvest( string $date, array $morning, array $noon = [] ): void {
    set_transient( 'presshub_ai_harvest_snapshot_' . $date, [ 'articles' => $morning ], DAY_IN_SECONDS );
    if ( ! empty( $noon ) ) {
        set_transient( 'presshub_ai_harvest_snapshot_noon_' . $date, [ 'articles' => $noon ], DAY_IN_SECONDS );
    }
}

function ls_words( int $n ): string {
    return trim( str_repeat( 'λέξη ', $n ) );
}

// 1. Settings.
ls_reset();
ls_check( 'off by default', false === $S::get_light_story_enabled() );
ls_check( 'hour default 18', 18 === $S::get_light_story_hour() );
ls_check( 'hour clamped high', 23 === $S::sanitize_light_story_hour( 40 ) );
ls_check( 'hour clamped low', 0 === $S::sanitize_light_story_hour( -3 ) );
ls_check( 'hour not a number is the default', 18 === $S::sanitize_light_story_hour( 'abc' ) );
ls_check( 'category default', 'Χαμόγελο' === $S::get_light_story_category() );
ls_check( 'empty category is the default', 'Χαμόγελο' === $S::sanitize_light_story_category( '  ' ) );
delete_option( 'presshub_social_prompt_light_story' );
$prompt = $S::get_light_story_prompt();
foreach ( [ '{articles}', '{recent}', '{date}', '{site_name}', '"pick"' ] as $ph ) {
    ls_check( "prompt has {$ph}", false !== strpos( $prompt, $ph ) );
}
ls_check( 'prompt is a tracked prompt', PressHub_AI_Prompt_Versions::is_tracked( 'presshub_social_prompt_light_story' ) );
ls_check( 'light_story is a generation record kind', in_array( 'light_story', PressHub_AI_Generation_Recorder::KINDS, true ) );
ls_check( 'light story image template defaults to Editorial illustration', 'editorial_illustration' === PressHub_AI_Settings_Storage::get_auto_image_template( 'light_story' ) );

// 2. due().
$day   = '2026-12-04';
$at17  = strtotime( '2026-12-04 15:30:00 UTC' ); // 17:30 site time (UTC+2)
$at19  = strtotime( '2026-12-04 17:10:00 UTC' ); // 19:10 site time
ls_check( 'not due while off', false === $L::due( $at19 ) );
update_option( 'presshub_social_light_story_enabled', true );
ls_check( 'not due before the hour', false === $L::due( $at17 ) );
ls_check( 'due after the hour', true === $L::due( $at19 ) );
update_option( $L::OPTION_STATE, [ 'date' => $day, 'status' => 'done', 'attempts' => 1 ] );
ls_check( 'not due once done', false === $L::due( $at19 ) );
update_option( $L::OPTION_STATE, [ 'date' => $day, 'status' => 'none', 'attempts' => 1 ] );
ls_check( 'not due after a day with nothing light', false === $L::due( $at19 ) );
update_option( $L::OPTION_STATE, [ 'date' => $day, 'status' => 'failed', 'attempts' => 1 ] );
ls_check( 'due again after a failure', true === $L::due( $at19 ) );
update_option( $L::OPTION_STATE, [ 'date' => $day, 'status' => 'failed', 'attempts' => $L::MAX_ATTEMPTS ] );
ls_check( 'given up after MAX_ATTEMPTS', false === $L::due( $at19 ) );
update_option( $L::OPTION_STATE, [ 'date' => '2026-12-03', 'status' => 'done', 'attempts' => 1 ] );
ls_check( 'yesterday done does not block today', true === $L::due( $at19 ) );

// 3. candidates().
ls_reset();
$a1 = ls_article( '1', 'Σκύλος σώθηκε από πυροσβέστες', 'Οι πυροσβέστες έσωσαν έναν σκύλο στη Λεμεσό.' );
$a2 = ls_article( '2', 'Η Βουλή ψήφισε τον προϋπολογισμό', 'Ψηφίστηκε ο προϋπολογισμός.' );
$a3 = ls_article( '3', 'Μαθητές κέρδισαν διεθνές βραβείο', 'Μαθητές από τη Λάρνακα κέρδισαν βραβείο ρομποτικής.' );
ls_harvest( $day, [ $a1, $a2, [ 'url' => 'https://example.cy/empty', 'title' => 'Κενό', 'content' => '' ], [ 'url' => 'not-a-url', 'title' => 'Χ', 'content' => 'κείμενο' ] ], [ $a1, $a3 ] );
$c = $L::candidates( $day );
ls_check( 'three usable candidates, one per URL', 3 === count( $c ) );
ls_check( 'noon articles are included', in_array( $a3['url'], array_column( $c, 'url' ), true ) );
update_option( $L::OPTION_RECENT, [ [ 'url' => $a1['url'], 'title' => 'παλιό', 'date' => '2026-12-01', 'post_id' => 5 ] ] );
ls_check( 'a source used before is left out', ! in_array( $a1['url'], array_column( $L::candidates( $day ), 'url' ), true ) );
$block = $L::articles_block( [ ls_article( '9', 'Τίτλος', str_repeat( 'α', 2000 ), 'Πολίτης' ) ] );
ls_check( 'article text is clipped', mb_strlen( $block ) < 1300 && false !== strpos( $block, '1. [Πολίτης] Τίτλος:' ) );
$built = $L::build_prompt( 'Ρ {recent} Α {articles} Η {date}', $day, [ $a3 ] );
ls_check( 'recent titles go in the prompt', false !== strpos( $built, '- παλιό' ) && false !== strpos( $built, 'Η 2026-12-04' ) );

// 4. parse().
$ok = $L::parse( json_encode( [ 'pick' => 2, 'reason' => 'χαρούμενο', 'title' => '«Ωραίος τίτλος»', 'excerpt' => 'Περίληψη.', 'content' => ls_words( 150 ) ] ), 3 );
ls_check( 'a pick is read', is_array( $ok ) && 2 === $ok['pick'] && 'Ωραίος τίτλος' === $ok['title'] );
$none = $L::parse( '{"pick":0,"reason":"όλα σοβαρά"}', 3 );
ls_check( 'pick 0 is none', is_array( $none ) && 0 === $none['pick'] && 'όλα σοβαρά' === $none['reason'] );
ls_check( 'a pick outside the list is refused', is_wp_error( $L::parse( '{"pick":7,"title":"Τ","content":"' . ls_words( 150 ) . '"}', 3 ) ) );
ls_check( 'no title is refused', is_wp_error( $L::parse( '{"pick":1,"title":"","content":"' . ls_words( 150 ) . '"}', 3 ) ) );
ls_check( 'too short is refused', is_wp_error( $L::parse( '{"pick":1,"title":"Τ","content":"' . ls_words( 20 ) . '"}', 3 ) ) );
ls_check( 'no pick is refused', is_wp_error( $L::parse( '{"title":"Τ"}', 3 ) ) );
ls_check( 'not JSON is refused', is_wp_error( $L::parse( 'καλημέρα', 3 ) ) );

// 5. run().
ls_reset();
update_option( 'presshub_social_light_story_enabled', true );
update_option( 'presshub_ai_image_feature_enabled', 1 );
update_option( 'presshub_ai_qa_enabled', 0 );
ls_harvest( $day, [ $a1, $a2, $a3 ] );
$seen_prompt = '';
$L::$ai_caller = static function ( $sys, $user ) use ( &$seen_prompt ) {
    $seen_prompt = $user;
    return json_encode( [ 'pick' => 3, 'reason' => 'μαθητές', 'title' => 'Μαθητές της Λάρνακας κέρδισαν βραβείο', 'excerpt' => 'Μια ωραία επιτυχία.', 'content' => "Πρώτη παράγραφος " . ls_words( 60 ) . "\n\nΔεύτερη " . ls_words( 60 ) ], JSON_UNESCAPED_UNICODE );
};
$image_for = 0;
$L::$image_maker = static function ( $post_id ) use ( &$image_for ) {
    $image_for = $post_id;
    return 777;
};
$id = $L::run( $at19 );
ls_check( 'run makes a post', is_int( $id ) && $id > 0 );
ls_check( 'the prompt lists the articles', false !== strpos( $seen_prompt, '3. [Φιλελεύθερος] Μαθητές κέρδισαν διεθνές βραβείο' ) );
$ins = end( $GLOBALS['WP_INSERTED_POSTS'] );
ls_check( 'title from the AI', 'Μαθητές της Λάρνακας κέρδισαν βραβείο' === ( $ins['post_title'] ?? '' ) );
ls_check( 'inserted pending until released', 'pending' === ( $ins['post_status'] ?? '' ) );
ls_check( 'source link at the end', false !== strpos( (string) $ins['post_content'], 'href="' . $a3['url'] . '"' ) && false !== strpos( (string) $ins['post_content'], 'Πηγή:' ) );
ls_check( 'content is HTML paragraphs', false !== strpos( (string) $ins['post_content'], '<p>Πρώτη παράγραφος' ) );
ls_check( 'source meta marks the light story', $L::is_light_story( $id ) && $a3['url'] === get_post_meta( $id, $L::META_SOURCE, true ) );
ls_check( 'image made for the post', $id === $image_for );
ls_check( 'released to publish (gate off)', 'publish' === ( $GLOBALS['POSTS_STORE'][ $id ]['post_status'] ?? '' ) );
$state = $L::get_state();
ls_check( 'state done with the post', 'done' === $state['status'] && $id === $state['post_id'] && $day === $state['date'] );
$recent = $L::recent();
ls_check( 'remembered', $a3['url'] === ( end( $recent )['url'] ?? '' ) );
ls_check( 'not run twice a day', 0 === $L::run( $at19 + 3600 ) );

// "pick": 0.
ls_reset();
update_option( 'presshub_social_light_story_enabled', true );
ls_harvest( $day, [ $a2 ] );
$L::$ai_caller = static fn() => '{"pick":0,"reason":"μόνο σοβαρές ειδήσεις"}';
$before = count( $GLOBALS['WP_INSERTED_POSTS'] );
ls_check( 'pick 0 returns 0', 0 === $L::run( $at19 ) );
ls_check( 'pick 0 posts nothing', count( $GLOBALS['WP_INSERTED_POSTS'] ) === $before );
ls_check( 'pick 0 closes the day', 'none' === $L::get_state()['status'] && false === $L::due( $at19 ) );

// No articles yet: a failure tried again later.
ls_reset();
update_option( 'presshub_social_light_story_enabled', true );
$L::$ai_caller = static fn() => '{"pick":0}';
ls_check( 'no articles is an error', is_wp_error( $L::run( $at19 ) ) );
ls_check( 'and the day stays open', 'failed' === $L::get_state()['status'] && true === $L::due( $at19 ) );

// An unusable answer is asked for again once.
ls_reset();
update_option( 'presshub_social_light_story_enabled', true );
ls_harvest( $day, [ $a1 ] );
$calls = 0;
$L::$ai_caller = static function () use ( &$calls ) {
    $calls++;
    return 1 === $calls ? 'όχι JSON' : json_encode( [ 'pick' => 1, 'reason' => 'ζώα', 'title' => 'Σκύλος σώθηκε', 'excerpt' => 'Ε.', 'content' => ls_words( 130 ) ], JSON_UNESCAPED_UNICODE );
};
$id2 = $L::run( $at19 );
ls_check( 'retried once and posted', 2 === $calls && is_int( $id2 ) && $id2 > 0 );
ls_check( 'no image when the feature is off', '' === (string) get_post_meta( $id2, '_thumbnail_id', true ) );

// Forced run before the hour (the settings button).
ls_reset();
ls_harvest( $day, [ $a1 ] );
$L::$ai_caller = static fn() => json_encode( [ 'pick' => 1, 'reason' => 'ζώα', 'title' => 'Σκύλος σώθηκε', 'excerpt' => 'Ε.', 'content' => ls_words( 130 ) ], JSON_UNESCAPED_UNICODE );
ls_check( 'not run before the hour without force', 0 === $L::run( $at17 ) );
ls_check( 'forced run before the hour, switch off', $L::run( $at17, true ) > 0 );

// The button may try again after a day was given up, never after it is done.
ls_reset();
ls_harvest( $day, [ $a1 ] );
update_option( $L::OPTION_STATE, [ 'date' => $day, 'status' => 'failed', 'attempts' => $L::MAX_ATTEMPTS ] );
$L::$ai_caller = static fn() => json_encode( [ 'pick' => 1, 'reason' => 'ζώα', 'title' => 'Σκύλος σώθηκε', 'excerpt' => 'Ε.', 'content' => ls_words( 130 ) ], JSON_UNESCAPED_UNICODE );
update_option( 'presshub_social_light_story_enabled', true );
ls_check( 'cron does not retry past the cap', 0 === $L::run( $at19 ) );
ls_check( 'the button retries past the cap', $L::run( $at19, true ) > 0 );
ls_check( 'the button does nothing once done', 0 === $L::run( $at19, true ) );

// Both harvests get a share of the candidates.
ls_reset();
$many_m = [];
$many_n = [];
for ( $i = 0; $i < 45; $i++ ) {
    $many_m[] = ls_article( 'm' . $i, 'Πρωινό ' . $i, 'κείμενο' );
    $many_n[] = ls_article( 'n' . $i, 'Μεσημεριανό ' . $i, 'κείμενο' );
}
ls_harvest( $day, $many_m, $many_n );
$c = $L::candidates( $day );
$noon_count = count( array_filter( $c, static fn( $x ) => false !== strpos( $x['url'], '/news/n' ) ) );
ls_check( 'at most MAX_CANDIDATES', $L::MAX_CANDIDATES === count( $c ) );
ls_check( 'half from noon when both are full', intdiv( $L::MAX_CANDIDATES, 2 ) === $noon_count );
ls_harvest( $day, $many_m, array_slice( $many_n, 0, 5 ) );
$c = $L::candidates( $day );
ls_check( 'a small noon harvest leaves the rest to the morning', $L::MAX_CANDIDATES === count( $c ) && 5 === count( array_filter( $c, static fn( $x ) => false !== strpos( $x['url'], '/news/n' ) ) ) );

// 6. The short of a light story.
$block = $L::short_prompt_block();
ls_check( 'light story block asks for upbeat', false !== strpos( $block, 'upbeat' ) && false === strpos( $block, '{site_name}' ) );
$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-social-tiktok-shorts.php' );
ls_check( 'shorts plan adds the light story block to an article', false !== strpos( $src, 'PressHub_Social_Light_Story::is_light_story( $post_id )' ) && false !== strpos( $src, "\$article_key .= '|light:'" ) );

// Clean up.
foreach ( glob( $GLOBALS['UPLOAD_DIR'] . '/presshub-briefings/*/*' ) ?: [] as $f ) {
    @unlink( $f );
}

if ( $failures > 0 ) {
    fwrite( STDERR, "\n{$failures} of {$checks} checks failed.\n" );
    exit( 1 );
}
echo "LightStoryTest: all {$checks} checks passed. OK\n";
exit( 0 );
