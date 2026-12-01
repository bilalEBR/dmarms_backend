<?php

namespace Tests\Unit;

use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\User;
use App\Modules\Maintenance\Events\WorkOrderUpdatedBroadcast;
use App\Modules\Maintenance\Models\WorkOrder;
use Illuminate\Broadcasting\PrivateChannel;
use Tests\TestCase;

class WorkOrderUpdatedBroadcastTest extends TestCase
{
    public function test_broadcast_channels_and_payload_are_scoped_to_plant_and_assigned_technician(): void
    {
        $asset = new AssetItem(['name' => 'Hydraulic Press A1']);
        $asset->id = 44;

        $workOrder = new WorkOrder([
            'work_order_number' => 'WO-202611-009',
            'status' => WorkOrder::STATUS_PENDING,
            'tenant_id' => 2,
            'plant_id' => 3,
            'assigned_tech_id' => 17,
        ]);
        $workOrder->id = 101;
        $workOrder->reported_by = 9;
        $workOrder->setRelation('assetItem', $asset);

        $actor = new User(['name' => 'Operator One']);
        $actor->id = 9;

        $event = new WorkOrderUpdatedBroadcast($workOrder, 'created', $actor);

        $channels = array_map(
            fn (PrivateChannel $channel) => $channel->name,
            $event->broadcastOn()
        );

        $this->assertSame([
            'private-plant.3.maintenance',
            'private-user.17',
        ], $channels);

        $this->assertSame('maintenance.work-order.updated', $event->broadcastAs());
        $this->assertSame([
            'work_order_id' => 101,
            'work_order_number' => 'WO-202611-009',
            'status' => WorkOrder::STATUS_PENDING,
            'action' => 'created',
            'tenant_id' => 2,
            'plant_id' => 3,
            'assigned_tech_id' => 17,
            'reported_by' => 9,
            'actor_id' => 9,
            'actor_name' => 'Operator One',
            'asset_name' => 'Hydraulic Press A1',
        ], $event->broadcastWith());
    }
}
