<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-user (authenticated) or per-IP (guest) rate limits.
 *
 * The decay window is part of the limit: previously every limiter
 * decayed after 60 seconds, so "5 per hour" limits were really
 * "5 per minute". Both numbers now come from the same table.
 */
final class RateLimitMiddleware
{
    /** @var array<string, array{0: int, 1: int}> limiter => [max attempts, decay seconds] */
    private const LIMITS = [
        'login' => [5, 900],
        'password_reset' => [3, 3600],
        'mfa' => [5, 600],
        'barcode_lookup' => [120, 60],
        'store_create' => [5, 3600],
        'manager_create' => [10, 3600],
        'export' => [3, 3600],
        'upload' => [30, 60],
        'till_switch' => [10, 900],
        'invoice_create' => [120, 60],
        'public_invoice' => [60, 60],
        'api' => [300, 60],
        'guest' => [60, 60],
    ];

    public function handle(Request $request, Closure $next, string $limiter = 'api'): Response
    {
        [$maxAttempts, $decaySeconds] = self::LIMITS[$limiter] ?? [60, 60];
        $key = $this->resolveKey($request, $limiter);

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $retryAfter = RateLimiter::availableIn($key);

            return response()->json([
                'message' => 'Rate limit exceeded. Try again in '.$retryAfter.' seconds.',
            ], 429)->header('Retry-After', (string) $retryAfter);
        }

        RateLimiter::hit($key, $decaySeconds);

        $response = $next($request);

        $response->headers->add([
            'X-RateLimit-Limit' => $maxAttempts,
            'X-RateLimit-Remaining' => RateLimiter::retriesLeft($key, $maxAttempts),
        ]);

        return $response;
    }

    private function resolveKey(Request $request, string $limiter): string
    {
        // Authenticated POS users get their own bucket even behind a
        // shared shop IP; guests (login, public invoice) are per-IP.
        $user = $request->user('sanctum') ?? $request->user();
        if ($user !== null) {
            return $limiter.':user:'.$user::class.':'.$user->getAuthIdentifier();
        }

        return $limiter.':ip:'.$request->ip();
    }
}
