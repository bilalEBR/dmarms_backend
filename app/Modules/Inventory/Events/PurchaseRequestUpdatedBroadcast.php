<?php

namespace App\Modules\Inventory\Events;

use App\Foundation\Notifications\NotificationDispatcher;
use App\Modules\Auth\Models\User;
use App\Modules\Inventory\Models\PurchaseRequest;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class PurchaseRequestUpdatedBroadcast implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $eventId;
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

        $this->eventId = (string) Str::uuid();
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
                $event = new static($pr, $action, $actor);
                event($event);

                $recipients = [];
                if ($event->action === 'created') {
                    $recipients = User::withoutGlobalScopes()
                        ->where('plant_id', $event->plantId)
                        ->where('is_active', true)
                        ->whereHas('roles', fn ($r) => $r->where('name', 'Plant Manager'))
                        ->pluck('id')
                        ->all();
                    $title = 'Purchase Request Pending Approval';
                    $href = '/inventory/purchase-requests?tab=pending';
                } elseif ($event->action === 'approved') {
                    $companyMgrs = User::withoutGlobalScopes()
                        ->where('tenant_id', $event->tenantId)
                        ->where('is_active', true)
                        ->whereHas('roles', fn ($r) => $r->where('name', 'Company Manager'))
                        ->pluck('id')
                        ->all();
                    $recipients = array_merge([$event->requestedByUserId], $companyMgrs);
                    $title = 'Purchase Request Approved';
                    $href = '/inventory/purchase-requests?tab=requests';
                } elseif ($event->action === 'rejected') {
                    $recipients = [$event->requestedByUserId];
                    $title = 'Purchase Request Rejected';
                    $href = '/inventory/purchase-requests?tab=requests';
                } else {
                    return;
                }

                if ($event->actorId) {
                    $recipients = array_values(array_filter($recipients, fn ($id) => (int) $id !== $event->actorId));
                }

                $sourceLabel = $event->isImported ? 'Imported' : 'Local';
                $actorPart = $event->actorName ? " by {$event->actorName}" : '';
                $message = match ($event->action) {
                    'created' => "{$event->partName} ({$sourceLabel}) × {$event->requestedQuantity}{$actorPart}",
                    'approved' => "{$event->partName} × {$event->requestedQuantity} was approved by Plant Manager",
                    'rejected' => "{$event->partName} × {$event->requestedQuantity} was rejected by Plant Manager",
                    default => "{$event->partName} ({$sourceLabel}) × {$event->requestedQuantity}",
                };

                NotificationDispatcher::dispatch(
                    userIds: $recipients,
                    category: 'inventory',
                    title: $title,
                    message: $message,
                    eventId: $event->eventId,
                    tenantId: $event->tenantId,
                    plantId: $event->plantId,
                    action: "pr_{$event->action}",
                    reference: "PR-{$event->purchaseRequestId}",
                    status: $event->status,
                    href: $href,
                );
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
            'event_id' => $this->eventId,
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

