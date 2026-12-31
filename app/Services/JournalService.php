<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Pricing\Money;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\Owner;
use App\Models\OwnerDistribution;
use App\Models\OwnerPurchase;
use App\Models\PaymentAccount;
use App\Models\Purchase;
use App\Models\SaleInvoice;
use App\Models\StockAdjustment;
use App\Models\Store;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Double-entry journal engine (Phase 1).
 *
 * Rules enforced here, for every caller:
 *  - debit total == credit total (bcmath, 2dp), at least 2 lines,
 *    every line one-sided and > 0 after zero lines are dropped;
 *  - accounts / customers / suppliers / stores on a line must belong
 *    to the entry's owner (tenant validation via table queries, so the
 *    store-exact TenantScope never hides company-level rows);
 *  - entry_no is JV-000001... sequential per owner, generated under an
 *    owner-row lock;
 *  - an auto entry is idempotent per (owner, source_type, source_id):
 *    posting the same source twice returns the existing entry. Manual
 *    entries pass source_id = null and may repeat (NULLs never collide
 *    in the unique index);
 *  - posting joins the caller's DB transaction (this class never opens
 *    or commits its own), so a journal failure rolls the source
 *    document back with it - never a half entry;
 *  - a locked accounting period rejects entries dated inside it.
 *
 * Hooks (postSaleInvoice, postExpense, ...) are no-ops returning null
 * until the journal migration has run, so deploying this code before
 * `php artisan migrate` cannot break invoicing.
 */
final class JournalService
{
    /** @var array<string, array{code: string, name: string, type: string}> */
    private const DEFAULT_ACCOUNTS = [
        'cash_company' => ['code' => '1000', 'name' => 'Cash in Hand', 'type' => 'asset'],
        'bank' => ['code' => '1010', 'name' => 'Bank / Mobile Banking', 'type' => 'asset'],
        'ar' => ['code' => '1100', 'name' => 'Accounts Receivable', 'type' => 'asset'],
        'inv_my' => ['code' => '1200', 'name' => 'Inventory — My Inventory', 'type' => 'asset'],
        'vat_receivable' => ['code' => '1300', 'name' => 'VAT Receivable', 'type' => 'asset'],
        'ap' => ['code' => '2000', 'name' => 'Accounts Payable', 'type' => 'liability'],
        'vat_payable' => ['code' => '2100', 'name' => 'VAT Payable', 'type' => 'liability'],
        'customer_advance' => ['code' => '2200', 'name' => 'Customer Advance', 'type' => 'liability'],
        'capital' => ['code' => '3000', 'name' => 'Owner Capital', 'type' => 'equity'],
        'drawing' => ['code' => '3100', 'name' => 'Owner Drawing', 'type' => 'equity'],
        'retained' => ['code' => '3200', 'name' => 'Retained Earnings', 'type' => 'equity'],
        'sales' => ['code' => '4000', 'name' => 'Sales Revenue', 'type' => 'income'],
        'sales_return' => ['code' => '4010', 'name' => 'Sales Return', 'type' => 'income'],
        'discount' => ['code' => '4020', 'name' => 'Discount Allowed', 'type' => 'income'],
        'other_income' => ['code' => '4030', 'name' => 'Other Income', 'type' => 'income'],
        'stock_adjustment_income' => ['code' => '4040', 'name' => 'Stock Adjustment Income', 'type' => 'income'],
        'cogs' => ['code' => '5000', 'name' => 'Cost of Goods Sold', 'type' => 'expense'],
        'stock_loss' => ['code' => '5010', 'name' => 'Stock Damage / Loss', 'type' => 'expense'],
        'purchase_difference' => ['code' => '5020', 'name' => 'Purchase Difference', 'type' => 'expense'],
        'cash_shortage' => ['code' => '6000', 'name' => 'Cash Shortage / Overage', 'type' => 'expense'],
    ];

    /** Known expense causes get stable codes; new causes get 51xx on demand. */
    private const EXPENSE_CODES = [
        'rent' => '5100',
        'salary' => '5110',
        'electricity' => '5120',
        'internet' => '5130',
        'transport' => '5140',
        'marketing' => '5150',
        'repair' => '5160',
        'utility' => '5170',
        'stationery' => '5180',
    ];

    public static function available(): bool
    {
        // Deliberately uncached: a long-running worker that cached
        // "not migrated yet" would keep skipping journals after the
        // migration runs. Three hasTable checks per document is cheap
        // next to the document's own queries.
        return Schema::hasTable('journal_entries')
            && Schema::hasTable('journal_lines')
            && Schema::hasTable('accounts');
    }

    /** Kept for callers/tests; availability is no longer cached. */
    public static function resetAvailability(): void
    {
    }

    // ------------------------------------------------------------------
    // Chart of accounts
    // ------------------------------------------------------------------

    /**
     * Idempotently create the default chart for an owner: company
     * accounts, one Cash + one Inventory account per store, and one
     * account per payment account. Safe to call on every accounting
     * access; existing rows (including owner renames of non-system
     * accounts) are never touched.
     */
    public function ensureChart(Owner|string $owner): void
    {
        if (! self::available()) {
            return;
        }
        $ownerId = $owner instanceof Owner ? (string) $owner->id : $owner;

        foreach (array_keys(self::DEFAULT_ACCOUNTS) as $key) {
            $this->systemAccount($ownerId, $key);
        }
        foreach (Store::query()->where('owner_id', $ownerId)->get() as $store) {
            $this->cashStoreAccount($ownerId, $store);
            $this->inventoryStoreAccount($ownerId, $store);
        }
        foreach (PaymentAccount::query()->where('owner_id', $ownerId)->get() as $paymentAccount) {
            $this->paymentAccountAccount($ownerId, $paymentAccount);
        }
    }

    public function systemAccount(string $ownerId, string $key): Account
    {
        $definition = self::DEFAULT_ACCOUNTS[$key]
            ?? throw new InvalidArgumentException("Unknown system account: {$key}");

        return $this->firstOrCreateAccount($ownerId, $key, $definition['code'], $definition['name'], $definition['type'], null, null);
    }

    public function cashStoreAccount(string $ownerId, Store $store): Account
    {
        return $this->firstOrCreateAccount(
            $ownerId,
            'cash_store:'.$store->id,
            $this->subCode($ownerId, '1000'),
            'Cash — '.$store->name,
            'asset',
            (string) $store->id,
            null,
        );
    }

    public function inventoryStoreAccount(string $ownerId, Store $store): Account
    {
        return $this->firstOrCreateAccount(
            $ownerId,
            'inv_store:'.$store->id,
            $this->subCode($ownerId, '1210'),
            'Inventory — '.$store->name,
            'asset',
            (string) $store->id,
            null,
        );
    }

    public function paymentAccountAccount(string $ownerId, PaymentAccount $paymentAccount): Account
    {
        $account = $this->firstOrCreateAccount(
            $ownerId,
            'payment_account:'.$paymentAccount->id,
            $this->subCode($ownerId, '1010'),
            (string) $paymentAccount->name,
            'asset',
            $paymentAccount->store_id !== null ? (string) $paymentAccount->store_id : null,
            (string) $paymentAccount->id,
        );

        // Keep the chart row in step with the payment option it mirrors.
        $dirty = false;
        if ($account->payment_account_id === null) {
            $account->payment_account_id = $paymentAccount->id;
            $dirty = true;
        }
        if ($account->name !== (string) $paymentAccount->name) {
            $account->name = (string) $paymentAccount->name;
            $dirty = true;
        }
        if ($dirty) {
            $account->save();
        }

        return $account;
    }

    /**
     * Expense cause -> expense account, created on demand. The cause
     * text is the identity (case-insensitive), so "Rent" and "rent"
     * share one account.
     */
    public function expenseAccount(string $ownerId, string $cause): Account
    {
        $cause = trim($cause) !== '' ? trim($cause) : 'General Expense';
        $key = 'expense:'.sha1(mb_strtolower($cause));
        $existing = Account::query()
            ->where('owner_id', $ownerId)
            ->where('system_key', $key)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $code = self::EXPENSE_CODES[mb_strtolower($cause)] ?? null;
        if ($code === null || $this->codeTaken($ownerId, $code)) {
            $code = $this->nextExpenseCode($ownerId);
        }

        return $this->firstOrCreateAccount($ownerId, $key, $code, $cause, 'expense', null, null);
    }

    private function firstOrCreateAccount(
        string $ownerId,
        string $systemKey,
        string $code,
        string $name,
        string $type,
        ?string $storeId,
        ?string $paymentAccountId,
    ): Account {
        // Owner-row lock serializes chart creation, so two first-time
        // documents for one owner cannot race the unique system_key /
        // code indexes. Nested inside a caller's transaction this is a
        // savepoint and the lock is held to the outer commit, which is
        // the same serialization entry_no generation needs anyway.
        return DB::transaction(function () use ($ownerId, $systemKey, $code, $name, $type, $storeId, $paymentAccountId): Account {
            Owner::query()->whereKey($ownerId)->lockForUpdate()->first();

            $existing = Account::query()
                ->where('owner_id', $ownerId)
                ->where('system_key', $systemKey)
                ->first();
            if ($existing !== null) {
                return $existing;
            }

            // The suggested code may already be used by an owner-added
            // account; fall back to a suffixed code instead of failing.
            if ($this->codeTaken($ownerId, $code)) {
                $code = $this->subCode($ownerId, $code);
            }

            return Account::query()->create([
                'owner_id' => $ownerId,
                'store_id' => $storeId,
                'code' => $code,
                'name' => $name,
                'type' => $type,
                'is_system' => true,
                'is_active' => true,
                'payment_account_id' => $paymentAccountId,
                'system_key' => $systemKey,
            ]);
        });
    }

    private function codeTaken(string $ownerId, string $code): bool
    {
        return Account::query()->where('owner_id', $ownerId)->where('code', $code)->exists();
    }

    /** Next free sub-code under a base code: 1000-1, 1000-2, ... */
    private function subCode(string $ownerId, string $base): string
    {
        $taken = Account::query()
            ->where('owner_id', $ownerId)
            ->where('code', 'like', $base.'-%')
            ->pluck('code')
            ->all();
        $n = 1;
        while (in_array($base.'-'.$n, $taken, true)) {
            $n++;
        }

        return $base.'-'.$n;
    }

    private function nextExpenseCode(string $ownerId): string
    {
        for ($code = 5100; $code <= 5990; $code += 10) {
            if (! $this->codeTaken($ownerId, (string) $code)) {
                return (string) $code;
            }
        }

        return $this->subCode($ownerId, '5990');
    }

    // ------------------------------------------------------------------
    // Posting
    // ------------------------------------------------------------------

    /**
     * Post one balanced entry inside the caller's transaction.
     *
     * @param  array{store_id?: ?string, entry_date?: string, source_type: string,
     *               source_id?: ?string, narration?: ?string, reversal_of_id?: ?string,
     *               created_by?: ?string, created_by_type?: string}  $data
     * @param  array<int, array{account_id?: string, account?: Account, debit?: string|int|float,
     *               credit?: string|int|float, customer_id?: ?string, supplier_id?: ?string,
     *               store_id?: ?string, memo?: ?string}>  $lines
     */
    public function post(string $ownerId, array $data, array $lines): JournalEntry
    {
        $sourceType = (string) ($data['source_type'] ?? 'manual');
        $sourceId = $data['source_id'] ?? null;

        if ($sourceId !== null) {
            $existing = JournalEntry::query()
                ->where('owner_id', $ownerId)
                ->where('source_type', $sourceType)
                ->where('source_id', $sourceId)
                ->first();
            if ($existing !== null) {
                return $existing->load('lines');
            }
        }

        $entryDate = (string) ($data['entry_date'] ?? now()->toDateString());
        $this->assertPeriodOpen($ownerId, $entryDate);

        $storeId = $data['store_id'] ?? null;
        if ($storeId !== null) {
            $this->assertStoreBelongsToOwner($ownerId, (string) $storeId);
        }

        $prepared = [];
        $totalDebit = '0.00';
        $totalCredit = '0.00';
        foreach ($lines as $line) {
            $debit = Money::round($this->decimal($line['debit'] ?? '0'), 2);
            $credit = Money::round($this->decimal($line['credit'] ?? '0'), 2);
            if (Money::cmp($debit, '0') < 0 || Money::cmp($credit, '0') < 0) {
                throw new InvalidArgumentException('Journal amounts cannot be negative.');
            }
            if (Money::cmp($debit, '0') > 0 && Money::cmp($credit, '0') > 0) {
                throw new InvalidArgumentException('A journal line cannot have both debit and credit.');
            }
            if (Money::cmp($debit, '0') === 0 && Money::cmp($credit, '0') === 0) {
                continue; // zero lines are dropped, never stored
            }

            $accountId = isset($line['account']) && $line['account'] instanceof Account
                ? (string) $line['account']->id
                : (string) ($line['account_id'] ?? '');
            if ($accountId === '') {
                throw new InvalidArgumentException('Every journal line needs an account.');
            }
            $this->assertAccountBelongsToOwner($ownerId, $accountId);

            $customerId = $line['customer_id'] ?? null;
            if ($customerId !== null) {
                $this->assertCustomerBelongsToOwner($ownerId, (string) $customerId);
            }
            $supplierId = $line['supplier_id'] ?? null;
            if ($supplierId !== null) {
                $this->assertSupplierBelongsToOwner($ownerId, (string) $supplierId);
            }
            $lineStoreId = $line['store_id'] ?? $storeId;
            if ($lineStoreId !== null) {
                $this->assertStoreBelongsToOwner($ownerId, (string) $lineStoreId);
            }

            $totalDebit = Money::add($totalDebit, $debit, 2);
            $totalCredit = Money::add($totalCredit, $credit, 2);
            $prepared[] = [
                'account_id' => $accountId,
                'debit' => $debit,
                'credit' => $credit,
                'customer_id' => $customerId,
                'supplier_id' => $supplierId,
                'store_id' => $lineStoreId,
                'memo' => $line['memo'] ?? null,
            ];
        }

        if (count($prepared) < 2) {
            throw new InvalidArgumentException('A journal entry needs at least two lines.');
        }
        if (Money::cmp($totalDebit, $totalCredit, 2) !== 0) {
            throw new InvalidArgumentException(
                "Journal entry is not balanced: debit {$totalDebit} vs credit {$totalCredit}."
            );
        }
        if (Money::cmp($totalDebit, '0') <= 0) {
            throw new InvalidArgumentException('Journal entry total must be greater than zero.');
        }

        // Serialize entry_no generation per owner. The lock is held
        // until the caller's transaction commits, which is exactly the
        // window where a duplicate number could be produced.
        Owner::query()->whereKey($ownerId)->lockForUpdate()->first();
        $entry = JournalEntry::query()->create([
            'owner_id' => $ownerId,
            'store_id' => $storeId,
            'entry_no' => $this->nextEntryNo($ownerId),
            'entry_date' => $entryDate,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'narration' => $data['narration'] ?? null,
            'status' => 'posted',
            'reversal_of_id' => $data['reversal_of_id'] ?? null,
            'created_by' => $data['created_by'] ?? null,
            'created_by_type' => $data['created_by_type'] ?? 'system',
        ]);

        foreach ($prepared as $line) {
            $entry->lines()->create($line);
        }

        return $entry->load('lines');
    }

    private function nextEntryNo(string $ownerId): string
    {
        $last = JournalEntry::query()
            ->where('owner_id', $ownerId)
            // Length first so JV-1000000 sorts after JV-999999.
            ->orderByRaw('LENGTH(entry_no) DESC')
            ->orderByDesc('entry_no')
            ->value('entry_no');
        $next = 1;
        if (is_string($last) && preg_match('/(\d+)$/', $last, $m) === 1) {
            $next = (int) $m[1] + 1;
        }

        return 'JV-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    public function assertPeriodOpen(string $ownerId, string $entryDate): void
    {
        if (! Schema::hasTable('accounting_periods')) {
            return;
        }
        $date = Carbon::parse($entryDate);
        $locked = AccountingPeriod::query()
            ->where('owner_id', $ownerId)
            ->where('year', $date->year)
            ->where('month', $date->month)
            ->where('status', 'locked')
            ->exists();
        if ($locked) {
            throw new InvalidArgumentException(
                "Accounting period {$date->format('Y-m')} is locked; entries cannot be dated inside it."
            );
        }
    }

    /**
     * Reverse an entry: a new entry with every line swapped, linked to
     * the original, which is marked reversed. The unique
     * (reversal, original id) source makes a second reversal fail.
     *
     * @param  array{entry_date?: string, narration?: ?string, created_by?: ?string, created_by_type?: string}  $options
     */
    public function reverse(JournalEntry $entry, array $options = []): JournalEntry
    {
        if ($entry->source_type === 'reversal') {
            throw new InvalidArgumentException('A reversal entry cannot be reversed; post a new manual entry instead.');
        }
        $locked = JournalEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
        if ($locked->status === 'reversed') {
            throw new InvalidArgumentException('This entry has already been reversed.');
        }

        $lines = $locked->lines()->get()->map(fn ($line): array => [
            'account_id' => $line->account_id,
            'debit' => (string) $line->credit,
            'credit' => (string) $line->debit,
            'customer_id' => $line->customer_id,
            'supplier_id' => $line->supplier_id,
            'store_id' => $line->store_id,
            'memo' => $line->memo,
        ])->all();

        $reversal = $this->post((string) $locked->owner_id, [
            'store_id' => $locked->store_id,
            'entry_date' => $options['entry_date'] ?? now()->toDateString(),
            'source_type' => 'reversal',
            'source_id' => (string) $locked->id,
            'narration' => $options['narration'] ?? "Reversal of {$locked->entry_no}",
            'reversal_of_id' => (string) $locked->id,
            'created_by' => $options['created_by'] ?? null,
            'created_by_type' => $options['created_by_type'] ?? 'owner',
        ], $lines);

        $locked->status = 'reversed';
        $locked->save();

        return $reversal;
    }

    // ------------------------------------------------------------------
    // Tenant validation (table queries: no TenantScope surprises)
    // ------------------------------------------------------------------

    private function assertAccountBelongsToOwner(string $ownerId, string $accountId): void
    {
        $account = DB::table('accounts')->where('id', $accountId)->first(['owner_id', 'is_active']);
        if ($account === null || (string) $account->owner_id !== $ownerId) {
            throw new InvalidArgumentException('Account does not belong to this owner.');
        }
        if (! $account->is_active) {
            throw new InvalidArgumentException('Account is inactive and cannot be posted to.');
        }
    }

    private function assertStoreBelongsToOwner(string $ownerId, string $storeId): void
    {
        $exists = DB::table('stores')->where('id', $storeId)->where('owner_id', $ownerId)->exists();
        if (! $exists) {
            throw new InvalidArgumentException('Store does not belong to this owner.');
        }
    }

    private function assertCustomerBelongsToOwner(string $ownerId, string $customerId): void
    {
        $exists = DB::table('customers')->where('id', $customerId)->where('owner_id', $ownerId)->exists();
        if (! $exists) {
            throw new InvalidArgumentException('Customer does not belong to this owner.');
        }
    }

    private function assertSupplierBelongsToOwner(string $ownerId, string $supplierId): void
    {
        $exists = DB::table('suppliers')->where('id', $supplierId)->where('owner_id', $ownerId)->exists();
        if (! $exists) {
            throw new InvalidArgumentException('Supplier does not belong to this owner.');
        }
    }

    public function decimal(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return number_format((float) $value, 4, '.', '');
        }
        $value = trim((string) ($value ?? '0'));

        return $value === '' || ! is_numeric($value) ? '0' : $value;
    }

    public function money(mixed $value): string
    {
        return Money::round($this->decimal($value), 2);
    }
    // ------------------------------------------------------------------
    // Paid-from / received-in account resolution
    // ------------------------------------------------------------------

    /**
     * Resolve where money moved for a store-scoped document.
     *
     * Order: explicit payment_account_id (must belong to the owner and,
     * when $store is given, to that store) -> method name matching a
     * payment account of the store (name first, then a unique type
     * match) -> store Cash for cash/empty -> generic Bank / Mobile
     * Banking account with the method kept as memo.
     *
     * @return array{account: Account, payment_account: ?PaymentAccount, memo: ?string}
     */
    public function resolveMoneyAccount(
        string $ownerId,
        ?Store $store,
        ?string $paymentAccountId,
        ?string $method,
    ): array {
        $method = trim((string) ($method ?? ''));

        if ($paymentAccountId !== null && $paymentAccountId !== '') {
            $paymentAccount = PaymentAccount::query()
                ->where('owner_id', $ownerId)
                ->find($paymentAccountId);
            if ($paymentAccount === null) {
                throw new InvalidArgumentException('Payment account does not belong to this owner.');
            }
            if ($store !== null && (string) $paymentAccount->store_id !== (string) $store->id) {
                throw new InvalidArgumentException('Payment account does not belong to this store.');
            }

            return [
                'account' => $this->paymentAccountAccount($ownerId, $paymentAccount),
                'payment_account' => $paymentAccount,
                'memo' => $method !== '' ? $method : (string) $paymentAccount->name,
            ];
        }

        if ($method !== '' && mb_strtolower($method) !== 'cash') {
            $query = PaymentAccount::query()
                ->where('owner_id', $ownerId)
                ->where('is_active', true)
                ->when($store !== null, fn ($q) => $q->where('store_id', $store->id));
            $byName = (clone $query)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($method)])
                ->first();
            $match = $byName;
            if ($match === null) {
                $byType = (clone $query)
                    ->whereRaw('LOWER(type) = ?', [mb_strtolower($method)])
                    ->limit(2)
                    ->get();
                $match = $byType->count() === 1 ? $byType->first() : null;
            }
            if ($match !== null) {
                return [
                    'account' => $this->paymentAccountAccount($ownerId, $match),
                    'payment_account' => $match,
                    'memo' => $method,
                ];
            }

            return [
                'account' => $this->systemAccount($ownerId, 'bank'),
                'payment_account' => null,
                'memo' => $method,
            ];
        }

        return [
            'account' => $store !== null
                ? $this->cashStoreAccount($ownerId, $store)
                : $this->systemAccount($ownerId, 'cash_company'),
            'payment_account' => null,
            'memo' => $method !== '' ? $method : 'cash',
        ];
    }

    // ------------------------------------------------------------------
    // Auto-post hooks. Each runs inside the caller's transaction and
    // returns null (no-op) until the journal migration has run.
    // ------------------------------------------------------------------

    /**
     * Sale invoice: split payments + due (AR) + discount against gross
     * sales + VAT, plus COGS against store inventory, in one entry.
     *
     * Sales is credited gross of discount (net + discount, ex-VAT) so
     * the Discount Allowed debit shows separately in P&L and the entry
     * balances in both VAT modes:
     *   exclusive: Dr paid+due (=net+vat) + Dr discount
     *              = Cr sales (net+discount) + Cr vat
     *   inclusive: Dr paid+due (=net) + Dr discount
     *              = Cr sales (net-vat+discount) + Cr vat
     *
     * @param  array<int, array{method?: string, amount?: mixed, payment_account_id?: ?string}>  $payments
     * @param  array{created_by?: ?string, created_by_type?: string}  $actor
     */
    public function postSaleInvoice(
        SaleInvoice $invoice,
        Store $store,
        string $gross,
        string $discount,
        string $cogs,
        bool $vatInclusive,
        array $payments,
        array $actor = [],
    ): ?JournalEntry {
        if (! self::available()) {
            return null;
        }
        $ownerId = (string) $invoice->owner_id;
        $net = $this->money($invoice->net_amount);
        $vat = $this->money($invoice->vat_amount);
        $total = $this->money($invoice->total_amount);
        $discount = $this->money($discount);
        if (Money::cmp($total, '0') <= 0 && Money::cmp($discount, '0') <= 0 && Money::cmp($this->money($cogs), '0') <= 0) {
            return null; // fully free sale: nothing truthful to post
        }

        $lines = [];
        $paid = '0.00';
        foreach ($payments as $payment) {
            $amount = $this->money($payment['amount'] ?? '0');
            if (Money::cmp($amount, '0') <= 0) {
                continue;
            }
            $paid = Money::add($paid, $amount, 2);
            $resolved = $this->resolveMoneyAccount(
                $ownerId,
                $store,
                $payment['payment_account_id'] ?? null,
                $payment['method'] ?? 'cash',
            );
            $lines[] = [
                'account' => $resolved['account'],
                'debit' => $amount,
                'store_id' => (string) $store->id,
                'memo' => $resolved['memo'],
            ];
        }

        $due = Money::round(Money::sub($total, $paid, 2), 2);
        if (Money::cmp($due, '0') > 0) {
            if ($invoice->customer_id === null) {
                throw new InvalidArgumentException('A due sale needs a customer so the receivable can be tracked.');
            }
            $lines[] = [
                'account' => $this->systemAccount($ownerId, 'ar'),
                'debit' => $due,
                'customer_id' => (string) $invoice->customer_id,
                'store_id' => (string) $store->id,
                'memo' => 'Customer due '.$invoice->invoice_number,
            ];
        }
        if (Money::cmp($discount, '0') > 0) {
            $lines[] = [
                'account' => $this->systemAccount($ownerId, 'discount'),
                'debit' => $discount,
                'store_id' => (string) $store->id,
            ];
        }

        $salesCredit = $vatInclusive
            ? Money::round(Money::add(Money::sub($net, $vat, 2), $discount, 2), 2)
            : Money::round(Money::add($net, $discount, 2), 2);
        $lines[] = [
            'account' => $this->systemAccount($ownerId, 'sales'),
            'credit' => $salesCredit,
            'store_id' => (string) $store->id,
            'memo' => 'Sale '.$invoice->invoice_number,
        ];
        if (Money::cmp($vat, '0') > 0) {
            $lines[] = [
                'account' => $this->systemAccount($ownerId, 'vat_payable'),
                'credit' => $vat,
                'store_id' => (string) $store->id,
            ];
        }

        $cogs = $this->money($cogs);
        if (Money::cmp($cogs, '0') > 0) {
            $lines[] = [
                'account' => $this->systemAccount($ownerId, 'cogs'),
                'debit' => $cogs,
                'store_id' => (string) $store->id,
            ];
            $lines[] = [
                'account' => $this->inventoryStoreAccount($ownerId, $store),
                'credit' => $cogs,
                'store_id' => (string) $store->id,
            ];
        }

        return $this->post($ownerId, [
            'store_id' => (string) $store->id,
            'entry_date' => now()->toDateString(),
            'source_type' => 'sale_invoice',
            'source_id' => (string) $invoice->id,
            'narration' => 'Sale invoice '.$invoice->invoice_number,
            'created_by' => $actor['created_by'] ?? null,
            'created_by_type' => $actor['created_by_type'] ?? 'system',
        ], $lines);
    }

    /**
     * Owner purchase into My Inventory. Inventory is debited at item
     * cost; any gap between item cost and the supplier invoice amount
     * goes to Purchase Difference (never silently absorbed). Paid part
     * credits the paid-from account (company Cash by default), due
     * part credits Accounts Payable with the supplier subledger.
     *
     * @param  array{created_by?: ?string, created_by_type?: string}  $actor
     */
    public function postOwnerPurchase(OwnerPurchase $purchase, array $actor = []): ?JournalEntry
    {
        if (! self::available()) {
            return null;
        }
        $ownerId = (string) $purchase->owner_id;
        $invoiceAmount = $this->money($purchase->invoice_amount);
        $paid = $this->money($purchase->paid_amount);
        $due = Money::round(Money::sub($invoiceAmount, $paid, 2), 2);
        $itemsCost = $this->itemsCost(is_array($purchase->items_json) ? $purchase->items_json : []);
        // No item costs recorded: value inventory at the invoice amount
        // rather than inventing a difference.
        $inventory = Money::cmp($itemsCost, '0') > 0 ? $itemsCost : $invoiceAmount;
        if (Money::cmp($invoiceAmount, '0') <= 0 && Money::cmp($inventory, '0') <= 0) {
            return null;
        }
        $difference = Money::round(Money::sub($invoiceAmount, $inventory, 2), 2);

        $lines = [[
            'account' => $this->systemAccount($ownerId, 'inv_my'),
            'debit' => $inventory,
            'memo' => 'Owner purchase '.$purchase->invoice_no,
        ]];
        if (Money::cmp($difference, '0') > 0) {
            $lines[] = [
                'account' => $this->systemAccount($ownerId, 'purchase_difference'),
                'debit' => $difference,
                'memo' => 'Invoice amount exceeds item cost '.$purchase->invoice_no,
            ];
        } elseif (Money::cmp($difference, '0') < 0) {
            $lines[] = [
                'account' => $this->systemAccount($ownerId, 'purchase_difference'),
                'credit' => Money::round(Money::sub('0', $difference, 2), 2),
                'memo' => 'Item cost exceeds invoice amount '.$purchase->invoice_no,
            ];
        }
        if (Money::cmp($paid, '0') > 0) {
            $resolved = $this->resolveMoneyAccount(
                $ownerId,
                null,
                isset($purchase->payment_account_id) ? $purchase->payment_account_id : null,
                'cash',
            );
            $lines[] = [
                'account' => $resolved['account'],
                'credit' => $paid,
                'store_id' => $resolved['account']->store_id,
                'memo' => 'Paid for purchase '.$purchase->invoice_no,
            ];
        }
        if (Money::cmp($due, '0') > 0) {
            $lines[] = [
                'account' => $this->systemAccount($ownerId, 'ap'),
                'credit' => $due,
                'supplier_id' => isset($purchase->supplier_id) ? $purchase->supplier_id : null,
                'memo' => 'Supplier due '.($purchase->supplier_name ?? $purchase->invoice_no),
            ];
        }

        return $this->post($ownerId, [
            'store_id' => null,
            'entry_date' => $purchase->invoice_date?->toDateString() ?? now()->toDateString(),
            'source_type' => 'owner_purchase',
            'source_id' => (string) $purchase->id,
            'narration' => 'Owner purchase '.$purchase->invoice_no
                .($purchase->supplier_name ? ' from '.$purchase->supplier_name : ''),
            'created_by' => $actor['created_by'] ?? null,
            'created_by_type' => $actor['created_by_type'] ?? 'owner',
        ], $lines);
    }

    /**
     * Distribution My Inventory -> store inventory at item cost.
     * Returns null when the items carry no cost (nothing truthful to
     * post); the caller keeps working exactly as before.
     *
     * @param  array{created_by?: ?string, created_by_type?: string}  $actor
     */
    public function postDistribution(OwnerDistribution $distribution, Store $store, array $actor = []): ?JournalEntry
    {
        if (! self::available()) {
            return null;
        }
        $ownerId = (string) $distribution->owner_id;
        $cost = $this->itemsCost(is_array($distribution->items_json) ? $distribution->items_json : []);
        if (Money::cmp($cost, '0') <= 0) {
            return null;
        }

        return $this->post($ownerId, [
            'store_id' => (string) $store->id,
            'entry_date' => now()->toDateString(),
            'source_type' => 'distribution',
            'source_id' => (string) $distribution->id,
            'narration' => 'Distribution '.$distribution->invoice_no.' to '.$store->name,
            'created_by' => $actor['created_by'] ?? null,
            'created_by_type' => $actor['created_by_type'] ?? 'owner',
        ], [
            [
                'account' => $this->inventoryStoreAccount($ownerId, $store),
                'debit' => $cost,
                'store_id' => (string) $store->id,
            ],
            [
                'account' => $this->systemAccount($ownerId, 'inv_my'),
                'credit' => $cost,
                'store_id' => (string) $store->id,
            ],
        ]);
    }

    /**
     * Approved expense: debit the cause account, credit Paid From
     * (store Cash by default; a manager may pick another of their own
     * store's payment accounts, enforced by resolveMoneyAccount).
     *
     * @param  array{created_by?: ?string, created_by_type?: string}  $actor
     */
    public function postExpense(Expense $expense, Store $store, array $actor = []): ?JournalEntry
    {
        if (! self::available() || $expense->status !== 'approved') {
            return null;
        }
        $ownerId = (string) $expense->owner_id;
        $cause = trim((string) ($expense->cause ?? $expense->category ?? 'General Expense'));
        $resolved = $this->resolveMoneyAccount(
            $ownerId,
            $store,
            isset($expense->payment_account_id) ? $expense->payment_account_id : null,
            'cash',
        );

        return $this->post($ownerId, [
            'store_id' => (string) $store->id,
            'entry_date' => $expense->expense_date?->format('Y-m-d') ?? now()->toDateString(),
            'source_type' => 'expense',
            'source_id' => (string) $expense->id,
            'narration' => 'Expense: '.$cause,
            'created_by' => $actor['created_by'] ?? $expense->created_by ?? $expense->submitted_by,
            'created_by_type' => $actor['created_by_type'] ?? $expense->created_by_type ?? 'system',
        ], [
            [
                'account' => $this->expenseAccount($ownerId, $cause),
                'debit' => $this->money($expense->amount),
                'store_id' => (string) $store->id,
                'memo' => $cause,
            ],
            [
                'account' => $resolved['account'],
                'credit' => $this->money($expense->amount),
                'store_id' => (string) $store->id,
                'memo' => 'Paid from '.$resolved['account']->name,
            ],
        ]);
    }

    /**
     * Full-invoice return. Refunds the paid part back through the
     * accounts it was received in (invoice payments + later due
     * payments), cancels the still-due part against AR, reverses VAT,
     * and - only when restocked - reverses COGS into store inventory.
     * Kept/damaged returns get no COGS reversal. The original Discount
     * Allowed debit stays, so net sales return to zero for the invoice.
     *
     * Source is the invoice itself, so the delete-invoice return and
     * the void-approve return can never double-post for one invoice.
     *
     * @param  array{created_by?: ?string, created_by_type?: string}  $actor
     */
    public function postReturn(SaleInvoice $invoice, Store $store, bool $restock, array $actor = []): ?JournalEntry
    {
        if (! self::available()) {
            return null;
        }
        $ownerId = (string) $invoice->owner_id;
        $net = $this->money($invoice->net_amount);
        $vat = $this->money($invoice->vat_amount);
        $total = $this->money($invoice->total_amount);
        // Sales was credited ex-VAT; return debits the same ex-VAT net
        // in both VAT modes (inclusive net already contains the VAT).
        $netExVat = $this->invoiceVatInclusive($invoice)
            ? Money::round(Money::sub($net, $vat, 2), 2)
            : $net;

        $lines = [[
            'account' => $this->systemAccount($ownerId, 'sales_return'),
            'debit' => $netExVat,
            'store_id' => (string) $store->id,
            'memo' => 'Return '.$invoice->invoice_number,
        ]];
        if (Money::cmp($vat, '0') > 0) {
            $lines[] = [
                'account' => $this->systemAccount($ownerId, 'vat_payable'),
                'debit' => $vat,
                'store_id' => (string) $store->id,
            ];
        }

        $refunded = '0.00';
        foreach ($this->invoiceReceipts($invoice, $store) as $receipt) {
            $refunded = Money::add($refunded, $receipt['amount'], 2);
            $lines[] = [
                'account' => $receipt['account'],
                'credit' => $receipt['amount'],
                'store_id' => (string) $store->id,
                'memo' => 'Refund '.$invoice->invoice_number,
            ];
        }
        $dueRemaining = Money::round(Money::sub($total, $refunded, 2), 2);
        if (Money::cmp($dueRemaining, '0') > 0) {
            $lines[] = [
                'account' => $this->systemAccount($ownerId, 'ar'),
                'credit' => $dueRemaining,
                'customer_id' => $invoice->customer_id !== null ? (string) $invoice->customer_id : null,
                'store_id' => (string) $store->id,
                'memo' => 'Due cancelled on return '.$invoice->invoice_number,
            ];
        }

        $restockCogs = $restock ? $this->invoiceCogs($invoice) : '0.00';
        if (Money::cmp($total, '0') <= 0 && Money::cmp($restockCogs, '0') <= 0) {
            return null;
        }

        if ($restock) {
            $cogs = $restockCogs;
            if (Money::cmp($cogs, '0') > 0) {
                $lines[] = [
                    'account' => $this->inventoryStoreAccount($ownerId, $store),
                    'debit' => $cogs,
                    'store_id' => (string) $store->id,
                ];
                $lines[] = [
                    'account' => $this->systemAccount($ownerId, 'cogs'),
                    'credit' => $cogs,
                    'store_id' => (string) $store->id,
                ];
            }
        }

        return $this->post($ownerId, [
            'store_id' => (string) $store->id,
            'entry_date' => now()->toDateString(),
            'source_type' => 'return',
            'source_id' => (string) $invoice->id,
            'narration' => 'Return of invoice '.$invoice->invoice_number
                .($restock ? ' (restocked)' : ' (kept in Return Products)'),
            'created_by' => $actor['created_by'] ?? null,
            'created_by_type' => $actor['created_by_type'] ?? 'system',
        ], $lines);
    }

    /**
     * Whether the invoice was priced VAT-inclusive. There is no stored
     * mode column; it is derivable: exclusive total = net + vat,
     * inclusive total = net (vat already inside).
     */
    private function invoiceVatInclusive(SaleInvoice $invoice): bool
    {
        $net = $this->money($invoice->net_amount);
        $vat = $this->money($invoice->vat_amount);
        $total = $this->money($invoice->total_amount);

        return Money::cmp($vat, '0') > 0 && Money::cmp($total, $net, 2) === 0;
    }

    /**
     * Money actually received for an invoice, grouped by the account it
     * landed in: invoice-time payments plus later due-payment
     * allocations.
     *
     * @return array<int, array{account: Account, amount: string}>
     */
    private function invoiceReceipts(SaleInvoice $invoice, Store $store): array
    {
        $ownerId = (string) $invoice->owner_id;
        $grouped = [];
        $add = function (Account $account, string $amount) use (&$grouped): void {
            if (Money::cmp($amount, '0') <= 0) {
                return;
            }
            $key = (string) $account->id;
            $grouped[$key] ??= ['account' => $account, 'amount' => '0.00'];
            $grouped[$key]['amount'] = Money::add($grouped[$key]['amount'], $amount, 2);
        };

        $payments = DB::table('sales_payments')
            ->where('sale_invoice_id', $invoice->id)
            ->get();
        foreach ($payments as $payment) {
            $resolved = $this->resolveMoneyAccount(
                $ownerId,
                $store,
                isset($payment->payment_account_id) ? $payment->payment_account_id : null,
                (string) $payment->method,
            );
            $add($resolved['account'], $this->money($payment->amount));
        }

        if (Schema::hasTable('customer_payments')) {
            $duePayments = DB::table('customer_payments')
                ->where('owner_id', $ownerId)
                ->when($invoice->customer_id !== null, fn ($q) => $q->where('customer_id', $invoice->customer_id))
                ->get(['amount', 'method', 'payment_account_id', 'allocations_json']);
            foreach ($duePayments as $duePayment) {
                $allocations = json_decode((string) ($duePayment->allocations_json ?? '[]'), true) ?: [];
                foreach ($allocations as $allocation) {
                    if ((string) ($allocation['invoice_id'] ?? '') !== (string) $invoice->id) {
                        continue;
                    }
                    $resolved = $this->resolveMoneyAccount(
                        $ownerId,
                        $store,
                        $duePayment->payment_account_id,
                        (string) $duePayment->method,
                    );
                    $add($resolved['account'], $this->money($allocation['amount'] ?? '0'));
                }
            }
        }

        return array_values($grouped);
    }

    /** Original COGS of an invoice from the stock ledger, with a purchase-price fallback for pre-journal invoices. */
    private function invoiceCogs(SaleInvoice $invoice): string
    {
        $rows = DB::table('stock_ledgers')
            ->where('source_type', 'sale_invoice')
            ->where('source_id', $invoice->id)
            ->where('type', 'sale')
            ->get(['quantity_delta', 'unit_cost']);
        $cogs = '0.00';
        foreach ($rows as $row) {
            $qty = abs((float) $row->quantity_delta);
            $cogs = Money::add($cogs, Money::round(bcmul($this->decimal($qty), $this->decimal($row->unit_cost ?? '0'), 4), 2), 2);
        }
        if (Money::cmp($cogs, '0') > 0) {
            return $cogs;
        }

        $items = DB::table('sale_items')
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->where('sale_items.sale_invoice_id', $invoice->id)
            ->get(['sale_items.quantity', 'products.purchase_price']);
        foreach ($items as $item) {
            $cogs = Money::add(
                $cogs,
                Money::round(bcmul($this->decimal($item->quantity), $this->decimal($item->purchase_price ?? '0'), 4), 2),
                2,
            );
        }

        return $cogs;
    }

    /**
     * Approved stock adjustment / damage / lost.
     * Out: Dr Stock Damage/Loss, Cr Inventory-Store.
     * In:  Dr Inventory-Store, Cr Stock Adjustment Income.
     *
     * @param  array{created_by?: ?string, created_by_type?: string}  $actor
     */
    public function postStockAdjustment(
        StockAdjustment $adjustment,
        Store $store,
        int $delta,
        string $unitCost,
        array $actor = [],
    ): ?JournalEntry {
        if (! self::available() || $delta === 0) {
            return null;
        }
        $ownerId = (string) $adjustment->owner_id;
        $amount = Money::round(bcmul($this->decimal(abs($delta)), $this->decimal($unitCost), 4), 2);
        if (Money::cmp($amount, '0') <= 0) {
            return null;
        }

        $inventory = $this->inventoryStoreAccount($ownerId, $store);
        $lines = $delta < 0
            ? [
                ['account' => $this->systemAccount($ownerId, 'stock_loss'), 'debit' => $amount, 'store_id' => (string) $store->id, 'memo' => (string) $adjustment->reason],
                ['account' => $inventory, 'credit' => $amount, 'store_id' => (string) $store->id],
            ]
            : [
                ['account' => $inventory, 'debit' => $amount, 'store_id' => (string) $store->id],
                ['account' => $this->systemAccount($ownerId, 'stock_adjustment_income'), 'credit' => $amount, 'store_id' => (string) $store->id, 'memo' => (string) $adjustment->reason],
            ];

        return $this->post($ownerId, [
            'store_id' => (string) $store->id,
            'entry_date' => now()->toDateString(),
            'source_type' => 'stock_adjustment',
            'source_id' => (string) $adjustment->id,
            'narration' => 'Stock adjustment: '.(string) $adjustment->reason,
            'created_by' => $actor['created_by'] ?? null,
            'created_by_type' => $actor['created_by_type'] ?? 'owner',
        ], $lines);
    }

    /**
     * Manager store purchase approved by the owner.
     *
     * If the owner already distributed this invoice to the store, the
     * distribution entry moved the inventory value and confirming must
     * NOT post again. A direct purchase with no matching distribution
     * is a real buy: Dr Inventory-Store, Cr Accounts Payable (no
     * payment is recorded in this flow, so the full cost is due).
     *
     * @param  array{created_by?: ?string, created_by_type?: string}  $actor
     */
    public function postStorePurchaseApproved(Purchase $purchase, Store $store, array $actor = []): ?JournalEntry
    {
        if (! self::available()) {
            return null;
        }
        $ownerId = (string) $purchase->owner_id;
        $invoiceNo = trim((string) ($purchase->invoice_no ?? ''));
        if ($invoiceNo !== '') {
            $distributed = DB::table('owner_distributions')
                ->where('owner_id', $ownerId)
                ->where('store_id', $store->id)
                ->whereRaw('LOWER(invoice_no) = ?', [mb_strtolower($invoiceNo)])
                ->exists();
            if ($distributed) {
                return null;
            }
        }

        $cost = $this->itemsCost(is_array($purchase->items_json) ? $purchase->items_json : []);
        if (Money::cmp($cost, '0') <= 0) {
            return null;
        }

        $supplierId = null;
        $supplierName = trim((string) ($purchase->supplier_name ?? ''));
        if ($supplierName !== '') {
            $supplierId = DB::table('suppliers')
                ->where('owner_id', $ownerId)
                ->whereNull('deleted_at')
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($supplierName)])
                ->value('id');
        }

        return $this->post($ownerId, [
            'store_id' => (string) $store->id,
            'entry_date' => now()->toDateString(),
            'source_type' => 'store_purchase',
            'source_id' => (string) $purchase->id,
            'narration' => 'Store purchase approved'.($invoiceNo !== '' ? ' '.$invoiceNo : '')
                .($supplierName !== '' ? ' from '.$supplierName : ''),
            'created_by' => $actor['created_by'] ?? null,
            'created_by_type' => $actor['created_by_type'] ?? 'owner',
        ], [
            [
                'account' => $this->inventoryStoreAccount($ownerId, $store),
                'debit' => $cost,
                'store_id' => (string) $store->id,
            ],
            [
                'account' => $this->systemAccount($ownerId, 'ap'),
                'credit' => $cost,
                'supplier_id' => $supplierId !== null ? (string) $supplierId : null,
                'store_id' => (string) $store->id,
                'memo' => $supplierName !== '' ? 'Supplier due '.$supplierName : 'Store purchase due',
            ],
        ]);
    }

    /**
     * Cash session close difference: shortage Dr Cash Shortage/Cr Cash,
     * overage the reverse. Zero difference posts nothing.
     *
     * @param  array{created_by?: ?string, created_by_type?: string}  $actor
     */
    public function postCashSessionDifference(
        string $ownerId,
        Store $store,
        string $sessionId,
        string $difference,
        array $actor = [],
    ): ?JournalEntry {
        if (! self::available()) {
            return null;
        }
        $difference = $this->money($difference);
        if (Money::cmp($difference, '0', 2) === 0) {
            return null;
        }
        $cash = $this->cashStoreAccount($ownerId, $store);
        $shortage = $this->systemAccount($ownerId, 'cash_shortage');
        $amount = Money::round(Money::sub('0', $difference, 2), 2);
        $lines = Money::cmp($difference, '0') < 0
            ? [
                ['account' => $shortage, 'debit' => $amount, 'store_id' => (string) $store->id, 'memo' => 'Cash shortage on session close'],
                ['account' => $cash, 'credit' => $amount, 'store_id' => (string) $store->id],
            ]
            : [
                ['account' => $cash, 'debit' => $difference, 'store_id' => (string) $store->id],
                ['account' => $shortage, 'credit' => $difference, 'store_id' => (string) $store->id, 'memo' => 'Cash overage on session close'],
            ];

        return $this->post($ownerId, [
            'store_id' => (string) $store->id,
            'entry_date' => now()->toDateString(),
            'source_type' => 'cash_session',
            'source_id' => $sessionId,
            'narration' => 'Cash session close difference',
            'created_by' => $actor['created_by'] ?? null,
            'created_by_type' => $actor['created_by_type'] ?? 'owner',
        ], $lines);
    }

    /** Whether the one-time opening entry has been posted for an owner. */
    public function openingPosted(string $ownerId): bool
    {
        return self::available() && JournalEntry::query()
            ->where('owner_id', $ownerId)
            ->where('source_type', 'opening')
            ->where('source_id', $ownerId)
            ->exists();
    }

    /**
     * Opening balance entered AFTER the opening entry was posted (new
     * customer/supplier due, new payment account balance): book it
     * against Owner Capital so the ledger stays complete. Before the
     * opening entry exists this is a no-op, because the opening
     * suggestion already includes those figures - posting here too
     * would double-count.
     *
     * @param  array{created_by?: ?string, created_by_type?: string}  $actor
     */
    public function postOpeningBalance(
        string $ownerId,
        string $sourceType,
        string $sourceId,
        Account $account,
        string $amount,
        bool $debitAccount,
        ?string $customerId = null,
        ?string $supplierId = null,
        ?string $storeId = null,
        ?string $narration = null,
        array $actor = [],
    ): ?JournalEntry {
        if (! $this->openingPosted($ownerId) || Money::cmp($this->money($amount), '0') <= 0) {
            return null;
        }
        $capital = $this->systemAccount($ownerId, 'capital');
        $amount = $this->money($amount);
        $lines = $debitAccount
            ? [
                ['account' => $account, 'debit' => $amount, 'customer_id' => $customerId, 'supplier_id' => $supplierId, 'store_id' => $storeId],
                ['account' => $capital, 'credit' => $amount, 'store_id' => $storeId],
            ]
            : [
                ['account' => $capital, 'debit' => $amount, 'store_id' => $storeId],
                ['account' => $account, 'credit' => $amount, 'customer_id' => $customerId, 'supplier_id' => $supplierId, 'store_id' => $storeId],
            ];

        return $this->post($ownerId, [
            'store_id' => $storeId,
            'entry_date' => now()->toDateString(),
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'narration' => $narration ?? 'Opening balance',
            'created_by' => $actor['created_by'] ?? null,
            'created_by_type' => $actor['created_by_type'] ?? 'owner',
        ], $lines);
    }

    /** Sum qty * cost over purchase/distribution item arrays. */
    public function itemsCost(array $items): string
    {
        $total = '0.00';
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $qty = $this->decimal($item['qty'] ?? $item['quantity'] ?? '0');
            $cost = $this->decimal($item['cost'] ?? $item['purchase_price'] ?? '0');
            $total = Money::add($total, Money::round(bcmul($qty, $cost, 4), 2), 2);
        }

        return $total;
    }
}
