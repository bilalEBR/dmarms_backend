<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $tooMany = static function (string $message) {
            return static function (Request $request, array $headers) use ($message) {
                return response()->json([
                    'status' => 'error',
                    'message' => $message,
                ], 429, $headers);
            };
        };

        // Global baseline for all /api/* routes (keyed by user_id to protect shared factory Wi-Fi IPs)
        RateLimiter::for('api', static function (Request $request) use ($tooMany) {
            $key = $request->user()?->id ? 'u:' . $request->user()->id : 'ip:' . $request->ip();

            return Limit::perMinute(360)
                ->by($key)
                ->response($tooMany('Too many requests. Please slow down and try again shortly.'));
        });

        // Login brute-force protection (keyed by email + IP so one account never locks an office IP)
        RateLimiter::for('auth-login', static function (Request $request) use ($tooMany) {
            $email = Str::lower(trim((string) $request->input('email', '')));
            $key = $email . '|' . $request->ip();

            return Limit::perMinute(30)
                ->by($key)
                ->response($tooMany('Too many login attempts. Please wait a minute and try again.'));
        });

        // Password reset / email abuse protection
        RateLimiter::for('auth-password', static function (Request $request) use ($tooMany) {
            $email = Str::lower(trim((string) $request->input('email', '')));
            $key = $email . '|' . $request->ip();

            return Limit::perMinute(15)
                ->by($key)
                ->response($tooMany('Too many password reset requests. Please wait a minute and try again.'));
        });

        // File upload flood protection (10 MB camera photos, asset images, tenant logos)
        RateLimiter::for('uploads', static function (Request $request) use ($tooMany) {
            $key = $request->user()?->id ? 'u:' . $request->user()->id : 'ip:' . $request->ip();

            return Limit::perMinute(60)
                ->by($key)
                ->response($tooMany('Too many file uploads. Please wait a moment and try again.'));
        });

        // Recycle Bin restore & permanent hard-delete protection
        RateLimiter::for('destructive', static function (Request $request) use ($tooMany) {
            $key = $request->user()?->id ? 'u:' . $request->user()->id : 'ip:' . $request->ip();

            return Limit::perMinute(30)
                ->by($key)
                ->response($tooMany('Too many delete or restore requests. Please wait a moment and try again.'));
        });
    }
}
