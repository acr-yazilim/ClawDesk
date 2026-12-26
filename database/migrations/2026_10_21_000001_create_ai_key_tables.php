<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Yapay zekâ anahtarı + MCP (docs/MCP.md). Eklemeli: var olan tabloya dokunmaz.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            // Anahtarın kendisi saklanmaz: SHA-256 özeti + görüntü öneki
            $table->char('token_hash', 64)->unique();
            $table->string('prefix', 16);
            $table->json('scopes');
            $table->json('project_ids')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index('user_id');
        });

        Schema::create('ai_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ai_key_id')->nullable()->constrained('ai_keys')->nullOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->json('payload');
            // Onay bu özete bağlıdır: içerik değişirse onay geçersiz
            $table->char('content_hash', 64);
            $table->string('idempotency_key', 80)->nullable();
            $table->string('status', 16)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decided_via', 16)->nullable();
            $table->string('result_type', 32)->nullable();
            $table->unsignedBigInteger('result_id')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['ai_key_id', 'idempotency_key']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('ai_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_key_id')->nullable()->constrained('ai_keys')->nullOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('tool', 64);
            $table->string('outcome', 16);
            $table->json('detail')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['ai_key_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_audit_logs');
        Schema::dropIfExists('ai_proposals');
        Schema::dropIfExists('ai_keys');
    }
};
