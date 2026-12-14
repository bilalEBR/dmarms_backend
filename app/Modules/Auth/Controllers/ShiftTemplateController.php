<?php

namespace App\Modules\Auth\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\ShiftTemplate;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class ShiftTemplateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = ShiftTemplate::with(['plant:id,plant_name', 'assignments'])
            ->withCount('assignments')
            ->latest();

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where('shift_name', 'like', $like);
        }

        $status = $request->query('status');
        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        }

        $plantId = $request->query('plant_id');
        if ($plantId && $plantId !== 'all') {
            $query->where('plant_id', $plantId);
        }

        if ($request->has('page') || $request->has('per_page') || $request->boolean('paginate')) {
            $perPage = (int) $request->query('per_page', 10);
            $perPage = max(1, min($perPage, 100));

            $shifts = $query->paginate($perPage);

            $statsTotal = ShiftTemplate::query();
            $statsActive = ShiftTemplate::where('is_active', true);
            $statsInactive = ShiftTemplate::where('is_active', false);
            if ($plantId && $plantId !== 'all') {
                $statsTotal->where('plant_id', $plantId);
                $statsActive->where('plant_id', $plantId);
                $statsInactive->where('plant_id', $plantId);
            }

            return response()->json([
                'status' => 'success',
                'data' => $shifts->items(),
                'meta' => [
                    'current_page' => $shifts->currentPage(),
                    'last_page' => $shifts->lastPage(),
                    'per_page' => $shifts->perPage(),
                    'total' => $shifts->total(),
                    'from' => $shifts->firstItem(),
                    'to' => $shifts->lastItem(),
                    'stats' => [
                        'total' => $statsTotal->count(),
                        'active' => $statsActive->count(),
                        'inactive' => $statsInactive->count(),
                    ],
                ],
            ]);
        }

        return response()->json(['status' => 'success', 'data' => $query->get()]);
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