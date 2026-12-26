<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\ClientPortalAccess;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use App\Services\TodoImages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * İş görsellerine (todos.images, public diskte todo-images/…) erişim yetkiye bağlıdır (16.11.2026).
 *
 * Eski durum: GET /storage/{yol} oturumsuz ve portaldan bağımsız herkese açıktı (Cache-Control: public); portal kapansa
 * ya da silinse de bağlantıyı bilen görseli açıyordu.
 *
 * Sözleşme:
 *   • Panel: GET /api/admin/todos/{id}/images/{n} — panel oturumu; yalnız projeyi gören kullanıcı.
 *   • Portal: GET /api/portal/{istemci}/p/{anahtar}/todos/{id}/images/{n} — portal anahtarı (ppk_ ya da pak_); yalnız o
 *     portalın işi. Portal kapanınca, silinince ya da kısa erişim kapanınca 404.
 *   • Runner: ajan API'si görsel yolunu kısa ömürlü imzayla verir ("todo-images/a.png?t=…&e=…&s=…"). Runner adresi eskisi
 *     gibi "/storage/" + yol diye kurar ve başlıksız `curl -s` ile çeker; yanıt yönlendirmez.
 *   • İmzasız /storage/… isteği 404.
 *   • Veritabanındaki eski kayıtlar (göreli yol) değişmeden çalışır.
 */
class TodoImageAccessTest extends TestCase
{
    use RefreshDatabase;

    private const YOL = 'todo-images/eski-kayit.png';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 1]]));
        Storage::fake('public')->put(self::YOL, 'PNGBAYT');
        Storage::disk('public')->put('todo-images/ikinci.jpg', 'JPGBAYT');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sahip(): User
    {
        return User::factory()->subscribed()->create(['role' => 'user']);
    }

    private function proje(User $sahip): Project
    {
        return Project::create(['name' => 'Mıknatıs', 'created_by' => $sahip->id, 'api_key' => Str::random(64), 'client_key' => Str::random(32)]);
    }

    /** Portal işi; görseller veritabanında eski kayıtlardaki gibi göreli yoldur. */
    private function is(Project $p, ?ClientPortal $portal = null, array $gorseller = [self::YOL, 'todo-images/ikinci.jpg']): Todo
    {
        return $p->todos()->create(['title' => 'Fotoğraflı sipariş', 'status' => 'open', 'priority' => 'medium', 'approved' => true,
            'portal_id' => $portal?->id, 'images' => $gorseller]);
    }

    private function portalAdresi(Project $p, string $anahtar, Todo $t, int $n = 0): string
    {
        return "/api/portal/{$p->client_key}/p/{$anahtar}/todos/{$t->id}/images/{$n}";
    }

    /** Runner'ın gördüğü görsel yolları (iş ayrıntısı; proje anahtarıyla). */
    private function runnerYollari(Project $p, Todo $t, ?string $anahtar = null): array
    {
        return $this->withHeader('X-API-Key', $anahtar ?? $p->api_key)->getJson("/api/dev/todos/{$t->id}")->assertOk()->json('todo.images');
    }

    /** Runner gibi: çerezsiz, başlıksız GET. */
    private function curl(string $yol)
    {
        return $this->flushHeaders()->get('/storage/'.$yol);
    }

    // ─── İmzasız bağlantı ───────────────────────────────────────────────────

    public function test_imzasiz_baglanti_gorseli_vermez(): void
    {
        $p = $this->proje($this->sahip());
        $this->is($p, $p->portals()->create(['name' => 'Müşteri']));

        $this->curl(self::YOL)->assertNotFound();
        $this->curl('todo-images/ikinci.jpg')->assertNotFound();
    }

    // ─── Runner ─────────────────────────────────────────────────────────────

    public function test_runner_imzali_yolla_gorseli_baslıksiz_ve_yonlendirmesiz_alir(): void
    {
        $p = $this->proje($this->sahip());
        $t = $this->is($p);

        $yollar = $this->runnerYollari($p, $t);

        $this->assertCount(2, $yollar);
        $this->assertStringStartsWith(self::YOL.'?', $yollar[0], 'runner adresi "/storage/" + yol diye kurar; yol başta kalmalı');
        $r = $this->curl($yollar[0])->assertOk();
        $this->assertSame('PNGBAYT', $r->streamedContent());
        $this->assertNull($r->headers->get('Location'), 'runner curl -s yönlendirme izlemez');
        $this->assertSame([], $r->headers->getCookies());
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', $r->headers->get('Cache-Control'));
        $this->assertSame('JPGBAYT', $this->curl($yollar[1])->assertOk()->streamedContent());
        $this->assertSame([self::YOL, 'todo-images/ikinci.jpg'], $t->fresh()->images, 'veritabanındaki yol değişmez');
    }

    public function test_s3_kipinde_de_yonlendirmez_baytlari_akitir(): void
    {
        config(['filesystems.disks.public.driver' => 's3']);
        Storage::fake('public')->put(self::YOL, 'S3BAYT');
        $p = $this->proje($this->sahip());

        $r = $this->curl($this->runnerYollari($p, $this->is($p, null, [self::YOL]))[0])->assertOk();

        $this->assertNull($r->headers->get('Location'));
        $this->assertSame('S3BAYT', $r->streamedContent());
    }

    public function test_is_kirasi_yaniti_ve_is_anahtari_da_imzali_yol_verir(): void
    {
        config(['kira.enabled' => true]);
        $p = $this->proje($this->sahip());
        $t = $this->is($p);

        $r = $this->postJson('/api/dev/claim', [], ['X-API-Key' => $p->api_key, 'X-Runner-Id' => 'runner-aaaaaaaaaaaaaaaa'])->assertOk();
        $r->assertJsonPath('claimed', true);
        $this->curl($r->json('todo.images.0'))->assertOk();

        $isAnahtari = $r->json('attempt.key');
        $this->assertStringStartsWith('dpa_', $isAnahtari);
        $this->curl($this->runnerYollari($p, $t, $isAnahtari)[0])->assertOk();
    }

    public function test_imza_baska_yola_baska_ise_tasinamaz_ve_suresi_dolar(): void
    {
        $p = $this->proje($this->sahip());
        $t = $this->is($p, null, [self::YOL]);
        $baska = $this->is($p, null, ['todo-images/ikinci.jpg']);
        [$yol, $sorgu] = explode('?', $this->runnerYollari($p, $t)[0], 2);
        parse_str($sorgu, $q);

        $this->curl('todo-images/ikinci.jpg?'.$sorgu)->assertNotFound();
        $this->curl($yol.'?'.http_build_query(['t' => $baska->id] + $q))->assertNotFound();
        $this->curl($yol.'?'.http_build_query(['e' => $q['e'] + 3600] + $q))->assertNotFound();
        $this->curl($yol.'?'.http_build_query(['s' => str_repeat('0', strlen($q['s']))] + $q))->assertNotFound();
        $this->curl($yol.'?'.http_build_query(['s' => ['dizi']] + $q))->assertNotFound();
        $this->curl($yol.'?'.$sorgu)->assertOk();

        Carbon::setTestNow(now()->addMinutes(TodoImages::IMZA_DAKIKA + 1));
        $this->curl($yol.'?'.$sorgu)->assertNotFound();
    }

    public function test_is_silinince_ya_da_gorsel_isten_cikinca_imzali_yol_olur(): void
    {
        $p = $this->proje($this->sahip());
        $t = $this->is($p);
        $yollar = $this->runnerYollari($p, $t);

        $t->update(['images' => ['todo-images/ikinci.jpg']]);
        $this->curl($yollar[0])->assertNotFound();
        $this->curl($yollar[1])->assertOk();

        $t->delete();
        $this->curl($yollar[1])->assertNotFound();
    }

    public function test_todo_images_disindaki_yol_imzalanmaz_ve_verilmez(): void
    {
        Storage::disk('public')->put('baska/sir.txt', 'SIR');
        $p = $this->proje($this->sahip());
        $t = $this->is($p, null, ['baska/sir.txt', 'todo-images/../baska/sir.txt', self::YOL]);

        $yollar = $this->runnerYollari($p, $t);

        $this->assertSame(['baska/sir.txt', 'todo-images/../baska/sir.txt'], array_slice($yollar, 0, 2), 'tanınmayan yol olduğu gibi kalır');
        $this->curl('baska/sir.txt')->assertNotFound();
        $this->curl('baska/sir.txt?'.explode('?', $yollar[2])[1])->assertNotFound();
        $sahip = $p->owner ?? User::find($p->created_by);
        $this->actingAs($sahip, 'web')->get("/api/admin/todos/{$t->id}/images/0")->assertNotFound();
        $this->actingAs($sahip, 'web')->get("/api/admin/todos/{$t->id}/images/1")->assertNotFound();
        $this->actingAs($sahip, 'web')->get("/api/admin/todos/{$t->id}/images/2")->assertOk();
    }

    public function test_ajan_yeni_ise_yalniz_kendi_projesindeki_gorseli_tasir(): void
    {
        Storage::disk('public')->put('todo-images/kurban.png', 'KURBAN');
        $kurban = $this->proje($this->sahip());
        $this->is($kurban, null, ['todo-images/kurban.png']);
        $p = $this->proje($this->sahip());
        $kaynak = $this->is($p, null, [self::YOL]);
        $imzali = $this->runnerYollari($p, $kaynak)[0];

        $yeni = $this->withHeader('X-API-Key', $p->api_key)->postJson('/api/dev/todos', ['title' => 'Hata kaydı',
            'images' => [$imzali, self::YOL, 'todo-images/kurban.png', 'baska/sir.txt', ['dizi'], 7]])->assertCreated()->json('todo.id');

        $this->assertSame([self::YOL], Todo::find($yeni)->images, 'imza atılır, yinelenen ve yabancı yol girmez');
        $this->curl($this->runnerYollari($p, Todo::find($yeni))[0])->assertOk();

        $bos = $this->withHeader('X-API-Key', $p->api_key)->postJson('/api/dev/todos', ['title' => 'Görselsiz',
            'images' => ['todo-images/kurban.png']])->assertCreated()->json('todo.id');
        $this->assertNull(Todo::find($bos)->images);
    }

    // ─── Panel ──────────────────────────────────────────────────────────────

    public function test_panelde_yalniz_projeyi_goren_kullanici_gorseli_acar(): void
    {
        $sahip = $this->sahip();
        $p = $this->proje($sahip);
        $t = $this->is($p);
        $adres = "/api/admin/todos/{$t->id}/images/";

        $this->getJson($adres.'0')->assertUnauthorized();

        $r = $this->actingAs($sahip, 'web')->get($adres.'0')->assertOk();
        $this->assertSame('PNGBAYT', $r->streamedContent());
        $this->assertStringContainsString('private', $r->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
        $this->assertSame('JPGBAYT', $this->get($adres.'1')->assertOk()->streamedContent());
        $this->get($adres.'2')->assertNotFound();

        $this->actingAs($this->sahip(), 'web')->get($adres.'0')->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'web')->get($adres.'0')->assertOk();
    }

    // ─── Portal ─────────────────────────────────────────────────────────────

    public function test_portal_sahibi_kendi_isinin_gorselini_acar_baska_portal_acamaz(): void
    {
        $p = $this->proje($this->sahip());
        $portal = $p->portals()->create(['name' => 'Müşteri']);
        $komsu = $p->portals()->create(['name' => 'Komşu']);
        $t = $this->is($p, $portal);
        $sahibinIsi = $this->is($p);

        $r = $this->get($this->portalAdresi($p, $portal->token, $t))->assertOk();
        $this->assertSame('PNGBAYT', $r->streamedContent());
        $this->assertStringContainsString('private', $r->headers->get('Cache-Control'));
        $this->get($this->portalAdresi($p, $portal->token, $t, 1))->assertOk();
        $this->get($this->portalAdresi($p, $portal->token, $t, 2))->assertNotFound();

        $this->get($this->portalAdresi($p, $komsu->token, $t))->assertNotFound();
        $this->get($this->portalAdresi($p, $portal->token, $sahibinIsi))->assertNotFound();
        $this->get($this->portalAdresi($p, 'ppk_yanlis', $t))->assertNotFound();
    }

    public function test_gorsel_istekleri_portalin_talep_payini_tuketmez(): void
    {
        $p = $this->proje($this->sahip());
        $portal = $p->portals()->create(['name' => 'Müşteri']);
        $t = $this->is($p, $portal);

        for ($i = 0; $i < 40; $i++) { // portal sınırı dakikada 30
            $this->get($this->portalAdresi($p, $portal->token, $t, $i % 2))->assertOk();
        }

        $this->getJson("/api/portal/{$p->client_key}/p/{$portal->token}")->assertOk();
    }

    public function test_kapanan_portalin_gorseli_acilmaz(): void
    {
        $p = $this->proje($this->sahip());
        $portal = $p->portals()->create(['name' => 'Müşteri']);
        $t = $this->is($p, $portal);
        $adres = $this->portalAdresi($p, $portal->token, $t);
        $this->get($adres)->assertOk();

        $portal->update(['is_active' => false]);

        $this->get($adres)->assertNotFound();
        $this->curl(self::YOL)->assertNotFound();
    }

    public function test_silinen_portalin_gorseli_acilmaz(): void
    {
        $sahip = $this->sahip();
        $p = $this->proje($sahip);
        $portal = $p->portals()->create(['name' => 'Müşteri']);
        $t = $this->is($p, $portal);
        $adres = $this->portalAdresi($p, $portal->token, $t);
        $this->get($adres)->assertOk();

        $this->actingAs($sahip, 'web')->deleteJson('/api/admin/portals/'.$portal->id)->assertOk();

        $this->flushHeaders()->get($adres)->assertNotFound();
        $this->curl(self::YOL)->assertNotFound();
    }

    public function test_kisa_erisim_gorseli_acar_kapaninca_acamaz(): void
    {
        $p = $this->proje($this->sahip());
        $portal = $p->portals()->create(['name' => 'Müşteri']);
        $t = $this->is($p, $portal);
        $anahtar = ClientPortalAccess::ONEK.bin2hex(random_bytes(20));
        $erisim = ClientPortalAccess::create(['portal_id' => $portal->id, 'token_hash' => ClientPortalAccess::ozet($anahtar),
            'person_ref' => 'acr:yetkili:1', 'expires_at' => now()->addHour()]);
        $adres = $this->portalAdresi($p, $anahtar, $t);

        $this->get($adres)->assertOk();

        $erisim->forceFill(['revoked_at' => now()])->save();
        $this->get($adres)->assertNotFound();
    }

    public function test_portal_yaniti_gorsel_yolunu_degil_sayisini_tasir(): void
    {
        $p = $this->proje($this->sahip());
        $portal = $p->portals()->create(['name' => 'Müşteri']);
        $this->is($p, $portal);

        $is = $this->getJson("/api/portal/{$p->client_key}/p/{$portal->token}")->assertOk()->json('todos.0');

        $this->assertSame(2, $is['image_count']);
        $this->assertArrayNotHasKey('images', $is);
    }
}
