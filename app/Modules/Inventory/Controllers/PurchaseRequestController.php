<?php

namespace App\Modules\Inventory\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Models\PurchaseRequest;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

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
            'tenant_id' => 'required|exists:org_tenants,id',
            'plant_id' => 'required|exists:org_plants,id',
            'spare_part_id' => 'required|exists:inv_spare_parts,id',
            'requested_quantity' => 'required|integer|min:1',
        ]);

        $validated['requested_by_user_id'] = $request->user()?->id ?? 1;
        $validated['status'] = 'Pending';

        $pr = PurchaseRequest::create($validated);
        return response()->json(['status' => 'success', 'data' => $pr], 201);
    }
}