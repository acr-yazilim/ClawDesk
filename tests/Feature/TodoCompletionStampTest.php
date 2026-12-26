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
 * Görev bitiş damgası (`completed_at`) sözleşmesi.
 *
 * Panel kartlarında "açılış → bitiş + geçen süre" gösterilebilsin diye eklendi;
 * `updated_at` bu iş için güvenilmez (admin_note, yorum vb. onu ileri atar).
 *
 * Kilitlenen kurallar:
 *   1) done/closed'a geçişte damga BİR KEZ basılır (done→closed ilk anı korur).
 *   2) Geri açılışta (open/in_progress/review/decision) damga NULL'lanır.
 *   3) Mantık TEK yerdedir (Todo modelinin saving olayı) → hangi uç yazarsa
 *      yazsın (dev API, panel, karar akışı) aynı sonucu verir.
 *   4) Eski kayıtlar migration ile updated_at'ten backfill edilir.
 */
class TodoCompletionStampTest extends TestCase
{
    use RefreshDatabase;
    use RegistersSqliteFieldFunction;

    private function owner(): User
    {
        return User::factory()->create(['role' => 'user']);
    }

    private function project(?User $owner = null, array $attrs = []): Project
    {
        return Project::create(array_merge([
            'name' => 'Bitiş Damgası Projesi',
            'created_by' => $owner?->id,
            'requires_approval' => false,
            'human_approval' => false,
        ], $attrs));
    }

    private function todo(Project $p, array $attrs = []): Todo
    {
        return $p->todos()->create(array_merge([
            'title' => 'Sepette indirim görünmüyor',
            'status' => 'open',
            'priority' => 'medium',
            'approved' => true,
        ], $attrs));
    }

    // ── 1) Model dikişi (tek nokta) ──────────────────────────────────────────

    public function test_done_yapilinca_damga_basilir(): void
    {
        $todo = $this->todo($this->project());
        $this->assertNull($todo->completed_at);

        $todo->update(['status' => 'done']);

        $todo->refresh();
        $this->assertNotNull($todo->completed_at);
        $this->assertTrue($todo->completed_at->diffInMinutes(now()) < 1);
    }

    public function test_closed_yapilinca_da_damga_basilir(): void
    {
        $todo = $this->todo($this->project());

        $todo->update(['status' => 'closed']);

        $this->assertNotNull($todo->fresh()->completed_at);
    }

    public function test_done_dan_closed_a_gecerken_ilk_damga_korunur(): void
    {
        $todo = $this->todo($this->project());
        $todo->update(['status' => 'done']);
        $ilk = $todo->fresh()->completed_at;

        $this->travel(2)->hours();
        $todo->fresh()->update(['status' => 'closed']);

        $this->assertTrue(
            $ilk->equalTo($todo->fresh()->completed_at),
            'done→closed geçişi ilk bitiş anını DEĞİŞTİRMEMELİ'
        );
    }

    public function test_ikinci_kez_done_kaydedilince_damga_degismez(): void
    {
        $todo = $this->todo($this->project());
        $todo->update(['status' => 'done']);
        $ilk = $todo->fresh()->completed_at;

        $this->travel(3)->hours();
        $todo->fresh()->update(['status' => 'done', 'priority' => 'high']);

        $this->assertTrue($ilk->equalTo($todo->fresh()->completed_at));
    }

    public function test_geri_acilinca_damga_silinir(): void
    {
        $todo = $this->todo($this->project());
        $todo->update(['status' => 'done']);
        $this->assertNotNull($todo->fresh()->completed_at);

        $todo->fresh()->update(['status' => 'open']);

        $this->assertNull($todo->fresh()->completed_at, 'Yeniden açılan işin bitiş damgası kalmamalı');
    }

    public function test_bitmemis_statuler_damga_uretmez(): void
    {
        foreach (['open', 'in_progress', 'review'] as $status) {
            $todo = $this->todo($this->project(), ['status' => $status]);
            $this->assertNull($todo->fresh()->completed_at, "$status damga üretmemeli");
        }
    }

    public function test_bitmis_dogan_todo_dogusta_damgalanir(): void
    {
        $todo = $this->todo($this->project(), ['status' => 'done']);

        $this->assertNotNull($todo->fresh()->completed_at);
    }

    public function test_alakasiz_guncelleme_damgayi_bozmaz(): void
    {
        $owner = $this->owner();
        $todo = $this->todo($this->project($owner));
        $todo->update(['status' => 'done']);
        $ilk = $todo->fresh()->completed_at;

        $this->travel(1)->hours();
        $this->actingAs($owner, 'web')
            ->postJson("/api/admin/todos/{$todo->id}/update", ['admin_note' => 'Not eklendi'])
            ->assertOk();

        $this->assertTrue($ilk->equalTo($todo->fresh()->completed_at),
            'Yönetici talimatı güncellemesi bitiş damgasını kaydırmamalı');
    }

    // ── 2) Uçlar aynı dikişten geçiyor mu? ───────────────────────────────────

    public function test_dev_api_status_ucu_damgayi_yazar(): void
    {
        $p = $this->project();
        $todo = $this->todo($p);

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson("/api/dev/todos/{$todo->id}/status", ['status' => 'done'])
            ->assertOk();

        $this->assertNotNull($todo->fresh()->completed_at);
    }

    public function test_dev_api_status_ucu_geri_acinca_damgayi_siler(): void
    {
        $p = $this->project();
        $todo = $this->todo($p, ['status' => 'done']);
        $this->assertNotNull($todo->fresh()->completed_at);

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson("/api/dev/todos/{$todo->id}/status", ['status' => 'in_progress'])
            ->assertOk();

        $this->assertNull($todo->fresh()->completed_at);
    }

    public function test_panel_status_ucu_damgayi_yazar(): void
    {
        $owner = $this->owner();
        $todo = $this->todo($this->project($owner));

        $res = $this->actingAs($owner, 'web')
            ->postJson("/api/admin/todos/{$todo->id}/status", ['status' => 'done']);

        $res->assertOk();
        $this->assertNotNull($res->json('todo.completed_at'), 'Panel yanıtı damgayı taşımalı');
        $this->assertNotNull($todo->fresh()->completed_at);
    }

    /** Karar akışı: bitmiş iş karara düşerse (yeniden açılır) damga temizlenir. */
    public function test_karar_akisi_damgayi_temizler(): void
    {
        $p = $this->project();
        $todo = $this->todo($p, ['status' => 'in_progress']);
        $todo->update(['status' => 'done']);
        $this->assertNotNull($todo->fresh()->completed_at);

        // Karar istenebilmesi için iş yeniden aktif hâle getirilir
        $todo->fresh()->update(['status' => 'in_progress']);

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson("/api/dev/todos/{$todo->id}/decision", [
                'question' => 'A mı B mi?',
                'session_id' => '3f2b1c9a-7d4e-4c8b-9a1f-0e5d6c7b8a90',
            ])->assertOk();

        $fresh = $todo->fresh();
        $this->assertSame('decision', $fresh->status);
        $this->assertNull($fresh->completed_at, 'Karar bekleyen iş bitmiş sayılmaz');
    }

    // ── 3) API yanıtı ────────────────────────────────────────────────────────

    public function test_panel_proje_yanitinda_completed_at_doner(): void
    {
        $this->registerSqliteFieldFunction();

        $owner = $this->owner();
        $p = $this->project($owner);
        $todo = $this->todo($p);
        $todo->update(['status' => 'done']);

        $res = $this->actingAs($owner, 'web')->getJson("/api/admin/projects/{$p->id}");

        $res->assertOk();
        $this->assertArrayHasKey('completed_at', $res->json('todos.0'));
        $this->assertNotNull($res->json('todos.0.completed_at'));
    }

    public function test_acik_tododa_completed_at_null_doner(): void
    {
        $this->registerSqliteFieldFunction();

        $owner = $this->owner();
        $p = $this->project($owner);
        $this->todo($p);

        $res = $this->actingAs($owner, 'web')->getJson("/api/admin/projects/{$p->id}");

        $res->assertOk();
        $this->assertArrayHasKey('completed_at', $res->json('todos.0'));
        $this->assertNull($res->json('todos.0.completed_at'));
    }

    /** Portal'a sızması sorun değil ama alanın orada da tutarlı olduğunu görelim. */
    public function test_portal_yanitinda_damga_tutarli(): void
    {
        $p = $this->project();
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);
        $todo = $this->todo($p, ['portal_id' => $portal->id]);
        $todo->update(['status' => 'done']);

        $res = $this->getJson("/api/portal/{$p->client_key}/p/{$portal->token}");

        $res->assertOk();
        $this->assertNotNull($res->json('todos.0.completed_at'));
    }

    // ── 4) Backfill (migration) ──────────────────────────────────────────────

    public function test_migration_backfill_eski_bitmis_kayitlari_doldurur(): void
    {
        $p = $this->project();
        $bitmis = $this->todo($p, ['status' => 'done']);
        $kapali = $this->todo($p, ['status' => 'closed']);
        $acik = $this->todo($p, ['status' => 'open']);

        // Migration ÖNCESİ dünyayı taklit et: damgalar boş, updated_at geçmişte.
        // Toplu sorgu model olayını tetiklemez — damga geri yazılmaz.
        $gecmis = now()->subDays(3)->startOfMinute();
        DB::table('todos')->whereIn('id', [$bitmis->id, $kapali->id, $acik->id])
            ->update(['completed_at' => null, 'updated_at' => $gecmis]);

        $migration = require database_path('migrations/2026_09_01_000001_add_completed_at_to_todos.php');
        $etkilenen = $migration->backfillCompletedAt();

        $this->assertSame(2, $etkilenen, 'Yalnız done/closed kayıtlar doldurulmalı');
        $this->assertSame($gecmis->toDateTimeString(), $bitmis->fresh()->completed_at->toDateTimeString());
        $this->assertSame($gecmis->toDateTimeString(), $kapali->fresh()->completed_at->toDateTimeString());
        $this->assertNull($acik->fresh()->completed_at, 'Açık iş backfill edilmemeli');
    }

    public function test_backfill_var_olan_damgayi_ezmez(): void
    {
        $p = $this->project();
        $todo = $this->todo($p, ['status' => 'done']);
        $damga = $todo->fresh()->completed_at;

        DB::table('todos')->where('id', $todo->id)->update(['updated_at' => now()->addDays(5)]);

        $migration = require database_path('migrations/2026_09_01_000001_add_completed_at_to_todos.php');
        $this->assertSame(0, $migration->backfillCompletedAt(), 'Damgalı kayda dokunulmamalı');
        $this->assertSame($damga->toDateTimeString(), $todo->fresh()->completed_at->toDateTimeString());
    }
}
