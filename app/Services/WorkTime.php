<?php

namespace App\Services;

use App\Models\AgentTurn;
use App\Models\Project;
use App\Models\Todo;
use App\Models\TodoAttempt;
use App\Models\TodoEstimate;
use App\Models\WorkEntry;
use App\Models\WorkOverrun;
use App\Services\AgentSessions\Segments;
use App\Services\Estimates\EstimateTelegram;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * İş süresi — TEK KAYNAK (docs/IS-SURESI.md; Aydın onayı 28.10.2026).
 *
 * Sayılan süre, işin runner denemelerinin çalışma süresidir: işin alındığı an (deneme açılışı) ile bırakıldığı an
 * arası. Kuyrukta bekleme ve karar bekleme denemeler ARASINDA kaldığı için sayılmaz. Sayılmayan denemeler: Claude
 * hatasıyla biten (`claude_failed`) ve runner kaybolup kirası dolan. İki ek kural:
 *   • Ajan bu denemede karar sorduysa sayım soru anında durur.
 *   • Kira dolduğunda iş artık runner'ın elinde değilse (ajan işi bitirmiş, yalnız "bıraktım" bildirimi sunucuya
 *     ulaşmamış) süre son canlılık sinyaline (son kira yenilemesi) kadar sayılır.
 *
 * Sayılan süre değişmez kayda yazılır (work_entries); okumalar yalnız oradan yapılır. Ay İstanbul saatine göredir.
 *
 * Faturalanan süre (bölüm 6, süre tahmini) kayıt yazılırken dondurulur: tahmin turu faturalanmaz; kabul edilmiş tahmine
 * bağlı denemede tavana (tahmin × 1,5) kadar olan süre faturalanır, üstü `over_seconds` olur ve sahibin kararını bekler
 * (work_overruns, karar ayına yazılır). Tahminsiz işte ölçülen sürenin tamamı faturalanır.
 */
class WorkTime
{
    public const TIMEZONE = 'Europe/Istanbul';

    private const PERIOD_PATTERN = '/^\d{4}-(0[1-9]|1[0-2])$/';

    // ── Yazma ────────────────────────────────────────────────────────────────

    /** Runner denemeyi başarıyla bıraktı (`done`). Dönüş: yazılan saniye. */
    public function recordReleased(TodoAttempt $attempt): int
    {
        return $this->record($attempt, $attempt->ended_at, WorkEntry::SOURCE_RELEASED);
    }

    /** Kira doldu ama iş runner'ın elinden çıkmıştı: son kira yenilemesine kadar. Dönüş: yazılan saniye. */
    public function recordLastSignal(TodoAttempt $attempt): int
    {
        $lastSignal = $attempt->lease_expires_at?->copy()->subMinutes((int) config('kira.lease_minutes', 10));

        return $this->record($attempt, $lastSignal, WorkEntry::SOURCE_LAST_SIGNAL);
    }

    private function record(TodoAttempt $attempt, ?DateTimeInterface $end, string $source): int
    {
        if (! $attempt->created_at || ! $end) {
            return 0;
        }
        $start = CarbonImmutable::instance($attempt->created_at);
        $end = CarbonImmutable::instance($end);
        $todo = $attempt->todo()->first();

        $asked = $todo?->decision_requested_at;
        if ($asked && $asked->gt($start) && $asked->lt($end)) {
            $end = CarbonImmutable::instance($asked);
        }

        $phase = $attempt->phase ?: WorkEntry::PHASE_WORK;
        $estimateId = $phase === WorkEntry::PHASE_WORK ? $attempt->todo_estimate_id : null;

        [$total, $over] = DB::transaction(function () use ($attempt, $todo, $start, $end, $source, $phase, $estimateId) {
            // Tavan hesabı aynı tahmine bağlı kayıtlar arasında sıralı olsun (eşzamanlı iki bırakma tavanı aşmasın)
            $estimate = $estimateId ? TodoEstimate::query()->lockForUpdate()->find($estimateId) : null;
            $billed = $estimate ? (int) WorkEntry::where('todo_estimate_id', $estimate->id)->sum('billable_seconds') : 0;
            $total = 0;
            $over = 0;
            foreach ($this->split($start, $end) as [$period, $from, $to]) {
                $seconds = (int) $from->diffInSeconds($to, true);
                if ($seconds <= 0) {
                    continue;
                }
                $billable = match (true) {
                    $phase !== WorkEntry::PHASE_WORK => 0,
                    $estimate !== null => min($seconds, max(0, $estimate->capSeconds() - $billed)),
                    default => $seconds,
                };
                $overSeconds = $phase === WorkEntry::PHASE_WORK ? $seconds - $billable : 0;
                // Aynı deneme + ay ikinci kez yazılmaz (deneme yalnız bir kez kapanır; bu ikinci güvence)
                $entry = WorkEntry::firstOrCreate(
                    ['todo_attempt_id' => $attempt->id, 'period' => $period],
                    [
                        'project_id' => $attempt->project_id,
                        'portal_id' => $todo?->portal_id,
                        'todo_id' => $todo?->id,
                        'todo_estimate_id' => $estimate?->id,
                        'title' => mb_substr((string) ($todo?->title ?? '#'.$attempt->todo_id), 0, 255),
                        'started_at' => $from,
                        'ended_at' => $to,
                        'seconds' => $seconds,
                        'billable_seconds' => $billable,
                        'over_seconds' => $overSeconds,
                        'source' => $source,
                        'phase' => $phase,
                        'agent' => WorkEntry::AGENT_RUNNER,
                    ]
                );
                if ($entry->wasRecentlyCreated) {
                    $billed += $billable;
                    $over += $overSeconds;
                }
                $total += $seconds;
            }

            return [$total, $over];
        });

        if ($over > 0 && $estimateId && ($estimate = TodoEstimate::find($estimateId))) {
            app(EstimateTelegram::class)->notifyOverrunIfNeeded($estimate);
        }

        return $total;
    }

    /**
     * Kapanmış oturum turunun süresi (bölüm 7). Çalışılan aralıklar İstanbul ayına bölünür; her ay bir satırdır.
     *
     *   • Tur sonu olayıyla kapanan tur (`closed`): faturalanan = aynı projenin daha önce yazılmış oturum turlarının
     *     ÖRTMEDİĞİ kısım. Paralel oturumlar aynı saati iki kez saydırmaz; yazılış sırası ne olursa olsun ayın
     *     faturalanan toplamı aralıkların birleşimidir.
     *   • Belirsiz tur (`uncertain`): ölçülen süre görünür, faturalanan 0.
     *
     * Aynı tur + ay ikinci kez yazılmaz (unique). Dönüş: yazılan (ölçülen) saniye.
     */
    public function recordTurn(AgentTurn $turn): int
    {
        if (! in_array($turn->status, [AgentTurn::CLOSED, AgentTurn::UNCERTAIN], true)) {
            return 0;
        }
        $segments = Segments::union($turn->segments ?? []);
        if ($segments === []) {
            return 0;
        }
        $certain = $turn->status === AgentTurn::CLOSED;
        $agent = $turn->agent;
        $title = ($agent === WorkEntry::AGENT_CODEX ? 'Codex oturumu' : 'Claude Code oturumu').' · '.mb_substr($turn->session_id, 0, 8);
        $start = CarbonImmutable::createFromTimestampUTC($segments[0][0]);
        $end = CarbonImmutable::createFromTimestampUTC($segments[count($segments) - 1][1]);

        return DB::transaction(function () use ($turn, $segments, $certain, $agent, $title, $start, $end) {
            // Kilit sırası olay işlemeyle aynı (ters sıra karşılıklı kilitlenme doğurur). Kilitli okumalar işlemin ilk
            // okumalarıdır; görüntü kilitlerden sonra kurulur. Proje kilidi aynı projenin oturum kayıtlarını
            // sıraya koyar: örtüşme hesabı iki yazmada aynı boşluğu iki kez saymasın.
            // Sıra olay işlemeyle aynı: kullanıcı → tur → proje
            \App\Models\User::query()->whereKey($turn->user_id)->lockForUpdate()->first(['id']);
            $locked = AgentTurn::query()->lockForUpdate()->find($turn->id, ['id', 'status']);
            Project::query()->whereKey($turn->project_id)->lockForUpdate()->first(['id']);
            if (! $locked || $locked->status !== $turn->status || WorkEntry::where('agent_turn_id', $turn->id)->exists()) {
                return 0;
            }
            $covered = [];
            if ($certain) {
                $others = AgentTurn::query()
                    ->where('project_id', $turn->project_id)
                    ->where('status', AgentTurn::CLOSED)
                    ->where('id', '!=', $turn->id)
                    ->where('started_at', '<', $end)
                    ->where('ended_at', '>', $start)
                    ->whereExists(fn ($q) => $q->selectRaw('1')->from('work_entries')->whereColumn('work_entries.agent_turn_id', 'agent_turns.id'))
                    ->get(['segments']);
                foreach ($others as $o) {
                    foreach ($o->segments ?? [] as $seg) {
                        $covered[] = $seg;
                    }
                }
            }
            $total = 0;
            foreach ($this->split($start, $end) as [$period, $from, $to]) {
                $inPeriod = Segments::clip($segments, $from->getTimestamp(), $to->getTimestamp());
                $seconds = Segments::measure($inPeriod);
                if ($seconds <= 0) {
                    continue;
                }
                $billable = $certain ? Segments::measure(Segments::subtract($inPeriod, $covered)) : 0;
                WorkEntry::create([
                    'project_id' => $turn->project_id,
                    'portal_id' => null,
                    'todo_id' => null,
                    'todo_attempt_id' => null,
                    'agent_turn_id' => $turn->id,
                    'title' => $title,
                    'period' => $period,
                    'started_at' => CarbonImmutable::createFromTimestampUTC($inPeriod[0][0]),
                    'ended_at' => CarbonImmutable::createFromTimestampUTC($inPeriod[count($inPeriod) - 1][1]),
                    'seconds' => $seconds,
                    'billable_seconds' => $billable,
                    'over_seconds' => 0,
                    'source' => $certain ? WorkEntry::SOURCE_TURN_END : WorkEntry::SOURCE_LAST_SIGNAL,
                    'phase' => $certain ? WorkEntry::PHASE_WORK : WorkEntry::PHASE_UNCERTAIN,
                    'agent' => $agent,
                ]);
                $total += $seconds;
            }

            return $total;
        }, 3);
    }

    /**
     * Elle (geçmiş) kayıt (bölüm 7): kanca kurulmadan önce harcanan süre, sahibin onayıyla BİR KEZ. Değişmez satır;
     * `manual_key` tekildir (aynı anahtarla ikinci yazma hiçbir şey yazmaz). Faturalanabilir sayılır; özetin ayrı
     * satırında görünür. Dönüş: [kayıt, yeni mi].
     *
     * @return array{0: WorkEntry, 1: bool}
     */
    public function recordManual(Project $project, string $period, int $seconds, string $title, string $note, string $by, string $key): array
    {
        // Anahtar kesilmez: 64 karakterden uzunu reddedilir (ilk 64 karakteri aynı iki kayıt birleşmesin)
        if (! self::validPeriod($period) || $seconds <= 0 || $seconds > 400 * 3600 || trim($note) === '' || trim($by) === ''
            || preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $key) !== 1) {
            throw new \InvalidArgumentException('Elle kayıt: dönem YYYY-MM, süre 1 sn–400 sa, neden ve kim zorunlu; anahtar 1–64 karakter [A-Za-z0-9._:-].');
        }
        [$y, $m] = array_map('intval', explode('-', $period));
        $start = CarbonImmutable::create($y, $m, 1, 0, 0, 0, self::TIMEZONE)->setTimezone('UTC');
        $entry = WorkEntry::firstOrCreate(['manual_key' => $key], [
            'project_id' => $project->id,
            'title' => mb_substr($title, 0, 255),
            'note' => mb_substr($note, 0, 500),
            'recorded_by' => mb_substr($by, 0, 120),
            'period' => $period,
            'started_at' => $start,
            'ended_at' => $start,
            'seconds' => $seconds,
            'billable_seconds' => $seconds,
            'over_seconds' => 0,
            'source' => WorkEntry::SOURCE_MANUAL,
            'phase' => WorkEntry::PHASE_WORK,
            'agent' => WorkEntry::AGENT_MANUAL,
        ]);

        return [$entry, $entry->wasRecentlyCreated];
    }

    /**
     * [başlangıç, bitiş) aralığını İstanbul ay sınırlarından böler.
     *
     * @return list<array{0: string, 1: CarbonImmutable, 2: CarbonImmutable}>
     */
    public function split(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $out = [];
        $from = $start;
        while ($from->lt($end)) {
            $local = $from->setTimezone(self::TIMEZONE);
            $nextMonth = $local->startOfMonth()->addMonthNoOverflow()->setTimezone($start->getTimezone());
            $to = $end->lt($nextMonth) ? $end : $nextMonth;
            $out[] = [$local->format('Y-m'), $from, $to];
            $from = $to;
        }

        return $out;
    }

    // ── Dönem ────────────────────────────────────────────────────────────────

    public static function validPeriod(mixed $period): bool
    {
        return is_string($period) && preg_match(self::PERIOD_PATTERN, $period) === 1;
    }

    public static function currentPeriod(?DateTimeInterface $now = null): string
    {
        return CarbonImmutable::instance($now ?? now())->setTimezone(self::TIMEZONE)->format('Y-m');
    }

    // ── Okuma ────────────────────────────────────────────────────────────────

    /**
     * İş başına ölçülen toplam saniye (bütün aylar). Kaydı olmayan iş listede yoktur.
     *
     * @param  iterable<int>  $todoIds
     * @return array<int, int>
     */
    public function secondsByTodo(iterable $todoIds): array
    {
        return $this->sumByTodo(WorkEntry::runner(), $todoIds, 'seconds');
    }

    /**
     * İş başına faturalanan toplam saniye (bütün aylar): kayıtların faturalanan kısmı + müşteriye yazılan aşım.
     *
     * @param  iterable<int>  $todoIds
     * @return array<int, int>
     */
    public function billableByTodo(iterable $todoIds): array
    {
        $out = $this->sumByTodo(WorkEntry::runner(), $todoIds, 'billable_seconds');
        foreach ($this->sumByTodo(WorkOverrun::where('decision', WorkOverrun::BILLED), $todoIds, 'seconds') as $id => $s) {
            $out[$id] = ($out[$id] ?? 0) + $s;
        }

        return $out;
    }

    /** Bir ayın ölçülen toplam saniyesi; portal verilirse yalnız o portalın işleri. */
    public function periodSeconds(int $projectId, ?int $portalId, string $period): int
    {
        return (int) $this->periodQuery(WorkEntry::runner(), $projectId, $portalId, $period)->sum('seconds');
    }

    /** Bir ayın faturalanan toplam saniyesi: kayıtların faturalanan kısmı + o ay karara bağlanıp müşteriye yazılan aşım. */
    public function periodBillable(int $projectId, ?int $portalId, string $period): int
    {
        return (int) $this->periodQuery(WorkEntry::runner(), $projectId, $portalId, $period)->sum('billable_seconds')
            + (int) $this->periodQuery(WorkOverrun::where('decision', WorkOverrun::BILLED), $projectId, $portalId, $period)->sum('seconds');
    }

    /**
     * Ay raporu: toplamlar ve iş listesi (o aydaki saniye). Silinmiş işin satırı dondurulmuş başlığıyla kalır.
     * `billable_seconds` merkezin paketten düşeceği süredir; `pending_overrun_seconds` sahibin kararını bekleyen aşım
     * (aydan bağımsız, işin bugünkü durumu).
     *
     * @return array{total_seconds: int, billable_seconds: int, pending_overrun_seconds: int, todos: list<array<string, mixed>>}
     */
    public function periodReport(int $projectId, ?int $portalId, string $period): array
    {
        $rows = $this->periodQuery(WorkEntry::runner(), $projectId, $portalId, $period)
            ->groupBy('todo_id', 'title')
            ->selectRaw('todo_id, title, SUM(seconds) AS toplam, SUM(billable_seconds) AS fatura, SUM(over_seconds) AS asim,'
                .' COUNT(*) AS adet, MIN(started_at) AS ilk, MAX(ended_at) AS son')
            ->get();
        // O ay müşteriye yazılan aşım, işin o ayki faturalanan süresine eklenir (karar ayı; geçmiş ay değişmez)
        $asimlar = $this->periodQuery(WorkOverrun::where('decision', WorkOverrun::BILLED), $projectId, $portalId, $period)
            ->groupBy('todo_id', 'title')->selectRaw('todo_id, title, SUM(seconds) AS toplam')->get();

        $ids = $rows->pluck('todo_id')->merge($asimlar->pluck('todo_id'))->filter()->unique()->values();
        $current = Todo::query()->whereIn('id', $ids)->get(['id', 'title', 'status'])->keyBy('id');
        $tahminler = TodoEstimate::whereIn('todo_id', $ids)->where('status', TodoEstimate::ACCEPTED)->orderBy('id')->get()->keyBy('todo_id');

        // Başlığı sonradan değişen iş tek satıra toplanır (güncel başlıkla); silinmiş iş dondurulmuş başlığıyla kalır.
        $todos = [];
        $item = function ($row) use (&$todos, $current, $tahminler) {
            $id = $row->todo_id !== null ? (int) $row->todo_id : null;
            $key = $id !== null ? 'id:'.$id : 'baslik:'.$row->title;
            $todo = $id !== null ? $current->get($id) : null;
            $tahmin = $id !== null ? $tahminler->get($id) : null;

            return [$key, $todos[$key] ?? [
                'todo_id' => $id,
                'title' => $todo?->title ?? $row->title,
                'status' => $todo?->status,
                'estimate_seconds' => $tahmin?->seconds,
                'seconds' => 0,
                'billable_seconds' => 0,
                'over_seconds' => 0,
                'overrun_billed_seconds' => 0,
                'pending_overrun_seconds' => $tahmin ? app(\App\Services\Estimates\EstimateService::class)->pendingOverrun($tahmin) : 0,
                'entries' => 0,
                'first_started_at' => null,
                'last_ended_at' => null,
            ]];
        };
        foreach ($rows as $row) {
            [$key, $t] = $item($row);
            $t['seconds'] += (int) $row->toplam;
            $t['billable_seconds'] += (int) $row->fatura;
            $t['over_seconds'] += (int) $row->asim;
            $t['entries'] += (int) $row->adet;
            $t['first_started_at'] = $this->earlier($t['first_started_at'], $row->ilk);
            $t['last_ended_at'] = $this->later($t['last_ended_at'], $row->son);
            $todos[$key] = $t;
        }
        foreach ($asimlar as $row) {
            [$key, $t] = $item($row);
            $t['overrun_billed_seconds'] += (int) $row->toplam;
            $t['billable_seconds'] += (int) $row->toplam;
            $todos[$key] = $t;
        }

        $todos = array_values($todos);
        usort($todos, fn ($a, $b) => strcmp((string) $b['last_ended_at'], (string) $a['last_ended_at']));

        return [
            'total_seconds' => array_sum(array_column($todos, 'seconds')),
            'billable_seconds' => array_sum(array_column($todos, 'billable_seconds')),
            'pending_overrun_seconds' => array_sum(array_column($todos, 'pending_overrun_seconds')),
            'todos' => array_map(fn ($t) => array_merge($t, [
                'first_started_at' => $this->iso($t['first_started_at']),
                'last_ended_at' => $this->iso($t['last_ended_at']),
            ]), $todos),
        ];
    }

    /**
     * Ajan özeti (bölüm 7): bir projenin bir ayında runner, Claude Code oturumu ve Codex oturumu ayrı ayrı. Pilot:
     * merkez bu özeti GÖSTERİR; paket faturası yine yalnız runner'ın `billable_seconds`'ından düşer (work_time).
     *
     *   • `seconds` ölçülen (belirsiz hariç) · `billable_seconds` faturalanabilir · `overlap_seconds` paralel oturumların
     *     örtüşen kısmı (ölçülen − faturalanabilir) · `uncertain_seconds` tur sonu gelmeden kapanan turlar (faturalanmaz).
     *   • Oturum listesi en son çalışılan önce; en çok 200 oturum.
     *
     * @return array<string, mixed>
     */
    public function agentReport(int $projectId, string $period): array
    {
        $agents = [];
        foreach ([WorkEntry::AGENT_RUNNER, WorkEntry::AGENT_CLAUDE, WorkEntry::AGENT_CODEX, WorkEntry::AGENT_MANUAL] as $a) {
            $agents[$a] = ['seconds' => 0, 'billable_seconds' => 0, 'overlap_seconds' => 0, 'uncertain_seconds' => 0, 'entries' => 0];
        }
        $rows = WorkEntry::query()->where('project_id', $projectId)->where('period', $period)
            ->groupBy('agent', 'phase')
            ->selectRaw('agent, phase, SUM(seconds) AS toplam, SUM(billable_seconds) AS fatura, COUNT(*) AS adet')
            ->get();
        foreach ($rows as $r) {
            if (! isset($agents[$r->agent])) {
                continue;
            }
            $a = &$agents[$r->agent];
            $a['entries'] += (int) $r->adet;
            if ($r->phase === WorkEntry::PHASE_UNCERTAIN) {
                $a['uncertain_seconds'] += (int) $r->toplam;
            } else {
                $a['seconds'] += (int) $r->toplam;
                $a['billable_seconds'] += (int) $r->fatura;
                if (in_array($r->agent, WorkEntry::SESSION_AGENTS, true)) {
                    $a['overlap_seconds'] += (int) $r->toplam - (int) $r->fatura;
                }
            }
            unset($a);
        }
        // Runner: o ay müşteriye yazılan aşım da faturalanır (work_time ile aynı)
        $agents[WorkEntry::AGENT_RUNNER]['billable_seconds'] = $this->periodBillable($projectId, null, $period);

        $sessions = WorkEntry::query()
            ->join('agent_turns', 'agent_turns.id', '=', 'work_entries.agent_turn_id')
            ->where('work_entries.project_id', $projectId)->where('work_entries.period', $period)
            ->whereIn('work_entries.agent', WorkEntry::SESSION_AGENTS)
            ->groupBy('work_entries.agent', 'agent_turns.session_id')
            ->selectRaw('work_entries.agent AS agent, agent_turns.session_id AS oturum,'
                ." SUM(CASE WHEN work_entries.phase = 'uncertain' THEN 0 ELSE work_entries.seconds END) AS olculen,"
                ." SUM(CASE WHEN work_entries.phase = 'uncertain' THEN work_entries.seconds ELSE 0 END) AS belirsiz,"
                .' SUM(work_entries.billable_seconds) AS fatura, COUNT(*) AS tur,'
                .' MIN(work_entries.started_at) AS ilk, MAX(work_entries.ended_at) AS son')
            ->orderByDesc('son')
            ->limit(200)
            ->get()
            ->map(fn ($r) => [
                'agent' => $r->agent,
                'session' => mb_substr((string) $r->oturum, 0, 8),
                'turns' => (int) $r->tur,
                'seconds' => (int) $r->olculen,
                'billable_seconds' => (int) $r->fatura,
                'uncertain_seconds' => (int) $r->belirsiz,
                'first_started_at' => $this->iso($r->ilk),
                'last_ended_at' => $this->iso($r->son),
            ])->values()->all();

        $session = WorkEntry::SESSION_AGENTS;
        $manual = WorkEntry::query()->where('project_id', $projectId)->where('period', $period)
            ->where('agent', WorkEntry::AGENT_MANUAL)->orderBy('id')
            ->get(['title', 'note', 'recorded_by', 'seconds', 'created_at'])
            ->map(fn ($e) => ['title' => $e->title, 'note' => $e->note, 'recorded_by' => $e->recorded_by,
                'seconds' => $e->seconds, 'recorded_at' => $e->created_at?->toIso8601String()])->values()->all();

        return [
            'agents' => $agents,
            'manual_entries' => $manual,
            'session_billable_seconds' => array_sum(array_map(fn ($a) => $agents[$a]['billable_seconds'], $session)),
            'uncertain_seconds' => array_sum(array_column($agents, 'uncertain_seconds')),
            'billable_seconds' => array_sum(array_column($agents, 'billable_seconds')),
            'sessions' => $sessions,
        ];
    }

    /** @return array<int, int> */
    private function sumByTodo($query, iterable $todoIds, string $column): array
    {
        $ids = collect($todoIds)->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        return $query->whereIn('todo_id', $ids)
            ->groupBy('todo_id')
            ->selectRaw("todo_id, SUM({$column}) AS toplam")
            ->pluck('toplam', 'todo_id')
            ->map(fn ($s) => (int) $s)
            ->all();
    }

    private function periodQuery($query, int $projectId, ?int $portalId, string $period)
    {
        return $query
            ->where('project_id', $projectId)
            ->where('period', $period)
            ->when($portalId !== null, fn ($q) => $q->where('portal_id', $portalId));
    }

    private function earlier(?string $a, ?string $b): ?string
    {
        return $a === null ? $b : ($b === null ? $a : min($a, $b));
    }

    private function later(?string $a, ?string $b): ?string
    {
        return $a === null ? $b : ($b === null ? $a : max($a, $b));
    }

    /** Veritabanı damgası uygulama saatindedir (UTC); yanıtta ISO 8601. */
    private function iso(?string $stamp): ?string
    {
        return $stamp === null ? null : CarbonImmutable::parse($stamp, (string) config('app.timezone', 'UTC'))->toIso8601String();
    }
}
