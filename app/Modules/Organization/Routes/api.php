<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Organization\Controllers\CityController;
use App\Modules\Organization\Controllers\TenantController;
use App\Modules\Organization\Controllers\PlantController;
use App\Modules\Organization\Controllers\DepartmentController;

// Public Endpoints (Needed for Login Dropdowns & Tenant Onboarding)
Route::get('/cities', [CityController::class, 'index']);
Route::get('/tenants', [TenantController::class, 'index']);

// 🔒 Protected Endpoints (Requires Sanctum Token)
Route::middleware('auth:sanctum')->group(function () {
    Route::middleware('permission:organization.view')->group(function () {
        Route::get('/tenants/manage', [TenantController::class, 'managedIndex']);
        Route::get('/plants', [PlantController::class, 'index']);
        Route::get('/departments', [DepartmentController::class, 'index']);
        Route::get('/plants/{plantId}/departments', [DepartmentController::class, 'byPlant']);
    });

    Route::post('/tenants', [TenantController::class, 'store'])
        ->middleware('permission:organization.manage');
});