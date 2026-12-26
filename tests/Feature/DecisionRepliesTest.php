<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\TelegramDraft;
use App\Models\TelegramMessage;
use App\Models\Todo;
use App\Models\User;
use App\Services\Decisions\DecisionImages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Telegram'dan yazılı karar cevabı — T2 (05.11.2026, docs/IS-SURESI.md bölüm 5 "Telegram'dan yönetim — T2").
 *
 *   • "✏️ Yazarak cevapla" cevap değildir: istem açar; isteme ya da karar mesajına "yanıtla" ile yazılan metin cevaptır.
 *   • Eşleme (sohbet + mesaj → iş, sürüm, alıcı) yoksa metin karara bağlanmaz; eski sürüm, başka kişi, sahibin sorusu,
 *     eksik görsel reddedilir.
 *   • Komutsuz metin kendiliğinden karar olmaz: bot "karara cevap / yeni talep / vazgeç" diye sorar.
 */
class DecisionRepliesTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM = '123456:PLATFORMTOKENabcdefghijklmnopqrstuvw';

    private const SID = '3f2b1c9a-7d4e-4c8b-9a1f-0e5d6c7b8a90';

    private int $update = 5000;

    private int $mid = 100;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(DecisionImages::DISK);
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => fn () => Http::response(['ok' => true, 'result' => ['message_id' => ++$this->mid]])]);
        config([
            'services.telegram.bot_token' => self::PLATFORM,
            'services.telegram.webhook_secret' => 'gizli',
            'services.telegram.admin_chat_id' => '999',
            'app.url' => 'https://claw.test',
        ]);
    }

    /** @return array{User, Project, ClientPortal, Todo} */
    private function kur(): array
    {
        $owner = User::factory()->subscribed()->create(['role' => 'user']);
        $owner->notificationSettings()->create([])->bindChat('555');
        $p = Project::create(['name' => 'Gerçek Zekai', 'created_by' => $owner->id]);
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'acar']);
        $portal->bindChat('777');
        $t = $p->todos()->create(['title' => 'Kapı PART 2', 'status' => 'in_progress', 'priority' => 'medium', 'approved' => true, 'portal_id' => $portal->id]);

        return [$owner, $p, $portal, $t];
    }

    private function sor(Project $p, Todo $t, array $extra = [], array $images = []): void
    {
        $this->withHeader('X-API-Key', $p->api_key)->post("/api/dev/todos/{$t->id}/decision", array_merge([
            'question' => 'Sahneler uygun mu?', 'options' => ['✅ Tümünü onayla', '❌ Seti reddet'], 'session_id' => self::SID,
        ], $extra, $images ? ['images' => $images] : []), ['Accept' => 'application/json'])->assertOk();
    }

    private function yaz(string $text, ?int $replyTo = null, string $chat = '777', ?string $from = null, string $type = 'private'): TestResponse
    {
        $msg = ['chat' => ['id' => (int) $chat, 'type' => $type], 'from' => ['id' => (int) ($from ?? $chat), 'first_name' => 'Aydın'], 'text' => $text];
        if ($replyTo !== null) {
            $msg['reply_to_message'] = ['message_id' => $replyTo];
        }

        return $this->postJson('/api/telegram/webhook', ['update_id' => ++$this->update, 'message' => $msg], ['X-Telegram-Bot-Api-Secret-Token' => 'gizli']);
    }

    private function bas(string $data, string $chat = '777', ?string $from = null): TestResponse
    {
        return $this->postJson('/api/telegram/webhook', ['update_id' => ++$this->update, 'callback_query' => ['id' => 'cb'.$this->update, 'data' => $data,
            'from' => ['id' => (int) ($from ?? $chat), 'first_name' => 'Aydın'],
            'message' => ['message_id' => 1, 'chat' => ['id' => (int) $chat, 'type' => 'private'], 'text' => 'x']]],
            ['X-Telegram-Bot-Api-Secret-Token' => 'gizli']);
    }

    /** @return list<Request> */
    private function gonderilen(string $chat): array
    {
        return collect(Http::recorded())->map(fn ($r) => $r[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage') && (string) ($r->data()['chat_id'] ?? '') === $chat)->values()->all();
    }

    private function soruMesaji(Todo $t, string $chat = '777'): TelegramMessage
    {
        return TelegramMessage::where('chat_id', $chat)->where('todo_id', $t->id)->where('purpose', TelegramMessage::QUESTION)->latest('id')->firstOrFail();
    }

    private function dugme(string $chat, string $metin): string
    {
        $q = collect($this->gonderilen($chat))->last(fn ($r) => isset($r['reply_markup']['inline_keyboard']));

        return collect(array_merge(...$q['reply_markup']['inline_keyboard']))->first(fn ($b) => str_contains($b['text'], $metin))['callback_data'];
    }

    private function callbackText(): ?string
    {
        return collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/answerCallbackQuery'))->last()['text'] ?? null;
    }

    // ── Yazarak cevapla ──────────────────────────────────────────────────────

    public function test_write_button_opens_prompt_and_reply_becomes_the_answer(): void
    {
        [, $p, , $t] = $this->kur();
        $this->sor($p, $t, [], [UploadedFile::fake()->image('s1.png', 1080, 1920), UploadedFile::fake()->image('s2.png', 1080, 1920)]);
        $soru = $this->soruMesaji($t);
        $this->assertTrue($soru->images_ok);

        $this->bas($this->dugme('777', 'Yazarak cevapla'))->assertOk();
        $this->assertSame('✏️ Cevabınızı yazın.', $this->callbackText());
        $this->assertNull($t->fresh()->decision_answer, 'düğme cevap değildir');
        $istem = collect($this->gonderilen('777'))->last();
        $this->assertTrue($istem['reply_markup']['force_reply']);
        $istemMid = TelegramMessage::where('purpose', TelegramMessage::PROMPT)->sole()->message_id;

        $this->yaz("2. sahnenin ışığını aç, <b>4'ü</b> yeniden çiz", $istemMid)->assertOk();
        $t->refresh();
        $this->assertSame("2. sahnenin ışığını aç, <b>4'ü</b> yeniden çiz", $t->decision_answer);
        $this->assertSame(777, (int) $t->decision_answered_tg_user_id);
        $this->assertStringEndsWith('(yazılı)', $t->comments()->reorder()->latest('id')->first()->author);
        $onay = collect($this->gonderilen('777'))->last()['text'];
        $this->assertStringContainsString('Karar kaydedildi', $onay);
        $this->assertStringContainsString('&lt;b&gt;', $onay, 'cevap kaçışlı yankılanır');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/editMessageReplyMarkup') && $r['message_id'] === $soru->message_id);
        $this->assertNotEmpty(collect($this->gonderilen('555'))->filter(fn ($r) => str_contains($r['text'], 'Karar verildi')));

        // İkinci yanıt ilk cevabı değiştirmez
        $this->yaz('Vazgeçtim, başka bir şey', $soru->message_id);
        $this->assertSame("2. sahnenin ışığını aç, <b>4'ü</b> yeniden çiz", $t->fresh()->decision_answer);
        $hata = collect($this->gonderilen('777'))->last()['text'];
        $this->assertStringContainsString('&lt;b&gt;', $hata, 'hata iletisindeki önceki cevap kaçışlanır');
        $this->assertStringNotContainsString('<b>4', $hata);
    }

    public function test_reply_to_question_directly_answers_and_old_version_is_refused(): void
    {
        [, $p, , $t] = $this->kur();
        $this->sor($p, $t);
        $eski = $this->soruMesaji($t)->message_id;

        $t->refresh()->forceFill(['status' => 'in_progress'])->save();
        $this->sor($p, $t, ['question' => 'Yeni soru?']);
        $this->yaz('eski soruya cevap', $eski);
        $this->assertNull($t->fresh()->decision_answer);
        $this->assertStringContainsString('yenilendi', collect($this->gonderilen('777'))->last()['text']);

        $this->yaz('Tümü uygun, devam', $this->soruMesaji($t)->message_id);
        $this->assertSame('Tümü uygun, devam', $t->fresh()->decision_answer);
    }

    public function test_reply_from_other_person_group_or_unknown_message_does_not_answer(): void
    {
        [, $p, , $t] = $this->kur();
        $this->sor($p, $t);
        $mid = $this->soruMesaji($t)->message_id;

        $this->yaz('ben cevaplarım', $mid, '777', '888');                 // uydurma kişi
        $this->yaz('grup cevabı', $mid, '-100777', '777', 'supergroup');
        $this->yaz('rastgele mesaja yanıt', 999999);                    // eşlemesiz: serbest metin akışı
        $this->assertNull($t->fresh()->decision_answer);
        $this->assertStringContainsString('karara cevap mı', collect($this->gonderilen('777'))->last()['text']);

        $this->yaz(str_repeat('a', 2001), $mid);
        $this->assertNull($t->fresh()->decision_answer);
    }

    public function test_missing_images_block_written_answer_too(): void
    {
        [, $p, , $t] = $this->kur();
        $this->partialMock(\App\Services\TelegramApi::class, fn ($m) => $m->shouldReceive('sendPhotos')->andReturn(false));
        $this->sor($p, $t, [], [UploadedFile::fake()->image('s1.png', 1080, 1920)]);
        $soru = $this->soruMesaji($t);
        $this->assertFalse($soru->images_ok);

        $this->yaz('onaylıyorum', $soru->message_id);
        $this->assertNull($t->fresh()->decision_answer);
        $this->assertStringContainsString('eksiksiz gelmediği', collect($this->gonderilen('777'))->last()['text']);
    }

    public function test_owner_question_is_answered_in_owner_chat_not_by_portal(): void
    {
        [, $p, , $t] = $this->kur();
        $this->sor($p, $t, ['target' => 'owner', 'question' => 'Yayına gönderilsin mi?', 'options' => ['Gönder', 'Bekle']]);
        $this->assertSame([], TelegramMessage::where('chat_id', '777')->get()->all(), 'portal sohbetine soru gitmez');
        $mid = $this->soruMesaji($t, '555')->message_id;

        $this->yaz('portal cevaplıyor', $mid, '777');                  // portal kişisi sahibin mesaj kimliğini bilse de
        $this->assertNull($t->fresh()->decision_answer);
        $this->yaz('Gönder, ama yarın sabah', $mid, '555');
        $this->assertSame('Gönder, ama yarın sabah', $t->fresh()->decision_answer);
    }

    // ── Komutsuz serbest metin ───────────────────────────────────────────────

    public function test_free_text_asks_before_answering_or_opening_a_request(): void
    {
        [, $p, $portal, $t] = $this->kur();
        $this->sor($p, $t);

        $this->yaz('4. sahne biraz daha karanlık olsun');
        $metin = collect($this->gonderilen('777'))->last()['text'];
        $this->assertStringContainsString('karara cevap mı', $metin);
        $this->assertNull($t->fresh()->decision_answer, 'kendiliğinden cevap olmaz');
        $kc = $this->dugme('777', '#'.$t->id.' kararına cevap');
        $this->assertMatchesRegularExpression('/^kc:\d+:'.$t->id.':[a-f0-9]{32}$/', $kc);

        $this->bas($kc, '777', '888');                                   // başka kişi
        $this->assertNull($t->fresh()->decision_answer);
        $this->bas($kc)->assertOk();
        $this->assertSame('4. sahne biraz daha karanlık olsun', $t->fresh()->decision_answer);
        $this->assertSame('answered', TelegramDraft::sole()->status);
        $this->bas($kc);
        $this->assertSame('Bu karar artık cevap beklemiyor.', $this->callbackText());

        // Bekleyen karar yokken metin yeni talep önizlemesine döner
        $this->yaz('Kapı PART 3 için fikir');
        $this->assertStringContainsString('Yeni talep olarak açayım mı', collect($this->gonderilen('777'))->last()['text']);
        $this->bas($this->dugme('777', 'Yeni talep olarak aç'));
        $this->assertSame(1, Todo::where('portal_id', $portal->id)->where('title', 'Kapı PART 3 için fikir')->where('approved', false)->count());
    }

    public function test_free_text_choice_dies_when_question_is_asked_again(): void
    {
        [, $p, , $t] = $this->kur();
        $this->sor($p, $t);
        $this->yaz('bu bir cevap');
        $kc = $this->dugme('777', 'kararına cevap');
        $t->refresh()->forceFill(['status' => 'in_progress'])->save();
        $this->sor($p, $t, ['question' => 'Başka soru?']);
        $this->bas($kc);
        $this->assertNull($t->fresh()->decision_answer);
        $this->assertStringContainsString('yenilendi', (string) $this->callbackText());
    }

    public function test_link_is_rechecked_under_lock_and_draft_stays_open_on_refusal(): void
    {
        [, $p, $portal, $t] = $this->kur();
        $this->sor($p, $t);
        $this->yaz('kısa cevap');
        $d = TelegramDraft::sole();
        $press = new \App\Services\Telegram\TelegramPress('777', 'private', '777', 'Aydın');
        $svc = app(\App\Services\Decisions\DecisionReplies::class);

        // Ön denetimden sonra bağ kaldırıldı: kilitli yeniden denetim cevabı yazmaz, taslağı tüketmez
        $portal->unlinkTelegram();
        [$ok, $msg] = $svc->answerLocked($press, $t->fresh(['project', 'portal']), 'p', 'kısa cevap', 1, 'x',
            check: fn () => null, commit: fn () => TelegramDraft::whereKey($d->id)->update(['status' => 'answered']));
        $this->assertSame([false, 'Bu soru size ait değil.'], [$ok, $msg]);
        $this->assertNull($t->fresh()->decision_answer);
        $this->assertSame(TelegramDraft::PENDING, $d->fresh()->status);
    }

    public function test_no_answer_choice_for_question_whose_images_did_not_arrive(): void
    {
        [, $p, , $t] = $this->kur();
        $this->partialMock(\App\Services\TelegramApi::class, fn ($m) => $m->shouldReceive('sendPhotos')->andReturn(false));
        $this->sor($p, $t, [], [UploadedFile::fake()->image('s1.png', 1080, 1920)]);
        $this->yaz('görmediğim sahneye cevap');
        $markup = json_encode(collect($this->gonderilen('777'))->last()['reply_markup'] ?? [], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('kararına cevap', $markup);
        $this->assertStringContainsString('Yeni talep olarak aç', $markup, 'yeni talep seçeneği yine var');
    }

    public function test_free_text_answer_respects_length_limit(): void
    {
        [, $p, , $t] = $this->kur();
        $this->sor($p, $t);
        $this->yaz(str_repeat('b', 2500));
        $this->bas($this->dugme('777', 'kararına cevap'));
        $this->assertStringContainsString('en çok 2000 harf', (string) $this->callbackText());
        $this->assertNull($t->fresh()->decision_answer);
        $this->assertSame(TelegramDraft::PENDING, TelegramDraft::sole()->status, 'taslak açık kalır (yeni talep yapılabilir)');
    }

    public function test_owner_answer_is_refused_when_owner_link_is_gone_or_account_inactive(): void
    {
        [$owner, $p, , $t] = $this->kur();
        $this->sor($p, $t, ['target' => 'owner', 'question' => 'Yayına gönderilsin mi?', 'options' => ['Gönder', 'Bekle']]);
        $press = new \App\Services\Telegram\TelegramPress('555', 'private', '555', 'Aydın');
        $svc = app(\App\Services\Decisions\DecisionReplies::class);

        $owner->forceFill(['is_active' => false])->save();
        $this->assertSame([false, 'Bu soru size ait değil.'], $svc->answerLocked($press, $t->fresh(['project']), 'o', 'Gönder', 1, 'x'));
        $owner->forceFill(['is_active' => true])->save();
        $owner->notificationSettings()->first()->unlinkTelegram();
        $this->assertSame([false, 'Bu soru size ait değil.'], $svc->answerLocked($press, $t->fresh(['project']), 'o', 'Gönder', 1, 'x'));
        $this->assertNull($t->fresh()->decision_answer);
    }
}
