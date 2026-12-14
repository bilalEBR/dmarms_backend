<?php

namespace App\Modules\Organization\Services;

use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\User;
use App\Modules\Inventory\Models\SparePart;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\TenantSubscription;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SubscriptionQuotaService
{
    public function getSubscription(int $tenantId): ?TenantSubscription
    {
        return TenantSubscription::where('tenant_id', $tenantId)->first();
    }

    public function assertSubscriptionActive(int $tenantId): ?TenantSubscription
    {
        $subscription = $this->getSubscription($tenantId);
        if (! $subscription) {
            return null;
        }

        if ($subscription->status === TenantSubscription::STATUS_SUSPENDED) {
            $this->fail('Your company subscription is currently suspended. Contact Super Admin.');
        }

        if ($subscription->ends_at && $subscription->ends_at->lt(Carbon::today())) {
            $this->fail(
                "Your company subscription expired on {$subscription->ends_at->toDateString()}. Contact Super Admin to renew."
            );
        }

        return $subscription;
    }

    public function assertCanCreatePlant(int $tenantId): void
    {
        $subscription = $this->assertSubscriptionActive($tenantId);
        if (! $subscription || $subscription->max_plants === null) {
            return;
        }

        $current = Plant::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->count();

        if ($current >= $subscription->max_plants) {
            $this->fail(
                "Plant limit reached ({$current}/{$subscription->max_plants}) for your subscription plan. Contact Super Admin to upgrade."
            );
        }
    }

    public function assertCanCreateStaff(int $tenantId, ?int $plantId): void
    {
        $subscription = $this->assertSubscriptionActive($tenantId);
        if (! $subscription || $plantId === null || $subscription->max_staff_per_plant === null) {
            return;
        }

        $current = User::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('plant_id', $plantId)
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'Super Admin'))
            ->count();

        if ($current >= $subscription->max_staff_per_plant) {
            $this->fail(
                "Staff limit reached ({$current}/{$subscription->max_staff_per_plant}) for this plant. Contact Super Admin to upgrade."
            );
        }
    }

    public function assertCanAssignRole(
        int $tenantId,
        ?int $plantId,
        string $roleName,
        ?int $ignoreUserId = null
    ): void {
        $subscription = $this->assertSubscriptionActive($tenantId);
        if (! $subscription || $plantId === null || $subscription->max_roles_per_plant === null) {
            return;
        }

        $existingRoles = $this->distinctPlantRoles($tenantId, $plantId, $ignoreUserId);

        if (in_array($roleName, $existingRoles, true)) {
            return;
        }

        $currentCount = count($existingRoles);
        if ($currentCount >= $subscription->max_roles_per_plant) {
            $this->fail(
                "Role limit reached ({$currentCount}/{$subscription->max_roles_per_plant} distinct roles) for this plant. Contact Super Admin to upgrade."
            );
        }
    }

    public function assertCanCreateAsset(int $tenantId, ?int $plantId): void
    {
        $subscription = $this->assertSubscriptionActive($tenantId);
        if (! $subscription || $plantId === null || $subscription->max_assets_per_plant === null) {
            return;
        }

        $current = AssetItem::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('plant_id', $plantId)
            ->count();

        if ($current >= $subscription->max_assets_per_plant) {
            $this->fail(
                "Asset limit reached ({$current}/{$subscription->max_assets_per_plant}) for this plant. Contact Super Admin to upgrade."
            );
        }
    }

    public function assertCanCreateSparePart(int $tenantId, ?int $plantId): void
    {
        $subscription = $this->assertSubscriptionActive($tenantId);
        if (! $subscription || $plantId === null || $subscription->max_spare_parts_per_plant === null) {
            return;
        }

        $current = SparePart::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('plant_id', $plantId)
            ->count();

        if ($current >= $subscription->max_spare_parts_per_plant) {
            $this->fail(
                "Spare part limit reached ({$current}/{$subscription->max_spare_parts_per_plant}) for this plant. Contact Super Admin to upgrade."
            );
        }
    }

    public function getUsageSummary(Tenant $tenant, ?int $plantId = null): array
    {
        $subscription = $tenant->subscription ?? $this->getSubscription($tenant->id);

        $plantsQuery = Plant::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderBy('plant_name');

        if ($plantId !== null) {
            $plantsQuery->where('id', $plantId);
        }

        $plants = $plantsQuery->get(['id', 'plant_name', 'code', 'is_active']);

        $staffQuery = User::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereNotNull('plant_id')
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'Super Admin'));
        if ($plantId !== null) {
            $staffQuery->where('plant_id', $plantId);
        }
        $staffByPlant = $staffQuery
            ->select('plant_id', DB::raw('COUNT(*) as total'))
            ->groupBy('plant_id')
            ->pluck('total', 'plant_id');

        $assetsQuery = AssetItem::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereNotNull('plant_id');
        if ($plantId !== null) {
            $assetsQuery->where('plant_id', $plantId);
        }
        $assetsByPlant = $assetsQuery
            ->select('plant_id', DB::raw('COUNT(*) as total'))
            ->groupBy('plant_id')
            ->pluck('total', 'plant_id');

        $partsQuery = SparePart::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereNotNull('plant_id');
        if ($plantId !== null) {
            $partsQuery->where('plant_id', $plantId);
        }
        $partsByPlant = $partsQuery
            ->select('plant_id', DB::raw('COUNT(*) as total'))
            ->groupBy('plant_id')
            ->pluck('total', 'plant_id');

        $plantBreakdowns = $plants->map(function (Plant $plant) use ($tenant, $staffByPlant, $assetsByPlant, $partsByPlant) {
            $roles = $this->distinctPlantRoles($tenant->id, $plant->id);

            return [
                'plant_id' => $plant->id,
                'plant_name' => $plant->plant_name,
                'code' => $plant->code,
                'is_active' => (bool) $plant->is_active,
                'staff_count' => (int) ($staffByPlant[$plant->id] ?? 0),
                'roles_count' => count($roles),
                'roles' => $roles,
                'assets_count' => (int) ($assetsByPlant[$plant->id] ?? 0),
                'spare_parts_count' => (int) ($partsByPlant[$plant->id] ?? 0),
            ];
        })->values();

        return [
            'tenant' => [
                'id' => $tenant->id,
                'company_name' => $tenant->company_name,
                'industry_type' => $tenant->industry_type,
                'is_active' => (bool) $tenant->is_active,
                'logo_url' => $tenant->logo_url,
            ],
            'subscription' => $subscription ? [
                'id' => $subscription->id,
                'tenant_id' => $subscription->tenant_id,
                'subscription_plan_id' => $subscription->subscription_plan_id,
                'plan_name' => $subscription->plan_name,
                'status' => $subscription->status,
                'max_plants' => $subscription->max_plants,
                'max_staff_per_plant' => $subscription->max_staff_per_plant,
                'max_roles_per_plant' => $subscription->max_roles_per_plant,
                'max_assets_per_plant' => $subscription->max_assets_per_plant,
                'max_spare_parts_per_plant' => $subscription->max_spare_parts_per_plant,
                'starts_at' => $subscription->starts_at?->format('Y-m-d'),
                'ends_at' => $subscription->ends_at?->format('Y-m-d'),
                'notes' => $subscription->notes,
                'updated_at' => $subscription->updated_at?->toISOString(),
            ] : null,
            'usage' => [
                'plants_count' => $plants->count(),
                'total_staff' => (int) $plantBreakdowns->sum('staff_count'),
                'total_assets' => (int) $plantBreakdowns->sum('assets_count'),
                'total_spare_parts' => (int) $plantBreakdowns->sum('spare_parts_count'),
                'plants' => $plantBreakdowns,
            ],
        ];
    }

    /**
     * @return string[]
     */
    private function distinctPlantRoles(int $tenantId, int $plantId, ?int $ignoreUserId = null): array
    {
        $query = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->join('auth_users', 'auth_users.id', '=', 'model_has_roles.model_id')
            ->where('model_has_roles.model_type', User::class)
            ->where('auth_users.tenant_id', $tenantId)
            ->where('auth_users.plant_id', $plantId)
            ->where('roles.name', '!=', 'Super Admin');

        if ($ignoreUserId !== null) {
            $query->where('auth_users.id', '!=', $ignoreUserId);
        }

        return $query->distinct()->pluck('roles.name')->values()->all();
    }

    private function fail(string $message): never
    {
        throw new HttpException(422, $message);
    }
}

