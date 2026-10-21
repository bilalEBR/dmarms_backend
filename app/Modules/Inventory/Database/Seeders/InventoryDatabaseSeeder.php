<?php

namespace App\Modules\Inventory\Database\Seeders;

use Illuminate\Database\Seeder;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;
use App\Modules\Auth\Models\User;
use App\Modules\Inventory\Models\SparePart;
use App\Modules\Inventory\Models\SparePartCategory;
use App\Modules\Inventory\Models\StockTransaction;

class InventoryDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::first();
        $plant = Plant::first();
        $user = User::where('email', 'manager@habesha.et')->first();

        $hydraulic = SparePartCategory::firstOrCreate(
            ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'name' => 'Hydraulic'],
            ['description' => 'Hydraulic system spare parts', 'is_active' => true],
        );
        $electrical = SparePartCategory::firstOrCreate(
            ['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'name' => 'Electrical'],
            ['description' => 'Electrical and control spare parts', 'is_active' => true],
        );

        // 1. Seed Spare Part 1: LOW STOCK (Triggers Forex Warning Alert!)
        $part1 = SparePart::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'part_name' => 'Hydraulic Valve O-Ring Seal 50mm',
            'part_number' => 'SP-HYD-9901',
            'spare_part_category_id' => $hydraulic->id,
            'stock_quantity' => 2,            // 🔴 Low Stock (Threshold is 10)
            'minimum_stock_level' => 10,
            'unit_cost' => 450.00,
            'is_imported' => true,
            'lead_time_months' => 6,           // 6-Month Forex Lead-Time Buffer
        ]);

        // 2. Seed Spare Part 2: HEALTHY STOCK
        $part2 = SparePart::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'part_name' => 'Siemens 55KW Motor Carbon Brushes',
            'part_number' => 'SP-ELEC-4410',
            'spare_part_category_id' => $electrical->id,
            'stock_quantity' => 25,           // 🟢 Healthy Stock
            'minimum_stock_level' => 5,
            'unit_cost' => 1200.00,
            'is_imported' => true,
            'lead_time_months' => 4,
        ]);

        // 3. Seed Stock Transaction
        StockTransaction::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'spare_part_id' => $part1->id,
            'user_id' => $user->id,
            'transaction_type' => 'Stock-In',
            'quantity' => 2,
            'reference_note' => 'Initial inventory count',
        ]);
    }
}