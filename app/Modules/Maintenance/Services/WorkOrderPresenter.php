<?php

namespace App\Modules\Maintenance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Maintenance\Models\RepairLog;
use App\Modules\Maintenance\Models\RepairLogFeedback;
use App\Modules\Maintenance\Models\RepairLogPhoto;
use App\Modules\Maintenance\Models\RepairLogStep;
use App\Modules\Maintenance\Models\RepairLogStepPhoto;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Maintenance\Models\WorkOrderPhoto;
use App\Modules\Maintenance\Models\WorkOrderSparePart;

/**
 * Shapes work-order payloads per role. The Production Operator must never
 * receive repair notes, steps, photos, parts, or feedback. Redaction happens
 * here (server-side) rather than relying on the client.
 */
class WorkOrderPresenter
{
    public function list(WorkOrder $workOrder, User $user): array
    {
        return $this->present($workOrder, $user, false);
    }

    public function detail(WorkOrder $workOrder, User $user): array
    {
        return $this->present($workOrder, $user, true);
    }

    public function log(RepairLog $log, User $user): array
    {
        $full = $user->hasRole('Technician') || $user->hasRole('Technical Manager');

        return $full ? $this->presentLog($log, true) : $this->presentLog($log, false);
    }

    private function present(WorkOrder $workOrder, User $user, bool $detail): array
    {
        $isOperator = $user->hasRole('Production Operator');
        $isTechnician = $user->hasRole('Technician');
        $isTechnicalManager = $user->hasRole('Technical Manager');
        $canSeeRepairDetails = $isTechnician || $isTechnicalManager;

        $latestLog = $workOrder->repairLog;

        $payload = [
            'id' => $workOrder->id,
            'work_order_number' => $workOrder->work_order_number,
            'type' => $workOrder->type,
            'priority' => $workOrder->priority,
            'status' => $workOrder->status,
            'source' => $workOrder->source,
            'requires_downtime' => $workOrder->requires_downtime,
            'issue_description' => $workOrder->issue_description,
            'asset_item_id' => $workOrder->asset_item_id,
            'fault_category_id' => $workOrder->fault_category_id,
            'reported_by_user_id' => $workOrder->reported_by_user_id,
            'assigned_tech_id' => $workOrder->assigned_tech_id,
            'assigned_at' => $workOrder->assigned_at,
            'accepted_at' => $workOrder->accepted_at,
            'started_at' => $workOrder->started_at,
            'handover_at' => $workOrder->handover_at,
            'handover_notes' => $canSeeRepairDetails ? $workOrder->handover_notes : null,
            'shift_handoffs' => $workOrder->shift_handoffs ?? [],
            'ready_for_verification_at' => $workOrder->ready_for_verification_at,
            'downtime_start_at' => $workOrder->downtime_start_at,
            'downtime_end_at' => $workOrder->downtime_end_at,
            'production_verification_status' => $workOrder->production_verification_status,
            'production_verified_at' => $workOrder->production_verified_at,
            'production_verified_by' => $workOrder->production_verified_by,
            'production_rejection_reason' => $workOrder->production_rejection_reason,
            'soft_closed_at' => $workOrder->soft_closed_at,
            'mttr_minutes' => $workOrder->mttr_minutes,
            'closed_at' => $workOrder->closed_at,
            'closed_by' => $workOrder->closed_by,
            'reopened_at' => $workOrder->reopened_at,
            'reopen_reason' => $workOrder->reopen_reason,
            'cancellation_reason' => $workOrder->cancellation_reason,
            'selected_repair_log_id' => $canSeeRepairDetails
                ? $workOrder->selected_repair_log_id
                : null,
            'created_at' => $workOrder->created_at,
            'updated_at' => $workOrder->updated_at,
            'asset_item' => $this->presentAsset($workOrder->assetItem),
            'assigned_tech' => $this->presentUser($workOrder->assignedTech),
            'reported_by' => $this->presentUser($workOrder->reportedBy),
            'fault_category' => $workOrder->faultCategory
                ? [
                    'id' => $workOrder->faultCategory->id,
                    'name' => $workOrder->faultCategory->name,
                ]
                : null,
            'photos' => $isOperator && ! $canSeeRepairDetails
                ? []
                : $workOrder->photos
                    ->map(fn (WorkOrderPhoto $photo) => $this->presentWorkOrderPhoto($photo))
                    ->values()
                    ->all(),
            'downtime_record' => $workOrder->downtimeRecord
                ? [
                    'id' => $workOrder->downtimeRecord->id,
                    'downtime_category' => $workOrder->downtimeRecord->downtime_category,
                    'is_unplanned_failure' => $workOrder->downtimeRecord->is_unplanned_failure,
                    'started_at' => $workOrder->downtimeRecord->started_at,
                    'ended_at' => $workOrder->downtimeRecord->ended_at,
                    'total_downtime_minutes' => $workOrder->downtimeRecord->total_downtime_minutes,
                    'root_cause_notes' => $canSeeRepairDetails
                        ? $workOrder->downtimeRecord->root_cause_notes
                        : null,
                ]
                : null,
            'is_operator_view' => $isOperator && ! $canSeeRepairDetails,
            'can' => $this->abilities($workOrder, $user, $latestLog),
        ];

        if ($canSeeRepairDetails) {
            $payload['repair_log'] = $latestLog
                ? ($detail ? $this->presentLog($latestLog, true) : $this->presentLogSummary($latestLog))
                : null;

            if ($detail) {
                $payload['repair_logs'] = $workOrder->repairLogs
                    ->sortBy('revision_number')
                    ->map(fn (RepairLog $log) => $this->presentLog($log, true))
                    ->values()
                    ->all();

                $payload['used_spare_parts'] = $workOrder->usedSpareParts
                    ->map(fn (WorkOrderSparePart $part) => $this->presentSparePart($part))
                    ->values()
                    ->all();
            }
        } else {
            // Operator-safe summary only: technician identity and completion
            // time are enough to support the production release gate.
            $payload['repair_log'] = $latestLog
                ? [
                    'id' => $latestLog->id,
                    'revision_number' => $latestLog->revision_number,
                    'technician' => $this->presentUser($latestLog->technician),
                    'submitted_at' => $latestLog->submitted_at,
                ]
                : null;
        }

        return $payload;
    }

    private function abilities(WorkOrder $workOrder, User $user, ?RepairLog $latestLog): array
    {
        $isTechnician = $user->hasRole('Technician');
        $isTechnicalManager = $user->hasRole('Technical Manager');
        $isAssignedTech = (int) $workOrder->assigned_tech_id === (int) $user->id;
        $latestIsReviewable = $latestLog && ! $latestLog->superseded_at;

        $canSubmitLog = $isTechnician && $isAssignedTech && (
            in_array($workOrder->status, [
                WorkOrder::STATUS_IN_PROGRESS,
                WorkOrder::STATUS_HANDOVER,
                WorkOrder::STATUS_REOPENED,
            ], true)
            || (
                $latestLog?->technical_review_status === RepairLog::REVIEW_REVISION_REQUESTED
                && $workOrder->status === WorkOrder::STATUS_READY_FOR_VERIFICATION
            )
        );

        $isPreventive = $workOrder->type === 'Preventive_Scheduled'
            || $workOrder->source === WorkOrder::SOURCE_PM;

        return [
            'accept' => $isTechnician && $isAssignedTech && $workOrder->status === WorkOrder::STATUS_PENDING,
            'start' => $isTechnician && $isAssignedTech && in_array($workOrder->status, [
                WorkOrder::STATUS_ASSIGNED,
                WorkOrder::STATUS_REOPENED,
            ], true),
            'handover' => ! $isPreventive && $isTechnician && $isAssignedTech && $workOrder->status === WorkOrder::STATUS_IN_PROGRESS,
            'shift_handoff' => $isTechnician && $isAssignedTech && $workOrder->status === WorkOrder::STATUS_IN_PROGRESS,
            'submit_log' => $canSubmitLog,
            'verify_production' => ! $isPreventive
                && $user->can('repair_logs.verify')
                && in_array($workOrder->status, [
                    WorkOrder::STATUS_HANDOVER,
                    WorkOrder::STATUS_READY_FOR_VERIFICATION,
                ], true)
                && $workOrder->production_verification_status === WorkOrder::PRODUCTION_PENDING,
            'review_technical' => $isTechnicalManager
                && $latestIsReviewable
                && $latestLog?->technical_review_status === RepairLog::REVIEW_PENDING
                && ($isPreventive || $workOrder->production_verification_status === WorkOrder::PRODUCTION_APPROVED),
            'reopen' => $isTechnicalManager && in_array($workOrder->status, [
                WorkOrder::STATUS_COMPLETED,
                WorkOrder::STATUS_REJECTED,
            ], true),
            'assign' => $isTechnicalManager && in_array($workOrder->status, [
                WorkOrder::STATUS_PENDING,
                WorkOrder::STATUS_ASSIGNED,
                WorkOrder::STATUS_REOPENED,
            ], true),
            'select_history' => $isTechnicalManager,
            'cancel' => $isTechnicalManager && ! in_array($workOrder->status, [
                WorkOrder::STATUS_COMPLETED,
                WorkOrder::STATUS_REJECTED,
            ], true),
            'delete' => ($isTechnicalManager || (int) $workOrder->reported_by_user_id === (int) $user->id)
                && $workOrder->status === WorkOrder::STATUS_PENDING
                && $workOrder->assigned_tech_id === null
                && empty($workOrder->shift_handoffs),
            'feedback' => ($isTechnician || $isTechnicalManager)
                && ! in_array($workOrder->status, [
                    WorkOrder::STATUS_COMPLETED,
                    WorkOrder::STATUS_REJECTED,
                ], true),
            'view_log_details' => $isTechnician || $isTechnicalManager,
        ];
    }

    private function presentLogSummary(RepairLog $log): array
    {
        return [
            'id' => $log->id,
            'revision_number' => $log->revision_number,
            'technician' => $this->presentUser($log->technician),
            'repair_action_summary' => $log->repair_action_summary,
            'labor_hours' => $log->labor_hours,
            'technical_manager_approved' => $log->technical_manager_approved,
            'operator_verified' => $log->operator_verified,
            'technical_review_status' => $log->technical_review_status,
            'technical_rejection_reason' => $log->technical_rejection_reason,
            'submitted_at' => $log->submitted_at,
            'superseded_at' => $log->superseded_at,
        ];
    }

    private function presentLog(RepairLog $log, bool $full): array
    {
        if (! $full) {
            return [
                'id' => $log->id,
                'revision_number' => $log->revision_number,
                'technician' => $this->presentUser($log->technician),
                'submitted_at' => $log->submitted_at,
            ];
        }

        $feedback = $log->relationLoaded('feedback')
            ? $log->feedback->map(fn (RepairLogFeedback $item) => $this->presentFeedback($item))->values()->all()
            : [];

        return [
            'id' => $log->id,
            'work_order_id' => $log->work_order_id,
            'revision_number' => $log->revision_number,
            'technician_user_id' => $log->technician_user_id,
            'technician' => $this->presentUser($log->technician),
            'repair_action_summary' => $log->repair_action_summary,
            'repair_secret_notes' => $log->repair_secret_notes,
            'labor_hours' => $log->labor_hours,
            'photo_path' => $log->photo_path,
            'photo_url' => $log->photo_url,
            'technical_manager_approved' => $log->technical_manager_approved,
            'operator_verified' => $log->operator_verified,
            'technical_review_status' => $log->technical_review_status,
            'technical_reviewed_by' => $log->technical_reviewed_by,
            'technical_reviewed_at' => $log->technical_reviewed_at,
            'technical_rejection_reason' => $log->technical_rejection_reason,
            'submitted_at' => $log->submitted_at,
            'superseded_at' => $log->superseded_at,
            'superseded_by' => $log->superseded_by,
            'created_at' => $log->created_at,
            'updated_at' => $log->updated_at,
            'photos' => $log->relationLoaded('photos')
                ? $log->photos->map(fn (RepairLogPhoto $photo) => [
                    'id' => $photo->id,
                    'photo_path' => $photo->photo_path,
                    'photo_url' => $photo->photo_url,
                    'caption' => $photo->caption,
                ])->values()->all()
                : [],
            'steps' => $log->relationLoaded('steps')
                ? $log->steps->map(fn (RepairLogStep $step) => [
                    'id' => $step->id,
                    'step_number' => $step->step_number,
                    'description' => $step->description,
                    'photos' => $step->relationLoaded('photos')
                        ? $step->photos->map(fn (RepairLogStepPhoto $photo) => [
                            'id' => $photo->id,
                            'photo_path' => $photo->photo_path,
                            'photo_url' => $photo->photo_url,
                            'caption' => $photo->caption,
                        ])->values()->all()
                        : [],
                    'feedback' => $log->relationLoaded('feedback')
                        ? $log->feedback
                            ->where('step_id', $step->id)
                            ->map(fn (RepairLogFeedback $item) => $this->presentFeedback($item))
                            ->values()
                            ->all()
                        : [],
                ])->values()->all()
                : [],
            'used_spare_parts' => $log->relationLoaded('usedSpareParts')
                ? $log->usedSpareParts
                    ->map(fn (WorkOrderSparePart $part) => $this->presentSparePart($part))
                    ->values()
                    ->all()
                : [],
            'feedback' => $feedback,
        ];
    }

    private function presentAsset($asset): ?array
    {
        if (! $asset) {
            return null;
        }

        return [
            'id' => $asset->id,
            'name' => $asset->name,
            'status' => $asset->status,
            'manufacturer' => $asset->manufacturer,
            'model_number' => $asset->model_number,
            'serial_number' => $asset->serial_number,
            'qr_code_uid' => $asset->qr_code_uid,
            'qr_url' => $asset->qr_url,
            'image_url' => $asset->image_url,
            'criticality_level' => $asset->criticality_level,
            'department_id' => $asset->department_id,
        ];
    }

    private function presentUser($user): ?array
    {
        if (! $user) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
        ];
    }

    private function presentFeedback(RepairLogFeedback $feedback): array
    {
        return [
            'id' => $feedback->id,
            'repair_log_id' => $feedback->repair_log_id,
            'step_id' => $feedback->step_id,
            'author' => $this->presentUser($feedback->author),
            'message' => $feedback->message,
            'is_system' => $feedback->is_system,
            'created_at' => $feedback->created_at,
        ];
    }

    private function presentWorkOrderPhoto(WorkOrderPhoto $photo): array
    {
        return [
            'id' => $photo->id,
            'photo_path' => $photo->photo_path,
            'photo_url' => $photo->photo_url,
            'caption' => $photo->caption,
        ];
    }

    private function presentSparePart(WorkOrderSparePart $part): array
    {
        return [
            'id' => $part->id,
            'spare_part_id' => $part->spare_part_id,
            'part_name' => $part->sparePart?->part_name,
            'quantity_used' => $part->quantity_used,
            'unit_cost' => $part->unit_cost,
            'total_cost' => $part->total_cost,
        ];
    }
}
