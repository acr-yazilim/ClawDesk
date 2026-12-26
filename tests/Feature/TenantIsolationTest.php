<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Kullanıcılar arası izolasyon — 23.09.2026 güvenlik adımı (Adım 0).
 *
 *  1) Token'sız "ana portal" kapalı: linkin sonunu silen müşteri projenin bütün
 *     işlerini göremez ve oradan iş açamaz. Açabildiği iş portal_id=NULL doğup
 *     onay kapısında "güvenilir kaynak" sayılıyor, otomatik modda doğrudan
 *     runner'a gidiyordu (KRİTİK).
 *  2) Portal işi hiçbir modda onaysız runner'a gitmez.
 *  3) Platform Telegram botunun ayarları yalnız yöneticiye görünür.
 *  4) Runner yapılandırması (proje API anahtarları) yalnız kullanıcının KENDİ
 *     projelerini içerir — yönetici dahil.
 *  5) Yöneticinin "tümü" listesinde başkalarının anahtarları dönmez.
 */
class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'user', bool $subscribed = true): User
    {
        return User::factory()->create([
            'role' => $role,
            'subscription_plan' => $subscribed ? 'monthly' : 'free',
            'subscription_ends_at' => $subscribed ? now()->addMonth() : null,
        ]);
    }

    private function project(?User $owner, array $attrs = []): Project
    {
        return Project::create(array_merge([
            'name' => 'Proje '.uniqid(),
            'created_by' => $owner?->id,
            'requires_approval' => false,
            'human_approval' => false,
            'orchestrator_enabled' => true,
        ], $attrs));
    }

    private function portal(Project $p, string $name = 'Müşteri'): ClientPortal
    {
        return ClientPortal::create(['project_id' => $p->id, 'name' => $name]);
    }

    private function runnerOpenTodos(Project $p): array
    {
        return $this->withHeader('X-API-Key', $p->api_key)
            ->getJson('/api/dev/todos?status=open')
            ->assertOk()
            ->json('todos');
    }

    // ── 1) Token'sız ana portal ─────────────────────────────────────────────

    public function test_tokensiz_portaldan_is_acilamaz(): void
    {
        $p = $this->project($this->user());

        $res = $this->postJson("/api/portal/{$p->client_key}/todos", ['description' => 'dışarıdan komut']);

        $this->assertContains($res->status(), [404, 405]);
        $this->assertSame(0, $p->todos()->count());
    }

    public function test_tokensiz_portal_verisi_donmez(): void
    {
        $p = $this->project($this->user());
        $p->todos()->create(['title' => 'Gizli iş', 'status' => 'open', 'priority' => 'medium', 'approved' => true]);

        $this->getJson("/api/portal/{$p->client_key}")->assertNotFound();
    }

    // ── 2) Portal işi onaysız runner'a gitmez ───────────────────────────────

    public function test_otomatik_modda_portal_isi_onaysiz_runnera_gitmez(): void
    {
        $p = $this->project($this->user()); // auto mod
        $portal = $this->portal($p);

        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos", ['description' => 'müşteri talebi'])
            ->assertCreated();

        $todo = $p->todos()->firstOrFail();
        $this->assertSame($portal->id, $todo->portal_id, 'portal işi portal_id ile doğmalı');
        $this->assertFalse((bool) $todo->approved);
        $this->assertSame([], $this->runnerOpenTodos($p), 'onaysız portal işi runner kuyruğunda görünmemeli');
    }

    public function test_portal_yalniz_kendi_islerini_gorur(): void
    {
        $p = $this->project($this->user());
        $a = $this->portal($p, 'A');
        $b = $this->portal($p, 'B');
        $p->todos()->create(['title' => 'A işi', 'status' => 'open', 'priority' => 'medium', 'portal_id' => $a->id, 'approved' => true]);
        $p->todos()->create(['title' => 'B işi', 'status' => 'open', 'priority' => 'medium', 'portal_id' => $b->id, 'approved' => true]);
        $p->todos()->create(['title' => 'Panel işi', 'status' => 'open', 'priority' => 'medium', 'approved' => true]);

        $titles = collect($this->getJson("/api/portal/{$p->client_key}/p/{$a->token}")->assertOk()->json('todos'))
            ->pluck('title')->all();

        $this->assertSame(['A işi'], $titles);
    }

    public function test_pasif_portal_acilmaz(): void
    {
        $p = $this->project($this->user());
        $portal = $this->portal($p);
        $portal->update(['is_active' => false]);

        $this->getJson("/api/portal/{$p->client_key}/p/{$portal->token}")->assertNotFound();
    }

    // ── 3) Platform botu ayarları ───────────────────────────────────────────

    public function test_telegram_bot_ayarlari_yalniz_yoneticiye(): void
    {
        config(['services.telegram.bot_token' => '123456:GIZLI-TOKEN-SONU']);

        $this->actingAs($this->user(), 'web')->getJson('/api/admin/telegram')->assertForbidden();
        $this->actingAs($this->user(), 'web')->getJson('/api/admin/telegram/test')->assertForbidden();

        $this->actingAs($this->user('admin'), 'web')->getJson('/api/admin/telegram')
            ->assertOk()
            ->assertJsonPath('is_configured', true);
    }

    public function test_yonetici_bot_testini_calistirabilir(): void
    {
        config(['services.telegram.bot_token' => '123456:TEST']);
        Http::fake([
            'api.telegram.org/*/getMe' => Http::response(['ok' => true, 'result' => ['username' => 'platform_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => 'https://ornek.test/hook']]),
        ]);

        $this->actingAs($this->user('admin'), 'web')->getJson('/api/admin/telegram/test')
            ->assertOk()
            ->assertJsonPath('bot.username', 'platform_bot');
    }

    // ── 4) Runner yapılandırması yalnız kendi projeleri ─────────────────────

    public function test_yonetici_runner_yapilandirmasi_yalniz_kendi_projeleri(): void
    {
        $admin = $this->user('admin');
        $musteri = $this->user();
        $kendi = $this->project($admin, ['name' => 'Yönetici projesi']);
        $yabanci = $this->project($musteri, ['name' => 'Müşteri projesi']);

        $cfg = $this->actingAs($admin, 'web')->getJson('/api/admin/orchestrator/config')->assertOk();
        $keys = collect($cfg->json('apis.0.projects'))->pluck('api_key')->all();

        $this->assertSame([$kendi->api_key], $keys);
        $this->assertStringNotContainsString($yabanci->api_key, $cfg->getContent());
    }

    public function test_yabanci_proje_yapilandirmasi_istenemez(): void
    {
        $admin = $this->user('admin');
        $yabanci = $this->project($this->user());

        $this->actingAs($admin, 'web')
            ->getJson("/api/admin/orchestrator/config?project_id={$yabanci->id}")
            ->assertNotFound();
    }

    public function test_kullanici_kendi_proje_yapilandirmasini_alir(): void
    {
        $owner = $this->user();
        $p = $this->project($owner);
        $this->project($this->user()); // başkasının projesi karışmamalı

        $this->actingAs($owner, 'web')
            ->getJson("/api/admin/orchestrator/config?project_id={$p->id}")
            ->assertOk()
            ->assertJsonPath('apis.0.projects.0.api_key', $p->api_key)
            ->assertJsonCount(1, 'apis.0.projects');
    }

    public function test_yapilandirma_proje_turunu_tasir_istem_projesi_prompt(): void
    {
        // docs/ISTEM-ISI.md 3.1: Config Manager "prompt" gelen projeyi yerelde araçsız kipe alır
        $owner = $this->user();
        $kod = $this->project($owner, ['name' => 'Kod projesi']);
        $istem = $this->project($owner, ['name' => 'İstem projesi']);
        $istem->forceFill(['kind' => Project::KIND_PROMPT])->save();

        $rows = collect($this->actingAs($owner, 'web')->getJson('/api/admin/orchestrator/config')->assertOk()
            ->json('apis.0.projects'))->keyBy('name');

        $this->assertSame('code', $rows['Kod projesi']['kind']);
        $this->assertSame('prompt', $rows['İstem projesi']['kind']);

        $this->actingAs($owner, 'web')
            ->getJson("/api/admin/orchestrator/config?project_id={$istem->id}")
            ->assertOk()
            ->assertJsonPath('apis.0.projects.0.kind', 'prompt');
    }

    // ── 5) Yöneticinin "tümü" listesi ───────────────────────────────────────

    public function test_tumu_listesinde_baskalarinin_anahtarlari_donmez(): void
    {
        $admin = $this->user('admin');
        $kendi = $this->project($admin, ['name' => 'Kendi']);
        $yabanci = $this->project($this->user(), ['name' => 'Yabancı']);

        $res = $this->actingAs($admin, 'web')->getJson('/api/admin/projects?scope=all')->assertOk();
        $rows = collect($res->json('projects'))->keyBy('name');

        $this->assertSame($kendi->api_key, $rows['Kendi']['api_key']);
        $this->assertArrayNotHasKey('api_key', $rows['Yabancı']);
        $this->assertArrayNotHasKey('client_key', $rows['Yabancı']);
        $this->assertStringNotContainsString($yabanci->api_key, $res->getContent());
        $this->assertStringNotContainsString($yabanci->client_key, $res->getContent());
    }
}
