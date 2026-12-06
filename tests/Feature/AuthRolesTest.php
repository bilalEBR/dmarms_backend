<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuthRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_with_manage_permission_can_list_roles(): void
    {
        $permission = Permission::create([
            'name' => 'admin.users.manage',
            'guard_name' => 'web',
        ]);
        $role = Role::create([
            'name' => 'Plant Manager',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permission);

        $user = User::create([
            'name' => 'User Manager',
            'email' => 'user-manager@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $user->assignRole($role);

        $this->actingAs($user)
            ->getJson('/api/v1/auth/roles')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $role->id,
                'name' => 'Plant Manager',
                'permissions' => ['admin.users.manage'],
            ]);
    }

    public function test_users_without_manage_permission_cannot_list_roles(): void
    {
        $user = User::create([
            'name' => 'Regular User',
            'email' => 'regular-user@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->getJson('/api/v1/auth/roles')
            ->assertForbidden();
    }
}
