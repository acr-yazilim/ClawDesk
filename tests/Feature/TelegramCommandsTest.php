<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\TelegramContext;
use App\Models\TelegramDraft;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Telegram'dan yönetim T1 (04.11.2026, docs/IS-SURESI.md bölüm 5 "Telegram'dan yönetim").
 *
 *   • Bağlı kişi (özel sohbet, portalı bağlayan) /durum, /portal, /isler, /yeni kullanır; bağlı değilse eski karşılama.
 *   • Seçim yetki değildir; /yeni önizlemesi hedefi dondurur, Gönder tek seferlik, talep sahibin onayını bekler.
 *   • Aynı güncelleme iki kez işlenmez; kişi başına hız sınırı.
 */
class TelegramCommandsTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM = '123456:PLATFORMTOKENabcdefghijklmnopqrstuvw';

    private int $update = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        config([
            'services.telegram.bot_token' => self::PLATFORM,
            'services.telegram.webhook_secret' => 'gizli',
            'services.telegram.admin_chat_id' => '999',
            'app.url' => 'https://claw.test',
        ]);
        RateLimiter::clear('telegram-kisi:777');
    }

    /** @return array{User, Project, ClientPortal, ClientPortal} */
    private function kur(): array
    {
        $owner = User::factory()->subscribed()->create(['role' => 'user']);
        $owner->notificationSettings()->create([])->bindChat('555');
        $p = Project::create(['name' => 'Gerçek Zekai', 'created_by' => $owner->id, 'requires_approval' => true, 'human_approval' => true]);
        $kapi = ClientPortal::create(['project_id' => $p->id, 'name' => 'acar']);
        $kapi->bindChat('777');
        $diger = ClientPortal::create(['project_id' => $p->id, 'name' => 'Deneme']);
        $diger->bindChat('777');

        return [$owner, $p, $kapi, $diger];
    }

    private function yaz(string $text, string $chat = '777', ?string $from = null, string $type = 'private', ?int $update = null): TestResponse
    {
        return $this->postJson('/api/telegram/webhook', ['update_id' => $update ?? ++$this->update,
            'message' => ['chat' => ['id' => (int) $chat, 'type' => $type], 'from' => ['id' => (int) ($from ?? $chat), 'first_name' => 'Aydın'], 'text' => $text]],
            ['X-Telegram-Bot-Api-Secret-Token' => 'gizli']);
    }

    private function bas(string $data, string $chat = '777', ?string $from = null): TestResponse
    {
        return $this->postJson('/api/telegram/webhook', ['update_id' => ++$this->update, 'callback_query' => ['id' => 'cb'.$this->update, 'data' => $data,
            'from' => ['id' => (int) ($from ?? $chat), 'first_name' => 'Aydın'],
            'message' => ['message_id' => 42, 'chat' => ['id' => (int) $chat, 'type' => 'private'], 'text' => 'x']]],
            ['X-Telegram-Bot-Api-Secret-Token' => 'gizli']);
    }

    /** Son sendMessage isteği (sohbete göre). */
    private function son(string $chat = '777'): ?Request
    {
        return collect(Http::recorded())->map(fn ($r) => $r[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage') && (string) ($r->data()['chat_id'] ?? '') === $chat)->last();
    }

    private function callbackText(): ?string
    {
        return collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/answerCallbackQuery'))->last()['text'] ?? null;
    }

    private function dugmeler(Request $r): array
    {
        return array_merge(...array_map(fn ($row) => $row, $r['reply_markup']['inline_keyboard'] ?? [[]]));
    }

    // ── Bağlantı kartı ───────────────────────────────────────────────────────

    public function test_status_card_shows_bound_portals_and_asks_to_choose(): void
    {
        [, , $kapi] = $this->kur();
        ClientPortal::create(['project_id' => $kapi->project_id, 'name' => 'Gömülü', 'created_via' => 'mcp'])->bindChat('777');
        $baska = ClientPortal::create(['project_id' => $kapi->project_id, 'name' => 'Başkasının']);
        $baska->bindChat('888');

        $this->yaz('/durum')->assertOk();
        $text = $this->son()['text'];
        $this->assertStringContainsString("ACR-Claw'a bağlı", $text);
        $this->assertStringContainsString('<b>Gerçek Zekai</b> · acar', $text);
        $this->assertStringContainsString('<b>Gömülü</b>', $text);
        $this->assertStringNotContainsString('Gerçek Zekai</b> · Gömülü', $text, 'gömülü portalda proje adı yazılmaz');
        $this->assertStringNotContainsString('Başkasının', $text);
        $this->assertStringContainsString('/portal ile bir portal seçin', $text);
        $this->assertSame('HTML', $this->son()['parse_mode']);

        $this->yaz('merhaba bot');
        $this->assertStringContainsString('Komutu anlayamadım', $this->son()['text']);
    }

    public function test_unbound_group_or_other_person_gets_no_commands(): void
    {
        $this->kur();
        $this->yaz('/durum', '4242');                    // hiçbir portala bağlı değil
        $this->assertStringContainsString('Merhaba', $this->son('4242')['text']);
        $this->yaz('/isler', '777', '888');              // sohbet doğru, kişi başka (uydurma)
        $this->assertStringContainsString('Merhaba', $this->son('777')['text']);
        $this->yaz('/isler', '-100777', '777', 'supergroup');
        $this->assertStringContainsString('Merhaba', $this->son('-100777')['text']);
        $this->assertSame(0, TelegramDraft::count());
    }

    // ── Portal seçimi ve /isler ──────────────────────────────────────────────

    public function test_choose_portal_then_list_only_its_todos_with_pages(): void
    {
        [, $p, $kapi, $diger] = $this->kur();
        foreach (range(1, 12) as $i) {
            $p->todos()->create(['title' => "Kapı iş {$i}", 'status' => 'open', 'priority' => 'medium', 'approved' => $i % 2 === 0, 'portal_id' => $kapi->id]);
        }
        $p->todos()->create(['title' => 'Deneme işi <b>', 'status' => 'decision', 'priority' => 'medium', 'approved' => true, 'portal_id' => $diger->id]);

        // Seçim yokken /isler portal menüsünü açar
        $this->yaz('/isler');
        $menu = $this->dugmeler($this->son());
        $this->assertCount(2, $menu);
        $kapiDugme = collect($menu)->first(fn ($b) => str_contains($b['text'], 'acar'))['callback_data'];
        $this->assertMatchesRegularExpression('/^tp:\d+:[a-f0-9]{32}$/', $kapiDugme);

        // Bozuk imza ve başka kişi seçemez
        $this->bas(substr($kapiDugme, 0, -1).(str_ends_with($kapiDugme, '0') ? '1' : '0'));
        $this->assertSame('Geçersiz düğme.', $this->callbackText());
        $this->bas($kapiDugme, '777', '888');
        $this->assertSame(0, TelegramContext::count());

        $this->bas($kapiDugme)->assertOk();
        $this->assertSame($kapi->id, TelegramContext::sole()->portal_id);

        $this->yaz('/isler');
        $text = $this->son()['text'];
        $this->assertStringContainsString('(1/2)', $text);
        $this->assertStringContainsString('Kapı iş 12', $text);
        $this->assertStringContainsString('⏳ Onay bekliyor', $text);
        $this->assertStringNotContainsString('Deneme işi', $text, 'başka portalın işi görünmez');
        $this->assertStringContainsString('/isler 2', $text);
        $this->yaz('/isler 2');
        $this->assertStringContainsString('Kapı iş 1', $this->son()['text']);

        // Öteki portal seçilince onun işi, başlık HTML'i kaçışlı
        $digerDugme = collect($this->dugmeler($this->yaz('/portal') ? $this->son() : null))->first(fn ($b) => str_contains($b['text'], 'Deneme'))['callback_data'];
        $this->bas($digerDugme);
        $this->yaz('/isler');
        $this->assertStringContainsString('Deneme işi &lt;b&gt;', $this->son()['text']);
        $this->assertStringContainsString('Karar bekliyor', $this->son()['text']);

        // Karar cevaplanınca runner alana kadar "sırada" görünür (iş 760, 05.11.2026)
        \App\Models\Todo::query()->where('portal_id', $diger->id)->where('status', 'decision')
            ->update(['decision_answer' => 'Evet', 'decision_answered_at' => now()]);
        $this->yaz('/isler');
        $this->assertStringContainsString('Karar verildi · sırada', $this->son()['text']);
        $this->assertStringNotContainsString('Karar bekliyor', $this->son()['text']);
    }

    public function test_selection_is_not_authority_when_link_is_removed(): void
    {
        [, , $kapi, $diger] = $this->kur();
        TelegramContext::create(['chat_id' => '777', 'tg_user_id' => 777, 'portal_id' => $kapi->id]);
        $kapi->unlinkTelegram();
        $diger->unlinkTelegram();
        $this->yaz('/isler');
        $this->assertStringContainsString('Merhaba', $this->son()['text'], 'bağ kalkınca seçim bir şey açmaz');
    }

    // ── /yeni ────────────────────────────────────────────────────────────────

    public function test_new_request_preview_then_send_once_creates_approval_waiting_todo(): void
    {
        [, $p, $kapi, $diger] = $this->kur();
        $diger->unlinkTelegram(); // tek portal: otomatik seçili

        $this->yaz('/yeni Kapı PART 2: askerin peşinden gidiyoruz <script>');
        $onizleme = $this->son();
        $this->assertStringContainsString('Yeni talep önizlemesi', $onizleme['text']);
        $this->assertStringContainsString('&lt;script&gt;', $onizleme['text']);
        $this->assertStringContainsString('sahibinin onayını bekler', $onizleme['text']);
        $this->assertSame(0, Todo::count(), 'önizlemede iş açılmaz');
        [$gonder, $vazgec] = $this->dugmeler($onizleme);
        $this->assertMatchesRegularExpression('/^ty:\d+:g:[a-f0-9]{32}$/', $gonder['callback_data']);

        $this->bas($gonder['callback_data'])->assertOk();
        $t = Todo::sole();
        $this->assertSame([$kapi->id, false, 'open', $p->id], [$t->portal_id, (bool) $t->approved, $t->status, $t->project_id]);
        $this->assertSame('telegram:777', $t->portal_person_ref);
        $this->assertStringContainsString('Talep #'.$t->id.' açıldı', $this->son()['text']);
        $this->assertStringContainsString('Yeni portal talebi', $this->son('555')['text'], 'sahibe haber (işlemden sonra)');
        $this->assertStringContainsString('Telegram', $this->son('555')['text']);

        // İkinci basış ve vazgeç ikinci iş açmaz
        $this->bas($gonder['callback_data']);
        $this->bas($vazgec['callback_data']);
        $this->assertSame(1, Todo::count());
        $this->assertSame(TelegramDraft::SENT, TelegramDraft::sole()->status);

        // Onay kapısı: insan onayı projesinde runner bu işi göremez
        $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos?status=open')->assertOk()->assertJsonCount(0, 'todos');
    }

    public function test_draft_target_is_frozen_cancel_expire_and_foreign_presses(): void
    {
        [, , $kapi, $diger] = $this->kur();
        TelegramContext::create(['chat_id' => '777', 'tg_user_id' => 777, 'portal_id' => $kapi->id]);

        $this->yaz('/yeni Birinci');
        [$g1] = $this->dugmeler($this->son());
        // Önizlemeden sonra seçim değişse de taslak kendi portalına gider
        TelegramContext::sole()->update(['portal_id' => $diger->id]);
        $this->bas($g1['callback_data']);
        $this->assertSame($kapi->id, Todo::sole()->portal_id);

        $this->yaz('/yeni İkinci');
        [$g2, $v2] = $this->dugmeler($this->son());
        $this->bas($g2['callback_data'], '777', '888');          // başka kişi
        $this->assertSame(1, Todo::count());
        $this->bas($v2['callback_data']);
        $this->assertSame('Vazgeçildi; talep açılmadı.', $this->callbackText());
        $this->bas($g2['callback_data']);
        $this->assertSame(1, Todo::count(), 'vazgeçilen gönderilemez');

        $this->yaz('/yeni Üçüncü');
        [$g3] = $this->dugmeler($this->son());
        $this->travel(11)->minutes();
        $this->bas($g3['callback_data']);
        $this->assertStringContainsString('süresi dolmuş', $this->callbackText());

        $this->yaz('/yeni Dördüncü');
        [$g4] = $this->dugmeler($this->son());
        $diger->unlinkTelegram();
        $diger->refresh();
        ClientPortal::find($diger->id)->update(['is_active' => true]);
        TelegramDraft::latest('id')->first()->update(['portal_id' => $diger->id]); // bağı kalkmış portala dondurulmuş taslak
        $this->bas($g4['callback_data']);
        $this->assertSame('Bu portal artık size bağlı değil.', $this->callbackText());
        $this->assertSame(1, Todo::count());

        $this->yaz('/yeni');
        $this->assertStringContainsString('Kullanım: /yeni', $this->son()['text']);
        $this->yaz('/yeni '.str_repeat('a', 3501));
        $this->assertStringContainsString('çok uzun', $this->son()['text']);
    }

    // ── Tekrar ve hız ────────────────────────────────────────────────────────

    public function test_same_update_is_processed_once_and_person_is_rate_limited(): void
    {
        $this->kur();
        $this->yaz('/durum', update: 5);
        $this->yaz('/durum', update: 5);
        $sayi = collect(Http::recorded())->filter(fn ($r) => str_ends_with($r[0]->url(), '/sendMessage'))->count();
        $this->assertSame(1, $sayi, 'Telegram aynı güncellemeyi yeniden gönderirse ikinci kez işlenmez');

        foreach (range(1, 31) as $i) {
            $this->yaz('/durum');
        }
        $this->assertStringContainsString('Çok hızlı', $this->son()['text']);
    }

    public function test_portal_request_is_created_only_under_a_valid_locked_portal(): void
    {
        [, $p, $kapi] = $this->kur();
        $svc = app(\App\Services\Portal\PortalRequests::class);
        $this->assertNotNull($svc->create($p, $kapi, 'Tamam'));
        $this->assertNull($svc->create($p, $kapi, 'Bağ değişti', stillAllowed: fn () => false), 'kilit altındaki ek koşul');
        $baska = Project::create(['name' => 'Başka', 'created_by' => $p->created_by]);
        $this->assertNull($svc->create($baska, $kapi, 'Yanlış proje'));
        $kapi->update(['is_active' => false]);
        $this->assertNull($svc->create($p, $kapi, 'Kapalı portal'));
        $kapi->update(['is_active' => true]);
        $kapi->delete();
        $this->assertNull($svc->create($p, $kapi, 'Silinmiş portal'), 'silme sonrası portalsız (güvenilir sayılan) talep açılmaz');
        // Silinen portalın onaysız talebi kapatılmıştır; portalsız (güvenilir sayılan) AÇIK iş yoktur
        $this->assertSame(0, Todo::whereNull('portal_id')->whereNotIn('status', Todo::FINISHED_STATUSES)->count());
        $this->assertSame(1, Todo::count());
    }

    public function test_failed_update_is_processed_again_when_telegram_retries(): void
    {
        $this->kur();
        $calls = 0;
        $this->partialMock(\App\Services\Telegram\TelegramCommands::class, function ($m) use (&$calls) {
            $m->shouldReceive('handleMessage')->andReturnUsing(function () use (&$calls) {
                if (++$calls === 1) {
                    throw new \RuntimeException('geçici hata');
                }

                return ['ikinci deneme işlendi', null];
            });
        });
        $this->withoutExceptionHandling();
        try {
            $this->yaz('/durum', update: 77);
            $this->fail('ilk deneme hata vermeliydi');
        } catch (\RuntimeException) {
        }
        $this->yaz('/durum', update: 77)->assertOk();
        $this->assertSame('ikinci deneme işlendi', $this->son()['text']);
        $this->yaz('/durum', update: 77)->assertOk();
        $this->assertSame(2, $calls, 'başarıyla işlenen güncelleme bir daha işlenmez');

        // Hâlâ işleniyor görünen güncelleme 503 alır (Telegram yeniden dener); süre dolunca yeniden işlenir
        \Illuminate\Support\Facades\Cache::put('telegram-update:88', 'isleniyor', now()->addMinutes(10));
        $this->yaz('/durum', update: 88)->assertStatus(503);
        $this->assertSame(2, $calls);
        $this->travel(11)->minutes();
        $this->yaz('/durum', update: 88)->assertOk();
        $this->assertSame(3, $calls);
    }

    public function test_rate_limit_also_covers_button_presses(): void
    {
        $this->kur();
        foreach (range(1, 31) as $i) {
            $this->bas('tp:1:'.str_repeat('a', 32));
        }
        $this->assertSame('Çok hızlı; biraz sonra yeniden deneyin.', $this->callbackText());
    }
}
