<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Sale\CreateInvoice;
use App\Domain\Pricing\VatMode;
use App\Models\Owner;
use App\Models\Product;
use App\Models\SaleInvoice;
use App\Models\StockBalance;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoicePrintTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_a4_pdf_uses_local_font_and_has_no_remote_resources(): void
    {
        $invoice = $this->invoice();

        TenantContext::clear();
        $response = $this->actingAs(Owner::query()->findOrFail($invoice->owner_id), 'sanctum')
            ->get('/api/v1/invoices/'.$invoice->id.'/print?store_id='.$invoice->store_id.'&format=a4');

        $response->assertOk();
        $pdf = $response->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertStringNotContainsString('http://', $pdf);
        $this->assertStringNotContainsString('https://', $pdf);
        $this->assertStringContainsString('NotoSansBengali', $pdf);
    }

    public function test_thermal_pdf_uses_local_font_and_has_no_remote_resources(): void
    {
        $invoice = $this->invoice();

        TenantContext::clear();
        $response = $this->actingAs(Owner::query()->findOrFail($invoice->owner_id), 'sanctum')
            ->get('/api/v1/invoices/'.$invoice->id.'/print?store_id='.$invoice->store_id.'&format=thermal80');

        $response->assertOk();
        $pdf = $response->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertStringNotContainsString('http://', $pdf);
        $this->assertStringNotContainsString('https://', $pdf);
        $this->assertStringContainsString('NotoSansBengali', $pdf);
    }

    public function test_templates_escape_user_text(): void
    {
        $invoice = $this->invoice();
        $store = Store::query()->findOrFail($invoice->store_id);
        $store->name = '<script>alert(1)</script>';

        $html = view('invoices.a4', [
            'invoice' => $invoice,
            'store' => $store,
            'items' => $invoice->items()->with('product')->get(),
        ])->render();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    private function invoice(): SaleInvoice
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'দোকান',
            'slug' => 'invoice-print',
            'status' => 'active',
        ]);
        TenantContext::set($store);
        $product = Product::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'মোবাইল ফোন',
            'purchase_price' => '100.0000',
            'sale_price' => '200.0000',
            'serialization_policy' => 'none',
            'low_stock_threshold' => 0,
        ]);
        StockBalance::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'quantity_on_hand' => '5.0000',
            'weighted_average_cost' => '100.0000',
        ]);

        $invoice = app(CreateInvoice::class)->execute(
            [['product_id' => $product->id, 'quantity' => 1, 'serialized_unit_ids' => []]],
            null,
            [['method' => 'cash', 'amount' => '200.0000']],
            null,
            VatMode::Exclusive,
        );
        return $invoice;
    }
}
