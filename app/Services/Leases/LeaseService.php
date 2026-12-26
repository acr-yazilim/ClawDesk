<?php

namespace App\Services\Leases;

use App\Models\Project;
use App\Models\Runner;
use App\Models\Todo;
use App\Models\TodoAttempt;
use App\Services\Decisions\DecisionService;
use App\Services\Decisions\DecisionTelegram;
use App\Services\Estimates\EstimateService;
use App\Services\WorkTime;
use App\Models\WorkEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Atomik iş alma / iş kirası — TEK KAYNAK (docs/IS-KIRASI.md).
 *
 * Runner işi kendisi seçmez: claim() proje satırını kilitler, kapasiteye bakar, onay
 * kapısından geçen ilk işi in_progress yapar ve o denemeye özel geçici bir İŞ ANAHTARI
 * (dpa_…) verir. Ajan bu anahtarla yalnız kendi işine yazabilir (writeDenied). Kira
 * dolarsa iş kendiliğinden yeniden sıraya GİRMEZ: yarım iş kaybolan bilgisayarda kalmış
 * olabilir; iş `decision` olur ve sahibine sorulur (handOff).
 */
class LeaseService
{
    /** Kapasite sayımında "runner'ın elinde" sayılan statü (eski runner'ların işi dahil). */
    private const BUSY_STATUS = 'in_progress';

    /** Tahminsiz biten tahmin turu bu sayıya ulaşınca sahibine sorulur. */
    private const ESTIMATE_RETRIES = 3;

    public function __construct(
        private WorkTime $workTime,
        private DecisionService $decisions,
        private DecisionTelegram $decisionTelegram,
        private EstimateService $estimates,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('kira.enabled');
    }

    // ── Kimlik ───────────────────────────────────────────────────────────────

    /** İş anahtarından AKTİF denemeyi bulur (bırakılmış/süresi geçmiş anahtar kimlik doğrulamaz). */
    public function attemptForKey(string $key): ?TodoAttempt
    {
        if (! self::enabled() || ! TodoAttempt::isAttemptKey($key)) {
            return null;
        }

        return TodoAttempt::query()
            ->where('key_hash', TodoAttempt::hashKey($key))
            ->where('status', TodoAttempt::ACTIVE)
            ->with('project.owner')
            ->first();
    }

    /** Runner son görülme (dakikada en çok bir yazma). */
    public function touchRunner(Project $project, string $uid, ?string $engine = null, ?string $version = null): void
    {
        if (! Runner::validUid($uid)) {
            return;
        }

        $runner = Runner::firstOrNew(['project_id' => $project->id, 'runner_uid' => $uid]);
        $throttle = (int) config('kira.presence_throttle_seconds', 60);
        if ($runner->exists && $runner->last_seen_at && $runner->last_seen_at->gt(now()->subSeconds($throttle))) {
            return;
        }

        $runner->fill(array_filter([
            'engine' => $engine ? mb_substr($engine, 0, 24) : null,
            'version' => $version ? mb_substr($version, 0, 24) : null,
        ]));
        $runner->last_seen_at = now();
        $runner->save();
    }

    // ── İş alma ──────────────────────────────────────────────────────────────

    /**
     * Tek işi kilitli verir. Dönüş: ['attempt' => ?TodoAttempt, 'key' => ?string,
     * 'todo' => ?Todo, 'reason' => claimed|busy|empty|paused].
     *
     * Aynı runner aynı `request_id` ile tekrar sorarsa (yanıt kaybolduysa) YENİ iş
     * almaz: aynı deneme yeni anahtarla döner.
     *
     * Paket portalının işi (docs/IS-SURESI.md bölüm 6) kabul edilmiş tahmini yoksa `estimate` türünde verilir ve
     * yalnız tahmin turunu yapabilen runner'a (`$estimateCapable`) gider. Aşama ve kabul edilmiş tahmin deneme
     * açılırken sabitlenir: faturalanır mı sonradan değişmez.
     */
    public function claim(Project $project, string $runnerUid, ?string $requestId = null, bool $estimateCapable = false): array
    {
        // Süresi geçen kiralar önce kapanır (bildirimler işlem dışında)
        $this->expireStale($project->id);

        return DB::transaction(function () use ($project, $runnerUid, $requestId, $estimateCapable) {
            $p = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();

            // İstem projesinde todo verilmez (docs/ISTEM-ISI.md 3.1): tür kilit altında yeniden okunur. Tür, istek
            // denetleyicide okunduktan sonra istem:proje-turu ile değişmiş olabilir (Astra, 3. tur).
            if ($p->isPromptProject()) {
                return $this->result(null, null, null, 'empty');
            }

            if ($requestId !== null) {
                $same = TodoAttempt::query()
                    ->where('project_id', $p->id)
                    ->where('runner_uid', $runnerUid)
                    ->where('request_id', $requestId)
                    ->where('status', TodoAttempt::ACTIVE)
                    ->where('lease_expires_at', '>', now())
                    ->latest('id')
                    ->first();
                if ($same) {
                    $key = $this->newKey();
                    $same->update(['key_hash' => TodoAttempt::hashKey($key), 'lease_expires_at' => $this->leaseEnd()]);

                    return $this->result($same, $key, $same->todo, 'claimed');
                }
            }

            // İş alımı panelden durdurulduysa yeni iş verilmez (§ 3.7). Yukarıdaki tekrar dalı bilerek
            // önce gelir: yanıtı kaybolan runner zaten verilmiş işini geri alır, iş yarıda kalmaz.
            if (! $p->acceptsWork()) {
                return $this->result(null, null, null, 'paused');
            }

            $liveTodoIds = $this->liveTodoIds($p->id);
            $busy = collect($liveTodoIds)
                ->merge($p->todos()->where('status', self::BUSY_STATUS)->pluck('id'))
                ->unique()
                ->count();
            if ($busy >= max(1, (int) $p->max_parallel)) {
                return $this->result(null, null, null, 'busy');
            }

            [$todo, $kind] = $this->pickDecision($p, $runnerUid, $liveTodoIds, $estimateCapable)
                ?? $this->pickOpen($p, $liveTodoIds, $estimateCapable)
                ?? [null, null];
            if (! $todo) {
                return $this->result(null, null, null, 'empty');
            }

            // Paket işi: kabul edilmiş tahmin yoksa salt-okur tahmin turu; varsa asıl iş o tahmine bağlanır
            $phase = WorkEntry::PHASE_WORK;
            $estimateId = null;
            if ($this->estimates->required($todo)) {
                $accepted = $this->estimates->accepted($todo);
                if ($accepted) {
                    $estimateId = $accepted->id;
                } else {
                    [$kind, $phase] = [TodoAttempt::KIND_ESTIMATE, WorkEntry::PHASE_ESTIMATE];
                }
            }

            $todo->status = self::BUSY_STATUS;
            $todo->save();

            $key = $this->newKey();
            $attempt = TodoAttempt::create([
                'todo_id' => $todo->id,
                'project_id' => $p->id,
                'runner_uid' => $runnerUid,
                'kind' => $kind,
                'phase' => $phase,
                'todo_estimate_id' => $estimateId,
                'key_hash' => TodoAttempt::hashKey($key),
                'generation' => (int) TodoAttempt::where('todo_id', $todo->id)->max('generation') + 1,
                'request_id' => $requestId,
                'status' => TodoAttempt::ACTIVE,
                'lease_expires_at' => $this->leaseEnd(),
            ]);

            return $this->result($attempt, $key, $todo, 'claimed');
        });
    }

    /**
     * Karar cevabı verilmiş iş. Son alan runner'a öncelik: başka runner cevaptan sonra
     * `decision_preference_minutes` bekler (oturum kaydı ilk bilgisayardadır).
     */
    private function pickDecision(Project $p, string $runnerUid, array $liveTodoIds, bool $estimateCapable): ?array
    {
        $q = $p->todos()
            ->where('status', 'decision')
            ->whereNotNull('decision_answer')
            ->whereNotIn('id', $liveTodoIds);
        $this->applyGates($q, $p, $estimateCapable);

        $window = now()->subMinutes((int) config('kira.decision_preference_minutes', 10));
        foreach ($q->orderBy('decision_answered_at')->orderBy('id')->limit(20)->lockForUpdate()->get() as $todo) {
            $last = TodoAttempt::where('todo_id', $todo->id)->latest('id')->first();
            $mine = ! $last || $last->runner_uid === $runnerUid;
            if ($mine || ! $todo->decision_answered_at || $todo->decision_answered_at->lte($window)) {
                return [$todo, TodoAttempt::KIND_DECISION];
            }
        }

        return null;
    }

    /** Açık iş — eski akışın status=open listesiyle aynı sıra (Todo::scopeInQueueOrder): öncelik, eski önce. */
    private function pickOpen(Project $p, array $liveTodoIds, bool $estimateCapable): ?array
    {
        $q = $p->todos()->where('status', 'open')->whereNotIn('id', $liveTodoIds);
        $this->applyGates($q, $p, $estimateCapable);

        $todo = $q->inQueueOrder()->lockForUpdate()->first();

        return $todo ? [$todo, TodoAttempt::KIND_WORK] : null;
    }

    /**
     * İş çekme kapıları — TodoApiController::applyApprovalGate ve developer/deployer
     * kapısıyla AYNI anlam: insan onayı modunda yalnız onaylı; aksi halde onaylı ya da
     * portalsız; kod yazan/deploy eden ajan yalnız onaylı işi görür. Tahmin turunu yapamayan
     * runner, tahmini gereken paket işini görmez.
     */
    private function applyGates(Builder|\Illuminate\Database\Eloquent\Relations\HasMany $q, Project $p, bool $estimateCapable = false): void
    {
        if (! $estimateCapable) {
            EstimateService::excludeNeedingEstimate($q);
        }
        if ($p->human_approval) {
            $q->where('approved', true);
        } else {
            $q->where(fn ($s) => $s->where('approved', true)->orWhereNull('portal_id'));
        }
        $q->where(fn ($s) => $s->whereNull('assigned_agent')
            ->orWhereNotIn('assigned_agent', ['developer', 'deployer'])
            ->orWhere('approved', true));
    }

    // ── Kira ─────────────────────────────────────────────────────────────────

    public function renew(TodoAttempt $attempt): bool
    {
        if (! $attempt->isLive()) {
            return false;
        }

        // Koşullu: süresi o an dolan kira diriltilmez
        return TodoAttempt::query()
            ->whereKey($attempt->id)
            ->where('status', TodoAttempt::ACTIVE)
            ->where('lease_expires_at', '>', now())
            ->update(['lease_expires_at' => $this->leaseEnd(), 'updated_at' => now()]) === 1;
    }

    /** Runner işi bıraktı. İş hâlâ in_progress ise (bitirilmeden bırakıldı) sahibine sorulur. */
    public function release(TodoAttempt $attempt, string $reason = 'done'): void
    {
        $closed = TodoAttempt::query()
            ->whereKey($attempt->id)
            ->where('status', TodoAttempt::ACTIVE)
            ->update([
                'status' => TodoAttempt::RELEASED,
                'ended_at' => now(),
                'end_reason' => mb_substr($reason, 0, 32),
                'updated_at' => now(),
            ]);

        if ($closed === 1) {
            // İş süresi (docs/IS-SURESI.md): yalnız Claude'un başarıyla bittiği deneme sayılır
            if ($reason === 'done') {
                $this->recordWork(fn () => $this->workTime->recordReleased($attempt->fresh()));
            }
            $todo = $attempt->todo()->first();
            if ($todo && $todo->status === self::BUSY_STATUS && ! TodoAttempt::liveFor($todo->id)) {
                $attempt->kind === TodoAttempt::KIND_ESTIMATE
                    ? $this->estimateTurnFailed($todo)
                    : $this->handOff($todo, 'released_unfinished');
            }
        }
    }

    /** Süre kaydı kira akışını ASLA düşürmez; hata günlüğe gider (günlük analizi iş açar). */
    private function recordWork(callable $write): void
    {
        try {
            $write();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Süresi dolan kiralar: deneme `expired`, iş hâlâ in_progress ise sahibine karar. Dönüş: kapanan sayı. */
    public function expireStale(?int $projectId = null): int
    {
        if (! self::enabled()) {
            return 0;
        }

        $stale = TodoAttempt::query()
            ->where('status', TodoAttempt::ACTIVE)
            ->where('lease_expires_at', '<=', now())
            ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
            ->limit(200)
            ->get();

        $count = 0;
        foreach ($stale as $attempt) {
            $closed = TodoAttempt::query()
                ->whereKey($attempt->id)
                ->where('status', TodoAttempt::ACTIVE)
                ->update(['status' => TodoAttempt::EXPIRED, 'ended_at' => now(), 'end_reason' => 'lease_expired', 'updated_at' => now()]);
            if ($closed !== 1) {
                continue; // başka bir koşu kapattı
            }
            $count++;

            $todo = $attempt->todo()->first();
            // İş runner'ın elinden çıkmışsa (ajan bitirdi, yalnız "bıraktım" bildirimi kayboldu) süre son
            // kira yenilemesine kadar sayılır. İş hâlâ in_progress ise runner yarıda kaybolmuştur: sayılmaz.
            if ($todo && $todo->status !== self::BUSY_STATUS) {
                $this->recordWork(fn () => $this->workTime->recordLastSignal($attempt));
            }
            if ($todo && $todo->status === self::BUSY_STATUS && ! TodoAttempt::liveFor($todo->id)) {
                $attempt->kind === TodoAttempt::KIND_ESTIMATE
                    ? $this->estimateTurnFailed($todo)
                    : $this->handOff($todo, 'lease_expired');
            }
        }

        // Katı modda kirasız in_progress iş sahipsizdir (kira düzeninden önce başlamış ve
        // runner'ı kaybolmuş): projeyi sonsuza dek "dolu" göstermesin, sahibine sorulsun.
        $orphans = Todo::query()
            ->where('status', self::BUSY_STATUS)
            ->whereIn('project_id', Project::query()->where('lease_mode', 'strict')->select('id'))
            ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
            ->where('updated_at', '<=', now()->subMinutes((int) config('kira.lease_minutes', 10)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('todo_attempts')
                ->whereColumn('todo_attempts.todo_id', 'todos.id')
                ->where('todo_attempts.status', TodoAttempt::ACTIVE)
                ->where('todo_attempts.lease_expires_at', '>', now()))
            ->limit(100)
            ->get();
        foreach ($orphans as $todo) {
            $this->handOff($todo, 'no_lease');
            $count++;
        }

        return $count;
    }

    /**
     * Tahmin turu tahminsiz bitti (ajan tahmin üretemedi ya da runner kayboldu). Tur salt-okur olduğu için yarım değişiklik
     * kalmaz: iş kendiliğinden sıraya döner. Üst üste `ESTIMATE_RETRIES` tur tahminsiz biterse sahibine sorulur (panelden
     * tahmini elle yazar ya da işi kapatır); sonsuz deneme olmaz.
     */
    private function estimateTurnFailed(Todo $todo): void
    {
        $son = \App\Models\TodoEstimate::where('todo_id', $todo->id)->max('created_at');
        $bos = TodoAttempt::where('todo_id', $todo->id)->where('kind', TodoAttempt::KIND_ESTIMATE)
            ->whereIn('status', [TodoAttempt::RELEASED, TodoAttempt::EXPIRED])
            ->when($son, fn ($q) => $q->where('created_at', '>', $son))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('todo_estimates')->whereColumn('todo_estimates.todo_attempt_id', 'todo_attempts.id'))
            ->count();

        if ($bos < self::ESTIMATE_RETRIES) {
            $todo->forceFill(['status' => 'open'])->save();
            $todo->comments()->create(['body' => "📏 Tahmin turu tahminsiz bitti ({$bos}/".self::ESTIMATE_RETRIES."); iş yeniden sıraya alındı.", 'author' => 'system']);

            return;
        }

        $question = 'Ajan bu iş için '.self::ESTIMATE_RETRIES.' denemede süre tahmini üretemedi. Panelden tahmini elle yazın ya da işi kapatın.';
        // Sahibin kararı: portal işinde de portal cevaplayamaz (04.11.2026)
        $this->decisions->open($todo, $question, [], null, target: DecisionService::TARGET_OWNER);
        $todo->comments()->create(['body' => '📏 '.$question, 'author' => 'system']);
        $project = $todo->project()->first();
        if ($project) {
            $this->decisionTelegram->notifyHandOff($project, $todo,
                '📏 <b>Tahmin üretilemedi</b> — #'.$todo->id.' '.e($todo->title)."\n".'Proje: '.e($project->name)."\n\n".e($question)
            );
        }
    }

    /**
     * Yarım kalmış işi sahibine sorar (var olan karar mekanizması). Oturum kimliği
     * boştur: işi alan bir sonraki runner yeni oturumla, cevabı talimat olarak başlar.
     */
    public function handOff(Todo $todo, string $reason): void
    {
        $why = match ($reason) {
            'lease_expired' => 'İşi alan runner '.(int) config('kira.lease_minutes', 10).' dakikadır ses vermiyor (bilgisayar kapanmış ya da bağlantı kopmuş olabilir).',
            'no_lease' => 'Bu iş kira düzeninden önce başlamış ve onu yürüten runner kaybolmuş.',
            default => 'İşi alan runner işi bitirmeden bıraktı.',
        };
        $question = $why.' İş yarım kalmış olabilir; yarım değişiklikler o bilgisayarda duruyor olabilir. Ne yapalım?';
        $options = ['Yeniden sıraya al: kaldığı yeri kontrol edip devam et', 'İşi kapat'];

        // Runner kayboldu sorusu sahibinindir (docs/IS-SURESI.md bölüm 5): portal cevaplayamaz
        $this->decisions->open($todo, $question, $options, null, target: DecisionService::TARGET_OWNER);

        $todo->comments()->create(['body' => '🧟 '.$question, 'author' => 'system']);

        // Sahibine seçenek düğmeleriyle (docs/IS-SURESI.md "Karar"); bildirim hatası kararı düşürmez
        $project = $todo->project()->first();
        if ($project) {
            $this->decisionTelegram->notifyHandOff($project, $todo,
                '🧟 <b>Runner kayboldu</b> — #'.$todo->id.' '.e($todo->title)."\n"
                .'Proje: '.e($project->name)."\n\n".e($question)
            );
        }
    }

    // ── Yazma izni ───────────────────────────────────────────────────────────

    /**
     * Bir todo'ya yazma izinli mi? null = izinli; aksi halde [http, hata kodu, mesaj].
     *
     *   • İş anahtarı: yalnız kendi işine ve kira canlıyken.
     *   • Proje anahtarı, KATI modda: canlı kiradaki işe yazamaz ve işi in_progress
     *     yapamaz (iş yalnız claim ile alınır).
     *   • Proje anahtarı, normal modda: serbest (geçiş uyumu). Bazı projelerin iş akışı
     *     anahtarı istemden değil `.env`'den okur (ör. acr-claw, acr-ticaret); onların
     *     ajanı kendi işine proje anahtarıyla yazar. Normal modda korumalar atomik iş
     *     alma ve yeni runner'ın başkasının işini yetim saymamasıdır.
     */
    public function writeDenied(Project $project, ?TodoAttempt $attempt, Todo $todo, ?string $newStatus = null): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        if ($attempt) {
            if ((int) $attempt->todo_id !== (int) $todo->id) {
                return [409, 'not_your_job', "Bu iş anahtarı yalnız #{$attempt->todo_id} işine yazabilir."];
            }
            if (! $attempt->isLive()) {
                return [409, 'lease_lost', 'Kira bitti; bu işi bırak ve dur.'];
            }

            return null;
        }

        if (! $project->leaseStrict()) {
            return null;
        }
        if (TodoAttempt::liveFor($todo->id)) {
            return [409, 'leased', 'Bu işi şu an bir runner yürütüyor; yalnız onun iş anahtarı yazabilir.'];
        }
        if ($newStatus === self::BUSY_STATUS) {
            return [409, 'claim_required', 'Bu projede iş yalnız claim ile alınır (runner 1.3.0 ya da yenisi gerekir).'];
        }

        return null;
    }

    // ── İç ───────────────────────────────────────────────────────────────────

    /** @return int[] canlı kirası olan işler */
    private function liveTodoIds(int $projectId): array
    {
        return TodoAttempt::query()
            ->where('project_id', $projectId)
            ->where('status', TodoAttempt::ACTIVE)
            ->where('lease_expires_at', '>', now())
            ->pluck('todo_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function newKey(): string
    {
        return TodoAttempt::KEY_PREFIX.bin2hex(random_bytes(24));
    }

    private function leaseEnd()
    {
        return now()->addMinutes((int) config('kira.lease_minutes', 10));
    }

    private function result(?TodoAttempt $attempt, ?string $key, ?Todo $todo, string $reason): array
    {
        return compact('attempt', 'key', 'todo', 'reason');
    }
}
