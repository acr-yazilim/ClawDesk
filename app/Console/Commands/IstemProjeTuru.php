<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\PromptJob;
use App\Models\ScheduledTask;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Projenin türünü değiştirir (docs/ISTEM-ISI.md 3.1): code (todo projesi, varsayılan) ya da prompt (istem projesi).
 * Tür yalnız bu komutla değişir; panelde ve API'de alanı yazan yol yoktur. Bayrak (ISTEM_ISLERI) kapalıyken de çalışır.
 *
 * İstem projesinde todo yoktur. Bu yüzden prompt'a yalnız HİÇ todo'su olmayan (bitmiş ya da kapanmış todo'su da olmayan),
 * etkin müşteri portalı ve etkin zamanlı runner işi bulunmayan proje çevrilir. code'a çevirmeden önce bitmemiş (queued,
 * running) ya da alındı bildirilmemiş (completed) istem işi kalmamalıdır. Denetim ve yazma proje satırı kilitliyken yapılır.
 *
 * Örnek: php artisan istem:proje-turu 42 prompt
 */
class IstemProjeTuru extends Command
{
    protected $signature = 'istem:proje-turu {proje : Proje kimliği (sayı)} {tur : code|prompt}';

    protected $description = 'Projenin türünü değiştirir: code (todo projesi) ya da prompt (istem projesi).';

    public function handle(): int
    {
        $tur = (string) $this->argument('tur');
        if (! in_array($tur, [Project::KIND_CODE, Project::KIND_PROMPT], true)) {
            $this->error('Tür code ya da prompt olmalı.');

            return self::FAILURE;
        }
        $id = (string) $this->argument('proje');
        if (! ctype_digit($id)) {
            $this->error('Proje kimliği bir sayı olmalı.');

            return self::FAILURE;
        }

        [$ok, $mesaj] = DB::transaction(function () use ($id, $tur) {
            $p = Project::query()->whereKey((int) $id)->lockForUpdate()->first();
            if (! $p) {
                return [false, 'Proje bulunamadı.'];
            }
            $simdiki = $p->kind ?: Project::KIND_CODE;
            if ($simdiki === $tur) {
                return [true, "Proje #{$p->id} zaten {$tur} türünde."];
            }

            if ($tur === Project::KIND_PROMPT) {
                // İstem projesinde hiç todo bulunmaz: bitmiş ya da kapanmış todo da (panelden yeniden açılabilirdi) engeldir
                $isSayisi = $p->todos()->count();
                if ($isSayisi > 0) {
                    return [false, "Projede {$isSayisi} iş (todo) var; istem projesi hiç todo'su olmayan projeden kurulur. Yeni bir proje açın."];
                }
                $portal = $p->portals()->where('is_active', true)->count();
                if ($portal > 0) {
                    return [false, "Projede {$portal} etkin müşteri portalı var; önce kapatın."];
                }
                $gorev = ScheduledTask::query()->where('project_id', $p->id)
                    ->where('kind', ScheduledTask::KIND_JOB)->where('active', true)->count();
                if ($gorev > 0) {
                    return [false, "Projede {$gorev} etkin zamanlı runner işi var; önce durdurun."];
                }
            } else {
                $istem = PromptJob::query()->where('project_id', $p->id)
                    ->whereIn('status', [PromptJob::QUEUED, PromptJob::RUNNING, PromptJob::COMPLETED])->count();
                if ($istem > 0) {
                    return [false, "Projede {$istem} bitmemiş ya da alındı bildirilmemiş istem işi var; önce bitmesini bekleyin ya da iptal edin."];
                }
            }

            $p->forceFill(['kind' => $tur])->save();

            return [true, "Proje #{$p->id} artık {$tur} türünde."];
        });

        if (! $ok) {
            $this->error($mesaj);

            return self::FAILURE;
        }
        $this->info($mesaj);

        return self::SUCCESS;
    }
}
