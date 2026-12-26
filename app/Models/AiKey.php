<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Yapay zekâ anahtarı (dak_…): bir kullanıcının adına MCP araçlarını çağırır. Anahtar bir kez gösterilir, yalnız
 * SHA-256 özeti saklanır. Yetkiler (scopes) seçilir; varsayılan yalnız okuma. İsteğe bağlı proje sınırı.
 */
class AiKey extends Model
{
    public const PREFIX = 'dak_';

    /** Yetkiler — açıklamaları panel ve docs/MCP.md ile aynı */
    public const SCOPES = [
        'read' => 'Read projects, todos, schedules, and proposals',
        'projects.write' => 'Create new projects (project API keys are never returned)',
        'reminders.write' => 'Create one-time reminders (Telegram message only; runner does not run)',
        'schedules.pause' => 'Pause scheduled tasks',
        'proposals.create' => 'Propose todos, runner jobs, and recurring schedules (active only after owner approval)',
        'portals.write' => 'Open and close client portals (embeddable request boxes); requests require owner approval',
        'worktime.write' => 'Session time hook: record Claude Code and Codex session turn events',
        'prompt_jobs' => 'Prompt jobs: create isolated no-tool model calls, read results, and acknowledge (prompt projects only)',
    ];

    protected $fillable = ['user_id', 'name', 'token_hash', 'prefix', 'scopes', 'project_ids', 'last_used_at', 'expires_at', 'revoked_at'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'scopes' => 'array',
        'project_ids' => 'array',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function hashOf(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Yeni anahtar. Dönüş: [kayıt, düz anahtar] — düz anahtar YALNIZ burada vardır.
     *
     * @param  array<int, string>  $scopes
     * @param  array<int, int>|null  $projectIds
     */
    public static function issue(User $user, string $name, array $scopes, ?array $projectIds = null, ?Carbon $expiresAt = null): array
    {
        $scopes = array_values(array_unique(array_intersect($scopes, array_keys(self::SCOPES))));
        if ($scopes === []) {
            $scopes = ['read'];
        }
        $token = self::PREFIX.Str::random(48);
        $key = self::create([
            'user_id' => $user->id,
            'name' => trim($name),
            'token_hash' => self::hashOf($token),
            'prefix' => substr($token, 0, 10),
            'scopes' => $scopes,
            'project_ids' => $projectIds ? array_values(array_map('intval', $projectIds)) : null,
            'expires_at' => $expiresAt,
        ]);

        return [$key, $token];
    }

    /** Etkin anahtar (iptal edilmemiş, süresi dolmamış) ya da null */
    public static function findActive(string $token, ?Carbon $now = null): ?self
    {
        if (! str_starts_with($token, self::PREFIX) || strlen($token) < 20) {
            return null;
        }
        $key = self::with('user')->where('token_hash', self::hashOf($token))->first();

        return $key && $key->isActive($now) ? $key : null;
    }

    public function isActive(?Carbon $now = null): bool
    {
        $now ??= now();

        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->gt($now));
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }

    /** Proje sınırı yoksa bütün (sahibinin) projeleri */
    public function allowsProject(int $projectId): bool
    {
        return empty($this->project_ids) || in_array($projectId, $this->project_ids, true);
    }

    /** Son kullanım damgası (dakikada en çok bir yazma) */
    public function touchUsage(?Carbon $now = null): void
    {
        $now ??= now();
        if ($this->last_used_at === null || $this->last_used_at->lt($now->copy()->subMinute())) {
            $this->forceFill(['last_used_at' => $now])->saveQuietly();
        }
    }
}
