<?php

namespace App\Modules\Organization\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use App\Modules\Organization\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantController extends Controller
{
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

    /**
     * Full company registry for administration (includes inactive companies).
     */
    public function manage(): JsonResponse
    {
        $tenants = Tenant::with('city')
            ->withCount(['plants', 'departments', 'managers'])
            ->orderBy('company_name')
            ->get();

        return response()->json(['status' => 'success', 'data' => $tenants]);
    }

    public function show(int $id): JsonResponse
    {
        $tenant = Tenant::with(['city', 'managers'])
            ->withCount(['plants', 'departments'])
            ->findOrFail($id);

        return response()->json(['status' => 'success', 'data' => $tenant]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'company_name' => ['required', 'string', 'max:255'],
            'industry_type' => ['required', 'string', 'max:255'],
            'city_id' => ['required', 'exists:org_cities,id'],
            'is_active' => ['boolean'],
            'managers' => ['array'],
            'managers.*.name' => ['required', 'string', 'max:255'],
            'managers.*.email' => ['required', 'email', 'unique:auth_users,email'],
            'managers.*.password' => ['required', 'string', 'min:6'],
            'managers.*.phone_number' => ['nullable', 'string', 'max:50'],
        ]);

        $tenant = Tenant::create([
            'company_name' => $validated['company_name'],
            'industry_type' => $validated['industry_type'],
            'city_id' => $validated['city_id'],
            'is_active' => $validated['is_active'] ?? true,
        ]);

        foreach ($validated['managers'] ?? [] as $manager) {
            $this->createManager($tenant->id, $manager);
        }

        $tenant->load('city')->loadCount(['plants', 'departments', 'managers']);

        return response()->json(['status' => 'success', 'data' => $tenant], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);

        $validated = $request->validate([
            'company_name' => ['sometimes', 'required', 'string', 'max:255'],
            'industry_type' => ['sometimes', 'required', 'string', 'max:255'],
            'city_id' => ['sometimes', 'required', 'exists:org_cities,id'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $tenant->update($validated);
        $tenant->load('city')->loadCount(['plants', 'departments', 'managers']);

        return response()->json(['status' => 'success', 'data' => $tenant]);
    }

    /**
     * Soft-deactivate a company (preserves historical records).
     */
    public function destroy(int $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $tenant->update(['is_active' => false]);
        $tenant->load('city')->loadCount(['plants', 'departments', 'managers']);

        return response()->json(['status' => 'success', 'data' => $tenant]);
    }

    public function addManager(Request $request, int $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:auth_users,email'],
            'password' => ['required', 'string', 'min:6'],
            'phone_number' => ['nullable', 'string', 'max:50'],
        ]);

        $manager = $this->createManager($tenant->id, $validated);

        return response()->json(['status' => 'success', 'data' => $manager], 201);
    }

    private function createManager(int $tenantId, array $data): User
    {
        $manager = User::create([
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'email' => $data['email'],
            'phone_number' => $data['phone_number'] ?? null,
            'password' => $data['password'],
            'is_active' => true,
        ]);

        $manager->assignRole('Company Manager');

        return $manager;
    }
}
