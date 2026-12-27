<?php

declare(strict_types=1);

use App\Exceptions\StoreLimitReachedException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'must.change.credentials' => \App\Http\Middleware\EnsureCredentialsChanged::class,
            'owner.only' => \App\Http\Middleware\EnsureOwner::class,
            'security.headers' => \App\Http\Middleware\SecurityHeaders::class,
            'rate.limit' => \App\Http\Middleware\RateLimitMiddleware::class,
            'license.active' => \App\Http\Middleware\EnsureLicenseActive::class,
        ]);
        $middleware->web(append: [
            \App\Http\Middleware\SecurityHeaders::class,
        ]);
        $middleware->api(prepend: [
            \App\Http\Middleware\SecurityHeaders::class,
        ]);
        // Subscription enforcement for the whole POS API. The middleware
        // itself exempts login/logout, license-status and the public
        // invoice link, and never blocks local development.
        $middleware->api(append: [
            // Global per-user/per-IP ceiling for the whole POS API
            // (300/min); sensitive routes add tighter limiters.
            \App\Http\Middleware\RateLimitMiddleware::class,
            \App\Http\Middleware\EnsureLicenseActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(static function (StoreLimitReachedException $exception) {
            return response()->json($exception->payload(), 403);
        });
    })
    ->withProviders([
        \App\Providers\RateLimiterServiceProvider::class,
    ])
    ->create();