<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proje bazlı runner nabzı (`runner_last_seen_at`) — additive migration.
 *
 * Runner her turda her projesi için ajan API'sine (/api/dev, proje anahtarıyla)
 * soru sorar; ajan da çalışırken aynı anahtarla yorum/statü yazar. Sunucu bu
 * isteklerde projeye "son görülme" damgası vurur (dakikada en çok bir yazma).
 * Böylece nabız için bilgisayardan HİÇBİR ek bilgi gelmez, eski runner
 * sürümleri de güncelleme gerekmeden nabız verir; nabzın sahibi projenin
 * sahibidir. Eski `machines` tablosu (sahipsiz, bilgisayar adlı) artık
 * yazılmaz.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('projects', 'runner_last_seen_at')) {
            Schema::table('projects', function (Blueprint $t) {
                $t->timestamp('runner_last_seen_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('projects', 'runner_last_seen_at')) {
            Schema::table('projects', function (Blueprint $t) {
                $t->dropColumn('runner_last_seen_at');
            });
        }
    }
};
