<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RegistersSqliteFieldFunction;
use Tests\TestCase;

/**
 * "İş yapıldıysa fiilen onaylıdır" değişmezi.
 *
 * Kök neden (canlıda 4 kayıt): AI onay modunda güvenilir kaynaklı todo'lar
 * `approved=false` doğuyor, onay kapısı onları `portal_id IS NULL` kuralıyla
 * geçiriyor, orkestratör işi bitiriyor; `/approve` ucu yalnız portal kuyruğu
 * için çağrıldığından bayrak hiç true olmuyordu → panelde tamamlanmış görevler
 * "⏳ Onay bekliyor" görünüyordu.
 *
 * Kilitlenen kurallar:
 *   1) `done`a geçen iş onaylı sayılır (approved_by NULL — onay insandan gelmedi).
 *   2) `closed` için YAPILMAZ: approver'ın red yolu onaylamadan closed'a çekmektir.
 *   3) Zaten onaylı kaydın approved_at'i DEĞİŞMEZ.
 *   4) Geri açılışta onay GERİ ALINMAZ.
 *   5) Geçmiş kayıtlar backfill migration'ı ile düzelir.
 */
class TodoAutoApproveOnDoneTest extends TestCase
{
    use RefreshDatabase;
    use RegistersSqliteFieldFunction;

    private const MIGRATION = 'migrations/2026_09_01_000002_backfill_approved_for_done_todos.php';

    private function owner(): User
    {
        return User::factory()->create(['role' => 'user']);
    }

    /** Varsayılan: AI onay modu (requires_approval=1, human_approval=0) — hatanın çıktığı mod. */
    private function project(?User $owner = null, array $attrs = []): Project
    {
        return Project::create(array_merge([
            'name' => 'Onay Değişmezi Projesi',
            'created_by' => $owner?->id,
            'requires_approval' => true,
            'human_approval' => false,
        ], $attrs));
    }

    private function todo(Project $p, array $attrs = []): Todo
    {
        return $p->todos()->create(array_merge([
            'title' => 'Ajanın bitirdiği iş',
            'status' => 'open',
            'priority' => 'medium',
            'approved' => false,
        ], $attrs));
    }

    private function backfill(): int
    {
        return (require database_path(self::MIGRATION))->backfillApprovedDone();
    }

    // ── 1) Model dikişi ──────────────────────────────────────────────────────

    public function test_done_yapilinca_onay_bayragi_dolar(): void
    {
        $todo = $this->todo($this->project());
        $this->assertFalse($todo->approved);

        $todo->update(['status' => 'done']);

        $todo->refresh();
        $this->assertTrue($todo->approved, 'Biten iş onaylı sayılmalı');
        $this->assertNotNull($todo->approved_at);
        $this->assertNull($todo->approved_by, 'Onay insandan gelmedi → approved_by NULL');
    }

    public function test_closed_onay_uretmez(): void
    {
        $todo = $this->todo($this->project());

        $todo->update(['status' => 'closed']);

        $todo->refresh();
        $this->assertFalse($todo->approved, 'Reddedilip kapatılan iş onaylı sayılmamalı');
        $this->assertNull($todo->approved_at);
    }

    public function test_zaten_onayli_isin_onay_ani_degismez(): void
    {
        $owner = $this->owner();
        $todo = $this->todo($this->project($owner));
        $todo->update(['approved' => true, 'approved_at' => now()->subDays(2), 'approved_by' => $owner->id]);
        $ilk = $todo->fresh()->approved_at;

        $this->travel(3)->hours();
        $todo->fresh()->update(['status' => 'done']);

        $fresh = $todo->fresh();
        $this->assertTrue($ilk->equalTo($fresh->approved_at), 'Var olan onay anı korunmalı');
        $this->assertSame($owner->id, (int) $fresh->approved_by, 'İnsan onayının izi silinmemeli');
    }

    public function test_geri_acilista_onay_geri_alinmaz(): void
    {
        $todo = $this->todo($this->project());
        $todo->update(['status' => 'done']);
        $this->assertTrue($todo->fresh()->approved);

        $todo->fresh()->update(['status' => 'open']);

        $this->assertTrue($todo->fresh()->approved, 'Onay geri alınmaz (yalnız bitiş damgası silinir)');
        $this->assertNull($todo->fresh()->completed_at);
    }

    public function test_done_dan_closed_a_gecen_is_onayli_kalir(): void
    {
        $todo = $this->todo($this->project());
        $todo->update(['status' => 'done']);
        $todo->fresh()->update(['status' => 'closed']);

        $this->assertTrue($todo->fresh()->approved, 'Önce biten sonra kapatılan iş onaylı kalmalı');
    }

    public function test_bitmemis_statuler_onay_uretmez(): void
    {
        foreach (['open', 'in_progress', 'review', 'decision'] as $status) {
            $todo = $this->todo($this->project(), ['status' => $status]);
            $this->assertFalse($todo->fresh()->approved, "$status onay üretmemeli");
        }
    }

    public function test_done_dogan_todo_dogusta_onaylanir(): void
    {
        $todo = $this->todo($this->project(), ['status' => 'done']);

        $this->assertTrue($todo->fresh()->approved);
    }

    // ── 2) Uçlar ─────────────────────────────────────────────────────────────

    public function test_dev_api_status_ucu_onaylar(): void
    {
        $p = $this->project();
        $todo = $this->todo($p);

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson("/api/dev/todos/{$todo->id}/status", ['status' => 'done'])
            ->assertOk();

        $this->assertTrue($todo->fresh()->approved);
    }

    public function test_dev_api_closed_ucu_onaylamaz(): void
    {
        $p = $this->project();
        $todo = $this->todo($p);

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson("/api/dev/todos/{$todo->id}/status", ['status' => 'closed'])
            ->assertOk();

        $this->assertFalse($todo->fresh()->approved);
    }

    public function test_panel_status_ucu_onaylar(): void
    {
        $owner = $this->owner();
        $todo = $this->todo($this->project($owner));

        $res = $this->actingAs($owner, 'web')
            ->postJson("/api/admin/todos/{$todo->id}/status", ['status' => 'done']);

        $res->assertOk();
        $this->assertTrue((bool) $res->json('todo.approved'), 'Panel yanıtı onaylı dönmeli');
        $this->assertTrue($todo->fresh()->approved);
    }

    /** İnsan onayı modunda da aynı: iş bittiyse bayrak düzelir (statüyü yetkili yol yazar). */
    public function test_insan_onayi_modunda_da_biten_is_onayli_olur(): void
    {
        $owner = $this->owner();
        $p = $this->project($owner, ['human_approval' => true]);
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);
        $todo = $this->todo($p, ['portal_id' => $portal->id]);

        $this->actingAs($owner, 'web')
            ->postJson("/api/admin/todos/{$todo->id}/status", ['status' => 'done'])
            ->assertOk();

        $this->assertTrue($todo->fresh()->approved);
    }

    /** Onay kapısı bozulmadı: onaysız portal todo'su hâlâ runner'a görünmez. */
    public function test_onay_kapisi_bozulmadi(): void
    {
        $p = $this->project(null, ['human_approval' => true]);
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);
        $this->todo($p, ['portal_id' => $portal->id]);

        $res = $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos?status=open');

        $res->assertOk();
        $this->assertSame([], $res->json('todos'));
    }

    // ── 3) Panel görünümü (API verisi) ───────────────────────────────────────

    public function test_panel_yanitinda_biten_is_onayli_gelir(): void
    {
        $this->registerSqliteFieldFunction();

        $owner = $this->owner();
        $p = $this->project($owner);
        $todo = $this->todo($p);
        $todo->update(['status' => 'done']);

        $res = $this->actingAs($owner, 'web')->getJson("/api/admin/projects/{$p->id}");

        $res->assertOk();
        $this->assertTrue((bool) $res->json('todos.0.approved'),
            'Panel kartı "Onay bekliyor" göstermemeli — veri onaylı gelmeli');
    }

    // ── 4) Backfill (migration) ──────────────────────────────────────────────

    public function test_backfill_biten_onaysiz_kayitlari_duzeltir(): void
    {
        $p = $this->project();
        $bitmis = $this->todo($p, ['status' => 'done']);
        $kapali = $this->todo($p, ['status' => 'closed']);
        $acik = $this->todo($p);

        // Migration öncesi dünya: bayrak false, damga geçmişte (toplu sorgu
        // model olayını tetiklemez → dikiş geri yazmaz).
        $gecmis = now()->subDays(4)->startOfMinute();
        DB::table('todos')->whereIn('id', [$bitmis->id, $kapali->id, $acik->id])->update([
            'approved' => false,
            'approved_at' => null,
            'completed_at' => $gecmis,
            'updated_at' => now()->subDay()->startOfMinute(),
        ]);

        $this->assertSame(1, $this->backfill(), 'Yalnız done+onaysız kayıt düzeltilmeli');

        $this->assertTrue($bitmis->fresh()->approved);
        $this->assertSame($gecmis->toDateTimeString(), $bitmis->fresh()->approved_at->toDateTimeString(),
            'Onay anı bitiş damgasından alınmalı');
        $this->assertNull($bitmis->fresh()->approved_by);

        $this->assertFalse($kapali->fresh()->approved, 'closed kayda dokunulmamalı');
        $this->assertFalse($acik->fresh()->approved, 'Açık işe dokunulmamalı');
    }

    public function test_backfill_damga_yoksa_updated_at_kullanir(): void
    {
        $p = $this->project();
        $todo = $this->todo($p, ['status' => 'done']);

        $guncelleme = now()->subDays(2)->startOfMinute();
        DB::table('todos')->where('id', $todo->id)->update([
            'approved' => false,
            'approved_at' => null,
            'completed_at' => null,
            'updated_at' => $guncelleme,
        ]);

        $this->assertSame(1, $this->backfill());
        $this->assertSame($guncelleme->toDateTimeString(), $todo->fresh()->approved_at->toDateTimeString());
    }

    public function test_backfill_onayli_kaydi_ezmez(): void
    {
        $owner = $this->owner();
        $p = $this->project($owner);
        $todo = $this->todo($p, ['status' => 'done']);
        $todo->update(['approved_at' => now()->subDays(9), 'approved_by' => $owner->id]);
        $onayAni = $todo->fresh()->approved_at;

        $this->assertSame(0, $this->backfill(), 'Onaylı kayda dokunulmamalı');

        $fresh = $todo->fresh();
        $this->assertSame($onayAni->toDateTimeString(), $fresh->approved_at->toDateTimeString());
        $this->assertSame($owner->id, (int) $fresh->approved_by);
    }

    public function test_backfill_ikinci_kosumda_bos_doner(): void
    {
        $p = $this->project();
        $todo = $this->todo($p, ['status' => 'done']);
        DB::table('todos')->where('id', $todo->id)->update(['approved' => false, 'approved_at' => null]);

        $this->assertSame(1, $this->backfill());
        $this->assertSame(0, $this->backfill(), 'Idempotent olmalı');
    }
}
