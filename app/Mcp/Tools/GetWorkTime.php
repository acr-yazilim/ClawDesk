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
 * Monthly tracked work time for projects.
 * Kayıt değişmezdir: iş ya da portal sonradan silinse de ayın toplamı aynı kalır. Yanıtta anahtar, portal bağlantısı,
 * yönetici notu ya da iş açıklaması yoktur.
 */
#[Name('work_time')]
#[Description('Claw agent work time of one month (Europe/Istanbul) for a project, or for one client portal of it. total_seconds = measured; billable_seconds = what to deduct from the client\'s hour package (estimate turns are free; on estimate portals time above estimate × 1.5 counts only after the owner approves it, in the month of approval); pending_overrun_seconds = overrun waiting for the owner. Per todo: estimate_seconds, seconds, billable_seconds, over_seconds, overrun_billed_seconds, pending_overrun_seconds. Entries are immutable. Read-only.')]
#[IsReadOnly] #[IsIdempotent] #[IsOpenWorld(false)]
class GetWorkTime extends ClawTool
{
    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $v = $request->validate([
            'project_id' => 'required|integer',
            'period' => 'required|string',
            'portal_id' => 'nullable|integer',
        ]);
        if (! WorkTime::validPeriod($v['period'])) {
            throw ValidationException::withMessages(['period' => 'period YYYY-MM biçiminde olmalı (ör. 2026-10).']);
        }
        $project = $this->project($key, $v['project_id']);
        $portalId = isset($v['portal_id']) ? (int) $v['portal_id'] : null;

        $rapor = app(WorkTime::class)->periodReport($project->id, $portalId, $v['period']);

        return Response::structured([
            'project_id' => $project->id,
            'portal_id' => $portalId,
            'period' => $v['period'],
            'timezone' => WorkTime::TIMEZONE,
            'total_seconds' => $rapor['total_seconds'],
            'billable_seconds' => $rapor['billable_seconds'],
            'pending_overrun_seconds' => $rapor['pending_overrun_seconds'],
            'todo_count' => count($rapor['todos']),
            'todos' => $rapor['todos'],
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->description('Project id (list_projects).')->required(),
            'period' => $schema->string()->description('Month as YYYY-MM, Europe/Istanbul (e.g. 2026-10).')->required(),
            'portal_id' => $schema->integer()->description('Optional: only todos of this client portal (list_portals). A deleted portal keeps its entries.'),
        ];
    }
}
