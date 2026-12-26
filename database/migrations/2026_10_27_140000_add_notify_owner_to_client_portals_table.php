<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Portalın sahibine bildirimi (docs/PORTAL-WIDGET.md "Sahibine bildirim"; merkez deneme hesapları, 27.10.2026).
 * notify_owner=false olan portalda yeni talep ve verilen karar proje sahibine Telegram'la bildirilmez; talep yine onay bekler.
 * Varsayılan açık: var olan bütün portallar bugünkü gibi bildirir. Sütun sona eklenir (yeniden yazma olmadan).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_portals', function (Blueprint $t) {
            $t->boolean('notify_owner')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('client_portals', function (Blueprint $t) {
            $t->dropColumn('notify_owner');
        });
    }
};
