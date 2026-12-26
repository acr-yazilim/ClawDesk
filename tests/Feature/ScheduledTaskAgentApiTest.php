<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ScheduledTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Zamanlı yönetim — ajan API'sinden hatırlatma ekleme (POST /api/dev/schedules).
 *
 *   • Yalnız TEK SEFERLİK HATIRLATMA kurulur: runner işi ve yinelenen görev bu
 *     yoldan kurulamaz (gönderilse de yok sayılır).
 *   • Hatırlatma projenin SAHİBİNE yazılır; aynı başlık + zaman ikinci kez kayıt açmaz.
 *   • Abonelik kapısı ve bayrak geçerli; anahtar yalnız kendi projesine yazar.
 */
class ScheduledTaskAgentApiTest extends TestCase
{
    use RefreshDatabase;

    // Pazar 18.10.2026 23:00 İstanbul
    private const NOW = '2026-10-18 20:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['zamanli.enabled' => true]);
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function project(?User $owner = null): Project
    {
        $owner ??= User::factory()->subscribed()->create();

        return Project::create(['name' => 'Rotasınav '.uniqid(), 'created_by' => $owner->id]);
    }

    private function agentPost(Project $p, array $body)
    {
        return $this->postJson('/api/dev/schedules', $body, ['X-API-Key' => $p->api_key]);
    }

    public function test_agent_creates_one_off_reminder_for_project_owner(): void
    {
        $p = $this->project();

        $res = $this->agentPost($p, [
            'title' => 'Studio: 3r9iZh3N38I bitiş ekranı',
            'body' => 'Bitiş ekranına sonraki videoyu koy.',
            'run_at' => '2026-10-21T10:00:00+03:00',
        ])->assertCreated()->assertJsonPath('created', true);

        $task = ScheduledTask::sole();
        $this->assertSame($p->created_by, $task->user_id);
        $this->assertSame(ScheduledTask::KIND_REMINDER, $task->kind);
        $this->assertNull($task->cron);
        $this->assertSame('2026-10-21 07:00:00', $task->run_at->format('Y-m-d H:i:s'));
        $this->assertTrue($task->next_run_at->equalTo($task->run_at));
        $res->assertJsonPath('task.id', $task->id);
    }

    public function test_local_time_without_offset_uses_default_timezone(): void
    {
        $p = $this->project();

        $this->agentPost($p, ['title' => 'T', 'run_at' => '2026-10-21 10:00'])->assertCreated();

        $this->assertSame('2026-10-21 07:00:00', ScheduledTask::sole()->run_at->format('Y-m-d H:i:s'));
    }

    public function test_job_kind_and_cron_from_agent_are_ignored(): void
    {
        $p = $this->project();

        $this->agentPost($p, [
            'title' => 'Kendime iş döngüsü',
            'run_at' => '2026-10-21T10:00:00+03:00',
            'kind' => 'job',
            'cron' => '0 * * * *',
            'read_only' => false,
        ])->assertCreated();

        $task = ScheduledTask::sole();
        $this->assertSame(ScheduledTask::KIND_REMINDER, $task->kind, 'ajan runner işi kuramaz');
        $this->assertNull($task->cron, 'ajan yinelenen görev kuramaz');
    }

    public function test_same_title_and_time_is_idempotent(): void
    {
        $p = $this->project();
        $body = ['title' => 'Studio: kart', 'run_at' => '2026-10-21T10:00:00+03:00'];

        $this->agentPost($p, $body)->assertCreated();
        $this->agentPost($p, $body)->assertOk()->assertJsonPath('created', false);
        $this->agentPost($p, ['title' => 'Studio: kart', 'run_at' => '2026-10-22T10:00:00+03:00'])->assertCreated();

        $this->assertSame(2, ScheduledTask::count());
    }

    public function test_past_and_far_future_times_are_rejected(): void
    {
        $p = $this->project();

        $this->agentPost($p, ['title' => 'T', 'run_at' => '2026-10-18T22:00:00+03:00'])->assertStatus(422);
        $this->agentPost($p, ['title' => 'T', 'run_at' => '2040-01-01T10:00:00+03:00'])->assertStatus(422);
        $this->agentPost($p, ['title' => 'T', 'run_at' => 'yarın'])->assertStatus(422);
        $this->agentPost($p, ['run_at' => '2026-10-21T10:00:00+03:00'])->assertStatus(422);

        $this->assertSame(0, ScheduledTask::count());
    }

    public function test_owner_task_limit_applies(): void
    {
        config(['zamanli.max_tasks_per_user' => 1]);
        $p = $this->project();

        $this->agentPost($p, ['title' => 'A', 'run_at' => '2026-10-21T10:00:00+03:00'])->assertCreated();
        $this->agentPost($p, ['title' => 'B', 'run_at' => '2026-10-21T10:00:00+03:00'])->assertStatus(422);
    }

    public function test_requires_valid_key_subscription_and_enabled_module(): void
    {
        config(['claw.self_hosted' => false]);
        $body = ['title' => 'T', 'run_at' => '2026-10-21T10:00:00+03:00'];

        $this->postJson('/api/dev/schedules', $body)->assertUnauthorized();
        $this->postJson('/api/dev/schedules', $body, ['X-API-Key' => 'dpk_yanlis'])->assertUnauthorized();

        $free = $this->project(User::factory()->create(['subscription_plan' => 'free']));
        $this->agentPost($free, $body)->assertForbidden()->assertJsonPath('error', 'subscription_required');

        config(['zamanli.enabled' => false]);
        $this->agentPost($this->project(), $body)->assertNotFound();

        $this->assertSame(0, ScheduledTask::count());
    }

    public function test_legacy_unowned_project_goes_to_primary_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $legacy = Project::create(['name' => 'Eski', 'created_by' => null]);

        $this->agentPost($legacy, ['title' => 'T', 'run_at' => '2026-10-21T10:00:00+03:00'])->assertCreated();

        $this->assertSame($admin->id, ScheduledTask::sole()->user_id);
    }

    public function test_agent_reminder_fires_and_reaches_owner(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        config(['services.telegram.bot_token' => '123456:'.str_repeat('P', 35)]);
        $owner = User::factory()->subscribed()->create();
        $owner->notificationSettings()->create(['runner_watch_enabled' => true, 'runner_silent_minutes' => 15])->bindChat('555');
        $p = $this->project($owner);
        $this->agentPost($p, ['title' => 'Studio: bitiş ekranı', 'run_at' => '2026-10-19T09:00:00+03:00'])->assertCreated();

        Carbon::setTestNow(Carbon::parse('2026-10-19 06:00:00', 'UTC'));
        $this->artisan('zamanli:tetikle')->assertSuccessful();

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendMessage')
            && $r['chat_id'] === '555' && str_contains($r['text'], 'Studio: bitiş ekranı'));
    }
}
