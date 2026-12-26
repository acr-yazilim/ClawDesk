<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            // İnsan onayı modu: true ise todo'lar yalnız panelden bir insan tarafından
            // onaylanabilir (AI approver ajanının /approve çağrısı reddedilir).
            // requires_approval=true iken anlamlıdır.
            if (!Schema::hasColumn('projects', 'human_approval')) {
                $table->boolean('human_approval')->default(false)->after('requires_approval');
            }
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            if (Schema::hasColumn('projects', 'human_approval')) {
                $table->dropColumn('human_approval');
            }
        });
    }
};
