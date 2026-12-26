<?php

namespace Tests\Feature;

use App\Models\Machine;
use App\Models\Project;
use App\Models\User;
use App\Services\RunnerPresence;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Runner nabzı — proje bazlı "son görülme" (23.09.2026).
 *
 * Proje anahtarıyla gelen HER /api/dev isteği projeye damga vurur (dakikada en
 * çok bir yazma). POST /api/dev/heartbeat eski runner'larla uyum ve meşgul
 * turlar için durur; gövdedeki makine adı (eskiden bilgisayar adı) SAKLANMAZ.
 */
class RunnerHeartbeatTest extends TestCase
{
    use RefreshDatabase;

    private function project(?User $owner = null): Project
    {
        return Project::create(['name' => 'Nabız Projesi '.uniqid(), 'created_by' => $owner?->id]);
    }

    private function seenAt(Project $p): ?string
    {
        return DB::table('projects')->where('id', $p->id)->value('runner_last_seen_at');
    }

    // ── Kimlik ───────────────────────────────────────────────────────────────

    public function test_anahtarsiz_istek_401_doner(): void
    {
        $this->postJson('/api/dev/heartbeat', ['machine' => 'mac-1'])->assertStatus(401);
    }

    public function test_gecersiz_anahtar_401_doner_ve_damga_vurmaz(): void
    {
        $p = $this->project();

        $this->withHeader('X-API-Key', 'uydurma-anahtar')
            ->postJson('/api/dev/heartbeat', ['machine' => 'mac-1'])
            ->assertStatus(401);

        $this->assertNull($this->seenAt($p));
    }

    // ── Damga ────────────────────────────────────────────────────────────────

    public function test_nabiz_projeye_damga_vurur(): void
    {
        $p = $this->project();

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson('/api/dev/heartbeat', ['machine' => 'ofis-mac', 'os_type' => 'mac'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertNotNull($this->seenAt($p));
    }

    public function test_is_sorgusu_da_nabiz_sayilir(): void
    {
        $p = $this->project();

        $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos?status=open')->assertOk();

        $this->assertNotNull($this->seenAt($p), 'Eski runner\'lar da iş sorgusuyla nabız verir');
    }

    public function test_damga_yalniz_anahtarin_projesine_vurulur(): void
    {
        $a = $this->project();
        $b = $this->project();

        $this->withHeader('X-API-Key', $a->api_key)->getJson('/api/dev/todos')->assertOk();

        $this->assertNotNull($this->seenAt($a));
        $this->assertNull($this->seenAt($b));
    }

    public function test_dakikada_en_cok_bir_yazma(): void
    {
        $p = $this->project();

        $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos')->assertOk();
        $ilk = $this->seenAt($p);

        $this->travel(30)->seconds();
        $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos')->assertOk();
        $this->assertSame($ilk, $this->seenAt($p), '60 sn dolmadan yeniden yazılmamalı');

        $this->travel(RunnerPresence::TOUCH_THROTTLE_SECONDS + 1)->seconds();
        $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos')->assertOk();
        $this->assertNotSame($ilk, $this->seenAt($p));
    }

    public function test_damga_projenin_updated_at_alanina_dokunmaz(): void
    {
        $p = $this->project();
        DB::table('projects')->where('id', $p->id)->update(['updated_at' => '2026-01-01 00:00:00']);

        $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos')->assertOk();

        $this->assertSame('2026-01-01 00:00:00', DB::table('projects')->where('id', $p->id)->value('updated_at'));
    }

    public function test_nabiz_yazilamazsa_istek_dusmez_ve_uyari_yazilir(): void
    {
        // 6.10.2026 taşıma günü: projects satırı kilitliydi, nabız güncellemesi 1205 verdi ve ajanın isteği 500 ile düştü.
        $p = $this->project();
        Log::spy();
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) {
            if (stripos(ltrim($sql), 'update') === 0 && str_contains($sql, 'runner_last_seen_at')) {
                throw new QueryException('mysql', $sql, $bindings,
                    new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
            }
        });

        $this->withHeader('X-API-Key', $p->api_key)->getJson('/api/dev/todos?status=open')
            ->assertOk()
            ->assertJsonStructure(['todos']);

        $this->assertNull($this->seenAt($p));
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($mesaj, $baglam) => $mesaj === 'Runner nabzı yazılamadı' && $baglam['project_id'] === $p->id)
            ->once();
    }

    // ── Gizlilik ─────────────────────────────────────────────────────────────

    public function test_makine_adi_saklanmaz(): void
    {
        $p = $this->project();

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson('/api/dev/heartbeat', ['machine' => 'Aydins-MacBook-Pro.local', 'os_type' => 'mac'])
            ->assertOk();

        $this->assertSame(0, Machine::count(), 'Bilgisayar adı sahipsiz tabloya yazılmamalı');
        $this->assertStringNotContainsString(
            'Aydins-MacBook-Pro',
            json_encode(DB::table('projects')->where('id', $p->id)->first())
        );
    }

    public function test_makine_adi_olmadan_da_calisir(): void
    {
        $p = $this->project();

        $this->withHeader('X-API-Key', $p->api_key)->postJson('/api/dev/heartbeat', [])->assertOk();

        $this->assertNotNull($this->seenAt($p));
    }

    public function test_gecersiz_os_type_reddedilir(): void
    {
        $p = $this->project();

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson('/api/dev/heartbeat', ['machine' => 'x', 'os_type' => 'amiga'])
            ->assertStatus(422);
    }

    public function test_yuz_karakteri_asan_ad_reddedilir(): void
    {
        $p = $this->project();

        $this->withHeader('X-API-Key', $p->api_key)
            ->postJson('/api/dev/heartbeat', ['machine' => str_repeat('a', 101)])
            ->assertStatus(422);
    }
}
