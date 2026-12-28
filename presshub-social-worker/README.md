# PressHub Social Worker

A lightweight, high-performance Node.js & TypeScript companion service for **PressHub AI** that handles:
1. **Pull Mode Automation Client** (`PressHubPoller`) that polls your WordPress site for queued social jobs, renders media locally, executes browser automation, and reports status back without needing public IP or port forwarding.
2. **Branded Social Card Generation** using SVG layouts composited via `sharp` (PNG format, gradient badges, typography, auto-clamping, XML injection protection).
3. **Vertical Video Synthesis** using `fluent-ffmpeg` and `@ffmpeg-installer/ffmpeg` (generates 9:16 vertical MP4s with `libx264` and `aac` audio, including silent stereo streams for TikTok/Reels compatibility).
4. **Playwright Browser Automation & Session Management** (headless browser automation with persistent cookie sessions for Twitter/X, TikTok, Facebook, and Instagram).
5. **Secure Express REST API** protected by constant-time shared secret verification (`PRESSHUB_WORKER_SECRET`).
6. **Zero-Dependency .env Loader** supporting easy configuration via `.env` files.
7. **Interactive CLI Login Assistant** (`npm run login -- <platform>`) to authenticate platforms and capture `storageState` sessions without manual cookie extraction.

---

## 🚀 Getting Started

### Prerequisites
- Node.js >= 18 (Node.js 20 or 22 recommended)
- Playwright Chromium (`npx playwright install chromium`)

### Installation
```bash
npm install
npx playwright install chromium
```

### Environment Configuration (.env)
Copy the example configuration file:
```bash
cp .env.example .env
```

Edit `.env` to configure your settings:
```env
# PressHub WordPress site base URL
PRESSHUB_WP_URL=https://presshub.cy

# Shared secret token matching Settings -> Social Auto-Post -> Worker Secret
PRESSHUB_WORKER_SECRET=your-secret-here

# Port for local worker HTTP server
PRESSHUB_WORKER_PORT=3456

# Polling interval in milliseconds for Pull Mode (default: 30000ms / 30 seconds)
PRESSHUB_POLL_INTERVAL_MS=30000

# Browser automation headless mode (false to launch visible Chrome locally; true for headless/CI)
PRESSHUB_HEADLESS=false
# Dedicated log file destination (default: logs/worker.log)
PRESSHUB_LOG_FILE=logs/worker.log

# Log level (DEBUG, INFO, WARN, ERROR; default: DEBUG)
PRESSHUB_LOG_LEVEL=DEBUG

# Log rotation: rotate when the active log exceeds this many bytes (default: 10485760 = 10 MB)
PRESSHUB_LOG_MAX_BYTES=10485760
# Rotated copies to keep as worker.log.1 ... worker.log.N (default: 5; the oldest is deleted)
PRESSHUB_LOG_MAX_FILES=5

# Editorial memory bridge (Hindsight 0.8.5)
# Since 1.18.0 the worker also runs editor corrections from the Memory page: search the bank,
# invalidate memories (PATCH /memories/{id}, needs a Hindsight that supports it) and delete documents.
# Base URL of the local Hindsight server (default: http://127.0.0.1:9178)
PRESSHUB_HINDSIGHT_URL=http://127.0.0.1:9178
# Set to true to disable editorial memory sync on this worker
PRESSHUB_MEMORY_DISABLED=false

# On-demand export pull (PressHub -> Connections -> Automation worker -> Export Pull Token)
# Dedicated read-only token, not PRESSHUB_WORKER_SECRET; read from .env only (no --token flag).
PRESSHUB_EXPORT_PULL_TOKEN=your-export-pull-token-here
# Where pulled exports land as <EXPORT_ID>/export.json + pull.json (default: /home/presshub/presshub-exports)
PRESSHUB_EXPORT_DIR=/home/presshub/presshub-exports
# Hours before an export expires and is swept by cleanup (1-168, default: 24)
PRESSHUB_EXPORT_TTL_HOURS=24
```

### Build & Run
```bash
# Build TypeScript
npm run build

# Start worker (starts HTTP server + Pull Mode poller if PRESSHUB_WP_URL is set)
npm start

# Or run in development mode
npm run dev
```

---

## 🔄 Dual Operational Modes

### 1. Pull Mode (Recommended for Local PCs)
When `PRESSHUB_WP_URL` and `PRESSHUB_WORKER_SECRET` are set in `.env`:
- The worker automatically polls `${PRESSHUB_WP_URL}/wp-json/presshub-social/v1/worker/claim` every 30 seconds.
- It sends session availability statuses (`twitter`, `tiktok`, `facebook`, `instagram`) and claims pending automation jobs.
- Clear, timestamped cycle logging tracks queue activity: e.g. `[PressHub Poller 20:31:00] Polled WordPress -> claimed 0 jobs (queue is empty or no due automation jobs)` or `Claimed 2 jobs: [#12 Twitter, #13 TikTok]`.
- Step-by-step progress logging details browser navigation, login verification, selector matching, and posting.
- In case of failure or selector timeout, a full-page debug screenshot is automatically saved to `output/debug-error-<platform>-<timestamp>.png`.
- The worker generates required media (PNG cards or vertical MP4s), executes browser automation in headless Chromium, and reports completion to `/worker/complete`.
- **Zero router port forwarding or public static IP required.**

### 2. Push Mode (For Cloud / VPS Deployments)
When `PRESSHUB_WP_URL` is omitted, the worker runs as a pure Express HTTP server on `PRESSHUB_WORKER_PORT` (default: 3456), ready to receive inbound requests from WordPress at `POST /dispatch`.

---

## 🪵 Production Logging (`WorkerLogger`)

The worker incorporates a dedicated logging module (`src/logger.ts`) that writes synchronized logs to both standard output/stderr and `logs/worker.log`:
- **ISO-8601 Timestamps & Severity**: Every line formatted as `[<TIMESTAMP>] [<LEVEL>] [<TAG>] <MESSAGE>`.
- **WordPress Payloads**: Records full `/worker/claim` responses including post title, copy/LLM text, media URLs, audio URLs, and specs.
- **Media Generation**: Logs Sharp SVG layouts, layer compositing, and output file sizes.
- **FFmpeg & Audio Probing**: Logs exact FFmpeg spawn commands, audio duration probe results, video filters, and completion status.
- **Playwright Automation**: Tracks browser launch mode, navigation URLs, selector evaluations, and text input lengths.
- **Size-based Rotation**: Before each write, if the log file exceeds `PRESSHUB_LOG_MAX_BYTES` (default `10485760`, 10 MB), `worker.log` becomes `worker.log.1`, `worker.log.1` becomes `worker.log.2`, and so on. At most `PRESSHUB_LOG_MAX_FILES` (default `5`) rotated copies are kept and the oldest is deleted. Invalid values fall back to the defaults, and a rotation failure only prints a console warning.
- **Failure Diagnostics**: Captures full-page screenshots to `output/debug-error-<platform>-<timestamp>.png` and logs current page URL and DOM state snippet upon failure.

---

## 🎵 Full Audio Track & Podcast Duration Probing

When generating video clips for TikTok and Reels:
- If a podcast audio file or audio URL is attached (MP3/WAV), `video-generator.ts` uses FFmpeg metadata inspection to probe the **exact audio duration** and renders the vertical video to match the full audio track length.
- Prevents premature cutoff (e.g. 10s default still-image duration).
- If the audio track exceeds TikTok Web Creator Center's maximum 600s (10 minutes) limit, it safely clamps to 600s and emits a `[WARN]` diagnostic.
- If no audio file is attached, the still-image duration (default 10s, clamped 5-60s) applies with a silent stereo track.

### Interactive Session Login
To authenticate a platform for browser automation:
```bash
npm run login -- twitter
npm run login -- tiktok
npm run login -- facebook
npm run login -- instagram
```
This launches a visible browser window, waits for you to sign in and complete 2FA, and saves session cookies to `sessions/<platform>-session.json`.


### Social Monitor (X, TikTok and Facebook)
WordPress can feed the latest posts of selected X and TikTok accounts and Facebook Pages into the Daily Briefing. Add each account as a News Source with the media type **X (Twitter) Account**, **TikTok Account** or **Facebook Page** (`https://www.facebook.com/pagename`, or `https://www.facebook.com/profile.php?id=…` for a Page without a username), then turn on **Social media monitoring** under Settings → Daily Briefing. The Pull Mode poller asks WordPress whether a scan is due; when it is, the worker opens each profile in its own browser, reads the posts, and sends them back. X and TikTok videos are sent to WordPress for a Gemini transcript; Facebook posts are read as text (a video is noted, not transcribed). On a Facebook Page the worker keeps the Page's own posts and drops the stories it shares; it reads the first posts from the page HTML and scrolls at most three times, and after a Facebook security check it skips Facebook with the same back-off as TikTok.

Use separate **reader accounts** for this, not the accounts PressHub posts from, so a block or a captcha never affects posting:
```bash
npm run login -- twitter --reader
npm run login -- tiktok --reader
npm run login -- facebook --reader
```
The Facebook reader session is the same one the Trending roundup uses. Sessions and persistent per-platform Chrome profiles (`chrome-profile-<platform>`) are saved in `sessions-reader/` (or `PRESSHUB_MONITOR_SESSIONS_DIR`); if `presshub-worker` is running on the server, stop it (`sudo systemctl stop presshub-worker`) before running `npm run login -- <platform> --reader` so Chrome does not hit a profile lock.

To keep a dedicated TikTok reader Chrome running 24/7 on Xvfb `:99` (so challenges can be solved live over VNC and the session stays open), set `PRESSHUB_READER_CDP_URL_TIKTOK=http://127.0.0.1:9223` (or `PRESSHUB_READER_CDP_URL` for all platforms) and run Chrome under a `Restart=always` systemd service on `DISPLAY=:99` (depending on `presshub-xvfb.service`):
```ini
[Unit]
Description=PressHub TikTok Reader Chrome (CDP :9223 on :99)
After=presshub-xvfb.service presshub-fluxbox.service
Wants=presshub-xvfb.service presshub-fluxbox.service

[Service]
User=presshub
Environment=DISPLAY=:99
ExecStart=/usr/bin/google-chrome --remote-debugging-port=9223 --user-data-dir=/home/presshub/presshub-social-worker/sessions-reader/chrome-profile-tiktok --no-first-run --no-default-browser-check --no-sandbox --disable-dev-shm-usage --window-size=1280,900 https://www.tiktok.com/
Restart=always
RestartSec=10

[Install]
WantedBy=multi-user.target
```
(`--no-sandbox` is only needed inside unprivileged LXC containers where user namespaces are restricted; omit it on hosts where Chrome's sandbox works.) Omit `--remote-allow-origins=*` and do not bind `--remote-debugging-address` to `0.0.0.0` (keep port `9223` on localhost only). To reach `:99` and solve a challenge live, connect via noVNC (`http://<server>:6080/vnc.html`) or tunnel `x11vnc -display :99 -localhost` over SSH (`ssh -L 5900:127.0.0.1:5900 <user>@<server>`). While this live Chrome is running, **do not** run `npm run login -- tiktok --reader` (it uses the same profile and will hit a lock); solve challenges directly in the live Chrome window over VNC instead. If the CDP port is unreachable, the worker logs a warning and skips that platform for the cycle rather than launching a conflicting browser.

For X, you can create a private List on the reader account and paste its URL into the **X List** setting: the worker then reads that one page and harvests **every member of the list** (even accounts not added individually in the News Source Manager, though those accounts get no `source_alignment`). `PRESSHUB_MONITOR_DISABLED=true` turns the monitor off on this worker.

#### Long videos: local transcription with whisper.cpp
Gemini only gets videos up to the "Skip videos longer than" setting (at most 10 minutes / 20 MB). For longer ones the worker can make the transcript itself, offline, with [whisper.cpp](https://github.com/ggml-org/whisper.cpp):

1. Download a whisper.cpp release for your system (on Windows the x64 zip with `whisper-cli.exe`) and a ggml model, for example `ggml-large-v3-turbo-q5_0.bin` (about 550 MB, good with Greek). Keep them out of git, e.g. in `tools/whisper/`.
2. Set in `.env`:
   ```
   PRESSHUB_WHISPER_BIN=C:\path\to\whisper-cli.exe
   PRESSHUB_WHISPER_MODEL=C:\path\to\ggml-large-v3-turbo-q5_0.bin
   PRESSHUB_WHISPER_THREADS=6
   ```
3. Restart the worker. The log shows `Local transcription on: ...`.

The worker then tells WordPress it can transcribe videos up to `PRESSHUB_LOCAL_TRANSCRIBE_MAX_SEC` (default 30 minutes). WordPress asks for the long ones in `wants_transcript`; the worker downloads the lightest version (up to `PRESSHUB_LOCAL_TRANSCRIBE_MAX_MB`, default 300), extracts 16 kHz mono audio with ffmpeg (`FFMPEG_PATH` or the bundled one), runs whisper (`PRESSHUB_WHISPER_LANG`, default `el`; `auto` detects) and sends the text to `POST /monitor/transcript`. Transcriptions run one at a time in the background, so scans and posting continue; on a CPU expect roughly real time. The harvest waits up to an hour for a requested transcript, then uses the post with its caption. Short videos still go to Gemini, which also describes what is on screen. `PRESSHUB_LOCAL_TRANSCRIBE_DISABLED=true` turns it off.

### Trending in Cyprus roundup (X, TikTok, Facebook)
WordPress can publish a roundup post of the most engaging recent posts about Cyprus, refreshed every few hours (PressHub → Settings → Social listening → **Trending in Cyprus: Social Roundup Post**). When a refresh is due, the poller gets a plan from `GET /wp-json/presshub-social/v1/trending/plan` with ready-made URLs: two X searches on the Top tab (Greek terms with `lang:el`, and the other terms with a higher like threshold), TikTok hashtag pages plus two video searches, and the Facebook Pages you listed. The worker opens them one at a time with the **reader** sessions (on TikTok it opens the home page first, as a person would, before the hashtag and search pages), reads the posts and their likes / comments / shares / views from the JSON the pages load, and sends them to `POST /trending/posts`. WordPress ranks them and writes the post: one card per post, with the platform's own embed (X and TikTok through WordPress oEmbed, Instagram and Facebook through their embed scripts, which the post loads). Instagram is read by WordPress itself through the Graph API, so it needs no worker. The worker also sends each post's picture; the top one becomes the roundup's featured image.

It runs after the Social Monitor, never at the same time. Add a Facebook reader session if you list Pages:
```bash
npm run login -- facebook --reader
```
`PRESSHUB_TRENDING_DISABLED=true` turns it off on this worker.

### Research topic social search (X, TikTok)
Research articles queue one topic-scoped social search job per chosen topic (`PressHub_AI_Research_Social_Search`, plugin 2.143.40+; worker 1.21.0+). On every cycle the worker calls `POST /wp-json/presshub-social/v1/worker/social-search/claim` with `{ capabilities: ['topic_social_search'] }`; WordPress only hands out the job to a worker that announces that capability, and the poller also lists `topic_social_search` on `/worker/claim`. The job carries the topic's own query languages and locales and ready-made X (with `lang:<language>` and `since:`) and TikTok search URLs; the worker reuses the Trending reader scanner to read them one at a time and sends the posts to `POST /worker/social-search/complete` (errors to `/fail`, retried on a later poll). Results are verified and tagged `social_primary` by the evidence pipeline, and if the worker is offline or slow the research run continues without them and logs a warning. `PRESSHUB_RESEARCH_SOCIAL_DISABLED=true` turns it off on this worker.

### Export pull CLI
Pull PressHub logs and diagnostics on demand with a dedicated read-only token (PressHub → Settings → Connections → Automation worker → **Export Pull Token**). It uses `POST /wp-json/presshub-social/v1/worker/export` and `POST /wp-json/presshub-social/v1/worker/export/preflight`; never reuse `PRESSHUB_WORKER_SECRET` or pass a token on the command line. Operator runbook with SSH/scp commands, token rotation, retention and reporting rules: [docs/export-pull-runbook.md](../docs/export-pull-runbook.md).

```bash
npm run export -- preflight --preset minimal --since 24h --json
npm run export -- pull --preset minimal --since 24h --json
npm run export -- pull --preset standard --from 2026-12-22T00:00:00Z --to 2026-12-22T23:59:59Z --post 3303
npm run export -- pull --preset full --research-date 2026-12-22 --include-content --max-mb 40
npm run export -- delete EXPORT_ID
npm run export -- cleanup
npm run export -- cleanup --local exports
```

Files land in `PRESSHUB_EXPORT_DIR` (default `/home/presshub/presshub-exports`) as `<EXPORT_ID>/export.json` and `pull.json` (folder `0700`, files `0600`; optional `preflight.json` with `--preflight`). The export ID from `X-PressHub-Export-Id` is validated on receipt, all paths stay inside the export folder, and any non-200, invalid JSON or failed stream leaves no partial folder. Cleanup removes folders whose `expires_at` passed, or whose modification time is older than `PRESSHUB_EXPORT_TTL_HOURS` when `pull.json` is absent; `delete` and `cleanup` (including `--local <dir>`) need no token or WordPress URL. See `docs/linux-server.md` for the daily cleanup systemd timer.

### Document portals (PDF / DOCX)
News Sources of type **Document Portal (PDF / DOCX)** (such as Cyprus Parliament plenary agendas and committee weekly programs) are scanned on the worker in Chrome (`sessions-reader/chrome-profile-documents`, honoring `PRESSHUB_HEADLESS`) so Cloudflare-protected portals can be read reliably. The worker polls `GET /wp-json/presshub-social/v1/documents/targets`, seeds existing links on a portal's first run without downloading the archive, extracts unseen `.pdf`/`.docx` links from main content, verifies `%PDF`/`PK` magic bytes, saves a local copy on disk (`downloads/documents/YYYY-MM-DD/`, or `PRESSHUB_DOCUMENTS_DIR`, automatically pruned after 180 days / `PRESSHUB_DOCUMENTS_RETENTION_DAYS`), and uploads one document per request to `POST /wp-json/presshub-social/v1/documents/ingest`. `PRESSHUB_DOCUMENTS_DISABLED=true` turns it off on this worker.

### Podcast MP3 files
Gemini voices come back as WAV, so WordPress saves each morning and noon episode as a WAV file (about 32 MB for 11 minutes), and the site's host has no MP3 encoder. On every poll the worker asks `POST /wp-json/presshub-social/v1/worker/audio/claim` for one waiting episode, downloads the WAV, encodes a mono MP3 with the bundled ffmpeg at the bitrate WordPress sends (PressHub → Settings → Daily Briefing → **Podcast MP3 bitrate**, default 64 kbps: about 5 MB) and sends it to `POST /worker/audio/complete`. WordPress then plays the MP3 in the post, gives it to the social jobs and deletes the WAV a day later. A failed conversion goes to `POST /worker/audio/fail` and is tried again on a later poll, three times in all. Episodes made while the worker is off are converted when it comes back. `PRESSHUB_MP3_DISABLED=true` turns it off on this worker.

---

## 📡 API Endpoints

All endpoints require authentication via either:
- Header: `Authorization: Bearer <PRESSHUB_WORKER_SECRET>`
- Header: `X-PressHub-Secret: <PRESSHUB_WORKER_SECRET>`

### 1. `GET /health`
Returns service status, version, and uptime.

### 2. `POST /verify-session`
Checks whether a platform session exists, contains cookies, and has not expired.
```json
{
  "platform": "twitter"
}
```

### 3. `POST /generate-card`
Generates a branded social media card (PNG).
```json
{
  "title": "Major Breakthrough in Renewable Energy",
  "subtitle": "Scientists announce positive net energy gain in nuclear fusion experiments.",
  "category": "TECHNOLOGY",
  "siteName": "PressHub Daily",
  "width": 1080,
  "height": 1080
}
```

### 4. `POST /generate-video`
Generates a vertical MP4 video with audio track.
```json
{
  "title": "Breaking Video Report",
  "subtitle": "Daily briefing",
  "category": "NEWS",
  "width": 1080,
  "height": 1920,
  "duration": 10
}
```

### 5. `POST /dispatch`
Executes browser posting for a given platform. Auto-generates card/video media if needed.
```json
{
  "platform": "twitter",
  "copy": "Breaking: Clean energy breakthrough announced today! #TechNews",
  "autoGenerateMedia": true,
  "title": "Clean Energy Breakthrough"
}
```
