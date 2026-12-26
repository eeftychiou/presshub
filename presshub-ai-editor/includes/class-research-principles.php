<?php
/**
 * #536 slice 2: departure review and note to approvers.
 *
 * The bounded principles review call runs after the Writer draft passes the
 * hard code checks and before the QA gate / approval hand-off. It stores the
 * departure notes on the post (`_presshub_research_principle_notes`, array of
 * {principle, note, round, at}) and in the draft history entry
 * (`principle_notes`, `principle_review`), and exposes them to approvers.
 * A failed review never stops the article; it stores a visible warning.
 *
 * @package PressHub_AI_Editor
 * @since 2.143.22 (#536 slice 2)
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Research_Principles {

    /** Post meta: departure notes of the current version ({principle, note, round, at}). */
    const META_NOTES = '_presshub_research_principle_notes';

    /** Post meta: review status for the current version (ok/failed, error, hash, round, at). */
    const META_REVIEW = '_presshub_research_principle_review';

    /** Review contract bounds (design #536 section 3). */
    const MAX_DEPARTURES = 6;
    const PRINCIPLE_MAX  = 80;
    const NOTE_MAX       = 300;

    /**
     * Run one bounded principles review for a draft version and store its
     * notes and status. Never throws and never stops the article.
     *
     * @param int    $post_id      Working post ID.
     * @param string $date         Research date (YYYY-MM-DD).
     * @param int    $round        Approval round / version round.
     * @param array  $draft        Draft {headline, summary, body}.
     * @param array  $topic        Topic {title, angle}.
     * @param array  $checks       Hard code check results.
     * @param array  $warnings     Non-blocking check warnings.
     * @param string $version_hash Hash of the draft version being reviewed.
     * @return array{status:string,departures:array,notes:array,error:string,review:array,record_id:int}
     */
    public static function review_draft( int $post_id, string $date, int $round, array $draft, array $topic = [], array $checks = [], array $warnings = [], string $version_hash = '' ): array {
        $round = max( 1, $round );
        $result = PressHub_AI_Research_Orchestrator::review_principles( [
            'post_id'      => max( 0, $post_id ),
            'date'         => $date,
            'round'        => $round,
            'draft'        => $draft,
            'topic'        => $topic,
            'checks'       => $checks,
            'warnings'     => $warnings,
            'version_hash' => $version_hash,
        ] );
        $status     = (string) ( $result['status'] ?? 'failed' );
        $ok         = 'ok' === $status;
        $departures = [];
        if ( $ok && is_array( $result['departures'] ?? null ) ) {
            foreach ( $result['departures'] as $departure ) {
                if ( ! is_array( $departure ) ) {
                    continue;
                }
                $principle = self::clean_field( $departure['principle'] ?? '' );
                $note      = self::clean_field( $departure['note'] ?? '' );
                if ( '' === $principle || '' === $note ) {
                    continue;
                }
                $departures[] = [
                    'principle' => mb_substr( $principle, 0, self::PRINCIPLE_MAX ),
                    'note'      => mb_substr( $note, 0, self::NOTE_MAX ),
                ];
            }
            $departures = array_slice( $departures, 0, self::MAX_DEPARTURES );
        }
        $at    = time();
        $notes = [];
        foreach ( $departures as $departure ) {
            $notes[] = [
                'principle' => $departure['principle'],
                'note'      => $departure['note'],
                'round'     => $round,
                'at'        => $at,
            ];
        }
        $error = $ok ? '' : self::clean_field( $result['error'] ?? '' );
        if ( ! $ok && '' === $error ) {
            $error = __( 'The principles review did not complete.', 'presshub-ai-editor' );
        }
        $review = [
            'status'          => $ok ? 'ok' : 'failed',
            'error'           => mb_substr( $error, 0, self::NOTE_MAX ),
            'round'           => $round,
            'at'              => $at,
            'reviewed_hash'   => $version_hash,
            'departure_count' => count( $notes ),
            'principle_labels' => array_column( $notes, 'principle' ),
            'record_id'       => (int) ( $result['record_id'] ?? 0 ),
        ];
        if ( $post_id > 0 ) {
            update_post_meta( $post_id, self::META_NOTES, $notes );
            update_post_meta( $post_id, self::META_REVIEW, $review );
        }
        return [
            'status'     => $review['status'],
            'departures' => $departures,
            'notes'      => $notes,
            'error'      => $review['error'],
            'review'     => $review,
            'record_id'  => $review['record_id'],
        ];
    }

    /**
     * Version history data for the current review: principle notes and review
     * status, carried into each draft history entry.
     */
    public static function version_data( int $post_id ): array {
        $notes  = get_post_meta( $post_id, self::META_NOTES, true );
        $review = get_post_meta( $post_id, self::META_REVIEW, true );
        if ( ! is_array( $notes ) && ! is_array( $review ) ) {
            return [];
        }
        $out = [
            'principle_notes' => is_array( $notes ) ? array_values( $notes ) : [],
        ];
        if ( is_array( $review ) ) {
            $out['principle_review'] = $review;
        }
        return $out;
    }

    /** Drop the current review from a post (manual edit invalidates it until rechecked). */
    public static function clear_for_post( int $post_id ): void {
        if ( $post_id <= 0 ) {
            return;
        }
        delete_post_meta( $post_id, self::META_NOTES );
        delete_post_meta( $post_id, self::META_REVIEW );
    }

    /**
     * What approvers see: review status and sanitized departure notes.
     *
     * @return array{reviewed:bool,status:string,failed:bool,error:string,departures:array}
     */
    public static function for_approvers( int $post_id ): array {
        $notes     = get_post_meta( $post_id, self::META_NOTES, true );
        $notes     = is_array( $notes ) ? $notes : [];
        $review    = get_post_meta( $post_id, self::META_REVIEW, true );
        $review    = is_array( $review ) ? $review : [];
        $status    = (string) ( $review['status'] ?? '' );
        $failed    = 'failed' === $status;
        $error     = $failed ? self::clean_field( $review['error'] ?? '' ) : '';
        $departures = [];
        if ( ! $failed ) {
            foreach ( $notes as $note ) {
                if ( ! is_array( $note ) ) {
                    continue;
                }
                $principle = self::clean_field( $note['principle'] ?? '' );
                $text      = self::clean_field( $note['note'] ?? '' );
                if ( '' === $principle || '' === $text ) {
                    continue;
                }
                $departures[] = [
                    'principle' => mb_substr( $principle, 0, self::PRINCIPLE_MAX ),
                    'note'      => mb_substr( $text, 0, self::NOTE_MAX ),
                ];
            }
        }
        return [
            'reviewed'   => 'ok' === $status || $failed || ! empty( $departures ),
            'status'     => '' !== $status ? $status : ( $departures ? 'ok' : '' ),
            'failed'     => $failed,
            'error'      => $error,
            'departures' => $departures,
        ];
    }

    /**
     * Parse the review model answer and enforce the departure schema.
     *
     * @param mixed $result Raw model result or WP_Error.
     * @return array{ok:bool,error:string,departures:array,warnings:string[]}
     */
    public static function parse_model_answer( $result ): array {
        if ( is_wp_error( $result ) ) {
            return [
                'ok'         => false,
                'error'      => $result->get_error_message(),
                'departures' => [],
                'warnings'   => [],
            ];
        }
        $raw = is_string( $result ) ? trim( $result ) : '';
        $decoded = json_decode( $raw, true );
        if ( ! is_array( $decoded ) ) {
            if ( preg_match( '/\{.*\}/s', $raw, $m ) ) {
                $decoded = json_decode( $m[0], true );
            }
        }
        if ( ! is_array( $decoded ) || ! array_key_exists( 'departures', $decoded ) || ! is_array( $decoded['departures'] ) ) {
            return [
                'ok'         => false,
                'error'      => __( 'The principles review response was not valid JSON with a departures list.', 'presshub-ai-editor' ),
                'departures' => [],
                'warnings'   => [],
            ];
        }
        $warnings   = [];
        $departures = [];
        foreach ( array_values( $decoded['departures'] ) as $entry ) {
            if ( ! is_array( $entry ) ) {
                $warnings[] = __( 'dropped departure entry (field: departure)', 'presshub-ai-editor' );
                continue;
            }
            $principle = self::clean_field( $entry['principle'] ?? '' );
            if ( '' === $principle ) {
                $warnings[] = __( 'dropped departure entry (field: principle)', 'presshub-ai-editor' );
                continue;
            }
            $note = self::clean_field( $entry['note'] ?? '' );
            if ( '' === $note ) {
                $warnings[] = __( 'dropped departure entry (field: note)', 'presshub-ai-editor' );
                continue;
            }
            $departures[] = [
                'principle' => mb_substr( $principle, 0, self::PRINCIPLE_MAX ),
                'note'      => mb_substr( $note, 0, self::NOTE_MAX ),
            ];
        }
        if ( count( $departures ) > self::MAX_DEPARTURES ) {
            $extra      = count( $departures ) - self::MAX_DEPARTURES;
            $departures = array_slice( $departures, 0, self::MAX_DEPARTURES );
            $warnings[] = sprintf(
                /* translators: %d: number of extra departures dropped */
                __( 'dropped %d departures beyond the limit of 6 (field: departures)', 'presshub-ai-editor' ),
                $extra
            );
        }
        return [
            'ok'         => true,
            'error'      => '',
            'departures' => $departures,
            'warnings'   => $warnings,
        ];
    }

    /** Plain text, tags and newlines removed, whitespace collapsed. */
    private static function clean_field( $value ): string {
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        $text = (string) $value;
        $text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text );
        $text = preg_replace( '/\s+/u', ' ', $text );
        return trim( (string) $text );
    }
}
