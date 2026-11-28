<?php

/*
|--------------------------------------------------------------------------
| DMARMS Access Control (RBAC)
|--------------------------------------------------------------------------
|
| Single source of truth for the DMARMS permission catalog, the role ->
| permission matrix, and each role's data scope. Consumed by the
| PermissionsSeeder, the ResolveDataScope middleware and the AuthController
| auth payload. Keep permission names in camelCase dot-notation.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Permission Catalog
    |--------------------------------------------------------------------------
    | Every permission that exists in the system. New permissions must be added
    | here before they can be granted to a role or enforced by middleware.
    */
    'permissions' => [
        // Companies (multi-tenant)
        'companies.view',
        'companies.create',
        'companies.update',
        'companies.delete',

        // Cities (platform reference data)
        'cities.view',
        'cities.create',
        'cities.update',
        'cities.delete',

        // Departments (plant structure)
        'departments.view',
        'departments.create',
        'departments.update',
        'departments.delete',

        // Plants / branches
        'plants.view',
        'plants.create',
        'plants.update',
        'plants.delete',

        // Users & roles
        'users.view',
        'users.create',
        'users.update',
        'users.delete',
        'roles.assign',

        // Shifts & workforce scheduling
        'shifts.view',
        'shifts.create',
        'shifts.update',
        'shifts.delete',
        'shifts.assign',

        // Assets & QR identification
        'assets.view',
        'assets.create',
        'assets.update',
        'assets.delete',
        'assets.qr.generate',

        // Faults & downtime tracking
        'faults.view',
        'faults.add',
        'faults.update',
        'faults.delete',
        'faults.report',
        'downtime.view',
        'downtime.report',

        // Work order lifecycle & dispatching
        'work_orders.view',
        'work_orders.create',
        'work_orders.assign',
        'work_orders.accept',
        'work_orders.update_status',
        'work_orders.reopen',
        'work_orders.close',

        // Repair logs & dual-gate validation
        'repair_logs.create',
        'repair_logs.attach_media',
        'repair_logs.approve',
        'repair_logs.verify',

        // Preventive maintenance (PM schedules)
        'pm_schedules.view',
        'pm_schedules.create',
        'pm_schedules.update',
        'pm_schedules.delete',

        // Inventory & spare parts
        'inventory.view',
        'inventory.create',
        'inventory.update',
        'inventory.delete',
        'inventory.transact',
        'inventory.buffer.set',

        // Procurement & Forex mitigation
        'procurement.request',
        'procurement.approve',

        // Forecasting, analytics & reporting
        'forecasting.view',
        'analytics.kpi.view',
        'analytics.cost.view',
        'reports.export',
    ],

    /*
    |--------------------------------------------------------------------------
    | Role -> Permission Matrix
    |--------------------------------------------------------------------------
    | Each role lists its permissions explicitly. Anything not listed is
    | treated as NOT granted.
    */
    'roles' => [
        // Platform infrastructure only — cross-tenant.
        'Super Admin' => [
            'companies.view',
            'companies.create',
            'companies.update',
            'companies.delete',
            'cities.view',
            'cities.create',
            'cities.update',
            'cities.delete',
            'plants.view',
            'users.view',
            'users.create',
            'users.update',
            'users.delete',
            'roles.assign',
            'reports.export',
        ],

        'Company Manager' => [
            'plants.view',
            'plants.create',
            'plants.update',
            'plants.delete',
            'users.view',
            'users.create',
            'users.update',
            'users.delete',
            'roles.assign',
            'assets.view',
            'work_orders.view',
            'forecasting.view',
            'analytics.kpi.view',
            'analytics.cost.view',
            'reports.export',
        ],

        'Plant Manager' => [
            'departments.view',
            'departments.create',
            'departments.update',
            'departments.delete',
            'users.view',
            'users.create',
            'users.update',
            'users.delete',
            'roles.assign',
            'shifts.view',
            'shifts.create',
            'shifts.update',
            'shifts.delete',
            'shifts.assign',
            'assets.view',
            'faults.view',
            'work_orders.view',
            'pm_schedules.view',
            'inventory.view',
            'procurement.approve',
            'forecasting.view',
            'analytics.kpi.view',
            'analytics.cost.view',
            'reports.export',
            'downtime.view',
        ],

        'Technical Manager' => [
            'departments.view',
            'users.view',
            'shifts.view',
            'assets.view',
            'assets.create',
            'assets.update',
            'assets.delete',
            'assets.qr.generate',
            'faults.view',
            'faults.add',
            'faults.update',
            'faults.delete',
            'downtime.view',
            'downtime.report',
            'work_orders.view',
            'work_orders.create',
            'work_orders.assign',
            'work_orders.reopen',
            'work_orders.close',
            'repair_logs.approve',
            'pm_schedules.view',
            'pm_schedules.create',
            'pm_schedules.update',
            'pm_schedules.delete',
            'inventory.view',
            'analytics.kpi.view',
            'analytics.cost.view',
            'reports.export',
        ],

        'Store Officer' => [
            'inventory.view',
            'inventory.create',
            'inventory.update',
            'inventory.delete',
            'inventory.transact',
            'inventory.buffer.set',
            'procurement.request',
            'forecasting.view',
        ],

        'Technician' => [
            'shifts.view',
            'assets.view',
            'faults.view',
            'work_orders.view',
            'work_orders.accept',
            'work_orders.update_status',
            'repair_logs.create',
            'repair_logs.attach_media',
            'pm_schedules.view',
            'inventory.view',
            'inventory.transact',
        ],

        'Production Operator' => [
            'assets.view',
            'faults.view',
            'faults.report',
            'downtime.view',
            'downtime.report',
            'work_orders.view',
            'repair_logs.verify',
        ],

        'Shift Leader' => [
            'shifts.view',
            'shifts.create',
            'shifts.update',
            'shifts.delete',
            'shifts.assign',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Role -> Data Scope
    |--------------------------------------------------------------------------
    | global : all tenants and plants under DMARMS
    | tenant : all plants belonging to the user's tenant (company)
    | plant  : only the user's own tenant + plant
    */
    'scopes' => [
        'Super Admin' => 'global',
        'Company Manager' => 'tenant',
        'Plant Manager' => 'plant',
        'Technical Manager' => 'plant',
        'Store Officer' => 'plant',
        'Technician' => 'plant',
        'Production Operator' => 'plant',
        'Shift Leader' => 'plant',
    ],

    /*
    |--------------------------------------------------------------------------
    | Assignable Roles -> Data Scope
    |--------------------------------------------------------------------------
    | Roles that an administrator may grant to users they create/manage,
    | keyed by the administrator's own data scope. '*' grants every role.
    | Anything not listed cannot be assigned (prevents privilege escalation).
    */
    'assignable_roles' => [
        'global' => '*',
        'tenant' => [
            'Plant Manager',
            'Technical Manager',
            'Shift Leader',
            'Store Officer',
            'Technician',
            'Production Operator',
        ],
        'plant' => [
            'Technical Manager',
            'Shift Leader',
            'Store Officer',
            'Production Operator',
            'Technician',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Scope
    |--------------------------------------------------------------------------
    | Fallback when a user has no recognized role. Fail-closed to 'plant'.
    */
    'default_scope' => 'plant',

];
