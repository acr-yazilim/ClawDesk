<?php

namespace App\Services\ScheduledTasks;

use App\Models\ScheduledTask;
use Carbon\CarbonInterface;
use Cron\CronExpression;
use Illuminate\Support\Carbon;

/**
 * Zamanlama hesabı — TEK YER (docs/ZAMANLI-YONETIM.md 3.3).
 *
 * Yinelenen görev 5 alanlı cron ifadesidir ve GÖREVİN saat diliminde yorumlanır
 * ("her pazartesi 09:00" İstanbul saatiyle 09:00'dır). Sonuçlar UTC döner.
 * Tek seferlik görev `run_at` (UTC) taşır.
 */
class ScheduleCalculator
{
    /** Cron ifadesi geçerli mi ve en kısa aralığa uyuyor mu? Hata metni ya da null. */
    public function cronError(string $cron, string $timezone): ?string
    {
        $cron = trim($cron);
        if (count(preg_split('/\s+/', $cron)) !== 5 || ! CronExpression::isValidExpression($cron)) {
            return 'Zamanlama ifadesi geçersiz.';
        }

        $min = (int) config('zamanli.min_interval_minutes', 60);
        $dates = (new CronExpression($cron))->getMultipleRunDates(8, 'now', false, false, $timezone);
        for ($i = 1; $i < count($dates); $i++) {
            $gap = ($dates[$i]->getTimestamp() - $dates[$i - 1]->getTimestamp()) / 60;
            if ($gap < $min) {
                return "İki tetik arası en az {$min} dakika olmalı.";
            }
        }

        return null;
    }

    /**
     * `$after`'dan SONRAKİ ilk tetik (UTC) — yoksa null.
     *
     * Tetikleyici bunu "şimdi"den hesaplar: sunucu bir süre durduysa kaçan
     * tetikler birikmez, yalnız bir tur koşar.
     */
    public function nextAfter(ScheduledTask $task, CarbonInterface $after): ?Carbon
    {
        if ($task->isRecurring()) {
            $tz = $task->timezone ?: config('zamanli.default_timezone');
            $next = (new CronExpression($task->cron))
                ->getNextRunDate($after->copy()->setTimezone($tz)->toDateTime(), 0, false, $tz);

            return Carbon::instance($next)->utc();
        }

        if ($task->run_at && $task->run_at->gt($after)) {
            return $task->run_at->copy()->utc();
        }

        return null;
    }

    /** `$at`'tan ÖNCEKİ tetik (yalnız yinelenen görevde; ilk turun dönem başı için). */
    public function previousBefore(ScheduledTask $task, CarbonInterface $at): ?Carbon
    {
        if (! $task->isRecurring()) {
            return null;
        }

        $tz = $task->timezone ?: config('zamanli.default_timezone');
        $prev = (new CronExpression($task->cron))
            ->getPreviousRunDate($at->copy()->setTimezone($tz)->toDateTime(), 0, false, $tz);

        return Carbon::instance($prev)->utc();
    }

    /**
     * Yerel takvimde ERTESİ gün, `$reference`'ın yerel saat:dakikasında (UTC döner).
     * "Yarın hatırlat" ve hatırlatmanın kendiliğinden tekrarı bunu kullanır.
     */
    public function tomorrowSameTime(ScheduledTask $task, CarbonInterface $reference, CarbonInterface $now): Carbon
    {
        $tz = $task->timezone ?: config('zamanli.default_timezone');
        $ref = $reference->copy()->setTimezone($tz);

        return Carbon::createFromTimestamp($now->getTimestamp(), $tz)
            ->addDay()
            ->setTime((int) $ref->format('H'), (int) $ref->format('i'))
            ->utc();
    }
}
