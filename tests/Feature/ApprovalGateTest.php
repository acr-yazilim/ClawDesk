<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Onay motoru (Onay Modu) sözleşmesi.
 *
 * Panelde tek seçim var, kod iki bayrağa açıyor (AdminProject.vue):
 *   auto  → requires_approval=false, human_approval=false  ("onay yok, tam otonom")
 *   ai    → requires_approval=true,  human_approval=false  ("approver ajanı onaylar")
 *   human → requires_approval=true,  human_approval=true   ("yalnız panelden onaylanır")
 *
 * İki ayrı kapı var, karıştırılmamalı:
 *   1) DOĞUŞ  — todo hangi approved değeriyle yaratılır (moda + kaynağa bağlı)
 *   2) ÇEKME  — runner ?status=open ile hangi todo'ları görebilir (applyApprovalGate)
 *
 * Portal kaynağı kimlik doğrulamasızdır: içeriği güvenilmez kabul edilir ve
 * proje "auto" modda olsa bile onay bekler.
 */
class ApprovalGateTest extends TestCase
{
    use RefreshDatabase;

    private const MODES = [
        'auto'  => ['requires_approval' => false, 'human_approval' => false],
        'ai'    => ['requires_approval' => true,  'human_approval' => false],
        'human' => ['requires_approval' => true,  'human_approval' => true],
    ];

    private function project(string $mode, ?User $owner = null): Project
    {
        return Project::create(array_merge(
            ['name' => "Proje-$mode", 'created_by' => $owner?->id],
            self::MODES[$mode]
        ));
    }

    private function portalTodo(Project $p, array $attrs = []): Todo
    {
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri Portalı']);

        return $p->todos()->create(array_merge([
            'title'     => 'Portalden gelen talep',
            'status'    => 'open',
            'priority'  => 'medium',
            'portal_id' => $portal->id,
            'approved'  => false,
        ], $attrs));
    }

    /** Güvenilir kaynak: portal_id NULL (admin paneli / dev API / ajan zinciri) */
    private function trustedTodo(Project $p, array $attrs = []): Todo
    {
        return $p->todos()->create(array_merge([
            'title'    => 'Güvenilir kaynaktan todo',
            'status'   => 'open',
            'priority' => 'medium',
            'approved' => false,
        ], $attrs));
    }

    /** Runner'ın iş çekme sorgusu — gate tam olarak burada uygulanır. */
    private function runnerSees(Project $p): array
    {
        return $this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/todos?status=open')
            ->assertOk()
            ->json('todos');
    }

    // ── 1) DOĞUŞ: dev API (güvenilir kaynak) ────────────────────────────────

    public function test_dev_api_todo_auto_modda_onayli_dogar(): void
    {
        $p = $this->project('auto');

        $res = $this->withHeader('X-API-Key', $p->api_key)
            ->postJson('/api/dev/todos', ['title' => 'Ajanin actigi is']);

        $res->assertCreated();
        $this->assertTrue((bool) $res->json('todo.approved'));
    }

    public function test_dev_api_todo_ai_ve_human_modda_onay_bekler(): void
    {
        foreach (['ai', 'human'] as $mode) {
            $p = $this->project($mode);

            $res = $this->withHeader('X-API-Key', $p->api_key)
                ->postJson('/api/dev/todos', ['title' => 'Ajanin actigi is']);

            $res->assertCreated();
            $this->assertFalse((bool) $res->json('todo.approved'), "mod=$mode onaysız doğmalı");
        }
    }

    // ── 2) DOĞUŞ: portal (güvenilmez kaynak) ────────────────────────────────

    /**
     * Güvenlik sözleşmesi: portal kimlik doğrulamasızdır. Proje "auto" (tam
     * otonom) modda olsa bile portalden gelen todo onaysız doğar — aksi halde
     * dışarıdan gelen bir metin doğrudan developer/deployer'a akardı.
     */
    public function test_portal_todosu_her_modda_onaysiz_dogar(): void
    {
        foreach (array_keys(self::MODES) as $mode) {
            $p = $this->project($mode);
            $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Portal']);

            $res = $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos", [
                'description' => 'Silme butonu çalışmıyor',
                'priority'    => 'medium',
            ]);

            $res->assertCreated();
            $this->assertFalse(
                (bool) $res->json('todo.approved'),
                "mod=$mode: portal todo'su onaysız doğmalı (güvenilmez kaynak)"
            );
        }
    }

    // ── 3) ÇEKME: runner görünürlüğü ────────────────────────────────────────

    public function test_auto_modda_guvenilir_todo_gorunur(): void
    {
        $p = $this->project('auto');
        $t = $this->trustedTodo($p, ['approved' => true]);

        $this->assertSame([$t->id], array_column($this->runnerSees($p), 'id'));
    }

    /**
     * auto mod "onay yok" demek — ama bu YALNIZ güvenilir kaynak için geçerli.
     * Portalden gelen onaysız todo auto modda da runner'a görünmez.
     */
    public function test_auto_modda_onaysiz_portal_todosu_runnera_gorunmez(): void
    {
        $p = $this->project('auto');
        $this->portalTodo($p);

        $this->assertSame([], $this->runnerSees($p));
    }

    public function test_auto_modda_onaylanmis_portal_todosu_gorunur(): void
    {
        $p = $this->project('auto');
        $t = $this->portalTodo($p, ['approved' => true]);

        $this->assertSame([$t->id], array_column($this->runnerSees($p), 'id'));
    }

    /** ai modda güvenilir kaynak onaysız da olsa akar (designer zincirini kilitlememek için). */
    public function test_ai_modda_onaysiz_guvenilir_todo_gorunur(): void
    {
        $p = $this->project('ai');
        $t = $this->trustedTodo($p);

        $this->assertSame([$t->id], array_column($this->runnerSees($p), 'id'));
    }

    /** human modda hiçbir şey onaysız akmaz — güvenilir kaynak dahil. */
    public function test_human_modda_onaysiz_guvenilir_todo_gorunmez(): void
    {
        $p = $this->project('human');
        $this->trustedTodo($p);

        $this->assertSame([], $this->runnerSees($p));
    }

    public function test_human_modda_onaylanmis_todo_gorunur(): void
    {
        $p = $this->project('human');
        $t = $this->trustedTodo($p, ['approved' => true]);

        $this->assertSame([$t->id], array_column($this->runnerSees($p), 'id'));
    }

    // ── 4) show() kapısı — id'yi bilmek yetmemeli ───────────────────────────

    public function test_onaysiz_portal_todosunun_detayi_404_doner(): void
    {
        $p = $this->project('ai');
        $t = $this->portalTodo($p);

        $this->withHeader('X-API-Key', $p->api_key)
            ->getJson("/api/dev/todos/{$t->id}")
            ->assertNotFound();
    }

    public function test_onayli_todonun_detayi_okunabilir(): void
    {
        $p = $this->project('ai');
        $t = $this->portalTodo($p, ['approved' => true]);

        $this->withHeader('X-API-Key', $p->api_key)
            ->getJson("/api/dev/todos/{$t->id}")
            ->assertOk()
            ->assertJsonPath('todo.id', $t->id);
    }

    // ── 5) approve uçları ───────────────────────────────────────────────────

    public function test_human_modda_ajan_onayi_reddedilir(): void
    {
        $p = $this->project('human');
        $t = $this->portalTodo($p);

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson("/api/dev/todos/{$t->id}/approve")
            ->assertForbidden();

        $this->assertFalse((bool) $t->fresh()->approved);
    }

    public function test_ai_modda_ajan_onayi_kabul_edilir(): void
    {
        $p = $this->project('ai');
        $t = $this->portalTodo($p);

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson("/api/dev/todos/{$t->id}/approve")
            ->assertOk();

        $this->assertTrue((bool) $t->fresh()->approved);
    }

    public function test_panelden_insan_onayi_human_modda_da_calisir(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $p = $this->project('human', $admin);
        $t = $this->portalTodo($p);

        $this->actingAs($admin, 'web')
            ->postJson("/api/admin/todos/{$t->id}/approve")
            ->assertOk();

        $fresh = $t->fresh();
        $this->assertTrue((bool) $fresh->approved);
        $this->assertSame($admin->id, $fresh->approved_by);
    }

    // ── 6) developer/deployer derinlemesine savunma ─────────────────────────

    public function test_onaysiz_todo_developer_ajanina_gorunmez(): void
    {
        $p = $this->project('ai');
        $this->trustedTodo($p, ['assigned_agent' => 'developer']);

        $todos = $this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/todos?agent=developer')
            ->json('todos');

        $this->assertSame([], $todos);
    }

    // ── 7) eşzamanlılık kilidi ──────────────────────────────────────────────

    public function test_devam_eden_gorev_varken_is_cekilemez(): void
    {
        $p = $this->project('auto');
        $this->trustedTodo($p, ['approved' => true, 'status' => 'in_progress']);
        $this->trustedTodo($p, ['approved' => true]);

        $res = $this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/todos?status=open');

        $res->assertOk();
        $this->assertSame([], $res->json('todos'));
        $this->assertTrue($res->json('locked'));
    }

    // ── 8) "AI onayı" modunun asıl vaadi ────────────────────────────────────

    /**
     * ai modunun tek anlamı: onayı bir insan değil, approver ajanı verir.
     * Ajan onaylayacağı todo'yu bir şekilde LİSTELEYEBİLMELİ — aksi halde
     * portalden gelen her talep süresiz onay kuyruğunda kalır ve "AI onayı"
     * pratikte "insan onayı" ile aynı davranır.
     */
    public function test_ai_modda_approver_onay_bekleyen_todolari_listeleyebilir(): void
    {
        $p = $this->project('ai');
        $bekleyen = $this->portalTodo($p);

        $todos = $this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/todos?pending_approval=1')
            ->json('todos');

        $this->assertSame(
            [$bekleyen->id],
            array_column($todos, 'id'),
            'ai modunda approver ajanı onay bekleyen todo\'ları görebilmeli'
        );
    }

    /** human modda bu kuyruk ajana kapalı olmalı — onay yalnız panelden. */
    public function test_human_modda_onay_kuyrugu_ajana_kapalidir(): void
    {
        $p = $this->project('human');
        $this->portalTodo($p);

        $todos = $this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/todos?pending_approval=1')
            ->json('todos');

        $this->assertSame([], $todos);
    }

    /** Kuyruk yalnız onay bekleyenleri taşır — onaylanmış iş buraya düşmez. */
    public function test_onay_kuyrugu_onaylanmis_todolari_icermez(): void
    {
        $p = $this->project('ai');
        $this->portalTodo($p, ['approved' => true]);
        $this->trustedTodo($p);

        $todos = $this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/todos?pending_approval=1')
            ->assertOk()
            ->json('todos');

        $this->assertSame([], $todos);
    }

    /**
     * KAPANMIŞ iş kuyruktan DÜŞER.
     *
     * Ajan reddettiği talebi onaylamadan closed'a çeker (prompt gereği). Statü
     * süzgeci olmadan bu todo kuyrukta sonsuza dek kalıyordu: runner her turda
     * "onay bekleyen var" görüp boşuna claude oturumu açıyor, kota yanıyor ve
     * round-robin o projeye kilitleniyordu. (Canlı bulgu: rotasinav todo #157)
     */
    public function test_kapatilan_talep_onay_kuyrugundan_duser(): void
    {
        $p = $this->project('ai');
        $reddedilen = $this->portalTodo($p, ['status' => 'closed']);

        $todos = $this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/todos?pending_approval=1')
            ->assertOk()
            ->json('todos');

        $this->assertSame([], $todos, 'Onaylanmadan kapatılan talep kuyrukta kalmamalı');
        // Kayıt duruyor, yalnız kuyruktan düştü (silinmedi/onaylanmadı)
        $this->assertFalse((bool) $reddedilen->fresh()->approved);
    }

    /** done olmuş işin onayı anlamsız — o da kuyrukta görünmez. */
    public function test_tamamlanmis_talep_onay_kuyrugunda_gorunmez(): void
    {
        $p = $this->project('ai');
        $this->portalTodo($p, ['status' => 'done']);

        $todos = $this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/todos?pending_approval=1')
            ->assertOk()
            ->json('todos');

        $this->assertSame([], $todos);
    }

    /** Süzgeç fazla geniş olmamalı: gerçekten bekleyen talep görünmeye devam eder. */
    public function test_acik_talep_onay_kuyrugunda_gorunmeye_devam_eder(): void
    {
        $p = $this->project('ai');
        $bekleyen = $this->portalTodo($p, ['status' => 'open']);
        $this->portalTodo($p, ['status' => 'closed']);          // reddedilmiş
        $this->portalTodo($p, ['status' => 'done']);            // bitmiş

        $todos = $this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/todos?pending_approval=1')
            ->assertOk()
            ->json('todos');

        $this->assertSame(
            [$bekleyen->id],
            array_column($todos, 'id'),
            'Yalnız kapanmamış talepler kuyrukta kalmalı'
        );
    }

    /** in_progress/review de kapanmış sayılmaz — kuyrukta kalırlar. */
    public function test_devam_eden_talepler_kuyrukta_kalir(): void
    {
        foreach (['in_progress', 'review'] as $status) {
            $p = $this->project('ai');
            $t = $this->portalTodo($p, ['status' => $status]);

            $todos = $this->withHeader('X-API-Key', $p->api_key)
                ->getJson('/api/dev/todos?pending_approval=1')
                ->assertOk()
                ->json('todos');

            $this->assertSame([$t->id], array_column($todos, 'id'), "status=$status kuyrukta kalmalı");
        }
    }

    /** Uçtan uca: approver kuyruktan okur → onaylar → iş runner'a açılır. */
    public function test_approver_onayladiktan_sonra_todo_runnera_acilir(): void
    {
        $p = $this->project('ai');
        $t = $this->portalTodo($p);

        $this->assertSame([], $this->runnerSees($p), 'onay öncesi runner görmemeli');

        $kuyruk = $this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/todos?pending_approval=1')
            ->json('todos');
        $this->assertSame([$t->id], array_column($kuyruk, 'id'));

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson("/api/dev/todos/{$t->id}/approve")
            ->assertOk();

        $this->assertSame([$t->id], array_column($this->runnerSees($p), 'id'));
    }

    // ── 9) kapı atlatma: listeleme, show()'un 404'ünü delmemeli ─────────────

    /**
     * show() onaysız portal todo'suna 404 verir. Aynı gövde (title+description)
     * status'suz bir listelemeden de sızmamalı — eskiden onay kapısı yalnız
     * status=open sorgusunda çalıştığı için düz "GET /todos" kapıyı atlatıyordu.
     */
    public function test_statussuz_listeleme_onaysiz_portal_todosunu_sizdirmaz(): void
    {
        $p = $this->project('human');
        $this->portalTodo($p, ['description' => 'gizli kalmasi gereken govde']);

        $res = $this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/todos')
            ->assertOk();

        $this->assertSame([], $res->json('todos'));
        $res->assertDontSee('gizli kalmasi gereken govde');
    }

    /** Aynı sızıntı ?agent= ve ?priority= gibi diğer filtre şekillerinde de olmamalı. */
    public function test_diger_filtreler_de_onay_kapisina_tabidir(): void
    {
        $p = $this->project('human');
        $this->portalTodo($p, ['priority' => 'high']);

        foreach (['?priority=high', '?status=review', '?agent=designer'] as $qs) {
            $todos = $this->withHeader('X-API-Key', $p->api_key)
                ->getJson("/api/dev/todos$qs")
                ->assertOk()
                ->json('todos');

            $this->assertSame([], $todos, "sorgu=$qs onay kapısını atlatmamalı");
        }
    }
}
