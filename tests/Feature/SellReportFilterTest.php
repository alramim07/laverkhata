<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Manager;
use App\Models\Owner;
use App\Models\SaleInvoice;
use App\Models\SalesPayment;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Sell Report calendar filters: Daily date/month/year modes, Monthly
 * year + optional month, Yearly optional year + optional month (that
 * month grouped by year). Summary and payment breakdown must follow
 * the same filter; the frontend Excel/PDF exports are built from the
 * same rows + payment_breakdown payload asserted here.
 */
class SellReportFilterTest extends TestCase
{
    use RefreshDatabase;

    private int $invoiceSeq = 0;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_daily_date_mode_shows_only_that_day(): void
    {
        [$owner, $store] = $this->fixture('sr-daily-date');
        $this->invoice($owner, $store, '2025-12-10 10:00:00', '100.00', 'Cash');
        $this->invoice($owner, $store, '2025-12-11 10:00:00', '200.00', 'Bkash');

        $data = $this->report($owner, 'period=daily&daily_mode=date&date=2025-12-10&store_id='.$store->id);

        $this->assertSame('date', $data['filter']['daily_mode']);
        $this->assertSame('2025-12-10', $data['filter']['date']);
        $this->assertCount(1, $data['rows']);
        $this->assertSame('2025-12-10', $data['rows'][0]['label']);
        $this->assertSame(1, $data['rows'][0]['invoices']);
        $this->assertSame('100.00', $data['rows'][0]['total_sales']);
        $this->assertSame(1, $data['summary']['total_invoices']);
        $this->assertSame('100.00', $data['summary']['total_sales']);
        $this->assertSame('100.00', $data['payment_breakdown_total']);
        $this->assertSame('Cash', $data['payment_breakdown'][0]['method']);
    }

    public function test_daily_month_mode_shows_days_of_that_month_newest_first(): void
    {
        [$owner, $store] = $this->fixture('sr-daily-month');
        $this->invoice($owner, $store, '2025-11-05 10:00:00', '50.00', 'Cash');
        $this->invoice($owner, $store, '2025-12-02 10:00:00', '100.00', 'Cash');
        $this->invoice($owner, $store, '2025-12-20 10:00:00', '300.00', 'Bank');

        $data = $this->report($owner, 'period=daily&daily_mode=month&year=2025&month=12&store_id='.$store->id);

        // Whole past month, newest day first (frontend pages 30 at a time).
        $this->assertCount(31, $data['rows']);
        $this->assertSame('2025-12-31', $data['rows'][0]['label']);
        $this->assertSame('2025-12-01', $data['rows'][30]['label']);
        $byLabel = collect($data['rows'])->keyBy('label');
        $this->assertSame('300.00', $byLabel['2025-12-20']['total_sales']);
        $this->assertSame('100.00', $byLabel['2025-12-02']['total_sales']);
        $this->assertSame(2, $data['summary']['total_invoices']);
        $this->assertSame('400.00', $data['summary']['total_sales']);
        $this->assertSame('400.00', $data['payment_breakdown_total']);
    }

    public function test_daily_year_mode_shows_days_of_that_year(): void
    {
        [$owner, $store] = $this->fixture('sr-daily-year');
        $this->invoice($owner, $store, '2025-01-15 10:00:00', '100.00', 'Cash');
        $this->invoice($owner, $store, '2025-12-15 10:00:00', '200.00', 'Cash');
        $this->invoice($owner, $store, '2024-12-15 10:00:00', '999.00', 'Cash');

        $data = $this->report($owner, 'period=daily&daily_mode=year&year=2025&store_id='.$store->id);

        $this->assertCount(365, $data['rows']);
        $this->assertSame('2025-12-31', $data['rows'][0]['label']);
        $this->assertSame(2, $data['summary']['total_invoices']);
        $this->assertSame('300.00', $data['summary']['total_sales']);
        $this->assertSame('300.00', $data['payment_breakdown_total']);
    }

    public function test_daily_defaults_to_current_month(): void
    {
        [$owner, $store] = $this->fixture('sr-daily-default');
        $today = Carbon::today();
        $this->invoice($owner, $store, $today->copy()->setTime(10, 0)->toDateTimeString(), '100.00', 'Cash');
        $this->invoice($owner, $store, $today->copy()->subMonthNoOverflow()->setTime(10, 0)->toDateTimeString(), '999.00', 'Cash');

        $data = $this->report($owner, 'period=daily&store_id='.$store->id);

        $this->assertSame('month', $data['filter']['daily_mode']);
        $this->assertSame($today->year, $data['filter']['year']);
        $this->assertSame($today->month, $data['filter']['month']);
        // Current month stops at today, newest first.
        $this->assertCount($today->day, $data['rows']);
        $this->assertSame($today->format('Y-m-d'), $data['rows'][0]['label']);
        $this->assertSame('100.00', $data['summary']['total_sales']);
    }

    public function test_monthly_year_and_optional_month(): void
    {
        [$owner, $store] = $this->fixture('sr-monthly');
        $this->invoice($owner, $store, '2025-01-10 10:00:00', '100.00', 'Cash');
        $this->invoice($owner, $store, '2025-12-10 10:00:00', '200.00', 'Bank');
        $this->invoice($owner, $store, '2024-12-10 10:00:00', '999.00', 'Cash');

        $allMonths = $this->report($owner, 'period=monthly&year=2025&store_id='.$store->id);
        $this->assertCount(12, $allMonths['rows']);
        $this->assertSame('December 2025', $allMonths['rows'][0]['label']);
        $this->assertSame('January 2025', $allMonths['rows'][11]['label']);
        $this->assertSame('300.00', $allMonths['summary']['total_sales']);
        $this->assertSame('300.00', $allMonths['payment_breakdown_total']);

        $december = $this->report($owner, 'period=monthly&year=2025&month=12&store_id='.$store->id);
        $this->assertCount(1, $december['rows']);
        $this->assertSame('December 2025', $december['rows'][0]['label']);
        $this->assertSame('200.00', $december['summary']['total_sales']);
        $this->assertSame('200.00', $december['payment_breakdown_total']);
        $this->assertSame('Bank', $december['payment_breakdown'][0]['method']);
    }

    public function test_monthly_defaults_to_current_year(): void
    {
        [$owner, $store] = $this->fixture('sr-monthly-default');
        $this->invoice($owner, $store, Carbon::today()->setTime(10, 0)->toDateTimeString(), '100.00', 'Cash');

        $data = $this->report($owner, 'period=monthly&store_id='.$store->id);

        $this->assertSame(Carbon::today()->year, $data['filter']['year']);
        $this->assertNull($data['filter']['month']);
        $this->assertCount(12, $data['rows']);
        $this->assertSame('100.00', $data['summary']['total_sales']);
    }

    public function test_yearly_all_years_year_and_month_grouping(): void
    {
        [$owner, $store] = $this->fixture('sr-yearly');
        $this->invoice($owner, $store, '2024-12-10 10:00:00', '100.00', 'Cash');
        $this->invoice($owner, $store, '2025-12-10 10:00:00', '200.00', 'Bank');
        $this->invoice($owner, $store, '2025-06-10 10:00:00', '50.00', 'Cash');

        $allYears = $this->report($owner, 'period=yearly&store_id='.$store->id);
        $this->assertNull($allYears['filter']['year']);
        $this->assertSame(['2025', '2024'], collect($allYears['rows'])->pluck('label')->all());
        $this->assertSame('250.00', $allYears['rows'][0]['total_sales']);
        $this->assertSame('350.00', $allYears['summary']['total_sales']);

        $oneYear = $this->report($owner, 'period=yearly&year=2025&store_id='.$store->id);
        $this->assertCount(1, $oneYear['rows']);
        $this->assertSame('2025', $oneYear['rows'][0]['label']);
        $this->assertSame('250.00', $oneYear['summary']['total_sales']);
        $this->assertSame('250.00', $oneYear['payment_breakdown_total']);

        // Month only: December sales grouped by year, newest year first.
        $decembers = $this->report($owner, 'period=yearly&month=12&store_id='.$store->id);
        $this->assertSame(
            ['December 2025', 'December 2024'],
            collect($decembers['rows'])->pluck('label')->all(),
        );
        $this->assertSame('200.00', $decembers['rows'][0]['total_sales']);
        $this->assertSame('100.00', $decembers['rows'][1]['total_sales']);
        $this->assertSame('300.00', $decembers['summary']['total_sales']);
        $this->assertSame('300.00', $decembers['payment_breakdown_total']);

        $oneMonth = $this->report($owner, 'period=yearly&year=2025&month=12&store_id='.$store->id);
        $this->assertCount(1, $oneMonth['rows']);
        $this->assertSame('December 2025', $oneMonth['rows'][0]['label']);
        $this->assertSame('200.00', $oneMonth['summary']['total_sales']);
    }

    public function test_returned_and_void_invoices_stay_excluded_in_every_filter(): void
    {
        [$owner, $store] = $this->fixture('sr-excluded');
        $this->invoice($owner, $store, '2025-12-10 10:00:00', '100.00', 'Cash');
        $this->invoice($owner, $store, '2025-12-10 11:00:00', '500.00', 'Cash', 'returned');
        $this->invoice($owner, $store, '2025-12-10 12:00:00', '700.00', 'Cash', 'void');

        foreach ([
            'period=daily&daily_mode=date&date=2025-12-10',
            'period=daily&daily_mode=month&year=2025&month=12',
            'period=daily&daily_mode=year&year=2025',
            'period=monthly&year=2025&month=12',
            'period=yearly&month=12',
        ] as $query) {
            $data = $this->report($owner, $query.'&store_id='.$store->id);
            $this->assertSame(1, $data['summary']['total_invoices'], $query);
            $this->assertSame('100.00', $data['summary']['total_sales'], $query);
            $this->assertSame('100.00', $data['payment_breakdown_total'], $query);
        }
    }

    public function test_manager_is_isolated_to_own_store_with_filters(): void
    {
        [$owner, $store, $manager] = $this->fixture('sr-manager');
        $otherStore = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Other Store',
            'slug' => 'sr-manager-other',
            'status' => 'active',
        ]);
        $this->invoice($owner, $store, '2025-12-10 10:00:00', '100.00', 'Cash');
        $this->invoice($owner, $otherStore, '2025-12-10 10:00:00', '999.00', 'Cash');

        // Owner All Stores still combines both stores under the filter.
        $all = $this->report($owner, 'period=monthly&year=2025&month=12');
        $this->assertSame('1099.00', $all['summary']['total_sales']);
        $this->assertCount(2, $all['rows']);

        $token = $manager->createToken('staff')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $data = $this->withToken($token)
            ->getJson('/api/v1/sell-report?period=monthly&year=2025&month=12')
            ->assertOk()
            ->json('data');
        $this->assertSame('100.00', $data['summary']['total_sales']);
        $this->assertSame($store->id, $data['store_id']);

        // Asking for another store is refused, filter or not.
        $this->withToken($token)
            ->getJson('/api/v1/sell-report?period=monthly&year=2025&month=12&store_id='.$otherStore->id)
            ->assertStatus(403);

    }

    public function test_invalid_calendar_filter_values_are_rejected(): void
    {
        [$owner, $store] = $this->fixture('sr-invalid');

        foreach ([
            'period=daily&daily_mode=weekly',
            'period=daily&daily_mode=date&date=2025-13-40',
            'period=daily&daily_mode=month&year=2025&month=13',
            'period=monthly&year=1999',
            'period=yearly&month=0',
            'period=yearly&year=abc',
        ] as $query) {
            $this->actingAs($owner, 'sanctum')
                ->getJson('/api/v1/sell-report?'.$query.'&store_id='.$store->id)
                ->assertStatus(422);
        }
    }

    public function test_available_years_cover_invoice_years_and_current_year(): void
    {
        [$owner, $store] = $this->fixture('sr-years');
        $this->invoice($owner, $store, '2024-05-10 10:00:00', '100.00', 'Cash');

        $data = $this->report($owner, 'period=yearly&store_id='.$store->id);

        $this->assertContains(2024, $data['available_years']);
        $this->assertContains(Carbon::today()->year, $data['available_years']);
    }

    /**
     * @return array<string, mixed>
     */
    private function report(Owner $owner, string $query): array
    {
        TenantContext::clear();

        return $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/sell-report?'.$query)
            ->assertOk()
            ->json('data');
    }

    private function invoice(
        Owner $owner,
        Store $store,
        string $createdAt,
        string $amount,
        string $method,
        string $status = 'completed',
    ): SaleInvoice {
        $this->invoiceSeq++;
        $invoice = new SaleInvoice([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'invoice_number' => 'SR-TEST-'.$this->invoiceSeq,
            'net_amount' => $amount,
            'vat_amount' => '0.00',
            'total_amount' => $amount,
            'status' => $status,
        ]);
        $invoice->created_at = $createdAt;
        $invoice->updated_at = $createdAt;
        $invoice->save();

        SalesPayment::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'sale_invoice_id' => $invoice->id,
            'method' => $method,
            'amount' => $amount,
            'created_at' => $createdAt,
        ]);

        return $invoice;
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
