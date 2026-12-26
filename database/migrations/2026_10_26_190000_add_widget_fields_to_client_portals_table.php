<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gömülebilir portal (docs/PORTAL-WIDGET.md, 26.10.2026). Yalnız sütun ekler; var olan portalların davranışı değişmez:
 * - allowed_origins: portalın /embed sayfasını çerçeveye alabilecek kökenler (boşsa gömülemez).
 * - show_comments: ajan ve sistem yorumları müşteriye gider mi (var olan portallar için açık kalır).
 * - created_via: portalı açan yol (panel, dev, mcp); bilgi amaçlı.
 * - external_ref: dış sistemin kimliği (ör. merkez müşteri projesi); aynı projede tektir, MCP tekrar denemesi ikinci portal açmaz.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_portals', function (Blueprint $t) {
            $t->json('allowed_origins')->nullable()->after('human_approval');
            $t->boolean('show_comments')->default(true)->after('allowed_origins');
            $t->string('created_via', 16)->nullable()->after('show_comments');
            $t->string('external_ref', 64)->nullable()->after('created_via');
            $t->unique(['project_id', 'external_ref']);
        });
    }

    public function down(): void
    {
        Schema::table('client_portals', function (Blueprint $t) {
            $t->dropUnique(['project_id', 'external_ref']);
            $t->dropColumn(['allowed_origins', 'show_comments', 'created_via', 'external_ref']);
        });
    }
};
