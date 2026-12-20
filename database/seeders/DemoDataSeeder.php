<?php

namespace Database\Seeders;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use Illuminate\Database\Seeder;

class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        $store = Store::query()->first();

        if (! $store) {
            $this->command?->warn('No store found. Please provision an owner and store first.');
            return;
        }

        $ownerId = $store->owner_id;

        $smartphones = Category::query()->firstOrCreate(
            ['store_id' => $store->id, 'name' => 'Smartphones'],
            ['owner_id' => $ownerId],
        );
        $accessories = Category::query()->firstOrCreate(
            ['store_id' => $store->id, 'name' => 'Accessories'],
            ['owner_id' => $ownerId],
        );

        $samsung = Brand::query()->firstOrCreate(
            ['store_id' => $store->id, 'name' => 'Samsung'],
            ['owner_id' => $ownerId],
        );
        $apple = Brand::query()->firstOrCreate(
            ['store_id' => $store->id, 'name' => 'Apple'],
            ['owner_id' => $ownerId],
        );

        Product::query()->firstOrCreate(
            ['store_id' => $store->id, 'name' => 'Galaxy A55 5G'],
            [
                'owner_id' => $ownerId,
                'category_id' => $smartphones->id,
                'brand_id' => $samsung->id,
                'cost_price' => 35000,
                'selling_price' => 42000,
                'warranty_months' => 12,
            ],
        );

        Product::query()->firstOrCreate(
            ['store_id' => $store->id, 'name' => 'iPhone 15 128GB'],
            [
                'owner_id' => $ownerId,
                'category_id' => $smartphones->id,
                'brand_id' => $apple->id,
                'cost_price' => 88000,
                'selling_price' => 98000,
                'warranty_months' => 12,
            ],
        );

        Product::query()->firstOrCreate(
            ['store_id' => $store->id, 'name' => 'Samsung 25W PD Adapter'],
            [
                'owner_id' => $ownerId,
                'category_id' => $accessories->id,
                'brand_id' => $samsung->id,
                'cost_price' => 1200,
                'selling_price' => 1850,
                'warranty_months' => 6,
            ],
        );

        Customer::query()->firstOrCreate(
            ['store_id' => $store->id, 'mobile' => '01711000001'],
            ['owner_id' => $ownerId, 'name' => 'Karim Ahmed'],
        );
        Customer::query()->firstOrCreate(
            ['store_id' => $store->id, 'mobile' => '01711000002'],
            ['owner_id' => $ownerId, 'name' => 'Nusrat Jahan'],
        );

        Supplier::query()->firstOrCreate(
            ['store_id' => $store->id, 'mobile' => '01811000001'],
            ['owner_id' => $ownerId, 'name' => 'Tech Distributors BD'],
        );
        Supplier::query()->firstOrCreate(
            ['store_id' => $store->id, 'mobile' => '01811000002'],
            ['owner_id' => $ownerId, 'name' => 'Gadget Wholesale Hub'],
        );

        PaymentAccount::query()->firstOrCreate(
            ['store_id' => $store->id, 'name' => 'Cash Drawer'],
            ['owner_id' => $ownerId, 'type' => 'cash', 'account_no' => 'CASH-01'],
        );
        PaymentAccount::query()->firstOrCreate(
            ['store_id' => $store->id, 'name' => 'bKash Merchant'],
            ['owner_id' => $ownerId, 'type' => 'mfs', 'account_no' => '01700000000'],
        );

        $this->command?->info("Demo data seeded for store: {$store->name}");
    }
}
