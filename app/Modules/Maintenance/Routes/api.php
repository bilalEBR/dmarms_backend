<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Maintenance\Controllers\FaultCategoryController;
use App\Modules\Maintenance\Controllers\WorkOrderController;
use App\Modules\Maintenance\Controllers\RepairLogController;
use App\Modules\Maintenance\Controllers\PreventiveScheduleController;

// 🔒 All Maintenance, Work Orders, & Dual-Gate Approvals require authentication
Route::middleware('auth:sanctum')->group(function () {
    // Read
    Route::middleware('permission:maintenance.view')->group(function () {
        Route::get('/fault-categories', [FaultCategoryController::class, 'index']);
        Route::get('/work-orders', [WorkOrderController::class, 'index']);
        Route::get('/work-orders/{id}', [WorkOrderController::class, 'show']);
        Route::get('/preventive-schedules', [PreventiveScheduleController::class, 'index']);
    });

    // Breakdown reporting / work-order creation
    Route::post('/work-orders', [WorkOrderController::class, 'store'])
        ->middleware('permission:maintenance.report|maintenance.assign');

    // Fix-Reports & Dual-Gate Approvals
    Route::post('/repair-logs', [RepairLogController::class, 'store'])
        ->middleware('permission:maintenance.log');
    Route::post('/repair-logs/{id}/verify-operator', [RepairLogController::class, 'verifyOperator'])
        ->middleware('permission:maintenance.verify');
    Route::post('/repair-logs/{id}/approve-technical', [RepairLogController::class, 'approveTechnical'])
        ->middleware('permission:maintenance.approve');

    // Maintenance configuration (taxonomy & planning)
    Route::middleware('permission:maintenance.assign')->group(function () {
        Route::post('/fault-categories', [FaultCategoryController::class, 'store']);
        Route::post('/preventive-schedules', [PreventiveScheduleController::class, 'store']);
    });
});