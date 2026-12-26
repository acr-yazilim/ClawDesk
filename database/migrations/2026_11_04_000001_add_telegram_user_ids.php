<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Telegram'da düğmeye basan KİŞİ (04.11.2026, docs/IS-SURESI.md bölüm 5 "Güvenlik").
 *
 * - `telegram_user_id`: sohbeti bağlayan Telegram kullanıcısı. Düğme ve komut yalnız bu kişiden kabul edilir.
 * - `todos.decision_answered_tg_user_id`: kararı Telegram'dan veren kişi (denetim izi).
 *
 * Geri doldurma: pozitif sohbet kimliği özel sohbettir ve Telegram'da kişinin kimliğine eşittir. Grup ve kanal kimliği
 * negatiftir; onlar boş kalır ve yeniden bağlanana kadar düğme basamaz (fail-closed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_notification_settings', function (Blueprint $t) {
            $t->unsignedBigInteger('telegram_user_id')->nullable()->after('telegram_chat_id');
        });
        Schema::table('client_portals', function (Blueprint $t) {
            $t->unsignedBigInteger('telegram_user_id')->nullable()->after('telegram_chat_id');
        });
        Schema::table('todos', function (Blueprint $t) {
            $t->unsignedBigInteger('decision_answered_tg_user_id')->nullable()->after('decision_answered_at');
        });

        foreach (['user_notification_settings', 'client_portals'] as $table) {
            if (DB::getDriverName() === 'sqlite') {
                DB::table($table)->whereNotNull('telegram_chat_id')->get(['id', 'telegram_chat_id'])
                    ->each(function ($row) use ($table) {
                        if (preg_match('/^[1-9][0-9]{0,15}\z/', (string) $row->telegram_chat_id)) {
                            DB::table($table)->where('id', $row->id)->update(['telegram_user_id' => (int) $row->telegram_chat_id]);
                        }
                    });
            } else {
                DB::table($table)
                    // \z: dizenin kesin sonu ($ sondaki satır sonundan önce de eşleşir)
                    ->whereRaw("telegram_chat_id REGEXP '^[1-9][0-9]{0,15}\\\\z'")
                    ->update(['telegram_user_id' => DB::raw('CAST(telegram_chat_id AS UNSIGNED)')]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('todos', fn (Blueprint $t) => $t->dropColumn('decision_answered_tg_user_id'));
        Schema::table('client_portals', fn (Blueprint $t) => $t->dropColumn('telegram_user_id'));
        Schema::table('user_notification_settings', fn (Blueprint $t) => $t->dropColumn('telegram_user_id'));
    }
};
