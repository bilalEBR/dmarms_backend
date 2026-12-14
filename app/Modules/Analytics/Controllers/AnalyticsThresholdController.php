<?php

namespace App\Modules\Analytics\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Analytics\Services\AnalyticsThresholdService;
use App\Modules\Organization\Models\Plant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnalyticsThresholdController extends Controller
{
    public function __construct(
        private readonly AnalyticsThresholdService $thresholdService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->thresholdService->listForActor($request->user()),
        ]);
    }

    public function update(Request $request, int $plantId): JsonResponse
    {
        if (! $this->thresholdService->canEdit($request->user())) {
            abort(403, 'Only Company Managers can modify plant analytics thresholds.');
        }

        $plant = Plant::findOrFail($plantId);

        $validated = $request->validate([
            'baseline_hours' => ['required', 'integer', 'min:1', 'max:8760'],
            'mtbf_healthy_hours' => ['required', 'numeric', 'min:0', 'gt:mtbf_moderate_hours'],
            'mtbf_moderate_hours' => ['required', 'numeric', 'min:0'],
            'mttr_healthy_minutes' => ['required', 'integer', 'min:1', 'lte:mttr_moderate_minutes'],
            'mttr_moderate_minutes' => ['required', 'integer', 'min:1'],
            'availability_healthy_percent' => ['required', 'numeric', 'min:0', 'max:100', 'gt:availability_moderate_percent'],
            'availability_moderate_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'cost_healthy_etb' => ['required', 'numeric', 'min:0', 'lte:cost_moderate_etb'],
            'cost_moderate_etb' => ['required', 'numeric', 'min:0'],
            'cost_watchlist_percent' => ['required', 'numeric', 'min:0', 'max:100', 'lt:cost_replace_percent'],
            'cost_replace_percent' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $updated = $this->thresholdService->upsertForPlant($plant, $request->user(), $validated);

        return response()->json([
            'status' => 'success',
            'data' => $updated,
        ]);
    }
}

