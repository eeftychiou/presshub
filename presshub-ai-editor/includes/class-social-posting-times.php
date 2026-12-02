<?php
/**
 * Posting times for social jobs (2.97.0).
 *
 * Every job that enters the queue goes through adjust() first:
 *
 * - Posting Hours: a job due outside the site's posting hours (site time zone, default
 *   07:00 to 23:00) waits until they open, on every platform. Overnight articles and
 *   overnight roundups go out in the morning instead of at 03:00.
 * - Gap Between Posts: on the video accounts (TikTok, Instagram, YouTube) a job that would
 *   go out within this many minutes of another post on the same account slides to that
 *   post's time plus the gap, so posts do not crowd each other out of the feed.
 *
 * evening_time() moves a podcast's last TikTok story post (and its YouTube Short) from the
 * late afternoon to the Evening Story Post hour, so the evening peak gets a video.
 *
 * @package presshub-ai-editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_Social_Posting_Times {

    /** Accounts that get the gap: the video platforms, one feed per account. */
    public const GAP_PLATFORMS = [ 'tiktok', 'instagram', 'youtube' ];

    /** A story post due from this local hour on can be moved to the evening. */
    public const EVENING_FROM_HOUR = 15;

    /** Jobs that hold a place on an account's feed. */
    private const LIVE_STATUSES = [ 'pending', 'processing', 'published' ];

    /**
     * The time a new job should go out, as a UTC 'Y-m-d H:i:s'.
     *
     * @param string     $platform     Job platform.
     * @param string     $scheduled_at UTC 'Y-m-d H:i:s' the caller asked for.
     * @param array|null $metadata     Job metadata (a test render is never moved).
     */
    public static function adjust( string $platform, string $scheduled_at, ?array $metadata = null ): string {
        if ( ! empty( $metadata[ PressHub_Social_TikTok_Shorts::JOB_META_KEY ]['test'] ) ) {
            return $scheduled_at;
        }
        $at = strtotime( $scheduled_at . ' UTC' );
        if ( false === $at ) {
            return $scheduled_at;
        }
        $orig = $at;
        $at   = self::into_hours( $at );

        $gap = PressHub_Social_Settings_Storage::get_posting_gap_minutes() * 60;
        if ( $gap > 0 && in_array( $platform, self::GAP_PLATFORMS, true ) ) {
            $taken = self::taken_times( $platform, $at - $gap );
            // Slide past every post closer than the gap; each move can only go later, so
            // this ends after at most one pass per post.
            for ( $i = 0, $n = count( $taken ); $i <= $n; $i++ ) {
                $clash = null;
                foreach ( $taken as $t ) {
                    if ( abs( $t - $at ) < $gap ) {
                        $clash = max( $clash ?? $t, $t );
                    }
                }
                if ( null === $clash ) {
                    break;
                }
                $at = self::into_hours( $clash + $gap );
            }
        }

        if ( $at !== $orig && class_exists( 'PressHub_Social_Logger' ) ) {
            PressHub_Social_Logger::info( sprintf( 'Posting times: a %s job asked for %s goes out at %s (posting hours or gap between posts).', $platform, $scheduled_at, gmdate( 'Y-m-d H:i:s', $at ) ) );
        }
        return gmdate( 'Y-m-d H:i:s', $at );
    }

    /**
     * $ts, or the next time the posting hours open when $ts falls outside them.
     * From and Until are local hours; Until is not included; equal hours mean no limit.
     */
    public static function into_hours( int $ts ): int {
        $from  = PressHub_Social_Settings_Storage::get_posting_hours_from();
        $until = PressHub_Social_Settings_Storage::get_posting_hours_until();
        if ( $from === $until ) {
            return $ts;
        }
        $local = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( self::timezone() );
        $hour  = (int) $local->format( 'G' );
        $open  = $from < $until ? ( $hour >= $from && $hour < $until ) : ( $hour >= $from || $hour < $until );
        if ( $open ) {
            return $ts;
        }
        $start = $local->setTime( $from, 0, 0 );
        if ( $start->getTimestamp() <= $ts ) {
            $start = $start->modify( '+1 day' );
        }
        return $start->getTimestamp();
    }

    /**
     * The evening slot for a story post due at $ts: the Evening Story Post hour of the same
     * local day when $ts falls between EVENING_FROM_HOUR and that hour, else $ts.
     */
    public static function evening_time( int $ts ): int {
        $hour = PressHub_Social_Settings_Storage::get_evening_story_hour();
        if ( $hour <= self::EVENING_FROM_HOUR ) {
            return $ts;
        }
        $local = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( self::timezone() );
        $now_h = (int) $local->format( 'G' );
        if ( $now_h < self::EVENING_FROM_HOUR || $now_h >= $hour ) {
            return $ts;
        }
        $evening = $local->setTime( $hour, 0, 0 )->getTimestamp();
        // An evening hour outside the posting hours would push the post to the next
        // morning, which is worse than leaving it in the afternoon.
        if ( self::into_hours( $evening ) !== $evening ) {
            return $ts;
        }
        return $evening;
    }

    /**
     * Unix times of the posts on $platform from $since on: when they went out, or when
     * they are due.
     *
     * @return int[]
     */
    private static function taken_times( string $platform, int $since ): array {
        $jobs  = PressHub_Social_Queue::query_jobs( [
            'platform' => $platform,
            'statuses' => self::LIVE_STATUSES,
            'since'    => gmdate( 'Y-m-d H:i:s', $since ),
            'limit'    => 200,
        ] );
        $times = [];
        foreach ( $jobs as $job ) {
            $when = (string) ( ( $job['dispatched_at'] ?? '' ) ?: ( $job['scheduled_at'] ?? '' ) );
            $t    = '' !== $when ? strtotime( $when . ' UTC' ) : false;
            if ( false !== $t ) {
                $times[] = (int) $t;
            }
        }
        return $times;
    }

    /**
     * A queue time (stored as UTC 'Y-m-d H:i:s') shown in the site time zone, with the zone
     * named, e.g. "2026-12-01 07:19 EET". The queue stores UTC; showing it bare read as
     * posts going out two hours early.
     */
    public static function local_label( string $utc ): string {
        $ts = '' !== trim( $utc ) ? strtotime( $utc . ' UTC' ) : false;
        if ( false === $ts ) {
            return $utc;
        }
        $local = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( self::timezone() );
        $abbr  = $local->format( 'T' );
        // Offset zones ("+02:00") have no abbreviation; PHP prints the offset itself then.
        $zone  = preg_match( '/^[A-Za-z]+$/', $abbr ) ? $abbr : 'UTC' . $local->format( 'P' );
        return $local->format( 'Y-m-d H:i' ) . ' ' . $zone;
    }

    /** The site time zone (WordPress setting), UTC when it cannot be read. */
    public static function timezone(): DateTimeZone {
        if ( function_exists( 'wp_timezone' ) ) {
            return wp_timezone();
        }
        $offset = (float) ( function_exists( 'get_option' ) ? get_option( 'gmt_offset', 0 ) : 0 );
        $secs   = (int) round( $offset * 3600 );
        if ( 0 === $secs ) {
            return new DateTimeZone( 'UTC' );
        }
        return new DateTimeZone( sprintf( '%s%02d:%02d', $secs < 0 ? '-' : '+', intdiv( abs( $secs ), 3600 ), intdiv( abs( $secs ) % 3600, 60 ) ) );
    }
}
