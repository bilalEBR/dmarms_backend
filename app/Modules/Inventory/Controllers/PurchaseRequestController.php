<?php

namespace App\Modules\Inventory\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Inventory\Models\SparePart;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PurchaseRequestController extends Controller
{
    public function index(): JsonResponse
    {
        $requests = PurchaseRequest::with(['sparePart', 'requestedBy'])->latest()->get();

        return response()->json(['status' => 'success', 'data' => $requests]);
    }

    public function store(Request $request): JsonResponse
    {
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

        $pr->load(['sparePart', 'requestedBy']);

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase request submitted successfully.',
            'data' => $pr,
        ], 201);
    }
}
