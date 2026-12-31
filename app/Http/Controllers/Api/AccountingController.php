<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Pricing\Money;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Owner;
use App\Models\Store;
use App\Services\JournalService;
use App\Support\ListPagination;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Owner-only accounting API (Phase 1). Every route sits behind
 * owner.only, so a manager gets 403 before reaching here; the owner
 * check is repeated in authorizeOwner() as a second line.
 *
 * All money fields are 2dp strings. List endpoints return
 * {data: [...], meta: {...ListPagination, totals: {...}}} and also a
 * top-level `totals` mirror for convenience.
 */
final class AccountingController extends Controller
{
    public function __construct(private readonly JournalService $journal)
    {
    }

    // ------------------------------------------------------------------
    // Chart of accounts
    // ------------------------------------------------------------------

    /** GET /api/v1/accounting/accounts?type=&store_id=&search=&is_active= */
    public function accounts(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $validated = $request->validate([
            'type' => ['nullable', 'in:asset,liability,equity,income,expense'],
            'store_id' => ['nullable', 'string'],
            'search' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $this->journal->ensureChart($owner);

        $balances = $this->accountBalances((string) $owner->id, null, null, null);

        $accounts = Account::query()
            ->where('owner_id', $owner->id)
            ->when(isset($validated['type']), fn ($q) => $q->where('type', $validated['type']))
            ->when(! empty($validated['store_id']), fn ($q) => $q->where('store_id', $validated['store_id']))
            ->when(isset($validated['is_active']), fn ($q) => $q->where('is_active', $validated['is_active']))
            ->when(! empty($validated['search']), function ($q) use ($validated): void {
                $pattern = ListPagination::likePattern($validated['search']);
                $q->where(fn ($w) => $w->where('name', 'like', $pattern)->orWhere('code', 'like', $pattern));
            })
            ->with('store:id,name')
            ->orderBy('code')
            ->get()
            ->map(fn (Account $account): array => $this->accountPayload($account, $balances[(string) $account->id] ?? null))
            ->values();

        return response()->json(['data' => $accounts]);
    }

    /** POST /api/v1/accounting/accounts {name, type, code?, store_id?, parent_id?} */
    public function storeAccount(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:asset,liability,equity,income,expense'],
            'code' => ['nullable', 'string', 'max:32'],
            'store_id' => ['nullable', 'string'],
            'parent_id' => ['nullable', 'string'],
        ]);
        $this->journal->ensureChart($owner);

        if (! empty($validated['store_id'])) {
            $this->assertOwnedStore($owner, $validated['store_id']);
        }
        if (! empty($validated['parent_id'])) {
            $parent = Account::query()->where('owner_id', $owner->id)->find($validated['parent_id']);
            if ($parent === null) {
                return $this->validationError('parent_id', 'Parent account does not belong to this owner.');
            }
        }

        $code = trim((string) ($validated['code'] ?? ''));
        if ($code !== '' && Account::query()->where('owner_id', $owner->id)->where('code', $code)->exists()) {
            return $this->validationError('code', 'This account code is already used.');
        }
        if ($code === '') {
            $code = $this->nextAccountCode((string) $owner->id, $validated['type']);
        }

        $account = Account::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $validated['store_id'] ?? null,
            'code' => $code,
            'name' => trim($validated['name']),
            'type' => $validated['type'],
            'parent_id' => $validated['parent_id'] ?? null,
            'is_system' => false,
            'is_active' => true,
        ]);

        return response()->json(['data' => $this->accountPayload($account->load('store:id,name'), null)], 201);
    }

    /**
     * PATCH /api/v1/accounting/accounts/{id} {name?, code?, is_active?}
     * System accounts cannot be renamed, recoded or deactivated (the
     * auto-post hooks depend on them); owner accounts can.
     */
    public function updateAccount(Request $request, string $id): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:32'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $account = Account::query()->where('owner_id', $owner->id)->find($id);
        if ($account === null) {
            abort(404);
        }

        if ($account->is_system) {
            $renaming = isset($validated['name']) && trim($validated['name']) !== $account->name;
            $recoding = isset($validated['code']) && trim($validated['code']) !== $account->code;
            $deactivating = isset($validated['is_active']) && $validated['is_active'] === false;
            if ($renaming || $recoding || $deactivating) {
                return response()->json([
                    'message' => 'System accounts cannot be renamed, recoded or deactivated.',
                    'errors' => ['account' => ['System accounts cannot be renamed, recoded or deactivated.']],
                ], 422);
            }
        }

        if (isset($validated['code']) && trim($validated['code']) !== $account->code) {
            $taken = Account::query()
                ->where('owner_id', $owner->id)
                ->where('code', trim($validated['code']))
                ->whereKeyNot($account->id)
                ->exists();
            if ($taken) {
                return $this->validationError('code', 'This account code is already used.');
            }
            $account->code = trim($validated['code']);
        }
        if (isset($validated['name'])) {
            $account->name = trim($validated['name']);
        }
        if (isset($validated['is_active'])) {
            $account->is_active = $validated['is_active'];
        }
        $account->save();

        $balances = $this->accountBalances((string) $owner->id, null, null, null);

        return response()->json(['data' => $this->accountPayload($account->load('store:id,name'), $balances[(string) $account->id] ?? null)]);
    }

    // ------------------------------------------------------------------
    // Journal
    // ------------------------------------------------------------------

    /**
     * GET /api/v1/accounting/journal?date_from=&date_to=&store_id=
     *     &source_type=&search=&page=&per_page=25
     */
    public function journal(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $validated = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'store_id' => ['nullable', 'string'],
            'source_type' => ['nullable', 'string', 'max:32'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);
        $this->journal->ensureChart($owner);
        if (! empty($validated['store_id'])) {
            $this->assertOwnedStore($owner, $validated['store_id']);
        }

        $query = JournalEntry::query()
            ->where('owner_id', $owner->id)
            ->when(! empty($validated['date_from']), fn ($q) => $q->whereDate('entry_date', '>=', $validated['date_from']))
            ->when(! empty($validated['date_to']), fn ($q) => $q->whereDate('entry_date', '<=', $validated['date_to']))
            ->when(! empty($validated['store_id']), fn ($q) => $q->where('store_id', $validated['store_id']))
            ->when(! empty($validated['source_type']), fn ($q) => $q->where('source_type', $validated['source_type']))
            ->when(! empty($validated['search']), function ($q) use ($validated): void {
                $pattern = ListPagination::likePattern($validated['search']);
                $q->where(fn ($w) => $w
                    ->where('narration', 'like', $pattern)
                    ->orWhere('entry_no', 'like', $pattern)
                    ->orWhere('source_id', 'like', $pattern));
            });

        $total = (clone $query)->count();
        $totalsRow = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.owner_id', $owner->id)
            ->when(! empty($validated['date_from']), fn ($q) => $q->whereDate('journal_entries.entry_date', '>=', $validated['date_from']))
            ->when(! empty($validated['date_to']), fn ($q) => $q->whereDate('journal_entries.entry_date', '<=', $validated['date_to']))
            ->when(! empty($validated['store_id']), fn ($q) => $q->where('journal_entries.store_id', $validated['store_id']))
            ->when(! empty($validated['source_type']), fn ($q) => $q->where('journal_entries.source_type', $validated['source_type']))
            ->when(! empty($validated['search']), function ($q) use ($validated): void {
                $pattern = ListPagination::likePattern($validated['search']);
                $q->where(fn ($w) => $w
                    ->where('journal_entries.narration', 'like', $pattern)
                    ->orWhere('journal_entries.entry_no', 'like', $pattern)
                    ->orWhere('journal_entries.source_id', 'like', $pattern));
            })
            ->selectRaw('coalesce(sum(journal_lines.debit), 0) as debit_total, coalesce(sum(journal_lines.credit), 0) as credit_total')
            ->first();

        $page = ListPagination::page($request);
        $perPage = ListPagination::perPage($request);
        $entries = $query
            ->with(['lines.account:id,code,name,type', 'store:id,name'])
            ->orderByDesc('entry_date')
            ->orderByDesc('entry_no')
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (JournalEntry $entry): array => $this->entryPayload($entry))
            ->values();

        $totals = [
            'debit' => $this->journal->money($totalsRow->debit_total ?? '0'),
            'credit' => $this->journal->money($totalsRow->credit_total ?? '0'),
            'count' => $total,
        ];

        return response()->json([
            'data' => $entries,
            'meta' => [...ListPagination::meta($total, $page, $perPage, $entries->count()), 'totals' => $totals],
            'totals' => $totals,
        ]);
    }

    /**
     * POST /api/v1/accounting/journal/manual
     * {entry_date, narration?, store_id?, lines: [{account_id, debit,
     *  credit, customer_id?, supplier_id?, store_id?, memo?}]}
     * Future dates are rejected; backdating into an open period is fine.
     */
    public function manualEntry(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $validated = $request->validate([
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'narration' => ['nullable', 'string', 'max:1000'],
            'store_id' => ['nullable', 'string'],
            'lines' => ['required', 'array', 'min:2', 'max:100'],
            'lines.*.account_id' => ['required', 'string'],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.customer_id' => ['nullable', 'string'],
            'lines.*.supplier_id' => ['nullable', 'string'],
            'lines.*.store_id' => ['nullable', 'string'],
            'lines.*.memo' => ['nullable', 'string', 'max:255'],
        ]);
        $this->journal->ensureChart($owner);

        if (Carbon::parse($validated['entry_date'])->isFuture()) {
            return $this->validationError('entry_date', 'Manual journal entries cannot be future-dated.');
        }
        if (! empty($validated['store_id'])) {
            $this->assertOwnedStore($owner, $validated['store_id']);
        }

        try {
            $entry = DB::transaction(fn (): JournalEntry => $this->journal->post((string) $owner->id, [
                'store_id' => $validated['store_id'] ?? null,
                'entry_date' => $validated['entry_date'],
                'source_type' => 'manual',
                'source_id' => null,
                'narration' => $validated['narration'] ?? 'Manual journal entry',
                'created_by' => (string) $owner->id,
                'created_by_type' => 'owner',
            ], $validated['lines']));
        } catch (InvalidArgumentException $e) {
            return $this->validationError('lines', $e->getMessage());
        }

        return response()->json(['data' => $this->entryPayload($entry->load(['lines.account:id,code,name,type', 'store:id,name']))], 201);
    }

    /** POST /api/v1/accounting/journal/{id}/reverse {entry_date?, narration?} */
    public function reverseEntry(Request $request, string $id): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $validated = $request->validate([
            'entry_date' => ['nullable', 'date_format:Y-m-d'],
            'narration' => ['nullable', 'string', 'max:1000'],
        ]);
        if (isset($validated['entry_date']) && Carbon::parse($validated['entry_date'])->isFuture()) {
            return $this->validationError('entry_date', 'Reversal entries cannot be future-dated.');
        }
        $entry = JournalEntry::query()->where('owner_id', $owner->id)->find($id);
        if ($entry === null) {
            abort(404);
        }

        try {
            $reversal = DB::transaction(fn (): JournalEntry => $this->journal->reverse($entry, [
                'entry_date' => $validated['entry_date'] ?? now()->toDateString(),
                'narration' => $validated['narration'] ?? null,
                'created_by' => (string) $owner->id,
                'created_by_type' => 'owner',
            ]));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['entry' => [$e->getMessage()]]], 422);
        }

        return response()->json(['data' => $this->entryPayload($reversal->load(['lines.account:id,code,name,type', 'store:id,name']))], 201);
    }

    // ------------------------------------------------------------------
    // Ledger / Cash book
    // ------------------------------------------------------------------

    /**
     * GET /api/v1/accounting/ledger?account_id=&date_from=&date_to=
     *     &store_id=&page=&per_page=25
     * Running balance is debit-positive.
     */
    public function ledger(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $validated = $request->validate([
            'account_id' => ['required', 'string'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'store_id' => ['nullable', 'string'],
        ]);
        $this->journal->ensureChart($owner);
        $account = Account::query()->where('owner_id', $owner->id)->find($validated['account_id']);
        if ($account === null) {
            abort(404);
        }
        if (! empty($validated['store_id'])) {
            $this->assertOwnedStore($owner, $validated['store_id']);
        }

        $base = fn () => DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.owner_id', $owner->id)
            ->where('journal_lines.account_id', $account->id)
            ->when(! empty($validated['store_id']), fn ($q) => $q->where('journal_lines.store_id', $validated['store_id']));

        $opening = '0.00';
        if (! empty($validated['date_from'])) {
            $row = $base()
                ->whereDate('journal_entries.entry_date', '<', $validated['date_from'])
                ->selectRaw('coalesce(sum(journal_lines.debit), 0) as d, coalesce(sum(journal_lines.credit), 0) as c')
                ->first();
            $opening = Money::round(Money::sub($this->journal->decimal($row->d), $this->journal->decimal($row->c), 2), 2);
        }

        $period = $base()
            ->when(! empty($validated['date_from']), fn ($q) => $q->whereDate('journal_entries.entry_date', '>=', $validated['date_from']))
            ->when(! empty($validated['date_to']), fn ($q) => $q->whereDate('journal_entries.entry_date', '<=', $validated['date_to']));

        $total = (clone $period)->count();
        $totalsRow = (clone $period)
            ->selectRaw('coalesce(sum(journal_lines.debit), 0) as d, coalesce(sum(journal_lines.credit), 0) as c')
            ->first();
        $periodDebit = $this->journal->money($totalsRow->d ?? '0');
        $periodCredit = $this->journal->money($totalsRow->c ?? '0');

        $page = ListPagination::page($request);
        $perPage = ListPagination::perPage($request);
        $offset = ($page - 1) * $perPage;

        // Balance carried into this page: opening + all period rows
        // before the page, so running balances are right on any page.
        $running = $opening;
        if ($offset > 0) {
            $before = (clone $period)
                ->orderBy('journal_entries.entry_date')
                ->orderBy('journal_entries.entry_no')
                ->orderBy('journal_lines.created_at')
                ->orderBy('journal_lines.id')
                ->limit($offset)
                ->get(['journal_lines.debit', 'journal_lines.credit']);
            foreach ($before as $row) {
                $running = Money::add($running, Money::sub($this->journal->decimal($row->debit), $this->journal->decimal($row->credit), 2), 2);
            }
        }

        $rows = $period
            ->leftJoin('stores', 'stores.id', '=', 'journal_lines.store_id')
            ->orderBy('journal_entries.entry_date')
            ->orderBy('journal_entries.entry_no')
            ->orderBy('journal_lines.created_at')
                ->orderBy('journal_lines.id')
            ->offset($offset)
            ->limit($perPage)
            ->get([
                'journal_lines.id as line_id',
                'journal_lines.debit',
                'journal_lines.credit',
                'journal_lines.memo',
                'journal_lines.customer_id',
                'journal_lines.supplier_id',
                'journal_lines.store_id',
                'stores.name as store_name',
                'journal_entries.id as entry_id',
                'journal_entries.entry_no',
                'journal_entries.entry_date',
                'journal_entries.source_type',
                'journal_entries.source_id',
                'journal_entries.narration',
            ]);

        $data = [];
        foreach ($rows as $row) {
            $running = Money::add($running, Money::sub($this->journal->decimal($row->debit), $this->journal->decimal($row->credit), 2), 2);
            $data[] = [
                'line_id' => $row->line_id,
                'entry_id' => $row->entry_id,
                'entry_no' => $row->entry_no,
                'entry_date' => Carbon::parse($row->entry_date)->toDateString(),
                'source_type' => $row->source_type,
                'source_id' => $row->source_id,
                'narration' => $row->narration,
                'memo' => $row->memo,
                'store_id' => $row->store_id,
                'store_name' => $row->store_name,
                'customer_id' => $row->customer_id,
                'supplier_id' => $row->supplier_id,
                'debit' => $this->journal->money($row->debit),
                'credit' => $this->journal->money($row->credit),
                'running_balance' => Money::round($running, 2),
            ];
        }

        $closing = Money::round(Money::add($opening, Money::sub($periodDebit, $periodCredit, 2), 2), 2);
        $totals = [
            'opening_balance' => $opening,
            'debit' => $periodDebit,
            'credit' => $periodCredit,
            'closing_balance' => $closing,
            'count' => $total,
        ];

        return response()->json([
            'data' => [
                'account' => $this->accountPayload($account, null),
                'entries' => $data,
            ],
            'meta' => [...ListPagination::meta($total, $page, $perPage, count($data)), 'totals' => $totals],
            'totals' => $totals,
        ]);
    }

    /**
     * GET /api/v1/accounting/cash-book?account_id=&date_from=&date_to=
     *     &store_id=&page=&per_page=25
     * Cash/bank accounts only (store cash, company cash, bank/mobile
     * and every payment-account account).
     */
    public function cashBook(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $validated = $request->validate([
            'account_id' => ['nullable', 'string'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'store_id' => ['nullable', 'string'],
        ]);
        $this->journal->ensureChart($owner);
        if (! empty($validated['store_id'])) {
            $this->assertOwnedStore($owner, $validated['store_id']);
        }

        $accounts = Account::query()
            ->where('owner_id', $owner->id)
            ->where(function ($q): void {
                $q->where('system_key', 'like', 'cash_%')
                    ->orWhere('system_key', 'bank')
                    ->orWhere('system_key', 'like', 'payment_account:%');
            })
            ->when(! empty($validated['account_id']), fn ($q) => $q->whereKey($validated['account_id']))
            ->when(! empty($validated['store_id']), fn ($q) => $q->where(fn ($w) => $w
                ->where('store_id', $validated['store_id'])
                ->orWhereNull('store_id')))
            ->with('store:id,name')
            ->orderBy('code')
            ->get();
        if (! empty($validated['account_id']) && $accounts->isEmpty()) {
            abort(404);
        }
        $accountIds = $accounts->pluck('id')->all();

        $lineQuery = fn () => DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.owner_id', $owner->id)
            ->whereIn('journal_lines.account_id', $accountIds)
            ->when(! empty($validated['store_id']), fn ($q) => $q->where('journal_lines.store_id', $validated['store_id']));

        // Opening balance per account (before date_from).
        $openings = [];
        foreach ($accountIds as $accountId) {
            $openings[(string) $accountId] = '0.00';
        }
        if (! empty($validated['date_from']) && $accountIds !== []) {
            $rows = $lineQuery()
                ->whereDate('journal_entries.entry_date', '<', $validated['date_from'])
                ->groupBy('journal_lines.account_id')
                ->selectRaw('journal_lines.account_id, coalesce(sum(journal_lines.debit), 0) as d, coalesce(sum(journal_lines.credit), 0) as c')
                ->get();
            foreach ($rows as $row) {
                $openings[(string) $row->account_id] = Money::round(
                    Money::sub($this->journal->decimal($row->d), $this->journal->decimal($row->c), 2),
                    2,
                );
            }
        }

        $periodRows = $accountIds === [] ? collect() : $lineQuery()
            ->when(! empty($validated['date_from']), fn ($q) => $q->whereDate('journal_entries.entry_date', '>=', $validated['date_from']))
            ->when(! empty($validated['date_to']), fn ($q) => $q->whereDate('journal_entries.entry_date', '<=', $validated['date_to']))
            ->leftJoin('stores', 'stores.id', '=', 'journal_lines.store_id')
            ->orderBy('journal_entries.entry_date')
            ->orderBy('journal_entries.entry_no')
            ->orderBy('journal_lines.created_at')
                ->orderBy('journal_lines.id')
            ->get([
                'journal_lines.id as line_id',
                'journal_lines.account_id',
                'journal_lines.debit',
                'journal_lines.credit',
                'journal_lines.memo',
                'journal_lines.store_id',
                'stores.name as store_name',
                'journal_entries.id as entry_id',
                'journal_entries.entry_no',
                'journal_entries.entry_date',
                'journal_entries.source_type',
                'journal_entries.narration',
            ]);

        $accountNames = $accounts->mapWithKeys(fn (Account $a): array => [(string) $a->id => $a->name])->all();
        $running = $openings;
        $summary = [];
        foreach ($accounts as $account) {
            $summary[(string) $account->id] = [
                'account_id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'store_id' => $account->store_id,
                'store_name' => $account->store?->name,
                'opening_balance' => $openings[(string) $account->id] ?? '0.00',
                'total_in' => '0.00',
                'total_out' => '0.00',
                'closing_balance' => $openings[(string) $account->id] ?? '0.00',
            ];
        }

        $allEntries = [];
        foreach ($periodRows as $row) {
            $accountId = (string) $row->account_id;
            $debit = $this->journal->money($row->debit);
            $credit = $this->journal->money($row->credit);
            $running[$accountId] = Money::add($running[$accountId] ?? '0.00', Money::sub($debit, $credit, 2), 2);
            if (isset($summary[$accountId])) {
                $summary[$accountId]['total_in'] = Money::add($summary[$accountId]['total_in'], $debit, 2);
                $summary[$accountId]['total_out'] = Money::add($summary[$accountId]['total_out'], $credit, 2);
                $summary[$accountId]['closing_balance'] = Money::round($running[$accountId], 2);
            }
            $allEntries[] = [
                'line_id' => $row->line_id,
                'entry_id' => $row->entry_id,
                'entry_no' => $row->entry_no,
                'entry_date' => Carbon::parse($row->entry_date)->toDateString(),
                'source_type' => $row->source_type,
                'narration' => $row->narration,
                'memo' => $row->memo,
                'account_id' => $row->account_id,
                'account_name' => $accountNames[$accountId] ?? null,
                'store_id' => $row->store_id,
                'store_name' => $row->store_name,
                'money_in' => $debit,
                'money_out' => $credit,
                'running_balance' => Money::round($running[$accountId], 2),
            ];
        }

        $total = count($allEntries);
        $page = ListPagination::page($request);
        $perPage = ListPagination::perPage($request);
        $entries = array_slice($allEntries, ($page - 1) * $perPage, $perPage);

        $totals = [
            'total_in' => Money::round(collect($summary)->reduce(
                fn (string $carry, array $row): string => Money::add($carry, $row['total_in'], 2),
                '0.00',
            ), 2),
            'total_out' => Money::round(collect($summary)->reduce(
                fn (string $carry, array $row): string => Money::add($carry, $row['total_out'], 2),
                '0.00',
            ), 2),
            'count' => $total,
        ];

        return response()->json([
            'data' => [
                'summary' => array_values($summary),
                'entries' => array_values($entries),
            ],
            'meta' => [...ListPagination::meta($total, $page, $perPage, count($entries)), 'totals' => $totals],
            'totals' => $totals,
        ]);
    }

    // ------------------------------------------------------------------
    // Trial balance / Profit & loss
    // ------------------------------------------------------------------

    /** GET /api/v1/accounting/trial-balance?date_to=&store_id= */
    public function trialBalance(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $validated = $request->validate([
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'store_id' => ['nullable', 'string'],
        ]);
        $this->journal->ensureChart($owner);
        if (! empty($validated['store_id'])) {
            $this->assertOwnedStore($owner, $validated['store_id']);
        }
        $dateTo = $validated['date_to'] ?? now()->toDateString();
        $balances = $this->accountBalances((string) $owner->id, null, $dateTo, $validated['store_id'] ?? null);

        $rows = [];
        $totalDebit = '0.00';
        $totalCredit = '0.00';
        foreach (Account::query()->where('owner_id', $owner->id)->with('store:id,name')->orderBy('code')->get() as $account) {
            $balance = $balances[(string) $account->id] ?? ['debit' => '0.00', 'credit' => '0.00'];
            $net = Money::round(Money::sub($balance['debit'], $balance['credit'], 2), 2);
            if (Money::cmp($net, '0', 2) === 0) {
                continue;
            }
            $debitBalance = Money::cmp($net, '0') > 0 ? $net : '0.00';
            $creditBalance = Money::cmp($net, '0') < 0 ? Money::round(Money::sub('0', $net, 2), 2) : '0.00';
            $totalDebit = Money::add($totalDebit, $debitBalance, 2);
            $totalCredit = Money::add($totalCredit, $creditBalance, 2);
            $rows[] = [
                'account_id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'store_id' => $account->store_id,
                'store_name' => $account->store?->name,
                'debit' => $debitBalance,
                'credit' => $creditBalance,
            ];
        }

        return response()->json(['data' => [
            'date_to' => $dateTo,
            'store_id' => $validated['store_id'] ?? null,
            'rows' => $rows,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'balanced' => Money::cmp($totalDebit, $totalCredit, 2) === 0,
        ]]);
    }

    /** GET /api/v1/accounting/profit-loss?date_from=&date_to=&store_id= */
    public function profitLoss(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $validated = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'store_id' => ['nullable', 'string'],
        ]);
        $this->journal->ensureChart($owner);
        if (! empty($validated['store_id'])) {
            $this->assertOwnedStore($owner, $validated['store_id']);
        }
        $dateFrom = $validated['date_from'] ?? now()->startOfMonth()->toDateString();
        $dateTo = $validated['date_to'] ?? now()->toDateString();
        $balances = $this->accountBalances((string) $owner->id, $dateFrom, $dateTo, $validated['store_id'] ?? null);

        $income = [];
        $expenses = [];
        $byKey = [];
        foreach (Account::query()->where('owner_id', $owner->id)->whereIn('type', ['income', 'expense'])->orderBy('code')->get() as $account) {
            $balance = $balances[(string) $account->id] ?? ['debit' => '0.00', 'credit' => '0.00'];
            // Income is credit-normal, expense debit-normal. Contra
            // income (return/discount) therefore shows negative.
            $amount = $account->type === 'income'
                ? Money::round(Money::sub($balance['credit'], $balance['debit'], 2), 2)
                : Money::round(Money::sub($balance['debit'], $balance['credit'], 2), 2);
            if ($account->system_key !== null) {
                $byKey[$account->system_key] = Money::add($byKey[$account->system_key] ?? '0.00', $amount, 2);
            }
            if (Money::cmp($amount, '0', 2) === 0) {
                continue;
            }
            $row = [
                'account_id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'amount' => $amount,
            ];
            if ($account->type === 'income') {
                $income[] = $row;
            } else {
                $expenses[] = $row;
            }
        }

        $sum = fn (array $rows): string => Money::round(collect($rows)->reduce(
            fn (string $carry, array $row): string => Money::add($carry, $row['amount'], 2),
            '0.00',
        ), 2);
        $totalIncome = $sum($income);
        $totalExpense = $sum($expenses);
        $sales = $byKey['sales'] ?? '0.00';
        // Return/discount are debit balances on income accounts, so
        // their credit-normal amount above is negative; present them
        // as positive deductions in the summary.
        $salesReturn = Money::round(Money::sub('0', $byKey['sales_return'] ?? '0.00', 2), 2);
        $discount = Money::round(Money::sub('0', $byKey['discount'] ?? '0.00', 2), 2);
        $cogs = $byKey['cogs'] ?? '0.00';
        $netSales = Money::round(Money::sub(Money::sub($sales, $salesReturn, 2), $discount, 2), 2);

        return response()->json(['data' => [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'store_id' => $validated['store_id'] ?? null,
            'income' => $income,
            'expenses' => $expenses,
            'summary' => [
                'sales' => $sales,
                'sales_return' => $salesReturn,
                'discount' => $discount,
                'net_sales' => $netSales,
                'cogs' => $cogs,
                'gross_profit' => Money::round(Money::sub($netSales, $cogs, 2), 2),
                'total_income' => $totalIncome,
                'total_expense' => $totalExpense,
                'operating_expense' => Money::round(Money::sub($totalExpense, $cogs, 2), 2),
                'net_profit' => Money::round(Money::sub($totalIncome, $totalExpense, 2), 2),
            ],
        ]]);
    }

    // ------------------------------------------------------------------
    // Opening balance
    // ------------------------------------------------------------------

    /**
     * GET /api/v1/accounting/opening/suggest
     * Suggested opening lines from live data (payment-account opening
     * balances, customer due, stock value, supplier due), balanced to
     * Owner Capital. Nothing is posted until POST /opening confirms.
     */
    public function openingSuggest(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $this->journal->ensureChart($owner);

        $existing = $this->openingEntry((string) $owner->id);
        $lines = $existing !== null ? [] : $this->suggestedOpeningLines($owner);
        $totals = $this->lineTotals($lines);

        return response()->json(['data' => [
            'already_posted' => $existing !== null,
            'entry' => $existing !== null
                ? $this->entryPayload($existing->load(['lines.account:id,code,name,type', 'store:id,name']))
                : null,
            'suggested_date' => $this->suggestedOpeningDate(),
            'lines' => $lines,
            'totals' => $totals,
            'notes' => [
                'Check every figure before confirming; edit lines in the confirm request if needed.',
                'Customer due = opening due + unpaid active invoices - due payments already received.',
                'Supplier due = opening due + unpaid owner purchases; if opening due already includes those purchases, reduce it before confirming.',
                'VAT payable is not suggested; add a VAT Payable credit line if VAT is owed at the start date.',
                'Store cash in hand is not tracked yet; add a Cash debit line per store if cash is held.',
            ],
        ]]);
    }

    /**
     * POST /api/v1/accounting/opening {entry_date, lines?}
     * entry_date must be the 1st of a month (accounting start).
     * Without lines, the suggested lines are posted. Once only:
     * a second call returns the existing opening entry unchanged.
     */
    public function openingStore(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $validated = $request->validate([
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'lines' => ['nullable', 'array', 'min:2', 'max:500'],
            'lines.*.account_id' => ['required_with:lines', 'string'],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.customer_id' => ['nullable', 'string'],
            'lines.*.supplier_id' => ['nullable', 'string'],
            'lines.*.store_id' => ['nullable', 'string'],
            'lines.*.memo' => ['nullable', 'string', 'max:255'],
        ]);
        $this->journal->ensureChart($owner);

        if ((int) Carbon::parse($validated['entry_date'])->format('j') !== 1) {
            return $this->validationError('entry_date', 'Accounting start date must be the first day of a month.');
        }

        $existing = $this->openingEntry((string) $owner->id);
        if ($existing !== null) {
            return response()->json(['data' => [
                'already_posted' => true,
                'entry' => $this->entryPayload($existing->load(['lines.account:id,code,name,type', 'store:id,name'])),
            ]]);
        }

        $lines = $validated['lines'] ?? $this->suggestedOpeningLines($owner);
        if (count($lines) < 2) {
            return $this->validationError('lines', 'Nothing to post: suggested opening balances are all zero. Supply lines or start trading; the chart is ready.');
        }

        try {
            $entry = DB::transaction(fn (): JournalEntry => $this->journal->post((string) $owner->id, [
                'store_id' => null,
                'entry_date' => $validated['entry_date'],
                'source_type' => 'opening',
                'source_id' => (string) $owner->id,
                'narration' => 'Opening balances at '.$validated['entry_date'],
                'created_by' => (string) $owner->id,
                'created_by_type' => 'owner',
            ], $lines));
        } catch (InvalidArgumentException $e) {
            return $this->validationError('lines', $e->getMessage());
        }

        return response()->json(['data' => [
            'already_posted' => false,
            'entry' => $this->entryPayload($entry->load(['lines.account:id,code,name,type', 'store:id,name'])),
        ]], 201);
    }

    private function openingEntry(string $ownerId): ?JournalEntry
    {
        return JournalEntry::query()
            ->where('owner_id', $ownerId)
            ->where('source_type', 'opening')
            ->where('source_id', $ownerId)
            ->first();
    }

    private function suggestedOpeningDate(): string
    {
        $today = now();

        return ((int) $today->format('j') === 1 ? $today : $today->copy()->addMonthNoOverflow())
            ->startOfMonth()
            ->toDateString();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function suggestedOpeningLines(Owner $owner): array
    {
        $ownerId = (string) $owner->id;
        $lines = [];
        $add = function (Account $account, string $debit, string $credit, ?string $customerId = null, ?string $supplierId = null, ?string $storeId = null, ?string $memo = null) use (&$lines): void {
            $debit = $this->journal->money($debit);
            $credit = $this->journal->money($credit);
            if (Money::cmp($debit, '0') <= 0 && Money::cmp($credit, '0') <= 0) {
                return;
            }
            $lines[] = [
                'account_id' => $account->id,
                'account_code' => $account->code,
                'account_name' => $account->name,
                'debit' => $debit,
                'credit' => $credit,
                'customer_id' => $customerId,
                'supplier_id' => $supplierId,
                'store_id' => $storeId,
                'memo' => $memo,
            ];
        };

        // Bank / mobile opening balances.
        foreach (DB::table('payment_accounts')->where('owner_id', $ownerId)->get() as $paymentAccount) {
            $model = \App\Models\PaymentAccount::query()->find($paymentAccount->id);
            if ($model === null) {
                continue;
            }
            $add(
                $this->journal->paymentAccountAccount($ownerId, $model),
                (string) $paymentAccount->opening_balance,
                '0',
                null,
                null,
                $paymentAccount->store_id,
                'Opening balance '.$paymentAccount->name,
            );
        }

        // Customer due, per customer (AR subledger).
        $ar = $this->journal->systemAccount($ownerId, 'ar');
        foreach ($this->customerDues($ownerId) as $due) {
            $add($ar, $due['due'], '0', $due['customer_id'], null, $due['store_id'], 'Opening due '.$due['name']);
        }

        // Store inventory at weighted-average cost.
        $stores = Store::query()->where('owner_id', $ownerId)->get()->keyBy(fn (Store $s): string => (string) $s->id);
        $stockRows = DB::table('stock_balances')
            ->where('owner_id', $ownerId)
            ->groupBy('store_id')
            ->selectRaw('store_id, coalesce(sum(quantity_on_hand * weighted_average_cost), 0) as value')
            ->get();
        foreach ($stockRows as $row) {
            $store = $stores[(string) $row->store_id] ?? null;
            if ($store === null) {
                continue;
            }
            $add(
                $this->journal->inventoryStoreAccount($ownerId, $store),
                (string) $row->value,
                '0',
                null,
                null,
                (string) $store->id,
                'Opening stock '.$store->name,
            );
        }

        // My Inventory: owner purchases not yet distributed, at cost.
        $myInventory = '0.00';
        foreach (DB::table('owner_purchases')->where('owner_id', $ownerId)->get(['id', 'items_json']) as $purchase) {
            $items = json_decode((string) $purchase->items_json, true) ?: [];
            $myInventory = Money::add($myInventory, $this->journal->itemsCost($items), 2);
        }
        foreach (DB::table('owner_distributions')->where('owner_id', $ownerId)->get(['items_json']) as $distribution) {
            $items = json_decode((string) $distribution->items_json, true) ?: [];
            $myInventory = Money::sub($myInventory, $this->journal->itemsCost($items), 2);
        }
        if (Money::cmp($myInventory, '0') > 0) {
            $add($this->journal->systemAccount($ownerId, 'inv_my'), $myInventory, '0', null, null, null, 'Opening My Inventory');
        }

        // Supplier due, per supplier (AP subledger).
        $ap = $this->journal->systemAccount($ownerId, 'ap');
        foreach ($this->supplierDues($ownerId) as $due) {
            $add($ap, '0', $due['due'], null, $due['supplier_id'], null, 'Opening due '.$due['name']);
        }

        // Balance to Owner Capital.
        $totals = $this->lineTotals($lines);
        $difference = Money::round(Money::sub($totals['debit'], $totals['credit'], 2), 2);
        $capital = $this->journal->systemAccount($ownerId, 'capital');
        if (Money::cmp($difference, '0') > 0) {
            $add($capital, '0', $difference, null, null, null, 'Opening capital (balancing figure)');
        } elseif (Money::cmp($difference, '0') < 0) {
            $add($capital, Money::round(Money::sub('0', $difference, 2), 2), '0', null, null, null, 'Opening capital (balancing figure)');
        }

        return $lines;
    }

    /**
     * Per-customer due: opening_due + active invoice totals
     * - invoice payments - due payments.
     *
     * @return array<int, array{customer_id: string, store_id: ?string, name: string, due: string}>
     */
    private function customerDues(string $ownerId): array
    {
        $excluded = ['returned', 'void', 'voided', 'cancelled'];
        $customers = DB::table('customers')
            ->where('owner_id', $ownerId)
            ->whereNull('deleted_at')
            ->get(['id', 'store_id', 'name', Schema::hasColumn('customers', 'opening_due') ? 'opening_due' : DB::raw('0 as opening_due')]);

        $result = [];
        foreach ($customers as $customer) {
            $invoiceTotal = (string) DB::table('sale_invoices')
                ->where('owner_id', $ownerId)
                ->where('customer_id', $customer->id)
                ->whereNotIn('status', $excluded)
                ->sum('total_amount');
            $invoicePaid = (string) DB::table('sales_payments')
                ->join('sale_invoices', 'sale_invoices.id', '=', 'sales_payments.sale_invoice_id')
                ->where('sale_invoices.owner_id', $ownerId)
                ->where('sale_invoices.customer_id', $customer->id)
                ->whereNotIn('sale_invoices.status', $excluded)
                ->sum('sales_payments.amount');
            $duePaid = Schema::hasTable('customer_payments')
                ? (string) DB::table('customer_payments')
                    ->where('owner_id', $ownerId)
                    ->where('customer_id', $customer->id)
                    ->sum('amount')
                : '0';
            $due = Money::round(Money::sub(
                Money::add($this->journal->decimal($customer->opening_due ?? '0'), $this->journal->decimal($invoiceTotal), 2),
                Money::add($this->journal->decimal($invoicePaid), $this->journal->decimal($duePaid), 2),
                2,
            ), 2);
            if (Money::cmp($due, '0') > 0) {
                $result[] = [
                    'customer_id' => (string) $customer->id,
                    'store_id' => $customer->store_id,
                    'name' => (string) $customer->name,
                    'due' => $due,
                ];
            }
        }

        return $result;
    }

    /**
     * Per-supplier due: opening_due + unpaid owner purchases
     * (linked by supplier_id, or legacy supplier_name match)
     * - supplier payments already made against opening due.
     * Purchase due_amount already reflects supplier payments allocated
     * to purchases, so only the unallocated part is subtracted here.
     *
     * @return array<int, array{supplier_id: string, name: string, due: string}>
     */
    private function supplierDues(string $ownerId): array
    {
        $suppliers = DB::table('suppliers')
            ->where('owner_id', $ownerId)
            ->whereNull('deleted_at')
            ->get(['id', 'name', 'opening_due']);

        $result = [];
        foreach ($suppliers as $supplier) {
            $purchaseDue = (string) DB::table('owner_purchases')
                ->where('owner_id', $ownerId)
                ->where(function ($q) use ($supplier): void {
                    if (Schema::hasColumn('owner_purchases', 'supplier_id')) {
                        $q->where('supplier_id', $supplier->id)
                            ->orWhere(fn ($w) => $w
                                ->whereNull('supplier_id')
                                ->whereRaw('LOWER(supplier_name) = ?', [mb_strtolower((string) $supplier->name)]));
                    } else {
                        $q->whereRaw('LOWER(supplier_name) = ?', [mb_strtolower((string) $supplier->name)]);
                    }
                })
                ->sum('due_amount');
            $unallocatedPaid = '0.00';
            if (Schema::hasTable('supplier_payments')) {
                foreach (DB::table('supplier_payments')->where('owner_id', $ownerId)->where('supplier_id', $supplier->id)->get(['amount', 'allocations_json']) as $payment) {
                    $allocated = '0.00';
                    foreach (json_decode((string) ($payment->allocations_json ?? '[]'), true) ?: [] as $allocation) {
                        $allocated = Money::add($allocated, $this->journal->decimal($allocation['amount'] ?? '0'), 2);
                    }
                    $unallocatedPaid = Money::add(
                        $unallocatedPaid,
                        Money::sub($this->journal->decimal($payment->amount), $allocated, 2),
                        2,
                    );
                }
            }
            $due = Money::round(Money::sub(
                Money::add($this->journal->decimal($supplier->opening_due ?? '0'), $this->journal->decimal($purchaseDue), 2),
                $unallocatedPaid,
                2,
            ), 2);
            if (Money::cmp($due, '0') > 0) {
                $result[] = [
                    'supplier_id' => (string) $supplier->id,
                    'name' => (string) $supplier->name,
                    'due' => $due,
                ];
            }
        }

        return $result;
    }

    // ------------------------------------------------------------------
    // Shared helpers
    // ------------------------------------------------------------------

    /**
     * Debit/credit sums per account id.
     *
     * @return array<string, array{debit: string, credit: string}>
     */
    private function accountBalances(string $ownerId, ?string $dateFrom, ?string $dateTo, ?string $storeId): array
    {
        $rows = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.owner_id', $ownerId)
            ->when($dateFrom !== null, fn ($q) => $q->whereDate('journal_entries.entry_date', '>=', $dateFrom))
            ->when($dateTo !== null, fn ($q) => $q->whereDate('journal_entries.entry_date', '<=', $dateTo))
            ->when($storeId !== null, fn ($q) => $q->where('journal_lines.store_id', $storeId))
            ->groupBy('journal_lines.account_id')
            ->selectRaw('journal_lines.account_id, coalesce(sum(journal_lines.debit), 0) as d, coalesce(sum(journal_lines.credit), 0) as c')
            ->get();

        $balances = [];
        foreach ($rows as $row) {
            $balances[(string) $row->account_id] = [
                'debit' => $this->journal->money($row->d),
                'credit' => $this->journal->money($row->c),
            ];
        }

        return $balances;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array{debit: string, credit: string}
     */
    private function lineTotals(array $lines): array
    {
        $debit = '0.00';
        $credit = '0.00';
        foreach ($lines as $line) {
            $debit = Money::add($debit, $this->journal->decimal($line['debit'] ?? '0'), 2);
            $credit = Money::add($credit, $this->journal->decimal($line['credit'] ?? '0'), 2);
        }

        return ['debit' => Money::round($debit, 2), 'credit' => Money::round($credit, 2)];
    }

    private function nextAccountCode(string $ownerId, string $type): string
    {
        $base = match ($type) {
            'asset' => 1000,
            'liability' => 2000,
            'equity' => 3000,
            'income' => 4000,
            default => 5000,
        };
        for ($code = $base; $code < $base + 1000; $code += 10) {
            if (! Account::query()->where('owner_id', $ownerId)->where('code', (string) $code)->exists()) {
                return (string) $code;
            }
        }

        return (string) $base.'-'.now()->timestamp;
    }

    private function authorizeOwner(Request $request): Owner
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            abort(403, 'Only the Super Admin can access accounting.');
        }

        return $user;
    }

    private function assertOwnedStore(Owner $owner, string $storeId): Store
    {
        $store = Store::query()->find($storeId);
        if ($store === null || (string) $store->owner_id !== (string) $owner->id) {
            abort(403, 'Store does not belong to this owner.');
        }

        return $store;
    }

    private function validationError(string $field, string $message): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'errors' => [$field => [$message]],
        ], 422);
    }

    /**
     * @param  array{debit: string, credit: string}|null  $balance
     * @return array<string, mixed>
     */
    private function accountPayload(Account $account, ?array $balance): array
    {
        $debit = $balance['debit'] ?? '0.00';
        $credit = $balance['credit'] ?? '0.00';

        return [
            'id' => $account->id,
            'code' => $account->code,
            'name' => $account->name,
            'type' => $account->type,
            'store_id' => $account->store_id,
            'store_name' => $account->store?->name,
            'parent_id' => $account->parent_id,
            'is_system' => (bool) $account->is_system,
            'is_active' => (bool) $account->is_active,
            'payment_account_id' => $account->payment_account_id,
            'system_key' => $account->system_key,
            'debit_total' => $debit,
            'credit_total' => $credit,
            // Debit-positive signed balance.
            'balance' => Money::round(Money::sub($debit, $credit, 2), 2),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function entryPayload(JournalEntry $entry): array
    {
        $lines = $entry->lines->map(fn ($line): array => [
            'id' => $line->id,
            'account_id' => $line->account_id,
            'account_code' => $line->account?->code,
            'account_name' => $line->account?->name,
            'account_type' => $line->account?->type,
            'debit' => $this->journal->money($line->debit),
            'credit' => $this->journal->money($line->credit),
            'customer_id' => $line->customer_id,
            'supplier_id' => $line->supplier_id,
            'store_id' => $line->store_id,
            'memo' => $line->memo,
        ])->values();
        $totals = $this->lineTotals($lines->all());

        return [
            'id' => $entry->id,
            'entry_no' => $entry->entry_no,
            'entry_date' => $entry->entry_date?->toDateString(),
            'store_id' => $entry->store_id,
            'store_name' => $entry->store?->name,
            'source_type' => $entry->source_type,
            'source_id' => $entry->source_id,
            'narration' => $entry->narration,
            'status' => $entry->status,
            'reversal_of_id' => $entry->reversal_of_id,
            'created_by' => $entry->created_by,
            'created_by_type' => $entry->created_by_type,
            'total_debit' => $totals['debit'],
            'total_credit' => $totals['credit'],
            'lines' => $lines,
            'created_at' => $entry->created_at?->toIso8601String(),
        ];
    }
}
