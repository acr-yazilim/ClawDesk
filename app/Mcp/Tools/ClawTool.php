<?php

namespace App\Mcp\Tools;

use App\Models\AiAuditLog;
use App\Models\AiKey;
use App\Models\Project;
use App\Services\RunnerPresence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * ACR-Claw MCP araçlarının tabanı (docs/MCP.md). Her çağrı: anahtar (AuthenticateAiKey) → yetki (scope) → sahiplik
 * (yalnız anahtar sahibinin projeleri, varsa anahtarın proje sınırı) → işlem → denetim kaydı. Hata metni yapay zekâya
 * okunur biçimde döner; sır (proje anahtarı, yapay zekâ anahtarı) yanıta ve kayda girmez.
 */
abstract class ClawTool extends Tool
{
    /** Gerekli yetki (App\Models\AiKey::SCOPES) */
    protected string $scope = 'read';

    abstract protected function run(Request $request, AiKey $key): Response|ResponseFactory;

    /**
     * Araç listesinde (tools/list) yalnız anahtarın yetkisine giren araçlar görünür; yetkisiz araç çağrısı "bulunamadı" alır.
     * handle() yetkiyi yine denetler (ikinci kat). Anahtarsız bağlamda hiçbir araç kaydolmaz.
     */
    public function shouldRegister(): bool
    {
        $key = request()->attributes->get('ai_key');

        return $key instanceof AiKey && $key->hasScope($this->scope);
    }

    final public function handle(Request $request): Response|ResponseFactory
    {
        $key = request()->attributes->get('ai_key');
        if (! $key instanceof AiKey) {
            return Response::error('Kimlik doğrulanmadı.');
        }
        if (! $key->hasScope($this->scope)) {
            $this->audit($key, 'denied', ['scope' => $this->scope]);

            return Response::error("Bu anahtarın '{$this->scope}' yetkisi yok. Panelde anahtarın yetkilerini düzenleyin.");
        }
        try {
            $out = $this->run($request, $key);
            $this->audit($key, 'ok', $this->ozet($request));

            return $out;
        } catch (ValidationException $e) {
            $this->audit($key, 'invalid', $this->ozet($request));

            return Response::error(collect($e->errors())->flatten()->implode(' '));
        } catch (ModelNotFoundException) {
            $this->audit($key, 'not_found', $this->ozet($request));

            return Response::error('Kayıt bulunamadı ya da bu anahtarın erişimi yok.');
        }
    }

    /** Anahtar sahibinin projeleri (zamanlı görevlerle aynı sahiplik) ∩ anahtarın proje sınırı */
    protected function projects(AiKey $key): Builder
    {
        $q = app(RunnerPresence::class)->projectsQuery($key->user);
        if (! empty($key->project_ids)) {
            $q->whereIn('id', $key->project_ids);
        }

        return $q;
    }

    protected function project(AiKey $key, mixed $id): Project
    {
        return $this->projects($key)->whereKey((int) $id)->firstOrFail();
    }

    /** Denetim kaydı için argüman özeti: uzun metin kısaltılır, sır taşıyabilecek alan yazılmaz */
    private function ozet(Request $request): array
    {
        return collect($request->all())
            ->except(['token', 'api_key', 'secret', 'password'])
            ->map(fn ($v) => is_string($v) ? mb_strimwidth($v, 0, 200, '…') : $v)
            ->all();
    }

    private function audit(AiKey $key, string $outcome, array $detail): void
    {
        AiAuditLog::create(['ai_key_id' => $key->id, 'user_id' => $key->user_id, 'tool' => $this->name(), 'outcome' => $outcome, 'detail' => $detail]);
    }
}
