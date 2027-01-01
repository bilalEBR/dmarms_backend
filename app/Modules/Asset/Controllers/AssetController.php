<?php

namespace App\Modules\Asset\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Foundation\Uploads\ImageStorage;
use App\Http\Controllers\Controller;
use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Asset\Models\Subsystem;
use App\Modules\Maintenance\Models\DowntimeRecord;
use App\Modules\Maintenance\Models\FaultCategory;
use App\Modules\Maintenance\Models\PreventiveSchedule;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Services\SubscriptionQuotaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AssetController extends Controller
{
    public function __construct(
        private readonly ImageStorage $images,
        private readonly SubscriptionQuotaService $quotaService
    ) {
    }

    /**
     * Get list of all machines visible to the caller.
     */
    public function index(Request $request): JsonResponse
    {
        $query = AssetItem::with(['category', 'plant', 'department']);

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $like = '%' . $search . '%';
                $builder->where('name', 'like', $like)
                    ->orWhere('serial_number', 'like', $like)
                    ->orWhere('qr_code_uid', 'like', $like)
                    ->orWhere('manufacturer', 'like', $like)
                    ->orWhere('model_number', 'like', $like)
                    ->orWhereHas('category', fn ($q) => $q->where('name', 'like', $like))
                    ->orWhereHas('department', fn ($q) => $q->where('department_name', 'like', $like))
                    ->orWhereHas('plant', fn ($q) => $q->where('plant_name', 'like', $like));
            });
        }

        $categoryId = $request->query('category_id');
        if ($categoryId && $categoryId !== 'all') {
            $query->where('asset_category_id', $categoryId);
        }

        $plantId = $request->query('plant_id');
        if ($plantId && $plantId !== 'all') {
            $query->where('plant_id', $plantId);
        }

        $status = $request->query('status');
        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($request->has('page') || $request->has('per_page') || $request->boolean('paginate')) {
            $perPage = (int) $request->query('per_page', 10);
            $perPage = max(1, min($perPage, 100));

            $assets = $query->orderBy('name')->paginate($perPage);

            return response()->json([
                'status' => 'success',
                'data' => $assets->items(),
                'meta' => [
                    'current_page' => $assets->currentPage(),
                    'last_page' => $assets->lastPage(),
                    'per_page' => $assets->perPage(),
                    'total' => $assets->total(),
                    'from' => $assets->firstItem(),
                    'to' => $assets->lastItem(),
                    'stats' => $this->assetStats($plantId),
                ],
            ]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->orderBy('name')->get(),
        ]);
    }

    private function assetStats(?string $plantId = null): array
    {
        $base = AssetItem::query();
        if ($plantId && $plantId !== 'all') {
            $base->where('plant_id', $plantId);
        }

        return [
            'total' => (clone $base)->count(),
            'operating' => (clone $base)->where('status', 'Operating')->count(),
            'breakdown' => (clone $base)->where('status', 'Breakdown')->count(),
            'in_maintenance' => (clone $base)->where('status', 'In-Maintenance')->count(),
        ];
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
        return $this->resolveQrValue($qrCodeUid);
    }

    /**
     * Query-string resolver for scanners that hand us a full URL, a legacy
     * ?qr= URL, or a raw UID without trying to put slashes in a path segment.
     */
    public function resolveQrQuery(Request $request): JsonResponse
    {
        $value = $request->query('qr');

        if (! is_string($value) || trim($value) === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'A QR value is required.',
            ], 422);
        }

        return $this->resolveQrValue($value);
    }

    private function resolveQrValue(string $qrCodeUid): JsonResponse
    {
        $rawInput = trim($qrCodeUid);
        $normalized = $this->normaliseQrUid($qrCodeUid);

        $asset = AssetItem::with(['category', 'plant', 'department', 'subsystems'])
            ->where(function ($query) use ($normalized, $rawInput) {
                $query->where('qr_code_uid', $normalized)
                    ->orWhere('serial_number', $rawInput)
                    ->orWhere('serial_number', $normalized);
            })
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
     * Repair logs selected by the Technical Manager for this asset's permanent history.
     * Supports server-side pagination, search, fault_category_id, technician_id, date_from, and date_to filters.
     */
    public function maintenanceHistory(Request $request, int $id): JsonResponse
    {
        $asset = AssetItem::findOrFail($id);

        $baseQuery = WorkOrder::with([
            'faultCategory',
            'selectedRepairLog.technician',
            'selectedRepairLog.photos',
            'selectedRepairLog.steps.photos',
            'selectedRepairLog.usedSpareParts.sparePart',
        ])
            ->where('asset_item_id', $asset->id)
            ->whereNotNull('selected_repair_log_id')
            ->orderByDesc('closed_at')
            ->orderByDesc('id');

        $faultCategories = FaultCategory::orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($cat) => ['id' => $cat->id, 'name' => $cat->name])
            ->values()
            ->all();

        $technicians = DB::table('maint_work_orders as wo')
            ->join('maint_repair_logs as rl', 'rl.id', '=', 'wo.selected_repair_log_id')
            ->join('auth_users as u', 'u.id', '=', 'rl.technician_user_id')
            ->where('wo.asset_item_id', $asset->id)
            ->where('wo.tenant_id', $asset->tenant_id)
            ->whereNotNull('wo.selected_repair_log_id')
            ->select('u.id', 'u.name')
            ->distinct()
            ->orderBy('u.name')
            ->get()
            ->map(fn ($tech) => ['id' => (int) $tech->id, 'name' => $tech->name])
            ->values()
            ->all();

        $query = clone $baseQuery;

        if ($search = trim((string) $request->query('search', ''))) {
            $like = "%{$search}%";
            $query->where(function ($builder) use ($like) {
                $builder->where('work_order_number', 'like', $like)
                    ->orWhere('issue_description', 'like', $like)
                    ->orWhereHas('faultCategory', fn ($fc) => $fc->where('name', 'like', $like))
                    ->orWhereHas('selectedRepairLog', function ($log) use ($like) {
                        $log->where('repair_action_summary', 'like', $like)
                            ->orWhereHas('technician', fn ($t) => $t->where('name', 'like', $like))
                            ->orWhereHas('steps', fn ($s) => $s->where('description', 'like', $like));
                    });
            });
        }

        if ($request->filled('fault_category_id') && $request->query('fault_category_id') !== 'all') {
            $query->where('fault_category_id', $request->integer('fault_category_id'));
        }

        if ($request->filled('technician_id') && $request->query('technician_id') !== 'all') {
            $technicianId = $request->integer('technician_id');
            $query->whereHas('selectedRepairLog', function ($log) use ($technicianId) {
                $log->where('technician_user_id', $technicianId);
            });
        }

        if ($dateFrom = trim((string) $request->query('date_from', ''))) {
            $query->whereHas('selectedRepairLog', function ($log) use ($dateFrom) {
                $log->whereDate(DB::raw('COALESCE(submitted_at, created_at)'), '>=', $dateFrom);
            });
        }

        if ($dateTo = trim((string) $request->query('date_to', ''))) {
            $query->whereHas('selectedRepairLog', function ($log) use ($dateTo) {
                $log->whereDate(DB::raw('COALESCE(submitted_at, created_at)'), '<=', $dateTo);
            });
        }

        $mapEntry = function (WorkOrder $workOrder) {
            $log = $workOrder->selectedRepairLog;

            if (! $log) {
                return null;
            }

            return [
                'repair_log_id' => $log->id,
                'work_order_id' => $workOrder->id,
                'work_order_number' => $workOrder->work_order_number,
                'fault_category' => $workOrder->faultCategory?->name,
                'issue_description' => $workOrder->issue_description,
                'repair_action_summary' => $log->repair_action_summary,
                'repair_date' => $log->submitted_at ?? $log->created_at,
                'technician_name' => $log->technician?->name,
                'photos' => $log->photos
                    ->map(fn ($photo) => [
                        'id' => $photo->id,
                        'photo_url' => $photo->photo_url,
                        'caption' => $photo->caption,
                    ])
                    ->values()
                    ->all(),
                'steps' => $log->steps
                    ->map(fn ($step) => [
                        'step_number' => $step->step_number,
                        'description' => $step->description,
                        'photos' => $step->photos
                            ->map(fn ($photo) => [
                                'id' => $photo->id,
                                'photo_url' => $photo->photo_url,
                                'caption' => $photo->caption,
                            ])
                            ->values()
                            ->all(),
                    ])
                    ->values()
                    ->all(),
                'spare_parts' => $log->usedSpareParts
                    ->map(fn ($part) => [
                        'spare_part_id' => $part->spare_part_id,
                        'part_name' => $part->sparePart?->part_name,
                        'quantity_used' => $part->quantity_used,
                    ])
                    ->values()
                    ->all(),
            ];
        };

        $assetPayload = [
            'id' => $asset->id,
            'name' => $asset->name,
            'status' => $asset->status,
            'qr_code_uid' => $asset->qr_code_uid,
            'qr_url' => $asset->qr_url,
        ];

        if ($request->has('page') || $request->has('per_page') || $request->boolean('paginate')) {
            $perPage = max(1, min((int) $request->query('per_page', 10), 100));
            $paginated = $query->paginate($perPage);
            $history = collect($paginated->items())->map($mapEntry)->filter()->values();

            return response()->json([
                'status' => 'success',
                'data' => [
                    'asset' => $assetPayload,
                    'history' => $history,
                    'fault_categories' => $faultCategories,
                    'technicians' => $technicians,
                ],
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

        $history = $query->limit(5)->get()->map($mapEntry)->filter()->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'asset' => $assetPayload,
                'history' => $history,
                'fault_categories' => $faultCategories,
                'technicians' => $technicians,
            ],
        ]);
    }

    private function normaliseQrUid(string $value): string
    {
        $value = trim(rawurldecode($value));

        if (filter_var($value, FILTER_VALIDATE_URL)) {
            $query = [];
            parse_str((string) parse_url($value, PHP_URL_QUERY), $query);

            if (! empty($query['qr'])) {
                return (string) $query['qr'];
            }

            $path = trim((string) parse_url($value, PHP_URL_PATH), '/');
            $segments = $path === '' ? [] : explode('/', $path);

            return (string) end($segments);
        }

        if (str_contains($value, '?qr=')) {
            parse_str((string) parse_url($value, PHP_URL_QUERY), $query);

            if (! empty($query['qr'])) {
                return (string) $query['qr'];
            }
        }

        return $value;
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

        $this->quotaService->assertCanCreateAsset((int) $tenantId, $plant->id);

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
        $asset->delete();

        return response()->json([
            'status' => 'success',
            'message' => "{$asset->name} moved to Recycle Bin.",
            'data' => null,
        ]);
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
