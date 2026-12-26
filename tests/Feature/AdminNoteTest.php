<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RegistersSqliteFieldFunction;
use Tests\TestCase;

/**
 * "Yönetici talimatı" (admin_note) sözleşmesi.
 *
 * Müşteri portaldan görev açar, yönetici panelden onaylar. Yönetici onaydan
 * ÖNCE (ya da sonra) göreve kendi talimatını yazabilir. Ajan bu notu müşterinin
 * `description` metninin ÜSTÜNDE tutar: not isteği iptal etmez, YÖNLENDİRİR.
 *
 * Kilitlenen sözleşmeler:
 *   1) Onay + not tek istekte yazılır (admin_note + admin_note_by + admin_note_at).
 *   2) Notsuz onay ESKİSİ GİBİ çalışır ve VAR OLAN notu silmez (regresyon).
 *   3) Not onaydan sonra da güncellenir; boş gönderim üç alanı da NULL'a çeker.
 *   4) Ajan (dev API) notu OKUR ama YAZAMAZ/SİLEMEZ — not yalnız panelden gelir.
 *   5) Not İÇ nottur: müşteri portalının hiçbir yanıtında alan adı bile GEÇMEZ.
 */
class AdminNoteTest extends TestCase
{
    use RefreshDatabase;
    use RegistersSqliteFieldFunction;

    private const NOTE = 'Bu işi ödeme modülünde yap, fatura servisine dokunma.';

    /** Müşteri yanıtlarında hiçbir koşulda görünmemesi gereken alanlar */
    private const HIDDEN = ['admin_note', 'admin_note_by', 'admin_note_at'];

    private function owner(): User
    {
        return User::factory()->subscribed()->create(['role' => 'user']);
    }

    private function project(User $owner, array $attrs = []): Project
    {
        return Project::create(array_merge([
            'name' => 'Talimat Projesi',
            'created_by' => $owner->id,
            'requires_approval' => true,
            'human_approval' => true,
        ], $attrs));
    }

    private function todo(Project $p, array $attrs = []): Todo
    {
        return $p->todos()->create(array_merge([
            'title' => 'Sepette indirim görünmüyor',
            'description' => 'Müşteri açıklaması: indirim kuponu sepette görünmüyor.',
            'status' => 'open',
            'priority' => 'medium',
            'approved' => false,
        ], $attrs));
    }

    // ── 1) Onay + yönetici talimatı ──────────────────────────────────────────

    public function test_onayla_gonderilen_talimat_yazar_ve_gorevi_onaylar(): void
    {
        $owner = $this->owner();
        $todo = $this->todo($this->project($owner));

        $res = $this->actingAs($owner, 'web')
            ->postJson("/api/admin/todos/{$todo->id}/approve", ['admin_note' => self::NOTE]);

        $res->assertOk();
        $todo->refresh();

        $this->assertTrue($todo->approved, 'Onay bayrağı set edilmedi');
        $this->assertNotNull($todo->approved_at);
        $this->assertSame(self::NOTE, $todo->admin_note);
        $this->assertSame($owner->id, (int) $todo->admin_note_by);
        $this->assertNotNull($todo->admin_note_at);
        $this->assertSame(self::NOTE, $res->json('todo.admin_note'));
    }

    public function test_notsuz_onay_eskisi_gibi_calisir(): void
    {
        $owner = $this->owner();
        $todo = $this->todo($this->project($owner));

        $res = $this->actingAs($owner, 'web')->postJson("/api/admin/todos/{$todo->id}/approve");

        $res->assertOk();
        $todo->refresh();

        $this->assertTrue($todo->approved);
        $this->assertSame($owner->id, (int) $todo->approved_by);
        $this->assertNull($todo->admin_note);
        $this->assertNull($todo->admin_note_by);
        $this->assertNull($todo->admin_note_at);
    }

    public function test_bos_notla_onay_var_olan_talimati_silmez(): void
    {
        $owner = $this->owner();
        $todo = $this->todo($this->project($owner), [
            'admin_note' => self::NOTE,
            'admin_note_by' => $owner->id,
            'admin_note_at' => now(),
        ]);

        $this->actingAs($owner, 'web')
            ->postJson("/api/admin/todos/{$todo->id}/approve", ['admin_note' => ''])
            ->assertOk();

        $todo->refresh();
        $this->assertTrue($todo->approved);
        $this->assertSame(self::NOTE, $todo->admin_note, 'Onay, mevcut talimatı silmemeli');
    }

    public function test_onaydaki_talimat_bosluklardan_arindirilir(): void
    {
        $owner = $this->owner();
        $todo = $this->todo($this->project($owner));

        $this->actingAs($owner, 'web')
            ->postJson("/api/admin/todos/{$todo->id}/approve", ['admin_note' => "  " . self::NOTE . "  \n"])
            ->assertOk();

        $this->assertSame(self::NOTE, $todo->refresh()->admin_note);
    }

    public function test_yalniz_bosluktan_ibaret_not_kaydedilmez(): void
    {
        $owner = $this->owner();
        $todo = $this->todo($this->project($owner));

        $this->actingAs($owner, 'web')
            ->postJson("/api/admin/todos/{$todo->id}/approve", ['admin_note' => "   \n  "])
            ->assertOk();

        $todo->refresh();
        $this->assertTrue($todo->approved);
        $this->assertNull($todo->admin_note);
    }

    public function test_asiri_uzun_not_reddedilir(): void
    {
        $owner = $this->owner();
        $todo = $this->todo($this->project($owner));

        $this->actingAs($owner, 'web')
            ->postJson("/api/admin/todos/{$todo->id}/approve", ['admin_note' => str_repeat('a', 10001)])
            ->assertStatus(422);

        $todo->refresh();
        $this->assertNull($todo->admin_note);
        $this->assertFalse($todo->approved, 'Doğrulama hatasında onay da yazılmamalı');
    }

    public function test_baskasinin_gorevi_onaylanamaz_ve_not_yazilamaz(): void
    {
        $owner = $this->owner();
        $yabanci = $this->owner();
        $todo = $this->todo($this->project($owner));

        $this->actingAs($yabanci, 'web')
            ->postJson("/api/admin/todos/{$todo->id}/approve", ['admin_note' => self::NOTE])
            ->assertNotFound();

        $todo->refresh();
        $this->assertNull($todo->admin_note);
        $this->assertFalse($todo->approved);
    }

    // ── 2) Onaydan sonra not güncelleme / silme ──────────────────────────────

    public function test_update_ucu_talimati_gunceller(): void
    {
        $owner = $this->owner();
        $todo = $this->todo($this->project($owner), [
            'approved' => true,
            'admin_note' => 'Eski talimat',
            'admin_note_by' => $owner->id,
            'admin_note_at' => now()->subDay(),
        ]);
        $eskiZaman = $todo->admin_note_at;

        $res = $this->actingAs($owner, 'web')
            ->postJson("/api/admin/todos/{$todo->id}/update", ['admin_note' => self::NOTE]);

        $res->assertOk();
        $todo->refresh();

        $this->assertSame(self::NOTE, $todo->admin_note);
        $this->assertSame($owner->id, (int) $todo->admin_note_by);
        $this->assertTrue($todo->admin_note_at->gt($eskiZaman), 'Zaman damgası yenilenmedi');
        $this->assertTrue($todo->approved, 'Not güncellemesi onay durumunu bozmamalı');
        $this->assertSame(self::NOTE, $res->json('todo.admin_note'));
    }

    public function test_bos_gonderim_talimati_siler(): void
    {
        $owner = $this->owner();
        $todo = $this->todo($this->project($owner), [
            'approved' => true,
            'admin_note' => self::NOTE,
            'admin_note_by' => $owner->id,
            'admin_note_at' => now(),
        ]);

        $this->actingAs($owner, 'web')
            ->postJson("/api/admin/todos/{$todo->id}/update", ['admin_note' => ''])
            ->assertOk();

        $todo->refresh();
        $this->assertNull($todo->admin_note);
        $this->assertNull($todo->admin_note_by);
        $this->assertNull($todo->admin_note_at);
    }

    public function test_null_gonderim_de_talimati_siler(): void
    {
        $owner = $this->owner();
        $todo = $this->todo($this->project($owner), [
            'admin_note' => self::NOTE,
            'admin_note_by' => $owner->id,
            'admin_note_at' => now(),
        ]);

        $this->actingAs($owner, 'web')
            ->postJson("/api/admin/todos/{$todo->id}/update", ['admin_note' => null])
            ->assertOk();

        $this->assertNull($todo->refresh()->admin_note);
    }

    public function test_alan_gonderilmezse_422_doner_ve_not_degismez(): void
    {
        $owner = $this->owner();
        $todo = $this->todo($this->project($owner), [
            'admin_note' => self::NOTE,
            'admin_note_by' => $owner->id,
            'admin_note_at' => now(),
        ]);

        $this->actingAs($owner, 'web')
            ->postJson("/api/admin/todos/{$todo->id}/update", [])
            ->assertStatus(422);

        $this->assertSame(self::NOTE, $todo->refresh()->admin_note);
    }

    public function test_baskasinin_gorevinde_not_guncellenemez(): void
    {
        $owner = $this->owner();
        $yabanci = $this->owner();
        $todo = $this->todo($this->project($owner), ['admin_note' => self::NOTE]);

        $this->actingAs($yabanci, 'web')
            ->postJson("/api/admin/todos/{$todo->id}/update", ['admin_note' => 'ele geçirildi'])
            ->assertNotFound();

        $this->assertSame(self::NOTE, $todo->refresh()->admin_note);
    }

    public function test_giris_yapmamis_kullanici_not_yazamaz(): void
    {
        $todo = $this->todo($this->project($this->owner()));

        $this->postJson("/api/admin/todos/{$todo->id}/update", ['admin_note' => self::NOTE])
            ->assertStatus(401);

        $this->assertNull($todo->refresh()->admin_note);
    }

    // ── 3) Dev API (ajan) — notu OKUR ────────────────────────────────────────

    public function test_dev_api_listesinde_talimat_doner(): void
    {
        $owner = $this->owner();
        $p = $this->project($owner, ['human_approval' => false, 'requires_approval' => false]);
        $this->todo($p, ['approved' => true, 'admin_note' => self::NOTE]);

        $res = $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos?status=open');

        $res->assertOk();
        $this->assertSame(self::NOTE, $res->json('todos.0.admin_note'));
    }

    public function test_dev_api_notsuz_tododa_alan_null_doner(): void
    {
        $owner = $this->owner();
        $p = $this->project($owner, ['human_approval' => false, 'requires_approval' => false]);
        $this->todo($p, ['approved' => true]);

        $res = $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos?status=open');

        $res->assertOk();
        $this->assertArrayHasKey('admin_note', $res->json('todos.0'));
        $this->assertNull($res->json('todos.0.admin_note'));
    }

    public function test_dev_api_detayinda_talimat_doner(): void
    {
        $owner = $this->owner();
        $p = $this->project($owner, ['human_approval' => false, 'requires_approval' => false]);
        $todo = $this->todo($p, ['approved' => true, 'admin_note' => self::NOTE]);

        $res = $this->withHeader('X-API-Key', $p->api_key)->getJson("/api/dev/todos/{$todo->id}");

        $res->assertOk();
        $this->assertSame(self::NOTE, $res->json('todo.admin_note'));
    }

    /** Ajan notu DEĞİŞTİREMEZ: talimat yalnız panelden gelir (only() süzgeci). */
    public function test_dev_api_update_talimati_degistiremez(): void
    {
        $owner = $this->owner();
        $p = $this->project($owner, ['human_approval' => false, 'requires_approval' => false]);
        $todo = $this->todo($p, ['approved' => true, 'admin_note' => self::NOTE]);

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson("/api/dev/todos/{$todo->id}/update", [
                'admin_note' => 'ajan sildi',
                'priority' => 'high',
            ])
            ->assertOk();

        $todo->refresh();
        $this->assertSame(self::NOTE, $todo->admin_note, 'Ajan yönetici talimatını ezememeli');
        $this->assertSame('high', $todo->priority, 'Diğer alanların güncellenmesi bozulmamalı');
    }

    /** Onay kapısı korunur: notlu ama alınamaz todo ajana yine görünmez. */
    public function test_onaysiz_portal_todosu_talimatli_olsa_da_ajana_gorunmez(): void
    {
        $owner = $this->owner();
        $p = $this->project($owner);
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);
        $this->todo($p, ['portal_id' => $portal->id, 'approved' => false, 'admin_note' => self::NOTE]);

        $res = $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos?status=open');

        $res->assertOk();
        $this->assertSame([], $res->json('todos'));
    }

    // ── 4) Panel — yönetici notu GÖRÜR ───────────────────────────────────────

    public function test_panel_proje_yanitinda_talimat_gorunur(): void
    {
        // Admin ucu sıralamayı FIELD() ile yapar — CI'nın sqlite'ında shim gerekir.
        $this->registerSqliteFieldFunction();

        $owner = $this->owner();
        $p = $this->project($owner);
        $this->todo($p, ['admin_note' => self::NOTE]);

        $res = $this->actingAs($owner, 'web')->getJson("/api/admin/projects/{$p->id}");

        $res->assertOk();
        $this->assertSame(self::NOTE, $res->json('todos.0.admin_note'));
    }

    // ── 5) Müşteri portalı — not SIZMAZ ──────────────────────────────────────

    public function test_portal_listesinde_talimat_alanlari_yok(): void
    {
        $owner = $this->owner();
        $p = $this->project($owner);
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);
        $this->todo($p, ['portal_id' => $portal->id, 'admin_note' => self::NOTE, 'admin_note_by' => $owner->id, 'admin_note_at' => now()]);

        // Token'sız ana portal 23.09.2026'da kapatıldı — yalnız kişisel portal kaldı.
        foreach (["/api/portal/{$p->client_key}/p/{$portal->token}"] as $url) {
            $res = $this->getJson($url);
            $res->assertOk();

            foreach (self::HIDDEN as $field) {
                $this->assertArrayNotHasKey($field, $res->json('todos.0'), "$url → $field sızdı");
            }
            $res->assertJsonMissing(['admin_note' => self::NOTE]);
            $this->assertStringNotContainsString(self::NOTE, $res->getContent());
        }
    }

    public function test_portal_talep_olusturma_yanitinda_talimat_alanlari_yok(): void
    {
        $owner = $this->owner();
        $p = $this->project($owner);
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);

        $res = $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos", [
            'description' => 'Yeni talep',
            'priority' => 'medium',
        ]);

        $res->assertCreated();
        foreach (self::HIDDEN as $field) {
            $this->assertArrayNotHasKey($field, $res->json('todo'), "$field sızdı");
        }
    }

    public function test_portal_karar_cevabi_yanitinda_talimat_alanlari_yok(): void
    {
        Http::fake();

        $owner = $this->owner();
        $p = $this->project($owner);
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);
        $portal->bindChat('123');
        $todo = $this->todo($p, [
            'portal_id' => $portal->id,
            'approved' => true,
            'status' => 'decision',
            'decision_question' => 'A mı B mi?',
            'decision_session_id' => '3f2b1c9a-7d4e-4c8b-9a1f-0e5d6c7b8a90',
            'admin_note' => self::NOTE,
            'admin_note_by' => $owner->id,
            'admin_note_at' => now(),
        ]);

        $res = $this->postJson(
            "/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$todo->id}/decision",
            ['answer' => 'A olsun', 'decision_version' => $todo->fresh()->decision_version]
        );

        $res->assertOk();
        foreach (self::HIDDEN as $field) {
            $this->assertArrayNotHasKey($field, $res->json('todo'), "$field sızdı");
        }
        $this->assertStringNotContainsString(self::NOTE, $res->getContent());
    }

    /** Karar bildirimi (Telegram) müşteriye giderken not metnini taşımaz. */
    public function test_karar_bildiriminde_talimat_metni_gecmez(): void
    {
        Http::fake();
        // Karar bildirimi TelegramApi'den geçer (28.10.2026) → token biçimi gerçek olmalı
        config(['services.telegram.bot_token' => '123456:test-token-abcdefghijklmnopqrstuvw']);

        $owner = $this->owner();
        $p = $this->project($owner, ['human_approval' => false, 'requires_approval' => false]);
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);
        $portal->bindChat('999');
        $todo = $this->todo($p, [
            'portal_id' => $portal->id,
            'approved' => true,
            'status' => 'in_progress',
            'admin_note' => self::NOTE,
        ]);

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson("/api/dev/todos/{$todo->id}/decision", [
                'question' => 'A mı B mi?',
                'session_id' => '3f2b1c9a-7d4e-4c8b-9a1f-0e5d6c7b8a90',
            ])
            ->assertOk();

        Http::assertSent(function ($request) {
            return !str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), self::NOTE);
        });
    }

    // ── 6) Gizleme yardımcısı (portal blade akışının dayanağı) ───────────────

    public function test_hide_admin_note_in_model_koleksiyon_ve_sayfalayiciyi_kapsar(): void
    {
        $owner = $this->owner();
        $p = $this->project($owner);
        $this->todo($p, ['admin_note' => self::NOTE, 'admin_note_by' => $owner->id, 'admin_note_at' => now()]);

        $tekil = Todo::hideAdminNoteIn($p->todos()->first())->toArray();
        $koleksiyon = Todo::hideAdminNoteIn($p->todos()->get())->first()->toArray();
        $sayfali = Todo::hideAdminNoteIn($p->todos()->paginate(10))->first()->toArray();

        foreach ([$tekil, $koleksiyon, $sayfali] as $i => $row) {
            foreach (self::HIDDEN as $field) {
                $this->assertArrayNotHasKey($field, $row, "dal $i → $field gizlenmedi");
            }
        }

        // Gizleme yalnız not alanlarını kapsar; gövde müşteriye görünmeye devam eder
        $this->assertArrayHasKey('description', $tekil);
    }
}
