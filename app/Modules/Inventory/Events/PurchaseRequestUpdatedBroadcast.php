<?php

namespace App\Modules\Inventory\Events;

use App\Modules\Auth\Models\User;
use App\Modules\Inventory\Models\PurchaseRequest;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class PurchaseRequestUpdatedBroadcast implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $purchaseRequestId;
    public int $sparePartId;
    public string $partName;
    public bool $isImported;
    public int $requestedQuantity;
    public string $status;
    public string $action;
    public int $tenantId;
    public int $plantId;
    public ?string $plantName;
    public int $requestedByUserId;
    public ?int $actorId;
    public ?string $actorName;

    public function __construct(PurchaseRequest $pr, string $action, ?User $actor = null)
    {
        $pr->loadMissing(['sparePart:id,part_name,is_imported', 'plant:id,plant_name']);

        $this->purchaseRequestId = (int) $pr->id;
        $this->sparePartId = (int) $pr->spare_part_id;
        $this->partName = (string) ($pr->sparePart?->part_name ?? "Part #{$pr->spare_part_id}");
        $this->isImported = (bool) ($pr->sparePart?->is_imported ?? false);
        $this->requestedQuantity = (int) $pr->requested_quantity;
        $this->status = (string) $pr->status;
        $this->action = $action;
        $this->tenantId = (int) $pr->tenant_id;
        $this->plantId = (int) $pr->plant_id;
        $this->plantName = $pr->plant?->plant_name;
        $this->requestedByUserId = (int) $pr->requested_by_user_id;
        $this->actorId = $actor ? (int) $actor->id : null;
        $this->actorName = $actor?->name;
    }

    public static function dispatchSafely(PurchaseRequest $pr, string $action, ?User $actor = null): void
    {
        DB::afterCommit(function () use ($pr, $action, $actor): void {
            try {
                static::dispatch($pr, $action, $actor);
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
        return [
            new PrivateChannel("plant.{$this->plantId}.inventory"),
            new PrivateChannel("tenant.{$this->tenantId}.inventory"),
            new PrivateChannel("user.{$this->requestedByUserId}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'inventory.purchase-request.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'purchase_request_id' => $this->purchaseRequestId,
            'spare_part_id' => $this->sparePartId,
            'part_name' => $this->partName,
            'is_imported' => $this->isImported,
            'requested_quantity' => $this->requestedQuantity,
            'status' => $this->status,
            'action' => $this->action,
            'tenant_id' => $this->tenantId,
            'plant_id' => $this->plantId,
            'plant_name' => $this->plantName,
            'requested_by_user_id' => $this->requestedByUserId,
            'actor_id' => $this->actorId,
            'actor_name' => $this->actorName,
        ];
    }
}

