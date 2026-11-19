<?php

namespace App\Modules\Inventory\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Inventory\Models\SparePart;
use App\Modules\Inventory\Models\SparePartCategory;
use App\Modules\Organization\Models\Plant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SparePartCategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SparePartCategory::with('plant')
            ->withCount('parts')
            ->orderBy('name');

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $like = "%{$search}%";
            $query->where(function ($builder) use ($like) {
                $builder->where('name', 'like', $like)
                    ->orWhere('description', 'like', $like)
                    ->orWhereHas('plant', function ($plant) use ($like) {
                        $plant->where('plant_name', 'like', $like);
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

        if ($request->filled('plant_id') && $request->query('plant_id') !== 'all') {
            $query->where('plant_id', $request->integer('plant_id'));
        }

        if ($request->has('page') || $request->has('per_page') || $request->boolean('paginate')) {
            $perPage = (int) $request->query('per_page', 10);
            $perPage = max(1, min($perPage, 100));

            $categories = $query->paginate($perPage);

            $statsBase = SparePartCategory::query();
            $statsTotal = (clone $statsBase)->count();
            $statsActive = (clone $statsBase)->where('is_active', true)->count();
            $statsInactive = (clone $statsBase)->where('is_active', false)->count();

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
                        'total' => $statsTotal,
                        'active' => $statsActive,
                        'inactive' => $statsInactive,
                    ],
                ],
            ]);
        }

        return response()->json(['status' => 'success', 'data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $scope = $this->scope();
        $plant = $this->resolvePlant($scope, $request);
        $tenantId = $this->resolveTenant($scope, $plant);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('inv_spare_part_categories', 'name')
                    ->where('tenant_id', $tenantId)
                    ->where('plant_id', $plant->id),
            ],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $category = SparePartCategory::create([
            'tenant_id' => $tenantId,
            'plant_id' => $plant->id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
        ]);

        $category->load('plant');

        return response()->json(['status' => 'success', 'data' => $category], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $category = SparePartCategory::findOrFail($id);

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('inv_spare_part_categories', 'name')
                    ->where('tenant_id', $category->tenant_id)
                    ->where('plant_id', $category->plant_id)
                    ->ignore($category->id),
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $category->update($validated);
        $category->load('plant');

        return response()->json(['status' => 'success', 'data' => $category]);
    }

    public function destroy(int $id): JsonResponse
    {
        $category = SparePartCategory::findOrFail($id);

        // Count without the data scope so a plant-scoped manager can never
        // delete a category that still has parts in another plant.
        $parts = SparePart::withoutGlobalScope('tenant_scope')
            ->where('spare_part_category_id', $category->id)
            ->count();

        if ($parts > 0) {
            $message = "{$category->name} is still used by {$parts} spare part(s). Reassign them before deleting.";

            return response()->json([
                'status' => 'error',
                'message' => $message,
                'errors' => ['category' => [$message]],
            ], 409);
        }

        $category->delete();

        return response()->json(['status' => 'success', 'data' => null]);
    }

    private function resolvePlant(DataScope $scope, Request $request): Plant
    {
        if ($scope->isPlant() && $scope->plantId) {
            return Plant::findOrFail($scope->plantId);
        }

        $validated = $request->validate([
            'plant_id' => ['required', 'integer', 'exists:org_plants,id'],
        ]);

        $plant = Plant::findOrFail($validated['plant_id']);

        if ($scope->isTenant() && $scope->tenantId && (int) $plant->tenant_id !== (int) $scope->tenantId) {
            abort(response()->json([
                'status' => 'error',
                'message' => 'The selected plant is outside your company.',
                'errors' => ['plant_id' => ['The selected plant is invalid.']],
            ], 422));
        }

        return $plant;
    }

    private function resolveTenant(DataScope $scope, Plant $plant): int
    {
        $tenantId = $scope->tenantId ?? $plant->tenant_id;

        if (! $tenantId) {
            abort(response()->json([
                'status' => 'error',
                'message' => 'A company is required for this category.',
                'errors' => ['tenant_id' => ['A company is required.']],
            ], 422));
        }

        return (int) $tenantId;
    }

    private function scope(): DataScope
    {
        return app()->bound(DataScope::class)
            ? app(DataScope::class)
            : new DataScope(DataScope::GLOBAL);
    }
}
