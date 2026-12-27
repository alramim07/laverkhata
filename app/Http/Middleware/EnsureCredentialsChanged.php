<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Owner;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureCredentialsChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Only the owner (Super Admin) account is created with temporary
        // credentials. Manager credentials are set by the Super Admin,
        // so managers are never blocked by this check.
        if ($user instanceof Owner && (bool) $user->must_change_password) {
            return response()->json([
                'code' => 'MUST_CHANGE_PASSWORD',
                'message' => 'Change your temporary credentials before continuing.',
            ], 403);
        }

        return $next($request);
    }
}
