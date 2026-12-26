# ClawDesk

**Self-hosted client portal and local AI coding runner for Claude Code and Codex.**

Let clients submit requests from a private portal or embedded widget. Filter and approve tasks, add trusted owner instructions, and let your local desktop runner execute them safely inside your project folder — protected by code-level guardrails and one-tap Telegram approvals.

**English** | [Türkçe](README.tr.md)

---

## Why ClawDesk?

Most AI coding tools ask you to upload your source code to a cloud sandbox and pay marked-up API token bills. ClawDesk takes the opposite approach:

- **Your code stays on your computer.** The self-hosted server only stores tasks, client portals, approvals, and tracked time. It never sees your source code and never calls an AI provider.
- **Bring your own CLI subscription.** The desktop runner runs your local **Claude Code** or **Codex CLI** directly inside each project directory.
- **Safe client-to-agent workflow.** Client portal submissions are treated as **untrusted data**. They wait behind your approval gate, sit below your private owner notes (`admin_note`), and run under the **`claude-guard.py`** sandbox hook.
- **Telegram control from your phone.** When an agent needs a decision, it pauses and sends multiple-choice buttons to Telegram. Tap once and your computer resumes.
- **Built for real client work.** Includes read-only time estimates, monthly work-time tracking, atomic multi-machine task leases, parallel git worktrees, identity pool failover, scheduled tasks, and a built-in MCP server.

---

## Architecture (3 Simple Pieces)

```mermaid
flowchart LR
    Client["Client Portal / Widget"] --> Server["ClawDesk Server<br/>(Laravel 12 + Vue 3)"]
    Server <-->|"HTTPS Lease API<br/>(Tasks & Status Only)"| Runner["Desktop Runner<br/>(macOS / Ubuntu)<br/>claude-guard.py + CLI"]
    Server <-->|"Alerts & Decision Buttons"| Telegram["Telegram Bot"]
    Runner --> Code["Your Local Repo<br/>& Git Worktrees"]
```

1. **Web Panel & Client Portal (Self-hosted):** Run on your own VPS, office server, or home lab with Docker Compose. Hosts your dashboard, private client portals, embeddable iframes, approvals, schedules, and MCP endpoint.
2. **Desktop Runner (Your Mac or Linux machine):** Connects your local project folders to the server. Polls for approved tasks, leases one atomically so multiple computers never collide, and runs your local Claude Code or Codex CLI through `scripts/claude-guard.py`.
3. **Telegram (Optional):** Sends runner health alerts, finished-task notices, and interactive decision buttons right to your phone.

---

## Who Is It For?

- **Web agencies & freelancers:** Replace scattered WhatsApp/email change requests with a clean client portal or embedded support widget. Approve tasks, run them locally, and log exact time spent.
- **Indie hackers & solo devs:** Queue bug reports overnight, approve from Telegram in the morning, and let your local machine ship the fixes.
- **On-premise engineering teams:** Keep repositories strictly inside your company network while letting multiple machines lease tasks without duplicating work.
- **Scheduled maintenance:** Run recurring agent checks or send one-time Telegram reminders automatically.

---

## Quick Start (Docker Compose — ~3 minutes)

### 1. Clone and configure

```bash
git clone https://github.com/acr-yazilim/ClawDesk.git
cd ClawDesk
cp .env.example .env
```

Edit `.env` and set strong passwords for `DB_PASSWORD` and `DB_ROOT_PASSWORD`, plus your `APP_URL` (defaults to `http://localhost:8080`).

### 2. Start the server

```bash
docker compose up -d --build
```

The container automatically generates `APP_KEY` (if empty), waits for MariaDB 11.8, runs migrations, caches configuration, and starts PHP-FPM, Nginx, the queue worker, and the scheduler.

### 3. Create your admin account

Open `http://localhost:8080` and click **Get started**. The **very first registered account** automatically becomes the administrator.

To close public signups afterward, set `ALLOW_REGISTRATION=false` in `.env` and restart the `app` container.

---

## Setting Up the Desktop Runner

The desktop runner executes on your **own macOS or Linux computer** where your repositories and AI CLI live.

### Prerequisites

- **Claude Code CLI** (or Codex CLI) installed and authenticated
- **Python 3.10+** and `curl` / `jq`

### Configure & run

```bash
# 1. Copy runner scripts to ~/scripts/
mkdir -p ~/scripts
cp scripts/mac.sh scripts/linux.sh scripts/claude-guard.py \
   scripts/stream-format.py scripts/config-manager.py ~/scripts/
chmod +x ~/scripts/mac.sh ~/scripts/linux.sh ~/scripts/config-manager.py

# 2. Launch the desktop Config Manager (GUI)
#    Set your server URL (e.g. http://localhost:8080/api/dev), paste the
#    project API key from your panel, and choose the local project folder.
ACR_CLAW_API_BASE="http://localhost:8080/api/dev" python3 ~/scripts/config-manager.py

# 3. Test a single runner pass (macOS)
bash ~/scripts/mac.sh
```

See [docs/DESKTOP-RUNNER.md](docs/DESKTOP-RUNNER.md) and [docs/SECURITY-GUARD.md](docs/SECURITY-GUARD.md) for background launchd/cron setup, parallel worktrees, identity pools, and read-only estimate mode.

---

## Key Features

| Feature | Description |
|---|---|
| **6-Agent Pipeline** | `designer` → `reviewer` → `approver` → `developer` → `deployer` → `tester` |
| **Untrusted Input Isolation** | Portal requests wait behind your approval gate; trusted owner instructions (`admin_note`) always override client text |
| **Code-Level Guard Hook** | `scripts/claude-guard.py` blocks destructive commands, credential reads, and writes outside the project / registered git worktrees |
| **Client Portals & Widget** | Share private portal links or embed them via iframe with strict `frame-ancestors` CSP rules |
| **Interactive Telegram Decisions** | Agents pause with inline buttons; tap once on Telegram to answer and resume |
| **Time Estimates & Tracking** | Optional read-only estimate turn before coding begins, plus monthly tracked work time |
| **Task Leases & Parallel Workers** | Multiple computers pull tasks atomically without conflicts; isolate work via git worktrees |
| **Identity Pool Failover** | Rotate across multiple CLI config profiles when a quota limit is reached |
| **Scheduled Tasks** | Recurring runner jobs or one-time Telegram reminders |
| **Built-In MCP Server** | Connect Claude Code / Desktop via `POST /api/mcp` with scoped `dak_` Bearer tokens (writes that wake the runner always require approval) |
| **Optional Prompt Jobs** | Disabled by default (`ISTEM_ISLERI=false`). Isolated single-turn tool-less calls for external integrations |
| **Bilingual UI (EN / TR)** | English default with an instant `EN / TR` toggle persisted in `localStorage` |

---

## Documentation

- [Architecture Overview](docs/ARCHITECTURE.md)
- [Desktop Runner Guide](docs/DESKTOP-RUNNER.md)
- [Security Guard (`claude-guard.py`)](docs/SECURITY-GUARD.md)
- [Client Portals & Embeddable Widget](docs/CLIENT-PORTAL.md)
- [MCP Server & Scheduled Tasks](docs/MCP-AND-SCHEDULES.md)

---

## License & Commercial Use

ClawDesk is dual-licensed:

- **Free (AGPLv3):** Free for individuals, open-source projects, and **teams/organizations with fewer than 10 people**. See [LICENSE](LICENSE).
- **Commercial License ($300 / year):** Required for **teams/organizations of 10 or more people**, or if you want to modify/resell ClawDesk without AGPLv3 copyleft obligations. See [COMMERCIAL-LICENSE.md](COMMERCIAL-LICENSE.md).

### Support the Project & Commercial Licenses

If ClawDesk saves your team time, consider starring the repo or buying a coffee via **PayPal**:

- **PayPal.Me (Sponsors & Buy a Coffee):** [paypal.me/myzeqaydin](https://www.paypal.com/paypalme/myzeqaydin) (`myzeqaydin@gmail.com`)
- **Commercial License ($300/year, teams of 10+):** [Pay $300 via PayPal.Me](https://www.paypal.com/paypalme/myzeqaydin/300USD) (include your organization name & email in the note), or email [myzeqaydin@gmail.com](mailto:myzeqaydin@gmail.com?subject=ClawDesk%20Commercial%20License) to request an invoice first.

---

## Running Tests

```bash
# Backend (PHPUnit)
vendor/bin/phpunit

# Frontend helpers (Node.js)
node --test resources/js/lib/*.test.mjs

# Desktop runner guard & config manager (Python)
python3 scripts/tests/test-claude-guard.py
for t in scripts/tests/test-config-manager-*.py; do python3 "$t"; done
```
