<?php

namespace App\Modules\Maintenance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Maintenance\Models\WorkOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ResponseIntervalController extends Controller
{
    /**
     * Plant-wide Response Interval list & bottleneck averages.
     * Strictly scoped to the authenticated Plant Manager or Technical Manager's tenant & plant.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->tenant_id && $user->plant_id, 403, 'Plant scope is required.');

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        // For data consistency, Response Interval lists & averages include ONLY Completed work orders.
        $query = WorkOrder::with(['assetItem', 'reportedBy', 'assignedTech', 'assignedBy', 'productionVerifiedBy'])
            ->withCount('repairLogs')
            ->where('tenant_id', $user->tenant_id)
            ->where('plant_id', $user->plant_id)
            ->where('status', WorkOrder::STATUS_COMPLETED)
            ->latest('created_at');

        if (! empty($filters['days'])) {
            $query->where('created_at', '>=', Carbon::now()->subDays(((int) $filters['days']) - 1)->startOfDay());
        } else {
            if (! empty($filters['from'])) {
                $query->where('created_at', '>=', Carbon::parse($filters['from'])->startOfDay());
            }

            if (! empty($filters['to'])) {
                $query->where('created_at', '<=', Carbon::parse($filters['to'])->endOfDay());
            }
        }

        if (! empty($filters['search'])) {
            $search = trim($filters['search']);
            $query->where(function ($inner) use ($search): void {
                $inner->where('work_order_number', 'like', "%{$search}%")
                    ->orWhere('issue_description', 'like', "%{$search}%")
                    ->orWhereHas('assetItem', function ($q) use ($search): void {
                        $q->where('name', 'like', "%{$search}%")
                            ->orWhere('serial_number', 'like', "%{$search}%");
                    })
                    ->orWhereHas('assignedTech', function ($q) use ($search): void {
                        $q->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $now = Carbon::now();
        $summaryRows = (clone $query)
            ->select([
                'id',
                'status',
                'created_at',
                'assigned_at',
                'accepted_at',
                'started_at',
                'ready_for_verification_at',
                'production_verified_at',
                'downtime_start_at',
                'downtime_end_at',
                'closed_at',
                'reopened_at',
            ])
            ->get()
            ->map(fn (WorkOrder $wo) => $this->compute($wo, $now));

        $summary = $this->summarize($summaryRows->all());

        $perPage = min(max((int) ($filters['per_page'] ?? 10), 1), 100);
        $paginator = $query->paginate($perPage);

        $rows = collect($paginator->items())
            ->map(fn (WorkOrder $wo) => $this->presentRow($wo, $now))
            ->values()
            ->all();

        return response()->json([
            'status' => 'success',
            'data' => $rows,
            'summary' => $summary,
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

    /**
     * Single Work Order Response Interval breakdown.
     * Strictly scoped to the authenticated Plant Manager or Technical Manager's tenant & plant.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->tenant_id && $user->plant_id, 403, 'Plant scope is required.');

        $workOrder = WorkOrder::with(['assetItem', 'reportedBy', 'assignedTech', 'assignedBy', 'productionVerifiedBy'])
            ->withCount('repairLogs')
            ->where('tenant_id', $user->tenant_id)
            ->where('plant_id', $user->plant_id)
            ->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'data' => $this->presentRow($workOrder, Carbon::now()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentRow(WorkOrder $wo, Carbon $now): array
    {
        $computed = $this->compute($wo, $now);

        return [
            'work_order_id' => $wo->id,
            'work_order_number' => $wo->work_order_number,
            'status' => $wo->status,
            'priority' => $wo->priority,
            'asset_name' => $wo->assetItem?->name,
            'asset_serial' => $wo->assetItem?->serial_number,
            'reported_by' => $wo->reportedBy?->name,
            'assigned_by' => $wo->assignedBy?->name,
            'assigned_tech' => $wo->assignedTech?->name,
            'verified_by' => $wo->productionVerifiedBy?->name,
            'created_at' => $wo->created_at?->toIso8601String(),
            ...$computed,
        ];
    }

    /**
     * Compute the 4 response intervals + active repair time using the server clock.
     *
     * @return array<string, mixed>
     */
    private function compute(WorkOrder $wo, Carbon $now): array
    {
        $isClosed = in_array($wo->status, [WorkOrder::STATUS_COMPLETED, WorkOrder::STATUS_REJECTED], true);

        $dispatch = $this->buildStage(
            key: 'dispatch',
            label: 'Report → Assign',
            accountableRole: 'Technical Manager',
            isWait: true,
            start: $wo->created_at,
            end: $wo->assigned_at,
            now: $now,
            allowLiveWait: ! $isClosed,
        );

        $accept = $this->buildStage(
            key: 'accept',
            label: 'Assign → Accept',
            accountableRole: 'Technician',
            isWait: true,
            start: $wo->assigned_at,
            end: $wo->accepted_at,
            now: $now,
            allowLiveWait: ! $isClosed,
        );

        $start = $this->buildStage(
            key: 'start',
            label: 'Accept → Start',
            accountableRole: 'Technician',
            isWait: true,
            start: $wo->accepted_at,
            end: $wo->started_at,
            now: $now,
            allowLiveWait: ! $isClosed,
        );

        $repair = $this->buildStage(
            key: 'repair',
            label: 'Repair Time',
            accountableRole: 'Technician',
            isWait: false,
            start: $wo->started_at,
            end: $wo->ready_for_verification_at,
            now: $now,
            allowLiveWait: ! $isClosed,
        );

        $verification = $this->buildStage(
            key: 'verification',
            label: 'Repair Log → Verify',
            accountableRole: 'Production Operator',
            isWait: true,
            start: $wo->ready_for_verification_at,
            end: $wo->production_verified_at,
            now: $now,
            allowLiveWait: ! $isClosed,
        );

        $stages = [$dispatch, $accept, $start, $repair, $verification];

        $totalWaitSec = 0;
        $hasWaiting = false;
        $bottleneckKey = null;
        $bottleneckVal = -1;

        foreach ($stages as $stage) {
            if ($stage['status'] === 'waiting') {
                $hasWaiting = true;
            }
            if ($stage['is_wait'] && $stage['duration_seconds'] !== null) {
                $totalWaitSec += $stage['duration_seconds'];
                if ($stage['duration_seconds'] > $bottleneckVal) {
                    $bottleneckVal = $stage['duration_seconds'];
                    $bottleneckKey = $stage['key'];
                }
            }
        }

        $repairSec = $repair['duration_seconds'] ?? 0;
        $totalElapsedSec = $totalWaitSec + $repairSec;

        $totalDowntimeSec = $totalElapsedSec;
        if ($wo->downtime_start_at) {
            $dtEnd = $wo->downtime_end_at ?? ($isClosed ? $wo->closed_at : $now);
            if ($dtEnd) {
                $totalDowntimeSec = max(0, (int) $wo->downtime_start_at->diffInSeconds($dtEnd, false));
            }
        }
        $netDowntimeSec = max(0, $totalDowntimeSec - $totalWaitSec);

        return [
            'stages' => $stages,
            'dispatch_seconds' => $dispatch['duration_seconds'],
            'accept_seconds' => $accept['duration_seconds'],
            'start_seconds' => $start['duration_seconds'],
            'repair_seconds' => $repair['duration_seconds'],
            'verification_seconds' => $verification['duration_seconds'],
            'total_wait_seconds' => $totalWaitSec,
            'active_repair_seconds' => $repairSec,
            'total_elapsed_seconds' => $totalElapsedSec,
            'total_downtime_seconds' => $totalDowntimeSec,
            'net_downtime_seconds' => $netDowntimeSec,
            'dispatch_minutes' => $dispatch['duration_minutes'],
            'accept_minutes' => $accept['duration_minutes'],
            'start_minutes' => $start['duration_minutes'],
            'repair_minutes' => $repair['duration_minutes'],
            'verification_minutes' => $verification['duration_minutes'],
            'total_wait_minutes' => (int) round($totalWaitSec / 60),
            'active_repair_minutes' => (int) round($repairSec / 60),
            'total_elapsed_minutes' => (int) round($totalElapsedSec / 60),
            'total_downtime_minutes' => (int) round($totalDowntimeSec / 60),
            'net_downtime_minutes' => (int) round($netDowntimeSec / 60),
            'is_reopened' => $wo->reopened_at !== null,
            'repair_log_count' => (int) ($wo->repair_logs_count ?? 1),
            'has_rework' => ((int) ($wo->repair_logs_count ?? 1)) > 1,
            'has_waiting' => $hasWaiting,
            'bottleneck_stage' => $bottleneckVal > 0 ? $bottleneckKey : null,
            'computed_at' => $now->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildStage(
        string $key,
        string $label,
        string $accountableRole,
        bool $isWait,
        ?Carbon $start,
        ?Carbon $end,
        Carbon $now,
        bool $allowLiveWait,
    ): array {
        if (! $start) {
            return [
                'key' => $key,
                'label' => $label,
                'accountable_role' => $accountableRole,
                'is_wait' => $isWait,
                'started_at' => null,
                'ended_at' => null,
                'duration_seconds' => null,
                'duration_minutes' => null,
                'status' => 'pending',
            ];
        }

        if ($end) {
            $seconds = max(0, (int) $start->diffInSeconds($end, false));

            return [
                'key' => $key,
                'label' => $label,
                'accountable_role' => $accountableRole,
                'is_wait' => $isWait,
                'started_at' => $start->toIso8601String(),
                'ended_at' => $end->toIso8601String(),
                'duration_seconds' => $seconds,
                'duration_minutes' => (int) round($seconds / 60),
                'status' => 'completed',
            ];
        }

        if ($allowLiveWait) {
            $seconds = max(0, (int) $start->diffInSeconds($now, false));

            return [
                'key' => $key,
                'label' => $label,
                'accountable_role' => $accountableRole,
                'is_wait' => $isWait,
                'started_at' => $start->toIso8601String(),
                'ended_at' => null,
                'duration_seconds' => $seconds,
                'duration_minutes' => (int) round($seconds / 60),
                'status' => 'waiting',
            ];
        }

        return [
            'key' => $key,
            'label' => $label,
            'accountable_role' => $accountableRole,
            'is_wait' => $isWait,
            'started_at' => $start->toIso8601String(),
            'ended_at' => null,
            'duration_seconds' => null,
            'duration_minutes' => null,
            'status' => 'skipped',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function summarize(array $rows): array
    {
        $avg = static function (string $field) use ($rows): ?int {
            $vals = array_values(array_filter(
                array_column($rows, $field),
                static fn ($v) => $v !== null,
            ));

            if (count($vals) === 0) {
                return null;
            }

            return (int) round(array_sum($vals) / count($vals));
        };

        $waitAvgSeconds = [
            'dispatch' => $avg('dispatch_seconds'),
            'accept' => $avg('accept_seconds'),
            'start' => $avg('start_seconds'),
            'verification' => $avg('verification_seconds'),
        ];

        $bottleneck = null;
        $maxVal = -1;
        foreach ($waitAvgSeconds as $key => $val) {
            if ($val !== null && $val > $maxVal) {
                $maxVal = $val;
                $bottleneck = $key;
            }
        }

        $waitingCount = count(array_filter($rows, static fn ($r) => (bool) ($r['has_waiting'] ?? false)));

        return [
            'total_work_orders' => count($rows),
            'waiting_count' => $waitingCount,
            'avg_dispatch_seconds' => $waitAvgSeconds['dispatch'],
            'avg_accept_seconds' => $waitAvgSeconds['accept'],
            'avg_start_seconds' => $waitAvgSeconds['start'],
            'avg_repair_seconds' => $avg('repair_seconds'),
            'avg_verification_seconds' => $waitAvgSeconds['verification'],
            'avg_dispatch_minutes' => $waitAvgSeconds['dispatch'] !== null ? (int) round($waitAvgSeconds['dispatch'] / 60) : null,
            'avg_accept_minutes' => $waitAvgSeconds['accept'] !== null ? (int) round($waitAvgSeconds['accept'] / 60) : null,
            'avg_start_minutes' => $waitAvgSeconds['start'] !== null ? (int) round($waitAvgSeconds['start'] / 60) : null,
            'avg_repair_minutes' => $avg('repair_seconds') !== null ? (int) round($avg('repair_seconds') / 60) : null,
            'avg_verification_minutes' => $waitAvgSeconds['verification'] !== null ? (int) round($waitAvgSeconds['verification'] / 60) : null,
            'bottleneck_stage' => $maxVal > 0 ? $bottleneck : null,
        ];
    }
}

