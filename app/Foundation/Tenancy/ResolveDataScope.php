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
            app()->instance(DataScope::class, DataScope::forUser($user));
        }

        return $next($request);
    }
}
