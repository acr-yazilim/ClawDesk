<?php

namespace Tests\Feature;

use App\Console\Commands\LogAnalyzerCommand;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LogAnalyzerCommandTest extends TestCase
{
    private string $dir;
    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.gemini.key' => 'test-gemini-key',
            'services.acr_claw.url' => 'https://claw.test/api/dev',
            'services.acr_claw.key' => 'test-claw-key',
        ]);

        $this->dir = sys_get_temp_dir() . '/log-analyzer-test-' . uniqid();
        mkdir($this->dir);
        $this->logFile = $this->dir . '/laravel-' . now()->format('Y-m-d') . '.log';
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function fakeSuccess(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Analiz sonucu']]]]],
            ]),
            'claw.test/*' => Http::response(['success' => true], 201),
        ]);
    }

    public function test_uyari_hata_olmayan_parca_gemini_ye_gitmez_ve_okunan_yer_ilerler(): void
    {
        $this->fakeSuccess();
        $content = "[2026-10-25 12:00:00] production.INFO: kuyruk bitti\n[2026-10-25 12:00:01] production.DEBUG: ayrinti\n";
        file_put_contents($this->logFile, $content);

        $this->artisan('logs:analyze', ['--dir' => $this->dir])->assertExitCode(0);
        $this->artisan('logs:analyze', ['--dir' => $this->dir])->assertExitCode(0);

        Http::assertNothingSent();
        $key = 'logs:analyze:offset:' . gethostname() . ':' . basename($this->logFile);
        $this->assertSame(strlen($content), (int) Cache::get($key, 0), 'Yalnız INFO olan parça okunmuş sayılmalı');
    }

    public function test_analiz_pro_degil_ayardaki_izleme_modeline_gider(): void
    {
        $this->fakeSuccess();
        file_put_contents($this->logFile, "ERROR: model-denetimi\n");

        $this->artisan('logs:analyze', ['--dir' => $this->dir])->assertExitCode(0);

        $model = (string) config('services.gemini.izleme_modeli');
        $this->assertStringNotContainsStringIgnoringCase('pro', $model);
        Http::assertSent(fn ($r) => str_contains($r->url(), "/models/{$model}:generateContent"));
    }

    public function test_seviye_suzgeci_yalniz_uyari_ve_ustunu_tanir(): void
    {
        foreach (['production.ERROR: x', 'ERROR: x', 'local.WARNING: y', 'production.CRITICAL: z', 'EMERGENCY: w'] as $satir) {
            $this->assertNotSame([], LogAnalyzerCommand::kayitlar($satir), $satir);
        }
        foreach (['production.INFO: ok', 'production.DEBUG: d', 'production.NOTICE: n', 'errorless info',
            '[2026-10-25 12:00:00] production.INFO: ERROR sözcüğü geçen bilgi',
            '#12 '.base_path('vendor/Foo.php').'(81): ERROR: yığın izi', '[stacktrace]'] as $satir) {
            $this->assertSame([], LogAnalyzerCommand::kayitlar($satir), $satir);
        }
    }

    public function test_log_file_is_not_truncated_and_todo_created(): void
    {
        $this->fakeSuccess();
        $content = "[2026-07-17 12:00:00] production.ERROR: Something failed at Foo.php:42\n";
        file_put_contents($this->logFile, $content);

        $this->artisan('logs:analyze', ['--dir' => $this->dir])->assertExitCode(0);

        $this->assertSame($content, file_get_contents($this->logFile), 'Log dosyası truncate edilmemeli');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'claw.test')
            && $r['title'] === 'Sistem Hatası (Log Otomasyonu): ERROR Something failed at Foo.php:42');
    }

    public function test_second_run_does_not_reanalyze_consumed_content(): void
    {
        $this->fakeSuccess();
        file_put_contents($this->logFile, "[2026-07-17 12:00:00] production.ERROR: once\n");

        $this->artisan('logs:analyze', ['--dir' => $this->dir])->assertExitCode(0);
        $this->artisan('logs:analyze', ['--dir' => $this->dir])->assertExitCode(0);

        $gemini = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'generativelanguage'));
        $this->assertCount(1, $gemini, 'Aynı içerik ikinci koşuda yeniden analiz edilmemeli');
    }

    public function test_only_new_content_is_analyzed_on_append(): void
    {
        $this->fakeSuccess();
        file_put_contents($this->logFile, "ERROR: first\n");
        $this->artisan('logs:analyze', ['--dir' => $this->dir]);

        file_put_contents($this->logFile, "ERROR: second-unique-marker\n", FILE_APPEND);
        $this->artisan('logs:analyze', ['--dir' => $this->dir]);

        $bodies = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'generativelanguage'))
            ->map(fn ($pair) => $pair[0]->body());
        $this->assertCount(2, $bodies);
        $this->assertStringNotContainsString('second-unique-marker', $bodies->first());
        $this->assertStringContainsString('second-unique-marker', $bodies->last());
        $this->assertStringNotContainsString('ERROR: first', $bodies->last(), 'İkinci koşu eski içeriği tekrar göndermemeli');
    }

    public function test_offset_not_advanced_when_gemini_fails(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response('err', 500)]);
        $content = "ERROR: retry-me\n";
        file_put_contents($this->logFile, $content);

        $this->artisan('logs:analyze', ['--dir' => $this->dir])->assertExitCode(0);

        $this->assertSame($content, file_get_contents($this->logFile));
        // hostname'siz ad her düğümde ayrı dosya → sayaç anahtarına hostname girer
        $key = 'logs:analyze:offset:' . gethostname() . ':' . basename($this->logFile);
        $this->assertSame(0, (int) Cache::get($key, 0), 'Analiz başarısızsa offset ilerlememeli');
    }

    public function test_secrets_are_redacted_before_sending(): void
    {
        $this->fakeSuccess();
        file_put_contents($this->logFile, "ERROR: db fail password=SuperGizli123 host\n");

        $this->artisan('logs:analyze', ['--dir' => $this->dir]);

        Http::assertSent(function ($r) {
            if (!str_contains($r->url(), 'generativelanguage')) return false;
            return !str_contains($r->body(), 'SuperGizli123') && str_contains($r->body(), '[REDACTED]');
        });
    }

    public function test_missing_gemini_key_does_not_consume_log(): void
    {
        config(['services.gemini.key' => null]);
        Http::fake();
        $content = "ERROR: keep-me\n";
        file_put_contents($this->logFile, $content);

        $this->artisan('logs:analyze', ['--dir' => $this->dir])->assertExitCode(1);

        $this->assertSame($content, file_get_contents($this->logFile));
        Http::assertNothingSent();
    }

    public function test_large_content_is_chunked_across_runs_without_gaps(): void
    {
        $this->fakeSuccess();
        // 4096 bayt sınırının üzerinde içerik: 200 satır × ~40 bayt ≈ 8KB
        $lines = [];
        for ($i = 1; $i <= 200; $i++) {
            // Harfli sıra adı: sayılar imzada "#" olduğu için sayılı satırlar tek hata türü sayılırdı
            $lines[] = 'ERROR: satir-' . strtr(sprintf('%03d', $i), '0123456789', 'abcdefghij') . " dolgu-metni-XXXXXXXXXX\n";
        }
        file_put_contents($this->logFile, implode('', $lines));

        // Yeterince koşunca TÜM içerik analizden geçmiş olmalı (tüketilip atlanmayan aralık)
        for ($run = 0; $run < 5; $run++) {
            $this->artisan('logs:analyze', ['--dir' => $this->dir]);
        }

        $sent = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'generativelanguage'))
            ->map(fn ($pair) => $pair[0]->body())
            ->implode('');
        $this->assertStringContainsString('satir-aab', $sent);
        $this->assertStringContainsString('satir-caa', $sent, 'Son satır da analiz edilmiş olmalı — tüketilen ama analiz edilmeyen aralık kalmamalı');
        $this->assertGreaterThan(1, collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'generativelanguage'))->count());
    }

    public function test_shrunken_file_resets_offset(): void
    {
        $this->fakeSuccess();
        file_put_contents($this->logFile, "ERROR: eski-uzun-icerik-bir-iki-uc\n");
        $this->artisan('logs:analyze', ['--dir' => $this->dir]);

        // Dosya küçülür (elle truncate/rotasyon senaryosu) → baştan analiz edilmeli
        file_put_contents($this->logFile, "ERROR: kisa\n");
        $this->artisan('logs:analyze', ['--dir' => $this->dir]);

        $bodies = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'generativelanguage'))
            ->map(fn ($pair) => $pair[0]->body());
        $this->assertCount(2, $bodies);
        $this->assertStringContainsString('ERROR: kisa', $bodies->last());
    }

    public function test_jwt_and_aws_keys_are_redacted(): void
    {
        $this->fakeSuccess();
        $jwt = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJVadQssw5c';
        file_put_contents($this->logFile, "ERROR: auth fail jwt={$jwt} aws=AKIAIOSFODNN7EXAMPLE\n");

        $this->artisan('logs:analyze', ['--dir' => $this->dir]);

        Http::assertSent(function ($r) {
            if (!str_contains($r->url(), 'generativelanguage')) return false;
            return !str_contains($r->body(), 'SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJVadQssw5c')
                && !str_contains($r->body(), 'AKIAIOSFODNN7EXAMPLE');
        });
    }

    public function test_kisisel_veri_gemini_ye_gitmez_ama_dosya_satir_korunur(): void
    {
        $this->fakeSuccess();
        $log = implode("\n", [
            "[2026-09-23 12:30:45] production.ERROR: SQLSTATE[22001]: String data, right truncated (Connection: mysql, SQL: insert into `todos` (`title`, `description`) values ('Gizli müşteri talebi', 'Ayşe\\'nin adresi Kadıköy'))",
            "[2026-09-23 12:30:46] production.ERROR: mail gönderilemedi: ayse.yilmaz@ornek.com.tr tel +90 532 123 45 67 ya da 05321234567",
            "[2026-09-23 12:30:47] production.WARNING: istek 203.0.113.42 ve 2001:db8:85a3:0000:0000:8a2e:0370:7334 adresinden, fe80::1ff:fe23:4567:890a",
            "[2026-09-23 12:30:48] production.ERROR: anahtar dpk_0123456789abcdef0123456789abcdef01234567 portal ppk_0123456789abcdef0123456789abcdef kod lnkabcdefghij0123456789a",
            "#0 ".base_path('app/Http/Controllers/Api/TodoApiController.php')."(287): store()",
        ]);
        file_put_contents($this->logFile, $log."\n");

        $this->artisan('logs:analyze', ['--dir' => $this->dir]);

        Http::assertSent(function ($r) {
            if (! str_contains($r->url(), 'generativelanguage')) {
                return false;
            }
            $body = json_decode($r->body(), true)['contents'][0]['parts'][0]['text'] ?? '';
            foreach (['Gizli müşteri talebi', 'Kadıköy', 'ayse.yilmaz@ornek.com.tr', '532 123 45 67', '05321234567',
                '203.0.113.42', '2001:db8:85a3', 'fe80::1ff', 'dpk_0123456789abcdef', 'ppk_0123456789abcdef', 'lnkabcdefghij0123456789a'] as $leak) {
                if (str_contains($body, $leak)) {
                    $this->fail("Kişisel veri Gemini'ye sızdı: {$leak}");
                }
            }
            // Analize gereken bilgi korunur
            $this->assertStringContainsString('[2026-09-23 12:30:45]', $body);
            $this->assertStringContainsString('TodoApiController.php(287)', $body);
            $this->assertStringContainsString('insert into `todos`', $body);
            $this->assertStringContainsString('[E-POSTA]', $body);
            $this->assertStringContainsString('[TELEFON]', $body);
            $this->assertStringContainsString('[IP]', $body);

            return true;
        });
    }

    public function test_legacy_single_log_file_is_also_analyzed(): void
    {
        $this->fakeSuccess();
        file_put_contents($this->dir . '/laravel.log', "ERROR: legacy-content\n");

        $this->artisan('logs:analyze', ['--dir' => $this->dir])->assertExitCode(0);

        Http::assertSent(fn ($r) => str_contains($r->url(), 'generativelanguage') && str_contains($r->body(), 'legacy-content'));
        $this->assertSame("ERROR: legacy-content\n", file_get_contents($this->dir . '/laravel.log'));
    }

    public function test_each_node_analyzes_only_its_own_hostnamed_files(): void
    {
        // 11.10.2026: storage/logs her düğümde yerel (JuiceFS kalktı), komut iki düğümde de koşar (onOneServer yok).
        // Başka düğümün dosyası (geçişte kopyalanmış olabilir) burada analiz EDİLMEZ — onu kendi düğümü analiz eder.
        $this->fakeSuccess();
        $today = now()->format('Y-m-d');
        $host = gethostname();
        $baska = $host === 'node-b' ? 'node-a' : 'node-b';
        file_put_contents($this->dir . "/laravel-{$host}-{$today}.log", "ERROR: hata-bu-dugum\n");
        file_put_contents($this->dir . "/laravel-{$baska}-{$today}.log", "ERROR: hata-baska-dugum\n");
        // Eski/başka güne ait dosya analiz edilmemeli
        file_put_contents($this->dir . "/laravel-{$host}-2020-01-01.log", "ERROR: cok-eski\n");

        $this->artisan('logs:analyze', ['--dir' => $this->dir])->assertExitCode(0);

        $sent = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'generativelanguage'))
            ->map(fn ($pair) => $pair[0]->body())
            ->implode('');
        $this->assertStringContainsString('hata-bu-dugum', $sent, 'bu düğümün dosyası analiz edilmeli');
        $this->assertStringNotContainsString('hata-baska-dugum', $sent, 'başka düğümün dosyası analiz edilmemeli');
        $this->assertStringNotContainsString('cok-eski', $sent, 'Eski tarihli dosya analiz edilmemeli');
    }

    public function test_offset_keys_hostnamed_unchanged_generic_names_get_hostname(): void
    {
        // Hostname'li dosyanın anahtarı geçişten önceki gibi dosya adı (sayaç kaybolmasın, mükerrer todo açılmasın);
        // laravel.log her düğümde ayrı dosya → anahtara hostname girer.
        $this->fakeSuccess();
        $today = now()->format('Y-m-d');
        $host = gethostname();
        file_put_contents($this->dir . "/laravel-{$host}-{$today}.log", "ERROR: a\n");
        file_put_contents($this->dir . '/laravel.log', "ERROR: bb\n");

        $this->artisan('logs:analyze', ['--dir' => $this->dir])->assertExitCode(0);

        $this->assertSame(strlen("ERROR: a\n"), (int) Cache::get("logs:analyze:offset:laravel-{$host}-{$today}.log"));
        $this->assertSame(strlen("ERROR: bb\n"), (int) Cache::get("logs:analyze:offset:{$host}:laravel.log"));
        $this->assertNull(Cache::get('logs:analyze:offset:laravel.log'), 'düğüme özgü olmayan ad ortak anahtar kullanmamalı');
    }

    public function test_schedule_runs_on_every_node_without_one_server(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command ?? '', 'logs:analyze'));
        $this->assertNotNull($event, 'logs:analyze zamanlanmış olmalı');
        $this->assertFalse($event->onOneServer, 'günlükler yerel: her düğüm kendi günlüğünü analiz etmeli');
    }

    // ── Tekrar süzgeci (27.10.2026: 6 ve 22 Ekim'de aynı kesinti 66 kopya iş açmıştı) ───────────────────────

    private function geminiCagrilari(): \Illuminate\Support\Collection
    {
        return collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'generativelanguage'));
    }

    private function acilanIsler(): \Illuminate\Support\Collection
    {
        return collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'claw.test'))->map(fn ($pair) => $pair[0]);
    }

    private function kilitHatasi(int $saniye, int $projeId): string
    {
        return sprintf("[2026-10-06 11:33:%02d] production.ERROR: SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction (Connection: mysql, SQL: update `projects` set `runner_last_seen_at` = 2026-10-06 11:32:%02d where `id` = %d) {\"exception\":\"[object] (Illuminate\\\\Database\\\\QueryException(code: HY000): SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded at ".base_path('vendor/laravel/framework/src/Illuminate/Database/Connection.php').":824)\"} []\n", $saniye, $saniye, $projeId)
            . "[stacktrace]\n#0 ".base_path('app/Services/RunnerPresence.php')."(42): update()\n#1 {main}\n\"} \n";
    }

    public function test_imza_sayi_kimlik_ve_zamani_yok_sayar_mesaji_ayirir(): void
    {
        $a = LogAnalyzerCommand::imza('ERROR', 'Lock wait (SQL: update `projects` set `x` = 2026-10-06 11:32:01 where `id` = 33)');
        $b = LogAnalyzerCommand::imza('ERROR', 'Lock wait (SQL: update `projects` set `x` = 2026-10-07 09:00:59 where `id` = 34)');
        $this->assertSame($a, $b);
        $this->assertSame(
            LogAnalyzerCommand::imza('ERROR', 'iş 9f8e7d6c-1234-4abc-9def-0123456789ab bulunamadı'),
            LogAnalyzerCommand::imza('ERROR', 'iş 00000000-aaaa-4bbb-8ccc-dddddddddddd bulunamadı'),
        );
        $this->assertNotSame($a, LogAnalyzerCommand::imza('WARNING', 'Lock wait (SQL: update `projects` set `x` = 1 where `id` = 33)'));
        $this->assertNotSame(LogAnalyzerCommand::imza('ERROR', 'Connection refused', 'RedisException'),
            LogAnalyzerCommand::imza('ERROR', 'Connection refused', 'PDOException'));
        $this->assertNotSame(LogAnalyzerCommand::imza('ERROR', 'Class "Redis" not found'),
            LogAnalyzerCommand::imza('ERROR', 'socket error on read socket'));
    }

    public function test_kayitlar_baglami_ayirir_istisna_yerini_okur_ve_tekillestirir(): void
    {
        $kayitlar = LogAnalyzerCommand::kayitlar($this->kilitHatasi(1, 33) . $this->kilitHatasi(2, 34)
            . "[2026-10-26 15:28:18] production.WARNING: Ofis özeti: imza reddi {\"sebep\":\"kaynak\",\"kaynak\":\"\",\"ip\":\"[IP]\"} \n");

        $this->assertCount(2, $kayitlar, 'Aynı kilit hatası iki kez yazılsa da tek tür');
        $kilit = array_values($kayitlar)[0];
        $this->assertSame('2026-10-06 11:33:01', $kilit['zaman']);
        $this->assertSame('ERROR', $kilit['seviye']);
        $this->assertStringEndsWith('where `id` = 33)', $kilit['mesaj']);
        $this->assertSame('Illuminate\Database\QueryException', $kilit['istisna']);
        $this->assertSame('vendor/laravel/framework/src/Illuminate/Database/Connection.php:824', $kilit['yer']);

        $uyari = array_values($kayitlar)[1];
        $this->assertSame('Ofis özeti: imza reddi', $uyari['mesaj'], 'Bağlam JSON\'u mesajdan atılır');
        $this->assertNull($uyari['istisna']);
    }

    public function test_ayni_kesinti_bircok_parcada_tek_is_acar(): void
    {
        $this->fakeSuccess();
        $icerik = '';
        for ($i = 0; $i < 40; $i++) {
            $icerik .= $this->kilitHatasi($i % 60, 30 + $i);
        }
        $this->assertGreaterThan(3 * 4096, strlen($icerik), 'Deneme içeriği birden çok parçaya bölünmeli');
        file_put_contents($this->logFile, $icerik);

        for ($run = 0; $run < 8; $run++) {
            $this->artisan('logs:analyze', ['--dir' => $this->dir])->assertExitCode(0);
        }

        $this->assertCount(1, $this->geminiCagrilari(), 'Aynı hata türü Gemini\'ye bir kez gider');
        $this->assertCount(1, $this->acilanIsler(), 'Aynı hata türü tek iş açar');
        $key = 'logs:analyze:offset:' . gethostname() . ':' . basename($this->logFile);
        $this->assertSame(strlen($icerik), (int) Cache::get($key), 'Bilinen hatalı parçalar da okunmuş sayılır');
    }

    public function test_yigin_izi_kuyrugu_tek_basina_is_acmaz(): void
    {
        $this->fakeSuccess();
        // Kayıt başı önceki parçada kalmış yığın izi (eski #541: "log, yığın izinin en alt kısmıdır")
        file_put_contents($this->logFile, "#29 ".base_path('vendor/laravel/framework/src/Illuminate/Pipeline/Pipeline.php')."(219): handle()\n#30 {main}\n\"} \n");

        $this->artisan('logs:analyze', ['--dir' => $this->dir])->assertExitCode(0);

        Http::assertNothingSent();
    }

    public function test_bilinen_hatanin_yaninda_yeni_tur_yeni_is_acar(): void
    {
        $this->fakeSuccess();
        file_put_contents($this->logFile, $this->kilitHatasi(1, 33));
        $this->artisan('logs:analyze', ['--dir' => $this->dir]);

        file_put_contents($this->logFile, $this->kilitHatasi(5, 33)
            . "[2026-10-06 11:40:00] production.ERROR: socket error on read socket {\"exception\":\"[object] (RedisException(code: 0): socket error on read socket at ".base_path('vendor/laravel/framework/src/Illuminate/Redis/Connections/Connection.php').":119)\"} []\n", FILE_APPEND);
        $this->artisan('logs:analyze', ['--dir' => $this->dir]);

        $isler = $this->acilanIsler()->values();
        $this->assertCount(2, $isler);
        $this->assertSame('Sistem Hatası (Log Otomasyonu): ERROR socket error on read socket', $isler[1]['title']);
        $aciklama = $isler[1]['description'];
        $this->assertStringContainsString('- [2026-10-06 11:40:00] ERROR socket error on read socket — RedisException, vendor/laravel/framework/src/Illuminate/Redis/Connections/Connection.php:119', $aciklama);
        $this->assertStringContainsString('daha önce bildirilmiş 1 hata türü', $aciklama);
        $this->assertStringNotContainsString('Lock wait', (string) strstr($aciklama, 'Aynı hata türü', true), 'Bilinen tür kayıt satırı olarak yazılmaz');
        $this->assertStringContainsString('Gemini Log Analizi Çıktısı', $aciklama);
    }

    public function test_pencere_bitince_yeniden_is_acar_ve_onceki_sayiyi_yazar(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'Analiz']]]]]]),
            'claw.test/*' => Http::response(['success' => true, 'todo' => ['id' => 501]], 201),
        ]);
        file_put_contents($this->logFile, $this->kilitHatasi(1, 33));
        $this->artisan('logs:analyze', ['--dir' => $this->dir]);
        file_put_contents($this->logFile, $this->kilitHatasi(2, 33), FILE_APPEND);
        $this->artisan('logs:analyze', ['--dir' => $this->dir]);
        $this->assertCount(1, $this->acilanIsler(), 'Pencere içinde ikinci iş yok');

        $this->travel(LogAnalyzerCommand::TEKRAR_PENCERESI_SAAT + 1)->hours();
        file_put_contents($this->dir . '/laravel-' . now()->format('Y-m-d') . '.log', $this->kilitHatasi(3, 33), FILE_APPEND);
        $this->artisan('logs:analyze', ['--dir' => $this->dir]);

        $isler = $this->acilanIsler()->values();
        $this->assertCount(2, $isler, 'Pencere bitince süren hata yeniden iş açar');
        $this->assertStringContainsString('önceki 24 saatte 1 kez daha görüldü, iş #501', $isler[1]['description']);
    }

    public function test_gemini_basarisizsa_imza_birakilir_ve_sonraki_kosu_is_acar(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push('err', 500)
                ->push(['candidates' => [['content' => ['parts' => [['text' => 'Analiz']]]]]]),
            'claw.test/*' => Http::response(['success' => true], 201),
        ]);
        file_put_contents($this->logFile, $this->kilitHatasi(1, 33));

        $this->artisan('logs:analyze', ['--dir' => $this->dir]);
        $this->assertCount(0, $this->acilanIsler());

        $this->artisan('logs:analyze', ['--dir' => $this->dir]);
        $this->assertCount(1, $this->acilanIsler(), 'Başarısız analizden sonra hata "bilinen" sayılıp yutulmamalı');
    }

    public function test_iki_dosyadaki_ayni_hata_tek_is_acar(): void
    {
        // İmza anahtarı düğüm adı taşımaz ve önbellek ortaktır: iki düğümün günlüğündeki aynı kesinti tek iş açar.
        $this->fakeSuccess();
        file_put_contents($this->logFile, $this->kilitHatasi(1, 33));
        file_put_contents($this->dir . '/laravel.log', $this->kilitHatasi(9, 34));

        $this->artisan('logs:analyze', ['--dir' => $this->dir])->assertExitCode(0);

        $this->assertCount(1, $this->acilanIsler());
    }
}
