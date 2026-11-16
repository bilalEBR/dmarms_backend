<?php

namespace App\Modules\Maintenance\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Maintenance\Models\FaultCategory;
use App\Modules\Organization\Models\Plant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FaultCategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = FaultCategory::with('plant:id,plant_name')
            ->withCount('workOrders')
            ->orderBy('name');

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $like = '%' . $search . '%';
                $builder->where('name', 'like', $like)
                    ->orWhere('description', 'like', $like)
                    ->orWhereHas('plant', function ($plantQuery) use ($like) {
                        $plantQuery->where('plant_name', 'like', $like);
                    });
            });
        }

        $status = $request->query('status');
        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        } elseif (! $request->boolean('include_inactive')) {
            $query->where('is_active', true);
        }

        $plantId = $request->query('plant_id');
        if ($plantId && $plantId !== 'all') {
            $query->where('plant_id', $plantId);
        }

        if ($request->has('page') || $request->has('per_page') || $request->boolean('paginate')) {
            $perPage = (int) $request->query('per_page', 10);
            $perPage = max(1, min($perPage, 100));

            $categories = $query->paginate($perPage);

            $statsTotal = FaultCategory::query();
            $statsActive = FaultCategory::where('is_active', true);
            $statsInactive = FaultCategory::where('is_active', false);
            if ($plantId && $plantId !== 'all') {
                $statsTotal->where('plant_id', $plantId);
                $statsActive->where('plant_id', $plantId);
                $statsInactive->where('plant_id', $plantId);
            }

            return response()->json([
                'status' => 'success',
                'data' => $categories->items(),
                'meta' => [
                    'current_page' => $categories->currentPage(),
                    'last_page' => $categories->lastPage(),
                    'per_page' => $categories->perPage(),
                    'total' => $categories->total(),
                    'from' => $categories->firstItem(),
                    'to' => $categories->lastItem(),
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
        $plant = $this->resolvePlant($request);
        $plantId = $plant->id;

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('maint_fault_categories', 'name')
                    ->where('plant_id', $plantId),
            ],
            'description' => ['nullable', 'string'],
            'is_active' => ['boolean'],
        ]);

        $category = FaultCategory::create([
            'tenant_id' => $plant->tenant_id,
            'plant_id' => $plantId,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
        ]);

        $category->load('plant:id,plant_name');

        return response()->json(['status' => 'success', 'data' => $category], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $category = FaultCategory::findOrFail($id);

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('maint_fault_categories', 'name')
                    ->where('plant_id', $category->plant_id)
                    ->ignore($category->id),
            ],
            'description' => ['sometimes', 'nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $category->update($validated);
        $category->load('plant:id,plant_name');

        return response()->json(['status' => 'success', 'data' => $category]);
    }

    public function destroy(int $id): JsonResponse
    {
        $category = FaultCategory::findOrFail($id);
        $workOrders = $category->workOrders()
            ->withoutGlobalScope('tenant_scope')
            ->count();

        if ($workOrders > 0) {
            $message = "{$category->name} is still used by {$workOrders} work order(s). Deactivate it instead.";

            return response()->json([
                'status' => 'error',
                'message' => $message,
                'errors' => ['fault_category' => [$message]],
            ], 409);
        }

        $category->delete();

        return response()->json(['status' => 'success', 'data' => null]);
    }

    /**
     * Plant-scoped users create inside their own plant; global/tenant users
     * must name a plant explicitly.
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

        if ($scope->tenantId && (int) $plant->tenant_id !== (int) $scope->tenantId) {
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
