<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Owner;
use App\Services\SmsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Sends the customer invoice SMS off the request path.
 *
 * Dispatched with afterResponse() when an invoice is created, so a slow
 * or down SMS gateway can never delay or fail invoice creation. On
 * cPanel the database queue worker (run every minute by the scheduler,
 * see routes/console.php) picks it up; locally with
 * QUEUE_CONNECTION=sync it simply runs after the response is sent.
 *
 * Every attempt is recorded in sms_logs by SmsService (sent / failed /
 * skipped). A 'failed' attempt is retried with backoff; 'sent' and
 * 'skipped' (SMS disabled / no API key) are final.
 */
final class SendInvoiceSms implements ShouldQueue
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
        public readonly string $ownerId,
        public readonly string $mobile,
        public readonly string $message,
        public readonly ?string $storeId = null,
        public readonly ?string $invoiceId = null,
    ) {
    }

    public function handle(SmsService $sms): void
    {
        $owner = Owner::query()->find($this->ownerId);
        if ($owner === null) {
            return; // Owner deleted since dispatch: nothing to send.
        }

        $status = $sms->send($owner, $this->mobile, $this->message, $this->storeId, $this->invoiceId);

        if ($status === 'failed' && $this->attempts() < $this->tries) {
            // The failed attempt is already in sms_logs; throw so the
            // queue retries after the backoff above. Note: if the
            // gateway actually delivered but the HTTP response was
            // lost, a retry can send a duplicate SMS.
            throw new RuntimeException('Invoice SMS gateway failed; will retry.');
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::warning('Invoice SMS job failed permanently.', [
            'owner_id' => $this->ownerId,
            'invoice_id' => $this->invoiceId,
            'error' => $exception->getMessage(),
        ]);
    }
}
