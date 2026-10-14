<?php

namespace App\Modules\Maintenance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Maintenance\Models\FaultCategory;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class FaultCategoryController extends Controller
{
    public function index(): JsonResponse
    {
        $categories = FaultCategory::where('is_active', true)->get();
        return response()->json(['status' => 'success', 'data' => $categories]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'required|exists:org_tenants,id',
            'plant_id' => 'required|exists:org_plants,id',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        $category = FaultCategory::create($validated);
        return response()->json(['status' => 'success', 'data' => $category], 201);
    }
}