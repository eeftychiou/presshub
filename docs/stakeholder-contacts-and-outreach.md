# Stakeholder Contacts & Multi-Channel Outreach — Architecture and Phased Design Specification

**Status:** draft design specification for owner review (docs-only; no code, database tables, or settings shipped yet).
**Issue:** #587 | **Target branch:** `main` (audited against `origin/main` at `c1509b4` / `v2.143.54`).
**Date:** 30 December 2026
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
    last_contacted_at varchar(19) NOT NULL DEFAULT '',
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
| `whatsapp_same_as_mobile` / `viber_same_as_mobile` | When `1`, effective number resolves from `phone_mobile` so editors do not duplicate edits |
| `email_enabled` / `sms_enabled` / `whatsapp_enabled` / `viber_enabled` | Per-contact opt-in/reachability switches; a channel is offered only when enabled AND has a valid address/number |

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
  - `id`, `contact_id`, `post_id` (working research article ID, optional), `round` (approval round, optional), `requested_by` (`orchestrator` | `editor`), `editor_user_id`, `channel`, `transport`, `target_social_id` (for public `@mention`), `language`, `subject`, `body`, `questions_json`, `reason`, `status` (`draft` | `awaiting_editor` | `approved` | `sent` | `assisted_pending` | `replied` | `no_reply` | `cancelled` | `failed`), `reply_code` (for email threading), `deadline_at`, `approved_by`, `approved_at`, `sent_at`, `replied_at`, `error_message`, `created_at`, `updated_at`.
- **`{prefix}presshub_outreach_messages`** — append-only log of outbound messages and inbound replies:
  - `id`, `request_id`, `contact_id`, `direction` (`outbound` | `inbound`), `channel`, `transport`, `external_message_id`, `in_reply_to`, `sender_ref`, `recipient_ref`, `subject`, `body`, `raw_headers_json`, `record_status` (`unreviewed` | `on_the_record` | `background` | `off_the_record` | `rejected`), `verified_by`, `verified_at`, `evidence_ref`, `created_at`.

### 5.5 Normalization and validation rules

- **Phone numbers (`phone_mobile`, `phone_office`, `whatsapp_number`, `viber_number`):** Stored in strict E.164 format (`+<country><digits>`, 8–15 digits total after stripping spaces, hyphens, parentheses, and dots). Reject malformed inputs with a clear field-level validation error. Optionally allow editors to enter a local 8-digit Cyprus number only when they explicitly choose a Cyprus prefix helper in the form—never silently guess a country code for ambiguous numbers.
- **Email addresses:** Validated with `sanitize_email()` + `is_email()`. Reject malformed values loudly.
- **Websites & social URLs:** Validated with `esc_url_raw()`, requiring `https://` (or `http://` upgraded/flagged on save) and rejecting `javascript:` / non-HTTP schemes. Platform-specific host checks prevent storing an X handle in a TikTok row.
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
2. `PressHub_AI_Stakeholders::apply()`, `PressHub_AI_Memory_Bridge`, `PressHub_AI_Generation_Recorder`, and `PressHub_AI_Token_Logger` never read `{prefix}presshub_contacts` PII columns.
3. The Diagnostics Export (`PressHub_AI_Diagnostics_Export`) excludes contact PII tables by default unless an explicit future allowlisted, blocklist-filtered option is added.

### 6.3 Protecting linked People fiches from auto-pruning

`PressHub_AI_Stakeholders::store()` currently drops the least recently seen unedited/unlocked fiches when count exceeds `MAX_FICHES = 250`. Slice 1 adds a minimal filter inside `store()`:

```php
$protected = function_exists( 'apply_filters' )
    ? (array) apply_filters( 'presshub_ai_stakeholders_protected_slugs', [] )
    : [];
```

`PressHub_AI_Contacts::register_hooks()` hooks `presshub_ai_stakeholders_protected_slugs` and returns all non-empty `stakeholder_slug` values referenced in `{prefix}presshub_contacts`. Any fiche linked to a Contact becomes ineligible for automatic eviction—even if it was never manually edited or locked.

### 6.4 Handling People fiche merges safely

When an editor merges duplicate People fiches via `PressHub_AI_Stakeholders::merge_fiches( $into, $from, $user_id )`, Slice 1 fires:

```php
do_action( 'presshub_ai_stakeholder_merged', $into, $from, $user_id );
```

`PressHub_AI_Contacts::on_stakeholder_merged( $into, $from, $user_id )` handles all four cases deterministically:

1. **Neither linked:** no-op.
2. **Only `$into` linked:** no-op (existing link stays valid).
3. **Only `$from` linked:** re-link that Contact's `stakeholder_slug` from `$from` to `$into`, log `INFO`, and audit `contact_stakeholder_relinked` (`contact_id`, `from_slug`, `into_slug`, `user_id`).
4. **Both `$into` and `$from` linked (conflict):** **never** silently delete, merge, or overwrite either Contact (they may carry conflicting phone numbers, emails, or `do_not_contact` flags). Keep each Contact's existing data intact, log `WARNING` via `PressHub_AI_Logger`, audit `contact_stakeholder_merge_conflict`, and record a persistent admin notice on `PressHub → Contacts` (with a link from `PressHub → People`) prompting an editor to resolve the duplicate manually via **Merge Contacts**.

### 6.5 UI flows on both screens

- **`PressHub → People` list and edit screens:**
  - Add a **Contact** column in the People table showing compact status badges (e.g., `Active · Email, WhatsApp`, `Do not contact`, or `—`).
  - On each fiche's edit form, show either:
    - **Open Contact** (with linked summary and enabled channels), or
    - **Add to Contacts** (opens the new-contact form pre-filled with `name`, `name_en`, `role`, `party` → `organization`, and `stakeholder_slug`).
- **`PressHub → Contacts` list and edit screens:**
  - Search by name, English name, organization, email, phone, or social handle; filter by `outreach_status`, `contact_type`, `preferred_channel`, `language`, `beat/tag`, and `Linked to People` (`yes` / `no`).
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
   - **Not in sources:** primary compact button **Add to Social Harvesting**. Clicking creates a structured source entry:
     - `url`: canonical URL from `PressHub_AI_Social_Monitor::profile_url( $platform, $handle )`
     - `type`: matching `social_x` / `social_tiktok` / `social_facebook`
     - `name`: `<Contact display_name>` (plus `label` in parentheses when present)
     - `category`: `Social` (proposed default, D6)
     - `enabled`: `true`
     - `notes`: `Added from PressHub Contacts (#<contact_id>)` (no PII copied)
     - Saved through `PressHub_AI_Settings_Storage::sanitize_briefing_sources()` and `update_option( 'presshub_ai_briefing_sources', $sources )`.
     - Stores the resulting `id` in `harvest_source_id` on the social row.
   - **Present and enabled:** green pill **In Social Harvesting ✓** with a link to **Daily Briefing → Sources & harvesting**.
   - **Present but disabled:** warning pill **In Sources (paused)** with a 1-click **Enable in Harvesting** button that flips `enabled => true` on the existing entry without duplicating it.
4. **Permissions & nonce (Rule 3.3).** Because `presshub_ai_briefing_sources` is a registered setting, the action strictly requires `PressHub_Capabilities::manage()` (in addition to a per-row nonce). Editors who can view Contacts under `PressHub_Capabilities::briefing()` but lack `manage()` see the current status badge without the mutating button.
5. **Global monitor switch notice.** If `PressHub_AI_Settings_Storage::get_social_monitor_enabled()` is currently `false`, adding an account still succeeds and displays a clear inline notice linking to **Settings → Social listening → Account monitoring**. PressHub **never** silently flips the global Social Monitor switch on.
6. **Audit & logging.** Audits `contact_social_added_to_harvesting` (or `contact_social_harvesting_enabled`) with `contact_id`, `social_id`, `platform`, `handle`, `source_id`, and `user_id`—and writes an `INFO` log line.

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
| **Email** | **Dedicated Outreach Mailbox** (IMAP + SMTP, reusing `PressHub_AI_Smtp_Client` / `Imap_Client` / `Mime_Parser`) | None needed | **Automatic** (IMAP poll + RFC 5322 thread matching) | **None** | Very low (with valid SPF/DKIM/DMARC) | **S2** (Conn) / **S4** (Auto) |
| **SMS** | **Self-hosted Android Newsroom Phone Bridge** (real Cyprus SIM via `sms-gate.app` / httpSMS) + `sms:` assisted link | EU/Cyprus two-way HTTP SMS gateway (configurable generic webhook/API or Vonage/Infobip) | **Automatic** with Android bridge or two-way gateway; editor-logged with `sms:` | **None** on real SIM; avoid alphanumeric one-way senders | Low at journalistic volume (rate-capped) | **S2** (Conn) / **S4** (Auto) |
| **WhatsApp** | **Assisted Click-to-Chat** (`https://wa.me/<e164>?text=...`) from real newsroom phone/Desktop | (a) Optional linked-device WhatsApp Web via `presshub-social-worker` (S5, ToS caution); (b) Meta Cloud API **Coexistence** for opted-in press desks (24h window) | Editor-logged (baseline); automatic via worker/webhook in optional modes | **High** on Meta/Twilio API (templates + Marketing auto-reclassification); **None** on Assisted | **Zero** (Assisted); **Moderate** (Web automation) | **S2** (Assisted) / **S5** (Optional auto) |
| **Viber** | **Assisted Click-to-Chat** (`viber://chat?number=%2B<digits>`) + copy draft on real Cyprus number | Official **Viber Business Messages** via EU CPaaS (Infobip, CM.com, Sinch, Messaggio, BSG) if newsroom obtains verified press-desk Sender ID | Editor-logged (baseline); webhook with CPaaS | **High** on Business API (CPaaS contract + vetted Sender ID); **None** on Assisted | **Zero** (Assisted); **High** on fragile desktop RPA | **S2** (Assisted) / **S5** (Optional auto) |
| **Social** | **Public `@mention` post** via existing `PressHub_Social_Queue` | Telegram `t.me/` assisted link; optional X DM evaluation in S5 | Manual / existing Social Monitor | Low on public posts | Low (public, human-approved) | **S1** (Data) / **S4** (Public post) |

### 8.2 Channel details

#### Email — Dedicated Outreach Mailbox (IMAP + SMTP)
- **Why:** Email remains the formal, auditable standard for press offices, ministries, EU institutions, and right-of-reply requests (with timestamped delivery proof).
- **Architecture:** Reuses the exact pure-PHP classes built for `#549` (`PressHub_AI_Smtp_Client`, `PressHub_AI_Imap_Client`, `PressHub_AI_Mime_Parser`), with its **own** mailbox login, SMTP host/port/encryption, and `Sent` folder—strictly separate from both the Press release inbox and the Approval mailbox.
- **Threading & Sent archive:** Outbound inquiries send `Message-ID` headers (`outreach-<req_id>-<rand>@<host>`), include a compact inquiry reference tag in the subject or footer, and perform best-effort IMAP `APPEND` into the mailbox's `Sent` folder. Slice 4 polls IMAP for replies using `In-Reply-To` / `References` / reference tag and sender matching.
- **Test connection:** Validates both IMAP login (read-only) and SMTP login/quit without sending an email or moving messages; records result under `PressHub_Connection_Status` id `outreach_mailbox`.

#### SMS — Newsroom Mobile Number First
- **Primary automated option (`android_sms_gateway`):** A dedicated, always-powered Android phone holding a real Cyprus SIM card running an open-source HTTP gateway (such as `sms-gate.app` / capcom6 or httpSMS).
  - Outbound SMS comes from the newsroom's real mobile number (`+357...`), never an anonymous marketing header.
  - Recipients can reply directly; inbound replies arrive back via webhook or worker pull.
  - **Networking:** Prefer reaching the phone over a private mesh VPN (e.g., Tailscale) or having `presshub-social-worker` relay between WordPress and the local LAN phone so neither WordPress nor the phone exposes unauthenticated ports to the public internet.
  - **Rate guardrails:** Enforce a strict per-hour / per-day send cap in settings (carrier anti-spam protection) — never batch blasts.
  - **Test connection:** Performs a read-only device health/ping check (never sends a billable SMS); records under `outreach_sms`.
- **Optional cloud option (`http_sms_gateway`):** Generic configurable HTTPS REST adapter (base URL, auth token, sender/from number, optional inbound webhook secret) supporting EU/Cyprus two-way gateways (e.g., Vonage, Infobip, local carriers). UI explicitly flags that alphanumeric Sender IDs break two-way replies.
- **Baseline (`assisted_link`):** Generates `sms:+<digits>?&body=<encoded>` (with platform-safe copy button for desktop editors).

#### WhatsApp — No Promotional Templates for Journalism
- **Why not Twilio / Meta Cloud API by default:** Meta requires explicit opt-in and pre-approved templates outside the 24-hour user-initiated window, offers no journalism exemption, and since 2025/2026 automatically reclassifies utility templates containing news/editorial calls-to-action as Marketing templates. Calling press officers cold via the Cloud API risks billing spikes and permanent number bans.
- **Primary baseline in S2 (`assisted_link`):** Click-to-chat URL `https://wa.me/<e164_digits>?text=<url_encoded_draft>` opens directly in the editor's real WhatsApp Mobile or WhatsApp Desktop session, preserving authentic identity, end-to-end encryption, and zero template/ban risk. Editor clicks **Mark sent** and pastes/logs the stakeholder's reply when received.
- **Optional automated transport in S5 (`whatsapp_web_worker`):** Linked-device WhatsApp Web automation inside `presshub-social-worker` using a **dedicated newsroom SIM** (never a journalist's personal phone), reusing existing Playwright session management and `challenge-backoff.ts`. Supports reading full reply threads and optional voice-note transcription via existing Gemini audio helpers. Requires an explicit opt-in checkbox acknowledging WhatsApp ToS/account-ban risk and strict low daily volume caps.
- **Optional official API transport (`whatsapp_coexistence_api`):** Meta WhatsApp Business Cloud API **Coexistence Mode** (keeps the mobile app live alongside Cloud API) strictly for **explicitly opted-in** contacts/press desks or replies inside the 24-hour user-initiated Service Window.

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
   - IMAP host, port, encryption (`ssl`/`tls`/`none`), verify SSL, username, password (`PressHub_Secret_Field::render()` + remove checkbox), timeout.
   - SMTP host, port, encryption (`tls`/`ssl`/`none`), `Sent` folder name.
   - **Test connection** button → updates `PressHub_Connection_Status` id `outreach_mailbox`.
   - Read-only link to Daily Briefing / Research outreach controls (once S4 ships).
2. **`outreach-messaging` — SMS, WhatsApp & Viber**
   - **SMS:** mode selector (`disabled` | `assisted_link` | `android_sms_gateway` | `http_sms_gateway`), conditional fields (gateway base URL, API token/secret via `PressHub_Secret_Field`, sender/device ID, webhook secret), **Test connection** button (`outreach_sms`).
   - **WhatsApp:** mode selector (`disabled` | `assisted_link` | `whatsapp_coexistence_api` [optional S2/S5] | `whatsapp_web_worker` [S5]), conditional fields, **Test connection** button (`outreach_whatsapp`).
   - **Viber:** mode selector (`disabled` | `assisted_link` | `viber_cpaas` [optional]), conditional fields, **Test connection** button (`outreach_viber`).
   - Note that `PressHub_Connection_Status::WATCHED` watches every new option so editing a credential resets its status pill to *"Not checked yet"*.
   - **Rule 1.6 compliance:** Loading Connections performs zero outbound HTTP/IMAP/SMTP requests; pills read only the `presshub_connection_status` transient cache.
   - **Rule 2.2 compliance:** None of these options are registered in Slice 1. They land in Slice 2 alongside their adapter classes, connection tests, and `PressHub_Setup_Check` rules.

---

## 9. Privacy, GDPR, and editorial governance

1. **Strict PII boundary:** Contact phone numbers, emails, WhatsApp/Viber numbers, consent notes, and private editor notes stay inside `{prefix}presshub_contacts` (and `{prefix}presshub_outreach_messages` in S4). They are never logged in plaintext, never sent to Hindsight, and never returned to the Research Orchestrator prompt context.
2. **Consent basis & `do_not_contact` hard stop:** Every contact carries a `consent_basis` (`public_figure`, `press_contact`, `explicit_opt_in`, `unknown`). Setting `outreach_status = 'do_not_contact'` triggers a hard code-level refusal in both `draft_stakeholder_outreach` and the outbound send handler—never relying on prompt instructions alone.
3. **Cooldown & rate limits:** Code enforces per-contact cooldown (default e.g. 72 hours, setting added in S4), per-article outreach caps, and per-day SMS/messaging caps before allowing dispatch.
4. **Role & capability boundaries:**
   - Viewing and editing `PressHub → Contacts` (editorial directory store): `PressHub_Capabilities::briefing()` (same editorial tier as `People`, `Policies`, `Editorial agenda`, and the Briefing Hub).
   - Editing Outreach Connections settings (`Connections`) and clicking **Add to Social Harvesting** (`presshub_ai_briefing_sources`): `PressHub_Capabilities::manage()`.
   - Approving/enqueueing public social `@mention` outreach posts: `PressHub_Capabilities::social()`.
5. **GDPR erasure & retention:** Deleting a Contact deletes its `{prefix}presshub_contacts` row and all child `{prefix}presshub_contact_socials` rows immediately (audited without storing erased PII). Once S4 stores outreach message logs, an erasure action anonymizes contact PII in retained historical records, and a retention setting in **Site & system → Logging & retention** prunes old outreach message payloads on the daily cleanup cron.

---

## 10. Future Research Orchestrator integration (Slices 3 & 4)

### 10.1 Slice 3 — Read-only tool: `contacts_lookup`

Added to the tool allowlist in `PressHub_AI_Research_Orchestrator`:

- **Purpose:** Let the Orchestrator discover *whether* a stakeholder, spokesperson, or press office exists in PressHub and *which* channels are reachable—without exposing private contact details to the model.
- **Inputs:** `{ query?, stakeholder_slug?, organization?, beat?, language?, limit? }` (sanitized scalars, bounded `limit`).
- **Output (short summary + stored non-PII payload under `result_id`):**
  - `contact_id` (integer)
  - `display_name`, `name_en`, `contact_type`, `role_title`, `organization`
  - `stakeholder_slug` (if linked)
  - `languages`
  - `outreach_status` (`active` | `editor_only` | `do_not_contact`)
  - `available_channels` (array of channel IDs that are both enabled on the Contact AND configured/assisted in Connections, e.g., `["email", "whatsapp", "viber"]`)
  - `preferred_channel`
  - `press_office_contact_id` (so the Orchestrator can route formal ministry requests to the press office)
  - `public_social_handles` (only public platform/handle/URL/`allow_public_mention`/`allow_dm`)
  - `cooldown_active` (boolean + next eligible date)
- **Hard omission:** `email_primary`, `email_secondary`, `phone_mobile`, `phone_office`, `whatsapp_number`, `viber_number`, `consent_notes`, and private `notes` are **stripped before** building either the summary or the stored tool-result payload.

### 10.2 Slice 4 — Human-gated tool: `draft_stakeholder_outreach`

- **Inputs:** `{ contact_id, channel, language, subject, body, questions[], deadline_hours, target_social_id?, reason }`.
- **Hard code validations (before creating any request):**
  - Contact exists and `outreach_status === 'active'` (refuses `do_not_contact`, `editor_only`, and `archived` loudly).
  - Chosen channel is enabled on the Contact **and** active in Connections (for `social`, `allow_public_mention === 1`).
  - Cooldown elapsed (unless editor explicitly overrides manually).
  - Per-article and per-day outreach caps not exceeded.
- **Result:** Creates `{prefix}presshub_outreach_requests` row with `status = 'awaiting_editor'`, records a Hub/Contacts Queue notice, and notifies editors (reusing existing notification patterns). The Orchestrator **cannot** approve or send it.
- **Editor Approval Gate actions:**
  - **Edit draft** (text, questions, language, deadline)
  - **Switch channel** (e.g., switch from Email to Viber Assisted Link for a faster response)
  - **Approve & Send** (automated transport: SMTP, Android SMS bridge, public social queue)
  - **Open Assisted Link** (for `assisted_link` channels: opens `wa.me`, `viber://chat`, `sms:`, or `t.me` + copies draft, then **Mark as sent**)
  - **Cancel** (with reason returned to the Orchestrator round summary)

### 10.3 Reply-to-Evidence flow (Slice 4)

1. Inbound email replies (matched by Outreach Mailbox IMAP poll) or editor-logged SMS/WhatsApp/Viber replies are stored in `{prefix}presshub_outreach_messages` with `direction = 'inbound'` and `record_status = 'unreviewed'`.
2. **Untrusted-data rule:** External reply bodies are fenced as untrusted data and can never inject instructions into the Orchestrator or writer prompts.
3. **Editor Record Classification (mandatory):** An editor reviews the reply, confirms sender identity, and marks it:
   - `on_the_record` — eligible to enter `PressHub_AI_Research_Evidence` as a new `stakeholder_response` citable source type (explicitly added to `CITABLE_SOURCE_TYPES` / `is_citable_source_type()` with sender name, role, organization, channel, date, and verified request ID — never exposing the sender's private phone/email in the published Πηγές citation).
   - `background` — readable as internal non-citable context only (never quoted directly or put in Πηγές).
   - `off_the_record` — stays hidden from the Orchestrator, writer, and evidence pack.
4. Direct quotes from `on_the_record` replies still pass the existing verbatim quote verification in `PressHub_AI_Journalist_Research_Profile`.

---

## 11. Settings design principles compliance (`docs/settings-design-principles.md`)

**Exceptions required:** **None.** Every slice adheres strictly to the binding rules in [`docs/settings-design-principles.md`](settings-design-principles.md):

| Rule(s) | How this design complies |
|---|---|
| **1.1 One menu, one Settings page** | `PressHub → Contacts` (`presshub-ai-contacts`) is registered as a submenu of `PressHub_Admin_Menu::PARENT` in `PressHub_Admin_Menu::ORDER` (right after `People`). No new top-level menu or second settings page is added. |
| **1.2–1.3 Eight fixed sections, one home** | New credentials/transports live in existing `connections` groups (`outreach-mailbox`, `outreach-messaging`). Outreach limits/retention added in S4 live in `daily-briefing` (Research articles) and `site-system` (Logging & retention). Each option has one home; other screens link to it. |
| **1.4 Secrets only in Connections** | Every password, API key, bearer token, and webhook secret uses `PressHub_Secret_Field::render()` in Connections, masked everywhere and never printed in forms or exports. |
| **1.5 AI models only in AI models** | No model choices are added inside Contacts or Connections. (Any future draft-helper task would be one row in `PressHub_Model_Tasks::rows()`.) |
| **1.6 No remote calls on Connections load** | Status pills read `PressHub_Connection_Status` cache only; remote checks run only on Test / Recheck click. `PressHub_Setup_Check::problems()` surfaces broken enabled outreach connections. |
| **2.1–2.6 Registry, reader, getter, sanitizer, default, rendered** | Zero settings added in Slice 1. Every Slice 2 / Slice 4 setting ships with its registry entry, getter, clamping sanitizer, single default, help text with units, and rendered field in the same change. |
| **2.7 Structured store** | Contacts (`{prefix}presshub_contacts`, `{prefix}presshub_contact_socials`) are an editorial structured store with their own admin page and nonce-checked, audited save handlers outside the settings registry. |
| **3.1–3.4 Section Save, refusals, capabilities, audit** | Section saves isolate strictly to Connections; invalid URLs/ports/modes return `field_errors` before writing; Contacts uses `PressHub_Capabilities::briefing()`, Connections/Harvesting uses `PressHub_Capabilities::manage()`, public social uses `PressHub_Capabilities::social()`. Never checks raw `manage_options`. Every write is audited without secret values or raw PII. |
| **4.1–4.4 Stability & clean slate** | No existing options are renamed or duplicated. Reuses `presshub_ai_briefing_sources` and `PressHub_AI_Stakeholders` directly. |
| **5.1–5.4 Plain words, accessible, no inline styles, search** | All labels/help are plain English, translatable (`presshub-ai-editor`), accessible (labels, focus, status text), styled via CSS classes (no `style=`), and indexed in Settings search (secrets by label/help only). |
| **7.1 Worker contract** | `/presshub-social/v1/worker/claim` payload stays byte-identical. |
| **7.2–7.5 Export, prompts, option groups, i18n** | Secrets never exported; options stay in `presshub_ai_options`; default outreach templates (S4) live in `assets/prompts/`; `settings-registry-strings.php` and `docs/settings-inventory.md` regenerated in S2/S4. |
| **7.6 Uninstall** | `uninstall.php` drops all `{prefix}presshub_contacts*` and `{prefix}presshub_outreach*` tables and deletes DB version options + registry settings per site on multisite. |
| **7.7 Material cuts** | Any future truncation of outreach context sent to an AI call routes through `PressHub_AI_Knowledge_Cuts::clip_material()`. |
| **8 Guard tests** | Must keep passing: `AdminMenuCapabilitiesTest`, `SettingsSectionsTest`, `ConnectionsTest`, `SettingsRegistryTest`, `SettingsInventoryTest`, `SettingsDefaultsTest`, `SettingsRegistryDefaultsCoverageTest`, `SettingsHiddenSurfacedTest`, `SettingsAuditCoverageTest`, `SettingsSearchSecretsTest`, `SettingsTranslationSafetyTest`, `SettingsRegistryStringsTest`, `UninstallTest`, `SettingsPrinciplesDocTest`, and the claim-payload contract test in `run-social-tests.php`. |

---

## 12. Observability, backups, and uninstall

### 12.1 Logging (Layer 1 — `PressHub_AI_Logger`)
- Never use raw `error_log()`.
- Log structured context (`contact_id`, `social_id`, `platform`, `channel`, `transport`, `request_id`, `http_code`, `duration_ms`) without raw secrets, phone numbers, email addresses, or private message bodies at `INFO`/`WARNING`/`ERROR` levels.

### 12.2 Audit trail (Layer 3 — `PressHub_AI_Audit_Logger`)
Proposed event types (all masked, never logging secret values or raw phone numbers/emails):

- **Slice 1:** `contact_created`, `contact_updated`, `contact_deleted`, `contact_merged`, `contact_stakeholder_linked`, `contact_stakeholder_unlinked`, `contact_stakeholder_relinked`, `contact_stakeholder_merge_conflict`, `contact_social_added_to_harvesting`, `contact_social_harvesting_enabled`
- **Slice 2:** `outreach_connection_tested`
- **Slice 4:** `outreach_draft_created`, `outreach_approved`, `outreach_sent`, `outreach_assisted_opened`, `outreach_reply_recorded`, `outreach_reply_classified`, `outreach_cancelled`, `outreach_failed`

### 12.3 Backups
- `{prefix}presshub_contacts`, `{prefix}presshub_contact_socials`, and (in S4) `{prefix}presshub_outreach_requests` / `{prefix}presshub_outreach_messages` share the `presshub_` table prefix, so `PressHub_AI_Update_Backup` includes them automatically in every pre-update and manual backup.

### 12.4 Uninstall (`presshub-ai-editor/uninstall.php`)
- Drop `{prefix}presshub_contact_socials`, `{prefix}presshub_contacts` (and in S4 `{prefix}presshub_outreach_messages`, `{prefix}presshub_outreach_requests`).
- Delete `presshub_ai_contacts_db_version` (and `presshub_ai_outreach_db_version` in S4) plus all registered Connections/outreach options on every site of a multisite network.

---

## 13. Failure modes & zero-silent-fallback rules

| Failure case | Expected behavior (loud, explicit, safe) |
|---|---|
| Invalid E.164 phone or malformed email on Contact save | Reject save with field-specific error message; persist nothing invalid. |
| Duplicate `stakeholder_slug` attempted in Contacts | Reject with `contact_stakeholder_already_linked` pointing to the existing Contact ID. |
| Duplicate Contacts during People `merge_fiches()` | Never overwrite or drop either Contact; log `WARNING`, audit `contact_stakeholder_merge_conflict`, and show persistent admin notice to merge manually. |
| 1-click **Add to Social Harvesting** with unsupported platform or unparseable URL | Button hidden/disabled for unsupported platforms; server handler returns `WP_Error` (`invalid_social_handle` / `unsupported_harvest_platform`) without mutating `presshub_ai_briefing_sources`. |
| 1-click **Add to Social Harvesting** by user lacking `PressHub_Capabilities::manage()` | Server rejects with HTTP 403; no change to sources. |
| Outreach Mailbox SMTP/IMAP missing or failing | Return `WP_Error`, log `ERROR`, record failed connection status or failed outreach row; **never** fall back to PHP `mail()`. |
| Android SMS gateway / EU HTTP gateway unreachable | Return `WP_Error`, log `ERROR`, mark outreach request `failed` with error text for editor retry or manual channel switch; **never** switch channels silently. |
| Orchestrator proposes outreach to `do_not_contact` / `editor_only` / cooldown contact | Hard-refused by executor before creating any request; short refusal returned to Orchestrator. |
| External reply arrives before editor classifies it | Held in `unreviewed` state; never injected into `PressHub_AI_Research_Evidence` or writer prompt until classified `on_the_record`. |

---

## 14. Open decisions for owner sign-off before coding

| ID | Status | Decision |
|---|---|---|
| **D1** | **Agreed** | Dedicated `PressHub → Contacts` page backed by `{prefix}presshub_contacts` and `{prefix}presshub_contact_socials`, bidirectionally linked to `PressHub → People` with prune protection, merge conflict safety, and strict PII isolation. |
| **D2** | **Confirm before S2** | Which automated transports to ship in Slice 2 alongside **Outreach Mailbox (IMAP/SMTP)** and **Assisted deep links** (`sms:`, `wa.me`, `viber://chat`): (a) self-hosted Android SMS Gateway (`sms-gate.app` / HTTP), (b) a specific EU/Cyprus two-way HTTP SMS or Viber CPaaS provider, and (c) whether Meta WhatsApp Coexistence (for opted-in press desks) is in S2 or deferred. |
| **D3** | **Proposed default** | Mandatory human **Editor Approval Gate** before any external outreach message created by the Orchestrator is sent. |
| **D4** | **Proposed default** | Strict **PII boundary**: `contacts_lookup` returns only `contact_id`, role/org, `outreach_status`, available channel IDs, `press_office_contact_id`, and public social handles—never raw phone numbers or personal email addresses. |
| **D5** | **Proposed default** | Mandatory **Record Classification** (`on_the_record` / `background` / `off_the_record`) by an editor before any stakeholder reply becomes a `stakeholder_response` source in `PressHub_AI_Research_Evidence`. |
| **D6** | **Proposed default** | 1-click **Add to Social Harvesting** creates entries with `category = 'Social'` and `enabled = true`, and surfaces a link if the global Social Monitor switch is off rather than silently turning it on. |

---

## 15. Phased implementation slices (S1–S5) & acceptance test plan

### Slice 1 — Contacts Database, People Linking, Social Profiles & 1-Click Social Harvesting
- **Settings added:** **None.** (Zero changes to `settings-registry-data.php` or `Connections`.)
- **New files (proposed):**
  - `presshub-ai-editor/includes/class-contacts.php` (`PressHub_AI_Contacts`: schema, `dbDelta`, CRUD, E.164/URL/handle normalization, 1:1 `stakeholder_slug` enforcement, prune-protection filter callback, merge hook handler, contact merge, live Social Harvesting reconciliation & 1-click add/enable, nonce-checked `admin_post_` handlers, audit events).
  - `presshub-ai-editor/includes/class-contacts-admin.php` (`PressHub_AI_Contacts_Admin`: submenu `presshub-ai-contacts`, list/search/filter table, edit form, social profiles repeater, Linked People fiche panel, People fuzzy matcher, Social Harvesting buttons, manual merge UI).
  - `presshub-ai-editor/assets/css/contacts.css` (no inline `style=`).
  - `presshub-ai-editor/tests/ContactsTest.php`.
- **Modified existing files:**
  - `presshub-ai-editor/presshub-ai-editor.php` (require & register hooks).
  - `presshub-ai-editor/includes/class-admin-menu.php` (add `'presshub-ai-contacts'` to `ORDER` right after `'presshub-ai-people'`).
  - `presshub-ai-editor/includes/class-stakeholders.php` (add `presshub_ai_stakeholders_protected_slugs` filter in `store()`, `do_action( 'presshub_ai_stakeholder_merged', ... )` in `merge_fiches()`, and **Contact** column / **Open Contact** / **Add to Contacts** links in `build_tab()` / `edit_form()`).
  - `presshub-ai-editor/uninstall.php` (drop `{prefix}presshub_contact_socials`, `{prefix}presshub_contacts`, delete `presshub_ai_contacts_db_version`).
  - Docs: `architecture.md`, `README.md`, `AGENTS.md`, `PressHub_AI_Help_Admin`.
- **Tests:** `ContactsTest.php` (CRUD, E.164/URL/platform handle parsing, 1:1 `stakeholder_slug`, prune protection at `MAX_FICHES`, People merge relink + conflict warning, live Social Harvesting reconciliation + 1-click add/enable + `manage()` vs `briefing()` auth + global-switch-off notice, PII absent from `presshub_ai_stakeholders`, audit events, uninstall cleanup) + full `run-all-tests.php` and `run-social-tests.php`.

### Slice 2 — Newsroom Connections & Channel Adapter Layer (Email, SMS, WhatsApp, Viber)
- **Prerequisite:** Owner confirmation of D2.
- **New files (proposed):**
  - `presshub-ai-editor/includes/class-outreach-channels.php` (adapter interface, registry, assisted-link builders for `mailto:`, `sms:`, `https://wa.me/`, `viber://chat`, `https://t.me/`, read-only connection checks).
  - `presshub-ai-editor/includes/class-outreach-mailer.php` (dedicated Outreach Mailbox wrapping `PressHub_AI_Smtp_Client`, `PressHub_AI_Imap_Client`, `PressHub_AI_Mime_Parser`).
  - Transport adapters selected in D2 (Android SMS Gateway client, optional generic two-way EU HTTP SMS client, optional Viber CPaaS / Meta Coexistence adapters).
  - `presshub-ai-editor/tests/OutreachConnectionsTest.php`.
- **Modified existing files:**
  - `class-settings-sections.php`, `settings-registry-data.php`, `class-settings-storage.php`, `class-settings-render.php`, `class-connection-status.php`, `class-setup-check.php`, `class-ajax-handlers.php`, `uninstall.php`.
  - Regenerate `includes/settings-registry-strings.php` and `docs/settings-inventory.md`.
  - Update `architecture.md`, `README.md`, `AGENTS.md`, `PressHub_AI_Help_Admin`.
- **Tests:** `OutreachConnectionsTest.php` (no remote requests on load, `PressHub_Secret_Field` masking/keep/remove, `WATCHED` status invalidation, assisted-link generation, read-only SMTP/IMAP/gateway tests, zero PHP `mail()` fallback) + all settings guard tests in §11.

### Slice 3 — Read-Only Orchestrator Tool (`contacts_lookup`)
- **Changes:** Add `contacts_lookup` to `PressHub_AI_Research_Orchestrator` allowlist, deterministic summary builder, and stored payload serializer (strictly non-PII). Update `assets/prompts/research/orchestrator.txt` to explain when to check Contacts.
- **Tests:** `ResearchOrchestratorContactsTest.php` (lookup by slug/name/org/beat, strict PII stripping verified in both summary and stored payload, `do_not_contact` and `editor_only` status reporting, cooldown flag, turn accounting).

### Slice 4 — Human-Gated Outreach Workflow, Inbound Reply Tracking & Evidence Integration
- **Changes:**
  - Create `{prefix}presshub_outreach_requests` and `{prefix}presshub_outreach_messages`.
  - Add Outreach limits (`cooldown_hours`, `max_outreach_per_article`, `max_sms_per_day`) under **Daily Briefing → Research articles** and retention setting under **Site & system → Logging & retention**.
  - Add `draft_stakeholder_outreach` Orchestrator tool, Editor Approval Gate queue UI, Outreach Mailbox IMAP reply poller, manual reply logger for Assisted WhatsApp/Viber/SMS, optional public `@mention` enqueueing via `PressHub_Social_Queue`, and mandatory Record Classification (`on_the_record` → `stakeholder_response` citable source in `PressHub_AI_Research_Evidence`).
  - Add prompt templates under `assets/prompts/outreach/`.
- **Tests:** `OutreachWorkflowTest.php` (draft validation, `do_not_contact`/cooldown/cap refusals, approval gate required before send, assisted-link workflow, IMAP reply thread matching, untrusted-data fencing, `on_the_record` vs `background` vs `off_the_record`, verbatim quote check, public `@mention` gate + `social()` capability, GDPR erasure/anonymization, retention pruning).

### Slice 5 — Optional Automated Messengers & Social DMs (Only If Approved Later)
- Separate owner-approved issues before any implementation:
  - Optional linked-device **WhatsApp Web** transport inside `presshub-social-worker` (dedicated newsroom SIM, Playwright session + `challenge-backoff.ts`, voice-note transcription, explicit ToS warning).
  - Optional **Meta WhatsApp Coexistence** webhooks for opted-in press desks (24h service window).
  - Optional **Viber Business Messages** CPaaS webhook receiver (if newsroom obtains a verified press-desk Sender ID).
  - Optional **Instagram** Social Harvesting addition in `PressHub_AI_Social_Monitor::SOURCE_TYPES` (automatically activates the Slice 1 **Add to Social Harvesting** button).
  - Optional evaluation of **X DM** support (API tier or worker) behind strict `allow_dm = 'yes'` and Editor Approval Gate.
