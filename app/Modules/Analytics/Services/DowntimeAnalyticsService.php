<?php

namespace App\Modules\Analytics\Services;

use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\PlantOperatingHoursService;
use App\Modules\Maintenance\Models\DowntimeRecord;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class DowntimeAnalyticsService
{
    public function __construct(
        private readonly PlantOperatingHoursService $operatingHoursService,
        private readonly AnalyticsThresholdService $thresholdService,
    ) {}
    /**
     * Build Downtime Analysis: KPIs, Availability %, Pareto, Stacked Timeline,
     * Inter-Plant comparison, and paginated Live Breakdown Feed.
     *
     * @return array<string, mixed>
     */
    public function summary(
        ?User $actor = null,
        ?int $plantId = null,
        int $days = 30,
        ?string $granularity = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $search = null,
        string $priorityFilter = 'all',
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

        $assetCountsByPlant = AssetItem::query()
            ->when($effectivePlantId, fn (Builder $q) => $q->where('plant_id', $effectivePlantId))
            ->selectRaw('plant_id, COUNT(*) as cnt')
            ->groupBy('plant_id')
            ->pluck('cnt', 'plant_id');

        $assetCount = (int) $assetCountsByPlant->sum();
        $plantIdsForHours = $effectivePlantId
            ? [$effectivePlantId]
            : $assetCountsByPlant->keys()->map(fn ($id) => (int) $id)->all();

        $plantHours = $this->operatingHoursService->scheduledHoursByPlant(
            $plantIdsForHours,
            $currentStart,
            $now,
            $effectiveDays,
        );
        $hoursSource = $this->resolveSource($plantHours);

        $currentRecords = $this->recordsQuery($effectivePlantId, $currentStart, $now)
            ->with([
                'plant:id,plant_name,code',
                'assetItem:id,name,serial_number',
                'workOrder:id,priority,fault_category_id,assigned_tech_id',
                'workOrder.faultCategory:id,name',
            ])
            ->get();

        $previousRecords = $this->recordsQuery($effectivePlantId, $previousStart, $currentStart)->get();

        $currentStats = $this->aggregateRecords($currentRecords, $now);
        $previousStats = $this->aggregateRecords($previousRecords, $currentStart);

        $changePercent = null;
        if ($currentStats['total_hours'] > 0 && $previousStats['total_hours'] > 0) {
            $changePercent = round(
                (($currentStats['total_hours'] - $previousStats['total_hours']) / $previousStats['total_hours']) * 100,
                1
            );
        }

        if ($effectivePlantId && isset($plantHours[$effectivePlantId])) {
            $scheduledHours = round((float) $plantHours[$effectivePlantId]['hours'], 1);
        } elseif (! empty($plantHours)) {
            $scheduledHours = round((float) collect($plantHours)->sum('hours'), 1);
        } else {
            $scheduledHours = $effectiveDays * 24;
        }

        $availabilityPercent = $scheduledHours > 0
            ? round(max(0.0, (($scheduledHours - $currentStats['total_hours']) / $scheduledHours) * 100), 1)
            : 100.0;
        $downtimePercent = round(max(0.0, 100.0 - $availabilityPercent), 1);

        $resolvedGranularity = $granularity ?? ($effectiveDays <= 14 ? 'daily' : ($effectiveDays <= 90 ? 'weekly' : 'monthly'));

        // Live Breakdown Feed: all currently open downtime records (ended_at is null)
        $openRecords = DowntimeRecord::query()
            ->whereNull('ended_at')
            ->when($effectivePlantId, fn (Builder $q) => $q->where('plant_id', $effectivePlantId))
            ->with([
                'assetItem:id,name,serial_number',
                'workOrder:id,work_order_number,priority,assigned_tech_id',
                'workOrder.assignedTech:id,name',
            ])
            ->orderBy('started_at')
            ->get();

        $liveFeed = $this->buildLiveFeed($openRecords, $now, $search, $priorityFilter, $page, $perPage);
        $threshold = $this->thresholdService->forPlant($effectivePlantId);

        return [
            'plant_id' => $effectivePlantId,
            'days' => $effectiveDays,
            'date_from' => $currentStart->toDateString(),
            'date_to' => $now->toDateString(),
            'granularity' => $resolvedGranularity,
            'asset_count' => $assetCount,
            'scheduled_hours' => $scheduledHours,
            'operating_hours_source' => $hoursSource,
            'rating' => $this->thresholdService->rateAvailability($availabilityPercent, $threshold),
            'thresholds' => [
                'healthy_percent' => $threshold['availability_healthy_percent'],
                'moderate_percent' => $threshold['availability_moderate_percent'],
            ],
            'total_downtime_hours' => $currentStats['total_hours'],
            'breakdown_hours' => $currentStats['breakdown_hours'],
            'utility_other_hours' => $currentStats['utility_other_hours'],
            'planned_hours' => $currentStats['planned_hours'],
            'incident_count' => $currentStats['incident_count'],
            'availability_percent' => $availabilityPercent,
            'downtime_percent' => $downtimePercent,
            'previous_downtime_hours' => $previousStats['total_hours'] > 0 ? $previousStats['total_hours'] : null,
            'change_percent' => $changePercent,
            'pareto' => $this->buildPareto($currentRecords, $now),
            'timeline' => $this->buildTimeline($currentRecords, $currentStart, $now, $resolvedGranularity),
            'by_plant' => $isCompanyScope ? $this->groupByPlant($currentRecords, $effectiveDays, $now, $plantHours) : [],
            'live_feed' => $liveFeed['rows'],
            'live_meta' => $liveFeed['meta'],
        ];
    }

    private function recordsQuery(
        ?int $plantId,
        CarbonInterface $from,
        CarbonInterface $to,
    ): Builder {
        return DowntimeRecord::query()
            ->when($plantId, fn (Builder $q) => $q->where('plant_id', $plantId))
            ->whereBetween('started_at', [$from, $to]);
    }

    private function recordMinutes(DowntimeRecord $record, CarbonInterface $asOf): int
    {
        if ($record->ended_at !== null && $record->total_downtime_minutes !== null) {
            return max(0, (int) $record->total_downtime_minutes);
        }

        if ($record->started_at) {
            $end = $record->ended_at ? Carbon::parse($record->ended_at) : $asOf;

            return max(0, (int) round(Carbon::parse($record->started_at)->diffInMinutes($end)));
        }

        return 0;
    }

    /**
     * @param  Collection<int, DowntimeRecord>  $records
     * @return array{total_hours: float, breakdown_hours: float, utility_other_hours: float, planned_hours: float, incident_count: int}
     */
    private function aggregateRecords(Collection $records, CarbonInterface $asOf): array
    {
        $breakdownMins = 0;
        $plannedMins = 0;
        $utilityOtherMins = 0;

        foreach ($records as $record) {
            $mins = $this->recordMinutes($record, $asOf);
            if ($record->downtime_category === DowntimeRecord::CATEGORY_BREAKDOWN) {
                $breakdownMins += $mins;
            } elseif ($record->downtime_category === DowntimeRecord::CATEGORY_PLANNED) {
                $plannedMins += $mins;
            } else {
                $utilityOtherMins += $mins;
            }
        }

        $totalMins = $breakdownMins + $plannedMins + $utilityOtherMins;

        return [
            'total_hours' => round($totalMins / 60, 1),
            'breakdown_hours' => round($breakdownMins / 60, 1),
            'utility_other_hours' => round($utilityOtherMins / 60, 1),
            'planned_hours' => round($plannedMins / 60, 1),
            'incident_count' => $records->count(),
        ];
    }

    private function causeLabel(DowntimeRecord $record): string
    {
        if ($record->downtime_category === DowntimeRecord::CATEGORY_BREAKDOWN && $record->workOrder?->faultCategory) {
            return $record->workOrder->faultCategory->name;
        }

        if ($record->downtime_category === DowntimeRecord::CATEGORY_UTILITY && $record->utility_type) {
            return str_replace('_', ' ', $record->utility_type);
        }

        return match ($record->downtime_category) {
            DowntimeRecord::CATEGORY_BREAKDOWN => 'Machine Breakdown',
            DowntimeRecord::CATEGORY_UTILITY => 'Utility Outage',
            DowntimeRecord::CATEGORY_PLANNED => 'Planned Maintenance',
            DowntimeRecord::CATEGORY_OPERATIONAL => 'Operational Delay',
            DowntimeRecord::CATEGORY_PRODUCTION_STARTUP => 'Production Startup',
            DowntimeRecord::CATEGORY_QUALITY => 'Quality Issue',
            DowntimeRecord::CATEGORY_AUTONOMOUS_PROACTIVE => 'Autonomous / Proactive',
            default => str_replace('_', ' ', (string) $record->downtime_category),
        };
    }

    /**
     * @param  Collection<int, DowntimeRecord>  $records
     * @return list<array<string, mixed>>
     */
    private function buildPareto(Collection $records, CarbonInterface $asOf): array
    {
        $grouped = $records
            ->groupBy(fn (DowntimeRecord $record) => $this->causeLabel($record))
            ->map(function (Collection $group, string $cause) use ($asOf): array {
                $minutes = (int) $group->sum(fn (DowntimeRecord $r) => $this->recordMinutes($r, $asOf));

                return [
                    'cause' => $cause,
                    'downtime_hours' => round($minutes / 60, 1),
                    'incident_count' => $group->count(),
                ];
            })
            ->filter(fn (array $row) => $row['downtime_hours'] > 0)
            ->sortByDesc('downtime_hours')
            ->take(10)
            ->values();

        $totalHours = (float) $grouped->sum('downtime_hours');
        $running = 0.0;

        return $grouped
            ->map(function (array $row) use (&$running, $totalHours): array {
                $running += $row['downtime_hours'];
                $cumPercent = $totalHours > 0 ? round(($running / $totalHours) * 100, 1) : 0.0;

                return [
                    ...$row,
                    'cumulative_percent' => min(100.0, $cumPercent),
                ];
            })
            ->all();
    }

    /**
     * @param  Collection<int, DowntimeRecord>  $records
     * @return list<array<string, mixed>>
     */
    private function buildTimeline(
        Collection $records,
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
                    'records' => collect(),
                ];
            }

            $cursor = match ($granularity) {
                'daily' => $cursor->addDay(),
                'monthly' => $cursor->addMonthNoOverflow()->startOfMonth(),
                default => $cursor->addWeek()->startOfWeek(),
            };
        }

        foreach ($records as $record) {
            $at = $record->started_at ?? Carbon::now();
            [$key, $label] = $this->bucketKeyAndLabel(Carbon::parse($at), $granularity);
            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'period_key' => $key,
                    'label' => $label,
                    'records' => collect(),
                ];
            }
            $buckets[$key]['records']->push($record);
        }

        ksort($buckets);

        return collect($buckets)
            ->map(function (array $bucket) use ($end): array {
                $stats = $this->aggregateRecords($bucket['records'], $end);

                return [
                    'period_key' => $bucket['period_key'],
                    'label' => $bucket['label'],
                    'breakdown_hours' => $stats['breakdown_hours'],
                    'utility_other_hours' => $stats['utility_other_hours'],
                    'planned_hours' => $stats['planned_hours'],
                    'total_hours' => $stats['total_hours'],
                ];
            })
            ->values()
            ->all();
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
     * @param  Collection<int, DowntimeRecord>  $records
     * @param  array<int, array{hours: float, source: string}>  $plantHours
     * @return list<array<string, mixed>>
     */
    private function groupByPlant(Collection $records, int $days, CarbonInterface $asOf, array $plantHours = []): array
    {
        return $records
            ->groupBy('plant_id')
            ->map(function (Collection $group, $plantId) use ($days, $asOf, $plantHours): array {
                $plant = $group->first()?->plant;
                $stats = $this->aggregateRecords($group, $asOf);
                $scheduled = max(1.0, (float) ($plantHours[(int) $plantId]['hours'] ?? ($days * 24)));
                $availability = round(max(0.0, (($scheduled - $stats['total_hours']) / $scheduled) * 100), 1);

                return [
                    'plant_id' => (int) $plantId,
                    'name' => $plant?->plant_name ?? "Plant #{$plantId}",
                    'code' => $plant?->code,
                    'availability_percent' => $availability,
                    ...$stats,
                ];
            })
            ->sortByDesc('total_hours')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, DowntimeRecord>  $openRecords
     * @return array{rows: list<array<string, mixed>>, meta: array<string, int|null>}
     */
    private function buildLiveFeed(
        Collection $openRecords,
        CarbonInterface $now,
        ?string $search,
        string $priorityFilter,
        int $page,
        int $perPage,
    ): array {
        $allRows = $openRecords
            ->map(function (DowntimeRecord $record) use ($now): array {
                $elapsedMinutes = $this->recordMinutes($record, $now);

                return [
                    'id' => $record->id,
                    'asset_id' => $record->asset_item_id,
                    'asset_name' => $record->assetItem?->name ?? 'Plant-Wide Event',
                    'serial_number' => $record->assetItem?->serial_number,
                    'work_order_number' => $record->workOrder?->work_order_number,
                    'severity' => $record->workOrder?->priority ?? 'Medium',
                    'assigned_tech_name' => $record->workOrder?->assignedTech?->name ?? 'Unassigned',
                    'cause' => $this->causeLabel($record),
                    'started_at' => $record->started_at?->toIso8601String(),
                    'elapsed_minutes' => $elapsedMinutes,
                ];
            })
            ->sortByDesc('elapsed_minutes')
            ->values();

        $unfilteredTotal = $allRows->count();
        $needle = trim((string) $search);

        $filtered = $allRows
            ->when($needle !== '', fn (Collection $rows) => $rows->filter(
                fn (array $row) => str_contains(mb_strtolower($row['asset_name']), mb_strtolower($needle))
                    || ($row['serial_number'] && str_contains(mb_strtolower($row['serial_number']), mb_strtolower($needle)))
                    || str_contains(mb_strtolower($row['assigned_tech_name']), mb_strtolower($needle))
                    || str_contains(mb_strtolower($row['cause']), mb_strtolower($needle))
            ))
            ->when($priorityFilter !== '' && $priorityFilter !== 'all', fn (Collection $rows) => $rows->where('severity', $priorityFilter))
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

