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

class CategoryBrandTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_categories_are_scoped_to_the_current_store(): void
    {
        [$ownerA, $storeA] = $this->store('store-a');
        [$ownerB, $storeB] = $this->store('store-b');

        TenantContext::set($storeA);
        Category::query()->create($this->categoryAttributes($ownerA, $storeA, 'Phones'));

        TenantContext::set($storeB);
        $categoryB = Category::query()->create($this->categoryAttributes($ownerB, $storeB, 'Laptops'));

        TenantContext::clear();
        $this->actingAs($ownerB, 'sanctum')
            ->getJson('/api/v1/categories?store_id='.$storeB->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Laptops')
            ->assertJsonPath('data.0.id', $categoryB->id);

        $this->actingAs($ownerB, 'sanctum')
            ->getJson('/api/v1/categories?store_id='.$storeA->id)
            ->assertStatus(403);
    }

    public function test_only_owner_can_archive_a_category(): void
    {
        [$owner, $store] = $this->store('owner-store');
        TenantContext::set($store);
        $category = Category::query()->create($this->categoryAttributes($owner, $store, 'Cases'));

        $manager = $this->manager($owner, $store);

        $this->actingAs($manager, 'sanctum')
            ->deleteJson('/api/v1/categories/'.$category->id.'?store_id='.$store->id)
            ->assertStatus(403);

        $this->actingAs($owner, 'sanctum')
            ->deleteJson('/api/v1/categories/'.$category->id.'?store_id='.$store->id)
            ->assertOk();

        $this->assertSoftDeleted('categories', ['id' => $category->id]);
    }

    public function test_category_delete_is_blocked_when_products_exist(): void
    {
        [$owner, $store] = $this->store('blocked-store');
        TenantContext::set($store);
        $category = Category::query()->create($this->categoryAttributes($owner, $store, 'Chargers'));
        Product::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'USB-C Cable',
            'purchase_price' => '100.0000',
            'sale_price' => '150.0000',
            'serialization_policy' => 'none',
            'low_stock_threshold' => 0,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->deleteJson('/api/v1/categories/'.$category->id.'?store_id='.$store->id)
            ->assertStatus(409)
            ->assertJson(['code' => 'CATEGORY_IN_USE']);

        $this->assertDatabaseHas('categories', ['id' => $category->id, 'deleted_at' => null]);
    }

    public function test_brand_list_returns_counts_and_archive_is_owner_only(): void
    {
        [$owner, $store] = $this->store('brand-store');
        TenantContext::set($store);
        $category = Category::query()->create($this->categoryAttributes($owner, $store, 'Audio'));
        $brand = Brand::query()->create($this->brandAttributes($owner, $store, 'Anker'));
        Product::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'Soundcore',
            'purchase_price' => '100.0000',
            'sale_price' => '150.0000',
            'serialization_policy' => 'none',
            'low_stock_threshold' => 0,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/brands?store_id='.$store->id)
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Anker')
            ->assertJsonPath('data.0.products_count', 1)
            ->assertJsonPath('data.0.total_quantity', 0)
            ->assertJsonPath('data.0.categories_count', 1);

        $this->actingAs($this->manager($owner, $store), 'sanctum')
            ->deleteJson('/api/v1/brands/'.$brand->id.'?store_id='.$store->id)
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
    private function categoryAttributes(Owner $owner, Store $store, string $name): array
    {
        return [
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => $name,
            'status' => 'active',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function brandAttributes(Owner $owner, Store $store, string $name): array
    {
        return [
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => $name,
            'status' => 'active',
        ];
    }
}
