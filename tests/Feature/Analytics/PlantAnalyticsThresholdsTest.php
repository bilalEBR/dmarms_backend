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

class PlantAnalyticsThresholdsTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_manager_can_set_per_plant_thresholds_and_plant_manager_is_read_only(): void
    {
        Permission::findOrCreate('analytics.kpi.view', 'web');
        Permission::findOrCreate('analytics.cost.view', 'web');

        $companyRole = Role::findOrCreate('Company Manager', 'web');
        $companyRole->givePermissionTo(['analytics.kpi.view', 'analytics.cost.view']);

        $plantRole = Role::findOrCreate('Plant Manager', 'web');
        $plantRole->givePermissionTo(['analytics.kpi.view', 'analytics.cost.view']);

        $city = City::create(['name' => 'Addis Ababa', 'region' => 'AA']);
        $tenantA = Tenant::create([
            'company_name' => 'Tenant A',
            'city_id' => $city->id,
            'industry_type' => 'Manufacturing',
            'status' => 'Active',
        ]);
        $tenantB = Tenant::create([
            'company_name' => 'Tenant B',
            'city_id' => $city->id,
            'industry_type' => 'Manufacturing',
            'status' => 'Active',
        ]);

        $plantA1 = Plant::create([
            'tenant_id' => $tenantA->id,
            'city_id' => $city->id,
            'plant_name' => 'Plant A1',
            'code' => 'PA1',
            'is_active' => true,
        ]);
        $plantA2 = Plant::create([
            'tenant_id' => $tenantA->id,
            'city_id' => $city->id,
            'plant_name' => 'Plant A2',
            'code' => 'PA2',
            'is_active' => true,
        ]);
        $plantB1 = Plant::create([
            'tenant_id' => $tenantB->id,
            'city_id' => $city->id,
            'plant_name' => 'Plant B1',
            'code' => 'PB1',
            'is_active' => true,
        ]);

        $dept = Department::create([
            'tenant_id' => $tenantA->id,
            'plant_id' => $plantA1->id,
            'department_name' => 'Production',
        ]);
        $cat = AssetCategory::create([
            'tenant_id' => $tenantA->id,
            'plant_id' => $plantA1->id,
            'name' => 'Fillers',
        ]);
        AssetItem::create([
            'tenant_id' => $tenantA->id,
            'plant_id' => $plantA1->id,
            'department_id' => $dept->id,
            'asset_category_id' => $cat->id,
            'name' => 'Filler 1',
            'serial_number' => 'F-1',
            'qr_code_uid' => 'QR-F-1',
            'status' => 'Operating',
        ]);

        $companyManager = User::create([
            'tenant_id' => $tenantA->id,
            'plant_id' => null,
            'name' => 'Company Manager',
            'email' => 'cm-thresh@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $companyManager->assignRole($companyRole);

        $plantManager = User::create([
            'tenant_id' => $tenantA->id,
            'plant_id' => $plantA1->id,
            'name' => 'Plant Manager',
            'email' => 'pm-thresh@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $plantManager->assignRole($plantRole);

        // 1. Company Manager sees all plants in Tenant A and can_edit = true
        $cmIndex = $this->actingAs($companyManager, 'sanctum')
            ->getJson('/api/v1/analytics/thresholds');
        $cmIndex->assertOk()
            ->assertJsonPath('data.can_edit', true);
        $this->assertCount(2, $cmIndex->json('data.plants'));

        // 2. Company Manager updates Plant A1 thresholds (baseline 24h, MTBF healthy 2h / moderate 1h)
        $payload = [
            'baseline_hours' => 24,
            'mtbf_healthy_hours' => 2,
            'mtbf_moderate_hours' => 1,
            'mttr_healthy_minutes' => 45,
            'mttr_moderate_minutes' => 120,
            'availability_healthy_percent' => 96,
            'availability_moderate_percent' => 88,
            'cost_healthy_etb' => 1000,
            'cost_moderate_etb' => 3000,
            'cost_watchlist_percent' => 40,
            'cost_replace_percent' => 65,
        ];

        $this->actingAs($companyManager, 'sanctum')
            ->putJson("/api/v1/analytics/thresholds/{$plantA1->id}", $payload)
            ->assertOk()
            ->assertJsonPath('data.plant_id', $plantA1->id)
            ->assertJsonPath('data.mtbf_healthy_hours', 2)
            ->assertJsonPath('data.is_customized', true);

        // 3. Cross-tenant update is blocked (404 via TenantScoped)
        $this->actingAs($companyManager, 'sanctum')
            ->putJson("/api/v1/analytics/thresholds/{$plantB1->id}", $payload)
            ->assertStatus(404);

        // 4. Plant Manager can view ONLY their own plant (can_edit = false) and cannot modify (403)
        $pmIndex = $this->actingAs($plantManager, 'sanctum')
            ->getJson('/api/v1/analytics/thresholds');
        $pmIndex->assertOk()
            ->assertJsonPath('data.can_edit', false);
        $this->assertCount(1, $pmIndex->json('data.plants'));
        $this->assertSame($plantA1->id, $pmIndex->json('data.plants.0.plant_id'));
        $this->assertEquals(2, $pmIndex->json('data.plants.0.mtbf_healthy_hours'));

        $this->actingAs($plantManager, 'sanctum')
            ->putJson("/api/v1/analytics/thresholds/{$plantA1->id}", $payload)
            ->assertStatus(403);

        // 5. Verify proportional scaling in MTBF (30d * 24h = 720h -> 2h * 720/24 = 60h healthy, 30h moderate)
        $mtbf = $this->actingAs($plantManager, 'sanctum')
            ->getJson('/api/v1/analytics/mtbf?days=30');
        $mtbf->assertOk()
            ->assertJsonPath('data.thresholds.baseline_hours', 24)
            ->assertJsonPath('data.thresholds.scheduled_hours', 720)
            ->assertJsonPath('data.thresholds.healthy_hours', 60)
            ->assertJsonPath('data.thresholds.moderate_hours', 30)
            ->assertJsonPath('data.reliability_rating', 'EXCELLENT');
    }

    public function test_mtbf_scales_plant_thresholds_proportionally_for_selected_shift_date_range(): void
    {
        Permission::findOrCreate('analytics.kpi.view', 'web');
        $companyRole = Role::findOrCreate('Company Manager', 'web');
        $companyRole->givePermissionTo('analytics.kpi.view');

        $city = City::create(['name' => 'Addis Ababa', 'region' => 'AA']);
        $tenant = Tenant::create([
            'company_name' => 'Scale Mfg',
            'city_id' => $city->id,
            'industry_type' => 'Manufacturing',
            'status' => 'Active',
        ]);
        $plant = Plant::create([
            'tenant_id' => $tenant->id,
            'city_id' => $city->id,
            'plant_name' => 'Scale Plant',
            'code' => 'SP1',
            'is_active' => true,
        ]);
        $department = Department::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_name' => 'Production',
        ]);
        $cat = AssetCategory::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Fillers',
        ]);
        $asset = AssetItem::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_category_id' => $cat->id,
            'name' => 'Filler Alpha',
            'serial_number' => 'FA-01',
            'qr_code_uid' => 'QR-FA-01',
            'status' => 'Operating',
        ]);

        $cm = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => null,
            'name' => 'CM',
            'email' => 'cm-scale@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $cm->assignRole($companyRole);

        // 8-hour shift on 2026-12-05
        $targetDate = '2026-12-05';
        $shift = ShiftTemplate::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'shift_name' => 'Day Shift',
            'start_time' => '08:00:00',
            'end_time' => '16:00:00',
            'is_active' => true,
        ]);
        $group = ShiftGroup::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Group A',
            'code' => 'GA',
            'color' => '#2563eb',
            'is_active' => true,
        ]);
        GroupShiftSchedule::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'shift_group_id' => $group->id,
            'shift_template_id' => $shift->id,
            'schedule_date' => $targetDate,
            'is_rest_day' => false,
        ]);

        // Set thresholds: 24h baseline -> 12h healthy, 6h moderate
        // For an 8h shift: healthy = 12 * (8/24) = 4.0h, moderate = 6 * (8/24) = 2.0h
        $this->actingAs($cm, 'sanctum')
            ->putJson("/api/v1/analytics/thresholds/{$plant->id}", [
                'baseline_hours' => 24,
                'mtbf_healthy_hours' => 12,
                'mtbf_moderate_hours' => 6,
                'mttr_healthy_minutes' => 60,
                'mttr_moderate_minutes' => 180,
                'availability_healthy_percent' => 95,
                'availability_moderate_percent' => 85,
                'cost_healthy_etb' => 5000,
                'cost_moderate_etb' => 15000,
                'cost_watchlist_percent' => 50,
                'cost_replace_percent' => 70,
            ])
            ->assertOk();

        // 1 breakdown of 5 hours (300 mins) -> operating = 8 - 5 = 3.0h -> MTBF = 3.0h -> GOOD (between 2.0h and 4.0h)
        $startedAt = Carbon::parse("{$targetDate} 09:00:00");
        $wo = WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $asset->id,
            'reported_by_user_id' => $cm->id,
            'work_order_number' => 'WO-SCALE-1',
            'type' => 'Corrective_Breakdown',
            'priority' => 'High',
            'status' => WorkOrder::STATUS_COMPLETED,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'Valve jam',
            'downtime_start_at' => $startedAt,
            'downtime_end_at' => $startedAt->copy()->addMinutes(300),
            'mttr_minutes' => 300,
        ]);
        DowntimeRecord::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'asset_item_id' => $asset->id,
            'work_order_id' => $wo->id,
            'downtime_category' => 'Breakdown_Unplanned',
            'is_unplanned_failure' => true,
            'started_at' => $startedAt,
            'ended_at' => $startedAt->copy()->addMinutes(300),
            'total_downtime_minutes' => 300,
        ]);

        $res = $this->actingAs($cm, 'sanctum')
            ->getJson("/api/v1/analytics/mtbf?plant_id={$plant->id}&date_from={$targetDate}&date_to={$targetDate}&rating_filter=GOOD");

        $res->assertOk()
            ->assertJsonPath('data.scheduled_operating_hours', 8)
            ->assertJsonPath('data.mtbf_hours', 3)
            ->assertJsonPath('data.thresholds.baseline_hours', 24)
            ->assertJsonPath('data.thresholds.scheduled_hours', 8)
            ->assertJsonPath('data.thresholds.healthy_hours', 4)
            ->assertJsonPath('data.thresholds.moderate_hours', 2)
            ->assertJsonPath('data.reliability_rating', 'GOOD')
            ->assertJsonCount(1, 'data.table_rows');
    }
}

