<?php

namespace App\Modules\Asset\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\AssetItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AssetCategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = AssetCategory::withCount('assets')->orderBy('name');

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $like = '%' . $search . '%';
                $builder->where('name', 'like', $like)
                    ->orWhere('description', 'like', $like);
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
            $query->whereHas('assets', function ($builder) use ($plantId) {
                $builder->where('plant_id', $plantId);
            });
            $query->withCount(['assets' => function ($builder) use ($plantId) {
                $builder->where('plant_id', $plantId);
            }]);
        }

        if ($request->has('page') || $request->has('per_page') || $request->boolean('paginate')) {
            $perPage = (int) $request->query('per_page', 10);
            $perPage = max(1, min($perPage, 100));

            $categories = $query->paginate($perPage);

            $statsTotal = AssetCategory::query();
            $statsActive = AssetCategory::where('is_active', true);
            $statsInactive = AssetCategory::where('is_active', false);
            if ($plantId && $plantId !== 'all') {
                $statsTotal->whereHas('assets', fn ($q) => $q->where('plant_id', $plantId));
                $statsActive->whereHas('assets', fn ($q) => $q->where('plant_id', $plantId));
                $statsInactive->whereHas('assets', fn ($q) => $q->where('plant_id', $plantId));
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
        $scope = $this->scope();
        $tenantId = $scope->tenantId ?? $request->integer('tenant_id');

        if (! $tenantId) {
            abort(response()->json([
                'status' => 'error',
                'message' => 'A company is required for this category.',
                'errors' => ['tenant_id' => ['A company is required.']],
            ], 422));
        }

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('asset_categories', 'name')->where('tenant_id', $tenantId),
            ],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],
        ]);

        $category = AssetCategory::create([
            'tenant_id' => $tenantId,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
        ]);

        return response()->json(['status' => 'success', 'data' => $category], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $category = AssetCategory::findOrFail($id);

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('asset_categories', 'name')
                    ->where('tenant_id', $category->tenant_id)
                    ->ignore($category->id),
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $category->update($validated);

        return response()->json(['status' => 'success', 'data' => $category]);
    }

    public function destroy(int $id): JsonResponse
    {
        $category = AssetCategory::findOrFail($id);

        // Categories are tenant-wide, but a plant-scoped manager only sees
        // their own assets. Count without the data scope so deleting a
        // category can never cascade assets in another plant.
        $assets = AssetItem::withoutGlobalScope('tenant_scope')
            ->where('asset_category_id', $category->id)
            ->count();

        if ($assets > 0) {
            $message = "{$category->name} is still used by {$assets} asset(s). Reassign them before deleting.";

            return response()->json([
                'status' => 'error',
                'message' => $message,
                'errors' => ['category' => [$message]],
            ], 409);
        }

        $category->delete();

        return response()->json(['status' => 'success', 'data' => null]);
    }

    private function scope(): DataScope
    {
        return app()->bound(DataScope::class)
            ? app(DataScope::class)
            : new DataScope(DataScope::GLOBAL);
    }
}
