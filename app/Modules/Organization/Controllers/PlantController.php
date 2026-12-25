<?php

namespace App\Modules\Organization\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Services\SubscriptionQuotaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlantController extends Controller
{
    public function __construct(
        private readonly SubscriptionQuotaService $quotaService
    ) {
    }
    /**
     * Lightweight active plant directory (used by dashboards & dropdowns).
     */
    public function index(): JsonResponse
    {
        $plants = Plant::with(['tenant', 'city'])->where('is_active', true)->get();

        return response()->json([
            'status' => 'success',
            'data' => $plants
        ]);
    }

    /**
     * Full plant registry for administration (includes inactive plants).
     * Results are automatically confined to the caller's DataScope.
     */
    public function manage(Request $request): JsonResponse
    {
        $query = Plant::with(['tenant', 'city', 'managers'])
            ->withCount('departments');

        $search = trim((string) $request->query('search', ''));

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $like = '%' . $search . '%';

                $builder->where('plant_name', 'like', $like)
                    ->orWhere('code', 'like', $like)
                    ->orWhereHas('tenant', fn ($tenant) => $tenant->where('company_name', 'like', $like))
                    ->orWhereHas('city', fn ($city) => $city->where('name', 'like', $like));
            });
        }

        $status = $request->query('status');

        if (in_array($status, ['active', 'inactive'], true)) {
            $query->where('is_active', $status === 'active');
        }

        $perPage = (int) $request->query('per_page', 10);
        $perPage = max(1, min($perPage, 100));

        $plants = $query->orderBy('plant_name')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $plants->items(),
            'meta' => [
                'current_page' => $plants->currentPage(),
                'last_page' => $plants->lastPage(),
                'per_page' => $plants->perPage(),
                'total' => $plants->total(),
                'from' => $plants->firstItem(),
                'to' => $plants->lastItem(),
                'stats' => $this->plantStats(),
            ],
        ]);
    }

    /**
     * Plant aggregates for the manager summary strip (respects data scope).
     *
     * @return array<string, int>
     */
    private function plantStats(): array
    {
        $total = Plant::count();
        $active = Plant::where('is_active', true)->count();

        return [
            'total' => $total,
            'active' => $active,
            'inactive' => $total - $active,
            'managers' => User::whereHas('roles', fn ($role) => $role->where('name', 'Plant Manager'))->count(),
        ];
    }

    public function show(int $id): JsonResponse
    {
        $plant = Plant::with(['tenant', 'city', 'managers'])
            ->withCount('departments')
            ->findOrFail($id);

        return response()->json(['status' => 'success', 'data' => $plant]);
    }

    public function store(Request $request): JsonResponse
    {
        $scope = app()->bound(DataScope::class) ? app(DataScope::class) : null;
        $tenantScoped = $scope && ! $scope->isGlobal() && $scope->tenantId;

        $rules = [
            'plant_name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:255', 'unique:org_plants,code'],
            'city_id' => ['required', 'exists:org_cities,id'],
            'is_active' => ['boolean'],
            'managers' => ['array'],
            'managers.*.name' => ['required', 'string', 'max:255'],
            'managers.*.email' => ['required', 'email', 'unique:auth_users,email'],
            'managers.*.password' => ['required', 'string', 'min:6'],
            'managers.*.phone_number' => ['nullable', 'string', 'max:50'],
        ];

        if (! $tenantScoped) {
            $rules['tenant_id'] = ['required', 'exists:org_tenants,id'];
        }

        $validated = $request->validate($rules);

        $tenantId = $tenantScoped ? (int) $scope->tenantId : (int) $validated['tenant_id'];

        $this->quotaService->assertCanCreatePlant($tenantId);

        $plant = Plant::create([
            'tenant_id' => $tenantId,
            'plant_name' => $validated['plant_name'],
            'code' => $validated['code'],
            'city_id' => $validated['city_id'],
            'is_active' => $validated['is_active'] ?? true,
        ]);

        foreach ($validated['managers'] ?? [] as $manager) {
            $this->createPlantManager($tenantId, $plant->id, $manager);
        }

        $plant->load(['tenant', 'city', 'managers'])->loadCount('departments');

        return response()->json(['status' => 'success', 'data' => $plant], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $plant = Plant::findOrFail($id);

        $validated = $request->validate([
            'plant_name' => ['sometimes', 'required', 'string', 'max:255'],
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('org_plants', 'code')->ignore($plant->id),
            ],
            'city_id' => ['sometimes', 'required', 'exists:org_cities,id'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $plant->update($validated);
        $plant->load(['tenant', 'city', 'managers'])->loadCount('departments');

        return response()->json(['status' => 'success', 'data' => $plant]);
    }

    /**
     * Soft-deactivate a plant (preserves historical records).
     */
    public function destroy(int $id): JsonResponse
    {
        $plant = Plant::findOrFail($id);
        $plant->update(['is_active' => false]);
        $plant->delete();
        $plant->load(['tenant', 'city', 'managers'])->loadCount('departments');

        return response()->json(['status' => 'success', 'data' => $plant]);
    }

    public function addManager(Request $request, int $id): JsonResponse
    {
        $plant = Plant::findOrFail($id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:auth_users,email'],
            'password' => ['required', 'string', 'min:6'],
            'phone_number' => ['nullable', 'string', 'max:50'],
        ]);

        $manager = $this->createPlantManager($plant->tenant_id, $plant->id, $validated);

        return response()->json(['status' => 'success', 'data' => $manager], 201);
    }

    public function updateManager(Request $request, int $id, int $managerId): JsonResponse
    {
        $plant = Plant::findOrFail($id);
        $manager = $this->resolveManager($plant->id, $managerId);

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

    private function resolveManager(int $plantId, int $managerId): User
    {
        return User::where('plant_id', $plantId)
            ->whereKey($managerId)
            ->whereHas('roles', fn ($query) => $query->where('name', 'Plant Manager'))
            ->firstOrFail();
    }

    private function createPlantManager(int $tenantId, int $plantId, array $data): User
    {
        $this->quotaService->assertCanCreateStaff($tenantId, $plantId);
        $this->quotaService->assertCanAssignRole($tenantId, $plantId, 'Plant Manager');

        $manager = User::create([
            'tenant_id' => $tenantId,
            'plant_id' => $plantId,
            'name' => $data['name'],
            'email' => $data['email'],
            'phone_number' => $data['phone_number'] ?? null,
            'password' => $data['password'],
            'is_active' => true,
        ]);

        $manager->assignRole('Plant Manager');

        return $manager;
    }
}
