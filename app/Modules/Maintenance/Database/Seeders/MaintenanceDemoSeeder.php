<?php

namespace App\Modules\Maintenance\Database\Seeders;

use Illuminate\Database\Seeder;
use App\Modules\Auth\Models\ShiftTemplate;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserShiftSchedule;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Inventory\Models\SparePart;
use App\Modules\Maintenance\Models\DowntimeRecord;
use App\Modules\Maintenance\Models\FaultCategory;
use App\Modules\Maintenance\Models\RepairLog;
use App\Modules\Maintenance\Models\RepairLogFeedback;
use App\Modules\Maintenance\Models\RepairLogStep;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Maintenance\Models\WorkOrderSparePart;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Tenant;
use Carbon\Carbon;

/**
 * Idempotent demo data for the maintenance workflow. Keeps one work order
 * in each important state so the PO, Technician, and TM screens can be
 * exercised without manually creating everything first.
 */
class MaintenanceDemoSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::first();
        $plant = Plant::first();
        $department = Department::first();
        $manager = User::where('email', 'manager@habesha.et')->first();
        $technician = User::where('email', 'technician@habesha.et')->first();
        $operator = User::where('email', 'operator@habesha.et')->first();
        $washer = AssetItem::where('qr_code_uid', 'QR-HWS-BW01')->first();
        $motor = AssetItem::where('qr_code_uid', 'QR-HWS-MOT02')->first();
        $sparePart = SparePart::first();
        $fault = FaultCategory::where('plant_id', $plant->id)->first();

        if (! $tenant || ! $plant || ! $technician || ! $operator || ! $washer || ! $motor) {
            return;
        }

        $dayShift = ShiftTemplate::firstOrCreate(
            ['plant_id' => $plant->id, 'shift_name' => 'Maintenance Day Shift'],
            [
                'tenant_id' => $tenant->id,
                'start_time' => '00:00:00',
                'end_time' => '23:59:59',
                'is_active' => true,
            ]
        );

        foreach ([$technician, $operator] as $worker) {
            UserShiftSchedule::updateOrCreate(
                [
                    'user_id' => $worker->id,
                    'work_date' => Carbon::today()->toDateString(),
                ],
                [
                    'tenant_id' => $tenant->id,
                    'plant_id' => $plant->id,
                    'shift_template_id' => $dayShift->id,
                ]
            );
        }

        // A: ready for verification, both gates still open.
        $ready = $this->workOrder('WO-202610-101', [
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department?->id,
            'asset_item_id' => $motor->id,
            'fault_category_id' => $fault?->id,
            'reported_by_user_id' => $operator->id,
            'assigned_tech_id' => $technician->id,
            'assigned_at' => Carbon::now()->subHours(2),
            'assigned_by' => $manager?->id ?? $operator->id,
            'accepted_at' => Carbon::now()->subHours(2)->addMinutes(5),
            'started_at' => Carbon::now()->subHours(2)->addMinutes(10),
            'handover_at' => Carbon::now()->subMinutes(20),
            'handover_notes' => null,
            'ready_for_verification_at' => Carbon::now()->subMinutes(20),
            'type' => 'Corrective_Breakdown',
            'priority' => 'High',
            'status' => WorkOrder::STATUS_READY_FOR_VERIFICATION,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'Drive motor overheats and trips the overload relay after 15 minutes of running.',
            'downtime_start_at' => Carbon::now()->subHours(2),
            'downtime_end_at' => null,
            'production_verification_status' => WorkOrder::PRODUCTION_PENDING,
            'production_verified_at' => null,
            'production_verified_by' => null,
            'production_rejection_reason' => null,
            'soft_closed_at' => null,
            'mttr_minutes' => null,
            'closed_at' => null,
            'closed_by' => null,
            'reopened_at' => null,
            'reopen_reason' => null,
            'cancellation_reason' => null,
            'selected_repair_log_id' => null,
        ]);

        $ready->repairLogs()->where('revision_number', '>', 1)->delete();
        $ready->update(['selected_repair_log_id' => null]);

        $readyLog = $this->repairLog($ready, $technician, 1, [
            'repair_action_summary' => 'Replaced the motor cooling fan and cleaned the overload relay contacts.',
            'repair_secret_notes' => 'Check the relay contact resistance after cleaning; replace the relay if it is above 0.2 Ohm.',
            'labor_hours' => 1.25,
            'technical_manager_approved' => false,
            'operator_verified' => false,
            'technical_review_status' => RepairLog::REVIEW_PENDING,
            'technical_rejection_reason' => null,
            'submitted_at' => Carbon::now()->subMinutes(20),
            'superseded_at' => null,
            'superseded_by' => null,
        ]);

        $this->steps($readyLog, [
            'Locked out the motor feeder and verified zero energy.',
            'Removed the seized cooling fan, replaced it, and cleaned the relay contacts.',
            'Ran the motor unloaded for 15 minutes and confirmed the overload trip no longer occurs.',
        ]);

        $this->partUsage($readyLog, $sparePart, 1);
        $this->downtime($ready, $motor, Carbon::now()->subHours(2), null, null);
        $motor->update(['status' => 'Breakdown']);

        // B: assigned and accepted, waiting for the technician to start.
        $assigned = $this->workOrder('WO-202610-102', [
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department?->id,
            'asset_item_id' => $washer->id,
            'fault_category_id' => $fault?->id,
            'reported_by_user_id' => $manager?->id ?? $operator->id,
            'assigned_tech_id' => $technician->id,
            'assigned_at' => Carbon::now()->subMinutes(45),
            'assigned_by' => $manager?->id ?? $operator->id,
            'accepted_at' => Carbon::now()->subMinutes(40),
            'started_at' => null,
            'handover_at' => null,
            'handover_notes' => null,
            'ready_for_verification_at' => null,
            'type' => 'Corrective_Breakdown',
            'priority' => 'Medium',
            'status' => WorkOrder::STATUS_ASSIGNED,
            'source' => WorkOrder::SOURCE_MANAGER,
            'requires_downtime' => true,
            'issue_description' => 'Intermittent conveyor jam on the bottle discharge section.',
            'downtime_start_at' => Carbon::now()->subMinutes(45),
            'downtime_end_at' => null,
            'production_verification_status' => WorkOrder::PRODUCTION_PENDING,
            'production_verified_at' => null,
            'production_verified_by' => null,
            'production_rejection_reason' => null,
            'soft_closed_at' => null,
            'mttr_minutes' => null,
            'closed_at' => null,
            'closed_by' => null,
            'reopened_at' => null,
            'reopen_reason' => null,
            'cancellation_reason' => null,
            'selected_repair_log_id' => null,
        ]);

        // Keep the baseline B state clean even if this seeder is re-run after
        // someone has exercised the workflow.
        $assigned->usedSpareParts()->delete();
        $assigned->repairLogs()->delete();

        $this->downtime($assigned, $washer, Carbon::now()->subMinutes(45), null, null);
        $washer->update(['status' => 'Breakdown']);

        // C: completed with an approved history entry for the motor.
        $completed = $this->workOrder('WO-202610-100', [
            'tenant_id' => $tenant->id,
            'plant_id' => $plant->id,
            'department_id' => $department?->id,
            'asset_item_id' => $motor->id,
            'fault_category_id' => $fault?->id,
            'reported_by_user_id' => $operator->id,
            'assigned_tech_id' => $technician->id,
            'assigned_at' => Carbon::now()->subDays(1)->subHours(3),
            'assigned_by' => $manager?->id ?? $operator->id,
            'accepted_at' => Carbon::now()->subDays(1)->subHours(3)->addMinutes(5),
            'started_at' => Carbon::now()->subDays(1)->subHours(3)->addMinutes(10),
            'handover_at' => Carbon::now()->subDays(1)->subHours(1),
            'ready_for_verification_at' => Carbon::now()->subDays(1)->subHours(1),
            'type' => 'Corrective_Breakdown',
            'priority' => 'High',
            'status' => WorkOrder::STATUS_COMPLETED,
            'source' => WorkOrder::SOURCE_OPERATOR,
            'requires_downtime' => true,
            'issue_description' => 'Motor terminal block showed heat discoloration and loose connections.',
            'downtime_start_at' => Carbon::now()->subDays(1)->subHours(3),
            'downtime_end_at' => Carbon::now()->subDays(1)->subHours(1),
            'production_verification_status' => WorkOrder::PRODUCTION_APPROVED,
            'production_verified_at' => Carbon::now()->subDays(1)->subHours(1),
            'production_verified_by' => $operator->id,
            'soft_closed_at' => Carbon::now()->subDays(1)->subHours(1),
            'mttr_minutes' => 120,
            'closed_at' => Carbon::now()->subDays(1)->subHours(1),
            'closed_by' => $manager?->id ?? $operator->id,
            'reopened_at' => null,
            'reopen_reason' => null,
            'cancellation_reason' => null,
        ]);

        $completed->repairLogs()->where('revision_number', '>', 1)->delete();

        $completedLog = $this->repairLog($completed, $technician, 1, [
            'repair_action_summary' => 'Re-terminated the motor supply cables and replaced the terminal block.',
            'repair_secret_notes' => 'Use a calibrated torque screwdriver and re-check thermography after one week.',
            'labor_hours' => 2.00,
            'technical_review_status' => RepairLog::REVIEW_APPROVED,
            'technical_manager_approved' => true,
            'operator_verified' => true,
            'technical_reviewed_by' => $manager?->id ?? $operator->id,
            'technical_reviewed_at' => Carbon::now()->subDays(1)->subHours(2),
            'technical_rejection_reason' => null,
            'submitted_at' => Carbon::now()->subDays(1)->subHours(1),
            'superseded_at' => null,
            'superseded_by' => null,
        ]);

        $this->steps($completedLog, [
            'Isolated the feeder and confirmed the motor was de-energized.',
            'Cut back damaged cable ends, fitted a new terminal block, and torqued all connections.',
            'Performed an insulation resistance test and thermographic check under load.',
        ]);

        $this->partUsage($completedLog, $sparePart, 1);
        $this->downtime(
            $completed,
            $motor,
            Carbon::now()->subDays(1)->subHours(3),
            Carbon::now()->subDays(1)->subHours(1),
            120
        );

        $completed->update(['selected_repair_log_id' => $completedLog->id]);

        // If C is re-run after A, keep the currently open state of the asset.
        if (! $ready->downtimeRecord()->whereNull('ended_at')->exists()) {
            $motor->update(['status' => 'Operating']);
        }
    }

    private function workOrder(string $number, array $attributes): WorkOrder
    {
        return WorkOrder::updateOrCreate(
            ['work_order_number' => $number],
            $attributes
        );
    }

    private function repairLog(WorkOrder $workOrder, User $technician, int $revision, array $attributes): RepairLog
    {
        return RepairLog::updateOrCreate(
            [
                'work_order_id' => $workOrder->id,
                'revision_number' => $revision,
            ],
            [
                'tenant_id' => $workOrder->tenant_id,
                'plant_id' => $workOrder->plant_id,
                'technician_user_id' => $technician->id,
                ...$attributes,
            ]
        );
    }

    /**
     * @param  array<int, string>  $descriptions
     */
    private function steps(RepairLog $log, array $descriptions): void
    {
        foreach ($descriptions as $index => $description) {
            RepairLogStep::updateOrCreate(
                [
                    'repair_log_id' => $log->id,
                    'step_number' => $index + 1,
                ],
                ['description' => $description]
            );
        }
    }

    private function partUsage(RepairLog $log, ?SparePart $part, int $quantity): void
    {
        if (! $part) {
            return;
        }

        WorkOrderSparePart::updateOrCreate(
            [
                'work_order_id' => $log->work_order_id,
                'repair_log_id' => $log->id,
                'spare_part_id' => $part->id,
            ],
            [
                'tenant_id' => $log->tenant_id,
                'plant_id' => $log->plant_id,
                'quantity_used' => $quantity,
                'unit_cost' => $part->unit_cost,
                'total_cost' => $part->unit_cost * $quantity,
            ]
        );
    }

    private function downtime(
        WorkOrder $workOrder,
        AssetItem $asset,
        Carbon $startedAt,
        ?Carbon $endedAt,
        ?int $minutes
    ): void {
        DowntimeRecord::updateOrCreate(
            ['work_order_id' => $workOrder->id],
            [
                'tenant_id' => $workOrder->tenant_id,
                'plant_id' => $workOrder->plant_id,
                'asset_item_id' => $asset->id,
                'downtime_category' => 'Breakdown_Unplanned',
                'is_unplanned_failure' => true,
                'started_at' => $startedAt,
                'ended_at' => $endedAt,
                'total_downtime_minutes' => $minutes,
                'root_cause_notes' => $workOrder->issue_description,
            ]
        );
    }
}
