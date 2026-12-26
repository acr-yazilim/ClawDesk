<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Bir işin süre tahmini (docs/IS-SURESI.md bölüm 6). Yalnız App\Services\Estimates\EstimateService yazar.
 * Geçmiş silinmez: yeni tahmin eskisini `superseded` yapar. Faturada geçerli olan, kabul edilmiş (`accepted`) son tahmindir.
 */
class TodoEstimate extends Model
{
    public const PROPOSED = 'proposed';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const SUPERSEDED = 'superseded';

    public const SOURCE_AGENT = 'agent';

    public const SOURCE_OWNER = 'owner';

    protected $fillable = [
        'project_id', 'portal_id', 'todo_id', 'todo_attempt_id', 'seconds', 'summary', 'source', 'created_by',
        'status', 'decision_version', 'overrun_notified_seconds', 'decided_at', 'decided_via',
    ];

    protected $casts = [
        'seconds' => 'integer',
        'decision_version' => 'integer',
        'overrun_notified_seconds' => 'integer',
        'decided_at' => 'datetime',
    ];

    public function todo()
    {
        return $this->belongsTo(Todo::class);
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    /** Tavan: bu saniyeye kadar ölçülen süre kendiliğinden faturalanır (tahmin × (1 + tolerans)). */
    public function capSeconds(): int
    {
        return (int) ceil($this->seconds * (1 + max(0.0, (float) config('is_suresi.tolerans', 0.5))));
    }
}
