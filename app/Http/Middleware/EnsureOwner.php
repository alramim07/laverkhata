<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Owner;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user() instanceof Owner) {
            abort(401);
        }

        return $next($request);
    }
}
