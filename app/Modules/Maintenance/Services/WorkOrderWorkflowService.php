<?php

namespace App\Modules\Maintenance\Services;

use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\User;
use App\Modules\Maintenance\Events\WorkOrderUpdatedBroadcast;
use App\Modules\Maintenance\Models\DowntimeRecord;
use App\Modules\Maintenance\Models\RepairLog;
use App\Modules\Maintenance\Models\WorkOrder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class WorkOrderWorkflowService
{
    /**
     * Create a work order from a fault report, manual entry, or PM schedule.
     * Tenant/plant are always derived from the selected asset.
     */
    public function create(array $attributes, AssetItem $asset, bool $requiresDowntime): WorkOrder
    {
        return DB::transaction(function () use ($attributes, $asset, $requiresDowntime) {
            $isPreventive = ($attributes['type'] ?? null) === 'Preventive_Scheduled'
                || ($attributes['source'] ?? null) === WorkOrder::SOURCE_PM;

            if ($requiresDowntime && ! $isPreventive) {
                $existingOpen = $this->blockingBreakdownWorkOrdersQuery($asset->id)
                    ->lockForUpdate()
                    ->first();

                if ($existingOpen) {
                    $this->fail(
                        "Machine {$asset->name} already has an active breakdown work order ({$existingOpen->work_order_number})."
                    );
                }
            }

            $now = Carbon::now();

            $workOrder = WorkOrder::create([
                ...$attributes,
                'tenant_id' => $asset->tenant_id,
                'plant_id' => $asset->plant_id,
                'asset_item_id' => $asset->id,
                'work_order_number' => $attributes['work_order_number'] ?? $this->nextNumber(),
                'status' => WorkOrder::STATUS_PENDING,
                'requires_downtime' => $requiresDowntime,
                'downtime_start_at' => $requiresDowntime ? $now : null,
            ]);

            if ($requiresDowntime) {
                AssetItem::whereKey($asset->id)->update(['status' => 'Breakdown']);

                DowntimeRecord::create([
                    'tenant_id' => $asset->tenant_id,
                    'plant_id' => $asset->plant_id,
                    'asset_item_id' => $asset->id,
                    'work_order_id' => $workOrder->id,
                    'downtime_category' => $workOrder->type === 'Preventive_Scheduled'
                        ? 'Planned_Maintenance'
                        : 'Breakdown_Unplanned',
                    'is_unplanned_failure' => $workOrder->type === 'Corrective_Breakdown',
                    'started_at' => $now,
                    'root_cause_notes' => $workOrder->issue_description,
                ]);
            }

            $fresh = $workOrder->fresh();
            $actor = auth()->user();
            WorkOrderUpdatedBroadcast::dispatchSafely(
                $fresh,
                'created',
                $actor instanceof User ? $actor : null
            );

            return $fresh;
        });
    }

    public function nextNumber(): string
    {
        $prefix = 'WO-' . Carbon::now()->format('Ym') . '-';
        $last = WorkOrder::where('work_order_number', 'like', $prefix . '%')
            ->orderByDesc('work_order_number')
            ->value('work_order_number');

        $sequence = $last ? ((int) substr($last, -3)) + 1 : 1;

        do {
            $candidate = $prefix . str_pad((string) $sequence, 3, '0', STR_PAD_LEFT);
            $sequence++;
        } while (WorkOrder::where('work_order_number', $candidate)->exists());

        return $candidate;
    }

    public function assign(WorkOrder $workOrder, int $technicianId, User $actor): WorkOrder
    {
        if (! in_array($workOrder->status, [
            WorkOrder::STATUS_PENDING,
            WorkOrder::STATUS_ASSIGNED,
            WorkOrder::STATUS_REOPENED,
        ], true)) {
            $this->fail('This work order can no longer be assigned.');
        }

        $technician = User::whereKey($technicianId)
            ->whereHas('roles', fn ($query) => $query->where('name', 'Technician'))
            ->firstOrFail();

        $workOrder->update([
            'assigned_tech_id' => $technician->id,
            'assigned_at' => Carbon::now(),
            'assigned_by' => $actor->id,
            'accepted_at' => null,
            'started_at' => null,
            'status' => WorkOrder::STATUS_PENDING,
        ]);

        $fresh = $workOrder->fresh(['assignedTech']);
        WorkOrderUpdatedBroadcast::dispatchSafely($fresh, 'assigned', $actor);

        return $fresh;
    }

    public function accept(WorkOrder $workOrder, User $actor): WorkOrder
    {
        $this->assertAssignedTechnician($workOrder, $actor);

        if ($workOrder->status !== WorkOrder::STATUS_PENDING) {
            $this->fail('Only a pending assignment can be accepted.');
        }

        $workOrder->update([
            'status' => WorkOrder::STATUS_ASSIGNED,
            'accepted_at' => Carbon::now(),
        ]);

        $fresh = $workOrder->fresh();
        WorkOrderUpdatedBroadcast::dispatchSafely($fresh, 'accepted', $actor);

        return $fresh;
    }

    public function start(WorkOrder $workOrder, User $actor): WorkOrder
    {
        $this->assertAssignedTechnician($workOrder, $actor);

        if (! in_array($workOrder->status, [
            WorkOrder::STATUS_ASSIGNED,
            WorkOrder::STATUS_REOPENED,
        ], true)) {
            $this->fail('Only an assigned or reopened work order can be started.');
        }

        $workOrder->update([
            'status' => WorkOrder::STATUS_IN_PROGRESS,
            'started_at' => $workOrder->started_at ?? Carbon::now(),
        ]);

        if ($workOrder->requires_downtime) {
            AssetItem::whereKey($workOrder->asset_item_id)->update(['status' => 'In-Maintenance']);
        }

        $fresh = $workOrder->fresh();
        WorkOrderUpdatedBroadcast::dispatchSafely($fresh, 'started', $actor);

        return $fresh;
    }

    public function handover(WorkOrder $workOrder, User $actor, ?string $notes): WorkOrder
    {
        $this->assertAssignedTechnician($workOrder, $actor);

        if ($workOrder->status !== WorkOrder::STATUS_IN_PROGRESS) {
            $this->fail('Only an in-progress work order can be handed over.');
        }

        $workOrder->update([
            'status' => WorkOrder::STATUS_HANDOVER,
            'handover_at' => Carbon::now(),
            'handover_notes' => $notes,
        ]);

        $fresh = $workOrder->fresh();
        WorkOrderUpdatedBroadcast::dispatchSafely($fresh, 'handed_over', $actor);

        return $fresh;
    }

    /**
     * Hand off an In-Progress work order to the next shift while keeping
     * downtime running and returning the job to TM's awaiting-assignment queue.
     */
    public function shiftHandoff(WorkOrder $workOrder, User $actor, string $note): WorkOrder
    {
        $this->assertAssignedTechnician($workOrder, $actor);

        if ($workOrder->status !== WorkOrder::STATUS_IN_PROGRESS) {
            $this->fail('Only an in-progress work order can be handed off to the next shift.');
        }

        $handoffs = is_array($workOrder->shift_handoffs) ? $workOrder->shift_handoffs : [];
        $handoffs[] = [
            'by_user_id' => (int) $actor->id,
            'by_name' => $actor->name,
            'handed_off_at' => Carbon::now()->toIso8601String(),
            'note' => trim($note),
        ];

        $workOrder->update([
            'status' => WorkOrder::STATUS_PENDING,
            'assigned_tech_id' => null,
            'assigned_at' => null,
            'accepted_at' => null,
            'started_at' => null,
            'shift_handoffs' => $handoffs,
        ]);

        $fresh = $workOrder->fresh();
        WorkOrderUpdatedBroadcast::dispatchSafely($fresh, 'shift_handoff', $actor);

        return $fresh;
    }

    public function isPreventive(WorkOrder $workOrder): bool
    {
        return $workOrder->type === 'Preventive_Scheduled'
            || $workOrder->source === WorkOrder::SOURCE_PM;
    }

    public function productionApprove(WorkOrder $workOrder, User $actor): WorkOrder
    {
        if ($this->isPreventive($workOrder)) {
            $this->fail('Preventive work orders do not require operator verification. Technical Manager approval closes them directly.');
        }

        if (! in_array($workOrder->status, [
            WorkOrder::STATUS_HANDOVER,
            WorkOrder::STATUS_READY_FOR_VERIFICATION,
        ], true)) {
            $this->fail('The work order is not waiting for production verification.');
        }

        if ($workOrder->production_verification_status === WorkOrder::PRODUCTION_APPROVED) {
            $this->fail('The Production Release Gate has already been approved.');
        }

        $now = Carbon::now();

        $workOrder->update([
            'production_verification_status' => WorkOrder::PRODUCTION_APPROVED,
            'production_verified_at' => $now,
            'production_verified_by' => $actor->id,
            'production_rejection_reason' => null,
        ]);

        if ($workOrder->status !== WorkOrder::STATUS_COMPLETED) {
            // Re-verification after rework extends the recorded downtime until
            // the machine is accepted again. Post-close revisions never reach
            // this branch, so a closed work order's MTTR stays frozen.
            $this->endDowntime($workOrder, $now, true);
            $this->releaseAssetIfIdle($workOrder);
            $this->softCloseIfReady($workOrder, $actor);
        }

        $fresh = $workOrder->fresh();
        WorkOrderUpdatedBroadcast::dispatchSafely($fresh, 'production_approved', $actor);

        return $fresh;
    }

    public function productionReject(WorkOrder $workOrder, User $actor, string $reason): WorkOrder
    {
        if ($this->isPreventive($workOrder)) {
            $this->fail('Preventive work orders do not require operator verification. Technical Manager approval closes them directly.');
        }

        if (! in_array($workOrder->status, [
            WorkOrder::STATUS_HANDOVER,
            WorkOrder::STATUS_READY_FOR_VERIFICATION,
        ], true)) {
            $this->fail('The work order is not waiting for production verification.');
        }

        if ($workOrder->production_verification_status === WorkOrder::PRODUCTION_APPROVED) {
            $this->fail('The Production Release Gate has already been approved. Request a revision instead.');
        }

        $workOrder->update([
            'production_verification_status' => WorkOrder::PRODUCTION_REJECTED,
            'production_verified_at' => Carbon::now(),
            'production_verified_by' => $actor->id,
            'production_rejection_reason' => $reason,
            'status' => WorkOrder::STATUS_REOPENED,
        ]);

        if ($workOrder->requires_downtime) {
            $this->resumeDowntime($workOrder, Carbon::now());
        }

        $fresh = $workOrder->fresh();
        WorkOrderUpdatedBroadcast::dispatchSafely($fresh, 'production_rejected', $actor);

        return $fresh;
    }

    public function softCloseIfReady(WorkOrder $workOrder, ?User $actor = null): void
    {
        $workOrder->refresh();

        if (in_array($workOrder->status, [
            WorkOrder::STATUS_COMPLETED,
            WorkOrder::STATUS_REJECTED,
        ], true)) {
            return;
        }

        $log = $workOrder->repairLog()->first();
        $productionSatisfied = $this->isPreventive($workOrder)
            || $workOrder->production_verification_status === WorkOrder::PRODUCTION_APPROVED;

        if (
            $log
            && $log->technical_review_status === RepairLog::REVIEW_APPROVED
            && $productionSatisfied
        ) {
            $now = Carbon::now();
            $this->endDowntime($workOrder, $now, false);

            $workOrder->update([
                'status' => WorkOrder::STATUS_COMPLETED,
                'soft_closed_at' => $workOrder->soft_closed_at ?? $now,
                'closed_at' => $workOrder->closed_at ?? $now,
                'closed_by' => $workOrder->closed_by ?? $actor?->id ?? $log->technical_reviewed_by,
                'mttr_minutes' => $workOrder->mttr_minutes ?? $this->calculateMttr($workOrder->fresh()),
            ]);

            $this->releaseAssetIfIdle($workOrder);
        }
    }

    public function reopen(WorkOrder $workOrder, User $actor, string $reason): WorkOrder
    {
        if (! in_array($workOrder->status, [
            WorkOrder::STATUS_COMPLETED,
            WorkOrder::STATUS_REJECTED,
        ], true)) {
            $this->fail('Only a closed or rejected work order can be reopened.');
        }

        return DB::transaction(function () use ($workOrder, $reason) {
            $now = Carbon::now();
            $attributes = [
                'status' => WorkOrder::STATUS_REOPENED,
                'reopened_at' => $now,
                'reopen_reason' => $reason,
                'cancellation_reason' => null,
                'closed_at' => null,
                'closed_by' => null,
                'soft_closed_at' => null,
                'mttr_minutes' => null,
                'production_verification_status' => WorkOrder::PRODUCTION_PENDING,
                'production_verified_at' => null,
                'production_verified_by' => null,
                'production_rejection_reason' => null,
            ];

            // A reopened repair is a new downtime cycle. Reset the record so
            // MTTR measures this repair rather than the operating time between
            // the previous close and the reopen.
            if ($workOrder->requires_downtime) {
                $this->resumeDowntime($workOrder, $now, true);
                $attributes['downtime_start_at'] = $now;
                $attributes['downtime_end_at'] = null;
            }

            $workOrder->update($attributes);

            $fresh = $workOrder->fresh();
            $actor = auth()->user();
            WorkOrderUpdatedBroadcast::dispatchSafely(
                $fresh,
                'reopened',
                $actor instanceof User ? $actor : null
            );

            return $fresh;
        });
    }

    /**
     * Put an asset back into breakdown state for continued work. When the
     * previous downtime cycle already ended, start a fresh cycle so the
     * operating time between cycles is not counted as downtime.
     */
    public function resumeDowntime(WorkOrder $workOrder, Carbon $at, bool $force = false): void
    {
        if (! $workOrder->requires_downtime) {
            return;
        }

        $downtime = $workOrder->downtimeRecord()->first();

        if ($downtime && $downtime->ended_at === null && ! $force) {
            AssetItem::whereKey($workOrder->asset_item_id)->update(['status' => 'Breakdown']);

            return;
        }

        if ($downtime) {
            $downtime->update([
                'started_at' => $at,
                'ended_at' => null,
                'total_downtime_minutes' => null,
            ]);
        } else {
            DowntimeRecord::create([
                'tenant_id' => $workOrder->tenant_id,
                'plant_id' => $workOrder->plant_id,
                'asset_item_id' => $workOrder->asset_item_id,
                'work_order_id' => $workOrder->id,
                'downtime_category' => $workOrder->type === 'Preventive_Scheduled'
                    ? 'Planned_Maintenance'
                    : 'Breakdown_Unplanned',
                'is_unplanned_failure' => $workOrder->type === 'Corrective_Breakdown',
                'started_at' => $at,
                'root_cause_notes' => $workOrder->issue_description,
            ]);
        }

        $workOrder->update([
            'downtime_start_at' => $at,
            'downtime_end_at' => null,
        ]);

        AssetItem::whereKey($workOrder->asset_item_id)->update(['status' => 'Breakdown']);
    }

    public function cancel(WorkOrder $workOrder, User $actor, ?string $reason): WorkOrder
    {
        if ($workOrder->status === WorkOrder::STATUS_COMPLETED) {
            $this->fail('A completed work order cannot be cancelled.');
        }

        $now = Carbon::now();
        $this->endDowntime($workOrder, $now, false);

        $workOrder->update([
            'status' => WorkOrder::STATUS_REJECTED,
            'cancellation_reason' => $reason,
            'closed_at' => $now,
            'closed_by' => $actor->id,
            'mttr_minutes' => $this->calculateMttr($workOrder),
        ]);

        $this->releaseAssetIfIdle($workOrder);

        return $workOrder->fresh();
    }

    public function deleteUnassigned(WorkOrder $workOrder, User $actor): void
    {
        if (
            $workOrder->status !== WorkOrder::STATUS_PENDING
            || $workOrder->assigned_tech_id !== null
        ) {
            $this->fail('Only pending unassigned work orders can be deleted.');
        }

        if ($workOrder->repairLogs()->exists() || $workOrder->usedSpareParts()->exists() || ! empty($workOrder->shift_handoffs)) {
            $this->fail('This work order already has repair or shift handoff activity and cannot be deleted.');
        }

        DB::transaction(function () use ($workOrder, $actor): void {
            $workOrder->loadMissing('assetItem:id,name');
            $snapshot = clone $workOrder;

            $workOrder->downtimeRecord()->delete();
            $workOrder->photos()->delete();
            $workOrder->delete();

            $this->releaseAssetIfIdle($snapshot);
            WorkOrderUpdatedBroadcast::dispatchSafely($snapshot, 'deleted', $actor);
        });
    }

    public function endDowntime(WorkOrder $workOrder, Carbon $at, bool $force = false): void
    {
        if (! $workOrder->requires_downtime) {
            return;
        }

        $downtime = $workOrder->downtimeRecord()->first();

        if (! $downtime) {
            return;
        }

        if ($downtime->ended_at && ! $force) {
            return;
        }

        $minutes = max(0, (int) round(
            Carbon::parse($downtime->started_at)->diffInMinutes($at)
        ));

        $downtime->update([
            'ended_at' => $at,
            'total_downtime_minutes' => $minutes,
        ]);

        $workOrder->update(['downtime_end_at' => $at]);
    }

    public function releaseAssetIfIdle(WorkOrder $workOrder): void
    {
        $otherOpen = WorkOrder::where('asset_item_id', $workOrder->asset_item_id)
            ->where('id', '!=', $workOrder->id)
            ->whereIn('status', WorkOrder::OPEN_STATUSES)
            ->where('requires_downtime', true)
            ->where(function ($query) {
                $query->whereNull('production_verification_status')
                    ->orWhere('production_verification_status', '!=', WorkOrder::PRODUCTION_APPROVED);
            })
            ->exists();

        if (! $otherOpen) {
            AssetItem::whereKey($workOrder->asset_item_id)->update(['status' => 'Operating']);
        }
    }

    /**
     * Query open corrective (non-preventive) downtime work orders that have not
     * yet passed the Production Release Gate.
     */
    private function blockingBreakdownWorkOrdersQuery(int $assetId)
    {
        return WorkOrder::where('asset_item_id', $assetId)
            ->whereIn('status', WorkOrder::OPEN_STATUSES)
            ->where('requires_downtime', true)
            ->where(function ($query) {
                $query->whereNull('type')
                    ->orWhere('type', '!=', 'Preventive_Scheduled');
            })
            ->where(function ($query) {
                $query->whereNull('source')
                    ->orWhere('source', '!=', WorkOrder::SOURCE_PM);
            })
            ->where(function ($query) {
                $query->whereNull('production_verification_status')
                    ->orWhere('production_verification_status', '!=', WorkOrder::PRODUCTION_APPROVED);
            });
    }

    public function calculateMttr(WorkOrder $workOrder): ?int
    {
        if (! $workOrder->requires_downtime) {
            return null;
        }

        $downtime = $workOrder->downtimeRecord()->first();

        if (! $downtime) {
            return null;
        }

        $end = $downtime->ended_at ?? Carbon::now();

        return max(0, (int) round(
            Carbon::parse($downtime->started_at)->diffInMinutes($end)
        ));
    }

    public function assertAssignedTechnician(WorkOrder $workOrder, User $actor): void
    {
        if ((int) $workOrder->assigned_tech_id !== (int) $actor->id) {
            throw new HttpException(403, 'This work order is assigned to another technician.');
        }
    }

    private function fail(string $message): never
    {
        throw new HttpException(422, $message);
    }
}
