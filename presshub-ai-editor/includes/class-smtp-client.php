<?php
/**
 * Minimal pure-PHP SMTP client for the approval mailbox (#549).
 *
 * Sends over the approval mailbox account's SMTP server with STARTTLS/SSL,
 * AUTH PLAIN or LOGIN, envelope sender and recipients. The socket is wrapped
 * in a small transport object so tests can script a fake server.
 *
 * @package PressHub_AI_Editor
 * @since 2.143.33
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Smtp_Stream_Transport {

    /** @var resource|null */
    private $stream = null;

    /**
     * @return true|WP_Error
     */
    public function open( string $host, int $port, string $encryption, int $timeout, bool $verify_ssl ) {
        $context = stream_context_create( [
            'ssl' => [
                'verify_peer'       => $verify_ssl,
                'verify_peer_name'  => $verify_ssl,
                'allow_self_signed' => ! $verify_ssl,
                'SNI_enabled'       => true,
                'peer_name'         => $host,
            ],
        ] );
        $scheme = ( 'ssl' === $encryption ) ? 'ssl' : 'tcp';
        $errno  = 0;
        $errstr = '';
        $stream = @stream_socket_client( "{$scheme}://{$host}:{$port}", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is returned as WP_Error.
        if ( ! $stream ) {
            return new WP_Error( 'smtp_connect_failed', sprintf( 'Could not connect to %s:%d (%s)', $host, $port, $errstr ?: 'unknown error' ) );
        }
        stream_set_timeout( $stream, $timeout );
        $this->stream = $stream;
        return true;
    }

    public function enable_crypto(): bool {
        if ( ! $this->stream ) {
            return false;
        }
        $method = defined( 'STREAM_CRYPTO_METHOD_TLS_CLIENT' ) ? STREAM_CRYPTO_METHOD_TLS_CLIENT : 0;
        return (bool) @stream_socket_enable_crypto( $this->stream, true, $method ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled by the caller.
    }

    public function write( string $data ): bool {
        if ( ! $this->stream ) {
            return false;
        }
        $len     = strlen( $data );
        $written = 0;
        while ( $written < $len ) {
            $n = @fwrite( $this->stream, substr( $data, $written ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- failure is handled by the return value.
            if ( false === $n || 0 === $n ) {
                return false;
            }
            $written += $n;
        }
        return true;
    }

    public function read_line(): ?string {
        if ( ! $this->stream ) {
            return null;
        }
        $line = @fgets( $this->stream ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fgets -- failure is handled by the return value.
        if ( false === $line ) {
            return null;
        }
        return $line;
    }

    public function close(): void {
        if ( $this->stream ) {
            @fclose( $this->stream ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- failure is handled by the return value.
        }
        $this->stream = null;
    }
}

class PressHub_AI_Smtp_Client {

    /** @var object */
    private $transport;

    /** @var bool */
    private $connected = false;

    /** @var string[] */
    private $auth_methods = [];

    public function __construct( $transport = null ) {
        $this->transport = $transport ?: new PressHub_AI_Smtp_Stream_Transport();
    }

    private function client_name(): string {
        $host = function_exists( 'gethostname' ) ? (string) gethostname() : '';
        return '' !== $host ? $host : 'localhost';
    }

    /**
     * Connect, say EHLO and upgrade with STARTTLS when requested.
     *
     * @return true|WP_Error
     */
    public function connect( string $host, int $port, string $encryption = 'tls', int $timeout = 30, bool $verify_ssl = true ) {
        $opened = $this->transport->open( $host, $port, $encryption, $timeout, $verify_ssl );
        if ( is_wp_error( $opened ) ) {
            return $opened;
        }
        $greeting = $this->read_reply();
        if ( is_wp_error( $greeting ) ) {
            $this->transport->close();
            return new WP_Error( 'smtp_bad_greeting', 'The mail server did not send a valid SMTP greeting: ' . $greeting->get_error_message() );
        }
        if ( 220 !== (int) $greeting['code'] ) {
            $this->transport->close();
            return new WP_Error( 'smtp_bad_greeting', 'The mail server did not send a valid SMTP greeting: ' . $greeting['text'] );
        }
        $this->connected = true;
        $ehlo = $this->ehlo();
        if ( is_wp_error( $ehlo ) ) {
            $this->disconnect();
            return $ehlo;
        }
        if ( 'tls' === $encryption ) {
            if ( ! $this->server_has( 'STARTTLS' ) ) {
                $this->disconnect();
                return new WP_Error( 'smtp_starttls_unavailable', 'The SMTP server does not offer STARTTLS.' );
            }
            $start = $this->command( 'STARTTLS', [ 220 ] );
            if ( is_wp_error( $start ) ) {
                $this->disconnect();
                return $start;
            }
            if ( ! $this->transport->enable_crypto() ) {
                $this->disconnect();
                return new WP_Error( 'smtp_starttls_failed', 'STARTTLS negotiation with the SMTP server failed.' );
            }
            $this->auth_methods = [];
            $this->server_features = [];
            $ehlo = $this->ehlo();
            if ( is_wp_error( $ehlo ) ) {
                $this->disconnect();
                return $ehlo;
            }
        }
        return true;
    }

    /** @var string[] */
    private $server_features = [];

    private function server_has( string $feature ): bool {
        return in_array( strtoupper( $feature ), $this->server_features, true );
    }

    private function ehlo() {
        $res = $this->command( 'EHLO ' . $this->client_name(), [ 250 ] );
        if ( is_wp_error( $res ) ) {
            return new WP_Error( 'smtp_ehlo_failed', 'SMTP EHLO failed: ' . $res->get_error_message() );
        }
        $this->server_features = [];
        $this->auth_methods = [];
        foreach ( $res['lines'] as $i => $line ) {
            if ( 0 === $i ) {
                continue;
            }
            $line  = (string) preg_replace( '/^\d{3}[ -]?/', '', trim( $line ) );
            $parts = preg_split( '/\s+/', trim( $line ) );
            if ( empty( $parts ) ) {
                continue;
            }
            $feature = strtoupper( (string) array_shift( $parts ) );
            $this->server_features[] = $feature;
            if ( 'AUTH' === $feature ) {
                foreach ( $parts as $method ) {
                    $this->auth_methods[] = strtoupper( (string) $method );
                }
            }
        }
        return true;
    }

    /**
     * Authenticate with AUTH PLAIN or AUTH LOGIN.
     *
     * @return true|WP_Error
     */
    public function login( string $username, string $password ) {
        if ( ! $this->connected ) {
            return new WP_Error( 'smtp_not_connected', 'Not connected to the SMTP server.' );
        }
        if ( empty( $this->auth_methods ) ) {
            $this->ehlo();
        }
        if ( ! empty( $this->auth_methods ) && ! in_array( 'PLAIN', $this->auth_methods, true ) && ! in_array( 'LOGIN', $this->auth_methods, true ) ) {
            return new WP_Error( 'smtp_auth_unavailable', 'The SMTP server does not offer AUTH PLAIN or AUTH LOGIN.' );
        }
        if ( ! empty( $this->auth_methods ) && ! in_array( 'PLAIN', $this->auth_methods, true ) && in_array( 'LOGIN', $this->auth_methods, true ) ) {
            return $this->auth_login( $username, $password );
        }
        $plain = $this->command( 'AUTH PLAIN ' . base64_encode( "\0" . $username . "\0" . $password ), [ 235 ] );
        if ( is_wp_error( $plain ) && in_array( 'LOGIN', $this->auth_methods, true ) ) {
            return $this->auth_login( $username, $password );
        }
        if ( is_wp_error( $plain ) ) {
            return new WP_Error( 'smtp_auth_failed', 'SMTP authentication failed: ' . $plain->get_error_message() );
        }
        return true;
    }

    private function auth_login( string $username, string $password ) {
        $u = $this->command( 'AUTH LOGIN', [ 334 ] );
        if ( is_wp_error( $u ) ) {
            return new WP_Error( 'smtp_auth_failed', 'SMTP authentication failed: ' . $u->get_error_message() );
        }
        $u2 = $this->command( base64_encode( $username ), [ 334 ] );
        if ( is_wp_error( $u2 ) ) {
            return new WP_Error( 'smtp_auth_failed', 'SMTP authentication failed: ' . $u2->get_error_message() );
        }
        $p = $this->command( base64_encode( $password ), [ 235 ] );
        if ( is_wp_error( $p ) ) {
            return new WP_Error( 'smtp_auth_failed', 'SMTP authentication failed: ' . $p->get_error_message() );
        }
        return true;
    }

    /**
     * Send one already-built RFC 5322 message.
     *
     * @param string   $from_email Envelope sender (the mailbox address).
     * @param string[] $recipients Recipient addresses.
     * @param string   $raw        Headers + body, CRLF line endings.
     * @return true|WP_Error
     */
    public function send_message( string $from_email, array $recipients, string $raw ) {
        if ( ! $this->connected ) {
            return new WP_Error( 'smtp_not_connected', 'Not connected to the SMTP server.' );
        }
        $from_email = trim( str_replace( [ "\r", "\n" ], '', $from_email ) );
        if ( ! $from_email || false === strpos( $from_email, '@' ) ) {
            return new WP_Error( 'smtp_invalid_sender', 'The sender address is missing or invalid.' );
        }
        $recipients = array_values( array_filter( array_map( static function ( $email ) {
            return trim( str_replace( [ "\r", "\n" ], '', (string) $email ) );
        }, $recipients ), static function ( $email ) {
            return '' !== $email && false !== strpos( $email, '@' );
        } ) );
        if ( empty( $recipients ) ) {
            return new WP_Error( 'smtp_no_recipients', 'No valid recipient address was given.' );
        }
        $mail = $this->command( 'MAIL FROM:<' . $from_email . '>', [ 250 ] );
        if ( is_wp_error( $mail ) ) {
            return new WP_Error( 'smtp_sender_rejected', 'SMTP MAIL FROM failed: ' . $mail->get_error_message() );
        }
        foreach ( $recipients as $to ) {
            $rcpt = $this->command( 'RCPT TO:<' . $to . '>', [ 250, 251 ] );
            if ( is_wp_error( $rcpt ) ) {
                return new WP_Error( 'smtp_recipient_rejected', 'SMTP RCPT TO failed: ' . $rcpt->get_error_message() );
            }
        }
        $data = $this->command( 'DATA', [ 354 ] );
        if ( is_wp_error( $data ) ) {
            return new WP_Error( 'smtp_data_rejected', 'SMTP DATA failed: ' . $data->get_error_message() );
        }
        $raw = str_replace( [ "\r\n", "\r" ], "\n", $raw );
        $raw = str_replace( "\n", "\r\n", $raw );
        if ( "\r\n" !== substr( $raw, -2 ) ) {
            $raw .= "\r\n";
        }
        // Dot-stuffing (RFC 5321 §4.5.2): a line starting with "." gets another ".".
        $raw = preg_replace( '/^\./m', '..', $raw );
        if ( ! $this->transport->write( $raw . ".\r\n" ) ) {
            return new WP_Error( 'smtp_write_failed', 'Lost the connection to the SMTP server while sending.' );
        }
        $sent = $this->read_reply();
        if ( is_wp_error( $sent ) ) {
            return new WP_Error( 'smtp_message_failed', 'SMTP message failed: ' . $sent->get_error_message() );
        }
        if ( 250 !== (int) $sent['code'] ) {
            return new WP_Error( 'smtp_message_rejected', 'SMTP message rejected: ' . (int) $sent['code'] . ' ' . $sent['text'] );
        }
        return true;
    }

    public function disconnect(): void {
        if ( $this->connected ) {
            $this->command( 'QUIT', [ 221 ] );
        }
        $this->connected = false;
        $this->transport->close();
    }

    private function command( string $line, array $expect_codes ) {
        $line = str_replace( [ "\r", "\n" ], '', $line );
        if ( ! $this->transport->write( $line . "\r\n" ) ) {
            return new WP_Error( 'smtp_write_failed', 'Lost the connection to the SMTP server.' );
        }
        $reply = $this->read_reply();
        if ( is_wp_error( $reply ) ) {
            return $reply;
        }
        if ( ! in_array( (int) $reply['code'], array_map( 'intval', $expect_codes ), true ) ) {
            return new WP_Error( 'smtp_command_failed', (int) $reply['code'] . ' ' . $reply['text'] );
        }
        return $reply;
    }

    /** @return array{code:int,text:string,lines:string[]}|WP_Error */
    private function read_reply() {
        $lines = [];
        $code  = 0;
        $text  = '';
        while ( true ) {
            $line = $this->transport->read_line();
            if ( null === $line ) {
                $this->connected = false;
                return new WP_Error( 'smtp_read_failed', 'The SMTP server closed the connection or timed out.' );
            }
            $line = rtrim( $line, "\r\n" );
            if ( ! preg_match( '/^(\d{3})([ -]?)(.*)$/', $line, $m ) ) {
                $this->connected = false;
                return new WP_Error( 'smtp_bad_reply', 'Unexpected SMTP reply: ' . $line );
            }
            $code = (int) $m[1];
            $lines[] = $line;
            if ( '' !== $text ) {
                $text .= ' ';
            }
            $text .= $m[3];
            if ( '-' === $m[2] ) {
                continue;
            }
            break;
        }
        return [ 'code' => $code, 'text' => trim( $text ), 'lines' => $lines ];
    }
}
