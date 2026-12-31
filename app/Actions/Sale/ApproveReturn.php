<?php

declare(strict_types=1);

namespace App\Actions\Sale;

use App\Actions\Stock\PostMovement;
use App\Contracts\AuditLogger;
use App\Models\Product;
use App\Models\SaleInvoice;
use App\Models\SaleReturn;
use App\Models\SerializedUnit;
use App\Services\JournalService;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ApproveReturn
{
    private const CLASSIFICATIONS = ['sellable', 'damaged', 'quarantine', 'repair'];

    public function __construct(
        private readonly PostMovement $postMovement,
        private readonly AuditLogger $audit,
        private readonly JournalService $journal,
    ) {
    }

    public function execute(SaleReturn $return, ?string $actorId = null): SaleReturn
    {
        return DB::transaction(function () use ($return, $actorId): SaleReturn {
            if ((string) $return->store_id !== (string) TenantContext::store()->id) {
                throw new InvalidArgumentException('Return does not belong to the active store.');
            }
            if ($return->status !== 'pending') {
                throw new InvalidArgumentException('Return is not pending.');
            }
            if (! in_array($return->classification, self::CLASSIFICATIONS, true)) {
                throw new InvalidArgumentException('Unknown return classification.');
            }

            $invoice = SaleInvoice::query()->findOrFail($return->sale_invoice_id);
            foreach ($invoice->items as $item) {
                $product = Product::query()->find($item->product_id);
                if ($product === null) {
                    throw new InvalidArgumentException('Returned product no longer exists.');
                }

                if ($item->serialized_unit_id !== null) {
                    $unit = SerializedUnit::query()->whereKey($item->serialized_unit_id)->lockForUpdate()->first();
                    if ($unit === null || $unit->status !== 'sold') {
                        throw new InvalidArgumentException('Returned unit is not in a sold state.');
                    }
                    $unit->status = $return->classification === 'sellable' ? 'in_stock' : $return->classification;
                    $unit->sold_at = null;
                    $unit->save();
                }

                // Only sellable goods return to stock; damaged, quarantine and
                // repair units are tracked without creating a ledger reversal.
                if ($return->classification === 'sellable') {
                    $this->postMovement->execute(
                        'return_in',
                        $product,
                        $item->quantity,
                        'sale_return',
                        $return->id,
                        ['unit_cost' => (string) $product->purchase_price],
                    );
                }
            }

            $return->status = 'approved';
            $return->approved_by = $actorId;
            $return->save();

            // Return journal, same transaction. Sellable = restock
            // (COGS reversal); damaged/quarantine/repair = kept, no
            // COGS reversal. Source is the invoice, so this can never
            // double-post with the delete-invoice return path.
            $this->journal->postReturn(
                $invoice,
                TenantContext::store(),
                $return->classification === 'sellable',
                ['created_by' => $actorId, 'created_by_type' => 'owner'],
            );

            $this->audit->record('sale.return_approved', 'sale_return', $return->id, ['status' => 'pending'], [
                'status' => 'approved',
                'classification' => $return->classification,
                'sale_invoice_id' => $invoice->id,
            ]);

            return $return;
        });
    }
}
