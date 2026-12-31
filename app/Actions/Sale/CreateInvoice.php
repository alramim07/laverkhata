<?php

declare(strict_types=1);

namespace App\Actions\Sale;

use App\Actions\Notify\AlertOwner;
use App\Actions\Stock\PostMovement;
use App\Contracts\AuditLogger;
use App\Domain\Pricing\Money;
use App\Domain\Pricing\VatMode;
use App\Models\Customer;
use App\Models\Owner;
use App\Models\Product;
use App\Models\SaleInvoice;
use App\Models\SaleItem;
use App\Models\SalesPayment;
use App\Models\SerializedUnit;
use App\Models\StockBalance;
use App\Models\Warranty;
use App\Services\DiscountPolicy;
use App\Services\InvoiceNumberGenerator;
use App\Services\JournalService;
use App\Services\PricingService;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

final class CreateInvoice
{
    public function __construct(
        private readonly InvoiceNumberGenerator $numbers,
        private readonly PricingService $pricing,
        private readonly DiscountPolicy $discounts,
        private readonly PostMovement $postMovement,
        private readonly AuditLogger $audit,
        private readonly AlertOwner $alertOwner,
        private readonly JournalService $journal,
    ) {
    }

    /**
     * @param array<int,array<string,mixed>> $lines
     * @param array<int,array<string,mixed>> $payments
     * @param array<string,mixed> $options
     */
    public function execute(
        array $lines,
        ?string $customerId,
        array $payments,
        ?string $discount,
        VatMode $mode,
        array $options = [],
    ): SaleInvoice {
        $store = TenantContext::store();
        $owner = TenantContext::owner();

        if ($lines === []) {
            throw new InvalidArgumentException('At least one line is required.');
        }
        if ($customerId !== null && Customer::query()->whereKey($customerId)->where('store_id', $store->id)->doesntExist()) {
            throw new InvalidArgumentException('Customer does not belong to the active store.');
        }

        return DB::transaction(function () use ($store, $owner, $lines, $customerId, $payments, $discount, $mode, $options): SaleInvoice {
            $invoiceNumber = $this->numbers->next($store);
            $vatRate = (string) ($store->settings_json['vat_rate'] ?? '0.0000');
            $role = (string) ($options['actor_role'] ?? 'owner');
            $allowBelowCost = (bool) ($options['allow_below_cost'] ?? false);

            $grossSum = '0.00';
            $prepared = [];

            foreach ($lines as $line) {
                $quantity = (int) ($line['quantity'] ?? 0);
                if ($quantity <= 0) {
                    throw new InvalidArgumentException('Quantity must be positive.');
                }

                $product = Product::query()->find($line['product_id'] ?? '');
                if ($product === null || (string) $product->store_id !== (string) $store->id) {
                    throw new InvalidArgumentException('Product does not belong to the active store.');
                }

                $unitIds = array_values((array) ($line['serialized_unit_ids'] ?? []));
                if ($product->serialization_policy !== 'none') {
                    if (count($unitIds) !== $quantity) {
                        throw new InvalidArgumentException('Serialized units are required for this product.');
                    }
                } elseif ($unitIds !== []) {
                    throw new InvalidArgumentException('This product does not use serialized units.');
                }

                $unitCost = (string) (StockBalance::query()
                    ->where('store_id', $store->id)
                    ->where('product_id', $product->id)
                    ->value('weighted_average_cost') ?? $product->purchase_price);

                $units = [];
                foreach ($unitIds as $unitId) {
                    $unit = SerializedUnit::query()
                        ->whereKey($unitId)
                        ->where('product_id', $product->id)
                        ->where('status', 'in_stock')
                        ->lockForUpdate()
                        ->first();
                    if ($unit === null) {
                        throw new InvalidArgumentException('A serialized unit is no longer available.');
                    }
                    $units[] = $unit;
                }

                $quote = $this->pricing->quote(
                    $product,
                    $quantity,
                    (string) $product->sale_price,
                    null,
                    $mode,
                    $vatRate,
                    $unitCost,
                    ['actor_role' => $role, 'allow_below_cost' => $allowBelowCost],
                );

                $grossSum = Money::add($grossSum, $quote['gross'], 2);
                $prepared[] = [
                    'product' => $product,
                    'quantity' => $quantity,
                    'units' => $units,
                    'unit_cost' => $unitCost,
                    'gross' => $quote['gross'],
                    'warranty_months' => $line['warranty_months'] ?? null,
                ];
            }

            $net = $this->discounts->apply($grossSum, $discount, $options['discount_cap_percent'] ?? null);
            $vatAmount = '0.00';
            if (Money::cmp($vatRate, '0') > 0) {
                $vatAmount = $mode === VatMode::Inclusive
                    ? Money::round(Money::sub($net, Money::div($net, Money::add('1', Money::div($vatRate, '100', 8), 8), 8), 8), 2)
                    : Money::round(Money::div(Money::mul($net, $vatRate, 8), '100', 8), 2);
            }
            $total = $mode === VatMode::Inclusive ? $net : Money::round(Money::add($net, $vatAmount, 8), 2);

            $paid = '0.00';
            foreach ($payments as $payment) {
                $paid = Money::add($paid, (string) ($payment['amount'] ?? '0'), 2);
            }
            // Due/baki allowed: payments may be less than the total (even zero).
            // Overpayment is still rejected.
            if (Money::cmp($paid, $total) > 0) {
                throw new InvalidArgumentException('Payments exceed the invoice total.');
            }
            $due = Money::round(Money::sub($total, $paid, 8), 2);
            $status = Money::cmp($paid, '0') <= 0 && Money::cmp($total, '0') > 0
                ? 'due'
                : (Money::cmp($paid, $total) < 0 ? 'partially_paid' : 'completed');

            $invoice = SaleInvoice::query()->create([
                'owner_id' => $owner->id,
                'store_id' => $store->id,
                'customer_id' => $customerId,
                'invoice_number' => $invoiceNumber,
                'net_amount' => $net,
                'vat_amount' => $vatAmount,
                'total_amount' => $total,
                'status' => $status,
            ]);

            foreach ($prepared as $line) {
                $share = Money::div(Money::mul($line['gross'], $net, 8), $grossSum, 8);
                $lineNet = Money::round($share, 2);
                $lineVat = Money::cmp($vatAmount, '0') > 0
                    ? Money::round(Money::div(Money::mul($vatAmount, $line['gross'], 8), $grossSum, 8), 2)
                    : '0.00';

                /** @var Product $product */
                $product = $line['product'];

                $hasSerializedUnits = count($line['units']) > 0;
                $firstUnit = $hasSerializedUnits ? $line['units'][0] : null;
                // Invoice warranty time overrides the product default when given
                // (per-line first, then invoice-level); 0 means no warranty.
                $warrantyMonths = $line['warranty_months'] ?? $options['warranty_months'] ?? $product->warranty_months;
                $warrantyMonths = $warrantyMonths === null ? 0 : max(0, (int) $warrantyMonths); $warrantyStart = $warrantyMonths > 0 ? now()->toDateString() : null;
                $warrantyEnd = $warrantyMonths > 0 ? now()->addMonths($warrantyMonths)->toDateString() : null;

                $saleItem = SaleItem::query()->create([
                    'owner_id' => $owner->id,
                    'store_id' => $store->id,
                    'sale_invoice_id' => $invoice->id,
                    'product_id' => $product->id,
                    'serialized_unit_id' => $firstUnit?->id,
                    'quantity' => $line['quantity'],
                    'unit_price' => Money::round((string) $product->sale_price, 4),
                    'net_amount' => $lineNet,
                    'vat_amount' => $lineVat,
                    'warranty_start_date' => $warrantyStart,
                    'warranty_end_date' => $warrantyEnd,
                ]);

                foreach ($line['units'] as $unit) {
                    /** @var SerializedUnit $unit */
                    $unit->status = 'sold';
                    $unit->sold_at = now();
                    $unit->save();

                    if ($warrantyMonths > 0) {
                        $start = $warrantyStart;
                        $end = $warrantyEnd;

                        Warranty::query()->create([
                            'owner_id' => $owner->id,
                            'store_id' => $store->id,
                            'sale_invoice_id' => $invoice->id,
                            'serialized_unit_id' => $unit->id,
                            'start_date' => $start,
                            'end_date' => $end,
                            'months' => $warrantyMonths,
                            'status' => 'available',
                        ]);
                    }
                }

                $this->postMovement->execute(
                    'sale',
                    $product,
                    $line['quantity'],
                    'sale_invoice',
                    $invoice->id,
                    ['unit_cost' => $line['unit_cost']],
                );
            }

            $hasPaymentAccountId = Schema::hasColumn('sales_payments', 'payment_account_id');
            foreach ($payments as $payment) {
                if (Money::cmp((string) ($payment['amount'] ?? '0'), '0') <= 0) {
                    continue; // due sale: no zero-amount payment rows
                }
                $attributes = [
                    'owner_id' => $owner->id,
                    'store_id' => $store->id,
                    'sale_invoice_id' => $invoice->id,
                    'method' => (string) ($payment['method'] ?? 'cash'),
                    'amount' => Money::round((string) ($payment['amount'] ?? '0'), 2),
                    'created_at' => now(),
                ];
                if ($hasPaymentAccountId) {
                    $attributes['payment_account_id'] = $payment['payment_account_id'] ?? null;
                }
                SalesPayment::query()->create($attributes);
            }

            // Double-entry journal, same transaction: split payments +
            // due (AR) + discount vs gross sales + VAT, COGS vs store
            // inventory. COGS comes from the same unit costs the stock
            // ledger was posted with above. No-op until the journal
            // migration has run; a journal failure rolls the invoice
            // back with it.
            $cogs = '0.00';
            foreach ($prepared as $line) {
                $cogs = Money::add(
                    $cogs,
                    Money::round(Money::mul((string) $line['unit_cost'], (string) $line['quantity'], 4), 2),
                    2,
                );
            }
            $this->journal->postSaleInvoice(
                $invoice,
                $store,
                $grossSum,
                Money::round(Money::sub($grossSum, $net, 2), 2),
                $cogs,
                $mode === VatMode::Inclusive,
                $payments,
                [
                    'created_by' => $options['actor_id'] ?? null,
                    'created_by_type' => $role === 'manager' ? 'manager' : 'owner',
                ],
            );

            $this->audit->record('sale.invoice_created', 'sale_invoice', $invoice->id, null, [
                'invoice_number' => $invoiceNumber,
                'net_amount' => $net,
                'vat_amount' => $vatAmount,
                'total_amount' => $total,
                'paid_amount' => $paid,
                'due_amount' => $due,
                'status' => $status,
            ]);

            // Alert owner if any line was below cost and requires owner approval
            foreach ($prepared as $line) {
                $quote = $this->pricing->quote(
                    $line['product'],
                    $line['quantity'],
                    (string) $line['product']->sale_price,
                    null,
                    $mode,
                    $vatRate,
                    $line['unit_cost'],
                    ['actor_role' => $role, 'allow_below_cost' => $allowBelowCost],
                );
                if (($quote['below_cost'] ?? false) && ($quote['requires_owner_approval'] ?? false)) {
                    $this->alertOwner->execute(
                        $owner,
                        $store,
                        'below_cost_sale',
                        "Below-cost sale on invoice {$invoiceNumber}: {$line['product']->name} sold at net price below purchase cost (requires owner approval).",
                        ['invoice_id' => $invoice->id, 'product_id' => $line['product']->id, 'quantity' => $line['quantity']]
                    );
                }
            }

            return $invoice;
        });
    }
}
