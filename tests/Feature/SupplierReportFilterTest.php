<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Manager;
use App\Models\Owner;
use App\Models\OwnerPurchase;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Supplier Report calendar filters (owner only), mirroring the Sell
 * Report: Daily date/month/year modes, Monthly year + optional month,
 * Yearly optional year + optional month (that month grouped by year).
 * Rows are per supplier + bucket, newest first, and the summary must
 * follow the same calendar filter + supplier selection; the frontend
 * Excel/PDF exports are built from the same rows payload asserted here.
 * Purchase date is invoice_date, falling back to created_at.
 */
class SupplierReportFilterTest extends TestCase
{
    use RefreshDatabase;

    private int $purchaseSeq = 0;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_daily_date_mode_shows_only_that_day(): void
    {
        [$owner] = $this->fixture('sup-daily-date');
        $this->purchase($owner, 'Alpha Traders', '2025-12-10', 5, '1000.00', '600.00');
        $this->purchase($owner, 'Beta Mobile', '2025-12-10', 2, '500.00', '500.00');
        $this->purchase($owner, 'Alpha Traders', '2025-12-11', 9, '9000.00', '0.00');

        $data = $this->report($owner, 'period=daily&daily_mode=date&date=2025-12-10');

        $this->assertSame('date', $data['filter']['daily_mode']);
        $this->assertSame('2025-12-10', $data['filter']['date']);
        $this->assertSame(2025, $data['filter']['year']);
        $this->assertSame(12, $data['filter']['month']);
        $this->assertNull($data['supplier']);
        // Same day, supplier A-Z.
        $this->assertSame(['Alpha Traders', 'Beta Mobile'], collect($data['rows'])->pluck('supplier_name')->all());
        $this->assertSame('2025-12-10', $data['rows'][0]['bucket']);
        $this->assertSame('10 Dec 2025', $data['rows'][0]['label']);
        $this->assertSame(1, $data['rows'][0]['invoices']);
        $this->assertSame(5, $data['rows'][0]['total_products']);
        $this->assertSame('1000.00', $data['rows'][0]['invoice_amount']);
        $this->assertSame('600.00', $data['rows'][0]['paid_amount']);
        $this->assertSame('400.00', $data['rows'][0]['due_amount']);
        $this->assertSame(2, $data['summary']['total_invoices']);
        $this->assertSame(7, $data['summary']['total_products']);
        $this->assertSame('1500.00', $data['summary']['total_invoice_amount']);
        $this->assertSame('1100.00', $data['summary']['total_paid_amount']);
        $this->assertSame('400.00', $data['summary']['total_due_amount']);
    }

    public function test_daily_month_mode_shows_days_of_that_month_newest_first(): void
    {
        [$owner] = $this->fixture('sup-daily-month');
        $this->purchase($owner, 'Alpha Traders', '2025-11-05', 1, '50.00', '50.00');
        $this->purchase($owner, 'Alpha Traders', '2025-12-02', 2, '100.00', '40.00');
        $this->purchase($owner, 'Alpha Traders', '2025-12-20', 3, '300.00', '300.00');
        $this->purchase($owner, 'Beta Mobile', '2025-12-20', 4, '400.00', '100.00');

        $data = $this->report($owner, 'period=daily&daily_mode=month&year=2025&month=12');

        $this->assertSame('month', $data['filter']['daily_mode']);
        $this->assertSame(2025, $data['filter']['year']);
        $this->assertSame(12, $data['filter']['month']);
        // Only days with purchases, newest day first, supplier A-Z in a day.
        $this->assertSame(
            ['2025-12-20|Alpha Traders', '2025-12-20|Beta Mobile', '2025-12-02|Alpha Traders'],
            collect($data['rows'])->map(fn (array $r): string => $r['bucket'].'|'.$r['supplier_name'])->all(),
        );
        $this->assertSame(3, $data['summary']['total_invoices']);
        $this->assertSame(9, $data['summary']['total_products']);
        $this->assertSame('800.00', $data['summary']['total_invoice_amount']);
        $this->assertSame('440.00', $data['summary']['total_paid_amount']);
        $this->assertSame('360.00', $data['summary']['total_due_amount']);
    }

    public function test_daily_year_mode_shows_days_of_that_year(): void
    {
        [$owner] = $this->fixture('sup-daily-year');
        $this->purchase($owner, 'Alpha Traders', '2025-01-15', 1, '100.00', '100.00');
        $this->purchase($owner, 'Alpha Traders', '2025-12-15', 2, '200.00', '50.00');
        $this->purchase($owner, 'Alpha Traders', '2024-12-15', 9, '999.00', '999.00');

        $data = $this->report($owner, 'period=daily&daily_mode=year&year=2025');

        $this->assertSame('year', $data['filter']['daily_mode']);
        $this->assertSame(2025, $data['filter']['year']);
        $this->assertNull($data['filter']['month']);
        $this->assertSame(['2025-12-15', '2025-01-15'], collect($data['rows'])->pluck('bucket')->all());
        $this->assertSame(2, $data['summary']['total_invoices']);
        $this->assertSame('300.00', $data['summary']['total_invoice_amount']);
        $this->assertSame('150.00', $data['summary']['total_due_amount']);
    }

    public function test_daily_defaults_to_current_month(): void
    {
        [$owner] = $this->fixture('sup-daily-default');
        $today = Carbon::today();
        $this->purchase($owner, 'Alpha Traders', $today->format('Y-m-d'), 1, '100.00', '100.00');
        $this->purchase($owner, 'Alpha Traders', $today->copy()->subMonthNoOverflow()->format('Y-m-d'), 9, '999.00', '999.00');

        $data = $this->report($owner, 'period=daily');

        $this->assertSame('month', $data['filter']['daily_mode']);
        $this->assertSame($today->year, $data['filter']['year']);
        $this->assertSame($today->month, $data['filter']['month']);
        $this->assertCount(1, $data['rows']);
        $this->assertSame($today->format('Y-m-d'), $data['rows'][0]['bucket']);
        $this->assertSame('100.00', $data['summary']['total_invoice_amount']);
    }

    public function test_monthly_year_and_optional_month(): void
    {
        [$owner] = $this->fixture('sup-monthly');
        $this->purchase($owner, 'Alpha Traders', '2025-01-10', 1, '100.00', '100.00');
        $this->purchase($owner, 'Alpha Traders', '2025-12-10', 2, '200.00', '80.00');
        $this->purchase($owner, 'Beta Mobile', '2025-12-20', 3, '300.00', '300.00');
        $this->purchase($owner, 'Alpha Traders', '2024-12-10', 9, '999.00', '999.00');

        $allMonths = $this->report($owner, 'period=monthly&year=2025');
        $this->assertSame(2025, $allMonths['filter']['year']);
        $this->assertNull($allMonths['filter']['month']);
        $this->assertNull($allMonths['filter']['daily_mode']);
        // Newest month first, supplier A-Z within December.
        $this->assertSame(
            ['December 2025|Alpha Traders', 'December 2025|Beta Mobile', 'January 2025|Alpha Traders'],
            collect($allMonths['rows'])->map(fn (array $r): string => $r['label'].'|'.$r['supplier_name'])->all(),
        );
        $this->assertSame('2025-12', $allMonths['rows'][0]['bucket']);
        $this->assertSame(3, $allMonths['summary']['total_invoices']);
        $this->assertSame('600.00', $allMonths['summary']['total_invoice_amount']);
        $this->assertSame('120.00', $allMonths['summary']['total_due_amount']);

        $december = $this->report($owner, 'period=monthly&year=2025&month=12');
        $this->assertSame(12, $december['filter']['month']);
        $this->assertCount(2, $december['rows']);
        $this->assertSame(2, $december['summary']['total_invoices']);
        $this->assertSame(5, $december['summary']['total_products']);
        $this->assertSame('500.00', $december['summary']['total_invoice_amount']);
        $this->assertSame('380.00', $december['summary']['total_paid_amount']);
        $this->assertSame('120.00', $december['summary']['total_due_amount']);
    }

    public function test_monthly_defaults_to_current_year(): void
    {
        [$owner] = $this->fixture('sup-monthly-default');
        $today = Carbon::today();
        $this->purchase($owner, 'Alpha Traders', $today->format('Y-m-d'), 1, '100.00', '25.00');
        $this->purchase($owner, 'Alpha Traders', $today->copy()->subYearNoOverflow()->format('Y-m-d'), 9, '999.00', '999.00');

        // No period at all keeps the old default: monthly, current year.
        foreach (['period=monthly', ''] as $query) {
            $data = $this->report($owner, $query);
            $this->assertSame('monthly', $data['period'], $query);
            $this->assertSame($today->year, $data['filter']['year'], $query);
            $this->assertNull($data['filter']['month'], $query);
            $this->assertCount(1, $data['rows'], $query);
            $this->assertSame('100.00', $data['summary']['total_invoice_amount'], $query);
            $this->assertSame('75.00', $data['summary']['total_due_amount'], $query);
        }
    }

    public function test_yearly_all_years_year_and_month_grouping(): void
    {
        [$owner] = $this->fixture('sup-yearly');
        $this->purchase($owner, 'Alpha Traders', '2024-12-10', 1, '100.00', '100.00');
        $this->purchase($owner, 'Alpha Traders', '2025-12-10', 2, '200.00', '50.00');
        $this->purchase($owner, 'Alpha Traders', '2025-06-10', 3, '50.00', '50.00');
        $this->purchase($owner, 'Beta Mobile', '2025-12-20', 4, '400.00', '400.00');

        $allYears = $this->report($owner, 'period=yearly');
        $this->assertNull($allYears['filter']['year']);
        $this->assertNull($allYears['filter']['month']);
        $this->assertSame(
            ['2025|Alpha Traders', '2025|Beta Mobile', '2024|Alpha Traders'],
            collect($allYears['rows'])->map(fn (array $r): string => $r['label'].'|'.$r['supplier_name'])->all(),
        );
        $this->assertSame('250.00', $allYears['rows'][0]['invoice_amount']);
        $this->assertSame(5, $allYears['rows'][0]['total_products']);
        $this->assertSame('750.00', $allYears['summary']['total_invoice_amount']);

        $oneYear = $this->report($owner, 'period=yearly&year=2025');
        $this->assertCount(2, $oneYear['rows']);
        $this->assertSame('650.00', $oneYear['summary']['total_invoice_amount']);
        $this->assertSame('150.00', $oneYear['summary']['total_due_amount']);

        // Month only: December purchases grouped by year, newest first.
        $decembers = $this->report($owner, 'period=yearly&month=12');
        $this->assertNull($decembers['filter']['year']);
        $this->assertSame(12, $decembers['filter']['month']);
        $this->assertSame(
            ['December 2025|Alpha Traders', 'December 2025|Beta Mobile', 'December 2024|Alpha Traders'],
            collect($decembers['rows'])->map(fn (array $r): string => $r['label'].'|'.$r['supplier_name'])->all(),
        );
        $this->assertSame('2025', $decembers['rows'][0]['bucket']);
        $this->assertSame('700.00', $decembers['summary']['total_invoice_amount']);
        $this->assertSame('150.00', $decembers['summary']['total_due_amount']);

        $oneMonth = $this->report($owner, 'period=yearly&year=2025&month=12');
        $this->assertCount(2, $oneMonth['rows']);
        $this->assertSame('December 2025', $oneMonth['rows'][0]['label']);
        $this->assertSame('600.00', $oneMonth['summary']['total_invoice_amount']);
    }

    public function test_supplier_selection_and_totals_follow_filter_and_supplier(): void
    {
        [$owner] = $this->fixture('sup-supplier-filter');
        $this->purchase($owner, 'Alpha Traders', '2025-12-10', 5, '1000.00', '600.00');
        $this->purchase($owner, 'Alpha Traders', '2025-11-10', 7, '700.00', '700.00');
        $this->purchase($owner, 'Beta Mobile', '2025-12-10', 2, '500.00', '500.00');

        // All Suppliers (supplier param omitted) under the calendar filter.
        $all = $this->report($owner, 'period=monthly&year=2025&month=12');
        $this->assertNull($all['supplier']);
        $this->assertCount(2, $all['rows']);
        $this->assertSame('1500.00', $all['summary']['total_invoice_amount']);

        // One supplier: rows and every total narrow to that supplier
        // and that month (November Alpha purchase stays out).
        $alpha = $this->report($owner, 'period=monthly&year=2025&month=12&supplier='.urlencode('Alpha Traders'));
        $this->assertSame('Alpha Traders', $alpha['supplier']);
        $this->assertCount(1, $alpha['rows']);
        $this->assertSame('Alpha Traders', $alpha['rows'][0]['supplier_name']);
        $this->assertSame(1, $alpha['summary']['total_invoices']);
        $this->assertSame(5, $alpha['summary']['total_products']);
        $this->assertSame('1000.00', $alpha['summary']['total_invoice_amount']);
        $this->assertSame('600.00', $alpha['summary']['total_paid_amount']);
        $this->assertSame('400.00', $alpha['summary']['total_due_amount']);
    }

    public function test_invoice_date_wins_and_created_at_is_the_fallback(): void
    {
        [$owner] = $this->fixture('sup-dates');
        // Entered in January, invoiced in December: counts in December.
        $this->purchase($owner, 'Alpha Traders', '2025-12-10', 1, '100.00', '100.00', '2026-01-05 10:00:00');
        // No invoice date: created_at decides the bucket.
        $this->purchase($owner, 'Alpha Traders', null, 2, '200.00', '50.00', '2025-12-20 10:00:00');
        $this->purchase($owner, null, '2025-12-21', 3, '300.00', '300.00');

        $data = $this->report($owner, 'period=monthly&year=2025&month=12');

        $this->assertSame(3, $data['summary']['total_invoices']);
        $this->assertSame('600.00', $data['summary']['total_invoice_amount']);
        $this->assertContains('Unknown Supplier', collect($data['rows'])->pluck('supplier_name')->all());

        $january = $this->report($owner, 'period=monthly&year=2026&month=1');
        $this->assertCount(0, $january['rows']);
        $this->assertSame('0.00', $january['summary']['total_invoice_amount']);
    }

    public function test_available_years_follow_supplier_scope_and_include_current_year(): void
    {
        [$owner] = $this->fixture('sup-years');
        $this->purchase($owner, 'Alpha Traders', '2024-05-10', 1, '100.00', '100.00');
        $this->purchase($owner, 'Beta Mobile', '2023-05-10', 1, '100.00', '100.00');

        $all = $this->report($owner, 'period=yearly');
        $this->assertContains(2024, $all['available_years']);
        $this->assertContains(2023, $all['available_years']);
        $this->assertContains(Carbon::today()->year, $all['available_years']);
        // Newest year first for the year selects.
        $years = $all['available_years'];
        $sorted = $years;
        rsort($sorted);
        $this->assertSame($sorted, $years);

        $alpha = $this->report($owner, 'period=yearly&supplier='.urlencode('Alpha Traders'));
        $this->assertContains(2024, $alpha['available_years']);
        $this->assertNotContains(2023, $alpha['available_years']);
        $this->assertContains(Carbon::today()->year, $alpha['available_years']);
    }

    public function test_manager_is_refused_and_other_owner_purchases_are_excluded(): void
    {
        [$owner, , $manager] = $this->fixture('sup-owner-only');
        $this->purchase($owner, 'Alpha Traders', '2025-12-10', 1, '100.00', '100.00');

        [$otherOwner] = $this->fixture('sup-other-owner');
        $this->purchase($otherOwner, 'Alpha Traders', '2025-12-10', 9, '999.00', '999.00');
        $this->purchase($otherOwner, 'Alpha Traders', '2022-12-10', 9, '999.00', '999.00');

        $data = $this->report($owner, 'period=monthly&year=2025&month=12');
        $this->assertSame(1, $data['summary']['total_invoices']);
        $this->assertSame('100.00', $data['summary']['total_invoice_amount']);
        $this->assertNotContains(2022, $data['available_years']);

        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();
        TenantContext::clear();

        $this->withToken($token)
            ->getJson('/api/v1/supplier-report?period=monthly&year=2025&month=12')
            ->assertStatus(403);
    }

    public function test_invalid_calendar_filter_values_are_rejected(): void
    {
        [$owner] = $this->fixture('sup-invalid');

        foreach ([
            'period=weekly',
            'period=daily&daily_mode=weekly',
            'period=daily&daily_mode=date&date=2025-13-40',
            'period=daily&daily_mode=month&year=2025&month=13',
            'period=monthly&year=1999',
            'period=yearly&month=0',
            'period=yearly&year=abc',
        ] as $query) {
            TenantContext::clear();
            $this->actingAs($owner, 'sanctum')
                ->getJson('/api/v1/supplier-report?'.$query)
                ->assertStatus(422);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function report(Owner $owner, string $query): array
    {
        TenantContext::clear();

        return $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/supplier-report'.($query !== '' ? '?'.$query : ''))
            ->assertOk()
            ->json('data');
    }

    private function purchase(
        Owner $owner,
        ?string $supplier,
        ?string $invoiceDate,
        int $qty,
        string $invoiceAmount,
        string $paidAmount,
        ?string $createdAt = null,
    ): OwnerPurchase {
        $this->purchaseSeq++;
        $purchase = new OwnerPurchase([
            'owner_id' => $owner->id,
            'supplier_name' => $supplier,
            'invoice_no' => 'SUP-TEST-'.$this->purchaseSeq,
            'invoice_date' => $invoiceDate,
            'invoice_amount' => $invoiceAmount,
            'paid_amount' => $paidAmount,
            'due_amount' => number_format((float) $invoiceAmount - (float) $paidAmount, 2, '.', ''),
            'items_json' => [[
                'productName' => 'Phone '.$this->purchaseSeq,
                'qty' => $qty,
                'cost' => '10.00',
                'sale' => '20.00',
            ]],
        ]);
        if ($createdAt !== null) {
            $purchase->created_at = $createdAt;
            $purchase->updated_at = $createdAt;
        }
        $purchase->save();

        return $purchase;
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
