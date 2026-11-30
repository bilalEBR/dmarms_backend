<?php

namespace App\Modules\Analytics\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Analytics\Services\MttrAnalyticsService;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Maintenance\Models\DowntimeRecord;
use App\Modules\Maintenance\Models\WorkOrderSparePart;
use App\Modules\Maintenance\Models\RepairLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Carbon\Carbon;

class AnalyticsController extends Controller
{
    public function __construct(
        private readonly MttrAnalyticsService $mttrService,
    ) {}

    /**
     * 📊 MTTR (Mean Time To Repair) Calculation (SRS FR-58)
     * Formula: Total Repair / Breakdown Downtime / Total Number of Completed Repairs
     */
    public function mttr(Request $request, ?int $assetId = null): JsonResponse
    {
        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'plant_id' => ['nullable', 'integer'],
            'granularity' => ['nullable', 'in:daily,weekly,monthly'],
            'date_from' => ['nullable', 'date', 'required_with:date_to'],
            'date_to' => ['nullable', 'date', 'required_with:date_from', 'after_or_equal:date_from'],
        ]);

        $data = $this->mttrService->summary(
            actor: $request->user(),
            assetId: $assetId,
            plantId: isset($validated['plant_id']) ? (int) $validated['plant_id'] : null,
            days: (int) ($validated['days'] ?? 30),
            granularity: $validated['granularity'] ?? null,
            dateFrom: $validated['date_from'] ?? null,
            dateTo: $validated['date_to'] ?? null,
        );

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    /**
     * 📊 MTBF (Mean Time Between Failures) Calculation (SRS FR-57)
     * Formula: (Total Operating Minutes - Breakdown Downtime) / Total Failures
     * Note: Excludes power grid outages!
     */
    public function mtbf(int $assetId, Request $request): JsonResponse
    {
        $asset = AssetItem::findOrFail($assetId);
        $days = $request->query('days', 30); // Default evaluation period: past 30 days
        $totalPeriodMinutes = $days * 24 * 60;

        $downtimeQuery = DowntimeRecord::where('asset_item_id', $assetId)
            ->where('is_unplanned_failure', true)
            ->where('started_at', '>=', Carbon::now()->subDays($days));

        $failureCount = $downtimeQuery->count();
        $breakdownDowntimeMinutes = $downtimeQuery->sum('total_downtime_minutes');

        $operatingMinutes = max(0, $totalPeriodMinutes - $breakdownDowntimeMinutes);
        $mtbfHours = $failureCount > 0 
            ? round(($operatingMinutes / $failureCount) / 60, 2) 
            : round(($totalPeriodMinutes / 60), 2);

        return response()->json([
            'status' => 'success',
            'data' => [
                'asset_id' => $asset->id,
                'asset_name' => $asset->name,
                'evaluation_period_days' => $days,
                'total_unplanned_failures' => $failureCount,
                'operating_hours' => round($operatingMinutes / 60, 2),
                'mtbf_hours' => $mtbfHours,
                'reliability_rating' => $mtbfHours >= 500 ? 'EXCELLENT' : ($mtbfHours >= 200 ? 'GOOD' : 'POOR_RELIABILITY')
            ]
        ]);
    }

    /**
     * 💰 Maintenance Cost per Asset ("Repair vs. Replace" Analysis) (SRS FR-59)
     */
    public function assetCost(int $assetId): JsonResponse
    {
        $asset = AssetItem::findOrFail($assetId);

        // 1. Calculate Spare Parts Cost Consumed
        $sparePartsCost = WorkOrderSparePart::whereHas('workOrder', function ($q) use ($assetId) {
            $q->where('asset_item_id', $assetId);
        })->sum('total_cost');

        // 2. Calculate Technician Labor Cost ($25/hour rate)
        $totalLaborHours = RepairLog::whereHas('workOrder', function ($q) use ($assetId) {
            $q->where('asset_item_id', $assetId);
        })->sum('labor_hours');

        $hourlyLaborRate = 25.00;
        $laborCost = $totalLaborHours * $hourlyLaborRate;
        $totalMaintenanceCost = $sparePartsCost + $laborCost;

        $purchaseCost = $asset->purchase_cost ?? 1.00;
        $costRatio = round(($totalMaintenanceCost / $purchaseCost) * 100, 2);

        return response()->json([
            'status' => 'success',
            'data' => [
                'asset_id' => $asset->id,
                'asset_name' => $asset->name,
                'purchase_cost' => number_format($purchaseCost, 2),
                'spare_parts_cost' => number_format($sparePartsCost, 2),
                'labor_hours_spent' => $totalLaborHours,
                'labor_cost' => number_format($laborCost, 2),
                'total_maintenance_cost' => number_format($totalMaintenanceCost, 2),
                'maintenance_cost_ratio_percentage' => $costRatio . '%',
                'decision_recommendation' => $costRatio >= 50.0 
                    ? 'REPLACE_RECOMMENDED (Maintenance cost exceeds 50% purchase price)' 
                    : 'MAINTAIN (Cost within normal threshold)'
            ]
        ]);
    }

    /**
     * ⚡ Downtime Cause Analysis (Machine Faults vs Utility Power Outages) (SRS FR-60)
     */
    public function downtimeAnalysis(?int $plantId = null): JsonResponse
    {
        $query = DowntimeRecord::query();

        if ($plantId) {
            $query->where('plant_id', $plantId);
        }

        $breakdown = $query->selectRaw('downtime_category, utility_type, SUM(total_downtime_minutes) as total_downtime_minutes, COUNT(*) as incident_count')
            ->groupBy('downtime_category', 'utility_type')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $breakdown
        ]);
    }
}