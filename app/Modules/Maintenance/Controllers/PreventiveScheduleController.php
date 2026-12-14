<?php

namespace App\Modules\Maintenance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Maintenance\Events\PreventiveScheduleUpdatedBroadcast;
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

        return response()->json([
            'status' => 'success',
            'data' => $query->get(),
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
        if ($schedule->frequency_type === 'Calendar_Days') {
            $schedule->next_due_date = $now->copy()->addDays($schedule->frequency_interval)->toDateString();
        }
        $schedule->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Preventive maintenance work order generated successfully.',
            'data' => [
                'work_order' => $workOrder->fresh(['assignedTech', 'reportedBy', 'assetItem']),
                'schedule' => $schedule->fresh(['assetItem.department', 'assetItem.plant', 'assignedTech']),
            ],
        ], 201);
    }
}
