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

#[Name('list_schedules')]
#[Description('Lists the scheduled tasks (reminders and runner jobs) of the key owner in accessible projects: schedule, timezone, active flag and next run time. Read-only.')]
#[IsReadOnly] #[IsIdempotent] #[IsOpenWorld(false)]
class ListSchedules extends ClawTool
{
    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $rows = ScheduledTask::where('user_id', $key->user_id)->whereIn('project_id', $this->projects($key)->select('id'))
            ->with('project:id,name')->orderBy('id')->get()
            ->map(fn ($t) => [
                'id' => $t->id, 'project_id' => $t->project_id, 'project' => $t->project?->name, 'kind' => $t->kind, 'title' => $t->title,
                'schedule' => $t->cron ? 'recurring' : 'once', 'cron' => $t->cron, 'run_at' => $t->run_at?->toIso8601String(),
                'timezone' => $t->timezone, 'active' => (bool) $t->active, 'read_only' => (bool) $t->read_only,
                'next_run_at' => $t->next_run_at?->toIso8601String(),
            ])->all();

        return Response::structured(['schedules' => $rows]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
