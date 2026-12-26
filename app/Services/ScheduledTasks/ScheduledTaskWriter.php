<?php

namespace App\Services\ScheduledTasks;

use App\Models\ScheduledTask;
use App\Models\User;
use App\Services\RunnerPresence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Zamanlı görevin alanlarını doğrulayıp doldurur — TEK YER. Panel (ScheduledTaskController) ve yapay zekâ önerisinin
 * onayı (App\Services\Ai\AiProposalService) aynı kuralla görev kurar. Sahiplik: yalnız kullanıcının kendi projesi.
 * Hata: ValidationException (panelde 422).
 */
class ScheduledTaskWriter
{
    public const LOCAL_FORMAT = 'Y-m-d\TH:i';

    public function __construct(
        private ScheduleCalculator $calc,
        private RunnerPresence $presence,
    ) {}

    /** Görev başına doğrulama kuralları (öneri ön denetimi de kullanır) */
    public static function rules(): array
    {
        return [
            'kind' => ['required', Rule::in(ScheduledTask::KINDS)],
            'project_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:5000'],
            'schedule' => ['required', Rule::in(['once', 'recurring'])],
            // Üst sınır: TIMESTAMP sütunu 2038'de biter
            'run_at' => ['required_if:schedule,once', 'nullable', 'date_format:'.self::LOCAL_FORMAT, 'before:2037-12-31'],
            'cron' => ['required_if:schedule,recurring', 'nullable', 'string', 'max:120'],
            'timezone' => ['nullable', 'string', Rule::in(timezone_identifiers_list())],
            'priority' => ['nullable', Rule::in(ScheduledTask::PRIORITIES)],
            'read_only' => ['nullable', 'boolean'],
            'active' => ['nullable', 'boolean'],
        ];
    }

    public function fill(ScheduledTask $task, array $input, User $user, bool $creating): void
    {
        $data = Validator::make($input, self::rules())->validate();

        // Sahiplik: yalnız kendi projesi (başkasının proje kimliği "bulunamadı" sayılır)
        if (! $this->presence->projectsQuery($user)->whereKey($data['project_id'])->exists()) {
            throw ValidationException::withMessages(['project_id' => 'Proje bulunamadı.']);
        }
        // İstem projesinde todo yoktur (docs/ISTEM-ISI.md 3.1): runner işi kurulamaz; hatırlatma serbest
        if ($data['kind'] === ScheduledTask::KIND_JOB
            && \App\Models\Project::query()->find($data['project_id'])?->isPromptProject()) {
            throw ValidationException::withMessages(['project_id' => 'İstem projesinde zamanlı runner işi kurulamaz.']);
        }

        $tz = $data['timezone'] ?? $task->timezone ?? config('zamanli.default_timezone');
        $active = array_key_exists('active', $data) && $data['active'] !== null ? (bool) $data['active'] : ($creating ? true : $task->active);

        $task->fill([
            'project_id' => (int) $data['project_id'],
            'kind' => $data['kind'],
            'title' => trim($data['title']),
            'body' => $data['body'] ?? null,
            'timezone' => $tz,
            'priority' => $data['priority'] ?? ($task->priority ?: 'medium'),
            'read_only' => array_key_exists('read_only', $data) && $data['read_only'] !== null ? (bool) $data['read_only'] : ($creating ? true : $task->read_only),
            'active' => $active,
        ]);

        if ($data['schedule'] === 'recurring') {
            $cron = preg_replace('/\s+/', ' ', trim((string) $data['cron']));
            if ($error = $this->calc->cronError($cron, $tz)) {
                throw ValidationException::withMessages(['cron' => $error]);
            }
            $task->cron = $cron;
            $task->run_at = null;
        } else {
            $runAt = Carbon::createFromFormat(self::LOCAL_FORMAT, $data['run_at'], $tz)->seconds(0)->utc();
            // Geçmiş zaman yalnız tetiklenmiş görevin DEĞİŞMEYEN zamanıysa kabul (başlık düzeltmesi gibi)
            $unchanged = ! $creating && $task->run_at && $task->run_at->equalTo($runAt);
            if ($active && $runAt->lte(now()) && ! $unchanged) {
                throw ValidationException::withMessages(['run_at' => 'Seçilen zaman geçmişte. İleri bir zaman seçin.']);
            }
            $task->cron = null;
            $task->run_at = $runAt;
        }

        $task->next_run_at = $active ? $this->calc->nextAfter($task, now()) : null;
    }

    /**
     * Kaydetmeden ön denetim (yapay zekâ önerisi anında): kurallar + cron geçerliliği + tek seferlikte gelecek zaman.
     * Sahiplik ve sınır onayda yeniden denetlenir (fill).
     */
    public function precheck(array $input): void
    {
        $data = Validator::make($input, self::rules())->validate();
        $tz = $data['timezone'] ?? config('zamanli.default_timezone');
        if ($data['schedule'] === 'recurring') {
            if ($error = $this->calc->cronError(preg_replace('/\s+/', ' ', trim((string) $data['cron'])), $tz)) {
                throw ValidationException::withMessages(['cron' => $error]);
            }
        } elseif (Carbon::createFromFormat(self::LOCAL_FORMAT, $data['run_at'], $tz)->seconds(0)->lte(now())) {
            throw ValidationException::withMessages(['run_at' => 'Seçilen zaman geçmişte. İleri bir zaman seçin.']);
        }
    }

    /** Kullanıcının görev sınırı dolu mu (panel ve öneri onayı aynı sınır) */
    public static function limitDolu(User $user): bool
    {
        return ScheduledTask::where('user_id', $user->id)->count() >= (int) config('zamanli.max_tasks_per_user', 100);
    }
}
