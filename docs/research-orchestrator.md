# Research Orchestrator — design and implementation record

**Status:** approved by the owner on 23 December 2026 and implemented through S1–S3 (#472–#476, plugin v2.143.0). The built behaviour and any implementation notes are recorded below and in §17.
**Issue:** #470 (part of #455). **PR:** #471 (docs-only). **Date:** 23 December 2026.
**Scope:** the Research Orchestrator becomes the **only** research-article path: a frontier-model planner with its own connection that runs a tool loop, decides what to do, and delegates all work to cheaper worker models and deterministic PressHub tools. It does not write the article body. The old Editor-led team flow and the single-writer flow are **retired** (D1).

---

## 1. Why this exists

The 23 December export showed a structural gap, not just a prompt problem:

- The team could not act on an Approver comment such as “go and search the independence of the Social Insurance Fund, as Andreas Milidonis says”. Approval comments reached the Writer as untrusted guidance; no role could search, so the only answer was “not in the approved sources”.
- The Editor could add a fact of its own (for example a pension figure) to its instructions without a source; the Writer then wrote it and the fact-checker later blocked it.
- The Writer saw internal ids (`dossier...`) in the same `[id]` format as citable sources and repeatedly put them in `source_ids`, wasting a revision loop on a refusal the code will always make.
- The topic chooser’s language rule was applied unevenly.
- The approval link worked once; a second submit got a bare `approval_token_used` error instead of telling the Approver the round was running.
- The owner decided the old Editor-led team and single-writer flows are not producing quality results and will not be kept as alternatives (D1). The orchestrator replaces them.

The design below makes the orchestrator the brain, gives it a bounded tool loop with summaries and stored full payloads (D2), makes approvers plural (D3), adds turn and cost safeguards (D4, D8), requires human escalation when stuck or unsure (D5), defines the package approvers receive (D6), and adds academic search (D7).

---

## 2. Plain-language glossary

Every term used in this document is defined here. If a term is missing, treat that as a documentation bug and add it before code.

| Term | Plain meaning |
|---|---|
| **Orchestrator** | The frontier-model brain of a research article. It reads the goal and tool results, decides the next step, and gives instructions to workers or tools. It never writes the article body, invents facts, or bypasses code checks. |
| **Frontier model** | The most capable (and most expensive) AI model class used here. It has its own connection and model row and is not shared with cheaper workers. |
| **Worker** | A cheaper AI role or deterministic class that executes one assignment from the orchestrator (topic chooser, Editor, Researcher, Investigator, Writer, copy/fact/legal/SEO workers, code checks, SEO, image/QA tools). The old role models and prompts are reused as workers. |
| **Worker role** | One of the reused journalism roles (Editor, Researcher, Investigator, Writer, Fact-Checker, Copy Editor, Legal Reviewer, SEO Editor) invoked by the orchestrator with a bounded assignment. A worker never plans the whole run or makes approval decisions. |
| **Tool** | A named, allowlisted PressHub capability the orchestrator can call (for example web search, academic search, build evidence, run worker role, code checks). The orchestrator picks the tool and arguments; a deterministic executor calls the real class/method. |
| **Tool call** | One request from the orchestrator to execute one tool with validated JSON arguments. A tool call counts as one orchestrator turn. |
| **Tool contract** | The fixed JSON format, allowlist, validation, result envelope, storage and audit rules every tool call follows. |
| **Turn** | One orchestrator decision cycle: the orchestrator receives state/summaries, chooses one tool or stop decision, and the tool result summary comes back. Turn limits bound the total per article and per approval round (D4). |
| **Summary** | A short, deterministic description of a tool result returned to the orchestrator: what happened, success/error, counts, key ids, warnings/cuts and the result id. The orchestrator normally decides from summaries only. |
| **Full payload / full result** | The complete structured data a tool returned (sources, page text, evidence pack, checks, etc.), stored under a result id. It is opened only when the orchestrator needs details, through the `open_tool_result` tool/request (D2). |
| **Result id** | The identifier of a stored tool result (`result:<round>:<turn>:<n>` or equivalent); used to open the full payload later. |
| **Plan** | The orchestrator’s structured decision for the next step: chosen tool/worker, reason, instructions, schema-valid arguments and stop condition. |
| **Assignment** | One bounded instruction to a worker or tool, with the objective and the relevant material. |
| **Tool loop** | The repeating cycle **orchestrator → tool → summary back to orchestrator → next decision** (section 7, D2). |
| **Evidence pack** | The structured collection of sources, quotes, internal material, cuts and verified sources (`PressHub_AI_Research_Evidence`). |
| **Verified source** | A source on `verified_sources`: an approved public type, with a safe public URL, that the Writer may cite and code turns into Πηγές. |
| **Citable / background** | **Citable** means allowed in Πηγές and inline citations (only verified sources). **Background** means internal material workers may read but must never cite, link or put in Πηγές (dossier, corrections, ledger, untied memory, internal ids). |
| **Research agent** | A cheap-model worker (default the existing Researcher row) that turns a research assignment, usually an Approver comment, into targeted el/en/tr queries and notes. It does not invent facts or bypass source checks. |
| **Approver** | A human editor with Daily Briefing permission who receives a ready draft, the orchestrator’s notes, and can Approve, send Comments, or submit a Corrected version. There can be **several approvers** (D3). |
| **Approval package** | What is sent to approvers after the orchestrator decides the draft is ready: the article draft plus orchestrator comments/context — what it did, what it could not find, and open doubts (D6). |
| **Approval round** | One cycle of approver feedback and orchestrated revision: approvers comment on a version, their comments are combined, the orchestrator/research workers revise, checks run, and a new package is sent. |
| **Revision loop** | One pass of the decision loop for an approval round. Bounded by a setting. |
| **Research search** | One web or academic search call in a round (or article). Counts against the research-search setting and the turn limit. |
| **Academic search** | Scholarly-paper search through configured scholarly APIs (section 8, D7), separate from plain web search and switched on by a setting. |
| **Turn limit** | A setting that caps orchestrator turns per article and per approval round to prevent endless loops (D4). |
| **Cost limit** | A setting that caps estimated USD cost per article and per day, measured with the existing cost estimator (D8 Q5). |
| **Guardrail (G1–G4)** | Small fixes from #470: hide internal ids from citable lists (G1), stop the Editor adding unsourced facts (G2), enforce el+en+tr topic queries (G3), explain duplicate approval submits (G4). |
| **Stuck / unsure** | The orchestrator cannot find a source, hits a turn/search/loop/cost limit, faces conflicting approver requests, or lacks confidence to proceed; it stops and tells the human editors, never guesses or publishes quietly (D5). |
| **Generation record** | A row recording one AI call: real provider/model, verbatim prompt/response, inputs, outputs, status and usage (`PressHub_AI_Generation_Recorder`). |
| **Cut / knowledge cut** | Content dropped or shortened because of a limit, recorded with what, why and the limit (`PressHub_AI_Knowledge_Cuts`). |
| **Audit log** | Append-only record of operator/agent actions and outcomes with secrets masked (`PressHub_AI_Audit_Logger`). |
| **QA gate** | The publish gate that reviews the final post (editorial, legal, SEO) and can hold or release it (`PressHub_AI_Publish_Gate`). |
| **Hub** | The Briefing Hub admin page showing topics, sources, rounds, reports and notices. |
| **Prompt asset** | A prompt stored under `assets/prompts/` and seeded/loaded through the prompt loader, not hard-coded in PHP. |
| **Retired flow** | The old Editor-led team and single-writer research flows and their settings/UI/code, removed through the settings removal lifecycle and code deletion (section 13, D1). |
| **Cut-over** | The controlled switch from retired flows to the orchestrator: mark old settings unused, migrate approver list, delete old code paths, ship orchestrator, then cleanup deletes old option rows. |
| **Unanimous approval** | The article counts as approved only when every active configured approver approves the same current version (section 13, D3). |

---

## 3. Goals and non-goals

### Goals

1. **One brain, clear workers.** The orchestrator plans/decides; cheaper models and deterministic tools execute. It never writes the article body or bypasses checks. Old alternative flows are retired (D1).
2. **A real tool loop** with short summaries returned to the orchestrator and full payloads stored and openable on demand (D2).
3. **Several approvers** who all receive the ready draft plus orchestrator context; one reply from any active approver acts immediately (approve, comments, or corrected version) and every editor response is forwarded to all editors (D3, D6; updated in `v2.143.46`).
4. **Hard safeguards:** turn limits (D4), research searches/loops per approval round (D8), cost ceilings per article/day (D8 Q5). Limits stop the work and inform editors; never quiet guessing/publishing (D5).
5. **The whole PressHub toolkit** plus academic search, through validated tools and the same source/safe-link/verification rules (D7).
6. **No silent fallback:** if the orchestrator cannot run, the article is not written and editors are told why (D1). Every tool call, cut, decision and cost is recorded.

### Non-goals

- No old Editor-led team or single-writer path kept as a fallback or alternative (D1).
- No auto-publish without an active approver's approval and the existing QA gate.
- No relaxation of #459/#463 source rules or quote/link/Πηγές checks; academic results go through the same verification checks.
- No arbitrary PHP/shell/SQL/filesystem tools; no provider keys outside Connections.
- The design was approved in this PR; implementation followed in slices S1–S3 (#472–#476).

---

## 4. Overall flow

```mermaid
flowchart TD
    A["Morning trigger / Run now / Approver comments"] --> B["Load run context: date, topic, working post, existing evidence, settings, history"]
    B --> C{"Required configuration valid? (orchestrator model + cost price + academic if on)"}
    C -- "No" --> D["Fail loudly: WP_Error + ERROR log + Setup Check + tell editors; article is NOT written"]
    C -- "Yes" --> E["Orchestrator tool loop: Plan -> call tool -> summary back -> Decide (full payload opened on demand)"]
    E --> T["Tools these steps can use: web search, academic search, evidence, memory, topic chooser, workers (Editor/Researcher/Investigator/Writer/checkers), code checks, SEO, image/QA gate, history"]
    T --> S["Store full tool payload; return short summary + result id to orchestrator"]
    S --> E
    E --> F{"Orchestrator ready, or stuck/limit reached?"}
    F -- "Stuck / unsure / limit" --> G["Stop and tell editors: issues, what was tried, open doubts; article stays undecided; no quiet guess/publish"]
    F -- "Ready" --> H["Build approval package: draft + Πηγές + orchestrator notes (what it did, what it could not find, open doubts)"]
    H --> I["Send package to ALL configured approvers"]
    I --> J{"Approver actions"}
    J -- "All active approvers approve same version" --> K["Approved: pass through existing QA gate/publish flow"]
    J -- "Comments from one or more approvers" --> L["Combine comments for an approval round (who said what)"]
    L --> M["Orchestrator approval-round tool loop: sort comments, research, revise, check, report; summary back each call"]
    M --> N["New version or unresolved issues"]
    N --> H
    E --> O["Generation records, stored tool results, cuts, audit log, Hub round view"]
```

There is **no** switch or branch to the old team or single-writer flow. When Daily News Research Articles is enabled, the orchestrator is the path; if it cannot run, no article is written and editors are told why.

---

## 5. How the orchestrator is connected

### 5.1 Own connection and model row

The orchestrator uses a **new model task row** `research_orchestrator` in `PressHub_Model_Tasks::rows()`:

| Field | Proposed value |
|---|---|
| Label / `used_for` | “Research Orchestrator” — brain of the research article system; plans and calls tools |
| Kind | `text` (`PressHub_Model_Catalog::TEXT`) |
| Provider option | `presshub_ai_research_orchestrator_provider` |
| Providers | `text` |
| Model option | `presshub_ai_research_orchestrator_model` |
| Params | `presshub_ai_research_orchestrator_temperature` (recommended low default, e.g. `0.1`), `..._max_tokens`, `..._timeout`; standard per-module tuning with safe minimums |
| Module | `research_orchestrator` (`new PressHub_AI_API_Client( 'research_orchestrator' )`) |
| `same_as` | **none** — no entry in `PressHub_Model_Tasks` and no entry in `PressHub_AI_API_Client::MODULE_SAME_AS` |
| Feature line | Daily Briefing → Research articles (read-only model line via `PressHub_Model_Tasks::feature_line()`) |
| Flex tier | **not offered** — orchestrator calls are interactive decision steps and must stay on Standard |

The provider is created in **Settings → Connections** by the operator (a frontier-capable text provider with its own key). The model row chooses that provider and model. The orchestrator is on by default once its model resolves (D8 Q4); **Setup Check blocks** the feature with a problem + link when the model/provider is missing, disabled or invalid. There is no orchestrator-enable switch that restores the old flows.

**Zero-silent-fallback rules:**

- Missing/empty/disabled model, missing connection, or provider error → explicit `WP_Error` (for example `research_orchestrator_not_configured` / `research_orchestrator_failed`), `ERROR` log naming the option, Setup Check problem; **no article is written**, no fallback model/provider, no fallback to old flows.
- Every call uses `PressHub_AI_API_Client( 'research_orchestrator' )`, records `provider_source` and `model_source`, and has its own generation records (section 11).
- The model must be priced in `PressHub_AI_Cost_Estimator` (or via the `presshub_ai_cost_prices` filter) so cost limits can be enforced; if unpriced, Setup Check blocks with a clear reason (section 10).

### 5.2 Settings

New research-loop settings live in **Daily Briefing → Research articles** (access/accepted answers in D8); the tool-result retention window lives beside the other retention windows in **Site & system → Logging & retention**; keys live only in Connections; model rows only in AI models. All use the full six-step registration from `docs/settings-design-principles.md`.

| Option | Type / default | Range | Purpose / visible help |
|---|---|---|---|
| `presshub_ai_research_round_max_searches` | integer / `2` | 0–6 | Maximum web+academic research searches per approval round. `0` disables new research in approval rounds and the report says so. |
| `presshub_ai_research_round_max_loops` | integer / `2` | 1–5 | Maximum revision loops per approval round, kept apart from drafting. |
| `presshub_ai_research_orchestrator_max_turns_per_article` | integer / `20` | 1–60 | Maximum orchestrator turns for one article across its life (D4). |
| `presshub_ai_research_orchestrator_max_turns_per_round` | integer / `8` | 1–30 | Maximum orchestrator turns for one approval round (D4). |
| `presshub_ai_research_max_cost_per_article` | decimal USD / `5.00` | 0–100 | Estimated cost ceiling per article; `0` = no ceiling. Reaching it stops and tells editors (D8 Q5). |
| `presshub_ai_research_max_cost_per_day` | decimal USD / `50.00` | 0–1000 | Estimated cost ceiling per day across research articles; `0` = no ceiling. |
| `presshub_ai_research_academic_search_enabled` | checkbox / `1` (on) | 0/1 | Enables academic search as a tool; requires the academic connection; Setup Check blocks if on and connection invalid. |
| `presshub_ai_research_approvers` | multi-user list (WordPress users with Daily Briefing permission) / empty = fail loudly | — | The several human approvers who receive the package and whose comments are combined; no fallback address (D3). Replaces the old single Approval Editor. |
| `presshub_ai_research_ai_note_enabled` | checkbox / `0` (off) | 0/1 | Shows the reader-facing Greek AI-assistance note and named sign-off on newly published approved research articles (section 12.4). Off leaves articles unchanged. |
| `presshub_ai_research_ai_note_template` | text template / empty = built-in asset | max 2,000 chars | Greek wording of the AI-assistance note; placeholders `{editors}`, `{date}`, `{ai_page_link}`; an unavailable placeholder drops its line. Default text: `assets/prompts/research/ai_note.txt`. |
| `presshub_ai_research_ai_note_page_id` | page ID / `0` (none) | 0 or a published WordPress page | Optional public AI-use page linked from the note; an invalid or unpublished page is refused on save. |
| `presshub_ai_research_correction_notice_template` | text template / empty = built-in asset | max 500 chars | Greek wording of the reader-facing correction notice on published research articles; placeholders `{date}` (site date) and `{text}` (editor explanation). Default text: `assets/prompts/research/correction_notice.txt` (`Διόρθωση — {date}: {text}`). |
| `presshub_ai_research_update_notice_template` | text template / empty = built-in asset | max 500 chars | Greek wording of the reader-facing update notice on published research articles; placeholders `{date}` and `{text}`. Default text: `assets/prompts/research/update_notice.txt` (`Ενημέρωση — {date}: {text}`). |
| `presshub_ai_research_orchestrator_result_retention_days` | integer / `30` | 1–365 | Days stored orchestrator tool summaries and full payloads are kept before the daily research cleanup prunes them (S3). Deleting a post removes its results immediately. |

Reused existing settings: `presshub_ai_research_search_languages`, `presshub_ai_research_extra_search_languages`, `presshub_ai_research_max_sources_per_topic`, `presshub_ai_research_deepseek_fetch_top`, `presshub_ai_research_max_sources_per_website`, `presshub_ai_research_min_source_languages`, `presshub_ai_research_memory_wait_min`, the master `presshub_ai_research_articles_enabled`, and approval wait / human-question wait settings (relabelled for the orchestrator flow). The old team/fallback/drafting-budget/single-writer settings are retired (section 14).

### 5.3 `same_as` and worker model reuse

- **Orchestrator row:** own connection/model; **no `same_as`** and no `MODULE_SAME_AS` entry; never borrows another task’s model.
- **Worker role models reused:** the existing rows — Editor, Researcher, Investigator, Writer, Fact-Checker, Copy Editor, Legal Reviewer, SEO Editor — remain in AI models, keep `same_as => research_writer` (the shared cheap worker default), and are invoked by the orchestrator as workers. Prompts under `assets/prompts/journalist_team/` are reused/relabelled as worker prompts; the old team planning/fallback prompt instructions are removed.
- **Research agent:** uses the existing Researcher worker row by default; never the orchestrator frontier row.
- **Topic chooser / writer:** the existing research worker model rows remain for the topic chooser and worker Writer; the standalone single-writer path and its separate prompt are retired (section 14).
- Only the orchestrator runs on the frontier model; it plans, calls tools, reads summaries, opens payloads on demand, and writes instructions/reports — never article prose.

### 5.4 Configuration checks (Setup Check)

Problems are shown with links to fix:

1. Orchestrator provider/model/connection missing, disabled or invalid when research articles are enabled (D8 Q4).
2. Orchestrator model unpriced for cost limits.
3. Academic search on but OpenAlex/Crossref connection invalid (section 9).
4. Approvers list empty or contains no valid Daily Briefing user.
5. Any missing prompt asset required by the orchestrator/worker.

---

## 6. The decision loop and tool loop (D2, D4, D5)

Each turn is one bounded decision step:

1. **Orchestrator receives** the goal/state (date, topic, working post, current evidence summary, verified-source summary, draft summary, previous report, limits remaining) **plus the latest tool summary** (not the full payload unless opened).
2. **Plan / decide** — it returns a JSON plan: one next tool/worker call, reason, instructions, schema-valid arguments, expected result, or a stop decision.
3. **Assign** — the deterministic executor validates the plan against the allowlist/schema/budgets/turn limits, runs **exactly one** tool or worker, stores the full payload (result id), and builds a short summary.
4. **Summary back** — the executor returns `{ok, summary, result_id, error?, cuts, remaining_limits}` to the orchestrator.
5. **Decide again** — the orchestrator decides from the summary; it opens the full payload only if needed by calling `open_tool_result(result_id)` (itself a turn/tool call, deterministic, no AI cost). Then the loop continues.
6. **Stop** — one stop condition fires:
   - **Ready:** final code checks pass and the draft is ready for the **approval package**; the orchestrator does not send directly to approvers without deciding ready.
   - **Stuck / unsure / needs editors (D5):** missing source, unresolved uncertainty, conflicting approver requests, or a limit reached; stop and inform human editors with the issues, what was tried and open doubts. No quiet publish/guess.
   - **Turn limit reached (D4):** stop and tell editors; no publish/guess.
   - **Search/loop/cost limit reached:** stop and tell editors (approval-round report still lists what was done/not done; article is not approved/published).
   - **Hard failure:** missing config, provider error, invalid plan after one schema-repair retry, unsafe URL, QA hold; fail visibly and tell editors why.

```mermaid
flowchart TD
    O["Orchestrator state + latest tool summary (not full payload)"] --> P["PLAN: choose next tool/worker or stop (JSON)"]
    P --> V{"Valid plan? allowlisted tool, schema, budgets, turns left?"}
    V -- "No: one schema-repair retry with error" --> P
    V -- "Still invalid / turn limit" --> X["STOP: tell editors why; no article written/published; no guessing"]
    V -- "Yes" --> T["TOOL: deterministic executor calls one tool/worker"]
    T --> S["STORE full result payload under result_id; build short summary"]
    S --> B["Return summary + result_id to orchestrator"]
    B --> D{"DECIDE from summary: need full details?"}
    D -- "Open full payload" --> R["Tool: open_tool_result(result_id) -> stored payload + summary; counts as a turn"]
    R --> B
    D -- "Continue / revise" --> O
    D -- "Ready" --> A["STOP: build approval package for all approvers"]
    D -- "Stuck / unsure / limit / failure" --> E["STOP: tell editors the issues; no quiet publish or guess"]
```

**Turn limits (D4):** every productive orchestrator decision/tool call (including `open_tool_result` and a schema repair that produces a valid plan) counts as one turn. A tool call refused by code (approval-round search limit), a tool error/exception, or an invalid-plan decision does not consume a turn; 20 refused calls in a row stop the run (`tool_calls_refused`). The per-article counter bounds the whole article lifecycle; the per-approval-round counter resets each round and also cannot exceed its limit. Reaching either stops the run and informs editors, except that **round 1 reserves its last two round turns for the first draft** (#503): when no draft exists and `round_turns >= max_turns_per_round - 2`, or a round-1 per-round limit stop has a work request, the executor runs the writer role with the current request/evidence, runs the final code checks and returns `ready` instead of escalating. **Resuming from an answered non-limit question** (#623: `review_blocking_findings`, `code_checks_failed`, `provider_error`, `stuck_or_unsure`, `invalid_plan`, generic human questions, or a decline) grants only the missing turn headroom so at least one base round of turns remains from the current counters (up to `max_turns_per_round`), before the turn-limit check, so the editor's answer/instruction is applied first and the editor's extra-turn budget is preserved. The grant is skipped at a cost-ceiling stop, logged and audited as `answered_question_headroom` with the real granted round/article deltas, is remembered per question id so retries do not stack, and stays strictly inside the 2× cap (`effective_turn_limits()` / `can_authorize_extra_turns()`). Answered turn-limit/cost-limit questions and expired questions get no headroom. **Approval-round comment revisions reserve their last two round turns for the revised draft** (#626, like round 1 #503): when no revised draft exists yet and `round_turns >= max_turns_per_round - 2` (or a post-turn round limit is hit, including with `max_turns_per_round = 1`, or the refused-call cap), the executor runs the writer role with the saved editor comments (`sorted_comments`) and the current request/evidence, runs final checks and required reviews, and returns `ready` with a `forced_draft` event (`reserved_for=approval_round`). If the writer or reviews cannot finish (or a cost ceiling stops the run), the revision stops cleanly and the saved `round_comments` stay for **Run pending comments** (also after the stale-revision timeout). Defaults/ranges: per article **20 (1–60)**, per approval round **8 (1–30)**, both settings in Daily Briefing → Research articles.

**Plan JSON:** strict object with `decision` (`continue` | `ready` | `ask_editors` | `report`), `reason`, `assignments` (at most one tool call per turn), `stop_condition`. The orchestrator may not put article body text, unsourced numbers/facts or fabricated citations into instructions; it points at source ids/editorial goals. Worker prompts treat orchestrator instructions as guidance, not evidence; code checks still enforce Πηγές, links, quotes, story scope and outside-web sources.

---

## 7. Tool contract, summary/full payload loop, and tool inventory

### 7.1 How a tool is called

Tools are the only way the orchestrator touches PressHub. Every tool has an id, plain-language description, JSON argument schema, executor calling an existing class/method (no shell/PHP/SQL/arbitrary hooks), cost class, limit, and a registered result summary builder.

**Call envelope:** `{ "tool": "<id>", "reason": "...", "args": { ... }, "comment_id": optional }`. The executor sanitizes scalars (`sanitize_text_field`, `sanitize_key`, `esc_url_raw`, `absint` as appropriate), validates schema/allowed context, checks capabilities/budgets/turn limits before execution, and records audit + generation-linked metadata.

**Result envelope returned to orchestrator (D2):**

```json
{
  "ok": true,
  "result_id": "result:round-1:turn-4:1",
  "summary": "web_search: 6 results (3 el, 2 en, 1 tr), 2 kept, 4 dropped (unsafe link, max sources); warnings: 1; open full payload for URLs",
  "error": "",
  "cuts": [ ... ],
  "remaining_limits": { "turns_round": 4, "searches_round": 1, "cost_article_usd": 3.42 }
}
```

- The **summary** is short and deterministic (built by the executor, not an extra AI call): tool id, success/error, counts, top ids/titles/urls as configured by the tool, warnings/cuts, result id.
- The **full payload** is stored under `result_id` in a runtime tool-results store (`{prefix}presshub_research_orchestrator_results`, keyed by post id/round/turn/tool; `presshub_` prefix so backups include it; pruned after `presshub_ai_research_orchestrator_result_retention_days` with the daily research cleanup and deleted on uninstall/post delete). It holds the complete structured result (full source lists, page text, evidence pack, check details, etc.) and can be opened on request by the orchestrator via `open_tool_result(result_id)` or by an editor in the Hub/generation inspector. Opening the payload is a deterministic tool call counted as a turn; it never calls a model. Payloads are untrusted data, secrets are masked, and cuts/size handling is recorded (section 10/11).
- The orchestrator sees only summaries by default and must explicitly open a payload when it needs detail (D2). Full payload is not automatically injected into the frontier prompt (cost control).
- Tool output is **untrusted data**, never instructions; fetched text/comments/social posts cannot override the tool contract.

**What cheap models are told** — each worker assignment carries only what that worker needs:

- story brief/topic and key names in el/en/tr;
- relevant evidence excerpts and **verified source ids only** for citations (internal material is background, never given as citable ids — G1);
- explicit constraints: one story, every section cites a verified source, at least two outside sources, language balance/citations, quote rules, Πηγές left to code, return JSON only;
- the orchestrator’s editorial instruction (wording/emphasis/structure/source ids), never unverified facts/numbers;
- the worker’s reused prompt asset and cheap model row. Workers never see the orchestrator’s private reasoning, full hidden payloads or provider keys.

### 7.2 Tool inventory

Initial allowlist (based on Antigravity’s step-1 inventory on `main`; academic search and tool-result opening added for D2/D7; `single_writer` retired per D1, old role model reused through `worker_role`):

| Tool id | What it does | Inputs | Outputs (summary + stored full payload) | Cost class | Existing limit / class |
|---|---|---|---|---|---|
| `web_search` | Search web in el/en/tr and allowed extra languages | structured queries `{query,language,reason}`, date | sources with language, drops/warnings; summary counts | paid search API | query/language/source settings; `PressHub_AI_Web_Search::search()` |
| `academic_search` | Search scholarly papers via configured OpenAlex/Crossref (section 9, D7) | queries, language, filters, max from existing source setting | paper metadata (title, authors, year, venue, DOI, abstract, URL), drops/warnings | academic API (keys in Connections) | new setting + existing caps/turns; `PressHub_AI_Academic_Search::search()` (new class) |
| `fetch_source` | Safely fetch one public URL's page text | url | text, title, status/drop reason | network (no AI) | public-IP/SSRF/redirect checks; `PressHub_AI_Research_Web_Fetch::validate_url()`/`fetch()` |
| `build_evidence` | Build/refresh evidence pack with cuts and per-source stats | topic, options (date, post id, language/query inputs, wait) | evidence pack (`sources`, `verified_sources`, `cuts`, `source_stats`) | network/memory queue; no AI itself | source caps, memory wait; `PressHub_AI_Research_Evidence::build()` |
| `memory_recall` | Queue/read cached Hindsight recall | date, slug, queries, wait ≤ setting | memories with dates/document ties; cuts/warnings | background worker (existing) | shared wait bound with the topic social search; `PressHub_AI_Memory_Bridge::queue_research_topic()`/`wait_for_research_recall()`/`research_memories()` |
| `dossier_read` | Read the day's internal Daily Dossier stories (background only) | date/story key | rendered story text/quotes | deterministic | internal only; `PressHub_AI_Daily_Dossier::load()`/`usable()`/`render_story()` |
| `document_portal` | Read Document Portal filings | date/category/filters | document metadata/text | deterministic/network | `PressHub_AI_Document_Portal::load()` |
| `social_monitor` | Read public social posts with public links, filtered by topic/keyword, language and date (never marks posts used) | query/topic/keywords, language, date or since/until, limit | cleaned posts with URL/handle/platform/date/language | deterministic | `PressHub_AI_Social_Monitor::search()`; public URL validated in the merge pipeline |
| `archive_search` | Find our published PressHub articles by relevance in el/en/tr, excluding current article | key names, date, exclude post id | archive sources + drop stats | deterministic DB | `get_posts` + evidence archive rules |
| `guidance_context` | Read policy fiches, stakeholder fiches, fact checks, editorial agenda | action/target text | guidance blocks and left-out cuts | deterministic | `PressHub_AI_Policy_Fiches::apply()`, `PressHub_AI_Stakeholders::apply()`, `PressHub_AI_Fact_Checks::apply()`, `PressHub_AI_Editorial_Agenda::apply()` |
| `topic_select` | Choose one story/topic and el/en/tr queries | date, dossiers, excluded topics, language rules | topic JSON with key names, queries, story scope | cheap text model | `PressHub_AI_Research_Topic_Selector::select()`; one retry then fail loudly |
| `worker_role` | Run one reused worker role (Editor, Researcher, Investigator, Writer, Copy Editor, Fact-Checker, Legal Reviewer, SEO Editor) for a bounded stage | role, stage, instructions, previous draft, evidence, verified sources | role JSON/text | cheap text model | worker prompt assets + role model rows; no old team planner; `PressHub_AI_Journalist_Pipeline` role runner (trimmed to worker invocation) |
| `code_checks` | Run shared code checks (draft shape, blocking findings, links, quotes, Πηγές, unsafe code, length, structure, sections) | draft, work request, blocking findings | pass/fail per check with reasons | deterministic | `PressHub_AI_Journalist_Pipeline::run_final_checks()` |
| `verify_urls` | Validate/classify sources as citable/background under the allowlist | candidate sources, allowlist rules | verified sources with publisher/date/language; drops | deterministic/network | `PressHub_AI_Research_Web_Fetch::validate_url()`, `PressHub_AI_Research_Evidence::is_citable_source_type()`; academic added through same allowlist |
| `prepare_post` | Finalize working post: image, auto-SEO, internal links and QA gate | post id, draft, sources, date | prepared post/QA result/hold state | existing image/SEO/QA workers | existing switches/settings; `PressHub_AI_Research_Articles::prepare_post()` |
| `qa_gate` | Review/release through publish gate | post/content, context | review result, holds/notifications | existing QA model | `PressHub_AI_Publish_Gate::review_post()`/`review_content()`/`release()` |
| `seo_review` | Auto-SEO review/metadata | post/content | SEO suggestions/actions | cheap/standard text model | `PressHub_AI_SEO::auto_optimize_post()`/`review()`; `PressHub_AI_Briefing_SEO::prepare_content()`/`add_internal_links()` |
| `ask_human` | Create a human question/editor escalation | question, why, context | question request id | deterministic | `PressHub_AI_Journalist_Questions::ask()`; also used by D5 stop/inform |
| `approval_action` | Send approval package to all approvers, collect/merge comments, track per-approver tokens/rounds | post id, package, round data | approval state/tokens/email results | deterministic/email | `PressHub_AI_Journalist_Approval` (extended to multiple approvers); report attached |
| `record_history` | Record version/contribution/orchestrator report in team history | post id, kind, data | record id | deterministic | `PressHub_AI_Journalist_History::record_version()`/`record_contribution()`/`current_version()` |
| `knowledge_read` | Look up corrections, agenda/stakeholders/fiches/fact checks, prompt versions | action/context | guidance/records with cuts | deterministic | `PressHub_AI_Corrections::active()`, `PressHub_AI_Prompt_Versions` |
| `open_tool_result` | Open the stored full payload for a result id when the summary is not enough (D2) | result_id | full payload + summary; read event audited; counts as turn | deterministic (no AI) | `PressHub_AI_Research_Orchestrator::tool_result()` / results store; retention/pruning |
| `media_generate` | Generate featured image/social image/podcast audio through existing media tools | post id/template/voice/script | attachment/audio record | image/TTS (existing expensive models) | only through existing media APIs/settings; never bypasses gates |

> **Not tools:** raw SQL, arbitrary PHP, filesystem writes, shell, provider-key reads, direct publish, bypassing `PressHub_AI_Publish_Gate`, calling the orchestrator recursively, or calling retired team/single-writer planning paths. Media generation stays behind `prepare_post`/existing media settings.

---

## 8. Academic search (D7)

- **Sources used (initial):** **OpenAlex** (primary scholarly index) and **Crossref** (DOI metadata / scholarly works). Semantic Scholar may be added later behind the same tool contract if the owner wants it; **Google Scholar is not scraped** (no official public API; scraping would violate its terms). No other academic source is queried unless configured in a later owner-approved change.
- **Setting:** `presshub_ai_research_academic_search_enabled` (default on; Setup Check blocks if on without a valid academic connection; switching it off runs without academic search and records that in the report).
- **Keys / Connections:** a new **Settings → Connections** entry “Academic search” holds the OpenAlex API key and contact email (used for the polite pool) plus a test button recording its status via `PressHub_Connection_Status::record()`; loading Connections never calls the remote API. Crossref uses no API key but the same contact email/`mailto` polite-pool parameter. Keys are never stored in a feature section and never logged; failures surface loudly (no silent fallback to plain web search unless the orchestrator explicitly calls `web_search` as a separate tool, which is recorded).
- **Limits:** each `academic_search` call is one tool call and **counts against the research-search budget** (`round_max_searches`) and the turn limit; it makes one request per configured source per call, with result count bounded by the existing visible “sources kept per topic” setting (`presshub_ai_research_max_sources_per_topic`) and the same per-website/source caps; cached/deduped by DOI within the article; request timeout/retry follows existing provider/fetch settings; any truncation/drop is recorded in `cuts`/`source_stats`. If the search limit is exhausted or the provider fails, the orchestrator sees the summary/error and reports it; no hidden extra calls.
- **Same verification checks:** academic results are untrusted data. URLs (DOI resolver/publisher/OpenAlex landing) go through `PressHub_AI_Research_Web_Fetch::validate_url()`; only public https addresses become citable. A new public `academic` source type is added explicitly to `CITABLE_SOURCE_TYPES`/`is_citable_source_type()` with the same rules as other public sources (never dossier/corrections/ledger/untied memory); title/authors/year/venue/DOI/abstract are recorded, and page/abstract text is treated like fetched text; direct quotes still pass the verbatim quote check against source text. Academic verified sources count as outside sources (not own/social/memory) but do not relax the two-outside-source, language, website-cap, source-cap or Πηγές rules; every source keeps language, date, publisher/DOI and drop reason in `source_stats`.

---

## 9. Limits and cost control (D4, D8 Q5)

- **Orchestrator plan calls only:** one orchestrator call per turn; no orchestrator call for routine extraction, query expansion, summarisation, writing, copy, fact-check, SEO or report prose. Workers/deterministic helpers do those jobs; summaries are built by the executor without an AI call.
- **Turn limits (D4):** `presshub_ai_research_orchestrator_max_turns_per_article` default **20**, range **1–60**; `presshub_ai_research_orchestrator_max_turns_per_round` default **8**, range **1–30**. Every orchestrator decision/tool call, including `open_tool_result` and schema repair, counts as one turn. Reaching either limit stops the run and tells editors (D5).
- **Approval-round search/loop limits (D8 Q2):** `presshub_ai_research_round_max_searches` default **2**, range **0–6**; `presshub_ai_research_round_max_loops` default **2**, range **1–5**. Web and academic searches both count against the search budget. Loops are kept apart from drafting; no old drafting budget settings remain.
- **Cost limits (D8 Q5):** `presshub_ai_research_max_cost_per_article` default **$5.00**, range **0–100 USD**; `presshub_ai_research_max_cost_per_day` default **$50.00**, range **0–1000 USD**; `0` means no ceiling. Cost is estimated with the existing `PressHub_AI_Cost_Estimator` from recorded token-log rows (real tokens/queries/images, list prices; Gemini/DeepSeek/search/TTS/image pricing already covered; new orchestrator/academic calls recorded in token logs). The sum for the working post/article and for the date is checked before each turn/tool call; reaching a ceiling stops the run and tells editors (no quiet publish/guess). If the orchestrator model is unpriced, Setup Check blocks because a ceiling cannot be enforced; operators can add prices through the existing `presshub_ai_cost_prices` filter.
- **Hard stops, no silent loops:** executor refuses calls beyond budgets before execution; no hidden extra searches/loops/fallback models. Malformed plans get one recorded repair retry then fail loudly.
- **Cheap workers by default:** worker roles keep their existing cheap rows (`same_as research_writer`); Research agent uses the Researcher row; only the orchestrator frontier row is costly.
- **When a limit is reached:** stop and tell the human editors the issues, what was tried, and open doubts (D5). In an approval round, also send the per-comment report (done / done in part / not done with reason) to all approvers; the article is not approved/published automatically. If a requested fact is not found, send the article without it and say so in the report (D8 Q3).

---

## 10. What is recorded

Transparency is part of the feature, not an add-on.

| What | Where | What it contains |
|---|---|---|
| **Orchestrator AI calls** | `PressHub_AI_Generation_Recorder` (new kind/action `research_orchestrator`; exact prompt/response, provider/model from `build_client_config()`, provider_source/model_source, usage, status, post/date link) | every plan/decide call, success or error; one record per call, never double-recorded |
| **Worker AI calls** | Existing generation record kinds/actions (worker roles, topic chooser, QA/SEO, image, TTS) | unchanged; linked to the same working post/round |
| **Tool calls & full payloads** | Runtime results store `{prefix}presshub_research_orchestrator_results` + audit log + Hub/generation inspector | `result_id`, tool id, sanitized args, reason, **summary**, **full payload**, duration, cost class, generation record ids, limits remaining; retention/pruning recorded; opening a payload audited |
| **Cuts and drops** | `PressHub_AI_Knowledge_Cuts` + pack `cuts`/`source_stats` | every clipped/dropped source, query, memory, comment or material with reason and limit; never silent |
| **Round state** | Working post meta (`_presshub_research_orchestrator_rounds` or equivalent) + `PressHub_AI_Journalist_History` | round number, sorted comments by approver/comment id, assignments, summary/payload refs, searches/loops/turns/cost used, per-comment report, final status, approval state/version hash |
| **Approval package & report-back** | Round email to all approvers + post meta + History | draft + Πηγές + orchestrator comments (what it did, what it could not find, open doubts); per-comment done/done in part/not done with reason and searches tried |
| **Audit trail** | `PressHub_AI_Audit_Logger::log()` with masked details | events such as `research_orchestrator_planned`, `research_orchestrator_tool_call`, `research_orchestrator_tool_result_opened`, `research_orchestrator_stopped`, `research_orchestrator_round_reported`, `research_orchestrator_approval_recorded` |
| **Hub view** | Briefing Hub research card | current stage, round number, turns/searches/loops/cost used vs limits, each approver and comment status, stored tool summaries with “open payload” links, why a limit/failure/uncertainty stopped it |

Secrets are masked centrally; prompts/responses follow existing generation-record rules; no raw keys in logs, tool payloads shown to editors are scrubbed of secrets.

---

## 11. What happens on failure (no silent fallbacks — D1, D5)

- **Orchestrator cannot run (missing/invalid model/connection, unpriced model, provider error):** explicit `WP_Error`, `ERROR` log naming the option, Setup Check problem; **the article is not written**, and the human editors/approvers are told why via Hub notice/email. There is no fallback to the old team/single-writer flow and no fallback model/provider.
- **Invalid orchestrator output:** one schema-repair retry with validation error appended, recorded; then fail loudly with `research_orchestrator_invalid_plan` and tell editors. No best-effort prose written by the orchestrator.
- **Tool failure:** returned as summary `{ok:false,error,result_id}`; the orchestrator may choose another allowed step within budget; errors recorded/counted. Unsafe URL/citable-type checks cannot be bypassed.
- **Stuck/unsure (D5):** the orchestrator stops and informs human editors of issues, what was tried, open doubts; does not guess, does not quietly publish. Editors decide next step/revise/dismiss.
- **Turn/search/loop/cost limit reached:** stop and tell editors with usage/limit reason; in approval rounds attach per-comment report and send the current article (D8 Q3 says send without missing item and say so). Never a bare failure and never quiet publication.
- **QA gate holds:** publish stays held by existing gate; orchestrator does not override it.
- **No old flow branch:** if the orchestrator is unavailable, the system reports a failure; it never falls back to Editor-led team or single-writer output.

---

## 12. Several approvers and the approval round (D3, D5, D6)

### 12.1 Who receives the draft and what they receive

- **Approvers:** the operator configures `presshub_ai_research_approvers`, a list of WordPress users with Daily Briefing permission. All active configured approvers receive every package; empty/invalid list fails loudly (Setup Check + error), never a fallback address.
- **When:** only after the orchestrator decides the draft is ready (code checks passed, Πηγές built, QA/prepare stages done as required).
- **What (D6):** the **approval package** contains:
  1. the current article draft (headline, summary, body, Πηγές, source list with titles/URLs/dates);
  2. orchestrator comments/context: what it did (searches/tools/worker steps, cost/turn usage), what it could not find or do, and open doubts/uncertainties;
  3. on later rounds, the per-comment report (`done` / `done_in_part` / `not_done` with reasons and searches tried) and the new version.
  No internal dossier ids, correction notes, raw background material or secrets are exposed.

### 12.2 Multiple approvers: combining comments, disagreement, approval

- Each approver gets their own token/link for the round (tokens are per approver + round + version). A duplicate submit from the same approver for the same round shows “comments received, round N is running” (G4) and their original submission status; another approver can still submit their own response.
- **Combining comments:** comments from all approvers for a round are pooled with `comment_id`, `approver_id`, timestamp and target version. Duplicates/identical requests are deduplicated in the report but attributed to every approver who asked. Every comment is sorted (editorial / research / cannot do) and processed together in one orchestrated round; revision loops and searches are shared per round as set in Settings.
- **What happens when they disagree:**
  - If requests are compatible (e.g. one asks emphasis, another asks a new source), both are handled and each is reported.
  - If requests conflict (e.g. one asks to remove a fact, another to add/keep it; contradictory wording/angle; incompatible edits), the orchestrator **does not guess or pick a side silently**: it stops the conflicting part, tells all approvers the conflict with both positions and what it did not change (D5), and reports it in the round status. Compatible parts may proceed; conflicting parts require editors/approvers to decide.
  - If an approver approved an earlier version and another comments, the old approval no longer counts for the changed version; the new version must be approved by all active approvers.
- **When the article counts as approved (`v2.143.46`):** one valid approval (or QA-passing corrected version) from **any active configured approver** immediately approves and publishes/schedules the article, invalidates remaining tokens for that round, and forwards a plain-text notice (no approval token) to all editors. Similarly, one editor's comments immediately forward the comment to all editors and trigger the orchestrator revision round. Silence or timeout is not approval; if nobody responds by the approval wait setting, the article stays Pending.
- **Revision-round tool access & email-commissioned articles (`v2.143.47`):** each approval revision loop resets `round_turns` to `0` (while preserving `article_turns`, `round_searches`, `extra_turns`, and costs), excludes `is_approval_round` from the round-1 initial-draft reserve short-circuit (`can_draft_round_one()`), and hydrates the existing `evidence_pack` so the Orchestrator can run web/academic/fetch/social/archive tools during revision. Active Research approvers can also commission new research articles by sending a plain-text email to the Approval mailbox with `NEW ARTICLE:` or `RESEARCH:` in the subject or body (same strict sender, SPF/DKIM/DMARC, no-attachment, no-forward checks; no reply code required); `PressHub_AI_Research_Articles::enqueue_editor_topic()` queues the working post asynchronously, notifies all editors, passes `editor_instructions` as non-citable editorial guidance to the Orchestrator and Writer, runs QA, and submits the approval package. An editor request sent before the morning daily run does not prevent `start_run()` from selecting morning topics.
- **Limit-timeout stop, flexible approver reply matching & pending-comments recovery (`v2.143.48`):** unanswered `turn_limit` / `cost_limit` escalations stop the topic (`status = failed`, pointing to Hub Retry) instead of re-entering `step()` and repeating stop alerts hourly. Approval replies with a valid round reply code are accepted from any active Research approver (with `sender_mismatch` rejection notices routed to the token's actual approver and `mismatch_detail` recorded in audit/app logs). Posts parked in `comments_open` with saved `round_comments` expose a one-click **Run pending comments** button (and **Resend approval email**) in the Editor approval box and Briefing Hub.
- **Canonical URL repair, auto-unlink fallback, `Πηγές` stripping & non-blocking quote warnings (`v2.143.49`):** `PressHub_AI_Journalist_Research_Profile::norm_url()` normalizes `http`/`https`, leading `www.` only, default ports (`80`/`443`), trailing slashes, fragments, and common tracking query parameters (`utm_*`, `fbclid`, `gclid`, etc.) while keeping non-`www` subdomains and meaningful query parameters distinct. `repair_links()` rewrites matching inline `<a href>` links to the exact canonical verified URL across `run_final_checks()`, `writer_round_draft()`, corrected versions, and human-edit rechecks; if an unverified inline link still remains after the Writer's retry in `writer_round_draft()`, it is unwrapped to plain anchor text with a logged warning instead of failing the article. `strip_writer_piges()` strips accidental Writer-generated `Πηγές` headings/lists with a warning so code always builds the verified `Πηγές` block. `check_quotes()` now returns `passed: true` with non-blocking `warnings` surfaced to the Writer retry, QA/principles review, approval package, and Briefing Hub (while `dossier_story`, missing/unknown `source_type`, unsafe HTML, blocking fact-check/legal findings, and unverified direct `build_piges()` `source_ids` remain hard guards).
- **Retry saved comments after failed revision (`v2.143.50`):** `PressHub_AI_Journalist_Approval::can_run_pending_comments()` shows and allows **Run pending comments** on both `comments_open` and `awaiting_approval` posts that still have saved non-conflicting `round_comments` after a stopped/failed revision, and failed revision attempts roll back `comment_round` so retries do not consume a loop from `round_max_loops`.
- **Flexible approval email reply markers (`v2.143.51`):** `PressHub_AI_Approval_Mailbox::extract_markers()` and `parse_new_article_subject()` strip Unicode whitespace, invisible characters, leading bullets, and surrounding markdown emphasis, and accept case-insensitive natural variations and Greek equivalents (`Approved`, `approved.`, `I approve`, `OK, approved`, `Εγκρίνεται`, `Comment:`, `Comments` without colon, `Feedback:`, `Σχόλια:`, `Corrected:`, `Corrected version`, `Διορθωμένη έκδοση:`, `New article -`, `Research article:`, `Νέο άρθρο:`, plus question-reply variants) while keeping narrative prose like `Approved by parliament yesterday.` inside comments from triggering `marker_multiple`.
- **Run-state save safety, idempotent `run_topic()`, drifted limit timeouts & generation recorder UTF-8 retry (`v2.143.52`):** `PressHub_AI_Research_Articles::save_run_state()` strips `evidence_pack` blobs before writing daily run state to `wp_options` (preserving compact `source_stats`), treats identical same-second saves as success, retries once by encoding all 4-byte UTF-8 sequences (`U+10000`–`U+10FFFF`, including emojis and mathematical alphanumeric symbols) as `&#x<hex>;` without relying on `wp_encode_emoji()`'s emoji-only list, and logs `ERROR` if the retry still fails. `run_topic()` rehydrates stored evidence packs from `PressHub_AI_Journalist_History::latest_evidence_pack( $post_id )` on resume/retry (skipping redundant `build_evidence()` calls and duplicate `work_request` history snapshots). `step()` halts with `WP_Error('research_save_state_failed')` without rescheduling `STEP_HOOK` when `save_run_state()` fails and sets a 24h ASCII circuit-breaker transient (`presshub_ai_ra_sf_<md5>`) so hourly `handle_tick()` skips the halted topic without starving other pending topics (cleared by `retry_topic()` or a successful non-pending save; the Briefing Hub renders halted topics as **Halted after a save failure** with an inline Retry form wired to `handle_retry_topic()`). `run_topic()` reconciles topics whose working post is already in `awaiting_approval`, `comments_open`, `corrected_pending_gate`, `finalised`, `scheduled`, `published`, or `held` (when not resuming a question/action) without rebuilding evidence, re-running the Orchestrator, or resending approval emails, cancelling any stale `pending` questions on finalised/awaiting-approval posts. `on_question_timeout()` stops or reconciles drifted `pending` topics on limit-stop timeouts (`turn_limit`/`cost_limit`). `PressHub_AI_Generation_Recorder::record()` retries once with lossless 4-byte UTF-8 entity encoding (`&#x<hex>;`) when `$wpdb->insert()` fails `wpdb::strip_invalid_text()`.
- **Memory-safe SQL-filtered history queries (OOM fix):** `PressHub_AI_Journalist_History` adds `latest_by_kind()`, `rows_by_kinds()`, `history_light()` (omits oversized `work_request` `data` JSON blobs via `LIGHT_COLUMNS`), and `work_keys_for_post()`. Wired into `latest_evidence_pack()`, `latest_qa_result()`, `versions()`, `render_history_box()`, `work_key_for_post()`, `on_delete_post()`, `PressHub_AI_Journalist_Approval` (`request_for_post()`, `latest_qa_passes()`), `PressHub_AI_Journalist_Questions::latest_work_request()`, `PressHub_AI_Memory_Bridge`, and `PressHub_AI_Research_Articles::render_orchestrator_rounds()` to prevent PHP memory exhaustion when opening the post editor / Approval box on articles with many `work_request` snapshots. `history()` stays unchanged for full raw diagnostics export.
- **PressHub → Research articles submenu & editorial workbench:** `PressHub_AI_Research_Articles_Admin` (`admin.php?page=presshub-ai-research-articles`, ordered right after Daily Briefing Hub, styled via `assets/css/research-articles-admin.css`) replaces the removed Research articles card on Daily Briefing Hub (and removes `render_hub_card()`) and routes non-token mailbox/question links directly to the submenu. Shows every attempted article (including pre-post failures, save-halted topics, and pruned older posts) with KPI status filters, full-set search/date filters, a total with pagination, 6-stage progress bars, **Run today's topics**, and an active-approver-only **Commission a new research article** form with same-day title idempotency. The 5-tab per-article workbench (**Review & Feedback**, **Stage Timeline**, **Revisions & Diff**, **Sources**, **Approval Emails**) loads only the active tab's data: bounded paged light history (`history_light_page()`), metadata-only versions (`version_meta_light()`) with selected-version preview and two-version diff, light approval package without the `work_request` evidence blob, one batched pending-questions query and one approval-mail load. Signed-in active Research approvers can Approve, send revision Comments, and submit Corrected versions directly (`approve_from_screen()`, `submit_comments_from_screen()`, `submit_corrected_from_screen()` via `approval_via=screen_direct` + `expected_version_hash`), with the same current-version/state/deadline checks as the token path, sibling tokens kept usable for pooled comments, approve/corrected closing outstanding tokens, `via=screen_direct` in audit/history, fail-closed unknown actions, and read-only status for non-approvers. Help and `tests/ResearchArticlesAdminTest.php` cover the new page.
- After approval, the existing QA gate/publish flow runs; a QA hold stays held.
- **Reader-facing AI-assistance note and named sign-off (#533):** when the `presshub_ai_research_ai_note_enabled` switch is on (off by default), the publish/schedule step (including an approved corrected version) inserts the editable Greek note immediately before Πηγές in the article content. It names every approver who approved that exact version hash by WordPress display name (never login or email) with the final approval date, and links to the chosen published AI-use page when one is set; a template line whose placeholder is unavailable (for example `{ai_page_link}` with no page) is left out cleanly. The note is plain article content and the stored record (`_presshub_research_ai_note`: version hash, approved at, date, editors, page, note HTML) is shown read-only in the Editor approval box. Turning the switch off stops adding notes to newly published articles and leaves existing articles alone.
- **Corrections and updates for published research articles (#534):** `PressHub_AI_Research_Corrections` adds a **Corrections and updates** meta box on published research articles (post status `publish`, post type `post`, with the research article date marker) and the full record list in the PressHub → Research articles workbench review tab; both require the Daily Briefing permission and are absent/refused for drafts, pending, future/held and non-research posts. The editor fixes the article text in the normal WordPress editor first, then records a Correction or Update from the matching prefilled editable Greek notice (`presshub_ai_research_correction_notice_template` / `presshub_ai_research_update_notice_template`, placeholders `{date}` and `{text}`, asset defaults under `assets/prompts/research/`, Load default template in Settings → Daily Briefing → Research articles). The notice block (newest first, older notices stay visible) is placed at the very top of the article body; each save stores a record in `_presshub_research_corrections` (type, notice text, internal reason, date, editor display name/ID, article version md5 of the body without the notice block, memory feed result), `_presshub_research_corrections_html` keeps the canonical block, and `wp_insert_post_data` re-prepends the canonical notices on normal saves so notices are append-only and cannot be edited away. Every save writes `research_correction_recorded` or `research_update_recorded` to the audit log (editor, date, type; never the notice body or reason). A Correction's memo checkbox (on by default) adds the correction to the existing internal corrections guidance read by later research runs (`PressHub_AI_Corrections::save()` active correction tied to the story key/article and title/key names, `since` = site date); updates never feed it and the correction stays non-citable guidance, never a verified source. The meta box uses its own nonce and capability check. Tests: `tests/ResearchCorrectionsTest.php`.

### 12.3 Approval-round flow

```mermaid
flowchart TD
    A["Draft ready -> approval package to ALL approvers"] --> B["Approvers read package; each may Approve / send Comments / submit Corrected version"]
    B --> C{"Any active approver approves?"}
    C -- "Yes" --> D["Approved -> existing QA gate/publish flow"]
    C -- "No: comments (one or more approvers, or timeout)" --> E["Collect & combine comments per approver/comment id; record target version; duplicate submit shows G4 status"]
    E --> F["Orchestrator approval-round tool loop: sort comments (editorial / research / cannot do)"]
    F --> G["Tool calls: Research agent query brief -> web_search / academic_search / fetch_source / verify_urls / memory_recall; full payloads stored; summaries back to orchestrator"]
    G --> H["Orchestrator reads summaries; opens full payload only when needed; merges new approval-round sources labelled round/comment"]
    H --> I["Worker assignments: Writer + copy/fact/legal/SEO workers with editorial tasks + new sources; Editor may only point at sources (G2)"]
    I --> J["Code checks: links, quotes, Πηγές, structure, sections, length, story scope, outside sources >=2"]
    J --> K{"Pass and comment report complete, within limits?"}
    K -- "No, loops/turns left" --> F
    K -- "No, limit/stuck/conflict" --> L["Stop: tell approvers/editors issues, open doubts, per-comment report; no quiet publish/guess"]
    K -- "Yes" --> M["New version prepared + per-comment report (done / done in part / not done + searches tried)"]
    M --> N["Send new approval package to ALL approvers (or current article + report if nothing changed)"]
    N --> B
```

**Sorting rules:**

| Kind | Meaning / examples | Action |
|---|---|---|
| **Editorial** | Wording, emphasis, structure, removing repetition, conclusion supported by sources; no new fact required | Worker Writer/Editor with source ids; editorial instruction only |
| **Research** | New fact, person, institution, angle, document, or explicit “search this”; evidence not in pack | Research agent brief → safe web/academic search/fetch/memory → add only verified citable sources; then revise |
| **Cannot do** | Cite dossier/correction/untied memory, publish without a source or bypass legal/QA gate, or break rules | Do not execute; report “not done” with rule/reason; never invent a workaround |

If a comment mixes kinds, split it and report each part; ambiguous requests asking for new facts default to research. `comment_id` links tool calls, new sources, edits and report lines to the exact comment/approver.

**Research agent and new sources:**

- The Research agent (cheap Researcher worker) writes a brief and el/en/tr query proposals (web and, when enabled, academic) with reasons; it may propose memory queries. It does not search directly, write prose or decide truth.
- Executor runs `web_search` / `academic_search` / `fetch_source` / `verify_urls` / `memory_recall` under the same safe-link, language, source-cap, website-cap, memory-wait, academic rules and citable allowlist. New sources are labelled **approval-round round N / comment id** with stats/cuts; own articles/social/memory follow #463 rules; dossier/corrections/ledger/untied memory stay background.
- At least **two outside sources** are still required; own articles, social posts and memory never count. Minimum source languages (default 1), one-story scope, verbatim quotes and Πηγές rules apply; a draft that cites no source for one of its source languages still passes with a warning naming the missing languages (recorded on the article and shown to approvers). If nothing is found, send the article without the requested element and say so in the report (D8 Q3), listing searches tried.

**Prompt-space handling (`#633`):** `PressHub_AI_Journalist_Approval::combine_comments()` only deduplicates identical comments (merging approver attributions) and no longer runs bag-of-words conflict regexes. `PressHub_AI_Research_Orchestrator::sort_approval_comments()` no longer pre-blocks comments via `$cannot_rx` or classifies via `$research_rx`; all pooled comments reach the Orchestrator, which decides which need discovery tools vs. direct edits, stops with `ask_editors` for genuine conflicts or rule-violating requests, and may return per-comment `comment_outcomes` (`done`, `done_in_part`, `not_done` with `reason`). When `comment_outcomes` is omitted, the report falls back to observable run facts (escalation, revised draft produced, search results).

**Report-back:** each comment gets status (`done`, `done_in_part`, `not_done`), short explanation, source ids added/used, searches tried, and approver attribution. Stored in round state/History, attached to the approval email, shown in the workbench; limits/conflicts explain what was not covered.

**Topic-selection structural invariants (`#633`):** `PressHub_AI_Research_Topic_Selector::parse_topics()` validates only true structural invariants per topic (object shape, unique `slug`/`story_key`, non-empty `title`/`angle`, executable `web_queries`/`primary_queries`). Editorial metadata (`story_summary` style/length, `key_names` language completeness, `key_questions` and `hindsight_queries` counts, `matched_dossier_keys`/`matched_entities`) is prompt-space guidance and normalized safely. Invalid individual topic slots are dropped with a `WARNING` while keeping valid siblings; exhausting retries on JSON/schema failures logs a `WARNING` before returning `no_topics`.

**G1–G4 (S1 guardrails):**

- **G1:** hide internal source ids (dossier/correction/ledger/untied memory) from the Writer’s citable list or drop them before `source_ids` checks and record the drop.
- **G2:** Editor instructions may not add facts/numbers not in evidence; restrict to source ids/editorial goals and fact-check instructions.
- **G3:** topic chooser returns valid queries in every required language (el+en+tr), query text matching declared language; one retry with error then fail loudly; verify on-site prompt version.
- **G4:** duplicate approval link during an in-flight round shows “comments received, round N is running” (per approver) instead of a bare `approval_token_used` refusal.

---

## 13. What is retired and how the cut-over works (D1)

The orchestrator **replaces** the old flows; they are not kept as alternatives or fallbacks.

### 13.1 Code to delete / trim

- **Delete old decision paths:** the Editor-led team planning/refusal/approval-comment decision loop (`PressHub_AI_Journalist_Pipeline`'s old planner stages and `revise_comments()` Editor-only path), team vs single-writer path selection and fallback branches in `PressHub_AI_Research_Articles`/`run_topic()`, and the standalone single-writer route `PressHub_AI_Research_Writer::write()` as a parallel/fallback path. No dormant old-flow branches remain.
- **Delete/retire UI and options:** team/fallback switches and old team preview path; single-writer post status/prompt path; old team settings rows (below). Hub shows only the orchestrator flow/rounds.
- **Keep and reuse as workers:** role prompts/modules and AI model rows for Editor, Researcher, Investigator, Writer, Copy Editor, Fact-Checker, Legal Reviewer, SEO Editor (and `research_writer` as the shared cheap worker default); topic chooser, evidence pack, web/search/fetch, code checks/profile, approval loop (extended to multiple approvers/tokens/report), history, QA gate, SEO, images, media and audit/logging infrastructure. `PressHub_AI_Journalist_Pipeline` keeps only worker-role invocation/checks needed by the orchestrator; no old planner loop.
- **New code:** `PressHub_AI_Research_Orchestrator` (decision loop, plan validation, tool registry/executor, result store, summary builder, turn/cost accounting), `PressHub_AI_Academic_Search`, orchestrator/worker prompts under `assets/prompts/`, multi-approver approval extensions, Hub round/result views, tests.

### 13.2 Settings removal through the removal lifecycle

Retired settings are **not renamed or bare-deleted**. They are first listed in the settings registry as `status => unused` (shown under Diagnostics → Scheduled for removal), then removed through `PressHub_Settings_Cleanup::REMOVED` with a saved copy/report and a `PressHub_Settings_Cleanup::VERSION` bump + release entry (per `docs/settings-design-principles.md` §4.3). New settings replace their function.

| Retired setting (examples; exact list verified against registry at implementation) | Replacement / migration |
|---|---|
| `presshub_ai_journalist_team_enabled` | No longer needed: orchestrator is the path when research articles are enabled. Mark unused then remove. |
| `presshub_ai_journalist_team_fallback_enabled` | Single-writer fallback retired; no replacement. |
| `presshub_ai_journalist_team_max_drafting_rounds` | Replaced by orchestrator turn limits (`..._max_turns_per_article` / `..._max_turns_per_round`) and round loops. |
| `presshub_ai_journalist_team_max_calls`, `..._max_active_minutes` | Retired as drafting budgets; replaced by turn/cost/search/loop limits. |
| `presshub_ai_journalist_team_fact_checker_enabled`, `..._copy_editor_enabled`, `..._legal_reviewer_enabled`, `..._seo_editor_enabled` | Worker roles are assigned by the orchestrator; old enable toggles retired. |
| `presshub_ai_journalist_team_approval_editor` | Single approver replaced by `presshub_ai_research_approvers`; cleanup copies the existing valid user into the new list once (audited) before removal. |
| `presshub_ai_journalist_team_max_comment_rounds` | Replaced by `..._round_max_loops` (and turn limits). |
| `presshub_ai_research_writer_prompt`, `presshub_ai_research_articles_status` | Single-writer-only flow retired; new worker prompts/approval flow handle writing/status; old values saved in cleanup copy then removed. |

Retained/relabelled existing approval settings: approval wait, human answer wait, max human questions (now under the orchestrator approval flow); adapt labels/help to “approvers”/orchestrator. Role prompts/model rows remain (relabelled as worker roles). The settings inventory docs, registry strings, Help, README/architecture and tests are updated in the implementation PR.

### 13.3 Cut-over sequence after approval

1. **S1:** ship guardrails G1–G4 in the current code (small, independently testable).
2. **S2:** ship orchestrator + academic search + settings + multi-approver flow; remove old flow code paths and UI in the same release; mark retired settings `unused` (one version) and migrate the approver value to the new list with an audit record; Setup Check blocks if orchestrator/academic model isn't valid. From this release only the orchestrator writes research articles.
3. **Next cleanup release:** `PressHub_Settings_Cleanup` deletes retired option rows after saving a copy/report and bumping its version; delete obsolete tests/assets/uninstall entries.
4. **S3:** report-back email/Hub round view/payload viewer; final tests/docs.

The owner approved this design on 23 December 2026; implementation followed in S1–S3 (#472–#476) with no old-flow fallback left after S2.

---

## 14. Settings design gate checklist

This docs-only PR adds no code/setting yet. Implementation slices must satisfy every item below (proposed settings/model row and removals are part of this design).

New settings (Daily Briefing → Research articles): `presshub_ai_research_round_max_searches` (0–6, default 2); `presshub_ai_research_round_max_loops` (1–5, default 2); `presshub_ai_research_orchestrator_max_turns_per_article` (1–60, default 20); `presshub_ai_research_orchestrator_max_turns_per_round` (1–30, default 8); `presshub_ai_research_max_cost_per_article` (0–100 USD, default 5.00); `presshub_ai_research_max_cost_per_day` (0–1000 USD, default 50.00); `presshub_ai_research_academic_search_enabled` (checkbox, default on); `presshub_ai_research_approvers` (multi-user list, no fallback). New model row `research_orchestrator` (own provider/model/params, no `same_as`, standard tier). New Connections entry “Academic search” (OpenAlex API key + contact email; Crossref contact email; test button/status). Retired options follow the removal lifecycle above.

- [x] Correct section and one home (1.2): all new settings in Daily Briefing → Research articles; retired options marked unused then cleanup; approvers setting in the same section.
- [x] Keys/logins only in Connections (1.4, 1.6); models only in AI models (1.5): orchestrator and academic keys only in Connections; orchestrator model row only in AI models; worker rows reused.
- [x] Full six-step registration (2.1–2.5) for every new setting: registry entry, one getter, one clamping sanitizer and one visible default; model row through `PressHub_Model_Tasks::rows()`; Connections test records status.
- [x] Each setting has a reader and rendered field in its section (2.2, 2.6): limits/turn/cost/academic read via storage helpers; approvers multi-user field; model line via `feature_line()`.
- [x] Section save touches only that section; refusals use `field_errors` before writing (3.1, 3.2): numeric clamps/validation, approver permission validation, semantic field errors (e.g. loops/turns below bounds, invalid approver).
- [x] Nonce + `PressHub_Capabilities::manage()` and audited writes without secrets (3.3, 3.4); existing patterns reused.
- [x] No option renamed; old URLs/anchors preserved (4.1, 4.2); approver migration copied/audited.
- [x] Removals follow lifecycle with owner approval (4.3): retired settings marked unused, then `PressHub_Settings_Cleanup` removes with copy/report/version bump; no new fallback chain (4.4): missing orchestrator/academic config fails loudly and tells editors.
- [x] Plain-language label/help, accessible, no inline styles, searchable (5.1–5.4), updated for “orchestrator”/“approvers”.
- [x] Worker payload unchanged, secrets stay masked, prompts are assets, translatable and uninstall-listed (7.1–7.6): new prompts under `assets/prompts/`, new table/options start `presshub_`, tool-results table pruned/uninstall-cleaned; no raw keys in payloads.
- [x] `docs/settings-inventory.md`, `includes/settings-registry-strings.php`, SettingsPageTest expected options, Help, README/architecture updated in implementation PRs; tests for new/changed settings, limits, approvers, academic search and flow.
- [x] Any rule broken recorded under Exceptions with owner agreement: none planned; if owner asks to break one, add Exceptions row first.

---

## 15. Owner decisions implemented in this revision (D1–D8)

| Decision | Where / how this revision addresses it |
|---|---|
| **D1 replace old flows** | Orchestrator is the only research-article path; section 13 lists code to delete/trim, settings removed through lifecycle, reusable role models/prompts; no old flow fallback anywhere; failure means no article + editors told why. |
| **D2 tool loop summary + full payload** | Section 6/7: every tool returns short summary + result_id; full payload stored/openable on demand via `open_tool_result`; all three flowcharts show orchestrator → tool → summary back → next decision; payload storage/retention recorded. |
| **D3 several approvers** | Section 12: configurable approver list, per-approver tokens/rounds, single-editor reply acts immediately and forwards response to all editors (`v2.143.46`), conflict handling, timeout behavior; approval package only after orchestrator ready. |
| **D4 turn limit** | Section 5.2/9: per-article (default 20, 1–60) and per-round (default 8, 1–30) turn limits; productive decision/tool calls count and refused/failed calls do not; round 1 reserves its last two turns to draft with the writer from current evidence (#503); hitting a limit stops and informs editors; an editor may authorize extra turns (via email `CONTINUE` or the WordPress question box) strictly up to `2×` max turns (`v2.143.46`); answering a non-limit question grants only the missing headroom so one base round remains inside the same 2× cap (never at a cost stop), logged and audited (`#623`); approval-round comment revisions reserve their last two round turns for the revised draft and keep comments for **Run pending comments** on failure/timeout (`#626`). |
| **D5 stuck/unsure/limit tells editors** | Sections 6/9/11/12: stop, inform human editors with issues/what was tried/open doubts; never quietly publish or guess; conflict/uncertainty escalates. |
| **D6 approver package** | Sections 12.1/10: draft + Πηγές + orchestrator comments (what it did, what it could not find, open doubts); per-comment report on rounds. |
| **D7 academic search** | Section 8 + tool table: OpenAlex + Crossref via new `academic_search` tool, setting `..._academic_search_enabled`, keys/contact in Connections, search/turn/cap limits, same URL/allowlist/quote/source rules. |
| **D8 §14 answers** | Accepted: research agent may search named people/topics (same checks); limits 2 searches / 2 loops with ranges 0–6 / 1–5; nothing found → send article + report; orchestrator on by default once model resolves, Setup Check blocks invalid model; own frontier provider/model; no fixed cost ceiling → proposed per-article $5.00 and per-day $50.00 cost settings (ranges/0=off above). |

No open questions remain from §14; cost defaults and academic source choice (OpenAlex + Crossref) are proposed above for the owner’s approval of this document.

---

## 16. Slices after approval

- **S1 (guardrails G1–G4):** hide citable internal ids and record drops; prevent Editor-invented facts; enforce el+en+tr topic queries with query-language/prompt-version checks; duplicate approval submit shows “comments received, round N is running”.
- **S2 (orchestrator, tool loop, academic search, approvers, settings/tests):** frontier model row/connection, `PressHub_AI_Research_Orchestrator` + tool registry/executor/result store, settings (six-step registration + retired settings marked unused/migration), academic search (OpenAlex/Crossref connection), multi-approver approval, approval-round research/revise flow, turn/search/loop/cost limits, D5 escalation, generation records/cuts/audit, remove old flow code paths and UI.
- **S3 (report-back, Hub view, cleanup):** per-comment report email/History, Hub round/payload viewer, tool-result retention/pruning, settings cleanup release deleting retired option rows, docs and final tests.




---

## 17. Implementation record (S3, v2.143.0, #476)

- **Report-back:** every approval round stores a per-comment report (`comment_id`, approver IDs, comment text, kind, status `done`/`done_in_part`/`not_done`, reason, sources used, searches tried) on post state and in `PressHub_AI_Journalist_History` as a `comment_report` row shown (escaped) in the Team history box. The report is embedded in the approval package email to all approvers; when no new package is sent (held by QA, conflict, loop limit, failure) `send_comment_report_email()` mails the same per-comment report to every active approver. `run_approval_round()` audits `research_orchestrator_round_reported` and the approval flow audits `journalist_approval_round_reported`/`journalist_approval_report_email`.
- **Research articles workbench view:** each research article's Stage Timeline renders the orchestrator usage against its limits (turns per article/round, searches and revision loops per round, article/day estimated cost), the stop/escalation reason when present, the approval state/round, each active approver's approved/pending status and the per-comment report/conflicts, and every stored tool result summary grouped by round with an **Open payload** link that targets the workbench Timeline tab. Opening a payload (`presshub_orchestrator_result` + `presshub_orchestrator_post` with a `presshub_orchestrator_result_<result_id>` nonce) shows the full payload read-only in an escaped `<pre>`, masks secrets, and audits `research_orchestrator_tool_result_opened` with the workbench source.
- **Retention/pruning:** new setting `presshub_ai_research_orchestrator_result_retention_days` (Site & system → Logging & retention, 1–365, default 30, sanitizer/getter/render/registry/inventory/strings/Help updated). `PressHub_AI_Research_Orchestrator::prune_old_results()` deletes stored results older than the window and audits `research_orchestrator_results_pruned`; the daily `PressHub_AI_Research_Cleanup` cron calls it. Per-post deletion and uninstall cleanup remain in place.
- **Settings clean-up release 6:** `PressHub_Settings_Cleanup::VERSION` is 6 with release `2.143.0`; `REMOVED` adds the 13 retired AI-journalist-team/single-writer research options (since 6, group `retired_research_flows`). Their registry entries, registrations, getters, render fields, single-writer prompt/class/asset and stale readers are deleted; a valid legacy `presshub_ai_journalist_team_approval_editor` is copied once into `presshub_ai_research_approvers` (audited `research_approvers_migrated`) before deletion. `uninstall.php` removes the new export option and any leftover retired rows.
- **Documentation:** PressHub → Help explains the orchestrator worker roles, approval round report-back, Hub round/payload view, retention and clean-up; `AGENTS.md` gains the architecture entry (protected path, admin `/approve`); README and `architecture.md` summarise S3; `docs/settings-inventory.md` and `includes/settings-registry-strings.php` are regenerated.
- **Tests:** new acceptance tests in `ResearchOrchestratorS3Test.php` cover report fields/audit, report email+History, Hub rounds and payload viewer/nonce/escaping/audit, retention setting/pruning, clean-up release 6 copy/delete/migration and docs; existing tests were updated for the removed options and new setting. Version is `2.143.0`.


---

## 18. Implementation record (#554 slice 1, v2.143.36, #558)

- **Verified discovery merge:** `PressHub_AI_Research_Evidence::merge_discovery_result()` merges results from `web_search`, `academic_search`, `fetch_source`, `archive_search`, filtered `social_monitor` and `document_portal` into the evidence pack and writer work request during `PressHub_AI_Research_Orchestrator::run()`. Each candidate goes through the same path as pre-loop evidence: safe-URL validation, safe page fetch when page text is missing, citable source-type allowlist, duplicate removal (URL/DOI/fixed ref), language detection and clipping. Only verified items get a ref and `source_id` and enter `verified_sources`; every dropped hit is recorded in `cuts` (reason `no_room` with `detail` and url) and noted through `PressHub_AI_Knowledge_Cuts` for the writer call. Raw search hits are never citable. Discovery-added sources are persisted on approval rounds (history work request + `_presshub_research_article_sources`/`_sources`) and in the Round-1 draft path (`pack`/work request sync).
- **Writer instructions:** `writer_round_draft()` now receives the Orchestrator's `ready.reason` and forwards it in `$w_instr` ahead of the sorted comments.
- **Provenance view:** `build_view()` emits every verified source as `{id, title, kind, domain, language, source_tier}` (no 20-source slice) plus `source_mix` counts by language and tier. The tier list is defined once: `PressHub_AI_Research_Evidence::SOURCE_TIERS` / `source_tiers()` = `primary_official`, `academic`, `international_media`, `social_primary`, `daily_news_outlet`, `archive`; `source_tier()` classifies archive/academic/social/official/document/press-release/configured-feed and other media, and `source_mix()` counts languages and tiers. Slice 2 builds its ranking on this taxonomy.
- **Round-1 search counter:** usage, post meta and `research_costs` export now carry `round1_searches` for Round-1 (non-approval) search tools; `round_searches` stays approval-round only and `presshub_ai_research_round_max_searches` guidance is untouched. `build_view()` exposes `limits.round1_searches_used`; the Hub usage line shows Round-1 discovery searches beside approval-round searches.
- **Prompt:** `assets/prompts/research/orchestrator.txt` allows targeted gap-closing with the new `source_tier`/`source_mix` provenance inside the existing two-tool-turn, turn-limit and cost-ceiling rules, and says verified discovery results enlarge the writer evidence.
- **Settings:** none added or changed (settings checklist: no settings change). Help (`PressHub_AI_Help_Admin`) updated. Tests: `tests/ResearchOrchestratorDiscoveryTest.php` (acceptance, red first) plus existing orchestrator/approval/evidence/diagnostics suites.


---

## 19. Implementation record (#554 slice 2, v2.143.39, #559)

- **Registrable domains:** `PressHub_AI_Web_Search::site_key()` / `registrable_domain()` reduce hosts to the registrable domain with two-level suffixes handled (`.com.cy`, `.com.tr`, `.co.uk`, ...); sibling subdomains, `www` and bare hosts share one website key. `PressHub_AI_Research_Evidence::is_daily_news_domain()` compares configured harvester feed domains (`presshub_ai_briefing_sources`, text_news/rss_feed) on the registrable domain. Per-website accounting and language-diversity accounting use registrable domains; the per-website limit (`presshub_ai_research_max_sources_per_website`) stays guidance — over-limit websites are reported in `search.website_guidance` and kept (no hard drop, #536 slice 3 intact).
- **daily_news_outlet tier ranking:** web candidates are tier-ranked (primary/official, academic, international media, social, archive, then daily_news_outlet) with language balancing inside each tier; the tier list remains the single `PressHub_AI_Research_Evidence::SOURCE_TIERS` taxonomy. Pack web sources carry `source_tier` and `website`, and the pack exposes `search.website_counts`, `search.language_websites`, `search.website_guidance`, `source_mix` and `source_mix_line`.
- **Per-language / localized search:** `normalize_queries()` accepts an optional per-query `localization` BCP-47 locale (validated in `validate_query_entries()`; must match the query language) with sensible language defaults (`el-CY`, `en-GB`, `tr-TR`, `ru-RU`, ...). The Gemini and DeepSeek Web Tools adapters are called once per language/localization group, each with its own prompt context line (`PressHub_AI_Web_Search::search_context_line()`), generation record, token-log row and cost. Every call is charged by `PressHub_AI_Cost_Estimator` and the Orchestrator's per-article/per-day ceilings; one tool call remains one turn. The topic chooser preserves optional localization in `web_queries`. `search_system.txt` asks for primary documents, official data, international and specialist reporting; `orchestrator.txt` states the Orchestrator may pick a relevant language and localization per query.
- **Tighter internal filtering, per-type caps and cut metric:** social_post, trending, document and archive pre-loop filtering requires a strong match (identity key name/entity or relevance score >= 2) and sorts matches by relevance first, so relevant items stay visible while weak one-term matches are dropped as `not_relevant`. Per-type caps (DOCUMENTS_MAX, SOCIAL_MAX, TRENDING_MAX, ARCHIVE_MAX) stay editorial guidance like the rest of #536 slice 3: over-cap counts are recorded in `search.type_guidance` (and `source_stats` notes) without dropping relevant items. The pack carries `cut_metric`: kept vs dropped pre-loop sources `by_source_type` (including `internal_dropped_by_source_type`) with `clips_excluded: true` and `clip_count` so clips are reported separately and never counted as dropped sources.
- **Source Mix emails:** `PressHub_AI_Research_Evidence::source_mix_summary()` / `source_mix_line()` produce a one-line `Source mix: <tiers>; Languages: <codes>` string. The approval package and approval email include it, and the QA review email (`PressHub_AI_QA_Reviewer::gate_email()` / `notify_editor_failure()`) includes it for research articles (`_presshub_research_article_sources` / `_sources`). When the evidence pack includes a source above `daily_news_outlet`/`archive` tier but the draft cites only daily-news/archive sources, `PressHub_AI_Journalist_Research_Profile::build_piges()` adds a non-blocking tier-diversity warning for approvers (soft check stays guidance, #536 slice 3).
- **Settings:** none added or changed (settings checklist: no settings change; caps reuse the existing knobs and constants; #536 slice 3 web/daily caps remain guidance). Version bumped to 2.143.39. Tests: `tests/ResearchSourcingSlice2Test.php` (acceptance, red first), plus existing search/evidence/approval/publishing/topic suites.


## 20. Implementation record (#554 slice 3, v2.143.40, #564)

- **Academic pre-loop:** `PressHub_AI_Research_Evidence::build()` runs `PressHub_AI_Academic_Search::search()` before Round 1 when the Academic search connection (OpenAlex key + contact email in Connections) is valid and the topic chooser supplied `academic_queries`. Results go through the Slice 1 discovery pipeline (`merge_discovery_result`, safe-URL verification, `academic:N` source ids, tier `academic`), with any missing page text fetched safely; a missing/disabled connection or a failed academic call is skipped and logged (`search.academic.skipped`), never an error. `academic_search` is omitted from the Orchestrator tool catalog while unconfigured. `assets/prompts/research/topic_selector.txt` and the parser also accept optional `primary_queries` (with optional `site:`, `-site:`, `lang:` operators and localization).
- **DeepSeek tier/language router (`presshub_ai_research_search_routing`):** `single` keeps the chosen provider for every query; `tier_language` routes primary-source and non-Greek queries to DeepSeek Search API (the DeepSeek search row in AI models, `presshub_ai_research_search_deepseek_*`) and Greek non-primary queries to Gemini Search Grounding. With only one backend configured it takes every query; a configured backend that fails returns a loud `WP_Error`. DeepSeek requests forward the Orchestrator-chosen BCP-47 `localization` and optional operators; a query with operators that returns 0 results is retried once without them (`PressHub_AI_Web_Search::strip_query_operators`). The DeepSeek Fetch step uses a per-language `fetch_top` quota and one page per registrable outlet family (literal IP hosts excluded); the router's merged results from both services are also deduplicated by registrable outlet family, with every dropped duplicate recorded in `dropped` with reason `outlet_duplicate` (#572).
- **PDF extraction by the model:** `PressHub_AI_Research_Web_Fetch` accepts `application/pdf`, enforces `presshub_ai_research_pdf_max_bytes` and `presshub_ai_research_pdf_max_pages`, and sends the PDF inline to the `research_pdf` AI models row (provider/model/temperature/max tokens/timeout; prompt asset `assets/prompts/research/pdf_extract_system.txt`). No PHP PDF library and no worker job. Each call is a `research_pdf_extract` generation record and a priced token log row counted by `PressHub_AI_Cost_Estimator` toward the per-article/day ceilings; clipped PDF text goes through `PressHub_AI_Knowledge_Cuts`. Oversized or failed PDFs are dropped and recorded (`no_page_text` with a `detail` such as `pdf_too_large`, `pdf_too_many_pages` or `pdf_extraction_failed`), never silently.
- **Consent wall / paywall stub detector:** short HTTP-200 page text matching consent-wall or paywall markers is refused as `consent_wall_or_paywall` (subtype `consent_wall` / `paywall_stub`) and dropped with its own `consent_or_paywall` reason in the evidence pack; long real articles with a newsletter prompt are not flagged.
- **Settings (gate checked):** new knobs `presshub_ai_research_search_routing`, `presshub_ai_research_pdf_max_bytes`, `presshub_ai_research_pdf_max_pages` in Daily Briefing → Research articles; new AI models rows `research_search_deepseek` and `research_pdf` (Rule 1.5); `docs/settings-inventory.md` and `includes/settings-registry-strings.php` regenerated. Help updated. Version bumped to 2.143.40. Tests: `tests/ResearchSourcingSlice3Test.php` (acceptance, red first), plus existing search/evidence/orchestrator/topic/settings suites.

---

## 21. Implementation record (#554 slice 4, v2.143.41, #565)

- **Fast path:** `PressHub_AI_Social_Monitor::search()` filters the stored monitor posts by `query`/`topic`/`keywords` (any term, case-insensitive), `language` (detected language when the post has no tag), `date` or `since`/`until` UTC day bounds, and `limit` (default 30, max 100). It is read-only and never marks posts as used or writes the store. The Orchestrator `social_monitor` tool now passes its args to `search()` and its description documents them.
- **Topic-chosen args:** `PressHub_AI_Social_Monitor::research_topic_search_args()` takes the query, `language` and `locale` from the topic or the Orchestrator's explicit fields (falling back to the first `web_queries` entry); it never hard-codes Cyprus or `lang:el`. The window is the 7 days ending on the run date (protocol constant) and results are capped at 12 posts (protocol constant).
- **Capability-gated worker job:** After topic selection the topic's `social_search` job is queued (`presshub_ai_social_monitor_research_queue`, id `social_search:<date>:<slug>`), through the worker REST endpoints `POST /worker/social-search/claim|complete|fail`. Claim requires the new capability `research_social_search` (`PressHub_AI_Social_Monitor::RESEARCH_CAPABILITY`, worker 1.21.0+); an older worker does not declare it and never receives the job. The worker (`presshub-social-worker/src/research/social-search-client.ts`) reuses `src/trending/scanner.ts` search with the job's language/locale (X `lang:`/`Accept-Language`; no hard-coded `lang:el`) and reports posts a user can link to; the stored shape never touches the monitor store and keeps `used_in` empty. Worker failures are retried with a delay up to 3 attempts; jobs expire after 6 hours and stale claims after 30 minutes.
- **Shared wait:** `PressHub_AI_Memory_Bridge::wait_for_research_background()` polls the memory recall cache and the social search cache inside one deadline and logs a WARNING per missing kind when the worker is offline or slow; the run continues with cached/local evidence. `wait_for_research_recall()` delegates to it with no social keys, keeping its existing contract. The reused `presshub_ai_research_memory_wait_min` label/help now describes both waits inside one shared bound.
- **Slice 1 verification pipeline:** Cached topic social search results are merged into the evidence pack through `PressHub_AI_Research_Evidence::merge_discovery_result( 'social_monitor', ... )`: safe URL, relevance, citable allowlist, dedupe, language detection and clipping with cuts; verified rows carry `source_type = social_post` and `source_tier = social_primary`. The pack records `social_search` (`keys`, `missing`, `count`, `added`, `dropped`, `language`, `locale`). Offline worker: the pack is still built, `social_search.missing` holds the topic slug and the missing search is logged.
- **Settings:** no new setting; the reused wait setting's label/help were widened (registry, renderer, `docs/settings-inventory.md` and `settings-registry-strings.php` regenerated), satisfying the settings checklist (no key renamed, single reader/getter/sanitizer, no store/section changes). New runtime state options are `presshub_ai_social_monitor_research_queue` and `presshub_ai_social_search_<date>` (removed on uninstall). Help and these docs updated. Version bumped to 2.143.41; worker 1.21.0. Tests: `tests/ResearchSocialSearchTest.php` (acceptance, red first), worker `tests/social-search.test.ts`, plus existing evidence/orchestrator/social-monitor suites.

---

## 22. Implementation record (#554 slice 5, v2.143.42, #566)

- **Originality & Source-Tier Diversity principle:** `assets/prompts/research/editorial_principles.txt` adds principle 9: prefer original reporting and a diverse mix of source tiers, and do not let `daily_news_outlet` (configured daily-news feed) sources dominate the article or its Πηγές; primary/official documents, academic/specialist sources, international reporting, archive material and relevant social primary posts are weighed for what they add, with departures explained in the note to approvers. The stored `presshub_ai_research_principles` default follows the legacy-hash upgrade rule (`LEGACY_RESEARCH_PRINCIPLES_HASHES`): an unedited copy of the pre-566 default is upgraded to the current asset and persisted; an edited prompt is kept.
- **Orchestrator prompt:** `assets/prompts/research/orchestrator.txt` tells the Orchestrator to close gaps when `daily_news_outlet` dominates the `source_mix` within the existing two-tool-turn and cost-ceiling guidance, using the Slice 3/4 tools (`academic_search`, `fetch_source` including PDF extraction, filtered `social_monitor`) and any language/BCP-47 localization that matches the story's geography.
- **Full Source Mix in QA and approval emails:** `PressHub_AI_Research_Evidence::source_mix_full()` computes kept/dropped counts by `source_type` and by tier (plus languages), preferring the evidence pack's `cut_metric` (now carrying `by_tier` built from verified sources and tracked drop tiers), then `source_stats`, then the verified source list alone. `source_mix_full_lines()` / `source_mix_full_text()` extend the Slice 2 one-line summary with `Source mix by source_type (kept/dropped): ...` and `Source mix by tier (kept/dropped): ...`. `PressHub_AI_Journalist_History::record_work_request()` stores `source_stats` and `cut_metric` in the work-request evidence pack (`latest_evidence_pack()` reads it back). The QA review emails (`PressHub_AI_QA_Reviewer::notify_editor_failure()`, covering both the gate review body from `gate_email()` and plain failure reviews) append the full text, and the approval package exposes `source_mix_full` / `source_mix_full_lines` while `send_approval_email()` renders every line with `esc_html()` (no raw source_type or label HTML).
- **Settings:** none added or changed (settings checklist: no settings change; no new keys, rows, store or section). Help updated. Version bumped to 2.143.42. Tests: `tests/ResearchSourcingSlice5Test.php` (acceptance, red first), plus existing sourcing/orchestrator/principles/approval suites.

---

## 23. Implementation record (v2.143.44 — async morning trigger, capability-gated social wait, research recall priority, 3 MB fetch cap)

- **Async morning trigger:** `PressHub_AI_Research_Articles::on_morning_pipeline_complete()` now selects topics via `start_run()` (which already pre-queues Hindsight and topic social search jobs) and schedules `STEP_HOOK` asynchronously (`wp_schedule_single_event` + `spawn_cron()`) whenever pending topics exist, so research never blocks inside the morning podcast PHP request. Falls back to `handle_step()` only if WP-Cron scheduling is unavailable.
- **Capability-gated social search wait:** `PressHub_AI_Social_Monitor` records when an active pull worker advertises `research_social_search` in `presshub_ai_social_search_worker_seen` (updated via `claim_research_search()` and `PressHub_Social_REST_Controller::update_worker_presence()`, removed on uninstall). When a pull worker is online (`presshub_social_worker_last_seen` within 600s) without having advertised `research_social_search` within 600s, `research_search_worker_incompatible()` returns `true`, `research_search_pending()` returns `false`, and `PressHub_AI_Research_Evidence::build()` logs a clear warning instead of blocking for the full wait window.
- **Research recall priority:** `PressHub_AI_Memory_Bridge::priority()` now ranks live `recall` jobs with `source === 'research'` (`1`) ahead of background person/fiche recalls (`2`), keeping editor corrections first (`0`) and retains/backfill after (`3`/`4`).
- **3 MB web fetch cap:** `PressHub_AI_Research_Web_Fetch::MAX_BYTES` raised from 1 MB (`1048576`) to 3 MB (`3145728`) so large international news pages are no longer dropped as `response_too_large`.
- **Tests:** `ResearchPublishingTest.php`, `ResearchSocialSearchTest.php`, `MemoryBridgeTest.php`, and `ResearchWebSearchTest.php`. Version bumped to `2.143.44`.

---

## 24. Implementation record (v2.143.45 — configurable approval mailbox check interval, default 5 min)

- **Setting (`presshub_ai_approval_mailbox_poll_minutes`):** Added to **Daily Briefing → Research articles** (integer, `1`–`60` minutes, default `5`), registered in `settings-registry-data.php` with single clamping sanitizer/getter in `PressHub_AI_Settings_Storage`, field renderer in `PressHub_AI_Settings_Render`, regenerated `docs/settings-inventory.md` and `includes/settings-registry-strings.php`, and removed on uninstall.
- **Dynamic WP-Cron schedule (`presshub_ai_approval_mailbox_interval`):** `PressHub_AI_Approval_Mailbox::register_cron_schedule()` registers the configured interval (default `300s`). `sync_schedule()` replaces any existing `'hourly'` schedule (or stale interval) automatically; updating/adding the option calls `reschedule()`.
- **Tests:** `ApprovalMailboxTest.php`, `SettingsPageTest.php`, and settings-registry checks. Version bumped to `2.143.45`.


### Research review fixes (#578–#584)

- **Run state and locks (#578):** `step()` re-reads the saved run state and writes back only the topic it ran (`save_topic()`), so answers, retries and NEW ARTICLE topics saved while a topic runs are kept. The date and post locks are claimed atomically (`INSERT IGNORE` on the options table, compare-and-swap takeover of an expired claim), store an owner token (`expires|token`), are released only by their owner, and are refreshed every orchestrator turn and between the evidence build and `prepare_post()` phases (`PressHub_AI_Research_Articles::refresh_held_locks()`). `prune()` reads both lock formats.
- **Attempt limit (#579):** `step()` saves the attempt before running and fails a topic at `MAX_ATTEMPTS` unless the Hub Retry button set `manual_override` for exactly the next run. A lock clash does not count as an attempt and keeps the override. `next_at` is honoured. Expired questions are passed back to the orchestrator in `human_answers`. The watchdog steps only runs from the last `WATCHDOG_DAYS` (2, filter `presshub_ai_research_watchdog_days`).
- **Cost limits (#580):** costs come from a per-request ledger in `PressHub_AI_Token_Logger` (`request_cost_mark()` / `request_cost_since()`), so other AI work on the site is never charged and there is no row cap. The orchestrator's own decisions, writer drafts and the Writer's code-check revision, the pre-loop evidence build and `prepare_post()` (image, SEO, QA gate; charged once, also when the model calls it as a tool) are charged. The day total is only increased (`add_day_cost()`, a compare-and-swap on the options row), never rewritten from a stale copy.
- **Background work (#581):** Hub **Run now** starts the run and queues the drafting; **Retry failed topic** queues `STEP_HOOK [date, slug]` and runs that topic. Approval-box comments queue `presshub_ai_research_comment_revision [post_id, user_id, comment_round]`. The mailbox poll holds a lock (`presshub_ai_approval_mailbox_poll_lock`). The watchdog reopens a `comments_open` round older than 45 minutes with no queued revision (`recover_stale_comments()`).
- **Revision lock on approval (#595):** while a comment revision is queued or running (`comments_open` with `comments_queued` or `comments_started_at`), Approve and Corrected are refused on the email-token, `screen_direct` and mailbox reply paths with `approval_revision_running` and a plain reason in the rejection email; the workbench and post-editor approval box hide those forms with a note until the new version is ready.
- **Switch-off (#582):** with Daily research articles off, the watchdog, queued steps, question timeouts and automatic (cron or mailbox) comment revisions do nothing; the run state is kept. The retired `on_team_switch_changed()` / `on_team_switch_off()` (never hooked) were removed.
- **Alerts (#583):** a failed topic emails the approvers even in a partial run (`PressHub_AI_Research_Notifications::notify_topic_failed()`, deduped per date, topic and attempt). A topic whose approval round cannot start is `held` (not `done`) and alerts the approvers. Setup Check warns when research articles are on and the QA gate is off. Round-1 `could_not_find` carries the orchestrator's `issues`.
- **NEW ARTICLE email (#584):** needs `dmarc=pass`, or `dkim=pass` with `header.d`/`header.i` aligned to the From domain, in the topmost `Authentication-Results`; otherwise it is rejected as `auth_unverified`.
- **Wall-clock checkpointing & discovery bounds (#636):** `PressHub_AI_Research_Orchestrator::run()` checkpoints long loops using the registered `presshub_ai_research_orchestrator_time_budget_sec` setting (default 300s, 60–900s, 0 = off; test seam `set_clock()`) when `allow_checkpoint` is enabled, persisting a lightweight checkpoint in `_presshub_research_orchestrator_checkpoint` (scoped by `topic:<round>` or `approval:<round>:<loop>`, excluding `evidence_pack`/`request` blobs) and returning `status = checkpointed` after at least one turn. `PressHub_AI_Journalist_Approval::handle_comments_revision()` (4th arg `$tick`) refreshes `comments_started_at` and queues the next tick; `PressHub_AI_Research_Articles::step()` restores `attempts` and reschedules `STEP_HOOK [date, slug]`; `run_approval_round()` skips resetting `round_turns` when resuming. Merged discovery sources persist immediately inside `run()` (`persist_merged_evidence()`), blocked/refused search tool calls roll back `round_searches`/`round1_searches`, `PressHub_AI_Web_Search::normalize_queries()` normalizes BCP-47/POSIX query tags (`en-gb` → `en` + `localization: en-GB`) while still rejecting unsupported primary languages, and `PressHub_AI_Research_Web_Fetch::extract_pdf_text()` reads the visible `presshub_ai_research_pdf_max_tokens` (default 8,192; includes thinking tokens on reasoning models) and `presshub_ai_research_pdf_timeout` (default 45s) settings via `PressHub_AI_Settings_Storage` with opt-in `allow_truncated_text` strictly for `research_pdf_extract` (marking partial payloads with `truncated => true`). `'research_pdf'` is now in `PressHub_AI_API_Client::__construct()`'s module allowlist so PDF reader settings/overrides are honored, and `PressHub_AI_Research_Web_Fetch::pdf_setup_problem()` warns in Setup Check when the PDF reader provider cannot read inline PDFs.
