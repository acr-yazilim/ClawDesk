<?php

namespace Tests\Feature;

use App\Models\AiKey;
use App\Models\ClientPortal;
use App\Models\ClientPortalAccess;
use App\Models\ClientPortalAccessRevocation;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Portala kişiye bağlı kısa erişim ve portal anahtarını değiştirme (docs/PORTAL-WIDGET.md "Kısa erişim"; merkez Ofisim A6b,
 * 27.10.2026; Aydın: "kısa anahtar adreste, 2 saat, gizli sayfa kapanınca Ofisim'deki kutu açık kalsın").
 *
 * Sözleşme: create_portal_access yalnız portals.write ile, anahtarın projesindeki açık ve izinli kökenli portalda üretir;
 * anahtarın yalnız özeti saklanır; süresi dolan ya da kapatılan erişim gömme sayfasında ve API'de 404'tür; kısa erişim
 * Telegram bağlayamaz; talebi yazan kişinin kimliği talepte kalır; kapatılan kişi kimliğine yeni erişim verilmez (yarışta
 * da); rotate_portal_token eski bağlantıyı öldürür, portalı ve kısa erişimleri bırakır.
 */
class PortalErisimiTest extends TestCase
{
    use RefreshDatabase;

    private int $rpc = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 1]]));
        config(['mcp_ai.enabled' => true, 'app.url' => 'https://claw.test', 'services.telegram.bot_username' => 'acr_claw_bot']);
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

    /** tools/call → [hata mı, yapılandırılmış çıktı ya da metin]. */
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

    private function portal(Project $p, array $ek = []): ClientPortal
    {
        return $p->portals()->create($ek + ['name' => 'Kafe', 'allowed_origins' => ['https://example.com'], 'human_approval' => true,
            'show_comments' => false, 'created_via' => 'mcp']);
    }

    /** Kısa erişim üretir; [embed_url, düz anahtar]. */
    private function erisim(string $anahtar, ClientPortal $portal, string $kimlik = 'acr:yetkili:12:1761500000', ?int $dakika = null): array
    {
        [$hata, $cikti] = $this->arac($anahtar, 'create_portal_access', ['portal_id' => $portal->id, 'person_ref' => $kimlik] + ($dakika ? ['ttl_minutes' => $dakika] : []));
        $this->assertFalse($hata, is_string($cikti) ? $cikti : '');

        return [$cikti['embed_url'], substr($cikti['embed_url'], strrpos($cikti['embed_url'], '/') + 1)];
    }

    public function test_kisa_erisim_portals_write_ister_ve_yalniz_ozet_saklanir(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        $portal = $this->portal($p);
        $this->assertTrue($this->arac($this->anahtar($u, ['read']), 'create_portal_access', ['portal_id' => $portal->id, 'person_ref' => 'acr:yetkili:1'])[0]);

        $anahtar = $this->anahtar($u);
        [$adres, $belirtec] = $this->erisim($anahtar, $portal);
        $this->assertMatchesRegularExpression('#^https://claw\.test/embed/portal/' . $p->client_key . '/pak_[0-9a-f]{40}$#', $adres);
        $erisim = ClientPortalAccess::sole();
        $this->assertSame(hash('sha256', $belirtec), $erisim->token_hash);
        $this->assertStringNotContainsString($belirtec, json_encode(ClientPortalAccess::query()->get()->makeVisible('token_hash')->toArray()));
        $this->assertSame(120, (int) round(now()->diffInMinutes($erisim->expires_at)), 'varsayılan süre 2 saat');

        $this->erisim($anahtar, $portal, 'acr:yetkili:12:1', 30);
        $this->assertSame(30, (int) round(now()->diffInMinutes(ClientPortalAccess::latest('id')->first()->expires_at)));
        foreach ([4, 481] as $dakika) {
            $this->assertTrue($this->arac($anahtar, 'create_portal_access', ['portal_id' => $portal->id, 'person_ref' => 'acr:y:1', 'ttl_minutes' => $dakika])[0], "süre $dakika reddedilmeli");
        }
        foreach (['ad soyad', 'ayse@ornek.com', str_repeat('a', 121)] as $kimlik) {
            $this->assertTrue($this->arac($anahtar, 'create_portal_access', ['portal_id' => $portal->id, 'person_ref' => $kimlik])[0], "kimlik reddedilmeli: $kimlik");
        }
    }

    public function test_baskasinin_kapali_ya_da_kokensiz_portalinda_kisa_erisim_acilmaz(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        $anahtar = $this->anahtar($u);
        $baskasi = $this->portal($this->proje($this->sahip(), 'Başkasının'));
        $kapali = $this->portal($p, ['is_active' => false]);
        $kokensiz = $p->portals()->create(['name' => 'Panelden']);
        foreach ([$baskasi, $kapali, $kokensiz] as $portal) {
            $this->assertTrue($this->arac($anahtar, 'create_portal_access', ['portal_id' => $portal->id, 'person_ref' => 'acr:yetkili:1'])[0]);
        }
        // Anahtarın sınırlı olduğu proje dışındaki portal da açılmaz.
        $sinirli = $this->anahtar($u, ['read', 'portals.write'], [$this->proje($u, 'Başka proje')->id]);
        $this->assertTrue($this->arac($sinirli, 'create_portal_access', ['portal_id' => $this->portal($p)->id, 'person_ref' => 'acr:yetkili:1'])[0]);
        $this->assertSame(0, ClientPortalAccess::count());
    }

    public function test_kisa_erisimle_gomme_liste_talep_ve_karar_calisir_telegram_calismaz(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        $portal = $this->portal($p);
        [, $belirtec] = $this->erisim($this->anahtar($u), $portal);

        $gomme = $this->get("/embed/portal/{$p->client_key}/{$belirtec}")->assertOk();
        $gomme->assertHeader('Content-Security-Policy', 'frame-ancestors https://example.com');
        $gomme->assertHeader('Referrer-Policy', 'no-referrer');

        $veri = $this->getJson("/api/portal/{$p->client_key}/p/{$belirtec}")->assertOk()->json();
        $this->assertSame($portal->id, $veri['portal']['id']);
        $this->assertNull($veri['telegram_bot_username'], 'kısa erişimde Telegram bölümü yok');
        $this->assertSame('acr_claw_bot', $this->getJson("/api/portal/{$p->client_key}/p/{$portal->token}")->json('telegram_bot_username'), 'portal anahtarında Telegram sürer');

        $talep = $this->postJson("/api/portal/{$p->client_key}/p/{$belirtec}/todos", ['description' => 'Menüye tatlı ekleyelim'])->assertCreated()->json('todo');
        $kayit = Todo::find($talep['id']);
        $this->assertSame('acr:yetkili:12:1761500000', $kayit->portal_person_ref);
        $this->assertSame($portal->id, (int) $kayit->portal_id);
        $this->assertFalse($kayit->approved, 'kısa erişimle yazılan talep de sahibin onayını bekler');

        $kayit->forceFill(['status' => 'decision', 'decision_question' => 'Hangisi?'])->save();
        $this->postJson("/api/portal/{$p->client_key}/p/{$belirtec}/todos/{$kayit->id}/decision", ['answer' => 'Sütlaç', 'decision_version' => $kayit->fresh()->decision_version])->assertOk();
        $this->assertSame('Sütlaç', $kayit->fresh()->decision_answer);
        $this->assertSame('kişi · acr:yetkili:12:1761500000', $kayit->comments()->reorder()->latest('id')->value('author'));

        $this->postJson("/api/portal/{$p->client_key}/p/{$belirtec}/telegram/link")->assertNotFound();
        $this->deleteJson("/api/portal/{$p->client_key}/p/{$belirtec}/telegram")->assertNotFound();
        $this->assertNotNull(ClientPortalAccess::sole()->last_used_at);
    }

    public function test_suresi_dolan_kapatilan_ya_da_baska_projedeki_erisim_404(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        $portal = $this->portal($p);
        $anahtar = $this->anahtar($u);
        [, $belirtec] = $this->erisim($anahtar, $portal);

        // Başka projenin anahtarıyla ya da başka portalın işine erişilmez.
        $baska = $this->proje($u, 'Başka');
        $this->getJson("/api/portal/{$baska->client_key}/p/{$belirtec}")->assertNotFound();
        $this->get("/embed/portal/{$baska->client_key}/{$belirtec}")->assertNotFound();
        $komsu = $this->portal($p, ['name' => 'Komşu']);
        $komsuIs = $p->todos()->create(['title' => 'Komşu', 'status' => 'decision', 'priority' => 'medium', 'portal_id' => $komsu->id, 'approved' => false]);
        $this->postJson("/api/portal/{$p->client_key}/p/{$belirtec}/todos/{$komsuIs->id}/decision", ['answer' => 'x', 'decision_version' => $komsuIs->fresh()->decision_version])->assertNotFound();

        $this->travel(121)->minutes();
        $this->get("/embed/portal/{$p->client_key}/{$belirtec}")->assertNotFound();
        $this->getJson("/api/portal/{$p->client_key}/p/{$belirtec}")->assertNotFound();
        $this->postJson("/api/portal/{$p->client_key}/p/{$belirtec}/todos", ['description' => 'geç'])->assertNotFound();
        $this->travelBack();

        [, $ikinci] = $this->erisim($anahtar, $portal, 'acr:yetkili:13:1');
        $this->getJson("/api/portal/{$p->client_key}/p/{$ikinci}")->assertOk();
        $portal->forceFill(['is_active' => false])->save();
        $this->getJson("/api/portal/{$p->client_key}/p/{$ikinci}")->assertNotFound();
    }

    public function test_kapatilan_kisi_kimligine_yeni_erisim_verilmez_ve_kapsam_sahiple_sinirli(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        $portal = $this->portal($p);
        $anahtar = $this->anahtar($u);
        [, $bir] = $this->erisim($anahtar, $portal);
        [, $iki] = $this->erisim($anahtar, $this->portal($p, ['name' => 'İkinci']));
        // Aynı kimlik dizisi başka bir sahibin portalında: ona dokunulmaz.
        $o = $this->sahip();
        $op = $this->proje($o, 'Onun');
        $oAnahtar = $this->anahtar($o);
        [, $onun] = $this->erisim($oAnahtar, $this->portal($op));

        [$hata, $cikti] = $this->arac($anahtar, 'revoke_portal_access', ['person_ref' => 'acr:yetkili:12:1761500000']);
        $this->assertFalse($hata);
        $this->assertSame(2, $cikti['revoked']);
        $this->getJson("/api/portal/{$p->client_key}/p/{$bir}")->assertNotFound();
        $this->getJson("/api/portal/{$p->client_key}/p/{$iki}")->assertNotFound();
        $this->getJson("/api/portal/{$op->client_key}/p/{$onun}")->assertOk();
        $this->assertTrue($this->arac($anahtar, 'create_portal_access', ['portal_id' => $portal->id, 'person_ref' => 'acr:yetkili:12:1761500000'])[0], 'kapatılan kimliğe yeni erişim yok');
        $this->assertFalse($this->arac($oAnahtar, 'create_portal_access', ['portal_id' => $this->portal($op)->id, 'person_ref' => 'acr:yetkili:12:1761500000'])[0], 'başka sahibin iptal kaydı bağlamaz');
        // Kişi yeniden bağlanınca merkez yeni kimlik verir (bağlanma anı kimliğin parçası): erişim yeniden açılır.
        $this->erisim($anahtar, $portal, 'acr:yetkili:12:1761599999');
        // Tekrar kapatma güvenlidir.
        $this->assertSame(0, $this->arac($anahtar, 'revoke_portal_access', ['person_ref' => 'acr:yetkili:12:1761500000'])[1]['revoked']);
        $this->assertSame(1, ClientPortalAccessRevocation::where('user_id', $u->id)->count());
    }

    public function test_uretim_sirasinda_kapatma_gelirse_erisim_kendini_kapatir(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        $portal = $this->portal($p);
        $anahtar = $this->anahtar($u);
        // Yarış: erişim yazıldıktan hemen sonra (üretimin ikinci denetiminden önce) kapatma kaydı düşer.
        ClientPortalAccess::created(function (ClientPortalAccess $e) use ($u) {
            ClientPortalAccessRevocation::firstOrCreate(['user_id' => $u->id, 'person_ref' => $e->person_ref]);
        });
        [$hata] = $this->arac($anahtar, 'create_portal_access', ['portal_id' => $portal->id, 'person_ref' => 'acr:yetkili:7:1']);
        $this->assertTrue($hata);
        $this->assertNotNull(ClientPortalAccess::sole()->revoked_at, 'yarışta üretilen erişim kapalı kalır');
    }

    public function test_portal_anahtari_degisince_eski_baglanti_olur_portal_ve_kisa_erisim_kalir(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        $portal = $this->portal($p);
        $eski = $portal->token;
        $anahtar = $this->anahtar($u);
        [, $kisa] = $this->erisim($anahtar, $portal);
        $talep = $this->postJson("/api/portal/{$p->client_key}/p/{$eski}/todos", ['description' => 'Eski talep'])->assertCreated()->json('todo');

        [$hata, $cikti] = $this->arac($anahtar, 'rotate_portal_token', ['portal_id' => $portal->id]);
        $this->assertFalse($hata);
        $this->assertTrue($cikti['rotated']);
        $this->assertSame($portal->id, $cikti['portal_id']);
        $yeni = $portal->fresh()->token;
        $this->assertNotSame($eski, $yeni);
        $this->assertSame("https://claw.test/embed/portal/{$p->client_key}/{$yeni}", $cikti['embed_url']);
        $this->getJson("/api/portal/{$p->client_key}/p/{$eski}")->assertNotFound();
        $this->get("/embed/portal/{$p->client_key}/{$eski}")->assertNotFound();
        $this->assertSame([$talep['id']], array_column($this->getJson("/api/portal/{$p->client_key}/p/{$yeni}")->assertOk()->json('todos'), 'id'), 'talep geçmişi aynı portalda kalır');
        $this->getJson("/api/portal/{$p->client_key}/p/{$kisa}")->assertOk();

        $portal->forceFill(['is_active' => false])->save();
        $this->assertTrue($this->arac($anahtar, 'rotate_portal_token', ['portal_id' => $portal->id])[0], 'kapalı portalın anahtarı değişmez');
        $baskasi = $this->portal($this->proje($this->sahip(), 'Başkasının'));
        $this->assertTrue($this->arac($anahtar, 'rotate_portal_token', ['portal_id' => $baskasi->id])[0]);
        $this->assertTrue($this->arac($this->anahtar($u, ['read']), 'rotate_portal_token', ['portal_id' => $portal->id])[0]);
    }

    public function test_temizlik_eski_erisimleri_siler_talepteki_kisi_kaydi_kalir(): void
    {
        $u = $this->sahip();
        $p = $this->proje($u);
        $portal = $this->portal($p);
        $anahtar = $this->anahtar($u);
        [, $belirtec] = $this->erisim($anahtar, $portal);
        $talep = $this->postJson("/api/portal/{$p->client_key}/p/{$belirtec}/todos", ['description' => 'Kalıcı talep'])->assertCreated()->json('todo');
        $this->erisim($anahtar, $portal, 'acr:yetkili:20:1');
        $this->erisim($anahtar, $portal, 'acr:yetkili:21:1');
        ClientPortalAccess::query()->where('person_ref', 'acr:yetkili:12:1761500000')->update(['expires_at' => now()->subDays(8)]);
        ClientPortalAccess::query()->where('person_ref', 'acr:yetkili:20:1')->update(['revoked_at' => now()->subDays(8)]);

        $this->artisan('portal:erisim-temizle')->assertSuccessful();
        $this->assertSame(['acr:yetkili:21:1'], ClientPortalAccess::query()->pluck('person_ref')->all());
        $this->assertSame('acr:yetkili:12:1761500000', Todo::find($talep['id'])->portal_person_ref);
    }

    public function test_temizlik_tek_sunucuda_her_gece_calisir(): void
    {
        $olay = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'portal:erisim-temizle'));
        $this->assertNotNull($olay);
        $this->assertTrue($olay->onOneServer);
        $this->assertSame('15 4 * * *', $olay->expression);
    }
}
