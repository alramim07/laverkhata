<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Product;
use App\Models\SaleInvoice;
use App\Models\SaleItem;
use App\Models\SalesPayment;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProductCustomerPaginationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_product_list_paginates_searches_filters_and_sorts_on_server(): void
    {
        [$owner, $store] = $this->store('page-store');
        TenantContext::set($store);
        $category = Category::query()->create($this->category($owner, $store, 'Phones'));
        $otherCategory = Category::query()->create($this->category($owner, $store, 'Cases'));
        $brand = Brand::query()->create(['owner_id' => $owner->id, 'name' => 'Samsung', 'status' => 'active']);

        for ($i = 1; $i <= 30; $i++) {
            $this->product($owner, $store, sprintf('Phone %02d', $i), [
                'category_id' => $category->id,
                'brand_id' => $brand->id,
                'supplier_name' => 'Alpha Supplier',
                'sale_price' => (string) (1000 + $i),
            ]);
        }
        $this->product($owner, $store, 'Leather Case', [
            'category_id' => $otherCategory->id,
            'supplier_name' => 'Beta Supplier',
            'sale_price' => '500',
        ]);
        TenantContext::clear();

        // Default page: 25 rows, meta carries the filtered total.
        $page1 = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/products?store_id='.$store->id)
            ->assertOk();
        $this->assertCount(25, $page1->json('data'));
        $this->assertSame(31, $page1->json('meta.total'));
        $this->assertSame(31, $page1->json('meta.total_all'));
        $this->assertSame(1, $page1->json('meta.current_page'));
        $this->assertSame(25, $page1->json('meta.per_page'));
        $this->assertSame(2, $page1->json('meta.last_page'));
        $this->assertSame(1, $page1->json('meta.from'));
        $this->assertSame(25, $page1->json('meta.to'));

        $page2 = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/products?store_id='.$store->id.'&page=2')
            ->assertOk();
        $this->assertCount(6, $page2->json('data'));
        $this->assertSame(26, $page2->json('meta.from'));
        $this->assertSame(31, $page2->json('meta.to'));
        $ids = array_merge(
            array_column($page1->json('data'), 'id'),
            array_column($page2->json('data'), 'id'),
        );
        $this->assertCount(31, array_unique($ids));

        // per_page is clamped, never unbounded.
        $clamped = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/products?store_id='.$store->id.'&per_page=1000')
            ->assertOk();
        $this->assertSame(100, $clamped->json('meta.per_page'));

        // Server search + name filters + price sort.
        $filtered = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/products?store_id='.$store->id
                .'&search=phone&brand=Samsung&category=Phones&supplier='.urlencode('Alpha Supplier')
                .'&sort=price-desc&per_page=3')
            ->assertOk();
        $this->assertSame(30, $filtered->json('meta.total'));
        $this->assertSame(31, $filtered->json('meta.total_all'));
        $this->assertSame('Phone 30', $filtered->json('data.0.name'));
        $this->assertSame('Phone 28', $filtered->json('data.2.name'));

        // No-brand sentinel matches only the unbranded product.
        $noBrand = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/products?store_id='.$store->id.'&brand='.urlencode('No Brand'))
            ->assertOk();
        $this->assertSame(1, $noBrand->json('meta.total'));
        $this->assertSame('Leather Case', $noBrand->json('data.0.name'));

        // Filter options come from the whole store scope, not the page.
        $options = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/products?store_id='.$store->id.'&per_page=1&include_filter_options=1')
            ->assertOk();
        $this->assertSame(['Alpha Supplier', 'Beta Supplier'], $options->json('filter_options.suppliers'));
        $this->assertTrue($options->json('filter_options.has_no_brand'));
        $this->assertFalse($options->json('filter_options.has_no_category'));
    }

    public function test_product_all_stores_is_owner_only_and_manager_stays_in_own_store(): void
    {
        [$owner, $storeA] = $this->store('all-a');
        $storeB = Store::query()->create([
            'owner_id' => $owner->id, 'name' => 'Store B', 'slug' => 'all-b', 'status' => 'active',
        ]);
        TenantContext::set($storeA);
        $this->product($owner, $storeA, 'Alpha Product');
        TenantContext::set($storeB);
        $this->product($owner, $storeB, 'Beta Product');

        [$otherOwner, $otherStore] = $this->store('all-other');
        TenantContext::set($otherStore);
        $this->product($otherOwner, $otherStore, 'Foreign Product');
        TenantContext::clear();

        $all = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/products?store_id=all')
            ->assertOk();
        $this->assertSame(2, $all->json('meta.total'));
        $this->assertSame(
            ['Alpha Product', 'Beta Product'],
            array_column($all->json('data'), 'name'),
        );
        $this->assertSame('Store B', $all->json('data.1.store_name'));

        $manager = $this->manager($owner, $storeA);
        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/products?store_id=all')->assertStatus(403);
        $this->withToken($token)->getJson('/api/v1/products?store_id='.$storeB->id)->assertStatus(403);

        $own = $this->withToken($token)
            ->getJson('/api/v1/products?store_id='.$storeA->id)
            ->assertOk();
        $this->assertSame(1, $own->json('meta.total'));
        $this->assertSame('Alpha Product', $own->json('data.0.name'));
    }

    public function test_customer_list_paginates_with_aggregate_totals_and_capped_invoices(): void
    {
        [$owner, $store] = $this->store('customer-store');
        TenantContext::set($store);
        $product = $this->product($owner, $store, 'Galaxy Phone');
        $olderProduct = $this->product($owner, $store, 'Old Model');

        $buyer = $this->customer($owner, $store, '01711111111', 'Buyer One');
        for ($i = 1; $i <= 29; $i++) {
            $this->customer($owner, $store, sprintf('018%08d', $i), sprintf('Customer %02d', $i));
        }

        // Older active invoice, then the latest active invoice.
        $old = $this->invoice($owner, $store, $buyer, 'INV-000001', 'completed', '200.00', '2026-12-01 10:00:00');
        $this->item($owner, $store, $old, $olderProduct, 1);
        $latest = $this->invoice($owner, $store, $buyer, 'INV-000002', 'completed', '800.00', '2026-12-02 10:00:00');
        $this->item($owner, $store, $latest, $product, 2);
        SalesPayment::query()->create([
            'owner_id' => $owner->id, 'store_id' => $store->id,
            'sale_invoice_id' => $latest->id, 'method' => 'cash', 'amount' => '400.00',
        ]);
        // Returned invoice: excluded from totals, number still listed.
        $returned = $this->invoice($owner, $store, $buyer, 'INV-000003', 'returned', '9999.00', '2026-12-03 10:00:00');
        $this->item($owner, $store, $returned, $product, 9);
        // 22 more active invoices push the buyer past the 20 cap.
        for ($i = 4; $i <= 25; $i++) {
            $this->invoice($owner, $store, $buyer, sprintf('INV-%06d', $i), 'completed', '0.00', '2026-12-04 10:00:00');
        }
        TenantContext::clear();

        $page1 = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/customers?store_id='.$store->id)
            ->assertOk();
        $this->assertCount(25, $page1->json('data'));
        $this->assertSame(30, $page1->json('meta.total'));
        $this->assertSame(2, $page1->json('meta.last_page'));

        $page2 = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/customers?store_id='.$store->id.'&page=2')
            ->assertOk();
        $this->assertCount(5, $page2->json('data'));
        $this->assertSame(26, $page2->json('meta.from'));
        $this->assertSame(30, $page2->json('meta.to'));

        // Search by mobile finds the buyer with aggregate totals.
        $found = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/customers?store_id='.$store->id.'&search=01711111111')
            ->assertOk();
        $this->assertSame(1, $found->json('meta.total'));
        $row = $found->json('data.0');
        $this->assertSame('Buyer One', $row['name']);
        $this->assertSame(3, $row['quantity']);
        $this->assertSame('1000.00', $row['total_amount']);
        $this->assertSame('600.00', $row['due_amount']);
        $this->assertSame(24, $row['purchases_count']);
        // Latest ACTIVE invoice is INV-000025 with no items, so the
        // latest product is null exactly as the old eager-load logic
        // behaved; the returned INV-000003 never supplies it either.
        $this->assertNull($row['product_name']);
        $this->assertSame(25, $row['invoices_count']);
        $this->assertCount(20, $row['invoices']);
        $this->assertSame('INV-000025', $row['invoices'][0]['invoice_number']);

        // Search by invoice number, including the returned one.
        $byInvoice = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/customers?store_id='.$store->id.'&search=INV-000003')
            ->assertOk();
        $this->assertSame(1, $byInvoice->json('meta.total'));
        $this->assertSame('Buyer One', $byInvoice->json('data.0.name'));
    }

    public function test_customer_latest_product_and_export_all_filtered(): void
    {
        [$owner, $store] = $this->store('customer-export-store');
        TenantContext::set($store);
        $product = $this->product($owner, $store, 'Latest Gadget');
        $buyer = $this->customer($owner, $store, '01911111111', 'Export Buyer');
        $this->customer($owner, $store, '01922222222', 'Other Buyer');

        $invoice = $this->invoice($owner, $store, $buyer, 'INV-100001', 'completed', '1500.00', '2026-12-05 10:00:00');
        $this->item($owner, $store, $invoice, $product, 3);
        $returned = $this->invoice($owner, $store, $buyer, 'INV-100002', 'void', '500.00', '2026-12-06 10:00:00');
        $this->item($owner, $store, $returned, $product, 1);
        TenantContext::clear();

        $row = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/customers?store_id='.$store->id.'&mobile=01911111111')
            ->assertOk()
            ->json('data.0');
        $this->assertSame('Latest Gadget', $row['product_name']);
        $this->assertSame(3, $row['quantity']);
        $this->assertSame('1500.00', $row['total_amount']);
        $this->assertSame('1500.00', $row['due_amount']);
        $this->assertSame(1, $row['purchases_count']);
        $this->assertSame(
            ['INV-100002', 'INV-100001'],
            array_column($row['invoices'], 'invoice_number'),
        );

        // Export mode returns every filtered customer, not one page.
        $export = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/customers?store_id='.$store->id.'&all=1&search=Buyer')
            ->assertOk();
        $this->assertSame(2, $export->json('meta.total'));
        $this->assertCount(2, $export->json('data'));

        $exportFiltered = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/customers?store_id='.$store->id.'&all=1&search=Export')
            ->assertOk();
        $this->assertSame(1, $exportFiltered->json('meta.total'));
        $this->assertSame('Export Buyer', $exportFiltered->json('data.0.name'));
    }

    public function test_customer_manager_isolation(): void
    {
        [$owner, $storeA] = $this->store('cust-iso-a');
        $storeB = Store::query()->create([
            'owner_id' => $owner->id, 'name' => 'Store B', 'slug' => 'cust-iso-b', 'status' => 'active',
        ]);
        TenantContext::set($storeA);
        $this->customer($owner, $storeA, '01733333333', 'Store A Customer');
        TenantContext::set($storeB);
        $this->customer($owner, $storeB, '01733333333', 'Store B Customer');
        TenantContext::clear();

        $manager = $this->manager($owner, $storeA);
        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $own = $this->withToken($token)
            ->getJson('/api/v1/customers?store_id='.$storeA->id)
            ->assertOk();
        $this->assertSame(1, $own->json('meta.total'));
        $this->assertSame('Store A Customer', $own->json('data.0.name'));

        $this->withToken($token)
            ->getJson('/api/v1/customers?store_id='.$storeB->id)
            ->assertStatus(403);
        $this->withToken($token)
            ->getJson('/api/v1/customers?store_id='.$storeB->id.'&all=1')
            ->assertStatus(403);
    }

    public function test_product_export_all_covers_every_filtered_row(): void
    {
        [$owner, $store] = $this->store('export-all-store');
        $storeB = Store::query()->create([
            'owner_id' => $owner->id, 'name' => 'Export Store B', 'slug' => 'export-all-b', 'status' => 'active',
        ]);
        TenantContext::set($store);
        for ($i = 1; $i <= 30; $i++) {
            $this->product($owner, $store, sprintf('Exportable %02d', $i), [
                'supplier_name' => 'Alpha Supplier',
            ]);
        }
        $this->product($owner, $store, 'Not Exportable', ['supplier_name' => 'Beta Supplier']);
        TenantContext::set($storeB);
        $this->product($owner, $storeB, 'Exportable Other Store', ['supplier_name' => 'Alpha Supplier']);
        TenantContext::clear();

        $response = $this->actingAs($owner, 'sanctum')
            ->get('/api/v1/products/export?store_id='.$store->id.'&all=1&supplier='.urlencode('Alpha Supplier'));
        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringContainsString('Exportable 01', $content);
        $this->assertStringContainsString('Exportable 30', $content);
        $this->assertStringNotContainsString('Not Exportable', $content);
        $this->assertStringNotContainsString('Exportable Other Store', $content);
        $this->assertSame(31, substr_count(trim($content), "\n") + 1); // heading + 30 rows

        $allStores = $this->actingAs($owner, 'sanctum')
            ->get('/api/v1/products/export?store_id=all&all=1&supplier='.urlencode('Alpha Supplier'));
        $allStores->assertOk();
        $allContent = $allStores->streamedContent();
        $this->assertStringContainsString('store_name', $allContent);
        $this->assertStringContainsString('Exportable Other Store', $allContent);
        $this->assertStringContainsString('Export Store B', $allContent);

        $manager = $this->manager($owner, $store);
        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->get('/api/v1/products/export?store_id=all&all=1')
            ->assertStatus(403);
    }

    /**
     * @return array{0: Owner, 1: Store}
     */
    private function store(string $slug): array
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Store '.$slug,
            'slug' => $slug,
            'status' => 'active',
        ]);

        return [$owner, $store];
    }

    private function manager(Owner $owner, Store $store): Manager
    {
        return Manager::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Manager',
            'email' => 'manager-'.$store->id.'@example.test',
            'username' => 'manager-'.$store->id,
            'password_hash' => Hash::make('password'),
            'must_change_password' => false,
            'status' => 'active',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function category(Owner $owner, Store $store, string $name): array
    {
        return ['owner_id' => $owner->id, 'store_id' => $store->id, 'name' => $name, 'status' => 'active'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function product(Owner $owner, Store $store, string $name, array $overrides = []): Product
    {
        return Product::query()->create(array_merge([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => $name,
            'purchase_price' => '100.0000',
            'sale_price' => '150.0000',
            'serialization_policy' => 'none',
            'low_stock_threshold' => 0,
        ], $overrides));
    }

    private function customer(Owner $owner, Store $store, string $mobile, string $name): Customer
    {
        return Customer::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => $name,
            'mobile' => $mobile,
            'status' => 'active',
        ]);
    }

    private function invoice(
        Owner $owner,
        Store $store,
        Customer $customer,
        string $number,
        string $status,
        string $total,
        string $createdAt,
    ): SaleInvoice {
        $invoice = SaleInvoice::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'customer_id' => $customer->id,
            'invoice_number' => $number,
            'net_amount' => $total,
            'vat_amount' => '0.00',
            'total_amount' => $total,
            'status' => $status,
        ]);
        DB::table('sale_invoices')->where('id', $invoice->id)->update([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        return $invoice;
    }

    private function item(Owner $owner, Store $store, SaleInvoice $invoice, Product $product, int $quantity): SaleItem
    {
        return SaleItem::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'sale_invoice_id' => $invoice->id,
            'product_id' => $product->id,
            'quantity' => $quantity,
            'unit_price' => '100.0000',
            'net_amount' => '100.00',
            'vat_amount' => '0.00',
        ]);
    }
}
