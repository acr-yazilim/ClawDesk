<?php

namespace App\Mcp\Tools;

use App\Models\AiKey;
use App\Models\ClientPortal;
use App\Models\Project;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\UniqueConstraintViolationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Müşteri portalı açar (gömülebilir istek kutusu; docs/PORTAL-WIDGET.md, 26.10.2026). Kurallar sabittir, çağıran
 * değiştiremez: portalın talepleri yalnız sahibinin panel onayıyla işlenir (human_approval; ajan onaylayamaz) ve ajan
 * yorumları müşteriye gitmez (show_comments=false). external_ref verilirse çağrı tekrarlanabilir: aynı kayıt aynı
 * portalı döndürür (merkezin tekrar denemesi ikinci portal açmaz). notify_owner=false (27.10.2026; merkezin deneme portalı):
 * yeni talep ve verilen karar sahibine bildirilmez; talep yine onay bekler. Aynı kayıtla dönen portalın ayarı değişmez.
 * estimate_required=true (28.10.2026; merkezin paket müşterisi, docs/IS-SURESI.md bölüm 6): iş önce salt-okur tahmin
 * turundan geçer, müşteri tahmini kabul edince başlar.
 */
#[Name('create_portal')]
#[Description('Opens a client portal (a request box another website can embed in an iframe) for one of the key owner\'s projects. Requests written there always wait for the owner\'s own approval in the panel (agents cannot approve them) and agent comments are not shown to the client. allowed_origins: the sites that may embed it (https://domain, no path). With external_ref the call is idempotent: the same ref returns the same portal (its settings do not change). notify_owner=false: new requests and decisions on this portal are not sent to the owner\'s Telegram (for test portals); default true. estimate_required=true (monthly hour package): each request first gets a read-only time estimate that the client accepts before work starts; default false. Returns portal_url and embed_url — secret links, give them only to that client. Requires scope portals.write.')]
#[IsReadOnly(false)] #[IsDestructive(false)] #[IsIdempotent(true)] #[IsOpenWorld(false)]
class CreatePortal extends ClawTool
{
    protected string $scope = 'portals.write';

    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $v = $request->validate([
            'project_id' => 'required|integer',
            'name' => 'required|string|max:100',
            'allowed_origins' => 'required|array|min:1|max:5',
            'allowed_origins.*' => ['required', 'string', 'max:200', function (string $alan, mixed $deger, \Closure $hata) {
                if (! ClientPortal::kokenGecerliMi($deger)) {
                    $hata('Geçersiz köken: ' . (is_string($deger) ? $deger : '?') . '. Biçim: https://alan.adi (yol ve eğik çizgi yok).');
                }
            }],
            'external_ref' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9:._-]+$/'],
            'notify_owner' => 'sometimes|boolean',
            'estimate_required' => 'sometimes|boolean',
        ]);
        $project = $this->project($key, $v['project_id']);
        // İstem projesinde todo ve portal yoktur (docs/ISTEM-ISI.md 3.1)
        if ($project->isPromptProject()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['project_id' => 'İstem projesinde müşteri portalı açılmaz.']);
        }
        $ref = $v['external_ref'] ?? null;

        $portal = $ref !== null ? $project->portals()->where('external_ref', $ref)->first() : null;
        $yeni = $portal === null;
        if ($yeni) {
            try {
                $portal = $project->portals()->create([
                    'name' => trim($v['name']),
                    'is_active' => true,
                    'human_approval' => true,
                    'show_comments' => false,
                    'allowed_origins' => array_values(array_unique($v['allowed_origins'])),
                    'created_via' => 'mcp',
                    'external_ref' => $ref,
                    'notify_owner' => (bool) ($v['notify_owner'] ?? true),
                    'estimate_required' => (bool) ($v['estimate_required'] ?? false),
                ]);
            } catch (UniqueConstraintViolationException) {
                // Aynı kayıtla eşzamanlı ikinci çağrı: ilkinin açtığı portal döner.
                $portal = $project->portals()->where('external_ref', $ref)->firstOrFail();
                $yeni = false;
            }
        }
        if (! $portal->is_active) {
            return Response::error('Bu external_ref ile açılmış portal kapatılmış. Yeni bir portal için başka bir external_ref verin.');
        }
        // Var olan portal yalnız yapay zekâ anahtarıyla açılmışsa döner (bağlantı sırrı ajana verilir). Panel portalı ya da
        // otomatik onaylı portal bağlantısını vermez: sahibin öneri/onay kapısı atlanmasın (Astra 15.11.2026).
        if (! $yeni && ($portal->created_via !== 'mcp' || $portal->auto_approve)) {
            return Response::error('Bu external_ref panelde yönetilen bir portala ait; bağlantısı yalnız panelden alınır.');
        }

        return Response::structured(self::cikti($project, $portal, $yeni));
    }

    /** Portalın çıktısı (bağlantılar sırdır: yalnız portalı açan ya da aynı kaydı yeniden isteyen sahibe döner). */
    public static function cikti(Project $project, ClientPortal $portal, bool $yeni): array
    {
        $kok = rtrim((string) config('app.url'), '/');

        return [
            'portal_id' => $portal->id, 'project_id' => $project->id, 'name' => $portal->name, 'new' => $yeni,
            'human_approval' => (bool) $portal->human_approval, 'show_comments' => (bool) $portal->show_comments,
            'notify_owner' => (bool) ($portal->notify_owner ?? true),
            'estimate_required' => (bool) $portal->estimate_required,
            'allowed_origins' => $portal->izinliKokenler(), 'external_ref' => $portal->external_ref,
            'portal_url' => "{$kok}/portal/{$project->client_key}/p/{$portal->token}",
            'embed_url' => "{$kok}/embed/portal/{$project->client_key}/{$portal->token}",
            'note' => 'Bağlantılar gizlidir; yalnız bu müşteriye verin. Talepler panelde sizin onayınızı bekler.',
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->description('Project id (list_projects).')->required(),
            'name' => $schema->string()->description('Portal name shown to the client, e.g. the client company.')->required(),
            'allowed_origins' => $schema->array()->items($schema->string())->description('Websites allowed to embed the portal, e.g. ["https://example.com"]. 1–5 items, https, no path.')->required(),
            'external_ref' => $schema->string()->description('Optional id from the calling system (letters, digits, : . _ -; max 64). Same ref returns the same portal.'),
            'notify_owner' => $schema->boolean()->description('Send new requests and decisions on this portal to the owner\'s Telegram. Default true; false for test portals.'),
            'estimate_required' => $schema->boolean()->description('Monthly hour package portal: every request first gets a read-only time estimate the client must accept. Default false.'),
        ];
    }
}
