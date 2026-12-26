<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Bir runner'ın bir istem işini aldığı deneme (docs/ISTEM-ISI.md 3.4).
 *
 * İşe özel geçici İSTEM İŞ ANAHTARI (dpi_…) yalnız claim yanıtında bir kez verilir; burada yalnız sha256 özeti durur.
 * Anahtar yalnız kendi denemesinin yenileme, bırakma ve sonuç uçlarına girer; todo API'sinde geçmez.
 */
class PromptJobAttempt extends Model
{
    public const KEY_PREFIX = 'dpi_';

    /** Anahtar biçimi: dpi_ + 48 küçük onaltılık hane (24 rastgele bayt). */
    public const KEY_PATTERN = '/^dpi_[a-f0-9]{48}\z/';

    public const ACTIVE = 'active';

    public const RELEASED = 'released';

    public const EXPIRED = 'expired';

    public const COMPLETED = 'completed';

    /** Runner'ın bırakma nedenleri (POST /api/dev/attempts/release). */
    public const RELEASE_REASONS = ['auth_or_quota', 'model_error', 'invalid_output', 'bad_job', 'cancelled', 'runner_stopped'];

    /** Model hatası sayılan nedenler: iş gecikmeyle sıraya döner, sınır dolunca failed. */
    public const MODEL_FAILURE_REASONS = ['model_error', 'invalid_output', 'attempt_too_long'];

    protected $fillable = [
        'prompt_job_id', 'project_id', 'runner_uid', 'engine', 'runner_version', 'key_hash', 'generation', 'request_id',
        'status', 'lease_expires_at', 'started_at', 'ended_at', 'end_reason',
    ];

    protected $hidden = ['key_hash'];

    protected $casts = [
        'lease_expires_at' => 'datetime',
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'generation' => 'integer',
    ];

    public function job()
    {
        return $this->belongsTo(PromptJob::class, 'prompt_job_id');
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
        return is_string($key) && preg_match(self::KEY_PATTERN, $key) === 1;
    }

    /** Bir denemenin en uzun süresi (dakika); kira yenilense bile aşılmaz. */
    public static function maxMinutes(): int
    {
        return max(1, (int) config('istem_isleri.max_attempt_minutes', 20));
    }

    /** Denemenin son zamanı: başlangıç + en uzun süre (mutlak sınır; docs/ISTEM-ISI.md 3.6 madde 6). */
    public function deadline(): ?Carbon
    {
        return $this->started_at?->copy()->addMinutes(self::maxMinutes());
    }

    /** Son zaman geçti mi? */
    public function pastDeadline(?Carbon $now = null): bool
    {
        $deadline = $this->deadline();

        return $deadline !== null && $deadline->lte($now ?? now());
    }

    /** Kira canlı mı: durum aktif, kira süresi dolmamış ve son zaman geçmemiş. */
    public function isLive(?Carbon $now = null): bool
    {
        $now ??= now();

        return $this->status === self::ACTIVE && $this->lease_expires_at && $this->lease_expires_at->gt($now)
            && ! $this->pastDeadline($now);
    }
}
