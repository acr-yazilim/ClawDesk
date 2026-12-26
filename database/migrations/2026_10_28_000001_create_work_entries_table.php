<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * İş süresi ve Telegram'dan karar (28.10.2026, Aydın onayı) — docs/IS-SURESI.md. Eklemeli:
 *
 * work_entries — sayılan çalışma süresinin DEĞİŞMEZ kaydı. Runner bir denemeyi başarıyla bırakınca (ya da iş
 *                bitmişken yalnız bırakma bildirimi kaybolunca) bir satır yazılır. Proje, portal, başlık ve ay
 *                dondurulur: iş ya da portal sonradan silinse bile geçmiş ay toplamı değişmez. Ay sınırını aşan
 *                çalışma iki satıra bölünür (İstanbul saati).
 * todos.decision_version — her yeni karar sorusunda artar; Telegram düğmesi bu sürüme bağlıdır (yeniden sorulan
 *                soruda eski düğmeler geçersizdir).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('work_entries')) {
            Schema::create('work_entries', function (Blueprint $t) {
                $t->id();
                $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                // Portal silinse de kayıt portalına bağlı kalır: yabancı anahtar YOK (bilerek)
                $t->unsignedBigInteger('portal_id')->nullable();
                $t->foreignId('todo_id')->nullable()->constrained('todos')->nullOnDelete();
                $t->foreignId('todo_attempt_id')->nullable()->constrained('todo_attempts')->nullOnDelete();
                $t->string('title', 255);
                $t->char('period', 7);              // YYYY-MM, Europe/Istanbul
                $t->timestamp('started_at')->nullable();
                $t->timestamp('ended_at')->nullable();
                $t->unsignedInteger('seconds');
                $t->string('source', 16);           // released | last_signal
                $t->timestamps();

                $t->unique(['todo_attempt_id', 'period']);
                $t->index(['project_id', 'period']);
                $t->index(['portal_id', 'period']);
                $t->index('todo_id');
            });
        }

        if (! Schema::hasColumn('todos', 'decision_version')) {
            Schema::table('todos', function (Blueprint $t) {
                $t->unsignedInteger('decision_version')->default(0)->after('decision_answered_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('todos', 'decision_version')) {
            Schema::table('todos', function (Blueprint $t) {
                $t->dropColumn('decision_version');
            });
        }
        Schema::dropIfExists('work_entries');
    }
};
