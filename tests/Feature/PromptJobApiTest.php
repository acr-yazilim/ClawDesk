<?php

namespace Tests\Feature;

use App\Models\AiKey;
use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\PromptJob;
use App\Models\PromptJobAttempt;
use App\Models\ScheduledTask;
use App\Models\Todo;
use App\Models\TelegramDraft;
use App\Models\User;
use App\Services\Portal\PortalRequests;
use App\Services\PromptJobs\PromptJobException;
use App\Services\PromptJobs\PromptJobService;
use App\Services\PromptJobs\PromptProjectTodoException;
use App\Services\ScheduledTasks\ScheduledTaskEngine;
use App\Services\UserNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * İstem işi — istemci uçları ve istem projesi kuralları (docs/ISTEM-ISI.md 3.1–3.3, 3.6; bölüm 5 kabul testleri).
 *
 *   • /api/istem/isler: Bearer dak_… + prompt_jobs; proje listesi boş olamaz; yalnız sahibin istem projesi.
 *   • Tekrarsızlık: aynı anahtar + aynı içerik → aynı iş; farklı içerik → 409 (eşzamanlı açmada tekillik kısıtı yolu).
 *   • Anahtar yalnız kendi işini görür, alındı bildirir, iptal eder; başkası 404.
 *   • İstem projesinde todo yoktur: dev API 403, panel ve portal 422, model olayı son kat; portal, zamanlı runner işi ve
 *     yapay zeka önerisi de açılmaz. Proje türü yalnız istem:proje-turu ile ve korumalarla değişir.
 */
class PromptJobApiTest extends TestCase
{
    use RefreshDatabase;

    private const RUNNER = 'runner-aaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        config([
            'istem_isleri.enabled' => true,
            'mcp_ai.enabled' => true,
            'zamanli.enabled' => true,
            'services.telegram.bot_token' => '123456:'.str_repeat('P', 35),
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-12 08:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Yardımcılar ──────────────────────────────────────────────────────────

    private function owner(): User
    {
        $u = User::factory()->subscribed()->create(['role' => 'user']);
        $u->notificationSettings()->create(['runner_watch_enabled' => true, 'runner_silent_minutes' => 15])->bindChat('555');

        return $u->fresh();
    }

    private function promptProject(User $owner, array $attrs = []): Project
    {
        $p = Project::create(array_merge(['name' => 'Okul İstem '.uniqid(), 'created_by' => $owner->id], $attrs));
        $p->forceFill(['kind' => Project::KIND_PROMPT])->save();

        return $p->fresh();
    }

    private function codeProject(User $owner): Project
    {
        return Project::create(['name' => 'Kod '.uniqid(), 'created_by' => $owner->id]);
    }

    private function token(User $u, array $projects, array $scopes = ['prompt_jobs']): string
    {
        return AiKey::issue($u, 'Okul', $scopes, $projects)[1];
    }

    private function body(Project $p, array $over = []): array
    {
        return array_merge([
            'project_id' => $p->id,
            'idempotency_key' => 'katki-okuma:paket-12:s1',
            'type' => 'okul.katki_okuma',
            'system' => 'Sen bir okuma yardımcısısın. Yalnız JSON döndür.',
            'message' => '{"paket":12,"katkilar":[{"id":7,"metin":"Bugün yaprak topladık."}]}',
            'model' => 'opus',
            'effort' => 'high',
            'output' => 'json',
        ], $over);
    }

    private function open(string $token, array $body): TestResponse
    {
        return $this->postJson('/api/istem/isler', $body, ['Authorization' => "Bearer {$token}"]);
    }

    private function api(string $method, string $token, string $path, array $body = []): TestResponse
    {
        return $this->json($method, '/api/istem/isler'.$path, $body, ['Authorization' => "Bearer {$token}"]);
    }

    /** İşi runner gibi alıp sonucunu teslim eder (araçsız tur yerine sabit sonuç). Dönüş: deneme anahtarı. */
    private function runToCompletion(Project $p, int $jobId, string $result = '{"puanlar":[3]}'): string
    {
        $key = $this->postJson('/api/dev/claim', [], [
            'X-API-Key' => $p->api_key, 'X-Runner-Id' => self::RUNNER, 'X-Runner-Capabilities' => 'prompt_v1',
        ])->assertJsonPath('job.id', $jobId)->json('attempt.key');
        $this->postJson("/api/dev/prompt-jobs/{$jobId}/result", ['result' => $result], ['X-API-Key' => $key])->assertOk();

        return $key;
    }

    private function mcpTool(string $token, string $tool, array $args): array
    {
        $r = $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]],
            ['Accept' => 'application/json, text/event-stream', 'Authorization' => "Bearer {$token}"])->assertOk()->json('result');

        return [(bool) ($r['isError'] ?? false), $r['structuredContent'] ?? ($r['content'][0]['text'] ?? null)];
    }

    // ── Bayrak ───────────────────────────────────────────────────────────────

    public function test_flag_off_istem_api_is_404_with_or_without_key(): void
    {
        $u = $this->owner();
        $p = $this->promptProject($u);
        $t = $this->token($u, [$p->id]);
        config(['istem_isleri.enabled' => false]);

        $this->open($t, $this->body($p))->assertNotFound();
        $this->postJson('/api/istem/isler', $this->body($p))->assertNotFound();
        $this->api('GET', $t, '?durum=completed')->assertNotFound();
        $this->api('POST', $t, '/1/ack', ['outcome' => 'uygulandi'])->assertNotFound();
        $this->assertSame(0, PromptJob::count());
    }

    // ── Açma ─────────────────────────────────────────────────────────────────

    public function test_open_is_idempotent_and_same_key_with_other_content_is_409(): void
    {
        $u = $this->owner();
        $p = $this->promptProject($u);
        $t = $this->token($u, [$p->id]);

        $first = $this->open($t, $this->body($p))->assertCreated()
            ->assertJsonPath('created', true)
            ->assertJsonPath('job.status', 'queued')
            ->assertJsonPath('job.type', 'okul.katki_okuma')
            ->assertJsonPath('job.expires_at', now()->addHours(72)->toIso8601String());
        $this->assertStringNotContainsString('yaprak', $first->getContent(), 'açma yanıtı içeriği geri yollamaz');
        $this->assertStringNotContainsString('content_hash', $first->getContent());

        // Aynı içerik (tür ve süre farklı olsa da) → aynı iş, yeni iş açılmaz
        $this->open($t, $this->body($p, ['type' => 'okul.baska', 'expires_at' => now()->addDay()->toIso8601String()]))->assertOk()
            ->assertJsonPath('created', false)->assertJsonPath('job.id', $first->json('job.id'))->assertJsonPath('job.type', 'okul.katki_okuma');
        $this->assertSame(1, PromptJob::count());

        foreach (['system' => 'başka istem', 'message' => 'başka paket', 'model' => 'sonnet', 'effort' => 'low', 'output' => 'text'] as $alan => $deger) {
            $this->open($t, $this->body($p, [$alan => $deger]))->assertStatus(409)->assertJsonPath('error', 'idempotency_conflict');
        }
        // Aynı kullanıcının başka anahtarı aynı idempotency_key'i kullanamaz (iş ilk anahtarındır)
        $this->open($this->token($u, [$p->id]), $this->body($p))->assertStatus(409)->assertJsonPath('error', 'idempotency_conflict');
        $this->open($t, $this->body($p, ['idempotency_key' => 'katki-okuma:paket-12:s2', 'message' => 'yeni sürüm']))->assertCreated();
        $this->assertSame(2, PromptJob::count());
    }

    public function test_parallel_open_hits_unique_constraint_and_returns_winner_or_conflict(): void
    {
        $u = $this->owner();
        $p = $this->promptProject($u);
        [$key] = AiKey::issue($u, 'Okul', ['prompt_jobs'], [$p->id]);
        [$winner, $created] = app(PromptJobService::class)->open($key, $p, $this->body($p, ['idempotency_key' => 'yaris:0']));
        $this->assertTrue($created);

        // Eşzamanlı ikinci açma: kazananın satırını henüz göremeyen taraf (ilk arama boş döner, ekleme kısıta çarpar)
        $racing = fn () => new class(app(UserNotifier::class)) extends PromptJobService
        {
            private int $calls = 0;

            protected function findExisting(int $projectId, string $idempotencyKey): ?PromptJob
            {
                return ++$this->calls === 1 ? null : parent::findExisting($projectId, $idempotencyKey);
            }
        };

        [$job, $created] = $racing()->open($key, $p, $this->body($p, ['idempotency_key' => 'yaris:0']));
        $this->assertFalse($created);
        $this->assertSame($winner->id, $job->id, 'kazanan satır okunur, ikinci iş açılmaz');

        try {
            $racing()->open($key, $p, $this->body($p, ['idempotency_key' => 'yaris:0', 'message' => 'farklı']));
            $this->fail('farklı içerik 409 vermeliydi');
        } catch (PromptJobException $e) {
            $this->assertSame([409, 'idempotency_conflict'], [$e->status, $e->errorCode]);
        }
        $this->assertSame(1, PromptJob::count());
    }

    public function test_open_rejects_bad_values_size_and_full_queue(): void
    {
        $u = $this->owner();
        $p = $this->promptProject($u);
        $t = $this->token($u, [$p->id]);

        $kotu = [
            ['model' => 'gpt-6'], ['effort' => 'ultra'], ['output' => 'xml'], ['type' => 'Okul Okuma'], ['type' => str_repeat('a', 65)],
            ['idempotency_key' => 'bosluk var'], ['idempotency_key' => str_repeat('k', 192)], ['system' => ''], ['message' => null],
            ['expires_at' => now()->subMinute()->toIso8601String()], ['expires_at' => now()->addDays(7)->addMinute()->toIso8601String()],
            ['expires_at' => 'yarın'],
        ];
        foreach ($kotu as $i => $over) {
            $this->open($t, $this->body($p, $over + ['idempotency_key' => "kotu:{$i}"]))->assertStatus(422);
        }
        config(['istem_isleri.max_body_bytes' => 1000]);
        $this->open($t, $this->body($p, ['idempotency_key' => 'buyuk', 'system' => str_repeat('s', 500), 'message' => str_repeat('m', 501)]))
            ->assertStatus(422)->assertJsonValidationErrors('message');
        $this->open($t, $this->body($p, ['idempotency_key' => 'sinirda', 'system' => str_repeat('s', 500), 'message' => str_repeat('m', 500)]))
            ->assertCreated();
        $this->open($t, $this->body($p, ['idempotency_key' => 'yedi-gun', 'expires_at' => now()->addDays(7)->toIso8601String()]))->assertCreated();
        $this->assertSame(2, PromptJob::count());

        config(['istem_isleri.max_queued_per_project' => 3]);
        $this->open($t, $this->body($p, ['idempotency_key' => 'ucuncu']))->assertCreated();
        $this->open($t, $this->body($p, ['idempotency_key' => 'dorduncu']))->assertStatus(429)->assertJsonPath('error', 'queue_full');
        // Var olan işin tekrarı sınıra takılmaz; biten iş yer açar
        $this->open($t, $this->body($p, ['idempotency_key' => 'ucuncu']))->assertOk();
        PromptJob::query()->where('idempotency_key', 'ucuncu')->update(['status' => PromptJob::FAILED]);
        $this->open($t, $this->body($p, ['idempotency_key' => 'dorduncu']))->assertCreated();
    }

    // ── Anahtar ──────────────────────────────────────────────────────────────

    public function test_key_needs_scope_project_list_and_own_prompt_project(): void
    {
        $u = $this->owner();
        $p = $this->promptProject($u);
        $code = $this->codeProject($u);
        $other = $this->promptProject($this->owner());

        $this->open($this->token($u, [$p->id], ['read', 'proposals.create']), $this->body($p))->assertForbidden()->assertJsonPath('error', 'forbidden');
        // Boş proje listesi burada "bütün projeler" sayılmaz
        $empty = AiKey::issue($u, 'Boş', ['prompt_jobs'])[1];
        $this->open($empty, $this->body($p))->assertForbidden()->assertJsonPath('error', 'project_list_required');
        $this->api('GET', $empty, '')->assertForbidden();

        $t = $this->token($u, [$p->id]);
        $this->open($t, $this->body($code))->assertForbidden()->assertJsonPath('error', 'project_not_allowed');
        $this->open($t, $this->body($p, ['project_id' => null]))->assertStatus(422);
        // Listede olsa da başkasının projesi bulunamaz; kod projesi istem işi almaz
        $this->open(AiKey::issue($u, 'Elle', ['prompt_jobs'], [$other->id])[1], $this->body($other))->assertNotFound();
        $this->open(AiKey::issue($u, 'Elle', ['prompt_jobs'], [$code->id])[1], $this->body($code))
            ->assertStatus(422)->assertJsonPath('error', 'prompt_project_required');
        $this->assertSame(0, PromptJob::count());

        $this->postJson('/api/istem/isler', $this->body($p), ['Authorization' => 'Bearer dak_yanlis_anahtar_000000000000'])->assertUnauthorized();
    }

    public function test_panel_gives_prompt_jobs_scope_only_with_own_prompt_projects(): void
    {
        $u = $this->owner();
        $p = $this->promptProject($u);
        $code = $this->codeProject($u);
        $this->actingAs($u, 'web');

        $this->postJson('/api/admin/ai/keys', ['name' => 'Okul', 'scopes' => ['prompt_jobs']])
            ->assertStatus(422)->assertJsonValidationErrors('project_ids');
        $this->postJson('/api/admin/ai/keys', ['name' => 'Okul', 'scopes' => ['prompt_jobs'], 'project_ids' => [$p->id, $code->id]])
            ->assertStatus(422)->assertJsonValidationErrors('project_ids');
        $res = $this->postJson('/api/admin/ai/keys', ['name' => 'Okul', 'scopes' => ['prompt_jobs'], 'project_ids' => [$p->id]])->assertCreated();
        $this->assertSame([$p->id], $res->json('key.project_ids'));
        // Diğer yetkiler eskisi gibi: kod projesiyle anahtar verilir
        $this->postJson('/api/admin/ai/keys', ['name' => 'Okuma', 'scopes' => ['read'], 'project_ids' => [$code->id]])->assertCreated();
        $this->assertContains('prompt_jobs', array_column($this->getJson('/api/admin/ai/scopes')->json('scopes'), 'scope'));

        // Panelden gelen anahtar çalışır
        $this->open($res->json('token'), $this->body($p))->assertCreated();
    }

    public function test_other_key_cannot_read_ack_or_cancel_a_job(): void
    {
        $u = $this->owner();
        $p = $this->promptProject($u);
        $mine = $this->token($u, [$p->id]);
        $other = $this->token($u, [$p->id]);
        $id = $this->open($mine, $this->body($p))->json('job.id');

        $this->api('GET', $other, "/{$id}")->assertNotFound();
        $this->api('POST', $other, "/{$id}/ack", ['outcome' => 'uygulandi'])->assertNotFound();
        $this->api('POST', $other, "/{$id}/iptal")->assertNotFound();
        $this->assertSame([], $this->api('GET', $other, '')->assertOk()->json('jobs'));
        $this->assertSame(PromptJob::QUEUED, PromptJob::find($id)->status);
    }

    // ── Okuma, alındı, iptal ─────────────────────────────────────────────────

    public function test_end_to_end_list_gives_result_only_for_completed_and_ack_closes_it(): void
    {
        $u = $this->owner();
        $p = $this->promptProject($u);
        $t = $this->token($u, [$p->id]);
        $a = $this->open($t, $this->body($p, ['idempotency_key' => 'is:a']))->json('job.id');
        $b = $this->open($t, $this->body($p, ['idempotency_key' => 'is:b']))->json('job.id');
        $this->runToCompletion($p, $a, '{"puanlar":[3,2]}');

        $list = $this->api('GET', $t, '')->assertOk();
        $this->assertSame([$a, $b], array_column($list->json('jobs'), 'id'));
        $this->assertSame('{"puanlar":[3,2]}', $list->json('jobs.0.result'));
        $this->assertArrayHasKey('result_meta', $list->json('jobs.0'));
        $this->assertArrayNotHasKey('result', $list->json('jobs.1'), 'yalnız completed işte sonuç döner');
        $this->assertStringNotContainsString('yaprak', $list->getContent(), 'istem içeriği listede yok');
        $this->assertFalse($list->json('more'));
        $this->api('GET', $t, '?durum=completed')->assertJsonPath('jobs.0.id', $a)->assertJsonCount(1, 'jobs');
        $this->api('GET', $t, '?durum=queued&limit=1')->assertJsonPath('jobs.0.id', $b)->assertJsonPath('more', false);
        $this->api('GET', $t, '?limit=1')->assertJsonCount(1, 'jobs')->assertJsonPath('more', true);
        $this->api('GET', $t, '?durum=bilinmeyen')->assertStatus(422);
        $this->api('GET', $t, '?limit=101')->assertStatus(422);

        $show = $this->api('GET', $t, "/{$a}")->assertOk()
            ->assertJsonPath('job.status', 'completed')
            ->assertJsonPath('job.claims_count', 1)
            ->assertJsonPath('job.attempts.total', 1)
            ->assertJsonPath('job.attempts.completed', 1);
        $this->assertArrayNotHasKey('result', $show->json('job'), 'tek iş görünümünde içerik yok');

        // Alındı: completed → acknowledged; aynı sonuç tekrarı 200, farklısı 409; sırada bekleyen iş 409
        $this->api('POST', $t, "/{$a}/ack", ['outcome' => 'uygulandi', 'note' => 'paket 12 işlendi'])->assertOk()
            ->assertJsonPath('job.status', 'acknowledged')->assertJsonPath('job.ack_outcome', 'uygulandi');
        $this->api('POST', $t, "/{$a}/ack", ['outcome' => 'uygulandi'])->assertOk()->assertJsonPath('job.ack_note', 'paket 12 işlendi');
        $this->api('POST', $t, "/{$a}/ack", ['outcome' => 'reddedildi'])->assertStatus(409)->assertJsonPath('error', 'ack_conflict');
        $this->api('POST', $t, "/{$b}/ack", ['outcome' => 'uygulandi'])->assertStatus(409)->assertJsonPath('error', 'not_completed');
        $this->api('POST', $t, "/{$b}/ack", ['outcome' => 'tamam'])->assertStatus(422);
        $this->api('GET', $t, '?durum=completed')->assertJsonCount(0, 'jobs');
    }

    public function test_list_keeps_response_within_byte_budget(): void
    {
        $u = $this->owner();
        $p = $this->promptProject($u, ['max_parallel' => 3]);
        $t = $this->token($u, [$p->id]);
        $ids = [];
        foreach (['x', 'y', 'z'] as $s) {
            $ids[] = $id = $this->open($t, $this->body($p, ['idempotency_key' => "butce:{$s}"]))->json('job.id');
            $this->runToCompletion($p, $id, '{"v":"'.str_repeat($s, 20).'"}');
        }
        config(['istem_isleri.list_budget_bytes' => 40]);

        $list = $this->api('GET', $t, '?durum=completed')->assertOk();
        $this->assertSame([$ids[0]], array_column($list->json('jobs'), 'id'), 'bütçe dolunca kalan sonuçlar sonraki çekişe kalır');
        $this->assertTrue($list->json('more'));
    }

    public function test_cancel_queued_and_running_job_running_attempt_loses_lease(): void
    {
        $u = $this->owner();
        $p = $this->promptProject($u, ['max_parallel' => 2]);
        $t = $this->token($u, [$p->id]);
        $running = $this->open($t, $this->body($p, ['idempotency_key' => 'iptal:1']))->json('job.id');
        $queued = $this->open($t, $this->body($p, ['idempotency_key' => 'iptal:2']))->json('job.id');
        $key = $this->postJson('/api/dev/claim', [], ['X-API-Key' => $p->api_key, 'X-Runner-Id' => self::RUNNER, 'X-Runner-Capabilities' => 'prompt_v1'])
            ->assertJsonPath('job.id', $running)->json('attempt.key');

        $this->api('POST', $t, "/{$queued}/iptal")->assertOk()->assertJsonPath('job.status', 'cancelled')->assertJsonPath('job.purged', true);
        $this->api('POST', $t, "/{$running}/iptal")->assertOk()->assertJsonPath('job.status', 'cancelled');
        $this->api('POST', $t, "/{$running}/iptal")->assertOk();
        // İptal edilen işin içeriği hemen silinir (aç/iptal döngüsüyle depo şişmez); sayaçlar kalır
        foreach ([$queued, $running] as $id) {
            $raw = DB::table('prompt_jobs')->where('id', $id)->first(['system', 'message', 'result', 'purged_at', 'claims_count']);
            $this->assertNull($raw->system);
            $this->assertNull($raw->message);
            $this->assertNotNull($raw->purged_at);
        }
        $this->assertSame(1, (int) DB::table('prompt_jobs')->where('id', $running)->value('claims_count'));

        $this->postJson('/api/dev/attempts/renew', [], ['X-API-Key' => $key])->assertStatus(409)->assertJsonPath('error', 'lease_lost');
        $attempt = PromptJobAttempt::sole();
        $this->assertSame(['released', 'job_cancelled'], [$attempt->status, $attempt->end_reason]);
        $this->postJson("/api/dev/prompt-jobs/{$running}/result", ['result' => '{"a":1}'], ['X-API-Key' => $key])->assertStatus(409);
        $this->assertNull(PromptJob::find($running)->result);
        $this->assertSame(PromptJob::CANCELLED, PromptJob::find($running)->status);
        $this->postJson('/api/dev/claim', [], ['X-API-Key' => $p->api_key, 'X-Runner-Id' => self::RUNNER, 'X-Runner-Capabilities' => 'prompt_v1'])
            ->assertJsonPath('reason', 'empty');

        // Bitmiş iş iptal edilmez
        $done = $this->open($t, $this->body($p, ['idempotency_key' => 'iptal:3']))->json('job.id');
        $this->runToCompletion($p, $done);
        $this->api('POST', $t, "/{$done}/iptal")->assertStatus(409)->assertJsonPath('error', 'not_cancellable');
    }

    // ── İstem projesinde todo yok ────────────────────────────────────────────

    public function test_prompt_project_has_no_todo_or_portal_on_any_path(): void
    {
        $u = $this->owner();
        $p = $this->codeProject($u);
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Eski portal', 'is_active' => true]);
        $p->forceFill(['kind' => Project::KIND_PROMPT])->save(); // komutu atlayan eski veri: portal kalmış
        $h = ['X-API-Key' => $p->api_key];

        // Dev API: todo uçları 403, proje bilgisi ve nabız açık
        $istekler = [
            ['GET', '/api/dev/todos'], ['GET', '/api/dev/todos?status=open'], ['GET', '/api/dev/todos?decision_ready=1'],
            ['GET', '/api/dev/todos/1'], ['POST', '/api/dev/todos'], ['POST', '/api/dev/todos/1/update'],
            ['POST', '/api/dev/todos/1/status'], ['POST', '/api/dev/todos/1/comment'], ['POST', '/api/dev/todos/1/approve'],
            ['POST', '/api/dev/todos/1/decision'], ['POST', '/api/dev/todos/1/estimate'], ['POST', '/api/dev/schedules'],
            ['GET', '/api/dev/portals'], ['POST', '/api/dev/portals'], ['DELETE', '/api/dev/portals/'.$portal->id],
        ];
        foreach ($istekler as [$m, $yol]) {
            $this->json($m, $yol, ['title' => 'x', 'body' => 'y', 'status' => 'open'], $h)->assertForbidden()->assertJsonPath('error', 'prompt_project');
        }
        $this->getJson('/api/dev/project', $h)->assertOk();
        $this->postJson('/api/dev/heartbeat', [], $h)->assertOk();
        $this->assertTrue($portal->fresh()->is_active, 'portal silinmedi');

        // Panel ve portal: açık 422 (500 değil)
        $this->actingAs($u, 'web')->postJson("/api/admin/projects/{$p->id}/todos", ['title' => 'Panelden'])
            ->assertStatus(422)->assertJsonPath('error', 'prompt_project');
        $this->postJson("/api/admin/projects/{$p->id}/portals", ['name' => 'Yeni'])->assertStatus(422)->assertJsonPath('error', 'prompt_project');
        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos", ['description' => 'Müşteri talebi'])
            ->assertStatus(422)->assertJsonPath('error', 'prompt_project');

        // MCP portal açma reddedilir
        [$hata, $metin] = $this->mcpTool(AiKey::issue($u, 'Merkez', ['portals.write', 'read'], [$p->id])[1], 'create_portal',
            ['project_id' => $p->id, 'name' => 'Gömülü', 'allowed_origins' => ['https://example.com']]);
        $this->assertTrue($hata);
        $this->assertStringContainsString('İstem projesinde', $metin);
        $this->assertSame(1, ClientPortal::where('project_id', $p->id)->count());

        // Son kat: todo açan her yol modelde reddedilir
        try {
            $p->todos()->create(['title' => 'Doğrudan', 'status' => 'open', 'priority' => 'medium']);
            $this->fail('istem projesinde todo açılmamalıydı');
        } catch (PromptProjectTodoException $e) {
            $this->assertSame('İstem projesinde iş (todo) açılmaz.', $e->getMessage());
        }
        $this->assertSame(0, Todo::where('project_id', $p->id)->count());

        // Kod projesinde aynı yollar eskisi gibi
        $code = $this->codeProject($u);
        $this->postJson("/api/admin/projects/{$code->id}/todos", ['title' => 'Panelden'])->assertCreated();
        $this->postJson('/api/dev/todos', ['title' => 'Ajan'], ['X-API-Key' => $code->api_key])->assertCreated();
    }

    public function test_scheduled_runner_job_and_ai_proposals_are_refused_in_prompt_project(): void
    {
        $u = $this->owner();
        $p = $this->promptProject($u);
        $code = $this->codeProject($u);
        $this->actingAs($u, 'web');

        // Panel: runner işi reddedilir, hatırlatma serbest
        $gorev = ['project_id' => $p->id, 'title' => 'Gece', 'schedule' => 'recurring', 'cron' => '0 3 * * *', 'timezone' => 'Europe/Istanbul'];
        $this->postJson('/api/admin/schedules', $gorev + ['kind' => 'job'])->assertStatus(422)->assertJsonValidationErrors('project_id');
        $this->postJson('/api/admin/schedules', $gorev + ['kind' => 'reminder'])->assertCreated();

        // Eski veri: istem projesinde kalmış runner işi görevi tetikte durur, tetik döngüsü takılmaz
        $eski = ScheduledTask::create(['user_id' => $u->id, 'project_id' => $p->id, 'kind' => ScheduledTask::KIND_JOB, 'title' => 'Eski',
            'cron' => '0 9 * * *', 'timezone' => 'Europe/Istanbul', 'next_run_at' => now()->subMinutes(5)]);
        $kod = ScheduledTask::create(['user_id' => $u->id, 'project_id' => $code->id, 'kind' => ScheduledTask::KIND_JOB, 'title' => 'Kod işi',
            'cron' => '0 9 * * *', 'timezone' => 'Europe/Istanbul', 'next_run_at' => now()->subMinute()]);
        app(ScheduledTaskEngine::class)->fireDue(now());
        $this->assertFalse($eski->fresh()->active);
        $this->assertNull($eski->fresh()->next_run_at);
        $this->assertSame(0, Todo::where('project_id', $p->id)->count());
        $this->assertSame(1, Todo::where('project_id', $code->id)->count(), 'sıradaki görev yine çalıştı');
        $this->assertTrue($kod->fresh()->active);

        // Yapay zeka önerisi: istem projesine iş önerilmez
        $t = AiKey::issue($u, 'Öneri', ['proposals.create', 'read'], [$p->id])[1];
        [$hata, $metin] = $this->mcpTool($t, 'propose_todo', ['project_id' => $p->id, 'title' => 'Bir iş']);
        $this->assertTrue($hata);
        $this->assertStringContainsString('İstem projesine', $metin);
        [$hata] = $this->mcpTool($t, 'propose_schedule', ['project_id' => $p->id, 'kind' => 'job', 'title' => 'Gece', 'schedule' => 'recurring', 'cron' => '0 3 * * *']);
        $this->assertTrue($hata);
        $this->assertSame(0, \App\Models\AiProposal::count());

        // Proje sonradan istem projesi olduysa bekleyen öneri onayda uygulanmaz
        $tc = AiKey::issue($u, 'Öneri', ['proposals.create'], [$code->id])[1];
        [$hata, $out] = $this->mcpTool($tc, 'propose_todo', ['project_id' => $code->id, 'title' => 'Önce önerildi']);
        $this->assertFalse($hata);
        $code->forceFill(['kind' => Project::KIND_PROMPT])->save();
        [$ok, $text] = app(\App\Services\Ai\AiProposalService::class)->decide(\App\Models\AiProposal::findOrFail($out['proposal_id']), 'approve', 'panel');
        $this->assertFalse($ok);
        $this->assertStringContainsString('istem projesinde', $text);
        $this->assertSame(0, Todo::where('project_id', $code->id)->where('title', 'Önce önerildi')->count());
    }

    // ── Proje türü komutu ────────────────────────────────────────────────────

    public function test_project_kind_command_guards_both_directions(): void
    {
        $u = $this->owner();
        $p = $this->codeProject($u);
        $todo = $p->todos()->create(['title' => 'Açık iş', 'status' => 'open', 'priority' => 'medium', 'approved' => true]);
        config(['istem_isleri.enabled' => false]); // bayrak kapalıyken de çalışır

        $this->artisan('istem:proje-turu', ['proje' => $p->id, 'tur' => 'prompt'])->expectsOutputToContain('iş (todo) var')->assertFailed();
        // Bitmiş ya da kapanmış todo da engeldir: panelden yeniden açılabilirdi
        $todo->update(['status' => 'done']);
        $this->artisan('istem:proje-turu', ['proje' => $p->id, 'tur' => 'prompt'])->expectsOutputToContain('iş (todo) var')->assertFailed();
        $todo->update(['status' => 'closed']);
        $this->artisan('istem:proje-turu', ['proje' => $p->id, 'tur' => 'prompt'])->assertFailed();
        $todo->delete();
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Site', 'is_active' => true]);
        $this->artisan('istem:proje-turu', ['proje' => $p->id, 'tur' => 'prompt'])->expectsOutputToContain('portal')->assertFailed();
        $portal->update(['is_active' => false]);
        $gorev = ScheduledTask::create(['user_id' => $u->id, 'project_id' => $p->id, 'kind' => ScheduledTask::KIND_JOB, 'title' => 'Gece',
            'cron' => '0 3 * * *', 'timezone' => 'Europe/Istanbul', 'next_run_at' => now()->addHour()]);
        $this->artisan('istem:proje-turu', ['proje' => $p->id, 'tur' => 'prompt'])->expectsOutputToContain('zamanlı')->assertFailed();
        $gorev->update(['active' => false]);
        $this->assertSame(Project::KIND_CODE, $p->fresh()->kind);

        $this->artisan('istem:proje-turu', ['proje' => $p->id, 'tur' => 'prompt'])->assertSuccessful();
        $this->assertTrue($p->fresh()->isPromptProject());
        $this->artisan('istem:proje-turu', ['proje' => $p->id, 'tur' => 'prompt'])->expectsOutputToContain('zaten')->assertSuccessful();

        // Bitmemiş ya da alındı bildirilmemiş istem işi varken koda dönülmez
        config(['istem_isleri.enabled' => true]);
        $t = $this->token($u, [$p->id]);
        $id = $this->open($t, $this->body($p))->json('job.id');
        $this->artisan('istem:proje-turu', ['proje' => $p->id, 'tur' => 'code'])->expectsOutputToContain('istem işi')->assertFailed();
        $this->runToCompletion($p, $id);
        $this->artisan('istem:proje-turu', ['proje' => $p->id, 'tur' => 'code'])->assertFailed();
        $this->api('POST', $t, "/{$id}/ack", ['outcome' => 'reddedildi', 'note' => 'şema uymadı'])->assertOk();
        $this->artisan('istem:proje-turu', ['proje' => $p->id, 'tur' => 'code'])->assertSuccessful();
        $this->assertSame(Project::KIND_CODE, $p->fresh()->kind);

        $this->artisan('istem:proje-turu', ['proje' => $p->id, 'tur' => 'karma'])->assertFailed();
        $this->artisan('istem:proje-turu', ['proje' => 999999, 'tur' => 'prompt'])->expectsOutputToContain('bulunamadı')->assertFailed();
    }

    public function test_new_projects_are_code_projects(): void
    {
        $u = $this->owner();
        $this->actingAs($u, 'web')->postJson('/api/admin/projects', ['name' => 'Yeni proje'])->assertCreated();
        $p = Project::where('name', 'Yeni proje')->firstOrFail();

        $this->assertSame(Project::KIND_CODE, $p->kind);
        $this->assertFalse($p->isPromptProject());
        // Tür toplu atamayla yazılamaz (panel proje güncellemesi dahil)
        $this->putJson("/api/admin/projects/{$p->id}", ['kind' => 'prompt', 'name' => 'Yeni proje'])->assertOk();
        $this->assertSame(Project::KIND_CODE, $p->fresh()->kind);
    }

    // ── Astra bulguları (12.12.2026) ─────────────────────────────────────────

    public function test_open_rechecks_project_kind_under_lock(): void
    {
        $u = $this->owner();
        $p = $this->promptProject($u);
        [$key] = AiKey::issue($u, 'Okul', ['prompt_jobs'], [$p->id]);
        $stale = $p->fresh(); // denetleyicinin okuduğu proje: istem projesi
        DB::table('projects')->where('id', $p->id)->update(['kind' => Project::KIND_CODE]); // arada istem:proje-turu code

        try {
            app(PromptJobService::class)->open($key, $stale, $this->body($p));
            $this->fail('kod projesinde iş açılmamalıydı');
        } catch (PromptJobException $e) {
            $this->assertSame([422, 'prompt_project_required'], [$e->status, $e->errorCode]);
        }
        $this->assertSame(0, PromptJob::count());
    }

    public function test_daily_open_limit_is_429_and_reopen_of_existing_job_is_not_counted(): void
    {
        $u = $this->owner();
        $p = $this->promptProject($u);
        $t = $this->token($u, [$p->id]);
        config(['istem_isleri.max_opens_per_day' => 3]);

        $id = $this->open($t, $this->body($p, ['idempotency_key' => 'gun:1']))->assertCreated()->json('job.id');
        $this->api('POST', $t, "/{$id}/iptal")->assertOk(); // iptal sayımdan düşmez: aç/iptal döngüsü engellenir
        $this->open($t, $this->body($p, ['idempotency_key' => 'gun:2']))->assertCreated();
        $this->open($t, $this->body($p, ['idempotency_key' => 'gun:3']))->assertCreated();
        $this->open($t, $this->body($p, ['idempotency_key' => 'gun:4']))->assertStatus(429)->assertJsonPath('error', 'daily_limit');
        $this->open($t, $this->body($p, ['idempotency_key' => 'gun:2']))->assertOk(); // var olan işin tekrarı
        $this->assertSame(3, PromptJob::count());

        Carbon::setTestNow(now()->addDay()->addMinute());
        $this->open($t, $this->body($p, ['idempotency_key' => 'gun:4']))->assertCreated();
    }

    public function test_ack_on_purged_job_records_outcome_but_not_note(): void
    {
        $u = $this->owner();
        $p = $this->promptProject($u);
        $t = $this->token($u, [$p->id]);
        $id = $this->open($t, $this->body($p))->json('job.id');
        $this->runToCompletion($p, $id);
        DB::table('prompt_jobs')->where('id', $id)->update(['created_at' => now()->subDays(15)]);
        app(PromptJobService::class)->purge();

        $this->api('POST', $t, "/{$id}/ack", ['outcome' => 'uygulandi', 'note' => 'öğretmen adı: Ayşe'])->assertOk()
            ->assertJsonPath('job.status', 'acknowledged')->assertJsonPath('job.ack_outcome', 'uygulandi')
            ->assertJsonPath('job.ack_note', null)->assertJsonPath('job.purged', true);
        $this->assertNull(DB::table('prompt_jobs')->where('id', $id)->value('ack_note'), 'silinmiş işe not geri yazılmaz');
    }

    public function test_panel_cannot_reopen_or_change_a_stray_todo_in_prompt_project(): void
    {
        $u = $this->owner();
        $p = $this->codeProject($u);
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Eski portal', 'is_active' => true]);
        $todo = $p->todos()->create(['title' => 'Eski iş', 'status' => 'decision', 'priority' => 'medium', 'approved' => false,
            'portal_id' => $portal->id, 'decision_question' => 'Devam?']);
        $todo->forceFill(['decision_version' => 1])->save();
        $p->forceFill(['kind' => Project::KIND_PROMPT])->save(); // komutu atlayan eski veri: todo kalmış
        $this->actingAs($u, 'web');

        $this->postJson("/api/admin/todos/{$todo->id}/status", ['status' => 'open'])->assertStatus(422)->assertJsonPath('error', 'prompt_project');
        $this->postJson("/api/admin/todos/{$todo->id}/approve")->assertStatus(422)->assertJsonPath('error', 'prompt_project');
        $this->postJson("/api/admin/todos/{$todo->id}/update", ['admin_note' => 'devam et'])->assertStatus(422)->assertJsonPath('error', 'prompt_project');
        $this->postJson("/api/admin/todos/{$todo->id}/decision", ['answer' => 'Evet', 'decision_version' => 1])->assertStatus(422)->assertJsonPath('error', 'prompt_project');
        $this->postJson("/api/admin/todos/{$todo->id}/estimate", ['minutes' => 60, 'summary' => 'x'])->assertStatus(422)->assertJsonPath('error', 'prompt_project');
        $this->postJson("/api/portal/{$p->client_key}/p/{$portal->token}/todos/{$todo->id}/decision", ['answer' => 'Evet', 'decision_version' => 1])
            ->assertStatus(422)->assertJsonPath('error', 'prompt_project');

        $todo->refresh();
        $this->assertSame(['decision', false, null, null], [$todo->status, (bool) $todo->approved, $todo->admin_note, $todo->decision_answer]);
        // Temizlik serbest: kalmış todo silinebilir
        $this->deleteJson("/api/admin/todos/{$todo->id}")->assertOk();
        $this->assertSame(0, Todo::where('project_id', $p->id)->count());
    }

    public function test_telegram_new_request_in_prompt_project_is_refused_without_error(): void
    {
        config(['services.telegram.webhook_secret' => 'gizli']);
        $u = $this->owner();
        $p = $this->codeProject($u);
        $portal = ClientPortal::create(['project_id' => $p->id, 'name' => 'Telegram portalı', 'is_active' => true]);
        $portal->bindChat('777');
        $tg = fn (array $update) => $this->postJson('/api/telegram/webhook', ['update_id' => random_int(1000, PHP_INT_MAX)] + $update,
            ['X-Telegram-Bot-Api-Secret-Token' => 'gizli']);

        $tg(['message' => ['chat' => ['id' => 777, 'type' => 'private'], 'from' => ['id' => 777, 'first_name' => 'Ayşe'], 'text' => '/yeni Bir talep']])->assertOk();
        $preview = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn ($r) => str_ends_with($r->url(), '/sendMessage'))->last();
        $send = collect($preview['reply_markup']['inline_keyboard'] ?? [])->flatten(1)->first(fn ($b) => str_contains($b['callback_data'] ?? '', ':g:'));
        $this->assertNotNull($send, 'önizleme gönder düğmesi');
        $p->forceFill(['kind' => Project::KIND_PROMPT])->save(); // önizlemeden sonra proje istem projesi oldu

        $tg(['callback_query' => ['id' => 'cb1', 'data' => $send['callback_data'], 'from' => ['id' => 777, 'first_name' => 'Ayşe'],
            'message' => ['message_id' => 42, 'chat' => ['id' => 777, 'type' => 'private'], 'text' => 'x']]])->assertOk();

        $this->assertSame(0, Todo::count(), 'istem projesinde talep açılmaz');
        $this->assertSame(TelegramDraft::PENDING, TelegramDraft::sole()->status);
        $answer = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn ($r) => str_ends_with($r->url(), '/answerCallbackQuery'))->last();
        $this->assertStringContainsString('Talep açılmadı', $answer['text']);

        // Servis doğrudan çağrılsa da istisna değil, null
        $this->assertNull(app(PortalRequests::class)->create($p->fresh(), $portal, 'Doğrudan'));
        $this->assertNull(app(PortalRequests::class)->create($p->fresh()->forceFill(['kind' => Project::KIND_CODE]), $portal, 'Bayat model'),
            'tür kilit altında yeniden okunur');
        $this->assertSame(0, Todo::count());
    }

    public function test_istem_api_is_404_when_mcp_flag_is_off(): void
    {
        // /api/istem kimliği AuthenticateAiKey'dir: MCP_AI kapalıyken istem bayrağı açık olsa da uç 404 döner
        $u = $this->owner();
        $p = $this->promptProject($u);
        $t = $this->token($u, [$p->id]);
        config(['mcp_ai.enabled' => false]);

        $this->open($t, $this->body($p))->assertNotFound();
        $this->postJson('/api/istem/isler', $this->body($p))->assertNotFound();
        $this->api('GET', $t, '')->assertNotFound();
        $this->assertSame(0, PromptJob::count());
    }
}
