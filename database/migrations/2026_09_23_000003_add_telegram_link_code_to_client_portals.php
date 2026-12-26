<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Müşteri portalının Telegram'ı da TEK KULLANIMLIK KODLA bağlanır — additive.
 *
 * Eskiden portal sayfasında (kimlik doğrulamasız) ve panelde sohbet kimliği
 * elle yazılıyordu: portal bağlantısını bilen biri bildirimleri istediği
 * sohbete (ör. platform yöneticisinin sohbetine) yönlendirebiliyordu. Artık
 * portal kısa ömürlü kod üretir, müşteri botu /start <kod> ile başlatır,
 * webhook sohbeti bağlar. Mevcut bağlı sohbetler korunur.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_portals', function (Blueprint $t) {
            if (! Schema::hasColumn('client_portals', 'link_code')) {
                $t->string('link_code', 32)->nullable()->unique();
            }
            if (! Schema::hasColumn('client_portals', 'link_code_expires_at')) {
                $t->timestamp('link_code_expires_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('client_portals', function (Blueprint $t) {
            if (Schema::hasColumn('client_portals', 'link_code')) {
                $t->dropUnique(['link_code']);
                $t->dropColumn('link_code');
            }
            if (Schema::hasColumn('client_portals', 'link_code_expires_at')) {
                $t->dropColumn('link_code_expires_at');
            }
        });
    }
};
