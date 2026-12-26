<?php

namespace App\Mcp\Tools;

use App\Models\ScheduledTask;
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

#[Name('list_schedule_runs')]
#[Description('Lists the latest runs of one scheduled task: planned time, outcome, Telegram delivery and the todo it opened. Read-only.')]
#[IsReadOnly] #[IsIdempotent] #[IsOpenWorld(false)]
class ListScheduleRuns extends ClawTool
{
    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $request->validate(['schedule_id' => 'required|integer']);
        $t = ScheduledTask::where('user_id', $key->user_id)->whereIn('project_id', $this->projects($key)->select('id'))->findOrFail((int) $request->get('schedule_id'));
        $rows = $t->runs()->reorder()->orderByDesc('id')->limit(10)->get()
            ->map(fn ($r) => [
                'id' => $r->id, 'scheduled_for' => $r->scheduled_for?->toIso8601String(), 'outcome' => $r->outcome,
                'delivery' => $r->delivery, 'todo_id' => $r->todo_id, 'created_at' => $r->created_at?->toIso8601String(),
            ])->all();

        return Response::structured(['schedule_id' => $t->id, 'runs' => $rows]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['schedule_id' => $schema->integer()->description('Scheduled task id (from list_schedules).')->required()];
    }
}
