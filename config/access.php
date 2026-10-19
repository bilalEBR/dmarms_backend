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
        // Organization
        'organization.view',
        'organization.manage',

        // Assets
        'assets.view',
        'assets.manage',

        // Inventory
        'inventory.view',
        'inventory.manage',

        // Maintenance
        'maintenance.view',
        'maintenance.assign',
        'maintenance.approve',
        'maintenance.verify',
        'maintenance.close',
        'maintenance.log',
        'maintenance.report',

        // Forecasting (Forex risk / import planning)
        'forecasting.view',

        // Reports & Analytics
        'reports.view',
        'reports.export',

        // Administration
        'admin.users.manage',
        'admin.settings.manage',
        'admin.tenants.manage',

        // Shifts (workforce scheduling)
        'shifts.view',
        'shifts.manage',

        // Procurement
        'procurement.request',
    ],

    /*
    |--------------------------------------------------------------------------
    | Role -> Permission Matrix
    |--------------------------------------------------------------------------
    | A value of '*' grants every permission in the catalog above.
    | Anything not listed is treated as NOT granted.
    */
    'roles' => [
        'Super Admin' => '*',

        'Company Manager' => [
            'organization.view',
            'organization.manage',
            'assets.view',
            'inventory.view',
            'maintenance.view',
            'forecasting.view',
            'reports.view',
            'reports.export',
            'admin.users.manage',
        ],

        'Plant Manager' => [
            'organization.view',
            'assets.view',
            'inventory.view',
            'inventory.manage',
            'maintenance.view',
            'maintenance.approve',
            'forecasting.view',
            'reports.view',
            'reports.export',
            'admin.users.manage',
            'shifts.view',
            'shifts.manage',
            'procurement.request',
        ],

        'Technical Manager' => [
            'organization.view',
            'assets.view',
            'assets.manage',
            'inventory.view',
            'maintenance.view',
            'maintenance.assign',
            'maintenance.approve',
            'maintenance.close',
            'maintenance.log',
            'forecasting.view',
            'reports.view',
            'reports.export',
        ],

        'Store Officer' => [
            'organization.view',
            'assets.view',
            'inventory.view',
            'inventory.manage',
            'maintenance.view',
            'forecasting.view',
            'reports.view',
            'procurement.request',
        ],

        'Technician' => [
            'assets.view',
            'inventory.view',
            'maintenance.view',
            'maintenance.log',
        ],

        'Production Operator' => [
            'assets.view',
            'maintenance.view',
            'maintenance.report',
            'maintenance.verify',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Role -> Denied Permissions
    |--------------------------------------------------------------------------
    | Subtracted from a role's resolved grants. Lets a '*' superuser role opt
    | out of individual capabilities without enumerating the whole catalog.
    | Applied by PermissionsSeeder; re-seed for changes to take effect.
    */
    'denied' => [
        'Super Admin' => ['shifts.view', 'shifts.manage'],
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
            'Store Officer',
            'Technician',
            'Production Operator',
        ],
        'plant' => [
            'Technical Manager',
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
