<?php

namespace Tests\Feature;

use App\Models\AiKey;
use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\PromptJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * İstek sınırlayıcı (rate limit) İZOLASYONU sözleşmesi.
 *
 * YAŞANAN HATA (17.08.2026): rotalarda satır içi `throttle:N,1` vardı; bu biçimde
 * sayaç anahtarı yalnız `sha1(domain|ip)` olduğundan (prefix boş) /api/dev,
 * /api/admin/login, /api/portal ve webhook uçları AYNI sayacı paylaşıyordu.
 * Runner (aynı Mac, aynı IP) her turda /api/dev'e onlarca istek atınca panel
 * girişi ilk denemede "Too many attempts" veriyordu.
 *
 * Bu testler sözleşmeyi kilitler:
 *   • gruplar arası sızıntı YOK (dev ↔ login ↔ portal),
 *   • giriş sınırı kişiye özgü (ip + e-posta) ama IP tavanı korunuyor (30/dk),
 *   • sınır DEĞERLERİ değişmedi,
 *   • 429 yanıtı JSON (`message`) — SPA'nın beklediği biçim.
 *
 * NOT: sayaçlar cache'te tutulur (testte `array` store), her test metodu temiz
 * bir uygulama örneğiyle başlar → testler birbirinin sayacını görmez.
 */
class RateLimitIsolationTest extends TestCase
{
    use RefreshDatabase;

    /** Tüm istekler AYNI IP'den geliyormuş gibi davranır (hatanın koşulu buydu). */
    private const IP = '203.0.113.77';

    private const IP2 = '198.51.100.5';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withServerVariables(['REMOTE_ADDR' => self::IP]);
    }

    private function project(array $attrs = []): Project
    {
        return Project::create(array_merge([
            'name' => 'Sınır Projesi',
            'requires_approval' => false,
            'human_approval' => false,
        ], $attrs));
    }

    /** Müşteri portalı adresi — token'sız ana portal 23.09.2026'da kapatıldı. */
    private function portalUrl(Project $p): string
    {
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);

        return "/api/portal/{$p->client_key}/p/{$portal->token}";
    }

    private function user(string $email = 'admin@ornek.test'): User
    {
        return User::create([
            'name' => 'Admin',
            'email' => $email,
            'password' => Hash::make('dogru-parola'),
            'role' => 'admin',
            'subscription_plan' => 'free',
        ]);
    }

    /** Giriş denemesi (yanlış parola) */
    private function tryLogin(string $email, string $password = 'yanlis-parola')
    {
        return $this->postJson('/api/admin/login', [
            'email' => $email,
            'password' => $password,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // (a) Ajan API'si trafiği panel girişini KİLİTLEMEZ  ← canlı hata buydu
    // ─────────────────────────────────────────────────────────────────────────

    public function test_dev_api_trafigi_panel_girisini_kilitlemez(): void
    {
        $p = $this->project();
        $this->user();

        // Runner turu: aynı IP'den 12 istek (eski kodda login'in 10'luk sayacı
        // burada dolup bitiyordu).
        for ($i = 0; $i < 12; $i++) {
            $this->withHeader('X-API-Key', $p->api_key)
                ->getJson('/api/dev/todos')
                ->assertOk();
        }

        $res = $this->postJson('/api/admin/login', [
            'email' => 'admin@ornek.test',
            'password' => 'dogru-parola',
        ]);

        $this->assertNotSame(429, $res->status(), 'Ajan API trafiği giriş sayacını tüketmiş!');
        $res->assertOk();
    }

    public function test_dev_api_sayaci_api_anahtarina_gore_ayrilir(): void
    {
        $a = $this->project(['name' => 'A projesi']);
        $b = $this->project(['name' => 'B projesi']);

        for ($i = 0; $i < 5; $i++) {
            $this->withHeader('X-API-Key', $a->api_key)->getJson('/api/dev/todos')->assertOk();
        }

        $sonA = $this->withHeader('X-API-Key', $a->api_key)->getJson('/api/dev/todos');
        $ilkB = $this->withHeader('X-API-Key', $b->api_key)->getJson('/api/dev/todos');

        // Sınır DEĞERİ korunmalı: 120/dk
        $sonA->assertHeader('X-RateLimit-Limit', 120);
        $this->assertSame(114, (int) $sonA->headers->get('X-RateLimit-Remaining'), 'A projesi 6 istek harcadı');
        $this->assertSame(119, (int) $ilkB->headers->get('X-RateLimit-Remaining'), 'B projesi A yüzünden sayaç kaybetmemeli');
    }

    public function test_gecersiz_api_anahtari_kendi_kovasini_acamaz(): void
    {
        // Saldırgan her istekte RASTGELE bir anahtar üretirse sınırsız kova
        // açamamalı: doğrulanmayan anahtarlar ORTAK IP kovasına düşer
        // (eski davranış: /api/dev 120/dk/IP).
        $ilk = $this->withHeader('X-API-Key', 'dpk_' . str_repeat('a', 40))->getJson('/api/dev/todos');
        $ilk->assertStatus(401);
        $this->assertSame(119, (int) $ilk->headers->get('X-RateLimit-Remaining'));

        $ikinci = $this->withHeader('X-API-Key', 'dpk_' . str_repeat('b', 40))->getJson('/api/dev/todos');
        $ikinci->assertStatus(401);
        $this->assertSame(
            118,
            (int) $ikinci->headers->get('X-RateLimit-Remaining'),
            'Farklı geçersiz anahtarlar AYNI IP kovasını tüketmeli (kova açma sömürüsü yok)'
        );

        // Anahtarsız istek de aynı IP kovasında
        $anahtarsiz = $this->getJson('/api/dev/todos');
        $this->assertSame(117, (int) $anahtarsiz->headers->get('X-RateLimit-Remaining'));

        // Gerçek anahtar bu trafikten etkilenmez
        $p = $this->project();
        $gecerli = $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos');
        $gecerli->assertOk();
        $this->assertSame(119, (int) $gecerli->headers->get('X-RateLimit-Remaining'));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // (b) Giriş: 10 yanlış deneme → 11. 429; anahtar ip|e-posta; IP tavanı 30
    // ─────────────────────────────────────────────────────────────────────────

    public function test_ayni_eposta_ile_on_yanlis_denemeden_sonra_429(): void
    {
        $this->user();

        for ($i = 1; $i <= 10; $i++) {
            $this->tryLogin('admin@ornek.test')->assertStatus(401);
        }

        $res = $this->tryLogin('admin@ornek.test');
        $res->assertStatus(429);
        // 429 gövdesi JSON kalmalı (SPA `message` okuyor)
        $res->assertHeader('Content-Type', 'application/json');
        $this->assertIsString($res->json('message'));
    }

    public function test_kilitlenen_eposta_ayni_ipdeki_diger_kullaniciyi_kilitlemez(): void
    {
        $this->user('birinci@ornek.test');
        $this->user('ikinci@ornek.test');

        for ($i = 1; $i <= 10; $i++) {
            $this->tryLogin('birinci@ornek.test')->assertStatus(401);
        }
        $this->tryLogin('birinci@ornek.test')->assertStatus(429);

        // AYNI IP, BAŞKA e-posta: doğru parolayla giriş yapabilmeli
        $this->postJson('/api/admin/login', [
            'email' => 'ikinci@ornek.test',
            'password' => 'dogru-parola',
        ])->assertOk();
    }

    public function test_eposta_degistirerek_ip_tavani_asilamaz(): void
    {
        // 6 farklı e-posta × 5 deneme = 30 istek → IP tavanı (30/dk) dolar.
        // Hiçbir e-posta kendi 10'luk sınırına yaklaşmaz: 429 gelirse SEBEP
        // yalnızca IP tavanı olabilir (parola püskürtme koruması).
        for ($e = 1; $e <= 6; $e++) {
            for ($i = 1; $i <= 5; $i++) {
                $this->tryLogin("kurban{$e}@ornek.test")->assertStatus(401);
            }
        }

        // Hiç denenmemiş e-posta → kişisel sınır bomboş, yine de reddedilmeli
        $this->tryLogin('yepyeni@ornek.test')->assertStatus(429);

        // Tavan IP'ye bağlı: BAŞKA IP'den giriş hâlâ açık
        $this->withServerVariables(['REMOTE_ADDR' => self::IP2]);
        $this->tryLogin('yepyeni@ornek.test')->assertStatus(401);
    }

    public function test_giris_eposta_buyuk_kucuk_harften_bagimsiz_sayilir(): void
    {
        $this->user();

        for ($i = 1; $i <= 5; $i++) {
            $this->tryLogin('admin@ornek.test')->assertStatus(401);
        }
        for ($i = 1; $i <= 5; $i++) {
            $this->tryLogin('ADMIN@Ornek.Test')->assertStatus(401);
        }

        // Aynı kişi sayılmalı → 11. deneme sınırı aşar
        $this->tryLogin('admin@ornek.test')->assertStatus(429);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // (c) Giriş denemeleri ajan API'sini düşürmez
    // ─────────────────────────────────────────────────────────────────────────

    public function test_giris_denemeleri_dev_apiyi_429a_dusurmez(): void
    {
        $p = $this->project();
        $this->user();

        for ($i = 1; $i <= 10; $i++) {
            $this->tryLogin('admin@ornek.test')->assertStatus(401);
        }
        $this->tryLogin('admin@ornek.test')->assertStatus(429);   // giriş kapandı

        // Ajan API'si etkilenmemeli — hem çalışmalı hem sayacı bozulmamalı
        $res = $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos');
        $res->assertOk();
        $this->assertSame(119, (int) $res->headers->get('X-RateLimit-Remaining'));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // (d) Portal sayacı girişi (ve dev API'yi) etkilemez
    // ─────────────────────────────────────────────────────────────────────────

    public function test_portal_sayaci_girisi_ve_dev_apiyi_etkilemez(): void
    {
        $p = $this->project();
        $url = $this->portalUrl($p);
        $this->user();

        // Portal sınırı 30/dk: 30 istek + 1 taşan istek
        for ($i = 1; $i <= 30; $i++) {
            $this->getJson($url)->assertOk();
        }
        $this->getJson($url)->assertStatus(429);

        // Aynı IP'den giriş ve ajan API'si açık kalmalı
        $this->postJson('/api/admin/login', [
            'email' => 'admin@ornek.test',
            'password' => 'dogru-parola',
        ])->assertOk();

        $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos')->assertOk();
    }

    public function test_portal_sayaci_musteri_bazinda_ayrilir(): void
    {
        $a = $this->project(['name' => 'A müşterisi']);
        $b = $this->project(['name' => 'B müşterisi']);
        $urlA = $this->portalUrl($a);
        $urlB = $this->portalUrl($b);

        for ($i = 1; $i <= 30; $i++) {
            $this->getJson($urlA)->assertOk();
        }
        $this->getJson($urlA)->assertStatus(429);

        // B müşterisinin portalı A'nın trafiğinden etkilenmemeli
        $res = $this->getJson($urlB);
        $res->assertOk();
        $res->assertHeader('X-RateLimit-Limit', 30);
        $this->assertSame(29, (int) $res->headers->get('X-RateLimit-Remaining'));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Sınır değerleri korundu mu? (regresyon: "yalnız sayaçları ayır" kuralı)
    // ─────────────────────────────────────────────────────────────────────────

    public function test_sinir_degerleri_degismedi(): void
    {
        $p = $this->project();

        $dev = $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos');
        $dev->assertHeader('X-RateLimit-Limit', 120);

        $portal = $this->getJson($this->portalUrl($p));
        $portal->assertHeader('X-RateLimit-Limit', 30);

        // Giriş: iki limit var; Laravel başlıkta EN SIKI olanı (kalan hakkı en az)
        // gösterir → kişisel sınır 10. IP tavanı (30) ayrı testte kanıtlandı.
        $login = $this->tryLogin('kimse@ornek.test');
        $login->assertHeader('X-RateLimit-Limit', 10);
        $this->assertSame(9, (int) $login->headers->get('X-RateLimit-Remaining'));

        // Kayıt: 5/dk
        $reg = $this->postJson('/api/admin/register', []);
        $reg->assertHeader('X-RateLimit-Limit', 5);
    }

    public function test_kayit_sayaci_girisden_ayridir(): void
    {
        // 5 kayıt denemesi (doğrulama hatası) sınırı doldurur
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/admin/register', [])->assertStatus(422);
        }
        $this->postJson('/api/admin/register', [])->assertStatus(429);

        // Giriş etkilenmemeli
        $this->tryLogin('kimse@ornek.test')->assertStatus(401);
    }

    public function test_telegram_webhook_sayaci_ayridir(): void
    {
        $this->user();

        for ($i = 1; $i <= 20; $i++) {
            $this->postJson('/api/telegram/webhook', ['update_id' => $i]);
        }

        $res = $this->postJson('/api/admin/login', [
            'email' => 'admin@ornek.test',
            'password' => 'dogru-parola',
        ]);
        $res->assertOk();
    }

    /**
     * Adlandırılmış limiter kayıtlı değilse Laravel MissingRateLimiterException
     * atar (500). Rotalarda kullanılan HER ad gerçekten tanımlı olmalı.
     */
    public function test_rotalarda_kullanilan_tum_limiter_adlari_tanimli(): void
    {
        $limiter = app(\Illuminate\Cache\RateLimiter::class);

        $adlar = [];
        foreach (app('router')->getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $m) {
                if (is_string($m) && str_starts_with($m, 'throttle:')) {
                    $arg = substr($m, strlen('throttle:'));
                    // Sayısal biçim (throttle:60,1) adlandırılmış limiter değildir
                    if (!preg_match('/^\d/', $arg)) {
                        $adlar[$arg] = true;
                    }
                }
            }
        }

        $this->assertNotEmpty($adlar, 'Adlandırılmış limiter kullanılmıyor — dikiş kopmuş olabilir.');

        foreach (array_keys($adlar) as $ad) {
            $this->assertNotNull($limiter->limiter($ad), "Tanımsız limiter: {$ad}");
        }

        // Satır içi paylaşımlı sayaca DÖNÜLMEDİĞİ de kilitlenir
        $this->assertArrayHasKey('login', $adlar);
        $this->assertArrayHasKey('dev-api', $adlar);
        $this->assertArrayHasKey('portal', $adlar);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // İstem işi (docs/ISTEM-ISI.md): dpi_ iş anahtarı ve /api/istem kendi kovalarında
    // ─────────────────────────────────────────────────────────────────────────

    public function test_istem_is_anahtari_kendi_kovasinda_akar_gecersizi_ip_kovasinda(): void
    {
        config(['istem_isleri.enabled' => true]);
        $p = $this->project(['name' => 'İstem projesi']);
        $p->forceFill(['kind' => Project::KIND_PROMPT])->save();
        PromptJob::create(['project_id' => $p->id, 'idempotency_key' => 'k:1', 'type' => 'okul.test', 'model' => 'opus',
            'effort' => 'low', 'output' => 'json', 'system' => 's', 'message' => 'm', 'content_hash' => str_repeat('0', 64),
            'status' => PromptJob::QUEUED, 'available_at' => now(), 'expires_at' => now()->addDay()]);
        $key = $this->postJson('/api/dev/claim', [], ['X-API-Key' => $p->api_key, 'X-Runner-Id' => 'runner-aaaaaaaaaaaaaaaa',
            'X-Runner-Capabilities' => 'prompt_v1'])->assertOk()->json('attempt.key');
        $sahte = ['X-API-Key' => 'dpi_' . str_repeat('0', 48)];

        $gecersiz = $this->postJson('/api/dev/attempts/renew', [], $sahte)->assertStatus(401);
        $this->assertSame(119, (int) $gecersiz->headers->get('X-RateLimit-Remaining'));
        $gecerli = $this->postJson('/api/dev/attempts/renew', [], ['X-API-Key' => $key])->assertOk();
        $gecerli->assertHeader('X-RateLimit-Limit', 120);
        $this->assertSame(119, (int) $gecerli->headers->get('X-RateLimit-Remaining'), 'istem iş anahtarı IP kovasını paylaşmaz');

        $this->assertSame(118, (int) $this->postJson('/api/dev/attempts/renew', [], $sahte)->headers->get('X-RateLimit-Remaining'),
            'doğrulanmayan dpi_ anahtarı kendi kovasını açamaz');
        $this->assertSame(118, (int) $this->postJson('/api/dev/attempts/renew', [], ['X-API-Key' => $key])->headers->get('X-RateLimit-Remaining'));
    }

    public function test_istem_api_anahtar_basina_kendi_sayacinda_satir_ici_sinirla_paylasilmaz(): void
    {
        config(['istem_isleri.enabled' => true, 'mcp_ai.enabled' => true]);
        $u = User::factory()->subscribed()->create();
        $p = $this->project(['name' => 'İstem projesi', 'created_by' => $u->id]);
        $p->forceFill(['kind' => Project::KIND_PROMPT])->save();
        $t1 = AiKey::issue($u, 'Okul', ['prompt_jobs'], [$p->id])[1];
        $t2 = AiKey::issue($u, 'İkinci', ['prompt_jobs'], [$p->id])[1];

        // Aynı IP'den satır içi sınırlı uca trafik: eskiden /api/istem ile aynı kovaydı (throttle:120,1)
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/sure/olaylar', [])->assertStatus(401);
        }

        // Geçersiz anahtarlar istem sınırlayıcısının ortak IP kovasında (rastgele anahtarla kova açılamaz)
        $g1 = $this->getJson('/api/istem/isler', ['Authorization' => 'Bearer dak_yanlis_anahtar_000000000001'])->assertStatus(401);
        $g2 = $this->getJson('/api/istem/isler', ['Authorization' => 'Bearer dak_yanlis_anahtar_000000000002'])->assertStatus(401);
        $g1->assertHeader('X-RateLimit-Limit', 120);
        $this->assertSame([119, 118], [(int) $g1->headers->get('X-RateLimit-Remaining'), (int) $g2->headers->get('X-RateLimit-Remaining')],
            'satır içi sınırın trafiği istem sayacını tüketmez');
        // Satır içi sınırlı uç da istem trafiğinden etkilenmez (5 istek + bu = 6)
        $this->assertSame(114, (int) $this->postJson('/api/sure/olaylar', [])->headers->get('X-RateLimit-Remaining'));

        // Geçerli anahtar kendi sayacında; her anahtarın sayacı ayrı
        $ilk = $this->getJson('/api/istem/isler', ['Authorization' => "Bearer {$t1}"])->assertOk();
        $this->assertSame(119, (int) $ilk->headers->get('X-RateLimit-Remaining'), 'geçersiz anahtar trafiği geçerli anahtarı etkilemez');
        $this->assertSame(119, (int) $this->getJson('/api/istem/isler', ['Authorization' => "Bearer {$t2}"])->headers->get('X-RateLimit-Remaining'),
            'her anahtarın kendi sayacı');
        $this->assertSame(118, (int) $this->getJson('/api/istem/isler', ['Authorization' => "Bearer {$t1}"])->headers->get('X-RateLimit-Remaining'));
    }
}
