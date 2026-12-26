<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Oturum süresi (06.11.2026, Aydın onayı) — docs/IS-SURESI.md bölüm 7. Eklemeli.
 *
 * Doğrudan çalışan Claude Code ve Codex oturumlarının süresi de TEK defterde (work_entries) tutulur. Süreyi model
 * yazmaz: kanca olay gönderir (tur başı, ara sinyal, tur sonu), sunucu süreyi olaylardan hesaplar.
 *
 * agent_events  — gelen her olay. Aynı olay ikinci kez gelirse tekillik kısıtı yazmaz (süre artmaz).
 * agent_turns   — bir oturumun bir turu (istem → cevap). Kapanınca süre bir kez work_entries'e yazılır.
 * work_entries  — `agent` (runner | claude_oturum | codex | elle) ve `agent_turn_id`. Eski satırlar runner'dır.
 *                 Elle (geçmiş) kayıt: kanca kurulmadan önceki süre, sahibin onayıyla bir kez; `note` (neden),
 *                 `recorded_by` (kim) ve tekil `manual_key` (aynı kayıt iki kez yazılmaz).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('agent_turns')) {
            Schema::create('agent_turns', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $t->string('agent', 16);            // claude_oturum | codex
                $t->string('session_id', 100);
                $t->string('turn_id', 100);
                $t->string('status', 12)->default('open'); // open | closed | uncertain
                $t->string('closed_by', 16)->nullable();   // stop | session_end | next_turn | sweep
                $t->timestamp('started_at')->nullable();
                $t->timestamp('last_event_at')->nullable();
                $t->timestamp('ended_at')->nullable();
                $t->unsignedInteger('active_seconds')->default(0);
                $t->unsignedInteger('idle_seconds')->default(0);
                $t->unsignedInteger('event_count')->default(0);
                $t->json('segments')->nullable();    // çalışılan aralıklar [[başlangıç, bitiş], …] (UNIX saniye)
                $t->timestamps();

                $t->unique(['user_id', 'agent', 'session_id', 'turn_id']);
                $t->index(['status', 'last_event_at']);
                $t->index(['project_id', 'status', 'started_at']);
            });
        }

        if (! Schema::hasTable('agent_events')) {
            Schema::create('agent_events', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $t->unsignedBigInteger('ai_key_id')->nullable();
                $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $t->foreignId('agent_turn_id')->nullable()->constrained('agent_turns')->nullOnDelete();
                $t->string('agent', 16);
                $t->string('session_id', 100);
                $t->string('turn_id', 100)->nullable();
                $t->string('event_id', 100);
                $t->string('kind', 16);             // turn_start | activity | turn_end | session_end
                $t->timestamp('occurred_at');
                $t->string('effect', 12);           // applied | late | rejected
                $t->timestamps();

                $t->unique(['user_id', 'agent', 'session_id', 'event_id']);
                $t->index(['agent_turn_id', 'effect']);   // kapanış hesabı: turun uygulanan olayları
            });
        }

        Schema::table('work_entries', function (Blueprint $t) {
            if (! Schema::hasColumn('work_entries', 'agent')) {
                $t->string('agent', 16)->default('runner')->after('source');
                $t->foreignId('agent_turn_id')->nullable()->after('todo_attempt_id')->constrained('agent_turns')->nullOnDelete();
                $t->string('note', 500)->nullable()->after('title');
                $t->string('recorded_by', 120)->nullable()->after('note');
                $t->string('manual_key', 64)->nullable()->unique()->after('recorded_by');
                $t->unique(['agent_turn_id', 'period']);
                $t->index(['project_id', 'agent', 'period']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('work_entries', function (Blueprint $t) {
            if (Schema::hasColumn('work_entries', 'agent')) {
                $t->dropForeign(['agent_turn_id']);
                $t->dropUnique(['agent_turn_id', 'period']);
                $t->dropIndex(['project_id', 'agent', 'period']);
                $t->dropUnique(['manual_key']);
                $t->dropColumn(['agent', 'agent_turn_id', 'note', 'recorded_by', 'manual_key']);
            }
        });
        Schema::dropIfExists('agent_events');
        Schema::dropIfExists('agent_turns');
    }
};
