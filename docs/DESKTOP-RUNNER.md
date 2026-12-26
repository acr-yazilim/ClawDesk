# Desktop Runner Guide

The desktop runner connects your local repositories and AI CLI subscription to your self-hosted ClawDesk server.

## Files

- `scripts/mac.sh` — macOS runner (supports task leases, parallel worktrees, identity pools, read-only estimates, and optional prompt jobs)
- `scripts/linux.sh` — Ubuntu/Linux runner
- `scripts/config-manager.py` — GUI and CLI config manager (`~/scripts/acr-claw-projects.json`)
- `scripts/claude-guard.py` — mandatory `PreToolUse` security hook
- `scripts/stream-format.py` — live log formatter and secret masker (`--mask`)
- `scripts/acr-claw-projects.json.example` — sample configuration file

## Quick Setup (macOS)

```bash
mkdir -p ~/scripts
cp scripts/mac.sh scripts/claude-guard.py scripts/stream-format.py scripts/config-manager.py ~/scripts/
chmod +x ~/scripts/mac.sh ~/scripts/config-manager.py

# Launch Config Manager pointed at your instance
ACR_CLAW_API_BASE="http://localhost:8080/api/dev" python3 ~/scripts/config-manager.py
```

Copy the **API Key** (`dpk_...`) from your ClawDesk project dashboard and select the local directory of the repository.

## Identity Pool Failover (Optional)

If you have multiple Claude Code config directories, manage them via CLI (stored separately in `~/scripts/acr-claw-engines.json`):

```bash
python3 ~/scripts/config-manager.py engines add primary ~/.claude-runner-1
python3 ~/scripts/config-manager.py engines add backup ~/.claude-runner-2
python3 ~/scripts/config-manager.py engines list
```

When a quota error is detected by `stream-format.py`, that identity cools down until its reset time and the runner rotates to the next available profile.

## Parallel Workers & Task Leases

When `RUNNER_KIRA=true` (default), every machine claims a single task atomically using `POST /api/dev/claim` with its `X-Runner-Id`. Multiple machines can safely share a project key without double-executing tasks.

To disable leases and fall back to single-worker polling, set `ACR_CLAW_LEASE=0`.

## Running in the Background (macOS launchd)

Use `scripts/AcrClawSetup.app` or create a LaunchAgent plist in `~/Library/LaunchAgents/` running `/bin/bash ~/scripts/mac.sh` on an interval (for example every 300 or 900 seconds). Always replace running scripts atomically (`cp -> chmod +x -> mv -f`).
