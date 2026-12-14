<?php

namespace App\Modules\Analytics\Services;

use App\Modules\Auth\Models\GroupShiftSchedule;
use App\Modules\Auth\Models\ShiftGroup;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserShiftSchedule;
use App\Modules\Maintenance\Models\WorkOrder;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class MttrAnalyticsService
{
    public function __construct(
        private readonly AnalyticsThresholdService $thresholdService,
    ) {}

    /**
     * Build MTTR summary, breakdowns, and trend data for completed breakdown repairs.
     *
     * @return array<string, mixed>
     */
    public function summary(
        ?User $actor = null,
        ?int $assetId = null,
        ?int $plantId = null,
        int $days = 30,
        ?string $granularity = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $search = null,
        int $page = 1,
        int $perPage = 10,
    ): array {
        if ($dateFrom && $dateTo) {
            $currentStart = Carbon::parse($dateFrom)->startOfDay();
            $now = Carbon::parse($dateTo)->endOfDay();
            $effectiveDays = max(1, (int) $currentStart->diffInDays($now) + 1);
            $previousStart = $currentStart->copy()->subDays($effectiveDays);
        } else {
            $now = Carbon::now();
            $effectiveDays = $days;
            $currentStart = $now->copy()->subDays($days);
            $previousStart = $now->copy()->subDays($days * 2);
        }

        // Plant-level users are always scoped to their own plant; Company Manager /
        // Super Admin can pass an optional plant_id or view all tenant plants.
        $effectivePlantId = ($actor && $actor->plant_id) ? (int) $actor->plant_id : $plantId;
        $isCompanyScope = $effectivePlantId === null;

        $currentOrders = $this->completedBreakdownsQuery($assetId, $effectivePlantId, $currentStart, $now)
            ->with([
                'assignedTech.shiftGroup:id,name,code,color',
                'assetItem:id,name,serial_number',
                'faultCategory:id,name',
                'plant:id,plant_name,code',
                'downtimeRecord:id,work_order_id,total_downtime_minutes',
            ])
            ->get();

        $previousOrders = $this->completedBreakdownsQuery($assetId, $effectivePlantId, $previousStart, $currentStart)
            ->with(['downtimeRecord:id,work_order_id,total_downtime_minutes'])
            ->get();

        $currentStats = $this->aggregateOrders($currentOrders);
        $previousStats = $this->aggregateOrders($previousOrders);

        $changePercent = null;
        if ($currentStats['completed_repairs'] > 0 && $previousStats['completed_repairs'] > 0 && $previousStats['mttr_minutes'] > 0) {
            $changePercent = round(
                (($currentStats['mttr_minutes'] - $previousStats['mttr_minutes']) / $previousStats['mttr_minutes']) * 100,
                1
            );
        }

        $resolvedGranularity = $granularity ?? ($effectiveDays <= 14 ? 'daily' : ($effectiveDays <= 90 ? 'weekly' : 'monthly'));
        $hasSufficientData = $currentStats['completed_repairs'] > 0;
        $assetTable = $this->buildAssetTable($currentOrders, $search, $page, $perPage);
        $threshold = $this->thresholdService->forPlant($effectivePlantId);

        return [
            'asset_id' => $assetId,
            'plant_id' => $effectivePlantId,
            'days' => $effectiveDays,
            'date_from' => $currentStart->toDateString(),
            'date_to' => $now->toDateString(),
            'granularity' => $resolvedGranularity,
            'has_sufficient_data' => $hasSufficientData,
            'rating' => $hasSufficientData ? $this->thresholdService->rateMttr($currentStats['mttr_minutes'], $threshold) : null,
            'thresholds' => [
                'healthy_minutes' => $threshold['mttr_healthy_minutes'],
                'moderate_minutes' => $threshold['mttr_moderate_minutes'],
            ],
            'completed_repairs' => $currentStats['completed_repairs'],
            'total_unplanned_failures' => $currentStats['completed_repairs'],
            'total_downtime_minutes' => $currentStats['total_downtime_minutes'],
            'mttr_minutes' => $currentStats['mttr_minutes'],
            'mttr_hours' => $currentStats['mttr_hours'],
            'previous_completed_repairs' => $previousStats['completed_repairs'],
            'previous_mttr_minutes' => $previousStats['completed_repairs'] > 0 ? $previousStats['mttr_minutes'] : null,
            'change_percent' => $changePercent,
            'interpretation' => $hasSufficientData
                ? "On average, it takes {$currentStats['mttr_minutes']} mins ({$currentStats['mttr_hours']} hrs) to repair a machine breakdown."
                : 'Insufficient repair data for the selected period.',
            'by_shift_group' => $this->groupByShiftGroup($currentOrders),
            'by_asset' => $this->groupByAsset($currentOrders),
            'by_fault_category' => $this->groupByFaultCategory($currentOrders),
            'by_plant' => $isCompanyScope ? $this->groupByPlant($currentOrders) : [],
            'trend' => $this->buildTrend($currentOrders, $currentStart, $now, $resolvedGranularity),
            'table_rows' => $assetTable['rows'],
            'table_meta' => $assetTable['meta'],
        ];
    }

    /**
     * @param  Collection<int, WorkOrder>  $orders
     * @return array{rows: list<array<string, mixed>>, meta: array<string, int|null>}
     */
    private function buildAssetTable(
        Collection $orders,
        ?string $search,
        int $page,
        int $perPage,
    ): array {
        $allRows = $orders
            ->groupBy('asset_item_id')
            ->map(function (Collection $group, $assetId): array {
                $asset = $group->first()?->assetItem;
                $stats = $this->aggregateOrders($group);
                $lastClosed = $group
                    ->map(fn (WorkOrder $order) => $this->orderDateString($order))
                    ->max();

                return [
                    'asset_id' => (int) $assetId,
                    'name' => $asset?->name ?? "Asset #{$assetId}",
                    'serial_number' => $asset?->serial_number,
                    'last_repair_date' => $lastClosed,
                    ...$stats,
                ];
            })
            ->sortByDesc('mttr_minutes')
            ->values();

        $unfilteredTotal = $allRows->count();
        $needle = trim((string) $search);

        $filtered = $allRows
            ->when($needle !== '', fn (Collection $rows) => $rows->filter(
                fn (array $row) => str_contains(mb_strtolower($row['name']), mb_strtolower($needle))
                    || ($row['serial_number'] && str_contains(mb_strtolower($row['serial_number']), mb_strtolower($needle)))
            ))
            ->values();

        $total = $filtered->count();
        $safePerPage = max(1, min(100, $perPage));
        $lastPage = max(1, (int) ceil($total / $safePerPage));
        $safePage = max(1, min($page, $lastPage));
        $offset = ($safePage - 1) * $safePerPage;

        return [
            'rows' => $filtered->slice($offset, $safePerPage)->values()->all(),
            'meta' => [
                'current_page' => $safePage,
                'last_page' => $lastPage,
                'per_page' => $safePerPage,
                'total' => $total,
                'from' => $total > 0 ? $offset + 1 : null,
                'to' => $total > 0 ? min($offset + $safePerPage, $total) : null,
                'unfiltered_total' => $unfilteredTotal,
            ],
        ];
    }

    private function completedBreakdownsQuery(
        ?int $assetId,
        ?int $plantId,
        CarbonInterface $from,
        CarbonInterface $to,
    ): Builder {
        return WorkOrder::query()
            ->where('status', WorkOrder::STATUS_COMPLETED)
            ->where('type', 'Corrective_Breakdown')
            ->where('requires_downtime', true)
            ->when($assetId, fn (Builder $q) => $q->where('asset_item_id', $assetId))
            ->when($plantId, fn (Builder $q) => $q->where('plant_id', $plantId))
            ->where(function (Builder $q) use ($from, $to): void {
                $q->whereBetween('closed_at', [$from, $to])
                    ->orWhere(function (Builder $fallback) use ($from, $to): void {
                        $fallback->whereNull('closed_at')
                            ->whereBetween('updated_at', [$from, $to]);
                    });
            });
    }

    private function durationMinutes(WorkOrder $order): int
    {
        if ($order->mttr_minutes !== null) {
            return max(0, (int) $order->mttr_minutes);
        }

        if ($order->downtimeRecord && $order->downtimeRecord->total_downtime_minutes !== null) {
            return max(0, (int) $order->downtimeRecord->total_downtime_minutes);
        }

        return 0;
    }

    /**
     * @param  Collection<int, WorkOrder>  $orders
     * @return array{completed_repairs: int, total_downtime_minutes: int, mttr_minutes: float, mttr_hours: float}
     */
    private function aggregateOrders(Collection $orders): array
    {
        $count = $orders->count();
        $totalMinutes = (int) $orders->sum(fn (WorkOrder $order) => $this->durationMinutes($order));
        $mttrMinutes = $count > 0 ? round($totalMinutes / $count, 1) : 0.0;

        return [
            'completed_repairs' => $count,
            'total_downtime_minutes' => $totalMinutes,
            'mttr_minutes' => $mttrMinutes,
            'mttr_hours' => round($mttrMinutes / 60, 2),
        ];
    }

    /**
     * Attribute each repair to the covered Shift Group:
     * if the technician has a daily shift override on the repair date, resolve
     * the Shift Group scheduled on that shift/date; otherwise fall back to the
     * technician's home Shift Group (or "Unassigned").
     *
     * @param  Collection<int, WorkOrder>  $orders
     * @return list<array<string, mixed>>
     */
    private function groupByShiftGroup(Collection $orders): array
    {
        if ($orders->isEmpty()) {
            return [];
        }

        $techIds = $orders->pluck('assigned_tech_id')->filter()->unique()->values()->all();
        $dates = $orders
            ->map(fn (WorkOrder $order) => $this->orderDateString($order))
            ->unique()
            ->values()
            ->all();

        $userOverrides = $techIds !== []
            ? UserShiftSchedule::query()
                ->whereIn('user_id', $techIds)
                ->whereIn('work_date', $dates)
                ->where('is_rest_day', false)
                ->get()
                ->keyBy(fn (UserShiftSchedule $row) => $row->user_id . '|' . $row->work_date)
            : collect();

        $shiftTemplateIds = $userOverrides->pluck('shift_template_id')->filter()->unique()->values()->all();
        $plantIds = $orders->pluck('plant_id')->filter()->unique()->values()->all();

        $groupSchedules = ($shiftTemplateIds !== [] && $plantIds !== [])
            ? GroupShiftSchedule::query()
                ->with('group:id,name,code,color')
                ->whereIn('plant_id', $plantIds)
                ->whereIn('shift_template_id', $shiftTemplateIds)
                ->whereIn('schedule_date', $dates)
                ->where('is_rest_day', false)
                ->get()
                ->groupBy(fn (GroupShiftSchedule $row) => $row->plant_id . '|' . $row->shift_template_id . '|' . $row->schedule_date->format('Y-m-d'))
            : collect();

        $resolveGroup = function (WorkOrder $order) use ($userOverrides, $groupSchedules): ?ShiftGroup {
            $tech = $order->assignedTech;
            if (! $tech) {
                return null;
            }

            $at = $this->orderTimestamp($order);
            $date = $at->toDateString();
            $override = $userOverrides->get($tech->id . '|' . $date);

            if ($override && $override->shift_template_id) {
                $slotKey = $order->plant_id . '|' . $override->shift_template_id . '|' . $date;
                $scheduled = $groupSchedules->get($slotKey);

                if ($scheduled && $scheduled->isNotEmpty()) {
                    $activeAtRepair = $scheduled->filter(function (GroupShiftSchedule $row) use ($at): bool {
                        $afterStart = $row->effective_from === null || $at->gte($row->effective_from);
                        $beforeEnd = $row->effective_to === null || $at->lt($row->effective_to);

                        return $afterStart && $beforeEnd;
                    });

                    $pool = $activeAtRepair->isNotEmpty() ? $activeAtRepair : $scheduled;
                    $ownMatch = $tech->shift_group_id
                        ? $pool->firstWhere('shift_group_id', $tech->shift_group_id)
                        : null;

                    return ($ownMatch ?? $pool->first())?->group;
                }
            }

            return $tech->shiftGroup;
        };

        return $orders
            ->groupBy(fn (WorkOrder $order) => $resolveGroup($order)?->id ?? 'unassigned')
            ->map(function (Collection $group, $key) use ($resolveGroup): array {
                $shiftGroup = $key === 'unassigned' ? null : $resolveGroup($group->first());
                $stats = $this->aggregateOrders($group);

                return [
                    'shift_group_id' => $key === 'unassigned' ? null : (int) $key,
                    'name' => $shiftGroup?->name ?? 'Unassigned',
                    'code' => $shiftGroup?->code ?? 'UNASSIGNED',
                    'color' => $shiftGroup?->color ?? '#94a3b8',
                    ...$stats,
                ];
            })
            ->sortByDesc('mttr_minutes')
            ->values()
            ->all();
    }

    private function orderTimestamp(WorkOrder $order): Carbon
    {
        $at = $order->closed_at ?? $order->downtime_end_at ?? $order->updated_at ?? Carbon::now();

        return Carbon::parse($at);
    }

    private function orderDateString(WorkOrder $order): string
    {
        return $this->orderTimestamp($order)->toDateString();
    }

    /**
     * @param  Collection<int, WorkOrder>  $orders
     * @return list<array<string, mixed>>
     */
    private function groupByAsset(Collection $orders): array
    {
        return $orders
            ->groupBy('asset_item_id')
            ->map(function (Collection $group, $assetId): array {
                $asset = $group->first()?->assetItem;
                $stats = $this->aggregateOrders($group);

                return [
                    'asset_id' => (int) $assetId,
                    'name' => $asset?->name ?? "Asset #{$assetId}",
                    'serial_number' => $asset?->serial_number,
                    ...$stats,
                ];
            })
            ->sortByDesc('mttr_minutes')
            ->take(10)
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, WorkOrder>  $orders
     * @return list<array<string, mixed>>
     */
    private function groupByFaultCategory(Collection $orders): array
    {
        return $orders
            ->groupBy(fn (WorkOrder $order) => $order->fault_category_id ?? 'uncategorized')
            ->map(function (Collection $group, $key): array {
                $category = $group->first()?->faultCategory;
                $stats = $this->aggregateOrders($group);

                return [
                    'fault_category_id' => $key === 'uncategorized' ? null : (int) $key,
                    'name' => $category?->name ?? 'Uncategorized',
                    ...$stats,
                ];
            })
            ->sortByDesc('mttr_minutes')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, WorkOrder>  $orders
     * @return list<array<string, mixed>>
     */
    private function groupByPlant(Collection $orders): array
    {
        return $orders
            ->groupBy('plant_id')
            ->map(function (Collection $group, $plantId): array {
                $plant = $group->first()?->plant;
                $stats = $this->aggregateOrders($group);

                return [
                    'plant_id' => (int) $plantId,
                    'name' => $plant?->plant_name ?? "Plant #{$plantId}",
                    'code' => $plant?->code,
                    ...$stats,
                ];
            })
            ->sortByDesc('mttr_minutes')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, WorkOrder>  $orders
     * @return list<array<string, mixed>>
     */
    private function buildTrend(
        Collection $orders,
        CarbonInterface $start,
        CarbonInterface $end,
        string $granularity,
    ): array {
        $buckets = [];
        $cursor = $start->copy();

        while ($cursor->lte($end)) {
            [$key, $label] = $this->bucketKeyAndLabel($cursor, $granularity);
            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'period_key' => $key,
                    'label' => $label,
                    'orders' => collect(),
                ];
            }

            $cursor = match ($granularity) {
                'daily' => $cursor->addDay(),
                'monthly' => $cursor->addMonthNoOverflow()->startOfMonth(),
                default => $cursor->addWeek()->startOfWeek(),
            };
        }

        foreach ($orders as $order) {
            $closedAt = $order->closed_at ?? $order->updated_at ?? Carbon::now();
            [$key, $label] = $this->bucketKeyAndLabel(Carbon::parse($closedAt), $granularity);
            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'period_key' => $key,
                    'label' => $label,
                    'orders' => collect(),
                ];
            }
            $buckets[$key]['orders']->push($order);
        }

        ksort($buckets);

        return collect($buckets)
            ->map(function (array $bucket): array {
                $stats = $this->aggregateOrders($bucket['orders']);

                return [
                    'period_key' => $bucket['period_key'],
                    'label' => $bucket['label'],
                    'completed_repairs' => $stats['completed_repairs'],
                    'mttr_minutes' => $stats['completed_repairs'] > 0 ? $stats['mttr_minutes'] : null,
                    'mttr_hours' => $stats['completed_repairs'] > 0 ? $stats['mttr_hours'] : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function bucketKeyAndLabel(CarbonInterface $date, string $granularity): array
    {
        return match ($granularity) {
            'daily' => [$date->format('Y-m-d'), $date->format('M j')],
            'monthly' => [$date->format('Y-m'), $date->format('M Y')],
            default => [
                $date->copy()->startOfWeek()->format('Y-m-d'),
                $date->copy()->startOfWeek()->format('M j'),
            ],
        };
    }
}

