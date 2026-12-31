<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Pricing\Money;
use App\Http\Controllers\Controller;
use App\Models\CustomerPayment;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use App\Models\SupplierPayment;
use App\Services\JournalService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Customer due collection and supplier due payment.
 *
 * Customer: owner any of their stores, manager only their own store's
 * customers. Supplier: owner only (route is owner.only; rechecked).
 *
 * Amount is validated against the live due (bcmath):
 *   customer due = opening_due + active invoice dues
 *                  - due payments already received
 *   supplier due = opening_due + owner-purchase dues
 *                  - unallocated supplier payments
 * Allocation is FIFO (oldest invoice/purchase first), or to a named
 * invoice first when invoice_id is given; any remainder settles
 * opening due and is stored as the unallocated part. The split is
 * kept in allocations_json and invoice/purchase paid-due status is
 * updated in the same transaction as the journal entry:
 *   customer: Dr Cash/Bank, Cr Accounts Receivable (customer)
 *   supplier: Dr Accounts Payable (supplier), Cr Cash/Bank
 */
final class DuePaymentController extends Controller
{
    private const EXCLUDED_INVOICE_STATUSES = ['returned', 'void', 'voided', 'cancelled'];

    public function __construct(private readonly JournalService $journal)
    {
    }

    /**
     * POST /api/v1/customers/{id}/due-payment
     * {amount, payment_account_id?, method?, store_id?, invoice_id?,
     *  payment_date?}
     */
    public function customerDuePayment(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_account_id' => ['nullable', 'string'],
            'method' => ['nullable', 'string', 'max:50'],
            'store_id' => ['nullable', 'string'],
            'invoice_id' => ['nullable', 'string'],
            'payment_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if (isset($validated['payment_date']) && Carbon::parse($validated['payment_date'])->isFuture()) {
            return $this->validationError('payment_date', 'Payment date cannot be in the future.');
        }

        $user = $request->user();
        $customer = DB::table('customers')->where('id', $id)->whereNull('deleted_at')->first();
        if ($customer === null) {
            abort(404);
        }

        // Tenant + role scope: owner sees only their customers, a
        // manager only their own store's customers.
        if ($user instanceof Owner) {
            if ((string) $customer->owner_id !== (string) $user->id) {
                abort(404);
            }
        } elseif ($user instanceof Manager) {
            if ((string) $customer->store_id !== (string) $user->store_id
                || (string) $customer->owner_id !== (string) $user->owner_id) {
                abort(403, 'Managers can collect due only from their own store customers.');
            }
        } else {
            abort(403);
        }
        if (! empty($validated['store_id']) && (string) $validated['store_id'] !== (string) $customer->store_id) {
            return $this->validationError('store_id', 'Customer does not belong to this store.');
        }

        $store = Store::query()->find($customer->store_id);
        if ($store === null) {
            abort(404);
        }
        $ownerId = (string) $customer->owner_id;
        $amount = $this->journal->money($validated['amount']);
        $paymentDate = $validated['payment_date'] ?? now()->toDateString();
        $method = trim((string) ($validated['method'] ?? 'cash')) ?: 'cash';

        try {
            $result = DB::transaction(function () use ($customer, $store, $ownerId, $amount, $paymentDate, $method, $validated, $user): array {
                // Lock the customer row so two collections cannot both
                // pass the due check against the same balance.
                DB::table('customers')->where('id', $customer->id)->lockForUpdate()->first();

                $invoices = $this->customerInvoiceDues($ownerId, (string) $customer->id);
                $openingDue = Schema::hasColumn('customers', 'opening_due')
                    ? $this->journal->money($customer->opening_due ?? '0')
                    : '0.00';
                $alreadyPaid = Schema::hasTable('customer_payments')
                    ? $this->journal->money(DB::table('customer_payments')
                        ->where('owner_id', $ownerId)
                        ->where('customer_id', $customer->id)
                        ->sum('amount'))
                    : '0.00';
                $invoiceDueTotal = collect($invoices)->reduce(
                    fn (string $carry, array $row): string => Money::add($carry, $row['due'], 2),
                    '0.00',
                );
                // Invoice dues above already exclude allocated due
                // payments; only the unallocated part (paid against
                // opening due) still has to come off the total.
                $allocatedPaid = collect($invoices)->reduce(
                    fn (string $carry, array $row): string => Money::add($carry, $row['allocated'], 2),
                    '0.00',
                );
                $unallocatedPaid = Money::round(Money::sub($alreadyPaid, $allocatedPaid, 2), 2);
                $totalDue = Money::round(Money::sub(
                    Money::add($openingDue, $invoiceDueTotal, 2),
                    $unallocatedPaid,
                    2,
                ), 2);

                if (Money::cmp($amount, $totalDue, 2) > 0) {
                    throw new InvalidArgumentException(
                        "Amount {$amount} exceeds customer due {$totalDue}."
                    );
                }

                // FIFO allocation, named invoice first when given.
                $ordered = $invoices;
                if (! empty($validated['invoice_id'])) {
                    $named = collect($invoices)->firstWhere('invoice_id', $validated['invoice_id']);
                    if ($named === null) {
                        throw new InvalidArgumentException('Invoice does not belong to this customer or has no due.');
                    }
                    $ordered = collect($invoices)
                        ->sortBy(fn (array $row): int => $row['invoice_id'] === $validated['invoice_id'] ? 0 : 1)
                        ->values()
                        ->all();
                }

                $remaining = $amount;
                $allocations = [];
                foreach ($ordered as $row) {
                    if (Money::cmp($remaining, '0') <= 0) {
                        break;
                    }
                    if (Money::cmp($row['due'], '0') <= 0) {
                        continue;
                    }
                    $slice = Money::cmp($remaining, $row['due'], 2) <= 0 ? $remaining : $row['due'];
                    $allocations[] = ['invoice_id' => $row['invoice_id'], 'amount' => $slice];
                    $remaining = Money::round(Money::sub($remaining, $slice, 2), 2);

                    $paidAfter = Money::add($row['paid'], $slice, 2);
                    $status = Money::cmp($paidAfter, $row['total'], 2) >= 0
                        ? 'completed'
                        : (Money::cmp($paidAfter, '0') > 0 ? 'partially_paid' : 'due');
                    DB::table('sale_invoices')
                        ->where('id', $row['invoice_id'])
                        ->update(['status' => $status, 'updated_at' => now()]);
                }
                $openingSlice = $remaining;

                $payment = CustomerPayment::query()->create([
                    'owner_id' => $ownerId,
                    'store_id' => $store->id,
                    'customer_id' => $customer->id,
                    'sale_invoice_id' => $allocations[0]['invoice_id'] ?? null,
                    'payment_account_id' => $validated['payment_account_id'] ?? null,
                    'amount' => $amount,
                    'method' => $method,
                    'payment_date' => $paymentDate,
                    'allocations_json' => $allocations,
                    'created_by' => (string) $user->getAuthIdentifier(),
                    'created_by_type' => $user instanceof Manager ? 'manager' : 'owner',
                ]);

                $entry = null;
                if (JournalService::available()) {
                    $resolved = $this->journal->resolveMoneyAccount(
                        $ownerId,
                        $store,
                        $validated['payment_account_id'] ?? null,
                        $method,
                    );
                    if ($payment->payment_account_id === null && $resolved['payment_account'] !== null) {
                        $payment->payment_account_id = $resolved['payment_account']->id;
                        $payment->save();
                    }
                    $entry = $this->journal->post($ownerId, [
                        'store_id' => (string) $store->id,
                        'entry_date' => $paymentDate,
                        'source_type' => 'customer_payment',
                        'source_id' => (string) $payment->id,
                        'narration' => 'Customer due payment from '.$customer->name,
                        'created_by' => (string) $user->getAuthIdentifier(),
                        'created_by_type' => $user instanceof Manager ? 'manager' : 'owner',
                    ], [
                        [
                            'account' => $resolved['account'],
                            'debit' => $amount,
                            'store_id' => (string) $store->id,
                            'memo' => $resolved['memo'],
                        ],
                        [
                            'account' => $this->journal->systemAccount($ownerId, 'ar'),
                            'credit' => $amount,
                            'customer_id' => (string) $customer->id,
                            'store_id' => (string) $store->id,
                            'memo' => 'Due received from '.$customer->name,
                        ],
                    ]);
                    $payment->journal_entry_id = $entry->id;
                    $payment->save();
                }

                return [
                    'payment' => $payment,
                    'entry' => $entry,
                    'allocations' => $allocations,
                    'opening_slice' => $openingSlice,
                    'remaining_due' => Money::round(Money::sub($totalDue, $amount, 2), 2),
                ];
            });
        } catch (InvalidArgumentException $e) {
            return $this->validationError('amount', $e->getMessage());
        }

        $payment = $result['payment'];

        return response()->json(['data' => [
            'id' => $payment->id,
            'customer_id' => $payment->customer_id,
            'customer_name' => $customer->name,
            'store_id' => $payment->store_id,
            'invoice_id' => $payment->sale_invoice_id,
            'amount' => $this->journal->money($payment->amount),
            'method' => $payment->method,
            'payment_account_id' => $payment->payment_account_id,
            'payment_date' => $paymentDate,
            'allocations' => $result['allocations'],
            'opening_due_amount' => $result['opening_slice'],
            'remaining_due' => $result['remaining_due'],
            'journal_entry_id' => $result['entry']?->id,
            'entry_no' => $result['entry']?->entry_no,
        ]], 201);
    }

    /**
     * POST /api/v1/suppliers/{id}/payment
     * {amount, payment_account_id?, method?, payment_date?} (owner only)
     */
    public function supplierPayment(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            abort(403, 'Only the Super Admin can pay suppliers.');
        }
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_account_id' => ['nullable', 'string'],
            'method' => ['nullable', 'string', 'max:50'],
            'payment_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if (isset($validated['payment_date']) && Carbon::parse($validated['payment_date'])->isFuture()) {
            return $this->validationError('payment_date', 'Payment date cannot be in the future.');
        }

        $supplier = DB::table('suppliers')
            ->where('id', $id)
            ->where('owner_id', $user->id)
            ->whereNull('deleted_at')
            ->first();
        if ($supplier === null) {
            abort(404);
        }

        $ownerId = (string) $user->id;
        $amount = $this->journal->money($validated['amount']);
        $paymentDate = $validated['payment_date'] ?? now()->toDateString();
        $method = trim((string) ($validated['method'] ?? 'cash')) ?: 'cash';

        try {
            $result = DB::transaction(function () use ($supplier, $ownerId, $amount, $paymentDate, $method, $validated, $user): array {
                DB::table('suppliers')->where('id', $supplier->id)->lockForUpdate()->first();

                $purchases = $this->supplierPurchaseDues($ownerId, $supplier);
                $purchaseDueTotal = collect($purchases)->reduce(
                    fn (string $carry, array $row): string => Money::add($carry, $row['due'], 2),
                    '0.00',
                );
                $unallocatedPaid = $this->supplierUnallocatedPaid($ownerId, (string) $supplier->id);
                $totalDue = Money::round(Money::sub(
                    Money::add($this->journal->money($supplier->opening_due ?? '0'), $purchaseDueTotal, 2),
                    $unallocatedPaid,
                    2,
                ), 2);

                if (Money::cmp($amount, $totalDue, 2) > 0) {
                    throw new InvalidArgumentException(
                        "Amount {$amount} exceeds supplier due {$totalDue}."
                    );
                }

                $remaining = $amount;
                $allocations = [];
                foreach ($purchases as $row) {
                    if (Money::cmp($remaining, '0') <= 0) {
                        break;
                    }
                    if (Money::cmp($row['due'], '0') <= 0) {
                        continue;
                    }
                    $slice = Money::cmp($remaining, $row['due'], 2) <= 0 ? $remaining : $row['due'];
                    $allocations[] = ['owner_purchase_id' => $row['purchase_id'], 'amount' => $slice];
                    $remaining = Money::round(Money::sub($remaining, $slice, 2), 2);

                    $update = [
                        'paid_amount' => Money::add($row['paid'], $slice, 2),
                        'due_amount' => Money::round(Money::sub($row['due'], $slice, 2), 2),
                        'updated_at' => now(),
                    ];
                    if (Schema::hasColumn('owner_purchases', 'supplier_id') && $row['supplier_id'] === null) {
                        // Link legacy name-matched purchases while paying them.
                        $update['supplier_id'] = $supplier->id;
                    }
                    DB::table('owner_purchases')->where('id', $row['purchase_id'])->update($update);
                }
                $openingSlice = $remaining;

                $payment = SupplierPayment::query()->create([
                    'owner_id' => $ownerId,
                    'supplier_id' => $supplier->id,
                    'payment_account_id' => $validated['payment_account_id'] ?? null,
                    'amount' => $amount,
                    'method' => $method,
                    'payment_date' => $paymentDate,
                    'allocations_json' => $allocations,
                    'created_by' => (string) $user->id,
                    'created_by_type' => 'owner',
                ]);

                $entry = null;
                if (JournalService::available()) {
                    // Company-level payment: paid from the named payment
                    // account (any of the owner's stores) or company Cash.
                    $resolved = $this->journal->resolveMoneyAccount(
                        $ownerId,
                        null,
                        $validated['payment_account_id'] ?? null,
                        $method,
                    );
                    if ($payment->payment_account_id === null && $resolved['payment_account'] !== null) {
                        $payment->payment_account_id = $resolved['payment_account']->id;
                        $payment->save();
                    }
                    $entry = $this->journal->post($ownerId, [
                        'store_id' => $resolved['account']->store_id,
                        'entry_date' => $paymentDate,
                        'source_type' => 'supplier_payment',
                        'source_id' => (string) $payment->id,
                        'narration' => 'Supplier payment to '.$supplier->name,
                        'created_by' => (string) $user->id,
                        'created_by_type' => 'owner',
                    ], [
                        [
                            'account' => $this->journal->systemAccount($ownerId, 'ap'),
                            'debit' => $amount,
                            'supplier_id' => (string) $supplier->id,
                            'store_id' => $resolved['account']->store_id,
                            'memo' => 'Due paid to '.$supplier->name,
                        ],
                        [
                            'account' => $resolved['account'],
                            'credit' => $amount,
                            'store_id' => $resolved['account']->store_id,
                            'memo' => $resolved['memo'],
                        ],
                    ]);
                    $payment->journal_entry_id = $entry->id;
                    $payment->save();
                }

                return [
                    'payment' => $payment,
                    'entry' => $entry,
                    'allocations' => $allocations,
                    'opening_slice' => $openingSlice,
                    'remaining_due' => Money::round(Money::sub($totalDue, $amount, 2), 2),
                ];
            });
        } catch (InvalidArgumentException $e) {
            return $this->validationError('amount', $e->getMessage());
        }

        $payment = $result['payment'];

        return response()->json(['data' => [
            'id' => $payment->id,
            'supplier_id' => $payment->supplier_id,
            'supplier_name' => $supplier->name,
            'amount' => $this->journal->money($payment->amount),
            'method' => $payment->method,
            'payment_account_id' => $payment->payment_account_id,
            'payment_date' => $paymentDate,
            'allocations' => $result['allocations'],
            'opening_due_amount' => $result['opening_slice'],
            'remaining_due' => $result['remaining_due'],
            'journal_entry_id' => $result['entry']?->id,
            'entry_no' => $result['entry']?->entry_no,
        ]], 201);
    }

    /**
     * Active invoices of a customer with live due, oldest first.
     * due = total - invoice payments - allocated due payments.
     *
     * @return array<int, array{invoice_id: string, total: string, paid: string, allocated: string, due: string}>
     */
    private function customerInvoiceDues(string $ownerId, string $customerId): array
    {
        $invoices = DB::table('sale_invoices')
            ->where('owner_id', $ownerId)
            ->where('customer_id', $customerId)
            ->whereNotIn('status', self::EXCLUDED_INVOICE_STATUSES)
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'total_amount']);

        $allocatedByInvoice = [];
        if (Schema::hasTable('customer_payments')) {
            $payments = DB::table('customer_payments')
                ->where('owner_id', $ownerId)
                ->where('customer_id', $customerId)
                ->get(['allocations_json']);
            foreach ($payments as $payment) {
                foreach (json_decode((string) ($payment->allocations_json ?? '[]'), true) ?: [] as $allocation) {
                    $invoiceId = (string) ($allocation['invoice_id'] ?? '');
                    if ($invoiceId === '') {
                        continue;
                    }
                    $allocatedByInvoice[$invoiceId] = Money::add(
                        $allocatedByInvoice[$invoiceId] ?? '0.00',
                        $this->journal->decimal($allocation['amount'] ?? '0'),
                        2,
                    );
                }
            }
        }

        $rows = [];
        foreach ($invoices as $invoice) {
            $total = $this->journal->money($invoice->total_amount);
            $invoicePaid = $this->journal->money(DB::table('sales_payments')
                ->where('sale_invoice_id', $invoice->id)
                ->sum('amount'));
            $allocated = $allocatedByInvoice[(string) $invoice->id] ?? '0.00';
            $paid = Money::add($invoicePaid, $allocated, 2);
            $due = Money::round(Money::sub($total, $paid, 2), 2);
            $rows[] = [
                'invoice_id' => (string) $invoice->id,
                'total' => $total,
                'paid' => $paid,
                'allocated' => $allocated,
                'due' => Money::cmp($due, '0') > 0 ? $due : '0.00',
            ];
        }

        return $rows;
    }

    /**
     * Owner purchases owing this supplier, oldest first. Legacy rows
     * linked only by supplier_name are included.
     *
     * @return array<int, array{purchase_id: string, paid: string, due: string, supplier_id: ?string}>
     */
    private function supplierPurchaseDues(string $ownerId, object $supplier): array
    {
        $hasSupplierId = Schema::hasColumn('owner_purchases', 'supplier_id');
        $purchases = DB::table('owner_purchases')
            ->where('owner_id', $ownerId)
            ->where(function ($q) use ($supplier, $hasSupplierId): void {
                if ($hasSupplierId) {
                    $q->where('supplier_id', $supplier->id)
                        ->orWhere(fn ($w) => $w
                            ->whereNull('supplier_id')
                            ->whereRaw('LOWER(supplier_name) = ?', [mb_strtolower((string) $supplier->name)]));
                } else {
                    $q->whereRaw('LOWER(supplier_name) = ?', [mb_strtolower((string) $supplier->name)]);
                }
            })
            ->orderByRaw('COALESCE(invoice_date, DATE(created_at))')
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get($hasSupplierId
                ? ['id', 'paid_amount', 'due_amount', 'supplier_id']
                : ['id', 'paid_amount', 'due_amount']);

        return $purchases->map(fn (object $row): array => [
            'purchase_id' => (string) $row->id,
            'paid' => $this->journal->money($row->paid_amount),
            'due' => $this->journal->money($row->due_amount),
            'supplier_id' => $hasSupplierId ? $row->supplier_id : null,
        ])->all();
    }

    /** Supplier payments not allocated to a purchase (opening-due part). */
    private function supplierUnallocatedPaid(string $ownerId, string $supplierId): string
    {
        if (! Schema::hasTable('supplier_payments')) {
            return '0.00';
        }
        $unallocated = '0.00';
        $payments = DB::table('supplier_payments')
            ->where('owner_id', $ownerId)
            ->where('supplier_id', $supplierId)
            ->get(['amount', 'allocations_json']);
        foreach ($payments as $payment) {
            $allocated = '0.00';
            foreach (json_decode((string) ($payment->allocations_json ?? '[]'), true) ?: [] as $allocation) {
                $allocated = Money::add($allocated, $this->journal->decimal($allocation['amount'] ?? '0'), 2);
            }
            $unallocated = Money::add(
                $unallocated,
                Money::sub($this->journal->decimal($payment->amount), $allocated, 2),
                2,
            );
        }

        return Money::round($unallocated, 2);
    }

    private function validationError(string $field, string $message): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'errors' => [$field => [$message]],
        ], 422);
    }
}
