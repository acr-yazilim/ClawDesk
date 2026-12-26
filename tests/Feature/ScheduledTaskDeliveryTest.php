<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ScheduledTask;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use App\Services\ScheduledTasks\ScheduledRunActions;
use App\Services\ScheduledTasks\ScheduledTaskDelivery;
use App\Services\ScheduledTasks\ScheduledTaskEngine;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Zamanlı yönetim — Telegram teslimi ve geri dönüş (docs/ZAMANLI-YONETIM.md 3.4–3.6).
 *
 *   • Mesaj yalnız turun SAHİBİNİN kanalına gider: platform botu, kendi botu ya da
 *     (bağlı sohbeti olmayan yönetici için) yönetici yedeği. Başkasına akmaz.
 *   • Platform botunda düğmeler tek dokunuş (imzalı callback); kendi botta "Panelde aç".
 *   • "Yaptım" denmeyen hatırlatma ertesi gün aynı saatte tekrar gelir, en çok 3 kez.
 *   • Gönderim olmazsa sonraki dakikalarda yeniden denenir; kanal yoksa `no_channel`.
 *   • Runner işinin sonucu tur başına BİR kez; alınmayan iş için "bekliyor" uyarısı.
 */
class ScheduledTaskDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_TOKEN = '123456:PLATFORMTOKENabcdefghijklmnopqrstuvw';

    private const OWN_TOKEN = '654321:OWNBOTTOKENabcdefghijklmnopqrstuvwxy';

    // Pazartesi 19.10.2026 09:00 İstanbul = 06:00 UTC
    private const NOW = '2026-10-19 06:00:00';

    private bool $telegramUp = true;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // Http::fake sırası: ilk kayıtlı sahte kazanır → başarısızlık bayrakla seçilir
        Http::fake(fn () => $this->telegramUp
            ? Http::response(['ok' => true, 'result' => ['message_id' => 1]])
            : Http::response(['ok' => false], 500));
        config([
            'zamanli.enabled' => true,
            'services.telegram.bot_token' => self::PLATFORM_TOKEN,
            'services.telegram.admin_chat_id' => '999',
            'app.url' => 'https://claw.test',
        ]);
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Yardımcılar ──────────────────────────────────────────────────────────

    private function user(?string $chatId = '555', string $role = 'user', bool $ownBot = false): User
    {
        $u = User::factory()->subscribed()->create(['role' => $role]);
        $s = $u->notificationSettings()->create(['runner_watch_enabled' => true, 'runner_silent_minutes' => 15]);
        if ($ownBot) {
            $s->forceFill(['telegram_bot_token' => self::OWN_TOKEN, 'telegram_bot_username' => 'kendi_bot'])->save();
        }
        if ($chatId !== null) {
            $s->bindChat($chatId);
        }

        return $u->fresh();
    }

    private function task(User $owner, array $attrs = []): ScheduledTask
    {
        $p = Project::create(['name' => 'Rotasınav '.uniqid(), 'created_by' => $owner->id]);

        return ScheduledTask::create(array_merge([
            'user_id' => $owner->id,
            'project_id' => $p->id,
            'kind' => ScheduledTask::KIND_REMINDER,
            'title' => 'Studio bitiş ekranı',
            'body' => 'Bitiş ekranına sonraki videoyu koy.',
            'cron' => '0 9 * * 1',
            'timezone' => 'Europe/Istanbul',
            'next_run_at' => now(),
        ], $attrs));
    }

    private function tick(?Carbon $at = null): void
    {
        $at ??= now();
        app(ScheduledTaskEngine::class)->fireDue($at);
        app(ScheduledTaskDelivery::class)->deliverDue($at);
    }

    /** @return \Illuminate\Support\Collection<int, Request> */
    private function sentMessages()
    {
        return collect(Http::recorded())
            ->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage'))
            ->values();
    }

    // ── Hatırlatma ───────────────────────────────────────────────────────────

    public function test_reminder_goes_to_owner_platform_chat_with_signed_buttons(): void
    {
        $owner = $this->user('555');
        $other = $this->user('777');
        $task = $this->task($owner);

        $this->tick();

        $msgs = $this->sentMessages();
        $this->assertCount(1, $msgs);
        $req = $msgs[0];
        $this->assertStringContainsString('bot'.self::PLATFORM_TOKEN.'/', $req->url());
        $this->assertSame('555', $req['chat_id']);
        $this->assertStringContainsString('Studio bitiş ekranı', $req['text']);

        $buttons = $req['reply_markup']['inline_keyboard'][0];
        $this->assertCount(3, $buttons);
        $run = $task->runs()->sole();
        $this->assertSame(app(ScheduledRunActions::class)->callbackData($run->id, 'done'), $buttons[0]['callback_data']);

        $this->assertSame(1, $run->sent_count);
        $this->assertSame(ScheduledTaskRun::DELIVERY_SENT, $run->delivery);
        // Ertesi gün aynı saat (Salı 09:00 İstanbul)
        $this->assertSame('2026-10-20 06:00:00', $run->next_remind_at->format('Y-m-d H:i:s'));
        $this->assertFalse($msgs->contains(fn ($r) => in_array($r['chat_id'], ['777', '999'], true)), 'başkasına gitmez');
    }

    public function test_own_bot_user_gets_panel_link_instead_of_callbacks(): void
    {
        $owner = $this->user('555', ownBot: true);
        $task = $this->task($owner);

        $this->tick();

        $req = $this->sentMessages()->sole();
        $this->assertStringContainsString('bot'.self::OWN_TOKEN.'/', $req->url());
        $button = $req['reply_markup']['inline_keyboard'][0][0];
        $this->assertArrayNotHasKey('callback_data', $button);
        $this->assertSame('https://claw.test/admin/schedules?run='.$task->runs()->sole()->id, $button['url']);
    }

    public function test_admin_without_link_uses_admin_fallback_chat_with_link_only(): void
    {
        // Yönetici yedek sohbeti bildirimi alır ama düğmeyle yazamaz: yalnız panel bağlantısı (04.11.2026)
        $admin = $this->user(null, 'admin');
        $this->task($admin);

        $this->tick();

        $req = $this->sentMessages()->sole();
        $this->assertSame('999', $req['chat_id']);
        $this->assertArrayNotHasKey('callback_data', $req['reply_markup']['inline_keyboard'][0][0]);
        $this->assertArrayHasKey('url', $req['reply_markup']['inline_keyboard'][0][0]);
    }

    public function test_user_without_channel_is_marked_no_channel(): void
    {
        $owner = $this->user(null);
        $task = $this->task($owner);

        $this->tick();

        $this->assertCount(0, $this->sentMessages());
        $run = $task->runs()->sole();
        $this->assertSame(ScheduledTaskRun::DELIVERY_NO_CHANNEL, $run->delivery);
        $this->assertNull($run->next_remind_at);
    }

    public function test_failed_send_is_retried_then_given_up(): void
    {
        $this->telegramUp = false;
        $owner = $this->user('555');
        $task = $this->task($owner);

        $this->tick();
        $run = $task->runs()->sole();
        $this->assertSame(1, $run->delivery_attempts);
        $this->assertSame(ScheduledTaskRun::DELIVERY_PENDING, $run->delivery);
        $this->assertNotNull($run->next_remind_at, 'sonraki dakika yeniden denenir');

        $this->tick(now()->addMinute());
        $this->tick(now()->addMinutes(2));

        $run->refresh();
        $this->assertSame(3, $run->delivery_attempts);
        $this->assertSame(ScheduledTaskRun::DELIVERY_FAILED, $run->delivery);
        $this->assertNull($run->next_remind_at);
    }

    public function test_unacknowledged_reminder_repeats_daily_at_most_three_times(): void
    {
        $owner = $this->user('555');
        $task = $this->task($owner);

        $this->tick();
        $this->tick(now()->addDay());
        $this->tick(now()->addDays(2));
        $this->tick(now()->addDays(3));

        $run = $task->runs()->sole();
        $this->assertSame(3, $run->sent_count);
        $this->assertNull($run->next_remind_at);
        $this->assertCount(3, $this->sentMessages());
        $this->assertStringContainsString('3. hatırlatma', $this->sentMessages()[2]['text']);
    }

    public function test_daily_reminder_does_not_double_send_with_next_occurrence(): void
    {
        $owner = $this->user('555');
        $task = $this->task($owner, ['cron' => '0 9 * * *']);

        $this->tick();
        $first = $task->runs()->sole();
        $this->assertNull($first->next_remind_at, 'yarın zaten yeni tur var: tekrar kurulmaz');

        app(ScheduledRunActions::class)->apply($first, 'tomorrow', now());
        $this->tick(now()->addDay());

        $this->assertCount(2, $this->sentMessages(), 'yarın tek mesaj: yeni tur');
        $this->assertNull($first->fresh()->next_remind_at, 'yeni tur eskisinin ertelemesini devraldı');
        $this->assertSame(2, $task->runs()->count());
    }

    public function test_done_stops_repeats_and_snooze_reschedules(): void
    {
        $owner = $this->user('555');
        $task = $this->task($owner);
        $this->tick();
        $run = $task->runs()->sole();
        $actions = app(ScheduledRunActions::class);

        [$ok] = $actions->apply($run, 'hour', now());
        $this->assertTrue($ok);
        $this->assertSame('2026-10-19 07:00:00', $run->fresh()->next_remind_at->format('Y-m-d H:i:s'));

        [$ok] = $actions->apply($run->fresh(), 'tomorrow', now());
        $this->assertTrue($ok);
        $this->assertSame('2026-10-20 06:00:00', $run->fresh()->next_remind_at->format('Y-m-d H:i:s'));

        [$ok] = $actions->apply($run->fresh(), 'done', now());
        $this->assertTrue($ok);
        $this->tick(now()->addDay());

        $run->refresh();
        $this->assertSame(ScheduledTaskRun::DONE, $run->outcome);
        $this->assertNotNull($run->acked_at);
        $this->assertCount(1, $this->sentMessages(), '"Yaptım"dan sonra tekrar yok');

        [$ok, $text] = $actions->apply($run, 'hour', now());
        $this->assertFalse($ok);
        $this->assertStringContainsString('zaten', $text);
    }

    public function test_snooze_is_not_limited_by_auto_repeat_cap(): void
    {
        config(['zamanli.max_reminders' => 1]);
        $owner = $this->user('555');
        $task = $this->task($owner);
        $this->tick();
        $run = $task->runs()->sole();
        $this->assertNull($run->next_remind_at, 'sınır 1: kendiliğinden tekrar yok');

        app(ScheduledRunActions::class)->apply($run, 'hour', now());
        $this->tick(now()->addHour());

        $this->assertCount(2, $this->sentMessages(), 'kullanıcının istediği erteleme gönderilir');
    }

    public function test_paused_task_drops_pending_reminder(): void
    {
        $owner = $this->user('555');
        $task = $this->task($owner);
        $this->tick();
        $task->update(['active' => false]);

        $this->tick(now()->addDay());

        $this->assertCount(1, $this->sentMessages());
        $this->assertNull($task->runs()->sole()->next_remind_at);
    }

    // ── Telegram düğmesi (webhook) ───────────────────────────────────────────

    private function pressButton(string $chatId, string $data, ?string $from = null, string $type = 'private'): \Illuminate\Testing\TestResponse
    {
        config(['services.telegram.webhook_secret' => 'gizli']);

        return $this->postJson('/api/telegram/webhook', [
            'update_id' => random_int(1, PHP_INT_MAX),
            'callback_query' => [
                'id' => 'cb1',
                'data' => $data,
                'from' => ['id' => (int) ($from ?? $chatId), 'first_name' => 'Basan'],
                'message' => ['message_id' => 42, 'chat' => ['id' => (int) $chatId, 'type' => $type], 'text' => 'x'],
            ],
        ], ['X-Telegram-Bot-Api-Secret-Token' => 'gizli']);
    }

    public function test_webhook_button_marks_done_and_removes_keyboard(): void
    {
        $owner = $this->user('555');
        $task = $this->task($owner);
        $this->tick();
        $run = $task->runs()->sole();

        $this->pressButton('555', app(ScheduledRunActions::class)->callbackData($run->id, 'done'))->assertOk();

        $this->assertSame(ScheduledTaskRun::DONE, $run->fresh()->outcome);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/answerCallbackQuery')
            && $r['callback_query_id'] === 'cb1' && str_contains($r['text'], 'Yapıldı'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/editMessageReplyMarkup')
            && $r['message_id'] === 42);
        $this->assertCount(1, $this->sentMessages(), 'düğme sohbete yeni mesaj düşürmez');
    }

    public function test_webhook_rejects_foreign_chat_and_forged_signature(): void
    {
        $owner = $this->user('555');
        $this->user('777');
        $task = $this->task($owner);
        $this->tick();
        $run = $task->runs()->sole();
        $good = app(ScheduledRunActions::class)->callbackData($run->id, 'done');

        $this->pressButton('777', $good)->assertOk(); // başkasının sohbeti
        $this->pressButton('555', substr($good, 0, -1).(str_ends_with($good, '0') ? '1' : '0'))->assertOk(); // bozuk imza
        $this->pressButton('555', "zg:{$run->id}:d:".str_repeat('a', 16))->assertOk(); // uydurma imza

        $this->assertSame(ScheduledTaskRun::SENT, $run->fresh()->outcome);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/editMessageReplyMarkup'));
    }

    public function test_webhook_rejects_group_and_other_person_in_owner_chat(): void
    {
        $owner = $this->user('555');
        $task = $this->task($owner);
        $this->tick();
        $run = $task->runs()->sole();
        $good = app(ScheduledRunActions::class)->callbackData($run->id, 'done');

        $this->pressButton('555', $good, from: '666')->assertOk();        // uydurma: sohbet doğru, kişi başka
        $this->pressButton('555', $good, type: 'group')->assertOk();
        $this->pressButton('-100555', $good, from: '555', type: 'supergroup')->assertOk();

        $this->assertSame(ScheduledTaskRun::SENT, $run->fresh()->outcome);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/editMessageReplyMarkup'));
    }

    public function test_telegram_snooze_applies_once_until_next_send(): void
    {
        // B16 (04.11.2026): aynı erteleme düğmesine yeniden basmak saati yeniden kaydırmaz; panel serbest
        $owner = $this->user('555');
        $task = $this->task($owner);
        $this->tick();
        $run = $task->runs()->sole();
        $actions = app(ScheduledRunActions::class);
        $hour = $actions->callbackData($run->id, 'hour');

        $this->pressButton('555', $hour)->assertOk();
        $first = $run->fresh()->next_remind_at->format('Y-m-d H:i:s');
        $this->assertSame('2026-10-19 07:00:00', $first);

        $this->travel(30)->minutes();
        $this->pressButton('555', $hour)->assertOk();
        $this->pressButton('555', $actions->callbackData($run->id, 'tomorrow'))->assertOk();
        $this->assertSame($first, $run->fresh()->next_remind_at->format('Y-m-d H:i:s'), 'tekrar basış saati kaydırmaz');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/answerCallbackQuery') && str_contains((string) $r['text'], 'zaten ertelendi'));

        // Panelden yeniden ertelemek serbest
        [$ok] = $actions->apply($run->fresh(), 'tomorrow', now());
        $this->assertTrue($ok);

        // "Yaptım" ertelenmiş turda da geçer
        $this->pressButton('555', $actions->callbackData($run->id, 'done'))->assertOk();
        $this->assertSame(ScheduledTaskRun::DONE, $run->fresh()->outcome);
    }

    public function test_resent_reminder_kills_old_buttons_and_new_ones_snooze_again(): void
    {
        $owner = $this->user('555');
        $task = $this->task($owner);
        $this->tick();
        $run = $task->runs()->sole();
        $hour = app(ScheduledRunActions::class)->callbackData($run->id, 'hour');

        $this->pressButton('555', $hour)->assertOk();
        $this->travel(1)->hours();
        $this->tick();                                 // ertelenen hatırlatma yeniden gider (snoozed sıfırlanır)
        $this->assertCount(2, $this->sentMessages());

        // Eski mesajın düğmesi artık ölü (imza gönderim numarasını kapsar); yeni mesajınki geçer
        $this->pressButton('555', $hour)->assertOk();
        $this->assertFalse((bool) $run->fresh()->snoozed);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/answerCallbackQuery') && str_contains((string) $r['text'], 'eskidi'));

        $rm = $this->sentMessages()->last()['reply_markup'];
        $newHour = (is_string($rm) ? json_decode($rm, true) : $rm)['inline_keyboard'][0][1]['callback_data'];
        $this->assertNotSame($hour, $newHour);
        $this->pressButton('555', $newHour)->assertOk();
        $this->assertTrue((bool) $run->fresh()->snoozed);
        $this->assertSame('2026-10-19 08:00:00', $run->fresh()->next_remind_at->format('Y-m-d H:i:s'));
    }

    public function test_webhook_ignores_buttons_when_module_disabled(): void
    {
        $owner = $this->user('555');
        $task = $this->task($owner);
        $this->tick();
        $run = $task->runs()->sole();
        config(['zamanli.enabled' => false]);

        $this->pressButton('555', app(ScheduledRunActions::class)->callbackData($run->id, 'done'))->assertOk();

        $this->assertSame(ScheduledTaskRun::SENT, $run->fresh()->outcome);
    }

    // ── Runner işi ───────────────────────────────────────────────────────────

    public function test_job_result_is_sent_once_with_last_agent_comment(): void
    {
        $owner = $this->user('555');
        $task = $this->task($owner, ['kind' => ScheduledTask::KIND_JOB, 'title' => 'Haftalık yorum özeti']);
        $this->tick();
        $this->assertCount(0, $this->sentMessages(), 'tetikte mesaj yok, iş kuyrukta');

        $todo = $task->runs()->sole()->todo;
        $todo->comments()->create(['body' => 'Ara not', 'author' => 'agent']);
        $todo->comments()->create(['body' => '12 yorum: 3 "bulamadım", 1 hata, 8 övgü.', 'author' => 'agent']);
        $todo->update(['status' => 'done']);

        $this->tick(now()->addMinute());
        $this->tick(now()->addMinutes(2));

        $req = $this->sentMessages()->sole();
        $this->assertSame('555', $req['chat_id']);
        $this->assertStringContainsString('Zamanlı iş bitti', $req['text']);
        $this->assertStringContainsString('12 yorum: 3 &quot;bulamadım&quot;', $req['text']);
        $this->assertStringNotContainsString('Ara not', $req['text']);
        $this->assertStringContainsString('https://claw.test/admin/projects/'.$task->project_id, $req['text']);
    }

    public function test_overlap_skip_is_reported(): void
    {
        $owner = $this->user('555');
        $task = $this->task($owner, ['kind' => ScheduledTask::KIND_JOB]);
        $this->tick();
        $task->runs()->sole()->todo->update(['status' => 'in_progress']);
        $task->update(['next_run_at' => now()->addMinutes(5)]);

        $this->tick(now()->addMinutes(5));

        $this->assertStringContainsString('Zamanlı iş atlandı', $this->sentMessages()->sole()['text']);
    }

    public function test_unpicked_job_alerts_after_threshold_and_repeats_hourly(): void
    {
        $owner = $this->user('555');
        $task = $this->task($owner, ['kind' => ScheduledTask::KIND_JOB]);
        $this->tick();

        $this->tick(now()->addMinutes(10));
        $this->assertCount(0, $this->sentMessages(), '15 dk dolmadan uyarı yok');

        $this->tick(now()->addMinutes(16));
        $this->tick(now()->addMinutes(40));
        $this->assertCount(1, $this->sentMessages());
        $this->assertStringContainsString('Zamanlı iş bekliyor', $this->sentMessages()[0]['text']);

        $this->tick(now()->addMinutes(77));
        $this->assertCount(2, $this->sentMessages());

        $task->runs()->sole()->todo->update(['status' => 'in_progress']);
        $this->tick(now()->addMinutes(140));
        $this->assertCount(2, $this->sentMessages(), 'runner aldıktan sonra uyarı yok');
    }

    // ── Komut ve zamanlayıcı ─────────────────────────────────────────────────

    public function test_command_does_nothing_when_disabled(): void
    {
        config(['zamanli.enabled' => false]);
        $owner = $this->user('555');
        $this->task($owner);

        $this->artisan('zamanli:tetikle')->assertSuccessful();

        $this->assertSame(0, ScheduledTaskRun::count());
        $this->assertCount(0, $this->sentMessages());
    }

    public function test_command_fires_and_delivers_when_enabled(): void
    {
        $owner = $this->user('555');
        $this->task($owner);

        $this->artisan('zamanli:tetikle')->assertSuccessful();

        $this->assertSame(1, ScheduledTaskRun::count());
        $this->assertCount(1, $this->sentMessages());
    }

    public function test_schedule_runs_every_minute_on_one_server(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'zamanli:tetikle'));

        $this->assertNotNull($event, 'zamanli:tetikle zamanlanmamış');
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->onOneServer, 'onOneServer ZORUNLU (iki düğüm çift mesaj göndermesin)');
        $this->assertTrue($event->withoutOverlapping);
    }
}
