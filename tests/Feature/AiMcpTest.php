<?php

namespace Tests\Feature;

use App\Models\AiAuditLog;
use App\Models\AiKey;
use App\Models\AiProposal;
use App\Models\Project;
use App\Models\ScheduledTask;
use App\Models\Todo;
use App\Models\User;
use App\Services\Ai\AiProposalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Yapay zekâ anahtarı + MCP (docs/MCP.md) — uçtan uca: HTTP (POST /api/mcp, JSON-RPC) → AuthenticateAiKey → araç → DB.
 *   • anahtar: bayrak, Bearer, iptal, süre, kapalı kullanıcı, dakika sınırı;
 *   • okuma: yalnız sahibinin projeleri ∩ anahtarın proje sınırı; proje anahtarı hiçbir yanıtta yok;
 *   • araç listesi anahtarın yetkisine göre süzülür; yetkisiz araç çağrılamaz (handle() ikinci kat: hata + "denied" kaydı);
 *   • runner'ı harekete geçiren yazma ÖNERİDİR: Telegram'da imzalı Onayla/Reddet; onay içerik özetine bağlı, tek kullanımlık,
 *     süreli; iptal edilmiş anahtarın önerisi uygulanmaz.
 */
class AiMcpTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_TOKEN = '123456:PLATFORMTOKENabcdefghijklmnopqrstuvw';
    private const NOW = '2026-10-21 08:00:00';
    private int $rpc = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 1]]));
        config([
            'mcp_ai.enabled' => true,
            'zamanli.enabled' => true,
            'services.telegram.bot_token' => self::PLATFORM_TOKEN,
            'services.telegram.admin_chat_id' => '999',
            'services.telegram.webhook_secret' => 'gizli',
            'app.url' => 'https://claw.test',
        ]);
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Yardımcılar ──────────────────────────────────────────────────────────

    private function user(?string $chatId = '555', bool $subscribed = true): User
    {
        $u = ($subscribed ? User::factory()->subscribed() : User::factory())->create(['role' => 'user']);
        $s = $u->notificationSettings()->create(['runner_watch_enabled' => true, 'runner_silent_minutes' => 15]);
        if ($chatId !== null) {
            $s->bindChat($chatId);
        }

        return $u->fresh();
    }

    private function project(User $owner, string $name = 'Emir Defteri'): Project
    {
        return Project::create(['name' => $name, 'created_by' => $owner->id, 'api_key' => \Illuminate\Support\Str::random(64), 'client_key' => \Illuminate\Support\Str::random(32)]);
    }

    private function key(User $u, array $scopes = ['read'], ?array $projects = null): string
    {
        return AiKey::issue($u, 'Claude Code', $scopes, $projects)[1];
    }

    private function mcp(?string $token, string $method, array $params = []): \Illuminate\Testing\TestResponse
    {
        $h = ['Accept' => 'application/json, text/event-stream'];
        if ($token !== null) {
            $h['Authorization'] = "Bearer {$token}";
        }

        return $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => ++$this->rpc, 'method' => $method, 'params' => $params], $h);
    }

    /** tools/call → [isError, structuredContent ya da metin] */
    private function arac(string $token, string $tool, array $args = []): array
    {
        $r = $this->mcp($token, 'tools/call', ['name' => $tool, 'arguments' => (object) $args])->assertOk()->json('result');

        return [(bool) ($r['isError'] ?? false), $r['structuredContent'] ?? ($r['content'][0]['text'] ?? null)];
    }

    private function sentMessages(): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage'))->values()->all();
    }

    private function pressButton(string $chatId, string $data, ?string $from = null, string $type = 'private'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/telegram/webhook', [
            'update_id' => random_int(1, PHP_INT_MAX),
            'callback_query' => ['id' => 'cb1', 'data' => $data, 'from' => ['id' => (int) ($from ?? $chatId), 'first_name' => 'Basan'],
                'message' => ['message_id' => 42, 'chat' => ['id' => (int) $chatId, 'type' => $type], 'text' => 'x']],
        ], ['X-Telegram-Bot-Api-Secret-Token' => 'gizli']);
    }

    // ── Kimlik ───────────────────────────────────────────────────────────────

    public function test_endpoint_is_hidden_when_flag_is_off(): void
    {
        config(['mcp_ai.enabled' => false]);
        $this->mcp($this->key($this->user()), 'tools/list')->assertNotFound();
    }

    public function test_missing_invalid_revoked_or_expired_key_is_401_with_www_authenticate(): void
    {
        $u = $this->user();
        $this->mcp(null, 'tools/list')->assertStatus(401)->assertHeader('WWW-Authenticate');
        $this->mcp('dak_yanlis_anahtar_000000000000', 'tools/list')->assertStatus(401);
        [$k, $t] = AiKey::issue($u, 'iptal', ['read']);
        $k->forceFill(['revoked_at' => now()])->save();
        $this->mcp($t, 'tools/list')->assertStatus(401);
        [$k2, $t2] = AiKey::issue($u, 'süreli', ['read'], null, now()->addDay());
        Carbon::setTestNow(now()->addDays(2));
        $this->mcp($t2, 'tools/list')->assertStatus(401);
    }

    public function test_inactive_user_is_403_and_rate_limit_is_429(): void
    {
        $u = $this->user();
        $t = $this->key($u);
        $u->forceFill(['is_active' => false])->save();
        $this->mcp($t, 'tools/list')->assertForbidden();

        config(['mcp_ai.rate_per_minute' => 2]);
        $t2 = $this->key($this->user('556'));
        $this->mcp($t2, 'tools/list')->assertOk();
        $this->mcp($t2, 'tools/list')->assertOk();
        $this->mcp($t2, 'tools/list')->assertStatus(429);
    }

    public function test_tools_list_names_and_last_used_stamp(): void
    {
        $u = $this->user();
        [$k, $t] = AiKey::issue($u, 'Claude Code', ['read']);
        $this->mcp($t, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']])->assertOk();
        $names = fn (string $tok) => collect($this->mcp($tok, 'tools/list')->assertOk()->json('result.tools'))->pluck('name')->sort()->values()->all();
        $okuma = ['agent_time', 'get_project', 'get_todo', 'key_info', 'list_portals', 'list_projects', 'list_proposals', 'list_schedule_runs', 'list_schedules', 'list_todos', 'pending_decisions', 'work_time'];
        $this->assertSame($okuma, $names($t), 'yalnız okuma yetkili anahtar yazma araçlarını görmez');
        $this->assertNotNull($k->fresh()->last_used_at);

        $hepsi = $this->key($u, array_keys(AiKey::SCOPES));
        $this->assertSame(['agent_time', 'close_portal', 'create_portal', 'create_portal_access', 'create_project', 'create_reminder', 'get_project', 'get_todo', 'key_info', 'list_portals', 'list_projects',
            'list_proposals', 'list_schedule_runs', 'list_schedules', 'list_todos', 'pause_schedule', 'pending_decisions', 'propose_schedule', 'propose_todo', 'revoke_portal_access', 'rotate_portal_token', 'work_time'], $names($hepsi));
        $this->assertSame(['propose_schedule', 'propose_todo'], $names($this->key($u, ['proposals.create'])));
        // Oturum süresi kancası (06.11.2026, docs/IS-SURESI.md bölüm 7): MCP aracı yok, yalnız POST /api/sure/olaylar
        $this->assertSame([], $names($this->key($u, ['worktime.write'])));
        // Portal yetkisi (26.10.2026, docs/PORTAL-WIDGET.md): portal açar, kapatır, anahtarını değiştirir; kişiye kısa erişim
        // üretir ve kapatır (27.10.2026 "Kısa erişim").
        $this->assertSame(['close_portal', 'create_portal', 'create_portal_access', 'revoke_portal_access', 'rotate_portal_token'], $names($this->key($u, ['portals.write'])));
    }

    // ── Okuma ve sahiplik ────────────────────────────────────────────────────

    public function test_read_tools_see_only_own_projects_and_never_return_project_keys(): void
    {
        $owner = $this->user();
        $mine = $this->project($owner);
        $mine->todos()->create(['title' => 'Aylık karar', 'description' => 'd', 'status' => 'open', 'priority' => 'medium', 'approved' => true]);
        $other = $this->project($this->user('777'), 'Başkası');
        $t = $this->key($owner);

        [$err, $out] = $this->arac($t, 'list_projects');
        $this->assertFalse($err);
        $this->assertSame([$mine->id], array_column($out['projects'], 'id'));
        $raw = json_encode($this->mcp($t, 'tools/call', ['name' => 'get_project', 'arguments' => ['project_id' => $mine->id]])->json());
        $this->assertStringNotContainsString($mine->api_key, $raw);
        $this->assertStringNotContainsString($mine->client_key, $raw);
        $this->assertStringNotContainsString('api_key', $raw);

        [$err] = $this->arac($t, 'get_project', ['project_id' => $other->id]);
        $this->assertTrue($err, 'başkasının projesi bulunamaz');
        [$err, $out] = $this->arac($t, 'list_todos', ['project_id' => $mine->id, 'status' => 'open']);
        $this->assertSame('Aylık karar', $out['todos'][0]['title']);
    }

    public function test_key_project_restriction_and_missing_scope_is_denied_and_audited(): void
    {
        $owner = $this->user();
        $a = $this->project($owner, 'A');
        $b = $this->project($owner, 'B');
        $t = $this->key($owner, ['read'], [$a->id]);
        [, $out] = $this->arac($t, 'list_projects');
        $this->assertSame([$a->id], array_column($out['projects'], 'id'));
        [$err] = $this->arac($t, 'get_project', ['project_id' => $b->id]);
        $this->assertTrue($err);

        // Yetkisiz araç listede yok, çağrısı da bulunamaz
        $res = $this->mcp($t, 'tools/call', ['name' => 'create_project', 'arguments' => ['name' => 'Yeni']]);
        $this->assertStringContainsString('not found', $res->json('error.message'));
        $this->assertSame(0, Project::where('name', 'Yeni')->count());

        // İkinci kat: araç bir yolla kaydolsa da handle() yetkiyi denetler ve "denied" yazar
        request()->attributes->set('ai_key', AiKey::where('user_id', $owner->id)->sole());
        $out = app(\App\Mcp\Tools\CreateProject::class)->handle(new \Laravel\Mcp\Request(['name' => 'Yeni']));
        $this->assertTrue($out->isError());
        $this->assertStringContainsString("'projects.write' yetkisi yok", (string) $out->content());
        $this->assertSame(1, AiAuditLog::where('tool', 'create_project')->where('outcome', 'denied')->count());
        $this->assertSame(0, Project::where('name', 'Yeni')->count());
    }

    // ── Doğrudan yazmalar ────────────────────────────────────────────────────

    public function test_create_project_uses_panel_rules_and_hides_key(): void
    {
        $owner = $this->user();
        $t = $this->key($owner, ['read', 'projects.write']);
        [$err, $out] = $this->arac($t, 'create_project', ['name' => 'Emir Defteri']);
        $this->assertFalse($err);
        $p = Project::findOrFail($out['id']);
        $this->assertSame($owner->id, (int) $p->created_by);
        $this->assertSame(64, strlen($p->api_key));
        $this->assertArrayNotHasKey('api_key', $out);

        config(['claw.self_hosted' => false]);
        $free = $this->user('558', subscribed: false);
        $this->project($free, 'İlk');
        [$err, $msg] = $this->arac($this->key($free, ['projects.write']), 'create_project', ['name' => 'İkinci']);
        $this->assertTrue($err);
        $this->assertStringContainsString('Ücretsiz planda', $msg);
    }

    public function test_create_reminder_and_pause_schedule(): void
    {
        $owner = $this->user();
        $p = $this->project($owner);
        $t = $this->key($owner, ['read', 'reminders.write', 'schedules.pause']);
        $args = ['project_id' => $p->id, 'title' => 'Teslim komutunu çalıştır', 'run_at' => '2026-11-21T09:00:00+03:00'];
        [$err, $out] = $this->arac($t, 'create_reminder', $args);
        $this->assertFalse($err);
        $this->assertTrue($out['created']);
        [, $again] = $this->arac($t, 'create_reminder', $args);
        $this->assertFalse($again['created'], 'aynı başlık + zaman ikinci kez kurulmaz');
        $task = ScheduledTask::findOrFail($out['schedule_id']);
        $this->assertSame(ScheduledTask::KIND_REMINDER, $task->kind);

        [$err] = $this->arac($t, 'pause_schedule', ['schedule_id' => $task->id]);
        $this->assertFalse($err);
        $this->assertFalse((bool) $task->fresh()->active);
        $this->assertNull($task->fresh()->next_run_at);
    }

    // ── Öneriler ─────────────────────────────────────────────────────────────

    public function test_propose_todo_sends_signed_buttons_and_creates_nothing_until_approved(): void
    {
        $owner = $this->user();
        $p = $this->project($owner);
        $t = $this->key($owner, ['read', 'proposals.create']);
        [$err, $out] = $this->arac($t, 'propose_todo', ['project_id' => $p->id, 'title' => 'Aylık kararı başlat', 'description' => 'scripts/kervan-aylik.sh baslat']);
        $this->assertFalse($err);
        $this->assertTrue($out['notified']);
        $this->assertSame(0, Todo::count(), 'onaysız iş açılmaz');

        $msg = $this->sentMessages()[0];
        $this->assertSame('555', (string) $msg['chat_id']);
        $this->assertStringContainsString('Yapay zekâ önerisi', $msg['text']);
        $rm = $msg['reply_markup'];
        $buttons = (is_string($rm) ? json_decode($rm, true) : $rm)['inline_keyboard'][0];
        $this->assertStringStartsWith('ap:', $buttons[0]['callback_data']);

        $this->pressButton('555', $buttons[0]['callback_data'])->assertOk();
        $todo = Todo::sole();
        $this->assertTrue((bool) $todo->approved);
        $this->assertStringContainsString("öneri #{$out['proposal_id']}", $todo->admin_note);
        $this->assertSame(AiProposal::APPROVED, AiProposal::find($out['proposal_id'])->status);

        // ikinci basış (tekrar) yeni iş açmaz
        $this->pressButton('555', $buttons[0]['callback_data'])->assertOk();
        $this->assertSame(1, Todo::count());
    }

    public function test_foreign_chat_forged_signature_and_reject(): void
    {
        $owner = $this->user();
        $this->user('777');
        $p = $this->project($owner);
        $t = $this->key($owner, ['proposals.create']);
        [, $out] = $this->arac($t, 'propose_todo', ['project_id' => $p->id, 'title' => 'x']);
        $proposal = AiProposal::findOrFail($out['proposal_id']);
        $svc = app(AiProposalService::class);

        $sig = $svc->callbackData($proposal, 'approve');
        $forged = substr($sig, 0, -1).(str_ends_with($sig, '0') ? '1' : '0');
        $this->pressButton('777', $sig);
        $this->pressButton('555', $forged);
        // Sahibin sohbetinde başka kişi ya da grup (04.11.2026)
        $this->pressButton('555', $svc->callbackData($proposal, 'approve'), from: '666');
        $this->pressButton('-100555', $svc->callbackData($proposal, 'approve'), from: '555', type: 'supergroup');
        $this->assertSame(AiProposal::PENDING, $proposal->fresh()->status);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/answerCallbackQuery') && str_contains((string) $r['text'], 'size ait değil'));

        $this->pressButton('555', $svc->callbackData($proposal, 'reject'));
        $this->assertSame(AiProposal::REJECTED, $proposal->fresh()->status);
        $this->assertSame(0, Todo::count());
    }

    public function test_changed_content_expired_proposal_and_revoked_key_are_not_applied(): void
    {
        $owner = $this->user();
        $p = $this->project($owner);
        [$key, $t] = AiKey::issue($owner, 'k', ['proposals.create']);
        $svc = app(AiProposalService::class);

        [, $a] = $this->arac($t, 'propose_todo', ['project_id' => $p->id, 'title' => 'özgün']);
        $pa = AiProposal::findOrFail($a['proposal_id']);
        $pa->forceFill(['payload' => ['title' => 'değiştirilmiş']])->save();
        [$ok, $text] = $svc->decide($pa, 'approve', 'panel');
        $this->assertFalse($ok);
        $this->assertStringContainsString('içeriği değişmiş', $text);

        [, $b] = $this->arac($t, 'propose_todo', ['project_id' => $p->id, 'title' => 'süresi dolacak']);
        Carbon::setTestNow(now()->addHours(25));
        [$ok] = $svc->decide(AiProposal::findOrFail($b['proposal_id']), 'approve', 'panel');
        $this->assertFalse($ok);
        $this->assertSame(AiProposal::EXPIRED, AiProposal::find($b['proposal_id'])->status);

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        [, $c] = $this->arac($t, 'propose_todo', ['project_id' => $p->id, 'title' => 'anahtar iptal']);
        $key->forceFill(['revoked_at' => now()])->save();
        [$ok, $text] = $svc->decide(AiProposal::findOrFail($c['proposal_id']), 'approve', 'panel');
        $this->assertFalse($ok);
        $this->assertStringContainsString('anahtarı iptal', $text);
        $this->assertSame(0, Todo::count());
    }

    public function test_propose_recurring_runner_job_validated_and_applied_with_panel_rules(): void
    {
        $owner = $this->user();
        $p = $this->project($owner);
        $t = $this->key($owner, ['read', 'proposals.create']);

        [$err, $msg] = $this->arac($t, 'propose_schedule', ['project_id' => $p->id, 'kind' => 'job', 'title' => 'Kervan', 'schedule' => 'recurring', 'cron' => 'bozuk']);
        $this->assertTrue($err, 'bozuk cron öneri anında reddedilir');

        $args = ['project_id' => $p->id, 'kind' => 'job', 'title' => 'Kervan aylık kararı', 'body' => 'scripts/kervan-aylik.sh baslat',
            'schedule' => 'recurring', 'cron' => '45 3 21 * *', 'timezone' => 'Europe/Istanbul', 'read_only' => false, 'idempotency_key' => 'kervan-1'];
        [$err, $out] = $this->arac($t, 'propose_schedule', $args);
        $this->assertFalse($err);
        [, $tekrar] = $this->arac($t, 'propose_schedule', $args);
        $this->assertSame($out['proposal_id'], $tekrar['proposal_id']);
        $this->assertFalse($tekrar['created']);
        $gonderilen = $this->sentMessages();
        $this->assertCount(1, $gonderilen, 'aynı öneri ikinci kez bildirilmez');
        $this->assertStringContainsString('salt rapor: HAYIR', $gonderilen[0]['text']);
        $this->assertSame(0, ScheduledTask::count());

        [$ok] = app(AiProposalService::class)->decide(AiProposal::findOrFail($out['proposal_id']), 'approve', 'panel');
        $this->assertTrue($ok);
        $task = ScheduledTask::sole();
        $this->assertSame([ScheduledTask::KIND_JOB, '45 3 21 * *', false, true], [$task->kind, $task->cron, (bool) $task->read_only, (bool) $task->active]);
        $this->assertSame('2026-11-21 00:45:00', $task->next_run_at->utc()->format('Y-m-d H:i:s'), '21 Kasım 03:45 İstanbul = 00:45 UTC');
    }

    // ── Panel ────────────────────────────────────────────────────────────────

    public function test_panel_creates_key_once_lists_without_hash_and_revokes(): void
    {
        $owner = $this->user();
        $res = $this->actingAs($owner)->postJson('/api/admin/ai/keys', ['name' => 'Claude Code', 'scopes' => ['read', 'proposals.create']])->assertCreated();
        $token = $res->json('token');
        $this->assertStringStartsWith('dak_', $token);
        $list = $this->actingAs($owner)->getJson('/api/admin/ai/keys')->assertOk()->json('keys');
        $this->assertStringNotContainsString($token, json_encode($list));
        $this->assertArrayNotHasKey('token_hash', $list[0]);
        $this->assertSame(['read', 'proposals.create'], $list[0]['scopes']);

        $this->mcp($token, 'tools/list')->assertOk();
        $this->actingAs($owner)->deleteJson('/api/admin/ai/keys/'.$list[0]['id'])->assertOk();
        $this->mcp($token, 'tools/list')->assertStatus(401);

        $this->actingAs($owner)->postJson('/api/admin/ai/keys', ['name' => 'x', 'project_ids' => [$this->project($this->user('777'))->id]])->assertStatus(422);
    }

    public function test_panel_scopes_lists_only_own_projects_and_feature_flag_follows_config(): void
    {
        $owner = $this->user();
        $mine = $this->project($owner);
        $this->project($this->user('777'));
        $res = $this->actingAs($owner)->getJson('/api/admin/ai/scopes')->assertOk();
        $this->assertSame([['id' => $mine->id, 'name' => $mine->name]], $res->json('projects'));
        $this->assertContains('proposals.create', array_column($res->json('scopes'), 'scope'));
        $this->assertTrue($this->actingAs($owner)->getJson('/api/admin/user')->json('features.ai'));

        config(['mcp_ai.enabled' => false]);
        $this->actingAs($owner)->getJson('/api/admin/ai/scopes')->assertNotFound();
        $this->assertFalse($this->actingAs($owner)->getJson('/api/admin/user')->json('features.ai'));
    }

    public function test_panel_decides_proposal_and_audit_has_no_secrets(): void
    {
        $owner = $this->user();
        $p = $this->project($owner);
        $t = $this->key($owner, ['proposals.create']);
        [, $out] = $this->arac($t, 'propose_todo', ['project_id' => $p->id, 'title' => 'panelden onay']);
        $this->actingAs($this->user('777'))->postJson("/api/admin/ai/proposals/{$out['proposal_id']}/decide", ['action' => 'approve'])->assertNotFound();
        $this->actingAs($owner)->postJson("/api/admin/ai/proposals/{$out['proposal_id']}/decide", ['action' => 'approve'])->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(1, Todo::count());
        $this->assertStringNotContainsString($t, AiAuditLog::all()->toJson());
    }
}
