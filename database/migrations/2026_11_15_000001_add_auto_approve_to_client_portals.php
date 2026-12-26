<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Portal bazında "otomatik onay" — additive (15.11.2026, Mizansen isteği).
 *
 * Portal talebi kimliği doğrulanmamış kaynaktan gelir; bu yüzden her kipte onay bekler (approved=false). Bir sitenin
 * kendi sunucusundan açtığı işlerde (ör. Mizansen: müşteri metni onaylayınca "Devam" işi) bu bekleyiş gereksizdir ve
 * approver ajanı her talep için ayrı bir Claude oturumu harcar. Bu bayrak açık olan portalın talebi onaylı doğar;
 * runner işi hemen alır. Yalnız proje sahibi panelden açar. Varsayılan false → mevcut portallar AYNEN çalışır.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_portals', function (Blueprint $t) {
            if (! Schema::hasColumn('client_portals', 'auto_approve')) {
                $t->boolean('auto_approve')->default(false)->after('human_approval');
            }
        });
    }

    public function down(): void
    {
        Schema::table('client_portals', function (Blueprint $t) {
            if (Schema::hasColumn('client_portals', 'auto_approve')) {
                $t->dropColumn('auto_approve');
            }
        });
    }
};
