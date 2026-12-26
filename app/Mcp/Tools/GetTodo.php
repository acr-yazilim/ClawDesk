<?php

namespace App\Mcp\Tools;

use App\Models\AiKey;
use App\Models\Todo;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_todo')]
#[Description('Returns one todo with its description and the latest comments (runner reports). Read-only.')]
#[IsReadOnly] #[IsIdempotent] #[IsOpenWorld(false)]
class GetTodo extends ClawTool
{
    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $request->validate(['todo_id' => 'required|integer']);
        $t = Todo::whereIn('project_id', $this->projects($key)->select('id'))->findOrFail((int) $request->get('todo_id'));
        $yorumlar = $t->comments()->reorder()->orderByDesc('id')->limit(10)->get()->reverse()->values()
            ->map(fn ($c) => ['id' => $c->id, 'author' => $c->author, 'body' => mb_strimwidth((string) $c->body, 0, 2000, '…'), 'created_at' => $c->created_at?->toIso8601String()])
            ->all();

        return Response::structured([
            'id' => $t->id, 'project_id' => $t->project_id, 'title' => $t->title, 'status' => $t->status, 'priority' => $t->priority,
            'approved' => (bool) $t->approved, 'description' => mb_strimwidth((string) $t->description, 0, 4000, '…'),
            'decision_question' => $t->decision_question, 'comments' => $yorumlar,
            'created_at' => $t->created_at?->toIso8601String(), 'updated_at' => $t->updated_at?->toIso8601String(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['todo_id' => $schema->integer()->description('Todo id.')->required()];
    }
}
