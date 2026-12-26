<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Runner nabzı — proje bazlı "son görülme".
 *
 * Nabız ayrı bir mesajdan değil, runner'ın zaten yaptığı ajan API
 * isteklerinden ölçülür: proje anahtarıyla gelen her /api/dev isteği o
 * projeye damga vurur. Bilgisayardan ek bilgi gelmez; nabzın sahibi projenin
 * sahibidir. Kullanıcının runner'ı = sahibi olduğu projelerden en taze damga.
 */
class RunnerPresence
{
    /** Aynı projeye en çok bu sıklıkla yazılır (runner turunda çok istek var). */
    public const TOUCH_THROTTLE_SECONDS = 60;

    public function touch(Project $project): void
    {
        $now = now();

        // Proje zaten yüklü: damga tazeyse veritabanına hiç gidilmez
        $seen = $project->runner_last_seen_at;
        if ($seen && $seen->gt($now->copy()->subSeconds(self::TOUCH_THROTTLE_SECONDS))) {
            return;
        }

        // updated_at'e DOKUNMADAN, dakikada en çok bir yazma
        try {
            DB::table('projects')
                ->where('id', $project->id)
                ->where(function ($q) use ($now) {
                    $q->whereNull('runner_last_seen_at')
                        ->orWhere('runner_last_seen_at', '<', $now->copy()->subSeconds(self::TOUCH_THROTTLE_SECONDS));
                })
                ->update(['runner_last_seen_at' => $now]);
        } catch (QueryException $e) {
            // Nabız yan etkidir: satır kilitliyse ya da bağlantı koptuysa (6.10.2026 taşıma günü: 1205 kilit bekleme
            // süresi) ajanın asıl isteği 500 ile düşmez; sonraki istek damgayı yeniden dener. touch() yalnız
            // TodoApiController::auth() içinden, işlem (transaction) dışında çağrılır.
            Log::warning('Runner nabzı yazılamadı', ['project_id' => $project->id, 'hata' => $e->getMessage()]);
        }
    }

    /** Kullanıcının projeleri (birincil yöneticiye sahipsiz eski projeler de). */
    public function projectsQuery(User $user): Builder
    {
        $primary = User::primaryAdmin();

        return Project::query()->where(function ($q) use ($user, $primary) {
            $q->where('created_by', $user->id);
            if ($primary && (int) $primary->id === (int) $user->id) {
                $q->orWhereNull('created_by');
            }
        });
    }

    /** Runner'ın en az bir kez gördüğü projeler (izlenen küme). */
    public function servedProjectsQuery(User $user): Builder
    {
        return $this->projectsQuery($user)->whereNotNull('runner_last_seen_at');
    }

    public function lastSeen(User $user): ?Carbon
    {
        $value = $this->servedProjectsQuery($user)->max('runner_last_seen_at');

        return $value ? Carbon::parse($value) : null;
    }

    /**
     * Runner'ın ALMASI gereken ya da elinde olan iş sayısı — onay kapısıyla
     * (TodoApiController::applyApprovalGate) aynı anlam: açık iş, onaylıysa ya
     * da (insan onayı modu kapalı VE portalsız) ise alınabilir; ayrıca devam
     * eden ve kararı verilmiş (sürdürülecek) işler.
     */
    public function pendingCount(User $user): int
    {
        $projectIds = $this->servedProjectsQuery($user)->pluck('id');
        if ($projectIds->isEmpty()) {
            return 0;
        }

        return Todo::query()
            ->join('projects', 'projects.id', '=', 'todos.project_id')
            ->whereIn('todos.project_id', $projectIds)
            ->where(function ($q) {
                $q->where('todos.status', 'in_progress')
                    ->orWhere(function ($d) {
                        $d->where('todos.status', 'decision')->whereNotNull('todos.decision_answer');
                    })
                    ->orWhere(function ($o) {
                        $o->where('todos.status', 'open')->where(function ($g) {
                            $g->where('todos.approved', true)
                                ->orWhere(function ($t) {
                                    $t->where('projects.human_approval', false)->whereNull('todos.portal_id');
                                });
                        });
                    });
            })
            ->count();
    }

    /**
     * Panel için özet. state:
     *   never  — runner bu kullanıcının hiçbir projesine hiç bağlanmadı
     *   online — son görülme eşiğin içinde
     *   silent — eşik aşıldı
     */
    public function status(User $user): array
    {
        $settings = $user->notificationSettingsOrDefault();
        $threshold = (int) $settings->runner_silent_minutes;
        $lastSeen = $this->lastSeen($user);

        $state = 'never';
        if ($lastSeen) {
            $state = $lastSeen->lt(now()->subMinutes($threshold)) ? 'silent' : 'online';
        }

        $projects = $this->projectsQuery($user)
            ->orderByDesc('runner_last_seen_at')
            ->get(['id', 'name', 'runner_last_seen_at'])
            ->map(fn (Project $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'last_seen_at' => $p->runner_last_seen_at?->toIso8601String(),
            ])->values()->all();

        return [
            'state' => $state,
            'last_seen_at' => $lastSeen?->toIso8601String(),
            'silent_after_minutes' => $threshold,
            'pending' => $this->pendingCount($user),
            'projects' => $projects,
        ];
    }

    /**
     * Bekçinin bakacağı kullanıcılar: runner'ın gördüğü en az bir projesi olan
     * sahipler (sahipsiz eski proje varsa birincil yönetici).
     */
    public function watchedUsers()
    {
        $ownerIds = Project::whereNotNull('runner_last_seen_at')->distinct()->pluck('created_by');

        $ids = $ownerIds->filter()->map(fn ($id) => (int) $id);
        if ($ownerIds->contains(null) && ($primary = User::primaryAdmin())) {
            $ids->push((int) $primary->id);
        }

        return User::whereIn('id', $ids->unique()->values())->with('notificationSettings')->get();
    }
}
