<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Sale\CreateInvoice;
use App\Domain\Pricing\VatMode;
use App\Models\Owner;
use App\Models\Product;
use App\Models\SaleInvoice;
use App\Models\SerializedUnit;
use App\Models\StockBalance;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InvoiceConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        if (DB::connection()->transactionLevel() === 0) {
            DB::beginTransaction();
        }

        parent::tearDown();
    }

    public function test_two_concurrent_invoice_calls_on_last_serialized_unit_yield_one_success(): void
    {
        [$owner, $store] = $this->store('invoice-concurrency');
        TenantContext::set($store);
        $product = $this->product($owner, $store, 'imei');
        $balance = StockBalance::query()->create([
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
            'imei' => '123456789012345',
            'status' => 'in_stock',
            'received_at' => now(),
        ]);

        // Make the fixtures visible to a second connection, simulating two
        // checkout requests that both see the same last serialized unit.
        DB::commit();

        $blocker = DB::connection('mysql');
        $blocker->beginTransaction();
        $blocker->table('serialized_units')->where('id', $unit->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        $lines = [[
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => '100.0000',
            'net_amount' => '1.0000',
            'serialized_unit_ids' => [$unit->id],
        ]];
        // One serialized unit at sale_price 100.0000, no discount/VAT, so
        // the server-calculated total is 100.00 and the payment must match
        // it (overpayment is rejected, so the unlocked call must not fail
        // on payment instead of succeeding on the last unit).
        $payments = [['method' => 'cash', 'amount' => '100.0000']];

        try {
            $competingFailed = false;
            try {
                app(CreateInvoice::class)->execute($lines, null, $payments, null, VatMode::Exclusive);
            } catch (QueryException) {
                $competingFailed = true;
            }

            $blocker->rollBack();

            $this->assertTrue($competingFailed, 'The competing checkout must fail while the unit is locked.');
            $this->assertSame(0, SaleInvoice::count());
            $this->assertSame('in_stock', SerializedUnit::query()->findOrFail($unit->id)->status);

            $invoice = app(CreateInvoice::class)->execute($lines, null, $payments, null, VatMode::Exclusive);

            $this->assertSame(1, SaleInvoice::count());
            $this->assertSame(1, SerializedUnit::query()->where('status', 'sold')->count());
            $this->assertSame('0.0000', StockBalance::query()->findOrFail($balance->id)->quantity_on_hand);
            $this->assertSame('100.00', $invoice->total_amount);
        } finally {
            $this->cleanup($owner->id, $store->id);
        }
    }

    public function test_crafted_net_amount_is_ignored_and_totals_are_server_calculated(): void
    {
        [$owner, $store] = $this->store('invoice-crafted');
        TenantContext::set($store);
        $product = $this->product($owner, $store, 'none');
        StockBalance::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'quantity_on_hand' => '10.0000',
            'weighted_average_cost' => '50.0000',
        ]);

        $invoice = app(CreateInvoice::class)->execute(
            [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => '100.0000', 'net_amount' => '1.0000', 'serialized_unit_ids' => []]],
            null,
            [['method' => 'cash', 'amount' => '200.0000']],
            null,
            VatMode::Exclusive,
        );

        $this->assertSame('200.00', $invoice->net_amount);
        $this->assertSame('200.00', $invoice->total_amount);
    }

    public function test_invoice_endpoint_creates_invoice_for_the_authenticated_store(): void
    {
        [$owner, $store] = $this->store('invoice-http');
        TenantContext::set($store);
        $product = $this->product($owner, $store, 'none');
        StockBalance::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'quantity_on_hand' => '5.0000',
            'weighted_average_cost' => '100.0000',
        ]);
        TenantContext::clear();

        $response = $this->actingAs($owner, 'sanctum')->postJson('/api/v1/invoices', [
            'store_id' => $store->id,
            'lines' => [[
                'product_id' => $product->id,
                'quantity' => 1,
                'serialized_unit_ids' => [],
            ]],
            'payments' => [['method' => 'cash', 'amount' => '100.0000']],
            'vat_mode' => 'exclusive',
        ]);

        $response->assertCreated()->assertJsonPath('data.invoice_number', 'INV-000001');
        $this->assertSame(1, SaleInvoice::count());
    }

    /**
     * @return array{0:Owner,1:Store}
     */
    private function store(string $slug): array
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::query()->create(['owner_id' => $owner->id, 'name' => 'Store '.$slug, 'slug' => $slug, 'status' => 'active']);

        return [$owner, $store];
    }

    private function product(Owner $owner, Store $store, string $policy): Product
    {
        return Product::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Item',
            'purchase_price' => '100.0000',
            'sale_price' => '100.0000',
            'serialization_policy' => $policy,
            'low_stock_threshold' => 0,
        ]);
    }

    private function cleanup(string $ownerId, string $storeId): void
    {
        DB::table('sales_payments')->where('store_id', $storeId)->delete();
        DB::table('sale_items')->where('store_id', $storeId)->delete();
        DB::table('sale_invoices')->where('store_id', $storeId)->delete();
        DB::table('audit_logs')->where('store_id', $storeId)->delete();
        DB::table('serialized_units')->where('store_id', $storeId)->delete();
        DB::table('stock_ledgers')->where('store_id', $storeId)->delete();
        DB::table('stock_balances')->where('store_id', $storeId)->delete();
        DB::table('products')->where('store_id', $storeId)->delete();
        DB::table('stores')->where('id', $storeId)->delete();
        DB::table('owners')->where('id', $ownerId)->delete();
    }
}
