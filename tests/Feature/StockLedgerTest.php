<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Stock\PostMovement;
use App\Models\Owner;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\Store;
use App\Services\WeightedAverageCost;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class StockLedgerTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_two_receipts_yield_weighted_average_and_negative_stock_is_rejected(): void
    {
        [$owner, $store] = $this->store('stock-a');
        TenantContext::set($store);
        $product = Product::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Cable',
            'purchase_price' => '0.0000',
            'sale_price' => '0.0000',
            'serialization_policy' => 'none',
            'low_stock_threshold' => 0,
        ]);

        /** @var PostMovement $post */
        $post = app(PostMovement::class);
        $post->execute('receipt', $product, 10, 'purchase', 'p1', ['unit_cost' => '100.0000']);
        $post->execute('receipt', $product, 10, 'purchase', 'p2', ['unit_cost' => '120.0000']);

        $balance = StockBalance::query()->where('product_id', $product->id)->firstOrFail();
        $this->assertSame('20.0000', $balance->quantity_on_hand);
        $this->assertSame('110.0000', $balance->weighted_average_cost);

        $this->expectException(InvalidArgumentException::class);
        $post->execute('sale', $product, 25, 'invoice', 'i1', []);
    }

    public function test_weighted_average_cost_service_matches_spec(): void
    {
        $svc = new WeightedAverageCost();
        $balance = new StockBalance(['quantity_on_hand' => '10.0000', 'weighted_average_cost' => '100.0000']);
        $this->assertSame('110.0000', $svc->next($balance, 10, '120.0000'));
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
}
