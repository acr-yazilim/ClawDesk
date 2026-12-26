<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * İş alımı anahtarı (25.10.2026, Aydın kararı; docs/IS-KIRASI.md § 3.7).
 *
 * `projects.orchestrator_enabled` eskiden yalnız toplu runner yapılandırmasına giren projeleri
 * işaretliyordu; runner onu okumuyordu ve projelerin çoğunda kapalıydı. Artık "sunucu bu projede
 * runner'a iş verir mi?" sorusunun tek cevabıdır. Kapalı kalan proje bu yayından sonra hiç iş
 * alamazdı → geçişte bütün projeler açılır, yeni projeler de açık doğar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->boolean('orchestrator_enabled')->default(true)->change();
        });

        // updated_at bilerek değişmez: bu bir geçiş, kullanıcının yaptığı bir düzenleme değil
        DB::table('projects')->where('orchestrator_enabled', false)->update(['orchestrator_enabled' => true]);
    }

    public function down(): void
    {
        // Yalnız varsayılan geri döner; açılan projeler kapatılmaz (hangisinin kapalı olduğu bilinmiyor)
        Schema::table('projects', function (Blueprint $table) {
            $table->boolean('orchestrator_enabled')->default(false)->change();
        });
    }
};
