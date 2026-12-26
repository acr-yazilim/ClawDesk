<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Zamanlı görev tanımı (docs/ZAMANLI-YONETIM.md).
 *
 * İki tür:
 *   reminder — zamanı gelince sahibine yalnız Telegram hatırlatması gider;
 *              yapay zekâ çalışmaz, runner kapalıyken de gelir.
 *   job      — zamanı gelince projede bir todo açılır; o projeyi sunan runner alır.
 *
 * Zamanlama tek biçimde: `cron` (yinelenen, görevin saat diliminde yorumlanır)
 * YA DA `run_at` (tek seferlik, UTC). `next_run_at` NULL ise görev artık tetiklenmez.
 */
class ScheduledTask extends Model
{
    public const KIND_REMINDER = 'reminder';

    public const KIND_JOB = 'job';

    public const KINDS = [self::KIND_REMINDER, self::KIND_JOB];

    public const PRIORITIES = ['low', 'medium', 'high', 'critical'];

    protected $fillable = [
        'user_id', 'project_id', 'kind', 'title', 'body', 'cron', 'run_at', 'timezone',
        'priority', 'read_only', 'active', 'next_run_at', 'last_run_at',
    ];

    protected $casts = [
        'run_at' => 'datetime',
        'next_run_at' => 'datetime',
        'last_run_at' => 'datetime',
        'read_only' => 'boolean',
        'active' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function runs()
    {
        return $this->hasMany(ScheduledTaskRun::class);
    }

    public function isRecurring(): bool
    {
        return ! empty($this->cron);
    }

    public function isJob(): bool
    {
        return $this->kind === self::KIND_JOB;
    }
}
