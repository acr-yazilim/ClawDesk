<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Telegram'dan yönetim T1 (04.11.2026, docs/IS-SURESI.md bölüm 5 "Telegram'dan yönetim").
 *
 * - `telegram_contexts`: kişinin (sohbet + Telegram kullanıcısı) seçili portalı. Yetki DEĞİLDİR: her işlemde bağ
 *   yeniden denetlenir (TelegramIdentity). Portal silinince seçim boşalır.
 * - `telegram_drafts`: /yeni önizlemesi. Hedef (proje, portal) önizleme anında dondurulur; Gönder tek seferliktir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_contexts', function (Blueprint $t) {
            $t->id();
            $t->string('chat_id', 32);
            $t->unsignedBigInteger('tg_user_id');
            $t->foreignId('portal_id')->nullable()->constrained('client_portals')->nullOnDelete();
            $t->timestamps();
            $t->unique(['chat_id', 'tg_user_id']);
        });

        Schema::create('telegram_drafts', function (Blueprint $t) {
            $t->id();
            $t->string('chat_id', 32);
            $t->unsignedBigInteger('tg_user_id');
            $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $t->foreignId('portal_id')->constrained('client_portals')->cascadeOnDelete();
            $t->text('body');
            $t->string('status', 10)->default('pending'); // pending | sent | cancelled
            $t->foreignId('todo_id')->nullable()->constrained('todos')->nullOnDelete();
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->index(['chat_id', 'tg_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_drafts');
        Schema::dropIfExists('telegram_contexts');
    }
};
