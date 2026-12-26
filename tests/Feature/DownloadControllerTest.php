<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Masaüstü indirme uçları — /api/downloads.
 *
 * Paketler (acr-claw-mac.dmg / acr-claw-linux.tar.gz) downloads diskinde durur (canlıda S3 claw-storage,
 * önek downloads/; 11.10.2026 öncesi JuiceFS storage/app/downloads) ve scripts/build-downloads.sh ile üretilip
 * indirme:yukle ile yüklenir. Bu test, uçların dosya adı / sürüm sözleşmesini ve imzalı indirme akışını kilitler.
 *
 * Veritabanına DOKUNMAZ: kullanıcı kaydedilmeden oturuma alınır ve her testte
 * sorgu sayısının sıfır kaldığı doğrulanır (DB'siz saf test — harness gerekmez).
 */
class DownloadControllerTest extends TestCase
{
    private int $queries = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Gerçek depoya dokunmamak için sahte downloads diski
        Storage::fake('downloads');

        DB::listen(function () {
            $this->queries++;
        });
    }

    protected function tearDown(): void
    {
        $this->assertSame(0, $this->queries, 'İndirme uçları veritabanına dokunmamalı');

        parent::tearDown();
    }

    private function user(int $id = 42): User
    {
        $user = new User(['name' => 'İndiren', 'email' => "u{$id}@example.com", 'role' => 'user']);
        $user->id = $id;

        return $user;
    }

    private function putPackage(string $filename, string $content): void
    {
        Storage::disk('downloads')->put($filename, $content);
    }

    // ── Liste ────────────────────────────────────────────────────────────────

    public function test_liste_iki_platformu_guncel_surum_ve_dosya_adiyla_doner(): void
    {
        $res = $this->getJson('/api/downloads')->assertOk();

        $res->assertJsonPath('downloads.mac.filename', 'acr-claw-mac.dmg')
            ->assertJsonPath('downloads.mac.version', '1.5.0')
            ->assertJsonPath('downloads.ubuntu.filename', 'acr-claw-linux.tar.gz')
            ->assertJsonPath('downloads.ubuntu.version', '1.5.0');
    }

    // ── Kimlik ───────────────────────────────────────────────────────────────

    public function test_girissiz_indirme_401(): void
    {
        $this->getJson('/api/downloads/mac')->assertStatus(401);
    }

    public function test_bilinmeyen_platform_404(): void
    {
        $this->actingAs($this->user(), 'web')
            ->getJson('/api/downloads/windows')
            ->assertStatus(404);
    }

    public function test_dosya_yoksa_hazirlaniyor_yaniti(): void
    {
        $this->actingAs($this->user(), 'web')
            ->getJson('/api/downloads/ubuntu')
            ->assertStatus(404)
            ->assertJsonPath('coming_soon', true);
    }

    // ── İmzalı indirme akışı ────────────────────────────────────────────────

    public function test_imzali_baglanti_paketi_dosya_adiyla_indirir(): void
    {
        $this->putPackage('acr-claw-linux.tar.gz', 'tar-icerigi');
        $user = $this->user();

        $url = $this->actingAs($user, 'web')
            ->getJson('/api/downloads/ubuntu')
            ->assertOk()
            ->assertJsonPath('download.version', '1.5.0')
            ->json('url');

        $this->assertStringContainsString('/api/downloads/ubuntu/file?', $url);

        $res = $this->actingAs($user, 'web')->get($url);
        $res->assertOk();
        $this->assertStringContainsString('acr-claw-linux.tar.gz', $res->headers->get('content-disposition'));
        $this->assertSame('tar-icerigi', $res->streamedContent());
    }

    public function test_baska_kullanicinin_baglantisi_reddedilir(): void
    {
        $this->putPackage('acr-claw-mac.dmg', 'dmg-icerigi');

        $url = $this->actingAs($this->user(42), 'web')
            ->getJson('/api/downloads/mac')
            ->assertOk()
            ->json('url');

        // Bağlantı 42'ye imzalı; 43 kullanamaz (uid sorgu parametresine güvenilmez)
        $this->actingAs($this->user(43), 'web')->get($url)->assertStatus(403);
    }

    public function test_suresi_dolmus_baglanti_reddedilir(): void
    {
        $this->putPackage('acr-claw-mac.dmg', 'dmg-icerigi');
        $user = $this->user();
        $ts = now()->subHours(2)->timestamp;
        $token = hash_hmac('sha256', "{$user->id}:mac:{$ts}", config('app.key'));

        $this->actingAs($user, 'web')
            ->get("/api/downloads/mac/file?token={$token}&ts={$ts}")
            ->assertStatus(403);
    }
}
