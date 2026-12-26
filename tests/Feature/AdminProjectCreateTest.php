<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminProjectCreateTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_project(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $res = $this->actingAs($admin, 'web')
            ->postJson('/api/admin/projects', ['name' => 'ticaret-site']);

        $res->assertCreated();
        $this->assertDatabaseHas('projects', ['name' => 'ticaret-site', 'created_by' => $admin->id]);
        $this->assertNotEmpty($res->json('project.api_key'));
    }

    public function test_free_user_can_create_only_one_project(): void
    {
        config(['claw.self_hosted' => false]);
        $user = User::factory()->create(['role' => 'user', 'subscription_plan' => 'free']);

        $this->actingAs($user, 'web')
            ->postJson('/api/admin/projects', ['name' => 'ilk-proje'])
            ->assertCreated();

        $res = $this->actingAs($user, 'web')
            ->postJson('/api/admin/projects', ['name' => 'ikinci-proje']);

        $res->assertForbidden();
        $this->assertTrue($res->json('requires_subscription'));
        $this->assertSame(1, Project::count());
    }

    public function test_create_requires_name(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin, 'web')
            ->postJson('/api/admin/projects', [])
            ->assertUnprocessable();
    }
}
