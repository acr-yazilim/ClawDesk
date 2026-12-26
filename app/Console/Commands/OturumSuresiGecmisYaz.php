<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\WorkEntry;
use App\Services\WorkTime;
use Illuminate\Console\Command;

/**
 * Elle (geçmiş) süre kaydı (docs/IS-SURESI.md bölüm 7): kanca kurulmadan önce harcanan süre, sahibin onayıyla bir kez.
 * `--onay` verilmezse yalnız önizleme basar, hiçbir şey yazmaz. Aynı `--anahtar` ikinci kez yazılmaz.
 *
 * Örnek: php artisan oturum-suresi:gecmis-yaz 45 --ay=2026-11 --dakika=204 --baslik="Web sitesi (geçmiş)" \
 *          --neden="Kanca öncesi oturum 6505bdd1, aktif turlar" --kim="Aydın onayı 06.11.2026" --anahtar=izgi-web-6505bdd1-aktif
 */
class OturumSuresiGecmisYaz extends Command
{
    protected $signature = 'oturum-suresi:gecmis-yaz {proje : Claw proje no} {--ay= : YYYY-MM (İstanbul)} {--dakika= : süre, dakika}
        {--baslik= : kaydın başlığı} {--neden= : neden (zorunlu)} {--kim= : kim, hangi onayla (zorunlu)} {--anahtar= : tekil anahtar (zorunlu)}
        {--onay : yaz (yoksa yalnız önizleme)}';

    protected $description = 'Kanca öncesi süreyi elle (geçmiş) kayıt olarak bir kez yazar; --onay olmadan önizler';

    public function handle(WorkTime $workTime): int
    {
        $project = Project::find((int) $this->argument('proje'));
        $minutes = (int) $this->option('dakika');
        $vals = ['ay' => (string) $this->option('ay'), 'neden' => trim((string) $this->option('neden')),
            'kim' => trim((string) $this->option('kim')), 'anahtar' => trim((string) $this->option('anahtar'))];
        if (! $project || $minutes <= 0 || ! WorkTime::validPeriod($vals['ay']) || in_array('', $vals, true)
            || preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $vals['anahtar']) !== 1) {
            $this->error('Proje, --ay=YYYY-MM, --dakika>0, --neden, --kim ve --anahtar (1–64 karakter, [A-Za-z0-9._:-]) zorunlu.');

            return self::FAILURE;
        }
        $title = trim((string) $this->option('baslik')) ?: 'Geçmiş kayıt (elle)';
        $exists = WorkEntry::where('manual_key', $vals['anahtar'])->first();
        $this->line("Proje #{$project->id} {$project->name} · {$vals['ay']} · {$minutes} dk (".round($minutes / 60, 2).' sa)');
        $this->line("Başlık: {$title}");
        $this->line("Neden: {$vals['neden']}");
        $this->line("Kim: {$vals['kim']}");
        if ($exists) {
            $this->warn("Bu anahtarla kayıt zaten var (#{$exists->id}, {$exists->seconds} sn). Yazılmaz.");

            return self::SUCCESS;
        }
        if (! $this->option('onay')) {
            $this->warn('Önizleme: yazılmadı. Yazmak için --onay ekleyin.');

            return self::SUCCESS;
        }
        [$entry, $new] = $workTime->recordManual($project, $vals['ay'], $minutes * 60, $title, $vals['neden'], $vals['kim'], $vals['anahtar']);
        $this->info($new ? "Yazıldı: kayıt #{$entry->id}." : "Zaten vardı: kayıt #{$entry->id}.");

        return self::SUCCESS;
    }
}
