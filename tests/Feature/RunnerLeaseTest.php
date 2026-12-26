<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Models\TodoAttempt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Atomik iş alma / iş kirası — sözleşme (docs/IS-KIRASI.md).
 *
 *   • İşi sunucu verir (claim): kilitli, kapasiteli, ajanın bugünkü sırasıyla aynı.
 *   • İş anahtarı (dpa_…) yalnız kendi işini görür ve yalnız ona, kira canlıyken yazar.
 *   • Proje anahtarı başka runner'ın kiradaki işine yazamaz; katı modda iş yalnız claim ile alınır.
 *   • Kira dolarsa iş kendiliğinden sıraya girmez: `decision` olur, sahibine sorulur.
 *   • Bayrak kapalıyken claim 404 ve eski davranış birebir sürer.
 */
class RunnerLeaseTest extends TestCase
{
    use RefreshDatabase;

    private const RUNNER_A = 'runner-aaaaaaaaaaaaaaaa';

    private const RUNNER_B = 'runner-bbbbbbbbbbbbbbbb';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        config([
            'kira.enabled' => true,
            'services.telegram.bot_token' => '123456:'.str_repeat('P', 35),
        ]);
        Carbon::setTestNow(Carbon::parse('2026-10-19 08:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Yardımcılar ──────────────────────────────────────────────────────────

    private function owner(): User
    {
        $u = User::factory()->subscribed()->create();
        $u->notificationSettings()->create(['runner_watch_enabled' => true, 'runner_silent_minutes' => 15])->bindChat('555');

        return $u;
    }

    private function project(array $attrs = [], ?User $owner = null): Project
    {
        return Project::create(array_merge(['name' => 'Kira '.uniqid(), 'created_by' => ($owner ?? $this->owner())->id], $attrs));
    }

    private function todo(Project $p, array $attrs = []): Todo
    {
        return $p->todos()->create(array_merge([
            'title' => 'İş', 'status' => 'open', 'priority' => 'medium', 'approved' => true,
        ], $attrs));
    }

    private function claim(Project $p, string $runner = self::RUNNER_A, array $body = []): TestResponse
    {
        return $this->postJson('/api/dev/claim', $body, ['X-API-Key' => $p->api_key, 'X-Runner-Id' => $runner]);
    }

    private function as(string $key): array
    {
        return ['X-API-Key' => $key];
    }

    // ── Bayrak ───────────────────────────────────────────────────────────────

    public function test_disabled_claim_is_404_and_legacy_flow_unchanged(): void
    {
        config(['kira.enabled' => false]);
        $p = $this->project(['lease_mode' => 'strict']);
        $t = $this->todo($p);

        $this->claim($p)->assertNotFound();
        // Katı mod bayrak kapalıyken etkisiz: eski runner işi görür ve alır
        $this->getJson('/api/dev/todos?status=open', $this->as($p->api_key))->assertOk()->assertJsonPath('todos.0.id', $t->id);
        $this->postJson("/api/dev/todos/{$t->id}/status", ['status' => 'in_progress'], $this->as($p->api_key))->assertOk();
    }

    // ── İş alma ──────────────────────────────────────────────────────────────

    public function test_claim_picks_same_order_as_agent_and_issues_job_key(): void
    {
        $p = $this->project();
        $oldest = $this->todo($p, ['title' => 'Eski yüksek', 'priority' => 'high']);
        $oldest->forceFill(['created_at' => now()->subHour()])->save();
        $this->todo($p, ['title' => 'Yeni yüksek', 'priority' => 'high']);
        $this->todo($p, ['title' => 'Kritik değil', 'priority' => 'low']);

        $res = $this->claim($p)->assertOk()->assertJsonPath('claimed', true)->assertJsonPath('kind', 'work');

        $res->assertJsonPath('todo.id', $oldest->id);
        $key = $res->json('attempt.key');
        $this->assertStringStartsWith('dpa_', $key);
        $this->assertSame('in_progress', $oldest->fresh()->status);
        $attempt = TodoAttempt::sole();
        $this->assertSame(TodoAttempt::hashKey($key), $attempt->key_hash, 'anahtarın yalnız özeti saklanır');
        $this->assertNotSame($key, $attempt->key_hash);
        $this->assertSame(60, $res->json('attempt.renew_seconds'));
        $this->assertSame(600, $res->json('attempt.lease_seconds'), 'runner yerel sınırı kira süresinden hesaplar');
    }

    /**
     * İş sırası (02.11.2026, Aydın kararı): önce öncelik, aynı öncelikte en eski iş önce, aynı anda açılanlarda
     * küçük id önce. Claim ile eski akışın status=open listesi aynı sırayı verir; okuma listeleri yeni önce kalır.
     */
    public function test_queue_order_is_priority_then_oldest_first_for_claim_and_legacy_list(): void
    {
        $p = $this->project(['max_parallel' => 10]);
        $newHigh = $this->todo($p, ['title' => 'Yeni yüksek', 'priority' => 'high']);
        $oldHigh = $this->todo($p, ['title' => 'Eski yüksek', 'priority' => 'high']);
        $oldHigh->forceFill(['created_at' => now()->subDays(2)])->save(); // id büyük ama tarih eski: tarih kazanır
        $oldLow = $this->todo($p, ['title' => 'Çok eski düşük', 'priority' => 'low']);
        $oldLow->forceFill(['created_at' => now()->subDays(9)])->save(); // yaş önceliği geçmez
        $tieA = $this->todo($p, ['title' => 'Orta A', 'priority' => 'medium']);
        $tieB = $this->todo($p, ['title' => 'Orta B', 'priority' => 'medium']); // aynı an: küçük id önce
        $critical = $this->todo($p, ['title' => 'Kritik', 'priority' => 'critical']);
        $expected = [$critical->id, $oldHigh->id, $newHigh->id, $tieA->id, $tieB->id, $oldLow->id];

        $list = $this->getJson('/api/dev/todos?status=open', $this->as($p->api_key))->assertOk()->json('todos');
        $this->assertSame($expected, array_column($list, 'id'), 'eski akışın iş listesi');

        $all = $this->getJson('/api/dev/todos', $this->as($p->api_key))->assertOk()->json('todos');
        $this->assertSame([$critical->id, $newHigh->id, $oldHigh->id], array_slice(array_column($all, 'id'), 0, 3),
            'okuma listesi değişmedi: öncelik, yeni önce');

        $claimed = [];
        foreach ($expected as $_) {
            $claimed[] = $this->claim($p)->assertJsonPath('claimed', true)->json('todo.id');
        }
        $this->assertSame($expected, $claimed, 'claim aynı sırayla verir');
        $this->claim($p)->assertJsonPath('claimed', false);
    }

    public function test_second_runner_is_busy_when_capacity_is_one(): void
    {
        $p = $this->project();
        $this->todo($p);
        $this->todo($p);

        $this->claim($p, self::RUNNER_A)->assertJsonPath('claimed', true);
        $this->claim($p, self::RUNNER_B)->assertJsonPath('claimed', false)->assertJsonPath('reason', 'busy');
    }

    public function test_parallel_capacity_gives_different_jobs_never_the_same(): void
    {
        $p = $this->project(['max_parallel' => 3]);
        $this->todo($p, ['title' => 'Bir']);
        $this->todo($p, ['title' => 'İki']);

        $a = $this->claim($p, self::RUNNER_A)->json('todo.id');
        $b = $this->claim($p, self::RUNNER_B)->json('todo.id');
        $c = $this->claim($p, 'runner-cccccccccccccccc')->assertJsonPath('reason', 'empty');

        $this->assertNotSame($a, $b);
        $this->assertSame(2, TodoAttempt::count());
    }

    public function test_legacy_in_progress_todo_counts_toward_capacity(): void
    {
        $p = $this->project();
        $this->todo($p, ['status' => 'in_progress']); // eski runner'ın işi
        $this->todo($p);

        $this->claim($p)->assertJsonPath('reason', 'busy');
    }

    public function test_same_request_id_returns_same_job_with_new_key(): void
    {
        $p = $this->project(['max_parallel' => 5]);
        $this->todo($p);
        $this->todo($p);

        $first = $this->claim($p, self::RUNNER_A, ['request_id' => 'tur-0001-abcd']);
        $again = $this->claim($p, self::RUNNER_A, ['request_id' => 'tur-0001-abcd']);

        $this->assertSame($first->json('todo.id'), $again->json('todo.id'));
        $this->assertSame(1, TodoAttempt::count(), 'kayıp yanıt tekrarı ikinci iş almaz');
        $this->getJson('/api/dev/todos', $this->as($first->json('attempt.key')))->assertUnauthorized();
        $this->getJson('/api/dev/todos', $this->as($again->json('attempt.key')))->assertOk();
    }

    public function test_claim_respects_approval_gates(): void
    {
        $human = $this->project(['requires_approval' => true, 'human_approval' => true]);
        $this->todo($human, ['approved' => false]);
        $this->claim($human)->assertJsonPath('reason', 'empty');

        $ai = $this->project();
        $portal = ClientPortal::create(['project_id' => $ai->id, 'name' => 'P']);
        $this->todo($ai, ['approved' => false, 'portal_id' => $portal->id]);
        $this->todo($ai, ['approved' => false, 'assigned_agent' => 'developer']);
        $this->claim($ai)->assertJsonPath('reason', 'empty');
    }

    public function test_claim_requires_project_key_runner_id_and_subscription(): void
    {
        config(['claw.self_hosted' => false]);
        $p = $this->project();
        $this->todo($p);
        $this->todo($p);

        $this->postJson('/api/dev/claim', [], $this->as($p->api_key))->assertStatus(422)->assertJsonPath('error', 'runner_id_required');
        $key = $this->claim($p)->json('attempt.key');
        $this->postJson('/api/dev/claim', [], $this->as($key) + ['X-Runner-Id' => self::RUNNER_A])->assertForbidden();

        $free = $this->project([], User::factory()->create(['subscription_plan' => 'free']));
        $this->todo($free);
        $this->claim($free)->assertForbidden()->assertJsonPath('error', 'subscription_required');
    }

    // ── İş anahtarı ──────────────────────────────────────────────────────────

    public function test_job_key_sees_only_its_job_even_with_status_open_filter(): void
    {
        $p = $this->project(['max_parallel' => 2]);
        $this->todo($p, ['title' => 'Başka iş']);
        $mine = $this->claim($p);
        $key = $mine->json('attempt.key');

        $list = $this->getJson('/api/dev/todos?status=open', $this->as($key))->assertOk()->json('todos');
        $this->assertSame([$mine->json('todo.id')], array_column($list, 'id'), 'eski istem "status=open" der; ajan kendi işini bulur');
        $this->getJson('/api/dev/todos?status=in_progress', $this->as($key))->assertJsonPath('todos.0.id', $mine->json('todo.id'));
        $this->postJson('/api/dev/todos/'.$mine->json('todo.id').'/status', ['status' => 'done'], $this->as($key))->assertOk();
        $this->getJson('/api/dev/todos?status=in_progress', $this->as($key))->assertJsonPath('todos', [], 'bitmiş iş yetim sanılmaz');
        $this->getJson('/api/dev/todos', $this->as($key))->assertJsonPath('todos.0.status', 'done');
        $this->getJson('/api/dev/todos?decision_ready=1', $this->as($key))->assertJsonPath('todos', []);
        $this->getJson('/api/dev/todos?pending_approval=1', $this->as($key))->assertJsonPath('todos', []);
    }

    public function test_job_key_writes_only_its_own_job(): void
    {
        $p = $this->project(['max_parallel' => 2]);
        $other = $this->todo($p, ['title' => 'Başka iş', 'priority' => 'low']);
        $this->todo($p, ['title' => 'Benim işim', 'priority' => 'high']);
        $res = $this->claim($p);
        $id = $res->json('todo.id');
        $this->assertNotSame($other->id, $id);
        $h = $this->as($res->json('attempt.key'));

        $this->postJson("/api/dev/todos/{$id}/status", ['status' => 'in_progress'], $h)->assertOk();
        $this->postJson("/api/dev/todos/{$id}/comment", ['body' => 'ilerleme'], $h)->assertOk();
        $this->postJson("/api/dev/todos/{$id}/update", ['assigned_agent' => 'developer', 'status' => 'open'], $h)->assertOk();

        $this->postJson("/api/dev/todos/{$other->id}/status", ['status' => 'done'], $h)->assertStatus(409)->assertJsonPath('error', 'not_your_job');
        $this->postJson("/api/dev/todos/{$other->id}/comment", ['body' => 'x'], $h)->assertStatus(409);
        $this->assertSame('open', $other->fresh()->status);

        // Yeni iş açmak serbest (tester'ın hata kaydı)
        $this->postJson('/api/dev/todos', ['title' => 'Bulunan hata'], $h)->assertCreated();
    }

    public function test_normal_mode_lets_project_key_write_for_env_based_workflows(): void
    {
        // acr-claw / acr-ticaret iş akışları anahtarı .env'den okur: normal modda bozulmasın
        $p = $this->project();
        $this->todo($p);
        $id = $this->claim($p)->json('todo.id');

        $this->postJson("/api/dev/todos/{$id}/comment", ['body' => 'ilerleme'], $this->as($p->api_key))->assertOk();
        $this->postJson("/api/dev/todos/{$id}/status", ['status' => 'done'], $this->as($p->api_key))->assertOk();
    }

    public function test_strict_orphan_without_lease_is_handed_to_owner(): void
    {
        $p = $this->project(['lease_mode' => 'strict']);
        $old = $this->todo($p, ['status' => 'in_progress']); // kira düzeninden önce başlamış
        \Illuminate\Support\Facades\DB::table('todos')->where('id', $old->id)->update(['updated_at' => now()->subMinutes(30)]);
        $this->todo($p, ['title' => 'Sıradaki']);

        $this->claim($p)->assertJsonPath('claimed', true);

        $this->assertSame('decision', $old->fresh()->status, 'sahipsiz iş projeyi sonsuza dek dolu göstermez');
        $this->assertStringContainsString('kira düzeninden önce', $old->fresh()->decision_question);
    }

    public function test_project_key_cannot_touch_a_leased_job_in_strict_mode(): void
    {
        $p = $this->project(['lease_mode' => 'strict']);
        $this->todo($p);
        $id = $this->claim($p)->json('todo.id');
        $h = $this->as($p->api_key);

        // Eski runner'ın yetim kurtarması çalışan işi open'a ÇEKEMEZ
        $this->postJson("/api/dev/todos/{$id}/status", ['status' => 'open'], $h)->assertStatus(409)->assertJsonPath('error', 'leased');
        $this->postJson("/api/dev/todos/{$id}/update", ['status' => 'open'], $h)->assertStatus(409);
        $this->postJson("/api/dev/todos/{$id}/comment", ['body' => '🧟 Yetim iş'], $h)->assertStatus(409);
        $this->postJson("/api/dev/todos/{$id}/decision", ['question' => 'q', 'session_id' => 'aaaaaaaa-bbbb'], $h)->assertStatus(409);

        $this->assertSame('in_progress', Todo::find($id)->status);
    }

    // ── Kira ─────────────────────────────────────────────────────────────────

    public function test_renew_extends_and_expired_lease_is_refused(): void
    {
        $p = $this->project();
        $this->todo($p);
        $res = $this->claim($p);
        $h = $this->as($res->json('attempt.key'));
        $id = $res->json('todo.id');

        Carbon::setTestNow(now()->addMinutes(8));
        $this->postJson('/api/dev/attempts/renew', [], $h)->assertOk();
        Carbon::setTestNow(now()->addMinutes(8)); // ilk kira bitti, yenilenen sürüyor
        $this->postJson("/api/dev/todos/{$id}/comment", ['body' => 'hâlâ çalışıyorum'], $h)->assertOk();

        Carbon::setTestNow(now()->addMinutes(11));
        $this->postJson('/api/dev/attempts/renew', [], $h)->assertStatus(409)->assertJsonPath('error', 'lease_lost');
        $this->postJson("/api/dev/todos/{$id}/status", ['status' => 'done'], $h)->assertStatus(409)->assertJsonPath('error', 'lease_lost');
    }

    public function test_expired_lease_hands_job_to_owner_as_decision(): void
    {
        $p = $this->project();
        $t = $this->todo($p, ['title' => 'Yarım iş']);
        $key = $this->claim($p)->json('attempt.key');

        Carbon::setTestNow(now()->addMinutes(11));
        $this->artisan('runner:kira-tara')->assertSuccessful();

        $t->refresh();
        $this->assertSame('decision', $t->status, 'iş kendiliğinden sıraya GİRMEZ');
        $this->assertNull($t->decision_session_id);
        $this->assertStringContainsString('ses vermiyor', $t->decision_question);
        $this->assertSame(TodoAttempt::EXPIRED, TodoAttempt::sole()->status);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === '555'
            && str_contains($r['text'], 'Runner kayboldu'));
        // Zombi ajan artık okuyamaz da
        $this->getJson('/api/dev/todos', $this->as($key))->assertUnauthorized();
    }

    public function test_expired_lease_on_job_already_handed_to_next_agent_needs_no_decision(): void
    {
        $p = $this->project();
        $t = $this->todo($p);
        $h = $this->as($this->claim($p)->json('attempt.key'));
        $this->postJson("/api/dev/todos/{$t->id}/update", ['assigned_agent' => 'developer', 'status' => 'open'], $h)->assertOk();

        Carbon::setTestNow(now()->addMinutes(11));
        $this->artisan('runner:kira-tara')->assertSuccessful();

        $this->assertSame('open', $t->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_release_after_finish_and_release_unfinished(): void
    {
        $p = $this->project(['max_parallel' => 2]);
        $a = $this->todo($p, ['title' => 'Biten']);
        $b = $this->todo($p, ['title' => 'Yarım']);
        $ra = $this->claim($p, self::RUNNER_A);
        $rb = $this->claim($p, self::RUNNER_B);
        $ha = $this->as($ra->json('attempt.key'));
        $hb = $this->as($rb->json('attempt.key'));

        $this->postJson('/api/dev/todos/'.$ra->json('todo.id').'/status', ['status' => 'done'], $ha)->assertOk();
        $this->postJson('/api/dev/attempts/release', [], $ha)->assertOk();
        $this->postJson('/api/dev/attempts/release', ['reason' => 'claude_failed'], $hb)->assertOk();

        $this->assertSame('done', Todo::find($ra->json('todo.id'))->status);
        $this->assertSame('decision', Todo::find($rb->json('todo.id'))->status, 'bitmeden bırakılan iş sahibine sorulur');
        $this->assertSame(2, TodoAttempt::where('status', TodoAttempt::RELEASED)->count());
        $this->postJson('/api/dev/attempts/renew', [], $ha)->assertUnauthorized();
    }

    // ── Karar ────────────────────────────────────────────────────────────────

    public function test_answered_decision_is_claimed_first_and_prefers_last_runner(): void
    {
        $p = $this->project();
        $t = $this->todo($p);
        $h = $this->as($this->claim($p, self::RUNNER_A)->json('attempt.key'));
        $this->postJson("/api/dev/todos/{$t->id}/decision", ['question' => 'A mı B mi?', 'session_id' => 'aaaaaaaa-1111-2222'], $h)->assertOk();
        $this->postJson('/api/dev/attempts/release', ['reason' => 'decision'], $h)->assertOk();
        $this->todo($p, ['title' => 'Açık iş', 'priority' => 'critical']);
        $t->update(['decision_answer' => 'B', 'decision_answered_at' => now()]);

        // Başka runner tercih süresi içinde kararı almaz, açık işi alır
        $b = $this->claim($p, self::RUNNER_B)->assertJsonPath('kind', 'work');
        $this->assertNotSame($t->id, $b->json('todo.id'));
        $this->postJson('/api/dev/todos/'.$b->json('todo.id').'/status', ['status' => 'done'], $this->as($b->json('attempt.key')));
        $this->postJson('/api/dev/attempts/release', [], $this->as($b->json('attempt.key')));

        $a = $this->claim($p, self::RUNNER_A)->assertJsonPath('kind', 'decision');
        $a->assertJsonPath('todo.id', $t->id)
            ->assertJsonPath('todo.decision_answer', 'B')
            ->assertJsonPath('todo.decision_session_id', 'aaaaaaaa-1111-2222');
    }

    public function test_other_runner_takes_decision_after_preference_window(): void
    {
        $p = $this->project();
        $t = $this->todo($p);
        $h = $this->as($this->claim($p, self::RUNNER_A)->json('attempt.key'));
        $this->postJson("/api/dev/todos/{$t->id}/decision", ['question' => 'q', 'session_id' => 'aaaaaaaa-1111-2222'], $h)->assertOk();
        $this->postJson('/api/dev/attempts/release', ['reason' => 'decision'], $h);
        $t->update(['decision_answer' => 'devam', 'decision_answered_at' => now()]);

        $this->claim($p, self::RUNNER_B)->assertJsonPath('reason', 'empty');
        Carbon::setTestNow(now()->addMinutes(11));
        $this->claim($p, self::RUNNER_B)->assertJsonPath('kind', 'decision')->assertJsonPath('todo.id', $t->id);
    }

    // ── Katı mod ─────────────────────────────────────────────────────────────

    public function test_strict_mode_blocks_old_runner_but_keeps_approver_queue(): void
    {
        $p = $this->project(['lease_mode' => 'strict']);
        $t = $this->todo($p);
        $h = $this->as($p->api_key);

        $this->getJson('/api/dev/todos?status=open', $h)->assertOk()
            ->assertJsonPath('todos', [])->assertJsonPath('claim_required', true);
        $this->getJson('/api/dev/todos?decision_ready=1', $h)->assertJsonPath('claim_required', true);
        $this->postJson("/api/dev/todos/{$t->id}/status", ['status' => 'in_progress'], $h)
            ->assertStatus(409)->assertJsonPath('error', 'claim_required');
        $this->getJson('/api/dev/todos?pending_approval=1', $h)->assertOk()->assertJsonMissingPath('claim_required');

        $this->claim($p)->assertJsonPath('todo.id', $t->id);
    }

    // ── Panel ────────────────────────────────────────────────────────────────

    public function test_owner_sets_parallel_and_strict_mode_and_sees_runners(): void
    {
        $owner = $this->owner();
        $p = $this->project([], $owner);
        $this->todo($p);
        $this->claim($p);

        $this->actingAs($owner, 'web')->putJson("/api/admin/projects/{$p->id}", ['max_parallel' => 4, 'lease_mode' => 'strict'])->assertOk();
        $this->assertSame(4, $p->fresh()->max_parallel);
        $this->assertSame('strict', $p->fresh()->lease_mode);
        $this->putJson("/api/admin/projects/{$p->id}", ['max_parallel' => 0])->assertStatus(422);
        $this->putJson("/api/admin/projects/{$p->id}", ['lease_mode' => 'gevsek'])->assertStatus(422);

        $res = $this->getJson("/api/admin/projects/{$p->id}")->assertOk();
        $res->assertJsonPath('leases.enabled', true)
            ->assertJsonPath('leases.runners.0.id', substr(self::RUNNER_A, 0, 8))
            ->assertJsonPath('leases.active.0.runner', substr(self::RUNNER_A, 0, 8));
    }

    public function test_sweep_runs_every_minute_on_one_server(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'runner:kira-tara'));

        $this->assertNotNull($event, 'runner:kira-tara zamanlanmamış');
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->onOneServer, 'onOneServer ZORUNLU (aynı kira iki kez bildirilmesin)');
    }
}
