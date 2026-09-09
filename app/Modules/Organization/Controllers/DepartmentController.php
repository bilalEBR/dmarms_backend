<?php

namespace App\Modules\Organization\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Organization\Models\Department;
use Illuminate\Http\JsonResponse;

class DepartmentController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => Department::all()
        ]);
    }

    public function byPlant(int $plantId): JsonResponse
    {
        $departments = Department::where('plant_id', $plantId)->get();

        return response()->json([
            'status' => 'success',
            'data' => $departments
        ]);
    }
}