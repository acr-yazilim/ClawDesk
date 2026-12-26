<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Karar sorusunun hedefi ve görselleri (04.11.2026, docs/IS-SURESI.md bölüm 5 "Hedef ve görsel").
 *
 * - `decision_target`: kim cevaplar — `portal` (portalı bağlayan kişi) ya da `owner` (proje sahibi). Boşsa eski kural:
 *   portal işinde portal, öteki işte sahip. Yalnız bildirim değil yetkidir (DecisionService::answer).
 * - `decision_images`: sorunun sıralı görsel listesi (özel diskte yol, tür, boyut, sha256). Soru yenilenince değişir.
 *
 * Yalnız sütun ekler; var olan satırlar değişmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('todos', function (Blueprint $t) {
            $t->string('decision_target', 8)->nullable()->after('decision_version');
            $t->json('decision_images')->nullable()->after('decision_target');
        });
    }

    public function down(): void
    {
        Schema::table('todos', fn (Blueprint $t) => $t->dropColumn(['decision_target', 'decision_images']));
    }
};
