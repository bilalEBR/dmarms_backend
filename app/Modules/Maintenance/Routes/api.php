<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Maintenance\Controllers\FaultCategoryController;
use App\Modules\Maintenance\Controllers\WorkOrderController;
use App\Modules\Maintenance\Controllers\RepairLogController;
use App\Modules\Maintenance\Controllers\PreventiveScheduleController;

// 🔒 All Maintenance, Work Orders, & Dual-Gate Approvals require authentication
Route::middleware('auth:sanctum')->group(function () {
    // Fault Categories
    Route::get('/fault-categories', [FaultCategoryController::class, 'index']);
    Route::post('/fault-categories', [FaultCategoryController::class, 'store']);

    // Work Orders & Breakdown Reporting
    Route::get('/work-orders', [WorkOrderController::class, 'index']);
    Route::get('/work-orders/{id}', [WorkOrderController::class, 'show']);
    Route::post('/work-orders', [WorkOrderController::class, 'store']);

    // Fix-Reports & Dual-Gate Approvals
    Route::post('/repair-logs', [RepairLogController::class, 'store']);
    Route::post('/repair-logs/{id}/verify-operator', [RepairLogController::class, 'verifyOperator']);
    Route::post('/repair-logs/{id}/approve-technical', [RepairLogController::class, 'approveTechnical']);

    // Preventive Schedules
    Route::get('/preventive-schedules', [PreventiveScheduleController::class, 'index']);
    Route::post('/preventive-schedules', [PreventiveScheduleController::class, 'store']);
});