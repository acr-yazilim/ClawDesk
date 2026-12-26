<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiKey;
use App\Services\AgentSessions\AgentEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Oturum süresi kancasının ucu (docs/IS-SURESI.md bölüm 7): POST /api/sure/olaylar · Bearer dak_… · yetki
 * `worktime.write` · bayrak OTURUM_SURESI. Gövde {"events": [...]} (en çok 200). Yanıt olay başına sonuç verir:
 * ok · duplicate (daha önce alındı) · late (tur kapanmıştı) · rejected (+ code). Dördü de kesindir: kanca olayı
 * kuyruktan siler. Yalnız iletim hatası (ağ, 429, 5xx) yeniden gönderilir.
 */
class AgentEventController extends Controller
{
    public function __invoke(Request $request, AgentEvents $events): JsonResponse
    {
        abort_unless((bool) config('is_suresi.oturum.enabled'), 404);
        /** @var AiKey $key */
        $key = $request->attributes->get('ai_key');
        if (! $key instanceof AiKey || ! $key->hasScope('worktime.write')) {
            return response()->json(['error' => 'forbidden', 'message' => 'Anahtarda worktime.write yetkisi yok.'], 403);
        }
        $max = max(1, (int) config('is_suresi.oturum.en_cok_olay', 200));
        $list = $request->json('events');
        if (! is_array($list) || ! array_is_list($list) || $list === [] || count($list) > $max) {
            return response()->json(['error' => 'invalid', 'message' => "events 1–{$max} olaylık bir liste olmalı."], 422);
        }

        // Anahtar başına dakikadaki olay sınırı (istek sınırından ayrı): 60 istek × 200 olay yükü engellenir
        $limit = max(1, (int) config('is_suresi.oturum.dakikada_en_cok_olay', 600));
        $bucket = 'sure-olay:'.$key->id;
        // Önce atomik artırılır, sonra denetlenir: eşzamanlı istekler sınırı birlikte aşamaz (reddedilen istek de sayılır)
        if (RateLimiter::increment($bucket, 60, count($list)) > $limit) {
            return response()->json(['error' => 'rate_limited', 'message' => 'Dakikalık olay sınırı aşıldı.'], 429)
                ->header('Retry-After', (string) max(1, RateLimiter::availableIn($bucket)));
        }

        $results = $events->ingest($key, $list);

        return response()->json([
            'results' => $results,
            'accepted' => count(array_filter($results, fn ($r) => $r['status'] === 'ok')),
        ]);
    }
}
