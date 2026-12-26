<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Bir ajan oturumunun bir turu (istem → cevap) — docs/IS-SURESI.md bölüm 7. Yalnız App\Services\AgentSessions\AgentEvents
 * açar ve kapatır; süreyi App\Services\WorkTime::recordTurn yazar. Kapanan tur bir daha açılmaz.
 */
class AgentTurn extends Model
{
    public const OPEN = 'open';

    public const CLOSED = 'closed';

    /** Tur sonu olayı gelmeden kapandı: süre ölçülür ama faturalanmaz. */
    public const UNCERTAIN = 'uncertain';

    protected $fillable = [
        'user_id', 'project_id', 'agent', 'session_id', 'turn_id', 'status', 'closed_by', 'started_at', 'last_event_at',
        'ended_at', 'active_seconds', 'idle_seconds', 'event_count', 'segments',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'last_event_at' => 'datetime',
        'ended_at' => 'datetime',
        'active_seconds' => 'integer',
        'idle_seconds' => 'integer',
        'event_count' => 'integer',
        'segments' => 'array',
    ];
}
