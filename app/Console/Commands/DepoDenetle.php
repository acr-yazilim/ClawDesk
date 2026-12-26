<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Dosya deposu (canlıda claw-storage bucket'ı) yazılıyor ve okunuyor mu? Desen navlu-koop. Geçişte ve yayın
 * Verifies read/write access on the shared public storage disk across application nodes.
 * Böylece iki sunucunun AYNI depoyu gördüğü kanıtlanır. Tek başına koşulursa yazar, okur, siler.
 */
class DepoDenetle extends Command
{
    protected $signature = 'depo:denetle
        {--birak : yazılan dosyayı silme, yolunu yaz (öteki sunucu --oku ile okusun)}
        {--oku= : bu denetim dosyasını oku ve sil}';

    protected $description = 'Dosya deposuna (public diski) yazıp okur; canlıda iki sunucunun ortak bucket\'ı gördüğünü kanıtlar. Sorunda çıkış 1.';

    private const KLASOR = 'denetim';

    public function handle(): int
    {
        $ayar = config('filesystems.disks.public');
        $yer = $ayar['driver'] === 's3' ? "s3://{$ayar['bucket']}/{$ayar['root']}" : "yerel {$ayar['root']}";
        try {
            $disk = Storage::disk('public');
            if (($yol = $this->option('oku')) !== null) {
                if (! str_starts_with($yol, self::KLASOR.'/') || ! $disk->exists($yol)) {
                    $this->error("Denetim dosyası bu depoda yok: {$yol} ({$yer})");

                    return self::FAILURE;
                }
                $disk->delete($yol);
                $this->info("Okundu ve silindi: {$yol} ({$yer})");

                return self::SUCCESS;
            }

            $yol = self::KLASOR.'/'.gethostname().'-'.Str::ulid().'.txt';
            $icerik = 'claw depo denetimi '.now()->toIso8601ZuluString();
            $disk->put($yol, $icerik);
            if ($disk->get($yol) !== $icerik) {
                $this->error("Yazılan okunamadı: {$yol} ({$yer})");

                return self::FAILURE;
            }
            if ($this->option('birak')) {
                $this->line($yol);

                return self::SUCCESS;
            }
            $disk->delete($yol);
            $this->info("Depo yazılıyor ve okunuyor ({$yer}).");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error("Depoya ulaşılamadı ({$yer}): ".$e->getMessage());

            return self::FAILURE;
        }
    }
}
