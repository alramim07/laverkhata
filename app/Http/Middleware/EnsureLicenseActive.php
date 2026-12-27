<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Owner;
use App\Services\LicenseService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks the POS API when the Laverkhata subscription is expired or
 * disabled, for the owner (Super Admin) and managers alike.
 *
 * Always allowed, even when blocked:
 *  - owner / manager login and logout
 *  - GET license-status (the renew page needs it)
 *  - the public invoice link (a customer receipt stays viewable)
 *
 * Unauthenticated requests pass through so the auth middleware can
 * answer 401 as usual. Local development (license inactive) is never
 * blocked; see LicenseService. This reads the cached license status
 * only (a stale cache queues a CheckLicense job after the response);
 * it never calls the admin site inside a request.
 */
final class EnsureLicenseActive
{
    public function __construct(private readonly LicenseService $license)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isExempt($request)) {
            return $next($request);
        }

        $user = $request->user('sanctum');
        if ($user === null) {
            return $next($request);
        }

        $status = $this->license->status(owner: $user instanceof Owner ? $user : null);

        if (! ($status['blocked'] ?? false)) {
            return $next($request);
        }

        return response()->json([
            'code' => 'SUBSCRIPTION_EXPIRED',
            'message' => 'Your Laverkhata POS subscription has expired.',
            'status' => $status['status'] ?? 'expired',
            'expire_date' => $status['expire_date'] ?? null,
            'contact_mobile' => (string) config('license.contact_mobile'),
            'contact_email' => (string) config('license.contact_email'),
        ], 403);
    }

    private function isExempt(Request $request): bool
    {
        $path = trim($request->path(), '/');

        if (in_array($path, [
            'api/v1/auth/login',
            'api/v1/auth/manager-login',
            'api/v1/auth/logout',
            'api/v1/auth/manager-logout',
            'api/v1/license-status',
        ], true)) {
            return true;
        }

        return str_starts_with($path, 'api/v1/public-invoice/');
    }
}
