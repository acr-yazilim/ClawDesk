<?php

namespace Tests\Feature;

use App\Mcp\Servers\ClawServer;
use App\Mcp\Tools\ListPendingDecisions;
use App\Models\AiKey;
use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use App\Services\Decisions\DecisionImages;
use App\Services\Decisions\DecisionService;
use App\Services\Decisions\DecisionTelegram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Karar sorusunun hedefi ve görselleri (04.11.2026, docs/IS-SURESI.md bölüm 5 "Hedef ve görsel").
 *
 *   • Ajan sıralı görsel gönderir (sahne/set onayı). Yalnız PNG/JPEG/WebP, boyut sınırlı, yeniden kodlanır, özel diske
 *     yazılır. Hatalı görselde soru açılmaz ve dosya kalmaz.
 *   • Hedef: portal ya da owner. Sahibe yönelen soru (yayın onayı R7) portal işinde de sahibe düğmeli gider; portal,
 *     portal ucu ve portal Telegram'ı onu cevaplayamaz.
 *   • Görseller Telegram'a albüm olarak, sonra düğmeli soru. Panel ve portal görseli yalnız yetkili uçtan görür.
 */
class DecisionImagesTargetTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM = '123456:PLATFORMTOKENabcdefghijklmnopqrstuvw';

    private const SID = '3f2b1c9a-7d4e-4c8b-9a1f-0e5d6c7b8a90';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(DecisionImages::DISK);
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        config([
            'services.telegram.bot_token' => self::PLATFORM,
            'services.telegram.webhook_secret' => 'gizli',
            'services.telegram.admin_chat_id' => '999',
            'app.url' => 'https://claw.test',
        ]);
    }

    private function owner(string $chat = '555'): User
    {
        $u = User::factory()->subscribed()->create(['role' => 'user']);
        $u->notificationSettings()->create(['runner_watch_enabled' => true, 'runner_silent_minutes' => 15])->bindChat($chat);

        return $u->fresh();
    }

    private function setup3(): array
    {
        $owner = $this->owner();
        $p = Project::create(['name' => 'Gerçek Zekai', 'created_by' => $owner->id]);
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'acar']);
        $portal->bindChat('777');
        $t = $p->todos()->create(['title' => 'Kapı PART 2', 'status' => 'in_progress', 'priority' => 'medium', 'approved' => true, 'portal_id' => $portal->id]);

        return [$owner, $p, $portal, $t];
    }

    private function ask(Project $p, Todo $t, array $extra = [], array $files = []): TestResponse
    {
        return $this->withHeader('X-API-Key', $p->api_key)->post("/api/dev/todos/{$t->id}/decision", array_merge([
            'question' => 'Sahneler uygun mu?', 'options' => ['Onaylıyorum', 'Değişsin'], 'session_id' => self::SID,
        ], $extra, $files ? ['images' => $files] : []), ['Accept' => 'application/json']);
    }

    private function png(string $name = 'sahne.png', int $w = 1080, int $h = 1920): UploadedFile
    {
        return UploadedFile::fake()->image($name, $w, $h);
    }

    /** @return list<Request> */
    private function sent(string $method, ?string $chat = null): array
    {
        return collect(Http::recorded())->map(fn ($r) => $r[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/'.$method) && ($chat === null || str_contains($r->body(), $chat) || (string) ($r->data()['chat_id'] ?? '') === $chat))
            ->values()->all();
    }

    private function press(string $chat, string $data): TestResponse
    {
        return $this->postJson('/api/telegram/webhook', ['update_id' => random_int(1, PHP_INT_MAX), 'callback_query' => ['id' => 'cb1', 'data' => $data,
            'from' => ['id' => (int) $chat, 'first_name' => 'Basan'],
            'message' => ['message_id' => 42, 'chat' => ['id' => (int) $chat, 'type' => 'private'], 'text' => 'x']]],
            ['X-Telegram-Bot-Api-Secret-Token' => 'gizli']);
    }

    // ── Görseller ────────────────────────────────────────────────────────────

    public function test_agent_sends_ordered_images_which_are_reencoded_and_stored_privately(): void
    {
        [, $p, , $t] = $this->setup3();
        // 03: adı .webp ama içeriği PNG — tür içerikten okunur
        $im = imagecreatetruecolor(1080, 1920);
        ob_start();
        imagepng($im);
        $pngBytes = (string) ob_get_clean();
        imagedestroy($im);
        $this->ask($p, $t, [], [$this->png('01.png'), UploadedFile::fake()->image('02.jpg', 720, 1280), UploadedFile::fake()->createWithContent('03.webp', $pngBytes)])
            ->assertOk()->assertJsonPath('images', 3)->assertJsonPath('target', 'portal');

        $imgs = $t->fresh()->decision_images;
        $this->assertCount(3, $imgs);
        $this->assertSame(['image/png', 'image/jpeg', 'image/png'], array_column($imgs, 'mime'), 'tür içerikten okunur (03.webp aslında PNG)');
        $this->assertSame([1080, 720, 1080], array_column($imgs, 'w'));
        foreach ($imgs as $m) {
            $this->assertMatchesRegularExpression('#^decision-images/'.$t->id.'/[a-z0-9]{32}\.(png|jpg)$#', $m['path'], 'ad sunucunundur');
            Storage::disk(DecisionImages::DISK)->assertExists($m['path']);
            $this->assertSame($m['sha256'], hash('sha256', Storage::disk(DecisionImages::DISK)->get($m['path'])));
            $this->assertNotFalse(@imagecreatefromstring(Storage::disk(DecisionImages::DISK)->get($m['path'])));
        }
        $this->assertStringContainsString('3 görsel', $t->comments()->reorder()->latest('id')->first()->body);
    }

    public function test_bad_images_open_no_question_and_leave_no_files(): void
    {
        [, $p, , $t] = $this->setup3();
        $svg = UploadedFile::fake()->createWithContent('kotu.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $metin = UploadedFile::fake()->createWithContent('sahne.png', str_repeat('A', 2000));
        $dev = $this->png('dev.png', 5000, 10);
        $buyuk = UploadedFile::fake()->create('buyuk.png', DecisionImages::MAX_BYTES / 1024 + 1, 'image/png');

        $toplam = array_map(fn ($i) => UploadedFile::fake()->create("t{$i}.png", 4900, 'image/png'), range(1, 6)); // ~29 MB > 25 MB
        foreach ([[$svg], [$metin], [$dev], [$buyuk], array_fill(0, 11, $this->png()), $toplam] as $files) {
            $this->ask($p, $t, [], $files)->assertStatus(422);
        }
        // İyi görselin yanında tek kötü görsel de bütün soruyu düşürür
        $this->ask($p, $t, [], [$this->png(), $svg])->assertStatus(422);

        $this->assertSame(0, (int) $t->fresh()->decision_version, 'soru açılmadı');
        $this->assertSame('in_progress', $t->fresh()->status);
        $this->assertSame([], Storage::disk(DecisionImages::DISK)->allFiles(), 'dosya kalmadı');
        Http::assertNothingSent();
    }

    public function test_question_that_cannot_open_deletes_its_stored_images(): void
    {
        [, $p, , $t] = $this->setup3();
        $t->forceFill(['status' => 'done'])->save();
        $this->ask($p, $t, [], [$this->png()])->assertStatus(422);
        $this->assertSame([], Storage::disk(DecisionImages::DISK)->allFiles());
    }

    public function test_portal_question_sends_album_then_buttons_to_portal_chat(): void
    {
        [, $p, , $t] = $this->setup3();
        $this->ask($p, $t, [], [$this->png('a.png'), $this->png('b.png')])->assertOk();

        $album = collect(Http::recorded())->map(fn ($r) => $r[0])->first(fn (Request $r) => str_ends_with($r->url(), '/sendMediaGroup'));
        $this->assertNotNull($album, 'iki görsel albüm olarak gider');
        $this->assertStringContainsString('777', $album->body());
        $q = collect(Http::recorded())->map(fn ($r) => $r[0])->first(fn (Request $r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === '777');
        $this->assertStringContainsString('2 görsel yukarıda', $q['text']);
        $this->assertStringStartsWith('kr:', $q['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $order = collect(Http::recorded())->map(fn ($r) => basename($r[0]->url()))->values()->all();
        $this->assertLessThan(array_search('sendMessage', $order, true), array_search('sendMediaGroup', $order, true), 'önce görseller');
    }

    // ── Hedef ────────────────────────────────────────────────────────────────

    public function test_owner_target_on_portal_job_goes_only_to_owner_and_portal_cannot_answer(): void
    {
        [$owner, $p, $portal, $t] = $this->setup3();
        $this->ask($p, $t, ['target' => 'owner', 'question' => 'Yayına gönderilsin mi?', 'options' => ['Gönder', 'Bekle']], [$this->png()])
            ->assertOk()->assertJsonPath('target', 'owner');

        $this->assertSame([], array_values(array_filter($this->sent('sendMessage'), fn ($r) => $r['chat_id'] === '777')), 'portal sohbetine gitmez');
        $q = collect($this->sent('sendMessage'))->first(fn ($r) => $r['chat_id'] === '555');
        $this->assertStringContainsString('proje sahibi olarak siz', $q['text']);
        $data = $q['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        $this->assertMatchesRegularExpression('/^kr:\d+:1:0:o:/', $data);
        $this->assertNotEmpty($this->sent('sendPhoto'), 'sahibe görsel gider');

        // Portal: ucu 403, düğmesi geçmez
        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$t->id}/decision", ['answer' => 'Gönder', 'decision_version' => 1])
            ->assertStatus(403)->assertJsonPath('code', DecisionService::FORBIDDEN);
        $forged = app(DecisionTelegram::class)->callbackData($t->fresh(), 0, DecisionTelegram::PORTAL);
        $this->press('777', $forged)->assertOk();
        $this->assertNull($t->fresh()->decision_answer);
        // Portal yanıtı soruyu sahibe yönelmiş gösterir, görselini vermez
        $row = collect($this->getJson("/api/portal/{$p->client_key}/p/{$portal->token}")->assertOk()->json('todos'))->firstWhere('id', $t->id);
        $this->assertSame(['owner', []], [$row['decision_target'], $row['decision_images']]);

        // Sahip Telegram'dan cevaplar
        $this->press('555', $data)->assertOk();
        $this->assertSame('Gönder', $t->fresh()->decision_answer);
        $this->assertStringContainsString('Runner sırası gelince', collect($this->sent('sendMessage', '555'))->last()['text'] ?? '');

        // Sahibin cevap metni portala gitmez; cevaplandığı zamandan anlaşılır (Astra, 05.11.2026)
        $row = collect($this->getJson("/api/portal/{$p->client_key}/p/{$portal->token}")->assertOk()->json('todos'))->firstWhere('id', $t->id);
        $this->assertNull($row['decision_answer']);
        $this->assertNotNull($row['decision_answered_at']);
        $govdeler = collect($row['comments'])->pluck('body');
        $this->assertTrue($govdeler->contains(DecisionService::OWNER_ANSWER_MASK), 'yorum metinsiz görünür');
        // Soru ve seçenekleri portalda zaten görünür; sızmaması gereken, sahibin verdiği cevaptır
        $this->assertFalse($govdeler->contains(fn ($b) => str_contains((string) $b, 'kararı: Gönder') || str_contains((string) $b, 'Karar: Gönder')), 'cevap yorumdan sızmaz');
        $this->assertTrue($t->fresh()->comments->contains(fn ($c) => $c->body === DecisionService::OWNER_ANSWER_PREFIX.'Gönder'), 'kayıtta tam metin durur');
        // Panel (sahip) cevabı görür
        $this->actingAs($owner);
        $panel = collect($this->getJson("/api/admin/projects/{$p->id}")->assertOk()->json("todos"))->firstWhere('id', $t->id);
        $this->assertSame('Gönder', $panel['decision_answer']);
    }

    public function test_target_portal_needs_a_portal_job_and_owner_can_answer_portal_questions(): void
    {
        [$owner, $p, , $t] = $this->setup3();
        $own = $p->todos()->create(['title' => 'Panel işi', 'status' => 'in_progress', 'priority' => 'medium', 'approved' => true]);
        $this->ask($p, $own, ['target' => 'portal'])->assertStatus(422);
        $this->ask($p, $t, ['target' => 'herkes'])->assertStatus(422);

        $this->ask($p, $t)->assertOk();
        $this->actingAs($owner)->postJson("/api/admin/todos/{$t->id}/decision", ['answer' => 'Onaylıyorum', 'decision_version' => 1])->assertOk();
        $this->assertSame('Onaylıyorum', $t->fresh()->decision_answer, 'sahip portal sorusunu da cevaplayabilir');
    }

    public function test_runner_lost_question_is_owner_only_even_on_portal_job(): void
    {
        [, , , $t] = $this->setup3();
        app(DecisionService::class)->open($t, 'Runner kayboldu', ['Yeniden sıraya al', 'İşi kapat'], null, target: DecisionService::TARGET_OWNER);
        [$ok, $kod] = app(DecisionService::class)->answer($t, 'İşi kapat', 'portal', 1, by: DecisionService::TARGET_PORTAL);
        $this->assertSame([false, DecisionService::FORBIDDEN], [$ok, $kod]);
        [$ok] = app(DecisionService::class)->answer($t, 'İşi kapat', 'admin', 1);
        $this->assertTrue($ok);
    }

    // ── Görüntüleme ──────────────────────────────────────────────────────────

    public function test_images_are_viewed_only_through_authorized_endpoints(): void
    {
        [$owner, $p, $portal, $t] = $this->setup3();
        $this->ask($p, $t, [], [$this->png(), $this->png('b.png', 720, 1280)])->assertOk();

        $res = $this->actingAs($owner)->get("/api/admin/todos/{$t->id}/decision-images/1/1")->assertOk();
        $this->assertSame('image/png', $res->headers->get('Content-Type'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'), 'eski görsel önbellekte kalmaz');
        $this->get("/api/admin/todos/{$t->id}/decision-images/1/2")->assertNotFound();
        $this->get("/api/admin/todos/{$t->id}/decision-images/2/0")->assertNotFound(); // başka sürüm

        $baska = User::factory()->subscribed()->create(['role' => 'admin']);
        $this->actingAs($baska)->get("/api/admin/todos/{$t->id}/decision-images/1/0")->assertNotFound();
        auth()->guard('web')->logout();

        $this->get("/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$t->id}/decision-images/1/0")->assertOk();
        $diger = ClientPortal::create(['project_id' => $p->id, 'name' => 'Tayfun']);
        $this->get("/api/portal/{$p->client_key}/p/{$diger->token}/todos/{$t->id}/decision-images/1/0")->assertNotFound();
        $this->get("/api/portal/{$p->client_key}/p/ppk_".str_repeat('0', 32)."/todos/{$t->id}/decision-images/1/0")->assertNotFound();
        $this->get("/storage/{$t->fresh()->decision_images[0]['path']}")->assertNotFound();

        // Yeni soru eski listeyi değiştirir: eski sürüm adresi 404, eski dosyalar silinir (işlemden sonra)
        $eskiYollar = array_column($t->fresh()->decision_images, 'path');
        $t->refresh()->forceFill(['status' => 'in_progress'])->save();
        $this->ask($p, $t, [], [$this->png('yeni.png')])->assertOk();
        $this->get("/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$t->id}/decision-images/1/0")->assertNotFound();
        $this->get("/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$t->id}/decision-images/2/0")->assertOk();
        foreach ($eskiYollar as $y) {
            Storage::disk(DecisionImages::DISK)->assertMissing($y);
        }
        $this->assertCount(1, Storage::disk(DecisionImages::DISK)->allFiles());
    }

    public function test_old_button_dies_when_images_or_target_change(): void
    {
        [, $p, , $t] = $this->setup3();
        $this->ask($p, $t, [], [$this->png()])->assertOk();
        $t->refresh();
        $data = app(DecisionTelegram::class)->callbackData($t, 0, DecisionTelegram::PORTAL);
        $t->forceFill(['decision_images' => [array_merge($t->decision_images[0], ['sha256' => str_repeat('0', 64)])]])->save();
        $this->press('777', $data)->assertOk();
        $this->assertNull($t->fresh()->decision_answer, 'görsel değişince imza tutmaz');
    }

    public function test_pending_decisions_tool_hides_owner_questions(): void
    {
        [$owner, $p, , $t] = $this->setup3();
        $other = $p->todos()->create(['title' => 'Bölüm metni', 'status' => 'in_progress', 'priority' => 'medium', 'approved' => true, 'portal_id' => $t->portal_id]);
        $this->ask($p, $t, ['target' => 'owner'])->assertOk();
        $this->ask($p, $other)->assertOk();

        config(['mcp_ai.enabled' => true]);
        [, $token] = AiKey::issue($owner, 'merkez', ['read']);
        $res = $this->withHeader('Authorization', "Bearer {$token}")->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'pending_decisions', 'arguments' => ['project_id' => $p->id]]]);
        $ids = array_column($res->json('result.structuredContent.decisions') ?? [], 'todo_id');
        $this->assertSame([$other->id], $ids);
    }

    public function test_admin_cannot_answer_owner_question_of_someone_elses_project(): void
    {
        [, $p, , $t] = $this->setup3();
        $admin = User::factory()->subscribed()->create(['role' => 'admin']);
        $this->ask($p, $t, ['target' => 'owner'])->assertOk();
        $this->actingAs($admin)->postJson("/api/admin/todos/{$t->id}/decision", ['answer' => 'Gönder', 'decision_version' => 1])
            ->assertStatus(403);
        $this->assertNull($t->fresh()->decision_answer);

        // Portal sorusunu yönetici (eski davranış) cevaplayabilir
        $t->refresh()->forceFill(['status' => 'in_progress'])->save();
        $this->ask($p, $t)->assertOk();
        $this->actingAs($admin)->postJson("/api/admin/todos/{$t->id}/decision", ['answer' => 'Onaylıyorum', 'decision_version' => 2])->assertOk();
    }

    public function test_no_option_buttons_when_images_fail_to_reach_telegram(): void
    {
        [, $p, , $t] = $this->setup3();
        $this->partialMock(\App\Services\TelegramApi::class, function ($m) {
            $m->shouldReceive('sendPhotos')->andReturn(false);
        });
        $this->ask($p, $t, [], [$this->png()])->assertOk();
        $q = collect($this->sent('sendMessage'))->first(fn ($r) => $r['chat_id'] === '777');
        $this->assertStringContainsString('gönderilemedi', $q['text']);
        $this->assertSame([], array_values(array_filter(array_column(array_column($q['reply_markup']['inline_keyboard'], 0), 'callback_data'))),
            'görülmeyen görsel düğmeyle onaylanamaz; yalnız bağlantı');
    }

    public function test_deleting_todo_or_project_removes_its_decision_images(): void
    {
        [$owner, $p, , $t] = $this->setup3();
        $other = $p->todos()->create(['title' => 'İkinci', 'status' => 'in_progress', 'priority' => 'medium', 'approved' => true, 'portal_id' => $t->portal_id]);
        $this->ask($p, $t, [], [$this->png()])->assertOk();
        $this->ask($p, $other, [], [$this->png(), $this->png('b.png')])->assertOk();
        $this->assertCount(3, Storage::disk(DecisionImages::DISK)->allFiles());

        $this->actingAs($owner)->deleteJson("/api/admin/todos/{$t->id}")->assertOk();
        $this->assertCount(2, Storage::disk(DecisionImages::DISK)->allFiles());
        $this->actingAs($owner)->deleteJson("/api/admin/projects/{$p->id}")->assertOk();
        $this->assertSame([], Storage::disk(DecisionImages::DISK)->allFiles());
    }
}
