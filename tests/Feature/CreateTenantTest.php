<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use App\Modules\Organization\Models\City;
use App\Modules\Organization\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CreateTenantTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_load_managed_companies_with_filters_and_stats(): void
    {
        $permission = Permission::create([
            'name' => 'organization.view',
            'guard_name' => 'web',
        ]);
        $role = Role::create([
            'name' => 'Super Admin',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permission);

        $admin = User::create([
            'name' => 'Super Administrator',
            'email' => 'admin@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $admin->assignRole($role);

        $city = City::create([
            'name' => 'Addis Ababa',
            'country' => 'Ethiopia',
        ]);
        $activeTenant = Tenant::create([
            'city_id' => $city->id,
            'company_name' => 'Active Manufacturing',
            'industry_type' => 'Manufacturing',
            'is_active' => true,
        ]);
        Tenant::create([
            'city_id' => $city->id,
            'company_name' => 'Inactive Manufacturing',
            'industry_type' => 'Manufacturing',
            'is_active' => false,
        ]);

        $managerRole = Role::create([
            'name' => 'Company Manager',
            'guard_name' => 'web',
        ]);
        $manager = User::create([
            'tenant_id' => $activeTenant->id,
            'name' => 'Company Manager',
            'email' => 'manager@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $manager->assignRole($managerRole);

        $this->actingAs($admin)
            ->getJson('/api/v1/organization/tenants/manage?status=active&search=Active&per_page=1')
            ->assertOk()
            ->assertJsonPath('data.0.company_name', 'Active Manufacturing')
            ->assertJsonPath('data.0.managers_count', 1)
            ->assertJsonPath('data.0.managers.0.email', 'manager@example.com')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.stats.total', 2)
            ->assertJsonPath('meta.stats.active', 1)
            ->assertJsonPath('meta.stats.inactive', 1)
            ->assertJsonPath('meta.stats.managers', 1);
    }

    public function test_super_admin_can_create_a_company_and_company_manager(): void
    {
        $permission = Permission::create([
            'name' => 'organization.manage',
            'guard_name' => 'web',
        ]);
        $role = Role::create([
            'name' => 'Super Admin',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permission);

        $admin = User::create([
            'name' => 'Super Administrator',
            'email' => 'admin@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);
        $admin->assignRole($role);

        $city = City::create([
            'name' => 'Addis Ababa',
            'country' => 'Ethiopia',
        ]);

        $response = $this->actingAs($admin)->postJson('/api/v1/organization/tenants', [
            'company_name' => 'Example Manufacturing',
            'industry_type' => 'Manufacturing',
            'city_id' => $city->id,
            'is_active' => true,
            'managers' => [[
                'name' => 'Company Manager',
                'email' => 'manager@example.com',
                'password' => 'secret123',
            ]],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.company_name', 'Example Manufacturing')
            ->assertJsonPath('data.managers_count', 1)
            ->assertJsonPath('data.managers.0.email', 'manager@example.com');

        $manager = User::where('email', 'manager@example.com')->firstOrFail();
        $this->assertSame('Example Manufacturing', $manager->tenant->company_name);
        $this->assertTrue(Hash::check('secret123', $manager->password));
        $this->assertTrue($manager->hasRole('Company Manager'));
    }
}
