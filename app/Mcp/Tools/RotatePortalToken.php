<?php

namespace App\Mcp\Tools;

use App\Models\AiKey;
use App\Models\ClientPortal;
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
 * Portalın kendi anahtarını değiştirir (docs/PORTAL-WIDGET.md; merkez gizli sayfası, 27.10.2026). Eski portal bağlantısı ve
 * gömme adresi hemen çalışmaz; portal, talepleri, geçmişi, Telegram bağı ve kişilere verilmiş kısa erişimler aynı kalır.
 * Merkez gizli sayfayı yenileyince ya da kapatınca portalı kapatmaz, anahtarını değiştirir.
 */
#[Name('rotate_portal_token')]
#[Description('Replaces an open portal\'s own secret link: the old portal_url and embed_url stop working at once. The portal, its requests, history, Telegram link and short-lived person accesses stay. Only for portals opened with create_portal; panel portals are managed in the panel. Returns the new portal_url and embed_url (secret). Requires scope portals.write.')]
#[IsReadOnly(false)] #[IsDestructive(true)] #[IsIdempotent(false)] #[IsOpenWorld(false)]
class RotatePortalToken extends ClawTool
{
    protected string $scope = 'portals.write';

    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $v = $request->validate(['portal_id' => 'required|integer']);
        $portal = ClientPortal::query()->whereIn('project_id', $this->projects($key)->select('id'))->find((int) $v['portal_id']);
        if ($portal === null) {
            return Response::error('Portal bulunamadı.');
        }
        if (! $portal->is_active) {
            return Response::error('Portal kapalı; anahtarı değiştirilmez. Yeni portal için create_portal kullanın.');
        }
        // Panelden açılan portalın anahtarı yapay zekâ anahtarına verilmez (Astra 15.11.2026): sahip o portalda otomatik
        // onayı açabilir; anahtarı öğrenen ajan sahibin öneri/onay kapısını atlayıp onaylı iş açardı.
        if ($portal->created_via !== 'mcp' || $portal->auto_approve) {
            return Response::error('Bu portal panelden açılmış; anahtarı yalnız panelden yönetilir.');
        }
        $portal->forceFill(['token' => 'ppk_' . bin2hex(random_bytes(16))])->save();

        return Response::structured(CreatePortal::cikti($portal->project, $portal, false) + ['rotated' => true]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'portal_id' => $schema->integer()->description('Open portal id.')->required(),
        ];
    }
}
