# Security Policy

## Reporting a Vulnerability

Please **do not** open a public GitHub issue for security vulnerabilities.

Instead, report vulnerabilities privately via email (`myzeqaydin@gmail.com`) or GitHub Security Advisories with:

- A clear description of the issue and potential impact
- Steps to reproduce or a minimal proof of concept
- Affected component (web server, client portal, API, desktop runner, or `claude-guard.py`)

We aim to acknowledge reports within 48 hours.

## Security Model Overview

ClawDesk treats all client portal inputs (`title`, `description`, `comments`, uploaded images) as **untrusted data**:

1. **Approval gates:** Unapproved portal tasks are never returned to the desktop runner (`GET /api/dev/todos`).
2. **Owner instruction priority:** Trusted owner notes (`admin_note`) are stored separately from client text and hidden from client portals.
3. **Code-level runner sandbox:** `scripts/claude-guard.py` runs as a `PreToolUse` hook inside Claude Code and Codex CLI, blocking destructive commands, secret/credential reads, persistence writes, and writes outside the project folder or registered git worktrees.
4. **Scoped credentials:** Project keys (`dpk_`), per-attempt lease keys (`dpa_`), prompt job keys (`dpi_`), and MCP Bearer keys (`dak_`) are separated and masked in runner logs.
5. **Signed task images:** Unsigned `/storage/*` access returns `404`; images are served only via authenticated session routes, portal token routes, or short-lived signed runner URLs.
