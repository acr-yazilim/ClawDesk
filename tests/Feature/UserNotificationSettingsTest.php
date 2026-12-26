<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\User;
use App\Models\UserNotificationSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Kullanıcının KENDİ bildirim ayarları (/api/admin/me/*) — 23.09.2026.
 *
 *  - Telegram iki yoldan bağlanır: platform botu (kod → /start → webhook) ya da
 *    kendi botu (token → kod → getUpdates doğrulaması). Sohbet kimliği elle
 *    yazılamaz; kod tek kullanımlık ve süreli.
 *  - Kendi bot token'ı şifreli saklanır, hiçbir yanıtta dönmez.
 *  - Runner durumu yalnız kullanıcının kendi projelerinden hesaplanır.
 */
class UserNotificationSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_TOKEN = '123456:PLATFORMTOKENabcdefghijklmnopqrstuvw';

    private const OWN_TOKEN = '987654:OWNBOTTOKENabcdefghijklmnopqrstuvwxy';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'services.telegram.bot_token' => self::PLATFORM_TOKEN,
            'services.telegram.bot_username' => 'acrclaw_bot',
            'services.telegram.admin_chat_id' => '999',
            'services.telegram.webhook_secret' => 'gizli-webhook',
        ]);
    }

    private function user(string $role = 'user'): User
    {
        return User::factory()->create(['role' => $role]);
    }

    private function webhook(string $text, int $chatId = 4242)
    {
        return $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'gizli-webhook')
            ->postJson('/api/telegram/webhook', [
                'message' => ['chat' => ['id' => $chatId, 'type' => 'private'], 'from' => ['id' => $chatId, 'first_name' => 'Test'], 'text' => $text],
            ]);
    }

    private function codeFrom(string $deepLink): string
    {
        return substr($deepLink, strpos($deepLink, '?start=') + 7);
    }

    // ── Görüntüleme / güncelleme ─────────────────────────────────────────────

    public function test_varsayilanlar_doner(): void
    {
        $this->actingAs($this->user(), 'web')->getJson('/api/admin/me/notifications')
            ->assertOk()
            ->assertJsonPath('telegram.linked', false)
            ->assertJsonPath('telegram.platform_available', true)
            ->assertJsonPath('runner_watch.enabled', true)
            ->assertJsonPath('runner_watch.silent_minutes', 15)
            ->assertJsonPath('runner.state', 'never');
    }

    public function test_girissiz_erisilemez(): void
    {
        $this->getJson('/api/admin/me/notifications')->assertStatus(401);
    }

    public function test_bekci_ayari_guncellenir_ve_sinirlar_uygulanir(): void
    {
        $u = $this->user();

        $this->actingAs($u, 'web')->putJson('/api/admin/me/notifications', [
            'runner_watch_enabled' => false, 'runner_silent_minutes' => 45,
        ])->assertOk()->assertJsonPath('runner_watch.enabled', false)->assertJsonPath('runner_watch.silent_minutes', 45);

        $this->actingAs($u, 'web')->putJson('/api/admin/me/notifications', ['runner_silent_minutes' => 2])->assertStatus(422);
        $this->actingAs($u, 'web')->putJson('/api/admin/me/notifications', ['runner_silent_minutes' => 999])->assertStatus(422);
    }

    public function test_sohbet_kimligi_elle_yazilamaz(): void
    {
        $u = $this->user();

        $this->actingAs($u, 'web')->putJson('/api/admin/me/notifications', ['telegram_chat_id' => '999'])->assertOk();

        $this->assertNull($u->fresh()->notificationSettings?->telegram_chat_id);
    }

    // ── Platform botu ile bağlama ────────────────────────────────────────────

    public function test_platform_botuyla_kod_ve_baglanti_uretilir(): void
    {
        $res = $this->actingAs($this->user(), 'web')->postJson('/api/admin/me/telegram/link')->assertOk();

        $this->assertMatchesRegularExpression('#^https://t\.me/acrclaw_bot\?start=lnk[a-z0-9]{21}$#', $res->json('deep_link'));
    }

    public function test_platform_botu_yoksa_409(): void
    {
        config(['services.telegram.bot_token' => null]);

        $this->actingAs($this->user(), 'web')->postJson('/api/admin/me/telegram/link')->assertStatus(409);
    }

    public function test_webhook_start_kodu_sohbeti_baglar(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $u = $this->user();
        $code = $this->codeFrom($this->actingAs($u, 'web')->postJson('/api/admin/me/telegram/link')->json('deep_link'));

        $this->webhook("/start {$code}", 4242)->assertOk();

        $s = $u->fresh()->notificationSettings;
        $this->assertSame('4242', $s->telegram_chat_id);
        $this->assertNull($s->link_code, 'Kod tek kullanımlık');
        Http::assertSent(fn ($r) => (string) $r['chat_id'] === '4242' && str_contains($r['text'], 'bağlandı'));
        $this->assertSame(4242, (int) $s->telegram_user_id, 'bağı kuran kişi kayda geçer');

        // Aynı kod ikinci kez işe yaramaz (başka sohbet ele geçiremez)
        $this->webhook("/start {$code}", 5555)->assertOk();
        $this->assertSame('4242', $u->fresh()->notificationSettings->telegram_chat_id);
    }

    public function test_suresi_dolmus_kod_baglamaz(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $u = $this->user();
        $code = $this->codeFrom($this->actingAs($u, 'web')->postJson('/api/admin/me/telegram/link')->json('deep_link'));

        $this->travel(UserNotificationSetting::LINK_CODE_TTL_MINUTES + 1)->minutes();
        $this->webhook("/start {$code}")->assertOk();

        $this->assertNull($u->fresh()->notificationSettings->telegram_chat_id);
        Http::assertSent(fn ($r) => str_contains($r['text'], 'geçersiz'));
    }

    public function test_webhook_secretsiz_istek_reddedilir(): void
    {
        $this->postJson('/api/telegram/webhook', ['message' => ['chat' => ['id' => 1], 'text' => '/start x']])
            ->assertStatus(403);
    }

    public function test_sir_tanimsizsa_webhook_hicbir_seyi_baglamaz(): void
    {
        // Tek kapı (04.11.2026): sır yoksa güncelleme Telegram'dan geldiği kanıtlanamaz → 503, bağ kurulmaz
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $u = $this->user();
        $code = $this->codeFrom($this->actingAs($u, 'web')->postJson('/api/admin/me/telegram/link')->json('deep_link'));
        config(['services.telegram.webhook_secret' => null]);

        $this->postJson('/api/telegram/webhook', [
            'message' => ['chat' => ['id' => 4242, 'type' => 'private'], 'from' => ['id' => 4242], 'text' => "/start {$code}"],
        ])->assertStatus(503);

        $this->assertNull($u->fresh()->notificationSettings->telegram_chat_id);
        $this->assertNotNull($u->fresh()->notificationSettings->link_code, 'kod tüketilmedi');
        Http::assertNothingSent();
    }

    public function test_grup_sohbetinden_ya_da_baskasi_adina_kod_baglamaz(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $u = $this->user();
        $code = $this->codeFrom($this->actingAs($u, 'web')->postJson('/api/admin/me/telegram/link')->json('deep_link'));
        $send = fn (array $chat, array $from) => $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'gizli-webhook')
            ->postJson('/api/telegram/webhook', ['message' => ['chat' => $chat, 'from' => $from, 'text' => "/start {$code}"]])->assertOk();

        $send(['id' => -100500, 'type' => 'supergroup'], ['id' => 4242]);
        $send(['id' => -500, 'type' => 'group'], ['id' => 4242]);
        $send(['id' => 4242, 'type' => 'private'], ['id' => 5151]); // uydurma: kişi sohbetin kendisi değil
        $send(['id' => 4242], ['id' => 4242]);                     // tür yok

        $s = $u->fresh()->notificationSettings;
        $this->assertNull($s->telegram_chat_id);
        $this->assertNotNull($s->link_code, 'kod tüketilmedi; kişi özel sohbetten yeniden deneyebilir');
        Http::assertSent(fn ($r) => str_contains((string) $r['text'], 'özel mesajla'));
    }

    public function test_baglanti_kaldirilinca_kisi_de_silinir(): void
    {
        $u = $this->user();
        $s = $u->notificationSettings()->create([]);
        $s->bindChat('4242');
        $this->assertSame(4242, (int) $s->fresh()->telegram_user_id);

        $this->actingAs($u, 'web')->deleteJson('/api/admin/me/telegram')->assertOk();

        $this->assertNull($s->fresh()->telegram_chat_id);
        $this->assertNull($s->fresh()->telegram_user_id);
    }

    // ── Kendi botu ───────────────────────────────────────────────────────────

    public function test_gecersiz_bicimli_token_reddedilir_ve_telegrama_gidilmez(): void
    {
        Http::fake();

        $this->actingAs($this->user(), 'web')
            ->postJson('/api/admin/me/telegram/own-bot', ['bot_token' => 'abc/../../x'])
            ->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_telegramin_tanimadigi_token_reddedilir(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 401)]);

        $this->actingAs($this->user(), 'web')
            ->postJson('/api/admin/me/telegram/own-bot', ['bot_token' => self::OWN_TOKEN])
            ->assertStatus(422);
    }

    public function test_kendi_botu_kaydedilir_token_sifreli_ve_yanitta_yok(): void
    {
        Http::fake(['api.telegram.org/*/getMe' => Http::response(['ok' => true, 'result' => ['is_bot' => true, 'username' => 'benim_botum']])]);
        $u = $this->user();

        $res = $this->actingAs($u, 'web')
            ->postJson('/api/admin/me/telegram/own-bot', ['bot_token' => self::OWN_TOKEN])
            ->assertOk()
            ->assertJsonPath('bot_username', 'benim_botum');

        $this->assertStringStartsWith('https://t.me/benim_botum?start=lnk', $res->json('deep_link'));
        $this->assertStringNotContainsString(self::OWN_TOKEN, $res->getContent());

        $raw = DB::table('user_notification_settings')->where('user_id', $u->id)->value('telegram_bot_token');
        $this->assertNotEmpty($raw);
        $this->assertStringNotContainsString(self::OWN_TOKEN, $raw, 'Token veritabanında düz metin durmamalı');
        $this->assertSame(self::OWN_TOKEN, $u->fresh()->notificationSettings->telegram_bot_token);

        $show = $this->actingAs($u, 'web')->getJson('/api/admin/me/notifications');
        $this->assertStringNotContainsString(self::OWN_TOKEN, $show->getContent());
    }

    public function test_kendi_botunda_kod_dogrulanir_ve_sohbet_baglanir(): void
    {
        $u = $this->user();
        Http::fake(['api.telegram.org/*/getMe' => Http::response(['ok' => true, 'result' => ['is_bot' => true, 'username' => 'benim_botum']])]);
        $code = $this->codeFrom($this->actingAs($u, 'web')
            ->postJson('/api/admin/me/telegram/own-bot', ['bot_token' => self::OWN_TOKEN])->json('deep_link'));

        Http::fake([
            'api.telegram.org/bot'.self::OWN_TOKEN.'/getUpdates' => Http::response(['ok' => true, 'result' => [
                ['update_id' => random_int(1, PHP_INT_MAX), 'message' => ['chat' => ['id' => 111], 'text' => 'merhaba']],
                ['update_id' => 2, 'message' => ['chat' => ['id' => 31337, 'type' => 'private'], 'from' => ['id' => 31337], 'text' => "/start {$code}"]],
            ]]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => []]),
        ]);

        $this->actingAs($u, 'web')->postJson('/api/admin/me/telegram/own-bot/verify')
            ->assertOk()
            ->assertJsonPath('telegram.linked', true)
            ->assertJsonPath('telegram.mode', 'own');

        $this->assertSame('31337', $u->fresh()->notificationSettings->telegram_chat_id);
        $this->assertSame(31337, (int) $u->fresh()->notificationSettings->telegram_user_id);
    }

    public function test_kendi_botunda_telegram_cagrisi_surerken_kod_tuketilirse_baglanmaz(): void
    {
        // Astra (04.11.2026): kod Telegram çağrısından ÖNCE okunur; çağrı sürerken bağ kaldırılırsa eski kodla bağlanmamalı
        $u = $this->user();
        Http::fake(['api.telegram.org/*/getMe' => Http::response(['ok' => true, 'result' => ['is_bot' => true, 'username' => 'benim_botum']])]);
        $code = $this->codeFrom($this->actingAs($u, 'web')
            ->postJson('/api/admin/me/telegram/own-bot', ['bot_token' => self::OWN_TOKEN])->json('deep_link'));

        Http::fake(['api.telegram.org/*' => function () use ($u, $code) {
            $u->notificationSettings()->first()->unlinkTelegram(); // çağrı sürerken bağ kaldırıldı
            return Http::response(['ok' => true, 'result' => [
                ['update_id' => 2, 'message' => ['chat' => ['id' => 31337, 'type' => 'private'], 'from' => ['id' => 31337], 'text' => "/start {$code}"]],
            ]]);
        }]);

        $this->actingAs($u, 'web')->postJson('/api/admin/me/telegram/own-bot/verify')->assertStatus(422);
        $this->assertNull($u->fresh()->notificationSettings->telegram_chat_id);
    }

    public function test_kendi_botunda_grup_sohbeti_baglanmaz(): void
    {
        $u = $this->user();
        Http::fake(['api.telegram.org/*/getMe' => Http::response(['ok' => true, 'result' => ['is_bot' => true, 'username' => 'benim_botum']])]);
        $code = $this->codeFrom($this->actingAs($u, 'web')
            ->postJson('/api/admin/me/telegram/own-bot', ['bot_token' => self::OWN_TOKEN])->json('deep_link'));

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => [
            ['update_id' => 2, 'message' => ['chat' => ['id' => -100777, 'type' => 'supergroup'], 'from' => ['id' => 31337], 'text' => "/start {$code}"]],
        ]])]);

        $this->actingAs($u, 'web')->postJson('/api/admin/me/telegram/own-bot/verify')->assertStatus(422);
        $this->assertNull($u->fresh()->notificationSettings->telegram_chat_id);
    }

    public function test_kod_botta_yoksa_baglanmaz(): void
    {
        $u = $this->user();
        Http::fake(['api.telegram.org/*/getMe' => Http::response(['ok' => true, 'result' => ['is_bot' => true, 'username' => 'benim_botum']])]);
        $this->actingAs($u, 'web')->postJson('/api/admin/me/telegram/own-bot', ['bot_token' => self::OWN_TOKEN]);

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => [
            ['update_id' => random_int(1, PHP_INT_MAX), 'message' => ['chat' => ['id' => 111], 'text' => '/start lnkbaskabirkod00000000000']],
        ]])]);

        $this->actingAs($u, 'web')->postJson('/api/admin/me/telegram/own-bot/verify')->assertStatus(422);
        $this->assertNull($u->fresh()->notificationSettings->telegram_chat_id);
    }

    public function test_webhooklu_botta_anlasilir_hata(): void
    {
        $u = $this->user();
        Http::fake(['api.telegram.org/*/getMe' => Http::response(['ok' => true, 'result' => ['is_bot' => true, 'username' => 'benim_botum']])]);
        $this->actingAs($u, 'web')->postJson('/api/admin/me/telegram/own-bot', ['bot_token' => self::OWN_TOKEN]);

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Conflict'], 409)]);

        $this->actingAs($u, 'web')->postJson('/api/admin/me/telegram/own-bot/verify')
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Botunuzun mesajları okunamadı. Botta bir webhook tanımlıysa kaldırın ya da bu iş için ayrı bir bot açın.']);
    }

    public function test_platform_webhooku_kendi_botu_modundaki_kodu_baglamaz(): void
    {
        $u = $this->user();
        Http::fake(['api.telegram.org/*/getMe' => Http::response(['ok' => true, 'result' => ['is_bot' => true, 'username' => 'benim_botum']])]);
        $code = $this->codeFrom($this->actingAs($u, 'web')
            ->postJson('/api/admin/me/telegram/own-bot', ['bot_token' => self::OWN_TOKEN])->json('deep_link'));

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $this->webhook("/start {$code}", 777)->assertOk();

        $this->assertNull($u->fresh()->notificationSettings->telegram_chat_id);
    }

    // ── Bağ kaldırma / deneme ────────────────────────────────────────────────

    public function test_bag_kaldirma_token_dahil_her_seyi_siler(): void
    {
        $u = $this->user();
        $s = $u->notificationSettings()->create([]);
        $s->forceFill(['telegram_bot_token' => self::OWN_TOKEN, 'telegram_bot_username' => 'b'])->save();
        $s->bindChat('1');

        $this->actingAs($u, 'web')->deleteJson('/api/admin/me/telegram')->assertOk()->assertJsonPath('telegram.linked', false);

        $row = DB::table('user_notification_settings')->where('user_id', $u->id)->first();
        $this->assertNull($row->telegram_chat_id);
        $this->assertNull($row->telegram_bot_token);
    }

    public function test_deneme_mesaji_kullanicinin_sohbetine_gider(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $u = $this->user();
        $u->notificationSettings()->create([])->bindChat('4242');

        $this->actingAs($u, 'web')->postJson('/api/admin/me/telegram/test')->assertOk();

        Http::assertSent(fn ($r) => str_contains($r->url(), '/bot'.self::PLATFORM_TOKEN.'/sendMessage') && $r['chat_id'] === '4242');
    }

    public function test_bagli_degilken_deneme_422(): void
    {
        $this->actingAs($this->user(), 'web')->postJson('/api/admin/me/telegram/test')->assertStatus(422);
    }

    public function test_cozulemeyen_token_sayfayi_ve_bekciyi_cokertmez(): void
    {
        // APP_KEY değişmiş gibi: şifreli sütunda çözülemeyen bir değer
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $u = $this->user();
        $u->notificationSettings()->create([])->bindChat('4242');
        DB::table('user_notification_settings')->where('user_id', $u->id)
            ->update(['telegram_bot_token' => 'eyJpdiI6ImJvenVrIn0=']);
        $p = Project::create(['name' => 'P', 'created_by' => $u->id]);
        DB::table('projects')->where('id', $p->id)->update(['runner_last_seen_at' => now()->subMinutes(40)]);
        $p->todos()->create(['title' => 'iş', 'status' => 'open', 'priority' => 'medium', 'approved' => true]);

        $this->actingAs($u, 'web')->getJson('/api/admin/me/notifications')
            ->assertOk()
            ->assertJsonPath('telegram.mode', 'own');

        $this->artisan('runner:watchdog')->assertSuccessful();

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/bot'.self::PLATFORM_TOKEN.'/'));
    }

    // ── Runner durumu ────────────────────────────────────────────────────────

    public function test_runner_durumu_yalniz_kendi_projelerinden(): void
    {
        $ben = $this->user();
        $o = $this->user();
        $benim = Project::create(['name' => 'Benim', 'created_by' => $ben->id]);
        $onun = Project::create(['name' => 'Onun', 'created_by' => $o->id]);
        DB::table('projects')->where('id', $benim->id)->update(['runner_last_seen_at' => now()->subMinutes(40)]);
        DB::table('projects')->where('id', $onun->id)->update(['runner_last_seen_at' => now()->subMinute()]);
        $benim->todos()->create(['title' => 'iş', 'status' => 'open', 'priority' => 'medium', 'approved' => true]);

        $res = $this->actingAs($ben, 'web')->getJson('/api/admin/me/notifications')->assertOk();

        $res->assertJsonPath('runner.state', 'silent')
            ->assertJsonPath('runner.pending', 1)
            ->assertJsonCount(1, 'runner.projects')
            ->assertJsonPath('runner.projects.0.name', 'Benim');
        $this->assertStringNotContainsString('Onun', $res->getContent());
    }

    public function test_runner_durumu_canli(): void
    {
        $u = $this->user();
        $p = Project::create(['name' => 'P', 'created_by' => $u->id]);
        DB::table('projects')->where('id', $p->id)->update(['runner_last_seen_at' => now()->subMinutes(3)]);

        $this->actingAs($u, 'web')->getJson('/api/admin/me/notifications')->assertJsonPath('runner.state', 'online');
    }

    // ── Portal karar cevabı sahibine gider ───────────────────────────────────

    public function test_portal_karar_cevabi_sahibine_bildirilir_yoneticiye_degil(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $this->user('admin');
        $owner = $this->user();
        $owner->notificationSettings()->create([])->bindChat('8080');
        $p = Project::create(['name' => 'Sahipli', 'created_by' => $owner->id]);
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);
        $t = $p->todos()->create([
            'title' => 'Karar işi', 'status' => 'decision', 'priority' => 'medium',
            'portal_id' => $portal->id, 'approved' => true,
            'decision_question' => 'Hangisi?', 'decision_session_id' => '11111111-2222-3333-4444-555555555555',
        ]);

        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$t->id}/decision", ['answer' => 'Birincisi', 'decision_version' => $t->fresh()->decision_version])
            ->assertOk();

        Http::assertSent(fn ($r) => $r['chat_id'] === '8080' && str_contains($r['text'], 'Karar verildi'));
        Http::assertNotSent(fn ($r) => ($r['chat_id'] ?? null) === '999');
    }
}
