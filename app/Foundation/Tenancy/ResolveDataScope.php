<?php

namespace App\Foundation\Tenancy;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the authenticated user's DataScope and binds it into the container
 * for the lifetime of the request. Registered on the API middleware group, so
 * it also runs for public endpoints (where no user is present -> no binding).
 *
 * The token is resolved directly from the Sanctum guard so the scope is
 * available to route middleware and Eloquent global scopes that run earlier
 * than the per-route `auth:sanctum` guard would normally populate it.
 */
class ResolveDataScope
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? auth('sanctum')->user();

        if ($user) {
            if (! $user->hasRole('Super Admin')) {
                if (! $user->is_active) {
                    $user->currentAccessToken()?->delete();
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Your user account is deactivated. Please contact your administrator.',
                    ], 403);
                }

                if ($user->tenant_id) {
                    $tenant = \App\Modules\Organization\Models\Tenant::withTrashed()->find($user->tenant_id);
                    if (! $tenant || $tenant->trashed()) {
                        $user->currentAccessToken()?->delete();
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Your company has been deleted. Please contact the platform administrator.',
                        ], 403);
                    }
                    if (! $tenant->is_active) {
                        $user->currentAccessToken()?->delete();
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Your company is deactivated. Please contact the platform administrator.',
                        ], 403);
                    }
                }

                if ($user->plant_id) {
                    $plantQuery = \App\Modules\Organization\Models\Plant::query();
                    if (method_exists(\App\Modules\Organization\Models\Plant::class, 'bootSoftDeletes')) {
                        $plantQuery->withTrashed();
                    }
                    $plant = $plantQuery->find($user->plant_id);
                    if (! $plant || (method_exists($plant, 'trashed') && $plant->trashed())) {
                        $user->currentAccessToken()?->delete();
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Your plant has been deleted. Please contact your company manager.',
                        ], 403);
                    }
                    if (! $plant->is_active) {
                        $user->currentAccessToken()?->delete();
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Your plant is deactivated. Please contact your company manager.',
                        ], 403);
                    }
                }
            }

            app()->instance(DataScope::class, DataScope::forUser($user));
        }

        return $next($request);
    }
}
