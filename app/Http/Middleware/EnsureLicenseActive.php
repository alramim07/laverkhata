<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Owner;
use App\Services\LicenseService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks the POS API while this install is waiting for activation,
 * after an activation rejection / error, or when the Laverkhata
 * subscription is expired or disabled — for the owner (Super Admin)
 * and managers alike.
 *
 * Always allowed, even when blocked:
 *  - owner / manager login and logout
 *  - GET license-status (the blocked screens need it)
 *  - POST license-activation-status (waiting-screen poll; the POS
 *    polls the admin site server-side, never the browser)
 *  - POST license-activation-re-request (owner action after a
 *    rejection; the controller enforces owner-only)
 *  - the public invoice link (a customer receipt stays viewable)
 *
 * Unauthenticated requests pass through so the auth middleware can
 * answer 401 as usual. Local development (license inactive) is never
 * blocked; see LicenseService. This reads the stored activation
 * state / cached license status only; it never calls the admin site
 * inside a request.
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

        [$code, $message] = match ($status['activation_state'] ?? null) {
            'waiting' => ['ACTIVATION_WAITING', 'Waiting for activation.'],
            'rejected' => ['ACTIVATION_REJECTED', 'Activation rejected.'],
            'error' => ['ACTIVATION_ERROR', $status['message'] ?? 'Activation could not be completed on this server.'],
            default => ['SUBSCRIPTION_EXPIRED', 'Your Laverkhata POS subscription has expired.'],
        };

        return response()->json([
            'code' => $code,
            'message' => $message,
            'status' => $status['status'] ?? 'expired',
            'activation_state' => $status['activation_state'] ?? 'approved',
            'domain' => $status['domain'] ?? null,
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
            'api/v1/license-activation-status',
            'api/v1/license-activation-re-request',
        ], true)) {
            return true;
        }

        return str_starts_with($path, 'api/v1/public-invoice/');
    }
}
