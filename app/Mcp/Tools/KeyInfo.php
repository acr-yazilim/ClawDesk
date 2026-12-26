<?php

namespace App\Mcp\Tools;

use App\Models\AiKey;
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
 * Key metadata: owner, scopes, expiration, and optional project restriction.
 * Claw anahtarını bağlamadan önce bununla doğrular (merkez config/urunler.php → claw.merkez.hesap_araci). Anahtarın
 * kendisi ve e-posta dönmez.
 */
#[Name('key_info')]
#[Description('Returns who this key belongs to (account id and name), its scopes, expiry and project limit. The key itself and the e-mail are never returned. Read-only.')]
#[IsReadOnly] #[IsIdempotent] #[IsOpenWorld(false)]
class KeyInfo extends ClawTool
{
    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        return Response::structured([
            'kisi' => ['id' => $key->user_id, 'ad' => (string) $key->user->name],
            'anahtar' => [
                'ad' => $key->name, 'onek' => $key->prefix, 'yetkiler' => array_values((array) $key->scopes),
                'bitis_utc' => $key->expires_at?->utc()->toIso8601String(), 'projeler' => $key->project_ids,
            ],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
