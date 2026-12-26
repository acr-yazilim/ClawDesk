<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ScheduledTask;
use App\Models\ScheduledTaskRun;
use App\Models\Todo;
use App\Models\User;
use App\Services\ScheduledTasks\ScheduleCalculator;
use App\Services\ScheduledTasks\ScheduledTaskEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Zamanlı yönetim — tetikleme sözleşmesi (docs/ZAMANLI-YONETIM.md 3.3–3.5).
 *
 *   • Zamanlama görevin saat diliminde yorumlanır, UTC saklanır.
 *   • Kaçan tetikler birikmez; aynı tur iki kez oluşmaz.
 *   • Hatırlatma yalnız teslim bekleyen tur üretir (todo AÇMAZ).
 *   • Runner işi onaylı, güvenilir (portal_id NULL) bir todo açar; runner'ın
 *     iş çekme ucunda görünür. Önceki tur sürüyorsa atlanır, alınmadıysa süresi
 *     geçer ve yeni tur kaçan dönemi de kapsar.
 *   • Abonelik / sahiplik her tetikte yeniden denetlenir.
 */
class ScheduledTaskEngineTest extends TestCase
{
    use RefreshDatabase;

    // Pazar 18.10.2026 23:00 İstanbul = 20:00 UTC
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

    private function engine(): ScheduledTaskEngine
    {
        return app(ScheduledTaskEngine::class);
    }

    private function owner(): User
    {
        return User::factory()->subscribed()->create();
    }

    private function project(User $owner, array $attrs = []): Project
    {
        return Project::create(array_merge(['name' => 'Zamanlı '.uniqid(), 'created_by' => $owner->id], $attrs));
    }

    private function task(User $owner, Project $project, array $attrs = []): ScheduledTask
    {
        return ScheduledTask::create(array_merge([
            'user_id' => $owner->id,
            'project_id' => $project->id,
            'kind' => ScheduledTask::KIND_REMINDER,
            'title' => 'Studio bitiş ekranı',
            'body' => 'Bitiş ekranına sonraki videoyu koy.',
            'cron' => '0 9 * * 1',
            'timezone' => 'Europe/Istanbul',
            'next_run_at' => now()->subMinute(),
        ], $attrs));
    }

    // ── Hesap ────────────────────────────────────────────────────────────────

    public function test_cron_is_read_in_task_timezone_and_returned_utc(): void
    {
        $owner = $this->owner();
        $task = $this->task($owner, $this->project($owner));

        $next = app(ScheduleCalculator::class)->nextAfter($task, now());

        // Pazartesi 19.10 09:00 İstanbul = 06:00 UTC
        $this->assertSame('2026-10-19 06:00:00', $next->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $next->getTimezone()->getName());
    }

    public function test_cron_validation_rejects_bad_and_too_frequent_expressions(): void
    {
        $calc = app(ScheduleCalculator::class);

        $this->assertNull($calc->cronError('0 9 * * 1', 'Europe/Istanbul'));
        $this->assertNull($calc->cronError('30 8 * * *', 'Europe/Istanbul'));
        $this->assertNotNull($calc->cronError('*/5 * * * *', 'Europe/Istanbul'));
        $this->assertNotNull($calc->cronError('0 9 * * 1 2026', 'Europe/Istanbul')); // 6 alan
        $this->assertNotNull($calc->cronError('bozuk ifade', 'Europe/Istanbul'));
    }

    public function test_tomorrow_same_time_uses_local_calendar(): void
    {
        $owner = $this->owner();
        $task = $this->task($owner, $this->project($owner));
        // Referans: 09:00 İstanbul; şimdi Pazar 23:00 İstanbul → Pazartesi 09:00 İstanbul
        $ref = Carbon::parse('2026-10-18 06:00:00', 'UTC');

        $at = app(ScheduleCalculator::class)->tomorrowSameTime($task, $ref, now());

        $this->assertSame('2026-10-19 06:00:00', $at->format('Y-m-d H:i:s'));
    }

    // ── Hatırlatma ───────────────────────────────────────────────────────────

    public function test_due_reminder_creates_pending_run_and_advances_schedule(): void
    {
        $owner = $this->owner();
        $task = $this->task($owner, $this->project($owner));

        $this->assertSame(1, $this->engine()->fireDue(now()));

        $run = $task->runs()->sole();
        $this->assertSame(ScheduledTaskRun::SENT, $run->outcome);
        $this->assertSame(ScheduledTaskRun::DELIVERY_PENDING, $run->delivery);
        $this->assertTrue($run->next_remind_at->equalTo(now()));
        $this->assertSame('2026-10-19 06:00:00', $task->fresh()->next_run_at->format('Y-m-d H:i:s'));
        $this->assertSame(0, Todo::count(), 'hatırlatma todo açmaz');
    }

    public function test_not_due_and_inactive_tasks_do_not_fire(): void
    {
        $owner = $this->owner();
        $p = $this->project($owner);
        $this->task($owner, $p, ['next_run_at' => now()->addMinute()]);
        $this->task($owner, $p, ['active' => false]);

        $this->assertSame(0, $this->engine()->fireDue(now()));
        $this->assertSame(0, ScheduledTaskRun::count());
    }

    public function test_missed_ticks_collapse_into_a_single_run(): void
    {
        $owner = $this->owner();
        $task = $this->task($owner, $this->project($owner), ['next_run_at' => now()->subWeeks(3)]);

        $this->engine()->fireDue(now());
        $this->engine()->fireDue(now());

        $this->assertSame(1, $task->runs()->count());
        $this->assertTrue($task->fresh()->next_run_at->isFuture());
    }

    public function test_one_off_task_fires_once_then_stops(): void
    {
        $owner = $this->owner();
        $task = $this->task($owner, $this->project($owner), [
            'cron' => null,
            'run_at' => now()->subMinute(),
        ]);

        $this->engine()->fireDue(now());
        $this->engine()->fireDue(now()->addDay());

        $this->assertSame(1, $task->runs()->count());
        $this->assertNull($task->fresh()->next_run_at);
    }

    public function test_free_owner_gets_skipped_run_and_no_todo(): void
    {
        config(['claw.self_hosted' => false]);
        $owner = User::factory()->create(['subscription_plan' => 'free']);
        $task = $this->task($owner, $this->project($owner), ['kind' => ScheduledTask::KIND_JOB]);

        $this->engine()->fireDue(now());

        $this->assertSame(ScheduledTaskRun::SKIPPED_SUBSCRIPTION, $task->runs()->sole()->outcome);
        $this->assertSame(0, Todo::count());
    }

    public function test_task_stops_when_project_is_no_longer_owned(): void
    {
        $owner = $this->owner();
        $p = $this->project($owner);
        $task = $this->task($owner, $p, ['kind' => ScheduledTask::KIND_JOB]);
        $p->update(['created_by' => $this->owner()->id]);

        $this->engine()->fireDue(now());

        $this->assertSame(0, ScheduledTaskRun::count());
        $this->assertSame(0, Todo::count(), 'başkasının projesine iş açılmaz');
        $this->assertFalse($task->fresh()->active);
    }

    // ── Runner işi ───────────────────────────────────────────────────────────

    public function test_job_opens_trusted_approved_todo_visible_to_runner(): void
    {
        $owner = $this->owner();
        // İnsan onayı modu açık proje: zamanlı iş yine de alınabilir olmalı
        $p = $this->project($owner, ['requires_approval' => true, 'human_approval' => true]);
        $task = $this->task($owner, $p, [
            'kind' => ScheduledTask::KIND_JOB,
            'title' => 'Haftalık yorum özeti',
            'body' => 'Yorumları {donem_basi} ile {donem_sonu} arasında oku.',
            'priority' => 'high',
        ]);

        $this->engine()->fireDue(now());

        $run = $task->runs()->sole();
        $this->assertSame(ScheduledTaskRun::QUEUED, $run->outcome);
        $todo = $run->todo;
        $this->assertNotNull($todo);
        $this->assertSame('open', $todo->status);
        $this->assertTrue($todo->approved);
        $this->assertNull($todo->portal_id);
        $this->assertSame('high', $todo->priority);
        $this->assertSame($owner->id, (int) $todo->created_by);
        $this->assertStringContainsString('ZAMANLI GÖREVİDİR', $todo->admin_note);
        $this->assertStringContainsString('YALNIZ RAPORDUR', $todo->admin_note);
        // İlk turun dönemi: cron'un bir önceki tetiği (Pzt 12.10 09:00) → planlanan an
        $this->assertStringContainsString('Yorumları 2026-10-12T09:00:00+03:00 ile 2026-10-18T22:59:00+03:00 arasında oku.', $todo->description);

        $res = $this->getJson('/api/dev/todos?status=open', ['X-API-Key' => $p->api_key])->assertOk();
        $this->assertSame([$todo->id], collect($res->json('todos'))->pluck('id')->all());
    }

    public function test_finished_previous_run_starts_next_period(): void
    {
        $owner = $this->owner();
        $task = $this->task($owner, $this->project($owner), ['kind' => ScheduledTask::KIND_JOB]);
        $this->engine()->fireDue(now());
        $first = $task->runs()->sole();
        $first->todo->update(['status' => 'done']);
        $this->assertSame(ScheduledTaskRun::FINISHED, $first->fresh()->outcome);

        $task->update(['next_run_at' => now()->addHour()]);
        $this->engine()->fireDue(now()->addHour());

        $second = $task->runs()->latest('id')->first();
        $this->assertTrue($second->period_start->equalTo($first->scheduled_for));
        $this->assertSame(2, Todo::count());
    }

    public function test_busy_previous_run_skips_new_run(): void
    {
        $owner = $this->owner();
        $task = $this->task($owner, $this->project($owner), ['kind' => ScheduledTask::KIND_JOB]);
        $this->engine()->fireDue(now());
        $first = $task->runs()->sole();
        $first->todo->update(['status' => 'in_progress']);

        $task->update(['next_run_at' => now()->addHour()]);
        $this->engine()->fireDue(now()->addHour());

        $second = $task->runs()->latest('id')->first();
        $this->assertSame(ScheduledTaskRun::SKIPPED_OVERLAP, $second->outcome);
        $this->assertNull($second->result_notified_at, 'atlama sahibine bildirilecek');
        $this->assertSame(1, Todo::count(), 'üst üste iş açılmaz');
        $this->assertSame(ScheduledTaskRun::QUEUED, $first->fresh()->outcome);
    }

    public function test_unpicked_previous_run_expires_and_new_run_covers_its_period(): void
    {
        $owner = $this->owner();
        $task = $this->task($owner, $this->project($owner), ['kind' => ScheduledTask::KIND_JOB]);
        $this->engine()->fireDue(now());
        $first = $task->runs()->sole();

        $task->update(['next_run_at' => now()->addWeek()]);
        $this->engine()->fireDue(now()->addWeek());

        $first->refresh();
        $this->assertSame(ScheduledTaskRun::EXPIRED, $first->outcome);
        $this->assertNotNull($first->result_notified_at, 'süresi geçen tur sonuç mesajı almaz');
        $this->assertSame('closed', $first->todo->status);
        $this->assertSame(1, $first->todo->comments()->count());

        $second = $task->runs()->latest('id')->first();
        $this->assertSame(ScheduledTaskRun::QUEUED, $second->outcome);
        $this->assertTrue($second->period_start->equalTo($first->period_start));
    }

    // ── Sonuç dikişi (provider) ──────────────────────────────────────────────

    public function test_todo_finish_updates_run_once(): void
    {
        $owner = $this->owner();
        $task = $this->task($owner, $this->project($owner), ['kind' => ScheduledTask::KIND_JOB]);
        $this->engine()->fireDue(now());
        $run = $task->runs()->sole();

        $run->todo->update(['status' => 'done']);
        $run->todo->update(['status' => 'closed']);

        $this->assertSame(ScheduledTaskRun::FINISHED, $run->fresh()->outcome, 'done → closed ikinci sonuç üretmez');
    }

    public function test_todo_closed_without_finish_marks_run_closed(): void
    {
        $owner = $this->owner();
        $task = $this->task($owner, $this->project($owner), ['kind' => ScheduledTask::KIND_JOB]);
        $this->engine()->fireDue(now());
        $run = $task->runs()->sole();

        $run->todo->update(['status' => 'closed']);

        $this->assertSame(ScheduledTaskRun::CLOSED, $run->fresh()->outcome);
    }

    public function test_plain_todos_are_not_touched_by_the_seam(): void
    {
        $owner = $this->owner();
        $p = $this->project($owner);
        $todo = $p->todos()->create(['title' => 'Normal iş', 'status' => 'open', 'priority' => 'low']);

        $todo->update(['status' => 'done']);

        $this->assertSame(0, ScheduledTaskRun::count());
        $this->assertSame('done', $todo->fresh()->status);
    }
}
