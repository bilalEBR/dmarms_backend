<?php

namespace Tests\Feature\Analytics;

use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\User;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Organization\Models\City;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MtbfAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_mtbf_calculates_operating_hours_ranks_least_reliable_assets_and_excludes_rejected(): void
    {
        Permission::findOrCreate('analytics.kpi.view', 'web');

        $city = City::create(['name' => 'Addis Ababa', 'region' => 'AA']);
        $tenant = Tenant::create([
            'company_name' => 'MTBF Mfg',
            'city_id' => $city->id,
            'industry_type' => 'Manufacturing',
            'status' => 'Active',
        ]);
        $plant = Plant::create([
            'tenant_id' => $tenant->id,
            'city_id' => $city->id,
            'plant_name' => 'Main Plant',
            'code' => 'MP-01',
            'is_active' => true,
        ]);
        $department = Department::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_name' => 'Packaging',
        ]);
        $catFiller = AssetCategory::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Fillers',
        ]);
        $catBoiler = AssetCategory::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Boilers',
        ]);

        $filler = AssetItem::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_category_id' => $catFiller->id,
            'name' => 'Bottle Filler 1',
            'serial_number' => 'BF-01',
            'qr_code_uid' => 'QR-BF-01',
            'status' => 'Operating',
        ]);
        $boiler = AssetItem::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_category_id' => $catBoiler->id,
            'name' => 'Steam Boiler 1',
            'serial_number' => 'SB-01',
            'qr_code_uid' => 'QR-SB-01',
            'status' => 'Operating',
        ]);

        $role = Role::findOrCreate('Plant Manager', 'web');
        $role->givePermissionTo('analytics.kpi.view');

        $manager = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'PM',
            'email' => 'pm-mtbf@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $manager->assignRole($role);

        $now = Carbon::now();

        // Filler: 2 breakdowns of 120 mins each = 240 mins (4 hrs) downtime -> (720 - 4)/2 = 358 hrs
        WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $filler->id,
            'reported_by_user_id' => $manager->id,
            'work_order_number' => 'WO-MTBF-1',
            'type' => 'Corrective_Breakdown',
            'priority' => 'High',
            'status' => WorkOrder::STATUS_COMPLETED,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'Valve jam',
            'downtime_start_at' => $now->copy()->subDays(5),
            'mttr_minutes' => 120,
        ]);
        WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $filler->id,
            'reported_by_user_id' => $manager->id,
            'work_order_number' => 'WO-MTBF-2',
            'type' => 'Corrective_Breakdown',
            'priority' => 'High',
            'status' => WorkOrder::STATUS_IN_PROGRESS,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'Seal leak',
            'downtime_start_at' => $now->copy()->subDays(2),
            'mttr_minutes' => 120,
        ]);

        // Boiler: 1 breakdown of 60 mins = 1 hr -> (720 - 1)/1 = 719 hrs
        WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $boiler->id,
            'reported_by_user_id' => $manager->id,
            'work_order_number' => 'WO-MTBF-3',
            'type' => 'Corrective_Breakdown',
            'priority' => 'Medium',
            'status' => WorkOrder::STATUS_COMPLETED,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'Pressure drop',
            'downtime_start_at' => $now->copy()->subDays(4),
            'mttr_minutes' => 60,
        ]);

        // Excluded: Rejected breakdown
        WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $boiler->id,
            'reported_by_user_id' => $manager->id,
            'work_order_number' => 'WO-MTBF-REJ',
            'type' => 'Corrective_Breakdown',
            'priority' => 'Low',
            'status' => WorkOrder::STATUS_REJECTED,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'False alarm',
            'downtime_start_at' => $now->copy()->subDays(3),
            'mttr_minutes' => 600,
        ]);

        // Plant total: 30d * 24h = 720h (not multiplied by asset count); downtime = 5h; operating = 715h; 3 failures -> 238.3 hrs (GOOD)
        $response = $this->actingAs($manager, 'sanctum')
            ->getJson('/api/v1/analytics/mtbf?days=30');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.asset_count', 2)
            ->assertJsonPath('data.failure_count', 3)
            ->assertJsonPath('data.downtime_hours', 5)
            ->assertJsonPath('data.operating_hours', 715)
            ->assertJsonPath('data.mtbf_hours', 238.3)
            ->assertJsonPath('data.reliability_rating', 'GOOD');

        $leastReliable = $response->json('data.least_reliable_assets');
        $this->assertCount(2, $leastReliable);
        $this->assertSame('Bottle Filler 1', $leastReliable[0]['name']);
        $this->assertEquals(358, $leastReliable[0]['mtbf_hours']);
        $this->assertSame('Steam Boiler 1', $leastReliable[1]['name']);
        $this->assertEquals(719, $leastReliable[1]['mtbf_hours']);
    }
}

