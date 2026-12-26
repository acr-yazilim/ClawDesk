<?php

namespace App\Services;

use App\Models\Project;
use App\Models\User;

/**
 * Bildirimi DOĞRU KİŞİYE götürür — 23.09.2026 genel kullanım düzeni.
 *
 * Kural: bir projeyle ilgili her olay (karar isteği, karar cevabı, runner
 * sessizliği, takılı iş, zamanlı görev) projenin SAHİBİNE gider. Platform
 * yöneticisinin sohbetine yalnız platform olayları (yeni üye, ödeme) ve sahipsiz
 * eski projeler düşer — başka kullanıcıların iş içeriği yöneticiye akmaz.
 *
 * Kullanıcı Telegram'ını bağlamadıysa bildirim GİTMEZ (panelde görünür).
 * Geçiş kolaylığı: bağlı sohbeti olmayan YÖNETİCİ için platform yönetici
 * sohbeti kullanılır (bugünkü uyarılar kesilmesin).
 */
class UserNotifier
{
    /** Kanal türleri: kullanıcının kendi botu · platform botu · yönetici yedeği (platform botu). */
    public const MODE_OWN = 'own';

    public const MODE_PLATFORM = 'platform';

    public const MODE_ADMIN = 'admin';

    public function __construct(private TelegramApi $api) {}

    /**
     * Kullanıcının bildirim kanalı — TEK YER: ['token', 'chat_id', 'mode'] ya da null.
     *
     * Kendi botunun token'ı çözülemiyorsa (APP_KEY değişti) sessizce platform
     * botuna DÜŞÜLMEZ — kullanıcı o sohbette bizim botu hiç başlatmamış olabilir.
     */
    /**
     * Bu kanala YAZAN düğme (karar, onay, erteleme) konur mu? Yalnız kişinin platform botuna bağladığı kendi sohbeti.
     * Kendi botunun basışları bize gelmez; yönetici yedek sohbeti kimse adına yazamaz (04.11.2026). İkisine yalnız
     * panel bağlantısı gider.
     */
    public static function buttonsAllowed(string $mode): bool
    {
        return $mode === self::MODE_PLATFORM;
    }

    public function channelFor(User $user): ?array
    {
        $settings = $user->notificationSettings;

        if ($settings && $settings->isLinked()) {
            $own = $settings->usesOwnBot();
            $token = $own ? (string) $settings->ownBotToken() : (string) config('services.telegram.bot_token');

            return $token === '' ? null : [
                'token' => $token,
                'chat_id' => (string) $settings->telegram_chat_id,
                'mode' => $own ? self::MODE_OWN : self::MODE_PLATFORM,
            ];
        }

        $adminChat = (string) config('services.telegram.admin_chat_id');
        $platformToken = (string) config('services.telegram.bot_token');
        if ($user->isAdmin() && $adminChat !== '' && $platformToken !== '') {
            return ['token' => $platformToken, 'chat_id' => $adminChat, 'mode' => self::MODE_ADMIN];
        }

        return null;
    }

    /**
     * Gönderir. Dönüş: null = kanal yok · true = gönderildi · false = denendi, olmadı.
     * `$markup`, kanal türüne göre düğme üretir: fn(string $mode): ?array.
     */
    public function deliver(User $user, string $html, ?callable $markup = null): ?bool
    {
        $channel = $this->channelFor($user);
        if ($channel === null) {
            return null;
        }

        return $this->api->sendMessage(
            $channel['token'],
            $channel['chat_id'],
            $html,
            $markup ? $markup($channel['mode']) : null
        );
    }

    /** Dönüş: gönderildi mi (bağlı kanal yoksa false). */
    public function notifyUser(User $user, string $html): bool
    {
        return (bool) $this->deliver($user, $html);
    }

    /** Proje sahibine; sahipsiz eski proje → platform işletmecisi. */
    public function notifyProjectOwner(Project $project, string $html): bool
    {
        $owner = $project->effectiveOwner();

        return $owner ? $this->notifyUser($owner, $html) : false;
    }
}
