<?php

namespace App\Modules\Inventory\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Inventory\Models\SparePart;
use App\Modules\Inventory\Models\SparePartCategory;
use App\Modules\Inventory\Models\StockTransaction;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Services\SubscriptionQuotaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SparePartController extends Controller
{
    public function __construct(
        private readonly SubscriptionQuotaService $quotaService
    ) {
    }
    public function index(Request $request): JsonResponse
    {
        $base = SparePart::query();

        // Summary cards always describe the full visible plant inventory, not
        // the currently filtered table rows.
        $meta = [
            'total' => (clone $base)->count(),
            'low_stock' => (clone $base)
                ->whereColumn('stock_quantity', '<=', 'minimum_stock_level')
                ->count(),
            'imported' => (clone $base)->where('is_imported', true)->count(),
            'local' => (clone $base)->where('is_imported', false)->count(),
            'out_of_stock' => (clone $base)->where('stock_quantity', '<=', 0)->count(),
        ];

        $query = (clone $base)
            ->with(['plant', 'category'])
            ->orderBy('part_name');

        if ($search = trim((string) $request->query('search', ''))) {
            $like = "%{$search}%";
            $query->where(function ($builder) use ($like) {
                $builder->where('part_name', 'like', $like)
                    ->orWhereHas('category', function ($cat) use ($like) {
                        $cat->where('name', 'like', $like);
                    })
                    ->orWhereHas('plant', function ($plant) use ($like) {
                        $plant->where('plant_name', 'like', $like);
                    });
            });
        }

        if ($request->filled('spare_part_category_id') && $request->query('spare_part_category_id') !== 'all') {
            $query->where('spare_part_category_id', $request->integer('spare_part_category_id'));
        }

        if ($request->filled('plant_id') && $request->query('plant_id') !== 'all') {
            $query->where('plant_id', $request->integer('plant_id'));
        }

        // Serverside stock filter
        $stockStatus = $request->query('stock_status');
        if ($stockStatus === 'out') {
            $query->where('stock_quantity', '<=', 0);
        } elseif ($stockStatus === 'low') {
            $query->where('stock_quantity', '>', 0)
                ->whereColumn('stock_quantity', '<=', 'minimum_stock_level');
        } elseif ($stockStatus === 'ok') {
            $query->whereColumn('stock_quantity', '>', 'minimum_stock_level');
        } elseif ($request->boolean('low_stock')) {
            $query->whereColumn('stock_quantity', '<=', 'minimum_stock_level');
        }

        // Serverside source filter (local vs imported)
        $source = $request->query('source');
        if ($source === 'imported') {
            $query->where('is_imported', true);
        } elseif ($source === 'local') {
            $query->where('is_imported', false);
        } elseif ($request->has('is_imported')) {
            $query->where('is_imported', filter_var($request->query('is_imported'), FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->has('page') || $request->has('per_page') || $request->boolean('paginate')) {
            $perPage = (int) $request->query('per_page', 10);
            $perPage = max(1, min($perPage, 100));

            $paginated = $query->paginate($perPage);

            return response()->json([
                'status' => 'success',
                'data' => $paginated->items(),
                'meta' => [
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'per_page' => $paginated->perPage(),
                    'total' => $paginated->total(),
                    'from' => $paginated->firstItem(),
                    'to' => $paginated->lastItem(),
                    'stats' => $meta,
                    'low_stock' => $meta['low_stock'],
                    'imported' => $meta['imported'],
                ],
            ]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->get(),
            'meta' => $meta,
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $part = SparePart::with(['plant', 'category'])->findOrFail($id);

        return response()->json(['status' => 'success', 'data' => $part]);
    }

    /**
     * ALL LOW-STOCK ALERTS (both local and imported parts at or below minimum_stock_level)
     * Supports server-side pagination, search, source filter, stock_status, and plant_id.
     */
    public function lowStockAlerts(Request $request): JsonResponse
    {
        $base = SparePart::query()
            ->whereColumn('stock_quantity', '<=', 'minimum_stock_level')
            ->whereDoesntHave('purchaseRequests', function ($q) {
                $q->whereIn('status', [
                    'Pending',
                    'Approved',
                    'Bank_Forex_Processing',
                    'Import_In_Transit',
                ]);
            });

        $stats = [
            'total' => (clone $base)->count(),
            'out_of_stock' => (clone $base)->where('stock_quantity', '<=', 0)->count(),
            'imported' => (clone $base)->where('is_imported', true)->count(),
            'local' => (clone $base)->where('is_imported', false)->count(),
        ];

        $query = (clone $base)
            ->with(['category', 'plant'])
            ->withCount([
                'purchaseRequests as pending_requests_count' => fn ($q) => $q->where('status', 'Pending'),
            ])
            ->orderByRaw('CASE WHEN stock_quantity <= 0 THEN 0 ELSE 1 END')
            ->orderBy('stock_quantity')
            ->orderBy('part_name');

        if ($search = trim((string) $request->query('search', ''))) {
            $like = "%{$search}%";
            $query->where(function ($builder) use ($like) {
                $builder->where('part_name', 'like', $like)
                    ->orWhereHas('category', fn ($cat) => $cat->where('name', 'like', $like))
                    ->orWhereHas('plant', fn ($plant) => $plant->where('plant_name', 'like', $like));
            });
        }

        if ($request->filled('plant_id') && $request->query('plant_id') !== 'all') {
            $query->where('plant_id', $request->integer('plant_id'));
        }

        $source = $request->query('source');
        if ($source === 'imported') {
            $query->where('is_imported', true);
        } elseif ($source === 'local') {
            $query->where('is_imported', false);
        }

        $stockStatus = $request->query('stock_status');
        if ($stockStatus === 'out') {
            $query->where('stock_quantity', '<=', 0);
        } elseif ($stockStatus === 'low') {
            $query->where('stock_quantity', '>', 0);
        }

        if ($request->has('page') || $request->has('per_page') || $request->boolean('paginate')) {
            $perPage = max(1, min((int) $request->query('per_page', 10), 100));
            $paginated = $query->paginate($perPage);

            return response()->json([
                'status' => 'success',
                'data' => $paginated->items(),
                'meta' => [
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'per_page' => $paginated->perPage(),
                    'total' => $paginated->total(),
                    'from' => $paginated->firstItem(),
                    'to' => $paginated->lastItem(),
                    'stats' => $stats,
                ],
            ]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->get(),
            'meta' => ['stats' => $stats],
        ]);
    }

    /**
     * FOREX-AWARE PROCUREMENT RISK ALERT ENDPOINT
     * Filters imported spare parts that hit reorder thresholds with 4-6 month lead times.
     */
    public function forexAlerts(): JsonResponse
    {
        $alerts = SparePart::with('category')
            ->where('is_imported', true)
            ->whereColumn('stock_quantity', '<=', 'minimum_stock_level')
            ->get()
            ->map(function ($part) {
                return [
                    'id' => $part->id,
                    'part_name' => $part->part_name,
                    'current_stock' => $part->stock_quantity,
                    'minimum_stock_level' => $part->minimum_stock_level,
                    'lead_time_months' => $part->lead_time_months,
                    'risk_status' => 'CRITICAL_FOREX_RISK',
                    'action_required' => "Initiate Bank Forex Permit process immediately. Estimated lead time: {$part->lead_time_months} months.",
                ];
            });

        return response()->json([
            'status' => 'success',
            'count' => $alerts->count(),
            'data' => $alerts,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $scope = $this->scope();
        $plantScoped = $scope->isPlant() && $scope->plantId;

        $rules = [
            'part_name' => ['required', 'string', 'max:255'],
            'spare_part_category_id' => ['required', 'integer'],
            'stock_quantity' => ['required', 'integer', 'min:0'],
            'minimum_stock_level' => ['required', 'integer', 'min:0'],
            'unit_cost' => ['required', 'numeric', 'min:0'],
            'is_imported' => ['sometimes', 'boolean'],
            'lead_time_months' => ['nullable', 'integer', 'min:0', 'max:120'],
        ];

        if (! $plantScoped) {
            $rules['plant_id'] = ['required', 'integer', 'exists:org_plants,id'];
        }

        $validated = $request->validate($rules);

        $plant = Plant::findOrFail($plantScoped ? $scope->plantId : $validated['plant_id']);
        $tenantId = (int) ($scope->tenantId ?? $plant->tenant_id);

        $this->quotaService->assertCanCreateSparePart($tenantId, $plant->id);

        $request->validate([
            'spare_part_category_id' => [
                'required',
                'integer',
                Rule::exists('inv_spare_part_categories', 'id')
                    ->where('tenant_id', $tenantId)
                    ->where('plant_id', $plant->id)
                    ->where('is_active', true),
            ],
        ]);

        $category = SparePartCategory::whereKey($validated['spare_part_category_id'])
            ->where('tenant_id', $tenantId)
            ->where('plant_id', $plant->id)
            ->firstOrFail();

        $part = SparePart::create([
            'tenant_id' => $tenantId,
            'plant_id' => $plant->id,
            'part_name' => $validated['part_name'],
            'spare_part_category_id' => $category->id,
            'stock_quantity' => $validated['stock_quantity'],
            'minimum_stock_level' => $validated['minimum_stock_level'],
            'unit_cost' => $validated['unit_cost'],
            'is_imported' => $validated['is_imported'] ?? false,
            'lead_time_months' => $validated['lead_time_months'] ?? 6,
        ]);

        $part->load(['plant', 'category']);

        return response()->json([
            'status' => 'success',
            'message' => 'Spare part created successfully.',
            'data' => $part,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $part = SparePart::findOrFail($id);

        $validated = $request->validate([
            'part_name' => ['sometimes', 'required', 'string', 'max:255'],
            'spare_part_category_id' => ['sometimes', 'required', 'integer'],
            'unit_cost' => ['sometimes', 'required', 'numeric', 'min:0'],
            'is_imported' => ['sometimes', 'boolean'],
            'lead_time_months' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:120'],
        ]);

        if (array_key_exists('spare_part_category_id', $validated)) {
            $category = SparePartCategory::whereKey($validated['spare_part_category_id'])
                ->where('tenant_id', $part->tenant_id)
                ->where('plant_id', $part->plant_id)
                ->first();

            if (! $category) {
                abort(response()->json([
                    'status' => 'error',
                    'message' => 'The selected category is outside this part\'s plant.',
                    'errors' => ['spare_part_category_id' => ['The selected category is invalid.']],
                ], 422));
            }

            if (! $category->is_active && (int) $category->id !== (int) $part->spare_part_category_id) {
                abort(response()->json([
                    'status' => 'error',
                    'message' => 'The selected category is inactive.',
                    'errors' => ['spare_part_category_id' => ['The selected category is inactive.']],
                ], 422));
            }

            $validated['spare_part_category_id'] = $category->id;
        }

        $part->update($validated);
        $part->load(['plant', 'category']);

        return response()->json([
            'status' => 'success',
            'message' => 'Spare part updated successfully.',
            'data' => $part,
        ]);
    }

    public function updateBuffer(Request $request, int $id): JsonResponse
    {
        $part = SparePart::findOrFail($id);

        $validated = $request->validate([
            'minimum_stock_level' => ['required', 'integer', 'min:0', 'max:1000000'],
        ]);

        $part->update($validated);
        $part->load(['plant', 'category']);

        return response()->json([
            'status' => 'success',
            'message' => 'Reorder buffer updated successfully.',
            'data' => $part,
        ]);
    }

    /**
     * Spare parts with stock movement or procurement history cannot be deleted:
     * the FK cascade would erase that audit trail.
     */
    public function destroy(int $id): JsonResponse
    {
        $part = SparePart::findOrFail($id);

        $transactions = StockTransaction::withoutGlobalScope('tenant_scope')
            ->where('spare_part_id', $part->id)
            ->count();
        $requests = PurchaseRequest::withoutGlobalScope('tenant_scope')
            ->where('spare_part_id', $part->id)
            ->count();

        if ($transactions > 0 || $requests > 0) {
            $message = sprintf(
                '%s has history (%d stock movements, %d purchase requests) and cannot be deleted.',
                $part->part_name,
                $transactions,
                $requests,
            );

            return response()->json([
                'status' => 'error',
                'message' => $message,
                'errors' => ['spare_part' => [$message]],
            ], 409);
        }

        $part->delete();

        return response()->json(['status' => 'success', 'data' => null]);
    }

    private function scope(): DataScope
    {
        return app()->bound(DataScope::class)
            ? app(DataScope::class)
            : new DataScope(DataScope::GLOBAL);
    }
}
