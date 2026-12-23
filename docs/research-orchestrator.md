# Research Orchestrator — design draft

**Status:** proposal for owner approval. **No product code until the owner approves this document.**
**Issue:** #470 (part of #455). **Date:** 23 December 2026.
**Scope:** the orchestrator becomes the brain of the PressHub research-article system: a frontier-model planner with its own connection that decides what to do and which cheaper worker or tool does it. The approval-round revision flow in #470 is one use case.

---

## 1. Why this exists

The 23 December export showed a structural gap, not just a prompt problem:

- The journalistic team cannot act on an Approver comment such as “go and search the independence of the Social Insurance Fund, as Andreas Milidonis says”. Approval comments are marked as untrusted guidance and flow straight from the Editor to the Writer; no role is allowed to search, so the only possible answer is “not in the approved sources”.
- The Editor can add a fact of its own to its instructions (for example a pension figure) without a source; the Writer then writes it and the fact-checker later blocks it.
- The Writer sees internal ids (`dossier...`) in the same `[id]` format as citable sources and repeatedly puts them in `source_ids`, wasting a revision loop on a refusal the code will always make.
- The topic chooser’s language rule was not enforced consistently.
- The approval link works only once; a second submit gets a bare `approval_token_used` error instead of telling the Approver that the round is already running.

The design below fixes the decision layer first: a frontier **Orchestrator** plans and directs; cheaper models and deterministic code do the work; every claim still needs a verified source.

---

## 2. Plain-language glossary

Every term used in this document is defined here. If a term is missing, treat that as a documentation bug and add it before code.

| Term | Plain meaning |
|---|---|
| **Orchestrator** | The frontier-model “brain” of a research article run. It reads the goal and the results of work already done, decides the next step, and gives instructions to workers or tools. It does not write the article body itself. |
| **Frontier model** | The most capable (and most expensive) AI model class used here. It is configured on its own connection and model row and is not shared with the cheaper worker tasks. |
| **Connection** | A provider account/endpoint with its API key, edited in Settings → Connections. Keys live only there. |
| **Model task row** | One row in Settings → AI models that says which connection and model a named task (for example “Research orchestrator”) uses, with its temperature, max tokens and timeout. |
| **`same_as`** | A model-row rule that lets one task follow another task’s provider/model instead of having its own connection. The orchestrator has no `same_as`; it has its own row. |
| **Worker** | A cheaper AI role or deterministic class that executes one assignment from the orchestrator (for example the Writer, Researcher, Editor, Fact-checker, SEO reviewer, or a code check). |
| **Tool** | A named, validated PressHub capability the orchestrator may call (for example “web search” or “build evidence pack”). The orchestrator chooses a tool and arguments; the executor calls the real class/method. |
| **Tool call** | One request from the orchestrator to execute one tool with a validated JSON argument object. |
| **Tool contract** | The fixed JSON format, allowlist, validation rules, result format and audit rules that every tool call follows. |
| **Plan** | The orchestrator’s structured decision for the next step: the goal, the chosen tool/worker, its instructions, and the stop condition. |
| **Assignment** | One instruction from the orchestrator to a worker or tool, with a bounded objective and the relevant material. |
| **Decision loop** | The repeating cycle **Plan → Assign → Check → Decide → Stop** described in section 6. |
| **Evidence pack** | The structured collection of sources, quotes, internal material, cuts and verified sources that the writer can use (`PressHub_AI_Research_Evidence`). |
| **Verified source** | A source on the work request’s `verified_sources` list: an approved public type, with a safe public URL, that the Writer may cite and that code turns into Πηγές. |
| **Citable** | Allowed to appear in Πηγές and be linked/cited by the Writer. Only verified sources are citable; dossier, corrections, ledger, untied memory and other internal material are **background** only. |
| **Background material** | Internal evidence the workers may read to understand the story but must never cite, link, or put in Πηγές. |
| **Research agent** | A cheap-model worker that turns a research assignment (usually an Approver comment) into targeted search queries and notes. It does not invent facts or bypass source checks. |
| **Approver** | The human editor who receives the draft by email, adds comments, and sends them back for another round. |
| **Approval round** | One submission of Approver comments and the resulting revision/report cycle. |
| **Revision loop** | One pass of the decision loop after an approval round: sort, research, revise, check, report. Bounded by a setting. |
| **Research search** | One web search performed for an approval-round request, in the required languages and under the existing safe-search/source rules. Bounded by a setting. |
| **Guardrail (G1–G4)** | The four small fixes from #470 that ship first: hide internal ids from citable lists (G1), stop the Editor inventing facts (G2), enforce el+en+tr topic queries (G3), and explain duplicate approval submits (G4). |
| **Generation record** | A row recording one AI call: the real provider/model, verbatim prompt/response, inputs, outputs, status and usage (`PressHub_AI_Generation_Recorder`). |
| **Cut / knowledge cut** | Content dropped or shortened because of a limit, recorded with what was cut, why, and the limit (`PressHub_AI_Knowledge_Cuts`). |
| **Audit log** | The append-only record of operator/agent actions and outcomes (`PressHub_AI_Audit_Logger`), with secrets masked. |
| **QA gate** | The publish gate that reviews the final post (editorial, legal, SEO) and can hold or release it (`PressHub_AI_Publish_Gate`). |
| **Hub** | The Briefing Hub admin page where editors see the day’s research topics, sources, fallbacks and status. |
| **Prompt asset** | A prompt stored under `assets/prompts/` and seeded/loaded through the prompt loader, not hard-coded in PHP. |
| **Stop condition** | A clear reason the orchestrator must stop directing work: done, needs a human, budget exhausted, or a hard failure. |

---

## 3. Goals and non-goals

### Goals

1. **One brain, clear workers.** The orchestrator owns planning and decisions; cheaper models and deterministic code execute. It does not write the final article, invent facts, or bypass code checks.
2. **The whole PressHub toolkit is available.** The orchestrator can call web search, memory recall, dossier/evidence, the journalist-team roles, single-writer drafting, code checks, the QA gate, SEO, images and the other PressHub capabilities listed in section 7 — through validated tools, never arbitrary PHP.
3. **Approval comments become actionable.** A “search this” comment produces a real research step, new approval-round sources if found, a revised article, and a per-comment report back to the Approver.
4. **No silent failures or invisible cost.** Every loop, search, tool call, cut and decision is bounded, recorded, and visible. Limits are settings, not hidden constants.
5. **Own frontier connection.** The orchestrator has a separate provider/model row and never silently falls back to a cheaper model or another task’s connection.

### Non-goals

- No auto-publishing without the existing Approval/QA flow.
- No new source type or relaxation of #459/#463 source rules (dossier, corrections, ledger, untied memory, unsafe URLs stay non-citable).
- No arbitrary code execution, shell, plugin install, or database mutation outside named tools.
- No replacement of the existing journalist-team roles or single-writer path; they become workers under the orchestrator when it is enabled.
- No product code in this PR; this document is for approval.

---

## 4. Overall flow

The orchestrator sits between the trigger/Approver and the existing workers. When it is switched off, the current Editor-led flow runs unchanged.

```mermaid
flowchart TD
    A["Morning trigger / Run now / Approver comments"] --> B{"Orchestrator enabled?"}
    B -- "No" --> C["Existing Editor-led team or single-writer flow"]
    B -- "Yes" --> D["Load run context: date, topic, working post, evidence pack, limits, history"]
    D --> E{"Required configuration present?"}
    E -- "No (provider/model/connection missing)" --> F["Fail loudly: Setup Check + WP_Error + Hub error; no model fallback"]
    E -- "Yes" --> G["Orchestrator decision loop: Plan -> Assign -> Check -> Decide -> Stop"]
    G --> H["Workers/tools: topic chooser, evidence, research agent, team roles, writer, code checks, SEO, images, QA gate"]
    H --> I["Final draft + Πηγές + per-source stats + checks"]
    I --> J["Prepare post: image, auto-SEO, internal links, QA gate"]
    J --> K["Approval flow to Approver"]
    K --> L["Approver comments or approval"]
    L -- "Comments" --> M["Approval round: sort comments -> research -> revise -> report back"]
    M --> G
    L -- "Approve" --> N["Publish through existing Approval/QA gate"]
    G --> O["Generation records, cuts, audit log, Hub round view"]
```

---

## 5. How the orchestrator is connected

### 5.1 Own connection and model row

The orchestrator uses a **new model task row** `research_orchestrator` in `PressHub_Model_Tasks::rows()`:

| Field | Proposed value |
|---|---|
| Label / `used_for` | “Research Orchestrator” — plans and directs the research article system |
| Kind | `text` (`PressHub_Model_Catalog::TEXT`) |
| Provider option | `presshub_ai_research_orchestrator_provider` |
| Providers | `text` |
| Model option | `presshub_ai_research_orchestrator_model` |
| Params | `presshub_ai_research_orchestrator_temperature`, `..._max_tokens`, `..._timeout` (standard per-module tuning; safe minimums as other text rows) |
| Module | `research_orchestrator` (`new PressHub_AI_API_Client( 'research_orchestrator' )`) |
| `same_as` | **none** — no entry in `PressHub_Model_Tasks` and no entry in `PressHub_AI_API_Client::MODULE_SAME_AS` |
| Feature line | Daily Briefing → Research articles (read-only “Model: …” via `PressHub_Model_Tasks::feature_line()`) |
| Flex tier | **not offered** — orchestrator calls are synchronous decision steps and must not use Gemini Flex |

The provider itself is created in **Settings → Connections** by the operator (a frontier-capable text provider with its own key). The model row chooses that provider and model; the model catalog/refresh may suggest models, but the operator selects one. Temperature should be low by default (recommended `0.1`–`0.2`) because plans are structured JSON; max tokens and timeout are the operator’s responsibility and recorded in the model row.

**Zero-silent-fallback rules:**

- If the orchestrator is enabled and its provider/model/connection is missing, empty, disabled or fails, the run stops with an explicit `WP_Error` (for example `research_orchestrator_not_configured` / `research_orchestrator_failed`), logs `ERROR` with the option names, and creates a `PressHub_Setup_Check` problem linking to Settings → AI models / Connections.
- It **never** borrows `research_writer`, `journalist_editor` or another task’s model, and never retries silently on another model/provider. A failed provider call surfaces the exact error.
- Every call uses `PressHub_AI_API_Client( 'research_orchestrator' )`, records `provider_source` and `model_source`, and has its own generation records (section 9).

### 5.2 Settings

The orchestrator adds only the settings needed to control it and its approval-round cost. All live in **Daily Briefing → Research articles** with the full six-step registration from `docs/settings-design-principles.md`.

| Option | Type / default | Range | Purpose / visible help |
|---|---|---|---|
| `presshub_ai_research_orchestrator_enabled` | checkbox / `1` (on) | 0/1 | “Use the Research Orchestrator”. When off, the existing Editor-led team/single-writer flow runs unchanged. Setup Check flags it on with a missing model. |
| `presshub_ai_research_round_max_searches` | number / `2` | 0–6 | Maximum web research searches per approval round. `0` disables new web research in approval rounds (report says so). |
| `presshub_ai_research_round_max_loops` | number / `2` | 1–5 | Maximum revision loops per approval round (sort/research/revise/check/report). Kept apart from the drafting budget. |

Reused existing settings: `presshub_ai_research_search_languages` (el/en/tr), `presshub_ai_research_max_sources_per_topic`, `presshub_ai_research_deepseek_fetch_top`, `presshub_ai_research_extra_search_languages`, `presshub_ai_research_max_sources_per_website`, `presshub_ai_research_min_source_languages`, `presshub_ai_research_memory_wait_min`, the journalist-team `max_calls` / `max_active_minutes` / `max_drafting_rounds` and the existing approval and QA-gate settings. The two new approval-round limits are deliberately separate from `max_drafting_rounds` so drafting and revision costs are visible and tunable independently.

### 5.3 `same_as` rules (what stays and what does not)

- The orchestrator row is independent: **no `same_as`**, no parent row, no `MODULE_SAME_AS` entry.
- Existing journalist-team rows keep `same_as => research_writer` (Editor, Researcher, Investigator, Writer, Fact-Checker, Copy Editor, Legal Reviewer, SEO Editor), so workers remain cheap and configurable as today.
- The Research agent used in approval rounds uses the existing cheap `journalist_researcher` row (by default following `research_writer`) unless the operator overrides it; it never uses the orchestrator frontier row. The Research agent produces queries/notes; the orchestrator only plans and checks its results.
- The orchestrator is never the model that writes article sentences. Its output is plan/instructions/report data; the Writer/Editor workers write prose that passes the existing code checks.

### 5.4 Activation and rollout

Proposed default is **on** once the model row resolves, because the owner asked for the orchestrator to be the brain. To protect existing sites and avoid surprise cost, the Setup Check must show a blocking problem when it is on without a valid connection/model; the operator can switch it off to return to the current flow. This default is an owner question (section 14, Q4).

---

## 6. The decision loop: plan, assign, check, decide, stop

Each iteration is one bounded decision step:

1. **Plan** — The orchestrator receives the current state (goal, topic, date, evidence summary, verified sources, previous draft/report, limits used, last tool results) and returns a JSON plan: one next step, the tool/worker name, its arguments/instructions, and the expected result.
2. **Assign** — The deterministic executor validates the plan against the tool allowlist and schemas, checks budgets/limits, and invokes exactly one tool or worker. No arbitrary code runs.
3. **Check** — The executor runs the tool/worker, records its generation record/cuts/audit event, validates its output shape, and returns a structured result to the orchestrator (success data, error, cuts, remaining limits).
4. **Decide** — The orchestrator reads the result and decides: continue with the next step, revise the instruction, report to the Approver, ask a human, or stop.
5. **Stop** — The loop stops when one stop condition is met:
   - **Done** — final checks pass and the draft/report is ready;
   - **Needs human** — the existing human-question flow (`PressHub_AI_Journalist_Questions`) creates a request;
   - **Budget reached** — a research-search or revision-loop limit is reached; the Approver still gets the current article and a clear report (never a bare failure);
   - **Hard failure** — missing config, provider error, invalid output after the allowed schema-repair attempt, unsafe URL, or QA-gate hold; the run fails visibly and records why.

```mermaid
flowchart TD
    S["State: goal, evidence summary, draft, limits used, last result"] --> P["PLAN: orchestrator returns JSON next step"]
    P --> V{"Valid plan? allowlisted tool, schema, budget left?"}
    V -- "No: retry once with validation error" --> P
    V -- "Still invalid" --> X["STOP: fail loudly with explicit WP_Error"]
    V -- "Yes" --> A["ASSIGN: executor invokes one tool/worker within limits"]
    A --> C["CHECK: record generation record, cuts, audit; validate result shape"]
    C --> D{"DECIDE: what next?"}
    D -- "Continue / revise" --> S
    D -- "Done" --> E["STOP: run final code checks and hand to approval"]
    D -- "Needs human" --> H["STOP: human question request"]
    D -- "Budget reached" --> B["STOP: send current article + per-comment report"]
    D -- "Hard failure" --> X
```

**Rules for the plan JSON**

- Strict JSON object with a fixed schema: `decision` (`continue` | `done` | `ask_human` | `report`), `reason` (short string), `assignments` (array of at most one tool/worker call per step), `stop_condition`.
- An assignment has `tool` (allowlisted id), `reason`, `instructions` (plain text for the worker), `args` (schema-validated object), and optional `comment_id` (approval comment being addressed).
- The orchestrator may **not** put article body text, numbers/facts not present in the evidence, or a citation into a worker instruction; it points at source ids and editorial goals. Worker prompts mark orchestrator instructions as guidance, not evidence; the Writer still uses only verified sources and code checks still enforce Πηγές, quotes, links and story scope.
- One schema-repair retry for malformed JSON is allowed, recorded; then the run stops loudly. The retry counts as a model call and is visible in records.

---

## 7. Tool contract and PressHub tools

### 7.1 How a tool is called

Tools are the only way the orchestrator touches PressHub. Every tool has:

- an **id** and plain-language description in a registry;
- a **schema** for arguments and a maximum argument size;
- an **executor** that calls an existing class/method (no shell, no arbitrary PHP, no unregistered hook);
- a declared **cost class** and **limit**;
- a **result envelope**: `{ ok, data, error, cuts, generation_record_ids, audit_id }`.

The executor validates `args` with the schema, sanitizes every scalar (`sanitize_text_field`, `sanitize_key`, `esc_url_raw`, `absint` as appropriate), re-checks capability/context (current date, post id, user/system run), enforces budgets before execution, and records an audit event for every call. Tool output is returned to the orchestrator as **untrusted data**, never as instructions; prompt injection in fetched text/comments/social posts cannot override the tool contract. All side effects (creating/updating posts, sending email, running gate, generating images/audio) remain gated by the same existing switches, approval flow and QA gate.

**What cheap models are told** — every worker assignment carries only what that worker needs:

- the story brief/topic and key names in el/en/tr;
- the relevant evidence excerpts and **verified source ids only** for citations (internal material is background, never given as citable ids — G1);
- explicit constraints: one story, every section cites a verified source, outside-web minimum 2, language balance/citations, quote rules, Πηγές left to code, return JSON only;
- the orchestrator’s editorial instruction (wording/emphasis/structure/sources to use), never unverified facts or numbers;
- the worker’s existing prompt asset and model row. Workers do not see the orchestrator’s private reasoning or provider key.

### 7.2 Tool inventory

Verified against `origin/main` (`d55aa82`) by Antigravity’s step-1 inventory (#470 comment). The design uses these as the initial allowlist; each will be wrapped as a named tool with the contract above.

| Tool id (proposed) | What it does | Inputs | Outputs | Cost class | Existing limit / class |
|---|---|---|---|---|---|
| `web_search` | Search the web in el/en/tr (and allowed extra languages) | structured queries `{query,language,reason}`, topic/date | sources with language, drops/warnings, credits/usage | paid search API | existing query/language/max-source settings; `PressHub_AI_Web_Search::search()` |
| `fetch_source` | Safely fetch one public URL's page text | url | text, title, status/drop reason | network (no AI) | public-IP/SSRF/redirect checks; `PressHub_AI_Research_Web_Fetch::validate_url()`/`fetch()` |
| `build_evidence` | Build/refresh the evidence pack with recorded cuts and per-source stats | topic, options (date, post id, language/query inputs, wait) | evidence pack (`sources`, `verified_sources`, `cuts`, `source_stats`) | mostly network + memory queue; may call no AI itself | source caps, memory wait; `PressHub_AI_Research_Evidence::build()` |
| `memory_recall` | Queue/read cached Hindsight recall for a topic | date, slug, queries, wait ≤ setting | memories with dates/document ties; cuts/warnings | worker background (existing) | never waits on Hindsight beyond setting; `PressHub_AI_Memory_Bridge::queue_research_topic()`/`wait_for_research_recall()`/`research_memories()` |
| `dossier_read` | Read the day's internal Daily Dossier stories (background only) | date/story key | rendered story text/quotes | deterministic | internal only; `PressHub_AI_Daily_Dossier::load()`/`usable()`/`render_story()` |
| `document_portal` | Read Document Portal filings | date/category/filters | document metadata/text | deterministic/network | `PressHub_AI_Document_Portal::load()` |
| `social_monitor` | Read public social posts with public links | date/filters | cleaned posts with URL/handle/platform/date | deterministic | `PressHub_AI_Social_Monitor::load()`; public URL validated |
| `archive_search` | Find our published PressHub articles by relevance in el/en/tr, excluding current article | topic key names, date, exclude post id | archive sources + drop stats | deterministic DB | `get_posts` + evidence archive rules |
| `guidance_context` | Read policy fiches, stakeholder fiches, fact checks, editorial agenda | action/target text | guidance blocks and left-out cuts | deterministic | `PressHub_AI_Policy_Fiches::apply()`, `PressHub_AI_Stakeholders::apply()`, `PressHub_AI_Fact_Checks::apply()`, `PressHub_AI_Editorial_Agenda::apply()` |
| `topic_select` | Choose one story/topic and el/en/tr queries | date, dossiers, excluded topics, language rules | topic JSON with key names, queries, story scope | cheap text model | `PressHub_AI_Research_Topic_Selector::select()`; one retry then fail loudly |
| `team_role` | Run one journalist-team role (editor, researcher, investigator, writer, copy/fact/legal/SEO) | role, stage, instructions, previous draft, evidence, verified sources | role JSON/text | cheap text model | role enable switches + team `max_calls`/`max_active_minutes`; `PressHub_AI_Journalist_Pipeline::run()` roles |
| `single_writer` | Run the single-writer draft/revise path | work request, instructions, previous draft | draft JSON (headline/summary/body/source_ids) | cheap text model | `PressHub_AI_Research_Writer::write()` |
| `code_checks` | Run shared code checks (draft shape, blocking findings, links, quotes, Πηγές, unsafe code, length, structure, sections) | draft, work request, blocking findings | pass/fail per check with reasons | deterministic | `PressHub_AI_Journalist_Pipeline::run_final_checks()` |
| `verify_urls` | Validate and classify sources as citable/background under the allowlist | candidate sources, allowlist rules | verified sources with publisher/date/language; drops | deterministic/network | `PressHub_AI_Research_Web_Fetch::validate_url()`, `PressHub_AI_Research_Evidence::is_citable_source_type()` |
| `prepare_post` | Finalize working post: image, auto-SEO, internal links and QA gate | post id, draft, sources, date | prepared post/QA result/hold state | AI image + SEO + QA (existing worker tasks) | existing switches/settings; `PressHub_AI_Research_Articles::prepare_post()` |
| `qa_gate` | Review/release through the publish gate | post/content, context | review result, holds/notifications | QA model (existing) | `PressHub_AI_Publish_Gate::review_post()`/`review_content()`/`release()` |
| `seo_review` | Auto-SEO review/metadata | post/content | SEO suggestions/actions | cheap/standard text model | `PressHub_AI_SEO::auto_optimize_post()`/`review()`; `PressHub_AI_Briefing_SEO::prepare_content()`/`add_internal_links()` |
| `ask_human` | Create a human question when a decision needs an editor | question, why, context | question request id | deterministic | `PressHub_AI_Journalist_Questions::ask()` |
| `approval_action` | Start/resend/read approval rounds and attach report-back | post id, report data | approval state/token/email result | deterministic/email | `PressHub_AI_Journalist_Approval::start_approval()`/`resend_approval()`/`request_for_post()` |
| `record_history` | Record version/contribution/report in team history | post id, kind, data | record id | deterministic | `PressHub_AI_Journalist_History::record_version()`/`record_contribution()`/`current_version()` |
| `knowledge_read` | Look up corrections, agenda/stakeholders/fiches/fact checks and prompt versions | action/context | guidance/records with cuts | deterministic | `PressHub_AI_Corrections::active()`, `PressHub_AI_Prompt_Versions` |
| `media_generate` | Generate featured image/social image/podcast audio through existing media tools | post id/template/voice/script | attachment/audio record | image/TTS (existing expensive models) | only through existing media APIs/settings; never called directly from the orchestrator loop without the normal gates |

> **Not tools:** raw SQL, arbitrary PHP, filesystem writes, shell, provider-key reads, direct publish, bypassing `PressHub_AI_Publish_Gate`, or calling the orchestrator recursively. Image/audio generation stays behind `prepare_post` and existing media settings; the orchestrator can request it but not bypass the gate.

---

## 8. Limits and cost control

The orchestrator is expensive, so it is kept on a short leash and never does the cheap model work itself.

- **Plan calls only:** one orchestrator call per decision step (initial plan, then one decide/plan per loop/check); no orchestrator call for routine extraction, query expansion, summarisation, writing, copy, fact-check, SEO or reporting prose unless a later owner-approved slice adds it. Workers and deterministic helpers do those jobs.
- **Research searches:** at most `presshub_ai_research_round_max_searches` (default 2, range 0–6) per approval round. A research search is one web-search tool call; its query validation, source caps, language rules, safe-link checks, and memory wait limits still apply. Counted and shown to the orchestrator and in the report.
- **Revision loops:** at most `presshub_ai_research_round_max_loops` (default 2, range 1–5) per approval round. One loop = one sort/research/revise/check/report cycle. Kept apart from the drafting budget settings (`max_drafting_rounds`, `max_calls`, `max_active_minutes`).
- **Global safety ceiling:** existing team `max_calls` and `max_active_minutes` still bound worker calls and elapsed time; a reached limit stops with a visible reason.
- **Hard stops, no silent loops:** the executor refuses tool calls beyond budgets before execution; the orchestrator cannot request a model it is not configured for; malformed plans get one recorded repair retry then fail loudly; no hidden extra searches/loops/fallback models.
- **Cheap workers by default:** the Research agent uses `journalist_researcher`; writer/editor/checkers keep their existing cheap rows (`same_as research_writer`); topic chooser and single-writer keep their rows. Provider key never leaves Connections.
- **Approval-round outcome at a limit:** when either limit is reached, the current article is still sent to the Approver together with the per-comment report (done / done in part / not done with reason). Never a bare failure. If nothing was found for a request, recommended answer Q3 is to send the article without it and say so in the report.
- **Model/token caps:** orchestrator row temperature/max tokens/timeout follow the same per-module override rules and safe minimums as other model rows; no Flex tier; low temperature for JSON.

---

## 9. What is recorded

Transparency is part of the feature, not an add-on.

| What | Where | What it contains |
|---|---|---|
| **Orchestrator AI calls** | `PressHub_AI_Generation_Recorder` (new kind/action `research_orchestrator`; exact prompt/response, provider/model from `build_client_config()`, provider_source/model_source, usage, status, post/date link) | every plan and decide call, success or error; one record per call, never double-recorded |
| **Worker AI calls** | Existing generation record kinds/actions (team roles, writer, topic chooser, QA/SEO, image, TTS) | unchanged; linked to the same working post and round |
| **Tool calls** | Generation record `config`/metadata + audit log + Hub round data | tool id, sanitized args, reason, result summary, duration, cost class, generation record ids, limits remaining |
| **Cuts and drops** | `PressHub_AI_Knowledge_Cuts` + pack `cuts`/`source_stats` | every clipped/dropped source, query, memory, comment or material with reason and limit; never silent |
| **Round state** | Working post meta (`_presshub_research_orchestrator_rounds` or equivalent) + `PressHub_AI_Journalist_History` versions/contributions | round number, sorted comments with ids, assignments, results, searches used, loops used, report per comment, final status |
| **Approval report-back** | Round email attachment/body + post meta + History | each comment marked done / done in part / not done and why; searches tried; new sources found |
| **Audit trail** | `PressHub_AI_Audit_Logger::log()` with masked details | events such as `research_orchestrator_planned`, `research_orchestrator_tool_call`, `research_orchestrator_stopped`, `research_orchestrator_round_reported` |
| **Hub view (S3)** | Briefing Hub research card section | current stage, round number, searches/loops used vs limits, each comment status, why a limit/failure stopped it |

Secrets are masked centrally; prompts and responses obey existing generation-record rules; no raw keys in logs, tool data, reports or UI.

---

## 10. What happens on failure (no silent fallbacks)

- **Configuration missing:** enabled orchestrator with no provider/model/connection → explicit `WP_Error`, `ERROR` log naming the options, Setup Check problem with links. No fallback to `research_writer` or another model.
- **Provider/API failure:** exact error surfaced, token/generation record status error; the run stops visibly (or, during an approval round, the Approver/Hub gets the failure reason and the previous version remains intact; no silent re-run on another model).
- **Invalid orchestrator output:** one schema-repair retry with the validation error appended, recorded; then `research_orchestrator_invalid_plan` and stop loudly. No "best effort" prose written by the orchestrator.
- **Tool failure:** returned to the orchestrator as `{ok:false,error}`; it may choose another allowed step within budget; errors are recorded and counted. Unsafe URL/citable-type failures cannot be bypassed.
- **Limit reached (approval round):** send article + per-comment report; never bare failure. **Hard config failure** is different: fail visibly, do not pretend success.
- **QA gate holds:** publish stays held by the existing gate; orchestrator does not override it.
- **Orchestrator switched off:** existing Editor-led team/single-writer flow runs unchanged (that is an explicit setting, not a silent fallback). When on, no silent fallback to the old flow.

---

## 11. Approval round: sorting comments, research, revise, report back

When the Approver submits comments, the orchestrator runs the approval round instead of passing comments directly to the Writer. The round is bounded by the search/loop settings.

```mermaid
flowchart TD
    A["Approver submits comments"] --> B{"Approval link already used?"}
    B -- "Yes, round running" --> B1["G4: show 'comments received, round N is running' (no bare refusal)"]
    B -- "No / valid token" --> C["Start approval round N: record submitted comments and version"]
    C --> D["Orchestrator sorts each comment: editorial / research / cannot do"]
    D --> E{"Research tasks?"}
    E -- "Yes, searches left" --> F["Research agent (cheap): build el+en+tr query brief for each research comment"]
    F --> G["Tool: web_search + fetch_source + verify_urls + memory_recall; same safe-link and citable-source rules"]
    G --> H["Merge findings into evidence pack as approval-round sources, labelled with round/comment id; cuts/drops recorded"]
    E -- "No or limit reached" --> I["No new sources; note why in report"]
    H --> J{"Evidence changed / revision needed?"}
    I --> J
    J -- "Yes / loops left" --> K["Assign Writer (and enabled copy/fact/legal/SEO workers): editorial tasks + new sources; Editor may only point at sources (G2)"]
    K --> L["Run shared code checks: links, quotes, Πηγές, structure, sections, length, story scope, outside-web >=2"]
    L --> M{"Checks pass?"}
    M -- "No, loops left" --> D
    M -- "No, loops exhausted" --> O["Stop: report per comment with reasons"]
    M -- "Yes" --> N["New version prepared: image/SEO/QA gate"]
    N --> P{"More comments/loops left?"}
    P -- "Yes" --> D
    P -- "No" --> O
    O --> Q["Report back to Approver + Hub: each comment done / done in part / not done and why; searches tried; new sources"]
    Q --> R["Send new version (or current article if nothing changed) with report"]
```

**Sorting rules (per comment):**

| Kind | Meaning / examples | Action |
|---|---|---|
| **Editorial** | Wording, emphasis, structure, removing repetition, adding a conclusion supported by sources; no new fact required | Pass to Writer with source ids; editorial instruction only |
| **Research** | New fact, person, institution, angle, document, or explicit “search this”; anything requiring evidence not in the pack | Research agent → safe search/fetch/memory → add only citable, verified sources; then revise |
| **Cannot do** | Asks to cite a dossier/correction/untied memory, publish without a source, bypass legal/QA gate, or do something rules forbid | Do not execute; report “not done” with the rule/reason; never invent a workaround |

If a comment mixes kinds, split it into parts and report each part; ambiguous requests that ask for new facts default to research. `comment_id` links tool calls, new sources, edits and report lines back to the exact comment.

**Research agent and new sources:**

- The Research agent is a cheap-model worker (default `journalist_researcher`). It writes a small brief and structured el/en/tr query proposals for the research comment(s), with reason per query; it may also propose memory queries. It does not search directly, does not write article prose and does not decide truth.
- The executor runs `web_search` / `fetch_source` / `verify_urls` / `memory_recall` through the existing safe-link, language, source-count, website-cap, memory-wait and citable-allowlist rules. New sources are merged into the evidence pack labelled **approval-round round N / comment id** with `source_stats` and cuts; own articles/social/memory remain citable only under #463 rules; dossier/corrections/ledger/untied memory stay background.
- At least **two outside web sources** are still required; own articles, social posts and memory never count toward them. The existing minimum source languages, language-citation balance, one-story scope, verbatim quotes and Πηγές rules apply to the revised draft. If new sources add a language, the Writer must cite that language (existing rule).
- Nothing found: recommended answer Q3 is to send the article without the requested element and state it clearly in the report (searched queries/sources, why not done), not hold the article.

**Editor guardrail (G2):** the Editor/Writer instruction may only reference evidence and source ids; it may not introduce numbers/facts not present in the pack. The fact-checker/blocking checks run before completion; invalid instructions are caught and reported, not silently rewritten into article claims. G2 can be implemented by restricting editor instructions to source-id references plus an instruction fact-check before drafting.

**Report-back format:** each submitted comment has an id, status (`done`, `done_in_part`, `not_done`), short explanation, source ids added/used, and searches performed. Stored in round state/History and attached to the approval email; shown in Hub (S3). If limits stop the round, the report says so and lists what was/was not covered. G4 ensures a duplicate submit shows “comments received, round N is running” and resends/reuses the current round status instead of `approval_token_used`.

**Guardrails G1–G4 (S1, ships first):**

- **G1:** internal source ids (dossier/correction/ledger/untied memory) are hidden from the Writer’s citable-source list or removed before `source_ids` checks and recorded as dropped; no loop is wasted on them.
- **G2:** the Editor’s instructions may not add facts/numbers not in the evidence; instructions are limited to source ids/editorial goals and fact-checked.
- **G3:** topic chooser must return valid queries in every required language (el+en+tr), with query text matching its declared language; one retry with the error, then fail loudly; verify on-site prompt version as part of the fix.
- **G4:** reusing an approval link while a round is in flight returns “comments received, round N is running” (and the original token result), not a bare `approval_token_used` refusal.

---

## 12. How it fits with the journalist team and single-writer path

- **Orchestrator is the supervisor; existing classes are workers.** New class `PressHub_AI_Research_Orchestrator` (proposed) owns the decision loop and tool registry; it calls existing `PressHub_AI_Research_Topic_Selector`, `PressHub_AI_Research_Evidence`, `PressHub_AI_Journalist_Pipeline`/`PressHub_AI_Journalist_Team`, `PressHub_AI_Research_Writer`, `PressHub_AI_Journalist_Research_Profile` code checks, `PressHub_AI_Research_Articles::prepare_post`, `PressHub_AI_Publish_Gate`, etc. It does not duplicate their logic.
- **Initial drafting:** orchestrator plans the run (topic, evidence/guidance, team vs single-writer assignment within switches, drafting/revision loops) and delegates writing to the existing team roles (if the team switch is on) or `PressHub_AI_Research_Writer` (if off), then calls shared code checks and `prepare_post` before the approval flow. It may call the topic chooser/research/evidence tools as steps; it may not write the article itself.
- **Approval rounds:** the Editor-only `revise_comments()` path is replaced by the orchestrator loop when enabled; the Editor remains a cheap review/worker role the orchestrator can assign (its instructions limited by G2), and the usual copy/fact/legal/SEO checkers still run.
- **Team switches and single-writer:** the existing team master/fallback switches and single-writer path remain; the orchestrator respects them and does not silently ignore a disabled team/fallback switch. The old `max_drafting_rounds`, `max_calls`, `max_active_minutes` still bound drafting/worker calls; the new round limits bound approval searches/loops separately.
- **When orchestrator is off:** the current Editor-led team/single-writer flow runs exactly as today.
- **What changes:** approval comments route through the orchestrator; new orchestrator model row/settings/prompt asset/tool registry/class; approval-round sources labelled and recorded; report-back added to approval email/post meta/History/Hub; G1–G4 fixed in S1. **What stays:** source allowlist/rules, language balancing, two-outside-web rule, verbatim quotes, Πηγές construction, story scope, QA gate, Connections/AI models separation, no-silent-fallback rules, generation records/cuts/audit.

---

## 13. Settings design gate checklist

This docs-only PR adds no setting yet. The implementation slices (after approval) must satisfy every item below; this design uses the gate now so the owner can approve the settings shape.

Proposed new settings (all in **Daily Briefing → Research articles**):

1. `presshub_ai_research_orchestrator_enabled` — checkbox, default on, label “Use the Research Orchestrator”; help explains when off the current flow runs.
2. `presshub_ai_research_round_max_searches` — integer 0–6, default 2; label “Maximum research searches per approval round”.
3. `presshub_ai_research_round_max_loops` — integer 1–5, default 2; label “Maximum revision loops per approval round”.

Orchestrator connection/model: one new AI models row `research_orchestrator` (own provider/model/params, no `same_as`, standard tier only) and its provider in Connections (no key in a feature section).

- [x] Correct section and one home (1.2): all three settings in Daily Briefing → Research articles, beside the existing research limits; prompts/help link to them.
- [x] Keys/logins only in Connections (1.4, 1.6); models only in AI models (1.5): orchestrator provider connection holds the key; its model task row holds provider/model/params; no provider fields in Research articles.
- [x] Full six-step registration (2.1–2.5): registry entry, one getter, one clamping sanitizer and one visible default each; model row added through `PressHub_Model_Tasks::rows()`.
- [x] Each setting has a reader and rendered field in its section (2.2, 2.6): limits read via storage helpers; model row rendered by ModelsTable; read-only model line via `feature_line()`.
- [x] Section save touches only that section; refusals use `field_errors` before writing (3.1, 3.2): numeric clamps/validation for 0–6 and 1–5; semantic errors via field_errors (e.g. loops below 1).
- [x] Nonce + `PressHub_Capabilities::manage()` and audited writes without secrets (3.3, 3.4); existing patterns reused.
- [x] No option renamed; old URLs/anchors preserved (4.1, 4.2).
- [x] Removals follow lifecycle (4.3); no removal proposed and no fallback chain (4.4): missing orchestrator config fails loudly, never falls back to another model.
- [x] Plain-language label/help, accessible, no inline styles, searchable (5.1–5.4).
- [x] Worker payload unchanged, secrets stay masked, prompts are assets, translatable and uninstall-listed (7.1–7.6): new prompts under `assets/prompts/` and any new option listed in `uninstall.php`.
- [x] `docs/settings-inventory.md`, `includes/settings-registry-strings.php`, SettingsPageTest expected options, Help, README/architecture updated in the implementation PR; design docs included in the same change as code per owner instruction.
- [x] Any rule broken recorded under Exceptions with owner agreement: none planned; if the owner asks to break one, add an Exceptions row first.

---

## 14. Questions for the owner

Recommended answers are listed first, matching #470.

1. **May the Research agent search the web for people and topics the Approver names?** Recommended: **yes**, using the same safe-link and source checks; it only adds verified citable sources and reports when nothing is found.
2. **Limits per approval round:** recommended default **2 research searches and 2 revision loops**, set in Settings → Daily Briefing → Research articles (recommended ranges 0–6 and 1–5).
3. **If nothing is found for a request:** recommended **send the article without it and say so in the report** (listing the searches/sources tried), rather than holding the article.
4. **Default state of the orchestrator switch:** recommended **on once its own frontier connection/model is configured**, with Setup Check blocking and explaining when it is on without a valid model; the operator can switch it off to run the current flow. Alternative: ship default off until the owner explicitly enables it.
5. **Which frontier providers/models are acceptable** for the orchestrator row: the design allows any text provider configured in Connections; the owner may name a preferred provider/model or a maximum cost/usage ceiling in a later slice.

---

## 15. Slices after approval

- **S1 (guardrails G1–G4):** hide citable internal ids from writers and record drops; prevent Editor-invented facts; enforce el+en+tr topic queries with query-language check/prompt version; explain duplicate approval submit (“comments received, round N is running”).
- **S2 (orchestrator + Research agent + settings/tests):** new frontier model row/connection, orchestrator class + tool registry/contract, settings (six-step registration), decision loop, approval-round research flow, source labelling, limits, generation records/cuts/audit, tests.
- **S3 (report-back + Hub view):** per-comment report attached to approval email/History; Hub view of round status, comments, searches/loops used and reasons; cost/usage visibility.

No product code starts until the owner approves this design and answers the questions above.
