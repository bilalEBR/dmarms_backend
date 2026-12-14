<?php

namespace App\Modules\Organization\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Organization\Models\SubscriptionPlan;
use App\Modules\Organization\Models\TenantSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SubscriptionPlanController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SubscriptionPlan::withCount('subscriptions')->orderBy('name');

        if ($request->boolean('active_only')) {
            $query->where('is_active', true);
        }

        $status = $request->query('status');
        if (in_array($status, ['active', 'inactive'], true)) {
            $query->where('is_active', $status === 'active');
        }

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($builder) use ($like) {
                $builder->where('name', 'like', $like)
                    ->orWhere('description', 'like', $like);
            });
        }

        if ($request->has('page') || $request->has('per_page') || $request->boolean('paginate')) {
            $perPage = (int) $request->query('per_page', 10);
            $perPage = max(1, min($perPage, 100));

            $paginated = $query->paginate($perPage);

            return response()->json([
                'status' => 'success',
                'data' => $paginated->items(),
                'meta' => [
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'per_page' => $paginated->perPage(),
                    'total' => $paginated->total(),
                    'from' => $paginated->firstItem(),
                    'to' => $paginated->lastItem(),
                    'stats' => $this->planStats(),
                ],
            ]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->get(),
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function planStats(): array
    {
        $total = SubscriptionPlan::count();
        $active = SubscriptionPlan::where('is_active', true)->count();
        $assigned = TenantSubscription::whereNotNull('subscription_plan_id')->count();

        return [
            'total' => $total,
            'active' => $active,
            'inactive' => $total - $active,
            'assigned' => $assigned,
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validatePlan($request);

        $plan = SubscriptionPlan::create([
            ...$validated,
            'is_active' => $validated['is_active'] ?? true,
            'created_by' => $request->user()?->id,
        ]);

        $plan->loadCount('subscriptions');

        return response()->json([
            'status' => 'success',
            'message' => "Subscription plan '{$plan->name}' created.",
            'data' => $plan,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $plan = SubscriptionPlan::findOrFail($id);
        $validated = $this->validatePlan($request, $plan->id);

        DB::transaction(function () use ($plan, $validated) {
            $plan->update($validated);

            // Keep every company assigned to this plan in sync with the updated quotas.
            TenantSubscription::where('subscription_plan_id', $plan->id)->update([
                'plan_name' => $plan->name,
                'max_plants' => $plan->max_plants,
                'max_staff_per_plant' => $plan->max_staff_per_plant,
                'max_roles_per_plant' => $plan->max_roles_per_plant,
                'max_assets_per_plant' => $plan->max_assets_per_plant,
                'max_spare_parts_per_plant' => $plan->max_spare_parts_per_plant,
            ]);
        });

        $plan->loadCount('subscriptions');

        return response()->json([
            'status' => 'success',
            'message' => "Subscription plan '{$plan->name}' updated.",
            'data' => $plan,
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $plan = SubscriptionPlan::withCount('subscriptions')->findOrFail($id);

        if ($plan->subscriptions_count > 0) {
            return response()->json([
                'status' => 'error',
                'message' => "Cannot delete '{$plan->name}' because {$plan->subscriptions_count} company(s) are assigned to it. Reassign or unassign them first.",
            ], 422);
        }

        $plan->delete();

        return response()->json([
            'status' => 'success',
            'message' => "Subscription plan '{$plan->name}' deleted.",
        ]);
    }

    private function validatePlan(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => [
                'required',
                'string',
                'max:80',
                Rule::unique('org_subscription_plans', 'name')->ignore($ignoreId),
            ],
            'description' => ['nullable', 'string', 'max:500'],
            'max_plants' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_staff_per_plant' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_roles_per_plant' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'max_assets_per_plant' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'max_spare_parts_per_plant' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
