<?php

namespace App\Modules\Organization\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Foundation\Uploads\ImageStorage;
use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use App\Modules\Organization\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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
    public function manage(Request $request): JsonResponse
    {
        $query = Tenant::with(['city', 'managers'])
            ->withCount(['plants', 'departments', 'managers']);

        $search = trim((string) $request->query('search', ''));

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $like = '%' . $search . '%';

                $builder->where('company_name', 'like', $like)
                    ->orWhere('industry_type', 'like', $like)
                    ->orWhereHas('city', fn ($city) => $city->where('name', 'like', $like));
            });
        }

        $status = $request->query('status');

        if (in_array($status, ['active', 'inactive'], true)) {
            $query->where('is_active', $status === 'active');
        }

        $perPage = (int) $request->query('per_page', 10);
        $perPage = max(1, min($perPage, 100));

        $tenants = $query->orderBy('company_name')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $tenants->items(),
            'meta' => [
                'current_page' => $tenants->currentPage(),
                'last_page' => $tenants->lastPage(),
                'per_page' => $tenants->perPage(),
                'total' => $tenants->total(),
                'from' => $tenants->firstItem(),
                'to' => $tenants->lastItem(),
                'stats' => $this->tenantStats(),
            ],
        ]);
    }

    /**
     * Global (unfiltered) company aggregates for dashboard summaries.
     *
     * @return array<string, int>
     */
    private function tenantStats(): array
    {
        $total = Tenant::count();
        $active = Tenant::where('is_active', true)->count();

        return [
            'total' => $total,
            'active' => $active,
            'inactive' => $total - $active,
            'managers' => User::whereHas('roles', fn ($role) => $role->where('name', 'Company Manager'))->count(),
        ];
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
        $tenant->delete();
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

    public function updateManager(Request $request, int $id, int $managerId): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $manager = $this->resolveManager($tenant->id, $managerId);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'email',
                Rule::unique('auth_users', 'email')->ignore($manager->id),
            ],
            'password' => ['nullable', 'string', 'min:6'],
            'phone_number' => ['nullable', 'string', 'max:50'],
        ]);

        $manager->name = $validated['name'];
        $manager->email = $validated['email'];
        $manager->phone_number = $validated['phone_number'] ?? null;

        if (! empty($validated['password'])) {
            $manager->password = $validated['password'];
        }

        $manager->save();

        return response()->json(['status' => 'success', 'data' => $manager]);
    }

    public function updateLogo(Request $request, int $id, ImageStorage $storage): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $this->authorizeLogoManagement($request, $tenant);

        $request->validate([
            'logo' => ['required', 'image', 'mimes:jpeg,png,jpg,webp', 'max:3072'],
        ]);

        $tenant->logo_path = $storage->replace(
            $tenant->logo_path,
            $request->file('logo'),
            'logo'
        );
        $tenant->save();
        $tenant->load('city')->loadCount(['plants', 'departments', 'managers']);

        return response()->json([
            'status' => 'success',
            'message' => 'Organization logo updated successfully.',
            'data' => $tenant,
        ]);
    }

    public function deleteLogo(Request $request, int $id, ImageStorage $storage): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $this->authorizeLogoManagement($request, $tenant);

        if ($tenant->logo_path) {
            $storage->delete($tenant->logo_path);
            $tenant->logo_path = null;
            $tenant->save();
        }

        $tenant->load('city')->loadCount(['plants', 'departments', 'managers']);

        return response()->json([
            'status' => 'success',
            'message' => 'Organization logo removed successfully.',
            'data' => $tenant,
        ]);
    }

    private function authorizeLogoManagement(Request $request, Tenant $tenant): void
    {
        $user = $request->user();

        if (! $user) {
            abort(401, 'Unauthenticated.');
        }

        if ($user->hasRole('Super Admin') || $user->can('companies.update')) {
            return;
        }

        if ($user->hasRole('Company Manager') && (int) $user->tenant_id === (int) $tenant->id) {
            return;
        }

        abort(403, 'You are not authorized to manage this organization logo.');
    }

    private function resolveManager(int $tenantId, int $managerId): User
    {
        return User::where('tenant_id', $tenantId)
            ->whereKey($managerId)
            ->whereHas('roles', fn ($query) => $query->where('name', 'Company Manager'))
            ->firstOrFail();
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
