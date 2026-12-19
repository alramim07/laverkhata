<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Pricing\VatMode;
use App\Models\Owner;
use App\Models\Product;
use App\Models\Store;
use App\Services\DiscountPolicy;
use App\Services\PricingService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class PricingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_inclusive_vat_quote_matches_spec(): void
    {
        [$owner, $store] = $this->store('pricing');
        TenantContext::set($store);
        $product = $this->product($owner, $store);

        $q = app(PricingService::class)->quote($product, 2, '100.0000', '10.0000', VatMode::Inclusive, '5.0000', '80.0000');
        $this->assertSame('190.00', $q['net']);
        $this->assertSame('9.05', $q['vat_amount']);
    }

    public function test_exclusive_vat_mode_calculates_vat_on_top(): void
    {
        [$owner, $store] = $this->store('pricing-ex');
        TenantContext::set($store);
        $product = $this->product($owner, $store);

        $q = app(PricingService::class)->quote($product, 2, '100.0000', '10.0000', VatMode::Exclusive, '5.0000', '80.0000');
        $this->assertSame('190.00', $q['net']);
        $this->assertSame('9.50', $q['vat_amount']);
        $this->assertSame('199.50', $q['total']);
    }

    public function test_below_cost_blocked_for_manager_without_owner_flag(): void
    {
        [$owner, $store] = $this->store('pricing-cost');
        TenantContext::set($store);
        $product = $this->product($owner, $store);

        $this->expectException(InvalidArgumentException::class);
        app(PricingService::class)->quote($product, 1, '70.0000', null, VatMode::Exclusive, '0.0000', '80.0000', [
            'actor_role' => 'manager',
            'allow_below_cost' => false,
        ]);
    }

    public function test_below_cost_allowed_with_owner_approval_flag_creates_pending_marker(): void
    {
        [$owner, $store] = $this->store('pricing-cost-ok');
        TenantContext::set($store);
        $product = $this->product($owner, $store);

        $q = app(PricingService::class)->quote($product, 1, '70.0000', null, VatMode::Exclusive, '0.0000', '80.0000', [
            'actor_role' => 'manager',
            'allow_below_cost' => true,
        ]);

        $this->assertSame(true, $q['below_cost']);
        $this->assertSame(true, $q['requires_owner_approval']);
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

    private function product(Owner $owner, Store $store): Product
    {
        return Product::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Item',
            'purchase_price' => '80.0000',
            'sale_price' => '100.0000',
            'serialization_policy' => 'none',
            'low_stock_threshold' => 0,
        ]);
    }
}
