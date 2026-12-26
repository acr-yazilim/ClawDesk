<?php

namespace App\Models;

use App\Models\Concerns\HasTelegramLinkCode;
use Illuminate\Database\Eloquent\Model;

/**
 * Kullanıcıya ait bildirim ayarları (Telegram + runner bekçisi).
 *
 * - `telegram_chat_id` yalnız kod akışıyla (bağlama kodu) yazılır; kullanıcı
 *   elle sohbet kimliği giremez.
 * - `telegram_bot_token` (kendi botu) APP_KEY ile ŞİFRELİ saklanır ve hiçbir
 *   yanıtta dönmez.
 */
class UserNotificationSetting extends Model
{
    use HasTelegramLinkCode;

    /** Bağlama kodunun ömrü (dakika) — trait'teki değerle aynı */
    public const LINK_CODE_TTL_MINUTES = 15;

    public static function linkCodePrefix(): string
    {
        return 'lnk';
    }

    public const SILENT_MINUTES_MIN = 5;

    public const SILENT_MINUTES_MAX = 240;

    protected $fillable = [
        'user_id',
        'runner_watch_enabled',
        'runner_silent_minutes',
    ];

    protected $hidden = [
        'telegram_bot_token',
        'telegram_user_id',
        'link_code',
    ];

    protected $casts = [
        'telegram_bot_token' => 'encrypted',
        'link_code_expires_at' => 'datetime',
        'runner_watch_enabled' => 'boolean',
        'runner_silent_minutes' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Kendi botu var mı? Şifreli değer ÇÖZÜLMEDEN ham sütuna bakılır: APP_KEY
     * değişirse (daha önce oldu) çözme hata verir; bu soru yine de cevaplanır.
     */
    public function usesOwnBot(): bool
    {
        return ! empty($this->getAttributes()['telegram_bot_token'] ?? null);
    }

    /** Çözülmüş token; çözülemezse (APP_KEY değişti) null. */
    public function ownBotToken(): ?string
    {
        if (! $this->usesOwnBot()) {
            return null;
        }

        try {
            return $this->telegram_bot_token;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Telegram bağlantısını tamamen kaldırır (kendi botu dahil). */
    public function unlinkTelegram(): void
    {
        $this->forceFill([
            'telegram_chat_id' => null,
            'telegram_user_id' => null,
            'telegram_bot_token' => null,
            'telegram_bot_username' => null,
            'link_code' => null,
            'link_code_expires_at' => null,
        ])->save();
    }
}
