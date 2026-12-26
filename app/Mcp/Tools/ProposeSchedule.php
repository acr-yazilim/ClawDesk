<?php

namespace App\Mcp\Tools;

use App\Models\AiProposal;
use App\Services\Ai\AiProposalService;
use App\Services\ScheduledTasks\ScheduledTaskWriter;
use App\Models\AiKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('propose_schedule')]
#[Description('PROPOSES a scheduled task: a reminder (Telegram message only) or a runner job (opens a todo on schedule so the runner works), one-time or recurring (cron). Nothing is scheduled until the owner approves it with one tap in Telegram (or in the panel). Validated with the same rules as the panel. Requires scope proposals.create.')]
#[IsReadOnly(false)] #[IsDestructive(false)] #[IsIdempotent] #[IsOpenWorld(false)]
class ProposeSchedule extends ClawTool
{
    protected string $scope = 'proposals.create';

    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $request->validate(['project_id' => 'required|integer', 'idempotency_key' => 'nullable|string|max:80']);
        $project = $this->project($key, $request->get('project_id'));
        $alanlar = ['kind', 'title', 'body', 'schedule', 'run_at', 'cron', 'timezone', 'priority', 'read_only'];
        $payload = array_filter(array_intersect_key($request->all(), array_flip($alanlar)), fn ($x) => $x !== null);
        // Öneri anında panel kuralıyla doğrula (zaman / cron onayda yeniden denetlenir)
        app(ScheduledTaskWriter::class)->precheck(array_merge($payload, ['project_id' => $project->id]));
        [$p, $yeni] = app(AiProposalService::class)->propose($key, $project, AiProposal::KIND_SCHEDULE, $payload, $request->get('idempotency_key'));

        return Response::structured(['proposal_id' => $p->id, 'status' => $p->status, 'created' => $yeni, 'notified' => $p->notified_at !== null, 'expires_at' => $p->expires_at?->toIso8601String()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->description('Project id.')->required(),
            'kind' => $schema->string()->enum(['reminder', 'job'])->description('reminder = Telegram message only; job = opens a todo for the runner.')->required(),
            'title' => $schema->string()->description('Title (max 200).')->required(),
            'body' => $schema->string()->description('Reminder text or runner instructions (max 5000).'),
            'schedule' => $schema->string()->enum(['once', 'recurring'])->description('once needs run_at; recurring needs cron.')->required(),
            'run_at' => $schema->string()->description('Local time YYYY-MM-DDTHH:MM in the timezone (for once).'),
            'cron' => $schema->string()->description('5-field cron in the timezone (for recurring), e.g. "45 3 21 * *" = 21st of every month 03:45.'),
            'timezone' => $schema->string()->description('IANA timezone, default Europe/Istanbul.'),
            'priority' => $schema->string()->enum(['low', 'medium', 'high', 'critical'])->description('Todo priority for runner jobs.'),
            'read_only' => $schema->boolean()->description('Runner jobs only: true (default) = report only, no file changes; false = may change files.'),
            'idempotency_key' => $schema->string()->description('Optional client key; the same key returns the same proposal.'),
        ];
    }
}
