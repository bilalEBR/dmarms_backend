<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Inventory\Controllers\SparePartCategoryController;
use App\Modules\Inventory\Controllers\SparePartController;
use App\Modules\Inventory\Controllers\StockTransactionController;
use App\Modules\Inventory\Controllers\PurchaseRequestController;

// All Inventory & Forex operations require authentication
Route::middleware('auth:sanctum')->group(function () {
    // Read
    Route::middleware('permission:inventory.view')->group(function () {
        Route::get('/spare-parts', [SparePartController::class, 'index']);
        Route::get('/spare-parts/{id}', [SparePartController::class, 'show'])->whereNumber('id');
        Route::get('/categories', [SparePartCategoryController::class, 'index']);
        Route::get('/transactions', [StockTransactionController::class, 'index']);
        Route::get('/purchase-requests', [PurchaseRequestController::class, 'index']);
        Route::get('/purchase-requests/aggregated', [PurchaseRequestController::class, 'aggregated']);
        Route::get('/low-stock-alerts', [SparePartController::class, 'lowStockAlerts']);
    });

    // Spare part category writes (reuse inventory permissions)
    Route::post('/categories', [SparePartCategoryController::class, 'store'])
        ->middleware('permission:inventory.create');
    Route::put('/categories/{id}', [SparePartCategoryController::class, 'update'])
        ->whereNumber('id')
        ->middleware('permission:inventory.update');
    Route::delete('/categories/{id}', [SparePartCategoryController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('permission:inventory.delete');

    // Spare part writes
    Route::post('/spare-parts', [SparePartController::class, 'store'])
        ->middleware('permission:inventory.create');
    Route::put('/spare-parts/{id}', [SparePartController::class, 'update'])
        ->whereNumber('id')
        ->middleware('permission:inventory.update');
    Route::delete('/spare-parts/{id}', [SparePartController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('permission:inventory.delete');
    Route::put('/spare-parts/{id}/buffer', [SparePartController::class, 'updateBuffer'])
        ->whereNumber('id')
        ->middleware('permission:inventory.buffer.set');

    // Stock movements
    Route::post('/transactions', [StockTransactionController::class, 'store'])
        ->middleware('permission:inventory.transact');

    // Forex Risk Alerts (Forecasting)
    Route::get('/forex-alerts', [SparePartController::class, 'forexAlerts'])
        ->middleware('permission:forecasting.view');

    // Purchase Requests
    Route::post('/purchase-requests', [PurchaseRequestController::class, 'store'])
        ->middleware('permission:procurement.request');
    Route::patch('/purchase-requests/{id}/approve', [PurchaseRequestController::class, 'approve'])
        ->whereNumber('id')
        ->middleware('permission:procurement.approve');
    Route::patch('/purchase-requests/{id}/reject', [PurchaseRequestController::class, 'reject'])
        ->whereNumber('id')
        ->middleware('permission:procurement.approve');
    Route::patch('/purchase-requests/{id}/status', [PurchaseRequestController::class, 'updateStatus'])
        ->whereNumber('id')
        ->middleware('permission:procurement.approve');
});
