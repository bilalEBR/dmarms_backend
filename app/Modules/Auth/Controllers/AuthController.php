<?php

namespace App\Modules\Auth\Controllers;

use App\Foundation\Uploads\ImageStorage;
use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Notifications\ResetPasswordOtpNotification;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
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

        $user = User::with([
            'tenant' => fn ($q) => $q->withTrashed(),
            'plant',
            'roles',
        ])->where('email', $request->email)->first();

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

        if (! $user->hasRole('Super Admin')) {
            if ($user->tenant_id) {
                $tenant = $user->tenant;
                if (! $tenant || (method_exists($tenant, 'trashed') && $tenant->trashed())) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Your company has been deleted. Please contact the platform administrator.',
                    ], 403);
                }
                if (! $tenant->is_active) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Your company is deactivated. Please contact the platform administrator.',
                    ], 403);
                }
            }

            if ($user->plant_id) {
                $plant = $user->plant;
                if (! $plant || (method_exists($plant, 'trashed') && $plant->trashed())) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Your plant has been deleted. Please contact your company manager.',
                    ], 403);
                }
                if (! $plant->is_active) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Your plant is deactivated. Please contact your company manager.',
                    ], 403);
                }
            }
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
                    'tenant' => $user->tenant ? [
                        'id' => $user->tenant->id,
                        'name' => $user->tenant->company_name,
                        'logo_url' => $user->tenant->logo_url,
                    ] : null,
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

        if ($request->has('phone_number')) {
            $rawPhone = $request->input('phone_number');
            if ($rawPhone !== null && trim((string) $rawPhone) !== '') {
                $cleanedPhone = preg_replace('/[\s\-\(\)]/', '', trim((string) $rawPhone));
                $request->merge(['phone_number' => $cleanedPhone]);
            } else {
                $request->merge(['phone_number' => null]);
            }
        }

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'min:3',
                'max:70',
                'regex:/^[a-zA-Z]+(?:[\' -][a-zA-Z]+)+$/',
            ],
            'email' => [
                'required',
                'string',
                'email:rfc',
                'max:100',
                'regex:/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/',
                Rule::unique('auth_users', 'email')->ignore($user->id),
            ],
            'phone_number' => [
                'nullable',
                'string',
                'regex:/^(?:\+?251|0)(9\d{8}|7\d{8})$/',
            ],
            'avatar' => ['nullable', 'image', 'mimes:jpeg,png,jpg,webp', 'max:3072'],
            'remove_avatar' => ['nullable'],
        ], [
            'name.regex' => 'Full name must contain first and last name using only letters, spaces, hyphens, and apostrophes.',
            'name.min' => 'Full name must be at least 3 characters.',
            'name.max' => 'Full name must not exceed 70 characters.',
            'email.regex' => 'Please provide a valid email address.',
            'phone_number.regex' => 'Phone number must start with +2519/09 (Ethio Telecom) or +2517/07 (Safaricom) followed by 8 digits.',
        ]);

        $user->name = trim($validated['name']);
        $user->email = trim($validated['email']);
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
     * Generate & Send 6-digit OTP to User's Email
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $email = $request->email;
        $user = User::where('email', $email)->first();

        // Cryptographically random 6-digit OTP (e.g. 849201)
        $otp = sprintf('%06d', random_int(100000, 999999));

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            [
                'token' => Hash::make($otp),
                'created_at' => now(),
            ]
        );

        if ($user) {
            $user->notify(new ResetPasswordOtpNotification($otp));
        }

        // Always return generic message to prevent employee email scraping
        return response()->json([
            'status' => 'success',
            'message' => 'A 6-digit verification code has been dispatched to your corporate email address.',
        ]);
    }

    /**
     * Verify 6-digit OTP & Reset Password
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
            'otp' => ['required', 'string', 'size:6'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $email = $request->email;
        $otp = $request->otp;

        $record = DB::table('password_reset_tokens')->where('email', $email)->first();

        if (! $record) {
            throw ValidationException::withMessages([
                'otp' => ['No active verification code found for this email. Please request a new code.'],
            ]);
        }

        // Check 15-minute OTP expiration
        if (Carbon::parse($record->created_at)->addMinutes(15)->isPast()) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();
            throw ValidationException::withMessages([
                'otp' => ['Verification code has expired (15-minute limit). Please request a new code.'],
            ]);
        }

        // Check OTP match
        if (! Hash::check($otp, $record->token)) {
            throw ValidationException::withMessages([
                'otp' => ['The 6-digit verification code entered is incorrect. Please check your email and try again.'],
            ]);
        }

        $user = User::where('email', $email)->first();
        if (! $user) {
            throw ValidationException::withMessages([
                'email' => ['User account not found.'],
            ]);
        }

        $user->password = Hash::make($request->password);
        $user->save();

        // Revoke single-use OTP
        DB::table('password_reset_tokens')->where('email', $email)->delete();

        // Invalidate all existing Sanctum bearer tokens
        $user->tokens()->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Your password has been successfully reset. Please sign in with your new credentials.',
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