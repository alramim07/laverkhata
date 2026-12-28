<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Services\LicenseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class LicenseController extends Controller
{
    public function __construct(private readonly LicenseService $license)
    {
    }

    /**
     * GET /api/v1/license-status
     *
     * Flat shape: {active, blocked, status, activation_state,
     * expire_date, store_slots, ...}. Authenticated (owner or
     * manager) but exempt from the license block itself, so the
     * waiting / rejected / renew screens can always read it. A
     * normal read only returns the stored activation state / cached
     * status (background rechecks run in the queued CheckLicense
     * job; checking=true means one is queued). Pass ?force=1 (the
     * renew-page "Check again" button) for an explicit synchronous
     * recheck: before approval that polls the activation status,
     * after approval it runs the signed license check.
     */
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        $force = $request->boolean('force');

        $status = $this->license->status(
            force: $force,
            owner: $user instanceof Owner ? $user : null,
        );

        return response()->json($this->present($status));
    }

    /**
     * POST /api/v1/license-activation-status
     *
     * Waiting-screen poll: the SPA calls this every 30 seconds only
     * while waiting for activation, and the POS polls the admin site
     * server-side with its stored poll token (the token never reaches
     * the browser). Owner and manager may both poll. After approval
     * this returns the current license status; a rejected activation
     * is returned without calling the admin site.
     */
    public function activationStatus(Request $request): JsonResponse
    {
        $user = $request->user();

        $status = $this->license->pollActivation(
            owner: $user instanceof Owner ? $user : null,
        );
        unset($status['_reachable']);
        $status['checking'] = false;

        return response()->json($this->present($status));
    }

    /**
     * POST /api/v1/license-activation-re-request
     *
     * Owner-only action on the rejected / error screen: generate a
     * fresh keypair and poll token and send a new activation
     * request. While a request is already waiting this is a no-op.
     */
    public function reRequestActivation(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            return response()->json([
                'code' => 'OWNER_ONLY',
                'message' => 'Only the owner can re-request activation.',
            ], 403);
        }

        $status = $this->license->reRequestActivation(owner: $user);
        unset($status['_reachable']);
        $status['checking'] = false;

        return response()->json($this->present($status));
    }

    /**
     * @param  array<string, mixed>  $status
     * @return array<string, mixed>
     */
    private function present(array $status): array
    {
        return [
            'active' => (bool) $status['active'],
            'blocked' => (bool) $status['blocked'],
            'status' => $status['status'],
            'activation_state' => $status['activation_state'] ?? 'approved',
            'activation_required' => (bool) ($status['activation_required'] ?? false),
            'message' => $status['message'] ?? null,
            'expire_date' => $status['expire_date'],
            'store_slots' => $status['store_slots'],
            'enabled' => (bool) $status['enabled'],
            'domain' => $status['domain'],
            'company_name' => $status['company_name'],
            'subscription_type' => $status['subscription_type'],
            'opening_date' => $status['opening_date'],
            'renewal_date' => $status['renewal_date'],
            'checked_at' => $status['checked_at'],
            'grace' => (bool) $status['grace'],
            'checking' => (bool) ($status['checking'] ?? false),
            'activation_poll_seconds' => max(5, (int) config('license.activation_poll_seconds', 30)),
            'contact_mobile' => (string) config('license.contact_mobile'),
            'contact_email' => (string) config('license.contact_email'),
        ];
    }
}
