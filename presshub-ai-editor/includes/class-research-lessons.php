<?php
/**
 * #536 slice 4: local editorial lessons store and editor acceptance.
 *
 * Only editor actions in the Research approval flow create pending feedback
 * (approver comments, corrected versions, conflicts, approved departures), or
 * an editor writes a lesson directly. Pending, dismissed and retired rows are
 * never sent to any prompt. An editor accepts/edits/retires/restores accepted
 * lessons on PressHub → Research lessons; the Orchestrator view reads only
 * accepted lessons, newest updated first, whole lessons until the count and
 * character budgets, and any accepted lesson left out is recorded as a
 * Knowledge_Cuts cut and shown as "Not sent (over limit)".
 *
 * @package PressHub_AI_Editor
 * @since 2.143.30 (#536 slice 4)
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Research_Lessons {

    const DB_VERSION        = '1.0.0';
    const DB_VERSION_OPTION = 'presshub_ai_research_lessons_db_version';

    const PAGE_SLUG = 'presshub-ai-research-lessons';
    const ACTION    = 'presshub_ai_research_lessons_action';
    const NONCE     = 'presshub_ai_research_lessons_nonce';

    const STATUSES     = [ 'pending', 'accepted', 'retired', 'dismissed' ];
    const SOURCE_TYPES = [ 'comment', 'corrected', 'conflict', 'approval_departure', 'manual' ];

    const DOCUMENT_PREFIX       = 'lesson:';
    const LESSON_MAX            = 240;
    const FEEDBACK_MAX          = 500;
    const APPROVAL_SUMMARY_MAX  = 2000;
    const PENDING_MAX           = 50;
    const PENDING_MAX_AGE_DAYS  = 60;
    const DISMISSED_MAX_AGE_DAYS = 30;

    /** Dashboard link to the lessons screen. */
    public static function url( array $args = [] ): string {
        if ( class_exists( 'PressHub_Admin_Menu' ) ) {
            return PressHub_Admin_Menu::url( self::PAGE_SLUG, $args );
        }
        $url = admin_url( 'admin.php?page=' . rawurlencode( self::PAGE_SLUG ) );
        if ( $args && function_exists( 'add_query_arg' ) ) {
            $url = add_query_arg( $args, $url );
        }
        return $url;
    }

    public static function table(): string {
        global $wpdb;
        $prefix = isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->prefix ) ? (string) $wpdb->prefix : 'wp_';
        return $prefix . 'presshub_research_lessons';
    }

    /** Hindsight document id for one lesson: lesson:<id>. */
    public static function document_id( int $id ): string {
        return self::DOCUMENT_PREFIX . max( 0, $id );
    }

    public static function is_lesson_document( string $document_id ): bool {
        return 1 === preg_match( '/^lesson:\d+$/', $document_id );
    }

    public static function lesson_id_from_document( string $document_id ): int {
        return 1 === preg_match( '/^lesson:(\d+)$/', $document_id, $m ) ? (int) $m[1] : 0;
    }

    /**
     * An accepted lesson as a Hindsight document (slice 5), null when the local
     * row is missing or not accepted. Pending, dismissed and retired rows are
     * never mirrored; the raw source feedback is not copied into Hindsight.
     *
     * @return array{document_id: string, content: string, timestamp: string, context: string, metadata: array}|null
     */
    public static function document( int $id ): ?array {
        self::maybe_upgrade();
        $row = self::get_lesson( $id );
        if ( ! $row || 'accepted' !== $row['status'] || '' === trim( $row['lesson_text'] ) ) {
            return null;
        }
        $content = "Μάθημα σύνταξης του PressHub (οδηγία σύνταξης προς το Research Orchestrator, όχι πηγή ειδήσεων):\n" . $row['lesson_text'];
        if ( '' !== $row['principle_label'] ) {
            $content .= "\nΑρχή: " . $row['principle_label'];
        }
        $content .= "\nΠροέλευση: " . self::source_type_label( $row['source_type'] );
        $when = strtotime( ( '' !== $row['updated_at'] ? $row['updated_at'] : $row['created_at'] ) . ' UTC' );
        return [
            'document_id' => self::document_id( $id ),
            'content'     => $content,
            'timestamp'   => gmdate( 'Y-m-d\TH:i:s\Z', false === $when ? time() : $when ),
            'context'     => 'PressHub editor research lesson: editorial guidance, never a news source',
            'metadata'    => [
                'source'          => 'research_lesson',
                'lesson_id'       => $id,
                'status'          => 'accepted',
                'source_type'     => $row['source_type'],
                'principle_label' => $row['principle_label'],
                'updated_at'      => $row['updated_at'],
            ],
        ];
    }

    private static function mirror_enabled(): bool {
        return class_exists( 'PressHub_AI_Memory_Bridge' ) && PressHub_AI_Memory_Bridge::enabled();
    }

    /** Optional background mirror: accepted/edited/restored lessons are queued as one document each. */
    private static function mirror_retain( int $id ): void {
        if ( $id > 0 && self::mirror_enabled() && method_exists( 'PressHub_AI_Memory_Bridge', 'queue_lesson_retain' ) ) {
            PressHub_AI_Memory_Bridge::queue_lesson_retain( $id );
        }
    }

    /** Retiring invalidates/deletes the lesson's Hindsight document; never queued when Hindsight is off. */
    private static function mirror_forget( int $id ): void {
        if ( $id > 0 && self::mirror_enabled() && method_exists( 'PressHub_AI_Memory_Bridge', 'queue_forget' ) ) {
            PressHub_AI_Memory_Bridge::queue_forget( [ self::document_id( $id ) ] );
        }
    }

    public static function create_table(): void {
        global $wpdb;
        $table = self::table();
        $charset_collate = ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_charset_collate' ) ) ? $wpdb->get_charset_collate() : '';
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            status varchar(20) NOT NULL DEFAULT 'pending',
            lesson_text text NOT NULL,
            source_type varchar(32) NOT NULL DEFAULT 'manual',
            source_summary text NOT NULL,
            source_ref varchar(191) NOT NULL DEFAULT '',
            principle_label varchar(255) NOT NULL DEFAULT '',
            post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            round int(10) unsigned NOT NULL DEFAULT 0,
            actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
            actor_name varchar(191) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            accepted_by bigint(20) unsigned NOT NULL DEFAULT 0,
            accepted_at varchar(19) NOT NULL DEFAULT '',
            edited_by bigint(20) unsigned NOT NULL DEFAULT 0,
            edited_at varchar(19) NOT NULL DEFAULT '',
            retired_by bigint(20) unsigned NOT NULL DEFAULT 0,
            retired_at varchar(19) NOT NULL DEFAULT '',
            dismissed_by bigint(20) unsigned NOT NULL DEFAULT 0,
            dismissed_at varchar(19) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY status (status),
            KEY updated_at (updated_at),
            KEY post_id (post_id)
        ) {$charset_collate};";
        if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        if ( function_exists( 'dbDelta' ) ) {
            dbDelta( $sql );
        } elseif ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) ) {
            $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- static DDL for the plugin's own table.
        }
        update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
    }

    public static function maybe_upgrade(): void {
        if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
            self::create_table();
        }
    }

    public static function register_hooks(): void {
        if ( ! function_exists( 'add_action' ) ) {
            return;
        }
        add_action( 'admin_init', [ __CLASS__, 'maybe_upgrade' ] );
        add_action( 'admin_menu', [ __CLASS__, 'add_admin_menu' ] );
        add_action( 'admin_post_' . self::ACTION, [ __CLASS__, 'handle_action' ] );
    }

    public static function add_admin_menu(): void {
        if ( ! function_exists( 'add_submenu_page' ) ) {
            return;
        }
        $parent = class_exists( 'PressHub_Admin_Menu' ) ? PressHub_Admin_Menu::PARENT : 'presshub-ai-briefing-hub';
        add_submenu_page(
            $parent,
            class_exists( 'PressHub_Admin_Menu' ) ? PressHub_Admin_Menu::page_title( __( 'Research lessons', 'presshub-ai-editor' ) ) : __( 'PressHub — Research lessons', 'presshub-ai-editor' ),
            __( 'Research lessons', 'presshub-ai-editor' ),
            PressHub_Capabilities::briefing(),
            self::PAGE_SLUG,
            [ __CLASS__, 'render_page' ]
        );
    }

    private static function stamp( ?int $now = null ): string {
        return gmdate( 'Y-m-d H:i:s', null === $now ? time() : $now );
    }

    private static function len( string $text ): int {
        return function_exists( 'mb_strlen' ) ? (int) mb_strlen( $text, 'UTF-8' ) : strlen( $text );
    }

    /** Plain, single-line text; HTML/newlines stripped and clipped. */
    public static function clean_text( $value, int $max ): string {
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        $text = function_exists( 'wp_unslash' ) ? wp_unslash( (string) $value ) : (string) $value;
        $text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text );
        $text = preg_replace( '/\s+/u', ' ', $text );
        $text = trim( (string) $text );
        if ( self::len( $text ) > $max ) {
            $text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max, 'UTF-8' ) : substr( $text, 0, $max );
        }
        return (string) $text;
    }

    public static function actor_name( int $user_id ): string {
        if ( $user_id <= 0 ) {
            return '';
        }
        $user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : null;
        if ( $user ) {
            $name = trim( (string) ( $user->display_name ?? '' ) );
            if ( '' === $name ) {
                $name = trim( (string) ( $user->user_login ?? '' ) );
            }
            if ( '' !== $name ) {
                return $name;
            }
        }
        return '#' . $user_id;
    }

    private static function normalize( $row ): array {
        $row = is_object( $row ) ? (array) $row : (is_array( $row ) ? $row : [] );
        foreach ( [ 'id', 'post_id', 'round', 'actor_id', 'accepted_by', 'edited_by', 'retired_by', 'dismissed_by' ] as $int_key ) {
            $row[ $int_key ] = max( 0, (int) ( $row[ $int_key ] ?? 0 ) );
        }
        foreach ( [ 'status', 'lesson_text', 'source_type', 'source_summary', 'source_ref', 'principle_label', 'actor_name', 'created_at', 'updated_at', 'accepted_at', 'edited_at', 'retired_at', 'dismissed_at' ] as $str_key ) {
            $row[ $str_key ] = (string) ( $row[ $str_key ] ?? '' );
        }
        return $row;
    }

    public static function get_lesson( int $id ): ?array {
        global $wpdb;
        if ( $id <= 0 ) {
            return null;
        }
        $table = self::table();
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the plugin prefix.
        return $row ? self::normalize( $row ) : null;
    }

    /** All lessons of one status (or all when status is empty), newest-updated first. */
    public static function get_by_status( string $status = '', int $limit = 0 ): array {
        global $wpdb;
        $table = self::table();
        if ( '' !== $status ) {
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s", $status ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the plugin prefix.
        } else {
            $rows = $wpdb->get_results( "SELECT * FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the plugin prefix.
        }
        $out = [];
        foreach ( (array) $rows as $row ) {
            $out[] = self::normalize( $row );
        }
        usort( $out, static function ( $a, $b ) {
            $cmp = strcmp( (string) $b['updated_at'], (string) $a['updated_at'] );
            if ( 0 !== $cmp ) {
                return $cmp;
            }
            return $b['id'] <=> $a['id'];
        } );
        if ( $limit > 0 ) {
            $out = array_slice( $out, 0, $limit );
        }
        return $out;
    }

    private static function audit( string $event, int $id, array $details = [] ): void {
        if ( ! class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            return;
        }
        PressHub_AI_Audit_Logger::log( $event, 'research_lesson', (string) $id, $details );
    }

    /**
     * Insert one pending feedback row. Source text is clipped plain text; lesson
     * text stays empty until an editor accepts or writes it.
     *
     * @return int|WP_Error Lesson row id or error.
     */
    public static function capture( array $args ) {
        global $wpdb;
        self::maybe_upgrade();
        $source_type = sanitize_key( (string) ( $args['source_type'] ?? '' ) );
        if ( ! in_array( $source_type, self::SOURCE_TYPES, true ) || 'manual' === $source_type ) {
            return new WP_Error( 'research_lesson_invalid_source', __( 'Unknown lesson feedback source.', 'presshub-ai-editor' ) );
        }
        $summary_max = 'approval_departure' === $source_type ? self::APPROVAL_SUMMARY_MAX : self::FEEDBACK_MAX;
        $summary     = self::clean_text( $args['source_summary'] ?? '', $summary_max );
        if ( '' === $summary && 'corrected' !== $source_type ) {
            return new WP_Error( 'research_lesson_empty_feedback', __( 'The lesson feedback is empty.', 'presshub-ai-editor' ) );
        }
        $post_id    = max( 0, (int) ( $args['post_id'] ?? 0 ) );
        $round      = max( 0, (int) ( $args['round'] ?? 0 ) );
        $actor_id   = max( 0, (int) ( $args['actor_id'] ?? 0 ) );
        $actor_name = self::clean_text( $args['actor_name'] ?? '', 180 );
        if ( '' === $actor_name && $actor_id > 0 ) {
            $actor_name = self::actor_name( $actor_id );
        }
        $now = self::stamp();
        $row = [
            'status'          => 'pending',
            'lesson_text'     => self::clean_text( $args['lesson_text'] ?? '', self::LESSON_MAX ),
            'source_type'     => $source_type,
            'source_summary'  => $summary,
            'source_ref'      => substr( (string) ( $args['source_ref'] ?? '' ), 0, 191 ),
            'principle_label' => substr( self::clean_text( $args['principle_label'] ?? '', 255 ), 0, 255 ),
            'post_id'         => $post_id,
            'round'           => $round,
            'actor_id'        => $actor_id,
            'actor_name'      => $actor_name,
            'created_at'      => $now,
            'updated_at'      => $now,
            'accepted_by'     => 0,
            'accepted_at'     => '',
            'edited_by'       => 0,
            'edited_at'       => '',
            'retired_by'      => 0,
            'retired_at'      => '',
            'dismissed_by'    => 0,
            'dismissed_at'    => '',
        ];
        $ok = $wpdb->insert( self::table(), $row );
        if ( false === $ok ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::error( 'Research lesson feedback insert failed', [ 'source_type' => $source_type, 'post_id' => $post_id ] );
            }
            return new WP_Error( 'research_lesson_insert_failed', __( 'The pending feedback could not be saved.', 'presshub-ai-editor' ) );
        }
        $id = (int) $wpdb->insert_id;
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::info( 'Research lesson feedback captured.', [ 'id' => $id, 'source_type' => $source_type, 'post_id' => $post_id, 'round' => $round ] );
        }
        self::audit( 'research_lesson_captured', $id, [ 'source_type' => $source_type, 'post_id' => $post_id, 'round' => $round ] );
        return $id;
    }

    public static function capture_comment( int $post_id, int $user_id, int $round, string $comment_id, string $text ) {
        return self::capture( [
            'source_type'    => 'comment',
            'source_summary' => $text,
            'source_ref'     => $comment_id,
            'post_id'        => $post_id,
            'round'          => $round,
            'actor_id'       => $user_id,
        ] );
    }

    public static function capture_corrected( int $post_id, int $user_id, int $round, int $version_id, string $version_hash = '' ) {
        $summary = sprintf(
            /* translators: %d: approval round */
            __( 'Corrected version submitted at round %d', 'presshub-ai-editor' ),
            max( 1, $round )
        );
        return self::capture( [
            'source_type'    => 'corrected',
            'source_summary' => $summary,
            'source_ref'     => $version_id > 0 ? (string) $version_id : $version_hash,
            'post_id'        => $post_id,
            'round'          => $round,
            'actor_id'       => $user_id,
        ] );
    }

    public static function capture_conflict( int $post_id, int $user_id, int $round, string $note ) {
        return self::capture( [
            'source_type'    => 'conflict',
            'source_summary' => $note,
            'source_ref'     => 'round:' . max( 0, $round ),
            'post_id'        => $post_id,
            'round'          => $round,
            'actor_id'       => $user_id,
        ] );
    }

    /**
     * Capture approved principle departures once per post/round, listing the
     * approving approvers and the departure labels/notes. A plain approval
     * without departures creates no pending feedback.
     *
     * @return int Lesson id, or 0 when there is nothing to capture/already captured.
     */
    public static function capture_approved_departures( int $post_id, int $round, array $approver_ids, string $version_hash = '' ): int {
        if ( $post_id <= 0 || ! class_exists( 'PressHub_AI_Research_Principles' ) ) {
            return 0;
        }
        $principles = PressHub_AI_Research_Principles::for_approvers( $post_id );
        $departures = is_array( $principles['departures'] ?? null ) ? $principles['departures'] : [];
        if ( empty( $departures ) ) {
            return 0;
        }
        foreach ( self::get_by_status( '' ) as $existing ) {
            if ( 'approval_departure' === $existing['source_type'] && (int) $existing['post_id'] === $post_id && (int) $existing['round'] === max( 0, $round ) ) {
                return 0;
            }
        }
        $ids   = array_values( array_unique( array_filter( array_map( 'intval', $approver_ids ), static function ( $id ) { return $id > 0; } ) ) );
        $names = [];
        foreach ( $ids as $aid ) {
            $name = self::actor_name( $aid );
            if ( '' !== $name ) {
                $names[] = $name;
            }
        }
        $names_text = $names ? implode( ', ', $names ) : __( 'Approvers', 'presshub-ai-editor' );
        $parts      = [];
        $labels     = [];
        foreach ( $departures as $departure ) {
            if ( ! is_array( $departure ) ) {
                continue;
            }
            $label = trim( (string) ( $departure['principle'] ?? '' ) );
            $note  = trim( (string) ( $departure['note'] ?? '' ) );
            if ( '' === $label && '' === $note ) {
                continue;
            }
            $labels[] = $label;
            $parts[]  = $label . ': ' . $note;
        }
        if ( empty( $parts ) ) {
            return 0;
        }
        $summary = sprintf(
            /* translators: 1: approver display names, 2: departure labels and notes */
            __( 'Approved with departures by %1$s. %2$s', 'presshub-ai-editor' ),
            $names_text,
            implode( '; ', $parts )
        );
        $result = self::capture( [
            'source_type'     => 'approval_departure',
            'source_summary'  => $summary,
            'source_ref'      => $version_hash,
            'principle_label' => implode( ', ', $labels ),
            'post_id'         => $post_id,
            'round'           => $round,
            'actor_id'        => $ids ? $ids[0] : 0,
            'actor_name'      => $names_text,
        ] );
        return is_int( $result ) ? $result : 0;
    }

    /** Write a manual lesson directly as accepted and audited. */
    public static function add_manual_lesson( string $text, int $user_id ) {
        global $wpdb;
        self::maybe_upgrade();
        $lesson = self::clean_text( $text, self::LESSON_MAX );
        if ( '' === $lesson ) {
            return new WP_Error( 'research_lesson_empty', __( 'Write the lesson text first.', 'presshub-ai-editor' ) );
        }
        $now  = self::stamp();
        $name = self::actor_name( $user_id );
        $row  = [
            'status'          => 'accepted',
            'lesson_text'     => $lesson,
            'source_type'     => 'manual',
            'source_summary'  => __( 'Written directly by an editor.', 'presshub-ai-editor' ),
            'source_ref'      => '',
            'principle_label' => '',
            'post_id'         => 0,
            'round'           => 0,
            'actor_id'        => max( 0, $user_id ),
            'actor_name'      => $name,
            'created_at'      => $now,
            'updated_at'      => $now,
            'accepted_by'     => max( 0, $user_id ),
            'accepted_at'     => $now,
            'edited_by'       => max( 0, $user_id ),
            'edited_at'       => $now,
            'retired_by'      => 0,
            'retired_at'      => '',
            'dismissed_by'    => 0,
            'dismissed_at'    => '',
        ];
        $ok = $wpdb->insert( self::table(), $row );
        if ( false === $ok ) {
            return new WP_Error( 'research_lesson_insert_failed', __( 'The lesson could not be saved.', 'presshub-ai-editor' ) );
        }
        $id = (int) $wpdb->insert_id;
        self::audit( 'research_lesson_created', $id, [ 'status' => 'accepted', 'source_type' => 'manual' ] );
        self::mirror_retain( $id );
        return $id;
    }

    private static function update_row( int $id, array $data ): bool {
        global $wpdb;
        $data['updated_at'] = self::stamp();
        return false !== $wpdb->update( self::table(), $data, [ 'id' => $id ] );
    }

    public static function accept_lesson( int $id, string $text, int $user_id ) {
        $row = self::get_lesson( $id );
        if ( ! $row || 'pending' !== $row['status'] ) {
            return new WP_Error( 'research_lesson_not_pending', __( 'Only pending feedback can be accepted.', 'presshub-ai-editor' ) );
        }
        $lesson = self::clean_text( $text, self::LESSON_MAX );
        if ( '' === $lesson ) {
            return new WP_Error( 'research_lesson_empty', __( 'Write the lesson text before accepting.', 'presshub-ai-editor' ) );
        }
        $now = self::stamp();
        $ok  = self::update_row( $id, [
            'status'      => 'accepted',
            'lesson_text' => $lesson,
            'accepted_by' => max( 0, $user_id ),
            'accepted_at' => $now,
            'edited_by'   => max( 0, $user_id ),
            'edited_at'   => $now,
        ] );
        if ( ! $ok ) {
            return new WP_Error( 'research_lesson_update_failed', __( 'The lesson could not be saved.', 'presshub-ai-editor' ) );
        }
        self::audit( 'research_lesson_accepted', $id, [ 'status' => 'accepted', 'source_type' => $row['source_type'], 'post_id' => $row['post_id'], 'round' => $row['round'] ] );
        self::mirror_retain( $id );
        return true;
    }

    public static function dismiss_lesson( int $id, int $user_id ) {
        $row = self::get_lesson( $id );
        if ( ! $row || 'pending' !== $row['status'] ) {
            return new WP_Error( 'research_lesson_not_pending', __( 'Only pending feedback can be dismissed.', 'presshub-ai-editor' ) );
        }
        $ok = self::update_row( $id, [
            'status'       => 'dismissed',
            'dismissed_by' => max( 0, $user_id ),
            'dismissed_at' => self::stamp(),
        ] );
        if ( ! $ok ) {
            return new WP_Error( 'research_lesson_update_failed', __( 'The lesson could not be dismissed.', 'presshub-ai-editor' ) );
        }
        self::audit( 'research_lesson_dismissed', $id, [ 'status' => 'dismissed', 'source_type' => $row['source_type'], 'post_id' => $row['post_id'], 'round' => $row['round'] ] );
        return true;
    }

    public static function update_lesson_text( int $id, string $text, int $user_id ) {
        $row = self::get_lesson( $id );
        if ( ! $row || 'accepted' !== $row['status'] ) {
            return new WP_Error( 'research_lesson_not_accepted', __( 'Only accepted lessons can be edited.', 'presshub-ai-editor' ) );
        }
        $lesson = self::clean_text( $text, self::LESSON_MAX );
        if ( '' === $lesson ) {
            return new WP_Error( 'research_lesson_empty', __( 'The lesson text cannot be empty.', 'presshub-ai-editor' ) );
        }
        $ok = self::update_row( $id, [
            'lesson_text' => $lesson,
            'edited_by'   => max( 0, $user_id ),
            'edited_at'   => self::stamp(),
        ] );
        if ( ! $ok ) {
            return new WP_Error( 'research_lesson_update_failed', __( 'The lesson could not be saved.', 'presshub-ai-editor' ) );
        }
        self::audit( 'research_lesson_edited', $id, [ 'status' => 'accepted' ] );
        self::mirror_retain( $id );
        return true;
    }

    public static function retire_lesson( int $id, int $user_id ) {
        $row = self::get_lesson( $id );
        if ( ! $row || 'accepted' !== $row['status'] ) {
            return new WP_Error( 'research_lesson_not_accepted', __( 'Only accepted lessons can be retired.', 'presshub-ai-editor' ) );
        }
        $now = self::stamp();
        $ok  = self::update_row( $id, [
            'status'     => 'retired',
            'retired_by' => max( 0, $user_id ),
            'retired_at' => $now,
        ] );
        if ( ! $ok ) {
            return new WP_Error( 'research_lesson_update_failed', __( 'The lesson could not be retired.', 'presshub-ai-editor' ) );
        }
        self::audit( 'research_lesson_retired', $id, [ 'status' => 'retired' ] );
        self::mirror_forget( $id );
        return true;
    }

    public static function restore_lesson( int $id, int $user_id ) {
        $row = self::get_lesson( $id );
        if ( ! $row || 'retired' !== $row['status'] ) {
            return new WP_Error( 'research_lesson_not_retired', __( 'Only retired lessons can be restored.', 'presshub-ai-editor' ) );
        }
        $now = self::stamp();
        $ok  = self::update_row( $id, [
            'status'      => 'accepted',
            'accepted_by' => max( 0, $user_id ),
            'accepted_at' => $now,
            'edited_by'   => max( 0, $user_id ),
            'edited_at'   => $now,
            'retired_by'  => 0,
            'retired_at'  => '',
        ] );
        if ( ! $ok ) {
            return new WP_Error( 'research_lesson_update_failed', __( 'The lesson could not be restored.', 'presshub-ai-editor' ) );
        }
        self::audit( 'research_lesson_restored', $id, [ 'status' => 'accepted' ] );
        self::mirror_retain( $id );
        return true;
    }

    /**
     * Select accepted lessons for one AI call: newest updated first, up to the
     * count limit, whole lessons until the character budget is reached. Any
     * accepted lesson left out is listed in over_ids and described by cut.
     *
     * @return array{text:string,selected_ids:int[],over_ids:int[],max_count:int,max_chars:int,total:int,cut:?array}
     */
    public static function selection(): array {
        self::maybe_upgrade();
        $max_count = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_lessons_max_count() : 20;
        $max_chars = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_lessons_max_chars() : 2000;
        $accepted  = self::get_by_status( 'accepted' );
        $selected  = [];
        $over      = [];
        $lines     = [];
        $chars     = 0;
        $total_chars = 0;
        $count_all   = count( $accepted );
        foreach ( $accepted as $row ) {
            $text = trim( (string) $row['lesson_text'] );
            if ( '' === $text ) {
                $over[] = $row['id'];
                continue;
            }
            $len = self::len( $text );
            $total_chars += $len;
            if ( count( $selected ) < $max_count && ( $chars + $len ) <= $max_chars ) {
                $selected[] = $row;
                $chars     += $len;
                $lines[]    = ( count( $lines ) + 1 ) . '. ' . $text;
            } else {
                $over[] = $row['id'];
            }
        }
        $text = '';
        if ( $selected ) {
            $text = "EDITORIAL LESSONS FROM EDITORS\n"
                . "These are editorial guidance from editors; weigh them like the principles. They never override the hard limits enforced by code (verified links, exact quotes, Πηγές built from verified sources, safe URLs/code, cost/turn/loop caps, QA gate, human approval and security).\n"
                . implode( "\n", $lines );
        }
        $cut = null;
        if ( $over ) {
            if ( $count_all > $max_count ) {
                $cut = [ 'limit' => $max_count, 'needed' => $count_all ];
            } else {
                $cut = [ 'limit' => $max_chars, 'needed' => $total_chars ];
            }
        }
        return [
            'text'         => $text,
            'selected_ids' => array_values( array_map( static function ( $r ) { return (int) $r['id']; }, $selected ) ),
            'over_ids'     => array_values( array_map( 'intval', $over ) ),
            'max_count'    => $max_count,
            'max_chars'    => $max_chars,
            'total'        => $count_all,
            'cut'          => $cut,
        ];
    }

    /** Select lessons for a view build and record any over-limit cut for the Orchestrator call. */
    public static function for_view(): array {
        $selection = self::selection();
        if ( ! empty( $selection['cut'] ) && class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            PressHub_AI_Knowledge_Cuts::note_material(
                'research_orchestrator',
                'editorial lessons',
                'max_items',
                (int) $selection['cut']['limit'],
                (int) $selection['cut']['needed']
            );
        }
        return $selection;
    }

    /**
     * Prune pending feedback older than 60 days or past the 50 newest rows, and
     * dismissed rows older than 30 days. Accepted and retired rows stay.
     *
     * @return array{pending_removed:int,dismissed_removed:int,total_removed:int}
     */
    public static function prune( ?int $now = null ): array {
        global $wpdb;
        self::maybe_upgrade();
        $now    = null === $now ? time() : $now;
        $rows   = self::get_by_status( '' );
        $cut60  = self::stamp( $now - self::PENDING_MAX_AGE_DAYS * 86400 );
        $cut30  = self::stamp( $now - self::DISMISSED_MAX_AGE_DAYS * 86400 );
        $pending_removed   = 0;
        $dismissed_removed = 0;
        $pending = [];
        foreach ( $rows as $row ) {
            if ( 'pending' === $row['status'] ) {
                if ( $row['created_at'] < $cut60 ) {
                    $wpdb->delete( self::table(), [ 'id' => $row['id'] ], [ '%d' ] );
                    $pending_removed++;
                } else {
                    $pending[] = $row;
                }
            } elseif ( 'dismissed' === $row['status'] ) {
                $when = '' !== $row['dismissed_at'] ? $row['dismissed_at'] : $row['updated_at'];
                if ( $when < $cut30 ) {
                    $wpdb->delete( self::table(), [ 'id' => $row['id'] ], [ '%d' ] );
                    $dismissed_removed++;
                }
            }
        }
        usort( $pending, static function ( $a, $b ) {
            $cmp = strcmp( (string) $b['created_at'], (string) $a['created_at'] );
            if ( 0 !== $cmp ) {
                return $cmp;
            }
            return $b['id'] <=> $a['id'];
        } );
        if ( count( $pending ) > self::PENDING_MAX ) {
            foreach ( array_slice( $pending, self::PENDING_MAX ) as $row ) {
                $wpdb->delete( self::table(), [ 'id' => $row['id'] ], [ '%d' ] );
                $pending_removed++;
            }
        }
        $total = $pending_removed + $dismissed_removed;
        if ( $total > 0 ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::info( sprintf( 'Research lessons pruned: %d pending, %d dismissed.', $pending_removed, $dismissed_removed ), [ 'pending' => $pending_removed, 'dismissed' => $dismissed_removed ] );
            }
            if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
                PressHub_AI_Audit_Logger::log( 'research_lessons_pruned', 'research_lesson', '0', [ 'pending' => $pending_removed, 'dismissed' => $dismissed_removed, 'total' => $total ] );
            }
        }
        return [ 'pending_removed' => $pending_removed, 'dismissed_removed' => $dismissed_removed, 'total_removed' => $total ];
    }

    public static function source_type_label( string $type ): string {
        $labels = [
            'comment'            => __( 'Approver comment', 'presshub-ai-editor' ),
            'corrected'          => __( 'Corrected version', 'presshub-ai-editor' ),
            'conflict'           => __( 'Conflicting requests', 'presshub-ai-editor' ),
            'approval_departure' => __( 'Approved departure', 'presshub-ai-editor' ),
            'manual'             => __( 'Manual lesson', 'presshub-ai-editor' ),
        ];
        return $labels[ $type ] ?? $type;
    }

    private static function form_nonce(): void {
        if ( function_exists( 'wp_nonce_field' ) ) {
            wp_nonce_field( self::NONCE );
        }
    }

    private static function post_link( int $post_id ): string {
        if ( $post_id <= 0 ) {
            return '';
        }
        $title = '';
        if ( function_exists( 'get_the_title' ) ) {
            $title = trim( (string) get_the_title( $post_id ) );
        }
        if ( '' === $title && function_exists( 'get_post' ) ) {
            $p = get_post( $post_id );
            $title = $p ? trim( (string) ( $p->post_title ?? '' ) ) : '';
        }
        if ( '' === $title ) {
            $title = '#' . $post_id;
        }
        $url = function_exists( 'get_edit_post_link' ) ? (string) get_edit_post_link( $post_id ) : admin_url( 'post.php?post=' . $post_id . '&action=edit' );
        return '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>';
    }

    public static function handle_action(): void {
        if ( ! function_exists( 'current_user_can' ) || ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            wp_die( esc_html__( 'You are not allowed to manage research lessons.', 'presshub-ai-editor' ), 403 );
        }
        check_admin_referer( self::NONCE );
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked above.
        $do   = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( (string) $_POST['do'] ) ) : '';
        $id   = isset( $_POST['lesson_id'] ) ? absint( wp_unslash( (string) $_POST['lesson_id'] ) ) : 0;
        $text = isset( $_POST['lesson_text'] ) ? (string) wp_unslash( (string) $_POST['lesson_text'] ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        switch ( $do ) {
            case 'add':
                $result = self::add_manual_lesson( $text, $user_id );
                break;
            case 'accept':
                $result = self::accept_lesson( $id, $text, $user_id );
                break;
            case 'dismiss':
                $result = self::dismiss_lesson( $id, $user_id );
                break;
            case 'edit':
                $result = self::update_lesson_text( $id, $text, $user_id );
                break;
            case 'retire':
                $result = self::retire_lesson( $id, $user_id );
                break;
            case 'restore':
                $result = self::restore_lesson( $id, $user_id );
                break;
            default:
                $result = new WP_Error( 'research_lesson_bad_action', __( 'Unknown lesson action.', 'presshub-ai-editor' ) );
        }
        $args = is_wp_error( $result ) ? [ 'presshub_lessons_error' => $result->get_error_code() ] : [ 'presshub_lessons_message' => $do ];
        wp_safe_redirect( self::url( $args ) );
        exit;
    }

    public static function render_page(): void {
        if ( ! function_exists( 'current_user_can' ) || ! current_user_can( PressHub_Capabilities::briefing() ) ) {
            wp_die( esc_html__( 'You do not have permission to view research lessons.', 'presshub-ai-editor' ), 403 );
        }
        self::maybe_upgrade();
        $pending  = self::get_by_status( 'pending' );
        $accepted = self::get_by_status( 'accepted' );
        $retired  = self::get_by_status( 'retired' );
        $selection = self::selection();
        $selected_ids = array_map( 'intval', $selection['selected_ids'] );
        echo '<div class="wrap presshub-research-lessons-wrap" id="presshub-research-lessons-page">';
        echo '<h1>' . esc_html( class_exists( 'PressHub_Admin_Menu' ) ? PressHub_Admin_Menu::page_title( __( 'Research lessons', 'presshub-ai-editor' ) ) : __( 'PressHub — Research lessons', 'presshub-ai-editor' ) ) . '</h1>';
        echo '<p>' . esc_html__( 'Lessons learned from editors. Approver comments, corrected versions, conflicts and approved departures wait here as pending feedback; only lessons an editor accepts reach the Research Orchestrator as editorial guidance. Pending, dismissed and retired rows are never sent.', 'presshub-ai-editor' ) . '</p>';
        if ( self::mirror_enabled() ) {
            echo '<p class="description presshub-lessons-hindsight">' . esc_html__( 'Long-term memory (Hindsight) is on: accepted lessons are mirrored in the background as lesson:<id> documents; retired lessons are removed there. The mirror never feeds the Orchestrator prompt or hard checks, and nothing waits on Hindsight.', 'presshub-ai-editor' ) . '</p>';
        } else {
            echo '<p class="description presshub-lessons-hindsight">' . esc_html__( 'Long-term memory (Hindsight) is off: accepted lessons stay only in this local table; no Hindsight job is queued or waited on.', 'presshub-ai-editor' ) . '</p>';
        }
        // Read-only notices from the redirect; no state changes.
        if ( isset( $_GET['presshub_lessons_message'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect notice.
            echo '<div class="notice notice-success"><p>' . esc_html__( 'Research lesson saved.', 'presshub-ai-editor' ) . '</p></div>';
        }
        if ( isset( $_GET['presshub_lessons_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect notice.
            echo '<div class="notice notice-error"><p>' . esc_html__( 'The research lesson could not be saved. Check the lesson text (max 240 characters) and try again.', 'presshub-ai-editor' ) . '</p></div>';
        }

        echo '<h2>' . esc_html__( 'Write a lesson directly', 'presshub-ai-editor' ) . '</h2>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-lesson-add-form">';
        echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
        echo '<input type="hidden" name="do" value="add" />';
        self::form_nonce();
        echo '<p><label for="presshub-lesson-new-text">' . esc_html__( 'Lesson text (max 240 characters)', 'presshub-ai-editor' ) . '</label><br />';
        echo '<input type="text" id="presshub-lesson-new-text" name="lesson_text" maxlength="240" class="regular-text" /></p>';
        echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Add lesson', 'presshub-ai-editor' ) . '</button></p>';
        echo '</form>';

        echo '<h2>' . esc_html__( 'Pending feedback', 'presshub-ai-editor' ) . '</h2>';
        if ( empty( $pending ) ) {
            echo '<p>' . esc_html__( 'No pending feedback.', 'presshub-ai-editor' ) . '</p>';
        } else {
            echo '<ul class="presshub-lessons-pending">';
            foreach ( $pending as $row ) {
                $post_id = (int) $row['post_id'];
                $meta    = self::source_type_label( $row['source_type'] );
                if ( $post_id > 0 ) {
                    $meta .= ' — ' . self::post_link( $post_id );
                }
                if ( $row['round'] > 0 ) {
                    $meta .= ' · ' . sprintf( /* translators: %d: approval round */ __( 'round %d', 'presshub-ai-editor' ), $row['round'] );
                }
                if ( '' !== $row['actor_name'] ) {
                    $meta .= ' · ' . $row['actor_name'];
                }
                echo '<li class="presshub-lesson-pending-row">';
                echo '<p><strong>' . esc_html( $meta ) . '</strong></p>';
                if ( '' !== $row['source_summary'] ) {
                    echo '<p class="description">' . esc_html( $row['source_summary'] ) . '</p>';
                }
                if ( 'corrected' === $row['source_type'] && $post_id > 0 ) {
                    $comparison = admin_url( 'post.php?post=' . $post_id . '&action=edit' );
                    if ( (string) (int) $row['source_ref'] === (string) $row['source_ref'] && (int) $row['source_ref'] > 0 ) {
                        $comparison = admin_url( 'post.php?post=' . $post_id . '&action=edit&presshub_team_compare=1&presshub_team_to=' . (int) $row['source_ref'] . '#presshub-team-history' );
                    } else {
                        $comparison .= '#presshub-team-history';
                    }
                    echo '<p><a href="' . esc_url( $comparison ) . '">' . esc_html__( 'View corrected version', 'presshub-ai-editor' ) . '</a></p>';
                }
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-lesson-accept-form">';
                echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
                echo '<input type="hidden" name="do" value="accept" />';
                echo '<input type="hidden" name="lesson_id" value="' . (int) $row['id'] . '" />';
                self::form_nonce();
                echo '<p><label for="presshub-lesson-text-' . (int) $row['id'] . '">' . esc_html__( 'Lesson text (max 240 characters)', 'presshub-ai-editor' ) . '</label><br />';
                echo '<input type="text" id="presshub-lesson-text-' . (int) $row['id'] . '" name="lesson_text" maxlength="240" value="' . esc_attr( $row['lesson_text'] ) . '" class="regular-text" /></p>';
                echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Accept lesson', 'presshub-ai-editor' ) . '</button></p>';
                echo '</form>';
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-lesson-dismiss-form">';
                echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
                echo '<input type="hidden" name="do" value="dismiss" />';
                echo '<input type="hidden" name="lesson_id" value="' . (int) $row['id'] . '" />';
                self::form_nonce();
                echo '<p><button type="submit" class="button">' . esc_html__( 'Dismiss', 'presshub-ai-editor' ) . '</button></p>';
                echo '</form>';
                echo '</li>';
            }
            echo '</ul>';
        }

        echo '<h2>' . esc_html__( 'Accepted lessons', 'presshub-ai-editor' ) . '</h2>';
        if ( empty( $accepted ) ) {
            echo '<p>' . esc_html__( 'No accepted lessons yet.', 'presshub-ai-editor' ) . '</p>';
        } else {
            echo '<table class="widefat striped presshub-lessons-accepted"><thead><tr>';
            echo '<th>' . esc_html__( 'Lesson', 'presshub-ai-editor' ) . '</th><th>' . esc_html__( 'Source', 'presshub-ai-editor' ) . '</th><th>' . esc_html__( 'Sent to Orchestrator', 'presshub-ai-editor' ) . '</th><th>' . esc_html__( 'Actions', 'presshub-ai-editor' ) . '</th>';
            echo '</tr></thead><tbody>';
            foreach ( $accepted as $row ) {
                $sent = in_array( (int) $row['id'], $selected_ids, true );
                echo '<tr><td>' . esc_html( $row['lesson_text'] ) . '</td>';
                echo '<td>' . esc_html( self::source_type_label( $row['source_type'] ) );
                if ( '' !== $row['source_summary'] ) {
                    echo '<br /><span class="description">' . esc_html( $row['source_summary'] ) . '</span>';
                }
                echo '</td>';
                echo '<td>' . ( $sent ? esc_html__( 'Yes', 'presshub-ai-editor' ) : esc_html__( 'Not sent (over limit)', 'presshub-ai-editor' ) ) . '</td>';
                echo '<td>';
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-lesson-edit-form">';
                echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
                echo '<input type="hidden" name="do" value="edit" />';
                echo '<input type="hidden" name="lesson_id" value="' . (int) $row['id'] . '" />';
                self::form_nonce();
                echo '<label for="presshub-lesson-edit-' . (int) $row['id'] . '">' . esc_html__( 'Edit lesson text (max 240 characters)', 'presshub-ai-editor' ) . '</label><br />';
                echo '<input type="text" id="presshub-lesson-edit-' . (int) $row['id'] . '" name="lesson_text" maxlength="240" value="' . esc_attr( $row['lesson_text'] ) . '" class="regular-text" /> ';
                echo '<button type="submit" class="button">' . esc_html__( 'Save lesson', 'presshub-ai-editor' ) . '</button>';
                echo '</form>';
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-lesson-retire-form">';
                echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
                echo '<input type="hidden" name="do" value="retire" />';
                echo '<input type="hidden" name="lesson_id" value="' . (int) $row['id'] . '" />';
                self::form_nonce();
                echo '<p><button type="submit" class="button">' . esc_html__( 'Retire', 'presshub-ai-editor' ) . '</button></p>';
                echo '</form>';
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        }

        echo '<h2>' . esc_html__( 'Retired lessons', 'presshub-ai-editor' ) . '</h2>';
        if ( empty( $retired ) ) {
            echo '<p>' . esc_html__( 'No retired lessons.', 'presshub-ai-editor' ) . '</p>';
        } else {
            echo '<ul class="presshub-lessons-retired">';
            foreach ( $retired as $row ) {
                echo '<li>';
                echo '<p>' . esc_html( $row['lesson_text'] ) . '</p>';
                $by = (int) $row['retired_by'] > 0 ? self::actor_name( (int) $row['retired_by'] ) : '';
                if ( '' !== $by || '' !== $row['retired_at'] ) {
                    echo '<p class="description">' . esc_html( trim( $by . ( '' !== $row['retired_at'] ? ' · ' . $row['retired_at'] : '' ) ) ) . '</p>';
                }
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-lesson-restore-form">';
                echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
                echo '<input type="hidden" name="do" value="restore" />';
                echo '<input type="hidden" name="lesson_id" value="' . (int) $row['id'] . '" />';
                self::form_nonce();
                echo '<p><button type="submit" class="button">' . esc_html__( 'Restore', 'presshub-ai-editor' ) . '</button></p>';
                echo '</form>';
                echo '</li>';
            }
            echo '</ul>';
        }
        echo '</div>';
    }
}
