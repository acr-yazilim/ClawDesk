<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiKey;
use App\Models\PromptJob;
use App\Services\PromptJobs\PromptJobException;
use App\Services\PromptJobs\PromptJobService;
use App\Services\RunnerPresence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * İstem işi — istemci uçları (docs/ISTEM-ISI.md 3.2): /api/istem/isler · Bearer dak_… · yetki `prompt_jobs` ·
 * bayrak ISTEM_ISLERI (kapalıyken 404). Kurallar ve durumlar tek yerde: App\Services\PromptJobs\PromptJobService.
 *
 *   POST /                iş açar (aynı idempotency_key + aynı içerik → var olan iş 200; yeni iş 201)
 *   GET  /?durum=&limit=  anahtarın kendi işleri (eski önce); yalnız completed işte sonuç (result, result_meta)
 *   GET  /{id}            durum, deneme sayıları, son hata sınıfı (içerik yok)
 *   POST /{id}/ack        "aldım": {"outcome": "uygulandi" | "reddedildi", "note": "…"}
 *   POST /{id}/iptal      sıradaki ya da çalışan işi iptal eder
 *
 * Anahtarın proje listesi BOŞ olamaz: boş liste burada "bütün projeler" sayılmaz (403). İş açılan proje bu listede,
 * anahtar sahibinin ve istem projesi (kind=prompt) olmalı. Anahtar yalnız KENDİ açtığı işleri görür; başkasınınki 404.
 * Bu yetki araçlı iş başlatamaz: istem işi araçsızdır (MCP öneri kapısının bilinçli ve dar istisnası, 3.2 madde 3).
 */
class PromptJobController extends Controller
{
    /** Açma gövdesinin servise geçen alanları (proje ayrıca çözülür). */
    private const OPEN_FIELDS = ['idempotency_key', 'type', 'system', 'message', 'model', 'effort', 'output', 'expires_at'];

    public function __construct(private PromptJobService $jobs, private RunnerPresence $presence) {}

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        $key = $this->key($request);
        $request->validate(['project_id' => ['required', 'integer']]);
        $projectId = (int) $request->input('project_id');

        if (! in_array($projectId, array_map('intval', (array) $key->project_ids), true)) {
            return $this->error(403, 'project_not_allowed', 'Bu anahtar bu projede iş açamaz.');
        }
        $project = $this->presence->projectsQuery($key->user)->whereKey($projectId)->first();
        if (! $project) {
            return $this->error(404, 'project_not_found', 'Proje bulunamadı.');
        }
        if (! $project->isPromptProject()) {
            return $this->error(422, 'prompt_project_required', 'İstem işi yalnız istem projesinde açılır.');
        }

        try {
            [$job, $created] = $this->jobs->open($key, $project, $request->only(self::OPEN_FIELDS));
        } catch (PromptJobException $e) {
            return $e->toResponse();
        }

        return response()->json(['job' => PromptJobService::summary($job), 'created' => $created], $created ? 201 : 200);
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        $v = $request->validate([
            'durum' => ['nullable', Rule::in(PromptJob::STATUSES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($this->jobs->listForKey($this->key($request), $v['durum'] ?? null, (int) ($v['limit'] ?? 20)));
    }

    public function show(Request $request, $id): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        try {
            return response()->json(['job' => $this->jobs->show($this->key($request), (int) $id)]);
        } catch (PromptJobException $e) {
            return $e->toResponse();
        }
    }

    public function ack(Request $request, $id): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        $v = $request->validate([
            'outcome' => ['required', Rule::in(PromptJob::ACK_OUTCOMES)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        try {
            $job = $this->jobs->ack($this->key($request), (int) $id, $v['outcome'], $v['note'] ?? null);
        } catch (PromptJobException $e) {
            return $e->toResponse();
        }

        return response()->json(['job' => PromptJobService::summary($job)]);
    }

    public function cancel(Request $request, $id): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        try {
            $job = $this->jobs->cancel($this->key($request), (int) $id);
        } catch (PromptJobException $e) {
            return $e->toResponse();
        }

        return response()->json(['job' => PromptJobService::summary($job)]);
    }

    /** Yetki ve proje listesi kapısı: her uçta ilk iş. */
    private function deny(Request $request): ?JsonResponse
    {
        $key = $request->attributes->get('ai_key');
        if (! $key instanceof AiKey || ! $key->hasScope('prompt_jobs')) {
            return $this->error(403, 'forbidden', 'Anahtarda prompt_jobs yetkisi yok.');
        }
        if (empty($key->project_ids)) {
            return $this->error(403, 'project_list_required', 'İstem işi yetkisi yalnız proje listesi seçilmiş anahtarla kullanılır.');
        }

        return null;
    }

    private function key(Request $request): AiKey
    {
        return $request->attributes->get('ai_key');
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['error' => $code, 'message' => $message], $status);
    }
}
