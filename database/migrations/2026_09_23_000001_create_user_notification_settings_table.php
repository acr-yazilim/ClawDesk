<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kullanıcıya ait bildirim ayarları — additive, yeni tablo.
 *
 * 23.09.2026'ya kadar bütün bildirimler tek bir Telegram sohbetine (platform
 * yöneticisi) gidiyordu. Genel kullanım için her kullanıcı KENDİ Telegram'ını
 * bağlar:
 *   - platform botuyla: panelden alınan tek kullanımlık kod botta /start ile
 *     gönderilir, sohbet kimliği webhook'ta kendiliğinden yazılır;
 *   - kendi botuyla (isteğe bağlı): bot token'ı girilir (şifreli saklanır),
 *     kod kullanıcının botuna gönderilir, sunucu getUpdates ile doğrular.
 * Sohbet kimliği ELLE yazılamaz — başkasının sohbetine yönlendirme kapalı.
 *
 * Runner bekçisi de kullanıcı başınadır: açık/kapalı + sessizlik eşiği.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_notification_settings')) {
            return;
        }

        Schema::create('user_notification_settings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();

            // Doğrulanmış sohbet (kod akışıyla bağlanır, elle yazılmaz)
            $t->string('telegram_chat_id', 64)->nullable();
            // Kendi botu (isteğe bağlı) — token model tarafında şifrelenir
            $t->text('telegram_bot_token')->nullable();
            $t->string('telegram_bot_username', 64)->nullable();
            // Tek kullanımlık bağlama kodu
            $t->string('link_code', 32)->nullable()->unique();
            $t->timestamp('link_code_expires_at')->nullable();

            // Runner bekçisi
            $t->boolean('runner_watch_enabled')->default(true);
            $t->unsignedSmallInteger('runner_silent_minutes')->default(15);

            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notification_settings');
    }
};
