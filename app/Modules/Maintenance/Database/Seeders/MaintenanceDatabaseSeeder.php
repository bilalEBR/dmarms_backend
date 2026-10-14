<?php

namespace App\Modules\Maintenance\Database\Seeders;

use Illuminate\Database\Seeder;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Department;
use App\Modules\Auth\Models\User;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Inventory\Models\SparePart;
use App\Modules\Maintenance\Models\FaultCategory;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Maintenance\Models\RepairLog;
use App\Modules\Maintenance\Models\WorkOrderSparePart;
use App\Modules\Maintenance\Models\DowntimeRecord;
use App\Modules\Maintenance\Models\PreventiveSchedule;
use Carbon\Carbon;

class MaintenanceDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::first();
        $plant = Plant::first();
        $department = Department::first();
        $user = User::where('email', 'manager@habesha.et')->first();
        $machine = AssetItem::first(); // Krones Bottle Washer
        $sparePart = SparePart::first(); // Hydraulic Valve O-Ring Seal

        // 1. Seed Fault Categories
        $faultCat1 = FaultCategory::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Hydraulic Leak & Pressure Drop',
            'description' => 'Loss of hydraulic fluid pressure in main drive pumps.',
            'is_active' => true,
        ]);

        FaultCategory::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'name' => 'Electrical Trip / Motor Overload',
            'description' => 'Circuit breaker tripping due to current spikes.',
            'is_active' => true,
        ]);

        // 2. Seed Work Order #1 (Completed Breakdown Repair)
        $workOrder = WorkOrder::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department->id,
            'asset_item_id' => $machine->id,
            'fault_category_id' => $faultCat1->id,
            'reported_by_user_id' => $user->id,
            'assigned_tech_id' => $user->id,
            'work_order_number' => 'WO-202609-001',
            'type' => 'Corrective_Breakdown',
            'priority' => 'Critical',
            'status' => 'Completed',
            'issue_description' => 'Hydraulic pressure dropped suddenly on bottle carrier line.',
            'downtime_start_at' => Carbon::now()->subHours(3),
            'downtime_end_at' => Carbon::now()->subMinutes(30),
        ]);

        // 3. Seed Repair Log ("Repair Secrets" & Dual-Gate Cleared)
        RepairLog::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'work_order_id' => $workOrder->id,
            'technician_user_id' => $user->id,
            'repair_action_summary' => 'Replaced worn hydraulic O-ring seal and recalibrated pressure valve.',
            'repair_secret_notes' => 'Important: Always torque the valve retention bolts to 45Nm to prevent premature seal degradation.',
            'labor_hours' => 2.50,
            'technical_manager_approved' => true, // Gate 2 Approved
            'operator_verified' => true,          // Gate 1 Verified
        ]);

        // 4. Seed Consumed Spare Parts for Financial Cost Tracking
        WorkOrderSparePart::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'work_order_id' => $workOrder->id,
            'spare_part_id' => $sparePart->id,
            'quantity_used' => 2,
            'unit_cost' => $sparePart->unit_cost,
            'total_cost' => $sparePart->unit_cost * 2,
        ]);

        // 5. Seed Downtime Record #1 (Unplanned Breakdown - Used for MTBF/MTTR Analytics)
        DowntimeRecord::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'asset_item_id' => $machine->id,
            'work_order_id' => $workOrder->id,
            'downtime_category' => 'Breakdown_Unplanned',
            'is_unplanned_failure' => true,
            'started_at' => Carbon::now()->subHours(3),
            'ended_at' => Carbon::now()->subMinutes(30),
            'total_downtime_minutes' => 150,
            'root_cause_notes' => 'O-ring seal failure due to wear.',
        ]);

        // 6. Seed Downtime Record #2 (Utility Power Outage - Excluded from MTBF Machine Failure Analytics)
        DowntimeRecord::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'asset_item_id' => $machine->id,
            'work_order_id' => null,
            'downtime_category' => 'Utility_Outage',
            'utility_type' => 'Power_Outage',
            'is_unplanned_failure' => false, // 🟢 Excluded from MTBF machine failure stats!
            'started_at' => Carbon::now()->subDays(2)->subHours(2),
            'ended_at' => Carbon::now()->subDays(2),
            'total_downtime_minutes' => 120,
            'root_cause_notes' => 'National electricity grid blackout in Hawassa Industrial Zone.',
        ]);

        // 7. Seed Preventive Maintenance Schedule
        PreventiveSchedule::create([
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'asset_item_id' => $machine->id,
            'title' => 'Monthly Hydraulic Oil Filter Replacement',
            'frequency_type' => 'Calendar_Days',
            'frequency_interval' => 30,
            'last_performed_at' => Carbon::now()->subDays(15),
            'next_due_date' => Carbon::now()->addDays(15),
            'is_active' => true,
        ]);
    }
}