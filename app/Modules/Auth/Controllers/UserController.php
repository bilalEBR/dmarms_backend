<?php

namespace App\Modules\Auth\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Services\SubscriptionQuotaService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function __construct(
        private readonly SubscriptionQuotaService $quotaService
    ) {
    }
    public function index(Request $request): JsonResponse
    {
        $query = User::with(['tenant', 'plant', 'roles', 'defaultShiftTemplate', 'shiftGroup'])
            ->whereDoesntHave('roles', fn ($builder) => $builder->where('name', 'Super Admin'));

        $tenantId = $request->query('tenant_id');
        if ($this->scopeIsGlobal() && $tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        // Plant filtering always applies; the model's TenantScoped global scope
        // intersects it with the caller's own tenant, so it can never leak.
        $plantId = $request->query('plant_id');
        if ($plantId) {
            $query->where('plant_id', $plantId);
        }

        $search = $request->query('search');
        if (is_string($search) && $search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone_number', 'like', "%{$search}%");
            });
        }

        $role = $request->query('role');
        if ($role && $role !== 'all') {
            $query->whereHas('roles', fn ($builder) => $builder->where('name', $role));
        }

        $shiftGroupId = $request->query('shift_group_id');
        if ($shiftGroupId && $shiftGroupId !== 'all') {
            if ($shiftGroupId === 'unassigned') {
                $query->whereNull('shift_group_id');
            } else {
                $query->where('shift_group_id', $shiftGroupId);
            }
        }

        // Effective-shift roster filters: a roster override inside the
        // date window wins, otherwise the user's active default shift
        // (Method A baseline) covers them for the same window.
        $workDate = $request->query('work_date');
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $shiftTemplateId = $request->query('shift_template_id');
        $unassigned = filter_var($request->query('unassigned'), FILTER_VALIDATE_BOOLEAN);

        $hasDate = is_string($workDate) && $workDate !== '';
        $hasRange = (is_string($startDate) && $startDate !== '')
            || (is_string($endDate) && $endDate !== '');

        // Constrains a shiftSchedules relation to the requested date/window.
        $withinWindow = function ($builder) use ($hasDate, $hasRange, $workDate, $startDate, $endDate) {
            if ($hasDate) {
                $builder->whereDate('work_date', $workDate);
            } elseif ($hasRange) {
                if (is_string($startDate) && $startDate !== '') {
                    $builder->where('work_date', '>=', $startDate);
                }
                if (is_string($endDate) && $endDate !== '') {
                    $builder->where('work_date', '<=', $endDate);
                }
            }

            return $builder;
        };

        if ($unassigned) {
            // No override in the window and no active default baseline.
            $query->whereDoesntHave('shiftSchedules', fn ($builder) => $withinWindow($builder))
                ->where(function ($builder) {
                    $builder->whereNull('default_shift_template_id')
                        ->orWhereDoesntHave('defaultShiftTemplate', fn ($template) => $template->where('is_active', true));
                });
        } elseif ($shiftTemplateId) {
            $query->where(function ($builder) use ($shiftTemplateId, $withinWindow) {
                $builder->whereHas('shiftSchedules', function ($nested) use ($shiftTemplateId, $withinWindow) {
                    $nested->where('shift_template_id', $shiftTemplateId);
                    $withinWindow($nested);
                })
                ->orWhere(function ($nested) use ($shiftTemplateId, $withinWindow) {
                    $nested->whereDoesntHave('shiftSchedules', fn ($window) => $withinWindow($window))
                        ->where('default_shift_template_id', $shiftTemplateId)
                        ->whereHas('defaultShiftTemplate', fn ($template) => $template->where('is_active', true));
                });
            });
        }

        $status = $request->query('status');
        if ($status === 'active' || $status === 'inactive') {
            $query->where('is_active', $status === 'active');
        }

        $perPage = (int) $request->query('per_page', 10);
        $perPage = max(1, min($perPage, 500));

        $users = $query->orderBy('name')->paginate($perPage);

        $users->through(fn ($user) => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone_number' => $user->phone_number,
            'avatar_url' => $user->avatar_url,
            'is_active' => $user->is_active,
            'tenant' => $user->tenant ? ['id' => $user->tenant->id, 'name' => $user->tenant->company_name] : null,
            'plant' => $user->plant ? ['id' => $user->plant->id, 'name' => $user->plant->plant_name] : null,
            'roles' => $user->roles->map(fn ($role) => ['id' => $role->id, 'name' => $role->name])->values(),
            'default_shift_template' => $user->defaultShiftTemplate ? [
                'id' => $user->defaultShiftTemplate->id,
                'shift_name' => $user->defaultShiftTemplate->shift_name,
                'start_time' => $user->defaultShiftTemplate->start_time,
                'end_time' => $user->defaultShiftTemplate->end_time,
                'is_active' => $user->defaultShiftTemplate->is_active,
            ] : null,
            'shift_group_id' => $user->shift_group_id,
            'shift_group' => $user->shiftGroup ? [
                'id' => $user->shiftGroup->id,
                'name' => $user->shiftGroup->name,
                'code' => $user->shiftGroup->code,
                'color' => $user->shiftGroup->color,
            ] : null,
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $users->items(),
            'meta' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
                'from' => $users->firstItem(),
                'to' => $users->lastItem(),
                'stats' => $this->userStats(),
            ],
        ]);
    }

    /**
     * Scope-wide user aggregates for the admin summary strip.
     *
     * @return array<string, int>
     */
    private function userStats(): array
    {
        $baseQuery = User::whereDoesntHave('roles', fn ($role) => $role->where('name', 'Super Admin'));
        $total = (clone $baseQuery)->count();
        $active = (clone $baseQuery)->where('is_active', true)->count();
        $managerRole = $this->scopeIsGlobal() ? 'Company Manager' : 'Plant Manager';

        return [
            'total' => $total,
            'active' => $active,
            'inactive' => $total - $active,
            'managers' => (clone $baseQuery)->whereHas('roles', fn ($role) => $role->where('name', $managerRole))->count(),
        ];
    }

    /**
     * Role catalog (with granted permissions) that the caller may assign.
     */
    public function roles(): JsonResponse
    {
        $scope = $this->scope();
        $systemNames = $this->systemAssignableRoleNames();

        $query = Role::with('permissions')->orderBy('is_system', 'desc')->orderBy('name');

        if ($scope->isGlobal()) {
            $query->where('is_system', true)->whereIn('name', $systemNames);
        } elseif ($scope->isTenant()) {
            $query->where(function ($q) use ($systemNames, $scope) {
                $q->where(fn ($sys) => $sys->where('is_system', true)->whereIn('name', $systemNames))
                    ->orWhere(fn ($cust) => $cust->where('is_system', false)->where('tenant_id', $scope->tenantId));
            });
        } else {
            $query->where(function ($q) use ($systemNames, $scope) {
                $q->where(fn ($sys) => $sys->where('is_system', true)->whereIn('name', $systemNames))
                    ->orWhere(fn ($cust) => $cust->where('is_system', false)
                        ->where('tenant_id', $scope->tenantId)
                        ->where('plant_id', $scope->plantId));
            });
        }

        $roles = $query->get()
            ->map(fn ($role) => [
                'id' => $role->id,
                'name' => $role->name,
                'is_system' => (bool) $role->is_system,
                'plant_id' => $role->plant_id,
                'permissions' => $role->permissions->pluck('name')->values(),
            ]);

        return response()->json(['status' => 'success', 'data' => $roles]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->has('phone_number')) {
            $rawPhone = $request->input('phone_number');
            if ($rawPhone !== null && trim((string) $rawPhone) !== '') {
                $cleanedPhone = preg_replace('/[\s\-\(\)]/', '', trim((string) $rawPhone));
                $request->merge(['phone_number' => $cleanedPhone]);
            } else {
                $request->merge(['phone_number' => null]);
            }
        }

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'min:3',
                'max:70',
                'regex:/^[a-zA-Z]+(?:[\' -][a-zA-Z]+)+$/',
            ],
            'email' => [
                'required',
                'string',
                'email:rfc',
                'max:100',
                'regex:/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/',
                'unique:auth_users,email',
            ],
            'password' => 'required|string|min:8',
            'phone_number' => [
                'nullable',
                'string',
                'regex:/^(?:\+?251|0)(9\d{8}|7\d{8})$/',
            ],
            'role' => ['required', 'string', Rule::in($this->assignableRoleNames())],
            'plant_id' => [
                Rule::requiredIf(function () use ($request) {
                    $scope = $this->scope();
                    if ($scope->isPlant() && $scope->plantId) {
                        return false;
                    }
                    $role = $request->input('role');
                    $roleScope = config('access.scopes.' . $role, config('access.default_scope', 'plant'));
                    return $roleScope === 'plant';
                }),
                'nullable',
                'integer',
                'exists:org_plants,id',
            ],
            'department_id' => 'nullable|integer|exists:org_departments,id',
            'tenant_id' => 'nullable|integer|exists:org_tenants,id',
        ], [
            'name.regex' => 'Full name must contain first and last name using only letters, spaces, hyphens, and apostrophes.',
            'name.min' => 'Full name must be at least 3 characters.',
            'name.max' => 'Full name must not exceed 70 characters.',
            'email.regex' => 'Please provide a valid email address.',
            'phone_number.regex' => 'Phone number must start with +2519/09 (Ethio Telecom) or +2517/07 (Safaricom) followed by 8 digits.',
            'plant_id.required' => 'A plant is required for this role.',
            'plant_id.exists' => 'The selected plant is invalid or does not exist.',
        ]);

        $scope = $this->scope();

        // Tenant/plant scoped managers always create users inside their own tenant.
        if (! $scope->isGlobal()) {
            $validated['tenant_id'] = $scope->tenantId;
            if ($scope->plantId) {
                $validated['plant_id'] = $scope->plantId;
            }
        }

        $this->assertRelationInScope($validated);
        $this->assertPlantForRole($validated);

        $quotaTenantId = (int) ($validated['tenant_id'] ?? $scope->tenantId);
        $quotaPlantId = isset($validated['plant_id']) ? (int) $validated['plant_id'] : null;
        if ($quotaTenantId > 0) {
            $this->quotaService->assertCanCreateStaff($quotaTenantId, $quotaPlantId);
            $this->quotaService->assertCanAssignRole($quotaTenantId, $quotaPlantId, $validated['role']);
        }

        $roleName = $validated['role'];
        unset($validated['role']);

        $roleModel = $this->resolveAssignableRole(
            $roleName,
            isset($validated['tenant_id']) ? (int) $validated['tenant_id'] : $scope->tenantId,
            isset($validated['plant_id']) ? (int) $validated['plant_id'] : $scope->plantId
        );

        $validated['password'] = Hash::make($validated['password']);

        $user = User::create($validated);
        $user->assignRole($roleModel);

        return response()->json(['status' => 'success', 'data' => $user], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $this->assertTargetManageable($user);

        if ($request->has('phone_number')) {
            $rawPhone = $request->input('phone_number');
            if ($rawPhone !== null && trim((string) $rawPhone) !== '') {
                $cleanedPhone = preg_replace('/[\s\-\(\)]/', '', trim((string) $rawPhone));
                $request->merge(['phone_number' => $cleanedPhone]);
            } else {
                $request->merge(['phone_number' => null]);
            }
        }

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'min:3',
                'max:70',
                'regex:/^[a-zA-Z]+(?:[\' -][a-zA-Z]+)+$/',
            ],
            'email' => [
                'required',
                'string',
                'email:rfc',
                'max:100',
                'regex:/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/',
                Rule::unique('auth_users', 'email')->ignore($user->id),
            ],
            'phone_number' => [
                'nullable',
                'string',
                'regex:/^(?:\+?251|0)(9\d{8}|7\d{8})$/',
            ],
            'role' => ['required', 'string', Rule::in($this->assignableRoleNames())],
            'plant_id' => [
                Rule::requiredIf(function () use ($request) {
                    $scope = $this->scope();
                    if ($scope->isPlant() && $scope->plantId) {
                        return false;
                    }
                    $role = $request->input('role');
                    $roleScope = config('access.scopes.' . $role, config('access.default_scope', 'plant'));
                    return $roleScope === 'plant';
                }),
                'nullable',
                'integer',
                'exists:org_plants,id',
            ],
            'is_active' => 'sometimes|boolean',
        ], [
            'name.regex' => 'Full name must contain first and last name using only letters, spaces, hyphens, and apostrophes.',
            'name.min' => 'Full name must be at least 3 characters.',
            'name.max' => 'Full name must not exceed 70 characters.',
            'email.regex' => 'Please provide a valid email address.',
            'phone_number.regex' => 'Phone number must start with +2519/09 (Ethio Telecom) or +2517/07 (Safaricom) followed by 8 digits.',
            'plant_id.required' => 'A plant is required for this role.',
            'plant_id.exists' => 'The selected plant is invalid or does not exist.',
        ]);

        $this->assertRelationInScope($validated);

        if ($request->user()->is($user)) {
            if (($validated['role'] ?? null) !== $user->getRoleNames()->first()) {
                return $this->error('You cannot change your own role.', 'role');
            }
            if (array_key_exists('is_active', $validated) && ! $validated['is_active']) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'You cannot deactivate your own account.',
                ], 403);
            }
        }

        if ($this->scope()->isPlant() && $this->scope()->plantId) {
            $validated['plant_id'] = $this->scope()->plantId;
        }

        $this->assertPlantForRole($validated);

        $newPlantId = isset($validated['plant_id']) ? (int) $validated['plant_id'] : null;
        if ($user->tenant_id) {
            if ($newPlantId !== null && $newPlantId !== (int) $user->plant_id) {
                $this->quotaService->assertCanCreateStaff((int) $user->tenant_id, $newPlantId);
            }
            $this->quotaService->assertCanAssignRole(
                (int) $user->tenant_id,
                $newPlantId,
                $validated['role'],
                $user->id
            );
        }

        $roleName = $validated['role'];
        unset($validated['role']);

        $roleModel = $this->resolveAssignableRole(
            $roleName,
            $user->tenant_id ? (int) $user->tenant_id : null,
            $newPlantId ?? ($user->plant_id ? (int) $user->plant_id : null)
        );

        $user->update($validated);

        if (! $user->roles()->where('roles.id', $roleModel->id)->exists()) {
            $user->syncRoles([$roleModel]);
        }

        return response()->json(['status' => 'success', 'data' => $user->fresh(['roles', 'tenant', 'plant'])]);
    }

    public function updatePassword(Request $request, User $user): JsonResponse
    {
        $this->assertTargetManageable($user);

        $validated = $request->validate([
            'password' => 'required|string|min:8',
        ]);

        $user->update(['password' => Hash::make($validated['password'])]);

        return response()->json(['status' => 'success', 'message' => 'Password updated.']);
    }

    /**
     * Resolve the current request's data scope (falls back to global in
     * console/queue contexts where no scope is bound).
     */
    private function scope(): DataScope
    {
        return app()->bound(DataScope::class)
            ? app(DataScope::class)
            : new DataScope(DataScope::GLOBAL);
    }

    private function scopeIsGlobal(): bool
    {
        return $this->scope()->isGlobal();
    }

    /**
     * Built-in system role names the current caller may assign.
     *
     * @return array<int, string>
     */
    private function systemAssignableRoleNames(): array
    {
        $scope = $this->scope();
        $key = $scope->isGlobal() ? 'global' : ($scope->isTenant() ? 'tenant' : 'plant');
        $assignable = config("access.assignable_roles.{$key}", []);

        if ($assignable === '*') {
            return Role::where('is_system', true)
                ->where('name', '!=', 'Super Admin')
                ->orderBy('name')
                ->pluck('name')
                ->all();
        }

        return $assignable;
    }

    /**
     * Role names (system + scoped custom roles) the current caller may assign.
     *
     * @return array<int, string>
     */
    private function assignableRoleNames(): array
    {
        $names = $this->systemAssignableRoleNames();
        $scope = $this->scope();

        if ($scope->isGlobal()) {
            return $names;
        }

        $customQuery = Role::where('is_system', false)
            ->where('tenant_id', $scope->tenantId);

        if ($scope->isPlant()) {
            $customQuery->where('plant_id', $scope->plantId);
        }

        return array_values(array_unique(array_merge(
            $names,
            $customQuery->pluck('name')->all()
        )));
    }

    private function resolveAssignableRole(string $name, ?int $tenantId, ?int $plantId): Role
    {
        $systemRole = Role::where('is_system', true)->where('name', $name)->first();
        if ($systemRole) {
            return $systemRole;
        }

        $customRole = Role::where('is_system', false)
            ->where('name', $name)
            ->where('tenant_id', $tenantId)
            ->when($plantId !== null, fn ($q) => $q->where('plant_id', $plantId))
            ->first();

        if (! $customRole) {
            abort(response()->json([
                'status' => 'error',
                'message' => 'The selected role is not available for this plant.',
            ], 422));
        }

        return $customRole;
    }

    /**
     * Plant-scope roles must have a plant, otherwise their data scope
     * silently widens to the whole company.
     */
    private function assertPlantForRole(array $validated): void
    {
        $role = $validated['role'] ?? null;

        if ($role === null) {
            return;
        }

        $scope = config('access.scopes.' . $role, config('access.default_scope', 'plant'));

        if ($scope === 'plant' && empty($validated['plant_id'])) {
            abort(response()->json([
                'status' => 'error',
                'message' => 'A plant is required for this role.',
                'errors' => ['plant_id' => ['A plant is required for this role.']],
            ], 422));
        }
    }

    /**
     * Ensure a tenant-scoped manager cannot touch users holding roles beyond
     * their own assignable set (e.g. a peer Company Manager or Super Admin).
     */
    private function assertTargetManageable(User $user): void
    {
        if ($user->hasRole('Super Admin')) {
            abort(response()->json([
                'status' => 'error',
                'message' => 'Super Admin accounts cannot be managed from this screen.',
            ], 403));
        }

        if ($this->scopeIsGlobal()) {
            return;
        }

        $allowed = $this->assignableRoleNames();
        $targetRoles = $user->getRoleNames();

        if ($targetRoles->contains(fn ($name) => ! in_array($name, $allowed, true))) {
            abort(response()->json([
                'status' => 'error',
                'message' => 'You are not allowed to manage this user.',
            ], 403));
        }
    }

    /**
     * Validate that referenced plant/department records fall within the
     * caller's data scope (models are tenant/plant scoped automatically).
     *
     * @param  array<string, mixed>  $validated
     */
    private function assertRelationInScope(array $validated): void
    {
        if (! $this->scopeIsGlobal()) {
            $this->assertModelInScope(Plant::class, $validated['plant_id'] ?? null, 'plant_id');
            $this->assertModelInScope(Department::class, $validated['department_id'] ?? null, 'department_id');
        }
    }

    /**
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $model
     */
    private function assertModelInScope(string $model, mixed $id, string $field): void
    {
        if (empty($id)) {
            return;
        }

        if (! $model::whereKey($id)->exists()) {
            abort(response()->json([
                'status' => 'error',
                'message' => 'The selected record is outside your scope.',
                'errors' => [$field => ['The selected value is invalid.']],
            ], 422));
        }
    }

    /**
     * Soft-delete a user into the Recycle Bin and revoke active tokens.
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        if ((int) $request->user()->id === (int) $user->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'You cannot delete your own account.',
            ], 422);
        }

        $user->tokens()->delete();
        $user->update(['is_active' => false]);
        $user->delete();

        return response()->json([
            'status' => 'success',
            'message' => "{$user->name} moved to Recycle Bin.",
        ]);
    }
}
