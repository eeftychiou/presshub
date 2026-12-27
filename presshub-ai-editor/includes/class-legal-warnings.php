<?php
/**
 * PressHub_AI_Legal_Warnings — email every editor on a failed legal check or
 * a research article held/stopped for a missing right of reply (#546).
 *
 * Recipients: every active WordPress user with the Editor or Administrator
 * role and a valid email, plus the optional shared Editor Notification Email
 * address; if none, the site admin email. Each person gets a separate
 * plain-text email (no address list is ever exposed) and sends are deduped
 * per post + version + legal event in post meta.
 *
 * Always on (not governed by "Notify Editor on Failures"). Other QA failure
 * emails keep their existing single-address path.
 *
 * @package PressHub_AI_Editor
 * @since 2.143.32
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Legal_Warnings {

    /** Post meta: legal-warning dedup keys already sent (event:version => time). */
    const DEDUP_META = '_presshub_ai_legal_warning_sent';

    /** Audit events. */
    const AUDIT_SENT         = 'legal_warning_emailed';
    const AUDIT_NO_RECIPIENT = 'legal_warning_no_recipient';

    /** Most dedup keys kept per post. */
    const MAX_DEDUP_KEYS = 20;

    /** Whether a publish-gate result contains a failed legal check. */
    public static function gate_has_legal_failure( array $gate ): bool {
        $checks = is_array( $gate['checks'] ?? null ) ? $gate['checks'] : [];
        return 'fail' === (string) ( $checks['legal']['result'] ?? '' );
    }

    /**
     * Email all editors about a failed legal check in the publish gate
     * (Alert alert, legal Hold, or the Option A missing-reply hold).
     */
    public static function notify_gate( int $post_id, array $gate ): bool {
        if ( $post_id <= 0 || ! self::gate_has_legal_failure( $gate ) ) {
            return false;
        }
        $post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
        if ( ! $post ) {
            return false;
        }
        $legal   = is_array( $gate['checks']['legal'] ?? null ) ? $gate['checks']['legal'] : [];
        $verdict = (string) ( $gate['verdict'] ?? 'alert' );
        $ror_hold = ! empty( $legal['right_of_reply_hold'] );
        $held     = $ror_hold || in_array( $verdict, [ 'hold', 'error' ], true );
        if ( $ror_hold ) {
            $event = 'missing_reply_hold';
        } elseif ( 'alert' === $verdict ) {
            $event = 'gate_alert';
        } else {
            $event = 'gate_hold';
        }

        $hash = (string) ( $gate['content_hash'] ?? '' );
        if ( '' === $hash ) {
            $hash = (string) ( $gate['content_md5'] ?? '' );
        }
        if ( '' === $hash ) {
            $hash = (string) get_post_meta( $post_id, '_presshub_ai_scorecard_hash', true );
        }
        if ( '' === $hash ) {
            $hash = md5( trim( (string) ( $post->post_content ?? '' ) ) );
        }

        list( $subject, $body ) = self::gate_email( $post_id, $post, $gate, $legal, $held, $ror_hold );
        return self::send( $post_id, 'gate:' . $event . ':' . $hash, $subject, $body, [
            'event'   => $event,
            'verdict' => $verdict,
        ] );
    }

    /**
     * Email all editors when the required Legal Reviewer stops a research draft
     * for legal reasons (missing right of reply, blocking findings, or a
     * recommendation for human review). Non-legal stops are ignored.
     */
    public static function notify_research_stop( int $post_id, array $details, string $reason, string $date = '' ): bool {
        if ( $post_id <= 0 || 'legal_reviewer' !== (string) ( $details['role'] ?? '' ) ) {
            return false;
        }
        $post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
        if ( ! $post ) {
            return false;
        }
        $reviews  = is_array( $details['reviews']['legal_review'] ?? null ) ? $details['reviews']['legal_review'] : [];
        $findings = is_array( $details['findings'] ?? null ) ? $details['findings'] : [];
        $ror      = sanitize_key( (string) ( $reviews['right_of_reply_status'] ?? 'not_applicable' ) );
        $has_all  = ! empty( $reviews['has_allegation'] );
        $event    = ( $has_all && 'missing' === $ror ) ? 'missing_reply_hold' : 'legal_stop';
        $hash     = (string) ( $details['draft_hash'] ?? '' );
        if ( '' === $hash ) {
            $hash = md5( trim( $reason . '|' . $date ) );
        }

        list( $subject, $body ) = self::research_stop_email( $post_id, $post, $reviews, $findings, $reason, $date );
        return self::send( $post_id, 'stop:' . $event . ':' . $hash, $subject, $body, [
            'event' => $event,
            'date'  => $date,
        ] );
    }

    /**
     * Recipients: active Editor/Administrator users with valid emails, plus the
     * optional shared Editor Notification Email address; fallback site admin.
     *
     * @return array<int,array{email:string,user_id:int,source:string}>
     */
    public static function recipients(): array {
        $out   = [];
        $users = function_exists( 'get_users' ) ? (array) get_users( [
            'role__in' => [ 'editor', 'administrator' ],
            'number'   => -1,
        ] ) : [];
        foreach ( $users as $user ) {
            if ( ! is_object( $user ) || empty( $user->ID ) ) {
                continue;
            }
            if ( ! empty( $user->deleted ) || ! empty( $user->spam ) ) {
                continue;
            }
            if ( isset( $user->user_status ) && 0 !== (int) $user->user_status ) {
                continue;
            }
            $roles = isset( $user->roles ) && is_array( $user->roles ) ? array_map( 'strval', $user->roles ) : [];
            if ( empty( $roles ) || ! array_intersect( $roles, [ 'editor', 'administrator' ] ) ) {
                continue;
            }
            $email = self::clean_email( (string) ( $user->user_email ?? '' ) );
            if ( '' === $email ) {
                continue;
            }
            $key = strtolower( $email );
            if ( isset( $out[ $key ] ) ) {
                continue;
            }
            $out[ $key ] = [ 'email' => $email, 'user_id' => (int) $user->ID, 'source' => 'editor' ];
        }

        $shared = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_qa_editor_email() : '';
        $shared = self::clean_email( $shared );
        if ( '' !== $shared ) {
            $key = strtolower( $shared );
            if ( ! isset( $out[ $key ] ) ) {
                $out[ $key ] = [ 'email' => $shared, 'user_id' => 0, 'source' => 'shared' ];
            }
        }

        if ( empty( $out ) ) {
            $fallback = self::clean_email( (string) get_option( 'admin_email', '' ) );
            if ( '' !== $fallback ) {
                $out[ strtolower( $fallback ) ] = [ 'email' => $fallback, 'user_id' => 0, 'source' => 'fallback' ];
            }
        }

        return array_values( $out );
    }

    /** Build the publish-gate legal warning subject and body. */
    private static function gate_email( int $post_id, $post, array $gate, array $legal, bool $held, bool $ror_hold ): array {
        $site  = self::site_name();
        $title = self::title( $post, $post_id );
        $subject = sprintf(
            /* translators: 1: site name, 2: article title */
            $held ? __( '[%1$s] Legal hold: %2$s', 'presshub-ai-editor' ) : __( '[%1$s] Legal warning: %2$s', 'presshub-ai-editor' ),
            $site,
            $title
        );

        $risk      = self::clean( (string) ( $legal['risk'] ?? '' ) );
        $concerns  = self::clean( (string) ( $legal['concerns'] ?? '' ) );
        $issues    = is_array( $legal['issues'] ?? null ) ? $legal['issues'] : [];
        $allegation = ! empty( $gate['has_allegation'] ) || ! empty( $legal['has_allegation'] );
        $ror       = sanitize_key( (string) ( $legal['right_of_reply_status'] ?? $gate['right_of_reply_status'] ?? 'not_applicable' ) );
        $status    = (string) ( $post->post_status ?? '' );
        if ( $held ) {
            $status_text = __( 'Held in Pending Review', 'presshub-ai-editor' );
        } elseif ( in_array( $status, [ 'publish', 'future' ], true ) ) {
            $status_text = __( 'Published or scheduled with a legal warning', 'presshub-ai-editor' );
        } else {
            $status_text = __( 'Not published yet; legal warning', 'presshub-ai-editor' );
        }

        $edit_url    = function_exists( 'admin_url' ) ? admin_url( 'post.php?post=' . $post_id . '&action=edit' ) : '';
        $reviews_url = function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=presshub-ai-qa-reviews&post_id=' . $post_id ) : '';
        $held_url    = function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=presshub-ai-qa-held' ) : '';

        $lines   = [];
        $lines[] = $held
            ? __( 'The automatic legal check failed and the article is held in Pending Review.', 'presshub-ai-editor' )
            : __( 'The automatic legal check found a legal problem with this article.', 'presshub-ai-editor' );
        if ( $ror_hold ) {
            $lines[] = '';
            $lines[] = __( 'The article accuses a named person or organisation and has no reply from them, or no note that a reply was sought.', 'presshub-ai-editor' );
        }
        $lines[] = '';
        $lines[] = str_repeat( '-', 50 );
        $lines[] = __( 'Article:', 'presshub-ai-editor' ) . ' ' . $title;
        $lines[] = __( 'Status:', 'presshub-ai-editor' ) . ' ' . $status_text;
        $lines[] = str_repeat( '-', 50 );
        $lines[] = '';
        $lines[] = __( 'What the legal check found:', 'presshub-ai-editor' );
        $lines[] = __( 'Legal risk:', 'presshub-ai-editor' ) . ' ' . ( '' !== $risk ? $risk : __( 'High', 'presshub-ai-editor' ) );
        $lines[] = __( 'Legal concerns:', 'presshub-ai-editor' ) . ' ' . ( '' !== $concerns ? $concerns : __( 'None identified', 'presshub-ai-editor' ) );
        $lines[] = __( 'Allegation against a named person or organisation:', 'presshub-ai-editor' ) . ' ' . ( $allegation ? __( 'Yes', 'presshub-ai-editor' ) : __( 'No', 'presshub-ai-editor' ) );
        $lines[] = __( 'Right of reply:', 'presshub-ai-editor' ) . ' ' . self::ror_label( $ror );
        if ( $issues ) {
            $lines[] = '';
            $lines[] = __( 'Quoted passages and suggested fixes:', 'presshub-ai-editor' );
            $n = 0;
            foreach ( $issues as $issue ) {
                if ( ! is_array( $issue ) ) {
                    continue;
                }
                $n++;
                $lines[] = sprintf(
                    '%d. [%s, %s] "%s"',
                    $n,
                    self::clean( (string) ( $issue['severity'] ?? '' ) ),
                    str_replace( '_', ' ', (string) ( $issue['type'] ?? 'other' ) ),
                    self::clean( (string) ( $issue['quote'] ?? '' ) )
                );
                $lines[] = '   ' . __( 'Fix:', 'presshub-ai-editor' ) . ' ' . self::clean( (string) ( $issue['fix'] ?? '' ) );
            }
        }
        $lines[] = '';
        $lines[] = __( 'What to do:', 'presshub-ai-editor' );
        $lines[] = $held
            ? __( 'The article stays in Pending Review. Open Held by QA, review the article, and use "Publish anyway" with a reason if it is safe to publish.', 'presshub-ai-editor' )
            : __( 'Review the article now. Correct the problem, or unpublish the article if it cannot be fixed.', 'presshub-ai-editor' );
        $lines[] = '';
        $lines[] = __( 'Edit the article:', 'presshub-ai-editor' ) . ' ' . $edit_url;
        $lines[] = '';
        $lines[] = __( 'All QA reviews of this post:', 'presshub-ai-editor' ) . ' ' . $reviews_url;
        if ( $held ) {
            $lines[] = '';
            $lines[] = __( 'Held by QA:', 'presshub-ai-editor' ) . ' ' . $held_url;
        }
        $lines[] = '';
        $lines[] = '--';
        $lines[] = __( 'PressHub legal warning', 'presshub-ai-editor' );

        return [ $subject, implode( "\n", $lines ) ];
    }

    /** Build the research-draft legal stop subject and body. */
    private static function research_stop_email( int $post_id, $post, array $reviews, array $findings, string $reason, string $date ): array {
        $site  = self::site_name();
        $title = self::title( $post, $post_id );
        $subject = sprintf(
            /* translators: 1: site name, 2: article title */
            __( '[%1$s] Legal hold: %2$s', 'presshub-ai-editor' ),
            $site,
            $title
        );
        $risk       = self::clean( (string) ( $reviews['risk'] ?? '' ) );
        $summary    = self::clean( (string) ( $reviews['summary'] ?? '' ) );
        $allegation = ! empty( $reviews['has_allegation'] );
        $ror        = sanitize_key( (string) ( $reviews['right_of_reply_status'] ?? 'not_applicable' ) );
        $human      = ! empty( $reviews['recommend_human_review'] );
        $reason     = self::clean( $reason );
        $edit_url   = function_exists( 'admin_url' ) ? admin_url( 'post.php?post=' . $post_id . '&action=edit' ) : '';
        $reviews_url = function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=presshub-ai-qa-reviews&post_id=' . $post_id ) : '';

        $lines   = [];
        $lines[] = __( 'The automatic legal review stopped this research draft for legal reasons before approval.', 'presshub-ai-editor' );
        $lines[] = '';
        $lines[] = str_repeat( '-', 50 );
        $lines[] = __( 'Article:', 'presshub-ai-editor' ) . ' ' . $title;
        if ( '' !== $date ) {
            $lines[] = __( 'Date:', 'presshub-ai-editor' ) . ' ' . $date;
        }
        $lines[] = __( 'Status:', 'presshub-ai-editor' ) . ' ' . __( 'Stopped for editors (needs editors)', 'presshub-ai-editor' );
        $lines[] = str_repeat( '-', 50 );
        $lines[] = '';
        $lines[] = __( 'What the legal check found:', 'presshub-ai-editor' );
        $lines[] = __( 'Legal risk:', 'presshub-ai-editor' ) . ' ' . ( '' !== $risk ? $risk : __( 'Medium', 'presshub-ai-editor' ) );
        if ( '' !== $summary ) {
            $lines[] = __( 'Summary:', 'presshub-ai-editor' ) . ' ' . $summary;
        }
        $lines[] = __( 'Allegation against a named person or organisation:', 'presshub-ai-editor' ) . ' ' . ( $allegation ? __( 'Yes', 'presshub-ai-editor' ) : __( 'No', 'presshub-ai-editor' ) );
        $lines[] = __( 'Right of reply:', 'presshub-ai-editor' ) . ' ' . self::ror_label( $ror );
        $lines[] = __( 'Human review recommended:', 'presshub-ai-editor' ) . ' ' . ( $human ? __( 'Yes', 'presshub-ai-editor' ) : __( 'No', 'presshub-ai-editor' ) );
        if ( '' !== $reason ) {
            $lines[] = __( 'Reason:', 'presshub-ai-editor' ) . ' ' . $reason;
        }
        if ( $findings ) {
            $lines[] = '';
            $lines[] = __( 'Findings:', 'presshub-ai-editor' );
            $n = 0;
            foreach ( $findings as $f ) {
                if ( ! is_array( $f ) ) {
                    continue;
                }
                $n++;
                $passage = self::clean( (string) ( $f['passage'] ?? '' ) );
                $why     = self::clean( (string) ( $f['reason'] ?? '' ) );
                $rec     = self::clean( (string) ( $f['recommendation'] ?? '' ) );
                $line    = $n . '.';
                if ( '' !== $passage ) {
                    $line .= ' "' . $passage . '"';
                }
                if ( '' !== $why ) {
                    $line .= ' - ' . $why;
                }
                if ( '' !== $rec ) {
                    $line .= ' ' . __( 'Recommendation:', 'presshub-ai-editor' ) . ' ' . $rec;
                }
                $lines[] = $line;
            }
        }
        $lines[] = '';
        $lines[] = __( 'What to do:', 'presshub-ai-editor' );
        $lines[] = __( 'The draft was stopped for editors before approval. Open the question for editors or edit the draft, correct the legal problem, and run it again.', 'presshub-ai-editor' );
        $lines[] = '';
        $lines[] = __( 'Edit the draft:', 'presshub-ai-editor' ) . ' ' . $edit_url;
        $lines[] = '';
        $lines[] = __( 'All QA reviews of this post:', 'presshub-ai-editor' ) . ' ' . $reviews_url;
        $lines[] = '';
        $lines[] = '--';
        $lines[] = __( 'PressHub legal warning', 'presshub-ai-editor' );

        return [ $subject, implode( "\n", $lines ) ];
    }

    /** Send one email per recipient, dedupe, log and audit without addresses. */
    private static function send( int $post_id, string $dedup_key, string $subject, string $body, array $context ): bool {
        if ( self::already_sent( $post_id, $dedup_key ) ) {
            return true;
        }
        $recipients = self::recipients();
        $recipient_ids = [];
        foreach ( $recipients as $r ) {
            if ( $r['user_id'] > 0 ) {
                $recipient_ids[] = (int) $r['user_id'];
            }
        }
        $context = array_merge( [
            'post_id'         => $post_id,
            'recipient_count' => count( $recipients ),
            'recipient_ids'   => $recipient_ids,
        ], $context );

        if ( empty( $recipients ) ) {
            $context['sent'] = false;
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning( 'Legal warning email skipped: no valid editor or administrator email address.', $context );
            }
            self::audit( self::AUDIT_NO_RECIPIENT, $post_id, $context );
            return false;
        }

        $headers   = [ 'Content-Type: text/plain; charset=UTF-8' ];
        $sent      = 0;
        $failed    = 0;
        foreach ( $recipients as $r ) {
            $ok = false;
            try {
                $ok = function_exists( 'wp_mail' ) && (bool) wp_mail( $r['email'], $subject, $body, $headers );
            } catch ( \Throwable $t ) {
                $ok = false;
            }
            if ( $ok ) {
                $sent++;
            } else {
                $failed++;
            }
        }

        $context['sent_count']   = $sent;
        $context['failed_count'] = $failed;
        if ( $sent > 0 ) {
            self::mark_sent( $post_id, $dedup_key );
            $context['sent'] = true;
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::info( 'Legal warning email sent.', $context );
            }
            self::audit( self::AUDIT_SENT, $post_id, $context );
            return true;
        }

        $context['sent'] = false;
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning( 'Legal warning email failed to send.', $context );
        }
        self::audit( self::AUDIT_SENT . '_failed', $post_id, $context );
        return false;
    }

    private static function audit( string $event, int $post_id, array $context ): void {
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( $event, 'legal_warning', (string) $post_id, $context );
        }
    }

    private static function already_sent( int $post_id, string $dedup_key ): bool {
        $sent = get_post_meta( $post_id, self::DEDUP_META, true );
        return is_array( $sent ) && isset( $sent[ $dedup_key ] );
    }

    private static function mark_sent( int $post_id, string $dedup_key ): void {
        $sent = get_post_meta( $post_id, self::DEDUP_META, true );
        $sent = is_array( $sent ) ? $sent : [];
        $sent[ $dedup_key ] = time();
        if ( count( $sent ) > self::MAX_DEDUP_KEYS ) {
            $sent = array_slice( $sent, -self::MAX_DEDUP_KEYS, null, true );
        }
        update_post_meta( $post_id, self::DEDUP_META, $sent );
    }

    private static function ror_label( string $ror ): string {
        switch ( $ror ) {
            case 'included':
                return __( 'Response included', 'presshub-ai-editor' );
            case 'sought_no_reply':
                return __( 'Response sought (no reply yet)', 'presshub-ai-editor' );
            case 'missing':
                return __( 'Missing - no reply from the accused and no note that one was sought', 'presshub-ai-editor' );
            default:
                return __( 'Not applicable', 'presshub-ai-editor' );
        }
    }

    private static function title( $post, int $post_id ): string {
        $title = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( (string) ( $post->post_title ?? '' ) ) : strip_tags( (string) ( $post->post_title ?? '' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback when WordPress is not loaded.
        $title = trim( (string) preg_replace( '/[\r\n\t]+/', ' ', (string) $title ) );
        if ( '' === $title ) {
            /* translators: %d: post ID. */
            $title = sprintf( __( '(Post #%d)', 'presshub-ai-editor' ), $post_id );
        }
        if ( function_exists( 'wp_html_excerpt' ) ) {
            $title = wp_html_excerpt( $title, 100, '…' );
        }
        return $title;
    }

    private static function site_name(): string {
        $name = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : (string) get_option( 'blogname', '' );
        $name = self::clean( $name );
        return '' !== $name ? $name : 'PressHub';
    }

    private static function clean_email( string $email ): string {
        $email = trim( (string) ( function_exists( 'sanitize_email' ) ? sanitize_email( $email ) : $email ) );
        if ( '' === $email ) {
            return '';
        }
        $valid = function_exists( 'is_email' ) ? (bool) is_email( $email ) : ( false !== strpos( $email, '@' ) );
        return $valid ? $email : '';
    }

    private static function clean( string $text ): string {
        $text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback when WordPress is not loaded.
        $text = preg_replace( '/[\r\n\t]+/', ' ', (string) $text );
        return trim( (string) $text );
    }
}
