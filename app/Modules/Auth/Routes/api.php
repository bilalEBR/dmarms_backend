<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use App\Foundation\Notifications\NotificationController;
use App\Modules\Auth\Controllers\AuthController;
use App\Modules\Auth\Controllers\RoleController;
use App\Modules\Auth\Controllers\UserController;
use App\Modules\Auth\Controllers\ShiftTemplateController;
use App\Modules\Auth\Controllers\UserShiftScheduleController;
use App\Modules\Auth\Controllers\ShiftGroupController;
use App\Modules\Auth\Controllers\GroupShiftScheduleController;

// Public Auth Endpoints
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth-password');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:auth-password');

// CORS-enabled public storage proxy for Flutter Web / mobile clients
Route::get('/media/{path}', function (string $path) {
    $cleanPath = ltrim(str_replace('\\', '/', $path), '/');
    if ($cleanPath === '' || str_contains($cleanPath, '..')) {
        abort(404);
    }

    $disk = Storage::disk(config('uploads.disk', 'public'));
    if (! $disk->exists($cleanPath)) {
        abort(404);
    }

    return $disk->response($cleanPath, null, [
        'Cache-Control' => 'public, max-age=86400',
    ]);
})->where('path', '.*');

// Protected Auth Endpoints (Requires Sanctum Bearer Token)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/me/profile', [AuthController::class, 'updateProfile']);
    Route::put('/me/profile', [AuthController::class, 'updateProfile']);
    Route::put('/me/password', [AuthController::class, 'updatePassword']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Self-service schedule lookup: any authenticated user can read their own shift.
    Route::get('/me/shift', [UserShiftScheduleController::class, 'me']);

    // Persistent Notifications & FCM Device Tokens (strictly scoped to caller's own user_id)
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/{eventId}/read', [NotificationController::class, 'markRead']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('/device-tokens', [NotificationController::class, 'storeDeviceToken']);
    Route::delete('/device-tokens', [NotificationController::class, 'destroyDeviceToken']);

    // User Management
    Route::get('/users', [UserController::class, 'index'])
        ->middleware('permission:users.view|shifts.view');

    Route::get('/roles', [UserController::class, 'roles'])
        ->middleware('permission:users.view');

    Route::get('/custom-roles', [RoleController::class, 'index'])
        ->middleware('permission:roles.assign');
    Route::post('/custom-roles', [RoleController::class, 'store'])
        ->middleware('permission:roles.assign');
    Route::put('/custom-roles/{id}', [RoleController::class, 'update'])
        ->whereNumber('id')
        ->middleware('permission:roles.assign');
    Route::delete('/custom-roles/{id}', [RoleController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('permission:roles.assign');

    Route::post('/users', [UserController::class, 'store'])
        ->middleware(['permission:users.create', 'permission:roles.assign']);

    Route::put('/users/{user}', [UserController::class, 'update'])
        ->middleware(['permission:users.update', 'permission:roles.assign']);

    Route::put('/users/{user}/password', [UserController::class, 'updatePassword'])
        ->middleware('permission:users.update');

    Route::delete('/users/{user}', [UserController::class, 'destroy'])
        ->middleware('permission:users.delete');

    // Shift Templates (Tier 1: Time Slots)
    Route::get('/shifts', [ShiftTemplateController::class, 'index'])
        ->middleware('permission:shifts.view');
    Route::post('/shifts', [ShiftTemplateController::class, 'store'])
        ->middleware('permission:shifts.create');
    Route::put('/shifts/{shift}', [ShiftTemplateController::class, 'update'])
        ->middleware('permission:shifts.update');
    Route::delete('/shifts/{shift}', [ShiftTemplateController::class, 'destroy'])
        ->middleware('permission:shifts.delete');

    // Shift Groups / Crews (Tier 2: Labor Pools)
    Route::get('/shift-groups', [ShiftGroupController::class, 'index'])
        ->middleware('permission:shifts.view');
    Route::post('/shift-groups', [ShiftGroupController::class, 'store'])
        ->middleware('permission:shifts.create');
    Route::get('/shift-groups/{group}', [ShiftGroupController::class, 'show'])
        ->middleware('permission:shifts.view');
    Route::put('/shift-groups/{group}', [ShiftGroupController::class, 'update'])
        ->middleware('permission:shifts.update');
    Route::delete('/shift-groups/{group}', [ShiftGroupController::class, 'destroy'])
        ->middleware('permission:shifts.delete');
    Route::post('/shift-groups/members/bulk', [ShiftGroupController::class, 'bulkAssignMembers'])
        ->middleware('permission:shifts.update');

    // Group Shift Schedules (Tier 3: Group Roster)
    Route::get('/group-shift-schedules', [GroupShiftScheduleController::class, 'index'])
        ->middleware('permission:shifts.view');
    Route::post('/group-shift-schedules', [GroupShiftScheduleController::class, 'store'])
        ->middleware('permission:shifts.assign');
    Route::post('/group-shift-schedules/bulk', [GroupShiftScheduleController::class, 'bulk'])
        ->middleware('permission:shifts.assign');
    Route::post('/group-shift-schedules/plan', [GroupShiftScheduleController::class, 'plan'])
        ->middleware('permission:shifts.assign');
    Route::delete('/group-shift-schedules/{schedule}', [GroupShiftScheduleController::class, 'destroy'])
        ->middleware('permission:shifts.assign');

    // Individual Worker Shift Schedules & Overrides
    Route::get('/shift-assignments', [UserShiftScheduleController::class, 'index'])
        ->middleware('permission:shifts.view');
    Route::get('/shift-assignments/on-duty', [UserShiftScheduleController::class, 'onDuty'])
        ->middleware('permission:shifts.view');
    Route::post('/shift-assignments', [UserShiftScheduleController::class, 'store'])
        ->middleware('permission:shifts.assign');
    Route::post('/shift-assignments/bulk', [UserShiftScheduleController::class, 'bulk'])
        ->middleware('permission:shifts.assign');
    Route::post('/shift-assignments/copy-week', [UserShiftScheduleController::class, 'copyWeek'])
        ->middleware('permission:shifts.assign');
    Route::post('/shift-assignments/replicate', [UserShiftScheduleController::class, 'replicate'])
        ->middleware('permission:shifts.assign');
    Route::delete('/shift-assignments/{assignment}', [UserShiftScheduleController::class, 'destroy'])
        ->middleware('permission:shifts.assign');
});