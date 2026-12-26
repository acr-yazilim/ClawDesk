<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `machines` tablosu güvencesi — nabız (heartbeat) ucunun ön koşulu.
 *
 * Tablo 2026_02_28_000003_create_machines_table ile doğdu ve normalde prod'da
 * zaten VARDIR; bu migration yalnız bir sigortadır: tablo yoksa nabız ucu 500
 * verir, runner sinyali hiç ulaşmaz ve watchdog "runner sessiz" diye YANLIŞ
 * alarm üretir. Tablo varsa bu migration hiçbir şey yapmaz (no-op).
 *
 * down() BİLEREK boştur: tabloyu burada düşürmek, asıl sahibi olan eski
 * migration'ın altını oyar (veri kaybı + rollback sırası bozulur).
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('machines')) {
            return;
        }

        Schema::create('machines', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('ssh_alias')->nullable();
            $t->enum('os_type', ['mac', 'ubuntu', 'windows'])->default('ubuntu');
            $t->string('antigravity_path')->default('/usr/share/antigravity/antigravity');
            $t->string('project_dir')->default('~/Documents');
            $t->enum('status', ['online', 'offline', 'busy'])->default('offline');
            $t->timestamp('last_heartbeat')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        // Bilerek boş — tabloyu asıl oluşturan migration düşürür.
    }
};
