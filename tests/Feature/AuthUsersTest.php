<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuthUsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_user_listing_returns_filters_pagination_and_scope_stats(): void
    {
        $permission = Permission::create([
            'name' => 'admin.users.manage',
            'guard_name' => 'web',
        ]);
        $adminRole = Role::create([
            'name' => 'Super Admin',
            'guard_name' => 'web',
        ]);
        $adminRole->givePermissionTo($permission);
        $managerRole = Role::create([
            'name' => 'Plant Manager',
            'guard_name' => 'web',
        ]);

        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $admin->assignRole($adminRole);

        $manager = User::create([
            'name' => 'Demeke Getaneh',
            'email' => 'manager@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $manager->assignRole($managerRole);

        User::create([
            'name' => 'Inactive User',
            'email' => 'inactive@example.com',
            'password' => 'password',
            'is_active' => false,
        ]);

        $this->actingAs($admin)
            ->getJson('/api/v1/auth/users?search=Demeke&role=Plant%20Manager&status=active&per_page=1')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Demeke Getaneh')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.stats.total', 3)
            ->assertJsonPath('meta.stats.active', 2)
            ->assertJsonPath('meta.stats.inactive', 1)
            ->assertJsonPath('meta.stats.managers', 1);
    }
}
