<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Bir runner'ın bir işi aldığı deneme (docs/IS-KIRASI.md 3.2–3.3).
 *
 * İşe özel geçici İŞ ANAHTARI (dpa_…) yalnız claim yanıtında bir kez verilir; burada
 * yalnız sha256 özeti durur. Anahtar kira canlıyken ve yalnız bu denemenin işi için
 * yazma yetkisi taşır.
 */
class TodoAttempt extends Model
{
    public const KEY_PREFIX = 'dpa_';

    public const ACTIVE = 'active';

    public const RELEASED = 'released';

    public const EXPIRED = 'expired';

    public const KIND_WORK = 'work';

    public const KIND_DECISION = 'decision';

    /** Salt-okur süre tahmini turu (docs/IS-SURESI.md bölüm 6; runner 1.3.10+). */
    public const KIND_ESTIMATE = 'estimate';

    /**
     * Aşama ve kabul edilmiş tahmin deneme AÇILIRKEN sabitlenir (faturalanır mı sonradan değişmez):
     * phase work | estimate; todo_estimate_id = o an kabul edilmiş tahmin (paket portalı).
     */
    protected $fillable = [
        'todo_id', 'project_id', 'runner_uid', 'kind', 'phase', 'todo_estimate_id', 'key_hash', 'generation', 'request_id',
        'status', 'lease_expires_at', 'ended_at', 'end_reason',
    ];

    protected $casts = [
        'lease_expires_at' => 'datetime',
        'ended_at' => 'datetime',
        'generation' => 'integer',
    ];

    public function todo()
    {
        return $this->belongsTo(Todo::class);
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public static function hashKey(string $key): string
    {
        return hash('sha256', $key);
    }

    public static function isAttemptKey(?string $key): bool
    {
        return is_string($key) && str_starts_with($key, self::KEY_PREFIX);
    }

    /** Kira canlı mı (durum aktif ve süresi dolmamış). */
    public function isLive(): bool
    {
        return $this->status === self::ACTIVE && $this->lease_expires_at && $this->lease_expires_at->isFuture();
    }

    /** Bir işin canlı kirası (yoksa null). */
    public static function liveFor(int $todoId): ?self
    {
        return static::query()
            ->where('todo_id', $todoId)
            ->where('status', self::ACTIVE)
            ->where('lease_expires_at', '>', now())
            ->latest('id')
            ->first();
    }
}
