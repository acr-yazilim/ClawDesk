<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ScheduledTask;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use App\Services\RunnerPresence;
use App\Services\ScheduledTasks\ScheduleCalculator;
use App\Services\ScheduledTasks\ScheduledRunActions;
use App\Services\ScheduledTasks\ScheduledTaskWriter;
use App\Services\UserNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Panel: kullanıcının KENDİ zamanlı görevleri (/api/admin/schedules*).
 *
 * Her kullanıcı yalnız kendi projelerine görev kurar ve yalnız kendi görevlerini
 * görür — yönetici dahil (RunnerPresence::projectsQuery ile aynı sahiplik).
 * Modül bayrağı kapalıyken bütün uçlar 404 döner. Tasarım: docs/ZAMANLI-YONETIM.md.
 */
class ScheduledTaskController extends Controller
{
    private const LOCAL_FORMAT = 'Y-m-d\TH:i';

    public function __construct(
        private ScheduleCalculator $calc,
        private RunnerPresence $presence,
        private UserNotifier $notifier,
        private ScheduledTaskWriter $writer,
    ) {}

    public function index(): JsonResponse
    {
        $this->ensureEnabled();
        $user = $this->user();

        $tasks = ScheduledTask::query()
            ->where('user_id', $user->id)
            ->with('project:id,name')
            ->orderByDesc('active')
            ->orderBy('next_run_at')
            ->get();

        $lastRuns = ScheduledTaskRun::query()
            ->whereIn('id', ScheduledTaskRun::query()
                ->selectRaw('MAX(id)')
                ->whereIn('scheduled_task_id', $tasks->pluck('id'))
                ->groupBy('scheduled_task_id'))
            ->with('todo:id,status,completed_at')
            ->get()
            ->keyBy('scheduled_task_id');

        $channel = $this->notifier->channelFor($user);

        return response()->json([
            'tasks' => $tasks->map(fn (ScheduledTask $t) => $this->taskPayload($t, $lastRuns->get($t->id)))->values(),
            'projects' => $this->presence->projectsQuery($user)->orderBy('name')->get(['id', 'name']),
            'telegram' => [
                'linked' => $channel !== null,
                'mode' => $channel['mode'] ?? null,
            ],
            // is_active NULL = sütun yüklenmemiş (varsayılanı true); kapı ScheduledTaskEngine::ownerMayRun ile aynı
            'subscription_active' => (bool) ($user->is_active ?? true) && $user->hasActiveSubscription(),
            'limits' => [
                'default_timezone' => config('zamanli.default_timezone'),
                'min_interval_minutes' => (int) config('zamanli.min_interval_minutes'),
                'max_reminders' => (int) config('zamanli.max_reminders'),
                'max_tasks' => (int) config('zamanli.max_tasks_per_user'),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureEnabled();
        $user = $this->user();

        if (ScheduledTaskWriter::limitDolu($user)) {
            return response()->json(['message' => 'Görev sınırına ulaştınız. Kullanmadığınız görevleri silin.'], 422);
        }

        $task = new ScheduledTask(['user_id' => $user->id]);
        $this->writer->fill($task, $request->all(), $user, creating: true);
        $task->save();

        return response()->json(['task' => $this->taskPayload($task->load('project:id,name'))], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->ensureEnabled();
        $task = $this->ownedTask($id);
        $this->writer->fill($task, $request->all(), $this->user(), creating: false);
        $task->save();

        return response()->json(['task' => $this->taskPayload($task->load('project:id,name'))]);
    }

    public function destroy(int $id): JsonResponse
    {
        $this->ensureEnabled();
        $this->ownedTask($id)->delete();

        return response()->json(['deleted' => true]);
    }

    /** "Şimdi çalıştır": görev bir sonraki dakikada tetiklenir; düzenli zamanlama sonra aynen sürer. */
    public function runNow(int $id): JsonResponse
    {
        $this->ensureEnabled();
        $task = $this->ownedTask($id);
        if (! $task->active) {
            return response()->json(['message' => 'Görev durdurulmuş. Önce görevi etkinleştirin.'], 422);
        }

        $task->next_run_at = now();
        $task->save();

        return response()->json(['task' => $this->taskPayload($task->load('project:id,name'))]);
    }

    public function runs(int $id): JsonResponse
    {
        $this->ensureEnabled();
        $task = $this->ownedTask($id);

        $runs = $task->runs()->with('todo:id,status,title,completed_at')->orderByDesc('scheduled_for')->limit(30)->get();

        return response()->json([
            'runs' => $runs->map(fn (ScheduledTaskRun $r) => $this->runPayload($r, $task))->values(),
        ]);
    }

    public function showRun(int $id): JsonResponse
    {
        $this->ensureEnabled();
        $run = $this->ownedRun($id);

        return response()->json(['run' => $this->runPayload($run, $run->task)]);
    }

    /** Panelden "Yaptım / 1 saat sonra / Yarın" — Telegram düğmesiyle aynı yol. */
    public function runAction(Request $request, int $id, ScheduledRunActions $actions): JsonResponse
    {
        $this->ensureEnabled();
        $data = $request->validate(['action' => ['required', Rule::in(array_keys(ScheduledRunActions::ACTIONS))]]);
        $run = $this->ownedRun($id);

        [$ok, $message] = $actions->apply($run, $data['action'], now());

        return response()->json(
            ['applied' => $ok, 'message' => $message, 'run' => $this->runPayload($run->fresh(), $run->task)],
            $ok ? 200 : 422
        );
    }

    // ── İç ───────────────────────────────────────────────────────────────────

    private function taskPayload(ScheduledTask $t, ?ScheduledTaskRun $lastRun = null): array
    {
        $tz = $t->timezone ?: config('zamanli.default_timezone');

        return [
            'id' => $t->id,
            'kind' => $t->kind,
            'title' => $t->title,
            'body' => $t->body,
            'schedule' => $t->isRecurring() ? 'recurring' : 'once',
            'cron' => $t->cron,
            'run_at' => $t->run_at?->copy()->setTimezone($tz)->format(self::LOCAL_FORMAT),
            'timezone' => $tz,
            'priority' => $t->priority,
            'read_only' => (bool) $t->read_only,
            'active' => (bool) $t->active,
            'next_run_at' => $t->next_run_at?->toIso8601String(),
            'next_run_local' => $t->next_run_at?->copy()->setTimezone($tz)->format('d.m.Y H:i'),
            'last_run_at' => $t->last_run_at?->toIso8601String(),
            'project' => $t->project ? ['id' => $t->project->id, 'name' => $t->project->name] : null,
            'last_run' => $lastRun ? $this->runPayload($lastRun, $t) : null,
        ];
    }

    private function runPayload(ScheduledTaskRun $r, ScheduledTask $task): array
    {
        $tz = $task->timezone ?: config('zamanli.default_timezone');
        $local = fn ($d) => $d?->copy()->setTimezone($tz)->format('d.m.Y H:i');

        return [
            'id' => $r->id,
            'task_id' => $task->id,
            'kind' => $task->kind,
            'outcome' => $r->outcome,
            'scheduled_for' => $r->scheduled_for?->toIso8601String(),
            'scheduled_for_local' => $local($r->scheduled_for),
            'delivery' => $r->delivery,
            'sent_count' => (int) $r->sent_count,
            'next_remind_local' => $local($r->next_remind_at),
            'acked_local' => $local($r->acked_at),
            // completed_at: liste turun gecikmesini kartla aynı yardımcıyla yazar (resources/js/lib/zamanli.js)
            'todo' => $r->todo ? ['id' => $r->todo->id, 'status' => $r->todo->status,
                'completed_at' => $r->todo->completed_at?->toIso8601String()] : null,
        ];
    }

    private function ownedTask(int $id): ScheduledTask
    {
        return ScheduledTask::where('user_id', $this->user()->id)->findOrFail($id);
    }

    private function ownedRun(int $id): ScheduledTaskRun
    {
        return ScheduledTaskRun::query()
            ->whereHas('task', fn ($q) => $q->where('user_id', $this->user()->id))
            ->with('task')
            ->findOrFail($id);
    }

    private function user(): User
    {
        return Auth::guard('web')->user();
    }

    private function ensureEnabled(): void
    {
        abort_unless((bool) config('zamanli.enabled'), 404);
    }
}
