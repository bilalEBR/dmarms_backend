<?php

namespace App\Modules\Asset\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Asset\Models\AssetItem;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class AssetController extends Controller
{
    /**
     * Get list of all machines
     */
    public function index(): JsonResponse
    {
        $assets = AssetItem::with(['category', 'plant', 'department'])->get();
        return response()->json(['status' => 'success', 'data' => $assets]);
    }

    /**
     * Get a single machine profile by ID
     */
    public function show(int $id): JsonResponse
    {
        $asset = AssetItem::with(['category', 'plant', 'department', 'subsystems'])->findOrFail($id);
        return response()->json(['status' => 'success', 'data' => $asset]);
    }

    /**
     * 🟢 QR CODE RESOLUTION ENDPOINT
     * Translates a scanned QR Code UID into full Machine Medical Record
     */
    public function resolveQr(string $qrCodeUid): JsonResponse
    {
        $asset = AssetItem::with(['category', 'plant', 'department', 'subsystems'])
            ->where('qr_code_uid', $qrCodeUid)
            ->first();

        if (!$asset) {
            return response()->json([
                'status' => 'error',
                'message' => 'Machine not found. Unrecognized or invalid QR Code.'
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $asset
        ]);
    }

    /**
     * Register a new machine & generate unique QR Code UID
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'required|exists:org_tenants,id',
            'plant_id' => 'required|exists:org_plants,id',
            'department_id' => 'nullable|exists:org_departments,id',
            'asset_category_id' => 'required|exists:asset_categories,id',
            'name' => 'required|string|max:255',
            'manufacturer' => 'nullable|string',
            'model_number' => 'nullable|string',
            'serial_number' => 'required|string|unique:asset_items,serial_number',
            'criticality_level' => 'required|in:High,Medium,Low',
            'installation_date' => 'nullable|date',
            'purchase_cost' => 'nullable|numeric',
        ]);

        // Auto-generate unique QR Code UID string (e.g. QR-HWS-8F32A)
        $validated['qr_code_uid'] = 'QR-' . strtoupper(Str::random(8));
        $validated['status'] = 'Operating';

        $asset = AssetItem::create($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Machine registered successfully with QR UID: ' . $asset->qr_code_uid,
            'data' => $asset
        ], 201);
    }
}