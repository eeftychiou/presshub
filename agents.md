# Agent Instructions for PressHub AI

Welcome to the **PressHub** repository. This document outlines the standard operating procedures, workflows, security rules, debugging tools, and verification tasks for all autonomous agents and developers contributing to the codebase.

> **🛑 Design gate for settings (binding).** Any change that adds, moves, renames or removes a setting, a store, a Settings section, a settings page or a menu item must be checked against [`docs/settings-design-principles.md`](docs/settings-design-principles.md) **twice**: when it is designed (the issue says which rules apply and how the change meets them) and before it is merged (the PR fills in the checklist from that file, also in the PR template). Breaking a rule needs the owner's agreement in the issue and an entry under "Exceptions" in that file. Reviewers request changes when the checklist is missing or a rule is broken.

---

## 🏗️ Repository Architecture

- **`presshub-ai-editor/`**: The unified WordPress plugin source code (incorporating both PressHub AI Co-Pilot newsroom/editorial suite and the Social Auto-Post multi-platform queue/dispatcher subsystem). The AI journalist team drafting pipeline core, eight roles and Preview action (#428 slice 1) live in `PressHub_AI_Journalist_Team` (settings, roles, preview store/permission/audit), `PressHub_AI_Journalist_Pipeline` (role runner, hand-offs, limits, retries, code checks) and `PressHub_AI_Journalist_Research_Profile` (sample work request and link/quote/Πηγές/unsafe-code/length/structure checks), with role prompt assets in `assets/prompts/journalist_team/*.txt`; settings are in Daily Briefing → Research articles, AI model rows in AI models, the Corrections budget in Editorial knowledge → Advanced, and tests in `JournalistTeamTest.php`. **Research Orchestrator (#470; slices S1–S3, #472–#476, v2.135.0–v2.143.0):** the frontier-model planner in `PressHub_AI_Research_Orchestrator` is the only research-article path. It has its own model row (`research_orchestrator`, no `same_as`/fallback), a bounded tool loop with short deterministic summaries, stored full tool payloads in `{prefix}presshub_research_orchestrator_results` (opened on demand by `open_tool_result` or read-only/escaped/audited in the Briefing Hub round view), per-article/round turn limits, per-day/article cost ceilings from `PressHub_AI_Cost_Estimator`, human escalation via notices/questions, and structured validation. Tools include web search, `PressHub_AI_Academic_Search` (`academic_search`: OpenAlex + Crossref with the Academic search connection in Settings → Connections), source fetch, evidence/archive/memory, worker roles via `PressHub_AI_Journalist_Pipeline::run_single_role()`, code checks and publish-gate review. Several Research approvers (`presshub_ai_research_approvers`) receive the approval package with per-approver single-use tokens; since `v2.143.46`, **one reply from any active approver is enough** (approve, comments, or QA-passing corrected version acts immediately and invalidates remaining tokens for the round) and every editor response (approval, comments, corrected version, or question/escalation reply) is forwarded to all editors as a token-free notice. Turn limits (`max_turns_per_article`, `max_turns_per_round`) may be extended by editor authorization (email `CONTINUE` or WordPress question-box action button) strictly up to `2×` the configured base limit (`PressHub_AI_Research_Orchestrator::effective_turn_limits()` / `can_authorize_extra_turns()`). Comments are pooled and deduplicated (`PressHub_AI_Journalist_Approval::combine_comments()`) and passed to the Research Orchestrator without regex `cannot_do` blocking or bag-of-words conflict halts (#633); the Orchestrator interprets editorial vs. research work, rule-violating requests, and real conflicts in prompt space (`ask_editors` / `comment_outcomes`), while `run_approval_round()` passes `presshub_ai_research_round_max_searches` (0–6) as guidance and enforces `..._round_max_loops` (1–5). Every approval round writes a per-comment report (`done`/`done_in_part`/`not_done`, reason, searches tried) to History (`comment_report` rows), the approval package email and a standalone report email to all approvers when there is no new package (held/conflict/limit/failed). Stored tool results are pruned after `presshub_ai_research_orchestrator_result_retention_days` (1–365, default 30) by `PressHub_AI_Research_Cleanup`; deleting a post removes its results and uninstall drops the table. The old Editor-led team and single-writer research flows are retired: their 13 settings were marked unused in 2.142.0 and are deleted by the settings clean-up release 6 (`PressHub_Settings_Cleanup::VERSION = 6`, WordPress 2.143.0), which saves a copy/report first and migrates a valid legacy Approval Editor into `presshub_ai_research_approvers` once (audited). Tests: `ResearchOrchestratorTest.php`, `AcademicSearchTest.php`, `ResearchApprovalTest.php`, `ResearchIntegrationTest.php`, `ResearchEndToEndTest.php`, `ResearchPublishingTest.php`, `ResearchQuestionsTest.php`, `ResearchOrchestratorS3Test.php`; Help and `docs/research-orchestrator.md` describe the built behaviour. Daily News Research Articles slice 2B (#434) adds `PressHub_AI_Research_Topic_Selector` (topic chooser prompt `assets/prompts/research/topic_selector.txt`, repeat ledger `presshub_ai_research_articles_recent`, count/length/dedup settings and the `research_writer` model row; since `#633`, `parse_topics()` validates only structural invariants per topic, drops invalid individual slots with a `WARNING` while keeping valid siblings, normalizes editorial metadata safely, and logs a `WARNING` when exhausting retries before returning `no_topics`, tested in `ResearchTopicsTest.php`). Slice 2A (#433) adds `PressHub_AI_Research_Evidence` (evidence pack with recorded cuts, verbatim Dossier quote re-check and verified source list, `research_article` guidance budgets and `wp presshub research evidence` preview) and the research-only long-term memory cache (`queue_research_recall()`, `research_memories()`, `wait_for_research_recall()`, `presshub_ai_research_memory_wait_min`), tested in `ResearchEvidenceTest.php`. Slice 2 (#439) adds `PressHub_AI_Research_Articles` (daily run state, working post, team/fallback integration, Hub card), tested in `ResearchIntegrationTest.php`. In `v2.143.44`, `on_morning_pipeline_complete()` dispatches `STEP_HOOK` asynchronously via WP-Cron instead of running inline inside the morning podcast request, `PressHub_AI_Social_Monitor` tracks `presshub_ai_social_search_worker_seen` so `research_search_pending()` skips waiting when an online worker lacks `research_social_search`, `PressHub_AI_Memory_Bridge::priority()` ranks `recall:research:*` jobs ahead of background person/fiche recalls, and `PressHub_AI_Research_Web_Fetch::MAX_BYTES` is 3 MB (`3145728`). In `v2.143.45`, `PressHub_AI_Approval_Mailbox` polls on a configurable WP-Cron schedule (`presshub_ai_approval_mailbox_interval`) driven by `presshub_ai_approval_mailbox_poll_minutes` (1–60, default 5 min; auto-migrates legacy `hourly` schedules). In `v2.143.47`, `run_approval_round()` resets `round_turns` per revision loop (preserving `article_turns`/`round_searches`/`extra_turns`/costs), excludes `is_approval_round` from `can_draft_round_one()`, and hydrates `evidence_pack` so the Orchestrator can run discovery tools during comment revisions; `PressHub_AI_Approval_Mailbox` also accepts `NEW ARTICLE:` / `RESEARCH:` emails from active Research approvers (same strict sender/auth/no-attachment/no-forward checks, no reply code required) via `PressHub_AI_Research_Articles::enqueue_editor_topic()`, passing `editor_instructions` as non-citable guidance, notifying all editors, and preserving daily morning `start_run()`. In `v2.143.48`, unanswered `turn_limit`/`cost_limit` escalations stop the topic cleanly (`status = failed`) instead of re-escalating hourly, approval replies with a valid round reply code accept any active Research approver (routing rejection notices to the token's approver with `mismatch_detail` logging), and `comments_open` posts expose a one-click **Run pending comments** button (`PressHub_AI_Journalist_Approval::run_pending_comments()`). In `v2.143.49`, `PressHub_AI_Journalist_Research_Profile` upgrades `norm_url()` and adds `verified_url_map()`, `repair_links()`, and `strip_writer_piges()`: inline links canonicalize (`http`/`https`, leading `www.`, default ports, trailing slashes, fragments, tracking params) and rewrite to verified URLs, unverified inline links left after the Writer retry unwrap to plain text with a warning instead of stopping, Writer-written `Πηγές` headings/lists are stripped with a warning so code builds `Πηγές`, and `check_quotes()` emits non-blocking `warnings` (`passed => true`) surfaced to Writer retry, QA/principles review, and editors. In `v2.143.50`, `PressHub_AI_Journalist_Approval::can_run_pending_comments()` also covers `awaiting_approval` posts retaining non-conflicting `round_comments` after a failed revision, and failed revisions roll back `comment_round`. In `v2.143.51`, `PressHub_AI_Approval_Mailbox::extract_markers()` and `parse_new_article_subject()` accept case-insensitive natural English/Greek reply marker variations (`Approved`, `I approve`, `OK, approved`, `Comment:`, `Feedback:`, `Corrected:`, `Εγκρίνεται`, `Σχόλια:`, `Νέο άρθρο:`) and strip Unicode whitespace/emphasis while preventing false positives in prose. In `v2.143.52`, `PressHub_AI_Research_Articles::save_run_state()` strips `evidence_pack` blobs before persisting run state to `wp_options` (preserving `source_stats`), handles unchanged same-second saves and retries once by encoding all 4-byte UTF-8 sequences (`U+10000`–`U+10FFFF`, including emojis and mathematical alphanumeric symbols) as `&#x<hex>;` without relying on `wp_encode_emoji()`'s emoji-only list (logging `ERROR` on persistent failure), `run_topic()` rehydrates stored evidence packs from `PressHub_AI_Journalist_History::latest_evidence_pack( $post_id )` on resume/retry (skipping redundant `build_evidence()` calls and duplicate `work_request` snapshots), `step()` halts without rescheduling `STEP_HOOK` if `save_run_state()` returns `false` and sets a 24h ASCII circuit-breaker transient (`presshub_ai_ra_sf_<md5>`) so hourly `handle_tick()` skips the halted topic without starving other pending topics (cleared by `retry_topic()` or a successful non-pending save; the Briefing Hub renders halted topics as **Halted after a save failure** with an inline Retry form wired to `handle_retry_topic()`), `run_topic()` reconciles working posts already in `awaiting_approval`/terminal/`held` states without re-running or resending approval emails (cancelling stale pending questions), `on_question_timeout()` stops or reconciles drifted `pending` topics on limit-stop timeouts, and `PressHub_AI_Generation_Recorder::record()` retries once with lossless 4-byte UTF-8 entity encoding (`&#x<hex>;`) on `wpdb::strip_invalid_text()` failures. In `v2.143.69`, resuming from an answered or declined non-limit question grants only the missing turn headroom (so one base round remains from the current counters, never at a cost-ceiling stop, strictly inside the 2× cap) and logs/audits `answered_question_headroom` with the real granted deltas (`#623`). In `v2.143.70`, approval-round comment revisions reserve their last two round turns for the writer's revised draft (also at the refused-call cap and with `max_turns_per_round = 1`), and failed or timed-out revisions keep `round_comments` for **Run pending comments** (`#626`). Slice 3 (#441) adds `PressHub_AI_Journalist_History` (append-only `presshub_journalist_team_history` table, versions/contributions/QA records, `presshub_ai_journalist_team_run_*` options and current pointer, compare, restore, human-save detection, Team history box/Hub link, scoped prune and uninstall cleanup), tested in `JournalistHistoryTest.php`. **Memory-safe history queries:** `PressHub_AI_Journalist_History` exposes `latest_by_kind()`, `rows_by_kinds()`, `history_light()` (omits `work_request` `data` JSON blobs via `LIGHT_COLUMNS`), and `work_keys_for_post()`; Approval, Team history, Questions, Memory Bridge, and Hub rounds use these instead of full `history()` scans to prevent OOM on posts with many `work_request` rows (`history()` remains intact for diagnostics export). **PressHub → Research articles submenu & workbench:** `PressHub_AI_Research_Articles_Admin` (`includes/class-research-articles-admin.php`, slug `presshub-ai-research-articles`, right after `presshub-ai-briefing-hub` in `PressHub_Admin_Menu::ORDER`, `assets/css/research-articles-admin.css`, zero inline `style=`) replaces the old Daily Briefing Hub Research articles card (`class-briefing-admin.php`, `render_hub_card()` removed); lists every attempted research article (run states + older research posts) with totals/pagination and one batched questions query, exposes **Commission new article** (active approvers only, same-day title idempotency), and provides a 5-tab workbench (`review`, `timeline`, `revisions`, `sources`, `mail`) loading only the active tab (bounded `history_light_page()`, `version_meta_light()`, light review package, one mail load) with direct signed-in active approver actions (`PressHub_AI_Journalist_Approval::approve_from_screen()` / `submit_comments_from_screen()` / `submit_corrected_from_screen()` via `approval_via=screen_direct` + expected version hash, matching token-path version/state checks, sibling tokens kept for pooled comments, fail-closed unknown actions, `via=screen_direct`); token-based calls still strictly verified; tests in `ResearchArticlesAdminTest.php`, Help in `class-help-admin.php`.
  - `includes/`: PHP classes (API client, token logger, structured logger, audit logger, generation recorder (`PressHub_AI_Generation_Recorder`), prompt versions (`PressHub_AI_Prompt_Versions`: numbered history of the prompt studio prompts, linked to the generation records that used them through `config.prompt_versions` and `wp_presshub_ai_prompt_version_uses`, with a word-level diff; a new prompt studio prompt goes in `tracked()` and its generation call site passes `ref()`; tests in `PromptVersionsTest.php`), SEO & media metadata engine (`PressHub_AI_SEO`), rate limiter, admin presets, metaboxes, podcast producer (podcast posts open with the published brief's lead story, `_presshub_podcast_lead`, shown on the home page card through `filter_podcast_excerpt()`; switch `presshub_ai_podcast_lead_enabled`; tests in `AudioSynthesizerTest.php`), podcast MP3 copies (`PressHub_AI_Podcast_Mp3`: WAV episodes queued after synthesis and converted by the worker through `/worker/audio/claim|complete|fail`, worker side in `presshub-social-worker/src/media/mp3-converter.ts`; tests in `PodcastMp3Test.php` and `mp3-converter.test.ts`), news curator/harvester, daily dossier (`PressHub_AI_Daily_Dossier`: the internal story list the brief, podcast and shorts are written from; tests in `DailyDossierTest.php`), press release inbox (`PressHub_AI_Press_Release_Inbox`, `PressHub_AI_Imap_Client`, `PressHub_AI_Mime_Parser`; tests in `PressReleaseInboxTest.php`), social monitor for X/TikTok accounts (`PressHub_AI_Social_Monitor`; tests in `SocialMonitorTest.php`; worker side in `presshub-social-worker/src/monitor/`), Featured Image Studio prompt templates (`PressHub_AI_Image_Prompt_Templates`, built-ins in `assets/prompts/image_templates/`; tests in `ImagePromptTemplatesTest.php`), AI image provenance and reuse metadata (#575 slice 1: `_presshub_ai_image_aspect`, `_presshub_ai_image_template`, `_presshub_ai_image_source_kind`, `_presshub_ai_image_style_hash`; English `_presshub_ai_image_summary` and `_presshub_ai_image_subject_tags` from `PressHub_AI_SEO` image metadata; image actions split into `generate_featured_image` / `generate_short_image` / `generate_social_image`; translated Shorts keep the Greek topic and script as image metadata; tests in `MediaReuseSlice1Test.php`), TikTok photo posts (`PressHub_AI_Embeds`: TikTok's player fails for `/photo/` posts in most browsers, so an embedded `/photo/` link renders a link card through an embed handler, and the Trending roundup shows the post's first image copied into the Media Library (`PressHub_AI_Social_Trending::photo_image()`, map in `presshub_ai_social_trending_images`); never emit TikTok's player for a photo post; tests in `EmbedsTest.php` and `SocialTrendingTest.php`), Trending in Cyprus social roundup post (`PressHub_AI_Social_Trending`; tests in `SocialTrendingTest.php`; worker side in `presshub-social-worker/src/trending/`), AI post images for X/Facebook/Instagram/TikTok article posts (`PressHub_Social_Post_Images`, with the per-post image cache `PressHub_Social_Image_Library` that the TikTok shorts also use; tests in `run-social-tests.php`), QA publish gate (`PressHub_AI_Publish_Gate`, history in `PressHub_AI_QA_Review_Store`, page `PressHub_AI_QA_Reviews_Admin`; tests in `PublishGateTest.php`), settings, plus unified social subsystem: `PressHub_Social_Queue`, `PressHub_Social_Dispatcher`, `PressHub_Social_REST_Controller`, `PressHub_Social_TikTok_Narrator`, `PressHub_Social_TikTok_Shorts`, `PressHub_Social_YouTube` (YouTube Shorts and podcast episodes through the YouTube Data API; worker side in `presshub-social-worker/src/youtube/`), `PressHub_Social_Meta_API_Client`, `PressHub_Social_Worker_Client`, `PressHub_Social_AI_Copywriter`, `PressHub_Social_Settings_Storage`, `PressHub_Social_Metabox`, `PressHub_Social_Queue_Admin`, `PressHub_Social_Ajax_Handlers`, `PressHub_Social_Settings`).
  - `assets/`: Frontend/Admin JavaScript, CSS, and prompt templates (`assets/prompts/*.txt`, including `seo/*.txt` and `social_*.txt`).
  - `tests/`: Isolated PHP unit test suite (101 test files via `run-all-tests.php` + 20+ social test suites covering 314 assertions via `run-social-tests.php`).
- **`presshub-social-autopost/`**: Legacy standalone plugin shim maintained for backward compatibility (gracefully yields to `presshub-ai-editor` v2.7.2+ to prevent duplicate hooks or class conflicts).
- **DeepSeek Files API, Social Media Strips & Ongoing Research Stories:** `PressHub_AI_API_Client` supports DeepSeek Files API (`POST /files` with `purpose` before `file` and 1h `expires_after`, `file_id` chat content blocks, best-effort `DELETE /files/:id` cleanup in `finally`; PDF/doc `text_recognition`, image/text/sheet `user_data`; video/audio refused), reflected in `PressHub_Model_Catalog`, `PressHub_AI_Provider_Defaults`, `PressHub_Setup_Check`, and `PressHub_AI_Press_Release_Inbox::gemini_read_file()` (test: `DeepSeekFilesApiTest.php`). `PressHub_Social_Strips` + `presshub-minimalista` v1.1.0 (`inc/social-strips.php`, `assets/social-strips.js`, `assets/minimalista.css`) add two independently configurable scrolling strips (Popular published Social Queue posts via extended `PressHub_Social_Queue::query_jobs()`, and Trending in Cyprus posts via `PressHub_AI_Social_Trending` with read-only `OPTION_IMAGES` lookup), configured under `social-publishing` → `social-strips` (12 settings; test: `SocialStripsTest.php`). `PressHub_AI_Research_Live_Stories` (`includes/class-research-live-stories.php`, prompt asset `assets/prompts/research/live_update_system.txt`, 4 settings in `daily-briefing` → `briefing-research`, structured store `presshub_ai_research_live_stories` cleaned on uninstall) adds ongoing developing current-events stories with incremental web + social discovery, `timeline`/`explainer` updates, QA checks, approval/auto routing, and Commission/Workbench UI in `PressHub_AI_Research_Articles_Admin` (test: `ResearchLiveStoriesTest.php`).
- **`presshub-social-worker/`**: Self-contained Node.js + TypeScript automation and media worker service (Express server on port `3456`, Sharp image card generator, `@ffmpeg-installer/ffmpeg` vertical MP4 video generator with audio duration probing for full long-form podcast playback up to 60 minutes supported on TikTok Studio web, Playwright real Chrome & CDP browser automation for X/Twitter & TikTok with 4-tier progressive Twitter architecture [pre-flight smart 275-weighted-char trimming preserving URLs/hashtags, `CreateTweet`/`CreateNoteTweet` network request/response interception, Tier 1 `ControlOrMeta+Enter` keyboard submission, Tier 2 exact ARIA Post button targeting isolated from navigation sidebar links, Tier 3 synthetic native DOM mouse event cycles, Tier 4 direct in-page authenticated `CreateTweet` GraphQL API fallback gated strictly to 0 prior network attempts, modal-scoped textarea resolution preventing background backdrop pointer interception, and session `storageState` persistence upon cookie dismissal and tweet verification], Draft.js rich text editor native keyboard typing (`page.keyboard.insertText`) to protect React Virtual DOM from desync errors, non-destructive React Joyride onboarding tour dialog dismissal, transient retry dialog handling, single-click submission gating to eliminate duplicate posts, full DOM event cycle (`pointerdown`, `mousedown`, `pointerup`, `mouseup`, `click`) dispatching, overlay and upload cancellation handling, live upload progress observation up to 300s via `upload_status_container`, secondary "Post now" confirmation handling, strict post confirmation verification, 3-mode session manager with DevTools cookie paste & CDP auto-extraction, dedicated dual-target `WorkerLogger` to `logs/worker.log`, `npm run chrome` launcher, and Jest test suite [76 tests passing across 5 suites]).
- **`presshub-workflow/`**: TypeScript workflow and MCP server components (Jest test suite).
- **`dev-env/`**: Fully configured, self-contained local WordPress development and testing environment powered by the official WordPress Core SQLite database engine (zero external database services required).

---

## ⚡ Local Development Environment

All ongoing development, feature work, bug fixes, and live testing **must** utilize the local WordPress development environment located in `dev-env/`.

### 1. Direct Code Linking
The plugin in `dev-env/wordpress/wp-content/plugins/presshub-ai-editor` is a direct filesystem junction (`mklink /J`) pointing to `presshub-ai-editor/` in the repository root.
- **No manual copying or rebuilding is required** when modifying PHP, JS, or CSS files in `presshub-ai-editor/` — changes are live immediately.
- **Live Branch Sync**: When switching branches in git, the junction dynamically reflects the current checked-out branch in WordPress.

### 2. Environment Credentials & Endpoints
- **Front-end URL**: `http://127.0.0.1:8888`
- **WP Admin URL**: `http://127.0.0.1:8888/wp-admin/`
- **Admin Username**: `admin`
- **Admin Password**: `password123`
- **REST API Base**: `http://127.0.0.1:8888/wp-json/presshub-ai/v1/`
- **Database File**: `dev-env/wordpress/wp-content/database/.ht.sqlite`

### 3. Starting the Dev Server
To start the local WordPress web server:
```bash
php dev-env/scripts/server.php
```

### 4. Setup & Re-provisioning
If starting on a clean clone or resetting the environment:
```bash
php dev-env/scripts/setup.php
```

---

## 🔬 Logging-First Investigation Protocol

> **Logs before code.** Reading the source to guess a root cause without first consulting the
> four logging layers is a violation of this protocol. The empirical record always wins over
> the developer's intuition.

**Writing logs (rules for new code):**
- Log through `PressHub_AI_Logger::debug/info/warning/error()` with structured context (for provider calls: `provider`, `model`, `action`, `http_code`, `duration_ms`). **Never call `error_log()` directly**: the logger already mirrors WARNING and above to the PHP error log, tags lines with the trace ID, and shows them in the plugin's log viewer. The only raw `error_log()` calls allowed are inside `PressHub_AI_Logger` and the `WP_DEBUG` fallback in `PressHub_Social_Logger`.
- Secrets are masked centrally by `PressHub_AI_Secret_Masker`: the logger masks context arrays (`mask_array()`) and messages (`mask_text()`), and the audit logger masks details. Still never pass raw credentials to a logger on purpose. Prompt and response bodies in the prompt debug log are deliberately left verbatim.
- Audit events go through `PressHub_AI_Audit_Logger::log( $event_type, $entity_type, $entity_id, array $details )`. Clearing the audit log records an `audit_log_cleared` event as the first row of the new trail.
- The audit log stores `REMOTE_ADDR` by default. Behind a trusted proxy, set the `presshub_ai_client_ip_header` filter (e.g. to `HTTP_CF_CONNECTING_IP`); never trust `X-Forwarded-For` otherwise.
- Resolve log file locations only through `PressHub_AI_Log_Paths::get_file( $channel )` / `get_dir()` (channels `app`, `prompts`, `tts`). Never hard-code a log path: file names carry a random suffix, the folder may be moved with `PRESSHUB_AI_LOG_DIR`, and `get_dir()` returns a `WP_Error` (skip the file write) when that folder is unusable. In dev-env, `php dev-env/scripts/tail-logs.php` finds the suffixed files for you.

Every agent — whether triaging a bug, writing a test, implementing a feature, or reviewing a
PR — **must** run the following phase-appropriate commands. The output of these commands
becomes the evidence attached to issues, the assertions inside tests, and the proof in PR
descriptions.

### Phase 1 — Before reproducing

Confirm the environment is in a clean, observable state and the right level of detail will
be captured:

```bash
# Clear stale noise from prior runs
php dev-env/scripts/tail-logs.php --clear

# Enable prompt-level detail for any LLM-touching bug (disable again after reproduction)
dev-env\bin\wp option update presshub_ai_debug_prompts 1

# Ensure the log level captures everything you'll need (default is DEBUG when WP_DEBUG is on)
dev-env\bin\wp eval "echo get_option('presshub_ai_log_level');"
```

### Phase 2 — While reproducing

Run the live log streamer in a separate terminal so you can correlate the operator's actions
with the plugin's response **in time order**:

```bash
# Stream all PressHub logs in real time
php dev-env/scripts/tail-logs.php --follow

# Or narrow to a suspected subsystem during a focused reproduction
php dev-env/scripts/tail-logs.php --follow --source=presshub --level=WARNING
```

Then trigger the bug. Don't kill the streamer yet — let it run for at least 10 seconds after
the failure to capture any deferred writes (cron, shutdown handlers, `register_shutdown`).

### Phase 3 — Diagnosing

Read the logs in this order, **stopping at the first layer that contains the answer**:

1. **Layer 1 (structured log)** — `php dev-env/scripts/tail-logs.php --level=ERROR`
   * If the error originates inside PressHub, it is here with full context.
2. **Layer 2 (token log)** — `php dev-env/scripts/view-token-logs.php --status=error`
   * If the bug is "the LLM call returned the wrong thing / failed", the request/response
     metadata and the truncated error message live here.
3. **Layer 3 (audit log)** — `php dev-env/scripts/query-db.php "SELECT created_at, event_type, entity_type, details FROM wp_presshub_ai_audit_log ORDER BY id DESC LIMIT 30"`
   * If the bug is "I changed a setting and nothing changed", the audit log shows whether the
     change was actually persisted and what the masked payload looked like.
4. **Layer 4 (WP debug.log)** — `php dev-env/scripts/tail-logs.php --source=wp`
   * If Layers 1-3 are silent and you still see a 500/blank screen, the cause is outside
     PressHub (PHP fatal, cURL, memory, plugin conflict). The traceback is here.
5. **Direct SQL** — `php dev-env/scripts/query-db.php "SELECT … FROM wp_options / wp_posts / wp_postmeta WHERE …"`
   * Use this to confirm a hypothesis about persisted state, not as a first stop.

> **Never read source code to guess** what the plugin is doing **while logs exist that can tell
> you directly**. Code reading is for *fixing* once you know what to fix, not for *finding*
> what to fix.

### Phase 4 — While implementing the fix

When adding new instrumentation during development (a temporary `PressHub_AI_Logger::debug()`
call to confirm a code path), follow these rules so the diagnostic value survives review:

* **Log at the appropriate level** — `DEBUG` for verbose path traces, `INFO` for notable
  state transitions, `WARNING` for recoverable anomalies, `ERROR` only for hard failures.
* **Always pass structured context** — `PressHub_AI_Logger::debug( 'curator picked articles', [
  'date' => $date, 'pool_size' => count($pool), 'selected' => $selected_ids ] )` rather than
  string-interpolating values into the message.
* **Never log secrets** — even when debugging an API-key issue, log the masked key
  (`PressHub_AI_Provider_Store::mask_key( $api_key )`) and the response code, never the raw key.
* **Remove the diagnostic log line** once the fix is verified, unless it documents a non-obvious
  code path that future maintainers will need (in which case leave it at `DEBUG` level so it
  stays out of `WARNING`/`ERROR` filtered views).
* **Verify with `tail-logs.php --search="<unique-token>"`** that your log line actually fires
  in the path you intended and only in that path. A log that fires on every request is worse
  than no log at all.

### Phase 5 — Verifying the fix

Before claiming a bug is fixed, prove it from the logs:

```bash
# Confirm the original symptom is no longer present
php dev-env/scripts/tail-logs.php --search="<error-keyword-from-original-bug>" --level=ERROR
# expected: no output

# Confirm the new code path executes as designed
php dev-env/scripts/tail-logs.php --search="<new-debug-token>" --level=DEBUG
# expected: the new log line appears under the triggering conditions and not otherwise

# Confirm no collateral damage to other stages
php dev-env/scripts/view-token-logs.php --status=error --limit=50
# expected: no new errors unrelated to the change
```

### Phase 6 — Submitting the PR

Attach log excerpts to the PR body inside a fenced block:

```markdown
### 🪵 Log Evidence

**Before fix** (Layer 1, ERROR):
```
[2026-09-04 06:30:00 UTC] [ERROR] [HARVEST_SOURCE] https://example.com/feed | [GET] Code: 503 | Latency: 12000ms | Status: FAIL (...)
```

**After fix** (Layer 1, INFO):
```
[2026-09-04 06:35:00 UTC] [INFO] [HARVEST_SOURCE] https://example.com/feed | [GET] Code: 200 | Latency: 450ms | Status: OK (...)
```
```

A PR without log evidence for a non-trivial bug is grounds for review rejection.

---

## 🪵 Logging Cheat-Sheet

When you don't know which tool to reach for, scan this table:

| Symptom | First tool to reach for |
|---|---|
| White screen / 500 / fatal error / blank page | `php dev-env/scripts/tail-logs.php --source=wp --level=ERROR` |
| PressHub feature "did nothing" with no UI feedback | `php dev-env/scripts/tail-logs.php --source=presshub --level=WARNING` |
| LLM returned wrong / truncated / hallucinated output | `php dev-env/scripts/view-token-logs.php --status=success --limit=10` (then `--detail=<id>` to read the JSON metadata) |
| LLM API call failed | `php dev-env/scripts/view-token-logs.php --status=error` |
| "I saved a setting but it didn't take effect" | `php dev-env/scripts/query-db.php "SELECT * FROM wp_presshub_ai_audit_log WHERE event_type='settings_saved' ORDER BY id DESC LIMIT 5"` |
| "I added/edited a provider but it doesn't show up" | `php dev-env/scripts/query-db.php "SELECT * FROM wp_presshub_ai_audit_log WHERE entity_type='provider' ORDER BY id DESC LIMIT 10"` |
| Source returned 0 articles / parser failed silently | `php dev-env/scripts/tail-logs.php --source=presshub --level=WARNING --search="HARVEST_ARTICLE"` |
| Pipeline stage status box looks stale / wrong | `php dev-env/scripts/view-token-logs.php --action=<stage> --limit=10` + `php dev-env/scripts/query-db.php "SELECT * FROM wp_options WHERE option_name LIKE 'presshub_ai_briefing_%'"` |
| Need to see the full prompt the LLM received | `dev-env\bin\wp option update presshub_ai_debug_prompts 1` then reproduce, then `php dev-env/scripts/tail-logs.php --search="prompt" --level=DEBUG` |
| Need a live view while reproducing interactively | `php dev-env/scripts/tail-logs.php --follow` (in a 2nd terminal) |
| Just want a fresh slate | `php dev-env/scripts/tail-logs.php --clear` then `php dev-env/scripts/query-db.php "DELETE FROM wp_presshub_ai_token_logs"` (last is destructive — only with intent) |

> When none of the above match, **default to `tail-logs.php --follow`** during reproduction and
> read what actually appears — it almost always tells you the layer you should pivot to.

---

## 🗄️ Database & Token Log Inspection

The database is an SQLite database containing all standard WordPress tables plus custom plugin tables like `wp_presshub_ai_token_logs` (managed by `PressHub_AI_Token_Logger`).

### 1. Token & Activity Log Inspector
Inspect LLM token usage, provider latencies, models, errors, and JSON metadata:

```bash
# View recent 25 activity/token logs
php dev-env/scripts/view-token-logs.php

# View aggregate token counts, request totals, and provider breakdowns
php dev-env/scripts/view-token-logs.php --stats

# Filter by provider or status
php dev-env/scripts/view-token-logs.php --provider=openai
php dev-env/scripts/view-token-logs.php --provider=anthropic
php dev-env/scripts/view-token-logs.php --status=error

# View full record details and JSON metadata for a specific record ID
php dev-env/scripts/view-token-logs.php --detail=1

# Output as JSON
php dev-env/scripts/view-token-logs.php --json
```

### 2. SQL Query CLI & Table Schema Inspector
Run raw SQL queries against the local WordPress database:

```bash
# List all database tables and row counts
php dev-env/scripts/query-db.php --tables

# Inspect schema of any table
php dev-env/scripts/query-db.php --schema wp_presshub_ai_token_logs
php dev-env/scripts/query-db.php --schema wp_options

# Execute arbitrary SQL queries
php dev-env/scripts/query-db.php "SELECT * FROM wp_options WHERE option_name LIKE 'presshub%' LIMIT 10"
php dev-env/scripts/query-db.php "SELECT provider, model, total_tokens, duration_ms, status FROM wp_presshub_ai_token_logs ORDER BY id DESC LIMIT 5"
```

### 3. WP-CLI
Execute WP-CLI commands against the local instance:
```bash
# Via Windows batch wrapper
dev-env\bin\wp plugin list
dev-env\bin\wp user list
dev-env\bin\wp eval "echo get_option('presshub_ai_log_level');"

# Or via PHP
php dev-env/bin/wp-cli.phar --path=dev-env/wordpress <command>
```

### 4. Database Reset / Reseed
Wipe and restore a fresh WordPress installation with the admin user, sample test post, and active plugin in 1 second:
```bash
php dev-env/scripts/reset-db.php
```

---

## 🧠 Editorial Memory Stream Protocol (Issue #132, #134)

> **Edit-Protection & Stale Propagation**: Editorial memory entries (`wp_presshub_ai_memory_entries`) preserve human editor revisions across regenerations. Never overwrite `origin='edited'` entries during automated regeneration.

1. **Edit-Protection Invariant**:
   - When `origin='edited'`, `PressHub_AI_Memory_Store::upsert_generated()` updates `generated_json` and `updated_at`, but preserves `content_json`, `version_hash`, and `origin`, returning `preserved_edit => true`.
   - Editors can revert to generated content explicitly via `PressHub_AI_Memory_Store::reset_to_generated()`.
2. **Stale Rollup Propagation**:
   - Editing a daily digest or changing its status (`excluded`/`active`) marks all linked weekly rollups as `stale` (`PressHub_AI_Memory_Store::mark_dependents_stale()`) and logs audit records.
3. **Clean Slate Post Deletion Hook**:
   - When a briefing post is deleted (`before_delete_post`), its associated daily digests and memory entry links must be cleanly deleted.
4. **Settings-First Memory Knobs**:
   - All memory thresholds (`presshub_ai_memory_daily_days`, `presshub_ai_memory_background_days`, `presshub_ai_memory_briefing_budget_chars`, `presshub_ai_memory_podcast_budget_chars`, `presshub_ai_memory_retention_days`) are registered with clamping sanitizers and accessed via `PressHub_AI_Settings_Storage` helpers.
5. **Daily Memory Digest Builder (Issue #134)**:
   - Built asynchronously via `PressHub_AI_Memory_Digest_Builder::schedule_for_post()` (`presshub_ai_memory_build_digest`, single-event cron with 30s delay) on briefing text post creation or update.
   - Extracts structured JSON stories (`assets/prompts/memory/daily_digest.txt`), injecting the previous 7 days' story keys/titles (`{existing_story_keys}`) so running threads maintain stable slugs and transition to `"status": "developing"|"resolved"`.
   - Retries once on invalid JSON / schema validation errors with the error message in Greek; records all attempts as `memory_digest` generation records in `PressHub_AI_Generation_Recorder`.
   - If both attempts fail, records `status='failed'` in `wp_presshub_ai_memory_entries` with diagnostic error message; surfaces alert notice on the Briefing Hub page with retry action.
6. **Deterministic Podcast Lines**:
   - `PressHub_AI_Podcast_Producer::save_script()` extracts the first and last speaker turns and writes them to `podcast.opening_line` and `podcast.closing_line` in the daily digest deterministically without extra LLM calls.
7. **Backfill Workflow**:
   - Resumable, idempotent backfill across date ranges via `PressHub_AI_Memory_Digest_Builder::start_backfill()` and single-step cron (`presshub_ai_memory_backfill_step`).
   - Exposed via Briefing Hub UI, AJAX endpoints (`presshub_ai_memory_start_backfill`, `presshub_ai_memory_backfill_status`), and WP-CLI command (`wp presshub memory backfill [--from=...] [--to=...] [--force]`).
8. **Tiered Editorial Memory Prompt Injection (Issue #135)**:
   - Assembled via `PressHub_AI_Memory_Context_Builder::build( $date, $edition, $target, $budget_override )`.
   - Tier 1: Same-day morning digest (noon edition only). Replaces the legacy raw morning text dump delimiter when present.
   - Tier 2: Recent daily digests for `daily_days` days (newest first).
   - Tier 3: Background weekly rollups + gap-filling daily digests within `background_days` with no gap and no overlap.
   - Podcast lines: Includes opening and closing lines when `target === 'podcast'`.
   - Status: Only `active` and `stale` entries are included; excluded/failed/pending are skipped; stories with `include === false` are omitted.
   - Trimming: When exceeding character budget, trims (1) oldest background, (2) oldest recent days, (3) within a day, resolved stories before developing.
   - Greek instructions: Embedded from `assets/prompts/memory/context_instructions.txt` enforcing continuity over repetition, natural referencing, strict factual grounding, and no meta-commentary.
   - Context Estimator: Shrinks memory budget dynamically when articles + prompt + memory exceed the model's max context limit.
   - Hydration: Replaces `{memory_context}` in system or user prompt, falling back to prepending before articles in the user prompt when the placeholder is absent.
   - Generation Records: Persists complete manifest in `wp_presshub_ai_generation_records.memory_json`.
   - Strict Gating: Prompts remain byte-identical when memory is disabled (`enabled=0`) or lookback days are 0.
9. **Weekly Background Rollups (Issue #136)**:
   - `PressHub_AI_Memory_Rollup_Builder`: daily cron `presshub_ai_memory_build_rollups` schedules one single event (`presshub_ai_memory_build_rollup_week`) per completed ISO week in `background_days` that has digests but no rollup. Stale/failed rollups are never rebuilt automatically.
   - Input is the week's `active` daily digests' `content_json` (editor edits propagate) plus the previous week's narrative; prompt `assets/prompts/memory/weekly_rollup.txt` via `PressHub_AI_Prompt_Loader::get_weekly_rollup_prompt()`; no outside knowledge; story keys must already exist.
   - Same Zero-Silent-Fallback as digests: retry once with the error appended, then `PressHub_AI_Memory_Store::record_failed_rollup()` + ERROR log; never store partial content. Missing days are stored in `content_json.missing_dates` and logged.
   - Editor/CLI entry points: `rebuild( $rollup_id )`, `build_week( $week_start, $force )`, `wp presshub memory rollups --from --to [--force]`. A rebuild never overwrites an edited rollup's `content_json`.
   - Each call is a `memory_rollup` generation record linked from `generation_record_id`; `replace_rollup_links()` keeps the digest links exact. Everything is gated by `presshub_ai_memory_enabled`.

---

10. **Editorial Agenda (Issue #198)**:
   - Every editorial LLM call gets the editor's agenda through the single helper `PressHub_AI_Editorial_Agenda::apply()` inside `call_provider()`. Do not inject it per caller. To control placement in a template, use the `{editorial_agenda}` placeholder.
   - New editorial actions need a budget in `PressHub_AI_Editorial_Agenda::BUDGETS` (or the `presshub_ai_editorial_agenda_budgets` filter). Factual extraction calls (memory digests, classification, QA, file reading) must stay unlisted.
   - Suggestions built from weekly rollups stay pending until an editor accepts them. Never apply one automatically.

11. **Stakeholder fiches (Issue #197)**:
   - People fiches reach the models only through `PressHub_AI_Stakeholders::apply()` in `call_provider()`, after the agenda. Do not inject them per caller. Only actions in `PressHub_AI_Stakeholders::BUDGETS` get them.
   - Automatic updates must respect the editor: never change a locked fiche, never overwrite name, role or party on an edited one, never send an excluded one.

12. **Help page (PressHub → Help)**:
   - `PressHub_AI_Help_Admin` explains the agenda, policy fiches, people fiches and memory to editors. When you change which actions get them, their budgets, the parts sent, the matching rules or a limit, update the page text in the same PR. The task table and the prompt examples are built from `budget_for()`, `parts_for()` and the real `render()` functions, so never hard-code a budget or a prompt header there. Tests: `HelpPageTest.php`.

13. **Cuts made by a limit are recorded (design principle)**:
   - Whenever a limit (a character budget, a maximum count, a context window) cuts or leaves out content that would otherwise reach an AI call, the cut is recorded: what was cut, why (`no_room`, `shortened`, `clipped`, `max_items`), the limit and how much room the item needed. Never drop content silently.
   - The editorial agenda, people fiches and policy fiches report their cuts from `render_report()` / `render()['left_out']`; `apply()` keeps them in `last_applied()['left_out']` even when nothing was sent, `PressHub_AI_Generation_Recorder::apply_injected_context()` stores them as `editorial_agenda_left_out`, `stakeholders_left_out` and `policy_fiches_left_out`, the generation inspector shows them under "Left out because of limits", and `PressHub_AI_Knowledge_Cuts::log()` writes one log line per call. Editorial memory records its cuts in the manifest's `trimmed` list. The briefing curation's article caps (maximum articles, characters per article) record every shortened or left-out article in the article breakdown (`chars_sent`, `chars_original`, `truncated`, reason `cap_articles`) and log one line through `PressHub_AI_Knowledge_Cuts::log_articles()`. The inspector's "Left out because of limits" section also summarises article and memory cuts (`article_cuts()`, `describe_articles()`, `describe_memory()`).
   - Context budgets count the content only (themes, fiches, people), never the fixed instructions around a block, so the number an editor sets is the room the content gets.
   - Material a caller shortens before an AI call (article text, podcast script, fetched pages, the number of source URLs) goes through `PressHub_AI_Knowledge_Cuts::clip_material()` or `note_material()`, never a bare `mb_substr()`/`array_slice()`. Every note names the action of the call that sends the text (`$for`: an action such as `generate_post_seo`, or a prefix ending in `_` such as `social_copy_`); `call_provider()` (`start_call()`) attaches only the notes for its own action, so a cut never lands on an unrelated call (intent classification, a page's `url_extract`, another job in the same cron run), and takes them out of the pending list, so the next call of that action starts clean. Targets listed in `PressHub_AI_Knowledge_Cuts::MULTI_CALL` (one text, several calls: each social platform, each Shorts retry) keep their notes for every call, and their site drops them with `forget_material()` when it is done. Call `clip_material()` every time the text is built, not only when it is long, so a text that fits drops an earlier note; also drop the notes after the call (it may return before the provider), when a path ends without its AI call (a stored plan, template mode) or when the text is replaced. A byte limit passes `'bytes'` as the unit so the record says bytes. The recorder stores the cuts as `material_left_out`, the inspector lists them under "Left out because of limits" → Material, and one log line is written. Only note a cut for the call the text really goes into; a limit that is not followed by an AI call (harvest, inbox, social monitor storage) logs its cut with the class's logger instead.
   - The Settings → Editorial knowledge budgets show, per task, whether each published policy fiche fits (`PressHub_AI_Policy_Fiches::fit_report()`); a fiche with nothing for a task (for example no framing for the social tasks) is listed as "nothing to send", not as too long.
   - A new limit on content follows the same rule; reviews check it. Tests: `KnowledgeCutsTest.php`, `MaterialCutsTest.php`.

14. **Backups before updates (PressHub → Backups, #296)**:
   - `PressHub_AI_Update_Backup` saves every `presshub_*` option, every `{prefix}presshub_*` table and the plugin folder before WordPress replaces the plugin. A new table must use the `{prefix}presshub_` name so it is backed up and restored; a new option must start with `presshub_`.
   - A migration in a new version may rely on the backup being there, but never on it being restorable into the new schema: a restore puts back the old version's `CREATE TABLE` and rows, and the old plugin files with them.
   - Never write into the plugin folder during a restore when it is a link (dev-env junction); `plugin_dir_is_linked()` guards this. Restore steps are in `docs/backups.md`.

15. **Daily dossier (2.93.0)**:
   - `PressHub_AI_Daily_Dossier` (`includes/class-daily-dossier.php`) is internal material: never publish it, link it or show it outside the Briefing Hub. The brief, the podcast script and podcast shorts read it only through `as_articles()` / `prompt_block()`; a new output that should read the day's news uses the same helpers, never its own copy of the pool.
   - Without a usable dossier (switch off, not built, failed) every consumer reads exactly what it read before. Keep that fallback.
   - Quotes stay verbatim: `parse_response()` drops any quote not found in the item it names. Do not relax this check; a paraphrase belongs in `facts` with attribution.
   - Gemini Flex (2.93.2): dossier calls map to their own Flex task `daily_dossier` (`PressHub_Model_Tasks::FLEX_DAILY_DOSSIER`, by action on the `briefing_text` module). The `generation` trigger sets the client's `allow_flex = false`, because the brief waits on it; keep `LOCK_TTL` above two Flex waits plus Standard retries.
   - Editorial knowledge (2.94.0): the dossier call (`daily_dossier`) has budgets for people fiches, policy fiches (`PARTS['dossier']`: facts and claims, no framing) and fact checks, but none for the editorial agenda. Keep the agenda out of the dossier: it is the factual record every output reads, and the agenda is applied on each output's own call.
   - Model (2.94.1): the dossier has its own Models-by-task row and module `daily_dossier` (`same_as` Briefing curator, like Editorial QA follows Co-author through `PressHub_AI_API_Client::MODULE_SAME_AS`). Build its client with `new PressHub_AI_API_Client( 'daily_dossier' )`, never `briefing_text`.
   - Reading the social monitor for the dossier must never mark posts used (`peek_for_dossier()`); only `take_for_harvest()` does.
   - Long-term memory (2.101.0): `PressHub_AI_Memory_Bridge` stores dossier stories in Hindsight and reads back older coverage through worker jobs (`/worker/memory/claim|complete|fail`, worker side in `presshub-social-worker/src/memory/`). A prompt never waits on Hindsight: it reads only the cached recall (`recall_block()`), and with the switch off or nothing cached it reads exactly what it read before. The recall block is background only; the story ledger (`PressHub_Social_Story_Check`) keeps the final say on repeats, so never use recalled memories to mark a story as covered. Recalled items in the daily-dossier day cache must be dated more than 7 days before the day. The research-only recall cache (#411 Decision D9, `PressHub_AI_Research_Evidence`) deliberately keeps the last 7 days too (no `SKIP_RECENT_DAYS`), because a research deep dive needs recent context the day cache hides; it still keeps only memories dated on or before the target day, never calls Hindsight from WordPress, and never marks a story as covered. The backfill (2.102.0) only feeds the queue when no live job is waiting; keep live dossier jobs ahead of it. Tests in `MemoryBridgeTest.php` and `ResearchEvidenceTest.php`.

## 🔒 Security & Hardening Standards

All code contributions must strictly adhere to WordPress security best practices:

1. **Nonce Verification**:
   - Every AJAX action and form POST must verify nonces via `check_ajax_referer( 'presshub_ai_nonce', 'nonce' )` or `check_admin_referer()`.
2. **Capability & Authorization Checks**:
   - All admin endpoints and settings modifications must enforce explicit user capability gates through `current_user_can( PressHub_Capabilities::manage() )` (#235: `edit_others_posts` by default, so editors and administrators alike; filterable through `presshub_ai_settings_cap`). Never check `manage_options` directly: `AdminMenuCapabilitiesTest` fails on a raw `manage_options` literal in plugin code. New admin pages register under `PressHub_Admin_Menu::PARENT` (the one PressHub menu), never as a new top-level menu.
3. **Data Sanitization & Escaping**:
   - **Input Sanitization**: Always sanitize input using `sanitize_text_field()`, `sanitize_textarea_field()`, `sanitize_key()`, `esc_url_raw()`, and `wp_unslash()`.
   - **Output Escaping**: Always escape output in templates and HTML renders using `esc_html()`, `esc_attr()`, `esc_url()`, `esc_textarea()`, or `wp_kses_post()`.
4. **Secret Redaction**:
   - Never log unmasked API keys or secret tokens into `debug.log`, token log metadata, or client-side JavaScript payloads.
   - Always mask API keys displaying only prefix and suffix (e.g. `sk-pr••••••••3x9K`).

---

## ⚙️ Settings-First Principle (Anti-Pattern Guard)

> **No operational limit, threshold, cap, time budget, batch size, retry count, or rate limit that affects user-visible behavior may be hard-coded as a default inside business logic.** Every such value **must** be a WordPress option exposed on **PressHub → Settings**, in the section of the feature it changes ([`docs/settings-design-principles.md`](docs/settings-design-principles.md) §1.2), with:
>
> 1. A registered option key (e.g. `presshub_ai_<scope>_<knob>`).
> 2. A `PressHub_Settings_Registry::register()` call (not a bare `register_setting()`) with a `sanitize_callback` that clamps the value to documented safe bounds, **and** an entry in `includes/settings-registry-data.php` (page, tab, section, label, help, type, checkbox/secret flags, status, default). The registry is the single source of truth for every save path (options.php and both AJAX saves, #233); `SettingsRegistryTest` fails if the two disagree, `SettingsSectionsTest` checks that each section's Save writes only that section's options, and `docs/settings-inventory.md` must be regenerated with `php presshub-ai-editor/scripts/settings-inventory.php`, and the translator list with `php presshub-ai-editor/scripts/settings-registry-strings.php` (`SettingsInventoryTest`, `SettingsRegistryStringsTest`).
> 3. A `sanitize_<knob>` static method on `PressHub_AI_Settings_Storage`.
> 4. A `get_<knob>` static helper on `PressHub_AI_Settings_Storage` returning the clamped value with a documented default.
> 5. A row in its section: printed by that section's `render_section_<slug>()`, or an `add_settings_field()` row for the sections printed field by field (the two AI sections printed by `render_section_with_fields()` and the Social sections printed by `PressHub_Social_Settings_Render::render_settings_sections()`; see §2.6 of the principles).
> 6. A `render_<knob>_field()` method on the settings render class.
>
> Consumers must read the value via the storage helper, **not** via `get_option()` + `apply_filters()` defaults.
>
> **Secrets and connections (#247)**: a new key, token or password lives in **Settings → Connections** (`PressHub_Settings_Sections::KEY_SECTIONS` if its tab is elsewhere), renders with `PressHub_Secret_Field::render()` (never print the saved value; empty keeps it) and keeps a Remove box when clearing it is safe. A new connection test records its result with `PressHub_Connection_Status::record()` and returns `render_pill()` so the page can update; loading Connections must never call the remote service (`ConnectionsTest` mocks the HTTP API to fail). Anything that stops PressHub from working belongs in `PressHub_Setup_Check::problems()` with a link to its fix.
>
> **AI models (#236)**: a new AI task is one row in `PressHub_Model_Tasks::rows()` (its provider, model and parameter options, the module it resolves through, the kind of model it needs, and the feature that shows its read-only "Model: …" line). Do not add provider or model fields to a feature section; call `PressHub_Model_Tasks::feature_line()` there. A new model goes in `PressHub_Model_Catalog::MODELS` with its kind. Models the providers list through their API are added on their own once a day (2.94.1, `PressHub_Model_Catalog::refresh_discovered()`); curate `MODELS` only for the order shown and for kinds a model's name does not tell. A task that follows another task's model uses `same_as` on its row and an entry in `PressHub_AI_API_Client::MODULE_SAME_AS`.
>
> **Removing a setting (#237)**: list it in the registry as `status => unused` first (it shows under Diagnostics → Scheduled for removal). When it goes, delete its registration, registry entry, fields and readers in one change, add it to `PressHub_Settings_Cleanup::REMOVED` with a report group, and bump `PressHub_Settings_Cleanup::VERSION` (give the new entries `since => <new VERSION>` and the release in `RELEASES`) so the upgrade saves a copy and deletes the row. API keys live only on Connections providers: read them with `PressHub_AI_API_Client::lookup_provider_key_by_type()`, never from a flat option. Settings API fields (`add_settings_field()`) are only for the sections printed field by field: the three AI sections printed by `render_section_with_fields()` and the Social sections printed by `PressHub_Social_Settings_Render::render_settings_sections()`; other sections print their own rows.

### Rationale

Hard-coded `apply_filters( 'presshub_ai_*_max_*', N )` defaults in business logic are a **silent anti-pattern**: the limit is invisible to the operator, the value drifts from one another (max-articles vs max-chars vs time-budget), and a regression like the 2026-08-29 380k-token curation run (Issue #39) cannot be diagnosed without grepping the code. The plugin already has the correct pattern (see `presshub_ai_harvest_time_budget` + `PressHub_AI_Settings_Storage::get_harvest_time_budget()` as a reference implementation). All new operational knobs must follow it.

### Examples of *what* this rule applies to

- Article / token / character caps on LLM prompts (e.g. `presshub_ai_curation_max_articles`, `presshub_ai_curation_max_chars_per_article`).
- HTTP timeouts, retry counts, backoff windows.
- Per-user rate-limit thresholds and windows.
- Token log retention days, batch sizes for TTS, model temperature defaults.
- Any new value matching the regex `/max_|min_|_limit|_threshold|_timeout|_retries|_budget/`.

### What this rule does **not** apply to

- Pure constants that are part of a protocol (e.g. `RESEARCH_POLL_MAX_ATTEMPTS = 40` in `assets/sidebar.js` is a polling-safety fallback, not a user-tunable limit — but it should be documented in the class docblock and a Settings option must back it if the operator asks to change it).
- Truly internal magic numbers with no user-visible effect (e.g. array sort flags, regex flags, file-lock retry counts inside `WP_Filesystem`).
- Defaults inside `PressHub_AI_*` classes that are *immediately* re-read by a Settings helper — those defaults are the *fallback* for a missing option, not the authoritative value.

### Enforcement

When reviewing a PR, look for any of these patterns in `presshub-ai-editor/includes/`:

```php
// 🚫 Forbidden
$value = apply_filters( 'presshub_ai_some_max_knob', 40 );
$value = (int) get_option( 'presshub_ai_some_max_knob', 40 ); // without a sanitize_/get_ helper

// ✅ Required
$value = PressHub_AI_Settings_Storage::get_some_max_knob();
```

If a PR introduces a new operational knob without the full six-step registration, or without the settings checklist from `docs/settings-design-principles.md`, request changes citing this section.

---

## 🧹 Clean Slate Architecture (No Legacy Baggage)

> **The plugin is under active development. Do NOT write backward-compatibility layers, multi-tiered legacy fallbacks, or defensive code to support deprecated options or older schema formats.**

1. **Provider Store is the Sole Source of Truth**:
   - Providers, their keys and their default models are managed solely in `PressHub_AI_Provider_Store` (the `presshub_ai_configured_providers` option, edited in Settings → Connections).
   - Do NOT maintain or check deprecated global options like `presshub_ai_provider`, `presshub_ai_api_key`, `presshub_ai_model_{type}`, or `presshub_ai_model` in business logic. Settings clean-up 3 (2.71.0, #309 E1) removed `presshub_ai_provider` and the per-provider `presshub_ai_{model,temperature,max_tokens,timeout}_{openai,anthropic,gemini}` options; only `PressHub_AI_Provider_Store::migrate_legacy_options()` still reads them, once, through `PressHub_Settings_Cleanup::read_removed()`.
   - Each provider's model, temperature, max tokens, timeout and HTTP headers live on its record. The OpenAI organization (`OpenAI-Organization`) and the Anthropic API version (`anthropic-version`, default `2023-06-01`) are provider headers, edited in the Connections dialog as "Organization ID" and "API version"; the old `presshub_ai_openai_org` and `presshub_ai_anthropic_version` options were copied onto the providers by clean-up 3.
2. **Direct Module Configuration**:
   - Each module reads its provider from `presshub_ai_{module}_provider` and optional override from `presshub_ai_{module}_model`.
   - If a module has no override, it directly takes `$provider_record['default_model']` from the chosen provider.
   - Do NOT build multi-step fallback cascades through obsolete options.
3. **Purge Rather than Preserve**:
   - When refactoring, actively delete obsolete fields and deprecated helper functions rather than keeping them "for backward compatibility".
   - A registered **setting** is never deleted directly: it goes through the removal lifecycle (`status => unused`, the owner's approval, then `PressHub_Settings_Cleanup`), [`docs/settings-design-principles.md`](docs/settings-design-principles.md) §4.3.
   - Clean, direct code is prioritized over preserving obsolete state.
4. **Provider Tuning Resolution Precedence**:
   - Provider tuning parameters (`max_tokens`, `temperature`, `timeout`, `default_model`) must resolve strictly in this order:
     1. Per-module explicit override option (`presshub_ai_{module}_{knob}`)
     2. Configured provider record from `PressHub_AI_Provider_Store` (`$provider_record['max_tokens']`)
     3. Class defaults (`PressHub_AI_Provider_Defaults::default_max_tokens()`)
   - **Never** check obsolete flat options (`presshub_ai_{knob}_{provider}`) in business logic or resolution paths.
   - **Module Override Safeguards**: Per-module tuning options must enforce safe minimum thresholds (`max_tokens >= 64`, `timeout >= 10s`). Empty, null, or corrupted sub-threshold options in `wp_options` (e.g. `1` token or `5s`) must never override provider records or class defaults. Empty input submissions must sanitize to `0` (or class defaults) rather than clamping to 1.
5. **Purge through the clean-up**:
   - Obsolete option rows are deleted by `PressHub_Settings_Cleanup` (add them to `REMOVED`, bump `VERSION`), which saves a copy of all settings first, copies anything still needed, writes the clean-up report and shows a notice. Do not write a separate `presshub_ai_migrate_*` routine or bare `delete_option()` calls to remove settings (principles §4.3).

---

## 🛡️ Zero-Silent-Fallback Principle (Anti-Pattern Guard)

> **No business logic, API client, prompt resolver, or pipeline stage may silently fall back to a hardcoded model, prompt, or operational parameter when configuration is missing, empty, or failing.**

1. **Fail Loudly & Explicitly**:
   - If a required configuration (such as a prompt template, voice persona, model identifier, or API credentials) is missing or blank in the database, execution **must halt immediately** by returning an explicit `WP_Error` (e.g. `missing_tts_model`) or throwing a descriptive exception (e.g. `InvalidArgumentException`).
   - It **must log an `ERROR`** to `PressHub_AI_Logger` stating exactly which option or parameter was missing.
   - It **must NEVER silently substitute** a hidden in-code default string or fallback model that masks the omission from the operator.
2. **Zero In-Code Fallback Strings**:
   - Default prompts and templates must be seeded into the database/UI options (`seed_default_*`), where the operator can inspect, modify, and restore them, rather than living as invisible runtime code fallbacks.
   - Never use in-code default string fallbacks (`$prompt ?: "Default in code..."`) that execute invisible instructions.
3. **No Silent Multi-Model Retries**:
   - API client methods must **never** execute silent multi-model fallback retry loops that mask provider errors or run unconfigured models. Surface the exact error from the configured provider/model immediately.
4. **End-to-End Resolution Provenance**:
   - Every API invocation must track and log `provider_source` and `model_source` across structured logs (`[API Client Resolution]`), pre-dispatch summaries, prompt debug headers, and token log metadata (`wp_presshub_ai_token_logs.metadata`).
   - Prompt debug headers must use the client instance's `get_request_meta()`. Never use the static `PressHub_AI_API_Client::current_request_meta()` for a call made by an instance, because it reports the first enabled provider, not the one that made the call.
5. **Generation Records for Editorial Transparency**:
   - **Every LLM, image and TTS call** must store a record through `PressHub_AI_Generation_Recorder` at the call site, on success **and** on error: verbatim prompts and response, `build_client_config()` for the real provider and model, the inputs (articles, files), memory used, and usage. Kinds: `briefing_text`, `podcast_script`, `memory_digest`, `memory_rollup`, `coauthor_draft`, `scorecard`, `copilot_chat`, `research`, `image_generation`, `generic` (every other `call_provider()` call, recorded by `call_provider()` itself), `tts_test` and `tiktok_narration` (the TikTok narrator records its synthesis and opens a TTS session on that record). Link it to the resulting post (and attachment) with `attach_to_post()`; a copilot chat without a post stores the user in `config.user_id`. Never rebuild prompts after the fact to fill a record.
   - A caller that records its own kind sets `suppress_provider_prompt_log = true` around `call_provider()` so the generic record is skipped: never record a call twice. Use `begin_call()` / `finish_call()` (or `PressHub_AI_API_Client::begin_generation_record()` / `finish_generation_record()`) instead of hand-rolling a record.
   - Every TTS API call made while synthesizing goes to the parent record's `tts_calls_json` through `PressHub_AI_TTS_Call_Recorder::log_call()` (spoken text as length and SHA-256 only, no base64 audio, keys masked, capped at 500 entries with a `WARNING`); a TTS call without a parent record creates a `tts_test` record. New TTS code paths that call a provider directly must do the same.
   - Records of the interactive kinds (`copilot_chat`, `coauthor_draft`, `scorecard`, `research`) may hold unpublished work: the Generation Inspector allows `edit_others_posts` or the record's own author only. The prompt and TTS debug files (`presshub_ai_debug_prompts`, `presshub_ai_log_tts_payloads`) are an optional raw dump for developers, off by default.
   - Recording must never break generation: a failed insert logs an `ERROR` with the `trace_id` and generation continues.
   - Inspect records in dev-env: `php dev-env/scripts/query-db.php "SELECT id, kind, status, post_id, length(user_prompt) FROM wp_presshub_ai_generation_records ORDER BY id DESC LIMIT 5"`.

#### Anti-Pattern vs. Required Pattern

```php
// 🚫 Forbidden: Silent in-code fallback hiding missing option
function resolve_prompt() {
    $prompt = get_option( 'presshub_ai_some_prompt', '' );
    if ( empty( $prompt ) ) {
        return "You are an expert journalist..."; // SILENT CODE FALLBACK
    }
    return $prompt;
}

// ✅ Required: Explicit error and loud failure
function resolve_prompt() {
    $prompt = PressHub_AI_Settings_Storage::get_some_prompt();
    if ( '' === trim( $prompt ) ) {
        PressHub_AI_Logger::error( 'Missing required prompt: presshub_ai_some_prompt is empty' );
        throw new InvalidArgumentException( __( 'No prompt template configured. Please set the prompt in Settings.', 'presshub-ai-editor' ) );
    }
    return $prompt;
}
```

---

## 🧭 Code Space vs. Prompt Space Enforcement Principle (Anti-Pattern Guard)

> **Editorial, stylistic, semantic, and natural-language judgments belong in prompt space (or non-blocking LLM review such as `PressHub_AI_Research_Principles`), NEVER as hard PHP regexes, keyword lists, or rigid item-count gates that reject valid AI output or block human editor feedback.**

This rule was enshrined after the `2027-01-02` incident (`#633`), where a naive sentence-counting regex (`/[.!?;]+(?:\s|$)/u > 1`) in `PressHub_AI_Research_Topic_Selector::parse_topics()` miscounted the Greek abbreviation `εκατ.` ("million") as a sentence boundary, discarded a valid sibling topic, and left the day silently at `no_topics`.

### Belongs in code space (binding structural & safety invariants)
- **Structural JSON contracts:** valid JSON objects, required top-level containers, and non-empty fields that downstream code truly breaks without (e.g. `slug`, `story_key`, `title`, `angle`, executable `web_queries` with non-empty `query` and valid `language`).
- **Identifiers & deduplication:** normalized slugs/keys, uniqueness within a batch, and exact deduplication of identical comments (keeping all approver attributions).
- **Safe type normalization:** coercing optional fields to predictable trimmed strings/arrays so downstream code never hits type errors.
- **Security, auth & provenance:** HTML sanitization (`unsafe_code`), nonces, capabilities, active-approver/token checks, stale-version hashes, verified-URL and `source_id` allowlists, and `Πηγές` built by code from verified sources.
- **Operational budgets:** turn limits, cost ceilings, loop caps, rate limits, and retention pruning.
- **Observability:** logging a `WARNING` whenever an individual invalid slot is dropped or retries are exhausted before returning an empty/no-topics result (never silently indistinguishable from a quiet day).

### Belongs in prompt space (never hard-enforce in PHP)
- **Prose & punctuation rules:** sentence-counting regexes, abbreviation heuristics, or tone/style checks (Greek abbreviations like `εκατ.`, `δισ.`, `χιλ.`, `π.χ.`, `κ.λπ.`, decimals, and Greek question marks `;` break naive regexes).
- **Editorial item counts:** fixed floors/ceilings on `key_questions`, `hindsight_queries`, subheadings, outside-source counts, or similar editorial depth choices (guide in prompts; normalize in code).
- **Multi-language metadata completeness:** rejecting an item because one optional language list (e.g. `key_names.tr`) is empty when downstream consumers guard empty arrays.
- **Semantic interpretation of human feedback:** keyword/regex classification (`cannot_do`, `research` vs `editorial`) or bag-of-words conflict detection on approver comments. Pass all pooled comments to the frontier planner (`PressHub_AI_Research_Orchestrator`) so it classifies intent, detects real contradictions, and uses `ask_editors` / `comment_outcomes` in prompt space.
- **Regex/stem topic-scope policing:** transition-word heuristics or cross-dossier capitalized-word collisions as hard rejections.
- **All-or-nothing batch rejection:** rejecting an entire list because one sibling item has a structural defect; validate per item, drop only the broken slot with a `WARNING`, and keep valid siblings.

### PR Review Gate
Before adding any `preg_match`, keyword list, count check, or `WP_Error` on LLM output or human text, ask:
> *"Will downstream code throw, corrupt state, leak data, or violate security/provenance/budget if this value passes? Or is this an editorial/linguistic judgment?"*

If it is editorial, stylistic, or semantic, put it in the prompt asset (or a non-blocking LLM review) — never in a hard PHP rejection gate.

---

## 📁 Prompt Defaults as External Assets Principle

> **Default prompt templates and lengthy instructions are editorial assets, NOT application code. They must never be hardcoded as long inline string literals in PHP class files.**

1. **Dedicated Asset Files**:
   - All default system and user prompts must reside in dedicated text files under `presshub-ai-editor/assets/prompts/` (e.g. `assets/prompts/default_greek_briefing.txt`, `assets/prompts/podcast_style_two_hosts_greek.txt`).
2. **Centralized Prompt Loader**:
   - All PHP code requiring default prompt templates must load them via `PressHub_AI_Prompt_Loader::load( $filename )`.
3. **Database Seeding from Assets**:
   - Default prompts must be seeded into the database/UI options from these asset files. If an option is missing or reset by the operator, it re-seeds from the external asset file.
4. **Zero Inline Fallback Prompts**:
   - Never use in-line PHP string literals as fallback templates in prompt resolvers or client dispatch logic.

---

## 🎙️ Audio Script & TTS Formatting Invariants

> **Prompts designed for script generation and Text-to-Speech (TTS) must enforce strict spoken-language rules to prevent robotic output and pronunciation failures.**

1. **Nameless Speaker Dialogue**:
   - In podcast and multi-speaker script prompts, speakers must **never** refer to each other or themselves by name (e.g., "Welcome back, John", "Thanks, Sarah"). The dialogue must flow naturally based on ideas and topics without repetitive conversational boilerplate.
2. **Spoken Date Formatting**:
   - Dates in generated scripts must always be written in natural spoken language (e.g., `"3rd of May 2026"` or `"3 Μαΐου 2026"`), never as raw numerical digits or slashed formats (e.g., `"03/05/2026"` or `"2026-05-03"`), which cause TTS engines to spell out numbers or pronounce slashes.
3. **No Unrendered Topic Markers**:
   - Topic and sound effect delimiters (e.g. `[TOPIC_START]`, `[TOPIC_END]`, `[SFX: ...]`) must be isolated and stripped before audio synthesis so TTS models never speak markup tags aloud.

---

## 🚫 Prompt Context Deduplication Guard

> **Payload context (such as harvested articles, transcript snippets, or reference documents) must NEVER be injected multiple times across system and user prompts.**

1. **Single-Context Enforcement**:
   - If a system prompt or user prompt template already contains a placeholder token for payload data (e.g. `{articles_context}`), the prompt builder must not re-append or duplicate that data in the complementary prompt.
2. **Distinguish Input Context vs. Output Limit**:
   - `max_tokens` (or `maxOutputTokens`) strictly bounds the LLM's **output completion length**. It never constrains prompt input tokens. Prompt input size must be controlled explicitly via operational caps (e.g. `presshub_ai_curation_max_articles` and `presshub_ai_curation_max_chars_per_article`).

---

## ⚖️ Editorial QA Review & 4-Key Scorecard Protocol

The automated AI Editorial Review system (`PressHub_AI_QA_Reviewer`) evaluates draft posts before publication against a standardized 4-key JSON schema:

1. **`score`**: Integer (0–100) indicating overall publication readiness (evaluated against the configurable threshold `presshub_ai_qa_min_score`, default: 80).
2. **`libel_risk`**: Legal exposure rating (`"Low"`, `"Medium"`, or `"High"`). Unrecognized or missing ratings default strictly to `"Low"`.
3. **`feedback`**: Concise 2–3 sentence critique summarizing editorial quality, narrative structure, and attribution balance.
4. **`legal_concerns`**: Targeted 1–2 sentence assessment highlighting potential defamation, unsubstantiated allegations, or missing right-of-reply (defaulting to `"None identified"` when low risk).

### Invariants:
- **Hashing & Cache**: Results are keyed by MD5 of post content (`_presshub_ai_scorecard_hash`) and persisted in `_presshub_ai_scorecard` post meta. Identical content is never re-evaluated against the LLM.
- **Fail-Loudly Notifications**: If score is below threshold and notifications are enabled, `notify_editor_failure()` dispatches an email incorporating libel risk and legal concerns.
- **Metabox & UI**: Rendered in the post editor metabox with color-coded libel risk badges (`.presshub-libel-low`, `.presshub-libel-medium`, `.presshub-libel-high`) and dedicated legal concerns alert boxes.
- **Publish gate (2.47.0)**: new publish paths call `PressHub_AI_Publish_Gate` (`review_post()`, or `review_content()` + `attach()` for text that is not a post yet), never `PressHub_AI_QA_Reviewer::evaluate_content()` directly. The gate runs the editorial, legal and SEO checks in one AI call, saves every review in `wp_presshub_ai_qa_reviews` (PressHub → QA reviews) and in `_presshub_ai_gate_review`, and `PressHub_AI_Publish_Gate::holds()` / `notify()` decide holding and alerting. Thresholds and actions are settings (Writing & QA → QA gate and SEO); never hard-code them. An automated flow that creates posts passes its `$postarr` through `PressHub_AI_Publish_Gate::prepare_insert( $postarr, <context> )` before `wp_insert_post()` and calls `release( $post_id, <context>, <trigger> )` after its tags, excerpt and image are set (2.48.0); never insert such a post straight into `publish`. Status changes that must not be reviewed again go through the gate (`is_releasing()`). Where a held post is shown (Held by QA page, Posts column, editor panel) lives in `PressHub_AI_QA_Held_Admin` (2.50.0); reuse its `badges()` / `held_posts()` rather than reading the review meta again. A failed legal check (Alert, Hold or the #532 missing-reply hold) and a Legal Reviewer stop while drafting send the legal warning to every active Editor/Administrator plus the optional shared Editor Notification Email through `PressHub_AI_Legal_Warnings` (always on, one separate email per person, deduped, no address list exposed); other QA failures keep `notify_editor_failure()`. Tests: `PublishGateTest.php`, `LegalWarningEmailsTest.php`.

---

## 🎙️ Gemini Speech & Audio Synthesis Protocol (Gemini 3.8 TTS REST Standard)

> **Gemini audio models (e.g. `gemini-3.8-flash-tts`, `gemini-3.8-flash-lite-tts`) treat `contents[0].parts[].text` strictly as verbatim script to speak aloud. Prompts or tone directives must NEVER be prepended to transcript text.**

1. **Verbatim Content Invariant**:
   - Spoken turns in `contents[0].parts[].text` must contain only the exact dialogue text. Directives like `"Say in a professional tone:"` must never be concatenated into transcript strings.
2. **Official Gemini 3.8 TTS REST Standard (`structured` — Recommended)**:
   - Strictly conforms to Google's official Gemini 3.8 TTS REST documentation (`https://ai.google.dev/gemini-api/docs/generate-content/speech-generation#rest`).
   - Turn-level delivery style, speaking rate (speed), and voice pitch tuning are passed strictly through `speech_metadata.style` composed via `PressHub_AI_API_Client::compose_tts_style_string()`.
   - Top-level `systemInstruction` is omitted as it is not part of the official Gemini 3.8 TTS REST schema.
   - The settings UI dynamically greys out the Gemini Speech System Instruction row with an explanatory badge.
3. **Hybrid / System Instruction Override Mode (`hybrid_instruction`)**:
   - Sends turn-level `speech_metadata.style` AND passes a top-level `systemInstruction` block with `{style_instruction}`, `{speed}`, `{pitch}`, `{speaker1}`, and `{speaker2}` placeholders resolved.
4. **Legacy Prepended Instruction Mode (`legacy` — Deprecated)**:
   - Backward-compatibility mode prepending style instructions directly into script text.
   - System instruction, speaking speed, and voice pitch settings dynamically grey out in the UI.
5. **Unified Turn-by-Turn Synthesis & Voice Identity Isolation**:
   - For all host counts (1, 2, and 3 hosts), podcast synthesis dispatches each dialogue turn individually via `synthesize_turn()` using a dedicated single-speaker `voiceConfig`.
   - Zero `multiSpeakerVoiceConfig` in podcast audio streams; eliminates neural voice bleeding, persona swapping, and multiSpeaker drift.
   - Turns are stitched with Settings-First natural pauses (`presshub_ai_briefing_tts_turn_pause_ms`, default 250ms), topics with topic pauses (`presshub_ai_briefing_tts_topic_pause_ms`, default 600ms) and SFX, and throttled by `presshub_ai_briefing_tts_request_delay_ms` (default 250ms).
   - **Zero-Prefix Verbatim Audio Invariant**: Speaker tags (e.g. `[SPEAKER_1]:`, `Presenter 1:`, etc.) are cleanly stripped from turn text so the neural TTS engine does not vocalize speaker labels aloud.
   - **Greek Dialogue Colon Protection**: Mid-sentence colons (e.g. `Ο υπουργός δήλωσε: τα μέτρα...`) are never treated as speaker tags.
6. **Resumable Turn-by-Turn WAV Cache**:
   - Each synthesized turn is deterministically hashed across engine, model, voice persona, style, speed, pitch, payload mode, and text, and saved to `wp-content/uploads/presshub-ai/tts-cache/{date}/turn_{hash}.{wav|mp3}`.
   - Interrupted or failed syntheses resume seamlessly from the first un-synthesized turn without re-calling the API for cached turns.
7. **Rate Limiting, Retries & Structured Error Logging (Issue #153)**:
   - **Pacing**: every Gemini TTS request (podcast turns, TikTok narration, the Settings test button) first calls `PressHub_AI_TTS_Rate_Limiter::acquire( $model )`. It keeps a per-model sliding 60 s window in a transient (shared across requests) and waits instead of exceeding `presshub_ai_briefing_tts_requests_per_minute` (default 9; Gemini Tier 1 allows 10; 0 disables). New Gemini TTS code paths must call it too.
   - **429 with a retry hint**: wait what the server asks (`google.rpc.RetryInfo.retryDelay`, then `Retry-After`, then "retry in Ns" in the message) plus 250–1000 ms jitter, capped by `presshub_ai_briefing_tts_max_retry_wait_ms` (default 60000). Never retry a 429 after a fixed 2 s: the per-minute window will not have reset.
   - **5xx, connection errors, 429 without a hint**: retry up to `presshub_ai_briefing_tts_max_retries` (default 2) with exponential backoff (`presshub_ai_briefing_tts_retry_backoff_ms * 2^attempt`, default 2000ms).
   - **Per-day quota** (`PerDay` / `_per_day` quota id or metric): no retry; return `WP_Error('tts_daily_quota_exceeded')` and log `ERROR`.
   - Each TTS call entry stores `wait_ms` and `wait_source` (`retry_info`, `retry_after`, `message`, `backoff`), shown in the Generation Inspector's TTS tab. Sleep only through `PressHub_AI_TTS_Rate_Limiter::sleep_ms()` (tests inject `set_sleeper()` / `set_clock()`; reset both to `null` afterwards).
   - **Scheduled-run retry & Process-Kill Watchdog**: when the morning or noon cron's synthesis fails, `presshub_ai_maybe_schedule_synthesis_retry()` schedules one `presshub_ai_retry_podcast_synthesis` event after `presshub_ai_briefing_tts_cron_retry_delay_min` (default 5, 0 disables). To survive abrupt process kills (host time/memory limits or SIGKILL), `presshub_ai_arm_synthesis_watchdog()` queues this retry in advance (at `max(20, delay_min)` minutes) before synthesis starts, and `presshub_ai_disarm_synthesis_watchdog()` cancels it when synthesis returns. It resumes from the turn cache, is skipped if a podcast post for that date and edition already exists, never reschedules, and logs `ERROR` if it fails. Not scheduled for `tts_daily_quota_exceeded` or missing configuration.
   - Response errors are captured with error message, status code, and truncated raw body in structured payload logs.
8. **Zero-Silent-Fallback Enforcement in Audio Functions**:
   - Function signatures (`synthesize_speech_via_gemini()`, `build_gemini_tts_request_body()`) default `$voice_name = ''`, strictly failing with `WP_Error('missing_tts_voice')` and logging `ERROR` if no voice persona is configured or provided.
   - Missing TTS models fail loudly with `WP_Error('missing_tts_model')` rather than substituting hardcoded fallbacks.
   - Unknown speaker labels and mismatched solo-host speaker tags log structured `ERROR` events to `PressHub_AI_Logger`.
9. **RIFF WAV Header Handling**:
   - Gemini 3.8 TTS responses return complete WAV files with RIFF headers; audio decoding checks for the RIFF signature before applying PCM-to-WAV wrapping to prevent audio stream corruption.
10. **Interactive Testing Studio & Live JSON Inspector**:
   - The settings page provides a live JSON inspector updating dynamically whenever audio options change.
   - Editors can test 1-host and 2-host audio synthesis in real time via AJAX endpoints `presshub_ai_preview_tts_payload` and `presshub_ai_test_tts_synthesis` (gated by `edit_others_posts`).

---

## 🧪 Verification & Testing Protocol

Before marking any task, bugfix, or feature as complete, you **MUST** run all verification test suites:

### 1. Live WordPress Integration Tests
Validates plugin activation, database tables, logger outputs, options persistence, and AJAX action registrations against the live WordPress runtime:
```bash
php dev-env/scripts/run-integration-tests.php
```

### 2. Plugin Unit Tests (83 test files covering 240+ assertions)
Runs all unit tests in process-isolated PHP runners:
```bash
php presshub-ai-editor/tests/run-all-tests.php
```

### 3. Workflow TypeScript Tests (if touching workflow / MCP code)
```bash
cd presshub-workflow
npm test
npx tsc --noEmit
cd ..
```

### 4. PHP Syntax Verification
Ensure no syntax errors in modified PHP files:
```bash
php -l presshub-ai-editor/presshub-ai-editor.php
php -l presshub-ai-editor/includes/<modified-file>.php
```

### 5. CI Failure Verification During PR Review
When acting as a PR reviewer, never blindly trust a PR author's claim that a CI failure is a "known issue," "environmental flakiness," or "baseline failure." You **MUST** inspect the actual CI failure logs (e.g., using `gh run view <run-id> --log-failed`) to verify that the specific failed assertions and stack traces exactly match the known baseline issue. If the failure differs, it is a new regression introduced by the PR and must be addressed before the PR can be merged.

---

## 👁️ Visual Inspection, Browser Tool & Screenshot Verification

### Scope & Applicability
- **Mandatory for UI/Frontend Changes**: Visual inspection and browser screenshot verification are **required** for all modifications affecting frontend views, Gutenberg editor components, sidebar panels, modal dialogs, admin settings screens, CSS stylesheets, or client-side JavaScript interactions.
- **Exempt for Pure Backend/Headless Changes**: Pure backend changes (such as API client adapters, token/audit logger internals, script turn parsers, database migrations, CLI scripts, unit/integration test suites, and documentation) are **exempt** from visual browser inspection. For these changes, 100% clean test suite passes (PHPUnit, integration, Jest) and empirical log evidence per the Logging-First protocol provide full verification.

### Verification Workflow (for UI/Frontend Tasks)
When UI changes are involved, perform visual inspection in the local testing environment:

1. **Start Local Dev Server**:
   - Ensure the local development server is running (`php dev-env/scripts/server.php`).
2. **Utilize Browser Automation Tools**:
   - Agents can use the **`browser-automation` MCP tools** (`navigate`, `get_content`, `click_element`, `fill_element`) or headless browser runners to automate browser workflows.
   - **Automated Login**: Navigate to `http://127.0.0.1:8888/wp-login.php`, fill `#user_login` with `admin`, `#user_pass` with `password123`, and submit.
   - **Navigate to Interface**: Directly load the modified view (e.g. `http://127.0.0.1:8888/wp-admin/admin.php?page=presshub-ai` or `http://127.0.0.1:8888/wp-admin/post-new.php`).
3. **Verify Visual & Interactive States**:
   - Verify layout alignment, typography, and component rendering.
   - Test interactive UI state variations: **Empty states**, **Loading/Spinner states**, **Active states**, **Error/Validation alerts**, and **Modal dialogs**.
   - Check responsive layouts across standard desktop (1280x800) and mobile viewports.
4. **Record Screenshots & Visual Artifacts**:
   - Capture screenshots of the "before" and "after" states (or the final state of the feature/fix).
5. **Attach Evidence**:
   - Attach or reference these screenshots in the Pull Request description or walkthrough artifact to provide undeniable visual proof that the fix renders correctly.

---

## 🪟 Modal Dialog Lifecycle & Visibility Standards

> **All modal dialogs in the plugin must adhere to strict visibility scoping, HTML [hidden] priority, and lifecycle state management.**

1. **Default Hidden State**:
   - Every modal backdrop (`.presshub-modal-backdrop`) must have `display: none;` as its default author style.
   - `display: flex;` is **strictly gated** behind `.presshub-modal-backdrop.is-open`.
   - Never write an un-scoped `.presshub-modal-backdrop { display: flex; }` rule that could override `display: none` in the cascade.
2. **HTML `[hidden]` Absolute Priority**:
   - Because CSS author rules for class selectors (`display: flex`) override browser user-agent `[hidden]` styles, stylesheets must declare:
     ```css
     [hidden],
     .presshub-modal-backdrop[hidden],
     .presshub-modal[hidden] {
         display: none !important;
     }
     ```
3. **Symmetric Open / Close Lifecycle**:
   - When closing any modal, the handler must symmetrically:
     - Remove `.is-open` from the modal backdrop.
     - Add the `hidden` attribute via `.attr('hidden', 'hidden')` and set `.prop('hidden', true)`.
     - Explicitly set `display: none` / call `.hide()`.
     - Remove `presshub-modal-open` from `body`.
   - Action buttons (e.g. "Insert draft", "Discard draft", "Cancel", Escape) must invoke this full closure logic so dialogs never remain visible after action completion.
4. **Scoped Modal Event Listeners**:
   - Never attach global event handlers for general modal classes (e.g. `$(document).on('click', '.presshub-modal-close, .presshub-modal-cancel')`) with fallback `else` branches that close unrelated modals.
   - All cancel and close listeners must be explicitly scoped to their parent modal IDs.

---

## 🔎 Generation Inspector Rules (Issue #133)

1. The inspector (`PressHub_AI_Generation_Inspector`) is **read-only**: never add write paths to generation records from it.
2. Records contain scraped third-party text. Never render record content as HTML: escape every value in PHP, and insert prompts/response in JS with `textContent`/`.text()`.
3. Every inspector endpoint checks `check_ajax_referer( 'presshub_ai_nonce', 'nonce' )` **and** `edit_others_posts` (#140: for `copilot_chat`, `coauthor_draft`, `scorecard` and `research` records the record's own author, `config.user_id`, passes too, via `can_view_record()`). New large fields must be added to `TEXT_FIELDS` (whitelist) and loaded on demand via the field loader, never embedded in the edit-screen HTML.
4. Link to the memory editor only through the `presshub_ai_memory_editor_url` filter.


---

## 🧠 Memory Editor Rules (Issue #137)

1. Every memory mutation from the editor UI goes through `PressHub_AI_Memory_Store` (`update_content`, `reset_to_generated`, `set_status`). Never write to the memory tables from `PressHub_AI_Memory_Editor`, otherwise validation, stale propagation and audit logging are bypassed.
2. Story text is model/editor content: escape it in PHP and insert it in JS with `.text()`/`.val()`, never as HTML.
3. Every endpoint checks `check_ajax_referer( 'presshub_ai_nonce', 'nonce' )` **and** `edit_others_posts`. Do not pre-validate values in the controller (e.g. story status); let the store return the `WP_Error`.
4. Rollup actions (#136) stay hidden unless `PressHub_AI_Memory_Editor::rollup_actions_available()` is true.

---

## 🛡️ Daily Briefing Hub Role & Capability Gating

> **The Daily Briefing Hub orchestrates pipeline operations across news harvesting, editorial curation, podcast script generation, and audio synthesis. It must remain accessible only to Editors and Administrators (`edit_others_posts`), never simple authors (`edit_posts`).**

1. **Required Capability (`edit_others_posts`)**:
   - The admin menu registration (`PressHub_AI_Briefing_Admin::add_admin_menu()`) must enforce `edit_others_posts` (via `PressHub_AI_Briefing_Admin::capability()`, filterable via `presshub_ai_briefing_cap`).
   - The page renderer (`render_hub_page()`) and asset enqueuer (`enqueue_assets()`) must guard execution with `current_user_can( self::capability() )` and call `wp_die()` / return immediately if the user lacks the capability.
2. **AJAX Capability Gating**:
   - All Daily Briefing Hub AJAX endpoints (`presshub_ai_briefing_*`) in `PressHub_AI_Ajax_Handlers` must verify `$this->briefing_capability()`, which defaults to `edit_others_posts` (delegating to `PressHub_AI_Briefing_Admin::capability()`).
   - Simple authors holding only `edit_posts` must receive `wp_send_json_error( __( 'Permission denied.', 'presshub-ai-editor' ) )`.

---

## 🖼️ Featured Image Pools & Media Library Picker Guidelines

> **Featured images for daily briefing posts and podcasts must be configured via dedicated, edition-aware pools and managed through an interactive Media Library picker UI.**

1. **Edition-Aware Pools**:
   - `presshub_ai_briefing_featured_image_ids_morning`: Featured image pool for Morning daily briefing and podcast posts.
   - `presshub_ai_briefing_featured_image_ids_noon`: Featured image pool for Noon updates.
   - The old single pool `presshub_ai_briefing_featured_image_ids` is gone: settings clean-up 3 (#309 E1) copied it into an empty Morning pool.
2. **Resolution & Fallback Precedence**:
   - For Noon edition: `presshub_ai_briefing_featured_image_ids_noon` -> `presshub_ai_briefing_featured_image_ids_morning`.
   - For Morning edition (or unassigned): `presshub_ai_briefing_featured_image_ids_morning`.
   - Resolution must always be executed via `PressHub_AI_Settings_Storage::get_briefing_featured_image_ids( $edition )` or `PressHub_AI_Settings_Storage::get_random_briefing_featured_image_id( $edition )`.
3. **Interactive Media Library Picker UI**:
   - Media pickers must utilize `wp.media` frames rather than requiring manual numeric ID input.
   - Visual cards must display attachment thumbnail previews, `#ID` badges, individual removal buttons (`&times;`), and a "Clear All" action.
   - Form modifications must synchronize with the hidden comma-separated ID input, trigger change events, and integrate with dirty-state tracking (`updateTabDirtyState`).
4. **Same-Day Collision Avoidance**:
   - When multiple briefing/podcast posts are generated on the same date (e.g. Morning Text Briefing, Morning Podcast, Noon Text Briefing, Noon Podcast), the system prevents duplicate featured images between them when alternative images exist in the pool.
   - Look up used image IDs on that date via `PressHub_AI_Settings_Storage::get_used_briefing_thumbnail_ids_for_date( $date, $post_id )` and pass as `$exclude_ids` to `PressHub_AI_Settings_Storage::get_random_briefing_featured_image_id( $edition, $exclude_ids )`.
   - If the pool is exhausted (all IDs in the pool have been assigned), gracefully fall back to the full pool rather than failing or returning 0.
5. **Podcast Dialogue Script & Excerpt Invariants**:
   - Audio podcast posts must exclusively render the WordPress audio block (`wp:audio`) in `post_content`.
   - Spoken scripts are stored in post meta `_presshub_podcast_script` and displayed in the editor metabox for review and one-click regeneration.
   - `post_excerpt` in the database is kept empty (`''`) when `include_text` is off (0) to prevent dialogue leaks.
   - `PressHub_AI_Audio_Synthesizer::filter_podcast_excerpt` hooks into `get_the_excerpt` to ensure that neither new nor legacy podcast posts expose their dialogue scripts on front-page article cards or archives.
   - Morning Podcast Title Prefix (`presshub_ai_briefing_podcast_title_prefix`, default `"Πρωινό Podcast Ενημέρωσης - "`) and Noon Podcast Title Prefix (`presshub_ai_briefing_noon_podcast_title_prefix`, default `"Μεσημβρινό Podcast Ενημέρωσης - "`) are separate Settings-First options.

6. **AI Featured Image Generation & Studio Engine Guidelines**:
   - Master option `presshub_ai_image_feature_enabled` (0/1) under **PressHub → Settings → Writing & QA → Featured images** (`section=writing-qa#featured-images`). The image prompt and image generation providers are rows of **AI models**.
   - Dedicated prompt analysis module (`image_prompt`) loads external prompt asset `assets/prompts/article_image_analysis_prompt.txt` to enforce editorial photojournalism realism, 35mm photography look, authentic textures, and strict prohibition of rendered typography/text.
   - Dedicated image generation module (`image_generation`) routes to Google Gemini or OpenAI. The synthesis model is resolved directly from the chosen provider's configured `default_model` in `PressHub_AI_Provider_Store` (e.g. `gemini-3.1-flash-image` or `dall-e-3`), with no redundant module-level override field in settings per Clean Slate Architecture.
   - Image sources for Daily Briefing Hub (`presshub_ai_briefing_featured_image_source`) and Podcasts (`presshub_ai_briefing_podcast_featured_image_source`) can be configured to either `"pool"` or `"auto_generate"`.
   - When configured for `"auto_generate"`, both `PressHub_AI_News_Curator` and `PressHub_AI_Audio_Synthesizer` synthesize an authentic editorial featured image from article content and dialogue script, sideload it into the Media Library, and assign it as the post thumbnail.
   - If image generation fails (due to provider downtime or quota), execution must never halt; the pipeline automatically falls back to the edition's Featured Image Pool.
   - Post edit screens include the **"AI Featured Image Studio"** metabox allowing editors to draft a prompt, tweak it in an editable textarea, synthesize/regenerate an image, and assign it as the post's featured image.
   - Studio prompt templates (`PressHub_AI_Image_Prompt_Templates`) are offered wherever the studio drafts an image: the metabox picker, and the five automatic post types (morning and noon briefing, morning and noon podcast, Trending in Cyprus) through `PressHub_AI_Settings_Storage::auto_image_template_options()`, edited in one table in Writing & QA → Featured images → Automatic images (their image sources stay in Daily Briefing → Publishing and Social listening → Trending, shown read-only in the table). Read a chosen template with `resolve()`, never `get()` plus your own fallback. The templates are managed in Settings → Writing & QA → Featured images (a store editor, not registry settings); a new place that picks a template adds its option to `usage_options()` so the template cannot be deleted while it is used. Tests: `ImagePromptTemplatesTest.php`, `FeaturedImageGeneratorTest.php`.
   - All image feature changes must be verified against `tests/FeaturedImageGeneratorTest.php` and the full test suite.

7. **Audio Synthesis Resilience & Cron Exception Safety**:
   - **Method Signature & Smart Parameter Shifting**: `PressHub_AI_Audio_Synthesizer::synthesize_podcast( string $date = '', ?string $custom_script = '', $edition_or_client = 'morning', ?PressHub_AI_API_Client $api_client = null, int $existing_post_id = 0 )` accepts nullable `$custom_script` and automatically shifts if a caller supplies an edition string as the second argument (`$synthesizer->synthesize_podcast($date, 'noon')`).
   - **Try/Catch Enclosure**: Both morning and noon briefing cron callbacks in `presshub-ai-editor.php` must wrap audio podcast synthesis in `try / catch (\Throwable $t)` blocks and log exceptions to `PressHub_AI_Logger::error()` so that errors during synthesis never crash the cron runner.
   - **Dynamic UI Mount**: In `assets/briefing-admin.js`, if the audio player DOM element was not present on page load, AJAX synthesis completion dynamically mounts the player and hides the empty card text without requiring a page reload.

8. **AI Co-Author & Editorial Review Source Material Limits**:
   - **Settings-First Option**: `presshub_ai_coauthor_max_source_chars` controls the maximum permitted character length for source material pasted into the AI Co-Author story drafting tool.
   - **Storage Accessor & Clamping**: `PressHub_AI_Settings_Storage::get_coauthor_max_source_chars()` returns an integer default of `200000` (200,000 characters), sanitized via `sanitize_coauthor_max_source_chars()` within safe bounds of 1,000 to 1,000,000 characters.
   - **Admin Settings UI**: Rendered under **PressHub → Settings → Writing & QA → Drafting** (`section=writing-qa#drafting`).
   - **Dynamic Server Validation & Localized Feedback**: Enforced in `PressHub_AI_Ajax_Handlers::generate_draft()`. If exceeded, execution halts immediately with a localized error string formatted using `number_format_i18n()` indicating the active character limit.
   - **Client-Side Attribute Alignment**: In `PressHub_AI_Metaboxes::render_metabox()`, the `#presshub_ai_source_material` textarea dynamically sets its `maxlength` attribute based on the active storage option.

9. **Social Metadata & Document Title Optimization**:
   - **Settings-First Options**: `presshub_ai_social_meta_enabled` (master toggle, default: 1) and `presshub_ai_social_meta_all_posts` (scope toggle, default: 1) under **PressHub → Settings → Site & system → Link previews**.
   - **Universal Post Recognition**: `PressHub_AI_Social_Meta::is_presshub_post()` validates briefing posts, podcasts, AI Co-Authored posts (`_presshub_ai_coauthored`), editorial scorecards (`_presshub_ai_scorecard`), and AI Featured Image prompts (`_presshub_ai_image_prompt`).
   - **Multi-Tier Image Fallback**: Resolves social card images via featured image thumbnail -> first `<img>` inside post content -> edition pool -> site icon.
   - **Title Truncation Invariant**: `optimize_document_title_parts()` caps combined document title + site name to <= 60 characters with ellipsis (`…`) across all active single posts.

---

## 📋 GitHub Issue Tracking Protocol & Best Practices

All bugs, regressions, edge cases, and feature tasks identified during development or debugging **must** follow this rigorous investigation and GitHub issue tracking lifecycle.

### 1. Pre-Issue Investigation Protocol

Before creating any GitHub issue, thoroughly examine the problem in the local development environment.
The full procedure is described in **🔬 Logging-First Investigation Protocol** above; this
section summarizes the minimum that every issue body must demonstrate.

1. **Reproduce & Isolate**: Run the relevant test suite, trigger the AJAX/REST endpoint, or reproduce the issue in WordPress admin (`http://127.0.0.1:8888`).
2. **Collect Evidence** (one excerpt per active logging layer — not just the one that proves your theory):
   - **Layer 1 (PressHub structured log)**: `php dev-env/scripts/tail-logs.php --level=ERROR --search="<symptom-keyword>"`
   - **Layer 2 (LLM token log)**: `php dev-env/scripts/view-token-logs.php --status=error` (then `--detail=<id>` for the relevant row)
   - **Layer 3 (settings audit log)** — only if the issue involves persisted settings or providers:
     `php dev-env/scripts/query-db.php "SELECT created_at, event_type, entity_type, details FROM wp_presshub_ai_audit_log ORDER BY id DESC LIMIT 20"`
   - **Layer 4 (WP debug.log)**: `php dev-env/scripts/tail-logs.php --source=wp --search="<symptom-keyword>"`
   - **Direct SQL** for state verification: `php dev-env/scripts/query-db.php "SELECT …"`
3. **Identify Root Cause**: Pinpoint the exact file, class, function, or SQL query responsible. **Quote a log line from the reproduction** as the empirical anchor in the `🔬 Root Cause Analysis` section — never open an issue with a purely speculative root cause.
4. **Attach log excerpts** to the `🔍 Reproduction & Evidence` section of the issue body inside fenced blocks, tagged with which layer they came from.
5. **Line-number drift between issue body and current source**: Issue bodies cite line numbers that matched the file at the time the issue was filed. After any commit touches that file, the line numbers shift. Always re-locate the exact code in the **current** file via `grep_search` or `view_file` before editing — issue bodies are authoritative on intent, not on line numbers. When opening a PR, explicitly state in the description when the cited line numbers have shifted.

### 2. Issue Categorization & Severity Taxonomy

Every GitHub issue **must** be tagged with appropriate labels across three dimensions:

| Dimension | Label | Criteria |
| :--- | :--- | :--- |
| **Type / Category** | `bug` | Defects, runtime crashes, regressions, or unexpected behaviors |
| | `enhancement` | New features or improvements to existing capabilities |
| | `security` | Security vulnerabilities, authorization checks, secret leak vectors |
| | `performance` | Latency issues, unindexed DB queries, memory bloat |
| | `refactor` | Code modernization or cleanup without changing external behavior |
| | `documentation` | Docs, README, or AGENTS.md updates |
| **Severity** | `severity:critical` | Fatal errors (500s/white screen), data corruption, data loss, security exploits |
| | `severity:high` | Major functionality broken (e.g. LLM calls completely failing, DB token table unreachable) |
| | `severity:medium` | Moderate defect with workaround; UI glitch impeding editorial workflow |
| | `severity:low` | Minor cosmetic issue, notice/deprecation warnings, typo |
| **Component** | `component:editor` | Gutenberg editor, sidebar, chat UI, metaboxes |
| | `component:api-client`| LLM API client adapters (OpenAI, Anthropic, Gemini, Groq) |
| | `component:logger` | Token logger, structured logger, DB logging tables |
| | `component:settings` | Admin settings page, provider store, preset store |
| | `component:workflow` | Editorial workflow, audio synthesis, podcast producer, deep research |

---

### 3. Creating Structured GitHub Issues
Use standard conventional titles (`type(scope): description`) and apply all 3 taxonomic labels:

```bash
gh issue create \
  --title "bug(component): Concise summary of the issue" \
  --label "bug,severity:high,component:api-client" \
  --body "### 📝 Summary
Clear explanation of what is failing and why.

### 📍 Impacted Files & Components
- \`presshub-ai-editor/includes/class-xyz.php\` (\`Class_Name::method_name()\`)

### 🔍 Reproduction & Evidence
**Steps to Reproduce:**
1. Step 1
2. Step 2

**Debug Logs / DB Excerpts:**
\`\`\`
[Excerpt from tail-logs.php or view-token-logs.php]
\`\`\`

### 🔬 Root Cause Analysis
Technical explanation of why the failure occurs.

### 💡 Proposed Solution
Concrete implementation plan or proposed code changes.

### 🔗 Related Issues & Dependencies
- Relates to #X
- Blocked by #Y"
```

### 4. Issue Linking & Relationship Best Practices
- **Cross-Referencing**: When filing an issue related to, caused by, or resolving another issue, explicitly reference `#<id>` in the body or via comment:
  ```bash
  gh issue comment <id> --body "Relates to #<other-id>: shares common root cause in rate-limiter."
  ```
- **Duplicate / Superseded**: If an issue replaces another:
  ```bash
  gh issue close <old-id> --comment "Superseded by #<new-id>."
  ```
- **Resolving in Commits & PRs**: Use GitHub closing keywords in commit messages and PR descriptions:
  - `Fixes #12` / `Closes #12` / `Resolves #12`

### 5. Verification & Closing Protocol
An issue may **only** be closed when the fix is fully verified:
1. Live WordPress integration tests pass: `php dev-env/scripts/run-integration-tests.php`
2. Plugin unit test suite passes: `php presshub-ai-editor/tests/run-all-tests.php`
3. Verified via local dev server / logs that the bug no longer occurs.
4. Close with verification summary:
   ```bash
   gh issue close <issue-number> --comment "Fixed and verified in local dev environment. All unit tests and live integration tests passed cleanly."
   ```

---

## 🔄 Complete Software Development Life Cycle (SDLC) & Git Workflow

All bug fixes, enhancements, and features **must** follow this structured end-to-end SDLC from issue creation to main branch merge:

```dot
digraph SDLC {
    "1. GitHub Issue" [shape=box];
    "2. Branch from main" [shape=box];
    "3. Local Dev & TDD" [shape=box];
    "4. Local Verification Suite" [shape=box];
    "5. Commit & Push" [shape=box];
    "6. Open Pull Request (gh pr)" [shape=box];
    "7. CI Checks (GitHub Actions)" [shape=diamond];
    "8. Merge to main (gh pr merge)" [shape=box];
    "9. Issue Auto-Closed & Sync" [shape=doublecircle];

    "1. GitHub Issue" -> "2. Branch from main";
    "2. Branch from main" -> "3. Local Dev & TDD";
    "3. Local Dev & TDD" -> "4. Local Verification Suite";
    "4. Local Verification Suite" -> "5. Commit & Push";
    "5. Commit & Push" -> "6. Open Pull Request (gh pr)";
    "6. Open Pull Request (gh pr)" -> "7. CI Checks (GitHub Actions)";
    "7. CI Checks (GitHub Actions)" -> "3. Local Dev & TDD" [label="failed"];
    "7. CI Checks (GitHub Actions)" -> "8. Merge to main (gh pr merge)" [label="passed"];
    "8. Merge to main (gh pr merge)" -> "9. Issue Auto-Closed & Sync";
}
```

---

### Step 1: Issue Selection & Branch Creation

1. Inspect open issues and select the target issue ID:
   ```bash
   gh issue list --state open
   gh issue view <issue-id>
   ```

2. Always branch off the latest `main` branch:
   ```bash
   git checkout main
   git pull origin main
   git checkout -b <type>/issue-<id>-<short-description>
   ```
   *Branch Naming Examples:*
   - `fix/issue-1-fresh-install-provider-defaults`
   - `feat/issue-2-dynamic-model-discovery`
   - `fix/issue-3-max-tokens-truncation`
   - `feat/issue-6-news-source-manager`

> [!NOTE]
> **Live Junction Behavior during Branch Switching:**
> The directory junction `dev-env/wordpress/wp-content/plugins/presshub-ai-editor` dynamically reflects whatever branch is currently checked out in git. Switching branches automatically updates the plugin inside WordPress with zero manual re-linking or copy commands.

---

### Step 2: Implementation & Local TDD Cycle

1. **Write or Update Tests First**:
   - Add/update unit test file in `presshub-ai-editor/tests/*Test.php`.
   - Add integration test cases in `dev-env/scripts/run-integration-tests.php` if new database tables, options, or REST/AJAX endpoints are introduced.

2. **Implement Code Changes**:
   - Edit PHP/JS/CSS files in `presshub-ai-editor/` or TypeScript in `presshub-workflow/`.
   - Ensure clean coding standards, proper docstrings, and escaping (`esc_html`, `esc_attr`, `sanitize_text_field`).

3. **Verify Locally against Dev Environment** (mandatory; see also **🔬 Logging-First Investigation Protocol**):
   - **Before triggering the action**, start `php dev-env/scripts/tail-logs.php --follow` in a separate terminal so the log lines from your reproduction are captured in time order.
   - **After triggering the action**, verify in the same terminal that the expected log lines appeared at the expected levels, and that no unrelated WARNING/ERROR was emitted by collateral code paths.
   - Cross-check via `php dev-env/scripts/view-token-logs.php --status=error` and `php dev-env/scripts/query-db.php "SELECT … FROM wp_presshub_ai_audit_log …"` when the change touches LLM calls or persisted settings.
   - Test UI in WordPress Admin: `http://127.0.0.1:8888/wp-admin/`
   - Capture screenshots for any modified UI views.
   - **Save the relevant log excerpts** to paste into the PR description under a "🪵 Log Evidence" section.

#### Scope expansion beyond an issue's literal list
When `replace_file_content` with `AllowMultiple=true` (or any other auto-expanding tool) matches more sites than the issue body explicitly enumerated:
1. **Verify** each additional match is the same defect (byte-identical or semantically identical pattern).
2. **Verify** the additional sites are required to actually resolve the bug, not just convenient to bundle.
3. **Disclose** the expansion explicitly in the PR body under a "Scope note" or similar heading, citing the additional sites and the reason for inclusion.
4. **Never** silently expand scope beyond what an issue cites without disclosure.

---

### Step 3: Mandatory Pre-Commit Verification Gate

Before committing, you **MUST** run all verification test suites and ensure a 100% clean pass rate:

```bash
# 1. Plugin Unit Tests (All 80 test suites)
php presshub-ai-editor/tests/run-all-tests.php

# 2. Live WordPress Integration Tests
php dev-env/scripts/run-integration-tests.php

# 3. Workflow TypeScript Tests (if touching workflow / MCP)
cd presshub-workflow && npm test && npx tsc --noEmit && cd ..

# 4. PHP Syntax Lint
php -l presshub-ai-editor/presshub-ai-editor.php
php -l presshub-ai-editor/includes/<modified-files>.php
```

---

### Step 4: Conventional Commits

Commit changes with conventional commit messages explicitly referencing the issue number:

```bash
git add presshub-ai-editor/ includes/ ...
git commit -m "fix(settings): prevent pre-populating active providers on clean install (Fixes #1)"
```

---

### Step 5: Push Branch & Open Pull Request (`gh pr create`)

1. Push your branch to GitHub:
   ```bash
   git push -u origin <branch-name>
   ```

2. Create a Pull Request linking the issue with closing keywords:
   ```bash
   gh pr create \
     --title "fix(settings): prevent pre-populating active providers on fresh install" \
     --base main \
     --body "### 📝 Summary
   Prevents \`PressHub_AI_Provider_Store::migrate_legacy_options()\` from seeding active default providers when no legacy options exist on a clean install.

   ### 🧪 Verification
   - [x] \`php presshub-ai-editor/tests/run-all-tests.php\` passed (100%)
   - [x] \`php dev-env/scripts/run-integration-tests.php\` passed (100%)
   - [x] Verified clean state in local dev environment
   - [x] Visual inspection and screenshots verified (if UI touched)

   Closes #1"
   ```

3. Monitor GitHub Actions CI workflow:
   ```bash
   gh pr checks
   gh run list --limit 3
   ```

---

### Step 6: Merge Pull Request into `main` (`gh pr merge`)

1. Once CI checks pass and the PR is approved, merge the PR into `main` using squash:
   ```bash
   gh pr merge <pr-number> --squash
   ```

> [!NOTE]
> **Remote Branch Retention Policy:**
> Do not pass `--delete-branch`. Remote branches (`feat/*`, `fix/*`, `docs/*`) are intentionally preserved on `origin` to maintain permanent historical audit trails and linkable references for previous issues, PRs, and commit histories.

2. Verify that GitHub automatically closes the corresponding issue via the closing keyword (`Closes #<id>` / `Fixes #<id>`).

---

### Step 7: Local Sync & Post-Merge Verification

1. Checkout `main` and pull the latest merged code:
   ```bash
   git checkout main
   git pull origin main
   ```

2. Run the live integration test suite against the updated `main` branch to guarantee environment stability:
   ```bash
   php dev-env/scripts/run-integration-tests.php
   ```

---

### Step 8: Version Bump & Release Tagging (`git tag`)

**Always bump the version and push a new release tag immediately after merging a PR to `main`:**

1. Bump the version in `presshub-ai-editor/presshub-ai-editor.php` (both the header `Version:` and `PRESSHUB_AI_VERSION` constant).
2. Commit with conventional message:
   ```bash
   git add presshub-ai-editor/presshub-ai-editor.php
   git commit -m "chore(release): bump version to <version>"
   ```
3. Tag the release and push both the commit and tag to `origin`:
   ```bash
   git tag v<version>
   git push origin main
   git push origin v<version>
   ```

---

## 🪟 Windows / PowerShell Quoting & Tooling Discipline

PressHub development runs on Windows PowerShell. The following pitfalls
recur and must be avoided:

1. **Never chain commands with `&&` / `||` / `;` in `run_command`.** PowerShell parses these as separate statements and rejects them with `The token '&&' is not a valid statement separator`. Run one command per `run_command` invocation, or write a `.ps1` script file via `write_to_file` and invoke it.
2. **Never use Bash-isms (`grep`, `sed`, `awk`, `cat`, `&&`, `$VAR`).** Use PowerShell-native equivalents: `Select-String`, `Get-Content`, `Set-Content`, `Where-Object`, `ForEach-Object`, etc.
3. **Never pass PHP / shell scripts with `$variable` references through `php -r "..."`.** The `$` is expanded by PowerShell *before* PHP sees the source, producing a `PHP Parse error: syntax error, unexpected token '\\'`. Write the script to a scratch file under `<appDataDir>/brain/<conversation-id>/scratch/` and invoke it as `php <scratch-file>.php`.
4. **Long / multi-line / multi-paragraph strings to CLI tools must be passed via `--body-file <path>` or stdin pipe (`-c -`), not as inline `-c "..."`.** PowerShell splits long quoted arguments at whitespace. The `--body-file` and stdin-pipe patterns both work; inline does not.
5. **`gh issue close` accepts `-c <comment>` (not `--comment-file`).** For multi-line comments, pipe the file via stdin: `Get-Content -Raw file.md | gh issue close N -c -`.
6. **`gh pr create` accepts `--body-file <path>`.** Always use this for PR bodies longer than a few lines.

---

## 🐙 GitHub CLI (`gh`) Reference

```bash
# Issues Management
gh issue list                     # List open issues
gh issue list --state all         # List all issues (open + closed)
gh issue view <id>                # View issue details & comments
gh issue create                   # Create a new issue (interactive or with flags)
gh issue comment <id> --body "…"  # Add a comment or cross-reference
gh issue close <id> --comment "…" # Close issue with closing comment
gh issue reopen <id>              # Reopen an issue

# CI & Actions Workflows
gh run list --limit 5             # View recent workflow runs
gh run view <run-id> --log-failed # Inspect failed CI run logs

# Pull Requests & Releases
gh pr list                        # List pull requests
gh pr view <id>                   # View PR details
gh pr checks <id>                 # Check status of PR CI checks
gh pr merge <id> --squash         # Merge PR into main branch
```

---

## 🐦 Social Copy & Twitter/X Length Standards

1. **Twitter URL Character Standard (`t.co`)**:
   - Twitter/X automatically shortens all URLs to a `t.co` wrapper that counts as exactly **23 characters**, regardless of how long the raw or percent-encoded URL string is (e.g. 200+ char Greek permalinks).
   - In `PressHub_Social_AI_Copywriter`:
     - Use `get_twitter_effective_length( $text )` to calculate length against Twitter's limit.
     - When truncating in `truncate_twitter_text( $text, $max_chars, $url )`, never subtract raw `$url_len` directly from `$max_chars`. Subtract `23` for the URL to avoid chopping Greek editorial copy down to 30–50 characters.
2. **Explicit AI Generation Gating (`$force_ai`)**:
   - The queue table **"Regen AI"** button and metabox generator must always pass `$force_ai = true` to `PressHub_Social_AI_Copywriter::generate_for_post()` so that user-initiated AI actions bypass static template substitution even if the site-wide default `copy_mode` is set to `'template'`.
3. **Dialogue & Podcast Transcript Ingestion**:
   - For podcast/briefing posts or whenever `post_content` is short (< 300 characters, e.g. player shortcodes), `build_article_data()` must look up dialogue transcripts in `_presshub_podcast_script` or snapshot files (`podcast-script.txt`), stripping speaker tags and topic markers to provide full editorial context into `{content}` and `{excerpt}`.
4. **Twitter/X Automation Reliability, Anti-Duplicate Gating & Session Invalidation**:
   - **Keyboard-First Fast-Path & Exact Button Targeting**: `postTwitter` executes a fast-path keyboard shortcut submission (`ControlOrMeta+Enter`) inside the composer `<textarea>`, which immediately triggers native client submission and detaches the modal without vulnerability to DOM button layout changes, backdrop overlays, or cookie banners. When falling back to button clicking, it queries the exact ARIA button (`getByRole('button', { name: /^Post$/i, exact: true })`) and explicitly filters out header menu triggers (`New Post`) and sidebar navigation buttons (`[data-testid="SideNav_NewTweet_Button"]`).
   - **Escape Key Avoidance & Accurate Modal Evaluation**: Never send `Escape` key events in `postTwitter()`. On Twitter/X's `/compose/post` modal (`div[data-slot="xds-modal-surface"]`), pressing `Escape` triggers X's "Save post? You can save this to send later from your drafts. [Discard] [Save]" modal dialog which unfocuses the composer and traps automated submission. Allow React Virtual DOM to settle with `await page.waitForTimeout(500)`. Wait for `textarea` to become visible before evaluating `isModal` and `modalSurface`, ensuring accurate modal scoping and detached-dialog verification.
   - **Responsive Portal & Native Textarea Selectors**: Twitter/X migrated its web composer to Tailwind/Base UI portal dialogs (`div[data-slot="xds-modal-surface"]`) with native `<textarea placeholder="What's happening?">` and standard `<button>Post</button>`, deprecating `data-testid="tweetTextarea_0"` and `data-testid="tweetButton"`. Locators filter specifically for dialogs containing the composer (`.filter({ has: page.locator('textarea, [contenteditable="true"], [data-testid="tweetTextarea_0"]') })`) to avoid targeting preceding dialogs (onboarding or cookie prompts), preventing backdrop pointer interception, and log warnings if initial focus or force-click fails.
   - **Cookie Overlay Neutralization**: Twitter/X renders a fixed bottom cookie overlay (`Did someone say … cookies?`, `div[style*="bottom: 0px"]`) that intercepts pointer events on the compose dialog's `tweetButton`. `dismissTwitterCookies()` neutralizes these overlays by applying `display: none` and `pointerEvents: none` without triggering page navigation or compose dialog dismissal.
   - **Single-Click Anti-Duplicate Submission Gating**: The worker strictly gates fallback native DOM mouse/click event dispatch behind `if (!clicked)`. When Playwright's click on `tweetButton` succeeds, no redundant event cycle or secondary click is triggered, completely eliminating duplicate/double tweet submissions.
   - **Login Redirect Detection & Dynamic Session Invalidation**: When Twitter's session cookies expire or are revoked, Twitter redirects to `/i/jf/onboarding/web?redirect_after_login=...&mode=login` or displays login modal prompts. `postTwitter` immediately detects these onboarding/login routes, calls `markSessionInvalid('twitter')`, reports `twitter: false` to WordPress to stop claiming jobs for unauthenticated sessions, and throws a clear actionable error prompting re-authentication via `npm run login -- twitter`.
   - **Zero-Silent-Fallback**: Never generate synthetic or dummy tweet IDs (`tw-${Date.now()}`) when a post fails or toast status URL is missed. If the toast link is missed, perform a profile timeline lookup (`https://x.com/${username}`) matching article text or permalink. If neither succeeds, throw a loud, descriptive error.
   - **Timeline Match Freshness Gate**: A profile-timeline match is only accepted if the tweet was created by *this* submission. The creation time is decoded from the status ID (snowflake: `floor(id / 2^22) + 1288834974657` ms, via `getTwitterSnowflakeTimestampMs()`), and candidates older than `submitStartedAt - TWITTER_TIMELINE_MAX_CLOCK_SKEW_MS` (60s) are rejected with a `WARN` log. An empty text snippet (copy with no letters or digits in its first 30 characters) never counts as a match. This prevents an earlier attempt's tweet, a pinned tweet, or a previous post with the same opening words from being reported as published. Test fixtures must build timeline status IDs with `makeTwitterSnowflakeId(Date.now())`.
   - **Mandatory Post-Confirmation Loading**: After obtaining the candidate `tweetUrl`, the worker must navigate directly to the tweet (`page.goto(tweetUrl)`), verify that `<article data-testid="tweet">` or a standard `<article>` containing an anchor linking to `/status/${tweetId}` is rendered and visible, and confirm that the page contains no error notices ("This Post doesn’t exist", "unavailable", "Something went wrong"). Only upon successful post confirmation can the job be reported as published.
5. **TikTok Narration for Text-Only Articles (`PressHub_Social_TikTok_Narrator`)**:
   - When the worker claims a TikTok job with no `audio_url` (no `_presshub_audio_url` meta and no inline `<audio>`), `handle_claim()` calls `attach_narration()`, which synthesizes a Gemini TTS voice-over and sets `audio_url`, so the worker's video generator produces a spoken video instead of a silent 10s card.
   - Spoken text: the TikTok copy minus hashtags, emojis, URLs and any sentence mentioning `presshub.cy` (the copy's own CTA), then the outro from `presshub_social_tiktok_narration_outro` (default `Για το πλήρες άρθρο, επισκεφθείτε το presshub.cy`). Never read the site name twice.
   - Settings-First: `presshub_social_tiktok_narration_enabled` (default on), `presshub_social_tiktok_narration_outro`, `presshub_social_tiktok_narration_voice` (empty = Daily Briefing Presenter 1 voice, logged at INFO) under **PressHub → Settings → Social publishing → Images & video**.
   - TikTok shorts (`PressHub_Social_TikTok_Shorts`): `presshub_social_tiktok_shorts_enabled` (default off), `presshub_social_tiktok_shorts_count` (1–5, default 3), `presshub_social_tiktok_shorts_spacing_minutes` (0–720, default 180), `presshub_social_tiktok_shorts_max_words` (60–250, default 130) and `presshub_social_tiktok_shorts_images` (0–4, default 3; AI story images per short, 0 = branded background), `presshub_social_tiktok_shorts_caption_words` (40–300, default 120; length of the post text summary, `{caption_words}`), the narration settings `presshub_social_tiktok_shorts_narrators` (1–2, default 1; fills `{speakers}`, independent of the Daily Briefing host count; consecutive lines of the same narrator are read in one TTS call), `presshub_social_tiktok_shorts_voice_1` (default `Puck`) and `presshub_social_tiktok_shorts_voice_2` (default empty; empty uses the Daily Briefing presenter voice of the same number, and a voice for the other TTS engine is replaced by it with a warning) and `presshub_social_tiktok_shorts_voice_speed` (70–150 %, default 110), and the background music settings `presshub_social_tiktok_shorts_music_enabled` (default off), `presshub_social_tiktok_shorts_music_volume` (0–60 %, default 15), `presshub_social_tiktok_shorts_music_tracks` (1–5 per mood, default 2), the Music Tracks library with Generate Music Tracks / Replace All Tracks (`PressHub_Social_TikTok_Music`, AJAX `presshub_social_generate_music_track`) in the same section, and the music model `presshub_social_tiktok_shorts_music_model` (default `lyria-3-clip-preview`) in the Music row of **AI models** (`section=ai-models#model-music`); the prompts `presshub_social_prompt_tiktok_shorts` ("TikTok Shorts: Script Prompt", asset `social_tiktok_shorts.txt`) and `presshub_social_prompt_tiktok_shorts_image_style` ("TikTok Shorts: Image Prompt", asset `social_tiktok_shorts_image_style.txt`, `{description}` placeholder) `presshub_social_prompt_tiktok_shorts_image_moods` ("TikTok Shorts: Image Styles per Mood", asset `social_tiktok_shorts_image_moods.txt`, `mood: style` lines; moods without a line use the Image Prompt) and `presshub_social_prompt_tiktok_shorts_tts_style` ("TikTok Shorts: Narration Style", asset `social_tiktok_shorts_tts_style.txt`, sent to the TTS as the delivery instruction; empty uses the Daily Briefing style) and `presshub_social_prompt_tiktok_shorts_music` ("TikTok Shorts: Music Prompts", asset `social_tiktok_shorts_music.txt`, one `mood: prompt` line per mood; the moods fill `{moods}` in the Script Prompt, plus `none`) under **PressHub → Settings → Social publishing → Shorts & Reels** (the caption prompts under **Post copy**). The per-platform prompts are labelled "<Platform> Caption Prompt"; the TikTok one writes captions for normal TikTok posts only, not shorts. Every prompt description names where each placeholder's value comes from. When the default prompt changes, add the old default's hash to `PressHub_Social_Settings_Storage::LEGACY_TIKTOK_SHORTS_PROMPT_HASHES` so unedited copies are upgraded. The worker renders shorts in `presshub-social-worker/src/media/short-video.ts` (synced captions with libass and the bundled Inter fonts in `presshub-social-worker/assets/fonts`). "Render Test TikTok Shorts" (social metabox on a podcast post) runs the real pipeline and saves the videos in the worker's `output/tiktok-short-tests/` without posting. Tests in `presshub-ai-editor/tests/run-social-tests.php` (TikTok Shorts suite), `presshub-social-worker/tests/poller.test.ts` and `presshub-social-worker/tests/short-video.test.ts`.
   - Facebook Reels: `presshub_social_facebook_shorts_enabled` (default off, **Social publishing → Shorts & Reels → Where**) posts every short to the Facebook Page as a Reel too, queued after the usual Facebook link post (`PressHub_Social_Dispatcher::enqueue_facebook_shorts()`), with the short's own caption. Facebook and YouTube shorts (`PressHub_Social_TikTok_Shorts::EXTRA_PLATFORMS`) never fall back to a classic post. The worker posts the MP4 alone through `postFacebook()`, which waits for the upload (`waitForFacebookVideoReady()`).
   - Daily brief (2.82.0): `presshub_social_tiktok_shorts_format` (`brief` default, or `stories`) and `presshub_social_tiktok_brief_max_words` (150–380, default 300) under **Shorts & Reels → Script**, prompt `presshub_social_prompt_tiktok_brief` (asset `social_tiktok_brief.txt`). A podcast in brief mode gets one job per shorts platform with `metadata.tiktok_short.brief`; `run_prepare()` takes the format from the queued jobs, never the live setting. `parse_brief()` joins intro, stories and outro and records each story's spoken-word range (`stories[].from/to`, `words`); `brief_image_sequence()` turns that into one image URL per worker slot at claim time, so keep `WORKER_SLOT_SECONDS` and `WORKER_TAIL_SECONDS` in step with `SLOT_SECONDS` and the default `tailSeconds` in `presshub-social-worker/src/media/short-video.ts`. No photo slides for a brief, no Graph API Facebook Reel (90 s limit). Tests: Daily brief block in `run-social-tests.php`.
   - One shorts pipeline (2.83.0, worker 1.11.0): `PressHub_Social_Dispatcher::enqueue_shorts()` queues every platform's shorts from one story schedule (platforms 5 minutes apart, TikTok, Instagram, YouTube, Facebook; filter `presshub_social_shorts_platform_stagger_minutes`); add a shorts platform there, not in the dispatcher loop. The worker reuses one render per story (`src/media/short-cache.ts`, `output/short-cache/`, 24 h); keep the claim payload of a story identical across platforms (music via `story_seed()`), or it renders again. Tests: the "One story schedule" suite in `run-social-tests.php`, `tests/short-cache.test.ts`.
   - X video posts (2.86.0, worker 1.12.0): `presshub_social_twitter_shorts_enabled` (default off, **Social publishing → Shorts & Reels → Where**). An article's X post is its article short (classic image post as fallback); a podcast gets only its daily brief on X, after the link tweet; X shorts need the worker capability `twitter_video`; briefs over 140 s (filter `presshub_social_twitter_max_video_seconds`) are cancelled at claim. Tests: suite "X video posts" in `run-social-tests.php`, `waitForTwitterVideo` in `posters.test.ts`, X short tests in `poller.test.ts`.
   - Daily light story (2.100.0): `PressHub_Social_Light_Story` picks one story a day from the harvest's news (social posts left out, up to 200 at 300 characters; tier A feel-good, tier B good news about Cyprus) and, in a second call from the picked article's whole text, writes and publishes it as a post (category «Καλά Νέα», 2.106.1) whose article short gets the light story prompt block. Settings `presshub_social_light_story_enabled` (default off), `presshub_social_light_story_hour`, `presshub_social_light_story_category` (**Social publishing → Shorts & Reels → Daily light story**), prompts `presshub_social_prompt_light_story` (pick) and `presshub_social_prompt_light_story_write` (writing) (Shorts prompts), image template `presshub_ai_light_story_image_template` (Writing & QA → Featured images). Tests in `LightStoryTest.php`.
   - Shorts in other languages (2.96.0, worker 1.14.0): `presshub_social_shorts_languages` (en, tr; default none) and `presshub_social_shorts_language_delay_minutes` (default 30), **Social publishing → Shorts & Reels → Where**. `PressHub_Social_TikTok_Shorts::build_jobs()` adds a copy of every video short job per language (`metadata.tiktok_short.lang`, `language_jobs()`); `prepare_group()` translates the Greek plan short with `translate_short()` (cached in post meta `_presshub_short_translations`, action `social_short_translation`, prompt asset `social_short_translation.txt`), voices it with the language's voices (`presshub_ai_briefing_podcast_language_voices`) and reuses the Greek images. Claimed only by a worker with the `short_languages` capability. Never falls back to the classic post; skipped by `PressHub_Social_Story_Check::told()`. Tests in `run-social-tests.php`.
   - Digits in captions and pronunciation list (2.89.0): rule 7 of `social_tiktok_shorts.txt` / `social_tiktok_article_short.txt` (6 of `social_tiktok_brief.txt`) asks for digits; the 2.87 defaults are upgraded by hash (`LEGACY_TIKTOK_*_PROMPT_HASHES`, the article short got its own list). The script is the TTS input and the caption text, so never ask the AI to spell things out for the voice: add a line to the pronunciation list instead. `PressHub_AI_TTS_Pronunciations::apply()` runs inside `PressHub_AI_Audio_Synthesizer::synthesize_turn()` before the cache key (and in the speech test); new TTS paths that skip `synthesize_turn()` must call it too. The shorts audio hash includes the list when it is not empty. Tests: `TTSPronunciationsTest.php`.
   - YouTube story posts (2.88.0): `PressHub_Social_Dispatcher::enqueue_tiktok_story_posts()` takes the YouTube engine when YouTube gets the post's shorts and adds `PressHub_Social_TikTok_Shorts::youtube_story_post_jobs()`: one YouTube job per TikTok story post (same `index`/`count`/`story_post`, no `format`, so always a video), `shorts_stagger_minutes()` after it. Same `story_posts` prepare group, so one plan; audio and images shared by index. Tests: `run-social-tests.php` ("YouTube Shorts get the TikTok story posts").
   - TikTok podcast episode (2.98.0, worker 1.15.0): `PressHub_Social_REST_Controller::handle_claim()` sets `tiktok_episode` (from `PressHub_Social_YouTube::tiktok_episode_video()`, ungated by the YouTube enhanced setting) on the TikTok job of a podcast post's full audio. Worker: `poller.ts` TikTok branch renders it with `generateEpisodeVideo` and `orientation: 'portrait'` (`episode-video.ts`: `episodeCanvas()`, `episodeLayout()`, `fillsEpisodeFrame()`). Tests in `run-social-tests.php` (TikTok episode), `episode-video.test.ts` and `youtube.test.ts`.
   - Posting times (2.97.0): `PressHub_Social_Posting_Times` (`class-social-posting-times.php`). `PressHub_Social_Queue::enqueue()` passes every new pending job through `adjust()` unless the job data has `skip_posting_times` (set by `repost_as_new_job()`) or its metadata is a test render: `into_hours()` (posting hours `presshub_social_posting_hours_from` / `_until`, local hours, default 7 / 23, equal = off) and, on `GAP_PLATFORMS` (tiktok, instagram, youtube), the gap `presshub_social_posting_gap_minutes` (default 30, 0 off) against pending, processing and published jobs on the platform (`COALESCE(dispatched_at, scheduled_at)`). `build_story_post_jobs()` moves its last job with `evening_time()` (`presshub_social_evening_story_hour`, default 20; only from `EVENING_FROM_HOUR` 15 up to that hour; 15 or lower = off; skipped when that hour is outside the posting hours), before the YouTube copies are made. The TikTok full podcast is queued before the brief short, so a gap of half the Time Between Shorts or more slides the brief after it. Local time is `wp_timezone()`. `run-social-tests.php` turns all four off at the top and tests them in its "Posting times" suite; keep new schedule tests independent of them.
   - Digits in captions (2.99.1): the caption turns sent to the worker go through `PressHub_Social_TikTok_Shorts::caption_segments()` (shorts and brief, `attach_short()`), the slide texts through `digits()` (`attach_slides()`), and the episode timelines through `digits()` (`PressHub_Social_YouTube::build_episode_video()`, `PressHub_AI_Podcast_Translations` episode payload). The stored segments and the audio are never changed. `social_short_translation.txt` and `podcast/translate_script.txt` ask for digits. Tests: "on-screen captions show digits" in `run-social-tests.php`.
   - Digits in post text (2.91.0): `PressHub_AI_Number_Digits::apply()` (`includes/class-number-digits.php`) writes Greek spelled-out numbers as digits. It runs on AI social copy (`PressHub_Social_AI_Copywriter::generate_from_data()`, AI mode only) and on a short's caption and hook (`PressHub_Social_TikTok_Shorts::digits()`, at parse and again at claim for plans made before), never on the script (TTS input) or on copy an editor wrote. Below 10 only before a month, `τοις εκατό`, a decimal or a scale word; a run that is not exactly one number stays. The shorts/brief/article short prompts have a caption digits rule; the 2.89 defaults are in `LEGACY_TIKTOK_*_PROMPT_HASHES`. Tests: `NumberDigitsTest.php`.
   - Daily dossier (2.93.0): `DailyDossierTest.php`. Build, update with only new items, verbatim quote check, merge by key, social posts peeked without being marked used, triggers, and the brief, podcast and shorts blocks.
   - Gemini Flex (2.92.0): `GeminiFlexTest.php`. Flex is chosen per text task in AI models; never send `serviceTier` from a speech, image or music call, and keep the Standard retry so a task never fails because of Flex. Batch (`batchGenerateContent`, 24 h turnaround) is not used yet.
   - Cost voices and unlisted models (2.91.1): when Google publishes prices for a model priced through `PressHub_AI_Cost_Estimator::FAMILY_FALLBACK`, add it to `default_prices()` so it stops showing ≈.
   - Cost fixes (2.90.1): every Gemini token-log row, success or error, passes `usage_extras( 'gemini', $body )` so thinking tokens are priced; a new image or TTS provider needs its own branch in `PressHub_AI_Cost_Estimator::estimate()` (unknown TTS providers are unpriced).
   - Estimated cost (2.90.0): `PressHub_AI_Cost_Estimator` (`includes/class-cost-estimator.php`) prices token-log rows at read time; update `default_prices()` and `PRICES_AS_OF` when Google changes prices; a new AI call that bills differently (per image, per character, per clip) needs a branch in `estimate()`; Usage & logs renders `cost_by_action` / `cost_by_model` in `renderCostGroup()` (admin.js). Tests in `CostEstimatorTest.php`.
   - TTS model in generation records (2.89.2): `PressHub_AI_TTS_Call_Recorder::summarize()` / `summarize_record()` / `models_label()` read the models that spoke from `tts_calls` (fallback model wins, successful request calls counted per model, cache hits under `cached`, Google Cloud calls under "Google Cloud TTS" with their voice names as voices, tried models with `failed` when none succeeded, `partial` for a truncated log; stored through `stored_summary()`); podcast, short and narration finishers store them as `tts.models_used`; `PressHub_AI_Generation_Inspector::query_records()` reads `tts_json` for the list's TTS model column (`list_tts_model()`), overview and TTS tab add TTS model, voices and engine (`tts_used_rows()`). Tests: `TtsModelInRecordsTest.php`.
   - Fact checks not retold (2.89.1): "-2" copies of told URLs and fact-checker articles on reported checks are dropped as told (`is_told()`, `slug_base()`, `repeats_reported_fact_check()`, 7-day window); fact checks match only today's material, never the memory block (`PressHub_AI_Fact_Checks::without_memory()`). Tests: `PoolCleanerTest.php`, `FactChecksTest.php`.
   - No article told twice (2.87.3): `PressHub_AI_Pool_Cleaner::told_url_keys()` drops pool items linked from a brief or podcast published inside the age limit (reason `told`, filter `presshub_ai_pool_drop_told`); the fact-check prompt block says an already reported check is not news again. Tests: `PoolCleanerTest.php` ("told"), `FactChecksTest.php`.
   - Old stories told as news (2.87.2): every harvested page gets its own publication date (`PressHub_AI_URL_Fetcher::extract_published_date()`, all tiers), undated pages are aged from their first harvest (`PressHub_AI_Pool_Cleaner::apply_first_seen()`, option `presshub_ai_pool_first_seen`), the curation prompt shows each article's date, and memory instruction 5 forbids telling covered or older-than-two-days stories as new. No new setting: the age limit is "Oldest article kept (h)" (`presshub_ai_pool_max_age_hours`). Tests: `PoolCleanerTest.php` (first seen), `URLFetcherMultiTierFallbackTest.php` (dates), `CurationCapObservabilityTest.php`, `PromptLoaderTest.php`.
   - Trending items meta slashed (2.87.1): JSON saved into post meta goes through `wp_slash()` first (WordPress unslashes meta values). Test stubs now unslash post meta like WordPress. Tests: `SocialTrendingTest.php` ("items meta").
   - Trending posts in the roundup short (2.87.0, worker 1.13.0): `PressHub_Social_Trending_Short` adds the roundup's posts to the article short prompt and turns the AI's `post_refs` into post cards (`tiktok_short.cards`, `tiktok_short.card_spans`) the worker draws while the voice talks about each post. No new setting. Worker: `trimFlatBorders()` removes letterbox bands from story images before cropping. Tests: `TrendingShortTest.php`, `tests/post-card.test.ts`.
   - TikTok story posts and full podcast (2.85.0): with the daily brief, TikTok also gets the full podcast (the classic TikTok job, `full_podcast_wanted()`) and `presshub_social_tiktok_story_posts` story post jobs (`metadata.tiktok_short.story_post`, `build_story_post_jobs()`, `PressHub_Social_Dispatcher::enqueue_tiktok_story_posts()`), each video or slides per `presshub_social_tiktok_story_posts_format`. They have their own plan (`STORY_POSTS_PLAN_META`); `run_prepare()` prepares brief, story posts and per-story shorts as separate groups (`prepare_group()`), so never share one plan meta between them. Tests: suite "TikTok story posts and full podcast" in `tests/run-social-tests.php`.
   - Social post gate (2.84.0): `PressHub_Social_Post_Gate` runs the checks (filter `presshub_social_post_gate_checks`, first `story_ledger_check`) at three stages: queue (`check_post()` in `enqueue_for_post()` before copy/images; stopped platforms get a cancelled job via `record_blocked()`), plan (`edition_blocked()` before the shorts plan call, `check_stories()` on the parsed plan) and out (`check_job()` in `handle_claim()` and `dispatch_job()`, no AI call; `dispatch_job( $id, false )` and `metadata.gate_bypass` skip it for manual reposts). New platforms and new posting paths must go through these. The ledger is `PressHub_Social_Story_Check::told()`, read from the queue (no new store): short/brief/slides jobs keep their stories in `metadata.tiktok_short` (`story_key`, `whats_new`, `dev_hash`), every other job keeps `metadata.story` (from `tag_post()`, kept in post meta `_presshub_social_story`; prompt `assets/prompts/social_story_tag.txt`, Social copy model, asked only when something was told in the window; untagged posts are `post-<id>`). Keep those fields when you change plan formats. Settings `presshub_social_story_repeat_hours` and `presshub_social_story_max_posts` (per platform, inside the window). `no_video_reason()` keeps the written daily brief off video platforms (filter `presshub_social_briefing_text_video`). Tests: suites "Story repeats" and "Social post gate" in `tests/run-social-tests.php`.
   - Social posts matrix: `docs/social-posts-matrix.md` and `PressHub_AI_Help_Admin::section_social()` describe what each kind of post becomes on each platform. When you change the posting rules (dispatcher, shorts, slides, the gate), update both.
   - TikTok photo slides (#333): `presshub_social_tiktok_slides_enabled` (default on, **Social publishing → Shorts & Reels → Where**) queues one TikTok photo post per short (`format = slides` in `metadata.tiktok_short`), sharing the short's plan and images and never voiced. Only a worker that sends the `tiktok_photo_slides` capability claims them; never hand a slide job to an older worker (it would post a classic video). A photo post's sound must come from TikTok's library: never try to attach our own audio to it. Run `npx ts-node scripts/probe-tiktok-photos.ts` in the worker folder (never posts) when TikTok Studio's photo upload or sound picker changes.
   - YouTube (`PressHub_Social_YouTube`): the OAuth client `presshub_social_youtube_client_id` and `presshub_social_youtube_client_secret` (secret field) and the Connect / Disconnect row are under **Connections → YouTube**; the refresh token (`presshub_social_youtube_refresh_token`) and channel (`presshub_social_youtube_channel`) are written only by the sign-in flow, never by a settings form. `presshub_social_youtube_shorts_enabled` is under **Shorts → Where to post**; `presshub_social_youtube_podcast_enabled`, `_podcast_playlist_id`, `_privacy_status` and `_category_id` under **Shorts → YouTube**. The platform is always worker-run, so never add an engine or post-image option for it (`ENGINE_PLATFORMS`, `IMAGE_PLATFORMS`). The access token reaches the worker only through `POST /worker/youtube/token`; never put the refresh token or client secret in a job. Tests in `run-social-tests.php` (YouTube block), `ConnectionsTest.php` and `presshub-social-worker/tests/youtube.test.ts`. Enhanced episodes: the caption timeline is built only from turn lengths in `synthesize_podcast_run()` (`PressHub_AI_Podcast_Timeline`; keep its gaps in step with `stitch_wav_chunks()` when the stitching changes), `attach_upload()` adds `youtube.episode_video`, and the claim holds an episode with `episode_hold()` (`episode_ready()`: shorts' images, up to the Wait for Story Images setting; `episode_length_ok()` (over 15 minutes needs `longUploadsStatus = allowed`), moving a held episode later in the queue with its reason as `last_error`; settings `presshub_social_youtube_episode_enhanced` and `presshub_social_youtube_episode_image_wait_minutes`; worker side in `presshub-social-worker/src/media/episode-video.ts`. English and Turkish episodes (`PressHub_AI_Podcast_Translations`): the languages, translator's notes and voices per language are under **Daily Briefing → Other languages** (`presshub_ai_briefing_podcast_languages`, `_language_notes`, `_language_voices`), the playlists per language under **Shorts → YouTube** (`presshub_social_youtube_podcast_language_playlists`). A translated episode is a YouTube-only job (`youtube_episode.language`) on the Greek podcast post; never create a WordPress post for it, never send it to another platform, and never let it fall back to the Greek audio or playlist. Keep `podcast_translation` out of the agenda, people and policy budgets: the translation must say exactly what the Greek says. A language job goes to YouTube only when the Greek post may (`youtube_allowed()`). Translations start from `synthesize_podcast()`, so every path that makes the Greek audio starts them. Tests in `tests/PodcastTranslationsTest.php` and the English and Turkish block of `run-social-tests.php`.
   - Cache the result in job `metadata.tiktok_narration` (`hash`, `audio_url`, `attachment_id`, `voice`, `text`). `mark_published()` merges worker metadata into existing metadata so this record survives publishing.
   - Zero-Silent-Fallback: a TTS failure or empty speakable text marks the job failed (`tiktok_narration_failed` / `tiktok_narration_empty`) and keeps it out of the claim batch. Never post a silent video when narration is enabled.
   - Tests inject a fake synthesizer with `PressHub_Social_TikTok_Narrator::set_synthesizer()` and must reset it to `null` afterwards.
   - TikTok Stories and clickable links cannot be posted from TikTok Studio web; do not attempt them in `postTikTok()` without first confirming the account and UI support them.

