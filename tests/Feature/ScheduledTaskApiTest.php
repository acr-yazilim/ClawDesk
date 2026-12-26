<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ScheduledTask;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Zamanlı yönetim — panel uçları (/api/admin/schedules*).
 *
 *   • Bayrak kapalıyken uçlar 404.
 *   • Her kullanıcı (yönetici dahil) yalnız KENDİ projesine görev kurar ve yalnız
 *     kendi görevlerini/turlarını görür; başkasının kaydı "bulunamadı".
 *   • Zaman panelde yerel (görevin saat dilimi) girilir, UTC saklanır.
 *   • Geçmiş zaman ve çok sık yineleme reddedilir.
 */
class ScheduledTaskApiTest extends TestCase
{
    use RefreshDatabase;

    // Pazar 18.10.2026 23:00 İstanbul
    private const NOW = '2026-10-18 20:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        config(['zamanli.enabled' => true, 'services.telegram.bot_token' => '123456:'.str_repeat('P', 35)]);
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $role = 'user'): User
    {
        return User::factory()->subscribed()->create(['role' => $role]);
    }

    private function project(?User $owner, string $name = 'Proje'): Project
    {
        return Project::create(['name' => $name.' '.uniqid(), 'created_by' => $owner?->id]);
    }

    private function payload(Project $p, array $over = []): array
    {
        return array_merge([
            'kind' => 'reminder',
            'project_id' => $p->id,
            'title' => 'Studio bitiş ekranı',
            'body' => 'Sonraki videoyu koy.',
            'schedule' => 'recurring',
            'cron' => '0 9 * * 1',
        ], $over);
    }

    public function test_endpoints_are_hidden_when_module_disabled(): void
    {
        config(['zamanli.enabled' => false]);
        $u = $this->user();

        $this->actingAs($u, 'web')->getJson('/api/admin/schedules')->assertNotFound();
        $this->actingAs($u, 'web')->postJson('/api/admin/schedules', $this->payload($this->project($u)))->assertNotFound();
    }

    public function test_guest_is_rejected(): void
    {
        $this->getJson('/api/admin/schedules')->assertUnauthorized();
    }

    public function test_create_recurring_reminder_stores_utc_next_run(): void
    {
        $u = $this->user();
        $p = $this->project($u);

        $res = $this->actingAs($u, 'web')->postJson('/api/admin/schedules', $this->payload($p))->assertCreated();

        $res->assertJsonPath('task.next_run_local', '19.10.2026 09:00')
            ->assertJsonPath('task.schedule', 'recurring')
            ->assertJsonPath('task.timezone', 'Europe/Istanbul')
            ->assertJsonPath('task.read_only', true)
            ->assertJsonPath('task.project.id', $p->id);
        $task = ScheduledTask::sole();
        $this->assertSame($u->id, $task->user_id);
        $this->assertSame('2026-10-19 06:00:00', $task->next_run_at->format('Y-m-d H:i:s'));
    }

    public function test_create_one_off_job_converts_local_time(): void
    {
        $u = $this->user();
        $p = $this->project($u);

        $this->actingAs($u, 'web')->postJson('/api/admin/schedules', $this->payload($p, [
            'kind' => 'job', 'schedule' => 'once', 'cron' => null, 'run_at' => '2026-10-20T10:30', 'priority' => 'high',
        ]))->assertCreated()->assertJsonPath('task.run_at', '2026-10-20T10:30');

        $task = ScheduledTask::sole();
        $this->assertSame('2026-10-20 07:30:00', $task->run_at->format('Y-m-d H:i:s'));
        $this->assertTrue($task->next_run_at->equalTo($task->run_at));
        $this->assertSame('high', $task->priority);
    }

    public function test_invalid_schedules_are_rejected(): void
    {
        $u = $this->user();
        $p = $this->project($u);
        $this->actingAs($u, 'web');

        $this->postJson('/api/admin/schedules', $this->payload($p, ['schedule' => 'once', 'run_at' => '2026-10-18T22:00']))
            ->assertStatus(422)->assertJsonValidationErrors('run_at');
        $this->postJson('/api/admin/schedules', $this->payload($p, ['cron' => '*/10 * * * *']))
            ->assertStatus(422)->assertJsonValidationErrors('cron');
        $this->postJson('/api/admin/schedules', $this->payload($p, ['kind' => 'shell']))
            ->assertStatus(422)->assertJsonValidationErrors('kind');
        $this->postJson('/api/admin/schedules', $this->payload($p, ['timezone' => 'Mars/Olympus']))
            ->assertStatus(422)->assertJsonValidationErrors('timezone');
        $this->postJson('/api/admin/schedules', $this->payload($p, ['schedule' => 'once', 'cron' => null, 'run_at' => '2040-01-01T09:00']))
            ->assertStatus(422)->assertJsonValidationErrors('run_at');

        $this->assertSame(0, ScheduledTask::count());
    }

    public function test_cannot_schedule_on_someone_elses_project_even_as_admin(): void
    {
        $admin = $this->user('admin');
        $customer = $this->user();
        $foreign = $this->project($customer, 'Müşteri');

        $this->actingAs($admin, 'web')->postJson('/api/admin/schedules', $this->payload($foreign))
            ->assertStatus(422)->assertJsonValidationErrors('project_id');
        $this->actingAs($this->user(), 'web')->postJson('/api/admin/schedules', $this->payload($foreign))
            ->assertStatus(422)->assertJsonValidationErrors('project_id');

        $this->assertSame(0, ScheduledTask::count());
    }

    public function test_primary_admin_can_use_legacy_unowned_project(): void
    {
        $admin = $this->user('admin');
        $legacy = $this->project(null, 'Eski');

        $this->actingAs($admin, 'web')->postJson('/api/admin/schedules', $this->payload($legacy))->assertCreated();
    }

    public function test_index_lists_only_own_tasks_and_projects(): void
    {
        $a = $this->user('admin');
        $b = $this->user();
        $pa = $this->project($a, 'A');
        $pb = $this->project($b, 'B');
        $this->actingAs($a, 'web')->postJson('/api/admin/schedules', $this->payload($pa, ['title' => 'A görevi']))->assertCreated();
        $this->actingAs($b, 'web')->postJson('/api/admin/schedules', $this->payload($pb, ['title' => 'B görevi']))->assertCreated();

        $res = $this->actingAs($a, 'web')->getJson('/api/admin/schedules')->assertOk();

        $this->assertSame(['A görevi'], collect($res->json('tasks'))->pluck('title')->all());
        $this->assertSame([$pa->id], collect($res->json('projects'))->pluck('id')->all());
        $res->assertJsonPath('telegram.linked', false)->assertJsonPath('subscription_active', true);
    }

    public function test_foreign_task_and_run_are_not_found(): void
    {
        $a = $this->user();
        $b = $this->user();
        $task = ScheduledTask::create([
            'user_id' => $a->id, 'project_id' => $this->project($a)->id, 'kind' => 'reminder',
            'title' => 'A', 'cron' => '0 9 * * 1', 'next_run_at' => now(),
        ]);
        $run = $task->runs()->create(['scheduled_for' => now(), 'outcome' => ScheduledTaskRun::SENT]);
        $this->actingAs($b, 'web');

        $this->putJson("/api/admin/schedules/{$task->id}", $this->payload($this->project($b)))->assertNotFound();
        $this->deleteJson("/api/admin/schedules/{$task->id}")->assertNotFound();
        $this->postJson("/api/admin/schedules/{$task->id}/run-now")->assertNotFound();
        $this->getJson("/api/admin/schedules/{$task->id}/runs")->assertNotFound();
        $this->getJson("/api/admin/schedule-runs/{$run->id}")->assertNotFound();
        $this->postJson("/api/admin/schedule-runs/{$run->id}/action", ['action' => 'done'])->assertNotFound();

        $this->assertNotNull($task->fresh());
        $this->assertSame(ScheduledTaskRun::SENT, $run->fresh()->outcome);
    }

    public function test_pause_resume_and_run_now(): void
    {
        $u = $this->user();
        $p = $this->project($u);
        $id = $this->actingAs($u, 'web')->postJson('/api/admin/schedules', $this->payload($p))->json('task.id');

        $this->putJson("/api/admin/schedules/{$id}", $this->payload($p, ['active' => false]))->assertOk()
            ->assertJsonPath('task.next_run_at', null);
        $this->postJson("/api/admin/schedules/{$id}/run-now")->assertStatus(422);

        $this->putJson("/api/admin/schedules/{$id}", $this->payload($p, ['active' => true]))->assertOk()
            ->assertJsonPath('task.next_run_local', '19.10.2026 09:00');

        $this->postJson("/api/admin/schedules/{$id}/run-now")->assertOk();
        $this->assertTrue(ScheduledTask::find($id)->next_run_at->equalTo(now()));

        $this->artisan('zamanli:tetikle')->assertSuccessful();
        $this->assertSame(1, ScheduledTaskRun::count());
        $this->assertSame('2026-10-19 06:00:00', ScheduledTask::find($id)->next_run_at->format('Y-m-d H:i:s'), 'düzenli zamanlama sürer');
    }

    public function test_editing_fired_one_off_keeps_past_time_but_new_past_time_is_rejected(): void
    {
        $u = $this->user();
        $p = $this->project($u);
        $id = $this->actingAs($u, 'web')->postJson('/api/admin/schedules', $this->payload($p, [
            'schedule' => 'once', 'cron' => null, 'run_at' => '2026-10-18T23:30',
        ]))->assertCreated()->json('task.id');

        Carbon::setTestNow(now()->addHour());
        $this->artisan('zamanli:tetikle')->assertSuccessful();

        $this->putJson("/api/admin/schedules/{$id}", $this->payload($p, [
            'schedule' => 'once', 'cron' => null, 'run_at' => '2026-10-18T23:30', 'title' => 'Yeni başlık',
        ]))->assertOk()->assertJsonPath('task.next_run_at', null);

        $this->putJson("/api/admin/schedules/{$id}", $this->payload($p, [
            'schedule' => 'once', 'cron' => null, 'run_at' => '2026-10-18T23:45',
        ]))->assertStatus(422)->assertJsonValidationErrors('run_at');
    }

    public function test_runs_list_and_panel_action(): void
    {
        $u = $this->user();
        $p = $this->project($u);
        $id = $this->actingAs($u, 'web')->postJson('/api/admin/schedules', $this->payload($p))->json('task.id');
        $this->postJson("/api/admin/schedules/{$id}/run-now")->assertOk();
        $this->artisan('zamanli:tetikle')->assertSuccessful();

        $runs = $this->getJson("/api/admin/schedules/{$id}/runs")->assertOk()->json('runs');
        $this->assertCount(1, $runs);
        $this->assertSame(ScheduledTaskRun::SENT, $runs[0]['outcome']);
        $this->assertSame('no_channel', $runs[0]['delivery'], 'Telegram bağlı değil');

        $this->getJson("/api/admin/schedule-runs/{$runs[0]['id']}")->assertOk()->assertJsonPath('run.task_id', $id);
        $this->postJson("/api/admin/schedule-runs/{$runs[0]['id']}/action", ['action' => 'nuke'])->assertStatus(422);
        $this->postJson("/api/admin/schedule-runs/{$runs[0]['id']}/action", ['action' => 'done'])->assertOk()
            ->assertJsonPath('applied', true)->assertJsonPath('run.outcome', ScheduledTaskRun::DONE);
        $this->postJson("/api/admin/schedule-runs/{$runs[0]['id']}/action", ['action' => 'done'])->assertStatus(422);

        $this->getJson('/api/admin/schedules')->assertOk()->assertJsonPath('tasks.0.last_run.outcome', ScheduledTaskRun::DONE);
    }

    public function test_job_run_carries_todo_completion_stamp_for_delay_line(): void
    {
        $u = $this->user();
        $p = $this->project($u);
        $task = ScheduledTask::create(['user_id' => $u->id, 'project_id' => $p->id, 'kind' => ScheduledTask::KIND_JOB,
            'title' => 'Haftalık analiz', 'body' => 'Rapor yaz.', 'cron' => '20 9 * * 1', 'timezone' => 'Europe/Istanbul',
            'next_run_at' => Carbon::parse('2026-10-19 06:20:00', 'UTC')]);
        $todo = $p->todos()->create(['title' => '⏰ Haftalık analiz', 'status' => 'open', 'priority' => 'low', 'approved' => true]);
        $run = ScheduledTaskRun::create(['scheduled_task_id' => $task->id, 'scheduled_for' => Carbon::parse('2026-10-12 06:20:00', 'UTC'),
            'outcome' => ScheduledTaskRun::QUEUED, 'todo_id' => $todo->id]);

        $this->actingAs($u, 'web')->getJson('/api/admin/schedules')->assertOk()
            ->assertJsonPath('tasks.0.last_run.todo', ['id' => $todo->id, 'status' => 'open', 'completed_at' => null])
            ->assertJsonPath('tasks.0.last_run.scheduled_for', '2026-10-12T06:20:00+00:00')
            ->assertJsonPath('tasks.0.timezone', 'Europe/Istanbul');

        $todo->status = 'done';
        $todo->save();   // bitiş damgası = NOW (18.10.2026 20:00 UTC)

        $this->getJson('/api/admin/schedules')->assertOk()
            ->assertJsonPath('tasks.0.last_run.todo.completed_at', '2026-10-18T20:00:00+00:00');
        $this->getJson("/api/admin/schedules/{$task->id}/runs")->assertOk()
            ->assertJsonPath('runs.0.id', $run->id)
            ->assertJsonPath('runs.0.todo.completed_at', '2026-10-18T20:00:00+00:00');
    }

    public function test_task_limit_per_user(): void
    {
        config(['zamanli.max_tasks_per_user' => 1]);
        $u = $this->user();
        $p = $this->project($u);
        $this->actingAs($u, 'web')->postJson('/api/admin/schedules', $this->payload($p))->assertCreated();

        $this->postJson('/api/admin/schedules', $this->payload($p))->assertStatus(422);
        $this->assertSame(1, ScheduledTask::count());
    }

    public function test_delete_removes_task_and_runs(): void
    {
        $u = $this->user();
        $p = $this->project($u);
        $id = $this->actingAs($u, 'web')->postJson('/api/admin/schedules', $this->payload($p))->json('task.id');
        ScheduledTask::find($id)->runs()->create(['scheduled_for' => now(), 'outcome' => ScheduledTaskRun::SENT]);

        $this->deleteJson("/api/admin/schedules/{$id}")->assertOk();

        $this->assertSame(0, ScheduledTask::count());
        $this->assertSame(0, ScheduledTaskRun::count());
    }
}
