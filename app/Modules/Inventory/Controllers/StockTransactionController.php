<?php

namespace App\Modules\Inventory\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Models\StockTransaction;
use App\Modules\Inventory\Models\SparePart;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class StockTransactionController extends Controller
{
    public function index(): JsonResponse
    {
        $transactions = StockTransaction::with(['sparePart', 'user'])->latest()->get();

        return response()->json(['status' => 'success', 'data' => $transactions]);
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

        return response()->json([
            'status' => 'success',
            'message' => 'Stock movement recorded successfully.',
            'data' => $transaction,
        ], 201);
    }
}
