<?php

namespace App\Mcp\Tools;

use App\Models\AiKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_project')]
#[Description('Returns one project with todo counts per status and runner presence. The project API key is never returned. Read-only.')]
#[IsReadOnly] #[IsIdempotent] #[IsOpenWorld(false)]
class GetProject extends ClawTool
{
    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $request->validate(['project_id' => 'required|integer']);
        $p = $this->project($key, $request->get('project_id'));
        $sayilar = $p->todos()->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);

        return Response::structured([
            'id' => $p->id, 'name' => $p->name, 'requires_approval' => (bool) $p->requires_approval,
            'runner_last_seen_at' => $p->runner_last_seen_at?->toIso8601String(), 'todo_counts' => $sayilar->all() ?: (object) [],
            'created_at' => $p->created_at?->toIso8601String(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['project_id' => $schema->integer()->description('Project id (from list_projects).')->required()];
    }
}
