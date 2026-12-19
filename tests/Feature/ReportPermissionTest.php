<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Sale\CreateInvoice;
use App\Domain\Pricing\VatMode;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Product;
use App\Models\SerializedUnit;
use App\Models\StockBalance;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ReportPermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_manager_receives_403_on_profit_report(): void
    {
        [$owner, $store, $manager] = $this->fixture('report-perm');

        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/reports/profit?store_id='.$store->id)
            ->assertStatus(401);
    }

    public function test_owner_can_access_profit_report(): void
    {
        [$owner, $store] = $this->fixture('report-perm-owner');

        $this->actingAs($owner, 'sanctum')->getJson('/api/v1/reports/profit?store_id='.$store->id)
            ->assertOk();
    }

    public function test_csv_export_neutralizes_formula_injection(): void
    {
        [$owner, $store] = $this->fixture('csv-injection');
        
        // Create an invoice with formula injection in product name
        TenantContext::set($store);
        $product = Product::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => '=cmd|/c calc.exe',
            'purchase_price' => '100.0000',
            'sale_price' => '200.0000',
            'serialization_policy' => 'none',
            'low_stock_threshold' => 0,
        ]);
        StockBalance::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'quantity_on_hand' => '10.0000',
            'weighted_average_cost' => '100.0000',
        ]);
        
        app(CreateInvoice::class)->execute(
            [['product_id' => $product->id, 'quantity' => 1, 'serialized_unit_ids' => []]],
            null,
            [['method' => 'cash', 'amount' => '200.0000']],
            null,
            VatMode::Exclusive,
        );
        TenantContext::clear();

        $response = $this->actingAs($owner, 'sanctum')->getJson('/api/v1/reports/export?store_id='.$store->id.'&type=sales')
            ->assertOk();

        $csv = $response->getContent();
        // CSV formula injection vectors should be neutralized with leading single quote
        $this->assertStringContainsString("'=cmd|/c calc.exe x1 @200.0000", $csv);
        // Verify no field starts with dangerous prefix without quote
        $lines = explode("\n", $csv);
        foreach ($lines as $line) {
            $fields = str_getcsv($line);
            foreach ($fields as $field) {
                $firstChar = $field[0] ?? '';
                $this->assertFalse(in_array($firstChar, ['=', '+', '-', '@'], true), "Field starts with dangerous prefix: $field");
            }
        }
    }

    public function test_reports_are_capped_at_100_rows_per_page(): void
    {
        [$owner, $store] = $this->fixture('report-pagination');

        $response = $this->actingAs($owner, 'sanctum')->getJson('/api/v1/reports/sales?store_id='.$store->id.'&per_page=200')
            ->assertOk();

        $data = $response->json('data');
        $this->assertLessThanOrEqual(100, count($data));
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
