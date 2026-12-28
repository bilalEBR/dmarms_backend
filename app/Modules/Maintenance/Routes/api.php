<?php

use App\Modules\Maintenance\Controllers\DowntimeController;
use App\Modules\Maintenance\Controllers\FaultCategoryController;
use App\Modules\Maintenance\Controllers\MaintenanceUploadController;
use App\Modules\Maintenance\Controllers\PreventiveScheduleController;
use App\Modules\Maintenance\Controllers\RepairLogController;
use App\Modules\Maintenance\Controllers\ResponseIntervalController;
use App\Modules\Maintenance\Controllers\WorkOrderController;
use Illuminate\Support\Facades\Route;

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
    Route::get('/work-orders/assignment-suggestions', [WorkOrderController::class, 'assignmentSuggestions'])
        ->middleware(['permission:work_orders.assign', 'role:Technical Manager']);
    Route::get('/work-orders/{id}', [WorkOrderController::class, 'show'])
        ->whereNumber('id')
        ->middleware('permission:work_orders.view');

    // Production Operator breakdown reporting
    Route::post('/work-orders', [WorkOrderController::class, 'store'])
        ->middleware('permission:faults.report');

    // Technical Manager manual work order
    Route::post('/work-orders/manual', [WorkOrderController::class, 'storeManual'])
        ->middleware(['permission:work_orders.create', 'role:Technical Manager']);

    // Dispatch + technician lifecycle
    Route::post('/work-orders/{id}/assign', [WorkOrderController::class, 'assign'])
        ->whereNumber('id')
        ->middleware(['permission:work_orders.assign', 'role:Technical Manager']);
    Route::post('/work-orders/{id}/accept', [WorkOrderController::class, 'accept'])
        ->whereNumber('id')
        ->middleware('permission:work_orders.accept');
    Route::post('/work-orders/{id}/start', [WorkOrderController::class, 'start'])
        ->whereNumber('id')
        ->middleware('permission:work_orders.update_status');
    Route::post('/work-orders/{id}/handover', [WorkOrderController::class, 'handover'])
        ->whereNumber('id')
        ->middleware('permission:work_orders.update_status');
    Route::post('/work-orders/{id}/shift-handoff', [WorkOrderController::class, 'shiftHandoff'])
        ->whereNumber('id')
        ->middleware('permission:work_orders.update_status');

    // Parallel gates, closure, and explicit reopen
    Route::post('/work-orders/{id}/verify-production', [WorkOrderController::class, 'verifyProduction'])
        ->whereNumber('id')
        ->middleware('permission:repair_logs.verify');
    Route::post('/work-orders/{id}/reopen', [WorkOrderController::class, 'reopen'])
        ->whereNumber('id')
        ->middleware(['permission:work_orders.reopen', 'role:Technical Manager']);
    Route::post('/work-orders/{id}/cancel', [WorkOrderController::class, 'cancel'])
        ->whereNumber('id')
        ->middleware(['permission:work_orders.close', 'role:Technical Manager']);
    Route::delete('/work-orders/{id}', [WorkOrderController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('permission:faults.report|work_orders.close');
    Route::post('/work-orders/{id}/select-repair-log', [WorkOrderController::class, 'selectRepairLog'])
        ->whereNumber('id')
        ->middleware(['permission:repair_logs.approve', 'role:Technical Manager']);

    // Repair logs & dual-gate reviews
    Route::get('/repair-logs', [RepairLogController::class, 'index'])
        ->middleware('permission:repair_logs.approve|repair_logs.create');
    Route::get('/repair-logs/{id}', [RepairLogController::class, 'show'])
        ->whereNumber('id')
        ->middleware('permission:repair_logs.approve|repair_logs.create');
    Route::post('/repair-logs', [RepairLogController::class, 'store'])
        ->middleware('permission:repair_logs.create');
    Route::post('/repair-logs/{id}/feedback', [RepairLogController::class, 'feedback'])
        ->whereNumber('id')
        ->middleware('role:Technician|Technical Manager');
    Route::post('/repair-logs/{id}/verify-operator', [RepairLogController::class, 'verifyOperator'])
        ->whereNumber('id')
        ->middleware('permission:repair_logs.verify');
    Route::post('/repair-logs/{id}/approve-technical', [RepairLogController::class, 'approveTechnical'])
        ->whereNumber('id')
        ->middleware(['permission:repair_logs.approve', 'role:Technical Manager']);
    Route::post('/repair-logs/{id}/request-revision', [RepairLogController::class, 'requestRevision'])
        ->whereNumber('id')
        ->middleware(['permission:repair_logs.approve', 'role:Technical Manager']);
    Route::post('/repair-logs/{id}/reject', [RepairLogController::class, 'reject'])
        ->whereNumber('id')
        ->middleware(['permission:repair_logs.approve', 'role:Technical Manager']);

    // Photo uploads used by fault reports and repair logs
    Route::post('/uploads', [MaintenanceUploadController::class, 'store'])
        ->middleware(['throttle:uploads', 'permission:faults.report|repair_logs.attach_media']);

    // Manual, non-breakdown downtime registration (power, quality, startup...)
    Route::get('/downtime', [DowntimeController::class, 'index'])
        ->middleware('permission:downtime.view');
    Route::post('/downtime', [DowntimeController::class, 'store'])
        ->middleware('permission:downtime.report');

    // Response Interval tracking (strictly Plant Manager & Technical Manager; plant-scoped)
    Route::middleware('role:Plant Manager|Technical Manager')->group(function () {
        Route::get('/downtime/response-intervals', [ResponseIntervalController::class, 'index']);
        Route::get('/work-orders/{id}/response-interval', [ResponseIntervalController::class, 'show'])
            ->whereNumber('id');
    });

    // Preventive maintenance (PM schedules)
    Route::get('/preventive-schedules', [PreventiveScheduleController::class, 'index'])
        ->middleware('permission:pm_schedules.view');
    Route::post('/preventive-schedules', [PreventiveScheduleController::class, 'store'])
        ->middleware('permission:pm_schedules.create');
    Route::get('/preventive-schedules/{id}', [PreventiveScheduleController::class, 'show'])
        ->whereNumber('id')
        ->middleware('permission:pm_schedules.view');
    Route::put('/preventive-schedules/{id}', [PreventiveScheduleController::class, 'update'])
        ->whereNumber('id')
        ->middleware('permission:pm_schedules.update');
    Route::patch('/preventive-schedules/{id}/toggle', [PreventiveScheduleController::class, 'toggleActive'])
        ->whereNumber('id')
        ->middleware('permission:pm_schedules.update');
    Route::delete('/preventive-schedules/{id}', [PreventiveScheduleController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('permission:pm_schedules.delete');
    Route::post('/preventive-schedules/{id}/generate-work-order', [PreventiveScheduleController::class, 'generateWorkOrder'])
        ->whereNumber('id')
        ->middleware(['permission:work_orders.create', 'role:Technical Manager']);
    Route::post('/preventive-schedules/{id}/rollback-work-order', [PreventiveScheduleController::class, 'rollbackWorkOrder'])
        ->whereNumber('id')
        ->middleware(['permission:work_orders.create', 'role:Technical Manager']);
    Route::post('/preventive-schedules/{id}/reassign-work-order', [PreventiveScheduleController::class, 'reassignWorkOrder'])
        ->whereNumber('id')
        ->middleware(['permission:work_orders.create', 'role:Technical Manager']);
    Route::post('/preventive-schedules/{id}/start-due', [PreventiveScheduleController::class, 'startDueWorkOrder'])
        ->whereNumber('id')
        ->middleware('role:Technician');
});
