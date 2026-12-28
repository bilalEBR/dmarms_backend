<?php

namespace App\Modules\Maintenance\Events;

use App\Modules\Auth\Models\User;
use App\Modules\Maintenance\Models\WorkOrder;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class WorkOrderUpdatedBroadcast implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $workOrderId;
    public string $workOrderNumber;
    public string $status;
    public string $action;
    public int $tenantId;
    public int $plantId;
    public ?int $assignedTechId;
    public ?int $reportedBy;
    public ?int $actorId;
    public ?string $actorName;
    public ?string $assetName;
    public ?string $productionVerificationStatus;
    public ?string $type;
    public ?string $source;

    public function __construct(WorkOrder $workOrder, string $action, ?User $actor = null)
    {
        $workOrder->loadMissing('assetItem:id,name');

        $this->workOrderId = (int) $workOrder->id;
        $this->workOrderNumber = (string) $workOrder->work_order_number;
        $this->status = (string) $workOrder->status;
        $this->action = $action;
        $this->tenantId = (int) $workOrder->tenant_id;
        $this->plantId = (int) $workOrder->plant_id;
        $this->assignedTechId = $workOrder->assigned_tech_id ? (int) $workOrder->assigned_tech_id : null;
        $this->reportedBy = $workOrder->reported_by ? (int) $workOrder->reported_by : null;
        $this->actorId = $actor ? (int) $actor->id : null;
        $this->actorName = $actor?->name;
        $this->assetName = $workOrder->assetItem?->name;
        $this->productionVerificationStatus = $workOrder->production_verification_status;
        $this->type = $workOrder->type;
        $this->source = $workOrder->source;
    }

    /**
     * Broadcast after the surrounding DB transaction commits, never failing the HTTP request.
     */
    public static function dispatchSafely(WorkOrder $workOrder, string $action, ?User $actor = null): void
    {
        DB::afterCommit(function () use ($workOrder, $action, $actor): void {
            try {
                static::dispatch($workOrder, $action, $actor);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel("plant.{$this->plantId}.maintenance"),
        ];

        if ($this->assignedTechId !== null) {
            $channels[] = new PrivateChannel("user.{$this->assignedTechId}");
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'maintenance.work-order.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'work_order_id' => $this->workOrderId,
            'work_order_number' => $this->workOrderNumber,
            'status' => $this->status,
            'action' => $this->action,
            'tenant_id' => $this->tenantId,
            'plant_id' => $this->plantId,
            'assigned_tech_id' => $this->assignedTechId,
            'reported_by' => $this->reportedBy,
            'actor_id' => $this->actorId,
            'actor_name' => $this->actorName,
            'asset_name' => $this->assetName,
            'production_verification_status' => $this->productionVerificationStatus,
            'type' => $this->type,
            'source' => $this->source,
        ];
    }
}

