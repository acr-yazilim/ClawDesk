<?php

namespace App\Mcp\Tools;

use App\Models\AiProposal;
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

#[Name('list_proposals')]
#[Description('Lists proposals made with this key and their state (pending, approved, rejected, expired, failed) with the resulting todo or scheduled task id. Read-only.')]
#[IsReadOnly] #[IsIdempotent] #[IsOpenWorld(false)]
class ListProposals extends ClawTool
{
    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $v = $request->validate(['status' => 'nullable|in:pending,approved,rejected,expired,failed', 'proposal_id' => 'nullable|integer']);
        $q = AiProposal::where('ai_key_id', $key->id)->orderByDesc('id');
        if (! empty($v['status'])) {
            $q->where('status', $v['status']);
        }
        if (! empty($v['proposal_id'])) {
            $q->whereKey((int) $v['proposal_id']);
        }
        $rows = $q->limit(20)->get()->map(fn ($p) => [
            'id' => $p->id, 'project_id' => $p->project_id, 'kind' => $p->kind, 'title' => $p->payload['title'] ?? null,
            'status' => $p->status === AiProposal::PENDING && $p->expires_at->isPast() ? AiProposal::EXPIRED : $p->status,
            'result_type' => $p->result_type, 'result_id' => $p->result_id, 'error' => $p->error,
            'expires_at' => $p->expires_at?->toIso8601String(), 'decided_at' => $p->decided_at?->toIso8601String(),
        ])->all();

        return Response::structured(['proposals' => $rows]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(['pending', 'approved', 'rejected', 'expired', 'failed'])->description('Optional status filter.'),
            'proposal_id' => $schema->integer()->description('Optional: one proposal.'),
        ];
    }
}
