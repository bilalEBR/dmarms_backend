<?php

namespace App\Modules\Organization\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use App\Modules\Organization\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

class TenantController extends Controller
{
    public function managedIndex(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'in:all,active,inactive'],
        ]);

        $query = Tenant::query()
            ->with('city')
            ->withCount(['plants', 'departments']);

        if (($validated['status'] ?? 'all') !== 'all') {
            $query->where('is_active', $validated['status'] === 'active');
        }

        $search = trim($validated['search'] ?? '');
        if ($search !== '') {
            $query->where(function ($query) use ($search): void {
                $query->where('company_name', 'like', "%{$search}%")
                    ->orWhere('industry_type', 'like', "%{$search}%")
                    ->orWhereHas('city', fn ($cityQuery) => $cityQuery->where('name', 'like', "%{$search}%"));
            });
        }

        $tenants = $query
            ->orderBy('company_name')
            ->paginate($validated['per_page'] ?? 10);

        $managers = User::query()
            ->whereIn('tenant_id', $tenants->getCollection()->pluck('id'))
            ->whereHas('roles', fn ($query) => $query->where('name', 'Company Manager'))
            ->get(['id', 'tenant_id', 'name', 'email', 'phone_number', 'is_active'])
            ->groupBy('tenant_id');

        $data = $tenants->getCollection()->map(function (Tenant $tenant) use ($managers): array {
            return [
                ...$tenant->toArray(),
                'managers_count' => $managers->get($tenant->id, collect())->count(),
                'managers' => $managers->get($tenant->id, collect())
                    ->map(fn (User $manager): array => $manager->only([
                        'id',
                        'name',
                        'email',
                        'phone_number',
                        'is_active',
                    ]))
                    ->values()
                    ->all(),
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'meta' => [
                'current_page' => $tenants->currentPage(),
                'last_page' => $tenants->lastPage(),
                'per_page' => $tenants->perPage(),
                'total' => $tenants->total(),
                'from' => $tenants->firstItem(),
                'to' => $tenants->lastItem(),
                'stats' => [
                    'total' => Tenant::count(),
                    'active' => Tenant::where('is_active', true)->count(),
                    'inactive' => Tenant::where('is_active', false)->count(),
                    'managers' => User::whereHas('roles', fn ($query) => $query->where('name', 'Company Manager'))->count(),
                ],
            ],
        ]);
    }

    public function index(): JsonResponse
    {
        $query = Tenant::with('city')->where('is_active', true);

        if (app()->bound(DataScope::class)) {
            $scope = app(DataScope::class);

            if (! $scope->isGlobal() && $scope->tenantId) {
                $query->where('id', $scope->tenantId);
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->get()
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'company_name' => ['required', 'string', 'max:255'],
            'industry_type' => ['required', 'string', 'max:255'],
            'city_id' => ['required', 'integer', 'exists:org_cities,id'],
            'is_active' => ['sometimes', 'boolean'],
            'managers' => ['sometimes', 'array'],
            'managers.*.name' => ['required', 'string', 'max:255'],
            'managers.*.email' => ['required', 'email', 'max:255', 'unique:auth_users,email'],
            'managers.*.password' => ['required', 'string', 'min:6'],
            'managers.*.phone_number' => ['nullable', 'string', 'max:30'],
        ]);

        $tenant = DB::transaction(function () use ($validated): Tenant {
            $tenant = Tenant::create([
                'company_name' => $validated['company_name'],
                'industry_type' => $validated['industry_type'],
                'city_id' => $validated['city_id'],
                'is_active' => $validated['is_active'] ?? true,
            ]);

            if (! empty($validated['managers'])) {
                $role = Role::firstOrCreate([
                    'name' => 'Company Manager',
                    'guard_name' => 'web',
                ]);

                foreach ($validated['managers'] as $managerData) {
                    $manager = User::create([
                        'tenant_id' => $tenant->id,
                        'name' => $managerData['name'],
                        'email' => $managerData['email'],
                        'password' => $managerData['password'],
                        'phone_number' => $managerData['phone_number'] ?? null,
                        'is_active' => true,
                    ]);
                    $manager->assignRole($role);
                }
            }

            return $tenant;
        });

        $tenant->load('city');
        $managers = User::query()
            ->where('tenant_id', $tenant->id)
            ->whereHas('roles', fn ($query) => $query->where('name', 'Company Manager'))
            ->get(['id', 'name', 'email', 'phone_number', 'is_active']);

        return response()->json([
            'status' => 'success',
            'message' => 'Company created successfully.',
            'data' => [
                ...$tenant->toArray(),
                'plants_count' => 0,
                'departments_count' => 0,
                'managers_count' => $managers->count(),
                'managers' => $managers,
            ],
        ], 201);
    }
}