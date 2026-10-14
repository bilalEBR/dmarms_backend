<?php

namespace App\Modules\Organization\Controllers;

use App\Foundation\Tenancy\DataScope;
use App\Http\Controllers\Controller;
use App\Modules\Organization\Models\Tenant;
use Illuminate\Http\JsonResponse;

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
}