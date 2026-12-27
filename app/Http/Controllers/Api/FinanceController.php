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
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class FinanceController extends Controller
{
    public function __construct(
        private readonly ApproveExpense $approveExpense,
        private readonly CloseCashSession $closeCashSession,
    ) {
    }

    public function indexExpenses(Request $request): JsonResponse
    {
        $store = $this->resolveStore($request, (string) $request->query('store_id', ''));
        TenantContext::set($store);

        $expenses = Expense::query()
            ->where('store_id', $store->id)
            ->latest()
            ->paginate(50);

        return response()->json(['data' => $expenses->items()]);
    }

    public function storeExpense(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'category' => ['required', 'string', 'max:100'],
            'amount' => ['required', 'numeric', 'min:0'],
            'receipt_ref' => ['nullable', 'string', 'max:100'],
        ]);

        $store = $this->resolveStore($request, $validated['store_id']);
        TenantContext::set($store);

        $expense = Expense::query()->create([
            'owner_id' => $store->owner_id,
            'store_id' => $store->id,
            'category' => $validated['category'],
            'amount' => $validated['amount'],
            'receipt_ref' => $validated['receipt_ref'] ?? null,
            'submitted_by' => (string) $request->user()->getAuthIdentifier(),
            'status' => 'pending',
        ]);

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

        // PaymentAccount has no SoftDeletes — hard delete.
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
        return [
            'id' => $expense->id,
            'category' => $expense->category,
            'amount' => $expense->amount,
            'receipt_ref' => $expense->receipt_ref,
            'status' => $expense->status,
            'submitted_by' => $expense->submitted_by,
            'approved_by' => $expense->approved_by,
            'rejection_reason' => $expense->rejection_reason,
        ];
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
