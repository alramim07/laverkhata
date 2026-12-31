<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Sale\CreateInvoice;
use App\Domain\Pricing\VatMode;
use App\Actions\Stock\PostMovement;
use App\Models\Expense;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Product;
use App\Models\SerializedUnit;
use App\Models\StockBalance;
use App\Models\StockAdjustment;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_manager_dashboard_includes_net_profit_but_not_cost(): void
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
        
        // Manager sees their own store's Net Profit (0.00 here: no sales or
        // expenses in the fixture); raw COGS/gross margin stay owner-only.
        $response->assertJsonPath('this_month.net_profit', '0.00');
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

    public function test_monthly_net_profit_uses_invoice_and_expense_dates(): void
    {
        [$owner, $store] = $this->fixture('dashboard-profit-period');

        $product = Product::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Profit Widget',
            'purchase_price' => '60.0000',
            'sale_price' => '100.0000',
            'serialization_policy' => 'none',
            'low_stock_threshold' => 0,
        ]);
        StockBalance::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'quantity_on_hand' => '10.0000',
            'weighted_average_cost' => '60.0000',
        ]);

        $sell = fn () => app(CreateInvoice::class)->execute(
            [['product_id' => $product->id, 'quantity' => 1, 'serialized_unit_ids' => []]],
            null,
            [['method' => 'cash', 'amount' => '100.0000']],
            null,
            VatMode::Exclusive,
        );

        // Current month sale: revenue 100, COGS 60.
        $sell();

        // Older sale backdated to last month (demo-seed style): its
        // revenue AND its COGS belong to last month, even though the
        // stock-ledger row was written today.
        $oldInvoice = $sell();
        $lastMonth = now()->subMonthNoOverflow()->startOfMonth()->addDays(2);
        DB::table('sale_invoices')->where('id', $oldInvoice->id)
            ->update(['created_at' => $lastMonth, 'updated_at' => $lastMonth]);

        // Expenses: expense_date decides the month, not entry day.
        foreach ([[now()->toDateString(), '10.00'], [$lastMonth->toDateString(), '999.00']] as [$date, $amount]) {
            Expense::query()->create([
                'owner_id' => $owner->id,
                'store_id' => $store->id,
                'category' => 'Test',
                'cause' => 'Test '.$date,
                'amount' => $amount,
                'expense_date' => $date,
                'submitted_by' => $owner->id,
                'created_by' => $owner->id,
                'created_by_type' => 'owner',
                'status' => 'approved',
                'approved_by' => $owner->id,
            ]);
        }

        TenantContext::clear();
        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/store/dashboard?store_id='.$store->id)
            ->assertOk()
            ->assertJsonPath('this_month.total_sales', '100.00')
            // 100 revenue - 60 COGS - 10 expense; the backdated sale's
            // COGS and last month's 999 expense stay out.
            ->assertJsonPath('this_month.net_profit', '30.00');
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
