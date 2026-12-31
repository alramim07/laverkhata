<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Owner;
use App\Services\LicenseService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Talks to the Laverkhata admin (license) site off the request path.
 *
 * Actions:
 *  - 'check'    scheduled recheck / stale-cache background recheck.
 *               Before approval this sends the activation request or
 *               polls its status; after approval it runs the signed
 *               license check. (The waiting screen polls every 30
 *               seconds through LicenseController, and the renew
 *               page "Check again" is explicit and synchronous.)
 *  - 'login'    owner login: activation request on first login,
 *               activation poll while waiting, else license recheck
 *  - 'branding' branding save: re-send the activation request with
 *               fresh company/phone while waiting, else recheck
 *
 * Requests only ever read the stored activation state / cached
 * license status (see LicenseService::status()); this job refreshes
 * it. On cPanel it runs via the database queue + scheduler cron;
 * locally with QUEUE_CONNECTION=sync it runs after the response
 * (afterResponse). An unreachable admin site is retried with
 * backoff; the waiting state and the 7-day grace rules keep the POS
 * behaviour correct meanwhile. A rejected activation is final here:
 * only the owner's Re-request button sends a new request.
 */
final class CheckLicense implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    /** @var array<int, int> seconds to wait before each retry */
    public array $backoff = [60, 300, 900];

    public function __construct(
        public readonly string $action = 'check',
        public readonly ?string $ownerId = null,
    ) {
    }

    public function handle(LicenseService $license): void
    {
        if (! $license->isEnabled()) {
            return; // Local development / activation not configured.
        }

        // Unexpired local license record decides; TMS is contacted
        // again only after expiry (renewal pickup) or before
        // activation. Branding sync still runs while waiting.
        if ($this->action !== 'branding' && $license->localLicenseValid()) {
            return;
        }

        $owner = $this->ownerId !== null ? Owner::query()->find($this->ownerId) : null;

        $status = match ($this->action) {
            'login' => $license->refreshOnOwnerLogin($owner),
            'branding' => $license->refreshOnBrandingSaved($owner),
            default => $license->refresh(owner: $owner),
        };

        if (($status['_reachable'] ?? true) === false && $this->attempts() < $this->tries) {
            throw new RuntimeException('License admin site unreachable; will retry.');
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::warning('License check job failed permanently.', [
            'action' => $this->action,
            'error' => $exception->getMessage(),
        ]);
    }
}
