<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Inventory\Controllers\SparePartController;
use App\Modules\Inventory\Controllers\StockTransactionController;
use App\Modules\Inventory\Controllers\PurchaseRequestController;

// 🔒 All Inventory & Forex operations require authentication
Route::middleware('auth:sanctum')->group(function () {
    // Spare Parts & Forex Risk Alerts
    Route::get('/spare-parts', [SparePartController::class, 'index']);
    Route::post('/spare-parts', [SparePartController::class, 'store']);
    Route::get('/forex-alerts', [SparePartController::class, 'forexAlerts']);

    // Stock Movements
    Route::get('/transactions', [StockTransactionController::class, 'index']);
    Route::post('/transactions', [StockTransactionController::class, 'store']);

    // Purchase Requests
    Route::get('/purchase-requests', [PurchaseRequestController::class, 'index']);
    Route::post('/purchase-requests', [PurchaseRequestController::class, 'store']);
});