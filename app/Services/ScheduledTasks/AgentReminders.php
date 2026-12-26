<?php

namespace App\Services\ScheduledTasks;

use App\Models\Project;
use App\Models\ScheduledTask;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Ajan API'sinden (proje anahtarıyla) hatırlatma ekleme — docs/ZAMANLI-YONETIM.md 5.3.
 *
 * Örnek: yayın adımı her video için "Studio'da bitiş ekranını koy" hatırlatmasını
 * kendisi ekler. Bilinçli sınırlar:
 *   • Yalnız TEK SEFERLİK HATIRLATMA: yapay zekâ çalıştıran runner işi ve yinelenen
 *     görev bu yoldan kurulamaz (kandırılan bir ajan kendine iş döngüsü açamasın).
 *     Onlar yalnız panelden, insan eliyle kurulur.
 *   • Hatırlatma projenin SAHİBİNE gider; görev sahibin görev sınırına sayılır.
 *   • Aynı proje + başlık + zaman için ikinci istek yeni kayıt açmaz (tekrar koşan
 *     betik çift hatırlatma üretmez).
 */
class AgentReminders
{
    public function __construct(private ScheduleCalculator $calc) {}

    /** Dönüş: [görev, yeni mi]. */
    public function create(Project $project, array $data): array
    {
        $owner = $project->effectiveOwner();
        if (! $owner) {
            throw ValidationException::withMessages(['project' => 'Projenin sahibi yok.']);
        }

        $tz = $data['timezone'] ?? config('zamanli.default_timezone');
        // Saat farkı yazılıysa (2026-10-21T10:00:00+03:00) o kazanır; yoksa görevin saat dilimi
        $runAt = Carbon::parse($data['run_at'], $tz)->seconds(0)->utc();
        if ($runAt->lte(now())) {
            throw ValidationException::withMessages(['run_at' => 'Zaman gelecekte olmalı.']);
        }
        if ($runAt->year >= 2037) {
            throw ValidationException::withMessages(['run_at' => 'Zaman 2037\'den önce olmalı.']);
        }

        $title = trim($data['title']);
        $existing = ScheduledTask::query()
            ->where('project_id', $project->id)
            ->where('kind', ScheduledTask::KIND_REMINDER)
            ->whereNull('cron')
            ->where('title', $title)
            ->where('run_at', $runAt)
            ->first();
        if ($existing) {
            return [$existing, false];
        }

        if (ScheduledTask::where('user_id', $owner->id)->count() >= (int) config('zamanli.max_tasks_per_user', 100)) {
            throw ValidationException::withMessages(['title' => 'Proje sahibinin görev sınırı dolu.']);
        }

        $task = new ScheduledTask([
            'user_id' => $owner->id,
            'project_id' => $project->id,
            'kind' => ScheduledTask::KIND_REMINDER,
            'title' => $title,
            'body' => $data['body'] ?? null,
            'timezone' => $tz,
            'active' => true,
        ]);
        $task->run_at = $runAt;
        $task->next_run_at = $this->calc->nextAfter($task, now());
        $task->save();

        return [$task, true];
    }
}
