<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminProjectScopeTest extends TestCase
{
    use RefreshDatabase;

    private function makeProjects(User $admin, User $other): void
    {
        Project::create(['name' => 'Admin Projesi', 'created_by' => $admin->id]);
        Project::create(['name' => 'Baskasinin Projesi', 'created_by' => $other->id]);
    }

    public function test_admin_default_scope_returns_only_own_projects(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $other = User::factory()->create(['role' => 'user']);
        $this->makeProjects($admin, $other);

        $res = $this->actingAs($admin, 'web')->getJson('/api/admin/projects');

        $res->assertOk();
        $names = collect($res->json('projects'))->pluck('name');
        $this->assertSame(['Admin Projesi'], $names->all());
        $this->assertSame(1, $res->json('pagination.total'));
    }

    public function test_admin_scope_all_returns_every_project_with_owner(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $other = User::factory()->create(['role' => 'user']);
        $this->makeProjects($admin, $other);

        $res = $this->actingAs($admin, 'web')->getJson('/api/admin/projects?scope=all');

        $res->assertOk();
        $this->assertSame(2, $res->json('pagination.total'));
        $owners = collect($res->json('projects'))->pluck('owner.id');
        $this->assertEqualsCanonicalizing([$admin->id, $other->id], $owners->all());
    }

    public function test_non_admin_cannot_use_scope_all(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $other = User::factory()->create(['role' => 'user']);
        $this->makeProjects($admin, $other);

        $res = $this->actingAs($other, 'web')->getJson('/api/admin/projects?scope=all');

        $res->assertOk();
        $names = collect($res->json('projects'))->pluck('name');
        $this->assertSame(['Baskasinin Projesi'], $names->all());
        $this->assertSame(1, $res->json('pagination.total'));
    }
}
