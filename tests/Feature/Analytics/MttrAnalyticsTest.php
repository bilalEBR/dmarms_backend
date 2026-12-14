<?php

namespace Tests\Feature\Analytics;

use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\GroupShiftSchedule;
use App\Modules\Auth\Models\ShiftGroup;
use App\Modules\Auth\Models\ShiftTemplate;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserShiftSchedule;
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

class MttrAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_mttr_counts_only_completed_corrective_breakdowns_and_groups_by_shift_group(): void
    {
        Permission::findOrCreate('analytics.kpi.view', 'web');

        $city = City::create(['name' => 'Addis Ababa', 'region' => 'AA']);
        $tenant = Tenant::create(['company_name' => 'Acme Mfg', 'city_id' => $city->id, 'industry_type' => 'Manufacturing', 'status' => 'Active']);
        $plant = Plant::create([
            'tenant_id' => $tenant->id,
            'city_id' => $city->id,
            'plant_name' => 'Addis Plant',
            'code' => 'ADD-01',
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
            'name' => 'Presses',
        ]);
        $asset = AssetItem::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_category_id' => $assetCategory->id,
            'name' => 'Hydraulic Press 1',
            'serial_number' => 'HP-001',
            'qr_code_uid' => 'QR-HP-001',
            'status' => 'Operating',
        ]);
        $faultCategory = FaultCategory::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Hydraulic Leak',
        ]);

        $shiftA = ShiftGroup::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Shift A',
            'code' => 'SHIFT-A',
            'color' => '#2563eb',
            'is_active' => true,
        ]);

        $role = Role::findOrCreate('Plant Manager', 'web');
        $role->givePermissionTo('analytics.kpi.view');

        $manager = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Plant Manager',
            'email' => 'pm@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $manager->assignRole($role);

        $techA = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'shift_group_id' => $shiftA->id,
            'name' => 'Tech Alpha',
            'email' => 'tech@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);

        $now = Carbon::now();

        // 1. Completed breakdown assigned to Shift A (60 mins)
        WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $asset->id,
            'fault_category_id' => $faultCategory->id,
            'reported_by_user_id' => $manager->id,
            'assigned_tech_id' => $techA->id,
            'work_order_number' => 'WO-1001',
            'type' => 'Corrective_Breakdown',
            'priority' => 'High',
            'status' => WorkOrder::STATUS_COMPLETED,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'Seal burst',
            'mttr_minutes' => 60,
            'closed_at' => $now->copy()->subDays(2),
        ]);

        // 2. Completed breakdown with no assigned technician (30 mins -> "Unassigned")
        WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $asset->id,
            'reported_by_user_id' => $manager->id,
            'assigned_tech_id' => null,
            'work_order_number' => 'WO-1002',
            'type' => 'Corrective_Breakdown',
            'priority' => 'Medium',
            'status' => WorkOrder::STATUS_COMPLETED,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'Sensor fault',
            'mttr_minutes' => 30,
            'closed_at' => $now->copy()->subDays(1),
        ]);

        // 3. Previous period completed breakdown (90 mins -> 45 vs 90 = -50.0% change)
        WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $asset->id,
            'reported_by_user_id' => $manager->id,
            'assigned_tech_id' => $techA->id,
            'work_order_number' => 'WO-1000',
            'type' => 'Corrective_Breakdown',
            'priority' => 'High',
            'status' => WorkOrder::STATUS_COMPLETED,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'Old fault',
            'mttr_minutes' => 90,
            'closed_at' => $now->copy()->subDays(40),
        ]);

        // 4. Excluded: Preventive_Scheduled work order
        WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $asset->id,
            'reported_by_user_id' => $manager->id,
            'assigned_tech_id' => $techA->id,
            'work_order_number' => 'WO-PM-1',
            'type' => 'Preventive_Scheduled',
            'priority' => 'Low',
            'status' => WorkOrder::STATUS_COMPLETED,
            'source' => WorkOrder::SOURCE_PM,
            'requires_downtime' => true,
            'issue_description' => 'PM',
            'mttr_minutes' => 120,
            'closed_at' => $now->copy()->subDays(1),
        ]);

        // 5. Excluded: In-Progress breakdown
        WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $asset->id,
            'reported_by_user_id' => $manager->id,
            'assigned_tech_id' => $techA->id,
            'work_order_number' => 'WO-OPEN-1',
            'type' => 'Corrective_Breakdown',
            'priority' => 'High',
            'status' => WorkOrder::STATUS_IN_PROGRESS,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'Still broken',
        ]);

        // 6. Excluded: Manual non-breakdown DowntimeRecord
        DowntimeRecord::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'reported_by_user_id' => $manager->id,
            'downtime_category' => DowntimeRecord::CATEGORY_UTILITY,
            'utility_type' => 'Power_Outage',
            'is_unplanned_failure' => false,
            'started_at' => $now->copy()->subHours(3),
            'ended_at' => $now->copy()->subHours(1),
            'total_downtime_minutes' => 120,
        ]);

        $response = $this->actingAs($manager, 'sanctum')
            ->getJson('/api/v1/analytics/mttr?days=30');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.has_sufficient_data', true)
            ->assertJsonPath('data.completed_repairs', 2)
            ->assertJsonPath('data.total_downtime_minutes', 90)
            ->assertJsonPath('data.mttr_minutes', 45)
            ->assertJsonPath('data.previous_mttr_minutes', 90)
            ->assertJsonPath('data.change_percent', -50);

        $shiftGroups = collect($response->json('data.by_shift_group'));
        $this->assertEquals(60, $shiftGroups->firstWhere('name', 'Shift A')['mttr_minutes']);
        $this->assertEquals(30, $shiftGroups->firstWhere('name', 'Unassigned')['mttr_minutes']);
    }

    public function test_mttr_returns_insufficient_data_flag_when_no_completed_repairs_exist(): void
    {
        Permission::findOrCreate('analytics.kpi.view', 'web');

        $city = City::create(['name' => 'Hawassa', 'region' => 'SI']);
        $tenant = Tenant::create(['company_name' => 'Empty Mfg', 'city_id' => $city->id, 'industry_type' => 'Manufacturing', 'status' => 'Active']);
        $plant = Plant::create([
            'tenant_id' => $tenant->id,
            'city_id' => $city->id,
            'plant_name' => 'Hawassa Plant',
            'code' => 'HAW-01',
            'is_active' => true,
        ]);

        $manager = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Hawassa Manager',
            'email' => 'hawassa@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $role = Role::findOrCreate('Plant Manager', 'web');
        $role->givePermissionTo('analytics.kpi.view');
        $manager->assignRole($role);

        $response = $this->actingAs($manager, 'sanctum')
            ->getJson('/api/v1/analytics/mttr?days=30');

        $response->assertOk()
            ->assertJsonPath('data.has_sufficient_data', false)
            ->assertJsonPath('data.completed_repairs', 0)
            ->assertJsonPath('data.mttr_minutes', 0)
            ->assertJsonPath('data.change_percent', null);
    }

    public function test_mttr_attributes_replacement_technician_repair_to_covered_shift_group(): void
    {
        Permission::findOrCreate('analytics.kpi.view', 'web');

        $city = City::create(['name' => 'Adama', 'region' => 'OR']);
        $tenant = Tenant::create(['company_name' => 'Cover Mfg', 'city_id' => $city->id, 'industry_type' => 'Manufacturing', 'status' => 'Active']);
        $plant = Plant::create([
            'tenant_id' => $tenant->id,
            'city_id' => $city->id,
            'plant_name' => 'Adama Plant',
            'code' => 'ADA-01',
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
            'name' => 'Mixers',
        ]);
        $asset = AssetItem::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_category_id' => $assetCategory->id,
            'name' => 'Mixer 1',
            'serial_number' => 'MX-001',
            'qr_code_uid' => 'QR-MX-001',
            'status' => 'Operating',
        ]);

        $role = Role::findOrCreate('Plant Manager', 'web');
        $role->givePermissionTo('analytics.kpi.view');

        $manager = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Adama Manager',
            'email' => 'adama@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $manager->assignRole($role);

        $shiftA = ShiftGroup::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Shift A',
            'code' => 'SHIFT-A',
            'color' => '#2563eb',
            'is_active' => true,
        ]);
        $shiftB = ShiftGroup::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Shift B',
            'code' => 'SHIFT-B',
            'color' => '#16a34a',
            'is_active' => true,
        ]);

        $morningShift = ShiftTemplate::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'shift_name' => 'Morning Shift',
            'start_time' => '06:00:00',
            'end_time' => '14:00:00',
            'is_active' => true,
        ]);

        $techB = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'shift_group_id' => $shiftB->id,
            'name' => 'Tech Beta',
            'email' => 'techb@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);

        $repairTime = Carbon::now()->subDays(1);
        $repairDate = $repairTime->toDateString();

        // Shift A is scheduled on Morning Shift on $repairDate
        GroupShiftSchedule::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'shift_group_id' => $shiftA->id,
            'shift_template_id' => $morningShift->id,
            'schedule_date' => $repairDate,
            'is_rest_day' => false,
        ]);

        // Tech B (from Shift B) temporarily covers Morning Shift on $repairDate
        UserShiftSchedule::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'user_id' => $techB->id,
            'shift_template_id' => $morningShift->id,
            'work_date' => $repairDate,
            'is_rest_day' => false,
        ]);

        WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $asset->id,
            'reported_by_user_id' => $manager->id,
            'assigned_tech_id' => $techB->id,
            'work_order_number' => 'WO-COVER-1',
            'type' => 'Corrective_Breakdown',
            'priority' => 'High',
            'status' => WorkOrder::STATUS_COMPLETED,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'Covered repair',
            'mttr_minutes' => 50,
            'closed_at' => $repairTime,
        ]);

        $response = $this->actingAs($manager, 'sanctum')
            ->getJson('/api/v1/analytics/mttr?days=30');

        $response->assertOk();
        $shiftGroups = collect($response->json('data.by_shift_group'));

        $this->assertNotNull($shiftGroups->firstWhere('name', 'Shift A'));
        $this->assertEquals(50, $shiftGroups->firstWhere('name', 'Shift A')['mttr_minutes']);
        $this->assertNull($shiftGroups->firstWhere('name', 'Shift B'));
    }
}
