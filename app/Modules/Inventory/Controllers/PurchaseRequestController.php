<?php

namespace App\Modules\Inventory\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Events\PurchaseRequestUpdatedBroadcast;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Inventory\Models\SparePart;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PurchaseRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $base = PurchaseRequest::query();

        $stats = [
            'total' => (clone $base)->count(),
            'pending' => (clone $base)->where('status', 'Pending')->count(),
            'approved' => (clone $base)->where('status', 'Approved')->count(),
            'in_transit' => (clone $base)
                ->whereIn('status', ['Bank_Forex_Processing', 'Import_In_Transit'])
                ->count(),
            'completed' => (clone $base)->where('status', 'Completed')->count(),
            'rejected' => (clone $base)->where('status', 'Rejected')->count(),
        ];

        $query = (clone $base)
            ->with(['sparePart.category', 'requestedBy', 'plant'])
            ->latest();

        $this->applyFilters($query, $request);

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
     * Cross-plant aggregated summary grouped by part_name + source + plant for Company / Plant Managers.
     */
    public function aggregated(Request $request): JsonResponse
    {
        $query = PurchaseRequest::query()
            ->join('inv_spare_parts', 'inv_purchase_requests.spare_part_id', '=', 'inv_spare_parts.id')
            ->join('org_plants', 'inv_purchase_requests.plant_id', '=', 'org_plants.id')
            ->selectRaw('
                inv_spare_parts.part_name as part_name,
                inv_spare_parts.is_imported as is_imported,
                COUNT(DISTINCT inv_purchase_requests.plant_id) as plants_count,
                COUNT(inv_purchase_requests.id) as requests_count,
                SUM(inv_purchase_requests.requested_quantity) as total_requested_quantity,
                SUM(CASE WHEN inv_purchase_requests.status = "Pending" THEN inv_purchase_requests.requested_quantity ELSE 0 END) as pending_quantity,
                SUM(CASE WHEN inv_purchase_requests.status = "Approved" THEN inv_purchase_requests.requested_quantity ELSE 0 END) as approved_quantity,
                SUM(CASE WHEN inv_purchase_requests.status IN ("Bank_Forex_Processing", "Import_In_Transit") THEN inv_purchase_requests.requested_quantity ELSE 0 END) as in_transit_quantity,
                SUM(inv_purchase_requests.requested_quantity * inv_spare_parts.unit_cost) as estimated_total_cost,
                GROUP_CONCAT(DISTINCT org_plants.plant_name ORDER BY org_plants.plant_name SEPARATOR ", ") as plant_names,
                MAX(inv_purchase_requests.created_at) as latest_requested_at
            ')
            ->groupBy('inv_spare_parts.part_name', 'inv_spare_parts.is_imported')
            ->orderByDesc('latest_requested_at');

        if ($search = trim((string) $request->query('search', ''))) {
            $like = "%{$search}%";
            $query->where(function ($builder) use ($like) {
                $builder->where('inv_spare_parts.part_name', 'like', $like)
                    ->orWhere('org_plants.plant_name', 'like', $like);
            });
        }

        $status = $request->query('status');
        if ($status && $status !== 'all') {
            $query->where('inv_purchase_requests.status', $status);
        }

        $source = $request->query('source');
        if ($source === 'imported') {
            $query->where('inv_spare_parts.is_imported', true);
        } elseif ($source === 'local') {
            $query->where('inv_spare_parts.is_imported', false);
        }

        if ($request->filled('plant_id') && $request->query('plant_id') !== 'all') {
            $query->where('inv_purchase_requests.plant_id', $request->integer('plant_id'));
        }

        $perPage = max(1, min((int) $request->query('per_page', 10), 100));
        $paginated = $query->paginate($perPage);

        $rows = collect($paginated->items())->map(function ($row) {
            return [
                'part_name' => $row->part_name,
                'is_imported' => (bool) $row->is_imported,
                'plants_count' => (int) $row->plants_count,
                'requests_count' => (int) $row->requests_count,
                'total_requested_quantity' => (int) $row->total_requested_quantity,
                'pending_quantity' => (int) $row->pending_quantity,
                'approved_quantity' => (int) $row->approved_quantity,
                'in_transit_quantity' => (int) $row->in_transit_quantity,
                'estimated_total_cost' => (float) $row->estimated_total_cost,
                'plant_names' => $row->plant_names,
                'latest_requested_at' => $row->latest_requested_at,
            ];
        })->values();

        return response()->json([
            'status' => 'success',
            'data' => $rows,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'from' => $paginated->firstItem(),
                'to' => $paginated->lastItem(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->has('items')) {
            $validated = $request->validate([
                'items' => ['required', 'array', 'min:1'],
                'items.*.spare_part_id' => ['required', 'integer'],
                'items.*.requested_quantity' => ['required', 'integer', 'min:1'],
            ]);

            $created = DB::transaction(function () use ($validated, $request) {
                $results = [];
                foreach ($validated['items'] as $item) {
                    $part = SparePart::findOrFail($item['spare_part_id']);
                    $pr = PurchaseRequest::create([
                        'tenant_id' => $part->tenant_id,
                        'plant_id' => $part->plant_id,
                        'spare_part_id' => $part->id,
                        'requested_by_user_id' => $request->user()->id,
                        'requested_quantity' => $item['requested_quantity'],
                        'status' => 'Pending',
                    ]);
                    $pr->load(['sparePart.category', 'requestedBy', 'plant']);
                    $results[] = $pr;
                }

                return $results;
            });

            foreach ($created as $pr) {
                PurchaseRequestUpdatedBroadcast::dispatchSafely($pr, 'created', $request->user());
            }

            return response()->json([
                'status' => 'success',
                'message' => count($created) . ' purchase request(s) submitted to Plant Manager.',
                'data' => $created,
            ], 201);
        }

        $validated = $request->validate([
            'spare_part_id' => ['required', 'integer'],
            'requested_quantity' => ['required', 'integer', 'min:1'],
        ]);

        $part = SparePart::findOrFail($validated['spare_part_id']);

        $pr = PurchaseRequest::create([
            'tenant_id' => $part->tenant_id,
            'plant_id' => $part->plant_id,
            'spare_part_id' => $part->id,
            'requested_by_user_id' => $request->user()->id,
            'requested_quantity' => $validated['requested_quantity'],
            'status' => 'Pending',
        ]);

        $pr->load(['sparePart.category', 'requestedBy', 'plant']);
        PurchaseRequestUpdatedBroadcast::dispatchSafely($pr, 'created', $request->user());

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase request submitted successfully.',
            'data' => $pr,
        ], 201);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $pr = PurchaseRequest::findOrFail($id);

        if ($pr->status !== 'Pending') {
            return response()->json([
                'status' => 'error',
                'message' => 'Only pending purchase requests can be approved.',
            ], 422);
        }

        $validated = $request->validate([
            'bank_permit_date' => ['nullable', 'date'],
            'expected_arrival_date' => ['nullable', 'date'],
        ]);

        $pr->update([
            'status' => 'Approved',
            'bank_permit_date' => $validated['bank_permit_date'] ?? $pr->bank_permit_date,
            'expected_arrival_date' => $validated['expected_arrival_date'] ?? $pr->expected_arrival_date,
        ]);

        $pr->load(['sparePart.category', 'requestedBy', 'plant']);
        PurchaseRequestUpdatedBroadcast::dispatchSafely($pr, 'approved', $request->user());

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase request approved.',
            'data' => $pr,
        ]);
    }

    public function reject(int $id): JsonResponse
    {
        $pr = PurchaseRequest::findOrFail($id);

        if ($pr->status !== 'Pending') {
            return response()->json([
                'status' => 'error',
                'message' => 'Only pending purchase requests can be rejected.',
            ], 422);
        }

        $pr->update(['status' => 'Rejected']);
        $pr->load(['sparePart.category', 'requestedBy', 'plant']);
        PurchaseRequestUpdatedBroadcast::dispatchSafely($pr, 'rejected', request()->user());

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase request rejected.',
            'data' => $pr,
        ]);
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $pr = PurchaseRequest::findOrFail($id);

        $validated = $request->validate([
            'status' => ['required', 'in:Approved,Bank_Forex_Processing,Import_In_Transit,Completed,Rejected'],
            'bank_permit_date' => ['nullable', 'date'],
            'expected_arrival_date' => ['nullable', 'date'],
        ]);

        $pr->update([
            'status' => $validated['status'],
            'bank_permit_date' => $validated['bank_permit_date'] ?? $pr->bank_permit_date,
            'expected_arrival_date' => $validated['expected_arrival_date'] ?? $pr->expected_arrival_date,
        ]);

        $pr->load(['sparePart.category', 'requestedBy', 'plant']);
        PurchaseRequestUpdatedBroadcast::dispatchSafely($pr, 'status_updated', $request->user());

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase request status updated.',
            'data' => $pr,
        ]);
    }

    private function applyFilters($query, Request $request): void
    {
        if ($search = trim((string) $request->query('search', ''))) {
            $like = "%{$search}%";
            $numericId = ltrim($search, '#');
            $query->where(function ($builder) use ($like, $numericId) {
                $builder->whereHas('sparePart', fn ($p) => $p->where('part_name', 'like', $like))
                    ->orWhereHas('requestedBy', fn ($u) => $u->where('name', 'like', $like))
                    ->orWhereHas('plant', fn ($pl) => $pl->where('plant_name', 'like', $like));
                if (ctype_digit($numericId)) {
                    $builder->orWhere('id', (int) $numericId);
                }
            });
        }

        $status = $request->query('status');
        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        $source = $request->query('source');
        if ($source === 'imported') {
            $query->whereHas('sparePart', fn ($p) => $p->where('is_imported', true));
        } elseif ($source === 'local') {
            $query->whereHas('sparePart', fn ($p) => $p->where('is_imported', false));
        }

        if ($request->filled('plant_id') && $request->query('plant_id') !== 'all') {
            $query->where('plant_id', $request->integer('plant_id'));
        }
    }
}
