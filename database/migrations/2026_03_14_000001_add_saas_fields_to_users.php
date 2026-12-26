<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['user', 'admin'])->default('user')->after('password');
            $table->enum('subscription_plan', ['free', 'monthly', 'yearly'])->default('free')->after('role');
            $table->timestamp('subscription_ends_at')->nullable()->after('subscription_plan');
            $table->boolean('is_active')->default(true)->after('subscription_ends_at');
        });

        // Mevcut admin kullanıcısını upgrade et
        \App\Models\User::query()->update([
            'role' => 'admin',
            'subscription_plan' => 'yearly',
            'subscription_ends_at' => now()->addYear(),
        ]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['role', 'subscription_plan', 'subscription_ends_at', 'is_active']);
        });
    }
};
