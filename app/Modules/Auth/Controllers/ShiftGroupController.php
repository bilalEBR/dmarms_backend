<?php

namespace App\Modules\Auth\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\ShiftGroup;
use App\Modules\Auth\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class ShiftGroupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = ShiftGroup::withCount('members')
            ->with(['members' => function ($q) {
                $q->select('id', 'tenant_id', 'plant_id', 'shift_group_id', 'name', 'email', 'phone_number', 'is_active')
                  ->with('roles:id,name');
            }])
            ->latest();

        $plantId = $request->query('plant_id');
        if ($plantId) {
            $query->where('plant_id', $plantId);
        }

        $search = $request->query('search');
        if (is_string($search) && $search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $groups = $query->get();

        return response()->json([
            'status' => 'success',
            'data' => $groups,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $scope = app()->bound(DataScope::class)
            ? app(DataScope::class)
            : new DataScope(DataScope::GLOBAL);

        $validated = $request->validate([
            'tenant_id' => 'required|exists:org_tenants,id',
            'plant_id' => 'required|exists:org_plants,id',
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:50',
            'description' => 'nullable|string|max:1000',
            'color' => 'nullable|string|max:30',
            'is_active' => 'sometimes|boolean',
        ]);

        if (!$scope->isGlobal()) {
            $validated['tenant_id'] = $scope->tenantId;
            if ($scope->plantId) {
                $validated['plant_id'] = $scope->plantId;
            }
        }

        if (empty($validated['color'])) {
            $validated['color'] = '#3b82f6';
        }

        $group = ShiftGroup::create($validated);

        return response()->json([
            'status' => 'success',
            'data' => $group->loadCount('members'),
        ], 201);
    }

    public function show(ShiftGroup $group): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $group->load(['members.roles']),
        ]);
    }

    public function update(Request $request, ShiftGroup $group): JsonResponse
    {
        $scope = app()->bound(DataScope::class)
            ? app(DataScope::class)
            : new DataScope(DataScope::GLOBAL);

        if (!$scope->isGlobal()) {
            $group->tenant_id = $scope->tenantId;
            if ($scope->plantId) {
                $group->plant_id = $scope->plantId;
            }
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:50',
            'description' => 'nullable|string|max:1000',
            'color' => 'nullable|string|max:30',
            'is_active' => 'sometimes|boolean',
        ]);

        $group->fill($validated)->save();

        return response()->json([
            'status' => 'success',
            'data' => $group->fresh()->loadCount('members'),
        ]);
    }

    public function destroy(ShiftGroup $group): JsonResponse
    {
        // Unassign all members from this group so no foreign key constraint is violated
        User::where('shift_group_id', $group->id)->update(['shift_group_id' => null]);

        $group->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Shift group deleted and members unassigned.',
        ]);
    }

    /**
     * Bulk assign or unassign users to/from a shift group
     */
    public function bulkAssignMembers(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_ids' => 'required|array|min:1',
            'user_ids.*' => 'integer|exists:auth_users,id',
            'shift_group_id' => 'nullable|integer|exists:auth_shift_groups,id',
        ]);

        User::whereIn('id', $validated['user_ids'])
            ->update(['shift_group_id' => $validated['shift_group_id']]);

        return response()->json([
            'status' => 'success',
            'message' => 'Group membership updated successfully.',
            'assigned_count' => count($validated['user_ids']),
        ]);
    }
}
