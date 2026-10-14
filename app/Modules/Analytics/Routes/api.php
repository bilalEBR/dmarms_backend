<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Analytics\Controllers\AnalyticsController;

// 🔒 All Analytics & Financial Reports require authentication
Route::middleware('auth:sanctum')->group(function () {
    Route::middleware('permission:reports.view')->group(function () {
        Route::get('/mttr/{assetId?}', [AnalyticsController::class, 'mttr']);
        Route::get('/mtbf/{assetId}', [AnalyticsController::class, 'mtbf']);
        Route::get('/asset-cost/{assetId}', [AnalyticsController::class, 'assetCost']);
        Route::get('/downtime-analysis/{plantId?}', [AnalyticsController::class, 'downtimeAnalysis']);
    });
});