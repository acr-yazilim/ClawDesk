<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('machines', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('ssh_alias')->nullable();
            $t->enum('os_type', ['mac','ubuntu','windows'])->default('ubuntu');
            $t->string('antigravity_path')->default('/usr/share/antigravity/antigravity');
            $t->string('project_dir')->default('~/Documents');
            $t->enum('status', ['online','offline','busy'])->default('offline');
            $t->timestamp('last_heartbeat')->nullable();
            $t->timestamps();
        });

        Schema::create('agent_definitions', function (Blueprint $t) {
            $t->id();
            $t->string('slug')->unique();
            $t->string('name');
            $t->text('description')->nullable();
            $t->json('can_assign_to')->nullable();
            $t->string('skill_path')->nullable();
            $t->timestamps();
        });
    }
    public function down(): void {
        Schema::dropIfExists('agent_definitions');
        Schema::dropIfExists('machines');
    }
};
