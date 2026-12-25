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

## On-demand export pull

The worker folder also has a small CLI for pulling PressHub logs and diagnostics
on demand (issue #513, slice 2). Full operator runbook (SSH/scp, token rotation,
retention, browser parity and reporting): [docs/export-pull-runbook.md](../../docs/export-pull-runbook.md).
It talks to the read-only HTTPS endpoints
`POST /wp-json/presshub-social/v1/worker/export` and
`POST /wp-json/presshub-social/v1/worker/export/preflight` with a dedicated
**Export Pull Token** from WordPress (**Settings → Connections → Automation
worker**), not the posting worker secret.

Add these lines to `.env` in `/home/presshub/presshub-social-worker` (file mode
600):

```env
PRESSHUB_EXPORT_PULL_TOKEN=<the token generated in Connections → Automation worker>
PRESSHUB_EXPORT_DIR=/home/presshub/presshub-exports
PRESSHUB_EXPORT_TTL_HOURS=24
```

The token is read only from `.env` or the environment; there is no `--token`
flag. `PRESSHUB_EXPORT_TTL_HOURS` is 1–168 (default 24). After rotating the
token in Connections, copy the new value into `.env`; no worker restart is
needed.

```bash
cd ~/presshub-social-worker

# Read-only dry run: parts, counts, warnings and limits (creates no folder)
npm run export -- preflight --preset minimal --since 24h --json

# Pull a preset; the standard and full presets include the research parts
npm run export -- pull --preset minimal --since 24h --json
npm run export -- pull --preset standard   --from 2026-12-22T00:00:00Z --to 2026-12-22T23:59:59Z --post 3303
npm run export -- pull --preset full --research-date 2026-12-22 --include-content --max-mb 40

# Delete one export immediately, or sweep expired exports (default older than 24 h)
npm run export -- delete EXPORT_ID
npm run export -- cleanup
```

Pulled files land in `/home/presshub/presshub-exports/EXPORT_ID/` (folder mode
`0700`):

- `export.json` (`0600`) — the exact export JSON streamed from WordPress.
- `pull.json` (`0600`) — the request body (never the token), timestamps, HTTP
  status, byte count, SHA-256, export status and `expires_at`.
- `preflight.json` (`0600`) — the preflight summary when `--preflight` was used.

The CLI validates the `X-PressHub-Export-Id` response header before creating a
folder, keeps every path inside the export folder, and removes a partial folder
if the response is not 200, invalid JSON or a failed stream. `delete` and
`cleanup` do not need the token or WordPress URL. To sweep a local copy on
another machine (for example after `scp -r` into `exports/`):

```bash
npm run export -- cleanup --local exports
```

`PRESSHUB_EXPORT_TTL_HOURS` and `--ttl-hours` control the expiry; cleanup uses
`expires_at` from `pull.json`, or the folder modification time when `pull.json`
is missing and skips bad names/files/symlinks (reported under `skipped` in the
JSON summary). From the workspace root the local copies live in `./exports`, so
run `npm --prefix presshub-social-worker run export -- cleanup --local "$PWD/exports"`
(or `cd presshub-social-worker && npm run export -- cleanup --local ../exports`).

### Daily cleanup timer

So abandoned copies expire even if nobody runs a pull, install the systemd
timer on ct109:

```bash
sudo tee /etc/systemd/system/presshub-export-cleanup.service >/dev/null <<'EOF'
[Unit]
Description=PressHub export pull cleanup

[Service]
Type=oneshot
User=presshub
WorkingDirectory=/home/presshub/presshub-social-worker
EnvironmentFile=/home/presshub/presshub-social-worker/.env
ExecStart=/usr/bin/node dist/cli/export.js cleanup
EOF

sudo tee /etc/systemd/system/presshub-export-cleanup.timer >/dev/null <<'EOF'
[Unit]
Description=Daily PressHub export pull cleanup

[Timer]
OnCalendar=daily
Persistent=true
Unit=presshub-export-cleanup.service

[Install]
WantedBy=timers.target
EOF

sudo systemctl daemon-reload
sudo systemctl enable --now presshub-export-cleanup.timer
systemctl list-timers presshub-export-cleanup.timer
```

After copying an export into `exports/EXPORT_ID/` on the operator machine,
delete the copy on ct109 with `npm run export -- delete EXPORT_ID`, and remove
the local copy when the task is done.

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
