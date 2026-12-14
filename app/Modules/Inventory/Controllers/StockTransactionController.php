<?php

namespace App\Modules\Inventory\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Events\LowStockAlertBroadcast;
use App\Modules\Inventory\Models\StockTransaction;
use App\Modules\Inventory\Models\SparePart;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class StockTransactionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $base = StockTransaction::query();

        $stats = [
            'total' => (clone $base)->count(),
            'stock_in' => (int) (clone $base)->where('transaction_type', 'Stock-In')->sum('quantity'),
            'stock_out' => (int) (clone $base)->where('transaction_type', 'Stock-Out')->sum('quantity'),
            'adjustments' => (clone $base)->where('transaction_type', 'Adjustment')->count(),
        ];

        $query = (clone $base)
            ->with(['sparePart.category', 'user', 'plant'])
            ->latest();

        if ($search = trim((string) $request->query('search', ''))) {
            $like = "%{$search}%";
            $query->where(function ($builder) use ($like) {
                $builder->where('reference_note', 'like', $like)
                    ->orWhereHas('sparePart', fn ($p) => $p->where('part_name', 'like', $like))
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like))
                    ->orWhereHas('plant', fn ($pl) => $pl->where('plant_name', 'like', $like));
            });
        }

        $type = $request->query('transaction_type');
        if ($type && $type !== 'all') {
            $query->where('transaction_type', $type);
        }

        if ($dateFrom = trim((string) $request->query('date_from', ''))) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo = trim((string) $request->query('date_to', ''))) {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        if ($request->filled('plant_id') && $request->query('plant_id') !== 'all') {
            $query->where('plant_id', $request->integer('plant_id'));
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
     * Record Stock-In or Stock-Out and update the spare part quantity atomically.
     * Tenant and plant always come from the part so a caller cannot write
     * movement history into another plant's ledger.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'spare_part_id' => ['required', 'integer'],
            'transaction_type' => ['required', 'in:Stock-In,Stock-Out,Adjustment'],
            'quantity' => ['required', 'integer', 'min:1'],
            'reference_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $transaction = DB::transaction(function () use ($validated, $request) {
            $part = SparePart::lockForUpdate()->findOrFail($validated['spare_part_id']);

            if (
                $validated['transaction_type'] === 'Stock-Out'
                && $part->stock_quantity < $validated['quantity']
            ) {
                abort(response()->json([
                    'status' => 'error',
                    'message' => 'Insufficient warehouse stock available.',
                    'errors' => ['quantity' => ['Insufficient warehouse stock available.']],
                ], 422));
            }

            if ($validated['transaction_type'] === 'Stock-Out') {
                $part->decrement('stock_quantity', $validated['quantity']);
            } elseif ($validated['transaction_type'] === 'Stock-In') {
                $part->increment('stock_quantity', $validated['quantity']);
            }

            return StockTransaction::create([
                'tenant_id' => $part->tenant_id,
                'plant_id' => $part->plant_id,
                'spare_part_id' => $part->id,
                'user_id' => $request->user()->id,
                'transaction_type' => $validated['transaction_type'],
                'quantity' => $validated['quantity'],
                'reference_note' => $validated['reference_note'] ?? null,
            ]);
        });

        $transaction->load(['sparePart', 'user']);
        $lowStockTriggered = $transaction->sparePart
            ? $transaction->sparePart->stock_quantity <= $transaction->sparePart->minimum_stock_level
            : false;

        if ($lowStockTriggered && $transaction->sparePart) {
            $hasOpenPr = $transaction->sparePart->purchaseRequests()
                ->whereIn('status', ['Pending', 'Approved', 'Bank_Forex_Processing', 'Import_In_Transit'])
                ->exists();
            if (! $hasOpenPr) {
                LowStockAlertBroadcast::dispatchSafely($transaction->sparePart, $request->user());
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Stock movement recorded successfully.',
            'low_stock_triggered' => $lowStockTriggered,
            'data' => $transaction,
        ], 201);
    }
}
