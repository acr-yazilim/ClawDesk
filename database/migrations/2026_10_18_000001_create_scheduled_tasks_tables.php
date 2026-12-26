<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zamanlı yönetim (18.10.2026) — yalnız YENİ tablolar (additive); var olan
 * tablolara dokunulmaz. Tasarım: docs/ZAMANLI-YONETIM.md.
 *
 * scheduled_tasks      — tanım (kim, hangi proje, ne zaman, ne yapılacak)
 * scheduled_task_runs  — tur kaydı: her tetik bir satır. (görev, planlanan an)
 *                        tekildir → aynı tur iki kez oluşamaz. Telegram teslim
 *                        durumu, hatırlatma tekrarı, "yaptım/ertele" ve runner
 *                        işinin todo bağı burada tutulur.
 *
 * Bütün zamanlar UTC saklanır; görevin saat dilimi yalnız hesaplamada kullanılır.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('scheduled_tasks')) {
            Schema::create('scheduled_tasks', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $t->string('kind', 16); // reminder | job
                $t->string('title', 255);
                $t->text('body')->nullable();
                $t->string('cron', 120)->nullable();      // yinelenen görev
                $t->timestamp('run_at')->nullable();      // tek seferlik görev
                $t->string('timezone', 64)->default('Europe/Istanbul');
                $t->string('priority', 16)->default('medium');
                $t->boolean('read_only')->default(true);  // runner işi: "yalnız rapor"
                $t->boolean('active')->default(true);
                $t->timestamp('next_run_at')->nullable(); // NULL = artık tetiklenmez
                $t->timestamp('last_run_at')->nullable();
                $t->timestamps();

                $t->index(['active', 'next_run_at']);
                $t->index('user_id');
            });
        }

        if (! Schema::hasTable('scheduled_task_runs')) {
            Schema::create('scheduled_task_runs', function (Blueprint $t) {
                $t->id();
                $t->foreignId('scheduled_task_id')->constrained('scheduled_tasks')->cascadeOnDelete();
                $t->timestamp('scheduled_for');
                // reminder: sent | done | skipped_subscription
                // job:      queued | finished | closed | expired | skipped_overlap | skipped_subscription
                $t->string('outcome', 24);
                $t->foreignId('todo_id')->nullable()->constrained('todos')->nullOnDelete();
                $t->timestamp('period_start')->nullable();

                // Telegram teslimi: pending | sent | failed | no_channel
                $t->string('delivery', 16)->nullable();
                $t->unsignedTinyInteger('delivery_attempts')->default(0);
                $t->timestamp('delivered_at')->nullable();

                // Hatırlatma: kaç kez gönderildi, sıradaki gönderim, "yaptım" anı
                $t->unsignedTinyInteger('sent_count')->default(0);
                $t->timestamp('next_remind_at')->nullable();
                $t->boolean('snoozed')->default(false);
                $t->timestamp('acked_at')->nullable();

                // Runner işi: sonuç / atlama mesajı ve "alınmadı" uyarısı
                $t->timestamp('result_notified_at')->nullable();
                $t->timestamp('pickup_alerted_at')->nullable();

                $t->timestamps();

                $t->unique(['scheduled_task_id', 'scheduled_for']);
                $t->index('next_remind_at');
                $t->index(['outcome', 'result_notified_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_task_runs');
        Schema::dropIfExists('scheduled_tasks');
    }
};
