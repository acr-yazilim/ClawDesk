<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Telegram Bot API'sine ince katman — hem platform botu hem kullanıcının kendi
 * botu için. Token URL YOLUNA girdiği için biçimi sıkı doğrulanır (yol
 * enjeksiyonu / başka hosta yönlendirme yok).
 */
class TelegramApi
{
    private const TOKEN_PATTERN = '/^\d{5,16}:[A-Za-z0-9_-]{30,64}$/';

    public static function validToken(?string $token): bool
    {
        return is_string($token) && preg_match(self::TOKEN_PATTERN, $token) === 1;
    }

    /** Dönüş: Telegram 'result' alanı ya da null (geçersiz token / hata). */
    public function getMe(string $token): ?array
    {
        return $this->call($token, 'getMe');
    }

    /** Son güncellemeler (webhook tanımlı botta Telegram 409 döner → null). */
    public function getUpdates(string $token): ?array
    {
        return $this->call($token, 'getUpdates', ['limit' => 100, 'timeout' => 0]);
    }

    /** `$replyMarkup`: Telegram reply_markup nesnesi (ör. inline_keyboard düğmeleri) ya da null. */
    /** sendMessage gibi; gönderilen mesajın kimliğini döndürür (gitmediyse null). Karar eşlemesi için (T2). */
    public function sendMessageId(string $token, string $chatId, string $html, ?array $replyMarkup = null): ?int
    {
        $params = ['chat_id' => $chatId, 'text' => $html, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true];
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }
        $r = $this->call($token, 'sendMessage', $params);
        $id = $r['message_id'] ?? null;

        return is_int($id) && $id > 0 ? $id : null;
    }

    public function sendMessage(string $token, string $chatId, string $html, ?array $replyMarkup = null): bool
    {
        $params = [
            'chat_id' => $chatId,
            'text' => $html,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }

        return $this->call($token, 'sendMessage', $params) !== null;
    }

    /**
     * Görselleri gönderir (karar sorusunun sahne/set görselleri; 04.11.2026). Tek görsel sendPhoto, birden çoğu 10'arlık
     * albüm (sendMediaGroup). Dosya içerikle yüklenir: görselin herkese açık adresi yoktur. Dönüş: hepsi gitti mi.
     *
     * @param  list<array{bytes: string, name: string}>  $photos
     */
    public function sendPhotos(string $token, string $chatId, array $photos): bool
    {
        if (! self::validToken($token) || $photos === []) {
            return false;
        }
        $ok = true;
        foreach (array_chunk(array_values($photos), 10) as $chunk) {
            try {
                $req = Http::timeout(30)->asMultipart();
                if (count($chunk) === 1) {
                    $res = $req->attach('photo', $chunk[0]['bytes'], $chunk[0]['name'])
                        ->post("https://api.telegram.org/bot{$token}/sendPhoto", ['chat_id' => $chatId]);
                } else {
                    $media = [];
                    foreach ($chunk as $i => $p) {
                        $req = $req->attach("f{$i}", $p['bytes'], $p['name']);
                        $media[] = ['type' => 'photo', 'media' => "attach://f{$i}"];
                    }
                    $res = $req->post("https://api.telegram.org/bot{$token}/sendMediaGroup",
                        ['chat_id' => $chatId, 'media' => json_encode($media)]);
                }
                $ok = $ok && $res->successful() && $res->json('ok') === true;
            } catch (\Throwable $e) {
                $ok = false;
            }
        }

        return $ok;
    }

    /** Düğme basışına yanıt (Telegram düğmedeki "yükleniyor"u kapatır; metin kısa bildirim olur). */
    public function answerCallbackQuery(string $token, string $callbackQueryId, string $text = ''): bool
    {
        return $this->call($token, 'answerCallbackQuery', array_filter([
            'callback_query_id' => $callbackQueryId,
            'text' => $text !== '' ? mb_substr($text, 0, 200) : null,
        ], fn ($v) => $v !== null)) !== null;
    }

    /** Mesajın altındaki düğmeleri kaldırır (işlem yapıldıktan sonra tekrar basılmasın). */
    public function removeInlineKeyboard(string $token, string $chatId, int $messageId): bool
    {
        return $this->call($token, 'editMessageReplyMarkup', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reply_markup' => ['inline_keyboard' => []],
        ]) !== null;
    }

    private function call(string $token, string $method, array $params = []): ?array
    {
        if (! self::validToken($token)) {
            return null;
        }

        try {
            $res = Http::timeout(10)->post("https://api.telegram.org/bot{$token}/{$method}", $params);
        } catch (\Throwable $e) {
            return null;
        }

        if (! $res->successful() || $res->json('ok') !== true) {
            return null;
        }

        $result = $res->json('result');

        return is_array($result) ? $result : ($result === true ? [] : null);
    }
}
