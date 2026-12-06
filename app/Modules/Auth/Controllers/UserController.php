<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function roles(): JsonResponse
    {
        $roles = Role::with('permissions:id,name')
            ->get(['id', 'name'])
            ->map(fn (Role $role): array => [
                'id' => $role->id,
                'name' => $role->name,
                'permissions' => $role->permissions->pluck('name')->values(),
            ]);

        return response()->json(['status' => 'success', 'data' => $roles]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'role' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'in:all,active,inactive'],
            'tenant_id' => ['sometimes', 'nullable', 'integer', 'exists:org_tenants,id'],
            'plant_id' => ['sometimes', 'nullable', 'integer', 'exists:org_plants,id'],
        ]);

        $query = User::with(['tenant', 'plant', 'roles']);

        if (($validated['status'] ?? 'all') !== 'all') {
            $query->where('is_active', $validated['status'] === 'active');
        }

        if (! empty($validated['role'])) {
            $query->whereHas('roles', fn ($roleQuery) => $roleQuery->where('name', $validated['role']));
        }

        foreach (['tenant_id', 'plant_id'] as $scopeColumn) {
            if (isset($validated[$scopeColumn])) {
                $query->where($scopeColumn, $validated[$scopeColumn]);
            }
        }

        $search = trim($validated['search'] ?? '');
        if ($search !== '') {
            $query->where(function ($searchQuery) use ($search): void {
                $searchQuery->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone_number', 'like', "%{$search}%");
            });
        }

        $users = $query
            ->orderBy('name')
            ->paginate($validated['per_page'] ?? 10);

        $data = $users->getCollection()->map(function (User $user): array {
            return [
                ...$user->toArray(),
                'tenant' => $user->tenant
                    ? ['id' => $user->tenant->id, 'name' => $user->tenant->company_name]
                    : null,
                'plant' => $user->plant
                    ? ['id' => $user->plant->id, 'name' => $user->plant->plant_name]
                    : null,
            ];
        });

        $visibleUsers = User::query();
        $managerRoles = ['Company Manager', 'Plant Manager', 'Technical Manager'];

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'meta' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
                'from' => $users->firstItem() ?? 0,
                'to' => $users->lastItem() ?? 0,
                'stats' => [
                    'total' => (clone $visibleUsers)->count(),
                    'active' => (clone $visibleUsers)->where('is_active', true)->count(),
                    'inactive' => (clone $visibleUsers)->where('is_active', false)->count(),
                    'managers' => (clone $visibleUsers)
                        ->whereHas('roles', fn ($roleQuery) => $roleQuery->whereIn('name', $managerRoles))
                        ->count(),
                ],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'nullable|exists:org_tenants,id',
            'plant_id' => 'nullable|exists:org_plants,id',
            'department_id' => 'nullable|exists:org_departments,id',
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:auth_users,email',
            'password' => 'required|string|min:8',
            'role' => 'required|string|exists:roles,name',
        ]);

        $validated['password'] = Hash::make($validated['password']);

        $user = User::create($validated);
        $user->assignRole($request->role);

        return response()->json(['status' => 'success', 'data' => $user], 201);
    }
}