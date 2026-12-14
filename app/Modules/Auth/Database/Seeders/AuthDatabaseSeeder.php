<?php

namespace App\Modules\Auth\Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;
use Illuminate\Support\Facades\Hash;

class AuthDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Create the SRS Industrial Roles
        $roles = [
            'Super Admin',
            'Company Manager',
            'Plant Manager',
            'Technical Manager',
            'Shift Leader',
            'Store Officer',
            'Technician',
            'Production Operator',
        ];

        foreach ($roles as $roleName) {
            Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        }

        // 2. Seed Super Admin User (Global SaaS Level)
        $superAdmin = User::firstOrCreate(
            ['email' => 'admin@dmarms.com'],
            [
                'name' => 'Super Administrator',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $superAdmin->assignRole('Super Admin');

        // Seed Custom Super Admin requested by user
        $customSuperAdmin = User::firstOrCreate(
            ['email' => 'superadmin@test.com'],
            [
                'name' => 'Custom Super Admin',
                'password' => Hash::make('12345678'),
                'is_active' => true,
            ]
        );
        $customSuperAdmin->assignRole('Super Admin');

        // 3. Get Habesha Breweries Tenant & Hawassa Plant
        $tenant = Tenant::first();
        $plant = Plant::first();

        // 4. Seed Plant Manager for Habesha Breweries Hawassa Plant
        $plantManager = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Demeke Getaneh',
            'email' => 'manager@habesha.et',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $plantManager->assignRole('Plant Manager');

        // 5. Seed the remaining industrial roles (tenant/plant scoped)
        $companyManager = User::firstOrCreate(
            ['email' => 'company@habesha.et'],
            [
                'tenant_id' => $tenant->id,
                'name' => 'Abebe Kebede',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $companyManager->assignRole('Company Manager');

        $technicalManager = User::firstOrCreate(
            ['email' => 'technical@habesha.et'],
            [
                'tenant_id' => $tenant->id,
                'plant_id' => $plant->id,
                'name' => 'Yonas Tesfaye',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $technicalManager->assignRole('Technical Manager');

        $storeOfficer = User::firstOrCreate(
            ['email' => 'store@habesha.et'],
            [
                'tenant_id' => $tenant->id,
                'plant_id' => $plant->id,
                'name' => 'Marta Alemu',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $storeOfficer->assignRole('Store Officer');

        $technician = User::firstOrCreate(
            ['email' => 'technician@habesha.et'],
            [
                'tenant_id' => $tenant->id,
                'plant_id' => $plant->id,
                'name' => 'Kebede Mulu',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $technician->assignRole('Technician');

        $operator = User::firstOrCreate(
            ['email' => 'operator@habesha.et'],
            [
                'tenant_id' => $tenant->id,
                'plant_id' => $plant->id,
                'name' => 'Hana Girma',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $operator->assignRole('Production Operator');

        // 6. Seed the RBAC permission catalog + role/permission matrix
        $this->call(PermissionsSeeder::class);
    }
}