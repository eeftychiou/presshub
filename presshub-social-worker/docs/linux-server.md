# Running the worker on the Linux server

Since 4 December 2026 the live worker runs in a Proxmox container on the Gen8
home server, not on the Windows PC.

| | |
|---|---|
| Container | CT 109, hostname `presshub`, Debian 12, 4 cores, 6 GB RAM, 60 GB disk |
| Address | `192.168.77.199` (give it a DHCP reservation on the router) |
| SSH | `ssh presshub@192.168.77.199` (key login; `presshub` has sudo) |
| Worker folder | `/home/presshub/presshub-social-worker` |
| Config | `.env` in the worker folder (600). Whisper lines removed, `PRESSHUB_LOCAL_TRANSCRIBE_DISABLED=true` |
| Sessions | `sessions/` (posting) and `sessions-reader/` (monitor and trending) |
| Logs | `logs/worker.log`, and `journalctl -u presshub-worker` |

The worker polls `https://presshub.cy` (pull mode), so nothing on the server is
reachable from the internet.

## Services

All are systemd system units:

| Unit | What it does |
|---|---|
| `presshub-worker` | `node dist/index.js` as `presshub`, `DISPLAY=:99`, restarts after 10 s |
| `presshub-xvfb` | virtual screen `:99` (1600x900) for the visible Chrome |
| `presshub-fluxbox` | window manager on `:99` |
| `presshub-vnc` | x11vnc on `localhost:5900` only |
| `presshub-novnc` | noVNC web viewer on port 6080 (LAN) |

```bash
sudo systemctl status presshub-worker
sudo systemctl restart presshub-worker
tail -f ~/presshub-social-worker/logs/worker.log
```

## Logging in to a platform again

The worker runs Chrome visibly (`PRESSHUB_HEADLESS=false`) on the virtual screen.
When a session expires, log in again on the server, not on the PC: the session
files are saved in the server's `sessions/` or `sessions-reader/`.

### Option 1: X forwarding (MobaXterm)

MobaXterm has its own X server. Open an SSH session with X11 forwarding on
(the default in MobaXterm), then:

```bash
ssh -X presshub@192.168.77.199          # MobaXterm does -X for you
cd ~/presshub-social-worker
npm run login -- tiktok --reader -b      # or twitter, facebook, instagram; --reader for the reader slot
```

`-b` opens Chrome straight away (without it the command first asks you to press
ENTER). Chrome opens on your PC. Sign in, finish 2FA, then press ENTER in the
terminal and the command saves the session. Other flags: `--force` saves even when
the signed-in account differs from the saved one, `-c` pastes cookies by hand.
`xauth` is installed on the server for this. Chrome over X forwarding is slow but
works.

### Option 2: remote desktop in the browser (noVNC)

Open `http://192.168.77.199:6080/vnc.html` from the home network. The password is
in `/home/presshub/.vnc/password.txt` on the server:

```bash
ssh presshub@192.168.77.199 cat .vnc/password.txt
```

Open a terminal in the remote desktop (right-click, xterm), then run the same
`npm run login -- <platform> [--reader] -b` command.

## Updating the worker

```bash
cd ~/presshub-social-worker
# copy the new source (or git pull in a clone), then:
npm ci && npm run build
sudo systemctl restart presshub-worker
```

## Going back to the PC

```bash
ssh presshub@192.168.77.199 "sudo systemctl disable --now presshub-worker"
```

Then on the PC (PowerShell): `Enable-ScheduledTask -TaskName 'PressHub Social Worker'; Start-ScheduledTask -TaskName 'PressHub Social Worker'`.
The PC's session files are older than the server's, so copy `sessions/` and
`sessions-reader/` back first.

## Local transcription

whisper.cpp is built in `~/whisper.cpp` with the `ggml-large-v3-turbo-q5_0`
model, but the server's CPU (Xeon E3-1265L v2, no AVX2) takes about 8 times the
length of the audio, so it is turned off. Long videos keep only their caption.

## Export pull CLI (on-demand logs and diagnostics)

The worker can pull PressHub logs/diagnostics exports on demand over HTTPS without
copying files through WordPress. Add these keys to the worker's `~/presshub-social-worker/.env`
(keep the file mode `600`):

```env
PRESSHUB_EXPORT_PULL_TOKEN=ph_exp_...   # from PressHub -> Settings -> Connections -> Automation worker -> Export Pull Token
PRESSHUB_EXPORT_DIR=/home/presshub/presshub-exports
PRESSHUB_EXPORT_TTL_HOURS=24            # 1-168 hours
```

`PRESSHUB_EXPORT_PULL_TOKEN` is a dedicated read-only token, not `PRESSHUB_WORKER_SECRET`.
It is read from the environment file only; there is no `--token` CLI flag, so it never
appears in process lists, shell history, output or `pull.json`.

Build and run commands from `~/presshub-social-worker`:

```bash
npm run build

# Read-only dry run (counts, warnings, limits, availability notes)
npm run export -- preflight --preset minimal --since 24h --json

# Pull an export by preset / convenience period
npm run export -- pull --preset minimal --since 24h --json

# Pull a period with the research debugging parts (standard includes them)
npm run export -- pull --preset standard --from 2026-12-22T00:00:00Z --to 2026-12-22T23:59:59Z --post 3303

# Custom parts
npm run export -- pull --preset custom --parts research_tool_results,research_approval_rounds \
  --from 2026-12-22T00:00:00Z --to 2026-12-22T23:59:59Z

# Full export for a research day, with prompt/response text and a lower size cap
npm run export -- pull --preset full --research-date 2026-12-22 --include-content --max-mb 40

# Delete one export or sweep expired exports
npm run export -- delete EXPORT_ID
npm run export -- cleanup

# Sweep a local copy on the operator machine (no token or WordPress URL needed)
npm run export -- cleanup --local exports
```

Each pull lands in `$PRESSHUB_EXPORT_DIR/EXPORT_ID/` (mode `0700`) with:

- `export.json` (mode `0600`) — the exact streamed export JSON.
- `pull.json` (mode `0600`) — the request body (no token), timestamps, HTTP status, byte count, SHA-256, export status, counts/cuts/problems and `expires_at`.
- `preflight.json` (mode `0600`, optional) — the preflight summary when `--preflight` was used.

The export ID comes from the `X-PressHub-Export-Id` response header and is validated before
any folder is created; path containment inside `PRESSHUB_EXPORT_DIR` is checked before
writing, deleting and cleaning. On any failure (non-200, redirect, invalid JSON, bad export
ID or write error) the partial folder is removed and the CLI exits non-zero. `--fail-on-partial`
makes a partial export exit non-zero. Pulls and preflights sweep expired folders first; a
folder expires at `expires_at` in `pull.json` (or, when metadata is missing/invalid, after
`PRESSHUB_EXPORT_TTL_HOURS` from its modification time). Treat every export as confidential.

### Daily cleanup timer

Install a daily systemd timer so exports expire even when no one runs a pull:

```ini
# /etc/systemd/system/presshub-export-cleanup.service
[Unit]
Description=PressHub export cleanup
[Service]
Type=oneshot
User=presshub
WorkingDirectory=/home/presshub/presshub-social-worker
ExecStart=/usr/bin/npm run export -- cleanup
```

```ini
# /etc/systemd/system/presshub-export-cleanup.timer
[Unit]
Description=Daily PressHub export cleanup
[Timer]
OnCalendar=daily
Persistent=true

[Install]
WantedBy=timers.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now presshub-export-cleanup.timer
systemctl list-timers presshub-export-cleanup.timer
```
