<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Portala kişiye bağlı kısa erişim (docs/PORTAL-WIDGET.md "Kısa erişim"; merkez Ofisim, A6b, 27.10.2026).
 *
 * - client_portal_accesses: bir kişiye üretilmiş süreli erişim. Anahtarın yalnız SHA-256 özeti saklanır.
 * - client_portal_access_revocations: kapatılan kişi kimliği (portal sahibi başına). Kapatılan kimliğe yeni erişim üretilmez.
 * - todos.portal_person_ref: talebi kısa erişimle yazan kişinin kimliği (denetim; erişim kaydı silinse de kalır).
 *   Sütun sona eklenir: büyük tabloda yeniden yazma olmadan eklenir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_portal_accesses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('portal_id')->constrained('client_portals')->cascadeOnDelete();
            $t->char('token_hash', 64)->unique();
            $t->string('person_ref', 120);
            $t->foreignId('ai_key_id')->nullable()->constrained('ai_keys')->nullOnDelete();
            $t->dateTime('expires_at');
            $t->dateTime('revoked_at')->nullable();
            $t->dateTime('last_used_at')->nullable();
            $t->timestamps();
            $t->index(['person_ref', 'revoked_at']);
            $t->index('expires_at');
        });

        Schema::create('client_portal_access_revocations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('person_ref', 120);
            $t->foreignId('ai_key_id')->nullable()->constrained('ai_keys')->nullOnDelete();
            $t->timestamps();
            $t->unique(['user_id', 'person_ref']);
        });

        Schema::table('todos', function (Blueprint $t) {
            $t->string('portal_person_ref', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('todos', function (Blueprint $t) {
            $t->dropColumn('portal_person_ref');
        });
        Schema::dropIfExists('client_portal_access_revocations');
        Schema::dropIfExists('client_portal_accesses');
    }
};
