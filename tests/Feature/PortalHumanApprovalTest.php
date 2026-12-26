<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Portal bazında "yalnız insan onayı" sözleşmesi (26.09.2026).
 *
 * NEDEN: onay modu yalnız proje bazındaydı. "ai" modundaki bir projede
 * otomatik kaynaklı bir portal (okuloncesievrak log taraması) her bulguda
 * talep açıyor, runner bunu onay kuyruğunda görüp ayrı bir approver oturumu
 * başlatıyordu — ölçüldü: bulgu başına 8-34 tur, oturum başı milyonlarca
 * token. Bayrak açık portalın talepleri:
 *   - approver kuyruğunda (pending_approval=1) GÖRÜNMEZ,
 *   - ajan /approve ile onaylayamaz (403),
 *   - panelden insan onaylayınca runner işi normal yoldan alır.
 * Aynı projedeki diğer portallar ve varsayılan (false) davranış DEĞİŞMEZ —
 * her testte kontrol grubu vardır.
 */
class PortalHumanApprovalTest extends TestCase
{
    use RefreshDatabase;

    private function aiProjesi(?User $owner = null): Project
    {
        return Project::create([
            'name' => 'Proje-ai',
            'created_by' => $owner?->id,
            'requires_approval' => true,
            'human_approval' => false,
        ]);
    }

    private function portalTodo(Project $p, bool $insanOnayi): Todo
    {
        $portal = ClientPortal::create([
            'project_id' => $p->id,
            'name' => $insanOnayi ? 'Log taraması' : 'Müşteri',
            'human_approval' => $insanOnayi,
        ]);

        return $p->todos()->create([
            'title' => $insanOnayi ? 'Log bulgusu' : 'Müşteri talebi',
            'status' => 'open',
            'priority' => 'medium',
            'portal_id' => $portal->id,
            'approved' => false,
        ]);
    }

    private function onayKuyrugu(Project $p): array
    {
        return array_column(
            $this->withHeader('X-API-Key', $p->api_key)
                ->getJson('/api/dev/todos?pending_approval=1')
                ->assertOk()
                ->json('todos'),
            'id'
        );
    }

    public function test_yeni_portal_varsayilan_olarak_insan_onayi_istemez(): void
    {
        $p = Project::create(['name' => 'X']);
        $portal = $p->portals()->create(['name' => 'M']);

        $this->assertFalse($portal->fresh()->human_approval);
    }

    public function test_insan_onayli_portalin_talebi_onay_kuyrugunda_gorunmez(): void
    {
        $p = $this->aiProjesi();
        $logTalebi = $this->portalTodo($p, true);
        $musteriTalebi = $this->portalTodo($p, false);

        $kuyruk = $this->onayKuyrugu($p);

        $this->assertNotContains($logTalebi->id, $kuyruk, 'İnsan onaylı portalın talebi ajana gösterilmemeli.');
        $this->assertSame([$musteriTalebi->id], $kuyruk, 'Aynı projedeki normal portal talebi kuyrukta KALMALI.');
    }

    public function test_yalniz_insan_onayli_talep_varsa_kuyruk_bos_doner(): void
    {
        // Runner kuyruğu boş görünce approver oturumu HİÇ açmaz.
        $p = $this->aiProjesi();
        $this->portalTodo($p, true);

        $this->assertSame([], $this->onayKuyrugu($p));
    }

    public function test_ajan_insan_onayli_portalin_talebini_onaylayamaz(): void
    {
        $p = $this->aiProjesi();
        $logTalebi = $this->portalTodo($p, true);
        $musteriTalebi = $this->portalTodo($p, false);

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson("/api/dev/todos/{$logTalebi->id}/approve")
            ->assertForbidden();
        $this->assertFalse((bool) $logTalebi->fresh()->approved);

        // Kontrol grubu: normal portal talebini ajan onaylayabilir (ai modu).
        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson("/api/dev/todos/{$musteriTalebi->id}/approve")
            ->assertOk();
        $this->assertTrue((bool) $musteriTalebi->fresh()->approved);
    }

    public function test_panelden_onaylanan_talebi_runner_alir(): void
    {
        // /api/dev abonelik kapısı: sahibi aboneli olmalı.
        $owner = User::factory()->subscribed()->create();
        $p = $this->aiProjesi($owner);
        $logTalebi = $this->portalTodo($p, true);

        // Onaydan önce runner işi göremez (mevcut onay kapısı).
        $this->assertSame([], $this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/todos?status=open')->json('todos'));

        $this->actingAs($owner, 'web')
            ->postJson("/api/admin/todos/{$logTalebi->id}/approve")
            ->assertOk();

        $gorulen = array_column($this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/todos?status=open')->json('todos'), 'id');
        $this->assertSame([$logTalebi->id], $gorulen);
    }

    public function test_sahibi_panelden_ayari_acip_kapatabilir(): void
    {
        $owner = User::factory()->create();
        $p = $this->aiProjesi($owner);
        $portal = $p->portals()->create(['name' => 'Log taraması']);

        $this->actingAs($owner, 'web')
            ->putJson("/api/admin/portals/{$portal->id}", ['human_approval' => true])
            ->assertOk()
            ->assertJsonPath('portal.human_approval', true)
            ->assertJsonPath('portal.name', 'Log taraması');
        $this->assertTrue($portal->fresh()->human_approval);

        $this->actingAs($owner, 'web')
            ->putJson("/api/admin/portals/{$portal->id}", ['human_approval' => false])
            ->assertOk()
            ->assertJsonPath('portal.human_approval', false);
        $this->assertFalse($portal->fresh()->human_approval);
    }

    public function test_yalniz_ad_degisince_ayar_korunur(): void
    {
        $owner = User::factory()->create();
        $p = $this->aiProjesi($owner);
        $portal = $p->portals()->create(['name' => 'Eski', 'human_approval' => true]);

        $this->actingAs($owner, 'web')
            ->putJson("/api/admin/portals/{$portal->id}", ['name' => 'Yeni'])
            ->assertOk();

        $this->assertSame('Yeni', $portal->fresh()->name);
        $this->assertTrue($portal->fresh()->human_approval, 'Ad güncellemesi ayarı sıfırlamamalı.');
    }

    public function test_baskasinin_portalinda_ayar_degistirilemez(): void
    {
        $owner = User::factory()->create();
        $p = $this->aiProjesi($owner);
        $portal = $p->portals()->create(['name' => 'Log taraması']);

        $this->actingAs(User::factory()->create(), 'web')
            ->putJson("/api/admin/portals/{$portal->id}", ['human_approval' => true])
            ->assertNotFound();

        $this->assertFalse($portal->fresh()->human_approval);
    }

    public function test_gecersiz_deger_reddedilir(): void
    {
        $owner = User::factory()->create();
        $p = $this->aiProjesi($owner);
        $portal = $p->portals()->create(['name' => 'Log taraması']);

        $this->actingAs($owner, 'web')
            ->putJson("/api/admin/portals/{$portal->id}", ['human_approval' => 'belki'])
            ->assertUnprocessable();

        $this->assertFalse($portal->fresh()->human_approval);
    }
}
