<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\DownloadController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * İndirme paketini (dmg, tar.gz) downloads diskine koyar (canlıda claw-storage bucket'ı, önek downloads/).
 * Stores runner archive packages on the downloads disk and verifies their SHA-256 checksum.
 * Yüklenen dosya diskten GERİ OKUNUR ve SHA-256'sı karşılaştırılır: tutmazsa çıkış 1 (yarım/bozuk paket kalmasın).
 * Adı yalnız DownloadController'daki paket adlarından biri olabilir.
 */
class IndirmeYukle extends Command
{
    protected $signature = 'indirme:yukle
        {dosya : sunucudaki geçici dosyanın yolu}
        {ad : paket adı (DownloadController filename)}
        {--sha256= : beklenen SHA-256 (Mac\'te üretilen paketin); verilmezse yerel dosyanınki}';

    protected $description = 'İndirme paketini downloads diskine yükler, geri okuyup SHA-256 ile doğrular. Sorunda çıkış 1.';

    public function handle(): int
    {
        $dosya = (string) $this->argument('dosya');
        $ad = (string) $this->argument('ad');

        if (! in_array($ad, DownloadController::dosyaAdlari(), true)) {
            $this->error("Bilinmeyen paket adı: {$ad} (izinli: ".implode(', ', DownloadController::dosyaAdlari()).')');

            return self::FAILURE;
        }
        if (! is_file($dosya) || ! is_readable($dosya)) {
            $this->error("Dosya okunamıyor: {$dosya}");

            return self::FAILURE;
        }

        $yerel = hash_file('sha256', $dosya);
        $beklenen = strtolower((string) ($this->option('sha256') ?: $yerel));
        if ($yerel !== $beklenen) {
            $this->error("Geçici dosya beklenen SHA-256 ile uyuşmuyor (kopya bozuk): {$yerel} ≠ {$beklenen}");

            return self::FAILURE;
        }

        try {
            $disk = Storage::disk('downloads');
            $akis = fopen($dosya, 'rb');
            $yazildi = $disk->writeStream($ad, $akis);
            if (is_resource($akis)) {
                fclose($akis);
            }
            if ($yazildi === false) {
                $this->error("Yazılamadı: {$ad}");

                return self::FAILURE;
            }

            $geri = $disk->readStream($ad);
            $h = hash_init('sha256');
            hash_update_stream($h, $geri);
            fclose($geri);
            $okunan = hash_final($h);
        } catch (Throwable $e) {
            $this->error("Depoya ulaşılamadı: ".$e->getMessage());

            return self::FAILURE;
        }

        if ($okunan !== $beklenen) {
            $this->error("Geri okunan SHA-256 tutmuyor: {$okunan} ≠ {$beklenen}");

            return self::FAILURE;
        }

        $this->info("Yüklendi: {$ad} (".filesize($dosya)." bayt, sha256 {$okunan})");

        return self::SUCCESS;
    }
}
