# Stakeholder Contacts & Multi-Channel Outreach — Architecture and Phased Design Specification

**Status:** draft design specification for owner review (docs-only; no code, database tables, or settings shipped yet). **Merging this draft does not approve D2–D7;** owner decisions remain tracked on Issue `#587`.
**Issue:** #587 (design record) / #618 (review and build tracking) | **Target branch:** `main` (re-checked against `origin/main` at `beabeac` / `v2.143.65`).
**Date:** 30 December 2026 (revised 1 January 2027 after the #618 design reviews)
**Scope:** a dedicated Stakeholder Contact List (`PressHub → Contacts`) backed by custom WordPress database tables, bidirectionally linked to existing People fiches (`PressHub → People` / `PressHub_AI_Stakeholders`), storing all popular social media profiles with 1-click addition to Social Harvesting (`PressHub_AI_Social_Monitor`), newsroom-appropriate multi-channel Connections (Email, SMS, WhatsApp, Viber, and Social), and a phased path to human-gated Research Orchestrator outreach.

> **Note on symbols in this document.** Existing PressHub classes, options, and files (such as `PressHub_AI_Stakeholders`, `PressHub_AI_Social_Monitor`, `PressHub_AI_Smtp_Client`, `PressHub_AI_Imap_Client`, `PressHub_AI_Mime_Parser`, `PressHub_AI_Research_Orchestrator`, `PressHub_AI_Research_Evidence`, `PressHub_AI_Journalist_Research_Profile`, `PressHub_AI_Publish_Gate`, `PressHub_Social_Queue`, `PressHub_Social_Dispatcher`, `PressHub_Social_Post_Gate`, `PressHub_Connection_Status`, `PressHub_Setup_Check`, `PressHub_Secret_Field`, `PressHub_Admin_Menu`, `PressHub_Capabilities`, `PressHub_AI_Update_Backup`, and `PressHub_AI_Diagnostics_Export`) are referenced as currently built. Proposed new classes, tables, options, hooks, and tools (such as `PressHub_AI_Contacts`, `PressHub_AI_Outreach_Channels`, `{prefix}presshub_contacts`, and `contacts_lookup`) are explicitly marked as proposed and do **not** exist yet.

---

## 1. Why this exists

PressHub already gathers news, builds a daily dossier, remembers people mentioned in coverage, and orchestrates research articles through `PressHub_AI_Research_Orchestrator`. However, there is a structural gap when a story needs external comment, clarification, or right-of-reply:

1. **No structured stakeholder directory.** The Research Orchestrator can search the web, academic indexes, and internal archives, and it can escalate questions to internal editors via `PressHub_AI_Journalist_Questions`. It has no directory of external stakeholders (politicians, ministries, press offices, academics, unions, NGOs, spokespersons) and no way to know which channel or official office handles comment requests.
2. **Existing People fiches should not hold private contact data.** `PressHub → People` (`PressHub_AI_Stakeholders`) stores auto-extracted newsroom fiches in a single non-autoloaded option (`presshub_ai_stakeholders`, capped at `MAX_FICHES = 250`). Its entries are designed for prompt injection (`PressHub_AI_Stakeholders::apply()`) and long-term memory sync (`PressHub_AI_Memory_Bridge` / Hindsight). Storing private mobile numbers, personal email addresses, consent records, or unlimited organizational contacts inside `presshub_ai_stakeholders` would bloat the option, risk leaking PII into LLM prompts and Hindsight memory, and hit the 250-fiche eviction ceiling.
3. **Promotional messaging APIs are a poor fit for newsroom journalism.** Commercial CPaaS products such as Twilio SMS/WhatsApp, Meta WhatsApp Business Cloud API, and paid Viber Business Messages are built primarily for brand notifications, OTPs, and promotional broadcasts:
   - **WhatsApp Cloud API / Twilio WhatsApp** require explicit prior opt-in and pre-approved templates for outbound messages outside the 24-hour user-initiated window, have no blanket journalism exemption, and automatically reclassify mixed or news-like utility templates as higher-cost Marketing templates.
   - **Alphanumeric SMS senders** (typical of bulk SMS providers) prevent recipients from replying directly to a real Cyprus newsroom phone number and read like spam or marketing alerts.
   - **Viber Business Messages** cannot be used directly from a phone number without an approved corporate CPaaS partner contract, Sender ID vetting, and promotional out-of-session rates, and the Viber Bot API cannot initiate messages to a raw phone number.
   - In Cyprus and Greece, press officers, MPs, and experts routinely expect 1-to-1 requests from a real newsroom email address or a recognized newsroom mobile number on **SMS, WhatsApp, or Viber**—not an automated marketing template.

This specification designs a clean foundation first (dedicated Contacts DB linked to People, social profiles with 1-click Social Harvesting), paired with an **adapter-based channel architecture** where human-assisted click-to-chat deep links (`assisted_link`) provide a zero-ban-risk, zero-template, authentic-number baseline, and newsroom-native transports (dedicated Outreach Mailbox IMAP/SMTP, self-hosted Android SIM SMS bridge, and optional official or worker transports) plug in cleanly behind Connections.

---

## 2. Plain-language glossary

| Term | Plain meaning |
|---|---|
| **Contact** | A row in `{prefix}presshub_contacts`: a person, spokesperson, expert, organization, or press office that PressHub editors (and later the Orchestrator) may contact for comment or right-of-reply. |
| **People fiche** | An existing `PressHub_AI_Stakeholders` record (`PressHub → People`, option `presshub_ai_stakeholders`) built from published briefings to track names, roles, parties, and dated positions for editorial context and Hindsight memory. |
| **Social profile** | A row in `{prefix}presshub_contact_socials` storing one public social media handle or URL for a Contact across supported platforms, plus outreach permissions and any live link to Social Harvesting. |
| **Social Harvesting** | PressHub's existing account-monitoring subsystem (`PressHub_AI_Social_Monitor`), which reads enabled `social_x`, `social_tiktok`, and `social_facebook` entries from `presshub_ai_briefing_sources` via the Pull Mode social worker. |
| **Outreach channel** | A communication medium supported for stakeholder outreach: `email`, `sms`, `whatsapp`, `viber`, or `social` (public `@mention` post; DMs deferred/optional). |
| **Transport mode** | How a channel delivers a message: `assisted_link` (opens a pre-filled link/copy draft for a human editor to press Send from the newsroom's real account/phone), or a configured automated transport (e.g., Outreach Mailbox SMTP/IMAP, Android SMS gateway, EU HTTP SMS gateway, Viber CPaaS, Meta Coexistence API, or optional worker session). |
| **Outreach mailbox** | A dedicated IMAP/SMTP email account (separate from both the Press inbox and the Approval mailbox) used to send stakeholder inquiries and read replies in thread. |
| **Newsroom Android SMS bridge** | A dedicated Android phone holding the newsroom's real local SIM card (for example running an open-source HTTP gateway such as `sms-gate.app` or httpSMS over Tailscale or pulled by the social worker) so SMS inquiries come from a real, replyable newsroom number instead of a promotional sender ID. |
| **Outreach request** | A proposed or active inquiry (`{prefix}presshub_outreach_requests`) tied to a Contact, story/post, channel, questions, deadline, and lifecycle state. |
| **Editor approval gate** | The mandatory human checkpoint where an editor reviews, edits, approves, switches channel, or cancels an Orchestrator-drafted outreach request before anything leaves PressHub. |
| **Record classification** | The journalistic attribution tag set by an editor on every stakeholder reply: `on_the_record` (attributable and citable), `background` (context only, never quoted or attributed directly), or `off_the_record` (internal only, never used in the article). |
| **Cooldown** | The minimum elapsed window after `last_contacted_at` before the Orchestrator may propose contacting the same stakeholder again (unless overridden by an editor). |
| **PII boundary** | The rule that personal phone numbers, private email addresses, WhatsApp/Viber numbers, consent notes, and internal contact notes never enter `presshub_ai_stakeholders`, AI prompts, Hindsight memory, token logs, or standard diagnostics exports. |
| **Structured store** | As defined in `docs/settings-design-principles.md` §2.7: a record set with its own editor and save endpoint outside the settings registry (like fiches and agenda), audited on writes and removed in `uninstall.php`. |

---

## 3. Goals and non-goals

### Goals

1. **Dedicated Contact database with zero cap bottlenecks.** Store unlimited stakeholder Contacts and multi-platform social profiles in `{prefix}presshub_*` custom tables that are indexed, searchable, automatically covered by `PressHub_AI_Update_Backup`, and cleanly removed on uninstall.
2. **Bidirectional, safe linking with `PressHub → People`.** Keep People fiches focused on news-mention editorial knowledge while letting editors jump between a Person and their Contact, auto-pre-fill new Contacts from People, protect linked People fiches from `MAX_FICHES` pruning, and handle People fiche merges without losing or silently overwriting Contact records.
3. **All popular social platforms + 1-click Social Harvesting.** Store handles/links for X, Facebook, Instagram, TikTok, LinkedIn, YouTube, Threads, Bluesky, Telegram, Mastodon, and Other, reconcile live against `presshub_ai_briefing_sources`, and offer a 1-click **Add to Social Harvesting** button for every platform supported by `PressHub_AI_Social_Monitor::SOURCE_TYPES`.
4. **Newsroom-native multi-channel Connections (Email, SMS, WhatsApp, Viber).** Provide Connections groups following `docs/settings-design-principles.md` with adapter-based transports that respect how newsrooms actually contact sources (real email mailbox, real phone number via Android SMS bridge or deep links, zero forced promotional templates).
5. **Clear, realistic path for Research Orchestrator outreach.** Prepare a non-PII read-only lookup tool (`contacts_lookup`) first, followed by a human-gated drafting and reply-to-evidence pipeline (`draft_stakeholder_outreach` → Editor approval → reply classification → verified `stakeholder_response` source).
6. **Zero silent fallbacks and full auditability.** Missing credentials, unconfigured channels, failed sends, `do_not_contact` blocks, and People merge conflicts always fail loudly with structured logs and audit events.

### Non-goals

- **No autonomous, unsupervised external messaging.** The Research Orchestrator never sends an email, SMS, WhatsApp message, Viber message, or public social post to a stakeholder without explicit human editor approval.
- **No bulk promotional or cold-marketing blasts.** This is a 1-to-1 journalistic comment and right-of-reply tool, not a newsletter or campaign sender.
- **No PII in AI prompts or Hindsight.** Personal phone numbers, private emails, consent notes, and contact notes are never sent to LLMs, injected via `PressHub_AI_Stakeholders::apply()`, or retained in `PressHub_AI_Memory_Bridge`.
- **No breaking changes to the worker claim contract.** `/presshub-social/v1/worker/claim` stays untouched (Rule 7.1 of `docs/settings-design-principles.md`); any optional future worker transport uses new dedicated endpoints and explicit capability negotiation.
- **No bypassing editorial gates.** Stakeholder replies never bypass `PressHub_AI_Publish_Gate`, editor record classification, or verbatim quote verification in `PressHub_AI_Journalist_Research_Profile`.
- **No silent transport fallback.** Failed SMTP sends never fall back to PHP `mail()`; a failed SMS/WhatsApp/Viber transport never silently retries over another channel.

---

## 4. Overall architecture & data flow

```mermaid
flowchart TD
    subgraph Editorial_Knowledge["Existing Editorial Knowledge"]
        People["PressHub -> People (PressHub_AI_Stakeholders)"]
        Hindsight["Hindsight Memory (PressHub_AI_Memory_Bridge)"]
        People -. "Non-PII profile index" .-> Hindsight
    end

    subgraph Contacts_DB["Proposed Contacts Store (Slice 1)"]
        Contacts["wp_presshub_contacts (PressHub_AI_Contacts)"]
        Socials["wp_presshub_contact_socials (handles + flags)"]
        Contacts --- Socials
    end

    People <--> |"stakeholder_slug + prune protection + merge hook"| Contacts

    subgraph Harvesting["Existing Social Harvesting"]
        Sources["presshub_ai_briefing_sources"]
        Monitor["PressHub_AI_Social_Monitor"]
        Worker["Social Worker (Pull Mode)"]
        Sources --> Monitor
        Monitor --> Worker
    end

    Socials --> |"1-click Add to Social Harvesting (manage cap)"| Sources

    subgraph Orchestrator_Layer["Research Orchestrator & Gate (Slices 3-4)"]
        Orch["PressHub_AI_Research_Orchestrator"]
        Lookup["contacts_lookup (non-PII read-only)"]
        Draft["draft_stakeholder_outreach (proposed)"]
        Gate["Editor Approval Gate (Hub / Contacts Queue)"]
        Orch --> Lookup
        Lookup --> Contacts
        Orch --> Draft
        Draft --> Gate
    end

    subgraph Channels["Outreach Channel Adapters (Slice 2 + 4/5)"]
        Adapter["PressHub_AI_Outreach_Channels"]
        Email["Email (Outreach Mailbox IMAP/SMTP)"]
        SMS["SMS (Android SIM Bridge / EU HTTP / Assisted)"]
        WA["WhatsApp (Assisted / optional Web or Coexistence)"]
        Viber["Viber (Assisted / optional EU CPaaS)"]
        SocialPub["Social Public Mention (PressHub_Social_Queue)"]
        Gate --> Adapter
        Adapter --> Email
        Adapter --> SMS
        Adapter --> WA
        Adapter --> Viber
        Gate --> SocialPub
    end

    subgraph Replies["Reply Capture & Evidence (Slice 4)"]
        Inbound["Inbound Replies (IMAP poll or Editor-logged)"]
        Classify["Editor Record Classification (on_the_record / background / off_the_record)"]
        Evidence["PressHub_AI_Research_Evidence (stakeholder_response)"]
        Email --> Inbound
        SMS --> Inbound
        WA --> Inbound
        Viber --> Inbound
        Inbound --> Classify
        Classify --> |"on_the_record only"| Evidence
    end
```

**Design principle:** Each layer can ship and deliver value independently. Slice 1 works immediately for the newsroom as a unified Contacts + Social Harvesting directory without requiring any external messaging credentials or Orchestrator changes.

---

## 5. Contact database schema & structured store design

### 5.1 Why custom `{prefix}presshub_*` tables

- **Automatic backups:** `PressHub_AI_Update_Backup` discovers and backs up every `{prefix}presshub_*` table (its `CREATE TABLE` DDL and rows) before every plugin update.
- **No option-size ceiling:** Unlike `presshub_ai_stakeholders` (`MAX_FICHES = 250` in one `wp_options` row), relational tables scale cleanly to thousands of stakeholders, press offices, and social profiles with indexed search and pagination.
- **Clean relational integrity:** Social accounts sit in a child table keyed by `contact_id`, enabling 1-to-many profiles per person (e.g., personal X + official ministry X + LinkedIn + YouTube) and fast lookup by `(platform, handle)`.
- **Pattern alignment:** Follows the exact `create_table()` / `maybe_upgrade()` / `DB_VERSION_OPTION` / `dbDelta()` pattern used by `PressHub_AI_Research_Lessons` and `PressHub_AI_Approval_Mail_Store`, and works on both MySQL and the local SQLite database engine in `dev-env/`.

### 5.2 Table 1 (Slice 1): `{prefix}presshub_contacts`

Option tracking schema version: `presshub_ai_contacts_db_version` (proposed; deleted on uninstall).

```sql
CREATE TABLE {prefix}presshub_contacts (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    stakeholder_slug varchar(191) NOT NULL DEFAULT '',
    display_name varchar(191) NOT NULL,
    name_en varchar(191) NOT NULL DEFAULT '',
    contact_type varchar(32) NOT NULL DEFAULT 'person',
    role_title varchar(191) NOT NULL DEFAULT '',
    organization varchar(191) NOT NULL DEFAULT '',
    beats_tags text NOT NULL,
    languages varchar(64) NOT NULL DEFAULT 'el',
    email_primary varchar(191) NOT NULL DEFAULT '',
    email_secondary varchar(191) NOT NULL DEFAULT '',
    phone_mobile varchar(32) NOT NULL DEFAULT '',
    phone_office varchar(32) NOT NULL DEFAULT '',
    whatsapp_number varchar(32) NOT NULL DEFAULT '',
    whatsapp_same_as_mobile tinyint(1) unsigned NOT NULL DEFAULT 1,
    viber_number varchar(32) NOT NULL DEFAULT '',
    viber_same_as_mobile tinyint(1) unsigned NOT NULL DEFAULT 1,
    email_enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
    sms_enabled tinyint(1) unsigned NOT NULL DEFAULT 0,
    whatsapp_enabled tinyint(1) unsigned NOT NULL DEFAULT 0,
    viber_enabled tinyint(1) unsigned NOT NULL DEFAULT 0,
    preferred_channel varchar(24) NOT NULL DEFAULT 'email',
    website_url varchar(500) NOT NULL DEFAULT '',
    press_office_contact_id bigint(20) unsigned NOT NULL DEFAULT 0,
    outreach_status varchar(24) NOT NULL DEFAULT 'active',
    consent_basis varchar(32) NOT NULL DEFAULT 'unknown',
    consent_notes text NOT NULL,
    do_not_contact_reason varchar(255) NOT NULL DEFAULT '',
    notes text NOT NULL,
    last_contacted_at datetime NULL DEFAULT NULL,
    created_by bigint(20) unsigned NOT NULL DEFAULT 0,
    updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    KEY stakeholder_slug (stakeholder_slug),
    KEY outreach_status (outreach_status),
    KEY display_name (display_name),
    KEY organization (organization),
    KEY preferred_channel (preferred_channel),
    KEY email_primary (email_primary),
    KEY phone_mobile (phone_mobile)
) {charset_collate};
```

> **Uniqueness rule for `stakeholder_slug`:** Enforce 1:1 uniqueness of non-empty `stakeholder_slug` values in **PHP** inside `PressHub_AI_Contacts::save()` / `link_stakeholder()`, **not** with a SQL `UNIQUE KEY`. WordPress `dbDelta()`, MySQL, and SQLite (`dev-env/`) behave inconsistently with multiple empty-string (`''`) or `NULL` values inside `UNIQUE` indexes.

| Column | Allowed values / notes |
|---|---|
| `contact_type` | `person`, `press_office`, `organization`, `spokesperson`, `expert` |
| `beats_tags` | JSON array of normalized lowercase tags (e.g. `["energy","parliament","cyprus-problem"]`) |
| `languages` | Comma-separated ISO codes (subset of `el`, `en`, `tr`; defaults to `el`) |
| `preferred_channel` | `email`, `sms`, `whatsapp`, `viber`, `social`, `press_office` |
| `press_office_contact_id` | Optional self-reference to another contact row (e.g., Minister → Ministry Press Office) |
| `outreach_status` | `active` (eligible under approval gate), `editor_only` (hidden from automated Orchestrator proposals; editors can still use), `do_not_contact` (hard block across code), `archived` (soft-hidden from default list) |
| `consent_basis` | `public_figure`, `press_contact`, `explicit_opt_in`, `unknown` |
| `whatsapp_same_as_mobile` / `viber_same_as_mobile` | When `1`, the effective number resolves from `phone_mobile`, `save()` clears any stored `whatsapp_number` / `viber_number` to `''` (the form disables that input), and a stale separate number is never kept or used |
| `email_enabled` / `sms_enabled` / `whatsapp_enabled` / `viber_enabled` | Per-contact opt-in/reachability switches; a channel is offered only when enabled AND has a valid address/number |

> **Column write rules:** `TEXT NOT NULL` columns without a SQL default (`beats_tags`, `consent_notes`, `notes`; and in §5.4 the message text columns) are always bound explicitly by the store's insert/update helpers (`beats_tags` defaults to `'[]'`, text notes to `''`), so MySQL strict mode never receives an omitted column. All `*_at` columns store UTC; `last_contacted_at` is written only when a request is actually dispatched (§10.2).

### 5.3 Table 2 (Slice 1): `{prefix}presshub_contact_socials`

```sql
CREATE TABLE {prefix}presshub_contact_socials (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    contact_id bigint(20) unsigned NOT NULL,
    platform varchar(32) NOT NULL,
    handle varchar(191) NOT NULL DEFAULT '',
    profile_url varchar(500) NOT NULL,
    label varchar(64) NOT NULL DEFAULT '',
    is_verified_official tinyint(1) unsigned NOT NULL DEFAULT 0,
    allow_public_mention tinyint(1) unsigned NOT NULL DEFAULT 0,
    allow_dm varchar(16) NOT NULL DEFAULT 'unknown',
    harvest_source_id varchar(64) NOT NULL DEFAULT '',
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    KEY contact_id (contact_id),
    KEY platform_handle (platform, handle),
    KEY harvest_source_id (harvest_source_id)
) {charset_collate};
```

| Column | Notes |
|---|---|
| `platform` | `x`, `facebook`, `instagram`, `tiktok`, `linkedin`, `youtube`, `threads`, `bluesky`, `telegram`, `mastodon`, `other` |
| `handle` | Normalized lowercase handle without leading `@` (where applicable), parsed per platform rules (§7.1) |
| `label` | Optional disambiguator when a contact has multiple accounts on one platform (e.g., `Personal`, `Official`, `Press Office`) |
| `is_verified_official` | Marks the authoritative/official account verified by an editor |
| `allow_public_mention` | Whether editors approve tagging this account in a public outreach post (Slice 4) |
| `allow_dm` | `unknown`, `yes`, or `no` — tracks whether DMs are known to be open/accepted |
| `harvest_source_id` | Cached `id` from `presshub_ai_briefing_sources`; always reconciled live against current sources (§7.2) |

### 5.4 Forward schema (Slice 4): outreach requests & message log

Two additional tables are planned for Slice 4 (not created in Slice 1 so no unused tables ship early):

- **`{prefix}presshub_outreach_requests`** — tracks each inquiry lifecycle:
  - `id`, `contact_id`, `post_id` (working research article ID, optional), `round` (approval round, optional), `requested_by` (`orchestrator` | `editor`), `editor_user_id`, `channel`, `transport`, `target_social_id` (for public `@mention`), `language`, `subject`, `body`, `questions_json`, `reason`, `status` (`draft` | `awaiting_editor` | `sending` | `sent` | `assisted_pending` | `replied` | `no_reply` | `cancelled` | `failed`), `reply_code` (for email threading), `deadline_at`, `approved_by`, `approved_at`, `sending_started_at`, `sent_at`, `replied_at`, `error_message`, `created_at`, `updated_at`.
  - **Note:** `sending` is the transient lock state entered atomically via conditional SQL `UPDATE` (§10.2) to prevent duplicate sends across concurrent requests or double-clicks. `sending_started_at` records when that lock was taken so `PressHub_AI_Outreach_Cleanup` can fail stale locks (`STALE_SENDING_SECONDS`, §10.2) and move elapsed dispatched requests to `no_reply`; it never auto-resends.
- **`{prefix}presshub_outreach_messages`** — append-only log of outbound messages and inbound replies:
  - `id`, `request_id`, `contact_id`, `direction` (`outbound` | `inbound`), `channel`, `transport`, `external_message_id` (`varchar(191) NULL DEFAULT NULL`), `in_reply_to`, `sender_ref`, `recipient_ref`, `subject`, `body` (raw inbound/outbound text — **never** sent to LLMs or standard exports), `approved_excerpt` (`text NOT NULL`; editor-verified, signature- and quote-stripped excerpt eligible for model/evidence use per §10.3), `raw_headers_json`, `record_status` (`unreviewed` | `on_the_record` | `background` | `off_the_record` | `rejected`), `verified_by`, `verified_at`, `evidence_ref`, `created_at`.
  - **Idempotency / deduplication (race-safe):** `external_message_id` is `NULL` when a channel/editor log has no real external id (for example editor-logged assisted messages). The table carries `UNIQUE KEY channel_ext_msg (channel, external_message_id)`; MySQL and SQLite both allow multiple `NULL` values in a unique index, so the earlier empty-string `UNIQUE` concern does not apply. Webhook and IMAP ingestion inserts with a plain `INSERT` (or `INSERT IGNORE`) and treats a duplicate-key result as an already-seen delivery: return `200 OK`, write no second row, and trigger no duplicate notification. No separate check-then-insert PHP race is used.

### 5.5 Normalization and validation rules

- **Phone numbers (`phone_mobile`, `phone_office`, `whatsapp_number`, `viber_number`):** Stored in strict E.164 format (`+<country><digits>`, 8–15 digits total after stripping spaces, hyphens, parentheses, and dots). Reject malformed inputs with a clear field-level validation error. Optionally allow editors to enter a local 8-digit Cyprus number only when they explicitly choose a Cyprus prefix helper in the form—never silently guess a country code for ambiguous numbers.
- **Email addresses:** Validated with `sanitize_email()` + `is_email()`. Reject malformed values loudly.
- **Websites & social URLs:** Validate the raw submitted string's scheme **before** calling `esc_url_raw()` (WordPress strips disallowed protocols instead of surfacing a field error): parse `wp_parse_url( $raw, PHP_URL_SCHEME )`, lowercase it, and require the exact allowlist. **Social profile URLs strictly require `https://`** — reject `http://`, `javascript:`, and all non-HTTPS schemes with a clear field-level error, never silently rewriting or upgrading the URL. **`website_url`** accepts `https://` or `http://` exactly as entered and rejects all other schemes. Only after the raw-scheme check run `esc_url_raw()` and platform-specific host checks so an X handle cannot be stored in a TikTok row.
- **Handles:** Reuse `PressHub_AI_Social_Monitor::parse_handle()` for `x`, `tiktok`, and `facebook` (zero duplicated parsing logic). Add dedicated, tested parsers for `instagram`, `linkedin`, `youtube`, `threads`, `bluesky`, `telegram`, and `mastodon` (§7.1).

---

## 6. Bidirectional linking with `PressHub → People` (`PressHub_AI_Stakeholders`)

### 6.1 Clean separation of responsibilities

| Concern | `PressHub → People` (`PressHub_AI_Stakeholders`) | `PressHub → Contacts` (proposed `PressHub_AI_Contacts`) |
|---|---|---|
| Storage | `presshub_ai_stakeholders` option (`MAX_FICHES = 250`) | `{prefix}presshub_contacts` + `{prefix}presshub_contact_socials` |
| Purpose | Track public news mentions, roles, parties, and dated positions for editorial context | Store contact details, social accounts, consent status, outreach eligibility, and channels |
| AI / Hindsight exposure | Injected via `apply()` and synced as Hindsight profiles | **Never** synced to Hindsight; PII **never** injected into prompts |
| Populated by | Automatic extraction after each daily digest + editor edits | Manual editor entry or 1-click promotion from People |
| Link key | Array slug (`$slug`) | `stakeholder_slug` column (1:1 enforced in PHP) |

### 6.2 Strict PII boundary

1. Contact columns (`email_primary`, `email_secondary`, `phone_mobile`, `phone_office`, `whatsapp_number`, `viber_number`, `consent_notes`, `do_not_contact_reason`, `notes`) are **never** copied into `presshub_ai_stakeholders`.
2. Raw outreach message bodies (`{prefix}presshub_outreach_messages.body`, which frequently include email signatures, phone numbers, postal addresses, and quoted headers) and `raw_headers_json` are **never** sent to any LLM prompt, Orchestrator view, evidence pack, generation record, or standard diagnostics export. Only an editor-reviewed `approved_excerpt` (with signatures, quoted history, and contact details removed) may enter model context or evidence (§10.3).
3. `PressHub_AI_Stakeholders::apply()`, `PressHub_AI_Memory_Bridge`, `PressHub_AI_Generation_Recorder`, and `PressHub_AI_Token_Logger` never read `{prefix}presshub_contacts` PII columns.
4. The Diagnostics Export (`PressHub_AI_Diagnostics_Export`) excludes contact PII tables and raw outreach message bodies by default unless an explicit future allowlisted, blocklist-filtered option is added.

### 6.3 Protecting linked People fiches from auto-pruning

`PressHub_AI_Stakeholders::store()` currently drops the least recently seen unedited/unlocked fiches when count exceeds `MAX_FICHES = 250`. Slice 1 adds a minimal filter inside `store()`:

```php
$protected = function_exists( 'apply_filters' )
    ? (array) apply_filters( 'presshub_ai_stakeholders_protected_slugs', [] )
    : [];
```

`PressHub_AI_Contacts::register_hooks()` hooks `presshub_ai_stakeholders_protected_slugs` and returns all non-empty `stakeholder_slug` values referenced in `{prefix}presshub_contacts`. Any fiche linked to a Contact becomes ineligible for automatic eviction—even if it was never manually edited or locked.

**Boundary when protected + edited + locked fiches exceed `MAX_FICHES` (250):**
- `PressHub_AI_Stakeholders::store()` **never** drops protected, edited, or locked fiches to force the count back under 250.
- Instead, it allows `presshub_ai_stakeholders` to grow past `MAX_FICHES` temporarily rather than silently losing editorial links, logs a structured `WARNING` via `PressHub_AI_Logger::warning()` (context: `total`, `limit`, `protected_count`, `unedited_remaining`), and renders a non-blocking editorial notice on `PressHub → People` advising editors to merge or archive stale fiches.

### 6.4 Handling People fiche merges safely

When an editor merges duplicate People fiches via `PressHub_AI_Stakeholders::merge_fiches( $into, $from, $user_id )`, Slice 1 fires:

```php
do_action( 'presshub_ai_stakeholder_merged', $into, $from, $user_id );
```

`PressHub_AI_Contacts::on_stakeholder_merged( $into, $from, $user_id )` handles all four cases deterministically:

1. **Neither linked:** no-op.
2. **Only `$into` linked:** no-op (existing link stays valid).
3. **Only `$from` linked:** re-link that Contact's `stakeholder_slug` from `$from` to `$into`, log `INFO`, and audit `contact_stakeholder_relinked` (`contact_id`, `from_slug`, `into_slug`, `user_id`).
4. **Both `$into` and `$from` linked (conflict):** **never** silently delete, merge, or overwrite either Contact (they may carry conflicting phone numbers, emails, or `do_not_contact` flags). Keep both Contacts' contact fields intact; only clear the now-dangling `stakeholder_slug` on the `$from` Contact to `''`, so no lookup, export, or protected-slug filter returns a slug whose fiche no longer exists (`stakeholder_lookup`, `contacts_lookup`, and `presshub_ai_stakeholders_protected_slugs` only use slugs present in `PressHub_AI_Stakeholders::all()`). Record the conflict in the non-PII option `presshub_ai_contacts_merge_conflicts` (`contact_id`, `from_slug`, `into_slug`, `detected_at`, `user_id`; non-autoloaded), log `WARNING` via `PressHub_AI_Logger`, audit `contact_stakeholder_merge_conflict`, and show a persistent notice on `PressHub → Contacts` plus a banner on each affected Contact and a link from `PressHub → People`, prompting the editor to resolve the duplicate via **Merge Contacts** or **Link to People** (`$into`). Resolving clears that conflict entry and audits `contact_stakeholder_merge_conflict_resolved`; deleting the Contact also clears its entry. The notices are rendered from this option (no separate transients), so deleting the option on uninstall (§12.4) clears them; covered by `ContactsTest.php`.

### 6.5 UI flows on both screens

- **`PressHub → People` list and edit screens:**
  - Add a **Contact** column in the People table showing compact status badges (e.g., `Active · Email, WhatsApp`, `Do not contact`, or `—`).
  - On each fiche's edit form, show either:
    - **Open Contact** (with linked summary and enabled channels), or
    - **Add to Contacts** (opens the new-contact form pre-filled with `name`, `name_en`, `role`, `party` → `organization`, and `stakeholder_slug`).
- **`PressHub → Contacts` list and edit screens:**
  - Search by name, English name, organization, email, phone, or social handle; filter by `outreach_status`, `contact_type`, `preferred_channel`, `language`, `beat/tag`, and `Linked to People` (`yes` / `no`). PII-bearing search terms (email, phone) are submitted through a nonce-checked POST search form, never in URL/GET query strings (so they do not land in browser history or access logs); name, organization, status, tag, and linked filters may stay GET.
  - On a linked Contact's edit screen, show a read-only **Linked People fiche** card displaying role, party, mention count, last seen date, latest 3 dated positions, and a link to edit the fiche in `PressHub → People`.
  - Provide an explicit **Sync name/role from People** button (never silently overwriting editor-curated Contact fields when a People fiche updates automatically).
  - For unlinked Contacts, provide a **Link to People** picker powered by `PressHub_AI_Stakeholders::find_slug()` and `PressHub_AI_Stakeholders::fold()` (handles Greek accents/case folding), plus an optional **Create People fiche** button for public figures added to Contacts before appearing in a Daily Briefing.

---

## 7. Social media profiles, 1-click Social Harvesting, and social outreach

### 7.1 Supported platforms matrix

| Platform key | Canonical URL format | Handle parser | Social Harvesting (`PressHub_AI_Social_Monitor::SOURCE_TYPES`) | Public `@mention` feasibility | DM API / automation reality |
|---|---|---|---|---|---|
| `x` | `https://x.com/<handle>` | Reuse `PressHub_AI_Social_Monitor::parse_handle( $url, 'x' )` | **Yes (`social_x`)** | Strong — supported via existing X posting stack | Paid X API tier required or Playwright anti-bot/account risk; recipient DMs may be closed |
| `facebook` | `https://www.facebook.com/<vanity>` or `profile.php?id=<id>` | Reuse `PressHub_AI_Social_Monitor::parse_handle( $url, 'facebook' )` | **Yes (`social_facebook`)** | Moderate — Page tagging works for Pages, limited for personal profiles | Meta Graph API blocks cold DMs (24-hour user-initiated rule only) |
| `tiktok` | `https://www.tiktok.com/@<handle>` | Reuse `PressHub_AI_Social_Monitor::parse_handle( $url, 'tiktok' )` | **Yes (`social_tiktok`)** | Limited — video caption `@mention` only | No cold-DM API; restricted to mutuals/open settings in app |
| `instagram` | `https://www.instagram.com/<handle>/` | Proposed parser (1–30 chars `[a-z0-9._]`, reserved paths excluded) | Planned (not in `SOURCE_TYPES` yet) | Moderate — caption `@mention` on image/Reel posts | Meta Graph API blocks cold DMs (24-hour user-initiated rule only) |
| `linkedin` | `https://www.linkedin.com/in/<slug>` or `/company/<slug>` | Proposed parser (keeps type prefix `in/` or `company/`) | Not currently supported | Very limited via API | No official cold-DM API (InMail / Sales Navigator only) |
| `youtube` | `https://www.youtube.com/@<handle>` or `/channel/<id>` | Proposed parser | Not currently supported | N/A (video platform) | No DM feature |
| `threads` | `https://www.threads.net/@<handle>` | Proposed parser | Not currently supported | Moderate (when Threads posting exists) | No cold-DM API |
| `bluesky` | `https://bsky.app/profile/<handle>` | Proposed parser (domain/handle format) | Not currently supported | Strong (AT Protocol) | AT Protocol chat supports DMs only if recipient allows them |
| `telegram` | `https://t.me/<username>` | Proposed parser (5–32 chars `[a-z0-9_]`) | Not currently supported | Public channels/groups only | Bot API requires user to start bot first; `https://t.me/<username>` works as human click-to-chat |
| `mastodon` | `https://<instance>/@<user>` | Proposed parser (stores `<user>@<instance>`) | Not currently supported | Strong (ActivityPub) | Direct-visibility posts possible only with explicit Mastodon token; respectful outreach norms apply |
| `other` | Any validated `https://` profile URL | Raw normalized URL | No | Manual | Manual |

### 7.2 1-click "Add to Social Harvesting" button

The button is designed to integrate directly with PressHub's existing News Sources list (`presshub_ai_briefing_sources`) without creating a second harvesting store:

1. **Dynamic platform eligibility.** Check `array_search( $profile['platform'], PressHub_AI_Social_Monitor::SOURCE_TYPES, true )`. Today that enables the button for **X** (`social_x`), **TikTok** (`social_tiktok`), and **Facebook** (`social_facebook`). Any future platform added to `PressHub_AI_Social_Monitor::SOURCE_TYPES` automatically gains the button without changing Contacts UI code.
2. **Live reconciliation (no stale cache drift).** On render and before mutating, match each eligible social row against `PressHub_AI_Settings_Storage::get_briefing_sources()` by `(source_type, parsed_handle)`—not only by `harvest_source_id`. If an editor manually edits, disables, or removes that account in **Settings → Daily Briefing → Sources & harvesting**, the Contact screen reflects the real state immediately.
3. **Three explicit button states:**
   - **Not in sources:** primary compact button **Add to Social Harvesting**. Clicking delegates to the single existing writer, **`PressHub_AI_Briefing_Admin::save_news_source()`** (never a bare `sanitize_briefing_sources()` + `update_option()` write), passing:
     - `url`: canonical URL from `PressHub_AI_Social_Monitor::profile_url( $platform, $handle )`
     - `type`: matching `social_x` / `social_tiktok` / `social_facebook`
     - `name`: `<Contact display_name>` (plus `label` in parentheses when present)
     - `category`: `Social` (proposed default, D6)
     - `enabled`: `true`
     - `notes`: `Added from PressHub Contacts (#<contact_id>)` (no PII copied)
     - Inherits `save_news_source()`'s validation, sanitization, and `news_source_added` audit event, then stores the returned `id` in `harvest_source_id` on the social row.
     - **Server-side idempotency (double-click/double-POST safe):** the handler ignores the rendered state and, inside a short per-social atomic lock (for example an `INSERT IGNORE` lock option/transient with a TTL), re-runs live reconciliation before calling `save_news_source()`. `save_news_source()` itself appends a new random `src_…` entry with no URL/type dedupe (verified at `class-briefing-admin.php` L48–L120), so if a matching `(source_type, parsed_handle)` already exists the handler stores/returns that existing source id and does not create a second entry. If `toggle_news_source()` returns `null` because the source disappeared between render and click, the handler returns a `WP_Error` (`source_not_found`) and refreshes the state without mutation. `ContactsTest.php` covers a double POST creating exactly one source and one audit event.
   - **Present and enabled:** green pill **In Social Harvesting ✓** with a link to **Daily Briefing → Sources & harvesting**.
   - **Present but disabled:** warning pill **In Sources (paused)** with a 1-click **Enable in Harvesting** button that calls **`PressHub_AI_Briefing_Admin::toggle_news_source( $source_id, true )`** on the existing entry (inheriting its `news_source_toggled` audit event) without duplicating it.
4. **Permissions & nonce (Rule 3.3).** Because `presshub_ai_briefing_sources` is a registered setting, the action strictly requires `PressHub_Capabilities::manage()` (in addition to a per-row nonce). Editors who can view Contacts under `PressHub_Capabilities::briefing()` but lack `manage()` see the current status badge without the mutating button.
5. **Global monitor switch notice.** If `PressHub_AI_Settings_Storage::get_social_monitor_enabled()` is currently `false`, adding an account still succeeds and displays a clear inline notice linking to **Settings → Social listening → Account monitoring**. PressHub **never** silently flips the global Social Monitor switch on.
6. **Audit & logging.** Alongside the `news_source_added` / `news_source_toggled` event written by `PressHub_AI_Briefing_Admin`, Contacts audits `contact_social_added_to_harvesting` (or `contact_social_harvesting_enabled`) with `contact_id`, `social_id`, `platform`, `handle`, `source_id`, and `user_id`—and writes an `INFO` log line. (Rule 1.3 acceptance for this action button on Contacts is tracked as **D7** on `#587`.)

### 7.3 Social media outreach: public `@mention` posts vs. DMs

- **Public `@mention` posts (supported path in Slice 4):**
  - Useful for asking public officials, ministries, or press accounts for comment when a private channel is unavailable or when transparent right-of-reply is appropriate.
  - Enqueues a standard post through `PressHub_Social_Queue` / `PressHub_Social_Dispatcher`, passing through `PressHub_Social_Post_Gate` and requiring `PressHub_Capabilities::social()` at dispatch/approval time (in addition to the Editor Approval Gate).
  - Targets only rows where `allow_public_mention = 1` and `outreach_status = 'active'`.
  - Best suited to **X** (and secondarily Facebook Pages / Instagram captions).
- **Direct messages (metadata now, deferred automation):**
  - Storing `allow_dm` (`unknown` / `yes` / `no`) in Slice 1 prepares the data model and shows editors whether a contact accepts DMs.
  - For **Telegram**, Slice 2 can also render an `assisted_link` (`https://t.me/<username>`) with copy draft.
  - Automated DMs via Playwright (e.g., X) are **not** part of Slices 1–4 due to account-ban risk, anti-bot friction, and closed-DM settings. They are isolated as an optional, explicit opt-in evaluation in Slice 5.

---

## 8. Newsroom-native communication channels & Connections design

To reflect the realities of a news organization in Cyprus/Europe—and avoid sounding like automated promotional spam—PressHub decouples outreach logic from any single commercial SaaS via a proposed `PressHub_AI_Outreach_Channel` adapter interface:

- `id(): string` (`email`, `sms`, `whatsapp`, `viber`)
- `transport(): string` (`disabled`, `assisted_link`, `smtp_imap`, `android_sms_gateway`, `http_sms_gateway`, `whatsapp_web_worker`, `whatsapp_coexistence_api`, `viber_cpaas`)
- `is_configured(): bool`
- `build_assisted_link( array $contact, array $draft ): ?array` (URI + formatted copy text)
- `send( array $request, array $contact ): array|WP_Error`
- `test_connection(): array` (`{ success: bool, message: string }`, called **only** when an operator clicks Test / Recheck)

**Key principle:** Every messaging channel supports **`assisted_link`** (human-assisted click-to-chat from the newsroom's real phone/Desktop app) as a first-class, zero-cost, zero-template, zero-ban-risk mode. Automated sending is an optional layer configured explicitly in **Settings → Connections**.

### 8.1 Channel strategy comparison matrix

| Channel | Recommended newsroom transport | Alternative / optional transports | Two-way reply capture | Promotional / template friction | Ban / reputation risk | Target slice |
|---|---|---|---|---|---|---|
| **Email** | **Dedicated Outreach Mailbox** (IMAP + SMTP, reusing `PressHub_AI_Smtp_Client` / `Imap_Client` / `Mime_Parser`) selected by the explicit email mode (`smtp_imap`), with `assisted_link` (`mailto:`) as its own explicit mode | None needed | **Automatic** (IMAP poll + RFC 5322 thread matching); editor-logged with `mailto:` | **None** | Very low (with valid SPF/DKIM/DMARC) | **S2** (Conn) / **S4** (Auto) |
| **SMS** | **Self-hosted Android Newsroom Phone Bridge** (real Cyprus SIM via `sms-gate.app` / httpSMS) + `sms:` assisted link | EU/Cyprus two-way HTTP SMS gateway (configurable generic webhook/API or Vonage/Infobip) | **Automatic** with Android bridge or two-way gateway; editor-logged with `sms:` | **None** on real SIM; avoid alphanumeric one-way senders | Low at journalistic volume (rate-capped) | **S2** (Conn) / **S4** (Auto) |
| **WhatsApp** | **Assisted Click-to-Chat** (`https://wa.me/<e164>?text=...`) from real newsroom phone/Desktop | (a) Optional linked-device WhatsApp Web via `presshub-social-worker` (S5, ToS caution); (b) Meta Cloud API **Coexistence** for opted-in press desks (24h window) | Editor-logged (baseline); automatic via worker/webhook in optional modes | **High** on Meta/Twilio API (templates + Marketing auto-reclassification); **None** on Assisted | **Zero** (Assisted); **Moderate** (Web automation) | **S2** (Assisted) / **S5** (Optional auto, unless D2 selects Coexistence for S2) |
| **Viber** | **Assisted Click-to-Chat** (`viber://chat?number=%2B<digits>`) + copy draft on real Cyprus number | Official **Viber Business Messages** via EU CPaaS (Infobip, CM.com, Sinch, Messaggio, BSG) if newsroom obtains verified press-desk Sender ID | Editor-logged (baseline); webhook with CPaaS | **High** on Business API (CPaaS contract + vetted Sender ID); **None** on Assisted | **Zero** (Assisted); **High** on fragile desktop RPA | **S2** (Assisted) / **S5** (Optional auto, unless D2 selects CPaaS for S2) |
| **Social** | **Public `@mention` post** via existing `PressHub_Social_Queue` | Telegram `t.me/` assisted link; optional X DM evaluation in S5 | Manual / existing Social Monitor | Low on public posts | Low (public, human-approved) | **S1** (Data) / **S4** (Public post) |

### 8.2 Channel details

#### Email — Dedicated Outreach Mailbox (IMAP + SMTP)
- **Why:** Email remains the formal, auditable standard for press offices, ministries, EU institutions, and right-of-reply requests (with timestamped delivery proof).
- **Architecture:** Reuses the exact pure-PHP classes built for `#549` (`PressHub_AI_Smtp_Client`, `PressHub_AI_Imap_Client`, `PressHub_AI_Mime_Parser`), with its **own** mailbox login, SMTP host/port/encryption, and `Sent` folder—strictly separate from both the Press release inbox and the Approval mailbox.
- **Mode & availability (explicit, no silent fallback):** `presshub_ai_outreach_email_mode` (Connections → `outreach-mailbox`) selects `disabled` (`default`) | `assisted_link` (`mailto:` draft for a human editor) | `smtp_imap` (automated Outreach Mailbox). In `smtp_imap`, incomplete IMAP/SMTP credentials refuse sends with `WP_Error` (`outreach_mailbox_unconfigured`), add a `PressHub_Setup_Check::problems()` item, and **never silently fall back** to `mailto:` or PHP `mail()`. Only the selected mode is offered in the approval gate and `contacts_lookup.available_channels`; `disabled` hides/disables email.
- **Threading, Sent archive & polling:** Outbound inquiries send `Message-ID` headers (`outreach-<req_id>-<rand>@<host>`), include a compact inquiry reference tag in the subject or footer, and perform best-effort IMAP `APPEND` into the mailbox's `Sent` folder. Slice 4 polls IMAP on the `presshub_ai_outreach_mailbox_poll` cron every `presshub_ai_outreach_mailbox_poll_minutes` (1–60, default 5; `daily-briefing → briefing-research`) using `In-Reply-To` / `References` / reference tag and sender matching; replies land `unreviewed` (§10.3). It follows the existing Approval mailbox pattern: a custom interval schedule (recorded in an interval option like `presshub_ai_approval_mailbox_interval`), saved/rescheduled when `..._poll_minutes` changes, and scheduled **only while `presshub_ai_outreach_email_mode = 'smtp_imap'`** (cleared when the mode changes away).
- **Test connection:** Validates both IMAP login (read-only) and SMTP login/quit without sending an email or moving messages; records result under `PressHub_Connection_Status` id `outreach_mailbox`.

#### SMS — Newsroom Mobile Number First
- **Primary automated option (`android_sms_gateway`):** A dedicated, always-powered Android phone holding a real Cyprus SIM card running an open-source HTTP gateway (such as `sms-gate.app` / capcom6 or httpSMS).
  - Outbound SMS comes from the newsroom's real mobile number (`+357...`), never an anonymous marketing header.
  - Recipients can reply directly; inbound replies arrive back via webhook or worker pull.
  - **Networking:** Prefer reaching the phone over a private mesh VPN (e.g., Tailscale) or having `presshub-social-worker` relay between WordPress and the local LAN phone so neither WordPress nor the phone exposes unauthenticated ports to the public internet.
  - **Rate guardrails (Slice 4):** Enforce site-wide per-hour and per-day SMS send caps (`presshub_ai_outreach_sms_max_per_hour` and `presshub_ai_outreach_sms_max_per_day`, registered in **Slice 4** under **Site & system → Rate limits**, alongside the first SMS send handler, §8.5) covering both standalone Contacts sends and Research outreach — never batch blasts. S2 ships no send path and registers no SMS cap setting (Rule 2.2).
  - **Outbound timeout:** Android-gateway and HTTP-gateway requests use `presshub_ai_outreach_sms_timeout` (5–120 s, default 30); a timeout returns `WP_Error`, marks the request `failed`, and never silently retries or switches channels.
  - **Test connection:** Performs a read-only device health/ping check (never sends a billable SMS); records under `outreach_sms`.
- **Optional cloud option (`http_sms_gateway`):** Generic configurable HTTPS REST adapter (base URL, auth token, sender/from number, request timeout; inbound webhook secret registered only with the REST receiver in §8.4) supporting EU/Cyprus two-way gateways (e.g., Vonage, Infobip, local carriers). UI explicitly flags that alphanumeric Sender IDs break two-way replies.
- **Baseline (`assisted_link`):** Generates `sms:+<digits>?&body=<encoded>` (with platform-safe copy button for desktop editors).

#### WhatsApp — No Promotional Templates for Journalism
- **Why not Twilio / Meta Cloud API by default:** Meta requires explicit opt-in and pre-approved templates outside the 24-hour user-initiated window, offers no journalism exemption, and since 2025/2026 automatically reclassifies utility templates containing news/editorial calls-to-action as Marketing templates. Calling press officers cold via the Cloud API risks billing spikes and permanent number bans.
- **Primary baseline in S2 (`assisted_link`):** Click-to-chat URL `https://wa.me/<e164_digits>?text=<url_encoded_draft>` opens directly in the editor's real WhatsApp Mobile or WhatsApp Desktop session, preserving authentic identity, end-to-end encryption, and zero template/ban risk. Editor clicks **Mark sent** and pastes/logs the stakeholder's reply when received.
- **Optional automated transport in S5 (`whatsapp_web_worker`):** Linked-device WhatsApp Web automation inside `presshub-social-worker` using a **dedicated newsroom SIM** (never a journalist's personal phone), reusing existing Playwright session management and `challenge-backoff.ts`. Supports reading full reply threads and optional voice-note transcription via existing Gemini audio helpers. Requires an explicit opt-in checkbox acknowledging WhatsApp ToS/account-ban risk and strict low daily volume caps.
- **Optional official API transport (`whatsapp_coexistence_api`):** Meta WhatsApp Business Cloud API **Coexistence Mode** (keeps the mobile app live alongside Cloud API) strictly for **explicitly opted-in** contacts/press desks or replies inside the 24-hour user-initiated Service Window. If **D2** selects it for S2, its endpoint/credential/timeout fields, test pill and §8.5 rows ship in S2 with the adapter; otherwise they ship in the owner-approved S5 issue. All secrets live in Connections via `PressHub_Secret_Field` and are added to the §8.5 inventory before coding.

#### Viber — Essential Cyprus / Greece Newsroom Channel
- **Technical reality:**
  - The standard **Viber Bot API** cannot initiate a message to a raw phone number; the recipient must message the bot first.
  - **Viber Business Messages** requires onboarding through an authorized European CPaaS partner (e.g., Infobip, CM.com, Sinch, Messaggio, BSG), corporate documentation, a registered alphanumeric Sender ID, monthly maintenance/minimum fees, and promotional out-of-session rates.
  - **Viber has no web client**, so it cannot use Playwright browser automation the way WhatsApp Web can.
- **Primary baseline in S2 (`assisted_link`):** Deep link `viber://chat?number=%2B<e164_digits>` paired with a 1-click **Copy message** button and pre-filled draft. Clicking opens the exact chat directly inside Viber Desktop or Viber Mobile on the newsroom's real Cyprus number—no need to manually save the number to the phone's address book first. Editor presses Send, clicks **Mark sent**, and logs any reply.
- **Optional official API transport (`viber_cpaas`):** If the newsroom later obtains a verified press-desk Sender ID through Infobip, CM.com, or another EU CPaaS partner, an adapter plugs into the same interface (endpoint URL, API key via `PressHub_Secret_Field`, Sender ID, optional webhook secret) with a read-only Test button (`outreach_viber`).
- **Explicit non-recommendation (deferred):** Unofficial Viber Desktop UI/RPA automation (PyAutoGUI/AutoHotkey) is fragile against UI updates, requires an unlocked interactive desktop, and carries high spam-ban risk. Do **not** build it unless the owner explicitly accepts those trade-offs in a dedicated Slice 5 issue.

### 8.3 Layout in `PressHub → Settings → Connections` (Slice 2)

Add two groups inside the existing `connections` section (`PressHub_Settings_Sections::definitions()['connections']['groups']`)—no new top-level section needed:

1. **`outreach-mailbox` — Outreach mailbox**
   - **Email mode** selector (`disabled` | `assisted_link` | `smtp_imap`, default `disabled`; `presshub_ai_outreach_email_mode`).
   - IMAP host, port, encryption (`ssl`/`tls`/`none`), verify SSL, username, password (`PressHub_Secret_Field::render()` + remove checkbox), timeout.
   - SMTP host, port, encryption (`tls`/`ssl`/`none`), `Sent` folder name.
   - **Test connection** button → updates `PressHub_Connection_Status` id `outreach_mailbox`.
   - Read-only link to Daily Briefing / Research outreach controls (once S4 ships).
2. **`outreach-messaging` — SMS, WhatsApp & Viber**
   - **S2 mode values depend on D2 (owner decision, §14):** `disabled` and `assisted_link` always ship in S2; an automated transport mode (`android_sms_gateway`, `http_sms_gateway`, `whatsapp_coexistence_api`, `viber_cpaas`) ships in S2 **only if D2 selects it for S2** — with its conditional fields, secrets, **Test connection** pill, `WATCHED` entries and §8.5 rows in that same slice; otherwise it and its fields move to S5. `whatsapp_web_worker` is always S5.
   - **SMS:** mode selector (`disabled` | `assisted_link` always; `android_sms_gateway` / `http_sms_gateway` only if D2 selects them for S2, else S5; default `disabled`), conditional fields for a selected gateway (base URL, API token/secret via `PressHub_Secret_Field`, sender/device ID, request timeout), **Test connection** button (`outreach_sms`) when a gateway mode ships.
   - **WhatsApp:** mode selector (`disabled` | `assisted_link` always; `whatsapp_coexistence_api` ships in S2 only if D2 selects it for S2, else S5; `whatsapp_web_worker` always S5; each automated mode brings its conditional fields, **Test connection** button `outreach_whatsapp`, and `WATCHED` entries in the slice that ships it).
   - **Viber:** mode selector (`disabled` | `assisted_link` always; `viber_cpaas` ships in S2 only if D2 selects a Viber CPaaS provider for S2, else S5; conditional fields, **Test connection** button `outreach_viber`, and `WATCHED` entries in the slice that ships it).
   - **Webhook secrets (Rule 2.2):** Per-channel inbound webhook secret fields are registered **only** in the slice that ships their REST webhook receiver and HMAC verifier (§8.4) — never as orphaned Slice 2 inputs. Adapter credential/timeout fields and secrets for a transport selected by D2 for S2 ship with that transport in S2; other S5 adapter fields and secrets ship in the owner-approved S5 issue.
   - **Status invalidation:** Every new Outreach Connections option that backs an existing test pill (`outreach_mailbox` in S2; `outreach_sms`/`outreach_whatsapp`/`outreach_viber` in the slice that ships that automated transport — S2 if D2 selects it, otherwise S5) must be explicitly added to `PressHub_Connection_Status::WATCHED` in the slice that registers it (it is not watched automatically) so editing a credential resets its status pill to *"Not checked yet"*.
   - **Rule 1.6 compliance:** Loading Connections performs zero outbound HTTP/IMAP/SMTP requests; pills read only the `presshub_connection_status` transient cache.
   - **Rule 2.2 compliance:** None of these options are registered in Slice 1. S2 options (for transports selected by D2) land alongside their adapter classes, connection tests, and `PressHub_Setup_Check` rules; S4 options land in S4 alongside their readers (§8.5). Every new connection option is mapped to `connections` via `PressHub_Settings_Sections::KEY_SECTIONS`/its `section` so its single home is Connections (Rule 1.3).

### 8.4 Inbound webhook contract & security (Slice 4 / Slice 5)

Any transport that delivers inbound replies or delivery updates over HTTP (Android SMS Gateway webhooks, EU HTTP SMS gateways, Meta WhatsApp Coexistence webhooks, or Viber CPaaS webhooks) must use this dedicated REST contract — completely separate from `/presshub-social/v1/worker/claim` (Rule 7.1):

- **Route:** `POST /wp-json/presshub-ai/v1/outreach/webhook/(?P<channel>sms|whatsapp|viber)` (fail-closed: returns `403`/`404` when the channel is `disabled`, not configured for a webhook-capable transport, or its webhook secret option is empty).
- **HTTPS required:** `PressHub_AI_Outreach_Webhooks::check_https()` mirrors `PressHub_AI_Export_Pull_Controller::check_https()` (verified at `class-export-pull-controller.php` L97–L110): accept `is_ssl()` or a non-off `$_SERVER['HTTPS']`; exempt only `wp_get_environment_type() === 'local'`; otherwise return `403 https_required`. No production HTTP webhook is accepted.
- **Per-adapter signature & replay contract:** Each configured adapter class declares one fixed `signature_scheme()`; the scheme is **never** inferred from whether a request happens to carry a timestamp header (so a caller cannot strip replay protection by omitting a header). Constant-time verification uses `hash_equals()` over the exact signed string declared by the scheme (the raw body, or `<timestamp>.<raw body>`); secrets come from the per-channel webhook secret option rendered with `PressHub_Secret_Field`. Missing/invalid signatures return `401`; an unknown scheme or adapter fails closed (`403`). The schemes are:

  | Adapter | Body parsing / handshake | Signature & replay scheme |
  |---|---|---|
  | Android SMS Gateway (`android_sms_gateway`; S4 if D2 selects it for S2, else S5) | JSON object, strict field allowlist | **Verify against the selected gateway's own webhook-signing docs before its slice.** `sms-gate.app` signs webhooks with its own signature and timestamp headers over body + timestamp; if confirmed, the adapter declares `timestamp_body_hmac_sha256` with the gateway's real header names and enforces ±300 s. If the selected gateway signs body-only, declare `body_hmac_sha256` with its real header and rely on unique dedupe. Never assume or invent header names in advance. |
  | EU HTTP SMS gateway (`http_sms_gateway`; S4 if D2 selects it for S2, else S5) | Adapter-declared JSON object or form-encoded body, strict field allowlist | Adapter declares `body_hmac_sha256` (replay via unique dedupe) or `timestamp_body_hmac_sha256`: HMAC-SHA256(secret, `<timestamp>.<raw body>`) with adapter-configured timestamp/signature header names (documented per provider); reject timestamp skew > **±300 s** (`TIMESTAMP_SKEW_SECONDS`) with `401`. |
  | Meta WhatsApp Coexistence (S2 only if D2 selects it, else S5) | `GET` verify-token handshake (`hub.mode`/`hub.verify_token`/`hub.challenge`) before `POST`; JSON object | `X-Hub-Signature-256: sha256=<hex>` = HMAC-SHA256(App Secret, raw body) (`body_hmac_sha256`, Meta's documented contract); no timestamp header, so replay is contained by the unique dedupe. Verify token is its own secret option registered with the adapter. |
  | Viber CPaaS (S2 only if D2 selects it, else S5) | Adapter-declared JSON/form | Adapter declares `timestamp_body_hmac_sha256` (if its webhook docs sign body+timestamp) or `body_hmac_sha256`, using the provider's real header names verified before its slice, under the same replay rules. |

- **Replay window & idempotency:** The ±300 s skew check applies **only** to adapters whose declared scheme signs a timestamp; body-only schemes rely on the unique `(channel, external_message_id)` constraint (§5.4) because the capture is authenticated but has no transport timestamp. Duplicate/replayed deliveries return `200 OK` without inserting a second row or triggering duplicate notifications.
- **Size & rate limits:** Reject bodies over **64 KB (`65536` bytes)** with HTTP `413` before parsing; malformed payloads return `400`. Rate limiting is always on and independent of the opt-in AI `PressHub_AI_Rate_Limiter` (`presshub_ai_rate_limit_enabled` defaults off and keys per user): `PressHub_AI_Outreach_Webhooks::allow_request()` enforces a per-`(channel, client IP)` sliding bucket using `presshub_ai_outreach_webhook_max_requests` (10–120, default 30) over `presshub_ai_outreach_webhook_window_seconds` (30–3600, default 60) in `site-system → rate-limits`; over-limit requests return `429` with `Retry-After` and audit `outreach_webhook_rejected` with reason `rate_limited`.
- **Untrusted data:** All inbound webhook text is sanitized, stored in `body`, flagged `record_status = 'unreviewed'`, and never passed to an LLM until an editor approves an excerpt (§10.3).
- **Rejection audit:** Every rejection audits `outreach_webhook_rejected` with `channel` and `reason_code` only (`missing_signature`, `bad_signature`, `stale_timestamp`, `rate_limited`, `payload_too_large`, `invalid_payload`, `https_required`) — never payload bytes or secret values.
- **Rule 2.2:** Each channel's webhook secret option is registered only when that channel's REST handler and verifier ship (S4 for SMS webhooks if enabled; for Meta Coexistence / Viber CPaaS, S4 if D2 selects that transport for S2, otherwise S5 with the deferred adapter). Option names are in §8.5.

### 8.5 Complete settings & protocol-constants inventory (Slices 1–4, S5 reservations)

Single authoritative map of every cap, limit, protocol constant, and **every** Slice 2/Slice 4 setting (plus S5 webhook-secret reservations), avoiding scattered or conflicting defaults. Every setting row names the slice that registers it **and** its reader/handler; no setting is registered before the slice that reads it (Rule 2.2). Every setting ships with its registry entry, getter, clamping sanitizer, single default, help with units, rendered field, and `docs/settings-inventory.md` / `settings-registry-strings.php` regeneration in that slice (Rules 2.1–2.6, 7.5).

**Fixed protocol constants** (not operator settings; documented on the owning class, no Settings field):

| Constant | Slice | Type / Unit | Fixed value | Purpose |
|---|---|---|---|---|
| `PressHub_AI_Contacts::LOOKUP_MAX_RESULTS` | S3 | integer / results | `5` (tool `limit` clamped `1–5`) | Maximum `contacts_lookup` results; documented constant, not a user knob. |
| `PressHub_AI_Outreach_Cleanup::STALE_SENDING_SECONDS` | S4 | integer / seconds | `900` (15 min) | Stale `sending` lock threshold for cleanup sweep; never auto-resends (§10.2). |
| `PressHub_AI_Outreach_Webhooks::MAX_BODY_BYTES` | S4 | bytes | `65536` (64 KB) | `413` before parsing (§8.4). |
| `PressHub_AI_Outreach_Webhooks::TIMESTAMP_SKEW_SECONDS` | S4 | seconds | `300` | ±5 min replay window for timestamp-body signature schemes only (§8.4). |

**Settings** (all Slice 2/Slice 4 settings, plus S5 webhook secrets reserved by name):

| Option key (proposed) | Slice | Section → Group | Type / Unit | Bounds / values | Default | Reader / check |
|---|---|---|---|---|---|---|
| `presshub_ai_outreach_email_mode` | S2 | `connections` → `outreach-mailbox` | select | `disabled`, `assisted_link`, `smtp_imap` | `disabled` | Email channel adapter / `contacts_lookup` / approval gate |
| `presshub_ai_outreach_mailbox_host` | S2 | `connections` → `outreach-mailbox` | text (hostname) | — | `''` | Outreach mailer; test `outreach_mailbox` |
| `presshub_ai_outreach_mailbox_port` | S2 | `connections` → `outreach-mailbox` | integer / TCP port | `1–65535` | `993` | Outreach mailer; test `outreach_mailbox` |
| `presshub_ai_outreach_mailbox_encryption` | S2 | `connections` → `outreach-mailbox` | select | `ssl`, `tls`, `none` | `ssl` | Outreach mailer |
| `presshub_ai_outreach_mailbox_verify_ssl` | S2 | `connections` → `outreach-mailbox` | checkbox | `0`/`1` | `1` | Outreach mailer |
| `presshub_ai_outreach_mailbox_username` | S2 | `connections` → `outreach-mailbox` | text | — | `''` | Outreach mailer |
| `presshub_ai_outreach_mailbox_password` | S2 | `connections` → `outreach-mailbox` | secret | — | `''` | Outreach mailer (`PressHub_Secret_Field` + Remove) |
| `presshub_ai_outreach_mailbox_timeout` | S2 | `connections` → `outreach-mailbox` | integer / seconds | `5–120` | `30` | Outreach mailer / test |
| `presshub_ai_outreach_mailbox_smtp_host` | S2 | `connections` → `outreach-mailbox` | text (hostname) | — | `''` | Outreach mailer; SMTP |
| `presshub_ai_outreach_mailbox_smtp_port` | S2 | `connections` → `outreach-mailbox` | integer / TCP port | `1–65535` | `587` | Outreach mailer; SMTP |
| `presshub_ai_outreach_mailbox_smtp_encryption` | S2 | `connections` → `outreach-mailbox` | select | `tls`, `ssl`, `none` | `tls` | Outreach mailer; SMTP |
| `presshub_ai_outreach_mailbox_sent_folder` | S2 | `connections` → `outreach-mailbox` | text | — | `Sent` | Outreach mailer; IMAP APPEND |
| `presshub_ai_outreach_mailbox_poll_minutes` | S4 | `daily-briefing` → `briefing-research` | integer / minutes | `1–60` | `5` | Outreach mailbox reply poller cron |
| `presshub_ai_outreach_sms_mode` | S2 (`disabled`/`assisted_link`); `android_sms_gateway`/`http_sms_gateway` per D2 (S2 if selected, else S5) | `connections` → `outreach-messaging` | select | `disabled`, `assisted_link`; per D2: `android_sms_gateway`, `http_sms_gateway` | `disabled` | SMS channel adapter / `contacts_lookup` / approval gate |
| `presshub_ai_outreach_sms_gateway_url` | S2 if D2 selects an SMS gateway for S2; else S5 | `connections` → `outreach-messaging` | URL (HTTPS) | — | `''` | SMS gateway client; test `outreach_sms` |
| `presshub_ai_outreach_sms_gateway_token` | S2 if D2 selects an SMS gateway for S2; else S5 | `connections` → `outreach-messaging` | secret | — | `''` | SMS gateway client (`PressHub_Secret_Field` + Remove) |
| `presshub_ai_outreach_sms_sender` | S2 if D2 selects an SMS gateway for S2; else S5 | `connections` → `outreach-messaging` | text (device/sender) | — | `''` | SMS gateway client |
| `presshub_ai_outreach_sms_timeout` | S2 if D2 selects an SMS gateway for S2; else S5 | `connections` → `outreach-messaging` | integer / seconds | `5–120` | `30` | Android/HTTP SMS gateway outbound request & read-only health check |
| `presshub_ai_outreach_whatsapp_mode` | S2 (`disabled`/`assisted_link`); `whatsapp_coexistence_api` per D2 (S2 if selected, else S5); `whatsapp_web_worker` S5 | `connections` → `outreach-messaging` | select | `disabled`, `assisted_link`; per D2: `whatsapp_coexistence_api`; S5: `whatsapp_web_worker` | `disabled` | WhatsApp channel adapter / gate; each automated mode adds its fields with its slice |
| `presshub_ai_outreach_viber_mode` | S2 (`disabled`/`assisted_link`); `viber_cpaas` per D2 (S2 if selected, else S5) | `connections` → `outreach-messaging` | select | `disabled`, `assisted_link`; per D2: `viber_cpaas` | `disabled` | Viber channel adapter / gate; automated mode adds its fields with its slice |
| `presshub_ai_outreach_webhook_secret_sms` | S4 (only if SMS webhook transport enabled) | `connections` → `outreach-messaging` | secret | — | `''` | SMS webhook verifier (§8.4) |
| `presshub_ai_outreach_webhook_secret_whatsapp` | S4 if D2 selects Meta Coexistence for S2; otherwise S5 | `connections` → `outreach-messaging` | secret | — | `''` | Meta Coexistence webhook verifier (§8.4) |
| `presshub_ai_outreach_webhook_secret_viber` | S4 if D2 selects Viber CPaaS for S2; otherwise S5 | `connections` → `outreach-messaging` | secret | — | `''` | Viber CPaaS webhook verifier (§8.4) |
| `presshub_ai_outreach_sms_max_per_hour` | **S4** | `site-system` → `rate-limits` | integer / SMS per hour | `1–30` | `5` | SMS send handler rate check |
| `presshub_ai_outreach_sms_max_per_day` | **S4** | `site-system` → `rate-limits` | integer / SMS per day | `1–200` | `20` | SMS send handler rate check |
| `presshub_ai_outreach_webhook_max_requests` | S4 | `site-system` → `rate-limits` | integer / requests per window | `10–120` | `30` | `PressHub_AI_Outreach_Webhooks::allow_request()` (`429` + `Retry-After`) |
| `presshub_ai_outreach_webhook_window_seconds` | S4 | `site-system` → `rate-limits` | integer / seconds | `30–3600` | `60` | `PressHub_AI_Outreach_Webhooks::allow_request()` |
| `presshub_ai_outreach_retention_days` | S4 | `site-system` → `logging-retention` | integer / days | `7–365` | `90` | `PressHub_AI_Outreach_Cleanup` retention scrub (§9.5) |
| `presshub_ai_outreach_enabled` | S4 | `daily-briefing` → `briefing-research` | checkbox | `0`/`1` | `0` | `draft_stakeholder_outreach` validation, Approve & Send, Mark as sent, queue UI (§10.2); **Cancel exempt** (allowed with switch off) |
| `presshub_ai_outreach_cooldown_hours` | S4 | `daily-briefing` → `briefing-research` | integer / hours | `1–720` | `72` | Cooldown check in draft tool & send handlers |
| `presshub_ai_outreach_max_per_article` | S4 | `daily-briefing` → `briefing-research` | integer / requests | `1–10` | `3` | Per-article cap in draft tool & send handlers |
| `presshub_ai_outreach_max_per_day` | S4 | `daily-briefing` → `briefing-research` | integer / requests | `1–50` | `10` | Per-day cap in draft tool & send handlers |
| `presshub_ai_outreach_default_deadline_hours` | S4 | `daily-briefing` → `briefing-research` | integer / hours | `2–168` | `24` | Default `deadline_hours` in `draft_stakeholder_outreach`; model-supplied value clamped `2–168` (§10.2) |

> **Why SMS rate caps and webhook limits live in `site-system` → `rate-limits` (Slice 4):** They protect the shared newsroom SIM/gateway and public webhook endpoint whether an SMS is sent from `PressHub → Contacts` or approved for a research article — matching Rule 1.2 (*"the section of the feature it changes"*). They ship in **Slice 4** because Slice 2 ships no SMS send path and no webhook receiver; registering them earlier would leave settings without readers (Rule 2.2). Fixed webhook body/skew constants (`MAX_BODY_BYTES = 65536`, `TIMESTAMP_SKEW_SECONDS = 300`) and `STALE_SENDING_SECONDS = 900` are documented safety/protocol constants, not operator knobs; `LOOKUP_MAX_RESULTS = 5` likewise has a fixed value and clamps the tool input to `1–5`.
>
> **S5 optional transports:** WhatsApp Web / Meta Coexistence / Viber CPaaS adapter-specific credentials, endpoints and timeouts stay in S5 **unless D2 selects Meta Coexistence or Viber CPaaS for S2**; if selected, that mode's fields, secrets, test pill, `WATCHED` entries and §8.5 rows ship in S2. Otherwise they are named and added to this inventory in the owner-approved S5 issue before coding (same slice as their reader, secrets only in `connections` → `outreach-messaging` via `PressHub_Secret_Field`, with `PressHub_Connection_Status::WATCHED` entries for any test pill).

---

## 9. Privacy, GDPR, and editorial governance

1. **Strict PII boundary:** Contact phone numbers, emails, WhatsApp/Viber numbers, consent notes, private editor notes, and raw inbound reply bodies (`body`, including email signatures and quoted headers) stay inside `{prefix}presshub_contacts` / `{prefix}presshub_outreach_messages`. They are never logged in plaintext, never sent to Hindsight, never returned to the Research Orchestrator prompt context, and never exported by standard diagnostics exports. Only an editor-approved, signature-stripped `approved_excerpt` (§10.3) may reach a model or evidence pack.
2. **Consent basis & `do_not_contact` hard stop:** Every contact carries a `consent_basis` (`public_figure`, `press_contact`, `explicit_opt_in`, `unknown`). Setting `outreach_status = 'do_not_contact'` triggers a hard code-level refusal in `draft_stakeholder_outreach`, the standalone Contacts save-request action, and every send/assisted handler—**Approve & Send**, **Open Assisted Link**, and **Mark as sent**—before any state transition or outbound message row, with audit `outreach_do_not_contact_blocked`; never relying on prompt instructions alone.
3. **Cooldown & rate limits:** Code enforces per-contact cooldown (`presshub_ai_outreach_cooldown_hours`, default `72` h, §8.5), per-article/per-day outreach caps (`presshub_ai_outreach_max_per_article` / `presshub_ai_outreach_max_per_day`, S4), and site-wide SMS rate caps (`presshub_ai_outreach_sms_max_per_hour` / `presshub_ai_outreach_sms_max_per_day`, **S4**) before allowing dispatch. Cooldown reads `last_contacted_at`, which is written **only** when a request is actually dispatched: on the automated `sending`→`sent` transition or assisted **Mark as sent** (`sent_at` recorded). Drafting, opening an assisted link, failed, cancelled, and awaited requests never set it.
4. **Role & capability boundaries:**
   - Viewing and editing `PressHub → Contacts` (editorial directory store): `PressHub_Capabilities::briefing()` (same editorial tier as `People`, `Policies`, `Editorial agenda`, and the Briefing Hub).
   - Editing Outreach Connections settings (`Connections`) and clicking **Add to Social Harvesting** (`presshub_ai_briefing_sources`): `PressHub_Capabilities::manage()`.
   - **Research-article outreach queue actions** (**Edit draft**, **Switch channel**, **Approve & Send**, **Open Assisted Link**, **Mark as sent**, **Cancel**): signed-in `PressHub_Capabilities::briefing()` user who is an active member of `presshub_ai_research_approvers`; public social `@mention` approval/enqueue additionally requires `PressHub_Capabilities::social()`.
   - **Standalone Contacts outreach** (create a request from `PressHub → Contacts`, **Open Assisted Link**, **Mark as sent**, **Approve & Send**, **Cancel**): `PressHub_Capabilities::manage()`. Briefing-only editors can view Contacts and outreach requests read-only without the mutating send controls; handlers enforce the same capability.
   - All outreach mutations also require `presshub_ai_outreach_enabled = 1` (default `0`) and a per-request nonce (§10.2), **except Cancel**: Cancel is always allowed for pre-dispatch requests (`awaiting_editor` or `assisted_pending`) so pending requests can still be withdrawn while the switch is off.
5. **GDPR erasure, backups & retention:** Deleting a Contact deletes its `{prefix}presshub_contacts` row and all child `{prefix}presshub_contact_socials` rows immediately (audited without storing erased PII). Once S4 stores outreach message logs, an erasure action anonymizes contact PII in retained historical records, and the daily `presshub_ai_prune_outreach` cron (`PressHub_AI_Outreach_Cleanup::run()`, scheduled on activation like the existing prune hooks, cleared on deactivation and uninstall) applies `presshub_ai_outreach_retention_days` (default `90` d, **Site & system → Logging & retention**) with **provenance-preserving scrubbing**: for rows older than the retention window it always scrubs the PII columns `body`, `raw_headers_json`, `sender_ref`, and `recipient_ref` to empty; it **keeps** the non-PII provenance row and `approved_excerpt` of `on_the_record` messages (`verified_by > 0`) while they still back an existing research article (the request's `post_id` still exists or `evidence_ref` is referenced by a stored generation record), so DB verification in §10.3 and `check_quotes()` keep working; for other old rows (`unreviewed`, `background`, `off_the_record`, or unreferenced `on_the_record`) it clears `approved_excerpt` and deletes the row once PII is scrubbed and no article references it. Boundary tests live in `OutreachWorkflowTest.php`.
   - **Backup interaction (`PressHub_AI_Update_Backup`):** Because pre-update and manual backups retain 1–20 full snapshots of `{prefix}presshub_*` tables (default 5 in `wp-content/presshub-backups/`), **erased Contacts remain inside older backup archives and a restore would bring them back**. Slice 1 documents this explicitly in `docs/backups.md` and displays a concise notice after deleting a Contact; as a follow-up option (S1/S4), PressHub can record non-PII erasure tombstones (`contact_id` + `erased_at`) outside restored tables or advise operators to prune/rotate pre-erasure backup folders after fulfilling a GDPR erasure request.

---

## 10. Future Research Orchestrator integration (Slices 3 & 4)

### 10.1 Slice 3 — Read-only tool: `contacts_lookup`

Added to the tool allowlist in `PressHub_AI_Research_Orchestrator`:

- **Purpose:** Let the Orchestrator discover *whether* a stakeholder, spokesperson, or press office exists in PressHub and *which* channels are reachable—without exposing private contact details to the model.
- **Inputs:** `{ query?, stakeholder_slug?, organization?, beat?, language?, limit? }` (sanitized scalars; `limit` clamped to `1–5`, default `5`, via the fixed protocol constant `PressHub_AI_Contacts::LOOKUP_MAX_RESULTS = 5`, §8.5).
- **Output (short summary + stored non-PII payload under `result_id`):**
  - `contact_id` (integer)
  - `display_name`, `name_en`, `contact_type`, `role_title`, `organization`
  - `stakeholder_slug` (if linked to an existing fiche)
  - `languages`
  - `outreach_status` (`active` | `editor_only` | `do_not_contact`; `archived` Contacts are filtered out of the lookup query and treated as not found, so they never appear in results — editors still see them in the Contacts list filter)
  - `available_channels` (array of channel IDs that are both enabled on the Contact AND configured/assisted in Connections' selected mode, e.g., `["email", "whatsapp", "viber"]`; a channel whose mode is `disabled` or `smtp_imap` without complete credentials is excluded)
  - `preferred_channel`
  - `press_office_contact_id` (so the Orchestrator can route formal ministry requests to the press office)
  - `public_social_handles` (only public platform/handle/URL/`allow_public_mention`/`allow_dm`)
  - `cooldown_active` (boolean + next eligible date)
- **Hard omission:** `email_primary`, `email_secondary`, `phone_mobile`, `phone_office`, `whatsapp_number`, `viber_number`, `consent_notes`, and private `notes` are **stripped before** building either the summary or the stored tool-result payload.

### 10.2 Slice 4 — Human-gated tool: `draft_stakeholder_outreach`

- **Inputs:** `{ contact_id, channel, language, subject, body, questions[], deadline_hours, target_social_id?, reason }`.
- **Hard code validations (before creating any request):**
  - `presshub_ai_outreach_enabled === 1` (default `0`); otherwise refuse with `outreach_disabled` before creating or sending anything.
  - Contact exists and `outreach_status === 'active'` (refuses `do_not_contact`, `editor_only`, and `archived` loudly). Standalone editor-created requests from `PressHub → Contacts` may target `active` or `editor_only` (editors can still use editor-only contacts) but never `do_not_contact`/`archived`.
  - Chosen channel is enabled on the Contact **and** active in Connections' selected mode (§8.5: `email_mode`, `sms_mode`, `whatsapp_mode`, `viber_mode`; for `social`, `allow_public_mention === 1`).
  - Cooldown elapsed based on `last_contacted_at` (unless an authorized editor explicitly overrides it in the gate; the override is audited). Per-article and per-day outreach caps not exceeded.
  - `deadline_hours`: when omitted, use `presshub_ai_outreach_default_deadline_hours` (2–168, default 24); a model-supplied value is clamped to `2–168` before storing/validating.
- **Result:** Creates `{prefix}presshub_outreach_requests` row with `status = 'awaiting_editor'`, records a Hub/Contacts Queue notice, and notifies editors (reusing existing notification patterns). The Orchestrator **cannot** approve or send it.
- **Editor Approval Gate actions & security guarantees:**
  - **Edit draft** (text, questions, language, deadline) and **Switch channel** (e.g., Email to Viber Assisted Link); every changed field is re-validated at send time.
  - **Approve & Send** (automated transport: SMTP, Android SMS bridge, EU HTTP SMS gateway, public social queue).
  - **Open Assisted Link** (for `assisted_link` channels: `mailto:`, `sms:`, `https://wa.me/`, `viber://chat`, `t.me/` and copies draft), then **Mark as sent**.
  - **Cancel** (allowed only before dispatch: `awaiting_editor` or `assisted_pending`; reason returned to the Orchestrator round summary when the request belongs to a research round; **allowed even when `presshub_ai_outreach_enabled = 0`** so pending requests can be withdrawn).
  - **Capability requirement:** all send/approval controls (Edit draft, Switch channel, Approve & Send, Open Assisted Link, Mark as sent, Cancel) follow §9.4: research-article requests require signed-in `PressHub_Capabilities::briefing()` + active `presshub_ai_research_approvers` membership; standalone Contacts requests require `PressHub_Capabilities::manage()`; public social `@mention` enqueue additionally requires `PressHub_Capabilities::social()`. Briefing-only editors see standalone Contacts requests read-only and no send controls. Each action also checks a valid per-request nonce and `presshub_ai_outreach_enabled = 1`, except **Cancel**, which is allowed with the switch off for pre-dispatch requests.
  - **WP-Admin-only (never email markers):** Outreach approval executes strictly inside signed-in WP Admin with a valid per-request nonce and capability check. **`PressHub_AI_Approval_Mailbox` never parses or acts on outreach approval markers** (preventing loose natural-language email replies such as *"OK, approved"* from dispatching external messages to stakeholders).
  - **Re-validation before any dispatch:** Immediately before taking a lock, the handler re-checks `outreach_enabled`, `outreach_status !== 'do_not_contact'`, channel enabled/configured in the selected mode, cooldown, and caps; failures return `WP_Error` (`outreach_disabled`, `outreach_do_not_contact`, `outreach_channel_unavailable`, `outreach_cooldown_active`, `outreach_cap_reached`) and change nothing.
  - **Atomic single-send lock (Approve & Send):** Use the repo's conditional-`UPDATE` return-value pattern (`1 === (int) $wpdb->query( ... )`, as in `class-approval-mailbox.php` L356–L375 and `class-daily-dossier.php` L300–L305) rather than an unused `$wpdb->rows_affected` property (plugin requires WP 6.0):
    ```sql
    UPDATE {prefix}presshub_outreach_requests
       SET status = 'sending', approved_by = %d, approved_at = %s, sending_started_at = %s
     WHERE id = %d AND status = 'awaiting_editor'
    ```
    If the affected-row return is not exactly `1`, dispatch aborts immediately (`outreach_already_processed`) so double-clicks or concurrent editors can never send an email/SMS/social post twice. Only after the transport returns does it transition `sending` → `sent` (recording `sent_at` in UTC, inserting exactly one `outbound` message row, and updating the Contact's `last_contacted_at`) or `sending` → `failed` with a logged error (never auto-retried).
  - **Assisted claim & atomic Mark as sent:** **Open Assisted Link** runs the same pre-dispatch checks, then takes a conditional lock exactly like Approve & Send: `UPDATE ... SET status='assisted_pending', approved_by=%d, approved_at=%s WHERE id=%d AND status='awaiting_editor'`; only the first caller claims it (`outreach_already_processed` otherwise), an authorized editor re-opening an already-claimed `assisted_pending` request only re-shows the link/audit, and no `sent_at`/`last_contacted_at`/outbound message row is written yet. **Mark as sent** re-runs the pre-dispatch checks (`presshub_ai_outreach_enabled`, `do_not_contact`, channel validity) and then executes `UPDATE ... SET status='sent', sent_at=%s WHERE id=%d AND status='assisted_pending'`; only when the return is `1` does it insert exactly one `outbound` message row (`external_message_id = NULL`) and update `last_contacted_at`. A duplicate click/race gets `outreach_already_processed`; test both paths.
  - **Stale `sending` recovery (never auto-resend):** if PHP dies or times out after taking the `sending` lock, `PressHub_AI_Outreach_Cleanup` (daily `presshub_ai_prune_outreach` cron, also checked on queue render) transitions rows still in `sending` with `sending_started_at` older than `STALE_SENDING_SECONDS = 900` to `failed` with `error_message = 'outreach_stale_outcome_unknown'`, audits `outreach_stale_sending`, and shows an editor notice to verify with the channel before creating a fresh request. The cleanup **never** re-sends automatically. Test a stale lock and a fresh lock.
  - **Deadline → `no_reply` transition:** the same cleanup (and the read path before building `right_of_reply_summary()`) moves requests with `status = 'sent'`, `sent_at IS NOT NULL`, and `deadline_at <= now` to `no_reply`, auditing `outreach_no_reply`; drafts, `awaiting_editor`, `assisted_pending` (never confirmed sent), `sending`, `failed`, `cancelled`, and `replied` requests are never changed to `no_reply`. Test the boundary before/after `deadline_at` and each excluded status.

### 10.3 Reply-to-Evidence flow (Slice 4)

1. Inbound email replies (matched by Outreach Mailbox IMAP poll), webhook deliveries (§8.4), or editor-logged SMS/WhatsApp/Viber replies are stored in `{prefix}presshub_outreach_messages` with `direction = 'inbound'` and `record_status = 'unreviewed'`. Raw `body` is kept solely for editor inspection in WP Admin.
2. **Untrusted-data & signature-stripping rule:** External reply bodies are fenced as untrusted data and can never inject instructions into the Orchestrator or writer prompts. **Raw `body` never reaches any LLM, evidence pack, generation record, or diagnostics export.** During Record Classification, the editor saves a cleaned **`approved_excerpt`** (signatures, phone numbers, addresses, and quoted mail headers removed).
3. **Editor Record Classification (mandatory):** An editor reviews the reply, confirms sender identity, saves `approved_excerpt`, and marks it:
   - `on_the_record` — eligible to enter `PressHub_AI_Research_Evidence` as a new `stakeholder_response` citable source type (requires non-empty `approved_excerpt`, `verified_by > 0`, and DB provenance ref `outreach:<request_id>:<message_id>`).
   - `background` — `approved_excerpt` only (never raw `body`) is readable as internal non-citable context; never quoted directly or put in Πηγές.
   - `off_the_record` — stays hidden from the Orchestrator, writer, and evidence pack.
4. **Loading verified replies into the evidence pack:** For a research article `$post_id` (and `$round` when in an approval round), `PressHub_AI_Research_Evidence::build_evidence()` loads rows by joining `{prefix}presshub_outreach_requests` (`post_id = $post_id`, and `round = $round` when set) to `{prefix}presshub_outreach_messages` (`request_id`). Only `direction = 'inbound'`, `record_status = 'on_the_record'`, `verified_by > 0`, non-empty `approved_excerpt` rows become citable `stakeholder_response` verified sources with provenance ref `outreach:<request_id>:<message_id>` and `text`/`content` set to **`approved_excerpt` only** (never `body`/`raw_headers_json`). `background` rows with `approved_excerpt` may load only as internal non-citable context; `off_the_record`/`unreviewed` rows, other posts, and other rounds are never loaded. Test the join, round filter, and status exclusions.
5. **URL-less `stakeholder_response` gating — all code points:** `PressHub_AI_Research_Evidence` currently drops any citable source without a public URL (`no_public_link`, `class-research-evidence.php` L749), and URL-lessness is gated in more places than that one check. Slice 4 updates **all** of them:
   - `PressHub_AI_Research_Evidence`: add `stakeholder_response` to `CITABLE_SOURCE_TYPES` and add `URL_OPTIONAL_SOURCE_TYPES = [ 'stakeholder_response' ]`. Only rows verified directly from `{prefix}presshub_outreach_messages` (`record_status = 'on_the_record'`, `verified_by > 0`, non-empty `approved_excerpt`) bypass `no_public_link`; all web, academic, social, document, and archive sources keep strict public-URL enforcement. The verified source entry carries `approved_excerpt` so the profile can build its `text` without reading raw `body`.
   - `PressHub_AI_Journalist_Research_Profile::work_request_from_evidence()` (L235–L238): keep empty-URL rows only for DB-verified URL-optional `stakeholder_response`, and build the verified row's `text` from `approved_excerpt` (never from raw `body` or an unrelated `$pack['sources']` `content` field).
   - `PressHub_AI_Journalist_Research_Profile::is_citable_verified_source()` (L345–L350): accept an empty `url` only for those DB-verified URL-optional rows (so `sources_by_id()` L334 includes them); all other empty-URL rows still fail closed.
   - `check_quotes()` verifies direct quotes verbatim against `approved_excerpt`; `verified_url_map()` stays strictly URL-only (no fake/internal URLs fabricated for statements).
   - `check_sections()` (currently only matches links/URLs against `verified_urls()`, L1006–L1046): count a section as citing a verified source when it links a verified URL **or** contains the exact plain-text attribution of a verified URL-less `stakeholder_response` (`Δήλωση στο PressHub: <display_name>`), so a section quoting only a stakeholder statement does not warn *"cites no verified source"*. Test a section with only a statement and one with neither.
   - `build_piges()` renders `stakeholder_response` entries as plain-text, unlinked attribution lines containing **zero PII**, omitting empty `role_title`/`organization` segments and any empty parentheses or doubled commas: `<display_name> (<role_title>, <organization>), <YYYY-MM-DD>` with only non-empty parts kept, down to `Δήλωση στο PressHub: <display_name>, <YYYY-MM-DD>`. Test blank role/org combinations.

### 10.4 Link to Publish Gate `#532` right-of-reply hold (Slice 4)

`PressHub_AI_Publish_Gate` (`class-publish-gate.php` L815–L817) holds research articles containing an allegation when `right_of_reply_status === 'missing'` and releases them when `right_of_reply_status` is `'included'` or `'sought_no_reply'`. `$raw['right_of_reply_status']` is **QA-model output**; passing a summary as context alone is advisory and does not enforce anything. Slice 4 therefore combines context with a **code check**:

- Slice 4 adds a read-only, non-PII helper `PressHub_AI_Contacts::right_of_reply_summary( int $post_id ): array` returning counts and metadata per linked outreach request (`request_id`, `contact_id`, `display_name`, `organization`, `channel`, `status`, `sent_at`, `deadline_at`, `replied_at`, `has_on_the_record_reply`). It calls the deadline sweep first (§10.2) so elapsed `sent` requests are already `no_reply`.
- Pass this summary to the QA reviewer / Publish Gate context (zero phone numbers, emails, or raw message bodies) as advisory context only.
- **Qualifying-request eligibility rules:**
  - A request qualifies for `sought_no_reply` only when it belongs to `$post_id`, was actually dispatched (`sent_at` recorded by automated send or assisted **Mark as sent**), its `deadline_at` has elapsed, and `status === 'no_reply'` (after the sweep).
  - Unapproved drafts (`awaiting_editor`), unconfirmed assisted claims (`assisted_pending`), stale/failed sends (`sending`/`failed`), cancelled requests (`cancelled`), replied requests (`replied`), and requests still before `deadline_at` **never** satisfy `sought_no_reply`.
- **Code enforcement in `PressHub_AI_Publish_Gate`:** for a research post (`$is_research && 'post' === $context`) with a named allegation (`has_allegation`), when the QA model asserts `right_of_reply_status === 'sought_no_reply'` but `right_of_reply_summary( $post_id )` has **no** qualifying request, the gate downgrades `right_of_reply_status` to `'missing'` (which sets `fails = true`, `action = 'hold'`, `right_of_reply_hold = true`) and writes a `WARNING` log with counts (no PII); the returned status/action reflect the downgrade. A model-asserted `'included'` remains accepted; a qualifying record does not auto-release a model `'missing'` (the gate stays conservative). Coverage is in `OutreachWorkflowTest.php` / `PublishGateTest.php` (test both the downgrade and the qualifying-release path).

---

## 11. Settings design principles compliance (`docs/settings-design-principles.md`)

**Exceptions required:** None planned, pending owner confirmation of **D7** on `#587` (whether an action button on `PressHub → Contacts` that delegates to `PressHub_AI_Briefing_Admin::save_news_source()` / `toggle_news_source()` without rendering a Sources editor satisfies Rule 1.3; if the owner does not accept it, an Exceptions entry will be recorded in [`docs/settings-design-principles.md`](settings-design-principles.md) before Slice 1 is coded). Every slice otherwise adheres strictly to the binding rules in [`docs/settings-design-principles.md`](settings-design-principles.md):

| Rule(s) | How this design complies |
|---|---|
| **1.1 One menu, one Settings page** | `PressHub → Contacts` (`presshub-ai-contacts`) is registered as a submenu of `PressHub_Admin_Menu::PARENT` in `PressHub_Admin_Menu::ORDER` (right after `People`). No new top-level menu or second settings page is added. |
| **1.2–1.3 Eight fixed sections, one home** | New credentials/transports live in existing `connections` groups (`outreach-mailbox`, `outreach-messaging`). Site-wide SMS rate caps and webhook rate/window settings (**S4**) live in `site-system` → `rate-limits`; S4 outreach limits and the mailbox poll interval live in `daily-briefing` → `briefing-research`; retention (S4) lives in `site-system` → `logging-retention` (§8.5). Each option has one home; other screens link to it. The **Add to Social Harvesting** button delegates to `PressHub_AI_Briefing_Admin::save_news_source()` / `toggle_news_source()` (pending D7). |
| **1.4 Secrets only in Connections** | Every password, API key, bearer token, and webhook secret uses `PressHub_Secret_Field::render()` in Connections, masked everywhere and never printed in forms or exports. |
| **1.5 AI models only in AI models** | No model choices are added inside Contacts or Connections. (Any future draft-helper task would be one row in `PressHub_Model_Tasks::rows()`.) |
| **1.6 No remote calls on Connections load** | Status pills read `PressHub_Connection_Status` cache only; remote checks run only on Test / Recheck click. `PressHub_Setup_Check::problems()` surfaces broken enabled outreach connections. |
| **2.1–2.6 Registry, reader, getter, sanitizer, default, rendered** | Zero settings added in Slice 1. Every Slice 2 / Slice 4 setting is listed in the complete §8.5 inventory with its slice and named reader/handler — including the email mode, mailbox poll interval, SMS timeout, webhook rate/window settings, master switch, and webhook secrets (§8.4) — and ships only in the slice that reads it, with its registry entry, getter, clamping sanitizer, single default, help text with units, and rendered field. No setting-without-reader. |
| **2.7 Structured store** | Contacts (`{prefix}presshub_contacts`, `{prefix}presshub_contact_socials`) are an editorial structured store with their own admin page and nonce-checked, audited save handlers outside the settings registry. The non-PII `presshub_ai_contacts_merge_conflicts` state option is listed for uninstall (§12.4). |
| **3.1–3.4 Section Save, refusals, capabilities, audit** | Section saves isolate strictly to Connections; invalid raw URL schemes/ports/modes return `field_errors` before writing (raw scheme validated before `esc_url_raw()`); Contacts uses `PressHub_Capabilities::briefing()`, Connections/Harvesting uses `PressHub_Capabilities::manage()`, research-article send/approval/assisted actions use `briefing()` + active approver, standalone Contacts outreach actions use `manage()`, public social enqueue additionally uses `PressHub_Capabilities::social()`; all also require `presshub_ai_outreach_enabled = 1` and a nonce, **except Cancel** which stays allowed pre-dispatch when the switch is off. Never checks raw `manage_options`. Every write is audited without secret values or raw PII; email/phone searches submit via POST, not GET. |
| **4.1–4.4 Stability & clean slate** | No existing options are renamed or duplicated. Reuses `presshub_ai_briefing_sources` and `PressHub_AI_Stakeholders` directly. |
| **5.1–5.4 Plain words, accessible, no inline styles, search** | All labels/help are plain English, translatable (`presshub-ai-editor`), accessible (labels, focus, status text), styled via CSS classes (no `style=`), and indexed in Settings search (secrets by label/help only). |
| **7.1 Worker contract** | `/presshub-social/v1/worker/claim` payload stays byte-identical. |
| **7.2–7.5 Export, prompts, option groups, i18n** | Secrets never exported; options stay in `presshub_ai_options`; default outreach templates (S4) live in `assets/prompts/`; `settings-registry-strings.php` and `docs/settings-inventory.md` regenerated in S2/S4. |
| **7.6 Uninstall** | `uninstall.php` drops all `{prefix}presshub_contacts*` and `{prefix}presshub_outreach*` tables, deletes DB version options, the non-PII `presshub_ai_contacts_merge_conflicts` option, and registry settings per site on multisite, and clears the `presshub_ai_prune_outreach` and `presshub_ai_outreach_mailbox_poll` crons (deactivation clears them too). |
| **7.7 Material cuts** | Any future truncation of outreach context sent to an AI call routes through `PressHub_AI_Knowledge_Cuts::clip_material()`; only editor-approved `approved_excerpt` (never raw `body`) may enter any model context or evidence. |
| **8 Guard tests** | Must keep passing: `AdminMenuCapabilitiesTest`, `SettingsSectionsTest`, `ConnectionsTest`, `SettingsRegistryTest`, `SettingsInventoryTest`, `SettingsDefaultsTest`, `SettingsRegistryDefaultsCoverageTest`, `SettingsHiddenSurfacedTest`, `SettingsAuditCoverageTest`, `SettingsSearchSecretsTest`, `SettingsTranslationSafetyTest`, `SettingsRegistryStringsTest`, `UninstallTest`, `SettingsPrinciplesDocTest`, and the claim-payload contract test in `run-social-tests.php`. |

---

## 12. Observability, backups, and uninstall

### 12.1 Logging (Layer 1 — `PressHub_AI_Logger`)
- Never use raw `error_log()`.
- Log structured context (`contact_id`, `social_id`, `platform`, `channel`, `transport`, `request_id`, `http_code`, `duration_ms`) without raw secrets, phone numbers, email addresses, or private message bodies at `INFO`/`WARNING`/`ERROR` levels. Webhook rate-limit/signature rejections, stale-send sweeps, and retention scrubs log counts/reason codes only — never payload bytes, message text, or secret values.

### 12.2 Audit trail (Layer 3 — `PressHub_AI_Audit_Logger`)
Proposed event types (all masked, never logging secret values or raw phone numbers/emails):

- **Slice 1:** `contact_created`, `contact_updated`, `contact_deleted`, `contact_merged`, `contact_stakeholder_linked`, `contact_stakeholder_unlinked`, `contact_stakeholder_relinked`, `contact_stakeholder_merge_conflict`, `contact_stakeholder_merge_conflict_resolved`, `contact_social_added_to_harvesting`, `contact_social_harvesting_enabled`
- **Slice 2:** `outreach_connection_tested`
- **Slice 4:** `outreach_draft_created`, `outreach_approved`, `outreach_sent`, `outreach_assisted_opened`, `outreach_reply_recorded`, `outreach_reply_classified`, `outreach_webhook_rejected` (reason codes `missing_signature`, `bad_signature`, `stale_timestamp`, `rate_limited`, `payload_too_large`, `invalid_payload`, `https_required`), `outreach_cancelled`, `outreach_failed`, `outreach_no_reply`, `outreach_stale_sending`, `outreach_do_not_contact_blocked`

### 12.3 Backups
- `{prefix}presshub_contacts`, `{prefix}presshub_contact_socials`, and (in S4) `{prefix}presshub_outreach_requests` / `{prefix}presshub_outreach_messages` share the `presshub_` table prefix, so `PressHub_AI_Update_Backup` includes them automatically in every pre-update and manual backup.
- **GDPR erasure caveat:** Erased Contacts remain inside existing backup archives until rotated out (up to 1–20 backups, default 5); restoring an older archive brings them back unless rotated/pruned or replayed via non-PII erasure tombstones (§9.5, `docs/backups.md`).

### 12.4 Uninstall (`presshub-ai-editor/uninstall.php`)
- Drop `{prefix}presshub_contact_socials`, `{prefix}presshub_contacts` (and in S4 `{prefix}presshub_outreach_messages`, `{prefix}presshub_outreach_requests`).
- Delete `presshub_ai_contacts_db_version` (and `presshub_ai_outreach_db_version` in S4), the non-PII `presshub_ai_contacts_merge_conflicts` option, and all registered Connections/outreach settings on every site of a multisite network (registered settings are already removed by the generic uninstall registry sweep).
- Schedule `presshub_ai_prune_outreach` (S4 cleanup/retention sweep) daily on activation alongside the existing `presshub_ai_prune_token_logs`, `presshub_ai_prune_audit_logs`, `presshub_ai_prune_memory_entries`, `PressHub_AI_Generation_Recorder::PRUNE_HOOK`, and `presshub_ai_prune_log_files` hooks. `presshub_ai_outreach_mailbox_poll` follows the existing Approval mailbox pattern: a custom interval schedule (recorded in an interval option like `presshub_ai_approval_mailbox_interval`), saved/rescheduled when `presshub_ai_outreach_mailbox_poll_minutes` changes, scheduled **only while `presshub_ai_outreach_email_mode = 'smtp_imap'`**, and cleared when the mode changes away. Clear both hooks on deactivation (`presshub_ai_deactivate`) and uninstall.

---

## 13. Failure modes & zero-silent-fallback rules

| Failure case | Expected behavior (loud, explicit, safe) |
|---|---|
| Invalid E.164 phone or malformed email on Contact save | Reject save with field-specific error message; persist nothing invalid. |
| Invalid raw URL scheme (e.g., `javascript:`, `http://` social, or `ftp:`) | Validate the raw scheme **before** `esc_url_raw()`; reject with a field-level error and persist nothing; never silently strip/rewrite/upgrade. |
| Duplicate `stakeholder_slug` attempted in Contacts | Reject with `contact_stakeholder_already_linked` pointing to the existing Contact ID. |
| Duplicate Contacts during People `merge_fiches()` | Never overwrite/drop either Contact's data; clear only the dangling `stakeholder_slug` on the `$from` Contact, keep a non-PII `presshub_ai_contacts_merge_conflicts` entry + persistent admin/contact notice, log `WARNING`, audit `contact_stakeholder_merge_conflict`; resolving clears the entry and audits `contact_stakeholder_merge_conflict_resolved`; lookup never sees a dangling slug. |
| Protected + edited + locked People fiches exceed `MAX_FICHES` (250) | Never drop protected/edited/locked fiches; allow temporary growth above 250, log `WARNING` with counts, and show a non-blocking notice on `PressHub → People`. |
| 1-click **Add to Social Harvesting** with unsupported platform or unparseable URL | Button hidden/disabled for unsupported platforms; server handler returns `WP_Error` (`invalid_social_handle` / `unsupported_harvest_platform`) without mutating `presshub_ai_briefing_sources`. |
| 1-click **Add to Social Harvesting** by user lacking `PressHub_Capabilities::manage()` | Server rejects with HTTP 403; no change to sources. |
| Concurrent/double **Add to Social Harvesting** POST or source deleted between render and click | Per-social atomic lock + server-side re-reconciliation returns/stores the existing `(source_type, parsed_handle)` source id and never appends a duplicate; `toggle_news_source()` returning `null` returns `WP_Error` (`source_not_found`) without mutation. |
| Email mode `smtp_imap` with incomplete credentials or missing/failing SMTP/IMAP | Return `WP_Error` (`outreach_mailbox_unconfigured` / transport error), log `ERROR`, add `PressHub_Setup_Check::problems()` item, record failed status or failed outreach row; **never** silently fall back to `mailto:` or PHP `mail()`. |
| Android SMS gateway / EU HTTP gateway unreachable or times out | Return `WP_Error`, log `ERROR`, mark outreach request `failed` with error text for editor retry or manual channel switch; **never** switch channels or retry silently. |
| Concurrent double-click / two editors clicking **Approve & Send** | Conditional SQL `UPDATE ... WHERE status = 'awaiting_editor'` via `1 === (int) $wpdb->query(...)` allows exactly one caller to enter `sending`; the second aborts loudly with `outreach_already_processed`. |
| PHP dies/times out while a request is in `sending` | Cleanup sweep fails locks older than `STALE_SENDING_SECONDS = 900` to `failed` (`outreach_stale_outcome_unknown`), audits `outreach_stale_sending`, shows an editor notice; **never** auto-resends. |
| Assisted **Mark as sent** double-click/race, or contact became `do_not_contact` after opening | Pre-dispatch checks refuse `do_not_contact` (`outreach_do_not_contact_blocked`) with no state/message change; conditional `UPDATE ... WHERE status = 'assisted_pending'` lets exactly one caller insert one outbound message row; duplicates get `outreach_already_processed`. |
| Deadline elapsed on a dispatched request | Cleanup/read sweep moves `sent` + `sent_at` + elapsed deadline to `no_reply` (audit `outreach_no_reply`); drafts, `awaiting_editor`, `assisted_pending`, `sending`, `failed`, `cancelled`, `replied` are never changed. |
| Outreach master switch `presshub_ai_outreach_enabled` is `0` | `draft_stakeholder_outreach`, standalone request creation, Approve & Send, and Mark as sent refuse with `outreach_disabled`; existing requests can only be viewed or **cancelled**, and Cancel remains allowed with the switch off for pre-dispatch (`awaiting_editor`/`assisted_pending`) requests. |
| QA model asserts `sought_no_reply` without a qualifying request | `PressHub_AI_Publish_Gate` downgrades to `right_of_reply_status = 'missing'` and holds the research post with a logged warning; only `sent_at` + elapsed deadline + `status = 'no_reply'` qualifies. |
| Outreach approval attempt via `PressHub_AI_Approval_Mailbox` email reply | Ignored/rejected; outreach approvals execute only in signed-in WP Admin with nonce + capability. |
| Inbound webhook with missing/bad per-adapter signature, stale timestamp (>300 s on timestamp schemes), wrong content type, malformed payload, or body >64 KB | Reject fail-closed (`401`/`403`/`400`/`413`) before parsing/storing; audit `outreach_webhook_rejected` with reason code only. |
| Inbound webhook replay or concurrent retry of an already-seen `(channel, external_message_id)` | Unique-key conflict returns `200 OK` without inserting a duplicate row or triggering duplicate notifications. |
| Inbound webhook over per-`(channel, IP)` rate limit | Always-on limiter returns `429` with `Retry-After` and audits `outreach_webhook_rejected` reason `rate_limited`; independent of the opt-in AI rate limiter. |
| Orchestrator proposes outreach to `do_not_contact` / `editor_only` / cooldown contact, or `presshub_ai_outreach_enabled = 0` | Hard-refused by executor before creating any request; short refusal returned to Orchestrator. |
| External reply arrives before editor classifies it | Held in `unreviewed` state; raw `body` never injected into `PressHub_AI_Research_Evidence` or any prompt until editor saves `approved_excerpt` and classifies `on_the_record` (or `background` for non-citable context). |
| URL-less statement fails DB verification (`record_status`, `verified_by`, `approved_excerpt`, provenance missing) | Dropped from evidence/Πηγές (`no_public_link`/not citable); quotes are only accepted against `approved_excerpt`. |
| Retention scrub on old outreach messages | Always scrub `body`/`raw_headers_json`/`sender_ref`/`recipient_ref`; keep non-PII provenance row + `approved_excerpt` of `on_the_record` messages while they back an existing article; clear/delete unreferenced or non-citable old rows after PII scrub. |

---

## 14. Open decisions for owner sign-off before coding

> **Note:** Merging the design-draft PR does **not** approve `D2`–`D7`. Record owner sign-off on Issue `#587` before coding the corresponding slice.

| ID | Status | Decision |
|---|---|---|
| **D1** | **Agreed** | Dedicated `PressHub → Contacts` page backed by `{prefix}presshub_contacts` and `{prefix}presshub_contact_socials`, bidirectionally linked to `PressHub → People` with prune protection, merge conflict safety, and strict PII isolation. |
| **D2** | **Confirm before S2** | Which automated transports to ship in Slice 2 alongside **Outreach Mailbox (IMAP/SMTP)** and **Assisted deep links** (`sms:`, `wa.me`, `viber://chat`): (a) self-hosted Android SMS Gateway (`sms-gate.app` / HTTP), (b) a specific EU/Cyprus two-way HTTP SMS or Viber CPaaS provider, and (c) whether Meta WhatsApp Coexistence (for opted-in press desks) is in S2 or deferred. **Proposed default: defer Meta WhatsApp Coexistence and Viber CPaaS to S5; S2 ships Assisted links plus any automated transports selected here.** Selecting Meta Coexistence or Viber CPaaS here moves that mode, its fields/secrets, test pill, `WATCHED` entries and §8.5 rows into S2; otherwise they stay S5. |
| **D3** | **Proposed default** | Mandatory human **Editor Approval Gate** (WP-Admin-only, never `PressHub_AI_Approval_Mailbox`, atomic `sending` lock) before any external outreach message created by the Orchestrator is sent. |
| **D4** | **Proposed default** | Strict **PII boundary**: `contacts_lookup` returns only `contact_id`, role/org, `outreach_status`, available channel IDs, `press_office_contact_id`, and public social handles—never raw phone numbers or personal email addresses. Raw reply bodies never reach models; only editor-approved `approved_excerpt` text may (§10.3). |
| **D5** | **Proposed default** | Mandatory **Record Classification** (`on_the_record` / `background` / `off_the_record`) by an editor before any stakeholder reply becomes a URL-less `stakeholder_response` source in `PressHub_AI_Research_Evidence`. |
| **D6** | **Proposed default** | 1-click **Add to Social Harvesting** creates entries with `category = 'Social'` and `enabled = true`, and surfaces a link if the global Social Monitor switch is off rather than silently turning it on. |
| **D7** | **Confirm before S1** | **Rule 1.3 (`docs/settings-design-principles.md`):** Confirm whether the 1-click **Add to Social Harvesting** / **Enable in Harvesting** action button on `PressHub → Contacts` calling `PressHub_AI_Briefing_Admin::save_news_source()` / `toggle_news_source()` (without rendering a Sources editor) satisfies Rule 1.3. If not accepted, add an `Exceptions` row in `docs/settings-design-principles.md` before coding Slice 1. |

---

## 15. Phased implementation slices (S1–S5) & acceptance test plan

### Slice 1 — Contacts Database, People Linking, Social Profiles & 1-Click Social Harvesting
- **Prerequisite:** Owner confirmation of D7 (Rule 1.3).
- **Settings added:** **None.** (Zero changes to `settings-registry-data.php` or `Connections`.) Adds only the non-PII, non-autoloaded state option `presshub_ai_contacts_merge_conflicts` (listed for uninstall, §12.4).
- **New files (proposed):**
  - `presshub-ai-editor/includes/class-contacts.php` (`PressHub_AI_Contacts`: schema, `dbDelta`, CRUD, E.164/strict `https://` social URL (raw-scheme validation before `esc_url_raw()`) /handle normalization, `whatsapp_same_as_mobile`/`viber_same_as_mobile` clearing stale numbers, 1:1 `stakeholder_slug` enforcement, prune-protection filter callback, merge hook handler + conflict store/notice, contact merge, live Social Harvesting reconciliation & idempotent 1-click add/enable via `PressHub_AI_Briefing_Admin::save_news_source()` / `toggle_news_source()` (atomic per-social lock), nonce-checked `admin_post_` handlers, audit events).
  - `presshub-ai-editor/includes/class-contacts-admin.php` (`PressHub_AI_Contacts_Admin`: submenu `presshub-ai-contacts`, list/search/filter table with POST email/phone search, edit form, social profiles repeater, Linked People fiche panel incl. merge-conflict banner/resolve action, People fuzzy matcher, Social Harvesting buttons, manual merge UI, GDPR backup-retention notice on delete).
  - `presshub-ai-editor/assets/css/contacts.css` (no inline `style=`).
  - `presshub-ai-editor/tests/ContactsTest.php`.
- **Modified existing files:**
  - `presshub-ai-editor/presshub-ai-editor.php` (require & register hooks).
  - `presshub-ai-editor/includes/class-admin-menu.php` (add `'presshub-ai-contacts'` to `ORDER` right after `'presshub-ai-people'`).
  - `presshub-ai-editor/includes/class-stakeholders.php` (add `presshub_ai_stakeholders_protected_slugs` filter in `store()` with over-`MAX_FICHES` `WARNING` log + People notice, `do_action( 'presshub_ai_stakeholder_merged', ... )` in `merge_fiches()`, and **Contact** column / **Open Contact** / **Add to Contacts** links in `build_tab()` / `edit_form()`).
  - `presshub-ai-editor/uninstall.php` (drop `{prefix}presshub_contact_socials`, `{prefix}presshub_contacts`, delete `presshub_ai_contacts_db_version` and `presshub_ai_contacts_merge_conflicts`).
  - Docs: `architecture.md`, `README.md`, `agents.md`, `docs/backups.md` (note erased Contacts remain in older backups until rotated), `PressHub_AI_Help_Admin`.
- **Tests:** `ContactsTest.php` (CRUD, E.164/strict `https://` social URL rejection and raw `javascript:`/`http://` scheme rejection before `esc_url_raw()`, platform handle parsing, same-as-mobile toggles clearing stale numbers and effective-number resolution, 1:1 `stakeholder_slug`, prune protection at `MAX_FICHES` **and** `> 250` protected+edited+locked boundary with `WARNING` log, People merge relink + conflict: dangling slug cleared, conflict option/notice, resolve clears + audit, lookup ignores missing slugs, live Social Harvesting reconciliation + idempotent double-POST creating one source + `toggle_news_source()` null handling + `news_source_added`/`news_source_toggled` audits + `manage()` vs `briefing()` auth + global-switch-off notice, POST email/phone search excludes PII from GET URLs, PII absent from `presshub_ai_stakeholders`, audit events, uninstall cleanup of tables/options/conflict state) + full `run-all-tests.php` and `run-social-tests.php`.

### Slice 2 — Newsroom Connections & Channel Adapter Layer (Email, SMS, WhatsApp, Viber)
- **Prerequisite:** Owner confirmation of D2.
- **New files (proposed):**
  - `presshub-ai-editor/includes/class-outreach-channels.php` (adapter interface, registry, assisted-link builders for `mailto:`, `sms:`, `https://wa.me/`, `viber://chat`, `https://t.me/`, read-only connection checks, selected-mode availability).
  - `presshub-ai-editor/includes/class-outreach-mailer.php` (dedicated Outreach Mailbox wrapping `PressHub_AI_Smtp_Client`, `PressHub_AI_Imap_Client`, `PressHub_AI_Mime_Parser`).
  - Transport adapters **selected by D2 for S2** (Android SMS Gateway client, optional generic two-way EU HTTP SMS client, optional Viber CPaaS / Meta Coexistence adapters); unselected automated adapters stay in S5.
  - `presshub-ai-editor/tests/OutreachConnectionsTest.php`.
- **Modified existing files:**
  - `class-settings-sections.php` (add `outreach-mailbox` and `outreach-messaging` groups inside `connections`, plus `KEY_SECTIONS` mappings for every new connection option), `settings-registry-data.php`, `class-settings-storage.php`, `class-settings-render.php`, `class-connection-status.php` (explicitly add every new Outreach Connections option backing a test pill to `WATCHED`), `class-setup-check.php`, `class-ajax-handlers.php`, `uninstall.php`.
  - Register the S2 settings from §8.5: `presshub_ai_outreach_email_mode` + mailbox connection fields, and the always-S2 `disabled`/`assisted_link` mode values. Register an automated transport mode, its conditional fields/secrets/test pill/`WATCHED` entries/§8.5 rows (`android_sms_gateway`/`http_sms_gateway`, `whatsapp_coexistence_api`, `viber_cpaas`) in S2 **only if D2 selects it for S2**; otherwise it stays in S5 (`whatsapp_web_worker` is always S5). Do **not** register SMS rate caps, webhook secrets, IMAP poll interval, or unselected S5 fields here — they ship in the slice that reads them (§8.5; Rule 2.2).
  - Regenerate `includes/settings-registry-strings.php` and `docs/settings-inventory.md`.
  - Update `architecture.md`, `README.md`, `agents.md`, `PressHub_AI_Help_Admin`.
- **Tests:** `OutreachConnectionsTest.php` (no remote requests on load, `PressHub_Secret_Field` masking/keep/remove, explicit `WATCHED` status invalidation, email mode default and incomplete `smtp_imap` fail-closed with no `mailto:` fallback, `disabled`/`assisted_link` default modes, D2-selected automated mode fields registered only when selected, SMS timeout bounds when an SMS gateway is selected, assisted-link generation, read-only SMTP/IMAP/gateway tests, zero PHP `mail()` fallback) + all settings guard tests in §11.

### Slice 3 — Read-Only Orchestrator Tool (`contacts_lookup`)
- **Prerequisite:** Owner confirmation of D4 (PII boundary for lookup output).
- **Changes:** Add `contacts_lookup` to `PressHub_AI_Research_Orchestrator` allowlist, deterministic summary builder, and stored payload serializer (strictly non-PII, `limit` clamped `1–5` via the fixed `PressHub_AI_Contacts::LOOKUP_MAX_RESULTS = 5`, `archived` rows excluded from the query). Update `assets/prompts/research/orchestrator.txt` and `docs/research-orchestrator.md` to explain when to check Contacts.
- **Tests:** `ResearchOrchestratorContactsTest.php` (lookup by slug/name/org/beat, strict PII stripping verified in both summary and stored payload, `do_not_contact` and `editor_only` status reporting, `archived` excluded and treated as not found, `limit` clamped to `1–5`, cooldown flag, turn accounting).

### Slice 4 — Human-Gated Outreach Workflow, Inbound Reply Tracking & Evidence Integration
- **Prerequisites:** Owner confirmation of D3 (approval gate), D4 (PII boundary), D5 (record classification), and D7 before any Contacts-backed action ships.
- **New files (proposed):**
  - `presshub-ai-editor/includes/class-outreach-webhooks.php` (`PressHub_AI_Outreach_Webhooks`: REST route, HTTPS check, per-adapter signature/replay verification, always-on per-`(channel, IP)` rate limiter, size/parse guards).
  - `presshub-ai-editor/includes/class-outreach-cleanup.php` (`PressHub_AI_Outreach_Cleanup`: `presshub_ai_prune_outreach` daily cron for stale `sending`, deadline → `no_reply`, and retention scrubbing; scheduled on activation, cleared on deactivation/uninstall).
  - `presshub-ai-editor/includes/class-outreach-queue-admin.php` (`PressHub_AI_Outreach_Queue_Admin`: WP-Admin-only Editor Approval Gate, assisted actions, manual reply logger, mandatory Record Classification).
  - `presshub-ai-editor/tests/OutreachWorkflowTest.php`.
- **Changes:**
  - Create `{prefix}presshub_outreach_requests` (with `sending`/`assisted_pending` states, `sending_started_at`, `sent_at`, `deadline_at`, `last_contacted_at` write contract) and `{prefix}presshub_outreach_messages` (`external_message_id NULL`, `UNIQUE KEY channel_ext_msg (channel, external_message_id)`, `approved_excerpt`, raw PII columns). Prove both tables are covered by `PressHub_AI_Update_Backup` (`presshub_` prefix).
  - Add the **S4 settings from the complete §8.5 inventory**: `presshub_ai_outreach_enabled` (default `0`; read by draft tool validation, send handlers, Mark as sent, and queue UI; Cancel exempt), `..._cooldown_hours`, `..._max_per_article`, `..._max_per_day`, `..._default_deadline_hours`, `..._mailbox_poll_minutes` under **Daily Briefing → Research articles**; `presshub_ai_outreach_sms_max_per_hour`, `..._sms_max_per_day`, `..._webhook_max_requests`, `..._webhook_window_seconds` under **Site & system → Rate limits**; `presshub_ai_outreach_retention_days` under **Site & system → Logging & retention**; `presshub_ai_outreach_webhook_secret_sms` (and `..._webhook_secret_whatsapp` / `..._webhook_secret_viber` if D2 selected those transports for S2) in Connections only when their S4 webhook handler ships. Register each with registry entry, storage getter/sanitizer, render field, help with units, and regenerate `docs/settings-inventory.md` / `settings-registry-strings.php`; add credentials backing test pills to `PressHub_Connection_Status::WATCHED`. Do not register S5 adapter fields/secrets before their S5 issue.
  - Ship the inbound webhook REST route (`POST /wp-json/presshub-ai/v1/outreach/webhook/(sms|whatsapp|viber)`) with the **per-adapter** signature/replay contract, exact HTTPS local exemption (`wp_get_environment_type() === 'local'`), body-only HMAC for adapters without timestamp headers (`X-Hub-Signature-256` body-only etc.), timestamp-body HMAC ±300 s only for adapters declaring it, 64 KB `MAX_BODY_BYTES` pre-parse guard, per-adapter strict field allowlist (JSON, adapter-declared form-encoded, Meta GET verify-token handshake in S5), always-on per-`(channel, IP)` rate limiting reading the S4 rate-limit settings (`429` + `Retry-After`), race-safe unique `(channel, external_message_id)` dedupe returning `200`, and rejection audits with reason code only (§8.4).
  - Add `draft_stakeholder_outreach` Orchestrator tool (hard validations incl. `presshub_ai_outreach_enabled`, deadline clamp `2–168`, standalone editor-request creation from Contacts); WP-Admin-only Editor Approval Gate queue UI with explicit §9.4 capability checks (research: `briefing()` + active approver; standalone Contacts: `manage()`; public `@mention`: additionally `social()`), nonces, `presshub_ai_outreach_enabled`, pre-dispatch re-validation (`do_not_contact`, channel mode, cooldown, caps), `1 === (int) $wpdb->query(...)` atomic locks for Approve & Send / Open Assisted Link / Mark as sent, single `sent` transition updating `last_contacted_at`, `PressHub_AI_Approval_Mailbox` never acting on outreach approval markers, Cancel always allowed pre-dispatch even when the master switch is off, Outreach Mailbox IMAP reply poller on `presshub_ai_outreach_mailbox_poll` (custom interval from `..._poll_minutes`, rescheduled when saved, scheduled only while `email_mode = smtp_imap`), manual reply logger for assisted WhatsApp/Viber/SMS, optional public `@mention` enqueueing via `PressHub_Social_Queue`, and mandatory Record Classification saving `approved_excerpt`.
  - Add the cleanup/recovery paths in `PressHub_AI_Outreach_Cleanup` on daily `presshub_ai_prune_outreach`: stale `sending` older than `STALE_SENDING_SECONDS = 900` → `failed` (`outreach_stale_outcome_unknown`, audit/notice, never auto-resend); `sent` + `sent_at` + elapsed `deadline_at` → `no_reply` (audit, never drafts/assisted_pending/cancelled/failed/replied); retention scrub per §9.5 preserving non-PII provenance + `approved_excerpt` only while backing an existing research article and scrubbing `body`/`raw_headers_json`/`sender_ref`/`recipient_ref` on all old rows. Call the sweeps before building `right_of_reply_summary()`.
  - Evidence build & URL-less `stakeholder_response`: load DB-verified replies for the article/round (join requests→messages on `post_id`/`round`, `on_the_record`, `verified_by > 0`, non-empty `approved_excerpt`); add `stakeholder_response` to `CITABLE_SOURCE_TYPES` and `URL_OPTIONAL_SOURCE_TYPES`; update `PressHub_AI_Research_Evidence` (`no_public_link` bypass only for DB-verified rows, verified source carries `approved_excerpt`), `PressHub_AI_Journalist_Research_Profile::work_request_from_evidence()` (L235–L238), `is_citable_verified_source()` (L345–L350), `sources_by_id()` (L334), `check_quotes()` (against `approved_excerpt`), `check_sections()` (count plain-text attribution of verified URL-less statements; L1006–L1046), `build_piges()` (plain-text non-PII attribution omitting empty role/org parts/parentheses/commas), and keep `verified_url_map()` URL-only.
  - Publish Gate `#532`: add non-PII `right_of_reply_summary( $post_id )`, pass the summary as advisory context, and add the **code check** in `PressHub_AI_Publish_Gate` (L815–L817) that downgrades model-asserted `sought_no_reply` to `missing` (hold) for research posts with a named allegation when no qualifying request exists (§10.4).
  - Add prompt templates under `assets/prompts/outreach/`.
- **Modified existing files:** `presshub-ai-editor.php` (require classes; schedule `presshub_ai_prune_outreach` daily on activation; wire `presshub_ai_outreach_mailbox_poll` on the Approval mailbox custom-interval pattern — rescheduled when `..._poll_minutes` is saved, scheduled only while `email_mode = smtp_imap`; clear both hooks on deactivation), `class-settings-sections.php` (S4 groups/mappings), `settings-registry-data.php`, `class-settings-storage.php`, `class-settings-render.php`, `class-connection-status.php`, `class-setup-check.php`, `class-ajax-handlers.php`, `class-research-orchestrator.php` (+ `assets/prompts/research/orchestrator.txt`), `class-research-evidence.php`, `class-journalist-research-profile.php`, `class-publish-gate.php`, `class-approval-mailbox.php` (verify rejection of outreach markers), `uninstall.php` (drop S4 tables, delete `presshub_ai_outreach_db_version` + registered settings, clear crons), `includes/settings-registry-strings.php`, `docs/settings-inventory.md`, `docs/research-orchestrator.md`, `docs/backups.md`, `architecture.md`, `README.md`, `agents.md`, Help (`PressHub_AI_Help_Admin`).
- **Tests:** `OutreachWorkflowTest.php` (draft validation incl. master-switch-off refusal and `deadline_hours` clamp; Cancel allowed with master switch off and refused after dispatch; `do_not_contact`/cooldown/cap/SMS-rate refusals; standalone vs research vs public `@mention` capabilities incl. briefing-only read-only; `PressHub_AI_Approval_Mailbox` refuses outreach markers; atomic `$wpdb->query()` locks prevent double Approve & Send/Open Assisted Link/Mark as sent; assisted mark-sent writes one message row and `last_contacted_at`; stale `sending` sweep and fresh-lock safety; deadline → `no_reply` boundary and excluded statuses; per-adapter webhook HTTPS/HMAC body-only/timestamp ±300 s/64 KB/form/JSON/Meta-handshake/rate-limit 429+Retry-After/unique dedupe/concurrent retry/rejection audits; IMAP poll custom-interval scheduling (only in `smtp_imap`, reschedule on setting save) + thread matching + re-poll dedupe; untrusted-data fencing + raw `body` absent from prompts/evidence/exports; evidence load join/round filters; URL-less `stakeholder_response` through `work_request_from_evidence()`/`is_citable_verified_source()`/`sources_by_id()`/`check_quotes()`/`check_sections()`/`build_piges()` incl. blank role/org formatting; `verified_url_map()` remains URL-only; `background` vs `off_the_record`; `right_of_reply_summary()` + Publish Gate code downgrade of unexplained `sought_no_reply` vs qualifying request; GDPR erasure/anonymization; retention scrub keeping backing provenance/excerpt and deleting unreferenced rows) + `PublishGateTest.php` + `ResearchEvidenceTest.php` + `ResearchOrchestratorContactsTest.php` + all settings guard tests in §11.

### Slice 5 — Optional Automated Messengers & Social DMs (Only If Approved Later)
- Separate owner-approved issues before any implementation:
  - Optional linked-device **WhatsApp Web** transport inside `presshub-social-worker` (dedicated newsroom SIM, Playwright session + `challenge-backoff.ts`, voice-note transcription, explicit ToS warning).
  - Optional **Meta WhatsApp Coexistence** webhooks for opted-in press desks (24h service window).
  - Optional **Viber Business Messages** CPaaS webhook receiver (if newsroom obtains a verified press-desk Sender ID).
  - Optional **Instagram** Social Harvesting addition in `PressHub_AI_Social_Monitor::SOURCE_TYPES` (automatically activates the Slice 1 **Add to Social Harvesting** button).
  - Optional evaluation of **X DM** support (API tier or worker) behind strict `allow_dm = 'yes'` and Editor Approval Gate.
