<?php

namespace App\Mcp\Tools;

use App\Services\ScheduledTasks\AgentReminders;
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


#[Name('create_reminder')]
#[Description('Schedules a ONE-TIME Telegram reminder to the project owner (no AI runs, no quota). Same rule as the agent API: the same title at the same time is not created twice. Requires scope reminders.write.')]
#[IsReadOnly(false)] #[IsDestructive(false)] #[IsIdempotent] #[IsOpenWorld(false)]
class CreateReminder extends ClawTool
{
    protected string $scope = 'reminders.write';

    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $v = $request->validate([
            'project_id' => 'required|integer',
            'title' => 'required|string|max:200',
            'body' => 'nullable|string|max:5000',
            'run_at' => 'required|date',
            'timezone' => ['nullable', 'string', \Illuminate\Validation\Rule::in(timezone_identifiers_list())],
        ]);
        [$task, $yeni] = app(AgentReminders::class)->create($this->project($key, $v['project_id']), $v);

        return Response::structured(['schedule_id' => $task->id, 'created' => $yeni, 'next_run_at' => $task->next_run_at?->toIso8601String()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->description('Project id.')->required(),
            'title' => $schema->string()->description('Reminder title (max 200).')->required(),
            'body' => $schema->string()->description('Optional reminder text.'),
            'run_at' => $schema->string()->description('ISO 8601 time, e.g. 2026-11-21T09:00:00+03:00 (without offset the timezone applies).')->required(),
            'timezone' => $schema->string()->description('IANA timezone, default Europe/Istanbul.'),
        ];
    }
}
