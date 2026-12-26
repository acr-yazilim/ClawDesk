<?php

namespace App\Services\Projects;

use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Proje açma — TEK YER. Panel (AdminApiController::createProject) ve yapay zekâ anahtarı (MCP create_project) aynı
 * kuralla açar. TOCTOU koruması: limit kontrolü + oluşturma tek transaction + kullanıcı satır kilidi; eşzamanlı
 * isteklerle ücretsiz limitin (1 proje) aşılmasını engeller.
 */
class ProjectCreator
{
    public const LIMIT_MESAJI = 'Ücretsiz planda en fazla 1 proje oluşturabilirsiniz. Sınırsız proje için abonelik planına geçin.';

    /** @throws ProjectLimitException */
    public function create(User $user, string $name): Project
    {
        return DB::transaction(function () use ($user, $name) {
            $locked = User::where('id', $user->id)->lockForUpdate()->first();

            if (! $locked->hasActiveSubscription() && $locked->projects()->count() >= 1) {
                throw new ProjectLimitException(self::LIMIT_MESAJI);
            }

            return Project::create([
                'name' => $name,
                'client_key' => Str::random(32),
                'api_key' => Str::random(64),
                'requires_approval' => false,
                'created_by' => $locked->id,
            ]);
        });
    }
}
