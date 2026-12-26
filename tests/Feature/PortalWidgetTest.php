<?php

namespace Tests\Feature;

use App\Models\AiKey;
use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Gömülebilir müşteri portalı (docs/PORTAL-WIDGET.md, 26.10.2026; Aydın: "farklı siteler eklenebilir bir widget; ACR
 * Widget portal tests: MCP creation, allowed origins, CSP frame-ancestors.
 *
 * Sözleşme: create_portal yalnız portals.write yetkisiyle ve yalnız sahibin projesinde açar; kurallar sabittir (talepler
 * yalnız sahibin onayıyla, ajan yorumu müşteriye gitmez); external_ref tekrarı ikinci portal açmaz. /embed sayfası yalnız
 * izinli kökenlerin çerçevesinde açılır; öteki sayfalarda X-Frame-Options SAMEORIGIN sürer.
 */
class PortalWidgetTest extends TestCase
{
    use RefreshDatabase;

    private int $rpc = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 1]]));
        config(['mcp_ai.enabled' => true, 'app.url' => 'https://claw.test']);
    }

    private function sahip(): User
    {
        return User::factory()->subscribed()->create(['role' => 'user']);
    }

    private function proje(User $sahip, string $ad = 'Müşteri sitesi'): Project
    {
        return Project::create(['name' => $ad, 'created_by' => $sahip->id, 'api_key' => Str::random(64), 'client_key' => Str::random(32),
            'requires_approval' => true, 'human_approval' => false]);
    }

    private function anahtar(User $u, array $yetkiler = ['read', 'portals.write'], ?array $projeler = null): string
    {
        return AiKey::issue($u, 'Merkez', $yetkiler, $projeler)[1];
    }

    /**
     * tools/call → [hata mı, yapılandırılmış çıktı ya da metin]. Yetkinin dışındaki araç listede yoktur: çağrısı JSON-RPC
     * hatası döner (HTTP 400); o da hata sayılır.
     */
    private function arac(string $anahtar, string $arac, array $girdi = []): array
    {
        $yanit = $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => ++$this->rpc, 'method' => 'tools/call',
            'params' => ['name' => $arac, 'arguments' => (object) $girdi]], ['Accept' => 'application/json, text/event-stream', 'Authorization' => "Bearer {$anahtar}"]);
        if ($yanit->status() === 400 && $yanit->json('error') !== null) {
            return [true, $yanit->json('error.message')];
        }
        $r = $yanit->assertOk()->json('result');

        return [(bool) ($r['isError'] ?? false), $r['structuredContent'] ?? ($r['content'][0]['text'] ?? null)];
    }

    private function araclar(string $anahtar): array
    {
        return array_column($this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => ++$this->rpc, 'method' => 'tools/list', 'params' => (object) []],
            ['Accept' => 'application/json, text/event-stream', 'Authorization' => "Bearer {$anahtar}"])->assertOk()->json('result.tools'), 'name');
    }

    private function portalAc(string $anahtar, Project $p, array $ek = []): array
    {
        return $this->arac($anahtar, 'create_portal', $ek + ['project_id' => $p->id, 'name' => 'Örnek Kafe', 'allowed_origins' => ['https://example.com']]);
    }

    public function test_anahtar_karti_sahibi_ve_yetkileri_verir_anahtari_vermez(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        [$k, $duz] = AiKey::issue($u, 'Merkez', ['read', 'portals.write'], [$p->id], now()->addDays(30));

        [$hata, $kart] = $this->arac($duz, 'key_info');

        $this->assertFalse($hata);
        $this->assertSame([$u->id, $u->name], [$kart['kisi']['id'], $kart['kisi']['ad']]);
        $this->assertSame([['read', 'portals.write'], [$p->id]], [$kart['anahtar']['yetkiler'], $kart['anahtar']['projeler']]);
        $this->assertNotNull($kart['anahtar']['bitis_utc']);
        $this->assertStringNotContainsString($duz, json_encode($kart));
        $this->assertStringNotContainsString($u->email, json_encode($kart));
    }

    public function test_portal_acmak_portals_write_yetkisi_ister(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        $okur = $this->anahtar($u, ['read']);

        $this->assertContains('list_portals', $this->araclar($okur));
        $this->assertNotContains('create_portal', $this->araclar($okur));
        $this->assertNotContains('close_portal', $this->araclar($okur));
        [$hata] = $this->portalAc($okur, $p);
        $this->assertTrue($hata);
        $this->assertSame(0, ClientPortal::count());
        $this->assertArrayHasKey('portals.write', AiKey::SCOPES, 'panel yetki listesini buradan okur');
    }

    public function test_acilan_portal_sabit_kurallarla_doger_ve_baglantilari_doner(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);

        [$hata, $cikti] = $this->portalAc($this->anahtar($u), $p, ['external_ref' => 'merkez:musteri_projesi:12', 'human_approval' => false]);

        $this->assertFalse($hata, json_encode($cikti, JSON_UNESCAPED_UNICODE));
        $portal = ClientPortal::sole();
        $this->assertSame([true, false, 'mcp', 'merkez:musteri_projesi:12', ['https://example.com'], true],
            [$portal->human_approval, $portal->show_comments, $portal->created_via, $portal->external_ref, $portal->allowed_origins, $portal->is_active],
            'insan onayı ve yorumsuzluk çağıranın elinde değil');
        $this->assertSame("https://claw.test/portal/{$p->client_key}/p/{$portal->token}", $cikti['portal_url']);
        $this->assertSame("https://claw.test/embed/portal/{$p->client_key}/{$portal->token}", $cikti['embed_url']);
        $this->assertTrue($cikti['new']);
        $this->assertStringNotContainsString($portal->token, json_encode(\App\Models\AiAuditLog::all()), 'denetim kaydına bağlantı yazılmaz');
    }

    public function test_ayni_external_ref_ikinci_portal_acmaz(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        $anahtar = $this->anahtar($u);

        [, $ilk] = $this->portalAc($anahtar, $p, ['external_ref' => 'ref-1']);
        [$h2, $ikinci] = $this->portalAc($anahtar, $p, ['external_ref' => 'ref-1', 'name' => 'Başka ad', 'allowed_origins' => ['https://baska.site']]);
        $this->assertFalse($h2, json_encode($ikinci, JSON_UNESCAPED_UNICODE));
        [, $ucuncu] = $this->portalAc($anahtar, $p, ['external_ref' => 'ref-2']);

        $this->assertSame([$ilk['portal_id'], false, 'Örnek Kafe', ['https://example.com']], [$ikinci['portal_id'], $ikinci['new'], $ikinci['name'], $ikinci['allowed_origins']], 'var olan portal değişmeden döner');
        $this->assertSame($ilk['embed_url'], $ikinci['embed_url']);
        $this->assertNotSame($ilk['portal_id'], $ucuncu['portal_id']);
        $this->assertSame(2, ClientPortal::count());
    }

    public function test_sahibine_bildirimi_kapali_portal_talepte_ve_kararda_telegram_gondermez(): void
    {
        // Aydın 27.10.2026: merkezin deneme hesaplarından yazılan taleplerde Telegram bildirimi gelmesin.
        config(['services.telegram.bot_token' => '123456:' . str_repeat('A', 35), 'services.telegram.admin_chat_id' => '111']);
        $u = User::factory()->subscribed()->create(['role' => 'admin']); // sahibin kanalı: yönetici sohbeti
        $p = $this->proje($u);
        $anahtar = $this->anahtar($u);

        [, $sessiz] = $this->portalAc($anahtar, $p, ['external_ref' => 'acr:mp:1:1', 'notify_owner' => false]);
        [, $acik] = $this->portalAc($anahtar, $p, ['external_ref' => 'acr:mp:2:1']);
        [, $tekrar] = $this->portalAc($anahtar, $p, ['external_ref' => 'acr:mp:1:1', 'notify_owner' => true]);
        $this->assertSame([false, true, false], [$sessiz['notify_owner'], $acik['notify_owner'], $tekrar['notify_owner']],
            'varsayılan açık; aynı kayıtla dönen portalın ayarı değişmez');
        [, $liste] = $this->arac($anahtar, 'list_portals', ['project_id' => $p->id]);
        $this->assertSame([false, true], array_column($liste['portals'], 'notify_owner'));
        [$hata] = $this->portalAc($anahtar, $p, ['external_ref' => 'acr:mp:3:1', 'notify_owner' => 'belki']);
        $this->assertTrue($hata, 'notify_owner yalnız doğru/yanlış');

        $sessizPortal = ClientPortal::findOrFail($sessiz['portal_id']);
        $this->postJson("/api/portal/{$p->client_key}/p/{$sessizPortal->token}/todos", ['description' => 'Deneme talebi'])->assertCreated();
        $karar = $p->todos()->create(['title' => 'Renk?', 'description' => 'Renk?', 'status' => 'decision', 'priority' => 'medium',
            'portal_id' => $sessizPortal->id, 'approved' => true]);
        $this->postJson("/api/portal/{$p->client_key}/p/{$sessizPortal->token}/todos/{$karar->id}/decision", ['answer' => 'Mavi', 'decision_version' => $karar->fresh()->decision_version])->assertOk();
        $this->assertSame('Mavi', $karar->fresh()->decision_answer);
        Http::assertNotSent(fn ($istek) => str_contains($istek->url(), '/sendMessage'));

        $acikPortal = ClientPortal::findOrFail($acik['portal_id']);
        $this->postJson("/api/portal/{$p->client_key}/p/{$acikPortal->token}/todos", ['description' => 'Gerçek talep'])->assertCreated();
        Http::assertSent(fn ($istek) => str_contains($istek->url(), '/sendMessage') && $istek['chat_id'] === '111'
            && str_contains($istek['text'], 'Yeni portal talebi'));
    }

    public function test_baskasinin_projesinde_ya_da_anahtarin_sinirli_projesi_disinda_acilmaz(): void
    {
        $u = $this->sahip();
        $baskasi = $this->proje($this->sahip(), 'Başkasının');
        $kendi = $this->proje($u);
        $ikinci = $this->proje($u, 'İkinci');

        [$hata1] = $this->portalAc($this->anahtar($u), $baskasi);
        [$hata2] = $this->portalAc($this->anahtar($u, ['read', 'portals.write'], [$kendi->id]), $ikinci);

        $this->assertTrue($hata1);
        $this->assertTrue($hata2);
        $this->assertSame(0, ClientPortal::count());
    }

    public function test_gecersiz_koken_reddedilir(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        $anahtar = $this->anahtar($u);

        foreach ([['http://example.com'], ['https://example.com/'], ['https://example.com/musteri'], ['javascript:alert(1)'], ['*'],
                  ['https://*.example.com'], ["https://example.com 'unsafe-inline'"], [], array_fill(0, 6, 'https://example.com')] as $kokenler) {
            [$hata] = $this->portalAc($anahtar, $p, ['allowed_origins' => $kokenler]);
            $this->assertTrue($hata, json_encode($kokenler));
        }
        $this->assertSame(0, ClientPortal::count());
        foreach (['https://example.com', 'https://alt.example.com:8443', 'http://localhost:8131', 'http://127.0.0.1'] as $iyi) {
            $this->assertTrue(ClientPortal::kokenGecerliMi($iyi), $iyi);
        }
    }

    public function test_liste_baglanti_vermez_ve_onay_bekleyenleri_sayar(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        $anahtar = $this->anahtar($u);
        [, $cikti] = $this->portalAc($anahtar, $p, ['external_ref' => 'ref-1']);
        $portal = ClientPortal::sole();
        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos", ['description' => 'Menüye tatlı ekleyin'])->assertCreated();

        [$hata, $liste] = $this->arac($this->anahtar($u, ['read']), 'list_portals', ['project_id' => $p->id]);

        $this->assertFalse($hata);
        $this->assertSame([1, 1, 'ref-1', 'mcp'], [$liste['portals'][0]['requests'], $liste['portals'][0]['waiting_approval'], $liste['portals'][0]['external_ref'], $liste['portals'][0]['created_via']]);
        $govde = json_encode($liste);
        $this->assertStringNotContainsString($portal->token, $govde);
        $this->assertStringNotContainsString($p->client_key, $govde);
        $this->assertStringNotContainsString('embed_url', $govde);
    }

    public function test_kapatilan_portal_acilmaz_ve_ayni_ref_ile_yeniden_acilmaz(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        $anahtar = $this->anahtar($u);
        [, $cikti] = $this->portalAc($anahtar, $p, ['external_ref' => 'ref-1']);
        $portal = ClientPortal::sole();

        [$baskaHata] = $this->arac($this->anahtar($this->sahip()), 'close_portal', ['portal_id' => $portal->id]);
        $this->assertTrue($baskaHata, 'başkasının portalı kapatılamaz');
        $this->assertTrue($portal->fresh()->is_active);

        [$hata] = $this->arac($anahtar, 'close_portal', ['portal_id' => $portal->id]);
        $this->assertFalse($hata);
        $this->assertFalse($portal->fresh()->is_active);
        $this->getJson("/api/portal/{$p->client_key}/p/{$portal->token}")->assertNotFound();
        $this->get("/embed/portal/{$p->client_key}/{$portal->token}")->assertNotFound()->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");
        [$yenidenHata, $mesaj] = $this->portalAc($anahtar, $p, ['external_ref' => 'ref-1']);
        $this->assertTrue($yenidenHata);
        $this->assertStringContainsString('kapatılmış', (string) $mesaj);
    }

    public function test_gomme_sayfasi_yalniz_izinli_kokenlerin_cercevesinde_acilir(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        $portal = $p->portals()->create(['name' => 'Kafe', 'allowed_origins' => ['https://example.com', 'https://kresi.net'], 'human_approval' => true]);

        $yanit = $this->get("/embed/portal/{$p->client_key}/{$portal->token}")->assertOk();
        $yanit->assertHeader('Content-Security-Policy', 'frame-ancestors https://example.com https://kresi.net');
        $yanit->assertHeaderMissing('X-Frame-Options');
        $this->assertStringContainsString('no-store', (string) $yanit->headers->get('Cache-Control'));
        $yanit->assertHeader('Referrer-Policy', 'no-referrer');
        $yanit->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertSame([], $yanit->headers->getCookies(), 'oturum çerezi açılmaz');
        $this->assertStringContainsString('<div id="app"', $yanit->getContent());

        // Kökensiz (panelden açılmış) portal, yanlış proje anahtarı: çerçevede açılmaz.
        $eski = $p->portals()->create(['name' => 'Eski']);
        $this->get("/embed/portal/{$p->client_key}/{$eski->token}")->assertNotFound()->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");
        $this->get("/embed/portal/yanlis/{$portal->token}")->assertNotFound();
        // Öteki sayfalarda çerçeve koruması sürer.
        $this->get("/portal/{$p->client_key}/p/{$portal->token}")->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->get('/')->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->getJson("/api/portal/{$p->client_key}/p/{$portal->token}")->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_widget_portalinda_ajan_yorumu_musteriye_gitmez_ve_talebi_ajan_onaylayamaz(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        [, $cikti] = $this->portalAc($this->anahtar($u), $p);
        $widget = ClientPortal::sole();
        $eski = $p->portals()->create(['name' => 'Eski portal']); // var olan portallar yorumları göstermeye devam eder

        $talep = $this->postJson("/api/portal/{$p->client_key}/p/{$widget->token}/todos", ['description' => 'Rezervasyon formu'])->assertCreated()->json('todo');
        \App\Models\Todo::find($talep['id'])->comments()->create(['body' => 'Plan: ReservationController', 'author' => 'designer']);
        $eskiIs = $p->todos()->create(['title' => 'Eski talep', 'status' => 'open', 'priority' => 'medium', 'portal_id' => $eski->id, 'approved' => false]);
        $eskiIs->comments()->create(['body' => 'Eski yorum', 'author' => 'designer']);

        $p->forceFill(['description' => 'İç not: müşteri ödemede geç kalıyor'])->save();
        $widgetYaniti = $this->getJson("/api/portal/{$p->client_key}/p/{$widget->token}")->assertOk()->json();
        $this->assertSame([], $widgetYaniti['todos'][0]['comments']);
        $this->assertSame(['id', 'name'], array_keys($widgetYaniti['project']), 'gömülebilir portalda proje açıklaması gitmez');
        $this->assertSame('İç not: müşteri ödemede geç kalıyor', $this->getJson("/api/portal/{$p->client_key}/p/{$eski->token}")->json('project.description'), 'eski portal değişmez');
        $this->assertStringNotContainsString('ReservationController', json_encode($widgetYaniti));
        $this->assertSame('Eski yorum', $this->getJson("/api/portal/{$p->client_key}/p/{$eski->token}")->json('todos.0.comments.0.body'));

        // İnsan onaylı portal: approver kuyruğunda görünmez, ajan /approve ile onaylayamaz (PortalHumanApprovalTest sözleşmesi).
        $kuyruk = array_column($this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos?pending_approval=1')->assertOk()->json('todos'), 'id');
        $this->assertNotContains($talep['id'], $kuyruk);
        $this->withHeader('X-API-Key', $p->api_key)->postJson("/api/dev/todos/{$talep['id']}/approve")->assertForbidden();
        $this->assertFalse(\App\Models\Todo::find($talep['id'])->approved);
    }
}
