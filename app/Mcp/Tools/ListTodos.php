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

#[Name('list_todos')]
#[Description('Lists todos (tasks) of a project, newest first, optionally filtered by status. Read-only.')]
#[IsReadOnly] #[IsIdempotent] #[IsOpenWorld(false)]
class ListTodos extends ClawTool
{
    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $v = $request->validate([
            'project_id' => 'required|integer',
            'status' => 'nullable|in:open,in_progress,review,decision,done,closed',
            'limit' => 'nullable|integer|min:1|max:50',
        ]);
        $q = $this->project($key, $v['project_id'])->todos()->orderByDesc('id');
        if (! empty($v['status'])) {
            $q->where('status', $v['status']);
        }
        $rows = $q->limit($v['limit'] ?? 20)->get(['id', 'title', 'status', 'priority', 'approved', 'created_at', 'updated_at'])
            ->map(fn ($t) => [
                'id' => $t->id, 'title' => $t->title, 'status' => $t->status, 'priority' => $t->priority, 'approved' => (bool) $t->approved,
                'created_at' => $t->created_at?->toIso8601String(), 'updated_at' => $t->updated_at?->toIso8601String(),
            ])->all();

        return Response::structured(['todos' => $rows]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->description('Project id.')->required(),
            'status' => $schema->string()->enum(['open', 'in_progress', 'review', 'decision', 'done', 'closed'])->description('Optional status filter.'),
            'limit' => $schema->integer()->description('Max rows (1-50, default 20).'),
        ];
    }
}
