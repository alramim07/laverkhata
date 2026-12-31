<?php

declare(strict_types=1);

namespace App\Actions\Stock;

use App\Contracts\AuditLogger;
use App\Models\Owner;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\StockBalance;
use DomainException;
use App\Services\JournalService;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class ApproveAdjustment
{
    public function __construct(
        private readonly PostMovement $postMovement,
        private readonly AuditLogger $auditLogger,
        private readonly JournalService $journal,
    ) {
    }

    public function handle(Owner $owner, StockAdjustment $adjustment): StockAdjustment
    {
        if ((string) $adjustment->owner_id !== (string) $owner->id) {
            throw new AuthorizationException('You may not approve this adjustment.');
        }

        return DB::transaction(function () use ($owner, $adjustment): StockAdjustment {
            $fresh = StockAdjustment::query()->whereKey($adjustment->id)->lockForUpdate()->firstOrFail();
            if ($fresh->status !== 'pending') {
                throw new DomainException('Adjustment is not pending.');
            }

            $delta = (int) round((float) $fresh->quantity_delta);
            if ($delta === 0) {
                throw new DomainException('Adjustment quantity is invalid.');
            }

            $product = Product::query()->findOrFail($fresh->product_id);
            // Cost before the movement changes the weighted average.
            $unitCost = (string) (StockBalance::query()
                ->where('store_id', $fresh->store_id)
                ->where('product_id', $product->id)
                ->value('weighted_average_cost') ?? $product->purchase_price ?? '0');
            $type = $delta > 0 ? 'adjustment_in' : 'adjustment_out';
            $this->postMovement->execute($type, $product, abs($delta), 'stock_adjustment', $fresh->id, [
                'reason' => $fresh->reason,
                'approved_by' => $owner->id,
            ]);

            $fresh->update([
                'status' => 'approved',
                'approved_by_id' => $owner->id,
                'approved_at' => now(),
            ]);

            // Damage/loss or adjustment-in journal, same transaction.
            $this->journal->postStockAdjustment($fresh, TenantContext::store(), $delta, $unitCost, [
                'created_by' => (string) $owner->id,
                'created_by_type' => 'owner',
            ]);

            $this->auditLogger->record('stock_adjustment.approved', 'stock_adjustment', $fresh->id, ['status' => 'pending'], [
                'status' => 'approved',
                'quantity_delta' => $fresh->quantity_delta,
            ], $fresh->reason);

            return $fresh->fresh();
        });
    }
}
