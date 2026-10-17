<?php

namespace App\Modules\Auth\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Plant;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = User::with(['tenant', 'plant', 'roles']);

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

        // Shift roster filters: restrict to staff assigned (or not assigned) on a date.
        $workDate = $request->query('work_date');
        $shiftTemplateId = $request->query('shift_template_id');
        $unassigned = filter_var($request->query('unassigned'), FILTER_VALIDATE_BOOLEAN);

        if ($unassigned && is_string($workDate) && $workDate !== '') {
            $query->whereDoesntHave('shiftSchedules', fn ($builder) => $builder->whereDate('work_date', $workDate));
        } elseif ($shiftTemplateId) {
            $query->whereHas('shiftSchedules', function ($builder) use ($shiftTemplateId, $workDate) {
                $builder->where('shift_template_id', $shiftTemplateId);
                if (is_string($workDate) && $workDate !== '') {
                    $builder->whereDate('work_date', $workDate);
                }
            });
        }

        $status = $request->query('status');
        if ($status === 'active' || $status === 'inactive') {
            $query->where('is_active', $status === 'active');
        }

        $perPage = (int) $request->query('per_page', 10);
        $perPage = max(1, min($perPage, 100));

        $users = $query->orderBy('name')->paginate($perPage);

        $users->through(fn ($user) => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone_number' => $user->phone_number,
            'is_active' => $user->is_active,
            'tenant' => $user->tenant ? ['id' => $user->tenant->id, 'name' => $user->tenant->company_name] : null,
            'plant' => $user->plant ? ['id' => $user->plant->id, 'name' => $user->plant->plant_name] : null,
            'roles' => $user->roles->map(fn ($role) => ['id' => $role->id, 'name' => $role->name])->values(),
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
        $total = User::count();
        $active = User::where('is_active', true)->count();
        $managerRole = $this->scopeIsGlobal() ? 'Company Manager' : 'Plant Manager';

        return [
            'total' => $total,
            'active' => $active,
            'inactive' => $total - $active,
            'managers' => User::whereHas('roles', fn ($role) => $role->where('name', $managerRole))->count(),
        ];
    }

    /**
     * Role catalog (with granted permissions) that the caller may assign.
     */
    public function roles(): JsonResponse
    {
        $roles = Role::with('permissions')
            ->whereIn('name', $this->assignableRoleNames())
            ->orderBy('name')
            ->get()
            ->map(fn ($role) => [
                'id' => $role->id,
                'name' => $role->name,
                'permissions' => $role->permissions->pluck('name')->values(),
            ]);

        return response()->json(['status' => 'success', 'data' => $roles]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:auth_users,email',
            'password' => 'required|string|min:8',
            'phone_number' => 'nullable|string|max:20',
            'role' => ['required', 'string', Rule::in($this->assignableRoleNames())],
            'plant_id' => 'nullable|integer|exists:org_plants,id',
            'department_id' => 'nullable|integer|exists:org_departments,id',
            'tenant_id' => 'nullable|integer|exists:org_tenants,id',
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

        $role = $validated['role'];
        unset($validated['role']);

        $validated['password'] = Hash::make($validated['password']);

        $user = User::create($validated);
        $user->assignRole($role);

        return response()->json(['status' => 'success', 'data' => $user], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $this->assertTargetManageable($user);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', Rule::unique('auth_users', 'email')->ignore($user->id)],
            'phone_number' => 'nullable|string|max:20',
            'role' => ['required', 'string', Rule::in($this->assignableRoleNames())],
            'plant_id' => 'nullable|integer|exists:org_plants,id',
            'is_active' => 'sometimes|boolean',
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

        $role = $validated['role'];
        unset($validated['role']);

        $user->update($validated);

        if (! $user->hasRole($role)) {
            $user->syncRoles([$role]);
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
     * Role names the current caller may assign to users.
     *
     * @return array<int, string>
     */
    private function assignableRoleNames(): array
    {
        $scope = $this->scope();
        $key = $scope->isGlobal() ? 'global' : ($scope->isTenant() ? 'tenant' : 'plant');
        $assignable = config("access.assignable_roles.{$key}", []);

        if ($assignable === '*') {
            return Role::orderBy('name')->pluck('name')->all();
        }

        return $assignable;
    }

    /**
     * Ensure a tenant-scoped manager cannot touch users holding roles beyond
     * their own assignable set (e.g. a peer Company Manager or Super Admin).
     */
    private function assertTargetManageable(User $user): void
    {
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
}
