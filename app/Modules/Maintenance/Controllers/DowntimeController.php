<?php

namespace App\Modules\Maintenance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Maintenance\Models\DowntimeRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DowntimeController extends Controller
{
    /**
     * List downtime records within the caller's tenant/plant scope.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'asset_item_id' => ['nullable', 'integer', 'exists:asset_items,id'],
            'downtime_category' => ['nullable', Rule::in($this->allCategories())],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'reported_by_me' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:255'],
            'paginate' => ['nullable'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = DowntimeRecord::with(['assetItem', 'reportedBy'])
            ->latest('started_at');

        if (! empty($filters['asset_item_id'])) {
            $query->where('asset_item_id', $filters['asset_item_id']);
        }

        if (! empty($filters['downtime_category'])) {
            $query->where('downtime_category', $filters['downtime_category']);
        }

        if (! empty($filters['from'])) {
            $from = Carbon::parse($filters['from'])->startOfDay();
            $query->where(function ($inner) use ($from): void {
                $inner->whereNull('ended_at')->orWhere('ended_at', '>=', $from);
            });
        }

        if (! empty($filters['to'])) {
            $query->where('started_at', '<=', Carbon::parse($filters['to'])->endOfDay());
        }

        if ($request->boolean('reported_by_me')) {
            $query->where('reported_by_user_id', $request->user()->id);
        }

        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($inner) use ($search): void {
                $inner->where('root_cause_notes', 'like', "%{$search}%")
                    ->orWhere('downtime_category', 'like', "%{$search}%")
                    ->orWhere('utility_type', 'like', "%{$search}%")
                    ->orWhereHas('assetItem', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%")
                            ->orWhere('serial_number', 'like', "%{$search}%");
                    })
                    ->orWhereHas('reportedBy', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->boolean('paginate')) {
            $perPage = min(max((int) $request->input('per_page', 10), 1), 100);
            $paginator = $query->paginate($perPage);

            return response()->json([
                'status' => 'success',
                'data' => collect($paginator->items())
                    ->map(fn (DowntimeRecord $record) => $this->present($record))
                    ->values()
                    ->all(),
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

        return response()->json([
            'status' => 'success',
            'data' => $query->get()
                ->map(fn (DowntimeRecord $record) => $this->present($record))
                ->values()
                ->all(),
        ]);
    }

    /**
     * Register a manual, non-breakdown downtime event.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'downtime_category' => ['required', Rule::in(DowntimeRecord::OPERATOR_CATEGORIES)],
            'utility_type' => [
                Rule::requiredIf(
                    fn () => $request->input('downtime_category') === DowntimeRecord::CATEGORY_UTILITY
                ),
                'nullable',
                'string',
                Rule::in(DowntimeRecord::UTILITY_TYPES),
            ],
            'started_at' => ['required', 'date'],
            'ended_at' => ['required', 'date', 'after:started_at'],
            'root_cause_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $user = $request->user();

        // Manual downtime is production-wide, so it belongs to the caller's
        // plant rather than a single asset.
        if (! $user->tenant_id || ! $user->plant_id) {
            throw ValidationException::withMessages([
                'plant_id' => 'Your account is not assigned to a plant.',
            ]);
        }

        $startedAt = Carbon::parse($validated['started_at']);
        $endedAt = Carbon::parse($validated['ended_at']);
        $tolerance = Carbon::now()->addMinutes(5);

        if ($startedAt->greaterThan($tolerance) || $endedAt->greaterThan($tolerance)) {
            throw ValidationException::withMessages([
                'started_at' => 'Downtime times cannot be in the future.',
            ]);
        }

        $overlaps = DowntimeRecord::query()
            ->whereNull('asset_item_id')
            ->where('started_at', '<=', $endedAt)
            ->where(function ($inner) use ($startedAt): void {
                $inner->whereNull('ended_at')->orWhere('ended_at', '>=', $startedAt);
            })
            ->exists();

        if ($overlaps) {
            throw ValidationException::withMessages([
                'started_at' => 'A plant-wide downtime record already overlaps the selected period.',
            ]);
        }

        $category = $validated['downtime_category'];

        $record = DowntimeRecord::create([
            // Tenant and plant are always derived from the caller, never from
            // the payload, keeping the row inside the caller's data scope.
            'tenant_id' => $user->tenant_id,
            'plant_id' => $user->plant_id,
            'asset_item_id' => null,
            'work_order_id' => null,
            'reported_by_user_id' => $user->id,
            'downtime_category' => $category,
            'utility_type' => $category === DowntimeRecord::CATEGORY_UTILITY
                ? $validated['utility_type']
                : null,
            // Utility, quality, startup, and autonomous/proactive delays are
            // operational losses, not machine failures: keep them out of MTTR.
            'is_unplanned_failure' => false,
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'total_downtime_minutes' => (int) round($startedAt->diffInMinutes($endedAt)),
            'root_cause_notes' => $validated['root_cause_notes'] ?? null,
        ]);

        $record->load(['reportedBy']);

        return response()->json([
            'status' => 'success',
            'message' => 'Downtime recorded.',
            'data' => $this->present($record),
        ], 201);
    }

    /**
     * @return list<string>
     */
    private function allCategories(): array
    {
        return [
            DowntimeRecord::CATEGORY_BREAKDOWN,
            DowntimeRecord::CATEGORY_UTILITY,
            DowntimeRecord::CATEGORY_PLANNED,
            DowntimeRecord::CATEGORY_OPERATIONAL,
            DowntimeRecord::CATEGORY_PRODUCTION_STARTUP,
            DowntimeRecord::CATEGORY_QUALITY,
            DowntimeRecord::CATEGORY_AUTONOMOUS_PROACTIVE,
        ];
    }

    private function present(DowntimeRecord $record): array
    {
        return [
            'id' => $record->id,
            'tenant_id' => $record->tenant_id,
            'plant_id' => $record->plant_id,
            'asset_item_id' => $record->asset_item_id,
            'work_order_id' => $record->work_order_id,
            'reported_by_user_id' => $record->reported_by_user_id,
            'downtime_category' => $record->downtime_category,
            'utility_type' => $record->utility_type,
            'is_unplanned_failure' => $record->is_unplanned_failure,
            'started_at' => $record->started_at,
            'ended_at' => $record->ended_at,
            'total_downtime_minutes' => $record->total_downtime_minutes,
            'root_cause_notes' => $record->root_cause_notes,
            'created_at' => $record->created_at,
            'updated_at' => $record->updated_at,
            'asset_item' => $record->assetItem
                ? [
                    'id' => $record->assetItem->id,
                    'name' => $record->assetItem->name,
                    'status' => $record->assetItem->status,
                    'qr_code_uid' => $record->assetItem->qr_code_uid,
                ]
                : null,
            'reported_by' => $record->reportedBy
                ? [
                    'id' => $record->reportedBy->id,
                    'name' => $record->reportedBy->name,
                ]
                : null,
        ];
    }
}
