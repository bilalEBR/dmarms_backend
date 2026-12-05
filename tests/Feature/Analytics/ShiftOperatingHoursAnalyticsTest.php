<?php

namespace Tests\Feature\Analytics;

use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\GroupShiftSchedule;
use App\Modules\Auth\Models\ShiftGroup;
use App\Modules\Auth\Models\ShiftTemplate;
use App\Modules\Auth\Models\User;
use App\Modules\Maintenance\Models\DowntimeRecord;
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

class ShiftOperatingHoursAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_mtbf_and_downtime_use_daily_shift_roster_operating_hours(): void
    {
        Permission::findOrCreate('analytics.kpi.view', 'web');

        $role = Role::findOrCreate('Plant Manager', 'web');
        $role->givePermissionTo('analytics.kpi.view');

        $city = City::create(['name' => 'Addis Ababa', 'region' => 'AA']);
        $tenant = Tenant::create([
            'company_name' => 'Shift Hours Mfg',
            'city_id' => $city->id,
            'industry_type' => 'Manufacturing',
            'status' => 'Active',
        ]);
        $plant = Plant::create([
            'tenant_id' => $tenant->id,
            'city_id' => $city->id,
            'plant_name' => 'Shift Plant',
            'code' => 'SP-01',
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
            'name' => 'Press 1',
            'serial_number' => 'P-01',
            'qr_code_uid' => 'QR-P-01',
            'status' => 'Operating',
        ]);

        $manager = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'PM',
            'email' => 'pm-shift-hours@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $manager->assignRole($role);

        $groupA = ShiftGroup::create(['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'name' => 'Group A', 'code' => 'A', 'color' => '#2563eb', 'is_active' => true]);
        $afternoon = ShiftTemplate::create(['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'shift_name' => 'Afternoon', 'start_time' => '08:00:00', 'end_time' => '16:00:00', 'is_active' => true]);
        $night = ShiftTemplate::create(['tenant_id' => $tenant->id, 'plant_id' => $plant->id, 'shift_name' => 'Night', 'start_time' => '16:00:00', 'end_time' => '00:00:00', 'is_active' => true]);

        $today = Carbon::now()->toDateString();
        $yesterday = Carbon::now()->subDay()->toDateString();

        // Today: 8h shift; Yesterday: 8h shift -> Total scheduled operating time = 16.0h
        GroupShiftSchedule::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'shift_group_id' => $groupA->id,
            'shift_template_id' => $afternoon->id,
            'schedule_date' => $today,
            'is_rest_day' => false,
        ]);
        GroupShiftSchedule::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'shift_group_id' => $groupA->id,
            'shift_template_id' => $night->id,
            'schedule_date' => $yesterday,
            'is_rest_day' => false,
        ]);

        // 1 breakdown of 240 mins (4.0 hrs) -> Net operating = 12.0 hrs, Availability = (16 - 4) / 16 = 75.0%
        $wo = WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $asset->id,
            'reported_by_user_id' => $manager->id,
            'work_order_number' => 'WO-SH-1',
            'type' => 'Corrective_Breakdown',
            'priority' => 'High',
            'status' => WorkOrder::STATUS_COMPLETED,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'Belt snap',
            'downtime_start_at' => Carbon::now()->subHours(6),
            'mttr_minutes' => 240,
        ]);
        DowntimeRecord::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'asset_item_id' => $asset->id,
            'work_order_id' => $wo->id,
            'reported_by_user_id' => $manager->id,
            'downtime_category' => DowntimeRecord::CATEGORY_BREAKDOWN,
            'is_unplanned_failure' => true,
            'started_at' => Carbon::now()->subHours(6),
            'ended_at' => Carbon::now()->subHours(2),
            'total_downtime_minutes' => 240,
        ]);

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/v1/analytics/mtbf?days=30')
            ->assertOk()
            ->assertJsonPath('data.operating_hours_source', 'shift_roster')
            ->assertJsonPath('data.scheduled_operating_hours', 16)
            ->assertJsonPath('data.operating_hours', 12)
            ->assertJsonPath('data.mtbf_hours', 12);

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/v1/analytics/downtime-analysis?days=30')
            ->assertOk()
            ->assertJsonPath('data.operating_hours_source', 'shift_roster')
            ->assertJsonPath('data.scheduled_hours', 16)
            ->assertJsonPath('data.availability_percent', 75);
    }
}

