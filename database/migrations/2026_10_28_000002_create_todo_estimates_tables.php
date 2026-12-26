<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Süre tahmini ve aşım onayı (28.10.2026, Aydın kararları) — docs/IS-SURESI.md bölüm 6. Eklemeli:
 *
 * client_portals.estimate_required — paket portalı: iş önce salt-okur tahmin turundan geçer, müşteri kabul edince başlar.
 * todo_estimates — tahmin geçmişi (ajan ya da sahip yazar). Durum: proposed | accepted | declined | superseded.
 * work_overruns  — tavanı aşan sürenin karar kaydı (billed: müşteriye yazıldı · absorbed: ACR üstlendi). Değişmez;
 *                  karar ayına yazılır, geçmiş ay değişmez.
 * work_entries   — faturalanan ve tavanı aşan saniye, aşama (work | estimate) ve denemenin bağlı olduğu kabul edilmiş
 *                  tahmin. Hepsi yazıldığı anda dondurulur.
 * todo_attempts  — aşama ve kabul edilmiş tahmin, deneme AÇILIRKEN sabitlenir (faturalanır mı sonradan değişmez).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('client_portals', 'estimate_required')) {
            Schema::table('client_portals', function (Blueprint $t) {
                $t->boolean('estimate_required')->default(false)->after('notify_owner');
            });
        }

        if (! Schema::hasTable('todo_estimates')) {
            Schema::create('todo_estimates', function (Blueprint $t) {
                $t->id();
                $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $t->unsignedBigInteger('portal_id')->nullable(); // dondurulur; yabancı anahtar YOK (bilerek)
                $t->foreignId('todo_id')->nullable()->constrained('todos')->nullOnDelete();
                $t->foreignId('todo_attempt_id')->nullable()->unique()->constrained('todo_attempts')->nullOnDelete();
                $t->unsignedInteger('seconds');
                $t->text('summary');
                $t->string('source', 8);                 // agent | owner
                $t->unsignedBigInteger('created_by')->nullable();
                $t->string('status', 12);                // proposed | accepted | declined | superseded
                $t->unsignedInteger('decision_version')->default(0);
                $t->unsignedInteger('overrun_notified_seconds')->default(0);
                $t->timestamp('decided_at')->nullable();
                $t->string('decided_via', 48)->nullable();
                $t->timestamps();

                $t->index(['todo_id', 'status']);
            });
        }

        if (! Schema::hasTable('work_overruns')) {
            Schema::create('work_overruns', function (Blueprint $t) {
                $t->id();
                $t->foreignId('todo_estimate_id')->constrained('todo_estimates')->cascadeOnDelete();
                $t->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $t->unsignedBigInteger('portal_id')->nullable();
                $t->foreignId('todo_id')->nullable()->constrained('todos')->nullOnDelete();
                $t->string('title', 255);
                $t->unsignedInteger('seconds');
                $t->string('decision', 10);              // billed | absorbed
                $t->char('period', 7);                   // karar ayı, YYYY-MM (İstanbul)
                $t->unsignedBigInteger('decided_by')->nullable();
                $t->string('decided_via', 16);           // telegram | panel
                $t->timestamps();

                $t->index(['project_id', 'period']);
                $t->index(['portal_id', 'period']);
                $t->index('todo_estimate_id');
            });
        }

        Schema::table('work_entries', function (Blueprint $t) {
            if (! Schema::hasColumn('work_entries', 'billable_seconds')) {
                $t->unsignedInteger('billable_seconds')->default(0)->after('seconds');
                $t->unsignedInteger('over_seconds')->default(0)->after('billable_seconds');
                $t->string('phase', 12)->default('work')->after('source');
                $t->foreignId('todo_estimate_id')->nullable()->after('todo_attempt_id')->constrained('todo_estimates')->nullOnDelete();
                $t->index('todo_estimate_id');
            }
        });
        // Bu göçten önce yazılan kayıtlar tahminsizdir: ölçülen sürenin tamamı faturalanır (IS-SURESI bölüm 1).
        DB::table('work_entries')->where('billable_seconds', 0)->where('over_seconds', 0)->update(['billable_seconds' => DB::raw('seconds')]);

        Schema::table('todo_attempts', function (Blueprint $t) {
            if (! Schema::hasColumn('todo_attempts', 'phase')) {
                $t->string('phase', 12)->nullable()->after('kind');
                $t->unsignedBigInteger('todo_estimate_id')->nullable()->after('phase');
            }
        });
    }

    public function down(): void
    {
        Schema::table('todo_attempts', function (Blueprint $t) {
            if (Schema::hasColumn('todo_attempts', 'phase')) {
                $t->dropColumn(['phase', 'todo_estimate_id']);
            }
        });
        Schema::table('work_entries', function (Blueprint $t) {
            if (Schema::hasColumn('work_entries', 'billable_seconds')) {
                $t->dropForeign(['todo_estimate_id']);
                $t->dropIndex(['todo_estimate_id']);
                $t->dropColumn(['billable_seconds', 'over_seconds', 'phase', 'todo_estimate_id']);
            }
        });
        Schema::dropIfExists('work_overruns');
        Schema::dropIfExists('todo_estimates');
        if (Schema::hasColumn('client_portals', 'estimate_required')) {
            Schema::table('client_portals', function (Blueprint $t) {
                $t->dropColumn('estimate_required');
            });
        }
    }
};
