<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Yönetici talimatı" (admin_note) — additive migration.
 *
 * Müşteri portaldan görev açar, yönetici panelden onaylar. Onaydan ÖNCE (ya da
 * sonra) yönetici göreve kendi talimatını yazabilir: ajan bu notu müşterinin
 * `description` metninin ÜSTÜNDE tutar — not isteği iptal etmez, YÖNLENDİRİR;
 * yalnız çelişen noktada yönetici notu geçerlidir.
 *
 * Not İÇ notdur: müşteri portalında GÖRÜNMEZ (portal uçlarında makeHidden).
 *
 * admin_note_by users.id'yi işaret eder; FK KURULMAZ — bu proje testte/CI'da
 * sqlite de kullanabiliyor ve sqlite ALTER ile foreign key eklemeyi desteklemez.
 * Kullanıcı silinirse not sahipsiz kalır (nullOnDelete yok); yalnız görüntüleme
 * amaçlı bir iz olduğu için kabul edilebilir.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('todos', function (Blueprint $t) {
            if (!Schema::hasColumn('todos', 'admin_note')) {
                $t->text('admin_note')->nullable()->after('description');
            }
            if (!Schema::hasColumn('todos', 'admin_note_by')) {
                $t->unsignedBigInteger('admin_note_by')->nullable()->after('admin_note');
            }
            if (!Schema::hasColumn('todos', 'admin_note_at')) {
                $t->timestamp('admin_note_at')->nullable()->after('admin_note_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('todos', function (Blueprint $t) {
            $columns = array_values(array_filter(
                ['admin_note', 'admin_note_by', 'admin_note_at'],
                fn($c) => Schema::hasColumn('todos', $c)
            ));

            if ($columns) {
                $t->dropColumn($columns);
            }
        });
    }
};
