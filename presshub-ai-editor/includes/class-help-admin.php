<?php
/**
 * PressHub_AI_Help_Admin - PressHub → Help.
 *
 * A read-only page that explains the editorial knowledge features (editorial
 * agenda, policy fiches, people fiches, editorial memory): what each one does,
 * which AI tasks receive it, how it changes the output, user stories, when to
 * use the agenda and when a policy fiche, and the limits of each. It also has
 * the social posts matrix (2.84.0): what each kind of post becomes on each
 * platform, under which settings, and the social post gate, with the site's
 * live settings beside it (docs/social-posts-matrix.md has the same matrix).
 *
 * Accuracy rules:
 *  - The "which task gets what" table is built from the live budgets
 *    (PressHub_AI_Editorial_Agenda::budget_for(), PressHub_AI_Stakeholders::
 *    budget_for(), PressHub_AI_Policy_Fiches::budget_for() / parts_for(), the
 *    memory budget getters), so it follows Settings → Editorial knowledge.
 *  - The "what the AI receives" examples are produced by the same render()
 *    functions that build the real prompt blocks, from sample data that is
 *    never stored.
 *  - The page writes nothing and calls no AI provider.
 *
 * @package presshub-ai-editor
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Help_Admin {

    const SLUG = 'presshub-ai-help';

    public function __construct() {
        add_action( 'admin_menu', [ $this, 'add_admin_menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
    }

    /** Editors and administrators, like the other PressHub pages. */
    public static function capability(): string {
        return PressHub_Capabilities::manage();
    }

    public static function url( string $anchor = '' ): string {
        $url = PressHub_Admin_Menu::url( self::SLUG );
        return '' !== $anchor ? $url . '#' . rawurlencode( $anchor ) : $url;
    }

    public function add_admin_menu(): void {
        add_submenu_page(
            PressHub_Admin_Menu::PARENT,
            PressHub_Admin_Menu::page_title( __( 'Help', 'presshub-ai-editor' ) ),
            __( 'Help', 'presshub-ai-editor' ),
            self::capability(),
            self::SLUG,
            [ __CLASS__, 'render_page' ]
        );
    }

    public function enqueue_assets( $hook ): void {
        if ( ! PressHub_Admin_Menu::is_page_hook( (string) $hook, self::SLUG ) || ! current_user_can( self::capability() ) ) {
            return;
        }
        wp_enqueue_style( 'presshub-ai-help', PRESSHUB_AI_URL . 'assets/css/help.css', [], PRESSHUB_AI_VERSION );
    }

    public static function render_page(): void {
        if ( ! current_user_can( self::capability() ) ) {
            wp_die( esc_html__( 'You do not have permission to view the PressHub help.', 'presshub-ai-editor' ) );
        }
        echo self::build_page(); // phpcs:ignore WordPress.Security.EscapeOutput -- every part is escaped in build_page().
    }

    // ------------------------------------------------------------------
    // Page
    // ------------------------------------------------------------------

    /** The whole page as HTML (escaped). */
    public static function build_page(): string {
        $html  = '<div class="wrap presshub-help" id="presshub-help-page">';
        $html .= '<h1>' . esc_html( PressHub_Admin_Menu::page_title( __( 'Help', 'presshub-ai-editor' ) ) ) . '</h1>';
        $html .= self::p( __( 'How the editorial knowledge features and the daily research articles work: the editorial agenda, policy fiches, people fiches, editorial memory, the AI journalist team, questions during drafting and email approval. This page explains what each feature does, to which AI tasks it adds text or limits, how it changes what PressHub writes, and where it stops working. Its last section shows what each kind of post becomes on each social platform.', 'presshub-ai-editor' ), 'presshub-help-lead' );
        $html .= self::toc();
        $html .= self::section_status();
        $html .= self::section_overview();
        $html .= self::section_research();
        $html .= self::section_team();
        $html .= self::section_questions();
        $html .= self::section_approval();
        $html .= self::section_research_limits();
        $html .= self::section_agenda();
        $html .= self::section_policies();
        $html .= self::section_agenda_vs_policies();
        $html .= self::section_people();
        $html .= self::section_memory();
        $html .= self::section_limitations();
        $html .= self::section_where();
        $html .= self::section_export();
        $html .= self::section_social();
        return $html . '</div>';
    }

    /** Section anchors and titles, in page order. */
    public static function sections(): array {
        return [
            'status'     => __( 'Right now on this site', 'presshub-ai-editor' ),
            'overview'   => __( 'How the features fit together', 'presshub-ai-editor' ),
            'research'   => __( 'Daily research articles', 'presshub-ai-editor' ),
            'team'       => __( 'AI journalist team and roles', 'presshub-ai-editor' ),
            'questions'  => __( 'Questions during drafting', 'presshub-ai-editor' ),
            'approval'   => __( 'Email approval', 'presshub-ai-editor' ),
            'research-limits' => __( 'Research limits and cuts', 'presshub-ai-editor' ),
            'agenda'     => __( 'Editorial agenda', 'presshub-ai-editor' ),
            'policies'   => __( 'Policy fiches', 'presshub-ai-editor' ),
            'choose'     => __( 'Agenda or policy fiche?', 'presshub-ai-editor' ),
            'people'     => __( 'People fiches', 'presshub-ai-editor' ),
            'memory'     => __( 'Editorial memory', 'presshub-ai-editor' ),
            'limits'     => __( 'Limitations', 'presshub-ai-editor' ),
            'where'      => __( 'Where to change things and check what was sent', 'presshub-ai-editor' ),
            'export'     => __( 'Export logs & diagnostics', 'presshub-ai-editor' ),
            'social'     => __( 'Social posts: what is made, where and when', 'presshub-ai-editor' ),
        ];
    }

    private static function toc(): string {
        $items = '';
        foreach ( self::sections() as $id => $label ) {
            $items .= '<li><a href="#presshub-help-' . esc_attr( $id ) . '">' . esc_html( $label ) . '</a></li>';
        }
        return '<nav class="presshub-help-toc" aria-label="' . esc_attr__( 'On this page', 'presshub-ai-editor' ) . '"><h2>' . esc_html__( 'On this page', 'presshub-ai-editor' ) . '</h2><ol>' . $items . '</ol></nav>';
    }

    // ------------------------------------------------------------------
    // Sections
    // ------------------------------------------------------------------

    private static function section_status(): string {
        $rows = [];

        $agenda = PressHub_AI_Editorial_Agenda::get();
        $active = count( PressHub_AI_Editorial_Agenda::active_themes( $agenda ) );
        $rows[] = [
            self::link( PressHub_AI_Fiches_Admin::agenda_url(), __( 'Editorial agenda', 'presshub-ai-editor' ) ),
            $agenda['version'] > 0
                /* translators: 1: version number, 2: number of themes */
                ? esc_html( sprintf( _n( 'Version %1$d, %2$d theme that has not expired.', 'Version %1$d, %2$d themes that have not expired.', $active, 'presshub-ai-editor' ), (int) $agenda['version'], $active ) )
                : esc_html__( 'Not written yet, so no AI call gets an agenda.', 'presshub-ai-editor' ),
        ];

        $fiches    = PressHub_AI_Policy_Fiches::all();
        $published = count( array_filter( $fiches, static function ( $f ) { return 'published' === $f['status']; } ) );
        $rows[]    = [
            self::link( PressHub_AI_Policy_Fiches::page_url(), __( 'Policy fiches', 'presshub-ai-editor' ) ),
            /* translators: 1: published fiches, 2: draft fiches */
            esc_html( sprintf( __( '%1$d published (sent to the AI), %2$d drafts (never sent).', 'presshub-ai-editor' ), $published, count( $fiches ) - $published ) )
                . ( PressHub_AI_Policy_Fiches::is_enabled() ? '' : ' ' . self::off_badge() ),
        ];

        $people   = PressHub_AI_Stakeholders::all();
        $locked   = count( array_filter( $people, static function ( $f ) { return $f['locked']; } ) );
        $excluded = count( array_filter( $people, static function ( $f ) { return $f['excluded']; } ) );
        $rows[]   = [
            self::link( PressHub_AI_Fiches_Admin::people_url(), __( 'People fiches', 'presshub-ai-editor' ) ),
            /* translators: 1: fiches, 2: locked, 3: excluded */
            esc_html( sprintf( __( '%1$d fiches, %2$d locked, %3$d excluded.', 'presshub-ai-editor' ), count( $people ), $locked, $excluded ) )
                . ( PressHub_AI_Stakeholders::is_enabled() ? '' : ' ' . self::off_badge() ),
        ];

        $rows[] = [
            self::link( PressHub_Admin_Menu::url( 'presshub-ai-memory' ), __( 'Editorial memory', 'presshub-ai-editor' ) ),
            PressHub_AI_Settings_Storage::get_memory_enabled()
                /* translators: 1: recent days, 2: background days */
                ? esc_html( sprintf( __( 'On. Recent window %1$d days of daily digests, background window %2$d days of weekly rollups.', 'presshub-ai-editor' ), PressHub_AI_Settings_Storage::get_memory_daily_days(), PressHub_AI_Settings_Storage::get_memory_background_days() ) )
                : self::off_badge() . ' ' . esc_html__( 'People and policy fiches are off too, because they need memory on.', 'presshub-ai-editor' ),
        ];

        $html  = self::p( __( 'A quick look at what each feature holds today. Follow a link to open its page.', 'presshub-ai-editor' ) );
        $html .= self::table( [ __( 'Feature', 'presshub-ai-editor' ), __( 'State', 'presshub-ai-editor' ) ], $rows, true );
        return self::section( 'status', $html );
    }

    private static function section_overview(): string {
        $html  = self::p( __( 'Every text that PressHub writes with AI starts from a prompt: the instructions for that task (for example the daily briefing prompt) plus the material (the harvested articles, the draft, the post). The four features add short blocks of editorial knowledge to the instructions, in this order:', 'presshub-ai-editor' ) );
        $html .= self::ol( [
            __( 'Editorial memory, for the daily briefing and the podcast script only: what PressHub published in recent days, so today continues the story instead of starting it again.', 'presshub-ai-editor' ),
            __( 'Editorial agenda: the themes you want followed this week and your standing guidance. It goes to every editorial AI task.', 'presshub-ai-editor' ),
            __( 'People fiches: for the people named in the material, their current role, party and latest stated positions.', 'presshub-ai-editor' ),
            __( 'Policy fiches: for the policy files mentioned in the material, the newsroom\'s principles, framing rules, checked facts and the claims to watch.', 'presshub-ai-editor' ),
            __( 'Fact checks: claims, photos, videos or slogans that a fact-checker found false, as a published briefing reported them. They are kept in the editorial memory and go to any task whose material repeats them, so the post says the claim was checked instead of passing it on.', 'presshub-ai-editor' ),
        ] );
        $html .= self::p( __( 'The articles still decide what happened today. The editorial knowledge decides how it is selected, ordered, titled and framed, and what the AI must not repeat as fact. Each block has its own size limit per task (in characters). When a block is longer than its limit, its least important part is dropped first. Memory is also shrunk when the articles alone come close to the model\'s limit; the other blocks only follow their own limit.', 'presshub-ai-editor' ) );
        $html .= self::h3( __( 'Which AI task gets what', 'presshub-ai-editor' ) );
        $html .= self::p( __( 'Read from the current settings. A number is the most characters of that block the task can receive; a dash means the task never gets it.', 'presshub-ai-editor' ) );
        $html .= self::table(
            [ __( 'AI task', 'presshub-ai-editor' ), __( 'Memory', 'presshub-ai-editor' ), __( 'Agenda', 'presshub-ai-editor' ), __( 'People', 'presshub-ai-editor' ), __( 'Policies (parts sent)', 'presshub-ai-editor' ), __( 'Fact checks', 'presshub-ai-editor' ) ],
            self::matrix_rows(),
            true
        );
        $html .= self::p( __( 'Never receive any of it: the AI calls that only extract facts or classify (building memory digests and weekly rollups, extracting people and policy updates, intent detection in the co-pilot, reading uploaded files, image and speech generation). They must report what the text says, not the newsroom line. The Trending in Cyprus summary gets fact checks only, so it can say when a trending post repeats something already shown to be false, and the roundup adds a note under that post.', 'presshub-ai-editor' ) );
        return self::section( 'overview', $html );
    }

    /**
     * The AI tasks in the table: the action each call sets (exactly as in
     * set_action() / current_action) => label. HelpPageTest checks that every
     * key is a real action in the code.
     */
    public static function tasks(): array {
        return [
            'briefing_curation'     => __( 'Daily briefing text (morning and noon)', 'presshub-ai-editor' ),
            'daily_dossier'         => __( 'Daily dossier (internal story list)', 'presshub-ai-editor' ),
            'podcast_script'        => __( 'Podcast script', 'presshub-ai-editor' ),
            'coauthor_draft'        => __( 'Co-author draft in the post editor', 'presshub-ai-editor' ),
            'copilot_chat'          => __( 'Co-pilot chat in the post editor', 'presshub-ai-editor' ),
            'coauthor_scorecard'    => __( 'QA gate: editorial and legal review', 'presshub-ai-editor' ),
            'seo_review'            => __( 'QA gate: SEO check', 'presshub-ai-editor' ),
            'generate_post_seo'     => __( 'SEO tags, meta description and focus keyphrase', 'presshub-ai-editor' ),
            'social_copy_facebook'  => __( 'Social post copy (X, Facebook, Instagram, TikTok)', 'presshub-ai-editor' ),
            'social_tiktok_shorts'  => __( 'TikTok short and Reel plan', 'presshub-ai-editor' ),
            'social_short_translation' => __( 'Shorts translation (other languages)', 'presshub-ai-editor' ),
            'social_trending_summary' => __( 'Trending in Cyprus summary', 'presshub-ai-editor' ),
            'generate_image_prompt' => __( 'Featured image prompt', 'presshub-ai-editor' ),
            'research_topic_selection' => __( 'Research article topic chooser', 'presshub-ai-editor' ),
            'research_orchestrator' => __( 'Research orchestrator', 'presshub-ai-editor' ),
            'research_article'      => __( 'Research article single writer (fallback)', 'presshub-ai-editor' ),
            'journalist_editor'     => __( 'AI journalist team: Editor', 'presshub-ai-editor' ),
            'journalist_researcher' => __( 'AI journalist team: Researcher', 'presshub-ai-editor' ),
            'journalist_investigator' => __( 'AI journalist team: Investigator', 'presshub-ai-editor' ),
            'journalist_writer'     => __( 'AI journalist team: Writer', 'presshub-ai-editor' ),
            'journalist_fact_checker' => __( 'AI journalist team: Fact-Checker', 'presshub-ai-editor' ),
            'journalist_copy_editor' => __( 'AI journalist team: Copy Editor', 'presshub-ai-editor' ),
            'journalist_legal_reviewer' => __( 'AI journalist team: Legal Reviewer', 'presshub-ai-editor' ),
            'journalist_seo_editor' => __( 'AI journalist team: SEO Editor', 'presshub-ai-editor' ),
        ];
    }

    /** Whether automatic #411 research runs are switched on (read live, never hard-coded). */
    private static function research_enabled(): bool {
        if ( method_exists( 'PressHub_AI_Settings_Storage', 'get_research_articles_enabled' ) ) {
            return (bool) PressHub_AI_Settings_Storage::get_research_articles_enabled();
        }
        return 1 === (int) get_option( 'presshub_ai_research_articles_enabled', 0 );
    }

    /** Rows of the "which task gets what" table. */
    public static function matrix_rows(): array {
        $tasks     = self::tasks();
        $memory_on = PressHub_AI_Settings_Storage::get_memory_enabled();
        $memory    = [
            'briefing_curation' => PressHub_AI_Settings_Storage::get_memory_briefing_budget_chars(),
            'podcast_script'    => PressHub_AI_Settings_Storage::get_memory_podcast_budget_chars(),
        ];
        $rows = [];
        foreach ( $tasks as $action => $label ) {
            $policy = PressHub_AI_Policy_Fiches::budget_for( $action );
            $rows[] = [
                esc_html( $label ),
                esc_html( isset( $memory[ $action ] ) && $memory_on ? self::chars( $memory[ $action ] ) : self::chars( 0 ) ),
                esc_html( self::chars( PressHub_AI_Editorial_Agenda::budget_for( $action ) ) ),
                esc_html( self::chars( PressHub_AI_Stakeholders::is_enabled() ? PressHub_AI_Stakeholders::budget_for( $action ) : 0 ) ),
                esc_html( $policy > 0 && PressHub_AI_Policy_Fiches::is_enabled()
                    ? self::chars( $policy ) . ' (' . self::parts_label( PressHub_AI_Policy_Fiches::parts_for( $action ) ) . ')'
                    : self::chars( 0 ) ),
                esc_html( self::chars( class_exists( 'PressHub_AI_Fact_Checks' ) && PressHub_AI_Fact_Checks::is_enabled() ? PressHub_AI_Fact_Checks::budget_for( $action ) : 0 ) ),
            ];
        }
        return $rows;
    }

    /** Translated label of a web research provider value. */
    public static function search_mode_label( string $mode ): string {
        $labels = [
            'gemini_search'       => __( 'Google Gemini Search Grounding', 'presshub-ai-editor' ),
            'deepseek_search_api' => __( 'DeepSeek Search API', 'presshub-ai-editor' ),
            'deepseek_web_tools'  => __( 'DeepSeek Web Tools', 'presshub-ai-editor' ),
        ];
        return $labels[ $mode ] ?? $mode;
    }

    /** Daily research articles (#411/#470/#475/#476): plain English, live settings. */
    private static function section_research(): string {
        $count    = PressHub_AI_Settings_Storage::get_research_articles_count();
        $search_mode = PressHub_AI_Settings_Storage::get_research_search_mode();
        $dedup    = PressHub_AI_Settings_Storage::get_research_articles_dedup_days();
        $min      = PressHub_AI_Settings_Storage::get_research_articles_min_words();
        $max      = PressHub_AI_Settings_Storage::get_research_articles_max_words();
        $queries  = PressHub_AI_Settings_Storage::get_research_max_queries_per_topic();
        $sources  = PressHub_AI_Settings_Storage::get_research_max_sources_per_topic();
        $fetch    = PressHub_AI_Settings_Storage::get_research_deepseek_fetch_top();
        $wait     = PressHub_AI_Settings_Storage::get_research_memory_wait_min();
        $langs    = PressHub_AI_Settings_Storage::get_research_search_languages();
        $extra_on = PressHub_AI_Settings_Storage::get_research_extra_search_languages();
        $min_langs = PressHub_AI_Settings_Storage::get_research_min_source_languages();
        $per_site = PressHub_AI_Settings_Storage::get_research_max_sources_per_website();
        $stagger  = PressHub_AI_Settings_Storage::get_research_articles_stagger_min();
        $auto     = self::research_enabled();
        $grace    = method_exists( 'PressHub_AI_Settings_Storage', 'get_research_trigger_fallback_min' ) ? PressHub_AI_Settings_Storage::get_research_trigger_fallback_min() : 45;
        $category = method_exists( 'PressHub_AI_Settings_Storage', 'get_research_articles_category' ) ? PressHub_AI_Settings_Storage::get_research_articles_category() : 0;
        $note_on  = method_exists( 'PressHub_AI_Settings_Storage', 'get_research_ai_note_enabled' ) ? PressHub_AI_Settings_Storage::get_research_ai_note_enabled() : false;
        $note_page = method_exists( 'PressHub_AI_Settings_Storage', 'get_research_ai_note_page_id' ) ? PressHub_AI_Settings_Storage::get_research_ai_note_page_id() : 0;
        $note_page_title = __( 'none', 'presshub-ai-editor' );
        if ( $note_page > 0 && function_exists( 'get_post' ) ) {
            $note_page_post = get_post( $note_page );
            if ( $note_page_post && 'page' === (string) ( $note_page_post->post_type ?? '' ) && 'publish' === (string) ( $note_page_post->post_status ?? '' ) ) {
                $note_page_title = trim( (string) ( $note_page_post->post_title ?? '' ) );
                if ( '' === $note_page_title ) {
                    $note_page_title = '#' . (int) $note_page;
                }
            }
        }
        $html  = self::p( __( 'Daily research articles are original, attributed Greek articles written by PressHub on selected stories. The Research Orchestrator is the only research-article path: it plans on its own frontier model, calls PressHub tools and worker roles, keeps short summaries plus stored full payloads, and sends the finished draft to the configured Research approvers. It never writes the article body itself, invents facts, or bypasses code checks.', 'presshub-ai-editor' ) );
        $html .= self::h3( __( 'How a day works', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            sprintf(
                /* translators: %d: topics per day */
                __( 'The topic chooser proposes up to %d topics for the day as daily-count guidance; extra topics are not clipped and a quiet day may choose fewer or none. Each topic becomes one working post for its date and topic key; a retry, review or correction updates that same post and never creates a duplicate.', 'presshub-ai-editor' ),
                $count
            ),
            sprintf(
                /* translators: %d: days */
                __( 'Repeat-window guidance: a story key already used by an earlier research article in the last %d days is weighed by the Orchestrator, who decides whether a follow-up is justified and may note a departure to approvers; stories that only appeared in the morning briefing are not treated as repeats.', 'presshub-ai-editor' ),
                $dedup
            ),
            sprintf(
                /* translators: 1: minimum words, 2: maximum words */
                __( 'Length (%1$d to %2$d words) and two to four subheadings are editorial guidance shown with the principles, never hard stops. Hard code checks stay binding: every link must be on the verified source list, every direct quote must appear word-for-word in a source, Πηγές is built and checked by code, safe URLs/code, query/plan contracts, cost/turn/loop caps, the QA gate and human approval. A draft citing no verified source for one of its source languages gets a non-blocking warning naming the missing languages; source count and language mix are principles/guidance, not floors.', 'presshub-ai-editor' ),
                $min,
                $max
            ),
            sprintf(
                /* translators: 1: search queries, 2: top sources, 3: fetched pages, 4: memory wait, 5: search languages, 6: extra languages on/off, 7: max sources per website, 8: min source languages */
                __( 'The evidence pack uses the preferred search languages (%5$s) and extra relevant languages (%6$s) as language-mix guidance, not a hard per-language requirement (a reason for extra languages is helpful guidance); about %1$d queries per topic is guidance too. Source and website caps (guidance %2$d per topic, %7$d per website) and the source-language guidance (%8$d) are passed to the Orchestrator and never drop sources: only hard rules (safe URL, page text, citable allowlist) drop sources, and a missing language or few sources is a visible warning/departure note, never a topic stop. It fetches up to %3$d top pages (DeepSeek Search API only) while checking public addresses and waits up to %4$d minutes inside one shared bound for long-term memory recall and the topic social search; without a usable provider, key or model the run fails loudly. With memory off or nothing cached, it reads exactly what it read before.', 'presshub-ai-editor' ),
                $queries,
                $sources,
                $fetch,
                $wait,
                implode( ', ', $langs ),
                $extra_on ? __( 'on', 'presshub-ai-editor' ) : __( 'off', 'presshub-ai-editor' ),
                $per_site,
                $min_langs
            ),
            sprintf(
                /* translators: %s: current web research provider label */
                __( 'Web research provider: %1$s. Google Gemini Search Grounding returns a grounded answer with cited pages; DeepSeek Search API searches and optionally fetches pages; DeepSeek Web Tools runs on deepseek-flash and lets the model search and read pages inside the model call: the search itself is not billed separately, only its tokens are billed. Every returned or cited link passes the safe link check, and citations outside the returned sources are dropped and recorded. Web search runs one call per language/localization (BCP-47 context, e.g. el-CY, en-GB, ru-RU) and every call is logged and counts toward the cost ceilings. Web search routing can stay one provider or use the tier and language router (tier_language): primary-source and non-Greek queries go to DeepSeek Search API and the rest to Gemini Search Grounding, forwarding localization and optional site:/-site:/lang: operators (a query with operators that returns nothing is retried once without them), with a per-language fetch quota, one fetched page per outlet family and one result per outlet family across both services (each dropped duplicate is recorded as outlet_duplicate); with only one backend configured the router uses that one, and a configured backend that fails stops loudly. Website and language-diversity accounting compare registrable domains (so sibling editions such as en.philenews.com and www.philenews.com count as one website); configured harvester feed domains are tagged daily news (daily_news_outlet) and ranked below primary, official, international and social sources without hard drops. Web pages are read as text; PDF pages are sent to the PDF reader model row in AI models (no PHP PDF library, no worker job) within the configured byte and page limits, and HTTP-200 consent-wall or paywall-stub pages are detected and dropped with their own recorded reason instead of becoming page text.', 'presshub-ai-editor' ),
                self::search_mode_label( $search_mode )
            ),
            sprintf(
                /* translators: 1: max turns per article, 2: max turns per round, 3: max cost per article, 4: max cost per day */
                __( 'The Research Orchestrator runs a bounded tool loop on its own frontier model: it plans and calls PressHub tools, receives short tool summaries and opens stored full payloads only when needed. It may use at most %1$d turns per article and %2$d turns per approval round (productive turns; refused or failed tool calls do not use a turn or search count), with estimated cost ceilings of $%3$.2f per article and $%4$.2f per day (0 disables a ceiling). Long runs and comment revisions checkpoint their progress and newly merged sources between background requests so server timeouts do not lose research or interrupt revisions. Round 1 and approval comment revisions reserve their last two turns to draft or revise with the writer role from the current evidence and editor comments before any turn-limit escalation; a failed or timed-out revision keeps the comments for Run pending comments. Answering a non-limit question grants only the missing turn headroom so one base round remains (never at a cost stop), still capped at 2× max turns and logged, so the editor\'s instruction is applied before any limit stop. When it is stuck, unsure or reaches a limit it stops and tells the human editors and Research approvers; it never guesses or publishes quietly.', 'presshub-ai-editor' ),
                PressHub_AI_Settings_Storage::get_research_orchestrator_max_turns_per_article(),
                PressHub_AI_Settings_Storage::get_research_orchestrator_max_turns_per_round(),
                PressHub_AI_Settings_Storage::get_research_max_cost_per_article(),
                PressHub_AI_Settings_Storage::get_research_max_cost_per_day()
            ),
            sprintf(
                /* translators: 1: academic search on/off state, 2: max academic sources per topic, 3: max per venue */
                __( 'Academic search is %1$s. When on and its connection (OpenAlex API key and contact email in Settings → Connections → Academic search) is valid, the academic pre-loop runs the topic chooser academic_queries before Round 1 (results go through the same safe-link check, page/abstract text and source id pipeline with tier academic) and the Research Orchestrator may also call the academic_search tool: one request each to OpenAlex and Crossref per call, results merged and deduplicated by DOI, every link checked by the safe-link guard (only public https links become citable); about %2$d academic sources per search with about %3$d from one venue is editorial guidance passed to the Orchestrator, not a cap that drops sources or clips queries (unsafe links and duplicate DOIs are still dropped and recorded). Without a valid connection the pre-loop is skipped and logged, never an error, and academic_search is left out of the tool catalog; while it is off the tool refuses loudly and web search is unchanged; Setup Check reports a missing or invalid academic connection while it is on.', 'presshub-ai-editor' ),
                PressHub_AI_Settings_Storage::get_research_academic_search_enabled() ? __( 'on', 'presshub-ai-editor' ) : __( 'off', 'presshub-ai-editor' ),
                PressHub_AI_Settings_Storage::get_research_max_sources_per_topic(),
                PressHub_AI_Settings_Storage::get_research_max_sources_per_website()
            ),
            __( 'After the draft, the same post is prepared as Pending: its featured image flow runs with the research template, automatic SEO refreshes its metadata, internal links are added, Πηγές is rebuilt, and the existing quality gate reviews it. A gate hold or error leaves the post Pending in Held by QA and alerts the editor; nothing publishes on a hold.', 'presshub-ai-editor' ),
            __( 'Every research article goes through the orchestrated approval loop and stays Pending until one active Research approver replies (approve, request revisions, or submit a corrected version); every editor response is forwarded to all editors, and no old team or single-writer path runs as a fallback. Active Research approvers can act from the latest approval email link (single-use tokens) or directly while signed in on PressHub → Research articles; the working post editor still shows the Editor approval box when approval applies.', 'presshub-ai-editor' ),
            sprintf(
                /* translators: 1: on/off state, 2: chosen AI-use page title or 'none' */
                __( 'The reader-facing AI-assistance note and named sign-off is %1$s. When on, each newly published approved research article ends with the editable Greek note just before Πηγές, naming every approver who approved that exact version by their display names (never login or email) with the approval date, and linking to the chosen AI-use page (%2$s) when there is one. Turning it off stops adding notes to newly published articles; already published articles are left alone. The wording and the AI-use page are in Settings → Daily Briefing → Research articles.', 'presshub-ai-editor' ),
                $note_on ? __( 'on', 'presshub-ai-editor' ) : __( 'off', 'presshub-ai-editor' ),
                $note_page_title
            ),
            __( 'Corrections and updates: a published research article has a Corrections and updates box in the article editor and the full list in the PressHub → Research articles workbench, visible to editors with the Daily Briefing permission. The editor fixes the article text in the normal WordPress editor first, then records a Correction or an Update from the matching prefilled editable Greek notice. The two editable templates are Correction notice template and Update notice template in Settings → Daily Briefing → Research articles (placeholders {date} and {text}; Load default template restores the built-in wording). The dated notice block is placed at the top of the article, newest first, older notices stay visible and normal saves cannot remove them. Each save stores a correction record (type, notice text, internal reason, date, editor display name, article version fingerprint) in the box and the Research articles workbench and writes an audit entry. For a Correction, the checked option (on by default) adds it to the internal corrections guidance later research runs read, tied to the story key and article; this is guidance only and never a verified source, and updates never feed it.', 'presshub-ai-editor' ),
        ] );
        $html .= self::h3( __( 'Running and reading it', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            sprintf(
                /* translators: 1: on/off state, 2: fallback grace minutes */
                __( 'Automatic daily runs: %1$s. They start after the morning briefing and podcast are ready; when the podcast is late, the run starts without it after %2$d minutes (0 waits for the podcast). Noon never starts a run. The hourly watchdog resumes unfinished runs and starts a missed day. Manual Run today\'s topics and Retry failed topic on PressHub → Research articles work for editors with the Daily Briefing permission and are audited.', 'presshub-ai-editor' ),
                $auto ? __( 'On', 'presshub-ai-editor' ) : __( 'Off (the enable switch is off by default)', 'presshub-ai-editor' ),
                $grace
            ),
            sprintf(
                /* translators: 1: maximum automatic attempts per topic per day, 2: next attempt number after the limit. */
                __( 'Retry failed topic on PressHub → Research articles works as a manual override: it retries a failed topic even after the daily limit of %1$d attempts (automatic retries still stop at %1$d). The attempt count keeps going up (for example %2$d of %1$d) and each override is recorded in the audit log.', 'presshub-ai-editor' ),
                (int) PressHub_AI_Research_Articles::MAX_ATTEMPTS,
                (int) PressHub_AI_Research_Articles::MAX_ATTEMPTS + 1
            ),
            __( 'The Daily Briefing Hub shows today\'s run and each topic\'s state, errors and warnings. PressHub → Research articles lists every attempted research article (including pre-post failures, save-halted topics and older articles) and its workbench opens each orchestrator round: turns/searches/cost used against their limits, each approver and comment status, the per-comment report, stored tool-result summaries with Open payload links for the read-only escaped full payload, and why a limit, failure or open doubt stopped the run. The Review & Feedback tab shows the approval section, the question box and the signed-in active Research approver actions, and the Approval Emails tab lists the approval mailbox record.', 'presshub-ai-editor' ),
            sprintf(
                /* translators: 1: spacing minutes, 2: category ID */
                __( 'Approval spacing is %1$d minutes (0 publishes immediately; above 0 reserves the next free future slot and never backdates). The working post uses category ID %2$d (0 means the site default) and pre-fills the research story tag.', 'presshub-ai-editor' ),
                $stagger,
                $category
            ),
            __( 'When an article is published (by an active approver or at its scheduled slot), the existing social posting and long-term memory retention follow using the final post and its research metadata. Drafts, previews, held and unpublished articles are never retained.', 'presshub-ai-editor' ),
        ] );
        return self::section( 'research', $html );
    }

    /** The reusable AI journalist worker roles and their live shared-guidance budgets. */
    private static function section_team(): string {
        $html  = self::p( __( 'The AI journalist team is the set of eight reusable worker roles the Research Orchestrator assigns work to. The orchestrator is the planning brain and the only hand-off point; worker roles are cheaper models that perform one bounded assignment each and never plan a whole run or make approval decisions. Every answer is recorded as a generation record, and the same work request, evidence pack and verified source list are used throughout.', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            __( 'Worker roles are assigned by the Research Orchestrator; there are no team master or fallback switches and no single-writer route any more. The old team settings were retired in 2.142.0 and removed by the 2.143.0 settings clean-up release.', 'presshub-ai-editor' ),
            __( 'Work limits belong to the Research Orchestrator: turns and estimated cost per article/round/day, searches and revision loops per approval round. Round-1 discovery searches are counted separately in round1_searches and never consume the approval-round search guidance. The social_monitor tool filters the monitor store by topic/keyword, language and date without ever marking posts used; after topic selection a capability-gated worker topic social search job runs before Round 1 and its cached results are verified and tagged social_primary through the same pipeline; an offline worker continues cleanly and logs the missing search. Verified discovery results (web_search, academic_search, fetch_source, archive_search, filtered social_monitor and document_portal) are merged into the writer\'s evidence through the same fetch and safe-link verification as pre-loop evidence, and the Orchestrator sees each verified source\'s domain, language and source_tier plus a compact source_mix summary. The editorial principles include an Originality & Source-Tier Diversity principle, and the Orchestrator closes gaps when daily_news_outlet dominates the source_mix using academic_search, fetch_source (including PDF extraction) and filtered social_monitor in any language/localization that matches the story\'s geography. The QA review and approval emails show the full Source Mix with kept/dropped counts by source_type and tier, extending the one-line summary. Worker role calls count towards the orchestrator turn that starts them; a worker failure is surfaced to the orchestrator, which escalates to the editors instead of guessing.', 'presshub-ai-editor' ),
            __( 'The roles edit the same working post draft and keep an append-only history: every version, role contribution, orchestrator decision, human edit, QA result, approval state and per-comment report. Users with the Daily Briefing permission can compare any two versions word by word and restore an older version while the post is still in draft or awaiting approval.', 'presshub-ai-editor' ),
            __( 'Each role has one AI model row that follows the Research writer row unless overridden; missing providers or keys fail loudly before any call, with no site-default fallback.', 'presshub-ai-editor' ),
        ] );
        $html .= self::h3( __( 'What each role does', 'presshub-ai-editor' ) );
        $html .= self::table(
            [ __( 'Role', 'presshub-ai-editor' ), __( 'What it does', 'presshub-ai-editor' ) ],
            [
                [ esc_html__( 'Editor', 'presshub-ai-editor' ), esc_html__( 'Turns an orchestrator assignment into bounded editorial instructions and checks findings before a draft is accepted. It never adds unverified facts, figures or quotes of its own.', 'presshub-ai-editor' ) ],
                [ esc_html__( 'Researcher', 'presshub-ai-editor' ), esc_html__( 'Turns a research assignment into targeted queries and notes from the evidence pack and verified sources; it never invents sources.', 'presshub-ai-editor' ) ],
                [ esc_html__( 'Investigator', 'presshub-ai-editor' ), esc_html__( 'Checks each source, claim, quote and contradiction, maps claims to sources, marks blocking or non-blocking findings and says what evidence or human question is needed. It does not rewrite the article.', 'presshub-ai-editor' ) ],
                [ esc_html__( 'Writer', 'presshub-ai-editor' ), esc_html__( 'Writes and revises the Greek article from the verified evidence only, with a headline, summary, two to four subheadings and inline links to verified sources. It leaves Πηγές to code and never invents facts, quotes or sources; approver comments and human answers are guidance, not verified sources.', 'presshub-ai-editor' ) ],
                [ esc_html__( 'Fact-Checker', 'presshub-ai-editor' ), esc_html__( 'Checks factual claims, figures and attributions against the evidence, using the claim ledger and sourced notes; findings go to the orchestrator.', 'presshub-ai-editor' ) ],
                [ esc_html__( 'Copy Editor', 'presshub-ai-editor' ), esc_html__( 'Reviews clarity, headline, structure, style and Greek copy without changing facts or adding unsupported claims.', 'presshub-ai-editor' ) ],
                [ esc_html__( 'Legal Reviewer', 'presshub-ai-editor' ), esc_html__( 'Flags legal and libel risk in wording and framing, without claiming legal clearance or giving legal advice; the human editor keeps the legal decision.', 'presshub-ai-editor' ) ],
                [ esc_html__( 'SEO Editor', 'presshub-ai-editor' ), esc_html__( 'Suggests focus keyphrase, meta description, tags and search-friendly headings; automatic SEO still refreshes the final post metadata separately.', 'presshub-ai-editor' ) ],
            ],
            true
        );
        $html .= self::h3( __( 'What each role receives', 'presshub-ai-editor' ) );
        $html .= self::p( __( 'The numbers come from the live shared-guidance budgets and Corrections budget. A dash means the role gets none. Shared editorial guidance is clipped under each role\'s own action so cuts never leak between roles; the Writer and specialist roles only receive what their budget allows, and Corrections go to the Editor, Researcher, Investigator, Fact-Checker and Legal Reviewer through the bounded Corrections block.', 'presshub-ai-editor' ) );
        $role_rows = [];
        $role_actions = [
            'journalist_editor' => __( 'Editor', 'presshub-ai-editor' ),
            'journalist_researcher' => __( 'Researcher', 'presshub-ai-editor' ),
            'journalist_investigator' => __( 'Investigator', 'presshub-ai-editor' ),
            'journalist_writer' => __( 'Writer', 'presshub-ai-editor' ),
            'journalist_fact_checker' => __( 'Fact-Checker', 'presshub-ai-editor' ),
            'journalist_copy_editor' => __( 'Copy Editor', 'presshub-ai-editor' ),
            'journalist_legal_reviewer' => __( 'Legal Reviewer', 'presshub-ai-editor' ),
            'journalist_seo_editor' => __( 'SEO Editor', 'presshub-ai-editor' ),
        ];
        $corrections = class_exists( 'PressHub_AI_Corrections' ) ? PressHub_AI_Corrections::budget_for_action( 'journalist_editor' ) : 0;
        foreach ( $role_actions as $action => $label ) {
            $policy = PressHub_AI_Policy_Fiches::budget_for( $action );
            $role_rows[] = [
                esc_html( $label . ' (' . $action . ')' ),
                esc_html( self::chars( PressHub_AI_Editorial_Agenda::budget_for( $action ) ) ),
                esc_html( self::chars( PressHub_AI_Stakeholders::is_enabled() ? PressHub_AI_Stakeholders::budget_for( $action ) : 0 ) ),
                esc_html( $policy > 0 && PressHub_AI_Policy_Fiches::is_enabled() ? self::chars( $policy ) . ' (' . self::parts_label( PressHub_AI_Policy_Fiches::parts_for( $action ) ) . ')' : self::chars( 0 ) ),
                esc_html( self::chars( class_exists( 'PressHub_AI_Fact_Checks' ) && PressHub_AI_Fact_Checks::is_enabled() ? PressHub_AI_Fact_Checks::budget_for( $action ) : 0 ) ),
                esc_html( self::chars( class_exists( 'PressHub_AI_Corrections' ) ? PressHub_AI_Corrections::budget_for_action( $action ) : 0 ) ),
            ];
        }
        $html .= self::table( [ __( 'Role (action)', 'presshub-ai-editor' ), __( 'Agenda', 'presshub-ai-editor' ), __( 'People', 'presshub-ai-editor' ), __( 'Policies (parts)', 'presshub-ai-editor' ), __( 'Fact checks', 'presshub-ai-editor' ), __( 'Corrections', 'presshub-ai-editor' ) ], $role_rows, true );
        $html .= self::p( sprintf( /* translators: %s: live editor Corrections budget */ __( 'The Editor\'s Corrections budget is %s characters; the same live budget function fills the Corrections column for every role. Changes in Settings → Editorial knowledge → Advanced take effect immediately, and any guidance or Corrections left out by a limit is listed in that call\'s generation record under "Left out because of limits".', 'presshub-ai-editor' ), self::chars( $corrections ) ) );
        return self::section( 'team', $html );
    }

    /** Questions during drafting, with live limits. */
    private static function section_questions(): string {
        $max  = PressHub_AI_Settings_Storage::get_journalist_max_human_questions();
        $wait = PressHub_AI_Settings_Storage::get_journalist_human_answer_wait_min();
        $html  = self::p( __( 'When a story cannot be settled from the verified evidence, the Research Orchestrator can escalate to human editors through the PressHub questions store. Questions are shown in WordPress and by email; the answer is guidance, never a verified source, and the orchestrator stops rather than guessing when it is stuck, unsure or reaches a limit.', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            sprintf(
                /* translators: 1: max questions, 2: wait minutes */
                __( 'The per-article question maximum (%1$d) is editorial guidance shown to the Orchestrator, not a hard refusal (0 means prefer no questions). One pending question at a time and the %2$d-minute answer wait/timer remain workflow safety.', 'presshub-ai-editor' ),
                $max,
                $wait
            ),
            __( 'Editors see the question in a WordPress admin notice, the PressHub → Research articles workbench and the working post editor\'s question box. One question-alert email goes to the first valid Research approver when one is set, otherwise the Editor Notification Email or site administrator email. This alert is not an approval email and never contains an approval token or a working answer form without login.', 'presshub-ai-editor' ),
            __( 'Only users with the Daily Briefing permission can see or answer a question. Answers and declines need a WordPress security code and are audited; they are stored as human contributions and guidance, never as verified sources, so a quote or fact from an answer cannot be cited.', 'presshub-ai-editor' ),
            __( 'An answer resumes the stored topic step; a late answer is stored as a late contribution without restarting a finished run.', 'presshub-ai-editor' ),
            __( 'When the Approval mailbox is switched on and the recipient is a WordPress editor, the question-alert email also carries a single-use reply code and lets the recipient reply in plain text: ANSWER: or COMMENTS: for a question, the escalation choices shown in the email (CONTINUE for a turn limit up to twice the configured max turns, WRITE NOW, STOP; cost limits offer STOP only), with a WordPress link fallback. Editor responses are forwarded to all active editors. Replies are accepted only from the recipient\'s exact From and Reply-To address, within the deadline, in the email thread when thread headers are present, and never when authentication fails, attachments or forwarded content appear, or the code was already used.', 'presshub-ai-editor' ),
        ] );
        return self::section( 'questions', $html );
    }

    /** Email approval, the approval round report, and the approval box. */
    private static function section_approval(): string {
        $approvers = PressHub_AI_Settings_Storage::get_research_approvers();
        $wait      = PressHub_AI_Settings_Storage::get_journalist_approval_wait_hours();
        $loops     = PressHub_AI_Settings_Storage::get_research_round_max_loops();
        $searches  = PressHub_AI_Settings_Storage::get_research_round_max_searches();
        $stagger   = PressHub_AI_Settings_Storage::get_research_articles_stagger_min();
        $valid_cnt = 0;
        foreach ( $approvers as $uid ) {
            $ok = class_exists( 'PressHub_AI_Journalist_Approval' ) ? PressHub_AI_Journalist_Approval::is_valid_approver( (int) $uid ) : ( (int) $uid > 0 );
            if ( $ok ) {
                $valid_cnt++;
            }
        }
        $html  = self::p( __( 'When the Research Orchestrator finishes a draft and the quality gate passes, PressHub sends the approval package (draft, Πηγές, sources, orchestrator notes and any round comment report) to every configured Research approver with their own single-use approval links. One reply from any active approver is enough to approve, request revisions, or submit a corrected version, and every response is forwarded to all editors.', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            sprintf(
                /* translators: %d: valid approver count */
                __( 'Research approvers: %d valid user(s) configured. Every approver must have the Daily Briefing permission, edit rights and a valid email address. None or an unusable list fails loudly in Setup Check, the Hub and the audit log; no fallback address is ever used.', 'presshub-ai-editor' ),
                $valid_cnt
            ),
            sprintf(
                /* translators: 1: wait hours, 2: revision loops, 3: searches per round */
                __( 'Approval wait: %1$d hours (1 to 168). Maximum revision loops per round: %2$d (1 to 5), a hard loop cap. Approval-round search guidance: %3$d (0 to 6), shown to the Orchestrator and never a hard refusal (cost and turn caps still apply). Each review round sends a fresh email and new per-approver tokens; old tokens stop working.', 'presshub-ai-editor' ),
                $wait,
                $loops,
                $searches
            ),
            __( 'Comments from an approver immediately start the orchestrator revision round and are forwarded to all editors (old tokens for that round are superseded when the new package is sent). Each revision loop starts with a fresh round-turn budget and the full Orchestrator tool catalog (web_search, academic_search, fetch_source, social_monitor, archive_search, etc.) plus the existing evidence pack so additional research requested by editors can run. All pooled comments go directly to the Research Orchestrator, which decides what needs additional research versus editorial revision, stops with a question to editors if requests genuinely conflict or break the rules, and reports each comment\'s outcome. If research finds nothing, the article is sent without that element and the report lists the searches tried.', 'presshub-ai-editor' ),
            __( 'Per-comment report back: every approver receives the per-comment report by email (done / done in part / not done, with reason and searches tried): it is attached to the new approval package on a revised round, or sent as its own report email when the round is held by QA, has a conflict, hits a limit or fails. The same report is stored in Team history and shown in the Briefing Hub round view.', 'presshub-ai-editor' ),
            sprintf(
                /* translators: %d: spacing minutes */
                __( 'Approval by any active approver publishes immediately when approval spacing is 0; when spacing is above 0 (now %d minutes) it reserves the next free future slot, never backdated and never colliding. A Corrected version passing QA also publishes/schedules immediately on one approver\'s submission and is forwarded to all editors.', 'presshub-ai-editor' ),
                $stagger
            ),
            __( 'Approval mailbox replies: configured Research approvers can also reply to the approval email from a separate dedicated approval mailbox login (Connections → Approval mailbox, off by default; never the Press inbox or the QA alert email setting). The email carries a single-use reply code, Reply-To and Message-ID; a reply acts only when the sender (From) exactly equals an active approver email and Reply-To, when present, also equals it (an absent Reply-To is accepted), the reply code matches a current unused unexpired round, thread headers match, SPF/DKIM/DMARC do not fail, the body is plain text with no attachments or forwards, and exactly one marker is present: APPROVE, COMMENTS: or CORRECTED VERSION:. Rejected replies are logged, change nothing and send a short notice to use the secure link; secure links remain authoritative and fallback, and a mailbox read failure only logs a warning. Active Research approvers can also commission a brand-new research article by sending a plain-text email (no reply code needed, same exact sender/auth/no-attachment/no-forward checks) with NEW ARTICLE: or RESEARCH: in the subject or body; the Orchestrator queues it asynchronously, notifies all editors, researches and drafts the article, runs QA, and submits the approval package.', 'presshub-ai-editor' ),
            __( 'Approval mailbox sending and records: approval emails, resends and report emails go out over SMTP as the approval mailbox in Connections (SMTP host, port, STARTTLS/SSL, same mailbox username and password, Sent folder) with From and the envelope sender set to the mailbox address. There is no fallback to PHP mail: a send failure records email_sent=false with the server error, logs ERROR and shows on the approval box. Every sent message is stored in PressHub and appended to the mailbox Sent folder, linked to post, round, approver and Message-ID. Every received message read from the approval mailbox is stored too, linked to its post, round and approver (or marked unmatched/rejected with the reason), with its full body, before it moves to the processed folder. The Editor approval box lists the full sent and received exchange for editors. Missing outgoing settings or a failed test show in Setup Check and the Connections Test button.', 'presshub-ai-editor' ),
            __( 'Notes on editorial principles: after the hard checks pass and before the quality gate and approval hand-off, one bounded principles review call runs on the Orchestrator model. The approval email, approval box and PressHub → Research articles workbench review show each departure with its principle label and note (at most 6, label max 80 and note max 300 characters, plain text); with no departures they say "No departures from editorial principles." A corrected version or comment revision runs a fresh review and replaces the current notes, while each version keeps its own notes in Team history. If the review fails or is skipped at a cost/turn cap, the article continues and approvers see "Principles review did not complete: …"; the review never stops an article and never overrides a hard code check.', 'presshub-ai-editor' ),
        ] );
        return self::section( 'approval', $html );
    }

    /** Research limits and cuts, all numbers read from live settings/constants. */
    private static function section_research_limits(): string {
        $queries = PressHub_AI_Settings_Storage::get_research_max_queries_per_topic();
        $sources = PressHub_AI_Settings_Storage::get_research_max_sources_per_topic();
        $fetch   = PressHub_AI_Settings_Storage::get_research_deepseek_fetch_top();
        $wait    = PressHub_AI_Settings_Storage::get_research_memory_wait_min();
        $langs   = PressHub_AI_Settings_Storage::get_research_search_languages();
        $min_langs = PressHub_AI_Settings_Storage::get_research_min_source_languages();
        $per_site  = PressHub_AI_Settings_Storage::get_research_max_sources_per_website();
        $min     = PressHub_AI_Settings_Storage::get_research_articles_min_words();
        $max     = PressHub_AI_Settings_Storage::get_research_articles_max_words();
        $count   = PressHub_AI_Settings_Storage::get_research_articles_count();
        $dedup   = PressHub_AI_Settings_Storage::get_research_articles_dedup_days();
        $html  = self::p( __( 'Research separates hard limits enforced in code from editorial principles and guidance the Orchestrator weighs (reclassified in 2.143.28). Hard limits always stop or hold the article and can never be waived by a principle, lesson or model answer: verified links/source allowlist, exact quotations, no invented facts/quotes/people, Πηγές built from verified sources, safe URLs/page text/unsafe code, query syntax/script/language-tag match, plan/tool allowlist, blocked-tool guard, cost/turn/loop caps, the QA gate, human approval and security. Soft rules (one story, outside-source and language mix, length, structure, sections/per-section links, repeat window, daily topic count, query/source/search guidance and human-question maximum) are principles/guidance: they do not stop, reject, clip or drop, they are shown to the topic chooser/Orchestrator, and departures are explained in the note to approvers. When a technical context limit shortens material that would otherwise reach the AI, the cut is recorded, never silent: the evidence pack returns its cuts list, the generation record lists what was left out under "Left out because of limits" with the limit and room needed, and the log notes it.', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            sprintf(
                /* translators: 1: count, 2: dedup days, 3: min words, 4: max words */
                __( 'Editorial guidance, never a hard stop or clip: about %1$d topics per day (quiet days are allowed and extra topics are not clipped), a %2$d-day repeat window for story keys (the Orchestrator decides whether a follow-up is justified and notes departures), and about %3$d to %4$d words with two to four subheadings. Invalid or unusable topics are never filled with filler.', 'presshub-ai-editor' ),
                $count,
                $dedup,
                $min,
                $max
            ),
            sprintf(
                /* translators: 1: queries, 2: sources, 3: fetched pages, 4: memory wait minutes, 5: search languages, 6: min source languages, 7: max sources per website */
                __( 'Web search and evidence hard limits: each query must be non-empty, use a supported language tag and match that language\'s script; a failed provider/key/model stops loudly (no fallback to internal material); only safe URLs with usable page text on the citable allowlist become sources; dossier quotes are checked word-for-word; up to %3$d fetched top pages (DeepSeek Search API only; Web Tools reads pages inside the model call on deepseek-flash) and a %4$d-minute shared wait for memory recall and topic social search are technical bounds. Guidance only (never stop/clip/drop): about %1$d queries per topic, about %2$d external sources per topic and %7$d per website, preferred search languages (%5$s) and extra languages, and about %6$d source languages. A draft citing no source in one of its source languages or finding few sources/source languages continues with a warning/departure note instead of stopping; the Setup Check flags a missing/invalid provider when enabled. Relevant social, trending, document and archive items are ranked by relevance, weak one-term matches are filtered out, and per-type cap overages stay guidance (recorded, never hard drops); the QA review and approval emails include a one-line Source Mix by tier and languages and the full Source Mix with kept/dropped counts by source_type and tier. The Originality & Source-Tier Diversity principle guides the Orchestrator to close gaps when daily_news_outlet dominates rather than padding with daily-news coverage.', 'presshub-ai-editor' ),
                $queries,
                $sources,
                $fetch,
                $wait,
                implode( ', ', $langs ),
                $min_langs,
                $per_site
            ),
            sprintf(
                /* translators: 1: turns per article, 2: turns per round, 3: cost per article, 4: cost per day, 5: searches per round, 6: revision loops per round, 7: result retention days */
                __( 'Research Orchestrator hard limits: at most %1$d turns per article and %2$d turns per approval round (productive turns; refused or failed tool calls do not use a turn), estimated cost ceilings of $%3$.2f per article and $%4$.2f per day (0 disables a ceiling), and at most %6$d revision loops per approval round. About %5$d searches per approval round is guidance shown to the Orchestrator, not a hard refusal (cost/turn caps still apply). Stored tool results are kept for %7$d days before the daily clean-up prunes them. Hard limits are enforced by code, not left to the model; malformed plans get one repair retry then fail loudly, and round 1 and approval comment revisions reserve their last two turns to draft with the writer from the current evidence and editor comments (failed or timed-out revisions keep the comments for Run pending comments). Answering a non-limit question grants only the missing turn headroom so one base round remains, inside the 2× cap and logged, and never at a cost stop; answered turn/cost limit questions do not grant it. When the orchestrator is stuck, unsure or reaches a hard limit it stops and reports why to the human editors and approvers.', 'presshub-ai-editor' ),
                PressHub_AI_Settings_Storage::get_research_orchestrator_max_turns_per_article(),
                PressHub_AI_Settings_Storage::get_research_orchestrator_max_turns_per_round(),
                PressHub_AI_Settings_Storage::get_research_max_cost_per_article(),
                PressHub_AI_Settings_Storage::get_research_max_cost_per_day(),
                PressHub_AI_Settings_Storage::get_research_round_max_searches(),
                PressHub_AI_Settings_Storage::get_research_round_max_loops(),
                PressHub_AI_Settings_Storage::get_research_orchestrator_result_retention_days()
            ),
            sprintf(
                /* translators: 1: web source chars, 2: internal source chars, 3: memory source chars, 4: dossier cap, 5: press cap, 6: documents cap, 7: social cap, 8: trending cap, 9: memory cap, 10: archive cap, 11: ledger cap */
                __( 'Evidence pack technical context cuts: web source text is clipped to %1$d characters, internal source text to %2$d and memory source text to %3$d; these clips are recorded cuts. Per-kind cap numbers (dossier %4$d, press %5$d, documents %6$d, social %7$d, trending %8$d, memory %9$d, archive %10$d, recent-ledger %11$d) are editorial guidance passed to the Orchestrator and no longer drop items. Dossier quotes are re-checked word-for-word; a quote not found is dropped and counted.', 'presshub-ai-editor' ),
                PressHub_AI_Research_Evidence::WEB_SOURCE_CHARS,
                PressHub_AI_Research_Evidence::INTERNAL_SOURCE_CHARS,
                PressHub_AI_Research_Evidence::MEMORY_SOURCE_CHARS,
                PressHub_AI_Research_Evidence::DOSSIER_MAX,
                PressHub_AI_Research_Evidence::PRESS_MAX,
                PressHub_AI_Research_Evidence::DOCUMENTS_MAX,
                PressHub_AI_Research_Evidence::SOCIAL_MAX,
                PressHub_AI_Research_Evidence::TRENDING_MAX,
                PressHub_AI_Research_Evidence::MEMORY_MAX,
                PressHub_AI_Research_Evidence::ARCHIVE_MAX,
                PressHub_AI_Research_Evidence::LEDGER_MAX
            ),
            sprintf(
                /* translators: 1: max memories, 2: memory chars, 3: document chars */
                __( 'Long-term memory: a research recall keeps at most %1$d memories of %2$d characters each (the day cache keeps 5); a published research article is retained as one document of up to %3$d characters. Prompts read only cached recall and never wait on Hindsight; with memory off or nothing cached, every prompt reads exactly what it read before. Drafts, previews, held and unpublished articles are never retained.', 'presshub-ai-editor' ),
                class_exists( 'PressHub_AI_Memory_Bridge' ) ? PressHub_AI_Memory_Bridge::RESEARCH_MAX_MEMORIES : 6,
                class_exists( 'PressHub_AI_Memory_Bridge' ) ? PressHub_AI_Memory_Bridge::MEMORY_CHARS : 600,
                class_exists( 'PressHub_AI_Memory_Bridge' ) ? PressHub_AI_Memory_Bridge::DOCUMENT_CHARS : 8000
            ),
            sprintf(
                /* translators: 1: approval wait hours, 2: revision loops per round, 3: searches per round, 4: spacing minutes, 5: human questions, 6: question wait minutes */
                __( 'Approval and publishing: approval wait is %1$d hours, at most %2$d revision loops per approval round (hard loop cap), approval-round search guidance is %3$d (not a hard refusal; cost/turn caps apply), and approved articles are spaced by %4$d minutes (0 publishes immediately). Human-question guidance is about %5$d per article with a %6$d-minute answer wait; one pending question at a time remains workflow safety. Approvals never backdate a slot and never skip a gate, a valid approver or a current token; timeouts leave the post Pending.', 'presshub-ai-editor' ),
                PressHub_AI_Settings_Storage::get_journalist_approval_wait_hours(),
                PressHub_AI_Settings_Storage::get_research_round_max_loops(),
                PressHub_AI_Settings_Storage::get_research_round_max_searches(),
                PressHub_AI_Settings_Storage::get_research_articles_stagger_min(),
                PressHub_AI_Settings_Storage::get_journalist_max_human_questions(),
                PressHub_AI_Settings_Storage::get_journalist_human_answer_wait_min()
            ),
            __( 'Prompt and input limits: the topic chooser and worker role prompts are the saved prompt versions; shared editorial guidance (agenda, people, policy fiches, fact checks, Corrections) follows the live budgets in the task table above. Every call records the model, provider, prompt version, inputs, cuts and response in the Generation records inspector. The retired old team and single-writer settings are deleted by the 2.143.0 settings clean-up release after a saved copy and report.', 'presshub-ai-editor' ),
            sprintf(
                /* translators: %d: characters */
                __( 'Editorial principles: the Research Orchestrator reads the saved Editorial principles document on every call, clipped to at most %d characters. The principles are guidance the Orchestrator weighs; they never override the hard code checks. When the text is longer than the budget, the cut is recorded under "Left out because of limits" and logged. Leave the field empty to use the built-in prompt asset.', 'presshub-ai-editor' ),
                PressHub_AI_Settings_Storage::get_research_principles_max_chars()
            ),
            sprintf(
                /* translators: %d: characters */
                __( 'Principles departure review: one bounded review call runs after the hard code checks and before the quality gate/approval hand-off, subject to the Orchestrator cost limits; it makes no call when a hard cost or turn limit is already reached. The article draft body sent for review is clipped to at most %d characters and the cut is recorded under "Left out because of limits" (Material) with its log line. The review returns at most 6 departures; malformed entries are dropped with a warning. Notes are stored on the version and shown to approvers; a failed review leaves a visible warning and never stops the article.', 'presshub-ai-editor' ),
                PressHub_AI_Settings_Storage::get_research_principles_review_chars()
            ),
            sprintf(
                /* translators: 1: max accepted lessons, 2: max lesson characters */
                __( 'Research lessons: the PressHub → Research lessons screen holds pending feedback from approver comments, corrected versions, conflicts and approved departures, plus lessons an editor writes directly. Only accepted lessons reach the Research Orchestrator (newest updated first, up to %1$d lessons and %2$d characters, whole lessons until the budget is reached); pending, dismissed and retired rows are never sent. Any accepted lesson left out by either limit is recorded as a cut and shown as "Not sent (over limit)". This is a separate structured editorial store (not a setting), audited without lesson text; the two budgets are the settings Accepted lessons sent to the Orchestrator and Lesson characters sent to the Orchestrator. Pending feedback older than 60 days or past 50 rows, and dismissed rows older than 30 days, are pruned with the count recorded. When long-term memory (Hindsight) is on, accepted lessons are also mirrored in the background as `lesson:<id>` documents in the `presshub` bank (accepted, edited and restored lessons replace the document; retiring queues deletion there); Hindsight is never read for the Orchestrator prompt, the accepted lesson list or any hard check, and with Hindsight off or the worker down no new job is queued or waited on.', 'presshub-ai-editor' ),
                PressHub_AI_Settings_Storage::get_research_lessons_max_count(),
                PressHub_AI_Settings_Storage::get_research_lessons_max_chars()
            ),
        ] );
        return self::section( 'research-limits', $html );
    }

    private static function section_agenda(): string {
        $html  = self::p( __( 'The agenda is one short page that you keep up to date: up to 12 running themes, each with a priority from 1 to 5, optional framing notes and an optional end date, plus standing guidance for the whole newsroom (up to 2,000 characters). The last 20 saved versions are kept, so you can see what changed.', 'presshub-ai-editor' ) );
        $html .= self::h3( __( 'How it is used', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            __( 'It is added to the instructions of every AI task that has an agenda number in the table above: the briefing, podcast, co-author, co-pilot, social copy, shorts, the QA gate\'s SEO check and the image prompt. It is not matched against the material: it goes to these tasks whether or not today\'s articles mention its themes. The SEO tags and meta description, and the QA gate\'s editorial and legal review, do not get it.', 'presshub-ai-editor' ),
            sprintf(
                /* translators: %d: characters */
                __( 'Themes are sent highest priority first. A theme past its end date is no longer sent. When a task has little room (social copy gets %d characters), the lowest-priority themes are dropped first and the standing guidance is shortened last.', 'presshub-ai-editor' ),
                PressHub_AI_Editorial_Agenda::budget_for( 'social_copy_facebook' )
            ),
            __( 'The AI is told to use the agenda for choosing, ordering and framing stories, and not to invent news about a theme that is not in the material.', 'presshub-ai-editor' ),
            __( 'After each weekly memory rollup, PressHub suggests new themes from the stories that are still open. A suggestion waits on the agenda page until you accept or dismiss it; it is never applied on its own.', 'presshub-ai-editor' ),
            __( 'It does not depend on the editorial memory switch: an agenda you saved is sent even when memory is off. To stop it, remove its themes and guidance, or set a task\'s agenda budget to 0.', 'presshub-ai-editor' ),
        ] );
        $html .= self::h3( __( 'What the AI receives (example)', 'presshub-ai-editor' ) );
        $html .= self::p( __( 'Built by the real agenda code from a sample agenda, for the daily briefing. The sample is not saved.', 'presshub-ai-editor' ) );
        $html .= self::pre( PressHub_AI_Editorial_Agenda::render( self::sample_agenda(), PressHub_AI_Editorial_Agenda::budget_for( 'briefing_curation' ) ) );
        $html .= self::h3( __( 'How it changes the output', 'presshub-ai-editor' ) );
        $html .= self::effect(
            __( 'Without the agenda, the briefing orders the day\'s stories by what the articles stress most. A short statement on the Cyprus talks may sit in the middle, worded like the press release.', 'presshub-ai-editor' ),
            __( 'With the sample agenda, the talks story moves up because its priority is 5, the text says at which stage the talks are, and statements are attributed («σύμφωνα με τον κυβερνητικό εκπρόσωπο»). Headlines stay descriptive because of the standing guidance. If there is no talks story in today\'s articles, nothing about the talks is added.', 'presshub-ai-editor' )
        );
        $html .= self::h3( __( 'User stories', 'presshub-ai-editor' ) );
        $html .= self::story(
            __( 'Election fortnight', 'presshub-ai-editor' ),
            __( 'As editor-in-chief, I want every briefing, podcast and social post during the campaign to give the parliamentary elections priority and treat all parties alike.', 'presshub-ai-editor' ),
            __( 'Add a theme "Βουλευτικές εκλογές" with priority 5, framing notes ("ίση μεταχείριση των κομμάτων· δημοσκοπήσεις πάντα με εταιρεία, δείγμα και ημερομηνία") and an end date the day after the vote. It reaches every editorial task at once and stops by itself when it expires.', 'presshub-ai-editor' )
        );
        $html .= self::story(
            __( 'House style for the whole newsroom', 'presshub-ai-editor' ),
            __( 'As editor, I want headlines without exclamation marks and amounts always with their source, in everything PressHub writes.', 'presshub-ai-editor' ),
            __( 'Put it in the standing guidance. Use the guidance for rules that apply to every story; keep rules about one subject in that subject\'s policy fiche.', 'presshub-ai-editor' )
        );
        $html .= self::story(
            __( 'Keeping a slow story alive', 'presshub-ai-editor' ),
            __( 'As editor, I want the housing scheme to be picked whenever there is any news about it this month, even a small item.', 'presshub-ai-editor' ),
            __( 'Add it as a theme with priority 4 and an end date. The curator gives it more weight when choosing stories. For how housing must be framed (which numbers, what to attribute), write a policy fiche as well.', 'presshub-ai-editor' )
        );
        $html .= self::story(
            __( 'Monday clean-up', 'presshub-ai-editor' ),
            __( 'As editor, I want the agenda to follow the stories that are actually running.', 'presshub-ai-editor' ),
            __( 'After the weekly rollup, open the agenda page, review the suggested themes (new open stories are added after yours, developing stories at priority 4), accept or dismiss, then remove themes that are over.', 'presshub-ai-editor' )
        );
        $html .= self::tips( [
            __( 'Keep it short. A long agenda is cut for the small tasks, and it is sent on every call, so it costs tokens every time.', 'presshub-ai-editor' ),
            __( 'Give themes an end date. A forgotten theme keeps pushing the same story up for weeks.', 'presshub-ai-editor' ),
            __( 'Write the notes in Greek, in short instructions, like the prompts.', 'presshub-ai-editor' ),
        ] );
        return self::section( 'agenda', $html );
    }

    private static function section_policies(): string {
        $html  = self::p( __( 'A policy fiche holds the newsroom\'s line on one policy file, such as the Cyprus problem, the pension reform or housing. It has two halves:', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            __( 'The core, which is yours and is never rewritten automatically: title, aliases (the words the news uses for the file), principles (the questions coverage must always ask), framing rules (wording that must be attributed, words to use or avoid) and confirmed facts with a link to their source.', 'presshub-ai-editor' ),
            __( 'The running record, which PressHub adds to after each published briefing: a dated timeline, a claims register (unchecked, contested, confirmed, false), the actors and open questions. PressHub may mark a claim contested; only you mark a claim confirmed or false. Changes PressHub would make to the core wait as suggestions for you to accept.', 'presshub-ai-editor' ),
        ] );
        $html .= self::h3( __( 'How it is used', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            __( 'A fiche is used only when it is published and its title or one of its aliases appears in the material of the task. Greek word endings are tolerated (συντάξεις also matches συντάξεων), but a single word shorter than 6 letters never matches on its own. Drafts are never sent.', 'presshub-ai-editor' ),
            sprintf(
                /* translators: %d: most claims sent to social copy and shorts */
                __( 'At most 3 fiches go into one task, the most mentioned first. Each task gets the parts it can use (see the table above): the briefing, co-author and co-pilot get everything; the podcast gets principles, framing and claims; the QA gate gets framing and claims and is asked to lower the score when the text breaks them; social copy and shorts get the framing plus up to %d claims marked unchecked, contested or false, which they must not state as fact.', 'presshub-ai-editor' ),
                PressHub_AI_Policy_Fiches::SOCIAL_MAX_CLAIMS
            ),
            __( 'When a fiche does not fit a task\'s budget, it is sent with fewer parts (open questions and facts go first), and left out if even principles and framing do not fit. The policy page warns you for each task a fiche is too long for, and every call that leaves a fiche out or shortens it says so in its generation record.', 'presshub-ai-editor' ),
            __( 'False and contested claims are sent before unchecked ones; confirmed claims are not sent as claims. The AI is told to attribute contested and unchecked claims, give the counter-point, and never repeat a false claim as true.', 'presshub-ai-editor' ),
            __( 'The Daily Briefing Hub lists the policy files in the day\'s article pool with their claims to watch, and the claims the last briefing repeated as fact.', 'presshub-ai-editor' ),
            __( 'A topic that keeps coming back without a fiche (in 3 editions) becomes a draft fiche for you to review. The "Draft fiches from the agenda and memory" button writes first drafts too. Both stay drafts until you publish them.', 'presshub-ai-editor' ),
        ] );
        $html .= self::h3( __( 'What the AI receives (example)', 'presshub-ai-editor' ) );
        $html .= self::p( __( 'Built by the real policy code from the worked example on the Policies page (pension reform; the parts in brackets are placeholders), first for the daily briefing, then for social copy. The example is not saved.', 'presshub-ai-editor' ) );
        $html .= self::pre( self::sample_policy_block( 'briefing_curation' ) );
        $social_room = self::policy_room( 'social_copy_facebook' );
        $social_full = self::sample_policy_block( 'social_copy_facebook' );
        if ( '' !== $social_full ) {
            $html .= self::p( sprintf(
                /* translators: 1: characters left for a fiche in social copy, 2: length of the example's framing */
                __( 'Social copy has room for about %1$d characters of fiche (the fixed instructions around the fiches are not counted), and the example\'s framing is %2$d characters, so it is sent in full:', 'presshub-ai-editor' ),
                $social_room,
                self::strlen_u( (string) PressHub_AI_Policy_Fiches::example_fiche()['framing'] )
            ) );
            $html .= self::pre( $social_full );
        } elseif ( '' !== ( $social_first = self::sample_policy_block( 'social_copy_facebook', true ) ) ) {
            $html .= self::p( sprintf(
                /* translators: 1: characters left for a fiche in social copy, 2: length of the example's framing */
                __( 'Social copy has room for about %1$d characters of fiche (the fixed instructions around the fiches are not counted). The example\'s framing is %2$d characters, so the full example would be left out of social copy. Below, the same fiche with only its first framing rule:', 'presshub-ai-editor' ),
                $social_room,
                self::strlen_u( (string) PressHub_AI_Policy_Fiches::example_fiche()['framing'] )
            ) );
            $html .= self::pre( $social_first );
        } else {
            $html .= self::p( sprintf(
                /* translators: %d: characters left for a fiche in social copy */
                __( 'Social copy has room for about %d characters of fiche, too little even for the example\'s first framing rule, so social copy would get no policy fiche:', 'presshub-ai-editor' ),
                $social_room
            ) );
            $html .= self::pre( '' );
        }
        $html .= self::h3( __( 'How it changes the output', 'presshub-ai-editor' ) );
        $html .= self::effect(
            __( 'Without the fiche, an article quoting the government that "Parliament is blocking the pension increase" can come out as «Η Βουλή μπλοκάρει την αύξηση των συντάξεων», in the newsroom\'s own voice, with "100 euro" and no limits.', 'presshub-ai-editor' ),
            __( 'With the fiche, the same material comes out as «Σύμφωνα με την κυβέρνηση, η Βουλή καθυστερεί την αύξηση· η αντιπολίτευση απαντά ότι δεν έχει κατατεθεί νομοσχέδιο», with «έως 100 ευρώ» and who it applies to. In the QA gate, a draft that states the claim as fact gets a lower score and the feedback names the claim.', 'presshub-ai-editor' )
        );
        $html .= self::h3( __( 'User stories', 'presshub-ai-editor' ) );
        $html .= self::story(
            __( 'A disputed claim keeps coming back', 'presshub-ai-editor' ),
            __( 'As editor, I want PressHub never to present the government\'s claim about the pension increase as fact, in any briefing, draft or post.', 'presshub-ai-editor' ),
            __( 'Record the claim in the pension fiche\'s claims register with who makes it and the counter-point, status contested. Every task whose material mentions pensions gets it; the Hub shows it when the claim is in the day\'s pool and when a briefing repeated it.', 'presshub-ai-editor' )
        );
        $html .= self::story(
            __( 'Sensitive wording on the Cyprus problem', 'presshub-ai-editor' ),
            __( 'As editor, I want the terms we use for the Cyprus problem to be the same in every text, whoever or whatever writes it.', 'presshub-ai-editor' ),
            sprintf(
                /* translators: %d: characters */
                __( 'Write the terms as framing rules, one per line, and add aliases the news uses (Κυπριακό, συνομιλίες, Cyprus talks). Framing is the one part that every task with policy fiches gets, even social copy, but keep it short: social copy has room for about %d characters of title and framing.', 'presshub-ai-editor' ),
                self::policy_room( 'social_copy_facebook' )
            )
        );
        $html .= self::story(
            __( 'Background numbers you have checked', 'presshub-ai-editor' ),
            __( 'As a journalist using the co-author, I want the draft to use the official figures for the housing scheme, not the ones in a press release.', 'presshub-ai-editor' ),
            __( 'Add the figures as confirmed facts with their source link. The co-author and the briefing may use them as background; anything not checked stays in the claims register with who said it.', 'presshub-ai-editor' )
        );
        $html .= self::tips( [
            sprintf(
                /* translators: %d: most claims sent to social copy and shorts */
                __( 'Put the most important rule first. When room is short a fiche falls back to its principles and framing; social copy and shorts get every fiche\'s framing first, then up to %d claims marked unchecked, contested or false while room remains.', 'presshub-ai-editor' ),
                PressHub_AI_Policy_Fiches::SOCIAL_MAX_CLAIMS
            ),
            __( 'Ask for attribution and the other side, not for a conclusion. A fiche that asks the AI to take a side makes everything PressHub writes less credible.', 'presshub-ai-editor' ),
            __( 'Keep today\'s news out of the core. A date or "yesterday" in the principles goes stale; it belongs in the timeline or the claims.', 'presshub-ai-editor' ),
            __( 'Lock a fiche when nothing should be added to it automatically.', 'presshub-ai-editor' ),
        ] );
        return self::section( 'policies', $html );
    }

    private static function section_agenda_vs_policies(): string {
        $html  = self::p( __( 'Both change how stories are told, but they reach the AI differently. The agenda is sent to every editorial task, always. A policy fiche is sent only when its subject is in the material, and then with much more detail.', 'presshub-ai-editor' ) );
        $html .= self::table(
            [ '', __( 'Editorial agenda', 'presshub-ai-editor' ), __( 'Policy fiche', 'presshub-ai-editor' ) ],
            [
                [ esc_html__( 'Answers', 'presshub-ai-editor' ), esc_html__( 'What matters this week, and in which order?', 'presshub-ai-editor' ), esc_html__( 'How do we tell this subject, every time it comes up?', 'presshub-ai-editor' ) ],
                [ esc_html__( 'Sent', 'presshub-ai-editor' ), esc_html__( 'To every editorial task, whether or not the subject is in the material.', 'presshub-ai-editor' ), esc_html__( 'Only when its title or an alias is in the material, at most 3 per task.', 'presshub-ai-editor' ) ],
                [ esc_html__( 'Changes', 'presshub-ai-editor' ), esc_html__( 'Selection, order and emphasis of stories; general style.', 'presshub-ai-editor' ), esc_html__( 'Wording, attribution, background facts, claims to check, questions to ask.', 'presshub-ai-editor' ) ],
                [ esc_html__( 'Lifetime', 'presshub-ai-editor' ), esc_html__( 'Days or weeks; themes expire.', 'presshub-ai-editor' ), esc_html__( 'Months; the core should still hold in a month.', 'presshub-ai-editor' ) ],
                [ esc_html__( 'Size', 'presshub-ai-editor' ), esc_html__( 'Short: one line and a note per theme.', 'presshub-ai-editor' ), esc_html__( 'Detailed: principles, rules, facts, claims, questions.', 'presshub-ai-editor' ) ],
                [ esc_html__( 'Updated by PressHub', 'presshub-ai-editor' ), esc_html__( 'Never; it only suggests themes after the weekly rollup.', 'presshub-ai-editor' ), esc_html__( 'The running record after each briefing; the core never, only suggestions.', 'presshub-ai-editor' ) ],
            ],
            true
        );
        $html .= self::h3( __( 'Rules of thumb', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            __( 'Use the agenda to say "cover this more, or first, now". Use a policy fiche to say "when you cover this, do it like this".', 'presshub-ai-editor' ),
            __( 'A rule that applies to every story (headline style, how to cite polls) goes in the agenda\'s standing guidance. A rule about one subject goes in that subject\'s fiche, so it does not take room in every other call.', 'presshub-ai-editor' ),
            __( 'A disputed claim, a figure or a source link always goes in a policy fiche. The agenda has no claims register and no facts.', 'presshub-ai-editor' ),
            __( 'For a big running story, use both: an agenda theme with priority 5 and an end date to push it up, and a policy fiche for the wording. Keep the agenda note to one line and let the fiche carry the detail.', 'presshub-ai-editor' ),
            sprintf(
                /* translators: 1: agenda characters for social copy, 2: characters of fiche text left in social copy */
                __( 'Social copy gets only a short agenda (%1$d characters) and only the framing of a fiche plus a few claims not to state as fact, with room for about %2$d characters. Rules that must reach social posts belong in the agenda\'s standing guidance or, kept short, in the fiche\'s framing. The SEO tags and meta description get neither.', 'presshub-ai-editor' ),
                PressHub_AI_Editorial_Agenda::budget_for( 'social_copy_facebook' ),
                self::policy_room( 'social_copy_facebook' )
            ),
        ] );
        return self::section( 'choose', $html );
    }

    private static function section_people(): string {
        $html  = self::p( __( 'A people fiche holds what PressHub knows about one person in the news: the name in Greek and English, other names they go by (aliases), role, party, a one-line bio and up to 10 dated positions they stated, with a link to the briefing where each appeared.', 'presshub-ai-editor' ) );
        $html .= self::h3( __( 'How fiches are built', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            __( 'About a minute after the memory digest of a published briefing is built, one AI call reads the briefing and lists the people in it with their role, party and the positions they stated (up to 15 people per briefing). PressHub merges them into the fiches by name, English name or alias.', 'presshub-ai-editor' ),
            __( 'A person needs a first name and a surname to get a fiche. Only the people in PressHub\'s own published briefings are collected, not every article on the site.', 'presshub-ai-editor' ),
            __( 'Your edits win: an edited fiche keeps its name, role, party and bio when new briefings come in (new positions are still added); a locked fiche is never changed automatically; an excluded fiche is never sent to the AI. You can merge two fiches of the same person.', 'presshub-ai-editor' ),
            __( 'PressHub keeps up to 250 fiches. When there are more, the least recently seen fiches that nobody edited or locked are dropped first.', 'presshub-ai-editor' ),
        ] );
        $html .= self::h3( __( 'How fiches are used', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            __( 'By default only the daily briefing and the podcast script get people fiches (see the table above).', 'presshub-ai-editor' ),
            __( 'Only the people named in that task\'s material are sent, the most mentioned first, at most 12. Greek case endings are tolerated (Χριστοδουλίδης also matches Χριστοδουλίδη).', 'presshub-ai-editor' ),
            __( 'Each person is sent with role, party, bio and their 3 most recent positions; when room runs out, just the name and role. The AI is told to use them for correct titles and to note when someone changes position, and that old positions are not today\'s news.', 'presshub-ai-editor' ),
        ] );
        $html .= self::h3( __( 'What the AI receives (example)', 'presshub-ai-editor' ) );
        $html .= self::p( __( 'Built by the real people code from a fictional person. The sample is not saved.', 'presshub-ai-editor' ) );
        $html .= self::pre( self::sample_people_block() );
        $html .= self::h3( __( 'How it changes the output', 'presshub-ai-editor' ) );
        $html .= self::effect(
            __( 'Without the fiche, an article that says only «η κ. Ιωάννου» leaves the AI to guess her role, or to copy an old title from another article.', 'presshub-ai-editor' ),
            __( 'With the fiche, the briefing writes «η υπουργός Εργασίας Μαρία Ιωάννου». If today she argues against something she supported last month, the AI can say she has changed position, with the earlier date, instead of presenting both as new.', 'presshub-ai-editor' )
        );
        $html .= self::h3( __( 'User stories', 'presshub-ai-editor' ) );
        $html .= self::story(
            __( 'Cabinet reshuffle', 'presshub-ai-editor' ),
            __( 'As editor, I want the new ministers to get their new titles from the first briefing after the reshuffle.', 'presshub-ai-editor' ),
            __( 'Open the People page, correct the role of each person who moved and save. The fiche is now marked edited, so later briefings that still use the old title in their source articles cannot change it back.', 'presshub-ai-editor' )
        );
        $html .= self::story(
            __( 'Tracking a change of position', 'presshub-ai-editor' ),
            __( 'As a podcast producer, I want the hosts to point out when a party leader says the opposite of what they said a few weeks ago.', 'presshub-ai-editor' ),
            __( 'Nothing to do: positions are added from each briefing with their date, and the podcast gets the 3 latest. Check the fiche if the AI mixed up two topics, and fix the position text.', 'presshub-ai-editor' )
        );
        $html .= self::story(
            __( 'Two people, one name', 'presshub-ai-editor' ),
            __( 'As editor, I want the AI not to give a footballer the positions of a politician with the same surname.', 'presshub-ai-editor' ),
            __( 'Edit the fiche to keep the full name and remove the short alias that matches both. If the fiche is wrong beyond repair or is about a private person, exclude it so it is never sent.', 'presshub-ai-editor' )
        );
        $html .= self::tips( [
            __( 'Add the English spelling and common short forms as aliases, so the fiche matches English-language sources too.', 'presshub-ai-editor' ),
            __( 'Lock the fiches of the people you curate by hand (the President, party leaders) once they are right.', 'presshub-ai-editor' ),
        ] );
        return self::section( 'people', $html );
    }

    private static function section_memory(): string {
        $daily  = PressHub_AI_Settings_Storage::get_memory_daily_days();
        $bg     = PressHub_AI_Settings_Storage::get_memory_background_days();
        $html   = self::p( __( 'Editorial memory is what PressHub remembers of its own coverage. It lets the briefing and the podcast continue a running story ("following yesterday\'s announcement…") instead of introducing it from scratch every morning.', 'presshub-ai-editor' ) );
        $html  .= self::h3( __( 'How memory is built', 'presshub-ai-editor' ) );
        $html  .= self::ul( [
            __( 'About 30 seconds after a briefing text post is created or updated, one AI call turns it into a daily digest: the day\'s stories, each with a stable key, a title, a one- or two-sentence development and a status (new, developing or resolved). It sees the last 7 days\' story keys, so a running story keeps its key.', 'presshub-ai-editor' ),
            __( 'When a podcast script is saved, its opening and closing lines are stored in that day\'s digest, without another AI call.', 'presshub-ai-editor' ),
            __( 'Once a week, each completed week with digests gets a weekly rollup: a short narrative of the week and its stories (new, developing and resolved), built from that week\'s digests and the previous week\'s narrative, for continuity. Agenda suggestions use only its stories that are not resolved.', 'presshub-ai-editor' ),
            __( 'If the AI returns something invalid twice, the digest is marked failed and the Hub shows a notice with a retry button. Nothing half-built is stored.', 'presshub-ai-editor' ),
        ] );
        $html  .= self::h3( __( 'How memory is used', 'presshub-ai-editor' ) );
        $html  .= self::ul( [
            __( 'Only the daily briefing and the podcast script get memory.', 'presshub-ai-editor' ),
            /* translators: %d: days */
            sprintf( __( 'Recent: the daily digests of the last %d days, newest first.', 'presshub-ai-editor' ), $daily ),
            /* translators: %d: days */
            sprintf( __( 'Background: weekly rollups (and daily digests where a week has no rollup) back to %d days.', 'presshub-ai-editor' ), $bg ),
            __( 'The noon edition also gets the same day\'s morning digest, so it adds to the morning instead of repeating it.', 'presshub-ai-editor' ),
            __( 'The podcast also gets recent opening and closing lines, so the hosts do not open the same way every day.', 'presshub-ai-editor' ),
            __( 'When the memory is longer than its budget, PressHub drops the oldest background first, then the oldest recent days, then resolved stories before developing ones. It also shrinks memory when the articles alone come close to the model\'s limit.', 'presshub-ai-editor' ),
            __( 'The AI is told to continue stories rather than repeat them, refer to earlier coverage naturally, never invent connections, and never mention "our memory".', 'presshub-ai-editor' ),
            __( 'Excluded, failed and pending entries are never used, nor stories you switched off. Memory also starts the people and policy updates: they run after a digest is built.', 'presshub-ai-editor' ),
        ] );
        $html  .= self::h3( __( 'Editing memory', 'presshub-ai-editor' ) );
        $html  .= self::p( __( 'PressHub → Memory lists the digests and rollups. You can correct a story, switch a story off, add or delete one, exclude a whole day, regenerate a digest from its briefing, or reset an edited entry to what the AI produced. Edited entries keep your version when they are regenerated. Editing a day marks its weekly rollup stale; a stale rollup is still used until you rebuild it. The page also shows a preview of the exact memory text the next morning briefing would get.', 'presshub-ai-editor' ) );
        $html  .= self::h3( __( 'How it changes the output', 'presshub-ai-editor' ) );
        $html  .= self::effect(
            __( 'Without memory, the third day of a strike is written like the first: «Οι εκπαιδευτικοί ανακοίνωσαν απεργία…», with all the background again.', 'presshub-ai-editor' ),
            __( 'With memory, the briefing writes «Συνεχίζεται για τρίτη μέρα η απεργία των εκπαιδευτικών· σήμερα…» and spends its words on what is new. When the strike ends, the digest marks the story resolved and it fades out of later briefings.', 'presshub-ai-editor' )
        );
        $html  .= self::h3( __( 'User stories', 'presshub-ai-editor' ) );
        $html  .= self::story(
            __( 'A wrong fact in yesterday\'s briefing', 'presshub-ai-editor' ),
            __( 'As editor, I corrected a figure in yesterday\'s briefing and I do not want the wrong figure to come back today.', 'presshub-ai-editor' ),
            __( 'Updating the briefing post rebuilds its digest. To be sure, open the day in Memory, check the story and correct it by hand; your edit is kept even if the digest is regenerated.', 'presshub-ai-editor' )
        );
        $html  .= self::story(
            __( 'A day that should be forgotten', 'presshub-ai-editor' ),
            __( 'As editor, I want a briefing we unpublished to leave no trace in the next ones.', 'presshub-ai-editor' ),
            __( 'Exclude that day\'s digest in Memory (or delete the post, which removes its digest). Rebuild the weekly rollup it belongs to when it shows as stale.', 'presshub-ai-editor' )
        );
        $html  .= self::story(
            __( 'The podcast sounds the same every day', 'presshub-ai-editor' ),
            __( 'As podcast producer, I want different openings.', 'presshub-ai-editor' ),
            __( 'Keep memory on: the podcast gets the recent opening and closing lines and is told not to repeat them. If they still repeat, raise the podcast memory budget in Settings → Editorial knowledge.', 'presshub-ai-editor' )
        );
        return self::section( 'memory', $html );
    }

    private static function section_limitations(): string {
        $html  = self::h3( __( 'All four features', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            __( 'They are instructions, not guarantees. The AI usually follows them, but it can still miss a rule or misread a fiche. The QA gate and a human read before publishing remain necessary.', 'presshub-ai-editor' ),
            __( 'They add text to every call that gets them, which costs tokens and time. The budgets keep this bounded; Usage & logs shows the cost.', 'presshub-ai-editor' ),
            __( 'Each task has a character limit per kind of knowledge (Settings → Editorial knowledge → Advanced). The limit counts the themes and fiches themselves, not the fixed instructions around them. Whatever does not fit is left out or shortened, and that is never silent: the call\'s generation record lists every theme, person and fiche left out under "Left out because of limits", with how much room it needed, and the log notes it too. The same goes for the material itself: when an article, a podcast script or a fetched page is cut to fit a task, or only the first source URLs are fetched, the record lists it under Material. Settings → Editorial knowledge shows, next to the policy fiche limits, which published fiches fit each task.', 'presshub-ai-editor' ),
            __( 'They are only as good as what is in them. An outdated role, an expired theme without an end date or an unchecked "fact" is passed on as confidently as a correct one.', 'presshub-ai-editor' ),
            __( 'They do not reach the AI calls that only extract or classify (see the table), nor image and speech generation.', 'presshub-ai-editor' ),
        ] );
        $html .= self::h3( __( 'Editorial agenda', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            __( 'It cannot be aimed at one task: what you write reaches every editorial task. Use the per-task budgets in Settings to turn it off for one task.', 'presshub-ai-editor' ),
            __( 'Up to 12 themes; titles up to 160 characters, notes up to 600, guidance up to 2,000. Small tasks get only the top themes.', 'presshub-ai-editor' ),
            __( 'It does not create news: a theme with no story in the material changes nothing in the text.', 'presshub-ai-editor' ),
        ] );
        $html .= self::h3( __( 'Policy fiches', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            __( 'Matching is by words, not meaning. If the material says "the 13th pension" and none of your aliases does, the pension fiche is not used. A broad alias can also bring a fiche into stories where it does not belong.', 'presshub-ai-editor' ),
            __( 'One word under 6 letters never matches on its own, so acronyms need a longer phrase.', 'presshub-ai-editor' ),
            sprintf(
                /* translators: %d: most claims sent to social copy and shorts */
                __( 'At most 3 fiches per task; with several busy files, the less mentioned ones are left out. The podcast never gets facts or open questions, and social copy and shorts get only the framing and up to %d unconfirmed claims. A fiche too long for its task is sent with fewer parts (down to principles and framing); in social copy its claims go first, and a fiche whose framing does not fit is left out.', 'presshub-ai-editor' ),
                PressHub_AI_Policy_Fiches::SOCIAL_MAX_CLAIMS
            ),
            sprintf(
                /* translators: 1: characters for social copy, 2: characters for shorts */
                __( 'The small tasks have little room: %1$d characters for the fiches in social copy and %2$d in the TikTok short plan, all fiches together (the fixed instructions around them are not counted). Every fiche\'s title and framing go in first, then its claims while room remains. A fiche whose title and framing do not fit is not sent there at all; the Policies page warns you, and the call\'s generation record lists it under "Left out because of limits".', 'presshub-ai-editor' ),
                self::policy_room( 'social_copy_facebook' ),
                self::policy_room( 'social_tiktok_shorts' )
            ),
            __( 'The running record is filled by an AI reading PressHub\'s own briefings, so it can misread a claim or miss one. It only learns from briefings, not from co-authored articles or social posts.', 'presshub-ai-editor' ),
            __( 'They need editorial memory on, as well as their own switch.', 'presshub-ai-editor' ),
        ] );
        $html .= self::h3( __( 'People fiches', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            __( 'Only the briefing and the podcast get them by default; the co-author, co-pilot, QA gate and social copy do not.', 'presshub-ai-editor' ),
            __( 'They are matched against the material only. A person referred to by title alone ("ο υπουργός") or by a nickname you have not added is not found.', 'presshub-ai-editor' ),
            __( 'The extraction can give a person the wrong role, split one person into two fiches or merge namesakes. Review new fiches now and then, merge duplicates and lock the important ones.', 'presshub-ai-editor' ),
            __( 'At most 12 people per task and 3 positions per person; 250 fiches in all. Single short names are not matched.', 'presshub-ai-editor' ),
            __( 'They need editorial memory on, as well as their own switch.', 'presshub-ai-editor' ),
        ] );
        $html .= self::h3( __( 'Editorial memory', 'presshub-ai-editor' ) );
        $html .= self::ul( [
            __( 'It remembers PressHub\'s own briefings only, not the rest of the site, other outlets or the social posts.', 'presshub-ai-editor' ),
            __( 'Digests and the people and policy updates run on WordPress scheduled events. On a quiet site they wait for the next visit unless a real server cron runs.', 'presshub-ai-editor' ),
            __( 'A digest is an AI summary and can be wrong or miss a story. A mistake there is carried into later briefings until you correct it in Memory.', 'presshub-ai-editor' ),
            __( 'Weekly rollups are built for completed weeks only, and a stale rollup is never rebuilt on its own.', 'presshub-ai-editor' ),
            /* translators: %d: days */
            sprintf( __( 'Entries older than %d days are deleted.', 'presshub-ai-editor' ), PressHub_AI_Settings_Storage::get_memory_retention_days() ),
        ] );
        return self::section( 'limits', $html );
    }

    private static function section_where(): string {
        $settings = PressHub_Settings_Sections::url( 'editorial-knowledge' );
        $rows     = [
            [ esc_html__( 'Write the agenda, accept suggestions', 'presshub-ai-editor' ), self::link( PressHub_AI_Fiches_Admin::agenda_url(), __( 'PressHub → Editorial agenda', 'presshub-ai-editor' ) ) ],
            [ esc_html__( 'Write, publish and lock policy fiches; review claims and suggestions', 'presshub-ai-editor' ), self::link( PressHub_AI_Policy_Fiches::page_url(), __( 'PressHub → Policies', 'presshub-ai-editor' ) ) ],
            [ esc_html__( 'Correct, lock, exclude and merge people fiches', 'presshub-ai-editor' ), self::link( PressHub_AI_Fiches_Admin::people_url(), __( 'PressHub → People', 'presshub-ai-editor' ) ) ],
            [ esc_html__( 'Review and correct memory; preview what the next briefing gets', 'presshub-ai-editor' ), self::link( PressHub_Admin_Menu::url( 'presshub-ai-memory' ), __( 'PressHub → Memory', 'presshub-ai-editor' ) ) ],
            [ esc_html__( 'Switches, memory windows and per-task budgets', 'presshub-ai-editor' ), self::link( $settings, __( 'Settings → Editorial knowledge', 'presshub-ai-editor' ) ) ],
            [ esc_html__( 'See exactly what one AI call received', 'presshub-ai-editor' ), self::link( PressHub_Admin_Menu::url( 'presshub-ai-generation-records' ), __( 'PressHub → Generation records', 'presshub-ai-editor' ) ) ],
            [ esc_html__( 'Run or retry research articles, answer team questions or open approvals', 'presshub-ai-editor' ), self::link( PressHub_Admin_Menu::url( 'presshub-ai-research-articles' ), __( 'PressHub → Research articles', 'presshub-ai-editor' ) ) ],
            [ esc_html__( 'Research switches, limits, approval settings and prompts', 'presshub-ai-editor' ), self::link( PressHub_Settings_Sections::url( 'daily-briefing' ), __( 'Settings → Daily Briefing → Research articles', 'presshub-ai-editor' ) ) ],
        ];
        $html  = self::table( [ __( 'To…', 'presshub-ai-editor' ), __( 'Go to', 'presshub-ai-editor' ) ], $rows, true );
        $html .= self::p( __( 'Every briefing, podcast and other AI call has a generation record. Its "Editorial knowledge sent" section lists the agenda version, the people and the policy fiches (with their versions) that went into that call, and the system prompt shows them exactly as sent. When an output surprises you, start there: it tells you whether the AI ignored a fiche or never received it.', 'presshub-ai-editor' ) );
        return self::section( 'where', $html );
    }

    private static function section_export(): string {
        $limits = PressHub_Settings_Sections::url( 'site-system' ) . '#logging-retention';
        $html   = self::p( __( 'PressHub → Usage & logs has an Export logs & diagnostics card. Choose a From and To date and time (site timezone, minute precision, default the last 24 hours), an optional Post ID to narrow one article, and an optional Research date to pull a whole day’s research run (its run state, ledger, topics, posts, final article text, history, generation records, QA reviews and trace-matched logs). Tick which parts to include and press Export logs & diagnostics; one JSON file is streamed directly to your browser.', 'presshub-ai-editor' ) );
        $html  .= self::p( __( 'Logs: application log (active and rotated files), AI call log with metadata, audit log, generation records of every AI call kind with exact prompts and replies, and QA publish-gate reviews. Information: prompt templates and their version history, settings snapshot without keys, environment and setup, PressHub cron jobs, pipeline state (today and yesterday research runs without evidence blobs, with top-level post_id/topic_key pointing at the first non-terminal topic, active locks with expiry/TTL and masked owner, active save-failure circuit breakers and next PressHub cron times), social queue and worker state, optional WordPress debug.log (off by default), and selected post details including final saved article text and allowlisted PressHub meta/history.', 'presshub-ai-editor' ) );
        $html  .= self::p( __( 'Repeated rows: when the collapse switch in Settings → Site & system → Logging & retention is on (default), identical repeated application-log, debug.log and audit-log rows are collapsed into one row with repeat_count, first_timestamp_utc and last_timestamp_utc; app-log repeats collapse only within the same trace (trace_id and its [tr_…] tag stay part of the identity), and token-log rows are never collapsed.', 'presshub-ai-editor' ) );
        $html  .= self::p( sprintf( /* translators: %d: sample cap. */ __( 'Normalized fields: timestamp-less application-log and debug.log lines (including blank lines inside an entry) stay attached to their parent entry in continuation_lines (leading application-log lines with no parent go to the masked unparsed_samples, capped at %d with the full count in the notes and a note that they are not limited to the time window; leading debug.log lines and debug.log lines with a malformed or impossible timestamp are recorded as an unparsed_lines cut; all are left out with a count note when a post or research filter is active because they have no parseable timestamp); every row with a datetime created_at carries timestamp_utc in ISO-8601 UTC; token_log rows add the populated action, journalist_history rows add status and a concise summary, and qa_reviews rows add trigger plus editorial, legal and SEO verdict blocks (from the stored columns or the review details, leaving the stored flat columns intact).', 'presshub-ai-editor' ), PressHub_AI_Diagnostics_Export::UNPARSED_SAMPLE_LIMIT ) );
        $html  .= self::p( __( 'Never exported: API keys, passwords, tokens, WordPress salts, provider records/headers, worker secrets/cookies/session files, approval tokens/reply codes/hashes, raw inbox emails, wholesale WordPress tables, other plugins’ files/logs, arbitrary paths, post passwords, or other posts’ content. Every part is allowlisted, stripped of secret-like keys and masked with the existing Secret Masker. The download is recorded in the audit log as logs_exported (or logs_export_refused with a reason code).', 'presshub-ai-editor' ) );
        $html  .= self::p( __( 'Limits: the maximum time span (default 31 days, 1–366) and maximum download size (default 25 MB, 1–200) live in Settings → Site & system → Logging & retention. A wider span is refused on screen; if the file reaches the size limit it stops at a whole line/record, marks itself partial and lists every cut in the file. A part that cannot be read is marked unreadable in the file and shown on screen before download; nothing is silently left out.', 'presshub-ai-editor' ) );
        $html  .= self::p( __( 'WordPress debug.log only records errors (for example a publishing failure) when WP_DEBUG and WP_DEBUG_LOG are enabled in wp-config.php; the export shows its status as disabled_by_site or empty when that is the case. The export never changes wp-config.php.', 'presshub-ai-editor' ) );
        $html  .= self::p( __( 'On-demand export pull: the worker server can request the same export over the read-only HTTPS endpoints POST /wp-json/presshub-social/v1/worker/export and POST /wp-json/presshub-social/v1/worker/export/preflight, using a dedicated export pull token (not the worker posting secret). Generate or rotate that token in Settings → Connections → Automation worker; it is stored only as a fingerprint and shown once. Pull requests are counted against the export pull rate limit in Settings → Site & system → Logging & retention (default 20 requests per hour, 1–240), refused on plain HTTP outside local development, and only one export runs at a time. A WordPress login cookie alone does not allow a pull.', 'presshub-ai-editor' ) );
        $html  .= self::p( __( 'Both the card and the pull API share one pipeline and the same presets, parts, filters and masking, so the same settings give the same output. Presets: Minimal (application, token and audit logs, human questions and research costs), Standard (adds generation records metadata, QA reviews, post details, settings, environment, pipeline state, stored Research Orchestrator tool results, approval rounds, comment reports and journalist history) and Full (everything, with prompt and response text). The card also has controls for prompt/response content, post IDs, posts in range and public post types, extra meta keys (maximum 50) and a lower size cap. The six research parts cover Research Orchestrator stored tool results, approval rounds with approval email/answer rows, approval round comment reports, journalist team history, human questions/answers and research costs; approval-link tokens, reply-code hashes and raw reply codes are always masked or removed, and password-protected posts omit their draft content from journalist history and tool payloads.', 'presshub-ai-editor' ) );
        $html  .= self::p( self::link( $limits, __( 'Change export limits in Settings → Site & system → Logging & retention', 'presshub-ai-editor' ) ) );
        return self::section( 'export', $html );
    }

    // ------------------------------------------------------------------
    // Social posts matrix (2.84.0)
    // ------------------------------------------------------------------

    private static function section_social(): string {
        $e    = 'esc_html';
        $html = self::p( __( 'Every published post goes to each active platform as one format. The format depends on the kind of post and on the settings below. Every post then passes the social post gate before anything is made for it. A video or slides never replace the Facebook link post, or a podcast\'s post on X; they come on top of it. Only an article\'s X post can carry its short instead of its image (X Video Posts).', 'presshub-ai-editor' ) );

        $html .= self::h3( __( 'What each kind of post becomes', 'presshub-ai-editor' ) );
        $html .= self::p( __( 'Read a cell left to right: the first part whose condition holds is what the post gets. "Shorts on" means that platform\'s Shorts switch is on and its engine can post video.', 'presshub-ai-editor' ), 'description' );
        $html .= self::table(
            [ __( 'Platform', 'presshub-ai-editor' ), __( 'Article (also trending roundups)', 'presshub-ai-editor' ), __( 'Written daily brief', 'presshub-ai-editor' ), __( 'Podcast', 'presshub-ai-editor' ) ],
            [
                [ $e( 'X' ), $e( __( 'Post with link. With X Video Posts and Article Shorts on, it carries the article short instead of its image (the image post if the short cannot be made).', 'presshub-ai-editor' ) ), $e( __( 'Post with link', 'presshub-ai-editor' ) ), $e( __( 'Post with link. Plus the daily brief video if X Video Posts are on and the format is daily brief (not posted when longer than 2 minutes 20 seconds).', 'presshub-ai-editor' ) ) ],
                [ $e( 'Facebook' ), $e( __( 'Link post. Plus 1 Reel if Facebook Reels and Article Shorts are on.', 'presshub-ai-editor' ) ), $e( __( 'Link post only.', 'presshub-ai-editor' ) ), $e( __( 'Link post. Plus Reels if Facebook Reels are on: the daily brief video (browser engine only; the API takes Reels up to 90 seconds) or one Reel per story.', 'presshub-ai-editor' ) ) ],
                [ $e( 'Instagram' ), $e( __( '1 Reel if Instagram Reels and Article Shorts are on; otherwise the classic image card.', 'presshub-ai-editor' ) ), $e( __( 'Nothing.', 'presshub-ai-editor' ) ), $e( __( 'Reels if Instagram Reels are on: the daily brief video or one per story; otherwise the classic image card.', 'presshub-ai-editor' ) ) ],
                [ $e( 'TikTok' ), $e( __( '1 short if TikTok Shorts and Article Shorts are on; otherwise photo slides if Photo Slides and Article Shorts are on; otherwise the classic video card.', 'presshub-ai-editor' ) ), $e( __( 'Nothing.', 'presshub-ai-editor' ) ), $e( __( 'If TikTok Shorts are on: the daily brief video, plus the full podcast (TikTok Full Podcast) and TikTok Story Posts (each a short or photo slides), or one short per story. Otherwise photo slides (one-short-per-story format only, Photo Slides on). Otherwise the classic post with the full podcast.', 'presshub-ai-editor' ) ) ],
                [ $e( 'YouTube' ), $e( __( '1 YouTube Short if YouTube Shorts and Article Shorts are on; otherwise nothing.', 'presshub-ai-editor' ) ), $e( __( 'Nothing.', 'presshub-ai-editor' ) ), $e( __( 'The full episode (and its English and Turkish versions) if Podcast Episodes are on. Plus the daily brief video and the TikTok Story Posts (always as videos), or one short per story, if YouTube Shorts are on.', 'presshub-ai-editor' ) ) ],
            ],
            true
        );
        $html .= self::ul( [
            __( 'Podcast Shorts Format decides between one daily brief video of about two minutes and one short per story (Shorts per Podcast of them).', 'presshub-ai-editor' ),
            __( 'With the daily brief, TikTok gets the full podcast, the brief and TikTok Story Posts (instant news of one story each, a short or photo slides). YouTube Shorts get the brief and the same story posts, always as videos. Outside the story posts, slides only go out where TikTok gets no video of the post.', 'presshub-ai-editor' ),
            __( 'The written daily brief gets no video: its podcast, published after it, tells the same stories in video.', 'presshub-ai-editor' ),
            __( 'Shorts, Reels, the daily brief video and photo slides need Pull Mode and the automation engine (Facebook Reels can also use the API engine with the Meta Page ID and token). When the engine cannot post video, the post falls back to its classic post and the log says why.', 'presshub-ai-editor' ),
        ] );

        $html .= self::h3( __( 'Research articles and the story ledger', 'presshub-ai-editor' ) );
        $html .= self::p( __( 'Research articles are ordinary published posts that also carry their research metadata. Before first publish, PressHub pre-fills their story tag with the research story key "research-" plus the story key, the title and the concrete new development (only when the topic has one), with no separate AI tagging call. The story ledger compares research keys with research keys: a briefing key and a research key for the same story are allowed together, the same research key without a concrete new development is a repeat inside Story Window, and one with a concrete development is allowed. Everything else for them follows the Article column above, and only actually published research articles are queued for social posts.', 'presshub-ai-editor' ) );
        $html .= self::h3( __( 'On this site now', 'presshub-ai-editor' ) );
        $on    = static function ( bool $v ): string {
            return $v ? esc_html__( 'On', 'presshub-ai-editor' ) : esc_html__( 'Off', 'presshub-ai-editor' );
        };
        $s     = 'PressHub_Social_Settings_Storage';
        $html .= self::table(
            [ __( 'Setting', 'presshub-ai-editor' ), __( 'Now', 'presshub-ai-editor' ) ],
            [
                [ $e( __( 'Active platforms', 'presshub-ai-editor' ) ), $e( implode( ', ', $s::get_enabled_platforms() ) ) ],
                [ $e( __( 'Worker mode', 'presshub-ai-editor' ) ), $e( $s::get_worker_mode() ) ],
                [ $e( __( 'TikTok Shorts', 'presshub-ai-editor' ) ), $on( $s::get_tiktok_shorts_enabled() ) ],
                [ $e( __( 'Instagram Reels (Shorts)', 'presshub-ai-editor' ) ), $on( $s::get_instagram_shorts_enabled() ) ],
                [ $e( __( 'Facebook Reels (Shorts)', 'presshub-ai-editor' ) ), $on( $s::get_facebook_shorts_enabled() ) ],
                [ $e( __( 'X Video Posts', 'presshub-ai-editor' ) ), $on( $s::get_twitter_shorts_enabled() ) ],
                [ $e( __( 'YouTube Shorts', 'presshub-ai-editor' ) ), $on( $s::get_youtube_shorts_enabled() ) ],
                [ $e( __( 'YouTube Podcast Episodes', 'presshub-ai-editor' ) ), $on( $s::get_youtube_podcast_enabled() ) ],
                [ $e( __( 'Article Shorts', 'presshub-ai-editor' ) ), $on( $s::get_tiktok_article_shorts_enabled() ) ],
                [ $e( __( 'TikTok Photo Slides', 'presshub-ai-editor' ) ), $on( $s::get_tiktok_slides_enabled() ) ],
                [ $e( __( 'Shorts in Other Languages', 'presshub-ai-editor' ) ), $s::get_shorts_languages() ? esc_html( strtoupper( implode( ', ', $s::get_shorts_languages() ) ) ) : esc_html__( 'None', 'presshub-ai-editor' ) ],
                [ $e( __( 'Platforms for Other Languages', 'presshub-ai-editor' ) ), $s::get_shorts_language_platforms() ? esc_html( implode( ', ', array_map( static fn( string $p ): string => 'twitter' === $p ? 'X' : ( 'youtube' === $p ? 'YouTube' : ( 'tiktok' === $p ? 'TikTok' : ucfirst( $p ) ) ), $s::get_shorts_language_platforms() ) ) ) : esc_html__( 'None', 'presshub-ai-editor' ) ],
                [ $e( __( 'TikTok Full Podcast', 'presshub-ai-editor' ) ), $on( $s::get_tiktok_full_podcast_enabled() ) ],
                [ $e( __( 'TikTok Story Posts', 'presshub-ai-editor' ) ), esc_html( (string) $s::get_tiktok_story_posts() ) ],
                [ $e( __( 'Podcast Shorts Format', 'presshub-ai-editor' ) ), $s::get_tiktok_brief_enabled() ? esc_html__( 'Daily brief video', 'presshub-ai-editor' ) : esc_html( sprintf( /* translators: %d: shorts per podcast */ __( 'One short per story (%d per podcast)', 'presshub-ai-editor' ), $s::get_tiktok_shorts_count() ) ) ],
                [ $e( __( 'Story Window', 'presshub-ai-editor' ) ), $s::get_story_repeat_hours() > 0 ? esc_html( sprintf( /* translators: %d: hours */ __( '%d hours', 'presshub-ai-editor' ), $s::get_story_repeat_hours() ) ) : esc_html__( 'Off', 'presshub-ai-editor' ) ],
                [ $e( __( 'Most Posts per Story per Platform', 'presshub-ai-editor' ) ), $e( (string) $s::get_story_max_posts() ) ],
            ],
            true
        );

        $html .= self::h3( __( 'The social post gate', 'presshub-ai-editor' ) );
        $html .= self::p( __( 'Every post on every platform passes the same gate, at three points, each before money or AI calls are spent on the next step. A post it stops stays in the Social Queue as cancelled, with "Not posted:" and the reason. Re-post in the Social Queue skips the gate; Retry and Dispatch now check it again.', 'presshub-ai-editor' ) );
        $html .= self::ol( [
            __( 'When the post is queued: before any AI copy, caption, image or shorts plan. An article is first tagged with its story (one small AI call with the Social copy model, made only when something was posted inside Story Window).', 'presshub-ai-editor' ),
            __( 'When shorts are planned: a podcast whose stories may not go out again gets no plan call. Otherwise the plan sees what was posted, and a story that repeats on every planned platform is left out before any voice, images or render.', 'presshub-ai-editor' ),
            __( 'When the post goes out: the worker claim and API sending check again, with no AI call, against what was posted since.', 'presshub-ai-editor' ),
        ] );
        $html .= self::p( __( 'Its first check is the story ledger: inside Story Window, a story a platform already posted goes out there again only with a real new development, and then it leads with it. A story the editorial memory marks resolved is not retold, and no story goes out more than Most Posts per Story per Platform times on one platform in the window. A daily brief video is stopped only when fewer than two of its stories are left.', 'presshub-ai-editor' ) );
        $html .= self::p( __( 'Change these in Settings → Social publishing (Platforms: Social post gate; Shorts & Reels: the formats).', 'presshub-ai-editor' ) )
            . '<p>' . self::link( PressHub_Settings_Sections::url( 'social-publishing' ), __( 'Settings → Social publishing', 'presshub-ai-editor' ) ) . '</p>';
        return self::section( 'social', $html );
    }

    // ------------------------------------------------------------------
    // Sample data for the "what the AI receives" examples (never stored)
    // ------------------------------------------------------------------

    public static function sample_agenda(): array {
        return [
            'version'  => 4,
            'themes'   => [
                [ 'title' => 'Κυπριακό: συνομιλίες για επανέναρξη', 'priority' => 5, 'notes' => 'Ανέφερε πάντα σε ποιο στάδιο βρίσκονται οι επαφές. Οι δηλώσεις αποδίδονται σε όποιον τις κάνει.', 'expires' => '' ],
                [ 'title' => 'Στεγαστικό σχέδιο για νέα ζευγάρια', 'priority' => 3, 'notes' => 'Ποσά και κριτήρια μόνο από την επίσημη ανακοίνωση.', 'expires' => '' ],
            ],
            'guidance' => 'Τίτλοι περιγραφικοί, χωρίς θαυμαστικά. Ποσά πάντα με την πηγή τους.',
        ];
    }

    public static function sample_people_block(): string {
        $fiche = PressHub_AI_Stakeholders::normalize( [
            'name'      => 'Μαρία Ιωάννου',
            'name_en'   => 'Maria Ioannou',
            'role'      => 'Υπουργός Εργασίας',
            'party'     => '',
            'bio'       => 'Φανταστικό πρόσωπο για το παράδειγμα.',
            'positions' => [
                [ 'date' => '2026-10-02', 'topic' => 'συντάξεις', 'position' => 'Η αύξηση θα δοθεί από τον Ιανουάριο.' ],
                [ 'date' => '2026-11-10', 'topic' => 'συντάξεις', 'position' => 'Η αύξηση θα εξαρτηθεί από τον προϋπολογισμό.' ],
            ],
        ] );
        return PressHub_AI_Stakeholders::render( [ 'sample' => [ 'count' => 2, 'fiche' => $fiche ] ], PressHub_AI_Stakeholders::budget_for( 'briefing_curation' ) );
    }

    public static function sample_policy_block( string $action, bool $first_rule_only = false ): string {
        $data  = PressHub_AI_Policy_Fiches::example_fiche();
        if ( $first_rule_only ) {
            $data['framing'] = strtok( (string) $data['framing'], "\n" );
        }
        $fiche = PressHub_AI_Policy_Fiches::normalize( array_merge( PressHub_AI_Policy_Fiches::empty_fiche( 'Συνταξιοδοτική μεταρρύθμιση' ), $data, [
            'status'    => 'published',
            'facts'     => array_map( static function ( $x ) { return array_merge( [ 'url' => '' ], (array) $x ); }, (array) $data['facts'] ),
            'claims'    => array_map( static function ( $c ) { return array_merge( [ 'date' => '', 'url' => '', 'reason' => '' ], (array) $c ); }, (array) $data['claims'] ),
            'questions' => array_map( static function ( $q ) { return [ 'text' => (string) $q, 'status' => 'open' ]; }, (array) $data['questions'] ),
        ] ) );
        $budget = PressHub_AI_Policy_Fiches::budget_for( $action );
        $out    = PressHub_AI_Policy_Fiches::render( [ 'sample' => [ 'count' => 1, 'fiche' => $fiche ] ], $action, $budget );
        return (string) $out['text'];
    }

    /**
     * Characters the fiches get in a task: its budget, since the fixed
     * instructions that open and close the policy block are not counted.
     * 0 when the task gets none.
     */
    public static function policy_room( string $action ): int {
        // The budget counts the fiches' own text only; the fixed header and
        // footer are not charged to it (2.52.0).
        return PressHub_AI_Policy_Fiches::budget_for( $action );
    }

    private static function strlen_u( string $s ): int {
        return function_exists( 'mb_strlen' ) ? mb_strlen( $s ) : strlen( $s );
    }

    // ------------------------------------------------------------------
    // Markup helpers (all output escaped here)
    // ------------------------------------------------------------------

    private static function section( string $id, string $body ): string {
        $title = self::sections()[ $id ] ?? $id;
        return '<section class="presshub-help-section" id="presshub-help-' . esc_attr( $id ) . '"><h2>' . esc_html( $title ) . '</h2>' . $body
            . '<p class="presshub-help-top"><a href="#presshub-help-page">' . esc_html__( 'Back to top', 'presshub-ai-editor' ) . '</a></p></section>';
    }

    private static function p( string $text, string $class = '' ): string {
        return '<p' . ( '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '' ) . '>' . esc_html( $text ) . '</p>';
    }

    private static function h3( string $text ): string {
        return '<h3>' . esc_html( $text ) . '</h3>';
    }

    private static function ul( array $items ): string {
        return '<ul class="presshub-help-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $items ) ) . '</li></ul>';
    }

    private static function ol( array $items ): string {
        return '<ol class="presshub-help-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $items ) ) . '</li></ol>';
    }

    private static function pre( string $text ): string {
        if ( '' === trim( $text ) ) {
            return self::p( __( 'With the current budgets this task would receive nothing.', 'presshub-ai-editor' ), 'description' );
        }
        return '<pre class="presshub-help-prompt" lang="el">' . esc_html( $text ) . '</pre>';
    }

    private static function link( string $url, string $label ): string {
        return '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
    }

    private static function off_badge(): string {
        return '<span class="presshub-help-off">' . esc_html__( 'Off: not sent to the AI.', 'presshub-ai-editor' ) . '</span>';
    }

    /**
     * @param string[] $head  Header labels (plain text).
     * @param array[]  $rows  Cells, already escaped HTML.
     * @param bool     $first_is_header Render the first cell of each row as a row header.
     */
    private static function table( array $head, array $rows, bool $first_is_header = false ): string {
        $html = '<div class="presshub-help-table-wrap"><table class="widefat striped presshub-help-table"><thead><tr>';
        foreach ( $head as $h ) {
            $html .= '<th scope="col">' . esc_html( $h ) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ( $rows as $row ) {
            $html .= '<tr>';
            foreach ( array_values( $row ) as $i => $cell ) {
                $html .= ( 0 === $i && $first_is_header ) ? '<th scope="row">' . $cell . '</th>' : '<td>' . $cell . '</td>';
            }
            $html .= '</tr>';
        }
        return $html . '</tbody></table></div>';
    }

    private static function effect( string $without, string $with ): string {
        return '<div class="presshub-help-effect">'
            . '<div class="presshub-help-effect-col"><h4>' . esc_html__( 'Without it', 'presshub-ai-editor' ) . '</h4><p>' . esc_html( $without ) . '</p></div>'
            . '<div class="presshub-help-effect-col"><h4>' . esc_html__( 'With it', 'presshub-ai-editor' ) . '</h4><p>' . esc_html( $with ) . '</p></div>'
            . '</div><p class="description">' . esc_html__( 'Illustrative wording: the AI\'s actual text varies from run to run.', 'presshub-ai-editor' ) . '</p>';
    }

    private static function story( string $title, string $want, string $how ): string {
        return '<div class="presshub-help-story"><h4>' . esc_html( $title ) . '</h4>'
            . '<p><strong>' . esc_html__( 'Story:', 'presshub-ai-editor' ) . '</strong> ' . esc_html( $want ) . '</p>'
            . '<p><strong>' . esc_html__( 'How the feature fits:', 'presshub-ai-editor' ) . '</strong> ' . esc_html( $how ) . '</p></div>';
    }

    private static function tips( array $items ): string {
        return self::h3( __( 'Tips', 'presshub-ai-editor' ) ) . self::ul( $items );
    }

    private static function chars( int $n ): string {
        if ( $n <= 0 ) {
            return '—';
        }
        $num = function_exists( 'number_format_i18n' ) ? number_format_i18n( $n ) : number_format( $n );
        /* translators: %s: number of characters */
        return sprintf( __( '%s chars', 'presshub-ai-editor' ), $num );
    }

    private static function parts_label( array $parts ): string {
        $labels = [
            'principles' => __( 'principles', 'presshub-ai-editor' ),
            'framing'    => __( 'framing', 'presshub-ai-editor' ),
            'facts'      => __( 'facts', 'presshub-ai-editor' ),
            'claims'     => __( 'claims', 'presshub-ai-editor' ),
            'questions'  => __( 'open questions', 'presshub-ai-editor' ),
        ];
        return implode( ', ', array_map( static function ( $p ) use ( $labels ) {
            return $labels[ $p ] ?? $p;
        }, $parts ) );
    }
}
