<?php

namespace App\Modules\Inventory\Events;

use App\Foundation\Notifications\NotificationDispatcher;
use App\Modules\Auth\Models\User;
use App\Modules\Inventory\Models\SparePart;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class LowStockAlertBroadcast implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $eventId;
    public int $sparePartId;
    public string $partName;
    public bool $isImported;
    public int $stockQuantity;
    public int $minimumStockLevel;
    public int $tenantId;
    public int $plantId;
    public ?string $plantName;
    public ?int $actorId;
    public ?string $actorName;

    public function __construct(SparePart $part, ?User $actor = null)
    {
        $part->loadMissing('plant:id,plant_name');

        $this->eventId = (string) Str::uuid();
        $this->sparePartId = (int) $part->id;
        $this->partName = (string) $part->part_name;
        $this->isImported = (bool) $part->is_imported;
        $this->stockQuantity = (int) $part->stock_quantity;
        $this->minimumStockLevel = (int) $part->minimum_stock_level;
        $this->tenantId = (int) $part->tenant_id;
        $this->plantId = (int) $part->plant_id;
        $this->plantName = $part->plant?->plant_name;
        $this->actorId = $actor ? (int) $actor->id : null;
        $this->actorName = $actor?->name;
    }

    public static function dispatchSafely(SparePart $part, ?User $actor = null): void
    {
        DB::afterCommit(function () use ($part, $actor): void {
            try {
                $event = new static($part, $actor);
                event($event);

                $recipients = User::withoutGlobalScopes()
                    ->where('plant_id', $event->plantId)
                    ->where('is_active', true)
                    ->whereHas('roles', fn ($r) => $r->where('name', 'Store Officer'))
                    ->pluck('id')
                    ->all();

                $outOfStock = $event->stockQuantity <= 0;
                $sourceLabel = $event->isImported ? 'Imported' : 'Local';
                NotificationDispatcher::dispatch(
                    userIds: $recipients,
                    category: 'inventory',
                    title: $outOfStock ? 'Out of Stock Alert' : 'Minimum Stock Reached',
                    message: "{$event->partName} ({$sourceLabel}) — Stock {$event->stockQuantity} / Buffer {$event->minimumStockLevel}",
                    eventId: $event->eventId,
                    tenantId: $event->tenantId,
                    plantId: $event->plantId,
                    action: 'low_stock',
                    reference: "PART-{$event->sparePartId}",
                    status: $outOfStock ? 'Out_Of_Stock' : 'Low_Stock',
                    href: '/inventory/purchase-requests?tab=alerts',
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
        ];
    }

    public function broadcastAs(): string
    {
        return 'inventory.low-stock.alerted';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event_id' => $this->eventId,
            'spare_part_id' => $this->sparePartId,
            'part_name' => $this->partName,
            'is_imported' => $this->isImported,
            'stock_quantity' => $this->stockQuantity,
            'minimum_stock_level' => $this->minimumStockLevel,
            'tenant_id' => $this->tenantId,
            'plant_id' => $this->plantId,
            'plant_name' => $this->plantName,
            'actor_id' => $this->actorId,
            'actor_name' => $this->actorName,
        ];
    }
}

