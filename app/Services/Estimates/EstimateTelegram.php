<?php

namespace App\Services\Estimates;

use App\Models\Todo;
use App\Models\TodoEstimate;
use App\Models\WorkEntry;
use App\Models\WorkOverrun;
use App\Services\Decisions\DecisionTelegram;
use App\Services\Telegram\TelegramIdentity;
use App\Services\Telegram\TelegramPress;
use App\Services\UserNotifier;
use Illuminate\Support\Facades\DB;

/**
 * Tahmin ve aşım bildirimleri (docs/IS-SURESI.md bölüm 6).
 *
 *   • Tahmin müşteriye karar sorusu olarak gider (DecisionTelegram: portal sohbeti düğmeli; sohbet yoksa portal kutusu
 *     + merkezin e-postası). Müşteri Telegram'dan gördüyse sahibine ayrıca haber gider (bildirimi kapalı portalda gitmez).
 *   • Ölçülen süre tavanı aşınca sahibine "Müşteriye yazılsın / ACR üstlensin" düğmeleri gider. Düğme verisi
 *     "ka:<tahmin>:<b|a>:<saniye>:<imza32>". İmza miktarı ve gönderim anındaki durumu (karara bağlanmış toplam, son
 *     bildirilen aşım) kapsar; basışta durum kilitli satırda yeniden hesaplanır. Düğme yalnız bir kez ve yalnız son
 *     bildirimden geçer: karar verildiyse ya da aşım büyüyüp yeniden sorulduysa eski düğme ölür (B15, 04.11.2026).
 *     Aynı aşım bir kez bildirilir; sonra büyürse yeni bildirim gider.
 */
class EstimateTelegram
{
    private const PREFIX = 'ka';

    private const ACTIONS = [WorkOverrun::BILLED => 'b', WorkOverrun::ABSORBED => 'a'];

    public function __construct(
        private UserNotifier $notifier,
        private DecisionTelegram $decisionTelegram,
        private EstimateService $estimates,
    ) {}

    /** Tahmin karar sorusu olarak açıldı: müşteriye soru, gerekirse sahibine haber. Hata tahmini düşürmez. */
    public function notifyProposed(Todo $todo, TodoEstimate $estimate): void
    {
        rescue(function () use ($todo, $estimate) {
            $project = $todo->project()->first();
            if (! $project) {
                return;
            }
            $this->decisionTelegram->notifyRequested($project, $todo);

            // Portal sohbeti yoksa sahibine notifyRequested zaten haber verdi; sahibin kendi yazdığı tahminde haber yok
            $portal = $todo->portal()->first();
            $owner = $project->effectiveOwner();
            if (! $owner || $estimate->source !== TodoEstimate::SOURCE_AGENT || ! $portal || ! $portal->notify_owner || ! $portal->isLinked()) {
                return;
            }
            $this->notifier->deliver($owner, sprintf(
                "📏 <b>Tahmin müşteriye gitti</b> — #%d %s\nTahmin %s · tavan %s\n\nPanelden düzeltebilirsiniz; düzeltirseniz soru yenilenir.",
                $todo->id, e($todo->title), $this->estimates->duration($estimate->seconds), $this->estimates->duration($estimate->capSeconds())
            ), fn () => ['inline_keyboard' => [[['text' => '🔎 Panelde aç', 'url' => url('/admin/projects/'.$project->id)]]]]);
        }, report: false);
    }

    /** Yeni aşım varsa sahibine bir kez sorar (birikmiş aşım son bildirimden büyükse). */
    public function notifyOverrunIfNeeded(TodoEstimate $estimate): void
    {
        rescue(function () use ($estimate) {
            // Bildirimin durumu tek kısa kilitli işlemde alınır (aşım düğmesi de aynı satırı kilitler): miktar, karara
            // bağlanmış toplam ve son bildirim aynı andan gelir. Aynı aşım iki kez bildirilmez. Telegram çağrısı işlemin
            // DIŞINDADIR.
            $state = DB::transaction(function () use ($estimate) {
                $e = TodoEstimate::query()->lockForUpdate()->find($estimate->id);
                $over = (int) WorkEntry::where('todo_estimate_id', $estimate->id)->sum('over_seconds');
                if (! $e || $over <= (int) $e->overrun_notified_seconds) {
                    return null;
                }
                $previous = (int) $e->overrun_notified_seconds;
                $decided = $this->estimates->decidedOverrun($e);
                $e->forceFill(['overrun_notified_seconds' => $over])->save();

                return $over - $decided > 0 ? [$over, $decided, $over - $decided, $previous] : null;
            });
            if ($state === null) {
                return;
            }
            [$over, $decided, $pending, $previous] = $state;
            $todo = $estimate->todo()->with('project')->first();
            $project = $todo?->project;
            $owner = $project?->effectiveOwner();
            if (! $owner) {
                return;
            }
            $measured = (int) WorkEntry::where('todo_estimate_id', $estimate->id)->sum('seconds');
            $html = sprintf(
                "⏱ <b>Tahmin aşıldı</b> — #%d %s\nProje: %s\nTahmin %s · tavan %s · ölçülen %s\n\nOnay bekleyen fark: <b>%s</b>. Müşteriye yazılsın mı?",
                $todo->id, e($todo->title), e($project->name), $this->estimates->duration($estimate->seconds),
                $this->estimates->duration($estimate->capSeconds()), $this->estimates->duration($measured), $this->estimates->duration($pending)
            );
            $link = url('/admin/projects/'.$project->id);
            $sent = $this->notifier->deliver($owner, $html, fn (string $mode) => ! UserNotifier::buttonsAllowed($mode)
                ? ['inline_keyboard' => [[['text' => '🔎 Panelde aç', 'url' => $link]]]]
                : ['inline_keyboard' => [
                    [['text' => '✅ Müşteriye yazılsın ('.$this->estimates->duration($pending).')', 'callback_data' => $this->callbackData($estimate, WorkOverrun::BILLED, $pending, $decided, $over)]],
                    [['text' => '🛡 ACR üstlensin', 'callback_data' => $this->callbackData($estimate, WorkOverrun::ABSORBED, $pending, $decided, $over)]],
                    [['text' => '🔎 Panelde aç', 'url' => $link]],
                ]]);
            if ($sent === false) {
                // Gönderilemedi: sayaç geri alınır ki sonraki ölçümde yeniden sorulsun (araya yeni bildirim girdiyse dokunulmaz)
                DB::table('todo_estimates')->where('id', $estimate->id)->where('overrun_notified_seconds', $over)
                    ->update(['overrun_notified_seconds' => $previous, 'updated_at' => now()]);
            }
        }, report: false);
    }

    /** `$decided`: karara bağlanmış toplam; `$notified`: son bildirilen aşım (todo_estimates.overrun_notified_seconds). */
    public function callbackData(TodoEstimate $estimate, string $decision, int $seconds, int $decided, int $notified): string
    {
        $code = self::ACTIONS[$decision];

        return self::PREFIX.":{$estimate->id}:{$code}:{$seconds}:".$this->sign($estimate->id, $code, $seconds, $decided, $notified);
    }

    public static function isOurs(string $data): bool
    {
        return str_starts_with($data, self::PREFIX.':');
    }

    /** Platform botundan gelen aşım düğmesi. Yalnız proje sahibinin platform kanalı basabilir. Dönüş: [uygulandı mı, metin]. */
    public function handleTelegramCallback(TelegramPress $press, string $data): array
    {
        if (! preg_match('/^'.self::PREFIX.':(\d{1,12}):([ba]):(\d{1,9}):([a-f0-9]{32})\z/', $data, $m)) {
            return [false, 'Geçersiz düğme.'];
        }
        [, $id, $code, $seconds, $sig] = $m;
        $estimate = TodoEstimate::with('project')->find((int) $id);
        $owner = $estimate?->project?->effectiveOwner();
        // Yalnız proje sahibi, kendi bağladığı özel sohbetten (yönetici yedeği ve grup basamaz; 04.11.2026)
        if (! app(TelegramIdentity::class)->isOwner($owner, $press)) {
            return [false, 'Bu düğme size ait değil.'];
        }

        // İmza kilitli satırın güncel durumuyla denetlenir: bozuk imza da eski düğme de hiçbir şey yazmaz
        return $this->estimates->decideOverrun($estimate, array_search($code, self::ACTIONS, true), (int) $seconds, 'telegram', $owner->id,
            fn (TodoEstimate $locked, int $decided) => hash_equals(
                $this->sign((int) $id, $code, (int) $seconds, $decided, (int) $locked->overrun_notified_seconds), $sig));
    }

    private function sign(int $id, string $code, int $seconds, int $decided, int $notified): string
    {
        return substr(hash_hmac('sha256', self::PREFIX.":{$id}:{$code}:{$seconds}:{$decided}:{$notified}", (string) config('app.key')), 0, 32);
    }
}
