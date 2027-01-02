<?php
/**
 * PressHub_Social_Strips — data provider and shortcode for the Popular
 * (published Social Queue) and Trending (Trending in Cyprus) social media strips.
 *
 * Read by the `presshub-minimalista` theme and by the `[presshub_social_strip]`
 * shortcode. All configuration lives in PressHub → Settings → Social publishing
 * → Social media strips (`PressHub_Social_Settings_Storage`).
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_Social_Strips {

    const POPULAR_PLATFORMS  = [ 'twitter', 'facebook', 'instagram', 'tiktok', 'youtube' ];
    const TRENDING_PLATFORMS = [ 'x', 'tiktok', 'instagram', 'facebook' ];
    const PLACEMENTS         = [ 'after_header', 'after_featured', 'after_trending', 'before_footer', 'sidebar' ];
    const ORIENTATIONS       = [ 'horizontal', 'vertical' ];

    const PLATFORM_TAGS = [
        'twitter'   => '#X',
        'x'         => '#X',
        'facebook'  => '#Facebook',
        'instagram' => '#Instagram',
        'tiktok'    => '#TikTok',
        'youtube'   => '#YouTube',
    ];

    const PLATFORM_LABELS = [
        'twitter'   => 'X',
        'x'         => 'X',
        'facebook'  => 'Facebook',
        'instagram' => 'Instagram',
        'tiktok'    => 'TikTok',
        'youtube'   => 'YouTube',
    ];

    private static bool $hooks_registered = false;

    public static function register_hooks(): void {
        if ( self::$hooks_registered ) {
            return;
        }
        self::$hooks_registered = true;
        if ( function_exists( 'add_shortcode' ) ) {
            add_shortcode( 'presshub_social_strip', [ __CLASS__, 'shortcode' ] );
        }
    }

    /**
     * Read strip configuration from PressHub_Social_Settings_Storage.
     *
     * @param string $type 'popular' or 'trending'.
     * @return array{type:string,enabled:bool,title:string,platforms:string[],placement:string,orientation:string,count:int}
     */
    public static function get_config( string $type ): array {
        $type = 'trending' === $type ? 'trending' : 'popular';
        if ( class_exists( 'PressHub_Social_Settings_Storage' ) ) {
            if ( 'trending' === $type ) {
                return [
                    'type'        => 'trending',
                    'enabled'     => PressHub_Social_Settings_Storage::get_social_strip_trending_enabled(),
                    'title'       => PressHub_Social_Settings_Storage::get_social_strip_trending_title(),
                    'platforms'   => PressHub_Social_Settings_Storage::get_social_strip_trending_platforms(),
                    'placement'   => PressHub_Social_Settings_Storage::get_social_strip_trending_placement(),
                    'orientation' => PressHub_Social_Settings_Storage::get_social_strip_trending_orientation(),
                    'count'       => PressHub_Social_Settings_Storage::get_social_strip_trending_count(),
                ];
            }
            return [
                'type'        => 'popular',
                'enabled'     => PressHub_Social_Settings_Storage::get_social_strip_popular_enabled(),
                'title'       => PressHub_Social_Settings_Storage::get_social_strip_popular_title(),
                'platforms'   => PressHub_Social_Settings_Storage::get_social_strip_popular_platforms(),
                'placement'   => PressHub_Social_Settings_Storage::get_social_strip_popular_placement(),
                'orientation' => PressHub_Social_Settings_Storage::get_social_strip_popular_orientation(),
                'count'       => PressHub_Social_Settings_Storage::get_social_strip_popular_count(),
            ];
        }
        return [
            'type'        => $type,
            'enabled'     => false,
            'title'       => 'trending' === $type ? 'Trending on Social' : 'Popular on Social',
            'platforms'   => 'trending' === $type ? self::TRENDING_PLATFORMS : self::POPULAR_PLATFORMS,
            'placement'   => 'trending' === $type ? 'after_featured' : 'after_header',
            'orientation' => 'horizontal',
            'count'       => 10,
        ];
    }

    /**
     * Our own published social media posts from PressHub_Social_Queue.
     *
     * @param int|null      $limit     Max cards (1–30). Defaults to setting.
     * @param string[]|null $platforms Platform filter. Defaults to setting.
     * @return array<int,array<string,mixed>>
     */
    public static function get_popular_items( ?int $limit = null, ?array $platforms = null ): array {
        if ( ! class_exists( 'PressHub_Social_Queue' ) ) {
            return [];
        }
        $cfg       = self::get_config( 'popular' );
        $limit     = max( 1, min( 30, null === $limit ? (int) $cfg['count'] : $limit ) );
        $platforms = null === $platforms ? (array) $cfg['platforms'] : $platforms;
        $platforms = array_values( array_intersect( self::POPULAR_PLATFORMS, array_map( 'sanitize_key', $platforms ) ) );
        if ( empty( $platforms ) ) {
            return [];
        }

        $jobs = PressHub_Social_Queue::query_jobs( [
            'status'    => 'published',
            'platforms' => $platforms,
            'orderby'   => 'dispatched',
            'limit'     => max( $limit * 3, 30 ),
            'offset'    => 0,
        ] );
        if ( empty( $jobs ) ) {
            return [];
        }

        $site_name = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : 'PressHub';
        $seen      = [];
        $items     = [];
        $now       = time();

        foreach ( $jobs as $job ) {
            if ( ! is_array( $job ) || 'published' !== (string) ( $job['status'] ?? '' ) ) {
                continue;
            }
            $platform = sanitize_key( (string) ( $job['platform'] ?? '' ) );
            if ( ! in_array( $platform, $platforms, true ) ) {
                continue;
            }
            $post_id = max( 0, (int) ( $job['post_id'] ?? 0 ) );
            $ext_url = self::safe_https_url( (string) ( $job['external_post_url'] ?? '' ) );
            $dedupe  = '' !== $ext_url ? $platform . '|url|' . $ext_url : $platform . '|post|' . $post_id;
            if ( isset( $seen[ $dedupe ] ) ) {
                continue;
            }
            $seen[ $dedupe ] = true;

            $post      = ( $post_id > 0 && function_exists( 'get_post' ) ) ? get_post( $post_id ) : null;
            $permalink = ( $post_id > 0 && function_exists( 'get_permalink' ) ) ? (string) get_permalink( $post_id ) : '';
            $url       = '' !== $ext_url ? $ext_url : $permalink;
            $is_ext    = '' !== $ext_url;

            $copy_clean = self::clean_excerpt( (string) ( $job['post_copy'] ?? '' ), 140 );
            $post_title = ( $post && isset( $post->post_title ) ) ? trim( (string) $post->post_title ) : '';
            if ( '' === $post_title && $post_id > 0 && function_exists( 'get_the_title' ) ) {
                $post_title = trim( (string) get_the_title( $post_id ) );
            }
            $title = '' !== $post_title ? $post_title : self::clean_excerpt( (string) ( $job['post_copy'] ?? '' ), 90 );

            $image_url = '';
            $media_url = self::safe_media_url( (string) ( $job['media_url'] ?? '' ) );
            $media_typ = strtolower( (string) ( $job['media_type'] ?? '' ) );
            if ( '' !== $media_url && 'video' !== $media_typ && ! preg_match( '/\.(mp4|mov|webm)(\?|$)/i', $media_url ) ) {
                $image_url = $media_url;
            } elseif ( $post_id > 0 && function_exists( 'get_the_post_thumbnail_url' ) ) {
                $thumb = (string) get_the_post_thumbnail_url( $post_id, 'medium' );
                if ( '' !== $thumb ) {
                    $image_url = $thumb;
                }
            }

            $date_raw = (string) ( ( $job['dispatched_at'] ?? '' ) ?: ( $job['created_at'] ?? '' ) );
            $ts       = '' !== $date_raw ? (int) strtotime( $date_raw . ( false === strpos( $date_raw, 'UTC' ) && false === strpos( $date_raw, 'Z' ) ? ' UTC' : '' ) ) : 0;
            if ( $ts <= 0 ) {
                $ts = $now;
            }

            $comments = $post && isset( $post->comment_count ) ? max( 0, (int) $post->comment_count ) : 0;
            $age_hrs  = max( 1.0, ( $now - $ts ) / 3600.0 );
            // Higher score for linked WP post engagement + recency.
            $score    = ( $comments * 10.0 ) + ( 100.0 / pow( $age_hrs + 2.0, 0.5 ) );

            $items[] = [
                'id'               => 'popular_' . (int) ( $job['id'] ?? 0 ),
                'strip'            => 'popular',
                'platform'         => $platform,
                'platform_label'   => self::PLATFORM_LABELS[ $platform ] ?? ucfirst( $platform ),
                'tag'              => self::PLATFORM_TAGS[ $platform ] ?? ( '#' . ucfirst( $platform ) ),
                'title'            => $title,
                'excerpt'          => $copy_clean,
                'url'              => $url,
                'is_external'      => $is_ext,
                'image_url'        => $image_url,
                'author'           => $site_name,
                'date_iso'         => gmdate( 'c', $ts ),
                'date_label'       => self::format_date( $ts ),
                'timestamp'        => $ts,
                'engagement'       => $comments,
                'engagement_label' => $comments > 0 ? self::format_count( $comments ) : '',
                'score'            => $score,
            ];
        }

        usort( $items, static function ( array $a, array $b ): int {
            if ( abs( (float) $b['score'] - (float) $a['score'] ) > 0.0001 ) {
                return (float) $b['score'] <=> (float) $a['score'];
            }
            return (int) $b['timestamp'] <=> (int) $a['timestamp'];
        } );

        return array_slice( $items, 0, $limit );
    }

    /**
     * Trending social posts collected by PressHub_AI_Social_Trending.
     *
     * @param int|null      $limit     Max cards (1–30). Defaults to setting.
     * @param string[]|null $platforms Platform filter ('x','tiktok','instagram','facebook').
     * @return array<int,array<string,mixed>>
     */
    public static function get_trending_items( ?int $limit = null, ?array $platforms = null ): array {
        if ( ! class_exists( 'PressHub_AI_Social_Trending' ) ) {
            return [];
        }
        $cfg       = self::get_config( 'trending' );
        $limit     = max( 1, min( 30, null === $limit ? (int) $cfg['count'] : $limit ) );
        $platforms = null === $platforms ? (array) $cfg['platforms'] : $platforms;
        $platforms = array_values( array_intersect( self::TRENDING_PLATFORMS, array_map( 'sanitize_key', $platforms ) ) );
        if ( empty( $platforms ) ) {
            return [];
        }

        $raw_items = [];
        $post_map  = get_option( PressHub_AI_Social_Trending::OPTION_POSTS, [] );
        if ( is_array( $post_map ) && ! empty( $post_map ) ) {
            $post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_map ) ) ) );
            rsort( $post_ids );
            foreach ( array_slice( $post_ids, 0, 10 ) as $pid ) {
                $meta = get_post_meta( $pid, PressHub_AI_Social_Trending::META_ITEMS, true );
                $list = [];
                if ( is_array( $meta ) ) {
                    $list = $meta;
                } elseif ( is_string( $meta ) && '' !== trim( $meta ) ) {
                    $decoded = json_decode( $meta, true );
                    if ( ! is_array( $decoded ) ) {
                        $decoded = json_decode( stripslashes( $meta ), true );
                    }
                    if ( is_array( $decoded ) ) {
                        $list = $decoded;
                    }
                }
                foreach ( $list as $entry ) {
                    if ( is_array( $entry ) ) {
                        $raw_items[] = $entry;
                    }
                }
            }
        }

        if ( empty( $raw_items ) ) {
            $pool = get_option( PressHub_AI_Social_Trending::OPTION_BRIEFING_POOL, [] );
            if ( is_array( $pool ) ) {
                foreach ( $pool as $entry ) {
                    if ( is_array( $entry ) ) {
                        $raw_items[] = $entry;
                    }
                }
            }
        }

        if ( empty( $raw_items ) ) {
            return [];
        }

        $now     = time();
        $seen    = [];
        $items   = [];
        $img_map = get_option( PressHub_AI_Social_Trending::OPTION_IMAGES, [] );
        $img_map = is_array( $img_map ) ? $img_map : [];

        foreach ( $raw_items as $entry ) {
            $platform = sanitize_key( (string) ( $entry['platform'] ?? '' ) );
            if ( ! in_array( $platform, $platforms, true ) ) {
                continue;
            }
            $key = trim( (string) ( $entry['key'] ?? ( $platform . '_' . ( $entry['id'] ?? '' ) ) ) );
            if ( '' === $key || isset( $seen[ $key ] ) ) {
                continue;
            }
            $seen[ $key ] = true;

            $url = self::safe_https_url( (string) ( $entry['url'] ?? '' ) );
            if ( '' === $url ) {
                continue;
            }

            $image_url = '';
            $att_id    = (int) ( $img_map[ $key ] ?? 0 );
            if ( $att_id > 0 && function_exists( 'wp_get_attachment_image_url' ) ) {
                $resolved = (string) wp_get_attachment_image_url( $att_id, 'medium' );
                if ( '' !== $resolved ) {
                    $image_url = $resolved;
                }
            }
            if ( '' === $image_url ) {
                $image_url = self::safe_https_url( (string) ( $entry['thumbnail'] ?? '' ) );
            }

            $ts = (int) ( $entry['created_ts'] ?? 0 );
            if ( $ts <= 0 ) {
                $ts = $now;
            }

            $score_entry = array_merge( [
                'likes'      => 0,
                'comments'   => 0,
                'shares'     => 0,
                'views'      => 0,
                'created_ts' => $ts,
            ], $entry );
            $eng = method_exists( 'PressHub_AI_Social_Trending', 'engagement' )
                ? (int) PressHub_AI_Social_Trending::engagement( $score_entry )
                : ( (int) $score_entry['likes'] + (int) $score_entry['comments'] + (int) $score_entry['shares'] );

            $score = method_exists( 'PressHub_AI_Social_Trending', 'score' )
                ? (float) PressHub_AI_Social_Trending::score( $score_entry, $now )
                : ( (float) $eng + ( $ts / 1e7 ) );

            $author = trim( (string) ( $entry['author_name'] ?? '' ) );
            $handle = trim( (string) ( $entry['handle'] ?? '' ) );
            if ( '' === $author && '' !== $handle ) {
                $author = '@' . ltrim( $handle, '@' );
            }
            if ( '' === $author ) {
                $author = self::PLATFORM_LABELS[ $platform ] ?? ucfirst( $platform );
            }

            $text  = self::clean_excerpt( (string) ( $entry['text'] ?? '' ), 140 );
            $title = self::clean_excerpt( (string) ( $entry['text'] ?? '' ), 95 );
            if ( '' === $title ) {
                $title = $author;
            }

            $items[] = [
                'id'               => 'trending_' . preg_replace( '/[^a-zA-Z0-9_\-]/', '', $key ),
                'strip'            => 'trending',
                'platform'         => $platform,
                'platform_label'   => self::PLATFORM_LABELS[ $platform ] ?? ucfirst( $platform ),
                'tag'              => self::PLATFORM_TAGS[ $platform ] ?? ( '#' . ucfirst( $platform ) ),
                'title'            => $title,
                'excerpt'          => $text,
                'url'              => $url,
                'is_external'      => true,
                'image_url'        => $image_url,
                'author'           => $author,
                'date_iso'         => gmdate( 'c', $ts ),
                'date_label'       => self::format_date( $ts ),
                'timestamp'        => $ts,
                'engagement'       => $eng,
                'engagement_label' => $eng > 0 ? self::format_count( $eng ) : '',
                'score'            => $score,
            ];
        }

        usort( $items, static function ( array $a, array $b ): int {
            if ( abs( (float) $b['score'] - (float) $a['score'] ) > 0.0001 ) {
                return (float) $b['score'] <=> (float) $a['score'];
            }
            return (int) $b['timestamp'] <=> (int) $a['timestamp'];
        } );

        return array_slice( $items, 0, $limit );
    }

    /**
     * Enabled strips assigned to a given theme placement slot with non-empty items.
     *
     * @return array<int,array{type:string,config:array,items:array}>
     */
    public static function get_strips_for_placement( string $placement ): array {
        if ( ! in_array( $placement, self::PLACEMENTS, true ) ) {
            return [];
        }
        $out = [];
        foreach ( [ 'popular', 'trending' ] as $type ) {
            $cfg = self::get_config( $type );
            if ( empty( $cfg['enabled'] ) || $cfg['placement'] !== $placement ) {
                continue;
            }
            $items = 'trending' === $type
                ? self::get_trending_items( $cfg['count'], $cfg['platforms'] )
                : self::get_popular_items( $cfg['count'], $cfg['platforms'] );
            if ( empty( $items ) ) {
                continue;
            }
            $out[] = [
                'type'   => $type,
                'config' => $cfg,
                'items'  => $items,
            ];
        }
        return $out;
    }

    /**
     * Render a strip HTML block (shared fallback for the shortcode and theme).
     */
    public static function render_strip_html( array $strip, bool $in_sidebar = false ): string {
        $type        = 'trending' === ( $strip['type'] ?? '' ) ? 'trending' : 'popular';
        $cfg         = is_array( $strip['config'] ?? null ) ? $strip['config'] : self::get_config( $type );
        $items       = is_array( $strip['items'] ?? null ) ? $strip['items'] : [];
        if ( empty( $items ) ) {
            return '';
        }
        $orientation = in_array( ( $cfg['orientation'] ?? '' ), self::ORIENTATIONS, true ) ? (string) $cfg['orientation'] : 'horizontal';
        $title       = trim( (string) ( $cfg['title'] ?? '' ) );
        $is_vertical = 'vertical' === $orientation;
        $prev_glyph  = $is_vertical ? '&#9650;' : '&#8249;';
        $next_glyph  = $is_vertical ? '&#9660;' : '&#8250;';
        $prev_label  = $is_vertical ? __( 'Scroll up', 'presshub-ai-editor' ) : __( 'Previous posts', 'presshub-ai-editor' );
        $next_label  = $is_vertical ? __( 'Scroll down', 'presshub-ai-editor' ) : __( 'Next posts', 'presshub-ai-editor' );

        $wrap_class = 'phm-social-strip phm-social-strip--' . $orientation . ' phm-social-strip--' . $type;
        if ( $in_sidebar ) {
            $wrap_class .= ' phm-social-strip--sidebar';
        }

        $html  = '<section class="' . esc_attr( $wrap_class ) . '" data-orientation="' . esc_attr( $orientation ) . '" data-strip-type="' . esc_attr( $type ) . '">';
        $html .= $in_sidebar ? '' : '<div class="site-container">';
        if ( '' !== $title ) {
            $html .= '<div class="phm-social-strip-header">';
            $html .= '<h2 class="phm-social-strip-title">' . esc_html( $title ) . '</h2>';
            $html .= '</div>';
        }
        $html .= '<div class="phm-social-strip-viewport">';
        $html .= '<button type="button" class="phm-strip-arrow phm-strip-prev" aria-label="' . esc_attr( $prev_label ) . '" disabled="disabled" aria-disabled="true">' . $prev_glyph . '</button>';
        $html .= '<div class="phm-social-strip-track" tabindex="0">';

        foreach ( $items as $item ) {
            $url    = (string) ( $item['url'] ?? '' );
            $is_ext = ! empty( $item['is_external'] );
            $target = $is_ext ? ' target="_blank" rel="noopener noreferrer"' : '';
            $img    = (string) ( $item['image_url'] ?? '' );
            $author = (string) ( $item['author'] ?? '' );
            $tag    = (string) ( $item['tag'] ?? '' );
            $ctitle = (string) ( $item['title'] ?? '' );
            $d_iso  = (string) ( $item['date_iso'] ?? '' );
            $d_lbl  = (string) ( $item['date_label'] ?? '' );
            $eng    = (string) ( $item['engagement_label'] ?? '' );

            $html .= '<article class="phm-social-card">';
            $html .= '<div class="phm-social-card-media">';
            if ( '' !== $url ) {
                $html .= '<a class="phm-social-card-thumb" href="' . esc_url( $url ) . '"' . $target . ' tabindex="-1" aria-hidden="true">';
            } else {
                $html .= '<span class="phm-social-card-thumb">';
            }
            if ( '' !== $img ) {
                $html .= '<img src="' . esc_url( $img ) . '" alt="" loading="lazy" />';
            } else {
                $html .= '<span class="phm-social-card-placeholder"></span>';
            }
            $html .= '' !== $url ? '</a>' : '</span>';
            if ( '' !== $author ) {
                $html .= '<span class="phm-social-card-author">' . esc_html( $author ) . '</span>';
            }
            $html .= '</div>';

            $html .= '<div class="phm-social-card-body">';
            if ( '' !== $tag ) {
                $html .= '<span class="phm-social-card-tag">' . esc_html( $tag ) . '</span>';
            }
            $html .= '<h3 class="phm-social-card-title">';
            if ( '' !== $url ) {
                $html .= '<a href="' . esc_url( $url ) . '"' . $target . '>' . esc_html( $ctitle ) . '</a>';
            } else {
                $html .= esc_html( $ctitle );
            }
            $html .= '</h3>';
            $html .= '<p class="phm-social-card-meta">';
            if ( '' !== $d_lbl ) {
                $html .= '<time datetime="' . esc_attr( $d_iso ) . '">' . esc_html( $d_lbl ) . '</time>';
            }
            if ( '' !== $eng ) {
                $html .= ' <span class="phm-social-card-eng">&middot; ' . esc_html( $eng ) . '</span>';
            }
            $html .= '</p>';
            $html .= '</div>';
            $html .= '</article>';
        }

        $html .= '</div>';
        $html .= '<button type="button" class="phm-strip-arrow phm-strip-next" aria-label="' . esc_attr( $next_label ) . '">' . $next_glyph . '</button>';
        $html .= '</div>';
        $html .= $in_sidebar ? '' : '</div>';
        $html .= '</section>';

        return $html;
    }

    /**
     * Shortcode: [presshub_social_strip type="popular|trending" orientation="" count=""]
     */
    public static function shortcode( $atts = [] ): string {
        $atts = is_array( $atts ) ? $atts : [];
        $type = 'trending' === sanitize_key( (string) ( $atts['type'] ?? 'popular' ) ) ? 'trending' : 'popular';
        $cfg  = self::get_config( $type );
        if ( ! empty( $atts['orientation'] ) && in_array( sanitize_key( (string) $atts['orientation'] ), self::ORIENTATIONS, true ) ) {
            $cfg['orientation'] = sanitize_key( (string) $atts['orientation'] );
        }
        if ( isset( $atts['count'] ) && is_numeric( $atts['count'] ) ) {
            $cfg['count'] = max( 1, min( 30, (int) $atts['count'] ) );
        }
        $items = 'trending' === $type
            ? self::get_trending_items( (int) $cfg['count'], $cfg['platforms'] )
            : self::get_popular_items( (int) $cfg['count'], $cfg['platforms'] );
        if ( empty( $items ) ) {
            return '';
        }
        return self::render_strip_html( [
            'type'   => $type,
            'config' => $cfg,
            'items'  => $items,
        ], false );
    }

    private static function safe_https_url( string $url ): string {
        $url = trim( $url );
        if ( '' === $url || ! preg_match( '#^https://#i', $url ) ) {
            return '';
        }
        return function_exists( 'esc_url_raw' ) ? (string) esc_url_raw( $url ) : $url;
    }

    private static function safe_media_url( string $url ): string {
        $url = trim( $url );
        if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
            return '';
        }
        return function_exists( 'esc_url_raw' ) ? (string) esc_url_raw( $url ) : $url;
    }

    private static function clean_excerpt( string $text, int $max_chars ): string {
        $text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- unit test fallback.
        $text = preg_replace( '#https?://\S+#i', '', (string) $text );
        $text = trim( (string) preg_replace( '/\s+/u', ' ', (string) $text ) );
        if ( '' === $text ) {
            return '';
        }
        if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
            if ( mb_strlen( $text, 'UTF-8' ) > $max_chars ) {
                return rtrim( mb_substr( $text, 0, $max_chars - 1, 'UTF-8' ) ) . '…';
            }
            return $text;
        }
        if ( preg_match_all( '/./us', $text, $chars ) && isset( $chars[0] ) && count( $chars[0] ) > $max_chars ) {
            return rtrim( implode( '', array_slice( $chars[0], 0, $max_chars - 1 ) ) ) . '…';
        }
        return $text;
    }

    private static function format_date( int $ts ): string {
        if ( function_exists( 'wp_date' ) ) {
            return (string) wp_date( 'd.m.Y H:i', $ts );
        }
        return gmdate( 'd.m.Y H:i', $ts );
    }

    private static function format_count( int $n ): string {
        if ( $n >= 1000000 ) {
            return round( $n / 1000000, 1 ) . 'M';
        }
        if ( $n >= 1000 ) {
            return round( $n / 1000, 1 ) . 'K';
        }
        return (string) $n;
    }
}
