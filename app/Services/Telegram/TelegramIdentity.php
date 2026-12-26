<?php

namespace App\Services\Telegram;

use App\Models\ClientPortal;
use App\Models\User;

/**
 * Telegram'dan gelen YAZMA isteğine (düğme, ileride komut) kimin yetkili olduğu — TEK YER (04.11.2026).
 *
 * Kural: yalnız doğrulanmış özel sohbet. Sohbeti bağlayan kişi (`telegram_user_id`) basar; grup ve kanal basamaz.
 *   • Sahip: kendi Telegram'ını platform botuna bağlamış ve hesabı açık kullanıcı. Yönetici yedek sohbeti
 *     (TELEGRAM_ADMIN_CHAT_ID) ve kendi botu yalnız bildirim taşır, yazma yetkisi vermez.
 *   • Portal: portalı bağlayan kişi (Aydın, 04.11.2026: "her portal için ayrı telegram hesabı olacak").
 */
class TelegramIdentity
{
    public function isOwner(?User $owner, TelegramPress $press): bool
    {
        return $owner !== null && $this->ownerMatches($owner, $owner->notificationSettings()->first(), $press);
    }

    /**
     * Sahip kuralı, verilen (ör. kilitli) kayıtlarla: hesap açık, kendi Telegram'ını platform botuna bağlamış, özel
     * sohbet, basan kişi bağlayan kişi. Kilitli yolda (DecisionReplies::answerLocked) satırlar YENİDEN okunmaz.
     */
    public function ownerMatches(User $owner, ?\App\Models\UserNotificationSetting $s, TelegramPress $press): bool
    {
        return $owner->is_active && $press->isPrivateSelf()
            && $s !== null && $s->isLinked() && ! $s->usesOwnBot()
            && (string) $s->telegram_chat_id === $press->chatId
            && $s->telegram_user_id !== null && (string) $s->telegram_user_id === $press->fromId;
    }

    public function isPortalPerson(?ClientPortal $portal, TelegramPress $press): bool
    {
        return $portal !== null && $portal->is_active && $press->isPrivateSelf()
            && (string) $portal->telegram_chat_id === $press->chatId
            && $portal->telegram_user_id !== null && (string) $portal->telegram_user_id === $press->fromId;
    }
}
