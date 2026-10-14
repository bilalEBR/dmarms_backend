<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * User Login & Token Generation
     */
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $user = User::with(['tenant', 'plant', 'roles'])->where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (!$user->is_active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Your user account is deactivated. Please contact your administrator.'
            ], 403);
        }

        // Generate Sanctum Bearer Token
        $token = $user->createToken('dmarms_auth_token')->plainTextToken;

        return response()->json([
            'status' => 'success',
            'message' => 'Authenticated successfully',
            'data' => [
                'token' => $token,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'roles' => $user->getRoleNames(),
                    'role' => $user->roles->first()?->name ?? 'User',
                    'permissions' => $user->getAllPermissions()->pluck('name'),
                    'scope' => config('access.scopes.' . $user->roles->first()?->name, config('access.default_scope', 'plant')),
                    'tenant' => $user->tenant ? ['id' => $user->tenant->id, 'name' => $user->tenant->company_name] : null,
                    'plant' => $user->plant ? ['id' => $user->plant->id, 'name' => $user->plant->plant_name] : null,
                ]
            ]
        ]);
    }

    /**
     * Authenticated User Profile
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load(['tenant', 'plant', 'roles']);

        return response()->json([
            'status' => 'success',
            'data' => array_merge($user->toArray(), [
                'role' => $user->getRoleNames()->first() ?? 'User',
                'roles' => $user->getRoleNames(),
                'permissions' => $user->getAllPermissions()->pluck('name'),
                'scope' => config('access.scopes.' . $user->getRoleNames()->first(), config('access.default_scope', 'plant')),
            ]),
        ]);
    }

    /**
     * User Logout (Revoke Token)
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Logged out successfully'
        ]);
    }
}