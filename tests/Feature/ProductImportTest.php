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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProductImportTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_malformed_row_is_reported_and_valid_rows_are_created(): void
    {
        [$owner, $store] = $this->store('import-store');
        TenantContext::set($store);
        $category = Category::query()->create($this->category($owner, $store, 'Cases'));
        $brand = Brand::query()->create($this->brand($owner, $store, 'Anker'));

        $csv = implode("\n", [
            'name,category_id,brand_id,purchase_price,sale_price',
            "Good Product,{$category->id},{$brand->id},100,150",
            "Bad Product,,{$brand->id},100,150",
        ]);
        $file = UploadedFile::fake()->createWithContent('products.csv', $csv);

        $response = $this->actingAs($owner, 'sanctum')->post('/api/v1/products/import', [
            'store_id' => $store->id,
            'file' => $file,
        ], ['Accept' => 'application/json']);

        $response->assertOk();
        $response->assertJsonPath('created', 1);
        $this->assertCount(1, $response->json('errors'));
        $this->assertSame(3, (int) $response->json('errors.0.row')); // row 1 = heading, row 3 = malformed data row
        $this->assertDatabaseHas('products', ['name' => 'Good Product', 'store_id' => $store->id]);
        $this->assertDatabaseMissing('products', ['name' => 'Bad Product', 'store_id' => $store->id]);
    }

    public function test_manager_export_omits_purchase_price_column(): void
    {
        [$owner, $store] = $this->store('export-store');
        TenantContext::set($store);
        $category = Category::query()->create($this->category($owner, $store, 'Audio'));
        $brand = Brand::query()->create($this->brand($owner, $store, 'JBL'));
        Product::query()->create([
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

        $response = $this->withToken($token)->get('/api/v1/products/export?store_id='.$store->id);

        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringContainsString('sale_price', $content);
        $this->assertStringNotContainsString('purchase_price', $content);
        $this->assertStringContainsString('Speaker', $content);

        $ownerResponse = $this->actingAs($owner, 'sanctum')->get('/api/v1/products/export?store_id='.$store->id);
        $ownerResponse->assertOk();
        $ownerContent = $ownerResponse->streamedContent();
        $this->assertStringContainsString('purchase_price', $ownerContent);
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
