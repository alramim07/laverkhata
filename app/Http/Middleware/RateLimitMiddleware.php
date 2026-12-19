<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

final class RateLimitMiddleware
{
    public function handle(Request $request, Closure $next, string $limiter = 'api'): Response
    {
        $key = $this->resolveKey($request, $limiter);

        if (RateLimiter::tooManyAttempts($key, $this->maxAttempts($limiter))) {
            $retryAfter = RateLimiter::availableIn($key);
            return response()->json([
                'message' => 'Rate limit exceeded. Try again in ' . $retryAfter . ' seconds.',
            ], 429)->header('Retry-After', (string) $retryAfter);
        }

        RateLimiter::hit($key);

        $response = $next($request);

        $response->headers->add([
            'X-RateLimit-Limit' => $this->maxAttempts($limiter),
            'X-RateLimit-Remaining' => RateLimiter::retriesLeft($key, $this->maxAttempts($limiter)),
        ]);

        return $response;
    }

    private function resolveKey(Request $request, string $limiter): string
    {
        if ($request->user()) {
            return $limiter . ':' . $request->user()->getAuthIdentifier();
        }

        return $limiter . ':ip:' . $request->ip();
    }

    private function maxAttempts(string $limiter): int
    {
        return match ($limiter) {
            'login' => 5,           // 5 per 15 min (configured in RateLimiterServiceProvider)
            'password_reset' => 3,  // 3 per hour
            'mfa' => 5,             // 5 per 10 min
            'barcode_lookup' => 120, // 120 per min
            'store_create' => 5,    // 5 per hour
            'manager_create' => 10, // 10 per hour
            'export' => 3,          // 3 per hour
            'api' => 300,           // 300 per min
            'guest' => 60,          // 60 per min
            default => 60,
        };
    }
}
