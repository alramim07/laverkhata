<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Sale\CreateInvoice;
use App\Domain\Pricing\VatMode;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Product;
use App\Models\SaleInvoice;
use App\Models\SaleReturn;
use App\Models\SerializedUnit;
use App\Models\StockBalance;
use App\Models\Store;
use App\Models\Warranty;
use App\Models\WarrantyClaim;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class WarrantyTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_product_warranty_change_does_not_affect_existing_sale_expiry(): void
    {
        [$owner, $store, $manager, $product, $unit] = $this->fixture('warranty-freeze');

        TenantContext::set($store);
        $invoice = app(CreateInvoice::class)->execute(
            [['product_id' => $product->id, 'quantity' => 1, 'serialized_unit_ids' => [$unit->id]]],
            null,
            [['method' => 'cash', 'amount' => '200.0000']],
            null,
            VatMode::Exclusive,
        );
        TenantContext::clear();

        TenantContext::set($store);
        $unit->load('product');
        $productId = $unit->product_id;
        $productIdStr = is_object($productId) ? (string) $productId : $productId;
        $this->assertNotNull($unit->product, "Product should be loaded: product_id=$productIdStr");
        
        if ($unit->product) {
            $this->assertSame((string) $store->id, (string) $unit->product->store_id);
            $this->assertSame((string) $store->owner_id, (string) $unit->product->owner_id);
            $this->assertSame(6, $unit->product->warranty_months);
        } else {
            // Debug: check if product exists with this ID
            $product = Product::query()->find($productId);
            $this->assertNotNull($product, "Product with ID $productIdStr not found in DB");
            $this->assertSame(6, $product?->warranty_months);
        }
        TenantContext::clear();
        
        TenantContext::set($store);
        $this->assertTrue(Warranty::query()->where('serialized_unit_id', $unit->id)->exists(), 'Warranty should exist');
        $warranty = Warranty::query()->where('serialized_unit_id', $unit->id)->firstOrFail();
        $originalExpiry = $warranty->end_date;
        TenantContext::clear();

        $product->warranty_months = 24;
        $product->save();

        $warranty->refresh();
        $this->assertSame($originalExpiry->format('Y-m-d'), $warranty->end_date->format('Y-m-d'));
        $this->assertSame(6, $warranty->months);
    }

    public function test_manager_can_record_claim_but_not_alter_sale(): void
    {
        [$owner, $store, $manager, $product, $unit] = $this->fixture('warranty-claim');

        TenantContext::set($store);
        $invoice = app(CreateInvoice::class)->execute(
            [['product_id' => $product->id, 'quantity' => 1, 'serialized_unit_ids' => [$unit->id]]],
            null,
            [['method' => 'cash', 'amount' => '200.0000']],
            null,
            VatMode::Exclusive,
        );
        TenantContext::clear();

        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $response = $this->withToken($token)->postJson('/api/v1/warranty/claims', [
            'store_id' => $store->id,
            'serialized_unit_id' => $unit->id,
            'issue' => 'Screen flickering',
        ]);
        $response->assertCreated()->assertJsonPath('data.status', 'open');

        $this->assertSame(1, WarrantyClaim::count());
        $this->assertSame($unit->id, WarrantyClaim::query()->firstOrFail()->serialized_unit_id);

        // First request a return as manager
        $this->withToken($token)->postJson('/api/v1/invoices/'.$invoice->id.'/void', [
            'store_id' => $store->id,
            'reason' => 'Test',
            'classification' => 'sellable',
        ])->assertCreated();
        
        $returnId = SaleReturn::query()->where('sale_invoice_id', $invoice->id)->firstOrFail()->id;
        
        // Manager cannot approve
        $this->withToken($token)->postJson('/api/v1/sale-returns/'.$returnId.'/approve', [
            'store_id' => $store->id,
        ])->assertStatus(401);
    }

    public function test_claim_transitions_warranty_status(): void
    {
        [$owner, $store, $manager, $product, $unit] = $this->fixture('warranty-status');

        TenantContext::set($store);
        $invoice = app(CreateInvoice::class)->execute(
            [['product_id' => $product->id, 'quantity' => 1, 'serialized_unit_ids' => [$unit->id]]],
            null,
            [['method' => 'cash', 'amount' => '200.0000']],
            null,
            VatMode::Exclusive,
        );
        TenantContext::set($store);
        $warranty = Warranty::query()->where('serialized_unit_id', $unit->id)->firstOrFail();
        $this->assertSame('available', $warranty->status);
        TenantContext::clear();

        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/warranty/claims', [
            'store_id' => $store->id,
            'serialized_unit_id' => $unit->id,
            'issue' => 'Battery drain',
        ])->assertCreated();

        TenantContext::set($store);
        $warranty->refresh();
        $this->assertSame('claimed', $warranty->status);
    }

    /**
     * @return array{0:Owner,1:Store,2:Manager,3:Product,4:SerializedUnit}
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

        $product = Product::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Phone',
            'purchase_price' => '100.0000',
            'sale_price' => '200.0000',
            'serialization_policy' => 'imei',
            'low_stock_threshold' => 0,
            'warranty_months' => 6,
        ]);
        StockBalance::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'quantity_on_hand' => '1.0000',
            'weighted_average_cost' => '100.0000',
        ]);
        $unit = SerializedUnit::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'imei' => '99'.$slug,
            'status' => 'in_stock',
            'received_at' => now(),
        ]);

        return [$owner, $store, $manager, $product, $unit];
    }
}
