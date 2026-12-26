<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Telegram'dan yazılı cevap T2 (05.11.2026, docs/IS-SURESI.md bölüm 5 "Telegram'dan yönetim — T2").
 *
 * Gönderilen karar mesajının (ve "yazarak cevapla" isteminin) hangi işe, hangi soru sürümüne ve hangi alıcıya ait
 * olduğu. Telegram'da "yanıtla" ile yazılan metin yalnız bu eşlemeyle bir karara bağlanır; eski sürüm reddedilir.
 * `images_ok`: o sürümün görselleri bu alıcıya eksiksiz gitti mi (gitmediyse yazılı cevap da kabul edilmez).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_messages', function (Blueprint $t) {
            $t->id();
            $t->string('chat_id', 32);
            $t->unsignedBigInteger('message_id');
            $t->foreignId('todo_id')->constrained('todos')->cascadeOnDelete();
            $t->unsignedInteger('decision_version');
            $t->char('audience', 1); // o: sahip, p: portal
            $t->string('purpose', 10); // question | prompt
            $t->boolean('images_ok')->default(true);
            $t->timestamps();
            $t->unique(['chat_id', 'message_id']);
            $t->index(['todo_id', 'decision_version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_messages');
    }
};
