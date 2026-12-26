<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserNotificationSetting;
use App\Services\RunnerPresence;
use App\Services\TelegramApi;
use App\Services\UserNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Kullanıcının KENDİ bildirim ayarları ve runner durumu (/api/admin/me/*).
 *
 * Telegram bağlama iki yoldan yapılır; ikisinde de sohbet kimliği ELLE
 * yazılamaz, tek kullanımlık kodla kanıtlanır:
 *   1) Platform botu: kod → t.me/<platform_bot>?start=<kod> → webhook bağlar.
 *   2) Kendi botu: token girilir (şifreli saklanır, geri dönmez) → kod
 *      kullanıcının botuna gönderilir → "Doğrula" ile getUpdates'ten okunur.
 */
class NotificationSettingsController extends Controller
{
    public function __construct(private TelegramApi $telegram) {}

    private function user(): User
    {
        return Auth::guard('web')->user();
    }

    private function settings(): UserNotificationSetting
    {
        $user = $this->user();

        return $user->notificationSettings()->firstOrCreate(['user_id' => $user->id], [
            'runner_watch_enabled' => true,
            'runner_silent_minutes' => 15,
        ]);
    }

    public function show(RunnerPresence $presence): JsonResponse
    {
        $user = $this->user();
        $s = $user->notificationSettingsOrDefault();

        return response()->json($this->payload($user, $s, $presence));
    }

    public function update(Request $request, RunnerPresence $presence): JsonResponse
    {
        $data = $request->validate([
            'runner_watch_enabled' => 'sometimes|boolean',
            'runner_silent_minutes' => 'sometimes|integer|min:'.UserNotificationSetting::SILENT_MINUTES_MIN
                .'|max:'.UserNotificationSetting::SILENT_MINUTES_MAX,
        ]);

        $s = $this->settings();
        $s->fill($data)->save();

        return response()->json($this->payload($this->user(), $s, $presence));
    }

    /** Platform botuyla bağlama kodu. */
    public function linkPlatform(): JsonResponse
    {
        $username = config('services.telegram.bot_username');
        if (! config('services.telegram.bot_token') || ! $username) {
            return response()->json(['message' => 'Platform Telegram botu henüz yapılandırılmamış.'], 409);
        }

        $s = $this->settings();
        // Platform moduna geçiş: varsa kendi bot bilgisi ve eski bağ silinir
        $s->unlinkTelegram();
        $code = $s->issueLinkCode();

        return response()->json([
            'mode' => 'platform',
            'bot_username' => $username,
            'deep_link' => "https://t.me/{$username}?start={$code}",
            'expires_at' => $s->link_code_expires_at->toIso8601String(),
        ]);
    }

    /** Kendi botunu kaydet (token doğrulanır) ve bağlama kodu üret. */
    public function saveOwnBot(Request $request): JsonResponse
    {
        $data = $request->validate(['bot_token' => 'required|string|max:120']);
        $token = trim($data['bot_token']);

        if (! TelegramApi::validToken($token)) {
            return response()->json(['message' => 'Bot token biçimi geçersiz. BotFather\'ın verdiği token\'ı olduğu gibi yapıştırın.'], 422);
        }

        $me = $this->telegram->getMe($token);
        if (! $me || empty($me['is_bot']) || empty($me['username'])) {
            return response()->json(['message' => 'Telegram bu token\'ı tanımadı. Token\'ı kontrol edin.'], 422);
        }

        $s = $this->settings();
        $s->unlinkTelegram();
        $s->forceFill([
            'telegram_bot_token' => $token,
            'telegram_bot_username' => (string) $me['username'],
        ])->save();
        $code = $s->issueLinkCode();

        return response()->json([
            'mode' => 'own',
            'bot_username' => $s->telegram_bot_username,
            'deep_link' => "https://t.me/{$s->telegram_bot_username}?start={$code}",
            'expires_at' => $s->link_code_expires_at->toIso8601String(),
        ]);
    }

    /** Kendi botuna gönderilen kodu getUpdates'ten bulur ve sohbeti bağlar. */
    public function verifyOwnBot(RunnerPresence $presence): JsonResponse
    {
        $s = $this->settings();
        if (! $s->usesOwnBot() || ! $s->link_code) {
            return response()->json(['message' => 'Önce botunuzu kaydedin.'], 422);
        }
        if (! $s->linkCodeMatches($s->link_code)) {
            return response()->json(['message' => 'Kodun süresi doldu. Botunuzu yeniden kaydedip yeni kod alın.'], 422);
        }

        $updates = $this->telegram->getUpdates((string) $s->ownBotToken());
        if ($updates === null) {
            return response()->json([
                'message' => 'Botunuzun mesajları okunamadı. Botta bir webhook tanımlıysa kaldırın ya da bu iş için ayrı bir bot açın.',
            ], 422);
        }

        $found = $this->findCodeChat($updates, $s->link_code);
        if ($found === null) {
            return response()->json([
                'message' => 'Kod botunuzda bulunamadı. Bağlantıya tıklayıp "Başlat"a bastığınızdan emin olun, sonra tekrar deneyin.',
            ], 422);
        }

        [$chatId, $telegramUserId] = $found;
        // Telegram çağrısı sürerken kod tüketilmiş, bağ kaldırılmış ya da bot değişmiş olabilir: kilit altında yeniden denetle
        $bound = UserNotificationSetting::bindWithLinkCode((string) $s->link_code, $chatId, $telegramUserId,
            fn (UserNotificationSetting $row) => $row->id === $s->id && $row->usesOwnBot());
        if (! $bound) {
            return response()->json(['message' => 'Kodun süresi doldu ya da bağlantı değişti. Yeni kod alıp tekrar deneyin.'], 422);
        }
        $s = $bound;
        $this->telegram->sendMessage((string) $s->ownBotToken(), $chatId, '✅ ACR-Claw bildirimleri bu sohbete bağlandı.');

        return response()->json($this->payload($this->user(), $s->fresh(), $presence));
    }

    public function unlink(RunnerPresence $presence): JsonResponse
    {
        $s = $this->settings();
        $s->unlinkTelegram();

        return response()->json($this->payload($this->user(), $s->fresh(), $presence));
    }

    public function test(UserNotifier $notifier): JsonResponse
    {
        $user = $this->user();
        $s = $user->notificationSettings;
        if (! $s || ! $s->isLinked()) {
            return response()->json(['message' => 'Önce Telegram\'ı bağlayın.'], 422);
        }

        $sent = $notifier->notifyUser($user, '🔔 <b>Deneme</b> — ACR-Claw bildirimleri çalışıyor.');

        return $sent
            ? response()->json(['sent' => true])
            : response()->json(['message' => 'Mesaj gönderilemedi. Botu engellemediğinizden emin olun.'], 502);
    }

    /**
     * getUpdates sonucunda "/start <kod>" ya da yalnız "<kod>" yazılan sohbet: [sohbet, kişi]. Yalnız özel sohbet ve
     * kişi sohbetin kendisi (platform botundaki kuralla aynı; grup bağlanamaz, 04.11.2026).
     */
    private function findCodeChat(array $updates, string $code): ?array
    {
        foreach (array_reverse($updates) as $u) {
            $msg = $u['message'] ?? $u['edited_message'] ?? null;
            if (! is_array($msg)) {
                continue;
            }
            $text = trim((string) ($msg['text'] ?? ''));
            if ($text === $code || $text === "/start {$code}") {
                $press = \App\Services\Telegram\TelegramPress::fromMessage($msg);

                return $press->isPrivateSelf() ? [$press->chatId, $press->fromId] : null;
            }
        }

        return null;
    }

    private function payload(User $user, UserNotificationSetting $s, RunnerPresence $presence): array
    {
        $mode = $s->usesOwnBot() ? 'own' : ($s->isLinked() ? 'platform' : null);

        return [
            'telegram' => [
                'linked' => $s->isLinked(),
                'mode' => $mode,
                'bot_username' => $s->usesOwnBot()
                    ? $s->telegram_bot_username
                    : config('services.telegram.bot_username'),
                'platform_available' => (bool) (config('services.telegram.bot_token') && config('services.telegram.bot_username')),
                'awaiting_code' => ! $s->isLinked() && $s->link_code_expires_at && $s->link_code_expires_at->isFuture(),
                // Bağlı sohbeti olmayan yönetici platform yönetici sohbetinden alır
                'admin_fallback' => ! $s->isLinked() && $user->isAdmin() && (bool) config('services.telegram.admin_chat_id'),
            ],
            'runner_watch' => [
                'enabled' => (bool) $s->runner_watch_enabled,
                'silent_minutes' => (int) $s->runner_silent_minutes,
                'min_minutes' => UserNotificationSetting::SILENT_MINUTES_MIN,
                'max_minutes' => UserNotificationSetting::SILENT_MINUTES_MAX,
            ],
            'runner' => $presence->status($user),
        ];
    }
}
