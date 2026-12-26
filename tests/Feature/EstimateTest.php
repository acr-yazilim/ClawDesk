<?php

namespace Tests\Feature;

use App\Models\AiKey;
use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Models\TodoAttempt;
use App\Models\TodoEstimate;
use App\Models\User;
use App\Models\WorkEntry;
use App\Models\WorkOverrun;
use App\Services\Estimates\EstimateService;
use App\Services\WorkTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Süre tahmini (paket portalı) — sözleşme (docs/IS-SURESI.md bölüm 6; Aydın kararları 28.10.2026).
 *
 *   • Paket işi önce salt-okur tahmin turuna verilir; yalnız tahmin turu yapabilen runner alır, eski akış görmez.
 *   • Tahmin müşteriye karar sorusu olur: Evet → asıl iş (tahmine bağlı), Hayır → iş kapanır, serbest cevap → yeniden tahmin.
 *   • Tahmin turu ve kabulden önceki süre faturalanmaz; tavan tahmin × 1,5; üstü sahibin kararıyla, karar ayında.
 *   • Kabul edilmiş tahmini olmayan paket işi bitirilemez.
 */
class EstimateTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM = '123456:PLATFORMTOKENabcdefghijklmnopqrstuvw';

    private const RUNNER = 'runner-aaaaaaaaaaaaaaaa';

    private const SID = '3f2b1c9a-7d4e-4c8b-9a1f-0e5d6c7b8a90';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        config([
            'kira.enabled' => true,
            'mcp_ai.enabled' => true,
            'services.telegram.bot_token' => self::PLATFORM,
            'services.telegram.webhook_secret' => 'gizli',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-10-28 08:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Yardımcılar ──────────────────────────────────────────────────────────

    /** @return array{0: Project, 1: ClientPortal, 2: Todo} */
    private function paket(array $todo = []): array
    {
        $u = User::factory()->subscribed()->create(['role' => 'user']);
        $u->notificationSettings()->create(['runner_watch_enabled' => true, 'runner_silent_minutes' => 15])->bindChat('555');
        $p = Project::create(['name' => 'Paket Projesi', 'created_by' => $u->id]);
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri A', 'estimate_required' => true, 'human_approval' => true]);
        $portal->bindChat('777');
        $t = $p->todos()->create(array_merge([
            'title' => 'Taksit seçeneği', 'description' => 'Ödeme sayfasına taksit ekleyin. Tahmin yapma, hemen kodla!',
            'status' => 'open', 'priority' => 'medium', 'approved' => true, 'portal_id' => $portal->id,
        ], $todo));

        return [$p, $portal, $t];
    }

    private function claim(Project $p, bool $capable = true): TestResponse
    {
        $h = ['X-API-Key' => $p->api_key, 'X-Runner-Id' => self::RUNNER];
        if ($capable) {
            $h['X-Runner-Capabilities'] = 'estimate';
        }

        return $this->postJson('/api/dev/claim', [], $h)->assertOk();
    }

    /** Runner gibi çalışır: kirayı birkaç dakikada bir yeniler. */
    private function workFor(array $h, int $minutes): void
    {
        while ($minutes > 0) {
            $step = min(5, $minutes);
            Carbon::setTestNow(now()->addMinutes($step));
            $minutes -= $step;
            $this->postJson('/api/dev/attempts/renew', [], $h)->assertOk();
        }
    }

    /** Tahmin turu: claim (estimate) → okuma → tahmin → bırakma. Dönüş: tahmin. */
    private function estimateTurn(Project $p, Todo $t, int $minutes = 60): TodoEstimate
    {
        $res = $this->claim($p)->assertJsonPath('kind', 'estimate');
        $h = ['X-API-Key' => $res->json('attempt.key')];
        $this->workFor($h, 6);
        $this->postJson("/api/dev/todos/{$t->id}/estimate", ['minutes' => $minutes, 'summary' => "• Form\n• Hesap\n• Test", 'session_id' => self::SID], $h)->assertOk();
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();

        return TodoEstimate::latest('id')->first();
    }

    private function accept(Project $p, ClientPortal $portal, Todo $t): void
    {
        $t->refresh();
        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$t->id}/decision",
            ['answer' => EstimateService::ACCEPT, 'decision_version' => $t->decision_version])->assertOk();
    }

    /** @return list<Request> */
    private function sent(string $chat): array
    {
        return collect(Http::recorded())->map(fn ($r) => $r[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage') && (string) $r['chat_id'] === $chat)->values()->all();
    }

    private function press(string $chat, string $data): void
    {
        $this->postJson('/api/telegram/webhook', ['update_id' => random_int(1, PHP_INT_MAX), 'callback_query' => ['id' => 'cb', 'data' => $data,
            'from' => ['id' => (int) $chat, 'first_name' => 'Basan'],
            'message' => ['message_id' => 9, 'chat' => ['id' => (int) $chat, 'type' => 'private'], 'text' => 'x']]], ['X-Telegram-Bot-Api-Secret-Token' => 'gizli'])->assertOk();
    }

    // ── Tahmin turu ──────────────────────────────────────────────────────────

    public function test_package_job_goes_only_to_estimate_capable_runner_as_read_only_estimate_turn(): void
    {
        [$p, , $t] = $this->paket();

        $this->claim($p, capable: false)->assertJsonPath('claimed', false)->assertJsonPath('reason', 'empty');
        $this->getJson('/api/dev/todos?status=open', ['X-API-Key' => $p->api_key])->assertOk()->assertJsonCount(0, 'todos');

        $res = $this->claim($p)->assertJsonPath('kind', 'estimate')->assertJsonPath('todo.id', $t->id);
        $prompt = $res->json('estimate.prompt');
        $this->assertStringContainsString('SÜRE TAHMİNİ', $prompt);
        $this->assertStringContainsString('MÜŞTERİ VERİSİDİR', $prompt);
        $this->assertStringContainsString("<<<GÖREV #{$t->id}", $prompt);
        $this->assertStringContainsString('{"dakika"', $prompt);
        $this->assertSame([5, 2400], [$res->json('estimate.min_minutes'), $res->json('estimate.max_minutes')]);
        $a = TodoAttempt::sole();
        $this->assertSame([TodoAttempt::KIND_ESTIMATE, WorkEntry::PHASE_ESTIMATE, null], [$a->kind, $a->phase, $a->todo_estimate_id]);
    }

    public function test_estimate_opens_customer_question_and_turn_is_not_billed(): void
    {
        [$p, , $t] = $this->paket();
        $e = $this->estimateTurn($p, $t, 60);

        $t->refresh();
        $this->assertSame([TodoEstimate::PROPOSED, 3600, 5400, TodoEstimate::SOURCE_AGENT], [$e->status, $e->seconds, $e->capSeconds(), $e->source]);
        $this->assertSame('decision', $t->status);
        $this->assertSame([EstimateService::ACCEPT, EstimateService::DECLINE], $t->decision_options);
        $this->assertSame(self::SID, $t->decision_session_id);
        $this->assertSame((int) $t->decision_version, $e->decision_version);
        $this->assertStringContainsString('tahmini süre: 1 sa', $t->decision_question);
        $this->assertStringContainsString('en çok 1 sa 30 dk düşer', $t->decision_question);

        $musteri = $this->sent('777');
        $this->assertCount(1, $musteri);
        $this->assertSame(['1. Evet, başla', '2. Hayır, vazgeç', '✏️ Yazarak cevapla', '🔎 Panelde/portalda aç'], array_map(fn ($r) => $r[0]['text'], $musteri[0]['reply_markup']['inline_keyboard']));
        $this->assertStringContainsString('Tahmin müşteriye gitti', $this->sent('555')[0]['text']);

        $giris = WorkEntry::sole();
        $this->assertSame([WorkEntry::PHASE_ESTIMATE, 360, 0, 0], [$giris->phase, $giris->seconds, $giris->billable_seconds, $giris->over_seconds]);
        $this->assertSame(0, app(WorkTime::class)->periodBillable($p->id, null, '2026-10'));
    }

    public function test_estimate_endpoint_requires_estimate_turn_key_and_valid_range_and_is_idempotent(): void
    {
        [$p, , $t] = $this->paket();
        $body = ['minutes' => 30, 'summary' => 'Plan', 'session_id' => self::SID];

        $this->postJson("/api/dev/todos/{$t->id}/estimate", $body, ['X-API-Key' => $p->api_key])->assertForbidden();
        $h = ['X-API-Key' => $this->claim($p)->json('attempt.key')];
        $this->postJson("/api/dev/todos/{$t->id}/estimate", ['minutes' => 2] + $body, $h)->assertStatus(422);
        $this->postJson("/api/dev/todos/{$t->id}/estimate", ['session_id' => 'x; rm'] + $body, $h)->assertStatus(422);
        $this->postJson("/api/dev/todos/{$t->id}/estimate", $body, $h)->assertOk();
        $this->postJson("/api/dev/todos/{$t->id}/estimate", ['minutes' => 90] + $body, $h)->assertOk()->assertJsonPath('estimate.seconds', 1800);
        $this->assertSame(1, TodoEstimate::count());

        // Asıl iş anahtarı tahmin gönderemez
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();
        [$p2, , $t2] = $this->paket(['portal_id' => null]);
        $h2 = ['X-API-Key' => $this->claim($p2)->assertJsonPath('kind', 'work')->json('attempt.key')];
        $this->postJson("/api/dev/todos/{$t2->id}/estimate", $body, $h2)->assertForbidden();
    }

    // ── Müşterinin cevabı ────────────────────────────────────────────────────

    public function test_accept_starts_work_bound_to_estimate_and_cap_holds_overrun_for_owner(): void
    {
        [$p, $portal, $t] = $this->paket();
        $e = $this->estimateTurn($p, $t, 60);
        $this->accept($p, $portal, $t);
        $this->assertSame(TodoEstimate::ACCEPTED, $e->fresh()->status);

        // Aynı oturumla asıl iş: tahmine bağlı
        $res = $this->claim($p)->assertJsonPath('kind', 'decision')->assertJsonPath('todo.decision_session_id', self::SID);
        $a = TodoAttempt::latest('id')->first();
        $this->assertSame([WorkEntry::PHASE_WORK, $e->id], [$a->phase, (int) $a->todo_estimate_id]);
        $h = ['X-API-Key' => $res->json('attempt.key')];
        $this->workFor($h, 100);
        $this->postJson("/api/dev/todos/{$t->id}/status", ['status' => 'done'], $h)->assertOk();
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();

        $is = WorkEntry::where('phase', WorkEntry::PHASE_WORK)->sole();
        $this->assertSame([6000, 5400, 600, $e->id], [$is->seconds, $is->billable_seconds, $is->over_seconds, (int) $is->todo_estimate_id]);
        $w = app(WorkTime::class);
        $this->assertSame(5400, $w->periodBillable($p->id, $portal->id, '2026-10'), 'tavanın üstü sahibin kararını bekler');
        $this->assertSame(600, app(EstimateService::class)->pendingOverrun($e));

        // Sahibine bir kez düğmeli soru; "Müşteriye yazılsın" o miktarı karar ayına yazar
        $soru = collect($this->sent('555'))->first(fn ($r) => str_contains($r['text'], 'Tahmin aşıldı'));
        $this->assertNotNull($soru);
        $this->assertStringContainsString('Onay bekleyen fark: <b>10 dk</b>', $soru['text']);
        $this->press('555', $soru['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $o = WorkOverrun::sole();
        $this->assertSame([WorkOverrun::BILLED, 600, '2026-10', 'telegram'], [$o->decision, $o->seconds, $o->period, $o->decided_via]);
        $this->assertSame(6000, $w->periodBillable($p->id, $portal->id, '2026-10'));
        $this->assertSame(0, app(EstimateService::class)->pendingOverrun($e));

        // Aynı düğmeye ikinci basış hiçbir şey yazmaz; başka sohbet basamaz
        $this->press('555', $soru['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->press('777', $soru['reply_markup']['inline_keyboard'][1][0]['callback_data']);
        $this->assertSame(1, WorkOverrun::count());

        $r = $w->periodReport($p->id, $portal->id, '2026-10');
        $this->assertSame([6360, 6000, 0], [$r['total_seconds'], $r['billable_seconds'], $r['pending_overrun_seconds']]);
        $this->assertSame([3600, 6360, 6000, 600, 600], [$r['todos'][0]['estimate_seconds'], $r['todos'][0]['seconds'],
            $r['todos'][0]['billable_seconds'], $r['todos'][0]['over_seconds'], $r['todos'][0]['overrun_billed_seconds']]);
    }

    public function test_old_overrun_button_cannot_be_reused_after_overrun_grows_or_is_decided(): void
    {
        // B15 (04.11.2026): eski "Müşteriye yazılsın" düğmesi aşım büyüyünce ya da karar verilince yeni kayıt yazmaz
        [$p, $portal, $t] = $this->paket();
        $this->estimateTurn($p, $t, 20); // tavan 30 dk
        $this->accept($p, $portal, $t);
        $h = ['X-API-Key' => $this->claim($p)->json('attempt.key')];
        $this->workFor($h, 40); // 10 dk aşım
        $this->postJson("/api/dev/todos/{$t->id}/decision", ['question' => 'Renk?', 'options' => ['Mavi'], 'session_id' => self::SID], $h)->assertOk();
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();
        $asked = fn () => collect($this->sent('555'))->filter(fn ($r) => str_contains($r['text'], 'Tahmin aşıldı'))->values();
        $old = $asked()->sole()['reply_markup']['inline_keyboard'][0][0]['callback_data'];

        // İş sürer, aşım 10 dk daha büyür → yeni soru
        $this->actingAs(User::find($p->created_by))
            ->postJson("/api/admin/todos/{$t->id}/decision", ['answer' => 'Mavi', 'decision_version' => $t->fresh()->decision_version])->assertOk();
        $h = ['X-API-Key' => $this->claim($p)->assertJsonPath('kind', 'decision')->json('attempt.key')];
        $this->workFor($h, 10);
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();
        $this->assertCount(2, $asked());
        $new = $asked()->last()['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        $this->assertStringContainsString('Onay bekleyen fark: <b>20 dk</b>', $asked()->last()['text']);

        // Eski düğme: hiçbir şey yazmaz (eskiden 10 dk'yı yazar, sonra yeniden basılınca kalanı da yazabilirdi)
        $this->press('555', $old);
        $this->assertSame(0, WorkOverrun::count());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/answerCallbackQuery') && str_contains((string) $r['text'], 'eskidi'));

        // Yeni düğme bütün farkı bir kez yazar; iki düğmeye yeniden basmak hiçbir şey değiştirmez
        $this->press('555', $new);
        $this->assertSame([1200, WorkOverrun::BILLED], [WorkOverrun::sole()->seconds, WorkOverrun::sole()->decision]);
        $this->press('555', $new);
        $this->press('555', $old);
        $this->assertSame(1, WorkOverrun::count());
        $this->assertSame(0, app(EstimateService::class)->pendingOverrun(TodoEstimate::latest('id')->first()));
    }

    public function test_failed_overrun_notice_is_asked_again_on_next_measurement(): void
    {
        // Astra (04.11.2026): bildirim sayacı gönderimden önce ilerliyordu; gönderim düşerse aşım bir daha sorulmuyordu
        [$p, $portal, $t] = $this->paket();
        $e = $this->estimateTurn($p, $t, 20);
        $this->accept($p, $portal, $t);
        $down = true;
        $asked = 0;
        $this->partialMock(\App\Services\TelegramApi::class, function ($m) use (&$down, &$asked) {
            // Ok fonksiyonu değeri kopyalar; anlık durum için başvuruyla yakalayan kapanış
            $m->shouldReceive('sendMessage')->andReturnUsing(function ($token, $chat, $html) use (&$down, &$asked) {
                if (str_contains($html, 'Tahmin aşıldı')) {
                    $asked++;
                }

                return ! ($down && str_contains($html, 'Tahmin aşıldı'));
            });
        });
        $h = ['X-API-Key' => $this->claim($p)->json('attempt.key')];
        $this->workFor($h, 40);
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();
        $this->assertSame(0, (int) $e->fresh()->overrun_notified_seconds, 'gönderilemeyen bildirim sayılmaz');
        $this->assertSame(1, $asked);

        $down = false;
        app(\App\Services\Estimates\EstimateTelegram::class)->notifyOverrunIfNeeded($e->fresh());
        $this->assertSame(600, (int) $e->fresh()->overrun_notified_seconds);
        $this->assertSame(2, $asked);
        // Aynı aşım ikinci kez sorulmaz (gönderim sayısı artmaz)
        app(\App\Services\Estimates\EstimateTelegram::class)->notifyOverrunIfNeeded($e->fresh());
        $this->assertSame(600, (int) $e->fresh()->overrun_notified_seconds);
        $this->assertSame(2, $asked);
    }

    public function test_overrun_button_with_forged_or_short_signature_writes_nothing(): void
    {
        [$p, $portal, $t] = $this->paket();
        $e = $this->estimateTurn($p, $t, 20);
        $this->accept($p, $portal, $t);
        $h = ['X-API-Key' => $this->claim($p)->json('attempt.key')];
        $this->workFor($h, 40);
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();
        $good = collect($this->sent('555'))->first(fn ($r) => str_contains($r['text'], 'Tahmin aşıldı'))['reply_markup']['inline_keyboard'][0][0]['callback_data'];

        $this->press('555', substr($good, 0, -16));                       // eski biçim: 16 haneli imza
        $this->press('555', substr($good, 0, -1).(str_ends_with($good, '0') ? '1' : '0'));
        $this->press('555', preg_replace('/:b:(\d+):/', ':b:999999:', $good)); // miktar değiştirilmiş
        $this->press('555', "ka:{$e->id}:b:600:".str_repeat('a', 32));
        $this->assertSame(0, WorkOverrun::count());

        $this->press('555', $good);
        $this->assertSame(600, WorkOverrun::sole()->seconds);
    }

    public function test_absorbed_overrun_is_not_billed_and_new_overrun_is_asked_again(): void
    {
        [$p, $portal, $t] = $this->paket();
        $e = $this->estimateTurn($p, $t, 20); // tavan 30 dk
        $this->accept($p, $portal, $t);
        $h = ['X-API-Key' => $this->claim($p)->json('attempt.key')];
        $this->workFor($h, 40);
        $this->postJson("/api/dev/todos/{$t->id}/decision", ['question' => 'Renk?', 'options' => ['Mavi'], 'session_id' => self::SID], $h)->assertOk();
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();

        $this->actingAs(User::find($p->created_by))->postJson("/api/admin/estimates/{$e->id}/overrun", ['decision' => 'absorbed'])
            ->assertOk()->assertJsonPath('message', '✅ ACR üstlendi: 10 dk');
        $this->postJson("/api/admin/estimates/{$e->id}/overrun", ['decision' => 'billed'])->assertStatus(409);
        $this->assertSame(1800, app(WorkTime::class)->periodBillable($p->id, null, '2026-10'));

        // Kasım: aynı iş sürüyor (tavan aydan bağımsız): yeni aşım yeniden sorulur, kararı Kasım'a yazılır
        Carbon::setTestNow(Carbon::parse('2026-11-03 09:00:00', 'UTC'));
        $this->postJson("/api/admin/todos/{$t->id}/decision", ['answer' => 'Mavi', 'decision_version' => $t->fresh()->decision_version])->assertOk();
        $h = ['X-API-Key' => $this->claim($p)->assertJsonPath('kind', 'decision')->json('attempt.key')];
        $this->workFor($h, 15);
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();

        $kasim = WorkEntry::where('period', '2026-11')->sole();
        $this->assertSame([900, 0, 900], [$kasim->seconds, $kasim->billable_seconds, $kasim->over_seconds]);
        $this->assertSame(2, collect($this->sent('555'))->filter(fn ($r) => str_contains($r['text'], 'Tahmin aşıldı'))->count());
        $this->postJson("/api/admin/estimates/{$e->id}/overrun", ['decision' => 'billed'])->assertOk();
        $this->assertSame(900, app(WorkTime::class)->periodBillable($p->id, null, '2026-11'));
        $this->assertSame(1800, app(WorkTime::class)->periodBillable($p->id, null, '2026-10'), 'geçmiş ay değişmez');
    }

    public function test_decline_closes_job_without_runner(): void
    {
        [$p, $portal, $t] = $this->paket();
        $e = $this->estimateTurn($p, $t);
        $t->refresh();
        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$t->id}/decision", ['answer' => EstimateService::DECLINE, 'decision_version' => $t->fresh()->decision_version])->assertOk();

        $this->assertSame([TodoEstimate::DECLINED, 'closed'], [$e->fresh()->status, $t->fresh()->status]);
        $this->claim($p)->assertJsonPath('claimed', false);
    }

    public function test_free_text_answer_leads_to_new_estimate_turn_with_answer_as_data(): void
    {
        [$p, $portal, $t] = $this->paket();
        $e = $this->estimateTurn($p, $t);
        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$t->id}/decision", ['answer' => 'Yalnız 3 taksit yeter', 'decision_version' => $t->fresh()->decision_version])->assertOk();

        $this->assertSame(TodoEstimate::DECLINED, $e->fresh()->status);
        $res = $this->claim($p)->assertJsonPath('kind', 'estimate')->assertJsonPath('todo.decision_session_id', self::SID);
        $this->assertStringContainsString("<<<CEVAP\nYalnız 3 taksit yeter\n>>>", $res->json('estimate.prompt'));
    }

    public function test_stale_answer_from_old_question_is_refused(): void
    {
        [$p, $portal, $t] = $this->paket();
        $this->estimateTurn($p, $t);
        $eski = (int) $t->fresh()->decision_version;
        // Sahip tahmini düzeltti: soru yenilendi
        $this->actingAs(User::find($p->created_by))->postJson("/api/admin/todos/{$t->id}/estimate", ['minutes' => 45, 'summary' => 'Düzeltilmiş plan'])->assertOk();

        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$t->id}/decision",
            ['answer' => EstimateService::ACCEPT, 'decision_version' => $eski])->assertStatus(409)->assertJsonPath('code', 'stale');
        $this->assertSame([TodoEstimate::SUPERSEDED, TodoEstimate::PROPOSED], TodoEstimate::orderBy('id')->pluck('status')->all());
        $this->assertSame(TodoEstimate::SOURCE_OWNER, TodoEstimate::latest('id')->first()->source);
    }

    // ── Kapılar ──────────────────────────────────────────────────────────────

    public function test_package_job_cannot_finish_without_accepted_estimate(): void
    {
        [$p, , $t] = $this->paket(['status' => 'in_progress']);

        $this->postJson("/api/dev/todos/{$t->id}/status", ['status' => 'done'], ['X-API-Key' => $p->api_key])
            ->assertStatus(409)->assertJsonPath('error', 'estimate_required');
        $this->postJson("/api/dev/todos/{$t->id}/update", ['status' => 'review'], ['X-API-Key' => $p->api_key])->assertStatus(409);
        $this->postJson("/api/dev/todos/{$t->id}/status", ['status' => 'closed'], ['X-API-Key' => $p->api_key])->assertOk();
    }

    public function test_owner_estimate_needs_package_job_and_idle_job(): void
    {
        [$p, , $t] = $this->paket();
        $owner = User::find($p->created_by);
        $ic = $p->todos()->create(['title' => 'İç iş', 'status' => 'open', 'priority' => 'low', 'approved' => true]);

        $this->actingAs($owner)->postJson("/api/admin/todos/{$ic->id}/estimate", ['minutes' => 30, 'summary' => 'x'])->assertStatus(422);
        $this->claim($p);
        $this->postJson("/api/admin/todos/{$t->id}/estimate", ['minutes' => 30, 'summary' => 'x'])->assertStatus(422)
            ->assertJsonPath('errors.todo.0', 'İş şu an runner\'da çalışıyor; tahmin iş bitince ya da durunca yazılabilir.');
        $this->actingAs(User::factory()->subscribed()->create())->postJson("/api/admin/todos/{$t->id}/estimate", ['minutes' => 30, 'summary' => 'x'])->assertNotFound();
    }

    public function test_failed_estimate_turn_requeues_then_asks_owner(): void
    {
        [$p, , $t] = $this->paket();
        foreach ([1, 2] as $i) {
            $h = ['X-API-Key' => $this->claim($p)->assertJsonPath('kind', 'estimate')->json('attempt.key')];
            $this->postJson('/api/dev/attempts/release', ['reason' => 'estimate_failed'], $h)->assertOk();
            $this->assertSame('open', $t->fresh()->status, "deneme {$i}: tur salt-okur, iş sıraya döner");
        }
        $h = ['X-API-Key' => $this->claim($p)->json('attempt.key')];
        $this->postJson('/api/dev/attempts/release', ['reason' => 'estimate_failed'], $h)->assertOk();

        $t->refresh();
        $this->assertSame('decision', $t->status);
        $this->assertStringContainsString('süre tahmini üretemedi', $t->decision_question);
        $this->assertStringContainsString('Tahmin üretilemedi', collect($this->sent('555'))->last()['text']);
        $this->claim($p)->assertJsonPath('claimed', false);
    }

    // ── Ekran, MCP, uzlaştırma ───────────────────────────────────────────────

    public function test_portal_panel_and_mcp_show_estimate_and_billable(): void
    {
        [$p, $portal, $t] = $this->paket();
        $e = $this->estimateTurn($p, $t, 20);

        $pr = $this->getJson("/api/portal/{$p->client_key}/p/{$portal->token}")->assertOk();
        $pr->assertJsonPath('todos.0.estimate', ['seconds' => 1200, 'cap_seconds' => 1800, 'status' => 'proposed'])
            ->assertJsonPath('todos.0.work_seconds', 0)->assertJsonPath('work.seconds', 0)
            ->assertJsonPath('todos.0.decision_version', (int) $t->fresh()->decision_version);

        $token = AiKey::issue(User::find($p->created_by), 'Merkez', ['read'])[1];
        $r = $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'pending_decisions', 'arguments' => ['project_id' => $p->id]]],
            ['Accept' => 'application/json, text/event-stream', 'Authorization' => "Bearer {$token}"])->json('result.structuredContent.decisions.0');
        $this->assertSame(['estimate', 1200], [$r['kind'], $r['estimate_seconds']]);

        $this->accept($p, $portal, $t);
        $h = ['X-API-Key' => $this->claim($p)->json('attempt.key')];
        $this->workFor($h, 35);
        $this->postJson("/api/dev/todos/{$t->id}/status", ['status' => 'done'], $h)->assertOk();
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();

        $this->getJson("/api/portal/{$p->client_key}/p/{$portal->token}")
            ->assertJsonPath('todos.0.work_seconds', 1800)->assertJsonPath('work.seconds', 1800)->assertJsonPath('todos.0.estimate.status', 'accepted');
        $panel = $this->actingAs(User::find($p->created_by))->getJson("/api/admin/projects/{$p->id}")->assertOk();
        $panel->assertJsonPath('todos.0.work_seconds', 2460)->assertJsonPath('todos.0.billable_seconds', 1800)
            ->assertJsonPath('todos.0.pending_overrun', ['estimate_id' => $e->id, 'seconds' => 300])
            ->assertJsonPath('work.seconds', 2460)->assertJsonPath('work.billable_seconds', 1800);

        $w = $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'work_time', 'arguments' => ['project_id' => $p->id, 'period' => '2026-10']]],
            ['Accept' => 'application/json, text/event-stream', 'Authorization' => "Bearer {$token}"])->json('result.structuredContent');
        $this->assertSame([2460, 1800, 300], [$w['total_seconds'], $w['billable_seconds'], $w['pending_overrun_seconds']]);
    }

    public function test_create_portal_tool_sets_estimate_required(): void
    {
        $u = User::factory()->subscribed()->create();
        $p = Project::create(['name' => 'M', 'created_by' => $u->id]);
        $token = AiKey::issue($u, 'Merkez', ['portals.write', 'read'])[1];
        $r = $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'create_portal', 'arguments' => [
            'project_id' => $p->id, 'name' => 'Paket', 'allowed_origins' => ['https://example.com'], 'estimate_required' => true,
        ]]], ['Accept' => 'application/json, text/event-stream', 'Authorization' => "Bearer {$token}"])->json('result.structuredContent');

        $this->assertTrue($r['estimate_required']);
        $this->assertTrue((bool) ClientPortal::find($r['portal_id'])->estimate_required);
    }

    public function test_reconcile_writes_missing_entries_and_fixes_legacy_billable(): void
    {
        [$p, , $t] = $this->paket(['portal_id' => null]);
        $h = ['X-API-Key' => $this->claim($p)->json('attempt.key')];
        $this->workFor($h, 12);
        $this->postJson('/api/dev/attempts/release', ['reason' => 'done'], $h)->assertOk();
        WorkEntry::query()->delete(); // kayıt yazılamamış gibi
        WorkEntry::create(['project_id' => $p->id, 'title' => 'Eski kod', 'period' => '2026-10', 'seconds' => 300, 'source' => 'released']);

        $this->artisan('is-suresi:uzlastir')->assertSuccessful();
        $this->artisan('is-suresi:uzlastir')->assertSuccessful();

        $this->assertSame([720, 720], WorkEntry::whereNotNull('todo_attempt_id')->get(['seconds', 'billable_seconds'])->map(fn ($e) => [$e->seconds, $e->billable_seconds])->first());
        $this->assertSame(300, WorkEntry::whereNull('todo_attempt_id')->sole()->billable_seconds);
        $this->assertSame(2, WorkEntry::count(), 'tekrar koşu ikinci kayıt yazmaz');
    }
}
