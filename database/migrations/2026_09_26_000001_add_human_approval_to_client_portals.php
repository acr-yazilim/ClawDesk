<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Portal bazında "yalnız insan onayı" — additive (26.09.2026).
 *
 * Onay modu eskiden yalnız PROJE bazındaydı: ya projenin bütün portal
 * talepleri approver ajanına gidiyordu ya hiçbiri. Otomatik bir kaynaktan
 * (ör. okuloncesievrak log taraması) gelen her talep, runner'da ayrı bir
 * approver oturumu açıyordu; ölçüldü: bulgu başına 8-34 tur, milyonlarca
 * token. Bu bayrak açık olan portalın talepleri approver kuyruğuna HİÇ
 * girmez; panelde "Onay bekliyor" durur, proje sahibi onaylayınca runner
 * işi normal yoldan alır. Varsayılan false → mevcut portallar AYNEN çalışır.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_portals', function (Blueprint $t) {
            if (! Schema::hasColumn('client_portals', 'human_approval')) {
                $t->boolean('human_approval')->default(false)->after('is_active');
            }
        });
    }

    public function down(): void
    {
        Schema::table('client_portals', function (Blueprint $t) {
            if (Schema::hasColumn('client_portals', 'human_approval')) {
                $t->dropColumn('human_approval');
            }
        });
    }
};
