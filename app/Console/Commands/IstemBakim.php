<?php

namespace App\Console\Commands;

use App\Services\PromptJobs\PromptJobService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * İstem işi bakımı (docs/ISTEM-ISI.md) — her dakika, TEK düğümde (routes/console.php). Sıra:
 *   1. süresi dolan kiralar kapanır, iş sıraya döner (model hatası sayılmaz);
 *   2. sırada bekleyip son geçerliliği (expires_at) geçen işler `expired` olur;
 *   3. saklama süresi dolan işlerin içeriği silinir (ack + 7 gün, her durumda 14 gün);
 *   4. 30 dakikadan uzun bitmemiş iş varsa proje sahibine kuyruk uyarısı (saatte en çok bir).
 * Bayrak kapalıyken (ISTEM_ISLERI) yalnız 3. adım (saklama süresi) çalışır: bayrak kapatılsa da öğretmen metni gibi
 * içerik süresinden uzun kalmaz (12.12.2026, ana oturum kararı). Tablo yoksa (göç koşmadıysa) hiçbir şey yapmaz.
 */
class IstemBakim extends Command
{
    protected $signature = 'istem:bakim';

    protected $description = 'İstem işi bakımı: süresi dolan kiralar, süresi geçen işler, saklama süresi ve kuyruk uyarısı.';

    // Guncelleme Tarihi: 12.12.2026 23:40
    public function handle(PromptJobService $jobs): int
    {
        if (! PromptJobService::enabled()) {
            // Saklama süresi bayraktan bağımsızdır: içerik kalmışsa yine silinir
            $silinen = Schema::hasTable('prompt_jobs') ? $jobs->purge() : 0;
            $this->line("İstem işi kapalı (ISTEM_ISLERI); yalnız saklama süresi tarandı · içeriği silinen iş: {$silinen}");

            return self::SUCCESS;
        }

        $kira = $jobs->expireStale();
        $suresi = $jobs->expireQueued();
        $silinen = $jobs->purge();
        $uyari = $jobs->queueAlarm();

        $this->info("Kapanan kira: {$kira} · süresi geçen iş: {$suresi} · içeriği silinen iş: {$silinen} · kuyruk uyarısı: {$uyari}");

        return self::SUCCESS;
    }
}
