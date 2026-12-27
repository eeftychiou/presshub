<?php
/**
 * PressHub_AI_Approval_Mail_Store — sent and received approval mailbox mail
 * kept on record (#549).
 *
 * Every approval-mailbox message (sent over SMTP or, in slice 2, received by
 * the IMAP poll) is stored with its post, round, approver, Message-ID,
 * from/to, subject and full body, and shown to editors in the approval box.
 * Runtime records, not a settings store.
 *
 * @package PressHub_AI_Editor
 * @since 2.143.33
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Approval_Mail_Store {

    const DB_VERSION        = '1.0.0';
    const DB_VERSION_OPTION = 'presshub_ai_approval_mail_db_version';

    private static bool $ensured = false;

    public static function table(): string {
        global $wpdb;
        return ( $wpdb->prefix ?? 'wp_' ) . 'presshub_approval_mail';
    }

    public static function register_hooks(): void {
        if ( ! function_exists( 'add_action' ) ) {
            return;
        }
        add_action( 'admin_init', [ __CLASS__, 'maybe_upgrade' ] );
    }

    public static function create_table(): void {
        global $wpdb;
        $table = self::table();
        $charset_collate = ( isset( $wpdb ) && method_exists( $wpdb, 'get_charset_collate' ) ) ? $wpdb->get_charset_collate() : '';
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            direction varchar(16) NOT NULL DEFAULT 'sent',
            kind varchar(32) NOT NULL DEFAULT '',
            post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            round int(10) unsigned NOT NULL DEFAULT 0,
            approver_id bigint(20) unsigned NOT NULL DEFAULT 0,
            message_id varchar(255) NOT NULL DEFAULT '',
            from_email varchar(255) NOT NULL DEFAULT '',
            to_email varchar(255) NOT NULL DEFAULT '',
            subject text NOT NULL,
            body longtext NOT NULL,
            headers longtext NOT NULL,
            status varchar(16) NOT NULL DEFAULT 'sent',
            error varchar(255) NOT NULL DEFAULT '',
            imap_status varchar(64) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY post_id (post_id),
            KEY message_id (message_id),
            KEY direction (direction)
        ) {$charset_collate};";
        if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        if ( function_exists( 'dbDelta' ) ) {
            dbDelta( $sql );
        } elseif ( isset( $wpdb ) && method_exists( $wpdb, 'query' ) ) {
            $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- static DDL for the plugin's own table.
        }
        update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
    }

    public static function maybe_upgrade(): void {
        if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
            self::create_table();
        }
    }

    /** Ensure the table exists once per request (cron sends before any admin visit). */
    private static function ensure(): void {
        if ( self::$ensured ) {
            return;
        }
        self::$ensured = true;
        self::maybe_upgrade();
    }

    /**
     * Append one mail record.
     *
     * @param array $args direction, kind, post_id, round, approver_id, message_id,
     *                    from_email, to_email, subject, body, headers, status, error, imap_status.
     * @return int|false Row id or false when the insert failed.
     */
    public static function record( array $args ) {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'insert' ) ) {
            return false;
        }
        self::ensure();
        $direction = in_array( (string) ( $args['direction'] ?? 'sent' ), [ 'sent', 'received' ], true ) ? (string) $args['direction'] : 'sent';
        $status    = in_array( (string) ( $args['status'] ?? 'sent' ), [ 'sent', 'failed', 'received' ], true ) ? (string) $args['status'] : 'sent';
        $headers   = is_array( $args['headers'] ?? null ) ? $args['headers'] : [];
        $row       = [
            'direction'   => $direction,
            'kind'        => substr( sanitize_key( (string) ( $args['kind'] ?? '' ) ), 0, 32 ),
            'post_id'     => max( 0, (int) ( $args['post_id'] ?? 0 ) ),
            'round'       => max( 0, (int) ( $args['round'] ?? 0 ) ),
            'approver_id' => max( 0, (int) ( $args['approver_id'] ?? 0 ) ),
            'message_id'  => substr( trim( str_replace( [ "\r", "\n", '<', '>' ], '', (string) ( $args['message_id'] ?? '' ) ) ), 0, 255 ),
            'from_email'  => substr( trim( str_replace( [ "\r", "\n" ], '', (string) ( $args['from_email'] ?? '' ) ) ), 0, 255 ),
            'to_email'    => substr( trim( str_replace( [ "\r", "\n" ], '', (string) ( $args['to_email'] ?? '' ) ) ), 0, 255 ),
            'subject'     => substr( trim( str_replace( [ "\r", "\n" ], ' ', (string) ( $args['subject'] ?? '' ) ) ), 0, 998 ),
            'body'        => (string) ( $args['body'] ?? '' ),
            'headers'     => (string) wp_json_encode( $headers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
            'status'      => $status,
            'error'       => substr( trim( str_replace( [ "\r", "\n" ], ' ', (string) ( $args['error'] ?? '' ) ) ), 0, 255 ),
            'imap_status' => substr( trim( str_replace( [ "\r", "\n" ], ' ', (string) ( $args['imap_status'] ?? '' ) ) ), 0, 64 ),
            'created_at'  => gmdate( 'Y-m-d H:i:s' ),
        ];
        $formats = [ '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ];
        $ok      = $wpdb->insert( self::table(), $row, $formats );
        return false === $ok ? false : (int) ( $wpdb->insert_id ?? 0 );
    }

    /** @return array<int,array> Rows for one post, newest first. */
    public static function for_post( int $post_id ): array {
        global $wpdb;
        if ( $post_id <= 0 || ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
            return [];
        }
        self::ensure();
        $table = self::table();
        $sql   = $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d ORDER BY id DESC", $post_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the plugin prefix.
        $rows  = $wpdb->get_results( $sql, ARRAY_A );
        $out   = [];
        foreach ( (array) $rows as $row ) {
            $row = (array) $row;
            foreach ( [ 'id', 'post_id', 'round', 'approver_id' ] as $k ) {
                $row[ $k ] = (int) ( $row[ $k ] ?? 0 );
            }
            $decoded = json_decode( (string) ( $row['headers'] ?? '' ), true );
            $row['headers'] = is_array( $decoded ) ? $decoded : [];
            $out[] = $row;
        }
        return $out;
    }

    private static function kind_label( string $kind ): string {
        $labels = [
            'approval' => __( 'Approval email', 'presshub-ai-editor' ),
            'resend'   => __( 'Resent approval email', 'presshub-ai-editor' ),
            'report'   => __( 'Approval round report', 'presshub-ai-editor' ),
            'notice'   => __( 'Approval reply notice', 'presshub-ai-editor' ),
            'question' => __( 'Question email', 'presshub-ai-editor' ),
            'reply'          => __( 'Approval reply', 'presshub-ai-editor' ),
            'question_reply' => __( 'Question reply', 'presshub-ai-editor' ),
            'unmatched'      => __( 'Unmatched mail', 'presshub-ai-editor' ),
            'alert'          => __( 'Approver alert', 'presshub-ai-editor' ),
        ];
        return $labels[ $kind ] ?? $kind;
    }

    /**
     * Readable record list for the approval box (editors only; caller checks
     * the capability before rendering the box).
     */
    public static function render_for_post( int $post_id ): string {
        $rows = self::for_post( $post_id );
        $html = '<div class="presshub-approval-mail-record"><h3 id="presshub-approval-mail-record">' . esc_html__( 'Approval emails on record', 'presshub-ai-editor' ) . '</h3>';
        if ( empty( $rows ) ) {
            $html .= '<p class="description">' . esc_html__( 'No approval emails recorded for this article yet.', 'presshub-ai-editor' ) . '</p></div>';
            return $html;
        }
        $html .= '<p class="description">' . esc_html__( 'Sent and received approval mailbox mail kept for the record.', 'presshub-ai-editor' ) . '</p><ul class="presshub-approval-mail-list">';
        foreach ( $rows as $row ) {
            $dir    = 'received' === ( $row['direction'] ?? '' ) ? __( 'Received', 'presshub-ai-editor' ) : __( 'Sent', 'presshub-ai-editor' );
            $status = (string) ( $row['status'] ?? 'sent' );
            $label  = self::kind_label( (string) ( $row['kind'] ?? '' ) );
            $line   = '<strong>' . esc_html( $dir . ' · ' . $label ) . '</strong>';
            if ( (int) ( $row['round'] ?? 0 ) > 0 ) {
                $line .= ' · ' . esc_html( sprintf( /* translators: %d: round */ __( 'round %d', 'presshub-ai-editor' ), (int) $row['round'] ) );
            }
            $line .= ' · ' . esc_html( (string) ( $row['created_at'] ?? '' ) );
            if ( 'failed' === $status ) {
                $line .= ' · <span class="presshub-approval-error">' . esc_html( sprintf( /* translators: %s: error */ __( 'failed: %s', 'presshub-ai-editor' ), (string) ( $row['error'] ?? '' ) ) ) . '</span>';
            } elseif ( '' !== (string) ( $row['error'] ?? '' ) ) {
                $line .= ' · <span class="presshub-approval-error">' . esc_html( sprintf( /* translators: %s: rejection reason */ __( 'rejected: %s', 'presshub-ai-editor' ), (string) $row['error'] ) ) . '</span>';
            }
            $line .= '<br />' . esc_html__( 'From:', 'presshub-ai-editor' ) . ' ' . esc_html( (string) ( $row['from_email'] ?? '' ) );
            $line .= ' · ' . esc_html__( 'To:', 'presshub-ai-editor' ) . ' ' . esc_html( (string) ( $row['to_email'] ?? '' ) );
            $line .= '<br />' . esc_html__( 'Subject:', 'presshub-ai-editor' ) . ' ' . esc_html( (string) ( $row['subject'] ?? '' ) );
            if ( '' !== (string) ( $row['message_id'] ?? '' ) ) {
                $line .= '<br />' . esc_html__( 'Message-ID:', 'presshub-ai-editor' ) . ' <code>' . esc_html( (string) $row['message_id'] ) . '</code>';
            }
            if ( '' !== (string) ( $row['imap_status'] ?? '' ) ) {
                $line .= '<br />' . esc_html__( 'Sent folder:', 'presshub-ai-editor' ) . ' ' . esc_html( (string) $row['imap_status'] );
            }
            $line .= '<details><summary>' . esc_html__( 'Show message', 'presshub-ai-editor' ) . '</summary><pre class="presshub-approval-mail-body">' . esc_html( (string) ( $row['body'] ?? '' ) ) . '</pre></details>';
            $html .= '<li>' . $line . '</li>';
        }
        $html .= '</ul></div>';
        return $html;
    }
}
