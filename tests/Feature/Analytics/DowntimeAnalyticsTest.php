<?php

namespace Tests\Feature\Analytics;

use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\User;
use App\Modules\Maintenance\Models\DowntimeRecord;
use App\Modules\Maintenance\Models\FaultCategory;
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

class DowntimeAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_downtime_analysis_aggregates_pareto_availability_and_live_feed(): void
    {
        Permission::findOrCreate('analytics.kpi.view', 'web');

        $city = City::create(['name' => 'Addis Ababa', 'region' => 'AA']);
        $tenant = Tenant::create([
            'company_name' => 'Downtime Mfg',
            'city_id' => $city->id,
            'industry_type' => 'Manufacturing',
            'status' => 'Active',
        ]);
        $plant = Plant::create([
            'tenant_id' => $tenant->id,
            'city_id' => $city->id,
            'plant_name' => 'Main Plant',
            'code' => 'DT-01',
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
            'name' => 'Extruders',
        ]);
        $asset = AssetItem::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_category_id' => $assetCategory->id,
            'name' => 'Extruder Line 1',
            'serial_number' => 'EX-01',
            'qr_code_uid' => 'QR-EX-01',
            'status' => 'Breakdown',
        ]);
        $faultCategory = FaultCategory::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Motor Overheat',
        ]);

        $role = Role::findOrCreate('Plant Manager', 'web');
        $role->givePermissionTo('analytics.kpi.view');

        $manager = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'DT Manager',
            'email' => 'dt@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $manager->assignRole($role);

        $tech = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Tech Dawit',
            'email' => 'techdt@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);

        $now = Carbon::now();

        // 1. Closed breakdown (120 mins = 2.0 hrs)
        $woClosed = WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $asset->id,
            'fault_category_id' => $faultCategory->id,
            'reported_by_user_id' => $manager->id,
            'assigned_tech_id' => $tech->id,
            'work_order_number' => 'WO-DT-1',
            'type' => 'Corrective_Breakdown',
            'priority' => 'High',
            'status' => WorkOrder::STATUS_COMPLETED,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'Motor overheated',
        ]);
        DowntimeRecord::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'asset_item_id' => $asset->id,
            'work_order_id' => $woClosed->id,
            'reported_by_user_id' => $manager->id,
            'downtime_category' => DowntimeRecord::CATEGORY_BREAKDOWN,
            'is_unplanned_failure' => true,
            'started_at' => $now->copy()->subDays(2),
            'ended_at' => $now->copy()->subDays(2)->addHours(2),
            'total_downtime_minutes' => 120,
        ]);

        // 2. Manual Utility Outage (180 mins = 3.0 hrs)
        DowntimeRecord::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'reported_by_user_id' => $manager->id,
            'downtime_category' => DowntimeRecord::CATEGORY_UTILITY,
            'utility_type' => 'Power_Outage',
            'is_unplanned_failure' => false,
            'started_at' => $now->copy()->subDays(1),
            'ended_at' => $now->copy()->subDays(1)->addHours(3),
            'total_downtime_minutes' => 180,
        ]);

        // 3. Active Breakdown (started 60 mins ago, ended_at = null -> appears in live_feed)
        $woOpen = WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $asset->id,
            'fault_category_id' => $faultCategory->id,
            'reported_by_user_id' => $manager->id,
            'assigned_tech_id' => $tech->id,
            'work_order_number' => 'WO-DT-LIVE',
            'type' => 'Corrective_Breakdown',
            'priority' => 'Critical',
            'status' => WorkOrder::STATUS_IN_PROGRESS,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'Active stoppage',
        ]);
        DowntimeRecord::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'asset_item_id' => $asset->id,
            'work_order_id' => $woOpen->id,
            'reported_by_user_id' => $manager->id,
            'downtime_category' => DowntimeRecord::CATEGORY_BREAKDOWN,
            'is_unplanned_failure' => true,
            'started_at' => $now->copy()->subMinutes(60),
            'ended_at' => null,
        ]);

        // Total: 2h + 3h + 1h = 6.0 hrs; 1 asset * 30d * 24h = 720h -> availability 99.2%
        $response = $this->actingAs($manager, 'sanctum')
            ->getJson('/api/v1/analytics/downtime-analysis?days=30');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.total_downtime_hours', 6)
            ->assertJsonPath('data.breakdown_hours', 3)
            ->assertJsonPath('data.utility_other_hours', 3)
            ->assertJsonPath('data.availability_percent', 99.2)
            ->assertJsonPath('data.live_meta.total', 1)
            ->assertJsonPath('data.live_feed.0.asset_name', 'Extruder Line 1')
            ->assertJsonPath('data.live_feed.0.severity', 'Critical')
            ->assertJsonPath('data.live_feed.0.assigned_tech_name', 'Tech Dawit');

        $pareto = $response->json('data.pareto');
        $this->assertCount(2, $pareto);
        $this->assertEquals(100, $pareto[1]['cumulative_percent']);
    }
}

