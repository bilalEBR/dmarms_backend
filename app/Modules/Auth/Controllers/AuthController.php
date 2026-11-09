<?php

namespace App\Modules\Auth\Controllers;

use App\Foundation\Uploads\ImageStorage;
use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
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
                    'phone_number' => $user->phone_number,
                    'avatar_url' => $user->avatar_url,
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
        $user = $request->user()->load(['tenant', 'plant', 'roles', 'department', 'shiftGroup', 'defaultShiftTemplate']);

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
     * Update Authenticated User Profile Information & Avatar
     */
    public function updateProfile(Request $request, ImageStorage $storage): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('auth_users', 'email')->ignore($user->id)],
            'phone_number' => ['nullable', 'string', 'max:25'],
            'avatar' => ['nullable', 'image', 'mimes:jpeg,png,jpg,webp', 'max:3072'],
            'remove_avatar' => ['nullable'],
        ]);

        $user->name = $validated['name'];
        $user->email = $validated['email'];
        $user->phone_number = $validated['phone_number'] ?? null;

        $removeAvatar = filter_var($request->input('remove_avatar'), FILTER_VALIDATE_BOOLEAN);

        if ($removeAvatar) {
            if ($user->avatar_path) {
                $storage->delete($user->avatar_path);
                $user->avatar_path = null;
            }
        } elseif ($request->hasFile('avatar')) {
            $user->avatar_path = $storage->replace(
                $user->avatar_path,
                $request->file('avatar'),
                'avatars'
            );
        }

        $user->save();

        $user->load(['tenant', 'plant', 'roles', 'department', 'shiftGroup', 'defaultShiftTemplate']);

        return response()->json([
            'status' => 'success',
            'message' => 'Profile updated successfully',
            'data' => array_merge($user->toArray(), [
                'role' => $user->getRoleNames()->first() ?? 'User',
                'roles' => $user->getRoleNames(),
                'permissions' => $user->getAllPermissions()->pluck('name'),
                'scope' => config('access.scopes.' . $user->getRoleNames()->first(), config('access.default_scope', 'plant')),
            ]),
        ]);
    }

    /**
     * Update Authenticated User Password
     */
    public function updatePassword(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The provided current password does not match our records.'],
            ]);
        }

        $user->password = Hash::make($validated['password']);
        $user->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Password updated successfully',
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