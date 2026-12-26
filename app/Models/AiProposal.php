<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Yapay zekâ önerisi: runner'ı harekete geçirecek yazma (iş ya da zamanlı görev). Sahibi onaylayınca uygulanır;
 * onay içerik özetine bağlıdır, tek kullanımlık ve sürelidir (App\Services\Ai\AiProposalService).
 */
class AiProposal extends Model
{
    public const KIND_TODO = 'todo';
    public const KIND_SCHEDULE = 'schedule';

    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const EXPIRED = 'expired';
    public const FAILED = 'failed';

    protected $fillable = [
        'user_id', 'ai_key_id', 'project_id', 'kind', 'payload', 'content_hash', 'idempotency_key', 'status',
        'expires_at', 'notified_at', 'decided_at', 'decided_via', 'result_type', 'result_id', 'error',
    ];

    protected $casts = [
        'payload' => 'array',
        'expires_at' => 'datetime',
        'notified_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function key(): BelongsTo
    {
        return $this->belongsTo(AiKey::class, 'ai_key_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** İçerik özeti: tür + proje + yükün anahtarları sıralı JSON'u */
    public static function hashFor(string $kind, int $projectId, array $payload): string
    {
        $sirala = function (array $a) use (&$sirala): array {
            ksort($a);
            foreach ($a as $k => $v) {
                if (is_array($v)) {
                    $a[$k] = $sirala($v);
                }
            }

            return $a;
        };

        return hash('sha256', json_encode([$kind, $projectId, $sirala($payload)], JSON_UNESCAPED_UNICODE));
    }

    public function contentIntact(): bool
    {
        return hash_equals($this->content_hash, self::hashFor($this->kind, (int) $this->project_id, $this->payload ?? []));
    }
}
