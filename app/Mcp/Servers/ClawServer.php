<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * ClawDesk MCP sunucusu (docs/MCP.md). Uç: POST /api/mcp, kimlik: Authorization: Bearer dak_… (AuthenticateAiKey).
 */
#[Name('ClawDesk')]
#[Version('1.0.0')]
#[Instructions(<<<'TXT'
ClawDesk is a project and task (todo) manager whose runner executes todos with an AI agent on the owner's computer.
Read tools list projects, todos, scheduled tasks and proposals of the key owner. Direct writes are limited to safe actions:
create a project, a one-time Telegram reminder, pausing a schedule, or opening/closing a client portal. Anything that would
make the runner work (a todo, a runner job, any recurring schedule) is a PROPOSAL: it takes effect only after the owner
approves it in Telegram or the panel. Requests a client writes in a portal opened with create_portal wait for the owner's own
approval in the panel; no agent can approve them. Portal links are secrets: give them only to that client.
Project API keys are never returned. Times are in Europe/Istanbul unless a timezone is given.
TXT)]
class ClawServer extends Server
{
    // Return all tools on a single page (laravel/mcp defaults to 15) so clients don't miss tools on page 2.
    public int $maxPaginationLength = 100;

    public int $defaultPaginationLength = 100;

    protected array $tools = [
        Tools\ListProjects::class,
        Tools\GetProject::class,
        Tools\ListTodos::class,
        Tools\GetTodo::class,
        Tools\ListSchedules::class,
        Tools\ListScheduleRuns::class,
        Tools\ListProposals::class,
        Tools\CreateProject::class,
        Tools\CreateReminder::class,
        Tools\PauseSchedule::class,
        Tools\ProposeTodo::class,
        Tools\ProposeSchedule::class,
        Tools\KeyInfo::class,
        Tools\ListPortals::class,
        Tools\CreatePortal::class,
        Tools\ClosePortal::class,
        // Kısa erişim ve anahtar değiştirme (docs/PORTAL-WIDGET.md "Kısa erişim"; merkez Ofisim, 27.10.2026)
        Tools\CreatePortalAccess::class,
        Tools\RevokePortalAccess::class,
        Tools\RotatePortalToken::class,
        // İş süresi ve bekleyen kararlar (docs/IS-SURESI.md; merkezin aylık paketi, 28.10.2026)
        Tools\GetWorkTime::class,
        Tools\ListPendingDecisions::class,
        // Agent summary: runner + Claude Code + Codex sessions
        Tools\GetAgentTime::class,
    ];
}
