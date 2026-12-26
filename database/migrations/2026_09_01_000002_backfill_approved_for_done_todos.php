<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tamamlanmış ama onaysız görünen görevlerin onay bayrağını düzeltir.
 *
 * Kök neden: AI onay modunda güvenilir kaynaklı todo'lar `approved=false`
 * doğuyor, onay kapısı onları `portal_id IS NULL` kuralıyla geçiriyor ve iş
 * bitiyor; `/approve` ucu yalnız portal kuyruğu için çağrıldığından bayrak hiç
 * true olmuyor. Panelde tamamlanmış işler "⏳ Onay bekliyor" görünüyordu.
 * (Canlıda 4 kayıt: status=done & approved=false, hepsi portal_id NULL.)
 *
 * Bundan sonrası için değişmez, Todo modelinin `saving` olayındadır
 * (syncApprovalOnDone); bu migration yalnız GEÇMİŞİ düzeltir.
 *
 * `closed` kayıtlara DOKUNULMAZ: approver'ın red yolu onaylamadan closed'a
 * çekmektir, orada approved=false anlamlıdır.
 *
 * Idempotent: yalnız `done` + `approved=false` satırları etkiler.
 */
return new class extends Migration {
    public function up(): void
    {
        $this->backfillApprovedDone();
    }

    public function down(): void
    {
        // Geri alınamaz: hangi kaydın önceden onaysız olduğu bilgisi burada
        // saklanmıyor. Onay bayrağını topluca geri çevirmek gerçek onayları da
        // silerdi — bilerek no-op.
    }

    /**
     * Bitmiş ama onaysız kayıtları onaylı yapar; onay anı için bitiş damgası,
     * yoksa son güncelleme zamanı kullanılır. Dönüş: etkilenen satır sayısı.
     */
    public function backfillApprovedDone(): int
    {
        return DB::table('todos')
            ->where('status', 'done')
            ->where('approved', false)
            ->update([
                'approved' => true,
                'approved_at' => DB::raw('COALESCE(completed_at, updated_at)'),
                'approved_by' => null,
            ]);
    }
};
