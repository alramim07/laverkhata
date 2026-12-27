<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\CheckLicense;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use App\Services\LicenseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class LicenseClientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'license.admin_url' => 'https://admin.example.test',
            'license.secret' => 'test-master-secret',
            'license.domain' => 'shop.example.test',
        ]);
        Cache::flush();
        RateLimiter::clear('login:ip:127.0.0.1');

        // License HTTP work is queued (afterResponse). Fake the queue
        // so a sync queue connection cannot run the job during kernel
        // terminate, before the test asserts nothing was sent; tests
        // assert the CheckLicense job was pushed instead, then run
        // it manually where the worker's behaviour is under test.
        Queue::fake();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function adminData(array $overrides = []): array
    {
        return array_merge([
            'domain' => 'shop.example.test',
            'company_name' => 'Test Gadgets',
            'phone' => '01700000000',
            'store_slots' => 2,
            'subscription_type' => 'monthly',
            'opening_date' => now()->subDays(10)->toDateString(),
            'expire_date' => now()->addDays(30)->toDateString(),
            'renewal_date' => now()->addDays(30)->toDateString(),
            'status' => 'active',
        ], $overrides);
    }

    public function test_local_bypass_never_blocks_and_never_calls_admin(): void
    {
        Http::fake();
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $token = $owner->createToken('pos')->plainTextToken;

        // Localhost domain, even with admin URL and secret configured.
        config(['license.domain' => 'localhost']);
        $this->withToken($token)->getJson('/api/v1/license-status')
            ->assertOk()
            ->assertJson(['blocked' => false, 'status' => 'inactive', 'enabled' => false]);
        $this->withToken($token)->getJson('/api/v1/me')->assertOk();

        // 127.0.0.1 domain.
        config(['license.domain' => '127.0.0.1']);
        $this->withToken($token)->getJson('/api/v1/license-status')
            ->assertOk()
            ->assertJson(['blocked' => false, 'status' => 'inactive']);

        // Real domain but no secret / no admin URL configured.
        config(['license.domain' => 'shop.example.test', 'license.secret' => null]);
        $this->withToken($token)->getJson('/api/v1/license-status')
            ->assertOk()
            ->assertJson(['blocked' => false, 'status' => 'inactive']);

        config(['license.secret' => 'test-master-secret', 'license.admin_url' => null]);
        $this->withToken($token)->getJson('/api/v1/license-status')
            ->assertOk()
            ->assertJson(['blocked' => false, 'status' => 'inactive']);

        Http::assertNothingSent();
    }

    public function test_expired_status_blocks_owner_and_manager_but_not_public_invoice_or_logout(): void
    {
        Http::fake([
            'admin.example.test/api/pos/license-check' => Http::response([
                'data' => $this->adminData([
                    'status' => 'expired',
                    'expire_date' => now()->subDay()->toDateString(),
                ]),
            ]),
        ]);

        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::factory()->create(['owner_id' => $owner->id]);
        $manager = Manager::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Manager One',
            'email' => 'manager@example.test',
            'username' => 'manager1',
            'password_hash' => Hash::make('secret123'),
            'status' => 'active',
        ]);
        $ownerToken = $owner->createToken('pos')->plainTextToken;
        $managerToken = $manager->createToken('manager-pos')->plainTextToken;

        // "Check again" (?force=1) is explicit: it checks with the
        // admin site synchronously and returns the fresh status.
        $this->withToken($ownerToken)->getJson('/api/v1/license-status?force=1')
            ->assertOk()
            ->assertJson(['active' => false, 'blocked' => true, 'status' => 'expired', 'checking' => false]);

        $this->withToken($ownerToken)->getJson('/api/v1/license-status') 
            ->assertOk()
            ->assertJson(['active' => false, 'blocked' => true, 'status' => 'expired']);

        // POS API blocked for owner and manager alike.
        $this->withToken($ownerToken)->getJson('/api/v1/me')
            ->assertStatus(403)
            ->assertJson(['code' => 'SUBSCRIPTION_EXPIRED']);

        $this->app['auth']->forgetGuards();
        $this->withToken($managerToken)->getJson('/api/v1/me')
            ->assertStatus(403)
            ->assertJson(['code' => 'SUBSCRIPTION_EXPIRED']);

        // License status stays readable for the manager too.
        $this->withToken($managerToken)->getJson('/api/v1/license-status')
            ->assertOk()
            ->assertJson(['blocked' => true]);

        // Public invoice link stays viewable (not license-blocked).
        $public = $this->getJson('/api/v1/public-invoice/INV-999999');
        $this->assertNotSame(403, $public->status());

        // Logout still works while blocked.
        $this->app['auth']->forgetGuards();
        $this->withToken($ownerToken)->postJson('/api/v1/auth/logout')->assertOk();
    }

    public function test_grace_allows_pos_when_admin_unreachable_within_seven_days(): void
    {
        // One response sequence: a second Http::fake() call merges
        // stubs and the first matching stub still wins, so the admin
        // site would never actually become unreachable in this test.
        Http::fakeSequence('admin.example.test/*')
            ->push(['data' => $this->adminData()])
            ->pushFailedConnection('admin down');
        $license = app(LicenseService::class);
        $this->assertFalse($license->status(force: true)['blocked']); 

        $this->travel(2)->days();

        // Explicit forced check hits the unreachable admin site and
        // falls back to the cached status within the grace window.
        $status = $license->status(force: true); 
        $this->assertFalse($status['blocked']);
        $this->assertTrue($status['active']);
        $this->assertTrue($status['grace']);

        $this->travelBack();
    }

    public function test_never_checked_client_is_not_locked_out_when_admin_unreachable(): void
    {
        Http::fake(fn () => throw new ConnectionException('admin down'));

        // Cache-only read: no HTTP in the request, a recheck is queued.
        $status = app(LicenseService::class)->status();

        $this->assertFalse($status['blocked']);
        $this->assertTrue($status['active']);
        $this->assertSame('unknown', $status['status']);
        $this->assertTrue($status['checking']);
        Http::assertNothingSent(); 
    }

    public function test_grace_expires_after_seven_days_unreachable(): void
    {
        // One response sequence (see the grace-within-seven-days
        // test): re-faking the same URL pattern would leave the
        // first 200 stub winning and the 500 would never be served.
        Http::fakeSequence('admin.example.test/*')
            ->push(['data' => $this->adminData()])
            ->pushStatus(500);
        $license = app(LicenseService::class);
        $this->assertFalse($license->status(force: true)['blocked']);

        $this->travel(8)->days();

        $status = $license->status(force: true); 
        $this->assertTrue($status['blocked']);
        $this->assertSame('grace_expired', $status['status']);

        $this->travelBack();
    }

    public function test_first_owner_login_registers_signed_and_syncs_store_limit(): void
    {
        Http::fake([
            'admin.example.test/api/pos/register' => Http::response([
                'data' => $this->adminData(['store_slots' => 5]),
            ]),
        ]);

        $owner = Owner::factory()->create([
            'email' => 'owner@example.test',
            'password' => Hash::make('secret123'),
            'must_change_password' => false,
            'store_limit' => 2,
            'branding_json' => ['company_name' => 'Test Gadgets'],
            'notification_number' => '01700000000',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@example.test',
            'password' => 'secret123',
        ])->assertOk();

        // Registration is queued, not done inside the login request.
        // Run the queued job as the queue worker would.
        Http::assertNothingSent();
        Queue::assertPushed(
            CheckLicense::class,
            fn (CheckLicense $job): bool => $job->action === 'login' && $job->ownerId === $owner->id,
        );
        (new \App\Jobs\CheckLicense('login', $owner->id))->handle(app(LicenseService::class)); 

        $this->assertSame(5, $owner->fresh()->store_limit); 

        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/api/pos/register')) {
                return false;
            }
            $timestamp = $request->header('X-Laverkhata-Timestamp')[0] ?? '';
            $signature = $request->header('X-Laverkhata-Signature')[0] ?? '';
            $expected = hash_hmac('sha256', $timestamp.'.'.$request->body(), 'test-master-secret');

            return $timestamp !== ''
                && hash_equals($expected, $signature)
                && ($request->header('X-Laverkhata-Domain')[0] ?? '') === 'shop.example.test'
                && $request['domain'] === 'shop.example.test'
                && $request['company_name'] === 'Test Gadgets'
                && $request['phone'] === '01700000000';
        });
    }

    public function test_unknown_domain_registers_on_license_check_and_syncs_store_limit(): void
    {
        Http::fake([
            'admin.example.test/api/pos/license-check' => Http::response(['message' => 'Unknown domain.'], 404),
            'admin.example.test/api/pos/register' => Http::response([
                'data' => $this->adminData(['store_slots' => 7]),
            ]),
        ]);

        $owner = Owner::factory()->create([
            'store_limit' => 2,
            'branding_json' => ['company_name' => 'Test Gadgets'],
            'notification_number' => '01700000000',
        ]);

        $status = app(LicenseService::class)->status(force: true, owner: $owner); 

        $this->assertFalse($status['blocked']);
        $this->assertSame(7, $status['store_slots']);
        $this->assertSame(7, $owner->fresh()->store_limit);
    }

    public function test_normal_check_uses_daily_cache_and_force_rechecks(): void
    {
        Http::fake([
            'admin.example.test/*' => Http::response(['data' => $this->adminData()]),
        ]);
        $license = app(LicenseService::class);

        // First explicit check populates the daily cache.
        $license->status(force: true);
        // Normal cache reads never call the admin site.
        $license->status();
        $license->status();
        Http::assertSentCount(1);

        // Explicit forced check rechecks synchronously.
        $license->status(force: true);
        Http::assertSentCount(2); 
    }

    public function test_active_status_endpoint_shape(): void
    {
        Http::fake([
            'admin.example.test/*' => Http::response(['data' => $this->adminData(['store_slots' => 3])]),
        ]);
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $token = $owner->createToken('pos')->plainTextToken;

        // Normal read with no cache queues a background check and
        // reports checking=true without calling the admin site.
        $this->withToken($token)->getJson('/api/v1/license-status')
            ->assertOk()
            ->assertJson(['checking' => true]);
        Http::assertNothingSent();
        Queue::assertPushed(
            CheckLicense::class,
            fn (CheckLicense $job): bool => $job->action === 'check' && $job->ownerId === $owner->id,
        );

        // Explicit "Check again" runs synchronously and returns the
        // fresh active status in the same response.
        $this->withToken($token)->getJson('/api/v1/license-status?force=1') 
            ->assertOk()
            ->assertJson([
                'active' => true, 
                'blocked' => false,
                'status' => 'active',
                'store_slots' => 3,
                'expire_date' => now()->addDays(30)->toDateString(),
            ]);

        $this->assertSame(3, $owner->fresh()->store_limit);
    }
}
