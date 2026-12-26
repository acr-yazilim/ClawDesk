<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ClientPortal;
use App\Models\UserNotificationSetting;
use App\Services\Decisions\DecisionReplies;
use App\Services\Decisions\DecisionTelegram;
use App\Services\Estimates\EstimateTelegram;
use App\Services\ScheduledTasks\ScheduledRunActions;
use App\Services\Telegram\TelegramCommands;
use App\Services\Telegram\TelegramPress;
use App\Services\TelegramApi;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Platform botunun webhook'u (docs/IS-SURESI.md bölüm 5 "Güvenlik").
 *
 * Tek kapı (04.11.2026): webhook sırrı (TELEGRAM_WEBHOOK_SECRET) tanımsızsa 503, başlık yanlışsa 403. İkisinde de
 * hiçbir güncelleme işlenmez: bağlama, düğme, hiçbir şey. Sırrı Telegram'a setWebhook(secret_token) ile verilen
 * değer doğrular; sır yoksa güncellemenin Telegram'dan geldiği kanıtlanamaz.
 */
class TelegramWebhookController extends Controller
{
    public function handle(Request $request): Response
    {
        $secret = (string) config('services.telegram.webhook_secret');
        if ($secret === '') {
            return response('webhook secret not configured', 503);
        }
        $provided = $request->header('X-Telegram-Bot-Api-Secret-Token', '');
        if (! is_string($provided) || ! hash_equals($secret, $provided)) {
            return response('forbidden', 403);
        }

        $botToken = (string) config('services.telegram.bot_token');
        if ($botToken === '') {
            return response('no token');
        }

        $update = $request->json()->all();

        // Aynı güncelleme iki kez işlenmez (Telegram yanıt alamazsa yeniden gönderir; iki düğüm ortak önbellek). İki
        // aşama: önce "işleniyor" (10 dk), bitince "tamam" (2 gün). İşlem hatayla biterse kayıt silinir ve Telegram'ın
        // yeniden gönderdiği güncelleme yeniden işlenir (Astra, 04.11.2026).
        $updateId = $update['update_id'] ?? null;
        $key = (is_int($updateId) || (is_string($updateId) && ctype_digit($updateId))) ? 'telegram-update:'.$updateId : null;
        if ($key !== null && ! Cache::add($key, 'isleniyor', now()->addMinutes(10))) {
            // Bitmiş güncelleme: 200. Hâlâ işleniyorsa (ya da işleyen süreç çöktüyse) 503: Telegram sonra yeniden dener;
            // 10 dakika sonra "işleniyor" kaydı düşer ve güncelleme yeniden işlenir (kaybolmaz).
            return Cache::get($key) === 'tamam' ? response('ok') : response('processing', 503);
        }
        try {
            $res = $this->process($update, $botToken);
        } catch (\Throwable $e) {
            if ($key !== null) {
                Cache::forget($key);
            }
            throw $e;
        }
        if ($key !== null) {
            Cache::put($key, 'tamam', now()->addDays(2));
        }

        return $res;
    }

    private function process(array $update, string $botToken): Response
    {

        // Düğme basışı (inline keyboard) — mesaj akışına KARIŞMAZ: yanıt düğmenin
        // kısa bildirimidir, sohbete "Merhaba" mesajı gitmez.
        if (isset($update['callback_query']) && is_array($update['callback_query'])) {
            $press = TelegramPress::fromCallback($update['callback_query']);
            if ($press->fromId !== '' && $this->limited($press)) {
                // Kişi başına sınır bütün düğmeleri kapsar
                $id = (string) ($update['callback_query']['id'] ?? '');
                $id !== '' && app(TelegramApi::class)->answerCallbackQuery($botToken, $id, 'Çok hızlı; biraz sonra yeniden deneyin.');

                return response('ok');
            }
            $this->handleCallback($update['callback_query'], $botToken);

            return response('ok');
        }

        $message = $update['message'] ?? null;
        if (! is_array($message)) {
            return response('ok');
        }
        $press = TelegramPress::fromMessage($message);
        if ($press->chatId === '') {
            return response('ok');
        }

        // Bağlama: panelden (kullanıcı, "lnk…") ya da portaldan (müşteri
        // portalı, "plk…") alınan tek kullanımlık kod "/start <kod>" ile gelir.
        // Sohbet kimliği böylece KANITLANIR — hiçbir yerde elle yazılmaz.
        $text = trim((string) ($message['text'] ?? ''));
        if ($press->fromId !== '' && $this->limited($press)) {
            // Kişi başına sınır bağlama (/start) dahil her mesajı kapsar; uyarı dakikada bir kez
            if (RateLimiter::attempts('telegram-kisi:'.$press->fromId) === 31) {
                app(TelegramApi::class)->sendMessage($botToken, $press->chatId, 'Çok hızlı; biraz sonra yeniden deneyin.');
            }

            return response('ok');
        }
        $yanitlanan = $message['reply_to_message']['message_id'] ?? null;
        if (preg_match('/^\/start\s+((?:lnk|plk)[a-z0-9]{21})$/', $text, $m)) {
            $reply = $this->bindByCode($m[1], $press);
        } elseif ($press->isPrivateSelf() && is_int($yanitlanan)
            && ($cevap = app(DecisionReplies::class)->handleReply($press, $yanitlanan, $text)) !== null) {
            // Karar mesajına "yanıtla" ile yazılı cevap (T2); eşleme yoksa normal akışa düşer
            app(TelegramApi::class)->sendMessage($botToken, $press->chatId, $cevap);

            return response('ok');
        } elseif ($press->isPrivateSelf() && ($cevap = app(TelegramCommands::class)->handleMessage($press, $text)) !== null) {
            // Bağlı kişinin komutu (docs/IS-SURESI.md bölüm 5 "Telegram'dan yönetim"); gönderilemezse günlüğe
            if (! app(TelegramApi::class)->sendMessage($botToken, $press->chatId, $cevap[0], $cevap[1])) {
                Log::warning('Telegram komut yanıtı gönderilemedi', ['uzunluk' => mb_strlen($cevap[0])]);
            }

            return response('ok');
        } else {
            $reply = "👋 Merhaba {$press->fromName}!\n\n"
                . "Bildirim almak için ACR-Claw panelinizdeki ya da portal sayfanızdaki "
                . "\"Telegram'ı bağla\" düğmesini kullanın; bağlantı sizi buraya getirip "
                . "sohbeti kendiliğinden bağlar.";
        }

        Http::post("https://api.telegram.org/bot{$botToken}/sendMessage", [
            'chat_id' => $press->chatId,
            'text'    => $reply,
        ]);

        return response('ok');
    }

    /**
     * Düğme basışları. Her düğme kendi imzasını ve basan kişiyi denetler (App\Services\Telegram\TelegramIdentity).
     * Düğme bizim değilse ya da modülü kapalıysa yalnız Telegram'ın beklediği yanıt verilir; hiçbir kayıt değişmez.
     */
    private function handleCallback(array $cb, string $botToken): void
    {
        $api = app(TelegramApi::class);
        $id = (string) ($cb['id'] ?? '');
        $data = (string) ($cb['data'] ?? '');
        $press = TelegramPress::fromCallback($cb);
        $messageId = (int) ($cb['message']['message_id'] ?? 0);

        $ok = false;
        $text = '';
        if ($press->chatId === '' || $press->fromId === '') {
            $text = 'Geçersiz düğme.';
        } elseif (config('zamanli.enabled') && ScheduledRunActions::isOurs($data)) {
            [$ok, $text] = app(ScheduledRunActions::class)->handleTelegramCallback($press, $data, now());
        } elseif (config('mcp_ai.enabled') && \App\Services\Ai\AiProposalService::isOurs($data)) {
            // Yapay zekâ önerisi: Onayla / Reddet (docs/MCP.md)
            [$ok, $text] = app(\App\Services\Ai\AiProposalService::class)->handleTelegramCallback($press, $data, now());
        } elseif (DecisionTelegram::isOurs($data)) {
            // Karar sorusunun seçenek düğmesi (docs/IS-SURESI.md bölüm 5)
            [$ok, $text] = app(DecisionTelegram::class)->handleTelegramCallback($press, $data);
        } elseif (EstimateTelegram::isOurs($data)) {
            // Tavanı aşan süreye sahibin kararı (docs/IS-SURESI.md bölüm 6)
            [$ok, $text] = app(EstimateTelegram::class)->handleTelegramCallback($press, $data);
        } elseif (DecisionReplies::isOurs($data)) {
            // Yazılı cevap: "Yazarak cevapla" istemi (kw:) ve serbest metni karara bağlama (kc:)
            [$ok, $text] = app(DecisionReplies::class)->handleCallback($press, $data);
        } elseif (TelegramCommands::isOurs($data)) {
            // Telegram'dan yönetim: portal seçimi (tp:) ve /yeni önizlemesi (ty:)
            [$ok, $text, $mesaj] = app(TelegramCommands::class)->handleCallback($press, $data);
            if ($mesaj !== null) {
                $api->sendMessage($botToken, $press->chatId, $mesaj);
            }
        }

        if ($id !== '') {
            $api->answerCallbackQuery($botToken, $id, $text);
        }
        if ($ok && $messageId > 0) {
            $api->removeInlineKeyboard($botToken, $press->chatId, $messageId);
        }
    }

    /**
     * Kişi başına sınır: dakikada 30 güncelleme (IP sınırından ayrı; bütün Telegram trafiği aynı IP'lerden gelir).
     * Sayaç atomik artar (hit): eşzamanlı istekler sınırı aşamaz.
     */
    private function limited(TelegramPress $press): bool
    {
        return RateLimiter::hit('telegram-kisi:'.$press->fromId, 60) > 30;
    }

    /**
     * Kodu sahibine göre (kullanıcı ayarı / müşteri portalı) bağlar; yanıt metnini döner. Yalnız özel sohbetten:
     * grup ya da kanal bağlanamaz, bağı kuran kişi kayda geçer (Aydın, 04.11.2026: "her portal için ayrı telegram
     * hesabı olacak").
     */
    private function bindByCode(string $code, TelegramPress $press): string
    {
        if (! $press->isPrivateSelf()) {
            return "⚠️ Bağlantıyı bota özel mesajla açın. Grup ya da kanal sohbeti bağlanamaz.";
        }
        $invalid = "⚠️ Bağlama kodu geçersiz ya da süresi dolmuş. Yeni bağlantı alıp tekrar deneyin.";

        if (str_starts_with($code, UserNotificationSetting::linkCodePrefix())) {
            // Kendi botu modundaki kod platform botundan bağlanmaz
            $bound = UserNotificationSetting::bindWithLinkCode($code, $press->chatId, $press->fromId,
                fn (UserNotificationSetting $s) => ! $s->usesOwnBot());

            return $bound
                ? "✅ ACR-Claw hesabınız bağlandı. Runner ve iş bildirimleri artık bu sohbete gelecek."
                : $invalid;
        }

        $bound = ClientPortal::bindWithLinkCode($code, $press->chatId, $press->fromId,
            fn (ClientPortal $p) => (bool) $p->is_active);

        return $bound
            ? "✅ Portal bildirimleri bu sohbete bağlandı. Talepleriniz ilerledikçe haber vereceğiz."
            : $invalid;
    }
}
