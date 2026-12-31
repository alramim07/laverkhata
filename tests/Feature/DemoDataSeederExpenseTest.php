<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Owner;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use ReflectionMethod;
use Tests\TestCase;

class DemoDataSeederExpenseTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_expense_seeding_is_idempotent_across_days(): void
    {
        [$owner, $store] = $this->fixture();

        Carbon::setTestNow('2026-12-29 11:00:00');
        $this->seedExpenses($owner, $store);

        // Next-day rerun: relative expense dates shift by one day, which
        // used to miss every existing row and insert a second full set.
        Carbon::setTestNow('2026-12-30 11:00:00');
        $this->seedExpenses($owner, $store);

        $demo = Expense::query()->where('store_id', $store->id)
            ->where('cause', 'like', 'Demo %')->get();
        $this->assertCount(8, $demo);
        // Small-shop amounts: December rows total 10,750 (keeps demo
        // Net Profit positive) plus 1,200 November repair.
        $this->assertSame(11950.0, (float) $demo->sum('amount'));
    }

    public function test_rerun_removes_demo_duplicates_but_keeps_real_expenses(): void
    {
        [$owner, $store] = $this->fixture();

        // Duplicates left by the old date-keyed seeder, carrying the
        // old oversized amount: same demo cause, shifted dates. The
        // rerun must collapse them and update the kept row to the
        // current amount, not insert a new set beside them.
        foreach (['2026-12-27', '2026-12-28'] as $date) {
            $this->expense($owner, $store, 'Demo Shop Rent', 'Demo Shop Rent', '25000.00', $date);
        }
        // A real expense that must never be touched.
        $this->expense($owner, $store, 'Shop Rent', 'Rent', '25000.00', '2026-12-28');

        Carbon::setTestNow('2026-12-30 11:00:00');
        $this->seedExpenses($owner, $store);

        $rent = Expense::query()->where('store_id', $store->id)
            ->where('cause', 'Demo Shop Rent')->get();
        $this->assertCount(1, $rent);
        $this->assertSame(6000.0, (float) $rent->first()->amount);
        $real = Expense::query()->where('store_id', $store->id)
            ->where('cause', 'Shop Rent')->get();
        $this->assertCount(1, $real);
        $this->assertSame(25000.0, (float) $real->first()->amount);
        $demo = Expense::query()->where('store_id', $store->id)
            ->where('cause', 'like', 'Demo %')->get();
        $this->assertCount(8, $demo);
        $this->assertSame(11950.0, (float) $demo->sum('amount'));
    }

    /** @return array{0: Owner, 1: Store} */
    private function fixture(): array
    {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Main Store',
            'slug' => 'mainstore',
            'status' => 'active',
        ]);
        TenantContext::set($store);

        return [$owner, $store];
    }

    private function seedExpenses(Owner $owner, Store $store): void
    {
        $method = new ReflectionMethod(DemoDataSeeder::class, 'seedExpenses');
        $method->invoke(new DemoDataSeeder, $owner, $store, 0);
    }

    private function expense(Owner $owner, Store $store, string $cause, string $category, string $amount, string $date): void
    {
        Expense::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'cause' => $cause,
            'category' => $category,
            'amount' => $amount,
            'expense_date' => $date,
            'submitted_by' => $owner->id,
            'created_by' => $owner->id,
            'created_by_type' => 'owner',
            'status' => 'approved',
            'approved_by' => $owner->id,
        ]);
    }
}
