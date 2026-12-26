<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiKey;
use App\Models\AiProposal;
use App\Models\User;
use App\Services\Ai\AiProposalService;
use App\Services\RunnerPresence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Panel: kullanıcının KENDİ yapay zekâ anahtarları ve önerileri (/api/admin/ai/*; docs/MCP.md).
 * Anahtarın kendisi yalnız oluşturma yanıtında BİR KEZ döner. Bayrak (MCP_AI) kapalıyken uçlar 404.
 */
class AiKeyController extends Controller
{
    public function __construct(private AiProposalService $proposals, private RunnerPresence $presence) {}

    public function scopes(): JsonResponse
    {
        $this->ensureEnabled();

        // Proje listesi anahtar sınırı seçimi içindir; sahiplik kaynağı MCP araçlarıyla aynı (RunnerPresence)
        return response()->json([
            'scopes' => collect(AiKey::SCOPES)->map(fn ($d, $k) => ['scope' => $k, 'description' => $d])->values(),
            'projects' => $this->presence->projectsQuery($this->user())->orderBy('name')->get(['projects.id', 'projects.name']),
        ]);
    }

    public function index(): JsonResponse
    {
        $this->ensureEnabled();
        $keys = AiKey::where('user_id', $this->user()->id)->orderByDesc('id')->get()
            ->map(fn (AiKey $k) => $this->keyPayload($k));

        return response()->json(['keys' => $keys]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureEnabled();
        $user = $this->user();
        $v = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'scopes' => ['nullable', 'array'],
            'scopes.*' => ['string', Rule::in(array_keys(AiKey::SCOPES))],
            'project_ids' => ['nullable', 'array'],
            'project_ids.*' => ['integer'],
            'expires_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);
        $aktif = AiKey::where('user_id', $user->id)->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count();
        if ($aktif >= (int) config('mcp_ai.max_keys_per_user', 10)) {
            return response()->json(['message' => 'Etkin anahtar sınırına ulaştınız. Kullanmadığınız anahtarları iptal edin.'], 422);
        }
        $projeler = $v['project_ids'] ?? null;
        if ($projeler) {
            $sahip = $this->presence->projectsQuery($user)->whereIn('id', $projeler)->pluck('id')->all();
            if (count($sahip) !== count(array_unique($projeler))) {
                throw ValidationException::withMessages(['project_ids' => 'Projelerden biri bulunamadı.']);
            }
        }
        // İstem işi yetkisi (docs/ISTEM-ISI.md 3.2): proje listesi zorunlu (boş liste "bütün projeler" sayılmaz) ve listedeki
        // her proje sahibin istem projesi olmalı
        if (in_array('prompt_jobs', $v['scopes'] ?? [], true)) {
            if (! $projeler) {
                throw ValidationException::withMessages(['project_ids' => 'İstem işi yetkisi için en az bir istem projesi seçin.']);
            }
            $istem = $this->presence->projectsQuery($user)->whereIn('id', $projeler)
                ->where('kind', \App\Models\Project::KIND_PROMPT)->pluck('id')->all();
            if (count($istem) !== count(array_unique($projeler))) {
                throw ValidationException::withMessages(['project_ids' => 'İstem işi yetkisi yalnız istem projeleriyle verilir.']);
            }
        }
        [$key, $token] = AiKey::issue($user, $v['name'], $v['scopes'] ?? ['read'], $projeler, isset($v['expires_days']) ? now()->addDays($v['expires_days']) : null);

        return response()->json(['key' => $this->keyPayload($key), 'token' => $token,
            'note' => 'Anahtar yalnız şimdi görünür; güvenli bir yere kaydedin.'], 201);
    }

    public function destroy(int $id): JsonResponse
    {
        $this->ensureEnabled();
        $key = AiKey::where('user_id', $this->user()->id)->findOrFail($id);
        if ($key->revoked_at === null) {
            $key->forceFill(['revoked_at' => now()])->save();
        }

        return response()->json(['key' => $this->keyPayload($key)]);
    }

    public function proposals(): JsonResponse
    {
        $this->ensureEnabled();
        $rows = AiProposal::where('user_id', $this->user()->id)->with('project:id,name', 'key:id,name')
            ->orderByRaw("status = 'pending' DESC")->orderByDesc('id')->limit(50)->get()
            ->map(fn (AiProposal $p) => [
                'id' => $p->id, 'kind' => $p->kind, 'project' => $p->project?->name, 'key' => $p->key?->name,
                'payload' => $p->payload, 'status' => $p->status === AiProposal::PENDING && $p->expires_at->isPast() ? AiProposal::EXPIRED : $p->status,
                'result_type' => $p->result_type, 'result_id' => $p->result_id, 'error' => $p->error,
                'expires_at' => $p->expires_at?->toIso8601String(), 'decided_at' => $p->decided_at?->toIso8601String(), 'decided_via' => $p->decided_via,
            ]);

        return response()->json(['proposals' => $rows]);
    }

    public function decide(Request $request, int $id): JsonResponse
    {
        $this->ensureEnabled();
        $v = $request->validate(['action' => ['required', Rule::in(['approve', 'reject'])]]);
        $p = AiProposal::where('user_id', $this->user()->id)->findOrFail($id);
        [$ok, $text] = $this->proposals->decide($p, $v['action'], 'panel');

        return response()->json(['ok' => $ok, 'message' => $text, 'proposal' => ['id' => $p->id, 'status' => $p->fresh()->status]], $ok ? 200 : 422);
    }

    private function keyPayload(AiKey $k): array
    {
        return [
            'id' => $k->id, 'name' => $k->name, 'prefix' => $k->prefix, 'scopes' => $k->scopes, 'project_ids' => $k->project_ids,
            'active' => $k->isActive(), 'last_used_at' => $k->last_used_at?->toIso8601String(), 'expires_at' => $k->expires_at?->toIso8601String(),
            'revoked_at' => $k->revoked_at?->toIso8601String(), 'created_at' => $k->created_at?->toIso8601String(),
        ];
    }

    private function user(): User
    {
        return Auth::guard('web')->user();
    }

    private function ensureEnabled(): void
    {
        abort_unless((bool) config('mcp_ai.enabled'), 404);
    }
}
