<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use App\Services\RunnerClaudeAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Runner'ın Claude ikilisi durumu — runner 1.3.6 (21.10.2026).
 *
 * Runner nabızla "claude" durum kodunu gönderir. "ok" değilse o tur claude işi almaz;
 * sunucu proje sahibinin Telegram'ına uyarı atar. Sözleşme:
 *   - aynı makine için uyarı 6 saatte bir (bekleme yalnız mesaj GİTTİYSE başlar),
 *   - "ok"a dönünce uyarı gitmişse BİR kez "düzeldi",
 *   - durum makine başına (X-Runner-Id): bir makinenin "ok"u ötekinin uyarısını kapatmaz,
 *   - alan yoksa (eski runner) hiçbir şey olmaz; biçimsiz kod 422.
 *
 * Runner 1.5.0: "havuz_tukendi" = ikili çalışıyor ama bütün Claude kimlikleri beklemede (kota ya da süresi biten
 * giriş). İletisi ve "düzeldi" metni ayrıdır (en erken açılış İstanbul saatiyle + giriş yenileme komutu). Havuz
 * beklemesi "ok" ile silinmez: salınımda en çok uyarı → düzeldi → 6 saat sessizlik → uyarı. Diğer kodlar aynen.
 *
 * Sahip başına sınır (Astra, 13.12.2026): bir sahibe 30 dakikada en çok bir uyarı iletisi gider (makine ve kod fark
 * etmez); "düzeldi" bu sınırdan etkilenmez ama yalnız uyarısı gerçekten gitmiş makinede gider.
 */
class RunnerClaudeAlertTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_TOKEN = '123456:PLATFORMTOKENabcdefghijklmnopqrstuvw';

    private const RUNNER_A = 'mac-aaaaaaaa-1111-2222-3333-444444444444';

    private const RUNNER_B = 'mac-bbbbbbbb-1111-2222-3333-444444444444';

    private bool $telegramUp = true;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake(fn () => $this->telegramUp
            ? Http::response(['ok' => true, 'result' => []])
            : Http::response(['ok' => false], 502));

        config([
            'services.telegram.bot_token' => self::PLATFORM_TOKEN,
            'services.telegram.admin_chat_id' => '999',
        ]);
    }

    private function owner(string $chatId = '555'): User
    {
        $u = User::factory()->subscribed()->create(['role' => 'user']);
        $u->notificationSettings()->create(['runner_watch_enabled' => true, 'runner_silent_minutes' => 15])
            ->bindChat($chatId);

        return $u;
    }

    private function project(User $owner): Project
    {
        return Project::create(['name' => 'Claude Projesi '.uniqid(), 'created_by' => $owner->id]);
    }

    private function beat(Project $p, ?string $claude, ?string $runnerId = self::RUNNER_A, array $extra = [])
    {
        $body = array_merge(['machine' => 'runner', 'os_type' => 'mac'], $extra);
        if ($claude !== null) {
            $body['claude'] = $claude;
        }
        $req = $this->withHeader('X-API-Key', $p->api_key);
        if ($runnerId !== null) {
            $req = $req->withHeader('X-Runner-Id', $runnerId);
        }

        return $req->postJson('/api/dev/heartbeat', $body);
    }

    /** Telegram'a giden mesajlar: [chat_id => [metin, ...]] */
    private function sent(): array
    {
        $out = [];
        foreach (Http::recorded() as [$request]) {
            if (str_contains($request->url(), 'api.telegram.org')) {
                $out[(string) ($request->data()['chat_id'] ?? '')][] = (string) ($request->data()['text'] ?? '');
            }
        }

        return $out;
    }

    public function test_hata_kodu_sahibine_telegram_uyarisi_atar(): void
    {
        $u = $this->owner('555');
        $p = $this->project($u);

        $this->beat($p, 'cozucu_hatasi')->assertOk()->assertJsonPath('ok', true);

        $sent = $this->sent();
        $this->assertCount(1, $sent['555'] ?? []);
        $this->assertStringContainsString("Claude'u çalıştıramıyor", $sent['555'][0]);
        $this->assertStringContainsString('uygun sürümde', $sent['555'][0]);
    }

    public function test_ayni_uyari_bekleme_suresinde_tekrarlanmaz(): void
    {
        $p = $this->project($this->owner('555'));

        $this->beat($p, 'cozucu_hatasi')->assertOk();
        $this->beat($p, 'cozucu_hatasi')->assertOk();
        $this->beat($p, 'bulunamadi')->assertOk();

        $this->assertCount(1, $this->sent()['555'] ?? []);
    }

    public function test_bekleme_bitince_uyari_yeniden_gider(): void
    {
        $p = $this->project($this->owner('555'));

        $this->beat($p, 'cozucu_hatasi')->assertOk();
        $this->travel(RunnerClaudeAlert::COOLDOWN_MINUTES + 1)->minutes();
        $this->beat($p, 'cozucu_hatasi')->assertOk();

        $this->assertCount(2, $this->sent()['555'] ?? []);
    }

    public function test_duzelince_bir_kez_duzeldi_mesaji(): void
    {
        $p = $this->project($this->owner('555'));

        $this->beat($p, 'cozucu_hatasi')->assertOk();
        $this->beat($p, 'ok')->assertOk();
        $this->beat($p, 'ok')->assertOk();

        $texts = $this->sent()['555'] ?? [];
        $this->assertCount(2, $texts);
        $this->assertStringContainsString('yeniden çalışıyor', $texts[1]);

        // Düzeldikten sonra yeniden bozulursa makine beklemesi sıfırlanmıştır: sahip sınırı (30 dk) dolunca hemen uyarır
        $this->travel(RunnerClaudeAlert::OWNER_LIMIT_MINUTES + 1)->minutes();
        $this->beat($p, 'calistirilamiyor')->assertOk();
        $this->assertCount(3, $this->sent()['555'] ?? []);
    }

    public function test_ok_onceden_uyari_yoksa_sessizdir(): void
    {
        $p = $this->project($this->owner('555'));

        $this->beat($p, 'ok')->assertOk();

        $this->assertSame([], $this->sent());
    }

    public function test_alan_yoksa_eski_runner_hicbir_sey_olmaz(): void
    {
        $p = $this->project($this->owner('555'));

        $this->beat($p, null)->assertOk();

        $this->assertSame([], $this->sent());
    }

    public function test_telegram_dusukse_bekleme_baslamaz_sonraki_nabizda_yeniden_denenir(): void
    {
        $p = $this->project($this->owner('555'));

        $this->telegramUp = false;
        $this->beat($p, 'cozucu_hatasi')->assertOk();
        $this->telegramUp = true;
        $this->beat($p, 'cozucu_hatasi')->assertOk();

        $this->assertCount(2, $this->sent()['555'] ?? [], 'ilk deneme (502) + ikinci deneme');

        // Gönderilemeyen uyarı "uyarı gitti" sayılmadı: ikinci deneme gitti, düzelince bir kez mesaj
        $this->beat($p, 'ok')->assertOk();
        $this->assertCount(3, $this->sent()['555'] ?? []);
    }

    public function test_durum_makine_basinadir(): void
    {
        $p = $this->project($this->owner('555'));

        $this->beat($p, 'cozucu_hatasi', self::RUNNER_A)->assertOk();
        // Öteki bilgisayar sağlıklı: A'nın uyarısı kapanmaz, "düzeldi" gitmez
        $this->beat($p, 'ok', self::RUNNER_B)->assertOk();
        $this->assertCount(1, $this->sent()['555'] ?? []);

        // B de bozulursa kendi uyarısı gider — sahip başına sınır (30 dk) dolduktan sonra
        $this->beat($p, 'bulunamadi', self::RUNNER_B)->assertOk();
        $this->assertCount(1, $this->sent()['555'] ?? [], 'sahip sınırı içinde ikinci uyarı yok');
        $this->travel(RunnerClaudeAlert::OWNER_LIMIT_MINUTES + 1)->minutes();
        $this->beat($p, 'bulunamadi', self::RUNNER_B)->assertOk();
        $this->assertCount(2, $this->sent()['555'] ?? []);
    }

    public function test_runner_kimligi_yoksa_kullanici_basina_tutulur(): void
    {
        $p = $this->project($this->owner('555'));

        $this->beat($p, 'cozucu_hatasi', null)->assertOk();
        $this->beat($p, 'cozucu_hatasi', null)->assertOk();
        $this->beat($p, 'ok', null)->assertOk();

        $this->assertCount(2, $this->sent()['555'] ?? []);
    }

    public function test_uyari_yalniz_projenin_sahibine_gider(): void
    {
        $a = $this->owner('111');
        $this->owner('222');

        $this->beat($this->project($a), 'cozucu_hatasi')->assertOk();

        $this->assertSame(['111'], array_map('strval', array_keys($this->sent())));
    }

    public function test_bilinmeyen_kod_genel_metinle_bildirilir(): void
    {
        $p = $this->project($this->owner('555'));

        $this->beat($p, 'yeni_bir_kod')->assertOk();

        $this->assertStringContainsString('Claude çalıştırılamıyor.', ($this->sent()['555'] ?? [''])[0]);
    }

    // ── Kimlik havuzu tükendi (runner 1.5.0) ────────────────────────────────

    public function test_havuz_tukendi_ayri_ileti_en_erken_acilis_istanbul_saatiyle_ve_giris_komutuyla(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-13 10:00:00', 'UTC'));
        $p = $this->project($this->owner('555'));
        $acilis = now()->addHours(2)->getTimestamp(); // 12:00 UTC = 15:00 İstanbul

        $this->beat($p, 'havuz_tukendi', self::RUNNER_A, ['pool_next_open' => $acilis])->assertOk();

        $text = ($this->sent()['555'] ?? [''])[0];
        $this->assertStringContainsString('Bütün Claude kimlikleri beklemede (kota dolu ya da girişin süresi bitmiş) — iş alınmıyor.', $text);
        $this->assertStringContainsString('En erken açılış: 13.12.2026 15:00 (İstanbul saati).', $text);
        $this->assertStringContainsString('CLAUDE_CONFIG_DIR=~/.claude-runner claude', $text);
        $this->assertStringContainsString('/login', $text);
        $this->assertStringNotContainsString("Claude'u çalıştıramıyor", $text, 'ikili iletisi kullanılmaz');
    }

    public function test_havuz_tukendi_acilis_saati_yoksa_ya_da_makul_degilse_saat_yazilmaz(): void
    {
        $a = $this->project($this->owner('555'));
        $this->beat($a, 'havuz_tukendi')->assertOk();
        $b = $this->project($this->owner('666'));
        // Biçim geçerli ama 30 gün sonrası: iletide gösterilmez (runner saati bozuk olabilir)
        $this->beat($b, 'havuz_tukendi', self::RUNNER_B, ['pool_next_open' => now()->addDays(30)->getTimestamp()])->assertOk();

        $sent = $this->sent();
        $this->assertStringContainsString('Bütün Claude kimlikleri beklemede', $sent['555'][0] ?? '');
        $this->assertStringNotContainsString('En erken açılış', $sent['555'][0] ?? '');
        $this->assertStringContainsString('Bütün Claude kimlikleri beklemede', $sent['666'][0] ?? '');
        $this->assertStringNotContainsString('En erken açılış', $sent['666'][0] ?? '');
    }

    public function test_havuz_saliniminda_uyari_duzeldi_sonra_6_saat_sessizlik(): void
    {
        $p = $this->project($this->owner('555'));

        // Tükendi → uyarı; aynı bekleme süresinde tekrar yok
        $this->beat($p, 'havuz_tukendi')->assertOk();
        $this->beat($p, 'havuz_tukendi')->assertOk();
        $this->assertCount(1, $this->sent()['555'] ?? []);

        // Kimlik beklemesi bitti → "ok" → bir kez "düzeldi" (havuz metniyle)
        $this->beat($p, 'ok')->assertOk();
        $this->beat($p, 'ok')->assertOk();
        $texts = $this->sent()['555'] ?? [];
        $this->assertCount(2, $texts, 'düzelince bir kez');
        $this->assertStringContainsString("Runner'ın Claude kimliklerinden en az biri yeniden kullanılabilir", $texts[1]);
        $this->assertStringNotContainsString("Claude'u yeniden çalışıyor", $texts[1], 'ikili düzeldi demez');

        // 1 saat sonra havuz yine tükendi (giriş hala bitmiş): bekleme sürüyor → ileti YOK
        $this->travel(60)->minutes();
        $this->beat($p, 'havuz_tukendi')->assertOk();
        $this->beat($p, 'ok')->assertOk();
        $this->assertCount(2, $this->sent()['555'] ?? [], 'bekleme sürerken uyarı ve düzeldi yok');

        // İlk uyarıdan 6 saat sonra tükendi → uyarı yeniden gider
        $this->travel(RunnerClaudeAlert::COOLDOWN_MINUTES - 60 + 1)->minutes();
        $this->beat($p, 'havuz_tukendi')->assertOk();
        $texts = $this->sent()['555'] ?? [];
        $this->assertCount(3, $texts);
        $this->assertStringContainsString('Bütün Claude kimlikleri beklemede', $texts[2]);
    }

    public function test_havuz_beklemesi_diger_kodlari_bekletmez(): void
    {
        $p = $this->project($this->owner('555'));

        $this->beat($p, 'havuz_tukendi')->assertOk();
        $this->beat($p, 'ok')->assertOk();
        // Havuz düzeldikten sonra ikili bozuldu: eski davranış — hemen uyarı (havuz beklemesi yalnız havuz kodunu tutar)
        $this->travel(60)->minutes();
        $this->beat($p, 'cozucu_hatasi')->assertOk();
        $texts = $this->sent()['555'] ?? [];
        $this->assertCount(3, $texts);
        $this->assertStringContainsString("Claude'u çalıştıramıyor", $texts[2]);

        // İkili düzelince eski "düzeldi" metni
        $this->beat($p, 'ok')->assertOk();
        $texts = $this->sent()['555'] ?? [];
        $this->assertCount(4, $texts);
        $this->assertStringContainsString("Runner'ın Claude'u yeniden çalışıyor", $texts[3]);
    }

    public function test_eski_surumun_etkin_bayragi_true_genel_duzeldi_metniyle_kapanir(): void
    {
        $u = $this->owner('555');
        $p = $this->project($u);
        // Yayından önce yazılmış etkin bayrak (kod değil, true) önbellekte kalmış olabilir
        \Illuminate\Support\Facades\Cache::put('runner_claude:active:'.$u->id.':'.self::RUNNER_A, true, now()->addDay());
        \Illuminate\Support\Facades\Cache::put('runner_claude:cooldown:'.$u->id.':'.self::RUNNER_A, true, now()->addHour());

        $this->beat($p, 'ok')->assertOk();
        $texts = $this->sent()['555'] ?? [];
        $this->assertCount(1, $texts);
        $this->assertStringContainsString("Runner'ın Claude'u yeniden çalışıyor", $texts[0]);

        // Genel bekleme silindi: yeni arıza hemen bildirilir
        $this->beat($p, 'bulunamadi')->assertOk();
        $this->assertCount(2, $this->sent()['555'] ?? []);
    }

    public function test_havuz_acilis_alani_ok_ve_diger_kodlarda_iletiyi_degistirmez(): void
    {
        $p = $this->project($this->owner('555'));

        $this->beat($p, 'ok', self::RUNNER_A, ['pool_next_open' => now()->addHour()->getTimestamp()])->assertOk();
        $this->assertSame([], $this->sent(), 'ok ile gelen açılış saati uyarı üretmez');

        $this->beat($p, 'cozucu_hatasi', self::RUNNER_A, ['pool_next_open' => now()->addHour()->getTimestamp()])->assertOk();
        $text = ($this->sent()['555'] ?? [''])[0];
        $this->assertStringContainsString("Claude'u çalıştıramıyor", $text);
        $this->assertStringNotContainsString('En erken açılış', $text);
    }

    public function test_havuz_acilis_alani_bicimsizse_422_eski_govde_etkilenmez(): void
    {
        $p = $this->project($this->owner('555'));

        $this->beat($p, 'havuz_tukendi', self::RUNNER_A, ['pool_next_open' => 'yarın'])->assertStatus(422);
        $this->beat($p, 'havuz_tukendi', self::RUNNER_A, ['pool_next_open' => -5])->assertStatus(422);
        $this->beat($p, 'havuz_tukendi', self::RUNNER_A, ['pool_next_open' => 99999999999])->assertStatus(422);
        $this->beat($p, 'havuz_tukendi', self::RUNNER_A, ['pool_next_open' => 1.5])->assertStatus(422);
        $this->assertSame([], $this->sent());

        // Eski runner (1.4.0) gövdesi: alan yok, aynen geçer
        $this->beat($p, 'cozucu_hatasi')->assertOk();
        $this->assertCount(1, $this->sent()['555'] ?? []);
    }

    // ── Sahip başına sınır (Astra, 13.12.2026) ──────────────────────────────

    public function test_bes_farkli_runner_kimligiyle_art_arda_bozuk_durum_tek_ileti(): void
    {
        $p = $this->project($this->owner('555'));
        foreach (['a', 'b', 'c', 'd', 'e'] as $i => $harf) {
            $kod = $i % 2 ? 'havuz_tukendi' : 'cozucu_hatasi';
            $this->beat($p, $kod, 'mac-'.str_repeat($harf, 8).'-1111-2222-3333-444444444444')->assertOk();
        }

        $this->assertCount(1, $this->sent()['555'] ?? [], 'kod ve makine fark etmeksizin 30 dakikada bir ileti');

        // Sınır dolunca sıradaki makinenin uyarısı gider
        $this->travel(RunnerClaudeAlert::OWNER_LIMIT_MINUTES + 1)->minutes();
        $this->beat($p, 'bulunamadi', 'mac-ffffffff-1111-2222-3333-444444444444')->assertOk();
        $this->assertCount(2, $this->sent()['555'] ?? []);
    }

    public function test_duzeldi_sahip_sinirindan_etkilenmez_ama_yalniz_uyarisi_gitmis_makinede_gider(): void
    {
        $p = $this->project($this->owner('555'));

        $this->beat($p, 'cozucu_hatasi', self::RUNNER_A)->assertOk();   // uyarı gider
        $this->beat($p, 'bulunamadi', self::RUNNER_B)->assertOk();      // sahip sınırı: gitmez
        $this->beat($p, 'ok', self::RUNNER_B)->assertOk();              // B'ye uyarı gitmedi: "düzeldi" de yok
        $this->assertCount(1, $this->sent()['555'] ?? []);

        $this->beat($p, 'ok', self::RUNNER_A)->assertOk();              // sınır içinde de "düzeldi" gider
        $texts = $this->sent()['555'] ?? [];
        $this->assertCount(2, $texts);
        $this->assertStringContainsString('yeniden çalışıyor', $texts[1]);
    }

    public function test_sahip_siniri_baska_sahibi_etkilemez(): void
    {
        $a = $this->project($this->owner('111'));
        $b = $this->project($this->owner('222'));

        $this->beat($a, 'cozucu_hatasi')->assertOk();
        $this->beat($b, 'cozucu_hatasi')->assertOk();

        $sent = $this->sent();
        $this->assertCount(1, $sent['111'] ?? []);
        $this->assertCount(1, $sent['222'] ?? []);
    }

    public function test_bicimsiz_kod_reddedilir(): void
    {
        $p = $this->project($this->owner('555'));

        $this->beat($p, 'Kod<b>')->assertStatus(422);
        $this->beat($p, str_repeat('a', 41))->assertStatus(422);

        $this->assertSame([], $this->sent());
    }
}
