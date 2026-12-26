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


#[Name('pause_schedule')]
#[Description('Pauses (deactivates) one scheduled task of the key owner; nothing else changes. Re-activating is done in the panel or by a new proposal. Requires scope schedules.pause.')]
#[IsReadOnly(false)] #[IsDestructive(false)] #[IsIdempotent] #[IsOpenWorld(false)]
class PauseSchedule extends ClawTool
{
    protected string $scope = 'schedules.pause';

    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $request->validate(['schedule_id' => 'required|integer']);
        $t = ScheduledTask::where('user_id', $key->user_id)->whereIn('project_id', $this->projects($key)->select('id'))->findOrFail((int) $request->get('schedule_id'));
        $t->forceFill(['active' => false, 'next_run_at' => null])->save();

        return Response::structured(['schedule_id' => $t->id, 'active' => false]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['schedule_id' => $schema->integer()->description('Scheduled task id.')->required()];
    }
}
