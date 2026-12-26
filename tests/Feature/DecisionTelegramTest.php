<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use App\Services\Decisions\DecisionTelegram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Telegram'dan seçenekli karar — sözleşme (docs/IS-SURESI.md "Karar").
 *
 *   • Portallı iş → portalın sohbetine düğmeli; portalsız iş → sahibine düğmeli; portal sohbeti yoksa portallı işin
 *     kararı sahibine yalnız haber + bağlantı olarak gider. Runner kayboldu sorusu sahibine düğmeli.
 *   • Düğme imzalı, tek seferlik, karar sürümüne bağlı; yalnız mesajın gittiği sohbet basabilir; webhook sırrı şart.
 *   • Seçilen seçenek decision_answer olur; runner işi kaldığı yerden alır. Panel ve portal da aynı tek cevap kuralında.
 */
class DecisionTelegramTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM = '123456:PLATFORMTOKENabcdefghijklmnopqrstuvw';

    private const SID = '3f2b1c9a-7d4e-4c8b-9a1f-0e5d6c7b8a90';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        config([
            'kira.enabled' => true,
            'services.telegram.bot_token' => self::PLATFORM,
            'services.telegram.webhook_secret' => 'gizli',
            'services.telegram.admin_chat_id' => '999',
            'app.url' => 'https://claw.test',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-10-28 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Yardımcılar ──────────────────────────────────────────────────────────

    private function owner(?string $chat = '555'): User
    {
        $u = User::factory()->subscribed()->create(['role' => 'user']);
        $s = $u->notificationSettings()->create(['runner_watch_enabled' => true, 'runner_silent_minutes' => 15]);
        if ($chat !== null) {
            $s->bindChat($chat);
        }

        return $u->fresh();
    }

    private function project(?User $owner = null): Project
    {
        return Project::create(['name' => 'İç Proje Adı', 'created_by' => ($owner ?? $this->owner())->id]);
    }

    private function portal(Project $p, ?string $chat = '777', array $attrs = []): ClientPortal
    {
        $portal = ClientPortal::create(array_merge(['project_id' => $p->id, 'name' => 'Müşteri A'], $attrs));
        if ($chat !== null) {
            $portal->bindChat($chat);
        }

        return $portal;
    }

    private function todo(Project $p, array $attrs = []): Todo
    {
        return $p->todos()->create(array_merge(['title' => 'Logo', 'status' => 'in_progress', 'priority' => 'medium', 'approved' => true], $attrs));
    }

    private function ask(Project $p, Todo $t, array $options = ['Sola', 'Ortaya']): TestResponse
    {
        $res = $this->withHeader('X-API-Key', $p->api_key)->postJson("/api/dev/todos/{$t->id}/decision", [
            'question' => 'Logo nereye <b>konsun</b>?', 'options' => $options, 'session_id' => self::SID,
        ]);
        $res->assertOk();

        return $res;
    }

    /** Gönderilen sendMessage istekleri. @return list<Request> */
    private function sent(?string $chat = null): array
    {
        return collect(Http::recorded())->map(fn ($r) => $r[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage') && ($chat === null || (string) $r['chat_id'] === $chat))
            ->values()->all();
    }

    /** @return list<array<string, string>> düğmeler (satır satır, tek düğmeli satırlar) */
    private function buttons(Request $r): array
    {
        return array_map(fn ($row) => $row[0], $r['reply_markup']['inline_keyboard'] ?? []);
    }

    /** Düğme basışı. Varsayılan: özel sohbet, basan kişi sohbetin kendisi. `$from`/`$type` grup ve başka kişi içindir. */
    private function press(string $chat, string $data, ?string $secret = 'gizli', ?string $from = null, string $type = 'private'): TestResponse
    {
        return $this->postJson('/api/telegram/webhook', [
            'update_id' => random_int(1, PHP_INT_MAX),
            'callback_query' => ['id' => 'cb1', 'data' => $data, 'from' => ['id' => (int) ($from ?? $chat), 'first_name' => 'Basan'],
                'message' => ['message_id' => 42, 'chat' => ['id' => (int) $chat, 'type' => $type], 'text' => 'x']],
        ], $secret !== null ? ['X-Telegram-Bot-Api-Secret-Token' => $secret] : []);
    }

    private function callbackText(): ?string
    {
        $r = collect(Http::recorded())->map(fn ($x) => $x[0])->first(fn (Request $r) => str_ends_with($r->url(), '/answerCallbackQuery'));

        return $r['text'] ?? null;
    }

    // ── Gönderim ─────────────────────────────────────────────────────────────

    public function test_portal_job_question_goes_to_portal_chat_with_option_buttons(): void
    {
        $p = $this->project();
        $portal = $this->portal($p, '777', ['created_via' => 'mcp']);
        $t = $this->todo($p, ['portal_id' => $portal->id]);

        $this->ask($p, $t);

        $msg = $this->sent('777');
        $this->assertCount(1, $msg);
        $this->assertStringContainsString('Kararınız bekleniyor', $msg[0]['text']);
        $this->assertStringContainsString('Logo nereye &lt;b&gt;konsun&lt;/b&gt;?', $msg[0]['text'], 'soru metni kaçışlanır');
        $this->assertStringNotContainsString('İç Proje Adı', $msg[0]['text'], 'gömülü portalda projenin iç adı müşteriye gitmez');
        $b = $this->buttons($msg[0]);
        $this->assertSame(['1. Sola', '2. Ortaya', '✏️ Yazarak cevapla', '🔎 Panelde/portalda aç'], array_column($b, 'text'));
        $this->assertMatchesRegularExpression('/^kr:'.$t->id.':1:0:p:[a-f0-9]{16}$/', $b[0]['callback_data']);
        $this->assertSame(url("/portal/{$p->client_key}/p/{$portal->token}"), $b[3]['url']);
        $this->assertSame([], $this->sent('555'), 'portal sohbeti varken sahibine gitmez');
    }

    public function test_job_without_portal_goes_to_owner_with_buttons(): void
    {
        $p = $this->project();
        $t = $this->todo($p);

        $this->ask($p, $t);

        $msg = $this->sent('555');
        $this->assertCount(1, $msg);
        $this->assertStringContainsString('İç Proje Adı', $msg[0]['text']);
        $b = $this->buttons($msg[0]);
        $this->assertMatchesRegularExpression('/^kr:'.$t->id.':1:1:o:[a-f0-9]{16}$/', $b[1]['callback_data']);
        $this->assertSame(url("/admin/projects/{$p->id}"), $b[3]['url']);
    }

    public function test_portal_job_without_portal_chat_gives_owner_only_a_link(): void
    {
        $p = $this->project();
        $portal = $this->portal($p, null);
        $t = $this->todo($p, ['portal_id' => $portal->id, 'portal_person_ref' => 'acr:yetkili:7:1']);

        $this->ask($p, $t);

        $b = $this->buttons($this->sent('555')[0]);
        $this->assertSame([['text' => '🔎 Aç ve cevapla', 'url' => url("/admin/projects/{$p->id}")]], $b,
            'müşterinin kararını sahip düğmeyle vermez; karar portal kutusunda kalır');
    }

    public function test_owner_with_own_bot_gets_only_a_link(): void
    {
        $u = User::factory()->subscribed()->create(['role' => 'user']);
        $own = '987654:'.str_repeat('K', 35);
        $s = $u->notificationSettings()->create(['runner_watch_enabled' => true, 'runner_silent_minutes' => 15]);
        $s->forceFill(['telegram_bot_token' => $own, 'telegram_bot_username' => 'sahip_bot'])->save();
        $s->bindChat('888');
        $p = $this->project($u->fresh());
        $t = $this->todo($p);

        $this->ask($p, $t);

        $r = $this->sent('888')[0];
        $this->assertStringContainsString("/bot{$own}/sendMessage", $r->url());
        $this->assertSame(['🔎 Aç ve cevapla'], array_column($this->buttons($r), 'text'), 'kendi botunun düğmeleri bize gelmez');
    }

    public function test_question_without_options_offers_written_answer_and_link(): void
    {
        // Açık uçlu soru (T2): seçenek yok, Telegram'dan yazılı cevap ve panel bağlantısı
        $p = $this->project();
        $t = $this->todo($p);
        $this->ask($p, $t, []);

        $this->assertSame(['✏️ Yazarak cevapla', '🔎 Panelde/portalda aç'], array_column($this->buttons($this->sent('555')[0]), 'text'));
    }

    // ── Düğme basışı ─────────────────────────────────────────────────────────

    public function test_portal_press_records_answer_once_and_job_resumes(): void
    {
        $p = $this->project();
        $portal = $this->portal($p, '777');
        $t = $this->todo($p, ['portal_id' => $portal->id]);
        $this->ask($p, $t);
        $data = $this->buttons($this->sent('777')[0])[1]['callback_data'];
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);

        $this->press('777', $data)->assertOk();

        $t->refresh();
        $this->assertSame('Ortaya', $t->decision_answer);
        $this->assertSame('decision', $t->status, 'statü runner cevabı alana kadar decision kalır');
        // Basan kişi kayda geçer: yorum yazarında adı ve kimliği, sütunda kimliği (04.11.2026)
        $this->assertSame('Telegram · Müşteri A · Basan (777)', $t->comments()->reorder()->latest('id')->first()->author);
        $this->assertSame(777, (int) $t->fresh()->decision_answered_tg_user_id);
        $this->assertSame('✅ Kaydedildi: Ortaya', $this->callbackText());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/editMessageReplyMarkup') && $r['message_id'] === 42);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === '777' && str_contains($r['text'], 'Karar kaydedildi'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === '555' && str_contains($r['text'], 'Karar verildi'));

        // İkinci basış ve panel cevabı ilk cevabı değiştirmez
        $this->press('777', $data)->assertOk();
        $this->assertStringContainsString('zaten verildi', (string) collect(Http::recorded())->map(fn ($x) => $x[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/answerCallbackQuery'))->last()['text']);
        $this->actingAs(User::find($p->created_by))->postJson("/api/admin/todos/{$t->id}/decision", ['answer' => 'Başka', 'decision_version' => $t->fresh()->decision_version])
            ->assertStatus(409)->assertJsonPath('code', 'already_answered');
        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$t->id}/decision", ['answer' => 'Başka', 'decision_version' => $t->fresh()->decision_version])->assertStatus(409);
        $this->assertSame('Ortaya', $t->fresh()->decision_answer);

        // Runner cevaplı işi aynı oturumla sürdürür
        $res = $this->postJson('/api/dev/claim', [], ['X-API-Key' => $p->api_key, 'X-Runner-Id' => 'runner-aaaaaaaaaaaaaaaa'])->assertOk();
        $res->assertJsonPath('kind', 'decision')->assertJsonPath('todo.decision_answer', 'Ortaya')->assertJsonPath('todo.decision_session_id', self::SID);
    }

    public function test_portal_press_does_not_inform_owner_when_portal_notifications_are_off(): void
    {
        $p = $this->project();
        $portal = $this->portal($p, '777', ['notify_owner' => false]);
        $t = $this->todo($p, ['portal_id' => $portal->id]);
        $this->ask($p, $t);
        $data = $this->buttons($this->sent('777')[0])[0]['callback_data'];

        $this->press('777', $data)->assertOk();

        $this->assertSame('Sola', $t->fresh()->decision_answer);
        $this->assertSame([], $this->sent('555'));
    }

    public function test_portal_button_only_from_the_person_who_linked_it(): void
    {
        // Aydın, 04.11.2026: "her portal için ayrı telegram hesabı olacak" — gruptan ya da başka kişiden basış yazmaz
        $p = $this->project();
        $portal = $this->portal($p, '777');
        $t = $this->todo($p, ['portal_id' => $portal->id]);
        $this->ask($p, $t);
        $data = $this->buttons($this->sent('777')[0])[0]['callback_data'];

        $this->press('777', $data, from: '8888')->assertOk();            // uydurma: sohbet doğru, kişi başka
        $this->assertSame('Bu düğme size ait değil.', $this->callbackText());
        $this->press('777', $data, type: 'group')->assertOk();          // sohbet türü grup
        $this->press('-100777', $data, from: '777', type: 'supergroup')->assertOk();
        $this->assertNull($t->fresh()->decision_answer);
        $this->assertSame(0, $t->comments()->where('body', 'like', '✅ Karar:%')->count());

        // Eski bağ grup sohbetindeyse (kişi yok) hiçbir basış geçmez
        $portal->forceFill(['telegram_chat_id' => '-100777', 'telegram_user_id' => null])->save();
        $this->press('-100777', $data, from: '777', type: 'supergroup')->assertOk();
        $this->assertNull($t->fresh()->decision_answer);
        // ve kişisi bilinmeyen bağ "bağlı" sayılmaz: yeni soru o gruba HİÇ gitmez (portal bağlantısı gruba sızmaz),
        // sahibine yalnız panel bağlantılı haber gider
        $this->assertFalse($portal->fresh()->isLinked());
        $t->refresh()->forceFill(['status' => 'in_progress'])->save();
        $ownerBefore = count($this->sent('555'));
        $this->ask($p, $t, ['Sağa', 'Sola']);
        $this->assertCount(0, $this->sent('-100777'));
        $this->assertCount($ownerBefore + 1, $this->sent('555'));
        $this->assertSame(['🔎 Aç ve cevapla'], array_column($this->buttons(last($this->sent('555'))), 'text'));

        // Kapalı portal da basamaz
        $portal->forceFill(['telegram_chat_id' => '777', 'telegram_user_id' => 777, 'is_active' => false])->save();
        $this->press('777', $data)->assertOk();
        $this->assertNull($t->fresh()->decision_answer);
    }

    public function test_owner_button_refused_from_group_other_person_or_inactive_owner(): void
    {
        $owner = $this->owner('555');
        $p = $this->project($owner);
        $t = $this->todo($p);
        $this->ask($p, $t);
        $data = $this->buttons($this->sent('555')[0])[0]['callback_data'];

        $this->press('555', $data, from: '666')->assertOk();
        $this->press('555', $data, type: 'group')->assertOk();
        $this->assertNull($t->fresh()->decision_answer);

        $owner->forceFill(['is_active' => false])->save();
        $this->press('555', $data)->assertOk();
        $this->assertSame('Bu düğme size ait değil.', $this->callbackText());
        $this->assertNull($t->fresh()->decision_answer);

        $owner->forceFill(['is_active' => true])->save();
        $this->press('555', $data)->assertOk();
        $this->assertSame('Sola', $t->fresh()->decision_answer);
        $this->assertSame(555, (int) $t->fresh()->decision_answered_tg_user_id);
    }

    public function test_panel_and_portal_answers_require_the_question_version(): void
    {
        // B14 (04.11.2026): sürümsüz cevap yenilenmiş soruya eski ekrandan yazılamaz
        $p = $this->project();
        $portal = $this->portal($p, '777');
        $t = $this->todo($p, ['portal_id' => $portal->id]);
        $this->ask($p, $t);

        $this->actingAs(User::find($p->created_by))->postJson("/api/admin/todos/{$t->id}/decision", ['answer' => 'Sola'])
            ->assertStatus(422)->assertJsonValidationErrors('decision_version');
        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$t->id}/decision", ['answer' => 'Sola'])
            ->assertStatus(422)->assertJsonValidationErrors('decision_version');
        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$t->id}/decision", ['answer' => 'Sola', 'decision_version' => 0])
            ->assertStatus(409);
        $this->assertNull($t->fresh()->decision_answer);
    }

    public function test_question_opens_only_from_allowed_status_under_lock(): void
    {
        // B13: durum kilit altında yeniden denetlenir; açılmayan soru sürümü artırmaz
        $p = $this->project();
        $t = $this->todo($p, ['status' => 'done']);
        $ok = app(\App\Services\Decisions\DecisionService::class)->open($t, 'Soru?', ['A'], null, ['open', 'in_progress']);
        $this->assertFalse($ok);
        $this->assertSame(0, (int) $t->fresh()->decision_version);
        $this->assertSame('done', $t->fresh()->status);

        $t->forceFill(['status' => 'in_progress'])->save();
        $this->assertTrue(app(\App\Services\Decisions\DecisionService::class)->open($t, 'Soru?', ['A'], null, ['open', 'in_progress']));
        $this->assertSame(1, (int) $t->fresh()->decision_version);
        $this->assertSame(1, (int) $t->decision_version, 'çağıranın modeli de güncellenir');
        // İkinci açılış (statü artık decision) aynı listeyle reddedilir
        $this->assertFalse(app(\App\Services\Decisions\DecisionService::class)->open($t, 'Yine?', ['B'], null, ['open', 'in_progress']));
        $this->assertSame('Soru?', $t->fresh()->decision_question);
    }

    public function test_press_is_refused_from_other_chat_with_bad_signature_stale_version_or_without_secret(): void
    {
        $p = $this->project();
        $portal = $this->portal($p, '777');
        $t = $this->todo($p, ['portal_id' => $portal->id]);
        $this->ask($p, $t);
        $data = $this->buttons($this->sent('777')[0])[0]['callback_data'];

        // Başka sohbet (sahibin sohbeti dahil)
        $this->press('555', $data)->assertOk();
        $this->assertSame('Bu düğme size ait değil.', $this->callbackText());
        // Seçenek numarası ya da alıcı türü değiştirilmiş düğme
        $this->press('777', preg_replace('/:0:p:/', ':1:p:', $data))->assertOk();
        $this->press('555', preg_replace('/:p:/', ':o:', $data))->assertOk();
        // Yanlış sır 403; sır tanımsızsa webhook hiçbir güncellemeyi işlemez (503, tek kapı)
        $this->press('777', $data, 'yanlis')->assertForbidden();
        config(['services.telegram.webhook_secret' => null]);
        $this->press('777', $data, null)->assertStatus(503);
        $this->press('777', $data, 'gizli')->assertStatus(503);
        $this->assertNull($t->fresh()->decision_answer);

        // Soru yeniden sorulunca eski düğme ölür
        config(['services.telegram.webhook_secret' => 'gizli']);
        $t->refresh()->forceFill(['status' => 'in_progress'])->save();
        $this->ask($p, $t, ['Sağa', 'Sola']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
        $this->press('777', $data)->assertOk();
        $this->assertSame('Bu soru yenilendi; son gelen mesajdaki düğmeleri kullanın.', $this->callbackText());
        $this->assertNull($t->fresh()->decision_answer);
        $this->assertSame(2, $t->fresh()->decision_version);
    }

    public function test_closed_portal_cannot_answer(): void
    {
        $p = $this->project();
        $portal = $this->portal($p, '777');
        $t = $this->todo($p, ['portal_id' => $portal->id]);
        $this->ask($p, $t);
        $data = $this->buttons($this->sent('777')[0])[0]['callback_data'];
        $portal->update(['is_active' => false]);

        $this->press('777', $data)->assertOk();

        $this->assertNull($t->fresh()->decision_answer);
    }

    public function test_lost_runner_question_goes_to_owner_with_buttons_and_answer_resumes(): void
    {
        $p = $this->project();
        $portal = $this->portal($p, '777');
        $t = $this->todo($p, ['status' => 'open', 'portal_id' => $portal->id]);
        $this->postJson('/api/dev/claim', [], ['X-API-Key' => $p->api_key, 'X-Runner-Id' => 'runner-aaaaaaaaaaaaaaaa'])->assertOk();
        Carbon::setTestNow(now()->addMinutes(11));
        $this->artisan('runner:kira-tara')->assertSuccessful();

        $msg = $this->sent('555');
        $this->assertCount(1, $msg, 'runner kayboldu sorusu sahibinindir (portal sohbetine gitmez)');
        $this->assertStringContainsString('Runner kayboldu', $msg[0]['text']);
        $b = $this->buttons($msg[0]);
        $this->assertSame('2. İşi kapat', $b[1]['text']);
        $this->assertSame([], $this->sent('777'));

        $this->press('555', $b[1]['callback_data'])->assertOk();
        $this->assertSame('İşi kapat', $t->fresh()->decision_answer);
        $this->assertSame('Telegram · sahip · Basan (555)', $t->comments()->reorder()->latest('id')->first()->author);
    }

    public function test_admin_fallback_chat_gets_link_only_and_cannot_answer(): void
    {
        // Yönetici yedek sohbeti (TELEGRAM_ADMIN_CHAT_ID) yalnız bildirim taşır, kimse adına cevap yazamaz (04.11.2026)
        $admin = User::factory()->create(['role' => 'admin']);
        $p = Project::create(['name' => 'Eski proje']); // sahipsiz → platform işletmecisi, yönetici yedeği
        $t = $this->todo($p);
        $this->ask($p, $t);

        $buttons = $this->buttons($this->sent('999')[0]);
        $this->assertCount(1, $buttons);
        $this->assertArrayHasKey('url', $buttons[0]);

        // Elle üretilmiş geçerli imzalı düğme de yedek sohbetten yazamaz
        $data = app(\App\Services\Decisions\DecisionTelegram::class)->callbackData($t->fresh(), 0, 'o');
        $this->press('999', $data)->assertOk();
        $this->assertSame('Bu düğme size ait değil.', $this->callbackText());
        $this->assertNull($t->fresh()->decision_answer);

        // Yönetici kendi Telegram'ını bağlayınca düğmeyle cevaplar
        $admin->notificationSettings()->create([])->bindChat('4545');
        $this->press('4545', $data)->assertOk();
        $this->assertSame('Sola', $t->fresh()->decision_answer);
    }

    public function test_callback_data_fits_telegram_limit(): void
    {
        $p = $this->project();
        $t = $this->todo($p);
        $t->forceFill(['decision_question' => 'S', 'decision_options' => ['A'], 'decision_version' => 999999999])->save();
        $t->id = 999999999999;

        $data = app(DecisionTelegram::class)->callbackData($t, 5, DecisionTelegram::PORTAL);

        $this->assertLessThanOrEqual(64, strlen($data));
        $this->assertTrue(DecisionTelegram::isOurs($data));
    }
}
