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
        ]);
        $middleware->web(append: [
            \App\Http\Middleware\SecurityHeaders::class,
        ]);
        $middleware->api(prepend: [
            \App\Http\Middleware\SecurityHeaders::class,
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