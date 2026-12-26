<?php

namespace Tests\Feature;

use App\Http\Controllers\StorageFileController;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Dosya deposu JuiceFS yerine doğrudan S3 (11.10.2026, Aydın kararı; desen navlu-koop / haydi-spora).
 *
 * Neden bu testler var:
 *  · Disk ayarı iki kipli: AWS_BUCKET doluysa local/public/downloads diskleri S3 (private/, public/, downloads/
 *    önekleri), boşsa eskisi gibi yerel klasör. Yanlış kip = iki düğümden birine yazılan dosya ötekinde yok.
 *  · todos.images göreli yol (todo-images/<ad>) tutar; runner adresi "/storage/<yol>" diye kurar ve `curl -s` ile
 *    çeker, yönlendirme izlemez → rota S3'te de baytları kendisi akıtmalı (302 YOK). 16.11.2026'dan beri rota yalnız
 *    imzalı isteğe cevap verir (TodoImageAccessTest).
 *  · İndirme paketi yüklenince geri okunup SHA-256 ile doğrulanır (yarım/bozuk paket müşteriye gitmesin).
 * DB'ye dokunmaz (RefreshDatabase yok).
 */
class ObjectStorageTest extends TestCase
{
    // ─── Disk ayarı ────────────────────────────────────────────────────────

    /** config/filesystems.php'yi verilen AWS_BUCKET değeriyle yeniden değerlendirir. */
    private function ayar(?string $bucket): array
    {
        $eski = [$_SERVER['AWS_BUCKET'] ?? null, $_ENV['AWS_BUCKET'] ?? null, getenv('AWS_BUCKET')];
        $_SERVER['AWS_BUCKET'] = $_ENV['AWS_BUCKET'] = (string) $bucket;
        putenv('AWS_BUCKET='.$bucket);
        try {
            return require config_path('filesystems.php');
        } finally {
            [$s, $e, $p] = $eski;
            if ($s === null) {
                unset($_SERVER['AWS_BUCKET']);
            } else {
                $_SERVER['AWS_BUCKET'] = $s;
            }
            if ($e === null) {
                unset($_ENV['AWS_BUCKET']);
            } else {
                $_ENV['AWS_BUCKET'] = $e;
            }
            putenv($p === false ? 'AWS_BUCKET' : 'AWS_BUCKET='.$p);
        }
    }

    public function test_bucket_bossa_diskler_yerel_klasordur(): void
    {
        $d = $this->ayar('')['disks'];
        foreach (['local' => 'app/private', 'public' => 'app/public', 'downloads' => 'app/downloads'] as $disk => $kok) {
            $this->assertSame('local', $d[$disk]['driver'], $disk);
            $this->assertSame(storage_path($kok), $d[$disk]['root'], $disk);
        }
        $this->assertFalse($d['local']['serve'], 'serve açıkken Laravel /storage rotasını özel disk için bağlar (403)');
    }

    public function test_bucket_doluysa_diskler_ayni_bucketta_onekli_ve_ozel(): void
    {
        $d = $this->ayar('claw-storage')['disks'];
        foreach (['local' => 'private', 'public' => 'public', 'downloads' => 'downloads'] as $disk => $kok) {
            $this->assertSame('s3', $d[$disk]['driver'], $disk);
            $this->assertSame('claw-storage', $d[$disk]['bucket'], $disk);
            $this->assertSame($kok, $d[$disk]['root'], "$disk: önek storage/app altındaki klasörle aynı olmalı (kopya bire bir)");
            $this->assertSame('private', $d[$disk]['visibility'], $disk);
            $this->assertTrue($d[$disk]['throw'], "$disk: ağ hatası sessiz false dönmemeli");
        }
        $this->assertArrayNotHasKey('url', $d['public'], "S3'te disk->url() özel nesneye gider; adres /storage rotasıdır");
    }

    public function test_s3_kipinde_public_storage_bagi_kurulmaz(): void
    {
        $this->assertSame([], $this->ayar('claw-storage')['links'], 'bağ varsa nginx eski yerel dosyayı verir');
        $this->assertSame([public_path('storage') => storage_path('app/public')], $this->ayar('')['links']);
    }

    public function test_testler_her_zaman_yerel_diskte_kosar(): void
    {
        foreach (['local', 'public', 'downloads'] as $disk) {
            $this->assertSame('local', config("filesystems.disks.$disk.driver"), $disk);
        }
    }

    // ─── /storage/{path} rotası ────────────────────────────────────────────

    // İmzalı (runner) yolun S3 kipinde de yönlendirmeden akıttığı TodoImageAccessTest'te sınanır (veritabanı ister).

    public function test_imzasiz_istek_dosyayi_da_spa_gorunumunu_de_vermez(): void
    {
        config(['filesystems.disks.public.driver' => 's3']);
        Storage::fake('public')->put('todo-images/a1.png', 'PNGBAYT');

        $r = $this->get('/storage/todo-images/a1.png');

        $r->assertNotFound();
        $this->assertStringNotContainsString('PNGBAYT', (string) $r->getContent());
        $this->assertSame([], $r->headers->getCookies(), 'görsel isteği oturum çerezi üretmemeli');
    }

    public function test_olmayan_dosya_404(): void
    {
        Storage::fake('public');

        $this->get('/storage/todo-images/yok.png')->assertNotFound();
    }

    public function test_gizli_ya_da_goreli_yol_diske_sorulmadan_404(): void
    {
        $disk = Storage::fake('public');
        $disk->put('.env', 'SIR');
        $disk->put('a/.gizli', 'SIR');

        $this->get('/storage/.env')->assertNotFound();
        $this->get('/storage/a/.gizli')->assertNotFound();
        $this->get('/storage/a/%2e%2e/.env')->assertNotFound();
    }

    #[DataProvider('yollar')]
    public function test_gecerli_yol_kurali(string $yol, bool $beklenen): void
    {
        $this->assertSame($beklenen, StorageFileController::gecerliYol($yol));
    }

    public static function yollar(): array
    {
        return [
            'todo görseli' => ['todo-images/9f1c-uuid.png', true],
            'boş' => ['', false],
            'çift bölü' => ['a//b.png', false],
            'üst klasör' => ['../private/x.json', false],
            'ortada üst klasör' => ['todo-images/../../.env', false],
            'nokta' => ['./a.png', false],
            'gizli dosya' => ['.env', false],
            'gizli klasör' => ['a/.git/config', false],
            'ters bölü' => ['a\\..\\b', false],
        ];
    }

    // ─── depo:denetle ──────────────────────────────────────────────────────

    public function test_depo_denetle_yazar_okur_siler(): void
    {
        $disk = Storage::fake('public');

        $this->artisan('depo:denetle')->expectsOutputToContain('Depo yazılıyor ve okunuyor')->assertExitCode(0);
        $this->assertSame([], $disk->allFiles(), 'denetim dosyası kalmamalı');
    }

    public function test_depo_denetle_birak_ve_oku_iki_sunucu_arasi(): void
    {
        $disk = Storage::fake('public');

        $this->artisan('depo:denetle --birak')->assertExitCode(0);
        $dosyalar = $disk->allFiles();
        $this->assertCount(1, $dosyalar);
        $this->assertStringStartsWith('denetim/', $dosyalar[0]);

        $this->artisan('depo:denetle', ['--oku' => $dosyalar[0]])->assertExitCode(0);
        $this->assertSame([], $disk->allFiles());
    }

    public function test_depo_denetle_olmayan_ya_da_yabanci_dosyada_1(): void
    {
        $disk = Storage::fake('public');
        $disk->put('todo-images/x.png', 'png');

        $this->artisan('depo:denetle', ['--oku' => 'denetim/yok.txt'])->assertExitCode(1);
        $this->artisan('depo:denetle', ['--oku' => 'todo-images/x.png'])->assertExitCode(1);
        $this->assertTrue($disk->exists('todo-images/x.png'), 'denetim klasörü dışındaki dosya silinmemeli');
    }

    // ─── indirme:yukle ─────────────────────────────────────────────────────

    private function geciciPaket(string $icerik): string
    {
        $f = tempnam(sys_get_temp_dir(), 'claw-paket-');
        file_put_contents($f, $icerik);
        $this->beforeApplicationDestroyed(fn () => @unlink($f));

        return $f;
    }

    public function test_indirme_yukle_paketi_koyar_ve_geri_okuyarak_dogrular(): void
    {
        $disk = Storage::fake('downloads');
        $f = $this->geciciPaket('dmg-icerigi');

        $this->artisan('indirme:yukle', [
            'dosya' => $f, 'ad' => 'acr-claw-mac.dmg', '--sha256' => hash('sha256', 'dmg-icerigi'),
        ])->expectsOutputToContain('Yüklendi: acr-claw-mac.dmg')->assertExitCode(0);

        $this->assertSame('dmg-icerigi', $disk->get('acr-claw-mac.dmg'));
    }

    public function test_indirme_yukle_bilinmeyen_adi_reddeder(): void
    {
        $disk = Storage::fake('downloads');
        $f = $this->geciciPaket('x');

        $this->artisan('indirme:yukle', ['dosya' => $f, 'ad' => '../private/x.dmg'])->assertExitCode(1);
        $this->artisan('indirme:yukle', ['dosya' => $f, 'ad' => 'baska.zip'])->assertExitCode(1);
        $this->assertSame([], $disk->allFiles());
    }

    public function test_indirme_yukle_bozuk_kopyayi_yuklemez(): void
    {
        $disk = Storage::fake('downloads');
        $f = $this->geciciPaket('yarim-kopya');

        $this->artisan('indirme:yukle', [
            'dosya' => $f, 'ad' => 'acr-claw-linux.tar.gz', '--sha256' => hash('sha256', 'tam-paket'),
        ])->assertExitCode(1);

        $this->assertFalse($disk->exists('acr-claw-linux.tar.gz'), 'SHA tutmayan kopya diske yazılmamalı');
    }

    public function test_indirme_yukle_olmayan_dosyada_1(): void
    {
        Storage::fake('downloads');

        $this->artisan('indirme:yukle', ['dosya' => '/tmp/yok-'.uniqid(), 'ad' => 'acr-claw-mac.dmg'])->assertExitCode(1);
    }
}
