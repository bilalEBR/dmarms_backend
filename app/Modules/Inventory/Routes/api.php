<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Inventory\Controllers\SparePartController;
use App\Modules\Inventory\Controllers\StockTransactionController;
use App\Modules\Inventory\Controllers\PurchaseRequestController;

// 🔒 All Inventory & Forex operations require authentication
Route::middleware('auth:sanctum')->group(function () {
    // Read
    Route::middleware('permission:inventory.view')->group(function () {
        Route::get('/spare-parts', [SparePartController::class, 'index']);
        Route::get('/transactions', [StockTransactionController::class, 'index']);
        Route::get('/purchase-requests', [PurchaseRequestController::class, 'index']);
    });

    // Write
    Route::post('/spare-parts', [SparePartController::class, 'store'])
        ->middleware('permission:inventory.create');
    Route::post('/transactions', [StockTransactionController::class, 'store'])
        ->middleware('permission:inventory.transact');

    // Forex Risk Alerts (Forecasting)
    Route::get('/forex-alerts', [SparePartController::class, 'forexAlerts'])
        ->middleware('permission:forecasting.view');

    // Purchase Requests
    Route::post('/purchase-requests', [PurchaseRequestController::class, 'store'])
        ->middleware('permission:procurement.request');
});