<?php
/**
 * PressHub_AI_Research_Notifications — email alerts to Research approvers (#520).
 *
 * Sends one plain-text alert email to all configured Research approvers
 * (`presshub_ai_research_approvers`) when:
 *   1. Code checks stop a research article and open a question for editors.
 *   2. A day's research run ends with status `failed`.
 *
 * Never includes secrets, prompts, or source text; links point to wp-admin
 * only; every send/failure/missing-recipient is logged and audited; each
 * event is deduplicated so retries on the same state never resend.
 *
 * @package PressHub_AI_Editor
 * @since 2.139.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Research_Notifications {

    const SENT_OPTION = 'presshub_ai_research_notifications_sent';

    /**
     * Resolve all configured Research approvers with a valid email address and
     * Daily Briefing capability.
     *
     * @return array<int,string> Map of user_id => email.
     */
    public static function approver_recipients(): array {
        $ids = class_exists( 'PressHub_AI_Settings_Storage' )
            ? (array) PressHub_AI_Settings_Storage::get_research_approvers()
            : [];
        $recipients = [];
        foreach ( $ids as $uid ) {
            $uid = (int) $uid;
            if ( $uid <= 0 ) {
                continue;
            }
            $user = class_exists( 'PressHub_AI_Journalist_Approval' )
                ? PressHub_AI_Journalist_Approval::eligible_user( $uid )
                : self::fallback_eligible_user( $uid );
            if ( ! $user || empty( $user->user_email ) ) {
                continue;
            }
            $email = function_exists( 'sanitize_email' )
                ? sanitize_email( (string) $user->user_email )
                : trim( (string) $user->user_email );
            if ( '' === $email ) {
                continue;
            }
            $recipients[ $uid ] = $email;
        }
        return $recipients;
    }

    /** Fallback user check when PressHub_AI_Journalist_Approval is not loaded. */
    private static function fallback_eligible_user( int $uid ) {
        if ( ! function_exists( 'get_userdata' ) ) {
            return null;
        }
        $user = get_userdata( $uid );
        if ( ! $user || empty( $user->user_email ) ) {
            return null;
        }
        $email = function_exists( 'sanitize_email' ) ? sanitize_email( (string) $user->user_email ) : trim( (string) $user->user_email );
        $valid = '' !== $email && ( function_exists( 'is_email' ) ? (bool) is_email( $email ) : ( false !== strpos( $email, '@' ) ) );
        if ( ! $valid ) {
            return null;
        }
        if ( function_exists( 'user_can' ) && class_exists( 'PressHub_Capabilities' ) && ! user_can( $uid, PressHub_Capabilities::briefing() ) ) {
            return null;
        }
        return $user;
    }

    /**
     * Send one alert email to all Research approvers when code checks stop an
     * article and a question for editors is opened (#520).
     */
    public static function notify_article_stopped( array $args ): bool {
        $post_id     = max( 0, (int) ( $args['post_id'] ?? 0 ) );
        $date        = (string) ( $args['date'] ?? '' );
        $question_id = max( 0, (int) ( $args['question_id'] ?? 0 ) );
        $round       = max( 1, (int) ( $args['round'] ?? 1 ) );
        $attempt     = max( 1, (int) ( $args['attempt'] ?? 1 ) );
        $code        = sanitize_key( (string) ( $args['code'] ?? 'code_checks_failed' ) );
        $reason      = self::clean_text( (string) ( $args['reason'] ?? '' ) );
        $title       = self::clean_text( (string) ( $args['title'] ?? '' ) );
        if ( '' === $title && $post_id > 0 && function_exists( 'get_post' ) ) {
            $post  = get_post( $post_id );
            $title = $post ? self::clean_text( (string) ( $post->post_title ?? '' ) ) : '';
        }
        if ( '' === $title ) {
            $title = sprintf( __( 'Research article #%d', 'presshub-ai-editor' ), $post_id );
        }

        $dedup_key = 'stop:' . $post_id . ':' . ( $question_id > 0 ? 'q' . $question_id : 'r' . $round . ':a' . $attempt . ':' . $code );
        $checks    = is_array( $args['checks'] ?? null ) ? $args['checks'] : [];
        $failed_lines = [];
        foreach ( $checks as $c ) {
            if ( ! is_array( $c ) || ! empty( $c['passed'] ) ) {
                continue;
            }
            $cname   = self::clean_text( (string) ( $c['name'] ?? 'check' ) );
            $creason = self::clean_text( (string) ( $c['reason'] ?? '' ) );
            $failed_lines[] = '- ' . $cname . ( '' !== $creason ? ': ' . $creason : '' );
        }
        if ( empty( $failed_lines ) ) {
            $failed_lines[] = '- ' . ( '' !== $reason ? $reason : __( 'Code checks stopped this draft.', 'presshub-ai-editor' ) );
        }

        $site      = self::site_name();
        $title_bit = function_exists( 'wp_html_excerpt' ) ? wp_html_excerpt( $title, 80, '…' ) : substr( $title, 0, 80 );
        $subject   = sprintf(
            /* translators: 1: site name, 2: article title */
            __( '[%1$s] Research article stopped by checks: %2$s', 'presshub-ai-editor' ),
            $site,
            $title_bit
        );

        $lines = [
            __( 'The automatic checks stopped a daily research article and opened a question for human editors.', 'presshub-ai-editor' ),
            '',
            __( 'Article:', 'presshub-ai-editor' ) . ' ' . $title,
        ];
        if ( '' !== $date ) {
            $lines[] = __( 'Date:', 'presshub-ai-editor' ) . ' ' . self::clean_text( $date );
        }
        $lines[] = __( 'Failed checks:', 'presshub-ai-editor' );
        foreach ( $failed_lines as $fl ) {
            $lines[] = $fl;
        }
        if ( $post_id > 0 ) {
            $lines[] = '';
            $lines[] = __( 'Draft in admin:', 'presshub-ai-editor' ) . ' ' . self::draft_admin_url( $post_id );
        }
        $lines[] = __( 'Daily Briefing Hub:', 'presshub-ai-editor' ) . ' ' . self::hub_admin_url();

        return self::send_to_approvers(
            $dedup_key,
            $date,
            $subject,
            implode( "\n", $lines ),
            'research_article_stopped_emailed',
            $post_id,
            [
                'date'        => $date,
                'post_id'     => $post_id,
                'question_id' => $question_id,
                'code'        => $code,
            ]
        );
    }

    /**
     * #583: one alert to all Research approvers when a single topic ends
     * failed, even when other topics of the day finished (a partial run).
     * Deduped per date, topic and attempt.
     */
    public static function notify_topic_failed( array $args ): bool {
        $date    = (string) ( $args['date'] ?? '' );
        $slug    = sanitize_key( (string) ( $args['slug'] ?? '' ) );
        $post_id = max( 0, (int) ( $args['post_id'] ?? 0 ) );
        $attempt = max( 0, (int) ( $args['attempt'] ?? 0 ) );
        $reason  = self::clean_text( (string) ( $args['reason'] ?? '' ) );
        $title   = self::clean_text( (string) ( $args['title'] ?? '' ) );
        if ( '' === $slug ) {
            return false;
        }
        if ( '' === $title ) {
            $title = $slug;
        }
        if ( '' === $reason ) {
            $reason = __( 'The research topic stopped without a ready article.', 'presshub-ai-editor' );
        }
        $blocked   = 'approval_blocked' === (string) ( $args['kind'] ?? '' );
        $title_bit = function_exists( 'wp_html_excerpt' ) ? wp_html_excerpt( $title, 80, '…' ) : substr( $title, 0, 80 );
        $subject   = $blocked
            ? sprintf(
                /* translators: 1: site name, 2: topic title */
                __( '[%1$s] Research article ready but approval could not start: %2$s', 'presshub-ai-editor' ),
                self::site_name(),
                $title_bit
            )
            : sprintf(
                /* translators: 1: site name, 2: topic title */
                __( '[%1$s] Research topic failed: %2$s', 'presshub-ai-editor' ),
                self::site_name(),
                $title_bit
            );
        $lines = [
            $blocked
                ? __( 'A research article was drafted, but its approval round could not start, so no approval email was sent. The article stays Pending until an editor acts.', 'presshub-ai-editor' )
                : __( 'One topic of the daily research run failed. Other topics of the day carry on.', 'presshub-ai-editor' ),
            '',
            __( 'Topic:', 'presshub-ai-editor' ) . ' ' . $title,
            __( 'Date:', 'presshub-ai-editor' ) . ' ' . self::clean_text( $date ),
            __( 'Attempt:', 'presshub-ai-editor' ) . ' ' . $attempt,
            __( 'Reason:', 'presshub-ai-editor' ) . ' ' . $reason,
        ];
        if ( $post_id > 0 ) {
            $lines[] = '';
            $lines[] = __( 'Draft in admin:', 'presshub-ai-editor' ) . ' ' . self::draft_admin_url( $post_id );
        }
        $lines[] = __( 'Daily Briefing Hub (Retry failed topic):', 'presshub-ai-editor' ) . ' ' . self::hub_admin_url();
        return self::send_to_approvers(
            ( $blocked ? 'blocked:' : 'topic:' ) . $date . ':' . $slug . ':a' . $attempt,
            $date,
            $subject,
            implode( "\n", $lines ),
            'research_topic_failed_emailed',
            $post_id,
            [ 'date' => $date, 'slug' => $slug, 'attempt' => $attempt ]
        );
    }

    /**
     * Send one alert email to all Research approvers when a day's research run
     * ends with status `failed` (#520).
     */
    public static function maybe_notify_failed_run( string $date, array $state ): bool {
        if ( 'failed' !== (string) ( $state['status'] ?? '' ) ) {
            return false;
        }
        $started_at = max( 0, (int) ( $state['started_at'] ?? 0 ) );
        $dedup_key  = 'run:' . $date . ':' . $started_at;
        $step       = sanitize_key( (string) ( $state['step'] ?? 'draft' ) );
        $reason     = self::clean_text( (string) ( $state['error'] ?? '' ) );

        $draft_links = [];
        foreach ( (array) ( $state['topics'] ?? [] ) as $topic ) {
            if ( ! is_array( $topic ) ) {
                continue;
            }
            if ( '' === $reason && ! empty( $topic['error'] ) ) {
                $reason = self::clean_text( (string) $topic['error'] );
            }
            $pid = max( 0, (int) ( $topic['post_id'] ?? 0 ) );
            if ( $pid > 0 ) {
                $draft_links[] = '- ' . self::draft_admin_url( $pid );
            }
        }
        if ( '' === $reason ) {
            $reason = __( 'The daily research run failed.', 'presshub-ai-editor' );
        }

        $site    = self::site_name();
        $subject = sprintf(
            /* translators: 1: site name, 2: date */
            __( '[%1$s] Daily research run failed (%2$s)', 'presshub-ai-editor' ),
            $site,
            $date
        );

        $lines = [
            __( 'The daily research articles run ended with status failed.', 'presshub-ai-editor' ),
            '',
            __( 'Date:', 'presshub-ai-editor' ) . ' ' . self::clean_text( $date ),
            __( 'Step:', 'presshub-ai-editor' ) . ' ' . $step,
            __( 'Reason:', 'presshub-ai-editor' ) . ' ' . $reason,
        ];
        if ( ! empty( $draft_links ) ) {
            $lines[] = __( 'Drafts in admin:', 'presshub-ai-editor' );
            foreach ( $draft_links as $dl ) {
                $lines[] = $dl;
            }
        }
        $lines[] = __( 'Daily Briefing Hub:', 'presshub-ai-editor' ) . ' ' . self::hub_admin_url();

        return self::send_to_approvers(
            $dedup_key,
            $date,
            $subject,
            implode( "\n", $lines ),
            'research_run_failed_emailed',
            0,
            [
                'date' => $date,
                'step' => $step,
            ]
        );
    }

    /** Send once per dedup_key, log INFO/WARNING, and audit. */
    private static function send_to_approvers( string $dedup_key, string $date, string $subject, string $body, string $audit_event, int $post_id, array $context ): bool {
        $sent_map = get_option( self::SENT_OPTION, [] );
        $sent_map = is_array( $sent_map ) ? $sent_map : [];
        if ( isset( $sent_map[ $dedup_key ] ) ) {
            return false;
        }

        $recipients = self::approver_recipients();
        if ( empty( $recipients ) ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::warning(
                    'Research approver alert email skipped: no usable Research approver email address.',
                    array_merge( $context, [ 'dedup_key' => $dedup_key ] )
                );
            }
            if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
                PressHub_AI_Audit_Logger::log(
                    'research_approver_alert_no_recipient',
                    'research_articles',
                    (string) ( $post_id > 0 ? $post_id : $date ),
                    array_merge( $context, [ 'sent' => false ] )
                );
            }
            return false;
        }

        $headers = [ 'Content-Type: text/plain; charset=UTF-8' ];
        $error   = '';
        $ok      = false;
        try {
            $ok = (bool) wp_mail( array_values( $recipients ), $subject, $body, $headers );
        } catch ( \Throwable $t ) {
            $ok    = false;
            $error = $t->getMessage();
        }

        $sent_map[ $dedup_key ] = [
            'date' => '' !== $date ? $date : gmdate( 'Y-m-d' ),
            'at'   => time(),
            'sent' => $ok,
        ];
        update_option( self::SENT_OPTION, $sent_map, false );

        $log_ctx = array_merge( $context, [
            'recipient_ids' => array_keys( $recipients ),
            'recipients'    => count( $recipients ),
        ] );
        if ( $ok ) {
            if ( class_exists( 'PressHub_AI_Logger' ) ) {
                PressHub_AI_Logger::info( 'Research approver alert email sent.', $log_ctx );
            }
            if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
                PressHub_AI_Audit_Logger::log(
                    $audit_event,
                    'research_articles',
                    (string) ( $post_id > 0 ? $post_id : $date ),
                    array_merge( $log_ctx, [ 'sent' => true ] )
                );
            }
            return true;
        }

        $err_msg = '' !== $error ? $error : 'wp_mail_failed';
        if ( class_exists( 'PressHub_AI_Logger' ) ) {
            PressHub_AI_Logger::warning(
                'Research approver alert email failed to send.',
                array_merge( $log_ctx, [ 'error' => substr( $err_msg, 0, 200 ) ] )
            );
        }
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log(
                $audit_event . '_failed',
                'research_articles',
                (string) ( $post_id > 0 ? $post_id : $date ),
                array_merge( $log_ctx, [ 'sent' => false, 'error' => substr( $err_msg, 0, 200 ) ] )
            );
        }
        return false;
    }

    /** Remove sent-notification markers older than $cutoff (YYYY-MM-DD). */
    public static function prune( string $cutoff ): void {
        $sent_map = get_option( self::SENT_OPTION, [] );
        if ( ! is_array( $sent_map ) || empty( $sent_map ) ) {
            return;
        }
        $kept = [];
        foreach ( $sent_map as $key => $entry ) {
            $d = is_array( $entry ) ? (string) ( $entry['date'] ?? '' ) : '';
            if ( '' === $d || $d >= $cutoff ) {
                $kept[ (string) $key ] = $entry;
            }
        }
        if ( count( $kept ) !== count( $sent_map ) ) {
            update_option( self::SENT_OPTION, $kept, false );
        }
    }

    private static function clean_text( string $text ): string {
        $text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback when WordPress is not loaded.
        $text = preg_replace( '/[\r\n\t]+/', ' ', (string) $text );
        return trim( (string) $text );
    }

    private static function site_name(): string {
        $name = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : (string) get_option( 'blogname', '' );
        return '' !== $name ? self::clean_text( $name ) : 'PressHub';
    }

    private static function draft_admin_url( int $post_id ): string {
        $url = function_exists( 'admin_url' )
            ? admin_url( 'post.php?post=' . $post_id . '&action=edit' )
            : 'wp-admin/post.php?post=' . $post_id . '&action=edit';
        return function_exists( 'esc_url_raw' ) ? esc_url_raw( $url ) : $url;
    }

    private static function hub_admin_url(): string {
        $url = function_exists( 'admin_url' )
            ? admin_url( 'admin.php?page=presshub-ai&section=daily-briefing' )
            : 'wp-admin/admin.php?page=presshub-ai&section=daily-briefing';
        return function_exists( 'esc_url_raw' ) ? esc_url_raw( $url ) : $url;
    }
}
