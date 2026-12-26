<?php

namespace App\Mcp\Tools;

use App\Models\AiProposal;
use App\Services\Ai\AiProposalService;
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

#[Name('propose_todo')]
#[Description('PROPOSES a new todo for a project. A todo makes the runner execute work on the owner\'s computer, so nothing happens until the owner approves it with one tap in Telegram (or in the panel). Returns the proposal id; check it with list_proposals. Use idempotency_key to avoid duplicates on retry. Requires scope proposals.create.')]
#[IsReadOnly(false)] #[IsDestructive(false)] #[IsIdempotent] #[IsOpenWorld(false)]
class ProposeTodo extends ClawTool
{
    protected string $scope = 'proposals.create';

    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $v = $request->validate([
            'project_id' => 'required|integer',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:20000',
            'priority' => 'nullable|in:low,medium,high,critical',
            'idempotency_key' => 'nullable|string|max:80',
        ]);
        $project = $this->project($key, $v['project_id']);
        $payload = array_filter(['title' => trim($v['title']), 'description' => $v['description'] ?? null, 'priority' => $v['priority'] ?? null], fn ($x) => $x !== null);
        [$p, $yeni] = app(AiProposalService::class)->propose($key, $project, AiProposal::KIND_TODO, $payload, $v['idempotency_key'] ?? null);

        return Response::structured(['proposal_id' => $p->id, 'status' => $p->status, 'created' => $yeni, 'notified' => $p->notified_at !== null, 'expires_at' => $p->expires_at?->toIso8601String()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->description('Project id.')->required(),
            'title' => $schema->string()->description('Todo title.')->required(),
            'description' => $schema->string()->description('What the runner should do.'),
            'priority' => $schema->string()->enum(['low', 'medium', 'high', 'critical'])->description('Default medium.'),
            'idempotency_key' => $schema->string()->description('Optional client key; the same key returns the same proposal.'),
        ];
    }
}
