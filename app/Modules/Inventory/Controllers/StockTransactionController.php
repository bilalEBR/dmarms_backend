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
     * Record Stock-In or Stock-Out & Update Spare Part Quantity atomically
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'required|exists:org_tenants,id',
            'plant_id' => 'required|exists:org_plants,id',
            'spare_part_id' => 'required|exists:inv_spare_parts,id',
            'transaction_type' => 'required|in:Stock-In,Stock-Out,Adjustment',
            'quantity' => 'required|integer|min:1',
            'reference_note' => 'nullable|string',
        ]);

        $transaction = DB::transaction(function () use ($validated, $request) {
            $part = SparePart::findOrFail($validated['spare_part_id']);

            if ($validated['transaction_type'] === 'Stock-Out') {
                if ($part->stock_quantity < $validated['quantity']) {
                    throw new \Exception('Insufficient warehouse stock available.');
                }
                $part->decrement('stock_quantity', $validated['quantity']);
            } elseif ($validated['transaction_type'] === 'Stock-In') {
                $part->increment('stock_quantity', $validated['quantity']);
            }

            $validated['user_id'] = $request->user()?->id;

            return StockTransaction::create($validated);
        });

        return response()->json(['status' => 'success', 'data' => $transaction], 201);
    }
}