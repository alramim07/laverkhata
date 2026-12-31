<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\Finance\ApproveExpense;
use App\Actions\Finance\CloseCashSession;
use App\Http\Controllers\Controller;
use App\Models\CashRegisterSession;
use App\Models\Expense;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\PaymentAccount;
use App\Models\Store;
use App\Services\JournalService;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class FinanceController extends Controller
{
    public function __construct(
        private readonly ApproveExpense $approveExpense,
        private readonly CloseCashSession $closeCashSession,
        private readonly JournalService $journal,
    ) {
    }

    /**
     * GET /api/v1/expenses?store_id=&period=monthly|yearly&month=YYYY-MM&year=YYYY
     *
     * Approved expenses only. A manager is always forced to their own
     * store; an owner must pass one of their own store ids. Entries are
     * the selected calendar month; yearly is the 12-month breakdown of
     * the selected calendar year. Both are always returned so the page
     * can switch Monthly/Yearly without a second shape.
     */
    public function indexExpenses(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['nullable', 'string'],
            'period' => ['nullable', 'in:monthly,yearly'],
            'month' => ['nullable', 'date_format:Y-m'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        $user = $request->user();
        $storeId = $user instanceof Manager
            ? (string) $user->store_id
            : (string) ($validated['store_id'] ?? '');
        $store = $this->resolveStore($request, $storeId);
        if ($user instanceof Manager && (string) $store->owner_id !== (string) $user->owner_id) {
            abort(403);
        }
        TenantContext::set($store);

        $period = $validated['period'] ?? 'monthly';
        $monthStart = isset($validated['month'])
            ? Carbon::createFromFormat('Y-m-d', $validated['month'].'-01')->startOfMonth()
            : now()->startOfMonth();
        $year = isset($validated['year']) ? (int) $validated['year'] : (int) $monthStart->year;

        $hasExpenseDate = Schema::hasColumn('expenses', 'expense_date');
        $dateExpr = $hasExpenseDate ? 'COALESCE(expense_date, DATE(created_at))' : 'DATE(created_at)';

        $base = fn () => Expense::query()
            ->where('store_id', $store->id)
            ->where('status', 'approved');

        $monthExpenses = $base()
            ->whereRaw("{$dateExpr} BETWEEN ? AND ?", [
                $monthStart->toDateString(),
                $monthStart->copy()->endOfMonth()->toDateString(),
            ])
            ->orderByRaw("{$dateExpr} DESC")
            ->latest()
            ->get();

        // Aggregated in PHP so the query stays portable (MySQL/SQLite).
        $yearExpenses = $base()
            ->whereRaw("{$dateExpr} BETWEEN ? AND ?", ["{$year}-01-01", "{$year}-12-31"])
            ->get();
        $byMonth = [];
        foreach ($yearExpenses as $expense) {
            $m = (int) $this->expenseDate($expense)->format('n');
            $byMonth[$m]['amount'] = ($byMonth[$m]['amount'] ?? 0.0) + (float) $expense->amount;
            $byMonth[$m]['count'] = ($byMonth[$m]['count'] ?? 0) + 1;
        }

        $yearly = [];
        $yearlyTotal = 0.0;
        for ($m = 1; $m <= 12; $m++) {
            $amount = $byMonth[$m]['amount'] ?? 0.0;
            $yearlyTotal += $amount;
            $yearly[] = [
                'month' => $m,
                'month_name' => Carbon::create($year, $m, 1)->format('F'),
                'amount' => number_format($amount, 2, '.', ''),
                'count' => $byMonth[$m]['count'] ?? 0,
            ];
        }

        $names = $this->expenseCreatorNames($monthExpenses);
        $entries = $monthExpenses->map(fn (Expense $expense): array => $this->expenseEntry($expense, $names))->values();

        return response()->json(['data' => [
            'store_id' => $store->id,
            'period' => $period,
            'month' => $monthStart->format('Y-m'),
            'year' => $year,
            'entries' => $entries,
            'monthly_total' => number_format((float) $monthExpenses->sum(fn (Expense $e) => (float) $e->amount), 2, '.', ''),
            'yearly' => $yearly,
            'yearly_total' => number_format($yearlyTotal, 2, '.', ''),
        ]]);
    }

    /**
     * POST /api/v1/expenses {store_id, cause, amount}
     *
     * `title` and legacy `category` are accepted as aliases of `cause`.
     * A manager is forced to their own store; an owner may use any of
     * their own stores. New entries are approved immediately (manager
     * and owner alike), so they count in reports right away; the old
     * approve/reject endpoints remain for legacy pending rows.
     */
    public function storeExpense(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['nullable', 'string'],
            'cause' => ['nullable', 'string', 'max:255'],
            'title' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'expense_date' => ['nullable', 'date_format:Y-m-d'],
            'receipt_ref' => ['nullable', 'string', 'max:100'],
            // Paid From: null/absent = store Cash. A manager may pick
            // another of their own store's payment accounts; the
            // journal hook enforces the store match.
            'payment_account_id' => ['nullable', 'string'],
        ]);

        $cause = trim((string) ($validated['cause'] ?? $validated['title'] ?? $validated['category'] ?? ''));
        if ($cause === '') {
            return response()->json([
                'message' => 'The cause field is required.',
                'errors' => ['cause' => ['The cause field is required.']],
            ], 422);
        }

        $user = $request->user();
        $storeId = $user instanceof Manager
            ? (string) $user->store_id
            : (string) ($validated['store_id'] ?? '');
        $store = $this->resolveStore($request, $storeId);
        if ($user instanceof Manager && (string) $store->owner_id !== (string) $user->owner_id) {
            abort(403);
        }
        TenantContext::set($store);

        $attributes = [
            'owner_id' => $store->owner_id,
            'store_id' => $store->id,
            // `category` is the legacy NOT NULL column; keep it in sync.
            'category' => $cause,
            'amount' => $validated['amount'],
            'receipt_ref' => $validated['receipt_ref'] ?? null,
            'submitted_by' => (string) $user->getAuthIdentifier(),
            'status' => 'approved',
            'approved_by' => $user instanceof Owner ? (string) $user->getAuthIdentifier() : null,
        ];
        // Only write the new columns once the migration has run.
        if (Schema::hasColumn('expenses', 'cause')) {
            $attributes['cause'] = $cause;
        }
        if (Schema::hasColumn('expenses', 'expense_date')) {
            $attributes['expense_date'] = $validated['expense_date'] ?? now()->toDateString();
        }
        if (Schema::hasColumn('expenses', 'created_by')) {
            $attributes['created_by'] = (string) $user->getAuthIdentifier();
        }
        if (Schema::hasColumn('expenses', 'created_by_type')) {
            $attributes['created_by_type'] = $user instanceof Manager ? 'manager' : 'owner';
        }
        if (Schema::hasColumn('expenses', 'payment_account_id')) {
            $attributes['payment_account_id'] = $validated['payment_account_id'] ?? null;
        }

        try {
            $expense = DB::transaction(function () use ($attributes, $store, $user): Expense {
                $expense = Expense::query()->create($attributes);
                // Approved immediately, so the journal posts now, in
                // the same transaction: Dr cause account, Cr Paid From.
                $this->journal->postExpense($expense, $store, [
                    'created_by' => (string) $user->getAuthIdentifier(),
                    'created_by_type' => $user instanceof Manager ? 'manager' : 'owner',
                ]);

                return $expense;
            });
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['payment_account_id' => [$e->getMessage()]],
            ], 422);
        }

        return response()->json(['data' => $this->expensePayload($expense)], 201);
    }

    public function approveExpense(Request $request, string $expense): JsonResponse
    {
        $validated = $request->validate(['store_id' => ['required', 'string']]);
        $store = $this->resolveOwnedStore($request, $validated['store_id']);
        TenantContext::set($store);

        $model = Expense::query()->findOrFail($expense);
        if ((string) $model->store_id !== (string) $store->id) {
            abort(404);
        }

        try {
            $expense = $this->approveExpense->execute($model, $request->user());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['data' => $this->expensePayload($expense)]);
    }

    public function rejectExpense(Request $request, string $expense): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $store = $this->resolveOwnedStore($request, $validated['store_id']);
        TenantContext::set($store);

        $model = Expense::query()->findOrFail($expense);
        if ((string) $model->store_id !== (string) $store->id) {
            abort(404);
        }

        try {
            $expense = $this->approveExpense->reject($model, $request->user(), $validated['reason']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['data' => $this->expensePayload($expense)]);
    }

    public function indexPaymentAccounts(Request $request): JsonResponse
    {
        $store = $this->resolveStore($request, (string) $request->query('store_id', ''));
        TenantContext::set($store);

        // Cash is the invoice default, not a Payment Options entry.
        $accounts = PaymentAccount::query()
            ->where('store_id', $store->id)
            ->where('is_active', true)
            ->whereRaw("LOWER(type) != 'cash'")
            ->get(); 

        return response()->json(['data' => $accounts]);
    }

    public function storePaymentAccount(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'name' => ['required', 'string', 'max:100'],
            'account_no' => ['nullable', 'string', 'max:100'],
            // Dynamic, user-defined type (e.g. Bank, Mobile Bank, Card).
            'type' => ['required', 'string', 'max:50'],
            'opening_balance' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
        ]);

        // Owner (super admin): any of their stores, as before. Manager:
        // store_id is forced to their own store, so a manager can never
        // create a payment option for another store; owner_id below
        // always comes from that store, never from the request.
        $user = $request->user();
        $storeId = $user instanceof Manager ? (string) $user->store_id : $validated['store_id'];
        $store = $this->resolveStore($request, $storeId);
        if ($user instanceof Manager && (string) $store->owner_id !== (string) $user->owner_id) {
            abort(403);
        }
        TenantContext::set($store);

        $account = PaymentAccount::query()->create([
            'owner_id' => $store->owner_id,
            'store_id' => $store->id,
            'name' => $validated['name'],
            'account_no' => $validated['account_no'] ?? null,
            'type' => $validated['type'],
            'opening_balance' => $validated['opening_balance'] ?? '0.00',
            'currency' => $validated['currency'] ?? 'BDT',
            'is_active' => true,
        ]);

        if (JournalService::available()) {
            $chartAccount = $this->journal->paymentAccountAccount((string) $store->owner_id, $account);
            // Opening balance after accounting start: Dr this account
            // / Cr Capital (no-op before the opening entry).
            $this->journal->postOpeningBalance(
                (string) $store->owner_id,
                'payment_account_opening',
                (string) $account->id,
                $chartAccount,
                (string) $account->opening_balance,
                true,
                null,
                null,
                (string) $store->id,
                'Opening balance '.$account->name,
                [
                    'created_by' => (string) $user->getAuthIdentifier(),
                    'created_by_type' => $user instanceof Manager ? 'manager' : 'owner',
                ],
            );
        }

        return response()->json(['data' => $this->accountPayload($account)], 201);
    }

    public function updatePaymentAccount(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'name' => ['required', 'string', 'max:100'],
            'account_no' => ['nullable', 'string', 'max:100'],
            // Dynamic, user-defined type (e.g. Bank, Mobile Bank, Card).
            'type' => ['required', 'string', 'max:50'],
        ]);

        $store = $this->resolveOwnedStore($request, $validated['store_id']);
        TenantContext::set($store);

        $account = PaymentAccount::query()
            ->where('store_id', $store->id)
            ->find($id);
        if ($account === null) {
            abort(404);
        }

        $account->update([
            'name' => $validated['name'],
            'account_no' => $validated['account_no'] ?? null,
            'type' => $validated['type'],
        ]);
        if (JournalService::available()) {
            // Keep the mirrored chart account name in step.
            $this->journal->paymentAccountAccount((string) $store->owner_id, $account->refresh());
        }

        return response()->json(['data' => $this->accountPayload($account->refresh())]);
    }

    public function destroyPaymentAccount(Request $request, string $id): JsonResponse
    {
        $storeId = (string) $request->query('store_id', $request->input('store_id', ''));
        $store = $this->resolveOwnedStore($request, $storeId);
        TenantContext::set($store);

        $account = PaymentAccount::query()
            ->where('store_id', $store->id)
            ->find($id);
        if ($account === null) {
            abort(404);
        }

        // Once money has moved through this account (journal lines or
        // payment rows reference it), hard delete would orphan the
        // books: deactivate instead so history stays readable.
        $referenced = false;
        if (Schema::hasTable('journal_lines') && Schema::hasTable('accounts')) {
            $referenced = DB::table('journal_lines')
                ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
                ->where('accounts.payment_account_id', $account->id)
                ->exists();
        }
        if (! $referenced && Schema::hasColumn('sales_payments', 'payment_account_id')) {
            $referenced = DB::table('sales_payments')->where('payment_account_id', $account->id)->exists()
                || DB::table('expenses')->where('payment_account_id', $account->id)->exists();
        }
        if ($referenced) {
            $account->update(['is_active' => false]);
            if (Schema::hasTable('accounts')) {
                DB::table('accounts')
                    ->where('payment_account_id', $account->id)
                    ->update(['is_active' => false, 'updated_at' => now()]);
            }

            return response()->json(['status' => 'deactivated', 'data' => $this->accountPayload($account->refresh())]);
        }

        // No history: remove the mirrored chart account, then the
        // payment account itself.
        if (Schema::hasTable('accounts')) {
            DB::table('accounts')->where('payment_account_id', $account->id)->delete();
        }
        $account->delete();

        return response()->json(['status' => 'deleted']);
    }

    public function indexCashSessions(Request $request): JsonResponse
    {
        $store = $this->resolveStore($request, (string) $request->query('store_id', ''));
        TenantContext::set($store);

        $sessions = CashRegisterSession::query()
            ->where('store_id', $store->id)
            ->latest()
            ->paginate(50);

        return response()->json(['data' => $sessions->items()]);
    }

    public function openCashSession(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'opening_cash' => ['required', 'numeric', 'min:0'],
        ]);

        $store = $this->resolveStore($request, $validated['store_id']);
        TenantContext::set($store);

        $session = CashRegisterSession::query()->create([
            'owner_id' => $store->owner_id,
            'store_id' => $store->id,
            'opened_by' => (string) $request->user()->getAuthIdentifier(),
            'opening_cash' => $validated['opening_cash'],
            'status' => 'open',
        ]);

        return response()->json(['data' => $this->sessionPayload($session)], 201);
    }

    public function closeCashSession(Request $request, string $session): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'actual_cash' => ['required', 'numeric'],
            'explanation' => ['nullable', 'string', 'max:1000'],
        ]);

        $store = $this->resolveOwnedStore($request, $validated['store_id']);
        TenantContext::set($store);

        $model = CashRegisterSession::query()->findOrFail($session);
        if ((string) $model->store_id !== (string) $store->id) {
            abort(404);
        }

        try {
            $session = $this->closeCashSession->execute(
                $model,
                (string) $validated['actual_cash'],
                $validated['explanation'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['data' => $this->sessionPayload($session)]);
    }

    private function resolveStore(Request $request, string $storeId): Store
    {
        $user = $request->user();
        if ($storeId === '') {
            abort(422, 'store_id is required.');
        }

        $store = Store::query()->find($storeId);
        if ($store === null) {
            abort(404);
        }
        if ($user instanceof Owner) {
            if ($store->owner_id !== $user->id) {
                abort(403);
            }

            return $store;
        }
        if ((string) $user?->store_id !== (string) $store->id) {
            abort(403);
        }

        return $store;
    }

    private function resolveOwnedStore(Request $request, string $storeId): Store
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            abort(403);
        }
        $store = Store::query()->find($storeId);
        if ($store === null || $store->owner_id !== $user->id) {
            abort(403);
        }

        return $store;
    }

    /**
     * @return array<string,mixed>
     */
    private function expensePayload(Expense $expense): array
    {
        $names = $this->expenseCreatorNames(collect([$expense]));

        return [
            ...$this->expenseEntry($expense, $names),
            'category' => $expense->category,
            'receipt_ref' => $expense->receipt_ref,
            'submitted_by' => $expense->submitted_by,
            'approved_by' => $expense->approved_by,
            'rejection_reason' => $expense->rejection_reason,
        ];
    }

    /**
     * @param array<string,string> $names creator id => display name
     * @return array<string,mixed>
     */
    private function expenseEntry(Expense $expense, array $names): array
    {
        $cause = $expense->cause ?? $expense->category;
        $createdBy = $expense->created_by ?? $expense->submitted_by;

        return [
            'id' => $expense->id,
            'cause' => $cause,
            'title' => $cause,
            'amount' => number_format((float) $expense->amount, 2, '.', ''),
            'expense_date' => $this->expenseDate($expense)->toDateString(),
            'store_id' => $expense->store_id,
            'owner_id' => $expense->owner_id,
            'created_by' => $createdBy,
            'created_by_type' => $expense->created_by_type ?? null,
            'created_by_name' => $names[(string) $createdBy] ?? 'Unknown',
            'status' => $expense->status,
            'payment_account_id' => $expense->payment_account_id ?? null,
            'created_at' => $expense->created_at?->toIso8601String(),
        ];
    }

    private function expenseDate(Expense $expense): Carbon
    {
        if (! empty($expense->expense_date)) {
            $value = $expense->expense_date;
            if (is_string($value)) {
                return Carbon::parse($value);
            }

            return Carbon::parse($value->format('Y-m-d'));
        }
        if ($expense->created_at) {
            return Carbon::parse($expense->created_at->toDateTimeString());
        }

        return now();
    }

    /**
     * @param iterable<Expense> $expenses
     * @return array<string,string> creator id => display name
     */
    private function expenseCreatorNames(iterable $expenses): array
    {
        $ids = collect($expenses)
            ->map(fn (Expense $e) => (string) ($e->created_by ?? $e->submitted_by))
            ->filter()
            ->unique()
            ->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $names = [];
        foreach (Manager::query()->whereIn('id', $ids)->get(['id', 'name']) as $manager) {
            $names[(string) $manager->id] = $manager->name;
        }
        foreach (Owner::query()->whereIn('id', $ids)->get(['id', 'name']) as $owner) {
            $names[(string) $owner->id] = $owner->name;
        }

        return $names;
    }

    /**
     * @return array<string,mixed>
     */
    private function accountPayload(PaymentAccount $account): array
    {
        return [
            'id' => $account->id,
            'name' => $account->name,
            'account_no' => $account->account_no,
            'type' => $account->type,
            'opening_balance' => $account->opening_balance,
            'currency' => $account->currency,
            'is_active' => $account->is_active,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function sessionPayload(CashRegisterSession $session): array
    {
        return [
            'id' => $session->id,
            'opening_cash' => $session->opening_cash,
            'expected_cash' => $session->expected_cash,
            'actual_cash' => $session->actual_cash,
            'difference' => $session->difference,
            'explanation' => $session->explanation,
            'status' => $session->status,
            'opened_by' => $session->opened_by,
            'closed_by' => $session->closed_by,
            'closed_at' => $session->closed_at?->toIso8601String(),
        ];
    }
}
