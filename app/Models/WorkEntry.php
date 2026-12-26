<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Sayılan çalışma süresinin değişmez kaydı (docs/IS-SURESI.md). Yalnız App\Services\WorkTime yazar; satır sonradan
 * güncellenmez. Proje, portal, başlık ve ay yazıldığı anda dondurulur.
 */
class WorkEntry extends Model
{
    public const SOURCE_RELEASED = 'released';

    public const SOURCE_LAST_SIGNAL = 'last_signal';

    /** Asıl iş (faturalanır) · tahmin turu (faturalanmaz). */
    public const PHASE_WORK = 'work';

    public const PHASE_ESTIMATE = 'estimate';

    /** Oturum turu tur sonu olayı gelmeden kapandı: süre görünür, faturalanmaz (bölüm 7). */
    public const PHASE_UNCERTAIN = 'uncertain';

    /** Kaydı üreten ajan (bölüm 7): runner kira denemesi · doğrudan Claude Code oturumu · Codex oturumu. */
    public const AGENT_RUNNER = 'runner';

    public const AGENT_CLAUDE = 'claude_oturum';

    public const AGENT_CODEX = 'codex';

    public const SESSION_AGENTS = [self::AGENT_CLAUDE, self::AGENT_CODEX];

    /** Elle (geçmiş) kayıt: kanca kurulmadan önceki süre, sahibin onayıyla bir kez yazılır (bölüm 7). */
    public const AGENT_MANUAL = 'elle';

    public const SOURCE_MANUAL = 'manual';

    /** Oturum turu kaydının kaynağı: tur sonu olayı ile kapandı. */
    public const SOURCE_TURN_END = 'turn_end';

    protected $fillable = [
        'project_id', 'portal_id', 'todo_id', 'todo_attempt_id', 'todo_estimate_id', 'title', 'period',
        'started_at', 'ended_at', 'seconds', 'billable_seconds', 'over_seconds', 'source', 'phase', 'agent', 'agent_turn_id', 'note',
        'recorded_by', 'manual_key',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'seconds' => 'integer',
        'billable_seconds' => 'integer',
        'over_seconds' => 'integer',
    ];

    /** Runner (kira denemesi) kayıtları. Paket faturası, portal ve panel süreleri YALNIZ bunu okur (bölüm 7). */
    public function scopeRunner($query)
    {
        return $query->where('agent', self::AGENT_RUNNER);
    }

    public function todo()
    {
        return $this->belongsTo(Todo::class);
    }
}
