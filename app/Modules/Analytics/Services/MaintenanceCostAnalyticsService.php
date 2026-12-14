<?php

namespace App\Modules\Analytics\Services;

use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\PlantOperatingHoursService;
use App\Modules\Maintenance\Models\WorkOrderSparePart;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class MaintenanceCostAnalyticsService
{
    public function __construct(
        private readonly PlantOperatingHoursService $operatingHoursService,
        private readonly AnalyticsThresholdService $thresholdService,
    ) {}

    /**
     * Build spare-parts-only maintenance cost analytics and Repair vs. Replace watchlist.
     *
     * @return array<string, mixed>
     */
    public function summary(
        ?User $actor = null,
        ?int $assetId = null,
        ?int $plantId = null,
        int $days = 30,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $search = null,
        string $watchlistStatus = 'all',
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

        $currentParts = $this->partsQuery($assetId, $effectivePlantId, $currentStart, $now)
            ->with([
                'sparePart:id,part_name,unit_cost,is_imported',
                'plant:id,plant_name,code',
                'workOrder:id,asset_item_id,plant_id',
                'workOrder.assetItem:id,name,serial_number,purchase_cost,asset_category_id',
                'workOrder.assetItem.category:id,name',
            ])
            ->get();

        $previousParts = $this->partsQuery($assetId, $effectivePlantId, $previousStart, $currentStart)
            ->with(['sparePart:id,unit_cost,is_imported'])
            ->get();

        $currentStats = $this->aggregateParts($currentParts);
        $previousStats = $this->aggregateParts($previousParts);

        $changePercent = null;
        if ($currentStats['total_cost'] > 0 && $previousStats['total_cost'] > 0) {
            $changePercent = round(
                (($currentStats['total_cost'] - $previousStats['total_cost']) / $previousStats['total_cost']) * 100,
                1
            );
        }

        // Cumulative all-time spare-parts spend per asset for Repair vs. Replace ratio
        $cumulativeParts = $this->partsQuery($assetId, $effectivePlantId, null, null)
            ->with([
                'sparePart:id,unit_cost,is_imported',
                'workOrder:id,asset_item_id',
                'workOrder.assetItem:id,name,serial_number,purchase_cost',
            ])
            ->get();

        $threshold = $this->thresholdService->forPlant($effectivePlantId);
        $plantIds = $effectivePlantId
            ? [$effectivePlantId]
            : AssetItem::query()->distinct()->pluck('plant_id')->filter()->map(fn ($id) => (int) $id)->all();
        $plantHours = $this->operatingHoursService->scheduledHoursByPlant($plantIds, $currentStart, $now, $effectiveDays);
        $scheduledHours = $effectivePlantId && isset($plantHours[$effectivePlantId])
            ? round((float) $plantHours[$effectivePlantId]['hours'], 1)
            : (! empty($plantHours) ? round((float) collect($plantHours)->sum('hours'), 1) : (float) ($effectiveDays * 24));
        $scaledCost = $this->thresholdService->scaleCostThresholds($threshold, $scheduledHours);

        $topAssets = $this->groupByAsset($currentParts);
        $watchlistResult = $this->buildWatchlist(
            $cumulativeParts,
            $search,
            $watchlistStatus,
            $page,
            $perPage,
            (float) $threshold['cost_watchlist_percent'],
            (float) $threshold['cost_replace_percent'],
        );

        return [
            'asset_id' => $assetId,
            'plant_id' => $effectivePlantId,
            'days' => $effectiveDays,
            'date_from' => $currentStart->toDateString(),
            'date_to' => $now->toDateString(),
            'currency' => 'ETB',
            'scheduled_operating_hours' => $scheduledHours,
            'rating' => $this->thresholdService->rateCost($currentStats['total_cost'], $scaledCost),
            'thresholds' => [
                ...$scaledCost,
                'watchlist_percent' => $threshold['cost_watchlist_percent'],
                'replace_percent' => $threshold['cost_replace_percent'],
            ],
            'total_cost' => $currentStats['total_cost'],
            'imported_cost' => $currentStats['imported_cost'],
            'local_cost' => $currentStats['local_cost'],
            'parts_used_count' => $currentStats['parts_used_count'],
            'missing_unit_cost_count' => $currentStats['missing_unit_cost_count'],
            'has_partial_cost_data' => $currentStats['missing_unit_cost_count'] > 0,
            'previous_total_cost' => $previousStats['total_cost'] > 0 ? $previousStats['total_cost'] : null,
            'change_percent' => $changePercent,
            'highest_cost_asset' => $topAssets[0] ?? null,
            'top_assets' => array_slice($topAssets, 0, 10),
            'by_plant' => $isCompanyScope ? $this->groupByPlant($currentParts) : [],
            'by_category' => $this->groupByCategory($currentParts),
            'spend_split' => [
                ['name' => 'Imported Spare Parts', 'value' => $currentStats['imported_cost']],
                ['name' => 'Local Spare Parts', 'value' => $currentStats['local_cost']],
            ],
            'repair_vs_replace_watchlist' => $watchlistResult['rows'],
            'watchlist_meta' => $watchlistResult['meta'],
        ];
    }

    private function partsQuery(
        ?int $assetId,
        ?int $plantId,
        ?CarbonInterface $from,
        ?CarbonInterface $to,
    ): Builder {
        return WorkOrderSparePart::query()
            ->when($plantId, fn (Builder $q) => $q->where('plant_id', $plantId))
            ->when($assetId, fn (Builder $q) => $q->whereHas(
                'workOrder',
                fn (Builder $wo) => $wo->where('asset_item_id', $assetId)
            ))
            ->when($from && $to, fn (Builder $q) => $q->whereBetween('created_at', [$from, $to]));
    }

    /**
     * @return array{cost: float, is_imported: bool, missing_rate: bool}
     */
    private function resolvePartLine(WorkOrderSparePart $part): array
    {
        $qty = max(0, (float) ($part->quantity_used ?? 0));
        $unitCost = $part->unit_cost !== null && (float) $part->unit_cost > 0
            ? (float) $part->unit_cost
            : (float) ($part->sparePart?->unit_cost ?? 0);

        $totalCost = $part->total_cost !== null && (float) $part->total_cost > 0
            ? (float) $part->total_cost
            : round($qty * $unitCost, 2);

        $missingRate = $unitCost <= 0 && $totalCost <= 0;

        return [
            'cost' => round($totalCost, 2),
            'is_imported' => (bool) ($part->sparePart?->is_imported ?? false),
            'missing_rate' => $missingRate,
        ];
    }

    /**
     * @param  Collection<int, WorkOrderSparePart>  $parts
     * @return array{total_cost: float, imported_cost: float, local_cost: float, parts_used_count: int, missing_unit_cost_count: int}
     */
    private function aggregateParts(Collection $parts): array
    {
        $total = 0.0;
        $imported = 0.0;
        $local = 0.0;
        $missing = 0;

        foreach ($parts as $part) {
            $line = $this->resolvePartLine($part);
            $total += $line['cost'];
            if ($line['is_imported']) {
                $imported += $line['cost'];
            } else {
                $local += $line['cost'];
            }
            if ($line['missing_rate']) {
                $missing++;
            }
        }

        return [
            'total_cost' => round($total, 2),
            'imported_cost' => round($imported, 2),
            'local_cost' => round($local, 2),
            'parts_used_count' => $parts->count(),
            'missing_unit_cost_count' => $missing,
        ];
    }

    /**
     * @param  Collection<int, WorkOrderSparePart>  $parts
     * @return list<array<string, mixed>>
     */
    private function groupByAsset(Collection $parts): array
    {
        return $parts
            ->filter(fn (WorkOrderSparePart $p) => $p->workOrder?->assetItem !== null)
            ->groupBy(fn (WorkOrderSparePart $p) => $p->workOrder->asset_item_id)
            ->map(function (Collection $group, $assetId): array {
                $asset = $group->first()->workOrder->assetItem;
                $stats = $this->aggregateParts($group);
                $purchaseCost = (float) ($asset->purchase_cost ?? 0);
                $ratio = $purchaseCost > 0
                    ? round(($stats['total_cost'] / $purchaseCost) * 100, 1)
                    : null;

                return [
                    'asset_id' => (int) $assetId,
                    'name' => $asset->name,
                    'serial_number' => $asset->serial_number,
                    'purchase_cost' => round($purchaseCost, 2),
                    'cost_ratio_percent' => $ratio,
                    ...$stats,
                ];
            })
            ->sortByDesc('total_cost')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, WorkOrderSparePart>  $parts
     * @return list<array<string, mixed>>
     */
    private function groupByPlant(Collection $parts): array
    {
        return $parts
            ->groupBy('plant_id')
            ->map(function (Collection $group, $plantId): array {
                $plant = $group->first()?->plant;
                $stats = $this->aggregateParts($group);

                return [
                    'plant_id' => (int) $plantId,
                    'name' => $plant?->plant_name ?? "Plant #{$plantId}",
                    'code' => $plant?->code,
                    ...$stats,
                ];
            })
            ->sortByDesc('total_cost')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, WorkOrderSparePart>  $parts
     * @return list<array<string, mixed>>
     */
    private function groupByCategory(Collection $parts): array
    {
        return $parts
            ->filter(fn (WorkOrderSparePart $p) => $p->workOrder?->assetItem !== null)
            ->groupBy(fn (WorkOrderSparePart $p) => $p->workOrder->assetItem->asset_category_id ?? 'uncategorized')
            ->map(function (Collection $group, $key): array {
                $category = $group->first()->workOrder->assetItem->category;
                $stats = $this->aggregateParts($group);

                return [
                    'category_id' => $key === 'uncategorized' ? null : (int) $key,
                    'name' => $category?->name ?? 'Uncategorized',
                    ...$stats,
                ];
            })
            ->sortByDesc('total_cost')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, WorkOrderSparePart>  $cumulativeParts
     * @return array{rows: list<array<string, mixed>>, meta: array<string, int|null>}
     */
    private function buildWatchlist(
        Collection $cumulativeParts,
        ?string $search,
        string $statusFilter,
        int $page,
        int $perPage,
        float $watchlistPercent = 50.0,
        float $replacePercent = 70.0,
    ): array {
        $allRows = $cumulativeParts
            ->filter(fn (WorkOrderSparePart $p) => $p->workOrder?->assetItem !== null)
            ->groupBy(fn (WorkOrderSparePart $p) => $p->workOrder->asset_item_id)
            ->map(function (Collection $group, $assetId) use ($watchlistPercent, $replacePercent): array {
                $asset = $group->first()->workOrder->assetItem;
                $stats = $this->aggregateParts($group);
                $purchaseCost = (float) ($asset->purchase_cost ?? 0);
                $ratio = $purchaseCost > 0
                    ? round(($stats['total_cost'] / $purchaseCost) * 100, 1)
                    : null;

                $recommendation = match (true) {
                    $ratio === null => 'NO_PURCHASE_COST',
                    $ratio >= $replacePercent => 'REPLACE_RECOMMENDED',
                    $ratio >= $watchlistPercent => 'WATCHLIST',
                    default => 'MAINTAIN',
                };

                return [
                    'asset_id' => (int) $assetId,
                    'name' => $asset->name,
                    'serial_number' => $asset->serial_number,
                    'purchase_cost' => round($purchaseCost, 2),
                    'cumulative_cost' => $stats['total_cost'],
                    'imported_cost' => $stats['imported_cost'],
                    'local_cost' => $stats['local_cost'],
                    'parts_used_count' => $stats['parts_used_count'],
                    'cost_ratio_percent' => $ratio,
                    'recommendation' => $recommendation,
                ];
            })
            ->sortByDesc(fn (array $row) => $row['cost_ratio_percent'] ?? -1)
            ->values();

        $unfilteredTotal = $allRows->count();
        $needle = trim((string) $search);

        $filtered = $allRows
            ->when($needle !== '', fn (Collection $rows) => $rows->filter(
                fn (array $row) => str_contains(mb_strtolower($row['name']), mb_strtolower($needle))
                    || ($row['serial_number'] && str_contains(mb_strtolower($row['serial_number']), mb_strtolower($needle)))
            ))
            ->when($statusFilter !== '' && $statusFilter !== 'all', fn (Collection $rows) => $rows->where('recommendation', $statusFilter))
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
}

