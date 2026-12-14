<?php

namespace App\Modules\Organization\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Organization\Models\SubscriptionPlan;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\TenantSubscription;
use App\Modules\Organization\Services\SubscriptionQuotaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TenantSubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionQuotaService $quotaService
    ) {
    }

    /**
     * List all companies with their subscription configuration and live per-plant usage.
     * Super Admin only.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Tenant::with('subscription')->orderBy('company_name');

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($builder) use ($like) {
                $builder->where('company_name', 'like', $like)
                    ->orWhere('industry_type', 'like', $like)
                    ->orWhereHas('subscription', fn ($sub) => $sub->where('plan_name', 'like', $like));
            });
        }

        $status = $request->query('status');
        if (in_array($status, ['active', 'trial', 'suspended'], true)) {
            $query->whereHas('subscription', fn ($sub) => $sub->where('status', $status));
        } elseif ($status === 'unlimited') {
            $query->whereDoesntHave('subscription');
        }

        $perPage = (int) $request->query('per_page', 10);
        $perPage = max(1, min($perPage, 100));

        $paginated = $query->paginate($perPage);
        $items = $paginated->getCollection()
            ->map(fn (Tenant $tenant) => $this->quotaService->getUsageSummary($tenant))
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => $items,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'from' => $paginated->firstItem(),
                'to' => $paginated->lastItem(),
                'stats' => $this->subscriptionStats(),
            ],
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function subscriptionStats(): array
    {
        $total = Tenant::count();
        $active = TenantSubscription::where('status', TenantSubscription::STATUS_ACTIVE)->count();
        $trial = TenantSubscription::where('status', TenantSubscription::STATUS_TRIAL)->count();
        $suspended = TenantSubscription::where('status', TenantSubscription::STATUS_SUSPENDED)->count();

        return [
            'total' => $total,
            'active' => $active,
            'trial' => $trial,
            'suspended' => $suspended,
            'unlimited' => max(0, $total - ($active + $trial + $suspended)),
        ];
    }

    /**
     * Create or update a company's subscription & quota limits.
     * Super Admin only.
     */
    public function upsert(Request $request, int $tenantId): JsonResponse
    {
        $tenant = Tenant::findOrFail($tenantId);

        $validated = $request->validate([
            'subscription_plan_id' => ['nullable', 'integer', 'exists:org_subscription_plans,id'],
            'plan_name' => ['required_without:subscription_plan_id', 'nullable', 'string', 'max:80'],
            'status' => ['required', Rule::in([
                TenantSubscription::STATUS_ACTIVE,
                TenantSubscription::STATUS_TRIAL,
                TenantSubscription::STATUS_SUSPENDED,
            ])],
            'max_plants' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_staff_per_plant' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_roles_per_plant' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'max_assets_per_plant' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'max_spare_parts_per_plant' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $plan = ! empty($validated['subscription_plan_id'])
            ? SubscriptionPlan::findOrFail($validated['subscription_plan_id'])
            : null;

        $attributes = $plan ? [
            'subscription_plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'max_plants' => $plan->max_plants,
            'max_staff_per_plant' => $plan->max_staff_per_plant,
            'max_roles_per_plant' => $plan->max_roles_per_plant,
            'max_assets_per_plant' => $plan->max_assets_per_plant,
            'max_spare_parts_per_plant' => $plan->max_spare_parts_per_plant,
        ] : [
            'subscription_plan_id' => null,
            'plan_name' => $validated['plan_name'],
            'max_plants' => $validated['max_plants'] ?? null,
            'max_staff_per_plant' => $validated['max_staff_per_plant'] ?? null,
            'max_roles_per_plant' => $validated['max_roles_per_plant'] ?? null,
            'max_assets_per_plant' => $validated['max_assets_per_plant'] ?? null,
            'max_spare_parts_per_plant' => $validated['max_spare_parts_per_plant'] ?? null,
        ];

        TenantSubscription::updateOrCreate(
            ['tenant_id' => $tenant->id],
            [
                ...$attributes,
                'status' => $validated['status'],
                'starts_at' => $validated['starts_at'] ?? null,
                'ends_at' => $validated['ends_at'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'updated_by' => $request->user()?->id,
            ]
        );

        $tenant->load('subscription');

        return response()->json([
            'status' => 'success',
            'message' => "Subscription updated for {$tenant->company_name}.",
            'data' => $this->quotaService->getUsageSummary($tenant),
        ]);
    }

    /**
     * Remove a company's subscription record (reverts company to unlimited defaults).
     * Super Admin only.
     */
    public function destroy(int $tenantId): JsonResponse
    {
        $tenant = Tenant::findOrFail($tenantId);
        TenantSubscription::where('tenant_id', $tenant->id)->delete();
        $tenant->unsetRelation('subscription');

        return response()->json([
            'status' => 'success',
            'message' => "Subscription limits removed for {$tenant->company_name} (now unlimited).",
            'data' => $this->quotaService->getUsageSummary($tenant),
        ]);
    }

    /**
     * Return the current user's company subscription & per-plant usage summary.
     */
    public function myUsage(Request $request): JsonResponse
    {
        $user = $request->user();
        $scope = app()->bound(DataScope::class) ? app(DataScope::class) : null;
        $tenantId = $user?->tenant_id ?? $scope?->tenantId;

        if (! $tenantId) {
            return response()->json([
                'status' => 'success',
                'data' => null,
            ]);
        }

        $tenant = Tenant::with('subscription')->findOrFail($tenantId);
        $plantId = ($scope && $scope->isPlant() && $scope->plantId)
            ? (int) $scope->plantId
            : null;

        return response()->json([
            'status' => 'success',
            'data' => $this->quotaService->getUsageSummary($tenant, $plantId),
        ]);
    }
}

