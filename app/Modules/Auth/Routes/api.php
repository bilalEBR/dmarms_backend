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

    // Self-service schedule lookup: any authenticated user can read their own shift.
    Route::get('/me/shift', [UserShiftScheduleController::class, 'me']);

    // User Management
    Route::get('/users', [UserController::class, 'index'])
        ->middleware('permission:users.view');

    Route::get('/roles', [UserController::class, 'roles'])
        ->middleware('permission:users.view');

    Route::post('/users', [UserController::class, 'store'])
        ->middleware(['permission:users.create', 'permission:roles.assign']);

    Route::put('/users/{user}', [UserController::class, 'update'])
        ->middleware(['permission:users.update', 'permission:roles.assign']);

    Route::put('/users/{user}/password', [UserController::class, 'updatePassword'])
        ->middleware('permission:users.update');

    // Shift Templates & Roster Assignment
    Route::get('/shifts', [ShiftTemplateController::class, 'index'])
        ->middleware('permission:shifts.view');

    Route::post('/shifts', [ShiftTemplateController::class, 'store'])
        ->middleware('permission:shifts.create');
    Route::put('/shifts/{shift}', [ShiftTemplateController::class, 'update'])
        ->middleware('permission:shifts.update');
    Route::delete('/shifts/{shift}', [ShiftTemplateController::class, 'destroy'])
        ->middleware('permission:shifts.delete');

    Route::get('/shift-assignments', [UserShiftScheduleController::class, 'index'])
        ->middleware('permission:shifts.view');
    Route::get('/shift-assignments/on-duty', [UserShiftScheduleController::class, 'onDuty'])
        ->middleware('permission:shifts.view');
    Route::post('/shift-assignments', [UserShiftScheduleController::class, 'store'])
        ->middleware('permission:shifts.assign');
    Route::post('/shift-assignments/copy-week', [UserShiftScheduleController::class, 'copyWeek'])
        ->middleware('permission:shifts.assign');
    Route::delete('/shift-assignments/{assignment}', [UserShiftScheduleController::class, 'destroy'])
        ->middleware('permission:shifts.assign');
});