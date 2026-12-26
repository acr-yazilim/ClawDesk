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
 * Müşteri portalını kapatır (docs/PORTAL-WIDGET.md). Silmez: işler portala bağlı kalır, onay kapısı onları yine müşteri
 * talebi sayar. Kapalı portalın sayfası, gömme sayfası ve API'si açılmaz.
 */
#[Name('close_portal')]
#[Description('Closes a client portal: its page, embed and API stop working; its requests are kept and still need the owner\'s approval. Use it when a client link leaked or the client left. Requires scope portals.write.')]
#[IsReadOnly(false)] #[IsDestructive(true)] #[IsIdempotent(true)] #[IsOpenWorld(false)]
class ClosePortal extends ClawTool
{
    protected string $scope = 'portals.write';

    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $v = $request->validate(['portal_id' => 'required|integer']);
        $portal = ClientPortal::query()->whereIn('project_id', $this->projects($key)->select('id'))->findOrFail((int) $v['portal_id']);
        $portal->forceFill(['is_active' => false])->save();

        return Response::structured(['portal_id' => $portal->id, 'active' => false, 'note' => 'Portal kapandı; işleri ve geçmişi duruyor.']);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['portal_id' => $schema->integer()->description('Portal id (list_portals).')->required()];
    }
}
