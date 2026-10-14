<?php

namespace App\Modules\Asset\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Asset\Models\Subsystem;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class SubsystemController extends Controller
{
    public function index(): JsonResponse
    {
        $subsystems = Subsystem::with('assetItem')->where('is_active', true)->get();
        return response()->json(['status' => 'success', 'data' => $subsystems]);
    }

    public function byAsset(int $assetItemId): JsonResponse
    {
        $subsystems = Subsystem::where('asset_item_id', $assetItemId)
            ->where('is_active', true)
            ->get();

        return response()->json(['status' => 'success', 'data' => $subsystems]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'required|exists:org_tenants,id',
            'plant_id' => 'required|exists:org_plants,id',
            'asset_item_id' => 'required|exists:asset_items,id',
            'name' => 'required|string|max:255',
            'code' => 'nullable|string',
            'description' => 'nullable|string',
        ]);

        $subsystem = Subsystem::create($validated);

        return response()->json(['status' => 'success', 'data' => $subsystem], 201);
    }
}