<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Models\TodoAttempt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * İş alımı anahtarı — sözleşme (docs/IS-KIRASI.md § 3.7; 25.10.2026, Aydın kararı).
 *
 *   • `projects.orchestrator_enabled` = "sunucu bu projede runner'a iş verir mi?". Yeni proje açık doğar,
 *     geçiş göçü kapalı projeleri açar.
 *   • Kapalıyken runner'ın iş çektiği bütün yollar boş döner: claim (iş + karar), status=open,
 *     decision_ready, pending_approval. Eski ve yeni runner oturum açmaz.
 *   • Süren iş kesilmez: kira yenilenir, iş bırakılır, aynı request_id ile verilmiş iş geri alınır;
 *     statüsüz / in_progress listelemeleri aynen çalışır.
 */
class IsAlimiAnahtariTest extends TestCase
{
    use RefreshDatabase;

    private const RUNNER = 'runner-aaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        config(['kira.enabled' => true]);
        Carbon::setTestNow(Carbon::parse('2026-10-25 08:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Yardımcılar ──────────────────────────────────────────────────────────

    private function project(array $attrs = [], ?User $owner = null): Project
    {
        return Project::create(array_merge([
            'name' => 'İş alımı '.uniqid(),
            'created_by' => ($owner ?? User::factory()->subscribed()->create())->id,
        ], $attrs));
    }

    private function todo(Project $p, array $attrs = []): Todo
    {
        return $p->todos()->create(array_merge([
            'title' => 'İş', 'status' => 'open', 'priority' => 'medium', 'approved' => true,
        ], $attrs));
    }

    private function claim(Project $p, array $body = []): TestResponse
    {
        return $this->postJson('/api/dev/claim', $body, ['X-API-Key' => $p->api_key, 'X-Runner-Id' => self::RUNNER]);
    }

    private function list(Project $p, string $query): TestResponse
    {
        return $this->getJson('/api/dev/todos?'.$query, ['X-API-Key' => $p->api_key])->assertOk();
    }

    private function pause(Project $p): void
    {
        $p->update(['orchestrator_enabled' => false]);
    }

    // ── Varsayılan ve geçiş ──────────────────────────────────────────────────

    public function test_yeni_proje_is_alimi_acik_dogar(): void
    {
        $p = $this->project();
        $this->assertTrue($p->acceptsWork(), 'model varsayılanı');
        $this->assertTrue($p->fresh()->acceptsWork(), 'veritabanı varsayılanı');

        // Alan hiç verilmeden açılan satır da açık (ör. elle ya da başka yoldan eklenen)
        $id = DB::table('projects')->insertGetId(['name' => 'Ham', 'api_key' => 'dpk_ham', 'client_key' => 'cpk_ham']);
        $this->assertTrue(Project::find($id)->acceptsWork());
    }

    public function test_panelden_acilan_proje_is_alimi_acik(): void
    {
        $owner = User::factory()->subscribed()->create();

        $this->actingAs($owner, 'web')->postJson('/api/admin/projects', ['name' => 'Panelden'])
            ->assertCreated()
            ->assertJsonPath('project.orchestrator_enabled', true);
        $this->assertTrue(Project::where('name', 'Panelden')->sole()->acceptsWork());
    }

    public function test_gecis_gocu_kapali_projeleri_acar_ve_tarihe_dokunmaz(): void
    {
        $kapali = $this->project();
        $acik = $this->project();
        $eski = Carbon::parse('2026-10-01 10:00:00');
        DB::table('projects')->where('id', $kapali->id)->update(['orchestrator_enabled' => false, 'updated_at' => $eski]);

        (require database_path('migrations/2026_10_25_000001_is_alimi_anahtari_varsayilan_acik.php'))->up();

        $this->assertTrue($kapali->fresh()->acceptsWork());
        $this->assertTrue($acik->fresh()->acceptsWork());
        $this->assertTrue($kapali->fresh()->updated_at->equalTo($eski), 'geçiş kullanıcı düzenlemesi sayılmaz');
    }

    // ── Kapalıyken yeni iş yok ───────────────────────────────────────────────

    public function test_kapaliyken_claim_is_vermez(): void
    {
        $p = $this->project();
        $t = $this->todo($p);
        $this->pause($p);

        $this->claim($p)->assertOk()->assertJsonPath('claimed', false)->assertJsonPath('reason', 'paused');

        $this->assertSame('open', $t->fresh()->status, 'iş sırada kalır');
        $this->assertSame(0, TodoAttempt::count());
    }

    public function test_kapaliyken_cevaplanmis_karar_da_verilmez(): void
    {
        $p = $this->project();
        $t = $this->todo($p, ['status' => 'decision', 'decision_answer' => 'devam', 'decision_answered_at' => now()]);
        $this->pause($p);

        $this->claim($p)->assertJsonPath('claimed', false)->assertJsonPath('reason', 'paused');
        $this->list($p, 'decision_ready=1')->assertJsonPath('todos', [])->assertJsonPath('paused', true);
        $this->assertSame('decision', $t->fresh()->status);
    }

    public function test_kapaliyken_eski_runner_acik_is_gormez(): void
    {
        $p = $this->project();
        $this->todo($p);
        $this->pause($p);

        $this->list($p, 'status=open')
            ->assertJsonPath('todos', [])
            ->assertJsonPath('paused', true)
            ->assertJsonPath('locked', true);
    }

    public function test_kapaliyken_onay_kuyrugu_bos(): void
    {
        $p = $this->project();
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Müşteri']);
        $this->todo($p, ['approved' => false, 'portal_id' => $portal->id]);

        $this->assertCount(1, $this->list($p, 'pending_approval=1')->json('todos'), 'açıkken onay bekleyen görünür');

        $this->pause($p);
        $this->list($p, 'pending_approval=1')->assertJsonPath('todos', [])->assertJsonPath('paused', true);
    }

    public function test_kapali_proje_baska_projeyi_etkilemez(): void
    {
        $kapali = $this->project();
        $this->todo($kapali);
        $this->pause($kapali);
        $acik = $this->project();
        $t = $this->todo($acik);

        $this->claim($kapali)->assertJsonPath('reason', 'paused');
        $this->claim($acik)->assertJsonPath('claimed', true)->assertJsonPath('todo.id', $t->id);
    }

    // ── Süren iş kesilmez ────────────────────────────────────────────────────

    public function test_kapatinca_suren_is_kesilmez(): void
    {
        $p = $this->project();
        $t = $this->todo($p);
        $this->claim($p, ['request_id' => 'tur-0001-abcd'])->assertJsonPath('claimed', true);
        $this->pause($p);

        // Yanıtı kaybolan runner aynı request_id ile işini geri alır (yeni anahtar, aynı deneme)
        $again = $this->claim($p, ['request_id' => 'tur-0001-abcd'])
            ->assertJsonPath('claimed', true)->assertJsonPath('todo.id', $t->id);
        $this->assertSame(1, TodoAttempt::count(), 'yeni deneme açılmaz');
        $h = ['X-API-Key' => $again->json('attempt.key')];

        Carbon::setTestNow(now()->addMinute()); // runner kirayı dakikada bir yeniler
        $this->postJson('/api/dev/attempts/renew', [], $h)->assertOk();
        $this->postJson("/api/dev/todos/{$t->id}/comment", ['body' => 'sürüyor'], $h)->assertOk();
        $this->getJson('/api/dev/todos?status=open', $h)->assertJsonPath('todos.0.id', $t->id);
        $this->postJson("/api/dev/todos/{$t->id}/status", ['status' => 'done'], $h)->assertOk();
        $this->postJson('/api/dev/attempts/release', [], $h)->assertOk();

        $this->assertSame('done', $t->fresh()->status);
        // Bittikten sonra yeni iş yok
        $this->todo($p, ['title' => 'Sıradaki']);
        $this->claim($p)->assertJsonPath('reason', 'paused');
    }

    public function test_kapaliyken_normal_listelemeler_calisir(): void
    {
        $p = $this->project();
        $this->todo($p, ['title' => 'Açık']);
        $this->todo($p, ['title' => 'Süren', 'status' => 'in_progress']);
        $this->todo($p, ['title' => 'İncelemede', 'status' => 'review']);
        $this->pause($p);

        $this->assertCount(3, $this->list($p, 'priority=medium')->json('todos'), 'statüsüz listeleme ajan araçları içindir');
        $this->list($p, 'status=in_progress')->assertJsonPath('todos.0.title', 'Süren')->assertJsonMissingPath('paused');
        $this->list($p, 'status=review')->assertJsonPath('todos.0.title', 'İncelemede');
    }

    // ── Panel anahtarı ───────────────────────────────────────────────────────

    public function test_sahip_panelden_durdurur_ve_yeniden_acar(): void
    {
        $owner = User::factory()->subscribed()->create();
        $p = $this->project([], $owner);
        $t = $this->todo($p);

        $this->actingAs($owner, 'web')->postJson("/api/admin/projects/{$p->id}/orchestrator")
            ->assertOk()->assertJsonPath('orchestrator_enabled', false);
        $this->claim($p)->assertJsonPath('reason', 'paused');

        $this->actingAs($owner, 'web')->postJson("/api/admin/projects/{$p->id}/orchestrator")
            ->assertOk()->assertJsonPath('orchestrator_enabled', true);
        $this->claim($p)->assertJsonPath('claimed', true)->assertJsonPath('todo.id', $t->id);
    }

    public function test_proje_ayarindan_durdurma_dogrulanir(): void
    {
        $owner = User::factory()->subscribed()->create();
        $p = $this->project([], $owner);
        $this->todo($p);

        $this->actingAs($owner, 'web')->putJson("/api/admin/projects/{$p->id}", ['orchestrator_enabled' => 'evet'])
            ->assertStatus(422);
        $this->assertTrue($p->fresh()->acceptsWork(), 'geçersiz değer anahtarı değiştirmez');

        $this->putJson("/api/admin/projects/{$p->id}", ['orchestrator_enabled' => false])->assertOk()
            ->assertJsonPath('project.orchestrator_enabled', false);
        $this->claim($p)->assertJsonPath('reason', 'paused');

        // Alan gönderilmeyen güncelleme anahtara dokunmaz
        $this->putJson("/api/admin/projects/{$p->id}", ['max_parallel' => 2])->assertOk();
        $this->assertFalse($p->fresh()->acceptsWork());
    }

    public function test_baskasinin_projesi_durdurulamaz(): void
    {
        $p = $this->project();
        $yabanci = User::factory()->subscribed()->create();

        $this->actingAs($yabanci, 'web')->postJson("/api/admin/projects/{$p->id}/orchestrator")->assertNotFound();
        $this->assertTrue($p->fresh()->acceptsWork());
    }
}
