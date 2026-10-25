<?php

namespace App\Modules\Maintenance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Maintenance\Models\DowntimeRecord;
use App\Modules\Asset\Models\AssetItem;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Carbon\Carbon;

class WorkOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'assigned_tech_id' => ['nullable', 'integer', 'exists:auth_users,id'],
            'reported_by_user_id' => ['nullable', 'integer', 'exists:auth_users,id'],
            'status' => ['nullable', Rule::in(['Pending', 'In-Progress', 'Completed', 'Rejected'])],
            'priority' => ['nullable', Rule::in(['Critical', 'High', 'Medium', 'Low'])],
            'type' => ['nullable', Rule::in(['Corrective_Breakdown', 'Preventive_Scheduled'])],
            'asset_item_id' => ['nullable', 'integer', 'exists:asset_items,id'],
            'fault_category_id' => ['nullable', 'integer', 'exists:maint_fault_categories,id'],
        ]);

        $query = WorkOrder::with(['assetItem', 'faultCategory', 'reportedBy', 'assignedTech', 'repairLog'])
            ->latest();

        foreach ([
            'assigned_tech_id',
            'reported_by_user_id',
            'status',
            'priority',
            'type',
            'asset_item_id',
            'fault_category_id',
        ] as $field) {
            if (array_key_exists($field, $filters) && $filters[$field] !== null) {
                $query->where($field, $filters[$field]);
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->get(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $workOrder = WorkOrder::with(['assetItem', 'faultCategory', 'reportedBy', 'assignedTech', 'repairLog.technician', 'usedSpareParts.sparePart'])
            ->findOrFail($id);

        return response()->json(['status' => 'success', 'data' => $workOrder]);
    }

    /**
     * Operator Point-of-Failure Breakdown Fault Reporting
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'required|exists:org_tenants,id',
            'plant_id' => 'required|exists:org_plants,id',
            'department_id' => 'nullable|exists:org_departments,id',
            'asset_item_id' => 'required|exists:asset_items,id',
            'fault_category_id' => 'nullable|exists:maint_fault_categories,id',
            'priority' => 'required|in:Critical,High,Medium,Low',
            'issue_description' => 'required|string',
        ]);

        $validated['reported_by_user_id'] = $request->user()?->id ?? 1;
        $validated['work_order_number'] = 'WO-' . Carbon::now()->format('Ym') . '-' . rand(100, 999);
        $validated['status'] = 'Pending';
        $validated['downtime_start_at'] = Carbon::now();

        // Update Machine Status Badge to 'Breakdown'
        $asset = AssetItem::findOrFail($validated['asset_item_id']);
        $asset->update(['status' => 'Breakdown']);

        // Create Work Order
        $workOrder = WorkOrder::create($validated);

        // Start Downtime Record
        DowntimeRecord::create([
            'tenant_id' => $validated['tenant_id'],
            'plant_id' => $validated['plant_id'],
            'asset_item_id' => $asset->id,
            'work_order_id' => $workOrder->id,
            'downtime_category' => 'Breakdown_Unplanned',
            'is_unplanned_failure' => true,
            'started_at' => Carbon::now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Fault report submitted and Work Order generated successfully.',
            'data' => $workOrder
        ], 201);
    }
}