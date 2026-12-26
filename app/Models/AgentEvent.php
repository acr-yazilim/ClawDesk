<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Oturum kancasından gelen olay (docs/IS-SURESI.md bölüm 7). Tekil: kullanıcı + ajan + oturum + olay kimliği. Satır
 * sonradan değişmez; `effect` olayın tura etkisini yazar (applied · late: tur kapanmıştı · rejected).
 */
class AgentEvent extends Model
{
    public const KINDS = ['turn_start', 'activity', 'turn_end', 'session_end'];

    protected $fillable = [
        'user_id', 'ai_key_id', 'project_id', 'agent_turn_id', 'agent', 'session_id', 'turn_id', 'event_id', 'kind',
        'occurred_at', 'effect',
    ];

    protected $casts = ['occurred_at' => 'datetime'];
}
