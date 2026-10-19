<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Auth\Controllers\AuthController;
use App\Modules\Auth\Controllers\UserController;
use App\Modules\Auth\Controllers\ShiftTemplateController;
use App\Modules\Auth\Controllers\UserShiftScheduleController;

// Public Auth Endpoints
Route::post('/login', [AuthController::class, 'login']);

// Protected Auth Endpoints (Requires Sanctum Bearer Token)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // User Management
    Route::middleware('permission:admin.users.manage')->group(function () {
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::put('/users/{user}', [UserController::class, 'update']);
        Route::put('/users/{user}/password', [UserController::class, 'updatePassword']);
        Route::get('/roles', [UserController::class, 'roles']);
    });

    // Shift Templates & Roster Assignment
    Route::get('/shifts', [ShiftTemplateController::class, 'index'])
        ->middleware('permission:shifts.view');

    Route::middleware('permission:shifts.manage')->group(function () {
        Route::post('/shifts', [ShiftTemplateController::class, 'store']);
        Route::put('/shifts/{shift}', [ShiftTemplateController::class, 'update']);
        Route::delete('/shifts/{shift}', [ShiftTemplateController::class, 'destroy']);
    });

    Route::get('/shift-assignments', [UserShiftScheduleController::class, 'index'])
        ->middleware('permission:shifts.view');
    Route::get('/shift-assignments/on-duty', [UserShiftScheduleController::class, 'onDuty'])
        ->middleware('permission:shifts.view');
    Route::post('/shift-assignments', [UserShiftScheduleController::class, 'store'])
        ->middleware('permission:shifts.manage');
    Route::post('/shift-assignments/copy-week', [UserShiftScheduleController::class, 'copyWeek'])
        ->middleware('permission:shifts.manage');
    Route::delete('/shift-assignments/{assignment}', [UserShiftScheduleController::class, 'destroy'])
        ->middleware('permission:shifts.manage');
});