<?php

namespace App\Modules\Analytics\Services;

use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\PlantOperatingHoursService;
use App\Modules\Maintenance\Models\WorkOrder;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class MtbfAnalyticsService
{
    public function __construct(
        private readonly PlantOperatingHoursService $operatingHoursService,
        private readonly AnalyticsThresholdService $thresholdService,
    ) {}
    /**
     * Build MTBF summary, asset/category/plant breakdowns, and trend data.
     * Formula: (Total Operating Hours - Unplanned Downtime Hours) / Number of Breakdowns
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
        string $ratingFilter = 'all',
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

        $effectivePlantId = ($actor && $actor->plant_id) ? (int) $actor->plant_id : $plantId;
        $isCompanyScope = $effectivePlantId === null;

        $assets = AssetItem::query()
            ->when($assetId, fn (Builder $q) => $q->where('id', $assetId))
            ->when($effectivePlantId, fn (Builder $q) => $q->where('plant_id', $effectivePlantId))
            ->with(['category:id,name', 'plant:id,plant_name,code'])
            ->get(['id', 'plant_id', 'asset_category_id', 'name', 'serial_number']);

        $currentBreakdowns = $this->breakdownsQuery($assetId, $effectivePlantId, $currentStart, $now)
            ->with(['downtimeRecord:id,work_order_id,total_downtime_minutes,started_at,ended_at'])
            ->get();

        $previousBreakdowns = $this->breakdownsQuery($assetId, $effectivePlantId, $previousStart, $currentStart)
            ->with(['downtimeRecord:id,work_order_id,total_downtime_minutes,started_at,ended_at'])
            ->get();

        $plantIds = $assets->pluck('plant_id')->filter()->unique()->values()->all();
        $currentPlantHours = $this->operatingHoursService->scheduledHoursByPlant(
            $plantIds,
            $currentStart,
            $now,
            $effectiveDays,
        );
        $previousPlantHours = $this->operatingHoursService->scheduledHoursByPlant(
            $plantIds,
            $previousStart,
            $currentStart,
            $effectiveDays,
        );

        $totalScheduledHours = $this->sumScheduledHoursByPlant($assets, $currentPlantHours);
        $previousScheduledHours = $this->sumScheduledHoursByPlant($assets, $previousPlantHours);
        $hoursSource = $this->resolveSource($currentPlantHours);

        $currentStats = $this->computeMtbfWithScheduled($totalScheduledHours, $currentBreakdowns, $now);
        $previousStats = $this->computeMtbfWithScheduled($previousScheduledHours, $previousBreakdowns, $currentStart);

        $changePercent = null;
        if ($currentStats['failure_count'] > 0 && $previousStats['failure_count'] > 0 && $previousStats['mtbf_hours'] > 0) {
            $changePercent = round(
                (($currentStats['mtbf_hours'] - $previousStats['mtbf_hours']) / $previousStats['mtbf_hours']) * 100,
                1
            );
        }

        $resolvedGranularity = $granularity ?? ($effectiveDays <= 14 ? 'daily' : ($effectiveDays <= 90 ? 'weekly' : 'monthly'));
        $assetTable = $this->buildAssetTable(
            $assets,
            $currentBreakdowns,
            $currentPlantHours,
            $effectiveDays,
            $now,
            $search,
            $ratingFilter,
            $page,
            $perPage,
        );

        $threshold = $this->thresholdService->forPlant($effectivePlantId);
        $scaledThresholds = $this->thresholdService->scaleMtbfThresholds($threshold, $totalScheduledHours);

        return [
            'asset_id' => $assetId,
            'asset_name' => $assetId ? $assets->first()?->name : null,
            'plant_id' => $effectivePlantId,
            'days' => $effectiveDays,
            'date_from' => $currentStart->toDateString(),
            'date_to' => $now->toDateString(),
            'granularity' => $resolvedGranularity,
            'asset_count' => $assets->count(),
            'total_unplanned_failures' => $currentStats['failure_count'],
            'failure_count' => $currentStats['failure_count'],
            'scheduled_operating_hours' => round($totalScheduledHours, 1),
            'operating_hours_source' => $hoursSource,
            'operating_hours' => $currentStats['operating_hours'],
            'downtime_hours' => $currentStats['downtime_hours'],
            'mtbf_hours' => $currentStats['mtbf_hours'],
            'previous_mtbf_hours' => $previousStats['failure_count'] > 0 ? $previousStats['mtbf_hours'] : null,
            'change_percent' => $changePercent,
            'reliability_rating' => $this->thresholdService->rateMtbf($currentStats['mtbf_hours'], $scaledThresholds),
            'thresholds' => $scaledThresholds,
            'has_failures' => $currentStats['failure_count'] > 0,
            'least_reliable_assets' => $this->leastReliableAssets($assets, $currentBreakdowns, $currentPlantHours, $effectiveDays, $now),
            'by_category' => $this->groupByCategory($assets, $currentBreakdowns, $currentPlantHours, $effectiveDays, $now),
            'by_plant' => $isCompanyScope ? $this->groupByPlant($assets, $currentBreakdowns, $currentPlantHours, $effectiveDays, $now) : [],
            'trend' => $this->buildTrend($assets, $currentBreakdowns, $currentStart, $now, $resolvedGranularity),
            'table_rows' => $assetTable['rows'],
            'table_meta' => $assetTable['meta'],
        ];
    }

    /**
     * Sum scheduled plant operating hours once per distinct plant (not multiplied by asset count).
     *
     * @param  Collection<int, AssetItem>  $assets
     * @param  array<int, array{hours: float, source: string}>  $plantHours
     */
    private function sumScheduledHoursByPlant(Collection $assets, array $plantHours): float
    {
        $plantIds = $assets->pluck('plant_id')->filter()->unique();

        if ($plantIds->isEmpty()) {
            return round((float) collect($plantHours)->sum('hours'), 1);
        }

        return round(
            (float) $plantIds->sum(
                fn ($plantId) => (float) ($plantHours[(int) $plantId]['hours'] ?? 0)
            ),
            1,
        );
    }

    /**
     * @param  array<int, array{hours: float, source: string}>  $plantHours
     */
    private function resolveSource(array $plantHours): string
    {
        $sources = array_unique(array_column($plantHours, 'source'));
        if (in_array('shift_roster', $sources, true)) {
            return 'shift_roster';
        }
        if (in_array('shift_templates', $sources, true)) {
            return 'shift_templates';
        }

        return 'calendar_24h';
    }

    /**
     * @param  Collection<int, AssetItem>  $assets
     * @param  Collection<int, WorkOrder>  $breakdowns
     * @return array{rows: list<array<string, mixed>>, meta: array<string, int|null>}
     */
    private function buildAssetTable(
        Collection $assets,
        Collection $breakdowns,
        array $plantHours,
        int $days,
        CarbonInterface $asOf,
        ?string $search,
        string $ratingFilter,
        int $page,
        int $perPage,
    ): array {
        $byAsset = $breakdowns->groupBy('asset_item_id');

        $allRows = $assets
            ->map(function (AssetItem $asset) use ($byAsset, $plantHours, $days, $asOf): array {
                $assetBreakdowns = $byAsset->get($asset->id, collect());
                $scheduled = (float) ($plantHours[(int) $asset->plant_id]['hours'] ?? ($days * 24));
                $stats = $this->computeMtbfWithScheduled($scheduled, $assetBreakdowns, $asOf);
                $plantThreshold = $this->thresholdService->forPlant((int) $asset->plant_id);
                $scaled = $this->thresholdService->scaleMtbfThresholds($plantThreshold, $scheduled);

                return [
                    'asset_id' => $asset->id,
                    'name' => $asset->name,
                    'serial_number' => $asset->serial_number,
                    'reliability_rating' => $this->thresholdService->rateMtbf($stats['mtbf_hours'], $scaled),
                    ...$stats,
                ];
            })
            ->sortBy('mtbf_hours')
            ->values();

        $unfilteredTotal = $allRows->count();
        $needle = trim((string) $search);

        $filtered = $allRows
            ->when($needle !== '', fn (Collection $rows) => $rows->filter(
                fn (array $row) => str_contains(mb_strtolower($row['name']), mb_strtolower($needle))
                    || ($row['serial_number'] && str_contains(mb_strtolower($row['serial_number']), mb_strtolower($needle)))
            ))
            ->when($ratingFilter !== '' && $ratingFilter !== 'all', fn (Collection $rows) => $rows->where('reliability_rating', $ratingFilter))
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

    private function breakdownsQuery(
        ?int $assetId,
        ?int $plantId,
        CarbonInterface $from,
        CarbonInterface $to,
    ): Builder {
        return WorkOrder::query()
            ->where('type', 'Corrective_Breakdown')
            ->where('requires_downtime', true)
            ->where('status', '!=', WorkOrder::STATUS_REJECTED)
            ->when($assetId, fn (Builder $q) => $q->where('asset_item_id', $assetId))
            ->when($plantId, fn (Builder $q) => $q->where('plant_id', $plantId))
            ->where(function (Builder $q) use ($from, $to): void {
                $q->whereBetween('downtime_start_at', [$from, $to])
                    ->orWhere(function (Builder $fallback) use ($from, $to): void {
                        $fallback->whereNull('downtime_start_at')
                            ->whereBetween('created_at', [$from, $to]);
                    });
            });
    }

    private function downtimeMinutes(WorkOrder $order, CarbonInterface $asOf): int
    {
        if ($order->mttr_minutes !== null) {
            return max(0, (int) $order->mttr_minutes);
        }

        $record = $order->downtimeRecord;
        if ($record) {
            if ($record->total_downtime_minutes !== null) {
                return max(0, (int) $record->total_downtime_minutes);
            }
            if ($record->started_at) {
                $end = $record->ended_at ? Carbon::parse($record->ended_at) : $asOf;

                return max(0, (int) round(Carbon::parse($record->started_at)->diffInMinutes($end)));
            }
        }

        if ($order->downtime_start_at) {
            $end = $order->downtime_end_at ? Carbon::parse($order->downtime_end_at) : $asOf;

            return max(0, (int) round(Carbon::parse($order->downtime_start_at)->diffInMinutes($end)));
        }

        return 0;
    }

    /**
     * @param  Collection<int, WorkOrder>  $breakdowns
     * @return array{failure_count: int, downtime_hours: float, operating_hours: float, mtbf_hours: float}
     */
    private function computeMtbf(
        int $assetCount,
        int $days,
        Collection $breakdowns,
        CarbonInterface $asOf,
    ): array {
        return $this->computeMtbfWithScheduled(max(0, $assetCount) * $days * 24, $breakdowns, $asOf);
    }

    /**
     * @param  Collection<int, WorkOrder>  $breakdowns
     * @return array{failure_count: int, downtime_hours: float, operating_hours: float, mtbf_hours: float}
     */
    private function computeMtbfWithScheduled(
        float $totalScheduledHours,
        Collection $breakdowns,
        CarbonInterface $asOf,
    ): array {
        $downtimeMinutes = (int) $breakdowns->sum(fn (WorkOrder $order) => $this->downtimeMinutes($order, $asOf));
        $downtimeHours = round($downtimeMinutes / 60, 2);
        $operatingHours = max(0.0, round($totalScheduledHours - $downtimeHours, 1));
        $failureCount = $breakdowns->count();

        $mtbfHours = $failureCount > 0
            ? round($operatingHours / $failureCount, 1)
            : $operatingHours;

        return [
            'failure_count' => $failureCount,
            'downtime_hours' => $downtimeHours,
            'operating_hours' => $operatingHours,
            'mtbf_hours' => $mtbfHours,
        ];
    }

    private function ratingFor(float $mtbfHours): string
    {
        if ($mtbfHours >= 500) {
            return 'EXCELLENT';
        }
        if ($mtbfHours >= 200) {
            return 'GOOD';
        }

        return 'POOR_RELIABILITY';
    }

    /**
     * @param  Collection<int, AssetItem>  $assets
     * @param  Collection<int, WorkOrder>  $breakdowns
     * @return list<array<string, mixed>>
     */
    private function leastReliableAssets(
        Collection $assets,
        Collection $breakdowns,
        array $plantHours,
        int $days,
        CarbonInterface $asOf,
    ): array {
        $byAsset = $breakdowns->groupBy('asset_item_id');

        return $assets
            ->filter(fn (AssetItem $asset) => $byAsset->has($asset->id))
            ->map(function (AssetItem $asset) use ($byAsset, $plantHours, $days, $asOf): array {
                $assetBreakdowns = $byAsset->get($asset->id, collect());
                $scheduled = (float) ($plantHours[(int) $asset->plant_id]['hours'] ?? ($days * 24));
                $stats = $this->computeMtbfWithScheduled($scheduled, $assetBreakdowns, $asOf);
                $plantThreshold = $this->thresholdService->forPlant((int) $asset->plant_id);
                $scaled = $this->thresholdService->scaleMtbfThresholds($plantThreshold, $scheduled);

                return [
                    'asset_id' => $asset->id,
                    'name' => $asset->name,
                    'serial_number' => $asset->serial_number,
                    'reliability_rating' => $this->thresholdService->rateMtbf($stats['mtbf_hours'], $scaled),
                    ...$stats,
                ];
            })
            ->sortBy('mtbf_hours')
            ->take(10)
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, AssetItem>  $assets
     * @param  Collection<int, WorkOrder>  $breakdowns
     * @param  array<int, array{hours: float, source: string}>  $plantHours
     * @return list<array<string, mixed>>
     */
    private function groupByCategory(
        Collection $assets,
        Collection $breakdowns,
        array $plantHours,
        int $days,
        CarbonInterface $asOf,
    ): array {
        $assetCategoryMap = $assets->pluck('asset_category_id', 'id');

        return $assets
            ->groupBy(fn (AssetItem $asset) => $asset->asset_category_id ?? 'uncategorized')
            ->map(function (Collection $categoryAssets, $key) use ($breakdowns, $assetCategoryMap, $plantHours, $days, $asOf): array {
                $category = $categoryAssets->first()?->category;
                $catBreakdowns = $breakdowns->filter(
                    fn (WorkOrder $order) => ($assetCategoryMap->get($order->asset_item_id) ?? 'uncategorized') === $key
                );
                $scheduled = (float) $categoryAssets
                    ->pluck('plant_id')
                    ->filter()
                    ->unique()
                    ->sum(fn ($plantId) => (float) ($plantHours[(int) $plantId]['hours'] ?? ($days * 24)));
                $stats = $this->computeMtbfWithScheduled($scheduled, $catBreakdowns, $asOf);
                $firstPlantId = $categoryAssets->pluck('plant_id')->filter()->first();
                $catThreshold = $this->thresholdService->forPlant($firstPlantId ? (int) $firstPlantId : null);
                $scaled = $this->thresholdService->scaleMtbfThresholds($catThreshold, $scheduled);

                return [
                    'category_id' => $key === 'uncategorized' ? null : (int) $key,
                    'name' => $category?->name ?? 'Uncategorized',
                    'asset_count' => $categoryAssets->count(),
                    'reliability_rating' => $this->thresholdService->rateMtbf($stats['mtbf_hours'], $scaled),
                    ...$stats,
                ];
            })
            ->sortBy('mtbf_hours')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, AssetItem>  $assets
     * @param  Collection<int, WorkOrder>  $breakdowns
     * @param  array<int, array{hours: float, source: string}>  $plantHours
     * @return list<array<string, mixed>>
     */
    private function groupByPlant(
        Collection $assets,
        Collection $breakdowns,
        array $plantHours,
        int $days,
        CarbonInterface $asOf,
    ): array {
        return $assets
            ->groupBy('plant_id')
            ->map(function (Collection $plantAssets, $plantId) use ($breakdowns, $plantHours, $days, $asOf): array {
                $plant = $plantAssets->first()?->plant;
                $plantBreakdowns = $breakdowns->where('plant_id', (int) $plantId);
                $plantHoursTotal = (float) ($plantHours[(int) $plantId]['hours'] ?? ($days * 24));
                $stats = $this->computeMtbfWithScheduled($plantHoursTotal, $plantBreakdowns, $asOf);
                $plantThreshold = $this->thresholdService->forPlant((int) $plantId);
                $scaled = $this->thresholdService->scaleMtbfThresholds($plantThreshold, $plantHoursTotal);

                return [
                    'plant_id' => (int) $plantId,
                    'name' => $plant?->plant_name ?? "Plant #{$plantId}",
                    'code' => $plant?->code,
                    'asset_count' => $plantAssets->count(),
                    'reliability_rating' => $this->thresholdService->rateMtbf($stats['mtbf_hours'], $scaled),
                    ...$stats,
                ];
            })
            ->sortBy('mtbf_hours')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, AssetItem>  $assets
     * @param  Collection<int, WorkOrder>  $breakdowns
     * @return list<array<string, mixed>>
     */
    private function buildTrend(
        Collection $assets,
        Collection $breakdowns,
        CarbonInterface $start,
        CarbonInterface $end,
        string $granularity,
    ): array {
        $buckets = [];
        $cursor = $start->copy();
        $plantIds = $assets->pluck('plant_id')->filter()->unique()->values()->all();
        $bucketDays = match ($granularity) {
            'daily' => 1,
            'monthly' => 30,
            default => 7,
        };

        while ($cursor->lte($end)) {
            [$key, $label] = $this->bucketKeyAndLabel($cursor, $granularity);
            if (! isset($buckets[$key])) {
                $bucketEnd = match ($granularity) {
                    'daily' => $cursor->copy()->endOfDay(),
                    'monthly' => $cursor->copy()->endOfMonth(),
                    default => $cursor->copy()->endOfWeek(),
                };
                if ($bucketEnd->gt($end)) {
                    $bucketEnd = $end->copy();
                }

                $buckets[$key] = [
                    'period_key' => $key,
                    'label' => $label,
                    'start' => $cursor->copy()->startOfDay(),
                    'end' => $bucketEnd,
                    'orders' => collect(),
                ];
            }

            $cursor = match ($granularity) {
                'daily' => $cursor->addDay(),
                'monthly' => $cursor->addMonthNoOverflow()->startOfMonth(),
                default => $cursor->addWeek()->startOfWeek(),
            };
        }

        foreach ($breakdowns as $order) {
            $occurredAt = $order->downtime_start_at ?? $order->created_at ?? Carbon::now();
            [$key, $label] = $this->bucketKeyAndLabel(Carbon::parse($occurredAt), $granularity);
            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'period_key' => $key,
                    'label' => $label,
                    'start' => Carbon::parse($occurredAt)->startOfDay(),
                    'end' => Carbon::parse($occurredAt)->endOfDay(),
                    'orders' => collect(),
                ];
            }
            $buckets[$key]['orders']->push($order);
        }

        ksort($buckets);

        return collect($buckets)
            ->map(function (array $bucket) use ($assets, $plantIds, $bucketDays, $end): array {
                $bucketPlantHours = $this->operatingHoursService->scheduledHoursByPlant(
                    $plantIds,
                    $bucket['start'],
                    $bucket['end'],
                    $bucketDays,
                );
                $scheduled = $this->sumScheduledHoursByPlant($assets, $bucketPlantHours);
                $stats = $this->computeMtbfWithScheduled($scheduled, $bucket['orders'], $end);

                return [
                    'period_key' => $bucket['period_key'],
                    'label' => $bucket['label'],
                    'failure_count' => $stats['failure_count'],
                    'mtbf_hours' => $stats['mtbf_hours'],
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

