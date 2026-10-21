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
    // Plant read access
    Route::middleware('permission:plants.view')->group(function () {
        Route::get('/plants', [PlantController::class, 'index']);
        Route::get('/plants/manage', [PlantController::class, 'manage']);
        Route::get('/plants/{id}', [PlantController::class, 'show'])->whereNumber('id');
        Route::get('/departments', [DepartmentController::class, 'index']);
        Route::get('/plants/{plantId}/departments', [DepartmentController::class, 'byPlant']);
    });

    // Plant (branch) administration — Company Manager & Super Admin
    Route::post('/plants', [PlantController::class, 'store'])
        ->middleware('permission:plants.create');

    Route::put('/plants/{id}', [PlantController::class, 'update'])
        ->whereNumber('id')
        ->middleware('permission:plants.update');

    Route::delete('/plants/{id}', [PlantController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('permission:plants.delete');

    // Plant manager administration
    Route::middleware('permission:plants.update')->group(function () {
        Route::post('/plants/{id}/managers', [PlantController::class, 'addManager'])->whereNumber('id');
        Route::put('/plants/{id}/managers/{managerId}', [PlantController::class, 'updateManager'])
            ->whereNumber('id')
            ->whereNumber('managerId');
    });

    // Company (Tenant) administration — Super Admin only
    Route::middleware('permission:companies.view')->group(function () {
        Route::get('/tenants/manage', [TenantController::class, 'manage']);
        Route::get('/tenants/{id}', [TenantController::class, 'show'])->whereNumber('id');
    });

    Route::post('/tenants', [TenantController::class, 'store'])
        ->middleware('permission:companies.create');

    Route::put('/tenants/{id}', [TenantController::class, 'update'])
        ->whereNumber('id')
        ->middleware('permission:companies.update');

    Route::delete('/tenants/{id}', [TenantController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('permission:companies.delete');

    // Company manager administration
    Route::middleware('permission:companies.update')->group(function () {
        Route::post('/tenants/{id}/managers', [TenantController::class, 'addManager'])->whereNumber('id');
        Route::put('/tenants/{id}/managers/{managerId}', [TenantController::class, 'updateManager'])
            ->whereNumber('id')
            ->whereNumber('managerId');
    });
});
