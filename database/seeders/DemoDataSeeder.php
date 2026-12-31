<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\Purchase\ReceivePurchaseStock;
use App\Actions\Sale\CreateInvoice;
use App\Actions\Stock\PostMovement;
use App\Contracts\AuditLogger;
use App\Domain\Pricing\VatMode;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\CashRegisterSession;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeviceBrand;
use App\Models\DeviceModel;
use App\Models\Expense;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\OwnerDistribution;
use App\Models\OwnerPurchase;
use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductCompatibility;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\ReturnProduct;
use App\Models\SaleInvoice;
use App\Models\SaleReturn;
use App\Models\SerializedUnit;
use App\Models\SmsLog;
use App\Models\StockAdjustment;
use App\Models\StockLedger;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\TillSession;
use App\Models\Warranty;
use App\Models\WarrantyClaim;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Idempotent client-demo data for the existing Tech Asia owner/stores.
 * Every demo row carries a DEMO marker (name / invoice no / mobile / code),
 * so re-running never duplicates. Stock only moves through PostMovement,
 * invoices only through CreateInvoice, received purchases only through
 * ReceivePurchaseStock — the stock ledger stays consistent.
 */
class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        $owner = Owner::query()
            ->where('branding_json->company_name', 'like', '%Tech Asia%')
            ->orWhereHas('stores', fn ($q) => $q->where('slug', 'mainstore'))
            ->with('stores')
            ->first()
            ?? Owner::query()->with('stores')->first();

        if (! $owner || $owner->stores->isEmpty()) {
            $this->command?->warn('No owner/store found. Provision Tech Asia first, then re-run.');

            return;
        }

        $this->seedSuppliers($owner);
        $this->seedOwnerPurchases($owner);
        $this->seedSmsSettingsSample($owner);

        foreach ($owner->stores->values() as $index => $store) {
            TenantContext::set($store);
            try {
                $products = $this->seedCatalog($owner, $store, $index);
                $customers = $this->seedCustomers($owner, $store, $index);
                $this->seedPaymentAccounts($owner, $store);
                $this->seedStorePurchases($owner, $store, $index, $products);
                $invoices = $this->seedInvoices($store, $index, $products, $customers);
                $this->seedReturns($owner, $store, $invoices);
                $this->seedExpenses($owner, $store, $index);
                $this->seedNotifications($owner, $store);
                $this->seedSmsLogs($owner, $store, $invoices);
                $this->seedWarrantyClaim($owner, $store);
                $this->seedOps($owner, $store, $products);
            } finally {
                TenantContext::clear();
            }
        }

        if (! AuditLog::query()->where('action', 'demo_seeded')->where('entity_id', $owner->id)->exists()) {
            app(AuditLogger::class)->record('demo_seeded', 'owner', $owner->id, null, ['demo' => true], 'Demo data seeded for client presentation');
        }

        $this->command?->info('Demo data ready for '.$owner->stores->count().' store(s). Re-running is safe (no duplicates).');
    }

    /** @return array<string, Product> keyed by short key */
    private function seedCatalog(Owner $owner, Store $store, int $storeIndex): array
    {
        $categories = [];
        foreach (['Smartphones', 'Audio', 'Wearables', 'Accessories', 'Chargers & Cables', 'Tablets'] as $name) {
            $categories[$name] = Category::query()->firstOrCreate(
                ['store_id' => $store->id, 'name' => $name],
                ['owner_id' => $owner->id, 'status' => 'active'],
            );
        }

        $brands = [];
        foreach (['Samsung', 'Apple', 'Xiaomi', 'Anker', 'Sony', 'Realme', 'JBL', 'Baseus'] as $name) {
            // Brands are owner-wide: seeding a second store reuses the
            // same brand rows instead of duplicating them per store.
            $brands[$name] = Brand::query()->firstOrCreate(
                ['owner_id' => $owner->id, 'name' => $name],
                ['status' => 'active'],
            );
        }

        // key, name, brand, category, purchase, sale(MRP), qty, serialized, warranty months
        $catalog = [
            ['a56', 'Demo Samsung Galaxy A56 5G 256GB', 'Samsung', 'Smartphones', 38500, 44999, 8, true, 12],
            ['iphone', 'Demo Apple iPhone 16 128GB', 'Apple', 'Smartphones', 98500, 109999, 5, true, 12],
            ['redmi', 'Demo Xiaomi Redmi Note 14 Pro', 'Xiaomi', 'Smartphones', 24500, 28999, 10, true, 12],
            ['realme', 'Demo Realme 13 Pro Plus', 'Realme', 'Smartphones', 27800, 32499, 7, true, 12],
            ['airpods', 'Demo Apple AirPods Pro 2', 'Apple', 'Audio', 19800, 23799, 15, false, 6],
            ['buds', 'Demo Samsung Galaxy Buds3 Pro', 'Samsung', 'Audio', 14200, 17499, 12, false, 6],
            ['sony', 'Demo Sony WH-1000XM5 Headphone', 'Sony', 'Audio', 26500, 31999, 6, true, 12],
            ['jbl', 'Demo JBL Flip 6 Speaker', 'JBL', 'Audio', 8900, 11499, 9, false, 6],
            ['watch', 'Demo Samsung Galaxy Watch 7', 'Samsung', 'Wearables', 24800, 29499, 6, true, 12],
            ['band', 'Demo Xiaomi Smart Band 9', 'Xiaomi', 'Wearables', 3100, 4299, 25, false, 6],
            ['anker65', 'Demo Anker 65W GaN Charger', 'Anker', 'Chargers & Cables', 2150, 3199, 40, false, 18],
            ['cable', 'Demo Baseus 100W Type-C Cable', 'Baseus', 'Chargers & Cables', 420, 750, 80, false, 6],
            ['powerbank', 'Demo Anker PowerCore 20000mAh', 'Anker', 'Accessories', 2650, 3899, 30, false, 18],
            ['case', 'Demo MagSafe Clear Case iPhone 16', 'Baseus', 'Accessories', 380, 850, 60, false, 0],
            ['glass', 'Demo Tempered Glass Protector', 'Baseus', 'Accessories', 120, 350, 120, false, 0],
            ['tab', 'Demo Samsung Galaxy Tab S9 FE', 'Samsung', 'Tablets', 38200, 43999, 4, true, 12],
            ['adapter', 'Demo Samsung 25W PD Adapter', 'Samsung', 'Chargers & Cables', 1150, 1850, 45, false, 6],
            ['mouse', 'Demo Xiaomi Wireless Mouse', 'Xiaomi', 'Accessories', 780, 1299, 35, false, 6],
        ];

        $products = [];
        foreach ($catalog as [$key, $name, $brand, $category, $purchase, $sale, $qty, $serialized, $warranty]) {
            $product = Product::query()->firstOrCreate(
                ['store_id' => $store->id, 'name' => $name],
                [
                    'owner_id' => $owner->id,
                    'brand_id' => $brands[$brand]->id,
                    'category_id' => $categories[$category]->id,
                    'supplier_name' => 'Demo Gadget Wholesale Ltd',
                    'purchase_price' => $purchase,
                    'sale_price' => $sale,
                    'serialization_policy' => $serialized ? 'serialized' : 'none',
                    'low_stock_threshold' => 3,
                    'warranty_months' => $warranty,
                ],
            );
            $products[$key] = $product;

            ProductVariant::query()->firstOrCreate(
                ['store_id' => $store->id, 'product_id' => $product->id, 'name' => 'Demo Standard'],
                ['owner_id' => $owner->id, 'sku' => 'DEMO-'.strtoupper($key).'-'.$storeIndex, 'purchase_price' => $purchase, 'sale_price' => $sale],
            );
            ProductBarcode::query()->firstOrCreate(
                ['store_id' => $store->id, 'product_id' => $product->id, 'code' => 'DEMO-BC-'.strtoupper($key).'-'.$storeIndex],
                ['owner_id' => $owner->id],
            );

            if ($serialized) {
                for ($i = 1; $i <= $qty; $i++) {
                    SerializedUnit::query()->firstOrCreate(
                        ['store_id' => $store->id, 'imei' => sprintf('DEMO%d%s%04d', $storeIndex, strtoupper(substr($key, 0, 4)), $i)],
                        ['owner_id' => $owner->id, 'product_id' => $product->id, 'status' => 'in_stock', 'received_at' => now()->subDays(20)],
                    );
                }
            }

            $alreadyStocked = StockLedger::query()
                ->where('store_id', $store->id)
                ->where('source_type', 'demo_seed')
                ->where('source_id', $product->id)
                ->exists();
            if (! $alreadyStocked) {
                app(PostMovement::class)->execute('receipt', $product, $qty, 'demo_seed', $product->id, ['unit_cost' => $purchase, 'demo' => true]);
            }
        }

        // One soft-deleted product so Deleted Products page has demo content.
        $deleted = Product::query()->withTrashed()->firstOrCreate(
            ['store_id' => $store->id, 'name' => 'Demo Discontinued Feature Phone'],
            ['owner_id' => $owner->id, 'purchase_price' => 1800, 'sale_price' => 2499, 'serialization_policy' => 'none', 'warranty_months' => 6,
                'deletion_remarks' => 'Demo: discontinued model removed from catalog', 'deleted_by_name' => 'Demo Admin', 'deleted_by_role' => 'owner'],
        );
        if (! $deleted->trashed()) {
            $deleted->delete();
        }

        // Device compatibility demo (case fits iPhone 16).
        $deviceBrand = DeviceBrand::query()->firstOrCreate(
            ['store_id' => $store->id, 'name' => 'Apple'],
            ['owner_id' => $owner->id],
        );
        $deviceModel = DeviceModel::query()->firstOrCreate(
            ['store_id' => $store->id, 'device_brand_id' => $deviceBrand->id, 'name' => 'iPhone 16'],
            ['owner_id' => $owner->id],
        );
        ProductCompatibility::query()->firstOrCreate(
            ['store_id' => $store->id, 'product_id' => $products['case']->id, 'device_model_id' => $deviceModel->id],
            ['owner_id' => $owner->id, 'notes' => 'Demo: perfect fit with MagSafe ring'],
        );

        return $products;
    }

    /** @return array<int, Customer> */
    private function seedCustomers(Owner $owner, Store $store, int $storeIndex): array
    {
        $people = [
            ['Demo Karim Ahmed', 'Rampura, Dhaka'], ['Demo Nusrat Jahan', 'Mirpur, Dhaka'],
            ['Demo Tanvir Hasan', 'Uttara, Dhaka'], ['Demo Farhana Islam', 'Dhanmondi, Dhaka'],
            ['Demo Ariful Islam', 'Badda, Dhaka'], ['Demo Sharmin Akter', 'Mohammadpur, Dhaka'],
            ['Demo Rakibul Hasan', 'Khilgaon, Dhaka'], ['Demo Sumaiya Rahman', 'Banani, Dhaka'],
        ];
        $customers = [];
        foreach ($people as $i => [$name, $address]) {
            $customers[] = Customer::query()->firstOrCreate(
                ['store_id' => $store->id, 'mobile' => sprintf('01799%d%05d', $storeIndex, $i + 1)],
                ['owner_id' => $owner->id, 'name' => $name, 'address' => $address, 'status' => 'active', 'notes' => 'Demo customer'],
            );
        }

        return $customers;
    }

    private function seedSuppliers(Owner $owner): void
    {
        $suppliers = [
            ['Demo Gadget Wholesale Ltd', '01899000001', 'Dhaka'],
            ['Demo Mobile Distribution BD', '01899000002', 'Chattogram'],
            ['Demo Accessories Importer', '01899000003', 'Dhaka'],
            ['Demo Samsung Authorized Dealer', '01899000004', 'Dhaka'],
            ['Demo Xiaomi Official Store Supply', '01899000005', 'Gazipur'],
            ['Demo Audio Gear Supplier', '01899000006', 'Dhaka'],
        ];
        foreach ($suppliers as [$name, $mobile, $city]) {
            Supplier::query()->withoutGlobalScopes()->firstOrCreate(
                ['owner_id' => $owner->id, 'mobile' => $mobile],
                ['store_id' => null, 'name' => $name, 'company_name' => $name, 'address' => $city.', Bangladesh', 'status' => 'active', 'notes' => 'Demo supplier'],
            );
        }
    }

    private function seedPaymentAccounts(Owner $owner, Store $store): void
    {
        // Cash is the default invoice method and intentionally not listed here.
        foreach ([
            ['Demo bKash Merchant', 'Mobile Bank', '01799000000'],
            ['Demo Nagad Merchant', 'Mobile Bank', '01899000000'],
            ['Demo City Bank Account', 'Bank', 'DEMO-BANK-001'],
            ['Demo Card POS Machine', 'Card', 'DEMO-CARD-001'],
        ] as [$name, $type, $accountNo]) {
            PaymentAccount::query()->firstOrCreate(
                ['store_id' => $store->id, 'name' => $name],
                ['owner_id' => $owner->id, 'type' => $type, 'account_no' => $accountNo, 'opening_balance' => 0, 'currency' => 'BDT', 'is_active' => true],
            );
        }
    }

    private function seedOwnerPurchases(Owner $owner): void
    {
        $rows = [
            ['DEMO-OP-001', 'Demo Gadget Wholesale Ltd', 30, 486500, 400000, [
                ['productName' => 'Demo Samsung Galaxy A56 5G 256GB', 'brand' => 'Samsung', 'qty' => 10, 'cost' => '38500', 'sale' => '44999'],
                ['productName' => 'Demo Anker 65W GaN Charger', 'brand' => 'Anker', 'qty' => 50, 'cost' => '2150', 'sale' => '3199'],
            ]],
            ['DEMO-OP-002', 'Demo Mobile Distribution BD', 18, 312000, 312000, [
                ['productName' => 'Demo Xiaomi Redmi Note 14 Pro', 'brand' => 'Xiaomi', 'qty' => 12, 'cost' => '24500', 'sale' => '28999'],
                ['productName' => 'Demo Xiaomi Smart Band 9', 'brand' => 'Xiaomi', 'qty' => 40, 'cost' => '3100', 'sale' => '4299'],
            ]],
            ['DEMO-OP-003', 'Demo Audio Gear Supplier', 7, 198750, 100000, [
                ['productName' => 'Demo Apple AirPods Pro 2', 'brand' => 'Apple', 'qty' => 10, 'cost' => '19800', 'sale' => '23799'],
                ['productName' => 'Demo JBL Flip 6 Speaker', 'brand' => 'JBL', 'qty' => 15, 'cost' => '8900', 'sale' => '11499'],
            ]],
        ];

        foreach ($rows as [$invoiceNo, $supplier, $daysAgo, $amount, $paid, $items]) {
            $purchase = OwnerPurchase::query()->firstOrCreate(
                ['owner_id' => $owner->id, 'invoice_no' => $invoiceNo],
                [
                    'supplier_name' => $supplier,
                    'invoice_date' => now()->subDays($daysAgo)->toDateString(),
                    'invoice_amount' => $amount,
                    'paid_amount' => $paid,
                    'due_amount' => $amount - $paid,
                    'items_json' => $items,
                ],
            );

            foreach ($owner->stores->values() as $index => $store) {
                // Real distributions carry the owner invoice number itself
                // (OwnerPurchaseController::distribute), and Confirm Store
                // Purchase matches store entries against it. Older demo runs
                // used a '-DIST-{index}' suffix, so rename those rows in
                // place instead of creating duplicates.
                $distribution = OwnerDistribution::query()
                    ->where('owner_id', $owner->id)
                    ->where('owner_purchase_id', $purchase->id)
                    ->where('store_id', $store->id)
                    ->whereIn('invoice_no', [$invoiceNo, $invoiceNo.'-DIST-'.$index])
                    ->first();
                if (! $distribution) {
                    $distribution = new OwnerDistribution;
                    $distribution->forceFill([
                        'owner_id' => $owner->id,
                        'owner_purchase_id' => $purchase->id,
                        'invoice_no' => $invoiceNo,
                        'store_id' => $store->id,
                        'status' => 'distributed',
                        'items_json' => array_map(fn ($item) => array_merge($item, ['qty' => max(1, intdiv((int) $item['qty'], 2))]), $items),
                    ])->save();
                } elseif ($distribution->invoice_no !== $invoiceNo) {
                    $distribution->forceFill(['invoice_no' => $invoiceNo])->save();
                }
            }
        }
    }

    /** @param array<string, Product> $products */
    private function seedStorePurchases(Owner $owner, Store $store, int $storeIndex, array $products): void
    {
        // Confirm Store Purchase compares a pending store entry with the
        // owner distribution for the same store + invoice number, line by
        // line (product/color or IMEI, qty, purchase price, MRP, brand).
        // Seed one pending example of each outcome per store:
        //  - Match: DEMO-OP-001, lines identical to this store's distribution
        //  - Unmatch: DEMO-OP-002, first line qty one more than distributed
        //  - Not Distributed: DEMO-SP-{store}-006, no owner distribution
        $distributionItems = function (string $invoiceNo, array $fallback) use ($owner, $store): array {
            $items = OwnerDistribution::query()
                ->where('owner_id', $owner->id)
                ->where('store_id', $store->id)
                ->where('invoice_no', $invoiceNo)
                ->first()?->items_json;

            return is_array($items) && $items !== [] ? $items : $fallback;
        };

        $matchItems = $distributionItems('DEMO-OP-001', [
            ['productName' => 'Demo Samsung Galaxy A56 5G 256GB', 'brand' => 'Samsung', 'qty' => 5, 'cost' => '38500', 'sale' => '44999'],
            ['productName' => 'Demo Anker 65W GaN Charger', 'brand' => 'Anker', 'qty' => 25, 'cost' => '2150', 'sale' => '3199'],
        ]);
        $unmatchItems = $distributionItems('DEMO-OP-002', [
            ['productName' => 'Demo Xiaomi Redmi Note 14 Pro', 'brand' => 'Xiaomi', 'qty' => 6, 'cost' => '24500', 'sale' => '28999'],
            ['productName' => 'Demo Xiaomi Smart Band 9', 'brand' => 'Xiaomi', 'qty' => 20, 'cost' => '3100', 'sale' => '4299'],
        ]);
        $unmatchItems[0]['qty'] = (int) ($unmatchItems[0]['qty'] ?? 0) + 1;

        // invoice no, legacy demo invoice nos to convert in place, status,
        // supplier, items, rejection reason
        $rows = [
            ['DEMO-OP-001', [sprintf('DEMO-SP-%d-001', $storeIndex)], 'pending_approval', 'Demo Gadget Wholesale Ltd', $matchItems, null],
            ['DEMO-OP-002', [sprintf('DEMO-SP-%d-005', $storeIndex)], 'pending_approval', 'Demo Mobile Distribution BD', $unmatchItems, null],
            [sprintf('DEMO-SP-%d-006', $storeIndex), [], 'pending_approval', 'Demo Accessories Importer', [
                ['productName' => 'Demo Anker PowerCore 20000mAh', 'brand' => 'Anker', 'qty' => 10, 'cost' => '2650', 'sale' => '3899'],
            ], null],
            [sprintf('DEMO-SP-%d-002', $storeIndex), [], 'approved_awaiting_receipt', 'Demo Accessories Importer', [
                ['productName' => 'Demo Baseus 100W Type-C Cable', 'brand' => 'Baseus', 'qty' => 30, 'cost' => '420', 'sale' => '750'],
            ], null],
            [sprintf('DEMO-SP-%d-003', $storeIndex), [], 'rejected', 'Demo Mobile Distribution BD', [
                ['productName' => 'Demo Realme 13 Pro Plus', 'brand' => 'Realme', 'qty' => 3, 'cost' => '29000', 'sale' => '32499'],
            ], 'Demo: purchase price higher than agreed rate'],
            [sprintf('DEMO-SP-%d-004', $storeIndex), [], 'finalized', 'Demo Gadget Wholesale Ltd', [
                ['productName' => 'Demo Samsung 25W PD Adapter', 'brand' => 'Samsung', 'qty' => 5, 'cost' => '1150', 'sale' => '1850'],
            ], null],
        ];

        foreach ($rows as [$invoiceNo, $legacyInvoiceNos, $status, $supplier, $items, $reason]) {
            $purchase = Purchase::query()
                ->where('store_id', $store->id)
                ->whereIn('invoice_no', array_merge([$invoiceNo], $legacyInvoiceNos))
                ->when($status === 'pending_approval', fn ($q) => $q->where('status', 'pending_approval'))
                ->first();
            if (! $purchase) {
                $purchase = new Purchase;
            }
            // Pending demo examples are refreshed every run so existing rows
            // from older seeder versions convert to Match/Unmatch/Not
            // Distributed; decided rows (approved/rejected/finalized) are
            // only created once so stock history is never rewritten.
            if (! $purchase->exists || $status === 'pending_approval') {
                $purchase->forceFill([
                    'owner_id' => $owner->id,
                    'store_id' => $store->id,
                    'invoice_no' => $invoiceNo,
                    'supplier_name' => $supplier,
                    'status' => $status,
                    'expected_quantity' => array_sum(array_column($items, 'qty')),
                    'received_quantity' => $purchase->exists ? $purchase->received_quantity : 0,
                    'rejection_reason' => $reason,
                    'items_json' => $items,
                ])->save();
            }
            if ($status === 'finalized') {
                app(ReceivePurchaseStock::class)->handle($owner, $store, $purchase);
            }
        }
    }

    /**
     * @param  array<string, Product>  $products
     * @param  array<int, Customer>  $customers
     * @return array<int, SaleInvoice>
     */
    private function seedInvoices(Store $store, int $storeIndex, array $products, array $customers): array
    {
        $existing = SaleInvoice::query()
            ->whereIn('customer_id', array_map(fn ($c) => $c->id, $customers))
            ->orderBy('created_at')
            ->get()
            ->all();
        if ($existing !== []) {
            // Repair runs seeded before ledger backdating existed: the
            // sale stock movements must carry the invoice date, or
            // period COGS lands in the seed month while revenue sits
            // in the invoice month. Idempotent, demo invoices only.
            foreach ($existing as $invoice) {
                DB::table('stock_ledgers')
                    ->where('source_type', 'sale_invoice')
                    ->where('source_id', $invoice->id)
                    ->update(['created_at' => $invoice->created_at]);
            }

            return $existing; // never risk duplicate sales/stock
        }

        $unit = fn (string $key) => SerializedUnit::query()
            ->where('product_id', $products[$key]->id)
            ->where('status', 'in_stock')
            ->first()?->id;

        // lines, customer idx, payments(method, amount|'full'|'half'|0), days ago
        $sales = [
            [[['a56', 1, true], ['glass', 1, false]], 0, [['Cash', 'full']], 0],
            [[['airpods', 1, false], ['cable', 2, false]], 1, [['bKash', 'full']], 1],
            [[['redmi', 1, true]], 2, [['Cash', 'half']], 5],
            [[['anker65', 2, false], ['powerbank', 1, false]], 3, [], 12],
            [[['watch', 1, true], ['band', 1, false]], 4, [['Cash', 'half'], ['Nagad', 'rest']], 35],
            [[['iphone', 1, true], ['case', 1, false]], 5, [['Bank', 'full']], 90],
        ];

        $invoices = [];
        foreach ($sales as [$lines, $customerIdx, $payments, $daysAgo]) {
            $total = 0;
            $lineRows = [];
            foreach ($lines as [$key, $qty, $serialized]) {
                $total += (float) $products[$key]->sale_price * $qty;
                $row = ['product_id' => $products[$key]->id, 'quantity' => $qty, 'warranty_months' => $products[$key]->warranty_months];
                if ($serialized) {
                    $row['serialized_unit_ids'] = [$unit($key)];
                }
                $lineRows[] = $row;
            }

            $paymentRows = [];
            $paidSoFar = 0;
            foreach ($payments as [$method, $amount]) {
                $value = match ($amount) {
                    'full' => $total,
                    'half' => round($total / 2, 2),
                    'rest' => $total - $paidSoFar,
                    default => (float) $amount,
                };
                $paidSoFar += $value;
                $paymentRows[] = ['method' => $method, 'amount' => (string) $value];
            }

            $invoice = app(CreateInvoice::class)->execute(
                $lineRows,
                $customers[$customerIdx]->id,
                $paymentRows,
                null,
                VatMode::Inclusive,
                ['actor_role' => 'owner'],
            );

            if ($daysAgo > 0) {
                $when = now()->subDays($daysAgo);
                DB::table('sale_invoices')->where('id', $invoice->id)->update(['created_at' => $when, 'updated_at' => $when]);
                DB::table('sale_items')->where('sale_invoice_id', $invoice->id)->update(['created_at' => $when, 'updated_at' => $when]);
                DB::table('sales_payments')->where('sale_invoice_id', $invoice->id)->update(['created_at' => $when]);
                DB::table('stock_ledgers')
                    ->where('source_type', 'sale_invoice')
                    ->where('source_id', $invoice->id)
                    ->update(['created_at' => $when]);
            }
            $invoices[] = $invoice;
        }

        return $invoices;
    }

    /** @param array<int, SaleInvoice> $invoices */
    private function seedReturns(Owner $owner, Store $store, array $invoices): void
    {
        if ($invoices === []) {
            return;
        }
        $invoice = $invoices[1] ?? $invoices[0];

        ReturnProduct::query()->firstOrCreate(
            ['store_id' => $store->id, 'invoice_number' => $invoice->invoice_number, 'product_name' => 'Demo Baseus 100W Type-C Cable'],
            [
                'owner_id' => $owner->id,
                'sale_invoice_id' => $invoice->id,
                'quantity' => 1,
                'amount' => 750,
                'reason' => 'Demo: customer changed mind',
                'remarks' => 'Demo return kept in Return Products',
                'action' => 'return_product',
                'deleted_by_name' => 'Demo Admin',
                'deleted_by_role' => 'owner',
                'returned_at' => now()->subDay(),
            ],
        );

        SaleReturn::query()->firstOrCreate(
            ['store_id' => $store->id, 'sale_invoice_id' => $invoice->id, 'reason' => 'Demo: cable connector loose'],
            [
                'owner_id' => $owner->id,
                'type' => 'exchange',
                'status' => 'pending',
                'classification' => 'sellable',
                'refund_amount' => 750,
                'requested_by' => $owner->id,
            ],
        );
    }

    private function seedExpenses(Owner $owner, Store $store, int $storeIndex): void
    {
        // Amounts sized for a small gadget shop against the demo sales
        // (~133k/month, ~19k gross profit): December expenses total
        // 10,750 so the demo Net Profit stays clearly positive and
        // believable instead of showing a loss to clients.
        $rows = [
            ['Shop Rent', 6000, 2], ['Electricity Bill', 1200, 4], ['Internet Bill', 800, 6],
            ['Staff Lunch', 1200, 1], ['Delivery Charge', 450, 0], ['Shop Cleaning', 400, 9],
            ['Marketing Boost', 700, 15], ['Repair and Maintenance', 1200, 40],
        ];
        foreach ($rows as [$cause, $amount, $daysAgo]) {
            $date = now()->subDays($daysAgo)->toDateString();
            $expectedAmount = $amount + ($storeIndex * 100);
            $demoCause = 'Demo '.$cause;

            // Identity is owner + store + demo cause/category only,
            // NEVER expense_date or amount: the date is relative to
            // the seed day (keying on it made a next-day rerun insert
            // a second full set), and amounts may be retuned between
            // seeder versions (keying on amount would leave the old
            // rows behind and insert new ones). A rerun updates the
            // kept row to the current amount/date below. Real
            // expenses are safe: they do not carry the demo marker
            // in both cause and category.
            $matches = Expense::query()
                ->where('owner_id', $owner->id)
                ->where('store_id', $store->id)
                ->where('cause', $demoCause)
                ->where('category', $demoCause)
                ->orderBy('created_at')
                ->get();

            if ($matches->isEmpty()) {
                $expense = Expense::query()->create([
                    'owner_id' => $owner->id,
                    'store_id' => $store->id,
                    'cause' => $demoCause,
                    'category' => $demoCause,
                    'amount' => $expectedAmount,
                    'expense_date' => $date,
                    'submitted_by' => $owner->id,
                    'created_by' => $owner->id,
                    'created_by_type' => 'owner',
                    'status' => 'approved',
                    'approved_by' => $owner->id,
                ]);
            } else {
                // Keep one row (prefer the one already on the target
                // date, else the earliest) and delete demo duplicates
                // left by the old date/amount-keyed reruns. Direct
                // table delete: approved expenses cannot be deleted
                // via the model, and these are demo rows only.
                $expense = $matches->first(fn (Expense $e) => $e->expense_date?->toDateString() === $date)
                    ?? $matches->first();
                $duplicateIds = $matches->reject(fn (Expense $e) => $e->id === $expense->id)
                    ->map(fn (Expense $e) => $e->id)
                    ->all();
                if ($duplicateIds !== []) {
                    DB::table('expenses')->whereIn('id', $duplicateIds)->delete();
                }
            }

            // Entry day = expense day for demo rows (also repairs rows
            // seeded earlier, whose created_at was the seed day for
            // every expense regardless of expense_date, and moves the
            // kept row onto the current relative date). Direct table
            // update: approved expenses are immutable via the model.
            DB::table('expenses')->where('id', $expense->id)
                ->update([
                    'amount' => $expectedAmount,
                    'expense_date' => $date,
                    'created_at' => $date.' 10:00:00',
                    'updated_at' => $date.' 10:00:00',
                ]);
        }
    }

    private function seedNotifications(Owner $owner, Store $store): void
    {
        $rows = [
            ['purchase_pending', 'Demo: '.$store->name.' sent a purchase request for Super Admin approval.', 'owner'],
            ['purchase_approved', 'Demo: purchase approved for '.$store->name.'.', 'manager'],
            ['purchase_rejected', 'Demo: purchase rejected, price higher than agreed rate.', 'manager'],
            ['invoice_return', 'Demo: a product was returned and kept in Return Products.', 'owner'],
            ['cash_difference_alert', 'Demo: cash closing difference of Tk 50 reported.', 'both'],
            ['below_cost_sale', 'Demo: a sale was made below purchase price with approval.', 'owner'],
        ];
        foreach ($rows as [$type, $message, $audience]) {
            Notification::query()->firstOrCreate(
                ['store_id' => $store->id, 'type' => $type, 'message' => $message],
                ['owner_id' => $owner->id, 'meta_json' => ['audience' => $audience, 'demo' => true]],
            );
        }
    }

    /** @param array<int, SaleInvoice> $invoices */
    private function seedSmsLogs(Owner $owner, Store $store, array $invoices): void
    {
        foreach (array_slice($invoices, 0, 4) as $i => $invoice) {
            SmsLog::query()->firstOrCreate(
                ['store_id' => $store->id, 'sale_invoice_id' => $invoice->id],
                [
                    'owner_id' => $owner->id,
                    'mobile' => sprintf('01799%d%05d', 0, $i + 1),
                    'message' => 'Demo: Thank you for shopping at '.$store->name.'. Invoice '.$invoice->invoice_number,
                    'status' => $i === 3 ? 'failed' : 'sent',
                    'provider_response' => 'DEMO',
                ],
            );
        }
    }

    private function seedSmsSettingsSample(Owner $owner): void
    {
        if (empty($owner->sms_settings_json)) {
            $owner->forceFill(['sms_settings_json' => [
                'enabled' => false,
                'provider' => 'bulksmsbd',
                'sender_id' => 'DEMO',
                'message_template' => 'Thank you for shopping at {store}. Invoice {invoice_no}: {link}',
            ]])->save();
        }
    }

    private function seedWarrantyClaim(Owner $owner, Store $store): void
    {
        $warranty = Warranty::query()->where('store_id', $store->id)->first();
        if (! $warranty) {
            return;
        }
        WarrantyClaim::query()->firstOrCreate(
            ['store_id' => $store->id, 'warranty_id' => $warranty->id, 'issue' => 'Demo: battery draining fast, checking under warranty'],
            [
                'owner_id' => $owner->id,
                'serialized_unit_id' => $warranty->serialized_unit_id,
                'status' => 'open',
                'recorded_by' => $owner->id,
            ],
        );
    }

    /** @param array<string, Product> $products */
    private function seedOps(Owner $owner, Store $store, array $products): void
    {
        StockAdjustment::query()->firstOrCreate(
            ['store_id' => $store->id, 'product_id' => $products['glass']->id, 'reason' => 'Demo: 2 pieces cracked during display setup'],
            [
                'owner_id' => $owner->id,
                'requested_by_id' => $owner->id,
                'requested_by_type' => 'owner',
                'quantity_delta' => -2,
                'status' => 'pending',
            ],
        );

        CashRegisterSession::query()->firstOrCreate(
            ['store_id' => $store->id, 'explanation' => 'Demo closed cash session'],
            [
                'owner_id' => $owner->id,
                'opened_by' => $owner->id,
                'closed_by' => $owner->id,
                'opening_cash' => 5000,
                'expected_cash' => 28500,
                'actual_cash' => 28450,
                'difference' => -50,
                'status' => 'closed',
                'closed_at' => now()->subDay(),
            ],
        );
        CashRegisterSession::query()->firstOrCreate(
            ['store_id' => $store->id, 'explanation' => 'Demo open cash session'],
            [
                'owner_id' => $owner->id,
                'opened_by' => $owner->id,
                'opening_cash' => 5000,
                'expected_cash' => 5000,
                'actual_cash' => 0,
                'difference' => 0,
                'status' => 'open',
            ],
        );

        if (! TillSession::query()->where('store_id', $store->id)->where('cart_json', 'like', '%Demo Tempered%')->exists()) {
            TillSession::query()->create([
                'owner_id' => $owner->id,
                'store_id' => $store->id,
                'user_type' => 'owner',
                'user_id' => $owner->id,
                'cart_json' => [['name' => 'Demo Tempered Glass Protector', 'qty' => 1, 'demo' => true]],
                'started_at' => now()->subDay()->startOfHour(),
                'ended_at' => now()->subDay()->startOfHour()->addMinutes(12),
            ]);
        }
    }
}
