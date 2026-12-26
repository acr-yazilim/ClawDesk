<?php

namespace App\Mcp\Tools;

use App\Models\AiKey;
use App\Services\WorkTime;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Agent summary: monthly runner, Claude Code session, and Codex session time.
 * portföy proje sayfası bununla "faturaya hazır" süreyi gösterir. Pilot: paket faturası work_time'dan düşmeye devam eder.
 * Oturum kimliğinin yalnız ilk 8 karakteri döner; istem, dosya ya da komut metni hiç saklanmaz.
 */
#[Name('agent_time')]
#[Description('Agent time of one month (Europe/Istanbul) for a project, split by agent: runner (lease attempts), claude_oturum (interactive Claude Code sessions) and codex (Codex sessions). Per agent: seconds (measured, without uncertain), billable_seconds, overlap_seconds (parallel sessions counted once), uncertain_seconds (turns closed without a turn-end event; never billable). Also session list (first 8 chars of the session id). Session time is computed by the server from hook events, not reported by the model. Read-only.')]
#[IsReadOnly] #[IsIdempotent] #[IsOpenWorld(false)]
class GetAgentTime extends ClawTool
{
    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $v = $request->validate([
            'project_id' => 'required|integer',
            'period' => 'required|string',
        ]);
        if (! WorkTime::validPeriod($v['period'])) {
            throw ValidationException::withMessages(['period' => 'period YYYY-MM biçiminde olmalı (ör. 2026-11).']);
        }
        $project = $this->project($key, $v['project_id']);

        return Response::structured(array_merge([
            'project_id' => $project->id,
            'period' => $v['period'],
            'timezone' => WorkTime::TIMEZONE,
        ], app(WorkTime::class)->agentReport($project->id, $v['period']), [
            'generated_at' => now()->toIso8601String(),
        ]));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->description('Project id (list_projects).')->required(),
            'period' => $schema->string()->description('Month as YYYY-MM, Europe/Istanbul (e.g. 2026-11).')->required(),
        ];
    }
}
