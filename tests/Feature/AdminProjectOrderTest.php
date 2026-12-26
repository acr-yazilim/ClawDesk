<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Panel proje listesinin sırası: en çok açık işi olan proje en üstte.
 * Açık iş = durumu `done` ya da `closed` olmayan iş (karttaki "Açık" sayısı).
 */
class AdminProjectOrderTest extends TestCase
{
    use RefreshDatabase;

    private function proje(User $sahip, string $ad, string $olusturma, array $durumlar = []): Project
    {
        $p = Project::create(['name' => $ad, 'created_by' => $sahip->id]);
        $p->forceFill(['created_at' => $olusturma])->save();
        foreach ($durumlar as $i => $durum) {
            Todo::create(['project_id' => $p->id, 'title' => "$ad işi $i", 'status' => $durum]);
        }

        return $p;
    }

    private function adlar(User $kim, string $sorgu = ''): array
    {
        $res = $this->actingAs($kim, 'web')->getJson('/api/admin/projects'.$sorgu);
        $res->assertOk();

        return collect($res->json('projects'))->pluck('name')->all();
    }

    public function test_en_cok_acik_isi_olan_proje_en_ustte(): void
    {
        $u = User::factory()->create();
        $this->proje($u, 'Yeni ve boş', '2026-11-30 10:00:00');
        $this->proje($u, 'Eski, üç açık', '2026-01-01 10:00:00', ['open', 'in_progress', 'decision']);
        $this->proje($u, 'Bir açık', '2026-06-01 10:00:00', ['review']);

        $this->assertSame(['Eski, üç açık', 'Bir açık', 'Yeni ve boş'], $this->adlar($u));
    }

    public function test_biten_ve_kapanan_is_siralamada_sayilmaz(): void
    {
        $u = User::factory()->create();
        $this->proje($u, 'Çok bitmiş', '2026-11-30 10:00:00', ['done', 'done', 'closed', 'closed', 'done']);
        $this->proje($u, 'Tek açık', '2026-01-01 10:00:00', ['open', 'done']);

        $res = $this->actingAs($u, 'web')->getJson('/api/admin/projects');
        $this->assertSame(['Tek açık', 'Çok bitmiş'], collect($res->json('projects'))->pluck('name')->all());
        $this->assertSame([1, 0], collect($res->json('projects'))->pluck('open_todos_count')->all());
        $this->assertSame([2, 5], collect($res->json('projects'))->pluck('todos_count')->all());
    }

    public function test_esitlikte_yeni_proje_once_gelir(): void
    {
        $u = User::factory()->create();
        $this->proje($u, 'Eski', '2026-01-01 10:00:00', ['open']);
        $this->proje($u, 'Yeni', '2026-11-01 10:00:00', ['open']);
        $this->proje($u, 'Orta', '2026-06-01 10:00:00', ['open']);

        $this->assertSame(['Yeni', 'Orta', 'Eski'], $this->adlar($u));
    }

    public function test_siralama_sayfalar_arasinda_surer_ve_proje_tekrarlanmaz(): void
    {
        $u = User::factory()->create();
        // Aynı açık iş sayısı ve aynı oluşturma anı: sırayı id sabitler.
        for ($i = 1; $i <= 5; $i++) {
            $this->proje($u, "Boş $i", '2026-05-05 10:00:00');
        }
        $this->proje($u, 'En yoğun', '2026-01-01 10:00:00', ['open', 'open']);

        $bir = $this->adlar($u, '?per_page=3&page=1');
        $iki = $this->adlar($u, '?per_page=3&page=2');

        $this->assertSame('En yoğun', $bir[0]);
        $this->assertCount(6, array_unique(array_merge($bir, $iki)));
        $this->assertSame(['En yoğun', 'Boş 5', 'Boş 4', 'Boş 3', 'Boş 2', 'Boş 1'], array_merge($bir, $iki));
    }

    public function test_yonetici_tum_projeler_gorunumunde_de_ayni_sira(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $baska = User::factory()->create(['role' => 'user']);
        $this->proje($admin, 'Yöneticinin boş projesi', '2026-11-30 10:00:00');
        $this->proje($baska, 'Başkasının yoğun projesi', '2026-01-01 10:00:00', ['open', 'open']);

        $this->assertSame(
            ['Başkasının yoğun projesi', 'Yöneticinin boş projesi'],
            $this->adlar($admin, '?scope=all')
        );
        // Kendi görünümünde başkasının projesi yine yok.
        $this->assertSame(['Yöneticinin boş projesi'], $this->adlar($admin));
    }
}
