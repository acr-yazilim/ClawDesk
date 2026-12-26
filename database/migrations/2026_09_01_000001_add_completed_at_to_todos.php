<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Görev bitiş damgası (`completed_at`) — additive migration.
 *
 * Panelde görev kartlarında "ne zaman açıldı → ne zaman bitti" görünsün diye
 * eklendi. `updated_at` bu iş için GÜVENİLMEZ: yönetici talimatı (admin_note),
 * yorum ve statü dışı her düzenleme onu ileri atar.
 *
 * Damgayı Todo modelinin `saving` olayı yazar (tek dikiş noktası) —
 * done/closed'a geçişte dolar, geri açılışta NULL'lanır.
 *
 * BACKFILL (tek seferlik, yaklaşık): halihazırda done/closed olan kayıtlarda
 * `completed_at = updated_at`. Gerçek bitiş anı geçmişte kaydedilmediği için
 * bu en iyi yaklaşımdır ve Aydın onayıyla kabul edilmiştir.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('todos', 'completed_at')) {
            Schema::table('todos', function (Blueprint $t) {
                $t->timestamp('completed_at')->nullable()->after('approved_at');
            });
        }

        $this->backfillCompletedAt();
    }

    public function down(): void
    {
        if (Schema::hasColumn('todos', 'completed_at')) {
            Schema::table('todos', function (Blueprint $t) {
                $t->dropColumn('completed_at');
            });
        }
    }

    /**
     * Bitmiş ama damgasız kayıtları `updated_at` ile doldurur.
     * Idempotent: yalnız NULL olanlara dokunur, tekrar koşulabilir.
     * Dönüş: etkilenen satır sayısı (test bunu doğrular).
     */
    public function backfillCompletedAt(): int
    {
        return DB::table('todos')
            ->whereIn('status', ['done', 'closed'])
            ->whereNull('completed_at')
            ->update(['completed_at' => DB::raw('updated_at')]);
    }
};
