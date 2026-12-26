<?php

namespace App\Services\Decisions;

use App\Models\ClientPortal;
use App\Models\TelegramDraft;
use App\Models\TelegramMessage;
use App\Models\Todo;
use App\Models\UserNotificationSetting;
use App\Services\Telegram\TelegramIdentity;
use App\Services\Telegram\TelegramPress;
use App\Services\TelegramApi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Telegram'dan YAZILI karar cevabı — T2 (05.11.2026, docs/IS-SURESI.md bölüm 5 "Telegram'dan yönetim — T2").
 *
 * Aydın: "yazışarak işlem yaptıramıyor muyuz; sahneleri onaylamak ya da reddetmek ya da küçük değişiklikler yapmak".
 * Plan Claude + Codex.
 *
 *   • Karar mesajı gönderilince eşlemesi yazılır (TelegramMessage: sohbet + mesaj → iş, sürüm, alıcı, görseller gitti mi).
 *   • "✏️ Yazarak cevapla" (kw:) cevap DEĞİLDİR: bot "yanıt yazın" istemi açar (force_reply); karar metin gelince verilir.
 *   • Karar mesajına ya da isteme "yanıtla" ile yazılan metin o karara cevaptır. Eşleme yoksa metin bir karara BAĞLANMAZ.
 *   • Komutsuz serbest metin asla kendiliğinden karar olmaz: TelegramCommands sorar, kişi "bu karara cevap" (kc:) seçer.
 *   • Kurallar düğmeyle aynı: güncel sürüm, hedef (portal sahibe yönelen soruyu cevaplayamaz), basan/yazan kişi bağı
 *     (DecisionTelegram::canAnswer), görseller o alıcıya eksiksiz gitmiş olmalı. Cevap DecisionService'ten geçer.
 */
class DecisionReplies
{
    public const MAX_ANSWER = 2000;

    private const WRITE = 'kw';

    private const CHOICE = 'kc';

    public function __construct(
        private TelegramApi $api,
        private DecisionService $decisions,
        private TelegramIdentity $identity,
    ) {}

    public static function isOurs(string $data): bool
    {
        return str_starts_with($data, self::WRITE.':') || str_starts_with($data, self::CHOICE.':');
    }

    /** Karar mesajı gönderildi: eşleme. Mesaj kimliği yoksa (gönderilemedi) yazılmaz. */
    public function recordQuestion(string $chatId, ?int $messageId, Todo $todo, string $audience, bool $imagesOk): void
    {
        if ($messageId === null) {
            return;
        }
        TelegramMessage::updateOrCreate(['chat_id' => $chatId, 'message_id' => $messageId], [
            'todo_id' => $todo->id, 'decision_version' => (int) $todo->decision_version, 'audience' => $audience,
            'purpose' => TelegramMessage::QUESTION, 'images_ok' => $imagesOk,
        ]);
    }

    /** "✏️ Yazarak cevapla" düğmesi (kw:<iş>:<sürüm>:<o|p>:<imza32>; en çok 61 bayt). */
    public function writeButton(Todo $todo, string $audience): array
    {
        $v = (int) $todo->decision_version;

        return ['text' => '✏️ Yazarak cevapla', 'callback_data' => self::WRITE.":{$todo->id}:{$v}:{$audience}:".$this->sign("kw:{$todo->id}:{$v}:{$audience}", $todo)];
    }

    /** kw: ve kc: düğmeleri. Dönüş: [uygulandı mı, kısa metin]. */
    public function handleCallback(TelegramPress $press, string $data): array
    {
        if (preg_match('/^kw:(\d{1,12}):(\d{1,9}):([op]):([a-f0-9]{32})\z/', $data, $m)) {
            return $this->openPrompt($press, (int) $m[1], (int) $m[2], $m[3], $m[4]);
        }
        if (preg_match('/^kc:(\d{1,12}):(\d{1,12}):([a-f0-9]{32})\z/', $data, $m)) {
            return $this->answerWithDraft($press, (int) $m[1], (int) $m[2], $m[3]);
        }

        return [false, 'Geçersiz düğme.'];
    }

    /**
     * Mesaj bir karar mesajına (ya da isteme) "yanıtla" ile yazıldı. Dönüş: sohbete yazılacak html, ya da null (bu
     * mesaj bir karara bağlı değil: çağıran normal akışa devam eder).
     */
    public function handleReply(TelegramPress $press, int $replyTo, string $text): ?string
    {
        $map = TelegramMessage::with('todo.project', 'todo.portal')->where('chat_id', $press->chatId)->where('message_id', $replyTo)->first();
        if (! $map || ! $map->todo) {
            return null;
        }
        $todo = $map->todo;
        if ((int) $todo->decision_version !== $map->decision_version || $todo->status !== 'decision') {
            return '⚠️ Bu soru yenilendi ya da artık karar beklemiyor; son gelen mesaja yanıt verin.';
        }
        $red = $this->refusal($press, $todo, $map->audience);
        if ($red !== null) {
            return '⚠️ '.$red;
        }
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > self::MAX_ANSWER) {
            return '⚠️ Cevap boş olamaz ve en çok '.self::MAX_ANSWER.' harf olur.';
        }

        [$ok, $msg] = $this->answerLocked($press, $todo, $map->audience, $text, $map->decision_version, $this->author($press, $todo, $map->audience));
        if (! $ok) {
            return '⚠️ '.e($msg);
        }

        return $this->afterAnswer($press, $todo, $map->audience, $text, $map->decision_version);
    }

    /** Serbest metinden açılabilecek kararlar: seçili portalın portala yönelen, cevap bekleyen kararları (en çok 3). */
    public function choiceButtons(TelegramPress $press, TelegramDraft $draft): array
    {
        // Görselleri bu sohbete eksiksiz gitmeyen soru için de düğme yok (görülmeyen görsel cevaplanmaz)
        $todos = Todo::where('portal_id', $draft->portal_id)->where('status', 'decision')->whereNull('decision_answer')
            ->orderByDesc('decision_requested_at')->limit(3)->get()
            ->filter(fn (Todo $t) => DecisionService::target($t) === DecisionService::TARGET_PORTAL && $this->imagesSeen($press, $t));

        return $todos->map(fn (Todo $t) => [[
            'text' => '↩️ #'.$t->id.' kararına cevap: '.Str::limit(strip_tags((string) $t->title), 40),
            'callback_data' => self::CHOICE.":{$draft->id}:{$t->id}:".$this->sign("kc:{$draft->id}:{$t->id}:{$t->decision_version}:{$press->chatId}:{$press->fromId}", $t),
        ]])->values()->all();
    }

    // ── İç akış ──────────────────────────────────────────────────────────────

    private function openPrompt(TelegramPress $press, int $id, int $version, string $audience, string $sig): array
    {
        $todo = Todo::with('project', 'portal')->find($id);
        if (! $todo || ! hash_equals($this->sign("kw:{$id}:{$version}:{$audience}", $todo), $sig)) {
            return [false, 'Geçersiz düğme.'];
        }
        if ((int) $todo->decision_version !== $version || $todo->status !== 'decision' || $todo->decision_answer !== null) {
            return [false, 'Bu soru yenilendi ya da cevaplandı.'];
        }
        $red = $this->refusal($press, $todo, $audience);
        if ($red !== null) {
            return [false, $red];
        }
        $token = (string) config('services.telegram.bot_token');
        $html = "✏️ <b>#{$todo->id} için cevabınızı yazın</b>\n".e(Str::limit((string) $todo->title, 80))
            ."\n\nBu mesaja <b>yanıt</b> olarak yazın (ör. \"2. sahnenin ışığını aç, 4'ü yeniden çiz\"). Vazgeçerseniz bir şey yazmayın.";
        $mid = $this->api->sendMessageId($token, $press->chatId, $html, ['force_reply' => true, 'input_field_placeholder' => 'Cevabınız…']);
        if ($mid !== null) {
            TelegramMessage::updateOrCreate(['chat_id' => $press->chatId, 'message_id' => $mid], [
                'todo_id' => $todo->id, 'decision_version' => $version, 'audience' => $audience,
                'purpose' => TelegramMessage::PROMPT, 'images_ok' => true,
            ]);
        }

        return [false, '✏️ Cevabınızı yazın.'];
    }

    private function answerWithDraft(TelegramPress $press, int $draftId, int $todoId, string $sig): array
    {
        $todo = Todo::with('project', 'portal')->find($todoId);
        $draft = TelegramDraft::find($draftId);
        // İmza sorunun sürümünü de kapsar: soru yeniden sorulduysa eski seçim cevap yazmaz
        if (! $todo || ! $draft || ! hash_equals($this->sign("kc:{$draftId}:{$todoId}:{$todo->decision_version}:{$press->chatId}:{$press->fromId}", $todo), $sig)
            || $draft->chat_id !== $press->chatId || (string) $draft->tg_user_id !== $press->fromId
            || (int) $draft->portal_id !== (int) $todo->portal_id) {
            return [false, 'Geçersiz düğme ya da soru yenilendi.'];
        }
        if ($todo->status !== 'decision' || $todo->decision_answer !== null) {
            return [false, 'Bu karar artık cevap beklemiyor.'];
        }
        $red = $this->refusal($press, $todo, 'p');
        if ($red !== null) {
            return [false, $red];
        }

        if (mb_strlen((string) $draft->body) > self::MAX_ANSWER) {
            return [false, 'Cevap en çok '.self::MAX_ANSWER.' harf olur; kısaltıp yeniden yazın.'];
        }
        $version = (int) $todo->decision_version;
        // Taslak tüketimi ve cevap AYNI işlemde (kilit sırası bağ → taslak → iş); cevap yazılamazsa taslak açık kalır
        [$ok, $msg] = $this->answerLocked($press, $todo, 'p', (string) $draft->body, $version, $this->author($press, $todo, 'p'),
            check: function () use ($draftId) {
                $d = TelegramDraft::query()->lockForUpdate()->find($draftId);

                return $d && $d->status === TelegramDraft::PENDING && $d->expires_at->isFuture() ? null : 'Bu mesaj zaten kullanıldı ya da süresi doldu.';
            },
            commit: fn () => TelegramDraft::whereKey($draftId)->update(['status' => 'answered']));
        if (! $ok) {
            return [false, Str::limit($msg, 180)];
        }
        $html = $this->afterAnswer($press, $todo, 'p', (string) $draft->body, $version);
        rescue(fn () => $this->api->sendMessage((string) config('services.telegram.bot_token'), $press->chatId, $html), report: false);

        return [true, '✅ Cevap kaydedildi.'];
    }

    /** Ortak ret nedeni: kişi bağı/hedef ve görsellerin bu alıcıya eksiksiz gitmesi. */
    private function refusal(TelegramPress $press, Todo $todo, string $audience): ?string
    {
        if (! app(DecisionTelegram::class)->canAnswer($todo, $audience, $press)) {
            return 'Bu soru size ait değil.';
        }
        if (! $this->imagesSeen($press, $todo)) {
            return 'Görseller bu sohbete eksiksiz gelmediği için yazılı cevap kabul edilmez; panelden ya da portaldan cevaplayın.';
        }

        return null;
    }

    /** Görselsiz soru ya da bu sürümün görselleri bu sohbete eksiksiz gitmiş. */
    private function imagesSeen(TelegramPress $press, Todo $todo): bool
    {
        return count((array) ($todo->decision_images ?? [])) === 0
            || TelegramMessage::where('chat_id', $press->chatId)->where('todo_id', $todo->id)
                ->where('decision_version', (int) $todo->decision_version)->where('purpose', TelegramMessage::QUESTION)
                ->where('images_ok', true)->exists();
    }

    public function author(TelegramPress $press, Todo $todo, string $audience, bool $written = true): string
    {
        $portal = $audience === DecisionTelegram::PORTAL ? $todo->portal : null;

        return ($portal ? 'Telegram · '.Str::limit($portal->name ?: 'portal', 40) : 'Telegram · sahip').' · '.$press->label().($written ? ' (yazılı)' : '');
    }

    /**
     * Kilitli cevap — Telegram'dan gelen her karar cevabı (düğme, yanıt, serbest metin) buradan geçer (Astra, 05.11.2026).
     * Bağ satırı (portal ya da sahibin bildirim ayarı) kilitlenir ve kişi bağı kilit altında yeniden denetlenir; sonra
     * DecisionService (iş satırı). Kilit sırası bağ → iş: portal silme ile aynı. Bağ arada kaldırıldıysa cevap yazılmaz.
     * `$check` aynı işlemde ek koşul (ret metni ya da null), `$commit` cevap yazıldıktan sonra aynı işlemde ek yazma.
     * Telegram çağrısı YOK (işlemden sonra çağıranın işi). Dönüş: [yazıldı mı, kısa metin (düz)].
     */
    public function answerLocked(TelegramPress $press, Todo $todo, string $audience, string $text, int $version, string $author,
        ?\Closure $check = null, ?\Closure $commit = null): array
    {
        return DB::transaction(function () use ($press, $todo, $audience, $text, $version, $author, $check, $commit) {
            if ($audience === DecisionTelegram::PORTAL) {
                $portal = $todo->portal_id ? ClientPortal::query()->whereKey($todo->portal_id)->lockForUpdate()->first() : null;
                if (! $portal || ! $this->identity->isPortalPerson($portal, $press)) {
                    return [false, 'Bu soru size ait değil.'];
                }
            } else {
                // Kullanıcı ve bildirim ayarı satırları kilitli okunur ve DOĞRUDAN o değerlerle denetlenir (kilitsiz yeniden
                // okuma işlemin eski anlık görüntüsünü görebilirdi; Astra, 05.11.2026)
                $ownerId = $todo->project?->effectiveOwner()?->id;
                $owner = $ownerId ? \App\Models\User::query()->whereKey($ownerId)->lockForUpdate()->first() : null;
                $settings = $owner ? UserNotificationSetting::query()->where('user_id', $owner->id)->lockForUpdate()->first() : null;
                if (! $owner || ! $this->identity->ownerMatches($owner, $settings, $press)) {
                    return [false, 'Bu soru size ait değil.'];
                }
            }
            if ($check && ($red = $check()) !== null) {
                return [false, $red];
            }
            [$ok, , $msg] = $this->decisions->answer($todo, $text, $author, $version, (int) $press->fromId,
                $audience === DecisionTelegram::PORTAL ? DecisionService::TARGET_PORTAL : DecisionService::TARGET_OWNER);
            if ($ok && $commit) {
                $commit();
            }

            return [$ok, $msg];
        });
    }

    /** Cevap yazıldıktan SONRA (işlem dışında): sorunun düğmeleri kalkar, sahibe haber, onay metni (html). */
    private function afterAnswer(TelegramPress $press, Todo $todo, string $audience, string $text, int $version): string
    {
        $portal = $audience === DecisionTelegram::PORTAL ? $todo->portal : null;
        // Bu sürümün bu sohbetteki soru mesajlarından düğmeler kalksın (eski düğmeyle ikinci cevap denenmesin)
        $token = (string) config('services.telegram.bot_token');
        TelegramMessage::where('chat_id', $press->chatId)->where('todo_id', $todo->id)->where('decision_version', $version)
            ->where('purpose', TelegramMessage::QUESTION)->pluck('message_id')
            ->each(fn ($mid) => rescue(fn () => $this->api->removeInlineKeyboard($token, $press->chatId, (int) $mid), report: false));
        if ($portal && $todo->project) {
            app(DecisionTelegram::class)->informOwnerOfPortalAnswer($todo->project, $todo, $portal, $text);
        }

        return '✅ <b>Karar kaydedildi</b> (#'.$todo->id.")\n💬 ".e(Str::limit($text, 500))."\nRunner sırası gelince iş kaldığı yerden sürecek.";
    }

    /** İmza sorunun içeriğine bağlıdır (soru, seçenek, hedef, görseller): içerik değişince eski düğme geçersiz. */
    private function sign(string $what, Todo $todo): string
    {
        return substr(hash_hmac('sha256', $what.':'.DecisionTelegram::contentHash($todo), (string) config('app.key')), 0, 32);
    }
}
