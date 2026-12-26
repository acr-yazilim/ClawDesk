<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Runner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Runner'ın Claude ikilisi durumu — runner 1.3.6 (21.10.2026).
 *
 * Runner her turda Claude ikilisini seçer (çözücüsü olan bilgisayarda
 * ~/.claude/scripts/claude-runner-yolu.sh; eski sürümde hata verir) ve sonucu nabızla
 * bildirir: "ok" ya da bir hata kodu. Seçemediyse o tur claude işi ALMAZ. Nabız gelmeye
 * devam ettiği için bekçinin "runner sessiz" uyarısı bu durumu göremez → uyarı burada,
 * proje sahibinin kendi Telegram'ına gider (UserNotifier).
 *
 * Durum makine başına tutulur (X-Runner-Id; yoksa kullanıcı başına): iki bilgisayarlı
 * kullanıcıda biri bozukken öteki "düzeldi" mesajı ürettirmesin. Aynı uyarı en çok 6
 * saatte bir gider; bekleme yalnız mesaj GİTTİYSE başlar (bekçiyle aynı kural). Durum
 * "ok"a dönünce, uyarı gitmişse BİR kez "düzeldi" mesajı.
 *
 * Runner 1.5.0 (docs/ISTEM-ISI.md 3.9): ikili çalışırken bütün Claude kimlikleri beklemedeyse
 * (kota dolu ya da girişin süresi bitmiş) kod "havuz_tukendi" gelir; nabız en erken açılışı
 * da (pool_next_open, epoch) taşıyabilir. Bu kodun iletisi ve "düzeldi" metni ayrıdır. Olay:
 * 7–10 Aralık 2026'da runner girişinin süresi doldu, 3 gün fark edilmedi.
 *
 * Havuz salınımı: girişi biten kimlik 1 saat bekletilir, sonra havuz "ok" görünür ve sonraki
 * denemede yine tükenir. Bu yüzden havuz uyarısının bekleme kaydı (KEY_POOL_COOLDOWN) "ok" ile
 * SİLİNMEZ: salınımda en çok "uyarı → düzeldi → 6 saat sessizlik → uyarı" gider. Genel bekleme
 * kaydı "ok" ile bugünkü gibi silinir: başka bir arıza (ör. ikili bozuldu) hemen bildirilir.
 * Etkin uyarı kaydı (KEY_ACTIVE) uyarının KODUNU taşır ("düzeldi" metni ona göre seçilir).
 *
 * Sahip başına sınır (Astra, 13.12.2026): bekleme makine (X-Runner-Id) başınadır; geçerli bir proje anahtarı olan
 * çağıran her istekte başka bir runner kimliği gönderip sahibine art arda uyarı ürettirebilirdi. Bu yüzden bir sahibe,
 * kod fark etmeksizin, OWNER_LIMIT_MINUTES içinde en çok BİR uyarı iletisi gider (Cache::add: atomik). "Düzeldi"
 * iletisi bu sınırdan etkilenmez; yalnız gerçekten uyarı gitmiş kapsamda (KEY_ACTIVE) gider.
 */
class RunnerClaudeAlert
{
    public const STATUS_OK = 'ok';

    /** Bütün Claude kimlikleri beklemede (runner 1.5.0): iş alınmıyor. */
    public const STATUS_POOL_EXHAUSTED = 'havuz_tukendi';

    /** En erken açılış bu aralıktaysa iletide gösterilir (geçmişe küçük saat kayması payı; ileriye 9 gün). */
    private const POOL_OPEN_PAST_SECONDS = 300;

    private const POOL_OPEN_FUTURE_DAYS = 9;

    /** Aynı makine için uyarı bu süre dolmadan tekrarlanmaz (dakika). */
    public const COOLDOWN_MINUTES = 360;

    /** Bir sahibe bu süre içinde en çok bir uyarı iletisi gider, hangi makine ve kod olursa olsun (dakika). */
    public const OWNER_LIMIT_MINUTES = 30;

    private const KEY_OWNER_LIMIT = 'runner_claude:owner_limit:';

    /** "Uyarı gönderildi" bayrağının ömrü — bekleme süresinden UZUN olmalı. */
    private const STATE_TTL_MINUTES = 60 * 24 * 7;

    private const KEY_COOLDOWN = 'runner_claude:cooldown:';

    /** Yalnız havuz uyarısının bekleme kaydı: "ok" ile silinmez (havuz salınımı, yukarıdaki not). */
    private const KEY_POOL_COOLDOWN = 'runner_claude:pool_cooldown:';

    /** Etkin uyarının kodu (eski sürümün yazdığı true da kabul edilir: genel kod sayılır). */
    private const KEY_ACTIVE = 'runner_claude:active:';

    /** Runner'ın gönderdiği kodlar (scripts/mac.sh resolve_claude_bin). Bilinmeyen kod genel metinle bildirilir. */
    private const REASONS = [
        'cozucu_hatasi' => 'Claude çözücüsü uygun sürümde bir Claude bulamadı.',
        'bulunamadi' => 'Bilgisayarda Claude Code bulunamadı.',
        'calistirilamiyor' => 'Claude Code bulundu ama çalıştırılamıyor.',
    ];

    public function __construct(private UserNotifier $notifier) {}

    // Guncelleme Tarihi: 13.12.2026 02:29
    public function report(Project $project, string $status, ?string $runnerUid, ?int $poolNextOpen = null): void
    {
        $owner = $project->effectiveOwner();
        if (! $owner) {
            return;
        }
        $scope = $owner->id.':'.(Runner::validUid($runnerUid) ? $runnerUid : '-');

        if ($status === self::STATUS_OK) {
            $active = Cache::pull(self::KEY_ACTIVE.$scope);
            if (! $active) {
                return;
            }
            // Genel bekleme silinir (yeni arıza hemen bildirilir); havuz beklemesi KALIR (salınım gürültüsü olmasın)
            Cache::forget(self::KEY_COOLDOWN.$scope);
            $this->notifier->notifyUser($owner, $active === self::STATUS_POOL_EXHAUSTED
                ? "✅ <b>Runner'ın Claude kimliklerinden en az biri yeniden kullanılabilir</b> — işler yeniden alınıyor."
                : "✅ <b>Runner'ın Claude'u yeniden çalışıyor</b> — işler yeniden alınıyor.");

            return;
        }

        if (Cache::get(self::KEY_COOLDOWN.$scope)
            || ($status === self::STATUS_POOL_EXHAUSTED && Cache::get(self::KEY_POOL_COOLDOWN.$scope))) {
            return;
        }

        // Sahip başına sınır: yer atomik ayrılır (Cache::add); ileti gitmezse yer geri bırakılır (sonraki nabız dener)
        $ownerKey = self::KEY_OWNER_LIMIT.$owner->id;
        if (! Cache::add($ownerKey, true, now()->addMinutes(self::OWNER_LIMIT_MINUTES))) {
            return;
        }

        if ($status === self::STATUS_POOL_EXHAUSTED) {
            $text = $this->poolMessage($poolNextOpen);
        } else {
            $reason = self::REASONS[$status] ?? 'Claude çalıştırılamıyor.';
            $text = "⚠️ <b>Runner Claude'u çalıştıramıyor — iş alınmıyor.</b>\n".e($reason)."\n"
                ."Claude Code'u ya da Claude masaüstü uygulamasını güncelleyin. Ayrıntı runner günlüğünde (~/scripts/acr-claw.log).";
        }
        $sent = $this->notifier->notifyUser($owner, $text);
        if (! $sent) {
            Cache::forget($ownerKey);

            return;
        }

        Cache::put(self::KEY_COOLDOWN.$scope, true, now()->addMinutes(self::COOLDOWN_MINUTES));
        if ($status === self::STATUS_POOL_EXHAUSTED) {
            Cache::put(self::KEY_POOL_COOLDOWN.$scope, true, now()->addMinutes(self::COOLDOWN_MINUTES));
        }
        Cache::put(self::KEY_ACTIVE.$scope, $status, now()->addMinutes(self::STATE_TTL_MINUTES));
    }

    // Guncelleme Tarihi: 13.12.2026 01:19
    /**
     * Kimlik havuzu tükenince giden ileti. En erken açılış yalnız makul aralıktaysa İstanbul saatiyle yazılır
     * (runner saati bozuksa yanlış saat gösterilmez). Giriş yenileme komutu runner'ın varsayılan kimlik dizinidir.
     */
    private function poolMessage(?int $nextOpen): string
    {
        $lines = ["⚠️ <b>Bütün Claude kimlikleri beklemede (kota dolu ya da girişin süresi bitmiş) — iş alınmıyor.</b>"];
        $now = now()->getTimestamp();
        if ($nextOpen !== null && $nextOpen >= $now - self::POOL_OPEN_PAST_SECONDS
            && $nextOpen <= $now + self::POOL_OPEN_FUTURE_DAYS * 86400) {
            $lines[] = 'En erken açılış: '.Carbon::createFromTimestamp($nextOpen, 'Europe/Istanbul')->format('d.m.Y H:i')
                .' (İstanbul saati).';
        }
        $lines[] = 'Girişi yenilemek için: <code>CLAUDE_CONFIG_DIR=~/.claude-runner claude</code> → /login';
        $lines[] = 'Ayrıntı runner günlüğünde (~/scripts/acr-claw.log).';

        return implode("\n", $lines);
    }
}
