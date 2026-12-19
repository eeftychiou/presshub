<?php
/**
 * LightStoryTest — the daily light story (2.100.0; two tiers and two calls since 2.106.1).
 *
 * Test cases:
 *   1. Settings: off by default, hour 18 clamped to 0–23, category «Καλά Νέα» (an unused
 *      stored «Χαμόγελο» moves to it), pick and writing prompts seeded with their
 *      placeholders, the unedited 2.100 prompt upgraded and an edited one kept.
 *   2. due(): only with the switch on, from the hour, once a day; a failed day is tried
 *      again up to MAX_ATTEMPTS.
 *   3. candidates(): morning and noon harvest, without empty items, duplicates or sources
 *      an earlier light story used, social posts left out, both harvests a fair share.
 *   4. parse_pick() and parse_article(): a pick with its tier, "pick": 0, a number outside
 *      the list, a missing title, a length outside the bounds; the writing prompt gets the
 *      picked article's whole text.
 *   5. run(): the AI's pick, written in a second call, becomes a post in the category with the source link and the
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
if ( ! function_exists( 'get_term_by' ) ) {
    function get_term_by( $field, $value, $taxonomy = '' ) {
        return in_array( $value, $GLOBALS['LS_TERMS'] ?? [], true ) ? (object) [ 'term_id' => 9, 'name' => $value ] : false;
    }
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

/** Whether a prompt is the writing prompt (it carries the picked article). */
function ls_is_write( string $user ): bool {
    return false !== strpos( $user, 'ΑΡΘΡΟ ΤΗΣ ΠΗΓΗΣ' );
}

/** An AI that picks article $pick and writes $title about it. */
function ls_ai( int $pick, string $title = 'Σκύλος σώθηκε', string $tier = 'A' ): callable {
    return static function ( $sys, $user ) use ( $pick, $title, $tier ) {
        return ls_is_write( (string) $user )
            ? json_encode( [ 'title' => $title, 'excerpt' => 'Ε.', 'content' => ls_words( 130 ) ], JSON_UNESCAPED_UNICODE )
            : json_encode( [ 'pick' => $pick, 'tier' => $tier, 'reason' => 'ζώα' ], JSON_UNESCAPED_UNICODE );
    };
}

// 1. Settings.
ls_reset();
ls_check( 'off by default', false === $S::get_light_story_enabled() );
ls_check( 'hour default 18', 18 === $S::get_light_story_hour() );
ls_check( 'hour clamped high', 23 === $S::sanitize_light_story_hour( 40 ) );
ls_check( 'hour clamped low', 0 === $S::sanitize_light_story_hour( -3 ) );
ls_check( 'hour not a number is the default', 18 === $S::sanitize_light_story_hour( 'abc' ) );
ls_check( 'category default', 'Καλά Νέα' === $S::get_light_story_category() );
ls_check( 'empty category is the default', 'Καλά Νέα' === $S::sanitize_light_story_category( '  ' ) );
update_option( 'presshub_social_light_story_category', 'Χαμόγελο' );
$GLOBALS['LS_TERMS'] = [];
delete_option( 'presshub_social_migrated_light_story_category' );
$S::seed_defaults();
ls_check( 'an unused stored Χαμόγελο moves to Καλά Νέα', 'Καλά Νέα' === get_option( 'presshub_social_light_story_category' ) );
update_option( 'presshub_social_light_story_category', 'Χαμόγελο' );
$S::seed_defaults();
ls_check( 'Χαμόγελο chosen again after the move stays', 'Χαμόγελο' === get_option( 'presshub_social_light_story_category' ) );
delete_option( 'presshub_social_migrated_light_story_category' );
$GLOBALS['LS_TERMS'] = [ 'Χαμόγελο' ];
$S::seed_defaults();
ls_check( 'Χαμόγελο stays once that category exists', 'Χαμόγελο' === get_option( 'presshub_social_light_story_category' ) );
delete_option( 'presshub_social_migrated_light_story_category' );
update_option( 'presshub_social_light_story_category', 'Χιούμορ' );
$S::seed_defaults();
ls_check( 'a chosen category stays', 'Χιούμορ' === get_option( 'presshub_social_light_story_category' ) );
delete_option( 'presshub_social_light_story_category' );
$GLOBALS['LS_TERMS'] = [];
delete_option( 'presshub_social_prompt_light_story' );
$prompt = $S::get_light_story_prompt();
foreach ( [ '{articles}', '{recent}', '{date}', '{site_name}', '"pick"' ] as $ph ) {
    ls_check( "prompt has {$ph}", false !== strpos( $prompt, $ph ) );
}
ls_check( 'pick prompt asks for a tier', false !== strpos( $prompt, '"tier"' ) );
delete_option( 'presshub_social_prompt_light_story_write' );
$write = $S::get_light_story_write_prompt();
foreach ( [ '{title}', '{source}', '{content}', '{date}', '{site_name}', '"title"', '"content"' ] as $ph ) {
    ls_check( "writing prompt has {$ph}", false !== strpos( $write, $ph ) );
}
ls_check( 'prompt is a tracked prompt', PressHub_AI_Prompt_Versions::is_tracked( 'presshub_social_prompt_light_story' ) );
ls_check( 'writing prompt is a tracked prompt', PressHub_AI_Prompt_Versions::is_tracked( 'presshub_social_prompt_light_story_write' ) );
$legacy = (string) file_get_contents( __DIR__ . '/fixtures/light-story-prompt-2.100.txt' );
ls_check( 'the 2.100 prompt is recognised', $S::is_legacy_light_story_prompt( str_replace( "\n", "\r\n", $legacy ) ) );
update_option( 'presshub_social_prompt_light_story', $legacy );
ls_check( 'the unedited 2.100 prompt is upgraded', trim( $S::get_light_story_prompt() ) === trim( $prompt ) );
update_option( 'presshub_social_prompt_light_story', $legacy . "\nΠρόσθεσα κάτι." );
ls_check( 'an edited prompt is kept', false !== strpos( $S::get_light_story_prompt(), 'Πρόσθεσα κάτι.' ) );
update_option( 'presshub_social_prompt_light_story_write', 'δικό μου' );
update_option( 'presshub_social_prompt_light_story', $legacy );
$S::seed_defaults();
ls_check( 'seeding upgrades the pick prompt', trim( (string) get_option( 'presshub_social_prompt_light_story' ) ) === trim( $prompt ) );
ls_check( 'seeding keeps an edited writing prompt', 'δικό μου' === get_option( 'presshub_social_prompt_light_story_write' ) );
update_option( 'presshub_social_prompt_light_story_write', 'δικό μου' );
$S::reset_prompts_to_defaults();
ls_check( 'reset to defaults resets the writing prompt', trim( (string) get_option( 'presshub_social_prompt_light_story_write' ) ) === trim( $write ) );
delete_option( 'presshub_social_prompt_light_story_write' );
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
$social = ls_article( 's1', 'Ανάρτηση βουλευτή', 'Σήμερα στη Βουλή.' ) + [ 'source_type' => 'social_post' ];
$trend  = ls_article( 's2', 'Τάση', 'Δημοφιλές.' ) + [ 'tier' => 'social_post' ];
$flag   = ls_article( 's3', 'Ανάρτηση κόμματος', 'Δήλωση.' ) + [ 'is_social_post' => true ];
ls_harvest( $day, [ $a1, $a2, $social, $trend, $flag, [ 'url' => 'https://example.cy/empty', 'title' => 'Κενό', 'content' => '' ], [ 'url' => 'not-a-url', 'title' => 'Χ', 'content' => 'κείμενο' ] ], [ $a1, $a3 ] );
$c = $L::candidates( $day );
ls_check( 'three usable candidates, one per URL', 3 === count( $c ) );
ls_check( 'social posts are left out', ! array_intersect( [ $social['url'], $trend['url'], $flag['url'] ], array_column( $c, 'url' ) ) );
ls_check( 'noon articles are included', in_array( $a3['url'], array_column( $c, 'url' ), true ) );
update_option( $L::OPTION_RECENT, [ [ 'url' => $a1['url'], 'title' => 'παλιό', 'date' => '2026-12-01', 'post_id' => 5 ] ] );
ls_check( 'a source used before is left out', ! in_array( $a1['url'], array_column( $L::candidates( $day ), 'url' ), true ) );
$block = $L::articles_block( [ ls_article( '9', 'Τίτλος', str_repeat( 'α', 2000 ), 'Πολίτης' ) ] );
ls_check( 'article text is clipped', mb_strlen( $block ) < $L::CANDIDATE_TEXT_CHARS + 60 && false !== strpos( $block, '1. [Πολίτης] Τίτλος:' ) );
$built = $L::build_prompt( 'Ρ {recent} Α {articles} Η {date}', $day, [ $a3 ] );
ls_check( 'recent titles go in the prompt', false !== strpos( $built, '- παλιό' ) && false !== strpos( $built, 'Η 2026-12-04' ) );

// 4. parse_pick(), parse_article(), build_write_prompt().
$ok = $L::parse_pick( '{"pick":2,"tier":"b","reason":"καλά νέα"}', 3 );
ls_check( 'a pick is read with its tier', is_array( $ok ) && 2 === $ok['pick'] && 'B' === $ok['tier'] && 'καλά νέα' === $ok['reason'] );
$none = $L::parse_pick( '{"pick":0,"reason":"όλα σοβαρά"}', 3 );
ls_check( 'pick 0 means none', is_array( $none ) && 0 === $none['pick'] && 'όλα σοβαρά' === $none['reason'] );
ls_check( 'an unknown tier is left empty', '' === $L::parse_pick( '{"pick":1,"tier":"Z"}', 3 )['tier'] );
ls_check( 'a pick outside the list is refused', is_wp_error( $L::parse_pick( '{"pick":7}', 3 ) ) );
ls_check( 'no pick is refused', is_wp_error( $L::parse_pick( '{"tier":"A"}', 3 ) ) );
ls_check( 'a pick that is not JSON is refused', is_wp_error( $L::parse_pick( 'καλημέρα', 3 ) ) );
$art = $L::parse_article( json_encode( [ 'title' => '«Ωραίος τίτλος»', 'excerpt' => 'Περίληψη.', 'content' => ls_words( 150 ) ] ) );
ls_check( 'an article is read, title without quotes', is_array( $art ) && 'Ωραίος τίτλος' === $art['title'] && 'Περίληψη.' === $art['excerpt'] );
ls_check( 'no title is refused', is_wp_error( $L::parse_article( '{"title":"","content":"' . ls_words( 150 ) . '"}' ) ) );
ls_check( 'too short is refused', is_wp_error( $L::parse_article( '{"title":"Τ","content":"' . ls_words( 20 ) . '"}' ) ) );
ls_check( 'too long is refused', is_wp_error( $L::parse_article( '{"title":"Τ","content":"' . ls_words( 500 ) . '"}' ) ) );
ls_check( 'an article that is not JSON is refused', is_wp_error( $L::parse_article( 'καλημέρα' ) ) );
$long = ls_article( '8', 'Μεγάλο', str_repeat( 'β', 600 ) . 'ΤΕΛΟΣ', 'Πολίτης' );
$wp   = $L::build_write_prompt( 'Τ {title} Π {source} Η {date} Κ {content}', $day, $long );
ls_check( 'the writing prompt gets the whole article', false !== strpos( $wp, 'ΤΕΛΟΣ' ) && false !== strpos( $wp, 'Τ Μεγάλο Π Πολίτης Η 2026-12-04' ) );
$huge = $L::build_write_prompt( '{content}', $day, ls_article( '7', 'Χ', str_repeat( 'γ', $L::WRITE_TEXT_CHARS + 500 ) ) );
ls_check( 'a very long article is clipped for writing', mb_strlen( $huge ) === $L::WRITE_TEXT_CHARS + 1 );

// 5. run().
ls_reset();
update_option( 'presshub_social_light_story_enabled', true );
update_option( 'presshub_ai_image_feature_enabled', 1 );
update_option( 'presshub_ai_qa_enabled', 0 );
ls_harvest( $day, [ $a1, $a2, $a3 ] );
$seen_prompt = '';
$seen_write  = '';
$L::$ai_caller = static function ( $sys, $user ) use ( &$seen_prompt, &$seen_write ) {
    if ( ls_is_write( (string) $user ) ) {
        $seen_write = $user;
        return json_encode( [ 'title' => 'Μαθητές της Λάρνακας κέρδισαν βραβείο', 'excerpt' => 'Μια ωραία επιτυχία.', 'content' => "Πρώτη παράγραφος " . ls_words( 60 ) . "\n\nΔεύτερη " . ls_words( 60 ) ], JSON_UNESCAPED_UNICODE );
    }
    $seen_prompt = $user;
    return json_encode( [ 'pick' => 3, 'tier' => 'B', 'reason' => 'μαθητές' ], JSON_UNESCAPED_UNICODE );
};
$image_for = 0;
$L::$image_maker = static function ( $post_id ) use ( &$image_for ) {
    $image_for = $post_id;
    return 777;
};
$id = $L::run( $at19 );
ls_check( 'run makes a post', is_int( $id ) && $id > 0 );
ls_check( 'the prompt lists the articles', false !== strpos( $seen_prompt, '3. [Φιλελεύθερος] Μαθητές κέρδισαν διεθνές βραβείο' ) );
ls_check( 'the writing prompt gets the picked article', false !== strpos( $seen_write, $a3['content'] ) && false === strpos( $seen_write, $a1['content'] ) );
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
ls_check( 'remembered with its tier', $a3['url'] === ( end( $recent )['url'] ?? '' ) && 'B' === ( end( $recent )['tier'] ?? '' ) );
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
$L::$ai_caller = static function ( $sys, $user ) use ( &$calls ) {
    $calls++;
    return 1 === $calls ? 'όχι JSON' : ls_ai( 1 )( $sys, $user );
};
$id2 = $L::run( $at19 );
ls_check( 'pick retried once, then written and posted', 3 === $calls && is_int( $id2 ) && $id2 > 0 );
ls_check( 'no image when the feature is off', '' === (string) get_post_meta( $id2, '_thumbnail_id', true ) );

// An emptied writing prompt fails the day loudly.
ls_reset();
update_option( 'presshub_social_light_story_enabled', true );
ls_harvest( $day, [ $a1 ] );
update_option( 'presshub_social_prompt_light_story_write', '   ' );
$L::$ai_caller = ls_ai( 1 );
$err = $L::run( $at19 );
ls_check( 'an empty writing prompt is an error', is_wp_error( $err ) && 'missing_light_story_write_prompt' === $err->get_error_code() );
delete_option( 'presshub_social_prompt_light_story_write' );

// An unusable article is asked for again once; twice unusable fails the day.
ls_reset();
update_option( 'presshub_social_light_story_enabled', true );
ls_harvest( $day, [ $a1 ] );
$writes = 0;
$L::$ai_caller = static function ( $sys, $user ) use ( &$writes ) {
    if ( ls_is_write( (string) $user ) ) {
        $writes++;
        return '{"title":"Τ","content":"λίγες λέξεις"}';
    }
    return '{"pick":1,"tier":"A"}';
};
$err = $L::run( $at19 );
ls_check( 'a short article is asked for twice, then fails', 2 === $writes && is_wp_error( $err ) );
ls_check( 'the failed day stays open', 'failed' === $L::get_state()['status'] );

// Forced run before the hour (the settings button).
ls_reset();
ls_harvest( $day, [ $a1 ] );
$L::$ai_caller = ls_ai( 1 );
ls_check( 'not run before the hour without force', 0 === $L::run( $at17 ) );
ls_check( 'forced run before the hour, switch off', $L::run( $at17, true ) > 0 );

// The button may try again after a day was given up, never after it is done.
ls_reset();
ls_harvest( $day, [ $a1 ] );
update_option( $L::OPTION_STATE, [ 'date' => $day, 'status' => 'failed', 'attempts' => $L::MAX_ATTEMPTS ] );
$L::$ai_caller = ls_ai( 1 );
update_option( 'presshub_social_light_story_enabled', true );
ls_check( 'cron does not retry past the cap', 0 === $L::run( $at19 ) );
ls_check( 'the button retries past the cap', $L::run( $at19, true ) > 0 );
ls_check( 'the button does nothing once done', 0 === $L::run( $at19, true ) );

// Both harvests get a share of the candidates.
ls_reset();
$many_m = [];
$many_n = [];
for ( $i = 0; $i < 150; $i++ ) {
    $many_m[] = ls_article( 'm' . $i, 'Πρωινό ' . $i, 'κείμενο' );
    $many_n[] = ls_article( 'n' . $i, 'Μεσημεριανό ' . $i, 'κείμενο' );
}
ls_harvest( $day, $many_m, $many_n );
$c = $L::candidates( $day );
$noon_count = count( array_filter( $c, static fn( $x ) => false !== strpos( $x['url'], '/news/n' ) ) );
ls_check( 'at most MAX_CANDIDATES', $L::MAX_CANDIDATES === count( $c ) );
ls_check( 'half from noon when both are full', intdiv( $L::MAX_CANDIDATES, 2 ) === $noon_count );
for ( $i = 150; $i < 250; $i++ ) {
    $many_m[] = ls_article( 'm' . $i, 'Πρωινό ' . $i, 'κείμενο' );
}
ls_harvest( $day, $many_m, array_slice( $many_n, 0, 5 ) );
$c = $L::candidates( $day );
ls_check( 'a small noon harvest leaves the rest to the morning', $L::MAX_CANDIDATES === count( $c ) && 5 === count( array_filter( $c, static fn( $x ) => false !== strpos( $x['url'], '/news/n' ) ) ) );

// 5b. Material cuts are recorded for the light story calls (#418).
$C = 'PressHub_AI_Knowledge_Cuts';
$C::clear_pending();
ls_reset();
$over = [];
for ( $i = 0; $i < 205; $i++ ) {
    $over[] = ls_article( 'cap' . $i, 'Θέμα ' . $i, 'κείμενο' );
}
ls_harvest( $day, $over );
$capped = $L::candidates( $day );
$C::start_call( $L::ACTION );
$m = (array) $C::last_material();
ls_check( 'cut: candidate list cap is noted for the pick call', $L::MAX_CANDIDATES === count( $capped ) && 1 === count( array_filter( $m, static fn( $x ) => 'max_items' === ( $x['reason'] ?? '' ) && $L::MAX_CANDIDATES === (int) ( $x['limit'] ?? 0 ) && 205 === (int) ( $x['needed'] ?? 0 ) ) ) );

$C::clear_pending();
$L::articles_block( [ ls_article( 'long', 'Μεγάλος τίτλος', str_repeat( 'α', 450 ), 'Πηγή' ) ] );
$C::start_call( $L::ACTION );
$m = (array) $C::last_material();
ls_check( 'cut: candidate article text is clipped and noted', 1 === count( $m ) && 'clipped' === ( $m[0]['reason'] ?? '' ) && $L::CANDIDATE_TEXT_CHARS === (int) ( $m[0]['limit'] ?? 0 ) && 450 === (int) ( $m[0]['needed'] ?? 0 ) && $L::CANDIDATE_TEXT_CHARS === (int) ( $m[0]['kept'] ?? 0 ) && false !== strpos( (string) ( $m[0]['item'] ?? '' ), 'Μεγάλος τίτλος' ) );

$C::clear_pending();
$L::build_write_prompt( '{content}', $day, ls_article( 'huge', 'Μεγάλο θέμα', str_repeat( 'β', $L::WRITE_TEXT_CHARS + 500 ), 'Πηγή' ) );
$C::start_call( $L::ACTION );
$m = (array) $C::last_material();
ls_check( 'cut: picked article text is clipped and noted for the write call', 1 === count( $m ) && 'clipped' === ( $m[0]['reason'] ?? '' ) && $L::WRITE_TEXT_CHARS === (int) ( $m[0]['limit'] ?? 0 ) && $L::WRITE_TEXT_CHARS + 500 === (int) ( $m[0]['needed'] ?? 0 ) && $L::WRITE_TEXT_CHARS === (int) ( $m[0]['kept'] ?? 0 ) && false !== strpos( (string) ( $m[0]['item'] ?? '' ), 'Μεγάλο θέμα' ) );

$C::clear_pending();
ls_reset();
update_option( 'presshub_social_light_story_enabled', true );
update_option( 'presshub_ai_image_feature_enabled', 0 );
update_option( 'presshub_ai_qa_enabled', 0 );
ls_harvest( $day, [ ls_article( 'runlong', 'Τίτλος', str_repeat( 'α', 600 ), 'Πηγή' ) ] );
$L::$ai_caller = ls_ai( 1 );
$L::run( $at19 );
$C::start_call( $L::ACTION );
ls_check( 'cut: a light story run leaves no pending material note behind', null === $C::last_material() );
$C::clear_pending();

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
