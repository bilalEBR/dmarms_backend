<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Asset\Controllers\AssetCategoryController;
use App\Modules\Asset\Controllers\AssetController;
use App\Modules\Asset\Controllers\SubsystemController;

// 🔒 All Asset operations require authentication
Route::middleware('auth:sanctum')->group(function () {
    // Read
    Route::middleware('permission:assets.view')->group(function () {
        Route::get('/categories', [AssetCategoryController::class, 'index']);
        Route::get('/items', [AssetController::class, 'index']);
        Route::get('/items/{id}', [AssetController::class, 'show']);
        Route::get('/items/{id}/maintenance-history', [AssetController::class, 'maintenanceHistory'])
            ->whereNumber('id');
        Route::get('/qr/{qrCodeUid}', [AssetController::class, 'resolveQr']); // Scanner endpoint
        Route::get('/qr-resolve', [AssetController::class, 'resolveQrQuery']); // Full URL / legacy ?qr=
        Route::get('/subsystems', [SubsystemController::class, 'index']);
        Route::get('/items/{assetItemId}/subsystems', [SubsystemController::class, 'byAsset']);
    });

    // Write
    Route::middleware('permission:assets.create')->group(function () {
        Route::post('/categories', [AssetCategoryController::class, 'store']);
        Route::post('/items', [AssetController::class, 'store']);
        Route::post('/subsystems', [SubsystemController::class, 'store']);
    });

    // Asset categories administration
    Route::put('/categories/{id}', [AssetCategoryController::class, 'update'])
        ->whereNumber('id')
        ->middleware('permission:assets.update');

    Route::delete('/categories/{id}', [AssetCategoryController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('permission:assets.delete');

    // Asset administration
    Route::put('/items/{id}', [AssetController::class, 'update'])
        ->whereNumber('id')
        ->middleware('permission:assets.update');

    Route::delete('/items/{id}', [AssetController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('permission:assets.delete');

    // Asset images (multipart)
    Route::post('/items/{id}/image', [AssetController::class, 'uploadImage'])
        ->middleware('throttle:uploads')
        ->whereNumber('id')
        ->middleware('permission:assets.update');

    Route::delete('/items/{id}/image', [AssetController::class, 'removeImage'])
        ->whereNumber('id')
        ->middleware('permission:assets.update');
});