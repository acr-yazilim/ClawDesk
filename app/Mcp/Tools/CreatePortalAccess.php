<?php

namespace App\Mcp\Tools;

use App\Models\AiKey;
use App\Models\ClientPortal;
use App\Models\ClientPortalAccess;
use App\Models\ClientPortalAccessRevocation;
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

/**
 * Portala kişiye bağlı kısa erişim üretir (docs/PORTAL-WIDGET.md "Kısa erişim"; merkez Ofisim, 27.10.2026). Erişim yalnız
 * açık ve izinli kökenli portalda, anahtarın kapsamındaki projede açılır; kapatılmış kişi kimliğine (revoke_portal_access)
 * yeni erişim verilmez. Anahtar bir kez döner, yalnız özeti saklanır. Kısa erişim talep listesi, talep yazma ve karar içindir;
 * Telegram bağlayamaz.
 */
#[Name('create_portal_access')]
#[Description('Issues a short-lived, person-bound access to an open client portal and returns its embed_url (secret; valid until expires_at). person_ref is your system\'s opaque id for that person (letters, digits, : . _ -; no name or e-mail). A person_ref closed with revoke_portal_access cannot get new access. ttl_minutes 5–480, default 120. The access can list, write and answer decisions; it cannot manage Telegram. Requires scope portals.write.')]
#[IsReadOnly(false)] #[IsDestructive(false)] #[IsIdempotent(false)] #[IsOpenWorld(false)]
class CreatePortalAccess extends ClawTool
{
    protected string $scope = 'portals.write';

    public const KIMLIK_DESENI = '/^[A-Za-z0-9:._-]{1,120}$/';

    public const VARSAYILAN_DAKIKA = 120;

    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $v = $request->validate([
            'portal_id' => 'required|integer',
            'person_ref' => ['required', 'string', 'max:120', 'regex:' . self::KIMLIK_DESENI],
            'ttl_minutes' => 'nullable|integer|min:5|max:480',
        ]);
        $portal = ClientPortal::query()->whereIn('project_id', $this->projects($key)->select('id'))->find((int) $v['portal_id']);
        if ($portal === null) {
            return Response::error('Portal bulunamadı.');
        }
        if (! $portal->is_active) {
            return Response::error('Portal kapalı; kısa erişim açılmaz.');
        }
        if ($portal->izinliKokenler() === []) {
            return Response::error('Portalın izinli kökeni yok; gömülemez.');
        }
        if (self::kapaliMi($key, $v['person_ref'])) {
            return Response::error('Bu kişi kimliğinin erişimi kapatılmış. Kişi yeniden bağlandıysa yeni bir person_ref verin.');
        }

        $belirtec = ClientPortalAccess::ONEK . bin2hex(random_bytes(20));
        $erisim = ClientPortalAccess::create([
            'portal_id' => $portal->id,
            'token_hash' => ClientPortalAccess::ozet($belirtec),
            'person_ref' => $v['person_ref'],
            'ai_key_id' => $key->id,
            'expires_at' => now()->addMinutes((int) ($v['ttl_minutes'] ?? self::VARSAYILAN_DAKIKA)),
        ]);
        // Yarış: aynı anda kapatma geldiyse (önce iptal kaydı yazılır, sonra etkin erişimler kapanır) bu erişim de kapanır.
        if (self::kapaliMi($key, $v['person_ref'])) {
            $erisim->forceFill(['revoked_at' => now()])->save();

            return Response::error('Bu kişi kimliğinin erişimi kapatılmış. Kişi yeniden bağlandıysa yeni bir person_ref verin.');
        }
        $kok = rtrim((string) config('app.url'), '/');

        return Response::structured([
            'access_id' => $erisim->id,
            'portal_id' => $portal->id,
            'person_ref' => $erisim->person_ref,
            'expires_at' => $erisim->expires_at->toIso8601String(),
            'embed_url' => "{$kok}/embed/portal/{$portal->project->client_key}/{$belirtec}",
            'note' => 'Bağlantı gizlidir ve süreyle sınırlıdır; yalnız bu kişiye gösterin. Süre dolunca yenisini isteyin.',
        ]);
    }

    private static function kapaliMi(AiKey $key, string $kimlik): bool
    {
        return ClientPortalAccessRevocation::query()->where('user_id', $key->user_id)->where('person_ref', $kimlik)->exists();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'portal_id' => $schema->integer()->description('Open portal id (create_portal / list_portals).')->required(),
            'person_ref' => $schema->string()->description('Your opaque id for the person, e.g. "acr:yetkili:12:1761500000". No name or e-mail.')->required(),
            'ttl_minutes' => $schema->integer()->description('Validity in minutes, 5–480. Default 120.'),
        ];
    }
}
