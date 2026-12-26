<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('client_portals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->string('name', 100);
            $t->string('token', 64)->unique();
            $t->string('telegram_chat_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::table('todos', function (Blueprint $t) {
            $t->foreignId('portal_id')->nullable()->after('project_id')->constrained('client_portals')->nullOnDelete();
        });
    }
    public function down(): void {
        Schema::table('todos', function (Blueprint $t) {
            $t->dropConstrainedForeignId('portal_id');
        });
        Schema::dropIfExists('client_portals');
    }
};
