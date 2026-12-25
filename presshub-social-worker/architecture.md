# PressHub Social Worker — Architecture & Data Flow

```mermaid
flowchart TD
    subgraph Operational Modes
        direction TB
        PushMode["Push Mode (WordPress calls Worker directly via HTTP POST)"]
        PullMode["Pull Mode (Worker polls WordPress via REST API claim/complete)"]
    end

    WP["WordPress Site (PressHub Social Auto-Post)"]

    subgraph Pull Mode Polling Engine
        Poller["PressHubPoller (src/poller.ts)"]
        Poller -->|"1. POST /worker/claim (sessions status)"| WP
        WP -->|"2. Return queued jobs"| Poller
        Poller -->|"3. Execute job (render media + browser automation)"| Exec["Job Execution Pipeline"]
        Poller -->|"4. POST /worker/complete (published/failed)"| WP
    end

    subgraph Push Mode HTTP Engine
        WP -->|"HTTP POST /dispatch (Bearer Token)"| Auth["Auth Middleware (safeCompare SHA-256)"]
        Auth --> App["Express Application Layer (app.ts)"]
        App --> Exec
    end

    subgraph Media Engine
        Exec -->|"generateCard()"| CardGen["Card Generator (sharp + SVG)"]
        Exec -->|"generateVideo()"| VideoGen["Video Generator (fluent-ffmpeg + ffmpeg)"]
        CardGen -->|"Output PNG"| DiskStorage[("Disk Storage /output")]
        VideoGen -->|"Output MP4 (libx264/aac)"| DiskStorage
    end

    subgraph Automation & Session Engine
        Exec -->|"verifySession()"| SessionMgr["Session Manager (session-manager.ts)"]
        SessionMgr -->|"Read/Verify JSON"| SessionsDir[("Sessions /sessions/<platform>-session.json")]
        CLI["CLI Interactive Login (login.ts)"] -->|"Save State"| SessionsDir

        Exec -->|"dispatchBrowserPost()"| PosterDispatcher["Poster Dispatcher (posters.ts)"]
        PosterDispatcher -->|"Verify Gate"| SessionMgr
        PosterDispatcher -->|"Launch Context"| PlaywrightEngine["Playwright Chromium Browser"]
        PlaywrightEngine -->|"Post tweet / upload media"| Twitter["Twitter / X"]
        PlaywrightEngine -->|"Upload vertical video"| TikTok["TikTok Creator Center"]
        PlaywrightEngine -->|"Share post"| Facebook["Facebook"]
        PlaywrightEngine -->|"Create media / Reel post"| Instagram["Instagram"]
    end
```

## Security & Architecture Principles

1. **Dual Push/Pull Operational Modes**:
   - **Pull Mode (Recommended for Local PCs / Behind NAT)**: The worker polls `PRESSHUB_WP_URL` periodically, claiming automation jobs and reporting completion status back to `/wp-json/presshub-social/v1/worker/complete`. Zero inbound firewall ports or public IP addresses required.
   - **Push Mode**: WordPress connects directly to worker's HTTP port (`POST /dispatch`) when the worker is hosted on a publicly reachable server.
2. **Zero-Dependency .env Configuration**: Loads `PRESSHUB_WP_URL`, `PRESSHUB_WORKER_SECRET`, `PRESSHUB_WORKER_PORT`, and `PRESSHUB_POLL_INTERVAL_MS` from `.env` on startup without overriding pre-set system environment variables.
3. **Constant-Time Verification**: Shared secret comparison hashes both candidate and stored secret with SHA-256 prior to `crypto.timingSafeEqual`, preventing timing attacks and buffer length leakage.
4. **Path Traversal Guards**: The platform string is strictly validated against an immutable allowlist (`['twitter', 'tiktok', 'facebook', 'instagram']`) to prevent directory traversal or file injection attacks.
5. **Fail-Fast Session Gate**: All automation handlers inspect the session storage state before launching browser instances. If cookies are missing or all expired, the worker immediately rejects the request with an actionable command message (`npm run login -- <platform>`).
6. **Resilient Media Compositing**: Video generation automatically injects a silent audio track (`anullsrc`) if an external voice file is not attached, ensuring platforms like TikTok that require audio streams accept the upload without re-encoding errors.
7. **Observable Poller & Automation Diagnostics**: Every poll cycle emits timestamped diagnostics including active session presence, claim status (`claimed 0 jobs (queue is empty or no due automation jobs)`), and step-by-step browser progress. Automation errors trigger automatic full-page screenshot capture to `output/debug-error-<platform>-<timestamp>.png`.
8. **Strict-Mode Compliant Browser Locators & Overlay Resilience**: All Playwright locators across Twitter/X, TikTok, Facebook, and Instagram use `.first()` and prioritize active modal dialog containers (`div[role="dialog"]`) over background timeline composers. Both Twitter and TikTok posters auto-dismiss cookie consent banners, automatic content checks dialogs, and onboarding tooltips before posting. When backdrop elements or translucent masks intercept pointer events, handlers fall back to actionability force-clicks (`{ force: true }`).
9. **Configurable Headless Mode & Stealth Execution**: Configured via `PRESSHUB_HEADLESS` in `.env` (defaulting to `false` for visible Chrome to avoid bot detection and provide live visual inspection).
10. **Branded Media Generation**: Resolves post featured images and podcast audio attachments dynamically from WordPress REST APIs (`_embed`). Composites site logo (`cropped-PressHub-Cy-ICON.png`) and podcast mic (`PressHub.cy Mic.png`) into cards and videos matching website branding (dark slate/navy `#0f172a`, electric blue/cyan `#0284c7`, accent crimson `#e11d48`).
11. **Decoupled Testability**: All core poller, poster, and media methods support dependency injection for clean unit testing without external network or browser dependencies.
12. **Structured Dual-Target Logging (`WorkerLogger`)**: Dedicated logging module (`src/logger.ts`) writing ISO-timestamped, severity-graded (`[DEBUG]`, `[INFO]`, `[WARN]`, `[ERROR]`), and component-tagged log entries simultaneously to the console and to `logs/worker.log` (customizable via `PRESSHUB_LOG_FILE`). Captures WordPress claim payloads, media resolution, Sharp image pipelines, FFmpeg commands and audio probe durations, Playwright browser interactions, failures with DOM state and screenshot paths, and completion confirmations.
13. **Audio-Aware Video Duration & TikTok Clamping**: Video generation dynamically probes attached audio files (e.g. podcast MP3/WAV) using FFmpeg metadata inspection to render videos matching the full audio duration, preventing podcast truncation. Clamps safely to TikTok Web Creator Center's maximum 600s (10 minutes) limit with diagnostic warnings.
14. **TikTok Upload Progress, Post Button Targeting, Overlay Dismissal & Strict Confirmation Verification (Zero-Silent-Fallback)**: Browser automation observes video transcoding/upload progress up to 120s before submission (verifying `Uploaded` indicator without whitespace, e.g. `Uploaded(13.6MB)`, and confirming upload progress bars are gone). To prevent accidental upload abortion during media upload, overlay dismissal specifically ignores the video card's "Cancel" button, handles "Sure you want to cancel your upload?" modals by clicking "No", dismisses "New editing features added" onboarding tooltips via "Got it", and scopes automatic content checks specifically to dialog containers. It focuses the caption editor with `{ force: true }` fallback, targets the bottom action Post button (`div:has(> button:has-text("Discard")) button:has-text("Post")`, `button.btn-post`, or exact button name regex) while ignoring "When to post" radio controls, and dispatches a full DOM event sequence (`pointerdown`, `mousedown`, `pointerup`, `mouseup`, `click`) to both the Post button and its inner content container to guarantee React/Semi UI synthetic event propagation. It resolves secondary confirmation dialogs ("Post anyway", "Post now", "Confirm", "Turn on"), and verifies post publication via URL navigation or success notices within 60s. Any confirmation timeout or upload failure triggers an error screenshot to `output/debug-error-tiktok-<timestamp>.png` and throws an explicit error rather than silently reporting fake success.

## Export Pull CLI (on-demand diagnostics)

`src/cli/export.ts` + `src/export/client.ts` add `npm run export -- <pull|preflight|delete|cleanup>`:

```mermaid
sequenceDiagram
    participant OP as Operator (SSH / local)
    participant CLI as export CLI
    participant WP as WordPress /worker/export
    OP->>CLI: npm run export -- pull --preset ... --json
    CLI->>CLI: validate flags, build request body (no token), sweep expired exports
    CLI->>WP: POST /worker/export (Authorization: Bearer token, Accept: application/json)
    WP-->>CLI: 200 stream + X-PressHub-Export-Id
    CLI->>CLI: validate export ID + path inside PRESSHUB_EXPORT_DIR
    CLI->>CLI: stream exact bytes to EXPORT_ID/export.json (0600, dir 0700)
    CLI->>CLI: parse JSON, write pull.json (+ preflight.json) 0600
    CLI-->>OP: {export_id, dir, file, status, bytes, sha256, counts, cuts, problems, expires_at}
```

- The token is read only from `PRESSHUB_EXPORT_PULL_TOKEN` in `.env` (no `--token` flag) and is sent only in the `Authorization: Bearer` header; it is never placed in the request body, `pull.json`, stdout/stderr or logs, and server error text is redacted.
- Exports stream straight to `export.json`; any non-200/redirect error, invalid export ID, invalid JSON, aborted stream or write error removes the partial folder and exits non-zero.
- Path guards validate `X-PressHub-Export-Id` with `/^[a-z0-9-]+$/` and check `path.resolve` containment inside `PRESSHUB_EXPORT_DIR` before writing, deleting and cleanup; cleanup skips symlinks and never follows them.
- `delete` removes one folder; `cleanup` sweeps folders whose `pull.json` `expires_at` has passed (or missing/invalid metadata older than the TTL by mtime); `pull`/`preflight` sweep first; `cleanup --local <dir>` runs without token or WordPress URL.
- `.env.example`, `docs/linux-server.md` (commands, landing folder, daily systemd cleanup timer) and the worker README document the CLI.
