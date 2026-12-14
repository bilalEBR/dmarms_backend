<?php

namespace App\Modules\Analytics\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Analytics\Services\DowntimeAnalyticsService;
use App\Modules\Analytics\Services\MaintenanceCostAnalyticsService;
use App\Modules\Analytics\Services\MtbfAnalyticsService;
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
        private readonly MtbfAnalyticsService $mtbfService,
        private readonly MaintenanceCostAnalyticsService $costService,
        private readonly DowntimeAnalyticsService $downtimeService,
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
            'search' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $data = $this->mttrService->summary(
            actor: $request->user(),
            assetId: $assetId,
            plantId: isset($validated['plant_id']) ? (int) $validated['plant_id'] : null,
            days: (int) ($validated['days'] ?? 30),
            granularity: $validated['granularity'] ?? null,
            dateFrom: $validated['date_from'] ?? null,
            dateTo: $validated['date_to'] ?? null,
            search: $validated['search'] ?? null,
            page: (int) ($validated['page'] ?? 1),
            perPage: (int) ($validated['per_page'] ?? 10),
        );

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    /**
     * 📊 MTBF (Mean Time Between Failures) Calculation (SRS FR-57)
     * Formula: (Total Operating Hours - Unplanned Downtime Hours) / Number of Breakdowns
     */
    public function mtbf(Request $request, ?int $assetId = null): JsonResponse
    {
        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'plant_id' => ['nullable', 'integer'],
            'granularity' => ['nullable', 'in:daily,weekly,monthly'],
            'date_from' => ['nullable', 'date', 'required_with:date_to'],
            'date_to' => ['nullable', 'date', 'required_with:date_from', 'after_or_equal:date_from'],
            'search' => ['nullable', 'string', 'max:120'],
            'rating_filter' => ['nullable', 'in:all,EXCELLENT,GOOD,POOR_RELIABILITY'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $data = $this->mtbfService->summary(
            actor: $request->user(),
            assetId: $assetId,
            plantId: isset($validated['plant_id']) ? (int) $validated['plant_id'] : null,
            days: (int) ($validated['days'] ?? 30),
            granularity: $validated['granularity'] ?? null,
            dateFrom: $validated['date_from'] ?? null,
            dateTo: $validated['date_to'] ?? null,
            search: $validated['search'] ?? null,
            ratingFilter: $validated['rating_filter'] ?? 'all',
            page: (int) ($validated['page'] ?? 1),
            perPage: (int) ($validated['per_page'] ?? 10),
        );

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    /**
     * 💰 Maintenance Cost per Asset ("Repair vs. Replace" Analysis) (SRS FR-59)
     */
    public function assetCost(Request $request, ?int $assetId = null): JsonResponse
    {
        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'plant_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date', 'required_with:date_to'],
            'date_to' => ['nullable', 'date', 'required_with:date_from', 'after_or_equal:date_from'],
            'search' => ['nullable', 'string', 'max:120'],
            'watchlist_status' => ['nullable', 'in:all,REPLACE_RECOMMENDED,WATCHLIST,MAINTAIN,NO_PURCHASE_COST'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $data = $this->costService->summary(
            actor: $request->user(),
            assetId: $assetId,
            plantId: isset($validated['plant_id']) ? (int) $validated['plant_id'] : null,
            days: (int) ($validated['days'] ?? 30),
            dateFrom: $validated['date_from'] ?? null,
            dateTo: $validated['date_to'] ?? null,
            search: $validated['search'] ?? null,
            watchlistStatus: $validated['watchlist_status'] ?? 'all',
            page: (int) ($validated['page'] ?? 1),
            perPage: (int) ($validated['per_page'] ?? 10),
        );

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    /**
     * ⚡ Downtime Cause Analysis (Machine Faults vs Utility Power Outages) (SRS FR-60)
     */
    public function downtimeAnalysis(Request $request, ?int $plantId = null): JsonResponse
    {
        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'plant_id' => ['nullable', 'integer'],
            'granularity' => ['nullable', 'in:daily,weekly,monthly'],
            'date_from' => ['nullable', 'date', 'required_with:date_to'],
            'date_to' => ['nullable', 'date', 'required_with:date_from', 'after_or_equal:date_from'],
            'search' => ['nullable', 'string', 'max:120'],
            'priority_filter' => ['nullable', 'in:all,Critical,High,Medium,Low'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $data = $this->downtimeService->summary(
            actor: $request->user(),
            plantId: $plantId ?? (isset($validated['plant_id']) ? (int) $validated['plant_id'] : null),
            days: (int) ($validated['days'] ?? 30),
            granularity: $validated['granularity'] ?? null,
            dateFrom: $validated['date_from'] ?? null,
            dateTo: $validated['date_to'] ?? null,
            search: $validated['search'] ?? null,
            priorityFilter: $validated['priority_filter'] ?? 'all',
            page: (int) ($validated['page'] ?? 1),
            perPage: (int) ($validated['per_page'] ?? 10),
        );

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }
}