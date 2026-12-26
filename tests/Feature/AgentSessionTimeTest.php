<?php

namespace Tests\Feature;

use App\Models\AgentEvent;
use App\Models\AgentTurn;
use App\Models\AiKey;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkEntry;
use App\Services\AgentSessions\AgentEvents;
use App\Services\AgentSessions\Segments;
use App\Services\WorkTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Oturum süresi — sözleşme (docs/IS-SURESI.md bölüm 7; Aydın onayı 06.11.2026).
 *
 *   • Süreyi kanca yazmaz, sunucu olaylardan hesaplar; aynı olay ikinci kez gelirse süre artmaz.
 *   • Yalnız anahtar sahibinin (ve anahtarın proje sınırındaki) projesine yazılır.
 *   • İki olay arası 20 dakikayı aşarsa o ara sayılmaz.
 *   • Tur sonu gelmeden kapanan tur belirsizdir: görünür, faturalanmaz.
 *   • Paralel oturumlar aynı saati iki kez faturalatmaz.
 *   • Runner'ın paket faturası (work_time, portal, panel) oturum kaydını GÖRMEZ (pilot).
 */
class AgentSessionTimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['mcp_ai.enabled' => true, 'is_suresi.oturum.enabled' => true]);
        Carbon::setTestNow(Carbon::parse('2026-11-06 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function owner(): User
    {
        return User::factory()->subscribed()->create();
    }

    private function project(User $u, string $name = 'İzgi Krom'): Project
    {
        return Project::create(['name' => $name.' '.uniqid(), 'created_by' => $u->id]);
    }

    private function token(User $u, array $scopes = ['worktime.write'], ?array $projects = null): string
    {
        return AiKey::issue($u, 'Oturum kancası', $scopes, $projects)[1];
    }

    private function ev(Project $p, string $kind, string $at, array $over = []): array
    {
        return array_merge([
            'event_id' => (string) Str::uuid(),
            'agent' => 'claude_oturum',
            'session_id' => 'sess-1111-aaaa',
            'turn_id' => 'turn-1',
            'kind' => $kind,
            'project_id' => $p->id,
            'occurred_at' => Carbon::parse($at, 'UTC')->toIso8601ZuluString('millisecond'),
        ], $over);
    }

    private function send(string $token, array $events): TestResponse
    {
        return $this->postJson('/api/sure/olaylar', ['events' => $events], ['Authorization' => "Bearer {$token}"]);
    }

    /** @return list<string> */
    private function statuses(TestResponse $r): array
    {
        return array_column($r->assertOk()->json('results'), 'status');
    }

    private function entries(Project $p)
    {
        return WorkEntry::where('project_id', $p->id)->orderBy('id')->get();
    }

    // ── Saf aralık hesabı ───────────────────────────────────────────────────

    public function test_segments_drop_long_gaps_and_compute_union(): void
    {
        $r = Segments::fromStamps([0, 60, 120, 120 + 1300, 120 + 1300 + 30], 1200);
        $this->assertSame([[0, 120], [1420, 1450]], $r['segments']);
        $this->assertSame(1300, $r['idle']);
        $this->assertSame([[0, 50]], Segments::union([[10, 50], [0, 20], [50, 40]]));
        $this->assertSame([[0, 10], [30, 40]], Segments::subtract([[0, 40]], [[10, 30]]));
        $this->assertSame([], Segments::subtract([[5, 10]], [[0, 20]]));
        $this->assertSame(35, Segments::measure([[0, 20], [10, 30], [40, 45]]));
        $this->assertSame([[5, 10]], Segments::clip([[0, 10], [20, 30]], 5, 15));
    }

    // ── Kapı ────────────────────────────────────────────────────────────────

    public function test_flag_scope_and_token_are_enforced(): void
    {
        $u = $this->owner();
        $p = $this->project($u);
        $events = [$this->ev($p, 'turn_start', '2026-11-06 09:00:00')];

        config(['is_suresi.oturum.enabled' => false]);
        $this->send($this->token($u), $events)->assertNotFound();
        config(['is_suresi.oturum.enabled' => true]);

        $this->send('dak_yanlis_anahtar_xxxxxxxxxxxxxxxxxx', $events)->assertStatus(401);
        $this->send($this->token($u, ['read']), $events)->assertStatus(403);
        $this->send($this->token($u), [])->assertStatus(422);
        $this->assertSame(0, AgentEvent::count());
    }

    public function test_only_owned_project_within_key_limit_is_written(): void
    {
        $u = $this->owner();
        $mine = $this->project($u);
        $other = $this->project($this->owner(), 'Başkası');
        $limited = $this->token($u, ['worktime.write'], [$this->project($u, 'Sınırlı')->id]);

        $r = $this->send($this->token($u), [$this->ev($other, 'turn_start', '2026-11-06 09:00:00')]);
        $this->assertSame([['event_id' => $r->json('results.0.event_id'), 'status' => 'rejected', 'code' => 'project_forbidden']], $r->json('results'));
        $r = $this->send($limited, [$this->ev($mine, 'turn_start', '2026-11-06 09:00:00')]);
        $this->assertSame('project_forbidden', $r->json('results.0.code'));
        $this->assertSame(0, AgentTurn::count());
    }

    public function test_invalid_future_and_old_events_are_rejected(): void
    {
        $u = $this->owner();
        $p = $this->project($u);
        $r = $this->send($this->token($u), [
            $this->ev($p, 'turn_start', '2026-11-06 10:20:00'),
            $this->ev($p, 'turn_start', '2026-10-20 10:00:00'),
            $this->ev($p, 'turn_start', '2026-11-06 09:00:00', ['occurred_at' => 'dün']),
            $this->ev($p, 'turn_start', '2026-11-06 09:00:00', ['agent' => 'runner']),
            $this->ev($p, 'turn_start', '2026-11-06 09:00:00', ['session_id' => '../x y']),
            $this->ev($p, 'turn_start', '2026-11-06 09:00:00', ['project_id' => (string) $p->id]),
            'düz metin',
        ]);
        $this->assertSame(['future', 'too_old', 'invalid_time', 'invalid', 'invalid', 'invalid', 'invalid'], array_column($r->json('results'), 'code'));
        $this->assertSame(0, AgentEvent::count());
    }

    // ── Tur ─────────────────────────────────────────────────────────────────

    public function test_turn_writes_one_entry_and_duplicate_events_do_not_add_time(): void
    {
        $u = $this->owner();
        $p = $this->project($u);
        $t = $this->token($u);
        $batch = [
            $this->ev($p, 'turn_start', '2026-11-06 09:00:00'),
            $this->ev($p, 'activity', '2026-11-06 09:05:00'),
            $this->ev($p, 'activity', '2026-11-06 09:15:00'),
            $this->ev($p, 'turn_end', '2026-11-06 09:25:00'),
        ];
        $this->assertSame(['ok', 'ok', 'ok', 'ok'], $this->statuses($this->send($t, $batch)));

        $e = $this->entries($p);
        $this->assertCount(1, $e);
        $this->assertSame([1500, 1500, 'claude_oturum', 'work', 'turn_end', '2026-11', null],
            [$e[0]->seconds, $e[0]->billable_seconds, $e[0]->agent, $e[0]->phase, $e[0]->source, $e[0]->period, $e[0]->todo_id]);
        $this->assertStringStartsWith('Claude Code oturumu · sess-111', $e[0]->title);

        // Kanca ağ hatasından sonra aynı olayları yeniden gönderir: süre değişmez
        $this->assertSame(['duplicate', 'duplicate', 'duplicate', 'duplicate'], $this->statuses($this->send($t, $batch)));
        $this->assertSame(1500, (int) WorkEntry::where('project_id', $p->id)->sum('seconds'));
        $this->assertSame(4, AgentEvent::count());

        // Kapanmış tura sonradan gelen olay süreyi değiştirmez
        $this->assertSame(['late'], $this->statuses($this->send($t, [$this->ev($p, 'activity', '2026-11-06 09:40:00')])));
        $this->assertSame(1500, (int) WorkEntry::where('project_id', $p->id)->sum('seconds'));
    }

    public function test_long_gap_inside_turn_is_not_counted(): void
    {
        $u = $this->owner();
        $p = $this->project($u);
        // 09:10 → 10:00 arası izin bekleme: 50 dk boşluk sayılmaz
        $this->send($this->token($u), [
            $this->ev($p, 'turn_start', '2026-11-06 08:00:00'),
            $this->ev($p, 'activity', '2026-11-06 08:10:00'),
            $this->ev($p, 'activity', '2026-11-06 09:00:00'),
            $this->ev($p, 'turn_end', '2026-11-06 09:05:00'),
        ]);
        $turn = AgentTurn::firstOrFail();
        $this->assertSame([900, 3000, 'closed', 'stop'], [$turn->active_seconds, $turn->idle_seconds, $turn->status, $turn->closed_by]);
        $this->assertSame(900, (int) WorkEntry::where('project_id', $p->id)->sum('billable_seconds'));
    }

    public function test_turn_without_end_becomes_uncertain_and_is_not_billable(): void
    {
        $u = $this->owner();
        $p = $this->project($u);
        $t = $this->token($u);
        $this->send($t, [
            $this->ev($p, 'turn_start', '2026-11-06 08:00:00'),
            $this->ev($p, 'activity', '2026-11-06 08:30:00', ['occurred_at' => '2026-11-06T08:10:00Z']),
        ]);
        // 23 saat sonra hâlâ açık; 25 saat sonra süpürme belirsiz kapatır
        Carbon::setTestNow(Carbon::parse('2026-11-07 07:00:00', 'UTC'));
        Artisan::call('oturum-suresi:supur');
        $this->assertSame(AgentTurn::OPEN, AgentTurn::firstOrFail()->status);
        Carbon::setTestNow(Carbon::parse('2026-11-07 09:00:00', 'UTC'));
        Artisan::call('oturum-suresi:supur');

        $turn = AgentTurn::firstOrFail();
        $this->assertSame([AgentTurn::UNCERTAIN, 'sweep', 600], [$turn->status, $turn->closed_by, $turn->active_seconds]);
        $e = $this->entries($p);
        $this->assertSame([[600, 0, 'uncertain', 'last_signal']], $e->map(fn ($x) => [$x->seconds, $x->billable_seconds, $x->phase, $x->source])->all());

        // Geç gelen tur sonu belirsiz kaydı faturalanabilir yapmaz
        $this->assertSame(['late'], $this->statuses($this->send($t, [$this->ev($p, 'turn_end', '2026-11-06 08:20:00')])));
        $this->assertSame(0, (int) WorkEntry::where('project_id', $p->id)->sum('billable_seconds'));
        Artisan::call('oturum-suresi:supur');
        $this->assertCount(1, $this->entries($p));
    }

    public function test_session_end_and_next_turn_close_open_turns_as_uncertain(): void
    {
        $u = $this->owner();
        $p = $this->project($u);
        $t = $this->token($u);
        $this->send($t, [
            $this->ev($p, 'turn_start', '2026-11-06 08:00:00', ['turn_id' => 'a']),
            $this->ev($p, 'activity', '2026-11-06 08:05:00', ['turn_id' => 'a']),
            // Kanca durumu kayboldu: aynı oturumda yeni tur — eski tur belirsiz
            $this->ev($p, 'turn_start', '2026-11-06 08:30:00', ['turn_id' => 'b']),
            $this->ev($p, 'activity', '2026-11-06 08:40:00', ['turn_id' => 'b']),
            $this->ev($p, 'session_end', '2026-11-06 08:41:00', ['turn_id' => null]),
        ]);
        $turns = AgentTurn::orderBy('id')->get();
        $this->assertSame([['uncertain', 'next_turn', 300], ['uncertain', 'session_end', 600]],
            $turns->map(fn ($x) => [$x->status, $x->closed_by, $x->active_seconds])->all());
        $this->assertSame(0, (int) WorkEntry::where('project_id', $p->id)->sum('billable_seconds'));
        $this->assertSame(900, (int) WorkEntry::where('project_id', $p->id)->sum('seconds'));
    }

    public function test_turn_above_cap_is_uncertain(): void
    {
        config(['is_suresi.oturum.tur_tavan_saat' => 1]);
        $u = $this->owner();
        $p = $this->project($u);
        $events = [$this->ev($p, 'turn_start', '2026-11-06 07:00:00')];
        for ($m = 10; $m <= 90; $m += 10) {
            $events[] = $this->ev($p, 'activity', '2026-11-06 07:00:00', ['occurred_at' => Carbon::parse('2026-11-06 07:00:00')->addMinutes($m)->toIso8601ZuluString()]);
        }
        $events[] = $this->ev($p, 'turn_end', '2026-11-06 08:40:00');
        $this->send($this->token($u), $events);
        $this->assertSame([AgentTurn::UNCERTAIN, 'cap'], [AgentTurn::first()->status, AgentTurn::first()->closed_by]);
        $this->assertSame(0, (int) WorkEntry::where('project_id', $p->id)->sum('billable_seconds'));
    }

    public function test_turn_bound_to_one_project(): void
    {
        $u = $this->owner();
        $p = $this->project($u);
        $q = $this->project($u, 'İkinci');
        $t = $this->token($u);
        $this->send($t, [$this->ev($p, 'turn_start', '2026-11-06 09:00:00')]);
        $r = $this->send($t, [$this->ev($q, 'turn_end', '2026-11-06 09:10:00')]);
        $this->assertSame('project_mismatch', $r->json('results.0.code'));
        $this->assertSame(AgentTurn::OPEN, AgentTurn::firstOrFail()->status);
    }

    public function test_parallel_sessions_bill_the_union_in_any_order(): void
    {
        $u = $this->owner();
        $p = $this->project($u);
        $t = $this->token($u);
        // A: 09:00–09:30 · B (Codex): 09:20–09:50 → birleşim 50 dk; ölçülen 60 dk
        $b = fn ($kind, $at) => $this->ev($p, $kind, $at, ['agent' => 'codex', 'session_id' => 'codex-thread-2', 'turn_id' => 'x']);
        $this->send($t, [$b('turn_start', '2026-11-06 09:20:00'), $b('activity', '2026-11-06 09:35:00'), $b('turn_end', '2026-11-06 09:50:00')]);
        $this->send($t, [
            $this->ev($p, 'turn_start', '2026-11-06 09:00:00'),
            $this->ev($p, 'activity', '2026-11-06 09:15:00'),
            $this->ev($p, 'turn_end', '2026-11-06 09:30:00'),
        ]);
        $this->assertSame(3600, (int) WorkEntry::where('project_id', $p->id)->sum('seconds'));
        $this->assertSame(3000, (int) WorkEntry::where('project_id', $p->id)->sum('billable_seconds'));

        $r = app(WorkTime::class)->agentReport($p->id, '2026-11');
        $this->assertSame(['seconds' => 1800, 'billable_seconds' => 1800, 'overlap_seconds' => 0, 'uncertain_seconds' => 0, 'entries' => 1], $r['agents']['codex']);
        $this->assertSame(['seconds' => 1800, 'billable_seconds' => 1200, 'overlap_seconds' => 600, 'uncertain_seconds' => 0, 'entries' => 1], $r['agents']['claude_oturum']);
        $this->assertSame(3000, $r['session_billable_seconds']);
        $this->assertSame(3000, $r['billable_seconds']);
        $this->assertSame(['codex', 'claude_oturum'], array_column($r['sessions'], 'agent')); // en son çalışılan önce

        // Başka projedeki eşzamanlı oturum bu projenin süresini düşürmez
        $q = $this->project($u, 'Diğer');
        $this->send($t, [
            $this->ev($q, 'turn_start', '2026-11-06 09:00:00', ['session_id' => 'other-session']),
            $this->ev($q, 'turn_end', '2026-11-06 09:10:00', ['session_id' => 'other-session']),
        ]);
        $this->assertSame(600, (int) WorkEntry::where('project_id', $q->id)->sum('billable_seconds'));
    }

    public function test_turn_across_month_boundary_is_split_in_istanbul_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-01 00:00:00', 'UTC'));
        $u = $this->owner();
        $p = $this->project($u);
        // İstanbul 31.10 23:50 → 01.11 00:10 = UTC 20:50 → 21:10
        $this->send($this->token($u), [
            $this->ev($p, 'turn_start', '2026-10-31 20:50:00'),
            $this->ev($p, 'activity', '2026-10-31 21:00:00'),
            $this->ev($p, 'turn_end', '2026-10-31 21:10:00'),
        ]);
        $this->assertSame([['2026-10', 600], ['2026-11', 600]], $this->entries($p)->map(fn ($e) => [$e->period, $e->billable_seconds])->all());
    }

    // ── Okuma ───────────────────────────────────────────────────────────────

    public function test_runner_package_readers_ignore_session_entries(): void
    {
        $u = $this->owner();
        $p = $this->project($u);
        $this->send($this->token($u), [
            $this->ev($p, 'turn_start', '2026-11-06 09:00:00'),
            $this->ev($p, 'turn_end', '2026-11-06 09:10:00'),
        ]);
        $w = app(WorkTime::class);
        $this->assertSame(0, $w->periodSeconds($p->id, null, '2026-11'));
        $this->assertSame(0, $w->periodBillable($p->id, null, '2026-11'));
        $this->assertSame([], $w->periodReport($p->id, null, '2026-11')['todos']);

        // Gece uzlaştırması oturum kaydının faturalanan alanına dokunmaz (paralelde 0 olabilir)
        WorkEntry::where('project_id', $p->id)->update(['billable_seconds' => 0]);
        Artisan::call('is-suresi:uzlastir');
        $this->assertSame(0, (int) WorkEntry::where('project_id', $p->id)->sum('billable_seconds'));
    }

    public function test_agent_time_tool_reads_owner_project_only(): void
    {
        $u = $this->owner();
        $p = $this->project($u);
        $this->send($this->token($u), [
            $this->ev($p, 'turn_start', '2026-11-06 09:00:00'),
            $this->ev($p, 'turn_end', '2026-11-06 09:10:00'),
        ]);
        $read = AiKey::issue($u, 'Merkez', ['read'])[1];
        $call = fn (string $tok, int $id) => $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'agent_time', 'arguments' => ['project_id' => $id, 'period' => '2026-11']]],
            ['Accept' => 'application/json, text/event-stream', 'Authorization' => "Bearer {$tok}"])->assertOk()->json('result');

        $r = $call($read, $p->id);
        $this->assertFalse($r['isError'] ?? false);
        $s = $r['structuredContent'];
        $this->assertSame([600, 600, 0], [$s['agents']['claude_oturum']['seconds'], $s['billable_seconds'], $s['uncertain_seconds']]);
        $this->assertSame([['agent' => 'claude_oturum', 'session' => 'sess-111', 'turns' => 1, 'seconds' => 600, 'billable_seconds' => 600, 'uncertain_seconds' => 0]],
            array_map(fn ($x) => array_diff_key($x, ['first_started_at' => 1, 'last_ended_at' => 1]), $s['sessions']));
        $this->assertStringNotContainsString('sess-1111-aaaa', json_encode($s));

        $other = AiKey::issue($this->owner(), 'Başka', ['read'])[1];
        $this->assertTrue($call($other, $p->id)['isError']);
    }

    public function test_event_stamped_after_turn_end_does_not_inflate_or_escape_overlap(): void
    {
        // Astra 1. tur: başlangıç 09.00, ara sinyal 09.20, tur sonu 09.10 (sıra dışı damga). Sonra 09.10–09.20 başka oturum.
        $u = $this->owner();
        $p = $this->project($u);
        $t = $this->token($u);
        $this->send($t, [
            $this->ev($p, 'turn_start', '2026-11-06 09:00:00'),
            $this->ev($p, 'activity', '2026-11-06 09:20:00'),
            $this->ev($p, 'turn_end', '2026-11-06 09:10:00'),
        ]);
        $this->assertSame([[strtotime('2026-11-06 09:00:00 UTC'), strtotime('2026-11-06 09:10:00 UTC')]], AgentTurn::first()->segments);
        $this->send($t, [
            $this->ev($p, 'turn_start', '2026-11-06 09:05:00', ['session_id' => 'ikinci']),
            $this->ev($p, 'turn_end', '2026-11-06 09:20:00', ['session_id' => 'ikinci']),
        ]);
        $this->assertSame(1200, (int) WorkEntry::where('project_id', $p->id)->sum('billable_seconds'));
    }

    public function test_project_limited_key_cannot_close_turn_of_another_project(): void
    {
        // Astra 1. tur: B'ye sınırlı anahtar, A'daki açık turun oturum kimliğiyle B'de tur açar → A'nın turu açık kalır
        $u = $this->owner();
        $a = $this->project($u, 'A');
        $b = $this->project($u, 'B');
        $this->send($this->token($u), [$this->ev($a, 'turn_start', '2026-11-06 09:00:00', ['turn_id' => 'a1'])]);
        $limited = $this->token($u, ['worktime.write'], [$b->id]);
        $this->send($limited, [
            $this->ev($b, 'turn_start', '2026-11-06 09:05:00', ['turn_id' => 'b1']),
            $this->ev($b, 'session_end', '2026-11-06 09:06:00', ['turn_id' => null]),
        ]);
        $this->assertSame(AgentTurn::OPEN, AgentTurn::where('turn_id', 'a1')->value('status'));
        $this->assertSame(AgentTurn::UNCERTAIN, AgentTurn::where('turn_id', 'b1')->value('status'));
    }

    public function test_turn_event_cap_and_per_key_event_rate(): void
    {
        config(['is_suresi.oturum.tur_en_cok_olay' => 10, 'is_suresi.oturum.dakikada_en_cok_olay' => 15]);
        $u = $this->owner();
        $p = $this->project($u);
        $t = $this->token($u);
        $events = [$this->ev($p, 'turn_start', '2026-11-06 09:00:00')];
        for ($i = 1; $i <= 11; $i++) {
            $events[] = $this->ev($p, 'activity', '2026-11-06 09:00:00', ['occurred_at' => Carbon::parse('2026-11-06 09:00:00')->addMinutes($i)->toIso8601ZuluString()]);
        }
        $r = $this->send($t, $events);
        $this->assertSame(array_merge(array_fill(0, 10, 'ok'), ['rejected', 'rejected']), $this->statuses($r));
        $this->assertSame('turn_full', $r->json('results.11.code'));
        // Tur sonu sınırdan muaf: tur kapanır
        $this->assertSame(['ok'], $this->statuses($this->send($t, [$this->ev($p, 'turn_end', '2026-11-06 09:12:00')])));
        $this->assertSame(AgentTurn::CLOSED, AgentTurn::first()->status);
        // Bu dakikada 13 olay geldi; 3 olay daha sınırı aşar
        $this->send($t, array_fill(0, 3, $this->ev($p, 'turn_start', '2026-11-06 09:30:00')))->assertStatus(429);
    }

    public function test_turn_without_duration_writes_nothing_and_sweep_does_not_retry_it(): void
    {
        $u = $this->owner();
        $p = $this->project($u);
        $this->send($this->token($u), [
            $this->ev($p, 'turn_start', '2026-11-06 09:00:00'),
            $this->ev($p, 'session_end', '2026-11-06 09:00:00', ['turn_id' => null]),
        ]);
        $this->assertSame([AgentTurn::UNCERTAIN, 0], [AgentTurn::first()->status, AgentTurn::first()->active_seconds]);
        $this->assertSame([0, 0], app(AgentEvents::class)->sweep());
        $this->assertCount(0, $this->entries($p));
    }

    public function test_manual_history_entry_previews_then_writes_once_and_shows_separately(): void
    {
        $u = $this->owner();
        $p = $this->project($u);
        $args = ['proje' => $p->id, '--ay' => '2026-11', '--dakika' => 204, '--baslik' => 'Web sitesi (geçmiş)',
            '--neden' => 'Kanca öncesi oturum 6505bdd1', '--kim' => 'Aydın onayı', '--anahtar' => 'izgi-web-6505bdd1'];

        // --onay olmadan yalnız önizleme
        $this->assertSame(0, Artisan::call('oturum-suresi:gecmis-yaz', $args));
        $this->assertStringContainsString('Önizleme', Artisan::output());
        $this->assertSame(0, WorkEntry::count());

        Artisan::call('oturum-suresi:gecmis-yaz', $args + ['--onay' => true]);
        Artisan::call('oturum-suresi:gecmis-yaz', array_merge($args, ['--onay' => true, '--dakika' => 999]));   // aynı anahtar: yazılmaz
        $e = WorkEntry::sole();
        $this->assertSame(['elle', 'manual', 12240, 12240, 'Aydın onayı', 'Kanca öncesi oturum 6505bdd1'],
            [$e->agent, $e->source, $e->seconds, $e->billable_seconds, $e->recorded_by, $e->note]);

        $r = app(WorkTime::class)->agentReport($p->id, '2026-11');
        $this->assertSame(12240, $r['agents']['elle']['billable_seconds']);
        $this->assertSame(12240, $r['billable_seconds']);
        $this->assertSame([['title' => 'Web sitesi (geçmiş)', 'note' => 'Kanca öncesi oturum 6505bdd1', 'recorded_by' => 'Aydın onayı', 'seconds' => 12240]],
            array_map(fn ($m) => array_diff_key($m, ['recorded_at' => 1]), $r['manual_entries']));
        // Runner paket faturası elle kaydı da görmez
        $this->assertSame(0, app(WorkTime::class)->periodBillable($p->id, null, '2026-11'));

        $this->assertSame(1, Artisan::call('oturum-suresi:gecmis-yaz', ['proje' => $p->id, '--ay' => '2026-11', '--dakika' => 10]));
        // Astra 5. tur: uzun anahtar kesilip başka kayıtla birleşmez, reddedilir
        $this->assertSame(1, Artisan::call('oturum-suresi:gecmis-yaz', array_merge($args, ['--onay' => true, '--anahtar' => str_repeat('a', 65)])));
        $this->assertSame(1, WorkEntry::count());
        try {
            app(WorkTime::class)->recordManual($p, '2026-11', 60, 'x', 'n', 'k', str_repeat('a', 64)."\n");
            $this->fail('satır sonlu anahtar kabul edildi');
        } catch (\InvalidArgumentException) {
            $this->assertSame(1, WorkEntry::count());
        }
    }

    public function test_sweep_writes_closed_turn_whose_entry_was_missing(): void
    {
        $u = $this->owner();
        $p = $this->project($u);
        $this->send($this->token($u), [
            $this->ev($p, 'turn_start', '2026-11-06 09:00:00'),
            $this->ev($p, 'turn_end', '2026-11-06 09:10:00'),
        ]);
        WorkEntry::query()->delete();
        [$closed, $written] = app(AgentEvents::class)->sweep();
        $this->assertSame([0, 1], [$closed, $written]);
        $this->assertSame(600, (int) WorkEntry::where('project_id', $p->id)->sum('billable_seconds'));
    }
}
