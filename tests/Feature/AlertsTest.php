<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Sale\CreateInvoice;
use App\Domain\Pricing\VatMode;
use App\Models\CashRegisterSession;
use App\Models\Manager;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\Product;
use App\Models\SerializedUnit;
use App\Models\StockBalance;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_cash_difference_above_threshold_creates_notification(): void
    {
        [$owner, $store, $manager] = $this->fixture('alert-cash');

        // Create a cash session
        TenantContext::set($store);
        $session = CashRegisterSession::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'opened_by' => $manager->id,
            'opening_cash' => '5000.00',
            'status' => 'open',
        ]);
        TenantContext::clear();

        // Close with a large difference (threshold is 100 BDT)
        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/cash-sessions/'.$session->id.'/close', [
            'store_id' => $store->id,
            'actual_cash' => '3000.00', // 2000 difference
            'explanation' => 'Large discrepancy',
        ])->assertOk();

        // Check notification was created
        $notification = Notification::query()->latest()->first();
        $this->assertNotNull($notification);
        $this->assertSame('cash_difference_alert', $notification->type);
        $this->assertSame($owner->id, $notification->owner_id);
        $this->assertStringContainsString('2000.00', $notification->message);

        // Check audit log
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'alert.created',
            'entity_type' => 'notification',
            'entity_id' => $notification->id,
        ]);
    }

    public function test_sale_below_cost_creates_notification(): void
    {
        [$owner, $store, $manager] = $this->fixture('alert-below-cost');

        TenantContext::set($store);
        $product = Product::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Phone',
            'purchase_price' => '200.0000',
            'sale_price' => '180.0000', // Below cost!
            'serialization_policy' => 'none',
            'low_stock_threshold' => 0,
        ]);
        StockBalance::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'quantity_on_hand' => '10.0000',
            'weighted_average_cost' => '200.0000',
        ]);
        TenantContext::clear();

        // Manager creates invoice with below-cost sale (requires owner approval flag)
        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();

        // Product sale_price is 180, purchase_price is 200 (below cost).
        // Payment must cover the total (180 + VAT if any).
        $response = $this->withToken($token)->postJson('/api/v1/invoices', [
            'store_id' => $store->id,
            'lines' => [[
                'product_id' => $product->id,
                'quantity' => 1,
                'serialized_unit_ids' => [],
            ]],
            'payments' => [['method' => 'cash', 'amount' => '180.0000']],
            'vat_mode' => 'exclusive',
        ]);
        
        if ($response->status() !== 201) {
            $this->fail('Invoice creation failed: ' . $response->getContent());
        }
        $response->assertCreated();

        // Check notification for below-cost sale (requires owner approval)
        $notification = Notification::query()->where('type', 'below_cost_sale')->first();
        $this->assertNotNull($notification);
        $this->assertSame($owner->id, $notification->owner_id);
    }

    public function test_notification_is_tenant_scoped(): void
    {
        [$ownerA, $storeA, $managerA] = $this->fixture('alert-tenant-a');
        [$ownerB, $storeB] = $this->fixture('alert-tenant-b');

        // Create alert in store A
        TenantContext::set($storeA);
        Notification::query()->create([
            'owner_id' => $ownerA->id,
            'store_id' => $storeA->id,
            'type' => 'test_alert',
            'message' => 'Test',
            'read_at' => null,
        ]);
        TenantContext::clear();

        // Owner B should not see it
        $this->actingAs($ownerB, 'sanctum')->getJson('/api/v1/notifications?store_id='.$storeB->id)
            ->assertOk()
            ->assertJsonPath('data', []);

        // Owner A should see it
        $this->actingAs($ownerA, 'sanctum')->getJson('/api/v1/notifications?store_id='.$storeA->id)
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    /**
     * @return array{0:Owner,1:Store,2:Manager}
     */
    private function fixture(string $slug): array
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Store '.$slug,
            'slug' => $slug,
            'status' => 'active',
        ]);
        TenantContext::set($store);

        $manager = Manager::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Staff',
            'email' => $slug.'@example.test',
            'username' => $slug,
            'password_hash' => Hash::make('password'),
            'must_change_password' => false,
        ]);

        return [$owner, $store, $manager];
    }
}
