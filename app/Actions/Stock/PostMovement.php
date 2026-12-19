<?php

declare(strict_types=1);

namespace App\Actions\Stock;

use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockLedger;
use App\Services\WeightedAverageCost;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class PostMovement
{
    public function __construct(private readonly WeightedAverageCost $weightedAverageCost)
    {
    }

    /**
     * @param array<string,mixed>|null $meta
     */
    public function execute(string $type, Product $product, int $quantity, string $sourceType, string $sourceId, ?array $meta = []): StockLedger
    {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Quantity must be positive.');
        }

        $delta = $this->deltaFor($type, $quantity);
        $meta = $meta ?? [];

        return DB::transaction(function () use ($type, $product, $quantity, $sourceType, $sourceId, $meta, $delta): StockLedger {
            $store = TenantContext::store();
            if ($store !== null && (string) $store->id !== (string) $product->store_id) {
                throw new InvalidArgumentException('Product does not belong to the active store.');
            }

            $balance = StockBalance::query()
                ->where('store_id', $product->store_id)
                ->where('product_id', $product->id)
                ->whereNull('product_variant_id')
                ->lockForUpdate()
                ->first();

            if ($balance === null) {
                $balance = new StockBalance([
                    'owner_id' => $product->owner_id,
                    'store_id' => $product->store_id,
                    'product_id' => $product->id,
                    'product_variant_id' => null,
                    'quantity_on_hand' => '0.0000',
                    'weighted_average_cost' => '0.0000',
                ]);
                $balance->save();
                $balance = StockBalance::query()->whereKey($balance->id)->lockForUpdate()->firstOrFail();
            }

            $newQty = bcadd((string) $balance->quantity_on_hand, $this->dec((string) $delta), 4);
            if (bccomp($newQty, '0', 4) < 0) {
                throw new InvalidArgumentException('Negative stock is not allowed.');
            }

            $newCost = (string) $balance->weighted_average_cost;
            if ($delta > 0) {
                $unitCost = (string) ($meta['unit_cost'] ?? $product->purchase_price ?? '0.0000');
                $newCost = $this->weightedAverageCost->next($balance, $quantity, $unitCost);
            }

            $balance->quantity_on_hand = $this->fmt4($newQty);
            $balance->weighted_average_cost = $this->fmt4($newCost);
            $balance->save();

            return StockLedger::query()->create([
                'owner_id' => $product->owner_id,
                'store_id' => $product->store_id,
                'product_id' => $product->id,
                'product_variant_id' => null,
                'type' => $type,
                'quantity_delta' => $this->fmt4((string) $delta),
                'unit_cost' => isset($meta['unit_cost']) ? $this->fmt4((string) $meta['unit_cost']) : null,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'meta_json' => $meta,
                'created_at' => now(),
            ]);
        });
    }

    private function deltaFor(string $type, int $quantity): int
    {
        return match ($type) {
            'receipt', 'return_in', 'adjustment_in' => $quantity,
            'sale', 'return_out', 'adjustment_out', 'damage', 'lost' => -$quantity,
            default => throw new InvalidArgumentException('Unknown movement type.'),
        };
    }

    private function dec(string $value): string
    {
        $v = trim($value);
        if ($v === '' || ! preg_match('/^-?\d+(?:\.\d+)?$/', $v)) {
            throw new InvalidArgumentException('Invalid decimal value.');
        }

        return $v;
    }

    private function fmt4(string $value): string
    {
        return $this->weightedAverageCost->round4($value);
    }
}
