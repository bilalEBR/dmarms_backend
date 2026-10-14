<?php

namespace App\Modules\Asset\Database\Seeders;

use Illuminate\Database\Seeder;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Department;
use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Asset\Models\Subsystem;

class AssetDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Fetch existing Tenant, Plant, and Department from Organization module
        $tenant = Tenant::first();
        $plant = Plant::first();
        $department = Department::first();

        // 1. Seed Asset Categories
        $bottlingCategory = AssetCategory::create([
            'tenant_id' => $tenant->id,
            'name' => 'Bottling & Washing Machinery',
            'description' => 'Industrial high-speed bottle washing and filling lines.',
            'is_active' => true,
        ]);

        $electricalCategory = AssetCategory::create([
            'tenant_id' => $tenant->id,
            'name' => 'Electrical & Power Systems',
            'description' => 'Heavy-duty industrial motors, transformers, and drives.',
            'is_active' => true,
        ]);

        // 2. Seed Real Machinery (Asset Items)
        $machine1 = AssetItem::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_category_id' => $bottlingCategory->id,
            'name' => 'Krones Lavatec Bottle Washer',
            'manufacturer' => 'Krones',
            'model_number' => 'LVT-2000',
            'serial_number' => 'KRN-BW-8829',
            'qr_code_uid' => 'QR-HWS-BW01',
            'status' => 'Operating',
            'criticality_level' => 'High',
            'installation_date' => '2022-03-15',
            'purchase_cost' => 4500000.00,
        ]);

        $machine2 = AssetItem::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_category_id' => $electricalCategory->id,
            'name' => 'Siemens MasterDrive Boiler Motor',
            'manufacturer' => 'Siemens',
            'model_number' => 'SMS-55KW',
            'serial_number' => 'SMS-MOT-9912',
            'qr_code_uid' => 'QR-HWS-MOT02',
            'status' => 'Operating',
            'criticality_level' => 'Medium',
            'installation_date' => '2023-01-10',
            'purchase_cost' => 850000.00,
        ]);

        // 3. Seed Subsystems for Machine 1
        Subsystem::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'asset_item_id' => $machine1->id,
            'name' => 'Main Drive Hydraulic Pump',
            'code' => 'HYD-PMP-01',
            'description' => 'Primary hydraulic pump powering bottle carrier chains.',
            'is_active' => true,
        ]);

        Subsystem::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'asset_item_id' => $machine1->id,
            'name' => 'Caustic Spray Nozzle Assembly',
            'code' => 'SPRY-NZL-02',
            'description' => 'High-pressure chemical wash spray nozzles.',
            'is_active' => true,
        ]);
    }
}