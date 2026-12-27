<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Organization\Controllers\CityController;
use App\Modules\Organization\Controllers\TenantController;
use App\Modules\Organization\Controllers\PlantController;
use App\Modules\Organization\Controllers\DepartmentController;
use App\Modules\Organization\Controllers\SubscriptionPlanController;
use App\Modules\Organization\Controllers\TenantSubscriptionController;
use App\Modules\Organization\Controllers\TrashController;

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
    });

    // Department read access
    Route::middleware('permission:departments.view')->group(function () {
        Route::get('/departments', [DepartmentController::class, 'index']);
        Route::get('/plants/{plantId}/departments', [DepartmentController::class, 'byPlant']);
    });

    // Department administration — Plant Manager
    Route::post('/departments', [DepartmentController::class, 'store'])
        ->middleware('permission:departments.create');

    Route::put('/departments/{id}', [DepartmentController::class, 'update'])
        ->whereNumber('id')
        ->middleware('permission:departments.update');

    Route::delete('/departments/{id}', [DepartmentController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('permission:departments.delete');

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

    // City administration — Super Admin only
    Route::post('/cities', [CityController::class, 'store'])
        ->middleware('permission:cities.create');

    Route::put('/cities/{id}', [CityController::class, 'update'])
        ->whereNumber('id')
        ->middleware('permission:cities.update');

    Route::delete('/cities/{id}', [CityController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('permission:cities.delete');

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

    // Company logo management — Super Admin (any company) or Company Manager (own company)
    Route::post('/tenants/{id}/logo', [TenantController::class, 'updateLogo'])->whereNumber('id')->middleware('throttle:uploads');
    Route::delete('/tenants/{id}/logo', [TenantController::class, 'deleteLogo'])->whereNumber('id');

    // Company subscriptions & quota management
    Route::get('/subscription/my-usage', [TenantSubscriptionController::class, 'myUsage']);

    Route::middleware('role:Super Admin')->group(function () {
        Route::get('/subscription-plans', [SubscriptionPlanController::class, 'index']);
        Route::post('/subscription-plans', [SubscriptionPlanController::class, 'store']);
        Route::put('/subscription-plans/{id}', [SubscriptionPlanController::class, 'update'])->whereNumber('id');
        Route::delete('/subscription-plans/{id}', [SubscriptionPlanController::class, 'destroy'])->whereNumber('id');

        Route::get('/subscriptions', [TenantSubscriptionController::class, 'index']);
        Route::put('/tenants/{id}/subscription', [TenantSubscriptionController::class, 'upsert'])->whereNumber('id');
        Route::delete('/tenants/{id}/subscription', [TenantSubscriptionController::class, 'destroy'])->whereNumber('id');
    });

    // Central Recycle Bin (authorized per category inside TrashController)
    Route::prefix('trash')->group(function () {
        Route::get('/summary', [TrashController::class, 'summary']);
        Route::get('/{category}', [TrashController::class, 'index']);
        Route::post('/{category}/{id}/restore', [TrashController::class, 'restore'])->whereNumber('id')->middleware('throttle:destructive');
        Route::get('/{category}/{id}/impact', [TrashController::class, 'impact'])->whereNumber('id');
        Route::delete('/{category}/{id}/force', [TrashController::class, 'forceDelete'])->whereNumber('id')->middleware('throttle:destructive');
    });
});
