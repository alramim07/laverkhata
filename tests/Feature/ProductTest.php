<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Product;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProductTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_same_barcode_different_brand_is_allowed_but_requires_choice(): void
    {
        [$owner, $store] = $this->store('barcode-store');
        TenantContext::set($store);
        $category = Category::query()->create($this->category($owner, $store, 'Cases'));
        $brandA = Brand::query()->create($this->brand($owner, $store, 'Brand A'));
        $brandB = Brand::query()->create($this->brand($owner, $store, 'Brand B'));

        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/products', [
            'store_id' => $store->id,
            'category_id' => $category->id,
            'brand_id' => $brandA->id,
            'name' => 'Case A',
            'purchase_price' => '100.0000',
            'sale_price' => '150.0000',
            'barcode' => 'SAME-CODE',
        ])->assertCreated();

        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/products', [
            'store_id' => $store->id,
            'category_id' => $category->id,
            'brand_id' => $brandB->id,
            'name' => 'Case B',
            'purchase_price' => '90.0000',
            'sale_price' => '140.0000',
            'barcode' => 'SAME-CODE',
        ])->assertCreated();

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/products/resolve-barcode?store_id='.$store->id.'&code=SAME-CODE')
            ->assertOk();

        $this->assertTrue($response->json('requires_choice'));
        $this->assertCount(2, $response->json('candidates'));
    }

    public function test_duplicate_imei_is_rejected(): void
    {
        [$owner, $store] = $this->store('imei-store');
        TenantContext::set($store);
        $category = Category::query()->create($this->category($owner, $store, 'Phones'));
        $brand = Brand::query()->create($this->brand($owner, $store, 'Samsung'));

        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/products', [
            'store_id' => $store->id,
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'Phone 1',
            'purchase_price' => '100.0000',
            'sale_price' => '150.0000',
            'serialization_policy' => 'serialized',
            'imei' => '123456789012345',
        ])->assertCreated();

        $this->actingAs($owner, 'sanctum')->postJson('/api/v1/products', [
            'store_id' => $store->id,
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'Phone 2',
            'purchase_price' => '100.0000',
            'sale_price' => '150.0000',
            'serialization_policy' => 'serialized',
            'imei' => '123456789012345',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['imei']);
    }

    public function test_manager_product_resource_shows_cost(): void
    {
        [$owner, $store] = $this->store('cost-store');
        TenantContext::set($store);
        $category = Category::query()->create($this->category($owner, $store, 'Audio'));
        $brand = Brand::query()->create($this->brand($owner, $store, 'JBL'));
        $product = Product::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'Speaker',
            'purchase_price' => '100.0000',
            'sale_price' => '150.0000',
            'serialization_policy' => 'none',
            'low_stock_threshold' => 0,
        ]);

        $manager = $this->manager($owner, $store);
        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $response = $this->withToken($token)
            ->getJson('/api/v1/products?store_id='.$store->id)
            ->assertOk();

        // Managers see purchase_price too (owner decision).
        $this->assertSame('100.0000', $response->json('data.0.purchase_price'));
        $this->assertSame('150.0000', $response->json('data.0.sale_price'));
        $this->assertSame($product->id, $response->json('data.0.id'));

        $ownerResponse = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/products?store_id='.$store->id)
            ->assertOk();

        $this->assertSame('100.0000', $ownerResponse->json('data.0.purchase_price'));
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
     * @return array<string, mixed>
     */
    private function brand(Owner $owner, Store $store, string $name): array
    {
        // Brands are owner-wide: no store_id.
        return ['owner_id' => $owner->id, 'name' => $name, 'status' => 'active'];
    }
}
