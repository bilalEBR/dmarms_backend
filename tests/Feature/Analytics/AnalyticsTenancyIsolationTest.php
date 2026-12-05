<?php

namespace Tests\Feature\Analytics;

use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\GroupShiftSchedule;
use App\Modules\Auth\Models\ShiftGroup;
use App\Modules\Auth\Models\ShiftTemplate;
use App\Modules\Auth\Models\User;
use App\Modules\Inventory\Models\SparePart;
use App\Modules\Inventory\Models\SparePartCategory;
use App\Modules\Maintenance\Models\DowntimeRecord;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Maintenance\Models\WorkOrderSparePart;
use App\Modules\Organization\Models\City;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AnalyticsTenancyIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_analytics_enforces_strict_cross_tenant_and_cross_plant_isolation(): void
    {
        Permission::findOrCreate('analytics.kpi.view', 'web');
        Permission::findOrCreate('analytics.cost.view', 'web');

        $companyRole = Role::findOrCreate('Company Manager', 'web');
        $companyRole->givePermissionTo(['analytics.kpi.view', 'analytics.cost.view']);

        $plantRole = Role::findOrCreate('Plant Manager', 'web');
        $plantRole->givePermissionTo(['analytics.kpi.view', 'analytics.cost.view']);

        $city = City::create(['name' => 'Addis Ababa', 'region' => 'AA']);

        // Tenant A with Plant A1 & Plant A2
        $tenantA = Tenant::create([
            'company_name' => 'Tenant Alpha',
            'city_id' => $city->id,
            'industry_type' => 'Manufacturing',
            'status' => 'Active',
        ]);
        $plantA1 = Plant::create([
            'tenant_id' => $tenantA->id,
            'city_id' => $city->id,
            'plant_name' => 'Alpha Plant 1',
            'code' => 'A1',
            'is_active' => true,
        ]);
        $plantA2 = Plant::create([
            'tenant_id' => $tenantA->id,
            'city_id' => $city->id,
            'plant_name' => 'Alpha Plant 2',
            'code' => 'A2',
            'is_active' => true,
        ]);

        // Tenant B with Plant B1
        $tenantB = Tenant::create([
            'company_name' => 'Tenant Beta',
            'city_id' => $city->id,
            'industry_type' => 'Manufacturing',
            'status' => 'Active',
        ]);
        $plantB1 = Plant::create([
            'tenant_id' => $tenantB->id,
            'city_id' => $city->id,
            'plant_name' => 'Beta Plant 1',
            'code' => 'B1',
            'is_active' => true,
        ]);

        $deptA1 = Department::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA1->id, 'department_name' => 'Prod A1']);
        $deptA2 = Department::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA2->id, 'department_name' => 'Prod A2']);

        $catA1 = AssetCategory::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA1->id, 'name' => 'Cat A1']);
        $catA2 = AssetCategory::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA2->id, 'name' => 'Cat A2']);

        $assetA1 = AssetItem::create([
            'tenant_id' => $tenantA->id,
            'plant_id' => $plantA1->id,
            'department_id' => $deptA1->id,
            'asset_category_id' => $catA1->id,
            'name' => 'Alpha1 Machine',
            'serial_number' => 'A1-01',
            'qr_code_uid' => 'QR-A1-01',
            'status' => 'Operating',
            'purchase_cost' => 10000,
        ]);
        $assetA2 = AssetItem::create([
            'tenant_id' => $tenantA->id,
            'plant_id' => $plantA2->id,
            'department_id' => $deptA2->id,
            'asset_category_id' => $catA2->id,
            'name' => 'Alpha2 Machine',
            'serial_number' => 'A2-01',
            'qr_code_uid' => 'QR-A2-01',
            'status' => 'Operating',
            'purchase_cost' => 10000,
        ]);

        $pmA1 = User::create([
            'tenant_id' => $tenantA->id,
            'plant_id' => $plantA1->id,
            'name' => 'PM A1',
            'email' => 'pma1@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $pmA1->assignRole($plantRole);

        $cmB = User::create([
            'tenant_id' => $tenantB->id,
            'plant_id' => null,
            'name' => 'CM Beta',
            'email' => 'cmb@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $cmB->assignRole($companyRole);

        $now = Carbon::now();

        // Seed data in Plant A1 (60m repair, 1000 ETB) and Plant A2 (180m repair, 5000 ETB)
        $woA1 = WorkOrder::create([
            'tenant_id' => $tenantA->id,
            'plant_id' => $plantA1->id,
            'department_id' => $deptA1->id,
            'asset_item_id' => $assetA1->id,
            'reported_by_user_id' => $pmA1->id,
            'work_order_number' => 'WO-A1',
            'type' => 'Corrective_Breakdown',
            'priority' => 'High',
            'status' => WorkOrder::STATUS_COMPLETED,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'A1 fault',
            'downtime_start_at' => $now->copy()->subDays(1),
            'mttr_minutes' => 60,
            'closed_at' => $now->copy()->subDays(1)->addHour(),
        ]);
        $woA2 = WorkOrder::create([
            'tenant_id' => $tenantA->id,
            'plant_id' => $plantA2->id,
            'department_id' => $deptA2->id,
            'asset_item_id' => $assetA2->id,
            'reported_by_user_id' => $pmA1->id,
            'work_order_number' => 'WO-A2',
            'type' => 'Corrective_Breakdown',
            'priority' => 'Critical',
            'status' => WorkOrder::STATUS_COMPLETED,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'A2 fault',
            'downtime_start_at' => $now->copy()->subDays(1),
            'mttr_minutes' => 180,
            'closed_at' => $now->copy()->subDays(1)->addHours(3),
        ]);

        DowntimeRecord::create([
            'tenant_id' => $tenantA->id,
            'plant_id' => $plantA1->id,
            'asset_item_id' => $assetA1->id,
            'work_order_id' => $woA1->id,
            'reported_by_user_id' => $pmA1->id,
            'downtime_category' => DowntimeRecord::CATEGORY_BREAKDOWN,
            'is_unplanned_failure' => true,
            'started_at' => $now->copy()->subDays(1),
            'ended_at' => $now->copy()->subDays(1)->addHour(),
            'total_downtime_minutes' => 60,
        ]);
        DowntimeRecord::create([
            'tenant_id' => $tenantA->id,
            'plant_id' => $plantA2->id,
            'asset_item_id' => $assetA2->id,
            'work_order_id' => $woA2->id,
            'reported_by_user_id' => $pmA1->id,
            'downtime_category' => DowntimeRecord::CATEGORY_BREAKDOWN,
            'is_unplanned_failure' => true,
            'started_at' => $now->copy()->subDays(1),
            'ended_at' => $now->copy()->subDays(1)->addHours(3),
            'total_downtime_minutes' => 180,
        ]);

        $partCatA1 = SparePartCategory::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA1->id, 'name' => 'Parts A1']);
        $partCatA2 = SparePartCategory::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA2->id, 'name' => 'Parts A2']);
        $partA1 = SparePart::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA1->id, 'spare_part_category_id' => $partCatA1->id, 'part_name' => 'Part A1', 'stock_quantity' => 5, 'minimum_stock_level' => 1, 'unit_cost' => 1000, 'is_imported' => false]);
        $partA2 = SparePart::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA2->id, 'spare_part_category_id' => $partCatA2->id, 'part_name' => 'Part A2', 'stock_quantity' => 5, 'minimum_stock_level' => 1, 'unit_cost' => 5000, 'is_imported' => true]);

        WorkOrderSparePart::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA1->id, 'work_order_id' => $woA1->id, 'spare_part_id' => $partA1->id, 'quantity_used' => 1, 'unit_cost' => 1000, 'total_cost' => 1000]);
        WorkOrderSparePart::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA2->id, 'work_order_id' => $woA2->id, 'spare_part_id' => $partA2->id, 'quantity_used' => 1, 'unit_cost' => 5000, 'total_cost' => 5000]);

        // Seed shift roster in Plant A1 (8h) and Plant A2 (16h)
        $groupA1 = ShiftGroup::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA1->id, 'name' => 'G A1', 'code' => 'GA1', 'color' => '#2563eb', 'is_active' => true]);
        $shiftA1 = ShiftTemplate::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA1->id, 'shift_name' => 'S A1', 'start_time' => '08:00:00', 'end_time' => '16:00:00', 'is_active' => true]);
        GroupShiftSchedule::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA1->id, 'shift_group_id' => $groupA1->id, 'shift_template_id' => $shiftA1->id, 'schedule_date' => $now->toDateString(), 'is_rest_day' => false]);

        $groupA2 = ShiftGroup::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA2->id, 'name' => 'G A2', 'code' => 'GA2', 'color' => '#16a34a', 'is_active' => true]);
        $shiftA2 = ShiftTemplate::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA2->id, 'shift_name' => 'S A2', 'start_time' => '00:00:00', 'end_time' => '16:00:00', 'is_active' => true]);
        GroupShiftSchedule::create(['tenant_id' => $tenantA->id, 'plant_id' => $plantA2->id, 'shift_group_id' => $groupA2->id, 'shift_template_id' => $shiftA2->id, 'schedule_date' => $now->toDateString(), 'is_rest_day' => false]);

        // 1. Cross-Plant Isolation: PM A1 passes ?plant_id=A2 -> still sees ONLY Plant A1 (8h operating time)!
        $this->actingAs($pmA1, 'sanctum')
            ->getJson("/api/v1/analytics/mttr?plant_id={$plantA2->id}")
            ->assertOk()
            ->assertJsonPath('data.completed_repairs', 1)
            ->assertJsonPath('data.mttr_minutes', 60);

        $this->actingAs($pmA1, 'sanctum')
            ->getJson("/api/v1/analytics/mtbf?plant_id={$plantA2->id}")
            ->assertOk()
            ->assertJsonPath('data.asset_count', 1)
            ->assertJsonPath('data.failure_count', 1)
            ->assertJsonPath('data.scheduled_operating_hours', 8)
            ->assertJsonPath('data.operating_hours_source', 'shift_roster');

        $this->actingAs($pmA1, 'sanctum')
            ->getJson("/api/v1/analytics/asset-cost?plant_id={$plantA2->id}")
            ->assertOk()
            ->assertJsonPath('data.total_cost', 1000);

        $this->actingAs($pmA1, 'sanctum')
            ->getJson("/api/v1/analytics/downtime-analysis/{$plantA2->id}")
            ->assertOk()
            ->assertJsonPath('data.total_downtime_hours', 1)
            ->assertJsonPath('data.scheduled_hours', 8)
            ->assertJsonPath('data.operating_hours_source', 'shift_roster');

        // 2. Cross-Tenant Isolation: Tenant B's Company Manager passes ?plant_id=A1 -> sees ZERO Tenant A data!
        $this->actingAs($cmB, 'sanctum')
            ->getJson("/api/v1/analytics/mttr?plant_id={$plantA1->id}")
            ->assertOk()
            ->assertJsonPath('data.completed_repairs', 0)
            ->assertJsonPath('data.has_sufficient_data', false);

        $this->actingAs($cmB, 'sanctum')
            ->getJson("/api/v1/analytics/mtbf?plant_id={$plantA1->id}")
            ->assertOk()
            ->assertJsonPath('data.asset_count', 0)
            ->assertJsonPath('data.failure_count', 0)
            ->assertJsonPath('data.scheduled_operating_hours', 0);

        $this->actingAs($cmB, 'sanctum')
            ->getJson("/api/v1/analytics/asset-cost?plant_id={$plantA1->id}")
            ->assertOk()
            ->assertJsonPath('data.total_cost', 0);

        $this->actingAs($cmB, 'sanctum')
            ->getJson("/api/v1/analytics/downtime-analysis/{$plantA1->id}")
            ->assertOk()
            ->assertJsonPath('data.total_downtime_hours', 0)
            ->assertJsonPath('data.operating_hours_source', 'calendar_24h');
    }
}

