<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Analytics\Controllers\AnalyticsController;

// 🔒 All Analytics & Financial Reports require authentication
Route::middleware('auth:sanctum')->group(function () {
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
