<?php

declare(strict_types=1);

namespace App\Actions\Finance;

use App\Actions\Notify\AlertOwner;
use App\Contracts\AuditLogger;
use App\Domain\Pricing\Money;
use App\Models\CashRegisterSession;
use App\Models\Expense;
use App\Models\Owner;
use App\Models\PaymentAccount;
use App\Models\SaleInvoice;
use App\Models\SaleReturn;
use App\Models\Store;
use App\Services\JournalService;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CloseCashSession
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly AlertOwner $alertOwner,
        private readonly JournalService $journal,
    ) {
    }

    public function execute(CashRegisterSession $session, string $actualCash, ?string $explanation = null): CashRegisterSession
    {
        if ($session->store_id !== TenantContext::store()->id) {
            throw new InvalidArgumentException('Session does not belong to the active store.');
        }
        if ($session->status !== 'open') {
            throw new InvalidArgumentException('Session is not open.');
        }

        return DB::transaction(function () use ($session, $actualCash, $explanation): CashRegisterSession {
            $store = TenantContext::store();
            $owner = TenantContext::owner();

            // Compute expected cash:
            // opening_cash + cash_sales + collections - refunds - expenses - supplier_payments + transfers
            $openingCash = $session->opening_cash;
            $since = $session->created_at->toDateTimeString();

            // Cash sales from completed invoices with cash payment method
            $cashSales = $this->sumCashSales($store, $since);
            $collections = '0.00'; // TODO: collections from customer payments
            $refunds = $this->sumRefunds($store, $since);
            $expenses = $this->sumExpenses($store, $since);
            $supplierPayments = '0.00'; // TODO: supplier payments
            $transfers = '0.00'; // TODO: inter-account transfers

            $expected = $openingCash;
            $expected = Money::add($expected, $cashSales, 2);
            $expected = Money::add($expected, $collections, 2);
            $expected = Money::sub($expected, $refunds, 2);
            $expected = Money::sub($expected, $expenses, 2);
            $expected = Money::sub($expected, $supplierPayments, 2);
            $expected = Money::add($expected, $transfers, 2);

            $actual = Money::dec($actualCash);
            $difference = Money::sub($actual, $expected, 2);

            $session->expected_cash = $expected;
            $session->actual_cash = $actual;
            $session->difference = $difference;
            $session->explanation = $explanation;
            $session->status = 'closed';
            $session->closed_by = $owner->getAuthIdentifier();
            $session->closed_at = now();
            $session->save();

            // Cash shortage/overage journal (zero difference posts
            // nothing), same transaction as the close.
            $this->journal->postCashSessionDifference(
                (string) $owner->id,
                $store,
                (string) $session->id,
                (string) $difference,
                [
                    'created_by' => (string) $owner->getAuthIdentifier(),
                    'created_by_type' => 'owner',
                ],
            );

            $this->audit->record('cash.session_closed', 'cash_register_session', $session->id, null, [
                'opening_cash' => $openingCash,
                'expected_cash' => $expected,
                'actual_cash' => $actual,
                'difference' => $difference,
            ]);

            // Alert owner if cash difference exceeds threshold (100 BDT)
            $threshold = '100.00';
            if (Money::cmp(Money::dec(ltrim($difference, '-')), $threshold) > 0) {
                $this->alertOwner->execute(
                    $owner,
                    $store,
                    'cash_difference_alert',
                    "Cash session closed with difference of {$difference} BDT (expected: {$expected}, actual: {$actual}). Explanation: {$explanation}",
                    ['session_id' => $session->id, 'difference' => $difference, 'expected' => $expected, 'actual' => $actual]
                );
            }

            return $session;
        });
    }

    private function sumCashSales(Store $store, string $since): string
    {
        $sum = SaleInvoice::query()
            ->where('store_id', $store->id)
            ->whereNotIn('status', ['returned', 'void', 'voided', 'cancelled'])
            ->where('created_at', '>=', $since)
            ->whereHas('payments', function ($q): void {
                $q->where('method', 'cash');
            })
            ->sum('total_amount');

        return (string) $sum;
    }

    private function sumRefunds(Store $store, string $since): string
    {
        $sum = SaleReturn::query()
            ->where('store_id', $store->id)
            ->where('created_at', '>=', $since)
            ->where('status', 'approved')
            ->sum('refund_amount');

        return (string) $sum;
    }

    private function sumExpenses(Store $store, string $since): string
    {
        $sum = Expense::query()
            ->where('store_id', $store->id)
            ->where('created_at', '>=', $since)
            ->where('status', 'approved')
            ->sum('amount');

        return (string) $sum;
    }
}
