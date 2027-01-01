<?php

namespace App\Modules\Maintenance\Events;

use App\Foundation\Notifications\NotificationDispatcher;
use App\Modules\Auth\Models\User;
use App\Modules\Maintenance\Models\PreventiveSchedule;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class PreventiveScheduleUpdatedBroadcast implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $eventId;
    public int $scheduleId;
    public string $title;
    public string $nextDueDate;
    public bool $isActive;
    public string $action;
    public int $tenantId;
    public int $plantId;
    public ?int $assignedTechId;
    public ?int $actorId;
    public ?string $actorName;
    public ?string $assetName;

    public function __construct(PreventiveSchedule $schedule, string $action, ?User $actor = null)
    {
        $schedule->loadMissing('assetItem:id,name');

        $this->eventId = (string) Str::uuid();
        $this->scheduleId = (int) $schedule->id;
        $this->title = (string) $schedule->title;
        $this->nextDueDate = (string) $schedule->next_due_date;
        $this->isActive = (bool) $schedule->is_active;
        $this->action = $action;
        $this->tenantId = (int) $schedule->tenant_id;
        $this->plantId = (int) $schedule->plant_id;
        $this->assignedTechId = $schedule->assigned_tech_id ? (int) $schedule->assigned_tech_id : null;
        $this->actorId = $actor ? (int) $actor->id : null;
        $this->actorName = $actor?->name;
        $this->assetName = $schedule->assetItem?->name;
    }

    public static function dispatchSafely(PreventiveSchedule $schedule, string $action, ?User $actor = null): void
    {
        DB::afterCommit(function () use ($schedule, $action, $actor): void {
            try {
                $event = new static($schedule, $action, $actor);
                event($event);

                $recipients = User::withoutGlobalScopes()
                    ->where('plant_id', $event->plantId)
                    ->where('is_active', true)
                    ->where(function ($q) use ($event) {
                        $q->whereHas('roles', fn ($r) => $r->where('name', 'Technical Manager'));
                        if ($event->assignedTechId) {
                            $q->orWhere('id', $event->assignedTechId);
                        }
                    })
                    ->when($event->actorId, fn ($q) => $q->where('id', '!=', $event->actorId))
                    ->pluck('id')
                    ->all();

                $title = match ($event->action) {
                    'created' => 'New PM schedule created',
                    'toggled' => $event->isActive ? 'PM schedule activated' : 'PM schedule paused',
                    'deleted' => 'PM schedule removed',
                    default => 'PM schedule updated',
                };
                $assetPart = $event->assetName ? " ({$event->assetName})" : '';
                $actorPart = $event->actorName ? " by {$event->actorName}" : '';
                $message = "{$title}: {$event->title}{$assetPart} (Due {$event->nextDueDate}){$actorPart}";

                NotificationDispatcher::dispatch(
                    userIds: $recipients,
                    category: 'schedule',
                    title: $title,
                    message: $message,
                    eventId: $event->eventId,
                    tenantId: $event->tenantId,
                    plantId: $event->plantId,
                    action: $event->action,
                    reference: "PM-{$event->scheduleId}",
                    status: $event->isActive ? 'Active' : 'Paused',
                    href: '/preventive-schedules',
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
        return 'maintenance.pm-schedule.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event_id' => $this->eventId,
            'schedule_id' => $this->scheduleId,
            'title' => $this->title,
            'next_due_date' => $this->nextDueDate,
            'is_active' => $this->isActive,
            'action' => $this->action,
            'tenant_id' => $this->tenantId,
            'plant_id' => $this->plantId,
            'assigned_tech_id' => $this->assignedTechId,
            'actor_id' => $this->actorId,
            'actor_name' => $this->actorName,
            'asset_name' => $this->assetName,
        ];
    }
}

