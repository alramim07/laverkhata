<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\CreateManager;
use App\Actions\SwitchTillUser;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\SaleInvoice;
use App\Models\Store;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // License inactive in these tests (local bypass).
        config(['license.admin_url' => null, 'license.secret' => null, 'license.domain' => 'localhost']);
        Cache::flush();
    }

    public function test_public_invoice_opens_by_invoice_number_and_legacy_token(): void
    {
        $owner = Owner::factory()->create();
        $store = Store::factory()->create(['owner_id' => $owner->id]);
        $token = str_repeat('a', 32);
        SaleInvoice::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'invoice_number' => 'INV-000001',
            'net_amount' => '100.00',
            'vat_amount' => '0.00',
            'total_amount' => '100.00',
            'status' => 'completed',
            'public_token' => $token,
        ]);

        // Owner decision (2026-12-27): the short invoice-number link
        // (domain/INV-000001) is the chosen public format, and legacy
        // token links keep working so old SMS links never break.
        $this->getJson('/api/v1/public-invoice/INV-000001')
            ->assertOk()
            ->assertJsonPath('data.invoice_number', 'INV-000001');
        $this->getJson('/api/v1/public-invoice/'.$token)
            ->assertOk()
            ->assertJsonPath('data.invoice_number', 'INV-000001');
        $this->getJson('/api/v1/public-invoice/INV-999999')->assertStatus(404);
    }

    public function test_manager_identity_is_globally_unique(): void
    {
        $create = app(CreateManager::class);
        $ownerA = Owner::factory()->create();
        $storeA = Store::factory()->create(['owner_id' => $ownerA->id]);
        $create->execute($ownerA, $storeA, 'Manager A', 'a@example.test', 'shareduser', 'password1234', null);

        $ownerB = Owner::factory()->create();
        $storeB = Store::factory()->create(['owner_id' => $ownerB->id]);

        $this->expectException(InvalidArgumentException::class);
        $create->execute($ownerB, $storeB, 'Manager B', 'b@example.test', 'shareduser', 'password1234', null);
    }

    public function test_manager_pin_must_be_unique_in_store_and_not_weak(): void
    {
        $create = app(CreateManager::class);
        $owner = Owner::factory()->create();
        $store = Store::factory()->create(['owner_id' => $owner->id]);
        $create->execute($owner, $store, 'Manager A', 'a@example.test', 'manager-a', 'password1234', '2468');

        try {
            $create->execute($owner, $store, 'Manager B', 'b@example.test', 'manager-b', 'password1234', '2468');
            $this->fail('Duplicate PIN was accepted.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        $create->execute($owner, $store, 'Manager C', 'c@example.test', 'manager-c', 'password1234', '1234');
    }

    public function test_till_pin_locks_after_five_wrong_attempts(): void
    {
        $owner = Owner::factory()->create();
        $store = Store::factory()->create(['owner_id' => $owner->id]);
        Manager::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Manager A',
            'email' => 'a@example.test',
            'username' => 'manager-a',
            'password_hash' => Hash::make('password1234'),
            'pin_hash' => Hash::make('2468'),
            'status' => 'active',
        ]);

        $switch = app(SwitchTillUser::class);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                $switch->execute($owner, $store, '9999');
                $this->fail('Wrong PIN was accepted.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(ThrottleRequestsException::class);
        $switch->execute($owner, $store, '2468');
    }

    public function test_sms_custom_url_ssrf_guard(): void
    {
        $this->assertFalse(SmsService::isSafeCustomUrl('http://example.com/sms'));
        $this->assertFalse(SmsService::isSafeCustomUrl('https://127.0.0.1/sms'));
        $this->assertFalse(SmsService::isSafeCustomUrl('https://169.254.169.254/latest/meta-data'));
        $this->assertFalse(SmsService::isSafeCustomUrl('https://192.168.1.1/sms'));
        $this->assertFalse(SmsService::isSafeCustomUrl('https://localhost/sms'));
        $this->assertFalse(SmsService::isSafeCustomUrl('https://user:pass@example.com/sms'));
        $this->assertTrue(SmsService::isSafeCustomUrl('https://example.com/sms?key={api_key}'));
    }

    public function test_sms_api_key_is_encrypted_at_rest(): void
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $token = $owner->createToken('pos')->plainTextToken;

        $this->withToken($token)->putJson('/api/v1/sms-settings', [
            'enabled' => true,
            'provider' => 'custom',
            'api_url' => 'https://example.com/sms?key={api_key}&number={number}&message={message}',
            'api_key' => 'super-secret-key-1234',
            'sender_id' => 'Laverkhata',
        ])->assertOk()->assertJsonPath('data.api_key_last4', '1234');

        $stored = $owner->fresh()->sms_settings_json;
        $this->assertStringNotContainsString('super-secret-key-1234', json_encode($stored));
        $this->assertSame('super-secret-key-1234', SmsService::settingsFor($owner->fresh())['api_key']);
    }

    public function test_sms_settings_reject_internal_custom_url(): void
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $token = $owner->createToken('pos')->plainTextToken;

        $this->withToken($token)->putJson('/api/v1/sms-settings', [
            'enabled' => true,
            'provider' => 'custom',
            'api_url' => 'https://127.0.0.1/admin',
            'api_key' => 'super-secret-key-1234',
        ])->assertStatus(422);
    }
}
