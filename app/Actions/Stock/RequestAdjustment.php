<?php

declare(strict_types=1);

namespace App\Actions\Stock;

use App\Contracts\AuditLogger;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\Store;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final class RequestAdjustment
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    /**
     * @param array<string,mixed> $data
     */
    public function handle(mixed $actor, Store $store, array $data): StockAdjustment
    {
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            throw new InvalidArgumentException('Reason is required.');
        }

        $delta = (int) ($data['quantity_delta'] ?? 0);
        if ($delta === 0) {
            throw new InvalidArgumentException('Quantity delta must not be zero.');
        }

        $product = Product::query()->where('store_id', $store->id)->findOrFail((string) $data['product_id']);
        if ((string) $product->owner_id !== (string) $store->owner_id) {
            throw new AuthorizationException('Product does not belong to store owner.');
        }

        $adjustment = StockAdjustment::query()->create([
            'owner_id' => $store->owner_id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'product_variant_id' => $data['product_variant_id'] ?? null,
            'requested_by_id' => $actor?->id,
            'requested_by_type' => $actor ? $actor::class : null,
            'quantity_delta' => number_format((float) $delta, 4, '.', ''),
            'reason' => $reason,
            'status' => 'pending',
        ]);

        $this->auditLogger->record('stock_adjustment.requested', 'stock_adjustment', $adjustment->id, null, [
            'product_id' => $product->id,
            'quantity_delta' => $adjustment->quantity_delta,
            'reason' => $reason,
            'status' => 'pending',
        ], $reason);

        return $adjustment;
    }
}
