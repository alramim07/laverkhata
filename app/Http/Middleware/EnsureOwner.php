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
            // Authenticated but not allowed (e.g. a store manager hitting an
            // owner-only endpoint). This is 403, not 401: 401 means the
            // session expired and the frontend logs the user out.
            abort(403, 'Only the Super Admin can access this.');
        }

        return $next($request);
    }
}
