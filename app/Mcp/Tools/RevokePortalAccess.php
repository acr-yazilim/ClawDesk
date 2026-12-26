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
 * Bir kişi kimliğinin bütün kısa erişimlerini kapatır (docs/PORTAL-WIDGET.md "Kısa erişim"). Önce kalıcı iptal kaydı yazılır,
 * sonra anahtarın kapsamındaki portallarda etkin erişimler kapanır: aynı anda üretilen bir erişim de kendini kapatır
 * (create_portal_access üretimden sonra iptal kaydına yeniden bakar). Tekrar çağrılabilir.
 */
#[Name('revoke_portal_access')]
#[Description('Closes every short-lived access of a person_ref on the key owner\'s portals and blocks that person_ref from getting new access. Idempotent. Use it when the person loses the right (unlinked, left the company). Requires scope portals.write.')]
#[IsReadOnly(false)] #[IsDestructive(true)] #[IsIdempotent(true)] #[IsOpenWorld(false)]
class RevokePortalAccess extends ClawTool
{
    protected string $scope = 'portals.write';

    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $v = $request->validate(['person_ref' => ['required', 'string', 'max:120', 'regex:' . CreatePortalAccess::KIMLIK_DESENI]]);
        ClientPortalAccessRevocation::query()->firstOrCreate(['user_id' => $key->user_id, 'person_ref' => $v['person_ref']], ['ai_key_id' => $key->id]);
        $sayi = ClientPortalAccess::query()->whereNull('revoked_at')->where('person_ref', $v['person_ref'])
            ->whereIn('portal_id', ClientPortal::query()->whereIn('project_id', $this->projects($key)->select('id'))->select('id'))
            ->update(['revoked_at' => now(), 'updated_at' => now()]);

        return Response::structured(['person_ref' => $v['person_ref'], 'revoked' => $sayi,
            'note' => 'Bu kişi kimliğinin erişimleri kapandı; bu kimliğe yeni erişim verilmez.']);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'person_ref' => $schema->string()->description('The person_ref given to create_portal_access.')->required(),
        ];
    }
}
