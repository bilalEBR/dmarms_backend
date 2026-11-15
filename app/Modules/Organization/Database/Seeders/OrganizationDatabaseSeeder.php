<?php

namespace App\Modules\Organization\Database\Seeders;

use Illuminate\Database\Seeder;
use App\Modules\Organization\Models\City;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Department;

class OrganizationDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Seed Cities
        $addis = City::create(['name' => 'Addis Ababa', 'region' => 'Addis Ababa', 'country' => 'Ethiopia']);
        $hawassa = City::create(['name' => 'Hawassa', 'region' => 'Sidama', 'country' => 'Ethiopia']);
        $adama = City::create(['name' => 'Adama', 'region' => 'Oromia', 'country' => 'Ethiopia']);

        // 2. Seed Manufacturing Company (Tenant)
        $tenant = Tenant::create([
            'city_id' => $addis->id,
            'company_name' => 'Habesha Breweries S.C.',
            'industry_type' => 'Beverage & Bottling',
            'is_active' => true,
        ]);

        // 3. Seed Factory Plant
        $plant = Plant::create([
            'tenant_id' => $tenant->id,
            'city_id' => $hawassa->id,
            'plant_name' => 'Hawassa Bottling Plant',
            'code' => 'HWS-01',
            'is_active' => true,
        ]);

        // 4. Seed Plant Departments
        Department::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_name' => 'Bottling Line 1',
        ]);

        Department::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_name' => 'Packaging & Warehousing',
        ]);
    }
}