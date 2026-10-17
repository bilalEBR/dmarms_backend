<?php

namespace App\Modules\Auth\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\ShiftTemplate;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class ShiftTemplateController extends Controller
{
    public function index(): JsonResponse
    {
        $shifts = ShiftTemplate::with('assignments')->latest()->get();
        return response()->json(['status' => 'success', 'data' => $shifts]);
    }

    public function store(Request $request): JsonResponse
    {
        $scope = app()->bound(DataScope::class)
            ? app(DataScope::class)
            : new DataScope(DataScope::GLOBAL);

        $validated = $request->validate([
            'tenant_id' => 'required|exists:org_tenants,id',
            'plant_id' => 'required|exists:org_plants,id',
            'shift_name' => 'required|string|max:255',
            'start_time' => 'required|date_format:H:i:s',
            'end_time' => 'required|date_format:H:i:s',
        ]);

        if (!$scope->isGlobal()) {
            $validated['tenant_id'] = $scope->tenantId;
            if ($scope->plantId) {
                $validated['plant_id'] = $scope->plantId;
            }
        }

        $shift = ShiftTemplate::create($validated);
        return response()->json(['status' => 'success', 'data' => $shift], 201);
    }

    public function update(Request $request, ShiftTemplate $shift): JsonResponse
    {
        $scope = app()->bound(\App\Foundation\Tenancy\DataScope::class)
            ? app(\App\Foundation\Tenancy\DataScope::class)
            : new \App\Foundation\Tenancy\DataScope(\App\Foundation\Tenancy\DataScope::GLOBAL);

        if (!$scope->isGlobal()) {
            $shift->tenant_id = $scope->tenantId;
            if ($scope->plantId) {
                $shift->plant_id = $scope->plantId;
            }
        }

        $validated = $request->validate([
            'shift_name' => 'required|string|max:255',
            'start_time' => 'required|date_format:H:i:s',
            'end_time' => 'required|date_format:H:i:s',
            'is_active' => 'sometimes|boolean',
        ]);

        $shift->fill($validated)->save();

        return response()->json(['status' => 'success', 'data' => $shift->fresh()]);
    }

    public function destroy(ShiftTemplate $shift): JsonResponse
    {
        if ($shift->assignments()->exists()) {
            $shift->update(['is_active' => false]);
            return response()->json([
                'status' => 'success',
                'message' => 'Shift template deactivated (has active assignments).',
                'data' => $shift->fresh(),
            ]);
        }

        $shift->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Shift template deleted.',
        ]);
    }
}