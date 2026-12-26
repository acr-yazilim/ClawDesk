<?php

namespace App\Mcp\Tools;

use App\Models\AiKey;
use App\Models\TodoEstimate;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Cevap bekleyen karar soruları (docs/IS-SURESI.md "Karar"). Kısa erişimle yazan kişinin Claw'da Telegram'ı yoktur;
 * Lists pending decision questions awaiting a client answer. `person_ref` is the caller's opaque identifier.
 * (istek kutusu) verilir; bu araç yazmaz.
 */
#[Name('pending_decisions')]
#[Description('Lists todos of a project (optionally one client portal) that wait for a decision answer: question, options, who wrote the request (person_ref of a short portal access) and when it was asked. The answer is given in the portal; questions addressed to the project owner (e.g. publish approval) are not listed. Read-only.')]
#[IsReadOnly] #[IsIdempotent] #[IsOpenWorld(false)]
class ListPendingDecisions extends ClawTool
{
    private const LIMIT = 100;

    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $v = $request->validate(['project_id' => 'required|integer', 'portal_id' => 'nullable|integer']);
        $project = $this->project($key, $v['project_id']);

        $rows = $project->todos()
            ->where('status', 'decision')
            ->whereNull('decision_answer')
            ->when(isset($v['portal_id']), fn ($q) => $q->where('portal_id', (int) $v['portal_id']))
            // Sahibe yönelen soru (ör. yayın onayı) portalda cevaplanmaz: müşteriye listelenmez (04.11.2026)
            ->where(fn ($q) => $q->whereNull('decision_target')->orWhere('decision_target', '!=', 'owner'))
            ->orderBy('decision_requested_at')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get(['id', 'title', 'portal_id', 'portal_person_ref', 'decision_question', 'decision_options', 'decision_requested_at', 'decision_version']);
        // Süre tahmini sorusu (paket portalı): sorunun sürümüyle açılmış, cevap bekleyen tahmin
        $tahminler = TodoEstimate::whereIn('todo_id', $rows->pluck('id'))->where('status', TodoEstimate::PROPOSED)->get()
            ->keyBy(fn ($e) => $e->todo_id.':'.$e->decision_version);
        $rows = $rows
            ->map(fn ($t) => [
                'todo_id' => $t->id,
                'kind' => $tahminler->has($t->id.':'.$t->decision_version) ? 'estimate' : 'decision',
                'estimate_seconds' => $tahminler->get($t->id.':'.$t->decision_version)?->seconds,
                'title' => $t->title,
                'portal_id' => $t->portal_id,
                'person_ref' => $t->portal_person_ref,
                'question' => mb_strimwidth((string) $t->decision_question, 0, 4000, '…'),
                'options' => array_values((array) ($t->decision_options ?? [])),
                'version' => (int) $t->decision_version,
                'requested_at' => $t->decision_requested_at?->toIso8601String(),
            ])->all();

        return Response::structured(['project_id' => $project->id, 'decisions' => $rows]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->description('Project id (list_projects).')->required(),
            'portal_id' => $schema->integer()->description('Optional: only this client portal (list_portals).'),
        ];
    }
}
