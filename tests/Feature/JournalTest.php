<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\CashRegisterSession;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\SaleInvoice;
use App\Models\StockBalance;
use App\Models\Store;
use App\Models\Supplier;
use App\Services\JournalService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class JournalTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        JournalService::resetAvailability();
        parent::tearDown();
    }

    public function test_sale_split_payment_due_discount_vat_exclusive_posts_balanced_journal(): void
    {
        $f = $this->fixture('sale-excl', '5.0000');
        $bkash = $this->paymentAccount($f, 'bKash', 'Mobile Bank');

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/invoices', [
                'store_id' => $f['store']->id,
                'customer_id' => $f['customer']->id,
                'lines' => [['product_id' => $f['product']->id, 'quantity' => 1]],
                'payments' => [
                    ['method' => 'cash', 'amount' => 5000],
                    ['method' => 'bKash', 'amount' => 2000, 'payment_account_id' => $bkash->id],
                ],
                'discount' => 500,
                'vat_mode' => 'exclusive',
            ])
            ->assertCreated()
            ->assertJsonPath('data.total_amount', '9975.00')
            ->assertJsonPath('data.due_amount', '2975.00');

        $entry = $this->entry('sale_invoice');
        $this->assertSame('JV-000001', $entry->entry_no);
        $this->assertLine($entry, 'cash_store:'.$f['store']->id, '5000.00', '0.00');
        $this->assertLine($entry, 'payment_account:'.$bkash->id, '2000.00', '0.00');
        $this->assertLine($entry, 'ar', '2975.00', '0.00', $f['customer']->id);
        $this->assertLine($entry, 'discount', '500.00', '0.00');
        // Sales credited gross of discount so Discount shows in P&L.
        $this->assertLine($entry, 'sales', '0.00', '10000.00');
        $this->assertLine($entry, 'vat_payable', '0.00', '475.00');
        $this->assertLine($entry, 'cogs', '7000.00', '0.00');
        $this->assertLine($entry, 'inv_store:'.$f['store']->id, '0.00', '7000.00');
        $this->assertBalanced($entry);

        // Payment row carries the payment account link.
        $this->assertDatabaseHas('sales_payments', [
            'method' => 'bKash',
            'payment_account_id' => $bkash->id,
        ]);
    }

    public function test_sale_vat_inclusive_posts_net_sales_and_vat(): void
    {
        $f = $this->fixture('sale-incl', '5.0000', '10500.0000');

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/invoices', [
                'store_id' => $f['store']->id,
                'customer_id' => $f['customer']->id,
                'lines' => [['product_id' => $f['product']->id, 'quantity' => 1]],
                'payments' => [['method' => 'cash', 'amount' => 10500]],
                'vat_mode' => 'inclusive',
            ])
            ->assertCreated()
            ->assertJsonPath('data.total_amount', '10500.00')
            ->assertJsonPath('data.vat_amount', '500.00');

        $entry = $this->entry('sale_invoice');
        $this->assertLine($entry, 'cash_store:'.$f['store']->id, '10500.00', '0.00');
        $this->assertLine($entry, 'sales', '0.00', '10000.00');
        $this->assertLine($entry, 'vat_payable', '0.00', '500.00');
        $this->assertBalanced($entry);
    }

    public function test_due_sale_without_customer_is_rejected_and_rolls_back(): void
    {
        $f = $this->fixture('sale-walkin');

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/invoices', [
                'store_id' => $f['store']->id,
                'lines' => [['product_id' => $f['product']->id, 'quantity' => 1]],
                'payments' => [['method' => 'cash', 'amount' => 0]],
            ])
            ->assertStatus(422);

        TenantContext::set($f['store']);
        $this->assertSame(0, SaleInvoice::query()->count());
        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_owner_purchase_distribution_and_mismatch_suspense(): void
    {
        $f = $this->fixture('owner-purchase');
        $bank = $this->paymentAccount($f, 'City Bank', 'Bank');

        $purchase = $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/owner-purchases', [
                'supplier_id' => $f['supplier']->id,
                'payment_account_id' => $bank->id,
                'invoice_no' => 'SUP-1',
                'invoice_amount' => 50000,
                'paid_amount' => 30000,
                'items' => [
                    ['productName' => 'Phone A', 'qty' => 2, 'cost' => 25000, 'sale' => 30000],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.supplier_id', $f['supplier']->id)
            ->assertJsonPath('data.due_amount', '20000.00');

        $entry = $this->entry('owner_purchase');
        $this->assertLine($entry, 'inv_my', '50000.00', '0.00');
        $this->assertLine($entry, 'payment_account:'.$bank->id, '0.00', '30000.00');
        $ap = $this->line($entry, 'ap');
        $this->assertSame('20000.00', $ap->credit);
        $this->assertSame($f['supplier']->id, $ap->supplier_id);
        $this->assertBalanced($entry);

        // Distribution moves value My Inventory -> store inventory.
        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/owner-purchases/'.$purchase->json('data.id').'/distribute', [
                'store_id' => $f['store']->id,
                'items' => [
                    ['productName' => 'Phone A', 'qty' => 1, 'cost' => 25000, 'sale' => 30000],
                ],
            ])
            ->assertCreated();

        $distribution = $this->entry('distribution');
        $this->assertLine($distribution, 'inv_store:'.$f['store']->id, '25000.00', '0.00');
        $this->assertLine($distribution, 'inv_my', '0.00', '25000.00');
        $this->assertBalanced($distribution);

        // Invoice amount above item cost: difference is explicit.
        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/owner-purchases', [
                'supplier_name' => $f['supplier']->name,
                'invoice_no' => 'SUP-2',
                'invoice_amount' => 50000,
                'paid_amount' => 50000,
                'items' => [
                    ['productName' => 'Phone B', 'qty' => 1, 'cost' => 48000, 'sale' => 55000],
                ],
            ])
            ->assertCreated();

        $mismatch = JournalEntry::query()
            ->where('source_type', 'owner_purchase')
            ->orderByDesc('entry_no')
            ->firstOrFail();
        $this->assertLine($mismatch, 'inv_my', '48000.00', '0.00');
        $this->assertLine($mismatch, 'purchase_difference', '2000.00', '0.00');
        $this->assertLine($mismatch, 'cash_company', '0.00', '50000.00');
        $this->assertBalanced($mismatch);

        // A purchase with journal history cannot be deleted.
        $this->actingAs($f['owner'], 'sanctum')
            ->deleteJson('/api/v1/owner-purchases/'.$purchase->json('data.id'))
            ->assertStatus(422)
            ->assertJsonPath('code', 'PURCHASE_HAS_JOURNAL');
    }

    public function test_expense_paid_from_default_cash_and_manager_choice(): void
    {
        $f = $this->fixture('expense');
        $bkash = $this->paymentAccount($f, 'bKash', 'Mobile Bank');

        // Manager picks bKash (own store) as Paid From.
        $this->actingAs($f['manager'], 'sanctum')
            ->postJson('/api/v1/expenses', [
                'store_id' => $f['store']->id,
                'cause' => 'Rent',
                'amount' => 5000,
                'payment_account_id' => $bkash->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.payment_account_id', $bkash->id);

        $entry = $this->entry('expense');
        $this->assertLine($entry, 'expense:'.sha1('rent'), '5000.00', '0.00');
        $this->assertLine($entry, 'payment_account:'.$bkash->id, '0.00', '5000.00');
        $this->assertSame('manager', $entry->created_by_type);

        // Owner expense without Paid From defaults to store Cash.
        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/expenses', [
                'store_id' => $f['store']->id,
                'cause' => 'Electricity',
                'amount' => 1200,
            ])
            ->assertCreated();

        $second = JournalEntry::query()->where('source_type', 'expense')->orderByDesc('entry_no')->firstOrFail();
        $this->assertLine($second, 'expense:'.sha1('electricity'), '1200.00', '0.00');
        $this->assertLine($second, 'cash_store:'.$f['store']->id, '0.00', '1200.00');
    }

    public function test_manager_expense_paid_from_other_store_account_is_rejected(): void
    {
        $f = $this->fixture('expense-other-store');
        $otherStore = Store::query()->create([
            'owner_id' => $f['owner']->id,
            'name' => 'Other Store',
            'slug' => 'expense-other',
            'status' => 'active',
        ]);
        $otherAccount = PaymentAccount::query()->create([
            'owner_id' => $f['owner']->id,
            'store_id' => $otherStore->id,
            'name' => 'Other bKash',
            'type' => 'Mobile Bank',
            'opening_balance' => '0.00',
            'currency' => 'BDT',
            'is_active' => true,
        ]);

        $this->actingAs($f['manager'], 'sanctum')
            ->postJson('/api/v1/expenses', [
                'store_id' => $f['store']->id,
                'cause' => 'Rent',
                'amount' => 5000,
                'payment_account_id' => $otherAccount->id,
            ])
            ->assertStatus(422);

        $this->assertSame(0, DB::table('expenses')->count());
        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_return_restock_and_keep_journals(): void
    {
        $f = $this->fixture('return', '0.0000', '2000.0000', '1000.0000');

        $invoiceId = $this->sellPartiallyPaid($f);
        $this->actingAs($f['owner'], 'sanctum')
            ->deleteJson('/api/v1/invoices/'.$invoiceId, [
                'store_id' => $f['store']->id,
                'remarks' => 'Customer return',
                'return_action' => 'add_to_stock',
            ])
            ->assertOk();

        $entry = $this->entry('return');
        $this->assertLine($entry, 'sales_return', '2000.00', '0.00');
        $this->assertLine($entry, 'cash_store:'.$f['store']->id, '0.00', '1200.00');
        $this->assertLine($entry, 'ar', '0.00', '800.00', $f['customer']->id);
        $this->assertLine($entry, 'inv_store:'.$f['store']->id, '1000.00', '0.00');
        $this->assertLine($entry, 'cogs', '0.00', '1000.00');
        $this->assertBalanced($entry);

        // Kept in Return Products: no COGS reversal.
        $secondInvoiceId = $this->sellPartiallyPaid($f);
        $this->actingAs($f['owner'], 'sanctum')
            ->deleteJson('/api/v1/invoices/'.$secondInvoiceId, [
                'store_id' => $f['store']->id,
                'remarks' => 'Damaged return',
                'return_action' => 'return_product',
            ])
            ->assertOk();

        $kept = JournalEntry::query()->where('source_type', 'return')->orderByDesc('entry_no')->firstOrFail();
        $this->assertLine($kept, 'sales_return', '2000.00', '0.00');
        $this->assertNull($this->lineOrNull($kept, 'cogs'));
        $this->assertNull($this->lineOrNull($kept, 'inv_store:'.$f['store']->id));
        $this->assertBalanced($kept);
    }

    public function test_customer_due_payment_manager_own_store_fifo_and_overpay(): void
    {
        $f = $this->fixture('due-payment', '0.0000', '2000.0000', '1000.0000');
        $invoiceId = $this->sellPartiallyPaid($f); // paid 1200, due 800

        $this->actingAs($f['manager'], 'sanctum')
            ->postJson('/api/v1/customers/'.$f['customer']->id.'/due-payment', [
                'amount' => 500,
                'method' => 'cash',
            ])
            ->assertCreated()
            ->assertJsonPath('data.remaining_due', '300.00')
            ->assertJsonPath('data.allocations.0.invoice_id', $invoiceId)
            ->assertJsonPath('data.allocations.0.amount', '500.00');

        $entry = $this->entry('customer_payment');
        $this->assertLine($entry, 'cash_store:'.$f['store']->id, '500.00', '0.00');
        $this->assertLine($entry, 'ar', '0.00', '500.00', $f['customer']->id);
        $this->assertSame('manager', $entry->created_by_type);

        TenantContext::set($f['store']);
        $this->assertSame('partially_paid', SaleInvoice::query()->findOrFail($invoiceId)->status);

        // Overpaying the remaining due is rejected.
        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/customers/'.$f['customer']->id.'/due-payment', ['amount' => 301])
            ->assertStatus(422);

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/customers/'.$f['customer']->id.'/due-payment', ['amount' => 300])
            ->assertCreated()
            ->assertJsonPath('data.remaining_due', '0.00');

        TenantContext::set($f['store']);
        $this->assertSame('completed', SaleInvoice::query()->findOrFail($invoiceId)->status);
    }

    public function test_manager_cannot_collect_other_store_customer_due(): void
    {
        $f = $this->fixture('due-other-store');
        $otherStore = Store::query()->create([
            'owner_id' => $f['owner']->id,
            'name' => 'Branch',
            'slug' => 'due-branch',
            'status' => 'active',
        ]);
        TenantContext::set($otherStore);
        $otherCustomer = Customer::query()->create([
            'owner_id' => $f['owner']->id,
            'store_id' => $otherStore->id,
            'name' => 'Branch Customer',
            'mobile' => '01700000002',
            'opening_due' => '1000.00',
            'status' => 'active',
        ]);

        $this->actingAs($f['manager'], 'sanctum')
            ->postJson('/api/v1/customers/'.$otherCustomer->id.'/due-payment', ['amount' => 100])
            ->assertStatus(403);

        // Owner can collect it (opening due).
        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/customers/'.$otherCustomer->id.'/due-payment', ['amount' => 400])
            ->assertCreated()
            ->assertJsonPath('data.remaining_due', '600.00')
            ->assertJsonPath('data.opening_due_amount', '400.00');
    }

    public function test_supplier_payment_fifo_owner_only_and_overpay(): void
    {
        $f = $this->fixture('supplier-payment');

        $purchase = $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/owner-purchases', [
                'supplier_id' => $f['supplier']->id,
                'invoice_no' => 'SUP-9',
                'invoice_amount' => 20000,
                'paid_amount' => 0,
                'items' => [['productName' => 'Phone', 'qty' => 1, 'cost' => 20000, 'sale' => 24000]],
            ])
            ->assertCreated();

        $this->actingAs($f['manager'], 'sanctum')
            ->postJson('/api/v1/suppliers/'.$f['supplier']->id.'/payment', ['amount' => 100])
            ->assertStatus(403);

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/suppliers/'.$f['supplier']->id.'/payment', ['amount' => 12000, 'method' => 'cash'])
            ->assertCreated()
            ->assertJsonPath('data.remaining_due', '8000.00')
            ->assertJsonPath('data.allocations.0.owner_purchase_id', $purchase->json('data.id'));

        $entry = $this->entry('supplier_payment');
        $ap = $this->line($entry, 'ap');
        $this->assertSame('12000.00', $ap->debit);
        $this->assertSame($f['supplier']->id, $ap->supplier_id);
        $this->assertLine($entry, 'cash_company', '0.00', '12000.00');
        $this->assertBalanced($entry);

        $this->assertDatabaseHas('owner_purchases', [
            'id' => $purchase->json('data.id'),
            'paid_amount' => '12000.00',
            'due_amount' => '8000.00',
        ]);

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/suppliers/'.$f['supplier']->id.'/payment', ['amount' => 8001])
            ->assertStatus(422);
    }

    public function test_manual_entry_unbalanced_rejected_and_reversal_flow(): void
    {
        $f = $this->fixture('manual');
        $this->actingAs($f['owner'], 'sanctum')->getJson('/api/v1/accounting/accounts')->assertOk();
        $cash = Account::query()->where('owner_id', $f['owner']->id)->where('system_key', 'cash_company')->firstOrFail();
        $capital = Account::query()->where('owner_id', $f['owner']->id)->where('system_key', 'capital')->firstOrFail();

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/accounting/journal/manual', [
                'entry_date' => now()->toDateString(),
                'narration' => 'Unbalanced',
                'lines' => [
                    ['account_id' => $cash->id, 'debit' => 1000],
                    ['account_id' => $capital->id, 'credit' => 900],
                ],
            ])
            ->assertStatus(422);

        $manual = $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/accounting/journal/manual', [
                'entry_date' => now()->toDateString(),
                'narration' => 'Owner investment',
                'lines' => [
                    ['account_id' => $cash->id, 'debit' => 10000],
                    ['account_id' => $capital->id, 'credit' => 10000],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.source_type', 'manual')
            ->assertJsonPath('data.total_debit', '10000.00');

        // A second manual entry is allowed (source_id null never collides).
        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/accounting/journal/manual', [
                'entry_date' => now()->toDateString(),
                'narration' => 'Owner investment 2',
                'lines' => [
                    ['account_id' => $cash->id, 'debit' => 500],
                    ['account_id' => $capital->id, 'credit' => 500],
                ],
            ])
            ->assertCreated();

        $reversal = $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/accounting/journal/'.$manual->json('data.id').'/reverse', [])
            ->assertCreated()
            ->assertJsonPath('data.source_type', 'reversal')
            ->assertJsonPath('data.reversal_of_id', $manual->json('data.id'));

        $this->assertSame('reversed', JournalEntry::query()->findOrFail($manual->json('data.id'))->status);
        $reversalEntry = JournalEntry::query()->findOrFail($reversal->json('data.id'));
        $this->assertLine($reversalEntry, 'cash_company', '0.00', '10000.00');
        $this->assertLine($reversalEntry, 'capital', '10000.00', '0.00');

        // Second reversal of the same entry is rejected.
        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/accounting/journal/'.$manual->json('data.id').'/reverse', [])
            ->assertStatus(422);
    }

    public function test_duplicate_source_returns_existing_entry(): void
    {
        $f = $this->fixture('duplicate');
        $journal = app(JournalService::class);
        $journal->ensureChart($f['owner']);
        $cash = $journal->systemAccount((string) $f['owner']->id, 'cash_company');
        $capital = $journal->systemAccount((string) $f['owner']->id, 'capital');
        $lines = [
            ['account' => $cash, 'debit' => '100.00'],
            ['account' => $capital, 'credit' => '100.00'],
        ];
        $data = [
            'entry_date' => now()->toDateString(),
            'source_type' => 'manual',
            'source_id' => $f['store']->id,
            'narration' => 'Idempotency probe',
        ];

        $first = DB::transaction(fn () => $journal->post((string) $f['owner']->id, $data, $lines));
        $second = DB::transaction(fn () => $journal->post((string) $f['owner']->id, $data, $lines));

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, JournalEntry::query()->count());
    }

    public function test_manager_accounting_forbidden_and_tenant_isolation(): void
    {
        $f = $this->fixture('isolation');
        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/expenses', [
                'store_id' => $f['store']->id,
                'cause' => 'Rent',
                'amount' => 1000,
            ])
            ->assertCreated();
        $entry = $this->entry('expense');

        foreach (['accounts', 'journal', 'trial-balance', 'profit-loss', 'cash-book', 'opening/suggest'] as $path) {
            $this->actingAs($f['manager'], 'sanctum')
                ->getJson('/api/v1/accounting/'.$path)
                ->assertStatus(403);
        }

        $other = $this->fixture('isolation-other');
        $journalList = $this->actingAs($other['owner'], 'sanctum')
            ->getJson('/api/v1/accounting/journal')
            ->assertOk();
        $this->assertSame(0, $journalList->json('meta.totals.count'));

        // Other owner cannot reverse or post against this owner's data.
        $this->actingAs($other['owner'], 'sanctum')
            ->postJson('/api/v1/accounting/journal/'.$entry->id.'/reverse', [])
            ->assertStatus(404);

        $foreignAccount = Account::query()->where('owner_id', $f['owner']->id)->firstOrFail();
        $ownAccount = Account::query()->where('owner_id', $other['owner']->id)->where('system_key', 'capital')->firstOrFail();
        $this->actingAs($other['owner'], 'sanctum')
            ->postJson('/api/v1/accounting/journal/manual', [
                'entry_date' => now()->toDateString(),
                'lines' => [
                    ['account_id' => $foreignAccount->id, 'debit' => 100],
                    ['account_id' => $ownAccount->id, 'credit' => 100],
                ],
            ])
            ->assertStatus(422);

        $this->actingAs($other['owner'], 'sanctum')
            ->postJson('/api/v1/customers/'.$f['customer']->id.'/due-payment', ['amount' => 100])
            ->assertStatus(404);
    }

    public function test_trial_balance_balances_and_profit_loss_totals(): void
    {
        $f = $this->fixture('reports', '5.0000');
        $bkash = $this->paymentAccount($f, 'bKash', 'Mobile Bank');

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/invoices', [
                'store_id' => $f['store']->id,
                'customer_id' => $f['customer']->id,
                'lines' => [['product_id' => $f['product']->id, 'quantity' => 1]],
                'payments' => [
                    ['method' => 'cash', 'amount' => 5000],
                    ['method' => 'bKash', 'amount' => 2000, 'payment_account_id' => $bkash->id],
                ],
                'discount' => 500,
                'vat_mode' => 'exclusive',
            ])
            ->assertCreated();
        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/expenses', [
                'store_id' => $f['store']->id,
                'cause' => 'Rent',
                'amount' => 5000,
            ])
            ->assertCreated();

        $trial = $this->actingAs($f['owner'], 'sanctum')
            ->getJson('/api/v1/accounting/trial-balance')
            ->assertOk()
            ->assertJsonPath('data.balanced', true);
        $this->assertSame($trial->json('data.total_debit'), $trial->json('data.total_credit'));

        $pl = $this->actingAs($f['owner'], 'sanctum')
            ->getJson('/api/v1/accounting/profit-loss?date_from='.now()->startOfMonth()->toDateString().'&date_to='.now()->toDateString())
            ->assertOk();
        $this->assertSame('10000.00', $pl->json('data.summary.sales'));
        $this->assertSame('500.00', $pl->json('data.summary.discount'));
        $this->assertSame('9500.00', $pl->json('data.summary.net_sales'));
        $this->assertSame('7000.00', $pl->json('data.summary.cogs'));
        $this->assertSame('2500.00', $pl->json('data.summary.gross_profit'));
        $this->assertSame('12000.00', $pl->json('data.summary.total_expense'));
        $this->assertSame('-2500.00', $pl->json('data.summary.net_profit'));

        // Journal list + ledger + cash book shapes.
        $journal = $this->actingAs($f['owner'], 'sanctum')
            ->getJson('/api/v1/accounting/journal?per_page=25')
            ->assertOk();
        $this->assertSame(2, $journal->json('meta.totals.count'));
        $this->assertSame($journal->json('meta.totals.debit'), $journal->json('meta.totals.credit'));

        $cashAccount = Account::query()
            ->where('owner_id', $f['owner']->id)
            ->where('system_key', 'cash_store:'.$f['store']->id)
            ->firstOrFail();
        $ledger = $this->actingAs($f['owner'], 'sanctum')
            ->getJson('/api/v1/accounting/ledger?account_id='.$cashAccount->id)
            ->assertOk();
        // Cash in 5000 from sale, out 5000 rent.
        $this->assertSame('0.00', $ledger->json('totals.closing_balance'));

        $cashBook = $this->actingAs($f['owner'], 'sanctum')
            ->getJson('/api/v1/accounting/cash-book')
            ->assertOk();
        $this->assertNotEmpty($cashBook->json('data.summary'));
        $this->assertNotEmpty($cashBook->json('data.entries'));
    }

    public function test_opening_suggest_and_post_once(): void
    {
        $f = $this->fixture('opening');
        TenantContext::set($f['store']);
        $f['customer']->update(['opening_due' => '3000.00']);
        Supplier::withoutGlobalScopes()->whereKey($f['supplier']->id)->update(['opening_due' => '2000.00']);
        $this->paymentAccount($f, 'bKash', 'Mobile Bank', '4000.00');

        $suggest = $this->actingAs($f['owner'], 'sanctum')
            ->getJson('/api/v1/accounting/opening/suggest')
            ->assertOk()
            ->assertJsonPath('data.already_posted', false);
        $this->assertSame(
            $suggest->json('data.totals.debit'),
            $suggest->json('data.totals.credit'),
            'Suggested opening lines must balance to Owner Capital.',
        );
        $this->assertNotEmpty($suggest->json('data.lines'));

        // Non month-start is rejected.
        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/accounting/opening', [
                'entry_date' => now()->startOfMonth()->addDays(4)->toDateString(),
            ])
            ->assertStatus(422);

        $posted = $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/accounting/opening', [
                'entry_date' => now()->startOfMonth()->toDateString(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.already_posted', false)
            ->assertJsonPath('data.entry.source_type', 'opening');

        $again = $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/accounting/opening', [
                'entry_date' => now()->startOfMonth()->toDateString(),
            ])
            ->assertOk()
            ->assertJsonPath('data.already_posted', true);
        $this->assertSame($posted->json('data.entry.id'), $again->json('data.entry.id'));
        $this->assertSame(1, JournalEntry::query()->where('source_type', 'opening')->count());
        $this->assertBalanced(JournalEntry::query()->findOrFail($posted->json('data.entry.id')));
    }

    public function test_opening_balances_entered_after_opening_entry_are_booked(): void
    {
        $f = $this->fixture('opening-after');
        // Post a minimal opening entry first (supplied lines).
        $this->actingAs($f['owner'], 'sanctum')->getJson('/api/v1/accounting/accounts')->assertOk();
        $cash = Account::query()->where('owner_id', $f['owner']->id)->where('system_key', 'cash_company')->firstOrFail();
        $capital = Account::query()->where('owner_id', $f['owner']->id)->where('system_key', 'capital')->firstOrFail();
        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/accounting/opening', [
                'entry_date' => now()->startOfMonth()->toDateString(),
                'lines' => [
                    ['account_id' => $cash->id, 'debit' => 1000],
                    ['account_id' => $capital->id, 'credit' => 1000],
                ],
            ])
            ->assertCreated();

        // New customer with opening due after accounting start.
        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/customers', [
                'store_id' => $f['store']->id,
                'name' => 'Late Customer',
                'mobile' => '01799999999',
                'opening_due' => 2500,
            ])
            ->assertCreated();

        $entry = $this->entry('customer_opening');
        $this->assertLine($entry, 'ar', '2500.00', '0.00');
        $this->assertLine($entry, 'capital', '0.00', '2500.00');
        $this->assertBalanced($entry);
    }

    public function test_stock_adjustment_damage_journal(): void
    {
        $f = $this->fixture('adjustment', '0.0000', '2000.0000', '1000.0000');

        $created = $this->actingAs($f['manager'], 'sanctum')
            ->postJson('/api/v1/stock-adjustments', [
                'store_id' => $f['store']->id,
                'product_id' => $f['product']->id,
                'quantity_delta' => -2,
                'reason' => 'Damaged units',
            ])
            ->assertCreated();

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/stock-adjustments/'.$created->json('data.id').'/approve?store_id='.$f['store']->id)
            ->assertOk();

        $entry = $this->entry('stock_adjustment');
        $this->assertLine($entry, 'stock_loss', '2000.00', '0.00');
        $this->assertLine($entry, 'inv_store:'.$f['store']->id, '0.00', '2000.00');
        $this->assertBalanced($entry);
    }

    public function test_store_purchase_direct_posts_but_distribution_match_does_not(): void
    {
        $f = $this->fixture('store-purchase');

        // Owner distributes invoice DIST-1 to the store first.
        $ownerPurchase = $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/owner-purchases', [
                'supplier_id' => $f['supplier']->id,
                'invoice_no' => 'DIST-1',
                'invoice_amount' => 3000,
                'paid_amount' => 3000,
                'items' => [['productName' => 'Cover', 'qty' => 1, 'cost' => 3000, 'sale' => 4000]],
            ])
            ->assertCreated();
        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/owner-purchases/'.$ownerPurchase->json('data.id').'/distribute', [
                'store_id' => $f['store']->id,
                'items' => [['productName' => 'Cover', 'qty' => 1, 'cost' => 3000, 'sale' => 4000]],
            ])
            ->assertCreated();

        // Manager confirms the same invoice; approval must not post a
        // second inventory entry.
        $confirm = $this->actingAs($f['manager'], 'sanctum')
            ->postJson('/api/v1/purchases', [
                'store_id' => $f['store']->id,
                'supplier_name' => $f['supplier']->name,
                'invoice_no' => 'DIST-1',
                'items' => [['productName' => 'Cover', 'qty' => 1, 'cost' => 3000, 'sale' => 4000]],
            ])
            ->assertCreated();
        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/purchases/'.$confirm->json('data.id').'/approve', ['store_id' => $f['store']->id])
            ->assertOk();
        $this->assertSame(0, JournalEntry::query()->where('source_type', 'store_purchase')->count());

        // Direct store purchase (no distribution) posts Dr Inv / Cr AP.
        $direct = $this->actingAs($f['manager'], 'sanctum')
            ->postJson('/api/v1/purchases', [
                'store_id' => $f['store']->id,
                'supplier_name' => $f['supplier']->name,
                'invoice_no' => 'DIRECT-1',
                'items' => [['productName' => 'Charger', 'qty' => 2, 'cost' => 1500, 'sale' => 2200]],
            ])
            ->assertCreated();
        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/purchases/'.$direct->json('data.id').'/approve', ['store_id' => $f['store']->id])
            ->assertOk();

        $entry = $this->entry('store_purchase');
        $this->assertLine($entry, 'inv_store:'.$f['store']->id, '3000.00', '0.00');
        $ap = $this->line($entry, 'ap');
        $this->assertSame('3000.00', $ap->credit);
        $this->assertSame($f['supplier']->id, $ap->supplier_id);
        $this->assertBalanced($entry);
    }

    public function test_cash_session_shortage_journal_and_account_crud_guards(): void
    {
        $f = $this->fixture('cash-session');
        TenantContext::set($f['store']);
        $session = CashRegisterSession::query()->create([
            'owner_id' => $f['owner']->id,
            'store_id' => $f['store']->id,
            'opened_by' => $f['manager']->id,
            'opening_cash' => '5000.00',
            'status' => 'open',
        ]);

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/cash-sessions/'.$session->id.'/close', [
                'store_id' => $f['store']->id,
                'actual_cash' => 4900,
                'explanation' => 'Short',
            ])
            ->assertOk();

        $entry = $this->entry('cash_session');
        $this->assertLine($entry, 'cash_shortage', '100.00', '0.00');
        $this->assertLine($entry, 'cash_store:'.$f['store']->id, '0.00', '100.00');

        // Account CRUD: owner account can be renamed/deactivated,
        // system account cannot.
        $created = $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/accounting/accounts', ['name' => 'Delivery Income', 'type' => 'income'])
            ->assertCreated();
        $this->actingAs($f['owner'], 'sanctum')
            ->patchJson('/api/v1/accounting/accounts/'.$created->json('data.id'), ['name' => 'Courier Income'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Courier Income');

        $system = Account::query()->where('owner_id', $f['owner']->id)->where('system_key', 'sales')->firstOrFail();
        $this->actingAs($f['owner'], 'sanctum')
            ->patchJson('/api/v1/accounting/accounts/'.$system->id, ['name' => 'Renamed Sales'])
            ->assertStatus(422);
        $this->actingAs($f['owner'], 'sanctum')
            ->patchJson('/api/v1/accounting/accounts/'.$system->id, ['is_active' => false])
            ->assertStatus(422);
    }

    public function test_locked_period_blocks_manual_entry(): void
    {
        $f = $this->fixture('locked-period');
        $this->actingAs($f['owner'], 'sanctum')->getJson('/api/v1/accounting/accounts')->assertOk();
        AccountingPeriod::query()->create([
            'owner_id' => $f['owner']->id,
            'year' => (int) now()->format('Y'),
            'month' => (int) now()->format('n'),
            'status' => 'locked',
            'locked_by' => $f['owner']->id,
            'locked_at' => now(),
        ]);
        $cash = Account::query()->where('owner_id', $f['owner']->id)->where('system_key', 'cash_company')->firstOrFail();
        $capital = Account::query()->where('owner_id', $f['owner']->id)->where('system_key', 'capital')->firstOrFail();

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/accounting/journal/manual', [
                'entry_date' => now()->toDateString(),
                'lines' => [
                    ['account_id' => $cash->id, 'debit' => 100],
                    ['account_id' => $capital->id, 'credit' => 100],
                ],
            ])
            ->assertStatus(422);
    }

    public function test_payment_account_with_history_is_deactivated_not_deleted(): void
    {
        $f = $this->fixture('payment-delete', '0.0000', '2000.0000', '1000.0000');
        $bkash = $this->paymentAccount($f, 'bKash', 'Mobile Bank');

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/invoices', [
                'store_id' => $f['store']->id,
                'customer_id' => $f['customer']->id,
                'lines' => [['product_id' => $f['product']->id, 'quantity' => 1]],
                'payments' => [['method' => 'bKash', 'amount' => 2000, 'payment_account_id' => $bkash->id]],
            ])
            ->assertCreated();

        $this->actingAs($f['owner'], 'sanctum')
            ->deleteJson('/api/v1/payment-accounts/'.$bkash->id.'?store_id='.$f['store']->id)
            ->assertOk()
            ->assertJsonPath('status', 'deactivated');

        $this->assertFalse((bool) PaymentAccount::query()->findOrFail($bkash->id)->is_active);
    }

    // ------------------------------------------------------------------
    // Fixtures / assertions
    // ------------------------------------------------------------------

    /**
     * @return array{owner: Owner, store: Store, manager: Manager, product: Product, customer: Customer, supplier: Supplier}
     */
    private function fixture(
        string $slug,
        string $vatRate = '0.0000',
        string $salePrice = '10000.0000',
        string $cost = '7000.0000',
    ): array {
        $owner = Owner::factory()->create(['must_change_password' => false]);
        $store = Store::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Store '.$slug,
            'slug' => $slug,
            'status' => 'active',
            'settings_json' => ['vat_rate' => $vatRate],
        ]);
        TenantContext::set($store);

        $manager = Manager::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Manager '.$slug,
            'email' => $slug.'@example.test',
            'username' => $slug,
            'password_hash' => Hash::make('password'),
            'must_change_password' => false,
            'status' => 'active',
        ]);
        $product = Product::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Phone '.$slug,
            'purchase_price' => $cost,
            'sale_price' => $salePrice,
            'serialization_policy' => 'none',
            'low_stock_threshold' => 0,
        ]);
        StockBalance::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'quantity_on_hand' => '10.0000',
            'weighted_average_cost' => $cost,
        ]);
        $customer = Customer::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Customer '.$slug,
            'mobile' => '017'.str_pad((string) (abs(crc32($slug)) % 100000000), 8, '0', STR_PAD_LEFT),
            'opening_due' => '0.00',
            'status' => 'active',
        ]);
        $supplier = Supplier::withoutGlobalScopes()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'name' => 'Supplier '.$slug,
            'opening_due' => '0.00',
            'status' => 'active',
        ]);

        return compact('owner', 'store', 'manager', 'product', 'customer', 'supplier');
    }

    /** @param array<string, mixed> $f */
    private function paymentAccount(array $f, string $name, string $type, string $opening = '0.00'): PaymentAccount
    {
        return PaymentAccount::query()->create([
            'owner_id' => $f['owner']->id,
            'store_id' => $f['store']->id,
            'name' => $name,
            'type' => $type,
            'opening_balance' => $opening,
            'currency' => 'BDT',
            'is_active' => true,
        ]);
    }

    /** Sell the 2000 fixture product: paid 1200 cash, due 800. */
    private function sellPartiallyPaid(array $f): string
    {
        $response = $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/invoices', [
                'store_id' => $f['store']->id,
                'customer_id' => $f['customer']->id,
                'lines' => [['product_id' => $f['product']->id, 'quantity' => 1]],
                'payments' => [['method' => 'cash', 'amount' => 1200]],
            ])
            ->assertCreated();

        return (string) $response->json('data.id');
    }

    private function entry(string $sourceType): JournalEntry
    {
        return JournalEntry::query()->where('source_type', $sourceType)->firstOrFail();
    }

    private function lineOrNull(JournalEntry $entry, string $systemKey): ?object
    {
        return DB::table('journal_lines')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_lines.journal_entry_id', $entry->id)
            ->where('accounts.system_key', $systemKey)
            ->select('journal_lines.*', 'accounts.code as account_code', 'accounts.name as account_name')
            ->first();
    }

    private function line(JournalEntry $entry, string $systemKey): object
    {
        $line = $this->lineOrNull($entry, $systemKey);
        $this->assertNotNull($line, "Missing journal line for {$systemKey} on {$entry->entry_no}");
        // Normalize decimal strings from MariaDB.
        $line->debit = number_format((float) $line->debit, 2, '.', '');
        $line->credit = number_format((float) $line->credit, 2, '.', '');

        return $line;
    }

    private function assertLine(JournalEntry $entry, string $systemKey, string $debit, string $credit, ?string $customerId = null): void
    {
        $line = $this->line($entry, $systemKey);
        $this->assertSame($debit, $line->debit, "Debit mismatch for {$systemKey}");
        $this->assertSame($credit, $line->credit, "Credit mismatch for {$systemKey}");
        if ($customerId !== null) {
            $this->assertSame($customerId, $line->customer_id);
        }
    }

    private function assertBalanced(JournalEntry $entry): void
    {
        $row = DB::table('journal_lines')
            ->where('journal_entry_id', $entry->id)
            ->selectRaw('coalesce(sum(debit), 0) as d, coalesce(sum(credit), 0) as c, count(*) as n')
            ->first();
        $this->assertGreaterThanOrEqual(2, (int) $row->n);
        $this->assertSame(
            number_format((float) $row->d, 2, '.', ''),
            number_format((float) $row->c, 2, '.', ''),
            "Entry {$entry->entry_no} is not balanced",
        );
    }
}
