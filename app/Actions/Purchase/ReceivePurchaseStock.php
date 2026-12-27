<?php

declare(strict_types=1);

namespace App\Actions\Purchase;

use App\Actions\Stock\PostMovement;
use App\Models\Brand;
use App\Models\Owner;
use App\Models\OwnerDistribution;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\SerializedUnit;
use App\Models\StockLedger;
use App\Models\Store;
use App\Tenancy\TenantScope;

/**
 * Turns a confirmed purchase's items into real products + stock for that
 * purchase's store only. Every record is created with the purchase's
 * owner_id/store_id, and existing products are matched inside the same
 * store, so stock never mixes between stores.
 *
 * Idempotent: if stock was already posted for this purchase, it does
 * nothing, so confirming/backfilling twice never doubles stock.
 */
final class ReceivePurchaseStock
{
    public function __construct(private readonly PostMovement $postMovement)
    {
    }

    /**
     * @return array{products: int, quantity: int, already_received: bool}
     */
    public function handle(Owner $owner, Store $store, Purchase $purchase): array
    {
        $alreadyReceived = StockLedger::query()
            ->where('store_id', $store->id)
            ->where('source_type', 'purchase')
            ->where('source_id', $purchase->id)
            ->exists();

        if ($alreadyReceived) {
            return ['products' => 0, 'quantity' => 0, 'already_received' => true];
        }

        $items = is_array($purchase->items_json) ? $purchase->items_json : [];
        // Store purchase entries are typed by the store and may not carry a
        // brand; fall back to the owner's distribution for the same invoice
        // + store (matched per line below) so the brand still reaches stock.
        $distributedItems = $this->distributedItems($owner, $store, $purchase);
        $productCount = 0;
        $totalQuantity = 0;

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $name = trim((string) ($item['productName'] ?? $item['product_name'] ?? $item['name'] ?? ''));
            if ($name === '') {
                continue;
            }

            $color = trim((string) ($item['color'] ?? ''));
            $imei = trim((string) ($item['imei'] ?? ''));
            $quantity = max(1, (int) ($item['qty'] ?? $item['quantity'] ?? 1));
            $supplierName = trim((string) ($item['supplierName'] ?? $purchase->supplier_name ?? ''));
            $cost = $this->money($item['cost'] ?? $item['purchase_price'] ?? 0);
            $sale = $this->money($item['sale'] ?? $item['sale_price'] ?? 0);
            $brandId = $this->resolveBrandId($owner, $store, $item, $distributedItems, $name, $color, $imei);

            // Match only inside this store: same product name in another
            // store is a different product with its own stock.
            $product = Product::query()
                ->where('owner_id', $owner->id)
                ->where('store_id', $store->id)
                ->where('name', $name)
                ->first();

            if ($product === null) {
                $product = Product::query()->create([
                    'owner_id' => $owner->id,
                    'store_id' => $store->id,
                    'category_id' => null,
                    'brand_id' => $brandId,
                    'name' => $name,
                    'supplier_name' => $supplierName !== '' ? $supplierName : null,
                    'purchase_price' => $cost,
                    'sale_price' => $sale,
                    'serialization_policy' => $imei !== '' ? 'serialized' : 'none',
                    'low_stock_threshold' => 0,
                ]);
                $productCount++;
            } else {
                $product->update([
                    // Only overwrite the brand when this receipt carries one;
                    // old items without a brand keep the existing assignment.
                    'brand_id' => $brandId ?? $product->brand_id,
                    'supplier_name' => $supplierName !== '' ? $supplierName : $product->supplier_name,
                    'purchase_price' => $cost,
                    'sale_price' => $sale,
                    'serialization_policy' => $imei !== '' ? 'serialized' : $product->serialization_policy,
                ]);
            }

            $variant = null;
            if ($color !== '' || $imei !== '') {
                $variantQuery = ProductVariant::query()
                    ->where('owner_id', $owner->id)
                    ->where('store_id', $store->id)
                    ->where('product_id', $product->id);

                $variant = $imei !== ''
                    ? (clone $variantQuery)->where('imei', $imei)->first()
                    : (clone $variantQuery)->where('name', $color)->whereNull('imei')->first();

                if ($variant === null) {
                    $variant = ProductVariant::query()->create([
                        'owner_id' => $owner->id,
                        'store_id' => $store->id,
                        'product_id' => $product->id,
                        'name' => $color !== '' ? $color : $name,
                        'sku' => null,
                        'imei' => $imei !== '' ? $imei : null,
                        'serial' => null,
                        'purchase_price' => $cost,
                        'sale_price' => $sale,
                    ]);
                }
            }

            if ($imei !== '') {
                $unitExists = SerializedUnit::query()
                    ->where('store_id', $store->id)
                    ->where('imei', $imei)
                    ->exists();

                if (! $unitExists) {
                    SerializedUnit::query()->create([
                        'owner_id' => $owner->id,
                        'store_id' => $store->id,
                        'product_id' => $product->id,
                        'product_variant_id' => $variant?->id,
                        'imei' => $imei,
                        'serial' => null,
                        'status' => 'in_stock',
                        'received_at' => now(),
                        'sold_at' => null,
                    ]);
                }
            }

            $this->postMovement->execute('receipt', $product, $quantity, 'purchase', $purchase->id, [
                'unit_cost' => $cost,
                'invoice_no' => $purchase->invoice_no,
                'supplier_name' => $purchase->supplier_name,
                'color' => $color !== '' ? $color : null,
                'imei' => $imei !== '' ? $imei : null,
            ]);

            $totalQuantity += $quantity;
        }

        if ($totalQuantity > 0) {
            $purchase->update(['received_quantity' => $totalQuantity]);
        }

        return ['products' => $productCount, 'quantity' => $totalQuantity, 'already_received' => false];
    }

    /**
     * Items the owner distributed to this store under the same invoice no.
     *
     * @return array<int,array<string,mixed>>
     */
    private function distributedItems(Owner $owner, Store $store, Purchase $purchase): array
    {
        $invoiceNo = trim((string) ($purchase->invoice_no ?? ''));
        if ($invoiceNo === '') {
            return [];
        }

        $items = [];
        $distributions = OwnerDistribution::query()
            ->where('owner_id', $owner->id)
            ->where('store_id', $store->id)
            ->whereRaw('LOWER(invoice_no) = ?', [mb_strtolower($invoiceNo)])
            ->get();
        foreach ($distributions as $distribution) {
            foreach (is_array($distribution->items_json) ? $distribution->items_json : [] as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
        }

        return $items;
    }

    /**
     * Resolve the item's brand to a brand row in the target store, creating
     * it there if needed. The brand name comes from the store item itself,
     * else from the matching owner-distribution line (same IMEI, or same
     * product name + color). A representative brand_id from another store
     * is never used directly — brands are per-store rows.
     *
     * @param  array<string,mixed>  $item
     * @param  array<int,array<string,mixed>>  $distributedItems
     */
    private function resolveBrandId(Owner $owner, Store $store, array $item, array $distributedItems, string $name, string $color, string $imei): ?string
    {
        $brandName = trim((string) ($item['brand'] ?? $item['brand_name'] ?? ''));
        $brandIdHint = trim((string) ($item['brand_id'] ?? ''));

        if ($brandName === '') {
            foreach ($distributedItems as $distributed) {
                $distributedImei = trim((string) ($distributed['imei'] ?? ''));
                $matches = $imei !== ''
                    ? $distributedImei === $imei
                    : mb_strtolower(trim((string) ($distributed['productName'] ?? ''))) === mb_strtolower($name)
                        && mb_strtolower(trim((string) ($distributed['color'] ?? ''))) === mb_strtolower($color);
                if ($matches) {
                    $brandName = trim((string) ($distributed['brand'] ?? $distributed['brand_name'] ?? ''));
                    $brandIdHint = trim((string) ($distributed['brand_id'] ?? ''));
                    break;
                }
            }
        }

        if ($brandName === '' && $brandIdHint !== '') {
            // Name missing but an id was carried: borrow that brand's name
            // (owner-scoped, any of the owner's stores), then find/create
            // the same-named brand in the target store below.
            $hinted = Brand::query()
                ->withoutGlobalScope(TenantScope::class)
                ->where('owner_id', $owner->id)
                ->find($brandIdHint);
            $brandName = trim((string) ($hinted?->name ?? ''));
        }

        if ($brandName === '') {
            return null;
        }

        $brand = Brand::query()
            ->withoutGlobalScope(TenantScope::class)
            ->withTrashed()
            ->where('owner_id', $owner->id)
            ->where('store_id', $store->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($brandName)])
            ->first();

        if ($brand === null) {
            $brand = Brand::query()->create([
                'owner_id' => $owner->id,
                'store_id' => $store->id,
                'name' => $brandName,
            ]);
        } elseif ($brand->trashed()) {
            $brand->restore();
        }

        return (string) $brand->id;
    }

    private function money(mixed $value): string
    {
        return is_numeric($value) ? number_format((float) $value, 4, '.', '') : '0.0000';
    }
}
