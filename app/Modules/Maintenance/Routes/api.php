<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Maintenance\Controllers\FaultCategoryController;
use App\Modules\Maintenance\Controllers\WorkOrderController;
use App\Modules\Maintenance\Controllers\RepairLogController;
use App\Modules\Maintenance\Controllers\PreventiveScheduleController;

// 🔒 All Maintenance, Work Orders, & Dual-Gate Approvals require authentication
Route::middleware('auth:sanctum')->group(function () {
    // Fault taxonomy
    Route::get('/fault-categories', [FaultCategoryController::class, 'index'])
        ->middleware('permission:faults.view');
    Route::post('/fault-categories', [FaultCategoryController::class, 'store'])
        ->middleware('permission:faults.add');
    Route::put('/fault-categories/{id}', [FaultCategoryController::class, 'update'])
        ->whereNumber('id')
        ->middleware('permission:faults.update');
    Route::delete('/fault-categories/{id}', [FaultCategoryController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('permission:faults.delete');

    // Work orders (read)
    Route::get('/work-orders', [WorkOrderController::class, 'index'])
        ->middleware('permission:work_orders.view');
    Route::get('/work-orders/{id}', [WorkOrderController::class, 'show'])
        ->middleware('permission:work_orders.view');

    // Breakdown reporting / work-order creation
    Route::post('/work-orders', [WorkOrderController::class, 'store'])
        ->middleware('permission:faults.report|work_orders.create');

    // Fix-Reports & Dual-Gate Approvals
    Route::post('/repair-logs', [RepairLogController::class, 'store'])
        ->middleware('permission:repair_logs.create');
    Route::post('/repair-logs/{id}/verify-operator', [RepairLogController::class, 'verifyOperator'])
        ->middleware('permission:repair_logs.verify');
    Route::post('/repair-logs/{id}/approve-technical', [RepairLogController::class, 'approveTechnical'])
        ->middleware('permission:repair_logs.approve');

    // Preventive maintenance (PM schedules)
    Route::get('/preventive-schedules', [PreventiveScheduleController::class, 'index'])
        ->middleware('permission:pm_schedules.view');
    Route::post('/preventive-schedules', [PreventiveScheduleController::class, 'store'])
        ->middleware('permission:pm_schedules.create');
});
