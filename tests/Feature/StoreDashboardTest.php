<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Sale\CreateInvoice;
use App\Domain\Pricing\VatMode;
use App\Actions\Stock\PostMovement;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Product;
use App\Models\SerializedUnit;
use App\Models\StockBalance;
use App\Models\StockAdjustment;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StoreDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_manager_dashboard_excludes_profit_and_cost(): void
    {
        [$owner, $store, $manager] = $this->fixture('dashboard-manager');

        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $response = $this->withToken($token)->getJson('/api/v1/store/dashboard?store_id='.$store->id)
            ->assertOk();

        $data = $response->json('data');
        
        // Manager should see operational metrics
        $this->assertArrayHasKey('sales_today', $data);
        $this->assertArrayHasKey('orders_today', $data);
        $this->assertArrayHasKey('low_stock', $data);
        $this->assertArrayHasKey('pending_approvals', $data);
        $this->assertArrayHasKey('charts', $data);
        
        // Manager should NOT see profit/cost
        $this->assertArrayNotHasKey('net_profit', $data);
        $this->assertArrayNotHasKey('cost_of_goods_sold', $data);
        $this->assertArrayNotHasKey('gross_margin', $data);
    }

    public function test_owner_dashboard_includes_profit(): void
    {
        [$owner, $store] = $this->fixture('dashboard-owner');

        $response = $this->actingAs($owner, 'sanctum')->getJson('/api/v1/store/dashboard?store_id='.$store->id)
            ->assertOk();

        $data = $response->json('data');
        
        // Owner should see profit/cost
        $this->assertArrayHasKey('net_profit', $data);
        $this->assertArrayHasKey('cost_of_goods_sold', $data);
        $this->assertArrayHasKey('gross_margin', $data);
    }

    public function test_low_stock_returns_top_10(): void
    {
        [$owner, $store] = $this->fixture('low-stock');

        $this->actingAs($owner, 'sanctum')->getJson('/api/v1/store/dashboard?store_id='.$store->id)
            ->assertOk()
            ->assertJsonPath('data.low_stock', function ($lowStock) {
                $this->assertLessThanOrEqual(10, count($lowStock));
                return true;
            });
    }

    /**
     * @return array{0:Owner,1:Store,2:Manager}
     */
    private function fixture(string $slug): array
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Store '.$slug,
            'slug' => $slug,
            'status' => 'active',
        ]);
        TenantContext::set($store);

        $manager = Manager::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Staff',
            'email' => $slug.'@example.test',
            'username' => $slug,
            'password_hash' => Hash::make('password'),
            'must_change_password' => false,
        ]);

        return [$owner, $store, $manager];
    }
}
