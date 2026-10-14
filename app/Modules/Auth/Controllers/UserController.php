<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    public function index(): JsonResponse
    {
        $users = User::with(['tenant', 'plant', 'roles'])->get();
        return response()->json(['status' => 'success', 'data' => $users]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'nullable|exists:org_tenants,id',
            'plant_id' => 'nullable|exists:org_plants,id',
            'department_id' => 'nullable|exists:org_departments,id',
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:auth_users,email',
            'password' => 'required|string|min:8',
            'role' => 'required|string|exists:roles,name',
        ]);

        $validated['password'] = Hash::make($validated['password']);

        $user = User::create($validated);
        $user->assignRole($request->role);

        return response()->json(['status' => 'success', 'data' => $user], 201);
    }
}