<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\CheckLicense;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\PlatformConfig;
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

    /** Per-POS secret the fake admin seals on approval. */
    private string $activationSecret = 'per-pos-secret-for-tests';

    /** pending|rejected|approved answer for activation-status polls. */
    private string $activationAnswer = 'pending';

    /** Seal the secret to a wrong keypair when true. */
    private bool $sealToWrongKey = false;

    /** active|expired|unreachable|revoked|unknown license-check mode. */
    private string $licenseCheckMode = 'active';

    /** Throw a connection exception for every admin call when true. */
    private bool $adminDown = false;

    /** @var array<int, array{url: string, payload: array<string, mixed>, request: Request, body: string}> */
    private array $adminRequests = [];

    private ?string $capturedPublicKey = null;

    /** @var array<string, mixed> */
    private array $adminDataOverrides = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'license.admin_url' => 'https://admin.example.test',
            'license.domain' => 'shop.example.test',
            // Actual hosted URL, deliberately different from the
            // LAVERKHATA_DOMAIN license identity.
            'app.url' => 'http://127.0.0.1:8080',
        ]);
        Cache::flush();
        RateLimiter::clear('login:ip:127.0.0.1');

        $this->activationAnswer = 'pending';
        $this->sealToWrongKey = false;
        $this->licenseCheckMode = 'active';
        $this->adminDown = false;
        $this->adminRequests = [];
        $this->capturedPublicKey = null;
        $this->adminDataOverrides = [];

        // License HTTP work is queued (afterResponse). Fake the queue
        // so a sync queue connection cannot run the job during kernel
        // terminate, before the test asserts nothing was sent; tests
        // assert the CheckLicense job was pushed instead, then run
        // it manually where the worker's behaviour is under test.
        Queue::fake();

        Http::fake(fn (Request $request) => $this->fakeAdmin($request));
    }

    /**
     * Fake Tools Management admin site implementing the activation
     * contract: activation-request, activation-status (pending /
     * rejected / approved with the secret sealed to the captured
     * public key) and the signed license-check.
     */
    private function fakeAdmin(Request $request): mixed
    {
        if ($this->adminDown) {
            throw new ConnectionException('admin down');
        }

        $payload = $request->data();
        $this->adminRequests[] = [
            'url' => $request->url(),
            'payload' => is_array($payload) ? $payload : [],
            'request' => $request,
            'body' => $request->body(),
        ];

        if (str_ends_with($request->url(), '/api/pos/activation-request')) {
            $this->capturedPublicKey = (string) ($payload['public_key'] ?? '');

            return Http::response(['data' => ['status' => 'pending']]);
        }

        if (str_ends_with($request->url(), '/api/pos/activation-status')) {
            if ($this->activationAnswer === 'rejected') {
                return Http::response(['data' => ['status' => 'rejected']]);
            }

            if ($this->activationAnswer === 'approved') {
                $publicKey = $this->sealToWrongKey
                    ? sodium_crypto_box_publickey(sodium_crypto_box_keypair())
                    : base64_decode((string) $this->capturedPublicKey, true);

                return Http::response(['data' => array_merge($this->adminData(), [
                    'status' => 'approved',
                    'encrypted_secret' => base64_encode(
                        sodium_crypto_box_seal($this->activationSecret, $publicKey)
                    ),
                ])]);
            }

            return Http::response(['data' => ['status' => 'pending']]);
        }

        if (str_ends_with($request->url(), '/api/pos/license-check')) {
            return match ($this->licenseCheckMode) {
                'unreachable' => throw new ConnectionException('admin down'),
                'revoked' => Http::response(['error' => 'revoked'], 403),
                'unknown' => Http::response(['message' => 'Unknown domain.'], 404),
                'expired' => Http::response(['data' => $this->adminData([
                    'status' => 'expired',
                    'expire_date' => now()->subDay()->toDateString(),
                ])]),
                default => Http::response(['data' => $this->adminData()]),
            };
        }

        return Http::response(['message' => 'Not found.'], 404);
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
        ], $this->adminDataOverrides, $overrides);
    }

    private function makeOwner(array $overrides = []): Owner
    {
        return Owner::factory()->create(array_merge([
            'must_change_password' => false,
            'store_limit' => 2,
            'branding_json' => ['company_name' => 'Test Gadgets'],
            'notification_number' => '01700000000',
        ], $overrides));
    }

    private function makeManager(Owner $owner): Manager
    {
        $store = Store::factory()->create(['owner_id' => $owner->id]);

        return Manager::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Manager One',
            'email' => 'manager@example.test',
            'username' => 'manager1',
            'password_hash' => Hash::make('secret123'),
            'status' => 'active',
        ]);
    }

    /**
     * Send the activation request, approve it in the fake admin, and
     * poll once more so the POS decrypts and stores its secret.
     *
     * @return array<string, mixed> approved status
     */
    private function approveActivation(Owner $owner): array
    {
        $license = app(LicenseService::class);
        $waiting = $license->pollActivation($owner);
        $this->assertSame('waiting', $waiting['activation_state']);

        $this->activationAnswer = 'approved';
        $status = $license->pollActivation($owner);
        $this->assertFalse($status['blocked']);
        $this->assertSame('approved', $status['activation_state']);

        return $status;
    }

    /** @return array<int, array<string, mixed>> */
    private function adminRequestsTo(string $path): array
    {
        return array_values(array_filter(
            $this->adminRequests,
            fn (array $request): bool => str_ends_with($request['url'], $path),
        ));
    }

    public function test_local_bypass_never_blocks_and_never_calls_admin(): void
    {
        $owner = $this->makeOwner();
        $token = $owner->createToken('pos')->plainTextToken;

        // Explicit plain localhost / 127.0.0.1 domain.
        foreach (['localhost', '127.0.0.1'] as $domain) {
            config(['license.domain' => $domain]);
            $this->withToken($token)->getJson('/api/v1/license-status')
                ->assertOk()
                ->assertJson(['blocked' => false, 'status' => 'inactive', 'enabled' => false]);
            $this->withToken($token)->getJson('/api/v1/me')->assertOk();
        }

        // No explicit domain and a localhost APP_URL host.
        config(['license.domain' => null, 'app.url' => 'http://localhost']);
        $this->withToken($token)->getJson('/api/v1/license-status')
            ->assertOk()
            ->assertJson(['blocked' => false, 'status' => 'inactive']);

        // No explicit domain and a *.localhost APP_URL host is still
        // local development (only an explicit domain activates it).
        config(['app.url' => 'http://store1.localhost']);
        $this->withToken($token)->getJson('/api/v1/license-status')
            ->assertOk()
            ->assertJson(['blocked' => false, 'status' => 'inactive']);

        // Real domain but no admin URL configured.
        config(['license.domain' => 'shop.example.test', 'license.admin_url' => null]);
        $this->withToken($token)->getJson('/api/v1/license-status')
            ->assertOk()
            ->assertJson(['blocked' => false, 'status' => 'inactive']);

        Http::assertNothingSent();
    }

    public function test_explicit_localhost_subdomain_triggers_activation_for_local_test(): void
    {
        // Local test setup: Tools on 8000, POS on 8080, explicit
        // store1.localhost domain activates even though it is local.
        config([
            'license.admin_url' => 'http://localhost:8000',
            'license.domain' => 'store1.localhost',
        ]);
        $owner = $this->makeOwner();
        $token = $owner->createToken('pos')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/license-activation-status')
            ->assertOk()
            ->assertJson([
                'blocked' => true,
                'status' => 'waiting_activation',
                'activation_state' => 'waiting',
                'domain' => 'store1.localhost',
            ]);

        $requests = $this->adminRequestsTo('/api/pos/activation-request');
        $this->assertCount(1, $requests);
        $this->assertSame('http://localhost:8000/api/pos/activation-request', $requests[0]['url']);
        $this->assertSame('store1.localhost', $requests[0]['payload']['domain']);
        $this->assertSame('http://127.0.0.1:8080', $requests[0]['payload']['app_url']);
    }

    public function test_first_owner_login_sends_activation_request_with_public_key_and_blocks_pos(): void
    {
        $owner = $this->makeOwner([
            'email' => 'owner@example.test',
            'password' => Hash::make('secret123'),
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@example.test',
            'password' => 'secret123',
        ])->assertOk();

        // Activation is queued, not done inside the login request.
        // Run the queued job as the queue worker would.
        Http::assertNothingSent();
        Queue::assertPushed(
            CheckLicense::class,
            fn (CheckLicense $job): bool => $job->action === 'login' && $job->ownerId === $owner->id,
        );
        (new CheckLicense('login', $owner->id))->handle(app(LicenseService::class));

        $requests = $this->adminRequestsTo('/api/pos/activation-request');
        $this->assertCount(1, $requests);
        $payload = $requests[0]['payload'];
        $this->assertSame('shop.example.test', $payload['domain']);
        $this->assertSame('http://127.0.0.1:8080', $payload['app_url']);
        $this->assertSame('Test Gadgets', $payload['company_name']);
        $this->assertSame('01700000000', $payload['phone']);

        // Sealed-box public key (32 bytes, base64) and the sha256 hex
        // of the poll token; the token and private key never leave.
        $publicKey = base64_decode((string) $payload['public_key'], true);
        $this->assertNotFalse($publicKey);
        $this->assertSame(SODIUM_CRYPTO_BOX_PUBLICKEYBYTES, strlen($publicKey));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $payload['poll_token_hash']);
        $this->assertArrayNotHasKey('poll_token', $payload);
        $this->assertArrayNotHasKey('private_key', $payload);
        $this->assertArrayNotHasKey('secret', $payload);

        // Stored state: public key plain, private key and poll token
        // encrypted, no secret yet.
        $this->assertSame($payload['public_key'], PlatformConfig::get('license.public_key'));
        $this->assertNotNull(PlatformConfig::get('license.private_key_encrypted'));
        $this->assertNotNull(PlatformConfig::get('license.poll_token_encrypted'));
        $this->assertNull(PlatformConfig::get('license.secret_encrypted'));
        $this->assertSame('waiting', PlatformConfig::get('license.activation_state'));

        // POS is blocked with the waiting state for owner and manager.
        $ownerToken = $owner->createToken('pos')->plainTextToken;
        $manager = $this->makeManager($owner);
        $managerToken = $manager->createToken('manager-pos')->plainTextToken;

        $this->withToken($ownerToken)->getJson('/api/v1/license-status')
            ->assertOk()
            ->assertJson([
                'blocked' => true,
                'status' => 'waiting_activation',
                'activation_state' => 'waiting',
                'domain' => 'shop.example.test',
                'contact_mobile' => '01590015140',
                'contact_email' => 'alramim@yahoo.com',
            ]);
        $this->withToken($ownerToken)->getJson('/api/v1/me')
            ->assertStatus(403)
            ->assertJson(['code' => 'ACTIVATION_WAITING']);

        $this->app['auth']->forgetGuards();
        $this->withToken($managerToken)->getJson('/api/v1/me')
            ->assertStatus(403)
            ->assertJson(['code' => 'ACTIVATION_WAITING']);

        // Manager may poll the waiting status (pending), but may not
        // re-request activation.
        $this->withToken($managerToken)->postJson('/api/v1/license-activation-status')
            ->assertOk()
            ->assertJson(['blocked' => true, 'activation_state' => 'waiting']);
        $this->withToken($managerToken)->postJson('/api/v1/license-activation-re-request')
            ->assertStatus(403);

        // The poll sent the stored poll token server-side, and its
        // hash matches the activation request.
        $polls = $this->adminRequestsTo('/api/pos/activation-status');
        $this->assertCount(1, $polls);
        $this->assertSame('shop.example.test', $polls[0]['payload']['domain']);
        $this->assertSame(
            $payload['poll_token_hash'],
            hash('sha256', (string) $polls[0]['payload']['poll_token']),
        );
        $storedValues = PlatformConfig::query()->pluck('value')->implode(' ');
        $this->assertStringNotContainsString((string) $polls[0]['payload']['poll_token'], $storedValues);

        // Public invoice link stays viewable while waiting.
        $public = $this->getJson('/api/v1/public-invoice/INV-999999');
        $this->assertNotSame(403, $public->status());

        // Logout still works while waiting.
        $this->app['auth']->forgetGuards();
        $this->withToken($ownerToken)->postJson('/api/v1/auth/logout')->assertOk();
    }

    public function test_approved_activation_decrypts_stores_secret_and_activates(): void
    {
        $this->adminDataOverrides = ['store_slots' => 5];
        $owner = $this->makeOwner();
        $token = $owner->createToken('pos')->plainTextToken;

        // First poll sends the activation request; admin approves;
        // second poll receives the sealed secret and activates.
        $this->withToken($token)->postJson('/api/v1/license-activation-status')
            ->assertOk()
            ->assertJson(['blocked' => true, 'activation_state' => 'waiting']);

        $this->activationAnswer = 'approved';
        $this->withToken($token)->postJson('/api/v1/license-activation-status')
            ->assertOk()
            ->assertJson([
                'active' => true,
                'blocked' => false,
                'status' => 'active',
                'activation_state' => 'approved',
                'store_slots' => 5,
            ]);

        $this->assertSame(5, $owner->fresh()->store_limit);
        $this->withToken($token)->getJson('/api/v1/me')->assertOk();

        // Secret stored encrypted (never plaintext), activation
        // keypair and poll token deleted after approval.
        $storedSecret = PlatformConfig::get('license.secret_encrypted');
        $this->assertNotNull($storedSecret);
        $this->assertStringNotContainsString($this->activationSecret, (string) $storedSecret);
        $this->assertSame('approved', PlatformConfig::get('license.activation_state'));
        $this->assertNull(PlatformConfig::get('license.public_key'));
        $this->assertNull(PlatformConfig::get('license.private_key_encrypted'));
        $this->assertNull(PlatformConfig::get('license.poll_token_encrypted'));
    }

    public function test_license_check_is_signed_with_per_pos_secret(): void
    {
        $owner = $this->makeOwner();
        $this->approveActivation($owner);
        $this->adminRequests = [];

        $status = app(LicenseService::class)->status(force: true, owner: $owner);
        $this->assertFalse($status['blocked']);

        $checks = $this->adminRequestsTo('/api/pos/license-check');
        $this->assertCount(1, $checks);
        $this->assertSame([
            'domain' => 'shop.example.test',
            'app_url' => 'http://127.0.0.1:8080',
        ], $checks[0]['payload']);

        $sent = $checks[0]['request'];
        $timestamp = $sent->header('X-Laverkhata-Timestamp')[0] ?? '';
        $signature = $sent->header('X-Laverkhata-Signature')[0] ?? '';
        $signingKey = hash('sha256', $this->activationSecret);
        $expected = hash_hmac('sha256', $timestamp.'.'.$checks[0]['body'], $signingKey);

        $this->assertNotSame('', $timestamp);
        $this->assertTrue(hash_equals($expected, $signature));
        $this->assertSame('shop.example.test', $sent->header('X-Laverkhata-Domain')[0] ?? '');
    }

    public function test_rejected_activation_blocks_and_owner_can_re_request(): void
    {
        $owner = $this->makeOwner();
        $token = $owner->createToken('pos')->plainTextToken;
        $license = app(LicenseService::class);

        $license->pollActivation($owner); // activation request
        $firstPublicKey = $this->capturedPublicKey;

        $this->activationAnswer = 'rejected';
        $this->withToken($token)->postJson('/api/v1/license-activation-status')
            ->assertOk()
            ->assertJson([
                'blocked' => true,
                'status' => 'activation_rejected',
                'activation_state' => 'rejected',
                'domain' => 'shop.example.test',
            ]);
        $this->withToken($token)->getJson('/api/v1/me')
            ->assertStatus(403)
            ->assertJson(['code' => 'ACTIVATION_REJECTED']);

        // No automatic polling or re-request after a rejection: a
        // status read and a poll return the stored state only.
        $pollCount = count($this->adminRequestsTo('/api/pos/activation-status'));
        $requestCount = count($this->adminRequestsTo('/api/pos/activation-request'));
        $this->withToken($token)->getJson('/api/v1/license-status')
            ->assertOk()
            ->assertJson(['activation_state' => 'rejected']);
        $this->withToken($token)->postJson('/api/v1/license-activation-status')
            ->assertOk()
            ->assertJson(['activation_state' => 'rejected']);
        $this->assertCount($pollCount, $this->adminRequestsTo('/api/pos/activation-status'));
        $this->assertCount($requestCount, $this->adminRequestsTo('/api/pos/activation-request'));

        // Owner re-requests: fresh keypair, new activation request,
        // back to waiting; approval then activates the POS.
        $this->withToken($token)->postJson('/api/v1/license-activation-re-request')
            ->assertOk()
            ->assertJson(['blocked' => true, 'activation_state' => 'waiting']);
        $this->assertCount($requestCount + 1, $this->adminRequestsTo('/api/pos/activation-request'));
        $this->assertNotSame($firstPublicKey, $this->capturedPublicKey);

        $this->activationAnswer = 'approved';
        $this->withToken($token)->postJson('/api/v1/license-activation-status')
            ->assertOk()
            ->assertJson(['blocked' => false, 'activation_state' => 'approved']);
        $this->withToken($token)->getJson('/api/v1/me')->assertOk();
    }

    public function test_secret_sealed_to_wrong_key_cannot_be_decrypted(): void
    {
        $owner = $this->makeOwner();
        $token = $owner->createToken('pos')->plainTextToken;
        $license = app(LicenseService::class);

        $license->pollActivation($owner); // activation request
        $this->activationAnswer = 'approved';
        $this->sealToWrongKey = true;

        $this->withToken($token)->postJson('/api/v1/license-activation-status')
            ->assertOk()
            ->assertJson([
                'blocked' => true,
                'status' => 'activation_error',
                'activation_state' => 'error',
            ]);
        $this->withToken($token)->getJson('/api/v1/me')
            ->assertStatus(403)
            ->assertJson(['code' => 'ACTIVATION_ERROR']);

        // Nothing was stored from the undecryptable answer.
        $this->assertNull(PlatformConfig::get('license.secret_encrypted'));
        $this->assertSame('error', PlatformConfig::get('license.activation_state'));

        // Recovery: owner re-requests with a fresh keypair and the
        // correctly sealed secret activates the POS.
        $this->sealToWrongKey = false;
        $this->withToken($token)->postJson('/api/v1/license-activation-re-request')
            ->assertOk()
            ->assertJson(['activation_state' => 'waiting']);
        $this->withToken($token)->postJson('/api/v1/license-activation-status')
            ->assertOk()
            ->assertJson(['blocked' => false, 'activation_state' => 'approved']);
    }

    public function test_expired_status_blocks_owner_and_manager_but_not_public_invoice_or_logout(): void
    {
        $owner = $this->makeOwner();
        $manager = $this->makeManager($owner);
        $this->approveActivation($owner);

        $this->licenseCheckMode = 'expired';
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

    public function test_revoked_license_clears_secret_and_returns_to_activation(): void
    {
        $owner = $this->makeOwner();
        $token = $owner->createToken('pos')->plainTextToken;
        $this->approveActivation($owner);
        $this->assertNotNull(PlatformConfig::get('license.secret_encrypted'));
        $requestCount = count($this->adminRequestsTo('/api/pos/activation-request'));

        $this->licenseCheckMode = 'revoked';
        $this->withToken($token)->getJson('/api/v1/license-status?force=1')
            ->assertOk()
            ->assertJson([
                'blocked' => true,
                'status' => 'waiting_activation',
                'activation_state' => 'waiting',
            ]);

        // Secret cleared, a fresh activation request was sent, and
        // the POS API is blocked as waiting again.
        $this->assertNull(PlatformConfig::get('license.secret_encrypted'));
        $this->assertCount($requestCount + 1, $this->adminRequestsTo('/api/pos/activation-request'));
        $this->withToken($token)->getJson('/api/v1/me')
            ->assertStatus(403)
            ->assertJson(['code' => 'ACTIVATION_WAITING']);

        // Re-approval seals a secret to the fresh keypair and the
        // POS opens again.
        $this->licenseCheckMode = 'active';
        $this->activationAnswer = 'approved';
        $this->withToken($token)->postJson('/api/v1/license-activation-status')
            ->assertOk()
            ->assertJson(['blocked' => false, 'activation_state' => 'approved']);
        $this->withToken($token)->getJson('/api/v1/me')->assertOk();
    }

    public function test_unknown_domain_on_license_check_returns_to_activation(): void
    {
        $owner = $this->makeOwner();
        $this->approveActivation($owner);

        $this->licenseCheckMode = 'unknown';
        $status = app(LicenseService::class)->status(force: true, owner: $owner);

        $this->assertTrue($status['blocked']);
        $this->assertSame('waiting', $status['activation_state']);
        $this->assertNull(PlatformConfig::get('license.secret_encrypted'));
    }

    public function test_waiting_state_survives_admin_unreachable(): void
    {
        $owner = $this->makeOwner();
        $license = app(LicenseService::class);

        // Normal read: blocked waiting, no HTTP in the request, a
        // background activation job is queued.
        $status = $license->status(owner: $owner);
        $this->assertTrue($status['blocked']);
        $this->assertSame('waiting', $status['activation_state']);
        $this->assertTrue($status['checking']);
        Http::assertNothingSent();

        // Poll while the admin site is down: still waiting, and the
        // request is retried on the next poll once it is back.
        $this->adminDown = true;
        $status = $license->pollActivation($owner);
        $this->assertTrue($status['blocked']);
        $this->assertSame('waiting', $status['activation_state']);
        $this->assertFalse($status['_reachable']);

        $this->adminDown = false;
        $status = $license->pollActivation($owner);
        $this->assertSame('waiting', $status['activation_state']);
        $this->assertCount(1, $this->adminRequestsTo('/api/pos/activation-request'));
    }

    public function test_local_license_record_decides_until_expiry_without_tms(): void
    {
        $owner = $this->makeOwner();
        $this->approveActivation($owner);

        // TMS unreachable and last contact days ago: the unexpired
        // license record in the POS database is final, no grace.
        $this->travel(2)->days();
        $this->licenseCheckMode = 'unreachable';

        $status = app(LicenseService::class)->status(force: true, owner: $owner);
        $this->assertFalse($status['blocked']);
        $this->assertTrue($status['active']);
        $this->assertFalse($status['grace']);

        $this->travelBack();
    }

    public function test_local_license_still_active_after_long_tms_outage(): void
    {
        $owner = $this->makeOwner();
        $this->approveActivation($owner);

        // No 7-day grace cutoff anymore: only the expire date in
        // the local record blocks the POS.
        $this->travel(20)->days();
        $this->licenseCheckMode = 'unreachable';

        $status = app(LicenseService::class)->status(force: true, owner: $owner);
        $this->assertFalse($status['blocked']);
        $this->assertTrue($status['active']);

        $this->travelBack();
    }

    public function test_normal_check_uses_daily_cache_and_force_rechecks(): void
    {
        $this->adminDataOverrides = ['store_slots' => 3];
        $owner = $this->makeOwner();
        $token = $owner->createToken('pos')->plainTextToken;
        $this->approveActivation($owner);
        $this->assertSame(3, $owner->fresh()->store_limit);
        $this->adminRequests = [];

        // Normal cache reads never call the admin site.
        $this->withToken($token)->getJson('/api/v1/license-status')
            ->assertOk()
            ->assertJson(['blocked' => false, 'status' => 'active', 'store_slots' => 3]);
        app(LicenseService::class)->status(owner: $owner);
        $this->assertCount(0, $this->adminRequestsTo('/api/pos/license-check'));

        // Explicit forced check rechecks synchronously.
        $this->withToken($token)->getJson('/api/v1/license-status?force=1')
            ->assertOk()
            ->assertJson(['blocked' => false, 'status' => 'active']);
        $this->assertCount(1, $this->adminRequestsTo('/api/pos/license-check'));
    }

    public function test_branding_save_while_waiting_resends_request_with_fresh_company(): void
    {
        $owner = $this->makeOwner();
        $license = app(LicenseService::class);
        $license->pollActivation($owner);
        $firstPublicKey = $this->capturedPublicKey;

        $owner->branding_json = ['company_name' => 'Renamed Gadgets'];
        $owner->notification_number = '01800000000';
        $owner->save();

        $status = $license->refreshOnBrandingSaved($owner->fresh());
        $this->assertSame('waiting', $status['activation_state']);

        $requests = $this->adminRequestsTo('/api/pos/activation-request');
        $this->assertCount(2, $requests);
        // Same keypair and poll token, fresh company and phone.
        $this->assertSame($firstPublicKey, $requests[1]['payload']['public_key']);
        $this->assertSame($requests[0]['payload']['poll_token_hash'], $requests[1]['payload']['poll_token_hash']);
        $this->assertSame('Renamed Gadgets', $requests[1]['payload']['company_name']);
        $this->assertSame('01800000000', $requests[1]['payload']['phone']);
    }
}
