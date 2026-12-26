<?php

namespace App\Services\AgentSessions;

use App\Models\AgentEvent;
use App\Models\AgentTurn;
use App\Models\AiKey;
use App\Models\User;
use App\Models\WorkEntry;
use App\Services\RunnerPresence;
use App\Services\WorkTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Oturum kancasının olayları (docs/IS-SURESI.md bölüm 7; Aydın onayı 06.11.2026). TEK giriş noktası.
 *
 * Kanca (Claude Code / Codex) her olayı bir kez üretir ve kimliğiyle gönderir; ağ hatasında aynı olayı yeniden
 * gönderir. Sunucu:
 *   1. Olayı tekil kaydeder (kullanıcı + ajan + oturum + olay kimliği). İkinci gelişte hiçbir şey değişmez.
 *   2. Proje bağını yetkiyle denetler: anahtarın sahibi projenin sahibi olmalı, anahtarın proje sınırı da uyar.
 *   3. Turu günceller. Tur sonu (`turn_end`) gelince süreyi olay damgalarından hesaplar ve WorkTime'a yazdırır.
 *   4. Tur sonu gelmeden kapanan tur (yeni tur başladı, oturum bitti, `acik_tur_saat` geçti) BELİRSİZ kapanır.
 *
 * Süreyi model bildirmez; kanca yalnız olayın zamanını yazar. Kısa işlem: dış çağrı yok, kilit yalnız turun satırında.
 */
class AgentEvents
{
    public const AGENTS = WorkEntry::SESSION_AGENTS;

    private const ID_PATTERN = '/^[A-Za-z0-9._:-]{1,100}$/D';

    /** @var array<int, bool> */
    private array $allowed = [];

    /** @var list<int> kapanan ve yazılması gereken turlar */
    private array $toRecord = [];

    public function __construct(private readonly WorkTime $workTime, private readonly RunnerPresence $presence) {}

    /**
     * @param  list<mixed>  $events
     * @return list<array{event_id: string|null, status: string, code?: string}>
     */
    public function ingest(AiKey $key, array $events): array
    {
        $this->allowed = [];
        $this->toRecord = [];
        $results = [];
        foreach ($events as $raw) {
            $results[] = $this->one($key, $raw);
        }
        $this->recordClosed();

        return $results;
    }

    /** Uzun süre tur sonu gelmeyen turları belirsiz kapatır; kapanmış ama yazılamamış turu yazar. Dönüş: [kapanan, yazılan]. */
    public function sweep(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $this->toRecord = [];
        $limit = $now->subHours(max(1, (int) config('is_suresi.oturum.acik_tur_saat', 24)));
        $closed = 0;
        $rows = AgentTurn::query()->where('status', AgentTurn::OPEN)->where('last_event_at', '<', $limit)
            ->orderBy('id')->limit(500)->get(['id', 'user_id']);
        foreach ($rows as $row) {
            $id = $row->id;
            DB::transaction(function () use ($id, $row, $limit, &$closed) {
                // Sıra olay işlemeyle aynı: kullanıcı → tur
                User::query()->whereKey($row->user_id)->lockForUpdate()->first(['id']);
                $turn = AgentTurn::query()->lockForUpdate()->find($id);
                if ($turn && $turn->status === AgentTurn::OPEN && $turn->last_event_at && $turn->last_event_at->lt($limit)) {
                    $this->close($turn, AgentTurn::UNCERTAIN, 'sweep', $turn->last_event_at);
                    $closed++;
                }
            }, 3);
        }
        $missing = AgentTurn::query()->whereIn('status', [AgentTurn::CLOSED, AgentTurn::UNCERTAIN])
            ->where('updated_at', '>=', $now->subDays((int) config('is_suresi.uzlastirma_gun', 7)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('work_entries')->whereColumn('work_entries.agent_turn_id', 'agent_turns.id'))
            ->where('active_seconds', '>', 0)   // süresiz tur yazılacak satır üretmez; her süpürmede yeniden denenmesin
            ->orderBy('id')->limit(500)->pluck('id')->all();
        $this->toRecord = array_values(array_unique(array_merge($this->toRecord, $missing)));
        $written = $this->recordClosed();

        return [$closed, $written];
    }

    /** @return array{event_id: string|null, status: string, code?: string} */
    private function one(AiKey $key, mixed $raw): array
    {
        $eventId = is_array($raw) && is_string($raw['event_id'] ?? null) ? mb_substr($raw['event_id'], 0, 100) : null;
        $reject = fn (string $code) => ['event_id' => $eventId, 'status' => 'rejected', 'code' => $code];

        if (! is_array($raw)) {
            return $reject('invalid');
        }
        $agent = $raw['agent'] ?? null;
        $kind = $raw['kind'] ?? null;
        $session = $raw['session_id'] ?? null;
        $turnId = $raw['turn_id'] ?? null;
        $projectId = $raw['project_id'] ?? null;
        if (! in_array($agent, self::AGENTS, true) || ! in_array($kind, AgentEvent::KINDS, true)) {
            return $reject('invalid');
        }
        foreach ([$eventId, $session] as $id) {
            if (! is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1) {
                return $reject('invalid');
            }
        }
        if ($kind !== 'session_end' && (! is_string($turnId) || preg_match(self::ID_PATTERN, $turnId) !== 1)) {
            return $reject('invalid');
        }
        if ($kind === 'session_end') {
            $turnId = null;
        }
        if (! is_int($projectId) || $projectId <= 0) {
            return $reject('invalid');
        }
        $at = $this->parseTime($raw['occurred_at'] ?? null);
        if (! $at) {
            return $reject('invalid_time');
        }
        $now = CarbonImmutable::now();
        if ($at->gt($now->addSeconds((int) config('is_suresi.oturum.ileri_saat_saniye', 300)))) {
            return $reject('future');
        }
        if ($at->lt($now->subDays((int) config('is_suresi.oturum.en_eski_gun', 7)))) {
            return $reject('too_old');
        }
        if (! $this->mayWrite($key, $projectId)) {
            return $reject('project_forbidden');
        }

        try {
            // Kilitlenme olursa işlem en çok 3 kez denenir (Laravel yalnız eşzamanlılık hatasında yeniden dener)
            $status = DB::transaction(fn () => $this->apply($key, $agent, $kind, $session, $turnId, $eventId, $projectId, $at), 3);
        } catch (UniqueConstraintViolationException) {
            return ['event_id' => $eventId, 'status' => 'duplicate'];
        }

        return is_array($status) ? $status : ['event_id' => $eventId, 'status' => $status];
    }

    /**
     * Kilit sırası her akışta aynıdır: önce anahtar sahibinin kullanıcı satırı (işlemin İLK okuması; bir kullanıcının
     * olayları sıraya girer, birden çok turu kilitleyen akışlar — oturum sonu, yeni tur — birbirini karşılıklı
     * bekleyemez), sonra turlar, sonra olay ve proje. Kilitli okuma ilk okuma olduğu için işlemin görüntüsü kilitten
     * sonra kurulur (MariaDB 11.8 snapshot yalıtımında 1020 olmaz). Kilit milisaniyeler sürer; dış çağrı yok.
     *
     * @return string|array{event_id: string, status: string, code: string}
     */
    private function apply(AiKey $key, string $agent, string $kind, string $session, ?string $turnId, string $eventId, int $projectId, CarbonImmutable $at): string|array
    {
        $base = ['user_id' => $key->user_id, 'agent' => $agent, 'session_id' => $session];
        $event = fn (?int $turnRow, string $effect) => AgentEvent::create($base + [
            'ai_key_id' => $key->id, 'project_id' => $projectId, 'agent_turn_id' => $turnRow, 'turn_id' => $turnId,
            'event_id' => $eventId, 'kind' => $kind, 'occurred_at' => $at, 'effect' => $effect,
        ]);
        $duplicate = fn () => AgentEvent::where($base)->where('event_id', $eventId)->exists();
        User::query()->whereKey($key->user_id)->lockForUpdate()->first(['id']);

        if ($kind === 'session_end') {
            // Yalnız bu projenin (anahtarın yetkili olduğu) açık turları kapanır
            $open = AgentTurn::query()->where($base)->where('project_id', $projectId)->where('status', AgentTurn::OPEN)
                ->orderBy('id')->lockForUpdate()->get();
            if ($duplicate()) {
                return 'duplicate';
            }
            $event(null, 'applied');
            foreach ($open as $t) {
                $this->close($t, AgentTurn::UNCERTAIN, 'session_end', $t->last_event_at ?? $at);
            }

            return 'ok';
        }

        $turn = AgentTurn::query()->where($base)->where('turn_id', $turnId)->lockForUpdate()->first();
        if ($duplicate()) {
            return 'duplicate';
        }
        if (! $turn) {
            try {
                $turn = AgentTurn::create($base + [
                    'turn_id' => $turnId, 'project_id' => $projectId, 'status' => AgentTurn::OPEN,
                    'started_at' => $at, 'last_event_at' => $at, 'event_count' => 0,
                ]);
            } catch (UniqueConstraintViolationException) {
                // Aynı turu eşzamanlı başka bir istek açtı: o satırı kilitle ve sürdür (olay kaybolmasın)
                $turn = AgentTurn::query()->where($base)->where('turn_id', $turnId)->lockForUpdate()->firstOrFail();
            }
        }
        if ((int) $turn->project_id !== $projectId) {
            $event($turn->id, 'rejected');

            return ['event_id' => $eventId, 'status' => 'rejected', 'code' => 'project_mismatch'];
        }
        if ($turn->status !== AgentTurn::OPEN) {
            $event($turn->id, 'late');

            return 'late';
        }
        // Tur başına olay sınırı: kapanış hesabı kilit altında sınırlı satır okusun (kanca dakikada en çok bir ara sinyal yollar)
        if ($kind !== 'turn_end' && $turn->event_count >= max(10, (int) config('is_suresi.oturum.tur_en_cok_olay', 2000))) {
            // Satır YAZILMAZ: dolu tura gelen olay tabloyu büyütmesin (yeniden gönderimde de aynı ret döner)
            return ['event_id' => $eventId, 'status' => 'rejected', 'code' => 'turn_full'];
        }
        $event($turn->id, 'applied');
        $turn->forceFill([
            'started_at' => $turn->started_at && $turn->started_at->lt($at) ? $turn->started_at : $at,
            'last_event_at' => $turn->last_event_at && $turn->last_event_at->gt($at) ? $turn->last_event_at : $at,
            'event_count' => $turn->event_count + 1,
        ])->save();

        if ($kind === 'turn_start') {
            // Aynı oturumda, AYNI projede önceki tur tur sonu almadan kaldıysa (kanca durumu kayboldu) belirsiz kapanır.
            // Başka projenin turuna dokunulmaz: proje sınırlı anahtar sınırı dışındaki turu kapatamaz.
            $stale = AgentTurn::query()->where($base)->where('project_id', $projectId)->where('status', AgentTurn::OPEN)
                ->where('id', '!=', $turn->id)->where('started_at', '<', $at)->orderBy('id')->lockForUpdate()->get();
            foreach ($stale as $t) {
                $this->close($t, AgentTurn::UNCERTAIN, 'next_turn', $t->last_event_at ?? $at);
            }
        }
        if ($kind === 'turn_end') {
            $this->close($turn, AgentTurn::CLOSED, 'stop', $at);
        }

        return 'ok';
    }

    /** Turu kapatır: aralıkları olaylardan hesaplar. Tavanı aşan tur belirsiz sayılır. Kayıt işlem bittikten sonra yazılır. */
    private function close(AgentTurn $turn, string $status, string $by, \DateTimeInterface $endedAt): void
    {
        $stamps = AgentEvent::where('agent_turn_id', $turn->id)->where('effect', 'applied')
            ->pluck('occurred_at')->map(fn ($d) => $d->getTimestamp())->all();
        $end = $endedAt->getTimestamp();
        if ($by === 'stop') {
            // Tur sonundan SONRA damgalı olay (saat kayması, sıra dışı) sayılmaz: aralıklar [başlangıç, tur sonu] içinde kalır
            $stamps = array_values(array_filter($stamps, fn ($t) => $t <= $end));
        }
        $gap = max(60, (int) config('is_suresi.oturum.bosluk_dakika', 20) * 60);
        ['segments' => $segments, 'idle' => $idle] = Segments::fromStamps($stamps, $gap);
        $active = Segments::measure($segments);
        if ($status === AgentTurn::CLOSED && $active > max(1, (int) config('is_suresi.oturum.tur_tavan_saat', 10)) * 3600) {
            $status = AgentTurn::UNCERTAIN;
            $by = 'cap';
        }
        // Örtüşme sorgusu (WorkTime::recordTurn) started_at/ended_at ile aday seçer: ikisi de aralıkları kapsamalı
        $first = $segments === [] ? null : $segments[0][0];
        $last = $segments === [] ? $end : max($end, $segments[count($segments) - 1][1]);
        $turn->forceFill([
            'status' => $status,
            'closed_by' => $by,
            'started_at' => $first !== null && $turn->started_at && $turn->started_at->getTimestamp() > $first
                ? CarbonImmutable::createFromTimestampUTC($first) : $turn->started_at,
            'ended_at' => CarbonImmutable::createFromTimestampUTC($last),
            'active_seconds' => $active,
            'idle_seconds' => $idle,
            'segments' => $segments,
        ])->save();
        if ($active > 0) {
            $this->toRecord[] = $turn->id;
        }
    }

    /** Kapanan turları deftere yazar. Hata akışı düşürmez: günlüğe gider, gece süpürmesi yeniden dener. */
    private function recordClosed(): int
    {
        $written = 0;
        foreach (array_unique($this->toRecord) as $id) {
            try {
                $turn = AgentTurn::find($id);
                if ($turn && $this->workTime->recordTurn($turn) > 0) {
                    $written++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
        $this->toRecord = [];

        return $written;
    }

    private function mayWrite(AiKey $key, int $projectId): bool
    {
        if (! array_key_exists($projectId, $this->allowed)) {
            $this->allowed[$projectId] = $key->allowsProject($projectId)
                && $key->user !== null
                && $this->presence->projectsQuery($key->user)->whereKey($projectId)->exists();
        }

        return $this->allowed[$projectId];
    }

    private function parseTime(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || strlen($value) > 40
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
            return null;
        }
        try {
            return CarbonImmutable::parse($value)->setTimezone('UTC');
        } catch (Throwable) {
            return null;
        }
    }
}
