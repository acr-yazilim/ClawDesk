<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * İstem işi (docs/ISTEM-ISI.md): araçsız, tek turlu model çağrısı. Yazan ve okuyan tek yer
 * App\Services\PromptJobs\PromptJobService.
 *
 * Durumlar: queued → running → completed (model bitirdi) → acknowledged (istemci aldı). Yan durumlar: failed, expired,
 * cancelled. İçerik (system, message, result) şifreli sütundadır ve saklama süresi dolunca NULL olur (purged_at).
 */
class PromptJob extends Model
{
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const COMPLETED = 'completed';

    public const ACKNOWLEDGED = 'acknowledged';

    public const FAILED = 'failed';

    public const EXPIRED = 'expired';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [
        self::QUEUED, self::RUNNING, self::COMPLETED, self::ACKNOWLEDGED, self::FAILED, self::EXPIRED, self::CANCELLED,
    ];

    /** "Bekleyen" iş: proje sınırı ve kuyruk uyarısı bunları sayar. */
    public const PENDING_STATUSES = [self::QUEUED, self::RUNNING];

    /** İstemcinin "aldım" bildirimi. */
    public const ACK_OUTCOMES = ['uygulandi', 'reddedildi'];

    protected $fillable = [
        'project_id', 'ai_key_id', 'idempotency_key', 'type', 'model', 'effort', 'output', 'system', 'message',
        'content_hash', 'status', 'available_at', 'expires_at', 'claims_count', 'model_failures', 'last_error_class',
        'result', 'result_hash', 'result_meta', 'completed_at', 'ack_outcome', 'ack_note', 'acknowledged_at', 'purged_at',
    ];

    /** İçerik ve özetler hiçbir toplu yanıta kazara girmez; yanıtlar alan alan kurulur. */
    protected $hidden = ['system', 'message', 'result', 'content_hash', 'result_hash'];

    protected $casts = [
        // Şifreleme disk ve veritabanı yedeğini korur; Claw uygulamasının kendisinden gizlemez (docs/ISTEM-ISI.md 3.3)
        'system' => 'encrypted',
        'message' => 'encrypted',
        'result' => 'encrypted',
        'result_meta' => 'array',
        'available_at' => 'datetime',
        'expires_at' => 'datetime',
        'completed_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'purged_at' => 'datetime',
        'claims_count' => 'integer',
        'model_failures' => 'integer',
    ];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function key()
    {
        return $this->belongsTo(AiKey::class, 'ai_key_id');
    }

    public function attempts()
    {
        return $this->hasMany(PromptJobAttempt::class);
    }
}
