<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * İstem işi (12.12.2026) — docs/ISTEM-ISI.md. Eklemeli:
 *
 * projects             — kind: code (bugünkü projeler) | prompt (istem projesi; todo yoktur).
 * prompt_jobs          — araçsız tek model çağrısı. system, message ve result ŞİFRELİ saklanır (Laravel `encrypted`) ve
 *                        saklama süresi dolunca NULL olur (purged_at); sayaç ve zamanlar kalır.
 * prompt_job_attempts  — bir runner'ın bir istem işini aldığı her deneme: işe özel anahtarın (dpi_…) yalnız ÖZETİ,
 *                        nesil, kira bitişi, bitiş nedeni.
 *
 * todos ve todo_attempts tablolarına dokunulmaz.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('projects', 'kind')) {
            Schema::table('projects', function (Blueprint $t) {
                $t->string('kind', 8)->default('code');
            });
        }

        if (! Schema::hasTable('prompt_jobs')) {
            Schema::create('prompt_jobs', function (Blueprint $t) {
                $t->id();
                $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $t->foreignId('ai_key_id')->nullable()->constrained('ai_keys')->nullOnDelete();
                $t->string('idempotency_key', 191);
                $t->string('type', 64);
                $t->string('model', 16);
                $t->string('effort', 16);
                $t->string('output', 8);
                $t->longText('system')->nullable();     // şifreli; saklama süresi dolunca NULL
                $t->longText('message')->nullable();    // şifreli; saklama süresi dolunca NULL
                $t->char('content_hash', 64);            // sha256(kanonik JSON: system, message, model, effort, output)
                $t->string('status', 16);                // queued | running | completed | acknowledged | failed | expired | cancelled
                $t->timestamp('available_at')->nullable();
                $t->timestamp('expires_at')->nullable();
                $t->unsignedSmallInteger('claims_count')->default(0);
                $t->unsignedSmallInteger('model_failures')->default(0);
                $t->string('last_error_class', 32)->nullable();
                $t->longText('result')->nullable();     // şifreli
                $t->char('result_hash', 64)->nullable();
                $t->json('result_meta')->nullable();     // engine, model, token sayıları, süre
                $t->timestamp('completed_at')->nullable();
                $t->string('ack_outcome', 16)->nullable(); // uygulandi | reddedildi
                $t->string('ack_note', 500)->nullable();
                $t->timestamp('acknowledged_at')->nullable();
                $t->timestamp('purged_at')->nullable();
                $t->timestamps();

                $t->unique(['project_id', 'idempotency_key']);
                $t->index(['project_id', 'status', 'available_at']);
                $t->index(['status', 'expires_at']);
                $t->index(['ai_key_id', 'status', 'id']);   // anahtarın kendi işleri (liste)
                $t->index(['purged_at', 'created_at']);      // saklama süresi taraması
                $t->index(['project_id', 'created_at']);     // günlük açılış sınırı (son 24 saat)
            });
        }

        if (! Schema::hasTable('prompt_job_attempts')) {
            Schema::create('prompt_job_attempts', function (Blueprint $t) {
                $t->id();
                $t->foreignId('prompt_job_id')->constrained('prompt_jobs')->cascadeOnDelete();
                $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $t->string('runner_uid', 64);
                $t->string('engine', 32)->nullable();
                $t->string('runner_version', 24)->nullable();
                $t->char('key_hash', 64)->unique();      // sha256(dpi_ anahtarı); anahtarın kendisi saklanmaz
                $t->unsignedInteger('generation')->default(1);
                $t->string('request_id', 64)->nullable();
                $t->string('status', 16);                // active | released | expired | completed
                $t->timestamp('lease_expires_at')->nullable();
                $t->timestamp('started_at')->nullable();
                $t->timestamp('ended_at')->nullable();
                $t->string('end_reason', 32)->nullable();
                $t->timestamps();

                $t->index(['project_id', 'status']);
                $t->index(['prompt_job_id', 'status']);
                $t->index(['status', 'lease_expires_at']);
                $t->index(['project_id', 'runner_uid', 'request_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('prompt_job_attempts');
        Schema::dropIfExists('prompt_jobs');
        if (Schema::hasColumn('projects', 'kind')) {
            Schema::table('projects', function (Blueprint $t) {
                $t->dropColumn('kind');
            });
        }
    }
};
