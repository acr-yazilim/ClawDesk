<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Portal güvenlik düzeltmeleri (26.10.2026, portal widget işinin 1. adımı).
 *
 * 1. Portal silinince işlerinin portal_id'si NULL olur (nullOnDelete) ve onay kapısı portal_id NULL işi güvenilir sayar.
 *    Onaysız müşteri talebi runner'a açılmasın diye silmeden önce kapatılır (ClientPortal::deleting).
 * 2. Portal yanıtı yalnız sayfanın kullandığı alanları taşır; iç alanlar müşteriye gitmez.
 * 3. Yeni portal talebinde proje sahibine Telegram haberi gider; girdiler doğrulanır (geçersiz öncelik 500 değil 422).
 */
class PortalGuvenlikTest extends TestCase
{
    use RefreshDatabase;

    /** AI onay modunda proje: onay kapısı "approved VEYA portal_id NULL" kuralıyla çalışır. */
    private function proje(?User $sahip = null): Project
    {
        return Project::create(['name' => 'Müşteri sitesi', 'created_by' => $sahip?->id, 'requires_approval' => true, 'human_approval' => false]);
    }

    private function portalIsi(Project $p, ClientPortal $portal, bool $onayli, string $durum = 'open'): Todo
    {
        return $p->todos()->create(['title' => $onayli ? 'Onaylı talep' : 'Onaysız talep', 'status' => $durum,
            'priority' => 'medium', 'portal_id' => $portal->id, 'approved' => $onayli]);
    }

    /** Runner'ın ?status=open ile gördüğü işler (onay kapısından geçenler). */
    private function runnerGorur(Project $p): array
    {
        return array_column($this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos?status=open')->assertOk()->json('todos'), 'id');
    }

    public function test_panelden_silinen_portalin_onaysiz_talebi_kapanir_ve_runnera_gecmez(): void
    {
        $sahip = User::factory()->subscribed()->create(['role' => 'user']);
        $p = $this->proje($sahip);
        $portal = $p->portals()->create(['name' => 'Müşteri']);
        $onaysiz = $this->portalIsi($p, $portal, false);
        $karar = $this->portalIsi($p, $portal, false, 'decision');
        $onayli = $this->portalIsi($p, $portal, true);
        $bitmis = $this->portalIsi($p, $portal, false, 'closed');
        $sahibinIsi = $p->todos()->create(['title' => 'Sahibin işi', 'status' => 'open', 'priority' => 'medium', 'approved' => false]);

        $this->assertSame([$onayli->id, $sahibinIsi->id], $this->sirali($this->runnerGorur($p)), 'silmeden önce onaysız portal talebi görünmez');

        $this->actingAs($sahip, 'web')->deleteJson('/api/admin/portals/' . $portal->id)->assertOk();

        foreach ([$onaysiz, $karar] as $is) {
            $is->refresh();
            $this->assertSame(['closed', false, null], [$is->status, $is->approved, $is->portal_id]);
            $this->assertNotNull($is->completed_at, 'bitiş damgası Eloquent kuralıyla dolar');
            $this->assertSame('Portal silindi; onaylanmamış bu talep kapatıldı.', $is->comments()->sole()->body);
        }
        $this->assertSame(['open', true], [$onayli->fresh()->status, $onayli->fresh()->approved], 'onaylı talep sürer');
        $this->assertSame(0, $bitmis->fresh()->comments()->count(), 'bitmiş işe dokunulmaz');
        $this->assertSame([$onayli->id, $sahibinIsi->id], $this->sirali($this->runnerGorur($p)), 'silindikten sonra da onaysız talep runner\'a geçmez');
    }

    public function test_dev_api_ile_silinen_portalda_da_ayni_kural_gecer(): void
    {
        $p = $this->proje();
        $portal = $p->portals()->create(['name' => 'Otomatik']);
        $onaysiz = $this->portalIsi($p, $portal, false);

        $this->withHeader('X-API-Key', $p->api_key)->deleteJson('/api/dev/portals/' . $portal->id)->assertOk();

        $this->assertSame('closed', $onaysiz->fresh()->status);
        $this->assertNotContains($onaysiz->id, $this->runnerGorur($p));
    }

    public function test_portal_yaniti_ic_alanlari_tasimaz(): void
    {
        $p = $this->proje();
        $portal = $p->portals()->create(['name' => 'Müşteri']);
        $is = $this->portalIsi($p, $portal, false);
        $is->forceFill(['assigned_agent' => 'developer', 'admin_note' => 'İç not', 'decision_session_id' => 'oturum-1'])->save();
        $is->comments()->create(['body' => 'Plan hazır', 'author' => 'designer']);

        $yanit = $this->getJson("/api/portal/{$p->client_key}/p/{$portal->token}")->assertOk()->json();

        $this->assertSame(['id', 'name', 'telegram_linked'], array_keys($yanit['portal']), 'portal anahtarı ve onay ayarı dönmez');
        $this->assertSame(['id', 'title', 'description', 'status', 'priority', 'created_at', 'completed_at', 'decision_question',
            'decision_options', 'decision_answer', 'decision_requested_at', 'decision_answered_at', 'decision_version',
            'image_count', 'decision_target', 'decision_images', 'comments', 'work_seconds', 'estimate'], array_keys($yanit['todos'][0]));
        $this->assertSame(['id', 'body', 'author', 'created_at'], array_keys($yanit['todos'][0]['comments'][0]));
        $govde = json_encode($yanit, JSON_UNESCAPED_UNICODE);
        foreach (['developer', 'İç not', 'oturum-1', $portal->token, $p->api_key] as $gizli) {
            $this->assertStringNotContainsString($gizli, $govde);
        }
    }

    public function test_yeni_portal_talebi_sahibe_haber_verir_ve_girdiyi_dogrular(): void
    {
        Http::fake();
        config(['services.telegram.bot_token' => '123456:' . str_repeat('A', 35), 'services.telegram.admin_chat_id' => '111']);
        User::factory()->create(['role' => 'admin']);
        $p = $this->proje(); // sahipsiz eski proje: haber yönetici sohbetine gider (UserNotifier kuralı)
        $portal = $p->portals()->create(['name' => 'Ayşe <Hanım>']);
        $adres = "/api/portal/{$p->client_key}/p/{$portal->token}/todos";

        $yanit = $this->postJson($adres, ['description' => 'Ana sayfaya kampanya bandı ekleyin', 'priority' => 'high'])->assertCreated()->json('todo');

        $this->assertSame(['open', false], [Todo::find($yanit['id'])->status, Todo::find($yanit['id'])->approved], 'portal talebi onay bekler');
        $this->assertArrayNotHasKey('approved', $yanit);
        Http::assertSent(fn ($istek) => str_contains($istek->url(), '/sendMessage') && $istek['chat_id'] === '111'
            && str_contains($istek['text'], 'Yeni portal talebi') && str_contains($istek['text'], 'Ayşe &lt;Hanım&gt;')
            && str_contains($istek['text'], 'Ana sayfaya kampanya bandı ekleyin'));

        $this->postJson($adres, ['description' => 'x', 'priority' => 'acil'])->assertStatus(422);
        $this->postJson($adres, ['description' => str_repeat('a', 20001)])->assertStatus(422);
        $this->assertSame(1, $p->todos()->count(), 'geçersiz girdi kayıt açmaz');
    }

    public function test_telegram_gonderimi_basarisiz_olsa_da_talep_kaydedilir(): void
    {
        Http::fake(fn () => throw new \RuntimeException('ağ yok'));
        config(['services.telegram.bot_token' => '123456:' . str_repeat('A', 35), 'services.telegram.admin_chat_id' => '111']);
        User::factory()->create(['role' => 'admin']);
        $p = $this->proje();
        $portal = $p->portals()->create(['name' => 'Müşteri']);

        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos", ['description' => 'Logo büyüsün'])->assertCreated();
        $this->assertSame(1, $p->todos()->count());
    }

    private function sirali(array $idler): array
    {
        sort($idler);

        return $idler;
    }
}
