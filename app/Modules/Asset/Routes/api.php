<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Asset\Controllers\AssetCategoryController;
use App\Modules\Asset\Controllers\AssetController;
use App\Modules\Asset\Controllers\SubsystemController;

// 🔒 All Asset operations require authentication
Route::middleware('auth:sanctum')->group(function () {
    // Categories
    Route::get('/categories', [AssetCategoryController::class, 'index']);
    Route::post('/categories', [AssetCategoryController::class, 'store']);

    // Machinery & QR Resolution
    Route::get('/items', [AssetController::class, 'index']);
    Route::get('/items/{id}', [AssetController::class, 'show']);
    Route::post('/items', [AssetController::class, 'store']);
    Route::get('/qr/{qrCodeUid}', [AssetController::class, 'resolveQr']); // Scanner endpoint

    // Subsystems
    Route::get('/subsystems', [SubsystemController::class, 'index']);
    Route::get('/items/{assetItemId}/subsystems', [SubsystemController::class, 'byAsset']);
    Route::post('/subsystems', [SubsystemController::class, 'store']);
});