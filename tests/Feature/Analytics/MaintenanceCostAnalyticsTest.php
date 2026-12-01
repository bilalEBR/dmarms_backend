<?php

namespace Tests\Feature\Analytics;

use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\User;
use App\Modules\Inventory\Models\SparePart;
use App\Modules\Inventory\Models\SparePartCategory;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Maintenance\Models\WorkOrderSparePart;
use App\Modules\Organization\Models\City;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MaintenanceCostAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_asset_cost_calculates_imported_vs_local_parts_and_flags_partial_cost_data(): void
    {
        Permission::findOrCreate('analytics.cost.view', 'web');

        $city = City::create(['name' => 'Addis Ababa', 'region' => 'AA']);
        $tenant = Tenant::create([
            'company_name' => 'Cost Mfg',
            'city_id' => $city->id,
            'industry_type' => 'Manufacturing',
            'status' => 'Active',
        ]);
        $plant = Plant::create([
            'tenant_id' => $tenant->id,
            'city_id' => $city->id,
            'plant_name' => 'Main Plant',
            'code' => 'CP-01',
            'is_active' => true,
        ]);
        $department = Department::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_name' => 'Production',
        ]);
        $assetCategory = AssetCategory::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Compressors',
        ]);
        $asset = AssetItem::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_category_id' => $assetCategory->id,
            'name' => 'Air Compressor 1',
            'serial_number' => 'AC-01',
            'qr_code_uid' => 'QR-AC-01',
            'status' => 'Operating',
            'purchase_cost' => 10000,
        ]);

        $role = Role::findOrCreate('Plant Manager', 'web');
        $role->givePermissionTo('analytics.cost.view');

        $manager = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Cost Manager',
            'email' => 'cost@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $manager->assignRole($role);

        $partCat = SparePartCategory::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Bearings',
        ]);
        $importedPart = SparePart::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'spare_part_category_id' => $partCat->id,
            'part_name' => 'SKF Bearing',
            'stock_quantity' => 10,
            'minimum_stock_level' => 2,
            'unit_cost' => 3000,
            'is_imported' => true,
        ]);
        $localPart = SparePart::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'spare_part_category_id' => $partCat->id,
            'part_name' => 'Local Belt',
            'stock_quantity' => 10,
            'minimum_stock_level' => 2,
            'unit_cost' => 1000,
            'is_imported' => false,
        ]);
        $unpricedPart = SparePart::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'spare_part_category_id' => $partCat->id,
            'part_name' => 'Misc Bolt',
            'stock_quantity' => 50,
            'minimum_stock_level' => 5,
            'unit_cost' => 0,
            'is_imported' => false,
        ]);

        $workOrder = WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $asset->id,
            'reported_by_user_id' => $manager->id,
            'work_order_number' => 'WO-COST-1',
            'type' => 'Corrective_Breakdown',
            'priority' => 'High',
            'status' => WorkOrder::STATUS_COMPLETED,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'Bearing seized',
        ]);

        // 2 * 3000 = 6000 ETB imported
        WorkOrderSparePart::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'work_order_id' => $workOrder->id,
            'spare_part_id' => $importedPart->id,
            'quantity_used' => 2,
            'unit_cost' => 3000,
            'total_cost' => 6000,
        ]);

        // 1 * 1000 = 1000 ETB local
        WorkOrderSparePart::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'work_order_id' => $workOrder->id,
            'spare_part_id' => $localPart->id,
            'quantity_used' => 1,
            'unit_cost' => 1000,
            'total_cost' => 1000,
        ]);

        // Missing unit cost -> triggers has_partial_cost_data
        WorkOrderSparePart::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'work_order_id' => $workOrder->id,
            'spare_part_id' => $unpricedPart->id,
            'quantity_used' => 4,
            'unit_cost' => 0,
            'total_cost' => 0,
        ]);

        $response = $this->actingAs($manager, 'sanctum')
            ->getJson('/api/v1/analytics/asset-cost?days=30');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.currency', 'ETB')
            ->assertJsonPath('data.total_cost', 7000)
            ->assertJsonPath('data.imported_cost', 6000)
            ->assertJsonPath('data.local_cost', 1000)
            ->assertJsonPath('data.has_partial_cost_data', true)
            ->assertJsonPath('data.missing_unit_cost_count', 1);

        $watchlist = $response->json('data.repair_vs_replace_watchlist');
        $this->assertCount(1, $watchlist);
        $this->assertEquals(70, $watchlist[0]['cost_ratio_percent']);
        $this->assertSame('REPLACE_RECOMMENDED', $watchlist[0]['recommendation']);
        $this->assertSame(1, $response->json('data.watchlist_meta.total'));
        $this->assertSame(1, $response->json('data.watchlist_meta.unfiltered_total'));

        $filtered = $this->actingAs($manager, 'sanctum')
            ->getJson('/api/v1/analytics/asset-cost?days=30&search=Compressor&watchlist_status=MAINTAIN');
        $filtered->assertOk()
            ->assertJsonPath('data.watchlist_meta.total', 0)
            ->assertJsonPath('data.watchlist_meta.unfiltered_total', 1);
    }
}

