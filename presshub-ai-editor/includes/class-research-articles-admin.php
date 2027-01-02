<?php
/**
 * PressHub_AI_Research_Articles_Admin — dedicated PressHub -> Research articles
 * submenu and editorial workbench.
 *
 * Lists every attempted research article (daily run-state topics, including
 * pre-post failures and save-halted topics, plus older research posts whose run
 * state was pruned) and provides a 5-tab workbench (Review & Feedback, Stage
 * Timeline, Revisions & Diff, Sources & Evidence, Approval Emails) with direct
 * signed-in approver controls.
 *
 * No WordPress settings are added or edited here; links read-only to
 * Settings -> Daily Briefing -> Research articles. Uses memory-safe
 * PressHub_AI_Journalist_History::history_light() queries everywhere.
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Research_Articles_Admin {

    const PAGE_SLUG         = 'presshub-ai-research-articles';
    const STYLE_HANDLE      = 'presshub-research-articles-admin';
    const COMMISSION_ACTION = 'presshub_ai_research_articles_commission';

    const BUCKETS          = [ 'all', 'needs_action', 'in_progress', 'attention', 'published', 'dropped' ];
    const TABS             = [ 'review', 'timeline', 'revisions', 'sources', 'mail' ];
    const ACTORS           = [ 'all', 'orchestrator', 'editors', 'qa' ];
    const LIST_PER_PAGE    = 25;
    const TIMELINE_PER_PAGE = 50;

    private static bool $hooks_registered = false;

    /** @var array<int,array> Pending questions keyed by post_id (one query per request). */
    private static array $pending_by_post = [];

    /** @var array<string,array> Pending questions for pre-post topics keyed by date:sanitized-slug. */
    private static array $pending_by_topic = [];

    /** @var array<int,array> Light post rows (ID, title, status — never post_content) primed for the list. */
    private static array $light_posts = [];

    public static function register_hooks(): void {
        if ( self::$hooks_registered || ! function_exists( 'add_action' ) ) {
            return;
        }
        self::$hooks_registered = true;
        add_action( 'admin_menu', [ __CLASS__, 'add_admin_menu' ] );
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
        add_action( 'admin_post_' . self::COMMISSION_ACTION, [ __CLASS__, 'handle_commission' ] );
        add_action( 'admin_post_presshub_ra_live_configure', [ __CLASS__, 'handle_live_configure' ] );
        add_action( 'admin_post_presshub_ra_live_check_now', [ __CLASS__, 'handle_live_check_now' ] );
        add_action( 'admin_post_presshub_ra_live_approve_update', [ __CLASS__, 'handle_live_approve_update' ] );
        add_action( 'admin_post_presshub_ra_live_discard_update', [ __CLASS__, 'handle_live_discard_update' ] );
    }

    public static function add_admin_menu(): void {
        if ( ! function_exists( 'add_submenu_page' ) ) {
            return;
        }
        $parent = class_exists( 'PressHub_Admin_Menu' ) ? PressHub_Admin_Menu::PARENT : 'presshub-ai-briefing-hub';
        add_submenu_page(
            $parent,
            class_exists( 'PressHub_Admin_Menu' )
                ? PressHub_Admin_Menu::page_title( __( 'Research articles', 'presshub-ai-editor' ) )
                : __( 'PressHub — Research articles', 'presshub-ai-editor' ),
            __( 'Research articles', 'presshub-ai-editor' ),
            PressHub_Capabilities::briefing(),
            self::PAGE_SLUG,
            [ __CLASS__, 'render_page' ]
        );
    }

    public static function enqueue_assets( $hook ): void {
        if ( ! class_exists( 'PressHub_Admin_Menu' ) || ! PressHub_Admin_Menu::is_page_hook( (string) $hook, self::PAGE_SLUG ) ) {
            return;
        }
        if ( ! self::can_view() || ! function_exists( 'wp_enqueue_style' ) ) {
            return;
        }
        $url = defined( 'PRESSHUB_AI_URL' ) ? PRESSHUB_AI_URL : '';
        $ver = defined( 'PRESSHUB_AI_VERSION' ) ? PRESSHUB_AI_VERSION : '1.0.0';
        wp_enqueue_style( self::STYLE_HANDLE, $url . 'assets/css/research-articles-admin.css', [], $ver );
    }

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

    public static function article_url( int $post_id, string $tab = 'review', array $extra = [] ): string {
        $args = array_merge( [ 'post_id' => max( 0, $post_id ) ], $extra );
        if ( '' !== $tab && 'review' !== $tab ) {
            $args['tab'] = sanitize_key( $tab );
        }
        return self::url( $args );
    }

    public static function topic_url( string $date, string $slug, string $tab = 'review', array $extra = [] ): string {
        $args = array_merge( [ 'date' => $date, 'slug' => $slug ], $extra );
        if ( '' !== $tab && 'review' !== $tab ) {
            $args['tab'] = sanitize_key( $tab );
        }
        return self::url( $args );
    }

    private static function can_view(): bool {
        return function_exists( 'current_user_can' ) && current_user_can( PressHub_Capabilities::briefing() );
    }

    private static function is_active_approver( int $user_id ): bool {
        if ( $user_id <= 0 || ! class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
            return false;
        }
        return in_array( $user_id, PressHub_AI_Journalist_Approval::active_approvers(), true );
    }

    private static function settings_url(): string {
        if ( class_exists( 'PressHub_Settings_Sections' ) ) {
            return PressHub_Settings_Sections::url( 'daily-briefing', 'briefing-research' );
        }
        return admin_url( 'admin.php?page=presshub-ai&section=daily-briefing#briefing-research' );
    }

    private static function lessons_url(): string {
        if ( class_exists( 'PressHub_AI_Research_Lessons' ) ) {
            return PressHub_AI_Research_Lessons::url();
        }
        return admin_url( 'admin.php?page=presshub-ai-research-lessons' );
    }

    // ------------------------------------------------------------------
    // Commission new article handler.
    // ------------------------------------------------------------------

    public static function handle_commission(): void {
        if ( ! self::can_view() ) {
            wp_die( esc_html__( 'You are not allowed to commission research articles.', 'presshub-ai-editor' ), 403 );
        }
        check_admin_referer( self::COMMISSION_ACTION );
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified above.
        $title        = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['title'] ) ) : '';
        $instructions = isset( $_POST['instructions'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['instructions'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        if ( ! self::is_active_approver( $user_id ) ) {
            wp_die( esc_html__( 'Only a configured Research approver can commission a research article.', 'presshub-ai-editor' ), 403 );
        }
        if ( ! class_exists( 'PressHub_AI_Research_Articles' ) ) {
            wp_safe_redirect( self::url( [ 'ph_ra_error' => rawurlencode( __( 'Research articles module is unavailable.', 'presshub-ai-editor' ) ) ] ) );
            exit;
        }
        if ( '' === trim( $title ) && '' === trim( $instructions ) ) {
            wp_safe_redirect( self::url( [ 'ph_ra_error' => rawurlencode( __( 'A new article request needs a topic title or instructions.', 'presshub-ai-editor' ) ) ] ) );
            exit;
        }
        $today_state = PressHub_AI_Research_Articles::get_run_state( PressHub_AI_Research_Articles::today() );
        $norm_title  = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $title ), 'UTF-8' ) : strtolower( trim( $title ) );
        if ( '' !== $norm_title && is_array( $today_state ) ) {
            foreach ( (array) ( $today_state['topics'] ?? [] ) as $existing_topic ) {
                if ( ! is_array( $existing_topic ) ) {
                    continue;
                }
                $existing_title = trim( (string) ( $existing_topic['title'] ?? '' ) );
                $norm_existing  = function_exists( 'mb_strtolower' ) ? mb_strtolower( $existing_title, 'UTF-8' ) : strtolower( $existing_title );
                if ( '' !== $norm_existing && $norm_existing === $norm_title ) {
                    wp_safe_redirect( self::url( [ 'ph_ra_error' => rawurlencode( __( 'A research article with this title is already queued for today.', 'presshub-ai-editor' ) ) ] ) );
                    exit;
                }
            }
        }
        $commission_args = [
            'title'        => $title,
            'instructions' => $instructions,
            'approver_id'  => $user_id,
            'via'          => 'workbench',
        ];
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified above.
        if ( ! empty( $_POST['live_enabled'] ) ) {
            $commission_args['live_story'] = [
                'enabled'        => true,
                'format'         => isset( $_POST['live_format'] ) ? sanitize_key( wp_unslash( (string) $_POST['live_format'] ) ) : 'timeline',
                'approval_mode'  => isset( $_POST['live_approval_mode'] ) ? sanitize_key( wp_unslash( (string) $_POST['live_approval_mode'] ) ) : 'approval',
                'interval_hours' => isset( $_POST['live_interval_hours'] ) ? (int) $_POST['live_interval_hours'] : 4,
                'keywords'       => isset( $_POST['live_keywords'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['live_keywords'] ) ) : '',
            ];
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $result = PressHub_AI_Research_Articles::enqueue_editor_topic( $commission_args );
        if ( is_wp_error( $result ) ) {
            wp_safe_redirect( self::url( [ 'ph_ra_error' => rawurlencode( $result->get_error_message() ) ] ) );
            exit;
        }
        $post_id = (int) ( $result['post_id'] ?? 0 );
        if ( class_exists( 'PressHub_AI_Audit_Logger' ) ) {
            PressHub_AI_Audit_Logger::log( 'research_articles_commissioned', 'research_article', (string) $post_id, [
                'post_id' => $post_id,
                'date'    => (string) ( $result['date'] ?? '' ),
                'slug'    => (string) ( $result['slug'] ?? '' ),
                'user_id' => $user_id,
                'via'     => 'workbench',
            ] );
        }
        if ( $post_id > 0 ) {
            wp_safe_redirect( self::article_url( $post_id, 'review', [ 'ph_ra_notice' => 'commissioned' ] ) );
            exit;
        }
        wp_safe_redirect( self::url( [ 'ph_ra_notice' => 'commissioned' ] ) );
        exit;
    }

    // ------------------------------------------------------------------
    // Data aggregation across daily run states and older research posts.
    // ------------------------------------------------------------------

    /** Load all pending questions once and index them by post_id and by pre-post topic (date:slug). */
    private static function prime_pending_questions(): void {
        self::$pending_by_post  = [];
        self::$pending_by_topic = [];
        if ( ! class_exists( 'PressHub_AI_Journalist_Questions' ) ) {
            return;
        }
        $rows = PressHub_AI_Journalist_Questions::get_pending( 0 );
        foreach ( (array) $rows as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $pid = (int) ( $row['post_id'] ?? 0 );
            if ( $pid > 0 ) {
                self::$pending_by_post[ $pid ][] = $row;
                continue;
            }
            $date = (string) ( $row['date'] ?? '' );
            $slug = sanitize_title( (string) ( $row['topic_key'] ?? '' ) );
            if ( '' !== $date && '' !== $slug ) {
                self::$pending_by_topic[ $date . ':' . $slug ][] = $row;
            }
        }
    }

    private static function pending_questions_for( int $post_id, string $date, string $slug ): array {
        $out = $post_id > 0 ? ( self::$pending_by_post[ $post_id ] ?? [] ) : [];
        $key = $date . ':' . sanitize_title( $slug );
        if ( '' !== $slug && isset( self::$pending_by_topic[ $key ] ) ) {
            $out = array_merge( $out, self::$pending_by_topic[ $key ] );
        }
        return $out;
    }

    /**
     * Collect all attempted research articles across daily run-state options
     * and existing WordPress posts carrying `_presshub_research_article_date`.
     *
     * @param array{bucket?:string,date?:string,s?:string} $filters Optional filters.
     * @return array<int,array>
     */
    public static function collect_articles( array $filters = [] ): array {
        $items    = [];
        $by_post  = [];
        $by_topic = [];
        $today    = class_exists( 'PressHub_AI_Research_Articles' ) ? PressHub_AI_Research_Articles::today() : gmdate( 'Y-m-d' );
        $date_f   = trim( (string) ( $filters['date'] ?? '' ) );
        if ( '' !== $date_f && 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_f ) ) {
            $date_f = '';
        }
        $dates    = get_option( class_exists( 'PressHub_AI_Research_Articles' ) ? PressHub_AI_Research_Articles::RUN_INDEX : 'presshub_ai_research_articles_runs', [] );
        $dates    = is_array( $dates ) ? array_map( 'strval', $dates ) : [];
        if ( ! in_array( $today, $dates, true ) ) {
            $dates[] = $today;
        }
        if ( '' !== $date_f && ! in_array( $date_f, $dates, true ) ) {
            $dates[] = $date_f;
        }
        $dates = array_values( array_unique( array_filter( $dates, static function ( $d ) {
            return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d );
        } ) ) );

        self::prime_pending_questions();

        $source_ids = [];
        $run_topics = [];
        if ( class_exists( 'PressHub_AI_Research_Articles' ) ) {
            foreach ( $dates as $date ) {
                if ( '' !== $date_f && $date !== $date_f ) {
                    continue;
                }
                $state = PressHub_AI_Research_Articles::get_run_state( $date );
                if ( ! is_array( $state ) || empty( $state['topics'] ) ) {
                    continue;
                }
                foreach ( (array) $state['topics'] as $topic ) {
                    if ( ! is_array( $topic ) ) {
                        continue;
                    }
                    $slug    = (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) );
                    $post_id = (int) ( $topic['post_id'] ?? 0 );
                    if ( $post_id > 0 ) {
                        $source_ids[] = $post_id;
                    }
                    $run_topics[] = [ 'date' => $date, 'slug' => $slug, 'post_id' => $post_id, 'topic' => $topic ];
                }
            }
        }

        $post_ids = [];
        if ( function_exists( 'get_posts' ) ) {
            $args = [
                'post_type'        => 'post',
                'post_status'      => [ 'publish', 'future', 'pending', 'draft', 'private' ],
                'posts_per_page'   => -1,
                'fields'           => 'ids',
                'no_found_rows'    => true,
                'suppress_filters' => false,
                'meta_key'         => '_presshub_research_article_date', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- research posts only; light rows and one meta cache batch below.
                'orderby'          => 'meta_value',
                'order'            => 'DESC',
            ];
            if ( '' !== $date_f ) {
                $args['meta_query'] = [ [ 'key' => '_presshub_research_article_date', 'value' => $date_f ] ]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- exact day filter.
            }
            $posts = get_posts( $args );
            foreach ( (array) $posts as $p ) {
                $pid = is_object( $p ) ? (int) ( $p->ID ?? 0 ) : (int) $p;
                if ( $pid <= 0 || in_array( $pid, $post_ids, true ) ) {
                    continue;
                }
                $post_ids[] = $pid;
            }
        }
        $all_ids = array_values( array_unique( array_merge( $source_ids, $post_ids ) ) );
        if ( $all_ids && function_exists( 'update_meta_cache' ) ) {
            update_meta_cache( 'post', $all_ids );
        }
        self::prime_light_posts( $all_ids );

        foreach ( $run_topics as $rt ) {
            $date    = (string) $rt['date'];
            $slug    = (string) $rt['slug'];
            $post_id = (int) $rt['post_id'];
            $item    = self::build_item( $date, $slug, $post_id, (array) $rt['topic'] );
            $idx     = count( $items );
            $items[] = $item;
            if ( $post_id > 0 ) {
                $by_post[ $post_id ] = $idx;
            }
            if ( '' !== $slug ) {
                $by_topic[ $date . ':' . sanitize_title( $slug ) ] = $idx;
            }
        }

        foreach ( $post_ids as $pid ) {
            if ( isset( $by_post[ $pid ] ) ) {
                continue;
            }
            if ( ! isset( self::$light_posts[ $pid ] ) ) {
                continue;
            }
            $pdate = (string) get_post_meta( $pid, '_presshub_research_article_date', true );
            if ( '' === $pdate ) {
                continue;
            }
            if ( '' !== $date_f && $pdate !== $date_f ) {
                continue;
            }
            $light_status = isset( self::$light_posts[ $pid ]['post_status'] ) ? (string) self::$light_posts[ $pid ]['post_status'] : '';
            if ( 'trash' === $light_status ) {
                continue;
            }
            $pslug = (string) get_post_meta( $pid, '_presshub_research_article_topic_key', true );
            $tkey  = '' !== $pslug ? $pdate . ':' . sanitize_title( $pslug ) : '';
            if ( '' !== $tkey && isset( $by_topic[ $tkey ] ) ) {
                $idx = $by_topic[ $tkey ];
                $items[ $idx ] = self::build_item( $pdate, $pslug, $pid, $items[ $idx ]['topic'] );
                $by_post[ $pid ] = $idx;
                continue;
            }
            $item    = self::build_item( $pdate, $pslug, $pid, [] );
            $idx     = count( $items );
            $items[] = $item;
            $by_post[ $pid ] = $idx;
        }

        usort( $items, static function ( array $a, array $b ): int {
            $dc = strcmp( (string) $b['date'], (string) $a['date'] );
            if ( 0 !== $dc ) {
                return $dc;
            }
            $pc = (int) $b['post_id'] <=> (int) $a['post_id'];
            if ( 0 !== $pc ) {
                return $pc;
            }
            return strcmp( (string) $a['title'], (string) $b['title'] );
        } );

        $bucket = sanitize_key( (string) ( $filters['bucket'] ?? 'all' ) );
        $search = trim( (string) ( $filters['s'] ?? '' ) );
        if ( '' === $bucket ) {
            $bucket = 'all';
        }
        if ( 'all' === $bucket && '' === $date_f && '' === $search ) {
            return $items;
        }
        $needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( $search, 'UTF-8' ) : strtolower( $search );
        return array_values( array_filter( $items, static function ( array $it ) use ( $bucket, $date_f, $needle ): bool {
            if ( 'all' !== $bucket && (string) $it['bucket'] !== $bucket ) {
                return false;
            }
            if ( '' !== $date_f && (string) $it['date'] !== $date_f ) {
                return false;
            }
            if ( '' !== $needle ) {
                $hay = (string) $it['title'] . ' ' . (string) $it['slug'];
                $hay = function_exists( 'mb_strtolower' ) ? mb_strtolower( $hay, 'UTF-8' ) : strtolower( $hay );
                if ( false === strpos( $hay, $needle ) ) {
                    return false;
                }
            }
            return true;
        } ) );
    }

    /**
     * Prime only ID/title/status for all listed research posts (no post_content).
     * Uses a direct posts-table query in WordPress; falls back to get_post in minimal test stubs.
     */
    private static function prime_light_posts( array $post_ids ): void {
        global $wpdb;
        self::$light_posts = [];
        if ( empty( $post_ids ) ) {
            return;
        }
        if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->posts ) && method_exists( $wpdb, 'get_results' ) && method_exists( $wpdb, 'prepare' ) ) {
            $in   = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
            $sql  = $wpdb->prepare( "SELECT ID, post_title, post_status FROM {$wpdb->posts} WHERE ID IN ({$in})", ...$post_ids ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table from wpdb prefix, IDs placeholdered.
            $rows = (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL prepared above.
            foreach ( $rows as $row ) {
                if ( ! is_array( $row ) || empty( $row['ID'] ) ) {
                    continue;
                }
                self::$light_posts[ (int) $row['ID'] ] = [
                    'ID'          => (int) $row['ID'],
                    'post_title'  => (string) ( $row['post_title'] ?? '' ),
                    'post_status' => (string) ( $row['post_status'] ?? '' ),
                ];
            }
        }
        foreach ( $post_ids as $pid ) {
            $pid = (int) $pid;
            if ( $pid <= 0 || isset( self::$light_posts[ $pid ] ) ) {
                continue;
            }
            $post = get_post( $pid );
            if ( $post ) {
                self::$light_posts[ $pid ] = [
                    'ID'          => $pid,
                    'post_title'  => (string) ( $post->post_title ?? '' ),
                    'post_status' => (string) ( $post->post_status ?? '' ),
                ];
            }
        }
    }

    private static function build_item( string $date, string $slug, int $post_id, array $topic ): array {
        $post = null;
        if ( $post_id > 0 ) {
            if ( isset( self::$light_posts[ $post_id ] ) ) {
                $post = (object) self::$light_posts[ $post_id ];
            } else {
                $post = get_post( $post_id );
            }
        }
        $post_status    = $post ? (string) ( $post->post_status ?? '' ) : '';
        $marker         = $post_id > 0 ? (string) get_post_meta( $post_id, '_presshub_journalist_team_state', true ) : '';
        $approval_state = ( $post_id > 0 && class_exists( 'PressHub_AI_Journalist_Approval' ) )
            ? PressHub_AI_Journalist_Approval::get_state( $post_id )
            : [];
        $ap_status      = (string) ( $approval_state['approval_state'] ?? '' );
        $ap_round       = (int) ( $approval_state['round'] ?? 0 );
        $tstatus        = (string) ( $topic['status'] ?? '' );
        $halted         = ( 'pending' === $tstatus && '' !== $slug && class_exists( 'PressHub_AI_Research_Articles' ) && PressHub_AI_Research_Articles::is_topic_save_halted( $date, $slug ) );
        $pending_qs     = self::pending_questions_for( $post_id, $date, $slug );
        $q_count        = count( $pending_qs );
        $usage          = $post_id > 0 ? get_post_meta( $post_id, '_presshub_research_orchestrator_usage', true ) : [];
        $usage          = is_array( $usage ) ? $usage : [];
        $warnings       = $post_id > 0 ? (array) get_post_meta( $post_id, '_presshub_research_article_warnings', true ) : [];
        $warnings       = array_values( array_filter( array_map( 'strval', $warnings ), 'strlen' ) );
        $principles     = ( $post_id > 0 && class_exists( 'PressHub_AI_Research_Principles' ) )
            ? PressHub_AI_Research_Principles::for_approvers( $post_id )
            : [];
        $dep_count      = ( ! empty( $principles['departures'] ) && is_array( $principles['departures'] ) ) ? count( $principles['departures'] ) : 0;

        $title = '';
        if ( $post && '' !== trim( (string) ( $post->post_title ?? '' ) ) ) {
            $title = (string) $post->post_title;
        } elseif ( ! empty( $topic['title'] ) ) {
            $title = (string) $topic['title'];
        } elseif ( '' !== $slug ) {
            $title = $slug;
        } else {
            $title = $post_id > 0 ? '#' . $post_id : __( 'Untitled topic', 'presshub-ai-editor' );
        }

        // Normalized status key + bucket.
        if ( $halted ) {
            $status_key = 'save_state_halted';
            $bucket     = 'attention';
        } elseif ( 'dropped' === $tstatus ) {
            $status_key = 'dropped';
            $bucket     = 'dropped';
        } elseif ( 'publish' === $post_status || 'published' === $marker || 'published' === $ap_status ) {
            $status_key = 'published';
            $bucket     = 'published';
        } elseif ( 'future' === $post_status || 'scheduled' === $marker || 'scheduled' === $ap_status ) {
            $status_key = 'scheduled';
            $bucket     = 'published';
        } elseif ( 'held' === $marker || 'held_qa' === $ap_status || 'held' === $tstatus ) {
            $status_key = 'held';
            $bucket     = 'attention';
        } elseif ( 'failed' === $tstatus ) {
            $status_key = 'failed';
            $bucket     = 'attention';
        } elseif ( $q_count > 0 || 'waiting_question' === $tstatus ) {
            $status_key = 'waiting_question';
            $bucket     = 'needs_action';
        } elseif ( 'awaiting_approval' === $ap_status || 'awaiting_approval' === $marker ) {
            $status_key = 'awaiting_approval';
            $bucket     = 'needs_action';
        } elseif ( 'comments_open' === $ap_status || 'comments_open' === $marker ) {
            $status_key = 'comments_open';
            $bucket     = 'in_progress';
        } elseif ( 'corrected_pending_gate' === $ap_status || 'corrected_pending_gate' === $marker ) {
            $status_key = 'corrected_pending_gate';
            $bucket     = 'in_progress';
        } elseif ( 'expired' === $ap_status ) {
            $status_key = 'expired';
            $bucket     = 'attention';
        } elseif ( 'pending' === $tstatus || 'draft' === $marker || 'fallback' === $marker ) {
            $status_key = '' !== $tstatus ? $tstatus : 'draft';
            $bucket     = 'in_progress';
        } elseif ( 'finalised' === $marker || 'done' === $tstatus ) {
            $status_key = 'finalised';
            $bucket     = 'published';
        } else {
            $status_key = '' !== $tstatus ? $tstatus : ( '' !== $marker ? $marker : 'pending' );
            $bucket     = 'in_progress';
        }

        $has_stats    = ! empty( $topic['source_stats'] ) || ( $post_id > 0 && ! empty( get_post_meta( $post_id, '_presshub_research_article_sources', true ) ) );
        $has_orch     = ! empty( $usage ) || (int) ( $usage['article_turns'] ?? 0 ) > 0;
        $stages       = self::compute_stages( $status_key, $post_id, $has_stats, $has_orch );
        $error        = trim( (string) ( $topic['error'] ?? ( $approval_state['error'] ?? '' ) ) );
        $attempts     = (int) ( $topic['attempts'] ?? 0 );
        $url          = $post_id > 0 ? self::article_url( $post_id ) : self::topic_url( $date, $slug );

        return [
            'date'             => $date,
            'slug'             => $slug,
            'post_id'          => $post_id,
            'title'            => $title,
            'status_key'       => $status_key,
            'status_label'     => self::status_label( $status_key ),
            'bucket'           => $bucket,
            'post_status'      => $post_status,
            'marker'           => $marker,
            'approval_state'   => $ap_status,
            'approval_round'   => $ap_round,
            'pending_q_count'  => $q_count,
            'halted'           => $halted,
            'attempts'         => $attempts,
            'error'            => $error,
            'turns'            => (int) ( $usage['article_turns'] ?? 0 ),
            'cost_usd'         => (float) ( $usage['cost_article_usd'] ?? 0.0 ),
            'warnings_count'   => count( $warnings ),
            'departures_count' => $dep_count,
            'stages'           => $stages,
            'topic'            => $topic,
            'url'              => $url,
        ];
    }

    private static function compute_stages( string $status_key, int $post_id, bool $has_stats, bool $has_orch ): array {
        $order = [
            'topic'        => __( 'Topic', 'presshub-ai-editor' ),
            'evidence'     => __( 'Evidence', 'presshub-ai-editor' ),
            'orchestrator' => __( 'Orchestrator', 'presshub-ai-editor' ),
            'draft_qa'     => __( 'Draft & QA', 'presshub-ai-editor' ),
            'approval'     => __( 'Approval', 'presshub-ai-editor' ),
            'published'    => __( 'Published', 'presshub-ai-editor' ),
        ];
        $reached = 0; // index 0..5 currently active; < reached is done
        $state   = 'active';
        if ( in_array( $status_key, [ 'published', 'scheduled', 'finalised' ], true ) ) {
            $reached = 6;
        } elseif ( in_array( $status_key, [ 'awaiting_approval', 'comments_open', 'corrected_pending_gate', 'expired' ], true ) ) {
            $reached = 4;
            if ( 'expired' === $status_key ) {
                $state = 'alert';
            }
        } elseif ( 'held' === $status_key ) {
            $reached = 3;
            $state   = 'alert';
        } elseif ( in_array( $status_key, [ 'waiting_question', 'draft', 'fallback' ], true ) ) {
            $reached = $has_orch ? 2 : ( $has_stats ? 1 : 0 );
            if ( 'waiting_question' === $status_key ) {
                $state = 'warn';
            }
        } elseif ( in_array( $status_key, [ 'failed', 'save_state_halted' ], true ) ) {
            $reached = $post_id > 0 ? ( $has_orch ? 2 : ( $has_stats ? 1 : 0 ) ) : 0;
            $state   = 'alert';
        } elseif ( 'dropped' === $status_key ) {
            $reached = $has_orch ? 2 : ( $has_stats ? 1 : 0 );
            $state   = 'muted';
        } else {
            $reached = $has_orch ? 2 : ( $has_stats ? 1 : 0 );
        }
        $out = [];
        $i   = 0;
        foreach ( $order as $key => $label ) {
            $st = $i < $reached ? 'done' : ( $i === $reached ? $state : 'todo' );
            $out[] = [ 'key' => $key, 'label' => $label, 'state' => $st ];
            $i++;
        }
        return $out;
    }

    public static function status_label( string $key ): string {
        $labels = [
            'awaiting_approval'      => __( 'Awaiting approval', 'presshub-ai-editor' ),
            'waiting_question'       => __( 'Question waiting', 'presshub-ai-editor' ),
            'comments_open'          => __( 'Revising comments', 'presshub-ai-editor' ),
            'corrected_pending_gate' => __( 'Checking corrected draft', 'presshub-ai-editor' ),
            'save_state_halted'      => __( 'Halted after a save failure', 'presshub-ai-editor' ),
            'held'                   => __( 'Held by QA', 'presshub-ai-editor' ),
            'failed'                 => __( 'Failed', 'presshub-ai-editor' ),
            'expired'                => __( 'Approval expired', 'presshub-ai-editor' ),
            'dropped'                => __( 'Dropped by editor', 'presshub-ai-editor' ),
            'published'              => __( 'Published', 'presshub-ai-editor' ),
            'scheduled'              => __( 'Scheduled', 'presshub-ai-editor' ),
            'finalised'              => __( 'Finalised (Pending)', 'presshub-ai-editor' ),
            'pending'                => __( 'Pending', 'presshub-ai-editor' ),
            'draft'                  => __( 'Drafting', 'presshub-ai-editor' ),
            'fallback'               => __( 'Drafting (fallback)', 'presshub-ai-editor' ),
        ];
        return $labels[ $key ] ?? $key;
    }

    private static function find_topic_record( string $date, string $slug ): array {
        if ( '' === $date || '' === $slug || ! class_exists( 'PressHub_AI_Research_Articles' ) ) {
            return [];
        }
        $state = PressHub_AI_Research_Articles::get_run_state( $date );
        if ( ! is_array( $state ) ) {
            return [];
        }
        $target = sanitize_title( $slug );
        foreach ( (array) ( $state['topics'] ?? [] ) as $t ) {
            if ( is_array( $t ) && sanitize_title( (string) ( $t['slug'] ?? ( $t['topic_key'] ?? '' ) ) ) === $target ) {
                return $t;
            }
        }
        return [];
    }

    // ------------------------------------------------------------------
    // Rendering entry point.
    // ------------------------------------------------------------------

    public static function render_page(): void {
        if ( ! self::can_view() ) {
            wp_die( esc_html__( 'You are not allowed to view PressHub research articles.', 'presshub-ai-editor' ), 403 );
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only navigation filters.
        $post_id = isset( $_GET['post_id'] ) ? (int) $_GET['post_id'] : 0;
        $date    = isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['date'] ) ) : '';
        $slug    = isset( $_GET['slug'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['slug'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            $date = '';
        }

        echo '<div class="wrap presshub-ra-wrap" id="presshub-research-articles-page">';
        echo self::render_flash_notices(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
        if ( $post_id > 0 || ( '' !== $date && '' !== $slug ) ) {
            echo self::render_article_view( $post_id, $date, $slug ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
        } else {
            echo self::render_list_view(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
        }
        echo '</div>';
    }

    private static function render_flash_notices(): string {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only redirect flash keys.
        $notice = isset( $_GET['ph_ra_notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['ph_ra_notice'] ) ) : '';
        $error  = isset( $_GET['ph_ra_error'] ) ? sanitize_text_field( rawurldecode( wp_unslash( (string) $_GET['ph_ra_error'] ) ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $html = '';
        if ( '' !== $notice ) {
            $messages = [
                'commissioned'     => __( 'New research article commissioned and queued.', 'presshub-ai-editor' ),
                'approved'         => __( 'Article approved.', 'presshub-ai-editor' ),
                'comments_sent'    => __( 'Revision comments sent to the Research Orchestrator.', 'presshub-ai-editor' ),
                'comments_started' => __( 'Pending comments started.', 'presshub-ai-editor' ),
                'corrected_sent'   => __( 'Corrected version submitted for checks and QA gate.', 'presshub-ai-editor' ),
                'resent'           => __( 'Fresh approval email sent to active Research approvers.', 'presshub-ai-editor' ),
                'live_saved'       => __( 'Ongoing story settings saved.', 'presshub-ai-editor' ),
                'live_checked'     => __( 'Checked for new developments on this ongoing story.', 'presshub-ai-editor' ),
                'live_approved'    => __( 'Pending live update approved and published.', 'presshub-ai-editor' ),
                'live_discarded'   => __( 'Pending live update discarded.', 'presshub-ai-editor' ),
                'saved'            => __( 'Action completed.', 'presshub-ai-editor' ),
            ];
            $msg  = $messages[ $notice ] ?? $messages['saved'];
            $html .= '<div class="notice notice-success is-dismissible presshub-ra-notice"><p>' . esc_html( $msg ) . '</p></div>';
        }
        if ( '' !== $error ) {
            $html .= '<div class="notice notice-error is-dismissible presshub-ra-notice"><p>' . esc_html( $error ) . '</p></div>';
        }
        return $html;
    }

    private static function render_stepper( array $stages ): string {
        $html = '<ol class="presshub-ra-stepper" aria-label="' . esc_attr__( 'Development stages', 'presshub-ai-editor' ) . '">';
        foreach ( $stages as $st ) {
            $state = (string) ( $st['state'] ?? 'todo' );
            $html .= '<li class="presshub-ra-step presshub-ra-step-' . esc_attr( $state ) . '">';
            $html .= '<span class="presshub-ra-step-dot" aria-hidden="true"></span>';
            $html .= '<span class="presshub-ra-step-label">' . esc_html( (string) ( $st['label'] ?? '' ) ) . '</span>';
            $html .= '</li>';
        }
        $html .= '</ol>';
        return $html;
    }

    // ------------------------------------------------------------------
    // Master list view.
    // ------------------------------------------------------------------

    private static function render_list_view(): string {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
        $bucket = isset( $_GET['bucket'] ) ? sanitize_key( wp_unslash( (string) $_GET['bucket'] ) ) : 'all';
        $date_f = isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['date'] ) ) : '';
        $search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ( ! in_array( $bucket, self::BUCKETS, true ) ) {
            $bucket = 'all';
        }
        if ( '' !== $date_f && 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_f ) ) {
            $date_f = '';
        }

        $paged = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination.
        // One collect per request: date/search are applied over the full set, then buckets/paging slice it.
        $base_items = self::collect_articles( [ 'date' => $date_f, 's' => $search ] );
        $counts     = [ 'all' => count( $base_items ), 'needs_action' => 0, 'in_progress' => 0, 'attention' => 0, 'published' => 0, 'dropped' => 0 ];
        foreach ( $base_items as $it ) {
            $b = (string) ( $it['bucket'] ?? 'in_progress' );
            if ( isset( $counts[ $b ] ) ) {
                $counts[ $b ]++;
            }
        }
        $filtered = 'all' === $bucket ? $base_items : array_values( array_filter( $base_items, static function ( array $it ) use ( $bucket ): bool {
            return (string) ( $it['bucket'] ?? '' ) === $bucket;
        } ) );
        $total   = count( $filtered );
        $pages   = max( 1, (int) ceil( $total / self::LIST_PER_PAGE ) );
        $paged   = min( $paged, $pages );
        $items   = array_slice( $filtered, ( $paged - 1 ) * self::LIST_PER_PAGE, self::LIST_PER_PAGE );
        $today   = class_exists( 'PressHub_AI_Research_Articles' ) ? PressHub_AI_Research_Articles::today() : gmdate( 'Y-m-d' );
        $user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $is_approver = self::is_active_approver( $user_id );

        $html  = '<header class="presshub-ra-header">';
        $html .= '<div class="presshub-ra-header-text">';
        $html .= '<h1>' . esc_html( class_exists( 'PressHub_Admin_Menu' ) ? PressHub_Admin_Menu::page_title( __( 'Research articles', 'presshub-ai-editor' ) ) : __( 'PressHub — Research articles', 'presshub-ai-editor' ) ) . '</h1>';
        $html .= '<p class="description">' . esc_html__( 'Track every attempted research article across stages, inspect Orchestrator and editor decisions, compare revisions, and approve or submit feedback directly.', 'presshub-ai-editor' ) . '</p>';
        $html .= '</div>';
        $html .= '<div class="presshub-ra-header-actions">';
        if ( class_exists( 'PressHub_AI_Research_Articles' ) ) {
            $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-ra-inline-form">';
            $html .= '<input type="hidden" name="action" value="' . esc_attr( PressHub_AI_Research_Articles::RUN_ACTION ) . '" />';
            $html .= '<input type="hidden" name="date" value="' . esc_attr( $today ) . '" />';
            $html .= wp_nonce_field( PressHub_AI_Research_Articles::RUN_ACTION, '_wpnonce', false, false );
            $html .= '<button type="submit" class="button button-primary">' . esc_html__( 'Run today\'s topics', 'presshub-ai-editor' ) . '</button>';
            $html .= '</form>';
        }
        $html .= '<a class="button" href="' . esc_url( self::lessons_url() ) . '">' . esc_html__( 'Research lessons', 'presshub-ai-editor' ) . '</a>';
        $html .= '<a class="button" href="' . esc_url( self::settings_url() ) . '">' . esc_html__( 'Research settings', 'presshub-ai-editor' ) . '</a>';
        $html .= '</div></header>';

        // Approver configuration warning if none set.
        if ( class_exists( 'PressHub_AI_Journalist_Approval' ) && empty( PressHub_AI_Journalist_Approval::active_approvers() ) ) {
            $html .= '<div class="notice notice-warning presshub-ra-notice"><p><strong>' . esc_html__( 'Approval blocked:', 'presshub-ai-editor' ) . '</strong> ' . esc_html__( 'No valid Research approver is configured. Choose approvers in Settings → Daily Briefing → Research articles.', 'presshub-ai-editor' ) . ' <a href="' . esc_url( self::settings_url() ) . '">' . esc_html__( 'Open settings', 'presshub-ai-editor' ) . '</a></p></div>';
        }

        // Commission new article disclosure (same active-approver rule as the mailbox NEW ARTICLE path).
        if ( $is_approver ) {
            $html .= '<details class="presshub-ra-card presshub-ra-commission">';
            $html .= '<summary class="presshub-ra-commission-summary">' . esc_html__( 'Commission a new research article', 'presshub-ai-editor' ) . '</summary>';
            $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-ra-commission-form">';
            $html .= '<input type="hidden" name="action" value="' . esc_attr( self::COMMISSION_ACTION ) . '" />';
            $html .= wp_nonce_field( self::COMMISSION_ACTION, '_wpnonce', false, false );
            $html .= '<p><label for="presshub-ra-comm-title"><strong>' . esc_html__( 'Topic title', 'presshub-ai-editor' ) . '</strong></label>';
            $html .= '<input type="text" id="presshub-ra-comm-title" name="title" class="large-text" required="required" placeholder="' . esc_attr__( 'e.g. Grid storage upgrades in Cyprus', 'presshub-ai-editor' ) . '" /></p>';
            $html .= '<p><label for="presshub-ra-comm-inst"><strong>' . esc_html__( 'Editorial instructions (guidance, not citable sources)', 'presshub-ai-editor' ) . '</strong></label>';
            $html .= '<textarea id="presshub-ra-comm-inst" name="instructions" rows="3" class="large-text" placeholder="' . esc_attr__( 'Angle, questions to answer, or URLs to verify…', 'presshub-ai-editor' ) . '"></textarea></p>';
            $html .= '<details class="presshub-ra-live-details">';
            $html .= '<summary>' . esc_html__( 'Ongoing developing story (optional)', 'presshub-ai-editor' ) . '</summary>';
            $html .= '<p><label><input type="checkbox" name="live_enabled" value="1" /> ' . esc_html__( 'Keep tracking and updating this article with new web and social developments after publication', 'presshub-ai-editor' ) . '</label></p>';
            $html .= '<div class="presshub-ra-live-fields">';
            $html .= '<p><label for="presshub-ra-live-format">' . esc_html__( 'Update format', 'presshub-ai-editor' ) . '</label> ';
            $html .= '<select id="presshub-ra-live-format" name="live_format"><option value="timeline">' . esc_html__( 'Live timeline (prepended timestamped updates)', 'presshub-ai-editor' ) . '</option><option value="explainer">' . esc_html__( 'Living explainer (integrated rewrite + update log)', 'presshub-ai-editor' ) . '</option></select></p>';
            $html .= '<p><label for="presshub-ra-live-mode">' . esc_html__( 'Approval mode', 'presshub-ai-editor' ) . '</label> ';
            $html .= '<select id="presshub-ra-live-mode" name="live_approval_mode"><option value="approval">' . esc_html__( 'Require Research Approver approval (default)', 'presshub-ai-editor' ) . '</option><option value="auto">' . esc_html__( 'Auto-update after QA gate passes + email editors', 'presshub-ai-editor' ) . '</option></select></p>';
            $html .= '<p><label for="presshub-ra-live-interval">' . esc_html__( 'Check interval (hours)', 'presshub-ai-editor' ) . '</label> ';
            $default_int = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_live_default_interval_hours() : 4;
            $html .= '<input type="number" id="presshub-ra-live-interval" name="live_interval_hours" min="1" max="48" value="' . esc_attr( (string) $default_int ) . '" class="small-text" /></p>';
            $html .= '<p><label for="presshub-ra-live-kw">' . esc_html__( 'Monitoring keywords', 'presshub-ai-editor' ) . '</label> ';
            $html .= '<input type="text" id="presshub-ra-live-kw" name="live_keywords" class="regular-text" placeholder="' . esc_attr__( 'e.g. Iran conflict ceasefire Gulf', 'presshub-ai-editor' ) . '" /></p>';
            $html .= '</div></details>';
            $html .= '<p><button type="submit" class="button button-primary">' . esc_html__( 'Queue research article', 'presshub-ai-editor' ) . '</button></p>';
            $html .= '</form></details>';
        } else {
            $html .= '<p class="description">' . esc_html__( 'Only a configured Research approver can commission a new research article.', 'presshub-ai-editor' ) . '</p>';
        }

        // Clickable KPI filter cards.
        $kpis = [
            'all'          => __( 'All articles', 'presshub-ai-editor' ),
            'needs_action' => __( 'Needs editor action', 'presshub-ai-editor' ),
            'in_progress'  => __( 'In progress', 'presshub-ai-editor' ),
            'attention'    => __( 'Held / Failed / Halted', 'presshub-ai-editor' ),
            'published'    => __( 'Published & Scheduled', 'presshub-ai-editor' ),
            'dropped'      => __( 'Dropped', 'presshub-ai-editor' ),
        ];
        $html .= '<nav class="presshub-ra-kpis" aria-label="' . esc_attr__( 'Filter research articles by status', 'presshub-ai-editor' ) . '">';
        foreach ( $kpis as $key => $label ) {
            $active = $bucket === $key ? ' presshub-ra-kpi-active' : '';
            $args   = [ 'bucket' => $key ];
            if ( '' !== $date_f ) {
                $args['date'] = $date_f;
            }
            if ( '' !== $search ) {
                $args['s'] = $search;
            }
            $html .= '<a href="' . esc_url( self::url( $args ) ) . '" class="presshub-ra-kpi presshub-ra-kpi-' . esc_attr( $key ) . $active . '">';
            $html .= '<span class="presshub-ra-kpi-count">' . (int) ( $counts[ $key ] ?? 0 ) . '</span>';
            $html .= '<span class="presshub-ra-kpi-label">' . esc_html( $label ) . '</span>';
            $html .= '</a>';
        }
        $html .= '</nav>';

        // Search & date filter bar.
        $html .= '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="presshub-ra-filters">';
        $html .= '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '" />';
        if ( 'all' !== $bucket ) {
            $html .= '<input type="hidden" name="bucket" value="' . esc_attr( $bucket ) . '" />';
        }
        $html .= '<label for="presshub-ra-search" class="screen-reader-text">' . esc_html__( 'Search research articles', 'presshub-ai-editor' ) . '</label>';
        $html .= '<input type="search" id="presshub-ra-search" name="s" value="' . esc_attr( $search ) . '" class="regular-text" placeholder="' . esc_attr__( 'Search title or slug…', 'presshub-ai-editor' ) . '" />';
        $html .= '<label for="presshub-ra-date" class="screen-reader-text">' . esc_html__( 'Filter by date', 'presshub-ai-editor' ) . '</label>';
        $html .= '<input type="date" id="presshub-ra-date" name="date" value="' . esc_attr( $date_f ) . '" />';
        $html .= '<button type="submit" class="button">' . esc_html__( 'Filter', 'presshub-ai-editor' ) . '</button>';
        if ( 'all' !== $bucket || '' !== $date_f || '' !== $search ) {
            $html .= ' <a href="' . esc_url( self::url() ) . '" class="button button-link">' . esc_html__( 'Reset filters', 'presshub-ai-editor' ) . '</a>';
        }
        $html .= '</form>';

        // Total and pagination over the full filtered set (no silent cap).
        if ( $total > 0 ) {
            $first = ( $paged - 1 ) * self::LIST_PER_PAGE + 1;
            $last  = min( $total, $paged * self::LIST_PER_PAGE );
            $html .= '<p class="description presshub-ra-count">' . esc_html( sprintf(
                /* translators: 1: first item number, 2: last item number, 3: total matching articles */
                __( 'Showing %1$d–%2$d of %3$d research articles.', 'presshub-ai-editor' ),
                $first,
                $last,
                $total
            ) ) . '</p>';
        }
        if ( $pages > 1 ) {
            $html .= '<nav class="presshub-ra-pagination" aria-label="' . esc_attr__( 'Research articles pages', 'presshub-ai-editor' ) . '">';
            if ( $paged > 1 ) {
                $args = [ 'paged' => $paged - 1 ];
                if ( 'all' !== $bucket ) { $args['bucket'] = $bucket; }
                if ( '' !== $date_f ) { $args['date'] = $date_f; }
                if ( '' !== $search ) { $args['s'] = $search; }
                $html .= '<a class="button" href="' . esc_url( self::url( $args ) ) . '">' . esc_html__( '← Newer', 'presshub-ai-editor' ) . '</a> ';
            }
            $html .= '<span class="description">' . esc_html( sprintf(
                /* translators: 1: current page, 2: total pages */
                __( 'Page %1$d of %2$d', 'presshub-ai-editor' ),
                $paged,
                $pages
            ) ) . '</span>';
            if ( $paged < $pages ) {
                $args = [ 'paged' => $paged + 1 ];
                if ( 'all' !== $bucket ) { $args['bucket'] = $bucket; }
                if ( '' !== $date_f ) { $args['date'] = $date_f; }
                if ( '' !== $search ) { $args['s'] = $search; }
                $html .= ' <a class="button" href="' . esc_url( self::url( $args ) ) . '">' . esc_html__( 'Older →', 'presshub-ai-editor' ) . '</a>';
            }
            $html .= '</nav>';
        }

        // Article cards.
        if ( empty( $items ) ) {
            $html .= '<div class="presshub-ra-card presshub-ra-empty"><p>' . esc_html__( 'No research articles match the current filters.', 'presshub-ai-editor' ) . '</p></div>';
            return $html;
        }

        $html .= '<div class="presshub-ra-list">';
        foreach ( $items as $it ) {
            $pid  = (int) $it['post_id'];
            $html .= '<article class="presshub-ra-card presshub-ra-item" data-bucket="' . esc_attr( (string) $it['bucket'] ) . '" data-status="' . esc_attr( (string) $it['status_key'] ) . '">';
            $html .= '<div class="presshub-ra-item-head">';
            $html .= '<div class="presshub-ra-item-title-wrap">';
            $html .= '<span class="presshub-ra-badge presshub-ra-badge-' . esc_attr( (string) $it['bucket'] ) . '">' . esc_html( (string) $it['status_label'] ) . '</span>';
            $html .= '<h2><a href="' . esc_url( (string) $it['url'] ) . '">' . esc_html( (string) $it['title'] ) . '</a></h2>';
            $html .= '</div>';
            $html .= '<div class="presshub-ra-item-date">' . esc_html( (string) $it['date'] ) . '</div>';
            $html .= '</div>';
            $html .= self::render_stepper( (array) $it['stages'] );

            $html .= '<div class="presshub-ra-meta-row">';
            if ( $pid > 0 ) {
                $html .= '<span class="presshub-ra-chip">' . esc_html( sprintf( /* translators: %d: post ID */ __( 'Post #%d', 'presshub-ai-editor' ), $pid ) ) . '</span>';
            }
            if ( (int) $it['approval_round'] > 0 ) {
                $html .= '<span class="presshub-ra-chip">' . esc_html( sprintf( /* translators: %d: approval round */ __( 'Round %d', 'presshub-ai-editor' ), (int) $it['approval_round'] ) ) . '</span>';
            }
            if ( (int) $it['turns'] > 0 ) {
                $html .= '<span class="presshub-ra-chip">' . esc_html( sprintf( /* translators: 1: turns, 2: USD cost */ __( '%1$d turns · $%2$.2f', 'presshub-ai-editor' ), (int) $it['turns'], (float) $it['cost_usd'] ) ) . '</span>';
            }
            if ( (int) $it['pending_q_count'] > 0 ) {
                $html .= '<span class="presshub-ra-chip presshub-ra-chip-warn">' . esc_html( sprintf( /* translators: %d: question count */ __( '%d question(s) open', 'presshub-ai-editor' ), (int) $it['pending_q_count'] ) ) . '</span>';
            }
            if ( (int) $it['warnings_count'] > 0 ) {
                $html .= '<span class="presshub-ra-chip presshub-ra-chip-warn">' . esc_html( sprintf( /* translators: %d: warning count */ __( '%d warning(s)', 'presshub-ai-editor' ), (int) $it['warnings_count'] ) ) . '</span>';
            }
            if ( (int) $it['departures_count'] > 0 ) {
                $html .= '<span class="presshub-ra-chip presshub-ra-chip-warn">' . esc_html( sprintf( /* translators: %d: departure count */ __( '%d principle note(s)', 'presshub-ai-editor' ), (int) $it['departures_count'] ) ) . '</span>';
            }
            if ( $pid > 0 && class_exists( 'PressHub_AI_Research_Live_Stories' ) ) {
                $ls = PressHub_AI_Research_Live_Stories::get_story( $pid );
                if ( is_array( $ls ) && 'closed' !== (string) ( $ls['status'] ?? '' ) ) {
                    $ls_pending = PressHub_AI_Research_Live_Stories::get_pending_update( $pid );
                    if ( is_array( $ls_pending ) ) {
                        $html .= '<span class="presshub-ra-chip presshub-ra-chip-warn">' . esc_html__( 'Live · Update pending', 'presshub-ai-editor' ) . '</span>';
                    } elseif ( 'active' === (string) ( $ls['status'] ?? '' ) ) {
                        $html .= '<span class="presshub-ra-chip presshub-ra-chip-live">' . esc_html__( 'Live · Active', 'presshub-ai-editor' ) . '</span>';
                    } elseif ( 'paused' === (string) ( $ls['status'] ?? '' ) ) {
                        $html .= '<span class="presshub-ra-chip">' . esc_html__( 'Live · Paused', 'presshub-ai-editor' ) . '</span>';
                    } else {
                        $html .= '<span class="presshub-ra-chip">' . esc_html__( 'Live · Pending publish', 'presshub-ai-editor' ) . '</span>';
                    }
                }
            }
            $html .= '</div>';

            if ( '' !== (string) $it['error'] ) {
                $html .= '<p class="presshub-ra-error-line">' . esc_html( (string) $it['error'] ) . '</p>';
            }

            $html .= '<div class="presshub-ra-item-actions">';
            $html .= '<a class="button button-primary" href="' . esc_url( (string) $it['url'] ) . '">' . esc_html__( 'Open workbench', 'presshub-ai-editor' ) . '</a>';
            if ( $pid > 0 ) {
                $html .= '<a class="button" href="' . esc_url( admin_url( 'post.php?post=' . $pid . '&action=edit' ) ) . '">' . esc_html__( 'Edit in WordPress', 'presshub-ai-editor' ) . '</a>';
            }
            if ( in_array( (string) $it['status_key'], [ 'failed', 'save_state_halted' ], true ) && '' !== (string) $it['slug'] ) {
                $html .= self::render_retry_form( (string) $it['date'], (array) $it['topic'], (bool) $it['halted'] );
            }
            $html .= '</div></article>';
        }
        $html .= '</div>';
        return $html;
    }

    private static function render_retry_form( string $date, array $topic, bool $halted ): string {
        if ( ! class_exists( 'PressHub_AI_Research_Articles' ) ) {
            return '';
        }
        $slug     = (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? '' ) );
        $title    = trim( (string) ( $topic['title'] ?? $slug ) );
        $attempts = (int) ( $topic['attempts'] ?? 0 );
        $label    = sprintf(
            /* translators: 1: topic title, 2: next attempt, 3: max automatic attempts */
            __( 'Retry "%1$s" (attempt %2$d of %3$d)', 'presshub-ai-editor' ),
            $title,
            $attempts + 1,
            (int) PressHub_AI_Research_Articles::MAX_ATTEMPTS
        );
        $html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-ra-inline-form presshub-research-retry">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr( PressHub_AI_Research_Articles::RETRY_ACTION ) . '" />';
        $html .= '<input type="hidden" name="date" value="' . esc_attr( $date ) . '" />';
        $html .= '<input type="hidden" name="slug" value="' . esc_attr( $slug ) . '" />';
        $html .= wp_nonce_field( PressHub_AI_Research_Articles::RETRY_ACTION, '_wpnonce', false, false );
        $html .= '<button type="submit" class="button">' . esc_html( $label ) . '</button>';
        if ( $halted ) {
            $html .= ' <span class="description">' . esc_html__( 'Clears the save-failure halt once the DB issue is fixed.', 'presshub-ai-editor' ) . '</span>';
        }
        $html .= '</form>';
        return $html;
    }

    // ------------------------------------------------------------------
    // Per-article workbench.
    // ------------------------------------------------------------------

    private static function render_article_view( int $post_id, string $date, string $slug ): string {
        // Resolve pre-post topic -> post_id when it exists.
        $topic = [];
        if ( $post_id > 0 ) {
            $date  = '' !== $date ? $date : (string) get_post_meta( $post_id, '_presshub_research_article_date', true );
            $slug  = '' !== $slug ? $slug : (string) get_post_meta( $post_id, '_presshub_research_article_topic_key', true );
            $topic = self::find_topic_record( $date, $slug );
        } elseif ( '' !== $date && '' !== $slug ) {
            $topic   = self::find_topic_record( $date, $slug );
            $post_id = (int) ( $topic['post_id'] ?? 0 );
        }
        $post = $post_id > 0 ? get_post( $post_id ) : null;
        if ( ! $post && empty( $topic ) ) {
            return '<div class="presshub-ra-card"><p>' . esc_html__( 'That research article or topic could not be found.', 'presshub-ai-editor' ) . '</p><p><a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back to all research articles', 'presshub-ai-editor' ) . '</a></p></div>';
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only tab selection.
        $tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'review';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ( ! in_array( $tab, self::TABS, true ) ) {
            $tab = 'review';
        }

        $item = self::build_item( $date, $slug, $post_id, $topic );
        $base = $post_id > 0 ? static function ( string $t, array $extra = [] ) use ( $post_id ): string {
            return self::article_url( $post_id, $t, $extra );
        } : static function ( string $t, array $extra = [] ) use ( $date, $slug ): string {
            return self::topic_url( $date, $slug, $t, $extra );
        };

        // Load only what the active tab needs (no full history scan, no evidence blob on every tab).
        $H           = 'PressHub_AI_Journalist_History';
        $light_rows  = [];
        $versions    = [];
        $package     = [];
        $timeline_count = 0;
        $tl_page     = 1;
        if ( 'timeline' === $tab && $post_id > 0 && class_exists( $H ) ) {
            $tl_page = isset( $_GET['tl_page'] ) ? max( 1, (int) $_GET['tl_page'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only paging.
            $offset  = ( $tl_page - 1 ) * self::TIMELINE_PER_PAGE;
            $timeline_count = method_exists( $H, 'count_history_light' ) ? $H::count_history_light( $post_id ) : 0;
            $light_rows = method_exists( $H, 'history_light_page' )
                ? $H::history_light_page( $post_id, self::TIMELINE_PER_PAGE, $offset )
                : $H::history_light( $post_id );
            // Rows on this bounded page only: reload data for the two kinds whose details are rendered.
            foreach ( $light_rows as $i => $row ) {
                $kind = (string) ( $row['kind'] ?? '' );
                if ( in_array( $kind, [ 'comment_report', 'qa_result' ], true ) && empty( $row['data'] ) && method_exists( $H, 'get' ) ) {
                    $full = $H::get( (int) ( $row['id'] ?? 0 ) );
                    if ( is_array( $full ) ) {
                        $light_rows[ $i ]['data'] = $full['data'] ?? [];
                    }
                }
            }
        } elseif ( 'revisions' === $tab && $post_id > 0 && class_exists( $H ) ) {
            $versions = method_exists( $H, 'version_meta_light' ) ? $H::version_meta_light( $post_id ) : [];
            usort( $versions, static function ( $a, $b ) {
                return (int) $a['version_no'] <=> (int) $b['version_no'];
            } );
        } elseif ( 'review' === $tab && $post_id > 0 && class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
            $package = PressHub_AI_Journalist_Approval::approval_package( $post_id, null, false );
        } elseif ( 'sources' === $tab && $post_id > 0 && class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
            $package = PressHub_AI_Journalist_Approval::approval_package( $post_id );
        }

        $html  = '<nav class="presshub-ra-breadcrumb"><a href="' . esc_url( self::url() ) . '">&larr; ' . esc_html__( 'All research articles', 'presshub-ai-editor' ) . '</a></nav>';
        $html .= '<header class="presshub-ra-card presshub-ra-wb-header">';
        $html .= '<div class="presshub-ra-item-head">';
        $html .= '<div class="presshub-ra-item-title-wrap">';
        $html .= '<span class="presshub-ra-badge presshub-ra-badge-' . esc_attr( (string) $item['bucket'] ) . '">' . esc_html( (string) $item['status_label'] ) . '</span>';
        $html .= '<h1>' . esc_html( (string) $item['title'] ) . '</h1>';
        $html .= '</div>';
        $html .= '<div class="presshub-ra-header-actions">';
        if ( $post_id > 0 ) {
            $html .= '<a class="button" href="' . esc_url( admin_url( 'post.php?post=' . $post_id . '&action=edit' ) ) . '">' . esc_html__( 'Edit in WordPress', 'presshub-ai-editor' ) . '</a>';
            $html .= '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=presshub-ai-generation-records&post_id=' . $post_id ) ) . '">' . esc_html__( 'Generation records', 'presshub-ai-editor' ) . '</a>';
        }
        $html .= '</div></div>';
        $html .= '<div class="presshub-ra-meta-row">';
        if ( '' !== (string) $item['date'] ) {
            $html .= '<span class="presshub-ra-chip">' . esc_html( (string) $item['date'] ) . '</span>';
        }
        if ( $post_id > 0 ) {
            $html .= '<span class="presshub-ra-chip">' . esc_html( sprintf( /* translators: %d: post ID */ __( 'Post #%d', 'presshub-ai-editor' ), $post_id ) ) . '</span>';
        }
        if ( '' !== (string) $item['post_status'] ) {
            $html .= '<span class="presshub-ra-chip">' . esc_html( sprintf( /* translators: %s: WP post status */ __( 'WP status: %s', 'presshub-ai-editor' ), (string) $item['post_status'] ) ) . '</span>';
        }
        if ( (int) $item['approval_round'] > 0 ) {
            $html .= '<span class="presshub-ra-chip">' . esc_html( sprintf( /* translators: %d: approval round */ __( 'Round %d', 'presshub-ai-editor' ), (int) $item['approval_round'] ) ) . '</span>';
        }
        if ( (int) $item['turns'] > 0 ) {
            $html .= '<span class="presshub-ra-chip">' . esc_html( sprintf( /* translators: 1: turns, 2: cost */ __( '%1$d turns · $%2$.2f', 'presshub-ai-editor' ), (int) $item['turns'], (float) $item['cost_usd'] ) ) . '</span>';
        }
        $html .= '</div>';
        $html .= self::render_stepper( (array) $item['stages'] );
        $html .= '</header>';

        // Workbench tabs.
        $tab_labels = [
            'review'    => __( 'Review & Feedback', 'presshub-ai-editor' ),
            'timeline'  => __( 'Stage Timeline', 'presshub-ai-editor' ),
            'revisions' => __( 'Revisions & Diff', 'presshub-ai-editor' ),
            'sources'   => __( 'Sources & Evidence', 'presshub-ai-editor' ),
            'mail'      => __( 'Approval Emails', 'presshub-ai-editor' ),
        ];
        $html .= '<nav class="presshub-ra-tabs" aria-label="' . esc_attr__( 'Workbench sections', 'presshub-ai-editor' ) . '">';
        foreach ( $tab_labels as $tkey => $tlabel ) {
            $active = $tab === $tkey ? ' presshub-ra-tab-active' : '';
            $html  .= '<a href="' . esc_url( $base( $tkey ) ) . '" class="presshub-ra-tab' . $active . '">' . esc_html( $tlabel ) . '</a>';
        }
        $html .= '</nav>';

        if ( 'timeline' === $tab ) {
            $html .= self::render_timeline_tab( $post_id, $date, $light_rows, $base, $timeline_count, $tl_page );
        } elseif ( 'revisions' === $tab ) {
            $html .= self::render_revisions_tab( $post_id, $versions, $base );
        } elseif ( 'sources' === $tab ) {
            $html .= self::render_sources_tab( $post_id, $package, $topic );
        } elseif ( 'mail' === $tab ) {
            $html .= self::render_mail_tab( $post_id );
        } else {
            $html .= self::render_review_tab( $item, $post, $package, $base, $date, $slug );
        }
        return $html;
    }

    private static function render_review_tab( array $item, $post, array $package, callable $base, string $date = '', string $slug = '' ): string {
        $post_id = (int) $item['post_id'];
        $html    = '<div class="presshub-ra-grid">';

        // Left column: Draft preview + checklist + warnings + principle departures.
        $html .= '<div class="presshub-ra-col-main">';
        if ( $post ) {
            $html .= '<section class="presshub-ra-card">';
            $html .= '<h2>' . esc_html__( 'Current draft preview', 'presshub-ai-editor' ) . '</h2>';
            if ( '' !== trim( (string) ( $post->post_excerpt ?? '' ) ) ) {
                $html .= '<p class="presshub-ra-summary">' . esc_html( (string) $post->post_excerpt ) . '</p>';
            }
            $html .= '<div class="presshub-ra-draft-body">' . wp_kses_post( (string) ( $post->post_content ?? '' ) ) . '</div>';
            $html .= '</section>';
        } else {
            $html .= '<section class="presshub-ra-card">';
            $html .= '<h2>' . esc_html__( 'Topic summary (no working post yet)', 'presshub-ai-editor' ) . '</h2>';
            $angle = (string) ( $item['topic']['angle'] ?? ( $item['topic']['story_summary'] ?? '' ) );
            $html .= '<p>' . esc_html( '' !== $angle ? $angle : __( 'This topic has not created a working WordPress post yet.', 'presshub-ai-editor' ) ) . '</p>';
            $html .= '</section>';
        }

        if ( ! empty( $package['warnings'] ) ) {
            $html .= '<section class="presshub-ra-card presshub-ra-card-warn"><h3>' . esc_html__( 'Warnings from checks', 'presshub-ai-editor' ) . '</h3><ul>';
            foreach ( (array) $package['warnings'] as $w ) {
                $html .= '<li>' . esc_html( (string) $w ) . '</li>';
            }
            $html .= '</ul></section>';
        }

        if ( ! empty( $package['pre_publish_checklist'] ) ) {
            $html .= '<section class="presshub-ra-card"><h3>' . esc_html__( 'Pre-publish checklist', 'presshub-ai-editor' ) . '</h3><ul class="presshub-ra-checklist">';
            foreach ( (array) $package['pre_publish_checklist'] as $ck ) {
                if ( ! is_array( $ck ) ) {
                    continue;
                }
                $done = ! empty( $ck['done'] );
                $html .= '<li class="' . ( $done ? 'presshub-ra-ck-done' : 'presshub-ra-ck-todo' ) . '">';
                $html .= '<span class="presshub-ra-ck-mark">' . esc_html( $done ? __( 'Done', 'presshub-ai-editor' ) : __( 'Pending', 'presshub-ai-editor' ) ) . '</span> ';
                $html .= esc_html( (string) ( $ck['label'] ?? '' ) ) . '</li>';
            }
            $html .= '</ul></section>';
        }

        $principles = is_array( $package['principles'] ?? null ) ? $package['principles'] : [];
        if ( ! empty( $principles['failed'] ) || ! empty( $principles['departures'] ) || ! empty( $principles['reviewed'] ) ) {
            $html .= '<section class="presshub-ra-card"><h3>' . esc_html__( 'Notes on editorial principles', 'presshub-ai-editor' ) . '</h3>';
            if ( ! empty( $principles['failed'] ) ) {
                $html .= '<p class="presshub-ra-error-line">' . esc_html( (string) ( $principles['error'] ?? __( 'The principles review did not complete.', 'presshub-ai-editor' ) ) ) . '</p>';
            } elseif ( ! empty( $principles['departures'] ) ) {
                $html .= '<ul>';
                foreach ( (array) $principles['departures'] as $dep ) {
                    if ( is_array( $dep ) ) {
                        $html .= '<li><strong>' . esc_html( (string) ( $dep['principle'] ?? '' ) ) . '</strong>: ' . esc_html( (string) ( $dep['note'] ?? '' ) ) . '</li>';
                    }
                }
                $html .= '</ul>';
            } else {
                $html .= '<p class="description">' . esc_html__( 'No departures from editorial principles.', 'presshub-ai-editor' ) . '</p>';
            }
            $html .= '</section>';
        }
        $html .= '</div>';

        // Right column: Editor actions (retry / open questions / direct approval & feedback / corrections).
        $html .= '<aside class="presshub-ra-col-side">';

        if ( $post_id > 0 && class_exists( 'PressHub_AI_Research_Live_Stories' ) ) {
            $html .= self::render_live_story_card( $post_id, $post );
        }

        if ( in_array( (string) $item['status_key'], [ 'failed', 'save_state_halted' ], true ) && '' !== (string) $item['slug'] ) {
            $html .= '<section class="presshub-ra-card presshub-ra-card-alert"><h3>' . esc_html( (string) $item['status_label'] ) . '</h3>';
            if ( '' !== (string) $item['error'] ) {
                $html .= '<p class="presshub-ra-error-line">' . esc_html( (string) $item['error'] ) . '</p>';
            }
            $html .= self::render_retry_form( (string) $item['date'], (array) $item['topic'], (bool) $item['halted'] );
            $html .= '</section>';
        }

        if ( class_exists( 'PressHub_AI_Journalist_Questions' ) ) {
            $qbox = method_exists( 'PressHub_AI_Journalist_Questions', 'render_topic_box' )
                ? PressHub_AI_Journalist_Questions::render_topic_box( $post_id, $date, $slug )
                : ( $post ? PressHub_AI_Journalist_Questions::render_post_box( $post ) : '' );
            if ( '' !== trim( $qbox ) ) {
                $html .= '<section class="presshub-ra-card presshub-ra-card-warn">' . $qbox . '</section>';
            }
        }

        if ( $post_id > 0 && class_exists( 'PressHub_AI_Journalist_Approval' ) ) {
            $html .= self::render_approval_action_panel( $post_id, $post, $base( 'review' ) );
        }

        if ( $post_id > 0 && class_exists( 'PressHub_AI_Research_Corrections' ) && 'publish' === (string) $item['post_status'] ) {
            $corr = PressHub_AI_Research_Corrections::render_hub_box( $post_id );
            if ( '' !== trim( $corr ) ) {
                $html .= '<section class="presshub-ra-card">' . $corr . '</section>';
            }
        }

        $html .= '</aside></div>';
        return $html;
    }

    private static function render_approval_action_panel( int $post_id, $post, string $redirect_url ): string {
        $AP           = 'PressHub_AI_Journalist_Approval';
        $state        = $AP::get_state( $post_id );
        $ap_state     = (string) ( $state['approval_state'] ?? '' );
        $current_user = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $active_ids   = $AP::active_approvers();
        $is_approver  = $current_user > 0 && in_array( $current_user, $active_ids, true );
        $is_admin     = function_exists( 'current_user_can' ) && PressHub_Capabilities::current_user_can_manage();
        $marker       = (string) get_post_meta( $post_id, '_presshub_journalist_team_state', true );

        $html  = '<section class="presshub-ra-card" id="presshub-ra-approval-panel">';
        $html .= '<h3>' . esc_html__( 'Editor approval & feedback', 'presshub-ai-editor' ) . '</h3>';
        $html .= '<p><strong>' . esc_html__( 'Approval state:', 'presshub-ai-editor' ) . '</strong> ' . esc_html( '' !== $ap_state ? $ap_state : ( '' !== $marker ? $marker : '—' ) ) . '</p>';
        if ( (int) ( $state['deadline'] ?? 0 ) > 0 && in_array( $ap_state, [ 'awaiting_approval', 'comments_open', 'corrected_pending_gate' ], true ) ) {
            $dl = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i', (int) $state['deadline'] ) : gmdate( 'Y-m-d H:i', (int) $state['deadline'] );
            $html .= '<p class="description">' . esc_html( sprintf( /* translators: %s: deadline timestamp */ __( 'Deadline: %s', 'presshub-ai-editor' ), $dl ) ) . '</p>';
        }
        if ( '' !== (string) ( $state['error'] ?? '' ) ) {
            $html .= '<p class="presshub-ra-error-line">' . esc_html( (string) $state['error'] ) . '</p>';
        }

        $revision_running = $AP::is_comment_revision_running( $state );
        if ( $revision_running ) {
            $html .= '<p class="description presshub-ra-revision-running">' . esc_html__( 'A comment revision is queued or running. Approve and corrected versions are available after the new version is ready.', 'presshub-ai-editor' ) . '</p>';
        } elseif ( in_array( $ap_state, [ 'awaiting_approval', 'comments_open' ], true ) ) {
            if ( $is_approver ) {
                $expected_hash = (string) ( $state['version_hash'] ?? '' );
                $approve_label = ( class_exists( 'PressHub_AI_Settings_Storage' ) && PressHub_AI_Settings_Storage::get_research_articles_stagger_min() > 0 )
                    ? __( 'Approve and schedule', 'presshub-ai-editor' )
                    : __( 'Approve and publish', 'presshub-ai-editor' );
                $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-ra-action-form">';
                $html .= '<input type="hidden" name="action" value="' . esc_attr( $AP::ACTION ) . '" />';
                $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
                $html .= '<input type="hidden" name="approval_action" value="approve" />';
                $html .= '<input type="hidden" name="approval_via" value="screen_direct" />';
                $html .= '<input type="hidden" name="expected_version_hash" value="' . esc_attr( $expected_hash ) . '" />';
                $html .= '<input type="hidden" name="redirect_to" value="' . esc_url( $redirect_url ) . '" />';
                $html .= wp_nonce_field( $AP::ACTION, '_wpnonce', false, false );
                $html .= '<button type="submit" class="button button-primary presshub-ra-btn-full">' . esc_html( $approve_label ) . '</button>';
                $html .= '</form>';

                $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-ra-action-form">';
                $html .= '<input type="hidden" name="action" value="' . esc_attr( $AP::ACTION ) . '" />';
                $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
                $html .= '<input type="hidden" name="approval_action" value="comments" />';
                $html .= '<input type="hidden" name="approval_via" value="screen_direct" />';
                $html .= '<input type="hidden" name="expected_version_hash" value="' . esc_attr( $expected_hash ) . '" />';
                $html .= '<input type="hidden" name="redirect_to" value="' . esc_url( $redirect_url ) . '" />';
                $html .= wp_nonce_field( $AP::ACTION, '_wpnonce', false, false );
                $html .= '<label for="presshub-ra-comments"><strong>' . esc_html__( 'Send revision comments', 'presshub-ai-editor' ) . '</strong></label>';
                $html .= '<textarea id="presshub-ra-comments" name="comments" rows="4" class="large-text" placeholder="' . esc_attr__( 'Guidance for the Research Orchestrator (not verified sources)…', 'presshub-ai-editor' ) . '"></textarea>';
                $html .= '<button type="submit" class="button">' . esc_html__( 'Send comments to Orchestrator', 'presshub-ai-editor' ) . '</button>';
                $html .= '</form>';

                $html .= '<details class="presshub-ra-corrected-details"><summary>' . esc_html__( 'Submit a corrected version', 'presshub-ai-editor' ) . '</summary>';
                $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-ra-action-form">';
                $html .= '<input type="hidden" name="action" value="' . esc_attr( $AP::ACTION ) . '" />';
                $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
                $html .= '<input type="hidden" name="approval_action" value="corrected" />';
                $html .= '<input type="hidden" name="approval_via" value="screen_direct" />';
                $html .= '<input type="hidden" name="expected_version_hash" value="' . esc_attr( $expected_hash ) . '" />';
                $html .= '<input type="hidden" name="redirect_to" value="' . esc_url( $redirect_url ) . '" />';
                $html .= wp_nonce_field( $AP::ACTION, '_wpnonce', false, false );
                $html .= '<label for="presshub-ra-corr-title"><strong>' . esc_html__( 'Title', 'presshub-ai-editor' ) . '</strong></label>';
                $html .= '<input type="text" id="presshub-ra-corr-title" name="corrected_title" class="large-text" value="' . esc_attr( $post ? (string) ( $post->post_title ?? '' ) : '' ) . '" />';
                $html .= '<label for="presshub-ra-corr-body"><strong>' . esc_html__( 'Body HTML (Πηγές rebuilt by code)', 'presshub-ai-editor' ) . '</strong></label>';
                $html .= '<textarea id="presshub-ra-corr-body" name="corrected_body" rows="8" class="large-text code">' . esc_textarea( $post ? (string) ( $post->post_content ?? '' ) : '' ) . '</textarea>';
                $html .= '<button type="submit" class="button">' . esc_html__( 'Submit corrected version', 'presshub-ai-editor' ) . '</button>';
                $html .= '</form></details>';
            } else {
                $html .= '<p class="description">' . esc_html__( 'Only a configured Research approver can approve, comment or submit a corrected version. You are viewing this article read-only.', 'presshub-ai-editor' ) . '</p>';
            }
        }

        if ( $is_approver || $is_admin ) {
            if ( $AP::can_run_pending_comments( $state ) ) {
                $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-ra-action-form">';
                $html .= '<input type="hidden" name="action" value="' . esc_attr( $AP::ACTION ) . '" />';
                $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
                $html .= '<input type="hidden" name="approval_action" value="run_pending_comments" />';
                $html .= '<input type="hidden" name="redirect_to" value="' . esc_url( $redirect_url ) . '" />';
                $html .= wp_nonce_field( $AP::ACTION, '_wpnonce', false, false );
                $html .= '<button type="submit" class="button button-primary">' . esc_html__( 'Run pending comments', 'presshub-ai-editor' ) . '</button></form>';
            }
            if ( in_array( $marker, [ 'awaiting_approval', 'comments_open' ], true ) ) {
                $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-ra-action-form">';
                $html .= '<input type="hidden" name="action" value="' . esc_attr( $AP::ACTION ) . '" />';
                $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
                $html .= '<input type="hidden" name="approval_action" value="resend" />';
                $html .= '<input type="hidden" name="redirect_to" value="' . esc_url( $redirect_url ) . '" />';
                $html .= wp_nonce_field( $AP::ACTION, '_wpnonce', false, false );
                $html .= '<button type="submit" class="button">' . esc_html__( 'Resend approval email', 'presshub-ai-editor' ) . '</button></form>';
            }
        }
        $html .= '</section>';
        return $html;
    }

    private static function render_timeline_tab( int $post_id, string $date, array $light_rows, callable $base, int $total = 0, int $page = 1 ): string {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filter & nonce-checked payload viewer.
        $actor      = isset( $_GET['actor'] ) ? sanitize_key( wp_unslash( (string) $_GET['actor'] ) ) : 'all';
        $view_rid   = isset( $_GET['presshub_orchestrator_result'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['presshub_orchestrator_result'] ) ) : '';
        $view_nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['_wpnonce'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ( ! in_array( $actor, self::ACTORS, true ) ) {
            $actor = 'all';
        }

        $html = '';
        if ( $post_id > 0 && class_exists( 'PressHub_AI_Research_Articles' ) ) {
            $rounds_html = PressHub_AI_Research_Articles::render_orchestrator_rounds( $post_id, $date, $base( 'timeline' ), false );
            if ( '' !== trim( $rounds_html ) ) {
                $html .= '<section class="presshub-ra-card"><h2>' . esc_html__( 'Orchestrator usage & tool results', 'presshub-ai-editor' ) . '</h2>' . $rounds_html;
                if ( '' !== $view_rid && wp_verify_nonce( $view_nonce, 'presshub_orchestrator_result_' . $view_rid ) ) {
                    $html .= PressHub_AI_Research_Articles::render_orchestrator_payload( $post_id, $view_rid, 'research_articles_workbench' );
                }
                $html .= '</section>';
            }
        }

        $actor_labels = [
            'all'          => __( 'All events', 'presshub-ai-editor' ),
            'orchestrator' => __( 'Orchestrator & AI', 'presshub-ai-editor' ),
            'editors'      => __( 'Editors', 'presshub-ai-editor' ),
            'qa'           => __( 'QA & Checks', 'presshub-ai-editor' ),
        ];
        $html .= '<section class="presshub-ra-card">';
        $html .= '<div class="presshub-ra-item-head"><h2>' . esc_html__( 'Decision & development timeline', 'presshub-ai-editor' ) . '</h2>';
        $html .= '<nav class="presshub-ra-actor-filters" aria-label="' . esc_attr__( 'Filter timeline events', 'presshub-ai-editor' ) . '">';
        foreach ( $actor_labels as $akey => $alabel ) {
            $cls  = $actor === $akey ? ' presshub-ra-pill-active' : '';
            $html .= '<a class="presshub-ra-pill' . $cls . '" href="' . esc_url( $base( 'timeline', [ 'actor' => $akey ] ) ) . '">' . esc_html( $alabel ) . '</a>';
        }
        $html .= '</nav></div>';

        // Bounded paging over the full timeline (newest page from the SQL LIMIT query).
        if ( $total > self::TIMELINE_PER_PAGE ) {
            $pages = (int) ceil( $total / self::TIMELINE_PER_PAGE );
            $page  = max( 1, min( $page, $pages ) );
            $html .= '<nav class="presshub-ra-pagination" aria-label="' . esc_attr__( 'Timeline pages', 'presshub-ai-editor' ) . '">';
            if ( $page > 1 ) {
                $html .= '<a class="button" href="' . esc_url( $base( 'timeline', [ 'actor' => $actor, 'tl_page' => $page - 1 ] ) ) . '">' . esc_html__( '← Newer', 'presshub-ai-editor' ) . '</a> ';
            }
            $html .= '<span class="description">' . esc_html( sprintf( /* translators: 1: page, 2: total pages, 3: total rows */ __( 'Page %1$d of %2$d (%3$d events)', 'presshub-ai-editor' ), $page, $pages, $total ) ) . '</span>';
            if ( $page < $pages ) {
                $html .= ' <a class="button" href="' . esc_url( $base( 'timeline', [ 'actor' => $actor, 'tl_page' => $page + 1 ] ) ) . '">' . esc_html__( 'Older →', 'presshub-ai-editor' ) . '</a>';
            }
            $html .= '</nav>';
        }

        $filtered = array_filter( array_reverse( $light_rows ), static function ( array $row ) use ( $actor ): bool {
            if ( 'all' === $actor ) {
                return true;
            }
            $kind   = (string) ( $row['kind'] ?? '' );
            $author = (string) ( $row['author_type'] ?? '' );
            if ( 'editors' === $actor ) {
                return 'human' === $author || in_array( $kind, [ 'human_contribution', 'approval_answer', 'corrected_version' ], true );
            }
            if ( 'qa' === $actor ) {
                return 'qa_result' === $kind;
            }
            return 'ai_role' === $author || in_array( $kind, [ 'decision', 'contribution', 'comment_report', 'work_request' ], true );
        } );

        if ( empty( $filtered ) ) {
            $html .= '<p class="description">' . esc_html__( 'No timeline events match this filter yet.', 'presshub-ai-editor' ) . '</p></section>';
            return $html;
        }

        $html .= '<ol class="presshub-ra-timeline">';
        foreach ( $filtered as $row ) {
            $kind  = (string) ( $row['kind'] ?? '' );
            $round = (int) ( $row['round'] ?? 0 );
            $ver   = (int) ( $row['version_no'] ?? 0 );
            $html .= '<li class="presshub-ra-tl-item presshub-ra-tl-' . esc_attr( $kind ) . '">';
            $html .= '<div class="presshub-ra-tl-meta">';
            $html .= '<strong>' . esc_html( (string) ( $row['title'] ?: $kind ) ) . '</strong>';
            $html .= ' <span class="presshub-ra-chip">' . esc_html( $kind ) . '</span>';
            if ( $ver > 0 ) {
                $html .= ' <span class="presshub-ra-chip">v' . (int) $ver . '</span>';
            }
            if ( $round > 0 ) {
                $html .= ' <span class="presshub-ra-chip">' . esc_html( sprintf( /* translators: %d: round */ __( 'Round %d', 'presshub-ai-editor' ), $round ) ) . '</span>';
            }
            $html .= ' <time>' . esc_html( (string) ( $row['created_at'] ?? '' ) ) . '</time>';
            $html .= '</div>';
            if ( 'comment_report' === $kind && ! empty( $row['data']['comment_report'] ) ) {
                $html .= '<ul class="presshub-ra-tl-sublist">';
                foreach ( (array) $row['data']['comment_report'] as $rep ) {
                    if ( is_array( $rep ) ) {
                        $html .= '<li>' . esc_html( (string) ( $rep['comment_id'] ?? '' ) . ': ' . (string) ( $rep['text'] ?? '' ) . ' · ' . (string) ( $rep['status'] ?? '' ) ) . '</li>';
                    }
                }
                $html .= '</ul>';
            } elseif ( 'qa_result' === $kind ) {
                $passed = ! empty( $row['data']['passed'] );
                $html  .= '<p>' . esc_html( $passed ? __( 'QA passed', 'presshub-ai-editor' ) : __( 'QA held', 'presshub-ai-editor' ) );
                if ( '' !== (string) ( $row['data']['feedback'] ?? '' ) ) {
                    $html .= ' — ' . esc_html( (string) $row['data']['feedback'] );
                }
                $html .= '</p>';
            } elseif ( '' !== (string) ( $row['content'] ?? '' ) && 'version' !== $kind ) {
                $html .= '<p>' . esc_html( wp_html_excerpt( wp_strip_all_tags( (string) $row['content'] ), 400, '…' ) ) . '</p>';
            }
            if ( (int) ( $row['generation_record_id'] ?? 0 ) > 0 ) {
                $gurl = admin_url( 'admin.php?page=presshub-ai-generation-records&record_id=' . (int) $row['generation_record_id'] );
                $html .= '<p class="description"><a href="' . esc_url( $gurl ) . '">' . esc_html( sprintf( /* translators: %d: record ID */ __( 'Generation record #%d', 'presshub-ai-editor' ), (int) $row['generation_record_id'] ) ) . '</a></p>';
            }
            $html .= '</li>';
        }
        $html .= '</ol></section>';
        return $html;
    }

    private static function render_revisions_tab( int $post_id, array $versions, callable $base ): string {
        $html = '<section class="presshub-ra-card"><h2>' . esc_html__( 'Saved revisions', 'presshub-ai-editor' ) . '</h2>';
        if ( empty( $versions ) ) {
            return $html . '<p class="description">' . esc_html__( 'No saved draft versions yet.', 'presshub-ai-editor' ) . '</p></section>';
        }
        $H            = 'PressHub_AI_Journalist_History';
        $current_id   = class_exists( $H ) && method_exists( $H, 'current_version_id' ) ? $H::current_version_id( $post_id ) : 0;
        $can_restore  = class_exists( $H ) && $H::can_restore( $post_id );

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only diff selection.
        $cmp_from = isset( $_GET['compare_from'] ) ? (int) $_GET['compare_from'] : 0;
        $cmp_to   = isset( $_GET['compare_to'] ) ? (int) $_GET['compare_to'] : 0;
        $view_version = isset( $_GET['view_version'] ) ? (int) $_GET['view_version'] : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ( count( $versions ) >= 2 ) {
            $latest_id = (int) $versions[ count( $versions ) - 1 ]['id'];
            $prev_id   = (int) $versions[ count( $versions ) - 2 ]['id'];
            $sel_from  = $cmp_from > 0 ? $cmp_from : $prev_id;
            $sel_to    = $cmp_to > 0 ? $cmp_to : $latest_id;
            $html .= '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="presshub-ra-filters">';
            $html .= '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '" />';
            $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
            $html .= '<input type="hidden" name="tab" value="revisions" />';
            $html .= '<label for="presshub-ra-cmp-from">' . esc_html__( 'Compare', 'presshub-ai-editor' ) . '</label> ';
            $html .= '<select id="presshub-ra-cmp-from" name="compare_from">';
            foreach ( $versions as $v ) {
                $html .= '<option value="' . esc_attr( (string) $v['id'] ) . '"' . selected( $sel_from, (int) $v['id'], false ) . '>' . esc_html( 'v' . (int) $v['version_no'] . ' — ' . (string) $v['title'] ) . '</option>';
            }
            $html .= '</select> <label for="presshub-ra-cmp-to">' . esc_html__( 'to', 'presshub-ai-editor' ) . '</label> ';
            $html .= '<select id="presshub-ra-cmp-to" name="compare_to">';
            foreach ( $versions as $v ) {
                $html .= '<option value="' . esc_attr( (string) $v['id'] ) . '"' . selected( $sel_to, (int) $v['id'], false ) . '>' . esc_html( 'v' . (int) $v['version_no'] . ' — ' . (string) $v['title'] ) . '</option>';
            }
            $html .= '</select> <button type="submit" class="button">' . esc_html__( 'Show diff', 'presshub-ai-editor' ) . '</button></form>';

            if ( $cmp_from > 0 && $cmp_to > 0 && class_exists( $H ) ) {
                $cmp = $H::compare( $post_id, $cmp_from, $cmp_to );
                if ( ! is_wp_error( $cmp ) ) {
                    $html .= '<div class="presshub-ra-diff">';
                    $html .= '<p class="description">' . esc_html( sprintf( /* translators: 1: from version, 2: to version, 3: added words, 4: removed words */ __( 'v%1$d → v%2$d: +%3$d added, -%4$d removed words', 'presshub-ai-editor' ), (int) $cmp['from']['version_no'], (int) $cmp['to']['version_no'], (int) $cmp['stats']['added'], (int) $cmp['stats']['removed'] ) ) . '</p>';
                    $html .= wp_kses_post( (string) $cmp['html'] );
                    $html .= '</div>';
                }
            }
        }

        if ( $view_version > 0 && class_exists( $H ) && method_exists( $H, 'get' ) ) {
            $full = $H::get( $view_version );
            if ( is_array( $full )
                && (int) ( $full['post_id'] ?? 0 ) === $post_id
                && in_array( (string) ( $full['kind'] ?? '' ), $H::VERSION_KINDS, true )
                && 'preview' !== (string) ( $full['kind'] ?? '' )
                && (int) ( $full['version_no'] ?? 0 ) > 0
            ) {
                $html .= '<section class="presshub-ra-card presshub-ra-selected-version"><h3>' . esc_html( sprintf( /* translators: 1: version number, 2: title */ __( 'Version v%1$d — %2$s', 'presshub-ai-editor' ), (int) $full['version_no'], (string) ( $full['title'] ?? '' ) ) ) . '</h3>';
                $html .= '<div class="presshub-ra-draft-body">' . wp_kses_post( (string) ( $full['content'] ?? '' ) ) . '</div></section>';
            }
        }

        $html .= '<ul class="presshub-ra-versions">';
        foreach ( array_reverse( $versions ) as $v ) {
            $vid        = (int) $v['id'];
            $vno        = (int) $v['version_no'];
            $is_current = $current_id > 0 && $current_id === $vid;
            $html      .= '<li class="presshub-ra-version-row">';
            $html      .= '<div class="presshub-ra-tl-meta"><strong>v' . $vno . '</strong> — ' . esc_html( (string) ( $v['title'] ?? '' ) );
            if ( $is_current ) {
                $html .= ' <span class="presshub-ra-badge presshub-ra-badge-published">' . esc_html__( 'Current', 'presshub-ai-editor' ) . '</span>';
            }
            $html .= ' <span class="presshub-ra-chip">' . esc_html( (string) ( ( $v['role'] ?? '' ) ?: ( $v['kind'] ?? '' ) ) ) . '</span>';
            $html .= ' <time>' . esc_html( (string) ( $v['created_at'] ?? '' ) ) . '</time></div>';
            $html .= '<p><a class="button button-link" href="' . esc_url( $base( 'revisions', [ 'view_version' => $vid ] ) ) . '">' . esc_html__( 'Preview version text', 'presshub-ai-editor' ) . '</a></p>';
            if ( $can_restore && ! $is_current ) {
                $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-ra-inline-form">';
                $html .= '<input type="hidden" name="action" value="' . esc_attr( $H::RESTORE_ACTION ) . '" />';
                $html .= '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
                $html .= '<input type="hidden" name="version_id" value="' . esc_attr( (string) $vid ) . '" />';
                $html .= '<input type="hidden" name="redirect_to" value="' . esc_url( $base( 'revisions' ) ) . '" />';
                $html .= wp_nonce_field( $H::RESTORE_ACTION, '_wpnonce', false, false );
                $html .= '<button type="submit" class="button">' . esc_html( sprintf( /* translators: %d: version number */ __( 'Restore v%d', 'presshub-ai-editor' ), $vno ) ) . '</button></form>';
            }
            $html .= '</li>';
        }
        $html .= '</ul></section>';
        return $html;
    }

    private static function render_sources_tab( int $post_id, array $package, array $topic ): string {
        $html    = '<section class="presshub-ra-card"><h2>' . esc_html__( 'Sources & evidence', 'presshub-ai-editor' ) . '</h2>';
        $sources = (array) ( $package['sources'] ?? [] );
        if ( ! empty( $package['source_mix_summary'] ) ) {
            $html .= '<p><strong>' . esc_html__( 'Source mix:', 'presshub-ai-editor' ) . '</strong> ' . esc_html( (string) $package['source_mix_summary'] ) . '</p>';
        }
        foreach ( (array) ( $package['source_mix_full_lines'] ?? [] ) as $line ) {
            if ( '' !== trim( (string) $line ) ) {
                $html .= '<p class="description">' . esc_html( (string) $line ) . '</p>';
            }
        }
        if ( empty( $sources ) ) {
            return $html . '<p class="description">' . esc_html__( 'No verified sources recorded for this article yet.', 'presshub-ai-editor' ) . '</p></section>';
        }
        $html .= '<table class="widefat striped presshub-ra-table"><thead><tr>';
        $html .= '<th>' . esc_html__( 'Title', 'presshub-ai-editor' ) . '</th>';
        $html .= '<th>' . esc_html__( 'Type', 'presshub-ai-editor' ) . '</th>';
        $html .= '<th>' . esc_html__( 'Language', 'presshub-ai-editor' ) . '</th>';
        $html .= '<th>' . esc_html__( 'Date', 'presshub-ai-editor' ) . '</th>';
        $html .= '</tr></thead><tbody>';
        foreach ( $sources as $s ) {
            if ( ! is_array( $s ) ) {
                continue;
            }
            $surl   = (string) ( $s['url'] ?? '' );
            $stitle = (string) ( $s['title'] ?? $surl );
            $html  .= '<tr>';
            $html  .= '<td>' . ( '' !== $surl ? '<a href="' . esc_url( $surl ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $stitle ) . '</a>' : esc_html( $stitle ) ) . '</td>';
            $html  .= '<td>' . esc_html( (string) ( $s['source_type'] ?? ( $s['kind'] ?? '' ) ) ) . '</td>';
            $html  .= '<td>' . esc_html( (string) ( $s['language'] ?? '' ) ) . '</td>';
            $html  .= '<td>' . esc_html( (string) ( $s['date'] ?? '' ) ) . '</td>';
            $html  .= '</tr>';
        }
        $html .= '</tbody></table></section>';
        return $html;
    }

    private static function render_mail_tab( int $post_id ): string {
        $html = '<section class="presshub-ra-card">';
        if ( $post_id > 0 && class_exists( 'PressHub_AI_Approval_Mail_Store' ) ) {
            $html .= PressHub_AI_Approval_Mail_Store::render_for_post( $post_id );
        } else {
            $html .= '<p class="description">' . esc_html__( 'No approval emails recorded yet.', 'presshub-ai-editor' ) . '</p>';
        }
        $html .= '</section>';
        return $html;
    }

    // ------------------------------------------------------------------
    // Ongoing developing stories: handlers & sidebar card
    // ------------------------------------------------------------------

    public static function handle_live_configure(): void {
        if ( ! self::can_view() ) {
            wp_die( esc_html__( 'Unauthorized', 'presshub-ai-editor' ), 403 );
        }
        check_admin_referer( 'presshub_ra_live_configure' );
        $user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        if ( ! self::is_active_approver( $user_id ) ) {
            wp_die( esc_html__( 'Only an active Research approver can manage ongoing stories.', 'presshub-ai-editor' ), 403 );
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified above.
        $post_id  = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
        $status   = isset( $_POST['live_status'] ) ? sanitize_key( wp_unslash( (string) $_POST['live_status'] ) ) : '';
        $format   = isset( $_POST['live_format'] ) ? sanitize_key( wp_unslash( (string) $_POST['live_format'] ) ) : 'timeline';
        $mode     = isset( $_POST['live_approval_mode'] ) ? sanitize_key( wp_unslash( (string) $_POST['live_approval_mode'] ) ) : 'approval';
        $interval = isset( $_POST['live_interval_hours'] ) ? (int) $_POST['live_interval_hours'] : 4;
        $keywords = isset( $_POST['live_keywords'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['live_keywords'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $args = [
            'format'         => $format,
            'approval_mode'  => $mode,
            'interval_hours' => $interval,
            'keywords'       => $keywords,
            'user_id'        => $user_id,
        ];
        if ( '' !== $status ) {
            $args['status'] = $status;
        }
        $res = class_exists( 'PressHub_AI_Research_Live_Stories' )
            ? PressHub_AI_Research_Live_Stories::update_story_config( $post_id, $args )
            : new WP_Error( 'missing', __( 'Ongoing stories module is unavailable.', 'presshub-ai-editor' ) );

        if ( is_wp_error( $res ) ) {
            wp_safe_redirect( self::article_url( $post_id, 'review', [ 'ph_ra_error' => rawurlencode( $res->get_error_message() ) ] ) );
            exit;
        }
        wp_safe_redirect( self::article_url( $post_id, 'review', [ 'ph_ra_notice' => 'live_saved' ] ) );
        exit;
    }

    public static function handle_live_check_now(): void {
        if ( ! self::can_view() ) {
            wp_die( esc_html__( 'Unauthorized', 'presshub-ai-editor' ), 403 );
        }
        check_admin_referer( 'presshub_ra_live_check_now' );
        $user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        if ( ! self::is_active_approver( $user_id ) ) {
            wp_die( esc_html__( 'Only an active Research approver can trigger live checks.', 'presshub-ai-editor' ), 403 );
        }
        $post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
        $res     = class_exists( 'PressHub_AI_Research_Live_Stories' )
            ? PressHub_AI_Research_Live_Stories::check_and_update( $post_id, [ 'force' => true ] )
            : new WP_Error( 'missing', __( 'Ongoing stories module is unavailable.', 'presshub-ai-editor' ) );
        if ( is_wp_error( $res ) ) {
            wp_safe_redirect( self::article_url( $post_id, 'review', [ 'ph_ra_error' => rawurlencode( $res->get_error_message() ) ] ) );
            exit;
        }
        wp_safe_redirect( self::article_url( $post_id, 'review', [ 'ph_ra_notice' => 'live_checked' ] ) );
        exit;
    }

    public static function handle_live_approve_update(): void {
        if ( ! self::can_view() ) {
            wp_die( esc_html__( 'Unauthorized', 'presshub-ai-editor' ), 403 );
        }
        check_admin_referer( 'presshub_ra_live_approve_update' );
        $user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
        $res     = class_exists( 'PressHub_AI_Research_Live_Stories' )
            ? PressHub_AI_Research_Live_Stories::approve_pending_update( $post_id, $user_id )
            : new WP_Error( 'missing', __( 'Ongoing stories module is unavailable.', 'presshub-ai-editor' ) );
        if ( is_wp_error( $res ) ) {
            wp_safe_redirect( self::article_url( $post_id, 'review', [ 'ph_ra_error' => rawurlencode( $res->get_error_message() ) ] ) );
            exit;
        }
        wp_safe_redirect( self::article_url( $post_id, 'review', [ 'ph_ra_notice' => 'live_approved' ] ) );
        exit;
    }

    public static function handle_live_discard_update(): void {
        if ( ! self::can_view() ) {
            wp_die( esc_html__( 'Unauthorized', 'presshub-ai-editor' ), 403 );
        }
        check_admin_referer( 'presshub_ra_live_discard_update' );
        $user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
        $res     = class_exists( 'PressHub_AI_Research_Live_Stories' )
            ? PressHub_AI_Research_Live_Stories::discard_pending_update( $post_id, $user_id )
            : new WP_Error( 'missing', __( 'Ongoing stories module is unavailable.', 'presshub-ai-editor' ) );
        if ( is_wp_error( $res ) ) {
            wp_safe_redirect( self::article_url( $post_id, 'review', [ 'ph_ra_error' => rawurlencode( $res->get_error_message() ) ] ) );
            exit;
        }
        wp_safe_redirect( self::article_url( $post_id, 'review', [ 'ph_ra_notice' => 'live_discarded' ] ) );
        exit;
    }

    private static function render_live_story_card( int $post_id, $post ): string {
        $story       = PressHub_AI_Research_Live_Stories::get_story( $post_id );
        $pending     = PressHub_AI_Research_Live_Stories::get_pending_update( $post_id );
        $user_id     = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $is_approver = self::is_active_approver( $user_id );
        $status      = is_array( $story ) ? (string) ( $story['status'] ?? 'paused' ) : 'off';
        $format      = is_array( $story ) ? (string) ( $story['format'] ?? 'timeline' ) : 'timeline';
        $mode        = is_array( $story ) ? (string) ( $story['approval_mode'] ?? 'approval' ) : 'approval';
        $default_int = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_research_live_default_interval_hours() : 4;
        $interval    = is_array( $story ) ? (int) ( $story['interval_hours'] ?? $default_int ) : $default_int;
        $keywords    = is_array( $story ) ? (string) ( $story['keywords'] ?? '' ) : ( $post ? (string) ( $post->post_title ?? '' ) : '' );

        $html = '<section class="presshub-ra-card"><h3>' . esc_html__( 'Live ongoing coverage', 'presshub-ai-editor' ) . '</h3>';
        if ( is_array( $story ) ) {
            $html .= '<p><strong>' . esc_html__( 'Status:', 'presshub-ai-editor' ) . '</strong> ' . esc_html( ucfirst( str_replace( '_', ' ', $status ) ) ) . ' &middot; ';
            $html .= esc_html( sprintf( /* translators: %d: update count */ __( '%d update(s)', 'presshub-ai-editor' ), (int) ( $story['update_count'] ?? 0 ) ) ) . '</p>';
            if ( ! empty( $story['last_checked_at'] ) ) {
                $html .= '<p class="description">' . esc_html( sprintf( /* translators: %s: formatted timestamp */ __( 'Last checked: %s', 'presshub-ai-editor' ), gmdate( 'Y-m-d H:i', (int) $story['last_checked_at'] ) . ' UTC' ) ) . '</p>';
            }
            if ( ! empty( $story['last_error'] ) ) {
                $html .= '<p class="presshub-ra-error-line">' . esc_html( (string) $story['last_error'] ) . '</p>';
            }
        } else {
            $html .= '<p class="description">' . esc_html__( 'Turn this article into an ongoing developing story that regularly checks web search, monitored social accounts, and Trending in Cyprus for new developments.', 'presshub-ai-editor' ) . '</p>';
        }

        if ( is_array( $pending ) ) {
            $html .= '<div class="presshub-ra-live-pending">';
            $html .= '<p><strong>' . esc_html( ! empty( $pending['qa_passed'] ) ? __( 'Pending live update (QA passed)', 'presshub-ai-editor' ) : __( 'Proposed live update (held by QA)', 'presshub-ai-editor' ) ) . '</strong></p>';
            if ( ! empty( $pending['change_summary'] ) ) {
                $html .= '<p>' . esc_html( (string) $pending['change_summary'] ) . '</p>';
            }
            if ( ! empty( $pending['qa_summary'] ) && empty( $pending['qa_passed'] ) ) {
                $html .= '<p class="presshub-ra-error-line">' . esc_html( (string) $pending['qa_summary'] ) . '</p>';
            }
            if ( $is_approver ) {
                $html .= '<div class="presshub-ra-live-actions">';
                $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-ra-inline-form">';
                $html .= '<input type="hidden" name="action" value="presshub_ra_live_approve_update" /><input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
                $html .= wp_nonce_field( 'presshub_ra_live_approve_update', '_wpnonce', false, false );
                $html .= '<button type="submit" class="button button-primary">' . esc_html__( 'Approve & publish update', 'presshub-ai-editor' ) . '</button></form>';
                $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-ra-inline-form">';
                $html .= '<input type="hidden" name="action" value="presshub_ra_live_discard_update" /><input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
                $html .= wp_nonce_field( 'presshub_ra_live_discard_update', '_wpnonce', false, false );
                $html .= '<button type="submit" class="button">' . esc_html__( 'Discard update', 'presshub-ai-editor' ) . '</button></form>';
                $html .= '</div>';
            }
            $html .= '</div>';
        }

        if ( $is_approver ) {
            if ( is_array( $story ) && $post && 'publish' === (string) ( $post->post_status ?? '' ) ) {
                $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="presshub-ra-inline-form">';
                $html .= '<input type="hidden" name="action" value="presshub_ra_live_check_now" /><input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
                $html .= wp_nonce_field( 'presshub_ra_live_check_now', '_wpnonce', false, false );
                $html .= '<button type="submit" class="button">' . esc_html__( 'Check for developments now', 'presshub-ai-editor' ) . '</button></form>';
            }

            $html .= '<details class="presshub-ra-live-details">';
            $html .= '<summary>' . esc_html( is_array( $story ) ? __( 'Configure ongoing tracking', 'presshub-ai-editor' ) : __( 'Enable ongoing tracking', 'presshub-ai-editor' ) ) . '</summary>';
            $html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
            $html .= '<input type="hidden" name="action" value="presshub_ra_live_configure" /><input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
            $html .= wp_nonce_field( 'presshub_ra_live_configure', '_wpnonce', false, false );
            $html .= '<div class="presshub-ra-live-fields">';
            $html .= '<p><label>' . esc_html__( 'Status', 'presshub-ai-editor' ) . ' <select name="live_status">';
            foreach ( [ 'active' => __( 'Active', 'presshub-ai-editor' ), 'paused' => __( 'Paused', 'presshub-ai-editor' ), 'closed' => __( 'Closed', 'presshub-ai-editor' ) ] as $sv => $sl ) {
                $sel = ( 'pending_initial' === $status ? 'active' : ( 'off' === $status ? 'active' : $status ) ) === $sv ? ' selected="selected"' : '';
                $html .= '<option value="' . esc_attr( $sv ) . '"' . $sel . '>' . esc_html( $sl ) . '</option>';
            }
            $html .= '</select></label></p>';
            $html .= '<p><label>' . esc_html__( 'Format', 'presshub-ai-editor' ) . ' <select name="live_format">';
            $html .= '<option value="timeline"' . ( 'timeline' === $format ? ' selected="selected"' : '' ) . '>' . esc_html__( 'Live timeline', 'presshub-ai-editor' ) . '</option>';
            $html .= '<option value="explainer"' . ( 'explainer' === $format ? ' selected="selected"' : '' ) . '>' . esc_html__( 'Living explainer', 'presshub-ai-editor' ) . '</option>';
            $html .= '</select></label></p>';
            $html .= '<p><label>' . esc_html__( 'Approval mode', 'presshub-ai-editor' ) . ' <select name="live_approval_mode">';
            $html .= '<option value="approval"' . ( 'approval' === $mode ? ' selected="selected"' : '' ) . '>' . esc_html__( 'Require approval', 'presshub-ai-editor' ) . '</option>';
            $html .= '<option value="auto"' . ( 'auto' === $mode ? ' selected="selected"' : '' ) . '>' . esc_html__( 'Auto-update after QA', 'presshub-ai-editor' ) . '</option>';
            $html .= '</select></label></p>';
            $html .= '<p><label>' . esc_html__( 'Interval (hours)', 'presshub-ai-editor' ) . ' <input type="number" name="live_interval_hours" min="1" max="48" value="' . esc_attr( (string) $interval ) . '" class="small-text" /></label></p>';
            $html .= '<p><label>' . esc_html__( 'Keywords', 'presshub-ai-editor' ) . ' <input type="text" name="live_keywords" value="' . esc_attr( $keywords ) . '" class="widefat" /></label></p>';
            $html .= '</div><p><button type="submit" class="button button-primary">' . esc_html__( 'Save ongoing settings', 'presshub-ai-editor' ) . '</button></p>';
            $html .= '</form></details>';
        }
        $html .= '</section>';
        return $html;
    }
}
