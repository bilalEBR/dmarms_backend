<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Analytics\Controllers\AnalyticsController;
use App\Modules\Analytics\Controllers\AnalyticsThresholdController;

// 🔒 All Analytics & Financial Reports require authentication and Company/Plant Manager role
Route::middleware(['auth:sanctum', 'role:Company Manager|Plant Manager'])->group(function () {
    // Plant analytics thresholds (viewable by plant/company managers, editable only by Company Managers)
    Route::middleware('permission:analytics.kpi.view|analytics.cost.view')->group(function () {
        Route::get('/thresholds', [AnalyticsThresholdController::class, 'index']);
        Route::put('/thresholds/{plantId}', [AnalyticsThresholdController::class, 'update'])
            ->whereNumber('plantId');
    });
    // Reliability KPIs (MTBF / MTTR / downtime)
    Route::middleware('permission:analytics.kpi.view')->group(function () {
        Route::get('/mttr/{assetId?}', [AnalyticsController::class, 'mttr']);
        Route::get('/mtbf/{assetId?}', [AnalyticsController::class, 'mtbf']);
        Route::get('/downtime-analysis/{plantId?}', [AnalyticsController::class, 'downtimeAnalysis']);
    });

    // Maintenance cost analysis
    Route::get('/asset-cost/{assetId?}', [AnalyticsController::class, 'assetCost'])
        ->middleware('permission:analytics.cost.view');
});
