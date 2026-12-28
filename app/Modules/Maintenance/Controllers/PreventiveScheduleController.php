<?php

namespace App\Modules\Maintenance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Maintenance\Events\PreventiveScheduleUpdatedBroadcast;
use App\Modules\Maintenance\Events\WorkOrderUpdatedBroadcast;
use App\Modules\Maintenance\Models\PreventiveSchedule;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Maintenance\Services\WorkOrderWorkflowService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PreventiveScheduleController extends Controller
{
    public function __construct(
        private readonly ?WorkOrderWorkflowService $workflow = null
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $query = PreventiveSchedule::with(['assetItem.department', 'assetItem.plant', 'assignedTech'])
            ->orderBy('next_due_date', 'asc');

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($builder) use ($like) {
                $builder->where('title', 'like', $like)
                    ->orWhereHas('assetItem', function ($asset) use ($like) {
                        $asset->where('name', 'like', $like)
                            ->orWhere('serial_number', 'like', $like)
                            ->orWhereHas('department', function ($dept) use ($like) {
                                $dept->where('name', 'like', $like);
                            });
                    })
                    ->orWhereHas('assignedTech', function ($tech) use ($like) {
                        $tech->where('name', 'like', $like);
                    });
            });
        }

        $status = $request->query('status');
        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'paused') {
            $query->where('is_active', false);
        } elseif ($status === 'overdue') {
            $query->where('is_active', true)->where('next_due_date', '<', Carbon::today());
        } elseif ($status === 'due_soon') {
            $query->where('is_active', true)->whereBetween('next_due_date', [Carbon::today(), Carbon::today()->addDays(2)]);
        } elseif ($request->has('is_active')) {
            $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->filled('frequency_type') && $request->query('frequency_type') !== 'all') {
            $query->where('frequency_type', $request->query('frequency_type'));
        }

        if ($request->filled('asset_item_id')) {
            $query->where('asset_item_id', $request->query('asset_item_id'));
        }

        if ($request->filled('assigned_tech_id')) {
            $query->where('assigned_tech_id', $request->query('assigned_tech_id'));
        }

        if ($request->filled('plant_id') && $request->query('plant_id') !== 'all') {
            $query->where('plant_id', $request->query('plant_id'));
        }

        if ($request->has('page') || $request->has('per_page') || $request->boolean('paginate')) {
            $perPage = (int) $request->query('per_page', 10);
            $perPage = max(1, min($perPage, 100));

            $paginated = $query->paginate($perPage);
            $this->attachActiveWorkOrders($paginated->items());

            $statsBase = PreventiveSchedule::query();
            $statsTotal = (clone $statsBase)->count();
            $statsActive = (clone $statsBase)->where('is_active', true)->count();
            $statsPaused = (clone $statsBase)->where('is_active', false)->count();
            $statsOverdue = (clone $statsBase)->where('is_active', true)->where('next_due_date', '<', Carbon::today())->count();
            $statsDueSoon = (clone $statsBase)->where('is_active', true)->whereBetween('next_due_date', [Carbon::today(), Carbon::today()->addDays(2)])->count();

            return response()->json([
                'status' => 'success',
                'data' => $paginated->items(),
                'meta' => [
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'per_page' => $paginated->perPage(),
                    'total' => $paginated->total(),
                    'from' => $paginated->firstItem(),
                    'to' => $paginated->lastItem(),
                    'stats' => [
                        'total' => $statsTotal,
                        'active' => $statsActive,
                        'paused' => $statsPaused,
                        'overdue' => $statsOverdue,
                        'dueSoon' => $statsDueSoon,
                    ],
                ],
            ]);
        }

        $items = $query->get();
        $this->attachActiveWorkOrders($items);

        return response()->json([
            'status' => 'success',
            'data' => $items,
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $schedule = PreventiveSchedule::with(['assetItem.department', 'assetItem.plant', 'assignedTech'])->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'data' => $schedule,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'asset_item_id' => ['required', 'integer', 'exists:asset_items,id'],
            'assigned_tech_id' => ['nullable', 'integer', 'exists:auth_users,id'],
            'title' => ['required', 'string', 'max:255'],
            'frequency_type' => ['required', Rule::in(['Calendar_Days', 'Runtime_Hours'])],
            'frequency_interval' => ['required', 'integer', 'min:1'],
            'next_due_date' => ['required', 'date'],
        ]);

        $asset = AssetItem::findOrFail($validated['asset_item_id']);

        $schedule = PreventiveSchedule::create([
            'tenant_id' => $asset->tenant_id,
            'plant_id' => $asset->plant_id,
            'asset_item_id' => $asset->id,
            'assigned_tech_id' => $validated['assigned_tech_id'] ?? null,
            'title' => $validated['title'],
            'frequency_type' => $validated['frequency_type'],
            'frequency_interval' => $validated['frequency_interval'],
            'next_due_date' => $validated['next_due_date'],
            'is_active' => true,
        ]);

        $schedule->load(['assetItem.department', 'assetItem.plant', 'assignedTech']);

        PreventiveScheduleUpdatedBroadcast::dispatchSafely($schedule, 'created', $request->user());

        return response()->json([
            'status' => 'success',
            'message' => 'Preventive maintenance schedule created.',
            'data' => $schedule,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $schedule = PreventiveSchedule::findOrFail($id);

        $validated = $request->validate([
            'assigned_tech_id' => ['nullable', 'integer', 'exists:auth_users,id'],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'frequency_type' => ['sometimes', 'required', Rule::in(['Calendar_Days', 'Runtime_Hours'])],
            'frequency_interval' => ['sometimes', 'required', 'integer', 'min:1'],
            'next_due_date' => ['sometimes', 'required', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $schedule->update($validated);
        $schedule->load(['assetItem.department', 'assetItem.plant', 'assignedTech']);

        PreventiveScheduleUpdatedBroadcast::dispatchSafely($schedule, 'updated', $request->user());

        return response()->json([
            'status' => 'success',
            'message' => 'Preventive maintenance schedule updated.',
            'data' => $schedule,
        ]);
    }

    public function toggleActive(Request $request, int $id): JsonResponse
    {
        $schedule = PreventiveSchedule::findOrFail($id);
        $schedule->is_active = !$schedule->is_active;
        $schedule->save();
        $schedule->load(['assetItem.department', 'assetItem.plant', 'assignedTech']);

        PreventiveScheduleUpdatedBroadcast::dispatchSafely($schedule, 'toggled', $request->user());

        return response()->json([
            'status' => 'success',
            'message' => $schedule->is_active ? 'Schedule resumed.' : 'Schedule temporarily disabled.',
            'data' => $schedule,
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $schedule = PreventiveSchedule::findOrFail($id);
        $snapshot = clone $schedule;
        $schedule->delete();

        PreventiveScheduleUpdatedBroadcast::dispatchSafely($snapshot, 'deleted', $request->user());

        return response()->json([
            'status' => 'success',
            'message' => 'Preventive maintenance schedule deleted.',
        ]);
    }

    public function generateWorkOrder(Request $request, int $id): JsonResponse
    {
        $schedule = PreventiveSchedule::with('assetItem')->findOrFail($id);

        if (! $schedule->is_active) {
            return response()->json([
                'status' => 'error',
                'message' => 'This schedule is paused. Resume it before sending a Work Order.',
            ], 422);
        }

        $openWorkOrder = $this->findOpenWorkOrderForSchedule($schedule);

        if ($openWorkOrder) {
            return response()->json([
                'status' => 'error',
                'message' => "A preventive Work Order ({$openWorkOrder->work_order_number}) is already open for this schedule. Complete or close it before sending another.",
            ], 422);
        }

        $workflowService = $this->workflow ?? app(WorkOrderWorkflowService::class);

        $workOrder = $workflowService->create([
            'department_id' => $schedule->assetItem->department_id,
            'reported_by_user_id' => $request->user()->id,
            'type' => 'Preventive_Scheduled',
            'priority' => 'Medium',
            'source' => WorkOrder::SOURCE_PM,
            'issue_description' => "Scheduled PM: {$schedule->title} (Interval: Every {$schedule->frequency_interval} " . ($schedule->frequency_type === 'Calendar_Days' ? 'Days' : 'Hours') . ")",
        ], $schedule->assetItem, false);

        // If a technician was designated on the schedule, assign immediately
        if ($schedule->assigned_tech_id) {
            $workflowService->assign($workOrder, $schedule->assigned_tech_id, $request->user());
        }

        // Advance schedule cycle
        $now = Carbon::now();
        $schedule->last_performed_at = $now->toDateString();
        $schedule->next_due_date = $this->calculateNextDueDate($schedule, $now);
        $schedule->save();

        $freshSchedule = $schedule->fresh(['assetItem.department', 'assetItem.plant', 'assignedTech']);
        $this->attachActiveWorkOrders([$freshSchedule]);

        return response()->json([
            'status' => 'success',
            'message' => 'Preventive maintenance work order generated successfully.',
            'data' => [
                'work_order' => $workOrder->fresh(['assignedTech', 'reportedBy', 'assetItem']),
                'schedule' => $freshSchedule,
            ],
        ], 201);
    }

    public function rollbackWorkOrder(Request $request, int $id): JsonResponse
    {
        $schedule = PreventiveSchedule::findOrFail($id);
        $openWorkOrder = $this->findOpenWorkOrderForSchedule($schedule);

        if (! $openWorkOrder) {
            return response()->json([
                'status' => 'error',
                'message' => 'No active Work Order found for this schedule.',
            ], 422);
        }

        if (
            $openWorkOrder->accepted_at !== null
            || ! in_array($openWorkOrder->status, [
                WorkOrder::STATUS_PENDING,
                WorkOrder::STATUS_ASSIGNED,
                WorkOrder::STATUS_REOPENED,
            ], true)
        ) {
            return response()->json([
                'status' => 'error',
                'message' => 'Technician already accepted this Work Order — rollback is no longer allowed.',
            ], 422);
        }

        $previousTechId = $openWorkOrder->assigned_tech_id;

        $openWorkOrder->update([
            'status' => WorkOrder::STATUS_REJECTED,
            'cancellation_reason' => 'Rolled back from PM schedule by Technical Manager.',
        ]);

        $freshWo = $openWorkOrder->fresh(['assetItem:id,name']);
        // Ensure the broadcast also reaches the previously assigned technician's private channel.
        if ($previousTechId && ! $freshWo->assigned_tech_id) {
            $notifyWo = clone $freshWo;
            $notifyWo->assigned_tech_id = $previousTechId;
            WorkOrderUpdatedBroadcast::dispatchSafely($notifyWo, 'cancelled', $request->user());
        } else {
            WorkOrderUpdatedBroadcast::dispatchSafely($freshWo, 'cancelled', $request->user());
        }

        PreventiveScheduleUpdatedBroadcast::dispatchSafely($schedule->fresh(), 'updated', $request->user());

        $freshSchedule = $schedule->fresh(['assetItem.department', 'assetItem.plant', 'assignedTech']);
        $this->attachActiveWorkOrders([$freshSchedule]);

        return response()->json([
            'status' => 'success',
            'message' => "Work Order {$openWorkOrder->work_order_number} cancelled and rolled back.",
            'data' => [
                'schedule' => $freshSchedule,
            ],
        ]);
    }

    public function reassignWorkOrder(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'assigned_tech_id' => ['required', 'integer', 'exists:auth_users,id'],
        ]);

        $schedule = PreventiveSchedule::findOrFail($id);
        $openWorkOrder = $this->findOpenWorkOrderForSchedule($schedule);

        if (! $openWorkOrder) {
            return response()->json([
                'status' => 'error',
                'message' => 'No active Work Order found for this schedule.',
            ], 422);
        }

        if (
            $openWorkOrder->accepted_at !== null
            || ! in_array($openWorkOrder->status, [
                WorkOrder::STATUS_PENDING,
                WorkOrder::STATUS_ASSIGNED,
                WorkOrder::STATUS_REOPENED,
            ], true)
        ) {
            return response()->json([
                'status' => 'error',
                'message' => 'Technician already accepted this Work Order — reassigning from schedule is no longer allowed.',
            ], 422);
        }

        $previousTechId = $openWorkOrder->assigned_tech_id;
        $newTechId = (int) $validated['assigned_tech_id'];

        $workflowService = $this->workflow ?? app(WorkOrderWorkflowService::class);
        $updatedWo = $workflowService->assign($openWorkOrder, $newTechId, $request->user());

        // Also update the schedule's default technician so it stays in sync.
        $schedule->update(['assigned_tech_id' => $newTechId]);

        // Notify the previous technician so the reassigned WO disappears from their dashboard immediately.
        if ($previousTechId && $previousTechId !== $newTechId) {
            $notifyOldTech = clone $updatedWo;
            $notifyOldTech->assigned_tech_id = $previousTechId;
            WorkOrderUpdatedBroadcast::dispatchSafely($notifyOldTech, 'reassigned_away', $request->user());
        }

        PreventiveScheduleUpdatedBroadcast::dispatchSafely($schedule->fresh(), 'updated', $request->user());

        $freshSchedule = $schedule->fresh(['assetItem.department', 'assetItem.plant', 'assignedTech']);
        $this->attachActiveWorkOrders([$freshSchedule]);

        return response()->json([
            'status' => 'success',
            'message' => "Work Order {$updatedWo->work_order_number} reassigned.",
            'data' => [
                'work_order' => $updatedWo->fresh(['assignedTech', 'reportedBy', 'assetItem']),
                'schedule' => $freshSchedule,
            ],
        ]);
    }

    public function startDueWorkOrder(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $schedule = PreventiveSchedule::with('assetItem')->findOrFail($id);

        if (! $schedule->is_active) {
            return response()->json([
                'status' => 'error',
                'message' => 'This preventive schedule is paused.',
            ], 422);
        }

        if ((int) $schedule->assigned_tech_id !== (int) $user->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'You are not the assigned technician for this preventive schedule.',
            ], 403);
        }

        if ($schedule->next_due_date && Carbon::parse($schedule->next_due_date)->gt(Carbon::today())) {
            return response()->json([
                'status' => 'error',
                'message' => 'This preventive schedule is not due yet.',
            ], 422);
        }

        $existing = $this->findOpenWorkOrderForSchedule($schedule);
        if ($existing) {
            return response()->json([
                'status' => 'success',
                'message' => "Work Order {$existing->work_order_number} is already ready.",
                'data' => [
                    'work_order' => $existing->fresh(['assignedTech', 'reportedBy', 'assetItem']),
                ],
            ]);
        }

        $workflowService = $this->workflow ?? app(WorkOrderWorkflowService::class);

        $workOrder = $workflowService->create([
            'department_id' => $schedule->assetItem->department_id,
            'reported_by_user_id' => $user->id,
            'type' => 'Preventive_Scheduled',
            'priority' => 'Medium',
            'source' => WorkOrder::SOURCE_PM,
            'issue_description' => "Scheduled PM: {$schedule->title} (Interval: Every {$schedule->frequency_interval} " . ($schedule->frequency_type === 'Calendar_Days' ? 'Days' : 'Hours') . ")",
        ], $schedule->assetItem, false);

        $workflowService->assign($workOrder, (int) $user->id, $user);

        // Technician explicitly clicked Accept on the due/overdue PM schedule row —
        // mark it accepted immediately so the next action is Start -> Workspace.
        $workOrder = $workflowService->accept($workOrder->fresh(), $user);

        // Advance schedule cycle
        $now = Carbon::now();
        $schedule->last_performed_at = $now->toDateString();
        $schedule->next_due_date = $this->calculateNextDueDate($schedule, $now);
        $schedule->save();

        PreventiveScheduleUpdatedBroadcast::dispatchSafely($schedule->fresh(), 'updated', $user);

        return response()->json([
            'status' => 'success',
            'message' => "Preventive Work Order {$workOrder->work_order_number} created and ready.",
            'data' => [
                'work_order' => $workOrder->fresh(['assignedTech', 'reportedBy', 'assetItem']),
            ],
        ], 201);
    }

    private function calculateNextDueDate(PreventiveSchedule $schedule, Carbon $from): string
    {
        if ($schedule->frequency_type === 'Calendar_Days') {
            return $from->copy()->addDays(max(1, (int) $schedule->frequency_interval))->toDateString();
        }

        // For Runtime_Hours schedules without live hour-meter telemetry, advance by the
        // equivalent calendar days (minimum 1 day) so a completed PM does not stay stuck overdue.
        $days = max(1, (int) ceil(((int) $schedule->frequency_interval) / 24));

        return $from->copy()->addDays($days)->toDateString();
    }

    private function findOpenWorkOrderForSchedule(PreventiveSchedule $schedule): ?WorkOrder
    {
        return WorkOrder::with('assignedTech:id,name')
            ->where('asset_item_id', $schedule->asset_item_id)
            ->where('type', 'Preventive_Scheduled')
            ->where('source', WorkOrder::SOURCE_PM)
            ->where('issue_description', 'like', "Scheduled PM: {$schedule->title} (%")
            ->whereNotIn('status', [WorkOrder::STATUS_COMPLETED, WorkOrder::STATUS_REJECTED])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Batch-load active PM Work Order summaries onto schedules (zero N+1).
     *
     * @param  iterable<int, PreventiveSchedule>  $schedules
     */
    private function attachActiveWorkOrders(iterable $schedules): void
    {
        $collection = collect($schedules);
        if ($collection->isEmpty()) {
            return;
        }

        $assetIds = $collection->pluck('asset_item_id')->filter()->unique()->values()->all();
        if (empty($assetIds)) {
            $collection->each(fn (PreventiveSchedule $s) => $s->setAttribute('active_work_order', null));
            return;
        }

        $openWos = WorkOrder::with('assignedTech:id,name')
            ->whereIn('asset_item_id', $assetIds)
            ->where('type', 'Preventive_Scheduled')
            ->where('source', WorkOrder::SOURCE_PM)
            ->whereNotIn('status', [WorkOrder::STATUS_COMPLETED, WorkOrder::STATUS_REJECTED])
            ->orderByDesc('id')
            ->get(['id', 'asset_item_id', 'work_order_number', 'status', 'assigned_tech_id', 'accepted_at', 'issue_description']);

        foreach ($collection as $schedule) {
            $prefix = "Scheduled PM: {$schedule->title} (";
            $match = $openWos->first(function (WorkOrder $wo) use ($schedule, $prefix) {
                return (int) $wo->asset_item_id === (int) $schedule->asset_item_id
                    && str_starts_with((string) $wo->issue_description, $prefix);
            });

            $schedule->setAttribute('active_work_order', $match ? [
                'id' => $match->id,
                'work_order_number' => $match->work_order_number,
                'status' => $match->status,
                'assigned_tech_id' => $match->assigned_tech_id,
                'assigned_tech_name' => $match->assignedTech?->name,
                'accepted_at' => $match->accepted_at?->toIso8601String(),
            ] : null);
        }
    }
}
