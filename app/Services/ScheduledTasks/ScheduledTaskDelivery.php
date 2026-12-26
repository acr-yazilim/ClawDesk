<?php

namespace App\Services\ScheduledTasks;

use App\Models\ScheduledTaskRun;
use App\Services\UserNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Zamanlı görevlerin Telegram mesajları — işlem ve kilit DIŞINDA (docs/ZAMANLI-YONETIM.md 3.4–3.6).
 *
 * Üç geçiş, her dakika:
 *   1) Hatırlatma: `next_remind_at` gelen ve "Yaptım" denmemiş turlar. Düğmeler
 *      kanal türüne göre: platform botunda tek dokunuş, kendi botta "Panelde aç".
 *      "Yaptım" denmezse ertesi gün aynı saatte tekrar (en çok `max_reminders`).
 *   2) Runner işi sonucu: bitti / bitmeden kapandı / atlandı — tur başına BİR kez.
 *   3) "Alınmadı" uyarısı: iş `pickup_alert_after_minutes` boyunca alınmadıysa,
 *      en sık `pickup_alert_repeat_minutes` aralıkla.
 *
 * Teslim durumu tura yazılır: kanal yoksa `no_channel`, gönderim olmazsa sonraki
 * dakikalarda `max_delivery_attempts`'e kadar yeniden denenir, sonra `failed`.
 * Mesajlar yalnız turun SAHİBİNE gider (UserNotifier) — başkasına akmaz.
 */
class ScheduledTaskDelivery
{
    public function __construct(
        private UserNotifier $notifier,
        private ScheduleCalculator $calc,
        private ScheduledRunActions $actions,
    ) {}

    /** Dönüş: gönderim denemesi sayıları. */
    public function deliverDue(Carbon $now): array
    {
        return [
            'reminders' => $this->sendReminders($now),
            'results' => $this->sendJobNotices($now),
            'pickup_alerts' => $this->sendPickupAlerts($now),
        ];
    }

    // ── 1) Hatırlatma ────────────────────────────────────────────────────────

    private function sendReminders(Carbon $now): int
    {
        $runs = ScheduledTaskRun::query()
            ->where('outcome', ScheduledTaskRun::SENT)
            ->whereNull('acked_at')
            ->whereNotNull('next_remind_at')
            ->where('next_remind_at', '<=', $now)
            ->with(['task.project', 'task.user.notificationSettings'])
            ->orderBy('next_remind_at')
            ->limit($this->batch())
            ->get();

        foreach ($runs as $run) {
            $task = $run->task;
            $owner = $task?->user;
            // Durdurulmuş görevin bekleyen hatırlatması da durur
            if (! $task || ! $owner || ! $task->active) {
                $run->update(['next_remind_at' => null]);

                continue;
            }

            $result = $this->notifier->deliver($owner, $this->reminderText($run), fn (string $mode) => $this->reminderButtons($run, $mode));

            if ($result === null) {
                $run->update(['delivery' => ScheduledTaskRun::DELIVERY_NO_CHANNEL, 'next_remind_at' => null]);

                continue;
            }
            if ($result === false) {
                $this->recordFailure($run, ['next_remind_at' => null]);

                continue;
            }

            $sent = $run->sent_count + 1;
            $run->update([
                'sent_count' => $sent,
                'delivery' => ScheduledTaskRun::DELIVERY_SENT,
                'delivery_attempts' => 0,
                'delivered_at' => $now,
            ]);
            // Sıradaki gönderim: "Yaptım" denmezse ertesi gün aynı saat (sınıra kadar).
            // Görevin kendi sıradaki tetiği o ana kadar gelecekse tekrar kurulmaz —
            // o tur zaten hatırlatır. Koşullu yazma: gönderim sırasında basılan
            // "ertele" ezilmesin.
            $next = $sent < $this->maxReminders()
                ? $this->calc->tomorrowSameTime($task, $run->scheduled_for, $now)
                : null;
            if ($next && $task->next_run_at && $task->next_run_at->lte($next)) {
                $next = null;
            }
            ScheduledTaskRun::query()
                ->whereKey($run->id)
                ->whereNull('acked_at')
                ->where('next_remind_at', $run->getRawOriginal('next_remind_at'))
                ->update(['snoozed' => false, 'next_remind_at' => $next]);
        }

        return $runs->count();
    }

    private function reminderText(ScheduledTaskRun $run): string
    {
        $task = $run->task;
        $text = '⏰ <b>Hatırlatma</b> — '.e($task->title);

        $body = trim((string) $task->body);
        if ($body !== '') {
            $text .= "\n".e(Str::limit($body, $this->excerptChars()));
        }

        $text .= "\n\n📁 ".e($task->project?->name ?? '');
        if ($run->sent_count > 0 && ! $run->snoozed) {
            $text .= ' · '.($run->sent_count + 1).'. hatırlatma';
        }

        return $text;
    }

    private function reminderButtons(ScheduledTaskRun $run, string $mode): array
    {
        // Kendi botun düğme basışı bize ULAŞMAZ (webhook yok); yönetici yedeği kimse adına yazamaz → panele götür
        if (! UserNotifier::buttonsAllowed($mode)) {
            return ['inline_keyboard' => [[
                ['text' => '🔗 Panelde aç', 'url' => $this->panelUrl('/admin/schedules?run='.$run->id)],
            ]]];
        }

        // Düğmeler bu mesajın gönderim numarasıyla imzalanır (gönderim başarılı olunca sent_count bu değere çıkar)
        $sendNo = (int) $run->sent_count + 1;

        return ['inline_keyboard' => [[
            ['text' => '✅ Yaptım', 'callback_data' => $this->actions->callbackData($run->id, 'done', $sendNo)],
            ['text' => '⏰ 1 saat', 'callback_data' => $this->actions->callbackData($run->id, 'hour', $sendNo)],
            ['text' => '📅 Yarın', 'callback_data' => $this->actions->callbackData($run->id, 'tomorrow', $sendNo)],
        ]]];
    }

    // ── 2) Runner işi sonucu ─────────────────────────────────────────────────

    private function sendJobNotices(Carbon $now): int
    {
        // Todo'su silinmiş açık tur: sessizce kapanır
        ScheduledTaskRun::query()
            ->where('outcome', ScheduledTaskRun::QUEUED)
            ->whereNull('todo_id')
            ->update(['outcome' => ScheduledTaskRun::CLOSED, 'result_notified_at' => $now, 'updated_at' => $now]);

        $runs = ScheduledTaskRun::query()
            ->whereIn('outcome', [ScheduledTaskRun::FINISHED, ScheduledTaskRun::CLOSED, ScheduledTaskRun::SKIPPED_OVERLAP])
            ->whereNull('result_notified_at')
            ->with(['task.project', 'task.user.notificationSettings', 'todo'])
            ->orderBy('id')
            ->limit($this->batch())
            ->get();

        foreach ($runs as $run) {
            $owner = $run->task?->user;
            if (! $owner) {
                $run->update(['result_notified_at' => $now]);

                continue;
            }

            $result = $this->notifier->deliver($owner, $this->jobNoticeText($run));

            if ($result === null) {
                $run->update(['result_notified_at' => $now, 'delivery' => ScheduledTaskRun::DELIVERY_NO_CHANNEL]);
            } elseif ($result === true) {
                $run->update(['result_notified_at' => $now, 'delivery' => ScheduledTaskRun::DELIVERY_SENT, 'delivered_at' => $now]);
            } else {
                $this->recordFailure($run, ['result_notified_at' => $now]);
            }
        }

        return $runs->count();
    }

    private function jobNoticeText(ScheduledTaskRun $run): string
    {
        $task = $run->task;
        $title = e($task->title);
        $project = e($task->project?->name ?? '');

        if ($run->outcome === ScheduledTaskRun::SKIPPED_OVERLAP) {
            return "⏭ <b>Zamanlı iş atlandı</b> — {$title}\n📁 {$project}\n"
                .'Önceki tur (#'.$run->todo_id.') hâlâ sürüyor; bu tur açılmadı.';
        }

        $head = $run->outcome === ScheduledTaskRun::FINISHED
            ? "✅ <b>Zamanlı iş bitti</b> — {$title}"
            : "⚠️ <b>Zamanlı iş bitmeden kapatıldı</b> — {$title}";

        $text = "{$head}\n📁 {$project}";

        $comment = $run->todo?->comments()
            ->where('author', '!=', ScheduledTaskEngine::COMMENT_AUTHOR)
            ->reorder('id', 'desc')
            ->first();
        if ($comment && trim((string) $comment->body) !== '') {
            $text .= "\n\n".e(Str::limit(trim((string) $comment->body), $this->excerptChars()));
        }

        if ($run->todo_id && $task->project_id) {
            $text .= "\n\n".'<a href="'.e($this->panelUrl('/admin/projects/'.$task->project_id)).'">Panelde aç (#'.$run->todo_id.')</a>';
        }

        return $text;
    }

    // ── 3) "Alınmadı" uyarısı ────────────────────────────────────────────────

    private function sendPickupAlerts(Carbon $now): int
    {
        $after = (int) config('zamanli.pickup_alert_after_minutes', 15);
        $repeat = (int) config('zamanli.pickup_alert_repeat_minutes', 60);

        $runs = ScheduledTaskRun::query()
            ->where('outcome', ScheduledTaskRun::QUEUED)
            ->where('scheduled_for', '<=', $now->copy()->subMinutes($after))
            ->where(fn ($q) => $q->whereNull('pickup_alerted_at')
                ->orWhere('pickup_alerted_at', '<=', $now->copy()->subMinutes($repeat)))
            ->whereHas('todo', fn ($q) => $q->where('status', 'open'))
            ->with(['task.project', 'task.user.notificationSettings'])
            ->orderBy('scheduled_for')
            ->limit($this->batch())
            ->get();

        foreach ($runs as $run) {
            // Deneme anı her durumda yazılır: kapalı bir kanal her dakika zorlanmaz
            $run->update(['pickup_alerted_at' => $now]);

            $owner = $run->task?->user;
            if (! $owner) {
                continue;
            }

            $minutes = (int) $run->scheduled_for->diffInMinutes($now);
            $this->notifier->deliver($owner,
                '⏳ <b>Zamanlı iş bekliyor</b> — '.e($run->task->title)."\n📁 ".e($run->task->project?->name ?? '')."\n"
                ."{$minutes} dakikadır hiçbir runner almadı. Bilgisayar kapalı olabilir, runner durmuş olabilir "
                .'ya da bu proje runner\'da tanımlı olmayabilir.'
            );
        }

        return $runs->count();
    }

    // ── Ortak ────────────────────────────────────────────────────────────────

    /** Gönderim olmadı: deneme sayısı artar; sınıra gelince `failed` ve `$giveUp` alanları yazılır. */
    private function recordFailure(ScheduledTaskRun $run, array $giveUp): void
    {
        $attempts = $run->delivery_attempts + 1;
        if ($attempts >= (int) config('zamanli.max_delivery_attempts', 3)) {
            $run->update(array_merge(['delivery' => ScheduledTaskRun::DELIVERY_FAILED, 'delivery_attempts' => $attempts], $giveUp));

            return;
        }

        $run->update(['delivery' => ScheduledTaskRun::DELIVERY_PENDING, 'delivery_attempts' => $attempts]);
    }

    private function panelUrl(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }

    private function batch(): int
    {
        return (int) config('zamanli.batch', 100);
    }

    private function maxReminders(): int
    {
        return (int) config('zamanli.max_reminders', 3);
    }

    private function excerptChars(): int
    {
        return (int) config('zamanli.result_excerpt_chars', 1500);
    }
}
