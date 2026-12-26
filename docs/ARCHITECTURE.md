# Architecture Overview

ClawDesk separates **task coordination** from **code execution**:

1. **Web Server (Laravel 12 + Vue 3 SPA + MariaDB 11.8)**
   - Stores projects, tasks (`todos`), client portals, approvals, decision history, scheduled tasks, and work-time records.
   - Never accesses your local source repositories and never calls an AI provider.
   - Exposes:
     - `/api/admin/*` — session-authenticated panel API
     - `/api/portal/*` & `/embed/portal/*` — token-authenticated client portals & iframe widgets
     - `/api/dev/*` — `X-API-Key` authenticated runner & task lease API
     - `/api/mcp` — scoped Bearer (`dak_`) MCP server endpoint
     - `/api/telegram/webhook` — secret-verified Telegram webhook

2. **Desktop Runner (`scripts/mac.sh`, `scripts/linux.sh`)**
   - Runs locally on your macOS or Linux machine.
   - Polls configured projects using their `dpk_` API key, claims approved tasks atomically via `POST /api/dev/claim` (issuing a short-lived per-attempt `dpa_` lease key), and launches Claude Code or Codex CLI inside the configured project directory or git worktree.
   - Masks API keys (`dpa_`, `dpk_`, `dak_`, `dpi_`) in logs via `scripts/stream-format.py`.

3. **Security Layer (`scripts/claude-guard.py`)**
   - Injected as a `PreToolUse` hook into Claude Code and Codex CLI during runner execution.
   - Enforces project directory isolation, blocks destructive shell commands, blocks credential/secret file access, and supports read-only (`ACR_CLAW_READONLY=1`) and tool-less prompt (`ACR_CLAW_ARACSIZ=1`) modes.

4. **Optional Telegram Integration**
   - Owners and client portals link Telegram via one-time deep-link codes (`lnk...` / `plk...`) — chat IDs are never typed manually.
   - Supports inline decision buttons, overrun approvals, and runner silence alerts.
