<?php

namespace App\Modules\Organization\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Organization\Models\Plant;
use Illuminate\Http\JsonResponse;

class PlantController extends Controller
{
    public function index(): JsonResponse
    {
        $plants = Plant::with(['tenant', 'city'])->where('is_active', true)->get();

        return response()->json([
            'status' => 'success',
            'data' => $plants
        ]);
    }
}