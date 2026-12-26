<?php

namespace App\Services\ScheduledTasks;

use App\Models\ScheduledTask;
use App\Models\ScheduledTaskRun;
use App\Services\Telegram\TelegramIdentity;
use App\Services\Telegram\TelegramPress;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Hatırlatma turunda "Yaptım / 1 saat sonra / Yarın" — TEK YER (docs/ZAMANLI-YONETIM.md 3.6).
 *
 * İki giriş aynı yola çıkar:
 *   • Telegram düğmesi (platform botu → webhook, callback_query). Düğme verisi
 *     imzalıdır ve düğmeye turun SAHİBİ kendi bağladığı özel sohbetten basmalıdır.
 *   • Panel (oturum açık kullanıcı, POST) — kendi botlu kullanıcıda düğme panele götürür.
 */
class ScheduledRunActions
{
    public const ACTIONS = ['done' => 'd', 'hour' => 'h', 'tomorrow' => 't'];

    private const PREFIX = 'zg';

    public function __construct(
        private ScheduleCalculator $calc,
        private TelegramIdentity $identity,
    ) {}

    /**
     * Telegram callback_data: "zg:<tur>:<eylem>:<imza>" (en çok 64 bayt). İmza, düğmenin gittiği mesajın gönderim
     * numarasını (`$sendNo`, 1'den başlar) da kapsar: hatırlatma yeniden gönderilince eski mesajın düğmeleri ölür
     * (04.11.2026). Varsayılan: son gönderilen mesaj (sent_count). Gönderim yolu numarayı kendisi verir.
     */
    public function callbackData(int $runId, string $action, ?int $sendNo = null): string
    {
        $code = self::ACTIONS[$action];
        $sendNo ??= (int) ScheduledTaskRun::whereKey($runId)->value('sent_count');

        return self::PREFIX.":{$runId}:{$code}:".$this->sign($runId, $code, $sendNo);
    }

    public static function isOurs(string $data): bool
    {
        return str_starts_with($data, self::PREFIX.':');
    }

    /**
     * Platform botundan gelen düğme basışı. Dönüş: [uygulandı mı, kullanıcıya kısa metin].
     */
    public function handleTelegramCallback(TelegramPress $press, string $data, Carbon $now): array
    {
        $parsed = $this->parse($data);
        if ($parsed === null) {
            return [false, 'Geçersiz düğme.'];
        }
        [$runId, $action, $sig] = $parsed;

        $run = ScheduledTaskRun::with('task.user.notificationSettings')->find($runId);
        $owner = $run?->task?->user;
        if (! $owner) {
            return [false, 'Kayıt bulunamadı.'];
        }

        // Düğme yalnız sahibinin kendi bağladığı özel sohbetinden geçerli (yönetici yedeği ve grup basamaz; 04.11.2026)
        if (! $this->identity->isOwner($owner, $press)) {
            return [false, 'Bu düğme size ait değil.'];
        }

        // İmza kilitli satırın gönderim numarasıyla denetlenir: yalnız son gönderilen mesajın düğmesi geçer
        return $this->apply($run, $action, $now, telegram: true, signature: $sig);
    }

    /**
     * Dönüş: [uygulandı mı, kısa metin]. `$action`: done | hour | tomorrow. Tur satırı kilitlenir: "Yaptım" ile
     * erteleme yarışırsa yalnız biri uygulanır. `$telegram`: düğmeden gelen erteleme, son gönderimden sonra BİR KEZ
     * uygulanır (aynı düğmeye yeniden basmak saati yeniden kaydırmaz; 04.11.2026). Panelden yeniden ertelemek serbesttir.
     * `$signature`: düğmenin imzası; kilitli satırın gönderim numarasıyla denetlenir (arada yeniden gönderim olduysa ölü).
     */
    public function apply(ScheduledTaskRun $run, string $action, Carbon $now, bool $telegram = false, ?string $signature = null): array
    {
        $task = $run->task;
        if (! $task || $task->kind !== ScheduledTask::KIND_REMINDER || ! isset(self::ACTIONS[$action])) {
            return [false, 'Bu işlem yalnız hatırlatmada geçerli.'];
        }

        if ($telegram && $signature === null) {
            return [false, 'Geçersiz düğme.'];
        }

        return DB::transaction(function () use ($run, $task, $action, $now, $telegram, $signature) {
            $locked = ScheduledTaskRun::query()->lockForUpdate()->find($run->id);
            if ($locked && $signature !== null
                && ! hash_equals($this->sign($locked->id, self::ACTIONS[$action], (int) $locked->sent_count), $signature)) {
                return [false, 'Bu düğme eskidi; son hatırlatmadaki düğmeyi kullanın.'];
            }
            if (! $locked || $locked->acked_at || $locked->outcome !== ScheduledTaskRun::SENT) {
                return [false, '✅ Bu hatırlatma zaten yapıldı olarak işaretli.'];
            }

            if ($action === 'done') {
                $locked->update([
                    'outcome' => ScheduledTaskRun::DONE,
                    'acked_at' => $now,
                    'next_remind_at' => null,
                    'snoozed' => false,
                ]);
                $run->setRawAttributes($locked->getAttributes(), true);

                return [true, '✅ Yapıldı olarak işaretlendi.'];
            }

            if ($telegram && $locked->snoozed) {
                return [false, '⏰ Bu hatırlatma zaten ertelendi.'];
            }

            $at = $action === 'hour'
                ? $now->copy()->addHour()
                : $this->calc->tomorrowSameTime($task, $locked->scheduled_for, $now);

            $locked->update(['next_remind_at' => $at, 'snoozed' => true]);
            $run->setRawAttributes($locked->getAttributes(), true);

            $local = $at->copy()->setTimezone($task->timezone ?: config('zamanli.default_timezone'));

            return [true, $action === 'hour'
                ? '⏰ 1 saat sonra yeniden hatırlatacağım ('.$local->format('H:i').').'
                : '📅 Yarın '.$local->format('H:i').' hatırlatacağım.'];
        });
    }

    /** [tur kimliği, eylem adı, imza] ya da null (biçim bozuk). İmza turun gönderim numarasıyla denetlenir. */
    private function parse(string $data): ?array
    {
        if (! preg_match('/^'.self::PREFIX.':(\d{1,12}):([dht]):([a-f0-9]{32})\z/', $data, $m)) {
            return null;
        }

        return [(int) $m[1], array_search($m[2], self::ACTIONS, true), $m[3]];
    }

    private function sign(int $runId, string $code, int $sendNo): string
    {
        return substr(hash_hmac('sha256', self::PREFIX.":{$runId}:{$code}:{$sendNo}", (string) config('app.key')), 0, 32);
    }
}
