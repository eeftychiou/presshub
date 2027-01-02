<?php
/**
 * DeepSeek Files API support tests:
 *  1. Multipart upload field order (purpose before file), expiry fields, /files URL normalization.
 *  2. Chat completions request sends content blocks with type=file + file_id and type=text.
 *  3. Best-effort DELETE /files/:file_id cleanup runs after both success and chat failure.
 *  4. Image uploads use purpose=user_data; video/audio fail with file_error before any upload.
 *  5. PressHub_AI_Research_Web_Fetch::fetch() extracts PDF text via DeepSeek Files API.
 *  6. PressHub_Setup_Check::problems() accepts deepseek + deepseek-flash, warns for deepseek-chat and openai.
 *  7. PressHub_AI_Press_Release_Inbox::gemini_read_file() reads PDFs via DeepSeek when Gemini is absent.
 */

if ( ! function_exists( 'wp_remote_request' ) ) {
    function wp_remote_request( $url, $args = [] ) {
        $GLOBALS['CAPTURED_REQUESTS_GENERIC'][] = [ $url, $args ];
        if ( isset( $GLOBALS['REQUEST_FILTER'] ) && is_callable( $GLOBALS['REQUEST_FILTER'] ) ) {
            $res = call_user_func( $GLOBALS['REQUEST_FILTER'], $url, $args );
            if ( null !== $res ) {
                return $res;
            }
        }
        return [
            'response' => [ 'code' => 200 ],
            'body'     => '{"id":"file-api-test","object":"file","deleted":true}',
        ];
    }
}
if ( ! function_exists( 'add_meta_box' ) ) { function add_meta_box( ...$a ) { return true; } }
if ( ! function_exists( 'plugin_dir_path' ) ) { function plugin_dir_path( $file ) { return dirname( $file ) . '/'; } }
if ( ! function_exists( 'plugin_dir_url' ) ) { function plugin_dir_url( $file ) { return 'http://example.test/wp-content/plugins/presshub-ai-editor/'; } }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( $file, $callback ) { return true; } }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { return true; } }
if ( ! function_exists( 'delete_post_meta' ) ) { function delete_post_meta( $post_id, $key, $value = '' ) { unset( $GLOBALS['POST_META_STORE'][ $post_id ][ $key ] ); return true; } }
if ( ! function_exists( 'get_users' ) ) {
    function get_users( $args = [] ) {
        return array_values( array_filter( (array) ( $GLOBALS['MOCK_USERS'] ?? [] ), static fn( $u ) => ! empty( $u->ID ) ) );
    }
}
if ( ! function_exists( 'user_can' ) ) {
    function user_can( $user_id, $cap ) {
        $u = $GLOBALS['MOCK_USERS'][ (int) $user_id ] ?? null;
        return $u && ( ! empty( $u->allcaps[ $cap ] ) || in_array( $cap, (array) ( $u->caps ?? [] ), true ) );
    }
}

require_once __DIR__ . '/wordpress-stubs.php';
require_once __DIR__ . '/wp-action-wrapper.php';
defined( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER' ) || define( 'PRESSHUB_AI_SKIP_UPDATE_CHECKER', true );
require_once dirname( __DIR__ ) . '/presshub-ai-editor.php';

$checks   = 0;
$failures = 0;
function ds_check( string $label, bool $ok ): void {
    global $checks, $failures;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

$GLOBALS['CURRENT_USER_CAPS'] = [ 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options' ];
$GLOBALS['CURRENT_USER_ID']   = 1;
$GLOBALS['MOCK_USERS']        = [
    1 => (object) [
        'ID'         => 1,
        'user_email' => 'editor@example.test',
        'allcaps'    => [ 'read' => true, 'edit_others_posts' => true, 'manage_options' => true ],
    ],
];
PressHub_AI_Token_Logger::create_table();
PressHub_AI_Generation_Recorder::create_table();

function ds_reset( array $providers = [], array $opts = [] ): void {
    $GLOBALS['CAPTURED_REQUESTS']         = [];
    $GLOBALS['CAPTURED_REQUESTS_GENERIC'] = [];
    $GLOBALS['CAPTURED_GETS']             = [];
    $GLOBALS['CAPTURE_FILTER']            = null;
    $GLOBALS['REQUEST_FILTER']            = null;
    $GLOBALS['GET_RESPONSE_FILTER']       = null;
    $GLOBALS['OPTIONS_STORE']             = array_merge( [
        'presshub_ai_configured_providers' => $providers ?: [
            [
                'id'               => 'deepseek-main',
                'type'             => 'deepseek',
                'name'             => 'DeepSeek',
                'base_url'         => 'https://api.deepseek.com/v1',
                'api_key'          => 'sk-ds-test-key',
                'default_model'    => 'deepseek-flash',
                'available_models' => [ 'deepseek-flash', 'deepseek-chat', 'deepseek-reasoner' ],
                'enabled'          => true,
            ],
        ],
        'presshub_ai_research_articles_enabled' => 1,
        'presshub_ai_research_approvers'        => [ 1 ],
        'presshub_ai_research_search_mode'      => 'deepseek_search_api',
        'presshub_ai_research_search_provider'  => 'deepseek-main',
        'presshub_ai_research_search_model'     => 'deepseek-flash',
        'presshub_ai_research_orchestrator_provider' => 'deepseek-main',
        'presshub_ai_research_orchestrator_model'    => 'deepseek-flash',
        'presshub_ai_research_pdf_provider'     => 'deepseek-main',
        'presshub_ai_research_pdf_model'        => 'deepseek-flash',
        'presshub_ai_research_pdf_max_bytes'    => 1048576,
        'presshub_ai_research_pdf_max_pages'    => 20,
        'presshub_ai_qa_enabled'                => 1,
    ], $opts );
}

$tmp_files = [];
function ds_make_tmp( string $ext, string $content ): string {
    global $tmp_files;
    $path = trailingslashit( sys_get_temp_dir() ) . 'ph-ds-test-' . uniqid( '', true ) . '.' . $ext;
    file_put_contents( $path, $content );
    $tmp_files[] = $path;
    return $path;
}

// 1 & 2 & 3a: PDF upload order, URL normalization, chat content blocks, and DELETE cleanup on success.
ds_reset();
$pdf_bytes = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n3 0 obj << /Type /Page >> endobj\n%%EOF";
$pdf_file  = ds_make_tmp( 'pdf', $pdf_bytes );

$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    [ $url, $args ] = $req;
    if ( 'https://api.deepseek.com/files' === $url ) {
        return [
            'response' => [ 'code' => 200 ],
            'body'     => wp_json_encode( [
                'id'       => 'file-api-pdf123',
                'object'   => 'file',
                'bytes'    => 120,
                'purpose'  => 'text_recognition',
                'filename' => 'report.pdf',
            ] ),
        ];
    }
    if ( 'https://api.deepseek.com/v1/chat/completions' === $url ) {
        return [
            'response' => [ 'code' => 200 ],
            'body'     => wp_json_encode( [
                'choices' => [ [ 'message' => [ 'content' => 'Extracted PDF text from DeepSeek.' ], 'finish_reason' => 'stop' ] ],
                'usage'   => [ 'prompt_tokens' => 40, 'completion_tokens' => 10 ],
            ] ),
        ];
    }
    return [ 'response' => [ 'code' => 404 ], 'body' => 'unexpected ' . $url ];
};

$client = new PressHub_AI_API_Client( [
    'id'       => 'deepseek-main',
    'type'     => 'deepseek',
    'base_url' => 'https://api.deepseek.com/v1',
    'api_key'  => 'sk-ds-test-key',
    'model'    => 'deepseek-flash',
] );
$res = $client->call_provider( 'Extract text.', 'Read this PDF.', false, [ $pdf_file ], 0.0 );
ds_check( 'PDF call via DeepSeek returns text', ! is_wp_error( $res ) && 'Extracted PDF text from DeepSeek.' === $res );
ds_check( 'Two POST requests made (upload + chat)', count( $GLOBALS['CAPTURED_REQUESTS'] ) === 2 );
[ $up_url, $up_args ] = $GLOBALS['CAPTURED_REQUESTS'][0];
ds_check( 'Upload URL normalized to /files (no /v1)', 'https://api.deepseek.com/files' === $up_url );
$up_body = (string) ( $up_args['body'] ?? '' );
$pos_purpose = strpos( $up_body, 'name="purpose"' );
$pos_anchor  = strpos( $up_body, 'name="expires_after[anchor]"' );
$pos_seconds = strpos( $up_body, 'name="expires_after[seconds]"' );
$pos_file    = strpos( $up_body, 'name="file"' );
ds_check( 'Multipart contains purpose=text_recognition before file', false !== $pos_purpose && false !== $pos_file && $pos_purpose < $pos_file && false !== strpos( $up_body, 'text_recognition' ) );
ds_check( 'Multipart sets expires_after anchor=created_at and seconds=3600', false !== $pos_anchor && false !== strpos( $up_body, 'created_at' ) && false !== $pos_seconds && false !== strpos( $up_body, '3600' ) );
[ $chat_url, $chat_args ] = $GLOBALS['CAPTURED_REQUESTS'][1];
$chat_body = json_decode( (string) ( $chat_args['body'] ?? '' ), true );
ds_check( 'Chat completions URL preserved', 'https://api.deepseek.com/v1/chat/completions' === $chat_url );
$user_content = $chat_body['messages'][1]['content'] ?? [];
ds_check( 'Chat user content includes file_id block and text block',
    is_array( $user_content )
    && 'file' === ( $user_content[0]['type'] ?? '' )
    && 'file-api-pdf123' === ( $user_content[0]['file_id'] ?? '' )
    && 'text' === ( $user_content[1]['type'] ?? '' )
    && 'Read this PDF.' === ( $user_content[1]['text'] ?? '' )
);
ds_check( 'DELETE cleanup called after success',
    count( $GLOBALS['CAPTURED_REQUESTS_GENERIC'] ) === 1
    && 'https://api.deepseek.com/files/file-api-pdf123' === $GLOBALS['CAPTURED_REQUESTS_GENERIC'][0][0]
    && 'DELETE' === ( $GLOBALS['CAPTURED_REQUESTS_GENERIC'][0][1]['method'] ?? '' )
);

// 3b: Cleanup still runs when chat completions fails.
ds_reset();
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    [ $url ] = $req;
    if ( 'https://api.deepseek.com/files' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'id' => 'file-api-fail99' ] ) ];
    }
    return [ 'response' => [ 'code' => 500 ], 'body' => wp_json_encode( [ 'error' => [ 'message' => 'Simulated server error' ] ] ) ];
};
$res_fail = $client->call_provider( 'Extract text.', 'Read this PDF.', false, [ $pdf_file ], 0.0 );
ds_check( 'Failed chat completion returns WP_Error', is_wp_error( $res_fail ) );
ds_check( 'DELETE cleanup still runs after chat failure',
    count( $GLOBALS['CAPTURED_REQUESTS_GENERIC'] ) === 1
    && 'https://api.deepseek.com/files/file-api-fail99' === $GLOBALS['CAPTURED_REQUESTS_GENERIC'][0][0]
);

// 4: Images use purpose=user_data; video fails with file_error before any HTTP request.
ds_reset();
$png_bytes = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' );
$png_file  = ds_make_tmp( 'png', $png_bytes );
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    [ $url ] = $req;
    if ( 'https://api.deepseek.com/files' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'id' => 'file-api-img1' ] ) ];
    }
    return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => 'Image described.' ] ] ] ] ) ];
};
$img_res = $client->call_provider( 'Describe.', 'What is this?', false, [ $png_file ], 0.0 );
ds_check( 'Image call via DeepSeek succeeds', ! is_wp_error( $img_res ) && 'Image described.' === $img_res );
ds_check( 'Image upload uses purpose=user_data', false !== strpos( (string) ( $GLOBALS['CAPTURED_REQUESTS'][0][1]['body'] ?? '' ), 'user_data' ) );

ds_reset();
$vid_file = ds_make_tmp( 'mp4', 'fake-mp4-bytes' );
$vid_res  = $client->call_provider( 'Transcribe.', 'Video?', false, [ $vid_file ], 0.0 );
ds_check( 'Video upload refused with file_error', is_wp_error( $vid_res ) && 'file_error' === $vid_res->get_error_code() );
ds_check( 'Video refusal makes zero HTTP requests', count( $GLOBALS['CAPTURED_REQUESTS'] ) === 0 );

// 5: Research Web Fetch extracts PDF text via DeepSeek Files API.
ds_reset();
PressHub_AI_Research_Web_Fetch::set_resolver( static fn( $h ) => [ '93.184.216.34' ] );
$GLOBALS['GET_RESPONSE_FILTER'] = static function () use ( $pdf_bytes ) {
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'content-type' => 'application/pdf' ], 'body' => $pdf_bytes ];
};
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    [ $url ] = $req;
    if ( 'https://api.deepseek.com/files' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'id' => 'file-api-fetchpdf' ] ) ];
    }
    return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => 'Fetched PDF body content.' ] ] ] ] ) ];
};
$fetched = PressHub_AI_Research_Web_Fetch::fetch( 'https://example.test/doc.pdf' );
ds_check( 'Research_Web_Fetch extracts PDF via DeepSeek', ! is_wp_error( $fetched ) && false !== strpos( (string) ( $fetched['text'] ?? '' ), 'Fetched PDF body content.' ) );

// 6: Setup Check warnings for PDF reader provider/model.
ds_reset();
$probs_ok = PressHub_Setup_Check::problems();
$has_pdf_warn_ok = (bool) array_filter( $probs_ok, static fn( $p ) => false !== stripos( $p['text'] ?? '', 'PDF reader' ) );
ds_check( 'Setup Check emits no PDF reader warning for deepseek + deepseek-flash', ! $has_pdf_warn_ok );

ds_reset( [], [ 'presshub_ai_research_pdf_model' => 'deepseek-chat' ] );
$probs_chat = PressHub_Setup_Check::problems();
$has_pdf_warn_chat = (bool) array_filter( $probs_chat, static fn( $p ) => false !== stripos( $p['text'] ?? '', 'deepseek-flash' ) );
ds_check( 'Setup Check warns when DeepSeek PDF reader uses deepseek-chat', $has_pdf_warn_chat );

ds_reset( [
    [ 'id' => 'openai-main', 'type' => 'openai', 'name' => 'OpenAI', 'base_url' => 'https://api.openai.com/v1', 'api_key' => 'sk-oa-test', 'default_model' => 'gpt-4o', 'enabled' => true ],
    [ 'id' => 'deepseek-main', 'type' => 'deepseek', 'name' => 'DeepSeek', 'base_url' => 'https://api.deepseek.com/v1', 'api_key' => 'sk-ds-test', 'default_model' => 'deepseek-flash', 'enabled' => true ],
], [
    'presshub_ai_research_pdf_provider' => 'openai-main',
    'presshub_ai_research_pdf_model'    => 'gpt-4o',
] );
$probs_oa = PressHub_Setup_Check::problems();
$has_pdf_warn_oa = (bool) array_filter( $probs_oa, static fn( $p ) => false !== stripos( $p['text'] ?? '', 'PDF reader provider does not support PDF files' ) );
ds_check( 'Setup Check warns when PDF reader uses OpenAI', $has_pdf_warn_oa );

// 7: PressHub_AI_Press_Release_Inbox::gemini_read_file() reads PDF via DeepSeek when Gemini is absent.
ds_reset( [
    [ 'id' => 'deepseek-main', 'type' => 'deepseek', 'name' => 'DeepSeek', 'base_url' => 'https://api.deepseek.com/v1', 'api_key' => 'sk-ds-test', 'default_model' => 'deepseek-chat', 'enabled' => true ],
] );
$GLOBALS['CAPTURE_FILTER'] = static function ( $existing, $req ) {
    [ $url ] = $req;
    if ( 'https://api.deepseek.com/files' === $url ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'id' => 'file-api-inbox1' ] ) ];
    }
    return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => 'Inbox PDF text.' ] ] ] ] ) ];
};
$inbox_res = PressHub_AI_Press_Release_Inbox::gemini_read_file( $pdf_bytes, 'application/pdf', 'Extract.', 'Read PDF.', 'press_release_extract' );
ds_check( 'Inbox gemini_read_file reads PDF with DeepSeek when Gemini absent', ! is_wp_error( $inbox_res ) && 'Inbox PDF text.' === $inbox_res );
$inbox_chat_body = json_decode( (string) ( $GLOBALS['CAPTURED_REQUESTS'][1][1]['body'] ?? '' ), true );
ds_check( 'Inbox DeepSeek fallback uses deepseek-flash model', 'deepseek-flash' === ( $inbox_chat_body['model'] ?? '' ) );

// Cleanup temp files.
foreach ( $tmp_files as $f ) {
    if ( is_file( $f ) ) {
        @unlink( $f );
    }
}

echo "DeepSeekFilesApiTest: {$checks} checks, {$failures} failures\n";
if ( $failures > 0 ) {
    exit( 1 );
}
echo "OK\n";
