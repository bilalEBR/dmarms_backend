<?php

namespace App\Modules\Inventory\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Models\SparePart;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class SparePartController extends Controller
{
    public function index(): JsonResponse
    {
        $parts = SparePart::all();
        return response()->json(['status' => 'success', 'data' => $parts]);
    }

    /**
     * 🔴 FOREX-AWARE PROCUREMENT RISK ALERT ENDPOINT
     * Filters imported spare parts that hit reorder thresholds with 4-6 month lead times
     */
    public function forexAlerts(): JsonResponse
    {
        $alerts = SparePart::where('is_imported', true)
            ->whereColumn('stock_quantity', '<=', 'minimum_stock_level')
            ->get()
            ->map(function ($part) {
                return [
                    'id' => $part->id,
                    'part_name' => $part->part_name,
                    'part_number' => $part->part_number,
                    'current_stock' => $part->stock_quantity,
                    'minimum_stock_level' => $part->minimum_stock_level,
                    'lead_time_months' => $part->lead_time_months,
                    'risk_status' => 'CRITICAL_FOREX_RISK',
                    'action_required' => "Initiate Bank Forex Permit process immediately. Estimated lead time: {$part->lead_time_months} months."
                ];
            });

        return response()->json([
            'status' => 'success',
            'count' => $alerts->count(),
            'data' => $alerts
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'required|exists:org_tenants,id',
            'plant_id' => 'required|exists:org_plants,id',
            'part_name' => 'required|string|max:255',
            'part_number' => 'required|string|unique:inv_spare_parts,part_number',
            'category' => 'required|string',
            'stock_quantity' => 'required|integer|min:0',
            'minimum_stock_level' => 'required|integer|min:1',
            'unit_cost' => 'required|numeric',
            'is_imported' => 'boolean',
            'lead_time_months' => 'integer|min:1',
        ]);

        $part = SparePart::create($validated);
        return response()->json(['status' => 'success', 'data' => $part], 201);
    }
}