<?php

namespace App\Modules\Organization\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\ShiftGroup;
use App\Modules\Auth\Models\ShiftTemplate;
use App\Modules\Auth\Models\User;
use App\Modules\Inventory\Models\SparePart;
use App\Modules\Inventory\Models\SparePartCategory;
use App\Modules\Maintenance\Models\FaultCategory;
use App\Modules\Maintenance\Models\PreventiveSchedule;
use App\Modules\Maintenance\Models\RepairLog;
use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\Organization\Models\City;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\SubscriptionPlan;
use App\Modules\Organization\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class TrashController extends Controller
{
    /**
     * Central role-scoped Recycle Bin category registry (Phases 1–5).
     *
     * @return array<string, array{label: string, roles: string[], name_col: string, scope: string}>
     */
    private function registry(): array
    {
        return [
            // Phase 1 — Super Admin (global)
            'companies' => [
                'label' => 'Companies',
                'roles' => ['Super Admin'],
                'name_col' => 'company_name',
                'scope' => 'global',
            ],
            'cities' => [
                'label' => 'Cities',
                'roles' => ['Super Admin'],
                'name_col' => 'name',
                'scope' => 'global',
            ],
            'subscription_plans' => [
                'label' => 'Subscription Plans',
                'roles' => ['Super Admin'],
                'name_col' => 'name',
                'scope' => 'global',
            ],

            // Phase 2 — Company Manager (tenant)
            'plants' => [
                'label' => 'Plants',
                'roles' => ['Super Admin', 'Company Manager'],
                'name_col' => 'plant_name',
                'scope' => 'tenant',
            ],

            // Phase 3 — Plant Manager (plant)
            'departments' => [
                'label' => 'Departments',
                'roles' => ['Super Admin', 'Company Manager', 'Plant Manager'],
                'name_col' => 'department_name',
                'scope' => 'plant',
            ],
            'users' => [
                'label' => 'Users',
                'roles' => ['Super Admin', 'Company Manager', 'Plant Manager'],
                'name_col' => 'name',
                'scope' => 'plant',
            ],
            'shift_templates' => [
                'label' => 'Shift Templates',
                'roles' => ['Super Admin', 'Company Manager', 'Plant Manager'],
                'name_col' => 'shift_name',
                'scope' => 'plant',
            ],
            'shift_groups' => [
                'label' => 'Shift Groups',
                'roles' => ['Super Admin', 'Company Manager', 'Plant Manager'],
                'name_col' => 'name',
                'scope' => 'plant',
            ],

            // Phase 4 — Technical Manager (plant)
            'assets' => [
                'label' => 'Assets',
                'roles' => ['Super Admin', 'Company Manager', 'Plant Manager', 'Technical Manager'],
                'name_col' => 'name',
                'scope' => 'plant',
            ],
            'asset_categories' => [
                'label' => 'Asset Categories',
                'roles' => ['Super Admin', 'Company Manager', 'Plant Manager', 'Technical Manager'],
                'name_col' => 'name',
                'scope' => 'tenant',
            ],
            'fault_categories' => [
                'label' => 'Fault Categories',
                'roles' => ['Super Admin', 'Company Manager', 'Plant Manager', 'Technical Manager'],
                'name_col' => 'name',
                'scope' => 'plant',
            ],
            'pm_schedules' => [
                'label' => 'PM Schedules',
                'roles' => ['Super Admin', 'Company Manager', 'Plant Manager', 'Technical Manager'],
                'name_col' => 'title',
                'scope' => 'plant',
            ],

            // Phase 5 — Store Officer (plant)
            'spare_parts' => [
                'label' => 'Spare Parts',
                'roles' => ['Super Admin', 'Company Manager', 'Plant Manager', 'Store Officer'],
                'name_col' => 'part_name',
                'scope' => 'plant',
            ],
            'spare_part_categories' => [
                'label' => 'Part Categories',
                'roles' => ['Super Admin', 'Company Manager', 'Plant Manager', 'Store Officer'],
                'name_col' => 'name',
                'scope' => 'plant',
            ],
        ];
    }

    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $categories = [];

        foreach ($this->registry() as $key => $cfg) {
            if (! $user->hasAnyRole($cfg['roles'])) {
                continue;
            }

            $categories[] = [
                'key' => $key,
                'label' => $cfg['label'],
                'count' => $this->queryFor($key, $user)->count(),
            ];
        }

        return response()->json([
            'status' => 'success',
            'data' => $categories,
        ]);
    }

    public function index(Request $request, string $category): JsonResponse
    {
        $cfg = $this->authorizeCategory($request, $category);
        $query = $this->queryFor($category, $request->user())->latest('deleted_at');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where($cfg['name_col'], 'like', "%{$search}%");
        }

        $perPage = min(max((int) $request->query('per_page', 10), 1), 100);
        $paginator = $query->paginate($perPage);

        $rows = collect($paginator->items())->map(function ($record) use ($category, $cfg): array {
            $meta = match ($category) {
                'companies' => $record->industry_type ?? null,
                'plants' => $record->code ?? null,
                'users' => $record->email ?? null,
                'cities' => $record->region ?? null,
                'subscription_plans' => $record->description ?? null,
                'shift_templates' => isset($record->start_time, $record->end_time)
                    ? "{$record->start_time} – {$record->end_time}"
                    : null,
                'shift_groups' => $record->code ?? null,
                'assets' => $record->serial_number ?? ($record->manufacturer ?? null),
                'pm_schedules' => $record->frequency_type ?? null,
                'spare_parts' => isset($record->stock_quantity) ? "Stock: {$record->stock_quantity}" : null,
                default => $record->description ?? null,
            };

            return [
                'id' => $record->id,
                'name' => (string) $record->{$cfg['name_col']},
                'subtitle' => $meta,
                'deleted_at' => $record->deleted_at?->toIso8601String(),
            ];
        })->values()->all();

        return response()->json([
            'status' => 'success',
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function restore(Request $request, string $category, int $id): JsonResponse
    {
        $cfg = $this->authorizeCategory($request, $category);
        $record = $this->queryFor($category, $request->user())->findOrFail($id);

        $record->restore();

        if (in_array($category, ['companies', 'plants', 'users', 'shift_templates', 'shift_groups', 'asset_categories', 'fault_categories', 'spare_part_categories'], true)) {
            if (array_key_exists('is_active', $record->getAttributes())) {
                $record->update(['is_active' => true]);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => "{$record->{$cfg['name_col']}} restored successfully.",
        ]);
    }

    public function impact(Request $request, string $category, int $id): JsonResponse
    {
        $cfg = $this->authorizeCategory($request, $category);
        $record = $this->queryFor($category, $request->user())->findOrFail($id);

        $impact = match ($category) {
            'companies' => [
                'Plants' => Plant::withTrashed()->where('tenant_id', $record->id)->count(),
                'Departments' => Department::withTrashed()->where('tenant_id', $record->id)->count(),
                'Users' => User::withoutGlobalScopes()->withTrashed()->where('tenant_id', $record->id)->count(),
                'Assets' => AssetItem::withTrashed()->where('tenant_id', $record->id)->count(),
                'Work Orders' => WorkOrder::withoutGlobalScopes()->where('tenant_id', $record->id)->count(),
                'Repair Logs' => RepairLog::withoutGlobalScopes()->where('tenant_id', $record->id)->count(),
                'Spare Parts' => SparePart::withoutGlobalScopes()->withTrashed()->where('tenant_id', $record->id)->count(),
            ],
            'plants' => [
                'Departments' => Department::withTrashed()->where('plant_id', $record->id)->count(),
                'Users' => User::withoutGlobalScopes()->withTrashed()->where('plant_id', $record->id)->count(),
                'Assets' => AssetItem::withTrashed()->where('plant_id', $record->id)->count(),
                'Work Orders' => WorkOrder::withoutGlobalScopes()->where('plant_id', $record->id)->count(),
                'Repair Logs' => RepairLog::withoutGlobalScopes()->where('plant_id', $record->id)->count(),
                'Spare Parts' => SparePart::withoutGlobalScopes()->withTrashed()->where('plant_id', $record->id)->count(),
            ],
            'cities' => [
                'Companies' => Tenant::withTrashed()->where('city_id', $record->id)->count(),
                'Plants' => Plant::withTrashed()->where('city_id', $record->id)->count(),
            ],
            'subscription_plans' => [
                'Tenant Subscriptions' => $record->subscriptions()->count(),
            ],
            'departments' => [
                'Assets' => AssetItem::withTrashed()->where('department_id', $record->id)->count(),
                'Users' => User::withoutGlobalScopes()->withTrashed()->where('department_id', $record->id)->count(),
            ],
            'users' => [
                'Reported Work Orders' => WorkOrder::withoutGlobalScopes()->where('reported_by_user_id', $record->id)->count(),
                'Assigned Work Orders' => WorkOrder::withoutGlobalScopes()->where('assigned_tech_id', $record->id)->count(),
                'Repair Logs' => RepairLog::withoutGlobalScopes()->where('technician_id', $record->id)->count(),
            ],
            'assets' => [
                'Work Orders' => WorkOrder::withoutGlobalScopes()->where('asset_item_id', $record->id)->count(),
                'PM Schedules' => PreventiveSchedule::withoutGlobalScopes()->withTrashed()->where('asset_item_id', $record->id)->count(),
            ],
            'asset_categories' => [
                'Assets' => AssetItem::withTrashed()->where('asset_category_id', $record->id)->count(),
            ],
            'fault_categories' => [
                'Work Orders' => WorkOrder::withoutGlobalScopes()->where('fault_category_id', $record->id)->count(),
            ],
            'spare_part_categories' => [
                'Spare Parts' => SparePart::withoutGlobalScopes()->withTrashed()->where('spare_part_category_id', $record->id)->count(),
            ],
            default => [],
        };

        return response()->json([
            'status' => 'success',
            'data' => [
                'id' => $record->id,
                'category' => $category,
                'name' => (string) $record->{$cfg['name_col']},
                'impact' => $impact,
            ],
        ]);
    }

    public function forceDelete(Request $request, string $category, int $id): JsonResponse
    {
        $cfg = $this->authorizeCategory($request, $category);
        $record = $this->queryFor($category, $request->user())->findOrFail($id);
        $expectedName = trim((string) $record->{$cfg['name_col']});

        $validated = $request->validate([
            'confirm_name' => ['required', 'string'],
        ]);

        if (trim($validated['confirm_name']) !== $expectedName) {
            return response()->json([
                'status' => 'error',
                'message' => "Confirmation name does not match '{$expectedName}'.",
            ], 422);
        }

        $filesToDelete = [];

        DB::transaction(function () use ($category, $record, &$filesToDelete): void {
            if ($category === 'companies' && $record->logo_path) {
                $filesToDelete[] = $record->logo_path;
            }
            if ($category === 'cities') {
                $filesToDelete = array_merge(
                    $filesToDelete,
                    Tenant::withTrashed()->where('city_id', $record->id)->whereNotNull('logo_path')->pluck('logo_path')->all()
                );
            }
            if ($category === 'assets' && ! empty($record->image_path)) {
                $filesToDelete[] = $record->image_path;
            }
            if ($category === 'users' && ! empty($record->avatar_path)) {
                $filesToDelete[] = $record->avatar_path;
            }

            $record->forceDelete();
        });

        $disk = Storage::disk(config('uploads.disk', 'public'));
        foreach ($filesToDelete as $path) {
            if ($path && $disk->exists($path)) {
                $disk->delete($path);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => "'{$expectedName}' and all related data were permanently deleted.",
        ]);
    }

    /**
     * @return array{label: string, roles: string[], name_col: string, scope: string}
     */
    private function authorizeCategory(Request $request, string $category): array
    {
        $registry = $this->registry();
        abort_unless(isset($registry[$category]), 404, 'Unknown recycle bin category.');

        $cfg = $registry[$category];
        $user = $request->user();
        abort_unless($user && $user->hasAnyRole($cfg['roles']), 403, 'You are not authorized to manage this recycle bin category.');

        return $cfg;
    }

    private function queryFor(string $category, $user)
    {
        $model = match ($category) {
            'companies' => Tenant::class,
            'cities' => City::class,
            'subscription_plans' => SubscriptionPlan::class,
            'plants' => Plant::class,
            'departments' => Department::class,
            'users' => User::class,
            'shift_templates' => ShiftTemplate::class,
            'shift_groups' => ShiftGroup::class,
            'assets' => AssetItem::class,
            'asset_categories' => AssetCategory::class,
            'fault_categories' => FaultCategory::class,
            'pm_schedules' => PreventiveSchedule::class,
            'spare_parts' => SparePart::class,
            'spare_part_categories' => SparePartCategory::class,
        };

        $query = $model::withoutGlobalScopes()->onlyTrashed();
        $scope = $this->registry()[$category]['scope'];

        if ($user->hasRole('Super Admin') || $scope === 'global') {
            return $query;
        }

        if ($scope === 'tenant') {
            return $query->where('tenant_id', $user->tenant_id);
        }

        // plant scope
        if ($user->hasRole('Company Manager')) {
            return $query->where('tenant_id', $user->tenant_id);
        }

        return $query
            ->where('tenant_id', $user->tenant_id)
            ->where('plant_id', $user->plant_id);
    }
}
