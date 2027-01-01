<?php

namespace App\Modules\Maintenance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Inventory\Models\SparePart;
use App\Modules\Inventory\Models\StockTransaction;
use App\Modules\Maintenance\Events\WorkOrderUpdatedBroadcast;
use App\Modules\Maintenance\Models\RepairLog;
use App\Modules\Maintenance\Models\RepairLogFeedback;
use App\Modules\Maintenance\Models\RepairLogPhoto;
use App\Modules\Maintenance\Models\RepairLogStep;
use App\Modules\Maintenance\Models\RepairLogStepPhoto;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Maintenance\Models\WorkOrderSparePart;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class RepairLogService
{
    public function __construct(private readonly WorkOrderWorkflowService $workflow)
    {
    }

    /**
     * Submit a new repair-log revision. Older revisions are soft-superseded
     * so the full repair history remains auditable.
     */
    public function submit(WorkOrder $workOrder, User $actor, array $data): RepairLog
    {
        $this->workflow->assertAssignedTechnician($workOrder, $actor);

        return DB::transaction(function () use ($workOrder, $actor, $data) {
            $latest = $workOrder->repairLogs()
                ->orderByDesc('revision_number')
                ->lockForUpdate()
                ->first();

            $revisionRequested = $latest
                && $latest->technical_review_status === RepairLog::REVIEW_REVISION_REQUESTED;

            $allowedStatus = in_array($workOrder->status, [
                WorkOrder::STATUS_IN_PROGRESS,
                WorkOrder::STATUS_HANDOVER,
                WorkOrder::STATUS_REOPENED,
            ], true);

            $revisionSubmission = $revisionRequested
                && $workOrder->status === WorkOrder::STATUS_READY_FOR_VERIFICATION;

            if (! $allowedStatus && ! $revisionSubmission) {
                $this->fail('A repair log can only be submitted while the work order is in progress, handed over, reopened, or awaiting a requested revision.');
            }

            if ($latest && ! $latest->superseded_at) {
                $previousLogAt = $latest->technical_reviewed_at ?? $latest->submitted_at;
                $isReopenedCycle = $workOrder->status === WorkOrder::STATUS_REOPENED
                    || ($workOrder->reopened_at !== null && $previousLogAt !== null && $workOrder->reopened_at->gte($previousLogAt));

                if (
                    $latest->technical_review_status === RepairLog::REVIEW_APPROVED
                    && ! $revisionRequested
                    && ! $isReopenedCycle
                ) {
                    $this->fail('An approved repair log cannot be overwritten unless the work order is reopened or a revision was requested.');
                }

                $latest->update([
                    'superseded_at' => Carbon::now(),
                    'superseded_by' => $actor->id,
                ]);

                // A superseded revision is no longer the work order's current
                // approved repair. Drop it from asset history until the
                // Technical Manager selects the replacement revision.
                if ((int) $workOrder->selected_repair_log_id === (int) $latest->id) {
                    $workOrder->update(['selected_repair_log_id' => null]);
                }
            }

            $now = Carbon::now();
            $photoPaths = $this->normalisePaths($data['photos'] ?? []);
            $alreadyProductionApproved = $workOrder->production_verification_status === WorkOrder::PRODUCTION_APPROVED;

            $log = RepairLog::create([
                'tenant_id' => $workOrder->tenant_id,
                'plant_id' => $workOrder->plant_id,
                'work_order_id' => $workOrder->id,
                'revision_number' => $latest ? $latest->revision_number + 1 : 1,
                'technician_user_id' => $actor->id,
                'repair_action_summary' => $data['repair_action_summary'],
                'repair_secret_notes' => $data['repair_secret_notes'],
                'labor_hours' => $data['labor_hours'] ?? 0,
                'photo_path' => $photoPaths[0] ?? null,
                'technical_manager_approved' => false,
                'operator_verified' => $alreadyProductionApproved,
                'technical_review_status' => RepairLog::REVIEW_PENDING,
                'submitted_at' => $now,
            ]);

            foreach ($photoPaths as $index => $path) {
                RepairLogPhoto::create([
                    'repair_log_id' => $log->id,
                    'photo_path' => $path,
                    'caption' => $data['photo_captions'][$index] ?? null,
                ]);
            }

            foreach ($data['steps'] ?? [] as $index => $stepData) {
                $step = RepairLogStep::create([
                    'repair_log_id' => $log->id,
                    'step_number' => $index + 1,
                    'description' => $stepData['description'],
                ]);

                foreach ($this->normalisePaths($stepData['photo_paths'] ?? []) as $stepPhotoPath) {
                    RepairLogStepPhoto::create([
                        'step_id' => $step->id,
                        'photo_path' => $stepPhotoPath,
                    ]);
                }
            }

            $this->consumeSpareParts($workOrder, $actor, $log, $data['spare_parts'] ?? []);

            if ($workOrder->status !== WorkOrder::STATUS_COMPLETED) {
                $workOrder->update([
                    'status' => WorkOrder::STATUS_READY_FOR_VERIFICATION,
                    'handover_at' => $workOrder->handover_at ?? $now,
                    'ready_for_verification_at' => $now,
                    'production_verification_status' => $alreadyProductionApproved
                        ? WorkOrder::PRODUCTION_APPROVED
                        : WorkOrder::PRODUCTION_PENDING,
                    'production_verified_at' => $alreadyProductionApproved
                        ? $workOrder->production_verified_at
                        : null,
                    'production_verified_by' => $alreadyProductionApproved
                        ? $workOrder->production_verified_by
                        : null,
                    'production_rejection_reason' => null,
                ]);
            }

            $this->feedback(
                $log,
                $actor,
                'Repair log revision ' . $log->revision_number . ' submitted for review.',
                null,
                true
            );

            WorkOrderUpdatedBroadcast::dispatchSafely($workOrder->fresh(), 'repair_submitted', $actor);

            return $log->fresh([
                'technician',
                'photos',
                'steps.photos',
                'feedback.author',
            ]);
        });
    }

    public function approveTechnical(RepairLog $log, User $actor): RepairLog
    {
        $this->assertReviewable($log);

        if ($log->technical_review_status !== RepairLog::REVIEW_PENDING) {
            $this->fail('Only a pending repair log can be approved.');
        }

        $workOrder = $log->workOrder;
        $isPreventive = $this->workflow->isPreventive($workOrder);

        if (! $isPreventive && $workOrder->production_verification_status !== WorkOrder::PRODUCTION_APPROVED) {
            $this->fail('Operator production release must be approved before technical review approval.');
        }

        $now = Carbon::now();
        $log->update([
            'technical_review_status' => RepairLog::REVIEW_APPROVED,
            'technical_manager_approved' => true,
            'technical_reviewed_by' => $actor->id,
            'technical_reviewed_at' => $now,
            'technical_rejection_reason' => null,
        ]);

        $workOrder = $log->workOrder;

        if (! in_array($workOrder->status, [
            WorkOrder::STATUS_COMPLETED,
            WorkOrder::STATUS_REJECTED,
        ], true)) {
            if (! $isPreventive && $workOrder->production_verification_status === WorkOrder::PRODUCTION_PENDING) {
                $workOrder->update(['status' => WorkOrder::STATUS_READY_FOR_VERIFICATION]);
            }

            $this->workflow->softCloseIfReady($workOrder, $actor);
        }

        $this->feedback($log, $actor, 'Technical Review Gate approved.', null, true);

        WorkOrderUpdatedBroadcast::dispatchSafely($workOrder->fresh(), 'technical_approved', $actor);

        return $log->fresh(['technicalReviewedBy', 'feedback.author']);
    }

    public function requestRevision(RepairLog $log, User $actor, string $reason): RepairLog
    {
        $this->assertReviewable($log);

        $workOrder = $log->workOrder;

        if ($workOrder->status === WorkOrder::STATUS_COMPLETED) {
            $this->fail('A completed work order cannot be revised.');
        }

        $now = Carbon::now();
        $log->update([
            'technical_review_status' => RepairLog::REVIEW_REVISION_REQUESTED,
            'technical_manager_approved' => false,
            'technical_reviewed_by' => $actor->id,
            'technical_reviewed_at' => $now,
            'technical_rejection_reason' => $reason,
        ]);

        $workOrder = $log->workOrder;

        $this->feedback($log, $actor, 'Revision requested: ' . $reason, null, true);

        WorkOrderUpdatedBroadcast::dispatchSafely($workOrder->fresh(), 'revision_requested', $actor);

        return $log->fresh(['technicalReviewedBy', 'feedback.author']);
    }

    public function reject(RepairLog $log, User $actor, string $reason): RepairLog
    {
        $this->assertReviewable($log);

        if ($log->technical_review_status !== RepairLog::REVIEW_PENDING) {
            $this->fail('Only a pending repair log can be rejected.');
        }

        $now = Carbon::now();
        $log->update([
            'technical_review_status' => RepairLog::REVIEW_REJECTED,
            'technical_manager_approved' => false,
            'technical_reviewed_by' => $actor->id,
            'technical_reviewed_at' => $now,
            'technical_rejection_reason' => $reason,
        ]);

        $workOrder = $log->workOrder;

        if ($workOrder->status !== WorkOrder::STATUS_COMPLETED) {
            $this->workflow->cancel($workOrder, $actor, $reason);
        }

        $this->feedback($log, $actor, 'Repair log rejected: ' . $reason, null, true);

        WorkOrderUpdatedBroadcast::dispatchSafely($workOrder->fresh(), 'rejected', $actor);

        return $log->fresh(['technicalReviewedBy', 'feedback.author']);
    }

    public function approveProduction(RepairLog $log, User $actor): RepairLog
    {
        $this->assertLatestLog($log);

        $workOrder = $this->workflow->productionApprove($log->workOrder, $actor);
        $log->update(['operator_verified' => true]);

        return $log->fresh(['feedback.author', 'workOrder']);
    }

    public function rejectProduction(RepairLog $log, User $actor, string $reason): RepairLog
    {
        $this->assertLatestLog($log);

        $workOrder = $this->workflow->productionReject($log->workOrder, $actor, $reason);
        $log->update(['operator_verified' => false]);

        return $log->fresh(['feedback.author', 'workOrder']);
    }

    public function feedback(
        RepairLog $log,
        User $actor,
        string $message,
        ?int $stepId = null,
        bool $isSystem = false
    ): RepairLogFeedback {
        if (! $isSystem) {
            $log->loadMissing('workOrder');
            if ($log->workOrder && in_array($log->workOrder->status, [
                WorkOrder::STATUS_COMPLETED,
                WorkOrder::STATUS_REJECTED,
            ], true)) {
                $this->fail('Feedback cannot be sent on a completed or rejected work order.');
            }
        }

        if ($stepId !== null) {
            $step = $log->steps()->whereKey($stepId)->first();

            if (! $step) {
                $this->fail('The selected repair step does not belong to this repair log.');
            }
        }

        $feedback = RepairLogFeedback::create([
            'repair_log_id' => $log->id,
            'step_id' => $stepId,
            'author_id' => $actor->id,
            'message' => $message,
            'is_system' => $isSystem,
        ]);

        if (! $isSystem) {
            $log->loadMissing('workOrder');
            if ($log->workOrder) {
                WorkOrderUpdatedBroadcast::dispatchSafely($log->workOrder, 'feedback_added', $actor);
            }
        }

        return $feedback->load('author');
    }

    /**
     * @param  array<int, mixed>  $paths
     * @return array<int, string>
     */
    private function normalisePaths(array $paths): array
    {
        return collect($paths)
            ->filter(fn ($path) => is_string($path) && trim($path) !== '')
            ->map(fn ($path) => trim($path))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array{id:int|string, quantity:int|string}>  $spareParts
     */
    private function consumeSpareParts(WorkOrder $workOrder, User $actor, RepairLog $log, array $spareParts): void
    {
        if ($spareParts === []) {
            return;
        }

        $requested = collect($spareParts)
            ->map(fn ($item) => [
                'id' => (int) ($item['id'] ?? 0),
                'quantity' => (int) ($item['quantity'] ?? 0),
            ])
            ->filter(fn ($item) => $item['id'] > 0 && $item['quantity'] > 0)
            ->groupBy('id')
            ->map(fn ($items) => [
                'id' => $items->first()['id'],
                'quantity' => $items->sum('quantity'),
            ])
            ->values();

        foreach ($requested as $item) {
            $part = SparePart::whereKey($item['id'])->lockForUpdate()->firstOrFail();

            if ($part->stock_quantity < $item['quantity']) {
                $this->fail("Insufficient stock for {$part->part_name}.");
            }

            $quantity = $item['quantity'];
            $unitCost = (float) $part->unit_cost;

            WorkOrderSparePart::create([
                'tenant_id' => $workOrder->tenant_id,
                'plant_id' => $workOrder->plant_id,
                'work_order_id' => $workOrder->id,
                'repair_log_id' => $log->id,
                'spare_part_id' => $part->id,
                'quantity_used' => $quantity,
                'unit_cost' => $unitCost,
                'total_cost' => $unitCost * $quantity,
            ]);

            $part->decrement('stock_quantity', $quantity);

            StockTransaction::create([
                'tenant_id' => $part->tenant_id,
                'plant_id' => $part->plant_id,
                'spare_part_id' => $part->id,
                'user_id' => $actor->id,
                'transaction_type' => 'Stock-Out',
                'quantity' => $quantity,
                'reference_note' => "Work order {$workOrder->work_order_number}, repair log revision {$log->revision_number}",
            ]);
        }
    }

    private function assertReviewable(RepairLog $log): void
    {
        if ($log->superseded_at) {
            $this->fail('A superseded repair-log revision cannot be reviewed.');
        }
    }

    private function assertLatestLog(RepairLog $log): void
    {
        if ($log->superseded_at) {
            $this->fail('A superseded repair-log revision cannot be verified.');
        }

        $latest = $log->workOrder->repairLog()->first();

        if (! $latest || (int) $latest->id !== (int) $log->id) {
            $this->fail('Only the latest repair-log revision can be verified.');
        }
    }

    private function fail(string $message): never
    {
        throw new HttpException(422, $message);
    }
}
