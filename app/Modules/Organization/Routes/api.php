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
        Route::get('/plants', [PlantController::class, 'index']);
        Route::get('/departments', [DepartmentController::class, 'index']);
        Route::get('/plants/{plantId}/departments', [DepartmentController::class, 'byPlant']);
    });

    // Plant (branch) administration — Company Manager & Super Admin
    Route::middleware('permission:organization.manage')->group(function () {
        Route::get('/plants/manage', [PlantController::class, 'manage']);
        Route::post('/plants', [PlantController::class, 'store']);
        Route::get('/plants/{id}', [PlantController::class, 'show'])->whereNumber('id');
        Route::put('/plants/{id}', [PlantController::class, 'update'])->whereNumber('id');
        Route::delete('/plants/{id}', [PlantController::class, 'destroy'])->whereNumber('id');
        Route::post('/plants/{id}/managers', [PlantController::class, 'addManager'])->whereNumber('id');
        Route::put('/plants/{id}/managers/{managerId}', [PlantController::class, 'updateManager'])
            ->whereNumber('id')
            ->whereNumber('managerId');
    });

    // Company (Tenant) administration — Super Admin only
    Route::middleware('permission:admin.tenants.manage')->group(function () {
        Route::get('/tenants/manage', [TenantController::class, 'manage']);
        Route::post('/tenants', [TenantController::class, 'store']);
        Route::get('/tenants/{id}', [TenantController::class, 'show'])->whereNumber('id');
        Route::put('/tenants/{id}', [TenantController::class, 'update'])->whereNumber('id');
        Route::delete('/tenants/{id}', [TenantController::class, 'destroy'])->whereNumber('id');
        Route::post('/tenants/{id}/managers', [TenantController::class, 'addManager'])->whereNumber('id');
        Route::put('/tenants/{id}/managers/{managerId}', [TenantController::class, 'updateManager'])
            ->whereNumber('id')
            ->whereNumber('managerId');
    });
});