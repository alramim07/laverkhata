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

    public function test_brand_list_returns_counts_across_all_owner_stores_and_archive_is_owner_only(): void
    {
        [$owner, $store] = $this->store('brand-store');
        $otherStore = $this->additionalStore($owner, 'brand-other-store');
        TenantContext::set($store);
        $category = Category::query()->create($this->categoryAttributes($owner, $store, 'Audio'));
        $brand = Brand::query()->create($this->brandAttributes($owner, 'Anker'));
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
        TenantContext::set($otherStore);
        $otherCategory = Category::query()->create($this->categoryAttributes($owner, $otherStore, 'Chargers'));
        Product::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $otherStore->id,
            'category_id' => $otherCategory->id,
            'brand_id' => $brand->id,
            'name' => 'PowerCore',
            'purchase_price' => '100.0000',
            'sale_price' => '150.0000',
            'serialization_policy' => 'none',
            'low_stock_threshold' => 0,
        ]);
        TenantContext::clear();

        // Counts span every store of the owner, whichever legacy
        // store_id is sent (or none at all).
        foreach (['?store_id='.$store->id, '?store_id='.$otherStore->id, '', '?store_id=legacy-unknown'] as $query) {
            $this->actingAs($owner, 'sanctum')
                ->getJson('/api/v1/brands'.$query)
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.name', 'Anker')
                ->assertJsonPath('data.0.store_id', null)
                ->assertJsonPath('data.0.products_count', 2)
                ->assertJsonPath('data.0.total_quantity', 0)
                ->assertJsonPath('data.0.categories_count', 2);
        }

        $this->actingAs($this->manager($owner, $store), 'sanctum')
            ->deleteJson('/api/v1/brands/'.$brand->id.'?store_id='.$store->id)
            ->assertStatus(403);
    }

    public function test_owner_creates_brand_once_without_store_and_it_is_shared_with_every_store(): void
    {
        [$owner, $store] = $this->store('shared-brand-store');
        $otherStore = $this->additionalStore($owner, 'shared-brand-other');

        $created = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/brands', ['name' => 'Xiaomi'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Xiaomi')
            ->assertJsonPath('data.store_id', null)
            ->assertJsonPath('data.owner_id', $owner->id);
        $brandId = $created->json('data.id');
        $this->assertDatabaseHas('brands', ['id' => $brandId, 'owner_id' => $owner->id, 'name' => 'Xiaomi']);

        // Visible to the manager of each store, with or without store_id.
        foreach ([$store, $otherStore] as $eachStore) {
            $this->actingAs($this->manager($owner, $eachStore), 'sanctum')
                ->getJson('/api/v1/brands?store_id='.$eachStore->id)
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $brandId);
        }
    }

    public function test_manager_can_add_and_rename_owner_wide_brand(): void
    {
        [$owner, $store] = $this->store('manager-brand-store');
        $otherStore = $this->additionalStore($owner, 'manager-brand-other');
        $manager = $this->manager($owner, $store);

        // Manager-created brands belong to the store's owner and are
        // shared with every store of that owner.
        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/brands', ['store_id' => $store->id, 'name' => 'Xiaomi'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Xiaomi')
            ->assertJsonPath('data.store_id', null)
            ->assertJsonPath('data.owner_id', $owner->id);
        $brandId = $created->json('data.id');

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/brands')
            ->assertOk()
            ->assertJsonPath('data.0.id', $brandId);
        $this->actingAs($this->manager($owner, $otherStore), 'sanctum')
            ->getJson('/api/v1/brands')
            ->assertOk()
            ->assertJsonPath('data.0.id', $brandId);

        // A manager may rename any of their owner's brands, even one
        // first added from another store, and a legacy store_id naming
        // another store is ignored rather than rejected.
        $this->actingAs($manager, 'sanctum')
            ->putJson('/api/v1/brands/'.$brandId, ['store_id' => $otherStore->id, 'name' => 'Redmi'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Redmi');

        $otherBrand = Brand::query()->create($this->brandAttributes($owner, 'Oppo'));
        $this->actingAs($manager, 'sanctum')
            ->putJson('/api/v1/brands/'.$otherBrand->id, ['name' => 'Vivo'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Vivo');

        // But a manager still may not remove a brand.
        $this->actingAs($manager, 'sanctum')
            ->deleteJson('/api/v1/brands/'.$brandId)
            ->assertStatus(403);
        $this->assertDatabaseHas('brands', ['id' => $brandId, 'name' => 'Redmi', 'deleted_at' => null]);
    }

    public function test_owner_can_rename_and_remove_unused_brand_but_not_one_in_use_in_any_store(): void
    {
        [$owner, $store] = $this->store('owner-brand-store');
        $otherStore = $this->additionalStore($owner, 'owner-brand-other');
        $unused = Brand::query()->create($this->brandAttributes($owner, 'Nokia'));
        $inUse = Brand::query()->create($this->brandAttributes($owner, 'Samsung'));
        TenantContext::set($otherStore);
        Product::query()->create([
            'owner_id' => $owner->id,
            // The only product using the brand lives in the other store.
            'store_id' => $otherStore->id,
            'brand_id' => $inUse->id,
            'name' => 'Galaxy',
            'purchase_price' => '100.0000',
            'sale_price' => '150.0000',
            'serialization_policy' => 'none',
            'low_stock_threshold' => 0,
        ]);
        TenantContext::clear();

        $this->actingAs($owner, 'sanctum')
            ->patchJson('/api/v1/brands/'.$unused->id, ['name' => 'HMD'])
            ->assertOk()
            ->assertJsonPath('data.name', 'HMD');

        $this->actingAs($owner, 'sanctum')
            ->deleteJson('/api/v1/brands/'.$inUse->id.'?store_id='.$store->id)
            ->assertStatus(409)
            ->assertJson(['code' => 'BRAND_IN_USE']);
        $this->assertDatabaseHas('brands', ['id' => $inUse->id, 'deleted_at' => null]);

        $this->actingAs($owner, 'sanctum')
            ->deleteJson('/api/v1/brands/'.$unused->id)
            ->assertOk();
        $this->assertSoftDeleted('brands', ['id' => $unused->id]);

        // Re-adding a removed name restores the same row.
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/brands', ['name' => 'hmd'])
            ->assertCreated()
            ->assertJsonPath('data.id', $unused->id)
            ->assertJsonPath('data.name', 'hmd');
        $this->assertDatabaseHas('brands', ['id' => $unused->id, 'deleted_at' => null]);
    }

    public function test_brand_name_must_be_unique_per_owner_case_insensitive(): void
    {
        [$owner, $store] = $this->store('unique-brand-store');
        $otherStore = $this->additionalStore($owner, 'unique-brand-other');
        [$otherOwner] = $this->store('unique-brand-other-owner');
        $anker = Brand::query()->create($this->brandAttributes($owner, 'Anker'));
        $baseus = Brand::query()->create($this->brandAttributes($owner, 'Baseus'));

        // Duplicate add (case-insensitive) is rejected, with or without
        // a legacy store_id naming another store of the same owner.
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/brands', ['name' => 'anker'])
            ->assertStatus(422);
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/brands', ['store_id' => $otherStore->id, 'name' => 'ANKER'])
            ->assertStatus(422);

        // Renaming onto an existing name is rejected; keeping the same
        // name on edit is fine.
        $this->actingAs($owner, 'sanctum')
            ->putJson('/api/v1/brands/'.$baseus->id, ['name' => 'ANKER'])
            ->assertStatus(422);
        $this->actingAs($owner, 'sanctum')
            ->putJson('/api/v1/brands/'.$anker->id, ['store_id' => $store->id, 'name' => 'Anker'])
            ->assertOk();

        // A different owner may use the same brand name.
        $this->actingAs($otherOwner, 'sanctum')
            ->postJson('/api/v1/brands', ['name' => 'Anker'])
            ->assertCreated();
    }

    public function test_brands_are_isolated_between_owners(): void
    {
        [$ownerA, $storeA] = $this->store('brand-owner-a');
        [$ownerB, $storeB] = $this->store('brand-owner-b');
        $brandA = Brand::query()->create($this->brandAttributes($ownerA, 'Anker'));
        Brand::query()->create($this->brandAttributes($ownerB, 'Baseus'));

        // Each owner (and their managers) sees only their own brands.
        $this->actingAs($ownerB, 'sanctum')
            ->getJson('/api/v1/brands?store_id='.$storeA->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Baseus');
        $this->actingAs($this->manager($ownerB, $storeB), 'sanctum')
            ->getJson('/api/v1/brands')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Baseus');

        // Another owner's brand cannot be renamed or removed.
        $this->actingAs($ownerB, 'sanctum')
            ->putJson('/api/v1/brands/'.$brandA->id, ['name' => 'Stolen'])
            ->assertStatus(404);
        $this->actingAs($this->manager($ownerB, $storeB), 'sanctum')
            ->putJson('/api/v1/brands/'.$brandA->id, ['name' => 'Stolen'])
            ->assertStatus(404);
        $this->actingAs($ownerB, 'sanctum')
            ->deleteJson('/api/v1/brands/'.$brandA->id)
            ->assertStatus(404);
        $this->assertDatabaseHas('brands', ['id' => $brandA->id, 'name' => 'Anker', 'deleted_at' => null]);
    }

    public function test_same_brand_can_be_used_for_products_in_every_store_but_not_by_another_owner(): void
    {
        [$owner, $store] = $this->store('product-brand-store');
        $otherStore = $this->additionalStore($owner, 'product-brand-other');
        [$otherOwner, $otherOwnerStore] = $this->store('product-brand-other-owner');
        $brand = Brand::query()->create($this->brandAttributes($owner, 'Samsung'));

        TenantContext::set($store);
        $category = Category::query()->create($this->categoryAttributes($owner, $store, 'Phones'));
        TenantContext::set($otherStore);
        $otherCategory = Category::query()->create($this->categoryAttributes($owner, $otherStore, 'Phones'));
        TenantContext::set($otherOwnerStore);
        $foreignCategory = Category::query()->create($this->categoryAttributes($otherOwner, $otherOwnerStore, 'Phones'));
        TenantContext::clear();

        foreach ([[$store, $category, 'Galaxy A'], [$otherStore, $otherCategory, 'Galaxy B']] as [$eachStore, $eachCategory, $name]) {
            $this->actingAs($owner, 'sanctum')->postJson('/api/v1/products', [
                'store_id' => $eachStore->id,
                'category_id' => $eachCategory->id,
                'brand_id' => $brand->id,
                'name' => $name,
                'purchase_price' => '100.0000',
                'sale_price' => '150.0000',
            ])->assertCreated()
                ->assertJsonPath('data.brand_id', $brand->id)
                ->assertJsonPath('data.brand_name', 'Samsung');
        }

        // Stock list brand filter finds the product in the other store.
        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/products?store_id='.$otherStore->id.'&brand_id='.$brand->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Galaxy B');

        // Another owner cannot attach this brand to their product.
        $this->actingAs($otherOwner, 'sanctum')->postJson('/api/v1/products', [
            'store_id' => $otherOwnerStore->id,
            'category_id' => $foreignCategory->id,
            'brand_id' => $brand->id,
            'name' => 'Foreign Galaxy',
            'purchase_price' => '100.0000',
            'sale_price' => '150.0000',
        ])->assertStatus(404);
        $this->assertDatabaseMissing('products', ['name' => 'Foreign Galaxy']);
    }

    private function additionalStore(Owner $owner, string $slug): Store
    {
        return Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Store '.$slug,
            'slug' => $slug,
            'status' => 'active',
        ]);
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
     * Brands are owner-wide: no store_id.
     *
     * @return array<string, mixed>
     */
    private function brandAttributes(Owner $owner, string $name): array
    {
        return [
            'owner_id' => $owner->id,
            'name' => $name,
            'status' => 'active',
        ];
    }
}
