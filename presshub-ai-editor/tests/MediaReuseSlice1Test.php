<?php
/**
 * #575 slice 1 acceptance tests (Option A): image action split and cost
 * attribution, source and structured metadata on newly generated AI images
 * (aspect, template, source kind, style hash, English subject tags and a
 * concise visual summary), and the uninstall/settings hooks.
 *
 * Acceptance test written before the implementation (red first).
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
if ( ! function_exists( 'register_rest_route' ) ) {
    function register_rest_route( $ns, $route, $args ) { return true; }
}
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );

require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$ms1_log = sys_get_temp_dir() . '/presshub-ms1-log-' . uniqid() . '.log';
PressHub_AI_Logger::set_log_file_path( $ms1_log );

$failures = 0;
$checks   = 0;
function ms1_check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

function ms1_reset( int $sideload_id = 0 ): void {
    global $wpdb;
    $wpdb                 = new PressHub_Test_WPDB();
    $wpdb->tables         = [];
    $wpdb->queries        = [];
    $wpdb->auto_increments = [];
    $GLOBALS['POST_META_STORE']    = [];
    $GLOBALS['POSTS_STORE']        = [];
    $GLOBALS['OPTIONS_STORE']      = [];
    $GLOBALS['REMOTE_RESPONSES']   = [];
    $GLOBALS['CAPTURED_REQUESTS']  = [];
    $GLOBALS['SIDELOAD_CAPTURE']   = [];
    $GLOBALS['LLM_QUEUE']          = [];
    $GLOBALS['CURRENT_USER_CAPS']  = [ 'edit_posts', 'manage_options', 'edit_others_posts' ];
    $GLOBALS['CURRENT_USER_ID']    = 1;
    $GLOBALS['NONCE_VALID']        = true;
    $GLOBALS['SIDELOAD_RETURN_ID'] = $sideload_id ?: 700;
    $GLOBALS['CAPTURE_FILTER'] = function( $existing, $req ) {
        $url = $req[0] ?? '';
        $GLOBALS['CAPTURED_REQUESTS'][] = $req;
        if ( false !== strpos( $url, '/v1/images/generations' ) ) {
            return [
                'response' => [ 'code' => 200 ],
                'body'     => json_encode( [ 'data' => [ [ 'b64_json' => base64_encode( 'FAKE_PNG_IMAGE_DATA_SLICE1' ) ] ] ] ),
            ];
        }
        if ( false !== strpos( $url, '/v1/chat/completions' ) ) {
            $content = array_shift( $GLOBALS['LLM_QUEUE'] );
            if ( null === $content ) {
                return [ 'response' => [ 'code' => 500 ], 'body' => 'no reply queued' ];
            }
            return [
                'response' => [ 'code' => 200 ],
                'body'     => json_encode( [ 'choices' => [ [ 'message' => [ 'role' => 'assistant', 'content' => $content ] ] ] ] ),
            ];
        }
        return null;
    };
}

function ms1_providers( int $sideload_id ): void {
    $GLOBALS['SIDELOAD_RETURN_ID'] = $sideload_id;
    PressHub_AI_Provider_Store::save_provider( [
        'id'            => 'openai-seo-slice1',
        'type'          => 'openai',
        'name'          => 'OpenAI SEO Slice1',
        'api_key'       => 'test-openai-key-slice1',
        'default_model' => 'gpt-4o',
        'enabled'       => true,
    ] );
    PressHub_AI_Provider_Store::save_provider( [
        'id'            => 'openai-img-slice1',
        'type'          => 'openai',
        'name'          => 'OpenAI Images Slice1',
        'api_key'       => 'test-openai-key-slice1',
        'default_model' => 'dall-e-3',
        'enabled'       => true,
    ] );
    $GLOBALS['OPTIONS_STORE']['presshub_ai_image_prompt_provider']     = 'openai-seo-slice1';
    $GLOBALS['OPTIONS_STORE']['presshub_ai_image_generation_provider'] = 'openai-img-slice1';
}

function ms1_tables(): void {
    PressHub_AI_Token_Logger::create_table();
    PressHub_AI_Generation_Recorder::create_table();
}

function ms1_token_rows( string $action ): array {
    $rows = $GLOBALS['wpdb']->tables['wp_presshub_ai_token_logs'] ?? [];
    return array_values( array_filter( $rows, fn( $r ) => $action === ( $r['action_trigger'] ?? '' ) ) );
}

function ms1_record_rows( string $kind ): array {
    $rows = $GLOBALS['wpdb']->tables['wp_presshub_ai_generation_records'] ?? [];
    return array_values( array_filter( $rows, fn( $r ) => $kind === ( $r['kind'] ?? '' ) ) );
}

// ---------------------------------------------------------------------
// 1. Action split contract, prompt asset, cost attribution and uninstall.
// ---------------------------------------------------------------------
ms1_reset();
$known = PressHub_AI_Token_Logger::known_actions();
ms1_check( 'token logger knows generate_short_image', isset( $known['generate_short_image'] ) && '' !== trim( (string) $known['generate_short_image'] ) );
ms1_check( 'token logger knows generate_social_image', isset( $known['generate_social_image'] ) && '' !== trim( (string) $known['generate_social_image'] ) );
ms1_check( 'token logger still knows generate_featured_image', isset( $known['generate_featured_image'] ) && '' !== trim( (string) $known['generate_featured_image'] ) );

function ms1_cost_row( array $over = [] ): array {
    return array_merge( [
        'created_at'        => '2026-12-29 10:00:00',
        'action_trigger'    => 'generate_featured_image',
        'provider'          => 'gemini',
        'model'             => 'gemini-nano-banana-2.1',
        'prompt_tokens'     => 0,
        'completion_tokens' => 0,
        'metric_units'      => 0,
        'status'            => 'success',
        'metadata'          => '',
    ], $over );
}
$base_cost = PressHub_AI_Cost_Estimator::estimate( ms1_cost_row() );
ms1_check( 'featured image cost priced as image', 'image' === $base_cost['basis'] && true === $base_cost['priced'] );
foreach ( [ 'generate_short_image', 'generate_social_image' ] as $img_action ) {
    $c = PressHub_AI_Cost_Estimator::estimate( ms1_cost_row( [ 'action_trigger' => $img_action ] ) );
    ms1_check( "cost estimator prices {$img_action} as an image action", 'image' === $c['basis'] && true === $c['priced'] && abs( $c['usd'] - $base_cost['usd'] ) < 0.000001 );
}

$prompt_file = dirname( __DIR__ ) . '/assets/prompts/seo/image_metadata.txt';
$prompt_text = is_readable( $prompt_file ) ? (string) file_get_contents( $prompt_file ) : '';
ms1_check( 'metadata prompt asks for summary and subject_tags', false !== strpos( $prompt_text, '"summary"' ) && false !== strpos( $prompt_text, '"subject_tags"' ) );
ms1_check( 'metadata prompt requires summary and subject_tags in English', false !== stripos( $prompt_text, 'summary' ) && false !== stripos( $prompt_text, 'English' ) && false !== stripos( $prompt_text, 'subject_tags' ) );

$uninstall = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
foreach ( [ '_presshub_ai_image_aspect', '_presshub_ai_image_template', '_presshub_ai_image_source_kind', '_presshub_ai_image_style_hash', '_presshub_ai_image_summary', '_presshub_ai_image_subject_tags' ] as $meta_key ) {
    ms1_check( "uninstall removes {$meta_key}", false !== strpos( $uninstall, $meta_key ) );
}

// ---------------------------------------------------------------------
// 2. Featured generation: source meta, style hash, structured metadata.
// ---------------------------------------------------------------------
ms1_reset( 777 );
ms1_tables();
ms1_providers( 777 );
$GLOBALS['LLM_QUEUE'][] = json_encode( [
    'title'        => 'Parliament votes on the budget',
    'alt_text'     => 'Lawmakers in a parliamentary chamber during a budget vote',
    'caption'      => 'The House passed the budget (AI-generated illustration)',
    'description'  => 'A wide view of the parliament chamber during a budget vote.',
    'filename'     => 'parliament-budget-vote',
    'summary'      => 'A wide view of the parliament chamber during a budget vote.',
    'subject_tags' => [ '#Parliament', 'Budget Vote', 'parliament', '  ', '', 'lawmakers', 'Cyprus' ],
], JSON_UNESCAPED_UNICODE );

$client = new PressHub_AI_API_Client();
$res    = $client->generate_featured_image( 'A realistic photojournalistic image of a parliament building.', '16:9', 10, [
    'template_id' => 'editorial_cartoon',
    'title'       => 'Parliament votes',
    'content'     => 'The House passed the budget.',
] );
ms1_check( 'featured generation succeeds', ! is_wp_error( $res ) && 777 === (int) ( $res['id'] ?? 0 ) );
ms1_check( 'new image stores aspect meta', '16:9' === get_post_meta( 777, '_presshub_ai_image_aspect', true ) );
ms1_check( 'new image stores template meta from context', 'editorial_cartoon' === get_post_meta( 777, '_presshub_ai_image_template', true ) );
ms1_check( 'new image stores featured source kind meta', 'featured' === get_post_meta( 777, '_presshub_ai_image_source_kind', true ) );
ms1_check( 'featured style hash is the template id', 'editorial_cartoon' === get_post_meta( 777, '_presshub_ai_image_style_hash', true ) );
ms1_check( 'new image stores concise visual summary meta', 'A wide view of the parliament chamber during a budget vote.' === get_post_meta( 777, '_presshub_ai_image_summary', true ) );
ms1_check( 'new image stores normalized English subject tags', [ 'parliament', 'budget vote', 'lawmakers', 'cyprus' ] === get_post_meta( 777, '_presshub_ai_image_subject_tags', true ) );
$chat_reqs = array_values( array_filter( $GLOBALS['CAPTURED_REQUESTS'], fn( $r ) => false !== strpos( $r[0] ?? '', '/v1/chat/completions' ) ) );
$chat_body = json_decode( $chat_reqs[0][1]['body'] ?? '{}', true );
$chat_user = (string) ( $chat_body['messages'][1]['content'] ?? '' );
ms1_check( 'metadata prompt asks for English summary and subject_tags', false !== strpos( $chat_user, '"summary"' ) && false !== strpos( $chat_user, '"subject_tags"' ) && false !== strpos( $chat_user, 'English' ) );
ms1_check( 'featured generation logs generate_featured_image', 1 === count( ms1_token_rows( 'generate_featured_image' ) ) );
$recs = ms1_record_rows( 'image_generation' );
$rec  = end( $recs );
ms1_check( 'featured generation record carries config.action generate_featured_image', is_array( $rec ) && false !== strpos( (string) ( $rec['config_json'] ?? '' ), '"action":"generate_featured_image"' ) );

// ---------------------------------------------------------------------
// 3. Social short via PressHub_Social_Image_Library: source meta, style hash,
// deterministic English structure, action split and record action.
// ---------------------------------------------------------------------
ms1_reset( 778 );
ms1_tables();
ms1_providers( 778 );
PressHub_Social_Image_Library::set_generator( null );
update_post_meta( 760, '_presshub_ai_image_template', 'editorial_cartoon' );
$short_img = PressHub_Social_Image_Library::get_or_create( 760, 'Limassol harbour at dawn with cargo ships', 'Editorial Illustration {description}', '9:16', [
    'title'   => 'Θέμα 1',
    'content' => 'Κείμενο',
], 'tiktok_short' );
ms1_check( 'social short image generation succeeds', ! is_wp_error( $short_img ) && 778 === (int) ( $short_img['id'] ?? 0 ) );
ms1_check( 'short image stores 9:16 aspect meta', '9:16' === get_post_meta( 778, '_presshub_ai_image_aspect', true ) );
ms1_check( 'short image stores short template meta, not the post studio template', 'short' === get_post_meta( 778, '_presshub_ai_image_template', true ) );
ms1_check( 'short image stores tiktok_short source kind meta', 'tiktok_short' === get_post_meta( 778, '_presshub_ai_image_source_kind', true ) );
ms1_check( 'short exact style hash is normalized style sha256', hash( 'sha256', 'editorial illustration {description}' ) === get_post_meta( 778, '_presshub_ai_image_style_hash', true ) );
$short_summary = (string) get_post_meta( 778, '_presshub_ai_image_summary', true );
$short_tags    = get_post_meta( 778, '_presshub_ai_image_subject_tags', true );
ms1_check( 'short image stores an English visual summary from the plan description', 'Limassol harbour at dawn with cargo ships' === $short_summary );
ms1_check( 'short image stores English subject tags from the plan description', is_array( $short_tags ) && in_array( 'limassol', $short_tags, true ) && in_array( 'harbour', $short_tags, true ) && in_array( 'dawn', $short_tags, true ) );
ms1_check( 'plan-described image makes no metadata LLM call', 0 === count( array_filter( $GLOBALS['CAPTURED_REQUESTS'], fn( $r ) => false !== strpos( $r[0] ?? '', '/v1/chat/completions' ) ) ) );
ms1_check( 'short image logs generate_short_image, not featured', 1 === count( ms1_token_rows( 'generate_short_image' ) ) && 0 === count( ms1_token_rows( 'generate_featured_image' ) ) );
$recs = ms1_record_rows( 'image_generation' );
$rec  = end( $recs );
ms1_check( 'short generation record carries config.action generate_short_image', is_array( $rec ) && false !== strpos( (string) ( $rec['config_json'] ?? '' ), '"action":"generate_short_image"' ) );

// ---------------------------------------------------------------------
// 4. Social post image: case/whitespace style normalization and source/action.
// ---------------------------------------------------------------------
ms1_reset( 779 );
ms1_tables();
ms1_providers( 779 );
PressHub_Social_Image_Library::set_generator( null );
update_post_meta( 761, '_presshub_ai_image_template', 'editorial_cartoon' );
$post_img = PressHub_Social_Image_Library::get_or_create( 761, 'EU flag over Nicosia old town at dawn', '  EDITORIAL Illustration   {description} ', '16:9', [
    'title'   => 'Πρωινή Ενημέρωση',
    'content' => 'Κείμενο',
], 'post_images' );
ms1_check( 'social post image generation succeeds', ! is_wp_error( $post_img ) && 779 === (int) ( $post_img['id'] ?? 0 ) );
ms1_check( 'post image stores post_images source meta', 'post_images' === get_post_meta( 779, '_presshub_ai_image_source_kind', true ) );
ms1_check( 'post image stores post_image template meta, not the post studio template', 'post_image' === get_post_meta( 779, '_presshub_ai_image_template', true ) );
ms1_check( 'post image stores 16:9 aspect meta', '16:9' === get_post_meta( 779, '_presshub_ai_image_aspect', true ) );
ms1_check( 'post image style hash normalizes case and whitespace', hash( 'sha256', 'editorial illustration {description}' ) === get_post_meta( 779, '_presshub_ai_image_style_hash', true ) );
ms1_check( 'post image stores summary and tags', '' !== trim( (string) get_post_meta( 779, '_presshub_ai_image_summary', true ) ) && is_array( get_post_meta( 779, '_presshub_ai_image_subject_tags', true ) ) && in_array( 'nicosia', get_post_meta( 779, '_presshub_ai_image_subject_tags', true ), true ) );
ms1_check( 'post image logs generate_social_image, not featured', 1 === count( ms1_token_rows( 'generate_social_image' ) ) && 0 === count( ms1_token_rows( 'generate_featured_image' ) ) );
$recs = ms1_record_rows( 'image_generation' );
$rec  = end( $recs );
ms1_check( 'post image generation record carries config.action generate_social_image', is_array( $rec ) && false !== strpos( (string) ( $rec['config_json'] ?? '' ), '"action":"generate_social_image"' ) );

// Source kind alone selects the action when no explicit action is passed.
foreach ( [ 'tiktok_short' => 'generate_short_image', 'post_images' => 'generate_social_image' ] as $kind => $expected_action ) {
    ms1_reset( 780 );
    ms1_tables();
    ms1_providers( 780 );
    $kind_res = ( new PressHub_AI_API_Client() )->generate_featured_image( 'A vertical frame for a social job.', '9:16', 761, [ 'source_kind' => $kind, 'style' => 'editorial photo style' ] );
    ms1_check( "source kind {$kind} alone selects {$expected_action}", ! is_wp_error( $kind_res ) && 1 === count( ms1_token_rows( $expected_action ) ) );
    ms1_check( "source kind {$kind} stores its source kind meta", $kind === get_post_meta( 780, '_presshub_ai_image_source_kind', true ) );
    ms1_check( "source kind {$kind} stores the exact style hash", hash( 'sha256', 'editorial photo style' ) === get_post_meta( 780, '_presshub_ai_image_style_hash', true ) );
}

// Studio template remembered on the post is used when no template_id is passed.
ms1_reset( 782 );
ms1_tables();
ms1_providers( 782 );
$GLOBALS['POSTS_STORE'][10] = [ 'ID' => 10, 'post_title' => 'Parliament votes', 'post_content' => 'The House passed the budget.', 'post_status' => 'publish' ];
update_post_meta( 10, '_presshub_ai_image_template', 'editorial_illustration' );
$GLOBALS['LLM_QUEUE'][] = json_encode( [ 'title' => 'Parliament chamber', 'alt_text' => 'The chamber', 'caption' => 'The House', 'description' => 'The House.', 'filename' => 'parliament-chamber', 'summary' => 'The parliament chamber.', 'subject_tags' => [ 'parliament' ] ] );
$studio_res = ( new PressHub_AI_API_Client() )->generate_featured_image( 'The parliament chamber during a vote.', '16:9', 10 );
ms1_check( 'post studio template is used when context has no template_id', ! is_wp_error( $studio_res ) && 'editorial_illustration' === get_post_meta( 782, '_presshub_ai_image_template', true ) && 'editorial_illustration' === get_post_meta( 782, '_presshub_ai_image_style_hash', true ) );

// An explicit action in context wins over the source-kind default.
ms1_reset( 783 );
ms1_tables();
ms1_providers( 783 );
$explicit_res = ( new PressHub_AI_API_Client() )->generate_featured_image( 'A social card image.', '16:9', 761, [ 'source_kind' => 'featured', 'action' => 'generate_social_image', 'style' => 'editorial photo' ] );
ms1_check( 'explicit context action selects the logged action', ! is_wp_error( $explicit_res ) && 1 === count( ms1_token_rows( 'generate_social_image' ) ) );

// Missing API key keeps the resolved split action on the failed generation record.
ms1_reset( 784 );
ms1_tables();
$no_key = ( new PressHub_AI_API_Client() )->generate_featured_image( 'A short frame without a provider key.', '9:16', 761, [ 'source_kind' => 'tiktok_short', 'style' => 'editorial photo' ] );
$no_key_recs = ms1_record_rows( 'image_generation' );
$no_key_rec = end( $no_key_recs );
ms1_check( 'missing API key returns no_api_key and records generate_short_image', is_wp_error( $no_key ) && 'no_api_key' === $no_key->get_error_code() && is_array( $no_key_rec ) && false !== strpos( (string) ( $no_key_rec['config_json'] ?? '' ), '"action":"generate_short_image"' ) );

// The library tells the image generator which source, action and style it used.
ms1_reset( 781 );
ms1_providers( 781 );
PressHub_Social_Image_Library::set_generator( function ( $prompt, $aspect, $post_id, $context ) use ( &$seen_ctx ) {
    $seen_ctx = $context;
    return [ 'url' => 'https://example.test/img-781.png', 'id' => 781 ];
} );
PressHub_Social_Image_Library::get_or_create( 762, 'A lighthouse at dawn', 'Editorial photo {description}', '9:16', [ 'title' => 'Θέμα' ], 'tiktok_short' );
PressHub_Social_Image_Library::set_generator( null );
ms1_check( 'library passes source kind, action and exact style in context', is_array( $seen_ctx ) && 'tiktok_short' === ( $seen_ctx['source_kind'] ?? '' ) && 'generate_short_image' === ( $seen_ctx['action'] ?? '' ) && 'Editorial photo {description}' === ( $seen_ctx['style'] ?? '' ) );

ms1_reset( 785 );
ms1_providers( 785 );
$seen_default_ctx = null;
PressHub_Social_Image_Library::set_generator( function ( $prompt, $aspect, $post_id, $context ) use ( &$seen_default_ctx ) {
    $seen_default_ctx = $context;
    return [ 'url' => 'https://example.test/img-785.png', 'id' => 785 ];
} );
PressHub_Social_Image_Library::get_or_create( 763, 'A harbour from the air', 'Editorial photo {description}', '16:9' );
PressHub_Social_Image_Library::set_generator( null );
ms1_check( 'empty library source defaults to social post image source and action', is_array( $seen_default_ctx ) && 'post_images' === ( $seen_default_ctx['source_kind'] ?? '' ) && 'generate_social_image' === ( $seen_default_ctx['action'] ?? '' ) );

// ---------------------------------------------------------------------
// 5. SEO structured metadata: AI response normalization, fallback and disabled.
// ---------------------------------------------------------------------
ms1_reset();
ms1_tables();
ms1_providers( 0 );
$GLOBALS['LLM_QUEUE'][] = json_encode( [
    'title'        => 'Λιμάνι Λεμεσού',
    'alt_text'     => 'Γερανοί σε λιμάνι',
    'caption'      => 'Το λιμάνι (εικονογράφηση AI)',
    'description'  => 'Γερανοί στο λιμάνι.',
    'filename'     => 'harbor-cranes',
    'summary'      => 'Cargo cranes stand at a harbour at sunset.',
    'subject_tags' => [ 'Harbour', '#cranes', 'Sunset', 'harbour', '' ],
], JSON_UNESCAPED_UNICODE );
$seo_meta = PressHub_AI_SEO::generate_image_metadata( 'Harbor cranes at sunset in Limassol. Wide shot.', 'Λιμάνι Λεμεσού', 'Κείμενο', 0 );
ms1_check( 'SEO metadata returns AI summary and normalized subject tags', 'ai' === ( $seo_meta['source'] ?? '' ) && 'Cargo cranes stand at a harbour at sunset.' === ( $seo_meta['summary'] ?? '' ) && [ 'harbour', 'cranes', 'sunset' ] === ( $seo_meta['subject_tags'] ?? null ) );
$seo_user = (string) ( json_decode( ( $GLOBALS['CAPTURED_REQUESTS'][0][1]['body'] ?? '{}' ), true )['messages'][1]['content'] ?? '' );
ms1_check( 'SEO metadata prompt declares summary and subject_tags English', false !== strpos( $seo_user, 'subject_tags' ) && false !== strpos( $seo_user, 'summary' ) && false !== stripos( $seo_user, 'English' ) );

// Fallback (AI metadata disabled) still stores summary and English tags.
ms1_reset();
ms1_tables();
ms1_providers( 0 );
$GLOBALS['OPTIONS_STORE']['presshub_ai_image_metadata_enabled'] = 0;
$fb = PressHub_AI_SEO::generate_image_metadata( 'A lighthouse on a rocky cape. Dramatic sky.', 'Θέμα', '', 0 );
ms1_check( 'fallback metadata carries a one-sentence summary', 'A lighthouse on a rocky cape.' === ( $fb['summary'] ?? '' ) );
ms1_check( 'fallback metadata carries English subject tags without style words', is_array( $fb['subject_tags'] ?? null ) && in_array( 'lighthouse', $fb['subject_tags'], true ) && in_array( 'rocky', $fb['subject_tags'], true ) && in_array( 'cape', $fb['subject_tags'], true ) && ! in_array( 'photo', $fb['subject_tags'], true ) && ! in_array( 'image', $fb['subject_tags'], true ) );
ms1_check( 'disabled metadata makes no AI call', 0 === count( $GLOBALS['CAPTURED_REQUESTS'] ) );
$fb2 = PressHub_AI_SEO::fallback_image_metadata( 'Editorial photo of a lighthouse on a rocky cape', 'Θέμα' );
ms1_check( 'fallback subject tags remove style boilerplate', is_array( $fb2['subject_tags'] ?? null ) && in_array( 'lighthouse', $fb2['subject_tags'], true ) && ! in_array( 'editorial', $fb2['subject_tags'], true ) && ! in_array( 'photo', $fb2['subject_tags'], true ) );

// Tag normalization caps count, strips # and dedupes case-insensitively.
$norm_tags = method_exists( 'PressHub_AI_SEO', 'normalize_subject_tags' ) ? PressHub_AI_SEO::normalize_subject_tags( [ '#One', 'one', 'Two Words', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', '' ], 8 ) : [];
ms1_check( 'subject tag normalization strips, dedupes and caps at 8', 8 === count( $norm_tags ) && 'one' === $norm_tags[0] && 'two words' === $norm_tags[1] && ! in_array( 'nine', $norm_tags, true ) );
$greek_tags = PressHub_AI_SEO::normalize_subject_tags( [ 'Α', 'ΑΒ', 'x', 'xy', '#One', 'one' ] );
ms1_check( 'single-character Greek and Latin tags are rejected', [ 'αβ', 'xy', 'one' ] === $greek_tags );
$greek_fb = PressHub_AI_SEO::fallback_image_metadata( 'Α λιμάνι με πλοία', 'Θέμα' );
ms1_check( 'fallback tags reject one-character Greek words', is_array( $greek_fb['subject_tags'] ?? null ) && ! in_array( 'α', $greek_fb['subject_tags'], true ) && in_array( 'λιμάνι', $greek_fb['subject_tags'], true ) );

echo "MediaReuseSlice1Test: {$checks} checks, {$failures} failed.\n";
if ( $failures > 0 ) {
    exit( 1 );
}
echo "OK\n";
exit( 0 );
