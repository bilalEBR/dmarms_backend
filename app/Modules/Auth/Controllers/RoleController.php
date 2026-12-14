<?php

namespace App\Modules\Auth\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleController extends Controller
{
    private const TEMPLATE_ROLES = [
        'Technical Manager',
        'Store Officer',
        'Shift Leader',
        'Technician',
        'Production Operator',
    ];

    public function index(Request $request): JsonResponse
    {
        $scope = $this->requirePlantManagerScope($request);

        $systemRoles = Role::with('permissions')
            ->where('is_system', true)
            ->whereIn('name', self::TEMPLATE_ROLES)
            ->orderBy('name')
            ->get();

        $customRoles = Role::with('permissions')
            ->where('is_system', false)
            ->where('tenant_id', $scope->tenantId)
            ->where('plant_id', $scope->plantId)
            ->orderBy('name')
            ->get();

        $userCounts = $customRoles->isEmpty()
            ? collect()
            : DB::table('model_has_roles')
                ->whereIn('role_id', $customRoles->pluck('id'))
                ->where('model_type', User::class)
                ->selectRaw('role_id, COUNT(*) as total')
                ->groupBy('role_id')
                ->pluck('total', 'role_id');

        $templates = $systemRoles->map(fn (Role $role) => [
            'id' => $role->id,
            'name' => $role->name,
            'is_system' => true,
            'permissions' => $role->permissions->pluck('name')->values(),
        ])->values();

        $custom = $customRoles->map(fn (Role $role) => [
            'id' => $role->id,
            'name' => $role->name,
            'description' => $role->description,
            'tenant_id' => $role->tenant_id,
            'plant_id' => $role->plant_id,
            'is_system' => false,
            'users_count' => (int) ($userCounts[$role->id] ?? 0),
            'permissions' => $role->permissions->pluck('name')->values(),
            'created_at' => $role->created_at,
        ])->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'custom_roles' => $custom,
                'templates' => $templates,
                'allowed_permissions' => $this->allowedPermissions(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $scope = $this->requirePlantManagerScope($request);
        $allowed = $this->allowedPermissions();
        $systemNames = array_keys(config('access.roles', []));

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'min:2',
                'max:60',
                Rule::notIn($systemNames),
                Rule::unique('roles', 'name')->where(function ($query) use ($scope) {
                    $query->where('tenant_id', $scope->tenantId)
                        ->where('plant_id', $scope->plantId)
                        ->where('guard_name', 'web');
                }),
            ],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['required', 'string', Rule::in($allowed)],
        ], [
            'name.not_in' => 'Role name cannot match a built-in system role.',
            'name.unique' => 'A custom role with this name already exists in this plant.',
            'permissions.min' => 'Select at least one permission for the custom role.',
        ]);

        $role = DB::transaction(function () use ($validated, $scope) {
            $role = Role::create([
                'name' => trim($validated['name']),
                'guard_name' => 'web',
                'tenant_id' => $scope->tenantId,
                'plant_id' => $scope->plantId,
                'is_system' => false,
                'description' => $validated['description'] ?? null,
            ]);

            $role->syncPermissions($validated['permissions']);

            return $role;
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $role->load('permissions');

        return response()->json([
            'status' => 'success',
            'message' => 'Custom role created successfully.',
            'data' => [
                'id' => $role->id,
                'name' => $role->name,
                'description' => $role->description,
                'tenant_id' => $role->tenant_id,
                'plant_id' => $role->plant_id,
                'is_system' => false,
                'users_count' => 0,
                'permissions' => $role->permissions->pluck('name')->values(),
            ],
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $scope = $this->requirePlantManagerScope($request);

        $role = Role::where('id', $id)
            ->where('is_system', false)
            ->where('tenant_id', $scope->tenantId)
            ->where('plant_id', $scope->plantId)
            ->firstOrFail();

        $allowed = $this->allowedPermissions();
        $systemNames = array_keys(config('access.roles', []));

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'min:2',
                'max:60',
                Rule::notIn($systemNames),
                Rule::unique('roles', 'name')
                    ->ignore($role->id)
                    ->where(function ($query) use ($scope) {
                        $query->where('tenant_id', $scope->tenantId)
                            ->where('plant_id', $scope->plantId)
                            ->where('guard_name', 'web');
                    }),
            ],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['required', 'string', Rule::in($allowed)],
        ], [
            'name.not_in' => 'Role name cannot match a built-in system role.',
            'name.unique' => 'A custom role with this name already exists in this plant.',
        ]);

        DB::transaction(function () use ($role, $validated) {
            $role->update([
                'name' => trim($validated['name']),
                'description' => $validated['description'] ?? null,
            ]);
            $role->syncPermissions($validated['permissions']);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $role->load('permissions');
        $usersCount = (int) DB::table('model_has_roles')
            ->where('role_id', $role->id)
            ->where('model_type', User::class)
            ->count();

        return response()->json([
            'status' => 'success',
            'message' => 'Custom role updated successfully.',
            'data' => [
                'id' => $role->id,
                'name' => $role->name,
                'description' => $role->description,
                'tenant_id' => $role->tenant_id,
                'plant_id' => $role->plant_id,
                'is_system' => false,
                'users_count' => $usersCount,
                'permissions' => $role->permissions->pluck('name')->values(),
            ],
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $scope = $this->requirePlantManagerScope($request);

        $role = Role::where('id', $id)
            ->where('is_system', false)
            ->where('tenant_id', $scope->tenantId)
            ->where('plant_id', $scope->plantId)
            ->firstOrFail();

        $hasUsers = DB::table('model_has_roles')
            ->where('role_id', $role->id)
            ->where('model_type', User::class)
            ->exists();

        if ($hasUsers) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot delete a custom role while users are assigned to it.',
            ], 422);
        }

        $role->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json([
            'status' => 'success',
            'message' => 'Custom role deleted.',
        ]);
    }

    private function requirePlantManagerScope(Request $request): DataScope
    {
        $scope = app(DataScope::class);
        $user = $request->user();

        if (! $user || ! $user->hasRole('Plant Manager') || ! $scope->isPlant() || ! $scope->tenantId || ! $scope->plantId) {
            abort(response()->json([
                'status' => 'error',
                'message' => 'Only Plant Managers can manage plant custom roles.',
            ], 403));
        }

        return $scope;
    }

    /**
     * Operational permissions pool derived from the 5 plant operational roles.
     *
     * @return array<int, string>
     */
    private function allowedPermissions(): array
    {
        $rolesConfig = config('access.roles', []);
        $pool = [];

        foreach (self::TEMPLATE_ROLES as $roleName) {
            foreach ($rolesConfig[$roleName] ?? [] as $perm) {
                $pool[$perm] = true;
            }
        }

        $dbPerms = Role::with('permissions')
            ->where('is_system', true)
            ->whereIn('name', self::TEMPLATE_ROLES)
            ->get()
            ->flatMap(fn (Role $r) => $r->permissions->pluck('name'));

        foreach ($dbPerms as $perm) {
            $pool[$perm] = true;
        }

        return array_keys($pool);
    }
}

