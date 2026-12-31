# On-demand export pull runbook (#513)

This is the operator runbook for pulling PressHub logs and diagnostics from WordPress
on demand through the social worker on **ct109** (`presshub@192.168.77.199`), saving
private copies, verifying parity with the browser export and cleaning copies up.

Related docs: [README](../README.md) · [architecture](../architecture.md) ·
[worker README](../presshub-social-worker/README.md) ·
[worker architecture](../presshub-social-worker/architecture.md) ·
[ct109 Linux server notes](../presshub-social-worker/docs/linux-server.md).

## What you need

- SSH access to `presshub@192.168.77.199` (ct109) as user `presshub`.
- The dedicated **Export Pull Token** from WordPress:
  **PressHub → Settings → Connections → Automation worker → Export Pull Token**
  (also described in the [worker README](../presshub-social-worker/README.md)).
  This is a read-only token (`ph_exp_…`), **not** the posting worker secret
  (`PRESSHUB_WORKER_SECRET`), and it is sent only in the `Authorization: Bearer` header.
- On ct109, the worker's `.env` contains the token (mode `600`) and the export settings:

  ```env
  PRESSHUB_EXPORT_PULL_TOKEN=ph_exp_...
  PRESSHUB_EXPORT_DIR=/home/presshub/presshub-exports
  PRESSHUB_EXPORT_TTL_HOURS=24   # 1–168, default 24
  ```

  There is no `--token` CLI flag: the CLI reads the token only from `.env` or the
  environment, so it never appears in `ps`, shell history, `pull.json`, output or error
  text. If `PRESSHUB_EXPORT_PULL_TOKEN` is unset while pulling/preflighting, the CLI
  exits with a clear error.
- The worker is deployed with its dependencies and build (`npm ci && npm run build`
  in `~/presshub-social-worker`; see [linux-server.md](../presshub-social-worker/docs/linux-server.md)).

## Where files land

### On ct109 (`PRESSHUB_EXPORT_DIR`, default `/home/presshub/presshub-exports`)

Each pull creates a private folder named after the export ID returned in the
`X-PressHub-Export-Id` response header:

```text
/home/presshub/presshub-exports/EXPORT_ID/   (mode 0700)
├── export.json      (mode 0600)  exact streamed export JSON
├── pull.json        (mode 0600)  request body (never the token), timestamps, HTTP status,
│                                 bytes, SHA-256, export status, counts/cuts/problems,
│                                 ttl_hours and expires_at
└── preflight.json   (mode 0600)  optional: preflight summary when --preflight was used
```

The export ID is validated (`^[a-z0-9-]+$`) on receipt **before any folder is created**,
and the resolved path is checked to stay inside `PRESSHUB_EXPORT_DIR`. On any non-200
response, redirect, invalid JSON, missing/invalid export ID, aborted stream or write
error, the partial folder is removed and the CLI exits non-zero. If the base export
folder was newly created for that pull and is left empty, it is removed too.

WordPress stores no export copy: the stream is written directly to the worker disk and
the audit trail keeps counts and reason codes only.

### On the operator's machine

Local copies go in the gitignored **`exports/EXPORT_ID/`** folder at the workspace root
(never under `dev-env/wordpress/`):

```text
exports/                         (at the workspace root; ignored by git)
└── EXPORT_ID/
    ├── export.json
    ├── pull.json
    └── preflight.json           (optional)
```

`exports/` is listed in the repository `.gitignore`; copies must never be committed.

## Pulling from the operator's machine

Run commands from the workspace root unless a `cd` is shown. Replace `EXPORT_ID` with
the ID printed by the pull command (and in the `--json` output).

### 1. Preflight (read-only dry run)

```bash
ssh presshub@192.168.77.199 \
  "cd ~/presshub-social-worker && npm run export -- preflight --preset minimal --since 24h --json"
```

Preflight returns counts, availability/retention notes, warnings, problems and effective
limits; it creates no export folder. `--since` accepts seconds, minutes, hours or days
(`30s`, `45m`, `24h`, `7d`). A pull can also run preflight first and save the summary
inside the export folder with `--preflight`.

### 2. Pull a short `minimal` export

```bash
ssh presshub@192.168.77.199 \
  "cd ~/presshub-social-worker && npm run export -- pull --preset minimal --since 24h --json"
```

Copy the files into the workspace root (replace `EXPORT_ID`):

```bash
mkdir -p exports
scp -r presshub@192.168.77.199:/home/presshub/presshub-exports/EXPORT_ID exports/
chmod -R go-rwx exports/EXPORT_ID
```

### 3. Pull a short `standard` export (adds the four heavier research parts)

```bash
ssh presshub@192.168.77.199 \
  "cd ~/presshub-social-worker && npm run export -- pull --preset standard \
   --from 2026-12-22T00:00:00Z --to 2026-12-22T23:59:59Z --preflight --json"

scp -r presshub@192.168.77.199:/home/presshub/presshub-exports/EXPORT_ID exports/
chmod -R go-rwx exports/EXPORT_ID
```

Exported timestamps are ISO-8601 UTC: every row with a datetime `created_at` carries
`timestamp_utc` (`app_log`/`wp_debug_log` entries, `token_log`, `audit_log`, `qa_reviews`,
`generation_records`, `journalist_history`, prompt-template versions, `social_state`
jobs, `post_details` history, `research_tool_results` and `research_comment_reports`).
`app_log` and `wp_debug_log` timestamp-less continuation lines (including blank lines
inside an entry) are attached to their parent entry as `continuation_lines`. Leading
orphans in `app_log` go to the masked `unparsed_samples` (capped at 50 samples, full
count in the part notes, which note they are not limited to the time window); leading
orphans and malformed or impossible timestamps (for example 31-Feb) in `wp_debug_log`
are recorded as an `unparsed_lines` cut. With a post or research filter active both
parts leave leading orphans, and debug.log malformed/impossible timestamps, out with a
note, because they have no parseable timestamp. `token_log` rows add `action`,
`journalist_history` rows add `status` and `summary`, and `qa_reviews` rows add `trigger`
and `editorial`/`legal`/`seo` verdict blocks without overwriting the stored flat columns.

`minimal` includes `app_log`, `token_log`, `audit_log`, `journalist_questions` and
`research_costs`. `standard` adds `generation_records`, `qa_reviews`, `post_details`,
`settings`, `environment`, `pipeline_state`, `research_tool_results`,
`research_approval_rounds`, `research_comment_reports` and `journalist_history` (so
`journalist_questions` and `research_costs` are already included from minimal). Six
research parts exist in total; `full` includes all parts and
`--research-date YYYY-MM-DD` expands to the day's research parts. Use `--parts p1,p2`
(which selects `custom` automatically when no `--preset` is given) for a custom list,
`--post ID[,ID]` / `--posts-in-range` / `--post-type` / `--meta-key` for post
selection, `--include-content` for prompt/response text, and `--max-mb N` to lower the
size cap. Add `--fail-on-partial` when a script must fail on a partial export.

### Pipeline state and repeated rows (#601)

`pipeline_state` is a read-only snapshot: today's and yesterday's research run states
(status, step, mode, attempts, post_id, topic_key (the first non-terminal topic,
else the first topic), last_error and timestamps; topic summaries without
`evidence_pack` or other heavy blobs), option locks
(`presshub_ai_research_articles_lock`, `presshub_ai_journalist_team_lock_*` (typed
`research_post`; Journalist History shares the same option row and only deletes it),
`presshub_ai_dossier_lock_*`, `presshub_ai_approval_mailbox_poll_lock`) with type,
masked owner, expiry/TTL and active flag, active `presshub_ai_ra_sf_*` circuit-breaker
transients with expiry, and next PressHub WP-Cron times with masked args. Secrets are
masked like every other part.

When Logging & retention's **Collapse identical repeated export rows** switch
(`presshub_ai_log_export_collapse_repeats`, default on) is enabled, identical repeated
`app_log`, `wp_debug_log` and `audit_log` rows collapse into one row carrying
`repeat_count`, `first_timestamp_utc` and `last_timestamp_utc`; identity ignores the row
id, timestamps and the log-line timestamp prefix, but keeps `trace_id` (and the line's
`[tr_…]` tag), so app-log repeats collapse only within one trace. The part notes report
how many rows were collapsed. Turn the switch off to export every row. Token log rows
are never collapsed. With collapse on, the size cap is enforced on the buffered unique
rows: once buffered plus written bytes would pass the limit the export flushes what
fits, backs a growing repeated group off to its last count that fits, records a
`max_size` cut and stops reading the producer.

### 4. Delete the copy on ct109 after copying

```bash
ssh presshub@192.168.77.199 \
  "cd ~/presshub-social-worker && npm run export -- delete EXPORT_ID"
```

Delete the local copy when the investigation is done:

```bash
rm -rf exports/EXPORT_ID
```

## End-to-end verification (once after Slices 1 and 2 are merged)

Run this against the live site from a machine that can SSH to ct109 and sign in to
WordPress. Do not paste export contents into the ticket, chat or PR; record only the
export IDs, settings and pass/fail findings.

1. **Pull a short `minimal` export** (for example `--since 24h --json`) and note its
   `export_id`, `status`, `bytes`, `sha256`, `counts`, `cuts` and `problems`.
2. **Pull a short `standard` export** (same period, `--preset standard --json`) and note
   its summary. Confirm the research parts are present/listed in `manifest.parts`. For
   the time-limited research parts, check `availability`: `research_tool_results` and
   `journalist_history` report oldest/newest row dates and their retention days (with a
   note when the range predates retention), and `research_costs` reports
   `ledger_days: 30`; the other research parts carry no retention availability note.
3. **Compare with a browser export with the same settings.** In WordPress open
   **PressHub → Usage & logs → Export logs & diagnostics**, choose the same preset,
   period, post selection, `include_content`, meta keys and max MB, and download the
   JSON. Save it outside `exports/` (or in a temporary folder) and normalise only
   `generated_at`, `export_id` and `via`, for example:

   ```bash
   mkdir -p /tmp/presshub-parity
   # browser-download.json is the browser card download; EXPORT_ID is the CLI copy
   jq -S 'walk(if type=="object" then del(.generated_at,.export_id,.via) else . end)' \
     browser-download.json > /tmp/presshub-parity/browser.norm.json
   jq -S 'walk(if type=="object" then del(.generated_at,.export_id,.via) else . end)' \
     exports/EXPORT_ID/export.json > /tmp/presshub-parity/cli.norm.json
   diff -u /tmp/presshub-parity/browser.norm.json /tmp/presshub-parity/cli.norm.json
   ```

   Live data can change between the two requests; compare the selected parts, counts,
   cuts and problems and investigate any difference beyond timing/`generated_at`,
   `export_id` and `via`. The authoritative automated parity check is
   `presshub-ai-editor/tests/ExportPullTest.php` (browser and pull paths on the same
   fixtures with a fixed clock).

4. **Confirm no token, secret, approval token or reply hash appears.** Use the token
   from `.env` without echoing it, and check for `ph_exp_`/hash-like fields:

   ```bash
   # On ct109 (token read from .env; never echoed)
   cd ~/presshub-social-worker
   TOKEN_VALUE="$(grep '^PRESSHUB_EXPORT_PULL_TOKEN=' .env | cut -d= -f2-)"
   if grep -qF "$TOKEN_VALUE" /home/presshub/presshub-exports/EXPORT_ID/export.json; then
     echo "LEAK: export token found"; else echo "export token absent"; fi
   if grep -Eq 'ph_exp_[A-Za-z0-9_-]{32,}|reply_code_hash|approval_token' \
     /home/presshub/presshub-exports/EXPORT_ID/export.json; then
     echo "CHECK: token-like/hash field found"; else echo "token/hash fields absent"; fi
   unset TOKEN_VALUE
   ```

   Also check `pull.json`/`preflight.json` contain no token (`--json` output and
   `pull.json` are redacted as a final pass). Record "no token/secret/approval hash
   observed" or attach only the non-sensitive field names if something looks wrong;
   never attach the raw export.

5. **Delete the copies on ct109 and locally** and confirm they are gone:

   ```bash
   ssh presshub@192.168.77.199 \
     "cd ~/presshub-social-worker && npm run export -- delete EXPORT_ID"
   ssh presshub@192.168.77.199 "ls -ld /home/presshub/presshub-exports/EXPORT_ID 2>/dev/null || echo 'ct109 copy gone'"
   rm -rf exports/EXPORT_ID
   test ! -e exports/EXPORT_ID && echo 'local copy gone'
   ```

6. **Confirm `exports/` stays ignored:** `git status --short` must not list anything
   under `exports/`, and `git check-ignore -v exports/EXPORT_ID/export.json` must match
   the `exports/` rule.

## Delete and cleanup steps

### ct109

```bash
# Remove one export folder immediately
ssh presshub@192.168.77.199 \
  "cd ~/presshub-social-worker && npm run export -- delete EXPORT_ID"

# Sweep all expired folders under PRESSHUB_EXPORT_DIR (JSON summary)
ssh presshub@192.168.77.199 \
  "cd ~/presshub-social-worker && npm run export -- cleanup --json"
```

`delete` refuses invalid IDs, symlinks and paths outside `PRESSHUB_EXPORT_DIR`.
`cleanup` removes folders in `PRESSHUB_EXPORT_DIR` whose `pull.json` `expires_at` has
passed, or whose metadata is missing/invalid and whose folder modification time is older
than the TTL. It checks path containment for every entry, skips symlinks/files and
badly named folders, and reports them under `skipped` in the JSON summary. Every `pull`
and `preflight` also sweeps expired folders before running.

Install the daily systemd timer from
[linux-server.md](../presshub-social-worker/docs/linux-server.md)
(`presshub-export-cleanup.timer` → `presshub-export-cleanup.service`) so expired copies
are swept even when nobody runs a pull.

### Operator machine

Local cleanup needs **no token and no WordPress URL**:

```bash
# From the workspace root (the local copies live in ./exports)
npm --prefix presshub-social-worker run export -- cleanup --local "$PWD/exports" --json

# Or from the worker folder
cd presshub-social-worker
npm run export -- cleanup --local ../exports --json
```

The local sweep uses the same `expires_at` / folder-mtime rule and reports `removed`,
`kept` and `skipped` entries. You can always remove a single copy with
`rm -rf exports/EXPORT_ID`; do not leave copies around after the investigation.

## Token rotation and revocation

- **Rotate/replace:** in WordPress go to **Settings → Connections → Automation worker →
  Export Pull Token** and use **Generate token** (or **Replace** with a custom value of
  at least 32 characters). The plaintext token is shown **once** with `Cache-Control:
  no-store`; copy it somewhere safe immediately. WordPress stores only its SHA-256 hash
  and audits `export_pull_token_regenerated` without the value.
- **Update ct109:** edit `~/presshub-social-worker/.env` (keep mode `600`; for example
  `nano ~/presshub-social-worker/.env` over SSH) and replace
  `PRESSHUB_EXPORT_PULL_TOKEN=...`. No worker restart is needed: each CLI run reads
  `.env` again. Verify permissions only, without printing the value:

  ```bash
  ssh presshub@192.168.77.199 \
    "stat -c '%a %n' ~/presshub-social-worker/.env && grep -q '^PRESSHUB_EXPORT_PULL_TOKEN=ph_exp_' ~/presshub-social-worker/.env && echo 'token line present'"
  ```

- The old token stops working immediately; subsequent requests fail with 401/403.
  Copies already pulled are **not** deleted by rotation — remove them with `delete` /
  `cleanup` / local cleanup.
- **Revoke without replacing:** tick **Remove** for the Export Pull Token and save
  Connections. New pulls/preflights fail; existing copies remain until cleaned up.
- **Rate limit:** if you see `429 export_rate_limited` with `Retry-After`, wait for the
  indicated delay or raise `presshub_ai_export_pull_rate_limit_per_hour` in **Settings →
  Site & system → Logging & retention** (default 20 per hour, 1–240).

## Retention rules

- **Default expiry:** each export gets `expires_at = created_at + PRESSHUB_EXPORT_TTL_HOURS`
  (default 24 hours; per-run `--ttl-hours` 1–168), stored in `pull.json`.
- **ct109:** folders expire at `expires_at`; `cleanup` (and the daily timer) removes them.
  If `pull.json` is missing or invalid, cleanup falls back to the folder modification
  time plus the TTL. `delete EXPORT_ID` removes one folder immediately. Pulls and
  preflights sweep expired folders first.
- **Local copies:** treat them as temporary. Remove `exports/EXPORT_ID/` when finished,
  or sweep with `npm run export -- cleanup --local <dir>` (no token/URL required). The
  local TTL follows `PRESSHUB_EXPORT_TTL_HOURS` or `--ttl-hours`, with the same
  `expires_at` / mtime fallback.
- **WordPress keeps no export copy:** generated files are streamed, not stored on
  WordPress. The audit log keeps counts and refusal reason codes only.
- **Source retention limits what an export can contain:** stored Research Orchestrator
  tool results default to 30 days
  (`presshub_ai_research_orchestrator_result_retention_days`), journalist history keeps
  7 days, and the research day-cost ledger keeps 30 days. Only the time-limited research
  parts report availability: `research_tool_results` and `journalist_history` include
  oldest/newest row dates, their retention days and a note when the requested range
  predates retention; `research_costs` includes `ledger_days: 30`. The other research
  parts (`research_approval_rounds`, `research_comment_reports`, `journalist_questions`)
  carry no retention availability note. An export never pretends a range older than
  retention is complete.
- **Size/span caps:** `presshub_ai_log_export_max_span_days` (default 31) and
  `presshub_ai_log_export_max_size_mb` (default 25, or a lower `--max-mb`) bound each
  response. A size cut stops at a whole record, sets `status: partial` and lists every
  cut; use `--fail-on-partial` to make scripts fail on it.
- **Repeat collapse:** `presshub_ai_log_export_collapse_repeats` (default on) controls
  whether identical repeated `app_log`/`wp_debug_log`/`audit_log` rows are collapsed;
  it is not a size cap, and turning it off exports every row.

## What may be reported or committed

**Never commit or paste exports.** `exports/` is gitignored at the workspace root and
must not be force-added. Generated exports are confidential: they can contain article
drafts, prompts and model responses, editor comments, question answers, stored tool
payloads, logs and audit details. Research exports in particular should be treated as
private investigation material.

- **Safe to report:** export ID, preset/parts, UTC period, counts, status (`complete` /
  `partial`), cuts/problems/availability notes (without raw payload text), byte size,
  SHA-256, `expires_at`, and findings derived from the export.
- **Do not report:** raw export JSON, full log lines, article text/drafts, prompts,
  responses, comments, tool payloads, tokens/secrets, approval-link tokens, reply codes
  or approval/reply hashes. If a specific non-secret value must be shared to reproduce a
  bug, redact it first and keep only the minimum needed; never paste it into issues,
  chat or a PR, and never attach the export files.
- **Credentials:** never put `PRESSHUB_EXPORT_PULL_TOKEN`, `PRESSHUB_WORKER_SECRET` or
  other secrets in the runbook, issues, chat, PRs or shell history. The CLI has no
  `--token` flag and redacts the token from normal output, errors and `pull.json`.
- **Cleanup:** delete the ct109 copy with `delete EXPORT_ID` (or `cleanup`) and the local
  `exports/EXPORT_ID/` copy as soon as the investigation is finished; WordPress can
  always export the data again while it is still within source retention.
