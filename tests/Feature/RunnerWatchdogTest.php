<?php

namespace Tests\Feature;

use App\Console\Commands\RunnerWatchdogCommand;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Runner bekçisi (runner:watchdog) — KULLANICI BAŞINA sözleşme (23.09.2026).
 *
 *   1) SESSİZLİK — kullanıcının runner'ının en taze damgası (proje bazlı
 *      runner_last_seen_at) kullanıcının eşiğinden eskiyse VE bekleyen iş varsa
 *      uyarı KULLANICININ KENDİ Telegram'ına gider. Hiç görülmemiş runner
 *      izlenmez. Kullanıcı bekçiyi kapatabilir, eşiği değiştirebilir.
 *   2) TAKILI İŞ — 3 saattir kıpırdamayan in_progress iş projenin sahibine.
 *   3) İZOLASYON — bir kullanıcının runner'ı diğerininkini "canlı" göstermez;
 *      başkasının uyarısı başkasına gitmez; iş içeriği yöneticiye akmaz.
 *
 * Anti-spam: kullanıcı başına 60 dk cooldown; dönünce BİR kez "geri geldi".
 */
class RunnerWatchdogTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_TOKEN = '123456:PLATFORMTOKENabcdefghijklmnopqrstuvw';

    /** Telegram'ın o anki cevabı (Http::fake'te ilk kayıt kazandığı için bayrakla seçilir). */
    private bool $telegramUp = true;

    protected function setUp(): void
    {
        parent::setUp();

        // Telegram gerçek isteği ASLA çıkmasın: fake + stray koruması.
        Http::preventStrayRequests();
        Http::fake(fn () => $this->telegramUp
            ? Http::response(['ok' => true, 'result' => []])
            : Http::response(['ok' => false], 502));

        config([
            'services.telegram.bot_token' => self::PLATFORM_TOKEN,
            'services.telegram.admin_chat_id' => '999',
        ]);
    }

    // ── Yardımcılar ──────────────────────────────────────────────────────────

    /** Telegram'ı platform botuyla bağlı kullanıcı. */
    private function user(string $chatId = '555', array $settings = [], string $role = 'user'): User
    {
        $u = User::factory()->create(['role' => $role]);
        $s = $u->notificationSettings()->create(array_merge(
            ['runner_watch_enabled' => true, 'runner_silent_minutes' => 15],
            $settings
        ));
        if ($chatId !== '') {
            $s->bindChat($chatId);
        }

        return $u;
    }

    private function project(?User $owner, ?int $seenMinutesAgo): Project
    {
        $p = Project::create(['name' => 'Bekçi Projesi '.uniqid(), 'created_by' => $owner?->id]);
        DB::table('projects')->where('id', $p->id)->update([
            'runner_last_seen_at' => $seenMinutesAgo === null ? null : now()->subMinutes($seenMinutesAgo),
        ]);

        return $p->fresh();
    }

    private function todo(Project $p, array $attrs = []): Todo
    {
        return $p->todos()->create(array_merge([
            'title' => 'Bekleyen iş',
            'status' => 'open',
            'priority' => 'medium',
            'approved' => true,
        ], $attrs));
    }

    /** Eloquent save() updated_at'i ezdiği için doğrudan sorgu ile geriye çekilir. */
    private function ageTodo(Todo $todo, int $hoursAgo): void
    {
        DB::table('todos')->where('id', $todo->id)->update(['updated_at' => now()->subHours($hoursAgo)]);
    }

    private function addComment(Todo $todo, int $hoursAgo): void
    {
        $comment = $todo->comments()->create(['body' => 'ilerleme', 'author' => 'agent']);
        DB::table('todo_comments')->where('id', $comment->id)
            ->update(['created_at' => now()->subHours($hoursAgo), 'updated_at' => now()->subHours($hoursAgo)]);
    }

    private function seen(Project $p, int $minutesAgo): void
    {
        DB::table('projects')->where('id', $p->id)->update(['runner_last_seen_at' => now()->subMinutes($minutesAgo)]);
    }

    private function runWatchdog(): void
    {
        $this->artisan('runner:watchdog')->assertSuccessful();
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

    private function allTexts(): array
    {
        return array_merge([], ...array_values($this->sent()));
    }

    private function assertNoAlert(string $mesaj = 'Uyarı gönderilmemeliydi'): void
    {
        $this->assertSame([], $this->sent(), $mesaj);
    }

    // ── 1) Sessizlik ─────────────────────────────────────────────────────────

    public function test_taze_nabizda_uyari_yok(): void
    {
        $u = $this->user();
        $this->todo($this->project($u, 2));

        $this->runWatchdog();

        $this->assertNoAlert('Nabız tazeyken uyarı çıkmamalı');
    }

    public function test_bayat_nabiz_ve_bekleyen_is_varsa_uyari_sahibinin_sohbetine_gider(): void
    {
        $u = $this->user('555');
        $this->todo($this->project($u, 40));

        $this->runWatchdog();

        $sent = $this->sent();
        $this->assertArrayHasKey('555', $sent);
        $this->assertStringContainsString('Runner sessiz', $sent['555'][0]);
        $this->assertStringContainsString('1 iş bekliyor', $sent['555'][0]);
        $this->assertArrayNotHasKey('999', $sent, 'Kullanıcının uyarısı yönetici sohbetine gitmemeli');
    }

    public function test_hic_gorulmemis_runner_izlenmez(): void
    {
        $u = $this->user();
        $this->todo($this->project($u, null));

        $this->runWatchdog();

        $this->assertNoAlert('Runner kurulmamış kullanıcıya "sustu" denmez');
    }

    public function test_bayat_nabiz_ama_bekleyen_is_yoksa_uyari_yok(): void
    {
        $u = $this->user();
        $this->project($u, 40);

        $this->runWatchdog();

        $this->assertNoAlert();
    }

    public function test_insan_onayi_modunda_onaysiz_is_bekleyen_sayilmaz(): void
    {
        $u = $this->user();
        $p = $this->project($u, 40);
        $p->update(['requires_approval' => true, 'human_approval' => true]);
        $this->todo($p, ['approved' => false]);

        $this->runWatchdog();

        $this->assertNoAlert('İnsan onayı bekleyen iş runner\'ın işi değil');
    }

    public function test_ai_onayi_modunda_portalsiz_is_bekleyen_sayilir(): void
    {
        $u = $this->user('555');
        $p = $this->project($u, 40);
        $p->update(['requires_approval' => true, 'human_approval' => false]);
        $this->todo($p, ['approved' => false]); // onay kapısı bunu runner'a verir

        $this->runWatchdog();

        $this->assertArrayHasKey('555', $this->sent());
    }

    public function test_portal_isi_onaysizken_bekleyen_sayilmaz(): void
    {
        $u = $this->user();
        $p = $this->project($u, 40);
        $portal = $p->portals()->create(['name' => 'Müşteri']);
        $this->todo($p, ['approved' => false, 'portal_id' => $portal->id]);

        $this->runWatchdog();

        $this->assertNoAlert();
    }

    public function test_kullanici_esigi_uygulanir(): void
    {
        $u = $this->user('555', ['runner_silent_minutes' => 60]);
        $this->todo($this->project($u, 40));

        $this->runWatchdog();
        $this->assertNoAlert('60 dk eşikte 40 dk sessizlik uyarı değil');

        $u2 = $this->user('556', ['runner_silent_minutes' => 30]);
        $this->todo($this->project($u2, 40));

        $this->runWatchdog();
        $this->assertArrayHasKey('556', $this->sent());
    }

    public function test_bekci_kapaliysa_uyari_yok(): void
    {
        $u = $this->user('555', ['runner_watch_enabled' => false]);
        $this->todo($this->project($u, 400));

        $this->runWatchdog();

        $this->assertNoAlert();
    }

    public function test_telegram_bagli_degilse_kimseye_gitmez(): void
    {
        $u = $this->user('');
        $this->todo($this->project($u, 40));

        $this->runWatchdog();

        $this->assertNoAlert('Bağlı sohbet yoksa uyarı yöneticiye düşmemeli');
    }

    public function test_kendi_botu_olan_kullaniciya_kendi_botundan_gider(): void
    {
        $u = $this->user('');
        $ownBot = '777777:OWNBOTTOKENabcdefghijklmnopqrstuvwx';
        $s = $u->notificationSettings;
        $s->forceFill(['telegram_bot_token' => $ownBot, 'telegram_bot_username' => 'kendi_bot'])->save();
        $s->bindChat('4242');
        $this->todo($this->project($u, 40));

        $this->runWatchdog();

        Http::assertSent(fn ($r) => str_contains($r->url(), "/bot{$ownBot}/sendMessage") && $r['chat_id'] === '4242');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/bot'.self::PLATFORM_TOKEN.'/'));
    }

    // ── 2) İzolasyon ─────────────────────────────────────────────────────────

    public function test_baskasinin_canli_runneri_benim_sessizligimi_ortmez(): void
    {
        $ben = $this->user('555');
        $o = $this->user('666');
        $this->todo($this->project($ben, 40));
        $this->todo($this->project($o, 1));

        $this->runWatchdog();

        $sent = $this->sent();
        $this->assertArrayHasKey('555', $sent, 'Benim runner\'ım sustu');
        $this->assertArrayNotHasKey('666', $sent, 'Onunki canlı');
    }

    public function test_baskasinin_bekleyen_isi_benim_uyarimi_tetiklemez(): void
    {
        $ben = $this->user('555');
        $o = $this->user('666');
        $this->project($ben, 40);               // ben sessizim ama işim yok
        $this->todo($this->project($o, 1));      // onun işi var ama o canlı

        $this->runWatchdog();

        $this->assertNoAlert();
    }

    public function test_kullanicinin_projelerinden_biri_tazeyse_runner_canli(): void
    {
        $u = $this->user('555');
        $this->todo($this->project($u, 400)); // artık yapılandırmada olmayan proje
        $this->project($u, 1);                 // runner bu projeyi soruyor

        $this->runWatchdog();

        $this->assertNoAlert('Runner canlı; eski projedeki iş sessizlik sayılmaz');
    }

    public function test_sahipsiz_eski_proje_birincil_yoneticiye_duser(): void
    {
        $admin = $this->user('', [], 'admin'); // bağlı sohbet yok → yönetici sohbeti
        $this->todo($this->project(null, 40));

        $this->runWatchdog();

        $this->assertArrayHasKey('999', $this->sent());
    }

    // ── 3) Tekrar ve geri dönüş ──────────────────────────────────────────────

    public function test_ikinci_kosumda_uyari_tekrarlanmaz(): void
    {
        $u = $this->user('555');
        $this->todo($this->project($u, 40));

        $this->runWatchdog();
        $this->runWatchdog();

        $this->assertCount(1, $this->sent()['555']);
    }

    public function test_gitmeyen_sessizlik_uyarisi_bekleme_baslatmaz_sonraki_kosuda_gider(): void
    {
        $u = $this->user('555');
        $this->todo($this->project($u, 40));

        $this->telegramUp = false;
        $this->runWatchdog();
        $this->telegramUp = true;
        $this->runWatchdog();
        $this->runWatchdog();

        // 1 başarısız deneme + 1 başarılı gönderim; üçüncü koşu cooldown'a takılır
        $this->assertCount(2, $this->sent()['555']);
    }

    public function test_gitmeyen_takili_is_uyarisi_sonraki_kosuda_yeniden_denenir(): void
    {
        $u = $this->user('555');
        $t = $this->todo($this->project($u, 1), ['status' => 'in_progress']);
        $this->ageTodo($t, 4);

        $this->telegramUp = false;
        $this->runWatchdog();
        $this->telegramUp = true;
        $this->runWatchdog();
        $this->runWatchdog();

        $this->assertCount(2, $this->sent()['555']);
    }

    public function test_cooldown_dolunca_uyari_yeniden_gider(): void
    {
        $u = $this->user('555');
        $this->todo($this->project($u, 40));

        $this->runWatchdog();
        $this->travel(RunnerWatchdogCommand::COOLDOWN_MINUTES + 1)->minutes();
        $this->runWatchdog();

        $this->assertCount(2, $this->sent()['555']);
    }

    public function test_runner_geri_gelince_bir_kez_haber_verilir(): void
    {
        $u = $this->user('555');
        $p = $this->project($u, 40);
        $this->todo($p);

        $this->runWatchdog();
        $this->seen($p, 1);
        $this->runWatchdog();
        $this->runWatchdog();

        $texts = $this->sent()['555'];
        $this->assertCount(2, $texts);
        $this->assertStringContainsString('geri geldi', $texts[1]);
    }

    public function test_hic_uyari_atilmadiysa_geri_geldi_mesaji_gitmez(): void
    {
        $u = $this->user('555');
        $this->todo($this->project($u, 1));

        $this->runWatchdog();

        $this->assertNoAlert();
    }

    public function test_geri_gelince_cooldown_temizlenir_yeni_kesinti_hemen_bildirilir(): void
    {
        $u = $this->user('555');
        $p = $this->project($u, 40);
        $this->todo($p);

        $this->runWatchdog();          // uyarı
        $this->seen($p, 1);
        $this->runWatchdog();          // geri geldi
        $this->seen($p, 40);
        $this->runWatchdog();          // yeni kesinti — cooldown beklemeden

        $texts = $this->sent()['555'];
        $this->assertCount(3, $texts);
        $this->assertStringContainsString('Runner sessiz', $texts[2]);
    }

    public function test_bekleyen_is_yokken_sessizlik_geri_geldi_mesaji_uretmez(): void
    {
        $u = $this->user('555');
        $p = $this->project($u, 40);

        $this->runWatchdog();
        $this->seen($p, 1);
        $this->runWatchdog();

        $this->assertNoAlert();
    }

    // ── 4) Takılı iş ─────────────────────────────────────────────────────────

    public function test_uc_saattir_kipirdamayan_is_sahibine_bildirilir(): void
    {
        $u = $this->user('555');
        $t = $this->todo($this->project($u, 1), ['status' => 'in_progress', 'title' => 'Uzun iş']);
        $this->ageTodo($t, 4);

        $this->runWatchdog();

        $texts = $this->sent()['555'] ?? [];
        $this->assertCount(1, $texts);
        $this->assertStringContainsString("#{$t->id}", $texts[0]);
        $this->assertStringContainsString('Uzun iş', $texts[0]);
    }

    public function test_takili_is_baskasinin_sohbetine_gitmez(): void
    {
        $sahip = $this->user('555');
        $this->user('666');
        $this->user('', [], 'admin');
        $t = $this->todo($this->project($sahip, 1), ['status' => 'in_progress']);
        $this->ageTodo($t, 4);

        $this->runWatchdog();

        $sent = $this->sent();
        $this->assertSame(['555'], array_map('strval', array_keys($sent)));
    }

    public function test_yeni_yorumu_olan_is_takili_sayilmaz(): void
    {
        $u = $this->user('555');
        $t = $this->todo($this->project($u, 1), ['status' => 'in_progress']);
        $this->ageTodo($t, 5);
        $this->addComment($t, 1);

        $this->runWatchdog();

        $this->assertNoAlert();
    }

    public function test_eski_yorumu_olan_is_takili_sayilir(): void
    {
        $u = $this->user('555');
        $t = $this->todo($this->project($u, 1), ['status' => 'in_progress']);
        $this->ageTodo($t, 5);
        $this->addComment($t, 4);

        $this->runWatchdog();

        $this->assertCount(1, $this->sent()['555'] ?? []);
    }

    public function test_taze_in_progress_is_bildirilmez(): void
    {
        $u = $this->user('555');
        $this->todo($this->project($u, 1), ['status' => 'in_progress']);

        $this->runWatchdog();

        $this->assertNoAlert();
    }

    public function test_takili_is_uyarisi_todo_basina_cooldownlanir(): void
    {
        $u = $this->user('555');
        $t = $this->todo($this->project($u, 1), ['status' => 'in_progress']);
        $this->ageTodo($t, 4);

        $this->runWatchdog();
        $this->runWatchdog();

        $this->assertCount(1, $this->sent()['555']);
    }

    public function test_takili_is_statusu_degistirilmez(): void
    {
        $u = $this->user('555');
        $t = $this->todo($this->project($u, 1), ['status' => 'in_progress']);
        $this->ageTodo($t, 4);

        $this->runWatchdog();

        $this->assertSame('in_progress', $t->fresh()->status);
    }

    public function test_bekci_kapali_kullanicinin_takili_isi_bildirilmez(): void
    {
        $u = $this->user('555', ['runner_watch_enabled' => false]);
        $t = $this->todo($this->project($u, 1), ['status' => 'in_progress']);
        $this->ageTodo($t, 4);

        $this->runWatchdog();

        $this->assertNoAlert();
    }

    public function test_done_todo_takili_sayilmaz(): void
    {
        $u = $this->user('555');
        $t = $this->todo($this->project($u, 1), ['status' => 'done']);
        $this->ageTodo($t, 10);

        $this->runWatchdog();

        $this->assertNoAlert();
    }

    // ── 5) Eşikler ve zamanlama ──────────────────────────────────────────────

    public function test_esikler_beklenen_degerlerde(): void
    {
        $this->assertSame(3, RunnerWatchdogCommand::STUCK_AFTER_HOURS);
        $this->assertSame(60, RunnerWatchdogCommand::COOLDOWN_MINUTES);
    }

    public function test_varsayilan_esik_on_bes_dakika_on_dort_bayat_sayilmaz(): void
    {
        $u = User::factory()->create(); // ayar satırı yok → varsayılanlar
        $u->notificationSettings()->create([])->bindChat('555');
        $this->assertSame(15, $u->fresh()->notificationSettingsOrDefault()->runner_silent_minutes);
        $this->todo($this->project($u, 14));

        $this->runWatchdog();

        $this->assertNoAlert('Eşik 15 dk — 14 dk henüz sessizlik değil');
    }

    public function test_is_icerigi_html_kacislidir(): void
    {
        $u = $this->user('555');
        $t = $this->todo($this->project($u, 1), ['status' => 'in_progress', 'title' => '<b>kalın</b> & iş']);
        $this->ageTodo($t, 4);

        $this->runWatchdog();

        $this->assertStringContainsString('&lt;b&gt;kalın&lt;/b&gt; &amp; iş', $this->allTexts()[0]);
    }

    public function test_schedule_kaydi_bes_dakikada_bir_ve_tek_sunucuda(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'runner:watchdog'));

        $this->assertNotNull($event, 'runner:watchdog zamanlanmamış');
        $this->assertSame('*/5 * * * *', $event->expression, 'Beş dakikada bir koşmalı');
        $this->assertTrue($event->onOneServer, 'onOneServer ZORUNLU (active-active çift bildirim olmasın)');
    }
}
