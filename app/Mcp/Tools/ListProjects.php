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

#[Name('list_projects')]
#[Description('Lists the ACR-Claw projects this key can access: id, name, todo counts and when the runner was last seen. Project API keys are never returned. Read-only.')]
#[IsReadOnly] #[IsIdempotent] #[IsOpenWorld(false)]
class ListProjects extends ClawTool
{
    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $rows = $this->projects($key)
            ->withCount(['todos', 'todos as open_todos_count' => fn ($q) => $q->whereNotIn('status', ['done', 'closed'])])
            ->orderBy('name')->get()
            ->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name, 'todos' => $p->todos_count, 'open_todos' => $p->open_todos_count,
                'requires_approval' => (bool) $p->requires_approval, 'runner_last_seen_at' => $p->runner_last_seen_at?->toIso8601String(),
            ])->all();

        return Response::structured(['projects' => $rows]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
