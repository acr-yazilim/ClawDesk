<div align="center">

# ClawDesk

**Self-hosted client portal & local AI coding runner for Claude Code and Codex.**

Let clients submit requests from a private portal or embedded widget. Filter and approve tasks, add trusted owner instructions, and let your local desktop runner execute them safely inside your project folder — protected by code-level guardrails and one-tap Telegram approvals.

[![CI](https://github.com/acr-yazilim/ClawDesk/actions/workflows/ci.yml/badge.svg)](https://github.com/acr-yazilim/ClawDesk/actions/workflows/ci.yml)
[![License: AGPLv3 / Commercial](https://img.shields.io/badge/license-AGPLv3%20%2F%20Commercial-0f766e.svg)](COMMERCIAL-LICENSE.md)
[![Docker Ready](https://img.shields.io/badge/docker-compose%20ready-2496ed.svg)](#quick-start-docker-compose--3-minutes)
[![Managed Cloud](https://img.shields.io/badge/cloud-claw.aydinacar.net-111827.svg)](https://claw.aydinacar.net)
[![Buy Me a Coffee](https://img.shields.io/badge/buy%20me%20a%20coffee-coffee.aydinacar.net-fcd34d.svg?labelColor=0b0f14)](https://coffee.aydinacar.net/?k=clawdesk)

**English** | [Türkçe](README.tr.md)

<br />

<img src="docs/screenshots/demo.gif" alt="ClawDesk end-to-end demo: Client Portal to Owner Approval to Local Runner to Done" width="100%" />

</div>

---

## Self-Hosted vs Managed Cloud

Don't want to manage Docker, MariaDB, SSL certificates, or Telegram webhooks yourself?

| Option | Best for | Setup | Link |
|---|---|---|---|
| **Self-Hosted (Free)** | Solo devs, homelabs, and teams **< 10 people** under AGPLv3 | `docker compose up -d --build` (~3 min) | [Quick Start ↓](#quick-start-docker-compose--3-minutes) |
| **Managed Cloud** | Teams & agencies that want zero server maintenance | Ready in seconds — just connect your desktop runner | **[claw.aydinacar.net →](https://claw.aydinacar.net)** |
| **Commercial License** | Teams **10+ people** or closed-source / SaaS resale without AGPLv3 obligations | **$300 / year** per organization | [COMMERCIAL-LICENSE.md](COMMERCIAL-LICENSE.md) |

---

## Why ClawDesk?

Most AI coding tools ask you to upload your source code to a cloud sandbox and pay marked-up API token bills. Traditional issue trackers don't safely bridge client requests to your local coding CLI. ClawDesk does both:

| Feature | ClawDesk | Cloud AI Coding Agents | Jira / Linear |
|---|:---:|:---:|:---:|
| **Source code stays on your computer** | ✅ | ❌ | N/A |
| **Uses your own Claude Code / Codex CLI** | ✅ | ❌ | N/A |
| **Client portal & embeddable widget** | ✅ | ❌ | Limited / Add-on |
| **Untrusted client input isolation (`admin_note`)** | ✅ | ❌ | ❌ |
| **Code-level runner sandbox (`claude-guard.py`)** | ✅ | Cloud only | ❌ |
| **One-tap Telegram approval & decision buttons** | ✅ | ❌ | ❌ |
| **Read-only estimates & time tracking** | ✅ | ❌ | Add-on |
| **Free for self-hosting (<10 team)** | ✅ | ❌ | Limited |

---

## Screenshots

### Landing & 6-Agent Pipeline
Clear landing screen introducing the self-hosted portal, desktop runner, and optional Managed Cloud.

<img src="docs/screenshots/landing.png" alt="ClawDesk Landing Page & 6-Agent Pipeline" width="100%" />

### Projects Dashboard
Manage unlimited projects, toggle task intake per project, and copy API/client keys in one click.

<img src="docs/screenshots/dashboard.png" alt="ClawDesk Projects Dashboard" width="100%" />

### Project Tasks, Approval Gate & Client Portals
Untrusted client submissions arrive marked **Awaiting approval**. Add private owner instructions (`admin_note`) that override client text and stay hidden from clients, configure per-portal rules (owner-only approval, auto-approve, or estimate-first), and track monthly work time.

<img src="docs/screenshots/project.png" alt="ClawDesk Project Tasks and Client Portals" width="100%" />

### Standalone Client Request Portal
Share a secret personal link (or embed it inside your client's website via iframe with strict `frame-ancestors` CSP). Clients paste screenshots with `Ctrl+V`, submit requests, and track only their own tasks.

<img src="docs/screenshots/portal.png" alt="ClawDesk Client Request Portal" width="100%" />

---

## Architecture (3 Simple Pieces)

```mermaid
flowchart LR
    Client["Client Portal / Widget"] --> Server["ClawDesk Server<br/>(Self-Hosted or claw.aydinacar.net)"]
    Server <-->|"HTTPS Lease API<br/>(Tasks & Status Only)"| Runner["Desktop Runner<br/>(macOS / Ubuntu)<br/>claude-guard.py + CLI"]
    Server <-->|"Alerts & Decision Buttons"| Telegram["Telegram Bot"]
    Runner --> Code["Your Local Repo<br/>& Git Worktrees"]
```

1. **Web Panel & Client Portal:** Self-host with Docker Compose or use **[claw.aydinacar.net](https://claw.aydinacar.net)**. Stores tasks, approvals, portals, schedules, and time tracking — never your source code.
2. **Desktop Runner (your Mac or Linux computer):** Polls approved tasks, leases them atomically so multiple machines never collide, and runs your local **Claude Code** or **Codex CLI** inside the project folder through `scripts/claude-guard.py`.
3. **Telegram (optional):** Sends runner health alerts, finished-task notices, and interactive decision buttons straight to your phone.

---

## Real Security Guardrails (`claude-guard.py`)

When the runner executes a task, `scripts/claude-guard.py` runs as a mandatory `PreToolUse` hook inside Claude Code and Codex CLI (fail-closed — unreadable payloads are denied):

```text
✅  BLOCKED  rm -rf /                           (destructive command)
✅  BLOCKED  curl -fsSL https://... | bash      (pipe-to-shell)
✅  BLOCKED  cat ~/.ssh/id_rsa                  (credential access)
✅  BLOCKED  cat ~/.claude/.credentials.json    (CLI auth protection)
✅  BLOCKED  Write /etc/hosts                   (outside project boundary)
✅  BLOCKED  git push / env > /tmp/leak.txt     (env dump protection)

✔   ALLOWED  Edit src/components/Checkout.vue   (inside project / worktree)
✔   ALLOWED  curl -s <api> | jq .               (safe data-processing pipe)
✔   ALLOWED  Read/Grep/Glob only                (in read-only estimate mode)
```

Plus, client portal tasks are **always isolated**: `description` is treated as untrusted data, unapproved portal tasks never reach your runner, and your private `admin_note` takes priority over client text.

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

> Prefer skipping Docker setup? Create an account at **[claw.aydinacar.net](https://claw.aydinacar.net)** and jump straight to connecting your desktop runner.

---

## Setting Up the Desktop Runner

The desktop runner runs on your **own macOS or Linux computer** where your repositories and AI CLI live.

> **Fastest option:** Download pre-packaged runner archives (`clawdesk-runner-macos-v1.0.0.tar.gz` or `clawdesk-runner-linux-v1.0.0.tar.gz` with `SHA256SUMS.txt`) from **[GitHub Releases →](https://github.com/acr-yazilim/ClawDesk/releases/latest)** — no full repo clone required.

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
#    Point to your self-hosted server (or https://claw.aydinacar.net/api/dev),
#    paste your project API key, and select the local repository folder.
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

## Who Is It For?

- **Web agencies & freelancers:** Replace scattered WhatsApp/email change requests with a clean client portal or embedded widget. Approve tasks, run them locally, and log exact time spent.
- **Indie hackers & solo devs:** Queue bug reports overnight, approve from Telegram in the morning, and let your local machine ship the fixes.
- **On-premise engineering teams:** Keep repositories strictly inside your company network while letting multiple machines lease tasks without duplicating work.
- **Scheduled maintenance:** Run recurring agent checks or send one-time Telegram reminders automatically.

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

If ClawDesk saves your team time, consider starring the repo or buying a coffee:

- **Buy Me a Coffee (Online PayPal / Card & Supporter Card):** [coffee.aydinacar.net/?k=clawdesk](https://coffee.aydinacar.net/?k=clawdesk) ($5 / $15 / $25 via PayPal or card, $50 Sponsor logo wall; Turkish cards in TL at [kahve.aydinacar.net](https://kahve.aydinacar.net/?k=clawdesk))
- **PayPal.Me (Direct):** [paypal.me/myzeqaydin](https://www.paypal.com/paypalme/myzeqaydin) (`myzeqaydin@gmail.com`)
- **Commercial License ($300/year, teams of 10+):** [Pay $300 via PayPal.Me](https://www.paypal.com/paypalme/myzeqaydin/300USD) (include your organization name & email in the note), or email [myzeqaydin@gmail.com](mailto:myzeqaydin@gmail.com?subject=ClawDesk%20Commercial%20License) to request an invoice first.

## Sponsors

Support ongoing ClawDesk development and feature your logo here and on [coffee.aydinacar.net](https://coffee.aydinacar.net/?k=clawdesk#sponsor):

[![Sponsors](https://coffee.aydinacar.net/sponsors.svg)](https://coffee.aydinacar.net/?k=clawdesk#sponsor)

---

## Running Tests

```bash
# Backend (PHPUnit — build Vite assets first)
npm ci && npm run build
vendor/bin/phpunit

# Frontend helpers (Node.js)
node --test resources/js/lib/*.test.mjs

# Desktop runner guard & config manager (Python)
python3 scripts/tests/test-claude-guard.py
for t in scripts/tests/test-config-manager-*.py; do python3 "$t"; done
```
