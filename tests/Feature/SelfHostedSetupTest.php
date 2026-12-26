<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SelfHostedSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_registered_user_becomes_admin(): void
    {
        $res = $this->postJson('/api/admin/register', [
            'name' => 'First Admin',
            'email' => 'admin@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertOk();

        $res->assertJsonPath('user.role', 'admin')
            ->assertJsonPath('features.self_hosted', true);

        $this->assertDatabaseHas('users', [
            'email' => 'admin@example.com',
            'role' => 'admin',
        ]);
    }

    public function test_second_user_is_regular_user_with_access_in_self_hosted_mode(): void
    {
        config(['claw.self_hosted' => true, 'claw.allow_registration' => true]);

        User::factory()->create(['role' => 'admin']);

        $res = $this->postJson('/api/admin/register', [
            'name' => 'Teammate',
            'email' => 'team@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertOk();

        $res->assertJsonPath('user.role', 'user');
        $user = User::where('email', 'team@example.com')->firstOrFail();
        $this->assertTrue($user->hasActiveSubscription());
    }

    public function test_registration_can_be_disabled_after_first_admin(): void
    {
        config(['claw.allow_registration' => false]);

        $admin = User::factory()->create([
            'role' => 'admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('secret123'),
        ]);

        $this->postJson('/api/admin/register', [
            'name' => 'Intruder',
            'email' => 'new@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertStatus(403);

        $this->postJson('/api/admin/login', [
            'email' => $admin->email,
            'password' => 'secret123',
        ])->assertOk();
    }

    public function test_dev_api_works_without_paid_subscription_in_self_hosted_mode(): void
    {
        config(['claw.self_hosted' => true]);

        $owner = User::factory()->create([
            'role' => 'user',
            'subscription_plan' => 'free',
            'subscription_ends_at' => null,
            'is_active' => true,
        ]);

        $project = Project::create([
            'name' => 'Demo Shop',
            'api_key' => 'dpk_self_hosted_test_key_1234567890',
            'client_key' => 'cli_self_hosted_test_key',
            'created_by' => $owner->id,
            'orchestrator_enabled' => true,
        ]);

        $this->withHeader('X-API-Key', $project->api_key)
            ->getJson('/api/dev/todos')
            ->assertOk();
    }
}
