<?php

namespace App\Console\Commands;

use App\Models\TodoAttempt;
use App\Models\WorkEntry;
use App\Services\WorkTime;
use Illuminate\Console\Command;

/**
 * İş süresi gece uzlaştırması (docs/IS-SURESI.md bölüm 6) — her gece, TEK düğümde, tekrar koşulabilir.
 *
 * 1. Başarıyla bırakılmış (`done`) ama süre kaydı yazılamamış denemeyi yazar (kayıt hatası kira akışını düşürmez,
 *    yalnız günlüğe gider). Kayıt (deneme + ay) tekildir: aynı deneme ikinci kez yazılmaz.
 * 2. Tahminsiz asıl işte faturalanan süre ölçülene eşittir. Yayın arasında eski kodun faturalanan alanı boş bıraktığı
 *    kaydı bu kurala çeker (yalnız bu durumdaki kayıt; tahmine bağlı ve tahmin turu kaydına dokunulmaz).
 */
class IsSuresiUzlastir extends Command
{
    protected $signature = 'is-suresi:uzlastir';

    protected $description = 'Yazılamamış iş süresi kayıtlarını tamamlar (tekrar koşulabilir).';

    public function handle(WorkTime $workTime): int
    {
        $eksik = TodoAttempt::query()
            ->where('status', TodoAttempt::RELEASED)
            ->where('end_reason', 'done')
            ->where('ended_at', '>=', now()->subDays((int) config('is_suresi.uzlastirma_gun', 7)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('work_entries')->whereColumn('work_entries.todo_attempt_id', 'todo_attempts.id'))
            ->orderBy('id')
            ->limit(500)
            ->get();
        foreach ($eksik as $attempt) {
            $workTime->recordReleased($attempt);
        }

        // Yalnız runner kaydı: oturum kaydında faturalanan 0 olabilir (paralel çakışma, bölüm 7)
        $duzeltilen = WorkEntry::runner()
            ->where('phase', WorkEntry::PHASE_WORK)
            ->whereNull('todo_estimate_id')
            ->where('billable_seconds', 0)
            ->where('over_seconds', 0)
            ->where('seconds', '>', 0)
            ->update(['billable_seconds' => \Illuminate\Support\Facades\DB::raw('seconds')]);

        $this->info("Yazılan eksik deneme: {$eksik->count()} · faturalanan alanı tamamlanan kayıt: {$duzeltilen}");

        return self::SUCCESS;
    }
}
