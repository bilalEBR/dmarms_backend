<?php

namespace App\Modules\Maintenance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Maintenance\Models\PreventiveSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class PreventiveScheduleController extends Controller
{
    public function index(): JsonResponse
    {
        $schedules = PreventiveSchedule::with('assetItem')->where('is_active', true)->get();
        return response()->json(['status' => 'success', 'data' => $schedules]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'required|exists:org_tenants,id',
            'plant_id' => 'required|exists:org_plants,id',
            'asset_item_id' => 'required|exists:asset_items,id',
            'title' => 'required|string|max:255',
            'frequency_type' => 'required|in:Calendar_Days,Runtime_Hours',
            'frequency_interval' => 'required|integer|min:1',
            'next_due_date' => 'required|date',
        ]);

        $schedule = PreventiveSchedule::create($validated);
        return response()->json(['status' => 'success', 'data' => $schedule], 201);
    }
}