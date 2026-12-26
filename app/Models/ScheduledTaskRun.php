<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Zamanlı görevin bir turu — her tetik bir satır; (görev, planlanan an) tekildir.
 *
 * outcome:
 *   reminder: sent (gönderildi / gönderilecek) · done ("Yaptım") · skipped_subscription
 *   job:      queued (todo açık) · finished (todo done) · closed (todo bitmeden kapandı)
 *             · expired (hiç alınmadı, yeni tur onu devraldı) · skipped_overlap (önceki
 *             tur sürüyordu) · skipped_subscription
 */
class ScheduledTaskRun extends Model
{
    public const SENT = 'sent';

    public const DONE = 'done';

    public const QUEUED = 'queued';

    public const FINISHED = 'finished';

    public const CLOSED = 'closed';

    public const EXPIRED = 'expired';

    public const SKIPPED_OVERLAP = 'skipped_overlap';

    public const SKIPPED_SUBSCRIPTION = 'skipped_subscription';

    // Telegram teslim durumu
    public const DELIVERY_PENDING = 'pending';

    public const DELIVERY_SENT = 'sent';

    public const DELIVERY_FAILED = 'failed';

    public const DELIVERY_NO_CHANNEL = 'no_channel';

    protected $fillable = [
        'scheduled_task_id', 'scheduled_for', 'outcome', 'todo_id', 'period_start',
        'delivery', 'delivery_attempts', 'delivered_at', 'sent_count', 'next_remind_at',
        'snoozed', 'acked_at', 'result_notified_at', 'pickup_alerted_at',
    ];

    protected $casts = [
        'scheduled_for' => 'datetime',
        'period_start' => 'datetime',
        'delivered_at' => 'datetime',
        'next_remind_at' => 'datetime',
        'acked_at' => 'datetime',
        'result_notified_at' => 'datetime',
        'pickup_alerted_at' => 'datetime',
        'snoozed' => 'boolean',
        'delivery_attempts' => 'integer',
        'sent_count' => 'integer',
    ];

    public function task()
    {
        return $this->belongsTo(ScheduledTask::class, 'scheduled_task_id');
    }

    public function todo()
    {
        return $this->belongsTo(Todo::class);
    }
}
