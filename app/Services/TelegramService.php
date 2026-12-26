<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramService
{
    protected string $botToken;
    protected string $adminChatId;

    public function __construct()
    {
        // Ayar tanımlı ama boşsa config() null döner; (string) olmadan string özelliğe atama
        // TypeError fırlatır (kayıt akışı bu yüzden 500 veriyordu). Boş değer = bildirim yok.
        $this->botToken = (string) config('services.telegram.bot_token', '');
        $this->adminChatId = (string) config('services.telegram.admin_chat_id', '');
    }

    /**
     * Admin'e Telegram bildirimi gönder
     */
    public function notifyAdmin(string $message): void
    {
        if (empty($this->botToken) || empty($this->adminChatId)) {
            return;
        }

        try {
            Http::post("https://api.telegram.org/bot{$this->botToken}/sendMessage", [
                'chat_id'    => $this->adminChatId,
                'text'       => $message,
                'parse_mode' => 'HTML',
            ]);
        } catch (\Exception $e) {
            Log::warning('Telegram bildirim hatası: ' . $e->getMessage());
        }
    }

    /**
     * Yeni üye bildirimi
     */
    public function notifyNewUser(string $name, string $email): void
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: (string) config('app.name', 'ACR-Claw');
        $message = "🆕 <b>New User Registered</b>\n\n"
            . "👤 <b>Name:</b> {$name}\n"
            . "📧 <b>Email:</b> {$email}\n"
            . "📅 <b>Date:</b> " . now()->format('Y-m-d H:i') . "\n"
            . "🌐 <b>Instance:</b> {$host}";

        $this->notifyAdmin($message);
    }
}
