<?php
/**
 * TikTok shorts: turns one podcast post into several 30-60 second TikTok videos,
 * one story each, instead of posting the whole episode.
 *
 * Flow:
 * 1. Enqueue (PressHub_Social_Dispatcher): when shorts are enabled and the post is a
 *    podcast post, the TikTok platform gets `presshub_social_tiktok_shorts_count` jobs
 *    instead of one, spaced `presshub_social_tiktok_shorts_spacing_minutes` apart. Each
 *    job carries `metadata.tiktok_short = {index, count}` and a placeholder copy, and a
 *    background preparation event is scheduled for the post.
 * 2. Prepare (WP-Cron `presshub_social_prepare_tiktok_shorts`, prepare_post()): one LLM
 *    call writes the plan of shorts (prompt `presshub_social_prompt_tiktok_shorts`, seeded
 *    from social_tiktok_shorts.txt), stored in post meta `_presshub_tiktok_shorts`. Each
 *    pending short job's script is then synthesized turn by turn with the Daily Briefing
 *    voices (turn cache under the briefing date), stitched, sideloaded and stored in the
 *    job's `metadata.tiktok_short` with its topic, hook and caption, plus the start and
 *    end of every spoken turn (`audio.segments`) for the worker's synced captions. Then
 *    up to `presshub_social_tiktok_shorts_images` story images are generated (9:16) from
 *    the plan's `visuals` and stored as `images`. A failed image is a WARNING, not a
 *    failure: the worker renders the short on a branded background instead (never on
 *    the podcast's featured image). Surplus jobs (the
 *    plan has fewer stories than jobs) are cancelled. Failures go through the queue's
 *    retry budget (mark_failed), so a job is never left in `processing`.
 * 3. Claim (PressHub_Social_REST_Controller::handle_claim): a short job is claimed only
 *    once it is prepared; an unprepared one stays pending and its preparation is
 *    (re)scheduled. attach_short() only reads the prepared metadata, so the claim request
 *    makes no LLM or TTS call. The job gets `audio_url`, `video_title` (the hook), the
 *    short's images and turn timings, and the caption in place of the placeholder copy
 *    (a copy an editor wrote is kept).
 *
 * Test renders (enqueue_test_render(), "Render Test TikTok Shorts" on a podcast post):
 * the same jobs flagged `metadata.tiktok_short.test`, queued now and prepared with the
 * real prompts, voices and images. The worker renders them and saves the videos in its
 * output folder (tiktok-short-tests/) instead of posting, then reports `test_rendered`;
 * the job ends as cancelled with the video's path in its note. Shorts need not be
 * enabled for a test render, only Pull Mode.
 *
 * Background music (PressHub_Social_TikTok_Music): the plan picks a `mood` per story; at
 * claim time music_for() adds one of that mood's generated tracks (`music_url`,
 * `music_volume`) when music is on. `none` and a mood without tracks get no music.
 *
 * Article shorts (`presshub_social_tiktok_article_shorts_enabled`, default on): a post that
 * is not a podcast (an article, an opinion piece) gets ONE short job per platform whose
 * shorts are on, marked `metadata.tiktok_short.source = article`. Its plan is written from
 * the article text with its own prompt (`presshub_social_prompt_tiktok_article_short`),
 * then voiced, illustrated and scored like a podcast short. The post text stays the usual
 * AI caption of that platform (the plan's caption is used only when that failed). If the
 * short still cannot be prepared after the retry budget, the job falls back to the classic
 * article post (fallback_to_classic()) instead of failing, so the article is still posted.
 * A new podcast never cancels article shorts.
 *
 * The same shorts go to Instagram Reels, Facebook Reels and YouTube Shorts (`PLATFORMS`). A
 * YouTube short is uploaded by the worker with the YouTube Data API; a Facebook short is
 * posted by the worker's browser session as a video, which Facebook makes a Reel. Facebook
 * and YouTube shorts are extra posts (`EXTRA_PLATFORMS`): Facebook keeps its usual link
 * post, so a failed short there fails instead of falling back to a normal post.
 * X video posts (2.86.0, `presshub_social_twitter_shorts_enabled`): `twitter` is a shorts
 * platform too. An article's X post carries the article short instead of its image (same
 * text and link, falls back to the image post like TikTok and Instagram). A podcast gets
 * only its daily brief on X, as an extra post after the usual link tweet (no per-story
 * shorts, so X does not get several tweets per podcast); its caption gets the post's link.
 * X plays videos of up to TWITTER_MAX_VIDEO_SECONDS on a standard account: a longer brief
 * is cancelled at claim time (too_long_for_twitter()). Only a worker that announces
 * TWITTER_VIDEO_CAPABILITY (1.12.0+) gets X short jobs.
 * Every platform's jobs are queued by PressHub_Social_Dispatcher::enqueue_shorts() from one
 * story schedule (the platforms a few minutes apart), and the music is picked per story
 * (story_seed()), so the worker renders each story once and posts that file everywhere.
 *
 * TikTok photo slides (#333, `presshub_social_tiktok_slides_enabled`, default on): a story
 * becomes a TikTok photo post (`metadata.tiktok_short.format = slides`, queued by
 * build_slides_jobs()) when TikTok gets no video short of it (2.84.0: in place of the classic
 * TikTok post; before, every short also went out as slides). It shares the short's plan and story
 * images (no extra AI call) and has no voice: the claim hands the worker `tiktok_slides`
 * with the hook, the script cut into slide texts (slide_texts()), the images and a sound
 * search for the story's mood (sound_query()). Only a worker that announces the
 * `tiktok_photo_slides` capability gets these jobs. Slides never fall back to a classic post.
 *
 * Daily brief (Podcast Shorts Format `presshub_social_tiktok_shorts_format` = brief, the
 * default): a podcast post gets ONE video per shorts platform instead of Shorts per Podcast,
 * marked `metadata.tiktok_short.brief`: about two minutes (`presshub_social_tiktok_brief_max_words`)
 * covering the day's top stories, written by its own prompt (`presshub_social_prompt_tiktok_brief`)
 * as an intro, one part per story (each with its own image description) and an outro
 * (parse_brief()). The plan keeps where each story starts in the script (`stories`), so at
 * claim time brief_image_sequence() orders the images to follow the voice: each ~4 second
 * image slot of the worker shows the image of the story being read. A brief gets no photo
 * slides. Articles are not affected. Format "stories" keeps one short per story.
 *
 * TikTok story posts and full podcast (2.85.0): with the daily brief, TikTok also gets the
 * full podcast (`presshub_social_tiktok_full_podcast_enabled`, the classic TikTok post, queued
 * by the dispatcher half a spacing after the brief) and TikTok Story Posts
 * (`presshub_social_tiktok_story_posts`, default 3): "instant news" posts of one story each,
 * each a video short or photo slides (`presshub_social_tiktok_story_posts_format`: random,
 * video, slides). They are marked `metadata.tiktok_short.story_post`, queued by
 * build_story_post_jobs(), and planned with the Shorts Script Prompt in their own plan
 * (STORY_POSTS_PLAN_META), apart from the brief's. Their stories go through the story ledger
 * on TikTok like any short, so a story told by an earlier post is replaced or left out; the
 * same podcast's brief and full podcast never block them.
 *
 * Story repeats (2.84.0, PressHub_Social_Story_Check): get_plan() shows the AI the stories
 * already posted on the post's platforms and the editorial memory's stories, every plan
 * story carries `story_key` and `whats_new`, and a story that repeats what was told without a
 * change is asked for again, then left out (see that class). This is the plan stage of the
 * social post gate (PressHub_Social_Post_Gate): a podcast whose edition has nothing that may
 * go out again gets no plan call at all (edition_blocked()), and the planned stories are
 * checked with check_stories() before any script, voice or render.
 *
 * Shorts in other languages (2.96.0, `presshub_social_shorts_languages`): every video short job
 * (build_jobs(): the daily brief, story shorts, article shorts, test renders) gets a copy per
 * language turned on, marked `metadata.tiktok_short.lang`, on the same platform and account,
 * `presshub_social_shorts_language_delay_minutes` after the version before it, on the platforms
 * in `presshub_social_shorts_language_platforms` (2.143.67, default all). A language job
 * shares the Greek job's plan and story images; at preparation translate_short() translates
 * the Greek short (one JSON call with the shorts' model, action `social_short_translation`, no
 * agenda or fiches: the translation says what the Greek says), line by line with the speaker
 * markers kept, so a brief's story starts are found again in the translated script. It is
 * voiced with the language's voices and delivery style (Daily Briefing, Other languages) and
 * claimed only by a worker that announces LANGUAGES_CAPABILITY (1.14.0+), which takes the
 * end card line and badge in that language from the claim. Translations are kept in post meta
 * (TRANSLATIONS_META), keyed by language, plan and story, with the hash of the Greek they came
 * from. A language job never falls back to the classic post (the Greek job already does), and
 * the story ledger skips it (the Greek job stands for the story). Photo slides and TikTok story
 * posts stay in Greek.
 *
 * Zero-Silent-Fallback: an empty prompt, an invalid plan or a failed synthesis fails the
 * job; a short job is never posted as the full podcast or with its placeholder copy.
 *
 * @package PressHub_AI_Editor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-social-ai-json.php';

class PressHub_Social_TikTok_Shorts {

    /** Worker capability of the shorts in other languages (worker 1.14.0+). */
    public const LANGUAGES_CAPABILITY = 'short_languages';

    /** Post meta: translations of a post's shorts, [ "<lang>:<plan>:<index>" => entry ]. */
    public const TRANSLATIONS_META = '_presshub_short_translations';

    /** API client action of the translation call (no agenda, people or policy fiches). */
    public const TRANSLATION_ACTION = 'social_short_translation';

    /**
     * On-screen words of a short in another language: the story badge of a podcast short
     * ("NEWS 2/3", in Greek ΕΙΔΗΣΗ 2/3) and the end card's first line.
     */
    public const LANGUAGE_TEXT = [
        'en' => [ 'story' => 'NEWS', 'follow' => 'Follow for the next update' ],
        'tr' => [ 'story' => 'HABER', 'follow' => 'Sonraki haberler için takip et' ],
    ];

    /** Hashtags a translated caption gets when the translation has none. */
    public const LANGUAGE_HASHTAGS = [
        'en' => '#cyprus #news',
        'tr' => '#kıbrıs #cyprus #haberler',
    ];

    /** Hashtags a short's caption gets when the AI wrote none (the prompt asks for these first). */
    const DEFAULT_HASHTAGS = '#κύπρος #cyprus #ειδήσεις';

    /** Post meta holding the generated plan of shorts for a podcast post. */
    public const PLAN_META = '_presshub_tiktok_shorts';

    /** Post meta: the plan of a podcast's TikTok story posts (2.85.0), apart from its brief's. */
    public const STORY_POSTS_PLAN_META = '_presshub_tiktok_story_posts_plan';

    /** Job metadata key marking a short job and holding its prepared short. */
    public const JOB_META_KEY = 'tiktok_short';

    /** `metadata.tiktok_short.source` of a short made from an article (not a podcast). */
    public const SOURCE_ARTICLE = 'article';

    /** Most characters of article text sent to the article short prompt. */
    public const ARTICLE_TEXT_MAX_CHARS = 15000;

    /**
     * `metadata.tiktok_short.format` of a TikTok photo slide post (#333): the short's plan
     * and story images, with its hook and script as text on the slides and no voice.
     */
    public const FORMAT_SLIDES = 'slides';

    /** Capability a worker announces at claim time when it can post a short to X as a video. */
    public const TWITTER_VIDEO_CAPABILITY = 'twitter_video';

    /** Longest video X takes from a standard (non-Premium) account: 2 minutes 20 seconds. */
    public const TWITTER_MAX_VIDEO_SECONDS = 140;

    /** Capability a worker announces at claim time when it can post photo slides. */
    public const SLIDES_CAPABILITY = 'tiktok_photo_slides';

    /** Extra stories a podcast's plan asks for when stories were already told, to replace repeats. */
    const SPARE_STORIES = 2;

    /** Most stories kept from a daily brief plan (the prompt asks for the 3-4 main ones). */
    public const BRIEF_MAX_STORIES = 10;

    /**
     * A brief script over its word cap by more than this factor is rejected: the brief
     * must stay under YouTube's three-minute limit for Shorts (a short is 1.5x).
     */
    public const BRIEF_WORDS_TOLERANCE = 1.2;

    /** On-screen badge of a daily brief video. */
    public const BRIEF_BADGE = 'ΕΝΗΜΕΡΩΣΗ';

    /**
     * The worker's image timing for a short (presshub-social-worker/src/media/short-video.ts):
     * slots of about SLOT_SECONDS over the voice plus TAIL_SECONDS, slot n showing image
     * n modulo the image count. brief_image_sequence() fills one image per slot.
     */
    public const WORKER_SLOT_SECONDS = 4.0;
    public const WORKER_TAIL_SECONDS = 1.0;

    /** Prefix of the placeholder copy set at enqueue time. */
    public const PLACEHOLDER_PREFIX = '[TikTok short ';

    /** WP-Cron hook that prepares the shorts of a post. */
    public const PREPARE_HOOK = 'presshub_social_prepare_tiktok_shorts';

    /** Post meta counting failed preparation runs since the last clean one. */
    public const PREP_ATTEMPTS_META = '_presshub_tiktok_shorts_prep_attempts';

    /**
     * Optional LLM override for tests.
     * Signature: fn( string $sys_prompt, string $user_prompt ): string|WP_Error
     *
     * @var callable|null
     */
    private static $ai_caller = null;

    /** Generation record kind of the AI call that writes the shorts' scripts. */
    const RECORD_KIND_SCRIPT = 'tiktok_short_script';

    /** Generation record kind of a short's translation. */
    const RECORD_KIND_TRANSLATION = 'tiktok_short_translation';

    /** AI calls tried for one plan before its preparation run fails. */
    const PLAN_ATTEMPTS = 2;

    /** Generation record and Usage & logs row of the last plan call (0 when none). */
    private static $last_record_id = 0;
    private static $last_log_id    = 0;

    /** Prompt versions (PressHub_AI_Prompt_Versions refs) of the plan being written. */
    private static array $prompt_versions = [];

    /** What parse_plan() repaired in the last response (empty when nothing). */
    private static $last_repairs = [];

    /**
     * Optional synthesizer override for tests.
     * Signature: fn( array $short, array $job ): array{url:string,id:int,voices?:array}|WP_Error
     *
     * @var callable|null
     */
    private static $synthesizer = null;

    /**
     * Optional image generator override for tests.
     * Signature: fn( string $prompt, int $post_id, array $short ): array{url:string,id:int}|WP_Error
     *
     * @var callable|null
     */
    private static $image_generator = null;

    public static function set_image_generator( ?callable $generator ): void {
        self::$image_generator = $generator;
    }

    public static function set_ai_caller( ?callable $caller ): void {
        self::$ai_caller = $caller;
    }

    public static function set_synthesizer( ?callable $synthesizer ): void {
        self::$synthesizer = $synthesizer;
    }

    public static function register_hooks(): void {
        if ( function_exists( 'add_action' ) ) {
            add_action( self::PREPARE_HOOK, [ __CLASS__, 'prepare_post' ], 10, 1 );
        }
    }

    /**
     * Whether a post is a Daily Briefing podcast post with a script to cut shorts from.
     */
    public static function is_podcast_post( int $post_id ): bool {
        if ( $post_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
            return false;
        }
        return 'podcast' === (string) get_post_meta( $post_id, '_presshub_briefing_type', true )
            && '' !== trim( (string) get_post_meta( $post_id, '_presshub_podcast_script', true ) );
    }

    /**
     * What a post's shorts are cut from: 'podcast' (a Daily Briefing podcast with its
     * script), 'article' (any other post with text), or '' (nothing to cut from).
     */
    public static function source_type( int $post_id ): string {
        if ( self::is_podcast_post( $post_id ) ) {
            return 'podcast';
        }
        if ( $post_id <= 0 || ! function_exists( 'get_post' ) ) {
            return '';
        }
        // A podcast post without its script keeps going out as the full podcast.
        if ( 'podcast' === (string) get_post_meta( $post_id, '_presshub_briefing_type', true ) ) {
            return '';
        }
        return '' !== self::article_text( $post_id ) ? self::SOURCE_ARTICLE : '';
    }

    /**
     * The article's text for its short: the post content without markup, shortcodes or
     * audio players, cut to ARTICLE_TEXT_MAX_CHARS.
     */
    public static function article_text( int $post_id, bool $record_cut = false ): string {
        $post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
        if ( ! $post ) {
            return '';
        }
        $content = (string) ( is_object( $post ) ? ( $post->post_content ?? '' ) : ( $post['post_content'] ?? '' ) );
        if ( function_exists( 'strip_shortcodes' ) ) {
            $content = strip_shortcodes( $content );
        }
        $content = (string) preg_replace( '/<(script|style|audio|video|figure)\b[^>]*>.*?<\/\1>/isu', ' ', $content );
        $content = (string) preg_replace( '/<\/(p|h[1-6]|li|blockquote|div)>|<br\s*\/?>/iu', "\n", $content );
        $content = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $content ) : strip_tags( $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback for when WordPress is not loaded (unit tests), or plain tag removal where wp_strip_all_tags() would also drop content.
        $content = html_entity_decode( $content, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        // &nbsp; (U+00A0) and other Unicode spaces count as spaces, so an empty spacer
        // paragraph is no text.
        $content = (string) preg_replace( '/[ \t\p{Zs}\x{200B}\x{FEFF}]+/u', ' ', $content );
        $content = trim( (string) preg_replace( '/\s*\n\s*/u', "\n", $content ) );
        // $record_cut: the text goes into the AI call, so a cut is recorded
        // with it (the source check only asks whether there is any text).
        return $record_cut && class_exists( 'PressHub_AI_Knowledge_Cuts' )
            ? PressHub_AI_Knowledge_Cuts::clip_material( 'social_tiktok_shorts', $content, self::ARTICLE_TEXT_MAX_CHARS, __( 'Article text', 'presshub-ai-editor' ) )
            : mb_substr( $content, 0, self::ARTICLE_TEXT_MAX_CHARS );
    }

    /**
     * Whether a job is a short made from an article (one short, falls back to the classic post).
     */
    public static function is_article_job( array $job ): bool {
        if ( ! self::is_short_job( $job ) ) {
            return false;
        }
        return self::SOURCE_ARTICLE === ( self::decode_metadata( $job['metadata'] ?? null )[ self::JOB_META_KEY ]['source'] ?? '' );
    }

    /**
     * Whether shorts can be made with this engine: they are claimed by the local worker,
     * so they need the automation engine in Pull Mode.
     */
    public static function engine_supported( string $engine, string $platform = 'tiktok' ): bool {
        if ( 'pull' !== PressHub_Social_Settings_Storage::get_worker_mode() ) {
            return false;
        }
        if ( 'automation' === $engine ) {
            return true;
        }
        // Facebook Reels on the API engine: the worker renders the short and uploads it
        // through the Graph API with a Page token from WordPress.
        return 'facebook' === $platform && 'api' === $engine && self::facebook_reels_via_api();
    }

    /**
     * Whether Facebook Reels go through the Graph API: the Facebook engine is API and the
     * Meta Page ID and access token are set. Otherwise they are posted with the browser.
     */
    public static function facebook_reels_via_api(): bool {
        return 'api' === PressHub_Social_Settings_Storage::get_platform_engine( 'facebook' )
            && '' !== PressHub_Social_Settings_Storage::get_meta_page_id()
            && '' !== PressHub_Social_Settings_Storage::get_meta_access_token();
    }

    /**
     * Whether the TikTok/Instagram job for this post should be split into shorts. With shorts enabled
     * but an unsupported engine, the full podcast is posted and a WARNING says why.
     */
    public static function should_split( int $post_id, string $engine, string $platform = 'tiktok' ): bool {
        if ( 'instagram' === $platform ) {
            $enabled = PressHub_Social_Settings_Storage::get_instagram_shorts_enabled();
        } elseif ( 'facebook' === $platform ) {
            $enabled = PressHub_Social_Settings_Storage::get_facebook_shorts_enabled();
        } elseif ( 'youtube' === $platform ) {
            $enabled = PressHub_Social_Settings_Storage::get_youtube_shorts_enabled();
        } elseif ( 'twitter' === $platform ) {
            $enabled = PressHub_Social_Settings_Storage::get_twitter_shorts_enabled();
        } else {
            $enabled = PressHub_Social_Settings_Storage::get_tiktok_shorts_enabled();
        }
        if ( ! $enabled ) {
            return false;
        }
        $source = self::source_type( $post_id );
        if ( '' === $source ) {
            return false;
        }
        if ( self::SOURCE_ARTICLE === $source ) {
            if ( ! PressHub_Social_Settings_Storage::get_tiktok_article_shorts_enabled() ) {
                return false;
            }
            if ( '' === PressHub_Social_Settings_Storage::get_tiktok_article_short_prompt() ) {
                PressHub_Social_Logger::warning( sprintf( 'Article Shorts are on but post #%d is posted the classic way: the Article Shorts Script Prompt (presshub_social_prompt_tiktok_article_short) is empty.', $post_id ) );
                return false;
            }
            if ( ! self::engine_supported( $engine, $platform ) ) {
                PressHub_Social_Logger::warning( sprintf(
                    'Article Shorts are on but post #%d goes to %s the classic way: shorts need Pull Mode and the automation engine (or, for Facebook, the API engine with the Meta Page ID and token) (engine: %s, worker mode: %s).',
                    $post_id,
                    self::platform_label( $platform ),
                    $engine,
                    PressHub_Social_Settings_Storage::get_worker_mode()
                ) );
                return false;
            }
            return true;
        }
        if ( ! self::engine_supported( $engine, $platform ) ) {
            PressHub_Social_Logger::warning( sprintf(
                '%s shorts are enabled but post #%d is posted as the full podcast: shorts need Pull Mode and the automation engine (or, for Facebook, the API engine with the Meta Page ID and token) (engine: %s, worker mode: %s).',
                self::platform_label( $platform ),
                $post_id,
                $engine,
                PressHub_Social_Settings_Storage::get_worker_mode()
            ) );
            return false;
        }
        return true;
    }

    public static function placeholder_copy( int $index, int $count ): string {
        return sprintf( '%s%d/%d: the script, audio and caption are being prepared]', self::PLACEHOLDER_PREFIX, $index + 1, $count );
    }

    public static function is_placeholder_copy( string $copy ): bool {
        return '' === trim( $copy ) || str_starts_with( $copy, self::PLACEHOLDER_PREFIX );
    }

    /**
     * Issue #189: when a new podcast post gets its shorts, cancel the shorts of earlier
     * podcast posts that have not been posted yet. A morning short left for 13:00 would
     * otherwise go out with 06:45 news while the noon edition is being published.
     * Test renders, and jobs already claimed by the worker, are left alone. Filter:
     * `presshub_social_tiktok_shorts_cancel_superseded` (default true).
     *
     * @param int $post_id The new podcast post.
     * @return int[] IDs of the cancelled jobs.
     */
    public static function cancel_superseded( int $post_id, string $platform = 'tiktok' ): array {
        $on = function_exists( 'apply_filters' ) ? (bool) apply_filters( 'presshub_social_tiktok_shorts_cancel_superseded', true, $post_id, $platform ) : true;
        if ( ! $on || $post_id <= 0 ) {
            return [];
        }
        $label     = in_array( $platform, [ 'instagram', 'facebook' ], true ) ? self::platform_label( $platform ) . ' Reel' : self::platform_label( $platform );
        $cancelled = [];
        foreach ( PressHub_Social_Queue::query_jobs( [ 'status' => 'pending', 'platform' => $platform, 'limit' => 100 ] ) as $job ) {
            $job_post = (int) ( $job['post_id'] ?? 0 );
            if ( $job_post === $post_id || $job_post <= 0 ) {
                continue;
            }
            $short = self::decode_metadata( $job['metadata'] ?? null )[ self::JOB_META_KEY ] ?? null;
            // Test renders and article shorts are never superseded by a podcast.
            if ( ! is_array( $short ) || ! empty( $short['test'] ) || self::SOURCE_ARTICLE === ( $short['source'] ?? '' ) ) {
                continue;
            }
            if ( PressHub_Social_Queue::cancel_job( (int) $job['id'] ) ) {
                $cancelled[] = (int) $job['id'];
                PressHub_Social_Logger::info( sprintf(
                    '%s short job #%d (post #%d, short %d/%d) cancelled: podcast post #%d is newer.',
                    $label,
                    (int) $job['id'],
                    $job_post,
                    (int) ( $short['index'] ?? 0 ) + 1,
                    (int) ( $short['count'] ?? 0 ),
                    $post_id
                ) );
            }
        }
        return $cancelled;
    }

    /**
     * Build the job rows for the shorts of a post: Shorts per Podcast jobs for a podcast
     * post, one job for an article.
     *
     * @param string|null $copy Post text of an article short (its usual AI caption); null
     *                          or '' uses the placeholder, filled with the plan's caption.
     * @return array<int, array> Job data arrays for PressHub_Social_Queue::enqueue().
     */
    public static function build_jobs( int $post_id, string $engine, ?string $media_url, ?string $media_type, int $start_time, bool $test = false, string $platform = 'tiktok', ?string $copy = null ): array {
        $article = self::SOURCE_ARTICLE === self::source_type( $post_id );
        $brief   = ! $article && PressHub_Social_Settings_Storage::get_tiktok_brief_enabled();
        $count   = ( $article || $brief ) ? 1 : PressHub_Social_Settings_Storage::get_tiktok_shorts_count();
        $spacing = $test ? 0 : PressHub_Social_Settings_Storage::get_tiktok_shorts_spacing_minutes() * 60;
        $jobs    = [];
        for ( $i = 0; $i < $count; $i++ ) {
            $meta = [ 'index' => $i, 'count' => $count ];
            if ( $article ) {
                $meta['source'] = self::SOURCE_ARTICLE;
            }
            if ( $brief ) {
                $meta['brief'] = true;
            }
            if ( $test ) {
                $meta['test'] = true;
            }
            $jobs[] = [
                'post_id'      => $post_id,
                'platform'     => $platform,
                'engine'       => $engine,
                'post_copy'    => ( $article && null !== $copy && '' !== trim( $copy ) ) ? $copy : self::placeholder_copy( $i, $count ),
                'media_url'    => $media_url,
                'media_type'   => $media_type,
                'scheduled_at' => gmdate( 'Y-m-d H:i:s', $start_time + ( $i * $spacing ) ),
                'status'       => 'pending',
                'metadata'     => [ self::JOB_META_KEY => $meta ],
            ];
        }
        return array_merge( $jobs, self::language_jobs( $jobs, $test ) );
    }

    /**
     * The copies of a post's short jobs in the other languages turned on (2.96.0): the same
     * platform, story and plan, marked `lang`, each language the language delay after the one
     * before it (a test render at once). Their post text is the translated caption. Only the
     * platforms in `presshub_social_shorts_language_platforms` get them (a test render always).
     *
     * @param array<int, array> $jobs The Greek jobs, as build_jobs() made them.
     * @return array<int, array>
     */
    public static function language_jobs( array $jobs, bool $test = false ): array {
        $out   = [];
        $delay = $test ? 0 : PressHub_Social_Settings_Storage::get_shorts_language_delay_minutes() * 60;
        // A test render is always made in every language; a platform left out of Platforms
        // for Other Languages keeps only its Greek short (2.143.67).
        $platforms = PressHub_Social_Settings_Storage::get_shorts_language_platforms();
        foreach ( PressHub_Social_Settings_Storage::get_shorts_languages() as $k => $lang ) {
            foreach ( $jobs as $job ) {
                if ( ! $test && ! in_array( (string) ( $job['platform'] ?? '' ), $platforms, true ) ) {
                    continue;
                }
                $meta                          = $job['metadata'][ self::JOB_META_KEY ];
                $meta['lang']                  = $lang;
                $job['metadata']               = [ self::JOB_META_KEY => $meta ];
                $job['post_copy']              = self::placeholder_copy( (int) $meta['index'], (int) $meta['count'] );
                $job['scheduled_at']           = gmdate( 'Y-m-d H:i:s', (int) strtotime( $job['scheduled_at'] . ' UTC' ) + ( $k + 1 ) * $delay );
                $out[]                         = $job;
            }
        }
        return $out;
    }

    /** Language of a short job made in another language (en, tr), or '' for a Greek one. */
    public static function language_of( array $job ): string {
        if ( ! self::is_short_job( $job ) ) {
            return '';
        }
        $lang = (string) ( self::decode_metadata( $job['metadata'] ?? null )[ self::JOB_META_KEY ]['lang'] ?? '' );
        return in_array( $lang, PressHub_Social_Settings_Storage::short_language_codes(), true ) ? $lang : '';
    }

    /** English name of a short language (English, Turkish). */
    public static function language_name( string $lang ): string {
        return class_exists( 'PressHub_AI_Podcast_Translations' ) && PressHub_AI_Podcast_Translations::is_language( $lang )
            ? PressHub_AI_Podcast_Translations::LANGUAGES[ $lang ]['name']
            : strtoupper( $lang );
    }

    /** End card line of a short in another language: "Full stories and sources at presshub.cy". */
    public static function language_end_card( string $lang ): string {
        $host = function_exists( 'home_url' ) && function_exists( 'wp_parse_url' ) ? (string) wp_parse_url( home_url(), PHP_URL_HOST ) : '';
        $host = '' !== $host ? (string) preg_replace( '/^www\./i', '', $host ) : 'presshub.cy';
        $line = class_exists( 'PressHub_AI_Podcast_Translations' ) && PressHub_AI_Podcast_Translations::is_language( $lang )
            ? (string) ( PressHub_AI_Podcast_Translations::LANGUAGES[ $lang ]['end_card'] ?? '' )
            : '';
        return '' !== $line ? sprintf( $line, $host ) : $host;
    }

    /**
     * Queue a test render of a post's shorts (a podcast's, or an article's one short): the
     * real prompts, voices and images, rendered by the worker into its output folder and
     * never posted.
     *
     * @return int[]|WP_Error IDs of the queued test jobs.
     */
    public static function enqueue_test_render( int $post_id ) {
        if ( '' === self::source_type( $post_id ) ) {
            return new WP_Error( 'tiktok_short_no_script', sprintf( 'post #%d is neither a Daily Briefing podcast post with a script nor an article with text.', $post_id ) );
        }
        if ( 'pull' !== PressHub_Social_Settings_Storage::get_worker_mode() ) {
            return new WP_Error( 'tiktok_short_needs_pull', 'test renders are made by the local worker, so the worker must be in Pull Mode.' );
        }

        $ids = [];
        foreach ( self::build_jobs( $post_id, 'automation', null, null, time(), true ) as $job ) {
            $id = PressHub_Social_Queue::enqueue( $job );
            if ( is_wp_error( $id ) ) {
                foreach ( $ids as $done ) {
                    PressHub_Social_Queue::cancel_job( $done );
                }
                return $id;
            }
            $ids[] = (int) $id;
        }
        self::schedule_prepare( $post_id );
        PressHub_Social_Logger::info( sprintf( 'Queued a test render of %d TikTok shorts for post #%d (jobs %s). They are rendered by the worker and not posted.', count( $ids ), $post_id, implode( ', ', $ids ) ) );
        return $ids;
    }

    /**
     * Whether a job is a test render of a short (rendered by the worker, never posted).
     */
    public static function is_test_job( array $job ): bool {
        if ( ! self::is_short_job( $job ) ) {
            return false;
        }
        return ! empty( self::decode_metadata( $job['metadata'] ?? null )[ self::JOB_META_KEY ]['test'] );
    }

    /** Error code of a short whose voice is out as a Gemini Batch job (2.113.0): not a failure. */
    const BATCH_WAITING = 'tiktok_short_batch_waiting';

    /**
     * Schedule the background preparation of a post's shorts (once at a time).
     */
    public static function schedule_prepare( int $post_id, int $delay = 0 ): void {
        if ( $post_id <= 0 || ! function_exists( 'wp_schedule_single_event' ) ) {
            return;
        }
        $args = [ $post_id ];
        if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::PREPARE_HOOK, $args ) ) {
            return;
        }
        wp_schedule_single_event( time() + max( 0, $delay ), self::PREPARE_HOOK, $args );
    }

    /** Platforms that get the shorts. */
    public const PLATFORMS = [ 'tiktok', 'instagram', 'facebook', 'youtube', 'twitter' ];

    /**
     * Platforms whose short is posted in addition to the usual post instead of replacing
     * it: YouTube takes only videos, and Facebook keeps its link post next to the Reel. A
     * failed short there fails; it never falls back to a classic post.
     */
    public const EXTRA_PLATFORMS = [ 'facebook', 'youtube' ];

    /** Name of a shorts platform for log lines. */
    public static function platform_label( string $platform ): string {
        $labels = [ 'tiktok' => 'TikTok', 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'youtube' => 'YouTube', 'twitter' => 'X' ];
        return $labels[ $platform ] ?? ucfirst( $platform );
    }

    /** Whether a failed article short of this job may become the platform's classic post. */
    public static function has_classic_fallback( array $job ): bool {
        // Photo slides are an extra TikTok post: the classic post is the short's (or none).
        // A short in another language is an extra post too: the Greek job falls back.
        return ! in_array( (string) ( $job['platform'] ?? '' ), self::EXTRA_PLATFORMS, true ) && ! self::is_slides_job( $job ) && '' === self::language_of( $job );
    }

    /** Whether a job is a TikTok photo slide post (#333) rather than a video short. */
    public static function is_slides_job( array $job ): bool {
        if ( 'tiktok' !== ( $job['platform'] ?? '' ) || ! self::is_short_job( $job ) ) {
            return false;
        }
        return self::FORMAT_SLIDES === ( self::decode_metadata( $job['metadata'] ?? null )[ self::JOB_META_KEY ]['format'] ?? '' );
    }

    /**
     * Whether a post gets TikTok photo slides: the switch is on, the post has shorts
     * material (a podcast, or an article with Article Shorts on and its prompt set), and
     * TikTok goes through the worker (automation engine, Pull Mode).
     *
     * @param bool $log Whether to log the warning when the engine or worker mode rules them out.
     */
    public static function slides_wanted( int $post_id, string $engine, bool $log = true ): bool {
        if ( ! PressHub_Social_Settings_Storage::get_tiktok_slides_enabled() ) {
            return false;
        }
        $source = self::source_type( $post_id );
        if ( '' === $source ) {
            return false;
        }
        if ( self::SOURCE_ARTICLE === $source && ( ! PressHub_Social_Settings_Storage::get_tiktok_article_shorts_enabled() || '' === PressHub_Social_Settings_Storage::get_tiktok_article_short_prompt() ) ) {
            return false;
        }
        // A podcast's daily brief is one video; it is not posted again as photo slides.
        if ( self::SOURCE_ARTICLE !== $source && PressHub_Social_Settings_Storage::get_tiktok_brief_enabled() ) {
            return false;
        }
        if ( 'pull' !== PressHub_Social_Settings_Storage::get_worker_mode() || 'automation' !== $engine ) {
            if ( ! $log ) {
                return false;
            }
            PressHub_Social_Logger::warning( sprintf(
                'TikTok Photo Slides are on but post #%d gets none: they need Pull Mode and the TikTok automation engine (engine: %s, worker mode: %s).',
                $post_id,
                $engine,
                PressHub_Social_Settings_Storage::get_worker_mode()
            ) );
            return false;
        }
        return true;
    }

    /**
     * The photo slide jobs of a post: one per short (Shorts per Podcast for a podcast, one
     * for an article), each halfway between two shorts so the TikTok posts alternate.
     * Their text is the plan's caption, filled in at claim time.
     *
     * @param int         $start_time Unix time of the post's first TikTok short (or TikTok post).
     * @param string|null $copy       Post text of an article's slides (its usual TikTok caption);
     *                                null or '' uses the placeholder, filled with the plan's caption.
     * @param bool        $between    Halfway between two shorts (true), or on each story's own
     *                                slot when TikTok gets no shorts (false).
     * @return array<int, array> Job data arrays for PressHub_Social_Queue::enqueue().
     */
    public static function build_slides_jobs( int $post_id, int $start_time, ?string $copy = null, bool $between = true ): array {
        $article = self::SOURCE_ARTICLE === self::source_type( $post_id );
        if ( ! $article && PressHub_Social_Settings_Storage::get_tiktok_brief_enabled() ) {
            return []; // The daily brief gets no photo slides.
        }
        $count   = $article ? 1 : PressHub_Social_Settings_Storage::get_tiktok_shorts_count();
        $spacing = PressHub_Social_Settings_Storage::get_tiktok_shorts_spacing_minutes() * 60;
        $offset  = $between ? (int) floor( $spacing / 2 ) : 0;
        $jobs    = [];
        for ( $i = 0; $i < $count; $i++ ) {
            $meta = [ 'index' => $i, 'count' => $count, 'format' => self::FORMAT_SLIDES ];
            if ( $article ) {
                $meta['source'] = self::SOURCE_ARTICLE;
            }
            $jobs[] = [
                'post_id'      => $post_id,
                'platform'     => 'tiktok',
                'engine'       => 'automation',
                'post_copy'    => ( $article && null !== $copy && '' !== trim( $copy ) ) ? $copy : self::placeholder_copy( $i, $count ),
                'media_url'    => null,
                'media_type'   => null,
                'scheduled_at' => gmdate( 'Y-m-d H:i:s', $start_time + $offset + ( $i * $spacing ) ),
                'status'       => 'pending',
                'metadata'     => [ self::JOB_META_KEY => $meta ],
            ];
        }
        return $jobs;
    }

    /** Whether a job is one of a podcast's TikTok story posts (2.85.0). */
    public static function is_story_post_job( array $job ): bool {
        if ( ! self::is_short_job( $job ) ) {
            return false;
        }
        return ! empty( self::decode_metadata( $job['metadata'] ?? null )[ self::JOB_META_KEY ]['story_post'] );
    }

    /**
     * Whether TikTok also gets the full podcast next to the daily brief: the switch is on,
     * the post is a podcast and Podcast Shorts Format is the daily brief.
     */
    public static function full_podcast_wanted( int $post_id ): bool {
        return PressHub_Social_Settings_Storage::get_tiktok_full_podcast_enabled()
            && PressHub_Social_Settings_Storage::get_tiktok_brief_enabled()
            && '' !== self::source_type( $post_id )
            && self::SOURCE_ARTICLE !== self::source_type( $post_id );
    }

    /**
     * Whether a podcast post gets TikTok story posts: TikTok Story Posts above 0, the post
     * is a podcast, Podcast Shorts Format is the daily brief (with one short per story the
     * stories are already posted one by one), and TikTok goes through the worker.
     */
    public static function story_posts_wanted( int $post_id, string $engine ): bool {
        if ( PressHub_Social_Settings_Storage::get_tiktok_story_posts() <= 0 || ! PressHub_Social_Settings_Storage::get_tiktok_brief_enabled() ) {
            return false;
        }
        $source = self::source_type( $post_id );
        if ( '' === $source || self::SOURCE_ARTICLE === $source ) {
            return false;
        }
        if ( 'pull' !== PressHub_Social_Settings_Storage::get_worker_mode() || 'automation' !== $engine ) {
            PressHub_Social_Logger::warning( sprintf(
                'TikTok Story Posts are on but podcast post #%d gets none: they need Pull Mode and the TikTok automation engine (engine: %s, worker mode: %s).',
                $post_id,
                $engine,
                PressHub_Social_Settings_Storage::get_worker_mode()
            ) );
            return false;
        }
        return true;
    }

    /**
     * The format of story post $index: TikTok Story Post Format, with "random" picking a
     * video short or photo slides for each post.
     */
    public static function story_post_format( int $index ): string {
        $format = PressHub_Social_Settings_Storage::get_tiktok_story_posts_format();
        if ( 'random' === $format ) {
            $format = random_int( 0, 1 ) ? 'slides' : 'video';
        }
        if ( function_exists( 'apply_filters' ) ) {
            $format = (string) apply_filters( 'presshub_social_tiktok_story_post_format', $format, $index );
        }
        return 'slides' === $format ? self::FORMAT_SLIDES : 'video';
    }

    /**
     * The TikTok story post jobs of a podcast post (2.85.0): TikTok Story Posts jobs of one
     * story each, the first one Time Between Shorts after $start_time (the brief's slot) and
     * the next ones the same spacing apart. Their text is the plan's caption, filled in at
     * claim time.
     *
     * @return array<int, array> Job data arrays for PressHub_Social_Queue::enqueue().
     */
    public static function build_story_post_jobs( int $post_id, int $start_time ): array {
        $count   = PressHub_Social_Settings_Storage::get_tiktok_story_posts();
        $spacing = PressHub_Social_Settings_Storage::get_tiktok_shorts_spacing_minutes() * 60;
        $jobs    = [];
        for ( $i = 0; $i < $count; $i++ ) {
            $meta = [ 'index' => $i, 'count' => $count, 'story_post' => true ];
            if ( self::FORMAT_SLIDES === self::story_post_format( $i ) ) {
                $meta['format'] = self::FORMAT_SLIDES;
            }
            $jobs[] = [
                'post_id'      => $post_id,
                'platform'     => 'tiktok',
                'engine'       => 'automation',
                'post_copy'    => self::placeholder_copy( $i, $count ),
                'media_url'    => null,
                'media_type'   => null,
                'scheduled_at' => gmdate( 'Y-m-d H:i:s', $start_time + ( ( $i + 1 ) * $spacing ) ),
                'status'       => 'pending',
                'metadata'     => [ self::JOB_META_KEY => $meta ],
            ];
        }
        // Evening Story Post (2.97.0): the last story post of a late podcast goes out in the
        // evening peak instead of the late afternoon (its YouTube Short follows it).
        $last = count( $jobs ) - 1;
        if ( $last >= 0 && class_exists( 'PressHub_Social_Posting_Times' ) ) {
            $due     = (int) strtotime( $jobs[ $last ]['scheduled_at'] . ' UTC' );
            $evening = PressHub_Social_Posting_Times::evening_time( $due );
            if ( $evening !== $due ) {
                $jobs[ $last ]['scheduled_at'] = gmdate( 'Y-m-d H:i:s', $evening );
            }
        }
        return $jobs;
    }

    /**
     * The YouTube Shorts of a podcast's story posts (2.88.0): one per TikTok story post job
     * in $tiktok_jobs, the same story (index and count) $offset seconds after it, always a
     * video short (YouTube takes no photo posts).
     *
     * @param array<int, array> $tiktok_jobs Job data from build_story_post_jobs().
     * @return array<int, array> Job data arrays for PressHub_Social_Queue::enqueue().
     */
    public static function youtube_story_post_jobs( array $tiktok_jobs, string $engine, int $offset ): array {
        $jobs = [];
        foreach ( $tiktok_jobs as $job ) {
            $meta = (array) ( $job['metadata'][ self::JOB_META_KEY ] ?? [] );
            unset( $meta['format'] );
            $at     = strtotime( (string) $job['scheduled_at'] . ' UTC' ) ?: time();
            $jobs[] = array_merge( $job, [
                'platform'     => 'youtube',
                'engine'       => $engine,
                'scheduled_at' => gmdate( 'Y-m-d H:i:s', $at + max( 0, $offset ) ),
                'metadata'     => [ self::JOB_META_KEY => $meta ],
            ] );
        }
        return $jobs;
    }

    /**
     * The script of a short cut into slide texts: speaker tags removed, whole sentences
     * grouped to about $words words each. When that makes more than $max slides, each
     * slide takes more words so the whole script still fits; a sentence much longer than
     * a slide is cut between words.
     *
     * @return string[]
     */
    public static function slide_texts( string $script, int $words, int $max ): array {
        $text = (string) preg_replace( '/\[\s*SPEAKER_[12]\s*\]\s*:/iu', ' ', $script );
        $text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
        if ( '' === $text ) {
            return [];
        }
        $max   = max( 1, $max );
        $total = count( preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: [] );
        $words = max( 1, $words, (int) ceil( $total / $max ) );
        // Greek uses ";" as its question mark.
        $sentences = preg_split( '/(?<=[.!?;…])\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: [ $text ];

        $pieces = [];
        foreach ( $sentences as $sentence ) {
            $sw = preg_split( '/\s+/u', trim( $sentence ), -1, PREG_SPLIT_NO_EMPTY ) ?: [];
            if ( count( $sw ) > (int) ceil( $words * 1.5 ) ) {
                foreach ( array_chunk( $sw, $words ) as $chunk ) {
                    $pieces[] = $chunk;
                }
            } else {
                $pieces[] = $sw;
            }
        }

        $slides  = [];
        $current = [];
        foreach ( $pieces as $piece ) {
            if ( ! empty( $current ) && count( $current ) + count( $piece ) > $words ) {
                $slides[] = implode( ' ', $current );
                $current  = [];
            }
            $current = array_merge( $current, $piece );
        }
        if ( ! empty( $current ) ) {
            $slides[] = implode( ' ', $current );
        }
        if ( count( $slides ) > $max ) {
            // Whole sentences can still leave one slide too many: join the overflow onto the last.
            $head   = array_slice( $slides, 0, $max - 1 );
            $head[] = implode( ' ', array_slice( $slides, $max - 1 ) );
            $slides = $head;
        }
        return $slides;
    }

    /** TikTok sound search words for a story's mood, or '' to keep TikTok's own sound. */
    public static function sound_query( string $mood ): string {
        $lines = PressHub_Social_TikTok_Music::parse_prompts( PressHub_Social_Settings_Storage::get_tiktok_slides_sounds(), true );
        return mb_substr( trim( (string) ( $lines[ strtolower( trim( $mood ) ) ] ?? '' ) ), 0, 80 );
    }

    public static function is_short_job( array $job ): bool {
        if ( ! in_array( $job['platform'] ?? '', self::PLATFORMS, true ) ) {
            return false;
        }
        $meta = self::decode_metadata( $job['metadata'] ?? null );
        return is_array( $meta[ self::JOB_META_KEY ] ?? null ) && isset( $meta[ self::JOB_META_KEY ]['index'] );
    }

    /**
     * Whether a short job has its audio (with turn timings), hook, caption and images
     * prepared. A job prepared before turn timings and images existed is prepared again
     * (the turn audio comes from the disk cache).
     */
    public static function is_ready( array $job ): bool {
        $short = self::decode_metadata( $job['metadata'] ?? null )[ self::JOB_META_KEY ] ?? null;
        if ( is_array( $short ) && self::FORMAT_SLIDES === ( $short['format'] ?? '' ) ) {
            // Photo slides have no voice: the script, hook, caption and images are enough.
            return '' !== trim( (string) ( $short['script'] ?? '' ) )
                && is_array( $short['images'] ?? null )
                && '' !== trim( (string) ( $short['hook'] ?? '' ) )
                && '' !== trim( (string) ( $short['caption'] ?? '' ) );
        }
        return is_array( $short )
            && ! empty( $short['audio']['audio_url'] )
            && ! empty( $short['audio']['segments'] )
            && is_array( $short['images'] ?? null )
            && '' !== trim( (string) ( $short['hook'] ?? '' ) )
            && '' !== trim( (string) ( $short['caption'] ?? '' ) );
    }

    /**
     * Seconds the worker's video of a prepared short lasts: the end of its last spoken
     * turn plus the worker's tail. 0.0 when unknown.
     */
    public static function video_seconds( array $job ): float {
        $short    = self::decode_metadata( $job['metadata'] ?? null )[ self::JOB_META_KEY ] ?? null;
        $segments = is_array( $short ) ? (array) ( $short['audio']['segments'] ?? [] ) : [];
        $end      = 0.0;
        foreach ( $segments as $segment ) {
            if ( is_array( $segment ) ) {
                $end = max( $end, (float) ( $segment['end'] ?? 0 ) );
            }
        }
        return $end > 0 ? $end + self::WORKER_TAIL_SECONDS : 0.0;
    }

    /**
     * Why a prepared X short cannot go to X, or '': X takes videos of up to
     * TWITTER_MAX_VIDEO_SECONDS from a standard account (filter
     * `presshub_social_twitter_max_video_seconds`, e.g. 600 for Premium).
     */
    public static function twitter_max_seconds(): int {
        $max = function_exists( 'apply_filters' ) ? (int) apply_filters( 'presshub_social_twitter_max_video_seconds', self::TWITTER_MAX_VIDEO_SECONDS ) : self::TWITTER_MAX_VIDEO_SECONDS;
        return max( 0, $max );
    }

    public static function too_long_for_twitter( array $job ): string {
        if ( 'twitter' !== ( $job['platform'] ?? '' ) || ! self::is_short_job( $job ) ) {
            return '';
        }
        $max     = self::twitter_max_seconds();
        $seconds = self::video_seconds( $job );
        if ( $max <= 0 || $seconds <= $max ) {
            return '';
        }
        return sprintf( 'the video is %d seconds long and X takes videos of up to %d seconds.', (int) ceil( $seconds ), $max );
    }

    /**
     * The generated caption of a prepared short job, or '' before preparation.
     */
    public static function generated_caption( array $job ): string {
        $short = self::decode_metadata( $job['metadata'] ?? null )[ self::JOB_META_KEY ] ?? null;
        return is_array( $short ) ? trim( (string) ( $short['caption'] ?? '' ) ) : '';
    }

    /**
     * Numbers spelled out in words written as digits (PressHub_AI_Number_Digits), for the
     * text a short is posted with: its caption, hook and video title. The script is never
     * passed through it, so the voice reads what the plan wrote.
     */
    public static function digits( string $text ): string {
        return class_exists( 'PressHub_AI_Number_Digits' ) ? PressHub_AI_Number_Digits::apply( $text ) : $text;
    }

    /**
     * Timed turns for the worker's on-screen captions, with numbers spelled out in words
     * written as digits (2.99.1). Only the copy sent to the worker changes: the stored
     * segments, the audio and its timings stay as they are, and the worker spreads each
     * turn's words over the turn, so fewer words still fill the same time.
     *
     * @param array<int, mixed> $segments Timed turns ({speaker, text, start, end, ...}).
     * @return array<int, mixed>
     */
    public static function caption_segments( array $segments ): array {
        return array_values( array_map( static function ( $s ) {
            if ( is_array( $s ) && isset( $s['text'] ) ) {
                $s['text'] = self::digits( (string) $s['text'] );
            }
            return $s;
        }, $segments ) );
    }

    /**
     * Attach a prepared short's audio, caption and on-screen hook to a claimed job.
     * Makes no LLM or TTS call: an unprepared job is an error (claims skip those).
     *
     * @return array|WP_Error
     */
    public static function attach_short( array $job ) {
        if ( ! self::is_short_job( $job ) ) {
            return $job;
        }
        $job_id = (int) ( $job['id'] ?? 0 );
        if ( ! self::is_ready( $job ) ) {
            return self::fail( $job_id, new WP_Error( 'tiktok_short_not_ready', 'the short has not been prepared yet.' ) );
        }

        $short = self::decode_metadata( $job['metadata'] ?? null )[ self::JOB_META_KEY ];

        // The placeholder becomes the short's caption; a copy an editor wrote stays.
        $copy = (string) ( $job['post_copy'] ?? '' );
        if ( self::is_placeholder_copy( $copy ) ) {
            $copy = self::digits( (string) $short['caption'] );
            if ( $job_id > 0 ) {
                PressHub_Social_Queue::update_job_copy( $job_id, $copy );
            }
        }

        if ( self::FORMAT_SLIDES === ( $short['format'] ?? '' ) ) {
            return self::attach_slides( $job, $short, $copy );
        }

        // An X post fits X's length and links the post (a brief's caption has no link).
        if ( 'twitter' === ( $job['platform'] ?? '' ) && class_exists( 'PressHub_Social_AI_Copywriter' ) ) {
            $post_id = (int) ( $job['post_id'] ?? 0 );
            $url     = $post_id > 0 && function_exists( 'get_permalink' ) ? (string) get_permalink( $post_id ) : '';
            $fitted  = PressHub_Social_AI_Copywriter::sanitize_twitter_copy( $copy, $url, '' !== $url );
            if ( '' !== $fitted && $fitted !== $copy ) {
                $copy = $fitted;
                if ( $job_id > 0 ) {
                    PressHub_Social_Queue::update_job_copy( $job_id, $copy );
                }
            }
        }

        $job['post_copy']    = $copy;
        $job['test_render']  = ! empty( $short['test'] );
        $job['audio_url']    = (string) $short['audio']['audio_url'];
        $job['video_title']  = self::digits( (string) $short['hook'] );
        $job['tiktok_short'] = [
            'index' => (int) $short['index'],
            // Stories the plan actually has (surplus jobs are cancelled), for the n/N badge.
            'count' => (int) ( $short['total'] ?? $short['count'] ?? 0 ),
            'topic'    => (string) ( $short['topic'] ?? '' ),
            'hook'     => self::digits( (string) $short['hook'] ),
            'images'   => array_values( array_filter( array_map( fn( $img ) => is_array( $img ) ? (string) ( $img['url'] ?? '' ) : '', (array) ( $short['images'] ?? [] ) ) ) ),
            'segments' => self::caption_segments( (array) ( $short['audio']['segments'] ?? [] ) ),
        ];
        if ( self::SOURCE_ARTICLE === ( $short['source'] ?? '' ) ) {
            $job['tiktok_short']['source'] = self::SOURCE_ARTICLE;
            $job['tiktok_short']['badge']  = self::article_badge( (int) ( $job['post_id'] ?? 0 ) );
            // Trending roundup: the posts as cards, on screen while the voice talks about them.
            $spans = class_exists( 'PressHub_Social_Trending_Short' ) ? PressHub_Social_Trending_Short::card_spans( $short ) : [];
            if ( ! empty( $spans ) ) {
                $job['tiktok_short']['cards']      = array_values( (array) $short['post_cards'] );
                $job['tiktok_short']['card_spans'] = $spans;
            }
        } elseif ( ! empty( $short['brief'] ) ) {
            $job['tiktok_short']['badge'] = self::BRIEF_BADGE;
            $sequence                     = self::brief_image_sequence( $short );
            if ( ! empty( $sequence ) ) {
                $job['tiktok_short']['images'] = $sequence;
            }
        }
        // A short in another language: its badge and end card in that language.
        $lang = self::language_of( $job );
        if ( '' !== $lang ) {
            $words = self::LANGUAGE_TEXT[ $lang ] ?? [ 'story' => strtoupper( $lang ), 'follow' => '' ];
            $job['tiktok_short']['lang']            = $lang;
            $job['tiktok_short']['end_card_line']   = self::language_end_card( $lang );
            $job['tiktok_short']['end_card_follow'] = (string) $words['follow'];
            $badge = trim( (string) ( $short['badge'] ?? '' ) );
            if ( '' === $badge ) {
                // A podcast story short: "NEWS 2/3" where the Greek one shows ΕΙΔΗΣΗ 2/3.
                $count = (int) $job['tiktok_short']['count'];
                $badge = $count > 0 ? sprintf( '%s %d/%d', $words['story'], $job['tiktok_short']['index'] + 1, $count ) : sprintf( '%s %d', $words['story'], $job['tiktok_short']['index'] + 1 );
            }
            $job['tiktok_short']['badge'] = $badge;
        }
        if ( 'twitter' === ( $job['platform'] ?? '' ) ) {
            $job['tiktok_short']['max_seconds'] = self::twitter_max_seconds();
        }
        // One track per story, not per job: every platform's copy of the story then has the
        // same music, so the worker renders the video once and reuses it.
        $job['tiktok_short'] = array_merge( $job['tiktok_short'], self::music_for( $short, self::story_seed( $job ) ) );
        return $job;
    }

    /**
     * The claim payload of a photo slide job: `tiktok_slides` with the slide texts, story
     * images, title, badge and sound search, and no audio (the worker posts the slides as
     * a TikTok photo post). The job never carries `tiktok_short`, so it is not a video.
     */
    private static function attach_slides( array $job, array $short, string $copy ): array {
        $max    = PressHub_Social_Settings_Storage::get_tiktok_slides_max();
        // The worker adds the title slide and the closing slide.
        $texts  = self::slide_texts( self::digits( (string) $short['script'] ), PressHub_Social_Settings_Storage::get_tiktok_slides_words(), max( 1, $max - 2 ) );
        $mood   = (string) ( $short['mood'] ?? '' );
        $slides = [
            'index'       => (int) $short['index'],
            'count'       => (int) ( $short['total'] ?? $short['count'] ?? 0 ),
            'topic'       => (string) ( $short['topic'] ?? '' ),
            'hook'        => self::digits( (string) $short['hook'] ),
            'slides'      => $texts,
            'images'      => array_values( array_filter( array_map( fn( $img ) => is_array( $img ) ? (string) ( $img['url'] ?? '' ) : '', (array) ( $short['images'] ?? [] ) ) ) ),
            'mood'        => $mood,
            'sound_query' => self::sound_query( $mood ),
            'max_slides'  => $max,
        ];
        if ( self::SOURCE_ARTICLE === ( $short['source'] ?? '' ) ) {
            $slides['source'] = self::SOURCE_ARTICLE;
            $slides['badge']  = self::article_badge( (int) ( $job['post_id'] ?? 0 ) );
        }
        $job['post_copy']     = $copy;
        $job['tiktok_slides'] = $slides;
        return $job;
    }

    /**
     * The post's primary category name: its first category that is not Uncategorized,
     * or '' when it has none. Shared by the article short prompt and its badge.
     */
    public static function primary_category( int $post_id ): string {
        if ( $post_id <= 0 || ! function_exists( 'get_the_category' ) ) {
            return '';
        }
        $cats = get_the_category( $post_id );
        // The site's default category (Uncategorized, Χωρίς κατηγορία, or whatever it was
        // renamed to) is not a real category.
        $default_id = function_exists( 'get_option' ) ? (int) get_option( 'default_category', 0 ) : 0;
        foreach ( is_array( $cats ) ? $cats : [] as $cat ) {
            $cat_name = is_object( $cat ) ? (string) ( $cat->name ?? '' ) : ( is_array( $cat ) ? (string) ( $cat['name'] ?? '' ) : '' );
            $slug     = is_object( $cat ) ? (string) ( $cat->slug ?? '' ) : ( is_array( $cat ) ? (string) ( $cat['slug'] ?? '' ) : '' );
            $term_id  = is_object( $cat ) ? (int) ( $cat->term_id ?? 0 ) : ( is_array( $cat ) ? (int) ( $cat['term_id'] ?? 0 ) : 0 );
            $lc_name  = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $cat_name ), 'UTF-8' ) : strtolower( trim( $cat_name ) );
            if ( '' === trim( $cat_name ) || 'uncategorized' === $slug || 'uncategorized' === $lc_name || 'χωρίς κατηγορία' === $lc_name ) {
                continue;
            }
            if ( $default_id > 0 && $term_id === $default_id ) {
                continue;
            }
            return trim( $cat_name );
        }
        return '';
    }

    /**
     * On-screen badge of an article short: the post's primary category in capitals
     * without accents (e.g. ΑΠΟΨΗ), or ΑΡΘΡΟ.
     */
    public static function article_badge( int $post_id ): string {
        $name = self::primary_category( $post_id );
        if ( '' === $name ) {
            $name = 'Άρθρο';
        }
        $name = mb_strtoupper( $name, 'UTF-8' );
        return strtr( $name, [ 'Ά' => 'Α', 'Έ' => 'Ε', 'Ή' => 'Η', 'Ί' => 'Ι', 'Ό' => 'Ο', 'Ύ' => 'Υ', 'Ώ' => 'Ω', 'Ϊ' => 'Ι', 'Ϋ' => 'Υ' ] );
    }

    /**
     * Seed that picks a story's music track: the same for every platform's job of one story
     * (post and story index), different between the stories of a post.
     */
    public static function story_seed( array $job ): int {
        $short = self::decode_metadata( $job['metadata'] ?? null )[ self::JOB_META_KEY ] ?? [];
        $post  = (int) ( $job['post_id'] ?? 0 );
        $index = (int) ( is_array( $short ) ? ( $short['index'] ?? 0 ) : 0 );
        return $post > 0 ? $post * 100 + $index : (int) ( $job['id'] ?? 0 );
    }

    /**
     * Background music for a claimed short: the story's mood and one of that mood's
     * tracks, or nothing when music is off, the mood is `none` or the mood has no track
     * yet (a WARNING, the short is still rendered).
     *
     * @return array{mood?:string,music_url?:string,music_volume?:float}
     */
    public static function music_for( array $short, int $job_id ): array {
        if ( ! PressHub_Social_Settings_Storage::get_tiktok_shorts_music_enabled() ) {
            return [];
        }
        $mood = PressHub_Social_TikTok_Music::normalize_mood( $short['mood'] ?? '' );
        if ( PressHub_Social_TikTok_Music::NO_MUSIC === $mood ) {
            return [ 'mood' => $mood ];
        }
        $url = PressHub_Social_TikTok_Music::pick_track( $mood, $job_id );
        if ( '' === $url ) {
            PressHub_Social_Logger::warning( sprintf( 'TikTok short job #%d has no %s music track, so it is rendered without music. Generate the tracks in PressHub → Social settings → Automation Worker → Generate Music Tracks.', $job_id, $mood ) );
            return [ 'mood' => $mood ];
        }
        return [
            'mood'         => $mood,
            'music_url'    => $url,
            'music_volume' => round( PressHub_Social_Settings_Storage::get_tiktok_shorts_music_volume() / 100, 3 ),
        ];
    }

    /**
     * Prepare the shorts of a podcast post: the plan, then each pending job's audio.
     * Runs from WP-Cron. Failures go through the queue's retry budget.
     */
    public static function prepare_post( $post_id ): void {
        $post_id = (int) $post_id;
        $lock    = 'presshub_social_tiktok_shorts_lock_' . $post_id;
        if ( function_exists( 'get_transient' ) && get_transient( $lock ) ) {
            PressHub_Social_Logger::info( sprintf( 'TikTok shorts for post #%d are already being prepared.', $post_id ) );
            return;
        }
        if ( function_exists( 'set_transient' ) ) {
            set_transient( $lock, 1, 1800 ); // TTS plus image generation for every short.
        }

        try {
            self::run_prepare( $post_id );
        } finally {
            if ( function_exists( 'delete_transient' ) ) {
                delete_transient( $lock );
            }
        }
    }

    private static function run_prepare( int $post_id ): void {
        $all     = array_values( array_filter( PressHub_Social_Queue::get_jobs_for_post( $post_id ), [ __CLASS__, 'is_short_job' ] ) );
        $pending = array_values( array_filter( $all, fn( $j ) => 'pending' === ( $j['status'] ?? '' ) && ! self::is_ready( $j ) ) );
        if ( empty( $pending ) ) {
            return;
        }

        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- background cron; TTS is paced by the shared rate limiter.
        }

        $date = (string) get_post_meta( $post_id, '_presshub_briefing_date', true );
        if ( '' === $date ) {
            $date = function_exists( 'get_the_date' ) ? (string) get_the_date( 'Y-m-d', $post_id ) : '';
        }
        if ( '' === $date ) {
            $date = gmdate( 'Y-m-d' );
        }

        // A podcast's daily brief and its TikTok story posts (2.85.0) are two plans: each
        // group of jobs gets its own plan, voices and images.
        $groups = [];
        foreach ( $all as $j ) {
            $groups[ self::job_group( $j ) ][] = $j;
        }
        $failures = [];
        foreach ( $groups as $group => $group_all ) {
            $group_pending = array_values( array_filter( $pending, fn( $j ) => self::job_group( $j ) === $group ) );
            if ( ! empty( $group_pending ) ) {
                $failures = array_merge( $failures, self::prepare_group( $post_id, $group_all, $group_pending, 'story_posts' === $group, $date ) );
            }
        }

        self::handle_failures( $post_id, $failures );
    }

    /** The plan a short job belongs to: the brief, the TikTok story posts, or the shorts. */
    private static function job_group( array $job ): string {
        $meta = self::decode_metadata( $job['metadata'] ?? null )[ self::JOB_META_KEY ] ?? [];
        if ( ! empty( $meta['story_post'] ) ) {
            return 'story_posts';
        }
        return ! empty( $meta['brief'] ) ? 'brief' : 'shorts';
    }

    /**
     * Prepare one plan's jobs: the plan, then each pending job's audio and images.
     *
     * @return array<int, array{0: array, 1: WP_Error}> Jobs whose preparation failed.
     */
    private static function prepare_group( int $post_id, array $all, array $pending, bool $story_posts, string $date ): array {
        // The plan covers as many stories as jobs were queued, and the format they were
        // queued in, whatever the live settings say now.
        $count = 0;
        $brief = false;
        foreach ( $all as $j ) {
            $meta  = self::decode_metadata( $j['metadata'] ?? null )[ self::JOB_META_KEY ];
            $count = max( $count, (int) ( $meta['count'] ?? 0 ), (int) $meta['index'] + 1 );
            $brief = $brief || ! empty( $meta['brief'] );
        }

        $platforms = array_values( array_unique( array_map( fn( $j ) => (string) ( $j['platform'] ?? '' ), $all ) ) );
        $plan      = self::get_plan( $post_id, $count, $brief, $platforms, $story_posts );
        if ( is_wp_error( $plan ) && PressHub_Social_Post_Gate::BLOCKED_CODE === $plan->get_error_code() ) {
            foreach ( $pending as $job ) {
                PressHub_Social_Post_Gate::block_job( (int) $job['id'], $plan->get_error_message() );
            }
            return [];
        }
        if ( is_wp_error( $plan ) ) {
            return array_map( fn( $j ) => [ $j, $plan ], $pending );
        }

        $audio_by_index  = [];
        $images_by_index = [];
        foreach ( $all as $existing ) {
            $em   = self::decode_metadata( $existing['metadata'] ?? null )[ self::JOB_META_KEY ] ?? [];
            $eidx = isset( $em['index'] ) ? (int) $em['index'] : -1;
            if ( $eidx < 0 ) {
                continue;
            }
            // Audio is per language; story images are shared by every language.
            $akey = self::language_of( $existing ) . ':' . $eidx;
            if ( ! empty( $em['audio']['audio_url'] ) && ! empty( $em['audio']['segments'] ) && ! isset( $audio_by_index[ $akey ] ) ) {
                $audio_by_index[ $akey ] = $em['audio'];
            }
            if ( is_array( $em['images'] ?? null ) && ! empty( $em['images_hash'] ) && ! isset( $images_by_index[ $eidx ] ) ) {
                $images_by_index[ $eidx ] = [ 'hash' => (string) $em['images_hash'], 'images' => $em['images'] ];
            }
        }

        $failures = [];
        foreach ( $pending as $job ) {
            $job_id   = (int) $job['id'];
            $metadata = self::decode_metadata( $job['metadata'] ?? null );
            $index    = (int) $metadata[ self::JOB_META_KEY ]['index'];
            $short    = $plan['shorts'][ $index ] ?? null;

            if ( ! is_array( $short ) ) {
                PressHub_Social_Queue::cancel_job( $job_id );
                if ( ! empty( $plan['skipped'] ) ) {
                    // Story repeats: the plan left this story out because it was already told.
                    $note = PressHub_Social_Story_Check::describe( (array) $plan['skipped'] );
                    PressHub_Social_Queue::update_job( $job_id, [ 'last_error' => 'Not posted: story already posted. ' . $note ] );
                    PressHub_Social_Logger::info( sprintf( 'TikTok short job #%d (%s) cancelled: the plan for post #%d has %d stories after leaving out stories already posted (%s).', $job_id, (string) ( $job['platform'] ?? '' ), $post_id, count( $plan['shorts'] ), $note ) );
                } else {
                    PressHub_Social_Logger::warning( sprintf( 'TikTok short job #%d cancelled: the plan for post #%d has %d stories, so story %d does not exist.', $job_id, $post_id, count( $plan['shorts'] ), $index + 1 ) );
                }
                continue;
            }

            // #575: keep the Greek short so a translated job running first still names
            // and describes the shared story image in the base language.
            $base_short = $short;
            $slides_job = self::FORMAT_SLIDES === ( $metadata[ self::JOB_META_KEY ]['format'] ?? '' );
            $lang       = self::language_of( $job );
            if ( '' !== $lang && ! $slides_job ) {
                // The Greek story in this language: same plan, images and story key.
                $badge = ! empty( $short['brief'] ) ? self::BRIEF_BADGE : ( self::SOURCE_ARTICLE === ( $metadata[ self::JOB_META_KEY ]['source'] ?? '' ) ? self::article_badge( $post_id ) : '' );
                $short = self::translate_short( $post_id, $short, $lang, self::job_group( $job ) . ':' . $index, $badge );
                if ( is_wp_error( $short ) ) {
                    $failures[] = [ $job, $short ];
                    continue;
                }
            }
            $akey                = $lang . ':' . $index;
            $expected_audio_hash = self::audio_hash( $short['script'], $lang );
            if ( $slides_job ) {
                $audio = null; // Photo slides carry the script as text, not as speech.
            } elseif ( isset( $audio_by_index[ $akey ] ) && ( $audio_by_index[ $akey ]['hash'] ?? '' ) === $expected_audio_hash ) {
                $audio = $audio_by_index[ $akey ];
            } else {
                $audio = self::get_audio( $job, $short, $date );
                if ( is_wp_error( $audio ) ) {
                    $failures[] = [ $job, $audio ];
                    continue;
                }
                $audio_by_index[ $akey ] = $audio;
            }

            $expected_images_hash = self::images_hash( $short );
            if ( isset( $images_by_index[ $index ] ) && $images_by_index[ $index ]['hash'] === $expected_images_hash ) {
                $images = $images_by_index[ $index ];
            } else {
                $images = self::get_images( $job, $short, $post_id, $base_short );
                $images_by_index[ $index ] = $images;
            }

            $prepared = [
                'total'       => count( $plan['shorts'] ),
                'topic'       => $short['topic'],
                'hook'        => $short['hook'],
                'caption'     => $short['caption'],
                'mood'        => (string) ( $short['mood'] ?? '' ),
                'images'      => $images['images'],
                'images_hash' => $images['hash'],
            ];
            if ( $slides_job ) {
                $prepared['script'] = $short['script'];
            } else {
                $prepared['audio'] = $audio;
            }
            if ( '' !== $lang ) {
                $prepared['badge'] = (string) ( $short['badge'] ?? '' );
            }
            if ( ! empty( $short['brief'] ) ) {
                $prepared['brief']   = true;
                $prepared['stories'] = $short['stories'];
                $prepared['words']   = (int) $short['words'];
            } else {
                // Story repeats: what this post tells, for the next plans to compare with.
                $prepared['story_key'] = (string) ( $short['story_key'] ?? '' );
                $prepared['whats_new'] = (string) ( $short['whats_new'] ?? '' );
                $prepared['dev_hash']  = (string) ( $short['dev_hash'] ?? '' );
                // Trending roundup: the posts shown as cards while the voice talks about them
                // (not in another language: the cards follow the Greek script's words).
                if ( '' === $lang && ! empty( $short['post_refs'] ) && ! empty( $short['post_cards'] ) ) {
                    $prepared['post_cards']   = $short['post_cards'];
                    $prepared['post_refs']    = $short['post_refs'];
                    $prepared['script_words'] = (int) ( $short['script_words'] ?? 0 );
                }
            }
            $metadata[ self::JOB_META_KEY ] = array_merge( $metadata[ self::JOB_META_KEY ], $prepared );
            PressHub_Social_Queue::update_job( $job_id, [
                'metadata' => function_exists( 'wp_json_encode' ) ? wp_json_encode( $metadata ) : json_encode( $metadata ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- fallback for when WordPress is not loaded (unit tests).
            ] );
            PressHub_Social_Logger::info( sprintf( '%s %d/%d prepared for job #%d (post #%d): "%s"', ( $story_posts ? 'TikTok story post, ' : '' ) . ( $slides_job ? 'TikTok photo slides' : 'TikTok short' ) . ( '' !== $lang ? ' in ' . self::language_name( $lang ) : '' ), $index + 1, count( $plan['shorts'] ), $job_id, $post_id, $short['hook'] ) );
        }

        return $failures;
    }

    /**
     * Retry a failed preparation without touching the jobs' posting times.
     *
     * Preparation runs ahead of each short's slot, so a failure only records the error on
     * the job and reschedules the preparation with the queue's backoff
     * (presshub_social_retry_base_delay x 2^(n-1)). After presshub_social_max_attempts
     * failed runs the jobs still unprepared fail permanently (with the usual alert).
     *
     * @param array<int, array{0: array, 1: WP_Error}> $failures Job and its error.
     */
    private static function handle_failures( int $post_id, array $failures ): void {
        // 2.113.0 - a short waiting on its voice Batch job has not failed: the job's
        // end queues the preparation again, and the retry budget is not used.
        $waiting  = array_filter( $failures, fn( $f ) => self::BATCH_WAITING === $f[1]->get_error_code() );
        $failures = array_values( array_filter( $failures, fn( $f ) => self::BATCH_WAITING !== $f[1]->get_error_code() ) );
        if ( ! empty( $waiting ) ) {
            PressHub_Social_Logger::info( sprintf( 'TikTok shorts of post #%d: %d short(s) wait for their voice from Gemini Batch; preparation resumes when the job ends. Posting times are unchanged.', $post_id, count( $waiting ) ) );
            if ( empty( $failures ) ) {
                return;
            }
        }
        if ( empty( $failures ) ) {
            delete_post_meta( $post_id, self::PREP_ATTEMPTS_META );
            return;
        }

        $attempts     = (int) get_post_meta( $post_id, self::PREP_ATTEMPTS_META, true ) + 1;
        $max_attempts = PressHub_Social_Settings_Storage::get_max_attempts();

        if ( $attempts >= $max_attempts ) {
            delete_post_meta( $post_id, self::PREP_ATTEMPTS_META );
            foreach ( $failures as [ $job, $error ] ) {
                $job_id = (int) ( $job['id'] ?? 0 );
                // An article is still posted, the classic way, when its short cannot be made.
                // YouTube has no classic post (only videos go there) and Facebook already
                // has its link post, so their short fails.
                if ( self::is_article_job( $job ) && ! self::is_test_job( $job ) && self::has_classic_fallback( $job ) && self::fallback_to_classic( $job, $error, $attempts ) ) {
                    continue;
                }
                $err    = self::fail( $job_id, $error );
                if ( $job_id > 0 && PressHub_Social_Queue::claim_for_processing( $job_id ) ) {
                    PressHub_Social_Queue::update_job( $job_id, [ 'attempts' => max( $max_attempts, (int) ( $job['max_attempts'] ?? $max_attempts ) ) ] );
                    PressHub_Social_Queue::mark_failed( $job_id, sprintf( '%s (preparation failed %d times)', $err->get_error_message(), $attempts ), [ 'error_code' => $error->get_error_code() ] );
                }
            }
            return;
        }

        update_post_meta( $post_id, self::PREP_ATTEMPTS_META, $attempts );
        $delay = PressHub_Social_Settings_Storage::get_retry_base_delay() * ( 2 ** ( $attempts - 1 ) );
        foreach ( $failures as [ $job, $error ] ) {
            $job_id = (int) ( $job['id'] ?? 0 );
            $err    = self::fail( $job_id, $error );
            if ( $job_id > 0 ) {
                PressHub_Social_Queue::update_job( $job_id, [ 'last_error' => $err->get_error_message() ] );
            }
        }
        PressHub_Social_Logger::warning( sprintf( 'TikTok shorts preparation for post #%d failed (run %d/%d); retrying in %ds. Posting times are unchanged.', $post_id, $attempts, $max_attempts, $delay ) );
        self::schedule_prepare( $post_id, $delay );
    }

    /**
     * Turn an article short whose preparation failed into the classic article post: the
     * short's metadata is removed (the failure is kept under `tiktok_short_fallback`), the
     * placeholder copy becomes the platform's usual AI caption, and the job stays pending,
     * so the next claim posts it with the narrated slideshow (TikTok) or the image post
     * (Instagram, X), with AI post images when those are on.
     */
    public static function fallback_to_classic( array $job, WP_Error $error, int $attempts = 0 ): bool {
        $job_id  = (int) ( $job['id'] ?? 0 );
        $post_id = (int) ( $job['post_id'] ?? 0 );
        if ( $job_id <= 0 ) {
            return false;
        }
        $platform = (string) ( $job['platform'] ?? 'tiktok' );
        $metadata = self::decode_metadata( $job['metadata'] ?? null );
        unset( $metadata[ self::JOB_META_KEY ] );
        // The classic post keeps the post's story tag, so the ledger and the gate see it.
        $metadata = PressHub_Social_Post_Gate::with_story( $post_id, $metadata ) ?? $metadata;
        $metadata['tiktok_short_fallback'] = [
            'error'      => $error->get_error_message(),
            'error_code' => $error->get_error_code(),
            'attempts'   => $attempts,
            'at'         => gmdate( 'c' ),
        ];

        $with_images = class_exists( 'PressHub_Social_Post_Images' ) && PressHub_Social_Post_Images::applies( $post_id, $platform );
        if ( $with_images ) {
            $metadata = array_merge( $metadata, PressHub_Social_Post_Images::job_metadata( $platform ) );
        }

        $copy = (string) ( $job['post_copy'] ?? '' );
        if ( self::is_placeholder_copy( $copy ) ) {
            $generated = class_exists( 'PressHub_Social_AI_Copywriter' ) ? PressHub_Social_AI_Copywriter::generate_for_post( $post_id, $platform ) : new WP_Error( 'missing_copywriter', 'PressHub_Social_AI_Copywriter is not loaded.' );
            // A failed caption gets the usual placeholder, which the claim regenerates.
            $copy = is_wp_error( $generated ) ? sprintf( '[AI Copy Generation Failed: %s]', $generated->get_error_message() ) : (string) $generated;
            if ( 'twitter' === $platform && ! is_wp_error( $generated ) && method_exists( 'PressHub_Social_AI_Copywriter', 'sanitize_twitter_copy' ) ) {
                $copy = PressHub_Social_AI_Copywriter::sanitize_twitter_copy( $copy, function_exists( 'get_permalink' ) ? (string) ( get_permalink( $post_id ) ?: '' ) : '' );
            }
        }

        $fields = [
            'metadata'   => function_exists( 'wp_json_encode' ) ? wp_json_encode( $metadata ) : json_encode( $metadata ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- fallback for when WordPress is not loaded (unit tests).
            'post_copy'  => $copy,
            'last_error' => sprintf( 'Article short could not be made (%s); posted the classic way.', $error->get_error_message() ),
        ];
        // A posting time already past restarts now, so AI post images get their usual
        // wait (PressHub_Social_Post_Images::MAX_WAIT counts from the posting time).
        $scheduled = strtotime( (string) ( $job['scheduled_at'] ?? '' ) . ' UTC' );
        if ( false === $scheduled || $scheduled < time() ) {
            $fields['scheduled_at'] = gmdate( 'Y-m-d H:i:s' );
        }
        $updated = PressHub_Social_Queue::update_job( $job_id, $fields );
        if ( ! $updated ) {
            return false;
        }
        if ( $with_images ) {
            PressHub_Social_Post_Images::schedule_prepare( $post_id );
        }
        PressHub_Social_Logger::warning( sprintf(
            '%s article short job #%d (post #%d) could not be made after %d attempts (%s); it falls back to the classic article post.',
            self::platform_label( $platform ),
            $job_id,
            $post_id,
            $attempts,
            $error->get_error_message()
        ), [ 'job_id' => $job_id, 'error_code' => $error->get_error_code() ] );
        return true;
    }

    /**
     * The worker could not render an article short (it reports `short_render_failed`).
     * Like a failed preparation, the job retries with the queue's backoff; once its last
     * attempt fails it falls back to the classic article post instead of failing for good.
     * Test renders and YouTube (videos only) never fall back. Returns whether it fell back,
     * in which case the job is pending again with fresh attempts for the classic post.
     */
    public static function fallback_after_render_failure( array $job, string $error ): bool {
        if ( ! self::is_article_job( $job ) || self::is_test_job( $job ) || ! self::has_classic_fallback( $job ) ) {
            return false;
        }
        $attempts     = (int) ( $job['attempts'] ?? 0 );
        $max_attempts = (int) ( $job['max_attempts'] ?? 3 );
        if ( $attempts < $max_attempts ) {
            return false;
        }
        $wp_error = new WP_Error( 'tiktok_short_render_failed', '' !== $error ? $error : 'the worker could not render the short' );
        if ( ! self::fallback_to_classic( $job, $wp_error, $attempts ) ) {
            return false;
        }
        $now = function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );
        return PressHub_Social_Queue::update_job( (int) $job['id'], [
            'status'       => 'pending',
            'attempts'     => 0,
            'scheduled_at' => $now,
        ] );
    }

    /**
     * Get the plan of shorts for a podcast post, generating it when missing or stale.
     *
     * Keyed by a hash of the podcast script, the prompt, the requested count, the word
     * cap and the host count, so a regenerated podcast or an edited prompt makes a new plan.
     *
     * @param bool $brief Write the podcast's daily brief (one multi-story video) instead
     *                    of one short per story. Ignored for an article.
     * @param string[] $platforms Platforms the post's shorts go to, for the story repeat
     *                           check (PressHub_Social_Story_Check); empty = all of them.
     * @return array{hash:string,shorts:array,skipped?:array}|WP_Error `skipped` lists the
     *         stories dropped as repeats (each with its reason).
     */
    public static function get_plan( int $post_id, int $count, bool $brief = false, array $platforms = [], bool $story_posts = false ) {
        $source = self::source_type( $post_id );
        if ( '' === $source ) {
            return new WP_Error( 'tiktok_short_no_script', sprintf( 'post #%d is neither a podcast post with a script nor an article with text.', $post_id ) );
        }
        $article     = self::SOURCE_ARTICLE === $source;
        $brief       = $brief && ! $article;
        $story_posts = $story_posts && ! $article && ! $brief;
        $plan_meta   = $story_posts ? self::STORY_POSTS_PLAN_META : self::PLAN_META;

        if ( $brief ) {
            $prompt = PressHub_Social_Settings_Storage::get_tiktok_brief_prompt();
        } else {
            $prompt = $article ? PressHub_Social_Settings_Storage::get_tiktok_article_short_prompt() : PressHub_Social_Settings_Storage::get_tiktok_shorts_prompt();
        }
        if ( '' === $prompt ) {
            $option = $brief ? 'presshub_social_prompt_tiktok_brief' : ( $article ? 'presshub_social_prompt_tiktok_article_short' : 'presshub_social_prompt_tiktok_shorts' );
            PressHub_Social_Logger::error( sprintf( 'TikTok shorts prompt is empty (%s).', $option ) );
            return new WP_Error( 'missing_tiktok_shorts_prompt', sprintf( 'the TikTok shorts prompt (%s) is empty. Restore it in PressHub → Social settings → Prompts.', $option ) );
        }

        $count     = ( $article || $brief ) ? 1 : max( 1, $count );
        if ( ! $article && class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
            // The podcast script is sent whole: drop an earlier article's note.
            PressHub_AI_Knowledge_Cuts::forget_material( 'social_tiktok_shorts' );
        }
        $script    = $article ? self::article_text( $post_id, true ) : (string) get_post_meta( $post_id, '_presshub_podcast_script', true );
        $max_words = $brief ? PressHub_Social_Settings_Storage::get_tiktok_brief_max_words() : PressHub_Social_Settings_Storage::get_tiktok_shorts_max_words();
        $images    = PressHub_Social_Settings_Storage::get_tiktok_shorts_images();
        if ( $brief ) {
            // One image per story; Story Images per Short at 0 keeps the branded background.
            $images = $images > 0 ? self::BRIEF_MAX_STORIES : 0;
        }
        // An article's prompt also gets its title, category and excerpt: editing those
        // without touching the text makes a new plan too.
        $article_key = '';
        if ( $article ) {
            $post        = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
            $article_key = '|' . ( $post ? (string) ( is_object( $post ) ? ( $post->post_title ?? '' ) : ( $post['post_title'] ?? '' ) ) : '' )
                . '|' . self::primary_category( $post_id )
                . '|' . ( $post ? (string) ( is_object( $post ) ? ( $post->post_excerpt ?? '' ) : ( $post['post_excerpt'] ?? '' ) ) : '' );
        }
        // A trending roundup's plan also says which of its posts the script talks about.
        $trending  = $article && class_exists( 'PressHub_Social_Trending_Short' ) ? PressHub_Social_Trending_Short::items( $post_id ) : [];
        if ( ! empty( $trending ) ) {
            $article_key .= '|trending:' . PressHub_Social_Trending_Short::signature( $trending );
        }
        // 2.100.0: the daily light story's short gets a playful hook, upbeat mood and a
        // comment question that invites the viewer's own story.
        $light_block = '';
        if ( $article && class_exists( 'PressHub_Social_Light_Story' ) && PressHub_Social_Light_Story::is_light_story( $post_id ) ) {
            try {
                $light_block  = PressHub_Social_Light_Story::short_prompt_block();
                $article_key .= '|light:' . md5( $light_block );
            } catch ( \Throwable $e ) {
                PressHub_Social_Logger::warning( sprintf( 'Light story short of post #%d: the light story block could not be loaded (%s); the short uses the article prompt only.', $post_id, $e->getMessage() ) );
            }
        }
        $hash      = hash( 'sha256', $script . $article_key . '|' . $prompt . '|' . $count . '|' . $max_words . '|' . self::narrators() . '|' . $images . '|' . implode( ',', PressHub_Social_TikTok_Music::moods() ) . '|' . PressHub_Social_Settings_Storage::get_tiktok_shorts_caption_words() . '|yt' . (int) PressHub_Social_Settings_Storage::get_youtube_shorts_enabled() . ( $brief ? '|brief' : '' ) . ( $story_posts ? '|story_posts' : '' ) );

        $stored = get_post_meta( $post_id, $plan_meta, true );
        if ( is_array( $stored ) && ( $stored['hash'] ?? '' ) === $hash && ! empty( $stored['shorts'] ) ) {
            // No AI call: nothing was sent, so nothing was cut.
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::forget_material( 'social_tiktok_shorts' );
            }
            return $stored;
        }

        // Story repeats: the stories other posts already told on these platforms, and the
        // editorial memory's stories. With any told, a podcast's plan asks for spare stories
        // so a repeat can be replaced by the next one.
        $check  = class_exists( 'PressHub_Social_Story_Check' ) && PressHub_Social_Story_Check::enabled();
        $told   = [];
        $memory = [];
        $block  = '';
        if ( $check ) {
            $told   = PressHub_Social_Story_Check::told( $post_id, $platforms );
            $memory = PressHub_Social_Story_Check::memory_stories( self::plan_date( $post_id ) );
            try {
                $block = PressHub_Social_Story_Check::prompt_block(
                    $told,
                    $memory,
                    PressHub_Social_Settings_Storage::get_story_repeat_hours(),
                    $brief ? 'σε κάθε story του brief' : ( $article ? 'στο short' : 'σε κάθε short' )
                );
            } catch ( \Throwable $e ) {
                PressHub_Social_Logger::warning( sprintf( 'Story repeats: the prompt block for post #%d could not be built (%s); the plan is checked in code only.', $post_id, $e->getMessage() ) );
            }
        }
        // Social post gate, before the plan's AI call: a podcast whose edition has nothing
        // that may go out again is not planned at all.
        if ( $check && ! $article ) {
            $blocked = PressHub_Social_Post_Gate::edition_blocked( $post_id, $told, $memory, $platforms );
            if ( '' !== $blocked ) {
                return new WP_Error( PressHub_Social_Post_Gate::BLOCKED_CODE, $blocked );
            }
        }
        $ask_count = ( $check && ! $article && ! $brief && ! empty( $told ) ) ? $count + self::SPARE_STORIES : $count;

        $user_prompt = $article
            ? self::build_prompt( $post_id, $prompt, '', $ask_count, $max_words, $images, $script )
            : self::build_prompt( $post_id, $prompt, $script, $ask_count, $max_words, $images );
        if ( '' !== $block ) {
            $user_prompt .= "\n\n" . $block;
        }
        // 2.93.0: a podcast's shorts also read the day's dossier (exact facts,
        // names and attributed quotes, and stories the podcast left out). It is
        // not part of the plan hash, so a dossier update never re-plans shorts.
        if ( ! $article && class_exists( 'PressHub_AI_Daily_Dossier' ) ) {
            $dossier = PressHub_AI_Daily_Dossier::usable( self::plan_date( $post_id ) );
            if ( null !== $dossier ) {
                try {
                    $user_prompt .= "\n\n" . PressHub_AI_Daily_Dossier::prompt_block( $dossier, 'shorts', 'social_tiktok_shorts' );
                } catch ( \Throwable $e ) {
                    PressHub_Social_Logger::warning( sprintf( 'Shorts of post #%d: the daily dossier block could not be built (%s); the plan reads the podcast script only.', $post_id, $e->getMessage() ) );
                }
            }
        }
        if ( '' !== $light_block ) {
            $user_prompt .= "\n\n" . $light_block;
        }
        if ( ! empty( $trending ) ) {
            try {
                $user_prompt .= "\n\n" . PressHub_Social_Trending_Short::prompt_block( $trending );
            } catch ( \Throwable $e ) {
                $trending = [];
                PressHub_Social_Logger::warning( sprintf( 'Trending short of post #%d: the posts block could not be built (%s); the short shows its story images only.', $post_id, $e->getMessage() ) );
            }
        }
        $sys_prompt  = PressHub_Social_Settings_Storage::get_system_prompt();
        // 2.99.0: the prompt studio versions the plan is written with.
        self::$prompt_versions = [];
        if ( class_exists( 'PressHub_AI_Prompt_Versions' ) ) {
            self::$prompt_versions = PressHub_AI_Prompt_Versions::clean_refs( [
                PressHub_AI_Prompt_Versions::ref( $brief ? 'presshub_social_prompt_tiktok_brief' : ( $article ? 'presshub_social_prompt_tiktok_article_short' : 'presshub_social_prompt_tiktok_shorts' ), $prompt ),
                PressHub_AI_Prompt_Versions::ref( 'presshub_social_prompt_system', $sys_prompt ),
            ] );
        }

        if ( $brief ) {
            PressHub_Social_Logger::info( sprintf( 'Generating the daily brief video of podcast post #%d.', $post_id ) );
        } else {
            PressHub_Social_Logger::info( $article
                ? sprintf( 'Generating the short of article post #%d.', $post_id )
                : sprintf( $story_posts ? 'Generating %d TikTok story posts for podcast post #%d.' : 'Generating %d TikTok shorts for podcast post #%d.', $count, $post_id ) );
        }

        // A response the plan cannot use (broken JSON, a script over the cap, an empty
        // answer) is asked for once more, with the reason, before the preparation fails.
        $shorts     = null;
        $skipped    = [];
        $record_ids = [];
        $prompt_now = $user_prompt;
        // Every attempt records the article text cut; once the loop is over
        // (plan, failure or provider error) it is dropped.
        try {
            for ( $attempt = 1; $attempt <= self::PLAN_ATTEMPTS; $attempt++ ) {
                $raw = self::call_ai( $post_id, $sys_prompt, $prompt_now );
                if ( self::$last_record_id > 0 ) {
                    $record_ids[] = self::$last_record_id;
                }
                if ( is_wp_error( $raw ) && 'empty_ai_response' !== $raw->get_error_code() ) {
                    // Provider errors are not retried here (the queue retries them).
                    if ( $attempt > 1 && ! empty( $record_ids ) ) {
                        return new WP_Error( $raw->get_error_code(), $raw->get_error_message() . PressHub_Social_AI_Json::records_suffix( $record_ids ) );
                    }
                    return $raw;
                }

                if ( is_wp_error( $raw ) ) {
                    $shorts = $raw;
                } else {
                    $shorts = $brief ? self::parse_brief( (string) $raw, $max_words, $images ) : self::parse_plan( (string) $raw, $ask_count, $max_words, $images );
                }
                if ( ! is_wp_error( $shorts ) ) {
                    if ( ! empty( self::$last_repairs ) ) {
                        $note = PressHub_Social_AI_Json::note_repair( self::$last_record_id, self::$last_repairs );
                        PressHub_Social_Logger::warning( sprintf( 'TikTok shorts plan for post #%d: %s', $post_id, $note ), [ 'record_id' => self::$last_record_id ] );
                    }
                    if ( ! empty( $trending ) ) {
                        $shorts = PressHub_Social_Trending_Short::attach_plan( $shorts, (string) $raw, $trending, $post_id );
                    }
                    if ( $check ) {
                        if ( $article ) {
                            // One story key per article: the tag its other posts got when queued.
                            $shorts = PressHub_Social_Post_Gate::apply_post_tag( $post_id, $shorts );
                        }
                        $shorts  = PressHub_Social_Story_Check::annotate( $shorts, $memory );
                        $repeats = PressHub_Social_Post_Gate::check_stories( $post_id, $shorts, $platforms, $told, $memory );
                        if ( ! empty( $repeats ) && $attempt < self::PLAN_ATTEMPTS ) {
                            PressHub_Social_Logger::info( sprintf( 'TikTok shorts plan for post #%d repeats stories already posted (attempt %d of %d): %s Asking the AI again.', $post_id, $attempt, self::PLAN_ATTEMPTS, PressHub_Social_Story_Check::describe( $repeats ) ), [ 'record_ids' => $record_ids ] );
                            $prompt_now = PressHub_Social_Story_Check::retry_prompt( $user_prompt, $repeats, $article );
                            continue;
                        }
                        if ( ! empty( $repeats ) ) {
                            [ $shorts, $skipped ] = self::drop_repeats( $post_id, $shorts, $repeats, (string) $raw, $brief, $max_words, $images, $memory );
                        }
                    }
                    break;
                }
                PressHub_Social_AI_Json::mark_unusable( self::$last_record_id, self::$last_log_id, $shorts );
                $last_try = $attempt >= self::PLAN_ATTEMPTS;
                PressHub_Social_Logger::log(
                    $last_try ? 'ERROR' : 'WARNING',
                    sprintf(
                        'TikTok shorts plan for post #%d is invalid (attempt %d of %d): %s%s',
                        $post_id,
                        $attempt,
                        self::PLAN_ATTEMPTS,
                        $shorts->get_error_message(),
                        $last_try ? '' : ' Asking the AI again.'
                    ),
                    [ 'record_ids' => $record_ids, 'response' => is_wp_error( $raw ) ? '' : mb_substr( (string) $raw, 0, 500 ) ]
                );
                $prompt_now = PressHub_Social_AI_Json::retry_prompt( $user_prompt, $shorts );
            }
        } finally {
            if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                PressHub_AI_Knowledge_Cuts::forget_material( 'social_tiktok_shorts' );
            }
        }
        if ( is_wp_error( $shorts ) ) {
            return new WP_Error( $shorts->get_error_code(), $shorts->get_error_message() . PressHub_Social_AI_Json::records_suffix( $record_ids ) );
        }
        // Spare stories asked for in case of repeats are not posted.
        $shorts = array_slice( $shorts, 0, max( 1, $count ) );

        $plan = [
            'hash'         => $hash,
            'generated_at' => gmdate( 'c' ),
            'shorts'       => $shorts,
        ];
        if ( ! empty( $skipped ) ) {
            $plan['skipped'] = $skipped;
        }
        update_post_meta( $post_id, $plan_meta, $plan );
        return $plan;
    }

    /**
     * The plan without the stories PressHub_Social_Story_Check found to be repeats after the
     * AI was asked once more: a podcast's or an article's repeated shorts are left out (their
     * jobs are then cancelled), a brief's repeated story parts are cut from its script. A
     * brief that would keep fewer than two stories is kept whole, with a WARNING.
     *
     * @return array{0: array, 1: array} The plan's shorts, and the skipped stories.
     */
    private static function drop_repeats( int $post_id, array $shorts, array $repeats, string $raw, bool $brief, int $max_words, int $images, array $memory ): array {
        if ( $brief ) {
            $trimmed = PressHub_Social_Story_Check::drop_brief_stories( $raw, $repeats );
            $parsed  = null === $trimmed ? null : self::parse_brief( $trimmed, $max_words, $images );
            if ( null === $parsed || is_wp_error( $parsed ) ) {
                PressHub_Social_Logger::warning( sprintf( 'Daily brief of post #%d keeps stories already posted, because cutting them would leave fewer than two: %s', $post_id, PressHub_Social_Story_Check::describe( $repeats ) ) );
                return [ $shorts, [] ];
            }
            $shorts = PressHub_Social_Story_Check::annotate( $parsed, $memory );
        } else {
            $shorts = PressHub_Social_Story_Check::drop_shorts( $shorts, $repeats );
        }
        foreach ( $repeats as $r ) {
            PressHub_Social_Logger::info( sprintf( 'Story "%s" left out of the %s of post #%d: %s.', '' !== $r['topic'] ? $r['topic'] : $r['key'], $brief ? 'daily brief' : 'shorts', $post_id, $r['reason'] ) );
        }
        return [ $shorts, array_map( fn( $r ) => [ 'key' => $r['key'], 'topic' => $r['topic'], 'reason' => $r['reason'] ], $repeats ) ];
    }

    /** The day a post's stories belong to: its briefing date, else its publish date, else today. */
    public static function plan_date( int $post_id ): string {
        $date = function_exists( 'get_post_meta' ) ? (string) get_post_meta( $post_id, '_presshub_briefing_date', true ) : '';
        if ( '' === $date && function_exists( 'get_the_date' ) ) {
            $date = (string) get_the_date( 'Y-m-d', $post_id );
        }
        return '' !== $date ? $date : gmdate( 'Y-m-d' );
    }

    /**
     * Fill the shorts prompt placeholders in one pass (a value is never re-expanded).
     */
    public static function build_prompt( int $post_id, string $template, string $script, int $count, int $max_words, int $image_count = 3, string $content = '' ): string {
        $post      = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
        $title     = $post ? (string) ( is_object( $post ) ? ( $post->post_title ?? '' ) : ( $post['post_title'] ?? '' ) ) : '';
        $excerpt   = $post ? (string) ( is_object( $post ) ? ( $post->post_excerpt ?? '' ) : ( $post['post_excerpt'] ?? '' ) ) : '';
        $excerpt   = trim( function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $excerpt ) : strip_tags( $excerpt ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback for when WordPress is not loaded (unit tests), or plain tag removal where wp_strip_all_tags() would also drop content.
        $category  = self::primary_category( $post_id );
        $date      = (string) get_post_meta( $post_id, '_presshub_briefing_date', true );
        if ( '' === $date && function_exists( 'get_the_date' ) ) {
            $date = (string) get_the_date( 'Y-m-d', $post_id );
        }
        $site_name = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '';
        $speakers  = 1 === self::narrators()
            ? '[SPEAKER_1] μόνο: ένας αφηγητής που μιλά απευθείας στον θεατή, σε β\' ενικό, με ρυθμό και ζωντάνια'
            : '[SPEAKER_1] και [SPEAKER_2], εναλλάξ';

        return strtr( $template, [
            '{count}'     => (string) $count,
            '{max_words}' => (string) $max_words,
            '{image_count}' => (string) $image_count,
            '{caption_words}' => (string) PressHub_Social_Settings_Storage::get_tiktok_shorts_caption_words(),
            '{moods}'     => implode( ', ', PressHub_Social_TikTok_Music::moods() ),
            '{speakers}'  => $speakers,
            '{title}'     => $title,
            '{site_name}' => '' !== $site_name ? $site_name : 'PressHub',
            '{date}'      => $date,
            '{script}'    => $script,
            '{content}'   => $content,
            '{excerpt}'   => $excerpt,
            '{category}'  => $category,
        ] );
    }

    /**
     * Parse and validate the LLM's JSON plan.
     *
     * @param int $count       Stories requested; extra items are dropped, fewer are allowed.
     * @param int $max_words   Word cap from the prompt; a script over 1.5x the cap is rejected.
     * @param int $image_count Image descriptions kept per short (extra ones are dropped;
     *                         missing ones are allowed and the short uses fewer images).
     * @return array|WP_Error List of shorts {topic, hook, script, caption, visuals, mood}.
     *                        A missing or unknown mood becomes the default mood.
     */
    public static function parse_plan( string $raw, int $count, int $max_words = 0, int $image_count = 3 ) {
        self::$last_repairs = [];
        $fixes   = [];
        $error   = null;
        $decoded = PressHub_Social_AI_Json::decode( $raw, $fixes, $error );
        if ( null === $decoded ) {
            return new WP_Error( 'tiktok_short_invalid_json', (string) $error );
        }
        self::$last_repairs = $fixes;
        if ( ! is_array( $decoded['shorts'] ?? null ) || empty( $decoded['shorts'] ) ) {
            return new WP_Error( 'tiktok_short_invalid_json', 'the AI response has no "shorts" list.' );
        }

        $shorts = [];
        foreach ( array_slice( array_values( $decoded['shorts'] ), 0, max( 1, $count ) ) as $i => $item ) {
            if ( ! is_array( $item ) ) {
                return new WP_Error( 'tiktok_short_invalid_json', sprintf( 'short %d is not an object.', $i + 1 ) );
            }
            $topic   = trim( (string) ( $item['topic'] ?? '' ) );
            $hook    = trim( (string) ( $item['hook'] ?? '' ) );
            $script  = trim( (string) ( $item['script'] ?? '' ) );
            // The audio is shared with YouTube Shorts, where "link in bio" means nothing:
            // the closing line then names the site instead (also fine on TikTok).
            if ( class_exists( 'PressHub_Social_YouTube' ) && PressHub_Social_Settings_Storage::get_youtube_shorts_enabled() ) {
                $script = PressHub_Social_YouTube::youtube_cta( $script );
            }
            $caption = trim( (string) preg_replace( '/[ \t]*\b(?:https?:\/\/|www\.)\S+/iu', '', (string) ( $item['caption'] ?? '' ) ) );
            // Post text is read, not heard: numbers the podcast spelled out become digits.
            $hook    = self::digits( $hook );
            $caption = self::digits( $caption );
            if ( '' === $hook || '' === $script || '' === $caption ) {
                return new WP_Error( 'tiktok_short_invalid_json', sprintf( 'short %d is missing its hook, script or caption.', $i + 1 ) );
            }
            // The prompt asks for hashtags; when the model left them out, add the standard ones.
            $caption = PressHub_Social_AI_Copywriter::ensure_hashtags( $caption, self::DEFAULT_HASHTAGS );
            if ( ! preg_match( '/\[\s*SPEAKER_[12]\s*\]\s*:/iu', $script ) || preg_match( '/\[\s*SPEAKER_(?![12]\s*\])[^\]]*\]/iu', $script ) ) {
                return new WP_Error( 'tiktok_short_invalid_json', sprintf( 'short %d script must use only [SPEAKER_1]: and [SPEAKER_2]: lines.', $i + 1 ) );
            }
            if ( $max_words > 0 ) {
                $spoken = (string) preg_replace( '/\[\s*SPEAKER_[12]\s*\]\s*:/iu', ' ', $script );
                $words  = count( preg_split( '/\s+/u', trim( $spoken ), -1, PREG_SPLIT_NO_EMPTY ) ?: [] );
                if ( $words > (int) ceil( $max_words * 1.5 ) ) {
                    return new WP_Error( 'tiktok_short_invalid_json', sprintf( 'short %d script has %d words, over the %d-word cap.', $i + 1, $words, $max_words ) );
                }
            }
            $visuals = [];
            foreach ( is_array( $item['visuals'] ?? null ) ? $item['visuals'] : [] as $visual ) {
                $visual = trim( preg_replace( '/\s+/u', ' ', is_string( $visual ) ? $visual : '' ) );
                if ( '' !== $visual ) {
                    $visuals[] = mb_substr( $visual, 0, 600 );
                }
            }
            $shorts[] = [
                'topic'   => '' !== $topic ? $topic : $hook,
                'hook'    => $hook,
                'script'  => $script,
                'caption' => $caption,
                'visuals' => array_slice( $visuals, 0, max( 0, $image_count ) ),
                'mood'    => PressHub_Social_TikTok_Music::normalize_mood( $item['mood'] ?? '' ),
            ] + self::story_tags( $item );
        }
        return $shorts;
    }

    /**
     * The story repeat tags of a plan item (PressHub_Social_Story_Check): its editorial
     * memory `story_key` and, when it retells a story, `whats_new`. Both '' when missing.
     */
    private static function story_tags( array $item ): array {
        $whats_new = trim( (string) preg_replace( '/\s+/u', ' ', is_string( $item['whats_new'] ?? null ) ? $item['whats_new'] : '' ) );
        return [
            'story_key' => class_exists( 'PressHub_Social_Story_Check' ) ? PressHub_Social_Story_Check::key( is_string( $item['story_key'] ?? null ) ? $item['story_key'] : '' ) : '',
            'whats_new' => function_exists( 'mb_substr' ) ? mb_substr( $whats_new, 0, 300 ) : substr( $whats_new, 0, 300 ),
        ];
    }

    /**
     * Parse and validate the LLM's JSON plan of a daily brief: one short whose script is
     * the intro, each story's part and the outro, joined in that order.
     *
     * @param int $max_words   Word cap of the whole script; over BRIEF_WORDS_TOLERANCE x the cap is rejected.
     * @param int $image_count Image descriptions kept (one per story, in story order).
     * @return array|WP_Error A one-item list like parse_plan(), plus `brief` => true,
     *                        `stories` (each story's `topic`, `visual` and the spoken word
     *                        where it starts, `from`, and ends, `to`) and `words` (the
     *                        script's spoken words before any YouTube closing line).
     */
    public static function parse_brief( string $raw, int $max_words, int $image_count ) {
        self::$last_repairs = [];
        $fixes   = [];
        $error   = null;
        $decoded = PressHub_Social_AI_Json::decode( $raw, $fixes, $error );
        if ( null === $decoded ) {
            return new WP_Error( 'tiktok_short_invalid_json', (string) $error );
        }
        self::$last_repairs = $fixes;
        $item = is_array( $decoded['shorts'] ?? null ) ? ( array_values( $decoded['shorts'] )[0] ?? null ) : $decoded;
        if ( ! is_array( $item ) ) {
            return new WP_Error( 'tiktok_short_invalid_json', 'the AI response has no "shorts" list with the brief.' );
        }
        $hook    = trim( (string) ( $item['hook'] ?? '' ) );
        $caption = trim( (string) preg_replace( '/[ \t]*\b(?:https?:\/\/|www\.)\S+/iu', '', (string) ( $item['caption'] ?? '' ) ) );
        $hook    = self::digits( $hook );
        $caption = self::digits( $caption );
        if ( '' === $hook || '' === $caption ) {
            return new WP_Error( 'tiktok_short_invalid_json', 'the brief is missing its hook or caption.' );
        }
        $raw_stories = is_array( $item['stories'] ?? null ) ? array_values( $item['stories'] ) : [];
        if ( count( $raw_stories ) < 2 ) {
            return new WP_Error( 'tiktok_short_invalid_json', sprintf( 'the brief has %d stories; it needs at least 2, each with its own "script".', count( $raw_stories ) ) );
        }

        $speaker_line = '/\[\s*SPEAKER_[12]\s*\]\s*:/iu';
        $word_count   = static function ( string $part ) use ( $speaker_line ): int {
            return count( preg_split( '/\s+/u', trim( (string) preg_replace( $speaker_line, ' ', $part ) ), -1, PREG_SPLIT_NO_EMPTY ) ?: [] );
        };
        $parts   = [];
        $stories = [];
        $visuals = [];
        $words   = 0;
        $intro   = trim( (string) ( $item['intro'] ?? '' ) );
        if ( '' !== $intro ) {
            $parts[] = $intro;
            $words  += $word_count( $intro );
        }
        foreach ( array_slice( $raw_stories, 0, self::BRIEF_MAX_STORIES ) as $i => $story ) {
            $script = is_array( $story ) ? trim( (string) ( $story['script'] ?? '' ) ) : '';
            if ( '' === $script ) {
                return new WP_Error( 'tiktok_short_invalid_json', sprintf( 'story %d of the brief has no script.', $i + 1 ) );
            }
            $visual = trim( (string) preg_replace( '/\s+/u', ' ', is_string( $story['visual'] ?? null ) ? $story['visual'] : '' ) );
            $visual = mb_substr( $visual, 0, 600 );
            if ( '' !== $visual && count( $visuals ) < max( 0, $image_count ) ) {
                $visuals[] = $visual;
            } else {
                $visual = '';
            }
            $count     = $word_count( $script );
            $stories[] = [
                'topic'  => trim( (string) ( $story['topic'] ?? '' ) ),
                'visual' => $visual,
                'from'   => $words,
                'to'     => $words + $count,
            ] + self::story_tags( $story );
            $parts[] = $script;
            $words  += $count;
        }
        $outro = trim( (string) ( $item['outro'] ?? '' ) );
        if ( '' !== $outro ) {
            $parts[] = $outro;
            $words  += $word_count( $outro );
        }
        $script = implode( "\n", $parts );
        if ( ! preg_match( $speaker_line, $script ) || preg_match( '/\[\s*SPEAKER_(?![12]\s*\])[^\]]*\]/iu', $script ) ) {
            return new WP_Error( 'tiktok_short_invalid_json', 'the brief script must use only [SPEAKER_1]: and [SPEAKER_2]: lines.' );
        }
        if ( $max_words > 0 && $words > (int) ceil( $max_words * self::BRIEF_WORDS_TOLERANCE ) ) {
            return new WP_Error( 'tiktok_short_invalid_json', sprintf( 'the brief script has %d words, over the %d-word cap.', $words, $max_words ) );
        }
        // Same closing line as the shorts on YouTube; it only changes the outro.
        if ( class_exists( 'PressHub_Social_YouTube' ) && PressHub_Social_Settings_Storage::get_youtube_shorts_enabled() ) {
            $script = PressHub_Social_YouTube::youtube_cta( $script );
        }
        $topic = trim( (string) ( $item['topic'] ?? '' ) );
        return [ [
            'topic'   => '' !== $topic ? $topic : $hook,
            'hook'    => $hook,
            'script'  => $script,
            'caption' => PressHub_Social_AI_Copywriter::ensure_hashtags( $caption, self::DEFAULT_HASHTAGS ),
            'visuals' => $visuals,
            'mood'    => PressHub_Social_TikTok_Music::normalize_mood( $item['mood'] ?? '' ),
            'brief'   => true,
            'stories' => $stories,
            'words'   => $words,
        ] ];
    }

    /**
     * The image URLs of a prepared daily brief, one per image slot of the worker, so the
     * video shows each story's image while that story is read. Where a story starts is
     * found from its first spoken word (`stories[].from` out of `words`) on the voice's
     * turn timings, by word position inside the turn. The intro shows the first story's
     * image; a story without an image keeps the one before. Empty when there is nothing
     * to order (no images, stories or timings): the images are then used as they are.
     *
     * @return string[]
     */
    public static function brief_image_sequence( array $short ): array {
        $by_prompt = [];
        foreach ( (array) ( $short['images'] ?? [] ) as $image ) {
            if ( is_array( $image ) && '' !== (string) ( $image['url'] ?? '' ) ) {
                $by_prompt[ (string) ( $image['prompt'] ?? '' ) ] = (string) $image['url'];
            }
        }
        $segments = array_values( array_filter( (array) ( $short['audio']['segments'] ?? [] ), 'is_array' ) );
        $stories  = array_values( array_filter( (array) ( $short['stories'] ?? [] ), 'is_array' ) );
        $words    = (int) ( $short['words'] ?? 0 );
        if ( empty( $by_prompt ) || empty( $segments ) || empty( $stories ) || $words <= 0 ) {
            return [];
        }

        $time_of = self::word_timer( $segments, $words );
        if ( null === $time_of ) {
            return [];
        }
        $turns = $segments;

        $starts = []; // [ start time, url ] of each story that has an image.
        foreach ( $stories as $story ) {
            $url = $by_prompt[ (string) ( $story['visual'] ?? '' ) ] ?? '';
            if ( '' !== $url ) {
                $starts[] = [ $time_of( (int) ( $story['from'] ?? 0 ) ), $url ];
            }
        }
        if ( empty( $starts ) ) {
            return [];
        }

        $total    = (float) ( end( $turns )['end'] ?? 0 ) + self::WORKER_TAIL_SECONDS;
        $slots    = max( 1, (int) round( $total / self::WORKER_SLOT_SECONDS ) );
        $sequence = [];
        for ( $i = 0; $i < $slots; $i++ ) {
            $t   = ( $i + 0.5 ) * $total / $slots;
            $url = $starts[0][1];
            foreach ( $starts as [ $start, $story_url ] ) {
                if ( $start <= $t ) {
                    $url = $story_url;
                }
            }
            $sequence[] = $url;
        }
        return $sequence;
    }

    /**
     * A function giving the time (seconds of the voice) at which a word of the script is
     * spoken, from the voice's turn timings: `$word` out of `$words` spoken words, placed
     * by its position inside its turn. Null when there are no timings to go by.
     *
     * @return (callable(int): float)|null
     */
    public static function word_timer( array $segments, int $words ): ?callable {
        $turns = [];
        $said  = 0;
        foreach ( $segments as $segment ) {
            if ( ! is_array( $segment ) ) {
                continue;
            }
            $n       = count( preg_split( '/\s+/u', trim( (string) ( $segment['text'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY ) ?: [] );
            $turns[] = [ 'from' => $said, 'n' => $n, 'start' => (float) ( $segment['start'] ?? 0 ), 'end' => (float) ( $segment['end'] ?? 0 ) ];
            $said   += $n;
        }
        if ( $said <= 0 || $words <= 0 ) {
            return null;
        }
        return static function ( int $word ) use ( $turns, $said, $words ): float {
            $w = $word * $said / $words; // The turns can count a few words differently.
            foreach ( $turns as $turn ) {
                if ( $turn['n'] > 0 && $w < $turn['from'] + $turn['n'] ) {
                    return $turn['start'] + max( 0.0, $w - $turn['from'] ) / $turn['n'] * ( $turn['end'] - $turn['start'] );
                }
            }
            return (float) end( $turns )['end'];
        };
    }

    // ------------------------------------------------------------------
    // Shorts in other languages (2.96.0).
    // ------------------------------------------------------------------

    /** Spoken words of a script part, without the speaker labels (as parse_brief() counts them). */
    private static function spoken_words( string $text ): int {
        $text = (string) preg_replace( '/\[\s*SPEAKER_[12]\s*\]\s*:/iu', ' ', $text );
        return count( preg_split( '/\s+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY ) ?: [] );
    }

    /** The non-empty lines of a script. */
    public static function script_lines( string $script ): array {
        return array_values( array_filter( array_map( 'trim', preg_split( '/\R/u', $script ) ?: [] ), fn( $l ) => '' !== $l ) );
    }

    /** A line's speaker label ("SPEAKER_1"), or '' when it has none. */
    private static function line_speaker( string $line ): string {
        return preg_match( '/^\s*\[\s*(SPEAKER_[12])\s*\]\s*:/iu', $line, $m ) ? strtoupper( $m[1] ) : '';
    }

    /**
     * Where a word of one script falls in another made of the same lines: word $from of the
     * Greek lines, at the same line and the same share of that line in the translated lines.
     *
     * @param string[] $source Greek lines.
     * @param string[] $target Translated lines (as many).
     */
    public static function map_word( int $from, array $source, array $target ): int {
        $s_at = 0;
        $t_at = 0;
        foreach ( $source as $i => $line ) {
            $s_n = self::spoken_words( $line );
            $t_n = self::spoken_words( (string) ( $target[ $i ] ?? '' ) );
            if ( $from < $s_at + $s_n ) {
                return $t_at + (int) round( ( $from - $s_at ) / max( 1, $s_n ) * $t_n );
            }
            $s_at += $s_n;
            $t_at += $t_n;
        }
        return $t_at;
    }

    /**
     * Why a translated short cannot be used, or '': it must have every line of the Greek, in
     * order, with the same speaker labels, and a hook and caption.
     *
     * @param string[] $source Greek lines.
     */
    public static function translation_error( array $source, array $answer ): string {
        $lines = is_array( $answer['lines'] ?? null ) ? array_values( array_filter( array_map( fn( $l ) => trim( (string) ( is_scalar( $l ) ? $l : '' ) ), $answer['lines'] ), fn( $l ) => '' !== $l ) ) : [];
        if ( count( $lines ) !== count( $source ) ) {
            return sprintf( 'the Greek script has %d lines and the translation %d; translate every line, one for one.', count( $source ), count( $lines ) );
        }
        foreach ( $source as $i => $line ) {
            if ( self::line_speaker( $line ) !== self::line_speaker( $lines[ $i ] ) ) {
                return sprintf( 'line %d must start with %s as in the Greek.', $i + 1, '' !== self::line_speaker( $line ) ? '[' . self::line_speaker( $line ) . ']:' : 'no speaker label' );
            }
            if ( self::spoken_words( $lines[ $i ] ) < 1 ) {
                return sprintf( 'line %d of the translation has no words.', $i + 1 );
            }
        }
        foreach ( [ 'hook', 'caption' ] as $field ) {
            if ( '' === trim( (string) ( is_scalar( $answer[ $field ] ?? null ) ? $answer[ $field ] : '' ) ) ) {
                return sprintf( 'the translation has no %s.', $field );
            }
        }
        return '';
    }

    /**
     * A planned (Greek) short in another language: topic, hook, badge, caption and script
     * translated, the story starts of a daily brief moved to where those stories start in the
     * translated script; images, mood and story keys stay the Greek short's. Kept in post meta
     * (TRANSLATIONS_META) under $key with the hash of the Greek, so a retry or another
     * platform's job of the same story makes no new call.
     *
     * @param string $key   Plan and story of the short ("brief:0", "shorts:2").
     * @param string $badge The Greek short's on-screen badge ('' when it has none).
     * @return array|WP_Error The short in $lang.
     */
    public static function translate_short( int $post_id, array $short, string $lang, string $key, string $badge = '' ) {
        $source = self::script_lines( (string) ( $short['script'] ?? '' ) );
        if ( empty( $source ) ) {
            return new WP_Error( 'short_translation_no_script', 'the Greek short has no script to translate.' );
        }
        $stories = array_values( array_filter( (array) ( $short['stories'] ?? [] ), 'is_array' ) );
        $greek   = [
            'topic'   => (string) ( $short['topic'] ?? '' ),
            'hook'    => (string) ( $short['hook'] ?? '' ),
            'badge'   => $badge,
            'caption' => (string) ( $short['caption'] ?? '' ),
            'stories' => array_map( fn( $st ) => (string) ( $st['topic'] ?? '' ), $stories ),
            'lines'   => $source,
        ];
        $json      = function_exists( 'wp_json_encode' ) ? wp_json_encode( $greek, JSON_UNESCAPED_UNICODE ) : json_encode( $greek, JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- fallback for when WordPress is not loaded (unit tests).
        $hash      = md5( $lang . '|' . $json );
        $entry_key = $lang . ':' . $key;
        $all       = get_post_meta( $post_id, self::TRANSLATIONS_META, true );
        $all       = is_array( $all ) ? $all : [];
        $cached    = $all[ $entry_key ] ?? null;
        if ( is_array( $cached ) && ( $cached['hash'] ?? '' ) === $hash && is_array( $cached['short'] ?? null ) ) {
            return $cached['short'];
        }

        $name   = self::language_name( $lang );
        $notes  = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_podcast_language_notes( $lang ) : '';
        try {
            $template = PressHub_Social_Prompt_Loader::load( 'social_short_translation.txt' );
        } catch ( \Throwable $e ) {
            return new WP_Error( 'short_translation_no_prompt', 'the short translation prompt is missing: ' . $e->getMessage() );
        }
        $system = strtr( $template, [
            '{language}' => $name,
            '{notes}'    => '' !== trim( $notes ) ? $notes : '-',
        ] );
        $user   = "Greek short:\n" . $json;
        $answer = null;
        $error  = '';
        for ( $attempt = 1; $attempt <= 2; $attempt++ ) {
            $prompt = '' === $error ? $user : $user . "\n\nYour previous translation was refused: " . $error . ' Translate the whole short again.';
            $raw    = self::call_ai( $post_id, $system, $prompt, self::TRANSLATION_ACTION, self::RECORD_KIND_TRANSLATION );
            if ( is_wp_error( $raw ) ) {
                return $raw;
            }
            $fixes   = [];
            $jerr    = null;
            $decoded = PressHub_Social_AI_Json::decode( (string) $raw, $fixes, $jerr );
            if ( ! is_array( $decoded ) ) {
                $error = 'the answer was not one JSON object (' . (string) $jerr . ').';
                continue;
            }
            $error = self::translation_error( $source, $decoded );
            if ( '' === $error ) {
                $answer = $decoded;
                break;
            }
        }
        if ( null === $answer ) {
            return new WP_Error( 'short_translation_refused', sprintf( 'the %s translation of the short was refused twice: %s', $name, $error ) );
        }

        $str   = fn( $v ) => trim( (string) ( is_scalar( $v ) ? $v : '' ) );
        $lines = array_values( array_filter( array_map( $str, (array) $answer['lines'] ), fn( $l ) => '' !== $l ) );
        $out   = $short;
        $out['script'] = implode( "\n", $lines );
        $out['hook']   = self::digits( $str( $answer['hook'] ) );
        $caption       = trim( (string) preg_replace( '/[ \t]*\b(?:https?:\/\/|www\.)\S+/iu', '', $str( $answer['caption'] ) ) );
        $out['caption'] = PressHub_Social_AI_Copywriter::ensure_hashtags( self::digits( $caption ), self::LANGUAGE_HASHTAGS[ $lang ] ?? '#cyprus' );
        $topic          = $str( $answer['topic'] ?? '' );
        $out['topic']   = '' !== $topic ? $topic : $out['hook'];
        $translated_badge = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $str( $answer['badge'] ?? '' ), 'UTF-8' ) : strtoupper( $str( $answer['badge'] ?? '' ) );
        $out['badge']   = '' === $badge ? '' : ( '' !== $translated_badge ? mb_substr( $translated_badge, 0, 30 ) : strtoupper( $lang ) );
        $out['lang']    = $lang;
        if ( ! empty( $stories ) ) {
            $topics = is_array( $answer['stories'] ?? null ) ? array_values( $answer['stories'] ) : [];
            $mapped = [];
            foreach ( $stories as $i => $story ) {
                $story['topic'] = '' !== $str( $topics[ $i ] ?? '' ) ? $str( $topics[ $i ] ) : (string) ( $story['topic'] ?? '' );
                $story['from']  = self::map_word( (int) ( $story['from'] ?? 0 ), $source, $lines );
                $story['to']    = self::map_word( (int) ( $story['to'] ?? 0 ), $source, $lines );
                $mapped[]       = $story;
            }
            $out['stories'] = $mapped;
            $out['words']   = array_sum( array_map( [ __CLASS__, 'spoken_words' ], $lines ) );
        }
        // Trending roundup cards follow the Greek script's words: not in another language.
        unset( $out['post_cards'], $out['post_refs'], $out['script_words'] );

        $all[ $entry_key ] = [ 'hash' => $hash, 'short' => $out, 'translated_at' => gmdate( 'c' ), 'generation_record_id' => self::$last_record_id ];
        update_post_meta( $post_id, self::TRANSLATIONS_META, $all );
        PressHub_Social_Logger::info( sprintf( 'Short %s of post #%d translated into %s: "%s"', $key, $post_id, $name, $out['hook'] ) );
        return $out;
    }

    /**
     * Get the short's audio from the job's cache or synthesize it.
     *
     * @return array{hash:string,audio_url:string,attachment_id:int}|WP_Error
     */
    private static function get_audio( array $job, array $short, string $date ) {
        $metadata = self::decode_metadata( $job['metadata'] ?? null );
        $hash     = self::audio_hash( $short['script'], self::language_of( $job ) );
        $cached   = $metadata[ self::JOB_META_KEY ]['audio'] ?? null;
        if ( is_array( $cached ) && ( $cached['hash'] ?? '' ) === $hash && ! empty( $cached['audio_url'] ) && ! empty( $cached['segments'] ) ) {
            return $cached;
        }

        // 2.113.0 - Speech on Gemini Batch: the short's voice turns go out as a
        // Batch job; preparation is queued again when it ends (turn cache filled).
        if ( null === self::$synthesizer && class_exists( 'PressHub_AI_TTS_Batch' ) ) {
            $post_id = (int) ( $job['post_id'] ?? 0 );
            $gate    = PressHub_AI_TTS_Batch::gate(
                'short:' . $post_id . ':' . $hash,
                static function () use ( $short, $job, $date ) {
                    self::voice_turns( $short, $job, $date );
                },
                [ 'type' => 'shorts', 'post_id' => $post_id ]
            );
            if ( 'wait' === $gate ) {
                return new WP_Error( self::BATCH_WAITING, 'the voice is being made as a Gemini Batch job; preparation resumes when it ends.' );
            }
        }

        $record_id    = self::begin_record( $job, $short, $hash );
        $owns_session = false;
        if ( $record_id > 0 && class_exists( 'PressHub_AI_TTS_Call_Recorder' ) && ! PressHub_AI_TTS_Call_Recorder::is_active() ) {
            PressHub_AI_TTS_Call_Recorder::begin_session( $record_id );
            $owns_session = true;
        }
        try {
            $result = null !== self::$synthesizer
                ? call_user_func( self::$synthesizer, $short, $job )
                : self::synthesize( $short, $job, $hash, $date );
        } finally {
            if ( $owns_session ) {
                PressHub_AI_TTS_Call_Recorder::end_session();
            }
        }
        self::finish_record( $record_id, $result );

        if ( is_wp_error( $result ) ) {
            return $result;
        }
        if ( empty( $result['url'] ) ) {
            return new WP_Error( 'tiktok_short_no_audio', 'synthesized audio has no URL.' );
        }
        if ( empty( $result['segments'] ) || ! is_array( $result['segments'] ) ) {
            return new WP_Error( 'tiktok_short_no_timings', 'synthesized audio has no turn timings for the captions.' );
        }

        return [
            'hash'                 => $hash,
            'audio_url'            => (string) $result['url'],
            'attachment_id'        => (int) ( $result['id'] ?? 0 ),
            'segments'             => array_values( $result['segments'] ),
            'generated_at'         => gmdate( 'c' ),
            'generation_record_id' => $record_id,
        ];
    }

    /**
     * Voice a short's turns (turn cache first). Also the collecting pass of a
     * voice Batch job (2.113.0), which records the requests and saves nothing.
     *
     * @return array{synth:PressHub_AI_Audio_Synthesizer,turns:array,chunks:array,voices:array,lang:string}|WP_Error
     */
    private static function voice_turns( array $short, array $job, string $date ) {
        if ( ! class_exists( 'PressHub_AI_Audio_Synthesizer' ) || ! class_exists( 'PressHub_AI_Podcast_Producer' ) ) {
            return new WP_Error( 'tts_unavailable', 'PressHub_AI_Audio_Synthesizer is not loaded.' );
        }

        $synth    = new PressHub_AI_Audio_Synthesizer();
        $producer = new PressHub_AI_Podcast_Producer();
        $turns    = self::merge_turns( $producer->parse_script_turns( $short['script'] ), self::narrators() );
        if ( empty( $turns ) ) {
            return new WP_Error( 'tiktok_short_no_turns', 'the short script has no speaker turns.' );
        }

        $lang   = self::language_of( $job );
        $voices = self::voices( $synth, $lang );
        $speed  = self::speed();
        $pitch  = PressHub_AI_Settings_Storage::get_voice_pitch();
        $style  = self::style_for( $lang );
        if ( '' !== $lang ) {
            // The pronunciation list's rules for this language, not the Greek ones.
            $synth->set_text_language( self::language_name( $lang ) );
        }

        $chunks = [];
        foreach ( $turns as $turn ) {
            $voice = 2 === self::speaker_number( $turn, self::narrators() ) ? $voices['speaker_2'] : $voices['speaker_1'];
            $audio = $synth->synthesize_turn( (string) $turn['text'], $voice, $speed, $pitch, null, $style, $date );
            if ( is_wp_error( $audio ) ) {
                return $audio;
            }
            $chunks[] = $audio;
        }

        return [ 'synth' => $synth, 'turns' => $turns, 'chunks' => $chunks, 'voices' => $voices, 'lang' => $lang ];
    }

    /**
     * Synthesize a short turn by turn with the Daily Briefing voices and sideload it.
     * Turns are cached on disk under the briefing date, so a retry after a failed turn
     * only re-synthesizes the turns that did not finish.
     *
     * @return array|WP_Error
     */
    private static function synthesize( array $short, array $job, string $hash, string $date ) {
        $voiced = self::voice_turns( $short, $job, $date );
        if ( is_wp_error( $voiced ) ) {
            return $voiced;
        }
        [ 'synth' => $synth, 'turns' => $turns, 'chunks' => $chunks, 'voices' => $voices, 'lang' => $lang ] = $voiced;

        $pause    = PressHub_AI_Settings_Storage::get_briefing_tts_turn_pause_ms();
        $stitched = $synth->stitch_wav_chunks( $chunks, $pause, 24000 );
        if ( is_wp_error( $stitched ) ) {
            return $stitched;
        }
        if ( ! is_string( $stitched ) || '' === $stitched ) {
            return new WP_Error( 'tts_empty_audio', 'TTS returned empty audio for the short.' );
        }

        $meta     = self::decode_metadata( $job['metadata'] ?? null );
        $index    = (int) ( $meta[ self::JOB_META_KEY ]['index'] ?? 0 );
        $post_id  = (int) ( $job['post_id'] ?? 0 );
        $suffix   = '' !== $lang ? '-' . $lang : '';
        $filename = sprintf( 'tiktok-short-post-%d-%d%s-%s.%s', $post_id, $index + 1, $suffix, substr( $hash, 0, 8 ), 'wav' );
        $upload   = $synth->sideload_audio_file( $filename, $stitched, $post_id, sprintf( 'TikTok short %d%s (post #%d)', $index + 1, '' !== $lang ? ' (' . self::language_name( $lang ) . ')' : '', $post_id ) );
        if ( is_wp_error( $upload ) ) {
            return $upload;
        }
        $upload['voices']   = $voices;
        $upload['segments'] = self::turn_timings( $turns, $chunks, $pause );
        return $upload;
    }

    /**
     * Start and end of each spoken turn in the stitched audio, in seconds, for the
     * worker's synced captions, measured exactly from each turn's PCM length.
     *
     * @param array<int, array{speaker?:string,text?:string}> $turns  Parsed turns, in order.
     * @param array<int, string>                              $chunks Audio of each turn.
     * @return array<int, array{speaker:int,text:string,start:float,end:float}>
     */
    public static function turn_timings( array $turns, array $chunks, int $pause_ms ): array {
        $segments = [];
        $t        = 0.0;
        $pause    = max( 0, $pause_ms ) / 1000;
        foreach ( array_values( $turns ) as $i => $turn ) {
            $text = trim( (string) ( $turn['text'] ?? '' ) );
            $seconds = self::pcm_seconds( (string) ( $chunks[ $i ] ?? '' ) );
            if ( $i > 0 ) {
                $t += $pause;
            }
            $segment = [
                'speaker' => self::speaker_number( $turn, self::narrators() ),
                'text'    => $text,
                'start'   => round( $t, 3 ),
                'end'     => round( $t + $seconds, 3 ),
            ];
            $segments[] = $segment;
            $t         += $seconds;
        }
        return $segments;
    }

    /**
     * Length in seconds of a WAV buffer, or of raw 24 kHz 16-bit mono PCM.
     */
    public static function pcm_seconds( string $buffer ): float {
        $rate     = 24000;
        $channels = 1;
        $bits     = 16;
        $bytes    = strlen( $buffer );
        if ( $bytes >= 44 && 'RIFF' === substr( $buffer, 0, 4 ) && 'WAVE' === substr( $buffer, 8, 4 ) ) {
            $fmt = strpos( $buffer, 'fmt ' );
            if ( false !== $fmt && strlen( $buffer ) >= $fmt + 24 ) {
                $f        = unpack( 'vformat/vchannels/Vrate/Vbyterate/vblock/vbits', substr( $buffer, $fmt + 8, 16 ) );
                $channels = max( 1, (int) ( $f['channels'] ?? 1 ) );
                $rate     = max( 1, (int) ( $f['rate'] ?? 24000 ) );
                $bits     = max( 8, (int) ( $f['bits'] ?? 16 ) );
            }
            $data = strpos( $buffer, 'data' );
            if ( false !== $data && strlen( $buffer ) >= $data + 8 ) {
                $size  = (int) ( unpack( 'V', substr( $buffer, $data + 4, 4 ) )[1] ?? 0 );
                $avail = strlen( $buffer ) - $data - 8;
                $bytes = ( $size > 0 && $size <= $avail ) ? $size : $avail;
            } else {
                $bytes -= 44;
            }
        }
        return max( 0, $bytes ) / ( $rate * $channels * ( $bits / 8 ) );
    }

    /**
     * Fill the image style prompt with one image description.
     */
    public static function image_prompt( string $style, string $description ): string {
        if ( '' === trim( $style ) ) {
            return $description;
        }
        if ( str_contains( $style, '{description}' ) ) {
            return trim( strtr( $style, [ '{description}' => $description ] ) );
        }
        return trim( $description . ' ' . $style );
    }

    /**
     * The image style for a story's mood: its line in TikTok Shorts: Image Styles per Mood,
     * or the Image Prompt when the mood has none.
     */
    public static function image_style_for( string $mood ): string {
        $mood   = PressHub_Social_TikTok_Music::normalize_mood( $mood );
        $styles = PressHub_Social_TikTok_Music::parse_prompts( PressHub_Social_Settings_Storage::get_tiktok_shorts_image_moods(), true );
        return $styles[ $mood ] ?? PressHub_Social_Settings_Storage::get_tiktok_shorts_image_style();
    }

    /**
     * Generate the short's story images (9:16) from the plan's descriptions, or reuse the
     * job's earlier ones when the descriptions and the setting are unchanged.
     *
     * Never fails the short: a failed or missing image is a WARNING and the worker shows
     * the images it has, or a branded background when there are none.
     *
     * @return array{hash:string,images:array<int,array{url:string,id:int,prompt:string}>}
     */
    private static function images_hash( array $short ): string {
        $count   = self::image_count( $short );
        $visuals = array_slice( (array) ( $short['visuals'] ?? [] ), 0, $count );
        $style   = self::image_style_for( (string) ( $short['mood'] ?? '' ) );
        return hash( 'sha256', $count . '|' . $style . '|' . implode( "\n", $visuals ) );
    }

    /**
     * Story images made for a short: Story Images per Short, or for a daily brief one per
     * story that has an image description (none when Story Images per Short is 0).
     */
    private static function image_count( array $short ): int {
        $count = PressHub_Social_Settings_Storage::get_tiktok_shorts_images();
        if ( ! empty( $short['brief'] ) ) {
            return $count > 0 ? count( (array) ( $short['visuals'] ?? [] ) ) : 0;
        }
        return $count;
    }

    private static function get_images( array $job, array $short, int $post_id, array $base_short = [] ): array {
        $count   = self::image_count( $short );
        $visuals = array_slice( (array) ( $short['visuals'] ?? [] ), 0, $count );
        $style   = self::image_style_for( (string) ( $short['mood'] ?? '' ) );
        $hash    = self::images_hash( $short );
        $job_id  = (int) ( $job['id'] ?? 0 );

        $meta = self::decode_metadata( $job['metadata'] ?? null )[ self::JOB_META_KEY ] ?? [];
        if ( is_array( $meta['images'] ?? null ) && ( $meta['images_hash'] ?? '' ) === $hash ) {
            return [ 'hash' => $hash, 'images' => $meta['images'] ];
        }
        if ( 0 === $count ) {
            return [ 'hash' => $hash, 'images' => [] ];
        }
        if ( empty( $visuals ) ) {
            PressHub_Social_Logger::warning( sprintf( 'TikTok short job #%d has no image descriptions in its plan (does the shorts prompt ask for "visuals"?); it will use the branded background.', $job_id ) );
            return [ 'hash' => $hash, 'images' => [] ];
        }

        $images = [];
        foreach ( $visuals as $i => $visual ) {
            $prompt = self::image_prompt( $style, $visual );
            try {
                if ( null !== self::$image_generator ) {
                    $result = call_user_func( self::$image_generator, $prompt, $post_id, $short );
                } elseif ( class_exists( 'PressHub_Social_Image_Library' ) ) {
                    // The shared library reuses an image already made for this post with the
                    // same description and style, and keeps it for later features.
                    $result = PressHub_Social_Image_Library::get_or_create( $post_id, $visual, $style, '9:16', [
                        'title'   => (string) ( $base_short['topic'] ?? $short['topic'] ),
                        'content' => (string) preg_replace( '/\[\s*SPEAKER_[12]\s*\]\s*:/iu', '', (string) ( $base_short['script'] ?? $short['script'] ) ),
                    ], 'tiktok_short' );
                } else {
                    $result = new WP_Error( 'missing_image_library', 'PressHub_Social_Image_Library is not loaded.' );
                }
            } catch ( Throwable $e ) {
                $result = new WP_Error( 'image_generation_exception', $e->getMessage() );
            }

            if ( is_wp_error( $result ) || empty( $result['url'] ) ) {
                PressHub_Social_Logger::warning( sprintf(
                    'TikTok short job #%d: story image %d/%d failed: %s',
                    $job_id,
                    $i + 1,
                    count( $visuals ),
                    is_wp_error( $result ) ? $result->get_error_message() : 'no image URL returned'
                ) );
                continue;
            }
            $images[] = [
                'url'    => (string) $result['url'],
                'id'     => (int) ( $result['id'] ?? 0 ),
                'prompt' => $visual,
            ];
        }

        if ( empty( $images ) ) {
            PressHub_Social_Logger::warning( sprintf( 'TikTok short job #%d has no story image (all %d failed); it will use the branded background.', $job_id, count( $visuals ) ) );
        }
        return [ 'hash' => $hash, 'images' => $images ];
    }

    /**
     * Cache key of a short's audio: every setting that changes how it sounds.
     */
    private static function audio_hash( string $script, string $lang = '' ): string {
        $parts = [ $script, self::style(), (string) self::narrators(), (string) self::speed() ];
        if ( '' !== $lang ) {
            // Only a short in another language adds these, so Greek shorts keep their audio.
            $parts[] = 'lang:' . $lang;
            $parts[] = self::style_for( $lang );
        }
        if ( class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            $parts[] = 'gemini'; // The only speech engine since 2.95.0; kept so existing hashes stay valid.
            $parts[] = PressHub_AI_Settings_Storage::get_briefing_tts_model();
            $parts[] = (string) PressHub_AI_Settings_Storage::get_voice_pitch();
            $parts[] = (string) PressHub_AI_Settings_Storage::get_briefing_tts_turn_pause_ms();
        }
        // 2.89.0: an edited pronunciation list voices the short again. An empty list
        // adds nothing, so shorts made before it keep their audio.
        if ( class_exists( 'PressHub_AI_TTS_Pronunciations' ) && '' !== trim( PressHub_AI_TTS_Pronunciations::get() ) ) {
            $parts[] = 'pron:' . md5( PressHub_AI_TTS_Pronunciations::get() );
        }
        if ( class_exists( 'PressHub_AI_Audio_Synthesizer' ) ) {
            $parts[] = implode( ',', self::voices( new PressHub_AI_Audio_Synthesizer(), $lang ) );
        }
        return hash( 'sha256', implode( '|', $parts ) );
    }

    /**
     * Voices of the shorts' narrators: the TikTok Shorts voice settings, or the Daily
     * Briefing presenter voices where those are empty. A voice that is not a Gemini voice
     * (a Google Cloud name such as el-GR-Wavenet-A, from before 2.95.0) cannot be spoken,
     * so the presenter voice is used and a warning is logged.
     *
     * @return array{speaker_1:string,speaker_2:string}
     */
    private static function voices( PressHub_AI_Audio_Synthesizer $synth, string $lang = '' ): array {
        $voices = [];
        if ( '' !== $lang && class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            // A short in another language: that language's presenter voices (Daily Briefing,
            // Other languages), else the Greek short's voices (Gemini voices speak every language).
            $greek  = self::voices( $synth );
            $chosen = PressHub_AI_Settings_Storage::get_briefing_podcast_language_voices( $lang );
            foreach ( [ 1, 2 ] as $n ) {
                $voice = (string) ( $chosen[ 'presenter_' . $n ] ?? '' );
                $voices[ 'speaker_' . $n ] = ( '' !== $voice && self::is_gemini_voice( $voice ) ) ? $voice : $greek[ 'speaker_' . $n ];
            }
            return $voices;
        }
        foreach ( [ 1, 2 ] as $n ) {
            $voice = PressHub_Social_Settings_Storage::get_tiktok_shorts_voice( $n );
            if ( '' !== $voice && ! self::is_gemini_voice( $voice ) ) {
                PressHub_Social_Logger::warning( sprintf( 'TikTok Shorts voice %d "%s" is not a Gemini voice; the Daily Briefing presenter %d voice is used instead.', $n, $voice, $n ) );
                $voice = '';
            }
            $voices[ 'speaker_' . $n ] = '' !== $voice ? $voice : $synth->get_voice_for_speaker( 'presenter_' . $n );
        }
        return $voices;
    }

    /** Gemini voices are one word; Google Cloud voices were named like el-GR-Wavenet-A. */
    public static function is_gemini_voice( string $voice ): bool {
        return false === strpos( $voice, '-' );
    }

    /** Delivery instruction: the TikTok Shorts narration style, else the Daily Briefing style. */
    private static function style(): string {
        $shorts = PressHub_Social_Settings_Storage::get_tiktok_shorts_tts_style();
        if ( '' !== $shorts ) {
            return $shorts;
        }
        if ( ! class_exists( 'PressHub_AI_Settings_Storage' ) ) {
            return '';
        }
        $key    = PressHub_AI_Settings_Storage::get_briefing_tts_style();
        $custom = PressHub_AI_Settings_Storage::get_briefing_tts_custom_style();
        return ( 'custom' === $key && '' !== trim( $custom ) ) ? $custom : $key;
    }

    /** Delivery instruction of a short in $lang: the shorts' style, told to speak that language. */
    private static function style_for( string $lang ): string {
        if ( '' === $lang ) {
            return self::style();
        }
        $name = self::language_name( $lang );
        if ( class_exists( 'PressHub_AI_Audio_Synthesizer' ) ) {
            return ( new PressHub_AI_Audio_Synthesizer() )->style_for_language( self::style(), $name );
        }
        return rtrim( self::style(), " \t\n:." ) . '. Speak in ' . $name . ':';
    }

    private static function narrators(): int {
        return PressHub_Social_Settings_Storage::get_tiktok_shorts_narrators();
    }

    /** Speaking rate multiplier of the shorts (TikTok Shorts: Voice Speed). */
    private static function speed(): float {
        return PressHub_Social_Settings_Storage::get_tiktok_shorts_voice_speed() / 100;
    }

    /** Narrator (1 or 2) of a parsed turn; always 1 with a single narrator. */
    public static function speaker_number( array $turn, int $narrators ): int {
        return ( 2 === $narrators && 'male' === ( $turn['speaker'] ?? '' ) ) ? 2 : 1;
    }

    /**
     * Join consecutive turns of the same narrator, so a single narrator is read in one
     * TTS call and keeps a natural flow instead of restarting at every line.
     *
     * @param array<int, array{speaker?:string,text?:string}> $turns
     * @return array<int, array{speaker?:string,text?:string}>
     */
    public static function merge_turns( array $turns, int $narrators ): array {
        $merged = [];
        $last   = 0;
        foreach ( $turns as $turn ) {
            $text = trim( (string) ( $turn['text'] ?? '' ) );
            if ( '' === $text ) {
                continue;
            }
            $speaker = self::speaker_number( $turn, $narrators );
            if ( ! empty( $merged ) && $speaker === $last ) {
                $merged[ count( $merged ) - 1 ]['text'] .= ' ' . $text;
                continue;
            }
            $turn['text'] = $text;
            $merged[]     = $turn;
            $last         = $speaker;
        }
        return $merged;
    }

    /**
     * Call the social AI provider (the copywriter's provider and model) in JSON mode.
     * The call is recorded as a generation record linked to the podcast post.
     *
     * @return string|WP_Error
     */
    private static function call_ai( int $post_id, string $sys_prompt, string $user_prompt, string $action = 'social_tiktok_shorts', string $record_kind = self::RECORD_KIND_SCRIPT ) {
        self::$last_record_id = 0;
        self::$last_log_id    = 0;
        if ( null !== self::$ai_caller ) {
            $result = PressHub_Social_AI_Json::test_result( call_user_func( self::$ai_caller, $sys_prompt, $user_prompt ), self::$last_record_id, self::$last_log_id );
        } else {
            $config = PressHub_Social_AI_Copywriter::resolve_ai_provider_config();
            if ( is_wp_error( $config ) ) {
                return $config;
            }
            if ( ! class_exists( 'PressHub_AI_API_Client' ) ) {
                return new WP_Error( 'missing_api_client', 'PressHub_AI_API_Client is not loaded.' );
            }
            $client = null;
            $t0     = PressHub_AI_API_Client::begin_generation_record();
            try {
                $client = new PressHub_AI_API_Client( $config );
                if ( method_exists( $client, 'set_action' ) ) {
                    $client->set_action( $action );
                }
                $client->suppress_provider_prompt_log = true;
                $result = $client->call_provider( $sys_prompt, $user_prompt, true, [], $config['temperature'], [ 'platform' => 'tiktok', 'purpose' => 'tiktok_shorts' ] );
            } catch ( Exception $e ) {
                $result = new WP_Error( 'ai_dispatch_exception', $e->getMessage() );
            }
            if ( null !== $client ) {
                $client->suppress_provider_prompt_log = false;
                self::$last_log_id    = PressHub_Social_AI_Json::last_log_id();
                self::$last_record_id = PressHub_AI_API_Client::finish_generation_record( $t0, $record_kind, $client, $sys_prompt, $user_prompt, $result, [
                    'post_id' => $post_id,
                    // 2.99.0: the plan's prompt versions; a translation uses its own prompt.
                    'config'  => [ 'action' => $action, 'platform' => 'shorts' ] + ( self::RECORD_KIND_SCRIPT === $record_kind ? [ 'prompt_versions' => self::$prompt_versions ] : [] ),
                ] );
            }
        }

        if ( is_wp_error( $result ) ) {
            PressHub_Social_Logger::error( 'TikTok shorts generation failed: ' . $result->get_error_message(), [ 'error_code' => $result->get_error_code() ] );
            return $result;
        }
        if ( ! is_string( $result ) || '' === trim( $result ) ) {
            return new WP_Error( 'empty_ai_response', 'the AI provider returned an empty response for the TikTok shorts.' );
        }
        return $result;
    }

    private static function fail( int $job_id, WP_Error $error ): WP_Error {
        $err = new WP_Error(
            'tiktok_short_failed',
            sprintf( 'TikTok short failed for job #%d: %s', $job_id, $error->get_error_message() )
        );
        PressHub_Social_Logger::error( $err->get_error_message(), [ 'job_id' => $job_id, 'error_code' => $error->get_error_code() ] );
        return $err;
    }

    /**
     * Create the `tiktok_short` generation record for a synthesis about to run.
     */
    private static function begin_record( array $job, array $short, string $hash ): int {
        if ( ! class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            return 0;
        }
        $post_id = (int) ( $job['post_id'] ?? 0 );
        $id      = (int) PressHub_AI_Generation_Recorder::record( [
            'kind'        => 'tiktok_short',
            'status'      => 'success',
            'post_id'     => $post_id,
            'config'      => [
                'module'   => 'tts',
                'action'   => 'tiktok_short',
                'platform' => 'tiktok',
                'job_id'   => (int) ( $job['id'] ?? 0 ),
            ],
            'inputs'      => [
                'job_id'     => (int) ( $job['id'] ?? 0 ),
                'post_id'    => $post_id,
                'topic'      => $short['topic'],
                'hook'       => $short['hook'],
                'cache_hash' => $hash,
            ],
            'user_prompt' => $short['script'],
        ] );
        if ( $id > 0 && $post_id > 0 ) {
            PressHub_AI_Generation_Recorder::attach_to_post( $post_id, $id );
        }
        return $id;
    }

    /**
     * @param array|WP_Error $result
     */
    private static function finish_record( int $record_id, $result ): void {
        if ( $record_id <= 0 || ! class_exists( 'PressHub_AI_Generation_Recorder' ) ) {
            return;
        }
        // The models that actually spoke, read from the calls logged on this record.
        $used = class_exists( 'PressHub_AI_TTS_Call_Recorder' ) ? PressHub_AI_TTS_Call_Recorder::summarize_record( $record_id ) : [];
        if ( is_wp_error( $result ) || empty( $result['url'] ) ) {
            $fields = [
                'status'        => 'error',
                'error_message' => is_wp_error( $result ) ? $result->get_error_message() : 'Synthesized audio has no URL.',
            ];
            if ( ! empty( $used['models'] ) ) {
                $fields['tts'] = [ 'models_used' => PressHub_AI_TTS_Call_Recorder::stored_summary( $used ) ];
            }
            PressHub_AI_Generation_Recorder::update_record( $record_id, $fields );
            return;
        }
        $has_settings = class_exists( 'PressHub_AI_Settings_Storage' );
        PressHub_AI_Generation_Recorder::update_record( $record_id, [
            'tts' => [
                'engine'         => 'gemini', // The only speech engine since 2.95.0.
                'model'          => $has_settings ? PressHub_AI_Settings_Storage::get_briefing_tts_model() : '',
                'models_used'    => ! empty( $used ) ? PressHub_AI_TTS_Call_Recorder::stored_summary( $used ) : [],
                'voices'         => (array) ( $result['voices'] ?? [] ),
                'speed'          => self::speed(),
                'style'          => self::style(),
                'narrators'      => self::narrators(),
                'pitch'          => $has_settings ? PressHub_AI_Settings_Storage::get_voice_pitch() : null,
                'audio_url'      => (string) $result['url'],
                'attachment_id'  => (int) ( $result['id'] ?? 0 ),
                'synthesized_at' => function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' ),
            ],
        ] );
    }

    /**
     * @param mixed $raw
     */
    private static function decode_metadata( $raw ): array {
        if ( is_array( $raw ) ) {
            return $raw;
        }
        if ( is_string( $raw ) && '' !== $raw ) {
            $decoded = json_decode( $raw, true );
            return is_array( $decoded ) ? $decoded : [];
        }
        return [];
    }
}
