<?php

namespace Tests\Feature;

use App\Models\AiKey;
use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Models\TodoAttempt;
use App\Models\User;
use App\Models\WorkEntry;
use App\Services\WorkTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * İş süresi — sözleşme (docs/IS-SURESI.md).
 *
 *   • Sayılan: runner'ın `done` ile bıraktığı denemenin alış → bırakış süresi.
 *   • Sayılmayan: claude_failed, yarıda kaybolan runner (kira doldu, iş hâlâ in_progress), kuyruk ve karar beklemesi.
 *   • Karar bu denemede sorulduysa sayım soru anında durur.
 *   • Kira doldu ama iş bitmişse (yalnız bırakma bildirimi kayboldu): son kira yenilemesine kadar.
 *   • Kayıt değişmez: iş/portal silinse de ay toplamı kalır. Ay İstanbul saatidir; ayı aşan çalışma bölünür.
 */
class WorkTimeTest extends TestCase
{
    use RefreshDatabase;

    private const RUNNER = 'runner-aaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        config(['kira.enabled' => true, 'services.telegram.bot_token' => '123456:'.str_repeat('P', 35)]);
        Carbon::setTestNow(Carbon::parse('2026-10-20 08:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function project(): Project
    {
        $u = User::factory()->subscribed()->create();

        return Project::create(['name' => 'Süre '.uniqid(), 'created_by' => $u->id]);
    }

    private function todo(Project $p, array $attrs = []): Todo
    {
        return $p->todos()->create(array_merge([
            'title' => 'Giriş sayfası', 'status' => 'open', 'priority' => 'medium', 'approved' => true,
        ], $attrs));
    }

    /** @return array{0: TestResponse, 1: array<string, string>} */
    private function claim(Project $p): array
    {
        $res = $this->postJson('/api/dev/claim', [], ['X-API-Key' => $p->api_key, 'X-Runner-Id' => self::RUNNER]);
        $res->assertOk()->assertJsonPath('claimed', true);

        return [$res, ['X-API-Key' => $res->json('attempt.key')]];
    }

    private function later(int $minutes): void
    {
        Carbon::setTestNow(now()->addMinutes($minutes));
    }

    /** Runner gibi çalışır: kirayı birkaç dakikada bir yeniler. */
    private function workFor(array $h, int $minutes): void
    {
        while ($minutes > 0) {
            $step = min(5, $minutes);
            $this->later($step);
            $minutes -= $step;
            $this->postJson('/api/dev/attempts/renew', [], $h)->assertOk();
        }
    }

    // ── Sayım kuralı ─────────────────────────────────────────────────────────

    public function test_successful_attempt_counts_claim_to_release(): void
    {
        $p = $this->project();
        $t = $this->todo($p);
        [, $h] = $this->claim($p);

        $this->workFor($h, 37);
        $this->postJson("/api/dev/todos/{$t->id}/status", ['status' => 'done'], $h)->assertOk();
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();

        $e = WorkEntry::sole();
        $this->assertSame(37 * 60, $e->seconds);
        $this->assertSame(WorkEntry::SOURCE_RELEASED, $e->source);
        $this->assertSame('2026-10', $e->period);
        $this->assertSame($t->id, $e->todo_id);
        $this->assertSame($p->id, $e->project_id);
        $this->assertSame('Giriş sayfası', $e->title);
        $this->assertSame(TodoAttempt::sole()->id, $e->todo_attempt_id);
    }

    public function test_release_without_reason_counts_as_done(): void
    {
        $p = $this->project();
        $this->todo($p);
        [, $h] = $this->claim($p);
        $this->later(5);
        $this->postJson('/api/dev/attempts/release', [], $h)->assertOk();

        $this->assertSame(300, WorkEntry::sole()->seconds, 'runner nedensiz bırakırsa sunucu done sayar (eski davranış)');
    }

    public function test_failed_attempt_and_queue_wait_are_not_counted(): void
    {
        $p = $this->project();
        $t = $this->todo($p);
        $this->later(90); // kuyrukta bekleme
        [, $h] = $this->claim($p);
        $this->later(20);
        $this->postJson('/api/dev/attempts/release', ['reason' => 'claude_failed'], $h)->assertOk();

        $this->assertSame(0, WorkEntry::count());
        $this->assertSame('decision', $t->fresh()->status);
    }

    public function test_runner_lost_mid_work_is_not_counted(): void
    {
        $p = $this->project();
        $t = $this->todo($p);
        [, $h] = $this->claim($p);
        $this->later(3);
        $this->postJson('/api/dev/attempts/renew', [], $h)->assertOk();

        $this->later(11);
        $this->artisan('runner:kira-tara')->assertSuccessful();

        $this->assertSame('decision', $t->fresh()->status);
        $this->assertSame(0, WorkEntry::count(), 'yarıda kaybolan runner altyapı hatasıdır');
    }

    public function test_finished_job_with_lost_release_counts_until_last_renewal(): void
    {
        $p = $this->project();
        $t = $this->todo($p);
        [, $h] = $this->claim($p);
        $this->later(8);
        $this->postJson('/api/dev/attempts/renew', [], $h)->assertOk();
        $this->later(4);
        $this->postJson("/api/dev/todos/{$t->id}/status", ['status' => 'done'], $h)->assertOk();
        // "bıraktım" isteği sunucuya ulaşmadı; kira 8. dakikadaki yenilemeden 10 dk sonra doldu

        $this->later(20);
        $this->artisan('runner:kira-tara')->assertSuccessful();

        $e = WorkEntry::sole();
        $this->assertSame(8 * 60, $e->seconds, 'son canlılık sinyali = son yenileme');
        $this->assertSame(WorkEntry::SOURCE_LAST_SIGNAL, $e->source);
        $this->assertSame('done', $t->fresh()->status);
    }

    public function test_decision_asked_in_attempt_stops_the_clock_and_resume_counts_again(): void
    {
        $p = $this->project();
        $t = $this->todo($p);
        [, $h] = $this->claim($p);

        $this->workFor($h, 12);
        $this->postJson("/api/dev/todos/{$t->id}/decision", [
            'question' => 'Renk mavi mi olsun?', 'options' => ['Mavi', 'Yeşil'],
            'session_id' => '3f2b1c9a-7d4e-4c8b-9a1f-0e5d6c7b8a90',
        ], $h)->assertOk();
        $this->later(2);
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();

        $this->assertSame(12 * 60, WorkEntry::sole()->seconds, 'soru ile bırakış arası sayılmaz');

        // Karar iki gün bekledi — sayılmaz
        $this->later(2 * 24 * 60);
        $this->actingAs(User::find($p->created_by))
            ->postJson("/api/admin/todos/{$t->id}/decision", ['answer' => 'Mavi', 'decision_version' => $t->fresh()->decision_version])->assertOk();
        [$res, $h2] = $this->claim($p);
        $res->assertJsonPath('kind', 'decision');
        $this->later(9);
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h2)->assertOk();

        $this->assertSame([12 * 60, 9 * 60], WorkEntry::orderBy('id')->pluck('seconds')->all());
        $this->assertSame([$t->id => 21 * 60], app(WorkTime::class)->secondsByTodo([$t->id]));
    }

    // ── Değişmez kayıt ve ay ─────────────────────────────────────────────────

    public function test_entry_survives_todo_and_portal_deletion_with_frozen_attribution(): void
    {
        $p = $this->project();
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);
        $t = $this->todo($p, ['portal_id' => $portal->id, 'title' => 'Fatura ekranı']);
        [, $h] = $this->claim($p);
        $this->workFor($h, 30);
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();

        $this->assertSame($portal->id, WorkEntry::sole()->portal_id);
        $t->update(['title' => 'Yeni başlık']);
        $portal->delete();
        $t->delete();

        $e = WorkEntry::sole();
        $this->assertNull($e->todo_id);
        $this->assertNull($e->todo_attempt_id);
        $this->assertSame($portal->id, $e->portal_id, 'portal bağı dondurulur');
        $this->assertSame('Fatura ekranı', $e->title);
        $this->assertSame(1800, app(WorkTime::class)->periodSeconds($p->id, $portal->id, '2026-10'));
    }

    public function test_attempt_crossing_istanbul_month_boundary_is_split(): void
    {
        // İstanbul 31.10 23:40 = 20:40 UTC; çalışma 1 saat sürüyor
        Carbon::setTestNow(Carbon::parse('2026-10-31 20:40:00', 'UTC'));
        $p = $this->project();
        $this->todo($p);
        [, $h] = $this->claim($p);
        $this->workFor($h, 60);
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();

        $rows = WorkEntry::orderBy('period')->get();
        $this->assertSame(['2026-10', '2026-11'], $rows->pluck('period')->all());
        $this->assertSame([20 * 60, 40 * 60], $rows->pluck('seconds')->all());
    }

    public function test_split_helper_and_period_rules(): void
    {
        $w = app(WorkTime::class);
        $a = CarbonImmutable::parse('2026-12-31 20:30:00', 'UTC'); // İstanbul 23:30
        $parts = $w->split($a, $a->addHours(2));
        $this->assertSame(['2026-12', '2027-01'], array_column($parts, 0));
        $this->assertSame('2026-12-31T21:00:00+00:00', $parts[0][2]->toIso8601String());

        $this->assertSame([], $w->split($a, $a));
        $this->assertTrue(WorkTime::validPeriod('2026-10'));
        foreach (['2026-13', '2026-1', '26-10', '2026/10', null, 202610] as $bad) {
            $this->assertFalse(WorkTime::validPeriod($bad), json_encode($bad));
        }
        $this->assertSame('2026-11', WorkTime::currentPeriod(Carbon::parse('2026-10-31 21:00:00', 'UTC')));
    }

    // ── Ekran ────────────────────────────────────────────────────────────────

    public function test_portal_and_panel_show_todo_time_and_month_total(): void
    {
        $p = $this->project();
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);
        $mine = $this->todo($p, ['portal_id' => $portal->id, 'title' => 'Portal işi', 'priority' => 'high']);
        $this->todo($p, ['title' => 'İç iş']);
        foreach ([25, 7] as $min) { // önce portal işi (yüksek öncelik), sonra iç iş
            [$res, $h] = $this->claim($p);
            $id = $res->json('todo.id');
            $this->workFor($h, $min);
            $this->postJson("/api/dev/todos/{$id}/status", ['status' => 'done'], $h)->assertOk();
            $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();
        }

        $res = $this->getJson("/api/portal/{$p->client_key}/p/{$portal->token}")->assertOk();
        $res->assertJsonPath('work', ['period' => '2026-10', 'timezone' => 'Europe/Istanbul', 'seconds' => 25 * 60]);
        $res->assertJsonPath('todos.0.id', $mine->id)->assertJsonPath('todos.0.work_seconds', 25 * 60);
        $this->assertCount(1, $res->json('todos'), 'portal yalnız kendi işini görür');

        $panel = $this->actingAs(User::find($p->created_by))->getJson("/api/admin/projects/{$p->id}")->assertOk();
        $panel->assertJsonPath('work.seconds', 32 * 60)->assertJsonPath('work.period', '2026-10');
        $this->assertEqualsCanonicalizing([25 * 60, 7 * 60], array_column($panel->json('todos'), 'work_seconds'));

        // Yeni talep 0 ile doğar; karar cevabı yanıtı işin süresini taşır
        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos", ['description' => 'Yeni istek'])
            ->assertCreated()->assertJsonPath('todo.work_seconds', 0);
        $mine->forceFill(['status' => 'decision', 'decision_question' => 'Hangisi?', 'decision_options' => ['A', 'B']])->save();
        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$mine->id}/decision", ['answer' => 'A', 'decision_version' => $mine->fresh()->decision_version])
            ->assertOk()->assertJsonPath('todo.work_seconds', 25 * 60);
    }

    // ── MCP read tools ─────────────────────────────────────────────────────────

    /** tools/call → [isError, structuredContent ya da metin] */
    private function arac(string $token, string $tool, array $args): array
    {
        config(['mcp_ai.enabled' => true]);
        $r = $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $args]],
            ['Accept' => 'application/json, text/event-stream', 'Authorization' => "Bearer {$token}"])->assertOk()->json('result');

        return [(bool) ($r['isError'] ?? false), $r['structuredContent'] ?? ($r['content'][0]['text'] ?? null)];
    }

    public function test_work_time_tool_reports_month_for_owner_only_without_secrets(): void
    {
        $p = $this->project();
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);
        $t = $this->todo($p, ['portal_id' => $portal->id, 'title' => 'Ödeme sayfası', 'admin_note' => 'GIZLI-TALIMAT']);
        [, $h] = $this->claim($p);
        $this->workFor($h, 40);
        $this->postJson("/api/dev/todos/{$t->id}/status", ['status' => 'done'], $h)->assertOk();
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();
        $token = AiKey::issue(User::find($p->created_by), 'Merkez', ['read'])[1];

        [$err, $out] = $this->arac($token, 'work_time', ['project_id' => $p->id, 'portal_id' => $portal->id, 'period' => '2026-10']);
        $this->assertFalse($err);
        $this->assertSame([$p->id, $portal->id, '2026-10', 'Europe/Istanbul', 2400, 1],
            [$out['project_id'], $out['portal_id'], $out['period'], $out['timezone'], $out['total_seconds'], $out['todo_count']]);
        $this->assertSame([$t->id, 'Ödeme sayfası', 'done', 2400, 1],
            [$out['todos'][0]['todo_id'], $out['todos'][0]['title'], $out['todos'][0]['status'], $out['todos'][0]['seconds'], $out['todos'][0]['entries']]);
        $raw = json_encode($out);
        foreach ([$p->api_key, $p->client_key, $portal->token, 'GIZLI-TALIMAT', 'dpa_'] as $sir) {
            $this->assertStringNotContainsString($sir, $raw);
        }

        [, $bos] = $this->arac($token, 'work_time', ['project_id' => $p->id, 'period' => '2026-09']);
        $this->assertSame(0, $bos['total_seconds']);
        [$err, $msg] = $this->arac($token, 'work_time', ['project_id' => $p->id, 'period' => '2026-1']);
        $this->assertTrue($err);
        $this->assertStringContainsString('YYYY-MM', $msg);

        $yabanci = AiKey::issue(User::factory()->subscribed()->create(), 'Başkası', ['read'])[1];
        [$err] = $this->arac($yabanci, 'work_time', ['project_id' => $p->id, 'period' => '2026-10']);
        $this->assertTrue($err, 'başkasının projesi bulunamaz');
    }

    public function test_pending_decisions_tool_lists_unanswered_questions_with_person(): void
    {
        $p = $this->project();
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);
        $bekleyen = $this->todo($p, ['portal_id' => $portal->id, 'portal_person_ref' => 'acr:yetkili:7:1', 'status' => 'decision',
            'decision_question' => 'Logo sola mı?', 'decision_options' => ['Sola', 'Ortaya'], 'decision_requested_at' => now()]);
        $bekleyen->forceFill(['decision_version' => 2])->save();
        $this->todo($p, ['portal_id' => $portal->id, 'status' => 'decision', 'decision_question' => 'Cevaplı', 'decision_answer' => 'Evet']);
        $this->todo($p, ['status' => 'decision', 'decision_question' => 'İç soru']);
        $token = AiKey::issue(User::find($p->created_by), 'Merkez', ['read'])[1];

        [$err, $out] = $this->arac($token, 'pending_decisions', ['project_id' => $p->id, 'portal_id' => $portal->id]);
        $this->assertFalse($err);
        $this->assertSame([[
            'todo_id' => $bekleyen->id, 'kind' => 'decision', 'estimate_seconds' => null, 'title' => 'Giriş sayfası', 'portal_id' => $portal->id, 'person_ref' => 'acr:yetkili:7:1',
            'question' => 'Logo sola mı?', 'options' => ['Sola', 'Ortaya'], 'version' => 2, 'requested_at' => now()->toIso8601String(),
        ]], $out['decisions']);
        [, $hepsi] = $this->arac($token, 'pending_decisions', ['project_id' => $p->id]);
        $this->assertCount(2, $hepsi['decisions'], 'portalsız proje sorusu da listede; cevaplı soru yok');
    }

    public function test_period_report_groups_by_todo_and_filters_portal(): void
    {
        $p = $this->project();
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);
        $a = $this->todo($p, ['portal_id' => $portal->id, 'title' => 'A işi', 'priority' => 'high']);
        $this->todo($p, ['title' => 'İç iş']);

        // A işinin iki denemesi, iç işin bir denemesi
        foreach ([10, 15] as $min) {
            $a->forceFill(['status' => 'open'])->save();
            [$res, $h] = $this->claim($p);
            $res->assertJsonPath('todo.id', $a->id);
            $this->workFor($h, $min);
            $this->postJson("/api/dev/todos/{$a->id}/status", ['status' => 'done'], $h)->assertOk();
            $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();
            $a->refresh();
        }
        [$res, $h] = $this->claim($p);
        $res->assertJsonPath('todo.title', 'İç iş');
        $this->later(7);
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();
        $a->update(['title' => 'A işi (yeni ad)']);

        $w = app(WorkTime::class);
        $all = $w->periodReport($p->id, null, '2026-10');
        $this->assertSame(32 * 60, $all['total_seconds']);
        $this->assertCount(2, $all['todos']);

        $only = $w->periodReport($p->id, $portal->id, '2026-10');
        $this->assertSame(25 * 60, $only['total_seconds']);
        $this->assertSame([[
            'todo_id' => $a->id, 'title' => 'A işi (yeni ad)', 'status' => 'done', 'seconds' => 25 * 60, 'entries' => 2,
        ]], array_map(fn ($t) => array_intersect_key($t, array_flip(['todo_id', 'title', 'status', 'seconds', 'entries'])), $only['todos']));
        $this->assertStringEndsWith('+00:00', $only['todos'][0]['last_ended_at']);
        $this->assertSame(0, $w->periodReport($p->id, null, '2026-09')['total_seconds']);
    }
}
