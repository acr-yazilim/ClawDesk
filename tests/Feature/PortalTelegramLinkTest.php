<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Müşteri portalının Telegram'ı TEK KULLANIMLIK KODLA bağlanır (23.09.2026).
 *
 * Eskiden portal sayfasında (kimliksiz) ve panelde sohbet kimliği elle
 * yazılıyordu: portal bağlantısını bilen biri bildirimleri başka bir sohbete
 * (ör. platform yöneticisininkine) yönlendirebiliyordu. Artık:
 *  - portal kod üretir → müşteri /start <kod> ile botu başlatır → webhook bağlar;
 *  - sohbet kimliği hiçbir uçtan yazılamaz ve hiçbir yanıtta dönmez;
 *  - proje sahibi bağı kaldırabilir, kuramaz.
 */
class PortalTelegramLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        config([
            'services.telegram.bot_token' => '123456:PLATFORMTOKENabcdefghijklmnopqrstuvw',
            'services.telegram.bot_username' => 'acrclaw_bot',
            'services.telegram.admin_chat_id' => '999',
            'services.telegram.webhook_secret' => 'gizli-webhook',
        ]);
    }

    private function portal(?User $owner = null): ClientPortal
    {
        $p = Project::create(['name' => 'Portal Projesi', 'created_by' => $owner?->id]);

        return ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);
    }

    private function base(ClientPortal $portal): string
    {
        return "/api/portal/{$portal->project->client_key}/p/{$portal->token}";
    }

    private function webhook(string $text, int $chatId = 4242)
    {
        return $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'gizli-webhook')
            ->postJson('/api/telegram/webhook', [
                'message' => ['chat' => ['id' => $chatId, 'type' => 'private'], 'from' => ['id' => $chatId, 'first_name' => 'Müşteri'], 'text' => $text],
            ]);
    }

    private function codeFor(ClientPortal $portal): string
    {
        $link = $this->postJson($this->base($portal).'/telegram/link')->assertOk()->json('deep_link');
        $this->assertMatchesRegularExpression('#^https://t\.me/acrclaw_bot\?start=plk[a-z0-9]{21}$#', $link);

        return substr($link, strpos($link, '?start=') + 7);
    }

    // ── Kodla bağlama ────────────────────────────────────────────────────────

    public function test_kod_ile_portal_sohbeti_baglanir(): void
    {
        $portal = $this->portal();
        $code = $this->codeFor($portal);

        $this->webhook("/start {$code}", 4242)->assertOk();

        $this->assertSame('4242', $portal->fresh()->telegram_chat_id);
        $this->assertNull($portal->fresh()->link_code, 'kod tek kullanımlık');
        Http::assertSent(fn ($r) => (string) $r['chat_id'] === '4242' && str_contains($r['text'], 'Portal bildirimleri'));

        $this->webhook("/start {$code}", 5555)->assertOk();
        $this->assertSame('4242', $portal->fresh()->telegram_chat_id, 'aynı kod başka sohbeti bağlayamaz');
    }

    public function test_portal_grup_sohbetine_baglanmaz_ve_bagi_kuran_kisi_kayda_gecer(): void
    {
        // Aydın, 04.11.2026: "her portal için ayrı telegram hesabı olacak" → yalnız özel sohbet, bağlayan kişi saklanır
        $portal = $this->portal();
        $code = $this->codeFor($portal);

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'gizli-webhook')->postJson('/api/telegram/webhook', [
            'message' => ['chat' => ['id' => -100900, 'type' => 'supergroup'], 'from' => ['id' => 4242], 'text' => "/start {$code}"],
        ])->assertOk();
        $this->assertNull($portal->fresh()->telegram_chat_id);

        $this->webhook("/start {$code}", 4242)->assertOk();
        $this->assertSame('4242', $portal->fresh()->telegram_chat_id);
        $this->assertSame(4242, (int) $portal->fresh()->telegram_user_id);
        $this->assertArrayNotHasKey('telegram_user_id', $portal->fresh()->toArray(), 'kişi kimliği yanıtlara sızmaz');
    }

    public function test_kapali_portalin_kodu_baglamaz(): void
    {
        $portal = $this->portal();
        $code = $this->codeFor($portal);
        $portal->update(['is_active' => false]);

        $this->webhook("/start {$code}", 4242)->assertOk();

        $this->assertNull($portal->fresh()->telegram_chat_id);
    }

    public function test_suresi_dolmus_kod_baglamaz(): void
    {
        $portal = $this->portal();
        $code = $this->codeFor($portal);

        $this->travel(16)->minutes();
        $this->webhook("/start {$code}")->assertOk();

        $this->assertNull($portal->fresh()->telegram_chat_id);
    }

    public function test_pasif_portal_baglanmaz(): void
    {
        $portal = $this->portal();
        $code = $this->codeFor($portal);
        $portal->update(['is_active' => false]);

        $this->webhook("/start {$code}")->assertOk();

        $this->assertNull($portal->fresh()->telegram_chat_id);
    }

    public function test_bot_yapilandirilmamissa_409(): void
    {
        config(['services.telegram.bot_username' => null]);

        $this->postJson($this->base($this->portal()).'/telegram/link')->assertStatus(409);
    }

    public function test_yanlis_token_404(): void
    {
        $portal = $this->portal();

        $this->postJson("/api/portal/{$portal->project->client_key}/p/ppk_yok/telegram/link")->assertNotFound();
    }

    // ── Elle yazma kapalı ────────────────────────────────────────────────────

    public function test_portaldan_sohbet_kimligi_elle_yazilamaz(): void
    {
        $portal = $this->portal();

        $res = $this->postJson($this->base($portal).'/telegram', ['telegram_chat_id' => '999']);

        $this->assertContains($res->status(), [404, 405]);
        $this->assertNull($portal->fresh()->telegram_chat_id);
    }

    public function test_panelden_sohbet_kimligi_elle_yazilamaz(): void
    {
        $owner = User::factory()->create();
        $portal = $this->portal($owner);

        $this->actingAs($owner, 'web')
            ->putJson("/api/admin/portals/{$portal->id}", ['name' => 'Yeni ad', 'telegram_chat_id' => '999'])
            ->assertOk();

        $this->assertSame('Yeni ad', $portal->fresh()->name);
        $this->assertNull($portal->fresh()->telegram_chat_id);
    }

    public function test_toplu_atama_sohbet_kimligini_yazmaz(): void
    {
        $p = Project::create(['name' => 'X']);
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'M', 'telegram_chat_id' => '999']);

        $this->assertNull($portal->fresh()->telegram_chat_id);
    }

    public function test_yanitlarda_sohbet_kimligi_ve_kod_donmez(): void
    {
        $portal = $this->portal();
        $this->codeFor($portal);
        $portal->bindChat('4242');

        $res = $this->getJson($this->base($portal))->assertOk();

        $res->assertJsonPath('portal.telegram_linked', true);
        $this->assertArrayNotHasKey('telegram_chat_id', $res->json('portal'));
        $this->assertArrayNotHasKey('link_code', $res->json('portal'));
        $this->assertStringNotContainsString('4242', $res->getContent());
    }

    // ── Bağ kaldırma ─────────────────────────────────────────────────────────

    public function test_musteri_portaldan_bagi_kaldirir(): void
    {
        $portal = $this->portal();
        $portal->bindChat('4242');

        $this->deleteJson($this->base($portal).'/telegram')->assertOk()->assertJsonPath('portal.telegram_linked', false);

        $this->assertNull($portal->fresh()->telegram_chat_id);
    }

    public function test_sahip_paneldan_bagi_kaldirir_yabanci_kaldiramaz(): void
    {
        $owner = User::factory()->create();
        $portal = $this->portal($owner);
        $portal->bindChat('4242');

        $this->actingAs(User::factory()->create(), 'web')
            ->deleteJson("/api/admin/portals/{$portal->id}/telegram")
            ->assertNotFound();
        $this->assertSame('4242', $portal->fresh()->telegram_chat_id);

        $this->actingAs($owner, 'web')
            ->deleteJson("/api/admin/portals/{$portal->id}/telegram")
            ->assertOk();
        $this->assertNull($portal->fresh()->telegram_chat_id);
    }

    // ── Bot yanıtı ───────────────────────────────────────────────────────────

    public function test_kodsuz_mesaja_sohbet_kimligi_yazilmaz(): void
    {
        $this->webhook('merhaba', 4242)->assertOk();

        Http::assertSent(fn ($r) => str_contains($r['text'], "Telegram'ı bağla") && ! str_contains($r['text'], '4242'));
    }
}
