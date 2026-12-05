<?php

namespace Tests\Feature\Maintenance;

use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\User;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Organization\Models\City;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DuplicateBreakdownWorkOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_blocks_duplicate_open_downtime_work_order_on_same_asset(): void
    {
        Permission::findOrCreate('faults.report', 'web');
        $role = Role::findOrCreate('Production Operator', 'web');
        $role->givePermissionTo('faults.report');

        $city = City::create(['name' => 'Addis Ababa', 'region' => 'AA']);
        $tenant = Tenant::create([
            'company_name' => 'Test Mfg',
            'city_id' => $city->id,
            'industry_type' => 'Manufacturing',
            'status' => 'Active',
        ]);
        $plant = Plant::create([
            'tenant_id' => $tenant->id,
            'city_id' => $city->id,
            'plant_name' => 'Plant 1',
            'code' => 'P1',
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
            'name' => 'Fillers',
        ]);
        $asset = AssetItem::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_category_id' => $assetCategory->id,
            'name' => 'Filler 1',
            'serial_number' => 'FL-01',
            'qr_code_uid' => 'QR-FL-01',
            'status' => 'Operating',
        ]);

        $operator = User::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Operator',
            'email' => 'op-dup@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $operator->assignRole($role);

        // 1. First breakdown succeeds
        $first = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/maintenance/work-orders', [
                'asset_item_id' => $asset->id,
                'priority' => 'High',
                'issue_description' => 'Motor stopped',
            ]);
        $first->assertStatus(201);
        $woNumber = $first->json('data.work_order_number');

        // 2. Second breakdown on the same machine while open is blocked (422)
        $second = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/maintenance/work-orders', [
                'asset_item_id' => $asset->id,
                'priority' => 'Critical',
                'issue_description' => 'Duplicate report',
            ]);
        $second->assertStatus(422)
            ->assertJsonFragment([
                'message' => "Machine Filler 1 already has an active breakdown work order ({$woNumber}).",
            ]);

        // 3. Assigning the work order still keeps the machine blocked until Production approves it.
        WorkOrder::withoutGlobalScopes()
            ->where('work_order_number', $woNumber)
            ->update(['status' => WorkOrder::STATUS_ASSIGNED]);

        $whileAssigned = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/maintenance/work-orders', [
                'asset_item_id' => $asset->id,
                'priority' => 'Medium',
                'issue_description' => 'Blocked while assigned and awaiting repair',
            ]);
        $whileAssigned->assertStatus(422)
            ->assertJsonFragment([
                'message' => "Machine Filler 1 already has an active breakdown work order ({$woNumber}).",
            ]);

        // 4. Waiting for operator approval (Ready_For_Verification & Pending) also keeps it blocked.
        WorkOrder::withoutGlobalScopes()
            ->where('work_order_number', $woNumber)
            ->update([
                'status' => WorkOrder::STATUS_READY_FOR_VERIFICATION,
                'production_verification_status' => WorkOrder::PRODUCTION_PENDING,
            ]);

        $blockedAwaitingApproval = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/maintenance/work-orders', [
                'asset_item_id' => $asset->id,
                'priority' => 'High',
                'issue_description' => 'Blocked while awaiting operator approval',
            ]);
        $blockedAwaitingApproval->assertStatus(422)
            ->assertJsonFragment([
                'message' => "Machine Filler 1 already has an active breakdown work order ({$woNumber}).",
            ]);

        // 5. Once Production approves the machine is working (even before TM closes the repair log),
        // a new breakdown is immediately allowed on that machine.
        WorkOrder::withoutGlobalScopes()
            ->where('work_order_number', $woNumber)
            ->update([
                'production_verification_status' => WorkOrder::PRODUCTION_APPROVED,
                'production_verified_at' => now(),
                'production_verified_by' => $operator->id,
            ]);

        $third = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/maintenance/work-orders', [
                'asset_item_id' => $asset->id,
                'priority' => 'Medium',
                'issue_description' => 'New fault after production release',
            ]);
        $third->assertStatus(201);

        // 6. Preventive_Scheduled work orders are never blocked by active breakdowns and never block
        // operators from reporting a breakdown.
        $pmAsset = AssetItem::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_category_id' => $assetCategory->id,
            'name' => 'Filler 2',
            'serial_number' => 'FL-02',
            'qr_code_uid' => 'QR-FL-02',
            'status' => 'Operating',
        ]);

        $workflow = app(\App\Modules\Maintenance\Services\WorkOrderWorkflowService::class);
        $pmWorkOrder = $workflow->create([
            'type' => 'Preventive_Scheduled',
            'source' => WorkOrder::SOURCE_PM,
            'priority' => 'Medium',
            'issue_description' => 'Scheduled PM inspection',
            'reported_by_user_id' => $operator->id,
        ], $pmAsset, true);
        $this->assertSame('Preventive_Scheduled', $pmWorkOrder->type);

        // An open PM work order does NOT block reporting a corrective breakdown on Filler 2
        $breakdownOnPmAsset = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/maintenance/work-orders', [
                'asset_item_id' => $pmAsset->id,
                'priority' => 'High',
                'issue_description' => 'Unexpected breakdown during PM window',
            ]);
        $breakdownOnPmAsset->assertStatus(201);

        // Creating another Preventive_Scheduled work order is also never blocked by an active breakdown
        $secondPmWorkOrder = $workflow->create([
            'type' => 'Preventive_Scheduled',
            'source' => WorkOrder::SOURCE_PM,
            'priority' => 'Low',
            'issue_description' => 'Follow-up PM task',
            'reported_by_user_id' => $operator->id,
        ], $pmAsset, true);
        $this->assertNotNull($secondPmWorkOrder->id);
    }
}
