<?php

namespace App\Modules\Organization\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\User;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Plant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DepartmentController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => Department::with('plant:id,plant_name')
                ->orderBy('department_name')
                ->get(),
        ]);
    }

    public function byPlant(int $plantId): JsonResponse
    {
        $departments = Department::with('plant:id,plant_name')
            ->where('plant_id', $plantId)
            ->orderBy('department_name')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $departments,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $plant = $this->resolvePlant($request);
        $plantId = $plant->id;

        $validated = $request->validate([
            'department_name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('org_departments', 'department_name')
                    ->where(fn ($query) => $query->where('plant_id', $plantId)),
            ],
        ]);

        $department = Department::create([
            'tenant_id' => $plant->tenant_id,
            'plant_id' => $plantId,
            'department_name' => trim($validated['department_name']),
        ]);

        $department->load('plant:id,plant_name');

        return response()->json(['status' => 'success', 'data' => $department], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $department = Department::findOrFail($id);

        $validated = $request->validate([
            'department_name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('org_departments', 'department_name')
                    ->where(fn ($query) => $query->where('plant_id', $department->plant_id))
                    ->ignore($department->id),
            ],
        ]);

        $department->update(['department_name' => trim($validated['department_name'])]);
        $department->load('plant:id,plant_name');

        return response()->json(['status' => 'success', 'data' => $department]);
    }

    public function destroy(int $id): JsonResponse
    {
        $department = Department::findOrFail($id);

        $users = User::where('department_id', $department->id)->count();
        $assets = AssetItem::where('department_id', $department->id)->count();
        $workOrders = WorkOrder::where('department_id', $department->id)->count();

        // Assignments drive team structure and reporting, so deleting a
        // department that is still in use would silently erase that context.
        if ($users > 0 || $assets > 0 || $workOrders > 0) {
            $message = sprintf(
                '%s is still assigned to %s, %s, and %s. Reassign them before deleting.',
                $department->department_name,
                $users . ' ' . Str::plural('user', $users),
                $assets . ' ' . Str::plural('asset', $assets),
                $workOrders . ' ' . Str::plural('work order', $workOrders),
            );

            return response()->json([
                'status' => 'error',
                'message' => $message,
                'errors' => [
                    'department' => [$message],
                ],
            ], 409);
        }

        $department->delete();

        return response()->json(['status' => 'success', 'data' => null]);
    }

    /**
     * Plant the new department belongs to.
     *
     * Plant-scoped users (Plant Manager) can only create inside their own
     * plant; anyone else must name one explicitly.
     */
    private function resolvePlant(Request $request): Plant
    {
        $scope = $this->scope();

        if ($scope->isPlant() && $scope->plantId) {
            return Plant::findOrFail($scope->plantId);
        }

        $validated = $request->validate([
            'plant_id' => ['required', 'integer', 'exists:org_plants,id'],
        ]);

        $plant = Plant::findOrFail($validated['plant_id']);

        if ($scope->tenantId && $plant->tenant_id !== (int) $scope->tenantId) {
            abort(403, 'The selected plant belongs to another company.');
        }

        return $plant;
    }

    private function scope(): DataScope
    {
        return app()->bound(DataScope::class)
            ? app(DataScope::class)
            : new DataScope(DataScope::GLOBAL);
    }
}
