<?php

namespace App\Modules\Organization\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Organization\Models\Tenant;
use Illuminate\Http\JsonResponse;

class TenantController extends Controller
{
    public function index(): JsonResponse
    {
        $tenants = Tenant::with('city')->where('is_active', true)->get();

        return response()->json([
            'status' => 'success',
            'data' => $tenants
        ]);
    }
}