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

/** Bir projenin müşteri portalları (docs/PORTAL-WIDGET.md). Bağlantı (portal anahtarı) dönmez: okuma yetkisi sır vermez. */
#[Name('list_portals')]
#[Description('Lists the client portals of a project: id, name, active, owner-only approval, embed origins, how it was opened and request counts. Portal links are NOT returned (they are secrets); create_portal with the same external_ref returns them again. Read-only.')]
#[IsReadOnly] #[IsIdempotent] #[IsOpenWorld(false)]
class ListPortals extends ClawTool
{
    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $v = $request->validate(['project_id' => 'required|integer']);
        $project = $this->project($key, $v['project_id']);
        $rows = $project->portals()
            ->withCount(['todos', 'todos as waiting_approval_count' => fn ($q) => $q->where('approved', false)->whereNotIn('status', Todo::FINISHED_STATUSES)])
            ->orderBy('id')->get()
            ->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name, 'active' => (bool) $p->is_active, 'human_approval' => (bool) $p->human_approval,
                'auto_approve' => (bool) $p->auto_approve,
                'show_comments' => (bool) $p->show_comments, 'notify_owner' => (bool) $p->notify_owner,
                'estimate_required' => (bool) $p->estimate_required,
                'allowed_origins' => $p->izinliKokenler(), 'created_via' => $p->created_via,
                'external_ref' => $p->external_ref, 'requests' => $p->todos_count, 'waiting_approval' => $p->waiting_approval_count,
                'created_at' => $p->created_at?->toIso8601String(),
            ])->all();

        return Response::structured(['project_id' => $project->id, 'portals' => $rows]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['project_id' => $schema->integer()->description('Project id (list_projects).')->required()];
    }
}
