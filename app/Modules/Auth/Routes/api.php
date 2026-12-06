<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Auth\Controllers\AuthController;
use App\Modules\Auth\Controllers\UserController;
use App\Modules\Auth\Controllers\ShiftTemplateController;

// Public Auth Endpoints
Route::post('/login', [AuthController::class, 'login']);

// Protected Auth Endpoints (Requires Sanctum Bearer Token)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // User Management
    Route::middleware('permission:admin.users.manage')->group(function () {
        Route::get('/roles', [UserController::class, 'roles']);
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
    });

    // Shift Templates
    Route::get('/shifts', [ShiftTemplateController::class, 'index'])
        ->middleware('permission:shifts.view');
    Route::post('/shifts', [ShiftTemplateController::class, 'store'])
        ->middleware('permission:shifts.manage');
});