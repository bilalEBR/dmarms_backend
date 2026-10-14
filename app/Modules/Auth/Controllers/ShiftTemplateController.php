<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\ShiftTemplate;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class ShiftTemplateController extends Controller
{
    public function index(): JsonResponse
    {
        $shifts = ShiftTemplate::where('is_active', true)->get();
        return response()->json(['status' => 'success', 'data' => $shifts]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'required|exists:org_tenants,id',
            'plant_id' => 'required|exists:org_plants,id',
            'shift_name' => 'required|string',
            'start_time' => 'required|date_format:H:i:s',
            'end_time' => 'required|date_format:H:i:s',
        ]);

        $shift = ShiftTemplate::create($validated);
        return response()->json(['status' => 'success', 'data' => $shift], 201);
    }
}