<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class RateLimiterServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RateLimiter::for('login', function ($request) {
            return Limit::perMinutes(15, 5)
                ->by($request->ip() . '|' . ($request->input('email') ?? ''))
                ->response(function () {
                    return response()->json([
                        'message' => 'Too many login attempts. Please try again in 15 minutes.',
                    ], 429);
                });
        });

        RateLimiter::for('password_reset', function ($request) {
            return Limit::perHour(3)->by($request->ip());
        });

        RateLimiter::for('mfa', function ($request) {
            return Limit::perMinutes(10, 5)->by($request->user()?->getAuthIdentifier() ?? $request->ip());
        });

        RateLimiter::for('barcode_lookup', function ($request) {
            return Limit::perMinute(120)->by($request->user()?->getAuthIdentifier() ?? $request->ip());
        });

        RateLimiter::for('store_create', function ($request) {
            return Limit::perHour(5)->by($request->user()?->getAuthIdentifier() ?? $request->ip());
        });

        RateLimiter::for('manager_create', function ($request) {
            return Limit::perHour(10)->by($request->user()?->getAuthIdentifier() ?? $request->ip());
        });

        RateLimiter::for('export', function ($request) {
            return Limit::perHour(3)->by($request->user()?->getAuthIdentifier() ?? $request->ip());
        });

        RateLimiter::for('api', function ($request) {
            return Limit::perMinute(300)->by($request->user()?->getAuthIdentifier() ?? $request->ip());
        });

        RateLimiter::for('guest', function ($request) {
            return Limit::perMinute(60)->by($request->ip());
        });
    }
}
