<?php

namespace App\Modules\Asset\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Foundation\Uploads\ImageStorage;
use App\Http\Controllers\Controller;
use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Asset\Models\Subsystem;
use App\Modules\Maintenance\Models\DowntimeRecord;
use App\Modules\Maintenance\Models\PreventiveSchedule;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Plant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AssetController extends Controller
{
    public function __construct(private readonly ImageStorage $images)
    {
    }

    /**
     * Get list of all machines visible to the caller.
     */
    public function index(): JsonResponse
    {
        $assets = AssetItem::with(['category', 'plant', 'department'])
            ->orderBy('name')
            ->get();

        return response()->json(['status' => 'success', 'data' => $assets]);
    }

    /**
     * Get a single machine profile by ID.
     */
    public function show(int $id): JsonResponse
    {
        $asset = AssetItem::with(['category', 'plant', 'department', 'subsystems'])
            ->findOrFail($id);

        return response()->json(['status' => 'success', 'data' => $asset]);
    }

    /**
     * QR CODE RESOLUTION ENDPOINT
     * Translates a scanned QR Code UID into the machine profile.
     */
    public function resolveQr(string $qrCodeUid): JsonResponse
    {
        $asset = AssetItem::with(['category', 'plant', 'department', 'subsystems'])
            ->where('qr_code_uid', $qrCodeUid)
            ->first();

        if (! $asset) {
            return response()->json([
                'status' => 'error',
                'message' => 'Machine not found. Unrecognized or invalid QR Code.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $asset,
        ]);
    }

    /**
     * Register a new machine & generate a unique QR Code UID.
     */
    public function store(Request $request): JsonResponse
    {
        $scope = $this->scope();
        $plantScoped = $scope->isPlant() && $scope->plantId;

        $rules = [
            'asset_category_id' => ['required', 'integer', 'exists:asset_categories,id'],
            'department_id' => ['nullable', 'integer', 'exists:org_departments,id'],
            'name' => ['required', 'string', 'max:255'],
            'manufacturer' => ['nullable', 'string', 'max:255'],
            'model_number' => ['nullable', 'string', 'max:255'],
            'serial_number' => ['required', 'string', 'max:255', 'unique:asset_items,serial_number'],
            'criticality_level' => ['required', 'in:High,Medium,Low'],
            'installation_date' => ['nullable', 'date'],
            'purchase_cost' => ['nullable', 'numeric', 'min:0'],
        ];

        if (! $plantScoped) {
            $rules['plant_id'] = ['required', 'integer', 'exists:org_plants,id'];
        }

        if ($scope->isGlobal()) {
            $rules['tenant_id'] = ['required', 'integer', 'exists:org_tenants,id'];
        }

        $validated = $request->validate($rules);

        $plant = Plant::findOrFail($plantScoped ? $scope->plantId : $validated['plant_id']);
        $tenantId = $scope->tenantId ?? $plant->tenant_id;

        $category = AssetCategory::whereKey($validated['asset_category_id'])->first();

        if (! $category || (int) $category->tenant_id !== (int) $tenantId) {
            abort(response()->json([
                'status' => 'error',
                'message' => 'The selected asset category is outside your scope.',
                'errors' => ['asset_category_id' => ['The selected category is invalid.']],
            ], 422));
        }

        if (! empty($validated['department_id'])) {
            $department = Department::whereKey($validated['department_id'])->first();

            if (! $department || (int) $department->plant_id !== (int) $plant->id) {
                abort(response()->json([
                    'status' => 'error',
                    'message' => 'The selected department does not belong to this plant.',
                    'errors' => ['department_id' => ['The selected department is invalid.']],
                ], 422));
            }
        }

        $asset = AssetItem::create([
            'tenant_id' => $tenantId,
            'plant_id' => $plant->id,
            'department_id' => $validated['department_id'] ?? null,
            'asset_category_id' => $category->id,
            'name' => $validated['name'],
            'manufacturer' => $validated['manufacturer'] ?? null,
            'model_number' => $validated['model_number'] ?? null,
            'serial_number' => $validated['serial_number'],
            'qr_code_uid' => 'QR-' . strtoupper(Str::random(8)),
            'status' => 'Operating',
            'criticality_level' => $validated['criticality_level'],
            'installation_date' => $validated['installation_date'] ?? null,
            'purchase_cost' => $validated['purchase_cost'] ?? null,
        ]);

        $asset->load(['category', 'plant', 'department']);

        return response()->json([
            'status' => 'success',
            'message' => 'Machine registered successfully with QR UID: ' . $asset->qr_code_uid,
            'data' => $asset,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $asset = AssetItem::findOrFail($id);

        $validated = $request->validate([
            'asset_category_id' => ['sometimes', 'required', 'integer', 'exists:asset_categories,id'],
            'department_id' => ['sometimes', 'nullable', 'integer', 'exists:org_departments,id'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'manufacturer' => ['sometimes', 'nullable', 'string', 'max:255'],
            'model_number' => ['sometimes', 'nullable', 'string', 'max:255'],
            'serial_number' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('asset_items', 'serial_number')->ignore($asset->id),
            ],
            'criticality_level' => ['sometimes', 'required', 'in:High,Medium,Low'],
            'installation_date' => ['sometimes', 'nullable', 'date'],
            'purchase_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'status' => ['sometimes', 'required', 'in:Operating,Breakdown,In-Maintenance'],
        ]);

        if (array_key_exists('asset_category_id', $validated)) {
            $category = AssetCategory::whereKey($validated['asset_category_id'])->first();

            if (! $category || (int) $category->tenant_id !== (int) $asset->tenant_id) {
                abort(response()->json([
                    'status' => 'error',
                    'message' => 'The selected asset category is outside your scope.',
                    'errors' => ['asset_category_id' => ['The selected category is invalid.']],
                ], 422));
            }
        }

        if (! empty($validated['department_id'])) {
            $department = Department::whereKey($validated['department_id'])->first();

            if (! $department || (int) $department->plant_id !== (int) $asset->plant_id) {
                abort(response()->json([
                    'status' => 'error',
                    'message' => 'The selected department does not belong to this plant.',
                    'errors' => ['department_id' => ['The selected department is invalid.']],
                ], 422));
            }
        }

        $asset->update($validated);
        $asset->load(['category', 'plant', 'department']);

        return response()->json(['status' => 'success', 'data' => $asset]);
    }

    /**
     * Assets with maintenance history cannot be deleted: the FK cascade
     * would remove work orders, downtime, and PM schedules.
     */
    public function destroy(int $id): JsonResponse
    {
        $asset = AssetItem::findOrFail($id);

        $workOrders = WorkOrder::where('asset_item_id', $asset->id)->count();
        $downtime = DowntimeRecord::where('asset_item_id', $asset->id)->count();
        $schedules = PreventiveSchedule::where('asset_item_id', $asset->id)->count();
        $subsystems = Subsystem::where('asset_item_id', $asset->id)->count();

        if ($workOrders > 0 || $downtime > 0 || $schedules > 0 || $subsystems > 0) {
            $message = sprintf(
                '%s has maintenance history (%d work orders, %d downtime records, %d PM schedules, %d subsystems) and cannot be deleted.',
                $asset->name,
                $workOrders,
                $downtime,
                $schedules,
                $subsystems,
            );

            return response()->json([
                'status' => 'error',
                'message' => $message,
                'errors' => ['asset' => [$message]],
            ], 409);
        }

        $this->images->delete($asset->image_path);
        $asset->delete();

        return response()->json(['status' => 'success', 'data' => null]);
    }

    public function uploadImage(Request $request, int $id): JsonResponse
    {
        $asset = AssetItem::findOrFail($id);

        $request->validate(['image' => ImageStorage::rules()]);

        $directory = trim((string) config('uploads.paths.assets', 'assets'), '/')
            . "/{$asset->tenant_id}/{$asset->plant_id}";

        $asset->image_path = $this->images->replace(
            $asset->image_path,
            $request->file('image'),
            $directory,
        );
        $asset->save();

        $asset->load(['category', 'plant', 'department']);

        return response()->json(['status' => 'success', 'data' => $asset]);
    }

    public function removeImage(int $id): JsonResponse
    {
        $asset = AssetItem::findOrFail($id);

        $this->images->delete($asset->image_path);
        $asset->image_path = null;
        $asset->save();

        $asset->load(['category', 'plant', 'department']);

        return response()->json(['status' => 'success', 'data' => $asset]);
    }

    private function scope(): DataScope
    {
        return app()->bound(DataScope::class)
            ? app(DataScope::class)
            : new DataScope(DataScope::GLOBAL);
    }
}
