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
     * Flat shape: {active, blocked, status, expire_date, store_slots, ...}
     * Authenticated (owner or manager) but exempt from the license
     * block itself, so the renew page can always read it. A normal
     * read only returns the cached status (background rechecks run
     * in the queued CheckLicense job; checking=true means one is
     * queued). Pass ?force=1 (the renew page "Check again" button)
     * for an explicit synchronous recheck: the user is waiting, so
     * the admin-site HTTP call runs now and this response carries
     * the fresh status.
     */
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        $force = $request->boolean('force');

        $status = $this->license->status(
            force: $force,
            owner: $user instanceof Owner ? $user : null,
        );

        return response()->json([
            'active' => (bool) $status['active'],
            'blocked' => (bool) $status['blocked'],
            'status' => $status['status'],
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
            'contact_mobile' => (string) config('license.contact_mobile'),
            'contact_email' => (string) config('license.contact_email'),
        ]);
    }
}
