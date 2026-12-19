<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DeviceBrand;
use App\Models\DeviceModel;
use App\Models\Owner;
use App\Models\Product;
use App\Models\ProductCompatibility;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompatibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_accessory_can_fit_two_models_and_model_lists_two_accessories_scoped_to_store(): void
    {
        [$owner, $store] = $this->store('compat-a');
        [$ownerB, $storeB] = $this->store('compat-b');
        TenantContext::set($store);

        $brand = DeviceBrand::query()->create(['owner_id' => $owner->id, 'store_id' => $store->id, 'name' => 'Apple']);
        $iphone = DeviceModel::query()->create(['owner_id' => $owner->id, 'store_id' => $store->id, 'device_brand_id' => $brand->id, 'name' => 'iPhone 13']);
        $samsungBrand = DeviceBrand::query()->create(['owner_id' => $owner->id, 'store_id' => $store->id, 'name' => 'Samsung']);
        $s24 = DeviceModel::query()->create(['owner_id' => $owner->id, 'store_id' => $store->id, 'device_brand_id' => $samsungBrand->id, 'name' => 'S24']);

        $case = Product::query()->create($this->product($owner, $store, 'Case'));
        $charger = Product::query()->create($this->product($owner, $store, 'Charger'));

        ProductCompatibility::query()->create(['owner_id' => $owner->id, 'store_id' => $store->id, 'product_id' => $case->id, 'device_model_id' => $iphone->id, 'notes' => 'fits']);
        ProductCompatibility::query()->create(['owner_id' => $owner->id, 'store_id' => $store->id, 'product_id' => $case->id, 'device_model_id' => $s24->id, 'notes' => 'fits']);
        ProductCompatibility::query()->create(['owner_id' => $owner->id, 'store_id' => $store->id, 'product_id' => $charger->id, 'device_model_id' => $iphone->id, 'notes' => 'usb-c']);

        TenantContext::set($storeB);
        $bBrand = DeviceBrand::query()->create(['owner_id' => $ownerB->id, 'store_id' => $storeB->id, 'name' => 'Other']);
        $bModel = DeviceModel::query()->create(['owner_id' => $ownerB->id, 'store_id' => $storeB->id, 'device_brand_id' => $bBrand->id, 'name' => 'Other']);
        $bProduct = Product::query()->create($this->product($ownerB, $storeB, 'Other'));
        ProductCompatibility::query()->create(['owner_id' => $ownerB->id, 'store_id' => $storeB->id, 'product_id' => $bProduct->id, 'device_model_id' => $bModel->id]);

        TenantContext::clear();

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/compatibilities?store_id='.$store->id.'&product_id='.$case->id)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/compatibilities?store_id='.$store->id.'&device_model_id='.$iphone->id)
            ->assertOk()
            ->assertJsonCount(2, 'data');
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

    /**
     * @return array<string,mixed>
     */
    private function product(Owner $owner, Store $store, string $name): array
    {
        return [
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => $name,
            'purchase_price' => '10.0000',
            'sale_price' => '20.0000',
            'serialization_policy' => 'none',
            'low_stock_threshold' => 0,
        ];
    }
}
