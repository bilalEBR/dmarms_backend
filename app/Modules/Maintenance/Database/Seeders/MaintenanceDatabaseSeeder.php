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
use App\Modules\Maintenance\Models\RepairLogStep;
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
        $manager = User::where('email', 'manager@habesha.et')->first();
        $technician = User::where('email', 'technician@habesha.et')->first();
        $operator = User::where('email', 'operator@habesha.et')->first();
        $machine = AssetItem::where('qr_code_uid', 'QR-HWS-BW01')->first() ?? AssetItem::first();
        $sparePart = SparePart::first();

        $faultCat1 = FaultCategory::firstOrCreate(
            [
                'tenant_id' => $tenant->id,
                'plant_id' => $plant->id,
                'name' => 'Hydraulic Leak & Pressure Drop',
            ],
            [
                'description' => 'Loss of hydraulic fluid pressure in main drive pumps.',
                'is_active' => true,
            ]
        );

        FaultCategory::firstOrCreate(
            [
                'tenant_id' => $tenant->id,
                'plant_id' => $plant->id,
                'name' => 'Electrical Trip / Motor Overload',
            ],
            [
                'description' => 'Circuit breaker tripping due to current spikes.',
                'is_active' => true,
            ]
        );

        $startedAt = Carbon::now()->subHours(3);
        $verifiedAt = Carbon::now()->subMinutes(30);

        $workOrder = WorkOrder::updateOrCreate(
            ['work_order_number' => 'WO-202609-001'],
            [
                'tenant_id' => $tenant->id,
                'plant_id' => $plant->id,
                'department_id' => $department->id,
                'asset_item_id' => $machine->id,
                'fault_category_id' => $faultCat1->id,
                'reported_by_user_id' => $operator?->id ?? $manager->id,
                'assigned_tech_id' => $technician?->id ?? $manager->id,
                'assigned_at' => $startedAt,
                'assigned_by' => $manager->id,
                'accepted_at' => $startedAt->copy()->addMinutes(5),
                'started_at' => $startedAt->copy()->addMinutes(10),
                'handover_at' => $verifiedAt->copy()->subMinutes(20),
                'ready_for_verification_at' => $verifiedAt->copy()->subMinutes(20),
                'type' => 'Corrective_Breakdown',
                'priority' => 'Critical',
                'status' => WorkOrder::STATUS_COMPLETED,
                'source' => WorkOrder::SOURCE_MANAGER,
                'requires_downtime' => true,
                'issue_description' => 'Hydraulic pressure dropped suddenly on bottle carrier line.',
                'downtime_start_at' => $startedAt,
                'downtime_end_at' => $verifiedAt,
                'production_verification_status' => WorkOrder::PRODUCTION_APPROVED,
                'production_verified_at' => $verifiedAt,
                'production_verified_by' => $operator?->id ?? $manager->id,
                'soft_closed_at' => $verifiedAt,
                'mttr_minutes' => 150,
                'closed_at' => $verifiedAt,
                'closed_by' => $manager->id,
            ]
        );

        $repairLog = RepairLog::updateOrCreate(
            [
                'work_order_id' => $workOrder->id,
                'revision_number' => 1,
            ],
            [
                'tenant_id' => $tenant->id,
                'plant_id' => $plant->id,
                'technician_user_id' => $technician?->id ?? $manager->id,
                'repair_action_summary' => 'Replaced worn hydraulic O-ring seal and recalibrated pressure valve.',
                'repair_secret_notes' => 'Important: Always torque the valve retention bolts to 45Nm to prevent premature seal degradation.',
                'labor_hours' => 2.50,
                'technical_manager_approved' => true,
                'operator_verified' => true,
                'technical_review_status' => RepairLog::REVIEW_APPROVED,
                'technical_reviewed_by' => $manager->id,
                'technical_reviewed_at' => $verifiedAt->copy()->subMinutes(15),
                'submitted_at' => $verifiedAt->copy()->subMinutes(20),
            ]
        );

        $workOrder->update(['selected_repair_log_id' => $repairLog->id]);

        RepairLogStep::updateOrCreate(
            ['repair_log_id' => $repairLog->id, 'step_number' => 1],
            ['description' => 'Isolated the line, locked out the hydraulic pump, and drained residual pressure.']
        );

        RepairLogStep::updateOrCreate(
            ['repair_log_id' => $repairLog->id, 'step_number' => 2],
            ['description' => 'Replaced the O-ring seal, torqued the retention bolts to 45Nm, and pressure-tested the circuit.']
        );

        if ($sparePart) {
            WorkOrderSparePart::updateOrCreate(
                [
                    'work_order_id' => $workOrder->id,
                    'repair_log_id' => $repairLog->id,
                    'spare_part_id' => $sparePart->id,
                ],
                [
                    'tenant_id' => $tenant->id,
                    'plant_id' => $plant->id,
                    'quantity_used' => 2,
                    'unit_cost' => $sparePart->unit_cost,
                    'total_cost' => $sparePart->unit_cost * 2,
                ]
            );
        }

        DowntimeRecord::updateOrCreate(
            ['work_order_id' => $workOrder->id],
            [
                'tenant_id' => $tenant->id,
                'plant_id' => $plant->id,
                'asset_item_id' => $machine->id,
                'downtime_category' => 'Breakdown_Unplanned',
                'is_unplanned_failure' => true,
                'started_at' => $startedAt,
                'ended_at' => $verifiedAt,
                'total_downtime_minutes' => 150,
                'root_cause_notes' => 'O-ring seal failure due to wear.',
            ]
        );

        DowntimeRecord::firstOrCreate(
            [
                'tenant_id' => $tenant->id,
                'plant_id' => $plant->id,
                'asset_item_id' => $machine->id,
                'work_order_id' => null,
                'downtime_category' => 'Utility_Outage',
                'root_cause_notes' => 'National electricity grid blackout in Hawassa Industrial Zone.',
            ],
            [
                'utility_type' => 'Power_Outage',
                'is_unplanned_failure' => false,
                'started_at' => Carbon::now()->subDays(2)->subHours(2),
                'ended_at' => Carbon::now()->subDays(2),
                'total_downtime_minutes' => 120,
            ]
        );

        PreventiveSchedule::firstOrCreate(
            [
                'tenant_id' => $tenant->id,
                'plant_id' => $plant->id,
                'asset_item_id' => $machine->id,
                'title' => 'Monthly Hydraulic Oil Filter Replacement',
            ],
            [
                'frequency_type' => 'Calendar_Days',
                'frequency_interval' => 30,
                'last_performed_at' => Carbon::now()->subDays(15),
                'next_due_date' => Carbon::now()->addDays(15),
                'is_active' => true,
            ]
        );

        // The completed seed work order must leave its asset running.
        $machine->update(['status' => 'Operating']);
    }
}
