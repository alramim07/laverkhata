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
 *  - 'check'    scheduled recheck / stale-cache background recheck
 *               (renew-page "Check again" is explicit and runs
 *               synchronously via LicenseService::status(force: true))
 *  - 'login'    owner login: register on first login, else recheck
 *  - 'branding' branding save: register if company/phone changed
 *
 * Requests only ever read the cached license status (see
 * LicenseService::status()); this job refreshes that cache. On cPanel
 * it runs via the database queue + scheduler cron; locally with
 * QUEUE_CONNECTION=sync it runs after the response (afterResponse).
 * An unreachable admin site is retried with backoff; the cached
 * status and its grace rules keep the POS working meanwhile.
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
            return; // Local development / license not configured.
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
