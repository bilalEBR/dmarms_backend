<?php

namespace App\Modules\Maintenance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Maintenance\Models\RepairLog;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Maintenance\Models\WorkOrderSparePart;
use App\Modules\Maintenance\Models\DowntimeRecord;
use App\Modules\Inventory\Models\SparePart;
use App\Modules\Asset\Models\AssetItem;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class RepairLogController extends Controller
{
    /**
     * Technician submits Digital Fix-Report & records consumed spare parts
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'required|exists:org_tenants,id',
            'plant_id' => 'required|exists:org_plants,id',
            'work_order_id' => 'required|exists:maint_work_orders,id',
            'repair_action_summary' => 'required|string|max:255',
            'repair_secret_notes' => 'required|string',
            'labor_hours' => 'required|numeric|min:0.1',
            'photo_path' => 'nullable|string',
            'spare_parts' => 'nullable|array', // Optional list of consumed parts [{ id: 1, quantity: 2 }]
        ]);

        $log = DB::transaction(function () use ($validated, $request) {
            $validated['technician_user_id'] = $request->user()?->id ?? 1;

            // 1. Save Repair Log
            $repairLog = RepairLog::create($validated);

            // 2. Consume Spare Parts & Deduct Inventory Stock
            if (!empty($validated['spare_parts'])) {
                foreach ($validated['spare_parts'] as $item) {
                    $part = SparePart::findOrFail($item['id']);
                    $qty = $item['quantity'];

                    WorkOrderSparePart::create([
                        'tenant_id' => $validated['tenant_id'],
                        'plant_id' => $validated['plant_id'],
                        'work_order_id' => $validated['work_order_id'],
                        'spare_part_id' => $part->id,
                        'quantity_used' => $qty,
                        'unit_cost' => $part->unit_cost,
                        'total_cost' => $part->unit_cost * $qty,
                    ]);

                    $part->decrement('stock_quantity', $qty);
                }
            }

            // Update Work Order Status to 'In-Progress' (Awaiting Dual-Gate Verification)
            WorkOrder::where('id', $validated['work_order_id'])->update(['status' => 'In-Progress']);

            return $repairLog;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Fix-Report submitted successfully. Awaiting Dual-Gate Verification.',
            'data' => $log
        ], 201);
    }

    /**
     * 🟢 DUAL-GATE 1: Production Operator Verifies Machine Status
     */
    public function verifyOperator(int $repairLogId): JsonResponse
    {
        $log = RepairLog::findOrFail($repairLogId);
        $log->update(['operator_verified' => true]);

        $this->checkAndCloseWorkOrder($log);

        return response()->json(['status' => 'success', 'message' => 'Production Gate Verified by Operator.']);
    }

    /**
     * 🟢 DUAL-GATE 2: Technical Manager Approves Repair Quality
     */
    public function approveTechnical(int $repairLogId): JsonResponse
    {
        $log = RepairLog::findOrFail($repairLogId);
        $log->update(['technical_manager_approved' => true]);

        $this->checkAndCloseWorkOrder($log);

        return response()->json(['status' => 'success', 'message' => 'Technical Gate Approved by Manager.']);
    }

    /**
     * Closes Work Order & Stops Downtime Record ONLY when BOTH gates pass!
     */
    private function checkAndCloseWorkOrder(RepairLog $log): void
    {
        if ($log->operator_verified && $log->technical_manager_approved) {
            $workOrder = WorkOrder::findOrFail($log->work_order_id);
            $now = Carbon::now();

            // 1. Mark Work Order as Completed
            $workOrder->update([
                'status' => 'Completed',
                'downtime_end_at' => $now,
            ]);

            // 2. Mark Machine Status back to 'Operating'
            AssetItem::where('id', $workOrder->asset_item_id)->update(['status' => 'Operating']);

            // 3. Finalize Downtime Record
            $downtime = DowntimeRecord::where('work_order_id', $workOrder->id)->first();
            if ($downtime) {
                $start = Carbon::parse($downtime->started_at);
                $minutes = $start->diffInMinutes($now);
                $downtime->update([
                    'ended_at' => $now,
                    'total_downtime_minutes' => $minutes,
                ]);
            }
        }
    }
}