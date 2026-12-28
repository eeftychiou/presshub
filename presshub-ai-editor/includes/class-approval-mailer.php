<?php
/**
 * PressHub_AI_Approval_Mailer — sends approval-domain mail over SMTP as the
 * approval mailbox account and keeps sent mail on record (#549).
 *
 * From and envelope sender are the approval mailbox address (username when it
 * is an email), authenticated with the approval mailbox password. There is no
 * fallback to PHP mail(): when SMTP is missing or fails, send() returns a
 * WP_Error with the server message, logs ERROR and stores a failed record.
 *
 * @package PressHub_AI_Editor
 * @since 2.143.33
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Approval_Mailer {

    public static function config(): array {
        $s = 'PressHub_AI_Settings_Storage';
        $username = class_exists( $s ) ? (string) $s::get_approval_mailbox_username() : '';
        $address  = class_exists( 'PressHub_AI_Approval_Mailbox' ) ? (string) PressHub_AI_Approval_Mailbox::reply_address() : '';
        return [
            'host'          => class_exists( $s ) ? (string) $s::get_approval_mailbox_smtp_host() : '',
            'port'          => class_exists( $s ) ? (int) $s::get_approval_mailbox_smtp_port() : 587,
            'encryption'    => class_exists( $s ) ? (string) $s::get_approval_mailbox_smtp_encryption() : 'tls',
            'username'      => $username,
            'password'      => class_exists( $s ) ? (string) $s::get_approval_mailbox_password() : '',
            'address'       => $address,
            'verify_ssl'    => class_exists( $s ) ? (bool) $s::get_approval_mailbox_verify_ssl() : true,
            'timeout'       => class_exists( $s ) ? (int) $s::get_approval_mailbox_timeout() : 30,
            'sent_folder'   => class_exists( $s ) ? (string) $s::get_approval_mailbox_sent_folder() : 'Sent',
            'imap_host'     => class_exists( $s ) ? (string) $s::get_approval_mailbox_host() : '',
            'imap_port'     => class_exists( $s ) ? (int) $s::get_approval_mailbox_port() : 993,
            'imap_encryption' => class_exists( $s ) ? (string) $s::get_approval_mailbox_encryption() : 'ssl',
        ];
    }

    public static function is_configured(): bool {
        $c = self::config();
        return '' !== trim( $c['host'] ) && '' !== trim( $c['password'] ) && '' !== trim( $c['address'] );
    }

    public static function setup_problem(): string {
        if ( self::is_configured() ) {
            return '';
        }
        return __( 'Approval emails cannot be sent: the outgoing approval mailbox (SMTP server, mailbox email address or password) is missing. Fill in the approval mailbox login in Settings → Connections.', 'presshub-ai-editor' );
    }

    private static function message_host(): string {
        $host = 'localhost';
        if ( function_exists( 'home_url' ) ) {
            $h = (string) home_url();
            if ( function_exists( 'wp_parse_url' ) ) {
                $host = (string) wp_parse_url( $h, PHP_URL_HOST );
            } else {
                $host = (string) parse_url( $h, PHP_URL_HOST );
            }
        }
        return '' !== $host ? $host : 'localhost';
    }

    public static function generate_message_id( string $kind, int $post_id = 0 ): string {
        try {
            $rand = bin2hex( random_bytes( 8 ) );
        } catch ( \Throwable $t ) {
            $rand = substr( md5( uniqid( '', true ) ), 0, 16 );
        }
        $kind = sanitize_key( $kind ) ?: 'mail';
        return 'presshub-' . $kind . '-' . max( 0, $post_id ) . '-' . $rand . '@' . self::message_host();
    }

    private static function encode_header_value( string $value ): string {
        $value = trim( str_replace( [ "\r", "\n" ], ' ', $value ) );
        if ( preg_match( '/[\x80-\xff]/', $value ) ) {
            if ( function_exists( 'mb_encode_mimeheader' ) ) {
                return mb_encode_mimeheader( $value, 'UTF-8', 'B', "\r\n" );
            }
            return '=?UTF-8?B?' . base64_encode( $value ) . '?=';
        }
        return $value;
    }

    /**
     * Build an RFC 5322 message.
     *
     * @return array{raw:string,message_id:string,reply_to:string}
     */
    private static function build_mime( array $args, array $config, string $message_id ): array {
        $to = trim( str_replace( [ "\r", "\n" ], '', (string) ( $args['to'] ?? '' ) ) );
        $subject_raw = trim( str_replace( [ "\r", "\n" ], ' ', (string) ( $args['subject'] ?? '' ) ) );
        $content_type = in_array( (string) ( $args['content_type'] ?? 'text/html' ), [ 'text/html', 'text/plain' ], true ) ? (string) $args['content_type'] : 'text/html';
        $body = (string) ( $args['body'] ?? '' );
        $site = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '';
        if ( '' === $site ) {
            $site = (string) get_option( 'blogname', '' );
        }
        $from_name = self::encode_header_value( '' !== $site ? $site : 'PressHub' );
        $headers = [
            'Date: ' . gmdate( 'D, d M Y H:i:s +0000' ),
            'From: ' . $from_name . ' <' . $config['address'] . '>',
            'To: ' . $to,
            'Subject: ' . self::encode_header_value( $subject_raw ),
            'Message-ID: <' . $message_id . '>',
        ];
        $reply_to = '';
        if ( ! empty( $args['reply_to'] ) ) {
            $reply_to = trim( str_replace( [ "\r", "\n" ], '', (string) $args['reply_to'] ) );
            $headers[] = 'Reply-To: ' . $reply_to;
        }
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Content-Type: ' . $content_type . '; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: base64';
        $raw = implode( "\r\n", $headers ) . "\r\n\r\n" . rtrim( chunk_split( base64_encode( $body ), 76, "\r\n" ) ) . "\r\n";
        return [ 'raw' => $raw, 'message_id' => $message_id, 'reply_to' => $reply_to ];
    }

    private static function make_client( array $config ) {
        $transport = apply_filters( 'presshub_ai_smtp_transport', null, $config );
        return new PressHub_AI_Smtp_Client( is_object( $transport ) ? $transport : null );
    }

    private static function log( string $level, string $message, array $context = [] ): void {
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            if ( 'error' === $level ) {
                PressHub_AI_Logger::error( $message, $context );
            } elseif ( 'warning' === $level ) {
                PressHub_AI_Logger::warning( $message, $context );
            } else {
                PressHub_AI_Logger::info( $message, $context );
            }
        }
    }

    /**
     * Test the saved outgoing SMTP login (connect + authenticate + quit).
     *
     * @return array{success:bool,message:string}
     */
    public static function test_connection(): array {
        $config = self::config();
        if ( ! self::is_configured() ) {
            return [ 'success' => false, 'message' => self::setup_problem() ];
        }
        $client = self::make_client( $config );
        $res    = $client->connect( $config['host'], $config['port'], $config['encryption'], $config['timeout'], $config['verify_ssl'] );
        if ( is_wp_error( $res ) ) {
            return [ 'success' => false, 'message' => sprintf(
                /* translators: %s: error message */
                __( 'Outgoing SMTP check failed: %s', 'presshub-ai-editor' ),
                $res->get_error_message()
            ) ];
        }
        $res = $client->login( $config['username'], $config['password'] );
        $client->disconnect();
        if ( is_wp_error( $res ) ) {
            return [ 'success' => false, 'message' => sprintf(
                /* translators: %s: error message */
                __( 'Outgoing SMTP check failed: %s', 'presshub-ai-editor' ),
                $res->get_error_message()
            ) ];
        }
        return [
            'success' => true,
            'message' => sprintf(
                /* translators: 1: SMTP host, 2: port, 3: mailbox address */
                __( 'Connected to SMTP server %1$s:%2$d and signed in as %3$s.', 'presshub-ai-editor' ),
                $config['host'],
                $config['port'],
                $config['address']
            ),
        ];
    }

    /**
     * Send one message over SMTP and keep a record of it.
     *
     * @param array $args to, subject, body, content_type, reply_to, message_id,
     *                    post_id, round, approver_id, kind, headers.
     * @return true|WP_Error
     */
    public static function send( array $args ) {
        $config = self::config();
        $kind   = sanitize_key( (string) ( $args['kind'] ?? 'approval' ) ) ?: 'approval';
        $to     = trim( (string) ( $args['to'] ?? '' ) );
        $message_id_arg = trim( (string) ( $args['message_id'] ?? '' ), " \t<>" );
        $post_id = max( 0, (int) ( $args['post_id'] ?? 0 ) );
        $round   = max( 0, (int) ( $args['round'] ?? 0 ) );
        $approver_id = max( 0, (int) ( $args['approver_id'] ?? 0 ) );
        if ( ! self::is_configured() ) {
            $err = self::setup_problem();
            self::log( 'error', 'Approval mailbox SMTP send failed: the outgoing approval mailbox is not configured.', [ 'kind' => $kind, 'post_id' => $post_id, 'round' => $round, 'error' => $err ] );
            if ( class_exists( 'PressHub_AI_Approval_Mail_Store' ) ) {
                PressHub_AI_Approval_Mail_Store::record( [
                    'direction' => 'sent', 'kind' => $kind, 'post_id' => $post_id, 'round' => $round,
                    'approver_id' => $approver_id, 'message_id' => $message_id_arg, 'from_email' => (string) $config['address'],
                    'to_email' => $to, 'subject' => (string) ( $args['subject'] ?? '' ), 'body' => (string) ( $args['body'] ?? '' ),
                    'headers' => (array) ( $args['headers'] ?? [] ), 'status' => 'failed', 'error' => $err,
                ] );
            }
            return new WP_Error( 'approval_mailbox_not_configured', $err );
        }
        $message_id = '' !== $message_id_arg ? $message_id_arg : self::generate_message_id( $kind, $post_id );
        $built      = self::build_mime( $args, $config, $message_id );
        $client     = self::make_client( $config );
        $error      = '';
        $res        = $client->connect( $config['host'], $config['port'], $config['encryption'], $config['timeout'], $config['verify_ssl'] );
        if ( is_wp_error( $res ) ) {
            $error = $res->get_error_message();
        } else {
            $res = $client->login( $config['username'], $config['password'] );
            if ( is_wp_error( $res ) ) {
                $error = $res->get_error_message();
            } else {
                $res = $client->send_message( $config['address'], [ $to ], $built['raw'] );
                if ( is_wp_error( $res ) ) {
                    $error = $res->get_error_message();
                }
            }
            $client->disconnect();
        }
        if ( '' !== $error ) {
            self::log( 'error', 'Approval mailbox SMTP send failed.', [ 'kind' => $kind, 'post_id' => $post_id, 'round' => $round, 'to' => $to, 'error' => $error ] );
            if ( class_exists( 'PressHub_AI_Approval_Mail_Store' ) ) {
                PressHub_AI_Approval_Mail_Store::record( [
                    'direction' => 'sent', 'kind' => $kind, 'post_id' => $post_id, 'round' => $round,
                    'approver_id' => $approver_id, 'message_id' => $message_id, 'from_email' => (string) $config['address'],
                    'to_email' => $to, 'subject' => (string) ( $args['subject'] ?? '' ), 'body' => (string) ( $args['body'] ?? '' ),
                    'headers' => array_merge( (array) ( $args['headers'] ?? [] ), [ 'Reply-To' => $built['reply_to'] ] ),
                    'status' => 'failed', 'error' => $error,
                ] );
            }
            return new WP_Error( 'approval_mail_smtp_failed', $error );
        }
        $imap_status = self::archive_to_sent_folder( $built['raw'], $config );
        if ( class_exists( 'PressHub_AI_Approval_Mail_Store' ) ) {
            PressHub_AI_Approval_Mail_Store::record( [
                'direction' => 'sent', 'kind' => $kind, 'post_id' => $post_id, 'round' => $round,
                'approver_id' => $approver_id, 'message_id' => $message_id, 'from_email' => (string) $config['address'],
                'to_email' => $to, 'subject' => (string) ( $args['subject'] ?? '' ), 'body' => (string) ( $args['body'] ?? '' ),
                'headers' => array_merge( (array) ( $args['headers'] ?? [] ), [ 'Reply-To' => $built['reply_to'] ] ),
                'status' => 'sent', 'imap_status' => $imap_status,
            ] );
        }
        self::log( 'info', 'Approval mailbox SMTP send succeeded.', [ 'kind' => $kind, 'post_id' => $post_id, 'round' => $round, 'to' => $to, 'message_id' => $message_id, 'imap_status' => $imap_status ] );
        return true;
    }

    /** Best-effort IMAP APPEND to the mailbox Sent folder; the store is the fallback record. */
    private static function archive_to_sent_folder( string $raw, array $config ): string {
        if ( '' === trim( (string) $config['imap_host'] ) || '' === trim( (string) $config['password'] ) ) {
            return '';
        }
        $client = apply_filters( 'presshub_ai_approval_imap_client', null, $config );
        if ( ! is_object( $client ) ) {
            $client = new PressHub_AI_Imap_Client();
        }
        $res = $client->connect( $config['imap_host'], $config['imap_port'], $config['imap_encryption'], $config['timeout'], $config['verify_ssl'] );
        if ( is_wp_error( $res ) ) {
            self::log( 'warning', 'Approval mailbox Sent-folder archive failed: IMAP connect failed.', [ 'error' => $res->get_error_message() ] );
            return 'failed: connect';
        }
        $res = $client->login( $config['username'], $config['password'] );
        if ( is_wp_error( $res ) ) {
            $client->disconnect();
            self::log( 'warning', 'Approval mailbox Sent-folder archive failed: IMAP login failed.', [ 'error' => $res->get_error_message() ] );
            return 'failed: login';
        }
        $wanted = trim( (string) $config['sent_folder'] ) ?: 'Sent';
        $folder = $wanted;
        $folders = method_exists( $client, 'list_folders' ) ? $client->list_folders() : [];
        $prefix = method_exists( $client, 'get_personal_namespace_prefix' ) ? (string) $client->get_personal_namespace_prefix() : '';
        $delim  = method_exists( $client, 'get_delimiter' ) ? (string) $client->get_delimiter() : '';
        $full   = '' !== $prefix && 0 !== strpos( $wanted, $prefix ) ? $prefix . $wanted : $wanted;
        if ( is_array( $folders ) ) {
            $candidates = array_values( array_unique( array_filter( [ $wanted, $full ] ) ) );
            $found = '';
            foreach ( $folders as $existing ) {
                $existing = (string) $existing;
                foreach ( $candidates as $candidate ) {
                    if ( 0 === strcasecmp( $existing, $candidate ) ) {
                        $found = $existing;
                        break 2;
                    }
                    $suffix = $delim . $candidate;
                    if ( '' !== $delim && 0 !== strpos( $candidate, $delim ) && strlen( $existing ) > strlen( $suffix ) && 0 === strcasecmp( substr( $existing, -strlen( $suffix ) ), $suffix ) ) {
                        $found = $existing;
                        break 2;
                    }
                }
            }
            if ( '' !== $found ) {
                $folder = $found;
            } elseif ( method_exists( $client, 'create_folder' ) ) {
                $created = $client->create_folder( $full );
                if ( ! is_wp_error( $created ) ) {
                    $folder = $full;
                } elseif ( false !== stripos( $created->get_error_message(), 'ALREADYEXISTS' ) || false !== stripos( $created->get_error_message(), 'already exists' ) ) {
                    $folder = $full;
                } else {
                    self::log( 'warning', 'Approval mailbox Sent-folder archive failed: could not create folder.', [ 'folder' => $full, 'error' => $created->get_error_message() ] );
                }
            }
        } else {
            $folder = $full;
        }
        if ( ! method_exists( $client, 'append' ) ) {
            $client->disconnect();
            return 'failed: append unsupported';
        }
        $res = $client->append( $folder, $raw, [ '\\Seen' ] );
        $client->disconnect();
        if ( is_wp_error( $res ) ) {
            self::log( 'warning', 'Approval mailbox Sent-folder archive failed: IMAP APPEND failed.', [ 'folder' => $folder, 'error' => $res->get_error_message() ] );
            return 'failed: append';
        }
        return 'archived:' . $folder;
    }
}
