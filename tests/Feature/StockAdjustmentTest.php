<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Manager;
use App\Models\Owner;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StockAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_manager_adjustment_requires_owner_approval_and_approved_change_updates_stock(): void
    {
        [$owner, $store] = $this->store('adj');
        $manager = $this->manager($owner, $store);
        TenantContext::set($store);
        $product = Product::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Screen',
            'purchase_price' => '10.0000',
            'sale_price' => '20.0000',
            'serialization_policy' => 'none',
            'low_stock_threshold' => 0,
        ]);
        StockBalance::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'quantity_on_hand' => '5.0000',
            'weighted_average_cost' => '10.0000',
        ]);

        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $create = $this->withToken($token)->postJson('/api/v1/stock-adjustments', [
            'store_id' => $store->id,
            'product_id' => $product->id,
            'quantity_delta' => -2,
            'reason' => 'Damaged box',
        ])->assertCreated();

        $adjustmentId = $create->json('data.id');
        $this->assertDatabaseHas('stock_adjustments', ['id' => $adjustmentId, 'status' => 'pending']);
        $this->assertSame('5.0000', StockBalance::query()->where('product_id', $product->id)->value('quantity_on_hand'));

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/stock-adjustments/'.$adjustmentId.'/approve?store_id='.$store->id)
            ->assertOk();

        $this->assertDatabaseHas('stock_adjustments', ['id' => $adjustmentId, 'status' => 'approved']);
        $this->assertSame('3.0000', StockBalance::query()->where('product_id', $product->id)->value('quantity_on_hand'));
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
}
