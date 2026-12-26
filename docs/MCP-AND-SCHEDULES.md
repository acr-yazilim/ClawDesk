# MCP Server & Scheduled Tasks

## Built-In MCP Server (`POST /api/mcp`)

Enable with `MCP_AI=true` (default in `.env.example`). Create a scoped Bearer token (`dak_...`) under **AI & MCP** in the panel.

Connect Claude Code:

```bash
claude mcp add --transport http --scope user acr-claw https://your-instance.example/api/mcp \
  --header "Authorization: Bearer dak_YOUR_KEY"
```

### Safety Boundary

- Read tools (`list_projects`, `list_todos`, `get_work_time`, `list_pending_decisions`, etc.) execute immediately within the key's scopes and optional project restriction.
- Safe direct writes (`create_project`, `create_reminder`, `pause_schedule`, `create_portal`) execute directly.
- Anything that wakes the desktop runner (`propose_todo`, `propose_schedule`) **creates a proposal** — it does not take effect until the owner approves it via Telegram or the panel.

## Scheduled Tasks

Enable with `ZAMANLI_GOREVLER=true` (default in `.env.example`).

- **Reminders:** Send a Telegram message at a scheduled time without running an AI agent.
- **Runner Jobs:** Create a task inside a project on a schedule so your local runner picks it up automatically.

The Docker container runs `php artisan schedule:work` automatically under Supervisor.
