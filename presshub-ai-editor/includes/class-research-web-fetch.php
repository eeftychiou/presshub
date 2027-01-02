<?php
/**
 * Safe page fetching for Daily News Research Articles (#411, Slice 1).
 *
 * Outside web content is untrusted. This class is the one server-side
 * fetcher the research feature uses (including resolving Google grounding
 * redirect links): it accepts http/https on ports 80/443 only, rejects
 * userinfo, resolves the host and refuses loopback, private, link-local,
 * multicast, reserved and IPv4-mapped private addresses. Redirects are
 * followed manually (up to 3 hops) and every hop is checked again. Requests
 * carry no cookies or credentials, use a short timeout and a 3 MB size cap,
 * accept text content types and PDFs (the PDF is read by the PDF reader model
 * row in AI models within the configured byte/page limits), reject HTTP-200
 * consent-wall and paywall-stub pages, and HTML is stripped to plain text so
 * raw markup never reaches a post or a prompt.
 *
 * The general PressHub_AI_URL_Fetcher is not used here: it has no
 * private-address check.
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Research_Web_Fetch {

    /** Redirects followed after the first request. */
    const MAX_REDIRECTS = 3;

    /** Request timeout in seconds. */
    const TIMEOUT = 10;

    /** Largest response body accepted (3 MB). */
    const MAX_BYTES = 3145728;

    /** User agent for safe research fetches. */
    const USER_AGENT = 'PressHub-AI-Research/1.0';

    /** Action and generation record kind of the PDF reader model call (#564). */
    const PDF_ACTION = 'research_pdf_extract';

    /** Default output token limit for PDF extraction (matches settings default; includes thinking tokens). */
    const PDF_DEFAULT_MAX_TOKENS = 8192;

    /** Default timeout (seconds) for PDF extraction (matches settings default). */
    const PDF_DEFAULT_TIMEOUT = 45;

    /** Provider types that support native inline PDF uploads in PressHub_AI_API_Client. */
    const PDF_SUPPORTED_PROVIDERS = [ 'gemini', 'anthropic' ];

    /** Setup Check warning when research articles are on and the PDF reader cannot read inline PDFs. */
    public static function pdf_setup_problem(): string {
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) || ! PressHub_AI_Settings_Storage::get_research_articles_enabled() ) {
            return '';
        }
        if ( ! class_exists( 'PressHub_AI_API_Client' ) ) {
            return '';
        }
        $config = PressHub_AI_API_Client::resolve_module_config( 'research_pdf', true );
        $type   = strtolower( trim( (string) ( $config['type'] ?? '' ) ) );
        if ( '' !== $type && ! in_array( $type, self::PDF_SUPPORTED_PROVIDERS, true ) ) {
            return sprintf(
                /* translators: %s: configured provider type */
                __( 'Daily research articles are switched on, but the PDF reader uses a %s provider that cannot read inline PDF files. Pick a Gemini or Anthropic provider for PDF reader in AI models.', 'presshub-ai-editor' ),
                $type
            );
        }
        return '';
    }

    /** Longest page text treated as a possible consent/paywall stub (#564). */
    const CONSENT_PAYWALL_MAX_CHARS = 2500;

    /** @var callable|null Test seam: fn( string $host ): string[]|WP_Error. */
    private static $resolver = null;

    /**
     * Set (or clear with null) the host resolver used in tests.
     *
     * @param callable|null $resolver fn( string $host ): string[]|WP_Error.
     */
    public static function set_resolver( ?callable $resolver ): void {
        self::$resolver = $resolver;
    }

    /**
     * Check that a URL is safe to fetch: http/https on the default port,
     * no userinfo, and a host whose resolved addresses are all public.
     *
     * @param string $url URL to check.
     * @return true|WP_Error True when safe.
     */
    public static function validate_url( string $url ) {
        $url = trim( $url );
        if ( '' === $url ) {
            return new WP_Error( 'invalid_url', __( 'The web address is empty.', 'presshub-ai-editor' ) );
        }
        // Raw whitespace, control characters or backslashes can confuse URL parsers.
        if ( preg_match( '/[\x00-\x20\x7f]/', $url ) || false !== strpos( $url, '\\' ) ) {
            return new WP_Error( 'invalid_url', __( 'The web address contains invalid characters.', 'presshub-ai-editor' ) );
        }
        $parts = self::parse_url( $url );
        if ( ! is_array( $parts ) || empty( $parts['scheme'] ) ) {
            return new WP_Error( 'invalid_url', __( 'The web address is not a valid URL.', 'presshub-ai-editor' ) );
        }
        $scheme = strtolower( (string) $parts['scheme'] );
        if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
            return new WP_Error( 'unsupported_scheme', __( 'Only http and https web addresses are allowed.', 'presshub-ai-editor' ) );
        }
        if ( empty( $parts['host'] ) ) {
            return new WP_Error( 'invalid_url', __( 'The web address is not a valid URL.', 'presshub-ai-editor' ) );
        }
        if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
            return new WP_Error( 'userinfo_not_allowed', __( 'Web addresses with a user name or password are not allowed.', 'presshub-ai-editor' ) );
        }
        $expected_port = 'http' === $scheme ? 80 : 443;
        if ( isset( $parts['port'] ) && (int) $parts['port'] !== $expected_port ) {
            return new WP_Error( 'invalid_port', __( 'Web addresses are allowed only on port 80 (http) or 443 (https).', 'presshub-ai-editor' ) );
        }

        $host = strtolower( (string) $parts['host'] );
        if ( '' === $host ) {
            return new WP_Error( 'invalid_url', __( 'The web address has no host.', 'presshub-ai-editor' ) );
        }
        // IPv6 literal, in brackets as parse_url returns it.
        if ( '[' === $host[0] && ']' === substr( $host, -1 ) ) {
            $ip = substr( $host, 1, -1 );
            if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
                return new WP_Error( 'invalid_host', __( 'The web address has an invalid host.', 'presshub-ai-editor' ) );
            }
            return self::is_public_ip( $ip )
                ? true
                : new WP_Error( 'private_address', __( 'The web address points to a private or reserved address.', 'presshub-ai-editor' ) );
        }
        // IPv4 literal needs no DNS lookup.
        if ( filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
            return self::is_public_ip( $host )
                ? true
                : new WP_Error( 'private_address', __( 'The web address points to a private or reserved address.', 'presshub-ai-editor' ) );
        }

        $host = rtrim( $host, '.' );
        if ( '' === $host ) {
            return new WP_Error( 'invalid_url', __( 'The web address has no host.', 'presshub-ai-editor' ) );
        }
        foreach ( [ '.localhost', '.local', '.internal', '.home', '.lan' ] as $local_suffix ) {
            if ( $host === ltrim( $local_suffix, '.' ) || substr( $host, -strlen( $local_suffix ) ) === $local_suffix ) {
                return new WP_Error( 'private_address', __( 'The web address points to a local host.', 'presshub-ai-editor' ) );
            }
        }
        if ( false === strpos( $host, '.' ) ) {
            return new WP_Error( 'private_address', __( 'The web address points to a local host.', 'presshub-ai-editor' ) );
        }

        $ips = self::resolve_host( $host );
        if ( is_wp_error( $ips ) ) {
            return $ips;
        }
        if ( empty( $ips ) ) {
            return new WP_Error( 'resolve_failed', __( 'The web address host name could not be resolved.', 'presshub-ai-editor' ) );
        }
        foreach ( $ips as $ip ) {
            if ( ! self::is_public_ip( (string) $ip ) ) {
                return new WP_Error( 'private_address', __( 'The web address points to a private or reserved address.', 'presshub-ai-editor' ) );
            }
        }
        return true;
    }

    /**
     * Resolve a host name to its IP addresses (IPv4 and IPv6).
     *
     * @param string $host Host name.
     * @return string[]|WP_Error
     */
    private static function resolve_host( string $host ) {
        if ( null !== self::$resolver ) {
            $resolved = call_user_func( self::$resolver, $host );
            if ( is_wp_error( $resolved ) ) {
                return $resolved;
            }
            $list = [];
            foreach ( (array) $resolved as $ip ) {
                $ip = trim( (string) $ip );
                if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
                    $list[] = $ip;
                }
            }
            return array_values( array_unique( $list ) );
        }
        $ips = [];
        if ( function_exists( 'gethostbynamel' ) ) {
            $v4 = gethostbynamel( $host );
            if ( is_array( $v4 ) ) {
                $ips = $v4;
            }
        }
        if ( function_exists( 'dns_get_record' ) && defined( 'DNS_AAAA' ) ) {
            $aaaa = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing AAAA record is not an error; the guard falls back to the collected IPs.
            if ( is_array( $aaaa ) ) {
                foreach ( $aaaa as $record ) {
                    if ( ! empty( $record['ipv6'] ) && false !== filter_var( $record['ipv6'], FILTER_VALIDATE_IP ) ) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }
        return array_values( array_unique( array_map( 'strval', $ips ) ) );
    }

    /**
     * Whether an IP address is a public address safe to contact.
     *
     * @param string $ip IPv4 or IPv6 address.
     * @return bool True when public.
     */
    public static function is_public_ip( string $ip ): bool {
        $ip = trim( $ip );
        if ( false !== strpos( $ip, '%' ) ) {
            return false; // Zone-scoped link-local address.
        }
        $packed = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input is handled by the false return.
        if ( false === $packed ) {
            return false;
        }
        if ( 4 === strlen( $packed ) ) {
            return ! self::ipv4_is_blocked( $packed );
        }
        if ( 16 === strlen( $packed ) ) {
            // IPv4-mapped (::ffff:a.b.c.d) and NAT64 (64:ff9b::a.b.c.d) carry an IPv4 address.
            $mapped_prefix = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff";
            $nat64_prefix  = "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00";
            if ( 0 === strpos( $packed, $mapped_prefix ) || 0 === strpos( $packed, $nat64_prefix ) ) {
                return ! self::ipv4_is_blocked( substr( $packed, 12, 4 ) );
            }
            return ! self::ipv6_is_blocked( $packed );
        }
        return false;
    }

    /** @param string $packed 4-byte packed IPv4. */
    private static function ipv4_is_blocked( string $packed ): bool {
        foreach ( [
            '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
            '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
            '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        ] as $cidr ) {
            if ( self::ipv4_in_cidr( $packed, $cidr ) ) {
                return true;
            }
        }
        return false;
    }

    /** @param string $packed 16-byte packed IPv6. */
    private static function ipv6_is_blocked( string $packed ): bool {
        foreach ( [
            '::/128', '::1/128', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64',
            '2001::/23', '2001:2::/48', '2001:10::/28', '2001:20::/28', '2001:db8::/32',
            '2002::/16', '3fff::/20', 'fc00::/7', 'fe80::/10', 'ff00::/8',
        ] as $cidr ) {
            if ( self::ipv6_in_cidr( $packed, $cidr ) ) {
                return true;
            }
        }
        return false;
    }

    private static function ipv4_in_cidr( string $packed, string $cidr ): bool {
        [ $net, $bits ] = array_pad( explode( '/', $cidr, 2 ), 2, '32' );
        $net_packed = @inet_pton( $net ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- internal CIDR literals only.
        if ( false === $net_packed || 4 !== strlen( $net_packed ) ) {
            return false;
        }
        $bits = max( 0, min( 32, (int) $bits ) );
        $mask = 0 === $bits ? 0 : ( ( 0xFFFFFFFF << ( 32 - $bits ) ) & 0xFFFFFFFF );
        $a    = unpack( 'N', $packed )[1];
        $b    = unpack( 'N', $net_packed )[1];
        return ( $a & $mask ) === ( $b & $mask );
    }

    private static function ipv6_in_cidr( string $packed, string $cidr ): bool {
        [ $net, $bits ] = array_pad( explode( '/', $cidr, 2 ), 2, '128' );
        $net_packed = @inet_pton( $net ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- internal CIDR literals only.
        if ( false === $net_packed || 16 !== strlen( $net_packed ) ) {
            return false;
        }
        $bits = max( 0, min( 128, (int) $bits ) );
        $full = intdiv( $bits, 8 );
        $rem  = $bits % 8;
        if ( $full > 0 && substr( $packed, 0, $full ) !== substr( $net_packed, 0, $full ) ) {
            return false;
        }
        if ( $rem > 0 ) {
            $mask = ( 0xFF << ( 8 - $rem ) ) & 0xFF;
            return ( ord( $packed[ $full ] ) & $mask ) === ( ord( $net_packed[ $full ] ) & $mask );
        }
        return true;
    }

    /**
     * Fetch a URL safely and return its plain text (or the text a PDF reader
     * model extracts from a PDF page).
     *
     * @param string $url     URL to fetch.
     * @param array  $context Optional post_id/date for the PDF generation record.
     * @return array{url:string,status:int,content_type:string,text:string,redirects:int}|WP_Error
     */
    public static function fetch( string $url, array $context = [] ) {
        $response = self::request( $url );
        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $code = (int) $response['status'];
        if ( $code < 200 || $code >= 300 ) {
            return new WP_Error( 'http_error', sprintf( /* translators: %d: HTTP status code. */ __( 'The page answered with HTTP %d.', 'presshub-ai-editor' ), $code ), [ 'url' => $response['url'], 'http_code' => $code ] );
        }
        $content_type = strtolower( trim( (string) explode( ';', (string) ( $response['headers']['content-type'] ?? '' ) )[0] ) );
        $is_pdf       = 'application/pdf' === $content_type;
        if ( ! $is_pdf && ! self::is_text_content_type( $content_type ) ) {
            return new WP_Error( 'unsupported_content_type', __( 'Only text web pages and PDFs are fetched.', 'presshub-ai-editor' ), [ 'url' => $response['url'], 'content_type' => $content_type ] );
        }
        $body = (string) $response['body'];
        if ( '' === trim( $body ) ) {
            return new WP_Error( 'empty_content', __( 'The page had no content.', 'presshub-ai-editor' ), [ 'url' => $response['url'] ] );
        }
        if ( $is_pdf ) {
            $max_bytes = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_pdf_max_bytes() : 5242880;
            if ( strlen( $body ) > $max_bytes ) {
                return new WP_Error(
                    'pdf_too_large',
                    sprintf(
                        /* translators: 1: PDF size in bytes, 2: limit in bytes */
                        __( 'The PDF is %1$d bytes, more than the %2$d-byte limit.', 'presshub-ai-editor' ),
                        strlen( $body ),
                        $max_bytes
                    ),
                    [ 'url' => $response['url'], 'bytes' => strlen( $body ), 'max_bytes' => $max_bytes ]
                );
            }
            if ( 0 !== strncmp( ltrim( $body ), '%PDF-', 5 ) ) {
                return new WP_Error( 'pdf_extraction_failed', __( 'The file is not a readable PDF.', 'presshub-ai-editor' ), [ 'url' => $response['url'], 'reason' => 'not_pdf' ] );
            }
            $pages     = self::pdf_page_count( $body );
            $max_pages = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_pdf_max_pages() : 20;
            if ( $pages > $max_pages ) {
                return new WP_Error(
                    'pdf_too_many_pages',
                    sprintf(
                        /* translators: 1: PDF pages, 2: page limit */
                        __( 'The PDF has %1$d pages, more than the %2$d-page limit.', 'presshub-ai-editor' ),
                        $pages,
                        $max_pages
                    ),
                    [ 'url' => $response['url'], 'pages' => $pages, 'max_pages' => $max_pages ]
                );
            }
            $truncated = false;
            $text      = self::extract_pdf_text( $body, (string) $response['url'], $pages, $context, $truncated );
            if ( is_wp_error( $text ) ) {
                return $text;
            }
            $text = self::normalize_text( $text );
            if ( '' === $text ) {
                return new WP_Error( 'pdf_extraction_failed', __( 'The PDF reader model returned no text for the PDF.', 'presshub-ai-editor' ), [ 'url' => $response['url'], 'pages' => $pages, 'reason' => 'empty_text' ] );
            }
            $out = [
                'url'          => (string) $response['url'],
                'status'       => $code,
                'content_type' => $content_type,
                'text'         => $text,
                'redirects'    => (int) $response['redirects'],
                'pages'        => $pages,
                'extraction'   => 'model',
            ];
            if ( $truncated ) {
                $out['truncated'] = true;
            }
            return $out;
        }
        if ( strlen( $body ) > self::MAX_BYTES ) {
            return new WP_Error( 'response_too_large', __( 'The page is larger than the allowed size.', 'presshub-ai-editor' ), [ 'url' => $response['url'] ] );
        }
        $is_html = ( false !== strpos( $content_type, 'html' ) || false !== strpos( $content_type, 'xml' ) );
        $text    = $is_html ? self::strip_html( $body ) : self::normalize_text( $body );
        if ( '' === $text ) {
            return new WP_Error( 'empty_content', __( 'The page had no usable text.', 'presshub-ai-editor' ), [ 'url' => $response['url'] ] );
        }
        $stub = self::consent_or_paywall_subtype( $text );
        if ( '' !== $stub ) {
            return new WP_Error(
                'consent_wall_or_paywall',
                __( 'The page is a consent wall or paywall stub, not article text.', 'presshub-ai-editor' ),
                [ 'url' => $response['url'], 'subtype' => $stub ]
            );
        }
        return [
            'url'          => (string) $response['url'],
            'status'       => $code,
            'content_type' => $content_type,
            'text'         => $text,
            'redirects'    => (int) $response['redirects'],
        ];
    }

    /**
     * Whether page text looks like an HTTP-200 consent wall or paywall stub.
     * Only short pages are classified so a real article is never dropped for a
     * footer subscription prompt.
     *
     * @param string $text Plain page text.
     * @return string '' | consent_wall | paywall_stub
     */
    public static function consent_or_paywall_subtype( string $text ): string {
        $text = trim( $text );
        $len  = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
        if ( 0 === $len || $len > self::CONSENT_PAYWALL_MAX_CHARS ) {
            return '';
        }
        $flat = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
        $flat = (string) preg_replace( '/\s+/u', ' ', $flat );
        $consent = [
            'accept all cookies', 'accept cookies', 'manage cookies', 'cookie settings',
            'cookie policy', 'we value your privacy', 'we use cookies', 'this site uses cookies',
            'by clicking accept', 'agree to the use of cookies', 'consent to cookies',
            'αποδοχή cookies', 'πολιτική cookies', 'χρησιμοποιούμε cookies',
        ];
        $paywall = [
            'subscribe to continue', 'subscribe to read', 'already a subscriber',
            'log in to continue', 'sign in to continue', 'to continue reading',
            'register to continue', 'for subscribers only', 'subscriber-only', 'subscribers only',
            'create a free account', 'this article is reserved',
            'συνδρομητές μόνο', 'για να συνεχίσετε', 'κάντε συνδρομή', 'συνδεθείτε για να συνεχίσετε', 'εγγραφείτε για να',
        ];
        $consent_hits = 0;
        $paywall_hits = 0;
        foreach ( $consent as $needle ) {
            if ( false !== strpos( $flat, $needle ) ) {
                $consent_hits++;
            }
        }
        foreach ( $paywall as $needle ) {
            if ( false !== strpos( $flat, $needle ) ) {
                $paywall_hits++;
            }
        }
        $strong_consent = false;
        foreach ( [ 'accept all cookies', 'we value your privacy', 'manage cookies', 'αποδοχή cookies' ] as $needle ) {
            if ( false !== strpos( $flat, $needle ) ) {
                $strong_consent = true;
            }
        }
        $strong_paywall = false;
        foreach ( [ 'subscribe to continue', 'already a subscriber', 'to continue reading', 'subscribers only', 'συνδρομητές μόνο', 'για να συνεχίσετε' ] as $needle ) {
            if ( false !== strpos( $flat, $needle ) ) {
                $strong_paywall = true;
            }
        }
        $is_consent = $consent_hits >= 2 || ( 1 === $consent_hits && $strong_consent );
        $is_paywall = $paywall_hits >= 2 || ( 1 === $paywall_hits && $strong_paywall );
        if ( $is_consent && $is_paywall ) {
            return $consent_hits >= $paywall_hits ? 'consent_wall' : 'paywall_stub';
        }
        if ( $is_consent ) {
            return 'consent_wall';
        }
        return $is_paywall ? 'paywall_stub' : '';
    }

    /** Rough page count from PDF markers (no PHP PDF library): /Type /Page objects, else /Count. */
    public static function pdf_page_count( string $bytes ): int {
        $count = preg_match_all( '/\/Type\s*\/Page\b(?!s)/', $bytes );
        if ( is_int( $count ) && $count > 0 ) {
            return $count;
        }
        if ( preg_match_all( '/\/Count\s+(\d+)/', $bytes, $m ) ) {
            $max = 0;
            foreach ( (array) ( $m[1] ?? [] ) as $n ) {
                $max = max( $max, (int) $n );
            }
            if ( $max > 0 ) {
                return $max;
            }
        }
        return 1;
    }

    /**
     * Read a PDF with the PDF reader AI model row: the PDF bytes are sent to
     * the model as an inline file (no PHP PDF library, no worker job).
     *
     * @param string $bytes   PDF bytes.
     * @param string $url     Source URL (metadata only).
     * @param int    $pages   Page count already checked by the limit.
     * @param array  $context   Optional post_id/date.
     * @param bool   $truncated Set true when a truncated prefix was kept at the token limit.
     * @return string|WP_Error Extracted plain text.
     */
    private static function extract_pdf_text( string $bytes, string $url, int $pages, array $context = [], bool &$truncated = false ) {
        if ( ! class_exists( 'PressHub_AI_API_Client' ) ) {
            return new WP_Error( 'pdf_extraction_failed', __( 'The AI client is unavailable; the PDF cannot be read.', 'presshub-ai-editor' ), [ 'url' => $url, 'reason' => 'no_api_client' ] );
        }
        $prompt_path = dirname( __DIR__ ) . '/assets/prompts/research/pdf_extract_system.txt';
        $system      = is_readable( $prompt_path ) ? trim( (string) file_get_contents( $prompt_path ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin asset.
        if ( '' === $system ) {
            return new WP_Error( 'pdf_extraction_failed', __( 'The PDF reader prompt asset is missing.', 'presshub-ai-editor' ), [ 'url' => $url, 'reason' => 'prompt_missing' ] );
        }
        $name = basename( (string) ( function_exists( 'wp_parse_url' ) ? wp_parse_url( $url, PHP_URL_PATH ) : parse_url( $url, PHP_URL_PATH ) ) );
        if ( '' === $name || '.' === $name || '/' === $name ) {
            $name = 'document.pdf';
        }
        $user = sprintf( 'Extract the full text of the attached PDF "%s".', $name );

        $tmp = trailingslashit( sys_get_temp_dir() ) . 'presshub-pdf-' . wp_generate_password( 12, false ) . '.pdf';
        if ( false === @file_put_contents( $tmp, $bytes ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- failure is handled by the return value.
            return new WP_Error( 'pdf_extraction_failed', __( 'A temporary file for the PDF could not be written.', 'presshub-ai-editor' ), [ 'url' => $url, 'reason' => 'tmp_write_failed' ] );
        }

        $client = new PressHub_AI_API_Client( 'research_pdf' );
        $client->set_action( self::PDF_ACTION );
        $client->suppress_provider_prompt_log = true;
        $max_tokens = class_exists( 'PressHub_AI_Settings_Storage' )
            ? PressHub_AI_Settings_Storage::get_research_pdf_max_tokens()
            : self::PDF_DEFAULT_MAX_TOKENS;
        $timeout = class_exists( 'PressHub_AI_Settings_Storage' )
            ? PressHub_AI_Settings_Storage::get_research_pdf_timeout()
            : self::PDF_DEFAULT_TIMEOUT;
        $client->set_max_tokens( $max_tokens )->set_timeout( $timeout );
        $started   = class_exists( 'PressHub_AI_Generation_Recorder' ) ? PressHub_AI_Generation_Recorder::begin_call() : microtime( true );
        $post_id   = isset( $context['post_id'] ) && is_numeric( $context['post_id'] ) ? max( 0, (int) $context['post_id'] ) : 0;
        $date      = isset( $context['date'] ) && is_scalar( $context['date'] ) ? trim( (string) $context['date'] ) : '';
        try {
            $result = $client->call_provider(
                $system,
                $user,
                false,
                [ $tmp ],
                0.0,
                [
                    'action'               => self::PDF_ACTION,
                    'url'                  => $url,
                    'bytes'                => strlen( $bytes ),
                    'pages'                => $pages,
                    'date'                 => $date,
                    'allow_truncated_text' => true,
                ]
            );
        } catch ( \Throwable $t ) {
            $result = new WP_Error( 'pdf_extraction_failed', $t->getMessage() );
        }
        $truncated = $client->was_last_response_truncated();
        @unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- failure is handled by the return value.

        if ( class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            PressHub_AI_Generation_Recorder::finish_call(
                $started,
                self::PDF_ACTION,
                $client,
                $system,
                $user,
                $result,
                [
                    'config'  => [
                        'action'    => self::PDF_ACTION,
                        'module'    => 'research_pdf',
                        'url'       => $url,
                        'bytes'     => strlen( $bytes ),
                        'pages'     => $pages,
                        'date'      => $date,
                        'truncated' => $truncated,
                    ],
                    'inputs'  => [
                        'url'    => $url,
                        'bytes'  => strlen( $bytes ),
                        'pages'  => $pages,
                    ],
                    'post_id' => $post_id,
                ]
            );
        }
        if ( is_wp_error( $result ) ) {
            return new WP_Error( 'pdf_extraction_failed', $result->get_error_message(), [ 'url' => $url, 'reason' => $result->get_error_code(), 'pages' => $pages ] );
        }
        return is_string( $result ) ? $result : '';
    }

    /**
     * Follow redirects safely and return the final URL.
     *
     * @param string $url URL to resolve.
     * @return string|WP_Error Final URL.
     */
    public static function resolve_redirect( string $url ) {
        $response = self::request( $url );
        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $code = (int) $response['status'];
        if ( $code < 200 || $code >= 300 ) {
            return new WP_Error( 'http_error', sprintf( /* translators: %d: HTTP status code. */ __( 'The page answered with HTTP %d.', 'presshub-ai-editor' ), $code ), [ 'url' => $response['url'], 'http_code' => $code ] );
        }
        return (string) $response['url'];
    }

    /**
     * Perform a GET with manual redirect following, validating every hop.
     *
     * @param string $url Start URL.
     * @return array{url:string,status:int,headers:array<string,string>,body:string,redirects:int}|WP_Error
     */
    private static function request( string $url ) {
        $valid = self::validate_url( $url );
        if ( is_wp_error( $valid ) ) {
            return $valid;
        }
        $current = trim( $url );
        $hops    = 0;
        while ( true ) {
            $pdf_max = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_pdf_max_bytes() : 5242880;
            $max_fetch = max( self::MAX_BYTES, $pdf_max );
            $args = [
                'redirection'         => 0,
                'timeout'             => self::TIMEOUT,
                'user-agent'          => self::USER_AGENT,
                'limit_response_size' => $max_fetch + 1,
                'headers'             => [
                    'Accept' => 'text/html,application/xhtml+xml,text/plain;q=0.9,application/pdf;q=0.8,*/*;q=0.5',
                ],
            ];
            $response = wp_remote_get( $current, $args );
            if ( is_wp_error( $response ) ) {
                return new WP_Error( 'fetch_failed', __( 'The page could not be reached.', 'presshub-ai-editor' ), [ 'url' => $current, 'error' => $response->get_error_message() ] );
            }
            $code = (int) wp_remote_retrieve_response_code( $response );
            if ( in_array( $code, [ 301, 302, 303, 307, 308 ], true ) ) {
                if ( $hops >= self::MAX_REDIRECTS ) {
                    return new WP_Error( 'too_many_redirects', __( 'The page redirected too many times.', 'presshub-ai-editor' ), [ 'url' => $current ] );
                }
                $location = self::header_value( $response, 'location' );
                if ( '' === $location ) {
                    return new WP_Error( 'redirect_without_location', __( 'The page redirected without a target address.', 'presshub-ai-editor' ), [ 'url' => $current ] );
                }
                $next = self::resolve_relative_url( $current, $location );
                $ok   = self::validate_url( $next );
                if ( is_wp_error( $ok ) ) {
                    return $ok;
                }
                $current = $next;
                $hops++;
                continue;
            }
            $body = (string) wp_remote_retrieve_body( $response );
            return [
                'url'       => $current,
                'status'    => $code,
                'headers'   => self::response_headers( $response ),
                'body'      => $body,
                'redirects' => $hops,
            ];
        }
    }

    /** Whether a content type is plain text or HTML/XML. */
    private static function is_text_content_type( string $content_type ): bool {
        if ( '' === $content_type ) {
            return false;
        }
        if ( 0 === strpos( $content_type, 'text/' ) ) {
            return true;
        }
        return in_array( $content_type, [ 'application/xhtml+xml', 'application/xml' ], true );
    }

    /** Normalized lower-case headers from a response. */
    private static function response_headers( $response ): array {
        $headers = [];
        $raw     = is_array( $response ) ? ( $response['headers'] ?? [] ) : [];
        if ( is_object( $raw ) ) {
            if ( method_exists( $raw, 'getAll' ) ) {
                $raw = $raw->getAll();
            } elseif ( $raw instanceof Traversable ) {
                $raw = iterator_to_array( $raw );
            } else {
                $raw = (array) $raw;
            }
        }
        if ( is_array( $raw ) ) {
            foreach ( $raw as $name => $value ) {
                $headers[ strtolower( (string) $name ) ] = is_array( $value ) ? (string) reset( $value ) : (string) $value;
            }
        }
        return $headers;
    }

    /** One response header value (case-insensitive), or ''. */
    private static function header_value( $response, string $name ): string {
        $name = strtolower( $name );
        if ( is_array( $response ) && isset( $response['headers'] ) && is_array( $response['headers'] ) ) {
            foreach ( $response['headers'] as $key => $value ) {
                if ( strtolower( (string) $key ) === $name ) {
                    return is_array( $value ) ? (string) reset( $value ) : (string) $value;
                }
            }
        }
        if ( function_exists( 'wp_remote_retrieve_header' ) ) {
            $value = wp_remote_retrieve_header( $response, $name );
            if ( is_array( $value ) ) {
                return (string) reset( $value );
            }
            return (string) $value;
        }
        return '';
    }

    /** Resolve a possibly relative Location header against the current URL. */
    private static function resolve_relative_url( string $base, string $location ): string {
        $location = trim( $location );
        if ( preg_match( '#^https?://#i', $location ) ) {
            return $location;
        }
        $parts  = self::parse_url( $base );
        $scheme = (string) ( $parts['scheme'] ?? 'https' );
        $host   = (string) ( $parts['host'] ?? '' );
        $port   = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
        if ( 0 === strpos( $location, '//' ) ) {
            return $scheme . ':' . $location;
        }
        if ( 0 === strpos( $location, '/' ) ) {
            return $scheme . '://' . $host . $port . $location;
        }
        $path = (string) ( $parts['path'] ?? '/' );
        $dir  = substr( $path, 0, (int) strrpos( $path, '/' ) + 1 );
        if ( '' === $dir ) {
            $dir = '/';
        }
        return $scheme . '://' . $host . $port . $dir . $location;
    }

    /** wp_parse_url() when available, else parse_url(). */
    private static function parse_url( string $url ) {
        return function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback when WordPress is not loaded.
    }

    /**
     * Strip HTML to plain text: scripts, styles and comments removed, block
     * tags become line breaks, entities decoded, whitespace normalised.
     *
     * @param string $html Raw HTML.
     * @return string Plain text.
     */
    public static function strip_html( string $html ): string {
        $html = (string) preg_replace( '/<!--.*?-->/s', ' ', (string) $html );
        $html = (string) preg_replace( '#<(script|style|noscript|template|svg|head)\b[^>]*>.*?</\1>#is', ' ', $html );
        $html = (string) preg_replace( '#<br\s*/?>#i', "\n", $html );
        $html = (string) preg_replace( '#</(p|div|li|tr|h[1-6]|section|article|header|footer|blockquote|pre|td|th|ul|ol|table)>#i', "\n", $html );
        $text = wp_strip_all_tags( $html );
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        return self::normalize_text( $text );
    }

    /**
     * Normalise plain text: line endings, control characters, invalid UTF-8
     * and repeated whitespace.
     *
     * @param string $text Text.
     * @return string Clean text.
     */
    public static function normalize_text( string $text ): string {
        $text = str_replace( [ "\r\n", "\r" ], "\n", (string) $text );
        $clean = preg_replace( '/[^\x{0009}\x{000A}\x{000D}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}]+/u', ' ', $text );
        if ( null === $clean ) {
            $clean = preg_replace( '/[^\x09\x0A\x20-\x7E]/', ' ', $text );
        }
        $text = (string) $clean;
        $text = (string) preg_replace( '/[\x{00A0} \t]+/u', ' ', $text );
        $text = (string) preg_replace( "/[ \t]*\n[ \t]*/", "\n", $text );
        $text = (string) preg_replace( "/\n{3,}/", "\n\n", $text );
        return trim( $text );
    }
}
