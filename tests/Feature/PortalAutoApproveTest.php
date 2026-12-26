<?php

namespace Tests\Feature;

use App\Models\AiKey;
use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Portal bazında "otomatik onay" sözleşmesi (15.11.2026, Mizansen isteği).
 *
 * NEDEN: portal talebi her kipte onay bekler (approved=false). Mizansen sitesi müşteri metni onaylayınca kendi
 * sunucusundan portala "Devam" işi açıyor; iş ya panelden insan onayını ya da approver ajanının ayrı bir Claude
 * oturumunu bekliyordu (15.11.2026: ajan oturumu açıldı ama /approve çağırmadı, iş sahibin onayına kaldı).
 * Bayrak açık portalın talebi:
 *   - onaylı doğar (approved=true, approved_by NULL), runner hemen alır (eski akış ve claim),
 *   - onay kuyruğuna girmez (approver oturumu açılmaz),
 *   - portal ya da proje "yalnız insan onayı" kipindeyse onay bekler (insan onayı kazanır).
 * Varsayılan (false) ve aynı projedeki öteki portallar DEĞİŞMEZ — her testte kontrol grubu vardır.
 */
class PortalAutoApproveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        config(['services.telegram.bot_token' => '123456:'.str_repeat('P', 35)]);
    }

    private function sahip(): User
    {
        return User::factory()->subscribed()->create(['role' => 'user']);
    }

    /** Mizansen'in kipi: requires_approval=false, human_approval=false ("onay yok"). */
    private function proje(User $sahip, array $ek = []): Project
    {
        return Project::create($ek + ['name' => 'reklam', 'created_by' => $sahip->id, 'api_key' => Str::random(64),
            'client_key' => Str::random(32), 'requires_approval' => false, 'human_approval' => false]);
    }

    private function portal(Project $p, array $ek = []): ClientPortal
    {
        return ClientPortal::create($ek + ['project_id' => $p->id, 'name' => 'Site', 'is_active' => true]);
    }

    private function talepAc(Project $p, ClientPortal $portal, string $metin = 'Devam'): Todo
    {
        $id = $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos", ['description' => $metin])
            ->assertCreated()->json('todo.id') ?? Todo::where('portal_id', $portal->id)->latest('id')->value('id');

        return Todo::findOrFail($id);
    }

    private function runnerGorur(Project $p, string $sorgu): array
    {
        return array_column($this->withHeader('X-API-Key', $p->api_key)
            ->getJson("/api/dev/todos?{$sorgu}")->assertOk()->json('todos'), 'id');
    }

    public function test_yeni_portal_varsayilan_olarak_otomatik_onaylamaz(): void
    {
        $p = $this->proje($this->sahip());
        $portal = $p->portals()->create(['name' => 'M']);

        $this->assertFalse($portal->fresh()->auto_approve);
        $talep = $this->talepAc($p, $portal->fresh());
        $this->assertFalse((bool) $talep->approved, 'Varsayılan portal talebi onay beklemeye devam etmeli.');
        $this->assertSame([], $this->runnerGorur($p, 'status=open'));
        $this->assertSame([$talep->id], $this->runnerGorur($p, 'pending_approval=1'));
    }

    public function test_otomatik_onayli_portalin_talebi_onayli_dogar_ve_runner_alir(): void
    {
        $p = $this->proje($this->sahip());
        $oto = $this->portal($p, ['auto_approve' => true]);
        $normal = $this->portal($p, ['name' => 'Müşteri']);

        $devam = $this->talepAc($p, $oto, 'Devam');
        $musteri = $this->talepAc($p, $normal, 'Rengi değiştirin');

        $this->assertTrue((bool) $devam->approved);
        $this->assertNotNull($devam->approved_at);
        $this->assertNull($devam->approved_by, 'Onay bir insandan gelmedi.');
        $this->assertSame($oto->id, $devam->portal_id, 'Talep portal kaynağını korur.');
        $this->assertFalse((bool) $musteri->approved, 'Aynı projedeki öteki portal değişmemeli.');

        $this->assertSame([$devam->id], $this->runnerGorur($p, 'status=open'));
        $this->assertSame([$musteri->id], $this->runnerGorur($p, 'pending_approval=1'),
            'Otomatik onaylı talep approver kuyruğuna girmemeli.');
    }

    public function test_otomatik_onayli_talebi_claim_ile_runner_alir(): void
    {
        config(['kira.enabled' => true]);
        $p = $this->proje($this->sahip());
        $talep = $this->talepAc($p, $this->portal($p, ['auto_approve' => true]));

        $this->postJson('/api/dev/claim', [], ['X-API-Key' => $p->api_key, 'X-Runner-Id' => 'runner-aaaaaaaaaaaaaaaa'])
            ->assertOk()->assertJsonPath('claimed', true)->assertJsonPath('todo.id', $talep->id);
    }

    public function test_portalda_insan_onayi_da_aciksa_insan_onayi_kazanir(): void
    {
        // Panel ikisini birlikte açtırmaz; kayıt elle bozulsa bile talep onaysız kalmalı.
        $p = $this->proje($this->sahip());
        $talep = $this->talepAc($p, $this->portal($p, ['auto_approve' => true, 'human_approval' => true]));

        $this->assertFalse((bool) $talep->approved);
    }

    public function test_proje_insan_onayi_kipindeyse_otomatik_onay_yok_sayilir(): void
    {
        $p = $this->proje($this->sahip(), ['requires_approval' => true, 'human_approval' => true]);
        $talep = $this->talepAc($p, $this->portal($p, ['auto_approve' => true]));

        $this->assertFalse((bool) $talep->approved);
        $this->assertSame([], $this->runnerGorur($p, 'status=open'));
    }

    public function test_sahibe_giden_haber_otomatik_onayi_soyler(): void
    {
        $sahip = $this->sahip();
        $sahip->notificationSettings()->create([])->bindChat('555');
        $p = $this->proje($sahip);

        $this->talepAc($p, $this->portal($p, ['auto_approve' => true]), 'Devam');
        $this->talepAc($p, $this->portal($p, ['name' => 'Müşteri']), 'Rengi değiştirin');

        $metinler = collect(Http::recorded())->map(fn ($k) => (string) ($k[0]['text'] ?? ''))->filter()->values();
        $this->assertTrue($metinler->contains(fn ($m) => str_contains($m, 'Devam') && str_contains($m, 'Otomatik onaylandı')));
        $this->assertTrue($metinler->contains(fn ($m) => str_contains($m, 'Rengi') && str_contains($m, 'Onayınızı bekliyor')));
    }

    // ── Yalnız portalın kendi anahtarı (Astra 15.11.2026) ──────────────────────

    public function test_kisisel_kisa_erisimle_gelen_talep_onay_bekler(): void
    {
        // Kısa erişimi yapay zekâ anahtarı açar: o yoldan gelen talep sahibin onay kapısını atlamamalı.
        config(['mcp_ai.enabled' => true, 'app.url' => 'https://claw.test']);
        $sahip = $this->sahip();
        $p = $this->proje($sahip);
        $portal = $this->portal($p, ['auto_approve' => true, 'allowed_origins' => ['https://example.com']]);
        $anahtar = AiKey::issue($sahip, 'Merkez', ['read', 'portals.write'])[1];
        $gomme = $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'create_portal_access',
            'arguments' => ['portal_id' => $portal->id, 'person_ref' => 'acr:yetkili:1:1']]],
            ['Accept' => 'application/json, text/event-stream', 'Authorization' => "Bearer {$anahtar}"])
            ->assertOk()->json('result.structuredContent.embed_url');
        $kisa = basename((string) $gomme);
        $this->assertStringStartsWith('pak_', $kisa);

        $kisiTalebi = $this->talepAc($p, $portal, 'Ajanın yazdığı iş');
        $this->postJson("/api/portal/{$p->client_key}/p/{$kisa}/todos", ['description' => 'Kişi talebi'])->assertCreated();
        $kisiden = Todo::where('description', 'Kişi talebi')->sole();

        $this->assertTrue((bool) $kisiTalebi->approved, 'Kontrol: portalın kendi anahtarı otomatik onaylanır.');
        $this->assertFalse((bool) $kisiden->approved, 'Kısa erişimle gelen talep onay beklemeli.');
    }

    public function test_telegram_ve_anahtarsiz_cagri_onay_bekler(): void
    {
        $p = $this->proje($this->sahip());
        $portal = $this->portal($p, ['auto_approve' => true]);
        $servis = app(\App\Services\Portal\PortalRequests::class);

        $telegram = $servis->create($p, $portal, 'Telegram /yeni', 'medium', [], 'telegram:777');
        $varsayilan = $servis->create($p, $portal, 'Varsayılan çağrı');
        $kisiAnahtarli = $servis->create($p, $portal, 'Kişi', 'medium', [], 'kişi', null, viaPortalToken: true);
        $portalAnahtari = $servis->create($p, $portal, 'Portal anahtarı', viaPortalToken: true);

        $this->assertSame([false, false, false, true],
            [(bool) $telegram->approved, (bool) $varsayilan->approved, (bool) $kisiAnahtarli->approved, (bool) $portalAnahtari->approved]);
    }

    // ── Panel ucu ────────────────────────────────────────────────────────────

    public function test_sahip_olmayan_yonetici_acamaz_sahip_yonetici_acabilir(): void
    {
        $portal = $this->portal($this->proje($this->sahip()));
        $yonetici = User::factory()->subscribed()->create(['role' => 'admin']);

        $this->actingAs($yonetici, 'web')->putJson("/api/admin/portals/{$portal->id}", ['auto_approve' => true])->assertForbidden();
        $this->assertFalse($portal->fresh()->auto_approve);
        // Yönetici başka ayarları (ad) eskisi gibi değiştirebilir
        $this->actingAs($yonetici, 'web')->putJson("/api/admin/portals/{$portal->id}", ['name' => 'Yeni ad'])->assertOk();

        $kendi = $this->portal($this->proje($yonetici));
        $this->actingAs($yonetici, 'web')->putJson("/api/admin/portals/{$kendi->id}", ['auto_approve' => true])
            ->assertOk()->assertJsonPath('portal.auto_approve', true);
    }

    public function test_sahip_olmayan_yonetici_insan_onayiyla_dolayli_kapatamaz(): void
    {
        $sahip = $this->sahip();
        $p = $this->proje($sahip);
        $oto = $this->portal($p, ['auto_approve' => true]);
        $normal = $this->portal($p, ['name' => 'Müşteri']);
        $yonetici = User::factory()->subscribed()->create(['role' => 'admin']);

        $this->actingAs($yonetici, 'web')->putJson("/api/admin/portals/{$oto->id}", ['human_approval' => true])->assertForbidden();
        $this->assertSame([true, false], [$oto->fresh()->auto_approve, $oto->fresh()->human_approval]);

        // Kontrol: otomatik onayı değiştirmeyen istek yönetici için eskisi gibi geçer
        $this->actingAs($yonetici, 'web')->putJson("/api/admin/portals/{$normal->id}", ['human_approval' => true])->assertOk();
        $this->assertTrue($normal->fresh()->human_approval);
    }

    public function test_mcp_ile_acilmis_portalda_acilamaz(): void
    {
        $sahip = $this->sahip();
        $portal = $this->portal($this->proje($sahip), ['created_via' => 'mcp']);

        $this->actingAs($sahip, 'web')->putJson("/api/admin/portals/{$portal->id}", ['auto_approve' => true])->assertUnprocessable();
        $this->assertFalse($portal->fresh()->auto_approve);
        // Kapatmak her zaman serbest
        $this->actingAs($sahip, 'web')->putJson("/api/admin/portals/{$portal->id}", ['auto_approve' => false])->assertOk();
    }

    public function test_sahibi_acinca_insan_onayi_kapanir_ve_tersi(): void
    {
        $sahip = $this->sahip();
        $portal = $this->portal($this->proje($sahip), ['human_approval' => true]);

        $this->actingAs($sahip, 'web')->putJson("/api/admin/portals/{$portal->id}", ['auto_approve' => true])
            ->assertOk()->assertJsonPath('portal.auto_approve', true)->assertJsonPath('portal.human_approval', false);

        $this->actingAs($sahip, 'web')->putJson("/api/admin/portals/{$portal->id}", ['human_approval' => true])
            ->assertOk()->assertJsonPath('portal.human_approval', true)->assertJsonPath('portal.auto_approve', false);

        $this->actingAs($sahip, 'web')->putJson("/api/admin/portals/{$portal->id}", ['auto_approve' => true])->assertOk();
        $this->actingAs($sahip, 'web')->putJson("/api/admin/portals/{$portal->id}", ['auto_approve' => false])
            ->assertOk()->assertJsonPath('portal.auto_approve', false)->assertJsonPath('portal.human_approval', false);
    }

    public function test_ikisi_birlikte_acilamaz(): void
    {
        $sahip = $this->sahip();
        $portal = $this->portal($this->proje($sahip));

        $this->actingAs($sahip, 'web')
            ->putJson("/api/admin/portals/{$portal->id}", ['auto_approve' => true, 'human_approval' => true])
            ->assertUnprocessable();
        $this->assertFalse($portal->fresh()->auto_approve);
        $this->assertFalse($portal->fresh()->human_approval);
    }

    public function test_ad_degisince_ayar_korunur_ve_gecersiz_deger_reddedilir(): void
    {
        $sahip = $this->sahip();
        $portal = $this->portal($this->proje($sahip), ['auto_approve' => true]);

        $this->actingAs($sahip, 'web')->putJson("/api/admin/portals/{$portal->id}", ['name' => 'Yeni'])->assertOk();
        $this->assertTrue($portal->fresh()->auto_approve, 'Ad güncellemesi ayarı sıfırlamamalı.');

        $this->actingAs($sahip, 'web')->putJson("/api/admin/portals/{$portal->id}", ['auto_approve' => 'belki'])
            ->assertUnprocessable();
        $this->assertTrue($portal->fresh()->auto_approve);
    }

    public function test_baskasinin_portalinda_acilamaz(): void
    {
        $portal = $this->portal($this->proje($this->sahip()));

        $this->actingAs($this->sahip(), 'web')->putJson("/api/admin/portals/{$portal->id}", ['auto_approve' => true])
            ->assertNotFound();
        $this->assertFalse($portal->fresh()->auto_approve);
    }

    // ── MCP ──────────────────────────────────────────────────────────────────

    public function test_mcp_portal_listesi_ayari_gosterir_ve_yeni_portal_kapali_doger(): void
    {
        config(['mcp_ai.enabled' => true, 'app.url' => 'https://claw.test']);
        $sahip = $this->sahip();
        $p = $this->proje($sahip);
        $this->portal($p, ['auto_approve' => true]);
        $anahtar = AiKey::issue($sahip, 'Merkez', ['read', 'portals.write'])[1];
        $basliklar = ['Accept' => 'application/json, text/event-stream', 'Authorization' => "Bearer {$anahtar}"];

        $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'create_portal',
            'arguments' => ['project_id' => $p->id, 'name' => 'Örnek Kafe', 'allowed_origins' => ['https://example.com']]]], $basliklar)
            ->assertOk()->assertJsonPath('result.isError', false);

        $liste = $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'list_portals',
            'arguments' => ['project_id' => $p->id]]], $basliklar)->assertOk()->json('result.structuredContent.portals');

        $this->assertSame([true, false], array_column($liste, 'auto_approve'),
            'Ajan otomatik onayı açamaz: MCP ile açılan portal kapalı doğar.');
    }

    public function test_mcp_external_ref_ile_panel_ya_da_otomatik_portalin_baglantisini_alamaz(): void
    {
        config(['mcp_ai.enabled' => true, 'app.url' => 'https://claw.test']);
        $sahip = $this->sahip();
        $p = $this->proje($sahip);
        $this->portal($p, ['external_ref' => 'ref-panel']);
        $this->portal($p, ['external_ref' => 'ref-oto', 'created_via' => 'mcp', 'auto_approve' => true]);
        $this->portal($p, ['external_ref' => 'ref-mcp', 'created_via' => 'mcp']);
        $anahtar = AiKey::issue($sahip, 'Merkez', ['read', 'portals.write'])[1];
        $ac = fn (string $ref) => $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'create_portal',
            'arguments' => ['project_id' => $p->id, 'name' => 'X', 'allowed_origins' => ['https://example.com'], 'external_ref' => $ref]]],
            ['Accept' => 'application/json, text/event-stream', 'Authorization' => "Bearer {$anahtar}"])->assertOk()->json('result');

        foreach (['ref-panel', 'ref-oto'] as $ref) {
            $sonuc = $ac($ref);
            $this->assertTrue((bool) ($sonuc['isError'] ?? false), $ref);
            $this->assertStringNotContainsString('ppk_', json_encode($sonuc), "{$ref}: bağlantı verilmemeli");
        }
        $this->assertFalse((bool) ($ac('ref-mcp')['isError'] ?? false), 'Kontrol: MCP portalı aynı ref ile döner.');
        $this->assertSame(3, ClientPortal::count(), 'Yeni portal açılmamalı.');
    }

    public function test_mcp_panel_portalinin_anahtarini_yenileyemez(): void
    {
        config(['mcp_ai.enabled' => true, 'app.url' => 'https://claw.test']);
        $sahip = $this->sahip();
        $p = $this->proje($sahip);
        $panel = $this->portal($p);
        $oto = $this->portal($p, ['auto_approve' => true]);
        $mcp = $this->portal($p, ['created_via' => 'mcp']);
        $anahtar = AiKey::issue($sahip, 'Merkez', ['read', 'portals.write'])[1];
        $yenile = fn (ClientPortal $x) => $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'rotate_portal_token', 'arguments' => ['portal_id' => $x->id]]],
            ['Accept' => 'application/json, text/event-stream', 'Authorization' => "Bearer {$anahtar}"])->assertOk()->json('result');

        foreach ([$panel, $oto] as $x) {
            $eski = $x->token;
            $sonuc = $yenile($x);
            $this->assertTrue((bool) ($sonuc['isError'] ?? false));
            $this->assertStringNotContainsString('ppk_', json_encode($sonuc), 'Hata yanıtında anahtar olmamalı.');
            $this->assertSame($eski, $x->fresh()->token);
        }
        $this->assertFalse((bool) ($yenile($mcp)['isError'] ?? false), 'Kontrol: MCP portalının anahtarı yenilenir.');
    }
}
