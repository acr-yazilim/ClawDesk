<?php

namespace App\Services\Ai;

use App\Models\AiKey;
use App\Models\AiProposal;
use App\Models\Project;
use App\Models\ScheduledTask;
use App\Models\User;
use App\Services\RunnerPresence;
use App\Services\ScheduledTasks\ScheduledTaskWriter;
use App\Services\Telegram\TelegramIdentity;
use App\Services\Telegram\TelegramPress;
use App\Services\UserNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Yapay zekâ önerisi — TEK YER (docs/MCP.md). Runner'ı harekete geçirecek yazma (iş, runner işi, yinelenen görev) MCP'den
 * doğrudan yapılmaz: öneri doğar, sahibine Telegram'da imzalı "Onayla / Reddet" gider (Aydın, 21.10.2026). Onay:
 *   • içerik özetine bağlı (yük değişirse geçersiz), tek kullanımlık (satır kilidi + durum), süreli;
 *   • anahtar iptal edildiyse, bayrak kapalıysa ya da proje artık sahibinin değilse uygulanmaz;
 *   • iş ve görev panelle AYNI kuralla açılır (Todo create / ScheduledTaskWriter).
 * Telegram düğmesi yalnız platform botunda (ve yönetici yedeğinde) çalışır; kendi botlu kullanıcıda düğme panele götürür.
 */
class AiProposalService
{
    private const PREFIX = 'ap';
    private const ACTIONS = ['approve' => 'a', 'reject' => 'r'];

    public function __construct(
        private UserNotifier $notifier,
        private ScheduledTaskWriter $writer,
        private RunnerPresence $presence,
    ) {}

    /**
     * Öneri oluşturur (aynı anahtar + idempotency_key ikinci kez kayıt açmaz) ve sahibine bildirir.
     * Dönüş: [öneri, yeni mi].
     */
    public function propose(AiKey $key, Project $project, string $kind, array $payload, ?string $idempotencyKey = null): array
    {
        if ($idempotencyKey !== null) {
            $var = AiProposal::where('ai_key_id', $key->id)->where('idempotency_key', $idempotencyKey)->first();
            if ($var) {
                return [$var, false];
            }
        }
        if (self::runsRunnerInPromptProject($project, $kind, $payload)) {
            throw ValidationException::withMessages(['project_id' => 'İstem projesine iş ya da zamanlı runner işi önerilmez (bu projede todo yoktur).']);
        }
        $bekleyen = AiProposal::where('user_id', $key->user_id)->where('status', AiProposal::PENDING)->where('expires_at', '>', now())->count();
        if ($bekleyen >= (int) config('mcp_ai.max_pending_proposals', 20)) {
            throw ValidationException::withMessages(['proposal' => 'Bekleyen öneri sınırı dolu. Önce bekleyenleri onaylayın ya da reddedin.']);
        }
        $proposal = AiProposal::create([
            'user_id' => $key->user_id,
            'ai_key_id' => $key->id,
            'project_id' => $project->id,
            'kind' => $kind,
            'payload' => $payload,
            'content_hash' => AiProposal::hashFor($kind, $project->id, $payload),
            'idempotency_key' => $idempotencyKey,
            'status' => AiProposal::PENDING,
            'expires_at' => now()->addHours(max(1, (int) config('mcp_ai.proposal_ttl_hours', 24))),
        ]);
        $this->notify($proposal->load('project', 'key', 'user.notificationSettings'));

        return [$proposal, true];
    }

    /**
     * Öneri istem projesinde runner'ı çalıştırır mı (iş ya da zamanlı runner işi)? İstem projesinde todo yoktur
     * (docs/ISTEM-ISI.md 3.1): öneri açılmaz, açılmışsa onayda uygulanmaz. Hatırlatma (yalnız Telegram) serbesttir.
     */
    private static function runsRunnerInPromptProject(?Project $project, string $kind, array $payload): bool
    {
        return $project !== null && $project->isPromptProject()
            && ($kind === AiProposal::KIND_TODO || ($payload['kind'] ?? null) === ScheduledTask::KIND_JOB);
    }

    public function notify(AiProposal $p): ?bool
    {
        $html = $this->message($p);
        $sent = $this->notifier->deliver($p->user, $html, fn (string $mode) => ! UserNotifier::buttonsAllowed($mode)
            ? ['inline_keyboard' => [[['text' => '🔎 Panelde aç', 'url' => rtrim((string) config('app.url'), '/').'/admin/ai']]]]
            : ['inline_keyboard' => [[
                ['text' => '✅ Onayla', 'callback_data' => $this->callbackData($p, 'approve')],
                ['text' => '❌ Reddet', 'callback_data' => $this->callbackData($p, 'reject')],
            ]]]);
        if ($sent) {
            $p->forceFill(['notified_at' => now()])->save();
        }

        return $sent;
    }

    public function message(AiProposal $p): string
    {
        $e = fn (?string $s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $y = $p->payload ?? [];
        $tur = $p->kind === AiProposal::KIND_TODO ? 'İş (runner bu işi alır)' : (($y['kind'] ?? '') === ScheduledTask::KIND_JOB ? 'Zamanlı runner işi' : 'Zamanlı hatırlatma');
        $L = [
            "🤖 <b>Yapay zekâ önerisi #{$p->id}</b> — onayınızı bekliyor",
            'Anahtar: '.$e($p->key?->name ?? '?').' · Proje: '.$e($p->project?->name ?? '?'),
            'Tür: '.$tur,
            '<b>'.$e($y['title'] ?? '').'</b>',
        ];
        $metin = (string) ($y['description'] ?? $y['body'] ?? '');
        if ($metin !== '') {
            $L[] = '<pre>'.$e(mb_strimwidth($metin, 0, 1500, '…')).'</pre>';
        }
        if ($p->kind === AiProposal::KIND_SCHEDULE) {
            $L[] = 'Zamanlama: '.(($y['schedule'] ?? '') === 'recurring' ? 'yinelenen, cron <code>'.$e($y['cron'] ?? '').'</code>' : 'tek sefer, '.$e($y['run_at'] ?? ''))
                .' ('.$e($y['timezone'] ?? config('zamanli.default_timezone')).')'
                .(($y['kind'] ?? '') === ScheduledTask::KIND_JOB ? ' · salt rapor: '.(($y['read_only'] ?? true) ? 'evet' : 'HAYIR (dosya değiştirebilir)') : '');
        }
        $L[] = 'Geçerlilik: '.$p->expires_at?->copy()->setTimezone(config('zamanli.default_timezone'))->format('d.m H:i').'\'e kadar. Onaylamazsanız hiçbir şey olmaz.';

        return implode("\n", $L);
    }

    /** Telegram callback_data: "ap:<öneri>:<a|r>:<imza>" — imza içerik özetini de kapsar (en çok 64 bayt) */
    public function callbackData(AiProposal $p, string $action): string
    {
        $code = self::ACTIONS[$action];

        return self::PREFIX.":{$p->id}:{$code}:".$this->sign($p->id, $code, $p->content_hash);
    }

    public static function isOurs(string $data): bool
    {
        return str_starts_with($data, self::PREFIX.':');
    }

    /** Platform botundan gelen düğme basışı. Dönüş: [uygulandı mı, kısa metin]. */
    public function handleTelegramCallback(TelegramPress $press, string $data, ?Carbon $now = null): array
    {
        if (! preg_match('/^'.self::PREFIX.':(\d{1,12}):([ar]):([a-f0-9]{16})$/', $data, $m)) {
            return [false, 'Geçersiz düğme.'];
        }
        $p = AiProposal::with('user.notificationSettings')->find((int) $m[1]);
        if (! $p || ! hash_equals($this->sign($p->id, $m[2], $p->content_hash), $m[3])) {
            return [false, 'Geçersiz düğme.'];
        }
        // Yalnız önerinin sahibi, kendi bağladığı özel sohbetten (yönetici yedeği ve grup basamaz; 04.11.2026)
        if (! app(TelegramIdentity::class)->isOwner($p->user, $press)) {
            return [false, 'Bu düğme size ait değil.'];
        }

        return $this->decide($p, array_search($m[2], self::ACTIONS, true), 'telegram', $now);
    }

    /**
     * Onay / ret — tek kullanımlık ve atomik. Dönüş: [uygulandı mı, kısa metin].
     * `$action`: approve | reject. `$via`: telegram | panel.
     */
    public function decide(AiProposal $proposal, string $action, string $via, ?Carbon $now = null): array
    {
        $now ??= now();
        if (! (bool) config('mcp_ai.enabled')) {
            return [false, 'Yapay zekâ modülü kapalı.'];
        }

        return DB::transaction(function () use ($proposal, $action, $via, $now) {
            $p = AiProposal::with('key', 'user', 'project')->lockForUpdate()->find($proposal->id);
            if (! $p || $p->status !== AiProposal::PENDING) {
                return [false, 'Bu öneri zaten sonuçlandı ('.($p->status ?? '?').').'];
            }
            if ($p->expires_at->lte($now)) {
                $p->update(['status' => AiProposal::EXPIRED, 'decided_at' => $now, 'decided_via' => $via]);

                return [false, '⌛ Önerinin süresi dolmuş.'];
            }
            if ($action === 'reject') {
                $p->update(['status' => AiProposal::REJECTED, 'decided_at' => $now, 'decided_via' => $via]);

                return [true, '❌ Öneri reddedildi; hiçbir şey yapılmadı.'];
            }
            $red = match (true) {
                ! $p->contentIntact() => 'öneri içeriği değişmiş',
                ! $p->key || ! $p->key->isActive($now) => 'önerinin anahtarı iptal edilmiş ya da süresi dolmuş',
                ! $p->user || ! $p->user->is_active => 'hesap etkin değil',
                ! $this->presence->projectsQuery($p->user)->whereKey($p->project_id)->exists() => 'proje artık sizin değil',
                self::runsRunnerInPromptProject($p->project, $p->kind, (array) $p->payload) => 'istem projesinde runner işi açılmaz',
                default => null,
            };
            if ($red !== null) {
                $p->update(['status' => AiProposal::FAILED, 'decided_at' => $now, 'decided_via' => $via, 'error' => $red]);

                return [false, "⛔ Uygulanmadı: {$red}."];
            }
            try {
                [$type, $id] = $p->kind === AiProposal::KIND_TODO ? $this->applyTodo($p) : $this->applySchedule($p);
            } catch (ValidationException $e) {
                $msg = collect($e->errors())->flatten()->implode(' ');
                $p->update(['status' => AiProposal::FAILED, 'decided_at' => $now, 'decided_via' => $via, 'error' => $msg]);

                return [false, "⛔ Uygulanmadı: {$msg}"];
            }
            $p->update(['status' => AiProposal::APPROVED, 'decided_at' => $now, 'decided_via' => $via, 'result_type' => $type, 'result_id' => $id]);

            return [true, $type === 'todo' ? "✅ Onaylandı: iş #{$id} açıldı." : "✅ Onaylandı: zamanlı görev #{$id} kuruldu."];
        });
    }

    /** Sahibin onayı insan onayıdır: iş onaylı doğar; kaynağı yönetici notunda iz bırakır */
    private function applyTodo(AiProposal $p): array
    {
        $y = $p->payload;
        $todo = $p->project->todos()->create([
            'title' => $y['title'],
            'description' => $y['description'] ?? '',
            'priority' => $y['priority'] ?? 'medium',
            'status' => 'open',
            'approved' => true,
            'approved_at' => now(),
            'approved_by' => $p->user_id,
            'admin_note' => "Bu iş yapay zekâ önerisiyle açıldı (öneri #{$p->id}, anahtar: {$p->key->name}); sahibi onayladı.",
            'admin_note_by' => $p->user_id,
            'admin_note_at' => now(),
        ]);

        return ['todo', $todo->id];
    }

    private function applySchedule(AiProposal $p): array
    {
        if (ScheduledTaskWriter::limitDolu($p->user)) {
            throw ValidationException::withMessages(['task' => 'Görev sınırına ulaşıldı.']);
        }
        $task = new ScheduledTask(['user_id' => $p->user_id]);
        $this->writer->fill($task, array_merge($p->payload, ['project_id' => $p->project_id, 'active' => true]), $p->user, creating: true);
        $task->save();

        return ['scheduled_task', $task->id];
    }

    private function sign(int $id, string $code, string $hash): string
    {
        return substr(hash_hmac('sha256', self::PREFIX.":{$id}:{$code}:{$hash}", (string) config('app.key')), 0, 16);
    }
}
