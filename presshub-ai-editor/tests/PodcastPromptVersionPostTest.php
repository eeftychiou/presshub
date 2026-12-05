<?php
/**
 * PodcastPromptVersionPostTest (2.106.0) - a podcast post keeps the prompt
 * version its script was written with.
 *
 * Covers:
 *   1. generate_dialogue_script() writes the prompt version refs into the
 *      script sidecar; get_script_meta() returns them (null for an old sidecar).
 *      An editor's re-save (empty context mode) keeps them.
 *   2. store_on_post() / for_post(): refs kept on the post, cleaned; an empty
 *      list removes them.
 *   3. The kept refs outlive the generation record prune.
 *   4. A post made before 2.106.0 takes them from its newest podcast script
 *      record, and keeps them.
 *   5. post_links_html(): "Prompt: <label> vN" with the history link for users
 *      who may edit the prompt, the records link for everyone, escaped; empty
 *      without refs.
 *   6. Wiring: the synthesizer keeps the sidecar refs on the post (record as
 *      fallback), the podcast metabox shows the line, uninstall drops the meta.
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
if ( ! function_exists( 'delete_post_meta' ) ) {
    function delete_post_meta( $post_id, $key, $value = '' ) {
        unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] );
        return true;
    }
}
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );

require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$failures = 0;
$checks   = 0;
function ppv_check( string $label, $condition ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        $failures++;
    }
}

global $wpdb;
$GLOBALS['OPTIONS_STORE']     = [];
$GLOBALS['POST_META_STORE']   = [];
$GLOBALS['CURRENT_USER_ID']   = 7;
$GLOBALS['CURRENT_USER_CAPS'] = [ PressHub_Capabilities::manage(), 'edit_posts' ];
$test_upload_dir              = sys_get_temp_dir() . '/presshub-ppv-test-' . uniqid();
$GLOBALS['UPLOAD_DIR']        = $test_upload_dir;

PressHub_AI_Generation_Recorder::create_table();
PressHub_AI_Prompt_Versions::create_tables();

// -------------------------------------------------------------------------
// 1. Sidecar
// -------------------------------------------------------------------------
class PPV_Stub_Client extends PressHub_AI_API_Client {
    public $reply = "[SPEAKER_1]: Καλημέρα!\n[SPEAKER_2]: Καλημέρα σας.";
    public function __construct() {}
    public function call_provider( $sys_prompt, $user_prompt, $json_mode = false, $files = [], $temperature = null, array $metadata = [] ) {
        return $this->reply;
    }
    public function get_provider(): string { return 'gemini'; }
    public function get_model(): string { return 'stub-model'; }
}
$harvester = new PressHub_AI_News_Harvester();
$date      = '2026-12-05';
$harvester->save_snapshot( $date, [
    'date' => $date, 'harvested_at' => gmdate( 'c' ), 'sources' => [], 'blocked_sources' => [],
    'articles' => [
        [ 'id' => 'a1', 'title' => 'Πρώτο', 'source' => 'S1', 'url' => 'https://s1.example/1', 'content' => 'Κείμενο ένα' ],
    ],
] );
$producer = new PressHub_AI_Podcast_Producer();
ppv_check( 'no sidecar: prompt_versions unknown (null)', null === $producer->get_script_meta( $date, 'morning' )['prompt_versions'] );

update_option( 'presshub_ai_briefing_host_count', 2 );
update_option( 'presshub_ai_briefing_podcast_style', 'bbc_broadcasting_standards' );
$pod_key = PressHub_AI_Prompt_Versions::podcast_key( 2, 'bbc_broadcasting_standards' );
update_option( $pod_key, "Δύο παρουσιαστές για {date}.\n{articles_context}\n[SPEAKER_1]: [SPEAKER_2]:" );
$pod_version = PressHub_AI_Prompt_Versions::latest( $pod_key );
$res  = $producer->generate_dialogue_script( $date, new PPV_Stub_Client(), '__none__', '3_min', 'harvested_articles', [], 'morning' );
$meta = $producer->get_script_meta( $date, 'morning' );
$side = $meta['prompt_versions'][0] ?? [];
ppv_check( 'generate: script generated', is_array( $res ) && ! empty( $res['turns'] ) );
ppv_check( 'generate: sidecar names the prompt version used', $pod_key === ( $side['key'] ?? '' ) && (int) ( $side['version_id'] ?? 0 ) === (int) $pod_version['id'] && 1 === (int) ( $side['version'] ?? 0 ) );
ppv_check( 'generate: sidecar keeps the record id too', (int) $meta['generation_record_id'] === (int) ( $res['generation_record_id'] ?? -1 ) && $meta['generation_record_id'] > 0 );

$producer->save_script( $date, "[SPEAKER_1]: Διορθωμένο.\n[SPEAKER_2]: Ναι.", '', 0, '', 'morning' );
ppv_check( 'editor re-save: sidecar refs kept', ( $producer->get_script_meta( $date, 'morning' )['prompt_versions'][0]['version_id'] ?? 0 ) === (int) $pod_version['id'] );

$snap_dir = trailingslashit( $harvester->get_snapshot_dir( $date ) );
file_put_contents( $snap_dir . 'podcast-script-noon.txt', 'x' );
file_put_contents( $snap_dir . 'podcast-script-noon.meta.json', wp_json_encode( [ 'context_mode' => 'harvested_articles', 'generation_record_id' => 4 ] ) );
ppv_check( 'old sidecar (before 2.106.0): prompt_versions null', null === $producer->get_script_meta( $date, 'noon' )['prompt_versions'] );

// -------------------------------------------------------------------------
// 2. store_on_post / for_post
// -------------------------------------------------------------------------
$post_id = 501;
PressHub_AI_Prompt_Versions::store_on_post( $post_id, array_merge( $meta['prompt_versions'], [ null, [ 'version_id' => 0 ], 'junk' ] ) );
$kept = get_post_meta( $post_id, PressHub_AI_Prompt_Versions::POST_META_KEY, true );
ppv_check( 'store: refs kept on the post, cleaned', is_array( $kept ) && 1 === count( $kept ) && (int) $pod_version['id'] === $kept[0]['version_id'] );
ppv_check( 'for_post: returns the kept refs', (int) $pod_version['id'] === ( PressHub_AI_Prompt_Versions::for_post( $post_id )[0]['version_id'] ?? 0 ) );
PressHub_AI_Prompt_Versions::store_on_post( 502, [ [ 'key' => $pod_key, 'version_id' => 9, 'version' => 2 ] ] );
PressHub_AI_Prompt_Versions::store_on_post( 502, [] );
ppv_check( 'store: empty list removes them', '' === get_post_meta( 502, PressHub_AI_Prompt_Versions::POST_META_KEY, true ) );
ppv_check( 'for_post: nothing kept, no records: empty', [] === PressHub_AI_Prompt_Versions::for_post( 502 ) );
ppv_check( 'for_post: bad id', [] === PressHub_AI_Prompt_Versions::for_post( 0 ) );

// -------------------------------------------------------------------------
// 3. Outlives the prune
// -------------------------------------------------------------------------
PressHub_AI_Generation_Recorder::attach_to_post( $post_id, (int) $res['generation_record_id'] );
$rt = PressHub_AI_Generation_Recorder::get_table_name();
$ut = PressHub_AI_Prompt_Versions::uses_table();
foreach ( [ $rt, $ut ] as $table ) {
    foreach ( $wpdb->tables[ $table ] as &$row ) {
        $row['created_at'] = '2000-01-01 00:00:00';
    }
    unset( $row );
}
PressHub_AI_Generation_Recorder::prune( 30 );
ppv_check( 'prune: the record is gone', null === PressHub_AI_Generation_Recorder::get( (int) $res['generation_record_id'] ) );
ppv_check( 'prune: the version link of the record is gone', 0 === PressHub_AI_Prompt_Versions::count_uses( (int) $pod_version['id'] ) );
ppv_check( 'prune: the post still names its prompt version', (int) $pod_version['id'] === ( PressHub_AI_Prompt_Versions::for_post( $post_id )[0]['version_id'] ?? 0 ) );

// -------------------------------------------------------------------------
// 4. Posts from before 2.106.0
// -------------------------------------------------------------------------
$old_post = 503;
$ref_a    = [ 'key' => $pod_key, 'label' => 'old', 'version_id' => (int) $pod_version['id'], 'version' => 1 ];
$rid_text = (int) PressHub_AI_Generation_Recorder::record( [ 'kind' => 'briefing_text', 'status' => 'success', 'config' => [ 'prompt_versions' => [ [ 'key' => 'presshub_ai_briefing_text_prompt', 'version_id' => 77, 'version' => 3 ] ] ] ] );
$rid_old  = (int) PressHub_AI_Generation_Recorder::record( [ 'kind' => 'podcast_script', 'status' => 'success', 'config' => [ 'prompt_versions' => [ [ 'key' => $pod_key, 'version_id' => 1234, 'version' => 9 ] ] ] ] );
$rid_new  = (int) PressHub_AI_Generation_Recorder::record( [ 'kind' => 'podcast_script', 'status' => 'success', 'config' => [ 'prompt_versions' => [ $ref_a ] ] ] );
foreach ( [ $rid_old, $rid_new, $rid_text ] as $rid ) {
    PressHub_AI_Generation_Recorder::attach_to_post( $old_post, $rid );
}
$derived = PressHub_AI_Prompt_Versions::for_post( $old_post );
ppv_check( 'old post: refs from the newest podcast script record', 1 === count( $derived ) && (int) $pod_version['id'] === $derived[0]['version_id'] );
ppv_check( 'old post: and kept on the post', (int) $pod_version['id'] === ( get_post_meta( $old_post, PressHub_AI_Prompt_Versions::POST_META_KEY, true )[0]['version_id'] ?? 0 ) );
$rid_none = (int) PressHub_AI_Generation_Recorder::record( [ 'kind' => 'podcast_script', 'status' => 'success', 'config' => [] ] );
PressHub_AI_Generation_Recorder::attach_to_post( 504, $rid_none );
ppv_check( 'old post: script record without versions: nothing stored', [] === PressHub_AI_Prompt_Versions::for_post( 504 ) && '' === get_post_meta( 504, PressHub_AI_Prompt_Versions::POST_META_KEY, true ) );

// -------------------------------------------------------------------------
// 5. Links
// -------------------------------------------------------------------------
$html = PressHub_AI_Prompt_Versions::post_links_html( $post_id );
ppv_check( 'links: "Prompt:" line with label and version', false !== strpos( $html, 'Prompt:' ) && false !== strpos( $html, 'Podcast script: BBC Broadcasting Standards, 2 presenters v1' ) );
ppv_check( 'links: opens the version in the history', false !== strpos( $html, 'prompt_history=' . $pod_key ) && false !== strpos( $html, 'prompt_version=' . (int) $pod_version['id'] ) );
ppv_check( 'links: other generations with the version', false !== strpos( $html, 'page=presshub-ai-generation-records' ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ 'edit_posts' ];
$html_ed = PressHub_AI_Prompt_Versions::post_links_html( $post_id );
ppv_check( 'links: no history link without the prompt capability', false === strpos( $html_ed, 'prompt_history=' ) && false !== strpos( $html_ed, 'v1' ) );
$GLOBALS['CURRENT_USER_CAPS'] = [ PressHub_Capabilities::manage(), 'edit_posts' ];
update_post_meta( 505, PressHub_AI_Prompt_Versions::POST_META_KEY, [ [ 'key' => 'gone_prompt', 'label' => '<b>Old</b>', 'version_id' => 5, 'version' => 2 ] ] );
$html_gone = PressHub_AI_Prompt_Versions::post_links_html( 505 );
ppv_check( 'links: untracked key uses the kept label, escaped', false !== strpos( $html_gone, '&lt;b&gt;Old&lt;/b&gt; v2' ) && false === strpos( $html_gone, '<b>Old' ) && false === strpos( $html_gone, 'prompt_history=' ) );
ppv_check( 'links: empty without refs', '' === PressHub_AI_Prompt_Versions::post_links_html( 502 ) );

// -------------------------------------------------------------------------
// 6. Wiring
// -------------------------------------------------------------------------
$synth = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-audio-synthesizer.php' );
ppv_check( 'synth: keeps the sidecar refs on the post', false !== strpos( $synth, "PressHub_AI_Prompt_Versions::store_on_post( (int) \$post_id, \$pv_meta['prompt_versions'] );" ) );
ppv_check( 'synth: record refs as fallback for an old sidecar', false !== strpos( $synth, "\$pv_record['config']['prompt_versions']" ) );
ppv_check( 'synth: after the post exists, before the timeline', strpos( $synth, 'store_on_post(' ) > strpos( $synth, '$post_id = $this->create_podcast_post(' ) && strpos( $synth, 'store_on_post(' ) < strpos( $synth, 'PressHub_AI_Podcast_Timeline::build(' ) );
$producer_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-podcast-producer.php' );
ppv_check( 'producer: generation passes its refs to save_script', false !== strpos( $producer_src, '$edition, $record_id, $this->last_prompt_versions() );' ) );
$metabox = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-metaboxes.php' );
ppv_check( 'metabox: shows the prompt line', false !== strpos( $metabox, 'PressHub_AI_Prompt_Versions::post_links_html( (int) $post->ID )' ) );
$uninstall = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
ppv_check( 'uninstall: drops the post meta', false !== strpos( $uninstall, "delete_post_meta_by_key( '_presshub_ai_prompt_versions' );" ) );

// Cleanup
if ( is_dir( $test_upload_dir ) ) {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator( $test_upload_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ( $files as $fileinfo ) {
        $fileinfo->isDir() ? rmdir( $fileinfo->getRealPath() ) : unlink( $fileinfo->getRealPath() );
    }
    rmdir( $test_upload_dir );
}

if ( $failures > 0 ) {
    fwrite( STDERR, "PodcastPromptVersionPostTest: {$failures} of {$checks} checks failed\n" );
    exit( 1 );
}
echo "PodcastPromptVersionPostTest: {$checks} checks OK\n";
