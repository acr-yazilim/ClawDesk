<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Karar" (decision) mekanizması — additive migration.
 *
 * Ajan bir todo üzerinde çalışırken karar noktasına gelirse işi kullanıcıya
 * geri gönderir: todo `decision` statüsüne düşer, soru + seçenekler kaydedilir,
 * ajanın oturum kimliği (decision_session_id) saklanır. Kullanıcı cevabı
 * verince runner AYNI claude oturumunu `--resume <session_id>` ile sürdürür.
 *
 * status kolonu MySQL'de ENUM — 'decision' değeri eklenmeden yazılamaz.
 * SQLite'ta (test ortamı) aynı kısıt CHECK olarak durur, orada kolonu düz
 * string'e çevirmek gerekir (tablo rebuild'ini Laravel yapar).
 */
return new class extends Migration {
    private const STATUSES = ['open', 'in_progress', 'review', 'done', 'closed', 'decision'];

    public function up(): void
    {
        Schema::table('todos', function (Blueprint $t) {
            $t->text('decision_question')->nullable()->after('images');
            $t->json('decision_options')->nullable()->after('decision_question');
            $t->text('decision_answer')->nullable()->after('decision_options');
            // session_id sonunda `claude --resume <id>` ARGÜMANI olur; dar tutulur
            // ve hem API hem bash tarafında regex ile ayrıca doğrulanır.
            $t->string('decision_session_id', 64)->nullable()->after('decision_answer');
            $t->timestamp('decision_requested_at')->nullable()->after('decision_session_id');
            $t->timestamp('decision_answered_at')->nullable()->after('decision_requested_at');
        });

        $this->setStatusValues(self::STATUSES);
    }

    public function down(): void
    {
        // Geri alırken önce 'decision' statüsündeki kayıtlar geçerli bir değere
        // çekilir; aksi halde ENUM daraltması veri kaybıyla/uyarıyla biter.
        DB::table('todos')->where('status', 'decision')->update(['status' => 'open']);

        $this->setStatusValues(['open', 'in_progress', 'review', 'done', 'closed']);

        Schema::table('todos', function (Blueprint $t) {
            $t->dropColumn([
                'decision_question',
                'decision_options',
                'decision_answer',
                'decision_session_id',
                'decision_requested_at',
                'decision_answered_at',
            ]);
        });
    }

    /**
     * status kolonunun kabul ettiği değer kümesini driver'a göre günceller.
     * mysql/mariadb → ENUM MODIFY; sqlite → düz string (CHECK kısıtı kalkar,
     * geçerli değerler uygulama katmanında zaten doğrulanır); diğerleri → dokunma.
     */
    private function setStatusValues(array $values): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $list = implode(',', array_map(fn($v) => "'" . $v . "'", $values));
            DB::statement("ALTER TABLE todos MODIFY COLUMN status ENUM($list) NOT NULL DEFAULT 'open'");
            return;
        }

        if ($driver === 'sqlite') {
            Schema::table('todos', function (Blueprint $t) {
                $t->string('status')->default('open')->change();
            });
        }
    }
};
