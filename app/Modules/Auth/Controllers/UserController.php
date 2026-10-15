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
    public function index(Request $request): JsonResponse
    {
        $query = User::with(['tenant', 'plant', 'roles']);

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $like = "%{$search}%";
                $q->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone_number', 'like', $like);
            });
        }

        $role = $request->query('role');

        if ($role && $role !== 'all') {
            $query->whereHas('roles', fn ($q) => $q->where('name', $role));
        }

        $status = $request->query('status');

        if (in_array($status, ['active', 'inactive'], true)) {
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
     * Global (unfiltered) user aggregates for the admin summary strip.
     *
     * @return array<string, int>
     */
    private function userStats(): array
    {
        $total = User::count();
        $active = User::where('is_active', true)->count();

        return [
            'total' => $total,
            'active' => $active,
            'inactive' => $total - $active,
            'managers' => User::whereHas('roles', fn ($role) => $role->where('name', 'Company Manager'))->count(),
        ];
    }

    /**
     * Role catalog with their granted permissions, for the admin console.
     */
    public function roles(): JsonResponse
    {
        $roles = Role::with('permissions')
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