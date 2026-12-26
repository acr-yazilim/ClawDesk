<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * "Karar" (decision) mekanizması sözleşmesi.
 *
 * Akış:
 *   1) Ajan bir todo üzerinde çalışırken karar noktasına gelir
 *      → POST /api/dev/todos/{id}/decision (soru + seçenekler + claude session_id)
 *      → todo 'decision' statüsüne düşer, iş KULLANICIYA geçer, Telegram gider.
 *   2) Kullanıcı portaldan (veya admin panelden) kararını yazar.
 *   3) Runner GET /api/dev/todos?decision_ready=1 ile cevaplı kararları okur,
 *      AYNI claude oturumunu `--resume <decision_session_id>` ile sürdürür.
 *
 * Kritik sözleşmeler:
 *   • session_id sonunda bir bash ARGÜMANI olur → sıkı regex, komut enjeksiyonu yok.
 *   • Onay kapısı (applyApprovalGate) karar yoluyla ATLANAMAZ.
 *   • 'decision' statüsü status=open eşzamanlılık kilidini TETİKLEMEZ: kullanıcı
 *     günlerce karar vermeyebilir, diğer işler bu sırada akmalıdır.
 */
class DecisionFlowTest extends TestCase
{
    use RefreshDatabase;

    /** Geçerli claude oturum kimliği (uuid) */
    private const SID = '3f2b1c9a-7d4e-4c8b-9a1f-0e5d6c7b8a90';

    private function project(array $attrs = []): Project
    {
        return Project::create(array_merge([
            'name' => 'Karar Projesi',
            'requires_approval' => false,
            'human_approval' => false,
        ], $attrs));
    }

    private function portal(Project $p, array $attrs = []): ClientPortal
    {
        // telegram_chat_id toplu atamaya kapalı (yalnız kod akışıyla bağlanır)
        $chat = $attrs['telegram_chat_id'] ?? null;
        unset($attrs['telegram_chat_id']);
        $portal = ClientPortal::create(array_merge([
            'project_id' => $p->id,
            'name' => 'Müşteri Portalı',
        ], $attrs));
        if ($chat !== null) {
            $portal->bindChat($chat);
        }

        return $portal;
    }

    private function todo(Project $p, array $attrs = []): Todo
    {
        return $p->todos()->create(array_merge([
            'title' => 'Silme butonu çalışmıyor',
            'description' => 'Detaylı açıklama',
            'status' => 'open',
            'priority' => 'medium',
            'approved' => true,
        ], $attrs));
    }

    /** Ajanın karar isteği (dev API) */
    private function askDecision(Project $p, Todo $t, array $payload = [])
    {
        return $this->withHeader('X-API-Key', $p->api_key)
            ->postJson("/api/dev/todos/{$t->id}/decision", array_merge([
                'question' => 'Silme butonunu kaldırmak yerine "arşivle" yapsak daha doğru olur, ister misiniz?',
                'options' => ['Evet, arşivle olsun', 'Hayır, silme kalsın'],
                'session_id' => self::SID,
            ], $payload));
    }

    /** Runner'ın karar-hazır sorgusu */
    private function decisionReady(Project $p): array
    {
        return $this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/todos?decision_ready=1')
            ->assertOk()
            ->json('todos');
    }

    // ── 1) Ajan tarafı: karar isteme ────────────────────────────────────────

    public function test_ajan_karar_isteyince_todo_kullaniciya_doner(): void
    {
        $p = $this->project();
        $t = $this->todo($p, ['status' => 'in_progress']);

        $this->askDecision($p, $t)->assertOk()->assertJsonPath('status', 'decision');

        $fresh = $t->fresh();
        $this->assertSame('decision', $fresh->status);
        $this->assertStringContainsString('arşivle', $fresh->decision_question);
        $this->assertSame(['Evet, arşivle olsun', 'Hayır, silme kalsın'], $fresh->decision_options);
        $this->assertSame(self::SID, $fresh->decision_session_id);
        $this->assertNotNull($fresh->decision_requested_at);
        $this->assertNull($fresh->decision_answer);
        $this->assertNull($fresh->decision_answered_at);

        $comment = $fresh->comments()->reorder()->latest('id')->first();
        $this->assertSame('agent', $comment->author);
        $this->assertStringContainsString('Karar gerekiyor', $comment->body);
        $this->assertStringContainsString('Evet, arşivle olsun', $comment->body);
    }

    /**
     * session_id bash'te `claude --resume <id>` argümanı olur. Kabul edilen tek
     * biçim UUID; komut enjeksiyonu denemeleri 422 ile reddedilir ve todo'nun
     * statüsü DEĞİŞMEZ.
     */
    public function test_gecersiz_session_id_reddedilir(): void
    {
        $p = $this->project();

        $kotuDegerler = [
            'abc; rm -rf /',
            '$(whoami)',
            '`id`',
            'aa',                       // çok kısa
            str_repeat('a', 65),        // çok uzun
            "3f2b1c9a\nrm -rf /",
        ];

        foreach ($kotuDegerler as $sid) {
            $t = $this->todo($p);
            $this->askDecision($p, $t, ['session_id' => $sid])
                ->assertStatus(422)
                ->assertJsonValidationErrors('session_id');

            $this->assertSame('open', $t->fresh()->status, "sid='$sid' todo'yu decision'a düşürmemeli");
        }
    }

    public function test_session_id_zorunludur(): void
    {
        $p = $this->project();
        $t = $this->todo($p);

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson("/api/dev/todos/{$t->id}/decision", ['question' => 'Şöyle mi yapalım?'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('session_id');

        $this->assertSame('open', $t->fresh()->status);
    }

    public function test_tamamlanmis_gorev_icin_karar_istenemez(): void
    {
        $p = $this->project();

        foreach (['done', 'closed', 'review'] as $status) {
            $t = $this->todo($p, ['status' => $status]);

            $this->askDecision($p, $t)->assertStatus(422);
            $this->assertSame($status, $t->fresh()->status);
        }
    }

    /** Onay kapısı karar yoluyla atlatılamaz: alınamayan todo için soru sorulamaz. */
    public function test_onaysiz_portal_todosu_icin_karar_istenemez(): void
    {
        $p = $this->project(['requires_approval' => true, 'human_approval' => true]);
        $portal = $this->portal($p);
        $t = $this->todo($p, ['portal_id' => $portal->id, 'approved' => false]);

        $this->askDecision($p, $t)->assertNotFound();

        $this->assertSame('open', $t->fresh()->status);
        $this->assertNull($t->fresh()->decision_question);
    }

    public function test_api_keysiz_karar_istegi_reddedilir(): void
    {
        $p = $this->project();
        $t = $this->todo($p);

        $this->postJson("/api/dev/todos/{$t->id}/decision", [
            'question' => 'Soru',
            'session_id' => self::SID,
        ])->assertUnauthorized();

        $this->assertSame('open', $t->fresh()->status);
    }

    // ── 2) Runner tarafı: decision_ready kuyruğu ────────────────────────────

    public function test_cevaplanmamis_karar_runnera_gorunmez(): void
    {
        $p = $this->project();
        $t = $this->todo($p, ['status' => 'in_progress']);
        $this->askDecision($p, $t)->assertOk();

        $this->assertSame([], $this->decisionReady($p), 'Cevap gelmeden resume başlatılmamalı');
    }

    public function test_cevaplanmis_karar_decision_alanlariyla_doner(): void
    {
        $p = $this->project();
        $portal = $this->portal($p);
        $t = $this->todo($p, ['portal_id' => $portal->id]);

        $this->askDecision($p, $t)->assertOk();
        $this->answerFromPortal($p, $portal, $t, 'Evet, arşivle olsun')->assertOk();

        $todos = $this->decisionReady($p);

        $this->assertCount(1, $todos);
        $this->assertSame($t->id, $todos[0]['id']);
        $this->assertSame(self::SID, $todos[0]['decision_session_id']);
        $this->assertSame('Evet, arşivle olsun', $todos[0]['decision_answer']);
        $this->assertStringContainsString('arşivle', $todos[0]['decision_question']);
    }

    public function test_devam_eden_gorev_varken_karar_kuyrugu_kilitli(): void
    {
        $p = $this->project();
        $portal = $this->portal($p);
        $t = $this->todo($p, ['portal_id' => $portal->id]);

        $this->askDecision($p, $t)->assertOk();
        $this->answerFromPortal($p, $portal, $t, 'Evet')->assertOk();

        // Başka bir iş şu an ajanda → resume başlatılmamalı (çakışma)
        $this->todo($p, ['status' => 'in_progress', 'title' => 'Devam eden başka iş']);

        $res = $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos?decision_ready=1');
        $res->assertOk();
        $this->assertSame([], $res->json('todos'));
        $this->assertTrue($res->json('locked'));
    }

    /**
     * Döngü çıkış koşulu: ajan resume'dan sonra işi devralınca (statü artık
     * 'decision' değil) aynı karar BİR DAHA resume edilmez.
     */
    public function test_is_devralininca_karar_kuyrugu_bosalir(): void
    {
        $p = $this->project();
        $portal = $this->portal($p);
        $t = $this->todo($p, ['portal_id' => $portal->id]);

        $this->askDecision($p, $t)->assertOk();
        $this->answerFromPortal($p, $portal, $t, 'Evet')->assertOk();
        $this->assertSame([$t->id], array_column($this->decisionReady($p), 'id'));

        // Ajan oturumu sürdürdü ve işi bitirdi
        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson("/api/dev/todos/{$t->id}/status", ['status' => 'done'])
            ->assertOk();

        $res = $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos?decision_ready=1');
        $res->assertOk();
        $this->assertSame([], $res->json('todos'));
        $this->assertNull($res->json('locked'), 'Kilit değil, gerçekten boş kuyruk olmalı');
    }

    /** Karar kuyruğu da onay kapısına tabidir. */
    public function test_karar_kuyrugu_onay_kapisina_tabidir(): void
    {
        $p = $this->project(['requires_approval' => true, 'human_approval' => true]);
        $portal = $this->portal($p);

        // Onaylıyken karar iste + cevapla, sonra onayı geri al (panelden iptal senaryosu)
        $t = $this->todo($p, ['portal_id' => $portal->id, 'approved' => true]);
        $this->askDecision($p, $t)->assertOk();
        $this->answerFromPortal($p, $portal, $t, 'Evet')->assertOk();
        $t->update(['approved' => false]);

        $this->assertSame([], $this->decisionReady($p), 'Onaysız todo karar yoluyla runner\'a sızmamalı');
    }

    // ── 3) Portal cevap ucu ─────────────────────────────────────────────────

    private function answerFromPortal(Project $p, ClientPortal $portal, Todo $t, string $answer)
    {
        return $this->postJson(
            "/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$t->id}/decision",
            ['answer' => $answer, 'decision_version' => $t->fresh()->decision_version]
        );
    }

    public function test_portal_karar_cevabi_kaydedilir(): void
    {
        $p = $this->project();
        $portal = $this->portal($p, ['name' => 'Ahmet Bey']);
        $t = $this->todo($p, ['portal_id' => $portal->id, 'status' => 'in_progress']);

        $this->askDecision($p, $t)->assertOk();
        $this->answerFromPortal($p, $portal, $t, 'Hayır, silme kalsın')->assertOk();

        $fresh = $t->fresh();
        $this->assertSame('Hayır, silme kalsın', $fresh->decision_answer);
        $this->assertNotNull($fresh->decision_answered_at);
        // Statü 'decision' KALIR — runner oturumu sürdürünce in_progress'e çeker
        $this->assertSame('decision', $fresh->status);

        $comment = $fresh->comments()->reorder()->latest('id')->first();
        $this->assertSame('Ahmet Bey', $comment->author);
        $this->assertStringContainsString('Hayır, silme kalsın', $comment->body);
    }

    public function test_baska_portalin_todosuna_karar_verilemez(): void
    {
        $p = $this->project();
        $sahibi = $this->portal($p, ['name' => 'Müşteri A']);
        $yabanci = $this->portal($p, ['name' => 'Müşteri B']);
        $t = $this->todo($p, ['portal_id' => $sahibi->id]);

        $this->askDecision($p, $t)->assertOk();
        $this->answerFromPortal($p, $yabanci, $t, 'Ben karar veriyorum')->assertNotFound();

        $this->assertNull($t->fresh()->decision_answer);
    }

    public function test_karar_beklemeyen_todoya_portal_cevabi_422(): void
    {
        $p = $this->project();
        $portal = $this->portal($p);
        $t = $this->todo($p, ['portal_id' => $portal->id]); // status=open, karar istenmemiş

        $this->answerFromPortal($p, $portal, $t, 'Evet')->assertStatus(422);

        $this->assertNull($t->fresh()->decision_answer);
    }

    public function test_bos_cevap_reddedilir(): void
    {
        $p = $this->project();
        $portal = $this->portal($p);
        $t = $this->todo($p, ['portal_id' => $portal->id]);

        $this->askDecision($p, $t)->assertOk();
        $this->answerFromPortal($p, $portal, $t, '')
            ->assertStatus(422)
            ->assertJsonValidationErrors('answer');
    }

    /** Ana portal (token'sız) rotası BİLEREK yok — karar işi açan portalın sahibinindir. */
    public function test_tokensiz_karar_rotasi_yoktur(): void
    {
        $p = $this->project();
        $portal = $this->portal($p);
        $t = $this->todo($p, ['portal_id' => $portal->id]);

        $this->askDecision($p, $t)->assertOk();

        $res = $this->postJson("/api/portal/{$p->client_key}/todos/{$t->id}/decision", ['answer' => 'Evet', 'decision_version' => $t->fresh()->decision_version]);
        $this->assertContains($res->getStatusCode(), [404, 405], 'Token\'sız karar rotası açılmamalı');

        $this->assertNull($t->fresh()->decision_answer);
    }

    // ── 4) Admin cevap ucu ──────────────────────────────────────────────────

    public function test_admin_karar_cevabi_oturum_ister(): void
    {
        $p = $this->project();
        $t = $this->todo($p);
        $this->askDecision($p, $t)->assertOk();

        $this->postJson("/api/admin/todos/{$t->id}/decision", ['answer' => 'Evet', 'decision_version' => $t->fresh()->decision_version])
            ->assertUnauthorized();

        $this->assertNull($t->fresh()->decision_answer);
    }

    public function test_baskasinin_todosuna_admin_karar_veremez(): void
    {
        $sahibi = User::factory()->subscribed()->create(['role' => 'user']);
        $yabanci = User::factory()->subscribed()->create(['role' => 'user']);
        $p = $this->project(['created_by' => $sahibi->id]);
        $t = $this->todo($p);

        $this->askDecision($p, $t)->assertOk();

        $this->actingAs($yabanci, 'web')
            ->postJson("/api/admin/todos/{$t->id}/decision", ['answer' => 'Ben karar verdim', 'decision_version' => $t->fresh()->decision_version])
            ->assertNotFound();

        $this->assertNull($t->fresh()->decision_answer);
    }

    public function test_admin_karar_cevabi_kaydedilir(): void
    {
        $user = User::factory()->subscribed()->create(['role' => 'user']);
        $p = $this->project(['created_by' => $user->id]);
        $t = $this->todo($p, ['status' => 'in_progress']); // portal'sız todo

        $this->askDecision($p, $t)->assertOk();

        $this->actingAs($user, 'web')
            ->postJson("/api/admin/todos/{$t->id}/decision", ['answer' => 'Arşivle yapalım', 'decision_version' => $t->fresh()->decision_version])
            ->assertOk();

        $fresh = $t->fresh();
        $this->assertSame('Arşivle yapalım', $fresh->decision_answer);
        $this->assertNotNull($fresh->decision_answered_at);
        $this->assertSame('admin', $fresh->comments()->reorder()->latest('id')->first()->author);

        // Cevap verildi → runner artık oturumu sürdürebilir
        $this->assertSame([$t->id], array_column($this->decisionReady($p), 'id'));
    }

    public function test_karar_beklemeyen_todoya_admin_cevabi_422(): void
    {
        $user = User::factory()->subscribed()->create(['role' => 'user']);
        $p = $this->project(['created_by' => $user->id]);
        $t = $this->todo($p);

        $this->actingAs($user, 'web')
            ->postJson("/api/admin/todos/{$t->id}/decision", ['answer' => 'Evet', 'decision_version' => $t->fresh()->decision_version])
            ->assertStatus(422);
    }

    // ── 5) Telegram bildirimi ───────────────────────────────────────────────

    public function test_portal_chatine_karar_bildirimi_gider(): void
    {
        Http::fake();
        // Karar bildirimi TelegramApi'den geçer (28.10.2026) → token biçimi gerçek olmalı
        config(['services.telegram.bot_token' => '123456:'.str_repeat('A', 35)]);
        config(['services.telegram.admin_chat_id' => '111']);

        $p = $this->project();
        $portal = $this->portal($p, ['telegram_chat_id' => '555']);
        $t = $this->todo($p, ['portal_id' => $portal->id]);

        $this->askDecision($p, $t)->assertOk();

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/sendMessage')
                && $request['chat_id'] === '555'
                && str_contains($request['text'], 'Kararınız bekleniyor')
                && str_contains($request['text'], 'arşivle');
        });
    }

    public function test_portal_chati_yoksa_proje_sahibine_gider_yoneticiye_degil(): void
    {
        Http::fake();
        config(['services.telegram.bot_token' => '123456:'.str_repeat('P', 35)]);
        config(['services.telegram.admin_chat_id' => '111']);
        User::factory()->create(['role' => 'admin']);

        $owner = User::factory()->subscribed()->create(['role' => 'user']);
        $ownBot = '987654:'.str_repeat('K', 35);
        $s = $owner->notificationSettings()->create(['runner_watch_enabled' => true, 'runner_silent_minutes' => 15]);
        $s->forceFill(['telegram_bot_token' => $ownBot, 'telegram_bot_username' => 'sahip_bot'])->save();
        $s->bindChat('777');

        $p = $this->project(['created_by' => $owner->id]);
        $t = $this->todo($p); // portal yok

        $this->askDecision($p, $t)->assertOk();

        Http::assertSent(fn ($request) => str_contains($request->url(), "/bot{$ownBot}/sendMessage")
            && $request['chat_id'] === '777'
            && str_contains($request['text'], 'Kararınız bekleniyor'));
        Http::assertNotSent(fn ($request) => ($request['chat_id'] ?? null) === '111');
    }

    public function test_sahibi_telegram_baglamadiysa_kimseye_gitmez(): void
    {
        Http::fake();
        config(['services.telegram.bot_token' => '123456:'.str_repeat('P', 35)]);
        config(['services.telegram.admin_chat_id' => '111']);
        User::factory()->create(['role' => 'admin']);

        $owner = User::factory()->subscribed()->create(['role' => 'user']);
        $p = $this->project(['created_by' => $owner->id]);
        $t = $this->todo($p);

        $this->askDecision($p, $t)->assertOk();

        Http::assertNothingSent();
    }

    public function test_sahipsiz_eski_projede_yonetici_sohbetine_gider(): void
    {
        Http::fake();
        // Yönetici yedeği de TelegramApi'den geçer (18.10.2026) → token biçimi gerçek olmalı
        config(['services.telegram.bot_token' => '123456:'.str_repeat('A', 35)]);
        config(['services.telegram.admin_chat_id' => '111']);
        User::factory()->create(['role' => 'admin']);

        $p = $this->project(); // created_by NULL (eski proje)
        $t = $this->todo($p);

        $this->askDecision($p, $t)->assertOk();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/sendMessage')
            && $request['chat_id'] === '111'
            && str_contains($request['text'], 'Kararınız bekleniyor'));
    }

    public function test_telegram_hatasi_karar_kaydini_dusurmez(): void
    {
        Http::fake(function () {
            throw new \RuntimeException('Telegram ulaşılamıyor');
        });
        // Karar bildirimi TelegramApi'den geçer (28.10.2026) → token biçimi gerçek olmalı
        config(['services.telegram.bot_token' => '123456:'.str_repeat('A', 35)]);

        $p = $this->project();
        $portal = $this->portal($p, ['telegram_chat_id' => '555']);
        $t = $this->todo($p, ['portal_id' => $portal->id]);

        $this->askDecision($p, $t)->assertOk();

        $this->assertSame('decision', $t->fresh()->status);
        $this->assertNotNull($t->fresh()->decision_question);
    }

    // ── 6) Üst model denetim soruları ───────────────────────────────────────

    /**
     * SORU 1: 'decision' statüsündeki todo status=open kilidini tetikliyor mu?
     * TETİKLEMEMELİ — kullanıcı günlerce karar vermeyebilir, bu sürede diğer
     * işler akmaya devam etmeli.
     */
    public function test_karar_bekleyen_todo_is_cekmeyi_kilitlemez(): void
    {
        $p = $this->project();
        $bekleyen = $this->todo($p, ['title' => 'Kararı bekleyen iş', 'status' => 'in_progress']);
        $this->askDecision($p, $bekleyen)->assertOk();

        $yeniIs = $this->todo($p, ['title' => 'Sıradaki iş']);

        $res = $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos?status=open');
        $res->assertOk();

        $this->assertNull($res->json('locked'), 'decision statüsü eşzamanlılık kilidini tetiklememeli');
        $this->assertSame([$yeniIs->id], array_column($res->json('todos'), 'id'));
    }

    /**
     * SORU 2: Ajan aynı todo'ya İKİNCİ kez karar sorunca eski cevap temizleniyor mu?
     * TEMİZLENMELİ — aksi halde yeni soru anında "cevaplanmış" görünür ve runner
     * eski cevapla resume ederdi.
     */
    public function test_ikinci_karar_istegi_eski_cevabi_temizler(): void
    {
        $p = $this->project();
        $portal = $this->portal($p);
        $t = $this->todo($p, ['portal_id' => $portal->id, 'status' => 'in_progress']);

        $this->askDecision($p, $t)->assertOk();
        $this->answerFromPortal($p, $portal, $t, 'Evet, arşivle olsun')->assertOk();
        $this->assertSame([$t->id], array_column($this->decisionReady($p), 'id'));

        // Ajan resume etti, ilerledi, İKİNCİ karar noktasına geldi.
        // refresh() şart: bellekteki model bayat, status alanı dirty görünmezdi.
        $t->refresh();
        $t->update(['status' => 'in_progress']);
        $ikinciSid = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
        $this->askDecision($p, $t, [
            'question' => 'Arşiv kaydı kaç gün saklansın?',
            'options' => ['30 gün', '90 gün'],
            'session_id' => $ikinciSid,
        ])->assertOk();

        $fresh = $t->fresh();
        $this->assertNull($fresh->decision_answer, 'Yeni soruda eski cevap temizlenmeli');
        $this->assertNull($fresh->decision_answered_at);
        $this->assertSame($ikinciSid, $fresh->decision_session_id);
        $this->assertSame(['30 gün', '90 gün'], $fresh->decision_options);

        $this->assertSame([], $this->decisionReady($p), 'Cevapsız yeni soru resume tetiklememeli');
    }

    /**
     * SORU 3: Karar alanları portal yanıtında geliyor mu? (frontend'in okuduğu yol)
     */
    public function test_karar_alanlari_portal_yanitinda_gelir(): void
    {
        $p = $this->project();
        $portal = $this->portal($p);
        $t = $this->todo($p, ['portal_id' => $portal->id]);

        $this->askDecision($p, $t)->assertOk();

        $res = $this->getJson("/api/portal/{$p->client_key}/p/{$portal->token}")->assertOk();

        $todo = collect($res->json('todos'))->firstWhere('id', $t->id);
        $this->assertSame('decision', $todo['status']);
        $this->assertStringContainsString('arşivle', $todo['decision_question']);
        $this->assertSame(['Evet, arşivle olsun', 'Hayır, silme kalsın'], $todo['decision_options']);
        $this->assertNull($todo['decision_answer']);

        // Karar bekleyen iş "devam eden" sayılır (tamamlanmış değil)
        $this->assertSame(1, $res->json('stats.open'));
        $this->assertSame(0, $res->json('stats.done'));

        // Cevap verilince aynı yol cevabı da taşımalı (buton yerine "iletildi" mesajı)
        $this->answerFromPortal($p, $portal, $t, 'Evet, arşivle olsun')->assertOk();
        $todo = collect($this->getJson("/api/portal/{$p->client_key}/p/{$portal->token}")->json('todos'))
            ->firstWhere('id', $t->id);
        $this->assertSame('Evet, arşivle olsun', $todo['decision_answer']);
    }

    /**
     * MySQL FIELD() sqlite'ta yoktur; admin ucu (project) FIELD ile gruplar.
     * Uygulama kodunu bozmadan test edebilmek için sqlite bağlantısına aynı
     * semantikte shim takılır (0 = listede yok, MySQL ile birebir).
     */
    private function registerSqliteFieldFunction(): void
    {
        $connection = \Illuminate\Support\Facades\DB::connection();
        if ($connection->getDriverName() !== 'sqlite') {
            return;
        }

        $pdo = $connection->getPdo();
        $impl = function ($value, ...$list) {
            $index = array_search((string) $value, array_map('strval', $list), true);
            return $index === false ? 0 : $index + 1;
        };

        if (method_exists($pdo, 'createFunction')) {
            $pdo->createFunction('FIELD', $impl, -1); // PHP 8.4+ Pdo\Sqlite
        } else {
            $pdo->sqliteCreateFunction('FIELD', $impl, -1);
        }
    }

    /** Admin yanıtında da karar alanları gelmeli (panel modalı bunu okur). */
    public function test_karar_alanlari_admin_yanitinda_gelir(): void
    {
        $this->registerSqliteFieldFunction();

        $user = User::factory()->subscribed()->create(['role' => 'user']);
        $p = $this->project(['created_by' => $user->id]);
        $t = $this->todo($p);

        $this->askDecision($p, $t)->assertOk();

        $res = $this->actingAs($user, 'web')->getJson("/api/admin/projects/{$p->id}")->assertOk();
        $todo = collect($res->json('todos'))->firstWhere('id', $t->id);

        $this->assertSame('decision', $todo['status']);
        $this->assertStringContainsString('arşivle', $todo['decision_question']);
    }

    /**
     * Admin listesinde kullanıcı aksiyonu bekleyen iş EN ÜSTTE görünür —
     * yeni açılmış ve daha öncelikli işlerin bile üstünde.
     */
    public function test_karar_bekleyen_is_admin_listesinde_en_ustte(): void
    {
        $this->registerSqliteFieldFunction();

        $user = User::factory()->subscribed()->create(['role' => 'user']);
        $p = $this->project(['created_by' => $user->id]);

        $kararBekleyen = $this->todo($p, ['title' => 'Kararı bekleyen', 'priority' => 'low']);
        $this->askDecision($p, $kararBekleyen)->assertOk();

        // Daha yeni + daha öncelikli açık iş — yine de kararın ALTINDA kalmalı
        $acikKritik = $this->todo($p, ['title' => 'Yeni kritik iş', 'priority' => 'critical']);

        $todos = $this->actingAs($user, 'web')
            ->getJson("/api/admin/projects/{$p->id}")
            ->assertOk()
            ->json('todos');

        $this->assertSame(
            [$kararBekleyen->id, $acikKritik->id],
            collect($todos)->pluck('id')->all(),
            'Karar bekleyen iş admin listesinin başında olmalı'
        );
    }

    /** 'decision' statüsündeki todo dev API'de statusLabel'ı Türkçe verir. */
    public function test_status_label_karar_bekliyor(): void
    {
        $p = $this->project();
        $t = $this->todo($p, ['status' => 'decision']);

        $this->assertSame('Karar Bekliyor', $t->statusLabel());
    }

    /**
     * Cevaplanan karar runner işi alana kadar 'decision' durumunda kalır (iş 760, 05.11.2026): etiket "Karar Bekliyor"
     * demez, cevabın alındığını söyler. Runner işi alınca etiket yine durumdan gelir.
     */
    public function test_status_label_cevaplanmis_karar_sirada_der(): void
    {
        $p = $this->project();
        $t = $this->todo($p, ['status' => 'decision']);
        [$ok, , $mesaj] = app(\App\Services\Decisions\DecisionService::class)->answer($t, 'Evet', 'acar');

        $this->assertTrue($ok);
        $this->assertStringContainsString('Runner sırası gelince', $mesaj);
        $t->refresh();
        $this->assertSame('decision', $t->status, 'cevap durumu çevirmez; işi runner alır');
        $this->assertTrue($t->decisionAnswered());
        $this->assertSame('Karar verildi · sırada', $t->statusLabel());

        $t->forceFill(['status' => 'in_progress'])->save();
        $this->assertFalse($t->decisionAnswered());
        $this->assertSame('Devam Ediyor', $t->statusLabel());

        $bos = $this->todo($p, ['status' => 'decision', 'decision_answer' => '  ']);
        $this->assertSame('Karar Bekliyor', $bos->statusLabel(), 'boşluk cevap sayılmaz');
    }

    /** Proje istatistiklerinde karar bekleyen iş sayılır. */
    public function test_proje_statistiginde_karar_sayisi_doner(): void
    {
        $p = $this->project();
        $t = $this->todo($p, ['status' => 'in_progress']);
        $this->askDecision($p, $t)->assertOk();

        $this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/project')
            ->assertOk()
            ->assertJsonPath('stats.decision', 1)
            ->assertJsonPath('stats.in_progress', 0);
    }
}
