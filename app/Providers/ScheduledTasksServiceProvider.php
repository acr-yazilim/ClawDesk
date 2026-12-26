<?php

namespace App\Providers;

use App\Models\ScheduledTaskRun;
use App\Models\Todo;
use Illuminate\Support\ServiceProvider;

/**
 * Zamanlı yönetim modülünün var olan koda TEK dikişi (docs/ZAMANLI-YONETIM.md 3.5).
 *
 * Zamanlı turdan doğan todo `done`/`closed` olunca tur güncellenir. Telegram
 * mesajı burada GÖNDERİLMEZ: ajanın statü isteği Telegram'ı beklemesin. Mesajı
 * her dakika koşan tetikleyici (ScheduledTaskDelivery) gönderir ve yeniden dener.
 *
 * Yalnız QUEUED tur güncellenir → aynı tur için ikinci sonuç (done → closed) üretilmez;
 * süresi geçen (EXPIRED) tur da sonuç mesajı almaz.
 */
class ScheduledTasksServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Todo::saved(function (Todo $todo) {
            if (! $todo->wasChanged('status') || ! in_array($todo->status, Todo::FINISHED_STATUSES, true)) {
                return;
            }

            ScheduledTaskRun::query()
                ->where('todo_id', $todo->id)
                ->where('outcome', ScheduledTaskRun::QUEUED)
                ->update([
                    'outcome' => $todo->status === 'done' ? ScheduledTaskRun::FINISHED : ScheduledTaskRun::CLOSED,
                    'updated_at' => now(),
                ]);
        });
    }
}
