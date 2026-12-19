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
use App\Models\StockLedger;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SaleReturnTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_manager_can_request_void_but_cannot_approve(): void
    {
        ['owner' => $owner, 'store' => $store, 'manager' => $manager, 'invoice' => $invoice] = $this->fixture('returns-role');

        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $request = $this->withToken($token)->postJson('/api/v1/invoices/'.$invoice->id.'/void', [
            'store_id' => $store->id,
            'reason' => 'Customer changed mind',
            'classification' => 'sellable',
        ]);
        $request->assertCreated()->assertJsonPath('data.status', 'pending');

        $saleReturn = SaleReturn::query()->firstOrFail();
        $this->assertSame($owner->id, $saleReturn->owner_id);
        $this->assertSame('void', $saleReturn->type);

        $this->withToken($token)->postJson('/api/v1/sale-returns/'.$saleReturn->id.'/approve', [
            'store_id' => $store->id,
        ])->assertStatus(401);

        $this->assertSame('pending', $saleReturn->fresh()->status);
    }

    public function test_damaged_return_does_not_restock_and_original_invoice_survives(): void
    {
        ['store' => $store, 'invoice' => $invoice, 'product' => $product, 'unit' => $unit] = $this->fixture('returns-damaged');

        $saleReturn = SaleReturn::query()->create([
            'owner_id' => $invoice->owner_id,
            'store_id' => $store->id,
            'sale_invoice_id' => $invoice->id,
            'type' => 'full',
            'status' => 'pending',
            'reason' => 'Damaged on return',
            'classification' => 'damaged',
            'refund_amount' => $invoice->total_amount,
        ]);

        TenantContext::clear();
        $this->actingAs(Owner::query()->findOrFail($invoice->owner_id), 'sanctum')
            ->postJson('/api/v1/sale-returns/'.$saleReturn->id.'/approve', ['store_id' => $store->id])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertSame(1, SaleInvoice::query()->whereKey($invoice->id)->count());
        $this->assertSame('damaged', $unit->fresh()->status);
        $this->assertSame('0.0000', StockBalance::query()->where('product_id', $product->id)->value('quantity_on_hand'));
        $this->assertSame(0, StockLedger::query()->where('source_id', $saleReturn->id)->count());
    }

    public function test_sellable_return_restocks_and_audits(): void
    {
        ['store' => $store, 'invoice' => $invoice, 'product' => $product, 'unit' => $unit] = $this->fixture('returns-sellable');

        $saleReturn = SaleReturn::query()->create([
            'owner_id' => $invoice->owner_id,
            'store_id' => $store->id,
            'sale_invoice_id' => $invoice->id,
            'type' => 'full',
            'status' => 'pending',
            'reason' => 'Returned unused',
            'classification' => 'sellable',
            'refund_amount' => $invoice->total_amount,
        ]);

        TenantContext::clear();
        $this->actingAs(Owner::query()->findOrFail($invoice->owner_id), 'sanctum')
            ->postJson('/api/v1/sale-returns/'.$saleReturn->id.'/approve', ['store_id' => $store->id])
            ->assertOk();

        $this->assertSame('in_stock', $unit->fresh()->status);
        $this->assertSame('1.0000', StockBalance::query()->where('product_id', $product->id)->value('quantity_on_hand'));
        $this->assertSame(1, StockLedger::query()->where('type', 'return_in')->where('source_id', $saleReturn->id)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'sale.return_approved', 'entity_id' => $saleReturn->id]);
    }

    /**
     * @return array<string,mixed>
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

        $invoice = app(CreateInvoice::class)->execute(
            [['product_id' => $product->id, 'quantity' => 1, 'serialized_unit_ids' => [$unit->id]]],
            null,
            [['method' => 'cash', 'amount' => '200.0000']],
            null,
            VatMode::Exclusive,
        );

        return compact('owner', 'store', 'manager', 'product', 'unit', 'invoice');
    }
}
