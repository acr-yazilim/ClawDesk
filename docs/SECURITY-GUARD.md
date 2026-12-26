# Security Guard (`claude-guard.py`)

ClawDesk runs AI coding agents on your own computer. `scripts/claude-guard.py` enforces hard boundaries in code even when the CLI runs autonomously.

## How It Works

When `mac.sh` or `linux.sh` invokes Claude Code or Codex CLI, it sets `ACR_CLAW_RUNNER=1` and injects `claude-guard.py` as a `PreToolUse` hook (fail-closed: unreadable hook payloads are rejected).

## What Is Blocked

1. **Writes outside the project boundary:** `Write`, `Edit`, and `apply_patch` calls are restricted to the project directory, registered `git worktree` paths of the same repository, temp directories, and the agent's own `<CLAUDE_CONFIG_DIR>/projects` memory folder. Symbolic links are resolved before checking.
2. **Destructive shell commands:** root deletions, disk formatting, shutdown/reboot, reverse shells, pipe-to-shell downloads, and similar high-risk patterns.
3. **Sensitive files & credentials:** `~/.ssh`, `/etc/shadow`, `.claude*/.credentials*`, `.codex*/auth.json`, and `acr-claw-projects.json`.
4. **Persistence locations:** shell rc files, `LaunchAgents`, `crontab` edits, and user systemd units.

## Special Modes

- **Read-only estimate mode (`ACR_CLAW_READONLY=1`):** Permits only read/search tools (`Read`, `Grep`, `Glob`) so agents can estimate task duration before any code is modified.
- **Tool-less prompt mode (`ACR_CLAW_ARACSIZ=1`):** Rejects every tool call, used when optional `ISTEM_ISLERI=true` prompt jobs are enabled.

## Trust Separation for Client Requests

Client portal tasks carry two distinct text sources:

- `description` — **untrusted user input** from the client portal.
- `admin_note` — **trusted owner guidance**, editable only by the project owner in the admin panel and completely hidden from client portals.
