<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Atomik iş alma / iş kirası (19.10.2026) — docs/IS-KIRASI.md. Eklemeli:
 *
 * runners        — projeyi sunan runner'lar (runner'ın kendi ürettiği rastgele kimlik;
 *                  makine adı YOK) ve son görülme anı.
 * todo_attempts  — bir runner'ın bir işi aldığı her deneme: işe özel geçici anahtarın
 *                  ÖZETİ (anahtarın kendisi saklanmaz), kira bitişi, durum.
 * projects       — lease_mode (off | strict) ve max_parallel (aynı anda en çok iş; 1 = bugünkü davranış).
 *
 * todos tablosuna dokunulmaz.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('runners')) {
            Schema::create('runners', function (Blueprint $t) {
                $t->id();
                $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $t->string('runner_uid', 64);
                $t->string('engine', 24)->nullable();
                $t->string('version', 24)->nullable();
                $t->timestamp('last_seen_at')->nullable();
                $t->timestamps();

                $t->unique(['project_id', 'runner_uid']);
            });
        }

        if (! Schema::hasTable('todo_attempts')) {
            Schema::create('todo_attempts', function (Blueprint $t) {
                $t->id();
                $t->foreignId('todo_id')->constrained('todos')->cascadeOnDelete();
                $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $t->string('runner_uid', 64);
                $t->string('kind', 16);            // work | decision
                $t->char('key_hash', 64)->unique(); // sha256(iş anahtarı)
                $t->unsignedInteger('generation')->default(1);
                $t->string('request_id', 64)->nullable();
                $t->string('status', 16);          // active | released | expired
                $t->timestamp('lease_expires_at')->nullable();
                $t->timestamp('ended_at')->nullable();
                $t->string('end_reason', 32)->nullable();
                $t->timestamps();

                $t->index(['project_id', 'status']);
                $t->index(['todo_id', 'status']);
                $t->index(['status', 'lease_expires_at']);
                $t->index(['project_id', 'runner_uid', 'request_id']);
            });
        }

        Schema::table('projects', function (Blueprint $t) {
            if (! Schema::hasColumn('projects', 'lease_mode')) {
                $t->string('lease_mode', 8)->default('off');
            }
            if (! Schema::hasColumn('projects', 'max_parallel')) {
                $t->unsignedTinyInteger('max_parallel')->default(1);
            }
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $t) {
            if (Schema::hasColumn('projects', 'max_parallel')) {
                $t->dropColumn('max_parallel');
            }
            if (Schema::hasColumn('projects', 'lease_mode')) {
                $t->dropColumn('lease_mode');
            }
        });
        Schema::dropIfExists('todo_attempts');
        Schema::dropIfExists('runners');
    }
};
