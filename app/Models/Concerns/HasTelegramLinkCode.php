<?php

namespace App\Models\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Telegram sohbetini TEK KULLANIMLIK KODLA bağlama (23.09.2026).
 *
 * Sohbet kimliği hiçbir yerde elle yazılmaz: panel/portal kısa ömürlü bir kod
 * üretir, kullanıcı t.me/<bot>?start=<kod> ile botu başlatır, webhook kodu
 * eşleştirip sohbeti bağlar. Böylece bildirimler yalnız kodu gerçekten
 * gönderen sohbete gider (başkasının sohbetine yönlendirme kapalı).
 *
 * Kullanan model: `link_code`, `link_code_expires_at`, `telegram_chat_id`,
 * `telegram_user_id` sütunları + linkCodePrefix().
 *
 * 04.11.2026: bağı kuran KİŞİ de saklanır (`telegram_user_id`); düğmeye yalnız o
 * kişi basar (App\Services\Telegram\TelegramIdentity). Kod kilitli satırda tek
 * seferde tüketilir: aynı kodla gelen iki eşzamanlı istekten yalnız biri bağlar.
 */
trait HasTelegramLinkCode
{
    /** Bağlama kodunun ömrü (dakika) */
    public static int $linkCodeTtlMinutes = 15;

    /** Kodun başındaki tür işareti (webhook kodun kime ait olduğunu buradan anlar). */
    abstract public static function linkCodePrefix(): string;

    /** Webhook'ta tanınan kod biçimi: önek + 21 küçük harf/rakam. */
    public static function linkCodePattern(): string
    {
        return '/^'.static::linkCodePrefix().'[a-z0-9]{21}$/';
    }

    /**
     * Bağlı mı? Bağı kuran kişi de bilinmeli (04.11.2026): kişisi olmayan eski bağ (grup sohbeti) bağlı SAYILMAZ; o
     * sohbete bildirim, düğme ve portal bağlantısı gitmez, yeniden bağlanması gerekir.
     */
    public function isLinked(): bool
    {
        return ! empty($this->telegram_chat_id) && $this->telegram_user_id !== null;
    }

    /** Yeni tek kullanımlık bağlama kodu üretir ve kaydeder. */
    public function issueLinkCode(): string
    {
        // Telegram /start parametresi: [A-Za-z0-9_-], en çok 64 karakter
        $code = static::linkCodePrefix().Str::lower(Str::random(21));
        $this->forceFill([
            'link_code' => $code,
            'link_code_expires_at' => now()->addMinutes(static::$linkCodeTtlMinutes),
        ])->save();

        return $code;
    }

    /** Kod geçerli mi? (süresi dolmamış ve eşleşiyor) */
    public function linkCodeMatches(?string $code): bool
    {
        return $code !== null && $code !== ''
            && is_string($this->link_code)
            && hash_equals($this->link_code, $code)
            && $this->link_code_expires_at
            && $this->link_code_expires_at->isFuture();
    }

    /**
     * Kodu kilitli satırda doğrular, sohbeti ve kişiyi bağlar, kodu tüketir. `$allowed` ek koşuldur (ör. portal açık).
     * Dönüş: bağlanan kayıt ya da null (kod yok, süresi dolmuş, tüketilmiş ya da koşul tutmuyor).
     */
    public static function bindWithLinkCode(string $code, string $chatId, string $telegramUserId, ?\Closure $allowed = null): ?static
    {
        return DB::transaction(function () use ($code, $chatId, $telegramUserId, $allowed) {
            $row = static::query()->where('link_code', $code)->lockForUpdate()->first();
            if (! $row || ! $row->linkCodeMatches($code) || ($allowed && ! $allowed($row))) {
                return null;
            }
            $row->bindChat($chatId, $telegramUserId);

            return $row;
        });
    }

    /**
     * Sohbeti bağlar ve kodu tüketir. Kişi verilmezse ve sohbet kimliği pozitifse (özel sohbet) kişi sohbetin
     * kendisidir; grup/kanal kimliğinde kişi boş kalır ve düğme basamaz.
     */
    public function bindChat(string $chatId, ?string $telegramUserId = null): void
    {
        if ($telegramUserId === null && preg_match('/^[1-9][0-9]{0,15}\z/', $chatId)) {
            $telegramUserId = $chatId;
        }
        $this->forceFill([
            'telegram_chat_id' => $chatId,
            'telegram_user_id' => $telegramUserId,
            'link_code' => null,
            'link_code_expires_at' => null,
        ])->save();
    }
}
