<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\CheckLicense;
use App\Jobs\SendInvoiceSms;
use App\Models\Owner;
use App\Services\LicenseService;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Heavy work runs in queued jobs (database queue on cPanel, sync
 * locally), never inside web requests. See docs/queue-and-scheduler.md.
 */
class QueueJobsTest extends TestCase
{
    use RefreshDatabase;

    private function ownerWithSms(bool $enabled = true): Owner
    {
        return Owner::factory()->create([
            'must_change_password' => false,
            'sms_settings_json' => [
                'enabled' => $enabled,
                'provider' => 'bulksmsbd',
                'api_key' => SmsService::encryptApiKey('test-sms-key'),
                'sender_id' => 'Laverkhata',
            ],
        ]);
    }

    public function test_invoice_sms_job_sends_and_logs_sent(): void
    {
        Http::fake(['bulksmsbd.net/*' => Http::response('ok')]);
        $owner = $this->ownerWithSms();

        (new SendInvoiceSms($owner->id, '01700000000', 'Invoice INV-1'))
            ->handle(app(SmsService::class));

        $this->assertDatabaseHas('sms_logs', [
            'owner_id' => $owner->id,
            'mobile' => '01700000000',
            'status' => 'sent',
        ]);
    }

    public function test_invoice_sms_job_logs_failed_and_throws_for_retry(): void
    {
        Http::fake(['bulksmsbd.net/*' => Http::response('error', 500)]);
        $owner = $this->ownerWithSms();
        $job = new SendInvoiceSms($owner->id, '01700000000', 'Invoice INV-1');

        $this->assertSame(3, $job->tries);
        $this->assertSame([60, 300, 900], $job->backoff);

        try {
            $job->handle(app(SmsService::class));
            $this->fail('A failed SMS attempt should throw so the queue retries it.');
        } catch (RuntimeException) {
            // Expected: queue will retry after backoff.
        }

        $this->assertDatabaseHas('sms_logs', [
            'owner_id' => $owner->id,
            'status' => 'failed',
        ]);
    }

    public function test_invoice_sms_job_skips_without_retry_when_sms_disabled(): void
    {
        Http::fake();
        $owner = $this->ownerWithSms(enabled: false);

        (new SendInvoiceSms($owner->id, '01700000000', 'Invoice INV-1'))
            ->handle(app(SmsService::class));

        Http::assertNothingSent();
        $this->assertDatabaseHas('sms_logs', [
            'owner_id' => $owner->id,
            'status' => 'skipped',
        ]);
    }

    public function test_license_job_throws_for_retry_when_admin_unreachable(): void
    {
        config([
            'license.admin_url' => 'https://admin.example.test',
            'license.secret' => 'test-master-secret',
            'license.domain' => 'shop.example.test',
        ]);
        Cache::flush();
        Http::fake(fn () => throw new ConnectionException('admin down'));

        $job = new CheckLicense('check');
        $this->assertSame(3, $job->tries);
        $this->assertSame([60, 300, 900], $job->backoff);

        $this->expectException(RuntimeException::class);
        $job->handle(app(LicenseService::class));
    }

    public function test_scheduler_drains_queue_and_rechecks_license(): void
    {
        Artisan::call('schedule:list');
        $output = Artisan::output();

        $this->assertStringContainsString('queue:work', $output);
        $this->assertStringContainsString('CheckLicense', $output);
    }
}
