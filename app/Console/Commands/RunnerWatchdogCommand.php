<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use App\Services\RunnerPresence;
use App\Services\UserNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Runner bekçisi — KULLANICI BAŞINA (23.09.2026 genel kullanım düzeni).
 *
 * Her kullanıcının runner'ı ayrı izlenir ve uyarı o kullanıcının kendi
 * Telegram'ına gider (bkz. UserNotifier). Nabız, runner'ın proje anahtarlarıyla
 * yaptığı ajan API isteklerinden ölçülür (bkz. RunnerPresence) — bilgisayardan
 * ek bilgi gelmez.
 *
 * İki kontrol:
 *   1) SESSİZLİK: kullanıcının runner'ının en taze damgası, kullanıcının
 *      seçtiği eşikten (varsayılan 15 dk) eskiyse VE bekleyen iş varsa uyarı.
 *      Runner'ı HİÇ görülmemiş kullanıcı izlenmez ("sustu" değil "kurulmadı").
 *      Bekleyen iş yoksa sessizlik sorun değildir.
 *   2) TAKILI İŞ: `in_progress` iş 3 saattir kıpırdamıyorsa (ne kaydı ne
 *      yorumu) projenin sahibine uyarı.
 *
 * Kullanıcı bekçiyi kapatabilir (ayarlar). Statü DEĞİŞTİRİLMEZ — runner'ın
 * yetim-iş kurtarması aynı işi --resume ile sürdürüyor olabilir.
 *
 * Anti-spam: kullanıcı ve uyarı tipi başına 60 dk cooldown; runner dönünce
 * BİR kez "geri geldi" mesajı ve cooldown temizliği. Cooldown yalnız mesaj
 * GİTTİYSE başlar (18.10.2026): Telegram geçici hata verdiyse uyarı 60 dk
 * kaybolmaz, sonraki koşuda yeniden denenir.
 */
class RunnerWatchdogCommand extends Command
{
    protected $signature = 'runner:watchdog';

    protected $description = 'Kullanıcıların runner nabzını ve takılı işleri denetler, sahibine Telegram uyarısı gönderir.';

    /** in_progress iş bu kadar kıpırdamazsa "takılı" sayılır (saat). */
    public const STUCK_AFTER_HOURS = 3;

    /** Aynı uyarı tipi bu süre dolmadan tekrarlanmaz (dakika). */
    public const COOLDOWN_MINUTES = 60;

    /** "Şu an sessiz durumdayız" bayrağının ömrü — cooldown'dan UZUN olmalı. */
    private const STATE_TTL_MINUTES = 60 * 24 * 7;

    private const KEY_SILENT_COOLDOWN = 'runner_watchdog:silent:cooldown:';

    private const KEY_SILENT_ACTIVE = 'runner_watchdog:silent:active:';

    private const KEY_STUCK_COOLDOWN = 'runner_watchdog:stuck:cooldown:';

    public function handle(RunnerPresence $presence, UserNotifier $notifier): int
    {
        foreach ($presence->watchedUsers() as $user) {
            $settings = $user->notificationSettingsOrDefault();
            if (! $settings->runner_watch_enabled) {
                continue;
            }

            $lastSeen = $presence->lastSeen($user);
            if ($lastSeen === null) {
                continue;
            }

            $silent = $lastSeen->lt(now()->subMinutes((int) $settings->runner_silent_minutes));

            if ($silent) {
                $this->reportSilence($presence, $notifier, $user, $lastSeen);
            } else {
                $this->reportRecovery($notifier, $user);
            }
        }

        $this->reportStuckTodos($notifier);

        return self::SUCCESS;
    }

    private function reportSilence(RunnerPresence $presence, UserNotifier $notifier, User $user, Carbon $lastSeen): void
    {
        $pending = $presence->pendingCount($user);

        // Bekleyen iş yoksa sessizlik sorun değil — durum bayrağı da AÇILMAZ,
        // aksi halde iş gelmeden "geri geldi" mesajı atılırdı.
        if ($pending === 0) {
            $this->info("#{$user->id}: runner sessiz ama bekleyen iş yok.");

            return;
        }

        // Bayrak cooldown'dan bağımsız: uyarı bastırılsa bile durum "sessiz"dir
        // ve runner dönünce "geri geldi" mesajı gitmelidir.
        Cache::put(self::KEY_SILENT_ACTIVE.$user->id, true, now()->addMinutes(self::STATE_TTL_MINUTES));

        if (Cache::get(self::KEY_SILENT_COOLDOWN.$user->id)) {
            $this->info("#{$user->id}: runner sessiz — uyarı zaten gönderilmişti (cooldown).");

            return;
        }

        $minutes = (int) $lastSeen->diffInMinutes(now());
        $sent = $notifier->notifyUser(
            $user,
            "⚠️ <b>Runner sessiz</b> (son görülme {$minutes} dk önce) — {$pending} iş bekliyor.\n"
            .'Bilgisayarınız kapalı, uykuda ya da runner durmuş olabilir.'
        );

        // Bekleme süresi yalnız mesaj GİTTİYSE başlar: Telegram o an cevap vermediyse
        // uyarı 60 dk susmasın, sonraki koşuda (5 dk) yeniden denensin.
        if (! $sent) {
            $this->warn("#{$user->id}: runner sessiz uyarısı gönderilemedi — sonraki koşuda yeniden denenecek.");

            return;
        }

        Cache::put(self::KEY_SILENT_COOLDOWN.$user->id, true, now()->addMinutes(self::COOLDOWN_MINUTES));
        $this->warn("#{$user->id}: runner sessiz uyarısı ({$minutes} dk, {$pending} iş).");
    }

    /** Nabız tazeyse: daha önce sessizlik bildirildiyse BİR kez "geri geldi" de. */
    private function reportRecovery(UserNotifier $notifier, User $user): void
    {
        if (! Cache::get(self::KEY_SILENT_ACTIVE.$user->id)) {
            return;
        }

        Cache::forget(self::KEY_SILENT_ACTIVE.$user->id);
        Cache::forget(self::KEY_SILENT_COOLDOWN.$user->id);

        $notifier->notifyUser($user, '✅ <b>Runner geri geldi</b> — nabız yeniden alınıyor.');
        $this->info("#{$user->id}: runner geri geldi mesajı gönderildi.");
    }

    /**
     * Takılı iş taraması. "Son hareket" = todo.updated_at ile son yorumun
     * created_at'inden YENİ olanı. Yorum zamanı toplu (withMax) çekilir — todo
     * başına sorgu YOK; proje ve sahibi eager-load edilir.
     */
    private function reportStuckTodos(UserNotifier $notifier): void
    {
        $threshold = now()->subHours(self::STUCK_AFTER_HOURS);

        $todos = Todo::where('status', 'in_progress')
            ->withMax('comments', 'created_at')
            ->with('project.owner.notificationSettings')
            ->get();

        foreach ($todos as $todo) {
            $lastMove = $todo->updated_at;
            $lastComment = $todo->comments_max_created_at
                ? Carbon::parse($todo->comments_max_created_at)
                : null;

            if ($lastComment && (! $lastMove || $lastComment->gt($lastMove))) {
                $lastMove = $lastComment;
            }

            if (! $lastMove || $lastMove->gt($threshold)) {
                continue;
            }

            /** @var Project|null $project */
            $project = $todo->project;
            $owner = $project?->effectiveOwner();
            if (! $owner || ! $owner->notificationSettingsOrDefault()->runner_watch_enabled) {
                continue;
            }

            $key = self::KEY_STUCK_COOLDOWN.$todo->id;
            if (Cache::get($key)) {
                continue;
            }

            $hours = max(self::STUCK_AFTER_HOURS, (int) $lastMove->diffInHours(now()));

            $sent = $notifier->notifyUser(
                $owner,
                "⏳ <b>#{$todo->id}</b> '".e($todo->title)."' {$hours}+ saattir kıpırdamıyor — takılmış olabilir.\n"
                .'Proje: '.e($project->name)
            );

            // Gitmeyen uyarı bekleme süresi başlatmaz (sonraki koşuda yeniden denenir)
            if (! $sent) {
                continue;
            }

            Cache::put($key, true, now()->addMinutes(self::COOLDOWN_MINUTES));
            $this->warn("Takılı iş uyarısı gönderildi: #{$todo->id}");
        }
    }
}
