<?php

namespace App\Modules\Maintenance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Asset\Models\AssetItem;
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
        $query = PreventiveSchedule::with(['assetItem.department', 'assetItem.plant'])
            ->orderBy('next_due_date', 'asc');

        if ($request->has('is_active')) {
            $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->filled('asset_item_id')) {
            $query->where('asset_item_id', $request->query('asset_item_id'));
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->get(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $schedule = PreventiveSchedule::with(['assetItem.department', 'assetItem.plant'])->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'data' => $schedule,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'asset_item_id' => ['required', 'integer', 'exists:asset_items,id'],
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
            'title' => $validated['title'],
            'frequency_type' => $validated['frequency_type'],
            'frequency_interval' => $validated['frequency_interval'],
            'next_due_date' => $validated['next_due_date'],
            'is_active' => true,
        ]);

        $schedule->load(['assetItem.department', 'assetItem.plant']);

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
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'frequency_type' => ['sometimes', 'required', Rule::in(['Calendar_Days', 'Runtime_Hours'])],
            'frequency_interval' => ['sometimes', 'required', 'integer', 'min:1'],
            'next_due_date' => ['sometimes', 'required', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $schedule->update($validated);
        $schedule->load(['assetItem.department', 'assetItem.plant']);

        return response()->json([
            'status' => 'success',
            'message' => 'Preventive maintenance schedule updated.',
            'data' => $schedule,
        ]);
    }

    public function toggleActive(int $id): JsonResponse
    {
        $schedule = PreventiveSchedule::findOrFail($id);
        $schedule->is_active = !$schedule->is_active;
        $schedule->save();
        $schedule->load(['assetItem.department', 'assetItem.plant']);

        return response()->json([
            'status' => 'success',
            'message' => $schedule->is_active ? 'Schedule resumed.' : 'Schedule temporarily disabled.',
            'data' => $schedule,
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $schedule = PreventiveSchedule::findOrFail($id);
        $schedule->delete();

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
                'work_order' => $workOrder,
                'schedule' => $schedule->fresh(['assetItem.department', 'assetItem.plant']),
            ],
        ], 201);
    }
}
