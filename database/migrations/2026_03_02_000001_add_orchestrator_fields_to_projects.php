<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('projects', function (Blueprint $table) {
            if (!Schema::hasColumn('projects', 'orchestrator_enabled')) {
                $table->boolean('orchestrator_enabled')->default(false)->after('requires_approval');
            }
            if (!Schema::hasColumn('projects', 'window_name')) {
                $table->string('window_name')->nullable()->after('orchestrator_enabled');
            }
            if (!Schema::hasColumn('projects', 'prompt_template')) {
                $table->text('prompt_template')->nullable()->after('window_name');
            }
        });
    }

    public function down(): void {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn(['orchestrator_enabled', 'window_name', 'prompt_template']);
        });
    }
};
