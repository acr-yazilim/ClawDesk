<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('todos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->text('description')->nullable();
            $t->enum('status', ['open','in_progress','review','done','closed'])->default('open');
            $t->enum('priority', ['low','medium','high','critical'])->default('medium');
            $t->string('assigned_agent')->nullable();
            $t->json('images')->nullable();
            $t->boolean('approved')->default(false);
            $t->timestamp('approved_at')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->date('due_date')->nullable();
            $t->timestamps();
        });

        Schema::create('todo_comments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('todo_id')->constrained()->cascadeOnDelete();
            $t->text('body');
            $t->string('author')->default('system');
            $t->timestamps();
        });
    }
    public function down(): void {
        Schema::dropIfExists('todo_comments');
        Schema::dropIfExists('todos');
    }
};
